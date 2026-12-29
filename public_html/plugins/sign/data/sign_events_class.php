<?php
/**
 * SignEvent - one entry in a request's log (sne_sign_events).
 *
 * Append-only, as far as a model can make it: save() refuses a row that
 * already has a key, and the class deletes nothing. The refusal is in save()
 * itself because the write-path check is off on the command line and inside
 * a rule-checked write (SignAction::signer), which is where a signer's own events are written.
 * Direct SQL and the request's own delete still remove rows; the hash chain
 * (SignLog) is what shows the first, and the second removes the whole request.
 *
 * The time and the detail are text on purpose: each entry's hash covers them
 * exactly as the column reads back, and a timestamp column keeps fractions of
 * a second while a jsonb column reorders keys.
 *
 * Rows are written only by SignLog::append().
 *
 * @version 1.1.0 - the only_signer kind
 */
class SignEvent extends SystemBase {

	const KINDS = array('created', 'sent', 'invited', 'link_opened', 'consented', 'signed', 'declined', 'reminded',
		'email_changed', 'voided', 'expired', 'all_signed', 'completed', 'finish_failed', 'copy_downloaded', 'only_signer');

	public static $prefix = 'sne';
	public static $tablename = 'sne_sign_events';
	public static $pkey_column = 'sne_sign_event_id';
	public static $access_class = 'personal';
	public static $read_permission = 8;
	public static $owner_column = false;

	public static $test_fixture = array(
		'append_only'  => true,
		'values'       => array('sne_time' => '2026-01-01 00:00:00', 'sne_kind' => 'created', 'sne_detail' => '{}',
			'sne_prev_hash' => '0000000000000000000000000000000000000000000000000000000000000000',
			'sne_hash' => '1111111111111111111111111111111111111111111111111111111111111111'),
		'update_field' => 'sne_agent',
	);

	public static $field_specifications = array(
		'sne_sign_event_id'       => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'sne_snr_sign_request_id' => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		// Null for the sender's and the system's events.
		'sne_sns_sign_signer_id'  => array('type' => 'int8', 'is_nullable' => true),
		'sne_kind'                => array('type' => 'varchar(24)', 'is_nullable' => false, 'required' => true, 'allowed_values' => self::KINDS),
		// Y-m-d H:i:s, UTC, as text.
		'sne_time'                => array('type' => 'varchar(19)', 'is_nullable' => false, 'required' => true),
		'sne_ip'                  => array('type' => 'varchar(45)', 'is_nullable' => false, 'default' => ''),
		'sne_agent'               => array('type' => 'varchar(400)', 'is_nullable' => false, 'default' => ''),
		// Small facts as JSON, written once: keys sorted, every value a string.
		'sne_detail'              => array('type' => 'text', 'is_nullable' => false, 'default' => '{}'),
		'sne_prev_hash'           => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
		'sne_hash'                => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
	);

	protected static $foreign_key_actions = array(
		'sne_snr_sign_request_id' => array('action' => 'cascade'),
		// A signer can only be removed from a draft, where no event names one.
		'sne_sns_sign_signer_id'  => array('action' => 'null'),
	);

	function save($debug = false) {
		if ($this->key !== NULL) {
			throw new SystemBaseException('A signing log entry is written once and never changed.');
		}
		return parent::save($debug);
	}

	function soft_delete() {
		throw new SystemBaseException('A signing log entry is never deleted.');
	}

	public function permanent_delete($debug = false) {
		throw new SystemBaseException('A signing log entry is never deleted on its own; deleting the request removes its log.');
	}

	/** @return array<string,string> */
	public function detail(): array {
		$detail = json_decode((string)$this->get('sne_detail'), true);
		return is_array($detail) ? $detail : array();
	}
}

class MultiSignEvent extends SystemMultiBase {
	protected static $model_class = 'SignEvent';
}
