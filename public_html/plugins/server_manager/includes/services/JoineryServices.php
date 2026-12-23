<?php
/**
 * JoineryServices — the operator side of the services a self-hosted site
 * rents from this plane: outbound mail and backup storage
 * (specs/services_phase2_platform.md §2–§6, umbrella contract C2).
 *
 * A site reaches this through three API actions over its connected key
 * (services_enroll, services_status, services_release); an operator reaches
 * it from the Service Tenants admin page (grant, release); the reconcile
 * reaches it through the two ladder acts (suspend, reactivate). Every path
 * lands on one ServiceTenant row per site per service, keyed by the key.
 *
 * WHAT DECIDES: the date. A row with no svt_paid_until, or one that has
 * passed, is not entitled; enrol says so and mints nothing. A row with a date
 * ahead gets the service built in the enrol call itself — a self-hosted site
 * has no node to wait for, so mail's subaccount, sender domain and SMTP user
 * are minted at once and the credential goes back in the response — and the
 * shelf needs nothing minted at all: a slug and a prefix, and the broker
 * signs inside them.
 *
 * ENROL IS IDEMPOTENT ON THE ROW, and for mail it means a working credential
 * every time: the SMTP password is never stored on this plane, so a second
 * enrol removes the tenant's SMTP user and mints a fresh one inside the same
 * subaccount. The subaccount and the sender domain are created once and kept.
 *
 * THE MASTER KEYS NEVER LEAVE THIS MACHINE. What crosses to a site is one
 * SMTP username and password inside its own subaccount, or nothing (backup storage).
 *
 * A NODE-LINKED ROW — a Managed site moved to its customer's own cloud
 * account (specs/managed_to_self_hosted_transfer.md §5a) — is reached only
 * from this side: the reconcile and the operator. Its backup storage is the
 * node's fleet backups, so its suspend and reactivate switch those, and its
 * figure is what the node's backups occupy.
 *
 * @version 1.21 - a site's status call says where its own backups stand (noteBackupWord()); paidWithoutBackup(): a
 *                 customer who pays for backup storage and has had no backup here for three days; a release
 *                 answers the subscription that goes on paying (stillPaying())
 * @version 1.20 - status() keeps the site's own backup schedule on its backup storage row
 * @version 1.19 - the grace and notice days take a whole number only; anything else is the shipped one
 * @version 1.18 - a service that comes back is no longer marked pruned: its new backups can be read, and go again
 *                 90 days after a later stop
 * @version 1.17 - a sending domain SMTP2GO says it "doesn't" hold counts as removed, not as a removal to retry
 * @version 1.16 - the mail subaccount name carries the tenant number (a closed name is never free again)
 * @version 1.15 - the forwarding address also knows linode (its referral link), backblaze and amazon_s3
 * @version 1.14 - a row paid for with a test-mode payment names its things test_, whatever the sandbox switch says
 * @version 1.13 - signupTarget(): where the forwarding address sends a visitor for an outside service
 * @version 1.12 - enrolAi claims the collection under the row lock before minting (B12) and refuses a suspended bundle (B16)
 * @version 1.11 - enrolAi: one fresh key a day once one is held, the old one retired in two steps, pending
 *                while there is none (reviewer2 B2, B3)
 * @version 1.10 - AI credit for a bundle site connected by key: status carries its banner row and whether it needs a key,
 *                and an enrol for service 'ai' hands over a fresh capped key (specs/hosted_ai_credit.md WP8)
 * @version 1.9 - an enrol makes sure the tenant's subaccount carries its own webhook (Smtp2GoLeg::ensureWebhook)
 * @version 1.8 - selling (specs/services_phase3_selling_nudge.md §1, §2): status carries the offer on sale and
 *               each row's renews; an unpaid row's notice names the offer and where to buy it; noticeDays()
 * @version 1.7 - the released-mail notice names the provider's two records on the site's domain
 * @version 1.6 - the mail subaccount is created at the allowance, with no member email (B160)
 * @version 1.5 - releasing mail removes the sender domain and the SMTP user before closing the subaccount
 * @version 1.4 - releasing backup storage drains the customer's space; reactivating gives it one again
 * @version 1.3 - backup storage for a customer lives in its storage space: enrol opens one on the target
 *                Where new backups go names, and the coordinates a site writes are that space's
 * @version 1.2 - shelfTarget() is the target Where new backups go names, never inferred from the enabled targets
 * @version 1.1 - node-linked rows: backup storage acts on the node's fleet backups (NodeBackupShelf)
 * @version 1.0
 */
class JoineryServicesException extends Exception {}

class JoineryServices {

	/** Percentage of an allowance at which the site's banner warns. */
	const WARN_PERCENT = 80;

	// ── Plane settings ────────────────────────────────────────────────────────

	/** Blank, or no whole number, reads as the declared default; 0 is a real answer. */
	public static function graceDays(): int {
		return LibraryFunctions::whole_number(Globalvars::get_instance()->get_setting('server_manager_services_grace_days', false, true), 14);
	}

	/**
	 * Is this active row past its date but still inside the grace? Everything
	 * the customer rents keeps working until the day the notices name
	 * (ServiceTenantLadder::graceEnds). A row the reconcile has not seen lapse
	 * yet is counted from the paid-through date itself.
	 */
	public static function inGrace(ServiceTenant $row, ?string $now = null): bool {
		if ((string)$row->get('svt_state') !== ServiceTenant::STATE_ACTIVE
				|| trim((string)$row->get('svt_paid_until')) === '' || $row->entitled($now)) {
			return false;
		}
		$from = trim((string)$row->get('svt_lapse_time')) !== '' ? 'svt_lapse_time' : 'svt_paid_until';
		$ends = ServiceTenantLadder::graceEnds($row, $from, self::graceDays());
		return $ends !== null && ($now ?? gmdate('Y-m-d H:i:s')) <= $ends;
	}

	/** Days before a paid-through date that the reminders begin; read as graceDays() is. */
	public static function noticeDays(): int {
		return LibraryFunctions::whole_number(Globalvars::get_instance()->get_setting('server_manager_services_notice_days', false, true), 21);
	}

	/**
	 * The cheapest product on sale for these services, as the site is told it:
	 * {label, price, url}, or null when nothing is on sale. The price is the
	 * product's; the url is the connected sites page, where the buying is.
	 */
	public static function offer(): ?array {
		if (!class_exists('JoineryServicesFulfillment')) {
			return null;
		}
		$offers = JoineryServicesFulfillment::offers();
		if (!$offers) {
			return null;
		}
		return array(
			'label' => $offers[0]['label'],
			'price' => $offers[0]['price'],
			'url'   => self::manageUrl(),
		);
	}

	/** What an unpaid row tells the site: what is on sale, and where to buy it. */
	public static function unpaidNotice(): string {
		$offer = self::offer();
		if ($offer === null) {
			return 'getjoinery\'s email and backup storage are not on sale yet.';
		}
		return 'This site is not paid for yet. getjoinery\'s email and backup storage are ' . $offer['price']
			. ' for one site, bought from your connected sites on getjoinery.';
	}

	/** The allowance in the service's own unit: sends a month, or bytes in backup storage. */
	public static function allowance(string $service): int {
		if ($service === ServiceTenant::SERVICE_MAIL) {
			return Smtp2GoLeg::sendAllowance();
		}
		$gb = (int)Globalvars::get_instance()->get_setting('server_manager_hosted_shelf_allowance_gb', true, true);
		return max(1, $gb) * 1073741824;
	}

	/** The first door: the referral link for the service's own-account path, or ''. */
	public static function referralUrl(string $service): string {
		$name = $service === ServiceTenant::SERVICE_MAIL
			? 'server_manager_smtp2go_referral_url' : 'server_manager_storage_referral_url';
		$url = trim((string)Globalvars::get_instance()->get_setting($name, false, true));
		return strpos($url, 'https://') === 0 ? $url : '';
	}

	/**
	 * Where /server_manager/open sends a visitor for an outside service named
	 * in its address: the stored referral link, else the service's own page.
	 * Null for a name it does not forward. The names and addresses are fixed
	 * here: nothing in a request chooses the destination.
	 */
	public static function signupTarget(string $name): ?string {
		// name => the setting holding its referral link ('' when there is none), the service's own page.
		$known = array(
			'smtp2go'   => array('server_manager_smtp2go_referral_url', 'https://www.smtp2go.com/'),
			'linode'    => array('server_manager_linode_referral_url', 'https://login.linode.com/signup'),
			'backblaze' => array('', 'https://www.backblaze.com/sign-up/cloud-storage'),
			'amazon_s3' => array('', 'https://portal.aws.amazon.com/billing/signup'),
		);
		if (!isset($known[$name])) {
			return null;
		}
		$referral = $known[$name][0] === '' ? ''
			: trim((string)Globalvars::get_instance()->get_setting($known[$name][0], false, true));
		return strpos($referral, 'https://') === 0 ? $referral : $known[$name][1];
	}

	public static function actionLabel(string $service): string {
		return $service === ServiceTenant::SERVICE_MAIL ? 'Use your own email account' : 'Use your own storage';
	}

	/** Where the account holder sees their connected sites and each service's date. */
	public static function manageUrl(): string {
		$host = trim((string)Globalvars::get_instance()->get_setting('webDir'));
		return $host === '' ? '' : 'https://' . $host . '/profile/server_manager/services';
	}

	/**
	 * The plane's backup storage target: the one Where new backups go names
	 * (server_manager_backup_target_id), when it exists and is switched on.
	 * Null otherwise; nothing is inferred (specs/storage_targets.md R6).
	 */
	public static function shelfTarget(): ?BackupTarget {
		$id = (int)Globalvars::get_instance()->get_setting('server_manager_backup_target_id', false, true);
		if ($id <= 0) {
			return null;
		}
		try {
			$target = new BackupTarget($id, TRUE);
			return ($target->key && $target->get('bkt_enabled') && !$target->get('bkt_delete_time')) ? $target : null;
		} catch (\Throwable $e) {
			return null;
		}
	}

	// ── The row ───────────────────────────────────────────────────────────────

	/** A host label as the site reports it; '' when it is not a hostname. */
	public static function cleanHost(string $host): string {
		$host = strtolower(trim($host));
		$host = preg_replace('#^https?://#', '', $host);
		$host = rtrim($host, '/');
		if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $host)) {
			return '';
		}
		return $host;
	}

	/**
	 * The tenant row for this key and service, created at `unpaid` on first
	 * contact. The host label is refreshed every time the site says it.
	 */
	public static function tenant(int $user_id, int $key_id, string $service, string $host): ServiceTenant {
		if (!in_array($service, ServiceTenant::SERVICES, true)) {
			throw new JoineryServicesException('Unknown service: ' . $service);
		}
		if ($key_id <= 0) {
			throw new JoineryServicesException('A site is identified by its connected key; this request carried none.');
		}
		$row = ServiceTenant::forKey($key_id, $service);
		if ($row === null) {
			$row = new ServiceTenant(NULL);
			$row->set('svt_usr_user_id', $user_id);
			$row->set('svt_apk_api_key_id', $key_id);
			$row->set('svt_service', $service);
			$row->set('svt_state', ServiceTenant::STATE_UNPAID);
			$row->set('svt_allowance', self::allowance($service));
		} elseif ((int)$row->get('svt_usr_user_id') !== $user_id) {
			throw new JoineryServicesException('This key belongs to a different account than the tenant row it names.');
		}
		if ($host !== '' && $host !== (string)$row->get('svt_host')) {
			$row->set('svt_host', $host);
		}
		$row->save();
		if (trim((string)$row->get('svt_slug')) === '') {
			$row->set('svt_slug', 't' . intval($row->key));
			$row->save();
		}
		return $row;
	}

	// ── Enrol ─────────────────────────────────────────────────────────────────

	/**
	 * Enrol the site for one service. Returns the response the site acts on;
	 * throws JoineryServicesException with a user-facing sentence on refusal.
	 */
	public static function enrol(int $user_id, int $key_id, string $service, string $host,
			?Smtp2GoClient $client = null): array {
		$host = self::cleanHost($host);
		if ($host === '') {
			throw new JoineryServicesException('The site has to say its own hostname to enrol.');
		}
		if ($service === self::SERVICE_AI) {
			return self::enrolAi($user_id, $key_id);
		}
		$row = self::tenant($user_id, $key_id, $service, $host);
		$now = gmdate('Y-m-d H:i:s');

		if (!$row->entitled($now)) {
			return self::statusOf($row) + array('entitled' => false);
		}

		// Entitled from a stopped rung: back in place first.
		$state = (string)$row->get('svt_state');
		if ($state === ServiceTenant::STATE_SUSPENDED || $state === ServiceTenant::STATE_RELEASED) {
			self::reactivate($row, $client);
		}

		if ($service === ServiceTenant::SERVICE_MAIL) {
			$out = self::enrolMail($row, $host, $client ?? Smtp2GoClient::fromSettings());
		} else {
			$out = self::enrolShelf($row);
		}
		return self::statusOf($row) + array('entitled' => true) + $out;
	}

	/**
	 * Build the tenant's mail at the provider, all at once, and hand back the
	 * send values plus the DNS records. The password is not kept here.
	 */
	private static function enrolMail(ServiceTenant $row, string $host, ?Smtp2GoClient $client): array {
		if ($client === null) {
			$row->set('svt_notice', 'Outbound mail is not configured on this plane yet.');
			$row->save();
			throw new JoineryServicesException('Outbound mail is not available from this operator yet: no mail provider is configured.');
		}
		$prefix = self::externalNamePrefix($row);
		if ((string)$row->get('svt_state') === ServiceTenant::STATE_UNPAID) {
			$row->set('svt_state', ServiceTenant::STATE_PROVISIONING);
			$row->save();
		}

		try {
			// The subaccount, once. Saved the moment it exists: a crash before
			// the limit call must not orphan it at the provider.
			$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
			if ($subaccount === '') {
				// The tenant's number makes the name unique: the provider keeps a
				// closed subaccount's name for good (ProvisionHostedMail does the same).
				$subaccount = Smtp2GoLeg::createSubaccount($client,
					$prefix . 'Joinery services — ' . $host . ' #' . (int)$row->key, self::allowance(ServiceTenant::SERVICE_MAIL));
				$row->set('svt_provider_subaccount_id', $subaccount);
				$row->save();
			}
			Smtp2GoLeg::setLimit($client, $subaccount, self::allowance(ServiceTenant::SERVICE_MAIL));

			// The subaccount reports its sends here, for the tenant's sent
			// count. A gap is logged, never a refusal: the tenant's mail works
			// without it.
			try {
				$gap = Smtp2GoLeg::ensureWebhook($client, $subaccount);
			} catch (\Throwable $e) {
				$gap = 'The mail provider refused the webhook: ' . $e->getMessage();
			}
			if ($gap !== '') {
				error_log('JoineryServices: ' . $host . ': ' . $gap);
			}

			// The sender domain is the host's: a host change adds the new one
			// and releases the old (D2). Same host, same domain, nothing to do.
			$sender = Smtp2GoLeg::sendingDomain($host);
			$current = trim((string)$row->get('svt_provider_domain'));
			if ($current !== $sender) {
				if ($current !== '') {
					try {
						$client->removeDomain($subaccount, $current);
					} catch (\Throwable $e) {
						error_log('JoineryServices: releasing old sender domain ' . $current . ' failed: ' . $e->getMessage());
					}
				}
				$result = Smtp2GoLeg::addSenderDomain($client, $subaccount, $sender);
				$row->set('svt_provider_domain', $sender);
				$row->set('svt_mail_records', json_encode($result['records']));
				$row->set('svt_mail_state', ServiceTenant::MAIL_DOMAIN_ADDED);
				$row->save();
			}

			// The credential: fresh every enrol, the previous one removed. The
			// password lives in this response and in the site's sealed setting,
			// nowhere on this plane.
			$previous = trim((string)$row->get('svt_provider_user_id'));
			if ($previous !== '') {
				try {
					$client->removeSmtpUser($subaccount, $previous);
				} catch (\Throwable $e) {
					error_log('JoineryServices: removing SMTP user ' . $previous . ' failed: ' . $e->getMessage());
				}
			}
			$minted = Smtp2GoLeg::mintSmtpUser($client, $subaccount, (string)$row->get('svt_slug'), $prefix);
			$row->set('svt_provider_user_id', $minted['username'] !== '' ? $minted['username'] : $minted['id']);
			$row->set('svt_state', ServiceTenant::STATE_ACTIVE);
			$row->set('svt_notice', null);
			$row->save();

			self::probeMailDomain($row, $client);
		} catch (Smtp2GoLegException $e) {
			$row->set('svt_notice', $e->getMessage());
			$row->save();
			throw new JoineryServicesException($e->getMessage());
		} catch (Smtp2GoException $e) {
			$row->set('svt_notice', 'The mail provider refused a step: ' . $e->getMessage());
			$row->save();
			throw new JoineryServicesException('The mail provider refused a step: ' . $e->getMessage());
		}

		return array('mail' => Smtp2GoLeg::sendValues($minted['username'], $minted['password'], $sender)
			+ array('domain' => $sender, 'domain_state' => (string)$row->get('svt_mail_state'),
				'records' => $row->mailRecords()));
	}

	/** Ask the provider whether the sender domain verifies yet; record the answer. */
	public static function probeMailDomain(ServiceTenant $row, ?Smtp2GoClient $client): void {
		if ($client === null || (string)$row->get('svt_mail_state') === ServiceTenant::MAIL_DOMAIN_VERIFIED) {
			return;
		}
		$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
		$domain = trim((string)$row->get('svt_provider_domain'));
		if ($subaccount === '' || $domain === '') {
			return;
		}
		try {
			if ($client->verifyDomain($subaccount, $domain)) {
				$row->set('svt_mail_state', ServiceTenant::MAIL_DOMAIN_VERIFIED);
				$row->save();
			}
		} catch (\Throwable $e) {
			error_log('JoineryServices: verify probe for ' . $domain . ' failed: ' . $e->getMessage());
		}
	}

	/**
	 * Backup storage: nothing minted. A storage space — the customer's folder
	 * on the target Where new backups go names, opened on first enrol and kept
	 * after — and the broker signs inside it.
	 */
	private static function enrolShelf(ServiceTenant $row): array {
		try {
			$space = StorageSpace::open_default(StorageSpace::OWNER_TENANT, (int)$row->key);
		} catch (StorageSpaceException $e) {
			$row->set('svt_notice', $e->getMessage());
			$row->save();
			throw new JoineryServicesException('Backup storage could not be set up for this site: ' . $e->getMessage());
		}
		if ($space === null) {
			$row->set('svt_notice', 'No backup storage target is configured on this plane.');
			$row->save();
			throw new JoineryServicesException('Backup storage is not available from this operator yet: no backup storage target is configured.');
		}
		$row->set('svt_state', ServiceTenant::STATE_ACTIVE);
		$row->set('svt_notice', null);
		$row->save();
		return array('shelf' => self::shelfCoordinates($row, $space));
	}

	/** What the site writes into its `managed` target row: its active space, no credential in it. */
	public static function shelfCoordinates(ServiceTenant $row, StorageSpace $space): array {
		$target = $space->target();
		if ($target === null) {
			throw new JoineryServicesException('The backup storage target for this site has been deleted.');
		}
		$creds = array();
		try {
			$creds = (array)$target->get_credentials();
		} catch (\Throwable $e) {
			// A shelf whose credential cannot be opened is the plane's problem
			// to notice (the target's Test button); the site still gets its
			// coordinates and the broker says so when it is asked to sign.
		}
		return array(
			'slug'           => $space->folder(),
			'path_prefix'    => $space->prefix_part(),
			'prefix'         => $space->base(),
			'retention_days' => ServiceTenant::RETENTION_DAYS,
			'provider'       => (string)$target->get('bkt_provider'),
			'bucket'         => (string)$target->get('bkt_bucket'),
			'region'         => (string)($creds['region'] ?? ''),
			'endpoint'       => (string)($creds['endpoint'] ?? ''),
		);
	}

	// ── AI credit (specs/hosted_ai_credit.md WP8) ─────────────────────────────

	/** The enrol word a site uses to collect its AI credit key. */
	const SERVICE_AI = 'ai';

	/**
	 * The AI credit account of the site this key connects, or null. A bundle
	 * site's account hangs from its first service row.
	 */
	public static function aiAccountForKey(int $user_id, int $key_id): ?HostedAiAccount {
		$row = ServiceTenant::forKey($key_id, ServiceTenant::SERVICE_MAIL) ?? ServiceTenant::forKey($key_id, ServiceTenant::SERVICE_SHELF);
		if ($row === null || (int)$row->get('svt_usr_user_id') !== $user_id) {
			return null;
		}
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionHostedAi.php'));
		$anchor = ProvisionHostedAi::anchor_of($row) ?? $row;
		return HostedAiAccount::for_tenant((int)$anchor->key);
	}

	/** How often a site that already has a key may collect a fresh one. */
	const AI_COLLECT_EVERY_SECONDS = 86400;

	/**
	 * Hand a bundle site with no agent its AI credit key. The key travels in
	 * this answer, once, and is not kept here.
	 *
	 * A site that already holds a key may collect a fresh one once a day (it
	 * lost its setting, say), not on demand: each collection is a new key at
	 * what is left of the cap, and the old one is retired in two steps
	 * (switched off and settled now, its last spend charged and the key
	 * deleted on a later pass), so spend in flight is never lost with it
	 * (reviewer2 B2). The account is pending while it has no key, so a mint
	 * that fails leaves the site asking again rather than holding a dead key
	 * (B3).
	 */
	public static function enrolAi(int $user_id, int $key_id): array {
		$account = self::aiAccountForKey($user_id, $key_id);
		if ($account === null || in_array((string)$account->get('hai_state'), array(HostedAiAccount::STATE_REMOVED,
				HostedAiAccount::STATE_REMOVING, HostedAiAccount::STATE_FAILED, HostedAiAccount::STATE_DISABLED), true)) {
			return array('service' => self::SERVICE_AI, 'entitled' => false);
		}
		if (ProvisionHostedAi::node_of($account) !== null) {
			// A site with an agent is handed its key through it.
			return array('service' => self::SERVICE_AI, 'entitled' => true, 'delivered_by_agent' => true);
		}
		// A suspended bundle is not handed a working key (B16).
		if (ProvisionHostedAi::site_stopped($account)) {
			return array('service' => self::SERVICE_AI, 'entitled' => false);
		}
		$client = HostedAiCredit::client();
		if ($client === null) {
			throw new JoineryServicesException('AI credit is not configured on this plane yet.');
		}
		// Claimed under the row lock first, so two collections at once mint
		// one key, not two (B12).
		try {
			HostedAiCredit::claim_collection($account, self::AI_COLLECT_EVERY_SECONDS);
		} catch (HostedAiAccountException $e) {
			throw new JoineryServicesException($e->getMessage());
		}
		$old = trim((string)$account->get('hai_key_hash'));
		if ($old !== '') {
			$usage = $client->listUsage();
			HostedAiCredit::retire_key($account, $client, (int)($usage[$old]['usage'] ?? $account->get('hai_usage')));
		}
		$account->set('hai_state', HostedAiAccount::STATE_PENDING);
		$account->save();
		$named = ProvisionHostedAi::key_name($account);
		$cap = $account->wanted_cap();
		$minted = $client->createKey($named['name'], $cap, $named['tags']);
		$account->set('hai_key_hash', $minted['hash']);
		$account->set('hai_key_time', gmdate('Y-m-d H:i:s'));
		$account->set('hai_limit_set', $cap);
		$account->set('hai_state', HostedAiAccount::STATE_DONE);
		$account->set('hai_note', 'Key collected by the site on ' . gmdate('Y-m-d H:i') . ' UTC.');
		$account->save();
		return array('service' => self::SERVICE_AI, 'entitled' => true, 'api_key' => $minted['key']);
	}

	/**
	 * What a connected bundle site is told about its AI credit in its status
	 * answer: its banner row, and whether it has a key to collect.
	 */
	public static function aiStatus(int $user_id, int $key_id): ?array {
		$account = self::aiAccountForKey($user_id, $key_id);
		if ($account === null || (string)$account->get('hai_state') === HostedAiAccount::STATE_REMOVED) {
			return null;
		}
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/HostedTrialWatch.php'));
		$by_agent = ProvisionHostedAi::node_of($account) !== null;
		return array(
			'needs_key'  => !$by_agent && (string)$account->get('hai_state') === HostedAiAccount::STATE_PENDING
				&& trim((string)$account->get('hai_key_hash')) === '',
			'by_agent'   => $by_agent,
			'row'        => HostedTrialWatch::ai_allowance_of($account),
		);
	}

	// ── Status ────────────────────────────────────────────────────────────────

	/**
	 * Every service the site holds a row for, in the C2 shape. Refreshes the
	 * host label and, for mail not yet verified, asks the provider once.
	 * $said: what the call said of the site itself, kept on its backup storage
	 * row; what a site's release does not say is absent. 'backups' is its word
	 * on its own backups (BACKUP_WORDS), 'backup_frequency' and
	 * 'verify_every_days' its backup schedule (ServiceTenant::take_backup_schedule()).
	 */
	public static function status(int $user_id, int $key_id, string $host, ?Smtp2GoClient $client = null, array $said = array()): array {
		$host = self::cleanHost($host);
		$services = array();
		$rows = new MultiServiceTenant(array('api_key_id' => $key_id, 'deleted' => false),
			array('svt_service_tenant_id' => 'ASC'));
		$probe_client = null;
		$probe_resolved = false;
		foreach ($rows as $row) {
			if ((int)$row->get('svt_usr_user_id') !== $user_id) {
				continue;
			}
			if ($host !== '' && $host !== (string)$row->get('svt_host')) {
				$row->set('svt_host', $host);
				$row->save();
			}
			if ((string)$row->get('svt_service') === ServiceTenant::SERVICE_SHELF) {
				if ($row->take_backup_schedule($said)) {
					$row->save();
				}
				self::noteBackupWord($row, trim((string)($said['backups'] ?? '')));
			}
			if ((string)$row->get('svt_service') === ServiceTenant::SERVICE_MAIL
					&& (string)$row->get('svt_mail_state') === ServiceTenant::MAIL_DOMAIN_ADDED) {
				if (!$probe_resolved) {
					$probe_client = $client ?? Smtp2GoClient::fromSettings();
					$probe_resolved = true;
				}
				self::probeMailDomain($row, $probe_client);
			}
			$services[(string)$row->get('svt_service')] = self::statusOf($row);
		}
		$account = '';
		try {
			$user = new User($user_id, TRUE);
			$account = $user->key ? (string)$user->get('usr_email') : '';
		} catch (\Throwable $e) {
		}
		return array(
			'connected'  => true,
			'account'    => $account,
			'manage_url' => self::manageUrl(),
			'services'   => $services,
			'offer'      => self::offer(),
			'notice_days' => self::noticeDays(),
			'ai'         => self::aiStatus($user_id, $key_id),
		);
	}

	// ── A site's own backups, as it reports them ──────────────────────────────

	/** No proven recovery key on the site: nothing on it is backed up. */
	const BACKUPS_NO_KEY    = 'no_key';
	/** They run, and are kept somewhere other than here. */
	const BACKUPS_ELSEWHERE = 'elsewhere';
	/** They can run, and none is kept elsewhere. */
	const BACKUPS_READY     = 'ready';
	const BACKUP_WORDS = array(self::BACKUPS_NO_KEY, self::BACKUPS_ELSEWHERE, self::BACKUPS_READY);

	/** The svt_nudged entry holding the site's word, with the time it first said it. */
	const BACKUP_WORD_KEY = 'site:';

	/** Days a customer may pay for backup storage before having no backup here is a problem; longer on a weekly schedule. */
	const NO_BACKUP_DAYS = 3;

	/** Keep the site's word, and since when: written only when it changes. */
	public static function noteBackupWord(ServiceTenant $row, string $word, ?string $now = null): bool {
		if (!in_array($word, self::BACKUP_WORDS, true) || self::backupWord($row)['word'] === $word) {
			return false;
		}
		$notes = array_filter(ServicesNudge::notes($row), function ($key) {
			return strpos($key, self::BACKUP_WORD_KEY) !== 0;
		}, ARRAY_FILTER_USE_KEY);
		$notes[self::BACKUP_WORD_KEY . $word] = $now ?? gmdate('Y-m-d H:i:s');
		$row->set('svt_nudged', json_encode($notes));
		$row->save();
		return true;
	}

	/** The site's last word on its backups and when it first said it; both '' when it never did. */
	public static function backupWord(ServiceTenant $row): array {
		foreach (ServicesNudge::notes($row) as $key => $since) {
			if (strpos((string)$key, self::BACKUP_WORD_KEY) === 0) {
				return array('word' => substr($key, strlen(self::BACKUP_WORD_KEY)), 'since' => (string)$since);
			}
		}
		return array('word' => '', 'since' => '');
	}

	/**
	 * A customer connected by key who pays for backup storage and whose
	 * backups have never finished here, NO_BACKUP_DAYS after they could have:
	 * since the storage was switched on, or paid for when it never was, or the
	 * site got its recovery key. A site that backs up weekly has the days a
	 * weekly backup may take (BackupSafety::backup_gap_days()). Null for everybody else: one whose site has
	 * no key yet (the key reminder tells them, ServicesNudge) or keeps its
	 * backups elsewhere, and one given the service without a payment who has
	 * not switched it on.
	 *
	 * @return array{since:int, on:bool}|null since: when it was switched on, or
	 *         paid for; on: the site switched it on
	 */
	public static function paidWithoutBackup(ServiceTenant $row, int $now): ?array {
		if ((string)$row->get('svt_service') !== ServiceTenant::SERVICE_SHELF || $row->is_node_linked()
				|| !$row->entitled(gmdate('Y-m-d H:i:s', $now))) {
			return null;
		}
		$said = self::backupWord($row);
		if ($said['word'] === self::BACKUPS_NO_KEY || $said['word'] === self::BACKUPS_ELSEWHERE) {
			return null;
		}
		$on = (string)$row->get('svt_state') === ServiceTenant::STATE_ACTIVE;
		$start = '';
		if ($on) {
			$space = StorageSpace::active_for(StorageSpace::OWNER_TENANT, (int)$row->key);
			$start = $space !== null ? trim((string)$space->get('sps_opened_time')) : '';
		} elseif ((string)$row->get('svt_state') === ServiceTenant::STATE_UNPAID && class_exists('JoineryServicesFulfillment')) {
			$line = JoineryServicesFulfillment::line_of($row);
			$start = $line !== null ? trim((string)(new Order((int)$line->get('odi_ord_order_id'), TRUE))->get('ord_timestamp')) : '';
		}
		if ($start === '') {
			return null;
		}
		$since = (int)strtotime($start . ' UTC');
		$could = $said['since'] !== '' ? max($since, (int)strtotime($said['since'] . ' UTC')) : $since;
		if ($now - $could < max(self::NO_BACKUP_DAYS, BackupSafety::backup_gap_days($row->backup_frequency())) * 86400) {
			return null;
		}
		$finished = new MultiShelfRun(array('tenant_id' => (int)$row->key, 'state' => ShelfRun::STATE_FINISHED, 'deleted' => false));
		return $finished->count_all() > 0 ? null : array('since' => $since, 'on' => $on);
	}

	/** One row's C2 fields. */
	public static function statusOf(ServiceTenant $row): array {
		$service = (string)$row->get('svt_service');
		$allowance = (int)$row->get('svt_allowance') ?: self::allowance($service);
		$figure = self::currentFigure($row);
		$percent = $allowance > 0 ? (int)round(100 * $figure / $allowance) : 0;
		$out = array(
			'service'      => $service,
			'state'        => (string)$row->get('svt_state'),
			'paid_until'   => (string)$row->get('svt_paid_until') ?: null,
			'entitled'     => $row->entitled(),
			'figure'       => $figure,
			'allowance'    => $allowance,
			'unit'         => $service === ServiceTenant::SERVICE_MAIL ? 'sends' : 'bytes',
			'label'        => $service === ServiceTenant::SERVICE_MAIL ? 'Email sent this month' : 'Backups stored',
			'used_label'   => self::formatFigure($service, $figure),
			'allowance_label' => self::formatFigure($service, $allowance),
			'percent'      => $percent,
			'notice'       => (string)$row->get('svt_notice') !== '' ? (string)$row->get('svt_notice')
				: ((string)$row->get('svt_state') === ServiceTenant::STATE_UNPAID && !$row->entitled() ? self::unpaidNotice() : ''),
			// The date advances on its own (a subscription that has not been
			// cancelled): no reminder about it is owed.
			'renews'       => class_exists('JoineryServicesFulfillment') && JoineryServicesFulfillment::row_renews($row),
			'action_label' => self::actionLabel($service),
			'action_url'   => self::referralUrl($service),
			'manage_url'   => self::manageUrl(),
			'grace_ends'   => ServiceTenantLadder::graceEnds($row, 'svt_lapse_time', self::graceDays()),
			'prune_after'  => (string)$row->get('svt_prune_after_time') ?: null,
		);
		if ($service === ServiceTenant::SERVICE_MAIL) {
			$out['domain'] = (string)$row->get('svt_provider_domain');
			$out['domain_state'] = (string)$row->get('svt_mail_state');
			$out['records'] = $row->mailRecords();
		} else {
			$out['slug'] = (string)$row->get('svt_slug');
			$out['retention_days'] = ServiceTenant::RETENTION_DAYS;
		}
		return $out;
	}

	/**
	 * The figure as of now. A mail figure is a month-to-date count, so one
	 * measured in an earlier month reads as 0 until this month's first event.
	 */
	public static function currentFigure(ServiceTenant $row): int {
		if ((string)$row->get('svt_service') === ServiceTenant::SERVICE_SHELF && $row->is_node_linked()) {
			$node = $row->linked_node();
			return $node !== null ? NodeBackupShelf::bytes($node) : (int)$row->get('svt_figure');
		}
		if ((string)$row->get('svt_service') === ServiceTenant::SERVICE_MAIL) {
			$measured = trim((string)$row->get('svt_figure_time'));
			if ($measured === '' || substr($measured, 0, 7) !== gmdate('Y-m')) {
				return 0;
			}
		}
		return (int)$row->get('svt_figure');
	}

	public static function formatFigure(string $service, int $value): string {
		if ($service === ServiceTenant::SERVICE_MAIL) {
			return number_format($value);
		}
		// The same shape the hosted banner uses, so the two never disagree.
		$gb = $value / 1073741824;
		if ($gb < 0.1) {
			return round($gb * 1024) . ' MB';
		}
		return round($gb, 1) . ' GB';
	}

	/**
	 * The webhook's nudge: one delivered event for the SMTP username (or the
	 * subaccount) a tenant holds. Returns true when a tenant took it. The
	 * reconcile overwrites the figure with the provider's own count each pass,
	 * so this only moves the banner between reads.
	 */
	public static function countWebhookSend(string $username, string $subaccount): bool {
		$row = null;
		if ($username !== '') {
			$rows = new MultiServiceTenant(array('provider_user_id' => $username, 'service' => ServiceTenant::SERVICE_MAIL,
				'deleted' => false), array('svt_service_tenant_id' => 'DESC'), 1);
			foreach ($rows as $r) { $row = $r; }
		}
		if ($row === null && $subaccount !== '') {
			$rows = new MultiServiceTenant(array('provider_subaccount_id' => $subaccount, 'service' => ServiceTenant::SERVICE_MAIL,
				'deleted' => false), array('svt_service_tenant_id' => 'DESC'), 1);
			foreach ($rows as $r) { $row = $r; }
		}
		if ($row === null) {
			return false;
		}
		$row->set('svt_figure', self::currentFigure($row) + 1);
		$row->set('svt_figure_time', gmdate('Y-m-d H:i:s'));
		$row->save();
		return true;
	}

	// ── Release, grant, and the ladder's two acts ─────────────────────────────

	/**
	 * The customer's exit: stop the service now, start the retention clock.
	 * The answer names the subscription that goes on paying ('paying'), which
	 * the site cannot cancel itself.
	 */
	public static function release(int $user_id, int $key_id, string $service, ?Smtp2GoClient $client = null): array {
		$row = ServiceTenant::forKey($key_id, $service);
		if ($row === null || (int)$row->get('svt_usr_user_id') !== $user_id) {
			throw new JoineryServicesException('This site holds no ' . $service . ' service to release.');
		}
		if ((string)$row->get('svt_state') !== ServiceTenant::STATE_RELEASED) {
			self::stop($row, ServiceTenant::STATE_RELEASED, $client);
		}
		return self::statusOf($row) + array('released' => true, 'paying' => self::stillPaying($row));
	}

	/**
	 * The subscription that pays for this row's site and renews on its own,
	 * or null: where its owner cancels it, and which of the site's services
	 * are still on and end with it.
	 *
	 * @return array{cancel_url:string, still_on:string[]}|null
	 */
	public static function stillPaying(ServiceTenant $row): ?array {
		if (!class_exists('JoineryServicesFulfillment') || JoineryServicesFulfillment::renewing_line($row) === null) {
			return null;
		}
		$on = array();
		foreach ($row->siteRows() as $sibling) {
			if ((string)$sibling->get('svt_state') === ServiceTenant::STATE_ACTIVE) {
				$on[(string)$sibling->get('svt_service')] = true;
			}
		}
		return array('cancel_url' => (string)PluginHelper::url('store', 'account', 'subscriptions', array(), true) ?: self::manageUrl(),
			'still_on' => array_keys($on));
	}

	/** Release from the operator's side (the admin page, the Disconnect path). */
	public static function releaseRow(ServiceTenant $row, ?Smtp2GoClient $client = null): void {
		if ((string)$row->get('svt_state') !== ServiceTenant::STATE_RELEASED) {
			self::stop($row, ServiceTenant::STATE_RELEASED, $client);
		}
	}

	/**
	 * The ladder's suspend act, once the row is saved suspended: the provider
	 * side stops, and the retention clock starts.
	 */
	public static function suspend(ServiceTenant $row, ?Smtp2GoClient $client = null, ?string $now = null): void {
		self::stop($row, ServiceTenant::STATE_SUSPENDED, $client, $now);
	}

	private static function stop(ServiceTenant $row, string $state, ?Smtp2GoClient $client, ?string $now = null): void {
		$now = $now ?? gmdate('Y-m-d H:i:s');
		$service = (string)$row->get('svt_service');
		if ($service === ServiceTenant::SERVICE_MAIL) {
			$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
			if ($subaccount !== '') {
				$client = $client ?? Smtp2GoClient::fromSettings();
				if ($client === null) {
					throw new JoineryServicesException('Outbound mail cannot be stopped: no mail provider is configured on this plane.');
				}
				if ($state === ServiceTenant::STATE_RELEASED) {
					self::releaseMailIdentity($row, $client);
				}
				$client->closeSubaccount($subaccount);
			}
		} elseif ($row->is_node_linked()) {
			// No broker serves this row: the node's own fleet backups are the
			// service, so stopping it is switching them off.
			$node = $row->linked_node();
			if ($node !== null) {
				NodeBackupShelf::suspend($node);
			}
		} elseif ($state === ServiceTenant::STATE_RELEASED) {
			// The customer left: its space takes nothing new and keeps its
			// copies, readable, until the prune-after day.
			StorageSpace::drain_owner(StorageSpace::OWNER_TENANT, (int)$row->key);
		}
		$row->set('svt_state', $state);
		$row->set('svt_revoked_time', $now);
		$row->set('svt_prune_after_time', $service === ServiceTenant::SERVICE_SHELF
			? LibraryFunctions::time_shift($now, ServiceTenant::RETENTION_DAYS . ' days', 'Y-m-d H:i:s') : null);
		$row->set('svt_notice', $state === ServiceTenant::STATE_RELEASED
			? self::releasedNotice($service)
			: self::suspendedNotice($service));
		$row->save();
	}

	/**
	 * A release takes the sender domain and the SMTP user out of the
	 * subaccount, so a closed subaccount names nothing that still works and
	 * nothing is left at the provider once the account is gone. A suspension
	 * keeps both: it comes back as it was. Each removal that lands clears its
	 * column; one that fails keeps the name, and the reconcile tries again
	 * (ServiceTenantWatch). One the provider no longer has counts as removed.
	 *
	 * @return bool true when the row names neither any more
	 */
	public static function releaseMailIdentity(ServiceTenant $row, Smtp2GoClient $client): bool {
		$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
		$cleared = true;
		foreach (array('svt_provider_user_id' => 'removeSmtpUser', 'svt_provider_domain' => 'removeDomain') as $column => $method) {
			$name = trim((string)$row->get($column));
			if ($name === '') {
				continue;
			}
			try {
				$client->$method($subaccount, $name);
			} catch (\Throwable $e) {
				if (!preg_match('/not found|does not exist|doesn\'?t exist|no such|unknown (domain|user)/i', $e->getMessage())) {
					error_log('JoineryServices: release could not remove ' . $name . ' (' . $column . '): ' . $e->getMessage());
					$cleared = false;
					continue;
				}
			}
			$row->set($column, null);
			// svt_mail_records stays: the release answer lists those records
			// as the ones the site can take out of its DNS.
			if ($column === 'svt_provider_domain') {
				$row->set('svt_mail_state', null);
			}
		}
		$row->save();
		return $cleared;
	}

	/**
	 * The reconcile's retry of releaseMailIdentity() on a released row: the
	 * subaccount is closed by then, and a provider may refuse changes to a
	 * closed one, so it is reopened for the removals and closed again whatever
	 * they did.
	 */
	public static function finishMailRelease(ServiceTenant $row, Smtp2GoClient $client): bool {
		$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
		if ($subaccount === '') {
			return self::releaseMailIdentity($row, $client);
		}
		$client->reopenSubaccount($subaccount);
		try {
			return self::releaseMailIdentity($row, $client);
		} finally {
			$client->closeSubaccount($subaccount);
		}
	}

	/**
	 * The ladder's reactivate act, and the enrol path's from a stopped rung:
	 * back in place, the clocks cleared.
	 */
	public static function reactivate(ServiceTenant $row, ?Smtp2GoClient $client = null): void {
		if ((string)$row->get('svt_service') === ServiceTenant::SERVICE_MAIL) {
			$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
			if ($subaccount !== '') {
				$client = $client ?? Smtp2GoClient::fromSettings();
				if ($client === null) {
					throw new JoineryServicesException('Outbound mail cannot be restarted: no mail provider is configured on this plane.');
				}
				$client->reopenSubaccount($subaccount);
			}
		} elseif ($row->is_node_linked()) {
			$node = $row->linked_node();
			if ($node !== null) {
				NodeBackupShelf::reactivate($node);
			}
		} else {
			// Back in place: a space again where new backups go (its old one,
			// when that is still where they go).
			try {
				StorageSpace::open_default(StorageSpace::OWNER_TENANT, (int)$row->key);
			} catch (StorageSpaceException $e) {
				error_log('JoineryServices: no backup storage space for ' . $row->get('svt_slug') . ': ' . $e->getMessage());
			}
		}
		$row->set('svt_state', ServiceTenant::STATE_ACTIVE);
		$row->set('svt_lapse_time', null);
		$row->set('svt_revoked_time', null);
		$row->set('svt_prune_after_time', null);
		// The copies pruned then are gone; what is stored from now on is not.
		$row->set('svt_pruned_time', null);
		$row->set('svt_notice', null);
		$row->save();
	}

	/**
	 * Write the paid-through date. In this phase an operator's act; a payment
	 * writes the same column later. A stopped row with a date ahead comes
	 * back in place now, not on the next reconcile; an unpaid row waits for
	 * the site's next enrol, which is what mints.
	 */
	public static function grant(ServiceTenant $row, ?string $paid_until, ?Smtp2GoClient $client = null): void {
		$until = null;
		if ($paid_until !== null && trim($paid_until) !== '') {
			// A bare date means the whole of that day.
			$stamp = strtotime(trim($paid_until) . (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($paid_until)) ? ' 23:59:59' : '') . ' UTC');
			if ($stamp === false) {
				throw new JoineryServicesException('That is not a date.');
			}
			$until = gmdate('Y-m-d H:i:s', $stamp);
		}
		$row->set('svt_paid_until', $until);
		$row->set('svt_allowance', self::allowance((string)$row->get('svt_service')));
		$row->save();
		$state = (string)$row->get('svt_state');
		// Released mail comes back through the site's next enrol, which adds the
		// sender domain and mints the user, rather than as an open subaccount
		// missing one or both (a release whose removals only partly landed is
		// finished by the reconcile meanwhile).
		$released_mail = $state === ServiceTenant::STATE_RELEASED
			&& (string)$row->get('svt_service') === ServiceTenant::SERVICE_MAIL;
		if ($row->entitled() && !$released_mail
				&& ($state === ServiceTenant::STATE_SUSPENDED || $state === ServiceTenant::STATE_RELEASED)) {
			self::reactivate($row, $client);
		}
	}

	public static function suspendedNotice(string $service): string {
		if ($service === ServiceTenant::SERVICE_MAIL) {
			return 'Outbound mail through getjoinery has stopped: the paid-through date has passed. '
				. 'Renew to send again, or move to your own email account.';
		}
		return 'Offsite backups to the getjoinery backup storage have stopped: the paid-through date has passed. '
			. 'Your local backups continue. Backup storage is kept ' . ServiceTenant::RETENTION_DAYS
			. ' days from today; renew before then and it carries on in place.';
	}

	public static function releasedNotice(string $service): string {
		if ($service === ServiceTenant::SERVICE_MAIL) {
			return 'Outbound mail through getjoinery is closed. The two CNAME records it published for your domain (s…._domainkey and em…) can be removed.';
		}
		return 'The getjoinery backup storage is no longer used. Its copies are kept ' . ServiceTenant::RETENTION_DAYS
			. ' days from today and then pruned.';
	}

	/**
	 * What a test's things at the provider are named with, so nothing minted
	 * for a rehearsal reads as real: a subaccount cannot be deleted there, and
	 * the name is how a leftover is told from a customer's. A test is a row
	 * paid for with a test-mode payment, or any row while the plane mints its
	 * SMTP users in the sandbox.
	 */
	public static function externalNamePrefix(ServiceTenant $row): string {
		return (Smtp2GoLeg::sandboxUsers() || self::testPurchase($row)) ? CustomerCloudProvision::TEST_NAME_PREFIX : '';
	}

	/** Was the order that pays for this row a test-mode payment? A row with no order is not. */
	public static function testPurchase(ServiceTenant $row): bool {
		return CustomerCloudProvision::order_item_is_test(
			CustomerCloudProvision::order_item((int)$row->get('svt_odi_order_item_id')), 'service tenant #' . (int)$row->key);
	}
}
