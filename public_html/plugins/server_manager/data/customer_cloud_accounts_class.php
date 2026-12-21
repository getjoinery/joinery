<?php
/**
 * CustomerCloudAccount - A user's OAuth-linked cloud provider account.
 *
 * One row per (user, provider). Holds the OAuth token set for acting on the
 * customer's own cloud account (instances created with it are billed by the
 * provider to the customer). Access and refresh tokens are SecretBox-encrypted
 * at rest; use storeToken()/getToken() rather than touching the columns.
 *
 * Status: 'active' (usable), 'refresh_failed' (token refresh failed; needs
 * re-connect), 'revoked' (provider rejected the grant; needs re-connect).
 *
 * @version 1.5 - in_use_by(): the work that still needs the grant, so its owner cannot disconnect under it
 * @version 1.4 - live_for_build(): a grant with an hour left; clear_grant() leaves the account released, and
 *                is_build_only_grant() (specs/own_linode_we_install.md W3)
 * @version 1.3 - the list of accounts a server can be created on is HeldCloudAccounts::targets(), ours and customers'
 * @version 1.2 - cca_account_name (the provider's own name for the account, read at connect)
 * @version 1.2 - no provider check of its own: the column defaults to linode and may not be empty
 * @version 1.1 - grant_expired(): whether a stored grant can still be used, so pages can say so up front
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/SecretBox.php'));
require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Token.php'));

class CustomerCloudAccountException extends SystemBaseException {}

class CustomerCloudAccount extends SystemBase {
	public static $prefix = 'cca';
	public static $tablename = 'cca_customer_cloud_accounts';
	public static $access_class = 'config';
	public static $pkey_column = 'cca_customer_cloud_account_id';

	protected static $foreign_key_actions = array(
		'cca_usr_user_id' => array('action' => 'permanent_delete'),
	);

	public static $field_specifications = array(
		'cca_customer_cloud_account_id'            => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'cca_usr_user_id'   => array('type'=>'int8', 'required'=>true, 'is_nullable'=>false),
		'cca_provider'      => array('type'=>'varchar(32)', 'is_nullable'=>false, 'default'=>'linode'),
		'cca_access_token'  => array('type'=>'text'),
		'cca_token_expires' => array('type'=>'timestamp(6)'),
		'cca_refresh_token' => array('type'=>'text'),
		'cca_scopes'        => array('type'=>'varchar(255)'),
		'cca_account_name'  => array('type'=>'varchar(255)'),
		'cca_status'        => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'active'),
		'cca_create_time'   => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'cca_update_time'   => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		// When the owner last connected the account (the sign-in to the
		// provider): a refresh, a revoke or any other save leaves it.
		'cca_connected_time' => array('type'=>'timestamp(6)'),
		'cca_delete_time'   => array('type'=>'timestamp(6)'),
	);

	/**
	 * Whether this account's grant is past its expiry with no way to refresh
	 * it — Linode issues no refresh token, so an expired grant means the owner
	 * must re-consent before anything can use the account. A missing expiry
	 * is treated as usable (the consumer finds out on first use).
	 */
	public static function grant_expired($account): bool {
		$expires = trim((string)$account->get('cca_token_expires'));
		if ($expires === '') {
			return false;
		}
		return strtotime($expires . ' UTC') < time() && trim((string)$account->get('cca_refresh_token')) === '';
	}

	/** How long a grant must still live for a build to start on it: a build uses it through boot and join. */
	const BUILD_GRANT_SECONDS = 3600;

	/**
	 * Whether this user's Linode grant can carry a build now: an active,
	 * stored grant that is not expired and has at least BUILD_GRANT_SECONDS
	 * left (or can be refreshed). cca_status stays 'active' after a Linode
	 * grant dies, so the status alone is not the answer
	 * (specs/own_linode_we_install.md W3).
	 */
	public static function live_for_build(int $user_id, string $provider = 'linode'): ?CustomerCloudAccount {
		$account = self::get_for_user($user_id, $provider);
		if ($account === null || (string)$account->get('cca_status') !== 'active'
				|| trim((string)$account->get('cca_access_token')) === '') {
			return null;
		}
		if (trim((string)$account->get('cca_refresh_token')) !== '') {
			return $account;
		}
		$expires = trim((string)$account->get('cca_token_expires'));
		if ($expires === '') {
			return $account;
		}
		return strtotime($expires . ' UTC') - time() >= self::BUILD_GRANT_SECONDS ? $account : null;
	}

	/** The status of an account whose build-only grant was let go: the pages ask to connect again. */
	const STATUS_RELEASED = 'released';

	/** The scope an own-Linode build asks for, and nothing else. */
	const BUILD_SCOPE = 'linodes:read_write';

	/**
	 * Whether the stored grant is the build-only one an own-Linode site asked
	 * for. A wider grant (the Connect page's, for a site copy's address swap)
	 * was given for something else and is never let go by a build.
	 */
	public function is_build_only_grant(): bool {
		$scopes = preg_split('/[\s,]+/', trim((string)$this->get('cca_scopes')), -1, PREG_SPLIT_NO_EMPTY);
		return $scopes === array(self::BUILD_SCOPE);
	}

	/**
	 * Forget the stored grant: a build that no longer needs it keeps nothing
	 * of the buyer's account. The account reads released, so the pages ask
	 * the buyer to connect again rather than saying it is connected.
	 */
	public function clear_grant(): void {
		$this->set('cca_access_token', null);
		$this->set('cca_refresh_token', null);
		$this->set('cca_token_expires', null);
		$this->set('cca_status', self::STATUS_RELEASED);
		$this->save();
	}

	/**
	 * What still needs this grant, so that its owner may not take it back yet:
	 *   'building'  a server is being made on it, or its agents still wait to be
	 *               let in, which asks the provider (ProvisionOwnLinode::joins_owed()).
	 *               A site waiting for a connection (pending_connect) uses none, and
	 *               a failed one waits for a person: tried again without a grant, it
	 *               goes back to asking its owner to connect.
	 *   'moving'    a site's switch-over powers its servers off and on through it: let
	 *               go in the middle, a server stays off and nothing can start it.
	 * Null when nothing does, or when the grant is dead and serves nothing.
	 */
	public function in_use_by(): ?string {
		if (trim((string)$this->get('cca_access_token')) === '' || self::grant_expired($this)) {
			return null;
		}
		$provisions = array();
		foreach (new MultiCustomerCloudProvision(array('account_id' => (int)$this->key, 'deleted' => false)) as $provision) {
			$provisions[(int)$provision->key] = true;
			if (in_array($provision->get('cvp_status'), array('ready', 'booting', 'installing'), true)
					|| ProvisionOwnLinode::joins_owed($provision)) {
				return 'building';
			}
		}
		$at_rest = array(SiteCopy::STATUS_WAITING, SiteCopy::STATUS_COPYING, SiteCopy::STATUS_DORMANT);
		foreach (new MultiSiteCopy(array('deleted' => false)) as $copy) {
			if (!$copy->is_live() || in_array($copy->status(), $at_rest, true)) {
				continue;
			}
			$switch = $copy->switch_record();
			foreach (array('swap', 'power') as $plan) {
				foreach (array('source', 'copy') as $side) {
					if (isset($provisions[(int)($switch[$plan][$side]['provision_id'] ?? 0)])) {
						return 'moving';
					}
				}
			}
		}
		return null;
	}

	function prepare() {
		if (empty($this->get('cca_usr_user_id'))) {
			throw new CustomerCloudAccountException('User is required.');
		}
	}

	/**
	 * Persist an OAuth2Token set on this record (encrypted). Does not save.
	 */
	public function storeToken(OAuth2Token $token) {
		$box = new SecretBox();
		$this->set('cca_access_token', $box->seal('cca_customer_cloud_accounts.cca_access_token', $token->getAccessToken()));
		$refresh = $token->getRefreshToken();
		$this->set('cca_refresh_token', $refresh !== null ? $box->seal('cca_customer_cloud_accounts.cca_refresh_token', $refresh) : null);
		$this->set('cca_token_expires', $token->getExpiresAt());
		$this->set('cca_scopes', $token->getScope());
	}

	/**
	 * Reconstruct the stored token set. Returns null if no token is stored.
	 */
	public function getToken(): ?OAuth2Token {
		$access_stored = (string)$this->get('cca_access_token');
		if ($access_stored === '') {
			return null;
		}
		$box = new SecretBox();
		$access = $box->open($access_stored)['value'];
		if ($access === null) {
			// Dead access token (moved database / rotated key): degrade to no token.
			return null;
		}
		$refresh_stored = (string)$this->get('cca_refresh_token');
		return new OAuth2Token(
			$access,
			$refresh_stored !== '' ? $box->open($refresh_stored)['value'] : null,
			$this->get('cca_token_expires') ?: null,
			(string)$this->get('cca_scopes')
		);
	}

	/**
	 * Load a user's active account link for a provider, or null.
	 */
	public static function get_for_user($user_id, $provider = 'linode'): ?CustomerCloudAccount {
		$multi = new MultiCustomerCloudAccount(array(
			'user_id'  => $user_id,
			'provider' => $provider,
			'deleted'  => false,
		));
		$multi->load();
		foreach ($multi as $account) {
			return $account;
		}
		return null;
	}
}

class MultiCustomerCloudAccount extends SystemMultiBase {
	protected static $model_class = 'CustomerCloudAccount';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['user_id'])) {
			$filters['cca_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['provider'])) {
			$filters['cca_provider'] = [$this->options['provider'], PDO::PARAM_STR];
		}

		if (isset($this->options['status'])) {
			$filters['cca_status'] = [$this->options['status'], PDO::PARAM_STR];
		}


		return $this->_get_resultsv2('cca_customer_cloud_accounts', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
