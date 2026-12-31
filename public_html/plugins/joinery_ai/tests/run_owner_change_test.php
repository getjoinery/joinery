<?php
/** @joinery-test
 * name: joinery_ai_run_owner_change
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 60
 * covers: [plugins/joinery_ai/includes/RecipeRunner.php, plugins/joinery_ai/includes/RecipeAccessChanges.php, plugins/joinery_ai/data/recipes_class.php, plugins/joinery_ai/data/recipe_runs_class.php]
 */
/**
 * A run in flight while its recipe is given another owner or address. The
 * recipe is run for real, on a stand-in model that asks for a tool of this
 * test's; the change is made from inside that tool, half way through the run.
 *
 *  - the run stays with whom it ran as, and so does what it kept;
 *  - its own save puts neither the owner nor the address back;
 *  - its mail goes to its owner's address, and to none the owner took away;
 *  - one that had not started runs as the new owner;
 *  - a member is told without a link to a page that refuses them.
 *
 * Run: php tests/run.php test-db --filter=run_owner_change
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/fixtures/stand_in_ai.php');
harness_boot();
harness_test_mode();
$db = DbConnector::get_instance()->get_db_link();

StandInAi::serve();
harness_set_setting_mem('joinery_ai_global_monthly_token_cap', '0');

$mail = array();   // the address each message was for, as test mode writes it in the subject
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$mail) {
	$mail[] = preg_match('/^\[for ([^\]]+)\]/', (string)$message->getSubject(), $m) ? $m[1] : implode(',', array_column($message->getRecipients(), 'email'));
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });

/** The tool the stand-in asks for: $during is what happens half way through the run. */
class RocDuringTool implements RecipeToolInterface {
	public static $during = null;
	public static function name(): string { return 'roc_during'; }
	public static function description(): string { return 'Runs the test\'s own step.'; }
	public static function inputSchema(): array { return array('type' => 'object', 'properties' => new stdClass()); }
	public function execute(array $input, ToolContext $ctx) { if (self::$during) (self::$during)($ctx); return 'ok'; }
}
$tools = new ReflectionProperty('RecipeToolRegistry', 'tools');
$tools->setValue(null, RecipeToolRegistry::all() + array('roc_during' => 'RocDuringTool'));

function roc_recipe(User $owner, string $label, array $more = array()): Recipe {
	$r = new Recipe(NULL);
	foreach ($more + array('rcp_name' => harness_fixture_name('owner change ' . $label), 'rcp_owner_user_id' => (int)$owner->key, 'rcp_enabled' => false,
			'rcp_mode' => Recipe::MODE_AGENT, 'rcp_prompt' => 'Do the thing.', 'rcp_model' => 'calls_roc_during', 'rcp_max_iterations' => 5,
			'rcp_max_tokens' => 8000, 'rcp_allowed_tools' => array('roc_during')) as $column => $value) $r->set($column, $value);
	$r->save();
	harness_register_row('rcp_recipes', 'rcp_recipe_id', (int)$r->key);
	return new Recipe((int)$r->key, TRUE);
}

function roc_run(Recipe $recipe, string $status = RecipeRun::STATUS_PENDING): RecipeRun {
	$run = new RecipeRun(NULL);
	$run->set('rcr_rcp_recipe_id', (int)$recipe->key);
	$run->set('rcr_status', $status);
	$run->set('rcr_trigger', RecipeRun::TRIGGER_MANUAL);
	$run->save();
	harness_register_row('rcr_recipe_runs', 'rcr_recipe_run_id', (int)$run->key);
	return new RecipeRun((int)$run->key, TRUE);
}

/** Save $change on the recipe as $by, as another request would; the run's own session is put back. */
function roc_change(Recipe $recipe, User $by, array $change): void {
	$session = SessionControl::get_instance();
	$was = (int)$session->get_user_id();
	$session->set_api_user((int)$by->key);
	$other = new Recipe((int)$recipe->key, TRUE);
	foreach ($change as $column => $value) $other->set($column, $value);
	$other->save();
	$session->clear_api_user();
	if ($was > 0) $session->set_api_user($was);
}

$ann = make_user('RocAnn', 10);
$bob = make_user('RocBob', 10);
$a = (int)$ann->key; $b = (int)$bob->key;
$written = function (Recipe $recipe) use ($db): int {
	$q = $db->prepare('SELECT count(*) FROM evl_event_logs WHERE evl_event = ? AND evl_note LIKE ?');
	$q->execute(array(RecipeAccessChanges::EVENT, 'recipe=' . (int)$recipe->key . ' %'));
	return (int)$q->fetchColumn();
};
StandInAi::catalog(array('calls_roc_during'));

section('Somebody else takes the recipe and its address half way through a run');
$recipe = roc_recipe($ann, 'taken', array('rcp_delivery_email' => 'ann@one.example', 'rcp_workspace' => 'OLD'));
$run = roc_run($recipe);
$half = null;
RocDuringTool::$during = function ($ctx) use ($recipe, $run, $bob, $b, &$half) {
	$half = (int)(new RecipeRun((int)$run->key, TRUE))->get('rcr_owner_user_id');
	$ctx->recipe->set('rcp_workspace', 'ANNS-NOTES');
	roc_change($recipe, $bob, array('rcp_owner_user_id' => $b, 'rcp_delivery_email' => 'bob@two.example'));
};
RecipeRunner::run($run);
$run = new RecipeRun((int)$run->key, TRUE);
$now = new Recipe((int)$recipe->key, TRUE);
check($half === $a, 'a run names whom it runs as while it runs', (string)$half);
check($run->get('rcr_status') === RecipeRun::STATUS_SUCCESS && $run->access_owner_is($a) && !$run->access_owner_is($b),
	'it ends well, and is the first owner\'s', $run->get('rcr_status') . ' ' . $run->contentOrNull('rcr_error'));
check((string)$now->get('rcp_workspace') === '', 'what it kept is not the new owner\'s to read', (string)$now->get('rcp_workspace'));
check((int)$now->get('rcp_owner_user_id') === $b && $now->get('rcp_delivery_email') === 'bob@two.example', 'the run puts neither the owner nor the address back');
check($written($recipe) === 2, 'and writes no change of its own down', (string)$written($recipe));
check($mail === array('ann@one.example'), 'its result goes to the first owner\'s address', json_encode($mail));

section('The owner takes somebody\'s address away half way through a run');
$recipe = roc_recipe($ann, 'address', array('rcp_delivery_email' => 'bob@two.example'));
$mail = array();
RocDuringTool::$during = function ($ctx) use ($recipe, $ann) { roc_change($recipe, $ann, array('rcp_delivery_email' => '')); };
RecipeRunner::run(roc_run($recipe));
check($mail === array(), 'its result is not sent there', json_encode($mail));

section('A run that fails after the recipe was taken');
$recipe = roc_recipe($ann, 'fails', array('rcp_max_iterations' => 1));
$mail = array();
RocDuringTool::$during = function ($ctx) use ($recipe, $bob, $b) { roc_change($recipe, $bob, array('rcp_owner_user_id' => $b)); };
RecipeRunner::run(roc_run($recipe));
check($mail === array((string)$ann->get('usr_email')), 'the failure is told to whom it ran for', json_encode($mail));

section('A run a worker had taken up and not started');
$recipe = roc_recipe($ann, 'claimed');
$run = roc_run($recipe, RecipeRun::STATUS_RUNNING);
RocDuringTool::$during = function ($ctx) { $ctx->recipe->set('rcp_workspace', 'BOBS-NOTES'); };
roc_change($recipe, $bob, array('rcp_owner_user_id' => $b));
RecipeRunner::run(new RecipeRun((int)$run->key, TRUE));
check((new RecipeRun((int)$run->key, TRUE))->access_owner_is($b), 'runs as the new owner, and is theirs');
check((new Recipe((int)$recipe->key, TRUE))->get('rcp_workspace') === 'BOBS-NOTES', 'and what it kept is saved');

section('A member whose recipe is changed');
$member = make_user('RocMember', 0);
$recipe = roc_recipe($member, 'member');
roc_change($recipe, $bob, array('rcp_delivery_email' => 'bob@two.example'));
$q = $db->prepare('SELECT ntf_link FROM ntf_notifications WHERE ntf_usr_user_id = ? ORDER BY ntf_notification_id DESC LIMIT 1');
$q->execute(array((int)$member->key));
check($q->fetchColumn() === '', 'is told, without a link to a page that refuses them');
$recipe = roc_recipe($ann, 'operator');
roc_change($recipe, $bob, array('rcp_delivery_email' => 'bob@two.example'));
$q->execute(array($a));
check($q->fetchColumn() === '/admin/joinery_ai/edit?rcp_recipe_id=' . (int)$recipe->key, 'an operator is told with it');

harness_finish();
