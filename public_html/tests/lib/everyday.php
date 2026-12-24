<?php
/**
 * Everyday suites, slow suites, and the budget the everyday ones share.
 *
 * What makes the tests take long is minutes, not the number of suites: a few
 * dozen long ones hold most of the work. So a suite is one of two kinds.
 *
 *   everyday  runs whenever a change can reach it (--changed, --mine)
 *   slow      says `slow: true` in its header. It runs in a run of a whole tier
 *             (the night run, the run before a publish), when a run names it
 *             (--only, --filter, --slow), and when the change is to the suite's
 *             own file or to something its covers: names directly
 *             (everyday_names_directly()). Any other scoped run leaves it out and
 *             says so.
 *
 * Two limits keep the everyday ones quick:
 *
 *   EVERYDAY_SUITE_S     the longest one of them may take
 *   EVERYDAY_BUDGET_MIN  the longest all of them together may take, in minutes of
 *                        test work (each suite's time added up, not the clock)
 *
 * The runs a commit waits for enforce them (everyday_refusals()): a change
 * may not leave a suite of its own over the first limit, and while the total is
 * over the second it may not bring in more test time than it takes out. A run of a
 * whole tier only reports, since neither the night run nor a publish can shorten a test.
 *
 * Times come from the coverage map: the last EVERYDAY_TIMES_KEPT passes of each
 * suite, taken on this machine. A busy machine makes a time longer and nothing
 * makes one shorter, so a suite's time is its quickest pass, in the total too: the
 * total moves when tests do, not with what else the machine was doing.
 *
 * @version 1.1 - a pattern over the files whose names begin alike (includes/Sandbox*.php) names its subject; the suites
 *                of a feature that is off by default are slow whatever they take (EVERYDAY_SET_ASIDE)
 * @version 1.0
 */

/** The longest an everyday suite may take, in seconds. */
const EVERYDAY_SUITE_S = 10;
/** The longest all everyday suites together may take, in minutes of test work. */
const EVERYDAY_BUDGET_MIN = 30;
/** How many passes of a suite are remembered. */
const EVERYDAY_TIMES_KEPT = 5;
/** From this many passes on, a suite over the limit is over it; with fewer, one twice over it. */
const EVERYDAY_SURE_FROM = 3;
/** Above this share of everyday suites with no time on record, the total says nothing. */
const EVERYDAY_UNTIMED_SHARE = 0.1;
/** Everyday suites that may take longer, with why neither being slow nor being quicker is open to them. */
const EVERYDAY_LONG = array(
	'tests/unit/undefined_variables_test.php' => 'it reads the edited files, so a night run on a commit has nothing for it to read; the time is Psalm learning the classes',
);
/** What a night run may leave untested on the machine it runs on, with why. Anything else it leaves out is a failed night. */
const EVERYDAY_NIGHT_WITHOUT = array(
	'tests/schema/db_role_ownership_test.php' => 'the test connection is not a superuser; the live rehearsal covers it',
	'tests/security/unseal_daemon_gate.sh' => 'the machine runs no unseal daemon',
);
/** Needs that hang on another machine, an outside account, root or a feature the platform does not offer: a night may go without them. */
const EVERYDAY_NIGHT_NEEDS = array('root', 'macmini', 'test-cloud', 'stripe-test-keys', 'mailgun', 'b2', 'data-root-encryption');
/** Suites that are slow whatever they take, by how their path begins, with why. */
const EVERYDAY_SET_ASIDE = array(
	'tests/functional/sandbox/' => 'sandboxed plugins are experimental and off by default: their suites run when their code changes',
	'tests/unit/sandbox_' => 'the same',
);
/** The tiers a change is tested with. */
const EVERYDAY_TIERS = array('safe', 'db', 'test-db');
/** A glob for all of one of these is no more a suite's subject than any other file. */
const EVERYDAY_WIDE = array('public_html', 'public_html/plugins', 'public_html/tests', 'maintenance_scripts');
/** The folders all code lies in. A pattern that starts in one of these reads the text of every file there; it tests none of them. */
const EVERYDAY_SCANNED = array('', 'public_html', 'public_html/adm', 'public_html/data', 'public_html/includes', 'public_html/logic', 'public_html/plugins',
	'public_html/tests', 'public_html/theme', 'public_html/utils', 'public_html/views', 'maintenance_scripts', 'maintenance_scripts/install_tools');

/** Is this suite (from public_html) slow whatever it takes? */
function everyday_set_aside(string $rel): bool {
	foreach (EVERYDAY_SET_ASIDE as $begins => $why) if (strpos($rel, $begins) === 0) return true;
	return false;
}

/** Is a suite with this header one of the everyday ones? */
function everyday_counts(array $meta): bool {
	return in_array($meta['tier'] ?? '', EVERYDAY_TIERS, true) && ($meta['env'] ?? '') !== 'prod-verify' && empty($meta['slow']);
}

/**
 * Does this covers glob name its subject: one file, one whole folder
 * (`sync/**`), or the files of one folder whose names begin alike
 * (`includes/Sandbox*.php`)? A pattern that picks files out of folders
 * (`views/*.php`) does not, and neither does a folder everything is in.
 */
function everyday_names_directly(string $glob): bool {
	if (preg_match('#^[^*?\[]*/[A-Za-z0-9_-]{4,}\*[^*?\[/]*$#', $glob)) return true;
	$folder = substr($glob, -3) === '/**' ? substr($glob, 0, -3) : $glob;
	return strpbrk($folder, '*?[') === false && !in_array($folder, EVERYDAY_WIDE, true);
}

/**
 * Is a slow suite named by this change: its own file, or something its covers
 * names directly?
 *
 * @param string $path the suite, from the site root
 * @param array $code_unchanged changed path => true where only comments and layout differ
 */
function everyday_is_named(string $path, array $meta, array $changed, array $code_unchanged): bool {
	if (in_array($path, $changed, true)) return true;
	$globs = array_filter($meta['covers'] ?? array(), 'everyday_names_directly');
	foreach ($changed as $c) {
		if (isset($code_unchanged[$c])) continue;
		foreach ($globs as $g) {
			if (coverage_glob_match($g, $c)) return true;
		}
	}
	return false;
}

/**
 * Split the suites a change selected into the ones to run and the slow ones
 * left for a run of a whole tier, as [run, left].
 */
function everyday_split(array $records, array $changed, array $code_unchanged, string $root): array {
	$run = $left = array();
	foreach ($records as $d) {
		if (empty($d['meta']['slow']) || everyday_is_named('public_html/' . harness_rel($d['path'], $root), $d['meta'], $changed, $code_unchanged)) $run[] = $d;
		else $left[] = $d;
	}
	return array($run, $left);
}

/** Does this covers glob only scan: is it a pattern over a folder all code lies in? */
function everyday_scans(string $glob): bool {
	$fixed = substr($glob, 0, strcspn($glob, '*?['));
	return $fixed !== $glob && in_array(rtrim(substr($fixed, 0, (int)strrpos($fixed, '/')), '/'), EVERYDAY_SCANNED, true);
}

/**
 * Which of these files does a suite test: its own, those it loaded when it last ran, and
 * those its covers names. A scan is no test: a rule about how source is written holds for
 * a page nobody opened. Neither is a suite that runs because it might ask for the page.
 *
 * @param mixed $entry the suite's entry in the coverage map
 */
function everyday_tests(string $path, array $meta, $entry, array $files): array {
	$entry = is_array($entry) ? $entry : array();
	$tested = array_intersect($files, array($path));
	$tested += array_intersect($files, $entry['files'] ?? array());
	$globs = array_filter(array_unique(array_merge($meta['covers'] ?? array(), $entry['covers'] ?? array())), function ($g) { return !everyday_scans($g); });
	foreach (array_diff_key($files, $tested) as $k => $f) {
		foreach ($globs as $g) if (coverage_glob_match($g, $f)) { $tested[$k] = $f; break; }
	}
	return $tested;
}

/**
 * The changed files that only slow suites test which this run leaves out: they went
 * untested, whatever the suites that ran say.
 *
 * @param array $declared the whole estate's discovery records
 * @param array $map the coverage map
 */
function everyday_only_slow(array $declared, array $changed, array $code_unchanged, array $map, string $root): array {
	list($run, $left) = everyday_split($declared, $changed, $code_unchanged, $root);
	$ask = array_filter($changed, function ($c) use ($code_unchanged) { return !isset($code_unchanged[$c]) && substr($c, -3) !== '.md'; });
	$tested = function (array $records, array $files) use ($map, $root) {
		$found = array();
		foreach ($records as $d) {
			$path = 'public_html/' . harness_rel($d['path'], $root);
			$found += everyday_tests($path, $d['meta'], $map[$path] ?? null, array_diff_key($files, $found));
		}
		return $found;
	};
	$quick = $left ? $tested(array_filter($run, function ($d) { return in_array($d['meta']['tier'] ?? '', EVERYDAY_TIERS, true); }), $ask) : $ask;
	return array_values($tested($left, array_diff_key($ask, $quick)));
}

/**
 * The times a map entry keeps, with one more pass: [md5 of the test file, [ms, ...]].
 * Another version of the test starts its own list.
 *
 * @param mixed $kept what the entry holds
 */
function everyday_times_add($kept, string $version, int $ms): array {
	$times = is_array($kept) && ($kept[0] ?? '') === $version ? (array)($kept[1] ?? array()) : array();
	$times[] = $ms;
	return array($version, array_slice($times, -EVERYDAY_TIMES_KEPT));
}

/** A map entry's times as ['quickest' => s, 'passes' => n], or null with none. */
function everyday_time($entry): ?array {
	$times = is_array($entry) ? (array)($entry['times'][1] ?? array()) : array();
	return $times ? array('quickest' => (float)min($times) / 1000, 'passes' => count($times)) : null;
}

/** Is a suite that took this surely over the limit, however busy the machine was? */
function everyday_is_over(array $time): bool {
	return $time['quickest'] > ($time['passes'] >= EVERYDAY_SURE_FROM ? 1 : 2) * EVERYDAY_SUITE_S;
}

/**
 * Is this earlier pass one a scoped run should take again and not borrow? It times the
 * everyday suites its change touched, and a time over the limit, taken while the machine
 * was busy, could never be cleared by a pass that is lent.
 *
 * @param string $rel the suite, from public_html
 * @param array $changed changed paths, from the site root
 */
function everyday_time_again(string $rel, array $meta, array $changed, int $ms): bool {
	return $ms > EVERYDAY_SUITE_S * 1000 && everyday_counts($meta) && !isset(EVERYDAY_LONG[$rel]) && in_array('public_html/' . $rel, $changed, true);
}

/**
 * Where the estate stands against the two limits.
 *
 * @param array $declared discovery records
 * @param array $map the coverage map
 * @return array{suites: int, minutes: float, untimed: int, known: bool, slow_suites: int, slow_minutes: float, over: array, once: array, quick: array}
 *         over: everyday suites surely over the limit, path => seconds; once: over it so far, on
 *         too few passes to be sure; quick: slow
 *         suites that take less than half of it, path => seconds; known: whether enough
 *         suites have a time for the total to be judged
 */
function everyday_state(array $declared, array $map, string $root): array {
	$s = array('suites' => 0, 'minutes' => 0.0, 'untimed' => 0, 'known' => false, 'slow_suites' => 0, 'slow_minutes' => 0.0, 'over' => array(), 'once' => array(), 'quick' => array());
	foreach ($declared as $d) {
		$rel = harness_rel($d['path'], $root);
		$time = everyday_time($map['public_html/' . $rel] ?? null);
		if (everyday_counts($d['meta'])) {
			$s['suites']++;
			if ($time === null) { $s['untimed']++; continue; }
			$s['minutes'] += $time['quickest'] / 60;
			if ($time['quickest'] > EVERYDAY_SUITE_S && !isset(EVERYDAY_LONG[$rel])) $s[everyday_is_over($time) ? 'over' : 'once'][$rel] = $time['quickest'];
		} elseif (!empty($d['meta']['slow'])) {
			$s['slow_suites']++;
			if ($time === null) continue;
			$s['slow_minutes'] += $time['quickest'] / 60;
			if ($time['passes'] >= EVERYDAY_SURE_FROM && $time['quickest'] < EVERYDAY_SUITE_S / 2 && !everyday_set_aside($rel)) $s['quick'][$rel] = $time['quickest'];
		}
	}
	$s['known'] = $s['suites'] > 0 && $s['untimed'] <= $s['suites'] * EVERYDAY_UNTIMED_SHARE;
	arsort($s['over']);
	asort($s['quick']);
	return $s;
}

/** The state in one line. */
function everyday_summary(array $s): string {
	return 'Everyday tests: ' . $s['suites'] . ' suites, '
		. ($s['known'] ? sprintf('%.1f of the %d minutes they may take', $s['minutes'], EVERYDAY_BUDGET_MIN)
			: $s['untimed'] . ' of them not timed on this machine yet, so the ' . EVERYDAY_BUDGET_MIN . ' minutes they may take are not checked')
		. '. Slow tests: ' . $s['slow_suites'] . sprintf(', %.0f minutes.', $s['slow_minutes']);
}

/**
 * The test time a change moves: what the everyday suites it adds take, and what
 * the ones it removes or makes slow took, each path => seconds. A suite that stays an
 * everyday one is in neither, whatever its time does: one time is too rough to compare.
 * Nor is one whose file only got another name; its header's name says it is the same.
 *
 * @param array $changed changed paths, from the site root
 * @param callable $before the header a path had before the change, or null: fn(string $path): ?array
 */
function everyday_moved(array $changed, array $declared, array $map, string $root, callable $before): array {
	$now = array();
	foreach ($declared as $d) $now['public_html/' . harness_rel($d['path'], $root)] = $d['meta'];
	$moved = $names = array('in' => array(), 'out' => array());
	foreach ($changed as $c) {
		if (!preg_match('#^public_html/(plugins/[^/]+/)?tests/#', $c)) continue;
		$had = $before($c);
		$was = $had !== null && everyday_counts($had);
		$is = isset($now[$c]) && everyday_counts($now[$c]);
		if ($was === $is) continue;
		$rel = substr($c, strlen('public_html/'));
		$moved[$is ? 'in' : 'out'][$rel] = everyday_time($map[$c] ?? null)['quickest'] ?? 0.0;
		$names[$is ? 'in' : 'out'][$rel] = ($is ? $now[$c] : $had)['name'] ?? $rel;
	}
	foreach ($names['in'] as $rel => $name) {
		$from = array_search($name, $names['out'], true);
		if ($from === false) continue;
		unset($moved['in'][$rel], $moved['out'][$from], $names['out'][$from]);
	}
	return $moved;
}

/**
 * Why a change may not go in as it is, one line for each reason; empty when it may.
 *
 * @param array $changed changed paths, from the site root
 * @param array $state from everyday_state(), after this run's times were added
 * @param array $moved from everyday_moved()
 */
function everyday_refusals(array $changed, array $state, array $moved): array {
	$no = array();
	foreach ($state['over'] as $rel => $seconds) {
		if (!in_array('public_html/' . $rel, $changed, true)) continue;
		$no[] = sprintf('%s takes %.0f s and an everyday suite may take %d: make it quicker, or say slow: true in its header and name what it tests in covers: (if the machine was busy, run it again)', $rel, $seconds, EVERYDAY_SUITE_S);
	}
	$in = array_sum($moved['in']);
	$out = array_sum($moved['out']);
	if ($state['known'] && $state['minutes'] > EVERYDAY_BUDGET_MIN && $in > $out) {
		arsort($moved['in']);
		$names = array();
		foreach (array_slice($moved['in'], 0, 5, true) as $rel => $seconds) $names[] = sprintf('%s (%.1f s)', $rel, $seconds);
		$no[] = sprintf('the everyday suites take %.1f minutes together and may take %d, and this change adds %.1f s of tests and takes out %.1f: %s%s. Remove, merge or shorten at least as much as it adds (if the machine was busy, run it again with --fresh)',
			$state['minutes'], EVERYDAY_BUDGET_MIN, $in, $out, implode(', ', $names), count($moved['in']) > 5 ? ' and ' . (count($moved['in']) - 5) . ' more' : '');
	}
	return $no;
}

// ---------------------------------------------------------------------------
// What the last run of everything found
// ---------------------------------------------------------------------------

/** The file that says what the last run of everything on a commit found. */
function everyday_last_full_path(string $gate_dir): string {
	return $gate_dir . '/last_full.json';
}

/** ['commit','started','tests','failed' => [path, ...]] of that run, or null. */
function everyday_last_full(string $gate_dir): ?array {
	$last = json_decode((string)@file_get_contents(everyday_last_full_path($gate_dir)), true);
	return is_array($last) && isset($last['failed'], $last['started']) ? $last : null;
}

function everyday_last_full_write(string $gate_dir, array $last): void {
	$tmp = @tempnam($gate_dir, 'last-full-');
	if ($tmp === false) return;
	if (@file_put_contents($tmp, json_encode($last)) !== false && @rename($tmp, everyday_last_full_path($gate_dir))) @chmod(everyday_last_full_path($gate_dir), 0664);
	else @unlink($tmp);
}
