<?php
/**
 * SignSigner - a person who must sign a request, or who only receives the
 * finished copy (sns_sign_signers).
 *
 * The signature and initials images are `restricted`: a new row is exempt,
 * and on an existing row only the signer's own calls write them (inside
 * a rule-checked write, SignAction::signer, after the action has checked the link). No admin
 * action changes one.
 *
 * A signer comes off a draft with a permanent delete, which this model puts
 * at level 8 and refuses once the request has been sent.
 *
 * A signer whose email belongs to an account here with a passkey is bound to
 * that account at send (sns_usr_user_id) and may confirm with the passkey: it
 * signs a statement of what they sign (SignPasskey), kept in
 * sns_passkey_proof. For an only signer (SignAlone) sns_usr_user_id is the
 * account they were signed in to.
 *
 * @version 1.2.0 - sns_passkey_nonce
 */
class SignSigner extends SystemBase {

	const ROLE_SIGNER = 'signer';
	const ROLE_COPY   = 'copy';

	const WAITING  = 'waiting';
	const INVITED  = 'invited';
	const VIEWED   = 'viewed';
	const SIGNED   = 'signed';
	const DECLINED = 'declined';

	/** The most reminders one signer is ever sent. */
	const MAX_REMINDERS = 5;

	public static $prefix = 'sns';
	public static $tablename = 'sns_sign_signers';
	public static $pkey_column = 'sns_sign_signer_id';
	public static $access_class = 'personal';
	public static $read_permission = 8;
	public static $permanent_delete_permission = 8;
	public static $owner_column = false;

	public static $field_specifications = array(
		'sns_sign_signer_id'      => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'sns_snr_sign_request_id' => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		'sns_role'                => array('type' => 'varchar(8)', 'is_nullable' => false, 'default' => self::ROLE_SIGNER,
			'allowed_values' => array(self::ROLE_SIGNER, self::ROLE_COPY)),
		'sns_name'                => array('type' => 'varchar(120)', 'is_nullable' => false, 'default' => ''),
		'sns_email'               => array('type' => 'varchar(254)', 'is_nullable' => false, 'default' => ''),
		// The same number signs at the same time.
		'sns_order'               => array('type' => 'int4', 'is_nullable' => false, 'default' => 1),
		'sns_status'              => array('type' => 'varchar(12)', 'is_nullable' => false, 'default' => self::WAITING,
			'allowed_values' => array(self::WAITING, self::INVITED, self::VIEWED, self::SIGNED, self::DECLINED)),
		'sns_invited_time'        => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'sns_viewed_time'         => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'sns_signed_time'         => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'sns_remind_count'        => array('type' => 'int4', 'is_nullable' => false, 'default' => 0),
		// Copied from the link that signed, at signing. Until then it lives on the link.
		'sns_consent_time'        => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// Base64 PNG, each at most 100 KB decoded.
		'sns_signature_png'       => array('access_class' => 'restricted', 'type' => 'text', 'is_nullable' => true),
		'sns_initials_png'        => array('access_class' => 'restricted', 'type' => 'text', 'is_nullable' => true),
		'sns_signature_how'       => array('type' => 'varchar(8)', 'is_nullable' => true,
			'allowed_values' => array('drawn', 'typed', 'uploaded')),
		'sns_decline_reason'      => array('type' => 'text', 'is_nullable' => true),
		'sns_signed_ip'           => array('type' => 'varchar(45)', 'is_nullable' => true),
		'sns_signed_agent'        => array('type' => 'varchar(400)', 'is_nullable' => true),
		// An only signer's tick: their own passkey confirms. Nobody else is ever required to.
		'sns_passkey_required'    => array('type' => 'bool', 'is_nullable' => false, 'default' => false),
		'sns_usr_user_id'         => array('type' => 'int8', 'is_nullable' => true),
		// JSON, written once at signing by the signer's own call, like the images (SignPasskey).
		'sns_passkey_proof'       => array('access_class' => 'restricted', 'type' => 'text', 'is_nullable' => true),
		// An only signer's pending confirmation, there being no link to keep it on: 64 hex, used once.
		'sns_passkey_nonce'       => array('access_class' => 'restricted', 'type' => 'varchar(64)', 'is_nullable' => true),
		'sns_passkey_nonce_time'  => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	// Never exported, whatever a future caller asks: the images are the signature.
	public static $api_unreadable_fields = array('sns_signature_png', 'sns_initials_png');

	protected static $foreign_key_actions = array(
		// A signer has boxes and links of its own, so it is not a leaf.
		'sns_snr_sign_request_id' => array('action' => 'permanent_delete'),
		// A passkey signer's account may be deleted; the signer row stays, and
		// the account's id stays in the statement their passkey signed.
		'sns_usr_user_id'         => array('action' => 'set_value', 'value' => User::USER_DELETED),
	);

	/** An only signer who ticked Confirm with my passkey. */
	public function needsPasskey(): bool {
		return $this->isSigner() && (bool)$this->get('sns_passkey_required');
	}

	public function isSigner(): bool {
		return (string)$this->get('sns_role') === self::ROLE_SIGNER;
	}

	/** Taking a signer off a request: only while it is a draft. */
	public function permanent_delete($debug = false) {
		if (!$debug) SignRequest::assertDraft((int)$this->get('sns_snr_sign_request_id'), 'A signer cannot be removed once the request has been sent.');
		return parent::permanent_delete($debug);
	}
}

class MultiSignSigner extends SystemMultiBase {
	protected static $model_class = 'SignSigner';
}
