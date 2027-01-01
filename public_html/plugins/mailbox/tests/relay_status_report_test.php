<?php
/** @joinery-test
 * name: relay_status_report
 * tier: test-db
 * env: dev-only
 * needs: []
 */
/**
 * RelayStatusReport, what the relay_status observe word (agent 1.101.0)
 * carries: this site's view of its relay from the relay record, never an
 * address, a name, a key or the relay's free text, and nothing written. The
 * script that prints it (maintenance_scripts/sysadmin_tools/relay_status.php)
 * prints one JSON object and refuses arguments.
 *
 * Run: php tests/run.php test-db --filter=relay_status_report
 *
 * RelayMapSync::outcomeCode() turns a push's result into the fixed code it
 * records, and never keeps the relay's own words.
 *
 * @version 1.1 - the last map push attempt
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php'); // harness_page_view()
harness_boot();
harness_test_mode();

section('No relay');
$before = MailboxRelay::active();
if ($before !== null) {
	harness_skip('a relay row is already active in this database');
	harness_finish();
}
$none = RelayStatusReport::status();
check($none['relay'] === 'none' && isset($none['inbound']['last_day']) && !isset($none['version']),
	'no enabled relay: says so, with the mail counts', json_encode($none));

section('A relay on 3.16, after its transport key moved');
$new = (new SealedBox())->generateKeypair();
$relay = new MailboxRelay(NULL);
$relay->set('mrl_name', 'harnesstest relay1.secret-name.example');
$relay->set('mrl_is_enabled', true);
$relay->set('mrl_cloud_instance_id', '12345');
$relay->set('mrl_last_health_json', json_encode(array('state' => 'ok', 'reason' => '', 'detail' => 'answered from mx.secret-name.example',
	'provisioned' => '3.16', 'queue' => 2, 'sole' => true)));
$relay->set('mrl_last_health_time', '2026-11-01 13:50:02.123456');
$relay->set('mrl_transport_public_key', $new['public']);
$relay->set('mrl_transport_secret_sealed', 'sealed-current-secret-text');
$relay->set('mrl_transport_key_generation', 2);
$relay->set('mrl_map_version', 41);
$relay->set('mrl_last_push_time', '2026-11-01 13:51:00');
$relay->set('mrl_last_pull_time', '2026-11-01 13:54:00');
$relay->set('mrl_last_pull_drained_time', '2026-11-01 13:54:00');
$relay->set('mrl_last_pull_held', 1);
$relay->set('mrl_last_push_attempt_time', '2026-11-01 16:25:00');
$relay->set('mrl_last_push_result', 'skipped');
$relay->set('mrl_last_push_reason', 'unchanged');
$relay->save();
harness_register_row('mrl_mailbox_relays', 'mrl_mailbox_relay_id', intval($relay->key));

$waits = new RelayWaiting(NULL);
foreach (array('mrl_mailbox_relay_id' => intval($relay->key), 'spool_id' => '1700000000-secret-name', 'kind' => 'seal', 'why' => RelayWaiting::WHY_MAIL,
	'reason' => 'sealed-by secret-name') as $column => $value) { $waits->set('mrw_' . $column, $value); }
$waits->save();
harness_defer(function () use ($waits) { RelayWaiting::forget(array($waits->key)); });

$snapshot = function () use ($relay) {
	$row = DbConnector::get_instance()->get_db_link()
		->query('SELECT * FROM mrl_mailbox_relays WHERE mrl_mailbox_relay_id = ' . intval($relay->key))->fetch(PDO::FETCH_ASSOC);
	unset($row['mrl_update_time']);
	return $row;
};
$row_before = $snapshot();
$r = RelayStatusReport::status();
$json = json_encode($r);

check($r['relay'] === 'active' && $r['relay_id'] === intval($relay->key) && $r['route'] === 'cloud', 'the active relay, by id and route', $json);
check($r['version']['running'] === '3.16' && $r['version']['seals_post_quantum'] === true, 'its version, and that it takes X-Wing keys');
check($r['health']['state'] === 'ok' && $r['health']['queue'] === 2 && $r['health']['sole_tenant'] === true
	&& $r['health']['checked_time'] === '2026-11-01 13:50:02', 'its last health answer, the time to the second');
check($r['transport_key'] === array('kind' => 'xwing', 'generation' => 2),
	'the transport key\'s kind and generation', $json);
check($r['map']['version'] === 41 && $r['map']['last_push_time'] === '2026-11-01 13:51:00'
	&& $r['pickup']['held'] === 1 && $r['pickup']['last_drained_time'] === '2026-11-01 13:54:00', 'the map push and pickup');
check($r['pickup']['waiting'] === array('site' => 0, 'name' => 0, 'mail' => 1, 'direct' => 0, 'aside' => 0), 'what waits, by reason, as numbers', $json);
check($r['map']['last_attempt_time'] === '2026-11-01 16:25:00' && $r['map']['last_attempt_result'] === 'skipped'
	&& $r['map']['last_attempt_reason'] === 'unchanged', 'the last map check: when, its result and its reason code', $json);
check(strpos($json, 'secret-name') === false && strpos($json, 'sealed-') === false && strpos($json, substr($new['public'], 0, 24)) === false,
	'no name, host, key or sealed secret in it', $json);
check($snapshot() === $row_before, 'reading it wrote nothing to the relay row');

$relay->set('mrl_last_health_json', json_encode(array('state' => 'ok', 'provisioned' => '3.15')));
$relay->save();
$r = RelayStatusReport::status();
check($r['version']['seals_post_quantum'] === false, 'a 3.15 relay takes no X-Wing keys');

section('The script');
$script = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/relay_status.php';
$out = array();
exec('php ' . escapeshellarg($script) . ' --anything 2>&1', $out, $rc);
check($rc === 2, 'an argument is refused', implode("\n", $out));
$out = array();
exec('php ' . escapeshellarg($script) . ' 2>/dev/null', $out, $rc);
$d = json_decode(implode("\n", $out), true);
check($rc === 0 && count($out) === 1 && is_array($d) && ($d['mailbox'] ?? '') === 'active' && isset($d['relay']),
	'one JSON line, the mailbox active, the relay field present', implode("\n", $out));

section('A push outcome becomes a fixed code');
check(RelayMapSync::outcomeCode(array('status' => 'skipped', 'message' => 'map unchanged')) === 'unchanged', 'unchanged');
check(RelayMapSync::outcomeCode(array('status' => 'success', 'message' => 'map v34 pushed')) === 'pushed', 'pushed');
check(RelayMapSync::outcomeCode(array('status' => 'error', 'message' => 'merge rejected the fragment: key for jeremy@secret.example too long')) === 'rejected',
	'a refusal is its code; the relay\'s words (an address) are not kept');
check(RelayMapSync::outcomeCode(array('status' => 'error', 'message' => 'fragment push failed (timeout): x')) === 'unreachable', 'unreachable');
check(RelayMapSync::outcomeCode(array('status' => 'error', 'message' => 'something new')) === 'other', 'anything else is other');

section('Every push attempt is recorded on the relay row');
$res = RelayMapSync::push(new MailboxRelay(intval($relay->key), TRUE));
$after = new MailboxRelay(intval($relay->key), TRUE);
check($res['status'] === 'error' && (string)$after->get('mrl_last_push_result') === 'error'
	&& (string)$after->get('mrl_last_push_reason') === 'no_identity'
	&& (string)$after->get('mrl_last_push_attempt_time') !== '2026-11-01 16:25:00',
	'a relay with no identity pin: the attempt, its error and its code are recorded', json_encode($res));

section('A map sent while a page is being viewed (the Mail Apps page settles its switch)');
class PushedRelayClient extends RelayClient {
	public static $puts = 0;
	public function putFragment(string $fragment_json): array {
		self::$puts++;
		return array('status' => 'ok', 'merge' => array('status' => 'ok', 'installed' => true,
			'fragment_version' => (int)json_decode($fragment_json, true)['version']));
	}
}
class PushedRelay extends MailboxRelay {
	public function client(): RelayClient { return (new ReflectionClass('PushedRelayClient'))->newInstanceWithoutConstructor(); }
}
$relay->load();
$relay->set('mrl_public_ip', '192.0.2.40');
$relay->set('mrl_identity_fingerprint', str_repeat('a', 43));
$relay->save();
$res = harness_page_view(function () use ($relay) { return RelayMapSync::push(new PushedRelay(intval($relay->key), TRUE)); });
$after = new MailboxRelay(intval($relay->key), TRUE);
check(PushedRelayClient::$puts === 1 && $res['status'] === 'success' && (int)$after->get('mrl_map_version') === 42,
	'the relay is sent the map, and the site keeps that it was', json_encode($res) . ' version ' . $after->get('mrl_map_version'));
check((string)$after->get('mrl_last_push_reason') === 'pushed', 'and how the sending went', (string)$after->get('mrl_last_push_reason'));

harness_finish();
