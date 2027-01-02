<?php
/**
 * restored_packages.php - a restore's questions about the plugins and themes
 * in a backup (RestoredPackages). Run by restore_chain.sh and
 * restore_project.sh through _restore_guard.sh.
 *
 *   --judge DIR             root. DIR is the backup's public_html, unpacked.
 *                           One line a package: keep|out<TAB>plugin|theme<TAB>name,
 *                           and note<TAB>text. Reads only.
 *   --step-out TYPE:NAME... root, after the database is loaded. The server's
 *                           copies that make way for a fork in the backup.
 *                           One line each. Exit 1 when one stayed.
 *   --hold                  the web user, after that: no upgrade fetches
 *                           Joinery's copy of a fork that waits
 *   --say                   the web user, last: what waits for an answer, and
 *                           what is in the data and has no files here. Exit 1
 *                           when a plugin is on that has none: the site is not
 *                           brought up.
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	exit("CLI only\n");
}
require_once(__DIR__ . '/../includes/PathHelper.php');

$do = $argv[1] ?? '';
$rest = array_slice($argv, 2);

/**
 * Whether the backup's copy of a package could be put back here at all. No,
 * when the database does not answer: whether this site passes releases on is
 * in it (AbstractExtensionManager::forkRefusal()). Asked of the database this
 * server had, and again of the restored one.
 */
function restored_packages_may(): callable {
	try {
		$answers = DbConnector::get_instance()->get_db_link()->query('SELECT 1 FROM stg_settings LIMIT 1') !== false;
	} catch (Throwable $e) {
		$answers = false;
	}
	$may = $answers && !HostRestrictions::has('unsigned_packages') && !PackageSignature::publisherBox();
	return function (string $type, string $name) use ($may): bool {
		$manager = $type === 'theme' ? new ThemeManager() : new PluginManager();
		return $may && $manager->forkRefusal($name) === '';
	};
}

if ($do === '--judge' && count($rest) === 1 && is_dir($rest[0])) {
	// The tree releases are made from is its own release: no package in it is a fork.
	if (PackageSignature::publisherBox() || DeploymentHelper::isOriginNode()) {
		exit(0);
	}
	$found = RestoredPackages::judge($rest[0], PathHelper::getSiteRoot() . '/public_html', restored_packages_may());
	foreach ($found['packages'] as $p) {
		echo $p['do'] . "\t" . $p['type'] . "\t" . $p['name'] . "\n";
	}
	foreach ($found['notes'] as $note) {
		echo "note\t" . $note . "\n";
	}
	exit(0);
}

if ($do === '--step-out') {
	$stayed = 0;
	$may = restored_packages_may();
	foreach ($rest as $one) {
		list($type, $name) = array_pad(explode(':', $one, 2), 2, '');
		if ($may($type, $name) && RestoredPackages::stepOut($type, $name)) {
			echo "Joinery's copy of $type $name steps out: the backup holds a local fork of it\n";
		} else {
			$stayed = 1;
			echo "Joinery's copy of $type $name stays and goes on running\n";
		}
	}
	ClassAutoloader::flush();
	exit($stayed);
}

if ($do === '--hold') {
	RestoredPackages::holdUpdates();
	exit(0);
}

if ($do === '--say') {
	$waiting = array();
	$bare = 0;
	RestoredPackages::dropSpares();
	foreach (RestoredPackages::waiting() as $w) {
		$waiting[$w['type'] . ' ' . $w['name']] = true;
		echo 'WAITING: ' . $w['type'] . ' ' . $w['name'] . ($w['version'] !== '' ? ' ' . $w['version'] : '') . ' from the backup is kept'
			. ($w['here'] ? '; the copy on this server goes on running' : ($w['type'] === 'theme' ? ' and is on no page until you answer' : ' and is off until you answer'))
			. '. Answer on the ' . ($w['type'] === 'theme' ? 'Themes' : 'Plugins') . " page.\n";
	}
	foreach (new MultiPlugin(array()) as $plugin) {
		$name = (string)$plugin->get('plg_name');
		if (is_dir(PathHelper::getAbsolutePath('plugins/' . $name))) {
			continue;
		}
		if ($plugin->is_active()) {
			$bare = 1;
			echo "NOT FINISHED: plugin $name is on and its files are not on this server\n";
		} elseif ($plugin->files_missing_since() !== '' && !isset($waiting["plugin $name"])) {
			echo "MISSING: plugin $name is in the data and its files are not on this server\n";
		}
	}
	$theme = (string)Globalvars::get_instance()->get_setting('theme_template', true, true);
	if ($theme !== '' && $theme !== 'plugin' && !isset($waiting["theme $theme"]) && !is_dir(PathHelper::getAbsolutePath('theme/' . $theme))) {
		echo "MISSING: theme $theme is the site's theme and its files are not on this server\n";
	}
	exit($bare);
}

fwrite(STDERR, "Usage: restored_packages.php --judge DIR | --step-out TYPE:NAME... | --hold | --say\n");
exit(2);
