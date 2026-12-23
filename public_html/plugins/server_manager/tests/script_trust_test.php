<?php
/** @joinery-test
 * name: script_trust
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Whether a node can still run the scripts it would run as root.
 *
 * The agent verifies every site script against a signed manifest before running
 * it as root. When that verification cannot be done it refuses EVERY script
 * primitive at once — apply_update included, which is what makes the state
 * self-sustaining: the upgrade that would repair the node is refused by the same
 * check that is failing. Getjoinery sat like that for four days while the
 * dashboard showed nothing but a handful of unrelated-looking job failures.
 *
 * Two things are pinned here.
 *
 * FIRST, the classification, which is the part with a security consequence. A
 * manifest that cannot be used and a file that does not match its signed hash
 * both produce a refusal, and they are opposite problems. The first is repaired
 * by delivering a correct manifest. The second means the file on disk is not the
 * file that was published — the exact event the check exists to catch — and
 * delivering a manifest would paper over it. Anything that ever automates
 * recovery reads this classification to decide, so a wrong answer here is not a
 * cosmetic bug.
 *
 * SECOND, the bookkeeping: the state is stamped as the refusal arrives, its
 * first-seen time survives the nightly re-refusals that follow, and it clears
 * only on the node's own evidence — a job type that once refused here on trust
 * grounds completing now. It must never clear on a primitive that proves
 * nothing, and the plane must never hold its own list of which primitives are
 * script-backed.
 *
 * Run: php plugins/server_manager/tests/script_trust_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeMonitorHealth.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));

function st_node(array $fields = array()) {
	$node = new ManagedNode(NULL);
	$suffix = bin2hex(random_bytes(3));
	$node->set('mgn_name', harness_fixture_name('ST ' . $suffix));
	$node->set('mgn_slug', 'harnessst-' . $suffix);
	$node->set('mgn_host', '192.0.2.30');
	$node->set('mgn_ssh_user', 'root');
	foreach ($fields as $k => $v) { $node->set($k, $v); }
	$node->save();
	$node->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
	return $node;
}

function st_job($node, $type, $outcome, $message) {
	$job = new ManagementJob(NULL);
	$job->set('mjb_mgn_managed_node_id', $node->key);
	$job->set('mjb_job_type', $type);
	$job->set('mjb_status', $outcome === 'completed' ? 'completed' : 'failed');
	$job->set('mjb_agent_outcome', $outcome);
	$job->set('mjb_commands', array());
	$job->set('mjb_error_message', $message);
	$job->save();
	$job->load();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	return $job;
}

// The wordings the agent actually produces, copied from its source rather than
// paraphrased — this classification is a coupling to those strings and a test
// written from memory would not notice them changing.
$MANIFEST_BAD_KEY = 'Refused by the node: primitive "apply_update" refused: no script from this release '
	. 'can be verified before running as root: tree manifest signature does not verify against the '
	. 'compiled-in release key';
$MANIFEST_NONE = 'Refused by the node: primitive "backup_run" refused: this release carries no signed '
	. 'per-file tree manifest, so no script can be verified before running as root';
// An agent built by hand without the release key (agent 1.82.0).
$MANIFEST_NO_KEY = 'Refused by the node: primitive "host_report" refused: this agent build has no release key, '
	. 'so no script can be verified before running as root; rebuild the agent with the release key';
$FILE_MODIFIED = 'Refused by the node: primitive "apply_update" refused: file does not match its '
	. 'signed hash — it has been modified since release: public_html/utils/upgrade.php';
$FILE_UNLISTED = 'Refused by the node: primitive "backup_run" refused: file is not in the signed '
	. 'release manifest: public_html/utils/stranger.php';

// ---------------------------------------------------------------------------
section('Telling an unusable manifest from a file that does not match one');

check(NodeMonitorHealth::classify_script_trust($MANIFEST_BAD_KEY) === 'untrusted_manifest',
	'a manifest signed by the wrong key is a manifest problem');
check(NodeMonitorHealth::classify_script_trust($MANIFEST_NONE) === 'untrusted_manifest',
	'no manifest at all is a manifest problem');
check(NodeMonitorHealth::classify_script_trust($MANIFEST_NO_KEY) === 'untrusted_manifest',
	'an agent with no release key cannot verify anything either');
check(NodeMonitorHealth::agent_lacks_release_key($MANIFEST_NO_KEY),
	'and is told apart as the agent build, not the release');
check(!NodeMonitorHealth::agent_lacks_release_key($MANIFEST_NONE) && !NodeMonitorHealth::agent_lacks_release_key($MANIFEST_BAD_KEY),
	'a manifest problem is not read as a missing build key');

// The distinction that matters. These must NEVER read as a manifest problem:
// the remedy for a manifest problem is to deliver a manifest, and doing that
// here would overwrite the evidence that a root-run file was modified.
check(NodeMonitorHealth::classify_script_trust($FILE_MODIFIED) === 'untrusted_file',
	'a file that does not match its signed hash is a FILE problem, not a manifest one');
check(NodeMonitorHealth::classify_script_trust($FILE_UNLISTED) === 'untrusted_file',
	'a file missing from the manifest is a FILE problem, not a manifest one');

// Everything else is somebody else's refusal and must not colour a node red.
check(NodeMonitorHealth::classify_script_trust('') === null,
	'an empty reason is not a trust event');
check(NodeMonitorHealth::classify_script_trust(
	'Refused by the node: primitive "managed_domain_prepare" is not carried by this agent') === null,
	'a node declining a primitive it does not carry is not a trust event');
// A machine with no site runs scripts from the support bundle, which carries
// the host installers and nothing that reads a site. A site primitive sent
// there is refused as a posture, in the agent's own words, and those words
// must never colour the host as a tampered file (docker-prod, 2026-09-15).
check(NodeMonitorHealth::classify_script_trust(
	'Refused by the node: primitive "recovery_key_report" cannot run here: this machine has no site, '
	. 'and its support bundle does not carry maintenance_scripts/sysadmin_tools/set_recovery_key.php') === null,
	'a siteless machine refusing a script its bundle does not carry is not a trust event');
// One plugin with no manifest — or not installed, worded the same — leaves
// core and every other artifact verifying. It is the asking job's failure, not
// a node that refuses every script (Joinerydemo, 2026-11-18).
$PLUGIN_NONE = 'Refused by the node: primitive "managed_domain_prepare" refused: no script from '
	. 'public_html/plugins/mailbox can be verified before running as root: it ships no signed release manifest';
check(NodeMonitorHealth::classify_script_trust($PLUGIN_NONE) === null,
	'a plugin with no manifest of its own is not the node being unable to verify its scripts');
check(NodeMonitorHealth::unverifiable_artifact($PLUGIN_NONE) === 'public_html/plugins/mailbox',
	'and the plugin is named');
check(NodeMonitorHealth::classify_script_trust(str_replace('it ships no signed release manifest', 'it is not installed on this node', $PLUGIN_NONE)) === null,
	'nor is a plugin the node does not have (the agent says so in its own words)');
check(NodeMonitorHealth::unverifiable_artifact($MANIFEST_BAD_KEY) === '' && NodeMonitorHealth::unverifiable_artifact($MANIFEST_NONE) === '',
	'the core release is never read as one plugin');
check(NodeMonitorHealth::classify_script_trust('Refused by the node: primitive "managed_domain_prepare" refused: '
	. 'file does not match its signed hash — it has been modified since release: public_html/plugins/mailbox/utils/managed_domain_prepare.php') === 'untrusted_file',
	'a modified plugin file is still a file problem');
check(NodeMonitorHealth::classify_script_trust(
	'Refused by the node: policy forbids destructive operations on this machine') === null,
	'a policy refusal is not a trust event');

// ---------------------------------------------------------------------------
section('Recording the state as the refusal arrives');

$node = st_node();
check((string)$node->get('mgn_script_trust') === '', 'a new node carries no trust state');

$job = st_job($node, 'apply_update', 'refused', $MANIFEST_BAD_KEY);
NodeMonitorHealth::note_script_trust($node, $job);
$node->load();
check($node->get('mgn_script_trust') === 'untrusted_manifest',
	'a trust refusal marks the node', var_export($node->get('mgn_script_trust'), true));
check(!empty($node->get('mgn_script_trust_since')), 'and stamps when it was first seen');
check($node->get('mgn_script_trust_reason') === $MANIFEST_BAD_KEY,
	'and keeps the reason the node gave, verbatim');
check($node->get('mgn_script_trust_job_type') === 'apply_update',
	'and remembers which job type refused');

$first_seen = $node->get('mgn_script_trust_since');

// The nightly backup refuses too, night after night. How long a node has been
// unmanageable is the number that makes it urgent; re-stamping it would report
// a four-day-old problem as new every morning.
$job2 = st_job($node, 'backup_run', 'refused', $MANIFEST_NONE);
NodeMonitorHealth::note_script_trust($node, $job2);
$node->load();
check($node->get('mgn_script_trust_since') === $first_seen,
	'a later refusal of the same kind does not reset how long it has been true');

// ---------------------------------------------------------------------------
section('Refusals that say nothing about trust leave the state alone');

$clean = st_node();
$other = st_job($clean, 'check_status', 'refused',
	'Refused by the node: primitive "check_status" is not carried by this agent');
NodeMonitorHealth::note_script_trust($clean, $other);
$clean->load();
check((string)$clean->get('mgn_script_trust') === '',
	'an unrelated refusal does not mark a node untrusted');

// ---------------------------------------------------------------------------
section('Clearing on the node own evidence');

// A primitive that needs no script proves nothing about script verification.
// Clearing on it would report a still-broken node as healthy.
$probe = st_job($node, 'ssl_probe', 'completed', '');
NodeMonitorHealth::note_script_trust($node, $probe);
$node->load();
check($node->get('mgn_script_trust') === 'untrusted_manifest',
	'a completed primitive that never runs a script does not clear the state');

// A job type that HAS refused here on trust grounds, now completing, is the
// node saying it can verify scripts again. That evidence needs no plane-side
// list of which primitives are script-backed.
$fixed = st_job($node, 'apply_update', 'completed', '');
NodeMonitorHealth::note_script_trust($node, $fixed);
$node->load();
check($node->get('mgn_script_trust') === 'ok',
	'a job type that once refused on trust grounds, completing, clears the state',
	var_export($node->get('mgn_script_trust'), true));
check(empty($node->get('mgn_script_trust_since')), 'and the first-seen stamp is released');
check((string)$node->get('mgn_script_trust_reason') === '', 'and the stale reason is dropped');

// ---------------------------------------------------------------------------
section('What a node volunteers on its poll');

// The case a refusal cannot reach: a node that is refusing but has no job
// dispatched to it. It polls every cycle, so the poll is the one moment it can
// say so for itself.
$quiet = st_node();
NodeMonitorHealth::note_reported_script_trust($quiet, 'untrusted_manifest');
$quiet->save();
$quiet->load();
check($quiet->get('mgn_script_trust') === 'untrusted_manifest',
	'a node that reports it cannot verify scripts is marked without any job at all');
check(!empty($quiet->get('mgn_script_trust_since')), 'and its first-seen is stamped');
check(stripos((string)$quiet->get('mgn_script_trust_reason'), 'on its poll') !== false,
	'and the reason says the node volunteered it', $quiet->get('mgn_script_trust_reason'));

// The node's own account outranks a stale refusal, in both directions — that is
// what lets it recover without being sent a job of the right type first.
$recovered = st_node();
NodeMonitorHealth::note_script_trust($recovered, st_job($recovered, 'apply_update', 'refused', $MANIFEST_BAD_KEY));
$recovered->load();
check($recovered->get('mgn_script_trust') === 'untrusted_manifest', 'marked from a refusal first');
NodeMonitorHealth::note_reported_script_trust($recovered, 'ok');
$recovered->save();
$recovered->load();
check($recovered->get('mgn_script_trust') === 'ok',
	'a node reporting ok clears a state set by an earlier refusal');
check(empty($recovered->get('mgn_script_trust_since')), 'and releases the first-seen stamp');

// The poll answers for the manifest, never for a file. A node whose manifest is
// fine but whose script was modified reports "ok" on every poll while refusing
// that script on every run, so "ok" must leave a file mismatch standing.
$modified = st_node();
NodeMonitorHealth::note_script_trust($modified, st_job($modified, 'apply_update', 'refused', $FILE_MODIFIED));
$modified->load();
check($modified->get('mgn_script_trust') === 'untrusted_file', 'marked untrusted_file from a refusal first');
$since = (string)$modified->get('mgn_script_trust_since');
NodeMonitorHealth::note_reported_script_trust($modified, 'ok');
$modified->save();
$modified->load();
check($modified->get('mgn_script_trust') === 'untrusted_file',
	'a poll reporting ok does not clear a file that does not match its release');
check((string)$modified->get('mgn_script_trust_since') === $since, 'and keeps its first-seen stamp');

// A reason already recorded from a refusal is the more useful of the two and is
// kept rather than replaced by the generic poll wording.
$keeps = st_node();
NodeMonitorHealth::note_script_trust($keeps, st_job($keeps, 'backup_run', 'refused', $MANIFEST_NONE));
$keeps->load();
NodeMonitorHealth::note_reported_script_trust($keeps, 'untrusted_manifest');
$keeps->save();
$keeps->load();
check($keeps->get('mgn_script_trust_reason') === $MANIFEST_NONE,
	'a reason from a refusal survives a later poll that says the same thing');

// A node that looked at its own deployment files (agent 1.71.0) names the ones
// that differ, and says so again with an empty list once they are put back.
$files = st_node();
$names = array('public_html/utils/upgrade.php', 'public_html/includes/DeploymentHelper.php');
NodeMonitorHealth::note_reported_script_trust($files, 'untrusted_file', $names);
$files->save();
$files->load();
$files->set('mgn_agent_recipes', 'release_files:armed:fail');
$put_back = NodeMonitorHealth::script_trust_health($files);
$files->set('mgn_agent_recipes', 'release_files:not-applicable');
$from_source = NodeMonitorHealth::script_trust_health($files);
check(strpos(json_encode($put_back), 'Put them all back') !== false && strpos(json_encode($from_source), 'Put them all back') === false
	&& strpos(json_encode($from_source), 'runs from source code') !== false,
	'a site that runs from source code is not promised a repair its agent leaves out', json_encode($from_source));
check($files->get('mgn_script_trust') === 'untrusted_file' && NodeMonitorHealth::script_trust_files($files) === $names,
	'a reported untrusted_file keeps the names of the differing files');
check(strpos((string)$files->get('mgn_script_trust_reason'), 'public_html/utils/upgrade.php') !== false,
	'and its reason names them');
NodeMonitorHealth::note_reported_script_trust($files, 'ok');
$files->save();
$files->load();
check($files->get('mgn_script_trust') === 'untrusted_file',
	'an ok with no file list (an older agent) still leaves the file state standing');
NodeMonitorHealth::note_reported_script_trust($files, 'ok', array());
$files->save();
$files->load();
check($files->get('mgn_script_trust') === 'ok' && NodeMonitorHealth::script_trust_files($files) === array(),
	'an ok with an empty list - the node checked and every file matches - clears it, names and all');

// Anything that is not one of the three answers is not an answer. An older
// agent sends nothing at all, and nothing must never read as healthy.
$untouched = st_node();
NodeMonitorHealth::note_reported_script_trust($untouched, 'healthy');
NodeMonitorHealth::note_reported_script_trust($untouched, '');
NodeMonitorHealth::note_reported_script_trust($untouched, 'ok; DROP TABLE');
$untouched->save();
$untouched->load();
check((string)$untouched->get('mgn_script_trust') === '',
	'an answer outside the closed set moves nothing');

// ---------------------------------------------------------------------------
section('This site\'s own change, not yet published');

// The site that signs releases runs from the tree it signs, and its live
// manifest is rewritten only when it publishes. A script committed or edited in
// between fails its hash until then. That is not tampering, and the evidence for
// it is checked: this plane's own node, a git checkout that re-signs its own
// tree, and a file identical to its last commit or one this process (the web
// server, in production) can neither write nor replace. Anything else keeps the
// alarm.
$MODIFIED_PREFIX = 'Refused by the node: primitive "host_report" refused: file does not match its signed hash — it has been modified since release: ';
$UNLISTED_PREFIX = 'Refused by the node: primitive "x" refused: file is not in the signed release manifest: ';

check(NodeMonitorHealth::refused_path($MODIFIED_PREFIX . 'maintenance_scripts/a.sh') === 'maintenance_scripts/a.sh',
	'the refused path is read from a modified-file refusal');
check(NodeMonitorHealth::refused_path($UNLISTED_PREFIX . 'public_html/utils/b.php') === 'public_html/utils/b.php',
	'and from an unlisted-file refusal');
check(NodeMonitorHealth::refused_path($MODIFIED_PREFIX . '../etc/passwd') === '',
	'a path climbing out of the tree is never handed to git');
check(NodeMonitorHealth::refused_path($MODIFIED_PREFIX . '/etc/passwd') === '',
	'nor an absolute one');
check(NodeMonitorHealth::refused_path($MANIFEST_BAD_KEY) === '',
	'a manifest refusal names no file');

$repo = sys_get_temp_dir() . '/st_repo_' . bin2hex(random_bytes(4));
mkdir($repo . '/scripts', 0755, true);
file_put_contents($repo . '/scripts/committed.sh', "echo one\n");
file_put_contents($repo . '/scripts/edited.sh', "echo two\n");
$git = 'git -C ' . escapeshellarg($repo);
exec($git . ' init -q && ' . $git . ' add scripts && ' . $git
	. ' -c user.email=t@example.test -c user.name=t commit -qm init 2>&1', $git_out, $git_rc);
file_put_contents($repo . '/scripts/edited.sh', "echo changed\n");
file_put_contents($repo . '/scripts/untracked.sh', "echo three\n");
check($git_rc === 0, 'a scratch checkout is made', implode(' ', $git_out));

check(NodeMonitorHealth::matches_last_commit($repo, 'scripts/committed.sh'),
	'a file identical to its last commit matches');
check(!NodeMonitorHealth::matches_last_commit($repo, 'scripts/edited.sh'),
	'an edit not committed does not');
check(!NodeMonitorHealth::matches_last_commit($repo, 'scripts/untracked.sh'),
	'nor does a file git does not track');
check(!NodeMonitorHealth::matches_last_commit($repo, 'scripts/absent.sh'),
	'nor one that is not there');

// is_self() is the only thing read off the node; a stand-in avoids pointing a
// real row at this site's own URL, which self_node() would then find.
$self = new class { public function is_self() { return true; } };
$stranger = st_node();
check(TreeManifestPublisher::signsItsOwnTree($repo),
	'this dev box builds the agent, so a site here re-signs its own tree');
check(NodeMonitorHealth::changed_here_after_publish($self, $MODIFIED_PREFIX . 'scripts/committed.sh', $repo),
	'this plane\'s own committed file is its unpublished commit');
check(NodeMonitorHealth::changed_here_after_publish($self, $UNLISTED_PREFIX . 'scripts/committed.sh', $repo),
	'and so is a committed file too new to be listed');
check(!NodeMonitorHealth::changed_here_after_publish($self, $MODIFIED_PREFIX . 'scripts/edited.sh', $repo),
	'an uncommitted edit this process could have made keeps the alarm');

// An edit in progress: the file and every folder up to the site root are out
// of this process's reach, so an account on the machine made it, not the site.
// Root reaches everything, so as root the same files keep the alarm.
$as_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
chmod($repo . '/scripts/edited.sh', 0444);
chmod($repo . '/scripts/untracked.sh', 0444);
chmod($repo . '/scripts', 0555);
chmod($repo, 0555);
check(NodeMonitorHealth::beyond_this_process($repo, 'scripts/edited.sh') === !$as_root,
	$as_root ? 'root can write anything, so nothing is beyond it' : 'a file and folders this process cannot write are beyond it');
check(NodeMonitorHealth::changed_here_after_publish($self, $MODIFIED_PREFIX . 'scripts/edited.sh', $repo) === !$as_root,
	$as_root ? 'so as root an uncommitted edit keeps the alarm' : 'so an uncommitted edit there is this site\'s own change');
check(NodeMonitorHealth::changed_here_after_publish($self, $UNLISTED_PREFIX . 'scripts/untracked.sh', $repo) === !$as_root,
	$as_root ? 'and so does a new file' : 'and so is a new file git does not track yet');
check(!NodeMonitorHealth::changed_here_after_publish($stranger, $MODIFIED_PREFIX . 'scripts/edited.sh', $repo),
	'another node never gets this reading');
chmod($repo, 0755);
check(!NodeMonitorHealth::beyond_this_process($repo, 'scripts/edited.sh'),
	'a writable folder anywhere up to the site root lets the file be replaced, so it is not beyond reach');
chmod($repo, 0555);
chmod($repo . '/scripts/edited.sh', 0644);
check(!NodeMonitorHealth::beyond_this_process($repo, 'scripts/edited.sh'),
	'nor is a file this process can write');
chmod($repo . '/scripts/edited.sh', 0444);
chmod($repo, 0755);
symlink('/etc/hostname', $repo . '/scripts_link');
chmod($repo, 0555);
check(!NodeMonitorHealth::beyond_this_process($repo, 'scripts_link'),
	'a path that resolves outside the site is never beyond reach');
check(!NodeMonitorHealth::beyond_this_process($repo, 'scripts/absent.sh'),
	'nor is one that is not there');
chmod($repo, 0755);
chmod($repo . '/scripts', 0755);
rename($repo . '/.git', $repo . '/.git_away');
check(!NodeMonitorHealth::changed_here_after_publish($self, $MODIFIED_PREFIX . 'scripts/committed.sh', $repo),
	'a site that is not a git checkout keeps the alarm');
rename($repo . '/.git_away', $repo . '/.git');
check(!NodeMonitorHealth::changed_here_after_publish($stranger, $MODIFIED_PREFIX . 'scripts/committed.sh', $repo),
	'another node never gets this reading, whatever this checkout holds');

// The poll's own file list gets the same reading. A stand-in for this plane's
// own record, loaded from a fixture row so it reads like any node; it is never
// saved, so no real row points at this site's URL.
$self_row = st_node();
$own = function () use ($self_row) {
	return new class($self_row->key, TRUE) extends ManagedNode { public function is_self(): bool { return true; } };
};
$mine = $own();
NodeMonitorHealth::note_reported_script_trust($mine, 'untrusted_file', array('scripts/committed.sh'), $repo);
check($mine->get('mgn_script_trust') === 'unpublished_file',
	'a deployment file the poll names, committed here after the publish, is this site\'s own change',
	var_export($mine->get('mgn_script_trust'), true));
check((new IncidentSourceUnmanageable())->evaluate($mine) === null, 'and raises no incident');
$mine = $own();
NodeMonitorHealth::note_reported_script_trust($mine, 'untrusted_file', array('scripts/committed.sh', 'scripts/edited.sh'), $repo);
check($mine->get('mgn_script_trust') === 'untrusted_file',
	'one named file this process could have changed keeps the alarm for the lot');
NodeMonitorHealth::note_reported_script_trust($stranger, 'untrusted_file', array('scripts/committed.sh'), $repo);
check($stranger->get('mgn_script_trust') === 'untrusted_file', 'another node\'s list never gets this reading');
$mine = $own();

// The worse finding wins, whichever arrived first: this site's own change
// does not soften a refusal of a file it cannot account for, nor the reverse.
$mine->set('mgn_script_trust', 'untrusted_file');
$mine->set('mgn_script_trust_reason', $MODIFIED_PREFIX . 'scripts/edited.sh');
$mine->set('mgn_script_trust_job_type', 'host_report');
NodeMonitorHealth::note_reported_script_trust($mine, 'untrusted_file', array('scripts/committed.sh'), $repo);
check($mine->get('mgn_script_trust') === 'untrusted_file',
	'an unpublished deployment file leaves a refusal of an unaccounted-for script standing');
$mine = $own();
$mine->set('mgn_script_trust', 'unpublished_file');
$mine->set('mgn_script_trust_reason', $MODIFIED_PREFIX . 'scripts/committed.sh');
$mine->set('mgn_script_trust_job_type', 'host_report');
NodeMonitorHealth::note_reported_script_trust($mine, 'untrusted_file', array('scripts/edited.sh'), $repo);
check($mine->get('mgn_script_trust') === 'untrusted_file',
	'and a refusal of this site\'s own change does not soften a deployment file it cannot account for');
$mine = $own();
$mine->set('mgn_script_trust', 'unpublished_file');
$mine->set('mgn_script_trust_reason', $MODIFIED_PREFIX . 'scripts/committed.sh');
$mine->set('mgn_script_trust_job_type', 'host_report');
NodeMonitorHealth::note_reported_script_trust($mine, 'untrusted_file', array('scripts/committed.sh'), $repo);
check($mine->get('mgn_script_trust') === 'unpublished_file',
	'both findings this site\'s own change: still not an alarm');

// A site that ships an agent built with another site's key cannot re-sign its
// own tree; a publish would not clear the refusal, so it stays an alarm.
mkdir($repo . '/public_html/agent_dist', 0755, true);
file_put_contents($repo . '/public_html/agent_dist/manifest.json', json_encode(['signing_public_key' => 'c29tZW9uZSBlbHNl']));
check(!TreeManifestPublisher::signsItsOwnTree($repo), 'a site shipping another key does not sign its own tree');
check(!NodeMonitorHealth::changed_here_after_publish($self, $MODIFIED_PREFIX . 'scripts/committed.sh', $repo),
	'so its committed file keeps the alarm');
exec('rm -rf -- ' . escapeshellarg($repo));

// Recorded, shown and cleared as its own state.
$pub = st_node();
st_job($pub, 'host_report', 'refused', $MODIFIED_PREFIX . 'scripts/committed.sh');
$pub->set('mgn_script_trust', 'unpublished_file');
$pub->set('mgn_script_trust_since', gmdate('Y-m-d H:i:s'));
$pub->set('mgn_script_trust_reason', $MODIFIED_PREFIX . 'scripts/committed.sh');
$pub->set('mgn_script_trust_job_type', 'host_report');
$pub->save();
$pub->load();
$health = NodeMonitorHealth::script_trust_health($pub);
check($health['is_problem'] === false, 'an unpublished commit is not a problem');
check(stripos($health['label'], 'changed here after the last publish') !== false,
	'and says what it is', $health['label']);
check((new IncidentSourceUnmanageable())->evaluate($pub) === null, 'it raises no incident');
check(stripos((new IncidentSourceUnmanageable())->cleared_text($pub), 'next publish') !== false,
	'an open incident closes saying the next publish re-signs it');
NodeMonitorHealth::note_script_trust($pub, st_job($pub, 'host_report', 'completed', ''));
$pub->load();
check($pub->get('mgn_script_trust') === 'ok', 'the job type completing after the publish clears it');

// ---------------------------------------------------------------------------
section('A refusal and the poll\'s file report each clear only themselves');

// The poll looks at the five deployment files and nothing else. Its "none
// differ" says nothing about a script outside them, so a refusal of one stands
// until its own job type completes.
$other = st_node();
$OTHER_SCRIPT = 'Refused by the node: primitive "host_report" refused: file does not match its signed hash '
	. '— it has been modified since release: maintenance_scripts/sysadmin_tools/host_report.sh';
NodeMonitorHealth::note_script_trust($other, st_job($other, 'host_report', 'refused', $OTHER_SCRIPT));
$other->load();
$since = (string)$other->get('mgn_script_trust_since');
NodeMonitorHealth::note_reported_script_trust($other, 'ok', array());
$other->save();
$other->load();
check($other->get('mgn_script_trust') === 'untrusted_file',
	'the poll finding every deployment file intact leaves a refusal of another script standing');
check((string)$other->get('mgn_script_trust_since') === $since, 'and its first-seen stamp');
NodeMonitorHealth::note_script_trust($other, st_job($other, 'host_report', 'completed', ''));
$other->load();
check($other->get('mgn_script_trust') === 'ok', 'until the job type that refused completes');

// A refusal of one of the deployment files is the poll's to answer for.
$deployed = st_node();
NodeMonitorHealth::note_script_trust($deployed, st_job($deployed, 'apply_update', 'refused', $FILE_MODIFIED));
$deployed->load();
NodeMonitorHealth::note_reported_script_trust($deployed, 'ok', array());
$deployed->save();
$deployed->load();
check($deployed->get('mgn_script_trust') === 'ok',
	'the poll finding a refused deployment file intact again clears the refusal');

// And the reverse: a job completing vouches for the script it ran, not for
// deployment files the poll still finds differing.
$listed = st_node();
NodeMonitorHealth::note_script_trust($listed, st_job($listed, 'host_report', 'refused', $OTHER_SCRIPT));
$listed->load();
NodeMonitorHealth::note_reported_script_trust($listed, 'untrusted_file', array('public_html/utils/upgrade.php'));
$listed->save();
$listed->load();
$since = (string)$listed->get('mgn_script_trust_since');
NodeMonitorHealth::note_script_trust($listed, st_job($listed, 'host_report', 'completed', ''));
$listed->load();
check($listed->get('mgn_script_trust') === 'untrusted_file' && NodeMonitorHealth::script_trust_files($listed) === array('public_html/utils/upgrade.php'),
	'a completed job leaves the deployment files the poll still names standing');
check((string)$listed->get('mgn_script_trust_since') === $since, 'with their first-seen stamp, so the incident does not reopen');
check((string)$listed->get('mgn_script_trust_job_type') === '', 'while the refusal itself is released');
NodeMonitorHealth::note_reported_script_trust($listed, 'ok', array());
$listed->save();
$listed->load();
check($listed->get('mgn_script_trust') === 'ok', 'until the poll finds them intact');

// A script job that ran proves the manifest usable, whichever finding said otherwise.
$manifest = st_node();
NodeMonitorHealth::note_script_trust($manifest, st_job($manifest, 'backup_run', 'refused', $MANIFEST_NONE));
$manifest->load();
NodeMonitorHealth::note_script_trust($manifest, st_job($manifest, 'backup_run', 'completed', ''));
$manifest->load();
check($manifest->get('mgn_script_trust') === 'ok', 'a completed job clears a manifest refusal');

// ---------------------------------------------------------------------------
section('What the operator is told');

$bad = st_node();
NodeMonitorHealth::note_script_trust($bad, st_job($bad, 'apply_update', 'refused', $MANIFEST_BAD_KEY));
$bad->load();
$health = NodeMonitorHealth::script_trust_health($bad);
check($health['is_problem'] === true, 'an untrusted node is a problem');
check(stripos($health['label'], 'no longer be managed') !== false,
	'and the headline says the node cannot be managed, not that a job failed', $health['label']);
check(stripos($health['detail'], 'refused by the same check') !== false,
	'and says why it cannot repair itself');

$tampered = st_node();
NodeMonitorHealth::note_script_trust($tampered, st_job($tampered, 'apply_update', 'refused', $FILE_MODIFIED));
$tampered->load();
$health = NodeMonitorHealth::script_trust_health($tampered);
check(stripos($health['detail'], 're-delivering a manifest') !== false,
	'a modified file is reported as NOT fixed by re-delivering a manifest', $health['detail']);

// detail is escaped whole by every page that shows it, so it must be plain text — a health
// line that smuggles markup either renders as literal tags or, worse, does not.
foreach ([$MANIFEST_BAD_KEY, $FILE_MODIFIED] as $i => $msg) {
	$n = st_node();
	NodeMonitorHealth::note_script_trust($n, st_job($n, 'apply_update', 'refused', $msg));
	$n->load();
	$d = NodeMonitorHealth::script_trust_health($n);
	check(strip_tags($d['detail']) === $d['detail'], 'health detail ' . $i . ' carries no markup');
	check(strip_tags($d['label']) === $d['label'], 'health label ' . $i . ' carries no markup');
}

// A node in the clear is not listed.
$ok = st_node();
$health = NodeMonitorHealth::script_trust_health($ok);
check($health['is_problem'] === false, 'a node with no trust state is not a problem');

$source = new IncidentSourceUnmanageable();
$raised = $source->evaluate($bad);
check($raised !== null && $raised['severity'] === IncidentRecord::SEVERITY_CRITICAL,
	'an untrusted node raises a critical incident', json_encode($raised));
check($raised !== null && $raised['detail']['What it means'] === NodeMonitorHealth::script_trust_health($bad)['detail'],
	'carrying the same words the node page shows');
check($source->evaluate($ok) === null, 'a healthy node does not');

// An agent built without the release key is told as that: the release is fine,
// and the remedy is a released agent, not a manifest or an upgrade.
$nokey = st_node();
NodeMonitorHealth::note_script_trust($nokey, st_job($nokey, 'host_report', 'refused', $MANIFEST_NO_KEY));
$nokey->load();
$health = NodeMonitorHealth::script_trust_health($nokey);
check($health['is_problem'] === true && stripos($health['label'], 'without the release key') !== false,
	'an agent with no release key is named as that', $health['label']);
check(stripos($health['detail'], 'install a released agent') !== false
	&& stripos($health['detail'], 'refused by the same check') === false,
	'and is told to install a released agent, not that the node cannot repair itself', $health['detail']);
$raised = $source->evaluate($nokey);
check($raised !== null && stripos($raised['title'], 'without the release key') !== false,
	'and its incident is titled the same way', json_encode($raised));
check($source->evaluate($node) === null, 'and neither does one that has recovered');

harness_finish();
