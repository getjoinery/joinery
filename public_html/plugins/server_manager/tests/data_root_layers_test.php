<?php
/** @joinery-test
 * name: data_root_layers
 * tier: db
 * env: any
 * needs: [site-data]
 */

/**
 * data_root_layers (specs/site_copy_final_test.md E2, E4): one layer of
 * encryption, never two, counted and kept.
 *
 *  - the count, read from both sides: ours from the host report, the
 *    provider's from the provision; unknown while either is;
 *  - a container's layers are its host's;
 *  - two is a warning incident on any machine but a management node, which
 *    never copies itself;
 *  - the provider's layer is recorded from its listing on a provision that has
 *    none, and never over one that has;
 *  - nothing here encrypts a server in use, nor tells a machine its provider's
 *    layer: no job type, no builder, no action, no key of its host report.
 *
 * @version 1.4 - encrypting in place is gone: that no job, action or report key of it is left
 * @version 1.3 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.2 - the node page's Encrypt button stays off where the one-layer rule always refuses (B148)
 * @version 1.1 - the one fix while the provider's layer is on, and the machine told the layer (B114)
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/tree_walk.php');
harness_boot();

$tag = bin2hex(random_bytes(3));
$mk_node = function (string $suffix, array $set) use ($tag) {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name('DRL ' . $suffix));
	$n->set('mgn_slug', 'harnessdrl-' . $suffix . '-' . $tag);
	$n->set('mgn_uptime_enabled', false);
	$n->set('mgn_host', '192.0.2.' . (100 + crc32($suffix) % 50));
	foreach ($set as $k => $v) {
		$n->set($k, $v);
	}
	$n->save();
	$n->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);
	return $n;
};
$provision = function (ManagedNode $n, ?string $layer, string $instance) use ($tag) {
	$p = new CustomerCloudProvision(NULL);
	foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => 'drl-' . $instance . '.example.org', 'cvp_slug' => 'drl-' . $instance . '-' . $tag,
			'cvp_status' => 'done', 'cvp_docker_mode' => 'bare-metal', 'cvp_provider' => 'linode', 'cvp_hosting_mode' => 'operator',
			'cvp_instance_id' => $instance . $tag, 'cvp_provider_disk_encryption' => $layer, 'cvp_mgn_managed_node_id' => (int)$n->key) as $k => $v) {
		$p->set($k, $v);
	}
	$p->save();
	$p->load();
	harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $p->key);
	return $p;
};
$ours = json_encode(array('data_root_encryption' => array('backing' => 'luks-file', 'open' => true)));
$plain = json_encode(array('data_root_encryption' => 'none'));
$site = array('mgn_web_root' => '/var/www/html/drl/public_html', 'mgn_site_url' => 'https://drl.example.org');

// ---------------------------------------------------------------------------
section('The count');

$two = $mk_node('two', array_merge($site, array('mgn_last_host_report' => $ours)));
$provision($two, 'enabled', 'a');
$l = DataRootLayers::of($two);
check($l['count'] === 2 && $l['ours'] === true && $l['provider'] === 'enabled' && strpos($l['line'], 'Encryption layers: 2') === 0,
	'ours and the provider\'s: two', json_encode($l));
$one = $mk_node('one', array_merge($site, array('mgn_last_host_report' => $ours)));
$provision($one, 'disabled', 'b');
check(DataRootLayers::of($one)['count'] === 1, 'ours, the provider\'s off: one');
$linode = $mk_node('linode', array_merge($site, array('mgn_last_host_report' => $plain)));
$provision($linode, 'enabled', 'c');
check(DataRootLayers::of($linode)['count'] === 1, 'the provider\'s alone: one');
$brought = $mk_node('brought', array_merge($site, array('mgn_last_host_report' => $plain)));
$l = DataRootLayers::of($brought);
check($l['count'] === null && $l['ours'] === false && $l['provider'] === 'unknown' && strpos($l['line'], 'not known') !== false
	&& strpos($l['line'], 'ours: none') !== false, 'a brought server: none of ours, the provider unknown, the count not known', json_encode($l));

$hnode = $mk_node('host', array('mgn_host' => '192.0.2.160', 'mgn_last_host_report' => $ours));
$provision($hnode, 'disabled', 'h');
$mh = new ManagedHost(NULL);
foreach (array('mgh_slug' => 'harnessdrl-h-' . $tag, 'mgh_name' => harness_fixture_name('DRL host'), 'mgh_host' => '192.0.2.160',
		'mgh_mgn_managed_node_id' => (int)$hnode->key) as $k => $v) {
	$mh->set($k, $v);
}
$mh->save();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $mh->key);
$box = $mk_node('box', array_merge($site, array('mgn_container_name' => 'drlbox', 'mgn_mgh_managed_host_id' => (int)$mh->key,
	'mgn_last_host_report' => $plain)));
$l = DataRootLayers::of($box);
check($l['count'] === 1 && $l['ours'] === true && strpos($l['line'], 'its host\'s') !== false, 'a container\'s layers are its host\'s', json_encode($l));

// ---------------------------------------------------------------------------
section('Two is a warning, except on a management node');

$src = new IncidentSourceTwoLayers();
$inc = $src->evaluate($two);
check($inc !== null && $inc['severity'] === IncidentRecord::SEVERITY_WARNING && strpos($inc['detail']['Fix'], 'Copy tab') !== false,
	'two layers on a site\'s server: a warning, with the copy as its fix', json_encode($inc));
check($src->evaluate($one) === null && $src->evaluate($linode) === null && $src->evaluate($brought) === null && $src->evaluate($box) === null,
	'one, or not known, or a container: nothing');
$mgmt = $mk_node('mgmt', array_merge($site, array('mgn_last_host_report' => $ours, 'mgn_agent_server_manager' => 'active')));
$provision($mgmt, 'enabled', 'm');
check(DataRootLayers::of($mgmt)['count'] === 2 && $src->evaluate($mgmt) === null, 'a management node keeps both until it is replaced: nothing');

// ---------------------------------------------------------------------------
section('The provider\'s layer, recorded from its listing');

$unrecorded = $mk_node('unrecorded', array_merge($site, array('mgn_last_host_report' => $ours)));
$p = $provision($unrecorded, null, 'u');
check(DataRootLayers::of($unrecorded)['count'] === null, 'never recorded: not known');
check(DataRootLayers::record_provider_layer('linode', 'u' . $tag, 'enabled') === 1, 'the listing records it');
check(DataRootLayers::of($unrecorded)['count'] === 2 && $src->evaluate($unrecorded) !== null, 'and then it counts, and warns');
check(DataRootLayers::record_provider_layer('linode', 'u' . $tag, 'disabled') === 0
	&& (string)(new CustomerCloudProvision($p->key, TRUE))->get('cvp_provider_disk_encryption') === 'enabled',
	'a recorded layer is never written over');
check(DataRootLayers::record_provider_layer('hetzner', 'u' . $tag, 'enabled') === 0, 'nor one of another provider\'s instance of that id');

// ---------------------------------------------------------------------------
section('A server is encrypted by us when it is installed, never afterwards');

foreach (array('data_root_encrypt', 'data_root_provider_layer') as $word) {
	check(!in_array($word, JobResultProcessor::processable_types(), true) && !method_exists('JobCommandBuilder', 'build_' . $word)
		&& !method_exists('JobCommandBuilder', 'build_' . $word . '_primitive'), "{$word}: no job carries it");
}
foreach (array('data_root_decrypt', 'data_root_rekey', 'data_root_recipient') as $word) {
	check(in_array($word, JobResultProcessor::processable_types(), true) && method_exists('JobCommandBuilder', 'build_' . $word),
		"{$word}, for one that is encrypted: still there");
}
$sm = PathHelper::getIncludePath('plugins/server_manager');
$offers = array();
foreach (tree_walk($sm) as $file) {
	if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/tests/') !== false) { continue; }
	foreach (file($file->getPathname()) as $line) {
		if (strpos($line, '@version') === false && preg_match('/data_root_encrypt\b|keep_provider_layer[\'"]/', $line)) { $offers[] = basename($file) . ': ' . trim($line); }
	}
}
check($offers === array(), 'no page, action or job list of the plugin names the order', implode(' | ', $offers));
$got = JobResultProcessor::sanitise_host_report(array('generated_at' => gmdate('c'), 'data_root_provider_layer' => 'enabled'));
check(!array_key_exists('data_root_provider_layer', $got), 'an older node\'s report of the provider\'s layer is dropped: this side knows it itself');

harness_finish();
