<?php
/**
 * SetupProgressReport — how far the setup wizard has got, recorded for this
 * site's management node (specs/wizard_help_from_getjoinery.md, section 3).
 *
 * A management node learns a node's facts from what its agent reads out of the
 * database, without running PHP, so the wizard's progress reaches it only as a
 * recorded result: the setting setup_progress_report, which the agent carries
 * on every poll as setup_progress. It holds step keys and closed-set words and
 * nothing else: no copy, no install-record text, no names. It is not a log, so
 * it rides the connection itself, not the owner's log switch.
 *
 * Shape: {"checked": "Y-m-d H:i:s", "steps": [{"key", "state"}], "install": [{"key", "outcome"}]}
 *   state:   done (green), partly (amber), skipped (answered "not now"), open
 *   outcome: the install record's own word (InstallReport): done, partial, failed, skipped
 *
 * Steps are read for the site's owner: the oldest live person at permission
 * 10. A step that judges itself by the request it is shown on
 * ('report_from_request', the Secure connection step: green means this
 * request arrived encrypted) keeps its last recorded state when the report is
 * built outside a web request, since a scheduled task has no request to judge.
 *
 * @version 1.0
 */
class SetupProgressReport {

	/** The setting the report lives in (settings.json). */
	const SETTING = 'setup_progress_report';

	const STATES = array('done', 'partly', 'skipped', 'open');
	const OUTCOMES = array('done', 'partial', 'failed', 'skipped');
	const STEPS_MAX = 40;
	const INSTALL_MAX = 20;

	/**
	 * Build the report now. $owner names the person whose steps are read
	 * (tests); by default the site's owner. $previous is the last recorded
	 * report, consulted only for a request-bound step outside a web request.
	 */
	public static function build(?User $owner = null, ?array $previous = null): array {
		$owner = $owner ?? self::owner();
		$in_request = PHP_SAPI !== 'cli';
		$before = array();
		foreach ((array)($previous['steps'] ?? array()) as $row) {
			if (is_array($row) && isset($row['key'], $row['state'])) {
				$before[(string)$row['key']] = (string)$row['state'];
			}
		}

		$steps = array();
		foreach (SetupSteps::steps() as $step) {
			if (count($steps) >= self::STEPS_MAX) {
				break;
			}
			$key = (string)($step['key'] ?? '');
			if ($key === '') {
				continue;
			}
			if (isset($step['active'])) {
				try {
					if (!call_user_func($step['active'], $owner)) {
						continue;
					}
				} catch (Throwable $e) {
					error_log('SetupProgressReport: active predicate for "' . $key . '" threw: ' . $e->getMessage());
					continue;
				}
			}
			if (!empty($step['report_from_request']) && !$in_request) {
				if (isset($before[$key])) {
					$steps[] = array('key' => $key, 'state' => $before[$key]);
				}
				continue;
			}
			$steps[] = array('key' => $key, 'state' => self::stateOf($step, $owner));
		}

		$install = array();
		foreach (InstallReport::outcomes() as $key => $row) {
			if (count($install) >= self::INSTALL_MAX) {
				break;
			}
			$outcome = (string)($row['outcome'] ?? '');
			if (in_array($outcome, self::OUTCOMES, true)) {
				$install[] = array('key' => (string)$key, 'outcome' => $outcome);
			}
		}

		return array('checked' => gmdate('Y-m-d H:i:s'), 'steps' => $steps, 'install' => $install);
	}

	/** One step's state for the owner, in the report's words. */
	public static function stateOf(array $step, ?User $owner): string {
		if (SetupSteps::isDeclinedOnly($step, $owner)) {
			return 'skipped';
		}
		$status = SetupSteps::statusFor($step, $owner);
		if ($status === SetupSteps::STATUS_GREEN) {
			return 'done';
		}
		if ($status === SetupSteps::STATUS_AMBER) {
			return 'partly';
		}
		if (!empty($step['decision'])) {
			$user_id = ($step['decision'] === 'user' && $owner) ? (int)$owner->key : NULL;
			if (SetupSteps::hasDecision((string)$step['key'], $user_id)) {
				return 'skipped';
			}
		}
		return 'open';
	}

	/**
	 * Build and store the report, writing only when the steps or the install
	 * lines changed (the time alone is not a change). Never throws: a report
	 * that cannot be built leaves the last one in place.
	 */
	public static function record(): void {
		try {
			$previous = self::stored();
			$report = self::build(null, $previous);
			if ($previous !== null
					&& ($previous['steps'] ?? null) === $report['steps']
					&& ($previous['install'] ?? null) === $report['install']) {
				return;
			}
			Setting::put(self::SETTING, json_encode($report, JSON_UNESCAPED_SLASHES));
		} catch (Throwable $e) {
			error_log('SetupProgressReport: not recorded: ' . $e->getMessage());
		}
	}

	/** The recorded report, or null when there is none or it does not parse. */
	public static function stored(): ?array {
		$raw = (string)Globalvars::get_instance()->get_setting(self::SETTING, true, true);
		if ($raw === '') {
			return null;
		}
		$report = json_decode($raw, true);
		return is_array($report) ? $report : null;
	}

	/** The site's owner: the oldest live person (not a machine account) at permission 10, or null. */
	public static function owner(): ?User {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT usr_user_id FROM usr_users WHERE usr_permission >= 10 AND usr_delete_time IS NULL'
			. ' AND usr_is_machine IS NOT TRUE ORDER BY usr_user_id LIMIT 1');
		$q->execute();
		$id = (int)$q->fetchColumn();
		return $id > 0 ? new User($id, TRUE) : null;
	}
}
