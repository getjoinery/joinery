<?php
/**
 * verify_package.php — is this directory a package we built?
 *
 * A thin CLI over PackageSignature for the host converger
 * (maintenance_scripts/install_tools/_plugin_installers_start.sh), which runs
 * a plugin's declared host_installer as root on every converge and must not
 * run one out of a directory nobody we know built (specs/package_signing.md
 * WP5). A shell script cannot read an Ed25519 signature; this can.
 *
 *   php utils/verify_package.php <dir> [--fresh] [--as-released] [--keys=<file>]
 *   php utils/verify_package.php --tree <site root> [--tsv] [--keys=<file>]
 *
 * Prints one line, `verdict: <name>: <why>`, and exits 0 for `signed` and 1
 * for anything else. --fresh is for an archive just unpacked: a file on a path
 * no manifest lists (uploads, cache) is refused, where a live tree may hold
 * one. --as-released asks one thing more of a signed package in a site's
 * plugins/ or theme/ folder: is it the very copy the site's own release holds
 * (ReleaseProvenance::notInRelease())? An earlier copy is signed too, with
 * whatever was wrong in it; such a one prints `release: <why>` and exits 1.
 * Root starts a plugin's file only on a yes, so it takes no file beside the
 * signed ones either, as --fresh. --keys names a key file other than the node's own
 * config/release_verify_keys: install.sh hands it the keys it carries, before
 * there is a site, and the gate a throwaway key. Reads nothing but the
 * directory and the key file.
 *
 * On a node that requires the release log (config/release_log_required),
 * `signed` also needs the package's release statement in the public log;
 * anything less is `unlogged`, and the host installer does not run. Keys the
 * statement's key chain proves are appended to the node's key files when
 * this runs as root, the converger being one of the root callers B9 names.
 *
 * The publishing-box exemption (a box that holds config/agent_signing_key
 * trusts its own tree) is the converger's decision, not this tool's: this
 * answers the question about bytes and nothing else.
 *
 * @version 1.8 - --as-released: a signed copy that is not the one the site's release holds is a no
 * @version 1.7 - --fresh, for what install.sh fetches
 * @version 1.6 - --tree judges a sandboxed plugin as any plugin
 * @version 1.5 - --tree, run by root against the node's own keys, writes the trusted set the live core's verdict
 *                leaves (specs/release_key_rotation.md F15)
 * @version 1.4 - --tree names each sandboxed plugin it passes over (`sandboxed plugin:`, TSV `sandboxed\tplugin`)
 * @version 1.3 - --tree: every package in a site root, core included (specs/host_restrictions.md D5, D8)
 * @version 1.2 - keys a package proves that cannot be recorded exit 1, so the host installer waits for the next converge
 * @version 1.1 - the release log: `unlogged`, and proven keys persisted by root
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	echo "CLI only\n";
	exit(2);
}

require_once(__DIR__ . '/../includes/PathHelper.php');

$dir = '';
$keys_file = null;
$fresh = false;
$as_released = false;
$tree = false;
$tsv = false;
foreach (array_slice($argv, 1) as $arg) {
	if (strpos($arg, '--keys=') === 0) {
		$keys_file = substr($arg, strlen('--keys='));
	} elseif ($arg === '--fresh') {
		$fresh = true;
	} elseif ($arg === '--as-released') {
		$as_released = true;
	} elseif ($arg === '--tree') {
		$tree = true;
	} elseif ($arg === '--tsv') {
		$tsv = true;
	} elseif ($arg !== '' && $arg[0] !== '-') {
		$dir = $arg;
	}
}
if ($dir === '') {
	fwrite(STDERR, "Usage: verify_package.php <dir> [--fresh] [--as-released] [--keys=<file>]\n"
		. "       verify_package.php --tree <site root> [--tsv] [--keys=<file>]\n");
	exit(2);
}

if ($tree) {
	// Every package in a site root (PackageSignature::verifyTree()): one
	// `fail: <what>: <verdict line>` per failure, one `style theme: <name>`
	// per unsigned style theme, `tree: ok` when nothing failed.
	// --tsv prints each failure as `fail<TAB>kind<TAB>name<TAB>verdict<TAB>file`
	// instead, for config/code_check (site_housekeeping.sh), which the host
	// report reads. Run by root against the node's own keys, it writes the
	// trusted set the live core's verdict leaves, where an installer that
	// put the code in place did not (specs/release_key_rotation.md F15);
	// nothing else, and what it writes goes to stderr, out of the report.
	$style = array();
	$passed_over = array();
	$core_verdict = null;
	$failures = PackageSignature::verifyTree($dir, $keys_file, $style, $passed_over, $core_verdict);
	if ($core_verdict !== null && $core_verdict->signed() && $core_verdict->keys_proven && $keys_file === null
			&& method_exists('PackageSignature', 'trustOf') && PackageSignature::trustOf($core_verdict->keys_proven)
			&& function_exists('posix_geteuid') && posix_geteuid() === 0) {
		try {
			foreach (PackageSignature::persistProvenKeys(PackageSignature::trustOf($core_verdict->keys_proven)) as $line) {
				fwrite(STDERR, 'release keys the live core sets: ' . $line . "\n");
			}
		} catch (Throwable $e) {
			fwrite(STDERR, 'release keys the live core sets could not be recorded: ' . $e->getMessage() . "\n");
		}
	}
	foreach ($style as $name) {
		echo ($tsv ? "style\ttheme\t" . $name : 'style theme: ' . $name . ' (unsigned; nothing in it runs)') . "\n";
	}
	foreach ($failures as $f) {
		if ($tsv) {
			$clean = function ($v) { return str_replace(array("\t", "\n", "\r"), ' ', (string)$v); };
			echo implode("\t", array('fail', $f['kind'], $clean($f['name']), $f['verdict']->verdict,
				$clean($f['verdict']->file ?? ''))) . "\n";
		} else {
			echo 'fail: ' . $f['what'] . ': ' . $f['verdict']->line() . "\n";
		}
	}
	if (!$failures) {
		echo "tree: ok\n";
	}
	exit($failures ? 1 : 0);
}

// What root starts a file of is asked as an archive just unpacked is: with no
// file beside the signed ones, for the class loader would load it too.
$verdict = PackageSignature::verify($dir, $keys_file, array('fresh' => $fresh || $as_released));
echo 'verdict: ' . $verdict->line() . "\n";
if ($verdict->signed() && $as_released) {
	// The core is the one the package stands in, so the two cannot be of
	// different sites. Before the keys: an earlier copy records none.
	$type = array_search('public_html/' . basename(dirname($dir)), PackageSignature::TREE_PACKAGE_DIRS, true);
	$why = $type === false ? 'it is in no plugins or theme folder of a site' : ReleaseProvenance::notInRelease($dir, $type, dirname($dir, 2));
	if ($why !== '') {
		echo 'release: ' . $why . "\n";
		exit(1);
	}
}
if ($verdict->signed() && $verdict->keys_proven && $keys_file === null
		&& function_exists('posix_geteuid') && posix_geteuid() === 0) {
	try {
		foreach (PackageSignature::persistProvenKeys($verdict->keys_proven) as $line) {
			echo 'key proven by the release log chain: ' . $line . "\n";
		}
	} catch (Throwable $e) {
		// The keys first, or nothing: the converger runs the host installer
		// only on exit 0, so this tick skips it and the next tries again.
		echo 'keys not recorded: ' . $e->getMessage() . "\n";
		exit(1);
	}
}
exit($verdict->signed() ? 0 : 1);
