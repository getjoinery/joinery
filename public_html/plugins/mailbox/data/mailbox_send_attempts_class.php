<?php
/**
 * MailboxSendAttempt - One row per time the platform tried to hand a mailbox
 * message to a carrier (specs/mailbox_message_timeline.md A2).
 *
 * Two writers, one shape:
 *   - a `compose` row from MailboxSender::send() — a reply, forward or new message
 *     a person sent from the reader, whether the carrier took it or refused it;
 *   - a `forward` row from InboundEmailRouter — an inbound message the router
 *     relayed to the alias's destinations, or a filter forwarded onward.
 *
 * The row answers, for the message timeline: when was it attempted, as whom,
 * through what, to whom, did the carrier take it, what did it say, and — asked
 * later — did it arrive. A failed attempt leaves a row like any other; before this
 * table a refused send left nothing but the error toast the person saw once.
 *
 * Delivery status (mst_delivery_*) is a CACHE of what the carrier said when the
 * timeline last asked (A4), never a value the send itself writes: a send knows
 * acceptance, not arrival.
 *
 * On a Private mailbox the recipient list, the carrier's error text, the Direct
 * list and the carrier's delivery events can name correspondents, so they seal
 * to the mailbox owner's vault like the message's own content. Message-ID,
 * transport, outcome and timing carry no content and stay plain. Sealing needs
 * only the owner's public key, so a row seals from any process; a sealing
 * mailbox whose owner has no vault gets a row WITHOUT those fields rather than
 * a plaintext one (see record()).
 *
 * An attempt recorded while the mailbox was Standard holds those fields in the
 * clear. Raising the mailbox seals them with its messages (sealExisting(),
 * driven by MailboxSealConvergence and MailboxFortressRaise).
 *
 * The delivery events arrive later, and adding to a sealed row takes its key,
 * which only an open window gives. With the window closed they are kept bare:
 * when, and what happened, without who or the receiving server's words
 * (cacheDelivery()). The timeline asks the carrier again once the window opens.
 *
 * The Message-ID, the From address, the transport label and the carrier's
 * receipt are written onto the row after it exists (record()): a reply or
 * forward has opened the sealed original, and SealedEgressGuard refuses a long
 * plain string on an INSERT but accepts it on a row sealed to the same owner.
 *
 * @version 1.5 - a sealing mailbox whose owner has no vault records an attempt without the names, as one with no owner does
 * @version 1.4 - an attempt recorded before its mailbox sealed is sealed with the mailbox's mail (unsealedSql(),
 *   sealExisting()); partial means some recipients were refused or failed
 * @version 1.3 - the Direct list and the carrier's delivery events seal with the recipients
 * @version 1.2 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.1 - record() writes the long plain facts after the row is sealed, so a
 *   reply on a Private mailbox records its attempt instead of being refused
 * @version 1.0.1 - comment wording: Private plus the relay-sealing and sending-lock add-ons
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class MailboxSendAttemptException extends SystemBaseException {}

class MailboxSendAttempt extends SystemBase {
	public static $prefix = 'mst';
	public static $tablename = 'mst_mailbox_send_attempts';
	public static $access_class = 'restricted';
	public static $pkey_column = 'mst_mailbox_send_attempt_id';

	const KIND_COMPOSE = 'compose';
	const KIND_FORWARD = 'forward';

	const OUTCOME_SENT    = 'sent';     // taken for every recipient, by the carrier, Joinery Direct or both
	const OUTCOME_FAILED  = 'failed';   // the carrier took it for none
	const OUTCOME_PARTIAL = 'partial';  // taken for some recipients; the others were refused or failed

	const SENT_COPY_PROVIDER      = 'provider';       // the account's SMTP filed the Sent copy itself
	const SENT_COPY_APPENDED      = 'appended';       // we APPENDed it to the account's Sent folder
	const SENT_COPY_APPEND_FAILED = 'append_failed';
	const SENT_COPY_NOT_APPLICABLE = 'not_applicable'; // hosted alias / forward: there is no remote Sent

	public static $sealed_fields = array('mst_recipients', 'mst_error', 'mst_direct_delivered', 'mst_delivery_detail');

	/** Plain columns that can run long, written onto the row once it exists (record()). */
	const WRITTEN_AFTER_INSERT = array('mst_message_id_header', 'mst_from_address', 'mst_transport_label',
		'mst_receipt');

	/** The key a bare list of delivery events sits under in mst_delivery_detail (bareEvents()). */
	const BARE_EVENTS = 'bare';

	protected static $foreign_key_actions = array(
		// A mailbox going away takes its send history with it.
		'mst_iea_inbound_email_alias_id' => array('action' => 'cascade'),
		'mst_usr_user_id' => array('action' => 'null'),
		// The rows a deleted message linked stay: an attempt is a fact about what
		// left the building, and the failed ones never had a message row anyway.
		'mst_iem_inbound_email_message_id' => array('action' => 'null'),
		'mst_source_iem_inbound_email_message_id' => array('action' => 'null', 'source_table' => 'iem_inbound_email_messages'),
	);

	public static $field_specifications = array(
		'mst_mailbox_send_attempt_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'mst_kind'                    => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'compose'),
		'mst_iea_inbound_email_alias_id' => array('type'=>'int4', 'index'=>true),
		'mst_usr_user_id'             => array('type'=>'int8'),
		// The outbound row on success / the draft row the send came from; NULL for
		// an ad-hoc compose that failed and for every forward.
		'mst_iem_inbound_email_message_id' => array('type'=>'int8', 'index'=>true),
		// The message replied to / forwarded, when any.
		'mst_source_iem_inbound_email_message_id' => array('type'=>'int8', 'index'=>true),
		// The Message-ID on the wire: ours for a compose, the original sender's for
		// a forward (the raw message relays unchanged). The key every carrier lookup uses.
		'mst_message_id_header'       => array('type'=>'varchar(255)', 'index'=>true),
		'mst_from_address'            => array('type'=>'varchar(255)'),
		// JSON [{email, name, kind}] kind = to|cc|bcc|forward. Sealed on a protected mailbox.
		'mst_recipients'              => array('type'=>'text'),
		// Provider key (mailgun, smtp, ses…), or connected_account / joinery_direct.
		'mst_transport'               => array('type'=>'varchar(40)'),
		'mst_transport_label'         => array('type'=>'varchar(120)'),
		'mst_outcome'                 => array('type'=>'varchar(10)', 'is_nullable'=>false),
		// The transport's own error text on failure. Sealed on a protected mailbox.
		'mst_error'                   => array('type'=>'text'),
		// JSON {id, response}: what the carrier said on acceptance (A3).
		'mst_receipt'                 => array('type'=>'text'),
		// JSON [addresses] Joinery Direct delivered before any carrier was involved.
		// Sealed on a protected mailbox.
		'mst_direct_delivered'        => array('type'=>'text'),
		'mst_sent_copy_filed'         => array('type'=>'varchar(20)'),
		// What the carrier said when last asked (A4) — a cache, see the class comment.
		'mst_delivery_status'         => array('type'=>'varchar(12)', 'is_nullable'=>false, 'default'=>'unknown'),
		// JSON [{time, event, recipient, detail}], sealed on a protected mailbox, or
		// {"bare": [{time, event}]} where it could not be (cacheDelivery()).
		'mst_delivery_detail'         => array('type'=>'text'),
		'mst_delivery_checked_time'   => array('type'=>'timestamp(6)'),
		// Sealing metadata (SystemBase conventions): the flag, the wrapped DEK, the
		// owner whose vault wraps it, and their key generation at seal time.
		'mst_content_sealed'          => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'mst_sealed_key'              => array('access_class' => 'keys', 'type'=>'text'),
		'mst_key_generation'          => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
		'mst_sealed_owner_user_id'    => array('type'=>'int8'),
		'mst_create_time'             => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/**
	 * Seal when the mailbox seals its mail: the alias's posture, falling back to
	 * the domain's when the row names no alias. The same rule the message row
	 * follows, so a timeline never shows recipients in the clear beside a sealed
	 * message.
	 */
	protected static function shouldSeal(array $row): bool {
		$alias_id = intval($row['mst_iea_inbound_email_alias_id'] ?? 0);
		if ($alias_id <= 0) {
			return false;
		}
		$alias = new InboundEmailAlias($alias_id, TRUE);
		return $alias->key ? (bool)$alias->seals_content() : false;
	}

	/** A bare list of delivery events names nobody, so it is stored and read as it is. */
	protected static function sealedFieldIsActive(string $field, array $row): bool {
		return $field !== 'mst_delivery_detail' || !self::isBareEvents($row[$field] ?? null);
	}

	/**
	 * Whose vault: the owner recorded at seal time; for a row being sealed for
	 * the first time, the mailbox's seal owner — never the person who pressed
	 * send, who may be a grantee rather than the owner.
	 */
	protected static function sealedOwnerUserIdFor(array $row): ?int {
		$recorded = parent::sealedOwnerUserIdFor($row);
		if ($recorded !== null) {
			return $recorded;
		}
		$alias_id = intval($row['mst_iea_inbound_email_alias_id'] ?? 0);
		if ($alias_id <= 0) {
			return null;
		}
		$alias = new InboundEmailAlias($alias_id, TRUE);
		$domain_id = $alias->key ? intval($alias->get('iea_ied_inbound_email_domain_id')) : 0;
		return InboundEmailMessage::sealOwnerUserId($alias_id, $domain_id > 0 ? $domain_id : null);
	}

	/**
	 * Write one attempt. Never throws: a failure to record is error_logged and
	 * returns null, because the record must never cost the message it describes.
	 *
	 * $fields are column => value with the mst_ prefix; arrays are JSON-encoded.
	 * On a sealing mailbox whose owner has no vault, the content fields are
	 * dropped rather than written in the clear.
	 *
	 * The row is inserted with its short facts and its sealed fields, then given
	 * WRITTEN_AFTER_INSERT — the order SealedEgressGuard accepts from a process
	 * that has opened sealed mail. Should that second write be refused, the row
	 * still records that the attempt happened.
	 *
	 * @return ?int the new row's id
	 */
	public static function record(array $fields): ?int {
		try {
			// Protected mailbox, nobody to seal to: keep the fact of the attempt,
			// not the words. (The send itself already refused on this condition
			// where it stores content; this is the failed-send path, which has
			// nothing else to refuse.)
			$drop = array();
			if (self::shouldSeal($fields)) {
				$owner_id = self::sealedOwnerUserIdFor($fields);
				if ($owner_id === null || UserEncryptionVault::loadForUser($owner_id) === null) {
					$drop = self::$sealed_fields;
				}
			}

			$row = new MailboxSendAttempt(NULL);
			$after = array();
			foreach ($fields as $col => $value) {
				if (in_array($col, $drop, true)) {
					continue;
				}
				if (is_array($value)) {
					$value = json_encode($value, JSON_UNESCAPED_UNICODE);
				}
				if ($value === null || $value === '') {
					continue;
				}
				if (in_array($col, self::WRITTEN_AFTER_INSERT, true)) {
					$after[$col] = $value;
					continue;
				}
				$row->set($col, $value);
			}
			$row->save();
		} catch (\Throwable $e) {
			error_log('MailboxSendAttempt: could not record a send attempt: ' . $e->getMessage());
			return null;
		}
		try {
			self::updateColumns(intval($row->key), $after);
		} catch (\Throwable $e) {
			error_log('MailboxSendAttempt: attempt ' . intval($row->key) . ' recorded without its Message-ID and receipt: '
				. $e->getMessage());
		}
		return intval($row->key);
	}

	/**
	 * Store what the carrier said when asked about delivery (A4). $events null
	 * leaves the recorded ones as they are.
	 *
	 * The events name people, so a sealed row takes them sealed, under the key it
	 * already has. Where that key cannot be opened (the window is closed), or the
	 * mailbox seals and the row could not, they are stored bare. Events already
	 * sealed are not given up for a bare list that adds up to the same status.
	 *
	 * Targeted updates, as the person reading the timeline need not be the one
	 * the row belongs to.
	 */
	public static function cacheDelivery(int $id, string $status, ?array $events): void {
		$sets = 'mst_delivery_status = ?, mst_delivery_checked_time = now()';
		$params = array($status);
		if ($events !== null) {
			$row = new MailboxSendAttempt($id, TRUE);
			$sealed = $row->rowIsSealedInDb();
			$json = $events ? json_encode($events, JSON_UNESCAPED_UNICODE) : null;
			$dek = $sealed ? $row->openRowDek() : null;
			if ($dek !== null) {
				self::sealColumns($id, null, array('mst_delivery_detail' => $json), $dek);
			} elseif (!$sealed || !$row->holds('mst_delivery_detail') || $row->hasBareEvents()
					|| (string)$row->get('mst_delivery_status') !== $status) {
				$sets .= ', mst_delivery_detail = ?';
				$params[] = ($sealed || self::shouldSeal(get_object_vars($row->data))) ? self::bareEvents($events) : $json;
			}
		}
		$params[] = $id;
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('UPDATE mst_mailbox_send_attempts SET ' . $sets . ' WHERE mst_mailbox_send_attempt_id = ?');
		$stmt->execute($params);
	}

	/**
	 * SQL: an attempt that names people in the clear: a sealed field with
	 * something in it on a row that is not sealed. Bare events name nobody.
	 * Right for an attempt of a Standard mailbox; on one that seals, work for
	 * sealExisting().
	 */
	public static function unsealedSql(string $tbl): string {
		$held = array();
		foreach (self::$sealed_fields as $field) {
			$held[] = "COALESCE({$tbl}.{$field}, '') <> ''"
				. ($field === 'mst_delivery_detail' ? " AND {$tbl}.{$field} NOT LIKE '{\"" . self::BARE_EVENTS . "\":%'" : '');
		}
		return "({$tbl}.mst_content_sealed = false AND ((" . implode(') OR (', $held) . ')))';
	}

	/**
	 * Seal one attempt recorded before its mailbox sealed to $vault: every
	 * field that names people, in one write. The row is held and asked again
	 * first, so two passes cannot seal it twice. False when it owed nothing. A
	 * failure throws and leaves the row as it was.
	 */
	public static function sealExisting(int $id, UserEncryptionVault $vault): bool {
		$db = DbConnector::get_instance()->get_db_link();
		$db->beginTransaction();
		try {
			$stmt = $db->prepare('SELECT * FROM mst_mailbox_send_attempts t WHERE t.mst_mailbox_send_attempt_id = ? AND '
				. self::unsealedSql('t') . ' FOR UPDATE');
			$stmt->execute(array($id));
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				$db->rollBack();
				return false;
			}
			$values = array();
			foreach (self::$sealed_fields as $field) {
				if ((string)($row[$field] ?? '') !== '' && self::sealedFieldIsActive($field, $row)) {
					$values[$field] = $row[$field];
				}
			}
			self::sealColumns($id, $vault, $values);
			$db->commit();
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
		return true;
	}

	/** This sealed row's key, or null while its owner's window is closed. */
	private function openRowDek(): ?string {
		$owner_id = self::sealedOwnerUserIdFor(get_object_vars($this->data));
		if ($owner_id === null) {
			return null;
		}
		try {
			return $this->existingRowDek($owner_id);
		} catch (VaultLockedException $e) {
			return null;
		} catch (\Throwable $e) {
			error_log('MailboxSendAttempt: the key of attempt ' . intval($this->key) . ' could not be opened: ' . $e->getMessage());
			return null;
		}
	}

	/** Delivery events as they may stand in the clear on a sealing mailbox: when, and what happened. */
	public static function bareEvents(array $events): ?string {
		$bare = array();
		foreach ($events as $event) {
			$bare[] = array('time' => (string)($event['time'] ?? ''), 'event' => (string)($event['event'] ?? ''));
		}
		return $bare ? json_encode(array(self::BARE_EVENTS => $bare)) : null;
	}

	private static function isBareEvents($stored): bool {
		return is_string($stored) && strpos($stored, '{"' . self::BARE_EVENTS . '":') === 0;
	}

	/** Were this row's delivery events stored without who and why? */
	public function hasBareEvents(): bool {
		return self::isBareEvents($this->data->mst_delivery_detail ?? null);
	}

	/** Does a column hold anything? Answers for a sealed one with the window closed too. */
	public function holds(string $col): bool {
		return (string)($this->data->$col ?? '') !== '';
	}

	/**
	 * What the carrier said when last asked, oldest first: each {time, event},
	 * with {recipient, detail} unless they are bare.
	 */
	public function deliveryEvents(): array {
		$stored = $this->json('mst_delivery_detail');
		return $this->hasBareEvents() ? (array)($stored[self::BARE_EVENTS] ?? array()) : $stored;
	}

	/** Decode a JSON column, [] when empty or malformed. */
	public function json(string $col): array {
		$raw = $this->get($col);
		if ($raw === null || $raw === '') {
			return array();
		}
		$decoded = json_decode((string)$raw, true);
		return is_array($decoded) ? $decoded : array();
	}
}

class MultiMailboxSendAttempt extends SystemMultiBase {
	protected static $model_class = 'MailboxSendAttempt';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['alias_id'])) {
			$filters['mst_iea_inbound_email_alias_id'] = array($this->options['alias_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['message_id'])) {
			$filters['mst_iem_inbound_email_message_id'] = array($this->options['message_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['source_message_id'])) {
			$filters['mst_source_iem_inbound_email_message_id'] = array($this->options['source_message_id'], PDO::PARAM_INT);
		}
		// Every attempt a message's timeline shows: the ones that produced or were
		// sent from it, and the ones that answered it.
		if (isset($this->options['about_message_id'])) {
			$id = intval($this->options['about_message_id']);
			$filters['(mst_iem_inbound_email_message_id'] = SqlCondition::bind(
				'= ? OR mst_source_iem_inbound_email_message_id = ?)', $id, $id);
		}
		if (isset($this->options['message_id_header'])) {
			$filters['mst_message_id_header'] = array($this->options['message_id_header'], PDO::PARAM_STR);
		}
		if (isset($this->options['kind'])) {
			$filters['mst_kind'] = array($this->options['kind'], PDO::PARAM_STR);
		}

		return $this->_get_resultsv2('mst_mailbox_send_attempts', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
