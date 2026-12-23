<?php
/** @joinery-test
 * name: time_zone_name
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/LibraryFunctions.php, assets/js/base.js, data/users_addrs_class.php, data/scheduled_tasks_class.php, includes/calendar/IcsExporter.php, includes/EmailTemplateRenderer.php]
 */
/**
 * A time zone named from outside the site is read by its current name.
 *
 * Browsers report the name a zone had long ago (Chrome says Asia/Calcutta for
 * all of India), Outlook writes Windows names, and a stored account keeps the
 * name it was saved with; PHP on Ubuntu knows only the current ones, and
 * converting a time with another throws. LibraryFunctions::time_zone_name() is
 * the one place that resolves them. base.js holds the same old names for the
 * pages' own lists, and this suite holds that table to the zone library.
 *
 * Run: php tests/run.php --filter=time_zone_name
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A name becomes the current one');
$cases = array(
	'Europe/Berlin' => 'Europe/Berlin', 'UTC' => 'UTC',
	'Asia/Calcutta' => 'Asia/Kolkata', 'Europe/Kiev' => 'Europe/Kyiv', 'US/Eastern' => 'America/New_York',
	'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
	'India Standard Time' => 'Asia/Kolkata', 'Pacific Standard Time' => 'America/Los_Angeles',
	'asia/kolkata' => 'Asia/Kolkata', ' Asia/Tokyo ' => 'Asia/Tokyo',
	'Mars/Base' => '', '' => '', '+05:30' => '', 'UTC; DROP' => '', 'Etc/Unknown' => '', str_repeat('a', 65) => '',
);
foreach ($cases as $given => $want) {
	$got = LibraryFunctions::time_zone_name($given);
	check($got === $want, json_encode(substr((string)$given, 0, 40)) . ' is ' . ($want === '' ? 'no zone' : $want), $got);
}
check(LibraryFunctions::time_zone_name(null) === '' && LibraryFunctions::time_zone_name(array('UTC')) === '',
	'nothing, or something that is not text, is no zone');

section('A stored old name still converts');
check(LibraryFunctions::convert_time('2026-12-28 10:00:00', 'UTC', 'Europe/Kiev', 'H:i') === '12:00',
	'an account saved as Europe/Kiev reads its own time');
check(LibraryFunctions::convert_time('2026-12-28 12:00:00', 'Europe/Kiev', 'UTC', 'H:i') === '10:00', 'and its own time is stored right');
$threw = false;
try { LibraryFunctions::time_zone('Mars/Base'); } catch (Throwable $e) { $threw = true; }
check($threw, 'a name nobody knows still throws');

section('A site set to an old name');
// The settings page offered Europe/Kiev until it listed only current names.
harness_set_setting_mem('default_timezone', 'Europe/Kiev');
foreach (array('hourly', 'daily', 'weekly') as $frequency) {
	$task = new ScheduledTask();
	$task->set('sct_is_active', true);
	$task->set('sct_frequency', $frequency);
	$task->set('sct_schedule_time', '00:00:00');
	$task->set('sct_schedule_day_of_week', $frequency === 'weekly' ? LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s'), 'UTC', 'Europe/Kyiv', 'w') : null);
	$next = null;
	try { $due = $task->is_due(); $next = $task->get_next_run_time(); } catch (Throwable $e) { $due = $e->getMessage(); }
	check($due === true && $next instanceof DateTime && $next->getTimezone()->getName() === 'Europe/Kyiv',
		"its $frequency tasks are due and have a next run", json_encode($due));
}
$entry = new CalendarEntry();
$entry->set('cal_timezone', 'Europe/Kiev');
$entry->set('cal_start_local', '2026-07-01 09:00:00');
$entry->set('cal_end_local', '2026-07-01 10:00:00');
$times = (new ReflectionMethod('IcsExporter', 'times'))->invoke(null, $entry);
check(($times['tzid'] ?? '') === 'Europe/Kyiv' && $times['start_local'] === '2026-07-01 09:00:00',
	'a calendar entry is exported in its own zone, so a repeat keeps its hour across a clock change', json_encode($times));
$sent = (new ReflectionClass('EmailTemplateRenderer'))->newInstanceWithoutConstructor();
$values = array('when' => new DateTime('2026-12-28 10:00:00', new DateTimeZone('UTC')), 'zone' => 'Europe/Kiev');
$filled = (new ReflectionMethod($sent, '_substitute_variables'))->invoke($sent, 'At *when|H:i|zone*', $values);
check($filled === 'At 12:00', 'an email writes a time in it', json_encode($filled));

section('The list people choose from');
$list = Address::get_timezone_drop_array();
check(array_key_first($list) === 'UTC' && isset($list['Europe/Kyiv'], $list['Asia/Kolkata']) && !isset($list['Europe/Kiev'])
	&& count($list) === count(DateTimeZone::listIdentifiers()), 'every zone this server knows, UTC first, and none it does not', (string)count($list));
$kept = Address::get_timezone_drop_array('Europe/Kiev');
check(($kept['Europe/Kiev'] ?? '') === 'Europe/Kyiv' && !isset($kept['Europe/Kyiv']) && count($kept) === count($list),
	'a form showing an account saved as Europe/Kiev keeps it chosen, under its current name');
check(Address::get_timezone_drop_array('Asia/Tokyo') === $list && Address::get_timezone_drop_array(null) === $list
	&& Address::get_timezone_drop_array('Mars/Base') === $list, 'a current name, none, or one nobody knows adds nothing');
check((Address::get_timezone_drop_array('Etc/GMT')['Etc/GMT'] ?? '') === 'Etc/GMT', 'a real zone no list offers stays chosen');

section('The table in base.js');
$js = (string)file_get_contents(PathHelper::getIncludePath('assets/js/base.js'));
preg_match('/const JOINERY_OLD_ZONE_NAMES = \{(.*?)\};/s', $js, $m);
preg_match_all("/'([^']+)': '([^']+)'/", $m[1] ?? '', $pairs);
$table = array_combine($pairs[1], $pairs[2]);
$needed = array();
foreach (DateTimeZone::listIdentifiers() as $zone) {
	// The name ICU, which browsers use, gives this zone.
	$name = IntlTimeZone::getCanonicalID($zone);
	if ($name !== false && $name !== $zone) { $needed[$name] = $zone; }
}
check(count($needed) >= 20 && array_diff_assoc($needed, $table) === array(),
	'it holds every zone browsers call by another name than the lists here', json_encode(array_diff_assoc($needed, $table)));
$listed = DateTimeZone::listIdentifiers();
$wrong = array_filter($table, function ($current, $old) use ($listed) {
	return !in_array($current, $listed, true) || LibraryFunctions::time_zone_name($old) === ''
		|| IntlTimeZone::getCanonicalID($old) !== IntlTimeZone::getCanonicalID($current);
}, ARRAY_FILTER_USE_BOTH);
check($wrong === array(), 'each is the same zone under a name the lists hold, and the server takes the old name too', json_encode($wrong));

harness_finish();
