<?php
/** @joinery-test
 * name: page_probe
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/logic/*_logic.php, public_html/plugins/**logic/*_logic.php, public_html/plugins/**admin/*.php]
 */

/**
 * The request side of page_probe (includes/PageProbe.php) and the list of
 * pages a probe never renders (specs/agent_recipes_and_vocabulary.md,
 * "page_probe {page, viewer}").
 *
 *   - REFUSED_PAGES is pinned here, entry for entry: a page leaves or joins
 *     the list only by an edit a reviewer sees.
 *   - The list is also pinned the way the write-on-GET callers are: a core
 *     view whose logic writes during a page view (server_initiated_write) and
 *     is not named on the list fails this test.
 *   - A request is a probe only when every condition holds; each one missing
 *     is refused before the database is asked.
 *   - A report carries a warning's type and place, never its text.
 *
 * @version 1.6 - the script refuses a third argument other than --outline-only
 * @version 1.5 - no navigation gate turns a probe viewer away
 * @version 1.4 - a warning silenced with @ is not recorded
 * @version 1.3 - an active plugin's admin pages are on the list; none of them writes on arrival
 * @version 1.2 - a refused page under a section (/profile/verify-stepup) is found at its own path
 * @version 1.1 - a page view does not write: GuardedPdo logs or refuses a write on GET, HEAD and OPTIONS
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('The pages a probe never renders');

check(PageProbe::REFUSED_PAGES === array(
	'/logout', '/oauth_callback', '/setup', '/app_bridge', '/services_connected', '/sm_ssl_probe',
	'/survey_finish', '/recovery-verify', '/password-reset-1', '/password-reset-2', '/password-reset-2fa',
	'/password-reset-totp', '/password-set', '/terms-accept', '/profile/verify-stepup', '/verify-totp',
	'/change-password-required', '/admin/admin_user_login_as',
), 'the refused list is exactly the pinned one');

$root = PathHelper::getRootDir();
foreach (PageProbe::REFUSED_PAGES as $p) {
	$name = basename($p);
	$exists = is_file($root . '/views' . $p . '.php') || is_file($root . '/views/' . $name . '.php') || is_file($root . '/adm/' . $name . '.php');
	check($exists, "{$p} names a page this platform has");
}

// A core view whose own logic writes on a page view acts on arrival.
foreach (glob($root . '/logic/*_logic.php') as $logic) {
	$src = (string)file_get_contents($logic);
	if (strpos($src, 'server_initiated_write(') === false) { continue; }
	$view = str_replace('_', '-', basename($logic, '_logic.php'));
	$view_u = basename($logic, '_logic.php');
	if (!is_file($root . '/views/' . $view_u . '.php') && !is_file($root . '/views/' . $view . '.php')) { continue; }
	check(PageProbe::refused('/' . $view_u) || PageProbe::refused('/' . $view),
		'the view behind ' . basename($logic) . ' writes on arrival and is refused');
}

$pages = PageProbe::node_pages();
check(in_array('/', $pages, true), 'the home page is on the node\'s own list');
foreach (PageProbe::REFUSED_PAGES as $p) {
	check(!in_array($p, $pages, true), "{$p} is never on the list a probe may ask for");
}
foreach ($pages as $p) {
	if (!preg_match(PageProbe::PAGE_PATTERN, $p)) {
		check(false, "{$p} on the list matches the page pattern");
	}
}
check(count(array_filter($pages, function ($p) { return strpos($p, '?') !== false; })) === 0, 'no listed page carries a query string');

// A plugin's admin pages are on the list while it is active, its tabs among them.
$active = PluginHelper::activePluginNames();
$plugin_pages = array_values(array_filter($pages, function ($p) { return strpos($p, '/plugins/') === 0; }));
foreach ($plugin_pages as $p) {
	$parts = explode('/', $p);
	if (count($parts) !== 5 || $parts[3] !== 'admin' || !in_array($parts[2], $active, true)
			|| !is_file($root . '/plugins/' . $parts[2] . '/admin/' . $parts[4] . '.php')) {
		check(false, "{$p} on the list is an admin page of an active plugin");
	}
}
if (in_array('mailbox', $active, true)) {
	check(in_array('/plugins/mailbox/admin/admin_mailbox_setup', $pages, true)
		&& in_array('/plugins/mailbox/admin/admin_mailbox_logs', $pages, true),
		'the mailbox\'s Setup and Logs tabs are on the list');
}
foreach (glob($root . '/plugins/*', GLOB_ONLYDIR) as $dir) {
	if (!in_array(basename($dir), $active, true) && glob($dir . '/admin/*.php')) {
		check(count(array_filter($plugin_pages, function ($p) use ($dir) { return strpos($p, '/plugins/' . basename($dir) . '/') === 0; })) === 0,
			'an inactive plugin\'s pages are not on the list: ' . basename($dir));
	}
}

// A plugin admin page that writes on arrival would act during a probe: none may, unless refused.
foreach (array_merge(glob($root . '/plugins/*/admin/*.php') ?: array(), glob($root . '/plugins/*/logic/admin_*_logic.php') ?: array()) as $file) {
	if (strpos((string)file_get_contents($file), 'server_initiated_write(') === false) { continue; }
	$plugin = basename(dirname(dirname($file)));
	$name = preg_replace('/_logic$/', '', basename($file, '.php'));
	check(PageProbe::refused('/plugins/' . $plugin . '/admin/' . $name),
		'the plugin page behind ' . basename($file) . ' writes on arrival and is refused');
}

section('A request is a probe only when every condition holds');

$saved = $_SERVER;
$token = str_repeat('ab', 32);
$base = array(PageProbe::HEADER => $token, 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1',
	'SERVER_ADDR' => '203.0.113.5', 'REQUEST_URI' => '/admin/admin_users');
$refusals = array(
	'no header'              => array(PageProbe::HEADER => ''),
	'a token of the wrong shape' => array(PageProbe::HEADER => 'not-a-token'),
	'a POST'                 => array('REQUEST_METHOD' => 'POST'),
	'from another machine'   => array('REMOTE_ADDR' => '198.51.100.9'),
	'a query string'         => array('REQUEST_URI' => '/admin/admin_users?x=1'),
);
foreach ($refusals as $label => $over) {
	$_SERVER = array_merge($saved, $base, $over);
	check(PageProbe::claim_request() === null && !PageProbe::active(), 'refused: ' . $label);
}
$_SERVER = $saved;

section('A probe request is view-only in fact (review B3)');

$threw = function ($sql) {
	try { GuardedPdo::assertMayRun($sql); return false; } catch (RuntimeException $e) { return true; }
};
GuardedPdo::$read_only = true;
foreach (array("INSERT INTO x VALUES (1)", "  update usr_users set a=1", "DELETE FROM y", "WITH t AS (SELECT 1) UPDATE z SET a=1", "TRUNCATE q", "CREATE TABLE q (a int)") as $sql) {
	check($threw($sql), 'a write is refused while read-only: ' . substr($sql, 0, 30));
}
check(!$threw('SELECT * FROM usr_users') && !$threw('  select 1'), 'a read runs');
SystemBase::$allow_get_mutation = true;
check(!$threw('INSERT INTO rql_request_logs VALUES (1)'), 'the server\'s own write (server_initiated_write) runs');
SystemBase::$allow_get_mutation = false;
GuardedPdo::$read_only = false;
check(!$threw('INSERT INTO x VALUES (1)'), 'and outside a probe nothing is refused');

section('A page view does not write (GuardedPdo 1.3)');

$saved_server = $_SERVER;
$saved_sapi = GuardedPdo::$sapi;
GuardedPdo::$sapi = 'fpm-fcgi';
foreach (array('GET' => true, 'HEAD' => true, 'OPTIONS' => true, 'POST' => false, 'PUT' => false) as $method => $view) {
	$_SERVER['REQUEST_METHOD'] = $method;
	check(GuardedPdo::isPageView() === $view, $method . ($view ? ' is' : ' is not') . ' a page view');
}
$_SERVER['REQUEST_METHOD'] = 'GET';
GuardedPdo::$sapi = 'cli';
check(!GuardedPdo::isPageView(), 'the CLI (cron, tasks, scripts) never is, whatever it says its method is');
GuardedPdo::$sapi = 'fpm-fcgi';

check(!GuardedPdo::writes('SELECT 1') && !GuardedPdo::writes("  select * from usr_users where a = 'DELETE'"), 'a read is not a write');
check(GuardedPdo::writes('INSERT INTO x VALUES (1)') && GuardedPdo::writes('WITH t AS (SELECT 1) UPDATE z SET a=1'), 'a write is');
$name = GuardedPdo::statementName("UPDATE usr_users SET usr_email = 'someone@example.com' WHERE usr_user_id = 5");
check($name === 'UPDATE usr_users', 'the log names the verb and table, never a value', $name);
$trail = GuardedPdo::writer(array(
	array('file' => $root . '/includes/GuardedPdo.php', 'line' => 1),
	array('file' => $root . '/includes/SystemBase.php', 'line' => 2),
	array('file' => $root . '/logic/foo_logic.php', 'line' => 30),
	array('file' => $root . '/views/foo.php', 'line' => 4),
));
check($trail === array('logic/foo_logic.php:30', 'views/foo.php:4'), 'the place is the first frame past the plumbing', implode(' < ', $trail));

$log_file = tempnam(sys_get_temp_dir(), 'getwrite');
$saved_log = ini_set('error_log', $log_file);
$_SERVER['REQUEST_URI'] = '/admin/admin_user?usr_user_id=5&action=delete';
$threw = null;
try {
	for ($i = 0; $i < 3; $i++) { GuardedPdo::assertMayRun('DELETE FROM probe_test_rows WHERE id = 1'); }
} catch (RuntimeException $e) {
	$threw = $e->getMessage();
}
$logged = (string)file_get_contents($log_file);
if (GuardedPdo::PAGE_VIEW_WRITES === 'refuse') {
	check($threw !== null && strpos($threw, 'DELETE FROM probe_test_rows') !== false, 'a page view\'s write is refused, naming what it was');
} else {
	check(GuardedPdo::PAGE_VIEW_WRITES === 'log' && $threw === null, 'while logging, the write goes on');
	check(substr_count($logged, '[GET_WRITE]') === 1, 'one line per place, not one per statement', (string)substr_count($logged, '[GET_WRITE]'));
	check(strpos($logged, 'GET /admin/admin_user wrote (DELETE FROM probe_test_rows)') !== false, 'the line names the request without its query, and the write');
}
$logged_before = substr_count((string)file_get_contents($log_file), '[GET_WRITE]');
$threw = null;
try {
	SystemBase::server_initiated_write(function () { GuardedPdo::assertMayRun('INSERT INTO probe_other_rows VALUES (1)'); });
} catch (RuntimeException $e) {
	$threw = $e->getMessage();
}
check($threw === null && substr_count((string)file_get_contents($log_file), '[GET_WRITE]') === $logged_before,
	'the server\'s own write (server_initiated_write) is neither refused nor logged');
$_SERVER['REQUEST_METHOD'] = 'POST';
GuardedPdo::assertMayRun('INSERT INTO probe_third_rows VALUES (1)');
check(substr_count((string)file_get_contents($log_file), '[GET_WRITE]') === $logged_before, 'a POST writes freely');
ini_set('error_log', $saved_log === false ? '' : $saved_log);
@unlink($log_file);
GuardedPdo::$sapi = $saved_sapi;
$_SERVER = $saved_server;

section('A probe request starts no session (home.demona.org, 2026-12-01)');

// A form on the probed page asks for a session for its token; the probe's
// viewer lives in memory only, so nothing starts and no cookie is set.
$probe_grant = new ReflectionProperty(PageProbe::class, 'grant');
$probe_grant->setAccessible(true);
$grant_before = $probe_grant->getValue();
$status_before = session_status();
$probe_grant->setValue(null, new PageProbeGrant(NULL));
check(PageProbe::active() && SessionGuard::start() === false && session_status() === $status_before,
	'asked for a session during a probe, the guard starts none');
$probe_grant->setValue(null, $grant_before);
check(!PageProbe::active(), 'the fixture grant is put back');

section('No navigation gate turns a probe away (2026-12-06)');

// On a managed node totp_require_admins is on, and the throwaway admin has no
// second factor: the gate sent every admin probe to /profile/security.
$session_before = $_SESSION ?? null;
$probe_grant->setValue(null, new PageProbeGrant(NULL));
$_SESSION = array('usr_user_id' => PHP_INT_MAX, 'permission' => 10, 'saved_messages' => array());
$gate = 'unasked';
try {
	$gate = SessionControl::get_instance()->navigation_gate_target('/admin/admin_themes');
} catch (Throwable $e) {
	$gate = get_class($e);
}
check($gate === NULL, 'a probe viewer is let through every gate (got ' . var_export($gate, true) . ')');
$probe_grant->setValue(null, $grant_before);
$_SESSION = $session_before;
check(!PageProbe::active(), 'the fixture grant is put back');

section('The script\'s optional third argument');

$script = escapeshellarg(PathHelper::getIncludePath('utils/page_probe.php'));
$out = array();
exec('php ' . $script . ' / anonymous --everything 2>&1', $out, $code);
check($code === 2 && strpos(implode("\n", $out), 'may only be --outline-only') !== false,
	'a third argument other than --outline-only is refused before anything runs');
$src = (string)file_get_contents(PathHelper::getIncludePath('utils/page_probe.php'));
check(strpos($src, 'array_slice(array_keys($assets), 0, $outline_only ? 0 : 40)') !== false,
	'--outline-only makes no asset requests');

section('A report names a place, never a message');

check(PageProbe::type_name(E_WARNING) === 'warning' && PageProbe::type_name(E_USER_DEPRECATED) === 'deprecated'
	&& PageProbe::type_name(E_NOTICE) === 'notice' && PageProbe::type_name(E_ERROR) === 'error', 'warning types are named');
$rel = PageProbe::relative(dirname($root) . '/public_html/includes/Foo.php');
check($rel === 'public_html/includes/Foo.php', 'a file is named relative to the site root', $rel);
$src = (string)file_get_contents($root . '/includes/PageProbe.php');
check(preg_match('/\\$warnings\\[\\] = \\[[^\\]]*errstr/', $src) === 0, 'the collector never stores a warning\'s message');

$held = new ReflectionProperty(PageProbe::class, 'warnings');
$held->setAccessible(true);
$held->setValue(null, array());
$saved_level = error_reporting();
error_reporting(E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE); // what @ leaves in PHP 8
PageProbe::collect(E_WARNING, 'stat(): No such file', $root . '/includes/ManifestCache.php', 35);
check(count($held->getValue()) === 0, 'a warning silenced with @ is not recorded');
error_reporting(E_ALL);
PageProbe::collect(E_WARNING, 'Undefined variable', $root . '/views/foo.php', 4);
check(count($held->getValue()) === 1, 'an unsilenced warning is');
error_reporting($saved_level);
$held->setValue(null, array());

harness_finish();
