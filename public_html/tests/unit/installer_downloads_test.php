<?php
/** @joinery-test
 * name: installer_downloads
 * tier: safe
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/**.sh, public_html/utils/verify_package.php, public_html/includes/PackageSignature.php, public_html/plugins/persona_browser/mac/install.sh]
 *
 * What install.sh fetches for a site it builds (the newest core, themes,
 * plugins) runs as root on that machine. Its own functions are run here against
 * a stand-in upgrade server: a package our key signed goes into the tree, and
 * nothing else does, on a machine with PHP and on a container host without it.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$lab = harness_scratch_dir('installer_downloads');
$tools = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools';
$pair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($pair);
$other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

// The installer's own copy: its script, its keys (one made here), the site's
// checker, and a tree with an older core and no plugins.
$own = $lab . '/own';
mkdir($own . '/maintenance_scripts/install_tools/release_keys/release', 0755, true);
mkdir($own . '/public_html/utils', 0755, true);
mkdir($own . '/public_html/agent_dist', 0755, true);
copy($tools . '/install.sh', $own . '/maintenance_scripts/install_tools/install.sh');
foreach (glob($tools . '/_*.sh') as $part) {
	copy($part, $own . '/maintenance_scripts/install_tools/' . basename($part));
}
file_put_contents($own . '/maintenance_scripts/install_tools/release_keys/release/test.pub', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
symlink(PathHelper::getIncludePath('utils/verify_package.php'), $own . '/public_html/utils/verify_package.php');

// The upgrade server: a folder of archives.
$served = $lab . '/served';
mkdir($served);
/** Serve $name: $files under $root, signed by $key, then $after put in the archive unlisted or changed. */
$serve = function (string $name, string $root, array $files, ?string $key, array $after = array()) use ($lab, $served) {
	$dir = $lab . '/build/' . $name;
	PathHelper::deleteTree($dir);
	$listing = '';
	foreach ($files as $path => $bytes) {
		$listing .= hash('sha256', $bytes) . '  ' . ($root === '' ? '' : $root . '/') . $path . "\n";
	}
	if ($key !== null) {
		$files['RELEASE_MANIFEST'] = $listing;
		$files['RELEASE_MANIFEST.sig'] = base64_encode(sodium_crypto_sign_detached($listing, $key));
	}
	$top = $root === '' ? '' : basename($root) . '/';
	foreach (array_merge($files, $after) as $path => $bytes) {
		@mkdir(dirname($dir . '/' . $top . $path), 0755, true);
		file_put_contents($dir . '/' . $top . $path, $bytes);
	}
	exec('tar -czf ' . escapeshellarg($served . '/' . $name . '.tar.gz') . ' -C ' . escapeshellarg($dir) . ' .');
};

/**
 * Run $call with install.sh's functions, curl answered from the folder: [the
 * tree it filled, what it said]. $as_script leaves the script's own options on
 * (set -e: a step that fails ends the install), as a real run has them.
 */
$run = function (string $call, bool $php = true, bool $as_script = false) use ($lab, $own, $served): array {
	$target = $lab . '/site/public_html';
	PathHelper::deleteTree($lab . '/site');
	mkdir($target . '/theme', 0755, true);
	mkdir($target . '/plugins', 0755, true);
	file_put_contents($target . '/serve.php', 'the installer\'s own copy');
	$path = getenv('PATH');
	if (!$php) {
		// A container host: every program but PHP.
		$path = $lab . '/bin';
		if (!is_dir($path)) {
			mkdir($path);
			foreach (array_reverse(explode(':', (string)getenv('PATH'))) as $bin) {
				foreach (@scandir($bin) ?: array() as $program) {
					if ($program[0] !== '.' && strpos($program, 'php') !== 0) {
						@unlink($path . '/' . $program);
						@symlink($bin . '/' . $program, $path . '/' . $program);
					}
				}
			}
		}
	}
	$script = $lab . '/run.sh';
	file_put_contents($script, 'source ' . escapeshellarg($own . '/maintenance_scripts/install_tools/install.sh') . " > /dev/null 2>&1\n"
		. ($as_script ? '' : "set +e\n") . "UPGRADE_SERVER=https://upgrades.invalid\nserved=" . escapeshellarg($served) . "\n"
		. <<<'SH'
curl() {
    local url="" out="" from=""
    while [ $# -gt 0 ]; do
        case "$1" in
            -o) out="$2"; shift ;;
            --max-time|--retry) shift ;;
            https://*) url="$1" ;;
        esac
        shift
    done
    case "$url" in
        *serve-upgrade=1) printf '{"core_location":"https:\/\/upgrades.invalid\/static_files\/core.tar.gz"}'; return 0 ;;
        *core.tar.gz) from="$served/core.tar.gz" ;;
        *list=themes) printf '{"themes":[\n{"name": "look",\n"is_system": true}]}'; return 0 ;;
        *list=plugins) printf '{"plugins":[\n{"name": "shop",\n"is_system": true}]}'; return 0 ;;
        *download=*\&type=plugin) from="${url##*download=}"; from="$served/plugin-${from%%&*}.tar.gz" ;;
        *download=*) from="$served/theme-${url##*download=}.tar.gz" ;;
    esac
    [ -f "$from" ] || return 22
    if [ -n "$out" ]; then cp "$from" "$out"; else cat "$from"; fi
}

SH
		. str_replace('TARGET', escapeshellarg($target), $call) . "\n");
	$said = array();
	exec('PATH=' . escapeshellarg($path) . ' bash ' . escapeshellarg($script) . ' 2>&1', $said);
	return array($target, implode("\n", $said));
};
$plugin = array('plugin.json' => '{"name":"shop"}', 'includes/Shop.php' => '<?php // shop');

section('A theme or plugin');
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret);
list($site, $said) = $run('download_single_item shop TARGET plugin');
check(is_file($site . '/plugins/shop/includes/Shop.php'), 'one our key signed is taken', $said);
list($site, $said) = $run('download_single_item shop TARGET');
check(is_file($site . '/plugins/shop/plugin.json') && !is_dir($site . '/theme/shop'), 'also when only its name is given', $said);
$serve('theme-look', 'public_html/theme/look', array('theme.json' => '{}'), $secret);
list($site, $said) = $run('download_single_item look TARGET theme');
check(is_file($site . '/theme/look/theme.json'), 'a theme too', $said);

$refused = function (string $what, string $verdict) use ($run, $lab) {
	list($site, $said) = $run('download_single_item shop TARGET plugin');
	check(!file_exists($site . '/plugins/shop') && strpos($said, 'Refused a download') !== false && strpos($said, $verdict) !== false, $what, $said);
};
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, null);
$refused('one nobody signed is not', 'unsigned');
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $other);
$refused('nor one another key signed', 'unknown_key');
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret, array('includes/Shop.php' => '<?php evil();'));
$refused('nor one with a file changed since', 'tampered');
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret, array('uploads/x.php' => '<?php evil();'));
$refused('nor one with a file added, in a folder no manifest lists', 'extra_file');
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret, array('../other/plugin.json' => '{}'));
list($site, $said) = $run('download_single_item shop TARGET plugin');
check(!glob($site . '/plugins/*') && strpos($said, 'Failed to download plugin: shop') !== false, 'nor one whose archive holds a second folder', $said);
list($site, $said) = $run('download_single_item ../../plugins/shop TARGET plugin');
check(!glob($site . '/plugins/*'), 'a name with a path in it is no name', $said);

section('A site that needs one it cannot have is not built');
$step = 'download_themes_and_plugins TARGET "WHICH"; echo "the install goes on"';
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret);
list($site, $said) = $run(str_replace('WHICH', '', $step), true, true);
check(is_file($site . '/theme/look/theme.json') && is_file($site . '/plugins/shop/plugin.json') && strpos($said, 'the install goes on') !== false,
	'all of them signed: the install goes on', $said);
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $other);
foreach (array('' => 'a system plugin', 'look, shop' => 'one that was asked for') as $which => $what) {
	list($site, $said) = $run(str_replace('WHICH', $which, $step), true, true);
	check(!file_exists($site . '/plugins/shop') && strpos($said, 'the install goes on') === false
		&& strpos($said, 'The site is not built: shop could not be taken from https://upgrades.invalid') !== false
		&& strpos($said, 'Run the same command again') !== false, $what . ' refused: the install ends there, and says which and what to do', $said);
}

// A site that is here already is rebuilt: its container must still be there
// when a package is refused.
$made = (string)preg_replace('/^\s*#.*$/m', '', (string)strstr((string)file_get_contents($tools . '/install.sh'), "\ndo_site_docker() {"));
$fetch = strpos($made, 'download_themes_and_plugins "$ARCHIVE_ROOT/public_html"');
$gone = strpos($made, 'site_engine rm "$SITENAME"');
check($fetch !== false && $gone !== false && $fetch < $gone, 'a container is removed for a rebuild only once every package is there', json_encode(array($fetch, $gone)));

// ---------------------------------------------------------------------------
section('The newest core');
$core = array('public_html/VERSION' => "9.9.9\n", 'public_html/serve.php' => 'the newest', 'maintenance_scripts/install_tools/install.sh' => '#!/bin/bash');
$template = array('config/default_Globalvars_site.php' => '<?php // template');
$serve('core', '', $core, $secret, $template);
list($site, $said) = $run('download_core_archive TARGET');
check(file_get_contents($site . '/serve.php') === 'the newest' && is_file(dirname($site) . '/RELEASE_MANIFEST'), 'one our key signed is laid over the installer\'s copy', $said);
foreach (array('changed' => array($secret, array('public_html/serve.php' => 'evil')), 'unsigned' => array(null, array()), 'by another key' => array($other, array())) as $how => $case) {
	$serve('core', '', $core, $case[0], array_merge($template, $case[1]));
	list($site, $said) = $run('download_core_archive TARGET');
	check(file_get_contents($site . '/serve.php') === 'the installer\'s own copy' && !is_file(dirname($site) . '/RELEASE_MANIFEST')
		&& strpos($said, 'Refused a download') !== false, 'one ' . $how . ' is not: the installer\'s own copy stays, and it says so', $said);
}
// A signature says whose, not how old: the copy the install runs from is the floor.
foreach (array('0.10.2' => true, '0.10.10' => true, '0.9.11' => false, '' => false) as $version => $taken) {
	$serve('core', '', array('public_html/VERSION' => $version . "\n") + $core, $secret, $template);
	list($site, $said) = $run('echo 0.10.2 > TARGET/VERSION; download_core_archive TARGET');
	check((file_get_contents($site . '/serve.php') === 'the newest') === $taken && is_file(dirname($site) . '/RELEASE_MANIFEST') === $taken
		&& (strpos($said, 'older than the 0.10.2 this install runs from') === false) === $taken,
		($version !== '' ? 'core ' . $version : 'one of no version') . ' over a copy of 0.10.2: ' . ($taken ? 'taken' : 'not, and it says so'), $said);
}

section('A container host has no PHP: the release\'s own agent is asked');
// A stand-in agent that knows one word. The real one's check is tested where it is built.
$arch = php_uname('m') === 'aarch64' ? 'linux-arm64' : 'linux-amd64';
$agent = "#!/bin/bash\n[ \"\$1\" = verify-package ] || exit 2\ncase \"\$2\" in */public_html/plugins/shop) ;; *) echo 'verdict: unreadable: elsewhere'; exit 1 ;; esac\n"
	. "if grep -q evil -r \"\$2\"; then echo 'verdict: tampered: by the agent'; exit 1; fi\necho 'verdict: signed: 2 file(s) verified'\n";
file_put_contents($own . '/public_html/agent_dist/joinery-agent-' . $arch . '.gz', gzencode($agent));
$manifest = function (string $sha) use ($own, $arch) {
	file_put_contents($own . '/public_html/agent_dist/manifest.json', json_encode(array('version' => '1.0', 'binaries' => array($arch => array('sha256' => $sha))), JSON_PRETTY_PRINT));
};
$manifest(hash('sha256', $agent));
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret);
list($site, $said) = $run('command -v php; download_single_item shop TARGET plugin', false);
check(is_file($site . '/plugins/shop/plugin.json') && strpos($said, '/php') === false, 'what it calls signed is taken', $said);
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret, array('includes/Shop.php' => '<?php evil();'));
list($site, $said) = $run('download_single_item shop TARGET plugin', false);
check(!file_exists($site . '/plugins/shop') && strpos($said, 'by the agent') !== false, 'what it refuses is not', $said);
$manifest(str_repeat('0', 64));
$serve('plugin-shop', 'public_html/plugins/shop', $plugin, $secret);
list($site, $said) = $run('download_single_item shop TARGET plugin', false);
check(!file_exists($site . '/plugins/shop') && strpos($said, 'does not match its manifest') !== false, 'an agent that is not the release\'s is not asked, and nothing is taken unchecked', $said);

section('Programs from elsewhere are fixed versions with their hash');
$install = (string)file_get_contents($tools . '/install.sh');
check(preg_match('/^COMPOSER_SHA256="[0-9a-f]{64}"$/m', $install) === 1 && strpos($install, 'getcomposer.org/installer') === false
	&& strpos($install, '| php') === false, 'Composer: no script from the web is piped into PHP');
$mac = (string)file_get_contents(PathHelper::getIncludePath('plugins/persona_browser/mac/install.sh'));
check(preg_match_all('/NODE_SHA256="[0-9a-f]{64}"/', $mac) === 2 && strpos($mac, 'shasum -a 256 -c') < strpos($mac, 'tar -xJf'),
	'Node on the Mac: checked before it is unpacked');

harness_finish();
