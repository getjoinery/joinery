<?php
	/**
	 * Theme + plugin sync runner — exec'd by utils/upgrade.php after deployment.
	 *
	 * Runs in its OWN process for the same reason update_database.php does:
	 * the upgrade process pre-loads model classes from the PRE-swap tree
	 * (SessionControl → cart → data classes). When a class file moves between
	 * core and a plugin across versions, the in-process sync would load the
	 * same class from its new path and fatal with "Cannot declare class".
	 * A clean process sees only the post-swap file layout.
	 *
	 * Usage (CLI only):
	 *   php utils/sync_extensions.php [--themes=a,b,c] [--plugins=x,y,z]
	 *
	 * --themes / --plugins carry the source's published-archive manifest names
	 * for stale reconciliation (see specs/upgrade_pipeline_rename_gap.md);
	 * omit them to sync without stale marking.
	 *
	 * Output: human-readable progress lines, then a final line of JSON:
	 *   SYNC_RESULT: {"themes": {...}, "plugins": {...}}
	 * Exit code 0 on success, 1 on failure.
	 *
	 * @version 1.3.0 - plugins.migrations_run: each plugin migration run, and each errored install retried, with its outcome
	 * @version 1.2.0 - an errored plugin whose install was retried is named in plugins.migration_messages
	 * @version 1.1.0 - plugins.versions: each plugin the sync added or updated, with the version it
	 *                  had before and has after, for the structured apply result
	 *                  (specs/agent_recipes_and_vocabulary.md).
	 * @version 1.0.0
	 */
	set_time_limit(1800);

	if (php_sapi_name() !== 'cli') {
		http_response_code(403);
		echo 'CLI only.';
		exit(1);
	}

	require_once(__DIR__ . '/../includes/PathHelper.php');
	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
	require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/ThemeManager.php'));
	require_once(PathHelper::getIncludePath('includes/PluginManager.php'));

	$options = getopt('', ['themes::', 'plugins::']);
	$parse_list = function ($value) {
		if (!is_string($value) || trim($value) === '') {
			return null;
		}
		return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
	};
	$theme_manifest = $parse_list($options['themes'] ?? null);
	$plugin_manifest = $parse_list($options['plugins'] ?? null);

	// Each plugin's version as the registry records it, by name.
	$plugin_versions = function () {
		$out = [];
		foreach (new MultiPlugin([]) as $p) {
			$meta = json_decode((string)$p->get('plg_metadata'), true);
			$out[(string)$p->get('plg_name')] = is_array($meta) ? (string)($meta['version'] ?? '') : '';
		}
		return $out;
	};

	try {
		$versions_before = $plugin_versions();
		$theme_manager = ThemeManager::getInstance();
		$theme_result = $theme_manager->sync(
			($theme_manifest !== null ? ['source_manifest' => $theme_manifest] : []) + ['judge_found' => true]
		);

		$plugin_manager = PluginManager::getInstance();
		$plugin_result = $plugin_manager->sync(
			($plugin_manifest !== null ? ['source_manifest' => $plugin_manifest] : []) + ['judge_found' => true]
		);

		$versions_after = $plugin_versions();
		$changed = [];
		foreach (array_merge($plugin_result['added'] ?? [], $plugin_result['updated'] ?? []) as $name) {
			$name = (string)$name;
			$changed[] = ['name' => $name, 'before' => $versions_before[$name] ?? '', 'after' => $versions_after[$name] ?? ''];
		}

		echo 'SYNC_RESULT: ' . json_encode([
			'themes' => [
				'added' => count($theme_result['added'] ?? []),
				'updated' => count($theme_result['updated'] ?? []),
				'stale_marked' => (int)($theme_result['stale_marked'] ?? 0),
			],
			'plugins' => [
				'added' => count($plugin_result['added'] ?? []),
				'updated' => count($plugin_result['updated'] ?? []),
				'stale_marked' => (int)($plugin_result['stale_marked'] ?? 0),
				'table_messages' => array_values($plugin_result['table_messages'] ?? []),
				'migration_messages' => array_merge(
					array_values($plugin_result['migration_messages'] ?? []),
					array_map(
						function ($name, $outcome) { return "$name: errored install retried - " . $outcome; },
						array_keys($plugin_result['retried_install'] ?? []),
						array_values($plugin_result['retried_install'] ?? [])
					)
				),
				'migrations_run' => array_merge(
					array_values($plugin_result['migrations_run'] ?? []),
					array_map(
						function ($name, $outcome) { return ['plugin' => $name, 'id' => 'install (retried)', 'outcome' => $outcome === 'installed' ? 'applied' : 'failed']; },
						array_keys($plugin_result['retried_install'] ?? []),
						array_values($plugin_result['retried_install'] ?? [])
					)
				),
				'versions' => $changed,
			],
		]) . "\n";
		exit(0);
	} catch (Throwable $e) {
		echo 'SYNC_ERROR: ' . $e->getMessage() . "\n";
		exit(1);
	}
?>
