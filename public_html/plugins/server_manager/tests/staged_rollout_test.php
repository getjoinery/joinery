<?php
/** @joinery-test
 * name: staged_rollout
 * tier: db
 * env: dev-only
 * needs: []
 */

/**
 * staged_rollout (specs/agent_recipes_and_vocabulary.md): one node at a
 * time, moving on only when the node's structured apply result says the job
 * completed, the deploy tier passed, the release's version is reported and
 * nothing rolled back; halting at the first miss and naming the node and why;
 * stoppable between nodes; and refusing, up front, a node that cannot take an
 * apply at all. And "Deploy to all managed nodes": a completed publish that
 * asked for it starts one rollout over every eligible node, in two stages (the
 * nodes marked Test releases here first, then the rest at once, one per
 * machine, management nodes last), and writes what became of it onto the
 * publish job.
 *
 * @version 1.7 - the box's own scheduled-task passes are held off while the fixtures exist
 * @version 1.6 - stages: a stage's nodes at once, one per machine; the next stage only when all passed; a miss halts
 *                once the applies under way are judged; deploy to all managed nodes tests on the marked nodes first
 * @version 1.5 - the page_probe gate: the pages parsed, the verdict's rules, and a rollout that checks pages before and after
 * @version 1.4 - a node past the rollout's release passes the gate; one short of it, or reporting none, halts
 * @version 1.3 - the readiness check (upgrade_preflight) before a node's apply: passes, fails by name, is skipped for an agent without it
 * @version 1.2 - a node refusing a modified upgrade script halts with its own reason
 * @version 1.1 - deploy to all managed nodes
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

// The box's cron advances site copies and rollouts in this database every
// minute, and treated this suite's fixture copy as real: it advanced the copy,
// which lifted the hold the suite was about to assert.
harness_hold_task_passes();

/** A stand-in finished job: only what the gate reads. */
class SrlJob {
	private $f;
	public function __construct(array $f) { $this->f = $f; }
	public function get($k) { return $this->f[$k] ?? null; }
}

function srl_apply(array $over = array()) {
	return array_replace_recursive(array(
		'version_before' => '0.8.410', 'version_after' => '0.8.411', 'self_updated' => false, 'outcome' => 'completed',
		'migrations' => array(), 'schema_changes' => array(), 'plugins' => array(),
		'deploy_tier' => array('verdict' => 'passed', 'failed_tests' => array()),
		'rolled_back' => array('rolled_back' => false, 'step' => null, 'schema_ahead_of_code' => false),
		'duration_seconds' => 80,
	), $over);
}
function srl_job($status, $apply, $error = '') {
	return new SrlJob(array('mjb_status' => $status, 'mjb_error_message' => $error,
		'mjb_result' => json_encode(array('probed' => true, 'apply' => $apply))));
}

// ---------------------------------------------------------------------------
section('A node set to upgrade from another site is skipped');

// Job 274189: joinerydemo still upgraded from getjoinery.com after its move to
// dev, was offered the version it runs, and reinstalled it. A setting to
// change, not a failed upgrade: the step is skipped and the rollout goes on.
$elsewhere_msg = 'The node upgrades from https://getjoinery.com, which offered 0.8.726, the version it already runs';
$elsewhere = new SrlJob(array('mjb_status' => 'completed', 'mjb_error_message' => $elsewhere_msg,
	'mjb_result' => json_encode(array('probed' => true, 'source_elsewhere' => 'https://getjoinery.com',
		'apply' => srl_apply(array('version_after' => '0.8.726'))))));
check(StagedRolloutRunner::skip_reason($elsewhere) === $elsewhere_msg,
	'an apply from another source is skipped with the reason the job recorded');
check(StagedRolloutRunner::skip_reason(srl_job('completed', srl_apply())) === null,
	'an ordinary apply is not skipped');
check(StagedRolloutRunner::skip_reason(srl_job('failed', srl_apply(), 'php: out of memory')) === null,
	'a failed apply is judged by the gate, never skipped');
check(strpos(file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/StagedRolloutRunner.php')),
	'in_array($steps[$i][\'verdict\'], array(\'passed\', \'skipped\'), true)') !== false,
	'a stage counts a skipped node as done, so the next stage still starts');

// ---------------------------------------------------------------------------
section('The gate between nodes');

check(StagedRolloutRunner::gate(srl_job('completed', srl_apply()), '0.8.411') === null,
	'completed, deploy tier passed, the release reported, no rollback: the next node may start');
check(StagedRolloutRunner::gate(srl_job('completed', srl_apply(array('version_after' => '0.8.480'))), '0.8.411') === null,
	'a node that follows a newer upgrade source and lands past the release passes');
$cases = array(
	array('the job failed', srl_job('failed', srl_apply(), 'boom'), 'failed'),
	array('the node refused a modified upgrade script', srl_job('failed', null, 'Refused by the node: primitive "apply_update" refused: file does not match its signed hash — it has been modified since release: public_html/utils/upgrade.php'), 'public_html/utils/upgrade.php on the node is not the file the installed release signed'),
	array('the node cannot use its release manifest', srl_job('failed', null, 'Refused by the node: primitive "apply_update" refused: no signed manifest can be verified before running as root'), 'release manifest cannot be used'),
	array('no structured result', srl_job('completed', null), 'no structured apply result'),
	array('rolled back', srl_job('completed', srl_apply(array('outcome' => 'failed', 'rolled_back' => array('rolled_back' => true, 'step' => 'deploy_tier', 'schema_ahead_of_code' => true)))), 'rolled back at deploy_tier'),
	array('deploy tier failed', srl_job('completed', srl_apply(array('deploy_tier' => array('verdict' => 'failed', 'failed_tests' => array('boot'))))), 'deploy tier failed (boot)'),
	array('wrong version', srl_job('completed', srl_apply(array('version_after' => '0.8.410'))), 'not 0.8.411 or later'),
	array('no version reported', srl_job('completed', srl_apply(array('version_after' => null))), 'not 0.8.411 or later'),
	array('did not complete', srl_job('completed', srl_apply(array('outcome' => 'failed'))), 'did not complete'),
);
foreach ($cases as $c) {
	$why = StagedRolloutRunner::gate($c[1], '0.8.411');
	check($why !== null && strpos($why, $c[2]) !== false, 'the gate halts on: ' . $c[0], (string)$why);
}

// ---------------------------------------------------------------------------
section('The apply result is read from the transcript, bounded');

$line = 'APPLY_RESULT: ' . json_encode(srl_apply(array('migrations' => array(array('version' => '192', 'outcome' => 'applied', 'rows' => 3)),
	'plugins' => array(array('name' => 'Mail<box>', 'before' => '1.0', 'after' => '1.1')), 'surprise' => 'x')));
$envelope = "=== [Step 1/1] apply_update ===\n" . json_encode(array('api_version' => '1.0',
	'data' => array('output' => "lots of transcript\n" . $line . "\n", 'output_bytes' => 10)));
$a = JobResultProcessor::apply_result($envelope);
check(is_array($a) && $a['version_after'] === '0.8.411' && $a['migrations'][0]['rows'] === 3 && !isset($a['surprise'])
	&& $a['plugins'][0]['name'] === 'mailbox', 'the known keys are kept and sanitised, the rest dropped', var_export($a, true));
// Why a run stopped (upgrade.php 1.52): the kind from two, the reason as plain text.
$stop_of = function ($stop) {
	return JobResultProcessor::apply_result("ERROR: x\nAPPLY_RESULT: " . json_encode(array('outcome' => 'failed', 'stop' => $stop)) . "\n")['stop'];
};
check($stop_of(array('kind' => 'refused', 'reason' => 'Upgrade refused: the core archive did not verify')) === array('kind' => 'refused', 'reason' => 'Upgrade refused: the core archive did not verify'),
	'a stop is kept as its kind and its reason');
check($stop_of(array('kind' => 'refused', 'reason' => "<script>alert(1)</script>\x07" . str_repeat('y', 900)))['reason'] === 'scriptalert(1)/script' . str_repeat('y', 479),
	'the reason loses angle brackets and control characters and is cut to 500');
check($stop_of(array('kind' => 'exploded', 'reason' => 'x')) === null && $stop_of(array('kind' => 'stopped', 'reason' => array('x'))) === null
	&& $stop_of(array('kind' => 'stopped', 'reason' => " \x01 ")) === null && $stop_of('stopped') === null && $a['stop'] === null,
	'a stop of any other shape, or none, is no stop');
check(JobResultProcessor::apply_stop_reason("x\nAPPLY_RESULT: " . json_encode(array('outcome' => 'failed', 'stop' => array('kind' => 'stopped', 'reason' => 'Could not reach the upgrade source: timed out'))) . "\n")
	=== 'Could not reach the upgrade source: timed out', 'the reason a failed update gives is its stop');
check(JobResultProcessor::apply_stop_reason("Downloading\nERROR: an earlier one\n  not this\nmore\nERROR: Tarball Validation Failed\n  The archive is <b>short</b>\n\nAPPLY_RESULT: {\"outcome\":\"failed\"}\n")
	=== 'Tarball Validation Failed: The archive is bshort/b', 'from a node that sends no stop, it is the transcript\'s last ERROR line and the line under it');
check(JobResultProcessor::apply_stop_reason("ERROR: Deployment stopped\n  the migrations step failed\npsql: ERROR:  invalid input syntax for type integer: \"Jane Doe\"\nERROR:  duplicate key value violates unique constraint\n  DETAIL: Key (usr_email)=(jane@example.org)\n")
	=== 'Deployment stopped: the migrations step failed', 'a database\'s own ERROR line after the stop is never the reason');
check(JobResultProcessor::apply_stop_reason("ERROR:  invalid input syntax for type integer: \"Jane Doe\"\n") === '', 'and alone it is no reason at all');
check(JobResultProcessor::apply_stop_reason("ERROR: Another upgrade is already running\nnot indented\n") === 'Another upgrade is already running'
	&& JobResultProcessor::apply_stop_reason("nothing went wrong here\n") === '', 'an ERROR line with no detail is the whole reason; no ERROR line is no reason');

check(JobResultProcessor::apply_result("=== [Step 1/1] apply_update ===\nno result line here\n") === null,
	'a transcript from an older upgrade.php carries no result: not reported');

// ---------------------------------------------------------------------------
section('A rollout: one node at a time, halting at the first miss');

$release = (string)StagedRolloutRunner::published_release();
check(preg_match('/^\d+\.\d+\.\d+$/', $release) === 1, 'the rollout targets the newest published release', $release);
$mk = function ($suffix, $primitives = null) {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', 'HarnessTest SRL ' . $suffix);
	$n->set('mgn_slug', 'harnesssrl-' . $suffix . '-' . bin2hex(random_bytes(2)));
	$n->set('mgn_host', '192.0.2.50');
	$n->set('mgn_web_root', '/var/www/html/srl/public_html');
	$n->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
	$n->set('mgn_agent_version', AgentVocabulary::FLOOR);
	$n->set('mgn_agent_primitives', $primitives ?? 'apply_update,check_status');
	$n->save();
	$n->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);
	return $n;
};
$a1 = $mk('one');
$a2 = $mk('two');
$a3 = $mk('three');
$no_word = $mk('noword', 'check_status');

$prior = StagedRollout::running();
if ($prior) { StagedRolloutRunner::stop($prior, null); }

$threw = '';
try { StagedRolloutRunner::start(array($a1->key, $no_word->key), null); } catch (StagedRolloutException $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'update this node') !== false, 'a node that does not report apply_update is refused up front, with the standard state', $threw);
check(StagedRollout::running() === null, 'and no rollout was recorded');

$r = StagedRolloutRunner::start(array($a2->key, $a1->key, $a3->key, $a2->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $r->key);
$steps = $r->steps();
check(count($steps) === 3 && $steps[0]['node_id'] === (int)$a2->key && $steps[1]['node_id'] === (int)$a1->key,
	'the order is kept and a repeated node counted once');
check($steps[0]['verdict'] === 'running' && !empty($steps[0]['job_id']) && empty($steps[1]['job_id']),
	'only the first node\'s apply is queued');
$job1 = new ManagementJob($steps[0]['job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job1->key);

StagedRolloutRunner::advance($r); $r->load();
check((int)$r->get('srl_position') === 0 && $r->is_running(), 'while the first apply runs, nothing moves');

$finish = function ($job, $status, $apply) {
	$job->set('mjb_status', $status);
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->set('mjb_result', json_encode(array('probed' => true, 'apply' => $apply)));
	$job->save();
};
$finish($job1, 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($r); $r->load();
check((int)$r->get('srl_position') === 1 && $r->steps()[0]['verdict'] === 'passed', 'a good apply moves the rollout on');
StagedRolloutRunner::advance($r); $r->load();
$steps = $r->steps();
check(!empty($steps[1]['job_id']) && $steps[1]['verdict'] === 'running', 'and the next tick queues the second node');
$job2 = new ManagementJob($steps[1]['job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job2->key);
$finish($job2, 'completed', srl_apply(array('version_after' => $release,
	'deploy_tier' => array('verdict' => 'failed', 'failed_tests' => array('deploy_boot')),
	'rolled_back' => array('rolled_back' => true, 'step' => 'deploy_tier', 'schema_ahead_of_code' => true))));
StagedRolloutRunner::advance($r); $r->load();
check((string)$r->get('srl_status') === StagedRollout::STATUS_HALTED
	&& strpos((string)$r->get('srl_halt_reason'), 'HarnessTest SRL one') !== false
	&& strpos((string)$r->get('srl_halt_reason'), 'rolled back at deploy_tier') !== false,
	'the first miss halts the rollout, naming the node and why', (string)$r->get('srl_halt_reason'));
check(empty($r->steps()[2]['job_id']) && $r->steps()[2]['verdict'] === 'skipped', 'and the third node is never started, and says skipped');

// Stop between nodes.
$s = StagedRolloutRunner::start(array($a3->key, $a1->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $s->key);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $s->steps()[0]['job_id']);
StagedRolloutRunner::stop($s, null); $s->load();
$job3 = new ManagementJob($s->steps()[0]['job_id'], TRUE);
$finish($job3, 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($s); $s->load();
check((string)$s->get('srl_status') === StagedRollout::STATUS_STOPPED && empty($s->steps()[1]['job_id'])
	&& $s->steps()[1]['verdict'] === 'skipped',
	'a stopped rollout starts no further node, even when the one in flight succeeds; the rest say skipped');

// A node that never finishes (never claims) halts the rollout after the budget.
$w = StagedRolloutRunner::start(array($a3->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $w->key);
$wjob = new ManagementJob($w->steps()[0]['job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $wjob->key);
$wjob->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - (StagedRolloutRunner::APPLY_WAIT_MINUTES + 5) * 60));
$wjob->save();
StagedRolloutRunner::advance($w); $w->load();
check((string)$w->get('srl_status') === StagedRollout::STATUS_HALTED
	&& strpos((string)$w->get('srl_halt_reason'), 'has not finished in') !== false,
	'an apply that never finishes halts the rollout by name after the budget', (string)$w->get('srl_halt_reason'));

// ---------------------------------------------------------------------------
section('Deploy to all managed nodes');

$mgr = $mk('mgr');
$mgr->set('mgn_agent_server_manager', 'active');
$mgr->save();
$off = $mk('off');
$off->set('mgn_enabled', false);
$off->save();
$nosite = $mk('nosite');
$nosite->set('mgn_web_root', '');
$nosite->save();

$plan = StagedRolloutRunner::deploy_all_plan(array($mgr, $a1, $off, $no_word, $nosite, $a2));
$plan_ids = array_map(function ($n) { return (int)$n->key; }, $plan['nodes']);
check($plan_ids === array((int)$a1->key, (int)$a2->key, (int)$mgr->key),
	'the plan covers every eligible site, with the management node last', json_encode($plan_ids));
$left = array_column($plan['left_out'], 'reason', 'name');
check(isset($left[$off->get('mgn_name')]) && $left[$off->get('mgn_name')] === 'it is disabled'
	&& isset($left[$no_word->get('mgn_name')]) && count($left) === 2,
	'a disabled node and one that cannot take an apply are listed as left out; a node with no site is not listed', json_encode($left));

foreach (StagedRolloutRunner::deploy_all_plan()['nodes'] as $n) {
	check(!ManagedNode::is_fixture_name((string)$n->get('mgn_name')) && !$n->is_self(),
		'the real plan never includes a test fixture or this management node: ' . $n->get('mgn_name'));
}

// A publish job on a fixture node: the task's scan reads only this management
// node's own publishes, so a tick cannot pick this one up and roll out to the
// real fleet; the test drives it directly with fixture candidates.
$publish = function ($status, $version) use ($a1) {
	$j = new ManagementJob(NULL);
	$j->set('mjb_mgn_managed_node_id', $a1->key);
	$j->set('mjb_job_type', 'publish_upgrade');
	$j->set('mjb_status', $status);
	$j->set('mjb_commands', json_encode(array('primitive' => 'publish_upgrade', 'params' => new stdClass(), 'steps' => array())));
	$j->set('mjb_parameters', json_encode(array('version' => $version, 'notes' => 'x', 'deploy_all' => true)));
	$j->set('mjb_total_steps', 1);
	$j->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$j->save();
	$j->load();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
	return $j;
};
$candidates = array($a1, $off, $mgr);

$prior = StagedRollout::running();
if ($prior) { StagedRolloutRunner::stop($prior, null); }

$running_pub = $publish('running', $release);
check(StagedRolloutRunner::deploy_all_for_publish($running_pub, $candidates) === false
	&& !isset(StagedRolloutRunner::job_params($running_pub)['deploy_all_outcome']),
	'a publish still running starts nothing and records nothing');

$wrong = $publish('completed', '0.0.1');
StagedRolloutRunner::deploy_all_for_publish($wrong, $candidates);
$wp = StagedRolloutRunner::job_params($wrong);
check(($wp['deploy_all_outcome'] ?? '') === 'refused' && strpos((string)$wp['deploy_all_reason'], 'not 0.0.1') !== false,
	'a publish that is not the newest published release is refused, saying why', json_encode($wp));

$good = $publish('completed', $release);
check(StagedRolloutRunner::deploy_all_for_publish($good, $candidates) === true, 'a completed publish starts its rollout');
$gp = StagedRolloutRunner::job_params($good);
$dr = new StagedRollout((int)($gp['deploy_all_rollout_id'] ?? 0), TRUE);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $dr->key);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $dr->steps()[0]['job_id']);
check(($gp['deploy_all_outcome'] ?? '') === 'started' && $dr->is_running()
	&& array_column($dr->steps(), 'node_id') === array((int)$a1->key, (int)$mgr->key)
	&& ($gp['deploy_all_left_out'][0]['name'] ?? '') === $off->get('mgn_name'),
	'the rollout covers the plan in order, and the job records it and who was left out', json_encode($gp));
check(StagedRolloutRunner::deploy_all_for_publish($good, $candidates) === false,
	'a publish starts its rollout once');

$second = $publish('completed', $release);
check(StagedRolloutRunner::deploy_all_for_publish($second, $candidates) === false
	&& !isset(StagedRolloutRunner::job_params($second)['deploy_all_outcome']),
	'while a rollout is running, another publish waits rather than being refused');
StagedRolloutRunner::stop($dr, null);

// ---------------------------------------------------------------------------
section('The readiness check before a node\'s apply (upgrade_preflight)');

$pf = function ($status, $result) {
	return new SrlJob(array('mjb_status' => $status, 'mjb_error_message' => '',
		'mjb_result' => json_encode($result)));
};
check(StagedRolloutRunner::preflight_verdict($pf('completed', array('read' => true, 'ok' => true, 'checks' => array()))) === null,
	'every check passing lets the apply go');
$why = (string)StagedRolloutRunner::preflight_verdict($pf('completed', array('read' => true, 'ok' => false, 'checks' => array(
	array('check' => 'files', 'ok' => false, 'reason' => 'these deployment files differ from the signed release: public_html/utils/upgrade.php'),
	array('check' => 'disk', 'ok' => true, 'reason' => 'room')))));
check(strpos($why, 'files: these deployment files differ') !== false && strpos($why, 'nothing has been changed') !== false
	&& strpos($why, 'disk') === false, 'a failing check halts the node by name and says nothing was changed', $why);
check(strpos((string)StagedRolloutRunner::preflight_verdict($pf('completed', array('read' => false))), 'no readable readiness answer') !== false,
	'an unreadable answer is not a pass');
check(strpos((string)StagedRolloutRunner::preflight_verdict($pf('failed', array())), 'readiness check failed') !== false,
	'a check that did not run is not a pass');

// The whole path: a node whose agent offers the word is asked first, and its
// apply is queued only after it answers well.
$prior = StagedRollout::running();
if ($prior) { StagedRolloutRunner::stop($prior, null); }
$p1 = $mk('pre', 'apply_update,check_status,upgrade_preflight');
$p2 = $mk('post', 'apply_update,check_status');
$r = StagedRolloutRunner::start(array($p1->key, $p2->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $r->key);
$steps = $r->steps();
check(!empty($steps[0]['preflight_job_id']) && empty($steps[0]['job_id']) && $steps[0]['verdict'] === 'running',
	'the node is asked whether it can take an upgrade before its apply is queued', json_encode($steps[0]));
$pre = new ManagementJob($steps[0]['preflight_job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $pre->key);
check((string)$pre->get('mjb_job_type') === 'upgrade_preflight', 'the job is an upgrade_preflight');

StagedRolloutRunner::advance($r); $r->load(); $steps = $r->steps();
check(empty($steps[0]['job_id']) && $r->is_running(), 'while the check runs, the apply waits');

$pre->set('mjb_status', 'completed');
$pre->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$pre->set('mjb_result', json_encode(array('read' => true, 'ok' => true, 'checks' => array(array('check' => 'files', 'ok' => true, 'reason' => 'ok')))));
$pre->save();
StagedRolloutRunner::advance($r); $r->load(); $steps = $r->steps();
check(!empty($steps[0]['preflight_passed']) && !empty($steps[0]['job_id']),
	'a good answer queues the apply in the same step', json_encode($steps[0]));
$apply_job = new ManagementJob($steps[0]['job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $apply_job->key);
StagedRolloutRunner::stop($r, null);

// A bad answer halts before any apply exists.
$p3 = $mk('bad', 'apply_update,check_status,upgrade_preflight');
$r2 = StagedRolloutRunner::start(array($p3->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $r2->key);
$steps = $r2->steps();
$bad = new ManagementJob($steps[0]['preflight_job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $bad->key);
$bad->set('mjb_status', 'completed');
$bad->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$bad->set('mjb_result', json_encode(array('read' => true, 'ok' => false, 'checks' => array(
	array('check' => 'files', 'ok' => false, 'reason' => 'these deployment files differ from the signed release: public_html/utils/upgrade.php')))));
$bad->save();
StagedRolloutRunner::advance($r2); $r2->load(); $steps = $r2->steps();
check((string)$r2->get('srl_status') === StagedRollout::STATUS_HALTED && empty($steps[0]['job_id'])
	&& strpos((string)$r2->get('srl_halt_reason'), 'public_html/utils/upgrade.php') !== false,
	'a failing check halts the rollout at that node with no apply ever queued', (string)$r2->get('srl_halt_reason'));

// ---------------------------------------------------------------------------
section('The page check before and after each node\'s apply (page_probe)');

$pp = StagedRolloutRunner::parse_probe_pages("/\n admin /admin/admin_users \n\n/ \nMEMBER /profile");
check($pp === array(array('page' => '/', 'viewer' => 'anonymous'), array('page' => '/admin/admin_users', 'viewer' => 'admin'),
	array('page' => '/profile', 'viewer' => 'member')), 'one page a line, its viewer before it or anonymous, a repeat counted once', var_export($pp, true));
foreach (array("/x?y=1", "root /", "/../etc", str_repeat("/p\n", 1) . "/a\n/b\n/c\n/d\n/e") as $bad) {
	$threw = '';
	try { StagedRolloutRunner::parse_probe_pages($bad); } catch (StagedRolloutException $e) { $threw = $e->getMessage(); }
	check($threw !== '' && strpos($threw, 'Pages to check') === 0, 'refused, naming the field: ' . json_encode($bad), $threw);
}
check(StagedRolloutRunner::parse_probe_pages("  \n ") === array(), 'nothing typed checks no pages');

$probe = function ($page, $viewer, $status, $errors = 0, array $assets = array(), $job_status = 'completed') {
	$w = array();
	for ($i = 0; $i < $errors; $i++) { $w[] = array('type' => 'error', 'at' => 'x.php:' . $i); }
	$w[] = array('type' => 'deprecated', 'at' => 'y.php:1');
	$fa = array();
	foreach ($assets as $p) { $fa[] = array('path' => $p, 'status' => 404); }
	return new SrlJob(array('mjb_status' => $job_status, 'mjb_result' => json_encode(array('read' => true,
		'page' => $page, 'viewer' => $viewer, 'status' => $status, 'warnings' => $w, 'failed_assets' => $fa, 'failed_assets_unnamed' => 0))));
};
$pages = array(array('page' => '/', 'viewer' => 'anonymous'), array('page' => '/admin/admin_users', 'viewer' => 'admin'));
$before = array($probe('/', 'anonymous', 200), $probe('/admin/admin_users', 'admin', 200, 1, array('/theme/x/old.css')));
check(StagedRolloutRunner::probe_verdict($before, array($probe('/admin/admin_users', 'admin', 200, 1, array('/theme/x/old.css')), $probe('/', 'anonymous', 200)), $pages) === null,
	'no page worse than before: passes, whatever it already had (an error, a missing asset)');
$cases = array(
	array('an error status it did not answer before', array($probe('/', 'anonymous', 500), $probe('/admin/admin_users', 'admin', 200, 1, array('/theme/x/old.css'))), 'answers 500 after the apply; it answered 200 before'),
	array('more PHP errors', array($probe('/', 'anonymous', 200), $probe('/admin/admin_users', 'admin', 200, 3, array('/theme/x/old.css'))), 'raises 3 PHP errors after the apply (1 before)'),
	array('an asset it loaded before', array($probe('/', 'anonymous', 200, 0, array('/plugins/p/new.js')), $probe('/admin/admin_users', 'admin', 200, 1, array('/theme/x/old.css'))), 'fails to load /plugins/p/new.js'),
	array('a check that did not run after', array($probe('/', 'anonymous', 200), $probe('/admin/admin_users', 'admin', 200, 1, array(), 'failed')), 'did not run'),
);
foreach ($cases as $c) {
	$why = StagedRolloutRunner::probe_verdict($before, $c[1], $pages);
	check($why !== null && strpos($why, $c[2]) !== false, 'the page gate halts on ' . $c[0], (string)$why);
}
check(StagedRolloutRunner::probe_verdict(array($probe('/', 'anonymous', 500)), array($probe('/', 'anonymous', 500), $probe('/admin/admin_users', 'admin', 200)), $pages) === null,
	'a page already answering an error before is not one the apply made worse; a page with no check before must be clean after');
check(StagedRolloutRunner::probe_verdict(array(), array($probe('/', 'anonymous', 404), $probe('/admin/admin_users', 'admin', 200)), $pages) !== null,
	'with nothing before to hold it against, an error status after halts');

// The flow: pages before the apply, the apply, pages after, a page worse halts.
$pg1 = $mk('pages', 'apply_update,check_status,page_probe');
$pg_old = $mk('pagesold', 'apply_update,check_status');
$prior = StagedRollout::running();
if ($prior) { StagedRolloutRunner::stop($prior, null); }
$threw = '';
try { StagedRolloutRunner::start(array($pg_old->key), null, $pages); } catch (StagedRolloutException $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'cannot render a page') !== false, 'a node that cannot render a page is refused when pages are named', $threw);

$pr = StagedRolloutRunner::start(array($pg1->key), null, $pages);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $pr->key);
$st = $pr->steps()[0];
check($pr->probe_pages() === $pages && count($st['probes_before'] ?? array()) === 2 && empty($st['job_id']),
	'the pages are kept on the rollout, and the node renders them before its apply is queued', var_export($st, true));
$finish_probe = function ($id, $status, $errors = 0) use ($pages) {
	$job = new ManagementJob((int)$id, TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$params = $job->get('mjb_commands');
	$params = is_string($params) ? json_decode($params, true) : $params;
	$page = $params['params']['page'] ?? ($params[0]['params']['page'] ?? '/');
	$viewer = $params['params']['viewer'] ?? ($params[0]['params']['viewer'] ?? 'anonymous');
	$w = array();
	for ($i = 0; $i < $errors; $i++) { $w[] = array('type' => 'error', 'at' => 'x.php:' . $i); }
	$job->set('mjb_status', 'completed');
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->set('mjb_result', json_encode(array('read' => true, 'page' => $page, 'viewer' => $viewer, 'status' => $status,
		'warnings' => $w, 'failed_assets' => array(), 'failed_assets_unnamed' => 0)));
	$job->save();
	return array($viewer, $page);
};
$seen = array();
foreach ($st['probes_before'] as $id) { $seen[] = implode(' ', $finish_probe($id, 200)); }
sort($seen);
check($seen === array('admin /admin/admin_users', 'anonymous /'), 'one page_probe per page, with its viewer', var_export($seen, true));
StagedRolloutRunner::advance($pr); $pr->load();
$st = $pr->steps()[0];
check(!empty($st['probes_before_done']) && !empty($st['job_id']), 'with the pages read, the apply is queued');
$pjob = new ManagementJob($st['job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $pjob->key);
$finish($pjob, 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($pr); $pr->load();
$st = $pr->steps()[0];
check(count($st['probes_after'] ?? array()) === 2 && $st['verdict'] === 'running' && $pr->is_running(),
	'a good apply is not yet a pass: the pages are rendered again', var_export($st, true));
foreach ($st['probes_after'] as $id) {
	$job = new ManagementJob((int)$id, TRUE);
	$cmd = $job->get('mjb_commands');
	$cmd = is_string($cmd) ? json_decode($cmd, true) : $cmd;
	$finish_probe($id, (($cmd['params']['page'] ?? ($cmd[0]['params']['page'] ?? '')) === '/admin/admin_users') ? 500 : 200);
}
StagedRolloutRunner::advance($pr); $pr->load();
check((string)$pr->get('srl_status') === StagedRollout::STATUS_HALTED
	&& strpos((string)$pr->get('srl_halt_reason'), '/admin/admin_users (as admin) answers 500') !== false,
	'a page that answers an error it did not before halts the rollout at that node', (string)$pr->get('srl_halt_reason'));

section('A copy being made holds its site\'s update');

// The copy installs the release its site runs and must run that release; an
// update under it would leave it stale before it is used. The node's step
// waits, never fails, and goes ahead once the copy is dormant.
$held_copy = new SiteCopy(NULL);
$held_copy->set('scp_source_node_id', (int)$a1->key);
$held_copy->set('scp_release', '0.8.472');
$held_copy->set('scp_status', SiteCopy::STATUS_COPYING);
$held_copy->save();
harness_register_row('scp_site_copies', 'scp_site_copy_id', $held_copy->key);
check(strpos((string)StagedRolloutRunner::copy_hold($a1), 'held: a copy of this site is copying') === 0, 'a site whose copy is copying is held',
	(string)StagedRolloutRunner::copy_hold($a1));
$h = StagedRolloutRunner::start(array($a1->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $h->key);
StagedRolloutRunner::advance($h); $h->load();
$hs = $h->steps()[0];
check(empty($hs['job_id']) && $hs['verdict'] === 'running' && strpos((string)$hs['reason'], 'held:') === 0 && $h->is_running(),
	'its step waits with no apply queued, and says why; the rollout does not halt', var_export($hs, true));
$held_copy->set('scp_status', SiteCopy::STATUS_DORMANT);
$held_copy->save();
check(StagedRolloutRunner::copy_hold($a1) === null && strpos((string)StagedRolloutRunner::copy_skip($a1), 'not updated: this site has a copy') === 0,
	'a dormant copy does not make the rollout wait: its site is passed over', (string)StagedRolloutRunner::copy_skip($a1));
StagedRolloutRunner::advance($h); $h->load();
$hs = $h->steps()[0];
check(empty($hs['job_id']) && $hs['verdict'] === 'skipped' && strpos((string)$hs['reason'], 'not updated:') === 0,
	'once the copy is dormant its site is skipped with the reason, and no apply is queued', var_export($hs, true));
$threw = '';
try { JobCommandBuilder::build_apply_update($a1); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'is not updated while it has a copy (dormant') !== false, 'an update asked for by hand is refused too, naming the copy', $threw);
StagedRolloutRunner::stop($h, null);
foreach (array(SiteCopy::STATUS_HALTED => 'skip', SiteCopy::STATUS_SWITCHED => 'held:', SiteCopy::STATUS_SETTLING => 'held:') as $st => $want) {
	$held_copy->set('scp_status', $st);
	$held_copy->save();
	$got = StagedRolloutRunner::copy_hold($a1);
	check($want === 'skip' ? ($got === null && StagedRolloutRunner::copy_skip($a1) !== null)
			: (strpos((string)$got, $want) === 0 && StagedRolloutRunner::copy_skip($a1) === null),
		"a copy that is {$st}: " . ($want === 'skip' ? 'its site is passed over' : 'holds the update, the way back still open'), (string)$got);
}
$held_copy->set('scp_status', SiteCopy::STATUS_DISCARDED);
$held_copy->save();
check(StagedRolloutRunner::copy_hold($a1) === null && StagedRolloutRunner::copy_skip($a1) === null, 'a discarded copy holds nothing');
$threw = '';
try { JobCommandBuilder::build_apply_update($a1); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'while it has a copy') === false, 'and its site is updated again', $threw);

// ---------------------------------------------------------------------------
section('Stages: the test sites first, then the rest at once, one per machine');

$host = new ManagedHost(NULL);
$host->set('mgh_slug', 'srl-host-' . bin2hex(random_bytes(3)));
$host->set('mgh_name', 'HarnessTest SRL host');
$host->set('mgh_host', '192.0.2.51');
$host->set('mgh_provisioning_enabled', false);
$host->prepare();
$host->save();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $host->key);
$t1 = $mk('test1');
$t2 = $mk('test2');
$r1 = $mk('rest1');
$r2 = $mk('rest2');
$r3 = $mk('rest3');
foreach (array($t1, $t2) as $n) { $n->set('mgn_rollout_first', true); $n->save(); }
// r1 and r2 are containers on one Docker host; r3 is a machine of its own.
foreach (array($r1, $r2) as $n) { $n->set('mgn_mgh_managed_host_id', $host->key); $n->save(); }

$plan = StagedRolloutRunner::deploy_all_plan(array($mgr, $r1, $t2, $r2, $t1, $r3));
$ids = function (array $nodes) { return array_map(function ($n) { return (int)$n->key; }, $nodes); };
check($ids($plan['first']) === array((int)$t2->key, (int)$t1->key)
	&& $ids($plan['rest']) === array((int)$r1->key, (int)$r2->key, (int)$r3->key, (int)$mgr->key),
	'the plan takes the nodes marked Test releases here first, then the rest, management nodes last', json_encode(array($ids($plan['first']), $ids($plan['rest']))));
$said = StagedRolloutRunner::deploy_all_description($plan);
check(strpos($said, $t2->get('mgn_name') . ', ' . $t1->get('mgn_name') . ' first, at once') !== false
	&& strpos($said, 'one at a time on each machine') !== false && strpos($said, 'Left out') === false,
	'and the pages say so', $said);
$unmarked = StagedRolloutRunner::deploy_all_plan(array($r1, $r3, $mgr));
check($ids($unmarked['first']) === array((int)$r1->key) && $ids($unmarked['rest']) === array((int)$r3->key, (int)$mgr->key),
	'with no node marked, the first site is the test site: a release never goes everywhere untried', json_encode($ids($unmarked['first'])));

$prior = StagedRollout::running();
if ($prior) { StagedRolloutRunner::stop($prior, null); }
$sr = StagedRolloutRunner::start_stages(array($ids($plan['first']), array((int)$r1->key, (int)$r2->key, (int)$r3->key)), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $sr->key);
$step_of = function (StagedRollout $r, $node) {
	foreach ($r->steps() as $st) { if ((int)$st['node_id'] === (int)$node->key) { return $st; } }
	return null;
};
$job_of = function (StagedRollout $r, $node) use ($step_of) {
	$st = $step_of($r, $node);
	$j = new ManagementJob((int)$st['job_id'], TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
	return $j;
};
check(!empty($step_of($sr, $t1)['job_id']) && !empty($step_of($sr, $t2)['job_id']) && empty($step_of($sr, $r1)['job_id']),
	'both test sites are applied at once, and nothing else yet', json_encode($sr->steps()));
check($step_of($sr, $r1)['machine'] === $step_of($sr, $r2)['machine'] && $step_of($sr, $r1)['machine'] !== $step_of($sr, $r3)['machine'],
	'two containers on one host are one machine; a server of its own is another');

$finish($job_of($sr, $t1), 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($sr); $sr->load();
check((int)$sr->get('srl_position') === 0 && $step_of($sr, $t1)['verdict'] === 'passed' && empty($step_of($sr, $r1)['job_id']),
	'one test site done is not enough: the rest wait for both');
$finish($job_of($sr, $t2), 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($sr); $sr->load();
check((int)$sr->get('srl_position') === 1, 'both test sites done: the next stage is under way');
StagedRolloutRunner::advance($sr); $sr->load();
check(!empty($step_of($sr, $r1)['job_id']) && !empty($step_of($sr, $r3)['job_id']) && empty($step_of($sr, $r2)['job_id'])
	&& $step_of($sr, $r2)['verdict'] === 'pending',
	'the rest go at once, but one at a time on each machine: the second container waits for the first', json_encode($sr->steps()));

$finish($job_of($sr, $r1), 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($sr); $sr->load();
check($step_of($sr, $r1)['verdict'] === 'passed' && !empty($step_of($sr, $r2)['job_id']),
	'the first container done, the second starts in the same tick', json_encode($sr->steps()));

$finish($job_of($sr, $r2), 'completed', srl_apply(array('version_after' => $release,
	'rolled_back' => array('rolled_back' => true, 'step' => 'deploy_tier', 'schema_ahead_of_code' => false))));
StagedRolloutRunner::advance($sr); $sr->load();
check($sr->is_running() && $step_of($sr, $r2)['verdict'] === 'failed' && $step_of($sr, $r3)['verdict'] === 'running'
	&& strpos((string)$sr->get('srl_halt_reason'), (string)$r2->get('mgn_name')) === 0,
	'a miss while another apply is under way: the rollout says why and waits for that apply', (string)$sr->get('srl_halt_reason'));
$finish($job_of($sr, $r3), 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($sr); $sr->load();
check((string)$sr->get('srl_status') === StagedRollout::STATUS_HALTED && $step_of($sr, $r3)['verdict'] === 'passed'
	&& strpos((string)$sr->get('srl_halt_reason'), 'rolled back at deploy_tier') !== false,
	'which is judged, and then the rollout ends halted at the first miss', json_encode($sr->steps()));

$ns = StagedRolloutRunner::start_stages(array(array((int)$r1->key), array((int)$r2->key, (int)$r3->key)), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $ns->key);
$finish($job_of($ns, $r1), 'completed', srl_apply(array('version_after' => $release, 'outcome' => 'failed')));
StagedRolloutRunner::advance($ns); $ns->load();
check((string)$ns->get('srl_status') === StagedRollout::STATUS_HALTED && $step_of($ns, $r2)['verdict'] === 'skipped'
	&& $step_of($ns, $r3)['verdict'] === 'skipped' && empty($step_of($ns, $r3)['job_id']),
	'a test site that fails stops the rollout before the rest are touched', json_encode($ns->steps()));

// ---------------------------------------------------------------------------
section('A newer release published during a rollout stops it before the next node');

// 0.8.663's rollout gave xandy 0.8.664 once 0.8.664 was published without
// deploy to all: an apply installs whatever is served (2026-11-26).
$n1 = $mk('newer1');
$n2 = $mk('newer2');
$nr = StagedRolloutRunner::start(array($n1->key, $n2->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $nr->key);
check(StagedRolloutRunner::newer_release_served($nr) === null, 'while the plane serves the rollout\'s own release, nothing stops it');
$parts = explode('.', $release);
$older = $parts[0] . '.' . $parts[1] . '.' . max(0, (int)$parts[2] - 1);
$nr->set('srl_release', $older);
$nr->save();
$finish($job_of($nr, $n1), 'completed', srl_apply(array('version_after' => $older)));
StagedRolloutRunner::advance($nr); $nr->load();
StagedRolloutRunner::advance($nr); $nr->load();
check(strpos((string)$nr->get('srl_halt_reason'), $release . ' was published here after this rollout of ' . $older . ' started') !== false
	&& empty($step_of($nr, $n2)['job_id']),
	'a rollout of an older release halts, saying so, and the next node is not given the newer one', (string)$nr->get('srl_halt_reason') . ' ' . json_encode($nr->steps()));
check((string)$nr->get('srl_status') === StagedRollout::STATUS_HALTED && $step_of($nr, $n2)['verdict'] === 'skipped',
	'it ends halted with the node left skipped', json_encode($nr->steps()));


section('A node that hands out releases is upgraded, not republished');
// getjoinery.com is a management node of this one that hands releases to the
// public. A rollout upgrades it like any other node; what it offers the public
// is published there by hand.
$prior = StagedRollout::running();
if ($prior) { StagedRolloutRunner::stop($prior, null); }
$pub = $mk('pub', 'apply_update,check_status,publish_upgrade');
$pub->set('mgn_agent_server_manager', 'active');
$pub->set('mgn_site_url', 'https://harness-srl-pub.invalid');
$pub->save();
$pub->load();
$rp = StagedRolloutRunner::start(array($pub->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $rp->key);
$pjob = new ManagementJob($rp->steps()[0]['job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $pjob->key);
check(!isset(StagedRolloutRunner::job_params($pjob)['then_publish']),
	'its apply carries no publish to follow');
$finish($pjob, 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($rp); $rp->load();
$pjob->load();
check($rp->steps()[0]['verdict'] === 'passed' && ApplyAndPublish::followUp($pjob) === null,
	'a good apply passes its step, and no publish is queued', json_encode($rp->steps()[0]));

harness_finish();
