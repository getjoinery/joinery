<?php
/**
 * InboundEmailLog - Records all inbound email transactions.
 * Also used for rate limiting by counting recent entries.
 *
 * @version 2.3 - STATUS_KEPT: a message that was to be forwarded and is stored instead; iel_told_time
 * @version 2.2 - clearSealedContent(): a mailbox that seals keeps no subject or sender's name on lines from before
 * @version 2.1 - every text column is cut between characters and made UTF-8 (DocumentText::clip, B66)
 * @version 2.0 - STATUS_HANDLER: the outcome of handing a stored message to a plugin handler
 * @version 1.9 - STATUS_UNCONFIRMED; iel_relay_spool_id marks the relay spool entry a line
 *   came from, so a re-pulled entry is not routed twice
 * @version 1.8 - index on iel_create_time (rate limits, the spam filter's burst token)
 * @version 1.7 - iel_iem_inbound_email_message_id links a transaction to the message row it
 *   stored, so the message timeline can show how it was routed
 *   (specs/mailbox_message_timeline.md A1)
 * @version 1.6
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class InboundEmailLogException extends SystemBaseException {}

class InboundEmailLog extends SystemBase {
	public static $prefix = 'iel';
	public static $tablename = 'iel_inbound_email_logs';
	public static $access_class = 'restricted';
	public static $pkey_column = 'iel_inbound_email_log_id';

	// Retention: a delivery log, kept for troubleshooting rather than for the
	// mail itself (stored messages live in iem_inbound_email_messages and have
	// their own window). 0 in the setting means never purge.
	public static $retention_policy = array(
		'label'          => 'Inbound email logs',
		'age_column'     => 'iel_create_time',
		'age_unit'       => 'days',
		'window_setting' => 'mailbox_log_retention_days',
	);

	// Status constants
	const STATUS_FORWARDED = 'forwarded';
	const STATUS_REJECTED = 'rejected';
	const STATUS_DISCARDED = 'discarded';
	const STATUS_RATE_LIMITED = 'rate_limited';
	const STATUS_BOUNCE_FORWARDED = 'bounce_forwarded';
	const STATUS_ERROR = 'error';
	const STATUS_STORED = 'stored';
	const STATUS_STORE_CAPPED = 'store_capped';
	// A forward was suppressed because the message was judged spam — the platform
	// never relays spam (specs/inbound_email_spam_filtering.md).
	const STATUS_SPAM_HELD = 'spam_held';
	// One or more inbound filters matched and applied actions to a stored message
	// (specs/implemented/inbound_email_filters.md). The matched filter ids and the
	// actions taken are recorded in iel_destinations.
	const STATUS_FILTERED = 'filtered';
	// The message was a machine-generated deliverability report (DMARC aggregate,
	// TLS-RPT, ARF) and was consumed by DeliverabilityReportIngest instead of
	// being delivered (specs/deliverability_report_ingest.md § D3). The kind,
	// reporter and outcome are recorded in iel_destinations.
	const STATUS_REPORT_FILED = 'report_filed';
	// A forward was not sent to a destination whose owner has not confirmed it
	// (specs/relay_receive_only_forwarding.md, rule 4). iel_destinations names them.
	const STATUS_UNCONFIRMED = 'unconfirmed';
	// A message that was to be forwarded, could not be, and is stored in the
	// mailbox it came for instead. iel_error_message says why (KeptForwards).
	const STATUS_KEPT = 'kept';
	// What became of a stored message at a handler alias: handed to the plugin's
	// handler (handled / not mine), or not (no handler, it threw, or the message
	// was withheld). iel_destinations names the handler key and the outcome.
	const STATUS_HANDLER = 'handler';

	protected static $foreign_key_actions = [
		'iel_iea_inbound_email_alias_id'  => ['action' => 'null'],
		'iel_ied_inbound_email_domain_id' => ['action' => 'null'],
		// The log outlives the message: a deleted message's routing record is still
		// a fact about what arrived.
		'iel_iem_inbound_email_message_id' => ['action' => 'null'],
	];

	public static $field_specifications = array(
		'iel_inbound_email_log_id'         => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'iel_iea_inbound_email_alias_id'   => array('type'=>'int4'),
		'iel_ied_inbound_email_domain_id'  => array('type'=>'int4'),
		// The message row this transaction stored, when it stored one. NULL for a
		// rejection, a discard, a rate-limit, and for rows from before the link existed.
		'iel_iem_inbound_email_message_id' => array('type'=>'int8', 'index'=>true),
		'iel_from_address'     => array('type'=>'varchar(500)'),
		'iel_to_address'       => array('type'=>'varchar(500)'),
		'iel_subject'          => array('type'=>'varchar(1000)'),
		'iel_destinations'     => array('type'=>'text'),
		'iel_status'           => array('type'=>'varchar(50)', 'is_nullable'=>false),
		'iel_error_message'    => array('type'=>'text'),
		// The relay spool entry this line routed (RelaySpoolConsumer). A re-pull
		// of an entry whose ack was lost finds it here and is not routed twice.
		'iel_relay_spool_id'   => array('type'=>'varchar(255)', 'index'=>true),
		// When the mailbox's people were told of a `kept` line; NULL until then.
		'iel_told_time'        => array('type'=>'timestamp(6)'),
		'iel_create_time'      => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'iel_delete_time'      => array('type'=>'timestamp(6)'),
	);

	/**
	 * Serves the "has mail ever arrived for this address" lookups on the Setup
	 * tab and the Accounts listing. Both filter on lower(iel_to_address) —
	 * stored addresses are genuinely mixed-case — which a plain btree on the raw
	 * column cannot answer, hence an expression index.
	 */
	public static $index_specifications = array(
		array('columns' => array('LOWER(iel_to_address)')),
		// Recent lines by time: the forwarding rate limits and the spam filter's
		// `burst` meta token both read the last few minutes only.
		array('columns' => array('iel_create_time')),
		// The few lines of mail kept instead of forwarded, asked for every minute.
		array('columns' => array('iel_iea_inbound_email_alias_id', 'iel_create_time'), 'where' => "iel_status = 'kept'"),
	);

	/**
	 * Create a log entry from inbound email data.
	 *
	 * @param mixed $alias_id Alias id (int) or null. Catch-all stores have no alias.
	 * @param mixed $domain_id Domain id (int) or null. Populated for every transaction
	 *                         so the domain_id filter and per-domain rate limits work
	 *                         without joining through the alias table.
	 * @param mixed $message_id The iem_ row this transaction stored, or null.
	 */
	static function CreateEntry($from, $to, $subject, $destinations, $status, $alias_id = null, $error = null, $domain_id = null, $message_id = null) {
		$log = new InboundEmailLog(NULL);
		if ($message_id) {
			$log->set('iel_iem_inbound_email_message_id', intval($message_id));
		}
		// Cut between characters, never inside one: a byte cut through a UTF-8
		// character is a value the database refuses, and the line is lost (B66).
		$log->set('iel_from_address', DocumentText::clip((string)$from, 500));
		$log->set('iel_to_address', DocumentText::clip((string)$to, 500));
		$log->set('iel_subject', DocumentText::clip((string)$subject, 1000));
		$log->set('iel_destinations', $destinations);
		$log->set('iel_status', $status);
		if ($alias_id) {
			$log->set('iel_iea_inbound_email_alias_id', $alias_id);
		}
		if ($domain_id) {
			$log->set('iel_ied_inbound_email_domain_id', $domain_id);
		}
		if ($error) {
			$log->set('iel_error_message', DocumentText::clip((string)$error, 65536));
		}
		$log->save();
		return $log;
	}

	/**
	 * Take out of the log what it may not hold for a mailbox that seals: the
	 * subject, and the sender's name beside their address. A line written from
	 * then on never has them (InboundEmailRouter::logSubjectFor(), logFromFor());
	 * this is for the lines from before, and a raise calls it. One domain, one
	 * mailbox of it, or ($domain_id null) every one. Only of mailboxes that seal
	 * now, and, for lines of no mailbox, of domains that do. Returns the lines changed.
	 */
	static function clearSealedContent(?int $domain_id = null, int $alias_id = 0): int {
		$db = DbConnector::get_instance()->get_db_link();
		$sealing = "('" . InboundEmailDomain::LEVEL_PRIVATE . "', '" . InboundEmailDomain::LEVEL_FORTRESS . "')";
		// The address alone: what the last <...> holds, else the first word that is one.
		$address = "COALESCE(substring(l.iel_from_address from '.*<([^<>[:space:]]+@[^<>[:space:]]+)>'), "
			. "substring(l.iel_from_address from '[^][:space:]<>()\",;:[]+@[^][:space:]<>()\",;:[]+'), '')";
		$cleared = 0;
		foreach (array(
			'l.iel_iea_inbound_email_alias_id IN (SELECT a.iea_inbound_email_alias_id FROM iea_inbound_email_aliases a
				JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
				WHERE ' . InboundEmailAlias::effectiveLevelSql('a', 'd') . ' IN ' . $sealing
				. ($domain_id !== null ? ' AND d.ied_inbound_email_domain_id = ' . $domain_id : '')
				. ($alias_id > 0 ? ' AND a.iea_inbound_email_alias_id = ' . $alias_id : '') . ')',
			// Lines of no mailbox (a rejection, the catch-all) go by the domain, which one mailbox's level says
			// nothing of. A filed report is a machine's, and names no one.
			$alias_id > 0 ? null : "l.iel_status <> '" . self::STATUS_REPORT_FILED . "' AND " . 'l.iel_iea_inbound_email_alias_id IS NULL AND l.iel_ied_inbound_email_domain_id IN (
				SELECT d.ied_inbound_email_domain_id FROM ied_inbound_email_domains d
				LEFT JOIN iea_inbound_email_aliases a ON false
				WHERE ' . InboundEmailAlias::effectiveLevelSql('a', 'd') . ' IN ' . $sealing
				. ($domain_id !== null ? ' AND d.ied_inbound_email_domain_id = ' . $domain_id : '') . ')',
		) as $lines) {
			if ($lines !== null) {
				$cleared += (int)$db->exec("UPDATE iel_inbound_email_logs l SET iel_subject = NULL, iel_from_address = $address
					WHERE $lines AND (COALESCE(l.iel_subject, '') <> '' OR COALESCE(l.iel_from_address, '') <> $address)");
			}
		}
		return $cleared;
	}
}

class MultiInboundEmailLog extends SystemMultiBase {
	protected static $model_class = 'InboundEmailLog';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['alias_id'])) {
			$filters['iel_iea_inbound_email_alias_id'] = [$this->options['alias_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['status'])) {
			$filters['iel_status'] = [$this->options['status'], PDO::PARAM_STR];
		}

		if (isset($this->options['domain_id'])) {
			$filters['iel_ied_inbound_email_domain_id'] = [$this->options['domain_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['message_id'])) {
			$filters['iel_iem_inbound_email_message_id'] = [$this->options['message_id'], PDO::PARAM_INT];
		}


		return $this->_get_resultsv2('iel_inbound_email_logs', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
