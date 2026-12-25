<?php

/**
 * DatabaseUpdater - Abstracts database table creation and migration logic
 * 
 * This class extracts the core functionality from update_database.php to make it
 * reusable for plugin installations and system repairs.
 *
 * @version 1.12 - a private test copy never makes a table again that the site's own tree has dropped since
 * @version 1.11 - advanceSequence(): a sequence set forward to a number, for syncSequenceForward() and a plugin's install
 * @version 1.10 - schema work a page starts (plugin sync, install, activate) has no database time limits
 * @version 1.9 - isPrimaryKeyColumn() asks pg_catalog instead of information_schema, and a column whose nullability
 *                already matches its spec is not asked at all (a no-op plugin sync: ~22 s to ~4 s)
 * @version 1.8 - a character column the spec makes longer is widened on every pass, --schema-ahead included
 * @version 1.7 - a new NOT NULL column's 'will be set to NOT NULL' line is a note: it was counted as a schema
 *   change beside the column it describes (0.8.525's apply said Schema changes (2) for one column)
 * @version 1.6 - a new table whose serial column does not say is_nullable is created: its DEFAULT
 *   followed the type with no space between them ('int8DEFAULT nextval(...)'), a syntax error.
 *   The same rule for primary keys, unique constraints, indexes and foreign keys:
 *   what a verbose run looked at and left alone ('already exists', 'already correct',
 *   'Checking') is a note, so every message those steps return is a change update_database
 *   can record. A primary key added to a site that lacked one never reached the apply result.
 * @version 1.5 - a note that changes nothing (a table that already exists, a primary key's
 *   nullability left alone, the count of classes loaded) goes in `notes`, not `messages`:
 *   `messages` is what changed, and update_database records each one as a schema change.
 * @version 1.4 - `inet` is a declarable column type (an address compared as an address, IPv4 or
 *   IPv6 alike).
 * @version 1.3 - carryRenamedRows(): a migration that renames a table copies its rows with
 *   the columns the old table actually has. A fixed column map written against the newest
 *   old schema failed on a node that skipped the release that added one of those columns
 *   (the drive soak rig, 0.8.256 to 0.8.452: del_debug_email_logs had no del_message).
 * @version 1.2 - a boolean or number default that differs from the spec is set to the spec's
 *   value (upgrade and cleanup runs). Both sides have one spelling, so the difference is
 *   real, not Postgres's normalization. dev's bkt_backup_targets.bkt_mint_run_keys
 *   defaulted to true against a spec of false, left by an earlier version of the spec,
 *   and was only ever reported. String and expression defaults are still only reported.
 * @version 1.1 - a primary key that moves to another column is dropped CASCADE: a
 *   foreign key on another table that depended on it goes with it, named in the
 *   transcript, and the declared ones come back in the foreign-key step after
 *   migrations. A dependent key used to fail the swap as a schema error, which
 *   stopped every migration behind it.
 */
class DatabaseUpdater {
    
    private $dbconnector;
    private $verbose;
    private $upgrade;
    private $cleanup;
    private $unresolved_constraints = [];
    
    /**
     * Constructor
     * 
     * @param bool $verbose Show detailed output
     * @param bool $upgrade Allow data type upgrades
     * @param bool $cleanup Remove superfluous columns
     */
    public function __construct($verbose = false, $upgrade = false, $cleanup = false) {
        // A page that changes the schema waits as long as that takes: building
        // an index on a large table, or a table held by a backup's dump,
        // outlasts a page's time limits. The migrations that follow in the same
        // request have none either.
        DbConnector::lift_time_limits();
        $this->dbconnector = DbConnector::get_instance();
        $this->verbose = $verbose;
        $this->upgrade = $upgrade;
        $this->cleanup = $cleanup;
    }
    
    /**
     * Run table creation for a specific plugin only
     * 
     * @param string $plugin_name Plugin directory name
     * @return array Results with success status and messages
     */
    public function runPluginTablesOnly($plugin_name) {
        return $this->runUpdate([
            'include_plugins' => true,
            'plugin_filter' => $plugin_name
        ]);
    }
    
    /**
     * Run table creation for core system only (no plugins)
     * 
     * @return array Results with success status and messages
     */
    public function runCoreTablesOnly() {
        return $this->runUpdate(['include_plugins' => false]);
    }
    
    /**
     * Unique constraints that could not be created because of existing duplicate rows.
     * Populated by executeConstraintSql() during this run. Each entry:
     *   ['table' => string, 'columns' => string[], 'duplicates' => array]
     */
    public function getUnresolvedConstraints() {
        return $this->unresolved_constraints;
    }

    /**
     * Core database update logic
     *
     * @param array $options Update options
     * @return array Results with success status and messages
     */
    private function runUpdate($options = []) {
        $results = [
            'success' => false,
            'tables_created' => [],
            'columns_added' => [],
            'sequences_created' => [],
            'warnings' => [],
            'errors' => [],
            'messages' => []
        ];
        
        try {
            // Capture any output during class discovery (including errors)
            ob_start();
            
            // Load model classes
            $classes = LibraryFunctions::discover_model_classes(array_merge([
                'require_tablename' => true,
                'require_field_specifications' => true,
                'verbose' => $this->verbose
            ], $options));
            
            // Check if any errors were output
            $output = ob_get_clean();
            if (strpos($output, 'ERROR:') !== false) {
                $results['errors'][] = strip_tags($output);
                $results['success'] = false;
                return $results;
            }
            
            // Restore any non-error output
            if ($output && $this->verbose) {
                echo $output;
            }
            
            if ($this->verbose) {
                $results['notes'][] = 'Loaded ' . count($classes) . ' model classes';
            }
            
            $dblink = $this->dbconnector->get_db_link();
            $tables_and_columns = LibraryFunctions::get_tables_and_columns();
            
            // First pass: Create missing tables
            foreach ($classes as $class) {
                $table_result = $this->createTableIfMissing($class, $tables_and_columns, $dblink);
                $results = $this->mergeResults($results, $table_result);
            }
            
            // Refresh table information after creating new tables
            $tables_and_columns = LibraryFunctions::get_tables_and_columns();
            
            // Second pass: Add missing columns to existing tables
            foreach ($classes as $class) {
                $column_result = $this->addMissingColumns($class, $tables_and_columns, $dblink);
                $results = $this->mergeResults($results, $column_result);
            }
            
            $results['success'] = true;
            
        } catch (Exception $e) {
            $results['errors'][] = $e->getMessage();
            $results['success'] = false;
        }
        
        return $results;
    }
    
    /**
     * Create a table if it doesn't exist
     * 
     * @param string $class Model class name
     * @param array $tables_and_columns Current database structure
     * @param PDO $dblink Database connection
     * @return array Results
     */
    private function createTableIfMissing($class, $tables_and_columns, $dblink) {
        $results = [
            'tables_created' => [],
            'errors' => [],
            'messages' => []
        ];
        
        $table_name = $class::$tablename;
        $pkey_column = $class::$pkey_column;
        
        // Check if table exists
        if (isset($tables_and_columns[$table_name])) {
            if ($this->verbose) {
                $results['notes'][] = "Table {$table_name} already exists";
            }
            return $results;
        }
        
        $refused = $this->refusedInPrivateCopy($table_name, $dblink);
        if ($refused !== '') {
            $results['errors'][] = $refused;
            return $results;
        }
        
        try {
            // Create sequence for primary key
            $sequence_name = $table_name . '_' . $pkey_column . '_seq';
            $sql = "CREATE SEQUENCE IF NOT EXISTS {$sequence_name}
                    INCREMENT BY 1
                    NO MAXVALUE
                    NO MINVALUE
                    CACHE 1";
            
            $q = $dblink->prepare($sql);
            $q->execute();
            
            if ($this->verbose) {
                $results['messages'][] = "Created sequence: {$sequence_name}";
            }
            
            // Create table
            $sql = 'CREATE TABLE "public"."' . $table_name . '" (';
            
            foreach ($class::$field_specifications as $field_name => $field_specs) {
                $sql .= ' "' . $field_name . '" ' . $field_specs['type'];
                
                if (isset($field_specs['is_nullable']) && !$field_specs['is_nullable']) {
                    $sql .= ' NOT NULL ';
                }
                
                if (isset($field_specs['serial']) && $field_specs['serial']) {
                    $sql .= " DEFAULT nextval('{$sequence_name}'::regclass)";
                } elseif (isset($field_specs['default'])) {
                    // Declared defaults live in the schema too, not only in
                    // SystemBase::save()'s client-side application — raw-SQL
                    // inserts get the same value the model path gets.
                    $sql .= ' DEFAULT ' . $this->defaultToSqlLiteral($field_specs['default']);
                }
                $sql .= ', ';
            }
            
            // Remove last comma
            $sql = substr($sql, 0, -2);
            $sql .= ');';
            
            $q = $dblink->prepare($sql);
            $q->execute();
            
            // Add primary key constraint using shared method
            // Critical failure for new tables - throw exception if constraint can't be added
            if (!$this->addPrimaryKeyConstraint($table_name, $pkey_column, $dblink)) {
                throw new Exception("Failed to add primary key constraint to new table {$table_name}");
            }
            
            $results['tables_created'][] = $table_name;
            $results['messages'][] = "Created table: {$table_name}";
            
        } catch (PDOException $e) {
            $results['errors'][] = "Error creating table {$table_name}: " . $e->getMessage();
        }
        
        return $results;
    }
    
    /**
     * Why this table may not be made here, or ''. Only a private copy of the tree
     * that the test runner made has a reason (private_copy_dropped_table()); the
     * runner's lock file above the site root marks one.
     */
    private function refusedInPrivateCopy($table_name, $dblink) {
        $site_root = PathHelper::getSiteRoot();
        if (!is_file(dirname($site_root) . '/private-copy.lock')) {
            return '';
        }
        require_once(PathHelper::getIncludePath('tests/lib/private_copy.php'));
        return private_copy_dropped_table($site_root, $table_name, (string)$dblink->query('SELECT current_database()')->fetchColumn());
    }
    
    /**
     * Process all column operations including modifications
     * 
     * @param array $classes Array of model classes
     * @return array Results
     */
    /**
     * @param array $classes
     * @param bool  $include_cleanup When false, column-drop cleanup is skipped and
     *   only in-place modifications (type/length/constraint) run. Cleanup is run
     *   separately (see runColumnCleanup) AFTER migrations so a not-yet-migrated
     *   column isn't dropped before its backfill migration executes.
     */
    public function processAdvancedColumnOperations($classes, $include_cleanup = true) {
        $results = [
            'success' => true,
            'columns_modified' => [],
            'columns_dropped' => [],
            'errors' => [],
            'warnings' => [],
            'messages' => []
        ];

        try {
            $dblink = $this->dbconnector->get_db_link();
            $tables_and_columns = LibraryFunctions::get_tables_and_columns();

            foreach ($classes as $class) {
                $table_name = $class::$tablename;
                $live_table_columns = $tables_and_columns[$table_name] ?? [];

                if (empty($live_table_columns)) {
                    continue; // Skip if table doesn't exist
                }

                // Process column modifications and (optionally) cleanup
                $this->processTableColumns($class, $table_name, $dblink, $results, $include_cleanup);
            }

        } catch (Exception $e) {
            $results['success'] = false;
            $results['errors'][] = "Advanced column processing error: " . $e->getMessage();
        }

        return $results;
    }

    /**
     * Column-drop cleanup pass, isolated so it can run AFTER the migrations step.
     * Only drops columns absent from specifications; safe to run once migrations
     * have backfilled and dropped any renamed columns themselves.
     */
    public function runColumnCleanup($classes) {
        $results = [
            'success' => true,
            'columns_dropped' => [],
            'errors' => [],
            'warnings' => [],
            'messages' => []
        ];

        if (!$this->cleanup) {
            return $results;
        }

        try {
            $dblink = $this->dbconnector->get_db_link();
            $tables_and_columns = LibraryFunctions::get_tables_and_columns();

            foreach ($classes as $class) {
                $table_name = $class::$tablename;
                if (empty($tables_and_columns[$table_name] ?? [])) {
                    continue; // Skip if table doesn't exist
                }
                $live_columns = $this->getDetailedColumnInfo($table_name, $dblink);
                $field_specifications = $class::$field_specifications ?? [];
                $this->processColumnCleanup($table_name, $field_specifications, $live_columns, $dblink, $results);
            }
        } catch (Exception $e) {
            $results['success'] = false;
            $results['errors'][] = "Column cleanup error: " . $e->getMessage();
        }

        return $results;
    }

    /**
     * Process columns for a single table - handle modifications and cleanup
     */
    private function processTableColumns($class, $table_name, $dblink, &$results, $include_cleanup = true) {
        // Get detailed column information
        $live_columns = $this->getDetailedColumnInfo($table_name, $dblink);
        $field_specifications = $class::$field_specifications ?? [];

        // Handle column modifications if upgrade OR cleanup mode is enabled
        if ($this->upgrade || $this->cleanup) {
            foreach ($field_specifications as $field_name => $field_specs) {
                if (isset($live_columns[$field_name])) {
                    $this->processColumnModifications($table_name, $field_name, $field_specs, $live_columns[$field_name], $dblink, $results);
                }
            }
        }

        // A retired column (live, but absent from the specifications) is never
        // written again, so a NOT NULL on it makes the whole table
        // un-insertable — every INSERT the platform builds omits it and dies on
        // the constraint. Relax it on every run, not just cleanup: dropping the
        // column is destructive and stays cleanup-only, but the requirement to
        // supply a value the platform no longer knows about is incoherent and
        // safe to lift.
        $this->relaxRetiredColumnConstraints($table_name, $field_specifications, $live_columns, $dblink, $results);

        // Handle column cleanup if cleanup mode is enabled and not deferred
        if ($this->cleanup && $include_cleanup) {
            $this->processColumnCleanup($table_name, $field_specifications, $live_columns, $dblink, $results);
        }
    }

    /**
     * Drop NOT NULL from live columns that no longer appear in the class's
     * $field_specifications. Non-destructive (the column and its data stay) and
     * self-healing: an upgraded site that carries a retired required column
     * keeps working instead of failing every INSERT into that table.
     */
    private function relaxRetiredColumnConstraints($table_name, $field_specifications, $live_columns, $dblink, &$results) {
        if (empty($field_specifications)) {
            return; // nothing declared — the table isn't spec-managed, so no column is "retired"
        }
        foreach ($live_columns as $column_name => $column_info) {
            if (isset($field_specifications[$column_name])) {
                continue;
            }
            $nullable = strtoupper((string)($column_info['is_nullable'] ?? 'YES'));
            if ($nullable !== 'NO') {
                continue;
            }
            // A NOT NULL primary key column is structural, not drift.
            if ($this->isPrimaryKeyColumn($table_name, $column_name, $dblink)) {
                continue;
            }
            $sql = "ALTER TABLE {$table_name} ALTER COLUMN {$column_name} DROP NOT NULL";
            try {
                $q = $dblink->prepare($sql);
                $q->execute();
                $results['columns_modified'][] = "{$table_name}.{$column_name} (retired, NOT NULL relaxed)";
                $results['messages'][] = "Relaxed NOT NULL on retired column: {$table_name}.{$column_name}";
            } catch (PDOException $e) {
                $results['warnings'][] = "Could not relax NOT NULL on retired column {$table_name}.{$column_name}: " . $e->getMessage();
            }
        }
    }


    /**
     * Process potential column modifications (type changes, constraint changes)
     */
    private function processColumnModifications($table_name, $field_name, $field_specs, $live_column_info, $dblink, &$results) {
        $field_type = $field_specs['type'];
        
        // Extract base type and length
        if (preg_match('/^([a-zA-Z0-9_]+)(?:\((\d+)\))?/', $field_type, $matches)) {
            $field_without_length = $matches[1];
            $field_length = isset($matches[2]) ? (int)$matches[2] : null;
        } else {
            $field_without_length = $field_type;
            $field_length = null;
        }
        
        $is_character_type = in_array($field_without_length, ['varchar', 'char', 'text']);
        
        // Translate database type to our standard format
        ob_start();
        $live_data_type = $this->translateDataTypes($live_column_info['data_type']);
        $translation_output = ob_get_clean();
        
        // Check if translation produced an error
        if (strpos($translation_output, 'ERROR:') !== false) {
            $results['errors'][] = "Column {$table_name}.{$field_name}: " . strip_tags($translation_output);
            return; // Skip this column modification
        }
        
        // Check if we need to modify the column type
        $needs_type_change = false;
        $needs_length_change = false;
        
        if (!$this->areTypesEquivalent($live_data_type, $field_without_length)) {
            $needs_type_change = true;
        }
        
        if ($is_character_type && $field_length && $live_column_info['character_maximum_length'] != $field_length) {
            $needs_length_change = true;
        }
        
        // Perform column modification if needed
        if ($needs_type_change || $needs_length_change) {
            $sql = "ALTER TABLE {$table_name} ALTER COLUMN {$field_name} TYPE {$field_type}";
            
            try {
                $q = $dblink->prepare($sql);
                $q->execute();
                $results['columns_modified'][] = "{$table_name}.{$field_name}";
                $results['messages'][] = "Modified column type: {$table_name}.{$field_name} to {$field_type}";
            } catch (PDOException $e) {
                // Check if this is a type casting issue and if we can force it
                if (strpos($e->getMessage(), 'cannot be cast automatically') !== false) {
                    // Check if table is empty or if we should try forced conversion
                    $count_sql = "SELECT COUNT(*) as row_count FROM {$table_name}";
                    $count_q = $dblink->prepare($count_sql);
                    $count_q->execute();
                    $row_count = $count_q->fetch(PDO::FETCH_ASSOC)['row_count'];
                    
                    if ($row_count == 0) {
                        // Table is empty, we can safely force the conversion
                        try {
                            $force_sql = "ALTER TABLE {$table_name} ALTER COLUMN {$field_name} TYPE {$field_type} USING {$field_name}::{$field_type}";
                            $force_q = $dblink->prepare($force_sql);
                            $force_q->execute();
                            $results['columns_modified'][] = "{$table_name}.{$field_name}";
                            $results['messages'][] = "FORCED column type conversion: {$table_name}.{$field_name} to {$field_type} (table was empty)";
                            return; // Success, exit the method
                        } catch (PDOException $force_e) {
                            // Even forced conversion failed
                            $current_type = $live_column_info['data_type'] ?? 'unknown';
                            $results['errors'][] = "CRITICAL: Could not force column conversion {$table_name}.{$field_name} from {$current_type} to {$field_type} even with empty table: " . $force_e->getMessage();
                            return;
                        }
                    } else {
                        // Table has data - this is a critical error that must be fixed before deployment
                        $current_type = $live_column_info['data_type'] ?? 'unknown';
                        $results['errors'][] = "CRITICAL: Could not modify column {$table_name}.{$field_name} from {$current_type} to {$field_type}: Cannot cast automatically and table contains {$row_count} rows. This datatype mismatch will cause application crashes. Manual intervention required - run: ALTER TABLE {$table_name} ALTER COLUMN {$field_name} TYPE {$field_type} USING {$field_name}::{$field_type};";
                        return;
                    }
                }
                
                // Other type of error - treat as critical
                $error_message = $e->getMessage();
                $error_message = str_replace('ERROR:', 'PostgreSQL says:', $error_message);
                $current_type = $live_column_info['data_type'] ?? 'unknown';
                $results['errors'][] = "CRITICAL: Could not modify column {$table_name}.{$field_name} from {$current_type} to {$field_type}: " . $error_message . " This datatype mismatch could cause application crashes.";
            }
        }
        
        // Handle nullable constraint changes
        $spec_nullable = !isset($field_specs['is_nullable']) || $field_specs['is_nullable'];
        $live_nullable = ($live_column_info['is_nullable'] == 'YES');
        
        // Skip nullable constraint changes for primary key columns
        // Primary keys must always be NOT NULL and cannot be modified. Asked
        // only when spec and table differ: with nothing to change there is
        // nothing to skip, and this ran once per column on every sync.
        if ($spec_nullable != $live_nullable && $this->isPrimaryKeyColumn($table_name, $field_name, $dblink)) {
            if ($this->verbose) {
                $results['notes'][] = "Skipping nullable constraint change for primary key column: {$table_name}.{$field_name}";
            }
        } elseif ($spec_nullable != $live_nullable) {
            if ($spec_nullable) {
                // Remove NOT NULL constraint
                $sql = "ALTER TABLE {$table_name} ALTER COLUMN {$field_name} DROP NOT NULL";
            } else {
                // Add NOT NULL constraint - but first check for NULL values
                $null_check_sql = "SELECT COUNT(*) as null_count FROM {$table_name} WHERE {$field_name} IS NULL";
                try {
                    $null_q = $dblink->prepare($null_check_sql);
                    $null_q->execute();
                    $null_result = $null_q->fetch(PDO::FETCH_ASSOC);
                    $null_count = $null_result['null_count'];

                    if ($null_count > 0) {
                        // Try to backfill from the declared default. Spec defaults
                        // are plain PHP values ('local', false, 0, 'now()') because
                        // SystemBase::save() applies them to new rows directly;
                        // this backfill is the one SQL consumer, so the SQL
                        // rendering happens here. Only attempt the backfill if a
                        // default is declared — otherwise we have no safe value.
                        $declared_default = $field_specs['default'] ?? null;
                        if ($declared_default !== null && $declared_default !== '') {
                            $sql_default = $this->defaultToSqlLiteral($declared_default);
                            $backfill_sql = "UPDATE {$table_name} SET {$field_name} = {$sql_default} WHERE {$field_name} IS NULL";
                            try {
                                $backfill_q = $dblink->prepare($backfill_sql);
                                $backfill_q->execute();
                                $backfilled = $backfill_q->rowCount();
                                $results['messages'][] = "Backfilled {$backfilled} NULL row(s) in {$table_name}.{$field_name} with default {$sql_default} before adding NOT NULL constraint";
                            } catch (PDOException $e) {
                                $results['warnings'][] = "Cannot add NOT NULL constraint to {$table_name}.{$field_name}: column contains {$null_count} NULL values; backfill from declared default failed: " . $e->getMessage();
                                return;
                            }
                        } else {
                            $results['warnings'][] = "Cannot add NOT NULL constraint to {$table_name}.{$field_name}: column contains {$null_count} NULL values and no default is declared in field_specifications";
                            return;
                        }
                    }
                } catch (PDOException $e) {
                    $results['warnings'][] = "Could not check for NULL values in {$table_name}.{$field_name}: " . $e->getMessage();
                    return; // Skip this constraint modification
                }

                $sql = "ALTER TABLE {$table_name} ALTER COLUMN {$field_name} SET NOT NULL";
            }
            
            try {
                $q = $dblink->prepare($sql);
                $q->execute();
                $results['columns_modified'][] = "{$table_name}.{$field_name} (nullable constraint)";
                $results['messages'][] = "Modified nullable constraint: {$table_name}.{$field_name}";
            } catch (PDOException $e) {
                $results['warnings'][] = "Could not modify nullable constraint for {$table_name}.{$field_name}: " . $e->getMessage();
            }
        }

        // Reconcile a declared default. One the database is missing is set. A
        // boolean or number default that differs is set to the spec's value:
        // both sides have one spelling, so the difference is real. A string or
        // expression default that differs is warned about, never rewritten
        // (comparing Postgres's normalized default expressions against PHP
        // literals is fragile — fail toward inaction). A live default with no
        // spec counterpart is hand-managed legacy and left alone silently.
        // Dropping defaults is out of scope.
        if (isset($field_specs['default']) && empty($field_specs['serial'])) {
            $sql_default = $this->defaultToSqlLiteral($field_specs['default']);
            $live_default = $live_column_info['column_default'] ?? null;
            if ($live_default === null) {
                $sql = "ALTER TABLE {$table_name} ALTER COLUMN {$field_name} SET DEFAULT {$sql_default}";
                try {
                    $q = $dblink->prepare($sql);
                    $q->execute();
                    $results['columns_modified'][] = "{$table_name}.{$field_name} (default)";
                    $results['messages'][] = "Set missing column default: {$table_name}.{$field_name} DEFAULT {$sql_default}";
                } catch (PDOException $e) {
                    $results['warnings'][] = "Could not set default for {$table_name}.{$field_name}: " . $e->getMessage();
                }
            } elseif (($live_scalar = $this->plainScalarDefault($field_specs['default'], $live_default)) !== null) {
                // A boolean or number on both sides: compared exactly, and the
                // spec's value wins, as it does for every other column property.
                if ($live_scalar !== $sql_default) {
                    $sql = "ALTER TABLE {$table_name} ALTER COLUMN {$field_name} SET DEFAULT {$sql_default}";
                    try {
                        $q = $dblink->prepare($sql);
                        $q->execute();
                        $results['columns_modified'][] = "{$table_name}.{$field_name} (default)";
                        $results['messages'][] = "Changed column default: {$table_name}.{$field_name} DEFAULT {$sql_default} (was {$live_default})";
                    } catch (PDOException $e) {
                        $results['warnings'][] = "Could not change default for {$table_name}.{$field_name}: " . $e->getMessage();
                    }
                }
            } else {
                // Loose equivalence to avoid false drift warnings: Postgres
                // normalizes ('confirmed'::character varying, NOW() -> now(),
                // '0' -> 0 on numeric columns), so match case-insensitively
                // with and without the literal's quotes before calling it drift.
                $live_lower = strtolower($live_default);
                $matches = strpos($live_lower, strtolower($sql_default)) !== false
                    || strpos($live_lower, strtolower(trim($sql_default, "'"))) !== false;
                if (!$matches) {
                    $results['warnings'][] = "Column default drift (not changed): {$table_name}.{$field_name} is {$live_default}, field_specifications declares {$sql_default}";
                }
            }
        }
    }

    /**
     * Clean up columns that don't exist in specifications
     * CRITICAL SAFETY: Never drop primary key columns
     */
    private function processColumnCleanup($table_name, $field_specifications, $live_columns, $dblink, &$results) {
        foreach ($live_columns as $column_name => $column_info) {
            if (!isset($field_specifications[$column_name])) {
                // SAFETY CHECK: Never drop primary key columns
                if ($this->isPrimaryKeyColumn($table_name, $column_name, $dblink)) {
                    $results['warnings'][] = "SAFETY: Skipped dropping primary key column {$table_name}.{$column_name}";
                    continue;
                }
                
                // Column exists in database but not in specifications - safe to drop
                $sql = "ALTER TABLE {$table_name} DROP COLUMN {$column_name}";
                
                try {
                    $q = $dblink->prepare($sql);
                    $q->execute();
                    $results['columns_dropped'][] = "{$table_name}.{$column_name}";
                    $results['messages'][] = "Dropped obsolete column: {$table_name}.{$column_name}";
                } catch (PDOException $e) {
                    $results['warnings'][] = "Could not drop column {$table_name}.{$column_name}: " . $e->getMessage();
                }
            }
        }
    }
    
    /**
     * Check if a column is a primary key column
     * CRITICAL SAFETY METHOD: Prevents accidental deletion of primary keys
     */
    private function isPrimaryKeyColumn($table_name, $column_name, $dblink) {
        // pg_catalog, not information_schema: asked once per column on every
        // sync and deploy, and the information_schema views cost ~4 ms a call
        // (2,454 calls made a no-op plugin sync spend ~10 s here).
        $sql = "SELECT 1 FROM pg_index i
                JOIN pg_class c ON c.oid = i.indrelid
                JOIN pg_namespace n ON n.oid = c.relnamespace
                JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
                WHERE c.relname = ?
                  AND n.nspname = 'public'
                  AND i.indisprimary
                  AND a.attname = ?";
        
        try {
            $q = $dblink->prepare($sql);
            $q->execute([$table_name, $column_name]);
            return $q->rowCount() > 0;
        } catch (PDOException $e) {
            // If we can't determine, err on the side of caution
            if ($this->verbose) {
                echo "Error checking primary key status for {$table_name}.{$column_name}: " . $e->getMessage() . "\n";
            }
            return true; // Assume it's a primary key to prevent dropping
        }
    }
    

    /**
     * Get detailed column information for a table
     */
    private function getDetailedColumnInfo($table_name, $dblink) {
        $sql = "SELECT column_name, data_type, character_maximum_length, is_nullable, column_default
                FROM information_schema.columns
                WHERE table_name = ? AND table_schema = 'public'";
        
        try {
            $q = $dblink->prepare($sql);
            $q->execute([$table_name]);
            $columns = [];
            
            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                $columns[$row['column_name']] = $row;
            }
            
            return $columns;
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error getting column info for {$table_name}: " . $e->getMessage() . "\n";
            }
            return [];
        }
    }
    
    /**
     * Add missing columns and validate existing columns
     * 
     * @param string $class Model class name
     * @param array $tables_and_columns Current database structure
     * @param PDO $dblink Database connection
     * @return array Results
     */
    private function addMissingColumns($class, $tables_and_columns, $dblink) {
        $results = [
            'columns_added' => [],
            'sequences_created' => [],
            'warnings' => [],
            'errors' => [],
            'messages' => [],
            'notes' => []
        ];
        
        $table_name = $class::$tablename;
        $pkey_column = $class::$pkey_column;
        $live_table_columns = $tables_and_columns[$table_name] ?? [];
        
        if (empty($live_table_columns)) {
            // Table doesn't exist, skip column checking
            return $results;
        }
        
        try {
            // Get detailed column information
            $sql = "SELECT column_name, data_type, character_maximum_length, is_nullable
                    FROM information_schema.columns
                    WHERE table_name = ?";
            $q = $dblink->prepare($sql);
            $q->execute([$table_name]);
            $existing_columns = $q->fetchAll(PDO::FETCH_ASSOC);
            
            // Index columns by name for easy lookup
            $live_column_info = [];
            foreach ($existing_columns as $col) {
                $live_column_info[$col['column_name']] = $col;
            }
            
            $existing_column_names = array_keys($live_column_info);
            
            // Check each field specification
            foreach ($class::$field_specifications as $field_name => $field_specs) {
                if (!in_array($field_name, $existing_column_names)) {
                    // Add missing column
                    $this->addMissingColumn($table_name, $field_name, $field_specs, $dblink, $results);
                } elseif (!$this->widenCharacterColumn($table_name, $field_name, $field_specs, $live_column_info[$field_name], $dblink, $results)) {
                    // Validate existing column
                    $this->validateExistingColumn($table_name, $field_name, $field_specs, $live_column_info[$field_name], $results, $dblink);
                }
                
                // Handle sequence creation for serial fields
                if (isset($field_specs['serial']) && $field_specs['serial']) {
                    $this->ensureSequenceExists($table_name, $pkey_column, $field_name, $dblink, $results);
                }
            }
            
        } catch (PDOException $e) {
            $results['errors'][] = "Error processing columns for {$table_name}: " . $e->getMessage();
        }
        
        return $results;
    }
    
    /**
     * Widen a character column the spec makes longer: a varchar(n) to a longer
     * varchar or to text. Older code still serving writes only what fit before,
     * and PostgreSQL makes the change without rewriting the table, so it runs on
     * every pass, --schema-ahead included: new code that writes a longer value
     * (a sealed secret where plain text was) finds the room from its first
     * request, not after the full run that follows the swap.
     *
     * @return bool True when the column was widened.
     */
    private function widenCharacterColumn($table_name, $field_name, $field_specs, $live_column, $dblink, &$results) {
        if (!preg_match('/^(varchar|text)(?:\((\d+)\))?$/i', trim((string)$field_specs['type']), $m)) {
            return false;
        }
        if (($live_column['data_type'] ?? '') !== 'character varying' || $live_column['character_maximum_length'] === null) {
            return false;
        }
        $live_length = (int)$live_column['character_maximum_length'];
        $to_text = strtolower($m[1]) === 'text';
        $spec_length = isset($m[2]) ? (int)$m[2] : null;
        if (!$to_text && ($spec_length === null || $spec_length <= $live_length)) {
            return false;
        }
        $type = $to_text ? 'text' : "varchar({$spec_length})";
        try {
            $dblink->exec("ALTER TABLE \"{$table_name}\" ALTER COLUMN \"{$field_name}\" TYPE {$type}");
        } catch (PDOException $e) {
            $results['errors'][] = "Could not widen {$table_name}.{$field_name} to {$type}: " . $e->getMessage();
            return true;
        }
        $results['messages'][] = "Widened column: {$table_name}.{$field_name} from varchar({$live_length}) to {$type}";
        return true;
    }

    /**
     * The live default rendered the way defaultToSqlLiteral() renders the
     * spec's, when both are plain booleans or numbers; NULL otherwise, so
     * the caller falls back to reporting. Postgres writes a boolean default as
     * true/false, and a number as 5, '5'::numeric or (-1)::integer.
     */
    private function plainScalarDefault($spec_default, $live_default) {
        $live = trim((string)$live_default);
        if (is_bool($spec_default)) {
            return preg_match('/^(true|false)$/i', $live) ? strtolower($live) : null;
        }
        if (is_int($spec_default) || is_float($spec_default)) {
            if (preg_match("/^\\(?'?(-?\\d+(?:\\.\\d+)?)'?\\)?(?:::[a-z ]+(?:\\(\\d+(?:,\\d+)?\\))?)?$/i", $live, $m)) {
                return ((float)$m[1] == (float)$spec_default) ? $this->defaultToSqlLiteral($spec_default) : $m[1];
            }
        }
        return null;
    }

    /**
     * Render a field-spec default (a plain PHP value: 'local', false, 0,
     * 'now()') as an SQL literal for the NULL backfill. Spec defaults are
     * PHP-form because SystemBase::save() applies them to new rows verbatim —
     * an SQL-quoted spec value would be stored WITH its quote characters and
     * never match equality filters. Bare SQL function calls (now(),
     * CURRENT_TIMESTAMP) pass through unquoted; strings are single-quoted
     * with '' escaping; booleans and numbers render as SQL literals.
     */
    private function defaultToSqlLiteral($value) {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        $str = (string)$value;
        if (preg_match('/^[A-Za-z_]+\(\)$/', $str) || strtoupper($str) === 'CURRENT_TIMESTAMP') {
            return $str;
        }
        return "'" . str_replace("'", "''", $str) . "'";
    }

    /**
     * Add a missing column to a table
     * Adds columns as nullable initially - NOT NULL constraints handled by processAdvancedColumnOperations()
     */
    private function addMissingColumn($table_name, $field_name, $field_specs, $dblink, &$results) {
        try {
            // Add column as nullable to avoid constraint violations on existing tables
            // NOT NULL constraints will be handled by processAdvancedColumnOperations() when --upgrade flag is used
            $sql = 'ALTER TABLE "public"."' . $table_name . '" ADD COLUMN "' . $field_name . '" ' . $field_specs['type'];
            if (isset($field_specs['default'])) {
                // Postgres applies ADD COLUMN ... DEFAULT to existing rows
                // itself, so raw-SQL writers that predate the column keep
                // working without waiting for an --upgrade backfill.
                $sql .= ' DEFAULT ' . $this->defaultToSqlLiteral($field_specs['default']);
            }

            $q = $dblink->prepare($sql);
            $q->execute();
            
            $results['columns_added'][] = "{$table_name}.{$field_name}";
            $results['messages'][] = "Added column: {$table_name}.{$field_name}";
            
            // What happens to it later is a note, not a change: the NOT NULL is
            // recorded as a change when processAdvancedColumnOperations() sets it.
            if (isset($field_specs['is_nullable']) && !$field_specs['is_nullable']) {
                $results['notes'][] = "Note: {$table_name}.{$field_name} will be set to NOT NULL during advanced operations (use --upgrade flag)";
            }
            
        } catch (PDOException $e) {
            $results['errors'][] = "Error adding column {$table_name}.{$field_name}: " . $e->getMessage();
        }
    }
    
    /**
     * Validate an existing column against specifications
     */
    private function validateExistingColumn($table_name, $field_name, $field_specs, $live_column_info, &$results, $dblink = null) {
        $field_type = $field_specs['type'];
        
        // Extract base type and length for comparison
        if (preg_match('/^([a-zA-Z0-9_]+)(?:\((\d+)\))?/', $field_type, $matches)) {
            $field_without_length = $matches[1];
            $field_length = isset($matches[2]) ? (int)$matches[2] : null;
        } else {
            $field_without_length = $field_type;
            $field_length = null;
        }
        
        // Translate database type to our standard format
        ob_start();
        $live_data_type = $this->translateDataTypes($live_column_info['data_type']);
        $translation_output = ob_get_clean();
        
        // Check if translation produced an error
        if (strpos($translation_output, 'ERROR:') !== false) {
            $results['errors'][] = "Column {$table_name}.{$field_name}: " . strip_tags($translation_output);
            return; // Skip this column
        }
        
        // Check data type mismatch (considering PostgreSQL type aliases)
        if (!$this->areTypesEquivalent($live_data_type, $field_without_length)) {
            $results['warnings'][] = "Data type mismatch on {$table_name}.{$field_name} (live: {$live_data_type} <-> spec: {$field_without_length})";
        }
        
        // Check character length for text fields
        $is_character_type = in_array($field_without_length, ['varchar', 'char', 'text']);
        if ($is_character_type && $field_length) {
            if (!$live_column_info['character_maximum_length']) {
                $results['warnings'][] = "Model specifies max length {$field_length} but database column has no length limit on {$table_name}.{$field_name}";
            } elseif ($live_column_info['character_maximum_length'] != $field_length) {
                $results['warnings'][] = "Max character length mismatch on {$table_name}.{$field_name} (live: {$live_column_info['character_maximum_length']} <-> spec: {$field_length})";
            }
        } elseif ($is_character_type && !$field_length && $live_column_info['character_maximum_length']) {
            $results['warnings'][] = "Database has length limit {$live_column_info['character_maximum_length']} but model specifies no length limit on {$table_name}.{$field_name}";
        }
        
        // Check nullable constraint. Primary keys must be NOT NULL by definition,
        // so any spec saying otherwise is a spec defect, not a real drift — and
        // serial=true implies a PK that the live DB will keep NOT NULL. Skip both
        // here so we don't emit false-positive warnings (matches the modify path).
        $spec_nullable = !isset($field_specs['is_nullable']) || $field_specs['is_nullable'];
        $live_nullable = ($live_column_info['is_nullable'] == 'YES');
        $is_serial = !empty($field_specs['serial']);

        if ($spec_nullable != $live_nullable
            && !$is_serial
            && !($dblink && $this->isPrimaryKeyColumn($table_name, $field_name, $dblink))
        ) {
            if ($spec_nullable) {
                $results['warnings'][] = "Column {$table_name}.{$field_name} should allow NULL but currently has NOT NULL constraint";
            } else {
                $results['warnings'][] = "Column {$table_name}.{$field_name} should have NOT NULL constraint but currently allows NULL";
            }
        }
    }
    
    /**
     * Ensure sequence exists for serial fields
     */
    private function ensureSequenceExists($table_name, $pkey_column, $field_name, $dblink, &$results) {
        try {
            $sequence_name = $table_name . '_' . $pkey_column . '_seq';
            
            // Check if sequence already exists
            $sql = "SELECT 1 FROM information_schema.sequences WHERE sequence_name = ?";
            $q = $dblink->prepare($sql);
            $q->execute([$sequence_name]);
            
            if (!$q->fetch()) {
                // Get current max value for sequence start
                $sql = "SELECT COALESCE(MAX({$field_name}), 0) + 1 as start_val FROM {$table_name}";
                $q = $dblink->prepare($sql);
                $q->execute();
                $row = $q->fetch(PDO::FETCH_ASSOC);
                $start_val = $row['start_val'] ?: 1;
                
                // Create sequence
                $sql = "CREATE SEQUENCE {$sequence_name} START WITH {$start_val} INCREMENT BY 1 NO MAXVALUE NO MINVALUE CACHE 1";
                $q = $dblink->prepare($sql);
                $q->execute();
                
                // Set column default
                $sql = "ALTER TABLE {$table_name} ALTER COLUMN {$field_name} SET DEFAULT nextval('{$sequence_name}'::regclass)";
                $q = $dblink->prepare($sql);
                $q->execute();
                
                $results['sequences_created'][] = $sequence_name;
                $results['messages'][] = "Created sequence: {$sequence_name}";
            }
            
        } catch (PDOException $e) {
            $results['errors'][] = "Error managing sequence for {$table_name}.{$field_name}: " . $e->getMessage();
        }
    }
    
    /**
     * Merge results from multiple operations
     * 
     * @param array $target Target results array
     * @param array $source Source results array
     * @return array Merged results
     */
    private function mergeResults($target, $source) {
        foreach (['tables_created', 'columns_added', 'sequences_created', 'warnings', 'errors', 'messages', 'notes'] as $key) {
            if (isset($source[$key])) {
                $target[$key] = array_merge($target[$key] ?? [], $source[$key]);
            }
        }
        return $target;
    }
    
    /**
     * Manage unique constraints for all tables
     * 
     * @param array $classes Array of model classes
     * @return array Results
     */
    public function manageUniqueConstraints($classes) {
        $results = [
            'success' => true,
            'constraints_added' => [],
            'constraints_removed' => [],
            'errors' => [],
            'messages' => [],
            'notes' => []
        ];

        try {
            $dblink = $this->dbconnector->get_db_link();

            foreach ($classes as $class) {
                $table = $class::$tablename;

                // Add missing constraints in every mode. A plain run creates
                // new tables, and withholding their declared unique
                // constraints leaves at-most-once enforced only in the model
                // layer with nothing in the output saying so. Adding is safe
                // to attempt anywhere: a table whose data blocks a constraint
                // is reported in the unresolved-drift summary, not failed.
                $this->addMissingConstraints($class, $table, $dblink, $results);

                // Remove obsolete constraints (cleanup mode only)
                if ($this->cleanup) {
                    $this->removeObsoleteConstraints($class, $table, $dblink, $results);
                }
            }
            
        } catch (Exception $e) {
            $results['success'] = false;
            $results['errors'][] = "Constraint management error: " . $e->getMessage();
        }
        
        return $results;
    }
    
    /**
     * The predicate that scopes uniqueness to live rows on a soft-deletable
     * table — the same exclusion SystemBase::check_for_duplicate() applies, so
     * the database constraint and the application pre-check agree about
     * whether a soft-deleted row still occupies its values.
     *
     * @return string|null NULL when the table has no soft-delete column.
     */
    private function softDeletePredicate($class) {
        if (!isset($class::$field_specifications) || !isset($class::$prefix)) {
            return null;
        }
        $prefix = $class::$prefix;
        if (isset($class::$field_specifications[$prefix . '_delete_time'])) {
            return $prefix . '_delete_time IS NULL';
        }
        if (isset($class::$field_specifications[$prefix . '_is_deleted'])) {
            return '(' . $prefix . '_is_deleted IS NULL OR ' . $prefix . '_is_deleted = FALSE)';
        }
        return null;
    }

    /**
     * Add missing unique constraints for a table.
     *
     * Soft-deletable tables are handled by manageIndexes() instead: their
     * unique/unique_with declarations materialize as PARTIAL unique indexes
     * (unique among live rows), because a plain UNIQUE constraint would refuse
     * delete-then-recreate with the same values — a collision the pre-check
     * deliberately does not report. Here that means: skip adding the full
     * constraint, and drop any existing one so the partial index can take
     * over within the same run (constraints sync before indexes).
     */
    private function addMissingConstraints($class, $table, $dblink, &$results) {
        if (!isset($class::$field_specifications)) {
            return;
        }

        $soft_predicate = $this->softDeletePredicate($class);

        foreach ($class::$field_specifications as $field => $spec) {
            if ($soft_predicate !== null && (!empty($spec['unique']) || isset($spec['unique_with']))) {
                $fields = isset($spec['unique_with'])
                    ? array_merge(array($field), $spec['unique_with'])
                    : array($field);
                if (!empty($spec['unique']) && isset($spec['unique_with'])) {
                    // Both declared on one field: handle each set below.
                    $this->replaceConstraintWithPartialIndex($class, $table, array($field), $dblink, $results);
                    $this->replaceConstraintWithPartialIndex($class, $table, $fields, $dblink, $results);
                } else {
                    $this->replaceConstraintWithPartialIndex($class, $table, $fields, $dblink, $results);
                }
                continue;
            }
            // Single field unique constraints
            if (isset($spec['unique']) && $spec['unique']) {
                $constraint_name = $this->generateOptimalConstraintName($table, [$field], 'unique');
                
                // Check if constraint exists by name first
                if (!$this->constraintExists($constraint_name, $dblink)) {
                    // Also check for existing constraint by column structure (handles truncated names)
                    $existing_constraint = $this->findExistingConstraintByColumns($table, [$field], $dblink, 'UNIQUE');
                    if ($existing_constraint) {
                        if ($this->verbose) {
                            $results['notes'][] = "Unique constraint already exists with different name: $existing_constraint";
                        }
                        // Don't add - constraint already exists with different name
                    } else {
                        // No existing constraint found - safe to add
                        $sql = "ALTER TABLE $table ADD CONSTRAINT $constraint_name UNIQUE ($field)";
                        if ($this->executeConstraintSql($sql, $dblink, $table, [$field])) {
                            $results['constraints_added'][] = $constraint_name;
                            $results['messages'][] = "Added unique constraint: $constraint_name";
                        } else {
                            $results['warnings'][] = "Unique constraint skipped for $constraint_name due to duplicate values";
                        }
                    }
                } elseif ($this->verbose) {
                    $results['notes'][] = "Unique constraint already exists: $constraint_name";
                }
            }
            
            // Composite unique constraints
            if (isset($spec['unique_with'])) {
                $fields = array_merge(array($field), $spec['unique_with']);
                $constraint_name = $this->generateOptimalConstraintName($table, $fields, 'unique');
                
                // Check if constraint exists by name first
                if (!$this->constraintExists($constraint_name, $dblink)) {
                    // Also check for existing constraint by column structure (handles truncated names)
                    $existing_constraint = $this->findExistingConstraintByColumns($table, $fields, $dblink, 'UNIQUE');
                    if ($existing_constraint) {
                        if ($this->verbose) {
                            $results['notes'][] = "Composite unique constraint already exists with different name: $existing_constraint";
                        }
                        // Don't add - constraint already exists with different name
                    } else {
                        // No existing constraint found - safe to add
                        $columns = implode(', ', $fields);
                        $sql = "ALTER TABLE $table ADD CONSTRAINT $constraint_name UNIQUE ($columns)";
                        if ($this->executeConstraintSql($sql, $dblink, $table, $fields)) {
                            $results['constraints_added'][] = $constraint_name;
                            $results['messages'][] = "Added composite unique constraint: $constraint_name";
                        } else {
                            $results['warnings'][] = "Unique constraint skipped for $constraint_name due to duplicate values";
                        }
                    }
                } elseif ($this->verbose) {
                    $results['notes'][] = "Composite unique constraint already exists: $constraint_name";
                }
            }
        }
    }
    
    /**
     * On a soft-deletable table, retire the full UNIQUE constraint covering
     * $fields so the partial unique index (created by manageIndexes in the
     * same run) becomes the only enforcer. Idempotent: nothing to drop means
     * nothing happens.
     */
    private function replaceConstraintWithPartialIndex($class, $table, $fields, $dblink, &$results) {
        $constraint_name = $this->generateOptimalConstraintName($table, $fields, 'unique');
        $existing = null;
        if ($this->constraintExists($constraint_name, $dblink)) {
            $existing = $constraint_name;
        } else {
            $existing = $this->findExistingConstraintByColumns($table, $fields, $dblink, 'UNIQUE');
        }
        if (!$existing) {
            return;
        }
        $sql = "ALTER TABLE $table DROP CONSTRAINT $existing";
        if ($this->executeConstraintSql($sql, $dblink)) {
            $results['constraints_removed'][] = $existing;
            $results['messages'][] = "Replaced full unique constraint $existing with a partial unique index (unique among live rows)";
        } else {
            $results['errors'][] = "Failed to drop constraint $existing (superseded by partial unique index)";
        }
    }

    /**
     * Remove obsolete constraints from a table
     */
    private function removeObsoleteConstraints($class, $table, $dblink, &$results) {
        $existing_constraints = $this->getTableUniqueConstraints($table, $dblink);
        $expected_constraints = $this->getExpectedUniqueConstraints($class);
        
        foreach ($existing_constraints as $constraint_name) {
            if (!in_array($constraint_name, $expected_constraints)) {
                $sql = "ALTER TABLE $table DROP CONSTRAINT $constraint_name";
                if ($this->executeConstraintSql($sql, $dblink)) {
                    $results['constraints_removed'][] = $constraint_name;
                    $results['messages'][] = "Removed obsolete unique constraint: $constraint_name";
                } else {
                    $results['errors'][] = "Failed to remove constraint: $constraint_name";
                }
            }
        }
    }
    
    /**
     * Check if a constraint exists
     */
    private function constraintExists($constraint_name, $dblink) {
        $sql = "SELECT 1 FROM information_schema.table_constraints 
                WHERE constraint_name = :constraint_name 
                AND table_schema = 'public'";
        try {
            $q = $dblink->prepare($sql);
            $q->bindValue(':constraint_name', $constraint_name, PDO::PARAM_STR);
            $q->execute();
            return $q->rowCount() > 0;
        } catch(PDOException $e) {
            if ($this->verbose) {
                echo "Error checking constraint existence: " . $e->getMessage() . "\n";
            }
            return false;
        }
    }
    
    /**
     * Check for duplicate values in unique constraint columns
     * 
     * @param string $table_name Table name
     * @param array $columns Array of column names for the unique constraint
     * @param PDO $dblink Database connection
     * @return array Array with 'has_duplicates' boolean and 'duplicates' array
     */
    private function checkForDuplicateUniqueConstraintValues($table_name, $columns, $dblink, $predicate = null) {
        $result = [
            'has_duplicates' => false,
            'duplicates' => []
        ];
        
        try {
            // Build GROUP BY / SELECT for multiple columns. Exclude rows where
            // any unique-constraint column is NULL — Postgres's default UNIQUE
            // constraint treats NULLs as distinct (multiple NULL rows are legal),
            // so flagging them as duplicates here is a false positive that blocks
            // constraint creation Postgres would have accepted.
            $group_columns = [];
            $not_null_clauses = [];
            foreach ($columns as $column) {
                $group_columns[] = $column;
                $not_null_clauses[] = "{$column} IS NOT NULL";
            }
            $group_clause = implode(', ', $group_columns);
            $where_clause = implode(' AND ', $not_null_clauses);

            // Scope the check to a partial predicate when one is present, so a
            // partial UNIQUE index ("unique among active rows") is validated only
            // against the rows it actually constrains.
            if ($predicate !== null && trim($predicate) !== '') {
                $where_clause .= " AND (" . $predicate . ")";
            }

            // Concatenated representation for display
            $concat_columns = [];
            foreach ($columns as $column) {
                $concat_columns[] = "CAST({$column} AS TEXT)";
            }
            $concat_clause = implode(" || '|' || ", $concat_columns);

            $sql = "SELECT {$concat_clause} as combined_value, COUNT(*) as count
                    FROM {$table_name}
                    WHERE {$where_clause}
                    GROUP BY {$group_clause}
                    HAVING COUNT(*) > 1
                    ORDER BY COUNT(*) DESC";
            
            if ($this->verbose) {
                echo "Checking for duplicate values in unique constraint on {$table_name}(" . implode(', ', $columns) . ")<br>\n";
            }
            
            $q = $dblink->prepare($sql);
            $q->execute();
            
            $duplicates = $q->fetchAll(PDO::FETCH_ASSOC);
            
            if (!empty($duplicates)) {
                $result['has_duplicates'] = true;
                foreach ($duplicates as $duplicate) {
                    $result['duplicates'][$duplicate['combined_value']] = $duplicate['count'];
                }
            }
            
            if ($this->verbose && !$result['has_duplicates']) {
                echo "No duplicate values found in unique constraint columns<br>\n";
            }
            
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error checking for unique constraint duplicates in {$table_name}: " . $e->getMessage() . "<br>\n";
            }
            // If we can't check for duplicates, assume there might be some to be safe
            $result['has_duplicates'] = true;
            $result['duplicates']['UNKNOWN'] = 'Error checking for duplicates';
        }
        
        return $result;
    }
    
    /**
     * Execute constraint SQL with error handling and duplicate checking
     */
    private function executeConstraintSql($sql, $dblink, $table_name = null, $columns = null, $constraint_type = 'unique') {
        // If we have table and column info, check for duplicates first
        if ($table_name && $columns && strpos($sql, 'UNIQUE') !== false) {
            $duplicate_info = $this->checkForDuplicateUniqueConstraintValues($table_name, $columns, $dblink);
            
            if ($duplicate_info['has_duplicates']) {
                // Display clear warning for unique constraint duplicates
                echo "<br>⚠️  UNIQUE CONSTRAINT WARNING<br>";
                echo "═══════════════════════════════════════════════════════════════════════════════<br>";
                echo "Table: {$table_name}<br>";
                echo "Columns: " . implode(', ', $columns) . "<br>";
                echo "Issue: Duplicate values found - cannot create unique constraint<br>";
                echo "<br>";
                echo "Duplicate values detected:<br>";
                
                foreach ($duplicate_info['duplicates'] as $value => $count) {
                    if ($value === 'UNKNOWN') {
                        echo "  • {$duplicate_info['duplicates'][$value]}<br>";
                    } else {
                        // Parse the combined value back into readable format
                        $parts = explode('|', $value);
                        if (count($parts) == count($columns)) {
                            $readable_parts = [];
                            for ($i = 0; $i < count($columns); $i++) {
                                $readable_parts[] = $columns[$i] . "='" . $parts[$i] . "'";
                            }
                            echo "  • Values (" . implode(', ', $readable_parts) . "): {$count} occurrences<br>";
                        } else {
                            echo "  • Value '{$value}': {$count} occurrences<br>";
                        }
                    }
                }
                
                echo "<br>";
                echo "Action: Unique constraint creation skipped<br>";
                echo "Resolution: Deduplicate the rows above, then re-run update_database to create the constraint.<br>";
                echo "Impact: ON CONFLICT (...) DO UPDATE on these columns will fail until the constraint exists.<br>";
                echo "═══════════════════════════════════════════════════════════════════════════════<br>";
                echo "<br>";

                $this->unresolved_constraints[] = [
                    'table'      => $table_name,
                    'columns'    => $columns,
                    'duplicates' => $duplicate_info['duplicates'],
                ];

                // Return false: the constraint was NOT added. Callers route this to the
                // warnings collection so it surfaces in update_database.php's final summary.
                return false;
            }
        }
        
        try {
            if ($this->verbose) {
                echo "Executing: $sql<br>\n";
            }
            $q = $dblink->prepare($sql);
            $q->execute();
            return true;
        } catch(PDOException $e) {
            if ($this->verbose) {
                echo "Error: " . $e->getMessage() . "<br>\n";
            }
            return false;
        }
    }
    
    /**
     * Get existing unique constraints for a table
     */
    private function getTableUniqueConstraints($table, $dblink) {
        $sql = "SELECT constraint_name FROM information_schema.table_constraints 
                WHERE table_name = :table_name 
                AND table_schema = 'public'
                AND constraint_type = 'UNIQUE'";
        try {
            $q = $dblink->prepare($sql);
            $q->bindValue(':table_name', $table, PDO::PARAM_STR);
            $q->execute();
            return $q->fetchAll(PDO::FETCH_COLUMN);
        } catch(PDOException $e) {
            if ($this->verbose) {
                echo "Error getting table constraints: " . $e->getMessage() . "\n";
            }
            return array();
        }
    }
    
    /**
     * Check if two PostgreSQL types are equivalent
     * Handles common aliases like int/int4/integer, int8/bigint, etc.
     */
    private function areTypesEquivalent($type1, $type2) {
        // Direct match
        if ($type1 === $type2) {
            return true;
        }
        
        // Define equivalent type groups
        $equivalents = [
            ['int', 'int4', 'integer'],
            ['int8', 'bigint'],
            ['int2', 'smallint'],
            ['varchar', 'character varying'],
            ['char', 'character'],
            ['bool', 'boolean'],
            ['timestamp', 'timestamp without time zone'],
            ['timestamptz', 'timestamp with time zone'],
            ['json', 'jsonb'],  // json and jsonb are considered equivalent for our purposes
            ['decimal', 'numeric'],  // decimal is a Postgres alias for numeric
        ];
        
        // Check if both types belong to the same equivalence group
        foreach ($equivalents as $group) {
            if (in_array($type1, $group) && in_array($type2, $group)) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Get expected unique constraints from field_specifications
     */
    private function getExpectedUniqueConstraints($class) {
        $constraints = array();
        $table = $class::$tablename;

        // Soft-deletable tables enforce uniqueness via partial unique indexes
        // (see addMissingConstraints) — no table constraints are expected.
        if ($this->softDeletePredicate($class) !== null) {
            return $constraints;
        }

        if (isset($class::$field_specifications)) {
            foreach ($class::$field_specifications as $field => $spec) {
                if (isset($spec['unique']) && $spec['unique']) {
                    $constraints[] = $this->generateOptimalConstraintName($table, [$field], 'unique');
                }
                
                if (isset($spec['unique_with'])) {
                    $fields = array_merge(array($field), $spec['unique_with']);
                    $constraints[] = $this->generateOptimalConstraintName($table, $fields, 'unique');
                }
            }
        }

        return $constraints;
    }

    // ===================================================================
    // Declarative index management
    //
    // Parallels the unique-constraint machinery above. A developer declares
    // an index on a data class — field-level `'index' => true` /
    // `'index_with' => [...]` for plain btree, or the table-level
    // `$index_specifications` array for method overrides, partial predicates,
    // expression columns, and scoped-unique indexes. This step creates the
    // missing ones and (cleanup mode only) drops the ones it manages that are
    // no longer declared.
    //
    // The deterministic index name is a COMPLETE fingerprint of the index
    // definition (columns + order, method, predicate, uniqueness). Any change
    // to a definition therefore yields a different name and is handled as
    // create-new + drop-old — there is deliberately no in-place recreate path.
    // ===================================================================

    /**
     * Reconcile declarative indexes for the given model classes.
     *
     * Create missing when cleanup||upgrade; drop obsolete only when cleanup —
     * identical flag gating to manageUniqueConstraints().
     */
    public function manageIndexes($classes) {
        $results = [
            'success' => true,
            'indexes_added' => [],
            'indexes_removed' => [],
            'warnings' => [],
            'errors' => [],
            'messages' => [],
            'notes' => []
        ];

        try {
            $dblink = $this->dbconnector->get_db_link();

            foreach ($classes as $class) {
                $table = $class::$tablename;

                if ($this->cleanup || $this->upgrade) {
                    $this->addMissingIndexes($class, $table, $dblink, $results);
                }

                if ($this->cleanup) {
                    $this->removeObsoleteIndexes($class, $table, $dblink, $results);
                }
            }
        } catch (Exception $e) {
            $results['success'] = false;
            $results['errors'][] = "Index management error: " . $e->getMessage();
        }

        return $results;
    }

    /**
     * Create any expected index that does not already exist.
     */
    private function addMissingIndexes($class, $table, $dblink, &$results) {
        foreach ($this->getExpectedIndexes($class) as $idx) {
            // The fingerprinted name is the primary idempotency guard.
            if ($this->indexExists($idx['name'], $dblink)) {
                if ($this->verbose) {
                    $results['notes'][] = "Index already exists: {$idx['name']}";
                }
                continue;
            }

            // Structural dedupe — only for plain btree indexes (no predicate, no
            // expression columns). Suppresses creation when an equivalent index
            // already exists under a different (e.g. hand-made) name. Partial and
            // expression indexes are deduped by fingerprinted name only.
            if (!$idx['is_expression'] && $idx['where'] === null && $idx['method'] === 'btree') {
                $existing = $this->findExistingIndexByColumns($table, $idx['columns'], $idx['unique'], $dblink);
                if ($existing) {
                    if ($this->verbose) {
                        $results['notes'][] = "Equivalent index already exists under different name: $existing";
                    }
                    continue;
                }
            }

            // Unique indexes: skip (never fail) if the data can't satisfy them,
            // scoped by the partial predicate when present.
            if ($idx['unique']) {
                $dup = $this->checkForDuplicateUniqueConstraintValues($table, $idx['columns'], $dblink, $idx['where']);
                if ($dup['has_duplicates']) {
                    $results['warnings'][] = "Unique index skipped for {$idx['name']} due to duplicate values";
                    continue;
                }
            }

            $unique_kw = $idx['unique'] ? 'UNIQUE ' : '';
            $cols_sql = implode(', ', $idx['columns']);
            $where_sql = ($idx['where'] !== null) ? ' WHERE ' . $idx['where'] : '';
            $sql = "CREATE {$unique_kw}INDEX {$idx['name']} ON {$table} USING {$idx['method']} ({$cols_sql}){$where_sql}";

            if ($this->executeIndexSql($sql, $dblink)) {
                $results['indexes_added'][] = $idx['name'];
                $results['messages'][] = "Added index: {$idx['name']}";
            } else {
                $results['errors'][] = "Failed to create index: {$idx['name']}";
            }
        }
    }

    /**
     * Drop system-managed indexes that are no longer declared (cleanup only).
     *
     * Only considers an index droppable when all three safety filters hold:
     *   1. Its name carries the reserved _idx / _uidx suffix (we authored it).
     *   2. It does not back a constraint and is not a primary key.
     *   3. It is not in the current expected set for the class.
     */
    private function removeObsoleteIndexes($class, $table, $dblink, &$results) {
        $expected_names = array_column($this->getExpectedIndexes($class), 'name');

        foreach ($this->getDroppableManagedIndexes($table, $dblink) as $index_name) {
            if (in_array($index_name, $expected_names)) {
                continue;
            }
            $sql = "DROP INDEX IF EXISTS " . $index_name;
            if ($this->executeIndexSql($sql, $dblink)) {
                $results['indexes_removed'][] = $index_name;
                $results['messages'][] = "Removed obsolete index: $index_name";
            } else {
                $results['errors'][] = "Failed to remove index: $index_name";
            }
        }
    }

    /**
     * Build the expected index set for a class from both declaration surfaces.
     *
     * Returns a list of definition arrays:
     *   ['name','columns','method','where','unique','is_expression']
     */
    private function getExpectedIndexes($class) {
        $table = $class::$tablename;
        $expected = [];

        // Field-level shorthand: 'index' => true / 'index_with' => [...]
        $soft_predicate = $this->softDeletePredicate($class);
        if (isset($class::$field_specifications)) {
            foreach ($class::$field_specifications as $field => $spec) {
                if (isset($spec['index']) && $spec['index']) {
                    $expected[] = $this->buildIndexDefinition($table, [$field], 'btree', null, false);
                }
                if (isset($spec['index_with'])) {
                    $columns = array_merge([$field], $spec['index_with']);
                    $expected[] = $this->buildIndexDefinition($table, $columns, 'btree', null, false);
                }
                // On a soft-deletable table, unique/unique_with materialize as
                // partial unique indexes — unique among live rows, matching
                // check_for_duplicate() — instead of full table constraints.
                if ($soft_predicate !== null) {
                    if (!empty($spec['unique'])) {
                        $expected[] = $this->buildIndexDefinition($table, [$field], 'btree', $soft_predicate, true);
                    }
                    if (isset($spec['unique_with'])) {
                        $columns = array_merge([$field], $spec['unique_with']);
                        $expected[] = $this->buildIndexDefinition($table, $columns, 'btree', $soft_predicate, true);
                    }
                }
            }
        }

        // Table-level block: advanced cases (method/predicate/expression/scoped-unique)
        if (isset($class::$index_specifications) && is_array($class::$index_specifications)) {
            foreach ($class::$index_specifications as $entry) {
                if (empty($entry['columns']) || !is_array($entry['columns'])) {
                    continue;
                }
                $method = isset($entry['method']) ? strtolower($entry['method']) : 'btree';
                $where  = (isset($entry['where']) && trim($entry['where']) !== '') ? trim($entry['where']) : null;
                $unique = !empty($entry['unique']);
                $expected[] = $this->buildIndexDefinition($table, $entry['columns'], $method, $where, $unique);
            }
        }

        return $expected;
    }

    /**
     * Assemble a single expected-index definition, computing its fingerprint name.
     */
    private function buildIndexDefinition($table, $columns, $method, $where, $unique) {
        $is_expression = false;
        foreach ($columns as $col) {
            if ($this->isIndexExpression($col)) {
                $is_expression = true;
                break;
            }
        }

        return [
            'name'          => $this->generateIndexName($table, $columns, $method, $where, $unique),
            'columns'       => $columns,
            'method'        => $method,
            'where'         => $where,
            'unique'        => $unique,
            'is_expression' => $is_expression,
        ];
    }

    /**
     * A column entry is an expression (not a bare column name) when it contains
     * anything beyond identifier characters — e.g. LOWER(usr_email).
     */
    private function isIndexExpression($col) {
        return !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $col);
    }

    /**
     * Whitespace-collapse a SQL fragment so names hash stably across reformatting.
     */
    private function normalizeIndexFragment($fragment) {
        return trim(preg_replace('/\s+/', ' ', (string)$fragment));
    }

    /**
     * Deterministic, 63-char-safe, fingerprinting index name.
     *
     * Plain btree (no predicate, no method override, no expression columns) reuses
     * generateOptimalConstraintName() with the idx/uidx type token. Anything
     * carrying a predicate or non-default method folds a short discriminator hash
     * into the type token (e.g. ..._a1b2_idx). Expression columns never thread
     * their raw text through the abbreviation path — they derive the whole name
     * from a sanitized hash token instead.
     */
    private function generateIndexName($table, $columns, $method, $where, $unique) {
        $method = $method ?: 'btree';
        $base   = $unique ? 'uidx' : 'idx';

        $has_expression = false;
        foreach ($columns as $col) {
            if ($this->isIndexExpression($col)) {
                $has_expression = true;
                break;
            }
        }

        $has_discriminator = ($where !== null && $where !== '') || ($method !== 'btree');

        if (!$has_expression) {
            if ($has_discriminator) {
                $disc = substr(md5($method . '|' . $this->normalizeIndexFragment($where)), 0, 4);
                $type = $disc . '_' . $base;
            } else {
                $type = $base;
            }
            return $this->generateOptimalConstraintName($table, $columns, $type);
        }

        // Expression path: hash the full normalized fingerprint, never the raw column.
        $fingerprint = strtolower($this->normalizeIndexFragment(implode('|', $columns)))
                     . '|' . $method . '|' . $this->normalizeIndexFragment($where);
        $hash = substr(md5($fingerprint), 0, 8);

        $name = $table . '_' . $hash . '_' . $base;
        if (strlen($name) > 63) {
            $available = 63 - (1 + strlen($hash) + 1 + strlen($base));
            $name = substr($table, 0, max(1, $available)) . '_' . $hash . '_' . $base;
        }
        return $name;
    }

    /**
     * Does an index with this exact name exist in the public schema?
     */
    private function indexExists($index_name, $dblink) {
        $sql = "SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND indexname = :name";
        try {
            $q = $dblink->prepare($sql);
            $q->bindValue(':name', $index_name, PDO::PARAM_STR);
            $q->execute();
            return $q->rowCount() > 0;
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error checking index existence: " . $e->getMessage() . "\n";
            }
            return false;
        }
    }

    /**
     * Find a plain btree index matching these columns IN ORDER, method btree,
     * matching uniqueness, and non-partial / non-expression — under any name.
     *
     * Unlike findExistingConstraintByColumns(), this is ORDER-SENSITIVE: an index
     * on (a, b) is not the index on (b, a). Predicates are never compared here
     * (partial/expression indexes dedupe by name only), so the match is exact.
     */
    private function findExistingIndexByColumns($table, $columns, $unique, $dblink) {
        $sql = "SELECT ic.relname AS index_name,
                       (SELECT array_agg(a.attname ORDER BY k.ord)
                          FROM unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord)
                          JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
                       ) AS cols
                FROM pg_index i
                JOIN pg_class ic ON ic.oid = i.indexrelid
                JOIN pg_class tc ON tc.oid = i.indrelid
                JOIN pg_namespace n ON n.oid = tc.relnamespace
                JOIN pg_am am ON am.oid = ic.relam
                WHERE tc.relname = :table
                  AND n.nspname = 'public'
                  AND i.indpred IS NULL
                  AND i.indexprs IS NULL
                  AND am.amname = 'btree'
                  AND i.indisprimary = false
                  AND i.indisunique = :unique";
        try {
            $q = $dblink->prepare($sql);
            $q->bindValue(':table', $table, PDO::PARAM_STR);
            $q->bindValue(':unique', $unique, PDO::PARAM_BOOL);
            $q->execute();

            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                $existing_columns = explode(',', trim($row['cols'], '{}'));
                $existing_columns = array_map(function ($c) {
                    return trim($c, '"');
                }, $existing_columns);

                // Order-sensitive exact match.
                if ($existing_columns === array_values($columns)) {
                    return $row['index_name'];
                }
            }
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error finding existing index by columns: " . $e->getMessage() . "\n";
            }
        }

        return null;
    }

    /**
     * Enumerate this table's indexes that the system is allowed to drop:
     * reserved suffix, not backing a constraint, not a primary key.
     */
    private function getDroppableManagedIndexes($table, $dblink) {
        $sql = "SELECT ic.relname AS index_name
                FROM pg_index i
                JOIN pg_class ic ON ic.oid = i.indexrelid
                JOIN pg_class tc ON tc.oid = i.indrelid
                JOIN pg_namespace n ON n.oid = tc.relnamespace
                WHERE tc.relname = :table
                  AND n.nspname = 'public'
                  AND i.indisprimary = false
                  AND ic.relname ~ '_(idx|uidx)$'
                  AND NOT EXISTS (
                      SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid
                  )";
        try {
            $q = $dblink->prepare($sql);
            $q->bindValue(':table', $table, PDO::PARAM_STR);
            $q->execute();
            return $q->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error enumerating managed indexes: " . $e->getMessage() . "\n";
            }
            return [];
        }
    }

    /**
     * Execute an index DDL statement. Plain prepare/execute — unlike
     * executeConstraintSql(), no UNIQUE duplicate pre-check (the caller already
     * runs a predicate-scoped check for unique indexes).
     */
    private function executeIndexSql($sql, $dblink) {
        try {
            if ($this->verbose) {
                echo "Executing: $sql<br>\n";
            }
            $q = $dblink->prepare($sql);
            $q->execute();
            return true;
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error: " . $e->getMessage() . "<br>\n";
            }
            return false;
        }
    }

    /**
     * Manage declared foreign-key constraints for all classes.
     *
     * A field spec may declare a DB-level foreign key:
     *
     *   'uew_uev_user_encryption_vault_id' => array('type'=>'int8', 'is_nullable'=>false,
     *       'foreign_key'=>array('table'=>'uev_user_encryption_vaults',
     *                            'column'=>'uev_user_encryption_vault_id',
     *                            'on_delete'=>'CASCADE')),
     *
     * The declaration is the single source of truth: a missing constraint is
     * created, and an existing constraint whose referenced table/column or
     * ON DELETE action differs is dropped and recreated to match. Orphan child
     * rows BLOCK creation with a loud error — a silently skipped constraint is
     * indistinguishable from an enforced one, which is exactly the failure mode
     * this mechanism exists to prevent.
     *
     * The DB constraint is the integrity backstop that holds under raw SQL,
     * crashed processes, and killed test runs; the PHP deletion doctrine
     * ($foreign_key_actions) remains the authority for business-logic deletes.
     *
     * @param array $classes Model class names
     * @return array Results
     */
    public function manageForeignKeys($classes) {
        $results = [
            'success' => true,
            'constraints_added' => [],
            'constraints_replaced' => [],
            'errors' => [],
            'warnings' => [],
            'messages' => [],
            'notes' => []
        ];

        try {
            $dblink = $this->dbconnector->get_db_link();

            foreach ($classes as $class) {
                if (!isset($class::$field_specifications) || !isset($class::$tablename)) {
                    continue;
                }
                $table = $class::$tablename;

                foreach ($class::$field_specifications as $field => $spec) {
                    if (empty($spec['foreign_key'])) {
                        continue;
                    }
                    $fk = $spec['foreign_key'];
                    if (empty($fk['table']) || empty($fk['column'])) {
                        $results['success'] = false;
                        $results['errors'][] = "{$table}.{$field}: foreign_key spec requires 'table' and 'column'";
                        continue;
                    }
                    $on_delete = strtoupper(trim($fk['on_delete'] ?? 'RESTRICT'));
                    if (!in_array($on_delete, ['CASCADE', 'SET NULL', 'RESTRICT', 'NO ACTION'], true)) {
                        $results['success'] = false;
                        $results['errors'][] = "{$table}.{$field}: unsupported on_delete '{$on_delete}'";
                        continue;
                    }
                    $this->ensureForeignKey($table, $field, $fk['table'], $fk['column'], $on_delete, $dblink, $results);
                }
            }
        } catch (Exception $e) {
            $results['success'] = false;
            $results['errors'][] = "Foreign key management error: " . $e->getMessage();
        }

        return $results;
    }

    /**
     * Ensure one declared single-column foreign key exists and matches its spec.
     */
    private function ensureForeignKey($table, $field, $ref_table, $ref_column, $on_delete, $dblink, &$results) {
        $existing = $this->getExistingForeignKey($table, $field, $dblink);

        if ($existing) {
            $matches = ($existing['ref_table'] === $ref_table)
                && ($existing['ref_column'] === $ref_column)
                && ($existing['on_delete'] === $on_delete);
            if ($matches) {
                if ($this->verbose) {
                    $results['notes'][] = "Foreign key already correct: {$existing['name']} on {$table}.{$field}";
                }
                return;
            }
            // Mismatched declaration wins: drop and recreate.
            try {
                $q = $dblink->prepare("ALTER TABLE {$table} DROP CONSTRAINT \"{$existing['name']}\"");
                $q->execute();
            } catch (PDOException $e) {
                $results['success'] = false;
                $results['errors'][] = "Could not drop mismatched foreign key {$existing['name']} on {$table}.{$field}: " . $e->getMessage();
                return;
            }
            $results['messages'][] = "Dropped mismatched foreign key {$existing['name']} on {$table}.{$field} "
                . "(was → {$existing['ref_table']}.{$existing['ref_column']} ON DELETE {$existing['on_delete']})";
        }

        // Orphan children make constraint creation impossible. Report them as a
        // hard, loud error — never skip silently.
        $orphans = $this->countForeignKeyOrphans($table, $field, $ref_table, $ref_column, $dblink);
        if ($orphans === null) {
            $results['success'] = false;
            $results['errors'][] = "Could not check {$table}.{$field} for orphans; foreign key not created";
            return;
        }
        if ($orphans > 0) {
            echo "<br>⚠️  FOREIGN KEY BLOCKED — ORPHAN ROWS<br>";
            echo "═══════════════════════════════════════════════════════════════════════════════<br>";
            echo "Table: {$table}.{$field} → {$ref_table}.{$ref_column}<br>";
            echo "Issue: {$orphans} row(s) reference a parent that does not exist<br>";
            echo "Action: foreign key NOT created — referential integrity is NOT enforced on this table<br>";
            echo "Resolution: delete or re-point the orphan rows, then re-run update_database:<br>";
            echo "  SELECT * FROM {$table} c WHERE c.{$field} IS NOT NULL AND NOT EXISTS "
                . "(SELECT 1 FROM {$ref_table} p WHERE p.{$ref_column} = c.{$field});<br>";
            echo "═══════════════════════════════════════════════════════════════════════════════<br><br>";
            $results['success'] = false;
            $results['errors'][] = "Foreign key on {$table}.{$field} blocked by {$orphans} orphan row(s)";
            return;
        }

        $name = $this->foreignKeyConstraintName($table, $field);
        $sql = "ALTER TABLE {$table} ADD CONSTRAINT \"{$name}\" FOREIGN KEY ({$field}) "
            . "REFERENCES {$ref_table} ({$ref_column}) ON DELETE {$on_delete}";
        try {
            if ($this->verbose) {
                echo "Executing: $sql<br>\n";
            }
            $q = $dblink->prepare($sql);
            $q->execute();
            $key = $existing ? 'constraints_replaced' : 'constraints_added';
            $results[$key][] = $name;
            $results['messages'][] = "Added foreign key: {$name} ({$table}.{$field} → {$ref_table}.{$ref_column} ON DELETE {$on_delete})";
        } catch (PDOException $e) {
            $results['success'] = false;
            $results['errors'][] = "Failed to add foreign key {$name} on {$table}.{$field}: " . $e->getMessage();
        }
    }

    /**
     * The existing single-column FK on ($table, $column), or null.
     * Returns ['name', 'ref_table', 'ref_column', 'on_delete'].
     */
    private function getExistingForeignKey($table, $column, $dblink) {
        $sql = "SELECT c.conname AS name,
                       ref.relname AS ref_table,
                       ratt.attname AS ref_column,
                       CASE c.confdeltype
                           WHEN 'c' THEN 'CASCADE'
                           WHEN 'n' THEN 'SET NULL'
                           WHEN 'r' THEN 'RESTRICT'
                           WHEN 'd' THEN 'SET DEFAULT'
                           ELSE 'NO ACTION'
                       END AS on_delete
                FROM pg_constraint c
                JOIN pg_class t    ON t.oid = c.conrelid
                JOIN pg_attribute att  ON att.attrelid = t.oid AND att.attnum = c.conkey[1]
                JOIN pg_class ref  ON ref.oid = c.confrelid
                JOIN pg_attribute ratt ON ratt.attrelid = ref.oid AND ratt.attnum = c.confkey[1]
                WHERE c.contype = 'f'
                  AND array_length(c.conkey, 1) = 1
                  AND t.relname = :table
                  AND att.attname = :column";
        try {
            $q = $dblink->prepare($sql);
            $q->bindValue(':table', $table, PDO::PARAM_STR);
            $q->bindValue(':column', $column, PDO::PARAM_STR);
            $q->execute();
            $row = $q->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error checking foreign key on {$table}.{$column}: " . $e->getMessage() . "<br>\n";
            }
            return null;
        }
    }

    /**
     * Count child rows whose non-null FK value has no parent. Null on query error.
     */
    private function countForeignKeyOrphans($table, $field, $ref_table, $ref_column, $dblink) {
        $sql = "SELECT count(*) FROM {$table} c
                WHERE c.{$field} IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM {$ref_table} p WHERE p.{$ref_column} = c.{$field})";
        try {
            $q = $dblink->prepare($sql);
            $q->execute();
            return (int)$q->fetchColumn();
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error counting orphans for {$table}.{$field}: " . $e->getMessage() . "<br>\n";
            }
            return null;
        }
    }

    /**
     * A deterministic constraint name that fits Postgres's 63-char identifier
     * limit. Field names carry their table prefix, so the short forms stay
     * unique; detection is by (table, column) anyway, never by name.
     */
    private function foreignKeyConstraintName($table, $field) {
        $name = 'fk_' . $table . '_' . $field;
        if (strlen($name) > 63) {
            $name = 'fk_' . $field;
        }
        if (strlen($name) > 63) {
            $name = 'fk_' . substr($field, 0, 47) . '_' . substr(md5($table . '.' . $field), 0, 8);
        }
        return $name;
    }

    /**
     * Forward-only sequence sync — THE one way any code path may adjust a
     * serial sequence. Advances the sequence when it is behind MAX(pkey) (the
     * legitimate case after an import with explicit IDs) and NEVER moves it
     * backwards: a primary key, once allocated, is never reallocated. Rewinding
     * a sequence over deleted rows re-attaches any orphaned references the old
     * IDs left behind — for security-sensitive tables that is a data-integrity
     * hazard, not a hygiene issue.
     *
     * @param string $sequence_name e.g. 'usr_users_usr_user_id_seq'
     * @param string $table_name
     * @param string $pkey_column
     * @param PDO    $dblink
     * @param bool   $apply  false = report only (dry run)
     * @return array ['current'=>int, 'is_called'=>bool, 'max'=>int, 'behind'=>bool, 'advanced'=>bool]
     * @throws PDOException on unreadable sequence/table
     */
    public static function syncSequenceForward($sequence_name, $table_name, $pkey_column, $dblink, $apply = true) {
        $q = $dblink->prepare("SELECT last_value, is_called FROM {$sequence_name}");
        $q->execute();
        $seq = $q->fetch(PDO::FETCH_ASSOC);
        $current = (int)$seq['last_value'];
        $is_called = ($seq['is_called'] === true || $seq['is_called'] === 't' || $seq['is_called'] === 1);

        $q = $dblink->prepare("SELECT COALESCE(MAX({$pkey_column}), 0) FROM {$table_name}");
        $q->execute();
        $max = (int)$q->fetchColumn();

        // is_called=false means the NEXT nextval() returns last_value itself,
        // so the sequence is behind whenever max >= last_value in that state.
        $behind = $is_called ? ($max > $current) : ($max >= $current && $max > 0);
        $advanced = $behind && $apply && self::advanceSequence($sequence_name, $max, $dblink);

        return ['current' => $current, 'is_called' => $is_called, 'max' => $max, 'behind' => $behind, 'advanced' => $advanced];
    }

    /**
     * Set a sequence forward so that the next number it gives is above $number;
     * one already there or past it is left alone, never moved backwards.
     * syncSequenceForward() goes on from the numbers in a table; this goes on
     * from a number the caller knows was given (a plugin's note, PluginInstallIdentity).
     *
     * @return bool whether it moved
     */
    public static function advanceSequence(string $sequence_name, int $number, $dblink): bool {
        $q = $dblink->prepare("SELECT setval(:seq, :val, true) FROM {$sequence_name}
            WHERE CASE WHEN is_called THEN last_value < :given ELSE last_value <= :given END AND :given > 0");
        $q->bindValue(':seq', $sequence_name, PDO::PARAM_STR);
        $q->bindValue(':val', $number, PDO::PARAM_INT);
        $q->bindValue(':given', $number, PDO::PARAM_INT);
        $q->execute();
        return $q->fetchColumn() !== false;
    }

    /**
     * Copy a renamed table's rows into its successor, id for id.
     *
     * $columns maps old column => new column, primary key first. Only the
     * mapped columns the old table actually has are carried: a node that
     * skipped the release adding one of them has an older shape of the old
     * table, and the column map is written against the newest. A column it
     * lacks is left at its default in the new table. The primary key is
     * required -- without it the rows cannot keep their ids.
     *
     * Rows whose id the new table already holds are skipped, so a migration
     * that died part-way can run again.
     *
     * @return int rows copied
     * @throws Exception when the old table lacks the primary key column
     */
    public static function carryRenamedRows(PDO $db, string $old_table, string $new_table, array $columns): int {
        $q = $db->prepare(
            "SELECT column_name FROM information_schema.columns
              WHERE table_schema = 'public' AND table_name = :t");
        $q->execute(array(':t' => $old_table));
        $present = array_flip($q->fetchAll(PDO::FETCH_COLUMN));
        $old_pkey = array_key_first($columns);
        if (!isset($present[$old_pkey])) {
            throw new Exception("{$old_table} has no {$old_pkey}; its rows cannot be carried with their ids");
        }
        $new_pkey = $columns[$old_pkey];
        $carried = array_intersect_key($columns, $present);
        $old_cols = implode(', ', array_keys($carried));
        $new_cols = implode(', ', array_values($carried));
        return (int)$db->exec(
            "INSERT INTO {$new_table} ({$new_cols})
             SELECT {$old_cols} FROM {$old_table}
              WHERE {$old_pkey} NOT IN (SELECT {$new_pkey} FROM {$new_table})");
    }

    /**
     * Fix primary key constraints for all model classes
     * 
     * Error handling: Batch operation that logs errors and continues processing
     * - Does not throw exceptions (non-critical operation)
     * - Returns success=false if any fixes failed
     * - Attempts to fix all tables even if some fail
     * 
     * @param array $classes Array of model classes to check
     * @return array Results with success status and messages
     */
    public function fixPrimaryKeys($classes) {
        $results = [
            'success' => true,
            'fixed' => [],
            'warnings' => [],
            'errors' => [],
            'messages' => [],
            'notes' => []
        ];
        
        $dblink = $this->dbconnector->get_db_link();
        
        // Get all tables and columns info (using improved LibraryFunctions method)
        $tables_and_columns = LibraryFunctions::get_tables_and_columns();
        
        foreach ($classes as $class) {
            try {
                $table_name = $class::$tablename;
                $expected_pkey = $class::$pkey_column;
                
                if ($this->verbose) {
                    $results['notes'][] = "Checking primary key for {$class} ({$table_name}.{$expected_pkey})";
                }
                
                // Check if table exists (using existing pattern)
                if (!isset($tables_and_columns[$table_name])) {
                    $results['warnings'][] = "Table '{$table_name}' does not exist for model {$class}";
                    continue;
                }
                
                // Get detailed column info (using existing method)
                $column_info = $this->getDetailedColumnInfo($table_name, $dblink);
                
                // Check if primary key column exists
                if (!isset($column_info[$expected_pkey])) {
                    $results['warnings'][] = "Primary key column '{$expected_pkey}' missing from table '{$table_name}'";
                    continue;
                }
                
                // Check if column is actually set as primary key (using existing method)
                if (!$this->isPrimaryKeyColumn($table_name, $expected_pkey, $dblink)) {
                    // First, clean up NULL values in the primary key column if needed
                    if ($this->cleanupNullPrimaryKeyValues($class, $table_name, $expected_pkey, $dblink, $results)) {
                        // Use shared method to add/fix the primary key
                        // Note: addPrimaryKeyConstraint now handles duplicates internally and returns true even when skipped
                        if ($this->addPrimaryKeyConstraint($table_name, $expected_pkey, $dblink)) {
                            // Check if this was actually fixed or just skipped due to duplicates
                            // Re-check if primary key was actually added
                            if ($this->isPrimaryKeyColumn($table_name, $expected_pkey, $dblink)) {
                                $results['fixed'][] = "{$table_name}.{$expected_pkey}";
                                $results['messages'][] = "FIXED: Added primary key constraint to {$table_name}.{$expected_pkey}";
                            } else {
                                // Was skipped due to duplicates - this is expected and not an error
                                $results['warnings'][] = "Primary key constraint skipped for {$table_name}.{$expected_pkey} due to duplicate values";
                            }
                        } else {
                            $results['errors'][] = "Failed to add primary key constraint to {$table_name}.{$expected_pkey}";
                            $results['success'] = false;
                            // Continue processing other tables
                        }
                    } else {
                        $results['errors'][] = "Failed to cleanup NULL values in {$table_name}.{$expected_pkey} - cannot add primary key";
                        $results['success'] = false;
                    }
                } else {
                    if ($this->verbose) {
                        $results['notes'][] = "OK: {$table_name}.{$expected_pkey} already has primary key constraint";
                    }
                }
                
            } catch (Exception $e) {
                $results['errors'][] = "Error processing {$class}: " . $e->getMessage();
                $results['success'] = false;
            }
        }
        
        return $results;
    }
    
    /**
     * Add primary key constraint to a table
     * Used by both table creation and primary key fixing
     * 
     * Error handling: Returns true/false to let callers decide how to handle failures
     * - Table creation will throw exception on false (critical failure)
     * - Batch fixing will log error and continue (non-critical)
     * 
     * @param string $table_name Table name
     * @param string $pkey_column Primary key column name
     * @param PDO $dblink Database connection
     * @return bool Success status
     */
    private function addPrimaryKeyConstraint($table_name, $pkey_column, $dblink) {
        try {
            // FIRST: Check for duplicate values that would prevent primary key creation
            $duplicate_info = $this->checkForDuplicatePrimaryKeyValues($table_name, $pkey_column, $dblink);
            
            if ($duplicate_info['has_duplicates']) {
                // Log duplicates as clear warnings but don't fail
                echo "<br>⚠️  PRIMARY KEY CONSTRAINT WARNING<br>";
                echo "═══════════════════════════════════════════════════════════════════════════════<br>";
                echo "Table: {$table_name}<br>";
                echo "Column: {$pkey_column}<br>";
                echo "Issue: Duplicate values found - cannot create primary key constraint<br>";
                echo "<br>";
                echo "Duplicate values detected:<br>";
                
                foreach ($duplicate_info['duplicates'] as $value => $count) {
                    if ($value === '') {
                        echo "  • NULL values: {$count} occurrences<br>";
                    } elseif ($value === 'UNKNOWN') {
                        echo "  • {$duplicate_info['duplicates'][$value]}<br>";
                    } else {
                        echo "  • Value '{$value}': {$count} occurrences<br>";
                    }
                }
                
                echo "<br>";
                echo "Action: Primary key constraint creation skipped<br>";
                echo "Impact: Database will continue to function normally<br>";
                echo "═══════════════════════════════════════════════════════════════════════════════<br>";
                echo "<br>";
                
                // Don't attempt to add the constraint, but return true to not fail the overall operation
                // Primary key constraints are not essential for database functioning
                return true; // Return success to continue processing
            }
            
            // Check if any primary key already exists
            $check_sql = "SELECT constraint_name FROM information_schema.table_constraints 
                          WHERE table_name = ? 
                            AND table_schema = 'public' 
                            AND constraint_type = 'PRIMARY KEY'";
            
            $q = $dblink->prepare($check_sql);
            $q->execute([$table_name]);
            $existing_pk = $q->fetch(PDO::FETCH_ASSOC);
            
            if ($existing_pk) {
                // Drop existing primary key first (for fix scenarios)
                // Note: Can't parameterize constraint name in DROP CONSTRAINT
                $constraint_name = $existing_pk['constraint_name'];
                // Validate constraint name to prevent injection (block obviously malicious characters)
                // PostgreSQL allows many characters in quoted identifiers, but block dangerous ones
                // Block: semicolon, quotes, comment markers, null bytes
                if (preg_match('/[;\'"\\\\-]{2}|\/\*|\*\/|\\x00/', $constraint_name)) {
                    throw new PDOException("Invalid constraint name - contains potentially malicious characters");
                }
                // A foreign key on another table that references this key
                // depends on it, and Postgres refuses to drop a key with
                // dependents. The key is moving to the column the spec names;
                // every declared foreign key is materialized again against
                // that column in the step that follows migrations, so the
                // dependents go with the old key here (CASCADE) and are named,
                // so a transcript shows what left and what the later step put
                // back. Without this a model whose key moved was stuck behind
                // any one table that pointed at it — bkt_backup_targets behind
                // bkh_backup_history on the first node the 0.8.405 release
                // reached.
                $dep_q = $dblink->prepare(
                    "SELECT c.conname, c.conrelid::regclass AS dependent_table
                       FROM pg_constraint c
                      WHERE c.contype = 'f'
                        AND c.confrelid = ?::regclass
                        AND c.conindid = (SELECT p.conindid FROM pg_constraint p
                                           WHERE p.conname = ? AND p.conrelid = ?::regclass)");
                $dep_q->execute(['public.' . $table_name, $constraint_name, 'public.' . $table_name]);
                foreach ($dep_q->fetchAll(PDO::FETCH_ASSOC) as $dep) {
                    echo "  Dropping foreign key {$dep['dependent_table']}.{$dep['conname']} with the old primary key of {$table_name}; "
                       . "a declared one is materialized again after migrations<br>\n";
                }
                $drop_sql = "ALTER TABLE {$table_name} DROP CONSTRAINT {$constraint_name} CASCADE";
                $q = $dblink->prepare($drop_sql);
                $q->execute();
            }
            
            // Add primary key constraint using consistent naming pattern
            $constraint_name = $table_name . '_pkey';
            // Note: PostgreSQL doesn't allow parameterized identifiers in DDL statements
            // Validate table/column names (block obviously malicious characters)
            // These come from model class definitions (not user input) but validate anyway
            // Block: semicolon, quotes, comment markers, null bytes
            if (preg_match('/[;\'"\\\\-]{2}|\/\*|\*\/|\\x00/', $table_name) || 
                preg_match('/[;\'"\\\\-]{2}|\/\*|\*\/|\\x00/', $pkey_column)) {
                throw new PDOException("Invalid table or column name - contains potentially malicious characters");
            }
            
            $sql = 'ALTER TABLE "public"."' . $table_name . '" ADD CONSTRAINT "' . $constraint_name . '" PRIMARY KEY ("' . $pkey_column . '");';
            
            if ($this->verbose) {
                echo "Executing: {$sql}<br>\n";
            }
            
            $q = $dblink->prepare($sql);
            $q->execute();
            
            return true;
            
        } catch (PDOException $e) {
            // Always log error details for primary key failures (critical for debugging)
            echo "ERROR: Failed to add primary key constraint to {$table_name}.{$pkey_column}<br>\n";
            echo "Database error: " . $e->getMessage() . "<br>\n";
            
            // Show SQL in verbose mode
            if ($this->verbose && isset($sql)) {
                echo "SQL attempted: {$sql}<br>\n";
                echo "Error code: " . $e->getCode() . "<br>\n";
            }
            return false;
        }
    }
    
    /**
     * Check for duplicate values in a primary key column
     * 
     * @param string $table_name Table name
     * @param string $pkey_column Primary key column name
     * @param PDO $dblink Database connection
     * @return array Array with 'has_duplicates' boolean and 'duplicates' array of value => count
     */
    private function checkForDuplicatePrimaryKeyValues($table_name, $pkey_column, $dblink) {
        $result = [
            'has_duplicates' => false,
            'duplicates' => []
        ];
        
        try {
            // Check for duplicate values (including NULLs)
            // Use COALESCE to convert NULL to empty string for consistent handling
            $sql = "SELECT COALESCE(CAST({$pkey_column} AS TEXT), '') as value, COUNT(*) as count 
                    FROM {$table_name} 
                    GROUP BY COALESCE(CAST({$pkey_column} AS TEXT), '') 
                    HAVING COUNT(*) > 1 
                    ORDER BY COUNT(*) DESC, value";
            
            if ($this->verbose) {
                echo "Checking for duplicate values in {$table_name}.{$pkey_column}<br>\n";
            }
            
            $q = $dblink->prepare($sql);
            $q->execute();
            
            $duplicates = $q->fetchAll(PDO::FETCH_ASSOC);
            
            if (!empty($duplicates)) {
                $result['has_duplicates'] = true;
                foreach ($duplicates as $duplicate) {
                    $result['duplicates'][$duplicate['value']] = $duplicate['count'];
                }
            }
            
            if ($this->verbose && !$result['has_duplicates']) {
                echo "No duplicate values found in {$table_name}.{$pkey_column}<br>\n";
            }
            
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error checking for duplicates in {$table_name}.{$pkey_column}: " . $e->getMessage() . "<br>\n";
            }
            // If we can't check for duplicates, assume there might be some to be safe
            $result['has_duplicates'] = true;
            $result['duplicates']['UNKNOWN'] = 'Error checking for duplicates';
        }
        
        return $result;
    }
    
    /**
     * Clean up NULL values in primary key columns before adding constraints
     * 
     * @param string $class Model class name
     * @param string $table_name Table name
     * @param string $pkey_column Primary key column name
     * @param PDO $dblink Database connection
     * @param array $results Results array to update with messages
     * @return bool True if cleanup successful or not needed, false if failed
     */
    private function cleanupNullPrimaryKeyValues($class, $table_name, $pkey_column, $dblink, &$results) {
        try {
            // First, check if there are any NULL values
            $check_sql = "SELECT COUNT(*) as null_count FROM {$table_name} WHERE {$pkey_column} IS NULL";
            $q = $dblink->prepare($check_sql);
            $q->execute();
            $result = $q->fetch(PDO::FETCH_ASSOC);
            $null_count = $result['null_count'];
            
            if ($null_count == 0) {
                // No NULL values, nothing to clean up
                return true;
            }
            
            if ($this->verbose) {
                echo "Found {$null_count} NULL values in {$table_name}.{$pkey_column}<br>\n";
            }
            
            // Check if this is a serial column that should auto-increment
            $field_specs = $class::$field_specifications ?? [];
            $is_serial = isset($field_specs[$pkey_column]['serial']) && $field_specs[$pkey_column]['serial'];
            
            if ($is_serial) {
                // For serial columns, update NULLs to use the next sequence value
                if ($this->fixSerialColumnNulls($table_name, $pkey_column, $dblink, $null_count)) {
                    $results['messages'][] = "CLEANED: Fixed {$null_count} NULL values in serial column {$table_name}.{$pkey_column}";
                    return true;
                } else {
                    return false;
                }
            } else {
                // For non-serial columns, we can't safely fix NULL values automatically
                // This would require manual intervention to determine appropriate values
                $results['warnings'][] = "Cannot automatically fix {$null_count} NULL values in non-serial column {$table_name}.{$pkey_column}";
                return false;
            }
            
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error checking for NULL values in {$table_name}.{$pkey_column}: " . $e->getMessage() . "<br>\n";
            }
            return false;
        }
    }
    
    /**
     * Fix NULL values in serial/auto-increment columns
     */
    private function fixSerialColumnNulls($table_name, $pkey_column, $dblink, $null_count) {
        try {
            // Get the sequence name (PostgreSQL naming convention)
            $sequence_name = $table_name . '_' . $pkey_column . '_seq';
            
            // First, check if sequence exists
            $seq_check_sql = "SELECT 1 FROM information_schema.sequences WHERE sequence_name = ? AND sequence_schema = 'public'";
            $q = $dblink->prepare($seq_check_sql);
            $q->execute([$sequence_name]);
            
            if ($q->rowCount() == 0) {
                if ($this->verbose) {
                    echo "Sequence {$sequence_name} not found - cannot fix NULL values<br>\n";
                }
                return false;
            }
            
            // Update NULL values to use nextval from the sequence
            $update_sql = "UPDATE {$table_name} SET {$pkey_column} = nextval('{$sequence_name}') WHERE {$pkey_column} IS NULL";
            
            if ($this->verbose) {
                echo "Executing: {$update_sql}<br>\n";
            }
            
            $q = $dblink->prepare($update_sql);
            $q->execute();
            
            $updated_rows = $q->rowCount();
            if ($this->verbose) {
                echo "Updated {$updated_rows} NULL values with sequence values<br>\n";
            }
            
            return $updated_rows == $null_count;
            
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error fixing serial column NULLs: " . $e->getMessage() . "<br>\n";
            }
            return false;
        }
    }
    
    /**
     * Generate optimal constraint name using hybrid approach
     * Handles PostgreSQL's 63-character identifier limit
     * 
     * @param string $table_name Table name
     * @param array $columns Array of column names
     * @param string $type Constraint type ('unique', 'pk', etc.)
     * @return string Optimized constraint name
     */
    private function generateOptimalConstraintName($table_name, $columns, $type = 'unique') {
        // Original name for comparison
        $original_name = $table_name . '_' . implode('_', $columns) . '_' . $type;
        
        // Try abbreviated names first
        $abbreviated = $this->abbreviateConstraintName($table_name, $columns, $type);
        if (strlen($abbreviated) <= 63) {
            if ($this->verbose && $abbreviated !== $original_name) {
                echo "Constraint name abbreviated: $original_name -> $abbreviated<br>\n";
            }
            return $abbreviated;
        }
        
        // Try positional naming for multi-column constraints
        if (count($columns) > 2) {
            $positional = $this->generateCompositeConstraintName($table_name, $columns, $type);
            if (strlen($positional) <= 63) {
                if ($this->verbose) {
                    echo "Constraint name using positional: $original_name -> $positional<br>\n";
                }
                return $positional;
            }
        }
        
        // Final fallback: hash-based naming
        $hashed = $this->generateHashBasedConstraintName($table_name, $columns, $type);
        if ($this->verbose) {
            echo "Constraint name using hash: $original_name -> $hashed<br>\n";
        }
        return $hashed;
    }
    
    /**
     * Create abbreviated constraint name by shortening common column prefixes
     */
    private function abbreviateConstraintName($table_name, $columns, $type = 'unique') {
        $abbreviations = [
            // Common patterns in the codebase
            'sva_svy_survey_id' => 'svy_id',
            'sva_qst_question_id' => 'qst_id',
            'sva_usr_user_id' => 'usr_id',
            'ewl_evt_event_id' => 'evt_id',
            'grm_grp_group_id' => 'grp_id',
            'grm_foreign_key_id' => 'fk_id',
            // Add more mappings as needed based on actual column names
            '_id' => '_id',  // Keep _id suffix as is
        ];
        
        $short_columns = array_map(function($col) use ($abbreviations) {
            foreach ($abbreviations as $long => $short) {
                if ($col === $long) {
                    return $short;
                }
            }
            // Try to shorten by removing table prefix if it matches
            if (strpos($col, '_') !== false) {
                $parts = explode('_', $col);
                if (count($parts) >= 3) {
                    // Remove first part if it's likely a table prefix
                    return implode('_', array_slice($parts, 1));
                }
            }
            return $col;
        }, $columns);
        
        return $table_name . '_' . implode('_', $short_columns) . '_' . $type;
    }
    
    /**
     * Generate positional constraint name for multi-column constraints
     */
    private function generateCompositeConstraintName($table_name, $columns, $type = 'unique') {
        if (count($columns) > 2) {
            // Use positional naming: table_col1_col2_3col_unique
            $first_two = array_slice($columns, 0, 2);
            $remaining_count = count($columns) - 2;
            $short_name = $table_name . '_' . implode('_', $first_two) . '_' . $remaining_count . 'col_' . $type;
            
            if (strlen($short_name) <= 63) {
                return $short_name;
            }
        }
        
        // If still too long, continue to hash-based naming
        return $this->generateHashBasedConstraintName($table_name, $columns, $type);
    }
    
    /**
     * Generate hash-based constraint name for very long constraints
     * Always starts with readable table name
     */
    private function generateHashBasedConstraintName($table_name, $columns, $type = 'unique') {
        $full_name = $table_name . '_' . implode('_', $columns) . '_' . $type;
        $hash = substr(md5($full_name), 0, 8);
        
        // Calculate space available for hash after table name and type
        $base_length = strlen($table_name) + 1 + strlen($type) + 1; // table + _ + type + _
        $available_space = 63 - $base_length;
        
        if ($available_space >= 8) {
            // Standard format: table_hash_type
            return $table_name . '_' . $hash . '_' . $type;
        } else {
            // Very long table name - use shorter hash
            $short_hash = substr($hash, 0, max(4, $available_space));
            return $table_name . '_' . $short_hash . '_' . $type;
        }
    }
    
    /**
     * Find existing constraint by column structure rather than name
     * This helps identify constraints even when names were truncated
     */
    private function findExistingConstraintByColumns($table_name, $columns, $dblink, $type = 'UNIQUE') {
        $sql = "SELECT c.conname, 
                       array_agg(a.attname ORDER BY a.attnum) as column_names
                FROM pg_constraint c
                JOIN pg_class t ON c.conrelid = t.oid
                JOIN pg_namespace n ON t.relnamespace = n.oid
                JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(c.conkey)
                WHERE t.relname = ? 
                  AND n.nspname = 'public'
                  AND c.contype = ?
                  AND array_length(c.conkey, 1) = ?
                GROUP BY c.conname, c.conkey";
        
        try {
            $constraint_type = ($type === 'UNIQUE') ? 'u' : 'p';
            $q = $dblink->prepare($sql);
            $q->execute([$table_name, $constraint_type, count($columns)]);
            
            // Sort the expected columns for comparison
            $expected_columns = $columns;
            sort($expected_columns);
            
            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                // Parse PostgreSQL array format: {col1,col2,col3}
                $constraint_columns = trim($row['column_names'], '{}');
                $constraint_columns = explode(',', $constraint_columns);
                
                // Clean up column names (remove quotes if any)
                $constraint_columns = array_map(function($col) {
                    return trim($col, '"');
                }, $constraint_columns);
                
                sort($constraint_columns);
                
                // Check if columns match exactly
                if ($constraint_columns === $expected_columns) {
                    if ($this->verbose) {
                        echo "Found existing constraint by columns: " . $row['conname'] . " (columns: " . implode(', ', $constraint_columns) . ")<br>\n";
                    }
                    return $row['conname'];
                }
            }
            
            if ($this->verbose) {
                echo "No existing constraint found for columns: " . implode(', ', $expected_columns) . "<br>\n";
                // Debug: show what constraints DO exist for this table
                echo "DEBUG: Existing constraints for {$table_name}:<br>\n";
                $debug_sql = "SELECT c.conname, c.contype, array_agg(a.attname ORDER BY a.attnum) as column_names
                             FROM pg_constraint c
                             JOIN pg_class t ON c.conrelid = t.oid
                             JOIN pg_namespace n ON t.relnamespace = n.oid
                             LEFT JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY(c.conkey)
                             WHERE t.relname = ? AND n.nspname = 'public'
                             GROUP BY c.conname, c.contype, c.conkey";
                try {
                    $debug_q = $dblink->prepare($debug_sql);
                    $debug_q->execute([$table_name]);
                    while ($debug_row = $debug_q->fetch(PDO::FETCH_ASSOC)) {
                        $debug_columns = trim($debug_row['column_names'], '{}');
                        echo "  - {$debug_row['conname']} ({$debug_row['contype']}): {$debug_columns}<br>\n";
                    }
                } catch (PDOException $e) {
                    echo "  Error getting debug info: " . $e->getMessage() . "<br>\n";
                }
            }
            return null;
            
        } catch (PDOException $e) {
            if ($this->verbose) {
                echo "Error finding constraint by columns: " . $e->getMessage() . "<br>\n";
            }
            return null;
        }
    }
    
    /**
     * Translates internal PostgreSQL types to standardized user types
     * @param string $data_type PostgreSQL data type from information_schema
     * @return string Standardized data type name
     */
    private function translateDataTypes($data_type) {
        if($data_type == 'smallint'){
            return 'int2';
        }
        else if($data_type == 'integer'){
            return 'int4';
        }
        else if($data_type == 'bigint'){
            return 'int8';
        }		
        else if($data_type == 'character varying'){
            return 'varchar';
        }		
        else if($data_type == 'boolean'){
            return 'bool';
        }		
        else if($data_type == 'timestamp without time zone'){
            return 'timestamp';
        }
        else if($data_type == 'text'){
            return 'text';
        }		
        else if($data_type == 'numeric'){
            return 'numeric';
        }	
        else if($data_type == 'date'){
            return 'date';
        }
        else if($data_type == 'jsonb'){
            return 'jsonb';
        }
        else if($data_type == 'json'){
            return 'json';
        }
        else if($data_type == 'character'){
            return 'character';
        }
        else if($data_type == 'time without time zone'){
            return 'time';
        }
        else if($data_type == 'inet'){
            return 'inet';
        }
        else{
            echo 'ERROR: Unrecognized data type '.$data_type;
        }
    }

    /**
     * Canonical set of column types the platform's data layer supports — the
     * single authority for "what a data class may declare." update_database
     * creates these columns (createTableIfMissing emits the declared type
     * verbatim) and recognises them on the way back (translateDataTypes, above);
     * the scaffold generator validates manifests against this same set
     * (ScaffoldGenerator::supportedTypeRegex delegates here), so the two can
     * never drift apart and a type the database accepts can never be rejected by
     * the generator.
     *
     * Keep this list and translateDataTypes() in sync — both describe the same
     * vocabulary, one as a declaration regex, the other as a live-type mapping.
     *
     * Serial types (serial/bigserial/smallserial) are intentionally excluded:
     * auto-increment is expressed as the 'serial'=>true field-spec flag on an
     * int8 column, never as a declared column type.
     *
     * @return string PCRE matching one accepted column-type declaration.
     */
    public static function acceptedColumnTypeRegex(): string {
        return '/^('
             . 'varchar\s*\(\d+\)|character\s*\(\d+\)|char\s*\(\d+\)|text'
             . '|int2|int4|int8|integer|bigint|smallint'
             . '|(numeric|decimal)(\s*\(\s*\d+\s*,\s*\d+\s*\))?'
             . '|bool|boolean|date'
             . '|time(\(\d+\))?(\s+with(out)?\s+time\s+zone)?'
             . '|timestamp(\(\d+\))?(\s+with\s+time\s+zone)?'
             . '|json|jsonb'
             . '|inet'
             . ')$/i';
    }
}

?>