<?php
/** @joinery-test
 * name: job_command_builder
 * tier: db
 * env: dev-only
 * needs: [site-data]
 * covers: [maintenance_scripts/sysadmin_tools/restore_database.sh]
 */
/**
 * JobCommandBuilder — the commands the management node sends to production nodes.
 *
 * Everything this class emits is executed as root, over SSH, on a live server.
 * Two properties therefore matter more than anything else it does.
 *
 * The first is that a value carried into a command cannot stop being a value. A
 * node slug, a domain, a backup path and a relay tenant name all arrive from a
 * form or a database row, and a builder that pastes one into a command string
 * unquoted turns a text field into a root shell on every managed node. These
 * tests push shell metacharacters through every builder that accepts input and
 * assert the payload survives only as an inert argument.
 *
 * The second is that a command has to actually address what it means to. The
 * failure mode here is quiet in a way injection is not: escapeshellarg returns
 * its value WITH quotes, so interpolating it inside an already-quoted shell
 * string embeds those quotes in the path. The command then runs, touches
 * nothing, and reports success. Paths built that way are asserted to be free of
 * stray quotes.
 *
 * Nothing here executes a command. The builders are pure — they return step
 * arrays — so the emitted text is inspected directly. Where a payload's
 * inertness is the claim, it is checked by running the fragment through a real
 * shell in a temporary directory and confirming the payload did not fire.
 *
 * Sections: transport gating; input refusals; shell safety; path construction;
 * step structure; teardown phase.
 *
 * Run: php plugins/server_manager/tests/job_command_builder_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));

/** A node fixture. Defaults give it SSH but no API credentials. */
// Every agent at the version floor stores offloaded files, so a project
// backup_run reads the node's backup storage for the newest index. No test
// here reaches real storage: an empty listing stands in unless a section
// sets its own, and a section that is done with its own puts this back.
JobCommandBuilder::set_shelf_listing_for_tests(array());
harness_defer(function () { JobCommandBuilder::set_shelf_listing_for_tests(null); });

/** Every word this plane has a primitive builder for, as a node would report them. */
function jcb_current_vocabulary() {
	$words = array();
	foreach (get_class_methods('JobCommandBuilder') as $m) {
		if (preg_match('/^build_([a-z0-9_]+)_primitive$/', $m, $mm)) { $words[] = $mm[1]; }
	}
	sort($words);
	return implode(',', $words);
}

function jcb_node(array $fields = array()) {
	// backup_target_id: the node backs up to that target (its active storage space there).
	$target_id = (int)($fields['backup_target_id'] ?? 0);
	unset($fields['backup_target_id']);
	$node = new ManagedNode(NULL);
	// Eight bytes: these three suites (job_command_builder, node_install_states,
	// target_location_rules) name nodes in one space, 'harnesstest-' + suffix,
	// and run side by side. Three bytes collided on the unique slug.
	$suffix = bin2hex(random_bytes(8));
	$node->set('mgn_name', harness_fixture_name('Node ' . $suffix));
	$node->set('mgn_slug', 'harnesstest-' . $suffix);
	$node->set('mgn_host', '192.0.2.10');
	$node->set('mgn_ssh_user', 'root');
	$node->set('mgn_ssh_key_path', '/home/user1/.ssh/id_ed25519_claude');
	// A node the last status check found holding a VERIFIED recovery key of its
	// own. That is the ordinary state of a managed node and the precondition for
	// every backup job, since backups seal to the node's key and nothing is
	// supplied from here — so it belongs in the fixture rather than in each test
	// that happens to build a backup.
	$node->set('mgn_last_status_data', json_encode(array('backup_recovery_state' => 'proven')));
	$node->set('mgn_backup_recovery_fpr', str_repeat('c3', 32));
	// A paired node is a CURRENT one unless the test says otherwise: an agent
	// at the version floor that reports every word this plane can build. Below
	// the floor, or with an empty report, a node is offered apply_update only
	// (AgentVocabulary), and the tests that are about that say so.
	if (!empty($fields['mgn_agent_public_key'])) {
		$node->set('mgn_agent_version', AgentVocabulary::FLOOR);
		$node->set('mgn_agent_primitives', jcb_current_vocabulary());
	}
	// And its site runs a release that backs up through the broker.
	$node->set('mgn_joinery_version', JobCommandBuilder::BROKER_MIN_CORE_VERSION);
	foreach ($fields as $k => $v) {
		$node->set($k, $v);
	}
	$node->save();
	$node->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
	if ($target_id) {
		jcb_space($node, $target_id);
	}
	return $node;
}

/** The node's active storage space on a target, cleaned up after the run. */
function jcb_space(ManagedNode $node, int $target_id): StorageSpace {
	$space = StorageSpace::open(new BackupTarget($target_id, TRUE), StorageSpace::OWNER_NODE, (int)$node->key,
		(string)$node->get('mgn_slug'));
	harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $space->key);
	return $space;
}

// The fixture address gets its placement record here, once, registered for
// cleanup. A builder that places a container mints one at an address that has
// none, and a row minted mid-test is never registered, so it outlived the run
// as a 192.0.2.10 host on the dashboard. Every later
// container at the address links to this row (oldest live row wins), and a
// leaked row from an earlier run is the one linked and reclaimed.
$fixture_host = ManagedHost::ensure_for_node(jcb_node());
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $fixture_host->key);

/** Flatten the cmd text out of a step array. */
function jcb_cmds($steps) {
	$out = array();
	foreach ($steps as $step) {
		if (isset($step['cmd'])) { $out[] = $step['cmd']; }
	}
	return implode("\n", $out);
}

/**
 * Run a command fragment in a throwaway directory with a canary file present,
 * and report whether the payload fired. Proves inertness rather than asserting
 * it from the shape of the string.
 */
function jcb_payload_fired($cmd, $dir) {
	@unlink($dir . '/CANARY_FIRED');
	// Neutralise anything that would touch the real system: the fragment is run
	// with a stub PATH entry set so only the canary is observable. The stubs
	// matter for speed as well as safety — a real ssh against the fixture's
	// TEST-NET host would block for its full ConnectTimeout per fragment.
	$wrapped = 'cd ' . escapeshellarg($dir)
		. ' && export PATH=' . escapeshellarg($dir . '/stub-bin') . ':"$PATH"'
		. ' && { ' . $cmd . ' ; } >/dev/null 2>&1';
	@shell_exec($wrapped);
	$fired = file_exists($dir . '/CANARY_FIRED');
	@unlink($dir . '/CANARY_FIRED');
	return $fired;
}

$tmpdir = sys_get_temp_dir() . '/jcb_test_' . bin2hex(random_bytes(4));
@mkdir($tmpdir, 0777, true);
// Inert shims for the network binaries a fragment may invoke (see
// jcb_payload_fired). Exit 255 mirrors ssh's own connection-failure code.
@mkdir($tmpdir . '/stub-bin', 0777, true);
foreach (array('ssh', 'scp') as $stub) {
	file_put_contents($tmpdir . '/stub-bin/' . $stub, "#!/bin/sh\nexit 255\n");
	@chmod($tmpdir . '/stub-bin/' . $stub, 0755);
}
harness_defer(function () use ($tmpdir) {
	// Recurse: the path-construction section creates a sites-enabled/ subtree,
	// and a flat unlink+rmdir leaves the whole directory behind.
	$rm = function ($path) use (&$rm) {
		foreach (glob($path . '/*') as $f) {
			is_dir($f) ? $rm($f) : @unlink($f);
		}
		@rmdir($path);
	};
	$rm($tmpdir);
});

// The payload writes a canary if the shell ever evaluates it as code.
$PAYLOAD = '; touch CANARY_FIRED; #';
$SUBSHELL = '$(touch CANARY_FIRED)';
$BACKTICK = '`touch CANARY_FIRED`';

$ssh_node = jcb_node();
$api_node = jcb_node(array(
	'mgn_api_public_key' => 'pub_' . bin2hex(random_bytes(4)),
	'mgn_api_secret_key' => 'sec_' . bin2hex(random_bytes(4)),
	'mgn_site_url'       => 'https://192.0.2.11',
));
$bare_node = jcb_node(array('mgn_ssh_key_path' => '', 'mgn_ssh_user' => ''));

// ---------------------------------------------------------------------------
section('Transport gating');

check(JobCommandBuilder::has_ssh($ssh_node), 'a node with host, user and key has SSH');
check(!JobCommandBuilder::has_ssh($bare_node), 'a node missing its key does not have SSH');
check(!JobCommandBuilder::has_api_creds($ssh_node), 'a node without API keys has no API credentials');
check(JobCommandBuilder::has_api_creds($api_node), 'a node with keys and a site URL has API credentials');

// has_api_creds needs all three; any one missing disqualifies it.
$partial = jcb_node(array(
	'mgn_api_public_key' => 'pub_only',
	'mgn_site_url'       => 'https://192.0.2.12',
));
check(!JobCommandBuilder::has_api_creds($partial),
	'API credentials require the secret key too, not just a public key and URL');

$transports = JobCommandBuilder::transports_for('check_status');
check(in_array('primitive', $transports) && !in_array('api', $transports)
		&& in_array('probe', $transports) && !in_array('ssh', $transports),
	'check_status reports agent and probe transports, and neither api nor SSH',
	implode(',', $transports));
check(JobCommandBuilder::transports_for('no_such_operation') === array(),
	'an unimplemented operation reports no transports');

check(!JobCommandBuilder::can_run($ssh_node, 'list_backups'),
	'SSH credentials alone run nothing with a variant builder — no _ssh variant remains');
check(!JobCommandBuilder::can_run($ssh_node, 'check_status'),
	'but not check_status, which has nothing on that node to reach or probe');
check(!JobCommandBuilder::can_run($bare_node, 'check_status'),
	'a node with neither transport cannot run anything');
check(!JobCommandBuilder::can_run($ssh_node, 'no_such_operation'),
	'no node can run an operation with no implementation');

// The disabled-button tooltip has to say something true, since it is the only
// explanation an admin gets for why an action is greyed out.
$why = JobCommandBuilder::why_cannot_run($bare_node, 'check_status');
check(strpos($why, 'no health check URL or port to probe') !== false,
	'the refusal reason names what is actually missing', $why);
check(strpos($why, 'no SSH implementation exists') === false,
	'and does not report the absence of a transport being retired as a shortfall', $why);
// API credentials are no longer a transport, so their absence is not a reason
// an action is greyed out and must not be offered as one — it would send an
// admin off to configure something that would change nothing.
check(strpos($why, 'API') === false,
	'the refusal reason says nothing about API credentials, which no job uses', $why);
$why = JobCommandBuilder::why_cannot_run($ssh_node, 'no_such_operation');
check(strpos($why, 'no implementation') !== false,
	'an unimplemented operation says so rather than blaming the node', $why);

// ---------------------------------------------------------------------------
section('Input refusals');

// A node with no transport at all cannot have a job built for it silently.
$threw = false;
try {
	JobCommandBuilder::build_list_backups($bare_node);
} catch (Exception $e) { $threw = true; }
check($threw, 'building a job for a node with no transport throws rather than emitting nothing');

// ---------------------------------------------------------------------------
section('Shell safety');

// Every builder that accepts free-form input gets the payload pushed through it.
// The claim is not "the string is absent" — it should survive, quoted — but that
// a shell evaluating the emitted command never executes it.
$cases = array();




foreach ($cases as $label => $cmd) {
	check(strpos($cmd, 'CANARY_FIRED') !== false,
		$label . ': the payload is carried through rather than stripped',
		'a builder that silently dropped input would pass an inertness check for the wrong reason');
}

// Now prove inertness by running the emitted text. The commands reference
// remote tooling that does not exist here, which is fine: the question is only
// whether the payload's touch executes.
foreach ($cases as $label => $cmd) {
	check(!jcb_payload_fired($cmd, $tmpdir),
		$label . ': the payload does not execute',
		'emitted: ' . substr(preg_replace('/\s+/', ' ', $cmd), 0, 160));
}

// ---------------------------------------------------------------------------
section('Local backup delete: a name, never a path');

// The node deletes inside its own compiled-in backup directory; the plane can
// only NAME a file. The legacy caller passes local_path, so the basename must
// be taken from it — a full path crossing the wire would reopen the plane's
// ability to point rm at anything.
$del_paired = jcb_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x05", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));
$del_built = JobCommandBuilder::build_delete_backup($del_paired,
	array('target' => 'local', 'local_path' => '/backups/auto_pre_install_x.sql.gz'));
check(($del_built['primitive'] ?? '') === 'delete_backup',
	'a paired node deletes a local backup as a primitive');
check(($del_built['params']['filename'] ?? '') === 'auto_pre_install_x.sql.gz',
	'the filename is the basename of the caller-supplied path');
check(strpos((string)json_encode($del_built), '/backups/') === false,
	'no path crosses to the node');

// ---------------------------------------------------------------------------
section('No install over SSH: the release stream, and the builders that are gone');

// A server this management node makes installs itself from its first boot
// (SiteRolloutPayload; site_rollout_payload_test covers the script). What the
// install shared with the builders stays here.
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/SmSecretRedactor.php'));
$old_key = bin2hex(random_bytes(24));
$old_style = "./install.sh -y -q site --docker 'oldclone' - 'oldclone.example.com' --clone-key='" . $old_key . "'";
$shown = SmSecretRedactor::redact($old_style);
check(strpos($shown, $old_key) === false && strpos($shown, '--clone-key=') !== false,
	'a clone command stored on this plane is still redacted on display', substr($shown, strpos($shown, '--clone-key='), 40));

// B38: a plane that serves no releases (built from one, never published from)
// sends its servers to where it takes its own; one that publishes keeps them.
$p = 'https://mgr-a.example.net';
check(ReleaseStream::choose($p, true, false, 'https://getjoinery.com', false) === $p,
	'a plane that serves releases is its servers\' stream');
check(ReleaseStream::choose($p, true, false, 'https://getjoinery.com', false, '0.8.487') === $p,
	'and a version it lacks is not passed upstream: its numbers name its own builds');
check(ReleaseStream::choose($p, false, false, 'https://getjoinery.com/', false) === 'https://getjoinery.com',
	'a plane that serves none: its own upgrade source');
check(ReleaseStream::choose($p, false, false, 'getjoinery.com', false, '0.8.487') === 'https://getjoinery.com',
	'pinned too, and a bare host is given its scheme');
check(ReleaseStream::choose($p, false, false, '', false) === $p && ReleaseStream::choose($p, false, false, 'https://x.example', true) === $p,
	'with no upstream (or as the origin) it stays the plane, and the preflight says what is missing');
check(ReleaseStream::serves_releases() === (count(glob(PathHelper::getSiteRoot() . '/static_files/joinery-core-*.tar.gz') ?: array()) > 0),
	'serves_releases reads this site\'s own published archives');

// The builders SSH used to own are gone, not stubbed.
foreach (array('build_provision_ssl', 'build_enable_agent', 'build_discover_nodes', 'ssh_prefix',
	'proto_patch_cmd', 'sudo_prefix', 'get_db_credentials_script', 'build_install_node', 'build_retire_install_password',
	'keep_root_login_flag', 'build_disable_root_login', 'build_disable_root_login_primitive', 'disable_root_login_refusal') as $gone) {
	check(!method_exists('JobCommandBuilder', $gone), $gone . ' no longer exists');
}

// A certificate for a container is issued on its HOST: the builder resolves
// the issuer, and refuses by name when the host has no paired agent.
$cert_host_node = jcb_node(array('mgn_host' => '192.0.2.77',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,provision_certificate,decommission_site'));
$cert_host = ManagedHost::ensure_for_node($cert_host_node);
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $cert_host->key);
$cert_container = jcb_node(array('mgn_host' => '192.0.2.77', 'mgn_container_name' => 'certsite',
	'mgn_web_root' => '/var/www/html/certsite/public_html', 'mgn_site_url' => 'https://cert.example.com'));
ManagedHost::ensure_for_node($cert_container);
$cert_threw = '';
try { JobCommandBuilder::certificate_issuer_for($cert_container); }
catch (Exception $e) { $cert_threw = $e->getMessage(); }
check(strpos($cert_threw, 'host') !== false && strpos($cert_threw, 'Pair') !== false,
	'a container on a host with no paired host agent has no issuer, and the refusal says to pair the host', $cert_threw);
$cert_host->set('mgh_mgn_managed_node_id', $cert_host_node->key);
$cert_host->save();
$issuer = JobCommandBuilder::certificate_issuer_for($cert_container);
check((int)$issuer->key === (int)$cert_host_node->key, 'once the host agent is linked, the host node is the issuer');
$cert_built = JobCommandBuilder::build_provision_certificate($cert_container, array('domain' => 'Cert.Example.com'));
check(($cert_built['primitive'] ?? '') === 'provision_certificate'
	&& ($cert_built['params']['domain'] ?? '') === 'cert.example.com',
	'the envelope names the site\'s domain, lowercased');
check((int)JobCommandBuilder::certificate_issuer_for($cert_host_node)->key === (int)$cert_host_node->key,
	'a bare-metal node with the primitive is its own issuer');

// The compiled-names settings writer.
$arm_paired = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'fleet_enroll'));
$fe_built = JobCommandBuilder::build_fleet_enroll($arm_paired, array(
	'service_url' => 'https://operator.example.com', 'public_key' => 'public_abcdefgh12345678', 'secret_key' => 'secret_abcdefgh12345678'));
check(($fe_built['primitive'] ?? '') === 'fleet_enroll' && count($fe_built['params']) === 3,
	'fleet_enroll carries the three values and nothing else', json_encode($fe_built));
foreach (array(
	array('service_url' => 'http://operator.example.com', 'public_key' => 'public_abcdefgh12345678', 'secret_key' => 'secret_abcdefgh12345678'),
	array('service_url' => 'https://operator.example.com', 'public_key' => 'public_' . $PAYLOAD, 'secret_key' => 'secret_abcdefgh12345678'),
	array('service_url' => 'https://operator.example.com', 'public_key' => 'public_abcdefgh12345678', 'secret_key' => 'nope'),
) as $bad) {
	$threw = false;
	try { JobCommandBuilder::build_fleet_enroll($arm_paired, $bad); } catch (Exception $e) { $threw = true; }
	check($threw, 'fleet_enroll refuses a value outside the platform\'s shapes');
}

// ---------------------------------------------------------------------------
section('Step structure');

// check_status has no SSH implementation at all. A node with no agent, no API
// and nothing to probe cannot be asked, and must say so rather than emit a job.
$threw = '';
try { JobCommandBuilder::build_check_status($ssh_node); }
catch (Exception $e) { $threw = $e->getMessage(); }
check($threw !== '', 'check_status refuses a node it has no way to reach');
check(strpos($threw, 'SSH') === false,
	'and does not blame SSH, which is no longer a transport for it', $threw);

// A node that publishes a health document is reached by reading it.
$probe_node = jcb_node(array(
	'mgn_health_check_url'    => 'https://192.0.2.12/health',
	'mgn_skip_joinery_checks' => true,
));
$built = JobCommandBuilder::build_check_status($probe_node);
check(is_array($built) && ($built['probe'] ?? '') === 'check_status',
	'a probe-only node gets a probe envelope, not a step list',
	var_export($built, true));
check(in_array('probe', JobCommandBuilder::transports_for('check_status'), true),
	'check_status advertises the probe transport');
check(!in_array('ssh', JobCommandBuilder::transports_for('check_status'), true),
	'check_status advertises no SSH transport');
check(JobCommandBuilder::can_run($probe_node, 'check_status'),
	'and the action is offered on that node');

// A node with neither a paired agent nor API credentials gets a refusal that
// names both, never an empty job the dispatcher would treat as completed.
$lb_threw = '';
try { JobCommandBuilder::build_list_backups($ssh_node); }
catch (Exception $e) { $lb_threw = $e->getMessage(); }
check(strpos($lb_threw, 'no agent connected') !== false,
	'a node with SSH credentials alone is refused a listing — SSH is not a transport',
	$lb_threw);

// The per-file backup actions are primitive-only: an unpaired node is refused
// at build time with the fix in the message, never handed dead SSH steps.
$db_threw = '';
try { JobCommandBuilder::build_delete_backup($ssh_node, array('local_path' => '/backups/x.sql.gz')); }
catch (Exception $e) { $db_threw = $e->getMessage(); }
check(strpos($db_threw, 'no agent connected') !== false,
	'an unpaired node is refused delete_backup, saying it has no agent', $db_threw);

$ub_threw = '';
try { JobCommandBuilder::build_upload_backup($ssh_node, array('filename' => 'x.sql.gz')); }
catch (Exception $e) { $ub_threw = $e->getMessage(); }
check(strpos($ub_threw, 'paired agent') !== false,
	'an unpaired node is refused upload_backup and told to pair', $ub_threw);

section('Plugin installers');

// Primitive only: the node derives its own site root and reads its own DB
// credentials, so the job carries no parameters at all — nothing the plane
// sends can influence what runs.
$installer_paired = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/jeremytunnell/public_html',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x08", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));
$pi_built = JobCommandBuilder::build_run_plugin_installers($installer_paired);
check(($pi_built['primitive'] ?? '') === 'run_plugin_installers',
	'a paired node runs the installers as a primitive');
check(($pi_built['params'] ?? null) === array(),
	'the primitive carries no parameters', json_encode($pi_built));

// An unpaired node is refused at build time — the old SSH invocation is gone.
$threw = false;
try { JobCommandBuilder::build_run_plugin_installers($ssh_node); } catch (Exception $e) { $threw = true; }
check($threw, 'an unpaired node is refused run_plugin_installers at build time');

// update_database: the site's schema pass alone (agent 1.150.3). A name and
// nothing else; refused for a node whose agent lacks the word, for a machine
// with no site and for a copy.
$ud_node = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/jeremytunnell/public_html',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x08", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,apply_update,update_database'));
$ud_built = JobCommandBuilder::build_update_database($ud_node);
check($ud_built === array('primitive' => 'update_database', 'params' => array()),
	'update_database is a primitive that carries no parameters', json_encode($ud_built));
$ud_old = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/jeremytunnell/public_html',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x08", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,apply_update'));
$ud_why = '';
try { JobCommandBuilder::build_update_database($ud_old); } catch (Exception $e) { $ud_why = $e->getMessage(); }
check(strpos($ud_why, 'does not have that word yet (agent 1.150.3)') !== false,
	'a node whose agent lacks the word is refused, naming the release it arrives in', $ud_why);
$ud_copy = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/jeremytunnell/public_html', 'mgn_install_state' => 'copy',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x08", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,apply_update,update_database'));
$ud_why = '';
try { JobCommandBuilder::build_update_database($ud_copy); } catch (Exception $e) { $ud_why = $e->getMessage(); }
check(strpos($ud_why, 'is a copy of another site') !== false, 'a copy is refused a database update of its own', $ud_why);
$ud_switching = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/jeremytunnell/public_html', 'mgn_install_state' => 'switching',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x08", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,apply_update,update_database'));
$ud_why = '';
try { JobCommandBuilder::build_update_database($ud_switching); } catch (Exception $e) { $ud_why = $e->getMessage(); }
check(strpos($ud_why, 'is being switched over to its copy and is frozen') !== false && strpos($ud_why, 'is a copy of') === false,
	'a site being switched over is refused in its own words: it is the source, not a copy', $ud_why);
check(ManagementJob::PRIMITIVE_CLAIM_BUDGETS['update_database'] > 30 * 60,
	'its claim budget is above the agent\'s half-hour timeout');
// vault_unlocker_counts (agent 1.150.4): counts, a name and nothing else.
$vc_node = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/jeremytunnell/public_html',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x08", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,vault_unlocker_counts'));
check(JobCommandBuilder::build_vault_unlocker_counts($vc_node) === array('primitive' => 'vault_unlocker_counts', 'params' => array()),
	'vault_unlocker_counts travels as its name alone');
$vc_why = '';
try { JobCommandBuilder::build_vault_unlocker_counts($ud_old); } catch (Exception $e) { $vc_why = $e->getMessage(); }
check(strpos($vc_why, 'cannot count its vaults') !== false, 'a node whose agent lacks the word is refused', $vc_why);
check(SmActionLevels::level('node_detail', 'vault_unlocker_counts') === 7, 'the action is level 7, as the other reads');
check(SmActionLevels::level('node_detail', 'update_database') === 8, 'the action is level 8, as apply_update');

section('Restore jobs travel to the node, and refuse when they cannot');

// Restore moved to the agent channel on 2026-08-30
// (specs/restore_dispatch_approval_mechanism.md). The SSH steps this section
// used to compose are unreachable — the agent refuses ssh and scp by name — so
// composing them would produce a job that dies at its first step, during a
// restore. The entry point says what is actually wrong instead.
$restore_node = jcb_node(array(
	'mgn_web_root' => '/var/www/html/restoresite/public_html',
	'mgn_ssh_user' => 'root'));

$rp_threw = '';
try {
	JobCommandBuilder::build_restore_project($restore_node, array(
		'local_path' => '/backups/restoresite-2026-01-01-000000.tar.gz',
		'domain'     => 'restored.example.com',
	));
} catch (Exception $e) { $rp_threw = $e->getMessage(); }
check(strpos($rp_threw, 'no paired agent') !== false,
	'an unpaired node refuses a project restore, naming why', $rp_threw);
check(strpos($rp_threw, 'rebuild it from a backup') !== false,
	'and says what to do instead — a machine with no agent is rebuilt, not restored in place',
	$rp_threw);

// A paired node gets a primitive envelope, and the envelope carries a NAME.
$paired_restore = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/restoresite/public_html',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x01", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));
$rp_built = JobCommandBuilder::build_restore_project($paired_restore, array(
	'filename' => 'restoresite-2026-01-01-000000.tar.gz',
	'domain'   => 'restored.example.com',
));
check(($rp_built['primitive'] ?? '') === 'restore_project',
	'a paired node gets a primitive envelope');
check(!isset($rp_built['params']['domain']),
	'the domain does not travel — the node keeps its own identity, and a plane that could name '
	. 'one could redirect a restore onto a name of its choosing',
	json_encode($rp_built['params'] ?? null));

// WHAT WAS LOST WITH THE SSH STEPS, recorded rather than quietly dropped.
//
// The SSH job wrapped the restore in plane-side checks: "Verify restore" (the
// web root actually holds a serve.php), "Verify the site agrees with this
// machine", and "Verify the site is served" — the last of which exists because
// an HTTP-only check once passed comfortably while the site was answering on
// :80 under a container virtualhost with a valid certificate sitting unused.
//
// A primitive runs ONE script, so there is nowhere to hang those. The reconcile
// half moved into the scripts (restore_project.sh 1.4.0, restore_chain.sh both
// call reconcile_site.sh), but nothing proves afterwards that the site came
// back up. This is an assurance gap, not a data-safety one, and it needs a
// decision rather than a quiet fix — a probe inside the restore script would
// fail good restores whenever SSL or DNS was not yet settled.
harness_skip('a restore proves the site is served afterwards',
	'the SSH path checked it plane-side and the primitive path has nowhere to; '
	. 'see specs/restore_dispatch_approval_mechanism.md');

section('Chain restore: the fleet backups are restorable at all');

// The manager backup profile writes CHAINS, not standalone archives. Without a
// chain restore job the backups every scheduled run uploads could not be
// restored from the dashboard.
// Paired, because that is the only way a chain restore travels now.
$chain_node = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/chainsite/public_html',
	'mgn_slug'             => 'chainsite',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x02", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));

$chain_threw = '';
try {
	JobCommandBuilder::build_restore_chain($chain_node, array(
		'chain_id' => 'not-a-chain-id', 'domain' => 'chain.example.com'));
} catch (Exception $e) { $chain_threw = $e->getMessage(); }
check(strpos($chain_threw, 'chain id') !== false,
	'a malformed chain id is refused, naming what was expected', $chain_threw);

// The shape of the job itself. A chain restore is now a primitive: the plane
// names the chain and the node resolves everything else inside its own store.
$chain_built = JobCommandBuilder::build_restore_chain($chain_node, array(
	'chain_id' => 'chain-20260807_231507',
	'domain'   => 'chain.example.com'));

check(($chain_built['primitive'] ?? '') === 'restore_chain',
	'a chain restore is a primitive envelope, not a list of steps');
check(($chain_built['params']['chain_id'] ?? '') === 'chain-20260807_231507',
	'it names the chain');
check(($chain_built['params']['project'] ?? '') === 'chainsite',
	'and the project, from this node\'s own recorded web root');

// The properties the six SSH steps used to carry, restated against what
// actually crosses now. Each of these was a thing the plane could say and no
// longer can.
$chain_json = (string)json_encode($chain_built);
check(strpos($chain_json, 'BackupRecoveryKey') === false
	&& strpos($chain_json, 'recovery_private') === false
	&& strpos($chain_json, 'key') === false,
	'no key of any kind travels in the job record', $chain_json);
check(strpos($chain_json, 'chain.example.com') === false,
	'no domain travels — the node keeps its own', $chain_json);
check(!isset($chain_built['params']['profile']),
	'no profile travels — the node resolves the chain inside its own store by id');

// Staging is a SEPARATE, non-destructive job, and it is what fetches the
// manifest and recovers the chain key on the node. A chain restore dispatched
// without it refuses on the node, naming what is missing.
$stage_threw = '';
try {
	JobCommandBuilder::build_stage_chain($chain_node, array(
		'chain_id' => 'not-a-chain-id', 'profile' => 'manager'));
} catch (Exception $e) { $stage_threw = $e->getMessage(); }
check($stage_threw !== '', 'staging refuses a malformed chain id', $stage_threw);

// The target of a restore, for the engine-contract checks below.
$copy_target = jcb_node(array(
	'mgn_web_root' => '/var/www/html/copytarget/public_html'));

section('Restore semantics: replace, verified, loud');

// A restore must leave the database equal to the snapshot. A plain psql pipe
// over a populated schema collides on every CREATE, aborts a whole table's
// COPY on one duplicate key, and still exits 0 — the job reports completed
// over a silent mix of old and new rows (copy_database job #830, 429 errors,
// 31 tables kept their old data). So every restore site must: verify the
// archive before destroying anything, drop and recreate the schema, and run
// psql with ON_ERROR_STOP so a load error fails the job.
// The copy builders that restored INLINE — dropping the schema in the command
// itself — are retired (A3). Every restore that remains delegates to
// restore_database.sh, whose contract is checked just below, so there is no
// longer a command that must carry the replace contract in its own text.

// The dashboard restore and the from-backup install DB stage both delegate to
// the single restore engine (restore_database.sh). The verify-before-destroy,
// schema-replace, and ON_ERROR_STOP contract lives INSIDE the script, so the
// emitted command must call the script with an explicit --key-file (so an
// encrypted archive can decrypt) and must NOT drop the schema inline.
/** Assert a restore step delegates to the engine rather than dropping inline. */
function jcb_check_engine_restore_cmd($label, $cmd) {
	check(strpos($cmd, 'restore_database.sh') !== false,
		$label . ': the restore delegates to restore_database.sh', $cmd);
	check(strpos($cmd, '--key-file') !== false,
		$label . ': the restore passes an explicit --key-file for decryption', $cmd);
	check(strpos($cmd, 'DROP SCHEMA') === false,
		$label . ': the restore does not drop the schema inline (the engine owns it)', $cmd);
}

// A database restore no longer composes steps at all — it names a primitive, and
// the engine contract below belongs to the SCRIPT rather than to a command this
// plane builds.
$engine_threw = '';
try {
	JobCommandBuilder::build_restore_database($copy_target,
		['local_path' => '/backups/copytarget-2026-01-01-000000.sql.gz']);
} catch (Exception $e) { $engine_threw = $e->getMessage(); }
check(strpos($engine_threw, 'no paired agent') !== false,
	'restore_database: an unpaired node is refused rather than sent dead SSH steps', $engine_threw);

// THE PRE-RESTORE SAFETY DUMP MOVED INTO THE ENGINE, and that is the correction
// this section used to be pinning the wrong side of.
//
// NOTHING IS KEPT BEFORE A RESTORE, decided 2026-08-30. The engine took a
// safety dump for a while, including unattended; that preserved exactly the
// state the operator had decided to discard and left a full copy of the
// database, per restore, indefinitely. The flags that controlled it are gone,
// and the engine REFUSES an unknown option — so a builder still passing one
// composes a job that fails on the node rather than one that quietly ignores an
// argument. That is what makes this a wire-format check and not a preference.
//
// The behaviour itself is proven against a real PostgreSQL in
// restore_roundtrip_gate.sh, which is where a claim about a script belongs.
$engine_src = (string)file_get_contents(
	PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/restore_database.sh');
check(strpos($engine_src, 'PRE_RESTORE_DUMP=true') === false,
	'restore_database.sh keeps nothing before it drops the schema');
$builder_src = (string)file_get_contents(
	PathHelper::getSiteRoot() . '/public_html/plugins/server_manager/includes/JobCommandBuilder.php');
foreach (array('--no-pre-restore-dump', '--pre-restore-dump-dir') as $dead_flag) {
	check(strpos($engine_src, $dead_flag . ')') === false,
		'the engine no longer accepts ' . $dead_flag);
	check(strpos($builder_src, $dead_flag) === false,
		'no builder still passes ' . $dead_flag . ', which the engine would refuse outright');
}

section('Teardown phase: scratch is torn down, deliverables are not');

// Steps flagged 'teardown' run on every exit. Nothing emits one: no builder
// returns a step list any more.

// Rule 2 (deliverables): a publish is a job of the management node's OWN agent
// — the plane paired to itself — and it carries exactly the version and the
// notes. There is no local step, no shell string and no other transport: the
// signing key is root-only and the root agent is its one reader.
$publisher = jcb_node(array('mgn_site_url' => rtrim((string)LibraryFunctions::get_absolute_url(), '/'), 'mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,publish_upgrade',
	'mgn_last_status_data' => json_encode(array('backup_recovery_state' => 'proven', 'server_manager_active' => true))));
check(JobCommandBuilder::can_publish_release($publisher), 'a node whose agent carries the primitive and which reports Server Manager active is offered a publish');
$pub_params = array('release_notes' => 'harness test', 'major' => 0, 'minor' => 8, 'patch' => 371);
$pub_built = JobCommandBuilder::build_publish_upgrade($publisher, $pub_params);
check(($pub_built['primitive'] ?? '') === 'publish_upgrade', 'publish_upgrade is a primitive envelope, not a step list');
check(($pub_built['params']['version'] ?? '') === '0.8.371', 'the envelope names the version exactly');
check(($pub_built['params']['notes'] ?? '') === 'harness test', 'the envelope carries the release notes');
check(array_keys($pub_built['params']) === array('version', 'notes'),
      'the envelope carries nothing else — no path, no key, no flag', json_encode($pub_built['params']));

$pub_refused = '';
try {
	JobCommandBuilder::build_publish_upgrade($publisher, array('release_notes' => 'no number'));
} catch (Exception $e) { $pub_refused = $e->getMessage(); }
check($pub_refused !== '', 'a publish without a full version number is refused at build time', $pub_refused);

$pub_no_channel = jcb_node(array('mgn_site_url' => rtrim((string)LibraryFunctions::get_absolute_url(), '/'), 'mgn_agent_version' => AgentVocabulary::FLOOR));
$pub_refused = '';
try {
	JobCommandBuilder::build_publish_upgrade($pub_no_channel, $pub_params);
} catch (Exception $e) { $pub_refused = $e->getMessage(); }
check(strpos($pub_refused, 'cannot publish') !== false,
      'a node with no agent channel cannot publish, and the refusal says so', $pub_refused);

$pub_old_agent = jcb_node(array('mgn_site_url' => rtrim((string)LibraryFunctions::get_absolute_url(), '/'), 'mgn_agent_public_key' => base64_encode(str_repeat("\x0f", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,apply_update'));
$pub_refused = '';
try {
	JobCommandBuilder::build_publish_upgrade($pub_old_agent, $pub_params);
} catch (Exception $e) { $pub_refused = $e->getMessage(); }
check(strpos($pub_refused, 'publish_upgrade') !== false && strpos($pub_refused, 'update this node') !== false,
      'an agent that does not report the primitive is refused with the standard state, naming the word', $pub_refused);

// A plain site never publishes: every agent compiles the primitive in, so the
// node's own account of whether Server Manager is active decides, and a node
// that has not said (an older agent) is not one.
$pub_plain = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1a", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,publish_upgrade',
	'mgn_last_status_data' => json_encode(array('server_manager_active' => false))));
check(!JobCommandBuilder::can_publish_release($pub_plain), 'a plain site with a modern agent is not offered a publish');
check($pub_plain->reports_management_status(), 'but it has answered the question');
$pub_refused = '';
try {
	JobCommandBuilder::build_publish_upgrade($pub_plain, $pub_params);
} catch (Exception $e) { $pub_refused = $e->getMessage(); }
check(strpos($pub_refused, 'publishes its own releases') !== false,
      'and a hand-made POST is refused at build time, saying why', $pub_refused);

$pub_unreported = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1b", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,publish_upgrade'));
check(!JobCommandBuilder::can_publish_release($pub_unreported) && !$pub_unreported->reports_management_status(),
      'an agent that has not reported either way is not offered a publish, and the page can tell it apart from a plain site');
$pub_self = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1c", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,publish_upgrade',
	'mgn_site_url' => rtrim((string)LibraryFunctions::get_absolute_url(), '/')));
check($pub_self->is_self() && JobCommandBuilder::can_publish_release($pub_self),
      'the plane\'s own record is a management node without a report: the code answering is the plugin');
// The fact arrives at poll on every cycle (mgn_agent_server_manager) and is
// read before the check_status blob, which nothing runs routinely.
$pub_polled = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1d", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,publish_upgrade',
	'mgn_agent_server_manager' => 'active'));
check(JobCommandBuilder::can_publish_release($pub_polled) && $pub_polled->reports_management_status(),
      'a node whose poll says Server Manager is active is offered a publish with no check_status report at all');
$pub_refused = '';
try {
	JobCommandBuilder::build_publish_upgrade($pub_polled, $pub_params);
} catch (Exception $e) { $pub_refused = $e->getMessage(); }
check(strpos($pub_refused, 'publishes its own releases') !== false,
      'but another management node is upgraded from here, never published: the publish is refused at build time', $pub_refused);
$pub_polled->set('mgn_agent_server_manager', 'inactive');
$pub_polled->set('mgn_last_status_data', json_encode(array('server_manager_active' => true)));
check(!JobCommandBuilder::can_publish_release($pub_polled),
      'the poll is read first: a stale check_status report saying active does not outrank a poll saying inactive');
$pub_polled->set('mgn_agent_server_manager', '');
check(JobCommandBuilder::can_publish_release($pub_polled),
      'with no poll answer the check_status report is the fallback');
check(ManagedNode::is_management_node_from(array('server_manager_active' => 'true')) === false,
      'the report is a boolean: a string "true" is not the fact');
check(ManagedNode::is_management_node_from('{"server_manager_active":true}') === true,
      'the rule reads the stored JSON as well as the array');

require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));
$bkt = new BackupTarget(NULL);
$bkt->set('bkt_name', harness_fixture_name('Target ' . bin2hex(random_bytes(3))));
$bkt->set('bkt_provider', 'b2');
$bkt->set('bkt_bucket', 'harness-test-bucket');
$bkt->set('bkt_credentials', json_encode(array('key_id' => 'k', 'application_key' => 'a')));
$bkt->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $bkt->key);

section('Backup key: resolved on the node, never sent from here');

// Restores prefer the envelope beside the archive, so a node can restore itself
// with no operator present, and fall back to the old node key for archives made
// before envelopes existed. That resolution moved ONTO the node with the
// transport: this plane sends no key and no key path, and restore_database.sh
// 3.4 resolves --key-file, then the sidecar beside the archive opened with the
// machine's own backup_site_key, then ~/.joinery_backup_key. A plane that could
// hand a node a key could use the node to open something the node could not
// open by itself, which is why there is no longer a field for one.
$enc_engine = (string)file_get_contents(
	PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/restore_database.sh');
check(strpos($enc_engine, 'keys.json') !== false,
	'the engine resolves the envelope beside the archive itself');
check(strpos($enc_engine, '.joinery_backup_key') !== false,
	'and still falls back to the node key for pre-envelope archives');

$enc_paired = jcb_node(array(
	'mgn_web_root'         => '/var/www/html/encnode/public_html',
	'mgn_agent_public_key' => base64_encode(str_repeat("\x03", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));
$enc_built = JobCommandBuilder::build_restore_database($enc_paired,
	array('filename' => 'site-20260802.sql.gz.enc'));
$enc_json = (string)json_encode($enc_built);
check(strpos($enc_json, 'key') === false && strpos($enc_json, '/backups/') === false,
	'a dispatched restore carries no key and no path — only a name and a profile', $enc_json);

// A restore with nothing to name must fail at build time, not on the node.
$threw = false;
try { JobCommandBuilder::build_restore_database($enc_paired, array('filename' => '')); }
catch (Exception $e) { $threw = true; }
check($threw, 'a restore that names no archive is refused up front');

section('Cloud writes: a broker slot only — no credential travels to a node');

// Job rows persist forever, so nothing secret is ever in a job payload. The
// agent channel opens a broker run for __SM_BROKER_<space>_<kind>__ when the
// job is handed out; the row at rest carries only the placeholder.
$cloud_node = jcb_node(array(
	'mgn_web_root' => '/var/www/html/credmode/public_html',
	'backup_target_id' => $bkt->key,
	'mgn_agent_public_key' => base64_encode(str_repeat("\x06", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_delete_local_after_upload' => false));

$ph_built = JobCommandBuilder::build_upload_backup($cloud_node, array('filename' => 'credmode.sql.gz'));
$token = '__SM_BROKER_' . (int)JobCommandBuilder::node_space($cloud_node)->key . '_upload__';
check(($ph_built['params']['credentials_b64'] ?? '') === $token,
	'the upload primitive carries a broker slot in the node\'s space, not a credential');
$ph_json = (string)json_encode($ph_built);
check(strpos($ph_json, "'application_key'") === false && strpos($ph_json, 'secret_key') === false,
	'no credential data appears anywhere in the payload', substr($ph_json, 0, 300));
check(($ph_built['params']['profile'] ?? '') === 'manager',
	'a re-upload names the manager profile, so it lands beside the profile\'s own backups');
check(!property_exists('JobCommandBuilder', 'agent_placeholder_support_override'),
	'the inline-credentials fallback (and its heartbeat gate) is gone entirely');

section('Fleet backup run: declared parameters, nothing secret at rest');

// The manager-profile backup job. The node runs its own engine; what the
// builder contributes is the two things the node has no other way to reach —
// the bucket and the credential — as declared parameters the node validates
// field by field. What opens the archive is not among them and never travels
// at all.
$run_node = jcb_node(array(
	'mgn_web_root' => '/var/www/html/runnode/public_html',
	'backup_target_id' => $bkt->key,
	'mgn_agent_public_key' => base64_encode(str_repeat("\x09", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));

// Refusals: a job that cannot say where the backup goes, or which site to back
// up, fails at build time with a message the operator sees — not part-way
// through a backup on the node.
// Where a backup goes is the management node's decision, recorded on the node:
// every choice of target is explicit (specs/storage_targets.md R6). A node that
// names none backs up on its own disk only, however many targets are enabled.
$threw = false;
$refusal = '';
try {
	JobCommandBuilder::build_backup_run(jcb_node(array(
		'mgn_web_root' => '/var/www/html/notarget/public_html',
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0a", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR)));
} catch (Exception $e) { $threw = true; $refusal = $e->getMessage(); }
check($threw && strpos($refusal, 'has no backup storage') !== false,
	'backup_run refuses a node with no backup storage, and says to move it to a target', $refusal);
check(JobCommandBuilder::get_target(jcb_node(array('mgn_web_root' => '/var/www/html/inferred/public_html'))) === null,
	'a node with no storage space resolves to none: nothing is inferred from the enabled targets');

// A named target still wins outright — inference never overrides a recorded
// choice, and a node pointing at a switched-off shelf is refused rather than
// silently redirected to whatever else happens to be enabled.
$named = JobCommandBuilder::get_target(jcb_node(array(
	'mgn_web_root' => '/var/www/html/named/public_html',
	'backup_target_id' => $bkt->key)));
check($named !== null && $named->key == $bkt->key, 'a named target is used as named');

$off = new BackupTarget(NULL);
$off->set('bkt_name', harness_fixture_name('Disabled ' . bin2hex(random_bytes(3))));
$off->set('bkt_provider', 'b2');
$off->set('bkt_bucket', 'harness-disabled-bucket');
$off->set('bkt_credentials', json_encode(array('key_id' => 'k', 'application_key' => 'a')));
$off->set('bkt_enabled', false);
$off->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $off->key);
$off_node = jcb_node(array(
	'mgn_web_root' => '/var/www/html/offtarget/public_html',
	'backup_target_id' => $off->key));
$read = JobCommandBuilder::get_target($off_node);
check($read !== null && (int)$read->key === (int)$off->key,
	'a switched-off target is still read: its backups stay listable, restorable and prunable');
check(JobCommandBuilder::write_target($off_node) === null,
	'a node naming a switched-off target gets nowhere to write, not a redirect');
$refusal = '';
try { JobCommandBuilder::build_backup_run($off_node); } catch (Exception $e) { $refusal = $e->getMessage(); }
check(strpos($refusal, 'switched off') !== false, 'backup_run says the target is switched off', $refusal);

// A deleted target vanishes from every list, so nothing may still write to it.
$gone = new BackupTarget(NULL);
$gone->set('bkt_name', harness_fixture_name('Deleted ' . bin2hex(random_bytes(3))));
$gone->set('bkt_provider', 'b2');
$gone->set('bkt_bucket', 'harness-deleted-bucket');
$gone->set('bkt_credentials', json_encode(array('key_id' => 'k', 'application_key' => 'a')));
$gone->set('bkt_enabled', true);
$gone->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $gone->key);
$gone_node = jcb_node(array(
	'mgn_web_root' => '/var/www/html/gonetarget/public_html',
	'backup_target_id' => $gone->key));
$gone->soft_delete();
check(JobCommandBuilder::get_target($gone_node) === null,
	'a node whose space is on a deleted target is refused, not handed the deleted target');

$threw = false;
try {
	JobCommandBuilder::build_backup_run(jcb_node(array(
		'backup_target_id' => $bkt->key, 'mgn_web_root' => '')));
} catch (Exception $e) { $threw = true; }
check($threw, 'backup_run refuses a node with no web root');

// The folder becomes a bucket path segment, so it is constrained to a shape
// rather than escaped and hoped for: no storage space opens with one that is
// not a plain name, and a run's slug and prefix are its space's.
$slug_node = jcb_node(array('mgn_web_root' => '/var/www/html/badslug/public_html'));
foreach (array($PAYLOAD, $SUBSHELL, 'has space', '../../etc') as $bad_slug) {
	$threw = false;
	try { StorageSpace::open($bkt, StorageSpace::OWNER_NODE, (int)$slug_node->key, $bad_slug); }
	catch (StorageSpaceException $e) { $threw = true; }
	check($threw, 'no storage space opens with the folder ' . var_export(substr($bad_slug, 0, 20), true));
}

// The happy path: a primitive envelope carrying the run config as declared
// parameters. Nothing this plane sends is executed as syntax. Every agent at
// the version floor stores offloaded files, so the builder reads the node's
// backup storage for the newest index: an empty listing stands in for it.
$run_built = JobCommandBuilder::build_backup_run($run_node);
check(($run_built['primitive'] ?? '') === 'backup_run',
	'backup_run travels as a primitive');
$run_config = $run_built['params'] ?? null;
check(is_array($run_config), 'the primitive carries the run config as parameters');
check(($run_config['bucket'] ?? '') === 'harness-test-bucket',
	'the config names the target bucket', $run_config['bucket'] ?? '?');
check(($run_config['slug'] ?? '') === (string)$run_node->get('mgn_slug'),
	'the config carries the node slug for the bucket path');
check(($run_config['type'] ?? '') === 'project' && ($run_config['mode'] ?? '') === 'chain',
	'type and mode default to a chained project backup');
check(($run_config['full_interval_days'] ?? 0) === 7,
	'the full interval defaults to a weekly full');

// The credential slot is the broker run the agent channel opens at hand-out
// — job rows persist forever, so nothing secret is ever inlined.
$run_token = '__SM_BROKER_' . (int)JobCommandBuilder::node_space($run_node)->key . '_backup__';
check(($run_config['credentials_b64'] ?? '') === $run_token,
	'the credential slot is a broker run in the node\'s space, opened at hand-out');
$run_json = (string)json_encode($run_built);
check(strpos($run_json, 'application_key') === false,
	'no credential data appears anywhere in the payload');

// No encryption key travels, in any field. Sealing to a public key always
// appears to succeed, so a management node that could supply one could re-seal
// every node's next backup — database and mail — to a key of its choosing, and
// nothing would look wrong until a restore was attempted. The node reads the
// key it holds and has proven; there is nothing here for a tampered plane to
// substitute.
foreach (array('recovery_public_key', 'recovery_fpr', 'recipients') as $forbidden) {
	check(!array_key_exists($forbidden, $run_config),
		"the config carries no {$forbidden} — no key material is supplied to a node");
}
check(strpos($run_json, 'recovery') === false,
	'and the word does not appear anywhere in the payload either', substr($run_json, 0, 300));

// Policy fields reach the config; unrecognised values coerce to the closed set
// rather than travelling to a node as text.
$run_config = JobCommandBuilder::build_backup_run($run_node, array(
	'type' => 'database', 'mode' => 'full', 'full_interval_days' => 3))['params'];
check(($run_config['type'] ?? '') === 'database' && ($run_config['mode'] ?? '') === 'full'
	&& ($run_config['full_interval_days'] ?? 0) === 3,
	'policy type, mode and full interval reach the node config');
$run_config = JobCommandBuilder::build_backup_run($run_node, array(
	'type' => $PAYLOAD, 'mode' => 'evil'))['params'];
check(($run_config['type'] ?? '') === 'project' && ($run_config['mode'] ?? '') === 'chain',
	'unrecognised type and mode coerce to the defaults rather than travelling as text');

// The object store rides on the request for an agent that accepts it: the
// flag, a signed link to the newest index in the manager-profile backup storage, and a
// signed link per epoch envelope — from the listing the scheduler hands over,
// or one taken here. An older agent gets none of them and runs as before.
$obj_base = 'joinery-backups/' . $run_node->get('mgn_slug') . '/manager/';
$obj_listing = array(
	array('key' => $obj_base . 'chain-20260901_030000/manifest.json', 'size' => 900),
	array('key' => $obj_base . 'chain-20260901_030000/objects-0000.json.gz', 'size' => 300),
	array('key' => $obj_base . 'chain-20260901_030000/objects-0001.json.gz', 'size' => 310),
	array('key' => $obj_base . 'chain-20260820_030000/objects-0004.json.gz', 'size' => 200),
	array('key' => $obj_base . 'objects/epoch-20260801_000000/envelope.json', 'size' => 800),
	array('key' => $obj_base . 'objects/epoch-20260801_000000/beach.jpg.enc', 'size' => 4000),
	array('key' => $obj_base . 'objects/epoch-20260901_000000/envelope.json', 'size' => 800),
);
JobCommandBuilder::set_shelf_listing_for_tests($obj_listing);
$obj_node = jcb_node(array(
	'mgn_web_root' => '/var/www/html/objnode/public_html',
	'backup_target_id' => $bkt->key,
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0a", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));
$obj_base = 'joinery-backups/' . $obj_node->get('mgn_slug') . '/manager/';
foreach ($obj_listing as &$o) { $o['key'] = $obj_base . substr($o['key'], strpos($o['key'], '/manager/') + 9); }
unset($o);
JobCommandBuilder::set_shelf_listing_for_tests($obj_listing);
$obj_config = JobCommandBuilder::build_backup_run($obj_node)['params'];
check(($obj_config['objects'] ?? null) === true, 'an agent at the floor is asked to store offloaded files');
check(strpos((string)($obj_config['objects_index_url'] ?? ''), 'https://shelf.invalid/' . $obj_base . 'chain-20260901_030000/objects-0001.json.gz?') === 0,
	'the index link names the newest run\'s index in backup storage', (string)($obj_config['objects_index_url'] ?? ''));
check(array_keys((array)($obj_config['epoch_envelope_urls'] ?? array())) === array('epoch-20260801_000000', 'epoch-20260901_000000')
	&& strpos((string)$obj_config['epoch_envelope_urls']['epoch-20260801_000000'], 'objects/epoch-20260801_000000/envelope.json?') !== false,
	'every epoch envelope in backup storage is linked, keyed by epoch', json_encode($obj_config['epoch_envelope_urls'] ?? null));
$obj_config = JobCommandBuilder::build_backup_run($obj_node, array('objects_links' => array('index' => '', 'envelopes' => array())))['params'];
check(($obj_config['objects'] ?? null) === true && !isset($obj_config['objects_index_url']) && !isset($obj_config['epoch_envelope_urls']),
	'links the scheduler hands over are used as they are: an empty backup storage sends the flag and no link');
$obj_space = (int)JobCommandBuilder::write_space($obj_node)->key;
$obj_missing = array('objects_missing' => array('space' => $obj_space,
	'locations' => array('epoch-20260801_000000/beach.jpg', 'epoch-20260801_000000/mailbox/12.eml', '../etc/passwd', 'epoch-x/y')));
$obj_config = JobCommandBuilder::build_backup_run($obj_node, $obj_missing)['params'];
check(!isset($obj_config['objects_missing']) && !isset($obj_config['objects_missing_space']),
	'an agent older than ' . JobCommandBuilder::BACKUP_RUN_MISSING_MIN_AGENT_VERSION . ' is not told of missing objects (it would refuse the whole run)',
	json_encode($obj_config));
$obj_node->set('mgn_agent_version', JobCommandBuilder::BACKUP_RUN_MISSING_MIN_AGENT_VERSION);
$obj_config = JobCommandBuilder::build_backup_run($obj_node, $obj_missing)['params'];
check(($obj_config['objects_missing_space'] ?? null) === $obj_space
	&& ($obj_config['objects_missing'] ?? null) === array('epoch-20260801_000000/beach.jpg', 'epoch-20260801_000000/mailbox/12.eml'),
	'what the scheduler\'s listing proved missing rides along for the same space as the two parameters the agent declares, a location that is not one dropped',
	json_encode($obj_config));
$obj_config = JobCommandBuilder::build_backup_run($obj_node, array('objects_missing' => array('space' => $obj_space + 1000,
	'locations' => array('epoch-20260801_000000/beach.jpg'))))['params'];
check(!isset($obj_config['objects_missing']) && !isset($obj_config['objects_missing_space']),
	'a listing of another space proves nothing for this run, and is not sent');
$obj_many = array();
for ($i = 0; $i < 5000; $i++) { $obj_many[] = sprintf('epoch-20260801_000000/blob_%08d_%s.bin', $i, str_repeat('x', 20)); }
$obj_config = JobCommandBuilder::build_backup_run($obj_node, array('objects_missing' => array('space' => $obj_space, 'locations' => $obj_many)))['params'];
$obj_sent = (array)($obj_config['objects_missing'] ?? array());
check($obj_sent && $obj_sent === array_slice($obj_many, 0, count($obj_sent))
	&& count($obj_sent) <= JobCommandBuilder::BACKUP_RUN_MISSING_MAX
	&& strlen(json_encode($obj_config)) <= ManagementJob::MAX_PARAMS_BYTES,
	'more missing objects than fit: the first page goes and the job stays within what an agent reads',
	count($obj_sent) . ' sent, ' . strlen(json_encode($obj_config)) . ' bytes');
$obj_node->set('mgn_agent_version', AgentVocabulary::FLOOR);
$obj_config = JobCommandBuilder::build_backup_run($obj_node, array('type' => 'database'))['params'];
check(!isset($obj_config['objects']), 'a database-only run carries no object store');
JobCommandBuilder::set_shelf_listing_for_tests(array());
$below_threw = '';
try {
	JobCommandBuilder::build_backup_run(jcb_node(array(
		'mgn_web_root' => '/var/www/html/belowrun/public_html',
		'backup_target_id' => $bkt->key,
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_version'    => '1.37.0')));
} catch (Exception $e) { $below_threw = $e->getMessage(); }
check($below_threw !== '', 'an agent below the version floor is not sent a backup at all: apply_update is all it is offered', $below_threw);

// An unpaired node with an otherwise valid config is refused with the fix.
$bru_threw = '';
try {
	JobCommandBuilder::build_backup_run(jcb_node(array(
		'mgn_web_root' => '/var/www/html/unpairedrun/public_html',
		'backup_target_id' => $bkt->key)));
} catch (Exception $e) { $bru_threw = $e->getMessage(); }
check(strpos($bru_threw, 'paired agent') !== false,
	'an unpaired node is refused backup_run and told to pair', $bru_threw);

check(in_array('backup_run', ManagementJob::filterTypes(), true),
	'backup_run is a filterable job type, so fleet runs are findable on the jobs pages');

// ── A node with no verified key of its own cannot be backed up ─────────────
// The node refuses these runs itself; that is the guard. Refusing at build time
// as well is what puts the reason in front of an operator, and keeps the fleet
// schedule from filling the job log with runs that were never going to work.
// Never a quiet unencrypted fallback: an unencrypted whole site on somebody
// else's backup storage is the outcome the refusal exists to prevent.
$rk_cases = array(
	'a node holding no key'            => array('unconfigured', ''),
	'a node holding an unreadable one' => array('invalid', ''),
	'a node whose key is unverified'   => array('unproven', str_repeat('d4', 32)),
	'a node nobody has checked yet'    => array('', ''),
);
foreach ($rk_cases as $label => $pair) {
	list($rk_state, $rk_fpr) = $pair;
	$rk_node = jcb_node(array(
		'mgn_web_root' => '/var/www/html/nokey/public_html',
		'backup_target_id' => $bkt->key,
		'mgn_last_status_data' => ($rk_state === '') ? null : json_encode(array('backup_recovery_state' => $rk_state)),
		'mgn_backup_recovery_fpr' => $rk_fpr));

	$rk_refusal = '';
	try { JobCommandBuilder::build_backup_run($rk_node); }
	catch (Exception $e) { $rk_refusal = $e->getMessage(); }
	check(strpos($rk_refusal, 'cannot be backed up') !== false,
		"{$label} is refused a fleet backup at build time", $rk_refusal);
	check(strpos($rk_refusal, 'management node cannot supply') !== false
		|| strpos($rk_refusal, 'administrator') !== false
		|| strpos($rk_refusal, 'status check') !== false,
		"and the refusal for {$label} says where it is fixed", $rk_refusal);
}

// A target holds one key, and it never travels to a node: a backup run and a
// re-upload carry a broker slot, a local delete carries nothing.
$bkt_split = new BackupTarget(NULL);
$bkt_split->set('bkt_name', harness_fixture_name('Split Target ' . bin2hex(random_bytes(3))));
$bkt_split->set('bkt_provider', 'b2');
$bkt_split->set('bkt_bucket', 'harness-split-bucket');
// region and endpoint are part of a usable credential, not decoration: a
// restore download is SIGNED here rather than sent as a key, and a signature
// needs both. A fixture without them made the builder refuse for a reason that
// had nothing to do with what was being tested.
$bkt_split->set('bkt_credentials', json_encode(array(
	'access_key' => 'MAIN', 'secret_key' => 'main_full_perm',
	'region' => 'us-west-004', 'endpoint' => 'https://s3.us-west-004.example.invalid')));
$bkt_split->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $bkt_split->key);

$split_node = jcb_node(array(
	'mgn_web_root' => '/var/www/html/splitnode/public_html',
	'backup_target_id' => $bkt_split->key,
	'mgn_agent_public_key' => base64_encode(str_repeat("\x07", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR));

$split_config = JobCommandBuilder::build_backup_run($split_node)['params'];
$main_token = '__SM_CREDS_' . (int)$bkt_split->key . '__';
$node_token = '__SM_BROKER_' . (int)JobCommandBuilder::node_space($split_node)->key . '_backup__';
check(($split_config['credentials_b64'] ?? '') === $node_token && strpos((string)json_encode($split_config), 'main_full_perm') === false,
	'backup_run carries the broker slot and no key');
$split_upload = JobCommandBuilder::build_upload_backup($split_node, array('filename' => 'splitnode.sql.gz'));
check(strpos((string)json_encode($split_upload), 'main_full_perm') === false && strpos((string)json_encode($split_upload), 'MAIN') === false,
	'the per-file upload carries no key either');

// A cloud delete needs delete capability, so the credential never travels for
// one: the plane deletes cloud objects itself, in-process, and the delete
// primitive names a local file with NO credential parameter.
$split_del = JobCommandBuilder::build_delete_backup($split_node, array('filename' => 'y.tar.gz'));
$split_del_json = (string)json_encode($split_del);
check(strpos($split_del_json, '__SM_') === false && !array_key_exists('credentials_b64', $split_del['params'] ?? array()),
	'a local delete carries no credential slot of any kind', $split_del_json);

// A RESTORE DOWNLOAD CARRIES NO TOKEN AT ALL — not the main one either.
//
// This used to hand a node the main, delete-capable credential, on the
// reasoning that the write-only one cannot read and a restore has to. That is
// the right diagnosis and the wrong remedy: the read a restore needs is ONE
// OBJECT, and the way to grant one object is to sign it here, on the machine
// that already holds the key, and send the signature. A signature is not a
// credential — it names one object, the name is inside it, and it expires with
// the job.
$split_paired = jcb_node(array(
	'mgn_web_root'             => '/var/www/html/splitnode/public_html',
	'mgn_slug'                 => 'splitnode',
	'backup_target_id' => $bkt_split->key,
	'mgn_agent_public_key'     => base64_encode(str_repeat("\x04", 32)),
	'mgn_agent_version'        => AgentVocabulary::FLOOR));
$split_download = JobCommandBuilder::build_download_backup($split_paired, array(
	'filename'   => 'splitnode-20260101.sql.gz.enc',
	'cloud_path' => 'joinery-backups/splitnode/manager/splitnode-20260101.sql.gz.enc'));
$split_dl_json = (string)json_encode($split_download);

check(($split_download['primitive'] ?? '') === 'download_backup',
	'fetching a backup back is its own primitive');
check(strpos($split_dl_json, $main_token) === false && strpos($split_dl_json, $node_token) === false,
	'and carries neither credential token — a node is handed a signature, not a key',
	$split_dl_json);
check(strpos($split_dl_json, 'main_full_perm') === false,
	'nor the secret key inline');
check(strpos($split_dl_json, 'X-Amz-Signature') !== false
	&& strpos($split_dl_json, 'X-Amz-Expires') !== false,
	'what it does carry is a signed, expiring link to one object', $split_dl_json);

section('Decommission: one destructive primitive to the host agent, or a refusal naming the fix');

require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_hosts_class.php'));

/** A placement record linked to its own paired host-agent node. */
function jcb_host_with_agent(array $host_agent_fields = array()) {
	$suffix = bin2hex(random_bytes(3));
	$host_node = jcb_node(array_merge(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0b", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,decommission_site',
	), $host_agent_fields));
	$host = new ManagedHost(NULL);
	$host->set('mgh_slug', 'harnesstest-host-' . $suffix);
	$host->set('mgh_name', harness_fixture_name('Host ' . $suffix));
	$host->set('mgh_host', '192.0.2.10');
	$host->set('mgh_mgn_managed_node_id', $host_node->key);
	$host->prepare();
	$host->save();
	$host->load();
	harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $host->key);
	return array($host, $host_node);
}

/** A container victim placed on a host, at a core that can render the consent panel. */
function jcb_decom_victim($host, array $fields = array()) {
	return jcb_node(array_merge(array(
		'mgn_container_name'  => 'decomsite',
		'mgn_web_root'        => '/var/www/html/decomsite/public_html',
		'mgn_mgh_managed_host_id'     => $host->key,
		'mgn_joinery_version' => JobCommandBuilder::DECOMMISSION_PANEL_MIN_CORE_VERSION,
	), $fields));
}

// The happy path: envelope addressed at the host, ONE parameter, a NAME.
list($decom_host, $decom_host_node) = jcb_host_with_agent();
$decom_docker = jcb_decom_victim($decom_host);
$denv = JobCommandBuilder::build_decommission_node($decom_docker);
check(($denv['primitive'] ?? '') === 'decommission_site',
	'a container victim routes as the decommission_site primitive');
check(($denv['params'] ?? null) === array('site' => 'decomsite'),
	'the envelope carries exactly one parameter: the site NAME', json_encode($denv));
check(strpos((string)json_encode($denv), '/var/www') === false
	&& strpos((string)json_encode($denv), '__SM_CREDS_') === false,
	'no path and no credential crosses to the host');
check((int)JobCommandBuilder::decommission_host_node_for($decom_docker)->key === (int)$decom_host_node->key,
	'the job subject resolves through placement record to the host\'s own node');

// Site name is derived from node fields only — never from operator input.
check(JobCommandBuilder::decommission_site_name($decom_docker) === 'decomsite',
	'docker site name = container name');
$name_bare = jcb_node(array('mgn_web_root' => '/var/www/html/baremetalsite/public_html'));
check(JobCommandBuilder::decommission_site_name($name_bare) === 'baremetalsite',
	'bare-metal site name = web-root parent directory');

// A malformed site name (no safe value derivable) refuses rather than guessing.
$bad = jcb_node(array('mgn_web_root' => ''));
$bad_refused = false;
try { JobCommandBuilder::decommission_site_name($bad); } catch (Exception $e) { $bad_refused = true; }
check($bad_refused, 'an underivable site name refuses instead of building a dangerous parameter');

// A container name outside the agent's wire pattern refuses at build time,
// with the reason — not on the host as a mystery.
$decom_upper = jcb_decom_victim($decom_host, array('mgn_container_name' => 'DecomSite'));
$upper_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_upper); } catch (Exception $e) { $upper_msg = $e->getMessage(); }
check(strpos($upper_msg, 'shape the host agent accepts') !== false,
	'a site name outside the wire pattern refuses naming the shape', $upper_msg);

// A relay is torn down through the relay flow: refused, unchanged.
$relay = jcb_node(array('mgn_is_relay' => true, 'mgn_web_root' => '/var/www/html/relaysite/public_html'));
$relay_refused = false;
try { JobCommandBuilder::build_decommission_node($relay); } catch (Exception $e) { $relay_refused = true; }
check($relay_refused, 'a relay node refuses decommission_node');

// A bare-metal node is a whole machine: decommissioned at the PROVIDER, and
// the refusal says so where the operator acts.
$decom_bare = jcb_node(array('mgn_web_root' => '/var/www/html/baremetalsite/public_html'));
$bare_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_bare); } catch (Exception $e) { $bare_msg = $e->getMessage(); }
check(strpos($bare_msg, 'provider') !== false,
	'a bare-metal victim refuses naming the provider-deletion answer', $bare_msg);

// A victim with no placement record cannot say which host to address.
$decom_unplaced = jcb_node(array(
	'mgn_container_name'  => 'decomsite2',
	'mgn_joinery_version' => JobCommandBuilder::DECOMMISSION_PANEL_MIN_CORE_VERSION));
$unplaced_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_unplaced); } catch (Exception $e) { $unplaced_msg = $e->getMessage(); }
check(strpos($unplaced_msg, 'placement record') !== false,
	'a victim with no placement record refuses naming the fix', $unplaced_msg);

// A host with no agent identity of its own refuses naming the fix: pair it.
$suffix_np = bin2hex(random_bytes(3));
$host_unpaired = new ManagedHost(NULL);
$host_unpaired->set('mgh_slug', 'harnesstest-host-' . $suffix_np);
$host_unpaired->set('mgh_name', harness_fixture_name('Unpaired Host ' . $suffix_np));
$host_unpaired->set('mgh_host', '192.0.2.11');
$host_unpaired->prepare();
$host_unpaired->save();
$host_unpaired->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $host_unpaired->key);
$decom_no_agent = jcb_decom_victim($host_unpaired, array('mgn_container_name' => 'decomsite3'));
$np_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_no_agent); } catch (Exception $e) { $np_msg = $e->getMessage(); }
check(strpos($np_msg, "Pair the host's agent") !== false,
	'an unpaired host refuses naming the fix', $np_msg);

// The old-executor tripwire, plane half: an older host agent is never routed
// at. One that REPORTS a vocabulary without decommission_site refuses on the
// report; one that predates reporting refuses on the 1.15.0 floor — the
// restore floor (1.13.0) must not vouch for a primitive it predates.
list($host_old) = jcb_host_with_agent(array(
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,restore_database'));
$decom_old = jcb_decom_victim($host_old, array('mgn_container_name' => 'decomsite4'));
$old_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_old); } catch (Exception $e) { $old_msg = $e->getMessage(); }
check(strpos($old_msg, 'update this node') !== false && strpos($old_msg, 'decommission_site') !== false,
	'a host agent that does not report decommission_site refuses loudly', $old_msg);
list($host_mute) = jcb_host_with_agent(array(
	'mgn_agent_version' => '1.10.0', 'mgn_agent_primitives' => ''));
$decom_mute = jcb_decom_victim($host_mute, array('mgn_container_name' => 'decomsite5'));
$mute_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_mute); } catch (Exception $e) { $mute_msg = $e->getMessage(); }
check(strpos($mute_msg, AgentVocabulary::FLOOR) !== false,
	'a pre-report host agent is below the floor and refuses naming it', $mute_msg);

// A victim below the release carrying the approval panel cannot render the
// consent it would be asked for: refused, with the upgrade in the message.
$decom_old_core = jcb_decom_victim($decom_host, array(
	'mgn_container_name' => 'decomsite6', 'mgn_joinery_version' => '0.8.350'));
$core_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_old_core); } catch (Exception $e) { $core_msg = $e->getMessage(); }
check(strpos($core_msg, 'consent') !== false
	&& strpos($core_msg, JobCommandBuilder::DECOMMISSION_PANEL_MIN_CORE_VERSION) !== false,
	'a victim below the panel-carrying core refuses naming the upgrade', $core_msg);

// A victim mid-work is not demolished: open jobs refuse the dispatch.
$decom_busy = jcb_decom_victim($decom_host, array('mgn_container_name' => 'decomsite7'));
$busy_job = ManagementJob::createPrimitiveJob($decom_busy->key, 'check_status',
	'check_status', array(), 1);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $busy_job->key);
$busy_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_busy); } catch (Exception $e) { $busy_msg = $e->getMessage(); }
check(strpos($busy_msg, 'pending or running job') !== false,
	'a victim with open jobs refuses until they are finished or cancelled', $busy_msg);

// Dispatch bookkeeping survives the real filing path: the job record carries
// the CALLER's victim_node_id beside the envelope's site — createFromBuild
// once discarded caller params for primitive envelopes, which made a verified
// teardown finalize the HOST's record.
list($host_b, $host_b_node) = jcb_host_with_agent();
$decom_v1 = jcb_decom_victim($host_b, array('mgn_container_name' => 'decomsite8'));
$denv2 = JobCommandBuilder::build_decommission_node($decom_v1);
$djob = ManagementJob::createFromBuild($host_b_node->key, 'decommission_node', $denv2,
	array('victim_node_id' => (int)$decom_v1->key, 'site' => 'decomsite8'), 1);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $djob->key);
$recorded = json_decode((string)$djob->get('mjb_parameters'), true);
check((int)($recorded['victim_node_id'] ?? 0) === (int)$decom_v1->key
	&& ($recorded['site'] ?? '') === 'decomsite8',
	'the filed job records victim_node_id beside the envelope params', json_encode($recorded));

// An in-flight decommission is filed against the HOST, invisible to the
// victim's own queue — a second dispatch on that host refuses.
$decom_v2 = jcb_decom_victim($host_b, array('mgn_container_name' => 'decomsite9'));
$inflight_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_v2); } catch (Exception $e) { $inflight_msg = $e->getMessage(); }
check(strpos($inflight_msg, 'already has a site removal') !== false,
	'a host with a removal pending refuses a second dispatch', $inflight_msg);

// The container name is editable on a row. A removed row naming the container
// of a live site on the same host refuses; a removed row beside another
// removed row of the same name does not.
list($host_c, $host_c_node) = jcb_host_with_agent();
$shared_live = jcb_decom_victim($host_c, array('mgn_container_name' => 'decomshared', 'mgn_name' => harness_fixture_name('Shared live')));
$shared_old = jcb_decom_victim($host_c, array('mgn_container_name' => 'decomshared',
	'mgn_delete_time' => gmdate('Y-m-d H:i:s')));
$shared_msg = '';
try { JobCommandBuilder::build_decommission_node($shared_old); } catch (Exception $e) { $shared_msg = $e->getMessage(); }
check(strpos($shared_msg, "belongs to the live site '" . harness_fixture_name('Shared live') . "'") !== false,
	'a row naming a live site\'s container on the same host refuses, naming that site', $shared_msg);
$gone_a = jcb_decom_victim($host_c, array('mgn_container_name' => 'decomgone',
	'mgn_delete_time' => gmdate('Y-m-d H:i:s')));
$gone_b = jcb_decom_victim($host_c, array('mgn_container_name' => 'decomgone',
	'mgn_delete_time' => gmdate('Y-m-d H:i:s')));
$gone_env = null;
try { $gone_env = JobCommandBuilder::build_decommission_node($gone_b); } catch (Exception $e) { $gone_env = $e->getMessage(); }
check(is_array($gone_env) && ($gone_env['params']['site'] ?? '') === 'decomgone',
	'two removed rows of one container do not block each other', is_array($gone_env) ? '' : (string)$gone_env);
list($host_d, $host_d_node) = jcb_host_with_agent();
$other_host = jcb_decom_victim($host_d, array('mgn_container_name' => 'decomshared'));
$other_env = null;
try { $other_env = JobCommandBuilder::build_decommission_node($other_host); } catch (Exception $e) { $other_env = $e->getMessage(); }
check(is_array($other_env), 'the same container name on another host does not block',
	is_array($other_env) ? '' : (string)$other_env);
// The claimant is found whatever its case or spacing, and with no host recorded.
$case_live = jcb_decom_victim($host_c, array('mgn_container_name' => ' DecomCase ', 'mgn_name' => harness_fixture_name('Case live')));
$case_old = jcb_decom_victim($host_c, array('mgn_container_name' => 'decomcase',
	'mgn_delete_time' => gmdate('Y-m-d H:i:s')));
$case_msg = '';
try { JobCommandBuilder::build_decommission_node($case_old); } catch (Exception $e) { $case_msg = $e->getMessage(); }
check(strpos($case_msg, "belongs to the live site '" . harness_fixture_name('Case live') . "'") !== false,
	'a live claimant spelled with other case or spaces still refuses', $case_msg);
$loose_live = jcb_node(array('mgn_container_name' => 'decomloose', 'mgn_name' => harness_fixture_name('Loose live')));
$loose_old = jcb_decom_victim($host_c, array('mgn_container_name' => 'decomloose',
	'mgn_delete_time' => gmdate('Y-m-d H:i:s')));
$loose_msg = '';
try { JobCommandBuilder::build_decommission_node($loose_old); } catch (Exception $e) { $loose_msg = $e->getMessage(); }
check(strpos($loose_msg, "belongs to the live site '" . harness_fixture_name('Loose live') . "'") !== false,
	'a live claimant with no host recorded refuses too', $loose_msg);
// remove_account.sh refuses a name not starting with a letter or digit; so does dispatch.
$lead = jcb_decom_victim($host_c, array('mgn_container_name' => '_decomlead'));
$lead_msg = '';
try { JobCommandBuilder::build_decommission_node($lead); } catch (Exception $e) { $lead_msg = $e->getMessage(); }
check(strpos($lead_msg, 'starting with a letter or digit') !== false,
	'a site name starting with _ refuses at dispatch, not on the host', $lead_msg);

// The old machine of a switch-over (state retired): its own Backups page is
// unreachable once the domain points at the new server, so the host's proof
// that the domain left stands in for the approval (site_copy.md WP14). Every
// other row on the same host keeps the approval.
/**
 * The new server of a switch-over for $victim, with this plane's proof that
 * the domain reaches it: $reach_state recorded $age seconds ago.
 */
function jcb_moved_new_server($victim, $reach_state = 'reached', $age = 0, array $new_fields = array()) {
	$new = jcb_node(array_merge(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_joinery_version'  => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION,
	), $new_fields));
	$victim->set('mgn_copy_of_node_id', $new->key);
	$victim->set('mgn_moved_reach_state', $reach_state);
	$victim->set('mgn_moved_reach_detail', $reach_state === 'reached' ? '' : 'https://x answered 200 without the probe.');
	$victim->set('mgn_moved_reach_time', gmdate('Y-m-d H:i:s', time() - $age));
	$victim->save();
	return $new;
}

/** The host's finished moved_site_check, saying it has held the container stopped for $days; '' not held, null not said. */
function jcb_held_for($victim, $days) {
	$host = JobCommandBuilder::decommission_host_node_for($victim);
	$job = ManagementJob::createFromBuild($host->key, 'moved_site_check',
		array('primitive' => 'moved_site_check', 'params' => array('site' => JobCommandBuilder::decommission_site_name($victim))),
		array('victim_node_id' => (int)$victim->key), 1);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$data = array('state' => 'moved', 'detail' => 'x.', 'names' => array());
	if ($days !== null) { $data['held_since'] = $days === '' ? '' : gmdate('Y-m-d\TH:i:s\Z', time() - (int)($days * 86400)); }
	$job->set('mjb_status', 'completed');
	$job->set('mjb_output', json_encode(array('api_version' => 1, 'data' => $data)));
	$job->save();
	JobResultProcessor::process($job);
	$victim->load();
}

list($host_m) = jcb_host_with_agent(array('mgn_agent_version' => JobCommandBuilder::MOVED_SITE_HELD_MIN_AGENT_VERSION,
	'mgn_agent_primitives' => 'check_status,decommission_site,decommission_moved_site'));
$decom_retired = jcb_decom_victim($host_m, array('mgn_container_name' => 'decomsite10',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
$decom_retired_new = jcb_moved_new_server($decom_retired);
// The host removes it only once it has itself held it stopped for fourteen
// days, whatever this management node says: the page says so, with the day.
foreach (array(
		'nothing said yet'   => array(false, 'has not said since when'),
		'an agent that does not say' => array(null, 'has not said since when'),
		'not held stopped'   => array('', 'press Hold stopped on the host\'s own page'),
		'held for 13 days'   => array(13, 'removes it only after 14 days: from ' . gmdate('Y-m-d', time() + 86400)),
	) as $what => list($days, $say)) {
	if ($days !== false) { jcb_held_for($decom_retired, $days); }
	$h_msg = '';
	try { JobCommandBuilder::build_decommission_node($decom_retired); } catch (Exception $e) { $h_msg = $e->getMessage(); }
	check(strpos($h_msg, $say) !== false, 'the old machine of a switch-over, ' . $what . ': not yet, and why', $h_msg);
}
check(strpos(MovedSiteCheck::label_html($decom_retired, false, 'UTC'), 'it can be deleted from ' . gmdate('M j, Y', time() + 86400) . ' on') !== false,
	'and the line beside its site names the day', MovedSiteCheck::label_html($decom_retired, false, 'UTC'));
jcb_held_for($decom_retired, 14.01);
$menv = JobCommandBuilder::build_decommission_node($decom_retired);
check(($menv['primitive'] ?? '') === 'decommission_moved_site' && ($menv['params'] ?? null) === array('site' => 'decomsite10'),
	'a retired container routes as decommission_moved_site with only the site name', json_encode($menv));
$decom_live = jcb_decom_victim($host_m, array('mgn_container_name' => 'decomsite11'));
check((JobCommandBuilder::build_decommission_node($decom_live)['primitive'] ?? '') === 'decommission_site',
	'a live container on the same host still asks for its own approval');
list($host_nm) = jcb_host_with_agent();
$decom_retired2 = jcb_decom_victim($host_nm, array('mgn_container_name' => 'decomsite12',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
$nm_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_retired2); } catch (Exception $e) { $nm_msg = $e->getMessage(); }
check(strpos($nm_msg, 'decommission_moved_site') !== false,
	'a host agent without decommission_moved_site refuses the old machine, never falls back to the approval', $nm_msg);
$decom_retired3 = jcb_decom_victim($host_m, array('mgn_container_name' => 'decomsite13',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => '0.8.300'));
$probe_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_retired3); } catch (Exception $e) { $probe_msg = $e->getMessage(); }
check(strpos($probe_msg, 'routing-probe') !== false,
	'an old machine below the routing-probe release refuses: its host could not prove anything', $probe_msg);
// Only an agent from 1.156.19 asks for the host's own hold first and says how
// long it has stood.
list($host_old) = jcb_host_with_agent(array('mgn_agent_version' => '1.156.18',
	'mgn_agent_primitives' => 'check_status,decommission_site,decommission_moved_site'));
$decom_retired4 = jcb_decom_victim($host_old, array('mgn_container_name' => 'decomsite19',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
jcb_moved_new_server($decom_retired4);
$held_msg = '';
try { JobCommandBuilder::build_decommission_node($decom_retired4); } catch (Exception $e) { $held_msg = $e->getMessage(); }
check(strpos($held_msg, 'runs agent 1.156.18') !== false && strpos($held_msg, 'Update its agent to 1.156.19') !== false,
	'a host agent below 1.156.19 refuses the old machine of a switch-over, naming the update', $held_msg);

// The host's proof passes for ANY other server answering. The removal also
// needs this plane's fresh proof that the domain reaches the NEW server.
$gate_cases = array(
	'no proof that the domain reaches the new server' => array(null, 0),
	'the domain answered from some other server'      => array('elsewhere', 0),
	'the domain could not be told'                    => array('unsure', 0),
	'a proof older than ten minutes'                  => array('reached', MovedSiteCheck::STALE_SECONDS + 5),
);
$gi = 20;
foreach ($gate_cases as $label => $case) {
	$gv = jcb_decom_victim($host_m, array('mgn_container_name' => 'decomsite' . $gi++,
		'mgn_install_state' => 'retired', 'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
	if ($case[0] !== null) {
		jcb_moved_new_server($gv, $case[0], $case[1]);
	}
	$g_msg = '';
	try { JobCommandBuilder::build_decommission_node($gv); } catch (Exception $e) { $g_msg = $e->getMessage(); }
	check(strpos($g_msg, "reach the site's new server") !== false, 'the old machine is not removed on ' . $label, $g_msg);
}

// moved_site_reach: a probe placed on the NEW server, through its own agent.
$reach_token = JobCommandBuilder::mint_ssl_probe_token();
$renv = JobCommandBuilder::build_moved_site_reach($decom_retired, $reach_token);
check(($renv['primitive'] ?? '') === 'ssl_probe_place' && ($renv['params'] ?? null) === array('token' => $reach_token),
	'the reach check places the one-time token with ssl_probe_place', json_encode($renv));
check((int)JobCommandBuilder::moved_new_server_for($decom_retired)->key === (int)$decom_retired_new->key,
	'addressed to the row that took over the site');
$r_msg = '';
try { JobCommandBuilder::build_moved_site_reach($decom_live, $reach_token); } catch (Exception $e) { $r_msg = $e->getMessage(); }
check(strpos($r_msg, 'not the old machine of a switch-over') !== false, 'a live site has no new server to reach', $r_msg);
$orphan = jcb_decom_victim($host_m, array('mgn_container_name' => 'decomsite30',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
$r_msg = '';
try { JobCommandBuilder::build_moved_site_reach($orphan, $reach_token); } catch (Exception $e) { $r_msg = $e->getMessage(); }
check(strpos($r_msg, 'names no new server') !== false, 'an old machine with no new server on record refuses', $r_msg);
$mute_new_victim = jcb_decom_victim($host_m, array('mgn_container_name' => 'decomsite31',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
jcb_moved_new_server($mute_new_victim, 'reached', 0, array('mgn_agent_primitives' => 'check_status'));
$r_msg = '';
try { JobCommandBuilder::build_moved_site_reach($mute_new_victim, $reach_token); } catch (Exception $e) { $r_msg = $e->getMessage(); }
check(strpos($r_msg, 'ssl_probe_place') !== false, 'a new server whose agent cannot place the probe refuses, naming the word', $r_msg);

// remove_site_certificate: the certificate a removed old container left on
// its host. Only once the container is gone, only a name the host reports for
// the row's domain, never one a live site on the same host serves.
list($host_cert, $host_cert_node) = jcb_host_with_agent(array('mgn_agent_version' => JobCommandBuilder::MOVED_SITE_HELD_MIN_AGENT_VERSION,
	'mgn_agent_primitives' => 'check_status,decommission_site,decommission_moved_site,remove_site_certificate'));
$host_cert_node->set('mgn_last_status_data', json_encode(array('ssl_certificates' => array(
	array('name' => 'gone.example.com'), array('name' => 'gone.example.com-0001'),
	array('name' => 'other.example.com'), array('name' => 'kept.example.com')))));
$host_cert_node->save();
$cert_victim = jcb_decom_victim($host_cert, array('mgn_container_name' => 'decomsite40', 'mgn_install_state' => 'retired',
	'mgn_site_url' => 'https://gone.example.com', 'mgn_moved_check_state' => 'absent'));
check(MovedSiteCheck::leftover_certificates($cert_victim) === array('gone.example.com', 'gone.example.com-0001'),
	'the host\'s certificates for the removed row\'s domain, and only those', json_encode(MovedSiteCheck::leftover_certificates($cert_victim)));
$cenv = JobCommandBuilder::build_remove_site_certificate($cert_victim, 'gone.example.com');
check(($cenv['primitive'] ?? '') === 'remove_site_certificate' && ($cenv['params'] ?? null) === array('name' => 'gone.example.com'),
	'routes as remove_site_certificate with only the certificate name', json_encode($cenv));
$c_msg = '';
try { JobCommandBuilder::build_remove_site_certificate($cert_victim, 'other.example.com'); } catch (Exception $e) { $c_msg = $e->getMessage(); }
check(strpos($c_msg, 'does not report a certificate') !== false, 'another site\'s certificate is refused', $c_msg);
$cert_present = jcb_decom_victim($host_cert, array('mgn_container_name' => 'decomsite41', 'mgn_install_state' => 'retired',
	'mgn_site_url' => 'https://gone.example.com', 'mgn_moved_check_state' => 'moved'));
$c_msg = '';
try { JobCommandBuilder::build_remove_site_certificate($cert_present, 'gone.example.com'); } catch (Exception $e) { $c_msg = $e->getMessage(); }
check(strpos($c_msg, 'not a removed old container') !== false && MovedSiteCheck::leftover_certificates($cert_present) === array(),
	'nothing is offered while the container is still on the host', $c_msg);
$kept_victim = jcb_decom_victim($host_cert, array('mgn_container_name' => 'decomsite42', 'mgn_install_state' => 'retired',
	'mgn_site_url' => 'https://kept.example.com', 'mgn_moved_check_state' => 'absent'));
jcb_decom_victim($host_cert, array('mgn_container_name' => 'decomsite43', 'mgn_site_url' => 'https://kept.example.com'));
$c_msg = '';
try { JobCommandBuilder::build_remove_site_certificate($kept_victim, 'kept.example.com'); } catch (Exception $e) { $c_msg = $e->getMessage(); }
check(strpos($c_msg, 'serves kept.example.com') !== false, 'a certificate a live site on the same host serves is kept', $c_msg);
list($host_nocert, $host_nocert_node) = jcb_host_with_agent();
$host_nocert_node->set('mgn_last_status_data', json_encode(array('ssl_certificates' => array(array('name' => 'gone.example.com')))));
$host_nocert_node->save();
$nocert_victim = jcb_decom_victim($host_nocert, array('mgn_container_name' => 'decomsite44', 'mgn_install_state' => 'retired',
	'mgn_site_url' => 'https://gone.example.com', 'mgn_moved_check_state' => 'absent'));
$c_msg = '';
try { JobCommandBuilder::build_remove_site_certificate($nocert_victim, 'gone.example.com'); } catch (Exception $e) { $c_msg = $e->getMessage(); }
check(strpos($c_msg, 'remove_site_certificate') !== false, 'a host agent without the word refuses, naming it', $c_msg);
foreach (array('', 'Gone.example.com', '../x', 'gone.example.com/x', '*.example.com') as $bad) {
	$c_msg = '';
	try { JobCommandBuilder::build_remove_site_certificate_primitive($host_cert_node, array('name' => $bad)); } catch (Exception $e) { $c_msg = $e->getMessage(); }
	check($c_msg !== '', "the envelope refuses '{$bad}'");
}

// data_root_migrate: a host's data onto its data root (one_data_root WP4).
// Nothing crosses the wire but the word; never a site container.
list($host_dr, $host_dr_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,data_root_migrate'));
$drenv = JobCommandBuilder::build_data_root_migrate($host_dr_node);
check(($drenv['primitive'] ?? '') === 'data_root_migrate' && ($drenv['params'] ?? null) === array(),
	'data_root_migrate routes the word with no parameters', json_encode($drenv));
list($host_nodr, $host_nodr_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status'));
$dr_msg = '';
try { JobCommandBuilder::build_data_root_migrate($host_nodr_node); } catch (Exception $e) { $dr_msg = $e->getMessage(); }
check(strpos($dr_msg, 'data_root_migrate') !== false, 'an agent without the word refuses, naming it', $dr_msg);
$dr_container = jcb_node(array('mgn_container_name' => 'drsite', 'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
	'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,data_root_migrate'));
$dr_msg = '';
try { JobCommandBuilder::build_data_root_migrate($dr_container); } catch (Exception $e) { $dr_msg = $e->getMessage(); }
check(strpos($dr_msg, 'is a site container') !== false, 'a site container is refused even when its agent has the word', $dr_msg);

// upgrade_preflight and restore_release_file (specs/release_file_repair.md).
list($host_pf, $host_pf_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,upgrade_preflight,restore_release_file'));
$pfenv = JobCommandBuilder::build_upgrade_preflight($host_pf_node);
check(($pfenv['primitive'] ?? '') === 'upgrade_preflight' && ($pfenv['params'] ?? null) === array(),
	'upgrade_preflight routes the word with no parameters', json_encode($pfenv));
$rrenv = JobCommandBuilder::build_restore_release_file($host_pf_node, 'public_html/utils/upgrade.php');
check(($rrenv['primitive'] ?? '') === 'restore_release_file' && ($rrenv['params'] ?? null) === array('file' => 'public_html/utils/upgrade.php'),
	'restore_release_file routes the word and the one file', json_encode($rrenv));
foreach (array('', 'public_html/index.php', '../etc/passwd', 'public_html/utils/upgrade.php/..', 'RELEASE_MANIFEST') as $bad) {
	$rr_msg = '';
	try { JobCommandBuilder::build_restore_release_file($host_pf_node, $bad); } catch (Exception $e) { $rr_msg = $e->getMessage(); }
	check($rr_msg !== '', "restore_release_file refuses '{$bad}'");
}
// repair_release_files: every differing file in one parameterless word (specs/release_file_repair_by_hash.md).
list($host_rf, $host_rf_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,upgrade_preflight,restore_release_file,repair_release_files'));
$rfenv = JobCommandBuilder::build_repair_release_files($host_rf_node);
check(($rfenv['primitive'] ?? '') === 'repair_release_files' && ($rfenv['params'] ?? null) === array(),
	'repair_release_files routes the word with no parameters', json_encode($rfenv));
$rf_msg = '';
try { JobCommandBuilder::build_repair_release_files($host_pf_node); } catch (Exception $e) { $rf_msg = $e->getMessage(); }
check(strpos($rf_msg, 'repair_release_files') !== false, 'an agent with restore_release_file but not repair_release_files refuses, naming the word', $rf_msg);
list($host_nopf, $host_nopf_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status'));
foreach (array('upgrade_preflight' => function () use ($host_nopf_node) { JobCommandBuilder::build_upgrade_preflight($host_nopf_node); },
	'repair_release_files' => function () use ($host_nopf_node) { JobCommandBuilder::build_repair_release_files($host_nopf_node); },
	'restore_release_file' => function () use ($host_nopf_node) { JobCommandBuilder::build_restore_release_file($host_nopf_node, 'public_html/utils/upgrade.php'); }) as $word => $call) {
	$pf_msg = '';
	try { $call(); } catch (Exception $e) { $pf_msg = $e->getMessage(); }
	check(strpos($pf_msg, $word) !== false, "an agent without {$word} refuses, naming it", $pf_msg);
}

// site_limits: a site's limits changed on its host without a rebuild
// (multi_tenant_docker_hosts WP6). An empty field is keep; at least one changes.
list($host_sl, $host_sl_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,site_limits'));
$slenv = JobCommandBuilder::build_site_limits($host_sl_node, 'starter7', '768M', '', ' 4G ');
check(($slenv['primitive'] ?? '') === 'site_limits'
	&& ($slenv['params'] ?? null) === array('name' => 'starter7', 'memory' => '768m', 'cpus' => 'keep', 'disk' => '4g'),
	'site_limits routes the site and three figures, an empty one as keep, lower-cased and trimmed', json_encode($slenv));
check(JobCommandBuilder::build_site_limits_primitive('a-1', 'keep', '0.5', 'none')['params'] === array('name' => 'a-1', 'memory' => 'keep', 'cpus' => '0.5', 'disk' => 'none'),
	'none and keep pass as words');
list($host_nosl, $host_nosl_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status'));
$sl_msg = '';
try { JobCommandBuilder::build_site_limits($host_nosl_node, 'starter7', '1g', '', ''); } catch (Exception $e) { $sl_msg = $e->getMessage(); }
check(strpos($sl_msg, 'site_limits') !== false, 'a host agent without site_limits refuses, naming it', $sl_msg);
foreach (array(array('', '1g', '', ''), array('Starter7', '1g', '', ''), array('a;b', '1g', '', ''),
		array('starter7', '', '', ''), array('starter7', 'keep', 'keep', 'keep'), array('starter7', '1 g', '', ''),
		array('starter7', '', '1;reboot', ''), array('starter7', '', '', '4'), array('starter7', '', '', '-4g')) as $bad) {
	$sl_msg = '';
	try { JobCommandBuilder::build_site_limits_primitive($bad[0], $bad[1], $bad[2], $bad[3]); } catch (Exception $e) { $sl_msg = $e->getMessage(); }
	check($sl_msg !== '', "the envelope refuses " . json_encode($bad));
}

// site_install and site_quiet_host (specs/site_container_engine.md D9): a
// dormant copy installed as a container on a host, and the host's half of its
// quiet state, each addressed to the host's own agent.
list($host_si, $host_si_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,site_install,site_quiet_host'));
$si_ok = array('name' => 'getjoinery_orgs', 'domain' => 'Orgs.GetJoinery.com', 'port' => 9083, 'release' => '0.8.496',
	'copy_of' => 417, 'copy_of_key' => base64_encode(str_repeat("\x0c", 32)), 'memory' => '384m');
$sienv = JobCommandBuilder::build_site_install($host_si_node, $si_ok);
check(($sienv['primitive'] ?? '') === 'site_install' && ($sienv['params'] ?? null) === array('name' => 'getjoinery_orgs',
		'domain' => 'orgs.getjoinery.com', 'port' => 9083, 'release' => '0.8.496', 'copy_of' => 417,
		'copy_of_key' => base64_encode(str_repeat("\x0c", 32)), 'memory' => '384m'),
	'site_install routes the copy\'s name, domain (lower-cased), port, release, source and key; no address of any plane', json_encode($sienv));
check(!isset(JobCommandBuilder::build_site_install_primitive(array_merge($si_ok, array('memory' => '')))['params']['memory']),
	'no memory limit sends none');
foreach (array('name' => 'Getjoinery', 'domain' => 'x', 'port' => 80, 'release' => 'latest', 'copy_of' => 0,
		'copy_of_key' => 'short', 'memory' => '1t') as $field => $bad) {
	$si_msg = '';
	try { JobCommandBuilder::build_site_install_primitive(array_merge($si_ok, array($field => $bad))); } catch (Exception $e) { $si_msg = $e->getMessage(); }
	check($si_msg !== '', "site_install refuses a bad {$field}", json_encode($bad));
}
list($host_nosi, $host_nosi_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status'));
foreach (array('site_install' => function () use ($host_nosi_node, $si_ok) { JobCommandBuilder::build_site_install($host_nosi_node, $si_ok); },
		'site_quiet_host' => function () use ($host_nosi_node) { JobCommandBuilder::build_site_quiet_host($host_nosi_node, 'sa', 'on', 'switchover'); },
		'discard_copy' => function () use ($host_nosi_node) { JobCommandBuilder::build_discard_copy($host_nosi_node, 'sa'); }) as $word => $call) {
	$si_msg = '';
	try { $call(); } catch (Exception $e) { $si_msg = $e->getMessage(); }
	check(strpos($si_msg, $word) !== false, "a host agent without {$word} refuses, naming it", $si_msg);
}
check(JobCommandBuilder::build_site_quiet_host($host_si_node, 'getjoinery_orgs', 'on', 'switchover')
		=== array('primitive' => 'site_quiet_host', 'params' => array('action' => 'on', 'name' => 'getjoinery_orgs', 'reason' => 'switchover')),
	'site_quiet_host on carries its reason, a switch-over');
check(JobCommandBuilder::build_site_quiet_host_primitive('getjoinery_orgs', 'off')
		=== array('primitive' => 'site_quiet_host', 'params' => array('action' => 'off', 'name' => 'getjoinery_orgs')),
	'and off carries none');
foreach (array(array('sa', 'on', ''), array('sa', 'on', 'live'), array('sa', 'on', 'copy'), array('sa', 'off', 'copy'), array('sa', 'clear', ''), array('Sa', 'on', 'copy'), array('a;b', 'off', '')) as $bad) {
	$si_msg = '';
	try { JobCommandBuilder::build_site_quiet_host_primitive($bad[0], $bad[1], $bad[2]); } catch (Exception $e) { $si_msg = $e->getMessage(); }
	check($si_msg !== '', 'site_quiet_host refuses ' . json_encode($bad));
}

// suspended_page: a site's suspended page on its host's proxy, addressed to
// the host's own agent, and only by a site name and show or clear.
list($host_sus, $host_sus_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,hold_container,suspended_page'));
foreach (array('show', 'clear') as $act) {
	$senv = JobCommandBuilder::build_suspended_page($host_sus_node, 'starter7', $act);
	check(($senv['primitive'] ?? '') === 'suspended_page' && ($senv['params'] ?? null) === array('action' => $act, 'name' => 'starter7'),
		"suspended_page {$act} routes with only the action and the site name", json_encode($senv));
}
list($host_nosus, $host_nosus_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,hold_container'));
$s_msg = '';
try { JobCommandBuilder::build_suspended_page($host_nosus_node, 'starter7', 'show'); } catch (Exception $e) { $s_msg = $e->getMessage(); }
check(strpos($s_msg, 'suspended_page') !== false, 'a host agent without suspended_page refuses, naming it', $s_msg);
foreach (array(array('', 'show'), array('Starter7', 'show'), array('../x', 'show'), array('a;reboot', 'show'),
		array('starter7', 'hide'), array('starter7', ''), array('starter7', 'suspend')) as $bad) {
	$s_msg = '';
	try { JobCommandBuilder::build_suspended_page_primitive($bad[0], $bad[1]); } catch (Exception $e) { $s_msg = $e->getMessage(); }
	check($s_msg !== '', "the envelope refuses '{$bad[0]}' '{$bad[1]}'");
}

// outbound_limits: a machine's outbound limits on or off, or their figures
// set, the machine's or one container site's (node_outbound_and_transfer WP5).
list($host_ol, $host_ol_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status,outbound_limits'));
foreach (array('on', 'off') as $act) {
	$oenv = JobCommandBuilder::build_outbound_limits($host_ol_node, array('action' => $act, 'ceiling' => ''));
	check(($oenv['primitive'] ?? '') === 'outbound_limits' && ($oenv['params'] ?? null) === array('action' => $act),
		"outbound_limits {$act} carries only the action", json_encode($oenv));
}
$oenv = JobCommandBuilder::build_outbound_limits($host_ol_node, array('action' => 'set', 'ceiling' => ' 500 ',
	'conn_rate' => '', 'conn_burst' => 'default', 'open_conns' => '512', 'site' => 'starter7'));
check(($oenv['params'] ?? null) === array('action' => 'set', 'ceiling' => '500', 'conn_burst' => 'default', 'open_conns' => '512', 'site' => 'starter7'),
	'outbound_limits set carries the figures given, trimmed, an empty one left out, and the site', json_encode($oenv));
$oenv = JobCommandBuilder::build_outbound_limits($host_ol_node, array('action' => 'set', 'ceiling' => 'off'));
check(($oenv['params'] ?? null) === array('action' => 'set', 'ceiling' => 'off'), 'a ceiling may be off, for the machine', json_encode($oenv));
list($host_nool, $host_nool_node) = jcb_host_with_agent(array('mgn_agent_primitives' => 'check_status'));
$o_msg = '';
try { JobCommandBuilder::build_outbound_limits($host_nool_node, array('action' => 'off')); } catch (Exception $e) { $o_msg = $e->getMessage(); }
check(strpos($o_msg, 'outbound_limits') !== false, 'an agent without outbound_limits refuses, naming it', $o_msg);
foreach (array(array('action' => 'toggle'), array('action' => 'set'), array('action' => 'set', 'ceiling' => '', 'site' => 'starter7'),
		array('action' => 'set', 'ceiling' => '0'), array('action' => 'set', 'ceiling' => '200mbit'), array('action' => 'set', 'conn_rate' => 'off'),
		array('action' => 'set', 'open_conns' => '1;reboot'), array('action' => 'set', 'ceiling' => '200', 'site' => '../x'),
		array('action' => 'set', 'ceiling' => '200', 'site' => 'Starter7')) as $bad) {
	$o_msg = '';
	try { JobCommandBuilder::build_outbound_limits_primitive($bad); } catch (Exception $e) { $o_msg = $e->getMessage(); }
	check($o_msg !== '', 'the envelope refuses ' . json_encode($bad));
}
// A machine this plane creates is installed with the plane's figures.
harness_set_setting_mem('server_manager_outbound_ceiling_mbit', '150');
harness_set_setting_mem('server_manager_outbound_conn_rate', '30');
harness_set_setting_mem('server_manager_outbound_conn_burst', ' ');
harness_set_setting_mem('server_manager_outbound_open_conns', 'lots');
check(JobCommandBuilder::outbound_install_flags() === ' --outbound-ceiling=150 --outbound-conn-rate=30 --outbound-set-by=plane',
	'the plane\'s figures become install.sh flags, saying the plane set them; an empty one or one that is not a figure is left out', JobCommandBuilder::outbound_install_flags());
harness_set_setting_mem('server_manager_outbound_ceiling_mbit', 'off');
check(JobCommandBuilder::outbound_install_flags() === ' --outbound-ceiling=off --outbound-conn-rate=30 --outbound-set-by=plane', 'a ceiling of off is passed as off');
foreach (array('server_manager_outbound_ceiling_mbit', 'server_manager_outbound_conn_rate', 'server_manager_outbound_conn_burst', 'server_manager_outbound_open_conns') as $ol_name) {
	harness_set_setting_mem($ol_name, '');
}

// moved_site_check: the same proof, removing nothing, addressed to the host
// like the removal. Only for the old machine of a switch-over.
list($host_mc, $host_mc_node) = jcb_host_with_agent(array('mgn_agent_version' => JobCommandBuilder::MOVED_SITE_HELD_MIN_AGENT_VERSION,
	'mgn_agent_primitives' => 'check_status,decommission_site,decommission_moved_site,moved_site_check'));
$mc_victim = jcb_decom_victim($host_mc, array('mgn_container_name' => 'decomsite14',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
jcb_moved_new_server($mc_victim);
$mcenv = JobCommandBuilder::build_moved_site_check($mc_victim);
check(($mcenv['primitive'] ?? '') === 'moved_site_check' && ($mcenv['params'] ?? null) === array('site' => 'decomsite14'),
	'the old machine of a switch-over is checked as moved_site_check with only the site name', json_encode($mcenv));
$mc_live = jcb_decom_victim($host_mc, array('mgn_container_name' => 'decomsite15'));
$mc_msg = '';
try { JobCommandBuilder::build_moved_site_check($mc_live); } catch (Exception $e) { $mc_msg = $e->getMessage(); }
check(strpos($mc_msg, 'not the old container of a switch-over') !== false && !MovedSiteCheck::applies($mc_live),
	'a live container has no moved domain to check', $mc_msg);
$mc_msg = '';
try { JobCommandBuilder::build_moved_site_check($decom_retired); } catch (Exception $e) { $mc_msg = $e->getMessage(); }
check(strpos($mc_msg, 'moved_site_check') !== false,
	'a host agent without moved_site_check refuses, naming the word', $mc_msg);
$mc_old = jcb_decom_victim($host_mc, array('mgn_container_name' => 'decomsite16',
	'mgn_install_state' => 'retired', 'mgn_joinery_version' => '0.8.300'));
$mc_msg = '';
try { JobCommandBuilder::build_moved_site_check($mc_old); } catch (Exception $e) { $mc_msg = $e->getMessage(); }
check(strpos($mc_msg, 'routing-probe') !== false, 'an old machine below the routing-probe release cannot be checked', $mc_msg);
// A removal open on the host writes the same probe file: no check alongside it.
jcb_held_for($mc_victim, 15);
$mc_busy = ManagementJob::createFromBuild($host_mc_node->key, 'decommission_node',
	JobCommandBuilder::build_decommission_node($mc_victim),
	array('victim_node_id' => (int)$mc_victim->key, 'site' => 'decomsite14'), 1);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $mc_busy->key);
$mc_msg = '';
try { JobCommandBuilder::build_moved_site_check($mc_victim); } catch (Exception $e) { $mc_msg = $e->getMessage(); }
check(strpos($mc_msg, 'site removal pending or running') !== false,
	'a check refuses while a removal is open on the host', $mc_msg);

// A destructive operation the node does not report is never routed at, even
// to an agent that can ask its own operator.
check(JobCommandBuilder::has_primitive($decom_host_node, 'no_such_destructive_op') === false,
	'a destructive word the node does not report is refused');

section('Placement records: the FK survives what the host-row lifecycle does');

// A port reserved under a soft-deleted host row stays reserved on the machine:
// the allocator unions siblings across every host row sharing the address,
// deleted rows included (P-18 across a delete-and-re-mint).
$suffix_pa = bin2hex(random_bytes(3));
$host_old_row = new ManagedHost(NULL);
$host_old_row->set('mgh_slug', 'harnesstest-portpool-' . $suffix_pa);
$host_old_row->set('mgh_name', harness_fixture_name('PortPool ' . $suffix_pa));
$host_old_row->set('mgh_host', '192.0.2.99');
$host_old_row->prepare();
$host_old_row->save();
$host_old_row->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $host_old_row->key);
$ported = jcb_node(array('mgn_host' => '192.0.2.99', 'mgn_mgh_managed_host_id' => $host_old_row->key,
	'mgn_container_name' => 'portpoolsite', 'mgn_port' => 9055));
$host_old_row->soft_delete();
$reminted = jcb_node(array('mgn_host' => '192.0.2.99', 'mgn_container_name' => 'portpoolsite2'));
$new_host = ManagedHost::ensure_for_node($reminted);
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $new_host->key);
check((int)$new_host->key !== (int)$host_old_row->key,
	'a deleted host row is re-minted, not resurrected');
check(JobCommandBuilder::next_container_port($new_host->key, (int)$reminted->key) === 9056,
	'a port reserved under the deleted row is still reserved on the machine',
	(string)JobCommandBuilder::next_container_port($new_host->key, (int)$reminted->key));

// A host record made for a node is filed where the node is, whatever this
// management node's default account. A handover onto a management node whose
// default is the test account once filed a production host, and so every
// site on it, as test boxes.
foreach (array(CloudAccounts::MAIN, CloudAccounts::TEST, CloudAccounts::CUSTOMER) as $n_acct => $filed) {
	$filed_node = jcb_node(array('mgn_host' => '192.0.2.' . (120 + $n_acct), 'mgn_container_name' => 'filed' . $n_acct,
		'mgn_cloud_account' => $filed));
	$filed_host = ManagedHost::ensure_for_node($filed_node);
	harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $filed_host->key);
	check((string)$filed_host->get('mgh_cloud_account') === $filed, "a host made for a node filed as {$filed} is filed as {$filed}",
		(string)$filed_host->get('mgh_cloud_account'));
}
$unfiled_node = jcb_node(array('mgn_host' => '192.0.2.130', 'mgn_container_name' => 'unfiled'));
$unfiled_node->set('mgn_cloud_account', '');
$unfiled_host = ManagedHost::ensure_for_node($unfiled_node);
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $unfiled_host->key);
check((string)$unfiled_host->get('mgh_cloud_account') === CloudAccounts::MAIN,
	'a host made for a saved node with no account is filed as main, as the node reads',
	(string)$unfiled_host->get('mgh_cloud_account'));

// Duplicate host rows for one address: every caller converges on the oldest.
$dup_row = new ManagedHost(NULL);
$dup_row->set('mgh_slug', 'harnesstest-dup-' . $suffix_pa);
$dup_row->set('mgh_name', harness_fixture_name('Dup ' . $suffix_pa));
$dup_row->set('mgh_host', '192.0.2.99');
$dup_row->prepare();
$dup_row->save();
$dup_row->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $dup_row->key);
$converge = jcb_node(array('mgn_host' => '192.0.2.99'));
$picked = ManagedHost::ensure_for_node($converge);
check((int)$picked->key === (int)min((int)$new_host->key, (int)$dup_row->key),
	'ensure_for_node picks the oldest live row for an address, deterministically');

// A long hostname mints a row instead of overflowing mgh_slug (varchar 50).
$long_node = jcb_node(array('mgn_host' => str_repeat('very-long-hostname.', 5) . 'example.com'));
$long_host = ManagedHost::ensure_for_node($long_node);
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $long_host->key);
check(strlen($long_host->get('mgh_slug')) <= 50,
	'a minted slug fits the column whatever the address length', $long_host->get('mgh_slug'));

section('Status dot: uptime fallback when there is no status-check data');

// An uptime-only / skip-Joinery node (a relay) never runs the SSH status check, so
// it has no status_data. The dot must reflect the uptime result rather than sit grey.
$dot_up = jcb_node(array('mgn_uptime_enabled' => true, 'mgn_uptime_last_status' => 'up'));
check(JobCommandBuilder::status_color_for_node($dot_up, null, false) === 'success',
	'uptime-up node with no status data shows green');
$dot_down = jcb_node(array('mgn_uptime_enabled' => true, 'mgn_uptime_last_status' => 'down'));
check(JobCommandBuilder::status_color_for_node($dot_down, null, false) === 'danger',
	'uptime-down node with no status data shows red');
$dot_pending = jcb_node(array('mgn_uptime_enabled' => true, 'mgn_uptime_last_status' => ''));
check(JobCommandBuilder::status_color_for_node($dot_pending, null, false) === 'secondary',
	'uptime enabled but not yet checked stays grey');
$dot_none = jcb_node(array('mgn_uptime_enabled' => false));
check(JobCommandBuilder::status_color_for_node($dot_none, null, false) === 'secondary',
	'no status data and no uptime monitoring stays grey');
// A hard state still dominates the uptime fallback.
$dot_failed = jcb_node(array('mgn_uptime_enabled' => true, 'mgn_uptime_last_status' => 'up',
	'mgn_install_state' => 'install_failed'));
check(JobCommandBuilder::status_color_for_node($dot_failed, null, false) === 'danger',
	'install_failed still shows red even when uptime is up');

// A skip-Joinery node (relay): a FAILED status check must not override uptime-up —
// the SSH status check is expected to fail on it and is not its health signal.
$dot_relay = jcb_node(array('mgn_skip_joinery_checks' => true,
	'mgn_uptime_enabled' => true, 'mgn_uptime_last_status' => 'up'));
check(JobCommandBuilder::status_color_for_node($dot_relay, null, true) === 'success',
	'skip-Joinery uptime-up node stays green even when its status check failed');
$dot_relay_down = jcb_node(array('mgn_skip_joinery_checks' => true,
	'mgn_uptime_enabled' => true, 'mgn_uptime_last_status' => 'down'));
check(JobCommandBuilder::status_color_for_node($dot_relay_down, null, false) === 'danger',
	'skip-Joinery uptime-down node shows red');

section('Status dot: a plugin check the node reports as not passing fails it');

// plugin_checks is the node's recorded result of the checks its plugins declare
// fleet_report. The mailbox's search-index count is one: a copy nobody holds
// is a disk filling, so it reads red the way a full disk does.
$pc_measured = array('disk_usage_percent' => 40, 'postgres_status' => 'accepting connections',
	'load_1m' => 0.2);
$pc_passing = $pc_measured + array('plugin_checks' => array('checked' => gmdate('Y-m-d H:i:s'), 'checks' => array(
	array('plugin' => 'mailbox', 'key' => 'search_index_storage', 'label' => 'one file per owner',
		'state' => 'verified', 'reason' => ''))));
$pc_failing = $pc_measured + array('plugin_checks' => array('checked' => gmdate('Y-m-d H:i:s'), 'checks' => array(
	array('plugin' => 'mailbox', 'key' => 'search_index_storage', 'label' => 'one file per owner',
		'state' => 'unmet', 'reason' => '1 search-index copy from before the move that no file record holds'))));
$pc_node = jcb_node(array('mgn_last_status_check' => gmdate('Y-m-d H:i:s')));
$fold = function ($measured) { return JobResultProcessor::fold_status_data(null, $measured, 'primitive'); };
check(JobCommandBuilder::status_color_for_node($pc_node, $fold($pc_measured), false) === 'success',
	'a node reporting no plugin checks is not failed by their absence');
check(JobCommandBuilder::status_color_for_node($pc_node, $fold($pc_passing), false) === 'success',
	'a node whose plugin checks all pass stays green');
check(JobCommandBuilder::status_color_for_node($pc_node, $fold($pc_failing), false) === 'danger',
	'a node reporting a plugin check that does not pass shows red');
$pc_named = JobCommandBuilder::plugin_checks_failing($fold($pc_failing));
check(count($pc_named) === 1 && $pc_named[0]['key'] === 'search_index_storage'
	&& strpos($pc_named[0]['reason'], 'no file record holds') !== false,
	'and the failing check is named with the node\'s reason', json_encode($pc_named));
check(JobCommandBuilder::plugin_checks_failing(array('plugin_checks' => 'not a report')) === array(),
	'a malformed report names nothing rather than throwing');

section('Status dot: an unmet vault host check shows amber, not red');

// Swap in the clear or core dumps on let an open vault window's key reach the
// disk. That is posture, so the badge goes amber (security_weak_spots_2026_11 WP3).
$vh_met = $pc_measured + array('vault_host' => array('checked' => 5, 'unmet' => 0, 'unmet_checks' => array(), 'unknown' => 0));
$vh_unmet = $pc_measured + array('vault_host' => array('checked' => 5, 'unmet' => 1,
	'unmet_checks' => array('swap_off_or_encrypted'), 'unknown' => 0));
check(JobCommandBuilder::status_color_for_node($pc_node, $fold($vh_met), false) === 'success',
	'a node whose vault host checks are met stays green');
check(JobCommandBuilder::status_color_for_node($pc_node, $fold($vh_unmet), false) === 'warning',
	'a node with one unmet shows amber');

// ---------------------------------------------------------------------------
section('Nothing composes work that nothing will run');

// The agent's plane-local queue is gone. It was the executor for every step
// type but one, so a builder that emits a step list today is composing a job
// that would sit 'pending' for ever — visible on the dashboard as waiting, and
// waiting on nobody.
//
// Two assertions hold that shut, and they are deliberately different in kind.
// The first reads the source, so a NEW builder emitting a dead step type fails
// here rather than in production. The second exercises the refusal, so the
// guard cannot be quietly weakened while the source still looks right.

$builder_source = file_get_contents(PathHelper::getIncludePath(
	'plugins/server_manager/includes/JobCommandBuilder.php'));

// The step types whose executor was the local queue. `api` is among them: the
// management API itself is alive and this plane still probes it, but no JOB
// travels over it any more.
foreach (array('local', 'scp', 'api', 'ssh') as $dead_type) {
	$emitted = substr_count($builder_source, "'type' => '{$dead_type}'");
	check($emitted === 0, "builders emit no '{$dead_type}' step (found {$emitted})");
}

// A step list has no executor at all, whatever its job type.
foreach (array('check_status', 'install_node') as $orphan_type) {
	$refused = false;
	try {
		ManagementJob::createJob($api_node->key, $orphan_type,
			array(array('type' => 'local', 'label' => 'Orphan', 'cmd' => 'true')), null, null);
	} catch (Exception $e) {
		$refused = strpos($e->getMessage(), 'nothing will run') !== false;
	}
	check($refused, "createJob refuses a step list filed as {$orphan_type}");
}

section('Root keys: only a bare key is ever put on root');
check(JobCommandBuilder::root_key_lines("ssh-rsa AAAB+/= c\nfrom=\"1.2.3.4\" ssh-rsa AAAB x\nnot a key") === array('ssh-rsa AAAB+/= c'),
	'root_key_lines keeps bare keys only');
check(JobCommandBuilder::root_key_lines("from=\"10.0.0.1\" ssh-rsa AAAB a \xC3\x85 ssh-rsa AAAB x\nfrom=\"10.0.0.1\" ssh-rsa AAAB \xC3\x85ssh-rsa AAAB x") === [],
	'a letter in the comment does not cut a line in two and free the key from its options');

section('verify_backup: the same links as a Prepare, plus a level, and nothing destructive');

// A node whose agent ships verify_backup, naming a shelf of its own. Backup storage
// listing is stood in for, so this signs no real link and needs no bucket.
$verify_bkt = new BackupTarget(NULL);
$verify_bkt->set('bkt_name', harness_fixture_name('Verify Target ' . bin2hex(random_bytes(3))));
$verify_bkt->set('bkt_provider', 'b2');
$verify_bkt->set('bkt_bucket', 'harness-verify-bucket');
$verify_bkt->set('bkt_enabled', true);
$verify_bkt->set('bkt_credentials', json_encode(array('key_id' => 'k', 'application_key' => 'a')));
$verify_bkt->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $verify_bkt->key);
$verify_node = jcb_node(array(
	'mgn_web_root'             => '/var/www/html/verifysite/public_html',
	'mgn_slug'                 => 'verifysite',
	'backup_target_id' => $verify_bkt->key,
	'mgn_agent_public_key'     => base64_encode(str_repeat("\x03", 32)),
	'mgn_agent_version'        => AgentVocabulary::FLOOR));
$verify_target = JobCommandBuilder::get_target($verify_node);
if (!$verify_target) {
	harness_skip('verify_backup builder', 'no enabled backup target on this management node to resolve a shelf against');
} else {
	$vprefix = rtrim((string)($verify_target->get('bkt_path_prefix') ?: 'joinery-backups'), '/')
		. '/verifysite/manager/chain-20260901_040000/';
	$vlisting = array(
		array('key' => $vprefix . 'manifest.json',          'size' => 900),
		array('key' => $vprefix . 'files-0000.tar.gz.enc',  'size' => 1000),
		array('key' => $vprefix . 'files-0001.tar.gz.enc',  'size' => 200),
		array('key' => $vprefix . 'db-0001.sql.gz.enc',     'size' => 110),
		array('key' => $vprefix . 'sub/dir/escape.enc',     'size' => 5),   // not a bare name: never signed
	);
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting);
	harness_defer(function () { JobCommandBuilder::set_shelf_listing_for_tests(null); });

	foreach (array(1, 4, 0, '') as $bad_level) {
		$threw = '';
		try {
			JobCommandBuilder::build_verify_backup($verify_node, array(
				'chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => $bad_level));
		} catch (Exception $e) { $threw = $e->getMessage(); }
		check(strpos($threw, 'level') !== false, 'level ' . var_export($bad_level, true) . ' is refused, naming the two that exist', $threw);
	}
	$threw = '';
	try {
		JobCommandBuilder::build_verify_backup($verify_node, array('chain_id' => '', 'profile' => 'manager', 'level' => 2));
	} catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'chain id') !== false, 'a missing chain id is refused', $threw);

	$staged = JobCommandBuilder::build_stage_chain($verify_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'));
	$verify = JobCommandBuilder::build_verify_backup($verify_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 2));
	check($verify['primitive'] === 'verify_backup', 'it is the verify_backup primitive');
	check(($verify['params']['level'] ?? null) === 2, 'and carries its level');
	check(!isset($verify['params']['seq']), 'no run number travels unless asked for — the node verifies the newest');
	// The same objects, signed for each primitive's own claim budget: the link
	// path is identical, the expiry is the operation's.
	$strip = function ($url) { return strtok((string)$url, '?'); };
	check($strip($verify['params']['manifest_url']) === $strip($staged['params']['manifest_url'])
		&& array_map($strip, $verify['params']['artifact_urls']) === array_map($strip, $staged['params']['artifact_urls'])
		&& $verify['params']['chain_id'] === $staged['params']['chain_id']
		&& $verify['params']['profile'] === $staged['params']['profile'],
		'it signs exactly the link set a Prepare signs — one signing body, two primitives');
	check(strpos($verify['params']['manifest_url'], 'X-Amz-Expires=' . ManagementJob::PRIMITIVE_CLAIM_BUDGETS['verify_backup']) !== false
		&& strpos($staged['params']['manifest_url'], 'X-Amz-Expires=' . ManagementJob::PRIMITIVE_CLAIM_BUDGETS['stage_chain']) !== false,
		'each link expires with the claim budget of the job that carries it');
	check(array_keys($verify['params']['artifact_urls']) === array('files-0000.tar.gz.enc', 'files-0001.tar.gz.enc', 'db-0001.sql.gz.enc'),
		'every bare-named object under the set is signed and nothing keyed by a path is',
		implode(',', array_keys($verify['params']['artifact_urls'])));
	$vjson = (string)json_encode($verify);
	check(strpos($vjson, 'recovery') === false && strpos($vjson, 'credential') === false
		&& strpos($vjson, 'access_key') === false,
		'no key and no credential travel', $vjson);

	$verify3 = JobCommandBuilder::build_verify_backup($verify_node, array(
		'chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 3, 'seq' => 1));
	check(($verify3['params']['level'] ?? null) === 3 && ($verify3['params']['seq'] ?? null) === 1,
		'a rehearsal of a chosen run carries level 3 and that run');

	// An agent too old to know the primitive is refused with the floor named.
	$old_node = jcb_node(array(
		'mgn_web_root'             => '/var/www/html/oldsite/public_html',
		'mgn_slug'                 => 'verifysite-old',
		'backup_target_id' => $verify_bkt->key,
		'mgn_agent_public_key'     => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'        => '1.23.0'));
	$threw = '';
	try {
		JobCommandBuilder::build_verify_backup($old_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 2));
	} catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, AgentVocabulary::FLOOR) !== false && strpos($threw, 'update this node') !== false,
		'an agent below the floor is refused verify_backup, naming the floor and the fix', $threw);

	// ── Offloaded files ─────────────────────────────────────────────────────
	// The chain's newest run carries an index; the plane reads it, signs a
	// link per epoch envelope it names, and for a rehearsal the sample — to
	// an agent whose verify_backup accepts the links. An older agent gets
	// the request it always got.
	$vindex = array('version' => 1, 'profile' => 'manager', 'run' => 'chain-20260901_040000/1', 'created' => '2026-09-02T04:00:00Z',
		'epochs' => array('epoch-20260801_000000', 'epoch-20260901_000000'), 'objects' => array(
		array('name' => 'beach.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4000, 'object_sha256' => str_repeat('a', 64), 'stored' => true),
		array('name' => 'dune.png',  'epoch' => 'epoch-20260901_000000', 'object_bytes' => 1200, 'object_sha256' => str_repeat('b', 64), 'stored' => true),
		array('name' => 'waiting.jpg', 'epoch' => '', 'object_bytes' => 0, 'object_sha256' => '', 'stored' => false),
	));
	$vindex0 = array_merge($vindex, array('run' => 'chain-20260901_040000/0', 'epochs' => array('epoch-20260801_000000'),
		'objects' => array($vindex['objects'][0])));
	$oprefix = str_replace('/verifysite/', '/verifysite-objects/', $vprefix);
	$vlisting_o = array();
	foreach ($vlisting as $o) { $o['key'] = str_replace('/verifysite/', '/verifysite-objects/', $o['key']); $vlisting_o[] = $o; }
	$vlisting_o[] = array('key' => $oprefix . 'objects-0000.json.gz', 'size' => 300);
	$vlisting_o[] = array('key' => $oprefix . 'objects-0001.json.gz', 'size' => 310);
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_o, array(
		$oprefix . 'objects-0000.json.gz' => $vindex0,
		$oprefix . 'objects-0001.json.gz' => $vindex,
	));
	$objects_node = jcb_node(array(
		'mgn_web_root'             => '/var/www/html/verifysite/public_html',
		'mgn_slug'                 => 'verifysite-objects',
		'backup_target_id' => $verify_bkt->key,
		'mgn_agent_public_key'     => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'        => AgentVocabulary::FLOOR));
	$vbase = dirname(rtrim($oprefix, '/')) . '/';
	$v2 = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 2));
	check(array_keys($v2['params']['epoch_envelope_urls'] ?? array()) === array('epoch-20260801_000000', 'epoch-20260901_000000'),
		'a level-2 request carries a signed link per epoch the newest run\'s index names', json_encode(array_keys($v2['params']['epoch_envelope_urls'] ?? array())));
	check($strip($v2['params']['epoch_envelope_urls']['epoch-20260901_000000']) === 'https://shelf.invalid/' . $vbase . 'objects/epoch-20260901_000000/envelope.json',
		'the link names objects/{epoch}/envelope.json under the node\'s manager prefix', $v2['params']['epoch_envelope_urls']['epoch-20260901_000000']);
	check(!isset($v2['params']['object_urls']), 'and no object links: level 2 opens envelopes only');
	check(strpos($v2['params']['epoch_envelope_urls']['epoch-20260801_000000'], 'X-Amz-Expires=' . ManagementJob::PRIMITIVE_CLAIM_BUDGETS['verify_backup']) !== false,
		'the envelope links expire with the verify job');
	$v3 = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 3));
	check(array_keys($v3['params']['object_urls'] ?? array()) === array('beach.jpg', 'dune.png'),
		'a rehearsal also carries the sample — every stored object of a small store, largest first, never one waiting', json_encode(array_keys($v3['params']['object_urls'] ?? array())));
	check($strip($v3['params']['object_urls']['dune.png']) === 'https://shelf.invalid/' . $vbase . 'objects/epoch-20260901_000000/dune.png.enc',
		'each object link names objects/{epoch}/{name}.enc');
	$v30 = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 3, 'seq' => 0));
	check(array_keys($v30['params']['epoch_envelope_urls']) === array('epoch-20260801_000000') && array_keys($v30['params']['object_urls']) === array('beach.jpg'),
		'a verify of a chosen run reads that run\'s index', json_encode($v30['params']['object_urls'] ?? null));
	$vjson = (string)json_encode($v3);
	check(strpos($vjson, 'recovery') === false && strpos($vjson, 'credential') === false && strpos($vjson, 'access_key') === false,
		'still no key and no credential travel', $vjson);
	JobCommandBuilder::set_shelf_listing_for_tests(array_slice($vlisting_o, 0, count($vlisting)));
	$v_none = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 3));
	check(!isset($v_none['params']['epoch_envelope_urls']) && !isset($v_none['params']['object_urls']),
		'a chain whose runs carry no index gets no object links');
	// The newest run wrote no index (it ran before the agent could carry
	// offloaded files); an older run's index is not sent for it.
	$vlisting_gap = $vlisting_o;
	$vlisting_gap[] = array('key' => $oprefix . 'files-0002.tar.gz.enc', 'size' => 210);
	$vlisting_gap[] = array('key' => $oprefix . 'db-0002.sql.gz.enc',    'size' => 120);
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_gap, array(
		$oprefix . 'objects-0000.json.gz' => $vindex0,
		$oprefix . 'objects-0001.json.gz' => $vindex,
	));
	$v_gap = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 3));
	check(!isset($v_gap['params']['epoch_envelope_urls']) && !isset($v_gap['params']['object_urls']),
		'a newest run with no index gets no object links, even when an older run has one', json_encode($v_gap['params']));
	$v_gap1 = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 3, 'seq' => 1));
	check(array_keys($v_gap1['params']['object_urls'] ?? array()) === array('beach.jpg', 'dune.png'), 'while naming run 1 still reads run 1\'s index');

	// ── A long chain: every object's link in one job ─────────────────────────
	// A chain job signs every object in the chain, runs × artifacts per run.
	// The longest chain the engine writes (181 runs of up to five artifacts)
	// goes out whole; one past CHAIN_LINKS_MAX is refused at build. Whether a
	// given node's agent can take it is answered at dispatch, from its claim.
	$long_listing = array(array('key' => $vprefix . 'manifest.json', 'size' => 900));
	for ($s = 0; $s < 181; $s++) {
		foreach (array('code-%04d.tar.gz.enc', 'data-%04d.tar.gz.enc', 'pgdata-%04d.tar.gz.enc', 'meta-%04d.tar.gz.enc', 'objects-%04d.json.gz') as $fmt) {
			$long_listing[] = array('key' => $vprefix . sprintf($fmt, $s), 'size' => 100);
		}
	}
	JobCommandBuilder::set_shelf_listing_for_tests($long_listing);
	$long_args = array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager');

	$long_stage  = JobCommandBuilder::build_stage_chain($verify_node, $long_args);
	$long_verify = JobCommandBuilder::build_verify_backup($verify_node, $long_args + array('level' => 2));
	check($long_stage['primitive'] === 'stage_chain' && count($long_stage['params']['artifact_urls']) === 905,
		'the whole long chain goes out as one stage_chain job', count($long_stage['params']['artifact_urls']));
	check($long_verify['primitive'] === 'verify_backup' && count($long_verify['params']['artifact_urls']) === 905,
		'and as one verify_backup job');
	check(ManagementJob::params_ceiling('stage_chain') === ManagementJob::CHAIN_PARAMS_BYTES
		&& ManagementJob::params_ceiling('verify_backup') === ManagementJob::CHAIN_PARAMS_BYTES
		&& ManagementJob::params_ceiling('restore_objects') === ManagementJob::MAX_PARAMS_BYTES,
		'only the chain words carry the larger params ceiling');

	$over = $long_listing;
	for ($s = 181; count($over) <= ManagementJob::CHAIN_LINKS_MAX + 1; $s++) {
		$over[] = array('key' => $vprefix . sprintf('data-%04d.tar.gz.enc', $s), 'size' => 100);
	}
	JobCommandBuilder::set_shelf_listing_for_tests($over);
	$threw = '';
	try { JobCommandBuilder::build_stage_chain($verify_node, $long_args); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, (ManagementJob::CHAIN_LINKS_MAX + 1) . ' objects') !== false && strpos($threw, 'fresh chain') !== false,
		'one object past CHAIN_LINKS_MAX is refused at build', $threw);
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting);

	// At dispatch: the claim says how much its agent reads.
	$as_sent = json_decode(json_encode(array('node_id' => 7, 'claim_bytes' => 1048576)), true);
	check(AgentChannelEndpoint::validation_error(AgentChannelEndpoint::known_claim_fields($as_sent), AgentChannelEndpoint::claim_request_spec()) === null,
		'a claim carrying claim_bytes, as the agent sends it, passes the claim intake');
	$long_bytes = strlen((string)json_encode($long_stage['params']));
	$new_claim  = array('claim_bytes' => AgentChannelEndpoint::MAX_CLAIM_BODY);
	check(ManagementJob::CHAIN_PARAMS_BYTES + 4096 === AgentChannelEndpoint::MAX_CLAIM_BODY
		&& AgentChannelEndpoint::claim_body_limit($new_claim) === AgentChannelEndpoint::MAX_CLAIM_BODY
		&& AgentChannelEndpoint::claim_body_limit(array()) === AgentChannelEndpoint::MAX_JOB_BODY
		&& AgentChannelEndpoint::claim_body_limit(array('claim_bytes' => 50 * 1048576)) === AgentChannelEndpoint::MAX_CLAIM_BODY,
		'a claim is held to what its agent reports, never past MAX_CLAIM_BODY, and to MAX_JOB_BODY when it reports none');
	check(AgentChannelEndpoint::dispatch_refusal($new_claim, 'stage_chain', $long_stage['params'], $long_bytes + 200, $verify_node) === '',
		'the long chain goes to an agent that reports claim_bytes');
	$old_refusal = AgentChannelEndpoint::dispatch_refusal(array(), 'stage_chain', $long_stage['params'], $long_bytes + 200, $verify_node);
	check(strpos($old_refusal, 'never dispatched') !== false && strpos($old_refusal, 'Needs a newer agent') !== false,
		'and is refused at dispatch to one that does not, naming the update', $old_refusal);
	$links65 = array('artifact_urls' => array_fill_keys(array_map(function ($i) { return sprintf('files-%04d.tar.gz.enc', $i); }, range(0, 64)), 'https://x.invalid/o'));
	$links64 = array('artifact_urls' => array_slice($links65['artifact_urls'], 0, 64, true));
	check(strpos(AgentChannelEndpoint::dispatch_refusal(array(), 'verify_backup', $links65, 5000, $verify_node), '65 objects') !== false
		&& AgentChannelEndpoint::dispatch_refusal(array(), 'verify_backup', $links64, 5000, $verify_node) === ''
		&& AgentChannelEndpoint::dispatch_refusal(array(), 'restore_objects', $links65, 5000, $verify_node) === '',
		'an agent before claim_bytes is sent 64 chain links and refused the 65th; other words are not counted');

	// ── restore_objects: the index by link, then pages of links ─────────────
	// (specs/implemented/backup_offloaded_files.md § Restore). A survey carries the run's
	// index and its epochs' envelopes; a page carries what fits of the names it is
	// given, with the envelope of each epoch those objects are sealed under.
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetObjectRestore.php'));
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_o, array(
		$oprefix . 'objects-0000.json.gz' => $vindex0,
		$oprefix . 'objects-0001.json.gz' => $vindex,
	));
	$survey = JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'));
	check($survey['primitive'] === 'restore_objects' && $survey['count'] === 0, 'a request with no names is the survey');
	check(array_keys($survey['params']) === array('chain_id', 'profile', 'seq', 'mode', 'index_url', 'epoch_envelope_urls'),
		'it carries the run, the mode, the index link and the envelopes, and no object links', json_encode(array_keys($survey['params'])));
	check(array_keys($survey['params']['epoch_envelope_urls'] ?? array()) === array('epoch-20260801_000000', 'epoch-20260901_000000')
		&& $strip($survey['params']['epoch_envelope_urls']['epoch-20260801_000000']) === 'https://shelf.invalid/' . $vbase . 'objects/epoch-20260801_000000/envelope.json',
		'the envelope of every epoch the run has files under, so the node knows which it can open before any page', json_encode($survey['params']));
	$years = $vindex; $years['objects'] = array();
	for ($i = 0; $i < 70; $i++) {
		$years['objects'][] = array('name' => 'f' . $i . '.jpg', 'epoch' => 'epoch-' . gmdate('Ymd_His', 1700000000 + $i * 86400),
			'object_bytes' => 1, 'object_sha256' => str_repeat('a', 64), 'stored' => true);
	}
	$capped = FleetObjectRestore::survey_envelopes($years, array('chain_id' => 'c'), function ($r) { return 'https://shelf.invalid/' . $r . '?' . str_repeat('s', 400); });
	$linked = array_keys($capped['epoch_envelope_urls']);
	check(count($linked) > 40 && count($linked) <= BackupObjectRestore::MAX_EPOCHS && end($linked) === $years['objects'][69]['epoch']
		&& strlen(json_encode($capped)) <= ManagementJob::MAX_PARAMS_BYTES,
		'more epochs than a request takes: the newest are linked, within the job\'s size', count($linked) . ' ' . strlen(json_encode($capped)));
	check($survey['params']['seq'] === 1 && $survey['params']['mode'] === 'missing'
		&& $strip($survey['params']['index_url']) === 'https://shelf.invalid/' . $oprefix . 'objects-0001.json.gz',
		'the newest run in backup storage, in missing mode, its index signed', json_encode($survey['params']));
	check(strpos($survey['params']['index_url'], 'X-Amz-Expires=' . ManagementJob::PRIMITIVE_CLAIM_BUDGETS['restore_objects']) !== false,
		'the link expires with the restore_objects claim budget');
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_o, array());
	$unread = JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'));
	check(!isset($unread['params']['epoch_envelope_urls']) && $unread['params']['index_url'] !== '', 'an index that cannot be read here still surveys, without the envelopes');
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_o, array(
		$oprefix . 'objects-0000.json.gz' => $vindex0,
		$oprefix . 'objects-0001.json.gz' => $vindex,
	));
	$survey0 = JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'seq' => 0, 'mode' => 'all'));
	check($survey0['params']['seq'] === 0 && $survey0['params']['mode'] === 'all'
		&& $strip($survey0['params']['index_url']) === 'https://shelf.invalid/' . $oprefix . 'objects-0000.json.gz',
		'a chosen run and mode travel, with that run\'s index');

	$page = JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager',
		'names' => array('beach.jpg', 'dune.png', 'stranger.bin')));
	check(array_keys($page['params']['object_urls'] ?? array()) === array('beach.jpg', 'dune.png') && $page['count'] === 3,
		'a page signs the names the index marks stored and moves past one it does not', json_encode($page));
	check(array_keys($page['params']['epoch_envelope_urls'] ?? array()) === array('epoch-20260801_000000', 'epoch-20260901_000000'),
		'with the envelope of each epoch the page\'s objects are sealed under');
	check($strip($page['params']['object_urls']['dune.png']) === 'https://shelf.invalid/' . $vbase . 'objects/epoch-20260901_000000/dune.png.enc'
		&& $strip($page['params']['epoch_envelope_urls']['epoch-20260901_000000']) === 'https://shelf.invalid/' . $vbase . 'objects/epoch-20260901_000000/envelope.json',
		'each link names the object or envelope under the node\'s manager prefix');
	$page1 = JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'names' => array('dune.png')));
	check(array_keys($page1['params']['epoch_envelope_urls']) === array('epoch-20260901_000000'), 'a page names only the epochs it needs');
	$none = JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'names' => array('x.bin', 'y.bin')));
	check(!isset($none['params']['object_urls']) && $none['count'] === 2, 'names the index lacks are consumed and no link is signed for them');
	// A re-sealed envelope in backup storage: the index names none (it was
	// written before the key changed, or by a run that did not know), and
	// the newest envelope of the epoch is the one linked, for a verify and
	// for a restore page alike. The other epoch keeps its envelope.json.
	$resealed_env = $vbase . 'objects/epoch-20260901_000000/envelope-0123456789abcdef.json';
	$vlisting_env = $vlisting_o;
	$vlisting_env[] = array('key' => $vbase . 'objects/epoch-20260901_000000/envelope.json', 'size' => 800, 'last_modified' => '2026-09-01T00:00:00.000Z');
	$vlisting_env[] = array('key' => $resealed_env, 'size' => 900, 'last_modified' => '2026-09-02T00:00:00.000Z');
	$vlisting_env[] = array('key' => $vbase . 'objects/epoch-20260801_000000/envelope.json', 'size' => 800, 'last_modified' => '2026-08-01T00:00:00.000Z');
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_env, array(
		$oprefix . 'objects-0000.json.gz' => $vindex0,
		$oprefix . 'objects-0001.json.gz' => $vindex,
	));
	$v2r = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 2));
	check($strip($v2r['params']['epoch_envelope_urls']['epoch-20260901_000000']) === 'https://shelf.invalid/' . $resealed_env
		&& $strip($v2r['params']['epoch_envelope_urls']['epoch-20260801_000000']) === 'https://shelf.invalid/' . $vbase . 'objects/epoch-20260801_000000/envelope.json',
		'a verify links the newest envelope backup storage holds for an epoch, though the index names none', json_encode($v2r['params']['epoch_envelope_urls']));
	$pager = JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'names' => array('beach.jpg', 'dune.png')));
	check($strip($pager['params']['epoch_envelope_urls']['epoch-20260901_000000']) === 'https://shelf.invalid/' . $resealed_env
		&& $strip($pager['params']['object_urls']['dune.png']) === 'https://shelf.invalid/' . $vbase . 'objects/epoch-20260901_000000/dune.png.enc',
		'and so does a restore page; object links are unchanged', json_encode($pager['params']['epoch_envelope_urls']));
	// A recovery key that came back: its envelope is already there and is
	// not the newest. The one sealed to the key on record is linked.
	$back_fpr = str_repeat('fedcba9876543210', 4);
	$back_env = $vbase . 'objects/epoch-20260901_000000/' . BackupObjects::resealed_envelope_name($back_fpr);
	$vlisting_back = $vlisting_env;
	$vlisting_back[] = array('key' => $back_env, 'size' => 900, 'last_modified' => '2026-08-15T00:00:00.000Z');
	$picked = FleetBackupRetention::object_store($vlisting_back, $vbase, $back_fpr);
	check($picked['envelopes']['epoch-20260901_000000'] === $back_env
		&& $picked['envelopes']['epoch-20260801_000000'] === $vbase . 'objects/epoch-20260801_000000/envelope.json',
		'object_store(): the envelope re-sealed to the recovery key on record wins over a newer one; an epoch without it keeps its newest',
		json_encode($picked['envelopes']));
	check(FleetBackupRetention::object_store($vlisting_back, $vbase)['envelopes']['epoch-20260901_000000'] === $resealed_env
		&& FleetBackupRetention::index_links($vlisting_back, $vbase, $back_fpr)['envelopes']['epoch-20260901_000000'] === $back_env,
		'with no fingerprint the newest written is chosen; index_links() passes the fingerprint on');
	$objects_node->set('mgn_backup_recovery_fpr', $back_fpr);
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_back, array(
		$oprefix . 'objects-0000.json.gz' => $vindex0,
		$oprefix . 'objects-0001.json.gz' => $vindex,
	));
	$v2b = JobCommandBuilder::build_verify_backup($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 2));
	check($strip($v2b['params']['epoch_envelope_urls']['epoch-20260901_000000']) === 'https://shelf.invalid/' . $back_env,
		'a verify links the envelope sealed to the node\'s recovery key on record', json_encode($v2b['params']['epoch_envelope_urls']));
	$objects_node->set('mgn_backup_recovery_fpr', null);
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_o, array(
		$oprefix . 'objects-0000.json.gz' => $vindex0,
		$oprefix . 'objects-0001.json.gz' => $vindex,
	));
	$rjson = (string)json_encode($page);
	check(strpos($rjson, 'recovery') === false && strpos($rjson, 'credential') === false && strpos($rjson, 'access_key') === false,
		'no key and no credential travel', $rjson);
	$threw = '';
	try { JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'mode' => 'some')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'mode') !== false, 'a mode that is not missing or all is refused', $threw);
	$threw = '';
	try { JobCommandBuilder::build_restore_objects($old_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, AgentVocabulary::FLOOR) !== false,
		'an agent below the floor is refused restore_objects, naming the floor', $threw);
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting_gap, array($oprefix . 'objects-0001.json.gz' => $vindex));
	$threw = '';
	try { JobCommandBuilder::build_restore_objects($objects_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'Run 2') === 0 && strpos($threw, 'no offloaded-files index') !== false,
		'a newest run with no index is refused by run number, not answered with an older run\'s', $threw);

	// Paging is pure and bounded two ways: never more than PAGE_MAX objects,
	// never over the job's byte ceiling — and every name is covered once.
	$many = array('version' => 1, 'profile' => 'manager', 'run' => 'r', 'created' => '', 'epochs' => array(), 'objects' => array());
	$many_names = array();
	for ($i = 0; $i < 400; $i++) {
		$name = 'blob_' . str_pad((string)$i, 3, '0', STR_PAD_LEFT) . '_' . str_repeat('x', 20) . '.bin';
		$many_names[] = $name;
		$many['objects'][] = array('name' => $name, 'epoch' => 'epoch-2026090' . ($i % 3) . '_000000', 'object_bytes' => 10 + $i,
			'object_sha256' => str_repeat('c', 64), 'stored' => true);
	}
	$base_params = array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'seq' => 1, 'mode' => 'missing',
		'index_url' => 'https://shelf.invalid/i?X-Amz-Signature=' . str_repeat('s', 64));
	// A long link: a provider that signs with a session token runs past 500
	// bytes, and 150 of those do not fit the byte ceiling, so it is bytes
	// that close the page.
	$long_sign  = function ($relname) { return 'https://shelf.invalid/' . $relname . '?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential='
		. str_repeat('c', 60) . '&X-Amz-Security-Token=' . str_repeat('t', 300) . '&X-Amz-Date=20260920T120000Z&X-Amz-Expires=7800&X-Amz-SignedHeaders=host&X-Amz-Signature=' . str_repeat('f', 64); };
	$short_sign = function ($relname) { return 'https://s.invalid/o?s=' . substr(md5($relname), 0, 6); };
	$walk = function ($sign) use ($many, $many_names, $base_params) {
		$pages = array(); $cursor = 0; $guard = 0;
		while ($cursor < count($many_names) && $guard++ < 1000) {
			$p = FleetObjectRestore::page($many, array_slice($many_names, $cursor), $base_params, $sign);
			$pages[] = $p; $cursor += max(1, $p['count']);
		}
		return $pages;
	};
	$pages = $walk($long_sign);
	$covered = array(); $ok_size = true; $ok_max = true; $ok_epochs = true;
	foreach ($pages as $p) {
		$covered = array_merge($covered, array_keys($p['params']['object_urls']));
		$ok_size = $ok_size && strlen(json_encode($p['params'])) <= ManagementJob::MAX_PARAMS_BYTES;
		$ok_max  = $ok_max && count($p['params']['object_urls']) <= BackupObjectRestore::PAGE_MAX;
		$epochs_needed = array();
		foreach (array_keys($p['params']['object_urls']) as $n) { $epochs_needed[$many['objects'][(int)substr($n, 5, 3)]['epoch']] = true; }
		ksort($epochs_needed);
		$ok_epochs = $ok_epochs && array_keys($epochs_needed) === array_keys($p['params']['epoch_envelope_urls']);
	}
	check(count($pages) > 3 && $ok_size && count($pages[0]['params']['object_urls']) < BackupObjectRestore::PAGE_MAX,
		'with long links a page is filled to the byte ceiling, under PAGE_MAX, and never over it',
		count($pages) . ' pages; first holds ' . count($pages[0]['params']['object_urls']));
	check($covered === $many_names, 'and the pages cover every name once, in order', count($covered) . ' of ' . count($many_names));
	check($ok_epochs, 'each page carries exactly the envelopes its objects need');
	$first = $pages[0];
	$one_more = FleetObjectRestore::page($many, array_slice($many_names, 0, $first['count'] + 1), $base_params, $long_sign);
	check($one_more['count'] === $first['count'], 'one more name would not fit: the page is full, not merely large');
	$pages = $walk($short_sign);
	check(count($pages) === 3 && count($pages[0]['params']['object_urls']) === BackupObjectRestore::PAGE_MAX && $ok_max,
		'with short links the page stops at PAGE_MAX (' . BackupObjectRestore::PAGE_MAX . ') objects', count($pages) . ' pages');

	section('verify_backup: a standalone backup is named by its archive, and gets its own three links');
	$sbase = dirname(rtrim($vprefix, '/')) . '/';
	$whole = 'mysite-20261008_030000.tar.gz.enc';
	$whole_files = array($whole, $whole . '.keys.json', 'mysite-20261008_030000.objects.json.gz');
	$slisting = array();
	foreach (array_merge($whole_files, array(
		'mysite-20261008_030000.sql.gz.enc', 'mysite-20261008_030000.sql.gz.enc.keys.json',         // another archive of the same time
		'mysite-20261008_030000.1.tar.gz.enc', 'mysite-20261008_030000.1.tar.gz.enc.keys.json',     // others that begin the same
		'mysite-20261008_030000.1.objects.json.gz', 'mysite-20261008_030000.tar.gz.enc.1', 'mysite-20261008_030000.tar.gz',
		'mysite-20261008_030000.tar.gz.enc.keys.json/deep', 'mysite-20261007_030000.tar.gz.enc')) as $name) {
		$slisting[] = array('key' => $sbase . $name, 'size' => 10);
	}
	$slisting[] = array('key' => str_replace('/manager/', '/site/', $sbase) . $whole . '.keys.json', 'size' => 10);
	JobCommandBuilder::set_shelf_listing_for_tests($slisting, array($sbase . 'mysite-20261008_030000.objects.json.gz' => $vindex));
	$ready = array('mgn_agent_version' => JobCommandBuilder::VERIFY_FILENAME_MIN_AGENT_VERSION,
		'mgn_joinery_version' => JobCommandBuilder::VERIFY_FILENAME_MIN_CORE_VERSION);
	$with = function (array $fields) use ($verify_node, $ready) {
		foreach ($fields + $ready as $k => $v) { $verify_node->set($k, $v); }   // read off the row in hand, never saved
		return $verify_node;
	};
	$ask = array('filename' => $whole, 'level' => 2);
	$sv = JobCommandBuilder::build_verify_backup($with(array()), $ask);
	check($sv['primitive'] === 'verify_backup' && array_keys($sv['params']) === array('filename', 'profile', 'artifact_urls', 'level', 'epoch_envelope_urls')
		&& $sv['params']['filename'] === $whole && $sv['params']['profile'] === 'manager' && $sv['params']['level'] === 2,
		'filename, profile, level and links: no chain id, no manifest and no run number', json_encode(array_keys($sv['params'])));
	check(array_map($strip, $sv['params']['artifact_urls']) === array_combine($whole_files, array_map(function ($n) use ($sbase) { return 'https://shelf.invalid/' . $sbase . $n; }, $whole_files)),
		'exactly the archive, its key file and its index, whatever else begins the same', json_encode(array_keys($sv['params']['artifact_urls'])));
	check(strpos($sv['params']['artifact_urls'][$whole], 'X-Amz-Expires=' . ManagementJob::PRIMITIVE_CLAIM_BUDGETS['verify_backup']) !== false,
		'each link expires with the job');
	check(array_map($strip, $sv['params']['epoch_envelope_urls']) === array(
			'epoch-20260801_000000' => 'https://shelf.invalid/' . $sbase . 'objects/epoch-20260801_000000/envelope.json',
			'epoch-20260901_000000' => 'https://shelf.invalid/' . $sbase . 'objects/epoch-20260901_000000/envelope.json'),
		'its index\'s epochs are linked from the same folder', json_encode($sv['params']['epoch_envelope_urls']));
	check((int)$sv['space_id'] === (int)JobCommandBuilder::node_space($verify_node)->key && !isset($sv['params']['space_id']),
		'the build names the space it was found in, and the node is not sent it');
	$sv3 = JobCommandBuilder::build_verify_backup($with(array()), array('level' => 3) + $ask);
	check(array_keys($sv3['params']['object_urls'] ?? array()) === array('beach.jpg', 'dune.png'), 'a rehearsal carries the sample too');
	$refused = function (array $fields, array $params) use ($with) {
		try { JobCommandBuilder::build_verify_backup($with($fields), $params); }
		catch (Exception $e) { return $e; }
		return new Exception('built');
	};
	$slug = (string)$verify_node->get('mgn_slug');

	// Too old, the agent or the site: said here, in words, and never sent.
	$e = $refused(array('mgn_agent_version' => '1.156.2'), $ask);
	check($e instanceof StandaloneVerifyRefused && $e->getMessage() === "Node '{$slug}' runs agent 1.156.2, which cannot verify a standalone backup. "
		. 'Update its agent to ' . JobCommandBuilder::VERIFY_FILENAME_MIN_AGENT_VERSION . ' or newer.', 'an agent below its floor is refused with the sentence', $e->getMessage());
	$e = $refused(array('mgn_joinery_version' => '0.8.802'), $ask);
	check($e instanceof StandaloneVerifyRefused && $e->getMessage() === "Node '{$slug}' runs release 0.8.802, which cannot verify a standalone backup. "
		. 'Upgrade it to release ' . JobCommandBuilder::VERIFY_FILENAME_MIN_CORE_VERSION . ' or newer.', 'and so is a site below its own, whatever its agent', $e->getMessage());
	foreach (array('', null) as $unknown) {
		$e = $refused(array('mgn_joinery_version' => $unknown), $ask);
		check($e instanceof StandaloneVerifyRefused && strpos($e->getMessage(), 'runs release (unknown), which cannot') !== false,
			'and one whose release is not known (' . var_export($unknown, true) . ')', $e->getMessage());
	}
	JobCommandBuilder::set_shelf_listing_for_tests(array());
	$e = $refused(array('mgn_agent_version' => '1.156.2'), $ask);
	check($e instanceof StandaloneVerifyRefused, 'before backup storage is listed at all', $e->getMessage());
	JobCommandBuilder::set_shelf_listing_for_tests($vlisting);
	$old_chain = JobCommandBuilder::build_verify_backup($with(array('mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_joinery_version' => '')),
		array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'level' => 2, 'filename' => ''));
	check($old_chain === $verify, 'a chain is still asked for in the same form, of every agent above the floor and any site', json_encode($old_chain));

	JobCommandBuilder::set_shelf_listing_for_tests($slisting);
	check($refused(array(), $ask + array('chain_id' => 'chain-20260901_040000'))->getMessage() === 'A verify names one backup: a chain or an archive, not both.',
		'a chain id beside it is refused');
	check($refused(array(), $ask + array('seq' => 0))->getMessage() === 'A standalone backup has no runs to choose from.', 'and so is a run number');
	foreach (array('mysite-20261008_030000.tar.gz', $whole . '.keys.json', '../' . $whole, 'manager/' . $whole, '.' . $whole, 'my site.tar.gz.enc',
			str_repeat('a', 236) . '.tar.gz.enc', 'chain-20260901_040000') as $bad) {
		$said = $refused(array(), array('filename' => $bad, 'level' => 2))->getMessage();
		check(strpos($said, 'needs the name of an encrypted archive') !== false, 'not an encrypted archive\'s bare name: ' . substr(json_encode($bad), 0, 60), $said);
	}
	check($refused(array(), array('filename' => 'mysite-20261007_030000.tar.gz.enc', 'level' => 2))->getMessage()
		=== 'The backup mysite-20261007_030000.tar.gz.enc has no key file in backup storage, so nobody can open it.', 'an archive without its key file is not sent');
	check(strpos($refused(array(), array('filename' => 'mysite-20261008_0300.tar.gz.enc', 'level' => 2))->getMessage(), 'is not in this node\'s backup storage') !== false,
		'nor one that is not there, though another begins the same');
	check(strpos($refused(array(), array('profile' => 'site') + $ask)->getMessage(), 'is not in this node\'s backup storage') !== false,
		'nor one of the other party\'s of the same name');
	$sdump = JobCommandBuilder::build_verify_backup($with(array()), array('filename' => 'mysite-20261008_030000.sql.gz.enc', 'level' => 3));
	check(array_keys($sdump['params']['artifact_urls']) === array('mysite-20261008_030000.sql.gz.enc', 'mysite-20261008_030000.sql.gz.enc.keys.json')
		&& !isset($sdump['params']['epoch_envelope_urls']) && !isset($sdump['params']['object_urls']),
		'a dump beside a site backup of the same time is not given that backup\'s index', json_encode($sdump['params']));
	$no_index = array_values(array_filter($slisting, function ($o) use ($sbase) { return $o['key'] !== $sbase . 'mysite-20261008_030000.objects.json.gz'; }));
	JobCommandBuilder::set_shelf_listing_for_tests($no_index);
	$sv2 = JobCommandBuilder::build_verify_backup($with(array()), $ask);
	check(array_keys($sv2['params']['artifact_urls']) === array($whole, $whole . '.keys.json') && !isset($sv2['params']['epoch_envelope_urls']),
		'a backup with no index gets two links', json_encode($sv2['params']));
	$sjson = (string)json_encode($sv3);
	check(strpos($sjson, 'recovery') === false && strpos($sjson, 'credential') === false && strpos($sjson, 'access_key') === false, 'no key and no credential travel', $sjson);
	JobCommandBuilder::set_shelf_listing_for_tests(null);
}

// ---------------------------------------------------------------------------
section('apply_update: a node that hosts no site has no release to apply');

// The Docker host, paired in machine posture: an agent that carries
// apply_update because the binary ships it, and no site for it to upgrade.
// upgrade.php is not in the support bundle, so dispatching it produced a
// refusal on the host (2026-09-15). The builder refuses first, and says why.
$machine = jcb_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,host_converge,apply_update',
	'mgn_web_root'         => '',
));
try {
	JobCommandBuilder::build_apply_update($machine);
	check(false, 'a node with no site is refused an update');
} catch (Exception $e) {
	check(strpos($e->getMessage(), 'hosts no Joinery site') !== false,
		'a node with no site is refused an update, and the reason names the posture', $e->getMessage());
}
$site = jcb_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,host_converge,apply_update',
	'mgn_web_root'         => '/var/www/html/fixture/public_html',
));
$built = JobCommandBuilder::build_apply_update($site);
check(($built['primitive'] ?? null) === 'apply_update', 'the same agent with a site is built the update');

section('host_report: primitive only, no parameters, refused without the word');

{
	$hr_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x02", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report',
	));
	$built = JobCommandBuilder::build_host_report($hr_node);
	check($built === array('primitive' => 'host_report', 'params' => array()),
		'a node whose vocabulary has host_report gets the bare primitive envelope: the name and nothing else',
		var_export($built, true));
	check(JobCommandBuilder::transports_for('host_report') === array('primitive'),
		'host_report has exactly one transport, the primitive: no SSH route, no API route',
		var_export(JobCommandBuilder::transports_for('host_report'), true));
	check(!method_exists('JobCommandBuilder', 'build_host_report_ssh') && !method_exists('JobCommandBuilder', 'build_host_report_api'),
		'and no ssh or api builder exists to fall back to');

	$without = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x03", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,install_report',
	));
	check(!JobCommandBuilder::has_primitive($without, 'host_report'),
		'a node whose reported vocabulary lacks host_report does not have it, whatever its version says');
	$threw = '';
	try { JobCommandBuilder::build_host_report($without); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'host_report') !== false,
		'building host_report for that node is refused, naming the word', $threw);

	$silent_old = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => '1.10.0',
	));
	check(!JobCommandBuilder::has_primitive($silent_old, 'host_report'),
		'an agent too old to report a vocabulary is below the floor and refused');

	$no_agent = jcb_node();
	$threw = '';
	try { JobCommandBuilder::build_host_report($no_agent); } catch (Exception $e) { $threw = $e->getMessage(); }
	check($threw !== '', 'a node with no agent at all is refused: there is no SSH route for it');

	check(in_array('host_report', ManagementJob::filterTypes(), true),
		'host_report is a filterable job type');
}

// ---------------------------------------------------------------------------
section('host_converge: primitive only, no parameters, refused without the word');

{
	$hc_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x05", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,host_converge',
	));
	$built = JobCommandBuilder::build_host_converge($hc_node);
	check($built === array('primitive' => 'host_converge', 'params' => array()),
		'a node whose vocabulary has host_converge gets the bare primitive envelope: the name and nothing else — which installer runs is compiled into the agent',
		var_export($built, true));
	check(JobCommandBuilder::transports_for('host_converge') === array('primitive'),
		'host_converge has exactly one transport, the primitive: no SSH route, no API route',
		var_export(JobCommandBuilder::transports_for('host_converge'), true));
	check(!method_exists('JobCommandBuilder', 'build_host_converge_ssh') && !method_exists('JobCommandBuilder', 'build_host_converge_api'),
		'and no ssh or api builder exists to fall back to');

	$without = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x06", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report',
	));
	check(!JobCommandBuilder::has_primitive($without, 'host_converge'),
		'a node whose reported vocabulary lacks host_converge does not have it, whatever its version says');
	$threw = '';
	try { JobCommandBuilder::build_host_converge($without); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'host_converge') !== false,
		'building host_converge for that node is refused, naming the word', $threw);

	$silent_old = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x07", 32)),
		'mgn_agent_version'    => '1.10.0',
	));
	check(!JobCommandBuilder::has_primitive($silent_old, 'host_converge'),
		'an agent too old to report a vocabulary is below the floor and refused');

	$no_agent = jcb_node();
	$threw = '';
	try { JobCommandBuilder::build_host_converge($no_agent); } catch (Exception $e) { $threw = $e->getMessage(); }
	check($threw !== '', 'a node with no agent at all is refused: there is no SSH route for it');

	check(in_array('host_converge', ManagementJob::filterTypes(), true),
		'host_converge is a filterable job type');
	check(ManagementJob::PRIMITIVE_CLAIM_BUDGETS['host_converge'] === ManagementJob::PRIMITIVE_CLAIM_BUDGETS['run_plugin_installers'],
		'its claim budget is the same runner\'s: fifteen minutes plus slack');
}

section('site_log / log_table_tail: closed choices, bounded counts, the owner\'s switch (specs/agent_log_access.md)');

{
	$log_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,site_log,log_table_tail',
		'mgn_agent_log_access' => 'on',
	));
	$built = JobCommandBuilder::build_site_log($log_node, 'error', false, 100);
	check($built === array('primitive' => 'site_log', 'params' => array('file' => 'error', 'previous' => false, 'lines' => 100)),
		'site_log travels as the name, a file from the closed list, the rotation flag and a bounded count',
		var_export($built, true));
	$built = JobCommandBuilder::build_site_log($log_node, 'cron_scheduled_tasks', '1', '200');
	check($built['params'] === array('file' => 'cron_scheduled_tasks', 'previous' => true, 'lines' => 200),
		'the previous-rotation flag is a bool and the count an int, whatever the form posted');
	check(JobCommandBuilder::transports_for('site_log') === array('primitive')
		&& JobCommandBuilder::transports_for('log_table_tail') === array('primitive'),
		'both log words have exactly one transport, the primitive: no SSH route, no API route');

	$built = JobCommandBuilder::build_log_table_tail($log_node, 'logins', 20);
	check($built === array('primitive' => 'log_table_tail', 'params' => array('table' => 'logins', 'rows' => 20)),
		'log_table_tail travels as the name, a table from the closed list and a bounded count',
		var_export($built, true));

	foreach (array(array('../error', false, 10), array('error', false, 0), array('error', false, 201), array('access', false, 10)) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_site_log($log_node, $bad[0], $bad[1], $bad[2]); } catch (Exception $e) { $threw = true; }
		check($threw, 'site_log refuses on the plane: ' . var_export($bad, true));
	}
	foreach (array(array('users', 10), array('logins', 0), array('logins', 999), array('log_logins', 10)) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_log_table_tail($log_node, $bad[0], $bad[1]); } catch (Exception $e) { $threw = true; }
		check($threw, 'log_table_tail refuses on the plane: ' . var_export($bad, true));
	}
	// event and hours (agent 1.113.0, specs/agent_event_log_filter.md): sent
	// only to an agent that has them, on the event log only, bounded.
	$threw = '';
	try { JobCommandBuilder::build_log_table_tail($log_node, 'events', 1000, 'vault_windows', 24); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, JobCommandBuilder::LOG_FILTER_AGENT) !== false,
		'an agent older than ' . JobCommandBuilder::LOG_FILTER_AGENT . ' is never sent event or hours, and is told why', $threw);
	$filter_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => JobCommandBuilder::LOG_FILTER_AGENT,
		'mgn_agent_primitives' => 'check_status,log_table_tail',
		'mgn_agent_log_access' => 'on',
	));
	$built = JobCommandBuilder::build_log_table_tail($filter_node, 'events', 1000, 'vault_windows', 24);
	check($built === array('primitive' => 'log_table_tail', 'params' => array('table' => 'events', 'rows' => 1000,
		'event' => 'vault_windows', 'hours' => 24)),
		'an event read travels as the table, up to ' . JobCommandBuilder::LOG_EVENT_MAX_COUNT . ' rows, the event word and the hours',
		var_export($built, true));
	$built = JobCommandBuilder::build_log_table_tail($filter_node, 'logins', 20, null, 6);
	check($built['params'] === array('table' => 'logins', 'rows' => 20, 'hours' => 6), 'hours bounds any table', var_export($built, true));
	foreach (array(array('logins', 10, 'vault_windows', null), array('events', 10, 'login', null), array('events', 1001, 'vault_windows', null),
			array('events', 201, null, null), array('events', 10, null, 0), array('events', 10, null, 169)) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_log_table_tail($filter_node, $bad[0], $bad[1], $bad[2], $bad[3]); } catch (Exception $e) { $threw = true; }
		check($threw, 'log_table_tail\'s event and hours refuse on the plane: ' . var_export($bad, true));
	}
	check(array_key_exists('access', JobCommandBuilder::SITE_LOG_FILES), 'the access log is on the list, as the node\'s compiled shape of each line');
	check(count(JobCommandBuilder::SITE_LOG_FILES) === 10 && count(JobCommandBuilder::LOG_TABLES) === 10,
		'the mirrored lists are the ten files and ten tables the specs name');

	// The error table and its kinds (agent 1.127.0): offered and sent only to
	// an agent that has them, the kind on the error table only.
	$threw = '';
	try { JobCommandBuilder::build_log_table_tail($filter_node, 'errors', 50); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, JobCommandBuilder::LOG_ERRORS_AGENT) !== false,
		'an agent older than ' . JobCommandBuilder::LOG_ERRORS_AGENT . ' is never asked for its error table, and is told why', $threw);
	check(!array_key_exists('errors', JobCommandBuilder::log_tables_for($filter_node))
		&& count(JobCommandBuilder::log_tables_for($filter_node)) === 5,
		'and its Logs form does not offer the error table');
	$errors_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => JobCommandBuilder::LOG_ERRORS_AGENT,
		'mgn_agent_primitives' => 'check_status,log_table_tail',
		'mgn_agent_log_access' => 'on',
	));
	check(array_key_exists('errors', JobCommandBuilder::log_tables_for($errors_node)), 'a new enough agent is offered the error table');
	$built = JobCommandBuilder::build_log_table_tail($errors_node, 'errors', 200, null, 168, 'script_policy');
	check($built === array('primitive' => 'log_table_tail', 'params' => array('table' => 'errors', 'rows' => 200,
		'hours' => 168, 'kind' => 'script_policy')),
		'an error read travels as the table, the rows, the hours and the kind word', var_export($built, true));
	$built = JobCommandBuilder::build_log_table_tail($errors_node, 'errors', 20);
	check($built['params'] === array('table' => 'errors', 'rows' => 20), 'the error table reads without a kind', var_export($built, true));
	foreach (array(array('logins', 'script_policy'), array('errors', 'csp'), array('errors', "script_policy' OR 1=1"), array('events', 'database')) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_log_table_tail($errors_node, $bad[0], 10, null, null, $bad[1]); } catch (Exception $e) { $threw = true; }
		check($threw, 'log_table_tail\'s kind refuses on the plane: ' . var_export($bad, true));
	}

	// The outbox and older rows (agent 1.139.0, specs/agent_words_outbox_email_window.md
	// WP1, WP2): offered and sent only to an agent that has them.
	check(!array_key_exists('outbox', JobCommandBuilder::log_tables_for($errors_node)),
		'an agent older than ' . JobCommandBuilder::LOG_WINDOW_AGENT . ' is not offered the outbox');
	foreach (array(array('outbox', null), array('logins', 24)) as $old_ask) {
		$threw = '';
		try { JobCommandBuilder::build_log_table_tail($errors_node, $old_ask[0], 10, null, null, null, $old_ask[1]); } catch (Exception $e) { $threw = $e->getMessage(); }
		check(strpos($threw, JobCommandBuilder::LOG_WINDOW_AGENT) !== false,
			'an agent older than ' . JobCommandBuilder::LOG_WINDOW_AGENT . ' is never asked ' . var_export($old_ask, true) . ', and is told why', $threw);
	}
	$window_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => JobCommandBuilder::LOG_WINDOW_AGENT,
		'mgn_agent_primitives' => 'check_status,log_table_tail',
		'mgn_agent_log_access' => 'on',
	));
	check(array_key_exists('outbox', JobCommandBuilder::log_tables_for($window_node))
		&& count(JobCommandBuilder::log_tables_for($window_node)) === 7,
		'an agent of ' . JobCommandBuilder::LOG_WINDOW_AGENT . ' is offered the outbox beside the other six');
	$built = JobCommandBuilder::build_log_table_tail($window_node, 'outbox', 10);
	check($built === array('primitive' => 'log_table_tail', 'params' => array('table' => 'outbox', 'rows' => 10)),
		'an outbox read travels as the table and the rows', var_export($built, true));
	$built = JobCommandBuilder::build_log_table_tail($window_node, 'requests', 200, null, 48, null, 24);
	check($built === array('primitive' => 'log_table_tail', 'params' => array('table' => 'requests', 'rows' => 200,
		'hours' => 48, 'older_than_hours' => 24)),
		'a window travels as hours and older_than_hours', var_export($built, true));
	$built = JobCommandBuilder::build_log_table_tail($window_node, 'requests', 50, null, null, null, 167);
	check($built['params'] === array('table' => 'requests', 'rows' => 50, 'older_than_hours' => 167),
		'older_than_hours alone travels without hours (the node floors it at 168)', var_export($built, true));
	foreach (array(array(null, 0), array(null, 168), array(null, -1), array(null, '24 OR 1=1'), array(null, 2.5),
			array(24, 24), array(12, 24), array(1, 1)) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_log_table_tail($window_node, 'requests', 50, null, $bad[0], null, $bad[1]); } catch (Exception $e) { $threw = true; }
		check($threw, 'older_than_hours refuses on the plane: hours ' . var_export($bad[0], true) . ', older than ' . var_export($bad[1], true));
	}
	$built = ObserveWordAsk::build($window_node, 'log_table_tail', array('table' => 'requests', 'hours' => 48, 'older_than_hours' => 24));
	check(($built['params']['older_than_hours'] ?? null) === 24 && ($built['params']['hours'] ?? null) === 48,
		'ask_node passes older_than_hours through', var_export($built, true));

	// The mailbox log (agent 1.141.0): counts and filed reports, offered and
	// sent only to an agent that has them.
	foreach (JobCommandBuilder::LOG_MAILBOX_TABLES as $t) {
		check(!array_key_exists($t, JobCommandBuilder::log_tables_for($window_node)),
			'an agent older than ' . JobCommandBuilder::LOG_MAILBOX_AGENT . ' is not offered ' . $t);
		$threw = '';
		try { JobCommandBuilder::build_log_table_tail($window_node, $t, 50); } catch (Exception $e) { $threw = $e->getMessage(); }
		check(strpos($threw, JobCommandBuilder::LOG_MAILBOX_AGENT) !== false,
			'an agent older than ' . JobCommandBuilder::LOG_MAILBOX_AGENT . ' is never asked for ' . $t . ', and is told why', $threw);
	}
	$mailbox_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => JobCommandBuilder::LOG_MAILBOX_AGENT,
		'mgn_agent_primitives' => 'check_status,log_table_tail',
		'mgn_agent_log_access' => 'on',
	));
	check(count(JobCommandBuilder::log_tables_for($mailbox_node)) === 9,
		'an agent of ' . JobCommandBuilder::LOG_MAILBOX_AGENT . ' is offered both mailbox tables beside the other seven');
	$built = JobCommandBuilder::build_log_table_tail($mailbox_node, 'mailbox_reports', 20, null, 48);
	check($built === array('primitive' => 'log_table_tail', 'params' => array('table' => 'mailbox_reports', 'rows' => 20, 'hours' => 48)),
		'a mailbox read travels as the table, the rows and the hours', var_export($built, true));

	// The install history (table=installs): offered and sent from the agent that reads it.
	$threw = '';
	try { JobCommandBuilder::build_log_table_tail($mailbox_node, 'installs', 20); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(!array_key_exists('installs', JobCommandBuilder::log_tables_for($mailbox_node)) && strpos($threw, JobCommandBuilder::LOG_INSTALLS_AGENT) !== false,
		'an agent older than ' . JobCommandBuilder::LOG_INSTALLS_AGENT . ' is neither offered nor asked for the install history, and is told why', $threw);
	$installs_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_version'    => JobCommandBuilder::LOG_INSTALLS_AGENT,
		'mgn_agent_primitives' => 'check_status,log_table_tail',
		'mgn_agent_log_access' => 'on',
	));
	check(array_key_exists('installs', JobCommandBuilder::log_tables_for($installs_node))
		&& JobCommandBuilder::build_log_table_tail($installs_node, 'installs', 20)
			=== array('primitive' => 'log_table_tail', 'params' => array('table' => 'installs', 'rows' => 20)),
		'an agent of ' . JobCommandBuilder::LOG_INSTALLS_AGENT . ' is offered it, and the read travels as the table and the rows');

	// site_log_count: a window question answered by counting, never by a tail.
	$cnt_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,site_log,site_log_count',
		'mgn_agent_log_access' => 'on',
	));
	$since = time() - 3600;
	$built = JobCommandBuilder::build_site_log_count($cnt_node, $since);
	check($built === array('primitive' => 'site_log_count', 'params' => array('since' => $since)),
		'site_log_count travels as the name and the window start alone: no file, no pattern', var_export($built, true));
	foreach (array(0, -5, time() + 3600) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_site_log_count($cnt_node, $bad); } catch (Exception $e) { $threw = true; }
		check($threw, 'site_log_count refuses a start that is not in the past: ' . var_export($bad, true));
	}
	$threw = '';
	try { JobCommandBuilder::build_site_log_count($log_node, $since); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'site_log_count') !== false, 'an agent without the word is told to update, naming it', $threw);
	$off_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x04", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,site_log_count',
		'mgn_agent_log_access' => 'off',
	));
	$threw = false;
	try { JobCommandBuilder::build_site_log_count($off_node, $since); } catch (Exception $e) { $threw = true; }
	check($threw, 'site_log_count is behind the owner\'s log-access switch, like site_log');
	check(array_keys(JobCommandBuilder::SITE_LOG_COUNT_MARKERS) === array('entry_script_missing', 'primary_script_unknown',
		'permission_denied', 'php_fatal', 'critical', 'error_logged', 'undefined_column', 'transaction_left_open', 'get_write', 'get_mutation',
		'dkim_unsigned', 'authoritative_dns_fallback', 'dns_reconciler_failed'),
		'the marker list mirrors the agent\'s, in its order');
	$slc_src = AgentDistPublisher::sourcePath();
	if ($slc_src && is_file($slc_src . '/primitives/observe_site_log_count.go')) {
		$slc_code = (string)file_get_contents($slc_src . '/primitives/observe_site_log_count.go');
		preg_match('/var siteLogMarkers = \[\]siteLogMarker\{(.*?)\n\}/s', $slc_code, $slc_m);
		preg_match_all('/^\s*\{"([a-z_]+)",/m', $slc_m[1] ?? '', $slc_names);
		check($slc_names[1] === array_keys(JobCommandBuilder::SITE_LOG_COUNT_MARKERS),
			'SITE_LOG_COUNT_MARKERS is the agent\'s siteLogMarkers, read from its source, in order', implode(',', $slc_names[1]));
		// Each marker names the platform's own line: the prefix constants are what the agent matches.
		check(strpos($slc_code, AuthoritativeDns::FALLBACK_LOG_PREFIX) !== false && strpos($slc_code, DnsReconciler::FAILURE_LOG_PREFIX) !== false,
			'the agent matches AuthoritativeDns and DnsReconciler by their own log prefixes');
	}
	check(in_array('site_log_count', ManagementJob::LOG_EXCERPT_TYPES, true), 'its sample lines age out with the other log excerpts');

	// Every agent at the version floor has the PostgreSQL entry on its own
	// list; the per-value floor it once needed is deleted with the rest.
	$pg_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0b", 32)),
		'mgn_agent_primitives' => 'check_status,site_log,log_table_tail',
		'mgn_agent_log_access' => 'on',
	));
	$built = JobCommandBuilder::build_site_log($pg_node, 'postgresql', false, 100);
	check($built === array('primitive' => 'site_log', 'params' => array('file' => 'postgresql', 'previous' => false, 'lines' => 100)),
		'an agent at the floor reads the database log', var_export($built, true));
	check(count(JobCommandBuilder::site_log_files_for($pg_node)) === 6,
		'and the picker offers the six files with no per-value floor');
	check(!defined('JobCommandBuilder::SITE_LOG_POSTGRES_MIN_AGENT_VERSION'),
		'the per-value floor the version floor passed is deleted');

	// The owner's switch, as the node last reported it: off is a refusal
	// before a job exists, with the reason naming the switch.
	$off_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x05", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,site_log,log_table_tail',
		'mgn_agent_log_access' => 'off',
		'mgn_web_root'         => '/var/www/html/harness/public_html',
	));
	check(is_string(JobCommandBuilder::log_access_refusal($off_node))
		&& strpos(JobCommandBuilder::log_access_refusal($off_node), 'agent_log_access') !== false,
		'a node that reported its switch off yields a refusal naming the switch');
	$threw = false;
	try { JobCommandBuilder::build_site_log($off_node, 'error'); } catch (Exception $e) { $threw = strpos($e->getMessage(), 'not allowed log access') !== false; }
	check($threw, 'and build_site_log refuses with the owner\'s reason instead of queuing a job the node would refuse');
	check(JobCommandBuilder::log_access_refusal($log_node) === null, 'a node that reported on is not refused here');
	$unreported = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x06", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,site_log,log_table_tail',
	));
	check(JobCommandBuilder::log_access_refusal($unreported) === null,
		'a node that has not yet reported its switch is not refused here: the node decides, and says so in the job');

	$without = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x07", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report',
	));
	check(!JobCommandBuilder::has_primitive($without, 'site_log') && !JobCommandBuilder::has_primitive($without, 'log_table_tail'),
		'a node whose vocabulary lacks the words is not offered them');
	$threw = false;
	try { JobCommandBuilder::build_site_log($without, 'error'); } catch (Exception $e) { $threw = strpos($e->getMessage(), 'site_log') !== false; }
	check($threw, 'and build_site_log names the missing word in its refusal');
}

section('unit_journal / disk_usage: why a unit failed, and where the disk went (specs/disk_headroom_and_unit_diagnosis.md)');

{
	$ask_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x08", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,disk_usage',
		'mgn_agent_log_access' => 'on',
	));

	$built = JobCommandBuilder::build_unit_journal($ask_node, 'man-db', 100);
	check($built === array('primitive' => 'unit_journal', 'params' => array('unit' => 'man-db', 'lines' => 100)),
		'unit_journal travels as the name, a unit from the closed list and a bounded count',
		var_export($built, true));
	check(JobCommandBuilder::build_unit_journal($ask_node, 'postgresql', '200')['params']['lines'] === 200,
		'the count is an int whatever the form posted');

	// The unit comes off a card rendering whatever the node said failed, so it
	// is checked against the list rather than trusted for being on screen.
	foreach (array('sshd', 'ssh', 'man-db.service', 'man-db; reboot', '../../etc/shadow', '*', '') as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_unit_journal($ask_node, $bad, 10); } catch (Exception $e) { $threw = true; }
		check($threw, 'unit_journal refuses on the plane: ' . var_export($bad, true));
	}
	foreach (array(0, 201, 9999) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_unit_journal($ask_node, 'cron', $bad); } catch (Exception $e) { $threw = true; }
		check($threw, 'unit_journal refuses a line count outside 1..200: ' . var_export($bad, true));
	}
	check(!array_key_exists('sshd', JobCommandBuilder::UNIT_JOURNAL_UNITS),
		'sshd is not on the list: that journal is who connected and from where, which host_report counts and refuses to quote');
	$ujn_script = (string)file_get_contents(dirname(PathHelper::getIncludePath('VERSION')) . '/../maintenance_scripts/sysadmin_tools/unit_journal.sh');
	preg_match('/^UNITS=\((.*?)^\)/ms', $ujn_script, $ujn_names);
	check(preg_split('/\s+/', trim($ujn_names[1] ?? '')) === array_keys(JobCommandBuilder::UNIT_JOURNAL_UNITS) && count(JobCommandBuilder::UNIT_JOURNAL_UNITS) === 18,
		'the list is the script\'s, name for name', trim($ujn_names[1] ?? 'no list found'));

	// A window and a count: two integers and a word from the list, from the
	// agent that takes them.
	$threw = '';
	try { JobCommandBuilder::build_unit_journal($ask_node, 'cron', 100, 60, 30); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, JobCommandBuilder::UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION) !== false,
		'an agent older than the window is not sent one, and the refusal names the version', $threw);
	$win_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0b", 32)),
		'mgn_agent_version'    => JobCommandBuilder::UNIT_JOURNAL_WINDOW_MIN_AGENT_VERSION,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal',
		'mgn_agent_log_access' => 'on',
	));
	check(JobCommandBuilder::build_unit_journal($win_node, 'cron', 100)['params'] === array('unit' => 'cron', 'lines' => 100),
		'with no window asked, the job carries none of the new keys');
	check(JobCommandBuilder::build_unit_journal($win_node, 'cron', 50, 120, 30)['params']
		=== array('unit' => 'cron', 'lines' => 50, 'ago_minutes' => 120, 'window_minutes' => 30),
		'a window travels as two integers');
	check(JobCommandBuilder::build_unit_journal($win_node, 'cron', 100, null, 10080, 'not_run')['params']
		=== array('unit' => 'cron', 'lines' => 100, 'count' => 'not_run', 'window_minutes' => 10080),
		'a count may span the week');
	foreach (array(
		'a window of more than an hour that returns lines' => array(0, 61, null),
		'a window ending more than a week back'            => array(10081, 5, null),
		'a negative offset'                                => array(-1, 5, null),
		'an empty window'                                  => array(0, 0, null),
		'a window given as text'                           => array('1 hour ago', 5, null),
		'a length given as a time'                         => array(0, '@1700000000', null),
		'a marker that is not on the list'                 => array(0, 5, 'password'),
		'a marker that is a pattern'                       => array(0, 5, '.*'),
		'a counted window over a week'                     => array(0, 10081, 'not_run'),
	) as $what => $w) {
		$threw = false;
		try { JobCommandBuilder::build_unit_journal($win_node, 'cron', 100, $w[0], $w[1], $w[2]); } catch (Exception $e) { $threw = true; }
		check($threw, 'unit_journal refuses on the plane: ' . $what);
	}
	check(array_keys(JobCommandBuilder::UNIT_JOURNAL_COUNT_MARKERS) === array('not_run', 'installer_failed', 'exit_70'),
		'the markers are the three the node compiles');

	// A unit added after the word is a per-value floor: an agent before it
	// refuses the value, so the plane neither offers it nor sends it.
	$old_agent = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0a", 32)),
		'mgn_agent_version'    => '1.96.0',
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,reset_failed_unit',
		'mgn_agent_log_access' => 'on',
	));
	$new_agent = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0b", 32)),
		'mgn_agent_version'    => JobCommandBuilder::UNIT_JOURNAL_UNIT_MIN_AGENT['joinery-host-converger'],
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,reset_failed_unit',
		'mgn_agent_log_access' => 'on',
	));
	check(!array_key_exists('joinery-host-converger', JobCommandBuilder::unit_journal_units_for($old_agent))
		&& array_key_exists('joinery-host-converger', JobCommandBuilder::unit_journal_units_for($new_agent)),
		'the converger is offered only to an agent that knows it');
	$timed = array('joinery-security-check', 'joinery-package-fix-auto', 'joinery-site-refresh', 'joinery-limits');
	$timed_agent = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_version'    => JobCommandBuilder::UNIT_JOURNAL_UNIT_MIN_AGENT['joinery-limits'],
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,reset_failed_unit',
		'mgn_agent_log_access' => 'on',
	));
	check(!array_intersect($timed, array_keys(JobCommandBuilder::clearable_units_for($new_agent)))
		&& !array_diff($timed, array_keys(JobCommandBuilder::unit_journal_readable_units_for($timed_agent)))
		&& !array_diff($timed, array_keys(JobCommandBuilder::clearable_units_for($timed_agent))),
		'the platform\'s own timed services are read and cleared from the agent that knows them, and offered to no older one');
	$msg = '';
	try { JobCommandBuilder::build_unit_journal($new_agent, 'joinery-limits', 50); } catch (Exception $e) { $msg = $e->getMessage(); }
	check(strpos($msg, JobCommandBuilder::UNIT_JOURNAL_UNIT_MIN_AGENT['joinery-limits'] . ' or newer') !== false,
		'and the refusal names the version that unit needs, not another\'s', $msg);
	$msg = '';
	try { JobCommandBuilder::build_unit_journal($old_agent, 'joinery-host-converger', 50); } catch (Exception $e) { $msg = $e->getMessage(); }
	check(strpos($msg, JobCommandBuilder::UNIT_JOURNAL_UNIT_MIN_AGENT['joinery-host-converger'] . ' or newer') !== false,
		'an older agent is refused on the plane with the version it needs', $msg);
	$msg = '';
	try { JobCommandBuilder::build_reset_failed_unit($old_agent, 'joinery-host-converger'); } catch (Exception $e) { $msg = $e->getMessage(); }
	check(strpos($msg, 'or newer') !== false, 'and so is clearing it', $msg);
	check(JobCommandBuilder::build_unit_journal($new_agent, 'joinery-host-converger', 50)
		=== array('primitive' => 'unit_journal', 'params' => array('unit' => 'joinery-host-converger', 'lines' => 50)),
		'a new enough agent is asked for the converger\'s journal');

	$built = JobCommandBuilder::build_disk_usage($ask_node);
	check($built === array('primitive' => 'disk_usage', 'params' => array()),
		'disk_usage travels as the name and nothing else: no path, no depth, no count',
		var_export($built, true));
	check(JobCommandBuilder::transports_for('unit_journal') === array('primitive')
		&& JobCommandBuilder::transports_for('disk_usage') === array('primitive'),
		'both words have exactly one transport, the primitive: no SSH route, no API route');

	// unit_journal reads a log, so the owner's switch governs it. disk_usage
	// reads no log and no content, so it does not — a size report gated behind
	// the log switch would look like a content read.
	$off_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x09", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,disk_usage',
		'mgn_agent_log_access' => 'off',
		'mgn_web_root'         => '/var/www/html/harness/public_html',
	));
	$threw = false;
	try { JobCommandBuilder::build_unit_journal($off_node, 'man-db'); } catch (Exception $e) { $threw = strpos($e->getMessage(), 'not allowed log access') !== false; }
	check($threw, 'unit_journal refuses with the owner\'s reason when the switch is off');
	$built = JobCommandBuilder::build_disk_usage($off_node);
	check($built['primitive'] === 'disk_usage', 'disk_usage is unaffected by the log switch: it reports sizes, not content');

	$older = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0a", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,site_log',
	));
	check(!JobCommandBuilder::has_primitive($older, 'unit_journal') && !JobCommandBuilder::has_primitive($older, 'disk_usage'),
		'a node whose vocabulary lacks the words is not offered them');
	foreach (array('build_unit_journal', 'build_disk_usage') as $m) {
		$threw = '';
		try { ($m === 'build_disk_usage') ? JobCommandBuilder::$m($older) : JobCommandBuilder::$m($older, 'cron'); }
		catch (Exception $e) { $threw = $e->getMessage(); }
		check(strpos($threw, 'update this node') !== false, $m . ' names the missing word and the fix');
	}

	check(in_array('unit_journal', ManagementJob::LOG_EXCERPT_TYPES, true),
		'a unit journal ages out on the log-excerpt window: it is the same kind of thing as a site log');
	check(!in_array('disk_usage', ManagementJob::LOG_EXCERPT_TYPES, true),
		'a size report does not: there is nothing in it to age out');
}

section('site_state_report: what the site state directories hold (agent 1.86.0, specs/site_copy_final_test.md)');

{
	$ss_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,site_state_report',
		'mgn_agent_log_access' => 'off',
	));
	$built = JobCommandBuilder::build_site_state_report($ss_node);
	check($built === array('primitive' => 'site_state_report', 'params' => array()),
		'site_state_report travels as the name and nothing else, whatever the log switch says: it names records, it reads no log',
		var_export($built, true));
	check(JobCommandBuilder::transports_for('site_state_report') === array('primitive'),
		'its one transport is the primitive');
	$ss_older = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report',
	));
	check(!JobCommandBuilder::has_primitive($ss_older, 'site_state_report'), 'a node whose vocabulary lacks it is not offered it');
	$threw = '';
	try { JobCommandBuilder::build_site_state_report($ss_older); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'update this node') !== false, 'building it for that node names the missing word and the fix', $threw);
}

section('install_security_updates: the nightly security updates, now (agent 1.87.0)');

{
	$su_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,install_security_updates',
		'mgn_agent_log_access' => 'off',
	));
	$built = JobCommandBuilder::build_install_security_updates($su_node);
	check($built === array('primitive' => 'install_security_updates', 'params' => array()),
		'install_security_updates travels as the name and nothing else: the machine\'s own policy decides what it installs',
		var_export($built, true));
	check(JobCommandBuilder::transports_for('install_security_updates') === array('primitive'),
		'its one transport is the primitive');
	check((ManagementJob::PRIMITIVE_CLAIM_BUDGETS['install_security_updates'] ?? 0) > 3600,
		'its claim budget is past the agent\'s sixty minutes, so a long updater run is never failed as lost while it works');
	$su_older = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0f", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report',
	));
	check(!JobCommandBuilder::has_primitive($su_older, 'install_security_updates'), 'a node whose vocabulary lacks it is not offered it');
	$threw = '';
	try { JobCommandBuilder::build_install_security_updates($su_older); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'update this node') !== false, 'building it for that node names the missing word and the fix', $threw);
}

section('refresh_site_containers: a container host\'s nightly replacement, now (agent 1.88.0)');

{
	$rf_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x1e", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,refresh_site_containers',
		'mgn_agent_log_access' => 'off',
	));
	$built = JobCommandBuilder::build_refresh_site_containers($rf_node);
	check($built === array('primitive' => 'refresh_site_containers', 'params' => array()),
		'refresh_site_containers travels as the name and nothing else: the host decides which sites are due', var_export($built, true));
	check(JobCommandBuilder::transports_for('refresh_site_containers') === array('primitive'), 'its one transport is the primitive');
	$rf_older = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x1f", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,recreate_site',
	));
	check(!JobCommandBuilder::has_primitive($rf_older, 'refresh_site_containers'), 'a host whose vocabulary lacks it is not offered it');
	$threw = '';
	try { JobCommandBuilder::build_refresh_site_containers($rf_older); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'update this node') !== false, 'building it for that host names the missing word and the fix', $threw);
}

section('reset_failed_unit: clear a failed unit from the same list (specs/disk_headroom_and_unit_diagnosis.md § 9)');

{
	$clear_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0b", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,reset_failed_unit',
		'mgn_agent_log_access' => 'off',
	));
	$built = JobCommandBuilder::build_reset_failed_unit($clear_node, 'man-db');
	check($built === array('primitive' => 'reset_failed_unit', 'params' => array('unit' => 'man-db')),
		'reset_failed_unit travels as the name and one unit from the closed list', var_export($built, true));
	check(JobCommandBuilder::transports_for('reset_failed_unit') === array('primitive'),
		'one transport, the primitive');
	// Clearing reads nothing, so the owner's log switch (off here) does not govern it.
	check($built['primitive'] === 'reset_failed_unit', 'the log switch being off does not refuse a Clear');
	foreach (array('sshd', 'man-db.service', 'man-db; reboot', '*', '', '--all') as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_reset_failed_unit($clear_node, $bad); } catch (Exception $e) { $threw = true; }
		check($threw, 'reset_failed_unit refuses on the plane: ' . var_export($bad, true));
	}
	// The cloud-init units: cleared from the agent that knows them, never read.
	$ci_new = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_version'    => JobCommandBuilder::CLEAR_ONLY_MIN_AGENT_VERSION,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,reset_failed_unit',
		'mgn_agent_log_access' => 'on',
	));
	foreach (array_keys(JobCommandBuilder::CLEAR_ONLY_UNITS) as $ci_unit) {
		check(JobCommandBuilder::build_reset_failed_unit($ci_new, $ci_unit) === array('primitive' => 'reset_failed_unit', 'params' => array('unit' => $ci_unit)),
			'a cloud-init unit is cleared from an agent that knows it: ' . $ci_unit);
		$threw = false;
		try { JobCommandBuilder::build_unit_journal($ci_new, $ci_unit, 10); } catch (Exception $e) { $threw = true; }
		check($threw, 'and its journal is never asked for, log access on or not: ' . $ci_unit);
	}
	check(array_keys(JobCommandBuilder::CLEAR_ONLY_UNITS) === array('cloud-init-local', 'cloud-init-network', 'cloud-init-main', 'cloud-config', 'cloud-final')
		&& !array_intersect_key(JobCommandBuilder::CLEAR_ONLY_UNITS, JobCommandBuilder::UNIT_JOURNAL_UNITS),
		'the clear-only units are the five cloud-init units, and none is a unit whose journal is read');
	check(array_key_exists('cloud-final', JobCommandBuilder::clearable_units_for($ci_new)) && !array_key_exists('cloud-final', JobCommandBuilder::clearable_units_for($clear_node))
		&& !array_key_exists('cloud-final', JobCommandBuilder::unit_journal_units_for($ci_new)) && !array_key_exists('cloud-final', JobCommandBuilder::unit_journal_readable_units_for($ci_new)),
		'Clear is offered for one only from that agent on; Why? never');
	$threw = '';
	try { JobCommandBuilder::build_reset_failed_unit($clear_node, 'cloud-final'); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, JobCommandBuilder::CLEAR_ONLY_MIN_AGENT_VERSION) !== false, 'an older agent is told which version clears it', $threw);
	$older = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,disk_usage',
	));
	check(!JobCommandBuilder::has_primitive($older, 'reset_failed_unit'), 'an agent without the word is not offered it');
	$threw = '';
	try { JobCommandBuilder::build_reset_failed_unit($older, 'cron'); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'update this node') !== false, 'and the refusal names the fix');
}


section('site copy: the source exports to its copy, the copy stages the source\'s chain (site_copy.md WP4)');

// A source with its own backup target, and a dormant copy of it with none. The
// copy's chain is the source's: signed under the source's slug, on its target.
$cp_bkt = new BackupTarget(NULL);
$cp_bkt->set('bkt_name', harness_fixture_name('Copy Target ' . bin2hex(random_bytes(3))));
$cp_bkt->set('bkt_provider', 'b2');
$cp_bkt->set('bkt_bucket', 'harness-copy-bucket');
$cp_bkt->set('bkt_enabled', true);
$cp_bkt->set('bkt_credentials', json_encode(array('key_id' => 'k', 'application_key' => 'a')));
$cp_bkt->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $cp_bkt->key);
$cp_source = jcb_node(array(
	'mgn_slug'                 => 'copysrc-' . bin2hex(random_bytes(2)),
	'backup_target_id' => $cp_bkt->key,
	'mgn_agent_public_key'     => base64_encode(str_repeat("\x07", 32))));
// The copy's agent key is a real Ed25519 pair, so it can sign its X-Wing key
// as the agent does at poll (specs/post_quantum_sealing.md R6).
$cp_copy_pair = sodium_crypto_sign_keypair();
$cp_copy_key = base64_encode(sodium_crypto_sign_publickey($cp_copy_pair));
$cp_kem = base64_encode((new XWing())->publicKey(random_bytes(32)));
$cp_kem_sig = base64_encode(sodium_crypto_sign_detached("joinery-agent-kem-v1\n" . $cp_kem, sodium_crypto_sign_secretkey($cp_copy_pair)));
$cp_copy = jcb_node(array(
	'mgn_install_state'    => 'copy',
	'mgn_copy_of_node_id'  => $cp_source->key,
	'mgn_agent_public_key' => $cp_copy_key));
$cp_target = JobCommandBuilder::get_target($cp_source);
if (!$cp_target) {
	harness_skip('copy_stage builder', 'no enabled backup target on this management node to resolve a shelf against');
} else {
	$cp_prefix = rtrim((string)($cp_target->get('bkt_path_prefix') ?: 'joinery-backups'), '/')
		. '/' . $cp_source->get('mgn_slug') . '/manager/chain-20260930_010203/';
	JobCommandBuilder::set_shelf_listing_for_tests(array(
		array('key' => $cp_prefix . 'manifest.json',         'size' => 900),
		array('key' => $cp_prefix . 'files-0000.tar.gz.enc', 'size' => 1000),
		array('key' => $cp_prefix . 'db-0000.sql.gz.enc',    'size' => 110),
	));
	harness_defer(function () { JobCommandBuilder::set_shelf_listing_for_tests(null); });

	// Staging asks for an agent that moves backup data on a quiet site; the
	// fixture's own version comes back below, for the checks that read it.
	$cp_copy_agent = $cp_copy->get('mgn_agent_version');
	$cp_copy->set('mgn_agent_version', JobCommandBuilder::QUIET_TRANSFER_MIN_AGENT_VERSION);
	$cp_stage = JobCommandBuilder::build_copy_stage($cp_copy, array('chain_id' => 'chain-20260930_010203'));
	check($cp_stage['primitive'] === 'copy_stage', 'the copy stages with copy_stage');
	check(strpos($cp_stage['params']['manifest_url'], '/' . $cp_source->get('mgn_slug') . '/manager/chain-20260930_010203/manifest.json') !== false,
		'its links are signed under the SOURCE\'s slug, where the chain is', $cp_stage['params']['manifest_url']);
	check(array_keys($cp_stage['params']['artifact_urls']) === array('files-0000.tar.gz.enc', 'db-0000.sql.gz.enc'),
		'every object of the chain is linked by bare name');
	check(!isset($cp_stage['params']['profile']), 'no shelf travels: the copy checks the chain against its source\'s vouch');
	check(strpos($cp_stage['params']['manifest_url'], 'X-Amz-Expires=' . ManagementJob::PRIMITIVE_CLAIM_BUDGETS['copy_stage']) !== false,
		'the links expire with copy_stage\'s claim budget');
	check(ManagementJob::params_ceiling('copy_stage') === ManagementJob::CHAIN_PARAMS_BYTES
		&& ManagementJob::params_ceiling('copy_import') === ManagementJob::CHAIN_PARAMS_BYTES,
		'copy_stage and copy_import carry the chain ceiling');

	$threw = '';
	try { JobCommandBuilder::build_copy_stage($cp_source, array('chain_id' => 'chain-20260930_010203')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'not a dormant copy') !== false, 'a site that is not a copy is not staged as one', $threw);

	// A quiet copy's firewall refuses its web user; only an agent from the
	// floor carries the download itself.
	$cp_copy->set('mgn_agent_version', '1.147.0');
	$threw = '';
	try { JobCommandBuilder::build_copy_stage($cp_copy, array('chain_id' => 'chain-20260930_010203')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'agents from 1.117.0 up to ' . JobCommandBuilder::QUIET_TRANSFER_MIN_AGENT_VERSION) !== false
		&& strpos($threw, '1.147.0') !== false && strpos($threw, 'release ' . JobCommandBuilder::QUIET_TRANSFER_FIXED_RELEASE) !== false,
		'a copy whose agent cannot carry the transfer is not sent a download its firewall would refuse', $threw);
	// The broken agents are a range: an older one ran the step as root, which the firewall never stopped.
	$ok = array();
	foreach (array('1.116.1', '1.117.0', '1.146.0', '1.147.9', '1.148.0', '1.200.0', '') as $v) {
		$ok[] = ($v === '' ? 'none' : $v) . '=' . (JobCommandBuilder::quiet_transfer_agent_ok($v) ? 'yes' : 'no');
	}
	check($ok === array('1.116.1=yes', '1.117.0=no', '1.146.0=no', '1.147.9=no', '1.148.0=yes', '1.200.0=yes', 'none=no'),
		'agents from 1.117.0 up to 1.148.0 cannot move a quiet site\'s backup data; older and newer ones can', implode(' ', $ok));
	$cp_copy->set('mgn_agent_version', '1.116.1');
	$threw = '';
	try { JobCommandBuilder::build_copy_stage($cp_copy, array('chain_id' => 'chain-20260930_010203')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check($threw === '', 'a copy at a release from before the range still downloads', $threw);
	$cp_copy->set('mgn_agent_version', '1.147.0');
	$threw = '';
	try { JobCommandBuilder::build_site_quiet($cp_copy, 'on'); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'while frozen would not upload') !== false,
		'and a site with such an agent is not frozen', $threw);
	$threw = '';
	try { $cp_off = JobCommandBuilder::build_site_quiet($cp_copy, 'off'); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check($threw === '' && ($cp_off['primitive'] ?? '') === 'site_quiet', 'letting a site run again asks nothing of its agent\'s age', $threw);
	$cp_copy->set('mgn_agent_version', JobCommandBuilder::QUIET_TRANSFER_MIN_AGENT_VERSION);

	// B20: a version-3 chain keeps each run's manifest. A copy vouched for run 0
	// is sent run 0's own manifest, not the newer one its source's schedule added.
	JobCommandBuilder::set_shelf_listing_for_tests(array(
		array('key' => $cp_prefix . 'manifest-0000.json',    'size' => 900),
		array('key' => $cp_prefix . 'manifest-0001.json',    'size' => 950),
		array('key' => $cp_prefix . 'files-0000.tar.gz.enc', 'size' => 1000),
		array('key' => $cp_prefix . 'files-0001.tar.gz.enc', 'size' => 100),
	));
	$cp_newest = JobCommandBuilder::build_copy_stage($cp_copy, array('chain_id' => 'chain-20260930_010203'));
	check(strpos($cp_newest['params']['manifest_url'], '/chain-20260930_010203/manifest-0001.json') !== false && !isset($cp_newest['params']['seq']),
		'with no vouched run, the newest manifest goes, for the newest run', $cp_newest['params']['manifest_url']);
	$cp_vouched = JobCommandBuilder::build_copy_stage($cp_copy, array('chain_id' => 'chain-20260930_010203', 'vouched_seq' => 0));
	check(strpos($cp_vouched['params']['manifest_url'], '/chain-20260930_010203/manifest-0000.json') !== false
		&& ($cp_vouched['params']['seq'] ?? null) === 0 && !isset($cp_vouched['params']['vouched_seq']),
		'a copy vouched for run 0 is sent run 0\'s own manifest and stages as at run 0', json_encode(array_diff_key($cp_vouched['params'], array('artifact_urls' => 1))));
	JobCommandBuilder::set_shelf_listing_for_tests(array(
		array('key' => $cp_prefix . 'manifest.json',         'size' => 900),
		array('key' => $cp_prefix . 'files-0000.tar.gz.enc', 'size' => 1000),
	));
	$cp_old = JobCommandBuilder::build_copy_stage($cp_copy, array('chain_id' => 'chain-20260930_010203', 'vouched_seq' => 0));
	check(strpos($cp_old['params']['manifest_url'], '/chain-20260930_010203/manifest.json') !== false && ($cp_old['params']['seq'] ?? null) === 0,
		'a chain from before per-run manifests sends its one manifest');
	$threw = '';
	try { JobCommandBuilder::build_copy_stage($cp_copy, array('chain_id' => 'chain-20260930_010203', 'vouched_seq' => -1)); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'between 0 and 100000') !== false, 'a vouched run that is not a run number is refused', $threw);
	$cp_copy->set('mgn_agent_version', $cp_copy_agent);
}

// Release notes are measured as the node measures them: in bytes.
$notes_fit = str_repeat('a', JobCommandBuilder::PUBLISH_NOTES_MAX_BYTES);
$threw = '';
try { JobCommandBuilder::assert_publish_notes_fit($notes_fit); } catch (Exception $e) { $threw = $e->getMessage(); }
check($threw === '', 'release notes of exactly the limit are taken', $threw);
$notes_long = str_repeat('a', JobCommandBuilder::PUBLISH_NOTES_MAX_BYTES - 61) . str_repeat("\u{2014}", 40);   // 3980 characters, 4059 bytes
$threw = '';
try { JobCommandBuilder::assert_publish_notes_fit($notes_long); } catch (Exception $e) { $threw = $e->getMessage(); }
check(mb_strlen($notes_long) < JobCommandBuilder::PUBLISH_NOTES_MAX_BYTES && strpos($threw, '4059 bytes') !== false
	&& strpos($threw, 'by 59 or more') !== false && strpos($threw, 'Nothing was started') !== false,
	'notes under the limit in characters and over it in bytes are refused, saying by how much', $threw);
$threw = '';
try { JobCommandBuilder::build_publish_upgrade_primitive(null, array('major' => 0, 'minor' => 8, 'patch' => 1, 'release_notes' => $notes_long)); }
catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, '4059 bytes') !== false, 'and no publish job is built for them', $threw);
$notes_cut = JobCommandBuilder::fit_publish_notes(str_repeat("- a line with a dash \u{2014} in it\n", 200));
check(strlen($notes_cut) <= JobCommandBuilder::PUBLISH_NOTES_MAX_BYTES && mb_check_encoding($notes_cut, 'UTF-8')
	&& substr($notes_cut, -5) === 'in it' && JobCommandBuilder::fit_publish_notes('short') === 'short',
	'a draft is cut to the limit at a whole line, never through a character', strlen($notes_cut) . ' bytes');

$cp_orphan = jcb_node(array('mgn_install_state' => 'copy', 'mgn_agent_public_key' => base64_encode(str_repeat("\x09", 32))));
$threw = '';
try { JobCommandBuilder::build_copy_stage($cp_orphan, array('chain_id' => 'chain-20260930_010203')); }
catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'does not record which node') !== false, 'a copy that does not say whose copy it is is refused by name', $threw);
check(ManagedNode::backup_node_of($cp_source)->key === $cp_source->key, 'every other row is its own backup node');

// A copy that has not reported a signed X-Wing key has nothing to seal to
// (the source's agent is one that seals to one).
$cp_source->set('mgn_agent_version', JobCommandBuilder::COPY_EXPORT_KEM_MIN_AGENT_VERSION);
foreach (array('no key reported' => array('', ''),
		'a key its agent key did not sign' => array($cp_kem, base64_encode(str_repeat("\x01", 64))),
		'an old 32-byte key' => array(base64_encode(random_bytes(32)), $cp_kem_sig)) as $what => list($k, $sig)) {
	$cp_copy->set('mgn_agent_kem_public_key', $k);
	$cp_copy->set('mgn_agent_kem_signature', $sig);
	$threw = '';
	try { JobCommandBuilder::build_copy_export($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'has not reported its post-quantum key') !== false && strpos($threw, JobCommandBuilder::COPY_EXPORT_KEM_MIN_AGENT_VERSION) !== false,
		"an export to a copy with {$what} is refused, naming the agent that reports one", $threw);
}
$cp_copy->set('mgn_agent_kem_public_key', $cp_kem);
$cp_copy->set('mgn_agent_kem_signature', $cp_kem_sig);
$cp_export = JobCommandBuilder::build_copy_export($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203'));
check($cp_export === array('primitive' => 'copy_export', 'params' => array(
		'profile' => 'manager', 'chain_id' => 'chain-20260930_010203', 'target_public_key' => $cp_copy_key,
		'target_kem_public_key' => $cp_kem, 'target_kem_signature' => $cp_kem_sig)),
	'the export names the chain, the copy\'s recorded agent key and its signed X-Wing key, and nothing else', var_export($cp_export, true));
check(in_array('copy_export', JobCommandBuilder::DESTRUCTIVE_PRIMITIVES, true),
	'an export is routed as a destructive word: only to an agent that asks its own operator');
// The site's backup history goes when both agents carry it, and never otherwise:
// an older copy refuses a bundle with anything in it that it does not know.
// (A source exports only from agent COPY_EXPORT_KEM_MIN_AGENT_VERSION, which
// reads the history too; the copy's version still decides.)
foreach (array(array(true, true), array(false, false)) as list($copy_new, $want)) {
	$cp_source->set('mgn_agent_version', JobCommandBuilder::COPY_EXPORT_KEM_MIN_AGENT_VERSION);
	$cp_copy->set('mgn_agent_version', $copy_new ? JobCommandBuilder::COPY_HISTORY_MIN_AGENT_VERSION : '1.84.2');
	$cp_h = JobCommandBuilder::build_copy_export($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203'));
	check(!empty($cp_h['params']['history']) === $want,
		'copy ' . ($copy_new ? 'new' : 'old') . ': the history is ' . ($want ? 'asked for' : 'not asked for'), json_encode($cp_h['params']));
}
// Where the site would send its visitors is part of the owner's approval: the
// copy's IPv4 and IPv6 address, from the agent that asks for it on.
$cp_copy->set('mgn_host', '203.0.113.7');
foreach (array('1.156.18' => null, JobCommandBuilder::FORWARD_APPROVED_MIN_AGENT_VERSION => array('203.0.113.7')) as $cp_v => $cp_want) {
	$cp_source->set('mgn_agent_version', $cp_v);
	$cp_f = JobCommandBuilder::build_copy_export($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203'));
	check(($cp_f['params']['forward_to'] ?? null) === $cp_want,
		"a source on agent {$cp_v}: " . ($cp_want ? 'the copy\'s address goes with the export, for its owner to agree to' : 'the address is not sent to an agent that would refuse it'),
		json_encode($cp_f['params']));
}
$cp_copy->set('mgn_host', '10.1.2.3');
$cp_f = JobCommandBuilder::build_copy_export($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203'));
check(!isset($cp_f['params']['forward_to']), 'a copy at no public address: none is named', json_encode($cp_f['params']));
check(!isset(JobCommandBuilder::build_copy_vouch($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203'))['params']['forward_to']),
	'a vouch names none: nobody is asked');
// A source whose agent cannot seal to the copy's X-Wing key is refused before
// anything is sent, naming the agent it needs (reviewer2 WP3 B1).
$cp_source->set('mgn_agent_version', '1.98.0');
$threw = '';
try { JobCommandBuilder::build_copy_export($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203')); }
catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'cannot seal its site') !== false && strpos($threw, JobCommandBuilder::COPY_EXPORT_KEM_MIN_AGENT_VERSION) !== false,
	'a source on an agent before ' . JobCommandBuilder::COPY_EXPORT_KEM_MIN_AGENT_VERSION . ' is refused, naming the update', $threw);
$cp_vouch_h = JobCommandBuilder::build_copy_vouch($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203'));
check(!isset($cp_vouch_h['params']['history']), 'a vouch never asks for the history: copy_vouch has no such parameter');
$cp_source->set('mgn_agent_version', JobCommandBuilder::COPY_EXPORT_KEM_MIN_AGENT_VERSION);
$cp_copy->set('mgn_agent_version', AgentVocabulary::FLOOR);
foreach (array('a working node' => $cp_source, 'a copy of another node' => $cp_orphan) as $what => $not_its_copy) {
	$threw = '';
	try { JobCommandBuilder::build_copy_export($cp_source, $not_its_copy, array('chain_id' => 'chain-20260930_010203')); }
	catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'only to a dormant copy') !== false, "an export to {$what} is refused", $threw);
}
$threw = '';
try { JobCommandBuilder::build_copy_export($cp_source, $cp_copy, array('chain_id' => '../x')); }
catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'chain id') !== false, 'an export needs a chain id', $threw);

$cp_import = JobCommandBuilder::build_copy_import($cp_copy, '{"body":"x","signature":"y"}');
check($cp_import === array('primitive' => 'copy_import', 'params' => array('bundle' => '{"body":"x","signature":"y"}')),
	'the import carries the bundle as it came');
foreach (array('' => 'an empty bundle', str_repeat('x', JobCommandBuilder::COPY_EXPORT_MAX_BUNDLE + 1) => 'an oversized bundle') as $bad => $what) {
	$threw = false;
	try { JobCommandBuilder::build_copy_import($cp_copy, $bad); } catch (Exception $e) { $threw = true; }
	check($threw, "{$what} is not sent");
}

// The switch-over's final copy (site_copy.md B44): a vouch, no secret.
$cp_vouch = JobCommandBuilder::build_copy_vouch($cp_source, $cp_copy, array('chain_id' => 'chain-20260930_010203'));
check($cp_vouch === array('primitive' => 'copy_vouch', 'params' => array(
		'profile' => 'manager', 'chain_id' => 'chain-20260930_010203', 'target_public_key' => $cp_copy_key)),
	'a vouch names the chain and the copy\'s recorded agent key, as an export does', var_export($cp_vouch, true));
check(!in_array('copy_vouch', JobCommandBuilder::DESTRUCTIVE_PRIMITIVES, true),
	'a vouch is not a destructive word: it carries no secret, and its owner cannot be asked (the site is frozen)');
$threw = '';
try { JobCommandBuilder::build_copy_vouch($cp_source, $cp_orphan, array('chain_id' => 'chain-20260930_010203')); }
catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'only to a dormant copy') !== false, 'a vouch for a copy of another node is refused', $threw);
$cp_take = JobCommandBuilder::build_copy_take_vouch($cp_copy, '{"body":"v","signature":"s"}');
check($cp_take === array('primitive' => 'copy_take_vouch', 'params' => array('vouch' => '{"body":"v","signature":"s"}')),
	'the copy is handed the vouch as it came');
foreach (array('' => 'an empty vouch', str_repeat('x', JobCommandBuilder::COPY_VOUCH_MAX + 1) => 'an oversized vouch') as $bad => $what) {
	$threw = false;
	try { JobCommandBuilder::build_copy_take_vouch($cp_copy, $bad); } catch (Exception $e) { $threw = true; }
	check($threw, "{$what} is not sent");
}
$cp_vjob = new ManagementJob(NULL);
$cp_vjob->set('mjb_mgn_managed_node_id', $cp_source->key);
$cp_vjob->set('mjb_job_type', 'copy_vouch');
$cp_vjob->set('mjb_status', 'completed');
$cp_vjob->set('mjb_commands', array());
$cp_vjob->set('mjb_output', "=== [Step 1/1] copy_vouch ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'vouch' => '{"body":"v","signature":"s"}', 'chain_id' => 'chain-20260930_010203', 'manifest_sha256' => str_repeat('d', 64),
	'uploaded' => '2026-10-02 18:00:00', 'issued' => '2026-10-02T18:01:00Z'))) . "\n[Step 1/1 OK]");
$cp_vjob->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $cp_vjob->key);
JobResultProcessor::process($cp_vjob);
$cp_vjob->load();
check(JobResultProcessor::vouch_of($cp_vjob) === '{"body":"v","signature":"s"}', 'the vouch is kept as the source returned it');
$cp_vjob->set('mjb_status', 'failed');
$cp_vjob->set('mjb_result', null);
$cp_vjob->save();
JobResultProcessor::process($cp_vjob);
$cp_vjob->load();
check(JobResultProcessor::vouch_of($cp_vjob) === null, 'a failed vouch keeps nothing');

// A copy from backups (site_copy.md WP10): the look path, and the chain key
// opened by the owner on the copy's own page. The job carries ciphertext and
// facts only.
check(JobCommandBuilder::build_copy_look_primitive($cp_copy) === array('primitive' => 'copy_look', 'params' => array()),
	'asking a copy for its look path takes nothing');
$cp_req = array('chain_id' => 'chain-20260930_010203', 'manifest_sha256' => str_repeat('a', 64), 'run_time' => '2026-09-30T01:02:03Z',
	'recovery_fingerprint' => str_repeat('b', 64), 'recovery_sealed' => base64_encode(random_bytes(92)), 'site' => 'scp.example.org',
	'manifest_url' => 'https://s3.us-west-004.backblazeb2.com/b/x/manager/chain-20260930_010203/manifest-0001.json?X-Amz-Signature=1');
check(JobCommandBuilder::build_copy_take_key_primitive($cp_copy, $cp_req) === array('primitive' => 'copy_take_key', 'params' => $cp_req),
	'taking a key from backups names the chain, its manifest and a link to it, its newest run and the sealed key, and nothing else');
// The copy reads the backup at its provider itself (storage_targets.md F7): an
// agent that cannot is refused here, naming the update.
$threw = '';
try { JobCommandBuilder::build_copy_take_key($cp_copy, $cp_req); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, JobCommandBuilder::COPY_TAKE_KEY_MIN_AGENT_VERSION) !== false,
	'a copy whose agent predates the provider read is refused, naming the agent it needs', $threw);
$cp_copy->set('mgn_agent_version', JobCommandBuilder::COPY_TAKE_KEY_MIN_AGENT_VERSION);
$cp_copy->save();
check(JobCommandBuilder::build_copy_take_key($cp_copy, $cp_req)['params']['manifest_url'] === $cp_req['manifest_url'],
	'and one that can is sent the link');
check(!in_array('copy_take_key', JobCommandBuilder::DESTRUCTIVE_PRIMITIVES, true),
	'it is not a destructive word: the owner answers on the copy\'s own page, in the word itself');
foreach (array('a working node' => array($cp_source, $cp_req), 'a bad chain id' => array($cp_copy, array_merge($cp_req, array('chain_id' => '../x'))),
	'no sealed key' => array($cp_copy, array_merge($cp_req, array('recovery_sealed' => ''))),
	'an oversized sealed key' => array($cp_copy, array_merge($cp_req, array('recovery_sealed' => str_repeat('A', 2100)))),
	'a bad fingerprint' => array($cp_copy, array_merge($cp_req, array('recovery_fingerprint' => 'abc'))),
	'no link to the manifest' => array($cp_copy, array_merge($cp_req, array('manifest_url' => ''))),
	'a plain http link' => array($cp_copy, array_merge($cp_req, array('manifest_url' => 'http://s3.example.com/m.json')))) as $what => $args) {
	$threw = false;
	try { JobCommandBuilder::build_copy_take_key_primitive($args[0], $args[1]); } catch (Exception $e) { $threw = true; }
	check($threw, "a key request for {$what} is not sent");
}

// The bundle comes back inside the agent's envelope, and is kept for the import.
$cp_envelope = function ($data) {
	return "=== [Step 1/1] copy_export ===\n" . json_encode(array('api_version' => '1.0', 'data' => $data)) . "\n[Step 1/1 OK]";
};
$cp_job = new ManagementJob(NULL);
$cp_job->set('mjb_mgn_managed_node_id', $cp_source->key);
$cp_job->set('mjb_job_type', 'copy_export');
$cp_job->set('mjb_status', 'completed');
$cp_job->set('mjb_commands', array());
$cp_job->set('mjb_output', $cp_envelope(array('bundle' => '{"body":"b","signature":"s"}', 'chain_id' => 'chain-20260930_010203',
	'manifest_sha256' => str_repeat('d', 64), 'target_fingerprint' => str_repeat('e', 16), 'certificates' => array('example.org', '../x'),
	'dkim_keys' => 2, 'issued' => '2026-10-01T00:00:00Z', 'forward_to' => array('203.0.113.7', 'evil.example', '2001:db8::7'))));
$cp_job->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $cp_job->key);
JobResultProcessor::process($cp_job);
$cp_job->load();
check(JobResultProcessor::bundle_of($cp_job) === '{"body":"b","signature":"s"}', 'the bundle is kept as the source returned it');
$cp_r = $cp_job->get('mjb_result');
$cp_r = is_string($cp_r) ? json_decode($cp_r, true) : $cp_r;
check(($cp_r['certificates'] ?? null) === array('example.org') && ($cp_r['dkim_keys'] ?? null) === 2,
	'with what it says it holds, a name that is not a lineage dropped', var_export($cp_r, true));
check(($cp_r['forward_to'] ?? null) === array('203.0.113.7', '2001:db8::7'), 'and where its owner agreed to forward, addresses only', json_encode($cp_r['forward_to'] ?? null));

$cp_none = new ManagementJob(NULL);
$cp_none->set('mjb_mgn_managed_node_id', $cp_source->key);
$cp_none->set('mjb_job_type', 'copy_export');
$cp_none->set('mjb_status', 'failed');
$cp_none->set('mjb_commands', array());
$cp_none->set('mjb_output', 'the operator of this machine declined this copy export on its own admin page');
$cp_none->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $cp_none->key);
JobResultProcessor::process($cp_none);
$cp_none->load();
check(JobResultProcessor::bundle_of($cp_none) === null, 'a declined export keeps no bundle');


section('The running list\'s words: listening_sockets, container_inventory, mailbox_status, reboot_machine (agent 1.76.0), relay_status (1.101.0)');

{
	$rl_node = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x31", 32))));
	foreach (array('listening_sockets', 'container_inventory', 'mailbox_status', 'relay_status', 'reboot_machine') as $w) {
		$m = 'build_' . $w;
		$built = JobCommandBuilder::$m($rl_node);
		check($built === array('primitive' => $w, 'params' => array()),
			$w . ' travels as the name and nothing else', var_export($built, true));
		check(JobCommandBuilder::transports_for($w) === array('primitive'), $w . ' has one transport, the primitive');
	}

	$rl_old = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x32", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,disk_usage',
	));
	foreach (array('listening_sockets', 'container_inventory', 'mailbox_status', 'relay_status', 'reboot_machine') as $w) {
		$m = 'build_' . $w;
		$said = '';
		try { JobCommandBuilder::$m($rl_old); } catch (Exception $e) { $said = $e->getMessage(); }
		check($said !== '' && strpos($said, $w) !== false, 'a node without ' . $w . ' is told it needs a newer agent, naming the word', $said);
	}

	// mailbox_status takes one domain, held to a domain's shape here (the node
	// refuses one it does not host); an agent that still reports the word it
	// widened, spam_learning_status, is sent that for the no-domain answer only.
	$mb = JobCommandBuilder::build_mailbox_status($rl_node, 'Example.COM ');
	check($mb === array('primitive' => 'mailbox_status', 'params' => array('domain' => 'example.com')),
		'mailbox_status carries one domain, lowercased', var_export($mb, true));
	foreach (array('example', '../etc', 'a b.com', 'example.com;id', str_repeat('a', 250) . '.com') as $bad) {
		$said = '';
		try { JobCommandBuilder::build_mailbox_status($rl_node, $bad); } catch (Exception $e) { $said = $e->getMessage(); }
		check(strpos($said, 'not a domain name') !== false, 'mailbox_status refuses ' . var_export(mb_substr($bad, 0, 20), true) . ' as a domain', $said);
	}
	$mb_older = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x34", 32))));
	$mb_older->set('mgn_agent_primitives', 'check_status,host_report,spam_learning_status');
	$mb_older->save();
	check(JobCommandBuilder::build_mailbox_status($mb_older) === array('primitive' => 'spam_learning_status', 'params' => array()),
		'an agent with only spam_learning_status is sent it for the no-domain answer');
	$said = '';
	try { JobCommandBuilder::build_mailbox_status($mb_older, 'example.com'); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'for one domain') !== false && strpos($said, 'mailbox_status') !== false,
		'and is told it needs a newer agent for one domain', $said);

	// mail_log_summary: one hours, 1 to 168, behind the owner's log switch.
	check(JobCommandBuilder::build_mail_log_summary_primitive($rl_node, 24) === array('primitive' => 'mail_log_summary', 'params' => array('hours' => 24))
		&& JobCommandBuilder::build_mail_log_summary_primitive($rl_node, '168')['params']['hours'] === 168,
		'mail_log_summary carries one hours and nothing else');
	foreach (array(0, 169, -1, 'x', 1.5) as $bad) {
		$said = '';
		try { JobCommandBuilder::build_mail_log_summary_primitive($rl_node, $bad); } catch (Exception $e) { $said = $e->getMessage(); }
		check(strpos($said, 'between 1 and 168') !== false, 'mail_log_summary refuses hours ' . var_export($bad, true), $said);
	}
	$said = '';
	try { JobCommandBuilder::build_mail_log_summary($rl_old, 24); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'mail_log_summary') !== false, 'an agent without the word is told it needs a newer one', $said);

	// kernel_module (agent 1.152.0): one module name and nothing else.
	check(JobCommandBuilder::build_kernel_module_primitive($rl_node, 'tls') === array('primitive' => 'kernel_module', 'params' => array('module' => 'tls'))
		&& JobCommandBuilder::build_kernel_module_primitive($rl_node, 'usb-storage')['params']['module'] === 'usb-storage',
		'kernel_module carries one module name and nothing else');
	foreach (array('', 'a b', 'tls;id', '../modules', 'tls.ko', '*', "tls\n", str_repeat('m', 65), array('tls'), 7, null) as $bad) {
		$said = '';
		try { JobCommandBuilder::build_kernel_module_primitive($rl_node, $bad); } catch (Exception $e) { $said = $e->getMessage(); }
		check(strpos($said, 'A kernel module is named with') === 0, 'kernel_module refuses the name ' . json_encode($bad), $said);
	}
	$said = '';
	try { JobCommandBuilder::build_kernel_module($rl_old, 'tls'); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'kernel_module') !== false, 'an agent without kernel_module is told it needs a newer one', $said);
	check(JobCommandBuilder::transports_for('kernel_module') === array('primitive'), 'kernel_module has one transport, the primitive');

	// php_sandbox_status (agent 1.155.0): a look, with no switch beside it.
	check(JobCommandBuilder::build_php_sandbox_status_primitive($rl_node) === array('primitive' => 'php_sandbox_status', 'params' => array()),
		'php_sandbox_status travels as its name alone');
	check(!method_exists('JobCommandBuilder', 'build_php_sandbox') && SmActionLevels::level('node_detail', 'php_sandbox') === 10,
		'nothing here switches a machine\'s PHP fence');
	check(JobCommandBuilder::transports_for('php_sandbox_status') === array('primitive'), 'php_sandbox_status has one transport, the primitive');
	check(SmActionLevels::level('node_detail', 'php_sandbox_status') === 7, 'the look is a 7');

	// top_processes (agent 1.153.0): its name alone.
	check(JobCommandBuilder::build_top_processes_primitive($rl_node) === array('primitive' => 'top_processes', 'params' => array()),
		'top_processes travels as its name alone: no process, account, count or window is asked for');
	$said = '';
	try { JobCommandBuilder::build_top_processes($rl_old); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'top_processes') !== false, 'an agent without top_processes is told it needs a newer one', $said);
	check(JobCommandBuilder::transports_for('top_processes') === array('primitive'), 'top_processes has one transport, the primitive');

	// mail_test_send: one required domain, an operate word.
	$mts = JobCommandBuilder::build_mail_test_send($rl_node, 'Example.com');
	check($mts === array('primitive' => 'mail_test_send', 'params' => array('domain' => 'example.com')),
		'mail_test_send carries one domain and nothing else', var_export($mts, true));
	$said = '';
	try { JobCommandBuilder::build_mail_test_send($rl_node, ''); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'not a domain name') !== false, 'mail_test_send refuses no domain', $said);
	$said = '';
	try { JobCommandBuilder::build_mail_test_send($rl_old, 'example.com'); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'mail_test_send') !== false, 'an older agent is told it needs a newer one for mail_test_send', $said);
	check(SmActionLevels::PAGES['node_detail']['mail_test_send'] === 8 && SmActionLevels::PAGES['node_detail']['mailbox_status'] === 7,
		'mail_test_send is a change (8); mailbox_status a look (7)');

	// The reboot is refused on the plane where the node would refuse it.
	$rl_container = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x33", 32)), 'mgn_container_name' => 'sitex'));
	$said = '';
	try { JobCommandBuilder::build_reboot_machine($rl_container); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'container') !== false, 'a container site is not a machine: no reboot from its row', $said);

	$enc = function ($holder, $reencrypt = '') {
		return json_encode(array('data_root_encryption' => array('backing' => 'luks-file', 'open' => true,
			'identity' => base64_encode(str_repeat("\x44", 32)), 'holder' => $holder, 'slot' => 0, 'reencrypt' => $reencrypt)));
	};
	$rl_noholder = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x34", 32)), 'mgn_last_host_report' => $enc('')));
	$said = '';
	try { JobCommandBuilder::build_reboot_machine($rl_noholder); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'recovery key') !== false, 'an encrypted data root with no escrow holder would wait for its recovery key: refused', $said);

	$rl_holder = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x35", 32)), 'mgn_last_host_report' => $enc('https://mgr.example.com')));
	check(JobCommandBuilder::build_reboot_machine($rl_holder)['primitive'] === 'reboot_machine',
		'an encrypted data root that names its escrow holder opens by itself: the reboot is built');
	check(JobCommandBuilder::reboot_refusal($rl_holder) === null && JobCommandBuilder::reboot_refusal($rl_node) === null,
		'no refusal for a plain machine or one that opens by itself');

	$rl_run = jcb_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x36", 32)), 'mgn_last_host_report' => $enc('https://mgr.example.com', 'encrypt')));
	$said = '';
	try { JobCommandBuilder::build_reboot_machine($rl_run); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'encrypted, decrypted or re-keyed') !== false, 'a data root mid-run is not rebooted, even with a holder', $said);
}

section('quiet_check (specs/automatic_reboot_when_quiet.md)');
{
	$qc_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x1d", 32)),
		'mgn_agent_version'    => '1.133.0',
		'mgn_agent_primitives' => 'check_status,quiet_check',
	));
	check(JobCommandBuilder::build_quiet_check($qc_node) === array('primitive' => 'quiet_check', 'params' => array()),
		'quiet_check travels as its name alone: the node passes its own site root');
	$qc_old = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x1e", 32)),
		'mgn_agent_version'    => '1.132.0',
		'mgn_agent_primitives' => 'check_status',
	));
	$said = '';
	try { JobCommandBuilder::build_quiet_check($qc_old); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'quiet_check') !== false, 'an agent without quiet_check is told to update, naming it', $said);
}

section('net_health, web_workers and the access log (specs/slow_request_diagnosis_words.md)');
{
	$sr_words = 'check_status,site_log,net_health,web_workers';
	$sr_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_version'    => '1.93.0',
		'mgn_agent_primitives' => $sr_words,
		'mgn_agent_log_access' => 'on',
	));
	check(JobCommandBuilder::build_net_health($sr_node) === array('primitive' => 'net_health', 'params' => array()),
		'net_health travels as its name alone');
	check(JobCommandBuilder::build_web_workers($sr_node) === array('primitive' => 'web_workers', 'params' => array()),
		'web_workers travels as its name alone: the node passes its own domain');
	$sr_ctr = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32)),
		'mgn_agent_version'    => '1.93.0',
		'mgn_agent_primitives' => $sr_words,
		'mgn_container_name'   => 'somesite',
	));
	$said = '';
	try { JobCommandBuilder::build_net_health($sr_ctr); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, 'runs in a container') !== false && strpos($said, 'ask its host') !== false,
		'net_health is refused for a container site and sends the operator to its host', $said);
	check(JobCommandBuilder::build_web_workers($sr_ctr) === array('primitive' => 'web_workers', 'params' => array()),
		'web_workers is asked of a container site: its PHP runs there');
	$sr_old = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0f", 32)),
		'mgn_agent_version'    => '1.92.0',
		'mgn_agent_primitives' => 'check_status,site_log',
		'mgn_agent_log_access' => 'on',
	));
	foreach (array('build_net_health' => 'net_health', 'build_web_workers' => 'web_workers') as $fn => $word) {
		$said = '';
		try { JobCommandBuilder::$fn($sr_old); } catch (Exception $e) { $said = $e->getMessage(); }
		check(strpos($said, $word) !== false, "an agent without {$word} is told to update, naming it", $said);
	}
	check(!array_key_exists('access', JobCommandBuilder::site_log_files_for($sr_old)),
		'an agent before 1.93.0 is not offered the access log: it would refuse the value');
	check(array_key_exists('access', JobCommandBuilder::site_log_files_for($sr_node)), 'an agent at 1.93.0 is');
	check(!array_key_exists('follow_main', JobCommandBuilder::site_log_files_for($sr_node)),
		'an agent before 1.131.0 is not offered the follow_main pull log');
	$fm_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_primitives' => 'check_status,site_log',
		'mgn_agent_log_access' => 'on',
		'mgn_agent_version'    => '1.131.0',
	));
	check(array_key_exists('follow_main', JobCommandBuilder::site_log_files_for($fm_node)), 'an agent at 1.131.0 is');
	$built = JobCommandBuilder::build_site_log($fm_node, 'follow_main', false, 200);
	check($built === array('primitive' => 'site_log', 'params' => array('file' => 'follow_main', 'previous' => false, 'lines' => 200)),
		'and the plane builds the read', var_export($built, true));
	$said = '';
	try { JobCommandBuilder::build_site_log($sr_node, 'follow_main'); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, '1.131.0') !== false, 'an older agent is told the version the pull log needs', $said);
	check(!array_key_exists('root_scripts', JobCommandBuilder::site_log_files_for($fm_node)),
		'an agent before 1.146.0 is not offered the list of unlisted root scripts');
	$rs_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_primitives' => 'check_status,site_log',
		'mgn_agent_log_access' => 'on',
		'mgn_agent_version'    => '1.146.0',
	));
	check(!array_key_exists('agent', JobCommandBuilder::site_log_files_for($rs_node)),
		'an agent before 1.150.9 is not offered its own log file');
	$al_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_primitives' => 'check_status,site_log',
		'mgn_agent_log_access' => 'on',
		'mgn_agent_version'    => '1.150.9',
	));
	check(JobCommandBuilder::build_site_log($al_node, 'agent', false, 200) === array('primitive' => 'site_log', 'params' => array('file' => 'agent', 'previous' => false, 'lines' => 200)),
		'an agent at 1.150.9 is asked for it');
	check(array_keys(JobCommandBuilder::SITE_LOG_JOURNAL_UNITS) === array('host_converger', 'agent')
		&& !array_diff_key(JobCommandBuilder::SITE_LOG_JOURNAL_UNITS, JobCommandBuilder::SITE_LOG_FILES)
		&& !array_diff(JobCommandBuilder::SITE_LOG_JOURNAL_UNITS, array_keys(JobCommandBuilder::UNIT_JOURNAL_UNITS)),
		'each log a host keeps in the journal names a unit unit_journal reads');
	$built = JobCommandBuilder::build_site_log($rs_node, 'root_scripts', false, 200);
	check($built === array('primitive' => 'site_log', 'params' => array('file' => 'root_scripts', 'previous' => false, 'lines' => 200)),
		'an agent at 1.146.0 is asked for it', var_export($built, true));
	$said = '';
	try { JobCommandBuilder::build_site_log($sr_old, 'access'); } catch (Exception $e) { $said = $e->getMessage(); }
	check(strpos($said, '1.93.0') !== false, 'asking an older agent for the access log names the version it needs', $said);
	$built = JobCommandBuilder::build_site_log($sr_node, 'access', false, 50);
	check(($built['params']['file'] ?? '') === 'access' && ($built['params']['lines'] ?? 0) === 50,
		'the access log travels as the enum value, like any other file');
}

section('largest_files: a site\'s biggest files, by name, behind the owner\'s log switch (agent 1.100.0)');

{
	$lf_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x1c", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,largest_files',
		'mgn_agent_log_access' => 'on',
	));
	check(JobCommandBuilder::build_largest_files($lf_node) === array('primitive' => 'largest_files', 'params' => array()),
		'largest_files travels as the name alone: no path, no count');
	$lf_off = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x1d", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,largest_files',
		'mgn_agent_log_access' => 'off',
	));
	$threw = false;
	try { JobCommandBuilder::build_largest_files($lf_off); } catch (Exception $e) { $threw = true; }
	check($threw, 'largest_files is refused on the plane while the owner has log access off: it names files');
	$lf_older = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x1e", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,disk_usage',
		'mgn_agent_log_access' => 'on',
	));
	$threw = false;
	try { JobCommandBuilder::build_largest_files($lf_older); } catch (Exception $e) { $threw = true; }
	check($threw, 'an agent that does not name largest_files is not sent it');
}

section('site_converger: a machine reads whether one of its site containers\' converger is running (agent 1.98.0)');

{
	$sc_node = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,site_converger',
		'mgn_agent_log_access' => 'on',
	));
	$built = JobCommandBuilder::build_site_converger($sc_node, 'sa', '50');
	check($built === array('primitive' => 'site_converger', 'params' => array('site' => 'sa', 'lines' => 50)),
		'site_converger travels as the name, a site container name and a bounded count', var_export($built, true));
	foreach (array('', '../sa', '/var/www/html/sa', 'Sa', '-sa', 'sa;id', 'sa logs', str_repeat('a', 51)) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_site_converger($sc_node, $bad, 10); } catch (Exception $e) { $threw = true; }
		check($threw, 'site_converger refuses a name that is not a container name: ' . var_export($bad, true));
	}
	foreach (array(0, 201) as $bad) {
		$threw = false;
		try { JobCommandBuilder::build_site_converger($sc_node, 'sa', $bad); } catch (Exception $e) { $threw = true; }
		check($threw, 'site_converger refuses a line count outside 1..200: ' . $bad);
	}
	$off = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,site_converger',
		'mgn_agent_log_access' => 'off',
	));
	$built_off = JobCommandBuilder::build_site_converger($off, 'sa', 10);
	check(($built_off['primitive'] ?? '') === 'site_converger',
		'site_converger is not refused on this machine\'s switch: the named site\'s own switch decides, and the machine asks it (agent 1.102.0)');
	$hostless = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0f", 32)),
		'mgn_agent_version'    => '1.101.0',
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal',
		'mgn_agent_log_access' => 'off',
	));
	$hl_reason = (string)JobCommandBuilder::log_access_refusal($hostless);
	check(strpos($hl_reason, 'has no site') !== false && strpos($hl_reason, '1.102.0') !== false
		&& strpos($hl_reason, 'agent_log_access') === false,
		'a machine with no site and an older agent is told there is no switch and which agent reads its host logs', $hl_reason);
	$skipped_site = jcb_node(array(
		'mgn_agent_public_key'    => base64_encode(str_repeat("\x10", 32)),
		'mgn_agent_version'       => AgentVocabulary::FLOOR,
		'mgn_agent_primitives'    => 'check_status,host_report,unit_journal',
		'mgn_agent_log_access'    => 'off',
		'mgn_web_root'            => '/var/www/html/harness/public_html',
		'mgn_skip_joinery_checks' => true,
	));
	$ss_reason = (string)JobCommandBuilder::log_access_refusal($skipped_site);
	check(strpos($ss_reason, 'agent_log_access') !== false && strpos($ss_reason, 'has no site') === false,
		'a site whose checks are skipped still has a site: its owner\'s switch is named, not a missing site', $ss_reason);
	$gw_host = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x11", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,reset_failed_unit',
		'mgn_agent_log_access' => 'on',
	));
	check(!array_key_exists('joinery-mail-gateway', JobCommandBuilder::unit_journal_readable_units_for($gw_host))
		&& array_key_exists('joinery-mail-gateway', JobCommandBuilder::unit_journal_units_for($gw_host)),
		'on a machine with no site the gateway journal is not offered for reading, but stays a unit the node knows');
	$threw = false;
	try { JobCommandBuilder::build_unit_journal($gw_host, 'joinery-mail-gateway'); } catch (Exception $e) { $threw = strpos($e->getMessage(), 'members of the sites') !== false; }
	check($threw, 'and building a read of it is refused with the reason');
	$cleared = JobCommandBuilder::build_reset_failed_unit($gw_host, 'joinery-mail-gateway');
	check(($cleared['primitive'] ?? '') === 'reset_failed_unit', 'clearing a failed gateway reads nothing and is still built');
	$built_cron = JobCommandBuilder::build_unit_journal($gw_host, 'cron');
	check(($built_cron['primitive'] ?? '') === 'unit_journal', 'a host unit\'s journal is built on a machine with no site');
	$older = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal',
		'mgn_agent_log_access' => 'on',
	));
	$threw = false;
	try { JobCommandBuilder::build_site_converger($older, 'sa', 10); } catch (Exception $e) { $threw = true; }
	check($threw, 'an agent that does not name the word is not sent it');
}

section('follow_plane_upgrade_source: a site takes its releases from this plane, and the plane names nothing');
{
	$fp_old = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
		'mgn_agent_version'    => '1.142.0',
		'mgn_agent_primitives' => 'check_status,apply_update',
	));
	$fp_new = jcb_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_version'    => '1.143.0',
		'mgn_agent_primitives' => 'check_status,apply_update,follow_plane_upgrade_source',
	));
	check(JobCommandBuilder::build_follow_plane_upgrade_source($fp_new)
		=== array('primitive' => 'follow_plane_upgrade_source', 'params' => array()),
		'the word goes with no parameters: the agent reads the address from its own enrollment');
	$msg = '';
	try { JobCommandBuilder::build_follow_plane_upgrade_source($fp_old); } catch (Exception $e) { $msg = $e->getMessage(); }
	check($msg !== '', 'an agent that does not report the word is refused on the plane', $msg);
	check(SmActionLevels::level('node_detail', 'follow_plane_upgrade_source') === 8,
		'Take releases from here is level 8, as apply_update');
}

harness_finish();
