<?php
/**
 * IncidentSourceFixAheadOfUbuntu - plane:fix_ahead_of_ubuntu: upstream has
 * fixed a serious hole in a package we run, Ubuntu has not shipped the fix on
 * 26.04, and no package fix of ours carries it yet
 * (specs/package_fixes_ahead_of_ubuntu.md WP5).
 *
 * Read from what the Watch Upstream Security Fixes task concluded
 * (UpstreamFixWatch) and the automatic runner's record (PackageFixAuto). Raised
 * on this management node's own node, and only where the automatic runner
 * issues the package fix channel (PackageFixAuto::role() 'issuer'): it is the
 * one box that acts on it. A site that mirrors the channel, or takes it, passes
 * on what that box builds, and nothing there can act.
 *
 * A fix found, being built, built and on its way out, waiting for upstream's
 * release or not rated yet is no incident: the runner's email tells of it
 * (package_fix.news) and the Fleet Security page shows where it is. An
 * incident means the build or the rollout failed:
 *
 *   - critical: a critical or high CVE whose build stopped for a person; whose
 *     build was pulled back from the test servers with none since; that is in
 *     Ubuntu's build while servers still run an older build of ours; or that
 *     the runner has not tried while it has finished no run in STALLED_SECONDS;
 *   - warning: Ubuntu's tracker, or a project's advisories, unread for six hours.
 *
 * Clears when Ubuntu's tracker shows every CVE it named released on 26.04,
 * an active recipe carries it, or the build is on its way again.
 *
 * @version 1.10 - a fix whose build another took the place of, and that the build on offer lacks, is one still to be tried
 * @version 1.9 - a pulled back fix stays raised while the build on offer does not carry it, as when the build before
 *                it is offered again
 * @version 1.8 - 'parts': each failed fix by name, so one that fails later is news on an incident someone ignored or
 *                snoozed for the fixes it had
 * @version 1.7 - an incident only when the build or the rollout failed (owner, 2026-12-18): a fix found, being built,
 *                on its way, waiting for upstream or not rated yet raises nothing; a build pulled back from the test
 *                servers and a runner that has finished no run in twelve hours are raised
 * @version 1.6 - an IncidentSourceWithoutAgent: still asked about a node whose agent moved away
 * @version 1.5 - a fix the runner found already in the release Ubuntu's build is on (in_ubuntu) is not listed once no
 *                machine is on an older build of ours; until then it is listed, critical (reviewer2 B2)
 * @version 1.4 - raised only where the runner issues the channel; says what the runner is doing about each fix (waiting
 *                for upstream's release, a person needed, not tried yet), and is a warning when nothing needs anyone (B9)
 * @version 1.3 - ImageMagick's name goes: it is not watched
 * @version 1.2 - quiet (IncidentSourceQuiet): it waits in the inbox, and the automatic runner emails what is new
 *                (specs/package_fixes_automatic.md WP5)
 * @version 1.1 - a driver's advisories unread for six hours is said in the blind warning (reviewer2 G4)
 * @version 1.0
 */
class IncidentSourceFixAheadOfUbuntu implements IncidentSourceQuiet, IncidentSourceWithoutAgent {

	const NAME = 'plane:fix_ahead_of_ubuntu';

	/**
	 * The runner starts every ten minutes and one run builds every package it
	 * was asked for (PHP with its tests takes hours on one processor): with a fix not tried and
	 * no run finished in this long, the runner is not running or cannot finish.
	 */
	const STALLED_SECONDS = 43200;

	/** The names people know the source packages by. */
	const NAMES = array('php' => 'PHP', 'postgresql' => 'PostgreSQL', 'openssl' => 'OpenSSL', 'apache2' => 'Apache',
		'postfix' => 'Postfix', 'openssh' => 'OpenSSH', 'curl' => 'curl', 'libxml2' => 'libxml2', 'glibc' => 'the C library (glibc)');

	/** "php8.5" -> "PHP 8.5", "postgresql-18" -> "PostgreSQL 18"; an unknown source is its own name. */
	public static function package_name(string $source): string {
		if (preg_match('/^([a-z][a-z0-9]*?)-?([0-9][0-9.]*)?$/', $source, $m) && isset(self::NAMES[$m[1]])) {
			return self::NAMES[$m[1]] . (($m[2] ?? '') !== '' ? ' ' . $m[2] : '');
		}
		return self::NAMES[$source] ?? $source;
	}

	/**
	 * One line per package: "PHP 8.5: 1 critical (CVE-2026-115560)",
	 * "PostgreSQL 18: 38 high (CVE-2026-116304, ... and 33 more)".
	 */
	public static function package_lines(array $items): array {
		$by = array();
		foreach ($items as $u) {
			$by[$u['source']][$u['rating'] !== '' ? $u['rating'] : 'not rated yet'][] = $u['cve'];
		}
		ksort($by);
		$out = array();
		foreach ($by as $source => $ratings) {
			$parts = array();
			foreach (array('critical', 'high', 'not rated yet') as $r) {
				if (empty($ratings[$r])) { continue; }
				$ids = $ratings[$r];
				$shown = array_slice($ids, 0, 5);
				$parts[] = count($ids) . ' ' . $r . ' (' . implode(', ', $shown) . (count($ids) > 5 ? ', and ' . (count($ids) - 5) . ' more' : '') . ')';
			}
			$out[] = self::package_name($source) . ': ' . implode('; ', $parts);
		}
		return $out;
	}

	/** The title's package list: "PHP 8.5 (1 critical), PostgreSQL 18 (38 high)". */
	private static function title_list(array $items): string {
		$by = array();
		foreach ($items as $u) {
			$by[$u['source']][$u['rating']] = ($by[$u['source']][$u['rating']] ?? 0) + 1;
		}
		ksort($by);
		$parts = array();
		foreach ($by as $source => $counts) {
			$c = array();
			foreach (array('critical', 'high') as $r) {
				if (!empty($counts[$r])) { $c[] = $counts[$r] . ' ' . $r; }
			}
			$parts[] = self::package_name($source) . ($c ? ' (' . implode(', ', $c) . ')' : '');
		}
		return implode(', ', $parts);
	}

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node, ?int $now = null): ?array {
		if (!ReleaseLogWatch::isSelf($node) || PackageFixAuto::role() !== 'issuer') {
			return null;
		}
		$runner = PackageFixAuto::state();
		return self::from_state(UpstreamFixWatch::state(), $now ?? time(), (array)($runner['attempts'] ?? array()), $runner);
	}

	/**
	 * What the runner is doing about each fix to build, from its attempts
	 * ('source CVE' => attempt): 'waiting' (for upstream's release), 'person',
	 * 'held', 'pulled' (built, then pulled back from the test servers, and no
	 * build on offer since carries it), 'built' (on its way out),
	 * 'untried'. Each group's lines are per package. $runner: the runner's
	 * record, for 'pulled'; without it a built fix is on its way.
	 */
	public static function runner_groups(array $build, array $attempts, array $runner = array()): array {
		$g = array('waiting' => array(), 'person' => array(), 'built' => array(), 'untried' => array(), 'held' => array(), 'pulled' => array());
		foreach ($build as $u) {
			$a = $attempts[$u['source'] . ' ' . $u['cve']] ?? null;
			$st = is_array($a) ? (string)($a['status'] ?? '') : '';
			if ($st === 'waiting_release') {
				$label = self::package_name($u['source']) . ' ' . (string)($a['release'] ?? '');
				$g['waiting'][$label][] = $u['cve'];
			} elseif ($st === 'needs_person') {
				$g['person'][self::package_name($u['source'])][] = $u['cve'];
			} elseif ($st === 'in_ubuntu') {
				$g['held'][self::package_name($u['source'])][] = $u['cve'];
			} elseif ($st === 'built' || $st === 'carried') {
				// On its way only while the build on offer names it: after a
				// withdrawal that is the build before, or none. One another
				// build took the place of is to be tried again.
				$standing = $runner ? PackageFixAuto::builtStanding($a, $u['source'], $u['cve'], (array)($runner['automatic'] ?? array()), $runner) : '';
				$group = array('pulled' => 'pulled', 'lapsed' => 'untried')[$standing] ?? 'built';
				$g[$group][self::package_name($u['source'])][] = $u['cve'];
			} else {
				$g['untried'][self::package_name($u['source'])][] = $u['cve'];
			}
		}
		return $g;
	}

	/** "OpenSSL 3.5.10: CVE-1, CVE-2" per package, five ids shown. */
	private static function group_lines(array $by): string {
		$out = array();
		foreach ($by as $label => $ids) {
			$out[] = trim($label) . ': ' . implode(', ', array_slice($ids, 0, 5)) . (count($ids) > 5 ? ', and ' . (count($ids) - 5) . ' more' : '');
		}
		return implode("\n", $out);
	}

	/**
	 * The incident the watch's stored state calls for, or null. Pure.
	 * $attempts: the runner's, 'source CVE' => attempt. $runner: the runner's
	 * whole record (PackageFixAuto::state()), read for what was pulled back and
	 * when it last finished a run; null where there is no runner to judge.
	 */
	public static function from_state(array $state, int $now, array $attempts = array(), ?array $runner = null): ?array {
		if (!$state) {
			return null;
		}
		$c = UpstreamFixWatch::conclusions($state, $now);
		// A fix the upstream release Ubuntu's build is on already carries is
		// shipped, whatever Ubuntu's tracker says yet (the runner found it
		// there): settled once no machine is still on an older build of ours,
		// which lacks it (reviewer2 B2); listed until then. One that build of ours
		// closed itself (the record's 'settled') is closed on them either way.
		$c['build'] = array_values(array_filter($c['build'], function ($u) use ($attempts, $state, $now, $runner) {
			$key = $u['source'] . ' ' . $u['cve'];
			return (string)($attempts[$key]['status'] ?? '') !== 'in_ubuntu'
				|| (!isset($runner['settled'][$key]) && UpstreamFixWatch::heldOnOurs($state, $u['source'], $now));
		}));
		$line = function ($u) {
			return $u['cve'] . ': ' . self::package_name($u['source']) . ', '
				. ($u['rating'] !== '' ? $u['rating'] . ' (' . $u['rated_by'] . '\'s rating)' : 'not rated yet')
				. ($u['upstream_fixed'] === true && $u['fixed_in'] !== '' ? ', fixed upstream in ' . $u['fixed_in'] : '')
				. '; Ubuntu: ' . $u['status']
				. ($u['advisory'] !== '' ? '; ' . $u['advisory'] : '');
		};
		$g = self::runner_groups($c['build'], $attempts, (array)$runner);
		// Not tried, and the runner has finished no run in hours: it is not
		// running, or cannot finish. Tried or not, a fix it is still to pick up
		// or is building raises nothing.
		$last_run = (int)($runner['last_run'] ?? 0);
		$stalled = $runner !== null && $g['untried'] && $now - $last_run > self::STALLED_SECONDS;
		if ($g['person'] || $g['held'] || $g['pulled'] || $stalled) {
			$failed_names = array();
			foreach (array('person', 'held', 'pulled') + ($stalled ? array(3 => 'untried') : array()) as $k) {
				foreach (array_keys($g[$k]) as $name) { $failed_names[$name] = true; }
			}
			// The incident is about the packages something failed for; what
			// else is on its way is on the Fleet Security page.
			$failed = array_values(array_filter($c['build'], function ($u) use ($failed_names) {
				return isset($failed_names[self::package_name($u['source'])]);
			}));
			$n = count($failed);
			$happens = array();
			if ($g['person']) {
				$happens[] = 'The build stopped, and a person is needed (Fleet Security says why):' . "\n" . self::group_lines($g['person']);
			}
			if ($g['pulled']) {
				$happens[] = 'Built, then pulled back after it failed on the test servers; no build with it is offered. '
					. 'Fleet Security says what failed, and has Try again:' . "\n" . self::group_lines($g['pulled']);
			}
			if ($g['held']) {
				$happens[] = 'In Ubuntu\'s own build, but servers still run our older build, which lacks it, until each hands it back '
					. 'to Ubuntu\'s (Fleet Security says why it has not):' . "\n" . self::group_lines($g['held']);
			}
			if ($stalled) {
				$happens[] = 'Not tried: the automatic builder '
					. ($last_run > 0 ? 'last finished a run ' . (int)floor(($now - $last_run) / 3600) . ' hours ago' : 'has never finished a run')
					. '. It starts every ten minutes (joinery-package-fix-auto.timer on this server):' . "\n" . self::group_lines($g['untried']);
			}
			return array(
				'title'    => 'Our build of ' . self::title_list($failed) . ' failed: ' . $n . ' security fix' . ($n === 1 ? '' : 'es') . ' Ubuntu has not shipped yet',
				'severity' => IncidentRecord::SEVERITY_CRITICAL,
				'detail'   => array(
					'What this is'  => 'These projects published security fixes that Ubuntu has not put in its 26.04 packages yet. '
						. 'We build the fixed package ourselves, and that build or its rollout did not go through, '
						. 'so servers still run the unfixed versions.',
					'Packages'      => implode("\n", self::package_lines($failed)),
					'What happens'  => implode("\n\n", $happens),
					'Each fix'      => implode("\n", array_map($line, array_slice($failed, 0, 30)))
						. ($n > 30 ? "\n...and " . ($n - 30) . ' more' : ''),
					'Clears'        => 'when our build is on its way again, or Ubuntu ships each fix',
				),
				// One incident holds every failed fix: named, so one that joins
				// an ignored or snoozed incident is told (IncidentReconciler::grew()).
				'parts'    => array_map(function ($u) { return self::package_name($u['source']) . ' ' . $u['cve']; }, $failed),
			);
		}
		if ($c['blind'] || $c['driver_errors']) {
			$since = array();
			foreach ($c['blind'] as $source => $t) {
				$since[] = $source . ': Ubuntu\'s tracker' . ($t > 0 ? ' (last read ' . gmdate('Y-m-d H:i', $t) . ' UTC)' : ' (never read)');
			}
			foreach ($c['driver_errors'] as $label => $t) {
				$since[] = $label . '\'s own advisories' . ($t > 0 ? ' (last read ' . gmdate('Y-m-d H:i', $t) . ' UTC)' : ' (never read)');
			}
			$what = array();
			if ($c['blind']) { $what[] = 'Ubuntu\'s CVE tracker for ' . implode(', ', array_keys($c['blind'])); }
			if ($c['driver_errors']) { $what[] = implode(', ', array_keys($c['driver_errors'])) . '\'s own advisories'; }
			return array(
				'title'    => implode(' and ', $what) . ' not read in six hours',
				'severity' => IncidentRecord::SEVERITY_WARNING,
				'detail'   => array(
					'Sources' => implode("\n", $since),
					'Why'     => 'A fix upstream ships for these is not seen until the tracker answers again.',
					'Look'    => 'the Watch Upstream Security Fixes task\'s last message, under Scheduled Tasks',
				),
			);
		}
		return null;
	}

	public function cleared_text(ManagedNode $node): string {
		return 'Every critical or high security fix for a package we run is in Ubuntu\'s 26.04 build, or in our own.';
	}
}
?>
