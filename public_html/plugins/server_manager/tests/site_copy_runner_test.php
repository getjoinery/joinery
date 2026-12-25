<?php
/** @joinery-test
 * name: site_copy_runner
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/server_manager/provisioning/site_first_boot.sh, public_html/plugins/server_manager/includes/node_detail_tabs/copy.php]
 */

/**
 * site_copy_runner (specs/site_copy.md WP8): the management node's half of a
 * copy. The install command a copy's server runs (the source's release, the
 * dormant flags); a finished copy install leaving its row a copy; the copy run
 * moving one job at a time and stopping at the first that did not do its part;
 * the census compared informationally; Copy again and Discard; the node-id
 * word's builder, and the row swap made only in the answer to its result.
 *
 * @version 1.17 - a source too busy to start its backup is waited for, and asked again, within the step's own limit
 * @version 1.16 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.15 - a step that ran out of time says whether its server took it up; the copy is the site once the address is at it
 * @version 1.14 - the release check asks a listener of the test's own, not the box's shared web server (a wide gate slowed it past the probe's wait)
 * @version 1.13 - a copy's server installs from its first boot: the payload's fields and script, and its report's complete()
 * @version 1.12 - a copy of a current source runs at the copy floor (0.8.580, the rotated key), not 0.8.497
 * @version 1.11 - a copy's install passes --keep-root-login only to a release that knows it, and sources sit at the
 *                 raised floor, COPY_INSTALL_MIN_VERSION (B115)
 * @version 1.10 - a container source's host stages its certificate around the export (C7's B49)
 * @version 1.9 - holds the copy lock for the run, so the live tick never refuses one of its actions
 * @version 1.8 - a copy onto a new server takes a plan its region sells: an own plan withdrawn there is not carried,
 *               and one it does not sell is refused before anything is made (B31)
 * @version 1.7 - a kept switch-over names the old server Keep named, after its row is removed too (B22)
 * @version 1.6 - an ended copy whose row and provision were removed still names its server's instance
 * @version 1.5 - a run backs the source up first and copies the chain that backup is in (B53)
 * @version 1.4 - the release a copy installs is asked of the site itself (B48)
 * @version 1.3 - the source's backups are on a test target of its own (lib/node_space_fixture.php): since a node backs
 *               up only through a storage space, the suite had been skipping
 * @version 1.2 - the swapped rows are named for what they hold (B6)
 * @version 1.1 - the copy's server is the source's size
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/lib/node_space_fixture.php');
harness_boot();

// The task that advances the live copies on this database takes the same lock
// for each tick; held for the run, the tick skips while these copies are driven,
// instead of an action here refusing ('being moved along right now').
DbConnector::get_instance()->get_db_link()->query('SELECT pg_advisory_lock(' . SiteCopyRunner::LOCK_KEY . ')');

$tag = bin2hex(random_bytes(3));
$source_key = base64_encode(random_bytes(32));
// The copy's agent key is a real Ed25519 pair: at its first poll it signs its
// X-Wing key with it, which an export is sealed to (post_quantum_sealing R6).
$copy_pair = sodium_crypto_sign_keypair();
$copy_key = base64_encode(sodium_crypto_sign_publickey($copy_pair));

$mk_node = function (string $suffix, array $set) use ($tag) {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name('SCP ' . $suffix));
	$n->set('mgn_slug', 'harnessscp-' . $suffix . '-' . $tag);
	$n->set('mgn_host', '192.0.2.60');
	$n->set('mgn_uptime_enabled', false);
	foreach ($set as $k => $v) {
		$n->set($k, $v);
	}
	$n->save();
	$n->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);
	return $n;
};
$finish = function ($job, string $status, ?array $result, string $error = '') {
	$job->set('mjb_status', $status);
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->set('mjb_error_message', $error);
	$job->set('mjb_result', $result === null ? null : json_encode($result));
	$job->save();
};

// ---------------------------------------------------------------------------
section('The install a copy\'s server runs');

// The copy's first boot (SiteRolloutPayload): its fields from the provision,
// the script the same for every install.
SiteRolloutPayload::$release_pin = function (string $stream, string $version) {
	return array('https://releases.example/static_files/joinery-core-' . ($version ?: '9.9.9') . '.tar.gz', str_repeat('0a', 32));
};
harness_defer(function () { SiteRolloutPayload::$release_pin = null; });
$inst_source = $mk_node('instsrc', array('mgn_agent_public_key' => $source_key));
$inst_node = $mk_node('inst', array('mgn_web_root' => '/var/www/html/scpsite/public_html'));
$copy_prov = function (array $over = array()) use ($inst_source) {
	$p = new CustomerCloudProvision(NULL);
	foreach (array_replace(array('cvp_origin' => 'admin', 'cvp_domain' => 'scp.example.org', 'cvp_slug' => 'scpsite',
		'cvp_sitename' => 'scpsite', 'cvp_docker_mode' => 'bare-metal', 'cvp_install_mode' => 'copy',
		'cvp_source_node_id' => (int)$inst_source->key, 'cvp_release' => '0.8.497', 'cvp_buyer_email' => 'owner@example.org'), $over) as $k => $v) {
		$p->set($k, $v);
	}
	return $p;
};
$pinned = array();
SiteRolloutPayload::$release_pin = function (string $stream, string $version) use (&$pinned) {
	$pinned[] = $version;
	return array('https://releases.example/static_files/joinery-core-' . ($version ?: '9.9.9') . '.tar.gz', str_repeat('0a', 32));
};
$copy_fields = SiteRolloutPayload::fields($copy_prov(), true);
check(end($pinned) === '0.8.497' && strpos($copy_fields['RELEASE_URL'], '0.8.497') !== false,
	'the copy installs its source\'s exact release, never the newest');
check($copy_fields['COPY_OF'] === (string)(int)$inst_source->key && $copy_fields['COPY_OF_KEY'] === $source_key,
	'the site install is dormant and records the source\'s node id and agent key');
check($copy_fields['ADMIN_EMAIL'] === '' && $copy_fields['ADMIN_PASSWORD_FETCH'] === '',
	'a copy creates no admin account and fetches no password: its accounts are its source\'s');
$script = (string)file_get_contents(SiteRolloutPayload::templatePath());
check(strpos($script, 'SITE_EXTRA+=(--dormant "--copy-of=${COPY_OF}" "--copy-of-key=${COPY_OF_KEY}")') !== false,
	'the script installs it dormant, by those two fields');
// B115: the copy runs its source's release's install.sh, which stops at an
// option it does not know; --keep-root-login is passed to no install, and
// root password login is closed by the script itself whatever ran.
check(strpos($script, '--keep-root-login') === false && strpos($script, "'PasswordAuthentication no'") !== false,
	'no install is passed --keep-root-login, and the script closes root password login itself');
check(version_compare(JobCommandBuilder::COPY_SOURCE_MIN_VERSION, JobCommandBuilder::COPY_INSTALL_MIN_VERSION, '>=')
	&& version_compare(JobCommandBuilder::COPY_FROM_BACKUPS_MIN_VERSION, JobCommandBuilder::COPY_INSTALL_MIN_VERSION, '>='),
	'no copy is started from a release whose install.sh lacks an option a copy\'s install passes');
foreach (array(
	'docker'      => array('cvp_docker_mode' => 'docker'),
	'a source with no agent key' => array('cvp_source_node_id' => (int)$inst_node->key),
	'no release'  => array('cvp_release' => 'latest'),
	'no source'   => array('cvp_source_node_id' => 0),
) as $what => $over) {
	$threw = false;
	try { SiteRolloutPayload::fields($copy_prov($over), false); } catch (Exception $e) { $threw = true; }
	check($threw, 'a copy install with ' . $what . ' is refused');
}
$fresh = SiteRolloutPayload::fields($copy_prov(array('cvp_install_mode' => 'fresh', 'cvp_release' => '')), false);
check(end($pinned) === '' && $fresh['COPY_OF'] === '', 'every other install takes the newest release and is not dormant');

// ---------------------------------------------------------------------------
section('A copy provision');

$prov = new CustomerCloudProvision(NULL);
$prov->set('cvp_origin', 'admin');
$prov->set('cvp_usr_user_id', 1);
$prov->set('cvp_domain', 'scp.example.org');
$prov->set('cvp_slug', 'harnessscp-prov-' . $tag);
$prov->set('cvp_docker_mode', 'bare-metal');
$prov->set('cvp_install_mode', 'copy');
$prov->set('cvp_source_node_id', 4242);
$prov->set('cvp_release', '0.8.497');
$threw = '';
try { $prov->prepare(); } catch (Exception $e) { $threw = $e->getMessage(); }
check($threw === '', 'an admin copy of a node, on bare metal, at a release, is a valid provision', $threw);
foreach (array(
	'on Docker'          => array('cvp_docker_mode', 'docker'),
	'with no release'    => array('cvp_release', ''),
	'from an order'      => array('cvp_origin', 'order'),
	'of no node'         => array('cvp_source_node_id', null),
) as $what => $over) {
	$p = new CustomerCloudProvision(NULL);   // a model's clone shares its fields
	foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => 'scp.example.org',
		'cvp_slug' => 'harnessscp-prov-' . $tag, 'cvp_docker_mode' => 'bare-metal', 'cvp_install_mode' => 'copy',
		'cvp_source_node_id' => 4242, 'cvp_release' => '0.8.497') as $k => $v) {
		$p->set($k, $v);
	}
	$p->set($over[0], $over[1]);
	$threw = false;
	try { $p->prepare(); } catch (Exception $e) { $threw = true; }
	check($threw, 'a copy provision ' . $what . ' is refused');
}

// ---------------------------------------------------------------------------
section('A finished copy install leaves the row a copy');

$inst_copy = $mk_node('instcopy', array('mgn_web_root' => '/var/www/html/scpsite/public_html',
	'mgn_install_state' => 'installing', 'mgn_copy_of_node_id' => (int)$inst_node->key));
$copy_row = $copy_prov(array('cvp_slug' => 'harnessscp-instcopy-' . $tag, 'cvp_status' => 'installing',
	'cvp_mgn_managed_node_id' => (int)$inst_copy->key, 'cvp_usr_user_id' => 1));
$copy_row->save();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', (int)$copy_row->key);
$copy_run = SiteRolloutPayload::openRun($copy_row, null);
harness_register_model('ServerRollout', $copy_run->key);
(new SiteRolloutPayload())->complete($copy_run, array('install_lines' => ''));
$inst_copy->load();
check($inst_copy->get('mgn_install_state') === 'copy', 'a copy\'s successful install leaves its row in state copy, not working',
	var_export($inst_copy->get('mgn_install_state'), true));
check($inst_copy->get('mgn_ssl_state') !== 'pending', 'and does not wait for a certificate: its source\'s arrives with the export');

// ---------------------------------------------------------------------------
section('The node-id word and the row swap');

$sw_src = $mk_node('swsrc', array('mgn_web_root' => '/var/www/html/scpsite/public_html', 'mgn_host' => '192.0.2.61',
	'mgn_agent_public_key' => $source_key, 'mgn_agent_version' => '1.49.1', 'mgn_agent_primitives' => 'check_status',
	'mgn_install_state' => 'switching', 'mgn_joinery_version' => '0.8.497'));
$sw_copy = $mk_node('swcopy', array('mgn_web_root' => '/var/www/html/scpsite/public_html', 'mgn_host' => '192.0.2.62',
	'mgn_agent_public_key' => $copy_key, 'mgn_agent_version' => '1.50.0', 'mgn_agent_primitives' => 'take_node_id,site_census',
	'mgn_install_state' => 'copy', 'mgn_copy_of_node_id' => (int)$sw_src->key));
$built = JobCommandBuilder::build_take_node_id($sw_copy, $sw_src);
check($built === array('primitive' => 'take_node_id', 'params' => array('node_id' => (int)$sw_src->key,
	'node_slug' => (string)$sw_src->get('mgn_slug'))), 'the copy is told its source\'s node id and slug, nothing else');
$threw = false;
try { JobCommandBuilder::build_take_node_id_primitive($sw_copy, $inst_node); } catch (Exception $e) { $threw = true; }
check($threw, 'a copy is never told to take any node\'s id but its own source\'s');

$sw_prov = new CustomerCloudProvision(NULL);
foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => 'scp.example.org',
	'cvp_slug' => 'harnessscp-swprov-' . $tag, 'cvp_status' => 'done', 'cvp_docker_mode' => 'bare-metal',
	'cvp_mgn_managed_node_id' => (int)$sw_copy->key) as $k => $v) {
	$sw_prov->set($k, $v);
}
$sw_prov->save();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $sw_prov->key);
// Each machine's escrow row: its unlock identity is on that machine's disk.
$sw_escrow = array();
foreach (array('old' => $sw_src, 'copy' => $sw_copy) as $which => $on) {
	$e = new DataRootEscrow(NULL);
	$e->set('dre_identity_key', base64_encode(random_bytes(32)));
	$e->set('dre_status', 'enrolled');
	$e->set('dre_hostname', harness_fixture_name('swap ' . $which));
	$e->set('dre_mgn_managed_node_id', (int)$on->key);
	$e->save();
	harness_register_row('dre_data_root_escrows', 'dre_data_root_escrow_id', $e->key);
	$sw_escrow[$which] = $e;
}

// The source runs in a container: its container is part of the old machine.
// Its release is on record; its copy's row, as a copy made here, has none.
$sw_src->set('mgn_container_name', 'scpswapsite');
$sw_src->set('mgn_joinery_version', '0.8.525');
$sw_src->save();
$sw_copy->set('mgn_joinery_version', null);
$sw_copy->save();
$tjob = ManagementJob::createFromBuild($sw_copy->key, 'take_node_id', $built, null, null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $tjob->key);
$tjob->set('mjb_status', 'completed');
$tjob->set('mjb_output', "=== [Step 1/1] take_node_id ===\n" . json_encode(array('api_version' => '1.0',
	'data' => array('staged' => true, 'node_id' => (int)$sw_src->key, 'from_node_id' => (int)$sw_copy->key))));
$tjob->save();
JobResultProcessor::process($tjob);
$tjob->load();
$sw_src->load();
check(json_decode((string)$tjob->get('mjb_result'), true)['taken'] === false
	&& (string)$sw_src->get('mgn_agent_public_key') === $source_key,
	'processing the result on its own (a page view, a sweep) records what was staged and swaps nothing');

$taken = JobResultProcessor::complete_take_node_id($tjob);
$sw_src->load(); $sw_copy->load(); $sw_prov->load();
check($taken === (int)$sw_src->key, 'answering the result makes the swap and names the id the copy may take', (string)$tjob->get('mjb_result'));
check((string)$sw_src->get('mgn_agent_public_key') === $copy_key && (string)$sw_src->get('mgn_host') === '192.0.2.62'
	&& (string)$sw_src->get('mgn_agent_version') === '1.50.0' && $sw_src->get('mgn_install_state') === null,
	'the node keeps its id and slug and takes the copy\'s machine: its key, host and agent, and is a working site');
check((string)$sw_copy->get('mgn_agent_public_key') === $source_key && (string)$sw_copy->get('mgn_host') === '192.0.2.61'
	&& $sw_copy->get('mgn_install_state') === 'retired',
	'the copy\'s row takes the old machine and its key, retired, for the way back');
check((int)$sw_prov->get('cvp_mgn_managed_node_id') === (int)$sw_src->key, 'the provision follows its machine to the node');
$sw_escrow['old']->load(); $sw_escrow['copy']->load();
check((int)$sw_escrow['copy']->get('dre_mgn_managed_node_id') === (int)$sw_src->key
	&& (int)$sw_escrow['old']->get('dre_mgn_managed_node_id') === (int)$sw_copy->key,
	'so does each machine\'s escrow row: the node\'s page shows the key of the machine it holds now (B56)');
check((string)$sw_src->get('mgn_container_name') === '' && (string)$sw_copy->get('mgn_container_name') === 'scpswapsite',
	'a container source\'s container stays with the old machine: the node is bare metal now');
check((string)$sw_copy->get('mgn_joinery_version') === '0.8.525' && (string)$sw_src->get('mgn_joinery_version') === '0.8.525',
	'the old machine\'s row keeps the release both machines run: its container, held stopped, can never say it again, '
	. 'and Permanently Delete Site asks it (B52)', (string)$sw_copy->get('mgn_joinery_version'));
check((string)$sw_copy->get('mgn_name') === $sw_src->get('mgn_name') . ' (old container)',
	'the retired row is named for what it holds now: the site\'s old container, not its copy', (string)$sw_copy->get('mgn_name'));
check(JobResultProcessor::complete_take_node_id($tjob) === 0, 'a result answered once is never swapped again');

SiteCopySwap::go_back($sw_src, $sw_copy);
$sw_src->load(); $sw_copy->load(); $sw_prov->load();
check((string)$sw_src->get('mgn_agent_public_key') === $source_key && $sw_src->get('mgn_install_state') === 'switching'
	&& (string)$sw_copy->get('mgn_agent_public_key') === $copy_key && $sw_copy->get('mgn_install_state') === 'copy'
	&& (int)$sw_prov->get('cvp_mgn_managed_node_id') === (int)$sw_copy->key,
	'the way back puts both machines back, the node frozen for its owner to unfreeze');
check((string)$sw_src->get('mgn_container_name') === 'scpswapsite', 'and the container comes back with its machine');
$sw_escrow['old']->load(); $sw_escrow['copy']->load();
check((int)$sw_escrow['old']->get('dre_mgn_managed_node_id') === (int)$sw_src->key
	&& (int)$sw_escrow['copy']->get('dre_mgn_managed_node_id') === (int)$sw_copy->key,
	'and each escrow row with its machine');
check((string)$sw_copy->get('mgn_name') === $sw_src->get('mgn_name') . ' (copy)', 'and the other row is the copy again, by name',
	(string)$sw_copy->get('mgn_name'));
$sw_src->set('mgn_container_name', null);
$sw_src->save();

$sw_src->set('mgn_install_state', null);
$sw_src->save();
$threw = '';
try { SiteCopySwap::take_over($sw_src, $sw_copy); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'a working site') !== false, 'a source that is not frozen is never taken over', $threw);
$sw_src->load();
check((string)$sw_src->get('mgn_agent_public_key') === $source_key, 'and nothing moved');

// ---------------------------------------------------------------------------
section('Preflight');

$src_status = json_encode(array('backup_recovery_state' => 'proven'));
$source_cols = array('mgn_web_root' => '/var/www/html/scpsite/public_html', 'mgn_site_url' => 'https://scp.example.org',
	// The source's agent seals to the copy's X-Wing key (COPY_EXPORT_KEM_MIN_AGENT_VERSION).
	'mgn_host' => '192.0.2.63', 'mgn_agent_public_key' => $source_key, 'mgn_agent_version' => JobCommandBuilder::COPY_EXPORT_KEM_MIN_AGENT_VERSION, 'mgn_agent_last_poll' => gmdate('Y-m-d H:i:s'),
	'mgn_agent_primitives' => 'backup_run,copy_export,site_census,check_status', 'mgn_joinery_version' => '0.8.580',
	'mgn_last_status_data' => $src_status, 'mgn_backup_recovery_fpr' => str_repeat('ab', 32),
	'mgn_agent_server_manager' => 'inactive',
	'mgn_last_host_report' => json_encode(array('memory' => array('total_bytes' => 1000000000),
		'disk' => array('avail_bytes' => 9000000000), 'sites' => array('scpsite'))));
$src = $mk_node('src', $source_cols);
// Its backups, on a target of the test's own.
sm_test_node_space($src);
check(SiteCopyRunner::source_refusals($src) === array(), 'a bare-metal site on a current release with the words, a proven key and backups can be copied',
	implode(' | ', SiteCopyRunner::source_refusals($src)));
foreach (array(
	// A running container site copies too (D4); its host, which freezes it, must be known.
	'a container site with no host on record' => array('mgn_container_name', 'scpsite', 'placement record'),
	'an old release'     => array('mgn_joinery_version', '0.8.496', 'needs ' . JobCommandBuilder::COPY_SOURCE_MIN_VERSION),
	'a release whose agent cannot download a copy\'s backup' => array('mgn_agent_version', '1.146.0',
		'Update it to release ' . JobCommandBuilder::QUIET_TRANSFER_FIXED_RELEASE),
	'an older agent'     => array('mgn_agent_primitives', 'check_status', 'update'),
	'an unproven key'    => array('mgn_last_status_data', json_encode(array('backup_recovery_state' => 'unproven')), 'cannot run'),
	'a management node'  => array('mgn_agent_server_manager', 'active', 'management node'),
	'another layout'     => array('mgn_web_root', '/home/x/public_html', 'web root'),
) as $what => $c) {
	$n = new ManagedNode($src->key, TRUE);   // a model's clone shares its fields
	$n->set($c[0], $c[1]);
	$why = implode(' | ', SiteCopyRunner::source_refusals($n));
	check(strpos($why, $c[2]) !== false, 'preflight refuses ' . $what, $why);
}

$chain_time = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
$chain_id = 'chain-' . gmdate('Ymd_His', time() - 7200);
$listing = array('chains' => array(array('chain_id' => $chain_id, 'profile' => BackupProfile::MANAGER, 'bytes' => 70000000,
	'runs' => array(array('seq' => 0, 'time' => $chain_time, 'artifacts' => array('files' => 69000000, 'db' => 140000))))),
	'objects' => array(), 'error' => null);
SiteCopyRunner::$chain_lister = function ($node) use (&$listing) { return $listing; };
$chain = SiteCopyRunner::newest_chain($src);
check($chain['chain_id'] === $chain_id && $chain['time'] === $chain_time, 'the copy is made from the newest manager chain');

// The copy's server is the source's size.
$plans = function () {
	return array(
		array('id' => 'g6-nanode-1', 'memory_mb' => 1024, 'disk_mb' => 25600),
		array('id' => 'g6-standard-1', 'memory_mb' => 2048, 'disk_mb' => 51200),
		array('id' => 'g6-standard-2', 'memory_mb' => 4096, 'disk_mb' => 81920),
	);
};
check(SiteCopyRunner::same_size_type($src, SiteCopy::FROM_SOURCE, $plans, 'linode') === 'g6-nanode-1',
	'a 1 GB server (it reports a little less) is copied onto the 1 GB plan');
$n = new ManagedNode($src->key, TRUE);
$n->set('mgn_last_host_report', json_encode(array('memory' => array('total_bytes' => 4106113024))));
check(SiteCopyRunner::same_size_type($n, SiteCopy::FROM_SOURCE, $plans, 'linode') === 'g6-standard-2', 'a 4 GB server onto the 4 GB plan');
$n->set('mgn_last_host_report', null);
$n->set('mgn_last_status_data', json_encode(array('memory_total_mb' => 1900)));
check(SiteCopyRunner::same_size_type($n, SiteCopy::FROM_SOURCE, $plans, 'linode') === 'g6-standard-1',
	'with no host report, the memory its status reports');
$n->set('mgn_last_status_data', null);
$threw = '';
try { SiteCopyRunner::same_size_type($n, SiteCopy::FROM_SOURCE, $plans, 'linode'); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'not reported its memory') !== false, 'with no memory reported, the size is not guessed', $threw);
$own = new CustomerCloudProvision(NULL);
foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => 'scpsize.example.org', 'cvp_slug' => 'harnessscr-size-' . bin2hex(random_bytes(3)),
	'cvp_status' => 'done', 'cvp_docker_mode' => 'bare-metal', 'cvp_provider' => 'linode', 'cvp_instance_type' => 'g6-standard-1',
	'cvp_mgn_managed_node_id' => (int)$src->key) as $k => $v) {
	$own->set($k, $v);
}
$own->save();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $own->key);
check(SiteCopyRunner::same_size_type($src, SiteCopy::FROM_SOURCE, $plans, 'linode') === 'g6-standard-1',
	'a server this management node created is copied onto its own plan');
check(SiteCopyRunner::same_size_type($src, SiteCopy::FROM_SOURCE, $plans, 'hetzner') === 'g6-nanode-1',
	'onto another provider its plan means nothing: sized by memory instead');
$withdrawn = function () use ($plans) {
	return array_values(array_filter($plans(), function ($p) { return $p['id'] !== 'g6-standard-1'; }));
};
check(SiteCopyRunner::same_size_type($src, SiteCopy::FROM_SOURCE, $withdrawn, 'linode') === 'g6-nanode-1',
	'its own plan, no longer sold in the copy\'s region, is not carried: sized by memory instead (B31)');
$n = new ManagedNode($src->key, TRUE);
$n->set('mgn_container_name', 'scpsite');
check(SiteCopyRunner::same_size_type($n, SiteCopy::FROM_SOURCE, $plans, 'linode') === 'g6-nanode-1',
	'a container\'s plan is its shared server\'s: sized by memory instead');
$own->permanent_delete();
$stale = $listing;
$stale['chains'][0]['runs'][0]['time'] = gmdate('Y-m-d\TH:i:s\Z', time() - 30 * 3600);
SiteCopyRunner::$chain_lister = function ($node) use ($stale) { return $stale; };
$threw = '';
try { SiteCopyRunner::newest_chain($src); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'more than ' . SiteCopyRunner::BACKUP_MAX_AGE_HOURS . ' hours') !== false,
	'at the default age (a switch-over\'s final backup) a backup older than a day is refused, saying so', $threw);
SiteCopyRunner::$chain_lister = function ($node) use ($stale) { return $stale; };
check(SiteCopyRunner::newest_chain($src, null)['chain_id'] === $chain_id && SiteCopyRunner::source_refusals($src) === array(),
	'but a copy starts from a day-old backup: its run backs the site up first (B53)', implode(' | ', SiteCopyRunner::source_refusals($src)));
SiteCopyRunner::$chain_lister = function ($node) use (&$listing) { return $listing; };
// Signing a chain's links, and a backup run's grant, read backup storage, where
// this fixture chain is not; the builders themselves are job_command_builder's to test.
JobCommandBuilder::set_shelf_listing_for_tests(array());
SiteCopyRunner::$stage_builder = function ($node, $chain) {
	return array('primitive' => 'copy_stage', 'params' => array('chain_id' => $chain['chain_id'],
		'manifest_url' => 'https://x.invalid/m', 'artifact_urls' => array()));
};
check(SiteCopyRunner::disk_needed($chain) === 70000000 + 2 * 69000000 + 6 * 140000 + SiteCopyRunner::DISK_HEADROOM,
	'the disk a copy needs: the chain staged, the files unpacked, the database loaded, and headroom');

$stray = $mk_node('stray', array('mgn_install_state' => 'copy', 'mgn_copy_of_node_id' => (int)$src->key));
$why = implode(' | ', SiteCopyRunner::source_refusals($src));
check(strpos($why, 'already has a dormant copy') !== false, 'a copy row made by hand still counts as the site\'s copy', $why);
$stray->soft_delete();

// ---------------------------------------------------------------------------
section('The source\'s root SSH keys travel only as the operator saw them (WP15)');

$wp15_fp1 = 'SHA256:' . str_repeat('B', 43);
$wp15_fp2 = 'SHA256:' . str_repeat('C', 43);
$wp15_n = new ManagedNode($src->key, TRUE);
check(SiteCopyRunner::source_root_keys($wp15_n)['known'] === false, 'a source that has not reported its keys: none known, none carried');
$wp15_n->set('mgn_last_host_report', json_encode(array('root_ssh' => array('keys' => array(
	array('fingerprint' => $wp15_fp1, 'carry' => true, 'type' => 'ssh-ed25519', 'key' => 'AAAAC3Nza', 'comment' => 'me'),
	array('fingerprint' => $wp15_fp2, 'carry' => false, 'type' => '', 'key' => '', 'comment' => ''))))));
$wp15_r = SiteCopyRunner::source_root_keys($wp15_n);
check($wp15_r['known'] === true && count($wp15_r['keys']) === 2 && $wp15_r['keys'][1]['carry'] === false,
	'the report is read back with each key\'s fingerprint and whether it can be carried');
$wp15_carry = new ReflectionMethod('SiteCopyRunner', 'carried_key_lines');
check($wp15_carry->invoke(null, $wp15_n, array()) === '', 'unticked: nothing is carried');
check($wp15_carry->invoke(null, $wp15_n, array('carry_root_keys' => true, 'key_fingerprints' => $wp15_fp1)) === 'ssh-ed25519 AAAAC3Nza me',
	'ticked with the fingerprints shown: the bare key is carried, the restricted one is not');
$wp15_threw = '';
try { $wp15_carry->invoke(null, $wp15_n, array('carry_root_keys' => true, 'key_fingerprints' => $wp15_fp2)); } catch (Exception $e) { $wp15_threw = $e->getMessage(); }
check(strpos($wp15_threw, 'changed since you looked') !== false, 'keys that differ from the ones shown are refused', $wp15_threw);

// ---------------------------------------------------------------------------
section('A copy onto a new server takes a plan its region sells (B31)');

// A provider that withdrew a plan from one region and still sells it in another.
$b31_driver = new class implements CloudInstanceTypes {
	public function instanceTypes(string $region = ''): array {
		$old = array('id' => 'old-1', 'memory_mb' => 2048, 'disk_mb' => 40960);
		$new = array('id' => 'new-1', 'memory_mb' => 4096, 'disk_mb' => 81920);
		return array('east' => array($old, $new), 'west' => array($new), 'nowhere' => array())[$region] ?? array($old, $new);
	}
	public function defaultRegion(): string { return 'east'; }
	public function defaultInstanceType(string $region = ''): string { return $region === 'west' ? 'new-1' : 'old-1'; }
	public function defaultImage(): string { return 'ubuntu-26.04'; }
};
OperatorCloudAccount::$driver_factory = function ($token, $provider) use ($b31_driver) { return $b31_driver; };
harness_defer(function () { OperatorCloudAccount::$driver_factory = null; });
$b31_oca = new OperatorCloudAccount(NULL);
$b31_oca->set('oca_provider', 'linode');
$b31_oca->set('oca_account_name', 'B31 plans ' . $tag);
$b31_oca->set('oca_method', OperatorCloudAccount::METHOD_KEY);
$b31_oca->set('oca_status', OperatorCloudAccount::STATUS_ACTIVE);
$b31_oca->store_credential('b31-token-' . $tag);
$b31_oca->save();
harness_register_row('oca_operator_cloud_accounts', 'oca_operator_cloud_account_id', $b31_oca->key);
$b31_start = function (string $region, string $type) use ($src, $b31_oca) {
	try {
		SiteCopyRunner::start_new_server($src, array('account' => 'oca:' . (int)$b31_oca->key, 'region' => $region, 'type' => $type), 1);
	} catch (Exception $e) {
		return $e->getMessage();
	}
	return '';
};
$b31_why = $b31_start('west', 'old-1');
check(strpos($b31_why, 'does not sell plan old-1 in west. Plans sold there: new-1.') !== false && SiteCopy::live_for_source((int)$src->key) === null,
	'a plan the region does not sell is refused with the plans it does, and nothing is made', $b31_why);
$b31_why = $b31_start('nowhere', 'new-1');
check(strpos($b31_why, 'sells no plan in nowhere') !== false && SiteCopy::live_for_source((int)$src->key) === null,
	'a region that sells no plan is refused, and nothing is made', $b31_why);

// ---------------------------------------------------------------------------
section('A copy onto a server the owner brings');

$copy = SiteCopyRunner::start_own_server($src, null);
harness_register_row('scp_site_copies', 'scp_site_copy_id', $copy->key);
check($copy->status() === SiteCopy::STATUS_WAITING && $copy->get('scp_release') === '0.8.580',
	'the copy waits for its server, pinned to the source\'s release');
$cmd = SiteCopyRunner::owner_command($copy);
check(strpos($cmd, "/utils/latest_release?version=0.8.580'") !== false
	&& strpos($cmd, "site --bare-metal 'scpsite' \$PWF 'scp.example.org'") !== false
	&& strpos($cmd, 'grep -q "peer map=joinery_admin" install.sh') !== false
	&& strpos($cmd, '--dormant --copy-of=' . (int)$src->key . " --copy-of-key='" . $source_key . "'") !== false,
	'the owner\'s command installs the source\'s release, site name and domain, dormant, recording the source', $cmd);
check(preg_match('/curl [^\n]*--retry-all-errors[^\n]* -o release\.tar\.gz [^\n]* && tar xzf release\.tar\.gz && cd maintenance_scripts\/install_tools$/m', $cmd) === 1 && strpos($cmd, '| tar') === false,
	'a download that is cut is tried again, and unpacked only when it is whole', $cmd);
// The lines are pasted one after another, here with a download that fails and
// a folder an earlier try left: its install.sh must not run.
$own_dir = sys_get_temp_dir() . '/scprun_own_' . bin2hex(random_bytes(4));
mkdir($own_dir . '/bin', 0700, true);
mkdir($own_dir . '/copy/maintenance_scripts/install_tools', 0700, true);
harness_defer(function () use ($own_dir) { exec('rm -rf ' . escapeshellarg($own_dir)); });
file_put_contents($own_dir . '/bin/curl', "#!/bin/bash\nexit 18\n");
file_put_contents($own_dir . '/copy/maintenance_scripts/install_tools/install.sh', "#!/bin/bash\n# peer map=joinery_admin\necho EARLIER_RELEASE_RAN\n");
chmod($own_dir . '/bin/curl', 0700);
chmod($own_dir . '/copy/maintenance_scripts/install_tools/install.sh', 0700);
file_put_contents($own_dir . '/paste.sh', 'PATH=' . escapeshellarg($own_dir . '/bin') . ':$PATH' . "\n"
	. preg_replace('/^PWF=.*$/m', 'PWF=""', str_replace('/root/joinery-copy', $own_dir . '/copy', $cmd)) . "\n");
$own_out = (string)shell_exec('bash ' . escapeshellarg($own_dir . '/paste.sh') . ' 2>&1');
check(strpos($own_out, 'EARLIER_RELEASE_RAN') === false && strpos($own_out, 'install.sh') !== false,
	'and when it does not come, the release an earlier try left is not installed', $own_out);
check(strpos($cmd, '--keep-root-login') === false,
	'and leaves root SSH login to the self-hosted default: nothing logs in to the owner\'s server over SSH after it', $cmd);
$threw = '';
try { SiteCopyRunner::start_own_server($src, null); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'already has a copy') !== false, 'a site has one copy at a time', $threw);

$ajr = new AgentJoinRequest(NULL);
$ajr_key = base64_decode($copy_key);
foreach (array('ajr_claimed_name' => 'scpsite', 'ajr_public_key' => $copy_key,
	'ajr_fingerprint' => AgentJoinRequest::fingerprint($ajr_key), 'ajr_source_ip' => '192.0.2.70',
	'ajr_agent_version' => '1.50.0', 'ajr_web_root' => '/var/www/html/scpsite/public_html', 'ajr_status' => 'pending') as $k => $v) {
	$ajr->set($k, $v);
}
$ajr->save();
harness_register_row('ajr_agent_join_requests', 'ajr_agent_join_request_id', $ajr->key);
$cands = SiteCopyRunner::candidate_joins($copy);
check(count(array_filter($cands, function ($r) use ($ajr) { return (int)$r->key === (int)$ajr->key; })) === 1,
	'a join from an agent named after the source\'s site is offered as the copy');
$cnode = SiteCopyRunner::approve_join($copy, $ajr);
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $cnode->key);
$copy->load();
check($cnode->get('mgn_install_state') === 'copy' && (int)$cnode->get('mgn_copy_of_node_id') === (int)$src->key
	&& (string)$cnode->get('mgn_agent_public_key') === $copy_key && (int)$copy->get('scp_copy_node_id') === (int)$cnode->key
	&& (string)$cnode->get('mgn_web_root') === '/var/www/html/scpsite/public_html' && $cnode->get('mgn_host') === '192.0.2.70',
	'approving makes the copy\'s row: a copy of the source, holding the joined key, host and web root');
check(!$cnode->is_operational(), 'and no automation treats it as a working site');

// The first run starts once the copy's agent has reported its words.
SiteCopyRunner::advance($copy); $copy->load();
check($copy->status() === SiteCopy::STATUS_WAITING, 'before the copy reports its words, the run waits');
$cnode->set('mgn_agent_primitives', 'host_report,copy_import,copy_stage,copy_restore,site_census,take_node_id');
$copy_kem = base64_encode((new XWing())->publicKey(random_bytes(32)));
$cnode->set('mgn_agent_kem_public_key', $copy_kem);
$cnode->set('mgn_agent_kem_signature', base64_encode(sodium_crypto_sign_detached("joinery-agent-kem-v1\n" . $copy_kem,
	sodium_crypto_sign_secretkey($copy_pair))));
$cnode->set('mgn_last_host_report', json_encode(array('memory' => array('total_bytes' => 1000000000),
	'disk' => array('avail_bytes' => 9000000000))));
$cnode->save();
SiteCopyRunner::advance($copy); $copy->load();
check($copy->status() === SiteCopy::STATUS_COPYING && $copy->get('scp_chain_id') === $chain_id,
	'then the first run starts, on the newest chain');
check($copy->steps()[0]['verdict'] === 'running' && !empty($copy->steps()[0]['job_id']),
	'and its first step is queued in the same call');

$step_job = function ($copy, int $i) {
	$job = new ManagementJob((int)$copy->steps()[$i]['job_id'], TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	return $job;
};
$census = function (int $rows) {
	return array('measured' => true, 'census' => array('version' => SiteCensus::VERSION,
		'tables' => array('usr_users' => 3, 'rql_request_logs' => $rows),
		'files' => array('uploads' => array('files' => 4, 'dirs' => 1, 'bytes' => 400, 'digest' => 'd1')),
		'secrets' => array('canary' => SecretBox::OPEN_OK, 'dead' => 0, 'present' => 3),
		'offloaded' => array('total' => 0, 'sampled' => 0, 'answered' => 0)));
};
$results = array(
	0 => array('completed', array('reported' => true)),
	1 => array('completed', array('backup_status' => 'success', 'message' => 'Incremental run 1')),
	2 => array('completed', array('exported' => true, 'bundle' => '{"body":"x","signature":"y"}')),
	3 => array('completed', array('imported' => true, 'chains' => array($chain_id), 'host_files' => 27,
		'look_path' => '/.joinery-look/0123456789abcdef0123456789abcdef')),
	4 => array('completed', array('staged' => true)),
	5 => array('completed', array('restored' => true)),
	6 => array('completed', $census(75)),
	7 => array('completed', $census(50)),
);
// The backup the run takes lands in a chain of its own: the policy began a new
// one. The copy follows it, not the chain it started on.
$fresh_id = 'chain-' . gmdate('Ymd_His', time() - 60);
$fresh = array('chains' => array(array('chain_id' => $fresh_id, 'profile' => BackupProfile::MANAGER, 'bytes' => 70000000,
	'runs' => array(array('seq' => 0, 'time' => gmdate('Y-m-d\TH:i:s\Z', time() - 30), 'artifacts' => array('files' => 69000000, 'db' => 140000))))),
	'objects' => array(), 'error' => null);
$ops = array();
$was_listing = $listing;
foreach ($results as $i => $r) {
	SiteCopyRunner::advance($copy); $copy->load();
	$step = $copy->steps()[$i];
	check($step['verdict'] === 'running' && !empty($step['job_id']), 'step ' . ($i + 1) . ' (' . $step['op'] . ' on the ' . $step['on'] . ') is queued',
		(string)$copy->get('scp_halt_reason'));
	if (empty($step['job_id'])) {
		break;
	}
	$job = $step_job($copy, $i);
	$ops[] = $job->get('mjb_job_type') . '@' . ((int)$job->get('mjb_mgn_managed_node_id') === (int)$src->key ? 'source' : 'copy');
	if ($i === 1) {
		$bparams = json_decode((string)$job->get('mjb_parameters'), true);
		check((int)($bparams['full_interval_days'] ?? 0) !== SiteCopyRunner::FINAL_RUN_FULL_INTERVAL_DAYS && ($bparams['mode'] ?? '') === 'chain',
			'the run\'s backup takes the source\'s own chain policy, not the final backup\'s', json_encode($bparams));
		$listing = $fresh;
	}
	$finish($job, $r[0], $r[1]);
	// The result arriving moves the run: the next step is queued at once,
	// not at the next task tick (B40).
	SiteCopyRunner::job_finished($job); $copy->load();
	if ($i < count($results) - 1) {
		check($copy->steps()[$i]['verdict'] === 'passed' && $copy->steps()[$i + 1]['verdict'] === 'running'
			&& !empty($copy->steps()[$i + 1]['job_id']),
			'its result passes step ' . ($i + 1) . ' and queues step ' . ($i + 2) . ' in the same call',
			(string)$copy->get('scp_halt_reason'));
	}
}
check($ops === array('host_report@copy', 'backup_run@source', 'copy_export@source', 'copy_import@copy', 'copy_stage@copy',
	'copy_restore@copy', 'site_census@source', 'site_census@copy'), 'one job at a time, each on its own machine, in order: the source backed up first', implode(', ', $ops));
check($copy->get('scp_chain_id') === $fresh_id, 'and the copy is of the chain that backup is in (B53)', (string)$copy->get('scp_chain_id'));
$listing = $was_listing;
SiteCopyRunner::advance($copy); $copy->load();
check($copy->status() === SiteCopy::STATUS_DORMANT && $copy->get('scp_last_copied_time'),
	'the run ends dormant: the source is live, so rows it wrote since its backup do not block',
	(string)$copy->get('scp_halt_reason'));
$v = $copy->census();
check(is_array($v) && (int)$v['blocking'] === 0 && count($v['differences']) === 1, 'and the comparison is kept for the page');
check($copy->get('scp_look_path') === '/.joinery-look/0123456789abcdef0123456789abcdef', 'the look link the copy reported is kept');

// Copy again: a declined export stops the run, by name.
SiteCopyRunner::copy_again($copy, null); $copy->load();
check($copy->status() === SiteCopy::STATUS_COPYING, 'Copy again starts a new run');
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 0), 'completed', array('reported' => true));
SiteCopyRunner::advance($copy); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 1), 'completed', array('backup_status' => 'success'));
SiteCopyRunner::advance($copy); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 2), 'failed', array('exported' => false), 'the operator declined the export');
SiteCopyRunner::advance($copy); $copy->load();
check($copy->status() === SiteCopy::STATUS_HALTED && strpos((string)$copy->get('scp_halt_reason'), 'declined') !== false
	&& $copy->steps()[3]['verdict'] === 'skipped', 'a declined export stops the run and says so; nothing after it starts',
	(string)$copy->get('scp_halt_reason'));

// A backup of the source that fails stops the run before anything is exported.
SiteCopyRunner::copy_again($copy, null); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 0), 'completed', array('reported' => true));
SiteCopyRunner::advance($copy); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 1), 'completed', array('backup_status' => 'failed', 'message' => 'the target refused the upload'));
SiteCopyRunner::advance($copy); $copy->load();
check($copy->status() === SiteCopy::STATUS_HALTED && strpos((string)$copy->get('scp_halt_reason'), 'the backup of the site did not succeed: the target refused') !== false
	&& empty($copy->steps()[2]['job_id']), 'a failed backup of the source stops the run before the export, saying why',
	(string)$copy->get('scp_halt_reason'));

// A backup that never started, because the source was at work on another backup
// or a verification, is not a failed one: it is asked for again a little later.
$busy = array('backup_status' => 'skipped', 'busy' => true, 'message' => 'Another backup is running on this machine.');
SiteCopyRunner::copy_again($copy, null); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 0), 'completed', array('reported' => true));
SiteCopyRunner::advance($copy); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$first = $step_job($copy, 1);
$finish($first, 'completed', $busy);
SiteCopyRunner::job_finished($first); $copy->load();
$step = $copy->steps()[1];
check($copy->status() === SiteCopy::STATUS_COPYING && $step['verdict'] === 'running' && (int)$step['job_id'] === (int)$first->key
	&& strpos($step['reason'], $src->get('mgn_name') . ' is busy with another backup or a verification. It is asked again at ') === 0,
	'a source busy with another backup is waited for, and the page says until when',
	$copy->get('scp_halt_reason') . ' / ' . $step['reason']);
SiteCopyRunner::advance($copy); $copy->load();
check((int)$copy->steps()[1]['job_id'] === (int)$first->key, 'it is not asked at every tick');
$first->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - SiteCopyRunner::BUSY_ASK_AGAIN_SECONDS - 1));
$first->save();
SiteCopyRunner::advance($copy); $copy->load();
$step = $copy->steps()[1];
check($copy->status() === SiteCopy::STATUS_COPYING && !empty($step['job_id']) && (int)$step['job_id'] !== (int)$first->key
	&& $step['verdict'] === 'running' && $step['reason'] === '', 'a few minutes later it is asked again', json_encode($step));
$second = $step_job($copy, 1);
check($second->get('mjb_job_type') === 'backup_run' && (int)$second->get('mjb_mgn_managed_node_id') === (int)$src->key, 'for a backup of the source');
$finish($second, 'completed', array('backup_status' => 'success'));
SiteCopyRunner::job_finished($second); $copy->load();
check($copy->steps()[1]['verdict'] === 'passed' && !empty($copy->steps()[2]['job_id']), 'and once that backup is made the run goes on',
	(string)$copy->get('scp_halt_reason'));
$finish($step_job($copy, 2), 'failed', array('exported' => false), 'ended by the test');
SiteCopyRunner::advance($copy); $copy->load();
// Bounded by the step's own wait, from the first ask.
SiteCopyRunner::copy_again($copy, null); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 0), 'completed', array('reported' => true));
SiteCopyRunner::advance($copy); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$first = $step_job($copy, 1);
$first->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - SiteCopyRunner::STEP_WAIT_MINUTES['backup_run'] * 60 + 60));
$finish($first, 'completed', $busy);
$first->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - 3600));
$first->save();
SiteCopyRunner::advance($copy); $copy->load();
$second = $step_job($copy, 1);
check($copy->status() === SiteCopy::STATUS_COPYING && (int)$second->key !== (int)$first->key, 'a source still busy just inside the limit is asked once more',
	(string)$copy->get('scp_halt_reason'));
$steps = $copy->steps();
$steps[1]['state']['first_asked'] -= 120;
$copy->set_steps($steps);
$copy->save();
$finish($second, 'completed', $busy);
SiteCopyRunner::advance($copy); $copy->load();
check($copy->status() === SiteCopy::STATUS_HALTED && strpos((string)$copy->get('scp_halt_reason'), 'Back up this site: ' . $src->get('mgn_name')
	. ' was still busy with another backup or a verification after ' . SiteCopyRunner::STEP_WAIT_MINUTES['backup_run'] . ' minutes') === 0
	&& empty($copy->steps()[2]['job_id']), 'past the limit the run stops, saying what held it', (string)$copy->get('scp_halt_reason'));

// A step that takes too long says which of the two it is: still at work, or
// never taken up by its server. Its name is in plain words, as on the page.
foreach (array('running' => 'it has not finished in ', 'queued' => ' has not taken it up in ') as $status => $words) {
	SiteCopyRunner::copy_again($copy, null); $copy->load();
	SiteCopyRunner::advance($copy); $copy->load();
	$slow = $step_job($copy, 0);
	$slow->set('mjb_status', $status);
	$slow->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - 3 * 86400));
	$slow->save();
	SiteCopyRunner::advance($copy); $copy->load();
	$why = (string)$copy->get('scp_halt_reason');
	check($copy->status() === SiteCopy::STATUS_HALTED && strpos($why, 'Check the new server has room: ') === 0
		&& strpos($why, $words) !== false && ($status === 'running' || strpos($why, (string)$cnode->get('mgn_name')) !== false),
		'a step left ' . $status . ' for days stops the run, saying so', $why);
	$finish($slow, 'failed', null, 'ended by the test');
}

// A copy too small for the run stops before anything leaves the source.
$cnode->set('mgn_last_host_report', json_encode(array('memory' => array('total_bytes' => 1000000000),
	'disk' => array('avail_bytes' => 1000000))));
$cnode->save();
SiteCopyRunner::copy_again($copy, null); $copy->load();
check(!empty($copy->steps()[0]['job_id']), 'Copy again queues the run\'s first step at once, not at the next task tick');
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 0), 'completed', array('reported' => true));
SiteCopyRunner::advance($copy); $copy->load();
check($copy->status() === SiteCopy::STATUS_HALTED && strpos((string)$copy->get('scp_halt_reason'), 'free') !== false
	&& empty($copy->steps()[1]['job_id']), 'a copy without the disk for the run stops before anything is asked of the source',
	(string)$copy->get('scp_halt_reason'));

// The look box goes once the copy is the site: at its last steps, running or
// stopped, and wherever the address is at the copy. A run that stopped before
// the switch, or a switch gone back, keeps it.
$was_switch = $copy->switch_record();
foreach (array(
	array(array(), false, 'a run stopped before any switch'),
	array(array('phase' => 'switch', 'address_at' => 'source'), false, 'a switch stopped before the address moved'),
	array(array('phase' => 'back', 'address_at' => 'source'), false, 'a switch gone back'),
	array(array('phase' => 'start', 'address_at' => 'copy'), true, 'the address at the copy, its start stopped'),
	array(array('phase' => 'settle', 'address_at' => 'copy'), true, 'the last steps stopped'),
	array(array('phase' => 'settle'), true, 'the last steps of a switch that moves no address of ours'),
) as $case) {
	$copy->set_switch_record($case[0]);
	check($copy->copy_is_the_site() === $case[1], $case[2] . ': the copy is ' . ($case[1] ? '' : 'not ') . 'the site');
}
$copy->set_switch_record($was_switch);
$tab = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/copy.php'));
check(strpos($tab, "\nif (!\$site_copy->copy_is_the_site() && (string)(\$site_copy->switch_record()['phase'] ?? '') !== 'start' && \$site_copy->get('scp_look_path')") !== false
	&& substr_count($tab, 'Look at the copy.') === 2, 'and the Copy tab shows its look box by that, and not once a switch-over has started the copy');

// Memory: a copy holds at least its source's, except a container site's,
// whose report is its whole shared server's.
$small = new ManagedNode($cnode->key, TRUE);
$small->set('mgn_last_host_report', json_encode(array('memory' => array('total_bytes' => 1000000000),
	'disk' => array('avail_bytes' => 90000000000))));
$big = new ManagedNode($src->key, TRUE);
$big->set('mgn_last_host_report', json_encode(array('memory' => array('total_bytes' => 4106113024))));
$why = (string)SiteCopyRunner::fit_refusal($copy, $big, $small);
check(strpos($why, 'of memory') !== false, 'a 1 GB copy of a 4 GB bare-metal server is refused', $why);
$big->set('mgn_container_name', 'scpsite');
check(SiteCopyRunner::fit_refusal($copy, $big, $small) === null, 'a 1 GB copy of a container site on a 4 GB shared server is not');

// The room is the data root's where the server has one, and what its root disk
// can still give it. $need_of sets a chain that needs about that many bytes.
$own_lister = SiteCopyRunner::$chain_lister;
$need_of = function (int $need) use ($chain_time) {
	$files = intdiv($need - SiteCopyRunner::DISK_HEADROOM, 2);
	SiteCopyRunner::$chain_lister = function ($node) use ($files, $chain_time) {
		return array('chains' => array(array('chain_id' => 'chain-room', 'profile' => BackupProfile::MANAGER, 'bytes' => 0,
			'runs' => array(array('seq' => 0, 'time' => $chain_time, 'artifacts' => array('files' => $files, 'db' => 0))))),
			'objects' => array(), 'error' => null);
	};
};
$room = function (array $disk, $pool) use ($copy, $big, $small): string {
	$report = array('memory' => array('total_bytes' => 1000000000), 'disk' => $disk);
	if ($pool !== null) { $report['disk_pool'] = $pool; }
	$small->set('mgn_last_host_report', json_encode($report));
	return (string)SiteCopyRunner::fit_refusal($copy, $big, $small);
};
$gb = 1000000000;
$nanode = array('avail_bytes' => 5026254848, 'total_bytes' => 26319294464);
$nanode_pool = array('avail_bytes' => 16623452160, 'device' => '', 'root_keeps_bytes' => 3221225472);
$need_of(8 * $gb);
check($room($nanode, $nanode_pool) === '', 'a 1 GB server with 5 GB free on its root disk and 16 on its data root takes a copy of 8');
check(SiteCopyRunner::copy_room(array('disk' => $nanode, 'disk_pool' => $nanode_pool)) === 16623452160 + 5026254848 - 3221225472,
	'its room is the data root\'s free space and what the root disk has above the figure it keeps');
$why = $room(array('avail_bytes' => 3 * $gb, 'total_bytes' => 25 * $gb), array('avail_bytes' => 700000000, 'device' => '', 'root_keeps_bytes' => 3221225472));
check(strpos($why, BackupRunner::human(700000000) . ' free') !== false, 'a full data root the root disk can add nothing to is refused, naming its figure', $why);
$need_of(20 * $gb);
$wide = array('avail_bytes' => 54 * $gb, 'total_bytes' => 84 * $gb);
check($room($wide, array('avail_bytes' => 16 * $gb, 'device' => '', 'root_keeps_bytes' => 3221225472)) === '',
	'an 80 GB server whose data root has 16 GB free now, and room to grow, takes a copy of 20');
$why = $room($wide, array('avail_bytes' => 16 * $gb, 'device' => '/dev/disk/by-id/scsi-x', 'root_keeps_bytes' => 0));
check(strpos($why, ' free') !== false, 'the same figures on a device of its own do not: the root disk gives it nothing', $why);
check(SiteCopyRunner::copy_room(array('disk' => $wide, 'disk_pool' => array('avail_bytes' => 16 * $gb, 'device' => '', 'root_keeps_bytes' => 0)))
		=== 16 * $gb + 54 * $gb - intdiv(84 * $gb * 15, 100)
	&& SiteCopyRunner::copy_room(array('disk' => array('avail_bytes' => 10 * $gb, 'total_bytes' => 25 * $gb),
		'disk_pool' => array('avail_bytes' => $gb, 'device' => '', 'root_keeps_bytes' => 0))) === $gb + 10 * $gb - 6442450944,
	'where no kept figure is recorded the root disk keeps the larger of 6 GiB and 15%');
foreach (array('none', 'unknown', null) as $pool) {
	check($room($wide, $pool) === '' && strpos($room(array('avail_bytes' => 19 * $gb), $pool), ' free') !== false,
		'with disk_pool ' . var_export($pool, true) . ' the root disk is what counts');
}
check(strpos($room($wide, array('avail_bytes' => 'unknown', 'device' => '')), 'did not report its disk') !== false,
	'a data root whose free space was not read is not judged by the root disk');
check(strpos($room($wide, 'not_mounted'), 'not mounted') !== false, 'a data root that is down takes no copy');
$n = new ManagedNode($src->key, TRUE);
$n->set('mgn_container_name', 'scpsite');
$n->set('mgn_last_host_report', null);
$n->set('mgn_last_status_data', json_encode(array('memory_total_mb' => 960)));
$need_of(19 * $gb);
check(SiteCopyRunner::same_size_type($n, SiteCopy::FROM_SOURCE, $plans, 'linode') === 'g6-standard-1',
	'a copy of 19 GB is not put on the 25 GB plan, whose data root cannot hold it');
$need_of(16 * $gb);
check(SiteCopyRunner::same_size_type($n, SiteCopy::FROM_SOURCE, $plans, 'linode') === 'g6-nanode-1', 'one of 16 GB is');
SiteCopyRunner::$chain_lister = $own_lister;

// The source moved to another release: the copy cannot follow. The Refresh
// is refused before anything moves, and the copy is left as it was.
$src->set('mgn_joinery_version', '0.8.581');
$src->save();
$before = array($copy->status(), (string)$copy->get('scp_halt_reason'), json_encode($copy->steps()));
$refused = '';
try { SiteCopyRunner::copy_again($copy, null); } catch (SiteCopyException $e) { $refused = $e->getMessage(); }
$copy->load();
check(strpos($refused, 'exact release') !== false && strpos($refused, '0.8.581') !== false && strpos($refused, '0.8.580') !== false,
	'a Refresh of a copy made at an older release than its site\'s is refused, naming both releases', $refused);
check(array($copy->status(), (string)$copy->get('scp_halt_reason'), json_encode($copy->steps())) === $before,
	'and the copy is left exactly as it was');
check(SiteCopyRunner::stale_release($copy) === $refused, 'its tab says the same, from the same rule');
$src->set('mgn_joinery_version', '0.8.580');
$src->save();
check(SiteCopyRunner::stale_release($copy) === null, 'a copy at its site\'s release is not stale');
$src->set('mgn_joinery_version', '0.8.581');
$src->save();

// Discard while the source waits for its owner to approve the export (B42):
// the export job is cancelled, and the source, asking whether the job is still
// wanted, hears that it was withdrawn and takes the request off its page.
$src->set('mgn_joinery_version', '0.8.580');
$src->save();
$cnode->set('mgn_last_host_report', json_encode(array('memory' => array('total_bytes' => 1000000000),
	'disk' => array('avail_bytes' => 9000000000))));
$cnode->save();
SiteCopyRunner::copy_again($copy, null); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 0), 'completed', array('reported' => true));
SiteCopyRunner::advance($copy); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$finish($step_job($copy, 1), 'completed', array('backup_status' => 'success'));
SiteCopyRunner::advance($copy); $copy->load();
SiteCopyRunner::advance($copy); $copy->load();
$export = $step_job($copy, 2);
$export->set('mjb_status', 'running');
$export->save();
$asked = AgentChannelEndpoint::job_status_answer((int)$src->key, (int)$export->key);
check($asked !== null && $asked['withdrawn'] === false, 'while the export waits for approval the source hears it is still wanted');
check(AgentChannelEndpoint::job_status_answer((int)$cnode->key, (int)$export->key) === null,
	'and another node asking about it hears nothing');

// Discard. The copy's server was made for it; removing the row removes its
// provision, and the tab, which asks after, still names the instance.
$made = new CustomerCloudProvision(NULL);
foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => 'scpmade.example.org',
	'cvp_slug' => 'harnessscr-made-' . bin2hex(random_bytes(3)), 'cvp_status' => 'done', 'cvp_docker_mode' => 'bare-metal',
	'cvp_provider' => 'linode', 'cvp_instance_id' => '55443322', 'cvp_instance_ip' => '192.0.2.70',
	'cvp_mgn_managed_node_id' => (int)$cnode->key) as $k => $v) {
	$made->set($k, $v);
}
$made->save();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $made->key);
$server = SiteCopyRunner::server_to_delete($copy);
SiteCopyRunner::discard($copy); $copy->load(); $cnode->load();
$export->load();
$asked = AgentChannelEndpoint::job_status_answer((int)$src->key, (int)$export->key);
check((string)$export->get('mjb_status') === 'cancelled' && $asked !== null && $asked['withdrawn'] === true,
	'Discard cancels the waiting export, and the source hears it was withdrawn', (string)$export->get('mjb_status'));
check($copy->status() === SiteCopy::STATUS_DISCARDED && $cnode->get('mgn_delete_time') && strpos($server, '192.0.2.70') !== false,
	'Discard ends the copy and removes its row, and names the server for its owner to delete at the provider', $server);
check(SiteCopy::live_for_source((int)$src->key) === null, 'and the site can be copied again');
$made->load();
$after = SiteCopyRunner::server_to_delete($copy);
check($made->get('cvp_delete_time') && strpos($after, 'instance 55443322') !== false,
	'once the row and its provision are removed, the server is still named by its instance', $after);

// ---------------------------------------------------------------------------
section('After a kept switch-over, the server to delete is the old machine, never the live one (B58)');

// The copy's provision follows the NEW server, which is now the live site. A
// copy row holding the old machine must never fall back to it.
$live_prov = new CustomerCloudProvision(NULL);
foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => 'scplive.example.org',
	'cvp_slug' => 'harnessscr-live-' . bin2hex(random_bytes(3)), 'cvp_status' => 'done', 'cvp_docker_mode' => 'bare-metal',
	'cvp_provider' => 'linode', 'cvp_instance_id' => '99887766', 'cvp_instance_ip' => '192.0.2.99',
	'cvp_mgn_managed_node_id' => (int)$src->key) as $k => $v) {
	$live_prov->set($k, $v);
}
$live_prov->save();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $live_prov->key);
$copy->set('scp_cvp_customer_cloud_provision_id', (int)$live_prov->key);

$old_box = $mk_node('oldbox', array('mgn_install_state' => 'retired', 'mgn_host' => '192.0.2.61'));
$copy->set('scp_copy_node_id', (int)$old_box->key);
$copy->save();
$named = SiteCopyRunner::server_to_delete($copy);
check(strpos($named, '192.0.2.61') !== false && strpos($named, '99887766') === false,
	'an old bare machine with no provision of its own is named by its address, not by the live server\'s provision', $named);
check(SiteCopyRunner::old_container($copy) === null, 'and it is not a container to remove from a host');

$old_ctr = $mk_node('oldctr', array('mgn_install_state' => 'retired', 'mgn_container_name' => 'scpoldctr'));
$copy->set('scp_copy_node_id', (int)$old_ctr->key);
$copy->save();
check(SiteCopyRunner::server_to_delete($copy) === '',
	'an old container names no server to delete at a provider: its host is shared', SiteCopyRunner::server_to_delete($copy));
$found = SiteCopyRunner::old_container($copy);
check($found && (int)$found->key === (int)$old_ctr->key,
	'and old_container() names its row, for Permanently Delete Site');

// Keep names the old server, and the copy keeps that answer: the owner then
// removes the old row, and with it its provision (B22).
$kept_box = $mk_node('keptbox', array('mgn_install_state' => 'retired', 'mgn_host' => '192.0.2.62'));
$kept_prov = new CustomerCloudProvision(NULL);
foreach (array('cvp_origin' => 'admin', 'cvp_usr_user_id' => 1, 'cvp_domain' => 'scpkept.example.org',
	'cvp_slug' => 'harnessscr-kept-' . bin2hex(random_bytes(3)), 'cvp_status' => 'done', 'cvp_docker_mode' => 'bare-metal',
	'cvp_provider' => 'linode', 'cvp_instance_id' => '11223344', 'cvp_instance_ip' => '192.0.2.62',
	'cvp_mgn_managed_node_id' => (int)$kept_box->key) as $k => $v) {
	$kept_prov->set($k, $v);
}
$kept_prov->save();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $kept_prov->key);
$copy->set('scp_copy_node_id', (int)$kept_box->key);
$copy->set('scp_status', SiteCopy::STATUS_SWITCHED);
$copy->set_switch_record(array('method' => SiteCopyRunner::METHOD_IP_SWAP, 'phase' => 'settle'));
$copy->save();
$kept_named = SiteCopyRunner::finish($copy);
$copy->load();
check($copy->status() === SiteCopy::STATUS_FINISHED && strpos($kept_named, 'instance 11223344') !== false,
	'Keep names the old server by its instance', $kept_named);
$kept_box->load();
$kept_box->permanent_delete();
$after_removal = SiteCopyRunner::server_to_delete($copy);
check(strpos($after_removal, 'instance 11223344') !== false && strpos($after_removal, '99887766') === false,
	'once the old row is removed, the kept copy still names the old server, never the one the site runs on', $after_removal);
$copy->set_switch_record(array('method' => SiteCopyRunner::METHOD_IP_SWAP));
$copy->save();
check(SiteCopyRunner::server_to_delete($copy) === '',
	'a kept copy with no server on record names none, rather than the live one', SiteCopyRunner::server_to_delete($copy));

SiteCopyRunner::$chain_lister = null;
SiteCopyRunner::$stage_builder = null;
JobCommandBuilder::set_shelf_listing_for_tests(null);
DbConnector::get_instance()->get_db_link()->query('SELECT pg_advisory_unlock(' . SiteCopyRunner::LOCK_KEY . ')');
// ---------------------------------------------------------------------------
section('A container source\'s host stages its certificate for the export (C7\'s B49)');

// The site's certificate is on its host, which ends its TLS: the export, made
// inside the container, carries only what the host stages there for it.
$cs_host = $mk_node('cshost', array('mgn_host' => '192.0.2.81', 'mgn_agent_public_key' => base64_encode(random_bytes(32)),
	'mgn_agent_version' => '1.90.0', 'mgn_agent_primitives' => 'site_quiet_host,hold_container,check_status'));
$cs_mgh = new ManagedHost(NULL);
foreach (array('mgh_name' => harness_fixture_name('SCP cs ' . $cs_host->key), 'mgh_slug' => 'harness-scp-cs-' . $cs_host->key, 'mgh_host' => '192.0.2.81',
		'mgh_mgn_managed_node_id' => (int)$cs_host->key) as $k => $v) {
	$cs_mgh->set($k, $v);
}
$cs_mgh->save();
$cs_mgh->load();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $cs_mgh->key);
$cs_src = $mk_node('cssrc', array_merge($source_cols, array('mgn_host' => '192.0.2.81', 'mgn_container_name' => 'csite',
	'mgn_mgh_managed_host_id' => (int)$cs_mgh->key, 'mgn_web_root' => '/var/www/html/csite/public_html',
	'mgn_site_url' => 'https://csite.example.org', 'mgn_agent_public_key' => base64_encode(random_bytes(32)))));
$run_steps = new ReflectionMethod('SiteCopyRunner', 'run_steps');
$label = function (array $steps) {
	return array_map(function ($s) { return $s['op'] . (($s['arg'] ?? '') !== '' ? ':' . $s['arg'] : '') . '/' . $s['on']; }, $steps);
};
$cs_ops = $label($run_steps->invoke(null, $cs_src));
$at = array_search('copy_export/source', $cs_ops, true);
check($at !== false && ($cs_ops[$at - 1] ?? '') === 'site_certificate_stage:stage/site_host'
	&& ($cs_ops[$at + 1] ?? '') === 'site_certificate_stage:clear/site_host',
	'a container source\'s run: its host stages the certificate just before the export and clears it just after', json_encode($cs_ops));
check(!in_array('site_certificate_stage:stage/site_host', $label($run_steps->invoke(null, $src)), true),
	'a site on its own server stages nothing: its export reads its own certificate');

$threw = '';
try { JobCommandBuilder::build_site_certificate_stage($cs_host, 'csite', 'stage', 'csite.example.org'); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'cannot hand a site its certificate') !== false, 'a host agent without the word is told so, not sent it', $threw);
$preflight = new ReflectionMethod('SiteCopyRunner', 'host_word_refusals');
$why = implode(' | ', $preflight->invoke(null, new SiteCopy(NULL), $cs_src));
check(strpos($why, 'site_certificate_stage') !== false || strpos($why, 'newer agent') !== false,
	'and the preflight refuses a running container\'s copy until its host can carry the certificate', $why);
$cs_host->set('mgn_agent_version', '1.91.0');
$cs_host->set('mgn_agent_primitives', 'site_certificate_stage,site_quiet_host,hold_container,check_status');
$cs_host->save();
check(JobCommandBuilder::build_site_certificate_stage($cs_host, 'csite', 'stage', 'CSite.Example.org')
		=== array('primitive' => 'site_certificate_stage', 'params' => array('action' => 'stage', 'name' => 'csite', 'domain' => 'csite.example.org'))
	&& JobCommandBuilder::build_site_certificate_stage($cs_host, 'csite', 'clear')
		=== array('primitive' => 'site_certificate_stage', 'params' => array('action' => 'clear', 'name' => 'csite')),
	'stage names the container and the domain it is served at; clear names the container alone');
check($preflight->invoke(null, new SiteCopy(NULL), $cs_src) === array(), 'with the word, nothing in the way');

harness_finish();
