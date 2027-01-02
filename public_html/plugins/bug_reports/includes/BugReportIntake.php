<?php
/**
 * BugReportIntake — files a problem report another site sent.
 *
 * The receiving action (logic/report_submit_logic.php) is open to anyone and
 * rate-limited; this class does the rest, in order:
 *
 *   1. parse the bundle and refuse anything that is not a report: a JSON
 *      object whose `site` section names a host and a version;
 *   2. ask the claimed site whether the report came from it, naming the
 *      one-time code the report carried (support_origin_confirm), and record
 *      the verdict — verified, version_mismatch or unverified;
 *   3. refuse, instead of storing, an unverified report from a network (an
 *      IPv4 address, an IPv6 /64) that already sent UNVERIFIED_PER_HOUR
 *      unverified reports in the hour;
 *   4. an automatic report (bundle scope "automatic") of a fault already
 *      stored as an automatic report for the same site and version, and
 *      confirmed by that site as this one is or not as this one is not, is not
 *      stored again: its count is added to that report, which is new again if
 *      it was resolved (specs/implemented/bug_reports.md, Part 2, D12);
 *      a new automatic report of a snoozed fault is filed snoozed, and of an
 *      ignored one ignored, with no email, unless it comes from a version
 *      newer than the ignore covers, which makes the whole fault new;
 *   5. keep the image when it passes the same checks a member upload does and
 *      the disk has room for it beside its reserve (FileUpload::space_refusal()),
 *      and note why when it does not (a bad image never refuses the report);
 *   6. save the row, and email the operator about a new error when asked to.
 *
 * Everything in a report is untrusted input from another machine: stored as
 * text, escaped on display, never executed, resolved, or used as a path. The
 * claimed host is used for exactly one thing, the callback, and that goes
 * through SafeHttpClient, which refuses private and internal addresses.
 *
 * @version 1.11.0 - an image is kept only while the disk has room for it
 * @version 1.10.0 - unverified reports are counted by the network they came from; one never merges with a report its site
 *                   confirmed, nor the other way round; this site's own support desk is not counted
 * @version 1.9.0 - a report with no code is unverified, whatever release it claims
 * @version 1.8.0 - the claimed site is asked about the report's one-time code: it must have sent this report, not only run the claimed version
 * @version 1.7.1 - the new-problem email is plain text whatever a site claims (sendText())
 * @version 1.7.0 - a suggestion (bundle kind) is stored as one, with no error and no fault to group under
 * @version 1.6.0 - a report of a followed fault is filed tracked and tells where it is followed; one from a version older than the fix stays resolved (rbr_fixed_in)
 * @version 1.5.0 - a report of a snoozed or ignored fault is filed as the fault stands (ReceivedBugReport 1.4.0)
 * @version 1.4.0 - the report and its image save past the model check: the sender has no account here, and the rate buckets admitted it
 * @version 1.3.0 - a new automatic report of a muted fault is filed muted, with no email
 * @version 1.2.0 - FILE_SOURCE: the bug_report_image origin tag lives here, declared
 *   in the plugin's manifest (plugin.json contracts "file_source", specs/community_shared_components.md C6a).
 * @version 1.1.0 - fingerprints; automatic reports merge into the stored one and add their count
 * @version 1.0.0
 */
class BugReportRefusal extends Exception {
	/** @var int HTTP status for the refusal */
	public $status;
	public function __construct(string $message, int $status = 422) {
		parent::__construct($message);
		$this->status = $status;
	}
}

class BugReportIntake {

	/** Origin tag (fil_source) on an image that arrived with a problem report
	 *  from another site, declared under contracts "file_source" in plugin.json. */
	const FILE_SOURCE = 'bug_report_image';

	const BUNDLE_MAX = 262144;
	const COMMENT_MAX = 5000;
	const UNVERIFIED_PER_HOUR = 3;

	/** Where a site confirms that what arrived here came from it. */
	const CONFIRM_PATH = '/api/v1/action/support_origin_confirm';
	const IMAGE_MAX_BYTES = 5242880;
	const IMAGE_TYPES = array('image/png', 'image/jpeg', 'image/webp', 'image/gif');

	/** Longest value kept in a summary column. */
	const COLUMN_CAP = 1000;

	/** Largest count one automatic report may add. */
	const OCCURRENCES_MAX = 1000000;

	/** @var SafeHttpClient|null A stand-in client for the callback, for tests. */
	private static $client = null;

	public static function useClient(?SafeHttpClient $client): void {
		self::$client = $client;
	}

	/**
	 * File one report.
	 *
	 * @param string      $bundle_json the bundle as sent
	 * @param string      $comment     the reporter's words
	 * @param string|null $image_bytes the attached image, or NULL
	 * @param string      $sender_ip   the address the report came from
	 * @param string|null $image_problem why an attached image could not be read, when it could not
	 * @param string      $nonce       the one-time code the sending site issued for this report ('' from an older site)
	 * @param bool        $own_desk    this site's own support desk files it, for a site it has confirmed itself: not one of the
	 *                                 strangers whose reports are counted (every customer of a data center may share a network)
	 * @throws BugReportRefusal
	 */
	public static function receive(string $bundle_json, string $comment, ?string $image_bytes, string $sender_ip, ?string $image_problem = null, string $nonce = '', bool $own_desk = false): ReceivedBugReport {
		if (strlen($bundle_json) > self::BUNDLE_MAX) {
			throw new BugReportRefusal('The report is larger than ' . self::BUNDLE_MAX . ' bytes.', 413);
		}
		$bundle = json_decode($bundle_json, true);
		if (!is_array($bundle) || array_keys($bundle) === range(0, count($bundle) - 1)) {
			throw new BugReportRefusal('The bundle is not a JSON object.');
		}
		$host = strtolower(trim((string)($bundle['site']['host'] ?? '')));
		$version = trim((string)($bundle['site']['version'] ?? ''));
		if (!self::isHostName($host)) {
			throw new BugReportRefusal('The bundle does not name the site it came from.');
		}
		if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z.+\-]{0,63}$/', $version)) {
			throw new BugReportRefusal('The bundle does not name the version the site runs.');
		}
		$automatic = ($bundle['scope'] ?? null) === 'automatic';
		$comment = trim($comment);
		if ($comment === '' && !$automatic) {
			throw new BugReportRefusal('The report has no description.');
		}
		$comment = mb_substr($comment, 0, self::COMMENT_MAX);

		list($verdict, $reason) = self::callback($host, $version, $nonce);

		$proven = $verdict !== ReceivedBugReport::VERDICT_UNVERIFIED;

		if (!$proven && !$own_desk && self::unverifiedFrom($sender_ip) >= self::UNVERIFIED_PER_HOUR) {
			throw new BugReportRefusal('Too many reports from this network could not be traced to a Joinery site. Try again in an hour.', 429);
		}

		// An idea for the software's maker: a person's, about no error, so it
		// is one item on its own whatever error section came with it.
		$kind = $automatic ? ProblemReportBundle::KIND_PROBLEM : ProblemReportBundle::kind($bundle['kind'] ?? null);
		$error = ($kind === ProblemReportBundle::KIND_PROBLEM && is_array($bundle['error'] ?? null)) ? $bundle['error'] : array();
		$fingerprint = ProblemReportBundle::fingerprint($error);
		$occurrences = self::occurrences($bundle);
		if ($automatic && $fingerprint !== null) {
			$stored = self::addToStored($fingerprint, $host, $version, $occurrences, $proven);
			if ($stored !== null) {
				return $stored;
			}
		}

		$file = null;
		$image_note = $image_problem;
		if ($image_bytes !== null && $image_bytes !== '') {
			try {
				// No one here is the sender (a sessionless site): the rate buckets
				// (report_submit_logic, unverifiedFrom above) and the bundle's
				// checks admitted it.
				$file = SystemBase::rule_checked_write(function () use ($image_bytes) { return self::storeImage($image_bytes); });
			} catch (BugReportRefusal $e) {
				$image_note = $e->getMessage();
			}
		}

		$location = isset($error['file']) ? $error['file'] . (isset($error['line']) ? ':' . $error['line'] : '') : null;
		$hash = (isset($error['hash']) && is_string($error['hash']) && preg_match('/^[0-9a-f]{32}$/', $error['hash']))
			? $error['hash'] : null;

		$report = new ReceivedBugReport(NULL);
		$report->set('rbr_sender_ip', mb_substr($sender_ip, 0, 64));
		$report->set('rbr_sender_network', $own_desk ? null : IpAddress::network($sender_ip));
		$report->set('rbr_claimed_host', $host);
		$report->set('rbr_claimed_version', $version);
		$report->set('rbr_verdict', $verdict);
		$report->set('rbr_verdict_reason', mb_substr($reason, 0, self::COLUMN_CAP));
		$report->set('rbr_error_hash', $hash);
		$report->set('rbr_error_kind', self::column($error['kind'] ?? null, 255));
		$report->set('rbr_error_location', self::column($location));
		$report->set('rbr_error_message', self::column($error['message'] ?? null));
		$report->set('rbr_comment', $comment);
		$report->set('rbr_bundle', $bundle_json);
		$report->set('rbr_fil_file_id', $file ? (int)$file->key : null);
		$report->set('rbr_image_note', $image_note);
		// As the fault stands: tracked, snoozed, ignored, resolved by a fix
		// this site does not have yet, or new. A newer version than an ignore
		// covers makes the whole fault new. A person's report arrives new,
		// their words being worth reading, unless the fault is being
		// followed: then it is filed tracked and its words go where the
		// fault is followed.
		$group = (string)($fingerprint ?: ($hash ?: ''));
		$standing = ReceivedBugReport::arriving_status($group, $version);
		if (!$automatic && $standing['status'] !== ReceivedBugReport::STATUS_TRACKED) {
			$standing = array('status' => ReceivedBugReport::STATUS_NEW, 'snooze_until' => null, 'ignored_through' => null,
				'fixed_in' => null, 'recurred_after' => null);
		}
		$report->set('rbr_status', $standing['status']);
		$report->set('rbr_snooze_until', $standing['snooze_until']);
		$report->set('rbr_ignored_through', $standing['ignored_through']);
		$report->set('rbr_fixed_in', $standing['fixed_in']);
		$report->set('rbr_fingerprint', $fingerprint);
		$report->set('rbr_automatic', $automatic);
		$report->set('rbr_kind', $kind);
		// A person's report can be asked about later by whoever holds this.
		$report->set('rbr_status_token', $automatic ? null : bin2hex(random_bytes(16)));
		$report->set('rbr_occurrences', $automatic ? $occurrences : 1);
		$report->set('rbr_last_seen_time', gmdate('Y-m-d H:i:s'));
		// An owner-less row a sessionless site sends: admitted by the rate
		// buckets (report_submit_logic, unverifiedFrom above) and the bundle's checks.
		SystemBase::rule_checked_write(function () use ($report) { $report->save(); });

		if ($standing['status'] === ReceivedBugReport::STATUS_NEW) {
			self::notify($report);
		}
		// Where the fault is followed hears what a person wrote about it, and
		// that a fix did not hold.
		if (!$automatic && $standing['status'] === ReceivedBugReport::STATUS_TRACKED) {
			Tracking::note(BugReportTracking::FAULT, $group, 'Reported by a member of ' . self::said_by($host, $proven || $own_desk) . ' on ' . $version . ': ' . mb_substr($comment, 0, 1500));
		} elseif ($standing['recurred_after'] !== null) {
			self::noteRecurred($group, self::said_by($host, $proven || $own_desk), $version, (string)$standing['recurred_after']);
		}
		return $report;
	}

	/** How many times an automatic report says the fault happened: 1 to OCCURRENCES_MAX, 1 when missing. */
	public static function occurrences(array $bundle): int {
		$n = $bundle['occurrences'] ?? 1;
		if (!is_int($n) && !(is_string($n) && ctype_digit($n))) {
			return 1;
		}
		return max(1, min(self::OCCURRENCES_MAX, (int)$n));
	}

	/** The site a report names, and that it did not confirm the report when it did not. */
	private static function said_by(string $host, bool $proven): string {
		return $host . ($proven ? '' : ' (which did not confirm it)');
	}

	/** Tell where a fault is followed that it happened again on a version that has its fix. */
	private static function noteRecurred(string $group, string $host, string $version, string $fixed_in): void {
		Tracking::note(BugReportTracking::FAULT, $group, 'Reported again by ' . $host . ' on ' . $version . ', after the fix in ' . $fixed_in . '.');
	}

	/**
	 * Add $occurrences to the stored automatic report of this fault from this
	 * site and version, and make it new if it was resolved (tracked, snoozed
	 * and ignored stay). A report resolved by a fix newer than its own version
	 * stays resolved: its site does not have the fix yet. One UPDATE, so two
	 * count updates arriving together both land. NULL when there is none.
	 *
	 * Only a stored report of the same standing: anyone can send one naming any
	 * site, so what the site confirmed ($proven) and what it did not are two
	 * reports, and neither hides in the other.
	 */
	public static function addToStored(string $fingerprint, string $host, string $version, int $occurrences, bool $proven): ?ReceivedBugReport {
		$same_standing = $proven ? "rbr_verdict <> 'unverified'" : "rbr_verdict = 'unverified'";
		// The stored report's fix, if a release resolved it. The same site and
		// version always compare the same way, so this is decided before the UPDATE.
		$fixed = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT rbr_fixed_in FROM rbr_received_bug_reports
			  WHERE rbr_automatic AND rbr_fingerprint = ? AND rbr_claimed_host = ? AND rbr_claimed_version = ? AND " . $same_standing . " AND rbr_status = 'resolved'
			  ORDER BY rbr_received_bug_report_id ASC LIMIT 1");
		$fixed->execute(array($fingerprint, $host, $version));
		$fixed_in = (string)$fixed->fetchColumn();
		$quiet = $fixed_in !== '' && version_compare($version, $fixed_in, '<');

		// A resolved report becomes new, unless its fix is newer than its site.
		$flips = $quiet ? "FALSE" : "rbr_status = 'resolved'";
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE rbr_received_bug_reports
			    SET rbr_occurrences = LEAST(rbr_occurrences::int8 + :n, 2147483647),
			        rbr_last_seen_time = now(),
			        rbr_status = CASE WHEN " . $flips . " THEN 'new' ELSE rbr_status END,
			        rbr_closed_usr_user_id = CASE WHEN " . $flips . " THEN NULL ELSE rbr_closed_usr_user_id END,
			        rbr_closed_time = CASE WHEN " . $flips . " THEN NULL ELSE rbr_closed_time END
			  WHERE rbr_received_bug_report_id = (
			        SELECT rbr_received_bug_report_id FROM rbr_received_bug_reports
			         WHERE rbr_automatic AND rbr_fingerprint = :fp AND rbr_claimed_host = :host AND rbr_claimed_version = :version AND " . $same_standing . "
			         ORDER BY rbr_received_bug_report_id ASC LIMIT 1)
			RETURNING rbr_received_bug_report_id");
		$stmt->bindValue(':n', $occurrences, PDO::PARAM_INT);
		$stmt->bindValue(':fp', $fingerprint);
		$stmt->bindValue(':host', $host);
		$stmt->bindValue(':version', $version);
		$stmt->execute();
		$id = $stmt->fetchColumn();
		if ($id !== false && $fixed_in !== '' && !$quiet) {
			self::noteRecurred($fingerprint, self::said_by($host, $proven), $version, $fixed_in);
		}
		return $id === false ? null : new ReceivedBugReport((int)$id, TRUE);
	}

	/**
	 * Ask the claimed site whether it sent this report: it knows the one-time
	 * code only when it issued it, and says which host it issued it for and
	 * the release it runs. A code issued for another host proves nothing here.
	 *
	 * @return array{0: string, 1: string} verdict and the reason for it
	 */
	public static function callback(string $host, string $version, string $nonce): array {
		if (!preg_match('/^[A-Za-z0-9_\-]{16,128}\z/', $nonce)) {
			return array(ReceivedBugReport::VERDICT_UNVERIFIED, 'The report carried no code its site could confirm.');
		}
		try {
			$response = self::client()->post('https://' . $host . self::CONFIRM_PATH, (string)json_encode(array('nonce' => $nonce)),
				array('Content-Type' => 'application/json', 'Accept' => 'application/json'));
		} catch (\Throwable $e) {
			return array(ReceivedBugReport::VERDICT_UNVERIFIED, 'The site could not be reached: ' . $e->getMessage());
		}
		$env = json_decode((string)$response->body, true);
		$data = is_array($env) && is_array($env['data'] ?? null) ? $env['data'] : array();
		if ($response->status !== 200 || empty($data['confirmed'])) {
			return array(ReceivedBugReport::VERDICT_UNVERIFIED,
				'The site answered HTTP ' . $response->status . ' and did not confirm that it sent this report. A site behind an IP allowlist answers this way too.');
		}
		$meant_for = strtolower(trim((string)($data['destination'] ?? '')));
		if ($meant_for !== ServicesClient::host()) {
			return array(ReceivedBugReport::VERDICT_UNVERIFIED,
				'The site sent this report to ' . ($meant_for !== '' ? mb_substr($meant_for, 0, 255) : 'another site') . ', not here.');
		}
		$answered = trim((string)($data['version'] ?? ''));
		if ($answered !== $version) {
			return array(ReceivedBugReport::VERDICT_MISMATCH,
				'The site sent this report and runs ' . mb_substr($answered, 0, 64) . ', not the ' . $version . ' it claims.');
		}
		return array(ReceivedBugReport::VERDICT_VERIFIED, 'The site confirmed that it sent this report.');
	}

	private static function client(): SafeHttpClient {
		return self::$client ?: new SafeHttpClient(array(
			'timeout'            => 5,
			'connect_timeout'    => 5,
			'max_response_bytes' => 4096,
			'user_agent'         => 'Joinery/bug-reports callback',
		));
	}

	/** Unverified reports from this address's network in the last hour. */
	public static function unverifiedFrom(string $ip): int {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT COUNT(*) FROM rbr_received_bug_reports
			  WHERE rbr_sender_network = ? AND rbr_verdict = 'unverified'
			    AND rbr_received_time > now() - INTERVAL '1 hour'");
		$stmt->execute(array(IpAddress::network($ip)));
		return (int)$stmt->fetchColumn();
	}

	/**
	 * Keep the image privately, judged by its bytes.
	 *
	 * @throws BugReportRefusal with the reason it was not kept
	 */
	public static function storeImage(string $bytes): File {
		if (strlen($bytes) > self::IMAGE_MAX_BYTES) {
			throw new BugReportRefusal('The image was larger than 5 MB and was not kept.');
		}
		$mime = File::detect_mime_bytes($bytes);
		if (!in_array($mime, self::IMAGE_TYPES, true)) {
			throw new BugReportRefusal('The attachment was not a PNG, JPEG, WebP or GIF image and was not kept.');
		}
		if (FileUpload::space_refusal(strlen($bytes)) !== '') {
			throw new BugReportRefusal('This site\'s disk had no room to spare for the image, so it was not kept.');
		}
		$extension = array('image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif')[$mime];
		return File::createFromBytes($bytes, 'bug-report.' . $extension, $mime, null, array(
			'fil_private' => true,
			'fil_source'  => BugReportIntake::FILE_SOURCE,
		));
	}

	/**
	 * Email the operator about an error not seen in the last day, when an
	 * address is set. Content-free apart from host, version, kind and place:
	 * the report itself stays on the admin page.
	 */
	public static function notify(ReceivedBugReport $report): void {
		$to = trim((string)Globalvars::get_instance()->get_setting('bug_reports_notify_email', true, true));
		if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
			return;
		}
		$group = $report->group_key();
		$db = DbConnector::get_instance()->get_db_link();
		if ($group !== '') {
			$stmt = $db->prepare("SELECT COUNT(*) FROM rbr_received_bug_reports
				WHERE " . ReceivedBugReport::GROUP_KEY . " = ? AND rbr_received_bug_report_id <> ?
				  AND rbr_received_time > now() - INTERVAL '1 day'");
			$stmt->execute(array($group, (int)$report->key));
			if ((int)$stmt->fetchColumn() > 0) {
				return;
			}
		}
		$settings = Globalvars::get_instance();
		$base = rtrim((string)$settings->get_setting('webDir', true, true), '/');
		$link = ($base !== '' ? (preg_match('#^https?://#', $base) ? $base : 'https://' . $base) : '')
			. '/plugins/bug_reports/admin/admin_bug_report?rbr_received_bug_report_id=' . (int)$report->key;
		$body = "A site reported a problem that has not been reported in the last day.\n\n"
			. 'Site: ' . $report->get('rbr_claimed_host') . ' (' . $report->get('rbr_verdict') . ")\n"
			. 'Version: ' . $report->get('rbr_claimed_version') . "\n"
			. 'Error: ' . ($report->get('rbr_error_kind') ?: 'none recorded') . "\n"
			. 'Where: ' . ($report->get('rbr_error_location') ?: 'not recorded') . "\n\n"
			. 'Read it: ' . $link . "\n";
		try {
			EmailSender::sendText($to, 'New problem report from ' . $report->get('rbr_claimed_host'), $body);
		} catch (\Throwable $e) {
			error_log('bug_reports: the new-problem email was not sent: ' . $e->getMessage());
		}
	}

	/** A plausible public host name: labels of letters, digits and hyphens. */
	public static function isHostName(string $host): bool {
		return strlen($host) <= 253
			&& (bool)preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host);
	}

	private static function column($value, int $cap = self::COLUMN_CAP): ?string {
		if ($value === null || is_array($value)) {
			return null;
		}
		$text = (string)$value;
		return $text === '' ? null : mb_substr($text, 0, $cap);
	}
}
