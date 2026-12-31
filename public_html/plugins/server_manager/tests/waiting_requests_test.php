<?php
/** @joinery-test
 * name: waiting_requests
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/server_manager/includes/WaitingRequests.php, public_html/plugins/server_manager/includes/AgentChannelEndpoint.php, public_html/plugins/server_manager/includes/EscrowEndpoint.php, public_html/plugins/server_manager/data/agent_join_requests_class.php, public_html/plugins/server_manager/data/data_root_escrows_class.php]
 */
/**
 * Two doors here open to anybody: a server asking to be managed (join) and one
 * asking this management node to keep its disk key (escrow enrolment). Nobody
 * can shut either on everybody else.
 *
 *  - One network may have five requests waiting; its IPv6 addresses count as one
 *    network. Another network, and a machine this management node set up or has a
 *    host record of, still get in, over IPv4 and IPv6.
 *  - A host's own sites all ask from its one address: they get in, up to 20.
 *  - All strangers together have a hundred, which the known machines are outside.
 *  - Asking again with an old key needs room as a new request does, and is counted
 *    where it was asked from; and so does moving to another network.
 *  - A server that already waits is answered as before.
 *  - Where a request came from is the address this management node can vouch for: a
 *    client header counts only from a verified Cloudflare edge.
 *
 * Everything is in one transaction on the test database, taken back at the end.
 *
 * Run: php plugins/server_manager/tests/waiting_requests_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

/** What the endpoint answered, which in the API ends the request. */
class WrtAnswer extends Exception {
	public $status;
	public $data;
	public function __construct($message, $status, $data = null) { parent::__construct($message); $this->status = $status; $this->data = $data; }
}
function api_error($message, $error_type = 'TransactionError', $status_code = 400, $data = array()) { throw new WrtAnswer($message, $status_code); }
function api_success($data, $message = '', $status_code = 200, $extra = array()) { throw new WrtAnswer('ok', $status_code, $data); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
$was = $_SERVER['REMOTE_ADDR'] ?? null;
$db = DbConnector::get_instance()->get_db_link();

/** A server asks to join from $ip: [status, what it is told, its key]. */
$join = function (string $ip, ?string $key = null, string $name = 'wrt'): array {
	$_SERVER['REMOTE_ADDR'] = $ip;
	$key = $key ?? base64_encode(random_bytes(32));
	try { (new ReflectionMethod('AgentChannelEndpoint', 'handle_join'))->invoke(null, array('claimed_name' => $name, 'agent_public_key' => $key)); }
	catch (WrtAnswer $e) { return array($e->status, $e->status === 200 ? (string)$e->data['status'] : $e->getMessage(), $key); }
	return array(0, 'no answer', $key);
};
/** How many of $count joins from $ip get in. */
$joins = function (int $count, string $ip) use ($join): int {
	$in = 0;
	for ($i = 0; $i < $count; $i++) { $in += $join($ip)[0] === 200 ? 1 : 0; }
	return $in;
};
$age = function (array $keys): void {
	foreach ($keys as $key) {
		AgentJoinRequest::updateColumns((int)AgentJoinRequest::find_by_public_key($key)->key, array('ajr_create_time' => gmdate('Y-m-d H:i:s', time() - 3700)));
	}
};
$clear = function () use ($db): void { $db->exec('DELETE FROM ajr_agent_join_requests'); };
$provision = function (string $slug, string $v4, string $v6): void {
	$p = new CustomerCloudProvision(NULL);
	foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => $slug . '.example.com', 'cvp_slug' => $slug, 'cvp_sitename' => $slug, 'cvp_buyer_email' => $slug . '@example.com',
		'cvp_status' => 'done', 'cvp_hosting_mode' => 'operator', 'cvp_instance_id' => (string)random_int(1000000, 9999999), 'cvp_instance_ip' => $v4, 'cvp_instance_ipv6' => $v6) as $k => $v) { $p->set($k, $v); }
	$p->save();
};

$db->beginTransaction();
try {
	$clear();
	$db->exec('DELETE FROM dre_data_root_escrows');
	$provision('wrtpaid', '203.0.113.90', '2600:3c03::f03c:95ff:fe00:90');
	$host = new ManagedHost(NULL);
	foreach (array('mgh_name' => 'wrt host', 'mgh_slug' => 'wrt-host', 'mgh_host' => '203.0.113.91') as $k => $v) { $host->set($k, $v); }
	$host->save();

	section('One stranger does not shut the door');
	check($joins(20, '198.51.100.9') === 5, 'one address has five requests waiting, however many it sends');
	list($status, $told) = $join('198.51.100.9');
	check($status === 429 && $told === 'This management node has too many requests waiting. Your server asks again by itself.', 'and is told so in words for the server\'s owner', $status . ' ' . $told);
	check($join('198.51.100.10')[0] === 200, 'another address gets in');
	check($join('203.0.113.90')[0] === 200, 'so does the machine of a paid order');
	$in = 0;
	for ($i = 1; $i <= 8; $i++) { $in += $join('2600:3c03::f03c:95ff:fe00:' . $i)[0] === 200 ? 1 : 0; }
	check($in === 5, 'the addresses of one IPv6 network count together', (string)$in);
	check($join('2600:3c03::f03c:95ff:fe00:90')[0] === 200, 'and a paid order\'s machine whose provider put it in that network gets in over IPv6');

	section('A host\'s sites ask from one address');
	check($joins(8, '203.0.113.91') === 8, 'eight get in');
	check($joins(20, '203.0.113.91') === 12, 'and twenty in all');

	section('Asking again after an hour');
	$clear();
	$first = array();
	for ($i = 0; $i < 5; $i++) { $first[] = $join('198.51.100.9')[2]; }
	check($join('198.51.100.9', $first[0]) === array(200, 'pending', $first[0]), 'a server that waits is answered as before, though its network is full');
	$age($first);
	check($join('198.51.100.9', $first[0])[1] === 'pending', 'one that ran out is renewed where there is room');
	check($joins(5, '198.51.100.9') === 4, 'four more get in beside it');
	list($status, $told) = $join('198.51.100.9', $first[1]);
	check($status === 429 && strpos($told, 'too many requests') !== false, 'an old key gets no place past the limit', $status . ' ' . $told);
	check($join('198.51.100.11', $first[2])[1] === 'pending'
		&& (string)AgentJoinRequest::find_by_public_key($first[2])->get('ajr_source_ip') === '198.51.100.11', 'asked again from elsewhere, it is recorded as from there, and counted there');

	section('Where it came from');
	$clear();
	$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.44';
	$at = array();
	foreach (array('104.16.1.1', '198.51.100.9') as $peer) { $at[] = (string)AgentJoinRequest::find_by_public_key($join($peer)[2])->get('ajr_source_ip'); }
	unset($_SERVER['HTTP_CF_CONNECTING_IP']);
	check($at === array('192.0.2.44', '198.51.100.9'), 'what the header says from a Cloudflare edge, and the sender itself from anywhere else', implode(' ', $at));

	section('All strangers together');
	$clear();
	$in = 0;
	for ($i = 1; $i <= 30; $i++) { $in += $joins(4, '192.0.2.' . $i); }
	check($in === 100, 'a hundred wait, from thirty networks', (string)$in);
	check($join('198.51.100.77')[0] === 429, 'the next stranger waits outside');
	check($join('203.0.113.90')[0] === 200 && $join('203.0.113.91')[0] === 200, 'a paid order\'s machine and a host on record get in');
	// Rows made in the same second come in any order, so a stranger's is picked by its address.
	$strangers = array_values(array_filter(AgentJoinRequest::pending(), function ($r) { return strpos((string)$r->get('ajr_source_ip'), '192.0.2.') === 0; }));
	$age(array((string)$strangers[0]->get('ajr_public_key')));
	check($join('198.51.100.77')[0] === 200, 'and a stranger, once one of the hundred has run out: the known machines take none of it');

	section('Asking this management node to keep a disk\'s key');
	harness_set_setting_mem('data_root_encryption_offered', '1');
	$machine = function (): array {
		$pair = sodium_crypto_sign_keypair();
		return array(base64_encode(sodium_crypto_sign_publickey($pair)), sodium_crypto_sign_secretkey($pair));
	};
	$enrol = function (string $ip, array $m): string {
		$raw = json_encode(array('action' => 'enrol', 'report_key' => base64_encode(random_bytes(32)), 'hostname' => 'wrt', 'addresses' => array($ip)));
		$ts = (string)time();
		$nonce = base64_encode(random_bytes(16));
		$headers = array('Identity' => $m[0], 'Timestamp' => $ts, 'Nonce' => $nonce,
			'Signature' => base64_encode(sodium_crypto_sign_detached(EscrowEndpoint::signing_message('enrol', $m[0], $ts, $nonce, hash('sha256', $raw)), $m[1])));
		$answer = EscrowEndpoint::handle('enrol', $raw, $headers, $ip, 'wrt.example.com');
		return (string)($answer['data']['status'] ?? $answer['code']);
	};
	$waiting = array();
	$said = array();
	for ($i = 0; $i < 8; $i++) { $m = $machine(); $said[] = $answer = $enrol('198.51.100.9', $m); if ($answer === 'pending') { $waiting[] = $m; } }
	check(array_count_values($said) === array('pending' => 5, '429' => 3), 'one network has five waiting here too', implode(' ', $said));
	check($enrol('198.51.100.9', $waiting[0]) === 'pending', 'a machine that waits is answered as before');
	check($enrol('198.51.100.10', $machine()) === 'pending' && $enrol('203.0.113.90', $machine()) === 'pending', 'another network and a paid order\'s machine get in');
	for ($i = 0; $i < 5; $i++) { $enrol('192.0.2.200', $machine()); }
	check($enrol('192.0.2.200', $waiting[1]) === '429', 'one that waits does not make room by asking from a network that is full');
	check($enrol('192.0.2.201', $waiting[1]) === 'pending', 'and may ask from one that is not');
} finally {
	if ($db->inTransaction()) { $db->rollBack(); }
	if ($was === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $was; }
}

harness_finish();
