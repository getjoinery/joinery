<?php
/** @joinery-test
 * name: customer_cloud_provisioning
 * tier: db
 * env: any
 * needs: []
 */
/**
 * Customer-cloud provisioning tests — the BYO-Linode fulfillment mode's parts
 * that run without a real provider or Go agent:
 *
 *  - LinodeComputeDriver against Guzzle MockHandler: normalized instance
 *    shape, private-IP filtering, error envelope extraction, 401 vs 4xx vs
 *    missing-option failures.
 *  - CustomerCloudAccount: token round-trip is SecretBox-encrypted at rest
 *    and decrypts back to the granted values; get_for_user scoping.
 *  - CustomerCloudProvision: CRUD, fail(), Multi status/order-item filters,
 *    duplicate order-item rejection.
 *  - Origin rules: order-origin requires an order item, admin-origin does
 *    not; install-parameter validation (docker mode, install mode,
 *    from-backup source); defaults reproduce the order-flow behavior.
 *  - A create that is never answered: the next pass finds the server by the
 *    order's own name and takes it on; one that is not certainly the order's
 *    stops it, named. Nothing is made twice and nothing is deleted.
 *  - CustomerCloudConsumer: a grant upserts the account link and flips the
 *    user's pending_connect provisions (same provider only) to ready.
 *
 * Run: php plugins/server_manager/tests/customer_cloud_provisioning_test.php
 *
 * @version 1.16 - a row with no site name is installed under one its domain gives (site_name())
 * @version 1.15 - a create that is never answered: its server is looked for by name before another ask
 * @version 1.14 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.13 - no root password is handed to the provider or stored; the retire cases are gone and a done provision
 *                 leaves the dashboard at once (specs/remove_emergency_root_access.md)
 * @version 1.12 - a server installs itself from its first boot: the create carries the site's script and the run names
 *                 the server; a password retires at once, or (installed over SSH before) by the agent's root login word
 * @version 1.11 - the retire section pins emergency root access off, so a box with a fit holder is retired as before
 * @version 1.10 - reverse DNS is handed the addresses the name gives, not a yes (NodeReverseDns 1.6)
 * @version 1.9 - the account list is HeldCloudAccounts::targets(); scopes from OperatorCloudAccount::SCOPES (cloud_accounts_list)
 * @version 1.8 - teardown names every node this run's provisions made as a fixture, so a provisioner that
 *                failed before the test could rename its node leaves nothing nameless
 * @version 1.7 - the token's own scopes (X-OAuth-Scopes) and what a grant covers
 * @version 1.6 - the account's own name and the list of accounts a server is created on (B47)
 * @version 1.5 - reverse DNS reaches a hosted instance with the operator token, and a dead customer
 *                grant is reported as reconnect by setQuietly
 * @version 1.4 - the buyer origin and its pre-payment states (specs/managed_hosting_phase1_purchase.md §5)
 * @version 1.3 - dismiss rules: which provisions can be cleared off the board, and what blocks the rest
 * @version 1.3 - every node the pipeline makes is renamed into the fixture name as soon as it exists, so a run that
 *                dies before its teardown leaves nothing the next boot does not reclaim
 * @version 1.2 - node fixtures carry the HarnessTest prefix so a killed run's rows self-reclaim at the next db boot
 * @version 1.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_accounts_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
require_once(PathHelper::getIncludePath('includes/cloud_compute/LinodeComputeDriver.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/oauth_consumers/CustomerCloudConsumer.php'));
require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Token.php'));
require_once(PathHelper::getIncludePath('includes/SecretBox.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionCustomerCloud.php'));

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

class CustomerCloudProvisioningTest {
	private $db;
	private $user_id;
	/** The suffix each section names its provisions with, for cleanup. */
	private $suffixes = [];

	function __construct() {
		$this->db = DbConnector::get_instance()->get_db_link();
		// Fake buyer id far above real users; cvp/cca rows carry no user FK.
		$this->user_id = 990000 + random_int(0, 9999);
		// The release a first boot installs is pinned without reading one.
		SiteRolloutPayload::$release_pin = function (string $stream, string $version) {
			return array('https://releases.example/static_files/joinery-core-0.0.1.tar.gz', str_repeat('ab', 32));
		};
	}

	private function driverWith(array $responses): LinodeComputeDriver {
		$mock = new MockHandler($responses);
		$stack = HandlerStack::create($mock);
		return new LinodeComputeDriver('test-token', new Client(['handler' => $stack, 'base_uri' => LinodeComputeDriver::API_BASE]));
	}

	private function jsonResponse($status, array $body): Response {
		return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
	}

	function run() {
		try {
			$this->test_driver();
			$this->test_account_name();
			$this->test_account_tokens();
			$this->test_provision_model();
			$this->test_dismiss_rules();
			$this->test_origin_rules();
			$this->test_consumer();
			$this->test_reverse_dns();
			$this->test_keyless_provisioning();
			$this->test_unanswered_create();
			$this->test_machine_joins();
		} catch (Exception $e) {
			check(false, 'uncaught exception', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
		} finally {
			$this->cleanup();
		}
	}

	private function test_driver() {
		section('LinodeComputeDriver (mocked API)');

		// Happy-path create: normalized shape, public IP chosen over private.
		$driver = $this->driverWith([$this->jsonResponse(200, ['company' => 'Customer']), $this->jsonResponse(200, [
			'id' => 12345, 'status' => 'provisioning', 'label' => 'mysite-1',
			'ipv4' => ['192.168.128.10', '203.0.113.7'],
		])]);
		$instance = $driver->createInstance([
			'label' => 'mysite-1', 'region' => 'us-southeast', 'type' => 'g6-nanode-1',
			'image' => 'linode/ubuntu24.04', 'root_pass' => 'Aa1!deadbeef',
			'authorized_keys' => ['ssh-ed25519 AAAA test'],
		]);
		check($instance['id'] === '12345', 'create returns normalized string id');
		check($instance['ip'] === '203.0.113.7', 'private RFC1918 IP skipped, public IP selected');
		check($instance['status'] === 'provisioning', 'status passed through');

		// Missing required option fails before any request.
		try {
			$driver->createInstance(['label' => 'x']);
			check(false, 'missing options rejected');
		} catch (CloudComputeException $e) {
			check(strpos($e->getMessage(), 'region') !== false, 'missing options rejected');
		}

		// 401 surfaces with code 401 (grant revoked signal).
		$driver = $this->driverWith([$this->jsonResponse(401, ['errors' => [['reason' => 'Invalid Token']]])]);
		try {
			$driver->getInstance('12345');
			check(false, '401 raises CloudComputeException(401)');
		} catch (CloudComputeException $e) {
			check($e->getCode() === 401 && strpos($e->getMessage(), 'Invalid Token') !== false,
				'401 raises CloudComputeException(401) with provider reason');
		}

		// Validation 400 carries field + reason from the Linode error envelope.
		$driver = $this->driverWith([$this->jsonResponse(200, ['company' => 'Customer']), $this->jsonResponse(400, ['errors' => [
			['field' => 'region', 'reason' => 'region is not valid'],
		]])]);
		try {
			$driver->createInstance([
				'label' => 'x', 'region' => 'nope', 'type' => 'g6-nanode-1',
				'image' => 'linode/ubuntu24.04', 'root_pass' => 'Aa1!deadbeef',
			]);
			check(false, '400 raises with field context');
		} catch (CloudComputeException $e) {
			check($e->getCode() === 400 && strpos($e->getMessage(), 'region: region is not valid') !== false,
				'400 raises with field context');
			check(strpos($e->provider_reason, 'region is not valid') !== false && strpos($e->provider_reason, 'Linode API') === false,
				'and carries the provider\'s own words apart from our framing', $e->provider_reason);
		}

		// getInstance running state.
		$driver = $this->driverWith([$this->jsonResponse(200, [
			'id' => 12345, 'status' => 'running', 'label' => 'mysite-1', 'ipv4' => ['203.0.113.7'],
		])]);
		$instance = $driver->getInstance('12345');
		check($instance['status'] === 'running' && $instance['ip'] === '203.0.113.7', 'getInstance normalizes running instance');

		// setReverseDns: normalized {ip, rdns} from the provider response.
		$driver = $this->driverWith([$this->jsonResponse(200, [
			'address' => '203.0.113.7', 'rdns' => 'mail.example.com', 'type' => 'ipv4', 'public' => true,
		])]);
		$r = $driver->setReverseDns('12345', '203.0.113.7', 'mail.example.com');
		check($r['ip'] === '203.0.113.7' && $r['rdns'] === 'mail.example.com',
			'setReverseDns returns normalized ip + rdns');

		// Linode rejects rdns whose forward record is absent — reason surfaces with field.
		$driver = $this->driverWith([$this->jsonResponse(400, ['errors' => [
			['field' => 'rdns', 'reason' => 'Hostname does not resolve to this address'],
		]])]);
		try {
			$driver->setReverseDns('12345', '203.0.113.7', 'mail.example.com');
			check(false, 'setReverseDns 400 raises with field context');
		} catch (CloudComputeException $e) {
			check($e->getCode() === 400 && strpos($e->getMessage(), 'rdns: Hostname does not resolve') !== false,
				'setReverseDns 400 raises with field context');
		}
	}

	private function test_keyless_provisioning() {
		section('Keyless: a password is sealed, no key is placed');

		$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
		$this->suffixes[] = $suffix;
		$fake = new KeylessProbeDriver();
		$probe = new KeylessProbeProvision();
		$probe->fakeDriver = $fake;

		$prov = new CustomerCloudProvision(NULL);
		$prov->set('cvp_origin', 'admin');
		$prov->set('cvp_usr_user_id', $this->user_id);
		$prov->set('cvp_domain', 'keyless-' . $suffix . '.example.com');
		$prov->set('cvp_slug', 'keyless-' . $suffix);
		$prov->set('cvp_docker_mode', 'docker');
		$prov->set('cvp_install_mode', 'fresh');
		$prov->set('cvp_sitename', 'keyless' . $suffix);
		$prov->set('cvp_port', random_int(8100, 8999));
		$prov->set('cvp_status', 'ready');
		$prov->save();

		// WP1 — handle_ready: no SSH key of ours and no root password are
		// handed to the provider, and no password is stored.
		$probe->probeReady($prov);
		$prov->load();
		$opts = $fake->lastCreateOpts;
		check(is_array($opts) && !array_key_exists('authorized_keys', $opts),
			'handle_ready passes no authorized_keys to createInstance');
		check(!array_key_exists('root_pass', $opts),
			'and no root password: the driver makes the one its provider requires and forgets it');
		// A database from before the columns were removed still has them, empty.
		$stored = $this->db->prepare('SELECT to_jsonb(c) FROM cvp_customer_cloud_provisions c WHERE cvp_customer_cloud_provision_id = ?');
		$stored->execute([(int)$prov->key]);
		$stored = array_intersect_key((array)json_decode((string)$stored->fetchColumn(), true),
			array_flip(['cvp_root_pass_sealed', 'cvp_install_password', 'cvp_root_pass_vault_sealed']));
		check(array_filter($stored, function ($v) { return $v !== null && $v !== ''; }) === [],
			'nothing is stored on its row: no password and no password state', json_encode(array_keys($stored)));

		// hosting_after_purchase B3: a site set ready again with its server
		// already made (a rejected grant parked it, a new grant set it ready)
		// resumes; no second server is created on the buyer's account.
		$again = new CustomerCloudProvision(NULL);
		$again->set('cvp_origin', 'admin');
		$again->set('cvp_usr_user_id', $this->user_id);
		$again->set('cvp_domain', 'resume-' . $suffix . '.example.com');
		$again->set('cvp_slug', 'resume-' . $suffix);
		$again->set('cvp_instance_id', '77009');
		$again->set('cvp_status', 'ready');
		$again->save();
		$fake->lastCreateOpts = null;
		$probe->probeReady($again);
		$again->load();
		check($fake->lastCreateOpts === null, 'a ready site that has its server creates no second one');
		check($again->get('cvp_status') === 'booting' && (string)$again->get('cvp_instance_id') === '77009',
			'and resumes waiting for that server to start', (string)$again->get('cvp_status'));
		$again->permanent_delete();

		// A server the buyer's own account refuses to make is the buyer's to
		// put right: the site waits for them with the provider's words. The
		// same refusal on our own account is a failure for us.
		$refusal = new CloudComputeException('Linode API POST linode/instances failed (400): You have reached a limit.', 400);
		$refusal->provider_reason = 'You have reached a limit.';
		$fake->createRefusal = $refusal;
		foreach (array('customer' => 'pending_connect', 'operator' => 'failed') as $mode => $lands) {
			$refused = new CustomerCloudProvision(NULL);
			$refused->set('cvp_origin', 'admin');
			$refused->set('cvp_usr_user_id', $this->user_id);
			$refused->set('cvp_domain', 'refused-' . $mode . '-' . $suffix . '.example.com');
			$refused->set('cvp_slug', 'refused-' . $mode . '-' . $suffix);
			$refused->set('cvp_hosting_mode', $mode);
			$refused->set('cvp_status', 'ready');
			$refused->save();
			$probe->probeReady($refused);
			$refused->load();
			check((string)$refused->get('cvp_status') === $lands, "a refused server on a {$mode} account lands at {$lands}",
				(string)$refused->get('cvp_status') . ' / ' . (string)$refused->get('cvp_error'));
			check($refused->provider_refusal() === ($mode === 'customer' ? 'You have reached a limit.' : ''),
				$mode === 'customer' ? 'and carries the provider\'s own words for its buyer' : 'and reads as no buyer\'s refusal');
			$refused->permanent_delete();
		}
		$fake->createRefusal = null;

		// B3 — handle_booting mints the container's placement record, so the
		// host agent's later join has something to link and host-scope work has
		// a route. The cloud path used to skip this entirely.
		$ip = '198.51.100.' . random_int(20, 240);
		$fake->getInstanceResult = ['id' => '77001', 'ip' => $ip, 'status' => 'running'];
		$probe->probeBooting($prov);
		$prov->load();

		$node_id = (int)$prov->get('cvp_mgn_managed_node_id');
		$this->fixture_name($node_id);
		$node = new ManagedNode($node_id, TRUE);
		check($node_id > 0 && (int)$node->get('mgn_mgh_managed_host_id') > 0,
			'the container node is given a placement record (mgn_mgh_managed_host_id)');
		$host_count = 0;
		foreach (new MultiManagedHost(['host' => $ip, 'deleted' => false]) as $h) { $host_count++; }
		check($host_count === 1, 'a ManagedHost exists for the instance address');

		// The server installs itself from its first boot: the create carried
		// the site's script, naming this plane for both agents to join, and
		// the provision's run waits for the server's report.
		$run = SiteRolloutPayload::runOf($prov);
		$boot = $run ? (array)($run->fields()['first_boot'] ?? array()) : array();
		check($run !== null && (string)$run->get('sro_payload') === 'site' && (string)$run->get('sro_status') === 'booting',
			'the provision has a site run, booting with the server the create made', $run ? (string)$run->get('sro_status') : 'none');
		check($run && (string)$run->get('sro_instance_id') === '77001', 'the run names the server the create made');
		$user_data = (string)($opts['user_data'] ?? '');
		check(strpos($user_data, 'site_first_boot.sh') !== false && strpos($user_data, '__RUN_TOKEN__') === false
			&& strpos($user_data, 'RUN_ID="${RUN_ID:-' . (int)$run->key . '}"') !== false,
			'the create carried the site\'s first boot, rendered for this run');
		check(strpos($user_data, '--keep-root-login') === false, 'and nothing in it keeps root SSH login');
		check(strpos((string)($boot['MANAGEMENT_NODE'] ?? ''), 'https://') === 0, 'it names this plane for the agents to join');
		check(($boot['HOST_AGENT_NAME'] ?? '') === 'keyless' . $suffix . '-host',
			'and names the host for the pending list, so the operator sees more than localhost');
		check(($boot['SHAPE'] ?? '') === 'docker' && ($boot['SITENAME'] ?? '') === 'keyless' . $suffix, 'a site in a container, by its site name');
		$node->load();
		check($node->get('mgn_container_name') === 'keyless' . $suffix,
			'the container name is recorded when the node is made — it is the site name this plane chose');
		check(ManagementJob::latestForNode($node_id, 'install_node') === null, 'and no install job is filed');

		// B9 — the provision is linked to its node the moment the node is
		// saved, so a pass that died after that is retried on the same node,
		// not failed by the duplicate-slug guard as somebody else's.
		$prov->set('cvp_status', 'booting');
		$prov->save();
		$probe->lastFailReason = null;
		$probe->probeBooting($prov);
		$prov->load();
		check($probe->lastFailReason === null && (int)$prov->get('cvp_mgn_managed_node_id') === $node_id
			&& $prov->get('cvp_status') === 'installing',
			'a retried pass takes up the provision\'s own node instead of failing it as a duplicate', (string)$probe->lastFailReason);

		// Cleanup: node first (its FK points at the host), then host, job, provision.
		$db = $this->db;
		$db->prepare('DELETE FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ?')->execute([$node_id]);
		$db->prepare('DELETE FROM sps_storage_spaces WHERE sps_mgn_managed_node_id = ?')->execute([$node_id]);
		$db->prepare('DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?')->execute([$node_id]);
		$db->prepare('DELETE FROM mgh_managed_hosts WHERE mgh_host = ?')->execute([$ip]);
		$db->prepare('DELETE FROM sro_server_rollouts WHERE sro_server_rollout_id = ?')->execute([(int)$run->key]);
		$db->prepare('DELETE FROM cvp_customer_cloud_provisions WHERE cvp_customer_cloud_provision_id = ?')->execute([$prov->key]);

		// Every shape is keyless now (specs/ssh_single_bootstrap.md): bare and
		// bare-metal create their instance like fresh docker does.
		foreach ([['bare', 'docker'], ['fresh', 'bare-metal']] as $shape) {
			$fake->lastCreateOpts = null;
			$probe->lastFailReason = null;
			$ok = new CustomerCloudProvision(NULL);
			$ok->set('cvp_origin', 'admin');
			$ok->set('cvp_usr_user_id', $this->user_id);
			$ok->set('cvp_domain', 'shape-' . $suffix . '.example.com');
			$ok->set('cvp_slug', 'shape-' . $suffix);
			$ok->set('cvp_status', 'ready');
			$ok->set('cvp_install_mode', $shape[0]);
			$ok->set('cvp_docker_mode', $shape[1]);
			$ok->save();
			$probe->probeReady($ok);
			$ok->load();
			$label = $shape[0] . '/' . $shape[1];
			check($ok->get('cvp_status') === 'booting' && is_array($fake->lastCreateOpts),
				"{$label}: an instance is created and the provision boots", (string)$probe->lastFailReason);
			// The slug holds dashes, which a server's own name may and a site's may not.
			$name = $shape[0] === 'bare' ? 'shape-' . $suffix : 'shape_' . $suffix;
			check($ok->site_name() === $name && $ok->site_agent_name() === $name, "{$label}: with no site name on the row it is {$name}", $ok->site_name());
			if ($shape[0] === 'bare') {
				// A machine with no site has no URL for an uptime check; its agent watches it.
				$bare_ip = '198.51.100.' . random_int(20, 240);
				$fake->getInstanceResult = ['id' => '77002', 'ip' => $bare_ip, 'status' => 'running'];
				$probe->probeBooting($ok);
				$ok->load();
				$bare_node_id = (int)$ok->get('cvp_mgn_managed_node_id');
				$bare_node = $bare_node_id ? new ManagedNode($bare_node_id, TRUE) : null;
				check($bare_node && $bare_node->get('mgn_skip_joinery_checks') && !$bare_node->get('mgn_uptime_enabled'),
					'bare/docker: its node has no Joinery checks and no uptime check', (string)$probe->lastFailReason);
				if ($bare_node_id) {
					$db->prepare('DELETE FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ?')->execute([$bare_node_id]);
					$db->prepare('DELETE FROM sps_storage_spaces WHERE sps_mgn_managed_node_id = ?')->execute([$bare_node_id]);
					$db->prepare('UPDATE cvp_customer_cloud_provisions SET cvp_mgn_managed_node_id = NULL WHERE cvp_customer_cloud_provision_id = ?')->execute([$ok->key]);
					$db->prepare('DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?')->execute([$bare_node_id]);
				}
				$db->prepare('DELETE FROM mgh_managed_hosts WHERE mgh_host = ?')->execute([$bare_ip]);
			}
			$db->prepare('DELETE FROM cvp_customer_cloud_provisions WHERE cvp_customer_cloud_provision_id = ?')->execute([$ok->key]);
		}
	}

	private function test_machine_joins() {
		section('A provisioned machine: found by its addresses, its agents\' joins checked with the provider');

		$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
		$this->suffixes[] = $suffix;
		$fake = new KeylessProbeDriver();
		$probe = new KeylessProbeProvision();
		$probe->fakeDriver = $fake;
		$db = $this->db;

		$prov = new CustomerCloudProvision(NULL);
		$prov->set('cvp_origin', 'admin');
		$prov->set('cvp_usr_user_id', $this->user_id);
		$prov->set('cvp_domain', 'retire-' . $suffix . '.example.com');
		$prov->set('cvp_slug', 'retire-' . $suffix);
		$prov->set('cvp_sitename', 'retire' . $suffix);
		$prov->set('cvp_docker_mode', 'docker');
		$prov->set('cvp_install_mode', 'fresh');
		$prov->set('cvp_port', random_int(8100, 8999));
		$prov->set('cvp_status', 'ready');
		$prov->save();

		$probe->probeReady($prov);
		$prov->load();
		$ip = '198.51.100.' . random_int(20, 240);
		// The provider reports the instance's IPv6 too (Linode: addr/128, prefix
		// stripped by the driver). A dual-stack box joins a plane with AAAA
		// records over IPv6 — keyless10, 2026-09-07 — so the plane must know
		// both addresses as the instance.
		// Spelled as Linode can report it, with a leading-zero group; a machine
		// joining from it spells it canonically.
		$ip6 = '2600:3c02::' . dechex(random_int(0x1000, 0xffff)) . ':00ff:fea7:' . dechex(random_int(0x1000, 0xffff));
		$ip6_canonical = inet_ntop(inet_pton($ip6));
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'ipv6' => $ip6, 'status' => 'running'];
		$probe->probeBooting($prov);
		$prov->load();
		$site_id = (int)$prov->get('cvp_mgn_managed_node_id');
		$this->fixture_name($site_id);
		$site = new ManagedNode($site_id, TRUE);
		check($site_id > 0 && $prov->get('cvp_status') === 'installing', 'the node is made and the server installs itself', (string)$probe->lastFailReason);
		check(CustomerCloudProvision::for_machine_address($ip) !== null
			&& (int)CustomerCloudProvision::for_machine_address($ip)->key === (int)$prov->key,
			'the provision is found by its instance address');
		check((string)$prov->get('cvp_instance_ipv6') === $ip6_canonical, 'the instance\'s IPv6 is recorded at boot, in its canonical spelling', (string)$prov->get('cvp_instance_ipv6'));
		check(CustomerCloudProvision::for_machine_address($ip6_canonical) !== null
			&& (int)CustomerCloudProvision::for_machine_address($ip6_canonical)->key === (int)$prov->key,
			'a machine joining from that IPv6 finds its provision, though the provider spelled it with leading zeros');
		check(CustomerCloudProvision::for_machine_address(strtoupper($ip6)) !== null
			&& (int)CustomerCloudProvision::for_machine_address(strtoupper($ip6))->key === (int)$prov->key,
			'and the provision is found by its IPv6 in any spelling');
		check(CustomerCloudProvision::for_machine_address('2600:3c02::dead:beef') === null, 'an IPv6 nobody was given finds nothing');

		// Stand in for the install finishing.
		$prov->set('cvp_status', 'done');
		$prov->save();
		$open_ids = [];
		foreach (new MultiCustomerCloudProvision(['open' => true, 'deleted' => false]) as $o) { $open_ids[] = (int)$o->key; }
		check(!in_array((int)$prov->key, $open_ids, true), 'a done provision leaves the dashboard at once: no password keeps it there');

		// The host's own agent asks to join — from the box's IPv6, as keyless10
		// did on 2026-09-07 — claiming <site name>-host, the name install.sh is
		// given (CustomerCloudProvision::host_agent_name(); the slug differs:
		// retire-N, site retireN). The dashboard adopts it: the
		// provider check ties the address to the instance first, and the
		// machine-posture node is made at the instance's IPv4, where the
		// placement record lives, so approval links the two.
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'ipv6' => $ip6, 'status' => 'running'];
		AgentChannelEndpoint::$provisioner = $probe;
		$hpair = sodium_crypto_sign_keypair();
		$hpub  = sodium_crypto_sign_publickey($hpair);
		$hjr = new AgentJoinRequest();
		$hjr->set('ajr_claimed_name', 'retire' . $suffix . '-host');
		check($prov->host_agent_name() === 'retire' . $suffix . '-host', 'the host agent is named for the site, as the install names it, not the slug');
		$hjr->set('ajr_public_key', base64_encode($hpub));
		$hjr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($hpub));
		$hjr->set('ajr_source_ip', $ip6);
		$hjr->set('ajr_agent_version', '1.21.0');
		$hjr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
		$hjr->save();
		harness_register_row('ajr_agent_join_requests', 'ajr_agent_join_request_id', $hjr->key);
		// The SITE's own join from the same machine is not adoptable: it binds
		// to the node the provisioner made, from that node's page.
		$spair = sodium_crypto_sign_keypair();
		$spub  = sodium_crypto_sign_publickey($spair);
		$sjr = new AgentJoinRequest();
		$sjr->set('ajr_claimed_name', 'retire-' . $suffix);
		$sjr->set('ajr_public_key', base64_encode($spub));
		$sjr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($spub));
		$sjr->set('ajr_source_ip', $ip);
		$sjr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
		$sjr->save();
		harness_register_row('ajr_agent_join_requests', 'ajr_agent_join_request_id', $sjr->key);
		try {
			AgentChannelEndpoint::adoptJoin($sjr);
			check(false, 'the site\'s own join is sent to the provision\'s node, not adopted as a stray');
		} catch (Exception $e) {
			check(strpos($e->getMessage(), 'Approve it from that provision') !== false,
				'the site\'s own join is sent to the provision\'s node, not adopted as a stray', $e->getMessage());
		}
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'ipv6' => '2600:3c02::1', 'status' => 'running'];
		try {
			AgentChannelEndpoint::adoptJoin($hjr);
			check(false, 'a host claim from an address the provider does not confirm is refused');
		} catch (Exception $e) {
			check(strpos($e->getMessage(), 'Join not approved') !== false, 'a host claim from an address the provider does not confirm is refused', $e->getMessage());
		}
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'ipv6' => $ip6, 'status' => 'running'];
		$adopted = AgentChannelEndpoint::adoptJoin($hjr);
		AgentChannelEndpoint::$provisioner = null;
		$host_node = $adopted['node'];
		$this->fixture_name((int)$host_node->key);
		$host_node->load();
		$hjr->load();
		check($host_node->get('mgn_host') === $ip, 'the host node is made at the instance\'s IPv4, not the IPv6 the join came from', (string)$host_node->get('mgn_host'));
		check($adopted['host'] !== null && (int)$adopted['host']->get('mgh_mgn_managed_node_id') === (int)$host_node->key,
			'and approval names it as the placement record\'s host agent');
		check($host_node->get('mgn_agent_public_key') === base64_encode($hpub)
			&& $hjr->get('ajr_status') === AgentJoinRequest::STATUS_APPROVED, 'with the joining key bound and the request approved');
		$run_id = (int)$prov->get('cvp_sro_server_rollout_id');
		check($run_id > 0, 'the provision was installed by a run');
		$db->prepare('UPDATE cvp_customer_cloud_provisions SET cvp_sro_server_rollout_id = NULL WHERE cvp_customer_cloud_provision_id = ?')
			->execute([$prov->key]);
		$db->prepare('DELETE FROM sro_server_rollouts WHERE sro_server_rollout_id = ?')->execute([$run_id]);
		$prov->load();

		// WP5 — approval is checked with the provider. The site node and the
		// host node are the machine; anything else is refused; the provider
		// must report the instance running at the join's address.
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'status' => 'running'];
		$ok = $probe->join_approval_check($ip, $site);
		check($ok['ok'] && (int)$ok['provision']->key === (int)$prov->key, 'a join from the instance address approves against the site node', $ok['reason']);
		$ok = $probe->join_approval_check($ip, $host_node);
		check($ok['ok'], 'and against the host node at that address', $ok['reason']);
		$stranger = new ManagedNode(NULL);
		$stranger->set('mgn_name', harness_fixture_name('stranger ' . $suffix));
		$stranger->set('mgn_slug', 'retire-' . $suffix . '-stranger');
		$stranger->set('mgn_host', '203.0.113.' . random_int(2, 250));
		$stranger->set('mgn_uptime_enabled', false);
		$stranger->save();
		$stranger->load();
		$no = $probe->join_approval_check($ip, $stranger);
		check(!$no['ok'] && strpos($no['reason'], 'neither') !== false, 'a node that is not the machine is refused, saying so');
		// A site installed in a container on the machine reaches the plane from
		// its address, and is approved as itself (B102).
		$tenant = new ManagedNode(NULL);
		$tenant->set('mgn_name', harness_fixture_name('tenant ' . $suffix));
		$tenant->set('mgn_slug', 'retire-' . $suffix . '-tenant');
		$tenant->set('mgn_host', $ip);
		$tenant->set('mgn_container_name', 'tenant' . $suffix);
		$tenant->set('mgn_web_root', '/var/www/html/tenant' . $suffix . '/public_html');
		$tenant->set('mgn_uptime_enabled', false);
		$tenant->save();
		$tenant->load();
		$ok = $probe->join_approval_check($ip, $tenant);
		check($ok['ok'], 'a site in a container on the machine approves against its own node', $ok['reason']);
		check(!in_array((int)$tenant->key, ProvisionCustomerCloud::machine_node_ids($prov), true),
			'and is not one of the machine\'s own nodes, which a host agent\'s auto-approval counts');
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'status' => 'offline'];
		$no = $probe->join_approval_check($ip, $site);
		check(!$no['ok'] && strpos($no['reason'], 'not running') !== false, 'an instance the provider says is not running is refused');
		$fake->getInstanceResult = ['id' => '77009', 'ip' => '198.51.100.1', 'status' => 'running'];
		$no = $probe->join_approval_check($ip, $site);
		check(!$no['ok'] && strpos($no['reason'], 'came from') !== false, 'an address the provider does not confirm is refused');
		$none = $probe->join_approval_check('203.0.113.250', $stranger);
		check($none['ok'] && $none['provision'] === null, 'a join from an address this plane never provisioned has nothing to check');
		// The host's own agent reached the plane over IPv6: the same machine.
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'ipv6' => $ip6, 'status' => 'running'];
		$ok6 = $probe->join_approval_check($ip6, $host_node);
		check($ok6['ok'] && (int)$ok6['provision']->key === (int)$prov->key, 'a join from the instance\'s IPv6 approves against the host node', $ok6['reason']);
		$ok6n = $probe->join_approval_check($ip6, null);
		check($ok6n['ok'] && (int)$ok6n['provision']->key === (int)$prov->key, 'with no node named, the check answers only whether this is the provision\'s machine', $ok6n['reason']);
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'ipv6' => '2600:3c02::1', 'status' => 'running'];
		$no6 = $probe->join_approval_check($ip6, $host_node);
		check(!$no6['ok'] && strpos($no6['reason'], 'came from') !== false, 'an IPv6 the provider does not confirm is refused');
		$fake->getInstanceResult = ['id' => '77009', 'ip' => $ip, 'ipv6' => $ip6, 'status' => 'running'];

		// Cleanup: jobs, then the nodes (site first: its FK points at the host record), host record, provision.
		$db->prepare('DELETE FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id IN (?, ?, ?, ?)')->execute([$site_id, $host_node->key, $stranger->key, $tenant->key]);
		$db->prepare('DELETE FROM sps_storage_spaces WHERE sps_mgn_managed_node_id IN (?, ?, ?, ?)')->execute([$site_id, $host_node->key, $stranger->key, $tenant->key]);
		$db->prepare('UPDATE mgh_managed_hosts SET mgh_mgn_managed_node_id = NULL WHERE mgh_host = ?')->execute([$ip]);
		$db->prepare('DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id IN (?, ?, ?, ?)')->execute([$site_id, $host_node->key, $stranger->key, $tenant->key]);
		$db->prepare('DELETE FROM mgh_managed_hosts WHERE mgh_host = ?')->execute([$ip]);
		$db->prepare('DELETE FROM cvp_customer_cloud_provisions WHERE cvp_customer_cloud_provision_id = ?')->execute([$prov->key]);
	}

	private function test_account_name() {
		section('The account\'s own name (B47)');
		$driver = $this->driverWith([
			$this->jsonResponse(200, ['username' => 'getjoinery']),
			$this->jsonResponse(200, ['company' => 'Joinery']),
		]);
		check($driver instanceof CloudAccountIdentity && $driver->accountName() === 'Joinery (user getjoinery)',
			'the account\'s company with the token\'s user');
		$driver = $this->driverWith([
			$this->jsonResponse(200, ['username' => 'getjoinery']),
			$this->jsonResponse(401, ['errors' => [['reason' => 'Your OAuth token is not authorized to use this endpoint.']]]),
		]);
		check($driver->accountName() === 'user getjoinery', 'a token without the account scope is named by its user');

		section('The token\'s own scopes');
		$driver = $this->driverWith([
			new Response(200, ['Content-Type' => 'application/json',
				'X-OAuth-Scopes' => 'domains:read_write linodes:read_write'], json_encode(['username' => 'getjoinery'])),
		]);
		check($driver->tokenScopes() === ['domains:read_write', 'linodes:read_write'],
			'the scopes come from the X-OAuth-Scopes header');
		$need = array_keys(OperatorCloudAccount::SCOPES);
		check(LinodeComputeDriver::missingScopes(['domains:read_write', 'linodes:read_write'], $need)
			=== ['account:read_write', 'firewall:read_only', 'volumes:read_only', 'ips:read_write', 'events:read_only'],
			'the dev token of 2026-10-06 lacks account, firewall, volumes, ips and events');
		check(LinodeComputeDriver::missingScopes(['*'], $need) === [], '"*" covers every scope');
		check(LinodeComputeDriver::missingScopes(['firewall:read_write'], ['firewall:read_only']) === [],
			'read_write covers the same area\'s read_only');
		check(LinodeComputeDriver::missingScopes(['account:read_only'], ['account:read_write']) === ['account:read_write'],
			'read_only does not cover read_write');
		check(LinodeComputeDriver::missingScopes(['linodes:read_write'], ['linodes:read_only', 'ips:read_only'])
			=== ['ips:read_only'], 'one area\'s grant covers no other area');
	}

	private function test_account_tokens() {
		section('CustomerCloudAccount token round-trip');

		$token = new OAuth2Token('access-secret-123', 'refresh-secret-456', gmdate('Y-m-d H:i:s', time() + 7200), 'linodes:read_write');

		$account = new CustomerCloudAccount(NULL);
		$account->set('cca_usr_user_id', $this->user_id);
		$account->set('cca_provider', 'linode');
		$account->storeToken($token);
		$account->save();
		$account->load();
		check($account->key > 0, 'account row created');

		// Encrypted at rest: raw column value is not the plaintext.
		$q = $this->db->prepare("SELECT cca_access_token, cca_refresh_token FROM cca_customer_cloud_accounts WHERE cca_customer_cloud_account_id = ?");
		$q->execute([$account->key]);
		$raw = $q->fetch(PDO::FETCH_ASSOC);
		check(strpos($raw['cca_access_token'], 'access-secret-123') === false
			&& SecretBox::looksEncrypted($raw['cca_access_token']), 'access token SecretBox-encrypted at rest');
		check(strpos($raw['cca_refresh_token'], 'refresh-secret-456') === false
			&& SecretBox::looksEncrypted($raw['cca_refresh_token']), 'refresh token SecretBox-encrypted at rest');

		// Round-trip decrypts to the granted values.
		$loaded = new CustomerCloudAccount($account->key, TRUE);
		$restored = $loaded->getToken();
		check($restored !== null
			&& $restored->getAccessToken() === 'access-secret-123'
			&& $restored->getRefreshToken() === 'refresh-secret-456'
			&& $restored->getScope() === 'linodes:read_write', 'token round-trip restores all fields');

		check(CustomerCloudAccount::get_for_user($this->user_id, 'linode') !== null, 'get_for_user finds the link');
		check(CustomerCloudAccount::get_for_user($this->user_id, 'other') === null, 'get_for_user scopes by provider');

		// The accounts a server can be created on: named as the provider names
		// them, and an expired connection is said, not offered (B47).
		$loaded->set('cca_account_name', 'Acme (user acme)');
		$loaded->save();
		$targets = HeldCloudAccounts::targets();
		check(strpos($targets['options']['cca:' . $loaded->key] ?? '', 'Linode — Acme (user acme), connected by') === 0,
			'a connected account is offered under its provider name', json_encode($targets['options']));
		$loaded->set('cca_token_expires', gmdate('Y-m-d H:i:s', time() - 60));
		$loaded->set('cca_refresh_token', null);
		$loaded->save();
		$targets = HeldCloudAccounts::targets();
		$said = array_filter($targets['unusable'], function ($w) { return strpos($w, 'permission expired') !== false; });
		check(!isset($targets['options']['cca:' . $loaded->key]) && $said, 'an expired connection is not offered, and says why',
			json_encode($targets));
	}

	private function test_provision_model() {
		section('CustomerCloudProvision model');

		$order_id = 980000 + random_int(0, 9999);
		$provision = new CustomerCloudProvision(NULL);
		$provision->set('cvp_external_order_item_id', $order_id);
		$provision->set('cvp_usr_user_id', $this->user_id);
		$provision->set('cvp_domain', 'cloudtest.example.com');
		$provision->set('cvp_slug', 'cloudtest-example-com');
		$provision->save();
		$provision->load();
		check($provision->key > 0 && $provision->get('cvp_status') === 'pending_connect', 'provision defaults to pending_connect');

		// Duplicate order item rejected by the unique constraint.
		try {
			$dup = new CustomerCloudProvision(NULL);
			$dup->set('cvp_external_order_item_id', $order_id);
			$dup->set('cvp_usr_user_id', $this->user_id);
			$dup->set('cvp_domain', 'other.example.com');
			$dup->set('cvp_slug', 'other-example-com');
			$dup->save();
			check(false, 'duplicate order item id rejected');
		} catch (Exception $e) {
			check(true, 'duplicate order item id rejected');
		}

		// Multi filters: statuses set + order item lookup.
		$provision->set('cvp_status', 'booting');
		$provision->save();
		$multi = new MultiCustomerCloudProvision(['statuses' => ['ready', 'booting', 'installing'], 'deleted' => false]);
		$multi->load();
		$found = false;
		foreach ($multi as $row) {
			if ((int)$row->key === (int)$provision->key) $found = true;
		}
		check($found, 'statuses filter matches actionable provision');

		$multi = new MultiCustomerCloudProvision(['external_order_item_id' => $order_id, 'deleted' => false]);
		$multi->load();
		check(count($multi) === 1, 'external_order_item_id filter finds exactly one');

		// fail() is terminal and records why.
		$provision->fail('test failure reason');
		$reloaded = new CustomerCloudProvision($provision->key, TRUE);
		check($reloaded->get('cvp_status') === 'failed' && strpos($reloaded->get('cvp_error'), 'test failure reason') !== false,
			'fail() records terminal status + reason');
	}

	/**
	 * Dismissing a provision hides the only record this plane keeps of what
	 * that provision built, so it is allowed exactly when the provision built
	 * nothing. Each case here is a thing that would otherwise be left running
	 * on no page.
	 */
	private function test_dismiss_rules() {
		section('Dismissing a provision that holds nothing');

		$make = function (array $values) {
			$p = new CustomerCloudProvision(NULL);
			$p->set('cvp_origin', 'admin');
			$p->set('cvp_usr_user_id', $this->user_id);
			$p->set('cvp_domain', 'dismiss-' . random_int(1000, 9999) . '.example.com');
			$p->set('cvp_slug', 'dismiss-test');
			$p->set('cvp_status', 'failed');
			foreach ($values as $k => $v) { $p->set($k, $v); }
			$p->save();
			return $p;
		};

		$clean = $make([]);
		check($clean->can_dismiss() && $clean->dismiss_blockers() === [],
			'a failed provision holding nothing can be dismissed');

		$booting = $make(['cvp_status' => 'booting']);
		$why = $booting->dismiss_blockers();
		check(!$booting->can_dismiss() && strpos(implode(' ', $why), 'still working') !== false,
			'a provision still working is not dismissible', implode('; ', $why));

		$done = $make(['cvp_status' => 'done']);
		$why = $done->dismiss_blockers();
		check(!$done->can_dismiss() && strpos(implode(' ', $why), 'succeeded') !== false,
			'a succeeded provision keeps its record', implode('; ', $why));

		$with_instance = $make(['cvp_instance_id' => '100949812']);
		$why = $with_instance->dismiss_blockers();
		check(!$with_instance->can_dismiss() && strpos(implode(' ', $why), 'instance') !== false,
			'a provision whose instance exists is not dismissible', implode('; ', $why));

		check(strpos(implode(' ', $clean->dismiss_blockers() + $done->dismiss_blockers() + $with_instance->dismiss_blockers()), 'password') === false,
			'no password stands in the way of a dismissal: none is stored');

		$with_mail = $make(['cvp_smtp2go_subaccount_id' => 'sub-123']);
		check(!$with_mail->can_dismiss(),
			'a provision with a live mail subaccount is not dismissible');

		// A dismissed provision leaves the board, which is the whole point.
		$clean->soft_delete();
		$open = new MultiCustomerCloudProvision(['open' => true, 'deleted' => false, 'user_id' => $this->user_id]);
		$still_listed = false;
		foreach ($open as $row) {
			if ((int)$row->key === (int)$clean->key) { $still_listed = true; }
		}
		check(!$still_listed, 'a dismissed provision is off the dashboard list');
	}

	private function test_origin_rules() {
		section('Provision origin + install-parameter rules');

		// Admin origin needs no order item; install params ride on the row.
		$admin = new CustomerCloudProvision(NULL);
		$admin->set('cvp_origin', 'admin');
		$admin->set('cvp_usr_user_id', $this->user_id);
		$admin->set('cvp_domain', 'adminborn.example.com');
		$admin->set('cvp_slug', 'adminborn-example-com');
		$admin->set('cvp_sitename', 'adminborn');
		$admin->set('cvp_docker_mode', 'bare-metal');
		$admin->set('cvp_install_mode', 'copy');
		$admin->set('cvp_source_node_id', 12345);
		$admin->set('cvp_release', '0.8.460');
		$admin->set('cvp_status', 'ready');
		$admin->save();
		$admin->load();
		check($admin->key > 0 && $admin->get('cvp_external_order_item_id') === null,
			'admin-origin provision saves without an order item');
		check($admin->get('cvp_docker_mode') === 'bare-metal'
			&& $admin->get('cvp_install_mode') === 'copy'
			&& (int)$admin->get('cvp_source_node_id') === 12345
			&& $admin->get('cvp_release') === '0.8.460',
			'install parameters persist on the row');

		// A second admin provision also without an order item — the unique
		// constraint must allow multiple NULLs.
		$admin2 = new CustomerCloudProvision(NULL);
		$admin2->set('cvp_origin', 'admin');
		$admin2->set('cvp_usr_user_id', $this->user_id);
		$admin2->set('cvp_domain', 'adminborn2.example.com');
		$admin2->set('cvp_slug', 'adminborn2-example-com');
		$admin2->save();
		check($admin2->key > 0, 'second order-item-less provision saves (unique allows NULLs)');

		// Order origin still demands the order item.
		try {
			$bad = new CustomerCloudProvision(NULL);
			$bad->set('cvp_usr_user_id', $this->user_id);
			$bad->set('cvp_domain', 'noorder.example.com');
			$bad->set('cvp_slug', 'noorder-example-com');
			$bad->save();
			check(false, 'order-origin without order item rejected');
		} catch (CustomerCloudProvisionException $e) {
			check(true, 'order-origin without order item rejected');
		}

		// Buyer origin: a draft needs no order item; leaving the pre-payment
		// states does.
		$draft = new CustomerCloudProvision(NULL);
		$draft->set('cvp_origin', 'buyer');
		$draft->set('cvp_usr_user_id', $this->user_id);
		$draft->set('cvp_domain', 'buyerdraft.example.com');
		$draft->set('cvp_slug', 'buyerdraft-example-com');
		$draft->set('cvp_status', 'draft');
		$draft->save();
		check($draft->key > 0 && $draft->is_pre_payment(), 'buyer-origin draft saves without an order item');
		$draft->set('cvp_status', 'pending_payment');
		$draft->save();
		check($draft->is_pre_payment(), 'and so does a frozen one');
		try {
			$draft->set('cvp_status', 'ready');
			$draft->save();
			check(false, 'buyer-origin at ready without an order item rejected');
		} catch (CustomerCloudProvisionException $e) {
			check(true, 'buyer-origin at ready without an order item rejected');
		}
		$draft->set('cvp_external_order_item_id', 990000 + random_int(0, 99999));
		$draft->save();
		check($draft->get('cvp_status') === 'ready', 'with the order item stamped, ready is allowed');
		try {
			$bad = new CustomerCloudProvision(NULL);
			$bad->set('cvp_origin', 'admin');
			$bad->set('cvp_usr_user_id', $this->user_id);
			$bad->set('cvp_domain', 'admindraft.example.com');
			$bad->set('cvp_slug', 'admindraft-example-com');
			$bad->set('cvp_status', 'draft');
			$bad->save();
			check(false, 'only a buyer row may be a draft');
		} catch (CustomerCloudProvisionException $e) {
			check(true, 'only a buyer row may be a draft');
		}
		try {
			$bad = new CustomerCloudProvision(NULL);
			$bad->set('cvp_origin', 'admin');
			$bad->set('cvp_usr_user_id', $this->user_id);
			$bad->set('cvp_domain', 'badsource.example.com');
			$bad->set('cvp_slug', 'badsource-example-com');
			$bad->set('cvp_domain_source', 'stolen');
			$bad->save();
			check(false, 'an unknown domain source rejected');
		} catch (CustomerCloudProvisionException $e) {
			check(true, 'an unknown domain source rejected');
		}

		// A copy demands a source node.
		try {
			$bad = new CustomerCloudProvision(NULL);
			$bad->set('cvp_origin', 'admin');
			$bad->set('cvp_usr_user_id', $this->user_id);
			$bad->set('cvp_domain', 'nosource.example.com');
			$bad->set('cvp_slug', 'nosource-example-com');
			$bad->set('cvp_install_mode', 'copy');
			$bad->set('cvp_docker_mode', 'bare-metal');
			$bad->set('cvp_release', '0.8.460');
			$bad->save();
			check(false, 'a copy without a source node rejected');
		} catch (CustomerCloudProvisionException $e) {
			check(true, 'a copy without a source node rejected');
		}

		// The retired Clone's mode is not a mode (site_copy.md WP9).
		$refused = false;
		try {
			$bad = new CustomerCloudProvision(NULL);
			$bad->set('cvp_origin', 'admin');
			$bad->set('cvp_usr_user_id', $this->user_id);
			$bad->set('cvp_domain', 'oldclone.example.com');
			$bad->set('cvp_slug', 'oldclone-example-com');
			$bad->set('cvp_install_mode', 'from_backup');
			$bad->set('cvp_source_node_id', 12345);
			$bad->save();
		} catch (Exception $e) {
			$refused = true;
		}
		check($refused, 'from_backup is refused');

		// Unknown docker mode rejected.
		try {
			$bad = new CustomerCloudProvision(NULL);
			$bad->set('cvp_origin', 'admin');
			$bad->set('cvp_usr_user_id', $this->user_id);
			$bad->set('cvp_domain', 'badmode.example.com');
			$bad->set('cvp_slug', 'badmode-example-com');
			$bad->set('cvp_docker_mode', 'kvm');
			$bad->save();
			check(false, 'unknown docker mode rejected');
		} catch (CustomerCloudProvisionException $e) {
			check(true, 'unknown docker mode rejected');
		}

		// Bare mode: admin-origin saves with no site parameters at all.
		$bare = new CustomerCloudProvision(NULL);
		$bare->set('cvp_origin', 'admin');
		$bare->set('cvp_usr_user_id', $this->user_id);
		$bare->set('cvp_domain', 'mx1.example.com');
		$bare->set('cvp_slug', 'mx1-example-com');
		$bare->set('cvp_install_mode', 'bare');
		$bare->save();
		check($bare->key > 0, 'bare admin-origin provision saves without site parameters');
		// A bare install holds no site, so a buyer's sites list leaves it out.
		$with = []; $sites = [];
		foreach (new MultiCustomerCloudProvision(['user_id' => $this->user_id, 'deleted' => false]) as $r) { $with[] = (int)$r->key; }
		foreach (new MultiCustomerCloudProvision(['user_id' => $this->user_id, 'has_site' => true, 'deleted' => false]) as $r) { $sites[] = (int)$r->key; }
		check(in_array((int)$bare->key, $with, true) && !in_array((int)$bare->key, $sites, true),
			'has_site leaves a bare install out of a user\'s sites');

		// Bare mode is an infrastructure decision an order can never make.
		try {
			$bad = new CustomerCloudProvision(NULL);
			$bad->set('cvp_external_order_item_id', 970000 + random_int(0, 9999));
			$bad->set('cvp_usr_user_id', $this->user_id);
			$bad->set('cvp_domain', 'orderbare.example.com');
			$bad->set('cvp_slug', 'orderbare-example-com');
			$bad->set('cvp_install_mode', 'bare');
			$bad->save();
			check(false, 'bare mode on an order-origin provision rejected');
		} catch (CustomerCloudProvisionException $e) {
			check(true, 'bare mode on an order-origin provision rejected');
		}

		// Defaults reproduce the order flow exactly: docker, fresh, port 8080.
		$order_id = 960000 + random_int(0, 9999);
		$plain = new CustomerCloudProvision(NULL);
		$plain->set('cvp_external_order_item_id', $order_id);
		$plain->set('cvp_usr_user_id', $this->user_id);
		$plain->set('cvp_domain', 'defaults.example.com');
		$plain->set('cvp_slug', 'defaults-example-com');
		$plain->save();
		$plain->load();
		check($plain->get('cvp_origin') === 'order'
			&& $plain->get('cvp_docker_mode') === 'docker'
			&& $plain->get('cvp_install_mode') === 'fresh'
			&& (int)$plain->get('cvp_port') === 8080,
			'defaults keep order-flow behavior (order/docker/fresh/8080)');
	}

	private function test_consumer() {
		section('CustomerCloudConsumer grant handling');

		// A second user with one pending_connect provision awaiting the grant.
		$user2 = $this->user_id + 20000;
		$order_id = 970000 + random_int(0, 9999);
		$provision = new CustomerCloudProvision(NULL);
		$provision->set('cvp_external_order_item_id', $order_id);
		$provision->set('cvp_usr_user_id', $user2);
		$provision->set('cvp_domain', 'granted.example.com');
		$provision->set('cvp_slug', 'granted-example-com');
		$provision->save();
		$provision->load();

		$token = new OAuth2Token('at-grant', 'rt-grant', gmdate('Y-m-d H:i:s', time() + 7200), 'linodes:read_write');
		$consumer = new CustomerCloudConsumer();
		$redirect = $consumer->onTokenGranted($token, ['user_id' => $user2, 'provider' => 'linode']);
		check(strpos($redirect, '/profile/server_manager/connect_cloud') === 0, 'consumer returns the Connect page');

		$account = CustomerCloudAccount::get_for_user($user2, 'linode');
		check($account !== null && $account->get('cca_status') === 'active', 'grant creates active account link');

		$after = new CustomerCloudProvision($provision->key, TRUE);
		check($after->get('cvp_status') === 'ready'
			&& (int)$after->get('cvp_cca_customer_cloud_account_id') === (int)$account->key, 'pending_connect provision flipped to ready + linked');

		// A second grant for the same user updates, not duplicates.
		$consumer->onTokenGranted($token, ['user_id' => $user2, 'provider' => 'linode']);
		$multi = new MultiCustomerCloudAccount(['user_id' => $user2, 'provider' => 'linode', 'deleted' => false]);
		$multi->load();
		check(count($multi) === 1, 're-grant upserts the same account row');
	}

	private function test_reverse_dns() {
		section('NodeReverseDns (injected fake driver)');
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeReverseDns.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));

		$blank_node = new ManagedNode(NULL);

		// Hostname syntax gate fires before anything else.
		try {
			NodeReverseDns::set($blank_node, 'not a hostname');
			check(false, 'invalid hostname rejected');
		} catch (NodeReverseDnsException $e) {
			check(strpos($e->getMessage(), 'fully-qualified') !== false, 'invalid hostname rejected');
		}

		// A node that was not cloud-born has no provision — actionable error.
		$manual_node = new ManagedNode(NULL);
		$manual_node->set('mgn_name', harness_fixture_name('RDNS Manual'));
		$manual_node->set('mgn_slug', 'rdns-test-manual-' . random_int(1000, 9999));
		$manual_node->set('mgn_host', '203.0.113.99');
		$manual_node->save();
		$this->rdns_node_ids[] = (int)$manual_node->key;
		try {
			NodeReverseDns::set($manual_node, 'mail.example.com');
			check(false, 'node without provision gets panel guidance');
		} catch (NodeReverseDnsException $e) {
			check(strpos($e->getMessage(), 'no cloud-provision record') !== false,
				'node without provision gets panel guidance');
		}

		// Cloud-born node: provision row links node → instance; injected fake
		// driver receives the provision's instance id + ip and the hostname.
		$node = new ManagedNode(NULL);
		$node->set('mgn_name', harness_fixture_name('RDNS Cloud'));
		$node->set('mgn_slug', 'rdns-test-cloud-' . random_int(1000, 9999));
		$node->set('mgn_host', '203.0.113.80');
		$node->save();
		$this->rdns_node_ids[] = (int)$node->key;

		$provision = new CustomerCloudProvision(NULL);
		$provision->set('cvp_origin', 'admin');
		$provision->set('cvp_usr_user_id', $this->user_id);
		$provision->set('cvp_domain', 'rdns.example.com');
		$provision->set('cvp_slug', 'rdns-example-com');
		$provision->set('cvp_status', 'done');
		$provision->set('cvp_instance_id', '424242');
		$provision->set('cvp_instance_ip', '203.0.113.80');
		$provision->set('cvp_mgn_managed_node_id', $node->key);
		$provision->save();

		$found = NodeReverseDns::provisionForNode($node);
		check($found && (int)$found->key === (int)$provision->key, 'provisionForNode finds the birth provision');

		$fake = new RdnsFakeDriver();
		$result = NodeReverseDns::set($node, 'Mail.Example.com', $fake, array('203.0.113.80'));
		check($fake->calls === 1
			&& $fake->last_instance === '424242'
			&& $fake->last_ip === '203.0.113.80'
			&& $fake->last_hostname === 'mail.example.com',
			'driver called with provision instance/ip and lowercased hostname');
		check($result['rdns'] === 'mail.example.com', 'set returns the provider result');

		// A node with no IPv6 has none to name alone (B70).
		try {
			NodeReverseDns::set($node, 'mail.example.com', $fake, array('203.0.113.80'), NodeReverseDns::ADDRESSES_IPV6);
			check(false, 'the IPv6 alone on a node with none: refused');
		} catch (NodeReverseDnsException $e) {
			check(strpos($e->getMessage(), 'no IPv6 address on record') !== false && $fake->calls === 1,
				'the IPv6 alone on a node with none: refused before the provider call', $e->getMessage());
		}

		// Forward-record precondition: a hostname that cannot resolve to the
		// node IP is refused with the create-the-A-record instruction, and the
		// driver is never reached.
		try {
			NodeReverseDns::set($node, 'rdns-missing.example.invalid', $fake, null);
			check(false, 'missing forward A record refused before the provider call');
		} catch (NodeReverseDnsException $e) {
			check(strpos($e->getMessage(), 'Create the A record first') !== false && $fake->calls === 1,
				'missing forward A record refused before the provider call');
		}

		// setQuietly (the SSL-issuance pipeline hook) never throws: failure is
		// a returned ok=false, success passes the provider result through.
		$quiet_fail = NodeReverseDns::setQuietly($manual_node, 'mail.example.com');
		check(is_array($quiet_fail) && $quiet_fail['ok'] === false
			&& strpos($quiet_fail['message'], 'no cloud-provision record') !== false,
			'setQuietly swallows failure into ok=false');
		$quiet_ok = NodeReverseDns::setQuietly($node, 'rdns.example.com', $fake, array('203.0.113.80'));
		check($quiet_ok['ok'] === true && $fake->calls === 2 && $fake->last_hostname === 'rdns.example.com',
			'setQuietly success reaches the provider');

		// Whose account the driver acts on. The fake driver above skips this
		// choice, which is how a hosted site went unable to set its PTR at all:
		// it was sent to the customer-grant path, and a hosted site has no grant.
		$hosted = new CustomerCloudProvision(NULL);
		$hosted->set('cvp_provider', 'linode');
		$hosted->set('cvp_hosting_mode', 'operator');
		check(NodeReverseDns::driverForProvision($hosted, 'operator-token-for-test') instanceof LinodeComputeDriver,
			'a hosted instance is reached with its own account\'s credential');
		try {
			NodeReverseDns::driverForProvision($hosted, '');
			check(false, 'a hosted instance with no credential names the Provisioning Setup page');
		} catch (NodeReverseDnsException $e) {
			check(!$e->reconnect && strpos($e->getMessage(), 'Provisioning Setup') !== false,
				'a hosted instance with no credential names the Provisioning Setup page, not a reconnect',
				'got: ' . $e->getMessage());
		}

		$byo = new CustomerCloudProvision(NULL);
		$byo->set('cvp_provider', 'linode');
		$byo->set('cvp_hosting_mode', 'customer');
		try {
			NodeReverseDns::driverForProvision($byo, 'operator-token-for-test');
			check(false, 'a bring-your-own instance never borrows the operator token');
		} catch (NodeReverseDnsException $e) {
			check($e->reconnect, 'a bring-your-own instance never borrows the operator token: no grant means reconnect');
		}

		// The pipeline needs to tell a dead grant from "not yet": the cloud-born
		// node above is bring-your-own with no account link.
		$quiet_dead = NodeReverseDns::setQuietly($node, 'rdns.example.com', null, array('203.0.113.80'));
		check($quiet_dead['ok'] === false && $quiet_dead['reconnect'] === true,
			'setQuietly reports a dead customer grant as reconnect');
		check($quiet_fail['reconnect'] === false, 'and a node with no provision is not a reconnect');
	}

	/** A create that had no answer: the server is looked for by its name before another is asked for. */
	private function test_unanswered_create() {
		section('A create that is never answered');
		$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
		$this->suffixes[] = $suffix;
		$utc = function ($ago) { return gmdate('Y-m-d H:i:s', time() - $ago); };
		$seq = 0;
		/** An order whose first ask had no answer: [probe, its cloud, the provision, its run, the name asked for]. */
		$asked = function (string $mode = 'operator') use ($suffix, &$seq): array {
			$fake = new NamedProbeDriver();
			$probe = new KeylessProbeProvision();
			$probe->fakeDriver = $fake;
			$prov = new CustomerCloudProvision(NULL);
			$name = 'lost' . (++$seq) . '-' . $suffix;
			foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => $this->user_id, 'cvp_domain' => $name . '.example.com', 'cvp_slug' => $name,
				'cvp_docker_mode' => 'docker', 'cvp_install_mode' => 'fresh', 'cvp_hosting_mode' => $mode, 'cvp_buyer_email' => $name . '@example.com',
				'cvp_status' => 'ready') as $k => $v) { $prov->set($k, $v); }
			$prov->save();
			$fake->createRefusal = new CloudComputeException('Linode API POST linode/instances failed (0): timed out', 0);
			$probe->probeReady($prov);
			$prov->load();
			$label = (string)($fake->lastCreateOpts['label'] ?? '');
			$fake->createRefusal = null;
			$fake->lastCreateOpts = null;
			$looked = $fake->looked;
			$fake->looked = array();
			return array($probe, $fake, $prov, SiteRolloutPayload::runOf($prov), $label, $looked);
		};

		list($probe, $fake, $prov, $run, $label, $looked) = $asked();
		check($looked === array(), 'the first ask looks for nothing: none was made before it');
		check((string)$prov->get('cvp_status') === 'ready' && strpos((string)$prov->get('cvp_error'), 'Transient') === 0 && $label !== '',
			'with no answer the order waits for the next pass', (string)$prov->get('cvp_error'));
		$token = (string)$run->get('sro_sealed_run_token');
		$fake->servers = array(array('id' => '88001', 'label' => $label, 'status' => 'running', 'created' => $utc(20), 'region' => 'us-ord'));
		$fake->getInstanceResult = array('id' => '88001', 'ip' => '203.0.113.88', 'ipv6' => '2001:db8::88', 'status' => 'running', 'region' => 'us-ord');
		$probe->probeReady($prov);
		$prov->load();
		$run->load();
		check($fake->looked === array($label) && $fake->lastCreateOpts === null, 'the next pass looks for it by that name and makes no second one');
		check((string)$prov->get('cvp_status') === 'booting' && (string)$prov->get('cvp_instance_id') === '88001'
			&& (string)$prov->get('cvp_instance_ip') === '203.0.113.88' && (string)$prov->get('cvp_instance_ipv6') === '2001:db8::88'
			&& (string)$prov->get('cvp_region') === 'us-ord' && trim((string)$prov->get('cvp_error')) === '',
			'its id, addresses and region are recorded and the build goes on', json_encode(array($prov->get('cvp_status'), $prov->get('cvp_instance_id'), $prov->get('cvp_error'))));
		check((int)$prov->get('cvp_sro_server_rollout_id') === (int)$run->key && (string)$run->get('sro_status') === 'booting'
			&& (string)$run->get('sro_instance_id') === '88001', 'the run it was asked for with takes it', (string)$run->get('sro_status'));
		check($token !== '' && (string)$run->get('sro_sealed_run_token') === $token, 'with the token that is in the server\'s first boot, not a new one');
		$opened = (new SecretBox())->open((string)$prov->get('cvp_admin_pass_sealed'));
		check(($opened['state'] ?? '') === 'ok' && (string)$opened['value'] !== '', 'and the first admin password from that ask is still held');

		// Not in the provider's list yet, and the second ask is not answered either.
		list($probe, $fake, $prov, $run, $label) = $asked();
		$token = $run->unsealRunToken();
		$run->set('sro_run_token_expires', $utc(-300));
		$run->save();
		$fake->createRefusal = new CloudComputeException('Linode API POST linode/instances failed (0): timed out', 0);
		$probe->probeReady($prov);
		$run->load();
		check($fake->lastCreateOpts !== null && $token !== '' && $run->unsealRunToken() === $token && (string)$run->get('sro_run_token_expires') > $utc(-1800),
			'a second ask carries the first one\'s token, for as long again', (string)$run->get('sro_run_token_expires'));
		$fake->createRefusal = $fake->lastCreateOpts = null;
		$fake->servers = array(array('id' => '88001', 'label' => $label, 'status' => 'running', 'created' => $utc(20), 'region' => 'us-ord'));
		$fake->getInstanceResult = array('id' => '88001', 'ip' => '203.0.113.88', 'ipv6' => '2001:db8::88', 'status' => 'running', 'region' => 'us-ord');
		$prov->load();
		$probe->probeReady($prov);
		$prov->load();
		check((string)$prov->get('cvp_status') === 'booting' && (string)$prov->get('cvp_instance_id') === '88001' && $fake->lastCreateOpts === null,
			'so the server either of them made can be taken', (string)$prov->get('cvp_error'));

		foreach (array(
			'none with that name' => array(),
			'a neighbour\'s, whose name only begins the same' => array(array('id' => '88002', 'label' => 'LABEL9', 'status' => 'running', 'created' => $utc(10))),
			'one already being deleted' => array(array('id' => '88003', 'label' => 'LABEL', 'status' => 'deleting', 'created' => $utc(10))),
		) as $what => $servers) {
			list($probe, $fake, $prov, $run, $label) = $asked();
			$fake->servers = array_map(function ($s) use ($label) { $s['label'] = str_replace('LABEL', $label, $s['label']); return $s; }, $servers);
			$probe->probeReady($prov);
			$prov->load();
			check($fake->lastCreateOpts !== null && (string)$prov->get('cvp_instance_id') === '77001' && $probe->lastFailReason === null,
				$what . ': the server is asked for again', (string)$prov->get('cvp_error'));
		}

		foreach (array(
			'one made before the order asked' => array(array('created' => $utc(3 * 86400)), null),
			'one with no time of making' => array(array('created' => ''), null),
			'two with that name' => array(array(), array('id' => '88005', 'status' => 'running', 'created' => $utc(5))),
			'one whose install has ended' => array(array(), 'fail'),
			'one whose token has run out' => array(array(), 'expire'),
		) as $what => $case) {
			list($probe, $fake, $prov, $run, $label) = $asked();
			$fake->servers = array($case[0] + array('id' => '88004', 'label' => $label, 'status' => 'running', 'created' => $utc(10)));
			if (is_array($case[1])) { $fake->servers[] = $case[1] + array('label' => $label); }
			if ($case[1] === 'fail') { $run->failIfLive('test'); }
			if ($case[1] === 'expire') { $run->set('sro_run_token_expires', $utc(60)); $run->save(); }
			$probe->probeReady($prov);
			$prov->load();
			$why = (string)$probe->lastFailReason;
			check($fake->lastCreateOpts === null && (string)$prov->get('cvp_status') === 'failed' && trim((string)$prov->get('cvp_instance_id')) === ''
				&& strpos($why, '88004') !== false && strpos($why, $label) !== false && strpos($why, 'nothing was deleted') !== false,
				$what . ': the order stops, naming it, and nothing is made', $why);
			check($fake->deleted === array(), 'and nothing is deleted');
		}
		// The person deleted it at the provider and started the order again.
		$fake->servers = array();
		$prov->set('cvp_status', 'ready');
		$prov->save();
		$probe->probeReady($prov);
		$prov->load();
		check((string)$prov->get('cvp_instance_id') === '77001' && (string)$prov->get('cvp_status') === 'booting',
			'started again with that server gone, it is built', (string)$prov->get('cvp_error'));

		list($probe, $fake, $prov) = $asked();
		$fake->lookRefusal = new CloudComputeException('Linode API GET linode/instances failed (502)', 502);
		$probe->probeReady($prov);
		$prov->load();
		check($fake->lastCreateOpts === null && (string)$prov->get('cvp_status') === 'ready', 'a provider that cannot be asked is asked again next pass, and nothing is made',
			(string)$prov->get('cvp_error'));

		// A server deleted by a retry is no lost ask: its run had it.
		list($probe, $fake, $prov, $run, $label) = $asked();
		(new ServerRolloutRunner())->attachServer($run, array('id' => '88006', 'ip' => '203.0.113.86'));
		$run->failIfLive('its install stopped');
		$fake->servers = array(array('id' => '88006', 'label' => $label, 'status' => 'shutting_down', 'created' => $utc(10)));
		$probe->probeReady($prov);
		$prov->load();
		check($fake->looked === array() && (string)$prov->get('cvp_instance_id') === '77001', 'a retry whose failed server was just deleted makes the new one at once');
	}

	private $rdns_node_ids = [];

	/**
	 * A node the pipeline made is named for its domain, so a run that dies
	 * before its teardown would leave it on the dashboard for good. Named as a
	 * fixture, the next harness boot reclaims it (ManagedNode::FIXTURE_NAME_PREFIX).
	 */
	private function fixture_name(int $node_id) {
		if ($node_id <= 0) { return; }
		$node = new ManagedNode($node_id, TRUE);
		if ($node->key && !ManagedNode::is_fixture_name((string)$node->get('mgn_name'))) {
			$node->set('mgn_name', harness_fixture_name($node->get('mgn_name')));
			$node->save();
		}
	}

	private function cleanup() {
		$ids = [$this->user_id, $this->user_id + 20000];
		// The site runs this test's provisions opened, by the run's subject
		// (each provision's domain carries its section's suffix).
		foreach ($this->suffixes as $suffix) {
			$this->db->prepare("DELETE FROM sro_server_rollouts WHERE sro_payload = 'site' AND sro_subject LIKE ?")
				->execute(['%-' . $suffix . '.example.com']);
		}
		// A provisioner that failed after making its node returned before the
		// test could rename it; the provision still names it.
		$q = $this->db->prepare("SELECT mgn_managed_node_id FROM mgn_managed_nodes
			JOIN cvp_customer_cloud_provisions ON cvp_mgn_managed_node_id = mgn_managed_node_id
			WHERE cvp_usr_user_id IN (?, ?)");
		$q->execute($ids);
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $node_id) {
			$this->fixture_name((int)$node_id);
		}
		$q = $this->db->prepare("DELETE FROM cvp_customer_cloud_provisions WHERE cvp_usr_user_id IN (?, ?)");
		$q->execute($ids);
		$q = $this->db->prepare("DELETE FROM cca_customer_cloud_accounts WHERE cca_usr_user_id IN (?, ?)");
		$q->execute($ids);
		foreach ($this->rdns_node_ids as $node_id) {
			$this->db->prepare("DELETE FROM sps_storage_spaces WHERE sps_mgn_managed_node_id = ?")->execute([$node_id]);
			$q = $this->db->prepare("DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?");
			$q->execute([$node_id]);
		}
	}
}

/** Records the arguments NodeReverseDns passes through; no network. */
class RdnsFakeDriver implements CloudComputeProvider {
	// Power and the account's transfer pool (CloudComputeProvider 1.2). Recorded
	// rather than refused: a test that shuts an instance down should be able to
	// see that it did.
	public $shutdowns = array();
	public $boots = array();
	public $transfer = array('used_gb' => 0.0, 'quota_gb' => 1000.0, 'billable_gb' => 0.0);

	public function shutdownInstance(string $instance_id): void { $this->shutdowns[] = $instance_id; }
	public function bootInstance(string $instance_id): void { $this->boots[] = $instance_id; }
	public function getTransfer(): array { return $this->transfer; }

	public $calls = 0;
	public $last_instance = '';
	public $last_ip = '';
	public $last_hostname = '';

	public function createInstance(array $opts): array { throw new CloudComputeException('not used'); }
	public function getInstance(string $instance_id): array { throw new CloudComputeException('not used'); }
	public function rebuildInstance(string $instance_id, array $opts): array { throw new CloudComputeException('not used'); }
	public function deleteInstance(string $instance_id): void { throw new CloudComputeException('not used'); }

	public function setReverseDns(string $instance_id, string $ip, string $hostname): array {
		$this->calls++;
		$this->last_instance = $instance_id;
		$this->last_ip = $ip;
		$this->last_hostname = $hostname;
		return array('ip' => $ip, 'rdns' => $hostname);
	}
}

/** Records createInstance opts and serves a settable getInstance result. */
class KeylessProbeDriver implements CloudComputeProvider {
	// Power and the account's transfer pool (CloudComputeProvider 1.2). Recorded
	// rather than refused: a test that shuts an instance down should be able to
	// see that it did.
	public $shutdowns = array();
	public $boots = array();
	public $transfer = array('used_gb' => 0.0, 'quota_gb' => 1000.0, 'billable_gb' => 0.0);

	public function shutdownInstance(string $instance_id): void { $this->shutdowns[] = $instance_id; }
	public function bootInstance(string $instance_id): void { $this->boots[] = $instance_id; }
	public function getTransfer(): array { return $this->transfer; }

	public $lastCreateOpts = null;
	public $getInstanceResult = ['id' => '77001', 'ip' => '', 'status' => 'provisioning'];

	/** When set, createInstance is refused with this exception. */
	public $createRefusal = null;

	public function createInstance(array $opts): array {
		$this->lastCreateOpts = $opts;
		if ($this->createRefusal !== null) {
			throw $this->createRefusal;
		}
		return ['id' => '77001', 'ip' => '', 'status' => 'provisioning'];
	}
	public function getInstance(string $instance_id): array { return $this->getInstanceResult; }
	public function rebuildInstance(string $instance_id, array $opts): array { throw new CloudComputeException('not used'); }
	public function deleteInstance(string $instance_id): void {}
	public function setReverseDns(string $instance_id, string $ip, string $hostname): array {
		return ['ip' => $ip, 'rdns' => $hostname];
	}
}

/** KeylessProbeDriver at a provider that lists its servers by name. */
class NamedProbeDriver extends KeylessProbeDriver implements CloudInstancesByLabel {
	public $servers = array();
	public $looked = array();
	public $deleted = array();
	public $lookRefusal = null;

	public function instancesLabelled(string $label): array {
		$this->looked[] = $label;
		if ($this->lookRefusal !== null) {
			throw $this->lookRefusal;
		}
		return array_values(array_filter($this->servers, function ($s) use ($label) { return $s['label'] === $label; }));
	}
	public function listInstances(): array { return $this->servers; }
	public function getInstanceTransfer(string $instance_id): array { throw new CloudComputeException('not used'); }
	public function deleteInstance(string $instance_id): void { $this->deleted[] = $instance_id; }
}

/** Runs the pipeline's handlers against a fake driver, no OAuth, no network. */
class KeylessProbeProvision extends ProvisionCustomerCloud {
	public $fakeDriver;
	public $lastFailReason;
	public $notices = [];
	protected function get_driver($provision) { return $this->fakeDriver; }
	protected function resolve_driver($provision): array { return ['driver' => $this->fakeDriver, 'reason' => '', 'park' => false]; }
	// Record the failure instead of emailing the ops address from a test.
	protected function alert_and_fail($provision, $reason) {
		$this->lastFailReason = $reason;
		$provision->fail($reason);
	}
	protected function notify_ops(string $subject, string $body): void { $this->notices[] = ['subject' => $subject, 'body' => $body]; }
	public function probeReady($p) { return $this->handle_ready($p); }
	public function probeBooting($p) { return $this->handle_booting($p); }
}

(new CustomerCloudProvisioningTest())->run();
harness_finish();
?>
