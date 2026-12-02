<?php
/**
 * CloudServerAdoption — record a running cloud server this management node
 * did not create, against the node that runs on it
 * (specs/test_cloud_account_and_prod_management.md WP9).
 *
 * Reverse DNS and an IP-swap switch-over find a node's server only through
 * its provision record, and only creating a server writes one. A node that
 * joined from another management node has none, so both refuse for it here.
 * Adoption finds the one server the node runs on, among the accounts this
 * management node holds (each of ours and each connected account), by
 * the node's addresses — the match MachineTransferWatch makes every day — and
 * writes an admin-origin provision in install mode 'adopted'.
 *
 * Nothing is installed and nothing on the server changes. An adopted server
 * is never one somebody bought, so it is never billed, put on a trial or
 * handed to a customer.
 *
 * @version 1.5 - a Docker host whose server is on record with the site it was made for is not offered adoption
 * @version 1.4 - the record names the provider of the account the server was found in, not Linode always: a
 *               Hetzner server adopted as Linode sent its IP swap and reverse DNS to the wrong driver (B40)
 * @version 1.3 - the record carries the provider's disk encryption as its listing reported it, else unknown
 *                (specs/hosted_data_promise_disk_encryption.md D1a)
 * @version 1.2 - every account of ours is searched, and the record names the one the server is in (cloud_accounts_list)
 * @version 1.1 - the node's Hosted at follows the account its server was found on
 * @version 1.0
 */

class CloudServerAdoption {

	/**
	 * Why this node cannot adopt a server at all, from records alone (no
	 * provider is asked). Empty when it can.
	 */
	public static function refusals(ManagedNode $node): array {
		$why = array();
		if ($node->get('mgn_delete_time')) {
			$why[] = 'The node is removed.';
		}
		if (trim((string)$node->get('mgn_container_name')) !== '') {
			$why[] = 'The site runs in a container on a server it shares with other sites; that server is adopted by the server\'s own node.';
		}
		$existing = self::existing($node);
		if ($existing) {
			$why[] = 'This node already has a cloud-server record (provision #' . (int)$existing->key . ', instance '
				. $existing->get('cvp_instance_id') . ').';
		} elseif (($made = HeldCloudAccounts::host_server_record($node)) !== null) {
			$why[] = 'Its server is on record with the site it was made for (provision #' . (int)$made->key . ', instance '
				. $made->get('cvp_instance_id') . ').';
		}
		return $why;
	}

	/** The node's live provision with an instance, or null. */
	public static function existing(ManagedNode $node): ?CustomerCloudProvision {
		$rows = new MultiCustomerCloudProvision(array('node_id' => (int)$node->key, 'deleted' => false),
			array('cvp_customer_cloud_provision_id' => 'DESC'));
		foreach ($rows as $row) {
			if (trim((string)$row->get('cvp_instance_id')) !== '') {
				return $row;
			}
		}
		return null;
	}

	/**
	 * The one server the node runs on:
	 *   ok        bool
	 *   reason    string  why not, when not ok
	 *   account   string  'oca:<id>' (ours) or 'cca:<id>' (a customer's)
	 *   instance  array   the provider's listing entry (id, label, region, ipv4_public, ipv6, created)
	 *
	 * A match by the node's own host beats one by what its agent reported at
	 * its join (a host name behind a proxy resolves to the proxy). More than
	 * one server at the strongest match is refused, naming each: adopting the
	 * wrong server would point reverse DNS and an address swap at it.
	 *
	 * @param array|null    $accounts [key => CloudMachineTransfer driver], or null for the ones this plane holds
	 * @param callable|null $resolve  host name => addresses (tests pass their own)
	 */
	public static function find(ManagedNode $node, ?array $accounts = null, ?callable $resolve = null): array {
		$refusals = self::refusals($node);
		if ($refusals) {
			return self::no(implode(' ', $refusals));
		}
		$problems = array();
		if ($accounts === null) {
			list($accounts, $problems) = HeldCloudAccounts::drivers();
		}
		$all = MachineTransferWatch::node_addresses($resolve ?? array('MachineTransferWatch', 'resolve'));
		if (!isset($all[(int)$node->key])) {
			return self::no('The node is not live.');
		}
		$mine = array((int)$node->key => $all[(int)$node->key]);

		$found = array(MachineTransferWatch::MATCH_HOST => array(), MachineTransferWatch::MATCH_JOIN => array());
		foreach ($accounts as $key => $driver) {
			if (!$driver instanceof CloudMachineTransfer) {
				continue;
			}
			try {
				$instances = $driver->listInstances();
			} catch (Exception $e) {
				$problems[] = 'Account ' . $key . ': its servers could not be listed (' . $e->getMessage() . ').';
				continue;
			}
			foreach ($instances as $instance) {
				$strength = MachineTransferWatch::nodes_on($instance, $mine)[(int)$node->key] ?? 0;
				if ($strength) {
					$found[$strength][] = array('account' => (string)$key, 'instance' => $instance);
				}
			}
		}

		foreach (array(MachineTransferWatch::MATCH_HOST, MachineTransferWatch::MATCH_JOIN) as $strength) {
			if (count($found[$strength]) === 1) {
				return array('ok' => true, 'reason' => '') + $found[$strength][0];
			}
			if (count($found[$strength]) > 1) {
				return self::no('More than one server matches this node\'s address: '
					. implode('; ', array_map(array(__CLASS__, 'describe'), $found[$strength]))
					. '. None is adopted rather than a guess.');
			}
		}
		return self::no('No server on the cloud accounts this management node holds has this node\'s address'
			. ($accounts ? '' : ' (it holds none: add one on the Hosting tab of Provisioning Setup)')
			. '.' . ($problems ? ' ' . implode(' ', $problems) : ''));
	}

	/**
	 * Find the node's server again and record it. $expect_instance is the
	 * server the operator was shown, if any: a different answer now is
	 * refused rather than adopted unseen.
	 *
	 * @throws CloudServerAdoptionException with the reason, when nothing is adopted
	 */
	public static function adopt(ManagedNode $node, int $user_id, string $expect_instance = '',
			?array $accounts = null, ?callable $resolve = null): CustomerCloudProvision {
		$match = self::find($node, $accounts, $resolve);
		if (!$match['ok']) {
			throw new CloudServerAdoptionException($match['reason']);
		}
		$instance = $match['instance'];
		$instance_id = (string)$instance['id'];
		if ($expect_instance !== '' && $expect_instance !== $instance_id) {
			throw new CloudServerAdoptionException('The server found now (' . self::describe($match)
				. ') is not the one shown (instance ' . $expect_instance . '). Nothing was adopted; reload the page and look again.');
		}
		$ipv4 = (string)(((array)($instance['ipv4_public'] ?? array()))[0] ?? '');
		$ipv6 = CustomerCloudProvision::normalize_address((string)($instance['ipv6'] ?? ''));
		foreach (array_filter(array($ipv4, $ipv6)) as $address) {
			$held = CustomerCloudProvision::for_machine_address($address);
			if ($held && (int)$held->get('cvp_mgn_managed_node_id') !== (int)$node->key) {
				throw new CloudServerAdoptionException('Provision #' . (int)$held->key . ' already records the server at '
					. $address . ', for node #' . (int)$held->get('cvp_mgn_managed_node_id') . '. Nothing was adopted.');
			}
		}

		$account = $match['account'];
		// The server is the provider's whose account it was found in: an IP
		// swap and reverse DNS reach it through that provider's driver.
		$provider = HeldCloudAccounts::provider_of_key($account);
		if (!ComputeDriverRegistry::known($provider)) {
			throw new CloudServerAdoptionException('The server was found on account "' . $account
				. '", whose provider this management node has no driver for. Nothing was adopted.');
		}
		$provision = new CustomerCloudProvision(NULL);
		if (preg_match('/^oca:(\d+)$/', $account, $m)) {
			$provision->set('cvp_hosting_mode', 'operator');
			$provision->set('cvp_oca_operator_cloud_account_id', (int)$m[1]);
		} elseif (preg_match('/^cca:(\d+)$/', $account, $m)) {
			$provision->set('cvp_hosting_mode', 'customer');
			$provision->set('cvp_cca_customer_cloud_account_id', (int)$m[1]);
		} else {
			throw new CloudServerAdoptionException('The server was found on account "' . $account
				. '", which is neither one of ours nor a connected account. Nothing was adopted.');
		}
		$domain = (string)(parse_url((string)$node->get('mgn_site_url'), PHP_URL_HOST) ?: $node->get('mgn_host'));
		$provision->set('cvp_origin', 'admin');
		$provision->set('cvp_usr_user_id', $user_id);
		$provision->set('cvp_domain', mb_substr($domain, 0, 255));
		$provision->set('cvp_slug', mb_substr((string)$node->get('mgn_slug'), 0, 50));
		$provision->set('cvp_status', 'done');
		$provision->set('cvp_provider', $provider);
		$provision->set('cvp_instance_id', $instance_id);
		$provision->set('cvp_instance_ip', $ipv4);
		$provision->set('cvp_instance_ipv6', $ipv6 !== '' ? $ipv6 : null);
		$provision->set('cvp_region', (string)($instance['region'] ?? ''));
		$provision->set('cvp_docker_mode', 'bare-metal');
		$provision->set('cvp_install_mode', 'adopted');
		// The provider's own disk encryption, as the listing reported it
		// (unknown when it did not say). Our encryption is never claimed for a
		// server born elsewhere: cvp_data_root_encrypted stays unset (D1a).
		$provision->set('cvp_provider_disk_encryption', CustomerCloudProvision::provider_layer_reported($instance));
		$provision->set('cvp_mgn_managed_node_id', (int)$node->key);
		$provision->save();
		$provision->load();
		ManagedNode::updateColumns((int)$node->key, array('mgn_cloud_account' => CloudAccounts::for_provision($provision)));
		return $provision;
	}

	/** "label (instance id, region, account)" for a match. */
	public static function describe(array $match): string {
		$i = $match['instance'];
		return ($i['label'] ?? '?') . ' (instance ' . ($i['id'] ?? '?') . ', ' . ($i['region'] ?? '?') . ', '
			. self::account_name((string)$match['account']) . ')';
	}

	/** Plain words for an account key. */
	public static function account_name(string $key): string {
		return HeldCloudAccounts::name($key);
	}

	private static function no(string $reason): array {
		return array('ok' => false, 'reason' => $reason, 'account' => '', 'instance' => array());
	}
}

class CloudServerAdoptionException extends Exception {}
