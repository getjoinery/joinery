<?php
/** @joinery-test
 * name: release_log_explanations
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * Explaining a public log entry the release ledger does not hold
 * (ReleaseLogExplanation, release_log_explain_logic):
 *
 *   - only an entry the tail holds as unaccounted for is explained, with a
 *     note that says something, and then it is no longer unaccounted for
 *   - the explanation is of those bytes: other bytes at that index stay raised
 *   - the action refuses anyone below level 10, an account with no second
 *     factor, and a confirmation not given in the last five minutes
 *   - the owner is told each time one is recorded
 *
 * Rows go to the test database and are deleted.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/release_log_explanations_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_test_mode();

// Before any output: a confirmation is kept against the browser session.
if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('release log explanations', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('email_dry_run', '1');

$origin = 'log.explain.test';
$clean = function () use ($origin) {
	foreach (new MultiReleaseLogExplanation(array('rlx_log_origin' => $origin)) as $row) {
		$row->permanent_delete();
	}
};
$clean();

$leaf = hash('sha256', 'the entry');
$state = array('unaccounted' => array(
	array('origin' => $origin, 'index' => 41, 'why' => 'no publish here recorded it', 'leaf_sha256' => $leaf, 'found_at' => 1700000000),
	array('origin' => $origin, 'index' => 42, 'why' => 'no publish here recorded it', 'leaf_sha256' => hash('sha256', 'another'), 'found_at' => 1700000000),
));
$open = function () use ($state) { return ReleaseLogTail::unaccounted($state, array(), ReleaseLogExplanation::all()); };

section('Explaining an entry');

$refused = function (callable $fn) { try { $fn(); return ''; } catch (ReleaseLogExplanationException $e) { return $e->getMessage(); } };
check(strpos($refused(function () use ($open, $origin) { ReleaseLogExplanation::explain($open(), $origin, 41, 'too short', 1); }), 'at least') !== false,
	'a note that says nothing is refused');
check(strpos($refused(function () use ($open, $origin) { ReleaseLogExplanation::explain($open(), $origin, 99, 'An entry nobody found, explained at length.', 1); }), 'not one') !== false,
	'an entry the tail does not hold is refused');
check(count($open()) === 2, 'nothing was recorded by a refusal');

$row = ReleaseLogExplanation::explain($open(), $origin, 41, 'Signed by the publishing box while its ledger was away.', 1);
check((int)$row->key > 0 && $row->get('rlx_leaf_sha256') === $leaf, 'an unaccounted entry is explained, by its bytes');
check(array_column($open(), 'index') === array(42), 'it is no longer unaccounted for; the other still is', json_encode(array_column($open(), 'index')));
$shown = ReleaseLogTail::explainedEntries($state, ReleaseLogExplanation::all());
check(count($shown) === 1 && $shown[0]['index'] === 41 && strpos($shown[0]['note'], 'ledger was away') !== false, 'it is listed with its explanation');
check(strpos($refused(function () use ($open, $origin) { ReleaseLogExplanation::explain($open(), $origin, 41, 'Explained a second time, at length.', 1); }), 'not one') !== false,
	'an entry is explained once');

$changed = $state;
$changed['unaccounted'][0]['leaf_sha256'] = hash('sha256', 'other bytes at that index');
check(count(ReleaseLogTail::unaccounted($changed, array(), ReleaseLogExplanation::all())) === 2, 'other bytes at an explained index are raised again');

section('The action: who may');

$session = SessionControl::get_instance();
$sid = session_id();
$db = DbConnector::get_instance()->get_db_link();
$clear_markers = function () use ($db, $sid) {
	$db->prepare("DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'stepup'")->execute(array($sid));
};
$clear_markers();
$kept_session = $_SESSION ?? array();
$admin9 = make_user('RlxNine', 9);
$plain10 = make_user('RlxTenPlain', 10);
$factor10 = make_user('RlxTenFactor', 10);
$factor10->enable_totp('JBSWY3DPEHPK3PXP');
$factor10->save();
$factor10->load();
$as = function (User $u) { $_SESSION['usr_user_id'] = $u->key; $_SESSION['loggedin'] = true; $_SESSION['permission'] = (int)$u->get('usr_permission'); };
$ask = function () use ($origin) {
	return harness_call_logic('plugins/server_manager/logic/release_log_explain_logic.php', 'release_log_explain_logic',
		array('origin' => $origin, 'index' => 42, 'note' => 'A note long enough to say something.'));
};

$as($admin9);
check(strpos((string)$ask()->error, 'Only a master admin') !== false, 'level 9 is refused', (string)$ask()->error);
$as($plain10);
check(strpos((string)$ask()->error, 'Add a second factor') !== false, 'a master admin with no second factor is refused (nothing owed is not confirmed)', (string)$ask()->error);
$as($factor10);
$r = $ask();
check(!empty($r->data['requires_stepup']), 'a master admin who has not just confirmed is asked to', (string)$r->error);
$session->stamp_second_factor();
$db->prepare("UPDATE pks_passkey_ceremonies SET pks_create_time = NOW() AT TIME ZONE 'UTC' - interval '400 seconds' WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'stepup'")->execute(array($sid));
check(!empty($ask()->data['requires_stepup']), 'a confirmation older than five minutes is not one');
$clear_markers();
$session->stamp_second_factor();
$r = $ask();
// Past every gate: this site does not publish releases, or (where it does) holds no such entry.
check(empty($r->data['requires_stepup']) && (strpos((string)$r->error, 'does not publish') !== false || strpos((string)$r->error, 'not one the log reader') !== false),
	'confirmed just now, the action goes on to the entry itself', (string)$r->error);
check(array_column($open(), 'index') === array(42), 'none of these recorded anything');
$clear_markers();
$_SESSION = $kept_session;

section('The action: what it declares, and what it tells the owner');

$d = release_log_explain_logic_descriptor();
check(($d['auth']['min_user_permission'] ?? null) === 10 && !empty($d['auth']['requires_browser_session']) && !empty($d['mutates']),
	'the action is a master admin\'s, in a browser session, and says it changes something');
check(ReleaseLogExplanation::$api_writable === false && ReleaseLogExplanation::$api_readable === false, 'no REST route reads or writes an explanation around the action');
$notice = release_log_explain_notice($origin, 41, 'Signed here.', 'admin@example.test', '2026-12-16 12:00 UTC');
check(strpos($notice, $origin . ' index 41') !== false && strpos($notice, 'admin@example.test') !== false && strpos($notice, 'Signed here.') !== false,
	'the owner\'s notice names the entry, who, and the explanation');

$clean();
harness_finish();
