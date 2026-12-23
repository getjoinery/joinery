<?php
/** @joinery-test
 * name: recipe_arrival_backoff
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * timeout: 60
 */
/**
 * An arrival recipe whose runs fail before they judge anything finds the same
 * items waiting on every scheduler tick. Each failure in a row makes the next
 * automatic run wait longer, up to an hour; one run that gets somewhere ends
 * the wait, and Run Now never asks (RecipeSchedule::failureWait()).
 *
 * The job is a stand-in that always has work, put in the registry for this
 * process alone. No model is called and no worker is started; mail goes to a
 * capture. Runs on the test database.
 *
 * Run: php tests/run.php test-db --filter=recipe_arrival_backoff
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
$db = DbConnector::get_instance()->get_db_link();

/** Always has something waiting. $scope and $unsealed say what the binding is made of. */
class HarnessArrivalsJob implements PipelineJobInterface {
	public static $scope = null;
	public static $unsealed = true;
	public function id(): string { return 'harness_arrivals'; }
	public function label(): string { return 'Harness arrivals'; }
	public function arrivalLabel(): ?string { return 'As items arrive'; }
	public function configDescriptor(): array { return array(); }
	public function validateConfig(array $config, Recipe $recipe): void {}
	public function untrustedDigest(): bool { return false; }
	public function requiresVaultScope(array $config): ?string { return self::$scope; }
	public function hasUnsealedBinding(array $config): bool { return self::$unsealed; }
	public function processingConsent(array $config): string { return ''; }
	public function minTier(): string { return 'basic'; }
	public function defaultTrustFloor(): string { return 'cloud'; }
	public function nextItem(array $config, Recipe $recipe, AiModelResolution $model): ?array { return null; }
	public function hasWork(array $config, Recipe $recipe, ?string $posture = null): bool { return true; }
	public function countWork(array $config, Recipe $recipe, ?string $posture = null): int { return 1; }
	public function verdictDescriptor(): array { return array('verdict' => array('type' => 'string', 'required' => true)); }
	public function validateVerdict(array $verdict): void {}
	public function recordVerdict(string $item_key, array $verdict, Recipe $recipe, string $model): void {}
	public function deviceCapable(): bool { return false; }
	public function coverageNotes(array $config, Recipe $recipe): array { return array(); }
	public function defaultPrompt(): string { return ''; }
}
PipelineJobRegistry::all();
$jobs = new ReflectionProperty('PipelineJobRegistry', 'jobs');
$jobs->setValue(null, $jobs->getValue() + array('harness_arrivals' => 'HarnessArrivalsJob'));

$mail = 0;
EmailSender::$capture = function () use (&$mail) { $mail++; return true; };
harness_defer(function () { EmailSender::$capture = null; });

const RAB_NOW = '2026-03-10 12:00:00';

function rab_recipe(int $owner_id, string $label, string $frequency = RecipeSchedule::FREQ_ARRIVAL): Recipe {
	$r = new Recipe(NULL);
	$r->set('rcp_name', harness_fixture_name('backoff ' . $label));
	$r->set('rcp_owner_user_id', $owner_id);
	$r->set('rcp_enabled', true);
	$r->set('rcp_mode', Recipe::MODE_PIPELINE);
	$r->set('rcp_pipeline_job', 'harness_arrivals');
	$r->set('rcp_schedule_frequency', $frequency);
	$r->set('rcp_prompt', 'Judge.');
	$r->prepare();
	$r->save();
	harness_register_row('rcp_recipes', 'rcp_recipe_id', (int)$r->key);
	return new Recipe((int)$r->key, TRUE);
}

/** A run of this recipe that ended $seconds_ago before RAB_NOW. */
function rab_run(Recipe $recipe, string $status, int $seconds_ago = 0, string $trigger = RecipeRun::TRIGGER_SCHEDULE): int {
	$when = gmdate('Y-m-d H:i:s', strtotime(RAB_NOW . ' UTC') - $seconds_ago);
	$run = new RecipeRun(NULL);
	$run->set('rcr_rcp_recipe_id', (int)$recipe->key);
	$run->set('rcr_status', $status);
	$run->set('rcr_trigger', $trigger);
	$run->set('rcr_started_time', $when);
	if (!in_array($status, array(RecipeRun::STATUS_PENDING, RecipeRun::STATUS_RUNNING), true)) $run->set('rcr_completed_time', $when);
	$run->save();
	harness_register_row('rcr_recipe_runs', 'rcr_recipe_run_id', (int)$run->key);
	return (int)$run->key;
}

/** Seconds after RAB_NOW until the scheduler would start this recipe, to the tick of a minute; -1 for not within two hours. */
function rab_starts_after(Recipe $recipe, string $posture = PipelineJobInterface::POSTURE_STANDARD): int {
	for ($wait = 0; $wait <= 7200; $wait += 60) {
		if (RecipeSchedule::isDue($recipe, $posture, gmdate('Y-m-d H:i:s', strtotime(RAB_NOW . ' UTC') + $wait))) return $wait;
	}
	return -1;
}

try {
	$owner = make_user('ArrivalBackoff', 10);
	$owner_id = (int)$owner->key;

	section('Each failure in a row waits longer, up to an hour');
	$recipe = rab_recipe($owner_id, 'repeats');
	check(rab_starts_after($recipe) === 0, 'a recipe that has never run starts at once');
	$waits = array();
	for ($i = 0; $i < 9; $i++) {
		rab_run($recipe, RecipeRun::STATUS_FAILED);
		$waits[] = rab_starts_after($recipe) / 60;
	}
	check($waits === array(1, 2, 4, 8, 16, 32, 60, 60, 60), 'after 1, 2, 3... failures it waits this many minutes', json_encode($waits));
	rab_run($recipe, RecipeRun::STATUS_CANCELLED);
	check(rab_starts_after($recipe) === 3600, 'a cancelled run changes nothing');
	rab_run($recipe, RecipeRun::STATUS_SUCCESS);
	check(rab_starts_after($recipe) === 0, 'one success and it starts at once');
	rab_run($recipe, RecipeRun::STATUS_FAILED);
	check(rab_starts_after($recipe) === 60, 'and the next failure counts from the beginning');

	section('Which runs are failures');
	foreach (array(RecipeRun::STATUS_TIMEOUT, RecipeRun::STATUS_SKIPPED, RecipeRun::STATUS_INCOMPLETE) as $status) {
		$recipe = rab_recipe($owner_id, $status);
		rab_run($recipe, $status, 30);
		rab_run($recipe, $status);
		check(rab_starts_after($recipe) === 120, "two that ended $status wait two minutes", (string)rab_starts_after($recipe));
	}
	$recipe = rab_recipe($owner_id, 'full batch');
	rab_run($recipe, RecipeRun::STATUS_FAILED, 600);
	$run_id = rab_run($recipe, RecipeRun::STATUS_TIMEOUT);
	$item = new AipRecipeItemLog(NULL);
	$item->set('aip_rcp_recipe_id', (int)$recipe->key);
	$item->set('aip_item_key', 'one');
	$item->set('aip_rcr_recipe_run_id', $run_id);
	$item->set('aip_status', AipRecipeItemLog::STATUS_ERROR);
	$item->save();
	harness_register_row('aip_recipe_item_log', 'aip_recipe_item_log_id', (int)$item->key);
	check(rab_starts_after($recipe) === 120, 'a run whose only item could not be judged is a failure', (string)rab_starts_after($recipe));
	$item->set('aip_status', AipRecipeItemLog::STATUS_DONE);
	$item->save();
	check(rab_starts_after($recipe) === 0, 'one that judged an item before it stopped is not: a long list is worked through without a wait');

	section('A run that fails for real');
	$demoted = make_user('ArrivalBackoffOld', 0);
	$recipe = rab_recipe((int)$demoted->key, 'demoted owner');
	$run = new RecipeRun(rab_run($recipe, RecipeRun::STATUS_PENDING), TRUE);
	check(RecipeSchedule::isDue($recipe, PipelineJobInterface::POSTURE_STANDARD, gmdate('Y-m-d H:i:s')), 'due before it runs');
	RecipeRunner::run($run);
	$run = new RecipeRun((int)$run->key, TRUE);
	check($run->get('rcr_status') === RecipeRun::STATUS_FAILED && $mail === 1, 'the run fails before it judges anything', $run->get('rcr_status') . ' ' . $run->get('rcr_error'));
	check(!RecipeSchedule::isDue($recipe, PipelineJobInterface::POSTURE_STANDARD, gmdate('Y-m-d H:i:s')), 'the recipe is not due again at once');
	check(RecipeSchedule::isDue($recipe, PipelineJobInterface::POSTURE_STANDARD, gmdate('Y-m-d H:i:s', time() + 61)), 'and is a minute later');

	section('A clock recipe keeps its clock');
	$recipe = rab_recipe($owner_id, 'hourly', RecipeSchedule::FREQ_HOURLY);
	foreach (array(3700, 3650, 3620) as $ago) rab_run($recipe, RecipeRun::STATUS_FAILED, $ago);
	check(rab_starts_after($recipe) === 0, 'an hourly recipe that failed an hour ago is due at the hour');

	section('A person pressing Run Now is never held back');
	$recipe = rab_recipe($owner_id, 'run now');
	for ($i = 0; $i < 7; $i++) rab_run($recipe, RecipeRun::STATUS_FAILED);
	check(rab_starts_after($recipe) === 3600, 'the schedule waits an hour');
	$pressed = rab_run($recipe, RecipeRun::STATUS_PENDING, 0, RecipeRun::TRIGGER_MANUAL);
	$claim = new ReflectionMethod('RecipeWorkerSpawner', 'claimNextRunnablePending');
	check($claim->invoke(null) === $pressed, 'a worker takes the run at once');

	section('A binding read only in the owner\'s open vault');
	HarnessArrivalsJob::$scope = 'harness';
	HarnessArrivalsJob::$unsealed = false;
	$recipe = rab_recipe($owner_id, 'sealed');
	$pending = fn(): bool => in_array((int)$recipe->key, array_map(fn($r) => (int)$r->key, RecipeVaultScope::pendingForOwner($owner_id)), true);
	check($pending(), 'its owner\'s session finds it due');
	foreach (range(1, 7) as $i) {
		$run = new RecipeRun(rab_run($recipe, RecipeRun::STATUS_FAILED, 0, RecipeRun::TRIGGER_WINDOW), TRUE);
		$run->set('rcr_completed_time', gmdate('Y-m-d H:i:s'));
		$run->save();
	}
	check(!$pending(), 'after failures it waits there too');
	rab_run($recipe, RecipeRun::STATUS_PENDING, 0, RecipeRun::TRIGGER_MANUAL);
	check($pending(), 'and Run Now is taken up all the same');

	section('A binding that is part sealed: each half counts its own');
	HarnessArrivalsJob::$unsealed = true;
	$recipe = rab_recipe($owner_id, 'mixed');
	rab_run($recipe, RecipeRun::STATUS_FAILED, 0, RecipeRun::TRIGGER_WINDOW);
	rab_run($recipe, RecipeRun::STATUS_FAILED, 0, RecipeRun::TRIGGER_WINDOW);
	check(rab_starts_after($recipe) === 0 && rab_starts_after($recipe, PipelineJobInterface::POSTURE_SEALED) === 120,
		'failures in the owner\'s session hold back that half only');
	rab_run($recipe, RecipeRun::STATUS_FAILED);
	rab_run($recipe, RecipeRun::STATUS_SUCCESS, 0, RecipeRun::TRIGGER_WINDOW);
	check(rab_starts_after($recipe) === 60 && rab_starts_after($recipe, PipelineJobInterface::POSTURE_SEALED) === 0,
		'and a worker\'s failure the other');

} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
