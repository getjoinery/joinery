<?php
/** @joinery-test
 * name: node_key_address
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Where a stored key is sent: a node's API key, and the key pair of the mail
 * relay service and of Joinery's services.
 *
 *  - over https, or to this machine itself; nowhere else, so nobody on the way
 *    reads it
 *  - while a node has a key, the host of its address and the switch that skips
 *    the certificate check change only at the level that may set the key
 *
 * Run: php tests/run.php db --filter=node_key_address
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$secret = 'secret_madeup' . bin2hex(random_bytes(6));
$make = function (string $url, bool $keyed = true) use ($secret): ManagedNode {
	$node = new ManagedNode(NULL);
	$node->set('mgn_name', harness_fixture_name('key address ' . bin2hex(random_bytes(3))));
	$node->set('mgn_slug', 'harnesstest-key-address-' . bin2hex(random_bytes(3)));
	$node->set('mgn_host', '192.0.2.46');
	$node->set('mgn_site_url', $url);
	if ($keyed) {
		$node->set('mgn_api_public_key', 'public_madeup');
		$node->set_api_secret_key($secret);
	}
	return $node;
};

section('A node\'s key does not travel over http');
// A listener on this machine at an address that is not the loopback: it never
// answers, and what it was sent is read once the caller has given up.
$own = array_values(array_filter(IpAddress::ofThisMachine(), function ($ip) { return IpAddress::family($ip) === 4 && strpos($ip, '127.') !== 0; }));
if (!$own) {
	harness_skip('this machine has no address beside its loopback');
} else {
	foreach (array('fetch_status_via_api', 'probe_api_health') as $call) {
		$listener = stream_socket_server('tcp://' . $own[0] . ':0');
		$port = (int)substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
		$answer = JobCommandBuilder::$call($make('http://' . $own[0] . ':' . $port), 1);
		$heard = '';
		if ($caller = @stream_socket_accept($listener, 0)) {
			stream_set_blocking($caller, false);
			$heard = (string)stream_get_contents($caller);
		}
		check(strpos($heard, $secret) === false, "$call() sends nothing", str_replace($secret, 'THE SECRET', $heard));
		check($answer['ok'] === false && $answer['reason'] === 'config' && strpos((string)$answer['message'], 'https://') !== false,
			'and says the address must be https, which an uptime check skips', json_encode($answer));
		fclose($listener);
	}
}
check(!JobCommandBuilder::has_api_creds($make('http://site.example.com')), 'a node on http counts as one without a usable key');
check(JobCommandBuilder::has_api_creds($make('https://site.example.com')), 'one on https has it');

section('Nor does a service\'s');
class NodeKeyServiceClient extends ServiceClient {
	public $sent = array();
	public $url = '';
	public function __construct() { parent::__construct('services_url', 'services_api_public_key', 'services_api_secret_key', 'server_manager'); }
	public function configured(): bool { return true; }
	public function serviceUrl(): string { return $this->url; }
	protected function transport(string $url, array $headers, string $body): array {
		$this->sent[] = $url;
		return array('body' => '{"data":{}}', 'http' => 200, 'error' => '');
	}
}
$client = new NodeKeyServiceClient();
foreach (array('http://getjoinery.example' => false, 'http://127.0.0.1.example.com' => false, 'http://localhost@evil.example' => false,
		'getjoinery.example' => false, 'https://getjoinery.example' => true, 'http://127.0.0.1:8099' => true, 'http://[::1]:8099' => true) as $url => $goes) {
	$client->url = $url;
	$client->sent = array();
	$told = '';
	try { $client->call('services_status', array()); } catch (ServiceClientException $e) { $told = $e->getMessage(); }
	check((count($client->sent) === 1) === $goes && ($goes || strpos($told, 'https://') !== false), $url . ($goes ? ' is called' : ' is not called'), $told);
}
foreach (array('settings.json' => 'services_url', 'plugins/mailbox/plugin.json' => 'mailbox_fleet_service_url') as $file => $name) {
	$rule = '';
	foreach (json_decode((string)file_get_contents(PathHelper::getIncludePath($file)), true)['settings'] as $setting) {
		if ($setting['name'] === $name) $rule = (string)($setting['validation']['pattern'] ?? '');
	}
	check($rule !== '' && preg_match($rule, 'https://getjoinery.com') === 1 && preg_match($rule, 'http://getjoinery.com') === 0, "$name takes an https address only", $rule);
}

section('Who may move the address of a node with a key');
$save_as = function (int $level, ManagedNode $node, array $values): string {
	$row = new ManagedNode((int)$node->key, TRUE);
	foreach ($values as $column => $value) $row->set($column, $value);
	try {
		$row->authenticate_write(array('current_user_id' => 0, 'current_user_permission' => $level));
		$row->authenticate_columns(array('current_user_id' => 0, 'current_user_permission' => $level));
		return '';
	} catch (SystemAuthenticationError $e) { return $e->getMessage(); }
};
$keyed = $make('https://site.example.com');
$keyed->save();
harness_register_model('ManagedNode', (int)$keyed->key);
$bare = $make('https://bare.example.com', false);
$bare->save();
harness_register_model('ManagedNode', (int)$bare->key);
$told = $save_as(8, $keyed, array('mgn_site_url' => 'https://evil.example'));
check(strpos($told, 'has an API key') !== false && strpos($told, 'level 10') !== false, 'a level 8 is refused, and told why', $told);
check($save_as(8, $keyed, array('mgn_site_url' => 'https://site.example.com:8443')) !== '', 'another port of the host too');
check($save_as(8, $keyed, array('mgn_site_url' => 'https://evil.example\\@site.example.com')) !== '', 'and an address two readers take for different hosts');
check($save_as(8, $keyed, array('mgn_tls_insecure' => true)) !== '', 'and switching the certificate check off');
check($save_as(8, $keyed, array('mgn_site_url' => 'https://SITE.example.com/', 'mgn_notes' => 'x')) === '', 'the same host is no change, and the rest of the form saves');
check($save_as(10, $keyed, array('mgn_site_url' => 'https://new.example.com')) === '', 'a level 10 may');
check($save_as(8, $bare, array('mgn_site_url' => 'https://new.example.com')) === '', 'and so may a level 8 where no key is stored');

section('Whichever way a web request writes it');
// A caller outside /tests/, which the write check does not ask about.
$dir = sys_get_temp_dir() . '/nka_' . getmypid();
mkdir($dir, 0700);
file_put_contents("$dir/w.php", '<?php return array("save" => function ($id, $c) { $n = new ManagedNode($id, TRUE); foreach ($c as $k => $v) $n->set($k, $v); $n->save(); },
	"updateColumns" => function ($id, $c) { ManagedNode::updateColumns($id, $c); });');
$ways = require "$dir/w.php";
unlink("$dir/w.php");
rmdir($dir);
$admin = make_user('nkaadmin', 8);
$as_web = function (int $level, callable $write, array $values) use ($admin, $keyed): string {
	$_SESSION = array('usr_user_id' => (int)$admin->key, 'loggedin' => true, 'permission' => $level);
	$sapi = Access::$sapi;
	$method = $_SERVER['REQUEST_METHOD'] ?? null;
	Access::$sapi = 'fpm-fcgi';
	$_SERVER['REQUEST_METHOD'] = 'POST';
	try { $write((int)$keyed->key, $values); return ''; } catch (Throwable $e) { return $e->getMessage(); }
	finally {
		Access::$sapi = $sapi;
		if ($method === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $method;
		$_SESSION = array();
	}
};
$address = function () use ($keyed): string { return (string)(new ManagedNode((int)$keyed->key, TRUE))->get('mgn_site_url'); };
foreach ($ways as $way => $write) {
	$told = $as_web(8, $write, array('mgn_site_url' => 'https://evil.example'));
	check(strpos($told, 'has an API key') !== false && $address() === 'https://site.example.com', "$way by a level 8 is refused, and the address is as it was", $told . ' ' . $address());
	check($as_web(8, $write, array('mgn_notes' => 'by ' . $way)) === '', "$way of something else goes through");
}
check($as_web(10, $ways['updateColumns'], array('mgn_site_url' => 'https://ten.example.com')) === '' && $address() === 'https://ten.example.com', 'a level 10 may');
harness_finish();
