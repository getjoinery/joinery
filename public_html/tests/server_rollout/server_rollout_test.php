<?php
/** @joinery-test
 * name: server_rollout
 * tier: db
 * env: any
 * needs: []
 * timeout: 180
 *
 * The server rollout core (specs/server_rollouts.md WP1), driven with a test
 * payload against a fake second provider registered through
 * ComputeDriverRegistry::$factories, so nothing here names a real provider.
 *
 *   create   ready -> booting carries the payload's first-boot script with the
 *            run's id, a live token and this site's address; no SSH key, no
 *            password; a 4xx is terminal with every credential erased, a 5xx
 *            goes back to ready; one worker creates; an interrupted create
 *            fails naming the label; a value that is not shell-safe creates
 *            nothing
 *   boot     a boot that never completes fails and deletes the server only
 *            for a payload that allows it; a silent server fails after the
 *            payload's own window
 *   driver   a driver with CloudFirstBootScript decides how the script is
 *            handed over; Linode's sends user_data where the region has
 *            Metadata and a StackScript with the fields where not
 *   update   waits while the payload says so, fails on its refusal, then
 *            re-images the SAME server and deletes nothing
 *   channel  secret: once, only from the server's address; born: refused on
 *            a wrong token, a wrong address (IPv4 or IPv6), or the payload's
 *            refusal, which leaves the run as it was; accepted, the payload
 *            completes and the run is done with its credentials erased;
 *            failed: the log's end is kept and the run fails
 *   done     the payload's afterDone() runs once the run is done, not
 *            before (a name move: after the hand-over); one that throws
 *            leaves the run done
 *
 * Run rows are fixtures removed at teardown.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
// The core Advance server rollouts task runs every minute and would move (or
// fail, for a payload it does not know) this suite's live runs: hold its passes.
harness_hold_task_passes();

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Middleware;

/** A provider that records every call and answers what the test scripted. */
class SroFakeDriver implements CloudComputeProvider, CloudInstanceTypes {
	public $instances = array();
	public $rebuilds = array();
	public $deleted = array();
	public $boot_sequence = array('running');
	public $create_error = null;
	public $poll_error = null;
	private $polls = 0;

	public function createInstance(array $opts): array {
		if ($this->create_error !== null) { $e = $this->create_error; $this->create_error = null; throw $e; }
		$id = 'sro-fake-' . (count($this->instances) + 1);
		$this->instances[$id] = $opts;
		return array('id' => $id, 'status' => 'provisioning', 'ip' => '198.51.100.77', 'ipv6' => '2001:db8::77', 'label' => $opts['label']);
	}
	public function getInstance(string $id): array {
		if ($this->poll_error !== null) { throw $this->poll_error; }
		$status = $this->boot_sequence[min($this->polls, count($this->boot_sequence) - 1)];
		$this->polls++;
		return array('id' => $id, 'status' => $status, 'ip' => $status === 'running' ? '198.51.100.77' : '',
			'ipv6' => '2001:db8::77', 'label' => 'x', 'region' => 'test-east');
	}
	public function rebuildInstance(string $id, array $opts): array {
		$this->rebuilds[] = array($id, $opts);
		$this->polls = 0;
		return array('id' => $id, 'status' => 'rebuilding', 'ip' => '198.51.100.77', 'label' => 'x');
	}
	public function deleteInstance(string $id): void { $this->deleted[] = $id; }
	public function shutdownInstance(string $id): void {}
	public function bootInstance(string $id): void {}
	public function getTransfer(): array { return array('used_gb' => 0.0, 'quota_gb' => 0.0, 'billable_gb' => 0.0); }
	public function setReverseDns(string $id, string $ip, string $hostname): array { return array('ip' => $ip, 'rdns' => $hostname); }
	public function instanceTypes(string $region = ''): array { return array(array('id' => 'small', 'memory_mb' => 1024, 'disk_mb' => 25600)); }
	public function defaultRegion(): string { return 'test-east'; }
	public function defaultInstanceType(string $region = ''): string { return 'small'; }
	public function defaultImage(): string { return 'test/ubuntu-26.04'; }
}

/** The same provider, whose rebuild runs a new first boot. */
class SroFakeRebuildDriver extends SroFakeDriver implements CloudRebuildFirstBoot {
}

/**
 * A provider that swaps addresses only between stopped servers (as Hetzner):
 * each server's power and address tracked, so a switch-over can be watched.
 */
class SroFakeSwapDriver extends SroFakeDriver implements CloudAddressSwap, CloudSwapWhileStopped, CloudAddressRelease {
	public $servers = array();
	public $swaps = array();
	public $released = array();
	public $swap_error = null;
	public $half_way = null;
	public $delete_errors = array();
	public $release_errors = array();
	public function releaseAddressWithServer(string $address): void {
		if (!empty($this->release_errors[$address])) { throw array_shift($this->release_errors[$address]); }
		$this->released[] = $address;
	}
	public function deleteInstance(string $id): void {
		if ($this->delete_errors) { throw array_shift($this->delete_errors); }
		parent::deleteInstance($id);
	}
	public function createInstance(array $opts): array {
		$r = parent::createInstance($opts);
		$this->servers[$r['id']] = array('status' => 'running', 'ip' => '198.51.100.77', 'ipv6' => '2001:db8::77');
		return $r;
	}
	public function getInstance(string $id): array {
		$s = $this->servers[$id] ?? array('status' => 'running', 'ip' => '198.51.100.10', 'ipv6' => '2001:db8::10');
		return array('id' => $id, 'status' => $s['status'], 'ip' => $s['ip'], 'ipv6' => $s['ipv6'], 'label' => 'x', 'region' => 'test-east');
	}
	public function shutdownInstance(string $id): void { $this->servers[$id] = $this->getInstance($id); $this->servers[$id]['status'] = 'off'; }
	public function bootInstance(string $id): void { $this->servers[$id]['status'] = 'running'; }
	public function rebootInstance(string $id): void {}
	public function addressReport(string $id): array { return array('ipv4_public' => array($this->getInstance($id)['ip'])); }
	public function ipAddress(string $address): array { return array(); }
	public function instanceFirewalls(string $id): array { return array(); }
	public function assignIpv4(string $region, array $assignments): void {
		if ($this->swap_error !== null) { throw $this->swap_error; }
		if ($this->half_way !== null) {
			// Every address taken off its server, none assigned yet, then stopped.
			foreach ($this->servers as $id => $s) { $this->servers[$id]['ip'] = ''; }
			$this->servers['sro-old'] = array('status' => 'off', 'ip' => '', 'ipv6' => '2001:db8::10');
			$e = $this->half_way;
			$this->half_way = null;
			throw $e;
		}
		foreach ($assignments as $ip => $id) {
			if ($this->getInstance($id)['status'] !== 'off') { throw new CloudComputeException('server must be off', 422); }
		}
		$this->swaps[] = $assignments;
		foreach ($assignments as $ip => $id) { $this->servers[$id]['ip'] = $ip; }
	}
}

/** The same provider, choosing its own way of handing over the script. */
class SroFakeScriptDriver extends SroFakeDriver implements CloudFirstBootScript {
	public $asked = array();
	public function firstBootOptions(string $region, string $rendered, string $template, array $fields): array {
		$this->asked[] = array($region, $template, $fields);
		return array('provider_script' => 'own-' . $region, 'provider_fields' => $fields);
	}
}

/** A payload with every answer settable by the test. */
class SroTestPayload implements RolloutPayload {
	public $template = '';
	public $fields = array('GREETING' => 'hello');
	public $bundle = false;
	public $delete_on_failure = true;
	public $report_timeout = 900;
	public $before_rebuild = '';
	public $refuse_rebuild = '';
	public $refuse_report = '';
	public $fail_complete = '';
	public $address_name = '';
	public $hand_over = array();
	public $refuse_hand_over = '';
	public $handovers = array();
	public $completed = array();
	public $after_done = array();
	public $fail_after_done = '';

	public static function key(): string { return 'sro_test'; }
	public static function label(): string { return 'Test payload'; }
	public function firstBoot(ServerRollout $run): array {
		return array('template' => $this->template, 'fields' => $this->fields, 'bundle' => $this->bundle);
	}
	public function verifyReport(ServerRollout $run, array $report, string $signature): void {
		if ($this->refuse_report !== '') { throw new RolloutRefused($this->refuse_report); }
		if ($signature !== 'signed-' . $run->key) { throw new RolloutRefused('The report is not signed.'); }
	}
	public function complete(ServerRollout $run, array $report): void {
		if ($this->fail_complete !== '') { throw new RolloutRefused($this->fail_complete); }
		$this->completed[] = array(intval($run->key), $report);
	}
	public function beforeRebuild(ServerRollout $run): string {
		if ($this->refuse_rebuild !== '') { throw new RolloutRefused($this->refuse_rebuild); }
		return $this->before_rebuild;
	}
	public function minimumMemoryMb(): int { return 512; }
	public function deleteOnFailure(): bool { return $this->delete_on_failure; }
	public function reportTimeoutSeconds(): int { return $this->report_timeout; }
	public function beforeCommandNotice(): string { return ''; }
	public function addressName(ServerRollout $run): string { return $this->address_name; }
	public function acceptsBroughtServer(): bool { return true; }
	public function afterDone(ServerRollout $run): void {
		$this->after_done[] = array(intval($run->key), (string)$run->get('sro_status'));
		if ($this->fail_after_done !== '') { throw new RuntimeException($this->fail_after_done); }
	}
	public function handOver(ServerRollout $run, array $old): string {
		$this->handovers[] = $old;
		if ($this->refuse_hand_over !== '') { throw new RolloutRefused($this->refuse_hand_over); }
		return (string)array_shift($this->hand_over);
	}
}

class ServerRolloutTest {
	/** @var SroFakeDriver */
	public $driver;
	/** @var SroTestPayload */
	public $payload;
	/** @var CloudComputeException|null thrown once by the next driver lookup */
	public $factory_error = null;
	private $template;

	function run() {
		$scratch = harness_scratch_dir('server_rollout');
		$this->template = $scratch . '/test_first_boot.sh';
		file_put_contents($this->template, "#!/usr/bin/env bash\n"
			. "PLANE=\"\${PLANE:-__PLANE__}\"\nRUN_ID=\"\${RUN_ID:-__RUN_ID__}\"\nRUN_TOKEN=\"\${RUN_TOKEN:-__RUN_TOKEN__}\"\n"
			. "GREETING=\"\${GREETING:-__GREETING__}\"\necho \"\${GREETING}\"\n");

		$test = $this;
		ComputeDriverRegistry::$factories['sro_testcloud'] = function ($token) use ($test) {
			if ($test->factory_error !== null) { $e = $test->factory_error; $test->factory_error = null; throw $e; }
			if ($token !== 'sro-fake-token') { throw new CloudComputeException('wrong token handed to the driver', 401); }
			return $test->driver;
		};
		harness_defer(function () { unset(ComputeDriverRegistry::$factories['sro_testcloud']); RolloutPayloadRegistry::$extra = array(); });

		try {
			$this->testCreate();
			$this->testCreateFails();
			$this->testTransient();
			$this->testOneWorker();
			$this->testInterrupted();
			$this->testUnsafeValue();
			$this->testBootTimeout();
			$this->testReportTimeout();
			$this->testDriverChoosesHandover();
			$this->testLinodeHandover();
			$this->testUpdate();
			$this->testSecret();
			$this->testBorn();
			$this->testFailed();
			$this->testBundle();
			$this->testPayloadGone();
			$this->testStaleCopies();
			$this->testUpdateNeedsRebuildFirstBoot();
			$this->testPollErrorsTimeOut();
			$this->testFieldsForms();
			$this->testUpdateBySwap();
			$this->testUpdateByRename();
			$this->testBrought();
			$this->testBroughtUpdate();
		} catch (\Throwable $e) {
			check(false, 'uncaught ' . get_class($e), $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
		}
	}

	private function fresh(): void {
		$this->driver = new SroFakeDriver();
		$this->payload = new SroTestPayload();
		$this->payload->template = $this->template;
		RolloutPayloadRegistry::$extra = array('sro_test' => $this->payload);
	}

	private function makeRun(array $over = array()): ServerRollout {
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', 'sro_test');
		$run->set('sro_target', 'made');
		$run->set('sro_kind', 'provision');
		$run->set('sro_status', 'ready');
		$run->set('sro_provider', 'sro_testcloud');
		$run->set('sro_subject', 'Test Server.example');
		$run->set('sro_region', 'test-east');
		$run->set('sro_instance_type', 'small');
		foreach ($over as $k => $v) { $run->set($k, $v); }
		$run->sealToken('sro-fake-token');
		$run->save();
		harness_register_model('ServerRollout', $run->key);
		harness_defer(function () use ($run) { $run->eraseBundle(); });
		return $run;
	}

	private function reload(ServerRollout $run): ServerRollout {
		return new ServerRollout(intval($run->key), TRUE);
	}

	private function age(ServerRollout $run, int $seconds): void {
		$at = gmdate('Y-m-d H:i:s', time() - $seconds);
		DbConnector::get_instance()->get_db_link()
			->prepare('UPDATE sro_server_rollouts SET sro_status_time = ? WHERE sro_server_rollout_id = ?')
			->execute(array($at, intval($run->key)));
		$run->set_as_stored('sro_status_time', $at);
	}

	private function tokenIn(string $script): string {
		return preg_match('/RUN_TOKEN="\$\{RUN_TOKEN:-([0-9a-f]+)\}"/', $script, $m) ? $m[1] : '';
	}

	/** A run moved to provisioning, with its token. */
	private function bootedRun(): array {
		$run = $this->makeRun();
		$r = new ServerRolloutRunner();
		$r->advance($run);
		$r->advance($run);
		$opts = end($this->driver->instances);
		return array($run, $this->tokenIn((string)($opts['user_data'] ?? '')));
	}

	// ----------------------------------------------------------------- tests

	private function testCreate() {
		section('create: the server is born from the payload\'s script, with no key and no password kept');
		$this->fresh();
		$this->driver->boot_sequence = array('provisioning', 'running');
		$run = $this->makeRun();
		$r = new ServerRolloutRunner();
		$said = $r->advance($run);
		check((string)$run->get('sro_status') === 'booting', 'ready -> booting', $said . ' / ' . (string)$run->get('sro_error'));
		$opts = $this->driver->instances['sro-fake-1'] ?? array();
		check(!isset($opts['authorized_keys']) && !isset($opts['root_pass']), 'no SSH key and no root password are handed to the provider');
		check(($opts['image'] ?? '') === 'test/ubuntu-26.04', 'the image is the provider\'s own default image');
		check(($opts['label'] ?? '') === 'test-server-example-' . $run->key, 'the label is the subject, then the run id', (string)($opts['label'] ?? ''));
		$ud = (string)($opts['user_data'] ?? '');
		check(strpos($ud, 'RUN_ID="${RUN_ID:-' . $run->key . '}"') !== false, 'the script names this run');
		check(strpos($ud, 'GREETING="${GREETING:-hello}"') !== false, 'the payload\'s own field is written in');
		$plane = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
		check(strpos($ud, 'PLANE="${PLANE:-' . $plane . '}"') !== false, 'the script names this site');
		check($run->runTokenMatches($this->tokenIn($ud)), 'the script carries the run\'s live token');
		check((string)$run->get('sro_bundle_sha256') === '', 'a payload that asks for no bundle gets none');
		check((string)$run->get('sro_instance_ip') === '198.51.100.77' && (string)$run->get('sro_instance_ipv6') === '2001:db8::77',
			'both addresses the provider gave are recorded');
		check($r->advance($run) === 'still booting', 'not running yet stays booting');
		check(strpos($r->advance($run), 'report in') !== false && (string)$run->get('sro_status') === 'provisioning', 'running -> provisioning, a wait');
		check($r->advance($run) === 'waiting for the report' && count($this->driver->deleted) === 0, 'provisioning waits and deletes nothing');
		check(strpos($r->advanceCheap($run), 'nothing cheap') !== false, 'the page-load advance leaves the wait alone');
	}

	private function testCreateFails() {
		section('create refused by the provider (4xx): terminal, every credential erased');
		$this->fresh();
		$this->driver->create_error = new CloudComputeException('region invalid', 400);
		$run = $this->makeRun();
		$run->sealSecret('first-password');
		$run->save();
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'failed', 'a 4xx is terminal');
		check((string)$run->get('sro_sealed_token') === '' && (string)$run->get('sro_sealed_run_token') === ''
			&& (string)$run->get('sro_sealed_secret') === '', 'provider token, run token and secret erased');
		check(count($this->driver->deleted) === 0, 'nothing existed, nothing deleted');
	}

	private function testTransient() {
		section('a transient failure before the create goes back to ready; one after it waits in its claim');
		$this->fresh();
		$this->factory_error = new CloudComputeException('try later', 503);
		$run = $this->makeRun();
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'ready', 'nothing was asked of the provider: back to ready');
		check((string)$run->get('sro_sealed_token') !== '', 'the provider token is kept while the run is live');
		check(strpos((string)$run->get('sro_error'), 'Transient') === 0, 'the reason is recorded');
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'booting' && count($this->driver->instances) === 1, 'the next pass creates the server');

		$this->fresh();
		$this->driver->create_error = new CloudComputeException('gateway timeout', 504);
		$run = $this->makeRun();
		$r = new ServerRolloutRunner();
		$r->advance($run);
		check((string)$run->get('sro_status') === 'creating', 'a create whose answer was lost stays in its claim');
		check($r->advance($run) === 'the server is being created' && count($this->driver->instances) === 0,
			'the next pass does not create a second server');
		$this->age($run, ServerRolloutRunner::CREATE_CLAIM_MINUTES * 60 + 60);
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && strpos((string)$run->get('sro_error'), 'test-server-example-' . $run->key) !== false,
			'then it fails, naming the label to look for', (string)$run->get('sro_error'));
	}

	private function testOneWorker() {
		section('two workers find the run ready: one creates');
		$this->fresh();
		$this->driver->boot_sequence = array('provisioning');
		$run = $this->makeRun();
		$stale = $this->reload($run);
		(new ServerRolloutRunner())->advance($run);
		$said = (new ServerRolloutRunner())->advanceCheap($stale);
		check(count($this->driver->instances) === 1, 'the second, holding a copy read while ready, creates nothing', $said);
		check(!$this->reload($run)->claimForCreate(), 'a claim from ready fails once the run has moved');
		$now = $this->reload($run);
		check((string)$now->get('sro_status') === 'booting' && (string)$now->get('sro_instance_id') === 'sro-fake-1', 'the run names the first server');
	}

	private function testInterrupted() {
		section('a create interrupted part-way fails, naming the server to look for');
		$this->fresh();
		$run = $this->makeRun();
		check($run->claimForCreate(), 'the claim moves ready to creating');
		check(!$this->reload($run)->claimForCreate(), 'a second claim fails');
		$r = new ServerRolloutRunner();
		check($r->advance($run) === 'the server is being created', 'a fresh claim is left to its worker');
		$this->age($run, ServerRolloutRunner::CREATE_CLAIM_MINUTES * 60 + 60);
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && strpos((string)$run->get('sro_error'), 'test-server-example-' . $run->key) !== false,
			'a stale claim fails, naming the label', (string)$run->get('sro_error'));
	}

	private function testUnsafeValue() {
		section('a field value that is not shell-safe creates nothing');
		$this->fresh();
		$this->payload->fields = array('GREETING' => 'hello $(reboot)');
		$run = $this->makeRun();
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'failed' && count($this->driver->instances) === 0,
			'refused before the provider is called', (string)$run->get('sro_error'));
		$this->fresh();
		$this->payload->fields = array('RUN_ID' => '7');
		$run = $this->makeRun();
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'failed' && strpos((string)$run->get('sro_error'), 'RUN_ID') !== false,
			'a payload may not set a field the run writes', (string)$run->get('sro_error'));
	}

	private function testBootTimeout() {
		section('boot timeout: the server goes only when the payload allows it');
		$this->fresh();
		$this->driver->boot_sequence = array('provisioning');
		$run = $this->makeRun();
		$r = new ServerRolloutRunner();
		$r->advance($run);
		$this->age($run, ServerRolloutRunner::BOOT_TIMEOUT_SECONDS + 60);
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && in_array('sro-fake-1', $this->driver->deleted, true),
			'a relay-like payload: failed, its half-built server deleted');

		$this->fresh();
		$this->payload->delete_on_failure = false;
		$this->driver->boot_sequence = array('provisioning');
		$run = $this->makeRun();
		$r->advance($run);
		$this->age($run, ServerRolloutRunner::BOOT_TIMEOUT_SECONDS + 60);
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && count($this->driver->deleted) === 0,
			'a site-like payload: failed, its server left for review');
	}

	private function testReportTimeout() {
		section('a server that never reports in fails after the payload\'s own window');
		$this->fresh();
		$this->payload->report_timeout = 600;
		list($run) = $this->bootedRun();
		$this->age($run, 500);
		check((new ServerRolloutRunner())->advance($run) === 'waiting for the report', 'inside the window it waits');
		$this->age($run, 700);
		check(strpos((new ServerRolloutRunner())->advance($run), 'report timeout') !== false
			&& (string)$run->get('sro_status') === 'failed', 'past it the run fails');
		check(in_array('sro-fake-1', $this->driver->deleted, true) && (string)$run->get('sro_sealed_run_token') === '',
			'the server is deleted and the token erased');
	}

	private function testDriverChoosesHandover() {
		section('a driver with CloudFirstBootScript decides how the script is handed over');
		$this->fresh();
		$this->driver = new SroFakeScriptDriver();
		$run = $this->makeRun();
		(new ServerRolloutRunner())->advance($run);
		$opts = $this->driver->instances['sro-fake-1'] ?? array();
		check(($opts['provider_script'] ?? '') === 'own-test-east' && !isset($opts['user_data']), 'the driver\'s own options are used');
		$asked = $this->driver->asked[0] ?? array();
		check(($asked[1] ?? '') === $this->template && ($asked[2]['GREETING'] ?? '') === 'hello'
			&& ($asked[2]['RUN_ID'] ?? '') === (string)$run->key, 'it is handed the template and every field');
	}

	private function testLinodeHandover() {
		section('Linode: Metadata where the region has it, a StackScript with the fields where not');
		$history = array();
		$mock = new MockHandler(array(
			new Response(200, array(), json_encode(array('id' => 'us-east', 'capabilities' => array('Linodes', 'Metadata')))),
			new Response(200, array(), json_encode(array('id' => 'ap-old', 'capabilities' => array('Linodes')))),
			new Response(200, array(), json_encode(array('data' => array()))),
			new Response(200, array(), json_encode(array('id' => 4242))),
		));
		$stack = HandlerStack::create($mock);
		$stack->push(Middleware::history($history));
		$linode = new LinodeComputeDriver('not-a-token', new Client(array('handler' => $stack, 'base_uri' => LinodeComputeDriver::API_BASE)));
		$fields = array('PLANE' => 'https://site.example', 'RUN_ID' => '9', 'RUN_TOKEN' => 'abc', 'GREETING' => 'hello');
		$rendered = FirstBootScript::render($this->template, $fields);
		$opts = $linode->firstBootOptions('us-east', $rendered, $this->template, $fields);
		check(($opts['user_data'] ?? '') === $rendered && !isset($opts['stackscript_id']), 'a Metadata region takes the rendered script as user_data');
		$opts = $linode->firstBootOptions('ap-old', $rendered, $this->template, $fields);
		check(($opts['stackscript_id'] ?? '') === '4242' && ($opts['stackscript_data']['GREETING'] ?? '') === 'hello'
			&& ($opts['stackscript_data']['RUN_TOKEN'] ?? '') === 'abc', 'elsewhere a StackScript with the fields as its values');
		$sent = json_decode((string)($history[3]['request'] ?? null)?->getBody(), true);
		check(preg_match('/^joinery-test-first-boot-[0-9a-f]{8}$/', (string)($sent['label'] ?? '')) === 1
			&& strpos((string)($sent['script'] ?? ''), '<UDF name="GREETING"') !== false
			&& strpos((string)($sent['script'] ?? ''), '${GREETING-__GREETING__}') !== false && ($sent['images'] ?? array()) === array('linode/ubuntu26.04'),
			'the StackScript is labelled by its template, declares each field and keeps the placeholders', json_encode($sent));
	}

	private function testUpdate() {
		section('update: waits for the payload, then re-images the SAME server');
		$this->fresh();
		$this->driver = new SroFakeRebuildDriver();
		$this->payload->before_rebuild = 'the spool still holds mail';
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-existing', 'sro_region' => ''));
		$r = new ServerRolloutRunner();
		$said = $r->advance($run);
		check((string)$run->get('sro_status') === 'draining' && strpos($said, 'spool') !== false, 'the payload\'s reason holds the run', $said);
		check(strpos($r->advanceCheap($run), 'nothing cheap') !== false, 'the page-load advance never asks the payload');
		$this->payload->before_rebuild = '';
		$r->advance($run);
		check((string)$run->get('sro_status') === 'rebuilding', 'cleared, it moves to rebuilding');
		$r->advance($run);
		check((string)$run->get('sro_status') === 'booting' && count($this->driver->rebuilds) === 1
			&& $this->driver->rebuilds[0][0] === 'sro-existing' && count($this->driver->instances) === 0,
			'the same server is re-imaged; nothing is created');
		check((string)$run->get('sro_region') === 'test-east', 'the region was asked of the provider first');
		$ud = (string)($this->driver->rebuilds[0][1]['user_data'] ?? '');
		check($run->runTokenMatches($this->tokenIn($ud)), 'a fresh run token rides in the re-image');
		$this->age($run, ServerRolloutRunner::BOOT_TIMEOUT_SECONDS + 60);
		$this->driver->boot_sequence = array('provisioning');
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && count($this->driver->deleted) === 0, 'a failed update deletes nothing');

		$this->fresh();
		$this->driver = new SroFakeRebuildDriver();
		$this->payload->refuse_rebuild = 'This relay serves other sites.';
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-existing'));
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && (string)$run->get('sro_error') === 'This relay serves other sites.'
			&& count($this->driver->rebuilds) === 0, 'the payload\'s refusal fails the run and touches nothing');
	}

	private function testSecret() {
		section('GET /rollout/secret: once, and only from the server');
		$this->fresh();
		list($run, $token) = $this->bootedRun();
		$run->sealSecret('first-admin-password');
		$run->save();
		$id = (string)$run->key;
		check(ServerRolloutEndpoint::processSecret($id, 'wrong', '198.51.100.77')['status'] === 403, 'a wrong token is refused');
		check(ServerRolloutEndpoint::processSecret($id, $token, '203.0.113.9')['status'] === 403, 'another address is refused');
		$got = ServerRolloutEndpoint::processSecret($id, $token, '2001:DB8:0::77');
		check($got['status'] === 200 && ($got['secret'] ?? '') === 'first-admin-password', 'the server\'s IPv6 gets it', json_encode(array('status' => $got['status'])));
		check(ServerRolloutEndpoint::processSecret($id, $token, '198.51.100.77')['status'] === 410, 'a second fetch gets nothing');
		check((string)$this->reload($run)->get('sro_sealed_secret') === '', 'the value is erased once handed over');
	}

	private function testBorn() {
		section('POST /rollout/born');
		$this->fresh();
		list($run, $token) = $this->bootedRun();
		$id = intval($run->key);
		$good = json_encode(array('report' => array('run_id' => (string)$id, 'public_ip' => '198.51.100.77', 'note' => 'ready'),
			'signature' => 'signed-' . $id));
		check(ServerRolloutEndpoint::processBorn($good, 'wrong', '198.51.100.77')['status'] === 403, 'a wrong token is refused');
		check(ServerRolloutEndpoint::processBorn($good, $token, '203.0.113.9')['status'] === 403, 'a report from another address is refused');
		$lying = json_encode(array('report' => array('run_id' => (string)$id, 'public_ip' => '203.0.113.9'), 'signature' => 'signed-' . $id));
		check(ServerRolloutEndpoint::processBorn($lying, $token, '198.51.100.77')['status'] === 403, 'a report naming another address is refused');
		check(ServerRolloutEndpoint::processBorn('{"report":', $token, '198.51.100.77')['status'] === 400, 'garbage is a 400');
		$unsigned = json_encode(array('report' => array('run_id' => (string)$id, 'public_ip' => '198.51.100.77')));
		$r = ServerRolloutEndpoint::processBorn($unsigned, $token, '198.51.100.77');
		check($r['status'] === 409 && $r['error'] === 'The report is not signed.', 'the payload\'s own refusal is a 409 with its reason', json_encode($r));
		$now = $this->reload($run);
		check((string)$now->get('sro_status') === 'provisioning' && !(bool)$now->get('sro_run_token_spent')
			&& count($this->payload->completed) === 0, 'no refusal moved the run, spent the token or completed anything');

		$r = ServerRolloutEndpoint::processBorn($good, $token, '2001:db8::77');
		check($r['status'] === 200, 'a good report from the server\'s IPv6 is accepted', json_encode($r));
		check(count($this->payload->completed) === 1 && ($this->payload->completed[0][1]['note'] ?? '') === 'ready', 'the payload completed with the report');
		$done = $this->reload($run);
		check((string)$done->get('sro_status') === 'done' && (string)$done->get('sro_done_time') !== '', 'the run is done');
		check((bool)$done->get('sro_run_token_spent') && (string)$done->get('sro_sealed_run_token') === ''
			&& (string)$done->get('sro_sealed_token') === '', 'the token is spent and every credential erased');
		check($this->payload->after_done === array(array($id, 'done')), 'the payload\'s afterDone ran once, with the run done',
			json_encode($this->payload->after_done));
		check(ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.77')['status'] === 403, 'the spent token is refused');

		$this->fresh();
		$this->payload->fail_after_done = 'the check fell over';
		list($run, $token) = $this->bootedRun();
		$id = intval($run->key);
		$good = json_encode(array('report' => array('run_id' => (string)$id, 'public_ip' => '198.51.100.77'),
			'signature' => 'signed-' . $id));
		$r = ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.77');
		check($r['status'] === 200 && (string)$this->reload($run)->get('sro_status') === 'done'
			&& count($this->payload->after_done) === 1, 'an afterDone that throws leaves the run done', json_encode($r));
	}

	private function testFailed() {
		section('POST /rollout/failed: the log\'s end is kept and the run fails');
		$this->fresh();
		list($run, $token) = $this->bootedRun();
		$body = json_encode(array('run_id' => (string)$run->key, 'log' => "step one\nstep two\nERROR: apt could not reach its mirror\n"));
		check(ServerRolloutEndpoint::processFailed($body, $token, '203.0.113.9')['status'] === 403, 'another address is refused');
		check(ServerRolloutEndpoint::processFailed($body, $token, '198.51.100.77')['status'] === 200, 'the server\'s report is taken');
		$now = $this->reload($run);
		check((string)$now->get('sro_status') === 'failed' && strpos((string)$now->get('sro_error'), 'apt could not reach its mirror') !== false
			&& strpos((string)$now->get('sro_failed_log'), 'step one') !== false, 'the run fails, naming the last line and keeping the log');
		check(in_array('sro-fake-1', $this->driver->deleted, true), 'the half-built server is deleted (the payload allows it)');
	}

	private function testBundle() {
		section('GET /rollout/bundle and /agent: the run\'s own copies, by hash');
		if (!is_file(PathHelper::getIncludePath('agent_dist/support_bundle.tar.gz'))) {
			harness_skip('the bundle is served', 'no agent_dist/support_bundle.tar.gz on this site');
			return;
		}
		$this->fresh();
		$this->payload->bundle = true;
		list($run, $token) = $this->bootedRun();
		$sha = (string)$run->get('sro_bundle_sha256');
		$ud = (string)(end($this->driver->instances)['user_data'] ?? '');
		check($sha !== '' && is_file($run->bundlePath()), 'the run holds its own copy of the bundle');
		check(strpos($ud, $sha) === false, 'the hash rides as a field, not in a template that does not ask for it');
		$r = ServerRolloutEndpoint::processFile('bundle', (string)$run->key, $sha, $token);
		check($r['status'] === 200 && $r['path'] === $run->bundlePath(), 'a live token naming the hash is served the copy');
		check(ServerRolloutEndpoint::processFile('bundle', (string)$run->key, str_repeat('0', 64), $token)['status'] === 409, 'the wrong hash is refused');
		check(ServerRolloutEndpoint::processFile('bundle', (string)$run->key, $sha, 'wrong')['status'] === 403, 'the wrong token is refused');
		$agent = (string)$run->get('sro_agent_sha256');
		if ($agent !== '') {
			check(ServerRolloutEndpoint::processFile('agent', (string)$run->key, $agent, $token)['status'] === 200, 'the agent kit is served by its hash');
		}
		$run->failIfLive('test over');
		check(!is_file($run->bundlePath()), 'an end state erases the copy');
	}

	private function testPayloadGone() {
		section('a run whose payload this site no longer has fails, and deletes nothing');
		$this->fresh();
		list($run) = $this->bootedRun();
		RolloutPayloadRegistry::$extra = array();
		$said = (new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'failed' && count($this->driver->deleted) === 0
			&& strpos((string)$run->get('sro_error'), 'test-server-example-' . $run->key) !== false,
			'failed, naming the server left at the provider', $said . ' / ' . (string)$run->get('sro_error'));
	}

	private function testStaleCopies() {
		section('a copy read before the report cannot undo it; two reports at once complete once');
		$this->fresh();
		list($run, $token) = $this->bootedRun();
		$stale = $this->reload($run);
		$good = json_encode(array('report' => array('run_id' => (string)$run->key, 'public_ip' => '198.51.100.77'),
			'signature' => 'signed-' . $run->key));
		check(ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.77')['status'] === 200, 'the report completes the run');
		check(!$stale->failIfLive('late timeout'), 'a stale copy cannot fail a done run');
		$this->age($stale, 7200);
		(new ServerRolloutRunner())->advance($stale);
		$now = $this->reload($run);
		check((string)$now->get('sro_status') === 'done' && count($this->driver->deleted) === 0,
			'advancing the stale copy leaves the run done and its server alone');

		$this->fresh();
		list($run, $token) = $this->bootedRun();
		check($run->claimReport(), 'the first report claims the token');
		check(!$this->reload($run)->claimReport(), 'a second report at once does not');
		check(!$this->reload($run)->failIfLive('timeout while completing'), 'a timeout cannot fail a run whose report is being completed');
		$run->releaseReport();
		$this->payload->fail_complete = 'The address list did not land.';
		$good = json_encode(array('report' => array('run_id' => (string)$run->key, 'public_ip' => '198.51.100.77'),
			'signature' => 'signed-' . $run->key));
		$r = ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.77');
		$now = $this->reload($run);
		check($r['status'] === 409 && (string)$now->get('sro_status') === 'provisioning' && !(bool)$now->get('sro_run_token_spent'),
			'a payload that refuses to complete gives the token back for the next report', json_encode($r));
		$this->payload->fail_complete = '';
		check(ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.77')['status'] === 200, 'and the next report completes');

		$this->fresh();
		$this->payload->report_timeout = 5400;
		list($run, $token) = $this->bootedRun();
		$this->age($run, 3660);
		check($run->claimReport(), 'a report claimed at minute 61 of a 90-minute window');
		$this->age($run, 5460);
		(new ServerRolloutRunner())->advance($run);
		check((string)$this->reload($run)->get('sro_status') === 'provisioning' && count($this->driver->deleted) === 0,
			'is not timed out while it completes (the guard reads when the report was claimed)');
		$run->releaseReport();
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'failed', 'given back, the timeout applies again');

		$this->fresh();
		$this->driver = new SroFakeRebuildDriver();
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-existing', 'sro_status' => 'rebuilding',
			'sro_instance_ip' => '198.51.100.77'));
		$token = $run->issueRunToken(3600);
		$run->save();
		$run->moveStatus('rebuilding', 'reimaging');
		$good = json_encode(array('report' => array('run_id' => (string)$run->key, 'public_ip' => '198.51.100.77'),
			'signature' => 'signed-' . $run->key));
		check(ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.77')['status'] === 200
			&& (string)$this->reload($run)->get('sro_status') === 'done',
			'a server that reports while its re-image\'s answer was lost is believed, and the run is done');

		$this->fresh();
		$this->driver = new SroFakeRebuildDriver();
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-existing', 'sro_status' => 'rebuilding'));
		check($run->moveStatus('rebuilding', 'reimaging') && !$this->reload($run)->moveStatus('rebuilding', 'reimaging'),
			'one worker claims a re-image');
	}

	private function testUpdateNeedsRebuildFirstBoot() {
		section('an update on a provider whose rebuild cannot carry a first boot is refused before anything is touched');
		$this->fresh();
		$this->payload->before_rebuild = 'should never be asked';
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-existing'));
		(new ServerRolloutRunner())->advance($run);
		check((string)$run->get('sro_status') === 'failed' && strpos((string)$run->get('sro_error'), 'cannot be updated') !== false
			&& count($this->driver->rebuilds) === 0 && count($this->driver->instances) === 0,
			'with no swap and no name to move either, failed with nothing re-imaged or created', (string)$run->get('sro_error'));
		$refused = false;
		try {
			(new HetznerComputeDriver('not-a-token'))->rebuildInstance('1', array('image' => 'ubuntu-26.04', 'user_data' => '#!/bin/sh'));
		} catch (CloudComputeException $e) {
			$refused = (int)$e->getCode() === 400;
		}
		check($refused, 'Hetzner refuses a rebuild handed user data rather than dropping it');
		check(!in_array('CloudRebuildFirstBoot', class_implements('HetznerComputeDriver') ?: array(), true)
			&& in_array('CloudRebuildFirstBoot', class_implements('LinodeComputeDriver') ?: array(), true),
			'Linode says its rebuild carries a first boot; Hetzner does not');
	}

	private function testPollErrorsTimeOut() {
		section('a provider that keeps failing the boot poll still times out');
		$this->fresh();
		$this->driver->boot_sequence = array('provisioning');
		$run = $this->makeRun();
		$r = new ServerRolloutRunner();
		$r->advance($run);
		$this->driver->poll_error = new CloudComputeException('bad gateway', 502);
		check(strpos($r->advance($run), 'transient') !== false && (string)$run->get('sro_status') === 'booting', 'a failed poll is tried again');
		$this->age($run, ServerRolloutRunner::BOOT_TIMEOUT_SECONDS + 60);
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed', 'past the boot window the run fails though the poll still errors');
	}

	private function testUpdateBySwap() {
		section('update by swap: a new server, then the two addresses swapped while both are off');
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-old', 'sro_instance_ip' => '198.51.100.10',
			'sro_region' => ''));
		$r = new ServerRolloutRunner();
		$r->advance($run);
		check((string)$run->get('sro_update_path') === 'swap' && (string)$run->get('sro_replaces_instance_id') === 'sro-old'
			&& (string)$run->get('sro_replaces_ip') === '198.51.100.10' && (string)$run->get('sro_region') === 'test-east',
			'the swap path is chosen and the old server set aside, in its region');
		check((string)$run->get('sro_status') === 'booting' && (string)$run->get('sro_instance_id') === 'sro-fake-1',
			'a new server is created beside it');
		$r->advance($run);
		$token = $this->tokenIn((string)($this->driver->instances['sro-fake-1']['user_data'] ?? ''));
		$good = json_encode(array('report' => array('run_id' => (string)$run->key, 'public_ip' => '198.51.100.77'),
			'signature' => 'signed-' . $run->key));
		check(ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.77')['status'] === 200, 'the new server\'s report is taken');
		$run = $this->reload($run);
		check((string)$run->get('sro_status') === 'switching' && count($this->payload->completed) === 0,
			'held: nothing moves to the new server before it holds the old address');
		$steps = array();
		for ($i = 0; $i < 10 && (string)$run->get('sro_status') === 'switching'; $i++) {
			$steps[] = $r->advance($run);
		}
		check((string)$run->get('sro_status') === 'done', 'the switch-over finishes', implode(' | ', $steps));
		check(count($this->driver->swaps) === 1 && ($this->driver->swaps[0]['198.51.100.10'] ?? '') === 'sro-fake-1'
			&& ($this->driver->swaps[0]['198.51.100.77'] ?? '') === 'sro-old', 'the addresses were swapped once, both servers off');
		check(($this->payload->completed[0][1]['public_ip'] ?? '') === '198.51.100.10',
			'the payload completed with the address the new server now holds');
		check($this->driver->deleted === array('sro-old'), 'the old server is deleted, and only it');
		check($this->driver->released === array('198.51.100.77', '198.51.100.10'),
			'both moved addresses go with their servers again: the old server\'s final one, and the one the new server took over');
		check($this->driver->getInstance('sro-fake-1')['status'] === 'running', 'the new server is running again');

		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-old', 'sro_instance_ip' => '198.51.100.10'));
		$r->advance($run);
		$r->advance($run);
		$token = $this->tokenIn((string)($this->driver->instances['sro-fake-1']['user_data'] ?? ''));
		ServerRolloutEndpoint::processBorn(json_encode(array('report' => array('run_id' => (string)$run->key,
			'public_ip' => '198.51.100.77'), 'signature' => 'signed-' . $run->key)), $token, '198.51.100.77');
		$this->payload->refuse_rebuild = 'The old relay still holds mail.';
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && $this->driver->deleted === array('sro-fake-1')
			&& count($this->driver->swaps) === 0, 'refused before the swap: the new server goes, the old one is untouched');

		// The provider refuses the swap after both are off: the old server is
		// booted again and the new one deleted.
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-old', 'sro_instance_ip' => '198.51.100.10'));
		$r->advance($run);
		$r->advance($run);
		$token = $this->tokenIn((string)($this->driver->instances['sro-fake-1']['user_data'] ?? ''));
		ServerRolloutEndpoint::processBorn(json_encode(array('report' => array('run_id' => (string)$run->key,
			'public_ip' => '198.51.100.77'), 'signature' => 'signed-' . $run->key)), $token, '198.51.100.77');
		$this->driver->swap_error = new CloudComputeException('address is locked', 422);
		for ($i = 0; $i < 6 && (string)$this->reload($run)->get('sro_status') === 'switching'; $i++) {
			$r->advance($run);
		}
		check((string)$run->get('sro_status') === 'failed' && $this->driver->getInstance('sro-old')['status'] === 'running'
			&& $this->driver->deleted === array('sro-fake-1') && strpos((string)$run->get('sro_error'), 'carries on') !== false,
			'a swap refused while both are off boots the old server again and deletes the new one', (string)$run->get('sro_error'));

		// The new server's completion is refused once (its list has not landed):
		// asked again next pass, and the switch-over still finishes.
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-old', 'sro_instance_ip' => '198.51.100.10'));
		$r->advance($run);
		$r->advance($run);
		$token = $this->tokenIn((string)($this->driver->instances['sro-fake-1']['user_data'] ?? ''));
		ServerRolloutEndpoint::processBorn(json_encode(array('report' => array('run_id' => (string)$run->key,
			'public_ip' => '198.51.100.77'), 'signature' => 'signed-' . $run->key)), $token, '198.51.100.77');
		$this->payload->fail_complete = 'The address list did not land.';
		$said = array();
		for ($i = 0; $i < 8 && (string)$this->reload($run)->get('sro_switch_step') !== 'complete'; $i++) {
			$said[] = $r->advance($run);
		}
		$said[] = $r->advance($run);
		$this->payload->fail_complete = '';
		for ($i = 0; $i < 6 && (string)$this->reload($run)->get('sro_status') === 'switching'; $i++) {
			$said[] = $r->advance($run);
		}
		check((string)$run->get('sro_status') === 'done' && in_array('the new server is not ready yet: The address list did not land.', $said, true)
			&& ($this->payload->completed[0][1]['public_ip'] ?? '') === '198.51.100.10',
			'a refused completion is asked again, at the right address, and the switch-over finishes', implode(' | ', $said));

				// Deleting the old server fails for a moment: tried again, then done.
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$this->driver->delete_errors = array(new CloudComputeException('try later', 503));
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-old', 'sro_instance_ip' => '198.51.100.10'));
		$r->advance($run);
		$r->advance($run);
		$token = $this->tokenIn((string)($this->driver->instances['sro-fake-1']['user_data'] ?? ''));
		ServerRolloutEndpoint::processBorn(json_encode(array('report' => array('run_id' => (string)$run->key,
			'public_ip' => '198.51.100.77'), 'signature' => 'signed-' . $run->key)), $token, '198.51.100.77');
		$said = array();
		for ($i = 0; $i < 12 && (string)$this->reload($run)->get('sro_status') === 'switching'; $i++) {
			$said[] = $r->advance($run);
		}
		check((string)$run->get('sro_status') === 'done' && $this->driver->deleted === array('sro-old')
			&& in_array('deleting the old server - will retry', $said, true), 'a delete that fails for a moment is tried again', implode(' | ', $said));

		// Releasing an address fails for a moment: tried again before the old
		// server is deleted; one the provider refuses is named on the done run.
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$this->driver->release_errors = array('198.51.100.77' => array(new CloudComputeException('try later', 503)),
			'198.51.100.10' => array(new CloudComputeException('not allowed', 403), new CloudComputeException('not allowed', 403)));
		$run = $this->switchedRun($r);
		$said = array();
		for ($i = 0; $i < 12 && (string)$this->reload($run)->get('sro_status') === 'switching'; $i++) {
			$said[] = $r->advance($run);
		}
		check(in_array('releasing addresses - will retry', $said, true)
			&& array_search('releasing addresses - will retry', $said) < count($said) - 1
			&& in_array('198.51.100.77', $this->driver->released, true), 'a release that fails for a moment is tried again', implode(' | ', $said));
		check((string)$run->get('sro_status') === 'done' && $this->driver->deleted === array('sro-old')
			&& strpos((string)$run->get('sro_error'), '198.51.100.10 is still kept at the provider') !== false,
			'a release the provider refuses is named on the finished run', (string)$run->get('sro_error'));

		// The hand-over is refused after the addresses moved: both servers are
		// kept, and each address goes with whichever server holds it.
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$this->payload->refuse_hand_over = 'The old relay will not let go.';
		$run = $this->switchedRun($r);
		for ($i = 0; $i < 12 && (string)$this->reload($run)->get('sro_status') === 'switching'; $i++) {
			$r->advance($run);
		}
		$released = $this->driver->released;
		sort($released);
		check((string)$run->get('sro_status') === 'failed' && $this->driver->deleted === array()
			&& $released === array('198.51.100.10', '198.51.100.77')
			&& strpos((string)$run->get('sro_error'), 'Both were kept') !== false,
			'a swap failing after the move keeps both servers and lets both addresses go with them', (string)$run->get('sro_error'));

		// The swap itself is refused: what it may have marked kept goes with its
		// server before the new one is deleted.
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$this->driver->swap_error = new CloudComputeException('address is locked', 422);
		$run = $this->switchedRun($r);
		for ($i = 0; $i < 6 && (string)$this->reload($run)->get('sro_status') === 'switching'; $i++) {
			$r->advance($run);
		}
		$released = $this->driver->released;
		sort($released);
		check((string)$run->get('sro_status') === 'failed' && $released === array('198.51.100.10', '198.51.100.77')
			&& $this->driver->deleted === array('sro-fake-1'), 'a refused swap releases both addresses, then deletes the new server');

		// The swap stops with both addresses taken off and neither assigned:
		// each goes back on its own server, so the new one's goes with it.
		$this->fresh();
		$this->driver = new SroFakeSwapDriver();
		$this->driver->half_way = new CloudComputeException('address is locked', 422);
		$run = $this->switchedRun($r);
		for ($i = 0; $i < 6 && (string)$this->reload($run)->get('sro_status') === 'switching'; $i++) {
			$r->advance($run);
		}
		check((string)$run->get('sro_status') === 'failed' && $this->driver->getInstance('sro-old')['ip'] === '198.51.100.10'
			&& ($this->driver->servers['sro-fake-1']['ip'] ?? '') === '198.51.100.77' && $this->driver->deleted === array('sro-fake-1')
			&& in_array('198.51.100.77', $this->driver->released, true),
			'a swap stopped with both addresses off puts each back on its server before the new one is deleted', (string)$run->get('sro_error'));
	}

	/** A swap update whose new server has reported in: the next pass starts the switch-over. */
	private function switchedRun(ServerRolloutRunner $r): ServerRollout {
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-old', 'sro_instance_ip' => '198.51.100.10'));
		$r->advance($run);
		$r->advance($run);
		$token = $this->tokenIn((string)($this->driver->instances['sro-fake-1']['user_data'] ?? ''));
		ServerRolloutEndpoint::processBorn(json_encode(array('report' => array('run_id' => (string)$run->key,
			'public_ip' => '198.51.100.77'), 'signature' => 'signed-' . $run->key)), $token, '198.51.100.77');
		return $this->reload($run);
	}

	private function testUpdateByRename() {
		section('update by name move: a new server, then the old one goes once the payload lets it');
		$this->fresh();
		$this->payload->address_name = 'mx.rename.example';
		$this->payload->hand_over = array('Point mx.rename.example at 198.51.100.77.', '');
		$run = $this->makeRun(array('sro_kind' => 'upgrade', 'sro_instance_id' => 'sro-old', 'sro_instance_ip' => '198.51.100.10'));
		$r = new ServerRolloutRunner();
		$r->advance($run);
		check((string)$run->get('sro_update_path') === 'rename' && (string)$run->get('sro_replaces_instance_id') === 'sro-old',
			'with no re-image and no swap, the name move is chosen');
		$r->advance($run);
		$token = $this->tokenIn((string)($this->driver->instances['sro-fake-1']['user_data'] ?? ''));
		ServerRolloutEndpoint::processBorn(json_encode(array('report' => array('run_id' => (string)$run->key,
			'public_ip' => '198.51.100.77'), 'signature' => 'signed-' . $run->key)), $token, '198.51.100.77');
		$run = $this->reload($run);
		check((string)$run->get('sro_status') === 'handing_over' && count($this->payload->completed) === 1,
			'the feature moves to the new server at once');
		check($this->payload->after_done === array(), 'afterDone waits for the hand-over: the run is not done yet');
		$r->advance($run);
		check((string)$run->get('sro_status') === 'handing_over' && strpos((string)$run->get('sro_error'), 'Point mx.rename.example') !== false
			&& count($this->driver->deleted) === 0, 'while the payload waits, the page says for what and nothing is deleted');
		$plan = $run->nameMovePlan();
		$records = $plan ? array_map(function ($rec) { return $rec->type . ' ' . $rec->name . ' ' . $rec->value; }, $plan->getRecords()) : array();
		check($records === array('A mx.rename.example 198.51.100.77') && $plan->getOwner() === 'sro_test',
			'the page\'s publish box is offered the name at the new address, owned by the payload', json_encode($records));
		$r->advance($run);
		check((string)$run->get('sro_status') === 'done' && $this->driver->deleted === array('sro-old')
			&& ($this->payload->handovers[0]['instance_id'] ?? '') === 'sro-old', 'then the old server is deleted and the run is done');
		check($this->payload->after_done === array(array(intval($run->key), 'done')), 'and afterDone runs then, once');
		check($run->nameMovePlan() === null, 'and nothing is offered to publish once it is done');
	}

	private function broughtRun(): ServerRollout {
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', 'sro_test');
		$run->set('sro_target', 'brought');
		$run->set('sro_kind', 'provision');
		$run->set('sro_status', 'waiting');
		$run->set('sro_subject', 'mx.brought.example');
		$run->save();
		harness_register_model('ServerRollout', $run->key);
		return $run;
	}

	private function hello(string $code, string $from, string $match = 'AB12-CD', string $link = ''): array {
		return ServerRolloutEndpoint::processHello(json_encode(array('code' => $code, 'match' => $match, 'link' => $link)), $from);
	}

	private function testBrought() {
		section('a brought server: one fixed script, a code at its prompt, the owner confirms the address');
		$this->fresh();
		$this->driver->create_error = new CloudComputeException('a brought run never asks a provider', 400);
		$fixed = ServerRolloutEndpoint::broughtScript('sro_test');
		check($fixed !== '' && strpos($fixed, 'PAYLOAD="sro_test"') !== false && strpos($fixed, 'CODE="__CODE__"') !== false
			&& strpos($fixed, rtrim((string)LibraryFunctions::get_absolute_url(), '/')) !== false,
			'the script names this site and the payload, and carries no code');
		check(ServerRolloutEndpoint::broughtScript('no_such_payload') === '', 'an unknown payload has no script');
		$file = harness_scratch_dir('server_rollout_brought') . '/fixed.sh';
		file_put_contents($file, $fixed);
		exec('bash -n ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
		check($rc === 0, 'the fixed script is valid shell', implode("\n", $out));
		// The short code is made under the script's own set -euo pipefail.
		$from = strpos($fixed, '# --- which server this is');
		$to = strpos($fixed, '# One call to hello');
		$block = harness_scratch_dir('server_rollout_brought') . '/match.sh';
		file_put_contents($block, "set -euo pipefail\nsay() { echo \"\$*\"; }\nstop() { echo STOP; exit 1; }\n"
			. substr($fixed, $from, $to - $from) . "echo \"MATCH=\${MATCH}\"\n");
		$made = (string)shell_exec('bash ' . escapeshellarg($block) . ' 2>&1');
		check(preg_match('/^MATCH=[A-Z0-9]{4}-[A-Z0-9]{2}$/m', $made) === 1, 'the script makes its short code and carries on', $made);
		check(ServerRolloutEndpoint::broughtScript('relay_shard') === '' && ServerRolloutEndpoint::broughtScript('relay') !== '',
			'only a payload that accepts a brought server has a script (a relay does, a fleet shard does not)');

		$run = $this->broughtRun();
		$r = new ServerRolloutRunner();
		$code = $r->openCommand($run);
		check(ServerRollout::parseCode($code) !== null && strpos($code, (string)$run->key . '-') === 0, 'the code names its run');
		$startup = ServerRolloutEndpoint::broughtScript('sro_test', $code);
		check(strpos($startup, 'CODE="' . $code . '"') !== false, 'the startup-box copy carries the code');
		$token = ServerRollout::parseCode($code)[1];
		check(ServerRolloutEndpoint::processFile('bundle', (string)$run->key, 'x', $token, '198.51.100.20')['status'] === 403,
			'before a server is confirmed it is handed nothing');

		check(($this->hello($code, '203.0.113.5', 'ZZZZ-99')['data']['state'] ?? '') === 'waiting', 'a caller is told to wait');
		check(($this->hello($code, '198.51.100.20')['data']['state'] ?? '') === 'waiting', 'so is the owner\'s server');
		$run = $this->reload($run);
		$seen = $run->seen();
		check((string)$run->get('sro_status') === 'confirming' && count($seen) === 2 && $seen[1]['match'] === 'AB12-CD',
			'both are noted with the code each shows; the run is confirming');
		for ($i = 1; $i <= 7; $i++) {
			$this->hello($code, '192.0.2.' . $i, 'QQQQ-QQ');
		}
		check(count($this->reload($run)->seen()) === ServerRollout::SEEN_ADDRESSES_MAX, 'only the newest few callers are kept');
		$before = count($this->reload($run)->seen());
		for ($i = 1; $i <= 7; $i++) {
			$this->hello($code, '2001:db8:77:1::' . dechex($i), 'VVVV-VV');
		}
		$v6 = array_filter($this->reload($run)->seen(), function ($e) { return strpos((string)$e['ip'], '2001:db8:77:1:') === 0; });
		check(count($v6) === 1, 'callers from one IPv6 /64 are one entry, so they cannot crowd the list');
		$this->hello($code, '198.51.100.20');
		check(in_array('198.51.100.20', array_column($this->reload($run)->seen(), 'ip'), true),
			'the owner\'s server calling again is listed again');
		check($this->hello('1-' . str_repeat('a', 64), '198.51.100.20')['status'] === 403, 'a wrong code is refused');

		$run = $this->reload($run);
		check(!$r->confirmServer($run, '203.0.113.99'), 'an address that never called cannot be confirmed');
		DbConnector::get_instance()->get_db_link()->prepare('UPDATE sro_server_rollouts SET sro_run_token_expires = ? WHERE sro_server_rollout_id = ?')
			->execute(array(gmdate('Y-m-d H:i:s', time() + 120), intval($run->key)));
		$run = $this->reload($run);
		check($r->confirmServer($run, '198.51.100.20') && (string)$run->get('sro_status') === 'provisioning'
			&& (string)$run->get('sro_instance_ip') === '198.51.100.20', 'the owner confirms their server');
		check(strtotime((string)$this->reload($run)->get('sro_run_token_expires') . ' UTC') >= time() + $this->payload->report_timeout,
			'confirming late in the code\'s life gives the build its whole report window');
		$go = $this->hello($code, '198.51.100.20');
		$script = (string)($go['data']['script'] ?? '');
		check(($go['data']['state'] ?? '') === 'go' && strpos($script, 'RUN_TOKEN="${RUN_TOKEN:-' . $token . '}"') !== false
			&& strpos($script, 'GREETING="${GREETING:-hello}"') !== false, 'the confirmed server is handed the payload\'s script');
		check(($this->hello($code, '203.0.113.5')['data']['state'] ?? '') === 'waiting', 'any other caller is still told to wait');
		check(($this->hello($code, '2001:db8::20', 'AB12-CD', 'not-the-value')['data']['state'] ?? '') === 'waiting'
			&& (string)$this->reload($run)->get('sro_instance_ipv6') === '', 'a wrong link value links nothing');
		check(($this->hello($code, '2001:db8::20', 'AB12-CD', (string)$go['data']['link'])['data']['state'] ?? '') === 'linked'
			&& (string)$this->reload($run)->get('sro_instance_ipv6') === '2001:db8::20', 'the value handed over links its other address');
		$run = $this->reload($run);
		$run->sealSecret('first-password');
		$run->save();
		check(ServerRolloutEndpoint::processSecret((string)$run->key, $token, '203.0.113.5')['status'] === 403
			&& ServerRolloutEndpoint::processSecret((string)$run->key, $token, '2001:db8::20')['status'] === 200,
			'the secret goes only to the confirmed server, either address');
		$good = json_encode(array('report' => array('run_id' => (string)$run->key, 'public_ip' => '198.51.100.20'),
			'signature' => 'signed-' . $run->key));
		check(ServerRolloutEndpoint::processBorn($good, $token, '198.51.100.20')['status'] === 200
			&& (string)$this->reload($run)->get('sro_status') === 'done', 'its report completes the run');
		check(count($this->driver->instances) === 0 && count($this->driver->deleted) === 0, 'no provider was asked for anything');

		// Not mine ends the code at once.
		$this->fresh();
		$run = $this->broughtRun();
		$code = $r->openCommand($run);
		$this->hello($code, '203.0.113.5');
		$r->refuseServer($this->reload($run), '203.0.113.5');
		check((string)$this->reload($run)->get('sro_status') === 'failed' && $this->hello($code, '198.51.100.20')['status'] === 403,
			'Not mine fails the run and the code stops working');

		// A new command ends the old code.
		$this->fresh();
		$run = $this->broughtRun();
		$old_code = $r->openCommand($run);
		$this->hello($old_code, '203.0.113.5');
		$new_code = $r->openCommand($this->reload($run));
		$run = $this->reload($run);
		check($new_code !== $old_code && $this->hello($old_code, '198.51.100.20')['status'] === 403
			&& ($this->hello($new_code, '198.51.100.20')['data']['state'] ?? '') === 'waiting' && count($this->reload($run)->seen()) === 1,
			'a new command ends the old code and forgets the servers seen');

		// A code nobody uses ends; a confirmed server that never reports fails, and nothing is deleted.
		$run = $this->reload($run);
		DbConnector::get_instance()->get_db_link()->prepare('UPDATE sro_server_rollouts SET sro_run_token_expires = ? WHERE sro_server_rollout_id = ?')
			->execute(array(gmdate('Y-m-d H:i:s', time() - 60), intval($run->key)));
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && strpos((string)$run->get('sro_error'), 'not run within') !== false,
			'an expired code fails the run');
		$this->fresh();
		$run = $this->broughtRun();
		$code = $r->openCommand($run);
		$this->hello($code, '198.51.100.20');
		$r->confirmServer($this->reload($run), '198.51.100.20');
		$run = $this->reload($run);
		$this->age($run, $this->payload->report_timeout + 60);
		$r->advance($run);
		check((string)$run->get('sro_status') === 'failed' && strpos((string)$run->get('sro_error'), 're-image it') !== false
			&& count($this->driver->deleted) === 0, 'a confirmed server that never reports fails, nothing deleted, re-image advised');
	}

	private function testBroughtUpdate() {
		section('an update of a brought server: emptied, then a new command for the re-imaged server');
		$this->fresh();
		ServerRolloutRunner::$driver_factory = function () { throw new CloudComputeException('no provider for a brought run', 400); };
		try {
			$run = new ServerRollout(NULL);
			$run->set('sro_payload', 'sro_test');
			$run->set('sro_target', 'brought');
			$run->set('sro_kind', 'upgrade');
			$run->set('sro_status', 'ready');
			$run->set('sro_instance_ip', '198.51.100.20');
			$run->set('sro_subject', 'mx.brought.example');
			$run->save();
			harness_register_model('ServerRollout', $run->key);
			$this->payload->before_rebuild = 'the spool still holds mail';
			$r = new ServerRolloutRunner();
			$r->advance($run);
			check((string)$run->get('sro_status') === 'draining' && (string)$run->get('sro_update_path') === 'rerun',
				'it drains first, asking no provider');
			$this->payload->before_rebuild = '';
			$r->advance($run);
			$run = $this->reload($run);
			check((string)$run->get('sro_status') === 'waiting' && $run->code() !== '' && (string)$run->get('sro_instance_ip') === ''
				&& strpos((string)$run->get('sro_error'), 'Re-image') !== false,
				'then it waits with a new command, the address to be confirmed again, the page saying to re-image first');
		} finally {
			ServerRolloutRunner::$driver_factory = null;
		}
	}

	private function testFieldsForms() {
		section('field values in both forms of the script');
		$refused = false;
		try { FirstBootScript::normalise(array('X' => 'a}b')); } catch (InvalidArgumentException $e) { $refused = true; }
		check($refused, 'a closing brace is refused (it would end the ${...} it sits in)');
		$out = FirstBootScript::render($this->template, array('PLANE' => 'p', 'RUN_ID' => '1', 'RUN_TOKEN' => '__GREETING__', 'GREETING' => 'hi'));
		check(strpos($out, 'RUN_TOKEN="${RUN_TOKEN:-__GREETING__}"') !== false, 'a value holding another field\'s placeholder is left as it is');
		$script = FirstBootScript::withFieldsHeader($this->template, array('PLANE', 'RUN_ID', 'RUN_TOKEN', 'GREETING'));
		$file = harness_scratch_dir('server_rollout_fields') . '/fields.sh';
		file_put_contents($file, $script);
		$said = shell_exec('env -i GREETING= PLANE=p RUN_ID=1 RUN_TOKEN=t bash ' . escapeshellarg($file) . ' 2>&1');
		check(trim((string)$said) === '', 'an empty field reaches the script empty, as in the rendered form', var_export($said, true));
	}
}

(new ServerRolloutTest())->run();
harness_finish();
