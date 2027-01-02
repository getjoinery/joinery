<?php
/** @joinery-test
 * name: install_file
 * tier: db
 * env: dev-only
 * needs: [db]
 * covers: [maintenance_scripts/install_tools/_site_init.sh, maintenance_scripts/install_tools/site_db_role.sh, maintenance_scripts/sysadmin_tools/_dump_check.php, maintenance_scripts/install_tools/joinery-install.sql.gz, utils/create_install_sql.php]
 */
/**
 * The file every new site's database is made from: what may go into it, and how
 * a new site takes it in.
 *
 * The load is the database step of the real _site_init.sh, with the real reader
 * and the real psql, into databases of this run's own. What needs the postgres
 * account (createdb, dropdb, the site's role) is done by stand-ins as this
 * site's own role, which write down how they were called. The file is made by
 * the real create_install_sql.php in a copied site whose database is one of
 * this run's own too.
 *
 * Run: php tests/run.php db --only=tests/schema/install_file_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$settings = Globalvars::get_instance();
$role = (string)$settings->get_setting('dbusername');
$password = (string)$settings->get_setting('dbpassword');
$tools = PathHelper::getSiteRoot() . '/maintenance_scripts';
$dir = harness_scratch_dir('install_file');
$name = 'jy_site_db_' . getmypid();
$live = DbConnector::get_instance()->get_db_link();
harness_reclaim_scratch_databases($live);
$drop = function (string $db) use ($live) { $live->exec("DROP DATABASE IF EXISTS $db WITH (FORCE)"); };
harness_defer(function () use ($drop, $name) { $drop($name); });
$exists = function (string $db) use ($live): bool {
	$q = $live->prepare('SELECT 1 FROM pg_catalog.pg_database WHERE datname = ?');
	$q->execute(array($db));
	return (bool)$q->fetchColumn();
};
/** The first column of what $sql answers in the database $db */
$ask = function (string $db, string $sql) use ($role, $password): array {
	$pdo = new PDO('pgsql:host=localhost;dbname=' . $db, $role, $password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
	$q = $pdo->query($sql);
	return $q->columnCount() > 0 ? $q->fetchAll(PDO::FETCH_COLUMN) : array();
};
$tables = "SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname = 'public' ORDER BY 1";

// ---- the stand-ins ------------------------------------------------------------
foreach (array('bin', 'beside/install_tools', 'tmp', 'config') as $d) { mkdir($dir . '/' . $d, 0700, true); }
symlink($tools . '/sysadmin_tools', $dir . '/beside/sysadmin_tools');
$put = function (string $file, string $text) { file_put_contents($file, $text); chmod($file, 0755); };
// psql: one that asks to be postgres is written down, and runs as this site's role.
$put($dir . '/bin/psql', <<<'SH'
#!/bin/bash
args=("$@"); who=""
for i in "${!args[@]}"; do [ "${args[$i]}" = -U ] && { who="${args[$((i+1))]}"; args[$((i+1))]="$JY_ROLE"; }; done
echo "$who: $*" >> "$JY_CALLS"
[ "$who" = "$JY_ROLE" ] && exec "$JY_PSQL" "$@"
export PGPASSWORD="$JY_PASSWORD"
if [ "$who" = postgres ]; then
    case " $* " in
        *" -lqt "*) [ -z "$JY_HIDDEN" ] || exit 0 ;;
        *" -tAc "*|*" -d $JY_NAME -q "*) ;;
        *) cat > /dev/null 2>&1; exit 0 ;;      # a role or an owner: only postgres may
    esac
fi
case " $* " in *" -d "*) ;; *) args+=(-d postgres) ;; esac
exec "$JY_PSQL" -h localhost "${args[@]}"
SH);
$put($dir . '/bin/createdb', "#!/bin/bash\necho \"createdb \$*\" >> \"\$JY_CALLS\"\nPGPASSWORD=\"\$JY_PASSWORD\" exec \"\$JY_CREATEDB\" -h localhost -U \"\$JY_ROLE\" -T template0 \"\$JY_NAME\"\n");
$put($dir . '/bin/dropdb', "#!/bin/bash\necho \"dropdb \$*\" >> \"\$JY_CALLS\"\nPGPASSWORD=\"\$JY_PASSWORD\" exec \"\$JY_DROPDB\" -h localhost -U \"\$JY_ROLE\" \"\$JY_NAME\"\n");
$put($dir . '/bin/id', "#!/bin/bash\n[ \"\$*\" = -u ] && echo 0 || exec /usr/bin/id \"\$@\"\n");
$put($dir . '/beside/install_tools/site_db_role.sh', "#!/bin/bash\necho \"site_db_role \$*\" >> \"\$JY_CALLS\"\nexit \"\$JY_ROLE_ANSWER\"\n");

$environment = function (string $db, array $more = array()) use ($dir, $role, $password): array {
	$real = function (string $program): string { return trim((string)shell_exec('command -v ' . escapeshellarg($program))); };
	return $more + array('PATH' => $dir . '/bin:' . getenv('PATH'), 'TMPDIR' => $dir . '/tmp', 'JY_CALLS' => $dir . '/calls', 'JY_NAME' => $db,
		'JY_ROLE' => $role, 'JY_PASSWORD' => $password, 'JY_PSQL' => $real('psql'), 'JY_CREATEDB' => $real('createdb'), 'JY_DROPDB' => $real('dropdb'),
		'JY_HIDDEN' => '', 'JY_ROLE_ANSWER' => '0');
};
/** array(exit code, what it said, the calls it made) */
$run = function (array $command, array $env) use ($dir): array {
	file_put_contents($dir . '/calls', '');
	$proc = proc_open($command, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes, $dir, $env);
	$said = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	$rc = proc_close($proc);
	return array($rc, trim((string)$said), (string)file_get_contents($dir . '/calls'));
};

// ---- the database step of _site_init.sh -----------------------------------------
$source = (string)file_get_contents($tools . '/install_tools/_site_init.sh');
$from = strpos($source, '# Check if database already exists (handles');
$to = strpos($source, "# THE SITE'S OWN DATABASE ROLE\n");
check($from !== false && $to > $from, 'the database step is in _site_init.sh');
file_put_contents($dir . '/step.sh', "set -e\nset +H\nlog() { echo \"\$*\"; }\nlog_error() { echo \"ERROR: \$*\"; }\n"
	. 'SITENAME="$1"; SQL_RESTORE="$2"; SITE_ROOT="$3"; SCRIPT_DIR="$3/beside/install_tools"' . "\n"
	. '. ' . escapeshellarg($tools . '/install_tools/_site_db.sh') . "\n"
	. 'site_sql() { site_psql "$SITE_ROOT/config/Globalvars_site.php" "$@"; }' . "\n"
	. substr($source, $from, $to - $from) . "\necho WENT_ON\n");
$write_config = function (string $file, string $db) use ($role, $password) {
	$text = "<?php\n";
	foreach (array('dbname' => $db, 'dbusername' => $role, 'dbpassword' => $password) as $key => $value) {
		$text .= "\$this->settings['$key'] = " . var_export($value, true) . ";\n";
	}
	file_put_contents($file, $text);
	chmod($file, 0600);
};
$load = function (string $file, string $db, array $more = array()) use ($run, $environment, $write_config, $dir): array {
	$write_config($dir . '/config/Globalvars_site.php', $db);
	return $run(array('bash', $dir . '/step.sh', $db, $file, $dir), $environment($db, $more));
};
/** What was asked of the server as postgres, but for the list of its databases */
$as_postgres = function (string $calls): array {
	return array_values(array_filter(explode("\n", $calls), function ($call) { return strpos($call, 'postgres: ') === 0 && strpos($call, ' -lqt') === false; }));
};
$left = function () use ($dir): array { return array_values(array_diff(scandir($dir . '/tmp'), array('.', '..'))); };
$file = function (string $middle) use ($dir): string {
	static $n = 0;
	$path = $dir . '/file' . ++$n . '.sql.gz';
	file_put_contents($path, gzencode("-- PostgreSQL database dump\nSET client_encoding = 'UTF8';\nCREATE SCHEMA IF NOT EXISTS public;\n"
		. "COMMENT ON SCHEMA public IS 'standard public schema';\nCREATE TABLE public.one (id bigint);\nINSERT INTO public.one (id) VALUES (1);\n"
		. $middle . "CREATE TABLE public.two (id bigint);\n-- PostgreSQL database dump complete\n"));
	return $path;
};
$good = $file('');

section('A new site loads the install file as its own database user');
list($rc, $said, $calls) = $load($good, $name);
check($rc === 0 && strpos($said, 'WENT_ON') !== false && $ask($name, $tables) === array('one', 'two'), 'the file is loaded', "$rc $said");
check($as_postgres($calls) === array(), 'nothing of it as postgres', implode("\n", $as_postgres($calls)));
check(preg_match('/^createdb .*\nsite_db_role ' . $name . ' --db-name ' . $name . ' --empty\n/m', $calls) === 1, 'the site\'s role is made between the database and its tables', $calls);
check($left() === array(), 'and no copy of the file stays behind', implode(' ', $left()));
list($rc, $said, $calls) = $load($good, $name);
check($rc === 0 && strpos($calls, 'createdb') === false && strpos($calls, 'site_db_role') === false, 'a second run finds the database and loads nothing', "$rc $said\n$calls");
$drop($name);

section('A file that cannot be loaded safely, or whole, stops the install before a database is made');
foreach (array(
	'one that holds more than SQL and rows' => $file("\\echo hello\n"),
	'one that was cut short' => (function () use ($good, $dir) {
		file_put_contents($dir . '/short.sql.gz', substr((string)file_get_contents($good), 0, -20));
		return $dir . '/short.sql.gz';
	})(),
	'one whose last line is missing' => (function () use ($dir) {
		file_put_contents($dir . '/end.sql.gz', gzencode("-- PostgreSQL database dump\nCREATE TABLE public.one (id bigint);\n"));
		return $dir . '/end.sql.gz';
	})(),
) as $what => $path) {
	list($rc, $said, $calls) = $load($path, $name);
	check($rc === 1 && strpos($said, 'WENT_ON') === false && strpos($said, 'The reader said: ') !== false, $what . ': the install stops and says why', "$rc $said");
	check(strpos($calls, 'createdb') === false && !$exists($name) && $left() === array(), 'and leaves nothing', $calls . implode(' ', $left()));
	$drop($name);
}

section('A load that fails half way leaves no half-made site');
$bad = $file("INSERT INTO public.missing (id) VALUES (1);\n");
list($rc, $said, $calls) = $load($bad, $name);
check($rc === 1 && strpos($said, 'WENT_ON') === false && strpos($said, 'missing') !== false, 'the install stops and says what failed', "$rc $said");
check(!$exists($name) && $left() === array(), 'the database this run made is gone', $calls);
list($rc, $said) = $load($good, $name);
check($rc === 0 && $ask($name, $tables) === array('one', 'two'), 'so the next run starts from the beginning', "$rc $said");
$drop($name);
list($rc, $said) = $load($good, $name, array('JY_ROLE_ANSWER' => '1'));
check($rc === 1 && !$exists($name), 'nor does a site role that could not be made', "$rc $said");
$drop($name);

section('A database that was there before is never removed');
$live->exec("CREATE DATABASE $name TEMPLATE template0");
$ask($name, 'CREATE TABLE public.one AS SELECT 7 AS kept');
list($rc, $said, $calls) = $load($good, $name, array('JY_HIDDEN' => '1'));
check($rc === 1 && strpos($said, 'already exists - reusing it') !== false && strpos($calls, 'dropdb') === false, 'a load into it that fails drops nothing', "$rc $said\n$calls");
check($exists($name) && $ask($name, 'SELECT kept FROM public.one') === array(7), 'and it holds what it held');
$drop($name);

section('site_db_role.sh --empty: the role of a database with no tables yet');
$live->exec("CREATE DATABASE $name TEMPLATE template0");
$make_role = function (string ...$options) use ($run, $environment, $tools, $name): array {
	return $run(array_merge(array('bash', $tools . '/install_tools/site_db_role.sh', $name, '--db-name', $name, '--no-config'), $options), $environment($name));
};
list($rc, $said) = $make_role('--empty');
check($rc === 0 && strpos($said, 'SITE_DB_ROLE_OK joinery_' . $name) !== false, 'it proves the role connects', "$rc $said");
list($rc, $said) = $make_role();
check($rc === 1 && strpos($said, 'cannot read') !== false, 'without it, a site whose tables are missing is an error', "$rc $said");
$drop($name);

section('The release\'s own install file');
$shipped = $tools . '/install_tools/joinery-install.sql.gz';
list($rc, $said) = $load($shipped, $name);
$declared = preg_match_all('/^CREATE TABLE public\.(\S+) \($/m', (string)gzdecode((string)file_get_contents($shipped)), $m);
check($rc === 0 && $declared > 200 && count($ask($name, $tables)) === $declared, 'loads whole, ' . $declared . ' tables', "$rc $said");

// ---- the publisher's half -----------------------------------------------------------
$site = $dir . '/site';
mkdir($site . '/public_html/utils', 0700, true);
mkdir($site . '/config', 0700);
symlink($tools, $site . '/maintenance_scripts');
$public = rtrim(PathHelper::getBasePath(), '/');
exec('cp -r ' . implode(' ', array_map('escapeshellarg', array($public . '/includes', $public . '/data', $public . '/migrations', $public . '/email_templates',
	$public . '/settings.json', $public . '/admin_menus.json', $public . '/VERSION'))) . ' ' . escapeshellarg($site . '/public_html') . ' 2>&1', $copied, $rc);
check($rc === 0 && copy($public . '/utils/create_install_sql.php', $site . '/public_html/utils/create_install_sql.php'), 'a copied site to make a file from', implode("\n", $copied));
$write_config($site . '/config/Globalvars_site.php', $name);
$made = $dir . '/made.sql.gz';
$create = function () use ($run, $site, $made): array {
	return $run(array(PHP_BINARY, $site . '/public_html/utils/create_install_sql.php', '0.0.900000', $made), array('PATH' => getenv('PATH'), 'TMPDIR' => $site));
};

section('The publisher makes it from its own database, names and all');
$ask($name, "CREATE SEQUENCE public.\"it's a \"\"counter\"\"\"");
$column = $ask($name, "SELECT a.attname FROM pg_catalog.pg_index i JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
	WHERE i.indrelid = 'public.cco_country_codes'::regclass AND i.indisprimary")[0];
$ask($name, "ALTER SEQUENCE public.\"it's a \"\"counter\"\"\" OWNED BY public.cco_country_codes.$column");
$most = (int)$ask($name, "SELECT max($column) FROM public.cco_country_codes")[0];
list($rc, $said) = $create();
$sql = is_file($made) ? (string)gzdecode((string)file_get_contents($made)) : '';
preg_match_all('/^SELECT pg_catalog\.setval\(.*counter.*$/m', $sql, $m);
$line = (string)end($m[0]);   // pg_dump writes one of its own first, with the rows
$quoted = $line === "SELECT pg_catalog.setval('public.\"it''s a \"\"counter\"\"\"', $most, true);";
check($rc === 0 && $most > 0 && $quoted, 'a counter with quotes in its name is one quoted name in the file', "$rc $line " . substr($said, -600));
check($quoted && $ask($name, $line) === array($most), 'and the line sets that counter', $line);

$ask($name, 'CREATE FUNCTION public.added() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$');
$before = is_file($made) ? hash_file('sha256', $made) : '';
list($rc, $said) = $create();
check($rc === 1 && strpos($said, 'CREATE FUNCTION public.added') !== false, 'a function in that database stops the publish, by name', "$rc " . substr($said, -600));
check($before !== '' && hash_file('sha256', $made) === $before && !is_file($made . '.new'), 'and the last good file is still in its place');

section('A disk that fills up');
$source = (string)file_get_contents($public . '/utils/create_install_sql.php');
$body = preg_match('/^function put_whole\(.*?^}\n/ms', $source, $m) ? $m[0] : '';
list($rc, $said) = $run(array(PHP_BINARY, '-r', 'function fail($message): never { echo $message; exit(1); } ' . $body . ' put_whole("/dev/full", "text"); echo "WENT_ON";'), array('PATH' => getenv('PATH')));
check($rc === 1 && strpos($said, 'WENT_ON') === false && strpos($said, 'whole') !== false, 'a file that could not be written whole stops the run', "$rc $said");
check(preg_match('/^\s*(?:\$\w+ = )?file_put_contents\(/m', str_replace($body, '', $source)) === 0 && strpos($source, "fopen('php://memory', 'w+')") !== false,
	'and every part of the file is written that way');

harness_finish();
