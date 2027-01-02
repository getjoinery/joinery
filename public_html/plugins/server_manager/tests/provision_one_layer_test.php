<?php
/** @joinery-test
 * name: provision_one_layer
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 240
 */
/**
 * One layer of encryption, never two (specs/hosted_data_promise_disk_encryption.md
 * D1a, D10, WP3): a server whose data root we encrypt is born with the
 * provider's own disk encryption off and no provider swap disk, and is checked.
 *
 * Against Linode's API through a Guzzle mock (no real provider is ever asked):
 *
 *  - the driver sends disk_encryption only where the region offers the
 *    capability, refuses 'disabled' in a distributed region before any create,
 *    sends swap_size when given and 0 otherwise, and reports each instance's disk_encryption;
 *    regions() carries site_type and the capability;
 *  - the pipeline: an encrypted provision is created with disk_encryption
 *    disabled and swap_size 0, an unencrypted one with its encryption on and swap_size 0; an instance
 *    reporting the provider's layer on fails the provision before install, at
 *    create and at booting, with its instance id already saved; an absent
 *    answer is unknown and proceeds; a distributed region is refused before
 *    anything is created; the install passes install.sh --encrypted-data-root
 *    and this management node's recovery public key;
 *  - a relay birth sends neither field; an adopted server records the
 *    provider's answer and never claims ours;
 *  - while data_root_encryption_offered is off, nothing is marked encrypted.
 *
 * Every provision here is in a customer's account that does not exist, so the
 * real Provision Customer Cloud task can never create a server for one.
 *
 * Run: php plugins/server_manager/tests/provision_one_layer_test.php
 *
 * @version 1.6 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.5 - the install is the site's first boot: its fields and its script carry the flags, not an install job
 * @version 1.4 - an unencrypted provision asks the provider's own disk encryption on by name where the region offers it
 * @version 1.3 - each adoption case's address is one no provision holds and the other case did not draw
 * @version 1.2 - the adopted servers are in a real account of ours, whose provider adoption records (B40)
 * @version 1.1 - a copy's layer is decided by SiteCopyRunner::copy_encryption(), never ticked, and a copy into its
 *               owner's account with a proven site key is born sealed to it (specs/site_copy_final_test.md E1)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
// The core Advance server rollouts task runs every minute and would move (or
// fail, for a payload it does not know) this suite's live runs: hold its passes.
harness_hold_task_passes();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/cloud_compute/LinodeComputeDriver.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionCustomerCloud.php'));

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** Runs the pipeline's two create-side steps against the driver given, no OAuth, no mail. */
class OneLayerProbe extends ProvisionCustomerCloud {
	public $driver;
	public $failures = array();
	/** What the row on disk named as its instance at the moment a failure was decided. */
	public $stored_instance_at_fail = null;
	protected function get_driver($provision) { return $this->driver; }
	protected function resolve_driver($provision): array { return array('driver' => $this->driver, 'reason' => '', 'park' => false); }
	protected function alert_and_fail($provision, $reason) {
		$this->failures[] = $reason;
		$on_disk = new CustomerCloudProvision((int)$provision->key, TRUE);
		$this->stored_instance_at_fail = (string)$on_disk->get('cvp_instance_id');
		$provision->fail($reason);
	}
	protected function notify_ops(string $subject, string $body): void {}
	public function ready($p) { return $this->handle_ready($p); }
	public function booting($p) { return $this->handle_booting($p); }
}

/** A Linode driver over a scripted HTTP queue; every request lands in $history. */
function pol_driver(array $responses, &$history): LinodeComputeDriver {
	$history = array();
	// The test-account size check reads the company before a create; it is
	// answered here, apart from the queue: a customer's account, so it goes on.
	$queue = new MockHandler($responses);
	$stack = HandlerStack::create(function ($request, array $options) use ($queue) {
		if ($request->getUri()->getPath() === '/v4/account') {
			return \GuzzleHttp\Promise\Create::promiseFor(pol_json(array('company' => 'Customer')));
		}
		return $queue($request, $options);
	});
	$stack->push(Middleware::history($history));
	return new LinodeComputeDriver('test-token', new Client(array('handler' => $stack, 'base_uri' => LinodeComputeDriver::API_BASE)));
}

function pol_json(array $body, int $status = 200): Response {
	return new Response($status, array('Content-Type' => 'application/json'), json_encode($body));
}

/** A region as Linode's API describes it. */
function pol_region(string $id, string $site_type, bool $disk_encryption): Response {
	$caps = array('Linodes', 'Block Storage', 'Metadata');
	if ($disk_encryption) {
		$caps[] = 'Disk Encryption';
	}
	return pol_json(array('id' => $id, 'label' => 'Region ' . $id, 'site_type' => $site_type, 'capabilities' => $caps, 'status' => 'ok'));
}

/** An instance as Linode's API returns it; $layer null leaves the field out. */
function pol_instance(string $id, ?string $layer, string $status = 'provisioning', string $ip = ''): Response {
	$body = array('id' => (int)$id, 'status' => $status, 'label' => 'pol-' . $id, 'region' => 'us-east',
		'ipv4' => $ip !== '' ? array($ip) : array(), 'ipv6' => $ip !== '' ? '2001:db8::' . substr($id, -3) . '/128' : null);
	if ($layer !== null) {
		$body['disk_encryption'] = $layer;
	}
	return pol_json($body);
}

/** [method path, decoded json body] of each request made. */
function pol_requests(array $history): array {
	$out = array();
	foreach ($history as $h) {
		$req = $h['request'];
		if ($req->getUri()->getPath() === '/v4/account') {
			continue;   // the size check's read, before every create
		}
		$out[] = array($req->getMethod() . ' ' . $req->getUri()->getPath(), json_decode((string)$req->getBody(), true) ?: array());
	}
	return $out;
}

/** The body of the create call, or null when none was made. */
function pol_create_body(array $history): ?array {
	foreach (pol_requests($history) as $r) {
		if ($r[0] === 'POST /v4/linode/instances') {
			return $r[1];
		}
	}
	return null;
}

$suffix = bin2hex(random_bytes(3));
$db = DbConnector::get_instance()->get_db_link();

/**
 * A provision in a customer's account that does not exist: the real task can
 * only park it, never create a server for it.
 */
$make_provision = function (string $tag, bool $encrypted, array $extra = array()) use ($suffix) {
	$p = new CustomerCloudProvision(NULL);
	$p->set('cvp_origin', 'admin');
	$p->set('cvp_usr_user_id', 990000 + random_int(0, 9999));
	$p->set('cvp_domain', 'harnesstest-ol-' . $tag . '-' . $suffix . '.example.com');
	$p->set('cvp_slug', 'harnesstest-ol-' . $tag . '-' . $suffix);
	$p->set('cvp_sitename', 'ol' . $tag . $suffix);
	$p->set('cvp_hosting_mode', 'customer');
	$p->set('cvp_region', 'us-east');
	$p->set('cvp_instance_type', 'g6-nanode-1');
	$p->set('cvp_docker_mode', 'bare-metal');
	$p->set('cvp_install_mode', 'fresh');
	$p->set('cvp_status', 'ready');
	if ($encrypted) {
		$p->set('cvp_data_root_encrypted', true);
	}
	foreach ($extra as $k => $v) {
		$p->set($k, $v);
	}
	$p->save();
	$p->load();
	harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $p->key);
	return $p;
};
// The site runs these provisions open, by subject (each domain carries the suffix).
harness_defer(function () use ($db, $suffix) {
	$db->prepare("DELETE FROM sro_server_rollouts WHERE sro_payload = 'site' AND sro_subject LIKE ?")
		->execute(array('%-' . $suffix . '.example.com'));
});
// The release a first boot installs is pinned without reading one.
SiteRolloutPayload::$release_pin = function (string $stream, string $version) {
	return array('https://releases.example/static_files/joinery-core-0.0.1.tar.gz', str_repeat('cd', 32));
};

$key_ready = BackupRecoveryKey::is_ready();
$recovery_key = $key_ready ? base64_encode(BackupRecoveryKey::public_key()) : '';

// ---------------------------------------------------------------------------
section('The driver: disk_encryption and swap_size reach Linode only where they mean something');

$create = array('label' => 'pol-a', 'region' => 'us-east', 'type' => 'g6-nanode-1', 'image' => 'linode/ubuntu24.04',
	'root_pass' => 'Aa1!deadbeef');

$d = pol_driver(array(pol_region('us-east', 'core', true), pol_instance('880001', 'disabled')), $h);
$i = $d->createInstance($create + array('disk_encryption' => 'disabled', 'swap_size' => 0));
$body = pol_create_body($h);
check(($body['disk_encryption'] ?? null) === 'disabled', 'a core region with the capability: disk_encryption disabled is sent', json_encode($body));
check(array_key_exists('swap_size', (array)$body) && $body['swap_size'] === 0, 'swap_size 0 is sent, so Linode makes no swap disk');
check(pol_requests($h)[0][0] === 'GET /v4/regions/us-east', 'the region is asked first');
check(($i['disk_encryption'] ?? 'x') === 'disabled', 'the created instance reports its disk_encryption');

$d = pol_driver(array(pol_region('us-west', 'core', false), pol_instance('880002', null)), $h);
$i = $d->createInstance(array_replace($create, array('region' => 'us-west')) + array('disk_encryption' => 'disabled', 'swap_size' => 0));
$body = pol_create_body($h);
check(is_array($body) && !array_key_exists('disk_encryption', $body),
	'a core region without the capability: no field is sent (there is no layer to turn off)', json_encode($body));
check(array_key_exists('disk_encryption', $i) && $i['disk_encryption'] === null, 'an instance that does not say reports null (unknown)');

$d = pol_driver(array(pol_region('us-edge-1', 'distributed', true), pol_instance('880003', 'enabled')), $h);
$threw = null;
try {
	$d->createInstance(array_replace($create, array('region' => 'us-edge-1')) + array('disk_encryption' => 'disabled'));
} catch (CloudComputeException $e) {
	$threw = $e;
}
check($threw !== null && (int)$threw->getCode() === 400 && stripos($threw->getMessage(), 'distributed') !== false,
	'a distributed region refuses disabled, as a terminal error', $threw ? $threw->getMessage() : 'no exception');
check(pol_create_body($h) === null && count(pol_requests($h)) === 1, 'and nothing is created');

$d = pol_driver(array(pol_instance('880004', 'enabled')), $h);
$d->createInstance($create);
$body = pol_create_body($h);
check(count(pol_requests($h)) === 1 && is_array($body) && !array_key_exists('disk_encryption', $body) && ($body['swap_size'] ?? null) === 0,
	'with neither option, one call: no disk_encryption field, and swap_size 0 (never Linode\'s swap disk)', json_encode($body));

$d = pol_driver(array(pol_instance('880005', 'enabled', 'running', '198.51.100.5'), pol_instance('880005', 'garbage')), $h);
check($d->getInstance('880005')['disk_encryption'] === 'enabled', 'getInstance reports the provider\'s layer on');
check($d->getInstance('880005')['disk_encryption'] === null, 'a value that is neither enabled nor disabled is unknown');

$d = pol_driver(array(pol_json(array('data' => array(
	array('id' => 'us-east', 'label' => 'Newark, NJ', 'site_type' => 'core', 'capabilities' => array('Linodes', 'Disk Encryption')),
	array('id' => 'us-edge-1', 'label' => 'Edge', 'site_type' => 'distributed', 'capabilities' => array('Linodes')),
), 'page' => 1, 'pages' => 1))), $h);
$regions = $d->regions();
check(($regions['us-east']['site_type'] ?? '') === 'core' && ($regions['us-east']['disk_encryption'] ?? null) === true
	&& ($regions['us-east']['label'] ?? '') === 'Newark, NJ',
	'regions() carries each region\'s site_type, label and the disk-encryption capability', json_encode($regions));
check(($regions['us-edge-1']['site_type'] ?? '') === 'distributed' && ($regions['us-edge-1']['disk_encryption'] ?? null) === false,
	'including a distributed region without it');
$threw = false;
try { $d->regionInfo(' '); } catch (CloudComputeException $e) { $threw = true; }
check($threw, 'regionInfo refuses a blank region rather than reading the whole list');

// B28: a data root on a Block Storage volume sits under the volume's encryption.
$vols = pol_json(array('data' => array(
	array('id' => 18488612, 'label' => 'mgr-b-vol', 'encryption' => 'enabled'),
	array('id' => 18488613, 'label' => 'plain-vol', 'encryption' => 'disabled'),
), 'page' => 1, 'pages' => 1));
$d = pol_driver(array($vols, $vols), $h);
check($d->volumeEncryption('880006', '/dev/disk/by-id/scsi-0Linode_Volume_mgr-b-vol') === 'enabled'
	&& $d->volumeEncryption('880006', '/dev/disk/by-id/scsi-0Linode_Volume_plain-vol') === 'disabled'
	&& pol_requests($h)[0][0] === 'GET /v4/linode/instances/880006/volumes',
	'volumeEncryption reads the attached volume by the label in its device path', json_encode(pol_requests($h)));
$d = pol_driver(array(), $h);
check($d->volumeEncryption('880006', '/dev/sdb') === '' && count($h) === 0,
	'a device that is not a volume is the server\'s own disk: no answer of the volume\'s, and nothing asked');
$d = pol_driver(array($vols), $h);
$threw = false;
try { $d->volumeEncryption('880006', '/dev/disk/by-id/scsi-0Linode_Volume_gone'); } catch (CloudComputeException $e) { $threw = true; }
check($threw, 'a volume this instance does not have is an error, never a guess');

// ---------------------------------------------------------------------------
section('The pipeline: an encrypted provision is born with the provider\'s layer off and no swap disk');

if (!$key_ready) {
	// Without a proven recovery key nothing encrypted may be made: the refusal
	// is the whole behaviour to prove on such a box.
	$p = $make_provision('nokey', true);
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_region('us-east', 'core', true), pol_instance('880100', 'disabled')), $h);
	$probe->ready($p);
	$p->load();
	check($p->get('cvp_status') === 'failed' && count($h) === 0 && stripos((string)$p->get('cvp_error'), 'recovery key') !== false,
		'without a proven recovery key, an encrypted provision is refused before anything is asked or created', (string)$p->get('cvp_error'));
	harness_skip('the encrypted-birth checks', 'this management node has no proven recovery key');
} else {
	$p = $make_provision('enc', true);
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_region('us-east', 'core', true), pol_instance('880101', 'disabled')), $h);
	$probe->ready($p);
	$p->load();
	$body = pol_create_body($h);
	check(($body['disk_encryption'] ?? null) === 'disabled' && array_key_exists('swap_size', (array)$body) && $body['swap_size'] === 0,
		'the create carries disk_encryption disabled and swap_size 0', json_encode($body));
	check($p->get('cvp_status') === 'booting' && (string)$p->get('cvp_instance_id') === '880101', 'and the provision boots');
	check($p->get('cvp_provider_disk_encryption') === 'disabled', 'the provider\'s answer is recorded: disabled');

	$p = $make_provision('plain', false);
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_region('us-east', 'core', true), pol_instance('880102', 'enabled')), $h);
	$probe->ready($p);
	$p->load();
	$body = pol_create_body($h);
	check(is_array($body) && ($body['disk_encryption'] ?? null) === 'enabled' && ($body['swap_size'] ?? null) === 0,
		'an unencrypted provision asks the provider\'s own disk encryption on, by name, and no swap disk', json_encode(pol_requests($h)));

	$p2 = $make_provision('plainnocap', false, array('cvp_region' => 'us-west'));
	$probe2 = new OneLayerProbe();
	$probe2->driver = pol_driver(array(pol_region('us-west', 'core', false), pol_instance('880107', null)), $h2);
	$probe2->ready($p2);
	$p2->load();
	$body2 = pol_create_body($h2);
	check(is_array($body2) && !array_key_exists('disk_encryption', $body2) && $p2->get('cvp_status') === 'booting',
		'in a region that does not offer it, nothing is asked and the provision still boots', json_encode(pol_requests($h2)));
	check($p->get('cvp_status') === 'booting' && $p->get('cvp_provider_disk_encryption') === 'enabled',
		'and records the provider\'s layer as it answered, for the node page\'s count of layers (E4)');

	// -----------------------------------------------------------------------
	section('The provider\'s layer reported on fails the provision before install');

	$p = $make_provision('oncreate', true);
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_region('us-east', 'core', true), pol_instance('880103', 'enabled')), $h);
	$probe->ready($p);
	$p->load();
	check($p->get('cvp_status') === 'failed' && stripos((string)$p->get('cvp_error'), 'disk encryption is on') !== false
		&& stripos((string)$p->get('cvp_error'), 'only layer') !== false,
		'at create: failed, saying the provider\'s layer is on and ours must be the only one', (string)$p->get('cvp_error'));
	check($probe->stored_instance_at_fail === '880103', 'its instance id was saved before the check failed it',
		var_export($probe->stored_instance_at_fail, true));
	check((string)$p->get('cvp_instance_id') === '880103' && $p->get('cvp_provider_disk_encryption') === 'enabled',
		'the row names the machine left for its owner to delete, and what the provider said');
	check(!(int)$p->get('cvp_mgn_managed_node_id'), 'no node is made, so nothing is installed');

	$p = $make_provision('onboot', true, array('cvp_status' => 'booting', 'cvp_instance_id' => '880104',
		'cvp_provider_disk_encryption' => 'unknown'));
	$onboot_run = SiteRolloutPayload::openRun($p, null);
	$p->load();
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_instance('880104', 'enabled', 'running', '198.51.100.104')), $h);
	$probe->booting($p);
	$p->load();
	check($p->get('cvp_status') === 'failed' && stripos((string)$p->get('cvp_error'), 'disk encryption is on') !== false,
		'at booting: failed the same way', (string)$p->get('cvp_error'));
	check(!(int)$p->get('cvp_mgn_managed_node_id') && $p->get('cvp_provider_disk_encryption') === 'enabled',
		'before any node exists, with the answer recorded');
	$onboot_run->load();
	check((string)$onboot_run->get('sro_status') === 'failed', 'and its run fails with it, its credentials erased');

	// -----------------------------------------------------------------------
	section('An absent answer is unknown, and the provision proceeds');

	$p = $make_provision('absent', true);
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_region('us-east', 'core', true), pol_instance('880105', null)), $h);
	$probe->ready($p);
	$p->load();
	check($p->get('cvp_status') === 'booting' && $p->get('cvp_provider_disk_encryption') === 'unknown',
		'at create: recorded unknown, and it boots', $p->get('cvp_status') . ' / ' . var_export($p->get('cvp_provider_disk_encryption'), true));

	// At booting, all the way to the node: the server's first boot names the
	// encrypted data root and the recovery key it is sealed to.
	$ip = '198.51.100.' . random_int(110, 240);
	$p = $make_provision('install', true, array('cvp_status' => 'booting', 'cvp_instance_id' => '880106',
		'cvp_provider_disk_encryption' => 'disabled'));
	$install_run = SiteRolloutPayload::openRun($p, null);
	$p->load();
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_instance('880106', null, 'running', $ip)), $h);
	$probe->booting($p);
	$p->load();
	$node_id = (int)$p->get('cvp_mgn_managed_node_id');
	if ($node_id) {
		$db->prepare('DELETE FROM sps_storage_spaces WHERE sps_mgn_managed_node_id = ?')->execute(array($node_id));
		$db->prepare('UPDATE cvp_customer_cloud_provisions SET cvp_mgn_managed_node_id = NULL WHERE cvp_customer_cloud_provision_id = ?')
			->execute(array($p->key));
		$db->prepare('DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?')->execute(array($node_id));
	}
	check($p->get('cvp_status') === 'installing' && $node_id > 0, 'an absent answer at booting does not stop the install',
		(string)$p->get('cvp_status') . ' ' . (string)$p->get('cvp_error'));
	check($p->get('cvp_provider_disk_encryption') === 'disabled', 'and does not overwrite the answer the create gave');
	$boot = (array)($install_run->fields()['first_boot'] ?? array());
	check(($boot['ENCRYPTED_DATA_ROOT'] ?? '') === '1' && ($boot['RECOVERY_PUBLIC_KEY'] ?? '') === $recovery_key,
		'the first boot carries the encrypted data root and this management node\'s recovery key');
	check(strlen($recovery_key) === 1624, 'the key passed is the base64 X-Wing public key (1624 characters)');
	$again = SiteRolloutPayload::fields($p, false);
	check(($again['ENCRYPTED_DATA_ROOT'] ?? '') === '1' && ($again['RECOVERY_PUBLIC_KEY'] ?? '') === $recovery_key,
		'and a retried install, whose fields are read from the provision again, is encrypted the same way');

	// -----------------------------------------------------------------------
	section('A distributed region is refused before anything is created');

	$p = $make_provision('edge', true, array('cvp_region' => 'us-edge-1'));
	$probe = new OneLayerProbe();
	$probe->driver = pol_driver(array(pol_region('us-edge-1', 'distributed', true), pol_instance('880107', 'enabled')), $h);
	$probe->ready($p);
	$p->load();
	check($p->get('cvp_status') === 'failed' && stripos((string)$p->get('cvp_error'), 'distributed') !== false,
		'refused, saying why', (string)$p->get('cvp_error'));
	check(count($h) === 1 && pol_create_body($h) === null && trim((string)$p->get('cvp_instance_id')) === '',
		'only the region was asked: no instance exists');
}

// ---------------------------------------------------------------------------
section('The first boot: the flags go on the line that makes the data root');

// The script (site_first_boot.sh): the data root is made by install.sh server
// on bare metal and install.sh docker on a Docker host, so the encryption
// options go there and nowhere else.
$script = (string)file_get_contents(SiteRolloutPayload::templatePath());
check(preg_match('/install\.sh -y -q server [^\n]*"\$\{ENCRYPTED\[@\]\}"/', $script) === 1, 'bare metal: on install.sh server');
check(preg_match('/install\.sh -y -q docker [^\n]*\n?[^\n]*"\$\{ENCRYPTED\[@\]\}"/', $script) === 1, 'Docker: on install.sh docker');
check(preg_match('/install\.sh -y -q site [^\n]*(\n[^\n]*\\\n)?[^\n]*ENCRYPTED/', $script) === 0, 'and not on the site install');
// The installer keeps root key login only where this script wrote root's keys
// and its own sshd file first (install.sh ssh_login_kept), so no flag is
// passed and the order is what counts.
$keys_at = strpos($script, '00-joinery-agent-managed.conf');
$first_install = strpos($script, './install.sh -y -q ');
check(strpos($script, '--keep-root-login') === false && $keys_at !== false && $first_install !== false && $keys_at < $first_install,
	'no step passes --keep-root-login: root\'s keys and the sshd file are written before the installer first runs');
check(preg_match('/LOGIN\}" != "no" \]\] && grep -qi \'\^denyusers \'/', $script) === 1,
	'and the closing check fails a server given root keys whose sshd refuses accounts by a DenyUsers line');

// The fields, from the provision: what each kind of site is told.
$fields_for = function (array $values) use ($suffix) {
	$p = new CustomerCloudProvision(NULL);
	$p->set('cvp_origin', 'admin');
	$p->set('cvp_domain', 'ol-' . $suffix . '.example.com');
	$p->set('cvp_slug', 'olsite' . $suffix);
	$p->set('cvp_sitename', 'olsite' . $suffix);
	$p->set('cvp_install_mode', 'fresh');
	$p->set('cvp_docker_mode', 'bare-metal');
	foreach ($values as $k => $v) {
		$p->set($k, $v);
	}
	return SiteRolloutPayload::fields($p, false);
};
$own_mail = $fields_for(array());
check($own_mail['NO_MAIL_SERVER'] === '' && $own_mail['MAIL_HOSTNAME'] === 'ol-' . $suffix . '.example.com',
	'a bare-metal site with its own mail server is told the name it receives at');
$no_mail = $fields_for(array('cvp_no_mail_server' => true));
check($no_mail['NO_MAIL_SERVER'] === '1' && $no_mail['MAIL_HOSTNAME'] === '', 'one with no mail server is told so, and no name');
check(preg_match('/install\.sh -y -q server [^\n]*"\$\{NO_MAIL\[@\]\}"/', $script) === 1
	&& preg_match('/install\.sh -y -q site --bare-metal[^\n]*\n[^\n]*\n[^\n]*"\$\{NO_MAIL\[@\]\}"/', $script) === 1,
	'and both installer steps are told: the server installs none, the site records it');
$docker = $fields_for(array('cvp_docker_mode' => 'docker'));
check($docker['MAIL_HOSTNAME'] === '' && $docker['NO_MAIL_SERVER'] === '' && $docker['SERVICES_URL'] === '',
	'a site in a container is told none of a server\'s mail or services options');
check($docker['HOST_AGENT_NAME'] === 'olsite' . $suffix . '-host' && $docker['PORT'] === '8080', 'and its host agent\'s name and its port');
$plain = $fields_for(array());
check($plain['ENCRYPTED_DATA_ROOT'] === '' && $plain['RECOVERY_PUBLIC_KEY'] === '', 'an unencrypted install passes neither');
$named = $fields_for(array('cvp_buyer_email' => 'Owner@Example.com'));
check($named['ADMIN_EMAIL'] === 'owner@example.com', 'the buyer\'s address becomes the admin account, lower-cased');
$copy_like = $fields_for(array('cvp_install_mode' => 'bare', 'cvp_docker_mode' => 'docker', 'cvp_buyer_email' => 'owner@example.com'));
check($copy_like['ADMIN_EMAIL'] === '' && $copy_like['HOST_AGENT_NAME'] === 'olsite' . $suffix, 'a bare host makes no admin account; its agent takes the site name');
$plain_words = new ReflectionMethod('SiteRolloutPayload', 'plainWords');
check($plain_words->invoke(null, "Wanda \"O'Brien\" \$(x)}") === "Wanda O'Brien (x)", 'a name keeps no character that would end its quoting');
foreach (array('' => 'no key', 'not-a-key' => 'a malformed key', base64_encode(str_repeat('a', 24)) => 'a key of the wrong size') as $bad => $what) {
	$threw = false;
	try {
		$fields_for(array('cvp_data_root_encrypted' => true, 'cvp_recovery_public_key' => $bad === '' ? 'x' : $bad));
	} catch (Exception $e) {
		$threw = stripos($e->getMessage(), 'recovery public key') !== false;
	}
	check($threw, 'an encrypted install with ' . $what . ' is refused, never sent without its recipient');
}

// ---------------------------------------------------------------------------
section('A relay birth sends no disk_encryption');

if (!class_exists('RelayRolloutPayload')) {
	harness_skip('relay births', 'the mailbox plugin is not active here');
} elseif (!is_file(PathHelper::getIncludePath('agent_dist/support_bundle.tar.gz'))) {
	harness_skip('relay births', 'no agent_dist/support_bundle.tar.gz on this deployment');
} else {
	$relay_driver = pol_driver(array(
		pol_json(array('id' => 'us-test', 'site_type' => 'core', 'capabilities' => array('Linodes', 'Metadata', 'Disk Encryption'))),
		pol_instance('880200', 'enabled'),
	), $rh);
	ServerRolloutRunner::$driver_factory = function ($run) use ($relay_driver) { return $relay_driver; };
	harness_defer(function () { ServerRolloutRunner::$driver_factory = null; });
	// The birth's user-data names the relay keys: a run's own, so the test
	// never mints the deployment's real ones as a side effect.
	RelayClientIdentity::useThrowawayForTests(RelayClientIdentity::KIND_CLIENT);
	RelayClientIdentity::useThrowawayForTests(RelayClientIdentity::KIND_OPERATOR);
	harness_defer(function () { RelayClientIdentity::resetForTests(); });
	// A relay's birth is a server rollout carrying the relay payload.
	$run = new ServerRollout(NULL);
	$run->set('sro_payload', 'relay');
	$run->set('sro_target', 'made');
	$run->set('sro_kind', 'provision');
	$run->set('sro_status', 'ready');
	$run->set('sro_provider', 'linode');
	$run->set('sro_subject', 'mx.pol-' . $suffix . '.example');
	$run->setFields(array('mail_hostname' => 'mx.pol-' . $suffix . '.example'));
	$run->set('sro_region', 'us-test');
	$run->set('sro_instance_type', 'g6-test-1');
	$run->sealToken('fake-access-token');
	$run->save();
	harness_register_model('ServerRollout', $run->key);
	harness_defer(function () use ($run) { $run->eraseBundle(); });
	$said = (new ServerRolloutRunner())->advance($run);
	$body = pol_create_body($rh);
	check(is_array($body) && !array_key_exists('disk_encryption', $body) && ($body['swap_size'] ?? null) === 0,
		'the relay is created with the provider\'s disk defaults and no swap disk', $said . ' ' . json_encode(pol_requests($rh)));
}

// ---------------------------------------------------------------------------
section('An adopted server records the provider\'s answer and never claims ours');

/** One account of ours holding fixed servers. */
class PolAdoptionAccount implements CloudMachineTransfer {
	public $instances;
	function __construct(array $instances) { $this->instances = $instances; }
	public function listInstances(): array { return $this->instances; }
	public function getInstanceTransfer(string $instance_id): array { return array(); }
}
$adopter = make_user('pol' . $suffix, 10);
$no_dns = function ($name) { return array(); };
// The account the server is in: adoption records its provider.
$pol_oca = new OperatorCloudAccount(NULL);
$pol_oca->set('oca_provider', 'linode');
$pol_oca->set('oca_method', OperatorCloudAccount::METHOD_KEY);
$pol_oca->set('oca_account_name', harness_fixture_name('pol ' . $suffix));
$pol_oca->set('oca_is_test', true);
$pol_oca->store_credential('harness-pol-token');
$pol_oca->save();
$pol_oca->load();
harness_register_row('oca_operator_cloud_accounts', 'oca_operator_cloud_account_id', $pol_oca->key);
// Each case's server needs an address no provision holds: adoption refuses one
// that is held, and a random draw could repeat the other case's or meet a row
// another suite made (a db --changed gate, 2026-10-30).
$pol_used = array();
foreach (array('enabled' => 'enabled', 'absent' => 'unknown') as $case => $expect) {
	do {
		$v4 = '192.0.2.' . random_int(100, 250);
	} while (in_array($v4, $pol_used, true) || CustomerCloudProvision::for_machine_address($v4));
	$pol_used[] = $v4;
	$an = new ManagedNode(NULL);
	$an->set('mgn_name', harness_fixture_name('adopt ' . $case . ' ' . $suffix));
	$an->set('mgn_slug', 'harnesstest-ol-adopt-' . $case . '-' . $suffix);
	$an->set('mgn_host', $v4);
	$an->set('mgn_site_url', 'https://ol-adopt-' . $case . '-' . $suffix . '.example.invalid');
	$an->set('mgn_ssh_user', 'root');
	$an->set('mgn_enabled', true);
	$an->save();
	$an->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $an->key);
	$server = array('id' => '8803' . random_int(10, 99), 'label' => 'pol-adopt', 'region' => 'us-east', 'status' => 'running',
		'ipv4_public' => array($v4), 'ipv6' => '', 'created' => '2026-01-01 00:00:00', 'tags' => array());
	if ($case === 'enabled') {
		$server['disk_encryption'] = 'enabled';
	}
	try {
		$adopted = CloudServerAdoption::adopt($an, (int)$adopter->key, '', array('oca:' . (int)$pol_oca->key => new PolAdoptionAccount(array($server))), $no_dns);
		harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $adopted->key);
		check($adopted->get('cvp_provider_disk_encryption') === $expect && !$adopted->get('cvp_data_root_encrypted'),
			'listed ' . ($case === 'enabled' ? 'with the layer on: recorded enabled' : 'with no answer: recorded unknown')
			. ', and not encrypted by us', var_export($adopted->get('cvp_provider_disk_encryption'), true));
	} catch (Exception $e) {
		check(false, 'adoption (' . $case . ')', $e->getMessage());
	}
}

// ---------------------------------------------------------------------------
section('Nothing is marked encrypted while data_root_encryption_offered is off');

harness_set_setting_mem('data_root_encryption_offered', '0');
check(!CustomerCloudProvision::data_root_encryption_offered(), 'off: not offered');
check(!CustomerCloudProvision::born_encrypted_by_default('operator'), 'off: a server in our account is not born encrypted');
// A site whose recovery key is proven, with its public half on record, and one without.
$e1_keyed = new ManagedNode(NULL);
$e1_keyed->set('mgn_backup_recovery_public_key', base64_encode(str_repeat("\x07", 32)));
$e1_bare = new ManagedNode(NULL);
check(!SiteCopyRunner::copy_encryption($e1_keyed, 'operator')['ours'] && !SiteCopyRunner::copy_encryption($e1_keyed, 'customer')['ours'],
	'off: a copy is not born encrypted by us, in any account');

harness_set_setting_mem('data_root_encryption_offered', '1');
check(CustomerCloudProvision::born_encrypted_by_default('operator'), 'on: a server in our account is born encrypted');
check(!CustomerCloudProvision::born_encrypted_by_default('customer'), 'on: a server in a customer\'s account is born unencrypted (self-hosted)');
$e1 = SiteCopyRunner::copy_encryption($e1_bare, 'operator');
check($e1['ours'] && $e1['recipient'] === '' && strpos($e1['says'], 'one layer') !== false,
	'on: a copy into one of our accounts is born with ours, sealed to this management node\'s key: decided, never ticked');
$e1 = SiteCopyRunner::copy_encryption($e1_keyed, 'customer');
check($e1['ours'] && $e1['recipient'] === base64_encode(str_repeat("\x07", 32)),
	'on: into its owner\'s account, a site with a proven key is born with ours, sealed to that key (E1, D2)');
$e1 = SiteCopyRunner::copy_encryption($e1_bare, 'customer');
check(!$e1['ours'] && strpos($e1['says'], 'Prove') !== false,
	'on: into its owner\'s account without a proven key: the provider\'s default, and the tab says how to get ours');
harness_set_setting_mem('data_root_encryption_offered', '0');

// Each creating path takes its answer from the one rule above. The order path
// through a paid activation is proven in managed_site_purchase; the others
// need a real account or the getjoinery API, so this guards that each still
// asks the rule rather than deciding for itself.
foreach (array(
	'plugins/server_manager/includes/provisioning/PollHostingOrders.php' => 'born_encrypted_by_default(',
	'plugins/server_manager/includes/fulfillment_providers/CustomerCloudFulfillment.php' => 'born_encrypted_by_default(',
	'plugins/server_manager/views/admin/install_node_form.php' => 'born_encrypted_by_default(',
	'plugins/server_manager/includes/SiteCopyRunner.php' => 'self::copy_encryption(',
) as $file => $call) {
	$src = (string)file_get_contents(PathHelper::getIncludePath($file));
	check(strpos($src, $call) !== false && strpos($src, "'cvp_data_root_encrypted', true") !== false,
		basename($file) . ' marks a provision encrypted only through the rule');
}

// ---------------------------------------------------------------------------
section('The node page says it in one line');

$line = function (bool $encrypted, ?string $layer) {
	$p = new CustomerCloudProvision(NULL);
	$p->set('cvp_data_root_encrypted', $encrypted);
	$p->set('cvp_provider_disk_encryption', $layer);
	return $p->data_root_line();
};
check($line(true, 'disabled') === "Data root: encrypted by us · provider's disk encryption: off", 'encrypted, provider off', $line(true, 'disabled'));
check($line(true, 'unknown') === "Data root: encrypted by us · provider's disk encryption: unknown", 'encrypted, provider unknown');
check($line(false, 'enabled') === "Data root: not encrypted by us · provider's disk encryption: on", 'an adopted server, provider on');
check($line(false, null) === '', 'a provision that was never asked says nothing');
$now = function (bool $born_encrypted, $reported, ?string $provider) {
	$p = new CustomerCloudProvision(NULL);
	$p->set('cvp_data_root_encrypted', $born_encrypted);
	$p->set('cvp_provider_disk_encryption', 'enabled');
	return $p->data_root_line($reported, $provider);
};
check($now(false, array('backing' => 'luks-device'), 'enabled') === "Data root: encrypted by us · provider's disk encryption: on",
	'a server recorded as born plain that reports an encrypted data root: as it reports now, the line agreeing with its Layers (B44)', $now(false, array('backing' => 'luks-device'), 'enabled'));
check($now(true, 'none', 'disabled') === "Data root: not encrypted by us · provider's disk encryption: off",
	'one born encrypted and decrypted since: not encrypted, and the provider\'s layer as the page reads it');
check($now(true, null, null) === "Data root: encrypted by us · provider's disk encryption: on",
	'no report yet: as it was born');

harness_finish();
