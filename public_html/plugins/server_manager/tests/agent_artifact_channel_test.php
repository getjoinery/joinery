<?php
/** @joinery-test
 * name: agent_artifact_channel
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [maintenance_scripts/sysadmin_tools/**, maintenance_scripts/install_tools/**, public_html/includes/cloudflare_ip_ranges.txt, public_html/plugins/mailbox/provisioning/**, public_html/plugins/mail_apps/provisioning/**]
 */
/**
 * The artifact channel and the vocabulary report
 * (specs/agent_machine_posture_and_relay_converge.md §3, §4, §8-R2).
 *
 * It also reads the agent source, which lives outside the repository
 * (AgentDistPublisher::sourcePath()). covers cannot name it; the runner sees that
 * this test reads it (coverage_reads_agent()).
 *
 * Two mechanisms land together here because they answer the same question from
 * two ends: what can this machine actually do, and where does it get the code
 * to do it.
 *
 * WHAT IS WORTH TESTING, and it is not "the endpoint returns bytes":
 *
 *   - Routing asks the NODE. A version number is an inference about a
 *     vocabulary; the 0.8.352 rollout made that inference for nine agents and
 *     collected nine refusals. A primitive absent from a node's reported list
 *     must not be dispatched to it, whatever the version map would allow.
 *   - The version floor holds. Below AgentVocabulary::FLOOR a node is offered
 *     apply_update and nothing else, whatever it reports; an agent that
 *     reports nothing at all is below it.
 *   - What a node reports is normalised before it is believed. It is
 *     attacker-controllable text that decides routing.
 *   - The bundle really is signed, with the key the agent verifies against, and
 *     it is byte-stable when nothing changed. Both matter on a machine nobody
 *     can log into: an unsigned bundle is refused on the node with no way to
 *     see why from here, and a bundle that churns hands every siteless machine
 *     a download per release for no reason.
 *
 * The node-side half — the tar hardening, the signature check, the two-sided
 * manifest verification — is tested in the agent's own suite, where the
 * enforcement lives. Testing it from here would only prove this plane's opinion
 * of it, and this plane is the party the node does not trust.
 *
 * Run: php plugins/server_manager/tests/agent_artifact_channel_test.php
 *
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - the throwaway site is harness_scratch_dir(), removed however the run ends
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/** An unsaved node carrying just the columns routing consults. */
function artifact_test_node($version, $vocabulary) {
	$node = new ManagedNode(NULL);
	$node->set('mgn_name', harness_fixture_name('artifact channel'));
	$node->set('mgn_slug', 'artifact-channel-test');
	// A paired agent: the public key is what has_agent_channel() reads.
	$node->set('mgn_agent_public_key', base64_encode(str_repeat("\x01", 32)));
	$node->set('mgn_agent_version', $version);
	$node->set('mgn_agent_primitives', $vocabulary);
	return $node;
}

// ======================================================================
section('Routing asks the node what it can do, not what version it is');
// ======================================================================

// The failure this exists to prevent, stated as a test: a node running a
// version the map is happy with, whose agent does not actually ship the
// primitive. The map says yes; the node's own list says no; the node wins.
$claims_less = artifact_test_node('9.9.9', 'check_status,list_backups');
check(!JobCommandBuilder::has_primitive($claims_less, 'apply_update'),
	'a primitive absent from the reported vocabulary is not routed to that node',
	'the node reported check_status,list_backups and the plane dispatched apply_update anyway — '
	. 'that is a guaranteed refusal traded for a working transport');

$claims_it = artifact_test_node('9.9.9', 'apply_update,check_status');
check(JobCommandBuilder::has_primitive($claims_it, 'apply_update'),
	'a primitive the node reports IS routed to it',
	'the node said it ships apply_update and the plane declined to use it');

// Below the floor, the only word a node is offered is apply_update, whatever
// it reports: the plane no longer carries the code that spoke to older agents.
$below_reports_more = artifact_test_node('1.42.0', 'apply_update,check_status,host_report');
check(JobCommandBuilder::has_primitive($below_reports_more, 'apply_update'),
	'a node below the floor is still offered apply_update, the way up');
check(!JobCommandBuilder::has_primitive($below_reports_more, 'host_report'),
	'and nothing else, even a word it reports');

check(!JobCommandBuilder::has_primitive($claims_it, 'definitely_not_an_operation'),
	'an operation with no builder is never routed as a primitive',
	'has_primitive() must still require a build_<op>_primitive method');

$unpaired = artifact_test_node('9.9.9', 'apply_update');
$unpaired->set('mgn_agent_public_key', '');
check(!JobCommandBuilder::has_primitive($unpaired, 'apply_update'),
	'a node with no paired agent is never routed a primitive',
	'a reported vocabulary must not stand in for a pairing');

// ======================================================================
section('An agent that never reports is below the floor');
// ======================================================================

// Agents at 1.10.0 and earlier send no vocabulary. They are below the floor,
// so the only job they are offered is apply_update; the per-word version map
// that once answered for them is gone.
check(JobCommandBuilder::has_primitive(artifact_test_node('1.10.0', ''), 'apply_update'),
	'a silent agent is offered apply_update');
check(!JobCommandBuilder::has_primitive(artifact_test_node('1.10.0', ''), 'check_status'),
	'and nothing else');
check(!JobCommandBuilder::has_primitive(artifact_test_node(AgentVocabulary::FLOOR, ''), 'check_status'),
	'a node at the floor that reports nothing is routed nothing but apply_update',
	'every agent at the floor reports its words; an empty list is no evidence of one');
check(!defined('JobCommandBuilder::PRIMITIVE_MIN_AGENT_VERSION'),
	'the per-word version map is deleted: the floor and the reported words decide');

// ======================================================================
section('A reported vocabulary is normalised before it is believed');
// ======================================================================

check(AgentChannelEndpoint::normalised_vocabulary('check_status,apply_update')
		=== AgentChannelEndpoint::normalised_vocabulary('apply_update,check_status'),
	'a re-ordered report is the same vocabulary',
	'ordering must not read as a change, or every poll writes the column again');

check(AgentChannelEndpoint::normalised_vocabulary('a,check_status,,check_status,UPPER,../x,drop table')
		=== 'check_status',
	'names that could not be a primitive are dropped',
	'got: ' . AgentChannelEndpoint::normalised_vocabulary('a,check_status,,check_status,UPPER,../x,drop table'));

$flood = [];
for ($i = 0; $i < AgentChannelEndpoint::MAX_VOCABULARY_NAMES + 50; $i++) {
	$flood[] = 'prim_' . $i;
}
$capped = AgentChannelEndpoint::normalised_vocabulary(implode(',', $flood));
check(count(explode(',', $capped)) <= AgentChannelEndpoint::MAX_VOCABULARY_NAMES,
	'a node cannot stuff the column with an unbounded list',
	'stored ' . count(explode(',', $capped)) . ' names');

check(AgentChannelEndpoint::normalised_vocabulary('') === '',
	'no report normalises to no report',
	'an empty report must stay empty, or the version fallback never runs again');

// ======================================================================
section('A reported recipe list is normalised before it is believed');
// ======================================================================

// name:mode entries, the mode from a closed set, the same discipline as the
// vocabulary: what a node says decides what the node page shows, and a node is
// the likeliest breach.
check(AgentChannelEndpoint::normalised_recipes('fail2ban:report-only') === 'fail2ban:report-only',
	'a well-formed entry is stored as sent');
check(AgentChannelEndpoint::normalised_recipes('agent_supervision:armed,fail2ban:report-only')
		=== AgentChannelEndpoint::normalised_recipes('fail2ban:report-only,agent_supervision:armed'),
	'a re-ordered report is the same list',
	'ordering must not read as a change, or every poll writes the column again');
check(AgentChannelEndpoint::normalised_recipes('fail2ban,fail2ban:,fail2ban:on,fail2ban:ARMED,../x:armed,a:armed,fail2ban:report-only')
		=== 'fail2ban:report-only',
	'an entry without a mode, with a mode outside the closed set, or with a name that could not be a recipe is dropped',
	'got: ' . AgentChannelEndpoint::normalised_recipes('fail2ban,fail2ban:,fail2ban:on,fail2ban:ARMED,../x:armed,a:armed,fail2ban:report-only'));
check(AgentChannelEndpoint::normalised_recipes('fail2ban:armed,fail2ban:report-only') === 'fail2ban:report-only',
	'a recipe named twice collapses to one entry');
check(AgentChannelEndpoint::normalised_recipes('fail2ban:not-applicable') === 'fail2ban:not-applicable',
	'not-applicable is a mode: a container agent reporting a host-scoped recipe it cannot see the subject of',
	'got: ' . AgentChannelEndpoint::normalised_recipes('fail2ban:not-applicable'));
check(AgentChannelEndpoint::normalised_recipes('fail2ban:n/a,fail2ban:notapplicable,fail2ban:NOT-APPLICABLE') === '',
	'and only that spelling');
$flood = [];
for ($i = 0; $i < AgentChannelEndpoint::MAX_VOCABULARY_NAMES + 50; $i++) {
	$flood[] = 'recipe_' . $i . ':armed';
}
$capped = AgentChannelEndpoint::normalised_recipes(implode(',', $flood));
check(count(explode(',', $capped)) <= AgentChannelEndpoint::MAX_VOCABULARY_NAMES,
	'a node cannot stuff the column with an unbounded recipe list',
	'stored ' . count(explode(',', $capped)) . ' entries');
// From agent 1.33.0 an entry may carry what the check last said. A mode says
// whether a recipe acts; only the verdict says whether its subject is right.
check(AgentChannelEndpoint::normalised_recipes('fail2ban:armed:fail') === 'fail2ban:armed:fail',
	'A recipe entry keeps the verdict its check last gave',
	'got: ' . AgentChannelEndpoint::normalised_recipes('fail2ban:armed:fail'));
check(AgentChannelEndpoint::normalised_recipes('fail2ban:report-only:pass,agent_supervision:armed:unknown') === 'agent_supervision:armed:unknown,fail2ban:report-only:pass',
	'Verdicts survive normalisation on every mode that checks, sorted by name',
	'got: ' . AgentChannelEndpoint::normalised_recipes('fail2ban:report-only:pass,agent_supervision:armed:unknown'));
check(AgentChannelEndpoint::normalised_recipes('fail2ban:armed:broken,fail2ban:armed:FAIL,fail2ban:armed:fail:extra,fail2ban:armed:') === '',
	'A verdict outside pass/fail/unknown, a fourth segment, or an empty third segment drops the entry whole',
	'got: ' . AgentChannelEndpoint::normalised_recipes('fail2ban:armed:broken,fail2ban:armed:FAIL,fail2ban:armed:fail:extra,fail2ban:armed:'));
check(AgentChannelEndpoint::normalised_recipes('fail2ban:not-applicable:fail') === 'fail2ban:not-applicable',
	'A not-applicable recipe is never checked, so a verdict on it is dropped and the entry kept',
	'got: ' . AgentChannelEndpoint::normalised_recipes('fail2ban:not-applicable:fail'));
$verdict_node = artifact_test_node('1.33.0', 'check_status,host_converge,host_report');
$verdict_node->set('mgn_agent_recipes', 'fail2ban:armed:fail,other_thing:armed');
check(AgentChannelEndpoint::recipes_of($verdict_node) === ['fail2ban' => 'armed', 'other_thing' => 'armed'],
	'recipes_of reads name => mode whether or not an entry carries a verdict (the case intake keys on it)',
	json_encode(AgentChannelEndpoint::recipes_of($verdict_node)));
check(AgentChannelEndpoint::recipe_verdicts_of($verdict_node) === ['fail2ban' => 'fail'],
	'recipe_verdicts_of reads name => verdict and leaves out a recipe that has not reported one',
	json_encode(AgentChannelEndpoint::recipe_verdicts_of($verdict_node)));
check(AgentChannelEndpoint::recipe_verdicts_of(artifact_test_node('1.32.0', 'check_status')) === [],
	'A node whose agent predates verdicts reads as none');

check(AgentChannelEndpoint::normalised_recipes('') === '',
	'no report normalises to no report');

// What the node page reads back: name => mode, from the stored column.
$with_recipes = artifact_test_node('1.27.0', 'check_status,host_converge,host_report');
$with_recipes->set('mgn_agent_recipes', 'fail2ban:report-only');
check(AgentChannelEndpoint::recipes_of($with_recipes) === ['fail2ban' => 'report-only'],
	'the Host card reads the stored list as name => mode',
	json_encode(AgentChannelEndpoint::recipes_of($with_recipes)));
check(AgentChannelEndpoint::recipes_of(artifact_test_node('1.26.1', 'check_status')) === [],
	'a node whose agent predates recipes reads as none, never as report-only or armed');

// And the column is really there on this plane. The claim handler saves the
// node row on every poll, so a column the data class declares and the database
// lacks is HTTP 500 to every node in the fleet until update_database runs —
// which is the failure this check exists to name (twice on 2026-09-13).
$saved = artifact_test_node('1.27.0', 'check_status,host_converge,host_report');
$saved->set('mgn_slug', 'harnesstest-recipes-' . bin2hex(random_bytes(3)));
$saved->set('mgn_host', '192.0.2.31');
$saved->set('mgn_ssh_user', 'root');
$saved->set('mgn_agent_recipes', 'fail2ban:report-only');
$saved_why = '';
try {
	$saved->save();
	$saved->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $saved->key);
	$saved_why = (string)$saved->get('mgn_agent_recipes') === 'fail2ban:report-only' ? '' : 'read back ' . json_encode($saved->get('mgn_agent_recipes'));
} catch (Throwable $e) {
	$saved_why = get_class($e) . ': ' . $e->getMessage();
}
check($saved_why === '', 'mgn_agent_recipes exists on this plane and round-trips a saved node',
	$saved_why . ' — if the column is missing, run update_database: until it runs, every fleet poll fails with HTTP 500 on it');

// ======================================================================
section('The artifact request is a closed set, and names no path');
// ======================================================================

// The node picks from a compiled-in list of KINDS and, for a binary, an
// architecture matched against a pattern. It never names a file, so nothing it
// sends is resolved as a path on this plane.
// The endpoint's own spec, not a copy of it. A copy can agree with itself while
// disagreeing with the code, which is the one failure a path-safety test must
// not have.
$spec = AgentChannelEndpoint::artifact_request_spec();

check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'agent_binary', 'platform' => 'linux-amd64'], $spec) === null,
	'a well-formed artifact request is accepted');

check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'agent_binary', 'platform' => '../../etc/shadow'], $spec) !== null,
	'a platform that looks like a path is refused',
	'the architecture is matched, never interpolated, and a value that is not an architecture never reaches the manifest lookup');

check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'agent_binary', 'file' => 'joinery-agent-linux-amd64.gz'], $spec) !== null,
	'a request that names a file is refused as an undeclared field',
	'a node that could name a file could name any file; the plane names it from its own manifest');

// A release_file asked for by the hash the node's manifest lists (agent 1.79.0):
// lower-case hex of exactly 64 characters, with or without a version hint.
$sha = str_repeat('ab', 32);
check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'release_file', 'file' => 'public_html/utils/upgrade.php', 'sha256' => $sha, 'version' => '0.8.494'], $spec) === null,
	'a release_file request by hash with a version hint is accepted');
check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'release_file', 'file' => 'public_html/utils/upgrade.php', 'sha256' => $sha], $spec) === null,
	'a release_file request by hash with no version is accepted: the hash is what resolves');
foreach ([strtoupper($sha), substr($sha, 0, 63), $sha . 'a', 'not a hash', '../' . substr($sha, 3)] as $bad) {
	check(AgentChannelEndpoint::validation_error(
			['node_id' => 1, 'kind' => 'release_file', 'file' => 'public_html/utils/upgrade.php', 'sha256' => $bad], $spec) !== null,
		'refused as a sha256: ' . var_export($bad, true));
}

// The one field that names a file, for release_file, is a closed pattern: a
// deployment file under utils/ or includes/, never a path that climbs.
foreach (['public_html/utils/../../config/x.php', '/etc/passwd', 'public_html/utils/upgrade.sh', 'public_html/plugins/x/y.php', '../public_html/utils/upgrade.php'] as $bad) {
	check(AgentChannelEndpoint::validation_error(
			['node_id' => 1, 'kind' => 'release_file', 'version' => '0.8.475', 'file' => $bad], $spec) !== null,
		'a release_file request naming ' . $bad . ' is refused before anything is resolved');
}
check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'release_file', 'version' => '0.8.475', 'file' => 'public_html/utils/upgrade.php'], $spec) === null,
	'and a deployment file is accepted');

$kinds = AgentChannelEndpoint::ARTIFACT_KINDS;
check($kinds === ['agent_manifest', 'agent_binary', 'agent_statement', 'bundle_manifest', 'bundle_body', 'release_manifest', 'release_file', 'release_archive'],
	'the artifact kinds are exactly the eight the agent asks for',
	'the agent and the plane agree by convention here, the way the primitive vocabulary does; '
	. 'a kind on one side and not the other is a request that silently 400s: ' . implode(',', $kinds));
// Where the agent's source is on this box, its compiled-in list is read and
// compared, so the convention is checked rather than trusted.
$agent_remote = @file_get_contents(rtrim(AgentDistPublisher::sourcePath(), '/') . '/remote.go');
if ($agent_remote !== false && preg_match_all('/^\s*artifactKind\w+\s*=\s*"([a-z_]+)"/m', $agent_remote, $m)) {
	$agent_kinds = $m[1];
	$plane_kinds = $kinds;
	sort($agent_kinds);
	sort($plane_kinds);
	check($agent_kinds === $plane_kinds, 'and they are exactly the kinds the agent source on this box names',
		'agent: ' . implode(',', $agent_kinds));
}

// release_manifest is the one kind whose whole purpose is to reach a node that
// can do nothing else. A node in that state names an artifact and a version;
// everything about resolving those to a file happens on this side.
check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'release_manifest', 'owner' => '', 'version' => '0.8.370'], $spec) === null,
	'a release manifest request names an owner and a version');
check(AgentChannelEndpoint::validation_error(
		['node_id' => 1, 'kind' => 'release_manifest', 'path' => '/etc/passwd'], $spec) !== null,
	'a release manifest request that names a path is refused as an undeclared field',
	'the node never names a path here either');

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ReleaseManifestSource.php'));
check(ReleaseManifestSource::valid_owner('../../etc') === false,
	'and a traversal owner is refused before anything is resolved');
check(ReleaseManifestSource::valid_version('../0.8.370') === false,
	'and so is a traversal version');

// ======================================================================
section('The support bundle is signed with the release key and is byte-stable');
// ======================================================================

$site = harness_scratch_dir('agent_artifact_bundle');
$made_ok = true;
foreach (['config', 'public_html'] as $dir) {
	if (!is_dir($site . '/' . $dir) && !mkdir($site . '/' . $dir, 0755, true)) { $made_ok = false; }
}
check($made_ok, 'a throwaway site tree can be staged', $site);

// Copy the declared contents out of the real tree, so the test is about the
// files the bundle actually ships rather than about invented ones.
$real_site = dirname(PathHelper::getIncludePath(''));
$copied = true;
foreach (SupportBundlePublisher::declaredContents() as $rel) {
	$src = rtrim($real_site, '/') . '/' . $rel;
	$dst = $site . '/' . $rel;
	if (!is_dir(dirname($dst))) { mkdir(dirname($dst), 0755, true); }
	if (!file_exists($src)) { $copied = false; continue; }
	// A compiled program in the bundle (the relay sealer, the mail gateway,
	// tens of MB each) is copied here as a stand-in of a few bytes: every
	// check below is about which files ride in the bundle and how it is
	// signed, never what a program holds, and gzipping the real ones on each
	// of the three builds was most of this test's time.
	if (strpos($rel, '/bin/') !== false && filesize($src) > 1048576) {
		if (file_put_contents($dst, "stand-in for {$rel}\n") === false) { $copied = false; }
		continue;
	}
	if (!copy($src, $dst)) { $copied = false; }
}
check($copied, 'every declared bundle file exists in this tree',
	'SupportBundlePublisher declares a file the platform does not ship: '
	. implode(', ', SupportBundlePublisher::declaredContents()));

// A bundled script that sources a helper needs the helper in the bundle too
// (B11: install.sh sourced _site_engine.sh, which the bundle did not carry, and
// on a site container engine host every engine call it made went to Docker).
// The exceptions are helpers the runner sources only for a site, never in the
// --machine mode a bundle runs it in, each guarded by its own presence check.
$site_only = array(
	'maintenance_scripts/install_tools/_plugin_installers_start.sh' => array('_site_state.sh', '_host_restrictions.sh', '_config_secrets.sh'),
);
$bundled_names = array_map('basename', SupportBundlePublisher::declaredContents());
$unbundled = array();
foreach (SupportBundlePublisher::declaredContents() as $rel) {
	if (substr($rel, -3) !== '.sh') { continue; }
	foreach ((array)@file(rtrim($real_site, '/') . '/' . $rel) as $n => $line) {
		if (!preg_match('/^\s*(?:\.|source)\s/', (string)$line) || !preg_match_all('/([A-Za-z0-9_.-]+\.sh)\b/', (string)$line, $m)) { continue; }
		$helper = end($m[1]);
		if (!in_array($helper, $bundled_names, true) && !in_array($helper, $site_only[$rel] ?? array(), true)) {
			$unbundled[] = $rel . ':' . ($n + 1) . ' sources ' . $helper;
		}
	}
}
check($unbundled === array(), 'every helper a bundled script sources is in the bundle', implode('; ', $unbundled));

$first = SupportBundlePublisher::publish($site);
check($first['status'] === 'built', 'the bundle builds', $first['message']);
check(!empty($first['version']), 'the bundle carries a version', $first['message']);

$tarball = $site . '/public_html/agent_dist/' . SupportBundlePublisher::BUNDLE_NAME;
check(file_exists($tarball), 'the bundle tarball is written', $tarball);

$info = SupportBundlePublisher::info($site . '/public_html/agent_dist');
check(is_array($info) && !empty($info['sha256']) && $info['sha256'] === hash_file('sha256', $tarball),
	'the offer record describes the tarball that is actually there',
	'the sha256 an agent uses to skip a redundant download must match the bytes it would be served');

// A publish that changed nothing must leave the bundle alone. Otherwise every
// release hands every siteless machine a download whose only difference is a
// version string.
$second = SupportBundlePublisher::publish($site);
check($second['status'] === 'skipped', 'an unchanged tree rebuilds nothing', $second['message']);
check($second['version'] === $first['version'], 'the version is a fact about the content',
	"{$first['version']} then {$second['version']}");

// And a changed script must produce a different bundle, or a machine would keep
// running the old one for ever.
$changed = $site . '/' . SupportBundlePublisher::declaredContents()[0];
file_put_contents($changed, file_get_contents($changed) . "\n# changed\n");
$third = SupportBundlePublisher::publish($site);
check($third['status'] === 'built' && $third['version'] !== $first['version'],
	'a changed script produces a new bundle version',
	"{$first['version']} then {$third['version']} ({$third['message']})");

// The signature is the whole point: this plane serves the bytes and cannot
// vouch for them, so what makes the tree runnable is a signature the agent
// checks against a key compiled into its own binary.
$extract = $site . '/extracted';
mkdir($extract, 0755, true);
exec(sprintf('tar -xzf %s -C %s 2>&1', escapeshellarg($tarball), escapeshellarg($extract)), $out, $code);
check($code === 0, 'the bundle extracts', implode(' | ', $out));

$manifest_body = @file_get_contents($extract . '/' . TreeManifestPublisher::MANIFEST_NAME);
$signature_b64 = @file_get_contents($extract . '/' . TreeManifestPublisher::SIGNATURE_NAME);
check($manifest_body !== false && $signature_b64 !== false,
	'the bundle carries its own manifest and signature',
	'without both, the agent refuses every script in it rather than running one unverified');

if ($manifest_body !== false && $signature_b64 !== false) {
	$keys = AgentDistPublisher::ensureKeys($site . '/config');
	check(sodium_crypto_sign_verify_detached(
			base64_decode(trim($signature_b64), true), $manifest_body, $keys['public']),
		'the bundle manifest verifies against the release key',
		'a bundle that does not verify is refused on a machine nobody can log into, '
		. 'with the reason visible only in that machine\'s log');

	// Paths are site-root-relative, which is what lets one primitive declare one
	// ScriptPath and have it resolve whether the machine has a site or a bundle.
	$listed = [];
	foreach (explode("\n", $manifest_body) as $line) {
		if (strlen($line) > 66 && $line[64] === ' ') { $listed[] = substr($line, 66); }
	}
	sort($listed);
	$declared = SupportBundlePublisher::declaredContents();
	sort($declared);
	check($listed === $declared,
		'the manifest lists exactly the declared contents, at site-root-relative paths',
		'listed: ' . implode(', ', $listed) . ' / declared: ' . implode(', ', $declared));
}

section('A key rotation builds the bundle again, though no file changed');

// release_key_rotation rehearsal B4: after step 4 every machine has retired the
// old key, so a bundle the old key signed is refused there, files unchanged.
$before = SupportBundlePublisher::publish($site);
check($before['status'] === 'skipped', 'nothing changed: nothing rebuilt', $before['message']);
@unlink($site . '/config/agent_signing_key');
@unlink($site . '/config/agent_signing_key.pub');
$new_keys = AgentDistPublisher::ensureKeys($site . '/config');
$rotated = SupportBundlePublisher::publish($site);
check($rotated['status'] === 'built', 'a new signing key builds the bundle again', $rotated['message']);
check($rotated['version'] === $before['version'], 'the version stays a fact about the content',
	"{$before['version']} then {$rotated['version']}");
$sig_after = base64_decode(SupportBundlePublisher::bundledSignature($tarball), true);
$re = $site . '/re_extracted';
mkdir($re, 0755, true);
exec(sprintf('tar -xzf %s -C %s 2>&1', escapeshellarg($tarball), escapeshellarg($re)));
check($sig_after !== false && sodium_crypto_sign_verify_detached($sig_after,
		(string)@file_get_contents($re . '/' . TreeManifestPublisher::MANIFEST_NAME), $new_keys['public']),
	'the rebuilt bundle is signed by the new key');
$again = SupportBundlePublisher::publish($site);
check($again['status'] === 'skipped', 'and is left alone after that', $again['message']);

exec('rm -rf ' . escapeshellarg($site));

harness_finish();
