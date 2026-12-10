<?php
/** @joinery-test
 * name: release_tracked_refs
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The cards a release finishes (spec issue_tracking, WP5).
 *
 *   - which lines of a commit message name a card;
 *   - the numbers between two commits of a throwaway repository, and nothing
 *     when the earlier commit is missing or is not an ancestor;
 *   - the task tells a made-up tracker once per card, with the version, and
 *     never tells one release twice.
 *
 * Run: php tests/run.php db --filter=release_tracked_refs
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

// ---------------------------------------------------------------------------
section('Which lines name a card');

check(ReleaseTrackedRefs::parse(array('Fix the thing', '', '- Card 412', '- Raise version')) === array(412), 'A bullet of its own names a card');
check(ReleaseTrackedRefs::parse(array('- Cards 9, 3,9', '  - card 20  ')) === array(3, 9, 20), 'Several, any case, each once, ascending');
check(ReleaseTrackedRefs::parse(array('Card 5', '- Card 5 is fixed', '- See Card 5', '- Card', '- Card 0', '- Card x')) === array(), 'Anything else on the line names none');

// ---------------------------------------------------------------------------
section('The commits between two releases');

$repo = harness_scratch_dir('release_tracked_refs');
$git = function (array $args) use ($repo) {
	$r = ReleaseCommit::git($repo, array_merge(array('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false'), $args));
	if ($r['exit'] !== 0) { throw new RuntimeException('git ' . implode(' ', $args) . ': ' . implode("\n", $r['out'])); }
	return $r['out'];
};
$commit = function (string $message) use ($git, $repo) {
	file_put_contents($repo . '/f.txt', bin2hex(random_bytes(6)));
	$git(array('add', 'f.txt'));
	$git(array('commit', '-q', '-m', $message));
	return trim($git(array('rev-parse', 'HEAD'))[0]);
};
// ReleaseCommit asks who owns a repository; a site root answers from this file.
mkdir($repo . '/config');
file_put_contents($repo . '/config/tree_owner', posix_getpwuid(posix_geteuid())['name']);
$git(array('init', '-q', '-b', 'main'));
$a = $commit("First\n\n- Card 1");
$b = $commit("Second\n\n- Did a thing\n- Card 7");
$c = $commit("Third\n\n- Card 12\n- Card 7");
$git(array('checkout', '-q', '-b', 'side', $a));
$side = $commit("Side\n\n- Card 99");

$r = ReleaseTrackedRefs::between($repo, $a, $c);
check($r['refs'] === array(7, 12) && $r['note'] === '', 'The cards named after the last release, not the ones it already shipped', json_encode($r));
$r = ReleaseTrackedRefs::between($repo, $c, $c);
check($r['refs'] === array() && $r['note'] === '', 'Nothing new, nothing named');
$r = ReleaseTrackedRefs::between($repo, null, $c);
check($r['refs'] === array() && $r['note'] !== '', 'No earlier commit on record: nothing, and it says so', $r['note']);
$r = ReleaseTrackedRefs::between($repo, $side, $c);
check($r['refs'] === array() && strpos($r['note'], 'not an ancestor') !== false, 'An earlier commit that is not an ancestor: nothing, and it says so', $r['note']);
$r = ReleaseTrackedRefs::between($repo, $a, null);
check($r['refs'] === array() && $r['note'] !== '', 'A release with no commit: nothing');

// ---------------------------------------------------------------------------
section('The task tells the tracker');

$told = array();
$tracker = 'reltest.t' . substr(bin2hex(random_bytes(4)), 0, 8);
Tracking::tracker($tracker, array(
	'label'    => 'Test',
	'released' => function (string $ref, string $detail) use (&$told) { $told[] = $ref . '@' . $detail; },
));

$settings = Globalvars::get_instance();
$was_upto = (string)$settings->get_setting(ReleaseTrackedRefs::UPTO_SETTING);
$rows = array();
harness_defer(function () use (&$rows, $was_upto) {
	foreach ($rows as $row) { $row->permanent_delete(); }
	Setting::put(ReleaseTrackedRefs::UPTO_SETTING, $was_upto);
});

$release = function (?string $refs, int $patch) use (&$rows) {
	$u = new Upgrade(NULL);
	$u->set('upg_major_version', 0);
	$u->set('upg_minor_version', 0);
	$u->set('upg_patch_version', $patch);
	$u->set('upg_name', 'release_tracked_refs_test');
	$u->set('upg_tracked_refs', $refs);
	$u->prepare();
	$u->save();
	$rows[] = $u;
	return $u;
};
$first = $release('7,12', 9001);
$none = $release(null, 9002);
Setting::put(ReleaseTrackedRefs::UPTO_SETTING, (string)((int)$first->key - 1));

$d = ReleaseTrackedRefs::deliver($tracker);
check($told === array('7@0.0.9001', '12@0.0.9001'), 'Each card hears the version once', json_encode($told));
check($d['releases'] === 1 && $d['cards'] === 2, 'One release, two cards', json_encode($d));
check((int)Globalvars::get_instance()->get_setting(ReleaseTrackedRefs::UPTO_SETTING) === (int)$first->key, 'It remembers the last release told; one naming no card is not counted');

$d = ReleaseTrackedRefs::deliver($tracker);
check(count($told) === 2 && $d['releases'] === 0, 'A second pass tells nobody again');

$later = $release('3', 9003);
ReleaseTrackedRefs::deliver($tracker);
check(end($told) === '3@0.0.9003', 'The next release is told on the next pass');

$release('4', 9004);
$d = ReleaseTrackedRefs::deliver('');
check($d['releases'] === 0 && count($told) === 3, 'With no tracker set, nobody is told and nothing is marked told');

Setting::put(ReleaseTrackedRefs::UPTO_SETTING, (string)(int)end($rows)->key);
require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/TellReleasedCards.php'));
$task = (new TellReleasedCards())->run(array());
check($task['status'] === 'success', 'The task reports success with nothing new', json_encode($task));

harness_finish();
