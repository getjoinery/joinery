<?php
/** @joinery-test
 * name: persona_feed_access
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The feed is the owner's own social account: what their friends wrote for
 * them, and pictures of those friends. A site has members and staff who are not
 * the owner, and none of them reads it, its pictures or its lists of senders,
 * or changes any of it. And a fetch, which drives the owner's one real browser
 * for half a minute, runs once at a time however it is asked for.
 *
 * Run: php tests/run.php db --only=plugins/persona_browser/tests/feed_access_test.php
 *
 * @version 1.1 - a failed fetch is an error
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/http.php');
require_once(PathHelper::getIncludePath('plugins/persona_browser/tasks/FetchFeedTask.php'));

if (!PluginHelper::isPluginActive('persona_browser')) {
	harness_skip('the persona feed', 'the plugin is not active here');
	harness_finish();
}

$run = substr(md5(uniqid('', true)), 0, 6);
$persona = 'harness-' . $run;
$post = new PersonaFeedItem(NULL);
foreach (array('pfi_owner_user_id' => PersonaFeedItem::OWNER_INSTANCE, 'pfi_persona' => $persona, 'pfi_dedup_key' => 'hash:' . $run,
		'pfi_author' => 'Friend ' . $run, 'pfi_message' => 'words', 'pfi_media' => '[]', 'pfi_first_seen_time' => gmdate('Y-m-d H:i:s')) as $column => $value) {
	$post->set($column, $value);
}
$post->save();
harness_register_model('PersonaFeedItem', (int)$post->key);
$story = new PersonaStory(NULL);
foreach (array('pss_owner_user_id' => PersonaFeedItem::OWNER_INSTANCE, 'pss_persona' => $persona, 'pss_story_key' => 's' . $run,
		'pss_author' => 'Friend ' . $run, 'pss_first_seen_time' => gmdate('Y-m-d H:i:s')) as $column => $value) {
	$story->set($column, $value);
}
$story->save();
harness_register_model('PersonaStory', (int)$story->key);
$picture = 'harness_' . $run . '.jpg';
file_put_contents(PersonaFeedItem::media_cache_dir() . '/' . $picture, 'PICTURE' . $run);
harness_defer(function () use ($picture, $persona) {
	@unlink(PersonaFeedItem::media_cache_dir() . '/' . $picture);
	foreach (array(new MultiPersonaAllowedSender(array('pas_persona' => $persona)), new MultiPersonaBlockedSender(array('pbs_persona' => $persona))) as $rows) {
		foreach ($rows as $row) { $row->permanent_delete(); }
	}
});

$jars = array();
foreach (array('a member' => 0, 'staff at level 9' => 9, 'the owner' => 10) as $who => $level) {
	$tag = 'Pf' . $level . $run;
	$jars[$who] = harness_jar_new($tag);
	$user = make_user($tag, $level);
	check(harness_web_login($jars[$who], $user->get('usr_email'), 'TestPassword_' . $tag) !== null, $who . ' is signed in');
}

section('The feed, its pictures and its senders open for the owner\'s level alone');
$admin = '/plugins/persona_browser/admin/';
foreach (array('admin_persona_feed' => 'My Feed', 'admin_persona_media?f=' . $picture => 'PICTURE' . $run, 'admin_persona_senders' => 'Allowed senders') as $page => $shows) {
	foreach ($jars as $who => $jar) {
		$got = harness_request('GET', $admin . $page, array('jar' => $jar, 'accept' => 'text/html'));
		$seen = $got['status'] === 200 && strpos($got['body'], $shows) !== false;
		check($seen === ($who === 'the owner'), $who . ($who === 'the owner' ? ' opens ' : ' does not open ') . strtok($page, '?'), $got['status'] . ', ' . strlen($got['body']) . ' bytes');
	}
}
foreach (array('/profile/persona_browser/feed', '/profile/persona_browser/media?f=' . $picture) as $old) {
	foreach ($jars as $who => $jar) {
		$got = harness_request('GET', $old, array('jar' => $jar, 'accept' => 'text/html'));
		check($got['status'] === 404, 'the member area has no ' . strtok($old, '?') . ' for ' . $who, (string)$got['status']);
	}
}

section('And so do its actions');
$actions = array(
	'feed_mark_ad'       => array('item_id' => (int)$post->key, 'is_ad' => true),
	'feed_mark_reviewed' => array('item_ids' => array((int)$post->key)),
	'feed_allow_sender'  => array('item_id' => (int)$post->key),
	'feed_block_sender'  => array('item_id' => (int)$post->key),
	'feed_hide_story'    => array('story_id' => (int)$story->key),
	'feed_hide_post'     => array('item_id' => (int)$post->key),
);
foreach ($jars as $who => $jar) {
	foreach ($actions as $action => $input) {
		$got = harness_request('POST', '/api/v1/action/persona_browser/' . $action,
			array('jar' => $jar, 'headers' => harness_csrf_header(harness_jar_csrf($jar)), 'body' => $input));
		$want = $who === 'the owner' ? 200 : 403;
		check($got['status'] === $want, $who . ($want === 200 ? ' may ' : ' may not ') . $action, $got['status'] . ' ' . substr($got['body'], 0, 160));
	}
	$now = new PersonaFeedItem((int)$post->key, TRUE);
	$changed = $now->get('pfi_owner_is_ad') !== null || $now->get('pfi_delete_time') || (new PersonaStory((int)$story->key, TRUE))->get('pss_delete_time')
		|| count(new MultiPersonaAllowedSender(array('pas_persona' => $persona))) || count(new MultiPersonaBlockedSender(array('pbs_persona' => $persona)));
	check((bool)$changed === ($who === 'the owner'), $who === 'the owner' ? 'the owner\'s own took effect' : 'and nothing changed for ' . $who);
}

section('One fetch at a time');
// Nothing listens here, so a fetch that starts says it could not reach the service.
harness_set_setting_mem('persona_browser_endpoint', 'http://127.0.0.1:9');
harness_set_setting_mem('persona_browser_token', 'x');
$settings = Globalvars::get_instance();
$other = new PDO('pgsql:host=localhost port=5432 dbname=' . $settings->get_setting('dbname'), $settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
$ask = $other->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))');
$ask->execute(array('persona_browser_fetch:' . $persona));
check((bool)$ask->fetchColumn(), 'another process is fetching');
$said = FetchFeedTask::fetchResult($persona);
check($said['new'] === 0 && strpos($said['message'], 'already running') !== false, 'a second fetch leaves it to that one', $said['message']);
$other->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute(array('persona_browser_fetch:' . $persona));
$said = FetchFeedTask::fetchResult($persona);
check(strpos($said['message'], 'already running') === false, 'the next one runs', $said['message']);
check($said['status'] === 'error' && strpos($said['message'], 'could not read the feed') !== false, 'and a fetch that could not reach the Mac is an error, not a success', json_encode($said));
$ask->execute(array('persona_browser_fetch:' . $persona));
check((bool)$ask->fetchColumn(), 'and has let go of its place afterwards');

harness_finish();
