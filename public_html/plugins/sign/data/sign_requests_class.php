<?php
/**
 * SignRequest - one document sent out to be signed (snr_sign_requests).
 *
 * A request belongs to the site, not to the admin who sent it: every admin at
 * level 8 sees and acts on every request, and snr_usr_user_id only records
 * who sent it. Signed contracts are not for an Editor to read, so reading
 * needs 8 where the class's own level is 6.
 *
 * Not a REST resource and not readable by the AI surface: the generic
 * endpoint would let a level-8 call set snr_status past every rule the
 * plugin's actions enforce.
 *
 * See plugins/sign/docs/overview.md.
 *
 * @version 1.2.0 - snr_timestamp_time, snr_timestamp_by
 * @version 1.1.0 - snr_only_signer
 */
class SignRequest extends SystemBase {

	const DRAFT     = 'draft';
	const SENT      = 'sent';
	const FINISHING = 'finishing';
	const COMPLETED = 'completed';
	const DECLINED  = 'declined';
	const VOIDED    = 'voided';
	const EXPIRED   = 'expired';
	const STATUSES  = array(self::DRAFT, self::SENT, self::FINISHING, self::COMPLETED, self::DECLINED, self::VOIDED, self::EXPIRED);

	public static $prefix = 'snr';
	public static $tablename = 'snr_sign_requests';
	public static $pkey_column = 'snr_sign_request_id';
	public static $access_class = 'personal';
	public static $read_permission = 8;
	public static $owner_column = false;

	public static $field_specifications = array(
		'snr_sign_request_id'    => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		// The admin who sent it; not an owner.
		'snr_usr_user_id'        => array('type' => 'int4', 'is_nullable' => false, 'required' => true),
		'snr_title'              => array('type' => 'varchar(200)', 'is_nullable' => false, 'required' => true),
		'snr_message'            => array('type' => 'text', 'is_nullable' => true),
		'snr_status'             => array('type' => 'varchar(16)', 'is_nullable' => false, 'default' => self::DRAFT, 'index' => true,
			'allowed_values' => self::STATUSES),
		'snr_in_order'           => array('type' => 'bool', 'is_nullable' => false, 'default' => false),
		// Never sent: the admin at the editor signs it there and then (SignAlone).
		'snr_only_signer'        => array('type' => 'bool', 'is_nullable' => false, 'default' => false),
		// The normalized PDF, and the finished one.
		'snr_fil_file_id_source' => array('type' => 'int8', 'is_nullable' => true),
		'snr_fil_file_id_final'  => array('type' => 'int8', 'is_nullable' => true),
		'snr_source_sha256'      => array('type' => 'varchar(64)', 'is_nullable' => true),
		'snr_upload_sha256'      => array('type' => 'varchar(64)', 'is_nullable' => true),
		'snr_final_sha256'       => array('type' => 'varchar(64)', 'is_nullable' => true),
		'snr_seal_fingerprint'   => array('type' => 'varchar(64)', 'is_nullable' => true),
		// The timestamp in the seal: an outside service's clock, and its name. Null when the seal carries none.
		'snr_timestamp_time'     => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'snr_timestamp_by'       => array('type' => 'varchar(120)', 'is_nullable' => true),
		// Each page's width and height in points, from PdfWriter::describe().
		'snr_pages'              => array('type' => 'jsonb', 'is_nullable' => true),
		'snr_upload_warnings'    => array('type' => 'jsonb', 'is_nullable' => true),
		// The consent text and the sender's zone, as they stood at send.
		'snr_disclosure'         => array('type' => 'text', 'is_nullable' => true),
		'snr_timezone'           => array('type' => 'varchar(64)', 'is_nullable' => true, 'validation' => array('time_zone' => true)),
		'snr_expire_days'        => array('type' => 'int4', 'is_nullable' => false, 'default' => 30),
		'snr_expires_time'       => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'snr_remind_days'        => array('type' => 'int4', 'is_nullable' => false, 'default' => 0),
		'snr_last_remind_time'   => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'snr_sent_time'          => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'snr_completed_time'     => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// When the completion mail went out. Null on a completed request means it is still owed.
		'snr_completed_mail_time' => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// The log's last hash when everyone had signed; printed on the certificate.
		'snr_all_signed_hash'    => array('type' => 'varchar(64)', 'is_nullable' => true),
		'snr_finish_attempts'    => array('type' => 'int4', 'is_nullable' => false, 'default' => 0),
		'snr_finish_after_time'  => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'snr_finish_error'       => array('type' => 'text', 'is_nullable' => true),
		'snr_create_time'        => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'snr_update_time'        => array('type' => 'timestamp(6)', 'is_nullable' => true, 'stamp_on_save' => true),
		'snr_delete_time'        => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	protected static $foreign_key_actions = array(
		// The request outlives its sender; the sender's name at send time is in the log.
		'snr_usr_user_id'        => array('action' => 'set_value', 'value' => User::USER_DELETED),
		// A file delete from elsewhere must not silently empty a request. The
		// request's own delete removes the row first, so it is not refused.
		'snr_fil_file_id_source' => array('action' => 'prevent', 'message' => 'This file is a document sent for signing. Delete the signing request instead.'),
		'snr_fil_file_id_final'  => array('action' => 'prevent', 'message' => 'This file is a signed document. Delete the signing request instead.'),
	);

	function prepare() {
		if (mb_strlen((string)$this->get('snr_message')) > 2000) throw new DisplayableUserException('The note is at most 2,000 characters.');
	}

	/** Whether the admin who signs is the only signer, so nothing is ever sent (SignAlone). */
	public function onlySigner(): bool {
		return (bool)$this->get('snr_only_signer');
	}

	public function status(): string {
		return (string)$this->get('snr_status');
	}

	/** Refuse, with the given words, unless the request is still a draft. */
	public static function assertDraft(int $request_id, string $refusal): void {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT snr_status FROM snr_sign_requests WHERE snr_sign_request_id = ?');
		$q->execute(array($request_id));
		$status = $q->fetchColumn();
		if ($status !== false && $status !== self::DRAFT) {
			throw new DisplayableUserException($refusal);
		}
	}

	/** Each page's size in points: a list of ['width' => float, 'height' => float]. */
	public function pages(): array {
		$pages = $this->get_json_decoded('snr_pages');
		return is_array($pages) ? array_values($pages) : array();
	}

	/** @return string[] */
	public function uploadWarnings(): array {
		$warnings = $this->get_json_decoded('snr_upload_warnings');
		return is_array($warnings) ? array_values(array_filter($warnings, 'is_string')) : array();
	}

	/**
	 * Delete the request for good, with everything that is its own: events,
	 * links, boxes, signers, then the row, then its two files. One transaction,
	 * and none of it left to the rule engine's order: a cascade there is one
	 * flat delete that runs no child's rules.
	 */
	public function permanent_delete($debug = false) {
		if ($debug) return parent::permanent_delete($debug);
		$this->guard_raw_write('permanent_delete');
		$id = (int)$this->key;
		$files = array_filter(array((int)$this->get('snr_fil_file_id_source'), (int)$this->get('snr_fil_file_id_final')));
		return DbConnector::transaction(function ($db) use ($id, $files) {
			foreach (array('sne_sign_events' => 'sne', 'snl_sign_links' => 'snl', 'snf_sign_fields' => 'snf', 'sns_sign_signers' => 'sns') as $table => $prefix) {
				$db->prepare("DELETE FROM {$table} WHERE {$prefix}_snr_sign_request_id = ?")->execute(array($id));
			}
			$result = parent::permanent_delete(false);
			// The request's rule admitted this; the files have no say of their own.
			SystemBase::rule_checked_write(function () use ($files) {
				foreach ($files as $file_id) {
					if (!File::check_if_exists($file_id)) continue;
					$file = new File($file_id, true);
					$file->permanent_delete();
				}
			});
			return $result;
		});
	}
}

class MultiSignRequest extends SystemMultiBase {
	protected static $model_class = 'SignRequest';
}
