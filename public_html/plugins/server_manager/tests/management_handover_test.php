<?php
/** @joinery-test
 * name: management_handover
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Management handover (specs/management_handover.md), both sides in one
 * database: the giver's calls to the receiver go to a stand-in that answers
 * from this same database, and machine names differ between the two halves so
 * one side's rows never stand for the other's.
 *
 *   The code     a handover code is a scoped, expiring key; this node's own
 *                code is refused when pasted here.
 *   Receiving    nothing lands on a row before the join; a second receive
 *                answers the same; a hidden row with the name comes back; a
 *                live row with an agent, waiting for one or being installed,
 *                and a folder on a bucket no target here holds, are refused.
 *   Vouching     only the vouched key under the expected name is approved,
 *                and the settings, owner, API pair and folder land with it;
 *                asked again, the vouch answers where it stands.
 *   Cancelling   an arrival not joined leaves the row as it was and refuses
 *                the join; the giver can withdraw; a week unvouched ends it.
 *   Codes        a code stays good while its machines arrive; withdrawn, it
 *                ends them, and no other code acts on them.
 *   Giving       an agent node is sent, asked to move, vouched for (again,
 *                after a lost answer), and let go of once it leaves for the
 *                receiver; a lost goodbye, a cancel on the receiver, an agent
 *                that left elsewhere and a cancel by the giver each end right.
 *
 * Run: php plugins/server_manager/tests/management_handover_test.php
 *
 * @version 1.6 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.5 - a host record leaves with the last node on it
 * @version 1.4 - a join filed for an arrival that already ended is refused
 * @version 1.3 - the own machine goes last; a watched row at its address is not it
 * @version 1.2
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$sfx = bin2hex(random_bytes(3));
harness_set_setting_mem('server_manager_backup_target_id', '0');
$admin = make_user('handover' . $sfx, 10);

$creds = array('access_key' => 'TESTKEY', 'secret_key' => 'TESTSECRET', 'region' => 'us-east-005',
	'endpoint' => 'https://s3.us-east-005.example.invalid');
$target = new BackupTarget(NULL);
$target->set('bkt_name', harness_fixture_name('Handover ' . $sfx));
$target->set('bkt_provider', 's3');
$target->set('bkt_bucket', 'harness-handover-' . $sfx);
$target->set('bkt_path_prefix', 'harness-handover');
$target->set('bkt_credentials', $creds);
$target->set('bkt_enabled', true);
$target->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $target->key);
$target = new BackupTarget($target->key, TRUE);

$make_node = function (string $slug, array $extra = array()) {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name($slug));
	$n->set('mgn_slug', $slug);
	$n->set('mgn_host', '192.0.2.' . random_int(10, 250));
	$n->set('mgn_ssh_user', 'root');
	$n->set('mgn_enabled', true);
	foreach ($extra as $k => $v) {
		$n->set($k, $v);
	}
	$n->save();
	$n->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);
	return new ManagedNode($n->key, TRUE);
};
$registered = array();
$register_handovers = function () use (&$registered) {
	foreach (new MultiNodeHandover(array()) as $h) {
		if (!isset($registered[(int)$h->key])) {
			$registered[(int)$h->key] = true;
			harness_register_row('nho_node_handovers', 'nho_node_handover_id', $h->key);
		}
	}
};
harness_defer($register_handovers);
$raises = function (callable $fn): string {
	try {
		$fn();
		return '';
	} catch (\Throwable $e) {
		return $e->getMessage();
	}
};
$space_spec = function (string $folder, string $state = 'active', string $bucket = '') use ($target, $creds) {
	return array('provider' => 's3', 'endpoint' => $creds['endpoint'], 'bucket' => $bucket ?: (string)$target->get('bkt_bucket'),
		'prefix' => 'harness-handover', 'folder' => $folder, 'state' => $state);
};
$join = function (string $name, string $fp) {
	$r = new AgentJoinRequest(NULL);
	$r->set('ajr_claimed_name', $name);
	$r->set('ajr_public_key', base64_encode(random_bytes(32)));
	$r->set('ajr_fingerprint', $fp);
	$r->set('ajr_source_ip', '192.0.2.9');
	$r->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
	$r->save();
	$r->load();
	harness_register_row('ajr_agent_join_requests', 'ajr_agent_join_request_id', $r->key);
	return $r;
};

// ---------------------------------------------------------------------------
section('A handover code');

$code = ManagementHandover::issue_code($admin);
$parts = explode('|', $code);
check(count($parts) === 3, 'it is one line: address, public key, secret');
$key = null;
foreach (new MultiApiKey(array('public_key' => $parts[1] ?? '')) as $k) { $key = $k; }
check($key && (string)$key->get('apk_scope') === ManagementHandover::SCOPE, 'its key reaches only the three handover actions');
check($key && strtotime((string)$key->get('apk_expires_time') . ' UTC') <= time() + 24 * 3600 + 60, 'it ends within a day');
check($key && $key->get('apk_secret_key') !== ($parts[2] ?? ''), 'the secret is not stored as given');
if ($key) { harness_register_row('apk_api_keys', 'apk_api_key_id', $key->key); }
check(strpos($raises(function () use ($code) { ManagementHandover::parse_code($code); }), 'own') !== false,
	'this management node\'s own code is refused when pasted here');
check($raises(function () { ManagementHandover::parse_code('https://other.example.invalid|nope|nope'); }) !== '',
	'a line that is not a code is refused');
$key_id = $key ? (int)$key->key : 0;

// ---------------------------------------------------------------------------
section('Receiving a new machine: nothing lands before its join');

$slug_new = 'harnessho-new-' . $sfx;
$api_secret = 'secret-' . bin2hex(random_bytes(8));
$bundle = array(
	'slug' => $slug_new, 'name' => 'Arriving', 'kind' => 'agent',
	'spaces' => array($space_spec('giver-folder-' . $sfx)),
	'cloud' => null, 'owner' => (string)$admin->get('usr_email'),
	'settings' => array('mgn_name' => harness_fixture_name('Arriving'), 'mgn_host' => '192.0.2.77',
		'mgn_site_url' => 'https://arriving-' . $sfx . '.example.invalid', 'mgn_web_root' => '/var/www/html/arriving/public_html',
		'mgn_alerts' => 'on', 'mgn_never_do' => '{"baseline":"kept"}'),
	'api_public_key' => 'pub-' . $sfx, 'api_secret_key' => $api_secret,
);
$check_one = ManagementHandover::receiver_check_one($bundle, $key_id);
check(!$check_one['refusals'] && $check_one['plan'] === 'New node', 'the check says it lands in a new row', json_encode($check_one));

$got = ManagementHandover::receive($bundle, $key_id, (int)$admin->key);
check((int)$got['node_id'] === 0, 'a new machine is answered as a new row (0)');
check(count(new MultiManagedNode(array('slug' => $slug_new))) === 0, 'no row is made before its join');
$in = ManagementHandover::open_in($slug_new);
check($in && (string)$in->get('nho_state') === NodeHandover::STATE_RECEIVED, 'it waits for a key to be vouched for');
check($in && !isset($in->bundle()['api_secret_key']) && ($in->code()['secret'] ?? '') === $api_secret,
	'its API secret waits sealed, not in the kept bundle');

$again = ManagementHandover::receive($bundle, $key_id, (int)$admin->key);
check((int)$again['node_id'] === 0 && count(new MultiNodeHandover(array('direction' => 'in', 'slug' => $slug_new))) === 1,
	'a second receive answers the same and writes nothing twice');

// ---------------------------------------------------------------------------
section('Vouching and approval');

$wrong = $join($slug_new, 'ffffffffffffffff');
$fp = substr(hash('sha256', 'fp' . $sfx), 0, 16);
check(strpos($raises(function () use ($slug_new, $fp, $key_id) {
	ManagementHandover::vouch(0, $slug_new, $fp, $key_id + 100000);
}), 'No handover') === 0, 'another live code cannot vouch for this machine');

$said = ManagementHandover::vouch(0, $slug_new, $fp, $key_id);
check(($said['state'] ?? '') === NodeHandover::STATE_VOUCHED, 'the vouch answers where it stands');
$right = $join('someone-else-' . $sfx, $fp);
ManagementHandover::advance();
check((string)(new AgentJoinRequest((int)$right->key, TRUE))->get('ajr_status') === 'pending'
	&& count(new MultiManagedNode(array('slug' => $slug_new))) === 0, 'the vouched key under another name is not approved');

$good = $join($slug_new, $fp);
ManagementHandover::advance();
$in = new NodeHandover((int)$in->key, TRUE);
$node = $in->node();
if ($node) { harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key); }
$good = new AgentJoinRequest((int)$good->key, TRUE);
check($node && (string)$node->get('mgn_agent_public_key') === (string)$good->get('ajr_public_key'),
	'the vouched key under the expected name is approved onto a new row');
check((string)$good->get('ajr_decided_by') === 'handover', 'the request says the handover decided it');
check($node && (string)$node->get('mgn_site_url') === $bundle['settings']['mgn_site_url'] && (string)$node->get('mgn_never_do') !== '',
	'its settings and its history baseline land with the join');
check($node && (int)$node->get('mgn_owner_usr_user_id') === (int)$admin->key, 'its owner is the account here with that email');
check($node && (string)$node->api_secret_key() === $api_secret, 'its API key pair lands sealed here');
$space = $node ? StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node->key) : null;
check($space && $space->base() === 'harness-handover/giver-folder-' . $sfx . '/',
	'its new backups go to the giver\'s folder in the same bucket', $space ? $space->base() : 'no space');
check((string)(new AgentJoinRequest((int)$wrong->key, TRUE))->get('ajr_status') === 'pending', 'the other key is still only pending');
ManagementHandover::advance();
$in = new NodeHandover((int)$in->key, TRUE);
check((string)$in->get('nho_state') === NodeHandover::STATE_DONE && trim((string)$in->get('nho_code_sealed')) === '',
	'the arrival is done, and keeps no secret', (string)$in->get('nho_message'));
$said = ManagementHandover::vouch(0, $slug_new, $fp, $key_id);
check(($said['state'] ?? '') === NodeHandover::STATE_DONE && empty($said['heard']) && (int)($said['node_id'] ?? 0) === (int)$node->key,
	'asked again as the new machine it was (0) after it landed, it says done and names its row');
check((ManagementHandover::vouch((int)$node->key, $slug_new, $fp, $key_id)['state'] ?? '') === NodeHandover::STATE_DONE,
	'asked by its row\'s number, the same');
check(strpos($raises(function () use ($node, $slug_new, $key_id) {
	ManagementHandover::vouch((int)$node->key, $slug_new, 'eeeeeeeeeeeeeeee', $key_id);
}), 'another key') !== false, 'a different key for a machine that joined is refused');
foreach (new MultiManagementJob(array('node_id' => (int)$node->key)) as $j) {
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
}

// ---------------------------------------------------------------------------
section('Taking back a hidden row, and what is refused');

$slug_old = 'harnessho-old-' . $sfx;
$old = $make_node($slug_old, array('mgn_notes' => 'from before', 'mgn_owner_usr_user_id' => (int)$admin->key));
$old->hide();
$watched = array('slug' => $slug_old, 'name' => 'Watched', 'kind' => 'watched', 'spaces' => array(), 'cloud' => null,
	'owner' => 'nobody-' . $sfx . '@example.invalid',
	'settings' => array('mgn_name' => harness_fixture_name('Watched'), 'mgn_host' => '192.0.2.88', 'mgn_skip_joinery_checks' => true,
		'mgn_uptime_enabled' => true, 'mgn_uptime_check_type' => 'tcp_port', 'mgn_uptime_tcp_port' => 53));
check(strpos(ManagementHandover::receiver_check_one($watched, $key_id)['plan'], 'Takes back node #' . (int)$old->key) === 0,
	'the check says it takes back the hidden row');
$back = ManagementHandover::receive($watched, $key_id, (int)$admin->key);
$old = new ManagedNode((int)$old->key, TRUE);
check((int)$back['node_id'] === (int)$old->key && !$old->get('mgn_delete_time'), 'a row watched from outside lands at once, back on the dashboard');
check((int)$old->get('mgn_uptime_tcp_port') === 53 && $old->get('mgn_skip_joinery_checks'), 'with the watched settings');
check((int)$old->get('mgn_owner_usr_user_id') === (int)$admin->key, 'an owner with no account here leaves the row\'s owner as it was');
$watched_in = NodeHandover::latest_for((int)$old->key, NodeHandover::IN);
check($watched_in && (string)$watched_in->get('nho_state') === NodeHandover::STATE_DONE && $watched_in->get('nho_reused'),
	'it is done on arrival, recorded as taken back');
$back2 = ManagementHandover::receive($watched, $key_id, (int)$admin->key);
check((int)$back2['node_id'] === (int)$old->key && count(new MultiNodeHandover(array('direction' => 'in', 'slug' => $slug_old))) === 1,
	'sent again after a lost answer, it answers the same and writes nothing twice');

$slug_taken = 'harnessho-taken-' . $sfx;
$make_node($slug_taken, array('mgn_agent_public_key' => base64_encode(random_bytes(32))));
check(strpos($raises(function () use ($slug_taken, $key_id, $admin) {
	ManagementHandover::receive(array('slug' => $slug_taken, 'kind' => 'agent', 'spaces' => array(), 'settings' => array('mgn_host' => '192.0.2.5')),
		$key_id, (int)$admin->key);
}), 'already manages') !== false, 'a name a machine with an agent holds here is refused');
$slug_wait = 'harnessho-wait-' . $sfx;
$make_node($slug_wait);
check(strpos(implode(' ', ManagementHandover::receiver_check_one(array('slug' => $slug_wait, 'kind' => 'agent'), $key_id)['refusals']),
	'waiting for its own agent') !== false, 'a live row waiting for its own agent is refused');
$slug_inst = 'harnessho-inst-' . $sfx;
$make_node($slug_inst, array('mgn_skip_joinery_checks' => true, 'mgn_install_state' => 'installing'));
check(strpos(implode(' ', ManagementHandover::receiver_check_one(array('slug' => $slug_inst, 'kind' => 'agent'), $key_id)['refusals']),
	'being installed') !== false, 'a row being installed is refused');
$nobucket = ManagementHandover::receiver_check_one(array('slug' => 'harnessho-nb-' . $sfx, 'kind' => 'agent',
	'spaces' => array($space_spec('x-' . $sfx, 'active', 'no-such-bucket-' . $sfx))), $key_id);
check($nobucket['refusals'] && strpos($nobucket['refusals'][0], 'No backup target here') === 0,
	'a node whose backups go to a bucket no target here holds is refused');
$draining = ManagementHandover::receiver_check_one(array('slug' => 'harnessho-dr-' . $sfx, 'kind' => 'agent',
	'spaces' => array($space_spec('y-' . $sfx, 'draining', 'no-such-bucket-' . $sfx))), $key_id);
check(!$draining['refusals'] && $draining['warnings'], 'older backups in such a bucket are only a warning');
check(!$raises(function () use ($key_id) {
	$c = ManagementHandover::receiver_check_one(array('slug' => 'harnessho-ow-' . $sfx, 'kind' => 'agent', 'owner' => 'x@example.invalid'), $key_id);
	if ($c['warnings']) { throw new Exception(implode(' ', $c['warnings'])); }
}), 'the check does not say whether an owner\'s email has an account here');

// ---------------------------------------------------------------------------
section('Cancelling and withdrawing an arrival');

$slug_c = 'harnessho-cancel-' . $sfx;
$cancel_node = $make_node($slug_c, array('mgn_notes' => 'untouched'));
$cancel_node->hide();
ManagementHandover::receive(array('slug' => $slug_c, 'kind' => 'agent', 'spaces' => array(), 'cloud' => null, 'owner' => '',
	'settings' => array('mgn_host' => '192.0.2.66', 'mgn_notes' => 'the giver\'s')), $key_id, (int)$admin->key);
$c_in = ManagementHandover::open_in($slug_c);
$c_fp = substr(hash('sha256', 'c' . $sfx), 0, 16);
ManagementHandover::vouch((int)$cancel_node->key, $slug_c, $c_fp, $key_id);
$c_join = $join($slug_c, $c_fp);
$cancel_node = new ManagedNode((int)$cancel_node->key, TRUE);
check($cancel_node->get('mgn_delete_time') && (string)$cancel_node->get('mgn_notes') === 'untouched',
	'a vouched arrival has not touched the hidden row');
ManagementHandover::cancel_in(new NodeHandover((int)$c_in->key, TRUE));
$cancel_node = new ManagedNode((int)$cancel_node->key, TRUE);
check($cancel_node->get('mgn_delete_time') && (string)$cancel_node->get('mgn_notes') === 'untouched', 'cancelled, the row is as it was');
check((string)(new AgentJoinRequest((int)$c_join->key, TRUE))->get('ajr_status') === AgentJoinRequest::STATUS_REJECTED,
	'and its join is refused, so the machine stays with the giver');
ManagementHandover::receive(array('slug' => $slug_c, 'kind' => 'agent', 'spaces' => array(), 'cloud' => null, 'owner' => '',
	'settings' => array('mgn_host' => '192.0.2.66')), $key_id, (int)$admin->key);
ManagementHandover::vouch((int)$cancel_node->key, $slug_c, $c_fp, $key_id);
check((string)(new AgentJoinRequest((int)$c_join->key, TRUE))->get('ajr_status') === AgentJoinRequest::STATUS_PENDING,
	'started again, the same staged key\'s refused join is reopened');
ManagementHandover::cancel_in(ManagementHandover::open_in($slug_c));

$slug_w = 'harnessho-wd-' . $sfx;
ManagementHandover::receive(array('slug' => $slug_w, 'kind' => 'agent', 'spaces' => array(), 'settings' => array('mgn_host' => '192.0.2.67')),
	$key_id, (int)$admin->key);
$w_fp = substr(hash('sha256', 'w' . $sfx), 0, 16);
$w_join = $join($slug_w, $w_fp);
$said = ManagementHandover::withdraw(0, $slug_w, $w_fp, $key_id);
check(($said['state'] ?? '') === NodeHandover::STATE_CANCELLED
	&& (string)(new AgentJoinRequest((int)$w_join->key, TRUE))->get('ajr_status') === AgentJoinRequest::STATUS_REJECTED,
	'the giver withdrawing ends the arrival and refuses the join it names');
check((ManagementHandover::vouch(0, $slug_w, $w_fp, $key_id)['state'] ?? '') === NodeHandover::STATE_CANCELLED,
	'asked after, the receiver says it was cancelled');

$slug_s = 'harnessho-stale-' . $sfx;
ManagementHandover::receive(array('slug' => $slug_s, 'kind' => 'agent', 'spaces' => array(), 'settings' => array('mgn_host' => '192.0.2.68')),
	$key_id, (int)$admin->key);
$s_in = ManagementHandover::open_in($slug_s);
NodeHandover::updateColumns((int)$s_in->key, array('nho_create_time' => gmdate('Y-m-d H:i:s', time() - 8 * 86400)));
ManagementHandover::advance();
check((string)(new NodeHandover((int)$s_in->key, TRUE))->get('nho_state') === NodeHandover::STATE_CANCELLED,
	'an arrival no giver vouched for in a week is given up');

// ---------------------------------------------------------------------------
section('A code stays good while its machines arrive, and only it acts on them');

$slug_k = 'harnessho-key-' . $sfx;
ManagementHandover::receive(array('slug' => $slug_k, 'kind' => 'agent', 'spaces' => array(), 'settings' => array('mgn_host' => '192.0.2.69')),
	$key_id, (int)$admin->key);
ApiKey::updateColumns($key_id, array('apk_expires_time' => gmdate('Y-m-d H:i:s', time() + 600)));
ManagementHandover::advance();
$key = new ApiKey($key_id, TRUE);
check(strtotime((string)$key->get('apk_expires_time') . ' UTC') > time() + 23 * 3600, 'a code with a machine still arriving is kept good');
$code2 = ManagementHandover::issue_code($admin);
$key2 = null;
foreach (new MultiApiKey(array('public_key' => explode('|', $code2)[1])) as $k) { $key2 = $k; }
harness_register_row('apk_api_keys', 'apk_api_key_id', $key2->key);
check(strpos($raises(function () use ($slug_k, $key2) {
	ManagementHandover::vouch(0, $slug_k, 'abababababababab', (int)$key2->key);
}), 'No handover') === 0, 'another code cannot act on its arrival');
$k_in = ManagementHandover::open_in($slug_k);
check(ManagementHandover::withdraw_code($key_id) === 1 && (string)(new NodeHandover((int)$k_in->key, TRUE))->get('nho_state') === NodeHandover::STATE_CANCELLED,
	'withdrawing the code ends the arrivals it sent');
check(strpos($raises(function () use ($slug_k, $key2) {
	ManagementHandover::vouch(0, $slug_k, 'abababababababab', (int)$key2->key);
}), 'No handover') === 0, 'and no other code takes them over');
$key_id = (int)$key2->key;

// ---------------------------------------------------------------------------
section('Giving');

$calls = array();
$vouch_answer = array('state' => 'vouched', 'message' => '', 'heard' => false, 'node_id' => 4242);
$fail_next_vouch = false;
$code_refused = false;
HandoverClient::$stand_in = function (string $action, array $payload) use (&$calls, &$vouch_answer, &$fail_next_vouch, &$code_refused) {
	$calls[] = array($action, $payload);
	if ($code_refused) {
		throw new HandoverCodeRefusedException('The receiving management node no longer accepts this handover code (API key has been revoked).');
	}
	if ($action === 'handover_check') {
		$out = array();
		foreach ((array)($payload['nodes'] ?? array()) as $n) { $out[$n['slug']] = array('plan' => 'New node', 'refusals' => array(), 'warnings' => array()); }
		return array('nodes' => $out);
	}
	if ($action === 'handover_receive') {
		return array('node_id' => 4242);
	}
	if ($action === 'handover_vouch') {
		if ($fail_next_vouch) {
			$fail_next_vouch = false;
			throw new Exception('timed out');
		}
		return $vouch_answer;
	}
	return array('state' => 'cancelled', 'message' => 'Withdrawn by the giver.', 'heard' => false);
};
harness_defer(function () { HandoverClient::$stand_in = null; });
$peer_url = 'https://receiver-' . $sfx . '.example.invalid';
$peer_code = $peer_url . '|public_' . str_repeat('a', 24) . '|secret_' . str_repeat('b', 48);
$agent_node = function (string $slug) use ($make_node) {
	return $make_node($slug, array('mgn_agent_public_key' => base64_encode(random_bytes(32)),
		'mgn_agent_version' => '1.142.0', 'mgn_agent_primitives' => 'check_status,move_to_plane',
		'mgn_agent_paired_time' => gmdate('Y-m-d H:i:s', time() - 3600), 'mgn_web_root' => '/var/www/html/give/public_html'));
};
$complete_move = function (NodeHandover $out, string $fp) use ($peer_url) {
	$job = new ManagementJob((int)$out->get('nho_mjb_management_job_id'), TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$job->set('mjb_status', 'completed');
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->set('mjb_result', json_encode(array('management_node' => $peer_url, 'fingerprint' => $fp, 'status' => 'pending')));
	$job->save();
};
$reload = function (NodeHandover $r) { return new NodeHandover((int)$r->key, TRUE); };

$giver = $agent_node('harnessho-give-' . $sfx);
$gspace = StorageSpace::open($target, StorageSpace::OWNER_NODE, (int)$giver->key, 'give-' . $sfx);
$outsider = $make_node('harnessho-watch-' . $sfx, array('mgn_skip_joinery_checks' => true, 'mgn_uptime_enabled' => true));
$wordless = $make_node('harnessho-old-agent-' . $sfx, array('mgn_agent_public_key' => base64_encode(random_bytes(32)),
	'mgn_agent_version' => '1.142.0', 'mgn_agent_primitives' => 'check_status'));
$bare = $make_node('harnessho-bare-' . $sfx);

check((bool)array_filter(ManagementHandover::giver_refusals($wordless), function ($w) { return strpos($w, 'cannot move itself') !== false; }),
	'an agent without the move word is refused');
check((bool)array_filter(ManagementHandover::giver_refusals($bare), function ($w) { return strpos($w, 'no agent') !== false; }),
	'a node with no agent that is not watched from outside is refused');
check(!ManagementHandover::giver_refusals($giver) && !ManagementHandover::giver_refusals($outsider), 'the agent node and the watched row may go');

$started = ManagementHandover::start($peer_code, array((int)$giver->key, (int)$outsider->key, (int)$bare->key), (int)$admin->key);
check(count($started['started']) === 2 && count($started['left']) === 1, 'two start; the refused one is named and left',
	json_encode($started));
$register_handovers();
$out = NodeHandover::open_for((int)$giver->key, NodeHandover::OUT);
check($out && $out->code() !== null && $out->code()['public'] === 'public_' . str_repeat('a', 24), 'the code is kept sealed on the row');

ManagementHandover::advance();
$out = $reload($out);
$received = array_values(array_filter($calls, function ($c) { return $c[0] === 'handover_receive'; }));
check(count($received) === 2, 'both machines were sent');
$sent = array();
foreach ($received as $r) { $sent[$r[1]['bundle']['slug']] = $r[1]['bundle']; }
$gb = $sent['harnessho-give-' . $sfx] ?? array();
check(($gb['kind'] ?? '') === 'agent' && ($gb['spaces'][0]['folder'] ?? '') === 'give-' . $sfx
	&& ($gb['spaces'][0]['state'] ?? '') === 'active', 'the agent node\'s bundle names its backup folder', json_encode($gb['spaces'] ?? null));
check(!isset($gb['settings']['mgn_agent_public_key']), 'no agent key travels');
check((string)$out->get('nho_state') === NodeHandover::STATE_MOVE && (int)$out->get('nho_peer_node_id') === 4242,
	'the agent node is received there and waits to move', (string)$out->get('nho_message'));
$w_out = NodeHandover::latest_for((int)$outsider->key, NodeHandover::OUT);
$outsider = new ManagedNode((int)$outsider->key, TRUE);
check($w_out && (string)$w_out->get('nho_state') === NodeHandover::STATE_DONE && !$outsider->get('mgn_enabled')
	&& !$outsider->get('mgn_uptime_enabled'), 'the watched row goes in one step and stops being watched here');
check($w_out && trim((string)$w_out->get('nho_code_sealed')) === '', 'an ended row keeps no code');

ManagementHandover::advance();
$out = $reload($out);
$job = new ManagementJob((int)$out->get('nho_mjb_management_job_id'), TRUE);
check($job->key && (string)$job->get('mjb_job_type') === 'move_to_plane' && (string)$out->get('nho_state') === NodeHandover::STATE_MOVING,
	'the machine is asked to move');

$gfp = substr(hash('sha256', 'give' . $sfx), 0, 16);
$complete_move($out, $gfp);
$fail_next_vouch = true;
ManagementHandover::advance();
check((string)$reload($out)->get('nho_state') === NodeHandover::STATE_MOVING, 'a vouch whose answer is lost leaves it to try again');
ManagementHandover::advance();
$out = $reload($out);
$vouches = array_values(array_filter($calls, function ($c) { return $c[0] === 'handover_vouch'; }));
check(count($vouches) === 2 && $vouches[1][1]['fingerprint'] === $gfp && (int)$vouches[1][1]['node_id'] === 4242,
	'and vouches again for the same key');
check((string)$out->get('nho_state') === NodeHandover::STATE_VOUCHED, 'then it waits for the goodbye');

ManagementHandover::advance();
check((string)$reload($out)->get('nho_state') === NodeHandover::STATE_VOUCHED, 'nothing changes before the goodbye');

$giver = new ManagedNode((int)$giver->key, TRUE);
AgentChannelEndpoint::recordLeave($giver);
ManagementHandover::advance();
check((string)$reload($out)->get('nho_state') === NodeHandover::STATE_FAILED && (new ManagedNode((int)$giver->key, TRUE))->get('mgn_enabled'),
	'a goodbye while the receiver says nothing joined is not let go of (a plain leave)', (string)$reload($out)->get('nho_message'));
$out = $reload($out);
$out->set('nho_state', NodeHandover::STATE_VOUCHED);
$out->set_code(ManagementHandover::parse_code($peer_code));
$out->save();
$vouch_answer = array('state' => 'done', 'message' => 'Arrived.', 'heard' => true, 'node_id' => 4242);
ManagementHandover::advance();
$out = $reload($out);
$giver = new ManagedNode((int)$giver->key, TRUE);
$gspace = new StorageSpace((int)$gspace->key, TRUE);
check((string)$out->get('nho_state') === NodeHandover::STATE_DONE, 'after the goodbye the handover is done', (string)$out->get('nho_message'));
check(!$giver->get('mgn_enabled') && !$giver->get('mgn_delete_time'), 'the node is disabled here and its row stays, with its history');
check($gspace->is_draining(), 'nothing here writes to its backup folder again');
check(strpos((string)$giver->get('mgn_notes'), 'Handed over to ' . $peer_url) !== false
	&& strpos((string)$giver->get('mgn_notes'), 'Stored Backups') !== false, 'its notes say where it went, and not to delete its folders here');

// The rest each take one machine to "vouched" first.
$to_vouched = function (string $slug) use ($agent_node, $peer_code, $admin, $complete_move, $reload, $register_handovers) {
	$n = $agent_node($slug);
	ManagementHandover::start($peer_code, array((int)$n->key), (int)$admin->key);
	$register_handovers();
	$o = NodeHandover::open_for((int)$n->key, NodeHandover::OUT);
	ManagementHandover::advance_out($o);
	ManagementHandover::advance_out($o = $reload($o));
	$complete_move($o = $reload($o), substr(hash('sha256', $slug), 0, 16));
	ManagementHandover::advance_out($o);
	return array($n, $reload($o));
};

$vouch_answer = array('state' => 'vouched', 'message' => '', 'heard' => false, 'node_id' => 4242);
list($n2, $o2) = $to_vouched('harnessho-lost-' . $sfx);
check((string)$o2->get('nho_state') === NodeHandover::STATE_VOUCHED, 'a second machine reaches vouched');
$vouch_answer = array('state' => 'done', 'message' => 'Arrived.', 'heard' => false, 'node_id' => 4343);
ManagementHandover::advance_out($o2);
check((int)$reload($o2)->get('nho_peer_node_id') === 4343, 'the receiver\'s row number, once it has one, is kept');
check((string)$reload($o2)->get('nho_state') === NodeHandover::STATE_VOUCHED, 'joined there but not heard from: still waiting');
$vouch_answer['heard'] = true;
ManagementHandover::advance_out($reload($o2));
$n2 = new ManagedNode((int)$n2->key, TRUE);
check((string)$reload($o2)->get('nho_state') === NodeHandover::STATE_DONE && !$n2->get('mgn_enabled') && !ManagementHandover::has_agent($n2),
	'checking in there with no goodbye here: forgotten and let go');

list($n3, $o3) = $to_vouched('harnessho-refused-' . $sfx);
$vouch_answer = array('state' => 'cancelled', 'message' => 'Cancelled here.', 'heard' => false, 'node_id' => 0);
ManagementHandover::advance_out($o3);
$n3 = new ManagedNode((int)$n3->key, TRUE);
check((string)$reload($o3)->get('nho_state') === NodeHandover::STATE_CANCELLED && $n3->get('mgn_enabled') && ManagementHandover::has_agent($n3),
	'cancelled on the receiver after the vouch: ended here, the machine stays');

$vouch_answer = array('state' => 'vouched', 'message' => '', 'heard' => false, 'node_id' => 4242);
list($n4, $o4) = $to_vouched('harnessho-elsewhere-' . $sfx);
$n4->set('mgn_agent_public_key', null);
$n4->set('mgn_agent_left_time', gmdate('Y-m-d H:i:s'));
$n4->set('mgn_agent_left_to', null);
$n4->save();
ManagementHandover::advance_out($o4);
$n4 = new ManagedNode((int)$n4->key, TRUE);
check((string)$reload($o4)->get('nho_state') === NodeHandover::STATE_FAILED && $n4->get('mgn_enabled'),
	'an agent that left without joining the receiver is not let go of', (string)$reload($o4)->get('nho_message'));

$n6 = $agent_node('harnessho-revoked-' . $sfx);
ManagementHandover::start($peer_code, array((int)$n6->key), (int)$admin->key);
$register_handovers();
$o6 = NodeHandover::open_for((int)$n6->key, NodeHandover::OUT);
$code_refused = true;
ManagementHandover::advance_out($o6);
$code_refused = false;
$n6 = new ManagedNode((int)$n6->key, TRUE);
check((string)$reload($o6)->get('nho_state') === NodeHandover::STATE_FAILED && $n6->get('mgn_enabled')
	&& strpos((string)$reload($o6)->get('nho_message'), 'new code') !== false,
	'a code the receiver withdrew ends the row, the machine staying, instead of retrying for ever');

list($n5, $o5) = $to_vouched('harnessho-giver-cancel-' . $sfx);
$before = count(array_filter($calls, function ($c) { return $c[0] === 'handover_withdraw'; }));
ManagementHandover::cancel_out($o5);
check((string)$reload($o5)->get('nho_state') === NodeHandover::STATE_CANCELLED
	&& count(array_filter($calls, function ($c) { return $c[0] === 'handover_withdraw'; })) === $before + 1,
	'the giver can cancel after vouching; the receiver is told');

section('The management node\'s own machine goes last; a row watching its address is not it');

$own_url = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
$waits_for = new ReflectionMethod('ManagementHandover', 'waits_for');
$self_watch = $make_node('harnessho-self-watch-' . $sfx, array('mgn_skip_joinery_checks' => true, 'mgn_uptime_enabled' => true,
	'mgn_site_url' => $own_url));
$self_agent = $agent_node('harnessho-self-agent-' . $sfx);
$self_agent->set('mgn_site_url', $own_url);
$self_agent->save();
$self_agent = new ManagedNode((int)$self_agent->key, TRUE);
$other = $agent_node('harnessho-other-' . $sfx);
ManagementHandover::start($peer_code, array((int)$other->key), (int)$admin->key);
$register_handovers();
$row_watch = new NodeHandover(NULL);
$row_agent = new NodeHandover(NULL);
check($waits_for->invoke(null, $row_watch, $self_watch) === '',
	'a row only watching this management node\'s address is not held back as its own machine');
check(strpos((string)$waits_for->invoke(null, $row_agent, $self_agent), 'goes last') !== false,
	'the machine whose agent is this management node waits while another machine is leaving');
$o_other = NodeHandover::open_for((int)$other->key, NodeHandover::OUT);
if ($o_other) {
	ManagementHandover::cancel_out($o_other);
}

section('The check names each kind of machine');

$left = $make_node('harnessho-left-' . $sfx, array('mgn_agent_left_time' => gmdate('Y-m-d H:i:s'), 'mgn_agent_left_to' => $peer_url));
$fresh = $agent_node('harnessho-fresh-' . $sfx);
check(ManagementHandover::kind_label($fresh) === 'Agent' && ManagementHandover::kind_label($outsider) === 'Watched from outside'
	&& ManagementHandover::kind_label($bare) === 'No agent' && ManagementHandover::kind_label($left) === 'Agent (moved away)',
	'an agent, a watched row, a row with neither and a machine whose agent left are each named as such',
	ManagementHandover::kind_label($left) . ' / ' . ManagementHandover::kind_label($bare));

section('A join filed for an arrival that already ended is refused');

$ended_in = function (string $slug, string $state) {
	$r = new NodeHandover(NULL);
	$r->set('nho_direction', NodeHandover::IN);
	$r->set('nho_slug', $slug);
	$r->set('nho_state', $state);
	$r->set('nho_create_time', gmdate('Y-m-d H:i:s', time() - 600));
	$r->set('nho_done_time', gmdate('Y-m-d H:i:s', time() - 60));
	$r->save();
	harness_register_row('nho_node_handovers', 'nho_node_handover_id', $r->key);
	return $r;
};
$stray_slug = 'harnessho-stray-' . $sfx;
$ended_in($stray_slug, NodeHandover::STATE_CANCELLED);
$stray = $join($stray_slug, substr(hash('sha256', 'stray' . $sfx), 0, 16));
$bystander = $join('harnessho-bystander-' . $sfx, substr(hash('sha256', 'by' . $sfx), 0, 16));
ManagementHandover::refuse_stray_joins();
check((string)(new AgentJoinRequest((int)$stray->key, TRUE))->get('ajr_status') === AgentJoinRequest::STATUS_REJECTED,
	'a pending join under a cancelled arrival\'s name, filed since it was received, is refused');
check((string)(new AgentJoinRequest((int)$bystander->key, TRUE))->get('ajr_status') === AgentJoinRequest::STATUS_PENDING,
	'a join under another name is left alone');

$failed_slug = 'harnessho-stray-failed-' . $sfx;
$ended_in($failed_slug, NodeHandover::STATE_FAILED);
$open_again = new NodeHandover(NULL);
$open_again->set('nho_direction', NodeHandover::IN);
$open_again->set('nho_slug', $failed_slug);
$open_again->set('nho_state', NodeHandover::STATE_RECEIVED);
$open_again->save();
harness_register_row('nho_node_handovers', 'nho_node_handover_id', $open_again->key);
$wanted = $join($failed_slug, substr(hash('sha256', 'again' . $sfx), 0, 16));
ManagementHandover::refuse_stray_joins();
check((string)(new AgentJoinRequest((int)$wanted->key, TRUE))->get('ajr_status') === AgentJoinRequest::STATUS_PENDING,
	'while another arrival of that name is open, its join is left for that arrival');

// ---------------------------------------------------------------------------
section('A host record leaves with the last node on it');

$eh_addr = '192.0.2.' . random_int(10, 250);
$eh_box = $make_node('harnesstest-ehbox-' . bin2hex(random_bytes(3)), array('mgn_host' => $eh_addr));
$eh_host = new ManagedHost(NULL);
$eh_host->set('mgh_slug', 'harnesstest-eh-' . bin2hex(random_bytes(3)));
$eh_host->set('mgh_name', harness_fixture_name('emptied host'));
$eh_host->set('mgh_host', $eh_addr);
$eh_host->set('mgh_mgn_managed_node_id', $eh_box->key);
$eh_host->prepare();
$eh_host->save();
$eh_host->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $eh_host->key);
$eh_box->set('mgn_mgh_managed_host_id', $eh_host->key);
$eh_box->save();
$eh_site = $make_node('harnesstest-ehsite-' . bin2hex(random_bytes(3)), array('mgn_host' => $eh_addr,
	'mgn_container_name' => 'ehsite', 'mgn_mgh_managed_host_id' => $eh_host->key));

ManagementHandover::let_go($eh_site, 'https://receiver.example');
check(!(new ManagedHost((int)$eh_host->key, TRUE))->get('mgh_delete_time'),
	'with its own machine still here, the host record stays when a site on it is let go');
ManagementHandover::let_go(new ManagedNode((int)$eh_box->key, TRUE), 'https://receiver.example');
check((bool)(new ManagedHost((int)$eh_host->key, TRUE))->get('mgh_delete_time'),
	'once its machine and every site on it are let go, the host record is removed: no empty, unpaired host is left');
check(!(new ManagedNode((int)$eh_box->key, TRUE))->get('mgn_delete_time') && !(new ManagedNode((int)$eh_site->key, TRUE))->get('mgn_delete_time'),
	'and the nodes\' rows stay, with their history');

// A host emptied by a handover that finished before let_go() removed hosts.
$lh_addr = '192.0.2.' . random_int(10, 250);
$lh_site = $make_node('harnesstest-lhsite-' . bin2hex(random_bytes(3)), array('mgn_host' => $lh_addr, 'mgn_container_name' => 'lhsite'));
$lh_host = new ManagedHost(NULL);
$lh_host->set('mgh_slug', 'harnesstest-lh-' . bin2hex(random_bytes(3)));
$lh_host->set('mgh_name', harness_fixture_name('leftover host'));
$lh_host->set('mgh_host', $lh_addr);
$lh_host->prepare();
$lh_host->save();
$lh_host->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $lh_host->key);
$lh_site->set('mgn_mgh_managed_host_id', $lh_host->key);
$lh_site->set('mgn_enabled', false);
$lh_site->save();
ManagementHandover::retire_handed_over_hosts();
check(!(new ManagedHost((int)$lh_host->key, TRUE))->get('mgh_delete_time'),
	'a host whose only site is merely disabled, never handed over, is left alone');
$lh_row = new NodeHandover(NULL);
$lh_row->set('nho_direction', NodeHandover::OUT);
$lh_row->set('nho_mgn_managed_node_id', $lh_site->key);
$lh_row->set('nho_slug', (string)$lh_site->get('mgn_slug'));
$lh_row->set('nho_state', NodeHandover::STATE_DONE);
$lh_row->save();
harness_register_row('nho_node_handovers', 'nho_node_handover_id', $lh_row->key);
ManagementHandover::retire_handed_over_hosts();
check((bool)(new ManagedHost((int)$lh_host->key, TRUE))->get('mgh_delete_time'),
	'a host left empty by an earlier handover is removed by Advance Management Handovers');

// Removed, not handed over: a host's own machine is named by the host record
// and is not always placed on it. Removing it last still takes the record.
$rh_addr = '192.0.2.' . random_int(10, 250);
$rh_box = $make_node('harnesstest-rhbox-' . bin2hex(random_bytes(3)), array('mgn_host' => $rh_addr));
$rh_host = new ManagedHost(NULL);
$rh_host->set('mgh_slug', 'harnesstest-rh-' . bin2hex(random_bytes(3)));
$rh_host->set('mgh_name', harness_fixture_name('removed host'));
$rh_host->set('mgh_host', $rh_addr);
$rh_host->set('mgh_mgn_managed_node_id', $rh_box->key);
$rh_host->prepare();
$rh_host->save();
$rh_host->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $rh_host->key);
$rh_site = $make_node('harnesstest-rhsite-' . bin2hex(random_bytes(3)), array('mgn_host' => $rh_addr,
	'mgn_container_name' => 'rhsite', 'mgn_mgh_managed_host_id' => $rh_host->key));
$rh_site->soft_delete();
check(!(new ManagedHost((int)$rh_host->key, TRUE))->get('mgh_delete_time'), 'removing the last site leaves a host whose own machine is still here');
$rh_box = new ManagedNode((int)$rh_box->key, TRUE);
check((int)$rh_box->get('mgn_mgh_managed_host_id') === 0, '(the machine is named by the host record, not placed on it)');
$rh_box->soft_delete();
check((bool)(new ManagedHost((int)$rh_host->key, TRUE))->get('mgh_delete_time'),
	'removing that machine then removes the emptied host record, though it was never placed on it');

harness_finish();
