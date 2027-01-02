<?php
/**
 * Create Install SQL Generator Script
 *
 * Generates a fresh install SQL file with database schema and essential seed data.
 * Called during publish_upgrade to ensure install SQL is always up-to-date.
 *
 * Usage:
 *   php utils/create_install_sql.php VERSION [FILE] [--no-compress]
 *
 * Arguments:
 *   VERSION        Required. Version number for the install SQL (e.g., 0.67)
 *   FILE           Where to write it, gzip-compressed. A publish names the tree's own
 *                  maintenance_scripts/install_tools/joinery-install.sql.gz. Never a file in a
 *                  folder the web user can change: a publish runs this as root.
 *                  Without it: uploads/joinery-install-VERSION.sql.gz of this site, written as the
 *                  web user (WebFolder). The publisher of 0.8.810 and before calls it so and reads
 *                  the file there, and that publisher runs this script: the agent runs the publisher
 *                  the last release signed (joinery-agent primitives/signed_copy.go), so a publish
 *                  has the last release's publisher and this tree's scripts.
 *   --no-compress  Optional. Write plain SQL
 *
 * @version 1.14 - the schema is read as a backup's is, and holds nothing but tables, sequences, indexes and
 *                 constraints; the finished file is read as a new site reads it; the database writes the names of the
 *                 counters itself; a disk that fills up stops the run
 * @version 1.13 - runs without FILE again: 0.8.810's publisher names none, and its publish of the next release
 *                 stopped here (build, 2026-12-26)
 * @version 1.12 - the output file is named by the caller; it is no longer left in uploads/. It is written beside
 *                 that name and moved there whole: a run that stops part way leaves the last good file
 * @version 1.11 - folder deletes go through PathHelper::deleteTree(), which removes a link and never what it points to
 * @version 1.10 - fail() is declared never
 * @version 1.9 - email templates come from public_html/email_templates/ (step 8.9), not
 *                the publishing site's table (spec email_template_defaults)
 * @version 1.8 - the seeded accounts have usernames and no email: admin (user 1), system (2),
 *                deleted-user (3) (spec optional_username)
 * @version 1.7 - the admin menu rows carry no level: menus show what the reader may open
 * @version 1.6 - com_components ships only rows whose template file is in the tree
 *                and whose theme or plugin is published (component_ships)
 * @version 1.5 - each seed table's rows in primary-key order (PgDumpRowOrder), so a row
 *                updated on the publishing site does not show as a change
 * @version 1.4 - deterministic output: no timestamp line, a fixed pg_dump restrict
 *                key, a locked ("!") seed admin hash, gzip -n. The same schema
 *                yields the same bytes, so the file can be committed and compared
 *                (spec release_transparency D2)
 * @version 1.3 - every failure exits 1 (die() with a message exits 0)
 * @version 1.2 - the database name comes from the dbname bootstrap key
 * @version 1.1
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	die('This script can only be run from the command line.');
}

/**
 * Print what went wrong and stop with a failing exit status. die() with a
 * message exits 0, which a caller (publish_upgrade.php) reads as success.
 */
function fail($message): never {
	echo $message;
	exit(1);
}

/** Write a whole file, or stop: a disk that fills up leaves a short one. */
function put_whole(string $file, string $text): void {
	if (file_put_contents($file, $text) !== strlen($text)) {
		fail("ERROR: Could not write $file whole (disk full?)\n");
	}
}

/**
 * Read a file with the reader a new site puts the install SQL through before it
 * loads it (_dump_check.php, docs/deploy_and_upgrade.md § The database role), and
 * stop where it refuses. $only_data: refuse also what a backup does not hold
 * (a function, a trigger, a view, an extension), each named in the message.
 */
function demand_loadable(string $file, bool $only_data, string $what): void {
	$reader = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/_dump_check.php';
	$proc = proc_open(array('php', '-n', '-d', 'memory_limit=1G', '-d', 'display_errors=stderr', $reader, '--in', $file,
		...($only_data ? array() : array('--allow-unlisted'))),
		array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
	if (!is_resource($proc)) {
		fail("ERROR: Could not read {$what}: the reader did not start\n");
	}
	$said = trim((string)stream_get_contents($pipes[1]));
	fclose($pipes[1]);
	if (proc_close($proc) !== 0) {
		fail("ERROR: {$what} is not what a new site loads:\n" . $said . "\n");
	}
}

// ============================================================================
// SETUP AND ARGUMENT PARSING
// ============================================================================

// Disable PHP timeout for this script
set_time_limit(0);

// Parse command-line arguments
$version = null;
$final_output_path = '';
$compress = true;  // Default to compressed output

// Process arguments (check if running from command line)
if (isset($argc) && isset($argv)) {
    for ($i = 1; $i < $argc; $i++) {
        if ($argv[$i] === '--no-compress') {
            $compress = false;
        } else if (!$version) {
            $version = trim($argv[$i]);
        } else if ($final_output_path === '') {
            $final_output_path = $argv[$i];
        }
    }
}

if (!$version) {
    fail("ERROR: A version is required\n" .
        "Usage: php utils/create_install_sql.php VERSION [FILE] [--no-compress]\n" .
        "Example: php utils/create_install_sql.php 0.67 /tmp/joinery-install.sql.gz\n");
}

// Validate version format (X.XX or X.XX.X)
if (!preg_match('/^\d+\.\d+(\.\d+)?$/', $version)) {
    fail("ERROR: Invalid version format '$version'. Expected format: X.XX or X.XX.X (e.g., 0.8 or 0.8.1)\n");
}

echo "Creating install SQL file (version $version)...\n";
if (!$compress) {
    echo "Compression disabled (--no-compress flag detected)\n";
}

// ============================================================================
// LOAD WEB CONTEXT - BOOTSTRAP
// ============================================================================

// Bootstrap PathHelper by requiring it from the includes directory
// This is the proper way to load it for maintenance scripts
$includes_path = dirname(__DIR__) . '/includes/PathHelper.php';
if (!file_exists($includes_path)) {
    fail("ERROR: Cannot find PathHelper at: $includes_path\n");
}
require_once($includes_path);

// Also explicitly require DbConnector and Globalvars
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));

// Get singleton instances
$settings = Globalvars::get_instance();
$dbconnector = DbConnector::get_instance();

echo "[1/10] Validating version format...\n";

// ============================================================================
// DATABASE CONNECTION VALIDATION
// ============================================================================

echo "[2/10] Connecting to database...\n";

try {
    $dblink = $dbconnector->get_db_link();

    // Test connection with a simple query
    $test_sql = "SELECT version() as version";
    $q = $dblink->prepare($test_sql);
    $q->execute();
    $result = $q->fetch(PDO::FETCH_OBJ);

    if (!$result) {
        fail("ERROR: Could not connect to database or retrieve version\n");
    }

    // dbname is the bootstrap key every site's Globalvars_site.php carries.
    $db_name = $settings->get_setting('dbname');
    echo "   Connected to database '$db_name'\n";

} catch (Exception $e) {
    fail("ERROR: Database connection failed: " . $e->getMessage() . "\n");
}

// ============================================================================
// CHECK THE OUTPUT PATH
// ============================================================================

echo "[3/10] Checking the output directory...\n";

// With no FILE the output is made in the working directory and placed in uploads/ last.
$uploads_file = $final_output_path !== '' ? null
    : dirname(__DIR__, 2) . '/uploads/joinery-install-' . $version . '.sql' . ($compress ? '.gz' : '');
if ($uploads_file === null && !is_writable(dirname($final_output_path))) {
    fail("ERROR: Output directory is not there or not writable: " . dirname($final_output_path) . "\n");
}

echo "   Output will be written to: " . ($uploads_file ?? $final_output_path) . "\n";

// ============================================================================
// CREATE TEMPORARY WORKING DIRECTORY
// ============================================================================

echo "[4/10] Creating temporary working directory...\n";

$temp_dir = '/tmp/joinery-install-' . uniqid();
if (!mkdir($temp_dir, 0700, true)) {
    fail("ERROR: Could not create temporary directory at $temp_dir\n");
}

echo "   Working directory: $temp_dir\n";

// Register cleanup function to remove temp directory on exit
register_shutdown_function(function() use ($temp_dir) {
    PathHelper::deleteTree($temp_dir);
});

// ============================================================================
// EXPORT DATABASE SCHEMA
// ============================================================================

echo "[5/10] Exporting database schema...\n";

$schema_file = $temp_dir . '/schema.sql';

// Get database credentials from settings. These are the keys Globalvars_site.php
// actually defines; the password is never put on the command line, so it cannot
// show up in `ps` or a shell history while a publish runs.
$db_user     = $settings->get_setting('dbusername') ?: 'postgres';
$db_name     = $settings->get_setting('dbname') ?: 'joinerytest';
$db_password = $settings->get_setting('dbpassword');

/**
 * Run pg_dump and return its stdout, or die naming what went wrong.
 *
 * The exit code is the only trustworthy signal. pg_dump reports failure on
 * stderr in lower case ("pg_dump: error: ..."), so scanning stdout for the word
 * ERROR misses an authentication failure completely — and because the message
 * is text, it lands in the .sql file and ships as though it were schema. A
 * release built that way installs no tables at all.
 *
 * proc_open rather than exec(): stdout must survive byte for byte, including
 * trailing whitespace that exec() strips, and stderr has to stay separate from
 * it rather than being folded in with 2>&1.
 */
function pg_dump_or_die(array $args, ?string $password, string $what) {
    $cmd = 'pg_dump';
    // pg_dump 16.10+ wraps its output in \restrict <token> ... \unrestrict
    // <token> with a random token per run (alphanumeric only). A fixed token keeps the dump a
    // function of the schema alone, which is what lets the committed file be
    // compared across publishes (spec release_transparency D2).
    $args[] = '--restrict-key=joineryinstall';
    foreach ($args as $arg) {
        $cmd .= ' ' . (preg_match('/^--[a-z-]+$/', $arg) ? $arg : escapeshellarg($arg));
    }

    $env = $_ENV + ['PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
    if ($password !== null && $password !== '') {
        $env['PGPASSWORD'] = $password;
    }

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes, NULL, $env);
    if (!is_resource($proc)) {
        fail("ERROR: could not run pg_dump for {$what}\n");
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit_code = proc_close($proc);

    if ($exit_code !== 0) {
        fail("ERROR: pg_dump failed for {$what} (exit {$exit_code}):\n"
            . trim($stderr) . "\n");
    }

    return $stdout;
}

/**
 * Whether a component row belongs in the install SQL: its template file is in
 * this tree, and when it lives in a theme or plugin, that theme or plugin is
 * published. com_components keeps rows for themes long removed (switched off,
 * never deleted), and their placeholder text is whatever the theme's client
 * wrote. An install that receives the theme gets its rows from the theme sync.
 */
function component_ships(string $template): bool {
    if ($template === '' || $template === '\\N') {
        return false;
    }
    if (strpos($template, '/') === false) {
        return true;   // legacy filename-only row: resolved through the active theme
    }
    if (!file_exists(PathHelper::getIncludePath($template))) {
        return false;
    }
    if (preg_match('#^(theme|plugins)/([^/]+)/#', $template, $m)) {
        $manifest = PathHelper::getIncludePath($m[1] . '/' . $m[2] . '/' . ($m[1] === 'theme' ? 'theme.json' : 'plugin.json'));
        $data = is_file($manifest) ? json_decode(file_get_contents($manifest), true) : null;
        if (!is_array($data) || !($data['included_in_publish'] ?? true) || !empty($data['deprecated'])) {
            return false;
        }
    }
    return true;
}

/**
 * $dump (pg_dump --data-only of com_components) without the rows component_ships()
 * refuses. In COPY text format a row is a line and a field is a tab-separated part.
 */
function drop_unshipped_components(string $dump, array &$dropped): string {
    $lines = explode("\n", $dump);
    $out = array();
    $at = null;
    $in_copy = false;
    foreach ($lines as $line) {
        if (!$in_copy) {
            if (preg_match('/^COPY \S+ \((.*)\) FROM stdin;$/', $line, $m)) {
                $columns = array_map(function ($c) { return trim(trim($c), '"'); }, explode(',', $m[1]));
                $at = array_search('com_template_file', $columns, true);
                if ($at === false) {
                    fail("ERROR: com_components COPY block has no com_template_file column\n");
                }
                $in_copy = true;
            }
            $out[] = $line;
            continue;
        }
        if ($line === '\\.') {
            $in_copy = false;
            $out[] = $line;
            continue;
        }
        $template = explode("\t", $line)[$at] ?? '';
        if (component_ships($template)) {
            $out[] = $line;
        } else {
            $dropped[] = $template;
        }
    }
    return implode("\n", $out);
}

$schema_output = pg_dump_or_die([
    '-U', $db_user,
    '-d', $db_name,
    '--schema-only', '--no-owner', '--no-privileges',
    '--no-tablespaces', '--no-security-labels', '--no-comments',
], $db_password, 'schema export');

if (trim($schema_output) === '') {
    fail("ERROR: Schema export produced empty output\n");
}

// A schema dump with no CREATE TABLE in it is not a schema, whatever pg_dump
// exited with. This is the assertion that would have stopped a corrupt install
// file from being published.
if (strpos($schema_output, 'CREATE TABLE') === false) {
    fail("ERROR: Schema export contains no CREATE TABLE statements\n");
}

put_whole($schema_file, $schema_output);
// This database is the publishing site's own, and every new site gets its layout.
demand_loadable($schema_file, true, "The layout of the database '$db_name'");
echo "   Schema export complete (" . filesize($schema_file) . " bytes)\n";

// ============================================================================
// EXPORT DATA FROM ESSENTIAL TABLES
// ============================================================================

echo "[6/10] Exporting essential table data...\n";

// List of essential tables to export (from spec)
// Note: stg_settings is NOT included here - we use explicit INSERTs for settings
// to avoid exporting site-specific values (API keys, paths, etc.)
// Note: amu_admin_menus is NOT included here - core menu rows are generated
// from admin_menus.json (see step 8.8); plugin menu rows seed at activation time.
// Note: emt_email_templates is NOT included here - core templates are generated
// from email_templates/ (see step 8.9); plugin templates ship with their plugin.
$essential_tables = [
    'cco_country_codes',  // Country reference data
    'zone',               // Timezone names (IANA)
    'com_components'      // Page components (all Bootstrap-based, work with falcon theme)
];

$data_files = [];

foreach ($essential_tables as $table) {
    // Get row count for this table
    $count_sql = "SELECT COUNT(*) as count FROM $table";
    $q = $dblink->prepare($count_sql);

    try {
        $q->execute();
        $count_result = $q->fetch(PDO::FETCH_OBJ);
        $row_count = $count_result->count ?? 0;
    } catch (Exception $e) {
        echo "   WARNING: Could not count rows in table '$table': " . $e->getMessage() . "\n";
        $row_count = 0;
    }

    // Export table data using pg_dump with COPY format
    $table_file = $temp_dir . '/' . $table . '.sql';

    $table_output = pg_dump_or_die([
        '-U', $db_user,
        '-d', $db_name,
        '--data-only', '--no-owner', '--no-privileges',
        '--table=' . $table,
    ], $db_password, "data export of table '{$table}'");

    if ($table_output === null || $table_output === '') {
        echo "   Skipping table '$table' (no data or export failed)\n";
        continue;
    }

    // pg_dump writes rows in on-disk order, which an update changes; key order
    // keeps a row merely updated here from showing as a change in the file.
    $key_q = $dblink->prepare(
        "SELECT a.attname FROM pg_index i
         JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
         WHERE i.indrelid = :table::regclass AND i.indisprimary
         ORDER BY array_position(i.indkey::int2[], a.attnum)");
    $key_q->execute([':table' => 'public.' . $table]);
    $table_output = PgDumpRowOrder::sort($table_output, $key_q->fetchAll(PDO::FETCH_COLUMN));

    if ($table === 'com_components') {
        $dropped = array();
        $table_output = drop_unshipped_components($table_output, $dropped);
        foreach ($dropped as $template) {
            echo "   Left out component row for unshipped template: $template\n";
        }
        $row_count -= count($dropped);
    }

    put_whole($table_file, $table_output);
    $data_files[$table] = $table_file;
    echo "   Exported $table ($row_count rows)\n";
}

// ============================================================================
// GENERATE DEFAULT USERS (Admin, System, Deleted)
// ============================================================================

echo "[7/10] Generating default users...\n";

// The seeded admin account ships with no usable password: its hash column holds
// "!", the marker a locked Unix account carries. No plaintext has ever existed
// for it — password_verify() and the phpass fallback both refuse it for every
// input — so it is not a shared credential, and it is the same bytes on every
// run, which a random-salted hash was not (the install SQL is committed and
// compared across publishes, spec release_transparency D2).
//
// _site_init.sh gives the account a real password at install time (generated per
// site, or the one the owner chose on a deploy form). Anything that restores this
// SQL by hand sets one with maintenance_scripts/sysadmin_tools/reset_admin_password.php.
$bcrypt_hash = '!';

// Create admin user SQL (user_id 1) - explicit ID to ensure correct ordering
$admin_user_sql = sprintf(
    "-- Default admin user (username: admin, no email). The password hash below has no\n" .
    "-- known plaintext; a password (and, when given, an email) is set at install time.\n" .
    "INSERT INTO public.usr_users (usr_user_id, usr_first_name, usr_last_name, usr_email, usr_username, usr_permission, " .
    "usr_is_activated, usr_email_is_verified, usr_password, usr_signup_date, usr_force_password_change, usr_timezone) " .
    "VALUES (1, 'Admin', '', NULL, 'admin', 10, true, false, '%s', CURRENT_DATE, true, 'America/New_York');\n\n",
    $bcrypt_hash
);

// Create system user SQL (user_id 2) - used for system-generated actions.
// It is an attribution id, never a login: nothing reads its permission, so it holds none.
$system_user_sql = "-- System user (user_id 2) - used for system-generated actions\n" .
    "INSERT INTO public.usr_users (usr_user_id, usr_first_name, usr_last_name, usr_email, usr_username, usr_permission, " .
    "usr_is_activated, usr_email_is_verified, usr_password, usr_signup_date, usr_force_password_change, usr_timezone) " .
    "VALUES (2, 'System', 'User', NULL, 'system', 0, false, false, '', CURRENT_DATE, false, 'America/New_York');\n\n";

// Create deleted user SQL (user_id 3) - placeholder for reassigning ownership when users are deleted
$deleted_user_sql = "-- Deleted user (user_id 3) - placeholder for reassigning ownership when users are deleted\n" .
    "INSERT INTO public.usr_users (usr_user_id, usr_first_name, usr_last_name, usr_email, usr_username, usr_permission, " .
    "usr_is_activated, usr_email_is_verified, usr_password, usr_signup_date, usr_force_password_change, usr_timezone) " .
    "VALUES (3, 'Deleted', 'User', NULL, 'deleted-user', 0, false, false, '', CURRENT_DATE, false, 'America/New_York');\n\n" .
    "-- Reset usr_users sequence to start after default users\n" .
    "SELECT setval('public.usr_users_usr_user_id_seq', 3, true);\n";

$admin_file = $temp_dir . '/admin_user.sql';
put_whole($admin_file, $admin_user_sql . $system_user_sql . $deleted_user_sql);
echo "   Generated admin user (username admin, no usable password until install)\n";
echo "   Generated system user (user_id 2)\n";
echo "   Generated deleted user (user_id 3)\n";

// ============================================================================
// GENERATE DEFAULT AGENT FILE ROW (Customer baseline CLAUDE.md)
// ============================================================================
//
// Seeds a single "Customer baseline" row into agf_agent_files with the curated
// customer-facing agent instructions from maintenance_scripts/install_tools/
// default_agents_template.md. agf_last_written_time is left NULL so the upgrade
// regenerate step skips the row until the customer explicitly opts in via
// "Write to disk" in admin.

echo "[7.5/10] Generating default agent file row...\n";

$agent_file = null;
$agent_template_path = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/default_agents_template.md';
if (file_exists($agent_template_path)) {
    $agent_template_content = file_get_contents($agent_template_path);
    if ($agent_template_content === false) {
        echo "   WARNING: Could not read default_agents_template.md — skipping agent file seed\n";
    } else {
        // Compute normalized SHA-256 so the upgrade template-check step can
        // recognise this row as in-sync with the shipping template on day one.
        // Normalization here must match AgentFile::normalize_content() exactly.
        $normalized = str_replace(array("\r\n", "\r"), "\n", $agent_template_content);
        $lines = explode("\n", $normalized);
        foreach ($lines as $i => $line) {
            $lines[$i] = rtrim($line, " \t");
        }
        $normalized = implode("\n", $lines);
        $baseline_hash = hash('sha256', $normalized);

        $agent_file_sql = "-- Customer baseline agent file row.\n"
            . "-- agf_last_written_time is NULL — upgrade regenerate skips never-written rows,\n"
            . "-- so the customer must explicitly click 'Write to disk' in admin to opt in.\n"
            . "-- agf_template_baseline_hash records which template version seeded this row,\n"
            . "-- so update_database can detect later upgrades and surface them as candidates.\n"
            . "INSERT INTO public.agf_agent_files (agf_name, agf_target_filenames, agf_content, agf_template_baseline_hash, agf_create_time)\n"
            . "VALUES ('Customer baseline', '[\"CLAUDE.md\"]'::jsonb, \$agf\$"
            . $agent_template_content
            . "\$agf\$, '" . $baseline_hash . "', now());\n\n";

        $agent_file = $temp_dir . '/agent_file.sql';
        put_whole($agent_file, $agent_file_sql);
        echo "   Generated agent file row (" . strlen($agent_template_content) . " bytes from template, baseline_hash=" . substr($baseline_hash, 0, 12) . "...)\n";
    }
} else {
    echo "   WARNING: default_agents_template.md not found at $agent_template_path — skipping agent file seed\n";
}

// ============================================================================
// ASSEMBLE FINAL SQL FILE
// ============================================================================

echo "[8/10] Assembling final SQL file...\n";

// Assembled in memory and written in one piece, so a write that fails is seen
$temp_output = $temp_dir . '/complete.sql';
$output_handle = fopen('php://memory', 'w+');

// Write header with metadata. No timestamp: the file is a function of the
// schema and the version, nothing else, so two runs against the same schema
// are the same bytes (spec release_transparency D2).
$header = <<<SQL
--
-- PostgreSQL database dump
--
-- Generated by: create_install_sql.php
-- Database version: {$version}
--
-- This file contains the complete database schema and essential seed data
-- for a fresh Joinery installation. It is generated on demand during the
-- publish_upgrade process to ensure install SQL is always up-to-date.
--
-- Seeded admin account: username admin (no email until install sets one)
--
-- Its password hash has no known plaintext. install.sh sets a real password when
-- it creates the site. If you restore this file by hand, set one with:
--   php maintenance_scripts/sysadmin_tools/reset_admin_password.php
--

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SET check_function_bodies = false;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: public; Type: SCHEMA; Schema: -; Owner: -
--

CREATE SCHEMA IF NOT EXISTS public;

--
-- Name: SCHEMA public; Type: COMMENT; Schema: -; Owner: -
--

COMMENT ON SCHEMA public IS 'standard public schema';

SET search_path = public, pg_catalog;

SQL;

fwrite($output_handle, $header);

// Write schema
$schema_content = file_get_contents($schema_file);
if ($schema_content) {
    fwrite($output_handle, "\n-- ============================================================================\n");
    fwrite($output_handle, "-- TABLE AND CONSTRAINT DEFINITIONS\n");
    fwrite($output_handle, "-- ============================================================================\n\n");
    fwrite($output_handle, $schema_content);
}

// Write data for each essential table
if (!empty($data_files)) {
    fwrite($output_handle, "\n-- ============================================================================\n");
    fwrite($output_handle, "-- ESSENTIAL SEED DATA\n");
    fwrite($output_handle, "-- ============================================================================\n\n");

    foreach ($data_files as $table => $file) {
        $data_content = file_get_contents($file);
        if ($data_content) {
            fwrite($output_handle, "-- Data for table: $table\n");
            fwrite($output_handle, $data_content);
            fwrite($output_handle, "\n");
        }
    }
}

// Write default users data (admin, system, deleted)
fwrite($output_handle, "\n-- ============================================================================\n");
fwrite($output_handle, "-- DEFAULT USERS (Admin, System, Deleted)\n");
fwrite($output_handle, "-- ============================================================================\n\n");
fwrite($output_handle, file_get_contents($admin_file));

// Write default agent file row (if generated)
if ($agent_file && file_exists($agent_file)) {
    fwrite($output_handle, "\n-- ============================================================================\n");
    fwrite($output_handle, "-- DEFAULT AGENT FILE (Customer baseline)\n");
    fwrite($output_handle, "-- ============================================================================\n\n");
    fwrite($output_handle, file_get_contents($agent_file));
}

// ============================================================================
// GENERATE SEQUENCE RESET STATEMENTS
// ============================================================================

echo "[8.5/10] Generating sequence reset statements...\n";

fwrite($output_handle, "\n-- ============================================================================\n");
fwrite($output_handle, "-- SEQUENCE RESETS\n");
fwrite($output_handle, "-- Reset sequences to match imported data to prevent duplicate key errors\n");
fwrite($output_handle, "-- ============================================================================\n\n");

$sequence_count = 0;

// Query to find sequences and their associated tables/columns. The names go into
// SQL, so the database quotes each one: sequence_name is a whole string literal.
$seq_sql = "
    SELECT
        pg_catalog.format('%L', pg_catalog.format('%I.%I', n.nspname, s.relname)) as sequence_name,
        pg_catalog.format('%I.%I', tn.nspname, t.relname) as table_name,
        pg_catalog.format('%I', a.attname) as column_name
    FROM pg_class s
    JOIN pg_namespace n ON n.oid = s.relnamespace
    JOIN pg_depend d ON d.objid = s.oid
    JOIN pg_class t ON d.refobjid = t.oid
    JOIN pg_namespace tn ON tn.oid = t.relnamespace
    JOIN pg_attribute a ON (a.attrelid = t.oid AND a.attnum = d.refobjsubid)
    WHERE s.relkind = 'S'
    AND t.relname = ANY(:tables)
";

try {
    $q = $dblink->prepare($seq_sql);
    $q->execute([':tables' => '{' . implode(',', $essential_tables) . '}']);
    $sequences = $q->fetchAll(PDO::FETCH_ASSOC);

    foreach ($sequences as $seq) {
        $table = $seq['table_name'];
        $column = $seq['column_name'];
        $sequence = $seq['sequence_name'];

        // Get max value for this column
        $max_sql = "SELECT COALESCE(MAX($column), 0) as max_val FROM $table";
        $max_q = $dblink->prepare($max_sql);
        $max_q->execute();
        $max_result = $max_q->fetch(PDO::FETCH_ASSOC);
        $max_val = (int)($max_result['max_val'] ?? 0);

        if ($max_val > 0) {
            $setval_sql = "SELECT pg_catalog.setval($sequence, $max_val, true);\n";
            fwrite($output_handle, $setval_sql);
            echo "   Reset $sequence to $max_val\n";
            $sequence_count++;
        }
    }
} catch (Exception $e) {
    echo "   WARNING: Could not query sequences: " . $e->getMessage() . "\n";
}

// Note: usr_users sequence is reset to 3 in the DEFAULT USERS section
// after inserting the three default users (admin, system, deleted) with explicit IDs

echo "   Generated $sequence_count sequence reset statements\n";

// ============================================================================
// GENERATE MIGRATION BASELINE
// ============================================================================

echo "[8.6/10] Generating migration baseline...\n";

fwrite($output_handle, "\n-- ============================================================================\n");
fwrite($output_handle, "-- MIGRATION BASELINE\n");
fwrite($output_handle, "-- Mark all historical migrations as 'already applied' for fresh installs\n");
fwrite($output_handle, "-- This prevents old migrations from running on new installations\n");
fwrite($output_handle, "-- ============================================================================\n\n");

// Load migrations from migrations.php
$migrations = [];
require_once(PathHelper::getIncludePath('migrations/migrations.php'));

$migration_count = 0;

/**
 * Normalize SQL before hashing (same logic as Migration class)
 */
function normalize_sql_for_hash($sql) {
    $sql = preg_replace('/\s+/', ' ', $sql);
    $sql = trim($sql);
    $sql = rtrim($sql, ';');
    return $sql;
}

foreach ($migrations as $migration) {
    $migration_hash = null;
    $migration_sql = null;
    $migration_file = null;

    // Generate hash based on migration type (same logic as Migration::shouldRunMigration)
    if (isset($migration['migration_sql']) && !empty($migration['migration_sql'])) {
        $normalized_sql = normalize_sql_for_hash($migration['migration_sql']);
        $migration_hash = md5($normalized_sql);
        // Use raw SQL - we'll use dollar-quoting in the INSERT to avoid escaping issues
        $migration_sql = $migration['migration_sql'];
    } elseif (isset($migration['migration_file']) && !empty($migration['migration_file'])) {
        $migration_file_path = PathHelper::getIncludePath('migrations/' . $migration['migration_file']);
        if (file_exists($migration_file_path)) {
            $migration_hash = md5_file($migration_file_path);
            $migration_file = addslashes($migration['migration_file']);
        } else {
            echo "   WARNING: Migration file not found: {$migration['migration_file']}\n";
            continue;
        }
    } else {
        // Skip empty migrations
        continue;
    }

    $db_version = floatval($migration['database_version']);

    // Generate INSERT statement for this migration
    // Use public. prefix since pg_dump sets search_path to empty
    $insert_sql = "INSERT INTO public.mig_migrations (mig_version, mig_name, mig_hash, mig_success, mig_output, mig_create_time";
    if ($migration_sql) {
        $insert_sql .= ", mig_sql";
    }
    if ($migration_file) {
        $insert_sql .= ", mig_file";
    }
    $insert_sql .= ") VALUES ($db_version, 'Baseline migration $db_version', '$migration_hash', true, 'Pre-applied during fresh install', CURRENT_TIMESTAMP";
    if ($migration_sql) {
        // Use dollar-quoting to avoid escaping issues with embedded SQL
        // The $mig$ tag is unique enough to avoid conflicts with migration content
        $insert_sql .= ", \$mig\$" . $migration_sql . "\$mig\$";
    }
    if ($migration_file) {
        $insert_sql .= ", '$migration_file'";
    }
    $insert_sql .= ");\n";

    fwrite($output_handle, $insert_sql);
    $migration_count++;
}

// Reset mig_migrations sequence
fwrite($output_handle, "\n-- Reset mig_migrations sequence\n");
fwrite($output_handle, "SELECT pg_catalog.setval('public.mig_migrations_mig_migration_id_seq', $migration_count, true);\n");

echo "   Generated baseline for $migration_count migrations\n";

// ============================================================================
// DEFAULT SETTINGS
// Generate explicit INSERT statements for settings needed in a fresh install.
// This avoids exporting site-specific values (API keys, paths, credentials).
// ============================================================================

echo "[8.7/10] Generating default settings from settings.json...\n";

fwrite($output_handle, "\n-- ============================================================================\n");
fwrite($output_handle, "-- DEFAULT SETTINGS\n");
fwrite($output_handle, "-- Read directly from public_html/settings.json (single source of truth).\n");
fwrite($output_handle, "-- Plugin-owned settings are seeded by PluginManager on plugin activate.\n");
fwrite($output_handle, "-- ============================================================================\n\n");

$settings_json_path = PathHelper::getIncludePath('settings.json');
if (!file_exists($settings_json_path)) {
    fail("ERROR: settings.json not found at $settings_json_path\n");
}
$settings_json = json_decode(file_get_contents($settings_json_path), true);
if (!is_array($settings_json) || !isset($settings_json['settings']) || !is_array($settings_json['settings'])) {
    fail("ERROR: settings.json is missing the 'settings' array or is not valid JSON\n");
}

$setting_id = 1;
foreach ($settings_json['settings'] as $idx => $setting) {
    if (empty($setting['name'])) {
        fail("ERROR: settings.json entry at index $idx is missing 'name'\n");
    }
    $name = $setting['name'];
    $value = $setting['default'] ?? '';
    $escaped_value = str_replace("'", "''", $value);
    fwrite($output_handle, "INSERT INTO public.stg_settings (stg_setting_id, stg_name, stg_value, stg_usr_user_id, stg_create_time, stg_group_name) ");
    fwrite($output_handle, "VALUES ($setting_id, '$name', '$escaped_value', 1, CURRENT_TIMESTAMP, 'general');\n");
    $setting_id++;
}

// Reset stg_settings sequence
fwrite($output_handle, "\n-- Reset stg_settings sequence\n");
fwrite($output_handle, "SELECT pg_catalog.setval('public.stg_settings_stg_setting_id_seq', $setting_id, true);\n\n");

echo "   Generated " . count($settings_json['settings']) . " default settings from settings.json\n";

// ============================================================================
// CORE ADMIN/PROFILE MENUS
// Read from public_html/admin_menus.json. Plugin-owned menu rows are NOT
// included here - they are seeded by PluginManager on plugin activate.
// ============================================================================

echo "[8.8/10] Generating core menus from admin_menus.json...\n";

fwrite($output_handle, "\n-- ============================================================================\n");
fwrite($output_handle, "-- CORE ADMIN/PROFILE MENUS\n");
fwrite($output_handle, "-- Read directly from public_html/admin_menus.json (single source of truth).\n");
fwrite($output_handle, "-- Plugin-owned menu rows seed at plugin activation via PluginManager::syncMenus().\n");
fwrite($output_handle, "-- Children resolve their parent via subquery on amu_slug (unique).\n");
fwrite($output_handle, "-- ============================================================================\n\n");

$menus_json_path = PathHelper::getIncludePath('admin_menus.json');
if (!file_exists($menus_json_path)) {
    fail("ERROR: admin_menus.json not found at $menus_json_path\n");
}
$menus_data = json_decode(file_get_contents($menus_json_path), true);
if (!is_array($menus_data)) {
    fail("ERROR: admin_menus.json is not valid JSON\n");
}

$pg_escape = function($v) {
    return str_replace("'", "''", $v);
};

/**
 * Emit one INSERT row for amu_admin_menus. The PK column is omitted so the
 * sequence assigns the id; if $parent_slug is non-null, the parent_menu_id is
 * resolved via subquery on amu_slug (guaranteed unique by Phase 2).
 */
$write_menu_insert = function($handle, $entry, $location, $visibility) use ($pg_escape) {
    foreach (['slug', 'title', 'order', 'permission'] as $f) {
        if (!isset($entry[$f]) && $f !== 'permission') {
            fail("ERROR: admin_menus.json entry missing required field '$f' (slug=" . ($entry['slug'] ?? '?') . ")\n");
        }
    }
    $slug = $entry['slug'];
    $title = $pg_escape($entry['title']);
    $url = $pg_escape($entry['url'] ?? '');
    $order = (int)$entry['order'];
    $icon = isset($entry['icon']) ? "'" . $pg_escape($entry['icon']) . "'" : 'NULL';
    $setting_activate = isset($entry['settingActivate']) ? "'" . $pg_escape($entry['settingActivate']) . "'" : 'NULL';
    $parent_expr = !empty($entry['parent'])
        ? "(SELECT amu_admin_menu_id FROM public.amu_admin_menus WHERE amu_slug = '" . $pg_escape($entry['parent']) . "')"
        : 'NULL';

    $sql = "INSERT INTO public.amu_admin_menus "
         . "(amu_menudisplay, amu_slug, amu_defaultpage, amu_parent_menu_id, amu_order, amu_icon, amu_setting_activate, amu_disable, amu_location, amu_visibility) "
         . "VALUES ('$title', '" . $pg_escape($slug) . "', '$url', $parent_expr, $order, $icon, $setting_activate, 0, '" . $pg_escape($location) . "', '" . $pg_escape($visibility) . "');\n";
    fwrite($handle, $sql);
};

// adminMenu: parents first, then children (children reference parent via subquery on amu_slug).
$admin_items = $menus_data['adminMenu'] ?? [];
$admin_parents = [];
$admin_children = [];
foreach ($admin_items as $item) {
    if (!empty($item['parent'])) {
        $admin_children[] = $item;
    } else {
        $admin_parents[] = $item;
    }
}

fwrite($output_handle, "-- adminMenu parents\n");
foreach ($admin_parents as $item) {
    $write_menu_insert($output_handle, $item, 'admin_sidebar', 'in');
}
fwrite($output_handle, "\n-- adminMenu children\n");
foreach ($admin_children as $item) {
    $write_menu_insert($output_handle, $item, 'admin_sidebar', 'in');
}

// profileMenu: location user_dropdown, visibility from row (default 'in').
$profile_items = $menus_data['profileMenu'] ?? [];
fwrite($output_handle, "\n-- profileMenu (user_dropdown)\n");
foreach ($profile_items as $item) {
    $visibility = $item['visibility'] ?? 'in';
    $write_menu_insert($output_handle, $item, 'user_dropdown', $visibility);
}

// Reset amu_admin_menus sequence to the row count we just inserted.
$menu_total = count($admin_items) + count($profile_items);
fwrite($output_handle, "\n-- Reset amu_admin_menus sequence\n");
fwrite($output_handle, "SELECT pg_catalog.setval('public.amu_admin_menus_amu_admin_menu_id_seq', "
    . "(SELECT COALESCE(MAX(amu_admin_menu_id), $menu_total) FROM public.amu_admin_menus), true);\n\n");

echo "   Generated " . count($admin_items) . " adminMenu rows + " . count($profile_items) . " profileMenu rows\n";

// ============================================================================
// CORE EMAIL TEMPLATES
// Read from public_html/email_templates/. The publishing site's own rows are
// not dumped: they are that site's wording, not the defaults.
// ============================================================================

echo "[8.9/10] Generating core email templates from email_templates/...\n";

fwrite($output_handle, "\n-- ============================================================================\n");
fwrite($output_handle, "-- CORE EMAIL TEMPLATES\n");
fwrite($output_handle, "-- Read directly from public_html/email_templates/ (single source of truth).\n");
fwrite($output_handle, "-- Plugin-owned templates are inserted by the plugin's migrations at activation.\n");
fwrite($output_handle, "-- ============================================================================\n\n");

try {
    $email_templates = EmailTemplateDefaults::all();
} catch (RuntimeException $e) {
    fail("ERROR: " . $e->getMessage() . "\n");
}
foreach ($email_templates as $template) {
    // Dollar-quoted like the migration SQL above, with a tag no template contains.
    foreach (array('subject', 'body') as $field) {
        if (strpos($template[$field], '$emt$') !== false) {
            fail("ERROR: email template {$template['name']} contains the quoting tag \$emt\$\n");
        }
    }
    fwrite($output_handle, "INSERT INTO public.emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time) "
        . "VALUES ('" . $pg_escape($template['name']) . "', " . (int)$template['type'] . ", "
        . "\$emt\$" . $template['subject'] . "\$emt\$, \$emt\$" . $template['body'] . "\$emt\$, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);\n");
}

echo "   Generated " . count($email_templates) . " email templates\n";

// Write footer
$footer = <<<SQL

--
-- PostgreSQL database dump complete
--

SQL;

fwrite($output_handle, $footer);
rewind($output_handle);
put_whole($temp_output, (string)stream_get_contents($output_handle));
fclose($output_handle);
demand_loadable($temp_output, false, 'The install SQL');

// Every new site starts from this file. One organisation's own name in it
// reaches every site's members, which is what shipped Integral Zen's account
// emails to every install (spec email_template_defaults).
if (preg_match('/integral\s*zen/i', file_get_contents($temp_output))) {
    fail("ERROR: the install SQL names Integral Zen; a seed table carries one site's own content\n");
}

// ============================================================================
// COMPRESS OUTPUT IF REQUESTED
// ============================================================================

// Written beside its place and moved there last, so the file there is always a
// whole one: a publish that stops here leaves the one it found.
$new_output = ($uploads_file === null ? $final_output_path : $temp_dir . '/joinery-install.sql') . '.new';

if ($compress) {
    echo "[9/10] Compressing output file...\n";

    // gzip -n: no original name and no timestamp in the gzip header, so the
    // compressed bytes depend on the SQL alone.
    $gzip_cmd = sprintf(
        'gzip -n -c %s > %s',
        escapeshellarg($temp_output),
        escapeshellarg($new_output)
    );

    $exit_code = 0;
    exec($gzip_cmd, $output, $exit_code);

    if ($exit_code !== 0) {
        @unlink($new_output);
        fail("ERROR: Failed to compress output file (exit code $exit_code)\n");
    }

    echo "   Compressed to " . number_format(filesize($new_output)) . " bytes\n";
} elseif (!copy($temp_output, $new_output)) {
    @unlink($new_output);
    fail("ERROR: Failed to copy output file to final location\n");
}

// ============================================================================
// VERIFY OUTPUT FILE
// ============================================================================

echo "[10/10] Verifying output file...\n";

$file_size = is_file($new_output) ? (int)filesize($new_output) : 0;
if ($file_size === 0) {
    @unlink($new_output);
    fail("ERROR: Output file was not created, or is empty\n");
}

if ($uploads_file !== null) {
    try {
        WebFolder::place($new_output, $uploads_file);
    } catch (Exception $e) {
        fail("ERROR: Output file could not be put in place: " . $e->getMessage() . "\n");
    }
    $final_output_path = $uploads_file;
} elseif (!rename($new_output, $final_output_path)) {
    @unlink($new_output);
    fail("ERROR: Output file could not be put in place\n");
}

echo "   File created successfully (" . number_format($file_size) . " bytes)\n";

// ============================================================================
// REPORT SUCCESS
// ============================================================================

$table_count = count($data_files) + 1; // +1 for admin user
$file_size_mb = round($file_size / 1024 / 1024, 2);

echo "\n" . str_repeat("=", 70) . "\n";
echo "SUCCESS: Install SQL created\n";
echo str_repeat("=", 70) . "\n";
echo "Location:          $final_output_path\n";
echo "File size:         $file_size_mb MB (" . number_format($file_size) . " bytes)\n";
echo "Database version:  $version\n";
echo "Tables with data:  " . count($data_files) . "\n";
echo "Compression:       " . ($compress ? "Enabled (gzip)" : "Disabled") . "\n";
echo "Default admin:     username admin (password set at install time)\n";
echo "Generated at:      " . date('Y-m-d H:i:s T') . "\n";
echo str_repeat("=", 70) . "\n\n";

exit(0);
?>