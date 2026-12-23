<?php
/** @joinery-test
 * name: accountless_plane
 * tier: test-db
 * env: any
 * needs: []
 * covers: [public_html/plugins/server_manager/views/admin/host_add.php, public_html/plugins/server_manager/includes/CloudAccounts.php, public_html/plugins/server_manager/includes/DataRootEscrowSync.php, public_html/plugins/server_manager/includes/DataRootEncryptionOffer.php, public_html/plugins/server_manager/includes/NodeRemoval.php]
 */
/**
 * A management node that holds no cloud account at all: one owner's, for the
 * servers they run themselves. Run on the test database, whose cloud account
 * table is empty, so the case is the real one.
 *
 *  - a node or host made there with nothing to say is hosted Elsewhere, not in
 *    one of our accounts, and is listed on the Main tab;
 *  - removing such a node has no machine guard: it stops being managed;
 *  - a site on a host with no server node is hosted where the host says;
 *  - every machine's break-glass copy is still sealed to this management
 *    node's key: the plane and its servers are the same owner's;
 *  - the host form offers and keeps Elsewhere;
 *  - once the plane holds an account, a new box is ours again; a box
 *    elsewhere stays sealed to this node's key only while its own report says
 *    this node set it; a box in its customer's account never does.
 *
 * Run: php tests/run.php test-db --filter=accountless_plane
 *
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - Hosted at reads Not recorded until something places the machine
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
$node = function (string $tag, array $set = array()) use ($suffix): ManagedNode {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name('accountless ' . $tag . ' ' . $suffix));
	$n->set('mgn_slug', 'acl-' . $tag . '-' . $suffix);
	$n->set('mgn_host', '198.51.100.' . random_int(2, 250));
	$n->set('mgn_uptime_enabled', false);
	foreach ($set as $k => $v) { $n->set($k, $v); }
	$n->save();
	harness_register_model('ManagedNode', (int)$n->key);
	return new ManagedNode((int)$n->key, TRUE);
};
$host = function () use ($suffix): ManagedHost {
	$h = new ManagedHost(NULL);
	$h->set('mgh_name', 'acl host ' . $suffix);
	$h->set('mgh_slug', 'acl-host-' . $suffix);
	$h->set('mgh_host', '198.51.100.' . random_int(2, 250));
	$h->save();
	harness_register_model('ManagedHost', (int)$h->key);
	return new ManagedHost((int)$h->key, TRUE);
};

$was_default = (string)OperatorCloudAccount::default_id();
try {
	Setting::put(OperatorCloudAccount::DEFAULT_SETTING, '');
	if (!CloudAccounts::holds_no_account()) {
		harness_skip('the test database holds a cloud account', 'this case needs a plane with none');
	} else {
		section('A plane that holds no cloud account');
		$joined = $node('joined');
		check($joined->get('mgn_cloud_account') === CloudAccounts::EXTERNAL, 'a new node is hosted Elsewhere');
		check(!CloudAccounts::is_ours($joined), '  not one of our servers');
		check(CloudAccounts::of_node($joined) === CloudAccounts::MAIN, '  and listed on the Main tab');
		check(NodeRemoval::machine_kind($joined, '') === NodeRemoval::MACHINE_NONE, '  so removing it stops managing it, with no machine guard');
		check(DataRootEscrowSync::sealed_to_operator($joined), '  and its break-glass copy is sealed to this management node\'s key');

		$h = $host();
		check($h->get('mgh_cloud_account') === CloudAccounts::EXTERNAL, 'a new host is hosted Elsewhere too');
		$placed = $node('placed', array('mgn_mgh_managed_host_id' => (int)$h->key, 'mgn_container_name' => 'acl' . $suffix));
		check(CloudAccounts::hosted_at($placed) === CloudAccounts::EXTERNAL && !CloudAccounts::is_ours($placed),
			'a site on a host with no server node is hosted where the host says');
		check(NodeRemoval::machine_kind($placed, '') === NodeRemoval::MACHINE_NONE, '  so no container guard holds its removal');

		section('The host form keeps Elsewhere');
		$fresh_host = new ManagedHost(NULL);
		check(CloudAccounts::form_hosted_at($fresh_host, 'mgh_cloud_account') === CloudAccounts::EXTERNAL, 'a new host\'s form starts at Elsewhere');
		check(CloudAccounts::form_hosted_at($h, 'mgh_cloud_account') === CloudAccounts::EXTERNAL, 'a saved one shows what it says');
		check(isset(CloudAccounts::HOSTED_AT[CloudAccounts::EXTERNAL]) && CloudAccounts::normalize_hosted_at('external') === CloudAccounts::EXTERNAL,
			'the form offers Elsewhere and saving keeps it');
		$src = (string)file_get_contents(__DIR__ . '/../views/admin/host_add.php');
		check(strpos($src, "'options' => CloudAccounts::HOSTED_AT") !== false
			&& strpos($src, 'CloudAccounts::normalize_hosted_at($value)') !== false
			&& strpos($src, 'CloudAccounts::normalize($value)') === false,
			'the host page offers every Hosted at and saves through normalize_hosted_at, never the tab fold');

		section('Once the plane holds an account');
		$oca = new OperatorCloudAccount(NULL);
		$oca->set('oca_method', OperatorCloudAccount::METHOD_KEY);
		$oca->set('oca_account_name', harness_fixture_name('accountless ' . $suffix));
		$oca->set('oca_is_test', false);
		$oca->store_credential('harness-accountless-token');
		$oca->save();
		$oca->load();
		harness_register_row('oca_operator_cloud_accounts', 'oca_operator_cloud_account_id', $oca->key);
		check(!CloudAccounts::holds_no_account(), 'it no longer holds none');
		$later = $node('later');
		check($later->get('mgn_cloud_account') === CloudAccounts::MAIN && CloudAccounts::is_ours($later), 'a new node is ours again');
		check(DataRootEscrowSync::sealed_to_operator($later), 'one of ours is sealed to this management node\'s key');
		check(!DataRootEscrowSync::sealed_to_operator($joined), 'a node hosted Elsewhere that never took this node\'s key is its owner\'s to seal');
		$report = function (ManagedNode $n, string $set_by) {
			$n->set('mgn_last_host_report', json_encode(array('data_root_encryption' => array(
				'recipient_fingerprint' => str_repeat('a', 64), 'recipient_set_by' => $set_by))));
			$n->save();
		};
		$report($joined, 'operator');
		check(DataRootEscrowSync::sealed_to_operator($joined),
			'one that reports this management node set its key stays sealed to it, so a key change still reaches it');
		$report($joined, 'site');
		check(!DataRootEscrowSync::sealed_to_operator($joined), 'until its owner seals it to their own key from its Backups page');
		$report($joined, 'install');
		check(!DataRootEscrowSync::sealed_to_operator($joined), 'and a key its install named is not taken for this node\'s');
		$customer = $node('customer', array('mgn_cloud_account' => CloudAccounts::CUSTOMER));
		$report($customer, 'operator');
		check(!DataRootEscrowSync::sealed_to_operator($customer),
			'a machine moved to its customer\'s account is its owner\'s to seal, whatever key it still holds');
		$report($joined, 'operator');
		$pre = DataRootEncryptionOffer::preconditions($joined);
		check(($pre[0]['label'] ?? '') === 'Its key copy kept here' && !empty($pre[0]['ok']),
			'the encryption checklist says the key copy is kept here, not that it is in one of our accounts');
		$pre = DataRootEncryptionOffer::preconditions($later);
		check(($pre[0]['label'] ?? '') === 'In one of our accounts', 'one of ours reads In one of our accounts');

		section('Hosted at says Not recorded until something places the machine');
		check(!CloudAccounts::hosted_at_known($later) && CloudAccounts::hosted_at_text($later) === CloudAccounts::NOT_RECORDED,
			'a node filed under our account by default, with nothing that places its machine, reads Not recorded');
		check(CloudAccounts::hosted_at($later) === CloudAccounts::MAIN && CloudAccounts::is_ours($later),
			'its filing and the removal guard are as before: it may be ours');
		check(CloudAccounts::hosted_at_known($joined) && CloudAccounts::hosted_at_known($customer)
			&& CloudAccounts::hosted_at_text($customer) === CloudAccounts::HOSTED_AT[CloudAccounts::CUSTOMER],
			'Elsewhere and the customer\'s account say where the machine is by themselves');
		$later->set('mgn_hosted_at_stated_time', gmdate('Y-m-d H:i:s'));
		$later->save();
		$later = new ManagedNode((int)$later->key, TRUE);
		check(CloudAccounts::hosted_at_known($later) && CloudAccounts::hosted_at_text($later) === CloudAccounts::HOSTED_AT[CloudAccounts::MAIN],
			'once a person chose it, it reads as chosen');
		check(array_key_first(CloudAccounts::form_choices(false)) === '' && !isset(CloudAccounts::form_choices(true)['']),
			'the form offers Not recorded only while nothing is known');
		$actions = (string)file_get_contents(__DIR__ . '/../logic/node_detail_actions_logic.php');
		$add = (string)file_get_contents(__DIR__ . '/../views/admin/node_add.php');
		check(substr_count($actions, "\$node->set('mgn_hosted_at_stated_time'") === 1 && substr_count($add, "\$node->set('mgn_hosted_at_stated_time'") === 1,
			'both node forms record that a person chose Hosted at, and save nothing for Not recorded');
	}
} catch (Throwable $e) {
	check(false, 'uncaught exception', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
	Setting::put(OperatorCloudAccount::DEFAULT_SETTING, $was_default === '0' ? '' : $was_default);
}

harness_finish();
