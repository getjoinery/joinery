<?php
/**
 * PackageFixRecipeWriter - writes the recipe for a package fix nobody wrote by
 * hand: upstream's fix commits on Ubuntu's build, in build.sh's recipe format
 * (specs/package_fixes_automatic.md WP3, WP4).
 *
 * Run by the automatic runner (WP9) as root. It writes only under AUTO_DIR
 * (AUTO_DIR/<source>/RECIPE and patches/), never the tree's fixes/:
 *
 *   - the base is the Ubuntu build every node runs (the caller names it);
 *     its .dsc's SHA-256 and its unpacked source come from the build root
 *     (build_root.sh source);
 *   - a person's recipe in fixes/<source>/ that is active on the same base is
 *     the starting point: its patches first, its CVEs kept; then this
 *     source's earlier automatic patches on the same base;
 *   - a hole an earlier recipe closes on another base (or by upstream's
 *     release) stays closed: its patch goes on again where it still fits; it
 *     leaves only once Ubuntu's own build has the fix, by what that build
 *     itself holds, never by a commit that names it alone; else it is looked
 *     for again, with all the watch has stored of it. Where none of that closes
 *     it, nothing is written (would_lose): the build on offer stays, and a
 *     person says whether to go on without it, in return for which new ones;
 *   - each CVE asked for: its upstream commits (UpstreamFixFinder), each a
 *     patch with an Origin: line. They are applied in order, with no fuzz, to
 *     a copy of the files they touch from Ubuntu's unpacked source, after
 *     every patch kept before them; a CVE whose patches do not apply is left
 *     out and its reason given;
 *   - when no CVE asked for could be carried and upstream publishes a signed
 *     release (fixes/UPSTREAMS release_url and sig_url), the recipe instead
 *     rebuilds on that release (upstream_release=, WP4): the highest one over
 *     every hole the recipe names, and no hole is named that no known release
 *     closes;
 *   - the revision is one above the person's, the caller's floor and the
 *     last automatic one; nothing is written when the recipe would come out
 *     as it already is.
 *
 * @version 1.8 - no build quietly lacks a hole the one on offer closes: its patch is carried to the new base, or
 *                Ubuntu has it, or it is looked for again with what the watch stored, or nothing is written (would_lose)
 * @version 1.7 - a person's recipe whose build was withdrawn is no starting point
 * @version 1.6 - a CVE whose fix the upstream release Ubuntu's build is on already carries is 'in_ubuntu', not
 *                failed; with nothing else to carry the writer stops as in_ubuntu (no recipe is needed)
 * @version 1.5 - a CVE whose fixed release upstream has not tagged yet is 'waiting' (with that release), and
 *                when nothing else can be carried the writer stops as waiting, not rebuilding on a release that is not out
 * @version 1.4 - an automatic recipe whose revision was withdrawn is never left as it is: it is written again above
 *                withdrawn_revision (live on dev, 2026-11-24: a Try again rebuilt the withdrawn +joinery2)
 * @version 1.3 - each find is handed the fix commits upstream's advisory names (a CVE's 'commits', else
 *                the watch's stored advisories: UpstreamFixWatch::commitsFor())
 * @version 1.2 - reviewer2's re-review: the automatic recipes' folder is made passable (0755) and the dry-run
 *                checks nobody can reach the work tree before it reads a failure as the patch's (B19)
 * @version 1.1 - reviewer2's review: upstream's patch is test-applied as nobody when the runner is root (B13)
 * @version 1.0
 */
class PackageFixRecipeWriter {

	const AUTO_DIR = '/var/lib/joinery-package-fixes-build/auto';

	/** The longest an apt fetch and unpack of one source may take. */
	const SOURCE_TIMEOUT = 3600;

	/**
	 * Tests only: fn(string $source): string standing in for the build root's
	 * answer in newestUbuntuVersion() (it may throw, as the real one does).
	 *
	 * @var callable|null
	 */
	public static $newest_provider = null;

	/**
	 * The newest Ubuntu version of $source on 26.04 (its -security pocket, else
	 * the release pocket), as the build root's deb-src indexes list it
	 * (build_root.sh newest): the ubuntu_version write() is given.
	 *
	 * @throws RuntimeException when the build root cannot tell
	 */
	public static function newestUbuntuVersion(string $source): string {
		if (self::$newest_provider !== null) {
			$v = (string)call_user_func(self::$newest_provider, $source);
		} else {
			if (!preg_match('/^[a-z0-9][a-z0-9.+-]+$/', $source)) {
				throw new RuntimeException("'{$source}' is not a source package name");
			}
			$script = PathHelper::getSiteRoot() . '/' . PackageFixPublisher::SOURCE_SUBDIR . '/build_root.sh';
			$err_file = tempnam(sys_get_temp_dir(), 'package-fix-newest-');
			$proc = proc_open(array('timeout', '600', 'bash', $script, 'newest', $source), array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', $err_file, 'w')),
				$pipes, null, array('PATH' => '/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin', 'LC_ALL' => 'C'));
			if (!is_resource($proc)) {
				@unlink($err_file);
				throw new RuntimeException('could not run build_root.sh newest');
			}
			$v = trim((string)stream_get_contents($pipes[1]));
			fclose($pipes[1]);
			$code = proc_close($proc);
			$err = trim((string)@file_get_contents($err_file));
			@unlink($err_file);
			if ($code !== 0) {
				throw new RuntimeException("the newest Ubuntu version of {$source} could not be read: " . ($err !== '' ? $err : "exit {$code}"));
			}
		}
		if (!preg_match('/^([0-9]+:)?[0-9][A-Za-z0-9.+~-]*$/', $v) || strpos($v, '+joinery') !== false) {
			throw new RuntimeException("the build root gave '{$v}' as the newest Ubuntu version of {$source}, which is not an Ubuntu package version");
		}
		return $v;
	}

	/**
	 * Write (or leave as it is) the automatic recipe for $source.
	 *
	 * @param array $cves  cve => array('fixed_in' => '8.5.13, 8.4.20', 'ids' => array('GHSA-...'),
	 *                     'commits' => the fix commits upstream's advisory names; when not given, read
	 *                     from the watch's stored advisories)
	 * @param array $opts  ubuntu_version  required: the Ubuntu build to patch ('8.5.4-0ubuntu1.6')
	 *                     min_revision    a revision the new one must be above (a channel's last)
	 *                     withdrawn_revision  the highest withdrawn revision: an unchanged automatic recipe
	 *                                     at or below it is written again, at the next revision
	 *                     withdrawn       every withdrawn version of this source: a person's recipe of one of
	 *                                     them is no starting point (an automatic one the runner has put aside)
	 *                     held            the CVEs the build on offer closes, which the new one must close too;
	 *                                     default: those the earlier recipes name
	 *                     without         the ones of them a person said to go on without
	 *                     for             the new ones that was said for: only a recipe that closes them
	 *                                     all may leave those out
	 *                     settled         what earlier answers' 'settled' said
	 *                     fingerprints    fn(string $version): list of array(patch file name, text), what a
	 *                                     build of ours recorded of its patches (PackageFixPublisher::
	 *                                     fingerprints()); without it no patch's code proves anything
	 *                     base_upstream   default: read from ubuntu_version
	 *                     changelog_from  used when no earlier recipe names one
	 *                     tests only: auto_dir, fixes_dir, upstreams_file, source_dir, date,
	 *                     provider fn(source, version, out_dir): array{dsc_sha256, tree}|array{error},
	 *                     finder fn(source, cve, ctx): UpstreamFixFinder::find()'s answer,
	 *                     finder_ctx (merged into each find's ctx), watch_state (in place of the stored one)
	 * @return array{status:string, dir:string, version:string, revision:int, carried:list<string>,
	 *               failed:array<string,string>, fallback:?string, reason:string, waiting:array<string,string>,
	 *               in_ubuntu:array<string,string>, lost:array<string,string>, settled:array<string,array>}
	 *         status: written | unchanged | failed | waiting (nothing could be carried, and upstream's
	 *         fixed release is not out yet: reason says which) | in_ubuntu (every CVE asked for is
	 *         already in Ubuntu's build: no recipe is needed) | would_lose (a recipe with what was asked
	 *         for would leave out a hole the build on offer closes: nothing is written).
	 *         lost: each such hole and why it cannot be kept; on a written recipe, those a person said to
	 *         go on without. in_ubuntu: each such CVE, and how that is known. settled: those of
	 *         them a build of ours closed: 'on' the Ubuntu build that was seen to have the fix, by its
	 *         'code' or by standing on upstream's 'release'; given back to a later call, it is not looked
	 *         for on that build, nor on a newer one that still shows the same. waiting: each failed CVE whose
	 *         fixed release upstream has not tagged yet, and that release. carried: every CVE the recipe carries
	 *         (a person's kept ones too). failed: each CVE asked for that no patch carries, and
	 *         why (still listed when the upstream release carries it: fallback = 'upstream_release').
	 *         reason: when status is failed, why, in plain words.
	 */
	public static function write(string $source, array $cves, array $opts): array {
		$auto_root = rtrim((string)($opts['auto_dir'] ?? self::AUTO_DIR), '/');
		$dir = $auto_root . '/' . $source;
		$res = array('status' => 'failed', 'dir' => $dir, 'version' => '', 'revision' => 0, 'carried' => array(), 'failed' => array(), 'fallback' => null, 'reason' => '', 'waiting' => array(), 'in_ubuntu' => array(), 'lost' => array(), 'settled' => array());
		$fail_all = function (array $list, string $why) use (&$res) {
			foreach ($list as $cve) { $res['failed'][$cve] = $why; }
			$res['reason'] = $why;
			return $res;
		};
		$ubuntu = (string)($opts['ubuntu_version'] ?? '');
		if (!preg_match('/^[a-z0-9][a-z0-9.+-]+$/', $source)) {
			return $fail_all(array_keys($cves), "'{$source}' is not a source package name");
		}
		if (!preg_match('/^([0-9]+:)?[0-9][A-Za-z0-9.+~-]*$/', $ubuntu)) {
			return $fail_all(array_keys($cves), "the Ubuntu build to patch is not a package version ('{$ubuntu}')");
		}
		foreach (array_keys($cves) as $cve) {
			if (!preg_match('/^CVE-\d{4}-\d{4,}$/', (string)$cve)) {
				return $fail_all(array_keys($cves), "'{$cve}' is not a CVE id");
			}
		}
		$fixes_dir = rtrim((string)($opts['fixes_dir'] ?? PathHelper::getSiteRoot() . '/' . PackageFixPublisher::SOURCE_SUBDIR), '/');
		$upstreams_file = (string)($opts['upstreams_file'] ?? $fixes_dir . '/UPSTREAMS');
		$up = UpstreamFixFinder::upstreams($upstreams_file)[$source] ?? null;
		$base_upstream = (string)($opts['base_upstream'] ?? UpstreamFixFinder::upstream_of($ubuntu));

		// --- What the recipe starts from --------------------------------------
		$person = self::read_recipe($fixes_dir . '/' . $source);
		$auto = self::read_recipe($dir);
		$patches = array();      // list of array(suffix, text, origin)
		$kept_cves = array();
		$earlier = array();      // recipes this one does not start from, made on another base or on upstream's release
		// Never from a build pulled back: its patches are what was withdrawn.
		$whole = false;          // a person's recipe stands on this base as it is
		if ($person && $person['state'] === 'active'
				&& !in_array(self::built_version($person), (array)($opts['withdrawn'] ?? array()), true)) {
			$whole = $person['version'] === $ubuntu;
			if ($whole && $person['upstream_release'] === '') {
				$patches = self::fresh_patches($person['patches'], array());
				$kept_cves = $person['cves'];
			} else {
				$earlier[] = $person;
			}
		}
		if ($auto && $auto['version'] === $ubuntu && $auto['upstream_release'] === '') {
			$patches = array_merge($patches, self::fresh_patches($auto['patches'], $patches));
			$kept_cves = array_values(array_unique(array_merge($kept_cves, $auto['cves'])));
		} elseif ($auto) {
			$earlier[] = $auto;
		}
		$named = $kept_cves;
		foreach ($earlier as $r) { $named = array_merge($named, $r['cves']); }
		$held = array_values(array_unique(array_filter((array)($opts['held'] ?? $named), function ($cve) {
			return is_string($cve) && preg_match('/^CVE-\d{4}-\d{4,}\z/', $cve);
		})));
		// What the watch stored of a hole: all there is to look for it by once it is no longer asked for.
		$watch_state = null;
		$advice = function (string $cve) use (&$watch_state, $opts) {
			$watch_state = $watch_state ?? (isset($opts['watch_state']) ? (array)$opts['watch_state'] : UpstreamFixWatch::state());
			return UpstreamFixWatch::adviceFor($watch_state, $cve);
		};
		// The earlier ones first: upstream made the new fix after them.
		$want = array();
		foreach (array_merge($named, $held) as $cve) { $want[$cve] = $cves[$cve] ?? $advice($cve); }
		$want += $cves;
		$new = array_values(array_diff(array_keys($want), $kept_cves));
		if ($whole && !$auto && !array_diff(array_keys($want), $person['cves'])) {
			// A person's recipe carries every CVE asked for already: nothing to add to it.
			$res['status'] = 'unchanged';
			$res['carried'] = $person['cves'];
			$res['revision'] = (int)($person['revision'] ?? 0);
			$res['version'] = $res['revision'] ? $ubuntu . '+joinery' . $res['revision'] : '';
			$res['dir'] = $fixes_dir . '/' . $source;
			return $res;
		}

		// --- Ubuntu's source ---------------------------------------------------
		$source_dir = (string)($opts['source_dir'] ?? dirname($auto_root) . '/source/' . $source . '_' . $ubuntu);
		$provider = $opts['provider'] ?? self::default_provider($fixes_dir, isset($opts['source_dir']) ? null : dirname($auto_root) . '/source');
		$got = call_user_func($provider, $source, $ubuntu, $source_dir);
		if (!is_array($got) || ($got['error'] ?? '') !== '' || !preg_match('/^[0-9a-f]{64}$/', (string)($got['dsc_sha256'] ?? '')) || !is_dir((string)($got['tree'] ?? ''))) {
			$why = is_array($got) && ($got['error'] ?? '') !== '' ? (string)$got['error'] : "Ubuntu's source for {$source} {$ubuntu} could not be fetched";
			return $fail_all($new, $why);
		}
		$tree = (string)$got['tree'];
		$changelog_from = $person['changelog_from'] ?? '';
		if ($changelog_from === '') { $changelog_from = $auto['changelog_from'] ?? ''; }
		if ($changelog_from === '') { $changelog_from = (string)($opts['changelog_from'] ?? ''); }
		if ($changelog_from === '') { $changelog_from = self::first_binary($tree); }
		if (!preg_match('/^[a-z0-9][a-z0-9.+-]+$/', $changelog_from)) {
			return $fail_all($new, "no binary package of {$source} to read the changelog from");
		}

		// The automatic recipes' folder: everyone may pass through it, so the
		// patch dry-run, as nobody, reaches the work tree (reviewer2 B19).
		if (!is_dir($auto_root) && !@mkdir($auto_root, 0755, true) && !is_dir($auto_root)) {
			return $fail_all($new, 'could not make ' . $auto_root);
		}
		@chmod($auto_root, 0755);
		$work = $auto_root . '/.work-' . getmypid() . '-' . bin2hex(random_bytes(4));
		if (!@mkdir($work, 0700, true) && !is_dir($work)) {
			return $fail_all($new, 'could not make a work folder under ' . $auto_root);
		}
		try {
			if ($patches) {
				$a = self::apply_all($tree, array_column($patches, 1), $work);
				if ($a !== '') {
					return $fail_all($new, "the patches already carried for {$source} no longer apply to {$ubuntu}: {$a}");
				}
			}
			// --- The holes earlier recipes close ---------------------------------
			$carried_new = array();
			$code = array();     // those whose patch's code Ubuntu's source has, and that code
			$prints = $opts['fingerprints'] ?? function () { return array(); };
			foreach ($earlier as $r) {
				$c = self::carry_over($r, $patches, array_diff($r['cves'], $kept_cves, $carried_new, array_keys($res['in_ubuntu'])), $prints, $tree, $ubuntu, $up['line'] ?? 2, $work);
				$patches = $c['patches'];
				$carried_new = array_merge($carried_new, $c['carried']);
				$res['in_ubuntu'] += $c['in_ubuntu'];
				$code += $c['code'];
				foreach ($c['settled'] as $cve => $by) { $res['settled'][$cve] = array('on' => $ubuntu) + $by; }
			}
			// One two recipes name may have gone on with the second.
			$res['in_ubuntu'] = array_diff_key($res['in_ubuntu'], array_flip($carried_new));
			$res['settled'] = array_intersect_key($res['settled'], $res['in_ubuntu']);
			// One that left an earlier build for this reason: Ubuntu's tracker can trail its own build for weeks.
			// On a newer build of Ubuntu's it is asked again, which may have taken the fix out.
			$settled = (array)($opts['settled'] ?? array());
			foreach ($settled as $cve => $was) {
				if (!in_array($cve, $new, true) || in_array($cve, $held, true) || in_array($cve, $carried_new, true) || isset($res['in_ubuntu'][$cve])) { continue; }
				$on = (string)($was['on'] ?? '');
				$texts = (array)($was['code'] ?? array());
				if ($on === $ubuntu || ($on !== '' && UpstreamFixWatch::compare_versions($ubuntu, $on) > 0 && (isset($was['release'])
						? UpstreamFixFinder::stands_on(UpstreamFixFinder::upstream_of($ubuntu), (string)$was['release'], $up['line'] ?? 2)
						: $texts && !array_diff($texts, self::lines_in($tree, $texts))))) {
					$res['in_ubuntu'][$cve] = "Ubuntu's {$ubuntu} already carries it (our build left it out when Ubuntu's {$on} was seen to have it)";
					$res['settled'][$cve] = array('on' => $ubuntu) + $was;
				}
			}
			// The holes a build of ours closes, or closed.
			$ours = array_merge($held, array_keys($settled));
			// --- Each CVE asked for, or still to be found again --------------------
			$finds = array();
			$look = function (string $cve) use ($source, $want, $opts, $upstreams_file, $base_upstream, $advice) {
				$info = $want[$cve];
				$ctx = (array)($opts['finder_ctx'] ?? array()) + array('upstreams_file' => $upstreams_file);
				$ctx['base_upstream'] = $base_upstream;
				$ctx['fixed_in'] = (string)($info['fixed_in'] ?? '');
				$ctx['ids'] = array_values(array_filter((array)($info['ids'] ?? array()), 'is_string'));
				if (isset($info['commits'])) {
					$ctx['commits'] = array_values(array_filter((array)$info['commits'], 'is_string'));
				} elseif (!isset($ctx['commits'])) {
					$ctx['commits'] = $advice($cve)['commits'];
				}
				return isset($opts['finder']) ? call_user_func($opts['finder'], $source, $cve, $ctx) : UpstreamFixFinder::find($source, $cve, $ctx);
			};
			$named_release = function (string $cve) use ($want, $up, $base_upstream) {
				return $up === null ? '' : UpstreamFixFinder::line_version($base_upstream, (string)($want[$cve]['fixed_in'] ?? ''), $up['line']);
			};
			// The release known to close a hole: its advisory names one, or its fix commit was found on
			// the way to one. Not the line's newest when nothing says it has the fix, nor one not out yet.
			$closing_release = function (string $cve, array $f) use ($named_release) {
				$named = $named_release($cve);
				if ((string)($f['unreleased'] ?? '') !== '' || (empty($f['commits']) && $named === '')) { return ''; }
				return (string)($f['fixed_version'] ?? '') !== '' ? (string)$f['fixed_version'] : $named;
			};
			foreach (array_diff($new, $carried_new, array_keys($res['in_ubuntu'])) as $cve) {
				$found = $look($cve);
				$finds[$cve] = $found;
				if (!$found['commits'] && (string)($found['in_base'] ?? '') !== '') {
					if (in_array($cve, $ours, true) && !isset($code[$cve])) {
						// Our build closes it on top of such a release: a commit there that names it is not the whole fix.
						$res['failed'][$cve] = 'a commit in upstream\'s ' . $found['in_base'] . ', the release Ubuntu\'s build is on, names it, but Ubuntu\'s source does not hold the code of our patch for it';
						continue;
					}
					// Ubuntu's build already carries it: nothing to carry.
					$res['in_ubuntu'][$cve] = (string)$found['reason'];
					if (isset($code[$cve])) { $res['settled'][$cve] = array('on' => $ubuntu, 'code' => $code[$cve]); }
					continue;
				}
				if (!$found['commits']) {
					$res['failed'][$cve] = $found['reason'] !== '' ? $found['reason'] : 'no upstream commit found';
					if ((string)($found['unreleased'] ?? '') !== '') { $res['waiting'][$cve] = (string)$found['unreleased']; }
					continue;
				}
				$origins = array_column($patches, 2);
				$add = array();
				$n = 0;
				foreach ($found['commits'] as $c) {
					if (in_array($c['url'], $origins, true)) { continue; }
					$n++;
					$text = "Description: {$cve}, upstream's fix as committed (its news and docs left out): " . preg_replace('/\s+/', ' ', $c['subject']) . "\n"
						. "Origin: {$c['url']}\n"
						. "Bug: https://ubuntu.com/security/{$cve}\n\n"
						. $c['patch'];
					$add[] = array($cve . ($n > 1 ? '-' . $n : '') . '.patch', $text, $c['url']);
				}
				if ($add) {
					$a = self::apply_all($tree, array_merge(array_column($patches, 1), array_column($add, 1)), $work);
					if ($a !== '') {
						$res['failed'][$cve] = "upstream's fix does not apply cleanly to Ubuntu's {$ubuntu}: {$a}";
						continue;
					}
					$patches = array_merge($patches, $add);
				}
				$carried_new[] = $cve;
			}
		} finally {
			self::run(array('rm', '-rf', $work), 600);
		}

		// --- The recipe -------------------------------------------------------
		$recipe_cves = array_values(array_unique(array_merge($kept_cves, $carried_new)));
		$release_line = '';
		$no_release = array();
		// The CVEs asked for: the caller's, or with none named, those looked for again on a new base.
		// Those Ubuntu's build already carries need nothing; with nothing else to carry, or an earlier
		// hole that would open for nothing in return, no recipe is needed.
		$asked_for = array_values(array_diff($cves ? array_keys($cves) : $new, array_keys($res['in_ubuntu'])));
		// What a person let go was let go in return for other holes: only a recipe that closes those may leave it out.
		// One of those Ubuntu's build has closed by now is closed by any recipe on it.
		$let_go = function (array $closes) use ($opts, $res) {
			return array_diff((array)($opts['for'] ?? array()), $closes, array_keys($res['in_ubuntu'])) ? array() : (array)($opts['without'] ?? array());
		};
		$dropped = array_diff($held, $recipe_cves, array_keys($res['in_ubuntu']), $let_go($recipe_cves));
		if ($new && !$asked_for && (!$carried_new || $dropped)) {
			$res['status'] = 'in_ubuntu';
			$res['reason'] = 'Ubuntu\'s ' . $ubuntu . ' already carries ' . (count($cves ?: $new) === 1 ? 'the fix' : 'every fix') . ' asked for';
			return $res;
		}
		if ($asked_for && !array_intersect($asked_for, $recipe_cves)) {
			// Nothing asked for could be carried: upstream's fixed release, where it signs one (WP4).
			$v = '';
			$unknown = false;
			foreach ($asked_for as $cve) {
				$fv = $closing_release($cve, $finds[$cve] ?? array());
				if ($fv === '') { $unknown = true; }
				elseif ($v === '' || version_compare($fv, $v) > 0) { $v = $fv; }
			}
			$them = count($asked_for) === 1 ? 'it' : 'them';
			// A fix in a release upstream has not tagged yet: nothing to rebuild on until it is out.
			if ($waits = array_intersect_key($res['waiting'], array_flip($asked_for))) {
				$rel = $v;
				foreach ($waits as $wv) { if ($rel === '' || version_compare($wv, $rel) > 0) { $rel = $wv; } }
				$res['status'] = 'waiting';
				$res['reason'] = $source . '\'s upstream fixes ' . $them . ' in ' . $rel . ', which it has not released yet';
				return $res;
			}
			if ($unknown || $up === null || $up['release_url'] === '' || $up['sig_url'] === '') {
				$res['reason'] = 'no upstream fix applies to Ubuntu\'s ' . $ubuntu . ', and ' . ($unknown
					? 'the release that fixes ' . ($them === 'it' ? 'it' : 'them all') . ' is not known'
					: $source . '\'s upstream publishes no signed release to rebuild on') . '; a person is needed';
				return $res;
			}
			// The release stands in for every patch, a person's too: it must be one that closes
			// each of the earlier holes as well.
			$recipe_cves = $asked_for;
			foreach (array_diff(array_merge($kept_cves, $carried_new, $new), $asked_for, array_keys($res['in_ubuntu'])) as $cve) {
				if (in_array($cve, $recipe_cves, true)) { continue; }
				$fv = $closing_release($cve, $finds[$cve] ?? $look($cve));
				if ($fv === '') {
					$no_release[$cve] = 'the new build has to stand on upstream\'s own release, and no release is known that fixes it';
					continue;
				}
				$recipe_cves[] = $cve;
				if (version_compare($fv, $v) > 0) { $v = $fv; }
			}
			$release_line = 'upstream_release=' . $v . ' ' . UpstreamFixFinder::expand($up['release_url'], $v) . ' ' . UpstreamFixFinder::expand($up['sig_url'], $v);
			// In the order they were carried in: a person's first.
			$recipe_cves = array_values(array_intersect(array_unique(array_merge($kept_cves, $carried_new, $new)), $recipe_cves));
			$patches = array();
			$res['fallback'] = 'upstream_release';
		}
		// A hole the build on offer closes and this one would not: every server takes the higher
		// number, so it would open everywhere. Only a person says to go on without it.
		foreach (array_diff($held, $recipe_cves, array_keys($res['in_ubuntu'])) as $cve) {
			$res['lost'][$cve] = $no_release[$cve] ?? $res['failed'][$cve] ?? 'its patch could not be carried to the new build';
		}
		if (array_diff(array_keys($res['lost']), $let_go($recipe_cves))) {
			$res['status'] = 'would_lose';
			$res['carried'] = $recipe_cves;
			$res['fallback'] = null;
			$res['reason'] = 'the build on offer closes ' . implode(', ', array_keys($res['lost'])) . ', and a new one could not';
			return $res;
		}
		if (!$recipe_cves) {
			$res['reason'] = 'no CVE was asked for';
			return $res;
		}
		$files = array();
		foreach (array_values($patches) as $i => $p) {
			$files[sprintf('%04d-%s', $i + 1, $p[0])] = $p[1];
		}
		$test_skip = $person['test_skip'] ?? '';
		if ($test_skip === '') { $test_skip = $auto['test_skip'] ?? ''; }
		$date = (string)($opts['date'] ?? gmdate('Y-m-d'));
		$comment = "# Package fix recipe for {$source} (see build.sh in fixes/ for the format), written by\n"
			. "# PackageFixRecipeWriter: the next automatic run rewrites it; a person's recipe goes in fixes/{$source}/.\n";
		foreach ($files as $name => $text) {
			$comment .= "# {$name}: " . self::origin($text) . "\n";
		}
		if ($release_line !== '') {
			$comment .= "# No upstream commit applied to Ubuntu's {$ubuntu}, so this rebuilds on upstream's fixed release:\n";
			foreach ($res['failed'] as $cve => $why) {
				$comment .= '#   ' . $cve . ': ' . preg_replace('/\s+/', ' ', $why) . "\n";
			}
		}
		if ($res['lost']) {
			$comment .= '# Without ' . implode(', ', array_keys($res['lost'])) . ", which the build before it closes: a person's choice, on the Fleet Security page.\n";
		}
		$body = array(
			'state=active',
			"ubuntu_source={$source} {$ubuntu}",
			'dsc_sha256=' . $got['dsc_sha256'],
			'revision=@REVISION@',
			'cves=' . implode(' ', $recipe_cves),
			"changelog_from={$changelog_from}",
			"date={$date}",
			'test=default',
		);
		if ($test_skip !== '') { $body[] = "test_skip={$test_skip}"; }
		if ($release_line !== '') { $body[] = $release_line; }
		$body[] = 'made_by=automatic';
		$recipe = $comment . implode("\n", $body) . "\n";

		$res['carried'] = $recipe_cves;
		if ($auto && self::normal($auto['text']) === self::normal($recipe) && $auto['patches'] === $files
				&& (int)$auto['revision'] > (int)($opts['withdrawn_revision'] ?? 0)) {
			$res['status'] = 'unchanged';
			$res['revision'] = $auto['revision'];
			$res['version'] = $ubuntu . '+joinery' . $auto['revision'];
			return $res;
		}
		$revision = max((int)($person['revision'] ?? 0), (int)($opts['min_revision'] ?? 0), (int)($auto['revision'] ?? 0)) + 1;
		$recipe = str_replace('@REVISION@', (string)$revision, $recipe);
		$err = self::put($auto_root, $source, $recipe, $files);
		if ($err !== '') {
			$res['fallback'] = null;
			return $fail_all($new, $err);
		}
		$res['status'] = 'written';
		$res['revision'] = $revision;
		$res['version'] = $ubuntu . '+joinery' . $revision;
		return $res;
	}

	/**
	 * A recipe's patches ('NNNN-<name>.patch' => text) as the writer holds them,
	 * array(suffix, text, origin), less those whose commit $have already carries.
	 */
	private static function fresh_patches(array $files, array $have): array {
		$origins = array_column($have, 2);
		$out = array();
		foreach ($files as $name => $text) {
			$origin = self::origin($text);
			if ($origin !== '' && in_array($origin, $origins, true)) { continue; }
			$out[] = array(preg_replace('/^\d{4}-/', '', $name), $text, $origin);
		}
		return $out;
	}

	/**
	 * The holes an earlier recipe ($r, made on another base, or on upstream's
	 * release) closes, on this one: its patches go on after $patches, all of
	 * them together where they fit, else each hole's own. Of a recipe on
	 * upstream's release only a hole with a patch of its own goes on so: the
	 * release closed the rest, and those are in Ubuntu's build once it stands on
	 * that release or a later one of its line. A hole whose patch no longer fits
	 * because Ubuntu's build has the fix is in_ubuntu, told as the machines tell
	 * it (install_package_fixes.sh, verdict): its changelog names the hole in an
	 * entry newer than the recipe's base, and its source holds the code $prints
	 * (that build's fingerprints) names. 'code': those whose code is there and
	 * whose name is not, and that code. 'settled': what each in_ubuntu rests on,
	 * 'code' or 'release'. The rest are the finder's.
	 *
	 * @return array{patches: list<array>, carried: list<string>, in_ubuntu: array<string,string>, code: array<string,list<string>>, settled: array<string,array>}
	 */
	private static function carry_over(array $r, array $patches, array $cves, callable $prints, string $tree, string $ubuntu, int $line, string $work): array {
		$out = array('patches' => $patches, 'carried' => array(), 'in_ubuntu' => array(), 'code' => array(), 'settled' => array());
		$release = (string)strtok($r['upstream_release'], ' ');
		$own = self::holes_by_patch($r);
		if ($release !== '') {
			if (UpstreamFixFinder::stands_on(UpstreamFixFinder::upstream_of($ubuntu), $release, $line)) {
				foreach (array_diff($cves, array_keys($own['cves'])) as $cve) {
					$out['in_ubuntu'][$cve] = "Ubuntu's {$ubuntu} already carries it (it stands on upstream's {$release}, which our build took it from, or a later release)";
					$out['settled'][$cve] = array('release' => $release);
				}
			}
			$cves = array_intersect($cves, array_keys($own['cves']));
		}
		$add = self::fresh_patches($r['patches'], $patches);
		if (!$cves || !$r['patches']) { return $out; }
		if (self::apply_all($tree, array_column(array_merge($patches, $add), 1), $work) === '') {
			$out['patches'] = array_merge($patches, $add);
			$out['carried'] = array_values($cves);
			return $out;
		}
		// Hole by hole. A patch that names none may be one another stands on, so
		// then no patch is taken by itself.
		$there = null;
		$news = self::changelog_since($tree, $r['version']);
		foreach (array_unique(array_merge(array_keys($own['cves']), $cves)) as $cve) {
			if (!in_array($cve, $cves, true)) { continue; }
			$have = array_column($out['patches'], 1);
			$list = array_values(array_filter($add, function ($p) use ($have, $own, $cve) {
				return in_array($p[1], $own['cves'][$cve] ?? array(), true) && !in_array($p[1], $have, true);
			}));
			// With its patches all in already, for another hole they are named for too, it is carried.
			if (isset($own['cves'][$cve]) && !$own['none'] && self::apply_all($tree, array_merge($have, array_column($list, 1)), $work) === '') {
				$out['patches'] = array_merge($out['patches'], $list);
				$out['carried'][] = $cve;
				continue;
			}
			$there = $there ?? self::code_there($r, $own, (array)call_user_func($prints, self::built_version($r)), $tree);
			if (!isset($there[$cve])) { continue; }
			if (self::names_cve($news, $cve)) {
				$out['in_ubuntu'][$cve] = "Ubuntu's {$ubuntu} already carries it (its changelog names it, and its source holds the code of our patch)";
				$out['settled'][$cve] = array('code' => $there[$cve]);
			} else {
				$out['code'][$cve] = $there[$cve];
			}
		}
		return $out;
	}

	/**
	 * A recipe's patches by the holes each is for: those of the recipe's CVEs its
	 * file name holds ('cves': cve => texts), or none of them ('none': texts).
	 */
	private static function holes_by_patch(array $r): array {
		$out = array('cves' => array(), 'none' => array());
		foreach ($r['patches'] as $name => $text) {
			$ids = self::cves_in_name((string)$name, $r['cves']);
			foreach ($ids as $cve) { $out['cves'][$cve][] = $text; }
			if (!$ids) { $out['none'][] = $text; }
		}
		return $out;
	}

	private static function cves_in_name(string $name, array $cves): array {
		return preg_match_all('/CVE-\d{4}-\d{4,}/', $name, $m) ? array_values(array_unique(array_intersect($m[0], $cves))) : array();
	}

	/**
	 * The holes of recipe $r whose fix is in Ubuntu's source, by the rule the
	 * machines hand a fix back by (install_package_fixes.sh, missing_fix_text):
	 * every fingerprint its build recorded of a patch is there, a patch that
	 * names none of the recipe's holes counting for each of them. A hole no
	 * patch is named for rides on one of the others, no telling which, so every
	 * patch counts for it. $prints: list of array(patch file name, text), from
	 * that build's FIXINFO. A patch with none counts as missing.
	 *
	 * @return array<string, list<string>> each such hole, and the code that was found of it
	 */
	private static function code_there(array $r, array $own, array $prints, string $tree): array {
		$found = self::lines_in($tree, array_column($prints, 1));
		$missing = array();
		$told = array();
		foreach ($prints as list($name, $text)) {
			$told[$name] = true;
			if (!in_array($text, $found, true)) { $missing[$name] = true; }
		}
		$missing += array_diff_key($r['patches'], $told);
		$recorded_of = function (string $cve) use ($r, $own, $told) {
			$all = $r['patches'] + $told;
			if (!isset($own['cves'][$cve])) { return $all; }
			return array_filter($all, function ($name) use ($cve, $r) {
				$ids = self::cves_in_name((string)$name, $r['cves']);
				return !$ids || in_array($cve, $ids, true);
			}, ARRAY_FILTER_USE_KEY);
		};
		$out = array();
		foreach ($r['cves'] as $cve) {
			if ($r['upstream_release'] !== '' && !isset($own['cves'][$cve])) { continue; }
			$its = $recorded_of($cve);
			if (!array_intersect_key($missing, $its)) {
				$out[$cve] = array_values(array_unique(array_column(array_filter($prints, function ($p) use ($its) { return isset($its[$p[0]]); }), 1)));
			}
		}
		return $out;
	}

	/**
	 * Which of $texts a source tree holds: each one line, or three in a row
	 * joined by \036, in the normal form fixes/build.sh records a fingerprint in
	 * (runs of white space made one space, none at either end). The files read
	 * are those build.sh reads: plain ones under 8 MB, no binary, no .pc/.
	 *
	 * @return list<string>
	 */
	private static function lines_in(string $tree, array $texts): array {
		$left = array();
		foreach ($texts as $t) {
			if (is_string($t) && $t !== '') { $left[$t] = "\n" . str_replace("\036", "\n", $t) . "\n"; }
		}
		$out = array();
		$walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS),
			function ($f) { return !$f->isLink() && $f->getFilename() !== '.pc'; }));
		foreach ($walk as $f) {
			if (!$left) { break; }
			if (!$f->isFile() || $f->getSize() >= 8388608) { continue; }
			$text = (string)@file_get_contents($f->getPathname());
			if (strpos($text, "\0") !== false) { continue; }
			$text = "\n" . preg_replace(array('/[^\S\n]+/', '/^ | $/m'), array(' ', ''), $text) . "\n";
			foreach ($left as $t => $find) {
				if (strpos($text, $find) !== false) {
					$out[] = (string)$t;
					unset($left[$t]);
				}
			}
		}
		return $out;
	}

	/** Ubuntu's changelog entries newer than $base, from its unpacked source; all of them when it does not list $base. */
	private static function changelog_since(string $tree, string $base): string {
		$out = '';
		foreach (preg_split('/\n/', (string)@file_get_contents($tree . '/debian/changelog')) as $l) {
			if ($l !== '' && $l[0] !== ' ' && strpos($l, '(' . $base . ')') !== false) { break; }
			$out .= $l . "\n";
		}
		return $out;
	}

	/** Whether changelog text names the CVE, by its number alone or in a combined form (CVE-2026-109618_109619). */
	private static function names_cve(string $text, string $cve): bool {
		list(, $year, $num) = explode('-', $cve, 3);
		return preg_match('/CVE-' . $year . '-(\d+_)*' . $num . '(_\d+)*(\D|$)/', $text) === 1;
	}

	/**
	 * Apply $patches in order, with no fuzz, to a copy of the files they touch
	 * from $tree. '' when every one applies; else which did not, and patch's words.
	 */
	public static function apply_all(string $tree, array $patches, string $work): string {
		$mini = $work . '/tree';
		self::run(array('rm', '-rf', $mini), 600);
		@mkdir($mini, 0700, true);
		foreach ($patches as $text) {
			foreach (self::touched($text) as $rel) {
				if (is_file($tree . '/' . $rel) && !is_file($mini . '/' . $rel)) {
					@mkdir(dirname($mini . '/' . $rel), 0700, true);
					copy($tree . '/' . $rel, $mini . '/' . $rel);
				}
			}
		}
		// Upstream's text is applied as nobody, never as root: the runner is root.
		$as_nobody = function_exists('posix_geteuid') && posix_geteuid() === 0;
		if ($as_nobody) {
			self::run(array('chown', '-R', '65534:65534', $mini), 600);
			@chmod($work, 0711);
			// Folder permissions, not the patch, must never be what fails.
			$reach = self::run(array('setpriv', '--reuid=65534', '--regid=65534', '--clear-groups', '--', 'test', '-w', $mini), 60);
			if ($reach['code'] !== 0) {
				throw new RuntimeException('the patch dry-run runs as nobody, and nobody cannot reach ' . $mini
					. ': a folder above it is not passable by everyone');
			}
		}
		foreach (array_values($patches) as $i => $text) {
			$file = $work . '/p' . $i . '.patch';
			file_put_contents($file, $text);
			if ($as_nobody) {
				@chmod($file, 0644);
			}
			$cmd = array('patch', '-p1', '-F', '0', '-N', '--batch', '-s', '--no-backup-if-mismatch', '-d', $mini, '-i', $file);
			if ($as_nobody) {
				$cmd = array_merge(array('setpriv', '--reuid=65534', '--regid=65534', '--clear-groups', '--'), $cmd);
			}
			$r = self::run($cmd, 300);
			@unlink($file);
			if ($r['code'] !== 0) {
				$words = trim(preg_replace('/\s+/', ' ', $r['out'] . ' ' . $r['err']));
				return 'patch ' . ($i + 1) . ' (' . self::origin($text) . ') failed: ' . substr($words, 0, 400);
			}
		}
		return '';
	}

	/** The paths a patch touches, relative to the source's top (-p1). */
	public static function touched(string $text): array {
		$out = array();
		foreach (preg_split('/\n/', $text) as $l) {
			if (!preg_match('/^(?:---|\+\+\+) (\S+)/', $l, $m) || $m[1] === '/dev/null') { continue; }
			$rel = preg_replace('~^[^/]*/~', '', $m[1]);
			if ($rel === '' || $rel === $m[1] || $rel[0] === '/' || preg_match('~(^|/)\.\.(/|$)~', $rel)) { continue; }
			$out[$rel] = true;
		}
		return array_keys($out);
	}

	/** A patch's Origin: URL, from the lines above its diff. */
	public static function origin(string $text): string {
		foreach (preg_split('/\n/', $text) as $l) {
			if (preg_match('/^(--- |diff |Index: )/', $l)) { break; }
			if (preg_match('/^Origin: +(\S+)/', $l, $m)) { return $m[1]; }
		}
		return '';
	}

	// --- internals -------------------------------------------------------------

	/** The version the recipe in $dir is built as, '' when there is none or it names none. */
	public static function versionIn(string $dir): string {
		$r = self::read_recipe($dir);
		return $r === null || $r['version'] === '' || $r['revision'] < 1 ? '' : self::built_version($r);
	}

	/** As build.sh names it: on upstream's release, that release with Ubuntu's own revision and epoch. */
	private static function built_version(array $recipe): string {
		$base = $recipe['version'];
		if ($recipe['upstream_release'] !== '') {
			$base = preg_replace('/^(\d+:)?.*(-[^-]*)$/', '${1}' . addcslashes(strtok($recipe['upstream_release'], ' '), '\\$') . '${2}', $base);
		}
		return $base . '+joinery' . $recipe['revision'];
	}

	/** A recipe folder, read: null when it has no RECIPE. */
	private static function read_recipe(string $dir): ?array {
		if (!is_file($dir . '/RECIPE')) { return null; }
		$text = (string)file_get_contents($dir . '/RECIPE');
		$v = function ($key) use ($text) {
			$val = null;
			foreach (preg_split('/\n/', $text) as $l) {
				if (strpos($l, $key . '=') === 0) { $val = substr($l, strlen($key) + 1); }
			}
			return trim((string)$val);
		};
		$us = preg_split('/\s+/', $v('ubuntu_source'), -1, PREG_SPLIT_NO_EMPTY);
		$patches = array();
		foreach (glob($dir . '/patches/*.patch') ?: array() as $p) {
			$patches[basename($p)] = (string)file_get_contents($p);
		}
		ksort($patches);
		return array(
			'text'             => $text,
			'state'            => $v('state'),
			'version'          => $us[1] ?? '',
			'revision'         => (int)$v('revision'),
			'cves'             => preg_split('/\s+/', $v('cves'), -1, PREG_SPLIT_NO_EMPTY),
			'changelog_from'   => $v('changelog_from'),
			'test_skip'        => $v('test_skip'),
			'upstream_release' => $v('upstream_release'),
			'patches'          => $patches,
		);
	}

	/** A recipe as compared: its comments, revision and date left out. */
	private static function normal(string $text): string {
		$keep = array();
		foreach (preg_split('/\n/', $text) as $l) {
			if ($l === '' || $l[0] === '#' || strpos($l, 'revision=') === 0 || strpos($l, 'date=') === 0) { continue; }
			$keep[] = $l;
		}
		return implode("\n", $keep);
	}

	/** Write the recipe folder whole, in place of the old one. '' or what went wrong. */
	private static function put(string $root, string $source, string $recipe, array $files): string {
		if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
			return 'could not make ' . $root;
		}
		$tmp = $root . '/.' . $source . '.new.' . getmypid();
		$old = $root . '/.' . $source . '.old.' . getmypid();
		self::run(array('rm', '-rf', $tmp, $old), 600);
		if (!@mkdir($tmp . '/patches', 0700, true)) {
			return 'could not make ' . $tmp;
		}
		$ok = file_put_contents($tmp . '/RECIPE', $recipe) !== false;
		foreach ($files as $name => $text) {
			$ok = $ok && file_put_contents($tmp . '/patches/' . $name, $text) !== false;
		}
		if (!$ok) {
			self::run(array('rm', '-rf', $tmp), 600);
			return 'could not write the recipe under ' . $tmp;
		}
		$dir = $root . '/' . $source;
		if (is_dir($dir) && !@rename($dir, $old)) {
			self::run(array('rm', '-rf', $tmp), 600);
			return 'could not move the old recipe aside';
		}
		if (!@rename($tmp, $dir)) {
			if (is_dir($old)) { @rename($old, $dir); }
			return 'could not put the new recipe in place';
		}
		self::run(array('rm', '-rf', $old), 600);
		return '';
	}

	/** The first binary package debian/control names: a recipe's changelog_from when nothing else names one. */
	private static function first_binary(string $tree): string {
		$control = is_file($tree . '/debian/control') ? (string)file_get_contents($tree . '/debian/control') : '';
		return preg_match('/^Package:\s*(\S+)/m', $control, $m) ? $m[1] : '';
	}

	/**
	 * Ubuntu's source from the build root (build_root.sh source), kept in
	 * $out until the base moves on: a source's older unpacked versions in
	 * $cache_root are removed.
	 */
	private static function default_provider(string $fixes_dir, ?string $cache_root): callable {
		return function (string $source, string $version, string $out) use ($fixes_dir, $cache_root) {
			if (!is_file($out . '/DSC_SHA256') || !is_dir($out . '/tree')) {
				$r = self::run(array('bash', $fixes_dir . '/build_root.sh', 'source', $source, $version, $out), self::SOURCE_TIMEOUT);
				if ($r['code'] !== 0) {
					$lines = preg_split('/\n/', trim($r['err'] . "\n" . $r['out']), -1, PREG_SPLIT_NO_EMPTY);
					return array('error' => "Ubuntu's source for {$source} {$version} could not be fetched: " . implode(' ', array_slice($lines, -3)));
				}
			}
			if ($cache_root !== null) {
				foreach (glob($cache_root . '/' . $source . '_*') ?: array() as $d) {
					if ($d !== $out) { self::run(array('rm', '-rf', $d), 600); }
				}
			}
			return array('dsc_sha256' => trim((string)@file_get_contents($out . '/DSC_SHA256')), 'tree' => $out . '/tree');
		};
	}

	/** One command, no shell, under a time limit. */
	private static function run(array $cmd, int $timeout): array {
		// Its error output joins its output: one pipe never waits on the other.
		$proc = proc_open(['timeout', (string)$timeout, ...$cmd], array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes,
			null, array('PATH' => '/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin', 'LC_ALL' => 'C'));
		if (!is_resource($proc)) {
			return array('code' => 127, 'out' => '', 'err' => 'could not run ' . $cmd[0]);
		}
		$out = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		return array('code' => proc_close($proc), 'out' => (string)$out, 'err' => '');
	}
}
?>
