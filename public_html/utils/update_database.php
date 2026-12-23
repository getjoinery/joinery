<?php
	set_time_limit(3600); // Allow script to run for up to 1 hour
	
	require_once(__DIR__ . '/../includes/PathHelper.php');

	// Determine if running from command line or web
	$is_cli = (php_sapi_name() === 'cli');

	// Permission check - require permission level 10 for web access
	if (!$is_cli) {
		require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
		$session = SessionControl::get_instance();

		// Check if user is logged in and has sufficient permissions
		if (!$session->is_logged_in()) {
			http_response_code(403);
			echo "<h1>403 Forbidden</h1>";
			echo "<p>Access denied. Please <a href='/login'>log in</a> to continue.</p>";
			exit;
		}

		// Check permission level
		if (!Access::decide(10, $session)) {
			http_response_code(403);
			echo "<h1>403 Forbidden</h1>";
			echo "<p>Access denied. Administrator permissions (level 10) required to run database updates.</p>";
			exit;
		}

		// A button on the Utilities page (POST), never a link: a link is a GET
		// any other site can make the browser follow.
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			http_response_code(405);
			echo "<h1>405 Method Not Allowed</h1>";
			echo "<p>Run database updates with the buttons on the <a href='/admin/admin_utilities'>Utilities</a> page.</p>";
			exit;
		}
	}

	// Migrations are now loaded automatically by the Migration class

	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
	require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/DatabaseUpdater.php'));
	require_once(PathHelper::getIncludePath('data/migrations_class.php'));

	// Clear the stat cache to ensure we see file changes
	clearstatcache();

	// From the Utilities page this is a web request, whose queries have time
	// limits; building an index on a large table outlasts them.
	DbConnector::lift_time_limits();

	$globalvars = Globalvars::get_instance();
	$session = SessionControl::get_instance();
	
	// Set defaults
	$verbose = false;
	$upgrade = false;
	$cleanup = false;
	
	// Check URL parameters or command line arguments
	if (isset($_REQUEST['verbose']) && $_REQUEST['verbose']) {
		$verbose = $_REQUEST['verbose'];
	} elseif (isset($argv) && in_array('--verbose', $argv)) {
		$verbose = true;
	}
	
	if (isset($_REQUEST['upgrade']) && $_REQUEST['upgrade']) {
		$upgrade = $_REQUEST['upgrade'];
	} elseif (isset($argv) && in_array('--upgrade', $argv)) {
		$upgrade = true;
	}
	
	if (isset($_REQUEST['cleanup']) && $_REQUEST['cleanup']) {
		$cleanup = $_REQUEST['cleanup'];
	} elseif (isset($argv) && in_array('--cleanup', $argv)) {
		$cleanup = true;
	}

	// --schema-ahead (CLI only): the additive half of the schema and nothing
	// else, run by upgrade.php from the staged tree before it goes live. It
	// needs no Composer packages, and the staged tree has none of its own.
	if ($is_cli && isset($argv) && in_array('--schema-ahead', $argv)) {
		exit(update_database_schema_ahead() ? 0 : 1);
	}

	// Validate Composer setup before proceeding
	echo "\n=== COMPOSER VALIDATION ===\n";
	require_once(PathHelper::getIncludePath('includes/ComposerValidator.php'));
	$composerValidator = new ComposerValidator();
	
	if (!$composerValidator->validate()) {
		echo $composerValidator->getFormattedOutput();
		echo "\n\033[31mERROR: Composer validation failed. Please fix the issues above before running database updates.\033[0m\n\n";
		exit(1);
	} else {
		echo $composerValidator->getFormattedOutput();
	}

	/*
	THIS WILL CHECK THE SPECS IN THE $fields and $field_specifications VARIABLES AND CREATE AND/OR UPDATE THE TABLES AS NEEDED
	
	SAFETY GUARANTEES:
	-IT WILL ONLY ADD COLUMNS BY DEFAULT. IT WILL NOT DELETE THEM.
	-PRIMARY KEY COLUMNS ARE PROTECTED - THEY CAN NEVER BE DROPPED EVEN IN CLEANUP MODE
	-IF THE DATA TYPES DO NOT MATCH YOU WILL GET A WARNING BUT IT WILL NOT FIX (unless --upgrade flag)
	-IF CHARACTER LENGTH DOES NOT MATCH YOU WILL GET A WARNING BUT IT WILL NOT FIX (unless --upgrade flag)
	
	CLEANUP MODE (--cleanup flag):
	-WILL DROP COLUMNS THAT DON'T EXIST IN SPECIFICATIONS
	-PRIMARY KEYS ARE STILL PROTECTED FROM DELETION
	-OTHER COLUMNS (INCLUDING THOSE WITH CONSTRAINTS) WILL BE DROPPED IF NOT IN SPECIFICATIONS
	*/

	/**
	 * What this run did, for the structured apply result
	 * (specs/agent_recipes_and_vocabulary.md, "The structured apply result"):
	 * each migration run with its outcome and rows affected, and each schema
	 * change as the updater worded it. Counts and names, never row data.
	 * Printed as one UPDATE_DATABASE_RESULT line when run with --upgrade.
	 */
	$GLOBALS['UPDATE_DATABASE_FACTS'] = ['migrations' => [], 'schema_changes' => []];
	function update_database_fact($kind, $value) {
		$max = ($kind === 'migrations') ? 200 : 300;
		if (count($GLOBALS['UPDATE_DATABASE_FACTS'][$kind]) < $max) {
			$GLOBALS['UPDATE_DATABASE_FACTS'][$kind][] = $value;
		}
	}
	// Migrations an auto-activation below ran belong in the result too.
	function update_database_activation_facts($plugin_manager) {
		foreach ($plugin_manager->lastActivationMigrations() as $m) {
			update_database_fact('migrations', ['version' => $m['plugin'] . '/' . $m['id'], 'outcome' => $m['outcome'], 'rows' => null]);
			echo "✓ Migration: " . htmlspecialchars($m['plugin'] . ': applied ' . $m['id']) . "<br>\n";
		}
	}
	function update_database_schema_facts($messages) {
		foreach ((array)$messages as $m) {
			$m = trim(strip_tags((string)$m));
			if ($m !== '') { update_database_fact('schema_changes', mb_substr($m, 0, 200)); }
		}
	}

	/**
	 * --schema-ahead: every missing table and column, core and active plugins,
	 * and nothing else.
	 *
	 * upgrade.php runs this from the STAGED tree a moment before that tree goes
	 * live, so the new release's tables and columns exist while the old code is
	 * still serving. The old code never asks for what it does not know about,
	 * and the new code's first request finds what it writes already there.
	 * Before it, the new code served for the seconds between the swap and the
	 * full run below with those columns missing, and every write that named one
	 * failed (getjoinery, 0.8.520 and 0.8.521: each agent check-in in that
	 * window, 'Undefined column mgn_agent_test_build').
	 *
	 * Additive only, plus widening a character column the new spec makes longer
	 * (DatabaseUpdater::widenCharacterColumn()), which old code cannot notice.
	 * Other type changes, keys, constraints, indexes, migrations and drops wait
	 * for the full run after the swap, as they always have. A lock
	 * it cannot have within a few seconds is given up rather than queued in
	 * front of the live site's requests; the full run then adds what this did
	 * not. Prints its changes and one UPDATE_DATABASE_RESULT line.
	 */
	function update_database_schema_ahead() {
		$GLOBALS['UPDATE_DATABASE_FACTS'] = ['migrations' => [], 'schema_changes' => []];
		$dblink = DbConnector::get_instance()->get_db_link();
		if (!$dblink->query("SELECT pg_try_advisory_lock(99999)")->fetchColumn()) {
			echo "update_database is already running in another process.\n";
			return false;
		}
		$dblink->exec("SET lock_timeout = '5s'");

		$ok = true;
		$updater = new DatabaseUpdater(false, false, false);
		$core = $updater->runCoreTablesOnly();
		foreach (($core['messages'] ?? []) as $m) {
			echo $m . "\n";
		}
		update_database_schema_facts($core['messages'] ?? []);
		foreach (($core['errors'] ?? []) as $e) {
			echo 'ERROR: ' . $e . "\n";
			$ok = false;
		}

		if ($ok) {
			try {
				require_once(PathHelper::getIncludePath('includes/PluginManager.php'));
				$plugin_tables = PluginManager::getInstance()->syncTables();
				$plugin_messages = array_map(function ($m) { return 'plugin: ' . $m; }, (array)$plugin_tables['messages']);
				foreach ($plugin_messages as $m) {
					echo $m . "\n";
				}
				update_database_schema_facts($plugin_messages);
				foreach ($plugin_tables['errors'] as $e) {
					echo 'ERROR: ' . $e . "\n";
					$ok = false;
				}
			} catch (Exception $e) {
				echo 'ERROR: plugin tables: ' . $e->getMessage() . "\n";
				$ok = false;
			}
		}

		echo "UPDATE_DATABASE_RESULT: " . json_encode($GLOBALS['UPDATE_DATABASE_FACTS']) . "\n";
		return $ok;
	}

	function update_database($verbose=false, $upgrade=false, $cleanup=false){

		// Acquire advisory lock to prevent concurrent runs
		$lock_dblink = DbConnector::get_instance()->get_db_link();
		$lock_result = $lock_dblink->query("SELECT pg_try_advisory_lock(99999)")->fetchColumn();
		if (!$lock_result) {
			echo "update_database is already running in another process. Exiting.\n";
			return false;
		}

		// Use DatabaseUpdater class for all table operations
		require_once(__DIR__ . '/../includes/DatabaseUpdater.php');
		$database_updater = new DatabaseUpdater($verbose, $upgrade, $cleanup);
		
		// Step 1: Run core table creation and basic column updates (excludes plugins)
		$table_result = $database_updater->runCoreTablesOnly();
		
		if (!$table_result['success']) {
			echo 'Table creation/update failed:<br>' . implode('<br>', $table_result['errors']) . "<br>\n";
			return false;
		}
		
		// Display table operation results (always show schema changes, not just in verbose mode).
		// Notes say what was left as it was; shown when verbose, never recorded as a change.
		if (!empty($table_result['messages'])) {
			echo implode('<br>', $table_result['messages']) . "<br>\n";
			update_database_schema_facts($table_result['messages']);
		}
		if ($verbose && !empty($table_result['notes'])) {
			echo implode('<br>', $table_result['notes']) . "<br>\n";
		}
		
		// Display warnings from column validation (always show warnings)
		if (!empty($table_result['warnings'])) {
			foreach ($table_result['warnings'] as $warning) {
				echo 'WARNING: ' . $warning . "<br>\n";
			}
		}
		
		// Display errors from column validation (always show errors)
		if (!empty($table_result['errors'])) {
			foreach ($table_result['errors'] as $error) {
				echo 'ERROR: ' . $error . "<br>\n";
			}
		}
		
		// Load core classes for hash calculation and constraint management
		$classes = LibraryFunctions::discover_model_classes(array(
			'require_tablename' => true,
			'require_field_specifications' => true,
			'include_plugins' => false,
			'verbose' => $verbose
		));
		
		// Build db structure hash from all field specifications
		$db_structure_contents = '';
		foreach ($classes as $class) {
			$db_structure_contents .= serialize($class::$field_specifications);
		}

		if($verbose){
			echo 'Finished loading classes<br>';
		}

		$db_structure_hash = md5($db_structure_contents);
		echo 'DB Hash: '. $db_structure_hash."<br>\n";
		
		$advanced_result = array();      // filled only by an upgrade or a cleanup
		$primary_key_result = array();
		// Step 2: Process advanced column operations (modifications only) if requested.
		// Column-drop cleanup is DEFERRED to run after the migrations step (Step 4.5)
		// so a not-yet-migrated column isn't dropped before its backfill migration.
		if ($upgrade || $cleanup) {
			$advanced_result = $database_updater->processAdvancedColumnOperations($classes, false);
			
			if (!$advanced_result['success']) {
				echo 'Advanced column operations failed:<br>' . implode('<br>', $advanced_result['errors']) . "<br>\n";
			}
			
			// Display results
			if (!empty($advanced_result['messages'])) {
				echo implode('<br>', $advanced_result['messages']) . "<br>\n";
				update_database_schema_facts($advanced_result['messages']);
			}
			if ($verbose && !empty($advanced_result['notes'])) {
				echo implode('<br>', $advanced_result['notes']) . "<br>\n";
			}
			
			if (!empty($advanced_result['warnings'])) {
				foreach ($advanced_result['warnings'] as $warning) {
					echo 'WARNING: ' . $warning . "<br>\n";
				}
			}
			
			if (!empty($advanced_result['errors'])) {
				foreach ($advanced_result['errors'] as $error) {
					echo 'ERROR: ' . $error . "<br>\n";
				}
			}
		}
		
		// Step 2.5: Fix primary key constraints if needed
		if ($upgrade || $cleanup) {
			echo "-----PRIMARY KEY FIXES-----<br>\n";
			$primary_key_result = $database_updater->fixPrimaryKeys($classes);
			
			if (!$primary_key_result['success']) {
				echo 'Primary key fixes failed:<br>' . implode('<br>', $primary_key_result['errors']) . "<br>\n";
			}
			
			// Display results
			if (!empty($primary_key_result['messages'])) {
				echo implode('<br>', $primary_key_result['messages']) . "<br>\n";
				update_database_schema_facts($primary_key_result['messages']);
			}
			if ($verbose && !empty($primary_key_result['notes'])) {
				echo implode('<br>', $primary_key_result['notes']) . "<br>\n";
			}
			
			if (!empty($primary_key_result['warnings'])) {
				foreach ($primary_key_result['warnings'] as $warning) {
					echo 'WARNING: ' . $warning . "<br>\n";
				}
			}
			
			if (!empty($primary_key_result['errors'])) {
				foreach ($primary_key_result['errors'] as $error) {
					echo 'ERROR: ' . $error . "<br>\n";
				}
			}
		}
		
		// Step 3: Manage unique constraints
		echo "-----UNIQUE CONSTRAINTS-----<br>\n";
		$constraint_result = $database_updater->manageUniqueConstraints($classes);
		
		if (!$constraint_result['success']) {
			echo 'Constraint management failed:<br>' . implode('<br>', $constraint_result['errors']) . "<br>\n";
		}
		
		// Display constraint results
		if (!empty($constraint_result['messages'])) {
			echo implode('<br>', $constraint_result['messages']) . "<br>\n";
			update_database_schema_facts($constraint_result['messages']);
		}
		if ($verbose && !empty($constraint_result['notes'])) {
			echo implode('<br>', $constraint_result['notes']) . "<br>\n";
		}

		if (!empty($constraint_result['warnings'])) {
			foreach ($constraint_result['warnings'] as $warning) {
				echo 'WARNING: ' . $warning . "<br>\n";
			}
		}

		if (!empty($constraint_result['errors'])) {
			foreach ($constraint_result['errors'] as $error) {
				echo 'ERROR: ' . $error . "<br>\n";
			}
		}

		// Step 3.25: Manage declarative indexes
		echo "-----INDEXES-----<br>\n";
		$index_result = $database_updater->manageIndexes($classes);

		if (!$index_result['success']) {
			echo 'Index management failed:<br>' . implode('<br>', $index_result['errors']) . "<br>\n";
		}

		if (!empty($index_result['messages'])) {
			echo implode('<br>', $index_result['messages']) . "<br>\n";
			update_database_schema_facts($index_result['messages']);
		}
		if ($verbose && !empty($index_result['notes'])) {
			echo implode('<br>', $index_result['notes']) . "<br>\n";
		}

		if (!empty($index_result['warnings'])) {
			foreach ($index_result['warnings'] as $warning) {
				echo 'WARNING: ' . $warning . "<br>\n";
			}
		}

		if (!empty($index_result['errors'])) {
			foreach ($index_result['errors'] as $error) {
				echo 'ERROR: ' . $error . "<br>\n";
			}
		}

		// Step 3.5: Register deletion rules for core models only (plugins handled separately)
		echo "-----DELETION RULES (CORE)-----<br>\n";
		require_once(PathHelper::getIncludePath('data/deletion_rules_class.php'));

		try {
			// Register rules for core models only, without affecting plugin rules
			$deletion_rule_warnings = DeletionRule::registerModelsFromDiscovery([
				'include_plugins' => false,
				'verbose' => $verbose
			]);
			echo "✓ Core deletion rules registered successfully<br>\n";
			foreach ($deletion_rule_warnings as $warning) {
				echo "⚠ $warning<br>\n";
			}
		} catch (Exception $e) {
			echo "⚠ Warning: Failed to register deletion rules - " . $e->getMessage() . "<br>\n";
			// Don't fail the entire update if deletion rule registration fails
			// This allows the system to continue working even if the new deletion system isn't fully set up
		}

		// Check for any database schema errors before attempting migrations
		$schema_errors = array_merge(
			$table_result['errors'] ?? [],
			$advanced_result['errors'] ?? [],
			$primary_key_result['errors'] ?? [],
			$constraint_result['errors'] ?? [],
			$index_result['errors'] ?? []
		);
		
		// Remove duplicate error messages
		$schema_errors = array_unique($schema_errors);
		
		if (!empty($schema_errors)) {
			echo "<br>❌ DATABASE SCHEMA ERRORS DETECTED - STOPPING BEFORE MIGRATIONS<br>\n";
			echo "The following errors must be fixed before migrations can run:<br>\n";
			foreach ($schema_errors as $error) {
				echo "  • " . $error . "<br>\n";
			}
			echo "<br>Please fix these schema issues and run the script again.<br>\n";
			
			// Log the failed run
			$migration_log = new Migration(null);
			$migration_log->set('mig_hash', md5('SCHEMA_ERRORS'));
			$migration_log->set('mig_sql', '');
			$migration_log->set('mig_output', implode("\n", $schema_errors));
			$migration_log->set('mig_success', 0);
			$migration_log->prepare();
			$migration_log->save();
			
			return false;
		}
		
		// Step 3.9: Verify schema update actually took effect
		// This catches cases where the schema updater reported success but columns
		// weren't actually created (e.g., due to opcache serving stale bytecode,
		// silent PDO errors, or other environmental issues).
		echo "-----SCHEMA VERIFICATION-----<br>\n";
		$schema_verification_errors = [];

		// Re-query the actual database state
		$dblink_verify = DbConnector::get_instance()->get_db_link();
		$verify_sql = "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = 'public'";
		$verify_q = $dblink_verify->prepare($verify_sql);
		$verify_q->execute();
		$actual_columns = [];
		while ($row = $verify_q->fetch(PDO::FETCH_ASSOC)) {
			$actual_columns[$row['table_name']][] = $row['column_name'];
		}

		foreach ($classes as $class) {
			$table_name = $class::$tablename;
			$field_specs = $class::$field_specifications;

			if (!isset($actual_columns[$table_name])) {
				$schema_verification_errors[] = "Table {$table_name} does not exist in database after schema update (class: {$class})";
				continue;
			}

			foreach ($field_specs as $field_name => $specs) {
				if (!in_array($field_name, $actual_columns[$table_name])) {
					$schema_verification_errors[] = "Column {$table_name}.{$field_name} missing from database after schema update (class: {$class})";
				}
			}
		}

		if (!empty($schema_verification_errors)) {
			echo "<br>❌ SCHEMA VERIFICATION FAILED - columns/tables missing after schema update<br>\n";
			echo "This usually means PHP opcache served stale class definitions.<br>\n";
			echo "Missing items:<br>\n";
			foreach ($schema_verification_errors as $error) {
				echo "  • " . $error . "<br>\n";
			}
			echo "<br>Suggested fix: Clear PHP opcache and re-run the database update.<br>\n";
			echo "  CLI: php -r \"opcache_reset();\" then re-run update_database<br>\n";
			echo "  Web: Restart PHP-FPM (sudo systemctl restart php*-fpm) then re-run<br>\n";

			// Log the failed run
			$migration_log = new Migration(null);
			$migration_log->set('mig_hash', md5('SCHEMA_VERIFICATION_FAILED'));
			$migration_log->set('mig_sql', '');
			$migration_log->set('mig_output', implode("\n", $schema_verification_errors));
			$migration_log->set('mig_success', 0);
			$migration_log->prepare();
			$migration_log->save();

			return false;
		}

		if ($verbose) {
			echo "✓ Schema verification passed - all " . count($classes) . " tables verified<br>\n";
		}

		// Step 3.95: Plugin tables and columns (additive), BEFORE migrations.
		// Plugin schema otherwise lands only in the Plugin & Theme Sync step at
		// the end, so a migration touching a new plugin column failed on its
		// first run and passed on the second. The sync step repeats this pass
		// afterwards and finds nothing left to add.
		echo "-----PLUGIN TABLES (before migrations)-----<br>\n";
		try {
			require_once(PathHelper::getIncludePath('includes/PluginManager.php'));
			$plugin_tables = PluginManager::getInstance()->syncTables();
			if (!empty($plugin_tables['messages'])) {
				echo implode('<br>', $plugin_tables['messages']) . "<br>\n";
				update_database_schema_facts(array_map(function ($m) { return 'plugin: ' . $m; }, (array)$plugin_tables['messages']));
			} else {
				echo "✓ Plugin tables up to date<br>\n";
			}
			foreach ($plugin_tables['errors'] as $plugin_table_error) {
				echo 'ERROR: ' . $plugin_table_error . "<br>\n";
			}
		} catch (Exception $e) {
			// Not fatal here: the full sync at the end runs the same pass and
			// reports on its own. What is lost is only the ordering benefit.
			echo 'WARNING: plugin table pass before migrations failed: ' . $e->getMessage() . "<br>\n";
		}

		// Step 4: Run database migrations
		echo "-----MIGRATIONS-----<br>\n";

		// Load migrations using Migration class
		$migrations = Migration::loadMigrations();
		
		// Validate migrations using Migration class
		$validation_result = Migration::validateMigrations($migrations);
		
		// Report validation results
		if (!$validation_result['valid']) {
			echo "<div style='color: red; background: #ffe6e6; padding: 10px; margin: 10px 0; border: 1px solid #ff9999;'>";
			echo "<strong>❌ MIGRATION VALIDATION ERRORS FOUND:</strong><br>\n";
			echo "The following migrations have configuration problems and must be fixed:<br><br>\n";
			foreach ($validation_result['errors'] as $error) {
				echo "• " . htmlspecialchars($error) . "<br>\n";
			}
			echo "<br><strong>How to fix:</strong><br>\n";
			echo "1. Edit /migrations/migrations.php<br>\n";
			echo "2. Either remove empty placeholder migrations or add proper migration_sql/migration_file<br>\n";
			echo "3. Ensure each migration has exactly one of: migration_sql OR migration_file (not both, not neither)<br>\n";
			echo "</div>";
			
			// Show count of valid vs invalid
			echo "<br><strong>Migration Summary:</strong><br>\n";
			echo "Total migrations found: " . $validation_result['total_count'] . "<br>\n";
			echo "Valid migrations: " . $validation_result['valid_count'] . "<br>\n";
			echo "Invalid migrations: " . $validation_result['error_count'] . "<br>\n";
			
			// Stop processing if there are validation errors
			echo "<br><strong>❌ Migration processing stopped due to validation errors above.</strong><br>\n";
			echo "Please fix the migration configuration errors and try again.<br>\n";
			return false;
		}
		
		// All migrations are valid, proceed with normal processing  
		echo "Total migrations found: " . $validation_result['total_count'] . "<br>\n";
		echo "Valid migrations: " . $validation_result['valid_count'] . "<br>\n";
		
		error_reporting(E_ERROR | E_PARSE);
		ini_set('display_errors', 1);
		ini_set('display_startup_errors', 1);
		
		$dbhelper = DbConnector::get_instance();
		
		$migclass = new Migration(null);
		$migration_run_count = 0;
		$migration_skip_count = 0;
		$migration_fail_count = 0;

		// Track last 5 migrations for summary display
		$last_migrations = [];

		foreach($validation_result['valid_migrations'] as $migration){
			$should_run_result = $migclass->shouldRunMigration($migration);

			// Show migration status (skip messages only shown in verbose mode)
			if($should_run_result['should_run']){
				echo "WILL RUN migration " . ($migration['database_version'] ?? 'UNKNOWN') . "<br>\n";
			} else {
				// Show skip message only in verbose mode
				if ($verbose) {
					echo "SKIPPING migration " . ($migration['database_version'] ?? 'UNKNOWN') . " - Reason: " . $should_run_result['reason'] . "<br>\n";
				}
			}

			// Show additional details in verbose mode
			if ($verbose && isset($should_run_result['hash'])) {
				echo "  Migration hash: " . $should_run_result['hash'] . "<br>\n";
			}

			if($should_run_result['should_run']){
				echo "  Running migration: ".$migration['database_version']."<br>\n";

				// Show SQL if it's an SQL migration
				if ($verbose && isset($migration['migration_sql']) && $migration['migration_sql']) {
					echo "  SQL: " . $migration['migration_sql'] . "<br>\n";
				}

				$result = $migclass->executeMigration($migration);
				update_database_fact('migrations', [
					'version' => (string)($migration['database_version'] ?? 'UNKNOWN'),
					'outcome' => $result['success'] ? 'applied' : 'failed',
					'rows'    => isset($result['rows']) && is_int($result['rows']) ? $result['rows'] : null,
				]);

				if ($result['success']) {
					echo "  ✓ Successfully applied migration: " . $result['version'] . "<br>\n";
					$migration_run_count++;

					// Track for summary
					$last_migrations[] = [
						'version' => $migration['database_version'] ?? 'UNKNOWN',
						'status' => 'SUCCESS',
						'message' => 'Successfully applied'
					];
				} else {
					echo "  ✗ FAILED migration: " . $result['version'] . " - Error: " . $result['error'] . "<br>\n";
					$migration_fail_count++;

					// Track for summary
					$last_migrations[] = [
						'version' => $migration['database_version'] ?? 'UNKNOWN',
						'status' => 'FAILED',
						'message' => $result['error']
					];
					// Stop on first failure — later migrations may depend on earlier ones
					break;
				}
			} else {
				// Check if this was an error vs a normal skip
				if (isset($should_run_result['error']) && $should_run_result['error']) {
					echo "  ⚠ ERROR checking migration " . $migration['database_version'] . ": " . $should_run_result['reason'] . "<br>\n";
					$migration_fail_count++;

					// Track for summary
					$last_migrations[] = [
						'version' => $migration['database_version'] ?? 'UNKNOWN',
						'status' => 'ERROR',
						'message' => $should_run_result['reason']
					];
				} else {
					// Track for summary
					$last_migrations[] = [
						'version' => $migration['database_version'] ?? 'UNKNOWN',
						'status' => 'SKIPPED',
						'message' => $should_run_result['reason']
					];
				}
				$migration_skip_count++;
			}
		}

		echo "Database migration complete.<br>\n";
		echo "#Run: ".$migration_run_count."<br>\n";
		echo "#Failed: ".$migration_fail_count."<br>\n";
		echo "#Skipped: ".$migration_skip_count."<br>\n";

		// Column-drop cleanup (--cleanup mode) is DEFERRED to the very end of this
		// function — after plugin sync AND the store/event auto-activation step.
		// A plugin's activation hook backfills data out of columns that are absent
		// from core specs (e.g. usr_stripe_customer_id / pro_evt_event_id migrating
		// into plugin-owned tables). Dropping spec-absent columns here would erase
		// that data before the backfill runs. Making cleanup the last schema step
		// closes this ordering hazard for good. See "DEFERRED COLUMN CLEANUP" below.
		$cleanup_result = ['errors' => [], 'warnings' => [], 'messages' => []];

		// Step 4.7: A unique index the data refused before migrations gets a
		// second try now that they have run, since a migration is how such
		// data gets fixed (two '' emails made NULL, say). Without it the index
		// waits for the next run, which on a node is the next release. The pass
		// makes only what is missing, so the indexes made at Step 3.25 are not
		// touched, and what the data still refuses is warned about again.
		$skipped_unique = array_filter($index_result['warnings'] ?? array(), function ($w) {
			return strpos($w, 'Unique index skipped') === 0;
		});
		if ($skipped_unique) {
			echo "-----INDEXES (after migrations)-----<br>\n";
			$retry_result = $database_updater->manageIndexes($classes);
			if (!empty($retry_result['messages'])) {
				echo implode('<br>', $retry_result['messages']) . "<br>\n";
				update_database_schema_facts($retry_result['messages']);
			}
			foreach (array_merge($retry_result['warnings'], $retry_result['errors']) as $line) {
				echo 'WARNING: ' . $line . "<br>\n";
			}
		}

		// Step 4.8: Materialize declared foreign keys (core classes; plugin
		// classes get the same treatment in PluginManager::sync). Runs AFTER
		// migrations so an orphan-cleanup migration can unblock constraint
		// creation within the same run.
		echo "-----FOREIGN KEYS-----<br>\n";
		$fk_result = $database_updater->manageForeignKeys($classes);
		if (!empty($fk_result['messages'])) {
			echo implode('<br>', $fk_result['messages']) . "<br>\n";
			update_database_schema_facts($fk_result['messages']);
		}
		if ($verbose && !empty($fk_result['notes'])) {
			echo implode('<br>', $fk_result['notes']) . "<br>\n";
		}
		if (!empty($fk_result['warnings'])) {
			foreach ($fk_result['warnings'] as $warning) {
				echo 'WARNING: ' . $warning . "<br>\n";
			}
		}
		if (!empty($fk_result['errors'])) {
			foreach ($fk_result['errors'] as $error) {
				echo 'ERROR: ' . $error . "<br>\n";
			}
		}
		echo "✓ Foreign keys: " . count($fk_result['constraints_added']) . " added, "
			. count($fk_result['constraints_replaced']) . " replaced, "
			. count($fk_result['errors']) . " errors<br>\n";

		// Step 5: Sync all serial sequences FORWARD-ONLY to their max values.
		// Advances a sequence that fell behind MAX(pkey) (data imports with
		// explicit IDs); NEVER moves one backwards — a rewound sequence reuses
		// primary keys of deleted rows, re-attaching any orphaned references
		// those IDs left behind.
		echo "-----SEQUENCE SYNC (forward-only)-----<br>\n";
		$seq_check_count = 0;
		$seq_advanced_count = 0;
		foreach ($classes as $class) {
			if (!isset($class::$tablename) || !isset($class::$pkey_column)) {
				continue;
			}
			$pkey = $class::$pkey_column;
			if (!isset($class::$field_specifications[$pkey]['serial']) || !$class::$field_specifications[$pkey]['serial']) {
				continue;
			}
			$table = $class::$tablename;
			$seq_name = $table . '_' . $pkey . '_seq';
			try {
				$sync = DatabaseUpdater::syncSequenceForward($seq_name, $table, $pkey, $dbhelper->get_db_link());
				$seq_check_count++;
				if ($sync['advanced']) {
					$seq_advanced_count++;
					echo "  Advanced {$seq_name}: {$sync['current']} → {$sync['max']}<br>\n";
				}
			} catch (Exception $e) {
				if ($verbose) {
					echo "⚠ Could not sync sequence {$seq_name}: " . $e->getMessage() . "<br>\n";
				}
			}
		}
		echo "✓ Checked {$seq_check_count} sequences, advanced {$seq_advanced_count}<br>\n";

		// Display last 5 migrations
		echo "<br>\n<strong>Last 5 Migrations:</strong><br>\n";
		$display_migrations = array_slice($last_migrations, -5);
		foreach ($display_migrations as $mig) {
			$status_symbol = '';
			switch ($mig['status']) {
				case 'SUCCESS':
					$status_symbol = '✓';
					break;
				case 'FAILED':
					$status_symbol = '✗';
					break;
				case 'ERROR':
					$status_symbol = '⚠';
					break;
				case 'SKIPPED':
					$status_symbol = '○';
					break;
			}
			echo sprintf(
				"  %s [%s] v%s - %s<br>\n",
				$status_symbol,
				$mig['status'],
				$mig['version'],
				$mig['message']
			);
		}
		echo "<br>\n";
		
		// Log the migration run
		$sql_output = ''; // Collect any error output
		$sql_commands = ''; // For backwards compatibility
		
		// Merge all operation results - ONLY actual errors, not warnings
		$all_errors = array_merge(
			$table_result['errors'] ?? [],
			$advanced_result['errors'] ?? [],
			$cleanup_result['errors'] ?? [],
			$constraint_result['errors'] ?? []
		);

		// Remove duplicate error messages
		$all_errors = array_unique($all_errors);

		// Also collect warnings for informational purposes (but don't count as failures)
		$all_warnings = array_merge(
			$table_result['warnings'] ?? [],
			$advanced_result['warnings'] ?? [],
			$cleanup_result['warnings'] ?? [],
			$constraint_result['warnings'] ?? []
		);
		
		// Remove duplicate warning messages
		$all_warnings = array_unique($all_warnings);
		
		if (!empty($all_errors)) {
			$sql_output = implode("\n", $all_errors);
		}
		
		// Determine overall success - failed ONLY if we have failures OR actual errors (NOT warnings)
		$overall_success = ($migration_fail_count == 0 && empty($sql_output));
		
		// Show summary of warnings and errors
		if (!empty($all_warnings)) {
			echo "⚠️  " . count($all_warnings) . " warning(s) occurred (not blocking success)<br>\n";
			foreach ($all_warnings as $warning) {
				echo "  • " . htmlspecialchars($warning) . "<br>\n";
			}
		}
		if (!empty($all_errors)) {
			echo "❗ " . count($all_errors) . " error(s) occurred<br>\n";
		}

		// Prominent summary of unresolved unique-constraint drift. These silently
		// block ON CONFLICT queries downstream (e.g. upgrade.php system_version
		// upsert), so keep them visible even when the overall run succeeds.
		$unresolved = $database_updater->getUnresolvedConstraints();
		if (!empty($unresolved)) {
			echo "<br><strong>🛑 UNRESOLVED UNIQUE CONSTRAINTS (" . count($unresolved) . ")</strong><br>\n";
			echo "The following unique constraints could not be created because duplicate rows exist.<br>\n";
			echo "Deduplicate the data, then re-run update_database to add the constraint.<br>\n";
			foreach ($unresolved as $entry) {
				$cols = implode(', ', $entry['columns']);
				echo "  • <code>{$entry['table']}</code> on (<code>{$cols}</code>)<br>\n";
			}
		}
		
		$migration_log = new Migration(null);
		$migration_log->set('mig_hash', $db_structure_hash);
		$migration_log->set('mig_sql', $sql_commands);
		$migration_log->set('mig_output', $sql_output);
		$migration_log->set('mig_success', $overall_success ? 1 : 0);
		$migration_log->prepare();
		$migration_log->save();
		
		// Step: SecretBox key check. Sites installed before secret_box_key
		// existed have no key in Globalvars_site.php and fail closed the first
		// time anything stores a secret. Reported here, minted by the host
		// converger as root — the config file is PHP the pool `require`s, and
		// this process is not root (specs/read_only_tree.md).
		echo "<br>\n<strong>SecretBox Key Check</strong><br>\n";
		try {
			$sbk = SecretBox::checkConfigKey();
			echo ($sbk['ok'] ? '✓ ' : '⚠️  ') . $sbk['message'] . "<br>\n";
		} catch (Exception $e) {
			echo "⚠️  SecretBox key check failed: " . $e->getMessage() . "<br>\n";
		}

		// Step: Seed core settings from public_html/settings.json
		// Runs after core DB is fully up to date, before plugin sync — ensures
		// any core setting a plugin might collision-check against already exists.
		echo "<br>\n<strong>Core Settings Seed</strong><br>\n";
		try {
			require_once(PathHelper::getIncludePath('data/settings_class.php'));
			$core_settings_path = PathHelper::getIncludePath('settings.json');
			if (file_exists($core_settings_path)) {
				$core_raw = file_get_contents($core_settings_path);
				$core_data = json_decode($core_raw, true);
				if (!is_array($core_data) || !isset($core_data['settings']) || !is_array($core_data['settings'])) {
					echo "⚠️  settings.json exists but is missing a 'settings' array.<br>\n";
				} else {
					Setting::seed_declared($core_data['settings']);
					echo "✓ Core settings seeded (" . count($core_data['settings']) . " declared)<br>\n";
				}
			} else {
				echo "⚠️  settings.json not found at public_html root; skipping core setting seed.<br>\n";
			}
		} catch (Exception $e) {
			echo "⚠️  Core settings seed failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
			// Non-fatal — individual settings will still get added via admin settings save
		}

		// Step: the agent_enabled row, no longer declared, goes once no agent on
		// this machine reads it. Asked on every run, since a machine whose agent
		// was older at the release that retired it keeps the row until then.
		try {
			$said = AgentEnabledRow::remove_when_safe();
			if ($said !== '') {
				echo htmlspecialchars($said) . "<br>\n";
			}
		} catch (\Throwable $e) {
			echo "⚠️  agent_enabled check failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: Seed core email templates from public_html/email_templates/.
		// Adds a listed template the site has no row for; never changes one it
		// has, and never brings back one it deleted.
		echo "<br>\n<strong>Core Email Templates Seed</strong><br>\n";
		try {
			$added_templates = EmailTemplateDefaults::seed();
			echo $added_templates
				? "✓ Added email templates: " . htmlspecialchars(implode(', ', $added_templates)) . "<br>\n"
				: "✓ Core email templates present<br>\n";
		} catch (Exception $e) {
			echo "⚠️  Core email templates seed failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: Provision the file-URL signing key while the process is cold.
		// The seed above leaves file_signed_url_key present but empty, and the
		// first request that needs a signed URL may well be one that has already
		// opened sealed content — where the write is refused. Minting it here
		// means that request finds a key waiting. Runs after the seed so it
		// fills that row rather than racing it.
		try {
			require_once(PathHelper::getIncludePath('data/files_class.php'));
			echo File::provisionSigningKey()
				? "✓ File signing key present<br>\n"
				: "⚠️  File signing key could not be provisioned<br>\n";
		} catch (Throwable $e) {
			echo "⚠️  File signing key provisioning failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: the browser-push key pair, for the same reason and in the same
		// place. A pair that exists but cannot be opened here is left for the
		// sealed-secret reconcile below, which re-mints it.
		try {
			echo WebPushDriver::provisionKeys()
				? "✓ Browser push key pair present<br>\n"
				: "⚠️  Browser push key pair not usable yet (the sealed-secret reconcile re-mints it)<br>\n";
		} catch (Throwable $e) {
			echo "⚠️  Browser push key pair provisioning failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: the PDF sealing certificate and key, minted here so no request
		// ever has to, and renewed here when under a year remains. One that
		// exists but cannot be opened is left for the sealed-secret reconcile.
		try {
			echo PdfSeal::provisionIdentity()
				? "✓ PDF sealing identity present<br>\n"
				: "⚠️  PDF sealing identity not usable yet (the sealed-secret reconcile re-mints it)<br>\n";
		} catch (Throwable $e) {
			echo "⚠️  PDF sealing identity provisioning failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: Seed the sealed-secret registry from every on-disk manifest, and
		// mint the key canary. Both are cold writes and both want secret_box_key
		// present (ensured above) and the ssr table created (schema step above).
		// The reconcile itself runs later, after plugin sync, so it sees a fully
		// built schema — see "Sealed Secret Reconcile" below.
		echo "<br>\n<strong>Sealed Secret Registry</strong><br>\n";
		try {
			require_once(PathHelper::getIncludePath('data/sealed_secret_registry_class.php'));
			$ssr_seed = SealedSecretRegistry::seed_from_manifests();
			echo "✓ Sealed-secret registry seeded ({$ssr_seed['seeded']} categories)<br>\n";
			require_once(PathHelper::getIncludePath('includes/SecretBox.php'));
			echo SecretBox::provisionCanary()
				? "✓ Secret-box canary present<br>\n"
				: "⚠️  Secret-box canary could not be provisioned<br>\n";
		} catch (Throwable $e) {
			echo "⚠️  Sealed-secret registry seed failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: Seed core menus from public_html/admin_menus.json
		// Runs after settings seed so settingActivate references resolve. Uses
		// overwrite=false, prune=false so admin customizations to existing rows survive.
		echo "<br>\n<strong>Core Menu Seed</strong><br>\n";
		try {
			require_once(PathHelper::getIncludePath('includes/PluginManager.php'));
			$core_menus_path = PathHelper::getIncludePath('admin_menus.json');
			if (file_exists($core_menus_path)) {
				$core_menus_raw = file_get_contents($core_menus_path);
				$core_menus_data = json_decode($core_menus_raw, true);
				if (!is_array($core_menus_data)) {
					echo "⚠️  admin_menus.json is not valid JSON.<br>\n";
				} else {
					$plugin_manager = new PluginManager();
					$plugin_manager->syncMenus(
						'core',
						[
							'admin'    => $core_menus_data['adminMenu']    ?? [],
							'profile'  => $core_menus_data['profileMenu']  ?? [],
							'settings' => $core_menus_data['settingsMenu'] ?? [],
						],
						['overwrite' => false, 'prune' => false]
					);
					$admin_count    = count($core_menus_data['adminMenu']    ?? []);
					$profile_count  = count($core_menus_data['profileMenu']  ?? []);
					$settings_count = count($core_menus_data['settingsMenu'] ?? []);
					echo "✓ Core menus seeded ({$admin_count} admin, {$profile_count} profile, {$settings_count} settings)<br>\n";
				}
			} else {
				echo "⚠️  admin_menus.json not found at public_html root; skipping core menu seed.<br>\n";
			}
		} catch (Exception $e) {
			echo "⚠️  Core menu seed failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: Sync plugins and themes
		// Runs after core DB is fully up to date so plugin tables are created against current schema
		echo "<br>\n<strong>Plugin &amp; Theme Sync</strong><br>\n";
		// Whether the store was already a registered plugin before this sync:
		// the store/event auto-activation below is for the upgrade on which it
		// first appears. Read before anything here can throw; if the read
		// itself fails, null skips that step for this run.
		try {
			$store_registered_before_sync = (bool)DbConnector::get_instance()->get_db_link()->query(
				"SELECT EXISTS (SELECT 1 FROM plg_plugins WHERE plg_name = 'store')"
			)->fetchColumn();
		} catch (Throwable $e) {
			$store_registered_before_sync = null;
		}
		try {
			require_once(PathHelper::getIncludePath('includes/ThemeManager.php'));
			require_once(PathHelper::getIncludePath('includes/PluginManager.php'));

			$theme_manager = ThemeManager::getInstance();
			$theme_sync_result = $theme_manager->sync(array('judge_found' => true));
			$theme_parts = [];
			if (!empty($theme_sync_result['added'])) {
				$theme_parts[] = count($theme_sync_result['added']) . " added";
			}
			if (!empty($theme_sync_result['updated'])) {
				$theme_parts[] = count($theme_sync_result['updated']) . " updated";
			}
			if (empty($theme_parts)) {
				echo "✓ Themes synced (no changes)<br>\n";
			} else {
				echo "✓ Themes synced: " . implode(", ", $theme_parts) . "<br>\n";
			}
			foreach (($theme_sync_result['components']['failed'] ?? []) as $refused_type => $why) {
				echo "WARNING: component type " . htmlspecialchars($refused_type . ' not registered: ' . $why) . "<br>\n";
			}

			$plugin_manager = PluginManager::getInstance();
			$plugin_sync_result = $plugin_manager->sync(array('judge_found' => true));
			// A plugin migration this pass ran belongs in the structured result
			// beside the core ones; a deferred one did nothing yet.
			foreach (($plugin_sync_result['migrations_run'] ?? []) as $pm) {
				if ($pm['outcome'] !== 'deferred') {
					update_database_fact('migrations', [
						'version' => $pm['plugin'] . '/' . $pm['id'],
						'outcome' => $pm['outcome'],
						'rows'    => null,
					]);
				}
			}
			// So does each schema change it made: a new plugin table's indexes,
			// keys and foreign keys are added here, after the swap.
			update_database_schema_facts(array_map(function ($m) { return 'plugin: ' . $m; }, (array)($plugin_sync_result['table_messages'] ?? [])));
			$plugin_parts = [];
			if (!empty($plugin_sync_result['added'])) {
				$plugin_parts[] = count($plugin_sync_result['added']) . " added";
			}
			if (!empty($plugin_sync_result['updated'])) {
				$plugin_parts[] = count($plugin_sync_result['updated']) . " updated";
			}
			if (!empty($plugin_sync_result['table_messages'])) {
				$plugin_parts[] = count($plugin_sync_result['table_messages']) . " table change(s)";
			}
			if (!empty($plugin_sync_result['migration_messages'])) {
				$plugin_parts[] = count($plugin_sync_result['migration_messages']) . " migration(s)";
			}
			if (empty($plugin_parts)) {
				echo "✓ Plugins synced (no changes)<br>\n";
			} else {
				echo "✓ Plugins synced: " . implode(", ", $plugin_parts) . "<br>\n";
			}
			if (!empty($plugin_sync_result['table_messages'])) {
				foreach ($plugin_sync_result['table_messages'] as $tm) {
					echo "  Table: " . htmlspecialchars($tm) . "<br>\n";
				}
			}
			if (!empty($plugin_sync_result['migration_messages'])) {
				foreach ($plugin_sync_result['migration_messages'] as $mm) {
					echo "  Migration: " . htmlspecialchars($mm) . "<br>\n";
				}
			}
			if (!empty($plugin_sync_result['warnings'])) {
				foreach ($plugin_sync_result['warnings'] as $pw) {
					echo "  ⚠ Plugin: " . htmlspecialchars($pw) . "<br>\n";
				}
			}
			// settings_messages is populated only when a plugin's settings sync
			// threw — an invalid manifest declaration, an unreadable plugin.json.
			// sync() catches those per plugin so one bad manifest cannot abort the
			// deploy, which means this array is the ONLY place the failure is
			// visible. Unprinted, a plugin's settings silently fail to seed while
			// the deploy reports success.
			if (!empty($plugin_sync_result['settings_messages'])) {
				foreach ($plugin_sync_result['settings_messages'] as $sm) {
					echo "  ⚠️  Settings sync failed: " . htmlspecialchars($sm) . "<br>\n";
				}
			}
			if (!empty($plugin_sync_result['deletion_rule_messages'])) {
				foreach ($plugin_sync_result['deletion_rule_messages'] as $dm) {
					echo "  Deletion rule: " . htmlspecialchars($dm) . "<br>\n";
				}
			}
			if (!empty($plugin_sync_result['task_messages'])) {
				foreach ($plugin_sync_result['task_messages'] as $tkm) {
					echo "  Task: " . htmlspecialchars($tkm) . "<br>\n";
				}
			}
			// A plugin's content pack applied, or failed and waiting for the next sync.
			if (!empty($plugin_sync_result['content_pack_messages'])) {
				foreach ($plugin_sync_result['content_pack_messages'] as $cpm) {
					echo "  Content pack: " . htmlspecialchars($cpm) . "<br>\n";
				}
			}
		} catch (Exception $e) {
			echo "⚠️  Plugin/Theme sync failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
			// Non-fatal — core DB update already succeeded
		}

		// Step: Reconcile scheduled tasks against the filesystem.
		// The cron runner waits out a grace window before retiring a task whose
		// file is absent, because a file can be missing mid-deploy. A deploy has
		// no such doubt: the filesystem is authoritative the moment plugin sync
		// finishes, so the grace is skipped here. An upgrade therefore retires
		// the tasks it removed in the same run that installs their replacements,
		// and the first cron tick afterwards is already clean.
		echo "<br>\n<strong>Scheduled Task Reconcile</strong><br>\n";
		try {
			require_once(PathHelper::getIncludePath('includes/ScheduledTaskRegistry.php'));
			$retired = ScheduledTaskRegistry::reconcileMissing(true);
			if (empty($retired['retired'])) {
				echo "✓ No tasks to retire<br>\n";
			} else {
				echo "✓ Retired " . count($retired['retired']) . " task(s): "
					. htmlspecialchars(implode(', ', $retired['retired'])) . "<br>\n";
			}
			if (!empty($retired['restored'])) {
				echo "✓ Restored " . count($retired['restored']) . " retired task(s) whose code is back: "
					. htmlspecialchars(implode(', ', $retired['restored'])) . "<br>\n";
			}

			$activated = ScheduledTaskRegistry::activateDeclared('core');
			if (empty($activated)) {
				echo "✓ No core tasks to activate<br>\n";
			} else {
				echo "✓ Activated " . count($activated) . " core task(s): "
					. htmlspecialchars(implode(', ', $activated)) . "<br>\n";
			}
		} catch (Throwable $e) {
			echo "⚠️  Scheduled task reconcile failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
			// Non-fatal — tasks reconcile again on the next cron tick.
		}

		// The markers below are declared settings, so the core seed above writes
		// each as an empty row before this runs: "evaluated" is the value 1, not
		// the row being there.
		//
		// Step: One-time conditional store / event_manager activation (upgrade path).
		// Existing installs carrying orders/events data would silently lose checkout,
		// webhooks and event pages when the new plugins register inactive on upgrade.
		// A numbered migration can't fix this (migrations run before plugin sync above),
		// so it's inline here, right after the sync. One-time via a marker setting;
		// deliberately NOT state-idempotent — an admin who later deactivates the store
		// must not have it re-activated by the next deploy. The marker is written
		// only by a run without errors, so until one run succeeds each deploy
		// evaluates the step again (the email_lists step below likewise).
		echo "<br>\n<strong>Store / Event Manager Auto-Activation</strong><br>\n";
		try {
			$dblink = DbConnector::get_instance()->get_db_link();
			$marker_present = $dblink->query(
				"SELECT 1 FROM stg_settings WHERE stg_name = '_store_event_autoactivate_v1' AND stg_value = '1' LIMIT 1"
			)->fetchColumn();

			if (!$marker_present && $store_registered_before_sync === null) {
				echo "⚠️  Store/event auto-activation skipped this run: could not tell whether the store was already a plugin<br>\n";
			} elseif (!$marker_present && $store_registered_before_sync) {
				// The store was a plugin before this upgrade, so whether it is
				// on is the operator's choice: record the step as done, change
				// nothing. (A site installed with the store as a plugin carries
				// the marker empty from its first seed.) Limit: an upgrade that
				// first registered the store but died before this step leaves
				// it off for good; only a site from before 2026-07-10 can be one.
				// Done only when the run is: a run with errors (an upgrade that
				// rolls its code back) evaluates this again on the retry.
				if ($overall_success) {
					$dblink->prepare(
						"INSERT INTO stg_settings (stg_name, stg_value) VALUES ('_store_event_autoactivate_v1', '1')
						 ON CONFLICT (stg_name) DO UPDATE SET stg_value = '1'"
					)->execute();
				}
				echo "✓ Store/event auto-activation not needed (the store was already a plugin)<br>\n";
			} elseif (!$marker_present) {
				$count_rows = function($table) use ($dblink) {
					if (!$dblink->query("SELECT to_regclass('public.$table')")->fetchColumn()) return 0;
					return (int)$dblink->query("SELECT count(*) FROM $table")->fetchColumn();
				};
				$setting_set = function($name) use ($dblink) {
					$q = $dblink->prepare("SELECT stg_value FROM stg_settings WHERE stg_name = ?");
					$q->execute([$name]);
					$v = $q->fetchColumn();
					return ($v !== false && $v !== null && $v !== '');
				};

				$activate_store  = $count_rows('pro_products') > 0 || $count_rows('ord_orders') > 0
					|| $setting_set('stripe_api_key') || $setting_set('paypal_api_key');
				$activate_events = $count_rows('evt_events') > 0;
				if ($activate_events) { $activate_store = true; } // depends: store first

				require_once(PathHelper::getIncludePath('includes/PluginManager.php'));
				$pm = PluginManager::getInstance();
				$activate_if_present_inactive = function($name) use ($pm, $dblink) {
					$q = $dblink->prepare("SELECT plg_active FROM plg_plugins WHERE plg_name = ?");
					$q->execute([$name]);
					$active = $q->fetchColumn();
					if ($active !== false && (int)$active === 0) {
						$pm->activate($name);   // enforces depends, runs tables/migrations/settings/activate.php/menus
						echo "✓ Activated plugin '$name'<br>\n";
						update_database_activation_facts($pm);
					}
				};

				if ($activate_store)  { $activate_if_present_inactive('store'); }
				if ($activate_events) { $activate_if_present_inactive('event_manager'); }

				// Done only when the run is: a run with errors (an upgrade that
				// rolls its code back) evaluates this again on the retry.
				if ($overall_success) {
					$dblink->prepare(
						"INSERT INTO stg_settings (stg_name, stg_value) VALUES ('_store_event_autoactivate_v1', '1')
						 ON CONFLICT (stg_name) DO UPDATE SET stg_value = '1'"
					)->execute();
				}
				echo "✓ Store/event auto-activation evaluated (store=" . ($activate_store ? 'yes' : 'no')
					. ", events=" . ($activate_events ? 'yes' : 'no') . ")<br>\n";
			} else {
				echo "✓ Store/event auto-activation already ran (marker present)<br>\n";
			}
		} catch (\Throwable $e) {
			echo "⚠️  Store/event auto-activation failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
			// Non-fatal, like the surrounding steps.
		}

		// Step: One-time conditional email_lists activation (upgrade path; spec
		// email_lists_plugin §6). Lists and campaigns moved out of core into the
		// email_lists plugin; a site that already has a mailing list, or a
		// campaign aimed at one, keeps them. A campaign row alone is not enough:
		// every message to a member, group or event used to write one. Same
		// one-time marker rule as the store/event step above.
		echo "<br>\n<strong>Email Lists Auto-Activation</strong><br>\n";
		try {
			$dblink = DbConnector::get_instance()->get_db_link();
			$marker_present = $dblink->query(
				"SELECT 1 FROM stg_settings WHERE stg_name = '_email_lists_autoactivate_v1' AND stg_value = '1' LIMIT 1"
			)->fetchColumn();

			if (!$marker_present) {
				$has_rows = function ($sql, $table) use ($dblink) {
					if (!$dblink->query("SELECT to_regclass('public.$table')")->fetchColumn()) return false;
					return (bool)$dblink->query($sql)->fetchColumn();
				};
				$activate_lists = $has_rows('SELECT EXISTS (SELECT 1 FROM mlt_mailing_lists)', 'mlt_mailing_lists')
					|| $has_rows("SELECT EXISTS (SELECT 1 FROM erg_email_recipient_groups WHERE erg_provider = 'mailing_list')", 'erg_email_recipient_groups');

				$lists_pending = false;
				if ($activate_lists) {
					require_once(PathHelper::getIncludePath('includes/PluginManager.php'));
					$q = $dblink->prepare("SELECT plg_active FROM plg_plugins WHERE plg_name = ?");
					$q->execute(['email_lists']);
					$active = $q->fetchColumn();
					// No row: the plugin's files are not here yet (an upgrade
					// fetches them, PluginAddressMoves::ADOPT). Not done, so a
					// later run switches it on once they are.
					$lists_pending = ($active === false);
					if ($active !== false && (int)$active === 0) {
						PluginManager::getInstance()->activate('email_lists');
						echo "✓ Activated plugin 'email_lists'<br>\n";
						update_database_activation_facts(PluginManager::getInstance());
					}
				}

				// Done only when the run is: a run with errors (an upgrade that
				// rolls its code back) evaluates this again on the retry.
				if ($overall_success && !$lists_pending) {
					$dblink->prepare(
						"INSERT INTO stg_settings (stg_name, stg_value) VALUES ('_email_lists_autoactivate_v1', '1')
						 ON CONFLICT (stg_name) DO UPDATE SET stg_value = '1'"
					)->execute();
				}
				echo "✓ Email lists auto-activation evaluated (activate=" . ($activate_lists ? 'yes' : 'no') . ")<br>\n";
			} else {
				echo "✓ Email lists auto-activation already ran (marker present)<br>\n";
			}
		} catch (\Throwable $e) {
			echo "⚠️  Email lists auto-activation failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// ===== DEFERRED COLUMN CLEANUP (--cleanup mode only) =====
		// The LAST schema step, on purpose. It drops columns absent from class
		// specs; the plugin activation hooks that ran just above backfill data OUT
		// of some of those columns into plugin-owned tables (usr_stripe_customer_id
		// -> stc_stripe_customers, pro_evt_event_id -> pro_fulfillment_*). Running
		// cleanup last guarantees the backfill has already read them.
		if ($cleanup) {
			echo "<br>\n-----COLUMN CLEANUP (deferred)-----<br>\n";
			$cleanup_result = $database_updater->runColumnCleanup($classes);

			if (!empty($cleanup_result['messages'])) {
				echo implode('<br>', $cleanup_result['messages']) . "<br>\n";
			}
			foreach ($cleanup_result['warnings'] as $warning) {
				echo 'WARNING: ' . $warning . "<br>\n";
			}
			foreach ($cleanup_result['errors'] as $error) {
				echo 'ERROR: ' . $error . "<br>\n";
			}

			// The run summary and migration_log row were written before this
			// deferred step, so fold any cleanup errors back into the persisted
			// log — a failed drop must still mark the run unsuccessful.
			if (!empty($cleanup_result['errors']) && isset($migration_log)) {
				$prior_output = (string)$migration_log->get('mig_output');
				$migration_log->set('mig_output', trim($prior_output . "\n" . implode("\n", $cleanup_result['errors'])));
				$migration_log->set('mig_success', 0);
				$migration_log->save();
			}
		}

		// Step: Seed SEO page metadata inventory (enumeration).
		// Idempotent — upserts entity rows by (spm_entity_type, spm_entity_id),
		// static rows by spm_path. Includes bounded auto-cleanup.
		echo "<br>\n<strong>SEO Page Metadata Seed</strong><br>\n";
		try {
			require_once(PathHelper::getIncludePath('data/seo_page_metadata_class.php'));
			$seo_result = SeoPageMetadata::sync_inventory();
			echo sprintf("✓ SEO inventory synced: %d entity inserted, %d adopted, %d restored, %d static inserted, %d path updates, %d soft-deleted<br>\n",
				$seo_result['inserted_entity'], $seo_result['adopted_entity'], $seo_result['restored_entity'], $seo_result['inserted_static'],
				$seo_result['updated_path'], $seo_result['soft_deleted']);
			if (!empty($seo_result['errors'])) {
				foreach ($seo_result['errors'] as $err) {
					echo "  ⚠ " . htmlspecialchars($err) . "<br>\n";
				}
			}
		} catch (\Throwable $e) {
			echo "⚠️  SEO inventory seed failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
			// Non-fatal — admin can run "Scan now" from /admin/admin_seo_pages
		}

		// Step: Agent Files Template Check
		// Reconcile customer-baseline rows against the shipped template
		// (`maintenance_scripts/install_tools/default_agents_template.md`).
		// See specs/agent_files_upgrade_strategy.md for the detection rules.
		echo "<br>\n<strong>Agent Files Template Check</strong><br>\n";
		try {
			require_once(PathHelper::getIncludePath('data/agent_files_class.php'));

			list($template_content, $template_hash) = AgentFile::load_shipped_template();
			if ($template_hash === null) {
				echo "  ⚠ Template file missing or unreadable — skipping check<br>\n";
			} else {
				$baseline_rows = new MultiAgentFile(array(
					'deleted' => false,
					'name'    => AgentFile::CUSTOMER_BASELINE_NAME,
					'candidates_only' => false, // active rows only
				));
				$baseline_rows->load();

				$auto_upgraded = 0;
				$baseline_bumped = 0;
				$candidates_created = 0;
				$candidates_rolled = 0;
				$skipped_legacy = 0;
				$skipped_in_sync = 0;

				foreach ($baseline_rows as $row) {
					$row_baseline = $row->get('agf_template_baseline_hash');
					$content_hash = AgentFile::hash_content($row->get('agf_content'));

					// 1. Legacy row (no baseline tracking) — skip.
					if (!$row_baseline) {
						$skipped_legacy++;
						continue;
					}

					// 2. Template unchanged since this row's baseline.
					if ($template_hash === $row_baseline) {
						$skipped_in_sync++;
						continue;
					}

					// 3. Content already matches the new template byte-for-byte
					//    (admin pasted in the template manually). Just bump baseline.
					if ($template_hash === $content_hash) {
						$row->set('agf_template_baseline_hash', $template_hash);
						$row->save();
						$baseline_bumped++;
						continue;
					}

					// 4. Content matches baseline — admin hasn't edited.
					//    Replace content with new template; bump baseline.
					if ($content_hash === $row_baseline) {
						$row->set('agf_content', $template_content);
						$row->set('agf_template_baseline_hash', $template_hash);
						$row->save();
						$auto_upgraded++;
						continue;
					}

					// 5. Edited + new template — rolling candidate.
					$candidate = $row->current_candidate();
					if ($candidate) {
						$candidate->set('agf_content', $template_content);
						$candidate->set('agf_template_baseline_hash', $template_hash);
						$candidate->save();
						$candidates_rolled++;
					} else {
						$new = new AgentFile(NULL);
						$new->set('agf_name', 'Upgrade candidate for #' . (int)$row->key);
						$new->set('agf_target_filenames', json_encode(array()));
						$new->set('agf_content', $template_content);
						$new->set('agf_template_baseline_hash', $template_hash);
						$new->set('agf_candidate_for', (int)$row->key);
						$new->save();
						$candidates_created++;
					}
				}

				echo "✓ Agent template check: "
					. $auto_upgraded . " auto-upgraded, "
					. $candidates_created . " candidate(s) created, "
					. $candidates_rolled . " candidate(s) rolled forward, "
					. $baseline_bumped . " baseline(s) bumped, "
					. $skipped_legacy . " legacy row(s) skipped, "
					. $skipped_in_sync . " already in sync<br>\n";
			}
		} catch (\Throwable $e) {
			echo "⚠️  Agent template check failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

		// Step: Regenerate agent files (CLAUDE.md, etc.) from the database.
		// agf_agent_files is the source of truth — re-write any row that has been
		// previously flushed to disk so post-upgrade the on-disk files match the DB.
		echo "<br>\n<strong>Agent Files Regenerate</strong><br>\n";
		try {
			require_once(PathHelper::getIncludePath('data/agent_files_class.php'));

			// The code tree is root's alone (specs/read_only_tree.md), so only
			// a root run writes the files itself. Every other run queues them
			// for the root actor: a web request, and a deploy or a container
			// start, which run this script as the web user because it loads
			// plugin code (specs/no_plugin_root.md B3, B5).
			$agent_is_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
			if (!$agent_is_root && count(new MultiAgentFile(array('deleted' => false, 'written' => true))) === 0) {
				echo "  No agent file has been written to disk; nothing to regenerate.<br>\n";
			} elseif (!$agent_is_root) {
				$agent_queued_id = RootRequest::submit('write_agent_files', array(),
					php_sapi_name() === 'cli' ? 0 : (int)(SessionControl::get_instance()->get_user_id()));
				echo "  Agent files queued for the root actor (request " . htmlspecialchars($agent_queued_id) . ").<br>\n";
				if (RootRequest::actorState() !== 'present') {
					echo '  ⚠ ' . htmlspecialchars(RootRequest::actorWarning()) . "<br>\n";
				}
			} else {

			$agent_files = new MultiAgentFile(array('deleted' => false, 'written' => true));
			$agent_files->load();

			$agent_written_count = 0;
			$agent_failed_count  = 0;
			$agent_skipped_count = 0;
			foreach ($agent_files as $agent_file) {
				try {
					// Unattended context: never force. A drifted file (edited
					// on disk since the last write) is skipped, not clobbered.
					$agent_file->write_to_disk();
					$agent_written_count++;
				} catch (AgentFileDriftException $e) {
					$agent_skipped_count++;
					echo "  ⚠ Skipped agent file '" . htmlspecialchars($agent_file->get('agf_name') ?? '') . "': "
						. htmlspecialchars($e->getMessage())
						. " On-disk edits left intact — resolve via /admin/admin_agent_files.<br>\n";
				} catch (\Throwable $e) {
					$agent_failed_count++;
					echo "  ⚠ Failed to write agent file '" . htmlspecialchars($agent_file->get('agf_name') ?? '') . "': "
						. htmlspecialchars($e->getMessage()) . "<br>\n";
				}
			}

			if ($agent_written_count === 0 && $agent_failed_count === 0 && $agent_skipped_count === 0) {
				echo "✓ Agent files: nothing to write (no rows flushed to disk yet)<br>\n";
			} else {
				echo "✓ Agent files: {$agent_written_count} written"
					. ($agent_skipped_count > 0 ? ", {$agent_skipped_count} skipped (on-disk edits preserved)" : '')
					. ($agent_failed_count > 0 ? ", {$agent_failed_count} failed" : '')
					. "<br>\n";
			}

			}
		} catch (\Throwable $e) {
			echo "⚠️  Agent file regenerate failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
			// Non-fatal — core DB and plugin sync already succeeded
		}

		// Self-heal system_version from the canonical VERSION file. Keeps stg_settings
		// in sync even on publish servers that don't run upgrade.php against themselves.
		try {
			require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
			$canonical_version = LibraryFunctions::get_joinery_version();
			if ($canonical_version !== '') {
				$settings = Globalvars::get_instance();
				$current = $settings->get_setting('system_version', true, true);
				if ($current !== $canonical_version) {
					$db = DbConnector::get_instance()->get_db_link();
					// Update if row exists, insert if it doesn't.
					$q = $db->prepare("UPDATE stg_settings SET stg_value = ? WHERE stg_name = 'system_version'");
					$q->execute([$canonical_version]);
					if ($q->rowCount() === 0) {
						$q = $db->prepare("INSERT INTO stg_settings (stg_name, stg_value, stg_group_name, stg_create_time) VALUES ('system_version', ?, 'general', now())");
						$q->execute([$canonical_version]);
					}
					echo "✓ system_version synced to " . htmlspecialchars($canonical_version) . " (was " . htmlspecialchars($current ?? 'unset') . ")<br>\n";
				}
			}
		} catch (Exception $e) {
			echo "⚠️  system_version self-heal failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
		}

			// Step: Reconcile sealed secrets. Runs LAST — after plugin sync, so
			// every plugin table the reconciler inspects exists and active plugins'
			// enumerators resolve. This is the cold pass where a dead regenerable
			// secret (e.g. a missing signing key) is re-minted, and a dead operator
			// or destructive-regenerable secret is flagged for the operator. It is
			// wired here in update_database's POST-deploy chain and never into
			// upgrade.php's pre-deploy pass, which runs against the old core.
			echo "<br>\n<strong>Sealed Secret Reconcile</strong><br>\n";
			try {
				require_once(PathHelper::getIncludePath('includes/SecretReconciler.php'));
				$ssr_result = SecretReconciler::reconcile();
				echo "✓ Sealed secrets reconciled — " . htmlspecialchars($ssr_result['summary']) . "<br>\n";
				if ($ssr_result['key_mismatch']) {
					echo "  ⚠ Environment key mismatch: many secrets are dead together — this database "
						. "was very likely copied from another install. Re-enter the flagged credentials.<br>\n";
				}
			} catch (\Throwable $e) {
				echo "⚠️  Sealed secret reconcile failed: " . htmlspecialchars($e->getMessage()) . "<br>\n";
				// Non-fatal — the reconciler can be run on demand from the secrets health page.
			}

		// Show final result
		if ($overall_success) {
			echo "✅ DATABASE UPDATE SUCCESSFUL";
			if (!empty($all_warnings)) {
				echo " (with " . count($all_warnings) . " warnings)";
			}
			echo "<br>\n";
		} else {
			echo "❌ DATABASE UPDATE HAD ERRORS<br>\n";
			if ($migration_fail_count > 0) {
				echo "  - " . $migration_fail_count . " migration(s) failed<br>\n";
			}
			if (!empty($sql_output)) {
				echo "  - Database operation errors occurred<br>\n";
			}
		}
		
		return $overall_success;
	}

	// Run the database update if not included from another script
	if(!isset($noautorun)){
		$update_ok = update_database($verbose, $upgrade, $cleanup);
		// One machine-readable line for upgrade.php, which reads it into the
		// structured apply result. Only on an upgrade run, only on the CLI.
		if ($upgrade && $is_cli) {
			echo "\nUPDATE_DATABASE_RESULT: " . json_encode($GLOBALS['UPDATE_DATABASE_FACTS']) . "\n";
		}
		if($update_ok){
			echo 'Database update script successful'. "<br>\n";
			exit(0);  // SUCCESS - Standard Unix convention
		} else {
			echo 'Database update script failed'. "<br>\n";
			exit(1);  // FAILURE - Standard Unix convention
		}
	}
?>