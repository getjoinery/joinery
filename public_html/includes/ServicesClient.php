<?php
/**
 * ServicesClient — this site's side of the services it rents from a Joinery
 * deployment: outbound mail and backup storage
 * (specs/services_phase2_platform.md §4, §9).
 *
 * The connection is three core settings — services_url, and the key pair
 * the Connect flow sealed here — and the key pair is this site's identity
 * at the operator. Everything the site asks goes through the one ServiceClient
 * shape: enrol, status and release for each service, and the five shelf
 * broker calls the backup engine makes for a `managed` target.
 *
 * What the answers do to this site lives here too: applyMailEnrolment()
 * writes the nine send settings through HostedMailSettingsMap (the same list
 * a Managed node's script uses) and records what the operator said about the
 * sender domain; storeConnection() seals the pair; the daily poll writes the
 * banner settings from status().
 *
 * @version 1.8 - the Connect return carries a one-time code, and the site collects its key with it from the operator
 * @version 1.7 - status() says where this site's own backups stand (backupWord()); stillPayingLine(): what an owner who
 *                stopped using a service is told while its subscription goes on
 * @version 1.6 - status() tells the operator this site's backup schedule while it has backup storage there, so a weekly
 *                schedule is not reported there as stopped
 * @version 1.5 - offered(): Joinery's email and backup storage show only on a site already linked
 * @version 1.4 - mailOffered(): whether this site can offer the email service as a choice; signupUrl(): the operator's
 *                forwarding address for an outside service's sign-up
 * @version 1.3 - enrolAi(): a bundle site collects its AI credit key (specs/hosted_ai_credit.md WP8)
 * @version 1.2 - applyShelfEnrolment() writes the `managed` backup target an enrol answers, and makes it where
 *                backups go; serviceTarget(); a released shelf switches that target off (specs/easy_signup_completion.md WP4)
 * @version 1.1 - shelfVerifiedRun(): report a passed verify of a chain to backup storage (specs/storage_targets.md F1)
 * @version 1.0
 */
class ServicesClient extends ServiceClient {

	/** The email_service value a site sends through the operator's account with. */
	const MAIL_SERVICE_KEY = 'joinery_services';

	public function __construct() {
		parent::__construct('services_url', 'services_api_public_key', 'services_api_secret_key', 'server_manager');
	}

	protected function label(): string {
		return 'getjoinery';
	}

	protected function notConfiguredMessage(): string {
		return 'This site is not connected to a getjoinery account yet. Use the Connect button on the setup wizard\'s Email or Backups step.';
	}

	/** Write a setting and drop the cached read, so this request sees what it wrote. */
	private static function put(string $name, string $value): void {
		Setting::put($name, $value);
		Globalvars::get_instance()->forget_setting($name);
	}

	// ── The connection ────────────────────────────────────────────────────────

	/** Is this site linked to an account at the operator? */
	public static function connected(): bool {
		return (new self())->configured();
	}

	/** The account the site is linked to, as the Connect return recorded it. */
	public static function account(): string {
		return trim((string)Globalvars::get_instance()->get_setting('services_account', false, true));
	}

	/**
	 * Where this site sends someone to open their own account at an outside
	 * service: the operator's forwarding address, which adds the operator's
	 * referral link where it has one. '' with no operator, and the caller
	 * keeps the service's own address.
	 */
	public static function signupUrl(string $service): string {
		$operator = self::operatorUrl();
		return strpos($operator, 'https://') === 0
			? $operator . '/server_manager/open?service=' . rawurlencode($service) : '';
	}

	/**
	 * Whether this site shows Joinery's own email and backup storage as
	 * choices. They are not offered to a site that installed itself: such a
	 * site brings its own email provider and storage account. A site linked
	 * earlier keeps what it has.
	 */
	public static function offered(): bool {
		return self::connected();
	}

	/** offered(), and the email provider is among the ones the site has. */
	public static function mailOffered(): bool {
		return self::offered() && isset(EmailSender::getAvailableServices()[self::MAIL_SERVICE_KEY]);
	}

	/** The operator's base URL, or '' when unset. */
	public static function operatorUrl(): string {
		return (new self())->serviceUrl();
	}

	/** This site's own hostname: the label the operator records, and the sender domain's parent. */
	public static function host(): string {
		$web = trim((string)Globalvars::get_instance()->get_setting('webDir'));
		$host = $web !== '' ? preg_replace('#^https?://#', '', rtrim($web, '/')) : (string)($_SERVER['HTTP_HOST'] ?? '');
		$host = strtolower(trim((string)preg_replace('/:\d+$/', '', (string)$host)));
		return (string)preg_replace('#/.*$#', '', $host);
	}

	/**
	 * Seal the pair the Connect return delivered, and remember the account.
	 * The secret is sealed wherever this site has a secret_box_key.
	 */
	public static function storeConnection(string $public_key, string $secret_key, string $account): void {
		self::put('services_api_public_key', trim($public_key));
		self::put('services_api_secret_key', ServiceClient::storedSecret('services_api_secret_key', trim($secret_key)));
		self::put('services_account', trim($account));
	}

	/** Forget the pair. Refused while a service is still held — release first (§4). */
	public static function clearConnection(): void {
		self::put('services_api_public_key', '');
		self::put('services_api_secret_key', '');
		self::put('services_account', '');
		self::put('services_mail_state', '');
	}

	// ── The Connect flow, this side ───────────────────────────────────────────

	/** The page the operator sends the key back to. */
	public static function returnUrl(): string {
		$host = self::host();
		$scheme = (in_array($host, array('localhost', '127.0.0.1'), true)) ? 'http' : 'https';
		return $scheme . '://' . $host . '/services_connected';
	}

	/**
	 * Start the link: mint the single-use state bound to this browser session
	 * and answer the operator's authorise URL to send the owner to.
	 */
	public static function connectUrl(string $step = 'mail_send'): string {
		$operator = self::operatorUrl();
		if ($operator === '') {
			throw new ServiceClientException('No services URL is set on this site.');
		}
		// The proof stays in this session; the operator is shown its hash, and
		// hands the key only to who brings the proof with the code.
		$proof = bin2hex(random_bytes(32));
		$state = OAuth2State::issue('getjoinery', 'services_connect', array(), array('step' => $step, 'proof' => $proof), self::returnUrl());
		return $operator . '/services/authorize?' . http_build_query(array(
			'site' => self::host(), 'return' => self::returnUrl(), 'state' => $state, 'challenge' => hash('sha256', $proof),
		));
	}

	/**
	 * The landing: the state is consumed (a redirect that lands twice, or
	 * with a spent state, is refused), the one-time code is traded for the key
	 * pair at the operator, the pair is sealed, the account is read from the
	 * operator. Answers where to send the owner next and what
	 * to tell them.
	 *
	 * @return array{ok:bool, message:string, step:string}
	 */
	public static function finishConnect(array $query): array {
		$flow = OAuth2State::validate(trim((string)($query['state'] ?? '')));
		$step = is_array($flow) ? (string)($flow['payload']['step'] ?? 'mail_send') : 'mail_send';
		if ($flow === null || ($flow['purpose'] ?? '') !== 'services_connect') {
			return array('ok' => false, 'step' => $step,
				'message' => 'That connection link has expired or was already used. Press Connect again.');
		}
		if ((string)($query['error'] ?? '') !== '') {
			return array('ok' => false, 'step' => $step, 'message' => 'The link was not approved on getjoinery. Nothing changed here.');
		}
		$code = trim((string)($query['code'] ?? ''));
		if ($code === '') {
			return array('ok' => false, 'step' => $step, 'message' => 'getjoinery sent no connection code back. Nothing changed here. Try again later.');
		}
		try {
			$pair = (new self())->send('services_redeem', array('code' => $code,
				'proof' => (string)($flow['payload']['proof'] ?? ''), 'host' => self::host()), array());
		} catch (ServiceClientException $e) {
			return array('ok' => false, 'step' => $step, 'message' => $e->getMessage());
		}
		$public_key = trim((string)($pair['public_key'] ?? ''));
		$secret_key = trim((string)($pair['secret_key'] ?? ''));
		if (!preg_match('/^public_[a-z0-9]{8,64}$/i', $public_key) || !preg_match('/^secret_[a-z0-9]{8,64}$/i', $secret_key)) {
			return array('ok' => false, 'step' => $step, 'message' => 'The key that came back is not in the shape getjoinery mints. Press Connect again.');
		}
		self::storeConnection($public_key, $secret_key, '');
		$account = '';
		try {
			$status = (new self())->status();
			$account = trim((string)($status['account'] ?? ''));
		} catch (\Throwable $e) {
			error_log('ServicesClient: status after connect failed: ' . $e->getMessage());
		}
		if ($account !== '') {
			self::put('services_account', $account);
		}
		return array('ok' => true, 'step' => $step,
			'message' => 'This site is connected to your getjoinery account' . ($account !== '' ? ' (' . $account . ')' : '') . '.');
	}

	// ── The services ──────────────────────────────────────────────────────────

	public function enrolMail(): array {
		$answer = $this->call('services_enroll', array('service' => 'mail', 'host' => self::host()));
		self::recordMailAnswer($answer);
		return $answer;
	}

	/**
	 * Collect this site's AI credit key from getjoinery (specs/hosted_ai_credit.md
	 * WP8) and write it where Joinery AI's hosted endpoint reads it. Returns
	 * whether a key was written. The key is never logged or returned.
	 */
	public function enrolAi(): bool {
		$answer = $this->call('services_enroll', array('service' => 'ai', 'host' => self::host()));
		$key = (string)($answer['api_key'] ?? '');
		if ($key === '' || strlen($key) > 256 || preg_match('/[^\x20-\x7e]/', $key)) {
			return false;
		}
		Setting::put('joinery_ai_hosted_api_key', $key);
		return true;
	}

	public function enrolShelf(): array {
		return $this->call('services_enroll', array('service' => 'shelf', 'host' => self::host()));
	}

	/**
	 * Where this site's backups stand, in the word the operator's reminders
	 * go by: no_key (no proven recovery key, so none run), elsewhere (kept
	 * somewhere other than its backup storage) or ready.
	 */
	public static function backupWord(): string {
		if (!BackupRecoveryKey::is_ready()) {
			return 'no_key';
		}
		$target_id = (int)Globalvars::get_instance()->get_setting('backup_target_id');
		$target = $target_id > 0 ? new BackupTarget($target_id, TRUE) : null;
		if ($target !== null && $target->key && !$target->get('bkt_delete_time') && $target->get('bkt_enabled') && !$target->is_service()) {
			return 'elsewhere';
		}
		return ManagementNodeStatus::backs_up_this_site() ? 'elsewhere' : 'ready';
	}

	/**
	 * Every service this site holds, in the C2 shape; the mail answer is
	 * recorded. The site says where its own backups stand, and with backup
	 * storage there how often it backs up and verifies: the operator reports
	 * backups that stop, by that schedule.
	 */
	public function status(): array {
		$say = array('host' => self::host(), 'backups' => self::backupWord());
		if (self::serviceTarget() !== null) {
			$say['backup_frequency'] = BackupNightly::frequency();
			$say['verify_every_days'] = BackupRunner::verify_every_days();
		}
		$answer = $this->call('services_status', $say);
		if (isset($answer['services']['mail']) && is_array($answer['services']['mail'])) {
			self::recordMailAnswer($answer['services']['mail']);
		}
		return $answer;
	}

	/**
	 * What an owner who stopped using a service is told while the
	 * subscription for it goes on: HTML, or '' when a release answered none
	 * ($paying, the answer's own field). Only its owner can cancel it, on the
	 * operator's site.
	 */
	public static function stillPayingLine($paying): string {
		$url = is_array($paying) ? (string)($paying['cancel_url'] ?? '') : '';
		if (!preg_match('#^https://#i', $url)) {
			return '';
		}
		$line = 'The subscription you pay Joinery with still renews on its own. To stop paying, <a href="'
			. htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">cancel it on your Joinery account</a>.';
		$names = array('mail' => 'email', 'shelf' => 'backup storage');
		$on = array_values(array_intersect_key($names, array_flip(array_filter((array)($paying['still_on'] ?? array()), 'is_string'))));
		return $line . ($on ? ' It also pays for this site\'s ' . implode(' and ', $on)
			. ', which would then stop at the end of the period you have paid for.' : '');
	}

	public function release(string $service): array {
		$answer = $this->call('services_release', array('service' => $service));
		if ($service === 'mail') {
			self::recordMailAnswer($answer);
		}
		if ($service === 'shelf') {
			// Released: nothing more can be written there. The row stays, so
			// the backups already kept read back until getjoinery prunes them.
			$target = self::serviceTarget();
			if ($target !== null && $target->get('bkt_enabled')) {
				$target->set('bkt_enabled', false);
				$target->save();
			}
			// Backups no longer go anywhere: said as "no backup target" by
			// every surface that reads it, not a run skipped in silence.
			if ($target !== null && (int)Globalvars::get_instance()->get_setting('backup_target_id') === (int)$target->key) {
				self::put('backup_target_id', '0');
			}
		}
		return $answer;
	}

	// ── The backup storage broker ──────────────────────────────────────────────────────

	public function shelfBeginRun(string $profile, string $chain, array $artifacts): array {
		return $this->call('shelf_begin_run', array('profile' => $profile, 'chain' => $chain, 'artifacts' => $artifacts));
	}

	public function shelfSign(int $run_id, string $name, string $operation, array $args = array()): array {
		return $this->call('shelf_sign', array('run_id' => $run_id, 'name' => $name, 'operation' => $operation) + $args);
	}

	public function shelfList(string $prefix = ''): array {
		return $this->call('shelf_list', array('prefix' => $prefix));
	}

	public function shelfFinishRun(int $run_id, array $completed, string $chain = ''): array {
		return $this->call('shelf_finish_run', array('run_id' => $run_id, 'completed' => $completed, 'chain' => $chain));
	}

	public function shelfVerifiedRun(int $run_id): array {
		return $this->call('shelf_verified_run', array('run_id' => $run_id));
	}

	public function shelfStatus(): array {
		return $this->call('shelf_status', array());
	}

	// ── What a backup storage answer does here ────────────────────────────────

	/** The name this site's getjoinery backup storage target is shown by. */
	const SHELF_TARGET_NAME = 'getjoinery backup storage';

	/**
	 * This site's getjoinery backup storage target, switched on or off, or
	 * null when it never enrolled. One per site: enrolling again updates it.
	 */
	public static function serviceTarget(): ?BackupTarget {
		$rows = new MultiBackupTarget(array('provider' => StorageProvider::SERVICE, 'deleted' => false),
			array('bkt_backup_target_id' => 'ASC'), 1);
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}

	/**
	 * An entitled backup storage enrol answer: write the `managed` target where
	 * getjoinery keeps this site's backups — its bucket and folder, never a
	 * credential — and make it where backups go. The engine names every key
	 * {prefix}/{folder}/site/…, and getjoinery signs only inside its folder,
	 * recorded as backup_service_folder (BackupRunner::slug_for()). The site's
	 * own slug is left as it is, so backups already in a bucket of its own keep
	 * their names, and are pruned there again if it goes back to one.
	 *
	 * @return BackupTarget|null the target, or null when the answer grants nothing
	 */
	public static function applyShelfEnrolment(array $answer): ?BackupTarget {
		if (empty($answer['entitled']) || empty($answer['shelf']) || !is_array($answer['shelf'])) {
			return null;
		}
		$shelf = $answer['shelf'];
		$slug = trim((string)($shelf['slug'] ?? ''));
		$bucket = trim((string)($shelf['bucket'] ?? ''));
		if ($slug === '' || $bucket === '') {
			throw new ServiceClientException('getjoinery answered without saying where this site\'s backups are kept.');
		}
		BackupRunner::validate_slug($slug);

		$target = self::serviceTarget() ?? new BackupTarget(NULL);
		if (!$target->key) {
			$target->set('bkt_name', self::SHELF_TARGET_NAME);
			$target->set('bkt_provider', StorageProvider::SERVICE);
		}
		$target->set('bkt_bucket', $bucket);
		$target->set('bkt_path_prefix', trim((string)($shelf['path_prefix'] ?? '')));
		$target->set('bkt_enabled', true);
		$target->save();

		self::put('backup_service_folder', $slug);
		self::put('backup_target_id', (string)$target->key);
		BackupNightly::maybe_activate();
		return $target;
	}

	// ── What the mail answers do here ─────────────────────────────────────────

	/**
	 * An entitled enrol answer carries the send values: write them through
	 * the shared map (email_service = getjoinery, the SMTP values beneath)
	 * and keep what the operator said about the sender domain.
	 */
	public static function applyMailEnrolment(array $answer): array {
		if (empty($answer['entitled']) || empty($answer['mail']) || !is_array($answer['mail'])) {
			return array();
		}
		$values = $answer['mail'];
		$values['service'] = self::MAIL_SERVICE_KEY;
		$written = HostedMailSettingsMap::apply($values);
		self::recordMailAnswer($answer);
		return $written;
	}

	/**
	 * The last word from the operator on this site's mail: sender domain,
	 * whether it has verified, the records, the state, the date, the notice.
	 */
	public static function mailState(): array {
		$raw = trim((string)Globalvars::get_instance()->get_setting('services_mail_state', false, true));
		$decoded = $raw === '' ? null : json_decode($raw, true);
		return is_array($decoded) ? $decoded : array();
	}

	/** Keep the C2 fields for mail, never a credential. */
	public static function recordMailAnswer(array $answer): void {
		$mail = isset($answer['mail']) && is_array($answer['mail']) ? $answer['mail'] : array();
		$state = array(
			'domain'       => (string)($answer['domain'] ?? $mail['domain'] ?? ''),
			'domain_state' => (string)($answer['domain_state'] ?? $mail['domain_state'] ?? ''),
			'records'      => (array)($answer['records'] ?? $mail['records'] ?? array()),
			'state'        => (string)($answer['state'] ?? ''),
			'entitled'     => !empty($answer['entitled']),
			'paid_until'   => (string)($answer['paid_until'] ?? ''),
			'notice'       => (string)($answer['notice'] ?? ''),
			'manage_url'   => (string)($answer['manage_url'] ?? ''),
			'checked_time' => gmdate('Y-m-d H:i:s'),
		);
		self::put('services_mail_state', json_encode($state));
	}

	/** Is this site's outbound mail the operator's? */
	public static function mailEnrolled(): bool {
		return trim((string)Globalvars::get_instance()->get_setting('email_service', false, true)) === self::MAIL_SERVICE_KEY;
	}
}
