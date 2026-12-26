<?php
/** @joinery-test
 * name: private_web
 * tier: safe
 * slow: true
 * env: dev-only
 * needs: []
 * timeout: 120
 * covers: [public_html/tests/lib/private_web.php, maintenance_scripts/install_tools/default_virtualhost.conf, public_html/tests/lib/private_web_note.php]
 */
/**
 * A private copy's own web server (tests/lib/private_web.php), on a site made up here:
 * its serve.php does what the address says, so no database is needed.
 *
 *   - it starts, answers on the site's own host name and https, and routes as the
 *     installer's virtual host does;
 *   - what a suite's requests ran is known: files, functions, the file asked for, what a
 *     shutdown function loads, and a note that comes after the answer; the server's own
 *     make-up is part of it;
 *   - a request that dies, never was, or never reached PHP makes the reach incomplete;
 *   - a suite of a copy with no server, or on another database, is refused, and one that
 *     says it asks for pages and asks this server for none fails;
 *   - it ends when told, when its runner is killed, and when the next run starts, and a
 *     run started inside a run leaves the outer one's alone;
 *   - the runner lends a pass whose pages are known, and picks such a suite by them.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/http.php');
require_once(__DIR__ . '/../lib/gate.php');
require_once(__DIR__ . '/../lib/launch.php');
require_once(__DIR__ . '/../lib/php_warnings.php');
require_once(__DIR__ . '/../lib/repo_guard.php');
harness_boot();

if (!is_executable('/usr/sbin/apache2') || private_web_fpm() === '' || !is_executable('/usr/bin/openssl') || posix_geteuid() === 0) {
	harness_skip('A private copy\'s web server', 'Apache, PHP-FPM or openssl is not here, or this is root');
	harness_finish();
}

// This run may itself be in a private copy: what it was told is put aside.
$told = array();
foreach (array(PRIVATE_WEB_ENV, PRIVATE_WEB_SUITE_ENV, PRIVATE_COPY_ENV, WORKER_DATABASE_ENV) as $e) $told[$e] = getenv($e);
$tell = function (array $env) { foreach ($env as $k => $v) putenv($v === false ? $k : "$k=$v"); };
$tmp = harness_owned_scratch_dir('private_web');
$copy = $tmp . '/site';
$dir = $tmp . '/web';
harness_defer(function () use ($tell, $told, $dir) { private_web_stop($dir); $tell($told); });
foreach (array('public_html/tests/lib', 'public_html/assets', 'public_html/includes', 'logs', 'static_files', 'maintenance_scripts/install_tools') as $d) mkdir("$copy/$d", 0755, true);
copy(dirname(__DIR__, 3) . '/maintenance_scripts/install_tools/default_virtualhost.conf', $copy . '/maintenance_scripts/install_tools/default_virtualhost.conf');
foreach (array('private_web_note', 'function_trace') as $f) copy(__DIR__ . "/../lib/$f.php", "$copy/public_html/tests/lib/$f.php");
file_put_contents($copy . '/public_html/assets/site.css', 'body{}');
foreach (array('page', 'late', 'later', 'never') as $f) file_put_contents("$copy/public_html/includes/$f.php", "<?php\nfunction fx_$f() { return '$f'; }\nfunction fx_{$f}_unused() {}\n");
file_put_contents($copy . '/public_html/serve.php', <<<'PHP'
<?php
$at = $_GET['__route'] ?? '';
if ($at === 'page') { require __DIR__ . '/includes/page.php'; echo fx_page(); }
elseif ($at === 'late') { register_shutdown_function(function () { require __DIR__ . '/includes/late.php'; fx_late();
	register_shutdown_function(function () { register_shutdown_function(function () { require __DIR__ . '/includes/later.php'; fx_later(); }); }); }); echo 'late'; }
elseif ($at === 'slow') { echo 'slow'; fastcgi_finish_request(); usleep(400000); require __DIR__ . '/includes/late.php'; }
elseif ($at === 'dies') { posix_kill(getmypid(), 9); } // web PHP has no SIGKILL
elseif ($at === 'warns') { echo $nothing_here; }
elseif ($at === 'about') { echo json_encode(array('https' => $_SERVER['HTTPS'] ?? '', 'host' => $_SERVER['HTTP_HOST'], 'port' => $_SERVER['SERVER_PORT'], 'from' => $_SERVER['REMOTE_ADDR'],
	'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '', 'db' => getenv('JOINERY_TEST_DBNAME'), 'q' => $_GET)); }
elseif (is_file(__DIR__ . '/' . $at)) readfile(__DIR__ . '/' . $at);
else { http_response_code(404); }
PHP);
$host = private_web_host();
$suite = 'tests/unit/some_test.php';
$get = function ($path, $opts = array()) { return harness_request('GET', $path, $opts + array('accept' => null)); };

section('It starts and answers as the site');
$t = microtime(true);
$why = private_web_start($copy, $dir, 'a_database', $host);
check($why === '', 'it starts', $why);
if ($why !== '') harness_finish();
check(microtime(true) - $t < 5, 'in no time worth noticing', round(microtime(true) - $t, 2) . ' s');
$tell(array(PRIVATE_COPY_ENV => dirname(__DIR__, 2), WORKER_DATABASE_ENV => 'a_database', PRIVATE_WEB_SUITE_ENV => private_web_note_name($suite)));
$since = microtime(true);
$r = $get('/about?x=1', array('headers' => array('Authorization: Bearer abc')));
$said = $r['json'];
check($r['status'] === 200 && $said['host'] === $host && $said['https'] === 'on' && $said['port'] === '443', 'at the site\'s own address, over https', $r['error'] . ' ' . $r['body']);
check($said['db'] === 'a_database' && $said['auth'] === 'Bearer abc' && $said['q'] === array('__route' => 'about', 'x' => '1'), 'on the database it was given, with the sign-in header and the query passed on', $r['body']);
$from = harness_http_loopback_source();
check($get('/about', array('from' => $from))['json']['from'] === $from, 'and it sees the address a request was sent from');
check($get('/no/such/page')['status'] === 404 && $get('/serve.php')['status'] === 404, 'the front controller answers for every address');
$here = @stream_socket_client('tcp://' . harness_http_origin_ip() . ':' . explode(':', private_web_about()['https'])[1], $no, $msg, 2);
check($here === false, 'only this machine can reach it');

section('What a suite\'s pages ran');
private_web_reach($suite, $since);
$get('/page'); $get('/assets/site.css'); $get('/late');
$r = private_web_reach($suite, microtime(true));
$inc = 'public_html/includes/';
check($r['complete'], 'every request that began has ended');
check(in_array('public_html/serve.php', $r['files']) && in_array($inc . 'page.php', $r['files']) && !in_array($inc . 'never.php', $r['files']), 'the files they loaded, and no other', json_encode($r['files']));
check(in_array('public_html/assets/site.css', $r['files']), 'the file an address names');
check(in_array($inc . 'late.php', $r['files']) && in_array($inc . 'later.php', $r['files']), 'one loaded as the request shut down, and by what a shutdown function registered in turn', json_encode($r['files']));
check(!array_diff(PRIVATE_WEB_PARTS, $r['files']) && count($r['files']) === 5 + count(PRIVATE_WEB_PARTS) && !preg_grep('#^/#', $r['files']), 'and what the server is made of, once each', json_encode($r['files']));
if (extension_loaded('xhprof')) check(in_array('fx_page', $r['functions']) && in_array('fx_late', $r['functions']) && !in_array('fx_page_unused', $r['functions']) && in_array('private_web_fpm_conf', $r['functions']), 'the functions they ran, and no other but the server\'s own', json_encode($r['functions']));
else harness_skip('the functions they ran', 'xhprof is not here');
$t = microtime(true);
check($get('/slow')['body'] === 'slow' && microtime(true) - $t < 0.35, 'an answer can come before its request has ended');
$r = private_web_reach($suite, microtime(true));
check($r['complete'] && in_array($inc . 'late.php', $r['files']), 'its note is waited for', json_encode($r['files']));
check(private_web_reach($suite, microtime(true) + 5)['complete'] === false, 'a suite that asked and left no note is not complete');
$died = $get('/dies'); $get('/page');
$r = private_web_reach($suite, microtime(true));
check($died['status'] === 503 && $r['complete'] === false && in_array($inc . 'page.php', $r['files']), 'nor is one with a request that died', $died['status'] . ' ' . json_encode($r));
$get('/page');
private_web_aim(curl_init("https://$host/page"), $host); // and never sent
check(private_web_reach($suite, microtime(true))['complete'] === false, 'nor one with a request that PHP never saw, whatever the others left');
$r = $get('/static_files/uploads/page');
$alone = private_web_reach($suite, microtime(true));
check($r['status'] === 307 && $alone['complete'] === false, 'as when Apache answers by itself', $r['status'] . ' ' . json_encode($alone));
$r = $get('http://' . $host . '/page');
check($r['status'] === (is_dir('/etc/letsencrypt/live/' . $host) ? 308 : 200), 'plain http is answered as the site answers it', (string)$r['status']);
private_web_reach($suite, microtime(true));
$r = $get('http://' . $host . '/page', array('follow' => true));
check($r['body'] === 'page' && private_web_reach($suite, microtime(true))['complete'], 'a request followed to a page has that page\'s note');
sleep(1); // a note's time is in whole seconds
$tell(array(PRIVATE_WEB_SUITE_ENV => false));
$since = microtime(true);
$get('/page');
check(in_array($inc . 'page.php', private_web_reach($suite, $since)['files']), 'a request that names no suite counts for the ones running then');
check(!in_array($inc . 'page.php', private_web_reach($suite, $since + 5)['files']), 'and for none that starts later');
$ch = curl_init("https://$host/page");
private_web_aim($ch, $host);
curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array(PRIVATE_WEB_SUITE_HEADER . ': ../ab12')));
check(curl_exec($ch) === 'page' && !glob($dir . '/*.began') && !glob($dir . '/ab12*'), 'a name cannot put a note outside the notes', json_encode(glob($dir . '/*')));
$tell(array(PRIVATE_WEB_SUITE_ENV => private_web_note_name($suite)));

section('What it logs');
$mark = php_warnings_mark($copy);
$get('/warns');
check(count(preg_grep('/nothing_here at serve\.php/', php_warnings_since($mark, $copy . '/public_html'))) === 1, 'a warning a page raised is found in the copy\'s own log',
	(string)@file_get_contents($copy . '/logs/error.log'));

section('Who may ask');
$refused = function () use ($get) { try { $get('/page'); return ''; } catch (\RuntimeException $e) { return $e->getMessage(); } };
check($refused() === '', 'a suite on the server\'s database');
$tell(array(WORKER_DATABASE_ENV => 'another'));
check(strpos($refused(), 'another database') !== false, 'not one on another: it would see other rows than it made');
$tell(array(WORKER_DATABASE_ENV => 'a_database', PRIVATE_WEB_ENV => false));
check(strpos($refused(), 'real tree') !== false, 'nor one of a copy with no server');
$asked = array('path' => 'tests/run.php', 'web' => true);
check(private_copy_asked_web($asked, dirname(__DIR__, 2)), 'which runs again from the real tree');
$tell(array(PRIVATE_COPY_ENV => false));
check(private_web_refusal() === '', 'the real tree\'s own suites are never refused');
$tell(array(PRIVATE_COPY_ENV => dirname(__DIR__, 2), PRIVATE_WEB_ENV => $dir));
check(!private_copy_asked_web($asked, dirname(__DIR__, 2)) && private_copy_asked_web($asked + array('worker_database' => true), dirname(__DIR__, 2)), 'with a server, only one on a worker\'s database runs again');
$one = array('path' => dirname(__DIR__) . '/run.php', 'meta' => array());
check(private_copy_run_again(array('tests/run.php' => $asked), array($one), dirname(__DIR__, 2), '/real')[0] === array(array('_web' => true) + $one), 'and there it runs in the copy');

$r = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export(dirname(__DIR__) . '/lib/private_web.php', true)
	. '; $was = getenv(PRIVATE_WEB_ENV); $why = private_web_start("/nowhere", "/dev/null/web", "x", "h"); echo json_encode(array($was, $why !== "", getenv(PRIVATE_WEB_ENV)));')), true);
check($r === array($dir, true, false), 'a run inside this one that gets no server does not ask this one\'s', json_encode($r));

section('Its passes are lent, and picked by what the pages ran');
$tell(array(PRIVATE_COPY_ENV => false, WORKER_DATABASE_ENV => 'a_database'));
file_put_contents($copy . '/public_html/tests/x_test.php', '<?php $c = ' . var_export(array('name' => 'x', 'stats' => array('total' => 1, 'passed' => 1, 'failed' => 0, 'skipped' => 0), 'web' => true, 'files' => array('public_html/tests/x_test.php'), 'functions' => array('own')), true) . ';
$a = private_web_about_($argv); $ch = curl_init("https://' . $host . '/page"); curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECT_TO => array("' . $host . ':443:" . $a["https"]), CURLOPT_CAINFO => $a["cert"],
	CURLOPT_HTTPHEADER => array("' . PRIVATE_WEB_SUITE_HEADER . ': " . getenv("' . PRIVATE_WEB_SUITE_ENV . '") . "/ab12"))); curl_exec($ch);
function private_web_about_() { return json_decode(file_get_contents(getenv("' . PRIVATE_WEB_ENV . '") . "/about.json"), true); }
echo "\n' . JOINERY_RESULT_SENTINEL . '" . json_encode($c) . "\n";');
$meta = array('name' => 'x', 'tier' => 'db', 'env' => 'any', 'needs' => array('dev-web'), 'covers' => array());
$r = run_one(array('path' => $copy . '/public_html/tests/x_test.php', 'meta' => $meta), $copy . '/public_html', 30);
check(!empty($r['web_traced']) && in_array($inc . 'page.php', $r['files']) && in_array('public_html/tests/x_test.php', $r['files']) && $r['reach_complete'] === true,
	'a result holds what its pages ran, and is complete', json_encode($r));
$r2 = run_one(array('path' => $copy . '/public_html/tests/x_test.php', 'meta' => $meta, '_in_place' => $copy . '/public_html'), $copy . '/public_html', 30);
check(empty($r2['web_traced']) && $r2['reach_complete'] === false, 'one from the real tree does not, and is not', json_encode($r2));
check(private_web_left(array(), array('SandboxRelay::loopback')) && !private_web_left(array('public_html/includes/SandboxRelay.php'), array('SandboxRelay::send'))
	&& private_web_left(array('public_html/includes/SandboxRelay.php'), null) && !private_web_left(array('public_html/includes/User.php'), null), 'core\'s request to the real site is noticed; with no trace, its file is enough');
check(method_exists('SandboxRelay', 'loopback'), 'by the name it has');
check(in_array('private_web_note_name', (array)coverage_fnset_get($copy . '/public_html', $r['functions_set'] ?? '')) || isset(coverage_fnset_get($copy . '/public_html', $r['functions_set'] ?? '')['private_web_note_name']) || !extension_loaded('xhprof'),
	'with the functions that make the server', json_encode($r['functions_set'] ?? null));
$silent = str_replace("'web' => true,", '', (string)file_get_contents($copy . '/public_html/tests/x_test.php'));
file_put_contents($copy . '/public_html/tests/y_test.php', $silent);
$y = array('path' => $copy . '/public_html/tests/y_test.php', 'meta' => array('name' => 'y') + $meta);
$r = run_one($y, $copy . '/public_html', 30);
check($r['status'] === 'fail' && strpos($r['note'] ?? '', 'harness_request()') !== false, 'one that says dev-web and asked this server for nothing fails: its own client asks the real site', json_encode($r));
check(run_one(array('_in_place' => $copy . '/public_html') + $y, $copy . '/public_html', 30)['status'] === 'pass'
	&& run_one(array('meta' => array('needs' => array()) + $y['meta']) + $y, $copy . '/public_html', 30)['status'] === 'pass', 'not one run from the real tree, nor one that never said so');
$pick = function ($changed, $fn = array(), $traced = true) use ($meta, $inc) {
	$entry = array('files' => array($inc . 'page.php', 'public_html/tests/x_test.php', PRIVATE_WEB_PARTS[1]), 'functions' => array('fx_page' => true, 'private_web_fpm_conf' => true), 'web' => true, 'covers' => array());
	if ($traced) $entry['web_traced'] = true;
	return coverage_select(array(array('path' => 'public_html/tests/x_test.php', 'meta' => $meta)), array('public_html/tests/x_test.php' => $entry), array($changed), array(), $fn)['selected'] !== array();
};
check($pick($inc . 'page.php') && !$pick($inc . 'never.php'), 'a change to a file a page loaded picks it, a change to one none loaded does not');
check($pick($inc . 'never.php', array(), false), 'where the pages are not known, any change to core does');
foreach (array(true, false) as $traced) {
	$how = $traced ? '' : ' (pages not known)';
	foreach (array('public_html/views/n.php', 'public_html/plugins/other/admin/admin_n.php') as $f) check($pick($f, array($f => COVERAGE_SEEN_UNLOADED), $traced), "a file that came or went does too, core's or any plugin's$how: $f");
	foreach (array('public_html/permissions.json', 'public_html/plugins/other/plugin.json', 'public_html/assets/js/a.js', 'public_html/theme/default/theme.json') as $f) check($pick($f, array(), $traced), "and one that pages read and never load$how: $f");
	foreach (array('public_html/docs/a.json', 'public_html/plugins/other/tests/n_test.php', 'public_html/tests/unit/n_test.php', 'public_html/CLAUDE.md', 'maintenance_scripts/x.sh') as $f)
		check(!$pick($f, array($f => COVERAGE_SEEN_UNLOADED), $traced), "not one that no page reads$how: $f");
}
check($pick(PRIVATE_WEB_PARTS[1], array(PRIVATE_WEB_PARTS[1] => array('private_web_fpm_conf' => true))) && $pick(PRIVATE_WEB_PARTS[1], array(PRIVATE_WEB_PARTS[1] => null)), 'a change to how the server is made picks it');

$page = "<?php\n/** @joinery-admin class=config */\n/** Prose. */\nfunction fx() { return 1; }\n";
$open = str_replace('class=config', 'class=personal', $page);
check(coverage_function_change($page, $open) === COVERAGE_SEEN_UNLOADED && !coverage_code_unchanged(array('p.php' => array($page, $open))), 'an admin page opened to others is a change, and one a refused visitor\'s page shows');
check(coverage_code_unchanged(array('p.php' => array($page, str_replace('Prose', 'Other prose', $page)))) === array('p.php' => true) && coverage_function_change($page, str_replace('1', '2', $page)) === array('fx' => true), 'any other comment is still prose, and a body still its function\'s');

// What the map keeps: a run that may have reached less adds to the list, and the list is known in full only if each part is.
if (!is_dir($copy . '/cache/tests')) mkdir($copy . '/cache/tests', 0755, true);
$key = 'public_html/tests/x_test.php';
$after = function (array ...$runs) use ($copy, $key) {
	@unlink(coverage_map_path($copy . '/public_html'));
	foreach ($runs as $r) coverage_map_update(array($r + array('path' => 'tests/x_test.php', 'status' => 'pass', 'stats' => array('total' => 1, 'passed' => 1, 'failed' => 0, 'skipped' => 0))), $copy . '/public_html');
	return coverage_map_load($copy . '/public_html')[$key];
};
$full = array('files' => array('a.php'), 'web' => true, 'web_traced' => true);
$blind = array('files' => array('b.php'), 'web' => true);
$less = array('stats' => array('total' => 1, 'passed' => 1, 'failed' => 0, 'skipped' => 1));
$own = array('files' => array('a.php'), 'web' => true);                                    // the suite's own files...
$pages = array('files' => array('a.php', 'page.php'), 'web' => true, 'web_traced' => true); // ...are always the first of a traced run's
check(empty($after($own, $less + $pages)['web_traced']), 'also where the longer list happens to equal the last run\'s');
check(!empty($after($full)['web_traced']) && empty($after($blind)['web_traced']) && empty($after($full, $blind)['web_traced']), 'the map knows whose pages are known, and forgets it when a run of them was not traced');
check(!empty($after($blind, $full)['web_traced']), 'a full traced run makes it known again');
check(empty($after($blind, $less + $full)['web_traced']) && !empty($after($full, $less + $full)['web_traced']), 'one that skipped a check does so only where all of the list was traced');

$git = function ($args) use ($tmp) { exec('env -u ' . REPO_GUARD_ENV . ' git -C ' . escapeshellarg($tmp . '/repo') . ' -c user.name=t -c user.email=t@example.com -c core.hooksPath=/dev/null ' . $args . ' 2>&1', $out, $rc); return trim(implode("\n", $out)); };
mkdir($tmp . '/repo');
$git('init -q');
file_put_contents($tmp . '/repo/old.php', "<?php\nfunction a() { return 1; }\n");
file_put_contents($tmp . '/repo/gone.php', "<?php\nfunction c() { return 1; }\n");
$git('add -A');
$git('commit -q -m one');
file_put_contents($tmp . '/repo/old.php', "<?php\nfunction a() { return 2; }\n");
file_put_contents($tmp . '/repo/new.php', "<?php\nfunction b() { return 1; }\n");
unlink($tmp . '/repo/gone.php');
$ch = coverage_changed_function_changes($tmp . '/repo', array('old.php', 'new.php', 'gone.php'), array());
check(is_array($ch['old.php']) && $ch['new.php'] === COVERAGE_SEEN_UNLOADED && $ch['gone.php'] === COVERAGE_SEEN_UNLOADED, '--changed knows a file that came and one that went', json_encode($ch));
$was = $git('rev-parse HEAD^{tree}');
$git('add -A');
$changed = gate_changed_between($tmp . '/repo', $was, $git('write-tree'), $same, $ch);
check($changed !== null && is_array($ch['old.php'] ?? null) && ($ch['new.php'] ?? null) === COVERAGE_SEEN_UNLOADED && ($ch['gone.php'] ?? null) === COVERAGE_SEEN_UNLOADED, 'and so does a run that looks for passes to borrow', json_encode(array($changed, $ch)));

section('It ends with the run');
$servers = function () use ($dir) { exec('pgrep -f ' . escapeshellarg(preg_quote($dir) . '/(fpm|apache)\\.conf'), $p); return count(array_filter($p, function ($i) { return strpos((string)@file_get_contents("/proc/$i/comm"), 'pgrep') === false && strpos((string)@file_get_contents("/proc/$i/comm"), 'sh') !== 0; })); };
check($servers() > 0, 'while it runs');
$inside = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export(dirname(__DIR__) . '/lib/private_web.php', true) . '; echo private_web_dir(' . var_export($copy, true) . ');')));
check(preg_match('#^' . preg_quote($dir) . '/run-\d+/web$#', $inside) === 1 && private_web_dir($copy) === $dir, 'a run inside this one keeps its server elsewhere, so this one\'s goes on', $inside);
$first = private_web_about()['https'];
check(private_web_start($copy, $dir, 'a_database', $host) === '' && @stream_socket_client('tcp://' . $first, $no, $msg, 1) === false, 'the next run\'s stops one left in its folder');
private_web_stop($dir);
check($servers() === 0, 'told to stop, nothing of it is left');
$child = pcntl_fork();
if ($child === 0) { private_web_start($copy, $dir, 'a_database', $host); posix_kill(getmypid(), SIGKILL); }
pcntl_waitpid($child, $st);
for ($i = 0; $i < 60 && $servers() > 0; $i++) usleep(100000);
check($servers() === 0 && is_file($dir . '/about.json'), 'its runner killed outright, it goes too');
file_put_contents($dir . '/keeper.pid', (string)getmypid());
private_web_stop($dir);
check(true, 'a keeper\'s number that now belongs to another program is left alone');

harness_finish();
