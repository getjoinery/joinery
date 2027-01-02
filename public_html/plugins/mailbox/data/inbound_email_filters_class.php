<?php
/**
 * InboundEmailFilter - Gmail-parity inbound filters (rules).
 *
 * An operator-defined rule that matches locally-received mail at ingest and
 * applies disposition actions to it automatically — the inbound-email
 * equivalent of Gmail's "Settings -> Filters and Blocked Addresses". A filter
 * has two parts:
 *
 *   - Criteria: From, To, Subject, "Has the words", "Doesn't have", Size
 *     (greater/less than), and "Has attachment".
 *   - Actions: apply a label, star, mark read, skip the inbox (archive), mark
 *     as spam, never send to spam, forward to an address, delete.
 *
 * The match/act logic lives on this model (Active Record): a filter owns its
 * criteria and actions, so it judges and acts on a message itself. There is no
 * separate engine class.
 *
 *   - matches()      : pure criteria evaluation against a stored message.
 *   - applyActions() : apply THIS filter's actions to a message.
 *   - runForMessage(): static orchestrator — load every in-scope enabled filter,
 *                      accumulate the actions of all that match, apply them once
 *                      in a fixed order, and log the match.
 *
 * SCOPE. Filters apply ONLY to mail this platform receives as the mail server
 * (the Postfix milter path and the provider-webhook path, both of which funnel
 * through InboundEmailRouter::storeMessage). They do NOT run on IMAP-polled
 * feeds: an IMAP feed mirrors an upstream account that already runs its own
 * filters, and the reader's two-way sync treats the remote as the source of
 * truth for flag/label state. storeMessage is the local-only path, so the
 * ingest hook there scopes filters correctly without a per-path branch.
 *
 * AUTHORITY. runForMessage executes at ingest with system authority (no logged-
 * in viewer), so it writes flags/membership directly through the model layer
 * rather than the viewer-scoped MailboxService, whose grant checks are
 * meaningless here. The primitives are identical; only the authorization
 * wrapper differs.
 *
 * @see specs/implemented/inbound_email_filters.md
 * @version 1.18 - a rule that files or removes mail sees the From line of a message whose sender could not be read; one that lets mail through does not
 * @version 1.17 - no new forwarding filter in the 30 days after a DNS recovery (MailboxAccessChanges::recoveryRefusal())
 * @version 1.16 - save() writes down a filter that starts forwarding mail to an address (MailboxAccessChanges)
 * @version 1.15 - switching a stored filter off is never refused
 * @version 1.14 - a rule's forward is relayed from the message in hand and logged by what the relay answered;
 *   the match log names its message, and carries no sender for sealed mail
 * @version 1.13 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.12 - a device-run rule's match log and forward bookkeeping run as rule_checked_write(): a member's parse had them refused
 * @version 1.11 - access_owner_is(): a mailbox's filter is its grant holders'; a domain-wide one is level-only
 * @version 1.10 - a filter removed with its mailbox or domain goes through its own permanent_delete(),
 *                so its per-device progress rows go with it rather than naming a filter that is gone
 * @version 1.9 - a filter's label is applied only to messages of the label's own mailbox
 * @version 1.8 - never_spam does not lift a message its sender's domain disowns (InboundEmailMessage::senderDomainDisowns)
 * @version 1.7 - a rule that sets the spam verdict records iem_spam_reason = rule
 * @version 1.6 - device-run rules: deviceRule(), applyDeviceMatches() (a rule of the message's own scope switched
 *   off mid-drain is skipped, not refused), requestApplyExisting(), ief_device_backlog_requested_time (each owner's
 *   place in InboundEmailFilterDeviceProgress)
 * @version 1.5 - matches() never matches a stored Fortress message (no plaintext to read)
 * @version 1.4 - prefix ief, table ief_inbound_email_filters: fil is File's alone
 *                (specs/implemented/shared_prefix_inbound_email_filter.md)
 * @version 1.3 - parseGmailExport(): the XML opens in the parser jail
 *   (GmailFilterExportParser); the mapping stays here
 * @version 1.2
 * @changelog 1.2 - forwarding consent follows the MAILBOX's protection level;
 *   a domain-scoped filter needs it as soon as any mailbox under it seals
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_label_members_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_logs_class.php'));

class InboundEmailFilterException extends SystemBaseException {}

/** A save that must be confirmed first; $ask is the question (MailboxAccessChanges::confirmation()). */
class InboundEmailFilterUnconfirmedException extends InboundEmailFilterException {
	public $ask;

	public function __construct(array $ask) {
		parent::__construct(MailboxAccessChanges::notSavedYet());
		$this->ask = $ask;
	}
}

class InboundEmailFilter extends SystemBase {
	public static $prefix = 'ief';
	public static $tablename = 'ief_inbound_email_filters';
	public static $access_class = 'personal';
	public static $pkey_column = 'ief_inbound_email_filter_id';

	/**
	 * The owner rule (spec declared_permissions 3.2): a mailbox's filter belongs
	 * to the holders of a grant on that mailbox. A domain-wide filter (no
	 * mailbox) has no owner and is level-only.
	 */
	public function access_owner_is($user_id): bool {
		return MailboxViewer::holdsMailbox((int)$user_id, (int)$this->access_stored('ief_iea_inbound_email_alias_id'));
	}

	const SIZE_OP_GT = 'gt';
	const SIZE_OP_LT = 'lt';

	// Gmail's size-unit enums -> bytes (used only when a real `size` value is present).
	const GMAIL_SIZE_UNIT_BYTES = array('s_sb' => 1, 's_skb' => 1024, 's_smb' => 1048576);

	protected static $foreign_key_actions = array(
		// A filter dies with its mailbox or its domain. The label-apply action
		// (ief_action_ilb_inbound_email_label_id) guards for a since-deleted label at
		// apply time, so it is intentionally not a cascade FK — deleting a label leaves
		// stale filter actions that simply no-op rather than cascading the filter away.
		// Through each filter's own permanent_delete(), which takes its per-device
		// progress rows (ifp_inbound_email_filter_device_progress) with it.
		'ief_iea_inbound_email_alias_id'  => array('action' => 'permanent_delete'),
		'ief_ied_inbound_email_domain_id' => array('action' => 'permanent_delete'),
	);

	// A filter needs at least one criterion.
	public static $test_fixture = array('values' => array('ief_match_from' => 'mt-sender@example.com'), 'formats' => array('ief_action_forward_to' => 'email'));

	public static $field_specifications = array(
		'ief_inbound_email_filter_id'    => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		// Scope: a filter belongs to a mailbox (alias). NULL alias = domain-wide,
		// running for every alias under ief_ied_inbound_email_domain_id.
		'ief_iea_inbound_email_alias_id'  => array('type'=>'int8'),
		'ief_ied_inbound_email_domain_id' => array('type'=>'int4', 'is_nullable'=>false),
		'ief_name'        => array('type'=>'varchar(255)'),
		'ief_is_enabled'  => array('type'=>'bool', 'default'=>true, 'is_nullable'=>false),
		'ief_order'       => array('type'=>'int4', 'default'=>'0', 'is_nullable'=>false),

		// criteria
		'ief_match_from'           => array('type'=>'varchar(500)'),
		'ief_match_to'             => array('type'=>'varchar(500)'),
		'ief_match_subject'        => array('type'=>'varchar(1000)'),
		'ief_match_has_words'      => array('type'=>'text'),
		'ief_match_excludes'       => array('type'=>'text'),
		'ief_match_size_op'        => array('type'=>'varchar(2)'),   // 'gt' | 'lt' | NULL
		'ief_match_size_bytes'     => array('type'=>'int8'),
		'ief_match_has_attachment' => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),

		// actions
		'ief_action_ilb_inbound_email_label_id' => array('type'=>'int8'),  // the custom label to apply (ilb_)
		'ief_action_star'        => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'ief_action_mark_read'   => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'ief_action_archive'     => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'ief_action_mark_spam'   => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'ief_action_never_spam'  => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'ief_action_forward_to'  => array('type'=>'varchar(500)'),
		'ief_action_delete'      => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),

		// Forwarding off a protected domain is an egress: the message leaves in
		// clear text over SMTP, out of reach of the vault that was protecting it.
		// It happens only behind a written acknowledgment naming the destination
		// (specs/implemented/sealed_content_egress.md § resolved decision 7). The destination
		// is recorded WITH the acknowledgment so changing where mail goes needs a
		// fresh one — the old consent was for a different address.
		'ief_forward_ack_time'        => array('type'=>'timestamp(6)'),
		'ief_forward_ack_usr_user_id' => array('type'=>'int8'),
		'ief_forward_ack_destination' => array('type'=>'varchar(500)'),

		// backfill bookkeeping ("Also apply to existing")
		'ief_apply_existing_pending' => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'ief_apply_existing_cursor'  => array('type'=>'int8', 'default'=>'0', 'is_nullable'=>false),
		// The same walk over end-to-end rows, which only each row's owner's
		// device can read (MailboxDeviceRules): when it was last asked for, NULL
		// when never. Each owner's place is kept apart, in
		// ifp_inbound_email_filter_device_progress, since a domain-wide rule
		// reaches several owners and each needs a place of its own.
		'ief_device_backlog_requested_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),

		'ief_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'ief_update_time' => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'ief_delete_time' => array('type'=>'timestamp(6)'),
	);

	// --------------------------------------------------- forwarding consent

	/**
	 * Does this filter need a written acknowledgment before it may forward?
	 *
	 * Only when it forwards at all AND the mail it would forward is sealed.
	 * Forwarding plaintext mail is ordinary routing and needs nothing.
	 *
	 * A filter scoped to ONE mailbox asks that mailbox, whose level may be its
	 * own (specs/mailbox_connect_flow.md § D); a domain-scoped filter asks the
	 * domain, and needs an acknowledgment as soon as any mailbox under it seals —
	 * the filter reaches all of them, so the strictest one governs.
	 */
	function forwardNeedsAcknowledgment(): bool {
		if (trim((string)$this->get('ief_action_forward_to')) === '') {
			return false;
		}
		$alias_id = intval($this->get('ief_iea_inbound_email_alias_id'));
		if ($alias_id > 0) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
			$alias = new InboundEmailAlias($alias_id, TRUE);
			return $alias->key ? $alias->seals_content() : false;
		}
		$domain_id = intval($this->get('ief_ied_inbound_email_domain_id'));
		if ($domain_id <= 0) {
			return false;
		}
		$domain = new InboundEmailDomain($domain_id, TRUE);
		if ($domain->key && $domain->seals_content()) {
			return true;
		}
		return InboundEmailAlias::domainHasSealingMailbox($domain_id);
	}

	/**
	 * May this filter forward right now?
	 *
	 * Yes when no acknowledgment is needed, or when one exists and names the
	 * address mail would actually go to. Pointing an acknowledged filter at a
	 * different address is a new egress and needs its own consent, so the
	 * comparison is against the recorded destination, not merely its presence.
	 */
	function forwardConsentSatisfied(): bool {
		if (!$this->forwardNeedsAcknowledgment()) {
			return true;
		}
		if (!$this->get('ief_forward_ack_time')) {
			return false;
		}
		return strcasecmp(
			trim((string)$this->get('ief_forward_ack_destination')),
			trim((string)$this->get('ief_action_forward_to'))
		) === 0;
	}

	/**
	 * The address this save would start forwarding to, or null: the filter is on
	 * and forwards, and as stored it did not forward the same mail there. A
	 * filter whose mailbox or criteria change may match other mail, so it counts.
	 */
	function new_forward(): ?string {
		$to = $this->forwards_to($this->get('ief_is_enabled') ?? true, $this->get('ief_delete_time'), $this->get('ief_action_forward_to'));
		if ($to === null || $this->key === NULL) {
			return $to;
		}
		foreach (array_keys(static::$field_specifications) as $column) {
			$decides_mail = strpos($column, 'ief_match_') === 0
				|| in_array($column, array('ief_iea_inbound_email_alias_id', 'ief_ied_inbound_email_domain_id'), true);
			if ($decides_mail && $this->value_changes($column)) {
				return $to;
			}
		}
		return $to === $this->forwards_to($this->access_stored('ief_is_enabled'), $this->access_stored('ief_delete_time'),
			$this->access_stored('ief_action_forward_to')) ? null : $to;
	}

	private function forwards_to($enabled, $deleted, $address): ?string {
		$address = strtolower(trim((string)$address));
		return $enabled && !$deleted && $address !== '' ? $address : null;
	}

	/** A save that starts forwarding somewhere new is written down with it, or not made. */
	public function save($debug = false) {
		$to = $debug ? null : $this->new_forward();
		if ($to === null) {
			return parent::save($debug);
		}
		$refusal = MailboxAccessChanges::recoveryRefusal(intval($this->get('ief_iea_inbound_email_alias_id')),
			intval($this->get('ief_ied_inbound_email_domain_id')));
		if ($refusal !== null) {
			throw new InboundEmailFilterException($refusal);
		}
		return DbConnector::transaction(function () use ($debug, $to) {
			$result = parent::save($debug);
			MailboxAccessChanges::forwarding(intval($this->get('ief_iea_inbound_email_alias_id')),
				intval($this->get('ief_ied_inbound_email_domain_id')), $to);
			return $result;
		});
	}

	/** Record the acknowledgment against the destination it was given for. */
	function recordForwardAcknowledgment(int $user_id): void {
		$this->set('ief_forward_ack_time', gmdate('Y-m-d H:i:s'));
		$this->set('ief_forward_ack_usr_user_id', $user_id > 0 ? $user_id : null);
		$this->set('ief_forward_ack_destination', trim((string)$this->get('ief_action_forward_to')));
	}

	/** The sentence an operator has to agree to before a protected domain forwards. */
	static function forwardAcknowledgmentText(string $destination, string $domain_name): string {
		return 'I understand that this sends mail from ' . $domain_name . ' in clear text to '
			. $destination . '. Forwarded copies leave this server unencrypted and are no longer '
			. 'protected by the security level set on this domain.';
	}

	/**
	 * Revoke every forwarding acknowledgment on a domain — called when its
	 * security level is raised.
	 *
	 * Tightening is one-way and never silent: consent given at one level was not
	 * given at a higher one, so it lapses and has to be given again knowing what
	 * the domain now promises. Affected filters keep matching, labelling and
	 * filing; only the forward stops.
	 *
	 * @return int filters whose acknowledgment was cleared
	 */
	static function clearForwardAcknowledgments(int $domain_id): int {
		if ($domain_id <= 0) { return 0; }
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			'UPDATE ' . static::$tablename . '
			    SET ief_forward_ack_time = NULL, ief_forward_ack_usr_user_id = NULL,
			        ief_forward_ack_destination = NULL
			  WHERE ief_ied_inbound_email_domain_id = ?
			    AND ief_forward_ack_time IS NOT NULL');
		$stmt->execute(array($domain_id));
		return $stmt->rowCount();
	}

	function prepare() {

		// Switching a stored filter off is never refused, whatever it holds.
		if ($this->key && !$this->get('ief_is_enabled') && $this->changed_columns() === array('ief_is_enabled')) {
			return;
		}

		// A filter must do something to one of the criteria — reject an all-empty
		// rule so a stray save can't match (and act on) every message.
		if (!$this->hasAnyCriterion()) {
			throw new InboundEmailFilterException('A filter needs at least one matching criterion.');
		}

		// Normalize the size operator (blank unless a real op + a positive size).
		$op = (string)$this->get('ief_match_size_op');
		$bytes = intval($this->get('ief_match_size_bytes'));
		if (!in_array($op, array(self::SIZE_OP_GT, self::SIZE_OP_LT), true) || $bytes <= 0) {
			$this->set('ief_match_size_op', null);
			$this->set('ief_match_size_bytes', null);
		}

		// A forward target, when present, must be a valid address (operator-only;
		// no verification handshake, but never an obviously broken relay target).
		$fwd = trim((string)$this->get('ief_action_forward_to'));
		if ($fwd !== '' && !filter_var($fwd, FILTER_VALIDATE_EMAIL)) {
			throw new InboundEmailFilterException('Forward-to is not a valid email address: ' . htmlspecialchars($fwd));
		}
		$this->set('ief_action_forward_to', $fwd !== '' ? $fwd : null);
	}

	/** True when at least one criterion field is set (the save-time guard). */
	function hasAnyCriterion(): bool {
		foreach (array('ief_match_from', 'ief_match_to', 'ief_match_subject',
				'ief_match_has_words', 'ief_match_excludes') as $f) {
			if (trim((string)$this->get($f)) !== '') {
				return true;
			}
		}
		if ((bool)$this->get('ief_match_has_attachment')) {
			return true;
		}
		$op = (string)$this->get('ief_match_size_op');
		if (in_array($op, array(self::SIZE_OP_GT, self::SIZE_OP_LT), true)
				&& intval($this->get('ief_match_size_bytes')) > 0) {
			return true;
		}
		return false;
	}

	// ------------------------------------------------------------ matching

	/**
	 * Does this filter match the given stored message? Pure and side-effect-free
	 * (the single source of truth for criteria, shared by ingest and backfill).
	 *
	 * All non-empty criteria must match (AND across fields — Gmail's model).
	 *
	 * $plaintext, when supplied, carries the sender/subject/body_plain/body_html
	 * and the From line (from_line) the caller already has in hand from the ingest parse (InboundEmailRouter::
	 * storeMessage) rather than reading them back off $msg — ingest runs with no
	 * unlock window, so a sealed row's content columns would raise
	 * VaultLockedException on read (specs/implemented/inbound_email_encryption_
	 * at_rest.md § 4.2). Omitted (the backfill task, ApplyInboundEmailFilters,
	 * scanning already-stored mail) falls back to $msg->get() — correct for
	 * unsealed mail, and for sealed mail only reachable in-window.
	 */
	function matches(InboundEmailMessage $msg, array $parsed = array(), ?array $plaintext = null): bool {
		// A stored Fortress message cannot be read here, so a rule applied to
		// existing mail never matches one; at arrival the plaintext is handed in
		// and rules run as on any mailbox (specs/client_custody_mail.md § R7).
		if ($plaintext === null && InboundEmailMessage::isBrowserSealed($msg)) {
			return false;
		}
		$sender_raw      = $plaintext['sender']      ?? (string)$msg->get('iem_sender');
		$subject_raw     = $plaintext['subject']     ?? (string)$msg->get('iem_subject');
		$body_plain_raw  = $plaintext['body_plain']  ?? (string)$msg->get('iem_body_plain');
		$body_html_raw   = $plaintext['body_html']   ?? (string)$msg->get('iem_body_html');

		// A sender that could not be read must not slip past a rule that files or
		// removes its mail, so such a rule looks at the From line as it came too.
		// A rule that lets mail through does not: anybody can write a second
		// address into that line.
		$from_line = '';
		if (str_starts_with($sender_raw, MailAddressList::UNREADABLE) && !$this->get('ief_action_never_spam')) {
			$from_line = $plaintext === null
				? MailAddressList::fromLine(AuthenticationResults::extractHeaders((string)$msg->get('iem_raw_headers'), 'from'))
				: (string)($plaintext['from_line'] ?? '');
			$from_line = ' ' . MailHeaderText::decode(MailHeaderText::block($from_line));
		}

		$sender    = mb_strtolower($sender_raw . $from_line);
		$recipient = mb_strtolower((string)$msg->get('iem_recipient')); // never sealed
		$subject   = mb_strtolower($subject_raw);
		// The "has the words" / "doesn't have" field set mirrors the reader's
		// full-text search: sender + subject + plain + HTML body.
		$haystack  = mb_strtolower($sender_raw . ' ' . $subject_raw . ' ' . $body_plain_raw . ' ' . $body_html_raw);

		// From — case-insensitive substring; comma-separated terms are OR'd.
		$from = trim((string)$this->get('ief_match_from'));
		if ($from !== '' && !$this->anyTermIn($from, $sender)) {
			return false;
		}

		// To — same as From.
		$to = trim((string)$this->get('ief_match_to'));
		if ($to !== '' && !$this->anyTermIn($to, $recipient)) {
			return false;
		}

		// Subject — plain case-insensitive substring.
		$subj = trim((string)$this->get('ief_match_subject'));
		if ($subj !== '' && mb_strpos($subject, mb_strtolower($subj)) === false) {
			return false;
		}

		// Has the words — every whitespace-separated token must be present.
		$words = trim((string)$this->get('ief_match_has_words'));
		if ($words !== '') {
			foreach ($this->tokens($words) as $tok) {
				if (mb_strpos($haystack, $tok) === false && mb_strpos($sender, $tok) === false) {
					return false;
				}
			}
		}

		// Doesn't have — the message must contain NONE of the tokens.
		$excl = trim((string)$this->get('ief_match_excludes'));
		if ($excl !== '') {
			foreach ($this->tokens($excl) as $tok) {
				if (mb_strpos($haystack, $tok) !== false) {
					return false;
				}
			}
		}

		// Size — compare against iem_size_bytes.
		$op = (string)$this->get('ief_match_size_op');
		$bytes = intval($this->get('ief_match_size_bytes'));
		if (in_array($op, array(self::SIZE_OP_GT, self::SIZE_OP_LT), true) && $bytes > 0) {
			$size = intval($msg->get('iem_size_bytes'));
			if ($op === self::SIZE_OP_GT && !($size > $bytes)) { return false; }
			if ($op === self::SIZE_OP_LT && !($size < $bytes)) { return false; }
		}

		// Has attachment — true iff the message has >= 1 manifest row.
		if ((bool)$this->get('ief_match_has_attachment') && !$this->messageHasAttachment(intval($msg->key))) {
			return false;
		}

		return true;
	}

	/** True if any comma-separated term of $list is a substring of $hay (both lowercased). */
	private function anyTermIn(string $list, string $hay): bool {
		foreach (explode(',', $list) as $term) {
			$term = mb_strtolower(trim($term));
			if ($term !== '' && mb_strpos($hay, $term) !== false) {
				return true;
			}
		}
		return false;
	}

	/** Whitespace-tokenize a phrase into lowercased, non-empty tokens. */
	private function tokens(string $phrase): array {
		$out = array();
		foreach (preg_split('/\s+/u', trim($phrase)) as $t) {
			$t = mb_strtolower(trim($t));
			if ($t !== '') { $out[] = $t; }
		}
		return $out;
	}

	/** True if the message has at least one attachment manifest row. */
	private function messageHasAttachment(int $messageId): bool {
		if ($messageId <= 0) { return false; }
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			'SELECT 1 FROM ima_inbound_message_attachments
			 WHERE ima_iem_inbound_email_message_id = ? LIMIT 1');
		$stmt->execute(array($messageId));
		return (bool)$stmt->fetchColumn();
	}

	/**
	 * "Also apply to existing mail": the server's backfill walks the rows it
	 * can read, and the owner's device walks the end-to-end rows it cannot
	 * (MailboxDeviceRules::backlog()).
	 */
	function requestApplyExisting(): void {
		$this->set('ief_apply_existing_pending', true);
		$this->set('ief_apply_existing_cursor', 0);
		// Microseconds, so two requests in one second are two requests: an
		// owner's finished walk of the first must not count for the second.
		list($usec, $sec) = explode(' ', microtime());
		$this->set('ief_device_backlog_requested_time', gmdate('Y-m-d H:i:s', (int)$sec) . '.' . substr($usec, 2, 6));
	}

	/** The criteria a device evaluates, in the shape its matcher reads (MailboxDeviceRules). */
	function deviceRule(): array {
		$op = (string)$this->get('ief_match_size_op');
		return array(
			'id'       => intval($this->key),
			'match'    => array(
				'from'           => (string)$this->get('ief_match_from'),
				'to'             => (string)$this->get('ief_match_to'),
				'subject'        => (string)$this->get('ief_match_subject'),
				'has_words'      => (string)$this->get('ief_match_has_words'),
				'excludes'       => (string)$this->get('ief_match_excludes'),
				'size_op'        => in_array($op, array(self::SIZE_OP_GT, self::SIZE_OP_LT), true) ? $op : '',
				'size_bytes'     => intval($this->get('ief_match_size_bytes')),
				'has_attachment' => (bool)$this->get('ief_match_has_attachment'),
			),
			// Whether a match needs the opened message posted with it: a forward
			// is the one action the server cannot take from ciphertext.
			'forwards' => $this->buildActionSet()['forward_to'] ? true : false,
			// A rule that lets mail through is not matched against from_line (matches()).
			'lets_through' => (bool)$this->get('ief_action_never_spam'),
		);
	}

	/**
	 * Apply the rules a device found matching an end-to-end message it opened
	 * (specs/fortress_mobile_apps.md § R14). The device is the only reader, so
	 * its evaluation is the evaluation; what the server checks is authorization:
	 * every id must be an enabled rule in this message's scope. The actions are
	 * the server's own (each rule's buildActionSet(), merged as runForMessage()
	 * merges them), so a device can name rules but never invent an action.
	 *
	 * A forward is relayed from $forward_raw, the opened RFC 822 the device
	 * posted; without it no forward is sent. Returns what was applied.
	 *
	 * The caller must have checked that the caller holds $msg (standing(),
	 * outcomes()): the writes inside run rule-checked.
	 *
	 * @param int[] $ids
	 * @return array{matched:int[],actions:string[],forward_to:string[]}
	 * @throws InvalidArgumentException naming a rule not in scope
	 */
	static function applyDeviceMatches(InboundEmailMessage $msg, array $ids, ?string $forward_raw = null, bool $allow_forward = true): array {
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if (!$ids) {
			return array('matched' => array(), 'actions' => array(), 'forward_to' => array());
		}
		$aliasId  = $msg->get('iem_iea_inbound_email_alias_id') !== null
			? intval($msg->get('iem_iea_inbound_email_alias_id')) : null;
		$domainId = intval($msg->get('iem_ied_inbound_email_domain_id'));
		$in_scope = array();
		foreach (self::inScopeFor($aliasId, $domainId) as $f) {
			$in_scope[intval($f->key)] = $f;
		}
		$accum = array('never_spam'=>false, 'mark_spam'=>false, 'label_ids'=>array(),
			'star'=>false, 'mark_read'=>false, 'archive'=>false, 'forward_to'=>array(), 'delete'=>false);
		$applied_ids = array();
		foreach ($ids as $id) {
			if (!isset($in_scope[$id])) {
				// A rule of this message's own scope that was switched off or
				// deleted after the device fetched the rules is simply not
				// applied; one that never reached this message is refused.
				if (self::wasInScope($id, $aliasId, $domainId)) {
					continue;
				}
				throw new InvalidArgumentException('Rule ' . $id . ' does not apply to this message.');
			}
			$applied_ids[] = $id;
			$set = $in_scope[$id]->buildActionSet();
			foreach (array('never_spam', 'mark_spam', 'star', 'mark_read', 'archive', 'delete') as $k) {
				$accum[$k] = $accum[$k] || $set[$k];
			}
			$accum['label_ids']  = array_values(array_unique(array_merge($accum['label_ids'], $set['label_ids'])));
			$accum['forward_to'] = array_values(array_unique(array_merge($accum['forward_to'], $set['forward_to'])));
		}
		$forward_to = $accum['forward_to'];
		// The flag writes now; the forward is relayed from the posted raw by the
		// caller once its transaction commits (relayDeviceForward()).
		$accum['forward_to'] = array();
		if (!$applied_ids) {
			return array('matched' => array(), 'actions' => array(), 'forward_to' => array());
		}
		$actions = self::applyActionSet($msg, $accum, false);
		// The match log is the router's own record, written whoever's device
		// ran the rule: both callers checked the caller holds this message
		// (MailboxFortressParse::standing(), MailboxDeviceRules::outcomes()).
		SystemBase::rule_checked_write(function () use ($msg, $applied_ids, $actions) {
			self::logMatch($msg, $applied_ids, $actions);
		});
		return array('matched' => $applied_ids, 'actions' => $actions,
			'forward_to' => ($allow_forward && $forward_raw !== null && $forward_raw !== '') ? $forward_to : array());
	}

	/** Is rule $id one of this scope's (the alias's own or its domain's), enabled or not, deleted or not? */
	private static function wasInScope(int $id, ?int $aliasId, int $domainId): bool {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT ief_iea_inbound_email_alias_id, ief_ied_inbound_email_domain_id
			FROM ief_inbound_email_filters WHERE ief_inbound_email_filter_id = ?');
		$stmt->execute(array($id));
		$r = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$r) {
			return false;
		}
		if ($r['ief_iea_inbound_email_alias_id'] !== null) {
			return $aliasId !== null && intval($r['ief_iea_inbound_email_alias_id']) === $aliasId;
		}
		return intval($r['ief_ied_inbound_email_domain_id']) === $domainId;
	}

	/**
	 * Relay the device-opened raw to the forward destinations applyDeviceMatches()
	 * named. The caller must have checked that the caller holds $msg: the
	 * forward's writes run rule-checked.
	 */
	static function relayDeviceForward(InboundEmailMessage $msg, array $destinations, string $raw): void {
		if (!$destinations || $raw === '') {
			return;
		}
		try {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
			// The forward's bookkeeping (a destination's confirmation request and
			// its queued email, the attempt record) is the mailbox's, written for whoever's device
			// opened the message; applyDeviceMatches() named only the rule's own
			// acknowledged destinations, for a message the caller holds.
			SystemBase::rule_checked_write(function () use ($msg, $destinations, $raw) {
				(new InboundEmailRouter())->forwardStoredMessage($msg, $destinations, $raw);
			});
		} catch (\Throwable $e) {
			error_log('InboundEmailFilter: device-opened forward failed for message ' . intval($msg->key) . ': ' . $e->getMessage());
		}
	}

	// ------------------------------------------------------------ actions

	/**
	 * The normalized action set this filter would apply, in a shape that merges
	 * cleanly across multiple matching filters (booleans OR; label/forward are
	 * sets unioned).
	 */
	function buildActionSet(): array {
		$label = intval($this->get('ief_action_ilb_inbound_email_label_id'));
		$fwd   = trim((string)$this->get('ief_action_forward_to'));

		// A protected domain forwards only while its acknowledgment stands.
		// Dropping the action here rather than at the relay keeps the rest of the
		// filter working exactly as configured: the message still matches, gets
		// its labels, and is filed. Only the copy that would have left the server
		// in clear text does not happen.
		if ($fwd !== '' && !$this->forwardConsentSatisfied()) {
			error_log('InboundEmailFilter: filter ' . intval($this->key) . ' did not forward to ' . $fwd
				. ' — this domain seals content and the forwarding acknowledgment is missing or was '
				. 'revoked by a security-level raise. Re-acknowledge it on the filter to resume.');
			$fwd = '';
		}

		return array(
			'never_spam' => (bool)$this->get('ief_action_never_spam'),
			'mark_spam'  => (bool)$this->get('ief_action_mark_spam'),
			'label_ids'  => $label > 0 ? array($label) : array(),
			'star'       => (bool)$this->get('ief_action_star'),
			'mark_read'  => (bool)$this->get('ief_action_mark_read'),
			'archive'    => (bool)$this->get('ief_action_archive'),
			'forward_to' => $fwd !== '' ? array($fwd) : array(),
			'delete'     => (bool)$this->get('ief_action_delete'),
		);
	}

	/**
	 * Apply THIS filter's actions to a message. Used directly by the backfill
	 * task (which passes $allow_forward = false — Gmail does not re-forward
	 * historical mail). Returns the list of action descriptors applied.
	 */
	function applyActions(InboundEmailMessage $msg, array $parsed = array(), bool $allow_forward = true): array {
		return self::applyActionSet($msg, $this->buildActionSet(), $allow_forward);
	}

	/**
	 * Apply a (possibly merged) action set to a message, in the fixed order that
	 * makes multi-filter interactions well-defined regardless of filter order:
	 *
	 *   1. never_spam — clear the verdict to 'ham' (an explicit allow wins over
	 *                   every filing EXCEPT a DMARC fail under an enforcing policy:
	 *                   the From domain has disowned the message, and a rule keyed on
	 *                   the From address would let any forger of it through).
	 *   2. mark_spam  — only if no never_spam fired.
	 *   3. label / star / mark_read / archive — independent flag/membership writes.
	 *   4. forward_to — relay a copy (best-effort; failures logged, never fatal).
	 *                   The answer lists what the relay said of each destination:
	 *                   forward: accepted, forward_failed: refused, not_forwarded:
	 *                   never tried (not confirmed yet, or the loop guard).
	 *   5. delete (soft) — last, so a logged/forwarded copy still happened.
	 *
	 * Writes go straight to the row at system authority (no viewer scope), the
	 * same fields MailboxService mutates for a logged-in user.
	 *
	 * $raw and $router are the message as it arrived and the router that took it
	 * in, for the forward (see runForMessage()).
	 */
	static function applyActionSet(InboundEmailMessage $msg, array $a, bool $allow_forward = true,
			string|\Closure|null $raw = null, ?InboundEmailRouter $router = null): array {
		$mid = intval($msg->key);
		if ($mid <= 0) { return array(); }
		$db = DbConnector::get_instance()->get_db_link();
		$done = array();

		// 1/2. Spam disposition — never_spam beats mark_spam.
		// The rule is the deciding reason (iem_spam_reason), which the timeline shows.
		$disowned = !empty($a['never_spam']) && InboundEmailMessage::senderDomainDisowns(array(
			'dmarc'        => (string)$msg->get('iem_dmarc_result'),
			'dmarc_policy' => (string)$msg->get('iem_dmarc_policy'),
		));
		if ($disowned) {
			$done[] = 'never_spam_refused';
		} elseif (!empty($a['never_spam'])) {
			$db->prepare("UPDATE iem_inbound_email_messages SET iem_spam_verdict = ?, iem_spam_reason = 'rule'
				WHERE iem_inbound_email_message_id = ?")
				->execute(array(InboundEmailMessage::SPAM_VERDICT_HAM, $mid));
			$done[] = 'never_spam';
		} elseif (!empty($a['mark_spam'])) {
			$db->prepare("UPDATE iem_inbound_email_messages SET iem_spam_verdict = ?, iem_spam_reason = 'rule'
				WHERE iem_inbound_email_message_id = ?")
				->execute(array(InboundEmailMessage::SPAM_VERDICT_SPAM, $mid));
			$done[] = 'mark_spam';
		}

		// 3a. Labels — apply each custom label to the message (same write as the
		// reader's Labels control). InboundLabelMember::apply is idempotent and adds only
		// a live label of the message's own mailbox; the guard here keeps a stale filter
		// action out of the done list.
		foreach (($a['label_ids'] ?? array()) as $lid) {
			$lid = intval($lid);
			if ($lid > 0 && InboundEmailLabel::aliasOf($lid) === intval($msg->get('iem_iea_inbound_email_alias_id'))) {
				InboundLabelMember::apply($mid, $lid);
				$done[] = 'label:' . $lid;
			}
		}

		// 3b. Independent flag writes, batched into one UPDATE.
		$sets = array();
		if (!empty($a['star']))      { $sets[] = 'iem_is_starred = true'; $done[] = 'star'; }
		if (!empty($a['mark_read'])) { $sets[] = 'iem_is_read = true'; $sets[] = 'iem_read_time = COALESCE(iem_read_time, now())'; $done[] = 'mark_read'; }
		if (!empty($a['archive']))   { $sets[] = 'iem_is_archived = true'; $done[] = 'archive'; }
		if (count($sets)) {
			$sets[] = 'iem_local_state_modified = now()';
			$db->prepare('UPDATE iem_inbound_email_messages SET ' . implode(', ', $sets) .
				' WHERE iem_inbound_email_message_id = ?')->execute(array($mid));
		}

		// 4. Forward a copy through the same relay alias-forwarding uses.
		if ($allow_forward && !empty($a['forward_to'])) {
			$answers = null;
			try {
				$answers = ($router ?? new InboundEmailRouter())->forwardStoredMessage($msg, $a['forward_to'],
					$raw instanceof \Closure ? $raw() : $raw);
			} catch (\Throwable $e) {
				error_log('InboundEmailFilter: forward action failed for message ' . $mid . ': ' . $e->getMessage());
			}
			$by_answer = array();
			foreach ($a['forward_to'] as $dest) {
				$ok = ($answers === null) ? false : ($answers[strtolower(trim((string)$dest))] ?? null);
				$by_answer[$ok === null ? 'not_forwarded' : ($ok ? 'forward' : 'forward_failed')][] = $dest;
			}
			foreach ($by_answer as $answer => $dests) {
				$done[] = $answer . ':' . implode(',', $dests);
			}
		}

		// 5. Soft-delete last, so any log/forward already happened.
		if (!empty($a['delete'])) {
			$db->prepare('UPDATE iem_inbound_email_messages SET iem_delete_time = now()
				WHERE iem_inbound_email_message_id = ?')->execute(array($mid));
			$done[] = 'delete';
		}

		return $done;
	}

	// ------------------------------------------------------------ orchestrator

	/**
	 * Evaluate every in-scope, enabled filter against a freshly-stored message and
	 * apply the merged actions of all that match. Called once from
	 * InboundEmailRouter::storeMessage (the single local-only post-persist point),
	 * so Postfix and webhook deliveries are filtered identically.
	 *
	 * @param InboundEmailMessage    $msg       the just-persisted message (has its id)
	 * @param array                  $parsed    parsed email (ingest context; not relied on)
	 * @param InboundEmailAlias|null $alias     the matched alias, or null for catch-all store
	 * @param array|null             $plaintext sender/subject/body_plain/body_html the caller
	 *                                          already has decoded, for a sealed row — see matches().
	 * @param string|\Closure|null   $raw       the message as it arrived, which a "Forward to" relays: the
	 *                                          stored row keeps no raw, and a sealed one cannot be read back
	 *                                          here. A caller that would have to build it hands in a function
	 *                                          that does, called only when a matching rule forwards.
	 * @param InboundEmailRouter|null $router   the router storing the message, whose relay a forward uses
	 * @return array{matched:int[],actions:string[]}
	 */
	static function runForMessage(InboundEmailMessage $msg, array $parsed = array(), ?InboundEmailAlias $alias = null,
			?array $plaintext = null, string|\Closure|null $raw = null, ?InboundEmailRouter $router = null): array {
		$aliasId  = $msg->get('iem_iea_inbound_email_alias_id') !== null
			? intval($msg->get('iem_iea_inbound_email_alias_id')) : null;
		$domainId = intval($msg->get('iem_ied_inbound_email_domain_id'));

		$filters = self::inScopeFor($aliasId, $domainId);
		if (!count($filters)) {
			return array('matched' => array(), 'actions' => array());
		}

		// Accumulate the actions of every matching filter, then apply once.
		$accum = array('never_spam'=>false, 'mark_spam'=>false, 'label_ids'=>array(),
			'star'=>false, 'mark_read'=>false, 'archive'=>false, 'forward_to'=>array(), 'delete'=>false);
		$matched = array();
		foreach ($filters as $f) {
			if (!$f->matches($msg, $parsed, $plaintext)) {
				continue;
			}
			$matched[] = intval($f->key);
			$set = $f->buildActionSet();
			$accum['never_spam'] = $accum['never_spam'] || $set['never_spam'];
			$accum['mark_spam']  = $accum['mark_spam']  || $set['mark_spam'];
			$accum['star']       = $accum['star']       || $set['star'];
			$accum['mark_read']  = $accum['mark_read']  || $set['mark_read'];
			$accum['archive']    = $accum['archive']    || $set['archive'];
			$accum['delete']     = $accum['delete']     || $set['delete'];
			$accum['label_ids']  = array_values(array_unique(array_merge($accum['label_ids'], $set['label_ids'])));
			$accum['forward_to'] = array_values(array_unique(array_merge($accum['forward_to'], $set['forward_to'])));
		}

		if (!count($matched)) {
			return array('matched' => array(), 'actions' => array());
		}

		$actions = self::applyActionSet($msg, $accum, true, $raw, $router);
		self::logMatch($msg, $matched, $actions, $plaintext['sender'] ?? null);
		return array('matched' => $matched, 'actions' => $actions);
	}

	/**
	 * Every enabled, non-deleted filter that applies to a message: the alias's own
	 * filters plus the domain-wide (NULL-alias) filters for its domain, ordered by
	 * ief_order then id so application is deterministic.
	 *
	 * @return InboundEmailFilter[]
	 */
	static function inScopeFor(?int $aliasId, int $domainId): array {
		$multi = new MultiInboundEmailFilter(
			array('scope_alias_id' => $aliasId, 'scope_domain_id' => $domainId,
				'enabled' => true, 'deleted' => false),
			array('ief_order' => 'ASC', 'ief_inbound_email_filter_id' => 'ASC')
		);
		$multi->load();
		$out = array();
		foreach ($multi as $f) {
			$out[] = new InboundEmailFilter($f->key, TRUE);
		}
		return $out;
	}

	/**
	 * Record a filter match on the existing inbound transaction log (the iel_ log
	 * surfaced under the Logs tab), so "why did this message get labeled/archived/
	 * deleted" is answerable the same way auth/spam disposition is. The line names
	 * the message, so its timeline shows it.
	 *
	 * The log is not sealed. On sealed mail, and in a mailbox that seals, who wrote
	 * is content, so the line carries no sender; neither does it ever carry a
	 * subject or a body (specs/implemented/inbound_email_encryption_at_rest.md § 7).
	 * $sender is passed in rather than read from the row, which at ingest may
	 * already be sealed.
	 */
	private static function logMatch(InboundEmailMessage $msg, array $matchedIds, array $actions, ?string $sender = null): void {
		try {
			InboundEmailLog::CreateEntry(
				self::mailIsSealed($msg) ? '' : (string)($sender ?? ''),
				(string)$msg->get('iem_recipient'), // never sealed
				'',
				'filters: #' . implode(', #', $matchedIds) . ' -> ' . (count($actions) ? implode(', ', $actions) : 'no-op'),
				InboundEmailLog::STATUS_FILTERED,
				$msg->get('iem_iea_inbound_email_alias_id') !== null ? intval($msg->get('iem_iea_inbound_email_alias_id')) : null,
				null,
				intval($msg->get('iem_ied_inbound_email_domain_id')),
				intval($msg->key)
			);
		} catch (\Throwable $e) {
			error_log('InboundEmailFilter: match logging failed for message ' . $msg->key . ': ' . $e->getMessage());
		}
	}

	/**
	 * Is this message's content sealed, or kept in a mailbox that seals? The
	 * object handed over at ingest was made before its row was sealed, so the
	 * mailbox (with none, the domain) is asked as well as the row.
	 */
	private static function mailIsSealed(InboundEmailMessage $msg): bool {
		if ($msg->get('iem_content_sealed')) {
			return true;
		}
		$alias_id = intval($msg->get('iem_iea_inbound_email_alias_id'));
		if ($alias_id > 0) {
			return (new InboundEmailAlias($alias_id, TRUE))->seals_content();
		}
		$domain_id = intval($msg->get('iem_ied_inbound_email_domain_id'));
		return $domain_id > 0 && (new InboundEmailDomain($domain_id, TRUE))->seals_content();
	}

	// ------------------------------------------------------------ Gmail import

	/**
	 * Parse a Gmail `mailFilters.xml` export into candidate structs — pure data,
	 * NO DB writes, so it is unit-testable and safe to call for both the preview and
	 * the confirm step. Each Gmail `<entry>` becomes one candidate:
	 *
	 *   [
	 *     'name'       => 'From: dealnews',          // synthesized — Gmail filters are unnamed
	 *     'fields'     => [ief_match_from => 'dealnews', ief_action_archive => true, ...],
	 *     'label'      => 'deals',                   // Gmail label name, or null (resolved on confirm)
	 *     'skipped'    => ['categorize: Updates'],   // human-readable unmapped properties
	 *     'importable' => true,                      // >=1 criterion AND >=1 action (a label counts)
	 *   ]
	 *
	 * The label is carried by NAME, not resolved here: find-or-create is a DB write,
	 * so the parser leaves it to the confirm step. The "size trap" lives here too —
	 * Gmail emits a default `sizeOperator`/`sizeUnit` on every entry, so a size
	 * criterion is mapped ONLY when a `size` property carries a numeric value.
	 *
	 * @return array<int,array> one candidate per <entry>, in document order
	 * @throws InboundEmailFilterException on empty input, non-XML, or a wrong root
	 */
	static function parseGmailExport(string $xml): array {
		$xml = trim($xml);
		if ($xml === '') {
			throw new InboundEmailFilterException('The uploaded file is empty.');
		}
		// The XML opens in the parser jail (GmailFilterExportParser), which
		// answers with each entry's property pairs; the mapping is pure PHP
		// and stays here.
		$r = DocumentText::parseWith('GmailFilterExportParser', $xml);
		$answer = ($r['status'] === DocumentText::OK) ? json_decode($r['text'], true) : null;
		if (!is_array($answer) || !isset($answer['entries']) || !is_array($answer['entries'])) {
			$why = is_array($answer) && !empty($answer['error']) ? (string)$answer['error'] : (string)$r['detail'];
			if ($why === GmailFilterExportParser::ERROR_NOT_A_FEED || $why === '') {
				throw new InboundEmailFilterException('This does not look like a Gmail mailFilters.xml export.');
			}
			throw new InboundEmailFilterException('The export could not be read: ' . $why);
		}
		$out = array();
		foreach ($answer['entries'] as $props) {
			$pairs = array();
			foreach ((array)$props as $pair) {
				if (is_array($pair) && count($pair) === 2) {
					$pairs[] = array((string)$pair[0], (string)$pair[1]);
				}
			}
			$out[] = self::mapGmailEntry($pairs);
		}
		return $out;
	}

	/** Map one Gmail entry's property pairs into a candidate struct (pure). */
	private static function mapGmailEntry(array $props): array {
		$fields = array();
		$label = null;
		$skipped = array();
		$size = null; $sizeOp = null; $sizeUnit = null;

		foreach ($props as $pair) {
			list($name, $value) = $pair;
			switch ($name) {
				// ---- criteria
				case 'from':    if (trim($value) !== '') { $fields['ief_match_from'] = trim($value); } break;
				case 'to':      if (trim($value) !== '') { $fields['ief_match_to'] = trim($value); } break;
				case 'subject': if (trim($value) !== '') { $fields['ief_match_subject'] = trim($value); } break;
				case 'hasTheWord':         if (trim($value) !== '') { $fields['ief_match_has_words'] = trim($value); } break;
				case 'doesNotHaveTheWord': if (trim($value) !== '') { $fields['ief_match_excludes'] = trim($value); } break;
				case 'hasAttachment':      if (self::gmailTrue($value)) { $fields['ief_match_has_attachment'] = true; } break;
				case 'size':         $size = $value; break;
				case 'sizeOperator': $sizeOp = $value; break;
				case 'sizeUnit':     $sizeUnit = $value; break;

				// ---- actions
				case 'shouldArchive':    if (self::gmailTrue($value)) { $fields['ief_action_archive'] = true; } break;
				case 'shouldMarkAsRead': if (self::gmailTrue($value)) { $fields['ief_action_mark_read'] = true; } break;
				case 'shouldStar':       if (self::gmailTrue($value)) { $fields['ief_action_star'] = true; } break;
				case 'shouldTrash':      if (self::gmailTrue($value)) { $fields['ief_action_delete'] = true; } break;
				case 'shouldNeverSpam':  if (self::gmailTrue($value)) { $fields['ief_action_never_spam'] = true; } break;
				case 'forwardTo':        if (trim($value) !== '') { $fields['ief_action_forward_to'] = trim($value); } break;
				case 'label':
					if (trim($value) === '') { break; }
					// First label wins; Gmail rarely emits more than one per entry.
					if ($label === null) { $label = trim($value); }
					else { $skipped[] = 'extra label: ' . trim($value); }
					break;

				// ---- known but unmappable -> dropped VISIBLY (a decision, not a gap)
				case 'shouldAlwaysMarkAsImportant': if (self::gmailTrue($value)) { $skipped[] = 'mark important'; } break;
				case 'shouldNeverMarkAsImportant':  if (self::gmailTrue($value)) { $skipped[] = 'never important'; } break;
				case 'smartLabelToApply':           if (trim($value) !== '') { $skipped[] = 'categorize: ' . trim($value); } break;
				case 'excludeChats':                if (self::gmailTrue($value)) { $skipped[] = 'chats excluded'; } break;

				default:
					// Anything unrecognized is surfaced, never silently lost.
					if (trim($name) !== '') {
						$skipped[] = trim($name) . (trim($value) !== '' ? ': ' . trim($value) : '');
					}
					break;
			}
		}

		// Size is a criterion ONLY when `size` carries a numeric value (the size trap):
		// a lone sizeOperator/sizeUnit (emitted by default on every entry) is ignored.
		if ($size !== null && is_numeric($size) && (int)$size > 0) {
			$fields['ief_match_size_op'] = ($sizeOp === 's_sg') ? self::SIZE_OP_GT : self::SIZE_OP_LT;
			$mult = self::GMAIL_SIZE_UNIT_BYTES[$sizeUnit] ?? 1;
			$fields['ief_match_size_bytes'] = (int)$size * $mult;
		}

		return array(
			'name'       => self::synthesizeFilterName($fields, $label),
			'fields'     => $fields,
			'label'      => $label,
			'skipped'    => $skipped,
			'importable' => self::candidateHasCriterion($fields) && self::candidateHasAction($fields, $label),
		);
	}

	/** Gmail booleans are the literal string "true". */
	private static function gmailTrue($value): bool {
		return strtolower(trim((string)$value)) === 'true';
	}

	/** Synthesize a readable name from the first criterion (Gmail filters are unnamed). */
	private static function synthesizeFilterName(array $fields, ?string $label): string {
		if (!empty($fields['ief_match_from']))      { return 'From: ' . $fields['ief_match_from']; }
		if (!empty($fields['ief_match_to']))        { return 'To: ' . $fields['ief_match_to']; }
		if (!empty($fields['ief_match_subject']))   { return 'Subject: ' . $fields['ief_match_subject']; }
		if (!empty($fields['ief_match_has_words'])) { return 'Has: ' . $fields['ief_match_has_words']; }
		if (!empty($fields['ief_match_excludes']))  { return 'Excludes: ' . $fields['ief_match_excludes']; }
		if (!empty($fields['ief_match_has_attachment'])) { return 'Has attachment'; }
		if (!empty($fields['ief_match_size_op']))   { return 'By size'; }
		if ($label !== null)                        { return 'Label: ' . $label; }
		return '(unnamed)';
	}

	/** True when a candidate has at least one matching criterion. */
	private static function candidateHasCriterion(array $fields): bool {
		foreach (array('ief_match_from', 'ief_match_to', 'ief_match_subject',
				'ief_match_has_words', 'ief_match_excludes') as $f) {
			if (!empty($fields[$f])) { return true; }
		}
		return !empty($fields['ief_match_has_attachment']) || !empty($fields['ief_match_size_op']);
	}

	/** True when a candidate has at least one action (a label counts as an action). */
	private static function candidateHasAction(array $fields, ?string $label): bool {
		if ($label !== null) { return true; }
		foreach (array('ief_action_archive', 'ief_action_mark_read', 'ief_action_star',
				'ief_action_delete', 'ief_action_never_spam') as $f) {
			if (!empty($fields[$f])) { return true; }
		}
		return !empty($fields['ief_action_forward_to']);
	}
}

class MultiInboundEmailFilter extends SystemMultiBase {
	protected static $model_class = 'InboundEmailFilter';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['alias_id'])) {
			$filters['ief_iea_inbound_email_alias_id'] = array($this->options['alias_id'], PDO::PARAM_INT);
		}

		// Domain-wide rows (NULL alias) only.
		if (!empty($this->options['domain_wide'])) {
			$filters['ief_iea_inbound_email_alias_id'] = 'IS NULL';
		}

		if (isset($this->options['domain_id'])) {
			$filters['ief_ied_inbound_email_domain_id'] = array($this->options['domain_id'], PDO::PARAM_INT);
		}

		// In-scope-for-a-message: the alias's own filters OR the domain-wide ones
		// for its domain. Uses the split-parenthesis OR convention.
		if (array_key_exists('scope_domain_id', $this->options)) {
			$domainId = intval($this->options['scope_domain_id']);
			$aliasId = $this->options['scope_alias_id'] ?? null;
			if ($aliasId !== null) {
				$filters['(ief_iea_inbound_email_alias_id'] = SqlCondition::bind(
					'= ? OR (ief_iea_inbound_email_alias_id IS NULL AND ief_ied_inbound_email_domain_id = ?))',
					intval($aliasId), $domainId);
			} else {
				$filters['(ief_iea_inbound_email_alias_id'] = SqlCondition::bind(
					'IS NULL AND ief_ied_inbound_email_domain_id = ?)', $domainId);
			}
		}

		if (isset($this->options['enabled'])) {
			$filters['ief_is_enabled'] = $this->options['enabled'] ? '= true' : '= false';
		}

		if (!empty($this->options['pending_backfill'])) {
			$filters['ief_apply_existing_pending'] = '= true';
		}


		return $this->_get_resultsv2('ief_inbound_email_filters', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
