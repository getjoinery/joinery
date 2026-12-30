<?php
/** @joinery-test
 * name: apply_and_publish
 * tier: db
 * env: dev-only
 * needs: []
 */

/**
 * Apply and publish (ApplyAndPublish): the apply is queued with the publish
 * that follows it recorded on the job; once the apply has finished, a good
 * apply queues the publish of the version the node reached, once, and a bad
 * one is refused with the gate's reason. Nothing is published while the
 * apply runs.
 *
 * The fixture jobs are dated outside ApplyAndPublish::WINDOW_HOURS, so the
 * scheduled task's scan (advanceAll) never picks them up while the test
 * drives advance() directly.
 *
 * @version 1.8 - publishUnderWay(): what the Upgrades page says of a publish queued or running
 * @version 1.7 - the site that writes new release numbers has its agent build itself first: the agent job is made
 *                ahead of the publish, once; a site that republishes, and an agent without the word, get the
 *                publish alone; the Update agent button's own job; a re-run of either goes through the same door;
 *                the agent job's claim budget is above the agent's timeout
 * @version 1.6 - the release it makes is rolled back: another suite read it as the newest one
 * @version 1.5 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.4 - the node is this management node itself: another node is refused (a management node upgrades
 *                another node but does not publish for it)
 * @version 1.3 - one publish at a time: a second is refused while the first is queued (createPublishJob)
 * @version 1.2 - publishedHere(): a version already released here is not offered again
 * @version 1.1 - followUp() gives the started publish's own status
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('AAP'));
$node->set('mgn_slug', 'harnessaap-' . bin2hex(random_bytes(2)));
$node->set('mgn_host', '192.0.2.51');
$node->set('mgn_web_root', '/var/www/html/aap/public_html');
$node->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
$node->set('mgn_agent_version', AgentVocabulary::FLOOR);
$node->set('mgn_agent_primitives', 'apply_update,publish_upgrade,check_status');
$node->set('mgn_agent_server_manager', 'active');
// This management node itself: the only node it publishes (ApplyAndPublish::request()).
// Run as a site that republishes what it received, in memory only: a site that
// writes its own releases is first asked to have its work committed, which the
// shared working tree this runs in never promises.
harness_set_setting_mem('root_node', 'harness-origin.invalid');
harness_set_setting_mem('upgrade_received_version', DeploymentHelper::runningVersion());
$node->set('mgn_site_url', rtrim((string)LibraryFunctions::get_absolute_url(), '/'));
$node->save();
$node->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);

$apply_result = function (array $over = array()) {
	return array_replace_recursive(array(
		'version_before' => '0.8.899', 'version_after' => '0.8.900', 'self_updated' => false, 'outcome' => 'completed',
		'migrations' => array(), 'schema_changes' => array(), 'plugins' => array(),
		'deploy_tier' => array('verdict' => 'passed', 'failed_tests' => array()),
		'rolled_back' => array('rolled_back' => false, 'step' => null, 'schema_ahead_of_code' => false),
		'duration_seconds' => 80,
	), $over);
};

/** An apply job Apply and publish queued, moved to $status with $apply as its result. */
$finished = function ($status, $apply, $error = '') use ($node) {
	$job = ApplyAndPublish::request($node, "- Better things\n- Faster things", '0.8.900', false, null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$job->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - (ApplyAndPublish::WINDOW_HOURS + 1) * 3600));
	$job->set('mjb_status', $status);
	$job->set('mjb_error_message', $error !== '' ? $error : null);
	$job->set('mjb_result', json_encode(array('probed' => true, 'apply' => $apply)));
	$job->save();
	return $job;
};

// ---------------------------------------------------------------------------
section('The request');

foreach (array(array('', '0.8.900', 'carries release notes'), array('notes', 'latest', 'not known')) as $c) {
	$threw = '';
	try { ApplyAndPublish::request($node, $c[0], $c[1], false, null); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, $c[2]) !== false, 'refused before anything is queued: ' . $c[2], $threw);
}

$other = new ManagedNode(NULL);
foreach (array('mgn_name' => harness_fixture_name('AAP other'), 'mgn_slug' => 'harnessaap-o-' . bin2hex(random_bytes(2)),
		'mgn_host' => '192.0.2.52', 'mgn_web_root' => '/var/www/html/aapo/public_html',
		'mgn_agent_public_key' => base64_encode(random_bytes(32)), 'mgn_agent_version' => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'apply_update,publish_upgrade,check_status', 'mgn_agent_server_manager' => 'active',
		'mgn_site_url' => 'https://harness-aap-other.invalid') as $k => $v) {
	$other->set($k, $v);
}
$other->save();
$other->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $other->key);
foreach (array('request' => function () use ($other) { ApplyAndPublish::request($other, '- Notes', '0.8.900', false, null); },
		'publish' => function () use ($other) { ApplyAndPublish::queuePublish($other, array('release_notes' => '- Notes'), false, null); })
		as $what => $call) {
	$threw = '';
	try { $call(); } catch (Exception $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'publishes its own releases') !== false,
		"another node's $what is refused: a management node upgrades it but does not publish for it", $threw);
}

$job = ApplyAndPublish::request($node, '  - Better things  ', '0.8.900', true, null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
$then = ApplyAndPublish::followUp($job);
check($job->get('mjb_job_type') === 'apply_update' && (string)$job->get('mjb_status') === 'pending',
	'an apply is queued on the node', $job->get('mjb_job_type') . ' ' . $job->get('mjb_status'));
check(is_array($then) && $then['release_notes'] === '- Better things' && $then['target'] === '0.8.900'
	&& $then['deploy_all'] === true && !isset($then['outcome']),
	'the publish to follow is recorded on it, with deploy to all', json_encode($then));
check(strpos((string)$job->get('mjb_commands'), 'Better things') === false,
	'nothing about the publish is sent to the node with the apply');

check(ApplyAndPublish::advance($job) === false && !isset(ApplyAndPublish::followUp($job)['outcome']),
	'while the apply has not finished nothing is published and nothing recorded');

// ---------------------------------------------------------------------------
section('A good apply is followed by its publish, once');

$good = $finished('completed', $apply_result(array('version_after' => '0.8.901')));
check(ApplyAndPublish::advance($good) === true, 'a completed, good apply queues the publish');
$then = ApplyAndPublish::followUp($good);
$publish = new ManagementJob((int)($then['publish_job_id'] ?? 0), TRUE);
if ($publish->key) {
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $publish->key);
}
$pp = StagedRolloutRunner::job_params($publish);
check(($then['outcome'] ?? '') === 'started' && ($then['version'] ?? '') === '0.8.901',
	'the apply job records the publish it started and the version', json_encode($then));
check($publish->get('mjb_job_type') === 'publish_upgrade' && (int)$publish->get('mjb_mgn_managed_node_id') === (int)$node->key
	&& ($pp['version'] ?? '') === '0.8.901' && ($pp['notes'] ?? '') === "- Better things\n- Faster things",
	'the publish is of the version the node reached, with the notes, on the same node', json_encode($pp));
check(ApplyAndPublish::advance($good) === false, 'an apply starts its publish once');
check(($then['publish_status'] ?? '') !== '' && $then['publish_status'] === (string)$publish->get('mjb_status'),
	'the apply job says where its publish stands', json_encode($then));
// A second publish while this one is queued: Publish pressed twice (0.8.662).
$again_params = array('release_notes' => '- Again', 'major' => 0, 'minor' => 8, 'patch' => 902);
$threw = '';
try {
	$second = ApplyAndPublish::createPublishJob($node, JobCommandBuilder::build_publish_upgrade($node, $again_params), $again_params, null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $second->key);
} catch (Exception $e) {
	$threw = $e->getMessage();
}
check(strpos($threw, 'already under way (job #' . (int)$publish->key . ')') !== false,
	'a second publish is refused while the first is queued, naming it', $threw);
// The Upgrades page shows it: a rollout has no record until its release is out.
$way = ApplyAndPublish::publishUnderWay($node);
check(($way['job_id'] ?? 0) === (int)$publish->key && $way['version'] === '0.8.901' && $way['status'] === (string)$publish->get('mjb_status')
	&& strpos($way['since'], 'queued ') === 0, 'the publish under way is named, with its version and since when it waits', json_encode($way));
check($way['then'] === 'No node was ticked, so nothing is upgraded after it.', '  and that nothing is rolled out after it', $way['then']);
$kept_params = $publish->get('mjb_parameters');
$publish->set('mjb_parameters', json_encode(array('deploy_all' => true, 'deploy_stages' => array((int)$other->key, -1)) + $pp));
$publish->set('mjb_status', 'running');
$publish->set('mjb_started_time', gmdate('Y-m-d H:i:s'));
$publish->save();
$way = ApplyAndPublish::publishUnderWay($node);
check($way['status'] === 'running' && strpos($way['since'], 'started ') === 0
	&& $way['then'] === StagedRolloutRunner::deploy_all_description(StagedRolloutRunner::plan_of_publish(StagedRolloutRunner::job_params($publish)), false),
	'one with nodes ticked says since when it runs, and what it rolls out afterwards', json_encode($way));
// A fixture is never in the plan by itself, so the nodes are handed to it.
$planned = function (array $params) use ($node, $other) {
	return array_map(function ($n) { return (int)$n->key; }, StagedRolloutRunner::plan_of_publish($params, array($node, $other))['nodes']);
};
check($planned(StagedRolloutRunner::job_params($publish)) === array((int)$other->key), '  the node ticked, and not the other',
	json_encode($planned(StagedRolloutRunner::job_params($publish))));
check($planned(array('deploy_all' => true)) === array((int)$node->key, (int)$other->key), '  both when all were asked for',
	json_encode($planned(array('deploy_all' => true))));
$publish->set('mjb_parameters', is_string($kept_params) ? $kept_params : json_encode($kept_params));
$publish->set('mjb_status', 'completed');
$publish->save();
check((ApplyAndPublish::followUp($good)['publish_status'] ?? null) === 'completed', 'and follows it to completed');
check(ApplyAndPublish::publishUnderWay($node) === null, 'a finished publish is under way no longer');
$after = ApplyAndPublish::createPublishJob($node, JobCommandBuilder::build_publish_upgrade($node, $again_params), $again_params, null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $after->key);
check($after->get('mjb_job_type') === 'publish_upgrade', 'once it has finished, the next publish is queued');
$after->set('mjb_status', 'cancelled');
$after->save();

check(ApplyAndPublish::followUp($publish) === null, 'a publish job is followed by nothing');

// ---------------------------------------------------------------------------
section('The site that writes new release numbers has its agent build itself first');

// With no budget of its own the job gets the general one, which is the
// agent's fifteen minutes to the second: a build that took them all would be
// failed as lost while its result was on the way, and the publish queued
// behind it would go to an agent that is about to be replaced.
check(ManagementJob::PRIMITIVE_CLAIM_BUDGETS['build_own_agent'] > 15 * 60,
	'the agent job\'s claim budget is above the agent\'s fifteen-minute timeout');

// The publish command is built while this site still republishes (a site that
// writes its own releases is first asked to have its work committed); what is
// under test is which jobs createPublishJob() then makes.
$built_publish = JobCommandBuilder::build_publish_upgrade($node, $again_params);
$own_address = (string)Globalvars::get_instance()->get_setting('webDir');
$writes_new = function ($yes) use ($own_address) {
	harness_set_setting_mem('root_node', $yes ? $own_address : 'harness-origin.invalid');
};
$offers = function ($yes) use ($node) {
	$node->set('mgn_agent_primitives', 'apply_update,publish_upgrade,check_status' . ($yes ? ',build_own_agent' : ''));
	$node->save();
};
$jobs_of = function ($type) use ($node) {
	$ids = array();
	foreach (new MultiManagementJob(array('node_id' => (int)$node->key, 'job_type' => $type)) as $j) { $ids[] = (int)$j->key; }
	sort($ids);
	return $ids;
};
$refusal = function (callable $fn) {
	try { $fn(); } catch (Exception $e) { return $e->getMessage(); }
	return '';
};
$publish_now = function () use ($node, $built_publish, $again_params) {
	$job = ApplyAndPublish::createPublishJob($node, $built_publish, $again_params, null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	return $job;
};
$end = function ($job, $status = 'cancelled') {
	$job->set('mjb_status', $status);
	$job->save();
};
$publishes_before = count($jobs_of('publish_upgrade'));

// A site that passes on the release it received takes its agent from that
// release, whatever its agent could do.
$writes_new(false);
$offers(true);
check(!DeploymentHelper::mayMintReleaseVersion() && !JobCommandBuilder::can_build_own_agent($node),
	'a site that republishes is not offered the agent build, though its agent has the word');
check(strpos($refusal(function () use ($node) { JobCommandBuilder::build_build_own_agent($node); }), 'passes on the release it received') !== false
	&& strpos($refusal(function () use ($node) { ApplyAndPublish::queueAgentUpdate($node, null); }), 'passes on the release it received') !== false,
	'and the builder and the button refuse it there, saying why');
$p_received = $publish_now();
check($jobs_of('build_own_agent') === array() && !isset(StagedRolloutRunner::job_params($p_received)['after_agent_update'])
	&& ApplyAndPublish::agentUpdateAhead($p_received) === null,
	'its publish is the publish job alone');
$end($p_received);

// The site that writes new numbers, with an agent from before the word.
$writes_new(true);
$offers(false);
check(DeploymentHelper::mayMintReleaseVersion(), 'the fixture now stands as the site that writes new release numbers');
check(!JobCommandBuilder::can_build_own_agent($node)
	&& strpos($refusal(function () use ($node) { JobCommandBuilder::build_build_own_agent($node); }), 'cannot build itself yet') !== false,
	'an agent that does not report the word is not asked for it');
$p_old_agent = $publish_now();
check($jobs_of('build_own_agent') === array() && ApplyAndPublish::agentUpdateAhead($p_old_agent) === null,
	'and its publish is the publish job alone');
$end($p_old_agent);

// The same site once its agent has the word: the agent job first.
$offers(true);
check(JobCommandBuilder::can_build_own_agent($node)
	&& JobCommandBuilder::build_build_own_agent($node) === array('primitive' => 'build_own_agent', 'params' => array()),
	'with the word, the agent build is a name and nothing else');
$p_first = $publish_now();
$agent_ids = $jobs_of('build_own_agent');
foreach ($agent_ids as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
$agent_job = $agent_ids ? new ManagementJob($agent_ids[0], TRUE) : null;
$agent_cmd = $agent_job ? json_decode((string)$agent_job->get('mjb_commands'), true) : array();
check(count($agent_ids) === 1 && $agent_ids[0] < (int)$p_first->key && $agent_job->get('mjb_status') === 'pending'
	&& ($agent_cmd['primitive'] ?? '') === 'build_own_agent' && empty($agent_cmd['params']),
	'a publish makes the agent job ahead of itself: a node\'s jobs are handed out oldest first', json_encode(array($agent_ids, (int)$p_first->key, $agent_cmd)));
check((int)(StagedRolloutRunner::job_params($p_first)['after_agent_update'] ?? 0) === ($agent_ids[0] ?? -1)
	&& ApplyAndPublish::agentUpdateAhead($p_first) === array('job_id' => $agent_ids[0] ?? -1, 'status' => 'pending')
	&& ($agent_job === null || ApplyAndPublish::agentUpdateAhead($agent_job) === null),
	'the publish job names the agent job it follows, and where that stands');
$sent = json_decode((string)$p_first->get('mjb_commands'), true);
check(!isset($sent['params']['after_agent_update']) && ($sent['primitive'] ?? '') === 'publish_upgrade',
	'which is the plane\'s own note: the node is not sent it', json_encode($sent['params'] ?? null));

// Pressed twice: neither job is made a second time.
$said = $refusal(function () use ($publish_now) { $publish_now(); });
check(strpos($said, 'already under way (job #' . (int)$p_first->key . ')') !== false
	&& $jobs_of('build_own_agent') === $agent_ids && count($jobs_of('publish_upgrade')) === $publishes_before + 3,
	'a second press of Publish makes neither job', $said);
$said = $refusal(function () use ($node) {
	$j = ApplyAndPublish::queueAgentUpdate($node, null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
});
check(strpos($said, 'agent update is already under way (job #' . ($agent_ids[0] ?? -1) . ')') !== false && $jobs_of('build_own_agent') === $agent_ids,
	'and Update agent is refused while one is queued, naming it', $said);

// A publish made while an agent job is still waiting follows that one.
$end($p_first);
$p_follows = $publish_now();
check($jobs_of('build_own_agent') === $agent_ids
	&& (int)(StagedRolloutRunner::job_params($p_follows)['after_agent_update'] ?? 0) === ($agent_ids[0] ?? -1),
	'a publish made while an agent job waits follows that job and makes no second one');
$end($p_follows);

// The agent job over, however it ended: the next publish makes its own, and
// the button works by itself.
if ($agent_job) { $end($agent_job, 'failed'); }
check((ApplyAndPublish::agentUpdateAhead($p_follows)['status'] ?? '') === 'failed', 'the publish job\'s note follows the agent job to its end');
$button = ApplyAndPublish::queueAgentUpdate($node, null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $button->key);
check($button->get('mjb_job_type') === 'build_own_agent' && count($jobs_of('build_own_agent')) === 2
	&& count($jobs_of('publish_upgrade')) === $publishes_before + 4,
	'Update agent makes the agent job alone: no publish, no release');
$end($button, 'completed');
$p_next = $publish_now();
$now_ids = $jobs_of('build_own_agent');
foreach ($now_ids as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
check(count($now_ids) === 3 && (int)(StagedRolloutRunner::job_params($p_next)['after_agent_update'] ?? 0) === end($now_ids)
	&& end($now_ids) < (int)$p_next->key,
	'once the earlier agent jobs are over, the next publish makes its own ahead of itself', json_encode($now_ids));
$end($p_next);
$end(new ManagementJob(end($now_ids), TRUE));

// Re-run, on a job's page, is a press of the same button, through the same door.
$rerun = $p_next->rerun(null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $rerun->key);
$rerun_agents = $jobs_of('build_own_agent');
foreach ($rerun_agents as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
check(count($rerun_agents) === 4 && end($rerun_agents) !== end($now_ids) && end($rerun_agents) < (int)$rerun->key
	&& (int)(StagedRolloutRunner::job_params($rerun)['after_agent_update'] ?? 0) === end($rerun_agents),
	'a re-run of a publish has the agent build itself first, and follows that job, not the one the original followed',
	json_encode(array($rerun_agents, StagedRolloutRunner::job_params($rerun))));
check(json_decode((string)$rerun->get('mjb_commands'), true)['params'] == json_decode((string)$p_next->get('mjb_commands'), true)['params']
	&& $rerun->get('mjb_job_type') === 'publish_upgrade' && $rerun->get('mjb_status') === 'pending',
	'and sends the node what the original sent');
$said = '';
try {
	$twice = $p_next->rerun(null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $twice->key);
} catch (ManagementJobException $e) {
	$said = $e->getMessage();
}
check(strpos($said, 'already under way (job #' . (int)$rerun->key . ')') !== false && $jobs_of('build_own_agent') === $rerun_agents,
	'a re-run beside a publish under way is refused in the words the job page shows, and makes neither job', $said);
$agent_now = new ManagementJob(end($rerun_agents), TRUE);
$said = '';
try {
	$twice = $agent_now->rerun(null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $twice->key);
} catch (ManagementJobException $e) {
	$said = $e->getMessage();
}
check(strpos($said, 'agent update is already under way (job #' . (int)$agent_now->key . ')') !== false && $jobs_of('build_own_agent') === $rerun_agents,
	'a re-run of the agent job is refused while one is queued', $said);
// The publish under way is asked about before the agent job is made: with the
// earlier agent job over, a press beside that publish still makes neither.
$end($agent_now, 'completed');
$said = $refusal(function () use ($publish_now) { $publish_now(); });
check(strpos($said, 'already under way (job #' . (int)$rerun->key . ')') !== false && $jobs_of('build_own_agent') === $rerun_agents,
	'a press beside a publish under way makes no agent job, though the agent job before it is over', $said);
$end($rerun);
$agent_again = $agent_now->rerun(null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $agent_again->key);
check($agent_again->get('mjb_job_type') === 'build_own_agent' && count($jobs_of('build_own_agent')) === 5,
	'and makes one once that is over');
$end($agent_again);
// Where the site passes on the release it received, a re-run is the publish alone.
$writes_new(false);
$rr = $rerun->rerun(null);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $rr->key);
check(!isset(StagedRolloutRunner::job_params($rr)['after_agent_update']) && count($jobs_of('build_own_agent')) === 5,
	'on a site that republishes, a re-run of a publish that once followed an agent job is the publish alone',
	json_encode(StagedRolloutRunner::job_params($rr)));
$end($rr);
$said = '';
try { $agent_now->rerun(null); } catch (ManagementJobException $e) { $said = $e->getMessage(); }
check(strpos($said, 'passes on the release it received') !== false && count($jobs_of('build_own_agent')) === 5,
	'and a re-run of an agent job is refused there', $said);
$writes_new(true);

// Another node takes its agent from the releases it receives.
$other_agent = new ManagedNode(NULL);
$other_agent->set('mgn_slug', 'harnessaap-other');
$other_agent->set('mgn_site_url', 'https://harness-other.invalid');
$other_agent->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
$other_agent->set('mgn_agent_version', AgentVocabulary::FLOOR);
$other_agent->set('mgn_agent_primitives', 'apply_update,publish_upgrade,check_status,build_own_agent');
check(!JobCommandBuilder::can_build_own_agent($other_agent)
	&& strpos($refusal(function () use ($other_agent) { JobCommandBuilder::build_build_own_agent($other_agent); }), 'takes its agent from the releases it receives') !== false,
	'another node is never asked to build its own agent');

$writes_new(false);
$offers(false);

// ---------------------------------------------------------------------------
section('A bad apply is not published, and says why');

$cases = array(
	array('the apply job failed', $finished('failed', $apply_result(), 'boom'), 'the apply job failed: boom'),
	array('the deploy tier failed', $finished('completed', $apply_result(array('deploy_tier' => array('verdict' => 'failed', 'failed_tests' => array('boot'))))), 'deploy tier failed (boot)'),
	array('it rolled back', $finished('completed', $apply_result(array('outcome' => 'failed', 'rolled_back' => array('rolled_back' => true, 'step' => 'migrations')))), 'rolled back at migrations'),
	array('it fell short of the version offered', $finished('completed', $apply_result(array('version_after' => '0.8.899'))), 'not 0.8.900 or later'),
);
foreach ($cases as $c) {
	check(ApplyAndPublish::advance($c[1]) === false, 'nothing is published when ' . $c[0]);
	$t = ApplyAndPublish::followUp($c[1]);
	check(($t['outcome'] ?? '') === 'refused' && strpos((string)($t['reason'] ?? ''), $c[2]) !== false && !isset($t['publish_job_id']),
		'and the apply job says why: ' . $c[2], json_encode($t));
}

section('A version already published here is not offered again');

// The publisher refuses a second release of a version (publish_upgrade.php);
// publishedHere() asks the same thing first, so a site that republishes is
// offered Apply and publish rather than a Republish that can only fail.
$patch = random_int(900, 999);
// Never committed: anything else on this database (staged_rollout, a rollout under way) would
// take the row for the newest release while it stood.
$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$release = new Upgrade(NULL);
$release->set('upg_major_version', 0);
$release->set('upg_minor_version', 0);
$release->set('upg_patch_version', $patch);
$release->set('upg_name', 'harness-aap-' . $patch);
$release->save();

check(ApplyAndPublish::publishedHere('0.0.' . $patch), 'a version with a release here reads as published');
check(!ApplyAndPublish::publishedHere('0.0.' . ($patch + 1000)), 'one with no release here does not');
$db->rollBack();
check(!ApplyAndPublish::publishedHere('0.0.' . $patch), 'and the row this made is gone again');
check(!ApplyAndPublish::publishedHere('not-a-version'), 'nor does a version that is not a number');

harness_finish();
