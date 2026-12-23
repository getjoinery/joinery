<?php
/**
 * JoinedServers: a server its owner already runs, added to this management
 * node from their own account (walkthrough Q36).
 *
 * The join itself is the ordinary one: the owner enters this management
 * node's address on their site's Management Node page, and the site's agent
 * files a join request carrying its key. A join can only start from inside
 * the machine's own admin console, so nobody adds a server they do not run.
 * What this adds is whose it is, with nothing pasted: the site's page sends
 * the owner's browser here with the request's fingerprint, they sign in, and
 * the request is claimed by that account (claim()).
 *
 *   Management is free: any account's claimed request is approved at once,
 *   within LIMIT servers an account. Backups are not: this management node
 *   backs such a server up only while the email and backups bundle pays for
 *   its site (backups_included()). A join from a machine this plane
 *   provisioned is the exception: adoptJoin() refuses it, and it waits on the
 *   dashboard for a person, shown with the account that claimed it.
 *
 * The node an approved claim becomes carries its owner
 * (mgn_owner_usr_user_id, set in AgentChannelEndpoint::approveJoin) and is
 * listed on that account's Your Sites, where the owner can stop our
 * management of it again (let_go()).
 *
 * @version 1.4 - let_go() hands back what happens to the bundle's subscription in words (SiteRemoval::bundle_words)
 * @version 1.3 - backups_started(): a server whose backups service became active waits for its first run from then
 * @version 1.2 - management is free: claim() approves any account's request at once; pays_us() is gone; backups are the
 *                bundle: backups_included() and is_owner_added() (specs/wizard_help_from_getjoinery.md Q1, Q6)
 * @version 1.1 - let_go() cancels a bundle bought for the server's site (bundle_order_item_id; walkthrough Q37)
 * @version 1.0
 */
class JoinedServers {

	/** Servers one account may have added at a time. */
	const LIMIT = 5;

	const STATE_APPROVED = 'approved';
	const STATE_WAITING = 'waiting';
	const STATE_NOT_FOUND = 'not_found';
	const STATE_TAKEN = 'taken';
	const STATE_LIMIT = 'limit';

	/**
	 * The address the owner is sent to on their own site, with this
	 * management node's address filled in, or '' when what they typed is not
	 * a site address. Only the host is kept: the path is ours.
	 */
	public static function site_connect_url(string $typed): string {
		$typed = trim($typed);
		if ($typed === '') {
			return '';
		}
		$host = parse_url(strpos($typed, '://') === false ? 'https://' . $typed : $typed, PHP_URL_HOST);
		$host = strtolower(trim((string)$host));
		if ($host === '' || !preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
			return '';
		}
		$own = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
		if ($host === strtolower((string)parse_url($own, PHP_URL_HOST))) {
			return '';
		}
		return 'https://' . $host . '/admin/admin_management_node?connect_to=' . rawurlencode($own);
	}

	/** The pending request carrying this fingerprint, or null. */
	public static function request_for(string $fingerprint): ?AgentJoinRequest {
		$fingerprint = strtolower(preg_replace('/[^0-9a-f]/i', '', $fingerprint));
		if (strlen($fingerprint) !== 16) {
			return null;
		}
		foreach (new MultiAgentJoinRequest(array('status' => AgentJoinRequest::STATUS_PENDING,
				'ajr_fingerprint' => $fingerprint, 'deleted' => false)) as $request) {
			if (!$request->is_expired()) {
				return $request;
			}
		}
		return null;
	}

	/**
	 * The signed-in owner claims the request their site just filed.
	 *
	 * @return array{state: string, node: ?ManagedNode, name: string}
	 */
	public static function claim(string $fingerprint, User $user): array {
		$request = self::request_for($fingerprint);
		if ($request === null) {
			return array('state' => self::STATE_NOT_FOUND, 'node' => null, 'name' => '');
		}
		$name = (string)$request->get('ajr_claimed_name');
		$claimed_by = (int)$request->get('ajr_usr_user_id');
		if ($claimed_by > 0 && $claimed_by !== (int)$user->key) {
			return array('state' => self::STATE_TAKEN, 'node' => null, 'name' => $name);
		}
		if (count(self::for_user((int)$user->key)) >= self::LIMIT) {
			return array('state' => self::STATE_LIMIT, 'node' => null, 'name' => $name);
		}
		if ($claimed_by === 0) {
			$request->set('ajr_usr_user_id', (int)$user->key);
			$request->save();
		}
		// adoptJoin refuses a machine this plane provisioned (its join is
		// checked against the provision); such a request waits for a person.
		try {
			$adopted = AgentChannelEndpoint::adoptJoin($request);
		} catch (Throwable $e) {
			error_log('JoinedServers: the claimed join #' . (int)$request->key . ' was not approved on its own: ' . $e->getMessage());
			return array('state' => self::STATE_WAITING, 'node' => null, 'name' => $name);
		}
		$request->set('ajr_decided_by', 'owner');
		$request->save();
		return array('state' => self::STATE_APPROVED, 'node' => $adopted['node'], 'name' => $name);
	}

	/**
	 * The servers this account added and we manage.
	 *
	 * @return ManagedNode[]
	 */
	public static function for_user(int $user_id): array {
		if ($user_id <= 0) {
			return array();
		}
		$out = array();
		foreach (new MultiManagedNode(array('mgn_owner_usr_user_id' => $user_id, 'deleted' => false)) as $node) {
			$out[] = $node;
		}
		return $out;
	}

	/** Names of the requests this account claimed that still wait for a person. */
	public static function waiting_for_user(int $user_id): array {
		$out = array();
		if ($user_id <= 0) {
			return $out;
		}
		foreach (new MultiAgentJoinRequest(array('status' => AgentJoinRequest::STATUS_PENDING,
				'ajr_usr_user_id' => $user_id, 'deleted' => false)) as $request) {
			if (!$request->is_expired()) {
				$out[] = (string)$request->get('ajr_claimed_name');
			}
		}
		return $out;
	}

	/**
	 * The order line of the email and backups bundle its owner bought for
	 * this server's site, or 0. The site is the address the server reports
	 * (mgn_site_url); the bundle is the one paying for the owner's service
	 * rows for that address.
	 */
	public static function bundle_order_item_id(ManagedNode $node): int {
		$user_id = (int)$node->get('mgn_owner_usr_user_id');
		$host = strtolower((string)parse_url(trim((string)$node->get('mgn_site_url')), PHP_URL_HOST));
		if ($user_id <= 0 || $host === '' || !class_exists('ServiceTenant')) {
			return 0;
		}
		foreach (ServiceTenant::forHost($user_id, $host) as $row) {
			if ((int)$row->get('svt_odi_order_item_id') > 0 && !$row->get('svt_revoked_time')) {
				return (int)$row->get('svt_odi_order_item_id');
			}
		}
		return 0;
	}

	/**
	 * Does this management node back up a server its owner added? Only while
	 * the email and backups bundle pays for its site: an active backups
	 * service row of the owner's for the address the server reports
	 * (specs/wizard_help_from_getjoinery.md Q6, as an own Linode without the
	 * bundle gets no backup storage, own_linode_we_install.md B8). Management
	 * itself is free; backups are the bundle.
	 */
	public static function backups_included(ManagedNode $node): bool {
		return self::backups_state($node) === ServiceTenant::STATE_ACTIVE;
	}

	/**
	 * The state of the backups service row that pays for this server's site
	 * (ServiceTenant::STATE_*), or '' when it has none: what its owner's page
	 * says about its backups. Only active is backed up.
	 */
	public static function backups_state(ManagedNode $node): string {
		$user_id = (int)$node->get('mgn_owner_usr_user_id');
		$host = strtolower((string)parse_url(trim((string)$node->get('mgn_site_url')), PHP_URL_HOST));
		if ($user_id <= 0 || $host === '' || !class_exists('ServiceTenant')) {
			return '';
		}
		foreach (ServiceTenant::forHost($user_id, $host) as $row) {
			if ((string)$row->get('svt_service') === ServiceTenant::SERVICE_SHELF && !$row->get('svt_revoked_time')) {
				return (string)$row->get('svt_state');
			}
		}
		return '';
	}

	/** A backups service just became active: the servers its owner added for that site wait for their next run from now. */
	public static function backups_started(ServiceTenant $row): void {
		$host = strtolower(trim((string)$row->get('svt_host')));
		foreach ($host === '' ? array() : self::for_user((int)$row->get('svt_usr_user_id')) as $node) {
			if (strtolower((string)parse_url(trim((string)$node->get('mgn_site_url')), PHP_URL_HOST)) === $host) {
				$node->set('mgn_backups_resumed_time', gmdate('Y-m-d H:i:s'));
				$node->save();
			}
		}
	}

	/** A server its owner added to their account (mgn_owner_usr_user_id), as opposed to one this plane built or an operator added. */
	public static function is_owner_added($node): bool {
		return (int)$node->get('mgn_owner_usr_user_id') > 0;
	}

	/**
	 * Its owner stops our management of a server they added: the agent is
	 * forgotten, checks and backups stop, a bundle bought for its site is
	 * cancelled to the end of its paid period, and it leaves their page.
	 * The server is theirs and is not touched.
	 *
	 * @return array{bundle_cancelled: bool, bundle_words: string}
	 */
	public static function let_go(ManagedNode $node, int $user_id): array {
		if (!$node->key || $node->get('mgn_delete_time') || (int)$node->get('mgn_owner_usr_user_id') !== $user_id || $user_id <= 0) {
			throw new RuntimeException('That server is not one you added.');
		}
		// The bundle first: a cancel its payment provider refuses throws, and
		// nothing has been stopped yet.
		$bundle_words = SiteRemoval::bundle_words(self::bundle_order_item_id($node));
		$bundle_cancelled = SiteRemoval::cancel_bundle(self::bundle_order_item_id($node));
		InstanceTransferFinish::let_go_node($node);
		$node->load();
		$node->set('mgn_owner_usr_user_id', null);
		$node->save();
		return array('bundle_cancelled' => $bundle_cancelled, 'bundle_words' => $bundle_words);
	}
}
