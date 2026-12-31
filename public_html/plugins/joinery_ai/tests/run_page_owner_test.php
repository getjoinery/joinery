<?php
/** @joinery-test
 * name: joinery_ai_run_page_owner
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * What a recipe run read and wrote is shown to the recipe's owner alone; its
 * status, times and cost to every admin who opens the page. What the recipe
 * keeps between runs (its workspace) is the owner's in the same way, on the edit
 * page and in what a chat may query.
 *
 * A recipe reads its owner's mail, so a run holds subjects and summaries of
 * it. Another person's mail is opened only in the mail reader, by a level 10
 * admin with a second factor; the run page must not be a way around that.
 *
 * Run: php tests/run.php db --filter=run_page_owner
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
require_once(__DIR__ . '/fixtures/stand_in_ai.php');
harness_boot();

$run_id = bin2hex(random_bytes(3));
$people = array();
foreach (array('owner' => 10, 'other' => 10, 'staff' => 8) as $who => $level) {
	$people[$who] = make_user('Runpage' . $who . $run_id, $level);
}

$make = function (string $mode, array $columns) use ($people, $run_id): RecipeRun {
	$recipe = new Recipe(NULL);
	$recipe->set('rcp_name', 'HarnessTest run page ' . $mode . ' ' . $run_id);
	$recipe->set('rcp_prompt', 'Test');
	$recipe->set('rcp_mode', $mode);
	$recipe->set('rcp_enabled', false);
	$recipe->set('rcp_owner_user_id', (int)$people['owner']->key);
	if ($mode === Recipe::MODE_PIPELINE) $recipe->set('rcp_pipeline_job', 'email_triage');
	$recipe->save();
	harness_register_model('Recipe', (int)$recipe->key);
	$run = new RecipeRun(NULL);
	$run->set('rcr_rcp_recipe_id', (int)$recipe->key);
	$run->set('rcr_completed_time', gmdate('Y-m-d H:i:s'));
	$run->set('rcr_input_tokens', 4321);
	foreach ($columns as $column => $value) $run->set($column, $value);
	$run->save();
	harness_register_model('RecipeRun', (int)$run->key);
	return $run;
};
$said = array('output' => 'OUTPUT-' . $run_id, 'error' => 'ERROR-' . $run_id, 'item' => 'SUBJECT-' . $run_id, 'call' => 'TOOLSAID-' . $run_id);
$runs = array(
	'a run over mail' => array($make('pipeline', array('rcr_status' => 'success', 'rcr_output' => $said['output'],
		'rcr_tool_calls' => json_encode(array(array('item_key' => '1', 'label' => $said['item'], 'status' => 'done', 'verdict' => array('summary' => 'x')))))), array('output', 'item')),
	'an agent run that failed' => array($make('agent', array('rcr_status' => 'failed', 'rcr_error' => $said['error'],
		'rcr_tool_calls' => json_encode(array(array('name' => 'query_model', 'output' => $said['call']))))), array('error', 'call')),
);

section('The rule');
$first = $runs['a run over mail'][0];
$stored = new RecipeRun((int)$first->key, TRUE);
check($stored->access_owner_is((int)$people['owner']->key), "a run is its recipe's owner's");
check(!$stored->access_owner_is((int)$people['other']->key) && !$stored->access_owner_is(0) && !$stored->access_owner_is(null), "and nobody else's");
$stored->set('rcr_rcp_recipe_id', 0);
check($stored->access_owner_is((int)$people['owner']->key), 'by the recipe it is stored under, not one named in the request');

section('The page');
harness_http_boot($argv);
$jars = array();
foreach (array('owner', 'other', 'staff') as $who) {
	$jar = $jars[$who] = harness_jar_new('runpage' . $who);
	harness_web_login($jar, $people[$who]->get('usr_email'), 'TestPassword_Runpage' . $who . $run_id);
	foreach ($runs as $what => list($run, $holds)) {
		$r = harness_request('GET', '/admin/joinery_ai/run?rcr_recipe_run_id=' . (int)$run->key, array('jar' => $jar));
		$shown = array_keys(array_filter($said, fn($text) => strpos($r['body'], $text) !== false));
		$label = $who . ' (level ' . (int)$people[$who]->get('usr_permission') . '), ' . $what;
		check($r['status'] === 200 && strpos($r['body'], '4321 in') !== false, $label . ': opens, with its tokens', (string)$r['status']);
		check(array_values(array_intersect(array_keys($said), $shown)) === ($who === 'owner' ? array_values(array_intersect(array_keys($said), $holds)) : array()),
			$label . ': ' . ($who === 'owner' ? 'shows what it read and wrote' : 'shows none of what it read or wrote'), implode(', ', $shown));
		check((strpos($r['body'], 'is shown only to the person it ran for') !== false) === ($who !== 'owner'), $label . ': ' . ($who === 'owner' ? 'without the note' : 'and says who may see it'));
	}
}

section('What a recipe keeps between runs');
$kept = 'KEPT-' . $run_id;
$agent = new Recipe((int)$runs['an agent run that failed'][0]->get('rcr_rcp_recipe_id'), TRUE);
$agent->set('rcp_workspace', $kept);
$agent->save();
$note = 'keeps between its runs is shown only to its owner';
$edit = '/admin/joinery_ai/edit?rcp_recipe_id=' . (int)$agent->key;
foreach (array('owner', 'other') as $who) {
	$r = harness_request('GET', $edit, array('jar' => $jars[$who]));
	$mine = $who === 'owner';
	check($r['status'] === 200 && strpos($r['body'], (string)$agent->get('rcp_name')) !== false, $who . ': the edit page opens', (string)$r['status']);
	check((strpos($r['body'], $kept) !== false) === $mine && (strpos($r['body'], $note) !== false) === !$mine,
		$who . ': ' . ($mine ? 'shows it' : 'does not show it, and says whose it is'));
}
$r = harness_request('POST', $edit, array('jar' => $jars['other'], 'encode' => 'form', 'body' => array('edit_primary_key_value' => (int)$agent->key,
	'rcp_name' => $agent->get('rcp_name'), 'rcp_prompt' => 'Test', 'rcp_owner_user_id' => (int)$people['other']->key,
	'rcp_runs' => 'manual', 'rcp_min_context' => 2000000000)));   // no model reads that much: refused after the owner is taken
$now = new Recipe((int)$agent->key, TRUE);
check($r['status'] === 200 && strpos($r['body'], $note) !== false && strpos($r['body'], $kept) === false
	&& (int)$now->get('rcp_owner_user_id') === (int)$people['owner']->key,
	'a refused save that names oneself the owner does not show it either', $r['status'] . ', owner ' . $now->get('rcp_owner_user_id'));
// Saved here rather than over HTTP: a save picks a model, and which AI the site has set up is its own affair.
StandInAi::catalog(array('works'));
foreach (array('other' => $kept, 'owner' => 'MINE-' . $run_id) as $who => $after) {
	$name = $agent->get('rcp_name') . ' by ' . $who;
	$session = SessionControl::get_instance();
	$session->set_api_user((int)$people[$who]->key);
	try {
		$saved = harness_call_logic('plugins/joinery_ai/logic/admin_edit_logic.php', 'admin_joinery_ai_edit_logic', array('edit_primary_key_value' => (int)$agent->key,
			'rcp_name' => $name, 'rcp_prompt' => 'Test', 'rcp_workspace' => 'MINE-' . $run_id, 'rcp_runs' => 'manual'));
	} finally {
		$session->clear_api_user();
	}
	$now = new Recipe((int)$agent->key, TRUE);
	check($now->get('rcp_name') === $name && $now->get('rcp_workspace') === $after, $who . ': a save ' . ($who === 'owner' ? 'changes it' : 'changes the rest and leaves it'),
		$now->get('rcp_name') . ', ' . $now->get('rcp_workspace') . ' ' . $saved->error);
}
$agent = new Recipe((int)$agent->key, TRUE);
$kept = (string)$agent->get('rcp_workspace');

foreach (array('owner', 'other', 'staff') as $who) {
	$chat = new AiConversation(NULL);
	$chat->set('aic_owner_user_id', (int)$people[$who]->key);
	$chat->set('aic_data_access', true);
	$ctx = new ChatTurnContext($chat, (int)$people[$who]->key, 0, 'runpage');
	$ask = function (array $filters) use ($ctx): string {
		$out = RecipeToolRegistry::get('query_model')->execute(array('model' => 'Recipe', 'filters' => $filters), $ctx);
		return is_array($out) ? (string)$out['content'] : (string)$out;
	};
	$out = $ask(array('rcp_recipe_id' => (int)$agent->key));
	check(strpos($out, (string)$agent->get('rcp_name')) !== false && strpos($out, $kept) === false, $who . ': a chat reads the recipe without it', $out);
	check(strpos($ask(array('rcp_recipe_id' => (int)$agent->key, 'rcp_workspace_like' => 'MINE')), 'Cannot filter') !== false, $who . ': nor finds it by what it says');
}
$ctx = new RecipeRunContext($agent, $runs['an agent run that failed'][0]);
check(strpos((string)RecipeToolRegistry::get('get_workspace')->execute(array(), $ctx), $kept) !== false, 'the recipe itself reads it');

harness_finish();
