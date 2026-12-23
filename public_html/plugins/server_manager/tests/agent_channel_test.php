<?php
/** @joinery-test
 * name: agent_channel
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The agent channel — the plane's half of the vocabulary transport
 * (specs/agent_on_node_architecture.md §3.1, §3.5.8, component D).
 *
 * What is worth testing hard here is not that a job reaches a node. It is the
 * set of properties the migration is FOR:
 *
 *   - the plane stores a verifier and never a credential;
 *   - a job carries a NAME, never an instruction the plane composed;
 *   - a job an agent would refuse for size fails when it is BUILT, loudly;
 *   - a claim that never comes back fails as lost, is never run twice, and a
 *     late result still lands on it;
 *   - the two size caps stay two;
 *   - and the canonical signed message is byte-identical to the one the Go
 *     agent builds, because a silent drift there locks the whole fleet out.
 *
 * The node-side half — vocabulary, class policy, the refusal to run anything
 * unverified — is tested in the agent's own suite (joinery-agent/primitives),
 * where the enforcement actually lives. Testing it from here would only prove
 * the plane's opinion of it, which is precisely the thing that is not trusted.
 *
 * Throwaway node and job rows are permanently removed in cleanup.
 *
 * Run: php plugins/server_manager/tests/agent_channel_test.php
 *
 * @version 1.14 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.13 - a step list is refused by createFromBuild; the sweep's step-list case is a row an earlier release filed
 * @version 1.12 - no setAccessible() (a no-op since PHP 8.1, deprecated in 8.5, where it crashed the test before its cleanup and left its nodes behind)
 * @version 1.11 - a claim's root_access is a closed set, and mgn_agent_root_access moves with the machine (beta_break_glass_root_access 5.1)
 * @version 1.10 - host addresses are drawn from those no live node, placement record or provision has, so a
 *                 run never links its node to another fixture's placement record
 * @version 1.9 - a claim's update_state and update_offered are closed sets (release_transparency O7)
 * @version 1.8 - a join carries the site's web root: the spec takes it, and a node made from a join that
 *                names one hosts a site; a malformed one is dropped and the join still stands
 * @version 1.7 - a result is folded as it arrives through record_result, failed and refused as much as
 *                completed, and no terminal control code survives into any field the card reads
 * @version 1.7 - a goodbye records that the agent left and, after a move this plane asked for, where to;
 *                such a node is out of backups, patch runs and deploy-all, and a new pairing clears it
 * @version 1.6 - the claim's closed field set gains cases (an object keyed by source); a list, and a
 *                field that would close a case from the plane's side, are refused
 * @version 1.5 - a join with no node record is approved by making the record from the request
 *                (AgentChannelEndpoint::adoptJoin), and a join from this machine's own address is the plane
 *                joining itself: named for the site, carrying the site URL, host and web root
 * @version 1.4 - a join records the address the plane can vouch for (the Cloudflare header only from
 *                a verified edge), pinned here because approval compares it to the provider's record
 * @version 1.3 - either side can end the pairing: forgetAgent() is the one convergence point for
 *                the plane-side Disconnect and the node-initiated leave
 * @version 1.2 - connected = routed: the per-node cutover flag is gone (hard cutover, owner-set)
 * @version 1.1 - enrollment is the node-initiated join (Phase 1.5, A6): the fingerprint contract
 *                is pinned against the agent's join_test.go, approval-binds-the-key is exercised,
 *                and the pairing-token checks are gone with the token
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();

/** A throwaway node, permanently removed at the end. */
function agent_channel_node($slug) {
	$node = new ManagedNode(NULL);
	$node->set('mgn_name', harness_fixture_name('agent channel ' . $slug));
	$node->set('mgn_slug', $slug);
	$node->set('mgn_host', '127.0.0.1');
	$node->set('mgn_uptime_enabled', false);
	$node->save();
	return $node;
}

/**
 * A documentation-range IPv4 nothing on this plane has. Other suites leave
 * placement records at random addresses in the same range, and a host join at
 * one of those links to it, not to the record this test made.
 */
function agent_channel_free_v4() {
	$db = DbConnector::get_instance()->get_db_link();
	$taken = $db->prepare("SELECT 1 FROM mgh_managed_hosts WHERE mgh_host = :a AND mgh_delete_time IS NULL
		UNION ALL SELECT 1 FROM mgn_managed_nodes WHERE mgn_host = :a AND mgn_delete_time IS NULL
		UNION ALL SELECT 1 FROM cvp_customer_cloud_provisions WHERE cvp_instance_ip = :a LIMIT 1");
	for ($i = 0; $i < 100; $i++) {
		$addr = '198.51.100.' . random_int(10, 250);
		$taken->execute([':a' => $addr]);
		if ($taken->fetchColumn() === false) {
			return $addr;
		}
	}
	throw new Exception('No free address in 198.51.100.10-250: clean the placement records other suites left there.');
}

$made_nodes = [];
$made_join_requests = [];
$made_hosts = [];

// Anything a previous crashed run left behind. A test that cannot clean up
// after its own failure eventually stops being runnable.
$db->exec("DELETE FROM mgh_managed_hosts WHERE mgh_slug LIKE 'agtest-host-%'");
foreach ($db->query("SELECT mgn_managed_node_id FROM mgn_managed_nodes WHERE mgn_slug LIKE 'agtest-%'")->fetchAll(PDO::FETCH_COLUMN) as $stale_id) {
	$db->prepare('DELETE FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ?')->execute([$stale_id]);
	$db->prepare('DELETE FROM sps_storage_spaces WHERE sps_mgn_managed_node_id = ?')->execute([$stale_id]);
	$db->prepare('DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?')->execute([$stale_id]);
}
$db->exec("DELETE FROM ajr_agent_join_requests WHERE ajr_claimed_name LIKE 'agtest-%'");

$node = agent_channel_node('agtest-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $node->key;

// ---------------------------------------------------------------------------
section('Enrollment shares no secret (Phase 1.5, A6)');

// THE FINGERPRINT CONTRACT, pinned. The agent computes the same value in
// Fingerprint() and its suite pins this exact vector (join_test.go) — the two
// panels showing the same fingerprint for the same key is the entire security
// of the join, so a drift on either side must fail a suite before it strands
// an enrollment at mismatched fingerprints.
// Vector: the 32 bytes 0x00..0x1f → first 16 hex chars of their SHA-256.
$vector = '';
for ($i = 0; $i < 32; $i++) { $vector .= chr($i); }
check(AgentJoinRequest::fingerprint($vector) === '630dcd2966c43366',
	'The fingerprint contract is pinned identically to the agent (fix a drift, never the pin)',
	AgentJoinRequest::fingerprint($vector));
check(AgentJoinRequest::display_fingerprint('630dcd2966c43366') === '630d cd29 66c4 3366',
	'The display grouping is 4x4 — what a human actually compares');

// There is deliberately no column anywhere for a private key or a token: the
// join carries a public key, and approval binds it. Nothing stored on this
// side could enroll anyone.
check(!array_key_exists('mgn_agent_private_key', ManagedNode::$field_specifications),
	'There is no column on a node for an agent PRIVATE key — this side cannot hold one');
check(!array_key_exists('mgn_agent_pair_token_hash', ManagedNode::$field_specifications),
	'There is no pairing-token column — enrollment has no plane-held credential at all');

$keypair = sodium_crypto_sign_keypair();
$public  = sodium_crypto_sign_publickey($keypair);
$secret  = sodium_crypto_sign_secretkey($keypair);

// The join request row: what the endpoint stores while a human decides.
$jr = new AgentJoinRequest();
$jr->set('ajr_claimed_name', 'agtest-joiner');
$jr->set('ajr_public_key', base64_encode($public));
$jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($public));
$jr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$jr->save();
$made_join_requests[] = $jr->key;

check(AgentJoinRequest::find_by_public_key(base64_encode($public)) !== null,
	'A join request is found by its public key — the one thing only the asking agent plausibly knows in full');
check($jr->is_expired() === false, 'A fresh request is not expired');

$stale = new AgentJoinRequest($jr->key, TRUE);
$stale->set('ajr_create_time', gmdate('Y-m-d H:i:s', time() - AgentJoinRequest::TTL_SECONDS - 60));
$stale->save();
$stale->load();
check($stale->is_expired() === true,
	'A request outlives nobody: past the TTL it is expired, not approvable');
$stale->set('ajr_create_time', gmdate('Y-m-d H:i:s'));
$stale->save();

// A machine whose agent once said goodbye here, paired again: it is not moved away.
$node->set('mgn_agent_left_time', gmdate('Y-m-d H:i:s', time() - 86400));
$node->set('mgn_agent_left_to', 'https://elsewhere.example');
$node->save();

// Approval IS enrollment: the binding writes the public key onto the node and
// stamps when. This is the exact moment the trust decision lands.
AgentChannelEndpoint::approveJoin($jr, $node);
$node->load();
$jr->load();
check(empty($node->get('mgn_agent_left_time')) && empty($node->get('mgn_agent_left_to')) && $node->agent_moved_away() === null,
	'A new pairing clears a goodbye recorded before it');

check($node->get('mgn_agent_public_key') === base64_encode($public),
	'Approval binds the requesting key to the node');
check(!empty($node->get('mgn_agent_paired_time')),
	'Approval stamps when — an enrollment nobody expected is seen rather than silent');
check($jr->get('ajr_status') === AgentJoinRequest::STATUS_APPROVED
	&& (int)$jr->get('ajr_mgn_managed_node_id') === (int)$node->key,
	'The request records which node adopted it');

$stored = json_encode($node->export_as_array());
check(strpos($stored, base64_encode(sodium_crypto_sign_secretkey($keypair))) === false,
	'The private half appears nowhere on the stored node row');

// ---------------------------------------------------------------------------
section('A join records the client address the plane can vouch for');

// Approval compares the join's address with the provider's record of the
// provisioned instance (keyless_provisioning.md WP5), so the address must be
// one a direct-to-origin request cannot spoof with a header: the for-auth
// client-ip mode, which honours CF-Connecting-IP only from a verified edge.
$saved_server = $_SERVER;
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.5';
check(SessionControl::get_client_ip(true) === '203.0.113.7',
	'A client header from a peer that is not a Cloudflare edge is ignored');
$_SERVER['REMOTE_ADDR'] = '104.16.1.1';
check(SessionControl::get_client_ip(true) === '198.51.100.5',
	'From a verified Cloudflare edge the client header is the address');
$_SERVER = $saved_server;
$endpoint_src = file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/AgentChannelEndpoint.php'));
check(preg_match("/ajr_source_ip'.*get_client_ip\(true\)/", $endpoint_src) === 1,
	'The join endpoint records exactly that address');

// ---------------------------------------------------------------------------
section('The canonical signed message matches the agent byte for byte');

// This literal is pinned identically in the agent's remote_test.go
// (TestSigningMessageIsAFixedFieldList). If either side is edited alone, one of
// the two suites fails — which is the only warning anyone gets before a whole
// fleet stops being able to authenticate.
$canonical = "joinery-agent-v1\nPOST\n/api/v1/agent/claim\n42\n1756180000\nnonce==\nabc123";
$signature = sodium_crypto_sign_detached($canonical, $secret);
check(sodium_crypto_sign_verify_detached($signature, $canonical, $public),
	'A signature over the canonical message verifies with the stored public half');
check(!sodium_crypto_sign_verify_detached($signature, $canonical . 'x', $public),
	'A modified message does not verify');
check(substr_count($canonical, "\n") === 6,
	'The signed message is exactly seven newline-joined fields — nothing optional, nothing order-dependent');

// ---------------------------------------------------------------------------
section('A job carries a name, never an instruction');

$built = JobCommandBuilder::build_check_status_primitive($node);
check(($built['primitive'] ?? null) === 'check_status',
	'The primitive builder returns an operation NAME');
check(!isset($built['cmd']) && !isset($built['steps']),
	'The primitive builder composes no command and no shell steps');

$transports = JobCommandBuilder::transports_for('check_status');
check(in_array('primitive', $transports, true), 'check_status has a primitive transport');
check($transports[0] === 'primitive',
	'The primitive transport is preferred over api and ssh', implode(',', $transports));

check(JobCommandBuilder::has_agent_channel($node) === true,
	'A connected agent IS the cutover: its node routes to it with no further switch');

$unpaired = agent_channel_node('agtest-unpaired-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $unpaired->key;
$unpaired->set('mgn_agent_public_key', null);
$unpaired->save();
check(JobCommandBuilder::has_agent_channel($unpaired) === false,
	'No bound key, no channel: an unconnected node routes over api/ssh');

// ---------------------------------------------------------------------------
section('Either side can end the pairing');

// forgetAgent() is the one place both endings converge: the plane-side
// Disconnect action and the node-initiated leave endpoint (signed — only the
// key holder can say goodbye) do exactly this, so they cannot drift apart.
// The node's power to leave never depends on this plane's cooperation: its
// agent deletes its identity whether or not the goodbye arrives.
$leaver = agent_channel_node('agtest-leaver-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $leaver->key;
$leaver->set('mgn_agent_public_key', base64_encode($public));
$leaver->set('mgn_agent_paired_time', gmdate('Y-m-d H:i:s'));
$leaver->save();
check(JobCommandBuilder::has_agent_channel($leaver) === true,
	'A node with a bound key routes to its agent');

AgentChannelEndpoint::forgetAgent($leaver);
$leaver->load();
check(empty($leaver->get('mgn_agent_public_key')) && empty($leaver->get('mgn_agent_paired_time')),
	'Forgetting erases the verifier and the pairing stamp');
check(JobCommandBuilder::has_agent_channel($leaver) === false,
	'A forgotten agent routes over api/ssh again — ending is symmetric, whichever side ends it');
check($leaver->agent_moved_away() === null,
	'A plane-side Disconnect is not a goodbye: the node is not recorded as moved away');

// ---------------------------------------------------------------------------
section('A goodbye says the agent left, and where to after a move this plane asked for');

$mover = agent_channel_node('agtest-mover-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $mover->key;
$pair = function () use ($mover, $public) {
	$mover->set('mgn_agent_public_key', base64_encode($public));
	$mover->set('mgn_agent_paired_time', gmdate('Y-m-d H:i:s', time() - 3600));
	$mover->set('mgn_agent_left_time', null);
	$mover->set('mgn_agent_left_to', null);
	$mover->set('mgn_web_root', '/var/www/html/agtest/public_html');
	$mover->set('mgn_enabled', true);
	$mover->save();
};
$move_job = function ($status, $to, $age) use ($mover) {
	$j = new ManagementJob(NULL);
	$j->set('mjb_mgn_managed_node_id', $mover->key);
	$j->set('mjb_job_type', 'move_to_plane');
	$j->set('mjb_status', $status);
	$j->set('mjb_commands', json_encode(array('primitive' => 'move_to_plane', 'params' => new stdClass(), 'steps' => array())));
	$j->set('mjb_parameters', json_encode(array('name' => 'agtest', 'management_node' => $to)));
	$j->set('mjb_total_steps', 1);
	$j->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - $age));
	$j->save();
};

$pair();
check($mover->agent_moved_away() === null && FleetBackupPolicy::is_eligible($mover),
	'A paired node has not moved away, and its backups run');

// A move asked for before this pairing, and one never completed: neither is where it went.
$move_job('completed', 'https://before-pairing.example', 7200);
$move_job('pending', 'https://never-finished.example', 60);
AgentChannelEndpoint::recordLeave($mover);
$mover->load();
$moved = $mover->agent_moved_away();
check(is_array($moved) && $moved['to'] === '' && empty($mover->get('mgn_agent_public_key')),
	'A goodbye with no move behind it records that the agent left, and not where', json_encode($moved));
check(strpos($mover->agent_moved_away_text(), 'disconnected itself') !== false, 'and says the agent disconnected itself',
	$mover->agent_moved_away_text());
$mover->set('mgn_agent_last_poll', gmdate('Y-m-d H:i:s'));
check($mover->agent_connection() === array('label' => 'Not connected', 'tone' => 'danger'),
	'an agent that left unasked reads Not connected, however recently it checked in', json_encode($mover->agent_connection()));
$mover->set('mgn_agent_left_unasked', false);
check($mover->agent_connection() === array('label' => 'Not connected', 'tone' => 'secondary'),
	'and is no alarm once a person has said the goodbye was theirs', json_encode($mover->agent_connection()));
$mover->set('mgn_agent_public_key', base64_encode($public));
foreach (array(array(60, 'Connected'), array(3600, 'Late to check in'), array(8000, 'Not checking in')) as list($ago, $label)) {
	$mover->set('mgn_agent_last_poll', gmdate('Y-m-d H:i:s', time() - $ago));
	check($mover->agent_connection()['label'] === $label, "a paired agent last heard $ago seconds ago reads $label", $mover->agent_connection()['label']);
}
$mover->set('mgn_agent_last_poll', null);
check($mover->agent_connection()['label'] === 'Has not checked in yet', 'and one never heard says that');
$mover->set('mgn_agent_quiet_time', gmdate('Y-m-d H:i:s'));
check($mover->agent_connection()['label'] === 'Being deleted', 'a machine this plane is deleting says so');
$mover->set('mgn_agent_quiet_time', null);

$pair();
$move_job('completed', 'https://elsewhere.example', 60);
AgentChannelEndpoint::recordLeave($mover);
$mover->load();
$moved = $mover->agent_moved_away();
check(is_array($moved) && $moved['to'] === 'https://elsewhere.example' && JobCommandBuilder::has_agent_channel($mover) === false,
	'A goodbye after a completed move records the management node it went to', json_encode($moved));
check($mover->agent_moved_away_text() === 'Its agent moved to elsewhere.example on ' . gmdate('Y-m-d') . '.',
	'and the page says so in a line', $mover->agent_moved_away_text());

check(FleetBackupPolicy::is_eligible($mover) === false, 'A node whose agent moved away gets no fleet backups');
$plan = StagedRolloutRunner::deploy_all_plan(array($mover));
check(!$plan['nodes'] && !$plan['left_out'], 'Deploy to all does not list it, not even as left out', json_encode($plan['left_out']));
$patch = FleetSecurityRunner::plan(array($mover));
check(!$patch['nodes'] && !$patch['left_out'], 'A patch run does not list it, not even as left out', json_encode($patch['left_out']));

// ---------------------------------------------------------------------------
section('Primitive jobs are stored as an envelope, and are readable as one');

$job = ManagementJob::createPrimitiveJob($node->key, 'check_status', 'check_status', [], null);
$commands = $job->get('mjb_commands');
if (is_string($commands)) { $commands = json_decode($commands, true); }

check(($commands['primitive'] ?? null) === 'check_status', 'mjb_commands carries the primitive name');
check($job->isPrimitiveJob(), 'The job identifies itself as a primitive job');
check((int)$job->get('mjb_total_steps') === 1, 'A primitive job is one step');

// The tripwire: an executor from before this release must FAIL such a job
// rather than claim it, find nothing it recognises, and mark it complete. A
// green status check that never ran is the worst outcome available.
check(isset($commands['steps'][0]['type']) && $commands['steps'][0]['type'] === 'primitive',
	'The payload carries a step type no released step executor knows');
check(!in_array($commands['steps'][0]['type'], ['ssh', 'scp', 'local', 'api'], true),
	'That step type is none of the four an older agent can run, so it fails loudly instead of silently completing');

$steps_refusal = '';
try {
	ManagementJob::createFromBuild($node->key, 'install_node', [['type' => 'local', 'label' => 'x', 'cmd' => 'true']], null, null);
} catch (Exception $e) {
	$steps_refusal = $e->getMessage();
}
check(strpos($steps_refusal, 'nothing will run') !== false, 'createFromBuild refuses a step list: nothing runs one', $steps_refusal);

$envelope_job = ManagementJob::createFromBuild($node->key, 'check_status', $built, null, null);
check($envelope_job->isPrimitiveJob(),
	'createFromBuild reads the shape, so an operation crosses without touching a caller');

// ---------------------------------------------------------------------------
section('A job the node would refuse for size fails when it is built');

$oversize = ['note' => str_repeat('x', ManagementJob::MAX_PARAMS_BYTES + 1)];
$threw = false;
try {
	ManagementJob::createPrimitiveJob($node->key, 'check_status', 'check_status', $oversize, null);
} catch (ManagementJobException $e) {
	$threw = strpos($e->getMessage(), 'limit') !== false;
}
check($threw, 'Oversized params are refused at BUILD time, naming the limit — not sent to die quietly on a node');

$before = (int)$db->query("SELECT count(*) FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = " . (int)$node->key)->fetchColumn();
try { ManagementJob::createPrimitiveJob($node->key, 'check_status', 'check_status', $oversize, null); } catch (Exception $e) {}
$after = (int)$db->query("SELECT count(*) FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = " . (int)$node->key)->fetchColumn();
check($before === $after, 'A refused build leaves no job row behind');

// ---------------------------------------------------------------------------
section('The two size caps stay two');

check(AgentChannelEndpoint::MAX_REQUEST_BODY > AgentChannelEndpoint::MAX_JOB_BODY,
	'The inbound cap (plane defends itself from a node) is larger than the outbound job cap',
	AgentChannelEndpoint::MAX_REQUEST_BODY . ' > ' . AgentChannelEndpoint::MAX_JOB_BODY);
check(AgentChannelEndpoint::MAX_REQUEST_BODY !== AgentChannelEndpoint::MAX_JOB_BODY,
	'They are not one constant serving two purposes — that collapse is the bug this pattern exists to prevent');
check(ManagementJob::MAX_PARAMS_BYTES < AgentChannelEndpoint::MAX_JOB_BODY,
	'A job at the params ceiling still fits inside what an agent will read');

// PHP decodes {} to [] and re-encodes [] to [], so a parameterless job would
// reach the node as a list its validator refuses. Corrected on PHP's side.
$as_object = new ReflectionMethod('AgentChannelEndpoint', 'params_as_object');
check(json_encode($as_object->invoke(null, [])) === '{}',
	'Empty params render as a JSON object, not an empty list');
check(json_encode($as_object->invoke(null, null)) === '{}', 'Absent params render as an object');
check(json_encode($as_object->invoke(null, ['a' => 1])) === '{"a":1}', 'Real params render unchanged');
check(json_encode($as_object->invoke(null, ['x', 'y'])) === '{}',
	'A list is not a parameter object; it renders as none rather than as positional junk');

// ---------------------------------------------------------------------------
section('The result parser treats a node as hostile');

// A compromised node is the likeliest breach in this system and it holds a
// pairing credential (§3.5.8), so the parse IS the boundary. Exercised through
// the real validator; the transport-level shapes (an oversized body, a bad
// signature, a stale clock, an unknown path) are refused before this point and
// are checked against the live endpoint.
$spec = [
	'node_id' => ['type' => 'int', 'required' => true],
	'status'  => ['type' => 'string', 'max' => 16],
	'data'    => ['type' => 'object'],
	'ok'      => ['type' => 'bool'],
];

$cases = [
	['an undeclared key',            ['node_id' => 1, 'recovery_public_key' => 'age1...'], 'undeclared field'],
	['a missing required field',     ['status' => 'completed'],                            'missing a required field'],
	['a string where int declared',  ['node_id' => '1'],                                   'whole number'],
	['an over-length string',        ['node_id' => 1, 'status' => str_repeat('x', 17)],    'limit'],
	['a list where object declared', ['node_id' => 1, 'data' => [1, 2, 3]],                'JSON object'],
	['a string where bool declared', ['node_id' => 1, 'ok' => 'yes'],                      'true or false'],
];
foreach ($cases as [$label, $body, $expect]) {
	$message = AgentChannelEndpoint::validation_error($body, $spec);
	check($message !== null && stripos($message, $expect) !== false,
		'Refused: ' . $label, (string)$message);
}

// §3.5.1 / A4: the plane never supplies key material to a primitive. Nothing
// declares such a field, so the undeclared-key rule is what enforces it — worth
// asserting directly, because it is the specific thing that rule is for.
check(AgentChannelEndpoint::validation_error(['node_id' => 1, 'recovery_public_key' => 'x'], $spec) !== null,
	'A body smuggling key material is refused as undeclared');

// An attacker-chosen field name reaches an error message. It must not reach it raw.
$message = AgentChannelEndpoint::validation_error(['node_id' => 1, '<script>x</script>' => 1], $spec);
check($message !== null && strpos($message, '<') === false,
	'An attacker-chosen field name is rendered safely into the refusal', (string)$message);

// {} and [] are the same value in PHP, so an empty object must pass where an
// object is declared — the asymmetry is corrected on PHP's side of the wire,
// not by teaching the node to send two shapes.
check(AgentChannelEndpoint::validation_error(['node_id' => 1, 'data' => []], $spec) === null,
	'An empty object passes where an object is declared');

check(AgentChannelEndpoint::validation_error(
	['node_id' => 7, 'status' => 'completed', 'ok' => true, 'data' => ['a' => 1]], $spec) === null,
	'A well-formed body is accepted');

// ---------------------------------------------------------------------------
section('A claim is a closed set of fields, and the recipe list is one of them');

// The endpoint's own spec, not a copy: a copy can agree with itself while
// disagreeing with the code. What a node may say on a poll is exactly this
// list: a field outside it is set aside before validation (known_claim_fields)
// and never read, so a newer agent's extra report costs the plane nothing
// else it said (specs/agent_recipes_and_vocabulary.md, Different agent versions).
$claim_spec = AgentChannelEndpoint::claim_request_spec();
$claim = ['node_id' => 7, 'agent_version' => '1.27.0', 'primitives' => 'check_status,host_converge,host_report',
	'recipes' => 'fail2ban:report-only', 'bundle_version' => '', 'script_trust' => 'ok'];
check(AgentChannelEndpoint::validation_error($claim, $claim_spec) === null,
	'A claim carrying the recipe list with a mode is accepted',
	(string)AgentChannelEndpoint::validation_error($claim, $claim_spec));
check(AgentChannelEndpoint::validation_error(['node_id' => 7, 'agent_version' => '1.26.1'], $claim_spec) === null,
	'A claim from an agent that runs no recipes and says nothing is still accepted');
$bad = $claim; $bad['recipes'] = 'fail2ban:report-only;rm -rf /';
check(AgentChannelEndpoint::validation_error($bad, $claim_spec) !== null,
	'A recipe list carrying a character outside name:mode form is refused whole');
$bad = $claim; $bad['recipes'] = str_repeat('a', AgentChannelEndpoint::MAX_VOCABULARY_BYTES + 1);
check(stripos((string)AgentChannelEndpoint::validation_error($bad, $claim_spec), 'limit') !== false,
	'The recipe list is capped like the vocabulary');
$with_case = $claim; $with_case['cases'] = ['recipe:fail2ban' => ['id' => 1, 'source' => 'recipe:fail2ban', 'recipe' => 'fail2ban', 'status' => 'open']];
check(AgentChannelEndpoint::validation_error($with_case, $claim_spec) === null,
	'A claim carrying the cases object is accepted (its entries are judged by intake_cases; see agent_case_intake_test)',
	(string)AgentChannelEndpoint::validation_error($with_case, $claim_spec));
$bad = $claim; $bad['cases'] = [['recipe' => 'fail2ban']];
check(AgentChannelEndpoint::validation_error($bad, $claim_spec) !== null,
	'The cases field is an object keyed by source; a list is refused');
$bad = $claim; $bad['close_case'] = 4;
check(!array_key_exists('close_case', AgentChannelEndpoint::known_claim_fields($bad)),
	'Nothing in a claim closes a case from the plane\'s side: such a field is set aside unread');
$bad = $claim; $bad['hold'] = 'fail2ban';
check(!array_key_exists('hold', AgentChannelEndpoint::known_claim_fields($bad)),
	'Nothing in a claim names, holds, starts or arms a recipe: such a field is set aside unread');
// A newer agent's claim: a field this plane has never heard of, and words it
// has no builder for. The rest of the report is kept and validates.
$newer = $claim; $newer['page_probe_pages'] = 42; $newer['future_report'] = ['x' => 1];
$newer['primitives'] = 'apply_update,check_status,host_report,some_word_from_the_future';
$kept = AgentChannelEndpoint::known_claim_fields($newer);
check(!isset($kept['page_probe_pages']) && !isset($kept['future_report']) && ($kept['primitives'] ?? '') === $newer['primitives'],
	'A newer agent\'s unknown fields are set aside and its vocabulary is kept');
check(AgentChannelEndpoint::validation_error($kept, $claim_spec) === null,
	'and what is left validates', (string)AgentChannelEndpoint::validation_error($kept, $claim_spec));
// The owner's log-access switch rides the claim as a closed set
// (specs/agent_log_access.md §1, reported at poll).
foreach (array('on', 'off', '') as $v) {
	$with = $claim; $with['log_access'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) === null,
		"A claim reporting log_access '$v' is accepted", (string)AgentChannelEndpoint::validation_error($with, $claim_spec));
}
foreach (array('yes', '1', 'on;off', 'ON') as $v) {
	$with = $claim; $with['log_access'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) !== null,
		"log_access '$v' is outside the closed set and refused");
}
// Whether Server Manager is active on the node rides the claim the same way:
// the fact that makes a node a management node, reported where every node
// speaks every cycle, because nothing runs check_status routinely.
foreach (array('active', 'inactive', '') as $v) {
	$with = $claim; $with['server_manager'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) === null,
		"A claim reporting server_manager '$v' is accepted", (string)AgentChannelEndpoint::validation_error($with, $claim_spec));
}
foreach (array('true', '1', 'Active', 'active,inactive') as $v) {
	$with = $claim; $with['server_manager'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) !== null,
		"server_manager '$v' is outside the closed set and refused");
}

// The release the node's site runs rides it too: a release number and nothing else.
$with = $claim; $with['site_release'] = '0.8.796';
check(AgentChannelEndpoint::validation_error($with, $claim_spec) === null,
	'A claim reporting its site\'s release is accepted', (string)AgentChannelEndpoint::validation_error($with, $claim_spec));
foreach (array('0.8', '0.8.796-beta', "0.8.796\n", '0.8.796<b>', str_repeat('1', 9) . '.' . str_repeat('1', 9) . '.1') as $v) {
	$with = $claim; $with['site_release'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) !== null,
		'site_release ' . json_encode($v) . ' is no release number and refused');
}

// An agent from before this release (1.94.0 to 1.150.9) still reports the
// owner's emergency root access answer. Its poll is accepted, and the word is
// stored nowhere.
foreach (array('on', 'off', '') as $v) {
	$with = $claim; $with['root_access'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) === null,
		"A claim from an older agent carrying root_access '$v' is still accepted", (string)AgentChannelEndpoint::validation_error($with, $claim_spec));
}
check(!in_array('mgn_agent_root_access', SiteCopySwap::MACHINE_COLUMNS, true)
	&& !isset(ManagedNode::$field_specifications['mgn_agent_root_access']),
	'and nothing keeps it: the node has no such column');

// The site's unseal daemon in one word (specs/unseal_daemon.md WP3): a closed
// set, the same one the incident source reads.
foreach (IncidentSourceUnsealDaemon::STATES as $v) {
	$with = $claim; $with['unseal_daemon'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) === null,
		"A claim reporting unseal_daemon '$v' is accepted", (string)AgentChannelEndpoint::validation_error($with, $claim_spec));
}
foreach (array('', 'Running', 'running;down', 'crashed') as $v) {
	$with = $claim; $with['unseal_daemon'] = $v;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) !== null,
		"unseal_daemon '$v' is outside the closed set and refused");
}
check(in_array('mgn_agent_unseal_daemon', SiteCopySwap::MACHINE_COLUMNS, true),
	'the unseal daemon\'s state moves with the machine at a switch-over');

// Where the agent's own self-update stands rides the claim as a closed set of
// verdicts and a version (release_transparency O7: a refusal is an incident).
foreach (array(array('unlogged', '1.66.0'), array('verify_failed', ''), array('none', ''), array('current', '1.65.0')) as $v) {
	$with = $claim; $with['update_state'] = $v[0]; $with['update_offered'] = $v[1];
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) === null,
		"A claim reporting update_state '{$v[0]}' for '{$v[1]}' is accepted", (string)AgentChannelEndpoint::validation_error($with, $claim_spec));
}
foreach (array(array('', '1.66.0'), array('refused', '1.66.0'), array('unlogged', '1.66.0; rm'), array('unlogged', 'v1.66')) as $v) {
	$with = $claim; $with['update_state'] = $v[0]; $with['update_offered'] = $v[1];
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) !== null,
		"update_state '{$v[0]}' with update_offered '{$v[1]}' is refused");
}

// A siteless machine's verdict on the support bundle rides the claim too, as a
// closed set (release_transparency WP7 review: a refused bundle is an incident).
foreach (array('current', 'unlogged', 'verify_failed') as $state) {
	$with = $claim; $with['bundle_state'] = $state;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) === null, "A claim reporting bundle_state '{$state}' is accepted");
}
foreach (array('', 'none', 'refused', 'unlogged; rm') as $state) {
	$with = $claim; $with['bundle_state'] = $state;
	check(AgentChannelEndpoint::validation_error($with, $claim_spec) !== null, "bundle_state '{$state}' is refused");
}

// ---------------------------------------------------------------------------
section('A refusal is countable, not just readable');

// mjb_status stays the vocabulary every dashboard filter understands, so a
// refusal reads as the terminal failure it is. The distinct fact — that the
// node DECLINED rather than tried and failed — lives in its own column. Once
// operate and destructive primitives are dispatched, a rise in refusals is an
// attack or misconfiguration signal (§3.5.6), and a signal you can only find by
// matching a substring of a human-readable message is not a signal.
check(array_key_exists('mjb_agent_outcome', ManagementJob::$field_specifications),
	'A job records the outcome its node reported, separately from mjb_status');
check(ManagementJob::AGENT_OUTCOMES === ['completed', 'failed', 'refused'],
	'The wire outcomes are the three the endpoint accepts',
	implode(',', ManagementJob::AGENT_OUTCOMES));

$outcome_node = agent_channel_node('agtest-outcome-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $outcome_node->key;

$since = gmdate('Y-m-d H:i:s', time() - 3600);
$now   = gmdate('Y-m-d H:i:s');
foreach ([['refused', 'Refused by the node: no such primitive'],
          ['refused', 'Refused by the node: params carry undeclared key(s): target'],
          ['failed',  'The primitive failed on the node.'],
          ['completed', null]] as [$outcome, $error]) {
	$j = ManagementJob::createPrimitiveJob($outcome_node->key, 'check_status', 'check_status', [], null);
	$j->set('mjb_status', $outcome === 'completed' ? 'completed' : 'failed');
	$j->set('mjb_agent_outcome', $outcome);
	$j->set('mjb_error_message', $error);
	$j->set('mjb_completed_time', $now);
	$j->save();
}

check(ManagementJob::refusalCountForNode($outcome_node->key, $since) === 2,
	'Refusals are counted by the column, with no text matching anywhere',
	(string)ManagementJob::refusalCountForNode($outcome_node->key, $since));
check(ManagementJob::refusalCountForNode($outcome_node->key, gmdate('Y-m-d H:i:s', time() + 60)) === 0,
	'The count is windowed, so a spike is distinguishable from a history');
check(ManagementJob::refusalCountForNode($node->key, $since) === 0,
	'The count is per node — another node\'s refusals are not this node\'s');

// A plane-side give-up is not a node verdict. It is recorded as 'lost' — the
// plane not knowing — which is never a refusal and never a wire outcome.
$abandoned = ManagementJob::createPrimitiveJob($outcome_node->key, 'check_status', 'check_status', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=?, mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([gmdate('Y-m-d H:i:s', time() - (ManagementJob::CLAIM_TIMEOUT_SECONDS + 60)), $abandoned->key]);
ManagementJob::failStaleClaims($outcome_node->key);
$abandoned->load();
check($abandoned->get('mjb_status') === 'failed', 'An abandoned claim fails');
check($abandoned->get('mjb_agent_outcome') === ManagementJob::OUTCOME_LOST,
	'An abandoned claim is recorded as lost, never as something the node said',
	var_export($abandoned->get('mjb_agent_outcome'), true));
check(!in_array(ManagementJob::OUTCOME_LOST, ManagementJob::AGENT_OUTCOMES, true),
	'Lost is not an outcome a node may report');
check(ManagementJob::refusalCountForNode($outcome_node->key, $since) === 2,
	'An abandoned claim does not inflate the refusal count');

// ---------------------------------------------------------------------------
section('A claim that never comes back fails as lost; it is never run twice');

$stale = ManagementJob::createPrimitiveJob($node->key, 'check_status', 'check_status', [], null);
$old = gmdate('Y-m-d H:i:s', time() - (ManagementJob::CLAIM_TIMEOUT_SECONDS + 60));
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=?, mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([$old, $stale->key]);

$fresh = ManagementJob::createPrimitiveJob($node->key, 'check_status', 'check_status', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=now(), mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([$fresh->key]);

// A step-list job an earlier release filed (an install it ran over SSH): no
// agent claimed it, so this sweep must not touch it.
$steps_stale = new ManagementJob(NULL);
$steps_stale->set('mjb_mgn_managed_node_id', $node->key);
$steps_stale->set('mjb_job_type', 'install_node');
$steps_stale->set('mjb_status', 'queued');
$steps_stale->set('mjb_commands', json_encode(['steps' => [['type' => 'local', 'label' => 'x', 'cmd' => 'true']]]));
$steps_stale->set('mjb_total_steps', 1);
$steps_stale->set('mjb_current_step', 0);
$steps_stale->save();
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=? WHERE mjb_management_job_id=?")
	->execute([$old, $steps_stale->key]);

// A move is the case that matters: getjoinery's data root move (job 536,
// 10-10) finished, its one result post was lost, and a requeue would have run
// it again four hours later with nobody watching.
$move = ManagementJob::createPrimitiveJob($node->key, 'data_root_migrate', 'data_root_migrate', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=?, mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([gmdate('Y-m-d H:i:s', time() - (ManagementJob::PRIMITIVE_CLAIM_BUDGETS['data_root_migrate'] + 60)), $move->key]);

ManagementJob::failStaleClaims();

$stale->load(); $fresh->load(); $steps_stale->load(); $move->load();
check($stale->get('mjb_status') === 'failed', 'A claim past its budget fails', 'status ' . $stale->get('mjb_status'));
check($move->get('mjb_status') === 'failed' && $move->get('mjb_agent_outcome') === ManagementJob::OUTCOME_LOST,
	'A move past its budget fails as lost — it is not handed out again', 'status ' . $move->get('mjb_status'));
check(strpos((string)$stale->get('mjb_error_message'), 'check the node before running it again') !== false,
	'The failure says the outcome is unknown and what to do about it');
check($fresh->get('mjb_status') === 'running', 'A claim still inside its budget is left alone');
check($steps_stale->get('mjb_status') === 'running',
	'A step-list job is left alone — this sweep is only for agent claims');
check(!method_exists('ManagementJob', 'requeueStaleClaims'),
	'Nothing on the plane can hand an agent job out a second time');

// A node's own poll sweeps only its own claims; the scheduled pass sweeps the rest.
$other = agent_channel_node('agtest-other-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $other->key;
$other_stale = ManagementJob::createPrimitiveJob($other->key, 'check_status', 'check_status', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=?, mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([$old, $other_stale->key]);

$stale2 = ManagementJob::createPrimitiveJob($node->key, 'check_status', 'check_status', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=?, mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([$old, $stale2->key]);

ManagementJob::failStaleClaims($node->key);
$stale2->load(); $other_stale->load();
check($stale2->get('mjb_status') === 'failed', 'A node-scoped sweep frees that node\'s stale claim');
check($other_stale->get('mjb_status') === 'running',
	'A node-scoped sweep leaves another node\'s claim alone');

ManagementJob::failStaleClaims();
$other_stale->load();
check($other_stale->get('mjb_status') === 'failed',
	'The unscoped sweep — the scheduled one — reaches every node');

// ---------------------------------------------------------------------------
section('An agent that checks in idle frees its lost job at once');

// An agent 1.72.0+ claims only while it runs nothing and holds no undelivered
// result, and says so. A job this plane still has as running for it was lost:
// waiting out the budget is what held getjoinery's queue for four hours.
check(isset(AgentChannelEndpoint::claim_request_spec()['idle'])
	&& AgentChannelEndpoint::claim_request_spec()['idle']['type'] === 'bool',
	'A claim may say idle');
$claim_src = file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/AgentChannelEndpoint.php'));
$claim_body = substr($claim_src, strpos($claim_src, 'private static function handle_claim('));
$claim_body = substr($claim_body, 0, strpos($claim_body, 'self::claim_next_job_for('));
check(strpos($claim_body, "if (!empty(\$in['idle']))") !== false && strpos($claim_body, 'ManagementJob::markLost(') !== false,
	'An idle claim fails the node\'s running jobs as lost before a job is handed out');
check(strpos($claim_body, 'requeue') === false, 'The claim never requeues anything');

$idle_node = agent_channel_node('agtest-idle-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $idle_node->key;
$just_claimed = ManagementJob::createPrimitiveJob($idle_node->key, 'data_root_migrate', 'data_root_migrate', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=now(), mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([$just_claimed->key]);
$bystander = ManagementJob::createPrimitiveJob($other->key, 'check_status', 'check_status', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=now(), mjb_claim_attempts=1 WHERE mjb_management_job_id=?")
	->execute([$bystander->key]);

// A claim the agent gave up on can reach this code after the next one took a
// job: its 'idle' is older than the hand-out, and fails nothing.
check(strpos($claim_body, 'null, ManagementJob::IDLE_CLAIM_GRACE_SECONDS') !== false && ManagementJob::IDLE_CLAIM_GRACE_SECONDS === 120,
	'An idle claim only fails a hand-out older than two of the agent\'s request timeouts');
$n = ManagementJob::markLost($idle_node->key, 'Idle.', null, ManagementJob::IDLE_CLAIM_GRACE_SECONDS);
$just_claimed->load();
check($n === 0 && $just_claimed->get('mjb_status') === 'running', 'a job handed out a moment ago keeps running', 'count ' . $n);
$db->prepare("UPDATE mjb_management_jobs SET mjb_started_time = now() - interval '121 seconds' WHERE mjb_management_job_id=?")
	->execute([$just_claimed->key]);
$n = ManagementJob::markLost($idle_node->key, 'Idle.', null, ManagementJob::IDLE_CLAIM_GRACE_SECONDS);
$just_claimed->load();
check($n === 1 && $just_claimed->get('mjb_agent_outcome') === ManagementJob::OUTCOME_LOST, 'and one past it is lost', 'count ' . $n);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_agent_outcome=NULL, mjb_started_time=now() WHERE mjb_management_job_id=?")
	->execute([$just_claimed->key]);

$n = ManagementJob::markLost($idle_node->key, 'The node\'s agent checked in idle.');
$just_claimed->load(); $bystander->load();
check($n === 1 && $just_claimed->get('mjb_status') === 'failed'
	&& $just_claimed->get('mjb_agent_outcome') === ManagementJob::OUTCOME_LOST,
	'markLost fails the node\'s running job inside its budget, as lost', 'count ' . $n);
check($bystander->get('mjb_status') === 'running', 'It touches no other node\'s job');

// The job page marks one job, never its neighbours.
$one = ManagementJob::createPrimitiveJob($other->key, 'check_status', 'check_status', [], null);
ManagementJob::markLost($other->key, 'Marked failed from the job page.', $one->key);
$bystander->load();
check($bystander->get('mjb_status') === 'running', 'markLost with a job id marks only that job');
ManagementJob::markLost($other->key, 'Marked failed from the job page.', $bystander->key);
$bystander->load();
check($bystander->get('mjb_status') === 'failed' && $bystander->get('mjb_error_message') === 'Marked failed from the job page.',
	'and marks that one', (string)$bystander->get('mjb_status'));

// ---------------------------------------------------------------------------
section('A result that arrives after a job was given up on still lands');

// What the node did is the truth; 'lost' was only the plane not knowing. The
// agent keeps a result until it is delivered (1.72.0), so it can arrive after
// a restart, or after the plane itself was down.
$load_reportable = new ReflectionMethod('AgentChannelEndpoint', 'load_reportable_job');
$db->prepare("UPDATE mjb_management_jobs SET mjb_result='{\"stale\":true}' WHERE mjb_management_job_id=?")
	->execute([$just_claimed->key]);
$late = $load_reportable->invoke(null, (int)$just_claimed->key, (int)$idle_node->key);
AgentChannelEndpoint::record_result($idle_node, $late, ['status' => 'completed', 'data' => ['moved' => true], 'log' => 'done']);
$just_claimed->load();
check($just_claimed->get('mjb_status') === 'completed' && $just_claimed->get('mjb_agent_outcome') === 'completed',
	'A late result replaces lost with what the node said', $just_claimed->get('mjb_status') . '/' . $just_claimed->get('mjb_agent_outcome'));
check($just_claimed->get('mjb_error_message') === null || $just_claimed->get('mjb_error_message') === '',
	'and takes the lost message away', var_export($just_claimed->get('mjb_error_message'), true));
check(strpos((string)$just_claimed->get('mjb_output'), '"moved":true') !== false, 'and records its data');

// reviewer2 F1: a take_node_id result arriving for a job already given up on
// swaps nothing. The copy dropped its staged identity when its post failed; a
// swap now would leave both rows naming the wrong machine.
$take_copy = agent_channel_node('agtest-takecopy-' . substr(bin2hex(random_bytes(4)), 0, 8));
$take_src  = agent_channel_node('agtest-takesrc-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $take_copy->key; $made_nodes[] = $take_src->key;
$copy_key_before = (string)$take_copy->get('mgn_agent_public_key');
$src_key_before  = (string)$take_src->get('mgn_agent_public_key');
$take = ManagementJob::createPrimitiveJob($take_copy->key, 'take_node_id', 'take_node_id', ['node_id' => (int)$take_src->key], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=now() WHERE mjb_management_job_id=?")
	->execute([$take->key]);
ManagementJob::markLost($take_copy->key, 'The node\'s agent checked in idle.');
$was_lost = false;
$late_take = $load_reportable->invokeArgs(null, [(int)$take->key, (int)$take_copy->key, &$was_lost]);
AgentChannelEndpoint::record_result($take_copy, $late_take, ['status' => 'completed',
	'data' => ['staged' => true, 'node_id' => (int)$take_src->key]]);
$settle = new ReflectionMethod('AgentChannelEndpoint', 'settle_take');
$taken = $settle->invoke(null, $late_take, 'completed', $was_lost);
$take_copy->load(); $take_src->load(); $take->load();
$take_result = json_decode((string)$take->get('mjb_result'), true);
check($was_lost && $taken === 0, 'A late take result on a lost job is answered without node_id_taken', 'taken ' . $taken);
check((string)$take_copy->get('mgn_agent_public_key') === $copy_key_before
	&& (string)$take_src->get('mgn_agent_public_key') === $src_key_before,
	'and neither node row was swapped');
check(is_array($take_result) && empty($take_result['taken']) && strpos((string)$take_result['reason'], 'given up on') !== false,
	'and the job says why nothing was swapped', (string)$take->get('mjb_result'));

// reviewer2 F6: a late result is not folded over a newer job of its type that
// finished since; its facts are older.
$older = ManagementJob::createPrimitiveJob($other->key, 'check_status', 'check_status', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=now() - interval '10 minutes' WHERE mjb_management_job_id=?")
	->execute([$older->key]);
ManagementJob::markLost($other->key, 'The node\'s agent checked in idle.', $older->key);
$newer = ManagementJob::createPrimitiveJob($other->key, 'check_status', 'check_status', [], null);
$db->prepare("UPDATE mjb_management_jobs SET mjb_status='completed', mjb_agent_outcome='completed', mjb_started_time=now() - interval '2 minutes', mjb_completed_time=now() - interval '1 minute' WHERE mjb_management_job_id=?")
	->execute([$newer->key]);
$late_old = $load_reportable->invoke(null, (int)$older->key, (int)$other->key);
check(json_decode((string)$late_old->get('mjb_result'), true) === ['superseded_by' => (int)$newer->key],
	'A late result for a job a newer one of its type has overtaken is recorded, not folded',
	(string)$late_old->get('mjb_result'));
check(JobResultProcessor::process_if_due($late_old) === false,
	'so the newer job\'s facts stand');

// reviewer2 F5: a lost upgrade keeps its own message, never 'finished but still on X'.
$verdict = new ReflectionMethod('JobResultProcessor', 'behind_verdict');
$v = $verdict->invoke(null, ManagementJob::OUTCOME_LOST, 'What it did on the node is unknown.', '', '0.8.1', '0.8.2');
check($v['rewrite_message'] === false && $v['reason'] === 'What it did on the node is unknown.',
	'A lost apply_update keeps its own message', json_encode($v));

$reportable_src = substr($claim_src, strpos($claim_src, 'private static function load_reportable_job('));
check(strpos($reportable_src, "\$status !== 'running'") !== false && strpos($reportable_src, 'OUTCOME_LOST') !== false,
	'Only a running or a lost job takes a result: a completed one, or one a node failed, does not');

// ---------------------------------------------------------------------------
// ---------------------------------------------------------------------------
section('Approving a host agent names it as the host node');

// A host that a container was provisioned onto already has a placement record
// (ensure_for_node minted it) with no host node yet. Approving the host's own
// agent join must fill mgh_mgn_managed_node_id, or host-scope work
// (decommission_site, certificates) is routed to the host by nothing.
$host_addr = agent_channel_free_v4();
$host_rec = new ManagedHost(NULL);
$host_rec->set('mgh_slug', 'agtest-host-' . substr(bin2hex(random_bytes(3)), 0, 6));
$host_rec->set('mgh_name', 'agtest host');
$host_rec->set('mgh_host', $host_addr);
$host_rec->set('mgh_provisioning_enabled', false);
$host_rec->prepare();
$host_rec->save();
$made_hosts[] = $host_rec->key;

// The joining machine: a machine-posture node at the host's address (no
// container name, no web root — it is the host, not a site on it).
$host_node = agent_channel_node('agtest-hn-' . substr(bin2hex(random_bytes(4)), 0, 8));
$host_node->set('mgn_host', $host_addr);
$host_node->save();
$made_nodes[] = $host_node->key;

$hkp = sodium_crypto_sign_keypair();
$hpub = sodium_crypto_sign_publickey($hkp);
$hjr = new AgentJoinRequest();
$hjr->set('ajr_claimed_name', 'agtest-hostjoin');
$hjr->set('ajr_public_key', base64_encode($hpub));
$hjr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($hpub));
$hjr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$hjr->save();
$made_join_requests[] = $hjr->key;

AgentChannelEndpoint::approveJoin($hjr, $host_node);
$host_rec->load();
check((int)$host_rec->get('mgh_mgn_managed_node_id') === (int)$host_node->key,
	'Approving the host agent links the placement record to it');

// A second machine at the same address must not take the host over: first host
// node wins, exactly as approval is meant to.
$intruder = agent_channel_node('agtest-hn2-' . substr(bin2hex(random_bytes(4)), 0, 8));
$intruder->set('mgn_host', $host_addr);
$intruder->save();
$made_nodes[] = $intruder->key;
$linked = ManagedHost::link_host_node($intruder);
check($linked === null, 'A second host join does not re-point an already-linked host');
$host_rec->load();
check((int)$host_rec->get('mgh_mgn_managed_node_id') === (int)$host_node->key,
	'The first host node still owns the placement record');

// A container node (it carries a web root) is a site, never its own host.
$container = agent_channel_node('agtest-ctr-' . substr(bin2hex(random_bytes(4)), 0, 8));
$container->set('mgn_host', '203.0.113.' . random_int(10, 250));
$container->set('mgn_web_root', '/var/www/html/agtest/public_html');
$container->save();
$made_nodes[] = $container->key;
check(ManagedHost::link_host_node($container) === null,
	'A node with a web root is a site, not a host — it links nothing');

// docker-prod (B26, fleet_security_patching): its join came over IPv6, approval
// minted a second, empty placement and linked the host node to that, and the
// placement its sites are in (which the machine is itself placed in) never had
// a host node. Its own placement is linked, from this plane's record, even
// though it is already the agent of the empty one; each host report asks.
$b26_v4 = agent_channel_free_v4();
$b26_sites = new ManagedHost(NULL);
$b26_sites->set('mgh_slug', 'agtest-b26a-' . substr(bin2hex(random_bytes(3)), 0, 6));
$b26_sites->set('mgh_name', 'agtest b26 sites');
$b26_sites->set('mgh_host', $b26_v4);
$b26_sites->set('mgh_provisioning_enabled', false);
$b26_sites->prepare();
$b26_sites->save();
$made_hosts[] = $b26_sites->key;
$b26_machine = agent_channel_node('agtest-b26m-' . substr(bin2hex(random_bytes(4)), 0, 8));
$b26_machine->set('mgn_host', $b26_v4);
$b26_machine->set('mgn_mgh_managed_host_id', (int)$b26_sites->key);
$b26_machine->save();
$made_nodes[] = $b26_machine->key;
$b26_dup = new ManagedHost(NULL);
$b26_dup->set('mgh_slug', 'agtest-b26b-' . substr(bin2hex(random_bytes(3)), 0, 6));
$b26_dup->set('mgh_name', 'agtest b26 duplicate');
$b26_dup->set('mgh_host', '2001:db8:b26::' . dechex(random_int(1, 65535)));
$b26_dup->set('mgh_provisioning_enabled', false);
$b26_dup->set('mgh_mgn_managed_node_id', (int)$b26_machine->key);
$b26_dup->prepare();
$b26_dup->save();
$made_hosts[] = $b26_dup->key;
$b26_linked = ManagedHost::link_host_node($b26_machine);
$b26_sites->load();
check($b26_linked !== null && (int)$b26_linked->key === (int)$b26_sites->key
		&& (int)$b26_sites->get('mgh_mgn_managed_node_id') === (int)$b26_machine->key,
	'A machine already the agent of an empty duplicate placement is linked to the placement it is itself in (B26)');
check(ManagedHost::link_host_node($b26_machine) === null, '  and asking again changes nothing');
$b26_other = agent_channel_node('agtest-b26o-' . substr(bin2hex(random_bytes(4)), 0, 8));
$b26_other->set('mgn_host', '203.0.113.' . random_int(10, 250));
$b26_other->set('mgn_mgh_managed_host_id', (int)$b26_sites->key);
$b26_other->save();
$made_nodes[] = $b26_other->key;
check(ManagedHost::link_host_node($b26_other) === null && (int)$b26_sites->get('mgh_mgn_managed_node_id') === (int)$b26_machine->key,
	'  and another machine placed there later does not take it over');

section('A dual-stack host joining over one family lands on the placement keyed by the other');

// docker-prod, 2026-09-15: the join came from the host's IPv6 address, the
// placement record (and every container node) is keyed by its IPv4, and the
// approval minted a second placement for the same machine and linked the host
// node to that. The machine now says every address it has, and approval
// matches the record by any of them.
$ds_v4 = agent_channel_free_v4();
$ds_v6 = '2001:db8:' . dechex(random_int(1, 65535)) . '::' . dechex(random_int(1, 65535));
$ds_rec = new ManagedHost(NULL);
$ds_rec->set('mgh_slug', 'agtest-ds-' . substr(bin2hex(random_bytes(3)), 0, 6));
$ds_rec->set('mgh_name', 'agtest dual-stack host');
$ds_rec->set('mgh_host', $ds_v4);
$ds_rec->set('mgh_provisioning_enabled', false);
$ds_rec->prepare();
$ds_rec->save();
$made_hosts[] = $ds_rec->key;

check(AgentChannelEndpoint::reported_addresses(['addresses' => [$ds_v6, $ds_v4, 'not-an-address', 42, $ds_v4, '']]) === $ds_v6 . ',' . $ds_v4,
	'intake keeps valid, distinct addresses in the order given and drops the rest',
	AgentChannelEndpoint::reported_addresses(['addresses' => [$ds_v6, $ds_v4, 'not-an-address', 42, $ds_v4, '']]));
check(AgentChannelEndpoint::reported_addresses(['addresses' => 'x']) === '' && AgentChannelEndpoint::reported_addresses([]) === '',
	'a missing or malformed list is no addresses');

// The join the agent actually sends, held against the strict spec the
// handler applies. A field the handler reads but the spec does not declare
// refuses every join that carries it — which is what stopped every new
// machine pairing between 15 and 19 September 2026.
$real_join = [
	'claimed_name'     => 'test380s-com',
	'agent_public_key' => base64_encode(random_bytes(32)),
	'agent_version'    => '1.37.1',
	'addresses'        => [$ds_v4, $ds_v6],
	'web_root'         => '/var/www/html/test380s-com/public_html',
	'site_domain'      => 'test380s.com',
];
check(AgentChannelEndpoint::validation_error($real_join, AgentChannelEndpoint::join_spec()) === null,
	'the join the agent sends — claimed name, key, version, addresses, web root — passes the join spec',
	var_export(AgentChannelEndpoint::validation_error($real_join, AgentChannelEndpoint::join_spec()), true));
check(AgentChannelEndpoint::validation_error(['claimed_name' => 'x', 'agent_public_key' => 'k'], AgentChannelEndpoint::join_spec()) === null,
	'and a join from an agent too old to send addresses still passes');

// The domain a join names is the machine's own word: kept only when it is a
// plain host name, and where it points is judged against the machine's addresses.
check(AgentJoinRequest::valid_site_domain(' Example.COM ') === 'example.com', 'a named domain is kept lower-cased');
check(AgentJoinRequest::valid_site_domain('203.0.113.9') === null && AgentJoinRequest::valid_site_domain('localhost') === null
	&& AgentJoinRequest::valid_site_domain('a b.com') === null && AgentJoinRequest::valid_site_domain('x.com/<script>') === null
	&& AgentJoinRequest::valid_site_domain(['x.com']) === null, 'an address, a bare name and anything that is not a host name are dropped');
$dom_jr = new AgentJoinRequest();
$dom_jr->set('ajr_source_ip', '2001:db8::1');
$dom_jr->set('ajr_addresses', '203.0.113.9,2001:db8::1');
check($dom_jr->domain_verdict(['198.51.100.1', '203.0.113.9']) === AgentJoinRequest::DOMAIN_HERE, 'a domain with one of the machine\'s addresses points here');
check($dom_jr->domain_verdict(['2001:0db8:0000:0000:0000:0000:0000:0001']) === AgentJoinRequest::DOMAIN_HERE, 'an IPv6 address matches however it is spelled');
check($dom_jr->domain_verdict(['198.51.100.1']) === AgentJoinRequest::DOMAIN_ELSEWHERE, 'a domain with other addresses points elsewhere');
check($dom_jr->domain_verdict([]) === AgentJoinRequest::DOMAIN_NONE && $dom_jr->domain_verdict(['', 'junk']) === AgentJoinRequest::DOMAIN_NONE, 'a domain with no address has none');
check(AgentChannelEndpoint::validation_error(['claimed_name' => 'x', 'agent_public_key' => 'k', 'addresses' => 'not-a-list'],
	AgentChannelEndpoint::join_spec()) !== null, 'addresses that are not a list are refused');
check(AgentChannelEndpoint::validation_error(['claimed_name' => 'x', 'agent_public_key' => 'k', 'addresses' => array_fill(0, 65, '1.2.3.4')],
	AgentChannelEndpoint::join_spec()) !== null, 'and a flood of them is refused at the door');
$flood_addrs = [];
for ($i = 1; $i <= AgentJoinRequest::MAX_ADDRESSES + 10; $i++) { $flood_addrs[] = '203.0.113.' . $i; }
check(count(explode(',', AgentChannelEndpoint::reported_addresses(['addresses' => $flood_addrs]))) === AgentJoinRequest::MAX_ADDRESSES,
	'and the list is capped');

$ds_pair = sodium_crypto_sign_keypair();
$ds_pub  = sodium_crypto_sign_publickey($ds_pair);
$ds_jr = new AgentJoinRequest();
$ds_jr->set('ajr_claimed_name', 'agtest-dualstack');
$ds_jr->set('ajr_public_key', base64_encode($ds_pub));
$ds_jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($ds_pub));
$ds_jr->set('ajr_source_ip', $ds_v6);
$ds_jr->set('ajr_addresses', $ds_v4 . ',' . $ds_v6);
$ds_jr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$ds_jr->save();
$made_join_requests[] = $ds_jr->key;
check($ds_jr->addresses() === [$ds_v6, $ds_v4], 'the request answers source first, then what the machine reported, once each', implode(' ', $ds_jr->addresses()));

$hosts_before_ds = array_map('intval', $db->query('SELECT mgh_managed_host_id FROM mgh_managed_hosts WHERE mgh_delete_time IS NULL')->fetchAll(PDO::FETCH_COLUMN));
$ds_adopted = AgentChannelEndpoint::adoptJoin($ds_jr);
$ds_node = $ds_adopted['node'];
$made_nodes[] = $ds_node->key;
$hosts_after_ds = array_map('intval', $db->query('SELECT mgh_managed_host_id FROM mgh_managed_hosts WHERE mgh_delete_time IS NULL')->fetchAll(PDO::FETCH_COLUMN));
foreach (array_diff($hosts_after_ds, $hosts_before_ds) as $stray) { $made_hosts[] = $stray; }
check($ds_node->get('mgn_host') === $ds_v4, 'the node is keyed by the placement record\'s address, not the address the join came from', $ds_node->get('mgn_host'));
check((int)$ds_node->get('mgn_mgh_managed_host_id') === (int)$ds_rec->key, 'and placed on that record');
check(count($hosts_after_ds) === count($hosts_before_ds), 'no second placement record was minted for the same machine');
$ds_rec->load();
check((int)$ds_rec->get('mgh_mgn_managed_node_id') === (int)$ds_node->key, 'which is now linked to the host node');

// No placement anywhere: the node is keyed by its first public IPv4, the
// convention placement records use, and the record is minted under that.
$ds2_v4 = agent_channel_free_v4();
$ds2_v6 = '2001:db8:' . dechex(random_int(1, 65535)) . '::' . dechex(random_int(1, 65535));
$ds2_jr = new AgentJoinRequest();
$ds2_jr->set('ajr_source_ip', $ds2_v6);
$ds2_jr->set('ajr_addresses', '10.0.0.5,100.84.83.5,' . $ds2_v4 . ',' . $ds2_v6);
check(AgentChannelEndpoint::node_address_for_join($ds2_jr, $ds2_v6) === $ds2_v4, 'with no placement, the first PUBLIC IPv4 wins over a private one, a shared-range (Tailscale) one and the IPv6 source', AgentChannelEndpoint::node_address_for_join($ds2_jr, $ds2_v6));
$ds3_jr = new AgentJoinRequest();
$ds3_jr->set('ajr_source_ip', $ds2_v6);
$ds3_jr->set('ajr_addresses', '10.0.0.5,' . $ds2_v6);
check(AgentChannelEndpoint::node_address_for_join($ds3_jr, $ds2_v6) === $ds2_v6, 'and with no public IPv4 at all, the source address');

section('A join with no node record is approved by making the record from the request');

$adopt_pair = sodium_crypto_sign_keypair();
$adopt_pub  = sodium_crypto_sign_publickey($adopt_pair);
$adopt_jr = new AgentJoinRequest();
$adopt_jr->set('ajr_claimed_name', 'agtest-Fresh Box.local');
$adopt_jr->set('ajr_public_key', base64_encode($adopt_pub));
$adopt_jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($adopt_pub));
$adopt_jr->set('ajr_source_ip', '203.0.113.77');
$adopt_jr->set('ajr_agent_version', '1.17.2');
$adopt_jr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$adopt_jr->save();
$made_join_requests[] = $adopt_jr->key;

check(AgentChannelEndpoint::isThisMachine('203.0.113.77') === false, 'A TEST-NET address is not this machine');
check(AgentChannelEndpoint::isThisMachine('127.0.0.1') === true, 'The loopback address is this machine');

// Only a host row the adoption MINTED is this test's to delete: place_node
// links an existing row at the same address when there is one (and, for a
// join, mints none — asserted below; the bookkeeping stays so a regression
// that mints one is cleaned up rather than left on the dev database).
$hosts_before = array_map('intval', $db->query('SELECT mgh_managed_host_id FROM mgh_managed_hosts')->fetchAll(PDO::FETCH_COLUMN));
$adopted = AgentChannelEndpoint::adoptJoin($adopt_jr);
$adopt_node = $adopted['node'];
$made_nodes[] = $adopt_node->key;
if ($adopt_node->get('mgn_mgh_managed_host_id') && !in_array((int)$adopt_node->get('mgn_mgh_managed_host_id'), $hosts_before, true)) {
	$made_hosts[] = (int)$adopt_node->get('mgn_mgh_managed_host_id');
}
$adopt_jr->load();
check($adopted['self'] === false, 'A join from elsewhere is not the plane itself');
check($adopt_node->get('mgn_name') === 'agtest-Fresh Box.local', 'The record is named what the machine called itself');
check($adopt_node->get('mgn_slug') === 'agtest-fresh-box-local', 'The slug is derived from that name', $adopt_node->get('mgn_slug'));
check($adopt_node->get('mgn_host') === '203.0.113.77', 'The host is the address the join came from');
check($adopt_node->get('mgn_site_url') === null || $adopt_node->get('mgn_site_url') === '', 'No site URL is invented for a machine that did not say one');
check((bool)$adopt_node->get('mgn_enabled') === true, 'The record is enabled: the agent is what makes it manageable');
check($adopt_node->get('mgn_agent_public_key') === base64_encode($adopt_pub), 'Approval bound the requesting key to the new record');
check($adopt_jr->get('ajr_status') === AgentJoinRequest::STATUS_APPROVED
	&& (int)$adopt_jr->get('ajr_mgn_managed_node_id') === (int)$adopt_node->key, 'The request records the node it made');
check(empty($adopt_node->get('mgn_mgh_managed_host_id')), 'A bare machine joining is only a node: no placement (host) row is minted for it');
check(count(array_map('intval', $db->query('SELECT mgh_managed_host_id FROM mgh_managed_hosts')->fetchAll(PDO::FETCH_COLUMN))) === count($hosts_before),
	'and the host table is exactly as it was');

$second = AgentChannelEndpoint::freeSlug('agtest-Fresh Box.local');
check($second === 'agtest-fresh-box-local-2', 'A second machine with the same name gets the next free slug', $second);

// A slug is unique among live nodes: a removed node's is free again (B52).
$gone = new ManagedNode(NULL);
$gone->set('mgn_name', harness_fixture_name('slug reuse'));
$gone->set('mgn_slug', 'harnesstest-slug-reuse');
$gone->set('mgn_host', '203.0.113.81');
$gone->set('mgn_uptime_enabled', false);
$gone->save();
$made_nodes[] = $gone->key;
$db->prepare('UPDATE mgn_managed_nodes SET mgn_delete_time = now() WHERE mgn_managed_node_id = ?')->execute(array($gone->key));
check(AgentChannelEndpoint::freeSlug('harnesstest slug reuse') === 'harnesstest-slug-reuse', 'A removed node\'s slug is free for a new one');
$again = new ManagedNode(NULL);
$again->set('mgn_name', harness_fixture_name('slug reuse'));
$again->set('mgn_slug', 'harnesstest-slug-reuse');
$again->set('mgn_host', '203.0.113.82');
$again->set('mgn_uptime_enabled', false);
$why = '';
try {
	$again->save();
	$made_nodes[] = $again->key;
} catch (Exception $e) {
	$why = $e->getMessage();
}
check($why === '' && $again->key, 'and a new node takes it: the database holds the slug unique among live nodes only (B52)', $why);

// A join that says it runs in a container makes a container site, grouped on
// its Docker host's record (minted when none exists).
section('A join from inside a container is named and placed as a container site');
$ctr_pair = sodium_crypto_sign_keypair();
$ctr_pub  = sodium_crypto_sign_publickey($ctr_pair);
$ctr_jr = new AgentJoinRequest();
$ctr_jr->set('ajr_claimed_name', 'agtest-ctr');
$ctr_jr->set('ajr_public_key', base64_encode($ctr_pub));
$ctr_jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($ctr_pub));
$ctr_jr->set('ajr_source_ip', '203.0.113.79');
$ctr_jr->set('ajr_web_root', '/var/www/html/agtest-ctr/public_html');
$ctr_jr->set('ajr_container', true);
$ctr_jr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$ctr_jr->save();
$made_join_requests[] = $ctr_jr->key;
$hosts_before = array_map('intval', $db->query('SELECT mgh_managed_host_id FROM mgh_managed_hosts')->fetchAll(PDO::FETCH_COLUMN));
$ctr_adopted = AgentChannelEndpoint::adoptJoin($ctr_jr);
$ctr_node = new ManagedNode($ctr_adopted['node']->key, TRUE);
$made_nodes[] = $ctr_node->key;
$ctr_host_id = (int)$ctr_node->get('mgn_mgh_managed_host_id');
if ($ctr_host_id && !in_array($ctr_host_id, $hosts_before, true)) {
	$made_hosts[] = $ctr_host_id;
}
check($ctr_node->get('mgn_container_name') === 'agtest-ctr', 'The container is named for the site folder', (string)$ctr_node->get('mgn_container_name'));
check($ctr_host_id > 0 && (new ManagedHost($ctr_host_id, TRUE))->get('mgh_host') === '203.0.113.79', 'and the node is placed on the host record for its address');
check(ManagedNode::adopt_reported_container($ctr_node, true) === false, 'a node already named and placed is left alone');
// Named before placement existed, and never placed (getjoinery's docker-prod
// sites, B26): its agent's next claim places it on the record for its own
// address, and the machine there is named that record's agent from its own
// next host report.
$b26_addr = agent_channel_free_v4();
$b26_site = agent_channel_node('agtest-b26s-' . substr(bin2hex(random_bytes(4)), 0, 8));
$b26_site->set('mgn_host', $b26_addr);
$b26_site->set('mgn_container_name', 'agtestb26site');
$b26_site->set('mgn_web_root', '/var/www/html/agtestb26site/public_html');
$b26_site->save();
$made_nodes[] = $b26_site->key;
check(ManagedNode::adopt_reported_container($b26_site, true) === true, 'a named container node with no placement is placed on its agent\'s claim (B26)');
$b26_site->load();
$b26_rec_id = (int)$b26_site->get('mgn_mgh_managed_host_id');
if ($b26_rec_id) { $made_hosts[] = $b26_rec_id; }
check($b26_rec_id > 0 && (new ManagedHost($b26_rec_id, TRUE))->get('mgh_host') === $b26_addr, '  on the host record for its own address');
check(ManagedNode::adopt_reported_container($b26_site, true) === false, '  and the next claim changes nothing');
$b26_box = agent_channel_node('agtest-b26h-' . substr(bin2hex(random_bytes(4)), 0, 8));
$b26_box->set('mgn_host', $b26_addr);
$b26_box->save();
$made_nodes[] = $b26_box->key;
$b26_got = ManagedHost::link_host_node($b26_box);
check($b26_got !== null && (int)$b26_got->key === $b26_rec_id, '  and the machine at that address, no record\'s agent yet, is linked as its host');
check(ManagedNode::adopt_reported_container($ctr_adopted['node'], false) === false && ManagedNode::adopt_reported_container($ctr_adopted['node'], null) === false, 'a node that does not say container is never made one');
// The last site off a Docker host takes the empty group with it, and
// restoring the site puts it on a host record again.
$ctr_node->soft_delete();
check((new ManagedHost($ctr_host_id, TRUE))->get('mgh_delete_time') !== null, 'removing the last site on a Docker host retires its host record');
$ctr_node = new ManagedNode($ctr_node->key, TRUE);
$ctr_node->undelete();
$ctr_node = new ManagedNode($ctr_node->key, TRUE);
$ctr_host_again = (int)$ctr_node->get('mgn_mgh_managed_host_id');
if ($ctr_host_again && $ctr_host_again !== $ctr_host_id) { $made_hosts[] = $ctr_host_again; }
check($ctr_host_again > 0 && (new ManagedHost($ctr_host_again, TRUE))->get('mgh_delete_time') === null, 'restoring it places the site on a live host record again');
check(ManagedHost::retire_if_empty($ctr_host_again) === false, 'a host record that still has a site is not retired');

check(AgentChannelEndpoint::validation_error(['claimed_name' => 'x', 'agent_public_key' => 'k', 'container' => true], AgentChannelEndpoint::join_spec()) === null, 'the join spec accepts container');
check(AgentChannelEndpoint::validation_error(['claimed_name' => 'x', 'agent_public_key' => 'k', 'container' => 'yes'], AgentChannelEndpoint::join_spec()) !== null, 'and refuses a container that is not true or false');

try {
	AgentChannelEndpoint::adoptJoin($adopt_jr);
	check(false, 'An already-approved request cannot be adopted twice');
} catch (Exception $e) {
	check(strpos($e->getMessage(), 'no longer pending') !== false, 'An already-approved request cannot be adopted twice', $e->getMessage());
}

// The plane joining itself: a request from one of this machine's own addresses.
$self_pair = sodium_crypto_sign_keypair();
$self_pub  = sodium_crypto_sign_publickey($self_pair);
$self_jr = new AgentJoinRequest();
$self_jr->set('ajr_claimed_name', 'agtest-localhost');
$self_jr->set('ajr_public_key', base64_encode($self_pub));
$self_jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($self_pub));
$self_jr->set('ajr_source_ip', '127.0.0.1');
$self_jr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$self_jr->save();
$made_join_requests[] = $self_jr->key;

$own_url = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
$own_host = (string)parse_url($own_url, PHP_URL_HOST);
$hosts_before = array_map('intval', $db->query('SELECT mgh_managed_host_id FROM mgh_managed_hosts')->fetchAll(PDO::FETCH_COLUMN));
$self_adopted = AgentChannelEndpoint::adoptJoin($self_jr);
$self_node = $self_adopted['node'];
$made_nodes[] = $self_node->key;
if ($self_node->get('mgn_mgh_managed_host_id') && !in_array((int)$self_node->get('mgn_mgh_managed_host_id'), $hosts_before, true)) {
	$made_hosts[] = (int)$self_node->get('mgn_mgh_managed_host_id');
}
check($self_adopted['self'] === true, 'A join from this machine\'s own address is the plane joining itself');
check($self_node->get('mgn_name') === $own_host, 'It is named for this site, not for what the machine called itself', $self_node->get('mgn_name'));
check($self_node->get('mgn_slug') === 'agtest-localhost', 'Its slug is the name it claimed (the site\'s name, or the slug a move carries), so a moved node keeps its backup folder name', $self_node->get('mgn_slug'));
check($self_node->get('mgn_site_url') === $own_url, 'It carries this site\'s URL, which is how the plane finds itself', (string)$self_node->get('mgn_site_url'));
check($self_node->get('mgn_host') === $own_host, 'Its host is this site\'s hostname');
check($self_node->get('mgn_web_root') === PathHelper::getRootDir(), 'Its web root is this site\'s');
check($self_node->get('mgn_agent_public_key') === base64_encode($self_pub), 'The key is bound the same way');

// An expired request is refused, not adopted.
$old_pair = sodium_crypto_sign_keypair();
$old_pub  = sodium_crypto_sign_publickey($old_pair);
$old_jr = new AgentJoinRequest();
$old_jr->set('ajr_claimed_name', 'agtest-late');
$old_jr->set('ajr_public_key', base64_encode($old_pub));
$old_jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($old_pub));
$old_jr->set('ajr_source_ip', '203.0.113.78');
$old_jr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$old_jr->save();
$made_join_requests[] = $old_jr->key;
$old_jr->set('ajr_create_time', gmdate('Y-m-d H:i:s', time() - AgentJoinRequest::TTL_SECONDS - 60));
$old_jr->save();
$old_jr->load();
try {
	AgentChannelEndpoint::adoptJoin($old_jr);
	check(false, 'An expired request is refused');
} catch (Exception $e) {
	check(strpos($e->getMessage(), 'expired') !== false, 'An expired request is refused, and says to run the join again', $e->getMessage());
}
$late_left = 0;
foreach (new MultiManagedNode(['slug' => 'agtest-late', 'deleted' => false]) as $x) { $late_left++; }
check($late_left === 0, 'A refused adoption makes no node record');

section('A join that names its web root makes a node that hosts a site');

// B20: a node made from a join had no web root, so it got no nightly backup
// and no recovery-key report, and Run backup refused it. Agent 1.44.0 names
// the site's public_html in its join.
$site_pair = sodium_crypto_sign_keypair();
$site_pub  = sodium_crypto_sign_publickey($site_pair);
$site_jr = new AgentJoinRequest();
$site_jr->set('ajr_claimed_name', 'agtest-site-joins');
$site_jr->set('ajr_public_key', base64_encode($site_pub));
$site_jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($site_pub));
$site_jr->set('ajr_source_ip', '203.0.113.79');
$site_jr->set('ajr_agent_version', '1.44.0');
$site_jr->set('ajr_web_root', ManagedNode::valid_web_root('/var/www/html/agtest-site-joins/public_html'));
$site_jr->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
$site_jr->save();
$made_join_requests[] = $site_jr->key;
$site_jr->load();
check($site_jr->get('ajr_web_root') === '/var/www/html/agtest-site-joins/public_html', 'The request keeps the web root it named');
$site_adopted = AgentChannelEndpoint::adoptJoin($site_jr);
$site_joined = $site_adopted['node'];
$made_nodes[] = $site_joined->key;
if ($site_joined->get('mgn_mgh_managed_host_id')) { $made_hosts[] = (int)$site_joined->get('mgn_mgh_managed_host_id'); }
$site_joined = new ManagedNode($site_joined->key, TRUE);
check($site_joined->get('mgn_web_root') === '/var/www/html/agtest-site-joins/public_html',
	'The node made from it carries that web root', (string)$site_joined->get('mgn_web_root'));
check($site_joined->hosts_site(), 'and hosts a site, so it is backed up and asked for its recovery key');
check(!$adopt_node->hosts_site(), 'A join that named none (an older agent) still makes a node with no site, as before');

check(ManagedNode::valid_web_root('/var/www/html/x/public_html/../../etc') === null
	&& ManagedNode::valid_web_root('public_html') === null,
	'A malformed web root is no web root: intake stores nothing, and the join itself still stands');

section('A rejection is reversible for a day: reopen puts the same key back in front of the operator');
// keyless10, 2026-09-07: one wrong click rejected the container's join and
// nothing could take it back — the plane answered "rejected" forever and the
// agent threw its key away. Now the row is listed as recently rejected, reopen
// makes it pending with a fresh clock, and the agent (which keeps its key and
// keeps asking) sees pending on its next ask.
$re_pair = sodium_crypto_sign_keypair();
$re_pub  = sodium_crypto_sign_publickey($re_pair);
$re_jr = new AgentJoinRequest();
$re_jr->set('ajr_claimed_name', 'agtest-reopen');
$re_jr->set('ajr_public_key', base64_encode($re_pub));
$re_jr->set('ajr_fingerprint', AgentJoinRequest::fingerprint($re_pub));
$re_jr->set('ajr_source_ip', '203.0.113.99');
$re_jr->set('ajr_status', AgentJoinRequest::STATUS_REJECTED);
$re_jr->save();
$made_join_requests[] = $re_jr->key;
$listed = array_map(function ($r) { return (int)$r->key; }, AgentJoinRequest::recently_rejected());
check(in_array((int)$re_jr->key, $listed, true), 'a request rejected today is listed as recently rejected');
$pending_ids = array_map(function ($r) { return (int)$r->key; }, AgentJoinRequest::pending());
check(!in_array((int)$re_jr->key, $pending_ids, true), 'and is not pending while rejected');
$re_jr->reopen();
$re_jr->load();
check($re_jr->get('ajr_status') === AgentJoinRequest::STATUS_PENDING && !$re_jr->is_expired(),
	'reopen makes it pending again with a fresh clock');
$pending_ids = array_map(function ($r) { return (int)$r->key; }, AgentJoinRequest::pending());
check(in_array((int)$re_jr->key, $pending_ids, true), 'so it is back in the pending list, same key, same fingerprint');
$listed = array_map(function ($r) { return (int)$r->key; }, AgentJoinRequest::recently_rejected());
check(!in_array((int)$re_jr->key, $listed, true), 'and no longer among the rejected');
$old_reject = new AgentJoinRequest();
$old_reject->set('ajr_claimed_name', 'agtest-reopen-old');
$old_reject->set('ajr_public_key', base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())));
$old_reject->set('ajr_fingerprint', 'old');
$old_reject->set('ajr_source_ip', '203.0.113.98');
$old_reject->set('ajr_status', AgentJoinRequest::STATUS_REJECTED);
$old_reject->save();
$made_join_requests[] = $old_reject->key;
$db->prepare("UPDATE ajr_agent_join_requests SET ajr_update_time = ?, ajr_create_time = ? WHERE ajr_agent_join_request_id = ?")
	->execute([gmdate('Y-m-d H:i:s', time() - 3 * 86400), gmdate('Y-m-d H:i:s', time() - 3 * 86400), $old_reject->key]);
$listed = array_map(function ($r) { return (int)$r->key; }, AgentJoinRequest::recently_rejected());
check(!in_array((int)$old_reject->key, $listed, true), 'a rejection older than a day is not offered for reopening');

// ---------------------------------------------------------------------------
section('A result is folded as it arrives, failed as much as completed, with no terminal codes');

// What a script primitive's colour output looks like on the wire: the node's
// words in data.output, the escapes as raw ESC bytes.
$esc = "\x1b";
$verify_node = agent_channel_node('agtest-verify-' . substr(bin2hex(random_bytes(4)), 0, 8));
$made_nodes[] = $verify_node->key;

$running_job = function ($type) use ($verify_node, $db) {
	$j = ManagementJob::createPrimitiveJob($verify_node->key, $type, $type, [], null);
	$db->prepare("UPDATE mjb_management_jobs SET mjb_status='running', mjb_started_time=now() WHERE mjb_management_job_id=?")
		->execute([$j->key]);
	$j->load();
	return $j;
};

$coloured = "VERIFY_RESULT=fail\nVERIFY_LEVEL=3\nVERIFY_RUN=chain-20260922_184000/3\nVERIFY_RUN_TIME=2026-09-22 18:40:00\n"
	. "VERIFY_REASON=replaying the files into scratch failed: {$esc}[0;34m[INFO]{$esc}[0m Applying files-0003.tar.gz.enc (4/4) | "
	. "{$esc}[0;31m[ERROR]{$esc}[0m Failed applying files-0003.tar.gz.enc (exit 2).\n";
$vjob = $running_job('verify_backup');
AgentChannelEndpoint::record_result($verify_node, $vjob, [
	'status' => 'failed',
	'data'   => ['output' => $coloured, 'exit_code' => 1],
	'log'    => "{$esc}[0;31m[ERROR]{$esc}[0m verify failed\n",
	'refusal_reason' => "{$esc}[1mexit status 1{$esc}[0m",
]);
$vjob->load();
$verify_node->load();
check($vjob->get('mjb_status') === 'failed' && (string)$vjob->get('mjb_result') !== '',
	'A failed verify is processed the moment its result arrives, not on the next dashboard view',
	var_export($vjob->get('mjb_result'), true));
check($verify_node->get('mgn_backup_verify_outcome') === 'fail',
	'and the node card reads the failure at once, not the last pass',
	var_export($verify_node->get('mgn_backup_verify_outcome'), true));
$msg = (string)$verify_node->get('mgn_backup_verify_message');
check(strpos($msg, 'Failed applying files-0003') !== false && strpos($msg, '[ERROR]') !== false,
	'The node\'s own words reach the card', $msg);
$vresult = json_decode((string)$vjob->get('mjb_result'), true);
foreach (['mgn_backup_verify_message' => $msg,
          'mjb_result'        => is_array($vresult) ? (string)($vresult['message'] ?? '') : '',
          'mjb_output'        => (string)$vjob->get('mjb_output'),
          'mjb_error_message' => (string)$vjob->get('mjb_error_message')] as $field => $text) {
	check($text !== '' && strpos($text, $esc) === false && strpos($text, '\u001b') === false && strpos($text, '[0;3') === false,
		"No terminal code survives into $field", json_encode($text));
}
check($vjob->get('mjb_error_message') === 'exit status 1', 'The failure reason is kept, without its escapes',
	var_export($vjob->get('mjb_error_message'), true));

// A refusal is recorded as 'failed' and folded the same way.
$rjob = $running_job('verify_backup');
AgentChannelEndpoint::record_result($verify_node, $rjob, ['status' => 'refused', 'refusal_reason' => 'no such primitive']);
$rjob->load();
$verify_node->load();
check($rjob->get('mjb_status') === 'failed' && $rjob->get('mjb_agent_outcome') === 'refused' && (string)$rjob->get('mjb_result') !== '',
	'A refused verify is folded as it arrives too', var_export($rjob->get('mjb_result'), true));
check(strpos((string)$verify_node->get('mgn_backup_verify_message'), 'no such primitive') !== false,
	'with the node\'s reason on the card', (string)$verify_node->get('mgn_backup_verify_message'));

// A completed one still is, and a type with no processor is left alone.
$cjob = $running_job('verify_backup');
AgentChannelEndpoint::record_result($verify_node, $cjob, ['status' => 'completed', 'data' => ['output' =>
	"VERIFY_RESULT=pass\nVERIFY_LEVEL=2\nVERIFY_RUN=chain-20260922_184000/3\nVERIFY_RUN_TIME=2026-09-22 18:40:00\nVERIFY_ARTIFACTS=4\n"]]);
$verify_node->load();
check($verify_node->get('mgn_backup_verify_outcome') === 'pass', 'A completed verify is folded as it arrives',
	var_export($verify_node->get('mgn_backup_verify_outcome'), true));
check(!in_array('no_such_job_type', JobResultProcessor::processable_types(), true), 'the unhandled type used below has no processor');
$ujob = $running_job('no_such_job_type');
AgentChannelEndpoint::record_result($verify_node, $ujob, ['status' => 'failed']);
$ujob->load();
check($ujob->get('mjb_status') === 'failed' && $ujob->get('mjb_result') === null,
	'A failed job of a type with no processor is recorded and left unprocessed, as the sweep would leave it');

// The stripper on its own: every string anywhere in the data, nothing else touched.
$clean = AgentChannelEndpoint::strip_terminal_codes(['a' => "{$esc}[0;34mblue{$esc}[0m", 'n' => 3,
	'deep' => ['b' => "{$esc}]0;title\x07x{$esc}(By"], 'plain' => 'é [0;34m stays']);
check($clean === ['a' => 'blue', 'n' => 3, 'deep' => ['b' => 'xy'], 'plain' => 'é [0;34m stays'],
	'CSI, OSC and character-set escapes go; integers, UTF-8 and escape-free text stay as they were', json_encode($clean));

section('Cleanup');

// Hosts first: mgh_mgn_managed_node_id points at a node, so a host row still
// naming one blocks that node's delete. Jobs likewise (mjb_mgn_managed_node_id is a
// real foreign key) — a cleanup that half-works leaves the next run to trip
// over what this one made.
foreach ($made_hosts as $id) {
	$db->prepare('DELETE FROM mgh_managed_hosts WHERE mgh_managed_host_id = ?')->execute([$id]);
}
foreach ($made_nodes as $id) {
	$db->prepare('DELETE FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ?')->execute([$id]);
	$db->prepare('DELETE FROM sps_storage_spaces WHERE sps_mgn_managed_node_id = ?')->execute([$id]);
	$db->prepare('DELETE FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?')->execute([$id]);
}
foreach ($made_join_requests as $id) {
	$db->prepare('DELETE FROM ajr_agent_join_requests WHERE ajr_agent_join_request_id = ?')->execute([$id]);
}
$left = (int)$db->query('SELECT count(*) FROM mgn_managed_nodes WHERE mgn_slug LIKE \'agtest-%\'')->fetchColumn();
check($left === 0, 'Every node this test created is gone', $left . ' left');
$left_jr = (int)$db->query('SELECT count(*) FROM ajr_agent_join_requests WHERE ajr_claimed_name LIKE \'agtest-%\'')->fetchColumn();
check($left_jr === 0, 'Every join request this test created is gone', $left_jr . ' left');

harness_finish();
