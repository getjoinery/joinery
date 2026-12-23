<?php
/** @joinery-test
 * name: reported_site_domain
 * tier: test-db
 * env: any
 * needs: []
 * covers: [public_html/plugins/server_manager/data/managed_nodes_class.php, public_html/plugins/server_manager/includes/node_detail_tabs/overview.php, public_html/plugins/server_manager/logic/node_detail_actions_logic.php]
 */
/**
 * A site that moved to another domain while its node record kept the old
 * address: ManagedNode::reported_site_domain_mismatch() reads the domain the
 * agent last reported, the node page shows a notice with Update the address,
 * and ManagedNode::site_domain_refusal() refuses what the empty-address fill
 * refuses (this management node's own address, one another node holds).
 * The first address a joined node takes turns its uptime monitoring on.
 *
 * Run: php tests/run.php test-db --filter=reported_site_domain
 *
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - the first address a node takes turns its uptime monitoring on (not a copy, not mid-install)
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$suffix = substr(md5((string)microtime(true)), 0, 6);
$make = function (string $tag, string $url, ?string $reported) use ($suffix): ManagedNode {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name('domain ' . $tag . ' ' . $suffix));
	$n->set('mgn_slug', 'harnessdomain-' . $tag . '-' . $suffix);
	$n->set('mgn_host', '127.0.0.1');
	$n->set('mgn_uptime_enabled', false);
	$n->set('mgn_site_url', $url);
	if ($reported !== null) {
		$n->set('mgn_last_status_data', json_encode(array('site_domain' => $reported, 'web_root' => '/var/www/html/x/public_html')));
	}
	$n->save();
	harness_register_model('ManagedNode', (int)$n->key);
	return new ManagedNode((int)$n->key, TRUE);
};

section('When the site reports a different domain');
$moved = $make('moved', 'https://old-' . $suffix . '.example', 'new-' . $suffix . '.example');
check($moved->reported_site_domain_mismatch() === 'new-' . $suffix . '.example', 'the reported domain is offered');
check(ManagedNode::site_domain_refusal($moved, 'new-' . $suffix . '.example') === null, 'nothing refuses it');

section('When there is nothing to offer');
check($make('same', 'https://same-' . $suffix . '.example/', 'SAME-' . $suffix . '.example')->reported_site_domain_mismatch() === null,
	'the same host, in another case or with a trailing slash: no notice');
check($make('empty', '', 'fill-' . $suffix . '.example')->reported_site_domain_mismatch() === null,
	'an empty address: the status check fills it, no notice');
check($make('none', 'https://quiet-' . $suffix . '.example', null)->reported_site_domain_mismatch() === null,
	'nothing reported yet: no notice');
check($make('bad', 'https://ok-' . $suffix . '.example', 'not a domain!')->reported_site_domain_mismatch() === null,
	'a report that is not a domain name: no notice');

section('What refuses the update');
$holder = $make('holder', 'https://held-' . $suffix . '.example', null);
$holder->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
$holder->save();
$wants = $make('wants', 'https://was-' . $suffix . '.example', 'held-' . $suffix . '.example');
$why = ManagedNode::site_domain_refusal($wants, 'held-' . $suffix . '.example');
check($why !== null && strpos($why, 'already holds') !== false, 'an address another live node holds: ' . (string)$why);
$own = (string)parse_url((string)LibraryFunctions::get_absolute_url(), PHP_URL_HOST);
$why = ManagedNode::site_domain_refusal($wants, $own);
check($why !== null && strpos($why, 'management node') !== false, 'this management node\'s own address: ' . (string)$why);

section('The empty-address fill keeps its behaviour');
$fresh = $make('fresh', '', null);
check(ManagedNode::adopt_reported_site_domain($fresh, 'fresh-' . $suffix . '.example', 'test') === 'filled'
	&& $fresh->get('mgn_site_url') === 'https://fresh-' . $suffix . '.example', 'an empty address is filled');
$kept = $make('kept', 'https://kept-' . $suffix . '.example', null);
check(ManagedNode::adopt_reported_site_domain($kept, 'other-' . $suffix . '.example', 'test') === 'mismatch'
	&& $kept->get('mgn_site_url') === 'https://kept-' . $suffix . '.example', 'a set address is never replaced on its own');
$taken = $make('taken', '', null);
check(ManagedNode::adopt_reported_site_domain($taken, 'held-' . $suffix . '.example', 'test') === 'taken'
	&& (string)$taken->get('mgn_site_url') === '', 'an address another node holds is not filled');

section('The first address turns uptime monitoring on');
// A join makes its row with no address and monitoring off; the first address
// the agent reports is when a site that stops answering can open an incident.
check($fresh->get('mgn_uptime_enabled') == true, 'a joined node that takes its first address is watched');
check(!$kept->get('mgn_uptime_enabled') && !$taken->get('mgn_uptime_enabled'), 'a node whose address was not filled is left as it was');
$copy = $make('copy', '', null);
$copy->set('mgn_copy_of_node_id', (int)$kept->key);
check(ManagedNode::adopt_reported_site_domain($copy, 'copy-' . $suffix . '.example', 'test') === 'filled'
	&& !$copy->get('mgn_uptime_enabled'), 'a copy takes its address but stays unwatched');
$installing = $make('installing', '', null);
$installing->set('mgn_install_state', 'installing');
check(ManagedNode::adopt_reported_site_domain($installing, 'inst-' . $suffix . '.example', 'test') === 'filled'
	&& !$installing->get('mgn_uptime_enabled'), 'a node still being installed stays unwatched');

harness_finish();
