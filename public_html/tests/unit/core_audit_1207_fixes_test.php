<?php
/** @joinery-test
 * name: core_audit_1207_fixes
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/logic/*.php, public_html/adm/logic/*.php, public_html/plugins/**logic/*.php, public_html/includes/RouteHelper.php, public_html/includes/ByteRange.php, public_html/includes/LogicResult.php, public_html/admin_menus.json, public_html/adm/admin_analytics_attribution.php]
 */
/**
 * Fixes from the 12-07 core audit that can be checked without a database:
 * a time field's selects carry the field's state, a display name with a comma
 * stays one recipient, child processes start the CLI php, and the error log's
 * time format is a date() format.
 *
 * Run: php tests/unit/core_audit_1207_fixes_test.php
 *
 * @version 1.2 - attribution without the store says so
 * @version 1.1 - not_found results; static file ranges, also with no class loader
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A time field\'s three selects carry the field\'s state');

$fw = new FormWriterV2HTML5('t1');
ob_start();
$fw->timeinput('start_time', 'Start', array('required' => true, 'disabled' => true));
$html = ob_get_clean();
check(preg_match_all('/<select[^>]*\bdisabled\b[^>]*\brequired\b/', $html) === 3, 'all three selects are disabled and required', substr($html, 0, 400));
$fw2 = new FormWriterV2HTML5('t2');
ob_start();
$fw2->timeinput('end_time', 'End', array());
$plain = ob_get_clean();
check(strpos($plain, ' required') === false && strpos($plain, ' disabled') === false, 'a plain time field adds neither');

section('A display name with a comma or quote is one recipient');

$fmt = new ReflectionMethod('MailgunProvider', 'formatAddress');
$mg = (new ReflectionClass('MailgunProvider'))->newInstanceWithoutConstructor();
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => 'Jo Smith')) === 'Jo Smith <a@b.c>', 'a plain name is left as it is');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => 'Smith, Jo')) === '"Smith, Jo" <a@b.c>', 'a name with a comma is quoted');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => 'A "B" \\ C')) === '"A \\"B\\" \\\\ C" <a@b.c>', 'quotes and backslashes inside are escaped');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => "Jo\r\nBcc: x@y.z")) === '"Jo  Bcc: x@y.z" <a@b.c>', 'a line break in a name cannot start a header');
check($fmt->invoke($mg, array('email' => 'a@b.c', 'name' => '')) === 'a@b.c', 'no name is the bare address');

section('Child processes start the CLI php');

$php = PhpCli::path();
check(strpos(basename($php), 'fpm') === false, 'PhpCli::path() is not php-fpm', $php);
check($php === 'php' || is_executable($php), 'and it is a program that runs', $php);

section('The error log shows a real time');

$t = LibraryFunctions::convert_time('2026-12-20 10:11:12', 'UTC', 'UTC', 'D, d M Y H:i:s');
check($t === 'Sun, 20 Dec 2026 10:11:12', 'the error log\'s format reads as a date', (string)$t);
foreach (array('data/general_errors_class.php', 'data/log_form_errors_class.php') as $f) {
	check(strpos((string)file_get_contents(PathHelper::getIncludePath($f)), '%a, %d') === false, basename($f) . ' uses no strftime format');
}

section('Logic answers not found; it does not end the request');

$nf = LogicResult::not_found();
check($nf->isNotFound(), 'not_found() is a not-found result');
check((int)$nf->data['http_status'] === 404, 'and names 404 for an API caller');
check(!LogicResult::error('x')->isNotFound() && !LogicResult::render(array('http_status' => 404))->isNotFound(), 'nothing else reads as not found');
$lib = (string)file_get_contents(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
check(preg_match('/if \(\$result->isNotFound\(\)\) \{\s*LibraryFunctions::display_404_page\(\);/', $lib) === 1, 'process_logic() shows the 404 page for it');
$calls = array();
foreach (array_merge(glob(PathHelper::getIncludePath('logic/*.php')), glob(PathHelper::getIncludePath('adm/logic/*.php')), glob(PathHelper::getIncludePath('plugins/*/logic/*.php'))) as $f) {
	if (strpos((string)file_get_contents($f), 'display_404_page(') !== false) $calls[] = basename($f);
}
check($calls === array(), 'no logic file shows the 404 page itself', implode(', ', $calls));

section('A static file answers a range, so a broken download resumes');

$tmpf = tempnam(sys_get_temp_dir(), 'rng') . '.txt';
file_put_contents($tmpf, '0123456789abcdefghij');
harness_defer(function () use ($tmpf) { @unlink($tmpf); });
$serve = function ($range, $if_range = null) use ($tmpf) {
	unset($_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_RANGE'], $_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE']);
	if ($range !== null) $_SERVER['HTTP_RANGE'] = $range;
	if ($if_range !== null) $_SERVER['HTTP_IF_RANGE'] = $if_range;
	ob_start();
	RouteHelper::serveStaticFile($tmpf, 0);
	$out = ob_get_clean();
	unset($_SERVER['HTTP_RANGE'], $_SERVER['HTTP_IF_RANGE']);
	return $out;
};
check($serve(null) === '0123456789abcdefghij', 'with no range the whole file is sent');
check($serve('bytes=10-14') === 'abcde', 'a range sends only those bytes');
check($serve('bytes=-3') === 'hij', 'a suffix range sends the last bytes');
check($serve('bytes=50-') === '', 'a range past the end sends nothing (416)');
check($serve('bytes=10-14', '"not-this-file"') === '0123456789abcdefghij', 'a range for a file that changed is sent whole');
// The static path runs before any class loads by name (a new class is not in
// the class map until it is rebuilt): served from a php that loads
// RouteHelper.php alone, a range still answers.
$code = '$_SERVER["HTTP_RANGE"]="bytes=10-14"; require $argv[1]; RouteHelper::serveStaticFile($argv[2], 0);';
$cmd = PhpCli::command() . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg(PathHelper::getIncludePath('includes/RouteHelper.php')) . ' ' . escapeshellarg($tmpf) . ' 2>&1';
$child = (string)shell_exec($cmd);
check($child === 'abcde', 'a range is served with no class loader running', substr($child, 0, 200));
check(ByteRange::parse('bytes=0-10,20-30', 1000) === null && File::parse_range_header('bytes=500-', 1000) === array('start' => 500, 'end' => 999),
	'uploaded files read ranges by the same rules');

section('Attribution without the store says so, never a 500');

require_once(PathHelper::getIncludePath('adm/logic/admin_analytics_attribution_logic.php'));
$set = new ReflectionProperty('PluginHelper', 'active_set');
$saved_set = $set->getValue();
$set->setValue(null, array());
$attr_threw = null;
try { $attr = admin_analytics_attribution_logic(array()); } catch (Throwable $e) { $attr_threw = $e->getMessage(); $attr = null; }
$set->setValue(null, $saved_set);
check($attr !== null && $attr->error === null && !empty($attr->data['store_missing']),
	'with the store off, the logic answers a page that says the store is needed', (string)$attr_threw);
$menus = json_decode(file_get_contents(PathHelper::getIncludePath('admin_menus.json')), true);
$attr_menu = array_values(array_filter($menus['adminMenu'], function ($m) { return ($m['slug'] ?? '') === 'attribution'; }));
check(($attr_menu[0]['settingActivate'] ?? null) === 'products_active', 'its menu entry shows only where products are on');

harness_finish();
