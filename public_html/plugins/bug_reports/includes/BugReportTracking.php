<?php
/**
 * BugReportTracking — received reports as things that can be followed to done.
 *
 * Registers two sources with core's Tracking (docs/tracking.md), so a fault
 * can be followed wherever the site follows work (a card on a board), without
 * this plugin knowing what that place is:
 *
 *   bug_reports.fault   every report of one error, by its group key
 *   bug_reports.report  one report that recorded no error, by its id
 *
 * What the events mean here:
 *   linked    the fault is tracked: out of Needs you, still counting
 *   dropped   it is new again
 *   released  a release shipped the fix: resolved, fixed in that version
 *             (ReceivedBugReport::arriving_status() keeps it quiet for sites
 *             not yet on the fix)
 *   finished  resolved, with the release's version when there was one
 *   reopened  tracked again
 *
 * A tracked fault is decided where it is followed, so triage refuses one.
 *
 * @version 1.2.0 - a suggestion's title says so
 * @version 1.1.0 - each source is a declared class (BugReportFaultSource, BugReportMessageSource); nothing registers from the bootstrap
 * @version 1.0.0
 */
class BugReportTracking {
	const FAULT = 'bug_reports.fault';
	const REPORT = 'bug_reports.report';

	const LIST_URL = '/plugins/bug_reports/admin/admin_bug_reports';
	const REPORT_URL = '/plugins/bug_reports/admin/admin_bug_report';

	/** May this viewer read received reports? */
	private static function may_read($session): bool {
		return Access::permits(ReceivedBugReport::access_level('read'), $session);
	}

	/** The source and ref a report is followed by: its fault, or itself when it recorded no error. */
	public static function ticket_of(ReceivedBugReport $report): array {
		$group = $report->group_key();
		return ReceivedBugReport::is_group_key($group)
			? array(self::FAULT, $group)
			: array(self::REPORT, (string)(int)$report->key);
	}

	/** The SQL condition and its value picking a ticket's rows, or null for a ref that is no ticket. */
	private static function rows_of(string $source, string $ref): ?array {
		if ($source === self::FAULT && ReceivedBugReport::is_group_key($ref)) {
			return array(ReceivedBugReport::GROUP_KEY . ' = ?', $ref);
		}
		if ($source === self::REPORT && ctype_digit($ref)) {
			return array('rbr_received_bug_report_id = ?', (int)$ref);
		}
		return null;
	}

	// ------------------------------------------------------------------
	// What waits
	// ------------------------------------------------------------------

	/** The header line's sentence: how many reports need this viewer. */
	public static function count($session): array {
		if (!self::may_read($session)) {
			return array('needs_you' => 0);
		}
		try {
			$n = ReceivedBugReport::needs_you_count();
		} catch (\Throwable $e) {
			return array('needs_you' => 0); // the table is not built yet
		}
		return array(
			'needs_you' => $n,
			'urgent'    => 0,
			'sentence'  => $n . ' problem report' . ($n === 1 ? ' from sites needs' : 's from sites need') . ' you.',
			'url'       => self::LIST_URL,
			'link'      => 'Read ' . ($n === 1 ? 'it' : 'them'),
			'level'     => 'info',
		);
	}

	/** The inbox's rows: faults that need a person, or lone reports that do. */
	public static function items(string $source, $session, int $limit): array {
		if (!self::may_read($session)) {
			return array();
		}
		$out = array();
		if ($source === self::FAULT) {
			foreach (ReceivedBugReport::groups('needs_you', $limit) as $g) {
				if (!ReceivedBugReport::is_group_key((string)$g['hash'])) {
					continue;
				}
				$out[] = array(
					'ref'    => (string)$g['hash'],
					'title'  => self::fault_title($g),
					'detail' => (int)$g['sites'] . ((int)$g['sites'] === 1 ? ' site' : ' sites') . ', seen ' . (int)$g['occurrences']
						. ((int)$g['occurrences'] === 1 ? ' time' : ' times') . ', newest version ' . $g['newest_version']
						. ((string)$g['location'] !== '' ? '. ' . $g['location'] : ''),
					'when'   => substr((string)$g['last_time'], 0, 19),
					'url'    => self::LIST_URL . '?view=all&group=' . urlencode((string)$g['hash']),
				);
			}
			return $out;
		}
		$reports = new MultiReceivedBugReport(array('needs_you' => true, 'group' => ''), array('rbr_received_time' => 'DESC'), $limit);
		foreach ($reports as $r) {
			$out[] = array(
				'ref'    => (string)(int)$r->key,
				'title'  => self::report_title($r),
				'detail' => (string)$r->get('rbr_claimed_host') . ', version ' . $r->get('rbr_claimed_version'),
				'when'   => substr((string)$r->get('rbr_received_time'), 0, 19),
				'url'    => self::REPORT_URL . '?rbr_received_bug_report_id=' . (int)$r->key,
			);
		}
		return $out;
	}

	private static function fault_title(array $g): string {
		$kind = (string)($g['kind'] ?? '') !== '' ? (string)$g['kind'] : 'Error';
		$message = trim((string)($g['message'] ?? ''));
		return mb_substr($kind . ($message !== '' ? ': ' . $message : ''), 0, 200);
	}

	private static function report_title(ReceivedBugReport $r): string {
		$words = trim(preg_replace('/\s+/', ' ', (string)$r->get('rbr_comment')));
		$words = $words !== '' ? $words : 'A message from ' . $r->get('rbr_claimed_host');
		return mb_substr(($r->is_suggestion() ? 'Suggestion: ' : '') . $words, 0, 200);
	}

	/**
	 * One ticket for one viewer: title, text, url, state. Null when the
	 * viewer may not read reports or the ticket has no rows. Everything in a
	 * report came from another machine; this is text, and its readers escape it.
	 */
	public static function describe(string $source, string $ref, $session): ?array {
		$rows = self::rows_of($source, $ref);
		if ($rows === null || !self::may_read($session)) {
			return null;
		}
		$tz = $session->get_timezone();
		if ($source === self::REPORT) {
			if (!ReceivedBugReport::check_if_exists((int)$ref)) {
				return null;
			}
			$r = new ReceivedBugReport((int)$ref, TRUE);
			return array(
				'title' => self::report_title($r),
				'text'  => (string)$r->get('rbr_comment') . "\n\nFrom " . $r->get('rbr_claimed_host') . ', version ' . $r->get('rbr_claimed_version') . '.',
				'url'   => self::REPORT_URL . '?rbr_received_bug_report_id=' . (int)$r->key,
				'state' => ReceivedBugReport::state_words($r->status(), $r->get('rbr_snooze_until'), $r->get('rbr_ignored_through'), $tz, $r->get('rbr_fixed_in')),
			);
		}
		$g = self::group($ref);
		if ($g === null) {
			return null;
		}
		$text = array();
		if (trim((string)$g['message']) !== '') {
			$text[] = (string)$g['message'];
		}
		if (trim((string)$g['location']) !== '') {
			$text[] = 'Where: ' . $g['location'];
		}
		$text[] = 'Reported by ' . (int)$g['sites'] . ((int)$g['sites'] === 1 ? ' site' : ' sites') . ', seen ' . (int)$g['occurrences']
			. ((int)$g['occurrences'] === 1 ? ' time' : ' times') . ', newest version ' . $g['newest_version'] . '.';
		return array(
			'title' => self::fault_title($g),
			'text'  => implode("\n\n", $text),
			'url'   => self::LIST_URL . '?view=all&group=' . urlencode($ref),
			'state' => ReceivedBugReport::state_words((string)$g['state'], $g['snooze_until'], $g['ignored_through'], $tz, $g['fixed_in']),
		);
	}

	/** One fault's row of ReceivedBugReport::groups(), or null. */
	private static function group(string $ref): ?array {
		foreach (ReceivedBugReport::groups('all', 1, $ref) as $g) {
			return $g;
		}
		return null;
	}

	// ------------------------------------------------------------------
	// Triage from the inbox
	// ------------------------------------------------------------------

	/** @throws TrackingException */
	public static function triage(string $source, string $ref, string $do, $session): void {
		$rows = self::rows_of($source, $ref);
		if ($rows === null) {
			throw new TrackingException('That report is no longer there.');
		}
		if (!Access::permits(ReceivedBugReport::access_level('write'), $session)) {
			throw new TrackingException('You may not change problem reports.');
		}
		if (self::is_tracked($source, $ref)) {
			throw new TrackingException('That is being followed, so it is settled where it is followed. Unlink it first to settle it here.');
		}
		try {
			if ($source === self::FAULT) {
				ReceivedBugReport::triage_group($ref, $do, (int)$session->get_user_id());
			} else {
				(new ReceivedBugReport((int)$ref, TRUE))->triage($do, (int)$session->get_user_id());
			}
		} catch (ReceivedBugReportException $e) {
			throw new TrackingException($e->getMessage());
		}
	}

	/** Whether any row of a ticket is tracked. */
	public static function is_tracked(string $source, string $ref): bool {
		$rows = self::rows_of($source, $ref);
		if ($rows === null) {
			return false;
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT 1 FROM rbr_received_bug_reports WHERE " . $rows[0] . " AND rbr_status = 'tracked' LIMIT 1");
		$stmt->execute(array($rows[1]));
		return (bool)$stmt->fetchColumn();
	}

	// ------------------------------------------------------------------
	// The events
	// ------------------------------------------------------------------

	/** One event from where a ticket is followed. $link is TrackingLink::as_array(). */
	public static function on(string $source, string $event, string $ref, array $link): void {
		$rows = self::rows_of($source, $ref);
		if ($rows === null) {
			return;
		}
		list($where, $value) = $rows;
		$db = DbConnector::get_instance()->get_db_link();
		$detail = mb_substr(trim((string)($link['detail'] ?? '')), 0, 64);
		switch ($event) {
			case 'linked':
				// Whatever it was, it is being followed now.
				$db->prepare("UPDATE rbr_received_bug_reports
					SET rbr_status = 'tracked', rbr_snooze_until = NULL, rbr_ignored_through = NULL,
					    rbr_closed_usr_user_id = NULL, rbr_closed_time = NULL, rbr_fixed_in = NULL
					WHERE " . $where)->execute(array($value));
				break;
			case 'reopened':
				// Only what following it had resolved goes back to being followed.
				$db->prepare("UPDATE rbr_received_bug_reports
					SET rbr_status = 'tracked', rbr_closed_time = NULL, rbr_fixed_in = NULL
					WHERE " . $where . " AND rbr_status = 'resolved'")->execute(array($value));
				break;
			case 'dropped':
				$db->prepare("UPDATE rbr_received_bug_reports SET rbr_status = 'new'
					WHERE " . $where . " AND rbr_status = 'tracked'")->execute(array($value));
				break;
			case 'released':
				if ($detail === '') {
					break;
				}
				$db->prepare("UPDATE rbr_received_bug_reports
					SET rbr_status = 'resolved', rbr_closed_time = COALESCE(rbr_closed_time, now() AT TIME ZONE 'UTC'), rbr_fixed_in = ?
					WHERE " . $where . " AND rbr_status IN ('tracked', 'resolved')")->execute(array($detail, $value));
				break;
			case 'finished':
				$db->prepare("UPDATE rbr_received_bug_reports
					SET rbr_status = 'resolved', rbr_closed_time = now() AT TIME ZONE 'UTC', rbr_fixed_in = ?
					WHERE " . $where . " AND rbr_status = 'tracked'")->execute(array($detail !== '' ? $detail : null, $value));
				break;
		}
	}
}

/**
 * One of this plugin's sources, as core's Tracking reads it. Each kind is a
 * class of its own with no constructor arguments, declared in plugin.json
 * (contracts.tracking_source); all of them answer through BugReportTracking.
 */
abstract class BugReportSource implements TrackingSource {
	/** Null: the header line has one sentence for every kind, and the fault source says it. */
	public function count($session): ?array { return null; }
	public function items($session, int $limit): array { return BugReportTracking::items($this->key(), $session, $limit); }
	public function describe(string $ref, $session): ?array { return BugReportTracking::describe($this->key(), $ref, $session); }
	/** Everything in the inbox already needs someone, so Reopen is not offered there. */
	public function triageOptions(): array {
		return array_diff_key(ReceivedBugReport::do_options(), array(ReceivedBugReport::STATUS_NEW => true));
	}
	public function triage(string $ref, string $do, $session): void { BugReportTracking::triage($this->key(), $ref, $do, $session); }
	public function on(string $event, string $ref, array $link): void { BugReportTracking::on($this->key(), $event, $ref, $link); }
}

/** Faults: reports that recorded the same error, followed as one. */
class BugReportFaultSource extends BugReportSource {
	public function key(): string { return BugReportTracking::FAULT; }
	public function label(): string { return 'Problem reports from sites'; }
	/** One sentence for both kinds: the header line counts reports, not kinds. */
	public function count($session): ?array { return BugReportTracking::count($session); }
}

/** Reports that recorded no error, each followed by its own id. */
class BugReportMessageSource extends BugReportSource {
	public function key(): string { return BugReportTracking::REPORT; }
	public function label(): string { return 'Messages from sites'; }
}
