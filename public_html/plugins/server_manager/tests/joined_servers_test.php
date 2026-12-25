<?php
/** @joinery-test
 * name: joined_servers
 * tier: db
 * env: any
 * needs: []
 * covers: [plugins/server_manager/data/managed_hosts_class.php, plugins/server_manager/includes/JoinedServers.php, plugins/server_manager/includes/AgentChannelEndpoint.php, plugins/server_manager/includes/FleetBackupPolicy.php]
 */
/**
 * A server its owner already runs is added from their own account
 * (walkthrough Q36): the join request their site filed is claimed by the
 * signed-in account and approved at once, whatever the account pays; the
 * node it becomes is listed under its owner, who can let it go again.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$run = bin2hex(random_bytes(4));

function jsv_request(string $name, string $ip) {
	$key = base64_encode(random_bytes(32));
	$join = new AgentJoinRequest(NULL);
	$join->set('ajr_claimed_name', $name);
	$join->set('ajr_public_key', $key);
	$join->set('ajr_fingerprint', AgentJoinRequest::fingerprint($key));
	$join->set('ajr_source_ip', $ip);
	$join->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
	$join->save();
	$join->load();
	harness_register_row('ajr_agent_join_requests', 'ajr_agent_join_request_id', $join->key);
	return $join;
}

function jsv_subscriber($user) {
	$order = new Order(NULL);
	$order->set('ord_usr_user_id', $user->key);
	$order->save(); $order->load();
	harness_register_row('ord_orders', 'ord_order_id', $order->key);
	$line = new OrderItem(NULL);
	$line->set('odi_ord_order_id', $order->key);
	$line->set('odi_usr_user_id', $user->key);
	$line->set('odi_pro_product_id', 999999003);
	$line->set('odi_price', '9.99');
	$line->set('odi_status', OrderItem::STATUS_PAID);
	$line->set('odi_is_subscription', true);
	$line->set('odi_subscription_status', 'active');
	$line->save(); $line->load();
	harness_register_row('odi_order_items', 'odi_order_item_id', $line->key);
	return $line;
}

section('The address a buyer types becomes their own site\'s Management Node page');
$own = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
check(JoinedServers::site_connect_url('Example.com') === 'https://example.com/admin/admin_management_node?connect_to=' . rawurlencode($own),
	'a bare name', JoinedServers::site_connect_url('Example.com'));
check(JoinedServers::site_connect_url('https://my.site.example.org/some/page?x=1')
	=== 'https://my.site.example.org/admin/admin_management_node?connect_to=' . rawurlencode($own), 'a pasted address keeps only its host');
check(JoinedServers::site_connect_url('not a site') === '' && JoinedServers::site_connect_url('localhost') === ''
	&& JoinedServers::site_connect_url('') === '', 'what is not a site address is refused');
check(JoinedServers::site_connect_url((string)parse_url($own, PHP_URL_HOST)) === '', 'this management node itself is refused');

section('Any account: claimed and approved at once (specs/wizard_help_from_getjoinery.md Q1)');
$free = make_user('JoinedFree');
$paying = make_user('JoinedPaying');
check(!method_exists('JoinedServers', 'pays_us'), 'paying is no longer asked: management is free');
$first = jsv_request('jsv-free-' . $run . '.example.com', '198.51.100.' . random_int(2, 120));
check(JoinedServers::claim('0000000000000000', $free)['state'] === JoinedServers::STATE_NOT_FOUND, 'an unknown fingerprint finds nothing');
$result = JoinedServers::claim((string)$first->get('ajr_fingerprint'), $free);
if ($result['node']) { harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $result['node']->key); }
$first->load();
check($result['state'] === JoinedServers::STATE_APPROVED && $first->get('ajr_status') === AgentJoinRequest::STATUS_APPROVED
	&& (string)$first->get('ajr_decided_by') === 'owner' && (int)$first->get('ajr_usr_user_id') === (int)$free->key,
	'an account that pays nothing has its request approved by its own claim', json_encode($result['state']));
check(count(JoinedServers::for_user((int)$free->key)) === 1 && JoinedServers::waiting_for_user((int)$free->key) === array(),
	'it is listed for them, and nothing waits');
$node = new ManagedNode((int)$result['node']->key, TRUE);
check((int)$node->get('mgn_owner_usr_user_id') === (int)$free->key, 'the approved node carries its owner');

$instant = jsv_request('jsv-paid-' . $run . '.example.com', '198.51.100.' . random_int(130, 250));
$result = JoinedServers::claim((string)$instant->get('ajr_fingerprint'), $paying);
if ($result['node']) { harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $result['node']->key); }
$instant->load();
check($result['state'] === JoinedServers::STATE_APPROVED && $instant->get('ajr_status') === AgentJoinRequest::STATUS_APPROVED,
	'a second account the same', json_encode($result['state']));
$mine = JoinedServers::for_user((int)$paying->key);
check(count($mine) === 1 && trim((string)$mine[0]->get('mgn_agent_public_key')) !== '', 'and the node is theirs, with its agent paired');
check(JoinedServers::claim((string)$instant->get('ajr_fingerprint'), $free)['state'] === JoinedServers::STATE_NOT_FOUND,
	'an approved request cannot be claimed again');

section('Backups are the bundle (specs/wizard_help_from_getjoinery.md Q6)');
$free_node = new ManagedNode((int)$node->key, TRUE);
$free_host = 'jsv-free-site-' . $run . '.example.com';
$free_node->set('mgn_site_url', 'https://' . $free_host);
$free_node->set('mgn_web_root', '/var/www/html/jsvfree/public_html');
$free_node->save();
check(JoinedServers::is_owner_added($free_node) && !JoinedServers::backups_included($free_node), 'a server its owner added, with no bundle');
check(FleetBackupPolicy::not_included($free_node) && !FleetBackupPolicy::is_eligible($free_node),
	'is managed but not backed up: no schedule, no backup incidents');
$shelf = new ServiceTenant(NULL);
$shelf->set('svt_usr_user_id', (int)$free->key);
$shelf->set('svt_service', ServiceTenant::SERVICE_SHELF);
$shelf->set('svt_state', ServiceTenant::STATE_ACTIVE);
$shelf->set('svt_paid_until', '2036-01-01 00:00:00');
$shelf->set('svt_slug', 'jsvf' . preg_replace('/[^a-z0-9]/', '', strtolower((string)$run)));
$shelf->set('svt_host', $free_host);
$shelf->save();
harness_register_row('svt_service_tenants', 'svt_service_tenant_id', $shelf->key);
check(JoinedServers::backups_included($free_node) && !FleetBackupPolicy::not_included($free_node),
	'with an active backups row for its site (the bundle), it is backed up');
$shelf->set('svt_state', ServiceTenant::STATE_SUSPENDED);
$shelf->save();
check(!JoinedServers::backups_included($free_node), 'a bundle that stopped paying stops the backups');
check(JoinedServers::backups_state($free_node) === ServiceTenant::STATE_SUSPENDED, 'and its owner\'s page is told it is suspended');
$shelf->set('svt_state', ServiceTenant::STATE_PROVISIONING);
$shelf->save();
check(!JoinedServers::backups_included($free_node) && JoinedServers::backups_state($free_node) === ServiceTenant::STATE_PROVISIONING,
	'a bundle still being set up is not backed up yet, and says so, not suspended');
$built = new ManagedNode(NULL);
$built->set('mgn_site_url', 'https://' . $free_host);
check(!FleetBackupPolicy::not_included($built), 'a server this plane built or an operator added is not affected');

section('The owner lets it go');
$threw = false;
try { JoinedServers::let_go($mine[0], (int)$free->key); } catch (RuntimeException $e) { $threw = true; }
check($threw, 'nobody else can let go of it');
// A bundle bought for the server's site goes with it (walkthrough Q37).
check(JoinedServers::bundle_order_item_id($mine[0]) === 0, 'a server whose site has no bundle has none');
$bundle = jsv_subscriber($paying);
$site_host = 'jsv-' . $run . '.example.com';
$tenant = new ServiceTenant(NULL);
$tenant->set('svt_usr_user_id', (int)$paying->key);
$tenant->set('svt_service', ServiceTenant::SERVICE_MAIL);
$tenant->set('svt_state', ServiceTenant::STATE_ACTIVE);
$tenant->set('svt_paid_until', '2036-01-01 00:00:00');
$tenant->set('svt_slug', 'jsv' . preg_replace('/[^a-z0-9]/', '', strtolower((string)$run)));
$tenant->set('svt_host', $site_host);
$tenant->set('svt_odi_order_item_id', (int)$bundle->key);
$tenant->save();
harness_register_row('svt_service_tenants', 'svt_service_tenant_id', $tenant->key);
$mine[0]->set('mgn_site_url', 'https://' . $site_host);
$mine[0]->save();
check(JoinedServers::bundle_order_item_id($mine[0]) === (int)$bundle->key, 'the bundle bought for its site\'s address is found');
// The cancel comes first: this line is linked to no payment provider, so the
// store refuses it, and nothing has been stopped.
$refused = false;
try { JoinedServers::let_go($mine[0], (int)$paying->key); } catch (Throwable $e) { $refused = true; }
$still = new ManagedNode((int)$mine[0]->key, TRUE);
check($refused && $still->get('mgn_enabled') && (int)$still->get('mgn_owner_usr_user_id') === (int)$paying->key
	&& trim((string)$still->get('mgn_agent_public_key')) !== '',
	'a bundle the store cannot cancel stops the let-go before anything is changed');
$bundle->set('odi_subscription_cancel_at_period_end', true);
$bundle->save();
// Its agent said goodbye first and nobody has answered for it: the owner's own let-go answers.
$mine[0]->set('mgn_agent_left_time', gmdate('Y-m-d H:i:s'));
$mine[0]->set('mgn_agent_left_unasked', true);
$mine[0]->save();
$let_go = JoinedServers::let_go($mine[0], (int)$paying->key);
check(!(new ManagedNode((int)$mine[0]->key, TRUE))->get('mgn_agent_left_unasked'), 'its owner letting it go answers for a goodbye its agent said before (let_go_node)');
check($let_go['bundle_cancelled'] === false, 'a bundle already ending is left as it is');
$gone = new ManagedNode((int)$mine[0]->key, TRUE);
check(JoinedServers::for_user((int)$paying->key) === array() && !$gone->get('mgn_enabled')
	&& trim((string)$gone->get('mgn_agent_public_key')) === '', 'it leaves their page, its agent forgotten and the node disabled');

section('A claimed server never lands on a host of ours');
// The addresses in a join are the machine's own word, and nobody looks at a
// claim: only the account's own record may be found by them.
$member = make_user('JoinedMember');
$claim = function ($user, string $name, string $source, array $reported = array(), string $web_root = '') use ($run) {
	$request = jsv_request($name . '-' . $run . '.example.com', $source);
	if ($reported) $request->set('ajr_addresses', implode(',', $reported));
	if ($web_root !== '') { $request->set('ajr_web_root', $web_root); $request->set('ajr_container', true); }
	$request->save();
	$result = JoinedServers::claim((string)$request->get('ajr_fingerprint'), $user);
	if ($result['node']) {
		harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $result['node']->key);
		$node = new ManagedNode((int)$result['node']->key, TRUE);
		$host = (int)$node->get('mgn_mgh_managed_host_id');
		if ($host > 0) harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $host);
		return $node;
	}
	return null;
};
$host_record = function (string $addr, bool $sells) use ($run): ManagedHost {
	$host = new ManagedHost(NULL);
	$host->set('mgh_slug', 'jsv-' . substr(bin2hex(random_bytes(4)), 0, 8));
	$host->set('mgh_name', 'jsv host ' . $run);
	$host->set('mgh_host', $addr);
	$host->set('mgh_max_sites', 7);
	$host->set('mgh_tier', strpos($addr, ':') === false ? 'starter' : 'general');
	$host->set('mgh_provisioning_enabled', $sells);
	$host->prepare();
	$host->save(); $host->load();
	harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $host->key);
	return $host;
};
foreach (array('one that takes new sites' => true, 'one that does not' => false) as $which => $sells) {
	$ours_at = '203.0.113.' . random_int(2, 120);
	$ours = $host_record($ours_at, $sells);
	$from = '198.51.100.' . random_int(2, 250);
	$node = $claim($member, 'jsv-says', $from, array($ours_at));
	$ours->load();
	check($node && (string)$node->get('mgn_host') === $from && !(int)$node->get('mgn_mgh_managed_host_id'),
		"a machine naming our host's address ($which) is recorded at the address it came from, on no host", $node ? $node->get('mgn_host') . ' / ' . $node->get('mgn_mgh_managed_host_id') : 'not approved');
	check($ours->host_node() === null && $ours->count_sites() === 0, '  and our host has no agent from it and no place taken');
	if ($node) $node->permanent_delete();

	$node = $claim($member, 'jsv-same', $ours_at);
	$ours->load();
	check($node && !(int)$node->get('mgn_mgh_managed_host_id') && $ours->host_node() === null, '  nor does one that really comes from that address');
	check($node && ManagedHost::link_host_node($node) === null && ($ours->load() || true) && $ours->host_node() === null, '  or its later host reports');
	if ($node) $node->permanent_delete();

	$node = $claim($member, 'jsv-box', $ours_at, array($ours_at), '/var/www/html/st99/public_html');
	$ours->load();
	check($node && (int)$node->get('mgn_mgh_managed_host_id') !== (int)$ours->key && $ours->count_sites() === 0, '  or a site in a container there, which gets a record of its own');
	if ($node) $node->permanent_delete();
}

$spelled = $host_record('2001:db8:5a::7', false);
check((int)(ManagedHost::placement_for_addresses(array('2001:DB8:5a:0:0:0:0:7'))->key ?? 0) === (int)$spelled->key, 'an address is matched in any spelling for an operator\'s approval');
check(ManagedHost::placement_for_addresses(array('2001:db8:5a::7'), (int)$member->key) === null, 'and not for a member\'s');

// What a member's bought site says of the record it stands on: a host of ours
// stays ours when it sells places, or when an agent of ours is on it.
$node_at = function (string $name, string $addr, string $container = '') use ($run): ManagedNode {
	$node = new ManagedNode(NULL);
	$node->set('mgn_name', harness_fixture_name($name . ' ' . $run));
	$node->set('mgn_slug', $name . '-' . $run);
	$node->set('mgn_host', $addr);
	if ($container !== '') { $node->set('mgn_container_name', $container); }
	$node->set('mgn_enabled', false);
	$node->save(); $node->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
	return $node;
};
foreach (array('that sells places' => array(true, false, 0), 'with an agent of ours on it' => array(false, true, 0), 'that has neither' => array(false, false, (int)$member->key)) as $which => list($sells, $linked, $whose)) {
	$ours_at = '203.0.113.' . random_int(130, 250);
	$ours = $host_record($ours_at, $sells);
	if ($linked) {
		$ours->set('mgh_mgn_managed_node_id', $node_at('jsv-agent', $ours_at)->key);
		$ours->save();
	}
	$bought = $node_at('jsv-bought' . (int)$sells . (int)$linked, $ours_at, 'jsvb' . (int)$sells . (int)$linked);
	$bought->set('mgn_mgh_managed_host_id', $ours->key);
	$bought->set('mgn_owner_usr_user_id', $member->key);
	$bought->save();
	check($ours->account() === $whose, 'a record ' . $which . ', with a member\'s bought site there, is ' . ($whose ? 'the member\'s' : 'ours'), $ours->account());
	// Removed and put back, the site is on the same record: it stood there. (One
	// with nothing else on it is retired as the site leaves, and made again.)
	if ($whose === 0) {
		$bought->soft_delete();
		$bought->undelete();
		$bought->load();
		check((int)$bought->get('mgn_mgh_managed_host_id') === (int)$ours->key, '  and that site, removed and put back, is on it again', $bought->get('mgn_mgh_managed_host_id') . ' of ' . $ours->key);
		if ((int)$bought->get('mgn_mgh_managed_host_id') !== (int)$ours->key) { harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $bought->get('mgn_mgh_managed_host_id')); }
	}
	$bought->permanent_delete();
}
$from = '10.9.8.7';
$claimed = jsv_request('jsv-key-' . $run . '.example.com', $from);
$claimed->set('ajr_addresses', '8.8.4.4');
check(AgentChannelEndpoint::node_address_for_join($claimed, $from) === '8.8.4.4', 'an operator\'s approval keys a machine by the public address it reports', AgentChannelEndpoint::node_address_for_join($claimed, $from));
$claimed->set('ajr_usr_user_id', $member->key);
check(AgentChannelEndpoint::node_address_for_join($claimed, $from) === $from, 'a member\'s claim by the address it came from', AgentChannelEndpoint::node_address_for_join($claimed, $from));

section('A member\'s own Docker host is one record');
$docker_v4 = '198.51.100.' . random_int(2, 250);
$docker_v6 = '2001:db8:77::' . dechex(random_int(1, 65535));
$site_a = $claim($member, 'jsv-a', $docker_v4, array($docker_v4, $docker_v6), '/var/www/html/jsva/public_html');
$site_b = $claim($member, 'jsv-b', $docker_v6, array($docker_v4, $docker_v6), '/var/www/html/jsvb/public_html');
$record = $site_a ? (int)$site_a->get('mgn_mgh_managed_host_id') : 0;
check($record > 0 && $site_b && (int)$site_b->get('mgn_mgh_managed_host_id') === $record, 'two sites of one account share it, over either family',
	$record . ' / ' . ($site_b ? $site_b->get('mgn_mgh_managed_host_id') : 'none'));
$machine = $claim($member, 'jsv-host', $docker_v4);
$its = new ManagedHost($record, TRUE);
check($machine && $its->host_node() && (int)$its->host_node()->key === (int)$machine->key, 'and the machine itself is its agent');
$stranger = make_user('JoinedStranger');
$other = $claim($stranger, 'jsv-other', $docker_v4, array($docker_v4), '/var/www/html/jsvc/public_html');
check($other && (int)$other->get('mgn_mgh_managed_host_id') !== $record && (int)$other->get('mgn_mgh_managed_host_id') > 0, 'another account\'s site is not filed with it');

section('As the signed-in owner, on the rule the page checks');
$again = jsv_request('jsv-again-' . $run . '.example.com', '198.51.100.' . random_int(2, 250));
$_SESSION['loggedin'] = 1; $_SESSION['usr_user_id'] = (int)$paying->key; $_SESSION['permission'] = 0;
$_SERVER['REQUEST_METHOD'] = 'POST';
$fp = (string)$again->get('ajr_fingerprint');
$result = SystemBase::rule_checked_write(function () use ($fp, $paying) { return JoinedServers::claim($fp, $paying); });
if ($result['node']) { harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $result['node']->key); }
check($result['state'] === JoinedServers::STATE_APPROVED, 'a member\'s claim is written on the page\'s rule', json_encode($result['state']));
$node_again = $result['node'];
SystemBase::rule_checked_write(function () use ($node_again, $paying) { JoinedServers::let_go(new ManagedNode((int)$node_again->key, TRUE), (int)$paying->key); });
check(JoinedServers::for_user((int)$paying->key) === array(), 'and so is letting it go');
unset($_SERVER['REQUEST_METHOD']);
$_SESSION = array();

harness_finish();
