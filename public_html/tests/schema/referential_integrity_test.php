<?php
/** @joinery-test
 * name: referential_integrity
 * tier: safe
 * env: dev-only
 * needs: []
 */
/**
 * Standing referential-integrity gate (read-only).
 *
 * Turns "no residue, no drift" into a red/green signal in every gate run:
 *
 *   1. Every 'foreign_key' field-spec declaration is materialized in the DB
 *      with the declared referenced column and ON DELETE action.
 *   2. Zero orphan child rows under every declared foreign key.
 *   3. No serial sequence is behind MAX(pkey) — a behind sequence means the
 *      next INSERT reuses a primary key, re-attaching whatever orphaned
 *      references the old ID left behind (the vault-suite flakiness root
 *      cause; see specs/test_gate_flakiness.md).
 *   4. No stray harness fixtures survive (harnesstest_% users, vault-test-%
 *      passkey credentials, and the 'HarnessTest ...' named families) — a leak
 *      here names its leaker's table instead of surfacing later as
 *      unexplainable flakiness in an unrelated suite, or as phantom rows
 *      someone eventually notices in an admin screen.
 *
 * This file stays a pure read (tier safe promises that). What CLEANS stale
 * strays is harness_cleanup_stale_fixtures(), which every db-tier suite runs
 * at boot, through the models so cascades hold. A fixture user's address and
 * a 'HarnessTest ...' row's name (harness_fixture_name()) carry the token of
 * the run that made them, and every run holds a lock on its token while it
 * lives, so another run's rows in flight are passed over here and reclaimed
 * there the moment that run is dead. A red on them in check 4 is therefore a
 * leak from a run that has ended — a teardown bug worth a human look now. A
 * row that carries no token (a mailbox address part, a hostname, a name
 * written by hand) is a red here at any age, and goes by the two-hour floor
 * there.
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

$dblink = DbConnector::get_instance()->get_db_link();

$classes = LibraryFunctions::discover_model_classes(array(
	'require_tablename' => true,
	'require_field_specifications' => true,
	'include_plugins' => true,
));
$existing_tables = LibraryFunctions::get_tables_and_columns();

section('Declared foreign keys are materialized');
$fk_count = 0;
foreach ($classes as $class) {
	$table = $class::$tablename;
	foreach ($class::$field_specifications as $field => $spec) {
		if (empty($spec['foreign_key']['table']) || empty($spec['foreign_key']['column'])) {
			continue;
		}
		$fk = $spec['foreign_key'];
		$expected_delete = strtoupper(trim($fk['on_delete'] ?? 'RESTRICT'));
		if (!isset($existing_tables[$table]) || !isset($existing_tables[$fk['table']])) {
			harness_skip("$table.$field → {$fk['table']}", 'table not present on this install');
			continue;
		}
		$fk_count++;

		$q = $dblink->prepare(
			"SELECT ref.relname AS ref_table, ratt.attname AS ref_column,
			        CASE c.confdeltype WHEN 'c' THEN 'CASCADE' WHEN 'n' THEN 'SET NULL'
			             WHEN 'r' THEN 'RESTRICT' WHEN 'd' THEN 'SET DEFAULT' ELSE 'NO ACTION' END AS on_delete
			 FROM pg_constraint c
			 JOIN pg_class t ON t.oid = c.conrelid
			 JOIN pg_attribute att ON att.attrelid = t.oid AND att.attnum = c.conkey[1]
			 JOIN pg_class ref ON ref.oid = c.confrelid
			 JOIN pg_attribute ratt ON ratt.attrelid = ref.oid AND ratt.attnum = c.confkey[1]
			 WHERE c.contype = 'f' AND array_length(c.conkey, 1) = 1
			   AND t.relname = ? AND att.attname = ?");
		$q->execute(array($table, $field));
		$row = $q->fetch(PDO::FETCH_ASSOC);

		$ok = $row && $row['ref_table'] === $fk['table']
			&& $row['ref_column'] === $fk['column']
			&& $row['on_delete'] === $expected_delete;
		check($ok, "$table.$field → {$fk['table']}.{$fk['column']} ON DELETE $expected_delete",
			$row ? "found → {$row['ref_table']}.{$row['ref_column']} ON DELETE {$row['on_delete']}"
				: 'constraint missing — run update_database');

		// Zero orphans (the constraint enforces this going forward; the check
		// still runs so a dropped constraint + orphan shows both failures).
		$q = $dblink->prepare(
			"SELECT count(*) FROM {$table} c WHERE c.{$field} IS NOT NULL
			   AND NOT EXISTS (SELECT 1 FROM {$fk['table']} p WHERE p.{$fk['column']} = c.{$field})");
		$q->execute();
		$orphans = (int)$q->fetchColumn();
		check($orphans === 0, "$table.$field has no orphan rows", "$orphans orphan(s)");
	}
}
check($fk_count > 0, 'at least one declared foreign key was checked', 'declaration discovery is broken');

section('Owned rows never outlive their owner');
// The declared-FK check above only reaches relationships the database itself
// enforces, and most ownership here is declared in PHP instead: a
// $foreign_key_actions entry of 'cascade' or 'permanent_delete' says the child
// cannot outlive the parent. That holds only while deletes go through the
// model — a flat DELETE takes the parent and leaves the children where nothing
// will ever look for them again. This is where that shows up.
$owned_orphans = array();
$owned_checked = 0;
$pkeys = array();
foreach ($classes as $class) {
	if (isset($existing_tables[$class::$tablename])) { $pkeys[$class::$tablename] = $class::$pkey_column; }
}
try {
	$rules = $dblink->query("SELECT del_source_table AS parent, del_target_table AS child,
			del_target_column AS col
		   FROM del_deletion_rules WHERE del_action IN ('cascade','permanent_delete')
	   ORDER BY del_target_table, del_target_column")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
	$rules = array(); // registry absent on this install — nothing declared to check
}
foreach ($rules as $rule) {
	if (!isset($pkeys[$rule['parent']]) || !isset($existing_tables[$rule['child']])) { continue; }
	if (!in_array($rule['col'], $existing_tables[$rule['child']], true)) { continue; }
	try {
		$q = $dblink->query("SELECT count(*) FROM {$rule['child']} c
			 WHERE c.{$rule['col']} IS NOT NULL
			   AND NOT EXISTS (SELECT 1 FROM {$rule['parent']} p
			                    WHERE p.{$pkeys[$rule['parent']]} = c.{$rule['col']})");
		$n = (int)$q->fetchColumn();
	} catch (PDOException $e) {
		continue; // shape this install does not have
	}
	$owned_checked++;
	if ($n > 0) { $owned_orphans[] = "{$rule['child']}.{$rule['col']} -> {$rule['parent']}: $n"; }
}
check(count($owned_orphans) === 0, "no owned rows outliving their owner ($owned_checked relationships checked)",
	implode('; ', $owned_orphans));

section('Serial sequences are never behind MAX(pkey)');
$behind = array();
$checked = 0;
foreach ($classes as $class) {
	$table = $class::$tablename;
	$pkey = $class::$pkey_column;
	if (!isset($existing_tables[$table])) continue;
	if (empty($class::$field_specifications[$pkey]['serial'])) continue;
	$seq = $table . '_' . $pkey . '_seq';
	try {
		$q = $dblink->prepare("SELECT last_value, is_called FROM {$seq}");
		$q->execute();
		$s = $q->fetch(PDO::FETCH_ASSOC);
		$q = $dblink->prepare("SELECT COALESCE(MAX({$pkey}), 0) FROM {$table}");
		$q->execute();
		$max = (int)$q->fetchColumn();
	} catch (PDOException $e) {
		continue; // sequence absent on this install — creation is update_database's job
	}
	$checked++;
	$current = (int)$s['last_value'];
	$is_called = ($s['is_called'] === true || $s['is_called'] === 't' || $s['is_called'] === 1);
	$is_behind = $is_called ? ($max > $current) : ($max >= $current && $max > 0);
	if ($is_behind) $behind[] = "$seq (last_value=$current, max=$max)";
}
check(count($behind) === 0, "no sequence behind its table's MAX ($checked checked)", implode('; ', $behind));

section('No stray harness fixtures');
// Domain-agnostic on purpose: a harnesstest_ user is a leak wherever it lives,
// and fixtures have used more than one domain over time. Matching the current
// domain only would quietly stop detecting the older strays.
//
// Another agent's run may be mid-suite on this box, and its fixture users are
// in use, not leaked. Each address carries its run's token; a run whose lock is
// still held is alive (harness_run_token_state()), so its users are noted and
// passed over. Every other user is a leak at any age. A user whose run died
// between the read and the lock check is read again, so a run that finished
// cleanly in that moment is not called a leak.
$q = $dblink->prepare("SELECT usr_user_id, usr_email FROM usr_users WHERE usr_email LIKE 'harnesstest\\_%'");
$q->execute();
$stray_users = array();
$in_flight = 0;
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
	if (harness_run_token_live(harness_fixture_email_token($row['usr_email']))) {
		$in_flight++;
		continue;
	}
	$still = $dblink->prepare("SELECT 1 FROM usr_users WHERE usr_user_id = ?");
	$still->execute(array((int)$row['usr_user_id']));
	if ($still->fetchColumn()) {
		$stray_users[] = $row['usr_email'];
	}
}
if ($in_flight > 0) {
	echo "  NOTE: {$in_flight} harnesstest_% user(s) belong to a run still in progress; not counted\n";
}
check(count($stray_users) === 0, 'no leftover harnesstest_% users',
	count($stray_users) . ' row(s): ' . implode(', ', array_slice($stray_users, 0, 5)));

if (isset($existing_tables['pkc_passkey_credentials'])) {
	$q = $dblink->prepare("SELECT count(*) FROM pkc_passkey_credentials WHERE pkc_credential_id LIKE 'vault-test-%'");
	$q->execute();
	$stray_pkc = (int)$q->fetchColumn();
	check($stray_pkc === 0, 'no leftover vault-test-% passkey credentials', "$stray_pkc row(s)");
}

// The fixture families that name themselves (harness_named_fixture_families(),
// the list the boot-time reclaim works from). Naming the table and the
// surviving row turns a leak into a one-line fix instead of an investigation —
// the alternative is noticing phantom rows in an admin screen weeks later.
// Tables absent on this install are simply skipped. A row whose name carries
// the token of a run still alive is that run's, noted and passed over as a
// user is; any other is read again by its name before it is called a leak.
$families = harness_named_fixture_families();
$in_flight = 0;
foreach ($families as $f) {
	list(, $table, $column, , $pattern) = $f;
	if (!isset($existing_tables[$table])) {
		harness_skip("no leftover fixture rows in $table", 'table not present on this install');
		continue;
	}
	$q = $dblink->prepare("SELECT {$column} FROM {$table} WHERE {$column} LIKE ? ORDER BY 1");
	$q->execute(array($pattern));
	$still = $dblink->prepare("SELECT 1 FROM {$table} WHERE {$column} = ? LIMIT 1");
	$strays = array();
	foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $name) {
		if (harness_run_token_live(harness_fixture_name_token($name))) {
			$in_flight++;
			continue;
		}
		$still->execute(array($name));
		if ($still->fetchColumn()) {
			$strays[] = $name;
		}
	}
	check(count($strays) === 0, "no leftover fixture rows in $table",
		count($strays) . ' row(s): ' . implode(', ', array_slice($strays, 0, 5)));
}
if ($in_flight > 0) {
	echo "  NOTE: {$in_flight} named fixture row(s) belong to a run still in progress; not counted\n";
}

// Every column a suite stamps a fixture's name into is on that list. One left
// off is never reclaimed, so each killed run strands its rows for good (it is
// how 17 backup targets piled up on dev). Users are judged by their address
// token instead, above.
$listed = array();
foreach ($families as $f) { $listed[$f[2]] = true; }
$unlisted = array();
$test_files = new RegexIterator(tree_walk(PathHelper::getIncludePath('tests')), '/\.php$/');
$sources = array_merge(iterator_to_array($test_files, false), glob(PathHelper::getIncludePath('plugins') . '/*/tests/{,*/,*/*/}*.php', GLOB_BRACE) ?: array());
foreach ($sources as $file) {
	$src = file_get_contents((string)$file);
	if (strpos($src, 'HarnessTest') === false && strpos($src, 'harness_fixture_name(') === false) continue;
	preg_match_all("~(?:set\\(\\s*'([a-z]{3}_[a-z_]+)'\\s*,|'([a-z]{3}_[a-z_]+)'\\s*=>)\\s*(?:'HarnessTest|harness_fixture_name\\()~", $src, $m, PREG_SET_ORDER);
	foreach ($m as $hit) {
		$column = $hit[1] !== '' ? $hit[1] : $hit[2];
		if (strpos($column, 'usr_') === 0 || isset($listed[$column])) continue;
		$unlisted[$column][] = str_replace(PathHelper::getIncludePath(''), '', (string)$file);
	}
}
$detail = array();
foreach ($unlisted as $column => $files) { $detail[] = $column . ' (' . implode(', ', array_unique($files)) . ')'; }
check(!$unlisted, 'every column a suite names a HarnessTest fixture in is reclaimed (harness_named_fixture_families())',
	implode('; ', $detail));

harness_finish();
?>
