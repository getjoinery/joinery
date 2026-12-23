<?php
/**
 * Answers one request for one page file in a process of its own, for
 * harness_page_in_child() (tests/lib/page.php), which says what may be asked.
 *
 * Reads the request as JSON on stdin. Writes the page to stdout and
 * "CHILD_STATUS=<code>" to stderr when it ends (200 when no code was set).
 */
$request = json_decode((string)stream_get_contents(STDIN), true);
$request = is_array($request) ? $request : array();
$path = (string)($request['path'] ?? '');

$_GET = (array)($request['get'] ?? array());
$_POST = (array)($request['post'] ?? array());
$_COOKIE = (array)($request['cookie'] ?? array());
$_REQUEST = $_POST + $_GET;
$_SERVER['REQUEST_METHOD'] = isset($request['post']) ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = $request['uri'] ?? '/' . preg_replace('/\.php$/', '', $path) . ($_GET ? '?' . http_build_query($_GET) : '');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (TestRunner; real browser)';
foreach ((array)($request['server'] ?? array()) as $name => $value) {
	$_SERVER[$name] = $value;
}

require_once(__DIR__ . '/../../../includes/PathHelper.php');
// First, so every setting read is the one of the database the page is on.
if (!empty($request['test_database'])) {
	DbConnector::get_instance()->set_test_mode();
}
$gv = Globalvars::get_instance();
$ref = new ReflectionProperty('Globalvars', 'settings');
foreach ((array)($request['settings'] ?? array()) as $name => $value) {
	$gv->get_setting($name);
	$arr = (array)$ref->getValue($gv);
	$arr[$name] = $value;
	$ref->setValue($gv, $arr);
}

// As harness_boot() has it, for a process that does not boot the harness: a
// signed-in person's save meets the model check, refusing, as on the web, and
// nothing reaches root unless the suite itself turned its stand-in queue off.
Access::$check_cli_persons = true;
RootRequest::$helper_stand_in = function (): array {
	return array('state' => 'refused', 'code' => null, 'id' => null, 'output' => 'a test does not reach a root helper');
};
if (!empty($request['root_queue'])) {
	RootRequest::$queue_stand_in = (string)$request['root_queue'];
}

SessionControl::get_instance();
if (!empty($request['user'])) {
	$_SESSION['loggedin'] = 1;
	$_SESSION['usr_user_id'] = (int)$request['user'];
	$_SESSION['permission'] = (int)($request['level'] ?? 0);
}

// The page is held back, so its own headers can still be sent.
ob_start();
register_shutdown_function(function () {
	$code = http_response_code();
	fwrite(STDERR, "\nCHILD_STATUS=" . ($code ?: 200) . "\n");
});

if (isset($request['code'])) {
	eval($request['code']);
} else {
	require(PathHelper::getIncludePath($path));
}
