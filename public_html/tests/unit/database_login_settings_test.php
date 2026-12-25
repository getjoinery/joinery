<?php
/** @joinery-test
 * name: database_login_settings
 * tier: safe
 * env: any
 * needs: [db]
 * covers: [public_html/includes/DbConnector.php, public_html/includes/Globalvars.php]
 */
/**
 * What the database is opened with comes from the site's config file. A
 * setting missing there cannot be looked up in the settings table, which is in
 * the database being opened: the connection says which one is missing, in one
 * sentence with no value in it.
 *
 * Asked in a process of its own for each case, with 128 MB, so a connection
 * that asks for itself ends there and not here. The one with nothing missing
 * reads its settings the same way and connects.
 *
 * Run: php tests/run.php safe --filter=database_login_settings
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$script = <<<'CHILD'
require $argv[1] . '/includes/PathHelper.php';
$settings = Globalvars::get_instance();
$secret = (string)$settings->get_setting('dbpassword');
if ($argv[2] !== '') {
	foreach (array('settings', 'config_file_settings') as $held) {
		$p = new ReflectionProperty('Globalvars', $held);
		$values = (array)$p->getValue($settings);
		if ($argv[3] === 'missing') { unset($values[$argv[2]]); } else { $values[$argv[2]] = $argv[3] === 'blank' ? '' : substr($argv[3], 1); }
		$p->setValue($settings, $values);
	}
}
try {
	$connect = new ReflectionMethod('DbConnector', 'connect');
	$link = $connect->invoke(null, '');
	echo 'OPENED ' . $link->query('SELECT current_database()')->fetchColumn();
} catch (Throwable $e) {
	echo get_class($e) . ' ' . ($secret !== '' && strpos($e->getMessage(), $secret) !== false ? 'NAMES THE PASSWORD ' : '') . $e->getMessage();
}
CHILD;
$opens = function (string $setting = '', string $how = '') use ($script): string {
	$command = array(PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'display_errors=1', '-r', $script, '--', PathHelper::getRootDir(), $setting, $how);
	$process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	$said = trim((string)stream_get_contents($pipes[1]));
	fclose($pipes[1]);
	proc_close($process);
	return $said;
};

section('Nothing missing');
$name = (string)Globalvars::get_instance()->config_file_setting('dbname');
check($opens() === 'OPENED ' . $name, 'the database the config file names is opened', $opens());

section('A setting that is not there');
foreach (array('dbname', 'dbusername', 'dbpassword') as $setting) {
	$said = $opens($setting, 'missing');
	check(strpos($said, 'RuntimeException') === 0 && strpos($said, "'" . $setting . "'") !== false && strpos($said, 'Globalvars_site.php') !== false,
		"$setting missing: the message names it and the file", substr($said, 0, 300));
}

section('A setting that is blank');
foreach (array('dbname', 'dbusername') as $setting) {
	$said = $opens($setting, 'blank');
	check(strpos($said, 'RuntimeException') === 0 && strpos($said, "'" . $setting . "'") !== false, "$setting blank: the same", substr($said, 0, 300));
}
$said = $opens('dbpassword', 'blank');
check(strpos($said, 'OPENED ') === 0 || strpos($said, 'PDOException') === 0, 'a blank password is PostgreSQL\'s to judge: a sign-in without one may be meant', substr($said, 0, 300));

section('A name set in memory');
// Tests name their own test database there; the config file alone would open the shared one.
$held = Globalvars::get_instance();
$was = (new ReflectionProperty('Globalvars', 'settings'))->getValue($held)['dbname_test'] ?? null;
harness_set_setting_mem('dbname_test', 'made_up_by_a_test');
check($held->held_setting('dbname_test') === 'made_up_by_a_test' && $held->config_file_setting('dbname_test') !== 'made_up_by_a_test',
	'is the one held, though the config file says another');
check($held->held_setting('no_such_setting_anywhere') === null && $held->held_setting('no_such_setting_anywhere', 'x') === 'x', 'and what nobody set is the default');
harness_set_setting_mem('dbname_test', (string)$was);

harness_finish();
