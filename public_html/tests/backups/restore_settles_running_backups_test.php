<?php
/** @joinery-test
 * name: restore_settles_running_backups
 * tier: db
 * env: dev-only
 * needs: []
 * slow: true
 * covers: [maintenance_scripts/sysadmin_tools/restore_database.sh, maintenance_scripts/sysadmin_tools/restore_chain.sh]
 */
/**
 * A restored database does not list the backup that made it as running (B19).
 *
 * A backup run records itself as running before it dumps the database, so
 * every dump holds that run as running, and any run that was stopped before it
 * recorded an end. Loaded on another machine (a site copy, a disaster
 * restore), nothing would ever finish them. restore_database.sh settles them
 * after the load:
 *
 *   - the run a chain restore names (--restored-run) is recorded as finished,
 *     with its chain, run, size and time: its archive is what was loaded;
 *   - every other running row is marked never finished;
 *   - finished rows are left as they are, and a dump with no backup history
 *     table restores as before;
 *   - restore_chain.sh passes the run it restores from the manifest;
 *   - nothing but the restore reaches the database while it loads: it is
 *     renamed out of the way and back (B24);
 *   - no id is given out twice: a counter the backup holds further back goes on
 *     from where the replaced database had come (card 440), also when a load
 *     failed in between;
 *   - the recovery key the site has proven outlives a load that failed, and one
 *     it was rotated to since then outlives that, whatever the server's time
 *     zone; the database's own comment comes back (card 447);
 *   - the counter of Drive's change log is the backup's, so a device that
 *     read changes the backup does not hold is told to look at everything.
 *
 * Runs the script, from a copy in a throwaway tree, into a scratch database.
 *
 * Run: php tests/backups/restore_settles_running_backups_test.php
 *
 * @version 1.5 - the id counters of the replaced database are kept (card 440)
 * @version 1.4 - its dumps are written as pg_dump writes them, which is all the engine loads
 * @version 1.3 - a warning psql prints before its answer is not taken for the answer
 * @version 1.2 - the engine's helper _dump_without_owners.sh is copied beside it (mail_access_hardening WP4)
 * @version 1.1 - the database is closed to everything else while it loads (B24)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$settings = Globalvars::get_instance();
$db_user  = (string)$settings->get_setting('dbusername');
$db_pass  = (string)$settings->get_setting('dbpassword');
$live_db  = (string)$settings->get_setting('dbname');

// Not jy_restore_*: restore_database.sh sweeps that prefix in /tmp.
$tmp = sys_get_temp_dir() . '/jy_rsrb_' . bin2hex(random_bytes(4));
$tools = $tmp . '/tree/maintenance_scripts/sysadmin_tools';
foreach (array($tools, $tmp . '/home', $tmp . '/backups') as $dir) {
	if (!mkdir($dir, 0777, true)) { throw new Exception("could not create {$dir}"); }
}
harness_defer(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
copy(PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/restore_database.sh', $tools . '/restore_database.sh');
// The engine reads the dump through the reader beside it, and loads none without.
copy(PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/_dump_check.php', $tools . '/_dump_check.php');
$engine = $tools . '/restore_database.sh';

$scratch = 'jy_rsrb_' . bin2hex(random_bytes(4));
function rsrb_psql($sql, $db, $user, $pass) {
	$out = array(); $rc = 0;
	putenv('PGPASSWORD=' . $pass); // never on the command line, which every account can read
	exec(sprintf('psql -U %s -d %s -XtAc %s 2>&1', escapeshellarg($user), escapeshellarg($db), escapeshellarg($sql)), $out, $rc);
	putenv('PGPASSWORD');
	return array($rc, trim(implode("\n", $out)));
}
list($rc, $out) = rsrb_psql("CREATE DATABASE {$scratch}", $live_db, $db_user, $db_pass);
if ($rc !== 0) {
	check(false, 'a scratch database can be created for the restore to land in', $out);
	harness_finish();
	return;
}
harness_defer(function () use ($scratch, $live_db, $db_user, $db_pass) {
	rsrb_psql("DROP DATABASE IF EXISTS {$scratch}", $live_db, $db_user, $db_pass);
});

/** A dump holding the backup history a source had when its run dumped it. */
function rsrb_dump($path, $with_table = true) {
	$sql = "-- PostgreSQL database dump\nCREATE TABLE public.marker (id int);\n";
	if ($with_table) {
		$sql .= "CREATE TABLE public.bkh_backup_history (bkh_backup_history_id serial PRIMARY KEY, bkh_type varchar(20),
			bkh_outcome varchar(20), bkh_start_time timestamp(6), bkh_finish_time timestamp(6), bkh_upload_time timestamp(6),
			bkh_chain_id varchar(64), bkh_chain_seq int4, bkh_bytes int8 DEFAULT 0, bkh_message text);\n"
			// An earlier run that finished, one stopped long ago, and the run taking this dump.
			. "COPY public.bkh_backup_history (bkh_type, bkh_outcome, bkh_start_time, bkh_finish_time, bkh_chain_id, bkh_chain_seq, bkh_message) FROM stdin;\n"
			. "project\tsuccess\t2026-10-19 23:00:00\t2026-10-19 23:04:00\tchain-20261019_230000\t0\tFull run 0\n"
			. "project\trunning\t2026-10-10 01:00:00\t\\N\t\\N\t\\N\t\\N\n"
			. "project\trunning\t2026-10-20 03:49:00\t\\N\t\\N\t\\N\t\\N\n\\.\n";
	}
	file_put_contents($path, $sql . "-- PostgreSQL database dump complete\n");
}
function rsrb_restore($engine, $scratch, $dump, $home, $db_user, $db_pass, array $extra = array()) {
	$cmd = 'bash ' . escapeshellarg($engine) . ' ' . escapeshellarg($scratch) . ' ' . escapeshellarg($dump)
		. ' --non-interactive --db-user ' . escapeshellarg($db_user);
	foreach ($extra as $a) { $cmd .= ' ' . escapeshellarg($a); }
	$pipes = array();
	$proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null,
		array('PATH' => getenv('PATH'), 'HOME' => $home, 'PGPASSWORD' => $db_pass, 'LC_ALL' => 'C.UTF-8'));
	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
	$stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
	proc_close($proc);
	return array(trim($stdout), $stderr);
}
$rows = function () use ($scratch, $db_user, $db_pass) {
	list(, $out) = rsrb_psql("SELECT bkh_start_time::text, bkh_outcome, coalesce(bkh_chain_id, ''), coalesce(bkh_chain_seq::text, ''),
		bkh_bytes, coalesce(bkh_finish_time::text, ''), coalesce(bkh_upload_time::text, ''), coalesce(bkh_message, '')
		FROM bkh_backup_history ORDER BY bkh_start_time", $scratch, $db_user, $db_pass);
	$by = array();
	foreach (array_filter(explode("\n", $out)) as $line) {
		$f = explode('|', $line);
		$by[substr($f[0], 0, 16)] = array('outcome' => $f[1], 'chain' => $f[2], 'seq' => $f[3], 'bytes' => $f[4],
			'finish' => $f[5], 'upload' => $f[6], 'message' => $f[7]);
	}
	return $by;
};
$dump = $tmp . '/backups/source.sql';
$recorded = gmmktime(3, 55, 30, 10, 20, 2026);

section('The run a chain restore names is recorded as finished, and any other as never finished');

rsrb_dump($dump);
list($marker, $err) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass,
	array('--restored-run', 'chain-20261019_235211:7:1:123456:' . $recorded));
check($marker === 'RESTORE_OK', 'the restore succeeds', $marker . ' ' . mb_substr($err, -400));
$r = $rows();
$run = $r['2026-10-20 03:49'] ?? array();
check(($run['outcome'] ?? '') === 'success' && $run['chain'] === 'chain-20261019_235211' && $run['seq'] === '7'
		&& $run['bytes'] === '123456' && strpos($run['finish'], '2026-10-20 03:55:30') === 0 && $run['upload'] !== '',
	'the run that took the dump is finished, with its chain, run, size and time', json_encode($run));
check(strpos($run['message'] ?? '', 'Incremental run 7 of chain-20261019_235211') === 0,
	'and says what it was and where it finished', (string)($run['message'] ?? ''));
$stale = $r['2026-10-10 01:00'] ?? array();
check(($stale['outcome'] ?? '') === 'failed' && strpos($stale['message'], 'Never finished') === 0,
	'a run stopped long before is marked never finished', json_encode($stale));
check(($r['2026-10-19 23:00'] ?? array())['message'] === 'Full run 0', 'a finished run is left as it was');
check(strpos($err, 'as finished') !== false && strpos($err, '1 other backup run') !== false,
	'the restore says what it settled', mb_substr($err, -600));

section('A restore that names no run marks every running row never finished');

rsrb_dump($dump);
list($marker, ) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
$r = $rows();
check($marker === 'RESTORE_OK' && $r['2026-10-20 03:49']['outcome'] === 'failed' && $r['2026-10-10 01:00']['outcome'] === 'failed',
	'nothing is left running', json_encode($r));

section('A malformed run is not used, and a dump with no backup history restores as before');

rsrb_dump($dump);
list($marker, ) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass,
	array('--restored-run', "chain-x';DROP TABLE marker;--:7:1:1:" . $recorded));
list(, $marker_table) = rsrb_psql("SELECT to_regclass('public.marker') IS NOT NULL", $scratch, $db_user, $db_pass);
check($marker === 'RESTORE_OK' && $rows()['2026-10-20 03:49']['outcome'] === 'failed' && $marker_table === 't',
	'a run that is not a chain, run, level, size and time is ignored, and runs nothing');
rsrb_dump($dump, false);
list($marker, $err) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass,
	array('--restored-run', 'chain-20261019_235211:7:1:123456:' . $recorded));
check($marker === 'RESTORE_OK', 'a dump with no backup history table restores', $marker . ' ' . mb_substr($err, -300));

section('No id is given out twice');

// As pg_dump writes it: the tables' counters as they stood when the backup was taken.
file_put_contents($dump, "-- PostgreSQL database dump\n"
	. "CREATE TABLE public.files (id bigserial PRIMARY KEY);\nCREATE TABLE public.ahead (id bigserial PRIMARY KEY);\n"
	. "CREATE TABLE public.broken (id bigserial PRIMARY KEY);\nCREATE TABLE public.narrow (id serial PRIMARY KEY);\nCREATE TABLE public.unused (id serial PRIMARY KEY);\n"
	. "SELECT pg_catalog.setval('public.files_id_seq', 10, true);\nSELECT pg_catalog.setval('public.ahead_id_seq', 90, true);\n"
	. "SELECT pg_catalog.setval('public.broken_id_seq', 7, true);\n-- PostgreSQL database dump complete\n");
$next = function () use ($scratch, $db_user, $db_pass): string {
	list(, $out) = rsrb_psql("SELECT nextval('files_id_seq') || ',' || nextval('ahead_id_seq') || ',' || nextval('broken_id_seq') || ',' || nextval('narrow_id_seq') || ',' || nextval('unused_id_seq')",
		$scratch, $db_user, $db_pass);
	return $out;
};
list($marker, $err) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
$first = $next();
check($marker === 'RESTORE_OK' && $first === '11,91,8,1,1', 'over a database without those tables the backup\'s counters stand', $marker . ' ' . $first);
// Rows made since, and one counter somebody ran to its end.
rsrb_psql("SELECT setval('files_id_seq', 5000), setval('ahead_id_seq', 20), setval('broken_id_seq', 9223372036854775807), setval('narrow_id_seq', 300)", $scratch, $db_user, $db_pass);
list($marker, $err) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
$then = $next();
check($marker === 'RESTORE_OK' && $then === '5001,91,8,301,2',
	'restored over itself, a counter goes on from where it had come, never back, and one run to its end is mended', $marker . ' ' . $then . ' ' . mb_substr($err, -400));
check(strpos($err, 'Moved 3 id counter(s)') !== false, 'and the restore says so', mb_substr($err, -500));

$good = file_get_contents($dump);
rsrb_psql("SELECT setval('files_id_seq', 6000)", $scratch, $db_user, $db_pass);
file_put_contents($dump, str_replace("-- PostgreSQL database dump complete\n",
	"COPY public.files (id) FROM stdin;\n1\n1\n\\.\n-- PostgreSQL database dump complete\n", $good));
list($failed, ) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
file_put_contents($dump, $good);
list($marker, $err) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
$then = $next();
list(, $note) = rsrb_psql("SELECT coalesce(shobj_description(oid, 'pg_database'), 'none') FROM pg_database WHERE datname = current_database()", $scratch, $db_user, $db_pass);
check($failed === 'RESTORE_LOAD_FAILED' && $marker === 'RESTORE_OK' && $then === '6001,92,9,302,3' && $note === 'none',
	'a load that failed in between forgets no counter, and the note it left is gone after a good one', $failed . ' ' . $marker . ' ' . $then . ' ' . $note);

section('The proven recovery key outlives a load that failed');

$keys = array();
foreach (array('old', 'now', 'later') as $which) {
	$raw = random_bytes(32);
	$keys[$which] = array(base64_encode($raw), hash('sha256', $raw));
}
$settings_dump = function (bool $breaks) use ($dump, $keys) {
	file_put_contents($dump, "-- PostgreSQL database dump\nCREATE TABLE public.stg_settings (stg_setting_id serial PRIMARY KEY, stg_name varchar(100), stg_value text, stg_group_name varchar(100), stg_update_time timestamp(6) DEFAULT now());\n"
		. "COPY public.stg_settings (stg_name, stg_value, stg_update_time) FROM stdin;\n"
		. "backup_recovery_public_key\t{$keys['old'][0]}\t2026-01-05 01:00:00\nbackup_recovery_public_key_proven_fpr\t{$keys['old'][1]}\t2026-01-05 01:00:00\n\\.\n"
		. "CREATE TABLE public.marker (id int);\n" . ($breaks ? "CREATE TABLE public.marker (id int);\n" : '') . "-- PostgreSQL database dump complete\n");
};
$set_key = fn(string $which) => rsrb_psql("UPDATE stg_settings SET stg_update_time = now(), stg_value = CASE stg_name WHEN 'backup_recovery_public_key' THEN '{$keys[$which][0]}' ELSE '{$keys[$which][1]}' END", $scratch, $db_user, $db_pass);
$has_key = function () use ($scratch, $db_user, $db_pass, $keys): string {
	list(, $out) = rsrb_psql("SELECT string_agg(stg_value, ',' ORDER BY stg_name) FROM stg_settings", $scratch, $db_user, $db_pass);
	foreach ($keys as $which => $k) { if ($out === implode(',', $k)) return $which; }
	return 'none of them';
};
$note = function () use ($scratch, $db_user, $db_pass): string {
	return rsrb_psql("SELECT coalesce(shobj_description(oid, 'pg_database'), 'none') FROM pg_database WHERE datname = current_database()", $scratch, $db_user, $db_pass)[1];
};
$restore = fn() => rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
$settings_dump(false);
$restore();
$from_backup = $has_key();
$set_key('now');
$restore();
check($from_backup === 'old' && $has_key() === 'now' && $note() === 'none', 'a restore keeps the key the site has proven, not the backup\'s', $from_backup . ' ' . $has_key());
$settings_dump(true);
list($failed, ) = $restore();
$half = $has_key();
list($again, ) = $restore();
$settings_dump(false);
list($marker, $err) = $restore();
check($failed === 'RESTORE_LOAD_FAILED' && $half === 'old' && $again === 'RESTORE_LOAD_FAILED' && $marker === 'RESTORE_OK' && $has_key() === 'now',
	'so does the one tried again after two loads that failed and left the backup\'s key', implode(' ', array($failed, $half, $again, $marker, $has_key(), mb_substr($err, -300))));
check($note() === 'none', 'and its note is gone', $note());
// A note an hour old, of a site mended another way that rotated its key since.
$an_hour_ago = (int)rsrb_psql('SELECT floor(extract(epoch FROM localtimestamp)) - 3600', $scratch, $db_user, $db_pass)[1];
rsrb_psql('COMMENT ON DATABASE ' . $scratch . ' IS ' . "'restore note " . json_encode(array('at' => $an_hour_ago, 'key' => $keys['now'][0], 'proof' => $keys['now'][1], 'counters' => new stdClass()), JSON_UNESCAPED_SLASHES) . "'",
	$scratch, $db_user, $db_pass);
$set_key('later');
list($marker, ) = $restore();
check($marker === 'RESTORE_OK' && $has_key() === 'later' && $note() === 'none', 'a key proven after the note was written wins over it', $marker . ' ' . $has_key());
// West of UTC the settings' times lie behind the host's clock, east of it ahead.
rsrb_psql("ALTER DATABASE {$scratch} SET timezone = 'America/New_York'", $scratch, $db_user, $db_pass);
$set_key('now');
$settings_dump(true);
$restore();
sleep(1);
$set_key('later');   // mended by hand, and rotated at once
$settings_dump(false);
$restore();
$west = $has_key();
rsrb_psql("ALTER DATABASE {$scratch} SET timezone = 'Asia/Tokyo'", $scratch, $db_user, $db_pass);
$two_hours_ago = rsrb_psql("SELECT to_char(localtimestamp - interval '2 hours', 'YYYY-MM-DD HH24:MI:SS')", $scratch, $db_user, $db_pass)[1];
$set_key('now');
foreach (array(true, false) as $breaks) {
	$settings_dump($breaks);
	file_put_contents($dump, str_replace('2026-01-05 01:00:00', $two_hours_ago, file_get_contents($dump)));
	$restore();
}
check($west === 'later' && $has_key() === 'now', 'on a server in another time zone too', $west . ' ' . $has_key());
rsrb_psql("ALTER DATABASE {$scratch} RESET timezone", $scratch, $db_user, $db_pass);
$own = "Ana's \"shop\" \\ :'c'\nsecond line";
rsrb_psql("COMMENT ON DATABASE {$scratch} IS '" . str_replace("'", "''", $own) . "'", $scratch, $db_user, $db_pass);
$settings_dump(true);
$restore();
$restore();
$noted = strpos($note(), 'restore note {') === 0;
$settings_dump(false);
$restore();
check($noted && $note() === $own && $has_key() === 'now', 'the comment the database had is back after it', $note());
// A value no command could be given must not stop the restore that would mend it.
$raw = random_bytes(150000);
file_put_contents($tmp . '/big.sql', "UPDATE stg_settings SET stg_value = CASE stg_name WHEN 'backup_recovery_public_key' THEN '" . base64_encode($raw) . "' ELSE '" . hash('sha256', $raw) . "' END;\n"
	. "DO \$\$ BEGIN FOR i IN 1..2000 LOOP EXECUTE format('CREATE SEQUENCE public.%I', repeat('漢', 16) || i); PERFORM setval(format('public.%I', repeat('漢', 16) || i)::regclass, 9); END LOOP; END \$\$;\n");
putenv('PGPASSWORD=' . $db_pass);
exec('psql -XqU ' . escapeshellarg($db_user) . ' -d ' . escapeshellarg($scratch) . ' -v ON_ERROR_STOP=1 -f ' . escapeshellarg($tmp . '/big.sql') . ' 2>&1', $said, $rc);
putenv('PGPASSWORD');
list($marker, $err) = $restore();
check($rc === 0 && $marker === 'RESTORE_OK' && $has_key() === 'old' && strpos($err, 'too many id counters') !== false
		&& strpos($err, 'could not be') === false && $note() === $own,
	'a key and counters too long to carry are left out, and the restore goes on', $rc . ' ' . $marker . ' ' . $has_key() . ' ' . mb_substr($err, 0, 300));
rsrb_psql('COMMENT ON DATABASE ' . $scratch . " IS 'The shop of Ana'", $scratch, $db_user, $db_pass);
rsrb_psql('DROP TABLE stg_settings', $scratch, $db_user, $db_pass);
file_put_contents($dump, "-- PostgreSQL database dump\nCREATE TABLE public.marker (id int);\n-- PostgreSQL database dump complete\n");
list($marker, ) = $restore();
check($marker === 'RESTORE_OK' && $note() === 'The shop of Ana', 'with nothing to keep, a comment of the site\'s own stays', $marker . ' ' . $note());
rsrb_psql('COMMENT ON DATABASE ' . $scratch . ' IS NULL', $scratch, $db_user, $db_pass);

section('A device that read past the backup is told to look at everything');

require_once(PathHelper::getIncludePath('logic/drive_changes_logic.php'));
file_put_contents($dump, "-- PostgreSQL database dump\nCREATE TABLE public.fch_file_changes (fch_file_change_id bigserial PRIMARY KEY, fch_entity_id int8);\n"
	. "COPY public.fch_file_changes (fch_file_change_id, fch_entity_id) FROM stdin;\n40\t1\n100\t2\n\\.\n"
	. "SELECT pg_catalog.setval('public.fch_file_changes_fch_file_change_id_seq', 100, true);\n-- PostgreSQL database dump complete\n");
$told = function (array $cursors) use ($scratch, $db_user, $db_pass): string {
	list(, $out) = rsrb_psql('SELECT min(fch_file_change_id), (SELECT last_value FROM fch_file_changes_fch_file_change_id_seq) FROM fch_file_changes', $scratch, $db_user, $db_pass);
	list($min, $head) = array_map('intval', explode('|', $out));
	return implode(',', array_map(fn($c) => _drive_changes_must_reset($c, $min, $head) ? 'reset' : 'goes on', $cursors));
};
$restore();
rsrb_psql('INSERT INTO fch_file_changes (fch_entity_id) SELECT 3 FROM generate_series(1, 20)', $scratch, $db_user, $db_pass);
$before = $told(array(100, 110, 120));
list($marker, $err) = $restore();
$after = $told(array(100, 110, 120));
check($marker === 'RESTORE_OK' && $before === 'goes on,goes on,goes on' && $after === 'goes on,reset,reset',
	'the log is numbered on from the backup, and a device that read further is reset', $marker . ' ' . $before . ' ' . $after . ' ' . mb_substr($err, -300));

section('Nothing but the restore reaches the database while it loads (B24)');

// A page or a scheduled task that wrote mid-load collided with the dump's own
// rows. While the load runs, the database is not there under its name.
file_put_contents($dump, "-- PostgreSQL database dump\nCREATE TABLE public.marker (id int PRIMARY KEY);\nCOPY public.marker (id) FROM stdin;\n1\n\\.\n"
	. "CREATE TABLE public.pause (id int, slept text DEFAULT pg_sleep(2)::text);\nCOPY public.pause (id) FROM stdin;\n1\n\\.\n"
	. "CREATE TABLE public.after_pause (id int);\n-- PostgreSQL database dump complete\n");
$cmd = 'bash ' . escapeshellarg($engine) . ' ' . escapeshellarg($scratch) . ' ' . escapeshellarg($dump)
	. ' --non-interactive --db-user ' . escapeshellarg($db_user);
$pipes = array();
$proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null,
	array('PATH' => getenv('PATH'), 'HOME' => $tmp . '/home', 'PGPASSWORD' => $db_pass));
fclose($pipes[0]);
$work = $scratch . '__restoring';
$seen_closed = false; $writer = '';
for ($i = 0; $i < 60 && !$seen_closed; $i++) {
	usleep(200000);
	list(, $names) = rsrb_psql("SELECT string_agg(datname, ',') FROM pg_database WHERE datname IN ('{$scratch}', '{$work}')",
		$live_db, $db_user, $db_pass);
	if ($names === $work) {
		$seen_closed = true;
		// A writer that asks for the site's database by its name, as the site does.
		list($wrc, $writer) = rsrb_psql("INSERT INTO marker VALUES (1)", $scratch, $db_user, $db_pass);
	}
}
$stdout = trim(stream_get_contents($pipes[1])); fclose($pipes[1]);
$stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
proc_close($proc);
check($seen_closed && strpos($writer, 'does not exist') !== false,
	'mid-load the database is not there under its name, so a writer asking for it writes nothing', $writer);
list(, $loaded) = rsrb_psql("SELECT (SELECT count(*) FROM marker)::text || ',' || (to_regclass('public.after_pause') IS NOT NULL)::text",
	$scratch, $db_user, $db_pass);
list(, $left) = rsrb_psql("SELECT count(*) FROM pg_database WHERE datname = '{$work}'", $live_db, $db_user, $db_pass);
check($stdout === 'RESTORE_OK' && $loaded === '1,true' && $left === '0',
	'and once loaded it is back under its own name, whole', $stdout . ' ' . $loaded . ' ' . $left . ' ' . mb_substr($stderr, -300));

file_put_contents($dump, "-- PostgreSQL database dump\nCREATE TABLE public.marker (id int);\nCREATE TABLE public.marker (id int);\n-- PostgreSQL database dump complete\n");
list($marker, ) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
list(, $names) = rsrb_psql("SELECT string_agg(datname, ',') FROM pg_database WHERE datname IN ('{$scratch}', '{$work}')",
	$live_db, $db_user, $db_pass);
check($marker === 'RESTORE_LOAD_FAILED' && $names === $scratch,
	'a load that fails puts the database back under its own name, as it is', $marker . ' ' . $names);

rsrb_dump($dump);
rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
rsrb_psql("CREATE DATABASE {$work}", $live_db, $db_user, $db_pass);
harness_defer(function () use ($work, $live_db, $db_user, $db_pass) {
	rsrb_psql("DROP DATABASE IF EXISTS {$work}", $live_db, $db_user, $db_pass);
});
list($marker, ) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
list(, $kept) = rsrb_psql("SELECT to_regclass('public.marker') IS NOT NULL", $scratch, $db_user, $db_pass);
check($marker === 'RESTORE_DB_BUSY' && $kept === 't',
	'beside a work database an earlier restore left, which is the site\'s is not guessed: nothing is touched', $marker . ' ' . $kept);

// After a system upgrade psql can print a warning before every answer.
$real = trim((string)shell_exec('command -v psql'));
mkdir($tmp . '/warns', 0755, true);
file_put_contents($tmp . '/warns/psql', "#!/bin/bash\necho 'WARNING:  database \"x\" has a collation version mismatch' >&2\nexec "
	. escapeshellarg($real) . " \"\$@\"\n");
chmod($tmp . '/warns/psql', 0755);
$path = (string)getenv('PATH');
putenv('PATH=' . $tmp . '/warns:' . $path);
list($marker, ) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
putenv('PATH=' . $path);
list(, $kept) = rsrb_psql("SELECT to_regclass('public.marker') IS NOT NULL", $scratch, $db_user, $db_pass);
list(, $left) = rsrb_psql("SELECT count(*) FROM pg_database WHERE datname = '{$work}'", $live_db, $db_user, $db_pass);
check($marker === 'RESTORE_DB_BUSY' && $kept === 't' && $left === '1', 'nor when psql prints a warning before its answers', "$marker $kept $left");
rsrb_psql("DROP DATABASE IF EXISTS {$work}", $live_db, $db_user, $db_pass);
file_put_contents($dump, "-- PostgreSQL database dump\nCREATE TABLE public.marker (id int);\nCREATE TABLE public.warned (id int);\nALTER TABLE public.warned OWNER TO \"{$db_user}\";\n-- PostgreSQL database dump complete\n");
putenv('PATH=' . $tmp . '/warns:' . $path);
list($marker, $err) = rsrb_restore($engine, $scratch, $dump, $tmp . '/home', $db_user, $db_pass);
putenv('PATH=' . $path);
list(, $loaded) = rsrb_psql("SELECT to_regclass('public.warned') IS NOT NULL", $scratch, $db_user, $db_pass);
check($marker === 'RESTORE_OK' && $loaded === 't', 'a restore over a database that exists goes through with such a warning', $marker . ' ' . mb_substr($err, -300));

section('The chain restore names the run it restores');

$chain = (string)file_get_contents(PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/restore_chain.sh');
check(strpos($chain, 'lines.append("RUN\\t') !== false && strpos($chain, '--restored-run "${CHAIN_ID}:${RESTORE_SEQ}:') !== false,
	'restore_chain.sh reads the run from its manifest and passes it to the database restore');

harness_finish();
