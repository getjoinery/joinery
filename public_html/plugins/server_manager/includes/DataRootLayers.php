<?php
/**
 * DataRootLayers - how many layers of encryption a machine's data sits under:
 * ours (its data root's backing, from its host report) and its provider's
 * (recorded on its provision when it was made, or from the provider's own
 * listing by the daily machine transfer watch), and the sum
 * (specs/site_copy_final_test.md E4). One is the rule; two are borne only on a
 * management node, which never copies itself onto a new server
 * (may_keep_provider_layer); none of ours with the provider's off is no layer
 * at all. Ours is decided when a server is installed and never added later.
 *
 * A container's data is its host's: its layers are its host's.
 *
 * @version 1.3 - provider_layer() and may_keep_provider_layer() are here; the machine is no longer told its provider's
 *                layer, which only an encryption in place asked for, and there is none
 * @version 1.2 - push_provider_layer: the machine is told the provider's layer this management node knows, so
 *                joinery_data_root.sh refuses to encrypt it in place while it is on, and its site's own
 *                Backups page says why (specs/site_copy_final_test.md E2, B114)
 * @version 1.1 - record_provider_layer reads the one instance's provisions, not every provision
 * @version 1.0
 */

class DataRootLayers {

	/**
	 * The machine's layers:
	 *   ours      true, false, or null when its host report does not say
	 *   provider  'enabled', 'disabled' or 'unknown'
	 *   count     the sum, or null while either side is unknown
	 *   line      the node page's words
	 *
	 */
	public static function of(ManagedNode $node): array {
		$machine = self::machine_of($node);
		$report = json_decode((string)$machine->get('mgn_last_host_report'), true);
		$enc = is_array($report) ? ($report['data_root_encryption'] ?? null) : null;
		$ours = null;
		if ($enc === 'none') {
			$ours = false;
		} elseif (is_array($enc) && isset($enc['backing'])) {
			$ours = strpos((string)$enc['backing'], 'luks-') === 0;
		}
		$provider = self::provider_layer($machine);
		$count = ($ours === null || $provider === 'unknown') ? null : (int)$ours + (int)($provider === 'enabled');
		$said = array('enabled' => 'on', 'disabled' => 'off', 'unknown' => 'unknown')[$provider];
		$line = ($count === null ? 'Encryption layers: not known' : 'Encryption layers: ' . $count)
			. ' (ours: ' . ($ours === null ? 'not reported' : ($ours ? 'encrypted' : 'none')) . '; provider\'s: ' . $said . ')'
			. ((int)$machine->key !== (int)$node->key ? ', its host\'s' : '');
		return array('ours' => $ours, 'provider' => $provider, 'count' => $count, 'line' => $line);
	}

	/** The machine a node's data is on: its host's agent node for a container. */
	public static function machine_of(ManagedNode $node): ManagedNode {
		if (trim((string)$node->get('mgn_container_name')) === '') {
			return $node;
		}
		try {
			return JobCommandBuilder::decommission_host_node_for($node);
		} catch (Exception $e) {
			return $node;
		}
	}

	/**
	 * Keep the provider's layer on each provision of one instance that has
	 * none recorded, from the provider's own listing (the daily machine
	 * transfer watch reads every instance): the provider's layer is fixed when
	 * a server is made, so once is enough.
	 */
	public static function record_provider_layer(string $provider, string $instance_id, $layer): int {
		if (!in_array($layer, array('enabled', 'disabled'), true) || $instance_id === '') {
			return 0;
		}
		$n = 0;
		foreach (new MultiCustomerCloudProvision(array('cvp_instance_id' => $instance_id, 'cvp_provider' => $provider, 'deleted' => false)) as $p) {
			if (trim((string)$p->get('cvp_provider_disk_encryption')) === '') {
				$p->set('cvp_provider_disk_encryption', $layer);
				$p->save();
				$n++;
			}
		}
		if ($n) {
			self::$layer_seen = array();
		}
		return $n;
	}

	/** What provider_layer() has read this request, by node: the volume case asks the provider. */
	private static $layer_seen = array();

	/**
	 * The provider's own encryption under this node's data root: 'enabled',
	 * 'disabled' or 'unknown'. The server's disk's, recorded on its
	 * provision; but a data root on a storage volume (its host report names
	 * the device) sits under the volume's, which the provider is asked.
	 */
	public static function provider_layer(ManagedNode $node): string {
		$key = (int)$node->key;
		if (!isset(self::$layer_seen[$key])) {
			self::$layer_seen[$key] = self::read_provider_layer($node);
		}
		return self::$layer_seen[$key];
	}

	private static function read_provider_layer(ManagedNode $node): string {
		$provision = IpSwapMove::provision_of($node) ?? HeldCloudAccounts::host_server_record($node);
		if (!$provision) {
			return 'unknown';
		}
		$report = json_decode((string)$node->get('mgn_last_host_report'), true);
		$pool = is_array($report) ? ($report['disk_pool'] ?? null) : null;
		$device = is_array($pool) ? (string)($pool['device'] ?? '') : '';
		if ($device !== '') {
			$volume = self::volume_layer($provision, $device);
			if ($volume !== '') {
				return $volume;
			}
		}
		$v = (string)$provision->get('cvp_provider_disk_encryption');
		return in_array($v, array('enabled', 'disabled'), true) ? $v : 'unknown';
	}

	/** The volume's layer, '' where the device is a disk of the server itself, 'unknown' where it cannot be read. */
	private static function volume_layer(CustomerCloudProvision $provision, string $device): string {
		$oca_id = (int)$provision->get('cvp_oca_operator_cloud_account_id');
		$account = $oca_id ? new OperatorCloudAccount($oca_id, TRUE) : null;
		if (!$account || !$account->key || !$account->usable()) {
			return 'unknown';
		}
		try {
			$driver = $account->driver();
			if (!($driver instanceof CloudVolumeFacts)) {
				return 'unknown';
			}
			return $driver->volumeEncryption((string)$provision->get('cvp_instance_id'), $device);
		} catch (Exception $e) {
			return 'unknown';
		}
	}

	/**
	 * May this machine have the provider's layer under ours? Only a management
	 * node: it never copies itself onto a new server, so two layers stay two
	 * until it is replaced, and nobody is asked to do anything about it.
	 */
	public static function may_keep_provider_layer(ManagedNode $node): bool {
		return $node->is_self() || $node->is_management_node();
	}
}
