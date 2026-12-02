<?php
/**
 * HeldCloudAccounts — every cloud account this management node can act on,
 * ours and customers', and which one a server is in (the cloud_accounts_list
 * spec).
 *
 * Two tables hold them: our accounts (OperatorCloudAccount, added on the
 * Hosting tab of Provisioning Setup) and customers' connected accounts
 * (CustomerCloudAccount, connected from a customer's own profile). Everything
 * that lists every account — the account choice on the forms that create a
 * server, the daily transfer watch, adopting a server — reads both through
 * here, and knows an account by one key: 'oca:<id>' for ours, 'cca:<id>' for
 * a customer's.
 *
 * A server in one of our accounts names its account on its provision record
 * (cvp_oca_operator_cloud_account_id), and everything done to it later uses
 * that account's credential: provision_token(). A server whose account is no
 * longer held (removed, or a sign-in that expired) gets the reason instead.
 *
 * @version 1.3 - host_server_record(): the live record of a host's server, for what is asked of the machine itself;
 *               a host's name is resolved once a request
 * @version 1.2 - node_account() of a host's own node reads the record of the server made for a site on it
 *               (host_server_provision_id()), so removing that host asks its provider
 * @version 1.1 - each account's driver is its provider's (ComputeDriverRegistry); a server's credential names its
 *               provider; the watch reads every account whose driver lists machines, of any provider
 *               (specs/site_copy_anything_to_anything.md D2)
 * @version 1.0
 */

class HeldCloudAccounts {

	// ── The choice on a form ─────────────────────────────────────────────────

	/**
	 * The accounts a new server can be created on: ours that are usable, the
	 * default first, then customers' connected accounts still usable. An entry
	 * that cannot be used comes back as a sentence saying why and who fixes it.
	 *
	 * @return array{options: array<string,string>, default: string, unusable: string[]}
	 */
	public static function targets(): array {
		$options = array();
		$unusable = array();
		$default = '';
		foreach (OperatorCloudAccount::held() as $oca) {
			$why = $oca->unusable_reason();
			if ($why !== '') {
				$unusable[] = $why;
				continue;
			}
			if ($oca->granted_scopes() !== null && !$oca->can_create()) {
				$unusable[] = $oca->label() . ': its credential cannot create servers (it lacks '
					. OperatorCloudAccount::CREATE_SCOPE . '). Replace it on the Hosting tab of Provisioning Setup.';
				continue;
			}
			$label = $oca->label() . ($oca->is_default() ? ' (ours, default)' : ' (ours)')
				. ((string)$oca->get('oca_method') === OperatorCloudAccount::METHOD_CONNECT
					? ', signed in until ' . $oca->get_local('oca_token_expires', 'g:i a') : '');
			$options[$oca->choice_key()] = $label;
			if ($oca->is_default()) {
				$default = $oca->choice_key();
			}
		}
		foreach (new MultiCustomerCloudAccount(array('status' => 'active', 'deleted' => false)) as $ca) {
			$ca_user = new User($ca->get('cca_usr_user_id'), TRUE);
			$who = $ca_user->key ? trim($ca_user->get('usr_first_name') . ' ' . $ca_user->get('usr_last_name'))
				: ('user #' . $ca->get('cca_usr_user_id'));
			$provider = ComputeDriverRegistry::label((string)$ca->get('cca_provider'));
			$name = trim((string)$ca->get('cca_account_name'));
			if (CustomerCloudAccount::grant_expired($ca)) {
				$unusable[] = $provider . ' account connected by ' . $who . ' on ' . $ca->get_local('cca_create_time', 'M j, Y')
					. ': its permission expired. ' . $who . ' re-connects it from their profile.';
				continue;
			}
			$options['cca:' . (int)$ca->key] = $provider . ' — ' . ($name !== '' ? $name : 'account name not read')
				. ', connected by ' . $who . ' (the customer\'s)';
		}
		return array('options' => $options, 'default' => $default, 'unusable' => $unusable);
	}

	/**
	 * What a chosen account key means for a new provision:
	 *   hosting_mode  'operator' (one of ours) or 'customer'
	 *   oca           the OperatorCloudAccount, or null
	 *   cca           the CustomerCloudAccount, or null
	 *   provider      the provider key
	 *   token         the credential to act with now
	 *   owner_id      the user a customer's account belongs to (0 for ours)
	 *
	 * @throws DisplayableUserException saying what to do, when the key names nothing usable
	 */
	public static function resolve(string $key): array {
		if (preg_match('/^oca:(\d+)$/', $key, $m)) {
			$oca = new OperatorCloudAccount((int)$m[1], TRUE);
			$why = $oca->unusable_reason();
			if ($why !== '') {
				throw new DisplayableUserException($why);
			}
			return array('hosting_mode' => 'operator', 'oca' => $oca, 'cca' => null,
				'provider' => (string)$oca->get('oca_provider'), 'token' => $oca->token(), 'owner_id' => 0);
		}
		if (preg_match('/^cca:(\d+)$/', $key, $m)) {
			$cca = new CustomerCloudAccount((int)$m[1], TRUE);
			if (!$cca->key || $cca->get('cca_status') !== 'active' || $cca->get('cca_delete_time')) {
				throw new DisplayableUserException('Choose an active connected cloud account.');
			}
			if (CustomerCloudAccount::grant_expired($cca)) {
				// A Linode grant lasts two hours and cannot be refreshed.
				throw new DisplayableUserException('That account\'s cloud grant has expired. Its owner re-connects it at '
					. '/profile/server_manager/connect_cloud, then return here.');
			}
			$token = $cca->getToken();
			return array('hosting_mode' => 'customer', 'oca' => null, 'cca' => $cca,
				'provider' => (string)$cca->get('cca_provider'), 'token' => $token ? $token->getAccessToken() : '',
				'owner_id' => (int)$cca->get('cca_usr_user_id'));
		}
		throw new DisplayableUserException('Choose a cloud account.');
	}

	/** Plain words for an account key. */
	public static function name(string $key): string {
		if (preg_match('/^oca:(\d+)$/', $key, $m)) {
			$oca = new OperatorCloudAccount((int)$m[1], TRUE);
			return $oca->key ? $oca->label() : 'our account #' . $m[1];
		}
		if (preg_match('/^cca:(\d+)$/', $key, $m)) {
			$cca = new CustomerCloudAccount((int)$m[1], TRUE);
			$name = $cca->key ? trim((string)$cca->get('cca_account_name')) : '';
			return 'connected account #' . $m[1] . ($name !== '' ? ' (' . $name . ')' : '');
		}
		return $key;
	}

	// ── Every account, for a watch ───────────────────────────────────────────

	/**
	 * The accounts this node can read now: [key => driver], and the sentences
	 * for those it could not use. A customer's grant that has expired is
	 * skipped silently: their profile already asks them to reconnect. One of
	 * ours that cannot be used is a problem, said, since nobody else will.
	 */
	public static function drivers(): array {
		$accounts = array();
		$problems = array();
		foreach (OperatorCloudAccount::held() as $oca) {
			if (!ComputeDriverRegistry::supports($oca->provider(), 'CloudMachineTransfer')) {
				continue;
			}
			// An expired sign-in did its one job; it is not a fault to report daily.
			if ($oca->expired()) {
				continue;
			}
			$why = $oca->unusable_reason();
			if ($why !== '') {
				$problems[] = $why;
				continue;
			}
			$accounts[$oca->choice_key()] = $oca->driver();
		}
		foreach (new MultiCustomerCloudAccount(array('status' => 'active', 'deleted' => false)) as $account) {
			if (!ComputeDriverRegistry::supports((string)$account->get('cca_provider'), 'CloudMachineTransfer')
					|| CustomerCloudAccount::grant_expired($account)) {
				continue;
			}
			// A read-only watch never parks an account: a failed refresh is a
			// problem in this run's report, and the account stays as it was.
			$resolved = ProvisionCustomerCloud::account_driver($account, false);
			if ($resolved['driver'] === null) {
				$problems[] = 'Connected account ' . $account->key . ': ' . $resolved['reason'];
				continue;
			}
			$accounts['cca:' . $account->key] = $resolved['driver'];
		}
		return array($accounts, $problems);
	}

	// ── Which account a server is in ─────────────────────────────────────────

	/** The account of ours a provision's server is in, held or not, or null when it names none. */
	public static function provision_account($provision): ?OperatorCloudAccount {
		$id = (int)$provision->get('cvp_oca_operator_cloud_account_id');
		if ($id <= 0) {
			return null;
		}
		$oca = new OperatorCloudAccount($id, TRUE);
		return $oca->key ? $oca : null;
	}

	/**
	 * The credential for a server in one of our accounts:
	 * ['token' => string, 'reason' => why there is none, 'account' => ?OperatorCloudAccount,
	 *  'provider' => the provider its driver is built for].
	 */
	public static function provision_token($provision): array {
		$oca = self::provision_account($provision);
		$provider = $oca ? $oca->provider() : (string)($provision->get('cvp_provider') ?: 'linode');
		if ($oca === null) {
			return array('token' => '', 'account' => null, 'provider' => $provider, 'reason' =>
				'This server\'s record names none of our cloud accounts, so this management node holds no credential for it. '
				. 'The cloud accounts are on the Hosting tab of Provisioning Setup.');
		}
		$why = $oca->unusable_reason();
		if ($why !== '') {
			return array('token' => '', 'account' => $oca, 'provider' => $provider, 'reason' => $why);
		}
		return array('token' => $oca->token(), 'account' => $oca, 'provider' => $provider, 'reason' => '');
	}

	/**
	 * The driver for a server in one of our accounts, or null with the reason:
	 * ['driver' => ?CloudComputeProvider, 'reason' => string].
	 */
	public static function provision_driver($provision): array {
		$held = self::provision_token($provision);
		if ($held['token'] === '') {
			return array('driver' => null, 'reason' => $held['reason']);
		}
		try {
			return array('driver' => OperatorCloudAccount::driver_for($held['token'], $held['provider']), 'reason' => '');
		} catch (CloudComputeException $e) {
			return array('driver' => null, 'reason' => $e->getMessage());
		}
	}

	/** The provider of an account key ('oca:<id>' or 'cca:<id>'), or '' when it names none held. */
	public static function provider_of_key(string $key): string {
		if (preg_match('/^oca:(\d+)$/', $key, $m)) {
			$oca = new OperatorCloudAccount((int)$m[1], TRUE);
			return $oca->key ? $oca->provider() : '';
		}
		if (preg_match('/^cca:(\d+)$/', $key, $m)) {
			$cca = new CustomerCloudAccount((int)$m[1], TRUE);
			return $cca->key ? (string)$cca->get('cca_provider') : '';
		}
		return '';
	}

	/**
	 * The account of ours a node's machine is in, from its newest provision
	 * record in one of our accounts (removed records included: a node keeps
	 * its machine after a record goes), or else from the record of the server
	 * made for a site on the host this node is (host_server_provision_id()),
	 * or null when none names one.
	 */
	public static function node_account(ManagedNode $node): ?OperatorCloudAccount {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT cvp_oca_operator_cloud_account_id FROM cvp_customer_cloud_provisions
			WHERE cvp_mgn_managed_node_id = ? AND cvp_oca_operator_cloud_account_id IS NOT NULL
			  AND cvp_hosting_mode = 'operator'
			ORDER BY cvp_customer_cloud_provision_id DESC LIMIT 1");
		$q->execute(array((int)$node->key));
		$id = (int)$q->fetchColumn();
		if ($id <= 0) {
			$made = self::host_server_provision_id($node);
			if ($made > 0) {
				$q = $db->prepare("SELECT cvp_oca_operator_cloud_account_id FROM cvp_customer_cloud_provisions
					WHERE cvp_customer_cloud_provision_id = ?");
				$q->execute(array($made));
				$id = (int)$q->fetchColumn();
			}
		}
		if ($id <= 0) {
			return null;
		}
		$oca = new OperatorCloudAccount($id, TRUE);
		return $oca->key ? $oca : null;
	}

	/** A host's name => its addresses, looked up once a request (host_server_provision_id()). */
	private static $host_names_seen = array();

	/**
	 * A host's own node has no provision record while its site does: a fresh
	 * Docker install makes the server for the site, and the record stays on
	 * the site's node until the site is hidden (then it moves to the host's
	 * node, as an adoption). This is that site's record: the newest one in one
	 * of our accounts for a site placed on the host whose agent this node is,
	 * that made a server (an instance, not a bare-metal install, which is the
	 * site's own machine) at one of this node's addresses. A site only placed
	 * on a host made no server, and a record naming a server elsewhere is
	 * another machine's: neither answers. 0 when there is none.
	 *
	 * @param callable|null $resolve   host name => addresses (tests pass their own)
	 * @param bool          $live_only only a record not removed
	 */
	public static function host_server_provision_id(ManagedNode $node, ?callable $resolve = null, bool $live_only = false): int {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT c.cvp_customer_cloud_provision_id, c.cvp_instance_ip, c.cvp_instance_ipv6, h.mgh_host
			FROM cvp_customer_cloud_provisions c
			JOIN mgn_managed_nodes s ON s.mgn_managed_node_id = c.cvp_mgn_managed_node_id
			JOIN mgh_managed_hosts h ON h.mgh_managed_host_id = s.mgn_mgh_managed_host_id
			WHERE h.mgh_mgn_managed_node_id = ? AND s.mgn_managed_node_id <> ?
			  AND c.cvp_oca_operator_cloud_account_id IS NOT NULL AND c.cvp_hosting_mode = 'operator'
			  AND COALESCE(c.cvp_instance_id, '') <> ''
			  AND COALESCE(c.cvp_docker_mode, 'docker') <> 'bare-metal'
			  AND (? = 0 OR c.cvp_delete_time IS NULL)
			ORDER BY c.cvp_customer_cloud_provision_id DESC");
		$q->execute(array((int)$node->key, (int)$node->key, $live_only ? 1 : 0));
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		if (!$rows) {
			return 0;
		}
		// A host named by a name is looked up once a request, however many
		// of a page's panels ask.
		if ($resolve === null) {
			$resolve = function ($name) {
				if (!array_key_exists($name, self::$host_names_seen)) {
					self::$host_names_seen[$name] = (array)MachineTransferWatch::resolve($name);
				}
				return self::$host_names_seen[$name];
			};
		}
		$mine = NodeRemoval::addresses($node, $resolve);
		$recorded = trim((string)$rows[0]['mgh_host']);
		if ($recorded !== '' && IpAddress::binary($recorded) !== null) {
			$mine[] = $recorded;
		}
		foreach ($rows as $row) {
			foreach (array((string)$row['cvp_instance_ip'], (string)$row['cvp_instance_ipv6']) as $a) {
				if (trim($a) !== '' && IpAddress::in(trim($a), $mine)) {
					return (int)$row['cvp_customer_cloud_provision_id'];
				}
			}
		}
		return 0;
	}

	/**
	 * The live record of the server made for a site on the host this node is
	 * (host_server_provision_id()), for what is asked of the machine itself:
	 * its reverse DNS, its data root's escrow and encryption layer, whether
	 * it can be adopted. Null for a node that is not such a host. The record
	 * stays the site's: a site copy, an IP swap and the site's own pages
	 * read it there.
	 */
	public static function host_server_record(ManagedNode $node, ?callable $resolve = null): ?CustomerCloudProvision {
		$id = self::host_server_provision_id($node, $resolve, true);
		if ($id <= 0) {
			return null;
		}
		$row = new CustomerCloudProvision($id, TRUE);
		return $row->key ? $row : null;
	}
}
