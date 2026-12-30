<?php
/**
 * Test Database Helper
 *
 * Owns the test database: the schema comparison tests use to decide whether the
 * copy has drifted, and the copy engine that rebuilds it.
 *
 * Usage:
 *   TestDatabaseHelper::checkAndWarn();          // Warn if the copy has drifted
 *   TestDatabaseHelper::copy('structure');       // Rebuild (schema + reference data)
 *   TestDatabaseHelper::hold();                  // Keep a rebuild off for the rest of this process
 *
 * Version: 2.07 - the anchor store is kept with the database it is for (matchAnchorStore()): a copy made
 *   again from another tree, or with every row, no longer meets the store of the one before (card 441)
 * Version: 2.06 - a structure copy removes the database's Fortress anchor store (forgetAnchorStore()): its
 *   ids start again, and the store listed files of the database it replaced (card 439)
 * Version: 2.05 - paw_plugin_area_words is reference data the copy carries: without it the copy's
 *   plugins were on and their pages at no word (/page/... named no plugin), until a sync ran there
 * Version: 2.04 - a rebuild waits for every process on the test database (hold(), which
 *   DbConnector::set_test_mode() takes) and names it, instead of ending its connection; a
 *   process that arrives during a rebuild waits for it
 * Version: 2.03 - del_deletion_rules is reference data the copy carries: permanent_delete() reads it
 *   through the test connection, and without it every test-db deletion ran no rule at all, so a
 *   test proved nothing about what a removal takes with it and left its dependents behind
 * Version: 2.02 - a structure copy seeds the two placeholder users (User::USER_SYSTEM,
 *   User::USER_DELETED) and moves the users sequence past them, as the installer does;
 *   without them the third fixture user a run minted after a rebuild took id 3 and became
 *   the deleted-user placeholder platform-wide (no notifications, undeletable)
 * Version: 2.01
 */

class TestDatabaseHelper {

    /**
     * Structure: schema, constraints, and the reference tables below. This is
     * what the model suites need and it is the default.
     * Full: every row of every table. A deliberate, separately-chosen act.
     */
    const MODE_STRUCTURE = 'structure';
    const MODE_FULL      = 'full';

    /**
     * A reference table is seeded with data because the site cannot boot
     * against the copy without it. That is a promise the table is small; over
     * this size the copy fails naming it, rather than quietly re-inflating.
     */
    const REFERENCE_TABLE_MAX_BYTES = 52428800; // 50 MB

    /** How long copy() waits for the processes on the test database before it gives up. */
    const REBUILD_WAIT_SECONDS = 900;

    private static $schema_diff = null;

    /** The connection this process holds the test database through; null when it does not. */
    private static $hold_link = null;

    /**
     * Check if test database is in sync with live and display warning if not.
     * Returns true if in sync, false if not.
     *
     * @param bool $block_if_out_of_sync If true, stops execution when out of sync
     * @return bool
     */
    public static function checkAndWarn($block_if_out_of_sync = false) {
        $diff = self::getSchemaComparison();

        if ($diff['is_in_sync']) {
            echo "<div style='background: #d4edda; border: 1px solid #28a745; padding: 10px; margin: 10px 0; border-radius: 4px;'>";
            echo "<strong style='color: #155724;'>✓ Test database is in sync with live database.</strong>";
            echo "</div>";
            return true;
        }

        // Out of sync - display warning
        echo "<div style='background: #fff3cd; border: 2px solid #ffc107; padding: 15px; margin: 10px 0; border-radius: 4px;'>";
        echo "<h3 style='color: #856404; margin-top: 0;'>⚠️ Test Database Out of Sync</h3>";
        echo "<p style='color: #856404;'>The test database schema does not match the live database. Tests may fail due to missing tables or columns.</p>";

        // Show summary of differences
        if (!empty($diff['live_only_tables'])) {
            echo "<p style='color: #856404;'><strong>Missing tables:</strong> " . htmlspecialchars(implode(', ', $diff['live_only_tables'])) . "</p>";
        }

        if (!empty($diff['column_differences'])) {
            $missing_cols = [];
            foreach ($diff['column_differences'] as $table => $cols) {
                if (!empty($cols['live_only'])) {
                    foreach ($cols['live_only'] as $col) {
                        $missing_cols[] = "{$table}.{$col}";
                    }
                }
            }
            if (!empty($missing_cols)) {
                $display_cols = array_slice($missing_cols, 0, 5);
                $more = count($missing_cols) > 5 ? ' and ' . (count($missing_cols) - 5) . ' more...' : '';
                echo "<p style='color: #856404;'><strong>Missing columns:</strong> " . htmlspecialchars(implode(', ', $display_cols)) . $more . "</p>";
            }
        }

        echo "<p style='margin-bottom: 0;'>";
        echo "<a href='/admin/admin_test_database' style='background: #ffc107; color: #212529; padding: 8px 16px; text-decoration: none; border-radius: 4px; font-weight: bold;'>";
        echo "→ Go to Test Database Management to sync databases</a>";
        echo "</p>";
        echo "</div>";

        if ($block_if_out_of_sync) {
            echo "<p><strong>Tests cannot continue until the database is synchronized.</strong></p>";
            exit(1);
        }

        return false;
    }

    /**
     * Quick check if databases are in sync (no output)
     *
     * @return bool
     */
    public static function isInSync() {
        $diff = self::getSchemaComparison();
        return $diff['is_in_sync'];
    }

    /**
     * Get detailed schema comparison
     *
     * @return array
     */
    public static function getSchemaComparison() {
        // Cache the result
        if (self::$schema_diff !== null) {
            return self::$schema_diff;
        }

        $settings = Globalvars::get_instance();
        $live_db = $settings->get_setting('dbname');
        $test_db = $settings->get_setting('dbname_test');
        $db_user = $settings->get_setting('dbusername');
        $db_pass = $settings->get_setting('dbpassword');

        self::$schema_diff = self::compareSchemas($live_db, $test_db, $db_user, $db_pass);
        return self::$schema_diff;
    }

    /**
     * Compare schemas between two databases
     */
    private static function compareSchemas($live_db, $test_db, $db_user, $db_pass) {
        $diff = [
            'live_only_tables' => [],
            'test_only_tables' => [],
            'column_differences' => [],
            'is_in_sync' => true
        ];

        try {
            $live_schema = self::getDatabaseSchema($live_db, $db_user, $db_pass);
            $test_schema = self::getDatabaseSchema($test_db, $db_user, $db_pass);

            if ($live_schema === false) {
                $diff['error'] = "Could not connect to live database '{$live_db}'";
                $diff['is_in_sync'] = false;
                return $diff;
            }

            if ($test_schema === false) {
                $diff['error'] = "Could not connect to test database '{$test_db}'";
                $diff['is_in_sync'] = false;
                return $diff;
            }

            // Find tables only in live
            $diff['live_only_tables'] = array_values(array_diff(array_keys($live_schema), array_keys($test_schema)));

            // Find tables only in test
            $diff['test_only_tables'] = array_values(array_diff(array_keys($test_schema), array_keys($live_schema)));

            // Compare columns in shared tables
            $shared_tables = array_intersect(array_keys($live_schema), array_keys($test_schema));
            foreach ($shared_tables as $table) {
                $live_columns = $live_schema[$table];
                $test_columns = $test_schema[$table];

                $live_only_cols = array_values(array_diff($live_columns, $test_columns));
                $test_only_cols = array_values(array_diff($test_columns, $live_columns));

                if (!empty($live_only_cols) || !empty($test_only_cols)) {
                    $diff['column_differences'][$table] = [
                        'live_only' => $live_only_cols,
                        'test_only' => $test_only_cols
                    ];
                }
            }

            // Determine if in sync
            if (!empty($diff['live_only_tables']) ||
                !empty($diff['test_only_tables']) ||
                !empty($diff['column_differences'])) {
                $diff['is_in_sync'] = false;
            }

        } catch (Exception $e) {
            $diff['error'] = $e->getMessage();
            $diff['is_in_sync'] = false;
        }

        return $diff;
    }

    /**
     * Get schema (tables, and each column with its type) for a database
     */
    private static function getDatabaseSchema($dbname, $db_user, $db_pass) {
        try {
            $pdo = new PDO(
                "pgsql:host=localhost;port=5432;dbname={$dbname}",
                $db_user,
                $db_pass
            );
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            // Get all tables
            $sql = "SELECT table_name FROM information_schema.tables
                    WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
                    ORDER BY table_name";
            $stmt = $pdo->query($sql);
            $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

            $schema = [];
            foreach ($tables as $table) {
                // Each column with its type ('ord_refund_amount numeric(10,2)'):
                // a column whose type changed is drift too, and a copy that
                // matched on names alone was never refreshed for it.
                $sql = "SELECT a.attname || ' ' || format_type(a.atttypid, a.atttypmod)
                        FROM pg_attribute a
                        JOIN pg_class c ON c.oid = a.attrelid
                        JOIN pg_namespace n ON n.oid = c.relnamespace
                        WHERE n.nspname = 'public' AND c.relname = ?
                          AND a.attnum > 0 AND NOT a.attisdropped
                        ORDER BY a.attnum";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$table]);
                $schema[$table] = $stmt->fetchAll(PDO::FETCH_COLUMN);
            }

            return $schema;

        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Clear cached schema comparison (useful after sync)
     */
    public static function clearCache() {
        self::$schema_diff = null;
    }

    // ==================================================================
    // The copy engine
    // ==================================================================

    /**
     * Tables whose *data* crosses into a structure copy.
     *
     * The model suites read no production rows — ModelTester creates a fresh
     * parent row for every foreign key it resolves. What they do need is for
     * the site to boot while pointed at the copy, and booting reads these:
     * Globalvars::get_setting() falls through to stg_settings on whichever
     * connection is live, which after set_test_mode() is this database, and
     * the plugin registry decides which classes resolve at all.
     *
     * Everything else arrives as an empty table with its constraints intact.
     *
     * A near-identical judgment is made for installers by
     * utils/create_install_sql.php ($essential_tables). The two lists serve
     * different jobs and stay separate — an installer must not ship this
     * site's settings row — but a table added to one is worth a look at the
     * other.
     *
     * Deliberately absent: `timezone` (9.7 MB of IANA DST transitions that no
     * code on the platform reads — `zone`, which users_addrs_class.php does read,
     * is 96 KB and is here).
     *
     * @return string[]
     */
    public static function referenceTables() {
        return array(
            'stg_settings',        // get_setting() reads this through the test connection
            'plg_plugins',         // decides which plugins are active, so which classes resolve
            'paw_plugin_area_words', // the word each plugin's pages answer at (/events, /page); goes with plg_plugins
            'amu_admin_menus',     // cheap; keeps an admin page under test from looking broken
            'zone',                // IANA zone names (users_addrs_class.php)
            'cco_country_codes',   // reference data
            'emt_email_templates', // reference data; the send path reads it
            'del_deletion_rules',  // permanent_delete() reads its rules through the test connection
        );
    }

    /**
     * Rebuild the test database from live.
     *
     * The restore lands in a staging database first, with ON_ERROR_STOP and
     * pipefail so any failed statement fails the whole copy loudly — a plain
     * `pg_dump | psql` into the final name reports psql's exit code (0 even
     * when statements error mid-stream) and, worse, a test run holding
     * connections during the restore can make constraint DDL fail silently,
     * leaving a copy with missing primary keys that every test-db suite then
     * trips over. Once staging restores cleanly, the swap (terminate, drop,
     * rename) takes under a second.
     *
     * The swap ends every connection to the old copy, so the rebuild first
     * waits for the processes that hold it (hold()) and keeps new ones out
     * until it is done. What it still ends is a connection that holds nothing,
     * such as a psql left open.
     *
     * @param string $mode MODE_STRUCTURE (default) or MODE_FULL
     * @param int $wait_s how long to wait for the processes on the copy; 0 gives up at once
     * @param callable|null $say told once, with one line, when it has to wait
     * @return array ['success' => bool, 'message' => string, 'busy' => string (who is on it, when that is why it failed)]
     */
    public static function copy($mode = self::MODE_STRUCTURE, int $wait_s = self::REBUILD_WAIT_SECONDS, ?callable $say = null) {
        $test_db = (string)Globalvars::get_instance()->get_setting('dbname_test');
        $held_before = self::$hold_link !== null;
        try {
            // On this process's own hold, when it has one: a lock never waits for its own connection.
            $link = self::$hold_link ?? self::lockConnection();
            $lock = $link->prepare('SELECT pg_try_advisory_lock(' . self::LOCK_KEY . ')');
            $until = microtime(true) + $wait_s;
            $said = false;
            while (true) {
                $lock->execute(array($test_db));
                if ($lock->fetchColumn()) {
                    break;
                }
                $who = self::holders($link, $test_db);
                if (microtime(true) >= $until) {
                    return array('success' => false, 'busy' => $who,
                        'message' => "The test database is in use by {$who}. Nothing was replaced; try again when that ends.");
                }
                if (!$said && $say !== null) {
                    $say("Waiting to rebuild the test database: it is in use by {$who}.");
                }
                $said = true;
                // Asked again and again, never queued (pg_advisory_lock): a queued
                // rebuild also holds up the processes that arrive after it, and one of
                // those may be a child the holder waits for. Then nobody goes on.
                usleep(250000);
            }
        } catch (PDOException $e) {
            return array('success' => false, 'message' => 'The test database could not be locked for a rebuild: ' . $e->getMessage());
        }
        try {
            return self::rebuild($mode);
        } finally {
            if ($held_before) {
                $link->prepare('SELECT pg_advisory_unlock(' . self::LOCK_KEY . ')')->execute(array($test_db));
            }
            $lock = $link = null;   // without a hold of its own the lock ends with this connection
        }
    }

    /** The lock on one test database: one for the server, whichever copy of the tree a process runs from. */
    const LOCK_KEY = "hashtext('test_database'), hashtext(?)";

    /**
     * Hold the test database for the rest of this process, so no rebuild
     * replaces it underneath. DbConnector::set_test_mode() calls this, which
     * makes everything on the test database a holder. The hold is kept when
     * test mode closes: a suite that comes back finds what it left there.
     *
     * Waits while a rebuild is under way. The lock is shared, on a connection
     * of its own, and ends with the process, however it ends. When it cannot be
     * taken the process goes on without it, having said so.
     */
    public static function hold(): void {
        if (self::$hold_link !== null) {
            return;
        }
        $test_db = (string)Globalvars::get_instance()->get_setting('dbname_test');
        try {
            $link = self::lockConnection();
            $lock = $link->prepare('SELECT pg_try_advisory_lock_shared(' . self::LOCK_KEY . ')');
            $lock->execute(array($test_db));
            if (!$lock->fetchColumn()) {
                self::note('Waiting: the test database is being rebuilt by ' . self::holders($link, $test_db) . '.');
                $link->prepare('SELECT pg_advisory_lock_shared(' . self::LOCK_KEY . ')')->execute(array($test_db));
            }
            self::$hold_link = $link;
            // A test runner started by this process uses the copy as it stands:
            // it would wait for this process, which waits for it (GATE_TEST_DB_HELD_ENV, tests/lib/gate.php).
            putenv('JOINERY_TEST_DB_HELD=1');
        } catch (PDOException $e) {
            self::note('WARNING: the test database is not held; a rebuild would end this process\'s connection: ' . $e->getMessage());
            return;
        }
        // Held, so it stays the one it is now. Another tree may have made it since this one was last on it.
        try {
            self::matchAnchorStore($test_db, self::databaseId($link, $test_db));
        } catch (RuntimeException $e) {
            self::note('WARNING: the Fortress anchor store here may be another database\'s, and a plain file could be taken for a Fortress one: ' . $e->getMessage());
        }
    }

    /** A connection for the lock, named after this process so a waiter can say whom it waits for. */
    private static function lockConnection(): PDO {
        $settings = Globalvars::get_instance();
        $link = self::adminConnection($settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
        $script = basename((string)($_SERVER['argv'][0] ?? $_SERVER['SCRIPT_NAME'] ?? ''));
        // PostgreSQL keeps 63 bytes of it; the process id must be among them.
        $link->prepare("SELECT set_config('application_name', ?, false)")
            ->execute(array(substr($script !== '' ? $script : 'php', 0, 45) . ' (pid ' . getmypid() . ')'));
        return $link;
    }

    /** Who holds the test database, for a message: "models_test.php (pid 4711)". */
    private static function holders(PDO $link, string $test_db): string {
        $q = $link->prepare("SELECT DISTINCT a.application_name FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
            WHERE l.locktype = 'advisory' AND l.objsubid = 2 AND l.granted AND l.pid <> pg_backend_pid()
            AND l.database = (SELECT oid FROM pg_database WHERE datname = current_database())
            AND l.classid::bigint = (hashtext('test_database')::bigint & 4294967295)
            AND l.objid::bigint = (hashtext(?)::bigint & 4294967295) ORDER BY 1");
        $q->execute(array($test_db));
        // None: whoever it was has just ended.
        return implode(', ', $q->fetchAll(PDO::FETCH_COLUMN)) ?: 'another process';
    }

    private static function note(string $line): void {
        // Never on stdout: a suite may still have its session to open.
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, '  ' . $line . "\n");
        } else {
            error_log('TestDatabaseHelper: ' . $line);
        }
    }

    /** What copy() does once nobody is on the test database. */
    private static function rebuild($mode) {
        $settings = Globalvars::get_instance();
        $live_db  = $settings->get_setting('dbname');
        $test_db  = $settings->get_setting('dbname_test');
        $db_user  = $settings->get_setting('dbusername');
        $password = $settings->get_setting('dbpassword');

        if ($mode !== self::MODE_STRUCTURE && $mode !== self::MODE_FULL) {
            return array('success' => false, 'message' => "Unknown copy mode '{$mode}'.");
        }

        // Safety: never let the live database be the target.
        if ($test_db === $live_db) {
            return array('success' => false,
                'message' => 'SAFETY BLOCK: Test database name is the same as live database. Aborting.');
        }
        if (strpos($test_db, 'test') === false) {
            return array('success' => false,
                'message' => 'SAFETY BLOCK: Test database name does not contain "test". Aborting.');
        }
        // A name containing "test" is not proof it is a throwaway. The
        // installer's create_test_site() provisions a whole separate SITE named
        // "{main_site}_test" with a live database of that name, and a
        // neighbouring config can name that same database as its dbname_test.
        // Rebuilding then drops a running site's data. Live always wins.
        $owner = self::siteOwningDatabase($test_db);
        if ($owner !== null) {
            return array('success' => false,
                'message' => "SAFETY BLOCK: '{$test_db}' is the live database of the site at {$owner}, "
                    . "not a throwaway copy — rebuilding it would destroy that site's data. "
                    . "Point dbname_test at a database no site uses.");
        }

        // Reference tables are only seeded on a structure copy; a full copy
        // carries them like everything else.
        $reference_tables = array();
        $notes = array();
        if ($mode === self::MODE_STRUCTURE) {
            $checked = self::checkReferenceTables($live_db, $db_user, $password);
            if (!$checked['ok']) {
                return array('success' => false, 'message' => $checked['message']);
            }
            $reference_tables = $checked['tables'];
            $notes = $checked['notes'];
        }

        putenv("PGPASSWORD={$password}");

        $esc_user    = escapeshellarg($db_user);
        $esc_test    = escapeshellarg($test_db);
        $esc_live    = escapeshellarg($live_db);
        $staging_db  = $test_db . '_staging';
        $esc_staging = escapeshellarg($staging_db);

        $fail = function ($message) use ($esc_user, $esc_staging) {
            exec("dropdb -U {$esc_user} --if-exists {$esc_staging} 2>&1");
            putenv("PGPASSWORD");
            return array('success' => false, 'message' => $message);
        };

        $output = array();
        $return_var = 0;

        // Step 1: Fresh staging database
        self::terminateConnections($staging_db, $db_user, $password);
        exec("dropdb -U {$esc_user} --if-exists {$esc_staging} 2>&1", $output, $return_var);
        if ($return_var !== 0) {
            return $fail("Failed to drop stale staging database. Output: " . implode("\n", $output));
        }
        $output = array();
        exec("createdb -U {$esc_user} {$esc_staging} 2>&1", $output, $return_var);
        if ($return_var !== 0) {
            return $fail("Failed to create staging database. Output: " . implode("\n", $output));
        }

        // Step 2: Structure. On a full copy this single pass carries the data
        // too (and pg_dump emits its own setval calls, so step 3 is skipped).
        $dump_args = ($mode === self::MODE_STRUCTURE) ? '--schema-only ' : '';
        $pipeline = "set -o pipefail; pg_dump {$dump_args}-U {$esc_user} {$esc_live}"
            . " | psql -q -v ON_ERROR_STOP=1 -U {$esc_user} -d {$esc_staging} 2>&1";
        $output = array();
        exec('bash -c ' . escapeshellarg($pipeline), $output, $return_var);
        if ($return_var !== 0) {
            return $fail("Restore into staging failed (nothing replaced — the previous test copy is untouched). Output tail: "
                . implode("\n", array_slice($output, -15)));
        }

        if ($mode === self::MODE_STRUCTURE) {
            // Step 2b: Reference data, one dump carrying every allowlisted table.
            $table_args = '';
            foreach ($reference_tables as $table) {
                $table_args .= '--table=' . escapeshellarg('public.' . $table) . ' ';
            }
            $pipeline = "set -o pipefail; pg_dump --data-only --no-owner --no-privileges {$table_args}-U {$esc_user} {$esc_live}"
                . " | psql -q -v ON_ERROR_STOP=1 -U {$esc_user} -d {$esc_staging} 2>&1";
            $output = array();
            exec('bash -c ' . escapeshellarg($pipeline), $output, $return_var);
            if ($return_var !== 0) {
                return $fail("Reference-table data restore failed (nothing replaced). Output tail: "
                    . implode("\n", array_slice($output, -15)));
            }

            // Step 3: Sequences. A full pg_dump emits setval for every
            // sequence; neither --schema-only nor --data-only --table=X emits
            // any. Left alone, a seeded table's sequence sits at its start
            // value while rows occupy ids 1..N and the next insert collides.
            // Sequences on the empty tables are correctly left alone.
            $seq_result = self::advanceSequences($staging_db, $db_user, $password, $reference_tables);
            if ($seq_result !== true) {
                return $fail("Reference data restored but the sequence sweep failed: " . $seq_result);
            }

            // Step 3b: The placeholder users. The platform treats ids
            // User::USER_SYSTEM and User::USER_DELETED as placeholders by
            // constant, and the installer seeds both rows and moves the
            // sequence past them. usr_users is content, not reference, so the
            // copy arrives empty with its sequence at 1 — and the third
            // fixture user a test run mints is then the deleted-user
            // placeholder to every reader. Seed the two rows the installer
            // would, and start real users after them.
            $seed_result = self::seedPlaceholderUsers($staging_db, $db_user, $password);
            if ($seed_result !== true) {
                return $fail("Reference data restored but the placeholder users could not be seeded: " . $seed_result);
            }
        }

        // Step 4: Swap staging into place (short window; retry if something that
        // holds nothing reconnects between terminate and drop).
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            self::terminateConnections($test_db, $db_user, $password);
            $output = array();
            exec("dropdb -U {$esc_user} --if-exists {$esc_test} 2>&1", $output, $return_var);
            if ($return_var === 0) {
                break;
            }
            sleep(2);
        }
        if ($return_var !== 0) {
            return $fail("Could not drop the old test database to swap in the fresh copy (connections keep grabbing it). Output: "
                . implode("\n", $output));
        }

        try {
            $pdo = self::adminConnection($db_user, $password);
            // Identifiers can't be bound — quote defensively even though both
            // names come from config, not user input.
            $quote_ident = function ($name) { return '"' . str_replace('"', '""', $name) . '"'; };
            $pdo->exec("ALTER DATABASE " . $quote_ident($staging_db) . " RENAME TO " . $quote_ident($test_db));
            $database_id = self::databaseId($pdo, $test_db);
        } catch (PDOException $e) {
            // Deliberately NOT $fail() here: the old test database is already
            // gone, so the staging copy is the only copy — dropping it too
            // would turn a failed rename into total loss. Leave it in place;
            // the next rebuild clears it as stale staging in step 1.
            putenv("PGPASSWORD");
            return array('success' => false,
                'message' => "The old test database was dropped but renaming '{$staging_db}' to '{$test_db}' failed: "
                    . $e->getMessage() . " The restored copy is intact as '{$staging_db}'; run the rebuild again to retry.");
        }

        putenv("PGPASSWORD");
        self::clearCache();

        // Its rows are not those of the database it replaced, whose anchor store
        // names files that are not these.
        try {
            self::matchAnchorStore($test_db, $database_id);
        } catch (RuntimeException $e) {
            return array('success' => false, 'message' => $e->getMessage());
        }

        if ($mode === self::MODE_FULL) {
            return array('success' => true,
                'message' => "Full copy complete: '{$test_db}' now holds every row of '{$live_db}'.");
        }

        $message = "Structure copy complete: '{$test_db}' has the schema of '{$live_db}' with no content. "
            . "Seeded reference tables: " . implode(', ', $reference_tables) . ".";
        if (!empty($notes)) {
            $message .= " " . implode(' ', $notes);
        }
        return array('success' => true, 'message' => $message);
    }

    /** PostgreSQL's own number for a database: a new one each time a database is made. '' when there is none of that name. */
    private static function databaseId(PDO $link, string $database): string {
        $q = $link->prepare('SELECT oid FROM pg_database WHERE datname = ?');
        $q->execute(array($database));
        return (string)$q->fetchColumn();
    }

    /**
     * Keep this tree's Fortress anchor store only for the test database it was
     * written for. The database is one for the machine and the store one per
     * tree, so a rebuild run from another tree leaves this one's store behind.
     * Beside the store lies the number of its database (NAME.sqlite.oid); a
     * store with another number, or none, is removed (forgetAnchorStore()).
     *
     * @param string|null $site_root the site whose store it is; null for this one
     */
    public static function matchAnchorStore(string $database, string $database_id, ?string $site_root = null): void {
        if ($database_id === '') {
            return;
        }
        self::refuseUnlessTestDatabase('matchAnchorStore', $database);
        $path = self::anchorStorePath($database, $site_root) . '.oid';
        if (@file_get_contents($path) === $database_id) {
            return;
        }
        if (!is_dir(dirname($path)) && @mkdir(dirname($path), 0770, true)) {
            @chmod(dirname($path), 02770);   // as FortressAnchorStore makes it
        }
        $made = !file_exists($path);
        $file = @fopen($path, 'c+');
        if (!$file || !flock($file, LOCK_EX)) {
            throw new RuntimeException("matchAnchorStore: {$path} could not be opened.");
        }
        if ($made) {
            @chmod($path, 0660);
        }
        // Read again under the lock: a suite beside this one may have done it, and be writing to the new store.
        if (stream_get_contents($file) !== $database_id) {
            self::forgetAnchorStore($database, $site_root);
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, $database_id);
        }
        fclose($file);
    }

    /** The live site's store outlives everything, a restore of its database included: it is never touched here. */
    private static function refuseUnlessTestDatabase(string $who, string $database): void {
        $live = (string)Globalvars::get_instance()->get_setting('dbname');
        if ($database === '' || $database === $live || strpos($database, 'test') === false) {
            throw new RuntimeException("{$who}: '{$database}' is not a test database.");
        }
    }

    private static function anchorStorePath(string $database, ?string $site_root): string {
        return ($site_root === null)
            ? FortressAnchorStore::pathFor($database)
            : rtrim($site_root, '/') . '/' . FortressAnchorStore::DIR . '/' . $database . '.sqlite';
    }

    /**
     * Remove the Fortress anchor store of a test database just made again with
     * no content (FortressAnchorStore::pathFor()). The store lists every file
     * that was ever at Fortress, for good, and the new database hands the same
     * ids out again: a plain file given one of them would be checked as a
     * Fortress file, and a check of a copy loaded before a level change hands
     * that copy the row's new level and key (card 439). Test databases only.
     *
     * @param string|null $site_root the site whose store it is; null for this one
     */
    public static function forgetAnchorStore(string $database, ?string $site_root = null): void {
        self::refuseUnlessTestDatabase('forgetAnchorStore', $database);
        $path = self::anchorStorePath($database, $site_root);
        foreach (array('', '-wal', '-shm', '-journal') as $tail) {
            if (is_file($path . $tail) && !@unlink($path . $tail)) {
                throw new RuntimeException("forgetAnchorStore: {$path}{$tail} could not be removed.");
            }
        }
    }

    /**
     * Validate the reference allowlist against live before copying anything.
     *
     * Two ways an entry stops being safe to seed, both caught here so they
     * surface as a named refusal rather than a confusing restore error:
     *   - it grew past REFERENCE_TABLE_MAX_BYTES, so it is content now, not
     *     configuration;
     *   - it gained a foreign key to a table that is NOT seeded, so its rows
     *     would reference rows the copy deliberately does not have.
     *
     * @return array ['ok' => bool, 'message' => string, 'tables' => string[], 'notes' => string[]]
     */
    private static function checkReferenceTables($live_db, $db_user, $password) {
        $wanted = self::referenceTables();
        $tables = array();
        $notes  = array();

        try {
            $pdo = new PDO("pgsql:host=localhost;port=5432;dbname={$live_db}", $db_user, $password);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $e) {
            return array('ok' => false, 'message' => "Could not connect to live database '{$live_db}': " . $e->getMessage(),
                'tables' => array(), 'notes' => array());
        }

        foreach ($wanted as $table) {
            $stmt = $pdo->prepare("SELECT to_regclass('public.' || ?) IS NOT NULL AS present");
            $stmt->execute(array($table));
            if (!$stmt->fetchColumn()) {
                // A table the allowlist names but this install does not have
                // is not a failure — it is an install without that feature.
                $notes[] = "Skipped '{$table}' (not present in live).";
                continue;
            }

            $stmt = $pdo->prepare("SELECT pg_total_relation_size('public.' || ?)");
            $stmt->execute(array($table));
            $size = (int)$stmt->fetchColumn();
            if ($size > self::REFERENCE_TABLE_MAX_BYTES) {
                return array('ok' => false, 'tables' => array(), 'notes' => array(),
                    'message' => "Reference table '{$table}' is " . LibraryFunctions::format_bytes($size)
                        . ", over the " . LibraryFunctions::format_bytes(self::REFERENCE_TABLE_MAX_BYTES)
                        . " limit. A seeded table is meant to be configuration, not content. "
                        . "Either take it off TestDatabaseHelper::referenceTables() or raise the limit deliberately.");
            }

            $tables[] = $table;
        }

        // Outbound foreign keys must land inside the seeded set.
        foreach ($tables as $table) {
            $stmt = $pdo->prepare(
                "SELECT DISTINCT confrelid::regclass::text AS target
                 FROM pg_constraint
                 WHERE contype = 'f' AND conrelid = ('public.' || ?)::regclass"
            );
            $stmt->execute(array($table));
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $target) {
                $bare = preg_replace('/^public\./', '', (string)$target);
                // A self-referencing FK is exempt (the table IS seeded), but
                // note the limit of that: a data-only COPY checks each row as
                // it loads, so a child row arriving before its parent would
                // still fail the restore. No seeded table has any FK today;
                // if one gains a self-reference, seeding needs ordered inserts
                // or a deferrable constraint, decided then.
                if ($bare !== $table && !in_array($bare, $tables, true)) {
                    return array('ok' => false, 'tables' => array(), 'notes' => array(),
                        'message' => "Reference table '{$table}' has a foreign key to '{$bare}', which is not seeded. "
                            . "Its rows would point at rows the copy does not have. "
                            . "Either add '{$bare}' to TestDatabaseHelper::referenceTables() or drop '{$table}' from it.");
                }
            }
        }

        return array('ok' => true, 'message' => '', 'tables' => $tables, 'notes' => $notes);
    }

    /**
     * Set each seeded table's sequence past its highest existing id.
     *
     * setval(seq, max, true) leaves the next value at max+1. With no rows,
     * setval(seq, 1, false) leaves the next value at 1 — which is what an
     * untouched sequence would have done anyway, and is correct.
     *
     * The link from column to sequence is read out of the column DEFAULT, not
     * from pg_get_serial_sequence(). That function answers from the OWNED BY
     * dependency, and DatabaseUpdater creates sequences without one — so it
     * returns NULL for every column on this platform, in live as well as here,
     * and a sweep built on it would silently do nothing.
     *
     * @return true|string true, or an error message
     */
    /**
     * Seed the system and deleted-user placeholder rows (utils/create_install_sql.php
     * seeds the same two on a fresh install) and move the users sequence past
     * them, so the ids the platform reserves by constant are never handed to a
     * fixture user. Idempotent: rows already present are left alone.
     *
     * @return true|string true on success, otherwise the error message
     */
    private static function seedPlaceholderUsers($staging_db, $db_user, $password) {
        try {
            $pdo = new PDO("pgsql:host=localhost;port=5432;dbname={$staging_db}", $db_user, $password);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            $placeholders = array(
                array(User::USER_SYSTEM,  'System',  'system'),
                array(User::USER_DELETED, 'Deleted', 'deleted-user'),
            );
            $insert = $pdo->prepare(
                "INSERT INTO public.usr_users (usr_user_id, usr_first_name, usr_last_name, usr_username, usr_permission,
                     usr_is_activated, usr_email_is_verified, usr_password, usr_signup_date, usr_force_password_change, usr_timezone)
                 VALUES (:id, :first, 'User', :username, 0, false, false, '', CURRENT_DATE, false, 'America/New_York')
                 ON CONFLICT (usr_user_id) DO NOTHING");
            foreach ($placeholders as $row) {
                $insert->execute(array(':id' => $row[0], ':first' => $row[1], ':username' => $row[2]));
            }

            $reserved = max(User::USER_SYSTEM, User::USER_DELETED);
            $pdo->query(
                "SELECT setval('public.usr_users_usr_user_id_seq',
                               GREATEST((SELECT COALESCE(MAX(usr_user_id), 0) FROM public.usr_users), {$reserved}), true)");
            return true;
        } catch (PDOException $e) {
            return $e->getMessage();
        }
    }

    private static function advanceSequences($staging_db, $db_user, $password, array $tables) {
        try {
            $pdo = new PDO("pgsql:host=localhost;port=5432;dbname={$staging_db}", $db_user, $password);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            foreach ($tables as $table) {
                $stmt = $pdo->prepare(
                    "SELECT column_name, column_default
                     FROM information_schema.columns
                     WHERE table_schema = 'public' AND table_name = ?
                       AND column_default LIKE 'nextval(%'"
                );
                $stmt->execute(array($table));

                $quoted_table = 'public."' . str_replace('"', '""', $table) . '"';

                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    // nextval('seq_name'::regclass) — take what is inside the
                    // quotes and hand it back as a literal, which is a valid
                    // regclass reference however the name was quoted.
                    if (!preg_match("/nextval\('([^']+)'::regclass\)/", $row['column_default'], $m)) {
                        continue;
                    }
                    // Identifiers can't be bound; the column name comes from
                    // the catalog, not from user input.
                    $col = '"' . str_replace('"', '""', $row['column_name']) . '"';
                    $max = "(SELECT MAX({$col}) FROM {$quoted_table})";
                    $pdo->query("SELECT setval(" . $pdo->quote($m[1]) . ", COALESCE({$max}, 1), {$max} IS NOT NULL)");
                }
            }
        } catch (PDOException $e) {
            return $e->getMessage();
        }

        return true;
    }

    /**
     * Size of the live database, for showing the cost of a full copy at the
     * moment of choosing one.
     *
     * @return string|false e.g. "1303 MB", or false if it cannot be read
     */
    public static function liveDatabaseSize() {
        $settings = Globalvars::get_instance();
        try {
            $pdo = self::adminConnection($settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
            $stmt = $pdo->prepare("SELECT pg_size_pretty(pg_database_size(?))");
            $stmt->execute(array($settings->get_setting('dbname')));
            return $stmt->fetchColumn();
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Size of the test database, or false when no copy is provisioned.
     *
     * @return string|false
     */
    public static function testDatabaseSize() {
        $settings = Globalvars::get_instance();
        try {
            $pdo = self::adminConnection($settings->get_setting('dbusername'), $settings->get_setting('dbpassword'));
            $stmt = $pdo->prepare("SELECT pg_size_pretty(pg_database_size(datname)) FROM pg_database WHERE datname = ?");
            $stmt->execute(array($settings->get_setting('dbname_test')));
            $size = $stmt->fetchColumn();
            return ($size === false) ? false : $size;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * The site directory whose LIVE database carries this name, or null.
     *
     * Reads sibling configs by regex rather than including them — including one
     * would execute another site's PHP against this object.
     *
     * Unreadable neighbours simply do not match, which leaves behaviour exactly
     * as it was before this check existed rather than blocking on a permission
     * problem.
     *
     * @return string|null
     */
    private static function siteOwningDatabase($dbname) {
        $sites_dir = dirname(PathHelper::getSiteRoot());
        $this_site = PathHelper::getSiteRoot();

        $configs = glob($sites_dir . '/*/config/Globalvars_site.php');
        if ($configs === false) {
            return null;
        }

        foreach ($configs as $config) {
            $site = dirname(dirname($config));
            if ($site === $this_site) {
                continue; // this site's own dbname is checked separately
            }
            if (!is_readable($config)) {
                continue;
            }
            $contents = file_get_contents($config);
            if ($contents === false) {
                continue;
            }
            // Anchored to the assignment statement so a commented-out line
            // earlier in the file cannot supply the match.
            if (preg_match("/^\\s*\\\$this->settings\\['dbname'\\]\\s*=\\s*'([^']*)'/m", $contents, $m) && $m[1] === $dbname) {
                return $site;
            }
        }

        return null;
    }

    private static function adminConnection($db_user, $password) {
        $pdo = new PDO("pgsql:host=localhost;port=5432;dbname=postgres", $db_user, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    private static function terminateConnections($dbname, $db_user, $password) {
        try {
            $pdo = self::adminConnection($db_user, $password);
            $stmt = $pdo->prepare("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()");
            $stmt->execute(array($dbname));
        } catch (PDOException $e) {
            // Non-fatal — the drop that follows will surface a real blocker
        }
    }
}
