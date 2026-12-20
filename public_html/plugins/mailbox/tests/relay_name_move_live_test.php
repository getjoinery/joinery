<?php
/** @joinery-test
 * name: relay_name_move_live
 * tier: live
 * env: dev-only
 * needs: [test-cloud]
 * timeout: 5400
 * covers: [includes/server_rollout/ServerRolloutRunner.php, data/server_rollouts_class.php, plugins/mailbox/includes/RelayRolloutPayload.php, plugins/mailbox/logic/admin_mailbox_server_logic.php, plugins/mailbox/includes/relay_section.php]
 */
/**
 * A relay updated by moving its name, for real (specs/server_rollouts.md D3a,
 * path 3): a new server, the mail hostname published at it from the Relay
 * section's publish box, the old server kept until the name has moved and it
 * is empty, then deleted.
 *
 * No provider the platform drives lacks both a re-image and an address swap,
 * so the test makes its servers at Hetzner through a driver that offers
 * neither (tests/lib/name_move_only_driver.php). That driver exists only in
 * this process, so the scheduled tasks are held for the whole run and this
 * process moves the run itself; the born report still arrives through the
 * site's own endpoint.
 *
 *   1. A relay is created from the Relay section's own action, on a 1 GB
 *      server, named in the Cloudflare test zone (joinerytest2.com); the name
 *      is pointed at it as its owner would.
 *   2. Updated from the section's own action: the run takes the name-move
 *      path, builds a second server, and waits on the name.
 *   3. The page's publish box offers the change, and its Apply (the page's own
 *      logic, posted as the browser posts it) publishes it.
 *   4. The run sees the name move, waits out the record's time to live,
 *      collects the old server, deletes it, and is done.
 *
 * Both servers, the relay, its node card and the zone's records are removed
 * whatever happened, and the site's receive mode is put back.
 *
 * Run (on dev): php tests/run.php live --only=plugins/mailbox/tests/relay_name_move_live_test.php
 *      NAME_MOVE_LIVE_BY_HAND=1 waits up to 30 minutes for someone to press Apply in the
 *      browser instead (Server tab, Relay section), then carries on.
 * Do not open the Server tab before the run waits on the name: a page view
 * moves a booting run, and the web process has no driver for this provider.
 *
 * Needs, in the runner's home: ~/.config/joinery-test/hetzner_test_token and
 * ~/.config/joinery-test/cloudflare_test_token. Without either nothing is made.
 *
 * @version 1.1 - one pass after the run reaches handing_over before its line is read: the pass writes it
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/lib/name_move_only_driver.php');
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_admin.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/admin_mailbox_server_logic.php'));

const NM_PROVIDER = 'hetzner_name_move';
const NM_BASE = '/plugins/mailbox/admin/admin_mailbox_server';

$say = function ($m) { echo '    ' . $m . "\n"; };

section('What the run needs');

$home = rtrim((string)(getenv('HOME') ?: '/home/user1'), '/');
$hetzner_token = trim((string)@file_get_contents($home . '/.config/joinery-test/hetzner_test_token'));
if ($hetzner_token === '' || !is_readable(SiteCopyLiveRun::token_path())) {
	harness_skip('a relay updated by name move', 'no Hetzner or Cloudflare test token in ' . $home . '/.config/joinery-test: nothing made');
	harness_finish();
}
$cf_token = trim((string)file_get_contents(SiteCopyLiveRun::token_path()));
$live = new MultiMailboxRelay(array('deleted' => false));
check(count($live) === 0, 'no relay on this site: a deployment has one, and the test makes its own', count($live) . ' relay(s)');
check(admin_mailbox_relay_live_run() === null, 'no relay run under way');
$uid = (int)DbConnector::get_instance()->get_db_link()->query("SELECT usr_user_id FROM usr_users WHERE usr_permission >= 10
	AND usr_delete_time IS NULL ORDER BY usr_user_id LIMIT 1")->fetchColumn();
check($uid > 0, 'a superadmin to press the Relay section\'s buttons as (user ' . $uid . ')');
check(harness_hold_task_passes(), 'the scheduled tasks are held: only this process has the name-move driver');
if (!empty($GLOBALS['__harness']['failed'])) {
	harness_finish();
}

$need_mb = (new RelayRolloutPayload())->minimumMemoryMb();
ComputeDriverRegistry::$factories[NM_PROVIDER] = function (string $token) use ($need_mb) {
	return new NameMoveOnlyDriver(new HetznerComputeDriver($token), $need_mb);
};
$hetzner = new HetznerComputeDriver($hetzner_token);
$session = SessionControl::get_instance();
$session->store_session_variables(new User($uid, TRUE));
$host = 'relay-nm-' . bin2hex(random_bytes(3)) . '.' . SiteCopyLiveRun::ZONE;
$receive_mode = (string)Globalvars::get_instance()->get_setting('mailbox_receive_mode');
$say('mail hostname ' . $host);

// Everything made, removed whatever happens.
$made = array('servers' => array(), 'runs' => array());
harness_defer(function () use (&$made, $hetzner, $host, $session, $receive_mode, $say) {
	foreach ($made['runs'] as $id) {
		try {
			$run = new ServerRollout($id, TRUE);
			$run->failIfLive('Ended by the test\'s teardown.');
			$run->eraseCredentials();
			foreach (array((string)$run->get('sro_instance_id'), $run->replaced()['instance_id']) as $sid) {
				if ($sid !== '') { $made['servers'][$sid] = true; }
			}
		} catch (\Throwable $e) {
			$say('teardown: run ' . $id . ': ' . $e->getMessage());
		}
	}
	foreach (array_keys($made['servers']) as $sid) {
		try {
			$hetzner->deleteInstance((string)$sid);
			$say('teardown: deleted server ' . $sid);
		} catch (\Throwable $e) {
			if (intval($e->getCode()) !== 404) { $say('teardown: server ' . $sid . ' NOT deleted: ' . $e->getMessage()); }
		}
	}
	$_SERVER['REQUEST_METHOD'] = 'POST';
	foreach (new MultiMailboxRelay(array('deleted' => false)) as $relay) {
		if (strtolower((string)$relay->get('mrl_mx_hostname')) !== $host) { continue; }
		admin_mailbox_relay_tenant_actions(array('action' => 'disable', 'mrl_mailbox_relay_id' => $relay->key), $session, NM_BASE);
		admin_mailbox_relay_tenant_actions(array('action' => 'delete', 'mrl_mailbox_relay_id' => $relay->key), $session, NM_BASE);
		$say('teardown: removed relay #' . $relay->key);
	}
	unset($_SERVER['REQUEST_METHOD']);
	if ((string)Globalvars::get_instance()->get_setting('mailbox_receive_mode') !== $receive_mode) {
		Setting::put('mailbox_receive_mode', $receive_mode);
	}
	try {
		$say('teardown: removed ' . SiteCopyLiveRun::delete_records($host) . ' record(s) of ' . $host);
	} catch (\Throwable $e) {
		$say('teardown: records of ' . $host . ' NOT removed: ' . $e->getMessage());
	}
});

/** Post one of the Relay section's actions as the page does. */
$post_action = function (array $input) use ($session) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	try {
		return admin_mailbox_relay_tenant_actions($input, $session, NM_BASE);
	} finally {
		unset($_SERVER['REQUEST_METHOD']);
	}
};

/**
 * Move the run until it reaches one of $want or ends, a pass every 15 s.
 * $each runs after every pass with the fresh run. Returns the last status.
 */
$drive = function (int $id, array $want, int $seconds, ?callable $each = null) use (&$made, $say): string {
	$runner = new ServerRolloutRunner();
	$deadline = time() + $seconds;
	$last = '';
	do {
		$run = new ServerRollout($id, TRUE);
		$status = (string)$run->get('sro_status');
		if (in_array($status, $want, true) || in_array($status, array('done', 'failed'), true)) {
			return $status;
		}
		$line = $runner->advance($run);
		$run = new ServerRollout($id, TRUE);
		foreach (array((string)$run->get('sro_instance_id'), $run->replaced()['instance_id']) as $sid) {
			if ($sid !== '') { $made['servers'][$sid] = true; }
		}
		if ($line !== $last) {
			$say(gmdate('H:i:s') . ' run ' . $id . ' ' . (string)$run->get('sro_status') . ': ' . $line);
			$last = $line;
		}
		if ($each) { $each($run); }
		sleep(15);
	} while (time() < $deadline);
	return (string)(new ServerRollout($id, TRUE))->get('sro_status');
};

section('A relay on a server at a provider that can only move the name');

$post_action(array('action' => 'relay_cloud_begin', 'cloud_mail_hostname' => $host, 'cloud_provider' => NM_PROVIDER,
	'grant' => 'token', 'cloud_token' => $hetzner_token));
$create = admin_mailbox_relay_live_run();
check($create !== null && (string)$create->get('sro_provider') === NM_PROVIDER && (string)$create->get('sro_status') === 'ready',
	'the Relay section\'s create opened a run with the token', $create ? (string)$create->get('sro_status') : 'no run');
if ($create === null) {
	harness_finish();
}
$made['runs'][] = intval($create->key);
// Its owner points the name at the server once it has an address.
$named = false;
$status = $drive(intval($create->key), array(), 1800, function (ServerRollout $run) use (&$named, $host, $say) {
	$ip = trim((string)$run->get('sro_instance_ip'));
	if (!$named && $ip !== '') {
		SiteCopyLiveRun::put_record($host, 'A', $ip, false);
		$say('pointed ' . $host . ' at ' . $ip);
		$named = true;
	}
});
$create = new ServerRollout(intval($create->key), TRUE);
check($status === 'done', 'the relay was born on its server', $status . ' ' . (string)$create->get('sro_error'));
$first = array('id' => (string)$create->get('sro_instance_id'), 'ip' => (string)$create->get('sro_instance_ip'));
$relay = null;
foreach (new MultiMailboxRelay(array('deleted' => false)) as $r) {
	if (strtolower((string)$r->get('mrl_mx_hostname')) === $host) { $relay = $r; }
}
check($relay !== null && (string)$relay->get('mrl_public_ip') === $first['ip'], 'its relay row holds the server\'s address',
	$relay ? (string)$relay->get('mrl_public_ip') : 'no row');
if ($relay === null || $status !== 'done') {
	harness_finish();
}

section('Updated: a new server, and the run waits on the name');

$post_action(array('action' => 'relay_upgrade', 'mrl_mailbox_relay_id' => $relay->key, 'shared_ack' => 1,
	'grant' => 'token', 'cloud_token' => $hetzner_token));
$update = admin_mailbox_relay_live_run();
check($update !== null && $update->isUpgrade() && (string)$update->get('sro_status') === 'ready',
	'the Relay section\'s update opened a run with the token', $update ? (string)$update->get('sro_status') : 'no run');
if ($update === null) {
	harness_finish();
}
$made['runs'][] = intval($update->key);
$status = $drive(intval($update->key), array('handing_over'), 1800);
if ($status === 'handing_over') {
	// The born report moves the run here; the line saying what it waits for
	// is written by the next pass, which asks the payload's handOver().
	(new ServerRolloutRunner())->advance(new ServerRollout(intval($update->key), TRUE));
}
$update = new ServerRollout(intval($update->key), TRUE);
check((string)$update->get('sro_update_path') === 'rename', 'the run took the name-move path', (string)$update->get('sro_update_path'));
check($status === 'handing_over', 'the new server was born and the run waits on the name', $status . ' ' . (string)$update->get('sro_error'));
$second = array('id' => (string)$update->get('sro_instance_id'), 'ip' => (string)$update->get('sro_instance_ip'));
check($second['id'] !== '' && $second['id'] !== $first['id'] && $update->replaced()['instance_id'] === $first['id'],
	'a second server, the first one kept as the one replaced', json_encode(array($first['id'], $second['id'])));
check(strpos((string)$update->get('sro_error'), 'Point ' . $host) === 0, 'the section says which record to change',
	(string)$update->get('sro_error'));
$relay = new MailboxRelay(intval($relay->key), TRUE);
check((string)$relay->get('mrl_public_ip') === $second['ip'] && (string)$relay->get('mrl_drain_public_ip') === $first['ip'],
	'the relay runs on the new server and the old one is its drain source',
	(string)$relay->get('mrl_public_ip') . ' / ' . (string)$relay->get('mrl_drain_public_ip'));
if ($status !== 'handing_over') {
	harness_finish();
}

section('The publish box offers the change, and its Apply publishes it');

$page = admin_mailbox_server_logic(array('dns_show' => '1'));
$box = $page->data['relay_section']['relay_name_box'] ?? null;
check(is_array($box) && ($box['provider_key'] ?? '') === 'cloudflare' && ($box['state'] ?? '') === DnsPublishBox::STATE_DIFF,
	'the Server tab builds the box on the zone\'s own host, open on the difference',
	is_array($box) ? ($box['provider_key'] . ' ' . $box['state']) : 'no box');
$a_row = null;
foreach ((array)($box['rows'] ?? array()) as $row) {
	if ($row['record']->type === 'A' && $row['record']->name === $host) { $a_row = $row; }
}
check($a_row !== null && $a_row['record']->value === $second['ip'] && $a_row['outcome'] !== DnsReconciler::MATCHES,
	'its A row points the name at the new server, not yet published', $a_row ? ($a_row['record']->value . ' ' . $a_row['outcome']) : 'no row');

if (getenv('NAME_MOVE_LIVE_BY_HAND')) {
	$say('waiting up to 30 minutes for Apply in the browser: ' . NM_BASE . '#relay-section');
	$deadline = time() + 1800;
	do {
		sleep(20);
		$found = array();
		try { $found = DnsResolver::getA($host); } catch (\Throwable $e) {}
	} while (!in_array($second['ip'], $found, true) && time() < $deadline);
	check(in_array($second['ip'], $found, true), 'the name was published at the new server from the browser', implode(', ', $found));
} else {
	$keys = array_column((array)$box['rows'], 'key');
	$_SERVER['REQUEST_METHOD'] = 'POST';
	try {
		$applied = admin_mailbox_server_logic(array('dns_action' => 'dns_apply', 'dns_provider' => 'cloudflare',
			'dns_cred_api_token' => $cf_token, 'dns_adopt' => $keys, 'dns_cutover' => $keys, 'dns_remove' => $keys));
	} finally {
		unset($_SERVER['REQUEST_METHOD']);
	}
	check($applied->redirect !== null && strpos((string)$applied->redirect, NM_BASE) === 0,
		'Apply returns to the Relay section', (string)$applied->redirect);
	$records = SiteCopyLiveRun::records($host);
	$a = array_values(array_filter($records, function ($r) { return $r['type'] === 'A'; }));
	check(count($a) === 1 && $a[0]['content'] === $second['ip'], 'the zone holds the name at the new server only',
		json_encode(array_column($records, 'content')));
}

section('The old server goes once the name has moved and it is empty');

$status = $drive(intval($update->key), array(), 1800);
$update = new ServerRollout(intval($update->key), TRUE);
check($status === 'done', 'the update is done', $status . ' ' . (string)$update->get('sro_error'));
check((string)$update->get('sro_error') === '', 'nothing was left at the provider', (string)$update->get('sro_error'));
$gone = false;
try {
	$hetzner->getInstance($first['id']);
} catch (CloudComputeException $e) {
	$gone = intval($e->getCode()) === 404;
}
check($gone, 'the old server ' . $first['id'] . ' is deleted at the provider');
$relay = new MailboxRelay(intval($relay->key), TRUE);
check((string)$relay->get('mrl_public_ip') === $second['ip'] && (string)$relay->get('mrl_drain_public_ip') === '',
	'the relay is on the new server and collects from nothing else',
	(string)$relay->get('mrl_public_ip') . ' / ' . (string)$relay->get('mrl_drain_public_ip'));
$page = admin_mailbox_server_logic(array());
check(empty($page->data['relay_section']['relay_name_box']), 'the box is gone from the Server tab once the run is done');

harness_finish();
