<?php
/** @joinery-test
 * name: list_dependencies
 * tier: safe
 * env: any
 * needs: []
 * timeout: 60
 */

/**
 * utils/list_dependencies.php, the dependency resolver every root moment reads
 * (Docker build, container start, install.sh site, upgrade.php). Pinned:
 *
 *   - --apt emits one "primary|fallback" pair per line and nothing else
 *   - a PHP extension maps to its versioned package with the unversioned fallback
 *   - a declared system package (composer.json extra.joinery-system-packages,
 *     plugin requires.packages) rides the same list as "name|name"
 *   - libjpeg-turbo-progs is declared by core, so djpeg reaches every node
 *     (specs/image_decode_memory.md WP3)
 *   - --extensions lists extension names only; a system package is not one
 *   - a package name that is not a plain apt name is dropped, not emitted
 *
 * @version 1.4 - a plugin's package or extension is emitted only when host_apps.json approves it for that
 *   plugin, the kept copy of a replaced plugin is not read, and without host_apps.json no plugin name is
 *   emitted (specs/no_plugin_root.md B1)
 * @version 1.3 - software on RefusedDependencies' list (ImageMagick) is dropped with its reason, and a tree
 *   without the list resolves nothing
 * @version 1.2 - a name ending in a dash is dropped (reviewer1 B2)
 * @version 1.1 - an extension name that is not a plain apt name is dropped (specs/shell_command_audit.md U3)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$resolver = PathHelper::getBasePath() . '/utils/list_dependencies.php';
$php = 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

section('--apt is a list of primary|fallback pairs');
exec('php ' . escapeshellarg($resolver) . ' --apt 2>/dev/null', $apt, $rc);
check($rc === 0 && count($apt) > 0, 'the resolver runs with no site booted', 'rc ' . $rc . ', ' . count($apt) . ' lines');
$bad = array_filter($apt, function ($l) { return !preg_match('/^[a-z0-9][a-z0-9+.-]*\|[a-z0-9][a-z0-9+.-]*$/', $l); });
check(count($bad) === 0, 'every line is two plain apt names joined by |', implode(', ', $bad));
check(in_array($php . '-sqlite3|php-sqlite3', $apt, true), 'a PHP extension maps to the versioned package with the unversioned fallback');
check(in_array('libjpeg-turbo-progs|libjpeg-turbo-progs', $apt, true), 'libjpeg-turbo-progs is declared by core and rides the same list as name|name');

section('--extensions stays extensions');
exec('php ' . escapeshellarg($resolver) . ' --extensions 2>/dev/null', $exts, $rc2);
check($rc2 === 0 && in_array('sqlite3', $exts, true), 'sqlite3 is listed as an extension');
check(!in_array('libjpeg-turbo-progs', $exts, true), 'a system package is not listed as an extension');

section('the declaration sources are read');
$composer = json_decode((string)file_get_contents(PathHelper::getBasePath() . '/composer.json'), true);
check(in_array('libjpeg-turbo-progs', $composer['extra']['joinery-system-packages'] ?? array(), true),
	'composer.json extra.joinery-system-packages carries libjpeg-turbo-progs');
// A scratch tree with one plugin declaring a package, and one declaring junk.
$dir = harness_scratch_dir('list_dependencies');
@mkdir($dir . '/utils', 0777, true);
@mkdir($dir . '/plugins/goodplug', 0777, true);
@mkdir($dir . '/plugins/badplug', 0777, true);
copy($resolver, $dir . '/utils/list_dependencies.php');
@mkdir($dir . '/includes', 0777, true);
copy(dirname(dirname($resolver)) . '/includes/RefusedDependencies.php', $dir . '/includes/RefusedDependencies.php');
copy(dirname(dirname($resolver)) . '/includes/ApprovedDependencies.php', $dir . '/includes/ApprovedDependencies.php');
// What the scratch plugins may ask for (host_apps.json; specs/no_plugin_root.md B1).
// magickplug is approved for its ImageMagick names too: the refused list wins anyway.
$approved = array(
	'packages' => array(
		'jq' => array('for' => array('goodplug')),
		'tree' => array('for' => array('magickplug')),
		'imagemagick' => array('for' => array('magickplug')),
		'cowsay' => array('for' => array('someoneelse')),
	),
	'extensions' => array(
		'intl' => array('for' => array('badplug')),
		'bcmath' => array('for' => array('magickplug')),
		'imagick' => array('for' => array('magickplug')),
	),
);
file_put_contents($dir . '/host_apps.json', json_encode($approved));
// A name approved for another plugin, one approved for nobody, and the kept copy
// of a replaced plugin, which asks for the same approved name as goodplug.
@mkdir($dir . '/plugins/askplug', 0777, true);
file_put_contents($dir . '/plugins/askplug/plugin.json', json_encode(array('requires' => array(
	'packages' => array('cowsay', 'netcat-traditional'), 'extensions' => array('pear')))));
@mkdir($dir . '/plugins/goodplug.replaced.20261205010101', 0777, true);
file_put_contents($dir . '/plugins/goodplug.replaced.20261205010101/plugin.json', json_encode(array('requires' => array(
	'packages' => array('sl')))));
@mkdir($dir . '/plugins/magickplug', 0777, true);
// A plugin that asks for software the platform does not run (specs/imagemagick_package_removal.md WP1).
file_put_contents($dir . '/plugins/magickplug/plugin.json', json_encode(array('requires' => array(
	'extensions' => array('Imagick', 'gmagick', 'bcmath'),
	'packages' => array('imagemagick', 'imagemagick-7-common', 'libmagickwand-7.q16-10', 'graphicsmagick', 'tree'),
))));
file_put_contents($dir . '/composer.json', json_encode(array('require' => array('ext-gd' => '*'), 'extra' => array('joinery-system-packages' => array('Zip')))));
file_put_contents($dir . '/plugins/goodplug/plugin.json', json_encode(array('requires' => array('packages' => array('jq')))));
file_put_contents($dir . '/plugins/badplug/plugin.json', json_encode(array('requires' => array(
	'packages' => array('rm -rf /', 'curl;x', ''),
	// An extension name is half of an apt package name the installer runs as root;
	// one that is not a plain name is dropped here, not left for apt to read as an
	// option (specs/shell_command_audit.md U3).
	'extensions' => array('a|-oAPT::X=1', '-oDPkg::Pre-Invoke::=id', 'x y', 'apache2-', 'intl'),
))));
exec('php ' . escapeshellarg($dir . '/utils/list_dependencies.php') . ' --apt 2>/dev/null', $scratch, $rc3);
check($rc3 === 0 && in_array('jq|jq', $scratch, true), 'a plugin requires.packages entry is emitted', implode(', ', $scratch));
check(in_array('zip|zip', $scratch, true), 'a core entry is lowercased and emitted');
check(count(preg_grep('/rm|curl|;| /', $scratch)) === 0, 'a name that is not a plain apt name is dropped, never emitted', implode(', ', $scratch));
check(in_array($php . '-gd|php-gd', $scratch, true), 'extensions are unaffected');
check(in_array($php . '-intl|php-intl', $scratch, true), 'a plain extension name declared by a plugin is emitted');
check(count(preg_grep('/\||-o|\s/', array_map(function ($l) { return substr_count($l, '|') > 1 ? $l : preg_replace('/^[^|]*\|/', '', $l); }, $scratch))) === 0,
	'an extension name that is not a plain apt name is dropped, so no line can start apt on an option', implode(', ', $scratch));
check(count(preg_grep('/^-|\|-/', $scratch)) === 0, 'no emitted package name begins with a dash');
check(count(preg_grep('/-$|-\|/', $scratch)) === 0, 'and none ends in one: NAME- is a remove to apt-get (reviewer1 B2)', implode(', ', $scratch));

section('a plugin gets only what host_apps.json approves for it (B1)');
check(count(preg_grep('/^(cowsay|netcat-traditional|sl)\|/', $scratch)) === 0,
	'a package approved for another plugin, one approved for nobody, and one asked for by a replaced copy are not emitted', implode(', ', $scratch));
check(count(preg_grep('/-pear\|/', $scratch)) === 0, 'an extension approved for nobody is not emitted');
exec('php ' . escapeshellarg($dir . '/utils/list_dependencies.php') . ' --apt 2>&1 >/dev/null', $said_b1, $rc_b1);
$said_b1 = implode("\n", $said_b1);
check(strpos($said_b1, "askplug: not installed: system package 'cowsay' is approved only for someoneelse") !== false
	&& strpos($said_b1, "askplug: not installed: system package 'netcat-traditional' is not on the approved list") !== false,
	'each dropped name is said, with the plugin and the reason', substr($said_b1, 0, 400));
check(strpos($said_b1, 'replaced') === false && strpos($said_b1, "'sl'") === false, 'the replaced copy is not read at all');

section('software the platform does not run is refused, whoever declares it');
check(count(preg_grep('/magick/i', $scratch)) === 0, 'no ImageMagick or GraphicsMagick extension or package is emitted', implode(', ', preg_grep('/magick/i', $scratch)));
check(in_array($php . '-bcmath|php-bcmath', $scratch, true) && in_array('tree|tree', $scratch, true), 'what the same plugin declared beside them still is');
exec('php ' . escapeshellarg($dir . '/utils/list_dependencies.php') . ' --apt 2>&1 >/dev/null', $said, $rc4);
$said = implode("\n", $said);
check(strpos($said, 'refused extension imagick') !== false && strpos($said, 'refused package imagemagick') !== false && strpos($said, 'refused package libmagickwand-7.q16-10') !== false,
	'and each refusal is said, with the reason', substr($said, 0, 300));
exec('php ' . escapeshellarg($dir . '/utils/list_dependencies.php') . ' 2>/dev/null', $bare, $rc5);
check(!in_array('imagick', $bare, true) && in_array('bcmath', $bare, true), 'the plain extension list refuses it too');
@unlink($dir . '/host_apps.json');
exec('php ' . escapeshellarg($dir . '/utils/list_dependencies.php') . ' --apt 2>/dev/null', $nolist, $rc_nl);
check($rc_nl === 0 && in_array('zip|zip', $nolist, true) && !in_array('jq|jq', $nolist, true) && !in_array($php . '-intl|php-intl', $nolist, true),
	'without host_apps.json no plugin name is emitted, and core\'s own still are', implode(', ', $nolist));
@unlink($dir . '/includes/RefusedDependencies.php');
exec('php ' . escapeshellarg($dir . '/utils/list_dependencies.php') . ' --apt 2>/dev/null', $none, $rc6);
check($rc6 === 1 && count($none) === 0, 'a tree without the refused list resolves nothing, so the installer installs nothing', 'rc ' . $rc6);

require_once(PathHelper::getIncludePath('includes/RefusedDependencies.php'));
check(RefusedDependencies::extension('IMAGICK') !== null && RefusedDependencies::extension('gd') === null && RefusedDependencies::extension('intl') === null,
	'the list names imagick and leaves gd and intl alone');
check(RefusedDependencies::package('php8.5-imagick') !== null && RefusedDependencies::package('imagemagick-7-common') !== null
	&& RefusedDependencies::package('libjpeg-turbo-progs') === null && RefusedDependencies::package('imagemagickx') === null,
	'the package pattern takes ImageMagick\'s names and nothing that merely starts like one');
$pm_src = (string)file_get_contents(PathHelper::getIncludePath('includes/PluginManager.php'));
check(strpos($pm_src, 'ApprovedDependencies::extension(') !== false && strpos($pm_src, 'ApprovedDependencies::package(') !== false,
	'includes/PluginManager.php checks names against host_apps.json at activation');
// An extension PHP already has loaded (pdo, json, curl) installs nothing, so it
// needs no approval: the check sits inside the not-loaded branch.
$loaded_at = strpos($pm_src, 'if (!extension_loaded($ext)) {');
$ext_check_at = strpos($pm_src, 'ApprovedDependencies::extension(');
check($loaded_at !== false && $ext_check_at > $loaded_at && $ext_check_at - $loaded_at < 800,
	'an unapproved extension is refused only when it is not loaded');
check((bool)preg_match('/ApprovedDependencies::package\([^;]*;\s*if \(\$unapproved !== null\) \{\s*\$results\[\'warnings\'\]\[\]/', $pm_src),
	'an unapproved package is a warning, not a refusal: the platform installs neither');
check(ApprovedDependencies::package('server_manager', 'sshpass') === null && ApprovedDependencies::package('mailbox', 'sshpass') !== null
	&& ApprovedDependencies::extension('vault', 'sodium') === null && ApprovedDependencies::package('server_manager', 'jq') !== null,
	'the real host_apps.json approves sshpass for server_manager and sodium for vault, and nothing else for them');
foreach (array('includes/PluginManager.php', 'includes/ComponentBase.php') as $gate) {
	$src = (string)file_get_contents(PathHelper::getIncludePath($gate));
	check(strpos($src, 'RefusedDependencies::extension(') !== false && strpos($src, 'RefusedDependencies::package(') !== false,
		$gate . ' refuses them at activation');
}

harness_finish();
