<?php
/** @joinery-test
 * name: dump_check
 * tier: safe
 * env: any
 * needs: []
 * covers: [maintenance_scripts/sysadmin_tools/_dump_check.php]
 */
/**
 * The reader a restore runs over a dump before it touches the database
 * (maintenance_scripts/sysadmin_tools/_dump_check.php): what a backup holds goes
 * through byte for byte but for its owners, anything else is refused by name,
 * and a file two programs could read in two ways is refused whatever is asked.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$tool = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/_dump_check.php';
$dir = harness_scratch_dir('dump_check');

$open = "-- PostgreSQL database dump\n";
$close = "-- PostgreSQL database dump complete\n";
/** array(exit code, what it said, the file it wrote, the roles it named) of $sql between the lines a dump opens and closes with */
$read = function (string $sql, array $options = array(), bool $between = true) use ($tool, $dir, $open, $close): array {
	file_put_contents($dir . '/in.sql', $between ? $open . $sql . $close : $sql);
	@unlink($dir . '/out.sql');
	@unlink($dir . '/roles');
	$said = array();
	exec('php -n ' . escapeshellarg($tool) . ' --in ' . escapeshellarg($dir . '/in.sql') . ' --out ' . escapeshellarg($dir . '/out.sql')
		. ' --roles ' . escapeshellarg($dir . '/roles') . ' ' . implode(' ', $options) . ' 2>&1', $said, $rc);
	$wrote = (string)@file_get_contents($dir . '/out.sql');
	return array($rc, implode("\n", $said), $between ? substr($wrote, strlen($open), -strlen($close)) : $wrote, (string)@file_get_contents($dir . '/roles'));
};

section('What pg_dump writes for a site goes through');
$dump = <<<'SQL'
--
-- PostgreSQL database dump
--

\restrict aBc123

-- Dumped from database version 18.7

SET statement_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET default_tablespace = '';
SET default_table_access_method = heap;

ALTER SCHEMA public OWNER TO joinery_demo;
COMMENT ON SCHEMA public IS '';

CREATE TABLE public.t (
    id bigint NOT NULL,
    v text DEFAULT 'it''s; \'::text,
    "odd "" name" text[] DEFAULT ARRAY[]::text[],
    CONSTRAINT v_ok CHECK (((v)::text <> 'x;y'::text))
);

ALTER TABLE public.t OWNER TO joinery_demo;
COMMENT ON COLUMN public.t.v IS 'one
COPY public.t (id) FROM stdin;
ALTER TABLE public.t OWNER TO postgres;
$$ :name \! touch x -- two';
CREATE SEQUENCE public.t_id_seq
    START WITH 1
    CACHE 1;
ALTER SEQUENCE public.t_id_seq OWNER TO joinery_demo;
ALTER SEQUENCE public.t_id_seq OWNED BY public.t.id;
ALTER TABLE ONLY public.t ALTER COLUMN id SET DEFAULT nextval('public.t_id_seq'::regclass);
COPY public.t (id, v, "odd "" name") FROM stdin;
1	CREATE FUNCTION f() x;	\N
2	\\restrict abc	{}
3	ALTER TABLE x OWNER TO y;	{}
4	DROP TABLE y; \\.	{}
\.

SELECT pg_catalog.setval('public.t_id_seq', 4, true);
ALTER TABLE ONLY public.t
    ADD CONSTRAINT t_pkey PRIMARY KEY (id);
CREATE UNIQUE INDEX t_v ON public.t USING btree (lower(v)) WHERE (v ~ '^[^''"$]+$'::text);
CREATE INDEX "T odd" ON public.t USING gin (v public.ops) WITH (fastupdate='off');
REVOKE USAGE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO iemap_demo;
GRANT SELECT(id),SELECT(v) ON TABLE public.t TO iemap_demo;
GRANT SELECT,USAGE ON SEQUENCE public.t_id_seq TO "Odd, ""Role""" WITH GRANT OPTION;

--
-- PostgreSQL database dump complete
--

\unrestrict aBc123

SQL;
list($rc, $said, $wrote, $roles) = $read($dump, array(), false);
check($rc === 0, 'nothing in it is refused', $said);
$expected = preg_replace('/^(?:\\\\(?:un)?restrict aBc123|ALTER (?:SCHEMA|SEQUENCE) \S+ OWNER TO joinery_demo;|ALTER TABLE public\.t OWNER TO joinery_demo;)\n/m', '', $dump);
check($wrote === $expected, 'what is loaded is the same file but for the owners and the \\restrict pair, a row or a comment that reads like either kept');
check($roles === "iemap_demo\nOdd, \"Role\"\n", 'the roles its grants name are listed, PUBLIC left out', $roles);
check(strpos($said, '4 rows, 3 ownership statements taken out, 0 not on the list') !== false, 'and it says what it read', $said);

section('Anything else is refused by name');
$table = "CREATE TABLE public.t (a int);\n";
foreach (array(
	"CREATE FUNCTION public.f() RETURNS int\n    LANGUAGE sql\n    AS \$_\$ SELECT 1; \$_\$;" => 'CREATE FUNCTION public.f (line 3)',
	'CREATE TRIGGER guard BEFORE INSERT ON public.t FOR EACH ROW EXECUTE FUNCTION public.f();' => 'CREATE TRIGGER guard (line 3)',
	"CREATE VIEW public.\"My View\" AS\n SELECT a FROM public.t;" => 'CREATE VIEW public."My View" (line 3)',
	'CREATE MATERIALIZED VIEW public.m AS SELECT 1 AS x WITH NO DATA;' => 'CREATE MATERIALIZED VIEW public.m (line 3)',
	'CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;' => 'CREATE EXTENSION IF NOT EXISTS pg_trgm (line 3)',
	"CREATE TYPE public.mood AS ENUM (\n    'ok'\n);" => 'CREATE TYPE public.mood (line 3)',
	'CREATE DOMAIN public.d AS text;' => 'CREATE DOMAIN public.d (line 3)',
	'CREATE SCHEMA other;' => 'CREATE SCHEMA other (line 3)',
	'CREATE POLICY p ON public.t USING (true);' => 'CREATE POLICY p (line 3)',
	'ALTER TABLE public.t ENABLE ROW LEVEL SECURITY;' => 'ALTER TABLE public.t (line 3)',
	'ALTER TABLE public.t DISABLE TRIGGER ALL;' => 'ALTER TABLE public.t (line 3)',
	'ALTER DEFAULT PRIVILEGES FOR ROLE a IN SCHEMA public GRANT SELECT ON TABLES TO b;' => 'ALTER DEFAULT PRIVILEGES FOR ROLE a (line 3)',
	'GRANT pg_execute_server_program TO joinery_demo;' => 'GRANT pg_execute_server_program (line 3)',
	'GRANT ALL ON FUNCTION public.f() TO joinery_demo;' => 'GRANT ALL ON FUNCTION public.f (line 3)',
	'GRANT ALL ON DATABASE demo TO joinery_demo;' => 'GRANT ALL ON DATABASE demo (line 3)',
	"SET SESSION AUTHORIZATION 'postgres';" => 'SET SESSION AUTHORIZATION (line 3)',
	'SET ROLE postgres;' => 'SET ROLE postgres (line 3)',
	'SET standard_conforming_strings = off;' => 'SET standard_conforming_strings (line 3)',
	"SET client_encoding = 'SJIS';" => 'SET client_encoding (line 3)',
	"SET default_tablespace = 'x';" => 'SET default_tablespace (line 3)',
	"SELECT pg_catalog.set_config('search_path', 'evil', false);" => 'SELECT pg_catalog.set_config (line 3)',
	"SELECT pg_read_file('/etc/passwd');" => 'SELECT pg_read_file (line 3)',
	"INSERT INTO public.t VALUES (1);" => 'INSERT INTO public.t (line 3)',
	"COPY public.t (a) FROM PROGRAM 'id';" => 'COPY public.t (line 3)',
	"COPY public.t (a) FROM '/etc/passwd';" => 'COPY public.t (line 3)',
	"COPY (SELECT 1) TO PROGRAM 'id';" => 'COPY (line 3)',
	"DO \$\$ BEGIN END \$\$;" => 'DO (line 3)',
	"COMMENT ON EXTENSION plpgsql IS 'x';" => 'COMMENT ON EXTENSION plpgsql (line 3)',
	'DROP TABLE public.t;' => 'DROP TABLE public.t (line 3)',
	'create view public.v as select 1;' => 'a statement this does not know (line 3)',
	'somebody@example.com said hello;' => 'a statement this does not know (line 3)',
) as $sql => $name) {
	list($rc, $said) = $read($table . $sql . "\n");
	check($rc === 3 && trim($said) === '- ' . $name, substr($name, 0, -9), 'exit ' . $rc . ': ' . $said);
}
list($rc, $said) = $read($table . str_repeat("DROP TABLE public.t;\n", 25));
check($rc === 3 && substr_count($said, 'DROP TABLE') === 20 && strpos($said, 'and 5 more') !== false, 'a long list is cut, and says so');
list($rc, $said) = $read("INSERT INTO public.people VALUES ('somebody@example.com', 'secret');\n");
check(strpos($said, 'somebody') === false && strpos($said, 'secret') === false, 'no value is ever printed', $said);

section('Asked to, it lets such a statement through, whole');
$function = "CREATE FUNCTION public.f() RETURNS int\n    LANGUAGE plpgsql\n    AS \$x\$ BEGIN; ALTER TABLE a OWNER TO b;\n\$\$ ' \" \$x\$;\n";
list($rc, $said, $wrote) = $read($table . $function . "ALTER FUNCTION public.f() OWNER TO postgres;\n", array('--allow-unlisted'));
check($rc === 0 && $wrote === $table . $function, 'the function is there to the letter and its owner is not', $said . "\n" . $wrote);
check(strpos($said, '1 not on the list') !== false, 'and it says how many it let through', $said);

section('A file that could be read in two ways is refused, asked to or not');
foreach (array(
	"\\! touch /tmp/x" => 'a psql command',
	"\\connect other" => 'a psql command',
	"\\restrict abc def" => 'a psql command',
	"\\unrestrict abc\n\\! id" => 'a psql command',
	"SELECT 1 \\g |id" => 'a psql command',
	"SELECT 1 \\gexec" => 'a psql command',
	"SELECT :HOME;" => 'a psql variable',
	"SELECT :'x';" => 'a psql variable',
	"DROP TABLE a; DROP TABLE b;" => 'more than one statement on a line',
	"-- a comment\rDROP TABLE a;" => 'a carriage return in a comment',
	"DROP TABLE a\r;" => 'a carriage return outside quotes',
	"DROP TABLE a /* ; */;" => 'a comment inside a statement',
	"DROP TABLE a -- ;\n;" => 'a comment inside a statement',
	"SELECT E'a'\n'b\\'; DROP TABLE c; --';" => 'two strings side by side',
	"CREATE RULE r AS ON INSERT TO public.t DO (DELETE FROM public.t; SELECT 1);" => 'a statement inside another',
	"COPY public.t (a) FROM stdin;\n1\n\\.\r\nDROP TABLE a;\n\\." => 'a carriage return after the end of a table',
	"COPY public.t (a) FROM stdin WITH (FORMAT csv);\n'\n\\.\nDROP TABLE a;" => 'rows in another form',
	"copy public.t from STDIN;\n'\n\\.\nDROP TABLE a;" => 'rows in another form',
	"ALTER TABLE public.t ALTER COLUMN a SET DEFAULT 1\$\$;\nCOMMENT ON TABLE public.t IS '\$\$;\nDROP TABLE a;\n';" => 'a dollar quote against',
	"ALTER TABLE public.t ALTER COLUMN a SET DEFAULT \$\$a\$\$\$\$;\nCOMMENT ON TABLE public.t IS '\$\$;\nDROP TABLE a;\n';" => 'a dollar quote against',
	"ALTER TABLE public.t ALTER COLUMN a )(;\nCOMMENT ON TABLE public.t IS ');\nDROP TABLE a;\n';" => 'a bracket that closes nothing',
	"ALTER TABLE public.t ALTER COLUMN a SET DEFAULT 1.E'\\';\nDROP TABLE a; --';" => 'a quote inside a name',
) as $sql => $what) {
	list($rc, $said) = $read($table . $sql . "\n");
	list($rc_asked) = $read($table . $sql . "\n", array('--allow-unlisted'));
	check($rc === 4 && $rc_asked === 4 && strpos($said, $what) !== false, $what . ': ' . json_encode(substr($sql, 0, 40)), 'exit ' . $rc . '/' . $rc_asked . ': ' . $said);
}
list($rc, , $wrote) = $read("COMMENT ON TABLE public.t IS E'a\\'; DROP TABLE x; --\\\\';\n");
check($rc === 0 && $wrote !== '', 'an E string ends where psql says it does');

section('A file cut short or damaged is said to be');
foreach (array(
	"CREATE TABLE public.t (\n    a int" => 'ends in the middle of the statement at line 2',
	"COPY public.t (a) FROM stdin;\n1\n2" => 'ends in the middle of the table at line 2',
	"COMMENT ON TABLE public.t IS 'never closed;\n" => 'ends in the middle of the statement at line 2',
	"CREATE TABLE public.t (a int);\n\0\n" => 'a zero byte',
	"COPY public.t (a) FROM stdin;\n1\0\n\\.\n" => 'a zero byte',
) as $sql => $what) {
	list($rc, $said) = $read($open . $sql, array('--allow-unlisted'), false);
	check($rc === 5 && strpos($said, $what) !== false, $what, 'exit ' . $rc . ': ' . $said);
}

foreach (array(
	$open . $table => 'it stops before the line a PostgreSQL dump ends with, so rows or tables are missing',
	$open . $table . $close . $table => 'it stops before the line a PostgreSQL dump ends with, so rows or tables are missing',
	$table . $close => 'it does not look like a PostgreSQL dump',
	'' => 'it does not look like a PostgreSQL dump',
	"PGDMP\x01\x0f\0\0" => 'it does not look like a PostgreSQL dump',
	'<html>502</html>' => 'it does not look like a PostgreSQL dump',
) as $file => $what) {
	list($rc, $said) = $read((string)$file, array('--allow-unlisted'), false);
	check($rc === 5 && $said === $what, substr($what, 0, 40) . ': ' . json_encode(substr((string)$file, 0, 60), JSON_INVALID_UTF8_SUBSTITUTE), 'exit ' . $rc . ': ' . $said);
}

section('Read from a pipe, it lets whatever writes to it finish');
file_put_contents($dir . '/long.sql', "not a dump\n" . str_repeat("--\n", 400000));
exec('bash -c ' . escapeshellarg('cat ' . escapeshellarg($dir . '/long.sql') . ' | php -n ' . escapeshellarg($tool) . ' --in - ; echo "${PIPESTATUS[@]}"') . ' 2>&1', $piped);
check($piped === array('it does not look like a PostgreSQL dump', '0 5'), 'the writer ends well and the reader says no', implode(' / ', $piped));

section('A row longer than the reader takes at once');
$long = str_repeat('x', 1048574) . '\\.' . str_repeat('y', 1048576) . "\n";
list($rc, $said, $wrote) = $read("COPY public.t (a) FROM stdin;\n" . $long . "\\.\nDROP TABLE public.t;\n");
check($rc === 3 && strpos($said, 'DROP TABLE public.t (line 5)') !== false, 'is one row, and the table ends where it ends', $said);

harness_finish();
