<?php
/** @joinery-test
 * name: package_signature_report
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * PackageSignatureReport: what a site's signature check says of each plugin
 * and theme folder, and what of that may leave the site (the
 * package_signatures agent word; specs/agent_recipes_and_vocabulary.md, the
 * 2026-12-10 row and reviewer2's conditions C1 to C7).
 *
 *  - a verdict is a word from the closed list, never the verifier's sentence
 *  - a folder is named only when it has a registry row or its own manifest
 *    AND its name has a package's shape; any other is counted, never named
 *  - no key, path or file name is in the report
 *  - what is not signed sorts first and the named list is capped
 *  - the script prints one line and nothing else, and takes no argument
 *
 * Offline: a site root built here, signed with a key made here.
 * Run: php tests/run.php --only=tests/unit/package_signature_report_test.php
 *
 * @version 1.1 - replaced copies in .replaced/ are counted one by one, by verdict
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$site = harness_scratch_dir('package_signature_report') . '/site';
$pair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($pair);
$stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
@mkdir($site . '/config', 0755, true);
$keys_file = $site . '/config/keys';
file_put_contents($keys_file, base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");

/** A package folder with its files; signed by $key when one is given. */
$package = function (string $kind_dir, string $name, array $files, ?string $key = null) use ($site) {
	$dir = "$site/public_html/$kind_dir/$name";
	$lines = '';
	foreach ($files as $rel => $body) {
		@mkdir(dirname("$dir/$rel"), 0755, true);
		file_put_contents("$dir/$rel", $body);
		$lines .= hash('sha256', $body) . "  public_html/$kind_dir/$name/$rel\n";
	}
	if ($key !== null) {
		file_put_contents("$dir/RELEASE_MANIFEST", $lines);
		file_put_contents("$dir/RELEASE_MANIFEST.sig", base64_encode(sodium_crypto_sign_detached($lines, $key)) . "\n");
	}
	return $dir;
};

$package('plugins', 'good', array('plugin.json' => '{"name":"good"}', 'includes/A.php' => '<?php // a'), $secret);
$edited = $package('plugins', 'edited', array('plugin.json' => '{"name":"edited"}', 'x.php' => '<?php // x'), $secret);
file_put_contents($edited . '/x.php', '<?php // changed after signing');
$package('plugins', 'strangers', array('plugin.json' => '{"name":"strangers"}'), $stranger);
$package('plugins', 'handmade', array('plugin.json' => '{"name":"handmade"}'));
$package('plugins', 'registered_only', array('readme.txt' => 'no manifest of its own'));
$package('plugins', 'alice-tax-2026', array('notes.txt' => 'a folder a person left here'));
$package('plugins', 'Bobs.Backup', array('plugin.json' => '{"name":"x"}'));
$package('plugins', 'good.replaced.20261201T000000Z', array('plugin.json' => '{"name":"good"}'));
$package('plugins', '.replaced/good.20261226224801', array('plugin.json' => '{"name":"good"}'));
$package('plugins', '.replaced/handmade.20261226224801', array('plugin.json' => '{"name":"handmade"}'));
file_put_contents("$site/public_html/plugins/stray.php", '<?php // in no package');
$package('theme', 'look', array('theme.json' => '{"name":"look","styles":["style.css"]}', 'style.css' => 'body{color:#111}'));
$package('theme', 'pages', array('theme.json' => '{"name":"pages"}', 'views/index.php' => '<?php // a page'));

$registered = array('plugin' => array('good', 'registered_only', 'not_on_disk'), 'theme' => array());
$report = PackageSignatureReport::run($site, $keys_file, $registered);
$json = json_encode($report);
$by = array();
foreach ($report['packages'] as $row) { $by[$row['kind'] . ' ' . $row['name']] = $row; }

section('Each folder the site knows as a package: its name and one word');
check(array_keys($report) === array('version', 'core', 'packages', 'more', 'unnamed') && $report['version'] === 1,
	'the report has its five keys', implode(',', array_keys($report)));
check($report['core'] === PackageSignature::UNSIGNED, 'core answers with a word of its own', (string)$report['core']);
check(($by['plugin good'] ?? null) === array('kind' => 'plugin', 'name' => 'good', 'verdict' => 'signed'),
	'a signed plugin is signed, and the row is a kind, a name and a verdict', var_export($by['plugin good'] ?? null, true));
check(($by['plugin edited']['verdict'] ?? '') === 'tampered', 'a file changed since signing is tampered', var_export($by['plugin edited'] ?? null, true));
check(($by['plugin strangers'] ?? null) === array('kind' => 'plugin', 'name' => 'strangers', 'verdict' => 'unknown_key', 'retired' => false),
	'a key the site never trusted is unknown_key, and says it is not one the site retired', var_export($by['plugin strangers'] ?? null, true));
check(($by['plugin handmade']['verdict'] ?? '') === 'unsigned', 'a folder with its own manifest and no signature is named, and unsigned');
check(($by['plugin registered_only']['verdict'] ?? '') === 'unsigned', 'a folder with a registry row and no manifest is named too');
check(($by['theme look'] ?? null) === array('kind' => 'theme', 'name' => 'look', 'verdict' => 'unsigned', 'style' => true),
	'an unsigned theme that holds nothing that runs says so', var_export($by['theme look'] ?? null, true));
check(($by['theme pages'] ?? null) === array('kind' => 'theme', 'name' => 'pages', 'verdict' => 'unsigned'),
	'an unsigned theme with a page is plainly unsigned', var_export($by['theme pages'] ?? null, true));
$bad_words = array();
foreach ($report['packages'] as $row) {
	if (!in_array($row['verdict'], PackageSignatureReport::VERDICTS, true)) { $bad_words[] = $row['verdict']; }
}
check(!$bad_words, 'every verdict is a word from the closed list', implode(',', $bad_words));
$constants = array_filter((new ReflectionClass('PackageSignature'))->getConstants(), function ($v, $k) {
	return is_string($v) && preg_match('/^[a-z_]+$/', $v) && !in_array($k, array('MANIFEST_NAME', 'SIGNATURE_NAME', 'STATEMENT_NAME'), true)
		&& strpos($k, '_FILE') === false && strpos($k, 'NAME') === false;
}, ARRAY_FILTER_USE_BOTH);
check(!array_diff($constants, PackageSignatureReport::VERDICTS),
	'the closed list holds every verdict PackageSignature can give', implode(',', array_diff($constants, PackageSignatureReport::VERDICTS)));

section('A folder the site does not know as a package is counted, never named');
check(!isset($by['plugin alice-tax-2026']) && strpos($json, 'alice') === false,
	'a folder with no registry row and no manifest: its name does not leave');
check(!isset($by['plugin Bobs.Backup']) && strpos($json, 'Bobs') === false,
	'a folder with a manifest whose name has no package\'s shape: its name does not leave');
check(strpos($json, 'replaced') === false, 'a set-aside copy is counted, not named');
check(strpos($json, 'stray') === false && strpos($json, 'not_on_disk') === false,
	'a file in no package is counted, and a registry row with no folder is not reported');
$unnamed = json_decode(json_encode($report['unnamed']), true);
check($unnamed === array('plugin' => array('extra_file' => 1, 'unsigned' => 5)),
	'the count is by kind and verdict', var_export($unnamed, true));
check(strpos(json_encode(PackageSignatureReport::run($site, $keys_file, array('plugin' => array('alice-tax-2026'), 'theme' => array()))), 'alice-tax-2026') !== false,
	'the same folder is named once the site registers it');

section('Never a key, a path or a file name');
check(strpos($json, base64_encode(sodium_crypto_sign_publickey($pair))) === false && strpos($json, substr(base64_encode(sodium_crypto_sign_publickey($pair)), 0, 12)) === false,
	'no key and no part of one');
check(strpos($json, '/') === false && strpos($json, 'x.php') === false && strpos($json, 'public_html') === false,
	'no path and no file name, though the verifier\'s sentence names the changed file', $json);
$allowed = array('kind', 'name', 'verdict', 'retired', 'style');
$extra = array();
foreach ($report['packages'] as $row) { $extra = array_merge($extra, array_diff(array_keys($row), $allowed)); }
check(!$extra, 'a row carries nothing but its declared fields', implode(',', $extra));

section('What is not signed first, and the list is capped');
$first_signed = null; $last_unsigned = null;
foreach ($report['packages'] as $i => $row) {
	if ($row['verdict'] === 'signed') { $first_signed = $first_signed ?? $i; } else { $last_unsigned = $i; }
}
check($first_signed !== null && $last_unsigned !== null && $last_unsigned < $first_signed, 'every row that is not signed comes before the signed ones');
check($report['more'] === 0, 'nothing is left out of a short list');
for ($i = 0; $i < PackageSignatureReport::MAX_NAMED + 5; $i++) {
	$package('theme', 'many' . $i, array('theme.json' => '{"name":"m"}', 'p.php' => '<?php'));
}
$big = PackageSignatureReport::run($site, $keys_file, $registered);
check(count($big['packages']) === PackageSignatureReport::MAX_NAMED && $big['more'] === count($by) + PackageSignatureReport::MAX_NAMED + 5 - PackageSignatureReport::MAX_NAMED,
	'the named list stops at the cap and says how many more there are', count($big['packages']) . ' + ' . $big['more']);

section('The line, and the script that prints it');
$line = PackageSignatureReport::format_output($report);
check(strpos($line, 'SIGNATURES={') === 0 && substr_count($line, "\n") === 1 && json_decode(substr($line, 11), true) !== null,
	'one line: SIGNATURES= and a JSON object');
$script = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/package_signatures.php';
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --plugin=good 2>&1', $arg_out, $arg_rc);
check($arg_rc === 2 && strpos(implode("\n", $arg_out), 'SIGNATURES=') === false, 'the script refuses any argument and reports nothing', implode(' | ', $arg_out));
$source = (string)file_get_contents($script);
check(strpos($source, "PHP_SAPI !== 'cli'") !== false && strpos($source, 'SKIP_DEFAULT_EXCEPTION_HANDLER') !== false
	&& strpos($source, '~PHP_OUTPUT_HANDLER_REMOVABLE') !== false && strpos($source, "ini_set('error_log', '/dev/null')") !== false,
	'command line only, the site\'s error handler off, what the site prints discarded, error lines sent nowhere');
check(strpos($source, '$argv[') === false && strpos($source, 'getenv') === false && strpos($source, '$_SERVER') === false && strpos($source, 'STDIN') === false,
	'it reads no argument, no environment and no input');
check(substr_count($source, 'SIGNATURES=') >= 1 && strpos($source, '"error":"run"') !== false,
	'a run that does not finish answers with the one error line');

harness_finish();
