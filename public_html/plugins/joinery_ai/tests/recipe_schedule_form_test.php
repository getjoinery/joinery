<?php
/** @joinery-test
 * name: recipe_schedule_form
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A weekly recipe's day and time are one moment, told in the admin's timezone
 * on every page and stored in UTC: the edit form saves both together and shows
 * both back, the recipe list names the same day, and a new recipe's Monday
 * 07:00 is a Monday for whoever opens the form.
 *
 * Kiritimati (UTC+14) and Honolulu (UTC-10) sit on either side of midnight and
 * keep no summer time, so what is stored is the same on any day of the year.
 *
 * Run: php tests/run.php test-db --filter=recipe_schedule_form
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_test_mode();

$admin = make_user('ScheduleForm', 10);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
$session = SessionControl::get_instance();

// A save asks whether there is a model to run on: a catalog of one, never called.
$dir = harness_scratch_dir('schedule_form_catalog');
file_put_contents($dir . '/ai_endpoints.json', json_encode(array('endpoints' => array(array(
	'key' => 'standin', 'label' => 'Stand-in', 'dialect' => 'openai', 'base_url' => 'http://127.0.0.1:9/v1',
	'api_key_setting' => null, 'trust' => 'cloud', 'trust_note' => 'A stand-in.',
	'models' => array(array('id' => 'stand-in', 'label' => 'Stand-in', 'tier' => 'capable', 'thinking' => 'none', 'tools' => true,
		'context' => 32768, 'max_output' => 4096, 'cost' => array('input' => 10, 'output' => 50))))))));
file_put_contents($dir . '/ai_model_reference.json', '[]');
$catalog = AiEndpointRegistry::useCatalogFiles($dir . '/ai_endpoints.json', $dir . '/ai_model_reference.json');
AiEndpointRegistry::clearCache();
harness_defer(function () use ($catalog) { AiEndpointRegistry::useCatalogFiles($catalog[0] ?? null, $catalog[1] ?? null); });

$recipe = new Recipe(NULL);
$recipe->set('rcp_name', harness_fixture_name('schedule form'));
$recipe->set('rcp_owner_user_id', (int)$admin->key);
$recipe->set('rcp_enabled', false);
$recipe->set('rcp_mode', Recipe::MODE_AGENT);
$recipe->set('rcp_prompt', 'Do the thing.');
$recipe->assertReadyToRun();
$recipe->save();
harness_register_row('rcp_recipes', 'rcp_recipe_id', (int)$recipe->key);
$recipe_id = (int)$recipe->key;

/** Save the form as the admin's browser posts it; the stored [day, time]. */
function rsf_save(int $recipe_id, string $day, string $time): array {
	$r = harness_call_logic('plugins/joinery_ai/logic/admin_edit_logic.php', 'admin_joinery_ai_edit_logic', array(
		'rcp_recipe_id' => $recipe_id, 'rcp_name' => harness_fixture_name('schedule form'), 'rcp_mode' => Recipe::MODE_AGENT,
		'rcp_prompt' => 'Do the thing.', 'rcp_runs' => 'weekly',
		'rcp_schedule_day_of_week' => $day, 'rcp_schedule_time' => $time));
	if ($r->error) return array('error', (string)$r->error);
	return rsf_stored(new Recipe($recipe_id, TRUE));
}

/** The two columns as they are: [day, time]. */
function rsf_stored(Recipe $recipe): array {
	$time = $recipe->get('rcp_schedule_time');
	return array($recipe->get('rcp_schedule_day_of_week'), $time === null ? null : substr((string)$time, 0, 8));
}

/** An admin page as the browser gets it. */
function rsf_page(string $view, array $get): string {
	$params = array();
	$_GET = $get;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/admin/joinery_ai';
	$is_valid_page = true;
	ob_start();
	try {
		include PathHelper::getIncludePath('plugins/joinery_ai/views/admin/' . $view . '.php');
	} finally {
		$html = ob_get_clean();
		$_GET = array();
	}
	return $html;
}

/** What the edit form shows: [chosen day, time]. */
function rsf_shown(string $html): array {
	$doc = new DOMDocument();
	@$doc->loadHTML($html);
	$xpath = new DOMXPath($doc);
	$day = $xpath->query('//select[@name="rcp_schedule_day_of_week"]/option[@selected]');
	$time = $xpath->query('//input[@name="rcp_schedule_time"]');
	return array($day->length ? $day->item(0)->getAttribute('value') : null,
		$time->length ? substr($time->item(0)->getAttribute('value'), 0, 5) : null);
}

/** The recipe list's line about this recipe's schedule. */
function rsf_listed(string $html): string {
	return preg_match('/Weekly (\w{3} \d\d:\d\d)/', $html, $m) ? $m[1] : '(none)';
}

try {
	section('East of Greenwich: Monday 07:00 in Kiritimati is Sunday 17:00 UTC');
	$session->set_timezone('Pacific/Kiritimati');
	$stored = rsf_save($recipe_id, '1', '07:00');
	check($stored === array(0, '17:00:00'), 'the save moves the day with the time', json_encode($stored));
	$due = new Recipe($recipe_id, TRUE);
	check(RecipeSchedule::lastFirePoint($due, '2026-08-21 12:00:00') === '2026-08-16 17:00:00',
		'so it runs when it is Monday 07:00 there', (string)RecipeSchedule::lastFirePoint($due, '2026-08-21 12:00:00'));
	$edit = rsf_page('edit', array('rcp_recipe_id' => $recipe_id));
	check(rsf_shown($edit) === array('1', '07:00'), 'the form shows Monday 07:00 back', json_encode(rsf_shown($edit)));

	section('West of it: Sunday 21:00 in Honolulu is Monday 07:00 UTC');
	$session->set_timezone('Pacific/Honolulu');
	$stored = rsf_save($recipe_id, '0', '21:00');
	check($stored === array(1, '07:00:00'), 'the save moves the day with the time', json_encode($stored));
	$list = rsf_page('index', array());
	check(rsf_listed($list) === 'Sun 21:00', 'the list names Sunday 21:00', rsf_listed($list));
	$session->set_timezone('UTC');
	check(rsf_listed(rsf_page('index', array())) === 'Mon 07:00', 'and, to someone in UTC, the Monday 07:00 it runs at');

	section('What does not cross midnight, or has nothing to convert');
	$session->set_timezone('Pacific/Honolulu');
	check(rsf_save($recipe_id, '6', '08:30') === array(6, '18:30:00'), 'a time that stays within the day keeps the day');
	check(rsf_save($recipe_id, '6', '21:00') === array(0, '07:00:00'), 'Saturday evening rolls over to Sunday');
	check(rsf_save($recipe_id, '', '21:00') === array(null, '07:00:00'), 'no day chosen stays no day');
	check(rsf_save($recipe_id, '3', '') === array(3, null), 'no time given leaves the day as chosen');

	section('A new recipe starts at Monday 07:00 for whoever opens the form');
	foreach (array('Pacific/Kiritimati' => array(0, '17:00:00'), 'Pacific/Honolulu' => array(1, '17:00:00'),
			'UTC' => array(1, '07:00:00')) as $zone => $utc) {
		$session->set_timezone($zone);
		$new = harness_call_logic('plugins/joinery_ai/logic/admin_edit_logic.php', 'admin_joinery_ai_edit_logic', array(), 'GET')->data['recipe'];
		$prefill = rsf_stored($new);
		check($prefill === $utc, 'in ' . $zone, json_encode($prefill));
	}
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
