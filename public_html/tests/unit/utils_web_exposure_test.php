<?php
/** @joinery-test
 * name: utils_web_exposure
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/utils/*.php, public_html/plugins/**utils/*.php]
 */
/**
 * Every script in utils/, core's and each plugin's, says how it answers a browser.
 *
 * The router maps the whole folder: /utils/{name} runs utils/{name}.php for
 * whoever asks (includes/core_routes.php), or an active plugin's file of that name. A command-line tool is safe only
 * because it refuses a web request in its first lines, and nothing made a new
 * script do that: one written without the refusal would run for anyone who
 * typed its address.
 *
 * A script passes one of four ways:
 *   1. it refuses anything but the command line and exits, before it acts;
 *   2. it only declares functions and classes, so running it does nothing;
 *   3. it checks the visitor's permission, before it acts, and runs only on a
 *      POST unless it only shows something: a link is a GET any other site can
 *      make a signed-in person's browser follow;
 *   4. it is on the list below, with the reason it is safe to request.
 * A check written in a comment, inside a function, or after the work has
 * started does not count. Two things it does not see: what the right-hand
 * side of an assignment ahead of the check does, and work done ahead of a
 * check inside the same top-level block (update_database checks inside an if).
 * A name on the list that no longer needs to be there fails too, so the list
 * stays a list of exceptions.
 *
 * Runs offline, no DB: it reads files and never includes them.
 * Run: php tests/unit/utils_web_exposure_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Scripts that answer a browser on purpose, or cannot act for one: name => why. */
$answers_a_browser = array(
	'latest_release' => 'the public address an installer fetches the newest release from',
	'local_ai_app'   => 'the public download address for the Local AI installers; it only redirects or serves a published file',
	'publish_theme'  => 'the publishing alias older installers call; a 404 unless this site publishes extensions',
	'upgrade'        => 'the upgrade endpoint, with its own authorization for a web request',
	'scaffold'       => 'acts only when run from the command line as itself; requested, it declares functions and stops',
	'email_send_test' => 'checks permission (level 5) as its first act, after a conditional load of the Composer autoloader',
);

/** Every script that runs for a signed-in admin who asks: a new one, or one that lost its check, is looked at here. */
$checks_permission = array('admin_stripe_invoices_synchronize', 'component_preview', 'email_setup_check', 'fix_sequences', 'products_list',
	'regenerate_image_sizes', 'stripe_charges_synchronize', 'update_database');

/** Those of them that only show something, so a GET may run them. */
$only_shows = array('component_preview', 'email_setup_check', 'products_list');

/**
 * The script's top-level statements, in order, comments removed: each as
 * array(first token id or character, text). Bodies of functions and classes
 * are inside their declaration's statement, never statements of their own.
 */
function exposure_statements(string $src): array {
	$out = array();
	$first = null;
	$text = '';
	$braces = 0;
	$parens = 0;
	foreach (token_get_all($src) as $t) {
		$id = is_array($t) ? $t[0] : $t;
		$str = is_array($t) ? $t[1] : $t;
		if (in_array($id, array(T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG, T_CLOSE_TAG), true)) {
			$text .= ($id === T_WHITESPACE) ? ' ' : '';
			continue;
		}
		// The line that names the interpreter, ahead of the opening tag.
		if ($id === T_INLINE_HTML && $first === null && (strpos($str, '#!') === 0 || trim($str) === '')) {
			continue;
		}
		if ($first === null) $first = $id;
		$text .= $str;
		if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) $braces++;
		if ($id === '}') $braces--;
		if ($id === '(' || $id === '[') $parens++;
		if ($id === ')' || $id === ']') $parens--;
		if ($braces === 0 && $parens === 0 && ($id === ';' || $id === '}')) {
			$out[] = array($first, trim($text));
			$first = null;
			$text = '';
		}
	}
	if ($first !== null) $out[] = array($first, trim($text));
	return $out;
}

/** Does this statement refuse anything but the command line, and exit? */
function exposure_refuses_web(string $statement): bool {
	// An exit inside a block of its own (if the visitor may not) refuses only
	// some: those blocks are taken out before looking for one.
	$open = strpos($statement, '{');
	if ($open !== false) {
		$body = substr($statement, $open + 1, -1);
		do { $body = preg_replace('/\{[^{}]*\}/', '', $body, -1, $taken); } while ($taken);
		$statement = substr($statement, 0, $open + 1) . $body . '}';
	}
	return (bool)preg_match(
		"/^if\s*\(\s*(?:php_sapi_name\(\)|PHP_SAPI)\s*!==\s*'cli'.*\b(?:exit|die)\s*[;(]/s", $statement);
}

/** Does this statement check who is asking? */
function exposure_checks_permission(string $statement): bool {
	return (bool)preg_match('/->check_permission\(|Access::(?:decide|permits|allows)\(/', $statement);
}

/** Does the script stop a request that is not a POST? Comments do not count. */
function exposure_wants_post(string $src): bool {
	$code = '';
	foreach (token_get_all($src) as $t) {
		if (is_array($t) && in_array($t[0], array(T_COMMENT, T_DOC_COMMENT), true)) continue;
		$code .= is_array($t) ? $t[1] : $t;
	}
	return (bool)preg_match(
		"/if\s*\([^{;]*(?:!\s*LibraryFunctions::isFormSubmission\(\)|\[\s*'REQUEST_METHOD'\s*\][^{;]*!==\s*'POST')[^{;]*\)\s*\{[^}]*\b(?:exit|die|throw)\b/", $code);
}

/**
 * 'refuses', 'permission', 'declares', or '' when the script says nothing.
 *
 * The refusal or the permission check has to be a top-level statement, and
 * only declarations, file loads, plain assignments and settings of the
 * interpreter may come before it: once anything else has run, a check is too
 * late. A script with nothing but declarations and file loads runs nothing.
 */
function exposure_kind(string $src): string {
	static $declares = array(T_FUNCTION, T_CLASS, T_ABSTRACT, T_FINAL, T_INTERFACE, T_TRAIT, T_NAMESPACE, T_USE,
		T_CONST, T_DECLARE, T_ENUM, T_READONLY, T_ATTRIBUTE);
	static $loads = array(T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE);
	$only_declares = true;
	foreach (exposure_statements($src) as $s) {
		list($first, $text) = $s;
		if (in_array($first, $declares, true)) continue;
		if (exposure_refuses_web($text)) return 'refuses';
		if (exposure_checks_permission($text)) return 'permission';
		if (in_array($first, $loads, true)) continue;
		// A plugin script's opening: load the path helper unless the router has.
		if (preg_match("/^if\s*\(\s*!\s*class_exists\('PathHelper'\)\s*\)\s*\{\s*require_once\s*\([^;{}]*\);\s*\}$/", $text)) continue;
		$only_declares = false;
		// An assignment, not any statement that starts with a variable: \$tool->run() acts.
		if ($first === T_VARIABLE && preg_match('/^\$\w+(?:\[[^\]]*\])*\s*(?:\?\?)?=[^=]/', $text)) continue;
		if (preg_match('/^(?:error_reporting|ini_set|set_time_limit|define|ignore_user_abort|date_default_timezone_set)\(/', $text)) continue;
		return '';
	}
	return $only_declares ? 'declares' : '';
}

section('Every utils script says how it answers a browser');

$root = PathHelper::getIncludePath('');
$files = array_merge(glob($root . 'utils/*.php') ?: array(), glob($root . 'plugins/*/utils/*.php') ?: array());
check(count($files) > 40, 'utils scripts were found', count($files) . ' files');

$counts = array('refuses' => 0, 'declares' => 0, 'permission' => 0, 'listed' => 0);
$silent = array();
$needless = array();
$seen = array();
$checked = array();
$by_link = array();
foreach ($files as $path) {
	$name = basename($path, '.php');
	$seen[$name] = true;
	$kind = exposure_kind((string)file_get_contents($path));
	if (isset($answers_a_browser[$name])) {
		$counts['listed']++;
		if ($kind !== '') {
			$needless[] = "$name ($kind)";
		}
		continue;
	}
	if ($kind === '') {
		$silent[] = $name;
		continue;
	}
	$counts[$kind]++;
	if ($kind === 'permission') {
		$checked[] = $name;
		if (!in_array($name, $only_shows, true) && !exposure_wants_post((string)file_get_contents($path))) {
			$by_link[] = $name;
		}
	}
}

check(!$silent, 'no script runs for a browser without a refusal, a permission check or a place on the list',
	implode(', ', $silent));
check(!$needless, 'no listed script protects itself already', implode(', ', $needless));
$gone = array_keys(array_diff_key($answers_a_browser, $seen));
check(!$gone, 'every listed script exists', implode(', ', $gone));
check($counts['refuses'] > 20, 'most refuse a browser', json_encode($counts));
sort($checked);
check($checked === $checks_permission, 'the ones that check permission are exactly the ones listed', implode(', ', $checked));
check(!$by_link, 'and each one that does something runs from a button, never from a link', implode(', ', $by_link));

section('The reader tells the shapes apart');

check(exposure_wants_post("<?php\nif (PHP_SAPI !== 'cli' && !LibraryFunctions::isFormSubmission()) {\n\tthrow new SystemDisplayableError('x');\n}\n")
	&& exposure_wants_post("<?php\nif ((\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {\n\thttp_response_code(405);\n\texit;\n}\n"), 'a script that stops a GET');
check(!exposure_wants_post("<?php\n// if (!LibraryFunctions::isFormSubmission()) { exit; }\nunlink('/x');\n")
	&& !exposure_wants_post("<?php\nif (!LibraryFunctions::isFormSubmission()) {\n\techo 'careful';\n}\nunlink('/x');\n"), 'one that only says so, or goes on, does not');
check(exposure_kind("<?php\nif (!class_exists('PathHelper')) {\n\trequire_once(dirname(__DIR__, 3) . '/includes/PathHelper.php');\n}\n\$s->check_permission(5);\n") === 'permission',
	'a plugin script that loads the path helper first');

check(exposure_kind("<?php\nif (php_sapi_name() !== 'cli') {\n\thttp_response_code(403);\n\techo 'CLI access only.';\n\texit(1);\n}\necho 'x';\n") === 'refuses',
	'a command-line refusal that exits');
check(exposure_kind("<?php\nif (PHP_SAPI !== 'cli' || !defined('STDIN')) {\n\tdie('no');\n}\n") === 'refuses',
	'the constant form, with a second condition');
check(exposure_kind("<?php\nif (php_sapi_name() !== 'cli') {\n\techo 'careful';\n}\nunlink(\$f);\n") === '',
	'a refusal that does not exit is no refusal');
check(exposure_kind("<?php\nfunction a(string \$x, \$y = 1): int { return 1; }\nclass B { public \$p = 2; function c() { echo 1; } }\n") === 'declares',
	'a file of declarations runs nothing');
check(exposure_kind("<?php\n\$session = SessionControl::get_instance();\n\$session->check_permission(10);\necho 'x';\n") === 'permission',
	'a permission check');
check(exposure_kind("<?php\nif (php_sapi_name() !== 'cli') {\n\tif (!Access::decide(10, \$s)) {\n\t\texit(1);\n\t}\n}\nunlink(\$f);\n") === 'permission',
	'a refusal of only those who may not is a permission check');
check(exposure_kind("<?php\nrequire_once('x.php');\necho file_get_contents(\$_GET['f']);\n") === '',
	'a script that just runs says nothing');
check(exposure_kind("<?php\nfunction main() { unlink('/x'); }\nmain();\n") === '', 'a function declared and then called');
check(exposure_kind("<?php\nshell_exec('id');\n") === '', 'a bare function call');
check(exposure_kind("<?php\nRunner::go();\n") === '', 'a bare static call');
check(exposure_kind("#!/usr/bin/env php\n<?php\nif (PHP_SAPI !== 'cli') { exit(1); }\nmain();\n") === 'refuses',
	'a refusal under an interpreter line');
check(exposure_kind("<?php\nfunction never() {\n\tif (php_sapi_name() !== 'cli') { exit(1); }\n}\nunlink('/x');\n") === '',
	'a refusal inside a function nobody calls');
check(exposure_kind("<?php\nunlink('/x');\nif (php_sapi_name() !== 'cli') { exit(1); }\n") === '', 'a refusal after the work');
check(exposure_kind("<?php\n// todo: add ->check_permission(10)\nunlink('/x');\n") === '', 'a permission check in a comment');
check(exposure_kind("<?php\nunlink('/x');\n\$session->check_permission(10);\n") === '', 'a permission check after the work');
check(exposure_kind("<?php\n\$tool->run(\$_GET['f']);\n\$s->check_permission(10);\n") === '', 'a method call ahead of the check');
check(exposure_kind("<?php\n\$_GET['f']('x');\n\$s->check_permission(10);\n") === '', 'a variable called as a function ahead of the check');
check(exposure_kind("<?php\n/** @joinery-admin level=10 */\nunlink('/x');\n") === '',
	'an admin page header, which nothing enforces here');
check(exposure_kind("<?php\nrequire_once('a.php');\n\$s = SessionControl::get_instance();\nif (!Access::decide('config:write', \$s)) { exit; }\necho 1;\n") === 'permission',
	'a permission check after loads and an assignment');

harness_finish();
