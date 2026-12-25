<?php
/** @joinery-test
 * name: sandbox_pages
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/Sandbox*.php, public_html/utils/sandbox_*.php, public_html/data/sandbox_*.php, public_html/adm/admin_sandbox_*.php, public_html/docs/examples/notes_sample/**, public_html/tests/lib/sandbox.php]
 * timeout: 240
 */
/**
 * Manifest-rendered UI (plugin_tiers.md WP4): a sandboxed plugin's admin
 * and profile pages, its menus, its settings, and door 4 (a form the plugin
 * answers through SandboxHost), against a stand-in runner.
 *
 * What is pinned here:
 *  - activation adds the plugin's admin menu (one entry per admin page) and a
 *    member menu entry per profile page, and seeds its declared settings;
 *  - its settings are declarations like any (named sbx_{plugin}__{name}),
 *    pass the declaration schema, save through SettingsWriter on its page,
 *    are validated as declared, and reach the plugin by their manifest names;
 *  - a table section shows the plugin's own rows;
 *  - a form section is sent to the runner with exactly the declared fields, the
 *    user who asked, the plugin's limits, settings and declared hosts, and
 *    what the plugin answers is shown; a plugin error is shown as one;
 *  - where the fence cannot run the plugin the page says why and the call is
 *    logged as unavailable;
 *    a plugin that ran out of time, or both UI slots taken, is said too;
 *  - a profile form is answered for the member who submitted it.
 *
 * Run: php tests/run.php db --filter=sandbox_pages
 *
 * @version 1.5 - its secret is refused at level 8 and saved at the level that may set one
 * @version 1.4 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.3 - slots are filled in this run's own lock folder (sandbox_lock_dir())
 * @version 1.2 - its model is a model file; a table section names its own columns (spec sandboxed_plugin_model_files)
 * @version 1.1 - the platform's runner is the fence; a fixture with no plugin user is unavailable, saying why
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/logic.php');
require_once(__DIR__ . '/../../lib/sandbox.php');
require_once(__DIR__ . '/../../lib/http.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();

$sign_in = function (User $user) {
	// A session started later (FormWriter starts one) would replace what is
	// set here, so it is started first.
	if (session_status() === PHP_SESSION_NONE) {
		@session_start();
	}
	$_SESSION['usr_user_id'] = (int)$user->key;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = (int)$user->get('usr_permission');
	$_SESSION['saved_messages'] = array();
};
$last_message = function () {
	$messages = $_SESSION['saved_messages'] ?? array();
	$last = end($messages);
	return $last ? array('text' => (string)$last->message, 'type' => $last->display_type) : array('text' => '', 'type' => null);
};
// Settings are memoized per process; forget the plugin's after a write.
$forget_settings = function (string $plugin) {
	foreach (SandboxPlugins::manifest($plugin)->settings() as $setting) {
		Globalvars::get_instance()->forget_setting(SandboxManifest::settingName($plugin, $setting['name']));
	}
};
$logs = function (string $plugin) use ($db) {
	$q = $db->prepare('SELECT sbl_kind, sbl_name, sbl_status, sbl_message, sbl_calls, sbl_usr_user_id FROM sbl_sandbox_logs WHERE sbl_plugin = ? ORDER BY sbl_sandbox_log_id');
	$q->execute(array($plugin));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};

try {
	section('A plugin with pages, settings and a model');
	$p = sandbox_fixture_plugin(array(
		'outbound_hosts' => array('hooks.example.com'),
		'limits' => array('memory_mb' => 8, 'timeout_ms' => 400),
		'settings' => array(
			array('name' => 'channel', 'label' => 'Channel', 'type' => 'text', 'default' => 'general', 'required' => true),
			array('name' => 'webhook_url', 'label' => 'Webhook URL', 'type' => 'url', 'secret' => true),
			array('name' => 'enabled', 'label' => 'Enabled', 'type' => 'boolean', 'default' => true),
		),
		'admin_pages' => array(
			array('slug' => 'main', 'title' => 'Main', 'sections' => array(
				array('type' => 'text', 'text' => 'Hello admins.'),
				array('type' => 'table', 'model' => 'Thing', 'columns' => array('title', 'qpg_qty', 'create_time'), 'order' => 'qty'),
				array('type' => 'form', 'handler' => 'greet', 'submit_label' => 'Greet', 'fields' => array(
					array('name' => 'who', 'label' => 'Who', 'type' => 'text', 'required' => true),
					array('name' => 'loud', 'label' => 'Loud', 'type' => 'boolean'),
					array('name' => 'mood', 'label' => 'Mood', 'type' => 'select', 'options' => array('happy' => 'Happy', 'calm' => 'Calm')),
				)),
				array('type' => 'settings'),
			)),
			array('slug' => 'second', 'title' => 'Second', 'sections' => array(array('type' => 'text', 'text' => 'Two.'))),
		),
		'profile_pages' => array(array('slug' => 'hello', 'title' => 'Hello', 'sections' => array(
			array('type' => 'text', 'text' => 'Hi member.'),
			array('type' => 'form', 'handler' => 'hello', 'fields' => array(array('name' => 'note', 'label' => 'Note', 'type' => 'textarea'))),
		))),
		'menu' => array('title' => 'HarnessTest menu'),
	), array('files' => array('data/items_class.php' => sandbox_model_file('Thing', 'qpg', array(
		'title' => array('type' => 'varchar(255)'),
		'qty'   => array('type' => 'int8'),
	)))));
	$name = $p['name'];
	$pm = PluginManager::getInstance();
	$pm->install($name, false);
	sandbox_approve($name);
	$pm->activate($name);
	SandboxPlugins::reset();
	SandboxModels::reset();
	SettingsDeclarations::reset();
	check(SandboxPlugins::isActive($name), 'The plugin is active');

	section('Menus');
	$slugs = $db->prepare('SELECT amu_slug, amu_defaultpage, amu_location FROM amu_admin_menus WHERE amu_slug LIKE ? ORDER BY amu_slug');
	$slugs->execute(array('sbx-' . $name . '%'));
	$menu = $slugs->fetchAll(PDO::FETCH_ASSOC);
	$menu_slugs = array_column($menu, 'amu_slug');
	check(in_array('sbx-' . $name, $menu_slugs, true) && in_array('sbx-' . $name . '-main', $menu_slugs, true)
		&& in_array('sbx-' . $name . '-second', $menu_slugs, true), 'An admin entry holding a link to each admin page', implode(', ', $menu_slugs));
	check(in_array(SandboxPluginManager::profileMenuSlug($name, 'hello'), $menu_slugs, true), 'and a member menu entry for the profile page, under its own slug');

	section('Settings');
	$channel = SandboxManifest::settingName($name, 'channel');
	$secret = SandboxManifest::settingName($name, 'webhook_url');
	check(SettingsDeclarations::get($channel) !== null && SettingsDeclarations::isSecret($secret), 'Its settings are declarations, the secret one secret');
	check(isset(SettingsDeclarations::active()[$channel]), 'and active');
	$own_errors = array_values(array_filter(SettingsDeclarations::schemaErrors(), function ($e) use ($name) { return strpos($e, $name) !== false; }));
	check($own_errors === array(), 'They pass the declaration schema', implode(' | ', $own_errors));
	$row = $db->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
	$row->execute(array($channel));
	check($row->fetchColumn() === 'general', 'Defaults are seeded on activation');
	check(SandboxSettings::values($name) === array('channel' => 'general', 'webhook_url' => '', 'enabled' => '1'),
		'The plugin is handed them by their manifest names', json_encode(SandboxSettings::values($name)));

	$admin = make_user('SbxAdmin', 8);
	$sign_in($admin);
	$page_logic = 'adm/logic/admin_sandbox_page_logic.php';
	$new_settings = array(
		'plugin' => $name, 'page' => 'main', 'action' => 'settings',
		$channel => 'random', $secret => 'https://hooks.example.com/abc', 'enabled' => '',
	);
	$result = harness_call_logic($page_logic, 'admin_sandbox_page_logic', $new_settings, 'POST');
	$forget_settings($name);
	check(!$result->redirect && SandboxSettings::values($name) === array('channel' => 'general', 'webhook_url' => '', 'enabled' => '1'),
		'A save that sets its secret is refused whole below level ' . SettingsWriter::SECRET_WRITE_PERMISSION, json_encode(SandboxSettings::values($name)));
	$sign_in(make_user('SbxKeyAdmin', SettingsWriter::SECRET_WRITE_PERMISSION));
	$result = harness_call_logic($page_logic, 'admin_sandbox_page_logic', $new_settings, 'POST');
	check(!$result->error && $result->redirect, 'The settings section saves at that level', (string)$result->error);
	$forget_settings($name);
	$values = SandboxSettings::values($name);
	check($values['channel'] === 'random' && $values['webhook_url'] === 'https://hooks.example.com/abc',
		'and the plugin sees the new values', json_encode($values));
	$_SESSION['saved_messages'] = array();
	harness_call_logic($page_logic, 'admin_sandbox_page_logic', array(
		'plugin' => $name, 'page' => 'main', 'action' => 'settings', $channel => 'x', $secret => 'not a url',
	), 'POST');
	$forget_settings($name);
	check(SandboxSettings::values($name)['webhook_url'] === 'https://hooks.example.com/abc', 'A value failing its declared rule is refused');
	$sign_in($admin);

	section('The admin page');
	$class = SandboxManifest::classFor($name, 'Thing');
	foreach (array(array('B', 9), array('A', 2)) as list($title, $qty)) {
		$item = new $class(NULL);
		$item->set('qpg_title', $title);
		$item->set('qpg_qty', $qty);
		$item->save();
	}
	$result = harness_call_logic($page_logic, 'admin_sandbox_page_logic', array('plugin' => $name, 'page' => 'main'), 'GET');
	check(!$result->error, 'It renders', (string)$result->error);
	$vars = $result->data ?? array();
	$table = null;
	foreach ($vars['sections'] ?? array() as $s) {
		if ($s['section']['type'] === 'table') {
			$table = $s;
		}
	}
	$titles = array();
	if ($table) {
		foreach ($table['rows'] as $r) {
			$titles[] = $r->get('qpg_title');
		}
	}
	check($titles === array('A', 'B'), 'The table shows the plugin\'s rows in its declared order', json_encode($titles));
	check(array_keys($table['columns'] ?? array()) === array('qpg_title', 'qpg_qty', 'qpg_create_time'),
		'Its columns are the model\'s own, named with or without the prefix', json_encode(array_keys($table['columns'] ?? array())));
	$result = harness_call_logic($page_logic, 'admin_sandbox_page_logic', array('plugin' => $name, 'page' => 'nope'), 'GET');
	check((bool)$result->error, 'A page it does not declare is refused');

	section('A form the server cannot run yet');
	// The platform's runner, the fence: this fixture has no plugin user (the
	// root step has not seen it), so the call is unavailable and says why.
	check(SandboxHost::$runner === null, 'The platform\'s own runner is in place');
	$why = SandboxRunner::unavailable($name);
	check($why !== null, 'The fixture cannot be run here', (string)$why);
	$_SESSION['saved_messages'] = array();
	harness_call_logic($page_logic, 'admin_sandbox_page_logic', array(
		'plugin' => $name, 'page' => 'main', 'action' => 'form', 'section' => 2, 'sbx_who' => 'Ann',
	), 'POST');
	$m = $last_message();
	check($m['type'] === DisplayMessage::MESSAGE_WARNING && strpos($m['text'], (string)$why) !== false,
		'The page says why the plugin cannot run', $m['text']);
	$l = $logs($name);
	check(count($l) === 1 && $l[0]['sbl_status'] === 'unavailable' && $l[0]['sbl_kind'] === 'ui' && $l[0]['sbl_name'] === 'greet'
		&& $l[0]['sbl_message'] === mb_substr((string)$why, 0, 500),
		'and the call is logged as unavailable, saying why', json_encode($l));


	section('A form the plugin answers');
	$host = sandbox_stand_in_runner(array('on_ui' => array('ok' => true, 'output' => array('message' => 'Hello, Ann!'),
		'calls' => array(array('door' => 'log', 'target' => 'info', 'status' => 'ok', 'detail' => 'greeted')), 'duration_ms' => 3)));
	$_SESSION['saved_messages'] = array();
	harness_call_logic($page_logic, 'admin_sandbox_page_logic', array(
		'plugin' => $name, 'page' => 'main', 'action' => 'form', 'section' => 2,
		'sbx_who' => '  Ann ', 'sbx_loud' => '1', 'sbx_mood' => 'calm', 'sbx_extra' => 'not declared',
	), 'POST');
	$m = $last_message();
	check($m['type'] === DisplayMessage::MESSAGE_ANNOUNCEMENT && $m['text'] === 'Hello, Ann!', 'The plugin\'s answer is shown', $m['text']);
	$sent = $host['requests']();
	$req = end($sent) ?: array();
	check(($req['plugin'] ?? '') === $name && ($req['export'] ?? '') === 'on_ui', 'The runner is asked to run on_ui for this plugin');
	check(($req['input']['handler'] ?? '') === 'greet', 'with the handler');
	check(($req['input']['values'] ?? null) === array('who' => 'Ann', 'loud' => true, 'mood' => 'calm'),
		'only the declared fields, trimmed and typed', json_encode($req['input']['values'] ?? null));
	check(($req['input']['user']['id'] ?? 0) === (int)$admin->key, 'and who asked');
	check(($req['limits'] ?? null) === array('memory_mb' => 8, 'timeout_ms' => 400), 'its limits');
	check(($req['settings']['channel'] ?? '') === 'random' && ($req['settings']['webhook_url'] ?? '') === 'https://hooks.example.com/abc',
		'its settings, the secret opened');
	check(($req['outbound_hosts'] ?? null) === array('hooks.example.com'), 'its declared hosts');
	check(!array_key_exists('module', $req), 'and no file path: the runner finds the plugin by its name');
	$l = $logs($name);
	$last = end($l);
	check($last['sbl_status'] === 'ok' && strpos((string)$last['sbl_calls'], 'greeted') !== false && (int)$last['sbl_usr_user_id'] === (int)$admin->key,
		'The call is logged with what the plugin did', json_encode($last));

	$host['set_replies'](array('on_ui' => array('ok' => true, 'output' => array('status' => 'error', 'errors' => array('who' => 'Too short')))));
	$_SESSION['saved_messages'] = array();
	harness_call_logic($page_logic, 'admin_sandbox_page_logic', array(
		'plugin' => $name, 'page' => 'main', 'action' => 'form', 'section' => 2, 'sbx_who' => 'A',
	), 'POST');
	$m = $last_message();
	check($m['type'] === DisplayMessage::MESSAGE_WARNING && strpos($m['text'], 'who: Too short') !== false, 'A plugin error is shown as one', $m['text']);

	// The admin renderer escapes a message, so an admin's carries plain text.
	$host['set_replies'](array('on_ui' => array('ok' => true, 'output' => array('message' => "Tom's <b>list</b>"))));
	$_SESSION['saved_messages'] = array();
	harness_call_logic($page_logic, 'admin_sandbox_page_logic', array(
		'plugin' => $name, 'page' => 'main', 'action' => 'form', 'section' => 2, 'sbx_who' => 'Tom',
	), 'POST');
	check($last_message()['text'] === "Tom's <b>list</b>", 'An admin\'s message is the plugin\'s plain text, escaped once by its renderer', $last_message()['text']);

	$host['set_replies'](array('on_ui' => array('ok' => false, 'timed_out' => true, 'duration_ms' => 400)));
	$_SESSION['saved_messages'] = array();
	harness_call_logic($page_logic, 'admin_sandbox_page_logic', array(
		'plugin' => $name, 'page' => 'main', 'action' => 'form', 'section' => 2, 'sbx_who' => 'Ann',
	), 'POST');
	$m = $last_message();
	check(stripos($m['text'], 'did not respond in time') !== false, 'A plugin its runner cut off for time is said to have not responded in time', $m['text']);
	$l = $logs($name);
	check(end($l)['sbl_status'] === 'timeout', 'and logged as a timeout', json_encode(end($l)));

	$host['set_replies'](array('on_ui' => 'not an answer'));
	$result = SandboxHost::ui($name, 'greet', array(), $admin);
	check($result['status'] === SandboxLog::STATUS_ERROR, 'A runner that returns no answer is an error, not a success', json_encode($result));
	SandboxHost::$runner = function () { throw new RuntimeException('boom'); };
	$result = SandboxHost::ui($name, 'greet', array(), $admin);
	check($result['status'] === SandboxLog::STATUS_ERROR && strpos($result['message'], 'boom') === false,
		'nor is one that throws, and what it threw is not shown', json_encode($result));
	$host = sandbox_stand_in_runner(array('on_ui' => array('ok' => true, 'output' => array('message' => 'Noted.'))));

	section('Two UI calls at once, and no more');
	$dir = sandbox_lock_dir();   // this run's own lock folder (tests/lib/sandbox.php)
	$held = array();
	for ($i = 0; $i < SandboxHost::UI_SLOTS; $i++) {
		$fh = fopen($dir . '/ui_slot_' . $i . '.lock', 'c');
		flock($fh, LOCK_EX);
		$held[] = $fh;
	}
	$result = SandboxHost::ui($name, 'greet', array(), $admin);
	check($result['status'] === SandboxLog::STATUS_BUSY, 'With both slots in use a third call is refused at once');
	foreach ($held as $fh) {
		flock($fh, LOCK_UN);
		fclose($fh);
	}
	$mine = fopen($dir . '/ui_user_' . (int)$admin->key . '.lock', 'c');
	flock($mine, LOCK_EX);
	$result = SandboxHost::ui($name, 'greet', array(), $admin);
	check($result['status'] === SandboxLog::STATUS_BUSY && strpos($result['message'], 'your last request') !== false,
		'One person has one call at a time', $result['message']);
	flock($mine, LOCK_UN);
	fclose($mine);

	section('A profile page');
	$host['set_replies'](array('on_ui' => array('ok' => true, 'output' => array('message' => 'Noted.'))));
	$member = make_user('SbxMember', 0);
	$sign_in($member);
	$member_logic = 'logic/sandbox_page_logic.php';
	$result = harness_call_logic($member_logic, 'sandbox_page_logic', array('plugin' => $name, 'page' => 'hello'), 'GET');
	check(!$result->error && ($result->data['page']['slug'] ?? '') === 'hello', 'It renders for a member', (string)$result->error);
	$_SESSION['saved_messages'] = array();
	$result = harness_call_logic($member_logic, 'sandbox_page_logic', array('plugin' => $name, 'page' => 'hello', 'action' => 'form', 'section' => 1, 'sbx_note' => 'hi'), 'POST');
	$sent = $host['requests']();
	$req = end($sent) ?: array();
	check(($req['input']['handler'] ?? '') === 'hello' && ($req['input']['user']['id'] ?? 0) === (int)$member->key
		&& ($req['input']['values'] ?? null) === array('note' => 'hi'),
		'Its form is answered for the member who sent it', json_encode($req['input'] ?? null));
	check($last_message()['text'] === 'Noted.', 'and the answer is shown');
	check(($result->data['result']['ok'] ?? null) === true && ($result->data['result']['lines'] ?? null) === array('Noted.'),
		'and returned for an API caller', json_encode($result->data));
	harness_call_logic($member_logic, 'sandbox_page_logic', array('plugin' => $name, 'page' => 'hello', 'section' => 1, 'values' => array('note' => 'from the app')), 'POST');
	$sent = $host['requests']();
	$req = end($sent) ?: array();
	check(($req['input']['values'] ?? null) === array('note' => 'from the app'), 'An app sends the fields as values', json_encode($req['input']['values'] ?? null));
	$catalog = ApiLogicEndpoint::actionCatalog();
	check(isset($catalog['sandbox_page']), 'It is the API action sandbox_page');
	check(isset($catalog['sandbox_page']) && !ApiLogicEndpoint::machineKeyCanCall($catalog['sandbox_page']['meta']),
		'for a person\'s credential only, never a machine key');
	$m = SandboxManifest::fromArray(array('name' => 'askspage', 'title' => 'x', 'version' => '1.0.0', 'platform' => 1, 'id' => '0123456789abcdef0123456789abcdef',
		'permissions' => array('actions' => array('sandbox_page'))));
	check(count(preg_grep('~sandbox_page~', SandboxCompatibility::problems($m))) === 1,
		'so a sandboxed plugin cannot ask for it');
	$machine = make_machine_key((int)$member->key, harness_fixture_name('sbx mach'), 4);
	$res = harness_request('POST', '/api/v1/action/sandbox_page', array(
		'headers' => array('public-key: ' . $machine['api_key']->get('apk_public_key'), 'secret-key: ' . $machine['secret_key']),
		'body'    => array('plugin' => $name, 'page' => 'hello', 'section' => 1, 'values' => array('note' => 'by machine')),
	));
	check($res['status'] === 403, 'A machine key calling it is refused', 'status ' . $res['status']);
	$host['set_replies'](array('on_ui' => array('ok' => true, 'output' => array('message' => "Tom's <b>list</b>"))));
	$_SESSION['saved_messages'] = array();
	harness_call_logic($member_logic, 'sandbox_page_logic', array('plugin' => $name, 'page' => 'hello', 'section' => 1, 'sbx_note' => 'x'), 'POST');
	check($last_message()['text'] === 'Tom&#039;s &lt;b&gt;list&lt;/b&gt;', 'A member\'s message is escaped for the renderer that prints HTML', $last_message()['text']);

	section('The plugin author\'s words, drawn on the admin page');
	$sign_in($admin);
	$web_admin = make_user('SbxWebAdmin', 10);
	$jar = harness_jar_new('sbxpg');
	check(harness_web_login($jar, $web_admin->get('usr_email'), 'TestPassword_SbxWebAdmin') !== null, 'A superadmin signs in');
	$marked = new $class(NULL);
	$marked->set('qpg_title', '<img src=x onerror=alert(1)> Title');
	$marked->set('qpg_qty', 5);
	$marked->save();
	$page_html = harness_request('GET', SandboxPluginManager::adminPageUrl($name, 'main'), array('jar' => $jar, 'accept' => null));
	check($page_html['status'] === 200 && strpos($page_html['body'], 'Hello admins.') !== false, 'The admin page renders', (string)$page_html['status']);
	check(strpos($page_html['body'], '<img src=x onerror') === false && strpos($page_html['body'], '&lt;img src=x onerror=alert(1)&gt; Title') !== false
		&& strpos($page_html['body'], '&amp;lt;img') === false, 'A value the plugin stored is printed as text, escaped once, never as markup');

	section('An inactive plugin has no pages');
	$sign_in($admin);
	// The fixture's lifecycle, not the admin's act: deactivating is level 10.
	SystemBase::server_initiated_write(function () use ($pm, $name) { $pm->deactivate($name); });
	SandboxPlugins::reset();
	$result = harness_call_logic($page_logic, 'admin_sandbox_page_logic', array('plugin' => $name, 'page' => 'main'), 'GET');
	check((bool)$result->error, 'Its admin page is refused');
	$slugs->execute(array('sbx-' . $name . '%'));
	check($slugs->fetchAll() === array(), 'and its menu entries are gone');

} catch (\Throwable $e) {
	check(false, 'suite ran to completion', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission']);
harness_finish();
