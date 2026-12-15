<?php
/**
 * SiteValidations — every check the settings pages' Run All Validations
 * buttons run, as functions, and the one gate their answers pass on the way
 * off the machine.
 *
 * A check answers a row: id, status (pass, warn, fail, skip), reason (one
 * word), detail (a list of words) and message (a sentence for the settings
 * page). The settings pages show the message. run() is the only way a row
 * leaves the site (the site_validations agent word, through
 * maintenance_scripts/sysadmin_tools/site_validations.php), and it rebuilds
 * each row from scratch: an id, a reason and detail words only from the
 * checking class's own declared lists, the status one of four words, and no
 * message. A row that breaks any of that leaves as fail / error with no
 * detail, so a check that put an account id, a domain or an exception's text
 * where a word belongs sends "error", never the value.
 *
 * The checking classes are named in CLASSES and nowhere else: nothing is
 * found in a directory or declared in a manifest, so only code the release
 * names can add a word to what leaves a node. A class whose plugin is off does
 * not resolve, and its checks are not run.
 *
 * A checking class declares, as a class constant of literal strings (CHECKS):
 *   id => ['reasons' => [...], 'detail' => [...], 'detail_keys' => [...]]
 * 'detail' lists the detail words; 'detail_keys' is an array whose KEYS are
 * detail words too (ProvisioningSetup::TASK_CLASSES: its keys are task class
 * names, its values labels that are never sent). Either may be another
 * class's constant that is itself literal strings; the site_validations_gate
 * test holds every CHECKS to that. Every check may also answer 'ok' and
 * 'error'. And it has run_check(string $id): array, answering the row's
 * status, reason, detail and message. A check that throws answers fail /
 * error.
 *
 * Nothing here writes. Each provider call a check makes is a read, listed in
 * specs/site_validations_report.md; PayPal's check mints an access token and
 * throws it away.
 *
 * @version 1.0 (specs/site_validations_report.md WP1)
 */
class SiteValidations {

	/** The checking classes, in the order their rows are listed. */
	const CLASSES = array('CoreValidations', 'StoreValidations', 'ServerManagerValidations');

	/** The four statuses, best first. */
	const STATUSES = array('pass', 'skip', 'warn', 'fail');

	/** Reasons every check may answer. */
	const COMMON_REASONS = array('ok', 'error');

	/** The answer line's marker, and its format number. */
	const LINE_PREFIX = 'VALIDATIONS=';
	const FORMAT_VERSION = 1;

	/** The ids run() itself may answer. */
	const RUN_ID = 'run';
	const UNKNOWN_ID = 'unknown_check';

	/**
	 * Every row, with its message, for the settings pages. $only: the ids to
	 * run (a page runs its own); null runs every check.
	 *
	 * @return array[] each: id, status, reason, detail, message
	 */
	public static function check_rows(?array $only = null): array {
		$rows = array();
		self::begin_run();
		foreach (self::classes() as $class) {
			foreach (array_keys($class::CHECKS) as $id) {
				if ($only !== null && !in_array($id, $only, true)) {
					continue;
				}
				$rows[] = self::run_one($class, $id);
			}
		}
		return $rows;
	}

	/** One row by id, with its message, for a page; null when no class here declares it. */
	public static function check_row(string $id): ?array {
		$rows = self::check_rows(array($id));
		return $rows ? $rows[0] : null;
	}

	/**
	 * Every check, gated: what may leave the site. Each row holds exactly id,
	 * status, reason and detail.
	 */
	public static function run(): array {
		$out = array();
		self::begin_run();
		foreach (self::classes() as $class) {
			$declared = $class::CHECKS;
			foreach (array_keys($declared) as $id) {
				$out[] = self::gate_row(self::run_one($class, $id), $declared, $id);
			}
		}
		return $out;
	}

	/**
	 * Hold one row to the declared lists, rebuilding it from scratch.
	 * $declared is the checking class's CHECKS; $expected_id the id the row
	 * was asked for (null: any id the class declares). Pure.
	 */
	public static function gate_row($row, array $declared, ?string $expected_id = null): array {
		$error = function ($id) {
			return array('id' => $id, 'status' => 'fail', 'reason' => 'error', 'detail' => array());
		};
		$id = is_array($row) ? ($row['id'] ?? null) : null;
		if (!is_string($id) || !array_key_exists($id, $declared) || ($expected_id !== null && $id !== $expected_id)) {
			return $error(self::UNKNOWN_ID);
		}
		$status = $row['status'] ?? null;
		if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
			return $error($id);
		}
		$reasons = array_merge(self::COMMON_REASONS, self::declared_list($declared[$id]['reasons'] ?? array()));
		$reason = $row['reason'] ?? null;
		if (!is_string($reason) || !in_array($reason, $reasons, true)) {
			return $error($id);
		}
		$allowed = self::detail_words($declared[$id]);
		$detail = $row['detail'] ?? array();
		if (!is_array($detail) || count($detail) > count($allowed)) {
			return $error($id);
		}
		$kept = array();
		foreach ($detail as $word) {
			if (!is_string($word) || !in_array($word, $allowed, true)) {
				return $error($id);
			}
			$kept[] = $word;
		}
		return array('id' => $id, 'status' => $status, 'reason' => $reason, 'detail' => $kept);
	}

	/** The detail words one declared check may use: 'detail' and the keys of 'detail_keys'. */
	public static function detail_words(array $spec): array {
		$words = self::declared_list($spec['detail'] ?? array());
		$keyed = $spec['detail_keys'] ?? array();
		foreach (is_array($keyed) ? array_keys($keyed) : array() as $key) {
			if (is_string($key)) {
				$words[] = $key;
			}
		}
		return array_values(array_unique($words));
	}

	/** The run's one answer line. */
	public static function format_output(array $gated_rows): string {
		return self::LINE_PREFIX . json_encode(array('version' => self::FORMAT_VERSION, 'checks' => array_values($gated_rows)),
			JSON_UNESCAPED_SLASHES) . "\n";
	}

	/** The line a run that could not finish prints. */
	public static function failed_run_output(): string {
		return self::format_output(array(array('id' => self::RUN_ID, 'status' => 'fail', 'reason' => 'error', 'detail' => array())));
	}

	/** A class that keeps answers within a run (one Stripe call for two checks) forgets the last run's. */
	private static function begin_run(): void {
		foreach (self::classes() as $class) {
			if (method_exists($class, 'begin_run')) {
				$class::begin_run();
			}
		}
	}

	/** The checking classes that resolve here: their plugin is on. */
	public static function classes(): array {
		$out = array();
		foreach (self::CLASSES as $class) {
			if (class_exists($class)) {
				$out[] = $class;
			}
		}
		return $out;
	}

	/** Run one check; a throw, or an answer that is not an array, is fail / error. */
	private static function run_one(string $class, string $id): array {
		try {
			$row = $class::run_check($id);
		} catch (\Throwable $e) {
			error_log('SiteValidations: ' . $id . ' threw ' . get_class($e) . ': ' . $e->getMessage());
			return array('id' => $id, 'status' => 'fail', 'reason' => 'error', 'detail' => array(),
				'message' => 'The check could not run: ' . $e->getMessage());
		}
		if (!is_array($row)) {
			return array('id' => $id, 'status' => 'fail', 'reason' => 'error', 'detail' => array(),
				'message' => 'The check gave no answer.');
		}
		$row['id'] = $row['id'] ?? $id;
		$row['message'] = (string)($row['message'] ?? '');
		return $row;
	}

	/** A declared list's string entries. */
	private static function declared_list($list): array {
		$out = array();
		foreach (is_array($list) ? $list : array() as $word) {
			if (is_string($word)) {
				$out[] = $word;
			}
		}
		return $out;
	}

	/** A row, for the checking classes. */
	public static function row(string $id, string $status, string $reason, string $message, array $detail = array()): array {
		return array('id' => $id, 'status' => $status, 'reason' => $reason, 'detail' => array_values($detail), 'message' => $message);
	}

	/** The worse of two statuses (fail over warn over skip over pass). */
	public static function worse(string $a, string $b): string {
		return array_search($a, self::STATUSES, true) >= array_search($b, self::STATUSES, true) ? $a : $b;
	}
}
