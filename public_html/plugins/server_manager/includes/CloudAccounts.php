<?php
/**
 * CloudAccounts — which kind of cloud account a box is in: one of our main
 * accounts or the disposable test one. The Server Manager dashboard has a tab
 * for each and shows only that tab's boxes (the server_manager_account_tabs
 * spec). Main or test is the flag of the account itself (OperatorCloudAccount
 * oca_is_test, from its company name): a server created in or adopted from one
 * of our accounts takes that account's flag, and a box made by hand takes the
 * default account's.
 *
 * An account is recorded on a host (mgh_cloud_account) or a node
 * (mgn_cloud_account); empty means main, so an unmarked box is never hidden from
 * the main tab. A node placed on a host takes its host's account.
 *
 * A node's value is also where it is hosted (HOSTED_AT): one of our two
 * accounts, a customer's connected account, or elsewhere. Only a machine in one
 * of our accounts is ours (is_ours()): removing its node for good waits until
 * the machine is gone, so none is left running and billing with nothing
 * watching it. The customer's and elsewhere show on the main tab.
 *
 * @version 1.4 - hosted_at_known(), hosted_at_text(): Hosted at reads "Not recorded" for a node filed under our
 *                account by default with nothing that places its machine (a customer's own machine read as ours)
 * @version 1.3 - a node or host made on a plane that holds no cloud account is hosted Elsewhere (new_node_hosted_at,
 *                holds_no_account); a site on a host with no server node is hosted where the host's Hosted at says;
 *                form_hosted_at() for the node and host forms
 * @version 1.2 - main or test follows the account's own test flag; plane_account() is the default account's
 *                (cloud_accounts_list WP5)
 * @version 1.1 - customer and external: where a node is hosted; hosted_at(), is_ours(), for_provision()
 * @version 1.0
 */
class CloudAccounts {

	const MAIN = 'main';
	const TEST = 'test';

	const CUSTOMER = 'customer';
	const EXTERNAL = 'external';

	/** The dashboard's tabs: our main accounts, and the test one. */
	const LABELS = array(
		self::MAIN => 'Main',
		self::TEST => 'Test',
	);

	/** Where a node may be hosted: the Hosted at choices. */
	const HOSTED_AT = array(
		self::MAIN     => 'One of our cloud accounts (main)',
		self::TEST     => 'Our test cloud account',
		self::CUSTOMER => 'The customer\'s own cloud account',
		self::EXTERNAL => 'Elsewhere (not hosted by us)',
	);

	/** The day dev's operator token became the test account's; older boxes are not test boxes. */
	const TEST_ACCOUNT_SINCE = '2026-10-07 00:00:00';

	public static function valid(string $account): bool {
		return isset(self::LABELS[$account]);
	}

	public static function label(string $account): string {
		return self::LABELS[$account] ?? self::LABELS[self::MAIN];
	}

	/** A stored value as a tab: anything unrecognised reads as main. */
	public static function normalize($account): string {
		$account = trim((string)$account);
		return self::valid($account) ? $account : self::MAIN;
	}

	/** The account a company name marks: the disposable test company is test, anything else is main. */
	public static function for_company(string $company): string {
		return trim($company) === TestCloudCleanup::COMPANY ? self::TEST : self::MAIN;
	}

	/** An account of ours as a tab: its own test flag. */
	public static function of_account(OperatorCloudAccount $account): string {
		return $account->get('oca_is_test') ? self::TEST : self::MAIN;
	}

	/** The default account's kind; a box made by hand, with nothing else to say, is marked with it. */
	public static function plane_account(): string {
		$default = OperatorCloudAccount::default_account();
		return $default !== null ? self::of_account($default) : self::MAIN;
	}

	/** A host's account. */
	public static function of_host($host): string {
		return self::normalize($host ? $host->get('mgh_cloud_account') : '');
	}

	/**
	 * A node's account: its host's when placed on a live host, else its own.
	 * $host_accounts (host id => account, live hosts only) saves a lookup per node
	 * when a page has the hosts already; a host id missing from it is not live.
	 */
	public static function of_node($node, ?array $host_accounts = null): string {
		if (!$node) {
			return self::MAIN;
		}
		$host_id = (int)$node->get('mgn_mgh_managed_host_id');
		if ($host_id) {
			if ($host_accounts !== null) {
				if (isset($host_accounts[$host_id])) {
					return $host_accounts[$host_id];
				}
			} else {
				try {
					$host = new ManagedHost($host_id, TRUE);
					if ($host->key && !$host->get('mgh_delete_time')) {
						return self::of_host($host);
					}
				} catch (Throwable $e) {
					// a placement that points at no host: the node stands on its own
				}
			}
		}
		return self::normalize($node->get('mgn_cloud_account'));
	}

	/**
	 * Mark a record that has no account yet with this plane's. Called from
	 * prepare() on both models, so every code path that creates a box is covered;
	 * a form that asks the operator sets the field first and is left alone.
	 */
	public static function stamp_new($record, string $field): void {
		if (trim((string)$record->get($field)) === '') {
			$record->set($field, self::new_node_hosted_at());
		}
	}

	/**
	 * Where a node or host made with nothing to say about its machine is
	 * hosted: this plane's default account's kind, or Elsewhere on a plane that
	 * holds no cloud account at all. Such a plane (one owner's management node
	 * for servers they run themselves) has no account of ours for the machine
	 * to be in, so reading it as ours would call it one of our cloud servers
	 * and keep its node from being removed until someone swore it deleted.
	 */
	public static function new_node_hosted_at(): string {
		return self::holds_no_account() ? self::EXTERNAL : self::plane_account();
	}

	/**
	 * Whether this management node holds no cloud account at all: no default
	 * one and none on record. One owner's management node for the servers they
	 * run themselves; every machine it manages is theirs.
	 */
	public static function holds_no_account(): bool {
		return OperatorCloudAccount::default_account() === null
			&& (new MultiOperatorCloudAccount(['deleted' => false]))->count_all() === 0;
	}

	/**
	 * One-time marking for a plane whose own account is the test one: every box with no
	 * account created since the token became the test account's is a test box.
	 *
	 * @return int how many rows were marked
	 */
	public static function backfill($dblink, ?string $company = null): int {
		if (($company === null ? self::plane_account() : self::for_company($company)) !== self::TEST) {
			return 0;
		}
		$marked = 0;
		foreach (array('mgh_managed_hosts' => 'mgh', 'mgn_managed_nodes' => 'mgn') as $table => $p) {
			$q = $dblink->prepare("UPDATE $table SET {$p}_cloud_account = ?
				WHERE ({$p}_cloud_account IS NULL OR {$p}_cloud_account = '') AND {$p}_create_time >= ?");
			$q->execute(array(self::TEST, self::TEST_ACCOUNT_SINCE));
			$marked += $q->rowCount();
		}
		return $marked;
	}

	/** A stored Hosted at value: anything unrecognised reads as main, the account that is ours. */
	public static function normalize_hosted_at($value): string {
		$value = trim((string)$value);
		return isset(self::HOSTED_AT[$value]) ? $value : self::MAIN;
	}

	/**
	 * The Hosted at a node's or host's form shows: what the record says, or for
	 * a record not saved yet the default a new one is stamped with. A form
	 * that offered only the tabs saved Elsewhere back as main.
	 */
	public static function form_hosted_at($record, string $field): string {
		$stored = trim((string)$record->get($field));
		if ($stored === '' && !$record->key) {
			return self::new_node_hosted_at();
		}
		return self::normalize_hosted_at($stored);
	}

	public static function hosted_at_label(string $value): string {
		return self::HOSTED_AT[self::normalize_hosted_at($value)];
	}

	/** What Hosted at reads for a machine nothing places (hosted_at_known()). */
	const NOT_RECORDED = 'Not recorded';

	/**
	 * Whether anything says where a node's machine is. A new node is filed
	 * under this plane's default account so it has a tab to sit on; that
	 * filing is not a fact about the machine, which may be a customer's own.
	 * It is known when a person chose it (mgn_hosted_at_stated_time), a
	 * provision record names its account, or the transfer read found the
	 * machine in an account this plane reads. A site on a server is known
	 * when its server is; a host with no server node says so on its own form.
	 * Filing, the tabs and the removal guard do not read this.
	 */
	public static function hosted_at_known($node): bool {
		if (!$node) {
			return false;
		}
		$host_id = (int)$node->get('mgn_mgh_managed_host_id');
		if ($host_id) {
			try {
				$host = new ManagedHost($host_id, TRUE);
				if ($host->key && !$host->get('mgh_delete_time')) {
					$server_id = (int)$host->get('mgh_mgn_managed_node_id');
					if ($server_id && $server_id !== (int)$node->key) {
						$server = new ManagedNode($server_id, TRUE);
						if ($server->key) {
							return self::own_hosted_at_known($server);
						}
					}
					return true;
				}
			} catch (Throwable $e) {
				// a placement that points at no host: the node stands on its own
			}
		}
		return self::own_hosted_at_known($node);
	}

	private static function own_hosted_at_known($node): bool {
		if (!in_array(self::normalize_hosted_at($node->get('mgn_cloud_account')), array(self::MAIN, self::TEST), true)) {
			return true;
		}
		if ($node->get('mgn_hosted_at_stated_time') || (int)$node->get('mgn_mtr_machine_transfer_id')) {
			return true;
		}
		return $node->key && HeldCloudAccounts::node_account($node) !== null;
	}

	/** Hosted at, in words: the place, or NOT_RECORDED when nothing says. */
	public static function hosted_at_text($node): string {
		return self::hosted_at_known($node) ? self::hosted_at_label(self::hosted_at($node)) : self::NOT_RECORDED;
	}

	/** The Hosted at choices of a form: with a first "Not recorded" for a node nothing places. */
	public static function form_choices(bool $known): array {
		return $known ? self::HOSTED_AT : array('' => self::NOT_RECORDED) + self::HOSTED_AT;
	}

	/**
	 * Where a node is hosted. A site placed on a live host is where that
	 * server is: the server's own node's answer when the server has a node,
	 * else the host's account. Anything else answers for itself.
	 */
	public static function hosted_at($node): string {
		if (!$node) {
			return self::MAIN;
		}
		$host_id = (int)$node->get('mgn_mgh_managed_host_id');
		if ($host_id) {
			try {
				$host = new ManagedHost($host_id, TRUE);
				if ($host->key && !$host->get('mgh_delete_time')) {
					$server_id = (int)$host->get('mgh_mgn_managed_node_id');
					if ($server_id && $server_id !== (int)$node->key) {
						$server = new ManagedNode($server_id, TRUE);
						if ($server->key) {
							return self::normalize_hosted_at($server->get('mgn_cloud_account'));
						}
					}
					return self::normalize_hosted_at($host->get('mgh_cloud_account'));
				}
			} catch (Throwable $e) {
				// a placement that points at no host: the node stands on its own
			}
		}
		return self::normalize_hosted_at($node->get('mgn_cloud_account'));
	}

	/** Whether the machine a node runs on is in one of our accounts. */
	public static function is_ours($node): bool {
		return in_array(self::hosted_at($node), array(self::MAIN, self::TEST), true);
	}

	/**
	 * Where a provision's node is hosted: a machine in one of our accounts is
	 * main or test by that account's flag; one on, or handed to, the
	 * customer's account is the customer's.
	 */
	public static function for_provision($provision): string {
		if ((string)$provision->get('cvp_hosting_mode') !== 'operator') {
			return self::CUSTOMER;
		}
		$account = HeldCloudAccounts::provision_account($provision);
		return $account !== null ? self::of_account($account) : self::plane_account();
	}

	/** The selected tab: the request's choice (remembered in a cookie), else the cookie, else main. */
	public static function selected(?array $get = null, ?array $cookie = null): string {
		$get = $get ?? $_GET;
		$cookie = $cookie ?? $_COOKIE;
		if (isset($get['account']) && self::valid((string)$get['account'])) {
			return (string)$get['account'];
		}
		return self::normalize($cookie['svm_account'] ?? '');
	}
}
