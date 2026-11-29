<?php
/**
 * DeliverabilityReportDownload — the Download original button on the
 * deliverability reports page (specs/agent_words_outbox_email_window.md WP5).
 *
 * A report the site could not read keeps its original carrier message
 * (dvr_raw_report). That original can be someone's mail: the ingest runs for
 * every recipient on a hosted domain and consumes what it files, so a message
 * to a member that fit the report signals, or a complaint embedding a member's
 * message, is kept here. So the download asks more than the page
 * (personal:write, level 8, where the page needs personal:read), writes an
 * event-log row per download, and is served so no browser renders it: an
 * octet stream, nosniff, an attachment named from the row id only. Nothing
 * from the message goes into a header.
 *
 * Only a live row that is not parsed, on a live hosted domain, is served;
 * anything else is the page's not-found.
 *
 * @version 1.0
 */

class DeliverabilityReportDownload {

	/** The POST action the page's button sends. */
	const ACTION = 'download_original';
	/** The event-log row each download writes. */
	const EVENT = 'mailbox_report_original_downloaded';
	/** What the action asks: more than the page's own personal:read. */
	const REQUIRES = 'personal:write';

	/**
	 * The downloadable original of report $id: ['id' => int, 'raw' => string,
	 * 'cut' => bool], or null when there is none to serve (unknown, deleted,
	 * parsed, on a deleted or mirrored domain, or holding no original).
	 */
	public static function find(int $id): ?array {
		if ($id <= 0) {
			return null;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT r.dvr_deliverability_report_id, r.dvr_raw_report, r.dvr_raw_cut"
			. " FROM dvr_deliverability_reports r JOIN ied_inbound_email_domains d"
			. " ON d.ied_inbound_email_domain_id = r.dvr_ied_inbound_email_domain_id"
			. " WHERE r.dvr_deliverability_report_id = ? AND r.dvr_delete_time IS NULL"
			. " AND r.dvr_parse_status <> ? AND d.ied_delete_time IS NULL"
			. " AND NOT coalesce(d.ied_is_imap_source, false)");
		$q->execute(array($id, DeliverabilityReport::PARSE_PARSED));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row || (string)$row['dvr_raw_report'] === '') {
			return null;
		}
		return array('id' => (int)$row['dvr_deliverability_report_id'], 'raw' => (string)$row['dvr_raw_report'],
			'cut' => $row['dvr_raw_cut'] === true);
	}

	/** The response headers for report $id: exactly these three, the file name from the id only. */
	public static function headers(int $id): array {
		return array(
			'Content-Type: application/octet-stream',
			'X-Content-Type-Options: nosniff',
			'Content-Disposition: attachment; filename="report-' . $id . '.eml"',
		);
	}

	/**
	 * The event-log row for one download: who, which report. The action's own
	 * rule (Access::decide above it) admitted it; the row is its record.
	 */
	public static function record(int $id, $session): void {
		SystemBase::rule_checked_write(function () use ($id, $session) {
			$log = new EventLog(NULL);
			$log->set('evl_event', self::EVENT);
			$log->set('evl_usr_user_id', (int)$session->get_user_id() > 0 ? (int)$session->get_user_id() : null);
			$log->set('evl_was_success', true);
			$log->set('evl_note', 'deliverability report ' . $id . ' original downloaded');
			$log->save();
		});
	}

	/**
	 * Answer the page's download POST: refused below REQUIRES, the page's
	 * not-found for a row with nothing to serve, else the event row and the
	 * bytes. A download whose event row cannot be written is not served.
	 */
	public static function serve(int $id, $session): void {
		if (!Access::decide(self::REQUIRES, $session)) {
			http_response_code(403);
			header('Content-Type: text/plain; charset=utf-8');
			echo "Downloading a report's original needs Admin (level " . Access::level(self::REQUIRES) . ").\n";
			return;
		}
		$found = self::find($id);
		if ($found === null) {
			LibraryFunctions::display_404_page();
		}
		try {
			self::record($found['id'], $session);
		} catch (\Throwable $e) {
			error_log('DeliverabilityReportDownload: event row for report ' . $found['id'] . ' not written: ' . $e->getMessage());
			http_response_code(500);
			header('Content-Type: text/plain; charset=utf-8');
			echo "The download could not be recorded, so it was not served.\n";
			return;
		}
		foreach (self::headers($found['id']) as $h) {
			header($h);
		}
		echo $found['raw'];
	}
}
