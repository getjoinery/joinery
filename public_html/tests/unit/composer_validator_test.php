<?php
/** @joinery-test
 * name: composer_validator
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */

/**
 * ComposerValidator reads installed state from the vendor tree itself
 * (vendor/composer/installed.json), never from composer.lock. Regression for
 * the getjoinery OAuth outage: a hand-assembled vendor tree (autoload.php
 * present, most packages absent) passed validation for months because the
 * validator compared composer.json against the shipped composer.lock — two
 * files that travel together with the source and always agree.
 *
 * Presence is also not enough on its own: a vendor tree can carry every required
 * package name at a version the deployed source cannot run against, so an
 * installed version that differs from composer.lock is a failure too.
 *
 * The other libraries of the lock, which composer.json does not name, are
 * compared too: one that is not as the lock has it is a warning and starts an
 * install, and a site where that install cannot run goes on with what it has.
 *
 * @version 1.3 - Covers a library's folder with nothing in it, and an install that broke off
 * @version 1.2 - Covers the libraries composer.json does not name, and the install
 * @version 1.1 - Covers the version-mismatch check
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/ComposerValidator.php'));

// ---------------------------------------------------------------------------
section('Deployed vendor tree validates');
// ---------------------------------------------------------------------------

$live = new ComposerValidator();
check($live->validate() === true,
	'the environment vendor tree passes validation',
	implode(' | ', $live->getErrors()));

// ---------------------------------------------------------------------------
// Scratch vendor trees
// ---------------------------------------------------------------------------

$scratch = rtrim(sys_get_temp_dir(), '/') . '/cvt_' . substr(md5(uniqid('', true)), 0, 8);
mkdir($scratch . '/composer', 0777, true);
file_put_contents($scratch . '/autoload.php', "<?php\n");
harness_defer(function () use ($scratch) {
	@unlink($scratch . '/composer/installed.json');
	@unlink($scratch . '/autoload.php');
	@rmdir($scratch . '/composer');
	@rmdir($scratch);
});

// ---------------------------------------------------------------------------
section('Hand-assembled vendor tree (no installed.json) is rejected');
// ---------------------------------------------------------------------------

// The getjoinery failure shape: autoload.php exists, composer.json and
// composer.lock exist in the source tree, but composer never ran here.
$bare = new ComposerValidator($scratch . '/');
check($bare->validate() === false,
	'a vendor tree without composer/installed.json fails validation');
$bare_errors = implode(' | ', $bare->getErrors());
check(strpos($bare_errors, 'Missing required packages') !== false,
	'the failure is reported as missing packages (install-fixable)',
	$bare_errors);

// ---------------------------------------------------------------------------
section('Partially installed vendor tree is rejected');
// ---------------------------------------------------------------------------

// installed.json present but listing only a subset of composer.json requires.
file_put_contents($scratch . '/composer/installed.json', json_encode(array(
	'packages' => array(
		array('name' => 'guzzlehttp/guzzle', 'version' => '7.9.0'),
	),
)));
$partial = new ComposerValidator($scratch . '/');
check($partial->validate() === false,
	'a vendor tree missing required packages fails validation');
$partial_errors = implode(' | ', $partial->getErrors());
check(strpos($partial_errors, 'stripe/stripe-php') !== false,
	'a specific absent package is named in the errors',
	$partial_errors);
check(strpos($partial_errors, 'guzzlehttp/guzzle') === false,
	'packages present in installed.json are not reported missing',
	$partial_errors);

// ---------------------------------------------------------------------------
section('Vendor tree at the wrong version is rejected');
// ---------------------------------------------------------------------------

// Every required package present, but one sits at a version the lock does not
// pin. This is the deploy shape a presence-only check misses: the node passes
// validation, skips composer install, and fatals at runtime on a namespace the
// installed major does not have.
$lock = json_decode(file_get_contents(PathHelper::getBasePath() . '/composer.lock'), true);
$locked_packages = array();
foreach ($lock['packages'] as $p) {
	$locked_packages[strtolower($p['name'])] = $p['version'];
}

$as_locked = array();
foreach ($locked_packages as $name => $version) {
	$as_locked[] = array('name' => $name, 'version' => $version);
}
file_put_contents($scratch . '/composer/installed.json', json_encode(array('packages' => $as_locked)));
$matching = new ComposerValidator($scratch . '/');
check($matching->validate() === true,
	'a vendor tree matching the lock passes',
	implode(' | ', $matching->getErrors()));

// Drift exactly one package, leaving every name present: one composer.json
// requires directly, since only those make validate() refuse the tree.
$root_require = json_decode(file_get_contents(PathHelper::getBasePath() . '/composer.json'), true)['require'];
$drift_target = NULL;
foreach (array_keys($root_require) as $name) {
	$name = strtolower($name);
	if ($name === 'php' || strpos($name, 'ext-') === 0 || strpos($name, 'lib-') === 0) {
		continue;
	}
	if (isset($locked_packages[$name])) {
		$drift_target = $name;
		break;
	}
}
check($drift_target !== NULL, 'a directly-required package was found to drift');

$drifted = array();
foreach ($locked_packages as $name => $version) {
	if ($name === $drift_target) {
		$version = 'v0.0.1-not-the-locked-version';
	}
	$drifted[] = array('name' => $name, 'version' => $version);
}
file_put_contents($scratch . '/composer/installed.json', json_encode(array('packages' => $drifted)));
$stale = new ComposerValidator($scratch . '/');
check($stale->validate() === false,
	'a vendor tree carrying a package at the wrong version fails validation');
$stale_errors = implode(' | ', $stale->getErrors());
check(strpos($stale_errors, 'Package version mismatch') !== false,
	'the failure is reported as a version mismatch (install-fixable)',
	$stale_errors);
check(strpos($stale_errors, 'Missing required packages') === false,
	'it is not misreported as a missing package',
	$stale_errors);
check(strpos($stale_errors, 'v0.0.1-not-the-locked-version') !== false,
	'the installed version is named so the drift is diagnosable',
	$stale_errors);

// ---------------------------------------------------------------------------
section('Every library of the lock is compared, not only those composer.json names');
// ---------------------------------------------------------------------------

$tree = harness_owned_scratch_dir('composer_validator') . '/vendor';
$unnamed = null;
foreach ($lock['packages'] as $p) {
	if (!isset($root_require[$p['name']]) && preg_match('/^v\d/', $p['version'])) { $unnamed = $p['name']; break; }
}
check($unnamed !== null, 'a library composer.json does not name was found to change', (string)$unnamed);

/** A vendor tree as the lock has it, folders and all, with $unnamed's entry changed by $change (null: left out). */
$build = function (?callable $change = null) use ($tree, $lock, $unnamed): ComposerValidator {
	harness_remove_tree($tree);
	mkdir($tree . '/composer', 0755, true);
	file_put_contents($tree . '/autoload.php', "<?php\n");
	$installed = array();
	foreach ($lock['packages'] as $p) {
		$entry = array('name' => $p['name'], 'version' => $p['version'], 'dist' => $p['dist'], 'install-path' => '../' . $p['name']);
		mkdir($tree . '/' . $p['name'], 0755, true);
		file_put_contents($tree . '/' . $p['name'] . '/code.php', "<?php\n");
		if ($change !== null && $p['name'] === $unnamed) { $entry = $change($entry); }
		if ($entry !== null) { $installed[] = $entry; }
	}
	file_put_contents($tree . '/composer/installed.json', json_encode(array('packages' => $installed)));
	return new ComposerValidator($tree . '/');
};
$older = function (array $e): array { $e['version'] = 'v0.0.1'; return $e; };
$says = function (ComposerValidator $v) use ($unnamed): string {
	$behind = $v->behindTheList();
	return count($behind) . ' ' . ($behind[strtolower($unnamed)] ?? '');
};

check($build()->behindTheList() === array(), 'a tree as the lock has it lacks nothing');
$v = $build($older);
check(strpos($says($v), "1 $unnamed is at v0.0.1, not v") === 0, 'another version is named, with both versions', $says($v));
check($v->validate() === true && strpos(implode(' ', $v->getWarnings()), "$unnamed is at v0.0.1") !== false,
	'the tree still validates, with a warning that names it', implode(' | ', $v->getWarnings()));
$v = $build(function (array $e): ?array { return null; });
check($says($v) === "1 $unnamed is not installed", 'a missing library is named', $says($v));
$v = $build(function (array $e): array { $e['dist']['reference'] = str_repeat('0', 40); return $e; });
check(strpos($says($v), '(000000000000), not ') !== false, 'the same version built from other code is named', $says($v));
$v = $build(function (array $e): array { $e['version'] = substr($e['version'], 1); return $e; });
check($v->behindTheList() === array(), 'a version written without its v is the same version', $says($v));
$v = $build();
unlink($tree . '/' . $unnamed . '/code.php');
check($says($v) === "1 the folder of $unnamed is missing or empty", 'a library whose folder holds nothing is named', $says($v));
rmdir($tree . '/' . $unnamed);
check($says($v) === "1 the folder of $unnamed is missing or empty", 'and so is one without its folder', $says($v));
$v = $build();
unlink($tree . '/' . $drift_target . '/code.php');
check($v->validate() === false && strpos(implode(' ', $v->getErrors()), 'Missing required packages: ' . $drift_target) !== false,
	'a library composer.json names, with nothing in its folder, is missing', implode(' | ', $v->getErrors()));

file_put_contents(dirname($tree) . '/dev.lock', json_encode(array('packages' => $lock['packages'],
	'packages-dev' => array(array('name' => 'harness/dev-only', 'version' => '1.0.0')))));
$v = $build();
$v->usePruneSeamsForTest(array('lock' => dirname($tree) . '/dev.lock'));
check($v->behindTheList() === array(), 'a development package is not missed', $says($v));

// ---------------------------------------------------------------------------
section('The install such a difference starts');
// ---------------------------------------------------------------------------

// A composer of this test's own, first in PATH: it notes that it ran, then does what the case says.
$bin = dirname($tree) . '/bin';
mkdir($bin, 0755, true);
file_put_contents($bin . '/composer', "#!/bin/sh\necho ran >> " . escapeshellarg($bin . '/log') . "\n. " . escapeshellarg($bin . '/case') . "\n");
chmod($bin . '/composer', 0755);
$old_path = (string)getenv('PATH');
putenv('PATH=' . $bin . ':' . $old_path);
harness_defer(function () use ($old_path) { putenv('PATH=' . $old_path); });
$install = function (ComposerValidator $v, string $case) use ($bin): array {
	file_put_contents($bin . '/log', '');
	file_put_contents($bin . '/case', $case . "\n");
	$ok = $v->installIfNeeded();
	return array($ok, substr_count((string)file_get_contents($bin . '/log'), 'ran'), implode(' | ', array_merge($v->getErrors(), $v->getWarnings())));
};

$v = $build();
list($ok, $runs) = $install($v, 'exit 0');
check($ok === true && $runs === 0, 'composer is not started when nothing differs', (string)$runs);

$build();
copy($tree . '/composer/installed.json', $bin . '/right.json');
list($ok, $runs, $said) = $install($build($older), 'cp ' . escapeshellarg($bin . '/right.json') . ' ' . escapeshellarg($tree . '/composer/installed.json'));
check($ok === true && $runs === 1 && strpos($said, $unnamed) === false, 'it is started once for an older library, and then nothing is said', $runs . ' ' . $said);

list($ok, $runs, $said) = $install($build($older), 'echo "  no network here"; echo "install [--prefer-source]"; exit 1');
check($ok === true && $runs === 1 && strpos($said, $unnamed) !== false && strpos($said, 'again: no network here') !== false
		&& strpos($said, 'prefer-source') === false,
	'an install that failed and changed nothing: the site goes on, with a warning that says why', $said);

// Killed while it unpacks, composer leaves the library's folder there with nothing in it.
$folder = escapeshellarg($tree . '/' . $unnamed);
$empties = 'rm -f ' . $folder . '/code.php';
list($ok, $runs, $said) = $install($build($older), $empties . '; kill -9 $$');
check($ok === false && $runs === 2 && strpos($said, 'Composer install failed') !== false,
	'one killed after it emptied a library is run once more, and is a failure when that breaks off too', $runs . ' ' . $said);
// The second run brings it, as composer does only for a folder that is not there.
list($ok, $runs, $said) = $install($build($older), 'if [ "$(grep -c ran ' . escapeshellarg($bin . '/log') . ')" = 1 ]; then ' . $empties . '; kill -9 $$; fi; '
	. 'test ! -e ' . $folder . ' || exit 1; mkdir ' . $folder . '; echo x > ' . $folder . '/code.php; cp ' . escapeshellarg($bin . '/right.json') . ' ' . escapeshellarg($tree . '/composer/installed.json'));
check($ok === true && $runs === 2 && strpos($said, $unnamed) === false, 'a second run that brings it mends the site', $runs . ' ' . $said);
$v = $build();
unlink($tree . '/' . $unnamed . '/code.php');
list($ok, $runs, $said) = $install($v, 'test ! -e ' . $folder . ' || exit 1; mkdir ' . $folder . '; echo x > ' . $folder . '/code.php');
check($ok === true && $runs === 1 && $v->behindTheList() === array(), 'an empty folder listed as right is filled: composer is not shown it', $runs . ' ' . $said);

list($ok) = $install($build($older), ': > ' . escapeshellarg($tree . '/autoload.php') . '; exit 1');
check($ok === false, 'so is one that left another autoloader');

$v = $build();
$entries = json_decode((string)file_get_contents($tree . '/composer/installed.json'), true);
foreach ($entries['packages'] as &$e) {
	if (strtolower($e['name']) === $drift_target) { $e['version'] = '0.0.1'; }
}
unset($e);
file_put_contents($tree . '/composer/installed.json', json_encode($entries));
list($ok, $runs) = $install($v, 'exit 1');
check($ok === false && $runs === 1, 'a library composer.json names must be right: a failed install is a failure');

harness_finish();
