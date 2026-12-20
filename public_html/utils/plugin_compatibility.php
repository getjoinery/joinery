<?php
	/**
	 * The compatibility check's switch-off and put-back, run by an upgrade.
	 *
	 * utils/upgrade.php starts this as the web user from the live tree
	 * (DeploymentHelper::runCompatibilityTool()): it switches plugins off and
	 * on, which runs their own code, and root does not run that. It is the
	 * running release's tool and calls the running release's PluginManager;
	 * the incoming release hands it only the findings below.
	 *
	 * Usage (CLI only):
	 *   php utils/plugin_compatibility.php --off      findings on standard input
	 *   php utils/plugin_compatibility.php --back-on
	 *
	 * --off reads one JSON object:
	 *   {"format": 1, "release": "the release being applied",
	 *    "findings": {"plugin name": [{"target", "kind", "name", "where"}, ...]}}
	 * It runs on every upgrade, with no findings on most. It begins by putting
	 * back what an earlier run that was killed left switched off (every plugin
	 * but those in these findings), then switches off each plugin named, with
	 * the plugins that require it, or stores the items where it is already off.
	 * A format it does not know is refused and said; nothing is switched off.
	 *
	 * --back-on puts back what --off did for an upgrade that did not land.
	 *
	 * Output: a line per thing done, 'COMPAT_LINE: text'; a line per finding
	 * handled, 'COMPAT_DONE: plugin outcome'; and 'COMPAT_END' as the last
	 * line of a run that reached its end. Exit code 0 on reaching it.
	 *
	 * @version 1.0.0
	 */
	if (php_sapi_name() !== 'cli') {
		http_response_code(403);
		echo 'CLI only.';
		exit(1);
	}

	require_once(__DIR__ . '/../includes/PathHelper.php');
	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
	require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/PluginManager.php'));

	$mode = (string)($argv[1] ?? '');
	if (!in_array($mode, array('--off', '--back-on'), true)) {
		fwrite(STDERR, "Usage: php utils/plugin_compatibility.php --off|--back-on\n");
		exit(1);
	}

	$say = function (string $line) {
		echo 'COMPAT_LINE: ' . trim(preg_replace('/\s+/', ' ', $line)) . "\n";
		flush();
	};

	$plugin_manager = PluginManager::getInstance();

	if ($mode === '--back-on') {
		foreach ($plugin_manager->backOnAfterFailedUpgrade() as $line) {
			$say($line);
		}
		echo "COMPAT_END\n";
		exit(0);
	}

	// --off
	$plugin_manager->applyUpgradeFindings(
		json_decode((string)stream_get_contents(STDIN), true),
		$say,
		function ($name, $outcome) {
			echo 'COMPAT_DONE: ' . $name . ' ' . preg_replace('/[^a-z_]/', '', (string)$outcome) . "\n";
			flush();
		}
	);

	echo "COMPAT_END\n";
	exit(0);
