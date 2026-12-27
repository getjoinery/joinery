<?php
/**
 * ServicesConnect — binding a self-hosted site to a getjoinery account
 * (specs/services_phase2_platform.md §4, E6, D2).
 *
 * Nobody types a key. The site sends its owner's browser to the authorise
 * page here carrying its hostname, its return address and a single-use
 * state; the owner signs in (or up) and approves *link this site*; a
 * one-time code goes back in the redirect (issueCode()), and the site trades
 * it here, server to server, for an API key minted against the account
 * (redeemCode()). A page address is logged, so the key stays out of it; the
 * code is good once, for the site it was issued to, with the proof only the
 * session that pressed Connect holds. From then on the key IS the site: every
 * service row the site holds is keyed by it.
 *
 * One active key per site per account. A re-connect (the same host under the
 * same account) mints a new key, moves the site's rows to it and deactivates
 * the earlier one — a lost or rotated key is replaced this way, and two live
 * keys for one host under one account never coexist. The rows are created
 * at `unpaid` on connect: that is the site's first contact, and it is what
 * lets the account holder see the site on their Connected sites page and the
 * operator grant it a date before the site has enrolled anything.
 *
 * Disconnect is the account holder's cut-off. The subscription that pays for
 * the site's services is cancelled to the end of its paid period first
 * (SiteRemoval::cancel_bundle): a cancel the payment provider refuses stops
 * nothing, so nobody goes on paying for services that were taken away. Then the
 * key is deactivated, and any code not yet traded for one is ended. From that
 * moment the site can do nothing, and every service it holds is released
 * through the same path the reconcile uses. A provider refusal on one release is surfaced after the others have
 * run; it never leaves the key live. A site someone was tricked into approving keeps
 * a key only until its owner finds this page.
 *
 * @version 1.6 - the redirect carries a one-time code; the site collects its key with it (issueCode, redeemCode)
 * @version 1.5 - a site's key reaches the actions a site calls and nothing else (KEY_ACTIONS)
 * @version 1.4 - disconnect cancels the subscription that pays for the site's services, first: it went on charging
 * @version 1.3 - sitesFor names each site's row_id, the row a purchase for the site names
 * @version 1.2 - a node-linked row (a site moved off Managed) is not a connection: sitesFor marks it, disconnect leaves it
 * @version 1.1 - disconnect cuts the key before it releases the services
 */
class ServicesConnectException extends Exception {}

class ServicesConnect {

	/** apk_name is varchar(32): the key cannot be named for the host. */
	const KEY_NAME = 'Joinery services';

	/** Read + write, no delete: the seeding's own permission. */
	const KEY_PERMISSION = 3;

	/**
	 * The key's scope: every action a site calls with it (ServicesClient, and
	 * SupportChatClient for the Help desk). An action added for sites goes in
	 * here, with a migration that widens the keys already made.
	 */
	const KEY_ACTIONS = array(
		'server_manager/services_enroll', 'server_manager/services_release', 'server_manager/services_status',
		'server_manager/shelf_begin_run', 'server_manager/shelf_finish_run', 'server_manager/shelf_list',
		'server_manager/shelf_sign', 'server_manager/shelf_status', 'server_manager/shelf_verified_run',
		'support_desk/desk_ask', 'support_desk/desk_cancel', 'support_desk/desk_close', 'support_desk/desk_escalate',
		'support_desk/desk_feedback', 'support_desk/desk_poll', 'support_desk/desk_threads',
	);

	/**
	 * The one-time code an approval sends back in the address. Activation keeps
	 * it as every mailed code: a digest, for a while, good once, ended by a new
	 * password. The digest is of the code with the site and the proof's hash
	 * ($challenge), so the code alone opens nothing.
	 */
	public static function issueCode(int $user_id, string $host, string $challenge): string {
		$code = bin2hex(random_bytes(32));
		Activation::putCode($user_id, Activation::stored(self::bound($code, $challenge, $host)),
			OAuth2State::LIFETIME_SECONDS . ' seconds', Activation::SITE_CONNECT);
		return $code;
	}

	/**
	 * The site's half: the code, the proof and its own host, for its key.
	 * Nobody is signed in; the code says whose approval it was, and the account
	 * is read as it stands now.
	 *
	 * @return array{public_key:string, secret_key:string, key_id:int}
	 */
	public static function redeemCode(string $code, string $proof, string $host): array {
		$bound = self::bound($code, hash('sha256', $proof), JoineryServices::cleanHost($host));
		$user_id = (int)Activation::getIdFromTempCode($bound, Activation::SITE_CONNECT);
		$user = $user_id > 0 ? new User($user_id, TRUE) : null;
		if ($user === null || !$user->key || $user->get('usr_delete_time') || !$user->actions_allowed()
				|| !Activation::deleteTempCode($bound)) {
			throw new ServicesConnectException('That connection code has expired or was already used. Press Connect again.');
		}
		return SystemBase::rule_checked_write(function () use ($user_id, $host) { return self::mintKey($user_id, $host); });
	}

	private static function bound(string $code, string $challenge, string $host): string {
		return $code . '.' . $challenge . '.' . $host;
	}

	/**
	 * Mint the site's key against the account, retiring the earlier one for
	 * the same host. Returns the public key and the secret plaintext — the one
	 * time the secret exists outside the site.
	 *
	 * @return array{public_key:string, secret_key:string, key_id:int}
	 */
	public static function mintKey(int $user_id, string $host): array {
		$host = JoineryServices::cleanHost($host);
		if ($host === '') {
			throw new ServicesConnectException('That is not a site hostname.');
		}
		if ($user_id <= 0) {
			throw new ServicesConnectException('A key belongs to an account.');
		}

		$public_key = 'public_' . LibraryFunctions::random_string(16);
		$secret_plaintext = 'secret_' . LibraryFunctions::random_string(16);

		$key = new ApiKey(NULL);
		$key->set('apk_usr_user_id', $user_id);
		$key->set('apk_name', self::KEY_NAME);
		$key->set('apk_public_key', $public_key);
		$key->set('apk_secret_key', ApiKey::GenerateKey($secret_plaintext));
		$key->set('apk_type', ApiKey::TYPE_MACHINE);
		$key->set('apk_permission', self::KEY_PERMISSION);
		$key->set('apk_scope', implode(',', self::KEY_ACTIONS));
		$key->set('apk_is_active', TRUE);
		$key->save();
		$key_id = (int)$key->key;

		// The site's rows move to the new key; the keys they held go inactive.
		$retired = array();
		$have = array();
		foreach (ServiceTenant::forHost($user_id, $host) as $row) {
			$old = (int)$row->get('svt_apk_api_key_id');
			if ($old > 0 && $old !== $key_id && !isset($retired[$old])) {
				self::deactivateKey($old, $user_id);
				$retired[$old] = true;
			}
			$row->set('svt_apk_api_key_id', $key_id);
			$row->save();
			$have[(string)$row->get('svt_service')] = true;
		}
		// First contact: one row per service, unpaid, so the site is on the
		// account's page and the operator's list from now.
		foreach (ServiceTenant::SERVICES as $service) {
			if (!isset($have[$service])) {
				JoineryServices::tenant($user_id, $key_id, $service, $host);
			}
		}

		return array('public_key' => $public_key, 'secret_key' => $secret_plaintext, 'key_id' => $key_id);
	}

	/**
	 * Cut a site off: cancel the subscription paying for its services, then
	 * deactivate its key, then release every service it holds. A cancel that is
	 * refused throws with nothing stopped. Every row is tried; the first
	 * provider refusal is thrown once the rest have run, with the key already
	 * off.
	 *
	 * @param ?callable $cancel cancels an OrderItem's subscription at its provider, for tests
	 * @return array{released: int, bundle_words: string} what was released, and what happens to the subscription
	 */
	public static function disconnect(int $user_id, string $host, ?Smtp2GoClient $client = null, ?callable $cancel = null): array {
		$host = JoineryServices::cleanHost($host);
		if (!ServiceTenant::forHost($user_id, $host)) {
			throw new ServicesConnectException('No site by that name is connected to this account.');
		}
		$rows = self::connectedRows($user_id, $host);
		if (!$rows) {
			throw new ServicesConnectException('That site moved from Managed hosting and is not a connection to disconnect.');
		}
		$bundle_words = self::bundleWords($user_id, $host);
		foreach (self::payingLines($rows) as $line_id => $row_ids) {
			try {
				SiteRemoval::cancel_bundle($line_id, $row_ids, $cancel);
			} catch (\Throwable $e) {
				throw new ServicesConnectException('Its subscription could not be cancelled, so nothing was stopped and the site is still connected. '
					. $e->getMessage());
			}
		}
		$keys = array();
		foreach ($rows as $row) {
			$key_id = (int)$row->get('svt_apk_api_key_id');
			if ($key_id > 0) {
				$keys[$key_id] = true;
			}
		}
		foreach (array_keys($keys) as $key_id) {
			self::deactivateKey($key_id, $user_id);
		}
		// A code still waiting would connect the site again.
		Activation::deleteUserCodes($user_id, Activation::SITE_CONNECT);
		$failed = null;
		foreach ($rows as $row) {
			try {
				JoineryServices::releaseRow($row, $client);
			} catch (\Throwable $e) {
				$failed = $failed ?? $e;
			}
		}
		if ($failed !== null) {
			throw $failed;
		}
		return array('released' => count($rows), 'bundle_words' => $bundle_words);
	}

	/**
	 * What a Disconnect does to the subscription paying for this site's
	 * services, as a sentence; '' when none is running.
	 */
	public static function bundleWords(int $user_id, string $host): string {
		$words = array();
		foreach (self::payingLines(self::connectedRows($user_id, $host)) as $line_id => $row_ids) {
			$words[] = SiteRemoval::bundle_words($line_id, $row_ids);
		}
		return implode(' ', array_unique(array_filter($words)));
	}

	/**
	 * The site's rows a Disconnect releases. A site moved off Managed holds
	 * node-linked rows with no key. They are not a connection, and one
	 * Disconnect would close its mail: the customer leaves our mail through
	 * their own wizard, then the operator releases the row.
	 *
	 * @return ServiceTenant[]
	 */
	private static function connectedRows(int $user_id, string $host): array {
		return array_values(array_filter(ServiceTenant::forHost($user_id, $host),
			function ($row) { return !$row->is_node_linked(); }));
	}

	/** The order lines that pay for these rows: line id => the ids of the rows it pays for here. */
	private static function payingLines(array $rows): array {
		$lines = array();
		foreach ($rows as $row) {
			$line_id = (int)$row->get('svt_odi_order_item_id');
			if ($line_id > 0) {
				$lines[$line_id][] = (int)$row->key;
			}
		}
		return $lines;
	}

	/**
	 * The account's connected sites: host => {host, connected_time, key_id,
	 * active (the key still works), services: service => C2 status}.
	 */
	public static function sitesFor(int $user_id): array {
		$sites = array();
		$rows = new MultiServiceTenant(array('user_id' => $user_id, 'deleted' => false),
			array('svt_host' => 'ASC', 'svt_service_tenant_id' => 'ASC'));
		foreach ($rows as $row) {
			$host = (string)$row->get('svt_host');
			$key_id = (int)$row->get('svt_apk_api_key_id');
			if (!isset($sites[$host])) {
				$active = false;
				$connected = (string)$row->get('svt_create_time');
				if ($key_id > 0) {
					try {
						$key = new ApiKey($key_id, TRUE);
						if ($key->key) {
							$active = (bool)$key->get('apk_is_active') && !$key->get('apk_delete_time');
							$connected = (string)$key->get('apk_create_time') ?: $connected;
						}
					} catch (\Throwable $e) {
						// a key row that is gone: the site is simply not active
					}
				}
				$sites[$host] = array(
					'host'           => $host,
					// The row a purchase for this site names (JoineryServiceRequirement).
					'row_id'         => (int)$row->key,
					'key_id'         => $key_id,
					'node_linked'    => $row->is_node_linked(),
					'active'         => $active,
					'connected_time' => $connected,
					'services'       => array(),
				);
			}
			$sites[$host]['services'][(string)$row->get('svt_service')] = JoineryServices::statusOf($row);
		}
		return array_values($sites);
	}

	/** A return address the plane will send a key to: same host as the site, over https. */
	public static function cleanReturn(string $return, string $host): string {
		$return = trim($return);
		$parsed = parse_url($return);
		if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host']) || !empty($parsed['fragment'])) {
			return '';
		}
		$scheme = strtolower((string)$parsed['scheme']);
		if ($scheme !== 'https' && !($scheme === 'http' && self::localHost((string)$parsed['host']))) {
			return '';
		}
		if (strtolower((string)$parsed['host']) !== $host) {
			return '';
		}
		if (!empty($parsed['user']) || !empty($parsed['pass'])) {
			return '';
		}
		return $return;
	}

	/** A hostname only a developer's own box answers on. */
	private static function localHost(string $host): bool {
		$host = strtolower($host);
		return $host === 'localhost' || substr($host, -6) === '.local' || substr($host, -5) === '.test'
			|| preg_match('/^(127\.|10\.|192\.168\.)/', $host) === 1;
	}

	/** The site's return address with the answer on it. */
	public static function returnUrl(string $return, array $answer): string {
		return $return . (strpos($return, '?') === false ? '?' : '&') . http_build_query($answer);
	}

	private static function deactivateKey(int $key_id, int $user_id): void {
		try {
			$key = new ApiKey($key_id, TRUE);
		} catch (\Throwable $e) {
			return;
		}
		if (!$key->key || (int)$key->get('apk_usr_user_id') !== $user_id) {
			return;
		}
		if ((bool)$key->get('apk_is_active')) {
			$key->set('apk_is_active', FALSE);
			$key->save();
		}
	}
}
