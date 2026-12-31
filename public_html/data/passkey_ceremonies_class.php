<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class PasskeyCeremonyException extends SystemBaseException {}

/**
 * Transient WebAuthn ceremony state, keyed by the browser session
 * (sessionKey(): a fingerprint of its id, never the id, which would open the
 * session for whoever reads this table or a backup of it).
 *
 * Browser-session API requests are read-only on the web session (ApiAuth
 * releases the session lock before dispatch), so ceremony state that must
 * survive from an options call to its verify call lives here instead of in
 * $_SESSION. The kinds:
 *
 *   - 'challenge': the pending challenge for one ceremony of the session,
 *     one per purpose (pks_purpose). Single-use - deleted as it is read,
 *     before verification.
 *   - 'stepup': the step-up-verified marker; its created time is what
 *     SessionControl::has_recent_second_factor() measures against, and its
 *     purpose is the account that confirmed (isStepUpOf()).
 *
 *   - 'dns_holder': a passkey older than the account's DNS recovery answered
 *     in this session (DnsRecovery::holderPresent()); its purpose is the account.
 *
 *   - 'app_setup': this session gave the account's password and a touch of its
 *     key, for setting up an authenticator app and nothing else
 *     (PasskeyService::appSetupProven()); its purpose is the account.
 *
 *   - 'totp_setup': an authenticator app is being set up from a phone app, whose
 *     calls share no session: kept under the phone's session key instead
 *     (TotpSetup); its purpose is the account.
 *
 *   - 'must_verify': a passkey that can verify its person answered a sign-in
 *     without doing so: the next ceremony of that sign-in requires it.
 *
 * Rows are short-lived; expired rows are swept opportunistically on every
 * stash.
 */
class PasskeyCeremony extends SystemBase {
	public static $prefix = 'pks';
	public static $tablename = 'pks_passkey_ceremonies';
	public static $access_class = 'restricted';
	public static $pkey_column = 'pks_passkey_ceremony_id';

	public static $api_readable = false;
	public static $api_writable = false;

	public static $field_specifications = array(
		'pks_passkey_ceremony_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'pks_session_id'          => array('type'=>'varchar(128)', 'is_nullable'=>false, 'index'=>true),
		'pks_kind'                => array('type'=>'varchar(16)', 'is_nullable'=>false),
		'pks_purpose'             => array('type'=>'varchar(255)', 'is_nullable'=>false),
		'pks_challenge'           => array('type'=>'text', 'is_nullable'=>true),
		'pks_expires_time'        => array('type'=>'timestamp(6)', 'is_nullable'=>false),
		'pks_create_time'        => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/** What pks_session_id holds for a browser session. */
	public static function sessionKey(string $session_id): string {
		return hash('sha256', $session_id);
	}

	/** Whether this is the step-up marker of account $user_id. A session can act as
	 *  more than one account (an API key sent beside its cookie), and a
	 *  confirmation is good only for the account whose factor gave it. */
	public function isStepUpOf(int $user_id): bool {
		return $user_id > 0 && (string)$this->get('pks_kind') === 'stepup'
			&& (string)$this->get('pks_purpose') === (string)$user_id;
	}
}

/** Option session_id: a browser session's own id, looked up by its sessionKey(). */
class MultiPasskeyCeremony extends SystemMultiBase {
	protected static $model_class = 'PasskeyCeremony';

	protected function getMultiResults($only_count=false, $debug=false) {
		$filters = [];
		if (isset($this->options['session_id']))
			$filters['pks_session_id'] = [PasskeyCeremony::sessionKey((string)$this->options['session_id']), PDO::PARAM_STR];
		if (isset($this->options['kind']))
			$filters['pks_kind'] = [$this->options['kind'], PDO::PARAM_STR];
		return $this->_get_resultsv2('pks_passkey_ceremonies', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
