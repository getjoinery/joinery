<?php
/**
 * SignLink - the private address emailed to one signer (snl_sign_links).
 *
 * The pattern of a Drive share link (FileShareLink): a random token, only its
 * SHA-256 stored, looked up by hash. Because the token is never stored, each
 * email makes a new link, and a signer's earlier links keep working.
 *
 * Consent belongs to one link, not to the signer: a signer can hold several
 * live links (a forwarded invitation, a reminder), and each must pass the
 * disclosure for itself.
 *
 * @version 1.1.0
 */
class SignLink extends SystemBase {

	public static $prefix = 'snl';
	public static $tablename = 'snl_sign_links';
	public static $pkey_column = 'snl_sign_link_id';
	public static $access_class = 'personal';
	public static $read_permission = 8;
	public static $owner_column = false;

	public static $field_specifications = array(
		'snl_sign_link_id'        => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'snl_snr_sign_request_id' => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		'snl_sns_sign_signer_id'  => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		'snl_token_sha256'        => array('access_class' => 'restricted', 'type' => 'varchar(64)', 'is_nullable' => false, 'required' => true, 'unique' => true),
		// The cover's button, pressed on this link.
		'snl_opened_time'         => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'snl_consent_time'        => array('type' => 'timestamp(6)', 'is_nullable' => true),
		'snl_create_time'         => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'snl_revoked_time'        => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// The pending passkey confirmation: the nonce in the statement, and when it was made.
		'snl_passkey_nonce'       => array('access_class' => 'restricted', 'type' => 'varchar(64)', 'is_nullable' => true),
		'snl_passkey_nonce_time'  => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	protected static $foreign_key_actions = array(
		'snl_snr_sign_request_id' => array('action' => 'cascade'),
		'snl_sns_sign_signer_id'  => array('action' => 'cascade'),
	);

	/**
	 * Make a link for a signer. The raw token is returned here and nowhere
	 * else.
	 *
	 * @return array{link: SignLink, token: string}
	 */
	public static function mint(SignSigner $signer): array {
		$raw = bin2hex(random_bytes(32));
		$link = new SignLink(NULL);
		$link->set('snl_snr_sign_request_id', (int)$signer->get('sns_snr_sign_request_id'));
		$link->set('snl_sns_sign_signer_id', (int)$signer->key);
		$link->set('snl_token_sha256', hash('sha256', $raw));
		$link->save();
		$link->load();
		return array('link' => $link, 'token' => $raw);
	}

	/** The link a raw token names, revoked or not, or null. */
	public static function byToken($raw): ?SignLink {
		if (!is_string($raw) || !preg_match('/^[0-9a-f]{64}$/', $raw)) return null;
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT snl_sign_link_id FROM snl_sign_links WHERE snl_token_sha256 = ? LIMIT 1');
		$q->execute(array(hash('sha256', $raw)));
		$id = $q->fetchColumn();
		return $id === false ? null : new SignLink((int)$id, true);
	}

	public function isRevoked(): bool {
		return (bool)$this->get('snl_revoked_time');
	}
}

class MultiSignLink extends SystemMultiBase {
	protected static $model_class = 'SignLink';
}
