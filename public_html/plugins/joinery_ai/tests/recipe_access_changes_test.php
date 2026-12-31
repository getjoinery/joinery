<?php
/** @joinery-test
 * name: joinery_ai_recipe_access_changes
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/joinery_ai/includes/RecipeAccessChanges.php, plugins/joinery_ai/data/recipes_class.php, plugins/joinery_ai/data/recipe_runs_class.php, plugins/joinery_ai/logic/admin_edit_logic.php, plugins/joinery_ai/recipe_tools/GetRecentOutputsTool.php]
 */
/**
 * Who a recipe runs as and where its results go: a change that concerns
 * somebody else is asked about, written down and told; the runs so far stay
 * with the person they ran for, and what the recipe keeps between runs goes
 * along only when its owner hands it over.
 *
 * Run: php tests/run.php db --filter=recipe_access_changes
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
require_once(PathHelper::getIncludePath('tests/lib/logic.php'));
require_once(__DIR__ . '/fixtures/stand_in_ai.php');
$has_session = vault_ensure_session();
harness_boot();

if (!PluginHelper::isPluginActive('joinery_ai')) { harness_skip('joinery_ai plugin inactive'); harness_finish(); }

StandInAi::catalog(array('works'), 'local');   // a save needs a model to pick
const RAC_EDIT = 'plugins/joinery_ai/logic/admin_edit_logic.php';
$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();

/** Run $f signed in as $user; $behind is the administrator who came in with Log in as user. */
function rac_as(User $user, callable $f, ?User $behind = null) {
	$session = SessionControl::get_instance();
	$session->set_api_user((int)$user->key);
	if ($behind) $session->set_initial_user_id((int)$behind->key);
	try { return $f(); } finally { $session->clear_api_user(); }
}

/** Save the edit form as $user: the recipe as it is, with $change over it. */
function rac_save(User $user, Recipe $recipe, array $change, ?User $behind = null): LogicResult {
	$now = new Recipe((int)$recipe->key, TRUE);
	return rac_as($user, function () use ($now, $change) {
		return harness_call_logic(RAC_EDIT, 'admin_joinery_ai_edit_logic', $change + array(
			'edit_primary_key_value' => (int)$now->key,
			'rcp_name' => $now->get('rcp_name'),
			'rcp_prompt' => 'Test',
			'rcp_owner_user_id' => (int)$now->get('rcp_owner_user_id'),
			'rcp_delivery_email' => (string)$now->get('rcp_delivery_email'),
			'rcp_runs' => 'manual',
		));
	}, $behind);
}

function rac_notes(int $recipe_id): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT evl_usr_user_id, evl_note FROM evl_event_logs WHERE evl_event = ? AND evl_note LIKE ? ORDER BY evl_event_log_id');
	$q->execute(array(RecipeAccessChanges::EVENT, 'recipe=' . $recipe_id . ' %'));
	return array_map(function ($r) use ($recipe_id) {
		return (int)$r['evl_usr_user_id'] . ': ' . substr((string)$r['evl_note'], strlen('recipe=' . $recipe_id . ' '));
	}, $q->fetchAll(PDO::FETCH_ASSOC));
}

/** The titles and texts of the notices $user has. */
function rac_told(User $user): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT ntf_title, ntf_body FROM ntf_notifications WHERE ntf_usr_user_id = ? ORDER BY ntf_notification_id');
	$q->execute(array((int)$user->key));
	return array_map(function ($r) { return $r['ntf_title'] . ' | ' . $r['ntf_body']; }, $q->fetchAll(PDO::FETCH_ASSOC));
}

$db->beginTransaction();
try {
	$ann = make_user('RacAnn', 10);
	$bob = make_user('RacBob', 10);
	$cat = make_user('RacCat', 10);
	$a = (int)$ann->key; $b = (int)$bob->key; $c = (int)$cat->key;
	$suffix = bin2hex(random_bytes(3));

	$recipe = new Recipe(NULL);
	$recipe->set('rcp_name', 'HarnessTest access ' . $suffix);
	$recipe->set('rcp_prompt', 'Test');
	$recipe->set('rcp_mode', Recipe::MODE_AGENT);
	$recipe->set('rcp_enabled', false);
	$recipe->set('rcp_owner_user_id', $a);
	$recipe->set('rcp_workspace', 'KEPT');
	rac_as($ann, function () use ($recipe) { $recipe->save(); });
	$rid = (int)$recipe->key;
	$add_run = function (string $status, ?string $output, ?int $ran_as = null) use ($rid): RecipeRun {
		$run = new RecipeRun(NULL);
		$run->set('rcr_rcp_recipe_id', $rid);
		$run->set('rcr_status', $status);
		$run->set('rcr_output', $output);
		$run->set('rcr_owner_user_id', $ran_as);
		$run->save();
		return $run;
	};
	$done = $add_run(RecipeRun::STATUS_SUCCESS, 'ANNS-MAIL');
	$waiting = $add_run(RecipeRun::STATUS_PENDING, null);
	$owns = function (RecipeRun $run, int $user_id): bool { return (new RecipeRun((int)$run->key, TRUE))->access_owner_is($user_id); };

	section('What concerns nobody else is not asked about');
	check(rac_notes($rid) === array(), 'a new recipe of one\'s own writes nothing down');
	$r = rac_save($ann, $recipe, array('rcp_name' => 'HarnessTest access b ' . $suffix));
	check((string)$r->redirect !== '' && rac_notes($rid) === array(), 'nor does a save that changes neither', (string)$r->error);
	$r = rac_save($ann, $recipe, array('rcp_delivery_email' => 'ann@elsewhere.example'));
	check((string)$r->redirect !== '', 'the owner sends their own results where they like', (string)$r->error);
	check(rac_notes($rid) === array("$a: change=address owner=$a to=ann@elsewhere.example"), 'which is written down', json_encode(rac_notes($rid)));
	$r = rac_save($bob, $recipe, array('rcp_name' => 'HarnessTest access c ' . $suffix));
	check((string)$r->redirect !== '' && count(rac_notes($rid)) === 1, 'another admin saves the rest without a question', (string)$r->error);
	check(rac_told($ann) === array(), 'and nobody is told');

	section('Sending somebody\'s results to another address');
	$r = rac_save($bob, $recipe, array('rcp_delivery_email' => 'bob@elsewhere.example'));
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && is_array($ask) && (new Recipe($rid, TRUE))->get('rcp_delivery_email') === 'ann@elsewhere.example', 'comes back unsaved, with a question');
	check(strpos((string)($ask['text'] ?? ''), $ann->display_name() . '\'s mail, are sent to bob@elsewhere.example') !== false, 'which says whose mail goes where', $ask['text'] ?? '');
	$r = rac_save($bob, $recipe, array('rcp_delivery_email' => 'bob@third.example', RecipeAccessChanges::FIELD => $ask['key']));
	check(!$r->redirect, 'the tick does not confirm another address');
	$r = rac_save($bob, $recipe, array('rcp_delivery_email' => 'bob@elsewhere.example', RecipeAccessChanges::FIELD => $ask['key']));
	check((string)$r->redirect !== '' && (new Recipe($rid, TRUE))->get('rcp_delivery_email') === 'bob@elsewhere.example', 'with the tick it is saved', (string)$r->error);
	check((rac_notes($rid)[1] ?? '') === "$b: change=address owner=$a to=bob@elsewhere.example", 'and written down', json_encode(rac_notes($rid)));
	$told = rac_told($ann);
	check(count($told) === 1 && strpos($told[0], $bob->display_name() . ' changed the AI recipe') === 0 && strpos($told[0], 'bob@elsewhere.example') !== false,
		'and the owner is told who and where', json_encode($told));
	check(rac_told($bob) === array(), 'the person who did it is not');
	$r = rac_save($bob, $recipe, array('rcp_delivery_email' => $ann->get('usr_email')));
	check((string)$r->redirect !== '', 'the owner\'s own address is not asked about', (string)$r->error);
	$r = rac_save($bob, $recipe, array('rcp_delivery_email' => ''));
	check((string)$r->redirect !== '' && count(rac_told($ann)) === 1, 'nor is taking the address away, and neither is told', (string)$r->error);

	section('Making oneself the owner of somebody\'s recipe');
	$r = rac_save($bob, $recipe, array('rcp_owner_user_id' => $b));
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && (int)(new Recipe($rid, TRUE))->get('rcp_owner_user_id') === $a, 'comes back unsaved');
	check(strpos((string)($ask['text'] ?? ''), 'makes you the owner of this recipe, which is ' . $ann->display_name() . '\'s') !== false
		&& strpos($ask['text'], 'stays with ' . $ann->display_name() . ', and what it keeps between runs is emptied') !== false, 'and says what it does', $ask['text'] ?? '');
	$r = rac_save($bob, $recipe, array('rcp_owner_user_id' => $b, RecipeAccessChanges::FIELD => $ask['key'] ?? ''));
	$now = new Recipe($rid, TRUE);
	check((string)$r->redirect !== '' && (int)$now->get('rcp_owner_user_id') === $b, 'with the tick it is saved', (string)$r->error);
	check((string)$now->get('rcp_workspace') === '', 'what it kept between runs is emptied');
	check($owns($done, $a) && !$owns($done, $b), 'the run so far stays with whom it ran for');
	check($owns($waiting, $b) && !$owns($waiting, $a), 'one that has not started is the new owner\'s');
	check(in_array("$b: change=owner from=$a to=$b", rac_notes($rid), true), 'it is written down', json_encode(rac_notes($rid)));
	check(count(rac_told($ann)) === 2 && rac_told($bob) === array(), 'and the first owner is told', json_encode(rac_told($ann)));
	$list = RecipeAccessChanges::forRecipe($rid);
	check(($list[0]['who'] ?? '') === $bob->display_name() && $list[0]['what'] === 'Made ' . $bob->display_name() . ' the owner; it was ' . $ann->display_name() . '\'s',
		'the page lists it', json_encode($list[0] ?? null));

	section('What the new owner\'s recipe reads of the runs before');
	$tool = RecipeToolRegistry::get('get_recent_outputs');
	$ctx = new RecipeRunContext($now, new RecipeRun((int)$waiting->key, TRUE));
	$out = json_encode($tool->execute(array(), $ctx));
	check(strpos($out, 'ANNS-MAIL') === false && strpos($out, 'No successful runs') !== false, 'nothing that ran for the first owner', $out);
	$add_run(RecipeRun::STATUS_SUCCESS, 'BOBS-MAIL', $b);
	$out = json_encode($tool->execute(array(), $ctx));
	check(strpos($out, 'BOBS-MAIL') !== false && strpos($out, 'ANNS-MAIL') === false, 'its own', $out);
	$now->set('rcp_enabled', true);
	$now->set('rcp_delivery_dashboard', true);
	rac_as($bob, function () use ($now) { $now->save(); });
	$db->prepare("UPDATE rcr_recipe_runs SET rcr_started_time = now() + interval '1 hour' WHERE rcr_recipe_run_id = ?")->execute(array((int)$done->key));
	$cards = rac_as($bob, function () { return harness_call_logic('plugins/joinery_ai/logic/joinery_ai_dashboard_logic.php', 'joinery_ai_dashboard_logic', array())->data['cards']; });
	$card = array_values(array_filter($cards, function ($card) use ($rid) { return (int)$card['recipe']->key === $rid; }))[0] ?? null;
	check(($card['latest']['rcr_output'] ?? '') === 'BOBS-MAIL', 'and the dashboard shows the newest of them, not a newer one of the first owner\'s', json_encode($card['latest'] ?? null));

	section('An owner handing their recipe over');
	$now = new Recipe($rid, TRUE);
	$now->set('rcp_workspace', 'BOBS-NOTES');
	rac_as($bob, function () use ($now) { $now->save(); });
	$r = rac_save($bob, $recipe, array('rcp_owner_user_id' => $c, 'rcp_workspace' => 'BOBS-NOTES'));
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && strpos((string)($ask['text'] ?? ''), 'which is yours') !== false && strpos($ask['text'], 'goes with it') !== false,
		'is asked too: it will run as somebody else', $ask['text'] ?? '');
	$r = rac_save($bob, $recipe, array('rcp_owner_user_id' => $c, 'rcp_workspace' => 'BOBS-NOTES', RecipeAccessChanges::FIELD => $ask['key'] ?? ''));
	$now = new Recipe($rid, TRUE);
	check((int)$now->get('rcp_owner_user_id') === $c && $now->get('rcp_workspace') === 'BOBS-NOTES', 'and what it keeps goes with it', (string)$r->error);
	check(count(rac_told($cat)) === 1, 'the new owner is told', json_encode(rac_told($cat)));

	section('After Log in as user the administrator made the change');
	$r = rac_save($cat, $recipe, array('rcp_delivery_email' => 'x@elsewhere.example'), $ann);
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && is_array($ask), 'the owner\'s own account does not make it their own change');
	$r = rac_save($cat, $recipe, array('rcp_delivery_email' => 'x@elsewhere.example', RecipeAccessChanges::FIELD => $ask['key'] ?? ''), $ann);
	$notes = rac_notes($rid);
	check(end($notes) === "$a: change=address owner=$c to=x@elsewhere.example", 'it is written down under their name', json_encode($notes));

	section('A new recipe that is to run as somebody else');
	$new = array('rcp_name' => 'HarnessTest access new ' . $suffix, 'rcp_prompt' => 'Test', 'rcp_mode' => 'agent', 'rcp_runs' => 'manual', 'rcp_owner_user_id' => $a);
	$ask = rac_as($bob, function () use ($new) { return harness_call_logic(RAC_EDIT, 'admin_joinery_ai_edit_logic', $new); })->data['confirm_change'] ?? null;
	check(strpos((string)($ask['text'] ?? ''), 'This recipe will run as ' . $ann->display_name()) === 0, 'is asked', $ask['text'] ?? '');

	section('A save with nobody signed in');
	$before = count(rac_notes($rid));
	$now = new Recipe($rid, TRUE);
	$now->set('rcp_owner_user_id', $a);
	$now->save();
	check(count(rac_notes($rid)) === $before && (string)(new Recipe($rid, TRUE))->get('rcp_workspace') === '', 'writes nothing down, and still starts clean for the new owner');
} finally {
	$db->rollBack();
}
harness_finish();
