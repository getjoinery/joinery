<?php
/** @joinery-test
 * name: released_cards
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Telling the cards a release shipped (ReleasedCards, Tell Released Cards).
 *
 *   - the first release a site sees is remembered and tells nobody;
 *   - a newer running release asks a made-up tracker what it held finished
 *     when that release was published, and tells each with the version, once;
 *   - an older or equal version, a release with no publish time, and no
 *     tracker set tell nobody and remember nothing.
 *
 * Run: php tests/run.php db --filter=released_cards
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

// The made-up tracker holds things finished at a time; one told is no longer waiting.
$waiting = array();   // ref => finished at
$asked = array();
$told = array();
$tracker = 'reltest.t' . substr(bin2hex(random_bytes(4)), 0, 8);
Tracking::tracker($tracker, array(
	'label'    => 'Test',
	'released' => function (string $ref, string $detail) use (&$told, &$waiting) { $told[] = $ref . '@' . $detail; unset($waiting[$ref]); },
	'finished_before' => function (string $time) use (&$waiting, &$asked) {
		$asked[] = $time;
		return array_map('strval', array_keys(array_filter($waiting, function ($at) use ($time) { return $at <= $time; })));
	},
));

$was_told = (string)Globalvars::get_instance()->get_setting(ReleasedCards::TOLD_SETTING);
harness_defer(function () use ($was_told) { Setting::put(ReleasedCards::TOLD_SETTING, $was_told); });
$told_setting = function (): string { return (string)Globalvars::get_instance()->get_setting(ReleasedCards::TOLD_SETTING); };
$release = function (string $version, string $published_at): array {
	return array('version' => $version, 'published_at' => $published_at);
};

// ---------------------------------------------------------------------------
section('The first release a site sees');

Setting::put(ReleasedCards::TOLD_SETTING, '');
$waiting = array('7' => '2020-01-01 10:00:00');
$d = ReleasedCards::deliver($tracker, $release('0.0.9001', '2020-01-02T00:00:00Z'));
check($told === array() && $asked === array(), 'It tells nobody: a card finished long ago did not ship in it', json_encode($told));
check($told_setting() === '0.0.9001' && $d['version'] === '0.0.9001', 'It is remembered', json_encode($d));

// ---------------------------------------------------------------------------
section('A newer release');

$waiting = array('7' => '2020-01-01 10:00:00', '12' => '2020-01-02 23:59:59', '3' => '2020-01-03 00:00:01');
$d = ReleasedCards::deliver($tracker, $release('0.0.9002', '2020-01-03T00:00:00Z'));
check($told === array('7@0.0.9002', '12@0.0.9002'), 'What was finished when it was published hears the version; what came after waits', json_encode($told));
check($asked === array('2020-01-03 00:00:00'), 'The tracker is asked as of the publish time, as a database time', json_encode($asked));
check($d['cards'] === 2 && $told_setting() === '0.0.9002', 'Two cards, and the version is remembered', json_encode($d));

$d = ReleasedCards::deliver($tracker, $release('0.0.9002', '2020-01-03T00:00:00Z'));
check(count($told) === 2 && $d['version'] === '', 'A second pass tells nobody again');
$d = ReleasedCards::deliver($tracker, $release('0.0.9001', '2020-01-09T00:00:00Z'));
check(count($told) === 2 && $told_setting() === '0.0.9002', 'An older version tells nobody and is not remembered');

$d = ReleasedCards::deliver($tracker, $release('0.0.9010', '2020-01-04T00:00:00Z'));
check(end($told) === '3@0.0.9010', 'A site that skipped releases tells the version it landed on (0.0.9010 is newer than 0.0.9002)', json_encode($told));

// ---------------------------------------------------------------------------
section('Nothing to go on');

$waiting = array('4' => '2020-01-05 00:00:00');
$d = ReleasedCards::deliver($tracker, $release('0.0.9011', ''));
check(count($told) === 3 && $told_setting() === '0.0.9010', 'A release that does not say when it was published tells nobody', json_encode($d));
$d = ReleasedCards::deliver($tracker, array());
check(count($told) === 3 && $told_setting() === '0.0.9010', 'A site running no logged release tells nobody');
$d = ReleasedCards::deliver('', $release('0.0.9011', '2020-01-06T00:00:00Z'));
check(count($told) === 3 && $told_setting() === '0.0.9010', 'With no tracker set, nobody is told and nothing is remembered');

require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/TellReleasedCards.php'));
Setting::put(ReleasedCards::TOLD_SETTING, '9999.0.0');
$task = (new TellReleasedCards())->run(array());
check($task['status'] === 'success' && $task['message'] !== '', 'The task reports success with nothing new', json_encode($task));

harness_finish();
