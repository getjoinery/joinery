<?php
/** @joinery-test
 * name: staged_rollout
 * tier: db
 * env: dev-only
 * needs: [site-data]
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
 * @version 1.12 - a node's report through the agent channel moves the rollout, and a stage that is done starts the next
 *                in the same pass
 * @version 1.11 - a halt or a stop during a node's readiness or page checks ends the rollout, with no apply after it
 * @version 1.10 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.9 - a node silent since before the rollout is skipped, once the release has passed on another
 * @version 1.8 - stages of a publish, a rollout asked for with a root publish, and a management node passing a release on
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
require_once(__DIR__ . '/../../../tests/lib/http.php');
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
	$n->set('mgn_name', harness_fixture_name('SRL ' . $suffix));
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
$steps = $r->steps();
check(!empty($steps[1]['job_id']) && $steps[1]['verdict'] === 'running' && empty($steps[2]['job_id']),
	'and the same pass queues the second node, and only the second');
$job2 = new ManagementJob($steps[1]['job_id'], TRUE);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job2->key);
$finish($job2, 'completed', srl_apply(array('version_after' => $release,
	'deploy_tier' => array('verdict' => 'failed', 'failed_tests' => array('deploy_boot')),
	'rolled_back' => array('rolled_back' => true, 'step' => 'deploy_tier', 'schema_ahead_of_code' => true))));
StagedRolloutRunner::advance($r); $r->load();
check((string)$r->get('srl_status') === StagedRollout::STATUS_HALTED
	&& strpos((string)$r->get('srl_halt_reason'), harness_fixture_name('SRL one')) !== false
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
check($plan_ids === array((int)$mgr->key, (int)$a1->key, (int)$a2->key),
	'the plan covers every eligible site; with no Deploy order set, in the order they come', json_encode($plan_ids));
$left = array_column($plan['left_out'], 'reason', 'name');
check(isset($left[$off->get('mgn_name')]) && $left[$off->get('mgn_name')] === 'it is disabled'
	&& isset($left[$no_word->get('mgn_name')]) && count($left) === 2,
	'a disabled node and one that cannot take an apply are listed as left out; a node with no site is not listed', json_encode($left));

// Which nodes a publish is rolled out to: the boxes ticked on its form.
$k = function ($n) { return (int)$n->key; };
check(StagedRolloutRunner::plan_stages($plan, 'all') === array(array($k($mgr)), array($k($a1)), array($k($a2))), 'all: every node, one at a time in the plan\'s order');
check(StagedRolloutRunner::plan_stages($plan, 'first') === array(array($k($mgr))), 'first: the first node in order alone');
check(StagedRolloutRunner::plan_stages($plan, array($k($a2), $k($mgr))) === array(array($k($mgr)), array($k($a2))), 'chosen nodes: those, still in the plan\'s order');
check(StagedRolloutRunner::plan_stages($plan, '') === array() && StagedRolloutRunner::plan_stages($plan, array()) === array(), 'no choice is no node, never all of them');
check(StagedRolloutRunner::posted_nodes(array(), $plan) === '', 'no box ticked: published, nothing upgraded');
check(StagedRolloutRunner::posted_nodes(array('deploy_node_' . $k($a1) => '1'), $plan) === array($k($a1)), 'one box: that node');
check(StagedRolloutRunner::posted_nodes(array('deploy_node_' . $k($a1) => '1', 'deploy_node_' . $k($a2) => '1', 'deploy_node_' . $k($mgr) => '1'), $plan) === array($k($mgr), $k($a1), $k($a2)),
	'every box ticked is those ids, not all: a node left out when the boxes were shown does not join later');
$threw = '';
try { StagedRolloutRunner::plan_stages($plan, array($k($off), $k($a2))); } catch (StagedRolloutException $e) { $threw = $e->getMessage(); }
check(strpos($threw, (string)$off->get('mgn_name')) !== false && strpos($threw, 'nothing was started') !== false,
	'a node chosen that can no longer take a rollout refuses the whole rollout by name: the nodes after it are not started untried', $threw);
check(StagedRolloutRunner::missing_from_plan($plan, 'all') === array() && StagedRolloutRunner::missing_from_plan($plan, array($k($a1))) === array(), 'all, and ids the plan holds, miss nothing');
$threw = '';
try { StagedRolloutRunner::request_deploy('9.9.2', '', null); } catch (StagedRolloutException $e) { $threw = $e->getMessage(); }
check($threw !== '', 'a rollout asked for with no node is refused, never recorded as all');
check(StagedRolloutRunner::posted_nodes(array('deploy_all' => '1'), $plan) === 'all', 'the one box a long list shows is all');
check(StagedRolloutRunner::posted_nodes(array('deploy_node_' . $k($off) => '1', 'deploy_node_999999999' => '1', 'deploy_select_all' => '1'), $plan) === '',
	'a box for a node outside the plan (left out, or made up) is not a choice; Select all alone ticks nothing');
ob_start(); StagedRolloutRunner::node_boxes(new FormWriterV2HTML5('srl_boxes'), $plan); $boxes = ob_get_clean();
check(strpos($boxes, 'name="deploy_select_all"') !== false && substr_count($boxes, 'name="deploy_node_') === 3 && strpos($boxes, 'name="deploy_all"') === false
	&& strpos($boxes, 'checked') === false && strpos($boxes, 'Left out: ' . htmlspecialchars($off->get('mgn_name'))) !== false,
	'up to twenty nodes: Select all and an unticked box for each, the left-out named');
$many = $plan; while (count($many['nodes']) <= StagedRolloutRunner::NODE_BOXES_MAX) { $many['nodes'][] = $a1; }
ob_start(); StagedRolloutRunner::node_boxes(new FormWriterV2HTML5('srl_boxes2'), $many); $boxes = ob_get_clean();
check(strpos($boxes, 'name="deploy_all"') !== false && strpos($boxes, 'Publish to all nodes') !== false && strpos($boxes, 'deploy_node_') === false,
	'past twenty: the one box, Publish to all nodes');
check(StagedRolloutRunner::stages_of(array('7', 7, 0, 'x', 9)) === array(7, 9) && StagedRolloutRunner::stages_of(array()) === '', 'chosen ids are passed on as whole numbers, once each');
check(StagedRolloutRunner::stages_of(true) === 'all' && StagedRolloutRunner::stages_of('all') === 'all' && StagedRolloutRunner::stages_of('first') === 'first'
	&& StagedRolloutRunner::stages_of('') === '' && StagedRolloutRunner::stages_of(false) === '' && StagedRolloutRunner::stages_of(null) === '',
	'a rollout choice passed on is none, first or all; a recorded yes with no stages named is all');

// A rollout asked for with a publish that root carries out: it starts once that release is the newest published.
$ask = array('version' => '9.9.2', 'stages' => 'all', 'asked_at' => 1000);
check(StagedRolloutRunner::request_verdict($ask, '9.9.1', false, 1060) === array('wait', ''), 'it waits while the release is not yet published');
check(StagedRolloutRunner::request_verdict($ask, '9.9.2', false, 1060) === array('start', ''), 'it starts once it is');
check(StagedRolloutRunner::request_verdict($ask, '9.9.2', true, 1060) === array('wait', ''), 'it waits for a rollout already running');
check(StagedRolloutRunner::request_verdict($ask, '9.9.3', false, 1060)[0] === 'refuse', 'a newer release published in between refuses it: that is not what was asked');
check(StagedRolloutRunner::request_verdict($ask, '9.9.1', false, 1000 + 61 * 60)[0] === 'refuse', 'a publish that never landed refuses it after an hour, never a late start');
check(StagedRolloutRunner::request_verdict($ask, '9.9.2', false, 1060, 'failed')[0] === 'refuse', 'its own publish failed: refused, though that number was then published by another publish');
check(StagedRolloutRunner::request_verdict($ask, '9.9.1', false, 1060, 'failed')[0] === 'refuse' && StagedRolloutRunner::request_verdict($ask, '9.9.2', false, 1060, 'done')[0] === 'start',
	'a failed publish ends the ask at once; a finished one starts it');
check(StagedRolloutRunner::request_verdict($ask + array('outcome' => 'started'), '9.9.2', false, 1060) === array('done', ''), 'one that has its outcome is not started twice');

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
section('A node\'s report moves the rollout, with no task pass or page load');

// The agent posts its result to the real endpoint, signed; nothing here calls
// advance(), and the box's own task passes are held off.
$stopping = StagedRollout::running();
if ($stopping) { StagedRolloutRunner::stop($stopping, null); }
$signs = array();
$mk_signer = function ($suffix) use ($mk, &$signs) {
	$n = $mk($suffix, 'apply_update,check_status,upgrade_preflight');
	$pair = sodium_crypto_sign_keypair();
	$n->set('mgn_agent_public_key', base64_encode(sodium_crypto_sign_publickey($pair)));
	$n->set('mgn_uptime_enabled', false);
	$n->save();
	$signs[(int)$n->key] = sodium_crypto_sign_secretkey($pair);
	return $n;
};
$report = function ($node, $job_id, array $data, $status = 'completed') use (&$signs) {
	$job = new ManagementJob((int)$job_id, TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$job->set('mjb_status', 'running'); // as the node's claim leaves it
	$job->set('mjb_started_time', gmdate('Y-m-d H:i:s'));
	$job->save();
	$raw = json_encode(array('node_id' => (int)$node->key, 'job_id' => (int)$job->key, 'status' => $status, 'data' => $data));
	$ts = (string)time();
	$nonce = bin2hex(random_bytes(8));
	$message = "joinery-agent-v1\nPOST\n/api/v1/agent/result\n" . (int)$node->key . "\n{$ts}\n{$nonce}\n" . hash('sha256', $raw);
	$answer = harness_request('POST', '/api/v1/agent/result', array('body' => $raw, 'headers' => array(
		'Content-Type: application/json',
		'X-Joinery-Agent-Node: ' . (int)$node->key,
		'X-Joinery-Agent-Timestamp: ' . $ts,
		'X-Joinery-Agent-Nonce: ' . $nonce,
		'X-Joinery-Agent-Signature: ' . base64_encode(sodium_crypto_sign_detached($message, $signs[(int)$node->key])),
	)));
	return (int)$answer['status'];
};
$ready = array('ok' => true, 'checks' => array(array('check' => 'files', 'ok' => true, 'reason' => 'ok')));
$applied = function (array $over = array()) use ($release) {
	return array('output' => "transcript\nAPPLY_RESULT: " . json_encode(srl_apply(array_replace_recursive(array('version_after' => $release), $over))) . "\n");
};

$e1 = $mk_signer('report1');
$e2 = $mk_signer('report2');
$er = StagedRolloutRunner::start(array($e1->key, $e2->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $er->key);
$st = $er->steps();
check(!empty($st[0]['preflight_job_id']) && empty($st[0]['job_id']), 'the first node is asked whether it can take an upgrade');
$code = $report($e1, $st[0]['preflight_job_id'], $ready);
$er->load(); $st = $er->steps();
check($code === 200 && !empty($st[0]['job_id']), 'its good answer queues its apply', $code . ' ' . json_encode($st));
$code = $report($e1, $st[0]['job_id'], $applied());
$er->load(); $st = $er->steps();
check($code === 200 && $st[0]['verdict'] === 'passed' && !empty($st[1]['preflight_job_id']) && empty($st[1]['job_id']),
	'its good apply passes it, and the next node is asked at once', $code . ' ' . json_encode($st));
$code = $report($e2, $st[1]['preflight_job_id'], $ready);
$er->load(); $st = $er->steps();
check($code === 200 && !empty($st[1]['job_id']) && $er->is_running(), 'which is applied in its turn', $code . ' ' . json_encode($st));
$code = $report($e2, $st[1]['job_id'], $applied());
$er->load();
check($code === 200 && (string)$er->get('srl_status') === StagedRollout::STATUS_COMPLETED, 'and the last good apply completes the rollout', $code . ' ' . json_encode($er->steps()));

// A bad apply halts it on the report, and the next node is never asked.
$ef = StagedRolloutRunner::start(array($e1->key, $e2->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $ef->key);
$report($e1, $ef->steps()[0]['preflight_job_id'], $ready);
$ef->load();
$code = $report($e1, $ef->steps()[0]['job_id'], $applied(array('deploy_tier' => array('verdict' => 'failed', 'failed_tests' => array('boot')))));
$ef->load(); $st = $ef->steps();
check($code === 200 && (string)$ef->get('srl_status') === StagedRollout::STATUS_HALTED && $st[0]['verdict'] === 'failed'
	&& $st[1]['verdict'] === 'skipped' && empty($st[1]['preflight_job_id']) && empty($st[1]['job_id']),
	'an apply that failed its deploy tier halts the rollout on the report, and the next node is not touched', $code . ' ' . json_encode($st));

// A stopped rollout stays stopped when the apply in flight reports.
$es = StagedRolloutRunner::start(array($e1->key, $e2->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $es->key);
$report($e1, $es->steps()[0]['preflight_job_id'], $ready);
$es->load();
StagedRolloutRunner::stop($es, null); $es->load();
$code = $report($e1, $es->steps()[0]['job_id'], $applied());
$es->load(); $st = $es->steps();
check($code === 200 && (string)$es->get('srl_status') === StagedRollout::STATUS_STOPPED && empty($st[1]['preflight_job_id']) && empty($st[1]['job_id']),
	'a report after Stop starts nothing', $code . ' ' . json_encode($st));

// A job of no rollout, and one whose rollout is gone, are recorded and move nothing.
$loose = ManagementJob::createFromBuild($e1->key, 'check_status', array('primitive' => 'check_status', 'params' => array()), array('staged_rollout_id' => 2147483000), null);
check($report($e1, $loose->key, array()) === 200 && (new ManagementJob($loose->key, TRUE))->get('mjb_status') === 'completed',
	'a job naming a rollout that is gone is still recorded');

// Another mover holds the rollout: the report is recorded, and the next tick moves it.
$lk = StagedRolloutRunner::start(array($e1->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $lk->key);
$db_link = DbConnector::get_instance()->get_db_link();
$db_link->query('SELECT pg_advisory_lock(' . StagedRolloutRunner::LOCK_KEY . ')');
$code = $report($e1, $lk->steps()[0]['preflight_job_id'], $ready);
$lk->load();
$held = empty($lk->steps()[0]['job_id']);
$db_link->query('SELECT pg_advisory_unlock(' . StagedRolloutRunner::LOCK_KEY . ')');
StagedRolloutRunner::advance_all(); $lk->load();
check($code === 200 && $held && !empty($lk->steps()[0]['job_id']), 'a report that finds the rollout held is recorded, and the next tick moves it', $code . ' ' . json_encode($lk->steps()));
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', (int)$lk->steps()[0]['job_id']);
StagedRolloutRunner::stop($lk, null);

// ---------------------------------------------------------------------------
section('A node silent since before the rollout started');

// 0.8.790: a test server deleted eight hours earlier was still in the node
// list, and its unanswered readiness check stopped the rollout one node short.
$ago = function ($hours) { return gmdate('Y-m-d H:i:s', time() - (int)($hours * 3600)); };
$polled = function ($node, $hours) use ($ago) { $node->set('mgn_agent_last_poll', $ago($hours)); $node->save(); return $node; };
$words = 'apply_update,check_status,upgrade_preflight';
// Starts a rollout over the nodes, begun $hours ago, and passes its first node.
$passed_first = function (array $nodes, $hours = 0) use ($finish, $release, $ago) {
	$prior = StagedRollout::running();
	if ($prior) { StagedRolloutRunner::stop($prior, null); }
	$r = StagedRolloutRunner::start(array_map(function ($n) { return $n->key; }, $nodes), null);
	harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $r->key);
	if ($hours) { $r->set('srl_create_time', $ago($hours)); $r->save(); }
	$job = new ManagementJob($r->steps()[0]['job_id'], TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$finish($job, 'completed', srl_apply(array('version_after' => $release)));
	for ($i = 0; $i < 3; $i++) { StagedRolloutRunner::advance($r); $r->load(); }
	foreach ($r->steps() as $x) {
		foreach (array('job_id', 'preflight_job_id') as $k) {
			if (!empty($x[$k]) && (int)$x[$k] !== (int)$job->key) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $x[$k]); }
		}
	}
	return $r;
};

$r = $passed_first(array($mk('sgood'), $polled($mk('sgone', $words), 9), $mk('safter')));
$steps = $r->steps();
check($steps[1]['verdict'] === 'skipped' && empty($steps[1]['preflight_job_id']) && strpos($steps[1]['reason'], 'has not checked in since') !== false,
	'is skipped with the reason, and asked nothing', json_encode($steps[1]));
check($r->is_running() && !empty($steps[2]['job_id']), 'and the node after it is upgraded', json_encode($steps[2]));

$r = $passed_first(array($mk('sgood2'), $polled($mk('squiet', $words), 1)));
check(!empty($r->steps()[1]['preflight_job_id']), 'one silent for an hour is still asked', json_encode($r->steps()[1]));

$r = $passed_first(array($mk('sgood3'), $polled($mk('sfell', $words), 3)), 5);
check(!empty($r->steps()[1]['preflight_job_id']), 'one that fell silent after the rollout started is not passed over', json_encode($r->steps()[1]));

$mgr = $polled($mk('smgr', $words), 9);
$mgr->set('mgn_agent_server_manager', 'active'); $mgr->save();
$r = $passed_first(array($mk('sgood4'), $mgr));
check(!empty($r->steps()[1]['preflight_job_id']), 'nor is a management node, whose own nodes would miss the release', json_encode($r->steps()[1]));
StagedRolloutRunner::stop($r, null);

$r = StagedRolloutRunner::start(array($polled($mk('sfirst', $words), 9)->key, $mk('ssecond')->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $r->key);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $r->steps()[0]['preflight_job_id'] ?? 0);
check(!empty($r->steps()[0]['preflight_job_id']) && $r->steps()[1]['verdict'] === 'pending',
	'nor one that comes before the release has passed anywhere: the first node is there to try it', json_encode($r->steps()));
StagedRolloutRunner::stop($r, null);

// A halted rollout is taken up again from the Upgrades page, wherever its
// release is already published: a site that publishes for itself, and one its
// management node upgrades (which had no such form).
$page_src = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/views/admin/publish_upgrade.php'));
$from = strpos($page_src, 'if ($root_publish) {');
$own = strpos($page_src, '} elseif ($nothing_to_publish) {');
$after = $from === false ? false : strpos($page_src, "\n\t} else {", $from);
check($from !== false && $after !== false && strpos(substr($page_src, $from, $after - $from), '$rollout_only_form();') !== false,
	'a site upgraded by its management node offers the rollout with no publish once its release is published');
check($own !== false && strpos(substr($page_src, $own, 500), '$rollout_only_form();') !== false, 'and so does one with nothing new to publish');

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
$host->set('mgh_name', harness_fixture_name('SRL host'));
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
$t1->set('mgn_rollout_order', 2); $t1->save();
$t2->set('mgn_rollout_order', 1); $t2->save();
// r1 and r2 are containers on one Docker host; r3 is a machine of its own.
foreach (array($r1, $r2) as $n) { $n->set('mgn_mgh_managed_host_id', $host->key); $n->save(); }

$plan = StagedRolloutRunner::deploy_all_plan(array($mgr, $r1, $t2, $r2, $t1, $r3));
$ids = function (array $nodes) { return array_map(function ($n) { return (int)$n->key; }, $nodes); };
check($ids($plan['nodes']) === array((int)$t2->key, (int)$t1->key, (int)$mgr->key, (int)$r1->key, (int)$r2->key, (int)$r3->key),
	'the plan takes the nodes in their Deploy order, then the ones with none in the order they come', json_encode($ids($plan['nodes'])));
check($ids($plan['first']) === array((int)$t2->key) && count($plan['rest']) === 5, 'first is the first of them');
$said = StagedRolloutRunner::deploy_all_description($plan);
check(strpos($said, 'one node at a time, in this order: ' . $t2->get('mgn_name') . ', ' . $t1->get('mgn_name')) !== false && strpos($said, 'Left out') === false,
	'and the pages say so', $said);
$plan['first'] = array($t2, $t1);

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

// The same, met while a node's readiness check is still out: no apply was
// queued on it, so nothing is left to wait for and the rollout ends at once.
$applies_of = function ($node) {
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT count(*) FROM mjb_management_jobs
		WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'apply_update'");
	$q->execute(array($node->key));
	return (int)$q->fetchColumn();
};
$answer_ready = function ($id) {
	$job = new ManagementJob((int)$id, TRUE);
	$job->set('mjb_status', 'completed');
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->set('mjb_result', json_encode(array('read' => true, 'ok' => true, 'checks' => array(array('check' => 'files', 'ok' => true, 'reason' => 'ok')))));
	$job->save();
};
$with_check = 'apply_update,check_status,upgrade_preflight';
$n3 = $mk('newer3', $with_check);
$n4 = $mk('newer4');
$nc = StagedRolloutRunner::start(array($n3->key, $n4->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $nc->key);
$check_id = $step_of($nc, $n3)['preflight_job_id'] ?? 0;
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $check_id);
$nc->set('srl_release', $older);
$nc->save();
StagedRolloutRunner::advance($nc); $nc->load();
check($check_id && (string)$nc->get('srl_status') === StagedRollout::STATUS_HALTED && StagedRollout::running() === null,
	'a newer release while a node\'s readiness check is out ends the rollout on that tick, so the next can start', json_encode($nc->steps()));
check($step_of($nc, $n3)['verdict'] === 'skipped' && strpos($step_of($nc, $n3)['reason'], 'nothing was changed on it') !== false
	&& $step_of($nc, $n4)['verdict'] === 'skipped' && strpos((string)$nc->get('srl_halt_reason'), $release . ' was published here') !== false,
	'the node says nothing was changed on it, and the rollout says why it ended', json_encode($nc->steps()));
$answer_ready($check_id);
StagedRolloutRunner::advance($nc); StagedRolloutRunner::advance_all(); $nc->load();
check($applies_of($n3) === 0 && empty($step_of($nc, $n3)['job_id']), 'the check answering well afterwards leads to no apply');

$n5 = $mk('newer5', 'apply_update,check_status,page_probe');
$np = StagedRolloutRunner::start(array($n5->key), null, array(array('page' => '/', 'viewer' => 'anonymous')));
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $np->key);
$probe_ids = $step_of($np, $n5)['probes_before'] ?? array();
foreach ($probe_ids as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
$np->set('srl_release', $older);
$np->save();
StagedRolloutRunner::advance($np); $np->load();
check(count($probe_ids) === 1 && (string)$np->get('srl_status') === StagedRollout::STATUS_HALTED
	&& $step_of($np, $n5)['verdict'] === 'skipped' && $applies_of($n5) === 0,
	'and so with its page checks out before the apply', json_encode($np->steps()));

// A miss elsewhere in the stage while a readiness check is out: a good answer
// after the miss must not start an apply.
$n6 = $mk('newer6', $with_check);
$n7 = $mk('newer7');
$n7->set('mgn_host', '192.0.2.52');
$n7->save();
$nm = StagedRolloutRunner::start_stages(array(array((int)$n6->key, (int)$n7->key)), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $nm->key);
$check_id = $step_of($nm, $n6)['preflight_job_id'] ?? 0;
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $check_id);
$finish($job_of($nm, $n7), 'completed', srl_apply(array('version_after' => $release, 'outcome' => 'failed')));
$set = $nm->steps();
usort($set, function ($a, $b) use ($n7) { return (int)((int)$b['node_id'] === (int)$n7->key) <=> (int)((int)$a['node_id'] === (int)$n7->key); });
$nm->set_steps($set);
$nm->save();
$answer_ready($check_id);
StagedRolloutRunner::advance($nm); $nm->load();
check($check_id && (string)$nm->get('srl_status') === StagedRollout::STATUS_HALTED && $applies_of($n6) === 0
	&& $step_of($nm, $n6)['verdict'] === 'skipped' && $step_of($nm, $n7)['verdict'] === 'failed',
	'a failed node ends the rollout without starting the one beside it whose check just passed', json_encode($nm->steps()));

$n8 = $mk('newer8', $with_check);
$nx = StagedRolloutRunner::start(array($n8->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $nx->key);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $step_of($nx, $n8)['preflight_job_id'] ?? 0);
StagedRolloutRunner::stop($nx, null); $nx->load();
check((string)$nx->get('srl_status') === StagedRollout::STATUS_STOPPED && $step_of($nx, $n8)['verdict'] === 'skipped',
	'Stop during a readiness check leaves no step reading as running', json_encode($nx->steps()));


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

// ---------------------------------------------------------------------------
section('A management node in the usual stages republishes and rolls out to its own nodes');

$words = 'apply_update,check_status,request_publish,rollout_status';
$stop_running = function () { $x = StagedRollout::running(); if ($x) { StagedRolloutRunner::stop($x, null); } };
$mkmgr = function ($suffix, $primitives) use ($mk) {
	$n = $mk($suffix, $primitives);
	$n->set('mgn_agent_server_manager', 'active');
	$n->save();
	$n->load();
	return $n;
};
$done = function ($job, array $result, $status = 'completed') {
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$job->set('mjb_status', $status);
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->set('mjb_result', json_encode($result));
	$job->save();
};
$tick = function ($r) { StagedRolloutRunner::advance($r); $r->load(); return $r->steps()[0]; };
$begin = function ($node) use ($stop_running, $finish, $release, $tick) {
	$stop_running();
	$r = StagedRolloutRunner::start_stages(array(array($node->key)), null, array(), true);
	harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $r->key);
	$job = new ManagementJob($r->steps()[0]['job_id'], TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$finish($job, 'completed', srl_apply(array('version_after' => $release)));
	return $r;
};

$pm = $mkmgr('passon', $words);
$r = $begin($pm);
check(!empty($r->steps()[0]['pass_on']), 'its step is marked to pass the release on');
$st = $tick($r);
check($st['verdict'] === 'running' && !empty($st['publish_job_id']), 'a good apply does not pass the step yet: it is asked to republish', json_encode($st));
$ask_job = new ManagementJob($st['publish_job_id'], TRUE);
check((string)$ask_job->get('mjb_job_type') === 'request_publish', 'the ask is a request_publish job');
$built = JobCommandBuilder::build_request_publish($pm, 'all');
check($built === array('primitive' => 'request_publish', 'params' => array('deploy' => 'all')), 'which carries one word and nothing else', json_encode($built));
$threw = '';
try { JobCommandBuilder::build_request_publish($pm, 'everything'); } catch (Exception $e) { $threw = $e->getMessage(); }
check($threw !== '', 'and only none, first or all');
$st = $tick($r);
check($st['verdict'] === 'running' && empty($st['asked_at']), 'while the ask is not taken, the step waits');
$done($ask_job, array('read' => true, 'ok' => true, 'version' => $release, 'published' => 'requested'));
$st = $tick($r);
check($st['verdict'] === 'running' && !empty($st['asked_at']) && !empty($st['status_job_id']), 'once it took the ask, it is asked where its own rollout stands', json_encode($st));
$status_job = new ManagementJob($st['status_job_id'], TRUE);
check((string)$status_job->get('mjb_job_type') === 'rollout_status', 'with a rollout_status job');
$done($status_job, array('read' => true, 'status' => 'running', 'passed' => 1, 'failed' => 0, 'skipped' => 0, 'left_out' => 0, 'reason' => ''));
$st = $tick($r);
check($st['verdict'] === 'running' && strpos($st['reason'], '1 upgraded') !== false && (int)$st['status_job_id'] === (int)$status_job->key,
	'a rollout running there is waited for, and not asked after again at once', json_encode($st));
$steps = $r->steps(); $steps[0]['status_asked_at'] = time() - 119; $steps[0]['asked_at'] = time() - 7200; $r->set_steps($steps); $r->save();
$st = $tick($r);
check($st['verdict'] === 'running' && (int)$st['status_job_id'] !== (int)$status_job->key, 'it is asked again at the second tick after, and a rollout running there is waited for however long');
$done(new ManagementJob($st['status_job_id'], TRUE), array('read' => true, 'status' => 'completed', 'passed' => 2, 'failed' => 0, 'skipped' => 1, 'left_out' => 1, 'reason' => ''));
$st = $tick($r);
check($st['verdict'] === 'passed' && strpos($st['reason'], '2 upgraded, 1 skipped, 1 left out') !== false, 'completed there passes the step, with the counts shown', json_encode($st));
$r->load();
check((string)$r->get('srl_status') === StagedRollout::STATUS_COMPLETED, 'and the rollout completes');

// Its own rollout halts: the step fails and the manager's rollout halts.
$ph = $mkmgr('passhalt', $words);
$r = $begin($ph);
$st = $tick($r);
$done(new ManagementJob($st['publish_job_id'], TRUE), array('read' => true, 'ok' => true, 'version' => $release, 'published' => 'requested'));
$st = $tick($r);
$done(new ManagementJob($st['status_job_id'], TRUE), array('read' => true, 'status' => 'halted', 'passed' => 3, 'failed' => 1, 'skipped' => 0, 'left_out' => 0, 'reason' => 'node_failed'));
$st = $tick($r); $r->load();
check($st['verdict'] === 'failed' && strpos($st['reason'], 'an upgrade failed on one of its nodes') !== false
	&& (string)$r->get('srl_status') === StagedRollout::STATUS_HALTED, 'a rollout halted there fails the step and halts this one', json_encode($st));

// It refuses the ask, or names another release.
$pr = $mkmgr('passrefuse', $words);
$r = $begin($pr);
$st = $tick($r);
$done(new ManagementJob($st['publish_job_id'], TRUE), array('read' => true, 'ok' => false, 'version' => '', 'published' => '', 'reason' => 'nothing_to_publish'), 'failed');
$st = $tick($r);
check($st['verdict'] === 'failed' && strpos($st['reason'], 'refused to republish: it does not run the release it received') !== false, 'a refused ask fails the step, saying why in the node\'s word', json_encode($st));
$pv = $mkmgr('passother', $words);
$r = $begin($pv);
$st = $tick($r);
$done(new ManagementJob($st['publish_job_id'], TRUE), array('read' => true, 'ok' => true, 'version' => '0.0.1', 'published' => 'requested'));
$st = $tick($r);
check($st['verdict'] === 'failed' && strpos($st['reason'], 'not ' . $release) !== false, 'a node republishing an older release than the rollout\'s fails the step', json_encode($st));

// Asked and not started is the node's to end; no rollout of the release at all, or no readable answer, fails after thirty minutes of it.
$ps = $mkmgr('passsilent', $words);
$r = $begin($ps);
$st = $tick($r);
$done(new ManagementJob($st['publish_job_id'], TRUE), array('read' => true, 'ok' => true, 'version' => $release, 'published' => 'requested'));
$st = $tick($r);
$done(new ManagementJob($st['status_job_id'], TRUE), array('read' => true, 'status' => 'pending', 'passed' => 0, 'failed' => 0, 'skipped' => 0, 'left_out' => 0, 'reason' => ''));
$steps = $r->steps(); $steps[0]['asked_at'] = time() - 3 * 3600; $r->set_steps($steps); $r->save();
$st = $tick($r);
check($st['verdict'] === 'running', 'asked and not yet started is waited for, past thirty minutes: the node ends its own ask', json_encode($st));
// Hours in, with the node's rollout last heard running a moment ago, one status job fails: not a failure of the step.
$steps = $r->steps(); $steps[0]['status_asked_at'] = time() - 700; $r->set_steps($steps); $r->save();
$st = $tick($r);
$done(new ManagementJob($st['status_job_id'], TRUE), array('read' => true, 'status' => 'running', 'passed' => 4, 'failed' => 0, 'skipped' => 0, 'left_out' => 0, 'reason' => ''));
$st = $tick($r);
check(!empty($st['heard_at']), 'when the node says its rollout is under way, that is kept as the last time it was heard');
$steps = $r->steps(); $steps[0]['status_asked_at'] = time() - 700; $r->set_steps($steps); $r->save();
$st = $tick($r);
$done(new ManagementJob($st['status_job_id'], TRUE), array(), 'failed');
$st = $tick($r);
check($st['verdict'] === 'running', 'one status job that fails hours in does not fail the step: silence is counted from when the node was last heard', json_encode($st));
$steps = $r->steps(); $steps[0]['heard_at'] = time() - 31 * 60; $steps[0]['asked_at'] = time() - 3 * 3600; $r->set_steps($steps); $r->save();
$st = $tick($r);
check($st['verdict'] === 'failed' && strpos($st['reason'], 'has not said where its own rollout stands') !== false, 'thirty minutes of nothing readable does', json_encode($st));

// Another step fails while a node is passing the release on: the rollout halts without waiting for that node's own rollout.
$stop_running();
$pw = $mkmgr('passwait', $words);
$plain = $mk('passplain');
$r = StagedRolloutRunner::start_stages(array(array($pw->key, $plain->key)), null, array(), true);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $r->key);
$by_node = function ($r, $node) { foreach ($r->steps() as $x) { if ((int)$x['node_id'] === (int)$node->key) { return $x; } } return null; };
StagedRolloutRunner::advance($r); $r->load();
$jw = new ManagementJob($by_node($r, $pw)['job_id'], TRUE); harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $jw->key);
$finish($jw, 'completed', srl_apply(array('version_after' => $release)));
StagedRolloutRunner::advance($r); $r->load();
StagedRolloutRunner::advance($r); $r->load();
check(!empty($by_node($r, $pw)['publish_job_id']) && !empty($by_node($r, $plain)['job_id']),
	'a node passing the release on holds no machine: the other node of its stage, on the same machine, is started', json_encode($r->steps()));
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $by_node($r, $pw)['publish_job_id']);
$jp = new ManagementJob($by_node($r, $plain)['job_id'], TRUE); harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $jp->key);
$finish($jp, 'failed', srl_apply(array('outcome' => 'failed')));
StagedRolloutRunner::advance($r); $r->load();
StagedRolloutRunner::advance($r); $r->load();
$sw = $by_node($r, $pw);
check((string)$r->get('srl_status') === StagedRollout::STATUS_HALTED && $sw['verdict'] === 'skipped' && strpos($sw['reason'], 'carries on there') !== false,
	'the rollout ends halted at once, and the step says the node\'s own rollout carries on there', json_encode($sw));

// Its agent has not the words yet: it replaces itself from the release, so the step waits, then fails.
$pa = $mkmgr('passold', 'apply_update,check_status');
$r = $begin($pa);
$st = $tick($r);
check($st['verdict'] === 'running' && empty($st['publish_job_id']) && strpos($st['reason'], 'waiting for its agent') !== false, 'an agent without the words is waited for', json_encode($st));
$steps = $r->steps(); $steps[0]['pass_on_since'] = time() - 16 * 60; $r->set_steps($steps); $r->save();
$st = $tick($r);
check($st['verdict'] === 'failed' && strpos($st['reason'], 'cannot be asked to republish') !== false, 'and the step fails after fifteen minutes', json_encode($st));

// In an order given by hand a management node is upgraded and nothing more.
$stop_running();
$rh = StagedRolloutRunner::start(array($pm->key), null);
harness_register_row('srl_staged_rollouts', 'srl_staged_rollout_id', $rh->key);
check(empty($rh->steps()[0]['pass_on']), 'a rollout in an order given by hand does not ask a management node to republish');
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $rh->steps()[0]['job_id']);
StagedRolloutRunner::stop($rh, null);

section('What a management node says of its own rollout');
$ans = function ($req, $roll) { return RolloutReport::answer('9.9.2', $req, $roll); };
check($ans(null, null)['status'] === 'none' && $ans(array('version' => '9.9.1', 'asked_at' => 1), null)['status'] === 'none', 'no ask for that release: none');
check($ans(array('version' => '9.9.2', 'asked_at' => 1), null)['status'] === 'pending', 'asked, not started: pending');
$a = $ans(array('version' => '9.9.2', 'asked_at' => 1, 'outcome' => 'refused', 'reason' => 'x'), null);
check($a['status'] === 'halted' && $a['reason'] === 'refused', 'an ask that could not start: halted, refused');
check($ans(array('version' => '9.9.2', 'asked_at' => 1, 'outcome' => 'empty'), null)['status'] === 'completed', 'no node of its own: completed, nothing to do');
$steps3 = array(array('verdict' => 'passed', 'name' => 'customer-a'), array('verdict' => 'failed', 'name' => 'customer-b', 'reason' => 'secret text'), array('verdict' => 'skipped'));
$a = $ans(array('version' => '9.9.2', 'asked_at' => 1, 'outcome' => 'started', 'rollout_id' => 1, 'left_out' => 2), array('status' => 'halted', 'steps' => $steps3));
check($a === array('status' => 'halted', 'passed' => 1, 'failed' => 1, 'skipped' => 1, 'left_out' => 2, 'reason' => 'node_failed'), 'a halted rollout: counts and a reason word', json_encode($a));
check(strpos(json_encode($a), 'customer') === false && strpos(json_encode($a), 'secret') === false, 'no node name and no free text is in the answer');
check($ans(array('version' => '9.9.2', 'asked_at' => 1, 'outcome' => 'started', 'rollout_id' => 1), array('status' => 'stopped', 'steps' => array()))['reason'] === 'stopped', 'stopped there: halted, stopped');
$req = array('version' => '9.9.2', 'asked_at' => 1, 'stages' => 'all');
check(RolloutReport::ask_stands($req, '9.9.2', 'pending') && RolloutReport::ask_stands($req, '9.9.2', 'running'), 'asked again while waiting or running, the ask stands');
check(!RolloutReport::ask_stands($req, '9.9.2', 'halted'), 'a retry after a halt is a new ask, so it can run');
check(!RolloutReport::ask_stands(array('stages' => 'first') + $req, '9.9.2', 'running', 'all') && !RolloutReport::ask_stands(array('stages' => 'first') + $req, '9.9.2', 'completed', 'all'),
	'an ask made for the first stage alone never stands for all: a manager is not told every node took a release most never got');
check(RolloutReport::ask_stands($req, '9.9.2', 'running', 'first') && RolloutReport::ask_stands(array('stages' => 'first') + $req, '9.9.2', 'running', 'first'), 'an ask for all, or for the same stage, covers an ask for the first');
check(!RolloutReport::ask_stands($req, '9.9.2', 'completed') && !RolloutReport::ask_stands($req, '9.9.2', 'halted') && !RolloutReport::ask_stands($req, '9.9.3', 'running')
	&& !RolloutReport::ask_stands(null, '9.9.2', 'none'), 'one that is over, or for another release, is replaced: a second rollout never reads the first one\'s answer');
$kept = RolloutReport::from_output("noise\n" . '{"status":"completed","passed":3,"failed":0,"skipped":"x","left_out":-1,"reason":"<b>hi</b>","names":["a"]}' . "\n");
check($kept === array('read' => true, 'status' => 'completed', 'passed' => 3, 'failed' => 0, 'skipped' => 0, 'left_out' => 0, 'reason' => 'other'),
	'the manager holds a node\'s answer to its words and whole numbers', json_encode($kept));
check(RolloutReport::from_output('{"status":"winning","passed":1,"failed":0}')['read'] === false && RolloutReport::from_output('')['read'] === false, 'a status outside the list is not an answer');
$took = RolloutReport::request_from_output('{"ok":true,"version":"9.9.2","published":"requested","deploy":"all"}');
check($took === array('read' => true, 'ok' => true, 'version' => '9.9.2', 'published' => 'requested', 'reason' => ''), 'the ask\'s answer is read', json_encode($took));
check(RolloutReport::request_from_output('{"ok":"yes","version":"9.9.2; rm","reason":"see host.example"}') === array('read' => true, 'ok' => false, 'version' => '', 'published' => '', 'reason' => 'other'), 'and held to its shape: a reason outside the list is other');
check(RolloutReport::request_from_output('{"ok":false,"published":"","reason":"nothing_to_publish","error":"This site is managed by host.example"}')['reason'] === 'nothing_to_publish', 'a refusal\'s word is kept, its sentence is not');
check(RolloutReport::refusal_word(new Exception('x', 1)) === 'writes_own_releases' && RolloutReport::refusal_word(new Exception('x')) === 'other', 'each refusal has its word');
$a = RolloutReport::answer('9.9.2', array('version' => '9.9.2', 'asked_at' => 1, 'outcome' => 'refused', 'left_out' => 3), null);
check($a['status'] === 'halted' && $a['left_out'] === 3, 'an ask refused because every node was left out says how many');

harness_finish();
