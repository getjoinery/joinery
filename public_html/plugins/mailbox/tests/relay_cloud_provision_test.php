<?php
/** @joinery-test
 * name: relay_cloud_provision
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 240
 *
 * A relay's run as a server rollout (specs/relay_without_a_shell.md WP3,
 * specs/server_rollouts.md WP2): ServerRolloutRunner driving the relay payload
 * (RelayRolloutPayload) against a fake provider, and a real relay binary where
 * the run has to be answered.
 *
 *   create   ready -> booting carries first-boot user-data naming this run, its
 *            token, the bundle's hash and this deployment's relay client key;
 *            installs no SSH key; records no password. A 4xx is terminal with
 *            the token erased; a lost answer waits in its claim.
 *   boot     booting -> provisioning once the server runs with an address; a
 *            boot that never completes is failed and its server destroyed.
 *   birth    provisioning WAITS. A relay silent past the payload's 30 minutes is
 *            failed and destroyed; a birth report completes the run (covered in
 *            relay_birth) and, with server_manager active, attaches a
 *            ManagedNode in the disposable posture.
 *   update   drains the spool over the relay API (refusing a shared relay), then
 *            re-images the SAME server with fresh user-data and a fresh token.
 *
 * Fixture rows (runs, relays, nodes) are removed at teardown.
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

/** A provider that records every call and answers what the test scripted. Its rebuild carries a new first boot. */
class RcpFakeDriver implements CloudComputeProvider, CloudInstanceTypes, CloudRebuildFirstBoot {
	public $shutdowns = array();
	public $boots = array();
	public $transfer = array('used_gb' => 0.0, 'quota_gb' => 1000.0, 'billable_gb' => 0.0);

	public function shutdownInstance(string $instance_id): void { $this->shutdowns[] = $instance_id; }
	public function bootInstance(string $instance_id): void { $this->boots[] = $instance_id; }
	public function getTransfer(): array { return $this->transfer; }

	public $instances = array();
	public $rebuilds = array();
	public $deleted = array();
	public $rdns = array();
	public $boot_sequence = array('running');
	public $create_error = null; // CloudComputeException to throw on create
	private $polls = 0;

	public function createInstance(array $opts): array {
		if ($this->create_error !== null) { $e = $this->create_error; $this->create_error = null; throw $e; }
		$id = 'fake-' . (count($this->instances) + 1);
		$this->instances[$id] = $opts;
		return array('id' => $id, 'status' => 'provisioning', 'ip' => '198.51.100.99', 'label' => $opts['label']);
	}
	public function getInstance(string $id): array {
		$status = $this->boot_sequence[min($this->polls, count($this->boot_sequence) - 1)];
		$this->polls++;
		return array('id' => $id, 'status' => $status, 'ip' => $status === 'running' ? '198.51.100.99' : '', 'label' => 'r', 'region' => 'us-test');
	}
	public function rebuildInstance(string $id, array $opts): array {
		$this->rebuilds[] = array($id, $opts);
		$this->polls = 0;
		return array('id' => $id, 'status' => 'rebuilding', 'ip' => '198.51.100.99', 'label' => 'r');
	}
	public function deleteInstance(string $id): void { $this->deleted[] = $id; }
	public function setReverseDns(string $id, string $ip, string $hostname): array { $this->rdns[] = array($id, $ip, $hostname); return array('ip' => $ip, 'rdns' => $hostname); }
	public function instanceTypes(string $region = ''): array { return array(array('id' => 'g6-test-1', 'memory_mb' => 1024, 'disk_mb' => 25600)); }
	public function defaultRegion(): string { return 'us-test'; }
	public function defaultInstanceType(string $region = ''): string { return 'g6-test-1'; }
	public function defaultImage(): string { return 'test/ubuntu26.04'; }
}

class RelayCloudProvisionTest {
	/** @var RcpFakeDriver */
	public $driver;

	function run() {
		$test = $this;
		ServerRolloutRunner::$driver_factory = function ($run) use ($test) { return $test->driver; };
		harness_defer(function () { ServerRolloutRunner::$driver_factory = null; });
		try {
			$this->testCreateCarriesFirstBoot();
			$this->testCreateFails();
			$this->testLostCreateWaits();
			$this->testOneWorkerCreates();
			$this->testInterruptedCreateFails();
			$this->testBootTimeout();
			$this->testBirthTimeout();
			$this->testUpdateDrainsThenReimages();
			$this->testDeleteHidesItsNode();
		} catch (\Throwable $e) {
			check(false, 'uncaught ' . get_class($e), $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
		}
	}

	private function makeRun(array $over = array(), array $fields = array()): ServerRollout {
		$host = $fields['mail_hostname'] ?? 'mx.rcp-test.example';
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', 'relay');
		$run->set('sro_target', 'made');
		$run->set('sro_kind', 'provision');
		$run->set('sro_status', 'ready');
		$run->set('sro_provider', 'linode');
		$run->set('sro_subject', $host);
		$run->set('sro_region', 'us-test');
		$run->set('sro_instance_type', 'g6-test-1');
		$run->setFields($fields + array('mail_hostname' => $host));
		foreach ($over as $k => $v) { $run->set($k, $v); }
		$run->sealToken('fake-access-token');
		$run->save();
		harness_register_model('ServerRollout', $run->key);
		harness_defer(function () use ($run) { $run->eraseBundle(); });
		return $run;
	}

	private function reload(ServerRollout $run): ServerRollout {
		return new ServerRollout(intval($run->key), TRUE);
	}

	private function bundleAvailable(): bool {
		return is_file(PathHelper::getIncludePath('agent_dist/support_bundle.tar.gz'));
	}

	private function testCreateCarriesFirstBoot() {
		section('create: the server is born from user-data, with no key and no password kept');
		if (!$this->bundleAvailable()) {
			harness_skip('create carries first-boot user-data', 'no agent_dist/support_bundle.tar.gz on this deployment');
			return;
		}
		$this->driver = new RcpFakeDriver();
		$this->driver->boot_sequence = array('provisioning', 'running');
		$run = $this->makeRun();
		$p = new ServerRolloutRunner();

		check(strpos($p->advance($run), 'first-boot') !== false, 'ready -> booting names the first-boot script');
		check((string)$run->get('sro_status') === 'booting', 'ready -> booting');
		$opts = $this->driver->instances['fake-1'] ?? array();
		check(!isset($opts['authorized_keys']), 'no SSH key is installed on the relay');
		check(!isset($opts['root_pass']), 'the runner hands the driver no root password to record');
		check(($opts['label'] ?? '') === 'mx-rcp-test-example-' . $run->key, 'the server is labelled by the mail hostname and the run');
		check(!empty($opts['user_data']), 'the create carries first-boot user-data');
		$ud = (string)($opts['user_data'] ?? '');
		check(strpos($ud, 'RUN_ID="${RUN_ID:-' . $run->key . '}"') !== false, 'the user-data names this run');
		check(strpos($ud, 'MAIL_HOSTNAME="${MAIL_HOSTNAME:-mx.rcp-test.example}"') !== false, 'the user-data names the relay\'s hostname');
		check(strpos($ud, 'BUNDLE_SHA256="${BUNDLE_SHA256:-' . (string)$run->get('sro_bundle_sha256') . '}"') !== false
			&& (string)$run->get('sro_bundle_sha256') !== '', 'the user-data names the hash of the run\'s bundle copy');
		check(is_file($run->bundlePath()), 'the run holds its own copy of the bundle');
		check(strpos($ud, 'CLIENT_PUBLIC_KEY="${CLIENT_PUBLIC_KEY:-' . RelayClientIdentity::publicKey(RelayClientIdentity::KIND_CLIENT) . '}"') !== false,
			'the user-data carries this deployment\'s relay client public key');
		check(strpos($ud, '--keep-sshd') === false || strpos($ud, 'KEEP_SSHD=0') !== false, 'the user-data never keeps sshd');
		check($run->runTokenMatches($this->tokenIn($ud)), 'the user-data carries the run\'s live token');

		check($p->advance($run) === 'still booting' && (string)$run->get('sro_status') === 'booting', 'not running yet stays booting');
		check(strpos($p->advance($run), 'report in') !== false && (string)$run->get('sro_status') === 'provisioning',
			'running with an address -> provisioning, which is a wait');
		check((string)$run->get('sro_instance_ip') === '198.51.100.99', 'the provider\'s address is recorded for the birth report to match');
		check(strpos($p->advance($run), 'waiting') !== false && (string)$run->get('sro_status') === 'provisioning',
			'provisioning waits for the birth report rather than building anything from here');
		check(count($this->driver->deleted) === 0, 'nothing destroyed while waiting');
	}

	private function testCreateFails() {
		section('create fails (4xx terminal)');
		if (!$this->bundleAvailable()) { harness_skip('create fails', 'no bundle'); return; }
		$this->driver = new RcpFakeDriver();
		$this->driver->create_error = new CloudComputeException('Linode API POST failed (400): region invalid', 400);
		$run = $this->makeRun();
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'failed', '4xx create error is terminal');
		check((string)$run->get('sro_sealed_token') === '' && (string)$run->get('sro_sealed_run_token') === '', 'provider token and run token erased on failure');
		check(!is_file($run->bundlePath()), 'the bundle copy is erased on failure');
		check(count($this->driver->deleted) === 0, 'no server existed, none destroyed');
	}

	private function testLostCreateWaits() {
		section('a create whose answer was lost (5xx) waits in its claim, and makes no second server');
		if (!$this->bundleAvailable()) { harness_skip('lost create', 'no bundle'); return; }
		$this->driver = new RcpFakeDriver();
		$this->driver->create_error = new CloudComputeException('Linode API POST failed (503): try later', 503);
		$run = $this->makeRun();
		$p = new ServerRolloutRunner();
		$p->advance($run);
		check((string)$run->get('sro_status') === 'creating', 'the run stays in its claim');
		check((string)$run->get('sro_sealed_token') !== '', 'provider token kept while the run is live');
		check(strpos((string)$run->get('sro_error'), 'Transient') === 0, 'the transient reason is recorded');
		$p->advance($run);
		check(count($this->driver->instances) === 0, 'the next pass does not create again');
	}

	private function testOneWorkerCreates() {
		section('two workers find the run ready: one creates, the other leaves it alone');
		if (!$this->bundleAvailable()) { harness_skip('one worker creates', 'no bundle'); return; }
		$this->driver = new RcpFakeDriver();
		$this->driver->boot_sequence = array('provisioning');
		$run = $this->makeRun();
		$stale = $this->reload($run); // the other worker's copy, read while ready
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'booting' && count($this->driver->instances) === 1, 'the first creates one server');
		(new ServerRolloutRunner())->advanceCheap($stale);
		$now = $this->reload($run);
		check(count($this->driver->instances) === 1, 'the second creates nothing');
		check((string)$now->get('sro_status') === 'booting' && (string)$now->get('sro_instance_id') === 'fake-1'
			&& (string)$now->get('sro_sealed_token') !== '', '  and the run still names the first server, its token kept');
	}

	private function testInterruptedCreateFails() {
		section('a create interrupted part-way fails, naming the server to look for');
		$this->driver = new RcpFakeDriver();
		$run = $this->makeRun();
		check($run->claimForCreate() && (string)$run->get('sro_status') === 'creating', 'the claim moves ready to creating');
		check(!$this->reload($run)->claimForCreate(), '  and a second claim fails');
		$p = new ServerRolloutRunner();
		check($p->advance($run) === 'the server is being created', 'a fresh claim is left to its worker');
		$this->age($run, ServerRolloutRunner::CREATE_CLAIM_MINUTES * 60 + 60);
		$p->advance($run);
		check((string)$run->get('sro_status') === 'failed'
			&& strpos((string)$run->get('sro_error'), ServerRolloutRunner::instanceLabel('mx.rcp-test.example', intval($run->key), 'relay')) !== false,
			'a stale claim fails, naming the label', (string)$run->get('sro_error'));
		check(count($this->driver->instances) === 0, '  and nothing is created');
	}

	private function testBootTimeout() {
		section('boot timeout');
		if (!$this->bundleAvailable()) { harness_skip('boot timeout', 'no bundle'); return; }
		$this->driver = new RcpFakeDriver();
		$this->driver->boot_sequence = array('provisioning');
		$run = $this->makeRun();
		$p = new ServerRolloutRunner();
		$p->advance($run); // -> booting
		$this->age($run, ServerRolloutRunner::BOOT_TIMEOUT_SECONDS + 60);
		$p->advance($run);
		check((string)$run->get('sro_status') === 'failed', 'boot timeout is terminal');
		check(in_array('fake-1', $this->driver->deleted, true), 'timed-out server destroyed within the grant');
		check((string)$run->get('sro_sealed_token') === '', 'token erased after timeout');
	}

	private function testBirthTimeout() {
		section('birth timeout: a relay that never reports in');
		if (!$this->bundleAvailable()) { harness_skip('birth timeout', 'no bundle'); return; }
		$this->driver = new RcpFakeDriver();
		$this->driver->boot_sequence = array('running');
		$run = $this->makeRun();
		$p = new ServerRolloutRunner();
		$p->advance($run); // -> booting
		$p->advance($run); // -> provisioning
		check((string)$run->get('sro_status') === 'provisioning', 'waiting');
		$this->age($run, (new RelayRolloutPayload())->reportTimeoutSeconds() + 60);
		check(strpos($p->advance($run), 'report timeout') !== false, 'the wait ends');
		check((string)$run->get('sro_status') === 'failed', 'a silent relay is a failed run');
		check(in_array('fake-1', $this->driver->deleted, true), 'its server is destroyed within the grant');
		check(!is_file($run->bundlePath()) && (string)$run->get('sro_sealed_run_token') === '', 'bundle copy and run token erased');
	}

	private function testUpdateDrainsThenReimages() {
		section('update: drain over the relay API, then re-image the same server');
		if (!$this->bundleAvailable()) { harness_skip('update', 'no bundle'); return; }
		$binary = RelayPingProbe::binary();
		if ($binary === null) { harness_skip('update against a real relay', 'no relay binary'); return; }

		// A born relay, reachable at 127.0.0.1 through the probe, one tenant.
		$probe = new RelayPingProbe($binary);
		$probe->addTenantWithKey('main', RelayClientIdentity::publicKey(RelayClientIdentity::KIND_CLIENT));
		if (!$probe->start()) { check(false, 'the relay listener starts'); return; }
		RelayClient::$base_url_override['127.0.0.1'] = $probe->baseUrl();
		try {
			$relay = new MailboxRelay(NULL);
			$relay->set('mrl_name', 'mx.rcp-update.example');
			$relay->set('mrl_mx_hostname', 'mx.rcp-update.example');
			$relay->set('mrl_is_enabled', false);
			$relay->set('mrl_public_ip', '127.0.0.1');
			$relay->set('mrl_identity_fingerprint', $probe->fingerprint());
			$relay->set('mrl_tenant_slug', 'main');
			$relay->set('mrl_cloud_provider', 'linode');
			$relay->set('mrl_cloud_instance_id', 'fake-existing');
			$relay->save();
			harness_register_model('MailboxRelay', $relay->key);
			$relay->ensureTransportKeypair();
			$mode_before = get_setting_raw('mailbox_receive_mode');
			harness_defer(function () use ($mode_before) { Setting::put('mailbox_receive_mode', $mode_before); });
			Setting::put('mailbox_receive_mode', 'direct');

			$this->driver = new RcpFakeDriver();
			$run = $this->makeRun(array(
				'sro_kind' => 'upgrade',
				'sro_instance_id' => 'fake-existing', 'sro_instance_ip' => '127.0.0.1',
				// An update run starts from the relay row, which records no region.
				'sro_region' => '',
			), array('mail_hostname' => 'mx.rcp-update.example', 'relay_id' => intval($relay->key)));
			$p = new ServerRolloutRunner();

			// An empty spool drains in one pass.
			$out = $p->advance($run);
			check((string)$run->get('sro_status') === 'rebuilding', 'an empty spool drains over the API and the run moves to rebuilding', $out . ' / ' . (string)$run->get('sro_error'));

			$out = $p->advance($run);
			check((string)$run->get('sro_status') === 'booting', 'rebuilding -> booting', $out);
			check(count($this->driver->rebuilds) === 1 && $this->driver->rebuilds[0][0] === 'fake-existing',
				'the SAME server is re-imaged; nothing is created');
			$opts = $this->driver->rebuilds[0][1] ?? array();
			check(!empty($opts['user_data']) && !isset($opts['authorized_keys']), 'the re-image carries fresh user-data and no SSH key');
			check(strpos((string)$opts['user_data'], 'RUN_ID="${RUN_ID:-' . $run->key . '}"') !== false, 'the user-data names the update run');
			$token = $this->tokenIn((string)$opts['user_data']);
			check($run->runTokenMatches($token), 'a fresh run token rides in it');
			check(count($this->driver->deleted) === 0, 'an update never destroys the customer\'s server');
			check((string)$run->get('sro_region') === 'us-test',
				'the update learned the server\'s region from the provider before the rebuild (so it takes the Metadata service, not a StackScript)');
			$refused = false;
			try { (new LinodeComputeDriver('not-a-token'))->regionSupportsMetadata(''); } catch (CloudComputeException $e) { $refused = true; }
			check($refused, 'the Linode driver refuses a blank region instead of reading the list of all regions as "no Metadata"');

			// The update's birth writes the new pin on the SAME row.
			$this->driver->boot_sequence = array('running');
			$p->advance($run); // booting -> provisioning (the fake reports 198.51.100.99, so re-point the run at the probe)
			$run->set('sro_instance_ip', '127.0.0.1');
			$run->save();
			$probe2 = new RelayPingProbe($binary);
			$probe2->addTenantWithKey('main', RelayClientIdentity::publicKey(RelayClientIdentity::KIND_CLIENT));
			check($probe2->start(), 'the re-imaged relay listens');
			RelayClient::$base_url_override['127.0.0.1'] = $probe2->baseUrl();
			$report = $probe2->birthReport((string)$run->key, '127.0.0.1');
			$r = ServerRolloutEndpoint::processBorn(json_encode($report), $token, '127.0.0.1');
			check($r['status'] === 200, 'the re-imaged relay\'s birth report is accepted', json_encode($r));
			$fresh = new MailboxRelay(intval($relay->key), TRUE);
			check(intval($fresh->get('mrl_sro_server_rollout_id')) === intval($run->key),
				'the birth lands on the SAME relay row, which names the update run');
			$count = 0;
			foreach (new MultiMailboxRelay(array('deleted' => false)) as $row) {
				if ((string)$row->get('mrl_cloud_instance_id') === 'fake-existing') { $count++; }
			}
			check($count === 1, 'no second row for the same server');
			check((string)$fresh->get('mrl_identity_fingerprint') === $probe2->fingerprint(), 'the row carries the new identity pin');
			check((string)$fresh->get('mrl_public_ip') === '127.0.0.1', 'the address is kept');
			check(!$fresh->get('mrl_is_enabled') && get_setting_raw('mailbox_receive_mode') === 'direct',
				'a relay updated while disabled stays disabled, and mail keeps coming straight here');
			check((string)$this->reload($run)->get('sro_status') === 'done', 'the update run is done');
			if (intval($fresh->get('mrl_mgn_managed_node_id')) > 0) {
				harness_register_model('ManagedNode', intval($fresh->get('mrl_mgn_managed_node_id')));
				$node = new ManagedNode(intval($fresh->get('mrl_mgn_managed_node_id')), TRUE);
				check((bool)$node->get('mgn_is_relay') && (string)$node->get('mgn_ssh_key_path') === ''
					&& (string)$node->get('mgn_uptime_check_type') === 'tcp_port' && intval($node->get('mgn_uptime_tcp_port')) === 25
					&& (string)$node->get('mgn_agent_public_key') === '',
					'with server_manager active the relay is a ManagedNode in the disposable posture: relay, no key, no agent, tcp/25 probe');
			} else {
				check(!PluginHelper::isPluginActive('server_manager'), 'no ManagedNode only when server_manager is inactive');
			}
			$fresh->set('mrl_is_enabled', false);
			$fresh->save();
			$probe2->stop();
		} finally {
			$probe->stop();
		}
	}

	/** Back-date a run's last status move, as a long wait would. */
	private function testDeleteHidesItsNode() {
		section('deleting a relay hides its own node, and leaves any other node alone');
		if (!class_exists('ManagedNode')) {
			check(!PluginHelper::isPluginActive('server_manager'), 'no node to hide only when server_manager is inactive');
			return;
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_admin.php'));
		$made = array();
		foreach (array(true, false) as $is_relay) {
			$node = new ManagedNode(NULL);
			$node->set('mgn_name', harness_fixture_name('relay delete ' . ($is_relay ? 'relay' : 'site')));
			$node->set('mgn_slug', 'harnesstest-relay-delete-' . substr(md5(uniqid('', true)), 0, 8));
			$node->set('mgn_host', '192.0.2.' . ($is_relay ? '60' : '61'));
			$node->set('mgn_uptime_enabled', false);
			$node->set('mgn_is_relay', $is_relay);
			$node->save();
			$node->load();
			harness_register_model('ManagedNode', $node->key);
			$relay = new MailboxRelay(NULL);
			$relay->set('mrl_name', 'harnesstest relay delete ' . ($is_relay ? 'a' : 'b'));
			$relay->set('mrl_is_enabled', false);
			$relay->set('mrl_mgn_managed_node_id', $node->key);
			$relay->save();
			$relay->load();
			harness_register_model('MailboxRelay', $relay->key);
			$made[] = array($relay, $node, admin_mailbox_relay_hide_node($relay));
		}
		list($relay, $node, $notes) = $made[0];
		$node = new ManagedNode(intval($node->key), TRUE);
		check((bool)$node->get('mgn_delete_time') && strpos(implode(' ', $notes), 'was hidden from the dashboard') !== false,
			'the relay\'s own node is hidden, and the notice says so', implode(' ', $notes));
		list($relay, $node, $notes) = $made[1];
		$node = new ManagedNode(intval($node->key), TRUE);
		check(!$node->get('mgn_delete_time') && $notes === array(), 'a node that is not a relay is left alone');
		check(admin_mailbox_relay_hide_node($made[0][0]) === array(), 'a node already hidden is skipped');
	}

	private function age(ServerRollout $run, int $seconds): void {
		$at = gmdate('Y-m-d H:i:s', time() - $seconds);
		DbConnector::get_instance()->get_db_link()
			->prepare('UPDATE sro_server_rollouts SET sro_status_time = ? WHERE sro_server_rollout_id = ?')
			->execute(array($at, intval($run->key)));
		$run->set_as_stored('sro_status_time', $at);
	}

	private function tokenIn(string $user_data): string {
		return preg_match('/RUN_TOKEN="\${RUN_TOKEN:-([0-9a-f]+)}"/', $user_data, $m) ? $m[1] : '';
	}
}

$test = new RelayCloudProvisionTest();
$test->run();
harness_finish();
