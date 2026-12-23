<?php
/**
 * IncidentSourceSecurityFixPending - plane:security_fix_pending: a security fix
 * has waited longer than it should on a machine (specs/fleet_security_patching.md
 * WP6), as its hourly check reports it (host_report's security_pending).
 *
 * A machine installs a critical fix at once (Q2: PHP, Apache, OpenSSL,
 * PostgreSQL) and every other fix at night, so a fix only waits by
 * something going wrong. This raises, most serious first:
 *
 *   - a critical fix (not the kernel) still waiting at the next hourly look:
 *     the at-once install did not take it (critical);
 *   - any fix still waiting a day after it was first seen, the kernel's
 *     included: the nightly
 *     updates did not take it (a full /boot is the classic kernel case); the
 *     reboot after a kernel fix is a person's choice, and its wait shows on
 *     the node page and the fleet page, not here (warning);
 *   - no check for fixes has passed in three hours on a machine whose hourly
 *     check is on (warning);
 *   - the checks pass, but for three hours none could refresh every package
 *     list (warning): a fix the lists do not name is not seen. One refresh that
 *     failed is nothing: the next hour tries again.
 *
 * A wait runs from when the machine first saw the fix to when it last looked
 * (the report's checked_at), never to when the plane reads the report: a
 * report sent between seeing a fix and installing it at once is read for an
 * hour, until the next report, though the fix was installed a minute later.
 * A machine that stops looking is the third case.
 *
 * The third case reads the plane's clock, so it needs reports that keep
 * coming. One thing can stop them by design: on the site that publishes
 * releases, a host_report.sh committed after the last publish is not run by
 * the agent until the next publish re-signs the tree (mgn_script_trust
 * unpublished_file, a warning on the node page), when the agent holds no
 * signed copy of the last one to run instead. A report that showed the
 * check passing, on a node in that state, is a report that stopped, not a
 * check that stopped, and raises nothing (held_report()).
 *
 * Clears when a report shows none of these.
 *
 * @version 1.4 - package lists that could not all be refreshed for three hours are a warning (lists_failing_since): a
 *                machine that cannot reach a mirror counted no fix waiting
 * @version 1.3 - no "no look has passed" from a report held until this site's next publish: a host_report.sh
 *                commit froze the publishing box's report and raised it falsely three hours later (12-17)
 * @version 1.2 - a wait is measured to the machine's last look, not to the plane's clock: a report sent between
 *                seeing a critical fix and installing it raised a false critical an hour later (getjoinery 11-26)
 * @version 1.1 - a kernel package still waiting after a day is a nightly run that failed, and counts (reviewer2 G3)
 * @version 1.0
 */
class IncidentSourceSecurityFixPending implements IncidentSource {

	const NAME = 'plane:security_fix_pending';

	/**
	 * A critical fix still waiting at a look this long after it was first seen
	 * was missed by the at-once install: the next hourly look (hourly, spread
	 * over 15 minutes, so 45 to 75 minutes on).
	 */
	const CRITICAL_SECONDS = 2400;

	/** Any fix may wait this long: the nightly updates, and their spread. */
	const ANY_SECONDS = 93600;

	/** A check older than this has missed three hourly runs. */
	const STALE_SECONDS = 10800;

	const LOOK = 'on the machine, as root: bash maintenance_scripts/sysadmin_tools/security_check.sh status; journalctl -u joinery-security-check; /var/log/unattended-upgrades/unattended-upgrades.log';

	public function name(): string {
		return self::NAME;
	}

	/** The report's security_pending, or null where it has none to read. */
	public static function reading(ManagedNode $node): ?array {
		$report = $node->get('mgn_last_host_report');
		if (is_string($report)) {
			$report = json_decode($report, true);
		}
		if (!is_array($report)) {
			return null;
		}
		$r = JobResultProcessor::sanitise_host_report($report)['security_pending'] ?? null;
		return is_array($r) ? $r : null;
	}

	public function evaluate(ManagedNode $node, ?int $now = null): ?array {
		$r = self::reading($node);
		if ($r === null) {
			return null;
		}
		$now = $now ?? time();
		// The machine's last look; an older report without one is read at the plane's clock.
		$look = $r['checked_at'] !== '' ? strtotime($r['checked_at']) : false;
		$look = $look !== false ? min($look, $now) : $now;
		$critical = array();
		$old = array();
		foreach ($r['packages'] as $p) {
			$seen = $p['first_seen'] !== '' ? strtotime($p['first_seen']) : false;
			if ($seen === false) { continue; }
			$kernel = (bool)preg_match('/^linux-(image|modules)/', $p['package']);
			if ($p['critical'] && !$kernel && $look - $seen > self::CRITICAL_SECONDS) {
				$critical[] = $p['package'] . ' ' . $p['candidate'] . ' (waiting since ' . $p['first_seen'] . ')';
			} elseif ($look - $seen > self::ANY_SECONDS) {
				$old[] = $p['package'] . ' ' . $p['candidate'] . ' (waiting since ' . $p['first_seen'] . ')';
			}
		}
		$at_once = $r['at_once_at'] !== ''
			? 'The hourly check last installed at once at ' . $r['at_once_at'] . ($r['at_once_outcome'] !== '' ? ': ' . str_replace('_', ' ', $r['at_once_outcome']) : '') . '.'
			: 'The hourly check has not installed anything at once.';
		if ($critical) {
			return array(
				'title'    => count($critical) . ' critical security fix' . (count($critical) === 1 ? ' was' : 'es were') . ' still not installed at the next hourly check',
				'severity' => IncidentRecord::SEVERITY_CRITICAL,
				'detail'   => array(
					'Waiting' => implode('; ', array_slice($critical, 0, 10)),
					'What'    => $at_once,
					'Then'    => 'Install security updates now on the node page; its job says what stopped the install.',
					'Look'    => self::LOOK,
				),
			);
		}
		if ($old) {
			return array(
				'title'    => count($old) . ' security fix' . (count($old) === 1 ? '' : 'es') . ' waited over a day',
				'severity' => IncidentRecord::SEVERITY_WARNING,
				'detail'   => array(
					'Waiting' => implode('; ', array_slice($old, 0, 10)),
					'What'    => 'The nightly automatic updates did not install ' . (count($old) === 1 ? 'it' : 'them') . '.',
					'Then'    => 'Install security updates now on the node page; its job says what stopped the install.',
					'Look'    => self::LOOK,
				),
			);
		}
		if ($r['scheduled']) {
			$since = $r['checked_ok_at'] !== '' ? $r['checked_ok_at'] : $r['installed_at'];
			$t = $since !== '' ? strtotime($since) : false;
			if ($t !== false && $now - $t > self::STALE_SECONDS && !self::held_report($node, $t)) {
				return array(
					'title'    => 'No look for security fixes has passed since ' . $since,
					'severity' => IncidentRecord::SEVERITY_WARNING,
					'detail'   => array(
						'What' => $r['check'] === 'failed' && $r['check_error'] !== '' ? 'The last check failed: ' . $r['check_error'] : 'The hourly check has not run one that passed.',
						'Why'  => 'A fix that is not looked for is not installed at once.',
						'Look' => self::LOOK,
					),
				);
			}
			// Measured to the machine's last look, as a wait is.
			$failing = $r['lists_failing_since'] !== '' ? strtotime($r['lists_failing_since']) : false;
			if ($failing !== false && $look - $failing > self::STALE_SECONDS) {
				return array(
					'title'    => $r['lists_at'] !== '' ? 'The package lists have not all been refreshed since ' . $r['lists_at'] : 'The package lists have never all been fetched',
					'severity' => IncidentRecord::SEVERITY_WARNING,
					'detail'   => array(
						'What' => $r['lists_error'] !== '' ? $r['lists_error'] : 'The report did not say.',
						'Why'  => 'A fix is found only in lists that are up to date, so the number of fixes waiting may be too low.',
						'Then' => 'If its network or its DNS is at fault, mend that. If the address named above is gone for good, take that repository out of /etc/apt/sources.list.d.',
						'Look' => self::LOOK,
					),
				);
			}
		}
		return null;
	}

	/**
	 * Whether the node's last report is one held back until this site's next
	 * publish that showed the check passing when it was made: the node is in
	 * unpublished_file, and the last pass ($passed) was within STALE_SECONDS
	 * of the report. A report that already showed a stale check still raises.
	 */
	public static function held_report(ManagedNode $node, int $passed): bool {
		if ((string)$node->get('mgn_script_trust') !== 'unpublished_file') {
			return false;
		}
		$at = trim((string)$node->get('mgn_last_host_report_time'));
		$at = $at !== '' ? strtotime($at . ' UTC') : false;
		return $at !== false && $at - $passed <= self::STALE_SECONDS;
	}

	public function cleared_text(ManagedNode $node): string {
		// Said only where evaluate() held its tongue for this reason: the same test.
		$r = self::reading($node);
		$since = $r !== null && $r['scheduled'] ? ($r['checked_ok_at'] !== '' ? $r['checked_ok_at'] : $r['installed_at']) : '';
		$t = $since !== '' ? strtotime($since) : false;
		if ($t !== false && time() - $t > self::STALE_SECONDS && self::held_report($node, $t)) {
			return 'This site\'s host report is held until its next publish, because a script was changed here after the last one. The last report showed the hourly check passing.';
		}
		return 'The latest host report shows no security fix waiting past its time.';
	}
}
?>
