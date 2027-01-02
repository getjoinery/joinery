<?php
/** @joinery-test
 * name: root_request
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/_plugin_installers_start.sh, maintenance_scripts/install_tools/_config_secrets.sh, maintenance_scripts/install_tools/_tree_trust.sh, public_html/utils/root_request.php, public_html/utils/install_extension.php, public_html/adm/logic/admin_help_edit_logic.php]
 */
/**
 * Root requests: the web side asks, root decides what the asking means.
 *
 * The PHP pool cannot write the code tree (specs/read_only_tree.md), so the
 * operator actions that used to write it from inside a web request are queued
 * as small JSON files and carried out by the host converger as root.
 *
 * The security of the whole arrangement rests on one property: what crosses is
 * a NAME from a closed list, never a command and never a path root will trust.
 * These checks hold that property, and the runner's half of the loop is
 * executed against a scratch site rather than read.
 *
 * Run: php tests/unit/root_request_test.php
 *
 * @version 1.15 - the stand-in site is harness_owned_scratch_dir(): under cache/, which the web user owns on a real
 *                site, the runner's tree check rightly runs nothing
 * @version 1.14 - removing a plugin takes the copy kept when it was replaced
 * @version 1.14 - sixteen kinds: data_root_encrypt is gone, and nothing root does for a site encrypts a data root
 * @version 1.13 - seventeen kinds: remove_theme, a deleted theme's files, on the checks a plugin's removal asks and
 *                never the active theme or the applied look; a name ending in a line break is no name
 * @version 1.12 - install_extension.php runs no database half as root, signed package or not
 * @version 1.12 - sixteen kinds: host_helper, one of a fixed table of root helpers with its words, carried out by
 *                the runner itself; helper() refuses before it queues, and await() reads the outcome
 * @version 1.11 - fifteen kinds: publish_upgrade, only a republish of the signed release a site runs
 * @version 1.10 - the removal calls pass the request's install id (spec plugin_install_identity A10)
 * @version 1.9 - scratch queue and site are harness_scratch_dir(), removed however the run ends
 * @version 1.9 - fourteen kinds: reconcile_composer is gone (specs/plugin_own_vendor.md)
 * @version 1.8 - the PHP-side checks run against a scratch RootState directory, with the outcomes beside the queue
 *                as root keeps them (specs/shell_command_audit.md D1)
 * @version 1.7 - fifteen kinds: run_plugin_remover, the uninstall moment of a plugin with a host_remover, carried
 *                out by the runner itself like run_plugin_installer and deduplicated per plugin like it; the
 *                dispatcher's file half is one function for both removal kinds (specs/plugin_host_removal.md WP5)
 * @version 1.6 - install_plugin validates the name before the passthru: a name beginning with - was an
 *                install_extension.php option (specs/shell_command_audit.md U1)
 * @version 1.5 - fourteen kinds: run_plugin_installer, carried out by the runner itself, the one kind whose
 *                argument becomes a (checked) shell word; a second submit for the same plugin returns the
 *                first while it is queued or running (plugin_installer_from_the_browser.md D1)
 * @version 1.4 - thirteen kinds: data_root_tpm2_off, and data_root_encrypt's tpm2 'off', the stricter way only (B43)
 * @version 1.3 - the runner's lock pin reads the bounded wait (flock -w), the shape the lock has since the runner's 2.16
 * @version 1.2 - remove_plugin is a kind; root's checks before it deletes a plugin directory (specs/post_release_fleet_defects.md B1)
 * @version 1.1 - install_package is a kind, because root verifies before it moves (specs/package_signing.md WP3)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A kind is a name from a closed list');

check(is_array(RootRequest::KINDS) && RootRequest::KINDS !== array(),
	'the kinds are declared as a constant');

$threw = false;
try {
	RootRequest::submit('rm_minus_rf');
} catch (InvalidArgumentException $e) {
	$threw = strpos($e->getMessage(), 'unknown kind') !== false;
}
check($threw, 'an unknown kind is refused before anything is written',
	'the queue is a directory the web user writes; a kind it invented must not run');

// Both halves carry the same list. A kind the web side can submit and the
// runner does not know is a request that sits in the queue forever; a kind the
// runner will run and the web side cannot name is a hole with no door.
$runner = (string)file_get_contents(dirname(PathHelper::getRootDir())
	. '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
foreach (RootRequest::KINDS as $kind) {
	check(strpos($runner, $kind) !== false, "the runner knows the kind '$kind'");
}
$dispatcher = (string)file_get_contents(PathHelper::getIncludePath('utils/root_request.php'));
foreach (RootRequest::KINDS as $kind) {
	check(strpos($dispatcher, "case '" . $kind . "'") !== false,
		"the dispatcher handles the kind '$kind'");
}

// host_helper: one of the plugins' root helpers, asked for through the queue
// (specs/php_service_sandbox.md D3). The runner's table decides; PHP's copy
// refuses a mistake before it is queued. The two must be the same table.
section('host_helper: the table, the words, and the wait');
preg_match('/^host_helper_verbs\(\) \{\n(.*?)^\}/ms', $runner, $hv);
$runner_table = array();
foreach (explode("\n", $hv[1] ?? '') as $line) {
	if (preg_match('/^\s*([a-z|-]+)\)\s+echo "([^"]*)" ;;/', $line, $m) && $m[1] !== '*') {
		foreach (explode('|', $m[1]) as $name) {
			$runner_table[$name] = $m[2];
		}
	}
}
ksort($runner_table);
$php_table = RootRequest::HELPERS;
ksort($php_table);
check($runner_table === $php_table && count($php_table) === 5, 'the runner and RootRequest hold the same five helpers and first words',
	json_encode($runner_table));
foreach (RootRequest::HELPERS as $verbs) {
	check(!in_array('remove', explode(' ', $verbs), true), 'no helper may be asked to remove: that is run_plugin_remover');
}
check(strpos($runner, "HOST_HELPER_WORD_RE='^[A-Za-z0-9][A-Za-z0-9._:,-]{0,252}\$'\n") !== false
	&& RootRequest::HELPER_WORD === '/^[A-Za-z0-9][A-Za-z0-9._:,-]{0,252}$/D', 'both hold a word to the same pattern');
check(strpos($runner, 'HOST_HELPER_MAX_WORDS=' . RootRequest::HELPER_MAX_WORDS . "\n") !== false
	&& strpos($runner, 'HOST_HELPER_MAX_STDIN=' . RootRequest::HELPER_MAX_STDIN . "\n") !== false
	&& strpos($runner, 'HOST_HELPER_TIMEOUT=' . RootRequest::HELPER_TIMEOUT . "\n") !== false
	&& strpos($runner, 'HOST_HELPER_MORE_WORDS="' . implode(' ', RootRequest::HELPER_MORE_WORDS) . "\"\n") !== false,
	'and to the same sizes and time');
$ok = array(
	array('joinery-mail-gateway', array('on', 'site1', 'mail.example.com', '203.0.113.7,2001:db8::7')),
	array('joinery-mail-gateway', array('install-cert', 'site1', 'mail.example.com')),
	array('joinery-dkim-add', array('example.com')),
	array('joinery-mail-listener', array('off')),
	array('office-editor-ctl', array('off')),
);
foreach ($ok as $case) {
	check(RootRequest::helperRefusal($case[0], $case[1]) === null, $case[0] . ' ' . implode(' ', $case[1]) . ' may be asked for');
}
$refused = array(
	'a helper outside the table'        => array('bash', array('on')),
	'a path as the helper'              => array('../sbin/joinery-mail-gateway', array('on')),
	'remove'                            => array('joinery-mail-gateway', array('remove', 'site1')),
	'start, of the editor'              => array('office-editor-ctl', array('start')),
	'no first word'                     => array('joinery-mail-gateway', array()),
	'a word that begins with a dash'    => array('joinery-mail-gateway', array('on', '--site=x')),
	'a word with a space'               => array('joinery-mail-gateway', array('on', 'a b')),
	'a word with a slash'               => array('joinery-mail-gateway', array('on', '/etc/passwd')),
	'a word that ends in a line break'  => array('joinery-mail-gateway', array('on', "site1\n")),
	'a word that is not text'           => array('joinery-mail-gateway', array('on', 7)),
	'an empty word'                     => array('joinery-mail-gateway', array('on', '')),
	'nine words'                        => array('joinery-mail-gateway', array('on', '1', '2', '3', '4', '5', '6', '7', '8')),
	'a word after the listener\'s verb'  => array('joinery-mail-listener', array('off', 'extra')),
	'a word after the editor\'s off'     => array('office-editor-ctl', array('off', 'remove')),
	'two words for the signing key'     => array('joinery-dkim-add', array('a.example', 'b.example')),
	'none for the signing key'          => array('joinery-dkim-remove', array()),
);
foreach ($refused as $what => $case) {
	check(RootRequest::helperRefusal($case[0], $case[1]) !== null, $what . ' is refused before anything is queued');
}
check(RootRequest::helperRefusal('joinery-mail-gateway', array('install-cert', 'site1'), str_repeat('x', RootRequest::HELPER_MAX_STDIN + 1)) !== null
	&& RootRequest::helperRefusal('joinery-mail-gateway', array('install-cert', 'site1'), str_repeat('x', RootRequest::HELPER_MAX_STDIN)) === null,
	'input text past the limit is refused, at the limit is taken');
check(is_callable(RootRequest::$helper_stand_in)
	&& RootRequest::helper('joinery-dkim-add', array('fixture.example'))['state'] === 'refused',
	'under the harness no suite reaches a root helper: a call that would be queued is answered refused',
	'a suite run from a terminal or the dashboard can write root\'s queue, and a helper changes the machine');
// The real thing, for calls the table refuses before anything is queued.
RootRequest::$helper_stand_in = null;
$queue_before = count(glob(RootState::queueDir() . '/*.json') ?: array());
$answer = RootRequest::helper('bash', array('-c', 'id'));
check($answer['state'] === 'refused' && $answer['id'] === null && $answer['code'] === null
	&& count(glob(RootState::queueDir() . '/*.json') ?: array()) === $queue_before, 'helper() answers a refusal without queueing');
check(RootRequest::await('not-an-id', 0)['state'] === 'queued' && RootRequest::await('1700000000-0badc0de', 0.2)['state'] === 'queued',
	'await() says queued for a request with no outcome, and returns when its time is up');
$class_src = (string)file_get_contents(PathHelper::getIncludePath('includes/RootRequest.php'));
$helper_fn = substr($class_src, (int)strpos($class_src, 'public static function helper('), 1800);
check(strpos($helper_fn, 'self::helperRefusal(') < strpos($helper_fn, 'posix_geteuid() === 0')
	&& strpos($helper_fn, 'posix_geteuid() === 0') < strpos($helper_fn, "self::submit('host_helper'"),
	'helper() checks the table first, then runs the helper itself for a root caller, and only then queues',
	'a request made under the runner\'s lock would wait on the runner that is running it');
check(strpos($class_src, "proc_open(array('timeout', '-k', '10', (string)self::HELPER_TIMEOUT, \$path, ...\$argv),") !== false,
	'a root caller runs the helper with no shell, its words as given');
$helper_case = substr($dispatcher, (int)strpos($dispatcher, "case 'host_helper':"), 500);
check(strpos($helper_case, 'exit(2);') !== false && strpos($helper_case, 'proc_open') === false && strpos($helper_case, 'exec(') === false,
	'the dispatcher refuses host_helper: the runner alone carries it out');
RootRequest::$helper_stand_in = function ($helper, $argv, $stdin, $wait) { return array('state' => 'done', 'code' => 0, 'output' => $helper . ':' . implode(' ', $argv), 'id' => null); };
check(RootRequest::helper('joinery-dkim-add', array('example.com'))['output'] === 'joinery-dkim-add:example.com', 'a test can stand in for the helper');
RootRequest::$helper_stand_in = null;

// The kind that installs a staged upload, and why it is safe to have.
//
// This queue and uploads/staging are both www-data-writable — they have to be —
// so a request file proves only that something running as the web user wrote
// it. A kind that moved a staged directory into the tree on the request's say-so
// would turn the spec's own premise (one bug that lets an attacker write one
// file) into root code execution. So root does not trust the request: it
// verifies the package against the release key before it moves anything, and
// the only way past a refusal is the owner's acknowledgement, checked by root
// against the second-factor marker (specs/package_signing.md WP3).
check(RootRequest::PACKAGE_KIND === 'install_package' && in_array('install_package', RootRequest::KINDS, true),
	"'install_package' is a kind");
$package_case = substr($dispatcher, strpos($dispatcher, "case 'install_package'"));
$package_case = substr($package_case, 0, strpos($package_case, "\tcase '"));
check(strpos($package_case, 'PackageAcknowledgement::check($ack, $requested_by)') !== false,
	'the dispatcher checks an acknowledgement against the marker before it passes --acknowledged');
check(strpos($package_case, "--staged=' . escapeshellarg(\$staged_path)") !== false
	&& strpos($package_case, "\$site_root . '/uploads/staging/' . \$staged") !== false,
	'and hands the installer a path under uploads/staging built from the request, never a path the request named');
check(strpos($package_case, "preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]*/[A-Za-z0-9_][A-Za-z0-9_-]*$~', \$staged)") !== false,
	'the staged directory is <staging id>/<name> and nothing else');
check(strpos($package_case, "\$args['acknowledged']") === false && strpos($package_case, "\$args['approved") === false,
	'the request cannot claim the acknowledgement was checked; only the dispatcher says so');
$installer = (string)file_get_contents(PathHelper::getIncludePath('utils/install_extension.php'));
$verify_at = strpos($installer, 'install_extension_verify($dir, $tree_rel . $staged_name, true)');
$move_at   = strpos($installer, 'install_extension_copy_tree($dir, $target)');
check($verify_at !== false && $move_at !== false && $verify_at < $move_at,
	'the installer verifies the staged copy before it moves it');
check(strpos($installer, "install_extension_register_as_web_user(\$type, \$name)") !== false
	&& strpos($installer, "install_extension_child(\$type, \$name, '--register', null)") !== false,
	'a package runs its database half as the web user, never root');
check(substr_count($installer, "refusing to run it as root") === 1 && strpos($installer, "if (\$rc === null) {\n\t\tfwrite(STDERR, \"install_extension: the \$type's database half was not run; refusing to run it as root") !== false,
	'and refuses rather than falling back to root when it cannot switch accounts');
check(substr_count($installer, "\$as = DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg(__FILE__)") === 1 && strpos($installer, 'command -v runuser') === false && strpos($installer, 'PHP_BINARY') === false,
	'both of root\'s children are started through asWebUser(), with its clean environment: no hand-built runuser line');
check(substr_count($installer, 'EmailSender::') === 1 && strpos($installer, "if (EmailSender::sendText(\$to, \$subject, \$body)) {\n\t\t\t\t\$sent++;") !== false
	&& strpos($installer, "if (install_extension_is_root()) {\n\t\t\$rc = install_extension_child(\$type, \$name, '--tell-admins'") !== false,
	'the email to the superadmins is sent only by a process that is not root, and counts only mail the sender took');
check(strpos($installer, "return function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');") !== false
	&& strpos((string)file_get_contents(PathHelper::getIncludePath('includes/DeploymentHelper.php')), "\$is_root = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');") !== false
	&& preg_match('/function_exists\(\'posix_geteuid\'\) && posix_geteuid\(\) !== 0/', $installer) === 0,
	'the installer asks whether it is root the way asWebUser() does, so a child can never be handed back to start itself again');
check(preg_match('/^\s*install_extension_register\(\$type, \$name, \$manager\);/m', $installer) === 1
	&& substr_count($installer, "install_extension_register(\$type, \$name, \$manager);") === 2
	&& substr_count($installer, "if (!install_extension_is_root()) {\n\t\tinstall_extension_register(\$type, \$name, \$manager);") === 1
	&& substr_count($installer, "if (!install_extension_is_root()) {\n\t\t\tinstall_extension_register(\$type, \$name, \$manager);") === 1,
	'the database half runs in this process only where the process is not root, signed package or not, --register included');
check(strpos($installer, "'unsigned_package_installed'") !== false
	&& strpos($installer, 'EmailSender::sendText($to, $subject, $body)') !== false,
	'every superadmin is emailed and the event log has a row');

// Every kind either fetches from the configured upgrade source and verifies,
// verifies a staged upload, writes something that is not executed, seals
// this server's data root to the site's own recovery key, which its backups
// already trust, or republishes the signed release the site runs. If that
// stops being true, this is the check that should stop it.
check(count(RootRequest::KINDS) === 16, 'there are sixteen kinds', implode(', ', RootRequest::KINDS));
$dispatcher = (string)file_get_contents(PathHelper::getIncludePath('utils/root_request.php'));
$publish_case = substr($dispatcher, (int)strpos($dispatcher, "case 'publish_upgrade':"), 2800);
check(strpos($publish_case, 'if (DeploymentHelper::mayMintReleaseVersion()) {') !== false
	&& strpos($publish_case, 'exit(2);') < strpos($publish_case, 'proc_open('),
	'publish_upgrade is refused on a site that may mint a version, before anything runs: a request signs no new code');
check(strpos($publish_case, 'proc_open(array(PHP_BINARY, $publisher, $version, $notes)') !== false
	&& strpos($publish_case, 'passthru(') === false,
	'its version and notes reach the publisher as argv words, with no shell between');
$asked = array_map(function ($part) use ($publish_case) { return strpos($publish_case, $part); }, array(
	'if (!PackageSignature::publisherBox()) {',
	'$verdict = PackageSignature::verify($folder, null, array(\'fresh\' => true));',
	"\$why = \$verdict->signed() ? ReleaseProvenance::notInRelease(\$folder, 'plugin', PathHelper::getRootDir()) : \$verdict->line();",
	"if (\$why !== '') {", 'proc_open('));
check(!in_array(false, $asked, true) && $asked === array_values(array_unique($asked)) && $asked[0] < $asked[1] && $asked[1] < $asked[2] && $asked[2] < $asked[3] && $asked[3] < $asked[4],
	'the publisher is a plugin\'s file: root starts it only out of the copy this site\'s release holds', json_encode($asked));
check(!in_array('reconcile_composer', RootRequest::KINDS, true), 'no reconcile_composer: a plugin ships its own vendor/ (plugin_own_vendor)');

// A data root is encrypted with the install or never: whoever has broken into
// a site may write this queue, and must not be able to ask for it.
check(!in_array('data_root_encrypt', RootRequest::KINDS, true) && strpos($dispatcher, "case 'data_root_encrypt'") === false
	&& preg_match("/joinery_data_root\\.sh'\\)[^;]*' encrypt/", $dispatcher) === 0 && strpos($dispatcher, "' encrypt'") === false,
	'no kind encrypts this server\'s data root');

// B43: the TPM2 choice. The queue is the web user's to write, so only the
// stricter way can be asked for (data_root_tpm2_off). No kind lets the chip
// open the data root again; that is root's own command.
$tpm2_case = substr($dispatcher, strpos($dispatcher, "case 'data_root_tpm2_off'"));
$tpm2_case = substr($tpm2_case, 0, strpos($tpm2_case, "\tcase '", 5));
check(strpos($tpm2_case, "' tpm2 off'") !== false && strpos($tpm2_case, '$args') === false
	&& strpos($tpm2_case, 'DataRootStatus::encrypted(DataRootStatus::read())') !== false,
	'data_root_tpm2_off runs tpm2 off on an encrypted data root and reads nothing from the request');
check(strpos($dispatcher, "tpm2 on'") === false && strpos($dispatcher, '"tpm2 on') === false,
	'no kind runs tpm2 on');

section('remove_plugin: root deletes a plugin directory only when the row and the manifest agree it may');

// The file half of a plugin uninstall (specs/post_release_fleet_defects.md B1).
// The queue is www-data-writable, so the request proves nothing; every check
// below is what root does before it deletes, run here against a scratch
// plugins directory and rows built by hand.
check(in_array('remove_plugin', RootRequest::KINDS, true), "'remove_plugin' is a kind");
// The file half is one function, root_request_plugin_files(), which the
// remove_plugin case calls whole and the run_plugin_remover case calls twice
// (--check before the remover, --remover-ran after it), so the two kinds
// cannot drift (specs/plugin_host_removal.md D6).
$remove_case = substr($dispatcher, strpos($dispatcher, 'function root_request_plugin_files('));
$remove_case = substr($remove_case, 0, strpos($remove_case, "\n}\n"));
check(strpos($dispatcher, "case 'remove_plugin':") !== false
	&& preg_match("/case 'remove_plugin':.*?root_request_plugin_files\(\(string\)\(\\\$args\['name'\] \?\? ''\), \\\$kind, false, \\\$request_install_id\);/s", $dispatcher) === 1,
	'remove_plugin calls the shared file half with the request\'s name');
$remover_case = substr($dispatcher, strpos($dispatcher, "case 'run_plugin_remover':"));
$remover_case = substr($remover_case, 0, strpos($remover_case, "\tcase '", 5));
check(strpos($remover_case, "in_array('--check', \$argv, true)") !== false
	&& strpos($remover_case, "root_request_plugin_files((string)(\$args['plugin'] ?? ''), \$kind, true, \$request_install_id);") !== false,
	'run_plugin_remover --check asks the checks and removes nothing');
check(strpos($remover_case, "in_array('--remover-ran', \$argv, true)") !== false
	&& strpos($remover_case, "root_request_plugin_files((string)(\$args['plugin'] ?? ''), \$kind, false, \$request_install_id);") !== false,
	'run_plugin_remover --remover-ran asks them again and removes the files');
check(strpos($remover_case, 'this runner is older than the tree') !== false && strpos($remover_case, 'exit(2)') !== false,
	'and the kind handed over whole (a runner older than the tree) is refused, nothing removed');
check(strpos($remove_case, "exit(\$check_only ? 3 : 0);") !== false,
	'a directory already gone answers 3 to the check and done to a removal');
$refusal_at = strpos($remove_case, 'PluginRemoval::refusal($name, $plugins_dir, $row, $install_id)');
$remove_at  = strpos($remove_case, 'PluginRemoval::remove($name, $plugins_dir)');
check($refusal_at !== false && $remove_at !== false && $refusal_at < $remove_at,
	'the dispatcher asks PluginRemoval::refusal() before PluginRemoval::remove()');
$gone_at = strpos($remove_case, 'PluginRemoval::already_gone($name, $plugins_dir)');
check($gone_at !== false && $gone_at < $refusal_at,
	'a directory already gone is answered first, as done: a retried request, or files a test removed itself (B22)');
check(strpos($remove_case, "PathHelper::getAbsolutePath('plugins')") !== false,
	'and removes under the real plugins directory, never a path the request named');
check(strpos($remove_case, 'Plugin::get_by_plugin_name($name)') !== false,
	'the row is read from the database, not taken from the request');

$rp = harness_scratch_dir('remove_plugin');
@mkdir($rp . '/plugins/goodplug', 0700, true);
file_put_contents($rp . '/plugins/goodplug/plugin.json', json_encode(array('name' => 'Good', 'version' => '1.0')));
@mkdir($rp . '/plugins/sysplug', 0700, true);
file_put_contents($rp . '/plugins/sysplug/plugin.json', json_encode(array('name' => 'Sys', 'is_system' => true)));
@mkdir($rp . '/elsewhere/outside', 0700, true);
file_put_contents($rp . '/elsewhere/outside/plugin.json', '{}');
symlink($rp . '/elsewhere/outside', $rp . '/plugins/linked');
$plugins_dir = $rp . '/plugins';

$row = function (string $status, int $active = 0, bool $system = false) {
	$p = new Plugin(null);
	$p->set('plg_name', 'x');
	$p->set('plg_status', $status);
	$p->set('plg_active', $active);
	$p->set('plg_is_system', $system);
	return $p;
};
$uninstalled = $row('uninstalled');

check(PluginRemoval::refusal('../etc', $plugins_dir, $uninstalled) !== '',
	'a name with a path separator is refused before anything is looked at');
check(PluginRemoval::refusal('', $plugins_dir, $uninstalled) !== '', 'an empty name is refused');
check(PluginRemoval::refusal('-rf', $plugins_dir, $uninstalled) !== '', 'a name that does not start with a letter is refused');
check(PluginRemoval::refusal('nosuch', $plugins_dir, $uninstalled) !== '', 'a name with no directory is refused');
check(PluginRemoval::already_gone('nosuch', $plugins_dir) && !PluginRemoval::already_gone('goodplug', $plugins_dir)
		&& !PluginRemoval::already_gone('linked', $plugins_dir) && !PluginRemoval::already_gone('../etc', $plugins_dir)
		&& !PluginRemoval::already_gone('', $plugins_dir) && !PluginRemoval::already_gone("nosuch\n", $plugins_dir),
	'already gone: only a plugin name with nothing at its path (not a directory, not a link, not a path, no line break)');
check(strpos(PluginRemoval::refusal('linked', $plugins_dir, $uninstalled), 'symlink') !== false,
	'a symlink under plugins/ is refused, so nothing outside plugins/ is ever removed');
check(strpos(PluginRemoval::refusal('sysplug', $plugins_dir, $uninstalled), 'is_system') !== false,
	'a manifest that says is_system is refused whatever the row says');
check(strpos(PluginRemoval::refusal('goodplug', $plugins_dir, null), 'no database row') !== false,
	'no row: refused');
check(strpos(PluginRemoval::refusal('goodplug', $plugins_dir, $row('inactive')), "'inactive', not uninstalled") !== false,
	'an inactive row is refused: only the uninstalled state means the data is gone');
check(PluginRemoval::refusal('goodplug', $plugins_dir, $row('active', 1)) !== '', 'an active row is refused');
check(PluginRemoval::refusal('goodplug', $plugins_dir, $row('uninstalled', 1)) !== '', 'an uninstalled row still flagged active is refused');
check(PluginRemoval::refusal('goodplug', $plugins_dir, $row('uninstalled', 0, true)) !== '', 'a row marked is_system is refused');
check(PluginRemoval::refusal('goodplug', $plugins_dir, $uninstalled) === '',
	'a real directory directly under plugins/, a plain manifest and an uninstalled row: allowed');
check(is_dir($rp . '/plugins/goodplug') && is_dir($rp . '/plugins/sysplug') && is_link($rp . '/plugins/linked'),
	'every refusal left the directories exactly as they were');

// Removal never follows a symlink inside the plugin.
@mkdir($rp . '/plugins/goodplug/sub', 0700, true);
file_put_contents($rp . '/plugins/goodplug/sub/a.php', '<?php');
file_put_contents($rp . '/elsewhere/outside/keep.txt', 'keep');
symlink($rp . '/elsewhere/outside', $rp . '/plugins/goodplug/sub/link');
@mkdir($rp . '/plugins/.replaced/goodplug.20260101000000', 0700, true);
@mkdir($rp . '/plugins/.replaced/goodplug_two.20260101000000', 0700, true);
file_put_contents($rp . '/plugins/.replaced/goodplug.20260101000000/plugin.json', '{}');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) { // root removes it whatever its mode
	chmod($rp . '/plugins/.replaced/goodplug.20260101000000', 0500);
	$stopped = false;
	try { PluginRemoval::remove('goodplug', $plugins_dir); } catch (RuntimeException $e) { $stopped = true; }
	check($stopped && is_dir($rp . '/plugins/goodplug') && !PluginRemoval::already_gone('goodplug', $plugins_dir),
		'a kept copy that cannot be removed stops the removal with the plugin still there, so the next run does the rest');
	chmod($rp . '/plugins/.replaced/goodplug.20260101000000', 0700);
}
$removed = PluginRemoval::remove('goodplug', $plugins_dir);
check(!file_exists($rp . '/plugins/.replaced/goodplug.20260101000000') && is_dir($rp . '/plugins/.replaced/goodplug_two.20260101000000'),
	'the copy kept when the plugin was replaced goes with it, and another plugin\'s stays');
check(!file_exists($rp . '/plugins/goodplug'), 'remove() deletes the plugin directory');
check($removed >= 4, 'and counts what it removed', (string)$removed);
check(is_file($rp . '/elsewhere/outside/keep.txt'), 'a symlink inside the plugin is unlinked, its target untouched');
@mkdir($rp . '/linked_copies/plugins/goodplug', 0700, true);
@mkdir($rp . '/linked_copies/outside/goodplug.d', 0700, true);
symlink($rp . '/linked_copies/outside', $rp . '/linked_copies/plugins/.replaced');
PluginRemoval::remove('goodplug', $rp . '/linked_copies/plugins');
check(!file_exists($rp . '/linked_copies/plugins/goodplug') && is_dir($rp . '/linked_copies/outside/goodplug.d'),
	'a link where the kept copies go is not followed: the plugin is removed, and nothing beyond the link');

@unlink($rp . '/plugins/linked');
@unlink($rp . '/elsewhere/outside/keep.txt');
@unlink($rp . '/elsewhere/outside/plugin.json');
@rmdir($rp . '/elsewhere/outside'); @rmdir($rp . '/elsewhere');
@unlink($rp . '/plugins/sysplug/plugin.json'); @rmdir($rp . '/plugins/sysplug');
@rmdir($rp . '/plugins'); @rmdir($rp);

section('remove_theme: root deletes a theme directory on the same checks, and never a theme the site is using');

// The dispatcher's case, run for real in tests/functional/plugins/theme_removal_test.php;
// here what it is made of.
check(in_array('remove_theme', RootRequest::KINDS, true), "'remove_theme' is a kind");
$theme_case = substr($dispatcher, (int)strpos($dispatcher, "case 'remove_theme':"));
$theme_case = substr($theme_case, 0, (int)strpos($theme_case, "\tcase '", 5));
check(substr_count($theme_case, '$args') === 3 && strpos($theme_case, "\$name = isset(\$args['name']) && is_string(\$args['name']) ? \$args['name'] : '';") !== false,
	'the case reads the name from the request and nothing else');
$refusal_at = strpos($theme_case, 'ThemeRemoval::refusal($name, $themes_dir, $row, ThemeRemoval::in_use())');
$remove_at  = strpos($theme_case, 'PluginRemoval::remove($name, $themes_dir)');
check($refusal_at !== false && $remove_at !== false && $refusal_at < $remove_at
	&& strpos($theme_case, "\$themes_dir = PathHelper::getAbsolutePath('theme');") !== false
	&& strpos($theme_case, 'Theme::get_by_theme_name($name)') !== false,
	'and asks ThemeRemoval::refusal(), with the row and the settings root reads itself, before it removes anything under the real theme directory');
check($theme_case !== '' && preg_match('/->(permanent_delete|save|set)\(/', $theme_case) === 0,
	'it writes no row: deleting one follows deletion rules, which can load a plugin\'s models, and this runs as root');

$rt = harness_scratch_dir('remove_theme');
$themes_dir = $rt . '/theme';
foreach (array('goodtheme' => array('name' => 'Good'), 'systheme' => array('name' => 'Sys', 'is_system' => true)) as $n => $manifest) {
	@mkdir($themes_dir . '/' . $n . '/assets', 0700, true);
	file_put_contents($themes_dir . '/' . $n . '/theme.json', json_encode($manifest));
	file_put_contents($themes_dir . '/' . $n . '/assets/look.css', '');
}
@mkdir($themes_dir . '/nomanifest', 0700, true);
@mkdir($rt . '/elsewhere/outside', 0700, true);
file_put_contents($rt . '/elsewhere/outside/keep.txt', 'keep');
symlink($rt . '/elsewhere/outside', $themes_dir . '/linked');

$theme_row = function (string $status, bool $active = false, bool $system = false) {
	$t = new Theme(null);
	$t->set('thm_name', 'x');
	$t->set('thm_status', $status);
	$t->set('thm_is_active', $active);
	$t->set('thm_is_system', $system);
	return $t;
};
$deleted = $theme_row('uninstalled');
$unused = array('active' => 'othertheme', 'look' => '');
$why_not = function (string $name, ?Theme $row, array $in_use) use ($themes_dir) {
	return ThemeRemoval::refusal($name, $themes_dir, $row, $in_use);
};

$believed = array();
foreach (array('', '.', '..', '../etc', '../plugins', 'goodtheme/../systheme', 'goodtheme/', '/etc', 'good theme', '-rf', '9theme',
		"goodtheme\n", "goodtheme\0", 'goodtheme.replaced.1') as $bad) {
	if (strpos($why_not($bad, $deleted, $unused), 'is not a theme name') === false || PluginRemoval::already_gone($bad, $themes_dir)) {
		$believed[] = json_encode($bad);
	}
}
check($believed === array(), 'a name that is anything but one plain directory name is refused as no theme name', implode(', ', $believed));
check(strpos($why_not('nosuch', $deleted, $unused), 'theme/nosuch does not exist') !== false, 'a name with no directory is refused');
check(strpos($why_not('linked', $deleted, $unused), 'symlink') !== false, 'a symlink under theme/ is refused, so nothing outside theme/ is ever removed');
check(strpos($why_not('systheme', $deleted, $unused), 'is_system in its manifest') !== false,
	'a manifest that says is_system is refused whatever the row says');
check(strpos($why_not('goodtheme', $theme_row('uninstalled', false, true), $unused), 'system theme') !== false, 'a row marked is_system is refused');
check(strpos($why_not('goodtheme', null, $unused), 'no database row') !== false, 'no row: refused');
check(strpos($why_not('goodtheme', $theme_row('installed'), $unused), "'installed', not uninstalled") !== false,
	'a theme nobody deleted is refused');
check(strpos($why_not('goodtheme', $deleted, array('active' => 'goodtheme', 'look' => '')), 'active theme') !== false,
	'the theme the settings name as active is refused, even with a row that says uninstalled');
check(strpos($why_not('goodtheme', $theme_row('uninstalled', true), $unused), 'active theme') !== false, 'a row still flagged active is refused');
check(strpos($why_not('goodtheme', $deleted, array('active' => 'othertheme', 'look' => 'goodtheme')), 'applied look') !== false,
	'the applied look is refused');
check($why_not('goodtheme', $deleted, $unused) === '', 'a real directory directly under theme/, a deleted theme\'s row and neither slot naming it: allowed');
check($why_not('nomanifest', $deleted, $unused) === '', 'one with no theme.json left (a removal that stopped part way) can still be removed');
check(is_file($themes_dir . '/goodtheme/theme.json') && is_file($themes_dir . '/systheme/theme.json') && is_link($themes_dir . '/linked'),
	'every answer left the directories exactly as they were');

symlink($rt . '/elsewhere/outside', $themes_dir . '/goodtheme/assets/link');
check(PluginRemoval::remove('goodtheme', $themes_dir) === 5 && !file_exists($themes_dir . '/goodtheme'), 'remove() deletes the theme directory');
check(is_file($rt . '/elsewhere/outside/keep.txt') && is_dir($themes_dir . '/systheme'), 'a symlink inside it is unlinked, its target and the other themes untouched');

section('A request names the document, never the directory');

// save_doc used to carry docs_dir. The queue is www-data-writable, so a request
// that names a directory is a request that chooses where root writes: point it
// at plugins/<something>/docs and a .md lands in the tree wherever the key
// resolves. Root derives the directory from the key instead, so there is
// nothing in the request left to point anywhere.
$save_doc_case = substr($dispatcher, strpos($dispatcher, "case 'save_doc'"));
$save_doc_case = substr($save_doc_case, 0, strpos($save_doc_case, "\tcase '"));

check(strpos($save_doc_case, "args['docs_dir']") === false,
	'the dispatcher reads no docs_dir out of the request',
	'a request carrying one is ignored: the key is the only thing it gets to say');
check(strpos($dispatcher, "docs_dir'") === false || strpos($dispatcher, "\$args['docs_dir']") === false,
	'and docs_dir is not read anywhere else in it');
check(strpos($save_doc_case, "strpos(\$key, 'plugin/')") !== false
	&& strpos($save_doc_case, "'/docs'") !== false,
	'root derives the directory from the key',
	"a plugin/<name>/ key is that plugin's docs/, anything else is core docs/");

// The web side stopped sending it, so a request in flight from an older release
// is the only one that can carry it - and it is ignored when it arrives.
$help_edit = (string)file_get_contents(PathHelper::getIncludePath('adm/logic/admin_help_edit_logic.php'));
$submit = substr($help_edit, strpos($help_edit, "RootRequest::submit('save_doc'"));
$submit = substr($submit, 0, strpos($submit, '));'));
check(strpos($submit, 'docs_dir') === false,
	'and the docs editor no longer sends it');

section('Submitting writes one request and nothing else');

// A scratch queue: RootState points every submit, status and transcript read
// at it, so nothing lands in this box's real queue for its converger to carry
// out, and the test may move files between queued and running itself.
$rq_scratch = harness_scratch_dir('root_request_state');
foreach (array('/root_requests', '/root_request_outcomes/running', '/root_request_outcomes/done',
               '/root_request_outcomes/failed', '/root_request_logs') as $sub) {
	@mkdir($rq_scratch . $sub, 0700, true);
}
$stand_in = RootRequest::$queue_stand_in;
check(is_string($stand_in) && strpos($stand_in, PathHelper::getSiteRoot() . '/cache/tests/root_requests/') === 0,
	'under the harness every request goes to a folder of the run, not root\'s queue', (string)$stand_in);
$real_before = count(glob(RootState::queueDir() . '/*.json') ?: array());
$held = RootRequest::submit('write_agent_files', array('note' => 'stand-in'), 4500);
check(is_file($stand_in . '/' . $held . '.json') && count(glob(RootState::queueDir() . '/*.json') ?: array()) === $real_before
	&& RootRequest::status($held)['state'] === 'queued',
	'a request submitted there is in that folder, nothing is added to root\'s queue, and it reads as queued');
// From here the real path, with root's whole folder stood in for.
RootRequest::$queue_stand_in = null;
RootState::$override = $rq_scratch;

$id = RootRequest::submit('write_agent_files', array('note' => 'test'), 4500);
check(preg_match('/^\d{9,12}-[0-9a-f]{8}$/', $id) === 1, 'the id carries a time and a nonce', $id);

$path = RootState::queueDir() . '/' . $id . '.json';
check(is_file($path), 'the request file is in the queue');
check(strpos($path, $rq_scratch) === 0, 'and the queue is where RootState says');
$body = json_decode((string)file_get_contents($path), true);
check(is_array($body) && $body['kind'] === 'write_agent_files', 'it names the kind');
check(($body['args']['note'] ?? '') === 'test', 'and carries its arguments verbatim');
check((int)($body['requested_by'] ?? 0) === 4500, 'and who asked');

$status = RootRequest::status($id);
check($status['state'] === 'queued', 'status reads queued');
check($status['kind'] === 'write_agent_files', 'and reports the kind');
check(RootRequest::transcript($id) === '', 'there is no transcript until it runs');

$pending = RootRequest::pending();
$ids = array_column($pending, 'id');
check(in_array($id, $ids, true), 'it shows up as pending');
check(RootRequest::oldest_pending_age() !== null, 'and the queue reports an age');

section('Arguments that cannot be encoded are refused, not queued empty');

// json_encode returns false on invalid UTF-8, which a save_doc body can carry.
// Writing `false` queued an empty file that root refused with exit 2 and no
// transcript — a save that failed for a reason nobody could see.
$threw = false;
try {
	RootRequest::submit('save_doc', array('content' => "\xB1\x31 not utf-8"));
} catch (InvalidArgumentException $e) {
	$threw = strpos($e->getMessage(), 'could not be encoded') !== false;
}
check($threw, 'a request whose arguments will not encode is refused at submit',
	'queueing it wrote an empty file and failed silently later');

section('An id from a request parameter cannot become a path');

// status() and transcript() are reachable from the polling endpoint, and both
// build a filesystem path from what they are handed.
foreach (array('../../../etc/passwd', 'a/../b', '../secrets', '1789000000-ZZZZZZZZ',
               '1789000000-abc', '', '.', '*') as $hostile) {
	check(RootRequest::status($hostile)['state'] === 'unknown',
		'status refuses ' . var_export($hostile, true));
	check(RootRequest::transcript($hostile) === '',
		'transcript refuses ' . var_export($hostile, true));
}

@unlink($path);

section('run_plugin_installer and run_plugin_remover: two of the three kinds whose arguments reach a shell, and only once per plugin');

// The invariant is stated in three places, and each names its three exceptions.
$rr_source = (string)file_get_contents(PathHelper::getIncludePath('includes/RootRequest.php'));
check(strpos($rr_source, 'These three are the only kinds whose arguments do.') !== false,
	'RootRequest\'s header names host_helper, run_plugin_installer and run_plugin_remover as the only kinds whose arguments become shell words');
check(strpos($runner, 'with three exceptions,') !== false && strpos($runner, '^[a-z][a-z0-9_]{1,49}$') !== false,
	'so does the runner, with the pattern the name must match first');
check(substr_count($dispatcher, 'this runner is older than the tree') === 3,
	'the dispatcher refuses all three handed over whole: only the runner carries them out');
check(in_array('run_plugin_remover', RootRequest::KINDS, true), "'run_plugin_remover' is a kind");
$rem_first = RootRequest::submit('run_plugin_remover', array('plugin' => 'rqtest_remover'), 4500);
check(RootRequest::submit('run_plugin_remover', array('plugin' => 'rqtest_remover'), 4500) === $rem_first,
	'a second removal request for the same plugin while one is queued returns the first');
$rem_inst = RootRequest::submit('run_plugin_installer', array('plugin' => 'rqtest_remover'), 4500);
check($rem_inst !== $rem_first, 'an installer request for the same plugin is its own request (the kinds do not share)');
$qdir0 = RootState::queueDir();
@unlink($qdir0 . '/' . $rem_first . '.json');
@unlink($qdir0 . '/' . $rem_inst . '.json');

$first = RootRequest::submit('run_plugin_installer', array('plugin' => 'rqtest_plugin'), 4500);
$second = RootRequest::submit('run_plugin_installer', array('plugin' => 'rqtest_plugin'), 4500);
check($second === $first, 'a second click while one is queued returns the first request');
$other = RootRequest::submit('run_plugin_installer', array('plugin' => 'rqtest_other'), 4500);
check($other !== $first, 'a different plugin gets its own request');
$qdir = RootState::queueDir();
$odir = RootState::outcomeDir();
rename($qdir . '/' . $first . '.json', $odir . '/running/' . $first . '.json');
check(RootRequest::submit('run_plugin_installer', array('plugin' => 'rqtest_plugin'), 4500) === $first,
	'and while it is running');
@unlink($odir . '/running/' . $first . '.json');
@unlink($qdir . '/' . $other . '.json');
$third = RootRequest::submit('run_plugin_installer', array('plugin' => 'rqtest_plugin'), 4500);
check($third !== $first, 'once it is finished, a click queues a new one');
@unlink($qdir . '/' . $third . '.json');

section('The runner carries requests out, and refuses what it does not know');

// Executed, not read: a scratch site with its own queue, the runner's root gate
// stripped so the harness can drive it, and a stand-in for the dispatcher so
// nothing real is installed. It is this user's own, outside the site's cache/: the
// runner refuses a site below a folder the web server's account owns.
$site = harness_owned_scratch_dir('root_request_site');
foreach (array('/public_html/plugins', '/public_html/utils', '/config',
               '/cache/root_requests', '/logs', '/maintenance_scripts/install_tools') as $sub) {
	@mkdir($site . $sub, 0700, true);
}
file_put_contents($site . '/config/Globalvars_site.php', "<?php\n");
$tools = dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools';
foreach (array('_config_secrets.sh', '_tree_trust.sh') as $helper) {
	copy($tools . '/' . $helper, $site . '/maintenance_scripts/install_tools/' . $helper);
}

// The stand-in records what it was told and fails one kind, so both outcomes
// are exercised.
file_put_contents($site . '/public_html/utils/root_request.php',
	"<?php\necho 'kind=' . (\$argv[1] ?? '') . ' ' . (\$argv[2] ?? '') . \"\\n\";\n"
	. "exit((\$argv[1] ?? '') === 'save_doc' ? 3 : 0);\n");

$runner_path = $site . '/maintenance_scripts/install_tools/_plugin_installers_start.sh';
file_put_contents($runner_path,
	str_replace('[[ "$(id -u)" == "0" ]] || return 0', ':', $runner));

$now = time();
$good   = $now . '-aaaaaaaa';
$failing = $now . '-bbbbbbbb';
$bogus  = $now . '-cccccccc';
file_put_contents($site . '/cache/root_requests/' . $good . '.json',
	json_encode(array('kind' => 'write_agent_files', 'args' => array(), 'requested_at' => $now)));
file_put_contents($site . '/cache/root_requests/' . $failing . '.json',
	json_encode(array('kind' => 'save_doc', 'args' => array(), 'requested_at' => $now)));
file_put_contents($site . '/cache/root_requests/' . $bogus . '.json',
	json_encode(array('kind' => 'rm -rf /', 'args' => array(), 'requested_at' => $now)));
file_put_contents($site . '/cache/root_requests/not-an-id.json',
	json_encode(array('kind' => 'upgrade')));

$out = (string)shell_exec('bash ' . escapeshellarg($runner_path)
	. ' --site-root=' . escapeshellarg($site) . ' 2>&1');

$q = $site . '/cache/root_requests';
check(is_file($q . '/done/' . $good . '.json'), 'a request that succeeded is in done/', $out);
check(trim((string)@file_get_contents($q . '/done/' . $good . '.exit')) === '0',
	'with its exit code beside it');
check(is_file($q . '/failed/' . $failing . '.json'), 'one that failed is in failed/');
check(trim((string)@file_get_contents($q . '/failed/' . $failing . '.exit')) === '3',
	'with the code it failed on, so the page can say what happened');
check(is_file($q . '/failed/' . $bogus . '.json'),
	'a kind the runner does not know is refused, not run',
	'this is the check that keeps a command out of the queue');
check(strpos($out, 'names no known kind') !== false, 'and says so');
check(is_file($q . '/not-an-id.json'),
	'a file whose name is not a request id is left alone, never executed');

$log = (string)@file_get_contents($site . '/logs/root_requests/' . $good . '.log');
check(strpos($log, 'kind=write_agent_files') !== false,
	'the transcript records the run', $log);
check(strpos($log, '--request=' . $good) !== false,
	'and the dispatcher is given the id, not the arguments',
	'arguments stay in the file so nothing a web request wrote becomes a shell word');

section('A run killed mid-request does not retry it silently');

@mkdir($q . '/running', 0700, true);
$stale = ($now - 7200) . '-dddddddd';
file_put_contents($q . '/running/' . $stale . '.json',
	json_encode(array('kind' => 'upgrade', 'args' => array())));
touch($q . '/running/' . $stale . '.json', $now - 7200);
$out2 = (string)shell_exec('bash ' . escapeshellarg($runner_path)
	. ' --site-root=' . escapeshellarg($site) . ' 2>&1');
check(is_file($q . '/failed/' . $stale . '.json'),
	'a request left running by a killed run is set aside, not repeated',
	'repeating it blindly could run half an install twice');
check(strpos($out2, 'abandoned') !== false, 'and is reported as abandoned');
$exit_raw = trim((string)@file_get_contents($q . '/failed/' . $stale . '.exit'));
check($exit_raw === (string)RootRequest::ABANDONED_EXIT,
	'the recorded exit code is a number',
	'the word that used to be written here cast to 0, and the page said "Failed, exit 0": ' . $exit_raw);

// And a second run must not declare a LIVE request abandoned. mv preserves the
// submission mtime, so ageing on that made a request that waited an hour before
// starting look abandoned the moment it began.
$fresh = (time()) . '-eeeeeeee';
file_put_contents($q . '/running/' . $fresh . '.json',
	json_encode(array('kind' => 'upgrade', 'args' => array())));
touch($q . '/running/' . $fresh . '.json', time() - 7200);   // submitted two hours ago
touch($q . '/running/' . $fresh . '.json');                   // started just now
shell_exec('bash ' . escapeshellarg($runner_path) . ' --site-root=' . escapeshellarg($site) . ' 2>&1');
check(is_file($q . '/running/' . $fresh . '.json'),
	'a request that started recently is left alone however long it waited to start',
	'the sweep ages by when a request STARTED, not when it was submitted');
@unlink($q . '/running/' . $fresh . '.json');

// One runner at a time. The cron form has no oneshot to lean on, and an upgrade
// takes minutes: two ticks inside one upgrade used to have the second declare
// the first's live request abandoned.
$runner_text = (string)file_get_contents($runner_path);
check(strpos($runner_text, 'flock -w "${LOCK_WAIT_SECONDS}" 9') !== false,
	'the queue is held under a kernel lock while it is worked, and a second runner waits for it');

// Clean up the scratch site.
shell_exec('rm -rf ' . escapeshellarg($site));

section('install_plugin: the name is validated by root before it is a shell word');

// install_extension.php reads any argument that starts with "-" as one of its own
// options, so a by-name install carrying "--staged=<dir>" would become a staged
// install of a directory the web user chose. The dispatcher is read, not run:
// running it needs a request in this site's own queue, which the host converger
// would carry out. The pin is that validateName() stands between the request's
// name and the passthru in both the install_plugin and install_theme case.
$dispatcher = (string)file_get_contents(PathHelper::getRootDir() . '/utils/root_request.php');
$case_start = strpos($dispatcher, "case 'install_plugin':");
$case_end = strpos($dispatcher, "case 'install_package':", $case_start ?: 0);
$install_case = ($case_start !== false && $case_end !== false) ? substr($dispatcher, $case_start, $case_end - $case_start) : '';
check($install_case !== '', 'the install_plugin case is where it was', 'root_request.php changed shape; re-pin this check');
$validate_at = strpos($install_case, 'validateName(');
$passthru_at = strpos($install_case, 'passthru(');
check($validate_at !== false && $passthru_at !== false && $validate_at < $passthru_at,
	'validateName() is called on the request\'s name before the passthru',
	'a name beginning with - is an install_extension.php option (specs/shell_command_audit.md U1)');
check(strpos($install_case, "escapeshellarg((string)(\$args['name']") === false,
	'the raw request value is no longer the thing escaped into the command');
check((new PluginManager())->validateName('--staged=/var/www/html/x/uploads/staging/evil') === false
	&& (new PluginManager())->validateName('-register') === false
	&& (new PluginManager())->validateName('event_manager') === true,
	'validateName() refuses a name beginning with - and accepts a plain one');

section('A page knows whether anything will act on its request');

$state = RootRequest::actorState();
check(in_array($state, array('present', 'stale', 'absent'), true),
	'the actor state is one of present, stale, absent', $state);
check($state === 'present' ? RootRequest::actorWarning() === ''
	: RootRequest::actorWarning() !== '',
	'a machine that cannot promise to carry a request out says so before the button');

harness_finish();
