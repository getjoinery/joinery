<?php
/** @joinery-test
 * name: relay_birth
 * tier: db
 * env: any
 * needs: []
 * timeout: 180
 *
 * The birth of a relay through the server rollout channel
 * (specs/relay_without_a_shell.md § Birth; specs/server_rollouts.md WP2): a
 * relay born from user-data fetches its bundle and posts a signed birth
 * report, and the plane believes neither on the token alone.
 *
 *   bundle  only a live run's live token gets the run's own copy, and only by
 *           naming the hash the plane put in the user-data
 *           (ServerRolloutEndpoint::processFile)
 *   born    refused when the report names a different address than the
 *           provider gave, when it arrives from elsewhere (the endpoint), when
 *           its signature does not verify or its fingerprint is not its key's
 *           (RelayRolloutPayload::verifyReport), or when the token is spent;
 *           accepted only after a pinned ping to the provider's address
 *           answers - then the row carries the pin and names its run, the map
 *           is on the relay, mail is received through it whatever an earlier
 *           Disable stored, the run is done and its credentials are erased
 *
 * The report is signed by the real relay binary's own birth-report verb, so
 * the test never holds a relay key; the run row is a fixture removed at
 * teardown, and so is the relay row the birth creates.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
// The core Advance server rollouts task runs every minute and would move (or
// fail, for a payload it does not know) this suite's live runs: hold its passes.
harness_hold_task_passes();
require_once(__DIR__ . '/lib/relay_ping_probe.php');

// Sign with a key of this run's own, never the deployment's: a test must not
// mint the real one as a side effect, nor need to open it (a database restored
// on another machine cannot).
RelayClientIdentity::useThrowawayForTests(RelayClientIdentity::KIND_CLIENT);
RelayClientIdentity::useThrowawayForTests(RelayClientIdentity::KIND_OPERATOR);
harness_defer(function () { RelayClientIdentity::resetForTests(); });

$binary = RelayPingProbe::binary();
if ($binary === null) {
	harness_skip('the birth channel against the real relay', 'no prebuilt relay-sealer and no go toolchain');
	harness_finish();
}

/** A provider that records the reverse-DNS request and does nothing else. */
class BirthTestDriver implements CloudComputeProvider {
	// Power and the account's transfer pool (CloudComputeProvider 1.2). Recorded
	// rather than refused: a test that shuts an instance down should be able to
	// see that it did.
	public $shutdowns = array();
	public $boots = array();
	public $transfer = array('used_gb' => 0.0, 'quota_gb' => 1000.0, 'billable_gb' => 0.0);

	public function shutdownInstance(string $instance_id): void { $this->shutdowns[] = $instance_id; }
	public function bootInstance(string $instance_id): void { $this->boots[] = $instance_id; }
	public function getTransfer(): array { return $this->transfer; }

	public $rdns = array();
	public function createInstance(array $opts): array { return array(); }
	public function getInstance(string $id): array { return array('id' => $id, 'status' => 'running', 'ip' => '127.0.0.1', 'label' => ''); }
	public function rebuildInstance(string $id, array $opts): array { return array(); }
	public function deleteInstance(string $id): void {}
	public function setReverseDns(string $id, string $ip, string $hostname): array { $this->rdns[] = array($id, $ip, $hostname); return array('ip' => $ip, 'rdns' => $hostname); }
}
$driver = new BirthTestDriver();
ServerRolloutRunner::$driver_factory = function ($run) use ($driver) { return $driver; };
harness_defer(function () { ServerRolloutRunner::$driver_factory = null; });

// An earlier relay was disabled, which stored that mail comes straight here.
$mode_before = get_setting_raw('mailbox_receive_mode');
harness_defer(function () use ($mode_before) { Setting::put('mailbox_receive_mode', $mode_before); });
Setting::put('mailbox_receive_mode', 'direct');
$stored_mode = function (): string {
	return (string)Globalvars::get_instance()->get_setting('mailbox_receive_mode', true, true);
};

// ---------------------------------------------------------------------------
section('A run in booting, with a token and its bundle copy');

$host = 'mx.birth-' . substr(md5(uniqid()), 0, 6) . '.test';
$run = new ServerRollout(NULL);
$run->set('sro_payload', 'relay');
$run->set('sro_target', 'made');
$run->set('sro_kind', 'provision');
$run->set('sro_status', 'booting');
$run->set('sro_provider', 'linode');
$run->set('sro_subject', $host);
$run->setFields(array('mail_hostname' => $host));
$run->set('sro_region', 'us-east');
$run->set('sro_instance_type', 'g6-nanode-1');
$run->set('sro_instance_id', 'birth-test-' . mt_rand(1000, 9999));
$run->set('sro_instance_ip', '127.0.0.1');
$token = $run->issueRunToken(1800);
$run->save();
harness_register_model('ServerRollout', $run->key);
$run_id = (string)$run->key;
check($run->runTokenMatches($token), 'the issued token matches its run');
check(!$run->runTokenMatches('not-the-token'), 'another string does not');

$bundle_ok = false;
try {
	$sha = $run->copyBundle();
	$run->save();
	$bundle_ok = is_file($run->bundlePath()) && $sha === hash_file('sha256', $run->bundlePath());
	check($bundle_ok, 'the bundle is copied onto the run and its hash recorded', $run->bundlePath());
	harness_defer(function () use ($run) { $run->eraseBundle(); });
} catch (\Throwable $e) {
	harness_skip('the bundle is copied onto the run', $e->getMessage());
}

// ---------------------------------------------------------------------------
section('GET /rollout/bundle');

if ($bundle_ok) {
	$r = ServerRolloutEndpoint::processFile('bundle', $run_id, $sha, $token);
	check($r['status'] === 200 && ($r['path'] ?? '') === $run->bundlePath(), 'a live token naming the right hash is served the run\'s copy', json_encode($r));
	$r = ServerRolloutEndpoint::processFile('bundle', $run_id, str_repeat('0', 64), $token);
	check($r['status'] === 409, 'the wrong hash is refused', json_encode($r));
	$r = ServerRolloutEndpoint::processFile('bundle', $run_id, $sha, 'wrong');
	check($r['status'] === 403, 'the wrong token is refused', json_encode($r));
	$r = ServerRolloutEndpoint::processFile('bundle', '999999999', $sha, $token);
	check($r['status'] === 403, 'an unknown run is refused the same way', json_encode($r));
}

// ---------------------------------------------------------------------------
section('POST /rollout/born');

$probe = new RelayPingProbe($binary);
$probe->addTenantWithKey('main', RelayClientIdentity::publicKey(RelayClientIdentity::KIND_CLIENT));
if (!$probe->start()) {
	check(false, 'the relay listener starts', (string)@file_get_contents($probe->home . '/serve.log'));
	harness_finish();
}
RelayClient::$base_url_override['127.0.0.1'] = $probe->baseUrl();

$signed = $probe->birthReport($run_id, '127.0.0.1');
check(is_array($signed) && isset($signed['report'], $signed['signature']), 'the relay binary signs a birth report with its identity');
check(($signed['report']['identity_fingerprint'] ?? '') === $probe->fingerprint(), 'the report carries the fingerprint the listener presents');
check(RelayRolloutPayload::spkiFingerprint(base64_decode($signed['report']['identity_public_key'])) === $probe->fingerprint(),
	'the plane derives the same fingerprint from the raw key the report carries');
$body = json_encode($signed);

// Refusals first: none of them may spend the token or write a row.
$r = ServerRolloutEndpoint::processBorn($body, 'wrong-token', '127.0.0.1');
check($r['status'] === 403, 'a wrong token is refused', json_encode($r));
$r = ServerRolloutEndpoint::processBorn($body, $token, '203.0.113.5');
check($r['status'] === 403, 'a report arriving from another address is refused', json_encode($r));
$lying = $signed; $lying['report']['public_ip'] = '203.0.113.5';
$r = ServerRolloutEndpoint::processBorn(json_encode($lying), $token, '127.0.0.1');
check($r['status'] === 403, 'a report naming another address is refused (and its signature no longer verifies anyway)', json_encode($r));
$forged = $signed; $forged['signature'] = base64_encode(str_repeat("\x00", 64));
$r = ServerRolloutEndpoint::processBorn(json_encode($forged), $token, '127.0.0.1');
check($r['status'] === 409 && strpos((string)$r['error'], 'signature') !== false, 'a bad signature is refused', json_encode($r));
$swapped = $signed; $swapped['report']['identity_fingerprint'] = base64_encode(str_repeat("\x22", 32));
$r = ServerRolloutEndpoint::processBorn(json_encode($swapped), $token, '127.0.0.1');
// The fingerprint is signed too, so a swapped one fails the signature first.
check($r['status'] === 409 && preg_match('/signature|fingerprint/', (string)$r['error']) === 1,
	'a fingerprint that is not the key\'s fingerprint is refused', json_encode($r));
// IPv4 and IPv6 (owner rule 2026-09-29): a dual-stack relay's report arrives
// over IPv6. The address step passes for the instance's recorded IPv6 in any
// spelling — here it then stops at the forged signature, which proves it got
// past the address — and refuses an IPv6 the run did not record.
check(IpAddress::same('2001:DB8:0:0::5/128', '2001:db8::5')
	&& IpAddress::same('::ffff:127.0.0.1', '127.0.0.1')
	&& !IpAddress::same('2001:db8::5', '2001:db8::6')
	&& !IpAddress::same('', '') && !IpAddress::same('not-an-ip', 'not-an-ip'),
	'addresses compare as addresses: IPv6 spellings, IPv4-mapped, and nothing matches a non-address');
$r = ServerRolloutEndpoint::processBorn(json_encode($forged), $token, '2001:db8::5');
check($r['status'] === 403 && strpos((string)$r['error'], 'did not come from') !== false,
	'an IPv6 arrival the run never recorded is refused at the address', json_encode($r));
$run->set('sro_instance_ipv6', '2001:DB8::5');
$run->save();
$r = ServerRolloutEndpoint::processBorn(json_encode($forged), $token, '2001:db8:0::5');
check(strpos((string)($r['error'] ?? ''), 'did not come from') === false,
	'a report from the instance\'s recorded IPv6 gets past the address (stopping here at the forged signature)', json_encode($r));
$run->set('sro_instance_ipv6', null);
$run->save();
$r = ServerRolloutEndpoint::processBorn('{"report":', $token, '127.0.0.1');
check($r['status'] === 400, 'garbage is a 400', json_encode($r));
$check_run = new ServerRollout(intval($run_id), TRUE);
check((string)$check_run->get('sro_status') === 'booting' && !(bool)$check_run->get('sro_run_token_spent'), 'no refusal moved the run or spent the token');

// The pinned ping must answer before the pin is trusted: with the listener
// stopped nothing does, and the run stays where it is.
$probe->stop();
$r = ServerRolloutEndpoint::processBorn($body, $token, '127.0.0.1');
check($r['status'] === 409 && strpos($r['error'], 'pinned ping') !== false, 'a relay that does not answer its pinned ping is not believed', json_encode($r));
$rows = new MultiMailboxRelay(array('deleted' => false));
$stray = 0;
foreach ($rows as $row) { if ((string)$row->get('mrl_cloud_instance_id') === (string)$run->get('sro_instance_id')) { $stray++; } }
check($stray === 0, 'a refused birth leaves no relay row behind', $stray . ' row(s)');
check($stored_mode() === 'direct', 'nor does it change how mail is received', $stored_mode());

// Now the relay answers.
$probe2 = new RelayPingProbe($binary);
$probe2->addTenantWithKey('main', RelayClientIdentity::publicKey(RelayClientIdentity::KIND_CLIENT));
check($probe2->start(), 'a relay listener answers');
RelayClient::$base_url_override['127.0.0.1'] = $probe2->baseUrl();
$signed2 = $probe2->birthReport($run_id, '127.0.0.1');
$r = ServerRolloutEndpoint::processBorn(json_encode($signed2), $token, '127.0.0.1');
check($r['status'] === 200, 'the birth report is accepted', json_encode($r));
$relay_id = 0;
foreach (new MultiMailboxRelay(array('deleted' => false)) as $row) {
	if (intval($row->get('mrl_sro_server_rollout_id')) === intval($run_id)) { $relay_id = intval($row->key); }
}
if ($relay_id > 0) {
	harness_register_model('MailboxRelay', $relay_id);
	$relay = new MailboxRelay($relay_id, TRUE);
	// Disabled at once: this fixture must not stay this deployment's active relay.
	$relay->set('mrl_is_enabled', false);
	$relay->save();
	check((string)$relay->get('mrl_identity_fingerprint') === $probe2->fingerprint(), 'the row carries the pin');
	check((string)$relay->get('mrl_public_ip') === '127.0.0.1', 'the row carries the address');
	check(intval($relay->get('mrl_map_version')) >= 1 && is_array($probe2->acceptedFragment('main')), 'the map push was the gate: the relay holds the fragment');
	check($relay->lastHealth() !== null, 'the born relay\'s health is stored from the ping in hand');
	check((string)$relay->get('mrl_transport_public_key') !== '', 'the transport keypair exists');
	check($stored_mode() === 'relay', 'the relay starts enabled, so mail is received through it: Check mail collects from it', $stored_mode());
	if (intval($relay->get('mrl_mgn_managed_node_id')) > 0) {
		harness_register_model('ManagedNode', intval($relay->get('mrl_mgn_managed_node_id')));
		$node = new ManagedNode(intval($relay->get('mrl_mgn_managed_node_id')), TRUE);
		check((bool)$node->get('mgn_is_relay') && (string)$node->get('mgn_ssh_key_path') === ''
			&& (string)$node->get('mgn_uptime_check_type') === 'tcp_port',
			'with server_manager active the born relay is a ManagedNode in the disposable posture');
	}
}
$done = new ServerRollout(intval($run_id), TRUE);
check((string)$done->get('sro_status') === 'done', 'the run is done');
check((bool)$done->get('sro_run_token_spent') && (string)$done->get('sro_sealed_run_token') === '', 'the token is spent and erased');
check(!is_file($done->bundlePath()), 'the run\'s bundle copy is erased');
check($relay_id > 0, 'the relay row names the run that gave it its identity (mrl_sro_server_rollout_id)');
check(count($driver->rdns) === 1 && $driver->rdns[0][1] === '127.0.0.1', 'reverse DNS was requested from the provider');
$r = ServerRolloutEndpoint::processBorn(json_encode($signed2), $token, '127.0.0.1');
check($r['status'] === 403, 'a second report with the spent token is refused', json_encode($r));

$probe2->stop();
harness_finish();
