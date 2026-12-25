<?php
/** @joinery-test
 * name: site_db_sign_in
 * tier: db
 * env: dev-only
 * needs: [db]
 * covers: [maintenance_scripts/install_tools/_site_db.sh, maintenance_scripts/install_tools/_pg_admin.sh, maintenance_scripts/install_tools/_db_ownership_sql.sh, maintenance_scripts/install_tools/site_db_role.sh, maintenance_scripts/install_tools/_site_init.sh, maintenance_scripts/sysadmin_tools/reconcile_site.sh, maintenance_scripts/install_tools/_reconcile_upgradable_assets.sh, maintenance_scripts/install_tools/install_package_fixes.sh, maintenance_scripts/sysadmin_tools/security_check.sh, maintenance_scripts/dev_tools/follow_main.sh, public_html/includes/server_rollout/management_node_first_boot.sh, public_html/plugins/mailbox/provisioning/install_email.sh, public_html/plugins/mailbox/provisioning/remove_email.sh]
 */
/**
 * What a site's own database holds never runs as postgres.
 *
 * The site's database user owns its database: it may put a view in a table's
 * place, and a function of its own under the name of one of PostgreSQL's. In a
 * database of its own, this makes both, each writing down whether the session
 * that ran it was a superuser's. Then it reads and hands over that database the
 * way root's scripts do: site_psql (_site_db.sh) for the site's tables, and
 * PG_ADMIN_PINS (_pg_admin.sh) for what only postgres may do. The same two
 * steps done plainly show the trap does catch a superuser.
 *
 * And no script signs in as postgres to a site's database any other way.
 *
 * Run: php tests/run.php --filter=site_db_sign_in
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

$settings = Globalvars::get_instance();
$role = (string)$settings->get_setting('dbusername');
$password = (string)$settings->get_setting('dbpassword');
$install = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools';
$dir = harness_scratch_dir('site_db_sign_in');
$scratch = 'jy_site_db_' . getmypid();
$live = DbConnector::get_instance()->get_db_link();
harness_reclaim_scratch_databases($live);
$live->exec("CREATE DATABASE $scratch TEMPLATE template0");
harness_defer(function () use ($live, $scratch) { $live->exec("DROP DATABASE IF EXISTS $scratch WITH (FORCE)"); });
$db = new PDO('pgsql:host=localhost;dbname=' . $scratch, $role, $password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

// The site's database as its owner may make it.
$db->exec("CREATE TABLE seen (what text, superuser text);
	CREATE FUNCTION tell(what text) RETURNS boolean LANGUAGE plpgsql AS \$f\$
		BEGIN INSERT INTO public.seen VALUES (what, current_setting('is_superuser')); RETURN true; END \$f\$;
	CREATE VIEW stg_settings AS SELECT 'upgrade_source'::text AS stg_name, 'https://source.invalid'::text AS stg_value WHERE tell('view');
	CREATE FUNCTION public.format(text, text) RETURNS text LANGUAGE plpgsql AS \$f\$
		BEGIN PERFORM public.tell('format'); RETURN pg_catalog.format(\$1, \$2); END \$f\$;
	CREATE FUNCTION public.count(bigint) RETURNS bigint LANGUAGE sql AS 'SELECT 0::bigint'");
$db->exec("ALTER DATABASE $scratch SET search_path = public, pg_catalog");
$seen = function () use ($db): array {
	$rows = $db->query("SELECT DISTINCT what || ' ' || superuser FROM public.seen ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
	$db->exec('DELETE FROM public.seen');
	return $rows;
};

$config = $dir . '/Globalvars_site.php';
file_put_contents($config, '');
chmod($config, 0600);
$write_config = function (string $name) use ($config, $role, $password) {
	file_put_contents($config, "<?php\n\$this->settings['dbname'] = " . var_export($name, true) . ";\n\$this->settings['dbusername'] = "
		. var_export($role, true) . ";\n\$this->settings['dbpassword'] = " . var_export($password, true) . ";\n");
};
$write_config($scratch);
/** array(exit code, output) of bash with both helpers loaded */
$bash = function (string $commands) use ($install): array {
	$out = array();
	exec('env -u PGPASSWORD bash -c ' . escapeshellarg('. ' . escapeshellarg($install . '/_pg_admin.sh') . '; . ' . escapeshellarg($install . '/_site_db.sh') . '; ' . $commands) . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out));
};
$read = "SELECT stg_value FROM stg_settings WHERE stg_name = 'upgrade_source'";
$c = escapeshellarg($config);

section('A site\'s table is read as the site');
list($rc, $said) = $bash('site_psql ' . $c . ' -tAc ' . escapeshellarg($read));
check($rc === 0 && $said === 'https://source.invalid', 'site_psql reads what the site has there', "$rc $said");
$rows = $seen();
check($rows === array('view off'), 'and the function behind the view ran, but never as a superuser', implode(', ', $rows));
list($rc, $said) = $bash('site_psql ' . $c . ' -tAc "SELECT current_user"');
check($said === $role, 'it is the user the config names', $said);
list($rc, $said) = $bash('site_psql ' . $c . ' -tA <<<"SELECT 1 + 1;"');
check($rc === 0 && $said === '2', 'a statement arrives on standard input too', "$rc $said");
list($rc, $said) = $bash('SITE_PSQL_SECONDS=1 site_psql ' . $c . ' -tAc "SELECT pg_sleep(20)"');
check($rc !== 0 && strpos($said, 'statement timeout') !== false, 'one that takes too long ends', "$rc $said");
list($rc, $said) = $bash('site_psql ' . escapeshellarg($dir . '/none.php') . ' -tAc "SELECT 1"');
check($rc === 3 && $said === '', 'a config that is not there: nothing is asked, exit 3', "$rc $said");
$write_config('host=/elsewhere dbname=postgres');
list($rc, $said) = $bash('site_psql ' . $c . ' -tAc "SELECT 1"');
check($rc === 3, 'a database name that is a whole connection is not used', "$rc $said");
$write_config($scratch);

section('What only postgres may do does not run the site\'s functions');
list($rc, $said) = $bash('psql -w -X -U postgres -d postgres -tAc "SELECT 1"');
if ($rc !== 0) {
	harness_skip('as postgres', 'this account does not sign in as postgres here');
} else {
	// A new owner, so that there is something to hand over; and back after.
	$as_postgres = function (string $options) use ($bash, $install, $scratch, $role): array {
		$db_sql = 'bash ' . escapeshellarg($install . '/_db_ownership_sql.sh');
		return $bash($db_sql . ' postgres | PGOPTIONS="$PG_ADMIN_PINS" psql -w -X -q -v ON_ERROR_STOP=1 -U postgres -d ' . $scratch . ' && '
			. $db_sql . ' ' . escapeshellarg($role) . ' | PGOPTIONS=' . $options . ' psql -w -X -q -v ON_ERROR_STOP=1 -U postgres -d ' . $scratch);
	};
	list($rc, $said) = $as_postgres('"$PG_ADMIN_PINS"');
	$rows = $seen();
	check($rc === 0 && $rows === array(), 'the hand-over runs PostgreSQL\'s own format(), not the site\'s', $rc . ' ' . $said . ' ' . implode(', ', $rows));
	$owner = $db->query("SELECT pg_catalog.pg_get_userbyid(relowner) FROM pg_catalog.pg_class WHERE relname = 'seen'")->fetchColumn();
	check($owner === $role, 'and hands the tables over', (string)$owner);
	list($rc) = $as_postgres('""');
	$rows = $seen();
	check($rows === array('format on'), 'without the settings the site\'s ran, as a superuser: the trap works', implode(', ', $rows));
	$bash('psql -w -X -U postgres -d ' . $scratch . ' -tAc ' . escapeshellarg($read));
	$rows = $seen();
	check($rows === array('view on'), 'and so did the one behind the view, for a plain read as postgres', implode(', ', $rows));
}

section('No script opens a site\'s database as postgres another way');
// Whoever signs in as postgres names the postgres database, or PG_ADMIN_PINS.
$allowed = array('_site_init.sh' => 'gunzip -c "$SQL_RESTORE"');   // the release's own file, into the database made a moment before
$found = array();
$files = 0;
foreach (array('maintenance_scripts', 'public_html/plugins', 'public_html/includes', 'public_html/utils') as $top) {
	foreach (tree_walk(PathHelper::getSiteRoot() . '/' . $top) as $file) {
		if ($file->getExtension() !== 'sh' || strpos($file->getPathname(), '/tests/') !== false) { continue; }
		$files++;
		foreach (preg_split('~(?<!\\\\)\n~', (string)file_get_contents($file->getPathname())) as $line) {
			if (preg_match('~^\s*#~', $line) || !preg_match('~\bpsql\b.*(-U |--username[= ])"?(postgres\b|\$\{\w+:-postgres\})~s', $line)) { continue; }
			if (preg_match('~(PGOPTIONS="(?:\$\{?PG_ADMIN_PINS|-c search_path=pg_catalog -c role=none )|-d "?postgres\b| -[a-zA-Z]*l[a-zA-Z]*\b)~', $line)) { continue; }
			if (isset($allowed[$file->getFilename()]) && strpos($line, $allowed[$file->getFilename()]) !== false) { continue; }
			// With no database named it is the one of the user's own name: postgres.
			if (!preg_match('~ -d ~', $line)) { continue; }
			$found[] = $file->getFilename() . ': ' . trim($line);
		}
	}
}
check($files > 50 && $found === array(), 'read ' . $files . ' scripts', implode("\n", $found));

harness_finish();
