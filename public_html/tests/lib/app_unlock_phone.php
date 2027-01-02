<?php
/**
 * A phone in PHP for the suites of includes/AppUnlock.php: it makes the keys an
 * app makes, works out the same answer, and sends its requests as the app would.
 * And the page's side: a person whose passkey or passphrase opens their vault.
 *
 * Not a test: it has no header and runs nothing.
 *
 * @version 1.0
 */

require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
require_once(__DIR__ . '/vault_fixtures.php');
require_once(__DIR__ . '/soft_authenticator.php');
require_once(__DIR__ . '/logic.php');
require_once(__DIR__ . '/mail_capture.php');

/** One phone: its app sign-in, its two keys, and the window secret it holds in memory. */
class AppUnlockPhone {
	public User $user;
	public ApiKey $key;
	public string $platform;
	public string $host;
	public string $seed;
	public string $x_public;
	public $chip = null;
	public string $chip_public = '';
	public string $secret = '';
	public array $sent = array();   // the last answer: [answer, sealed_hash]

	public function __construct(User $user, string $name = 'Test iPhone', bool $with_chip = true, string $platform = 'ios') {
		$this->user = $user;
		$this->platform = $platform;
		$this->host = 'phone.test';
		$this->key = ApiKey::CreateSessionKey((int)$user->key, $name)['api_key'];
		harness_register_model('ApiKey', (int)$this->key->key);
		$this->newKeys($with_chip);
	}

	public function newKeys(bool $with_chip): void {
		$this->seed = random_bytes(32);
		$this->x_public = (new XWing())->publicKey($this->seed);
		$this->chip = $with_chip ? openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1')) : null;
		$this->chip_public = $with_chip ? WebPushDriver::public_point($this->chip) : '';
	}

	public function startInput(array $change = array()): array {
		return $change + array('platform' => $this->platform, 'return_scheme' => 'com.getjoinery.member', 'host' => $this->host,
			'x_public' => SealedBox::b64url($this->x_public), 'chip_public' => $this->chip ? SealedBox::b64url($this->chip_public) : null);
	}

	/** The app's own rule: what the phone works out from $sealed and $ephemeral (raw). */
	public function kek(string $sealed, string $ephemeral): string {
		$s = SealedBox::openV2($sealed, $this->seed, AppUnlock::SEAL_SCOPE);
		$z = $this->chip && $ephemeral !== ''
			? openssl_pkey_derive(WebPushDriver::public_key_from_point($ephemeral), $this->chip, 32) : '';
		return hash_hkdf('sha256', $s . $z, 32, 'joinery-app-unlock-v1:' . $this->host . ':' . $this->key->key,
			hash('sha256', $sealed . $ephemeral, true));
	}

	/** A request of this app: signed in with its key, carrying its window secret (or $secret). */
	public function request(callable $work, ?string $secret = null) {
		$session = SessionControl::get_instance();
		$session->set_api_user((int)$this->user->key, (int)$this->key->key, 0);
		$_SERVER['HTTP_X_JOINERY_UNLOCK'] = $secret ?? $this->secret;
		VaultUnlock::useAppWindow((int)$this->key->key, (int)$this->user->key, $_SERVER['HTTP_X_JOINERY_UNLOCK']);
		try {
			return $work();
		} finally {
			VaultUnlock::leaveCredentialWindowForTests();
			unset($_SERVER['HTTP_X_JOINERY_UNLOCK']);
			$session->clear_api_user();
		}
	}

	/** One of the app's actions, as the API runs it. */
	public function call(string $action, array $in = array(), ?string $secret = null): LogicResult {
		return $this->request(function () use ($action, $in) {
			return harness_call_logic('logic/' . $action . '_logic.php', $action . '_logic', $in);
		}, $secret);
	}

	/** Whether a request with this app's secret (or $secret) reads Private content. */
	public function reads(?string $secret = null): bool {
		return $this->request(function () { return VaultUnlock::isOpen((int)$this->user->key)
			&& VaultUnlock::secretKey((int)$this->user->key) !== null; }, $secret);
	}

	public function newSecret(): string {
		$this->secret = bin2hex(random_bytes(32));
		return hash('sha256', $this->secret);
	}

	/** status, Face ID, open: what the app does when a mailbox comes on the screen. */
	public function unlock(): LogicResult {
		$phone = $this->call('app_unlock_status')->data['phone'] ?? null;
		if (!$phone) {
			return $this->open('A' . str_repeat('a', 42), str_repeat('0', 64));
		}
		$sealed = SealedBox::b64url_decode($phone['sealed']);
		$ephemeral = (string)SealedBox::b64url_decode($phone['chip_ephemeral']);
		return $this->open(SealedBox::b64url($this->kek($sealed, $ephemeral)), hash('sha256', $sealed));
	}

	public function open(string $answer, string $sealed_hash): LogicResult {
		$this->sent = array($answer, $sealed_hash);
		return $this->call('app_unlock_open', array('answer' => $answer, 'sealed_hash' => $sealed_hash, 'holder' => $this->newSecret()));
	}

	public function row(): ?UserEncryptionWrapping {
		$vault = UserEncryptionVault::loadForUser((int)$this->user->key);
		return $vault ? UserEncryptionWrapping::forAppKey((int)$vault->key, (int)$this->key->key) : null;
	}

	/** The whole way through the page with $confirm (credential or phrase input made from the page's options). Returns finish's result. */
	public function setUp(callable $confirm): LogicResult {
		$started = $this->call('app_unlock_start', $this->startInput());
		if ($started->error) {
			return $started;
		}
		$request = $started->data['request'];
		$options = app_unlock_page('options', array('request' => $request));
		if ($options->error) {
			return $options;
		}
		$confirmed = app_unlock_page('confirm', array('request' => $request) + $confirm($options->data));
		if ($confirmed->error) {
			return $confirmed;
		}
		return $this->finish($request, app_unlock_code($confirmed->data['return_url']));
	}

	public function finish(string $request, string $code): LogicResult {
		return $this->call('app_unlock_finish', array('request' => $request, 'code' => $code, 'holder' => $this->newSecret()));
	}
}

/** A call of the page: nobody is signed in there. */
function app_unlock_page(string $step, array $in): LogicResult {
	return harness_call_logic('logic/app_unlock_' . $step . '_logic.php', 'app_unlock_' . $step . '_logic', $in);
}

/** The code in a return link. */
function app_unlock_code(string $url): string {
	return preg_match('/[?&]code=([0-9a-f]{64})/', $url, $m) ? $m[1] : '';
}

function app_unlock_reason(LogicResult $r): string {
	return $r->error ? (string)($r->data['reason'] ?? 'none') : 'ok';
}

/**
 * A person whose software passkey opens their vault. vault_fixture_vault()'s
 * array, with 'soft' (the SoftKey) and 'confirm' (what setUp() takes).
 */
function app_unlock_person(string $suffix, int $codes = 5): array {
	$user = make_user('AppUnlock' . $suffix);
	$soft = new SoftKey(-7);
	$passkey = app_unlock_register($user, $soft);
	$fx = vault_fixture_vault($suffix, '', $codes, $user, $passkey);
	$fx['soft'] = $soft;
	$fx['confirm'] = function (array $options) use ($soft, $user, $fx) {
		return array('credential' => app_unlock_touch($soft, $user, $options['options'], $fx['kek']));
	};
	return $fx;
}

/**
 * A person whose vault a passphrase opens. 'confirm' answers the page with the
 * phrase, and $with_app turns an authenticator app on, whose code goes with it
 * (one code works once: one set-up for such a person in 30 seconds).
 */
function app_unlock_phrase_person(string $suffix, string $phrase = 'correct horse battery staple', bool $with_app = false): array {
	$fx = vault_fixture_vault('AppUnlock' . $suffix, $phrase, 5);
	if ($with_app) {
		$fx['user']->enable_totp('JBSWY3DPEHPK3PXP');
		$fx['user']->save();
	}
	$fx['confirm'] = function (array $options) use ($fx, $with_app) {
		return array('passphrase_kek' => array(SealedBox::b64url($fx['passphrase_kek'])),
			'totp_code' => $with_app ? \OTPHP\TOTP::createFromSecret('JBSWY3DPEHPK3PXP')->at(time()) : null);
	};
	return $fx;
}

/** Register $soft for $user as their browser would. */
function app_unlock_register(User $user, SoftKey $soft): Passkey {
	$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
	$session = SessionControl::get_instance();
	$session->set_api_user((int)$user->key);
	try {
		$service = new PasskeyService();
		[$passkey] = $service->verifyRegistration(pkt_register_response($soft, $service->getRegistrationOptions($user), $origin,
			(string)parse_url($origin, PHP_URL_HOST)), 'Software passkey');
	} finally {
		$session->clear_api_user();
	}
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	return $passkey;
}

/** The passkey's answer to the page's options, with $prf as its secret (null: it returns none). */
function app_unlock_touch(SoftKey $soft, User $user, array $options, ?string $prf, array $mut = array()): array {
	$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
	return json_decode(pkt_assert_response($soft, $options, $origin, (string)parse_url($origin, PHP_URL_HOST),
		pkt_b64u((string)$user->key), $mut + ($prf === null ? array() : array('prf' => $prf))), true);
}

/** Notes of this person's vault events of one kind, oldest first. */
function app_unlock_events(int $user_id, string $event): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT evl_note FROM evl_event_logs WHERE evl_usr_user_id = ? AND evl_event = ? ORDER BY evl_event_log_id');
	$q->execute(array($user_id, $event));
	return $q->fetchAll(PDO::FETCH_COLUMN);
}

/** An address no other run uses, so nobody's wrong answers count here. */
function app_unlock_new_address(): void {
	$_SERVER['REMOTE_ADDR'] = '2001:db8:' . implode(':', str_split(bin2hex(random_bytes(12)), 4));
}

/** The alert mails of a suite that is not about them go nowhere (harness_captured_mail() still sees its own). */
function app_unlock_no_mail(): void {
	$was = EmailSender::$capture;
	EmailSender::$capture = function () { return true; };
	harness_defer(function () use ($was) { EmailSender::$capture = $was; });
}

/** $fx's person signed in to the website in this process's session, just confirmed. */
function app_unlock_browser(array $fx): void {
	$session = SessionControl::get_instance();
	$session->store_session_variables($fx['user']);
	if (isset($fx['soft'])) {
		$service = new PasskeyService();
		$service->verifyStepUp(json_encode(app_unlock_touch($fx['soft'], $fx['user'], $service->getStepUpOptions($fx['user']), null)), $fx['user']);
	} else {
		$session->stamp_second_factor();
	}
}

/** A browser's own action, as its page calls it. */
function app_unlock_browser_call(string $action, array $in = array()): LogicResult {
	return harness_call_logic('logic/' . $action . '_logic.php', $action . '_logic', $in);
}
