<?php
/** @joinery-test
 * name: private_copy
 * tier: safe
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [public_html/tests/lib/private_copy.php, public_html/tests/run.php, public_html/tests/lib/launch.php]
 * timeout: 120
 */
/**
 * A run on a private copy of the tree (--mine, --files, --copy; tests/lib/private_copy.php).
 *
 * The parts are exercised on a small throwaway repository. The last section
 * makes a real copy of this tree in a temp folder and starts its runner, with
 * a gate directory of its own, so no other run is touched; it also shows that a
 * run which waited for the gate looks at the tree again.
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/discovery.php');
require_once(__DIR__ . '/../lib/gate.php');
harness_boot();

$ROOT = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/joinery-private-copy-' . getmypid();
mkdir($tmp . '/site/public_html/tests', 0755, true);
mkdir($tmp . '/site/config', 0755, true);
harness_defer(function () use ($tmp) { exec('rm -rf -- ' . escapeshellarg($tmp)); });
$site = $tmp . '/site';
$git = function ($repo, $args) use ($tmp) {
	// Only repositories of this test's own: with no folder named, git takes the one it is started in.
	if (strpos((string)$repo, $tmp) !== 0) throw new RuntimeException("not a repository of this test: '$repo' (git $args)");
	exec('git -C ' . escapeshellarg($repo) . ' -c user.name=t -c user.email=t@example.com ' . $args . ' 2>&1', $out, $rc);
	return $rc === 0 ? implode("\n", $out) : 'git failed: ' . implode("\n", $out);
};
$put = function ($rel, $text) use ($site) { file_put_contents($site . '/' . $rel, $text); };
foreach (array('a', 'b', 'c') as $f) $put("public_html/$f.php", "<?php // $f\n");
$put('.gitignore', "/config/\n/cache/\n/built/\n");
$put('config/Globalvars_site.php', "<?php\n\$this->settings['siteDir'] = 'real';\n\$this->settings['other'] = 'kept';\n\$this->settings['dbname'] = 'site_db';\n\$this->settings['upload_dir'] = 'site_uploads';\n\$this->settings['secret_box_key'] = 'never-copied';\n");
$put('config/some_key', 'k');
$git($tmp, 'init -q site');
$git($site, 'add -A');
$git($site, 'commit -qm first');

section('Which files are tested');
$put('public_html/a.php', "<?php // mine\n");
$put('public_html/b.php', "<?php // theirs\n");
$put('public_html/new.php', "<?php // mine too\n");
unlink($site . '/public_html/c.php');
$index_before = md5_file($site . '/.git/index');
list($tree, $err) = private_copy_tree($site, array('public_html/a.php', 'public_html/new.php', 'public_html/c.php'));
$diff = $git($site, 'diff-tree -r --name-status HEAD ' . $tree);
check($err === '' && $diff === "M\tpublic_html/a.php\nD\tpublic_html/c.php\nA\tpublic_html/new.php",
	'the tree is the last commit plus the named files: edited, new and deleted, and nobody else\'s', $err . $diff);
check(md5_file($site . '/.git/index') === $index_before, 'the repository\'s own index is left as it was');
list($all) = private_copy_tree($site, null);
check($all === gate_tree_id($site) && $all !== $tree, 'with no files named it is the whole tree as it stands');
list($none, $err) = private_copy_tree($site, array('public_html/nowhere.php'));
check($none === null && $err !== '', 'a file git does not know is an error, not a run without it', $err);

section('A table the tree has dropped since');
$put('public_html/old_class.php', "<?php class Old { public static \$tablename = 'old_things'; }\n");
$git($site, 'add public_html/old_class.php');
$was_head = $git($site, 'rev-parse HEAD');
$git($site, 'commit -qm old');
$git($tmp, 'clone -q --shared site behind');
$dropped = function ($table, $db = 'site_db') use ($tmp) { return private_copy_dropped_table($tmp . '/behind', $table, $db); };
check($dropped('old_things') === '', 'a copy at the tree\'s last commit makes what it has');
$git($site, 'rm -q public_html/old_class.php');
$git($site, 'commit -qm drops-it');
$why = $dropped('old_things');
check(strpos($why, 'has dropped that table since') !== false && strpos($why, substr($git($site, 'rev-parse HEAD'), 0, 9)) !== false, 'one behind it does not make a table dropped since, and says which commit to go to', $why);
check($dropped('new_things') === '' && $dropped('old_thing') === '', 'it does make one the tree never had: a session\'s new work');
check($dropped('old_things', 'test_site') === '' && $dropped('old_things', 'site_db_w2') === '', 'a database made for tests is its own to change');
$git($tmp . '/behind', 'config remote.origin.url ' . escapeshellarg($tmp . '/nowhere'));
check(strpos($dropped('old_things'), 'git cannot say') !== false, 'when git cannot answer the table is not made');
$git($site, 'reset -q --soft ' . $was_head);
$git($site, 'reset -q');

section('Whose files are they');
$log = array('mine' => array('public_html/a.php'), 'shared' => array('public_html/a.php' => array('other')),
	'unclear' => array('public_html/new.php' => array('other')), 'unowned' => array('public_html/c.php'), 'others' => array('public_html/b.php' => array('other')));
list($files, $say, $err) = private_copy_mine($site, array(), $log);
$text = implode("\n", $say);
check($files === array('public_html/a.php', 'public_html/new.php'), 'mine, and what the log cannot tell from mine', json_encode($files));
check(strpos($text, 'public_html/a.php  (other)') !== false && strpos($text, 'public_html/new.php  (or other)') !== false && strpos($text, 'public_html/c.php') !== false,
	'the shared, the unclear and the left-out files are each named', $text);
check(strpos($text, 'b.php') === false, 'another session\'s file is not mentioned');
list($files) = private_copy_mine($site, array('c.php', $site . '/public_html/b.php'), $log);
check(in_array('public_html/c.php', $files, true) && in_array('public_html/b.php', $files, true), 'files can be added by name, from public_html or in full', json_encode($files));
list($files, , $err) = private_copy_mine($site, array('.gitignore'), $log);
check($files === null && strpos($err, 'no uncommitted change') !== false, 'a named file with no change is refused', $err);
list($files, , $err) = private_copy_mine($site, array(), null);
check($files === null && strpos($err, '--mine=PATH') !== false, 'with no log and no names it says what to do', $err);
list($files) = private_copy_mine($site, array('a.php'), null);
check($files === array('public_html/a.php'), 'names alone are enough');
list(, $say) = private_copy_mine($site, array('a.php'), null);
check(strpos(implode("\n", $say), 'only the files you named') !== false, 'and the run says that is all it tests');
$weak = array('outranked' => array('public_html/b.php' => array('other'), 'public_html/a.php' => array('other'))) + $log;
list($files, $say) = private_copy_mine($site, array(), $weak);
$text = implode("\n", $say);
check(!in_array('public_html/b.php', $files, true) && preg_match('/^LEFT OUT, 1 changed while a command of yours ran.*\n  public_html\/b\.php  \(other\)$/m', $text) === 1,
	'a file another session is the likelier author of is left out, counted and named', $text);
list($files, $say, $err) = private_copy_mine($site, array('b.php'), $log, true);
$text = implode("\n", $say);
check($files === array('public_html/b.php') && $err === '', '--files is the whole list: nothing the log calls mine comes with it', json_encode($files));
check(preg_match('/^Not named, so not tested.*\(2\):\n  public_html\/a\.php\n  public_html\/new\.php  \(or other\)$/', $text) === 1, 'and the run names what the log calls mine or perhaps mine', $text);
list(, $say) = private_copy_mine($site, array('a.php', 'new.php'), $log, true);
$text = implode("\n", $say);
check(strpos($text, 'Not named') === false && strpos($text, 'public_html/a.php  (other)') !== false && strpos($text, 'public_html/new.php  (other)') !== false, 'a named file another session edited too is said to be whole', $text);
list($files, $say, $err) = private_copy_mine($site, array('b.php'), null, true);
check($files === array('public_html/b.php') && count($say) === 1 && strpos($say[0], 'cannot say') !== false && $err === '', 'it needs no log, and says what it then cannot tell', implode("\n", $say));
mkdir($site . '/public_html/folder');
file_put_contents($site . '/public_html/folder/one.php', "<?php\n");
file_put_contents($site . '/public_html/folder/two.php', "<?php\n");
$by_folder = array('mine' => array('public_html/a.php', 'public_html/folder/one.php'), 'outranked' => array('public_html/folder/two.php' => array('third')));
list($files, $say) = private_copy_mine($site, array('folder', './a.php'), $by_folder, true);
$text = implode("\n", $say);
check($files === array('public_html/folder/one.php', 'public_html/folder/two.php', 'public_html/a.php'), 'a folder is the changed files in it, and ./a.php is a.php', json_encode($files));
check(strpos($text, 'Not named') === false && strpos($text, 'public_html/folder/two.php  (third)') !== false, 'so none of them is called untested, and another session\'s is said to be in', $text);
array_map('unlink', glob($site . '/public_html/folder/*'));
rmdir($site . '/public_html/folder');
check(strpos(private_copy_mine($site, array(), $log, true)[2], '--files=PATH') !== false && strpos(private_copy_mine($site, array('.gitignore'), $log, true)[2], "--files: '.gitignore' has no uncommitted change") === 0,
	'an empty list is refused, and so is a file with no change');

section('The copy');
list($copy, $err) = private_copy_build($site, $tree, $tmp . '/one');
check($copy === $tmp . '/one/site' && $err === '', 'the copy is made, in a folder named as the site\'s is', $err);
check(gate_tree_id($copy) === $tree && $git($copy, 'rev-parse HEAD') === $git($site, 'rev-parse HEAD'), 'it holds the tree under test, on the same commit');
$changed = coverage_changed_files($copy); sort($changed);
check($changed === array('public_html/a.php', 'public_html/c.php', 'public_html/new.php'), 'its uncommitted files are the ones under test, which is what --changed reads', json_encode($changed));
check(strpos((string)file_get_contents($copy . '/public_html/b.php'), 'theirs') === false, 'another session\'s edit is not in it');
$told = getenv(WORKER_DATABASE_ENV); // set when this suite itself runs in a copy
$told_agent = getenv(PRIVATE_COPY_AGENT_ENV);
putenv(WORKER_DATABASE_ENV . '=this_site');
putenv(PRIVATE_COPY_AGENT_ENV);
$settings = (function ($file) { $this->settings = array(); require $file; return $this->settings; })->call(new class { public $settings; }, $copy . '/config/Globalvars_site.php');
check($settings == array('siteDir' => $copy . '/public_html', 'baseDir' => $tmp . '/one/', 'dbname' => 'this_site', 'upload_dir' => 'site_uploads', 'other' => 'kept', 'secret_box_key' => 'never-copied'), 'it reads the site\'s own settings, with its own folder', json_encode(array_keys($settings)));
putenv(WORKER_DATABASE_ENV . ($told === false ? '' : '=' . $told));
$as_text = (string)file_get_contents($copy . '/config/Globalvars_site.php');
check(strpos($as_text, "\$this->settings['other'] = 'kept';") !== false, 'and says it as text too, for the scripts that read the file and do not run it');
check(strpos($as_text, 'never-copied') === false && (fileperms($copy . '/config/Globalvars_site.php') & 0777) === 0600, 'without the key to the sealed values, and for this account only');
check(strpos($as_text, "= 'site_db'") === false && strpos($as_text, 'site_uploads') === false, 'and not the database or the uploads, which a worker database changes');
check(is_link($copy . '/cache/tests/live') && readlink($copy . '/cache/tests/live') === $site . '/cache/tests/live', 'runs here and in the real tree see each other alive');
check(is_link($copy . '/config/some_key') && !is_link($copy . '/config/Globalvars_site.php'), 'the rest of config is the real one');
mkdir($copy . '/built');
file_put_contents($copy . '/built/compiled', 'x');
file_put_contents($copy . '/public_html/leftover.php', '<?php');
file_put_contents($copy . '/public_html/b.php', '<?php // a suite wrote here');
unlink($site . '/public_html/new.php');
list($tree2) = private_copy_tree($site, array('public_html/a.php'));
list(, $err) = private_copy_build($site, $tree2, $tmp . '/one');
check($err === '' && gate_tree_id($copy) === $tree2, 'made again it holds the new tree exactly, whatever the last run left', $err);
check(!file_exists($copy . '/public_html/leftover.php') && !file_exists($copy . '/public_html/new.php') && file_exists($copy . '/public_html/c.php') && file_exists($copy . '/built/compiled'),
	'leftovers go, a file no longer changed is the commit\'s again, and compiled code stays');
check($git($site, 'status --short') === " M public_html/a.php\n M public_html/b.php\n D public_html/c.php", 'the real tree is as it was', $git($site, 'status --short'));

section('A clone whose config is a link to the real site\'s');
// As a clone made by hand for testing has it. What the copy writes must never
// reach what the link leads to.
mkdir($tmp . '/real/config', 0755, true);
mkdir($tmp . '/real/logs');
mkdir($tmp . '/real/vendor');
$real_file = $tmp . '/real/config/Globalvars_site.php';
copy($site . '/config/Globalvars_site.php', $real_file);
chmod($real_file, 0664);
$git($tmp, 'clone -q site linked');
$linked = $tmp . '/linked';
foreach (array('config', 'logs', 'vendor') as $d) symlink($tmp . '/real/' . $d, $linked . '/' . $d);
file_put_contents($linked . '/public_html/a.php', "<?php // edited in the clone\n");
$state = function () use ($tmp, $real_file) {
	clearstatcache(true);
	return array(md5_file($real_file), fileperms($real_file), filemtime($real_file), fileperms($tmp . '/real/config'), scandir($tmp . '/real/config'), scandir($tmp . '/real/logs'));
};
$real_was = $state();
list($tree3, $err) = private_copy_tree($linked, null);
check($err === '' && $git($linked, 'diff-tree -r --name-status HEAD ' . $tree3) === "M\tpublic_html/a.php", 'the links are not among the files under test', $err . $git($linked, 'diff-tree -r --name-status HEAD ' . $tree3));
list($tree3m) = private_copy_tree($linked, array('public_html/a.php', 'config'));
check($tree3m === $tree3, 'not even when one is named');
list($copy3, $err) = private_copy_build($linked, $tree3, $tmp . '/three');
check($err === '' && !is_link($copy3 . '/config') && !is_link($copy3 . '/logs') && is_file($copy3 . '/config/Globalvars_site.php') && readlink($copy3 . '/vendor') === $linked . '/vendor',
	'the copy has a config and logs of its own', $err);
check($state() === $real_was, 'and the real site\'s are untouched', json_encode(array($real_was, $state())));
if ($copy3 !== null) {
	exec('rm -rf -- ' . escapeshellarg($copy3 . '/config'));
	symlink($tmp . '/real/config', $copy3 . '/config'); // left by whatever ran there last
	list(, $err) = private_copy_build($linked, $tree3, $tmp . '/three');
	check($err === '' && !is_link($copy3 . '/config') && $state() === $real_was, 'a link found in the copy goes, and what it leads to is untouched', $err . json_encode($state()));
}

section('A session that worked in another tree first');
// The copy was made from a second clone of the site, and that one is gone.
$other = $tmp . '/other/site';
mkdir(dirname($other));
$git($tmp, 'clone -q site other/site');
mkdir($other . '/config');
copy($site . '/config/Globalvars_site.php', $other . '/config/Globalvars_site.php');
file_put_contents($other . '/public_html/only_there.php', "<?php // only there\n");
$git($other, 'add public_html/only_there.php');
$git($other, 'commit -qm there');
list($there) = private_copy_tree($other, array());
list($copy4, $err) = private_copy_build($other, $there, $tmp . '/four');
check($err === '' && is_file($copy4 . '/public_html/only_there.php'), 'a copy is made from the other tree', $err);
exec('rm -rf -- ' . escapeshellarg($other));
$put('public_html/a.php', "<?php // since\n");
$git($site, 'commit -qam since');
list($here) = private_copy_tree($site, array());
list($copy4, $err) = private_copy_build($site, $here, $tmp . '/four');
check($err === '' && $copy4 !== null && !is_file($copy4 . '/public_html/only_there.php')
	&& file_get_contents($copy4 . '/public_html/a.php') === "<?php // since\n", 'the same copy then follows this tree', (string)$err);
check($copy4 !== null && $git($copy4, 'config remote.origin.url') === $site && $git($copy4, 'rev-parse HEAD') === $git($site, 'rev-parse HEAD'), 'its last commit and its origin too');

section('Whose folder is it');
mkdir($tmp . '/home');
$a = private_copy_claim($tmp . '/home', 'some session');
$b = private_copy_claim($tmp . '/home', 'some session');
check(basename($a[0]) === 'some_session' && basename($b[0]) === 'some_session-2', 'a second run at the same time gets a folder of its own', $a[0] . ' ' . $b[0]);
fclose($b[1]);
chmod($tmp . '/home', 0755);
$was_open = private_copy_closed_at($a[0]);
chmod($tmp . '/home', 0700);
check($was_open !== $tmp . '/home' && private_copy_closed_at($a[0]) === $tmp . '/home', 'a folder that keeps other users out, and so the document sandbox, is named', (string)$was_open);
chmod($tmp . '/home', 0755);
mkdir($tmp . '/home/not-a-copy');
touch($tmp . '/home/some_session/' . PRIVATE_COPY_LOCK, time() - 9 * 86400);
touch($tmp . '/home/some_session-2/' . PRIVATE_COPY_LOCK, time() - 9 * 86400);
mkdir($tmp . '/home/kept');
touch($tmp . '/home/kept/' . PRIVATE_COPY_LOCK, time() - 9 * 86400);
touch($tmp . '/home/kept/KEEP');
$beside = private_copy_claim($tmp . '/home', 'kept');
check(basename($beside[0]) === 'kept-2', 'a copy marked KEEP is not claimed, whatever the session is called', $beside[0]);
$gone = private_copy_prune($tmp . '/home');
check(is_dir($tmp . '/home/kept'), 'nor removed, however old');
check($gone === array('some_session-2') && is_dir($a[0]) && is_dir($tmp . '/home/not-a-copy'), 'an unused copy goes; one in use and a folder that is not a copy stay', json_encode($gone));

section('What runs from the real tree');
putenv(PRIVATE_WEB_ENV); // this suite's own copy's server is not the one asked here
check(private_copy_in_place(array('needs' => array('installed-site'))) && private_copy_in_place(array('needs' => array('dev-web', 'installed-site')))
	&& !private_copy_in_place(array('needs' => array('dev-web'))) && !private_copy_in_place(array('needs' => array('node'))),
	'a suite that needs the installed site, and no other');
check(private_copy_asks_web(array('needs' => array('dev-web')), array()) && private_copy_asks_web(array('needs' => array()), array('web' => true))
	&& !private_copy_asks_web(array('needs' => array('node')), array('files' => array())), 'one that asks for pages is known by its header or its last run');
$asked = array('path' => 'tests/run.php', 'web' => true, 'status' => 'fail');
check(private_copy_asked_web($asked, $ROOT) && private_copy_asked_web(array('status' => 'pass') + $asked, $ROOT), 'a suite of the copy that asked the web server gave no result, passed or failed');
check(!private_copy_asked_web($asked, null) && !private_copy_asked_web($asked + array('in_place' => true), $ROOT) && !private_copy_asked_web(array('web' => false) + $asked, $ROOT)
	&& !private_copy_asked_web(array('path' => 'tests/no_such_test.php') + $asked, $ROOT), 'one run in the real tree did, and one the real tree does not have can only be judged here');

$one = array('path' => $ROOT . '/tests/run.php', 'meta' => array('name' => 'one'));
list($again, $lost) = private_copy_run_again(array('tests/run.php' => $asked, 'tests/gone_test.php' => array('path' => 'tests/gone_test.php', 'status' => 'pass', 'stats' => array('failed' => 0))), array($one), $ROOT, '/real');
check($again === array(array('_in_place' => '/real') + $one) && count($lost) === 1 && $lost[0]['path'] === 'tests/gone_test.php' && $lost[0]['status'] === 'fail' && $lost[0]['stats']['failed'] === 1,
	'any declared suite is run again, a borrowed one too, and one that cannot be is a failure', json_encode(array($again, $lost)));

putenv(PRIVATE_COPY_AGENT_ENV . ($told_agent === false ? '' : '=' . $told_agent));

section('The agent');
mkdir($tmp . '/agent');
$git($tmp . '/agent', 'init -q');
file_put_contents($tmp . '/agent/main.go', 'committed');
$git($tmp . '/agent', 'add -A');
$git($tmp . '/agent', '-c user.name=t -c user.email=t@example.com commit -q -m one');
file_put_contents($tmp . '/agent/main.go', 'being edited');
file_put_contents($tmp . '/agent/new.go', 'being edited');
$agent = private_copy_agent($tmp . '/agent', $tmp . '/one');
check($agent === $tmp . '/one/joinery-agent' && file_get_contents($agent . '/main.go') === 'committed' && !file_exists($agent . '/new.go'), 'at its last commit, nobody\'s unfinished edits are in it', $agent);
private_copy_agent($tmp . '/agent', $tmp . '/one', gate_tree_id($tmp . '/agent'));
check(file_get_contents($agent . '/main.go') === 'being edited' && file_exists($agent . '/new.go') && trim($git($agent, 'status --porcelain')) !== ''
	&& $git($agent, 'rev-parse HEAD') === $git($tmp . '/agent', 'rev-parse HEAD'), 'as it stands, they are, and show as uncommitted');
private_copy_agent($tmp . '/agent', $tmp . '/one');
check(file_get_contents($agent . '/main.go') === 'committed' && !file_exists($agent . '/new.go'), 'and a later run at the last commit has none of them');
$git($tmp . '/agent', 'add -A');
$git($tmp . '/agent', '-c user.name=t -c user.email=t@example.com commit -q -m two');
private_copy_agent($tmp . '/agent', $tmp . '/one');
check(file_get_contents($agent . '/main.go') === 'being edited' && file_exists($agent . '/new.go'), 'the next run brings it up to date');
check(private_copy_agent($tmp . '/home', $tmp . '/one') === '', 'a folder that is no repository gives none');
check(gate_agent_id($agent) === gate_agent_id($tmp . '/agent') && gate_agent_id($agent) !== null, 'the copy and what it was made from are one agent to the runner, so either borrows the other\'s passes');
$probe = 'require_once ' . var_export($ROOT . '/tests/lib/launch.php', true) . '; require_once ' . var_export($ROOT . '/tests/lib/gate.php', true) . '; require_once ' . var_export($ROOT . '/tests/lib/repo_guard.php', true) . ';'
	. '$d = array("path" => $argv[1] . "/tests/x_gate.sh", "meta" => array("name" => "x", "tier" => "safe", "env" => "any", "covers" => array("a")));'
	. '$r = array(run_one($d, $argv[1], 20), run_one($d + array("_in_place" => $argv[2]), $argv[1], 20)); echo json_encode($r);';
foreach (array('copyside', 'realside') as $side) {
	mkdir("$tmp/$side/tests", 0755, true);
	file_put_contents("$tmp/$side/tests/x_gate.sh", "echo \"from $side \$PWD [\$" . PRIVATE_COPY_ENV . "]\"; exit 1\n");
}
exec(PRIVATE_COPY_ENV . '=set ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($probe) . ' ' . escapeshellarg("$tmp/copyside") . ' ' . escapeshellarg("$tmp/realside") . ' 2>&1', $out);
$r = json_decode(implode('', $out), true);
$said = array_map('json_encode', is_array($r) ? $r : array('', ''));
check(strpos($said[0], 'from copyside') !== false && strpos($said[0], '[set]') !== false, 'a suite of the copy runs in the copy', implode('', $out));
check(strpos($said[1], 'from realside') !== false && strpos($said[1], '[]') !== false && !empty($r[1]['in_place']) && $r[1]['reach_complete'] === false && $r[1]['path'] === 'tests/x_gate.sh',
	'one of the real tree runs there, is marked so, and is never lent to a later run', $said[1]);

section('The runner, in a real copy of this tree');
$run = function ($root, $args, $env = array()) use ($tmp) {
	$cmd = 'env -u ' . PRIVATE_COPY_ENV . ' JOINERY_GATE_DIR=' . escapeshellarg($tmp . '/gate') . ' JOINERY_TEST_COPIES=' . escapeshellarg($tmp . '/copies');
	foreach ($env as $k => $v) $cmd .= ' ' . $k . '=' . escapeshellarg($v);
	exec($cmd . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/run.php') . ' ' . $args . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out));
};
foreach (array('--mine --copy', '--mine --changed', '--mine --only=tests/unit/private_copy_test.php', '--files=', '--files=tests/run.php --mine', '--files=tests/run.php --copy=HEAD', '--files=tests/run.php --changed', 'live --copy', 'deploy --mine') as $args) {
	list($rc, $out) = $run($ROOT, $args);
	check($rc === 2 && substr_count($out, "\n") === 0 && $out !== '', "refused with one line: $args", $out);
}
list($rc, $out) = $run($ROOT, '--copy --only=tests/unit/dns_resolver_test.php');
$copies = glob($tmp . '/copies/*/*/public_html/tests/run.php');
check($rc === 0 && strpos($out, 'Testing a copy of the whole tree as it stands') === 0 && strpos($out, 'PASS dns_resolver') !== false && count($copies) === 1, 'one suite runs in the copy', $out);
$records = glob($tmp . '/gate/runs/*.json');
// What a copy of the last commit holds, without starting its runner: that one is the commit's.
$head_tree = private_copy_tree(dirname($ROOT), array())[0];
check($head_tree !== null && $head_tree === private_copy_code_only(dirname($ROOT), trim(private_copy_git(dirname($ROOT), array('rev-parse', 'HEAD^{tree}'))[1][0]))[0], '--copy=HEAD is the last commit, with nobody\'s edits');
$rec = $records ? json_decode((string)file_get_contents($records[0]), true) : array();
check(count($records) === 1 && ($rec['tree'] ?? '') !== '' && $rec['tree'] === gate_tree_id(dirname($copies[0], 3)), 'its record is in the gate everybody shares and names the tree it tested', json_encode($rec['tree'] ?? null));

if (count($copies) !== 1) harness_finish(); // failed above; all that follows works in that copy
$copy_root = dirname($copies[0], 2);

section('The schema update asks before it makes a table');
// Started by hand in the copy, as a person would, with nothing of the runner's set. The
// tree the copy came from is a stand-in that has dropped one model, and the database is
// one that only writes down what it is asked.
$ahead = $tmp . '/ahead';
$git($tmp, 'clone -q --shared --no-checkout ' . escapeshellarg(dirname($copy_root)) . ' ahead');
$git($ahead, 'read-tree HEAD');
$git($ahead, 'update-index --force-remove public_html/data/settings_class.php');
$git($ahead, 'commit -qm drops-settings');
$alternates = dirname($copy_root) . '/.git/objects/info/alternates';
$store_was = (string)file_get_contents($alternates);
$origin_was = $git(dirname($copy_root), 'config --get remote.origin.url');
file_put_contents($alternates, $store_was . $ahead . "/.git/objects\n");
$git(dirname($copy_root), 'config remote.origin.url ' . escapeshellarg($ahead));
$by_hand = 'require ' . var_export($copy_root . '/includes/PathHelper.php', true) . ';
	class NoDatabase { public $asked = array(); function query($sql) { return new class { function fetchColumn() { return "site_db"; } }; }
		function prepare($sql) { $this->asked[] = $sql; throw new PDOException("not a database"); } }
	$make = new ReflectionMethod("DatabaseUpdater", "createTableIfMissing");
	foreach (array("Setting", "User") as $class) { $db = new NoDatabase(); $r = $make->invoke(new DatabaseUpdater(), $class, array(), $db); $said[$class] = array(count($db->asked), implode(" ", $r["errors"])); }
	echo "said:" . json_encode($said);';
$out = array();
exec('env -u ' . PRIVATE_COPY_ENV . ' ' . WORKER_DATABASE_ENV . '=' . escapeshellarg((string)Globalvars::get_instance()->get_setting('dbname')) . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($by_hand) . ' 2>&1', $out);
file_put_contents($alternates, $store_was);
$git(dirname($copy_root), 'config remote.origin.url ' . escapeshellarg($origin_was));
$out = implode("\n", $out);
$said = json_decode((string)substr(strstr($out, 'said:'), 5), true);
check(($said['Setting'][0] ?? null) === 0 && strpos($said['Setting'][1] ?? '', 'has dropped that table since') !== false, 'a dropped table is not made, and the run is told', $out);
check(($said['User'][0] ?? 0) > 0, 'one the tree still has is', $out);

section('A suite nobody knew asks for a page');
// The real tree is a stand-in, whose version of the suite only reports a pass.
mkdir($tmp . '/real/tests/unit', 0755, true);
touch($tmp . '/real/tests/run.php');
symlink($copy_root . '/tests/lib', $tmp . '/real/tests/lib');
$probe_file = '/tests/unit/zz_asks_web_test.php';
$header = "<?php\n/** @joinery-test\n * name: zz_asks_web\n * tier: safe\n * env: any\n * needs: []\n */\n";
file_put_contents($copy_root . $probe_file, $header . "require_once(__DIR__ . '/../lib/harness.php');\nrequire_once(__DIR__ . '/../lib/http.php');\nharness_boot();\ntry { harness_request('GET', '/'); } catch (RuntimeException \$e) {}\ncheck(true, 'it went on');\nharness_finish();\n");
$contract = array('name' => 'zz_asks_web', 'stats' => array('total' => 7, 'passed' => 7, 'failed' => 0, 'skipped' => 0), 'web' => true);
file_put_contents($tmp . '/real' . $probe_file, $header . 'echo ' . var_export("\n" . JOINERY_RESULT_SENTINEL . json_encode($contract) . "\n", true) . ";\n");
$ask = function () use ($tmp, $copy_root) {
	exec(PRIVATE_COPY_ENV . '=' . escapeshellarg($tmp . '/real') . ' ' . WORKER_DATABASE_ENV . '=' . escapeshellarg((string)Globalvars::get_instance()->get_setting('dbname')) . ' JOINERY_GATE_DIR=' . escapeshellarg($tmp . '/gate') . ' '
		. escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($copy_root . '/tests/run.php') . ' --fresh --only=tests/unit/zz_asks_web_test.php 2>&1', $said, $rc);
	return array($rc, implode("\n", $said));
};
// A file where the server's folder goes: this run gets no server.
exec('rm -rf -- ' . escapeshellarg(dirname($copy_root, 2) . '/web')); // an earlier run's
touch(dirname($copy_root, 2) . '/web');
list($rc, $out) = $ask();
check($rc === 0 && strpos($out, 'has no web server of its own') !== false && strpos($out, 'zz_asks_web asks for a page: it runs again from the shared tree') !== false && preg_match('/PASS zz_asks_web +7\/7 .*\[shared tree\]/', $out) === 1 && strpos($out, 'Tests: 1 passed, 0 failed of 1 ') !== false,
	'with no server it runs again from the real tree, and only that result counts, even when it swallowed the refusal', $out);
// Its request makes the site log a warning, in a run where no other suite asks the site.
mkdir($tmp . '/logs');
$warning = 'PHP Warning:  Undefined variable $x in ' . $tmp . '/real/index.php on line 3';
file_put_contents($tmp . '/logs/error.log', str_replace('line 3', 'line 1', $warning) . "\n");
file_put_contents($tmp . '/real' . $probe_file, 'file_put_contents(' . var_export($tmp . '/logs/error.log', true) . ', ' . var_export($warning . "\n", true) . ", FILE_APPEND);\n", FILE_APPEND);
list($rc, $out) = $ask();
unlink(dirname($copy_root, 2) . '/web');
check($rc !== 0 && strpos($out, 'index.php:3') !== false && strpos($out, 'index.php:1') === false, 'a warning the site logs meanwhile fails the run, and an older one does not', $out);
if (private_web_fpm() !== '' && is_executable('/usr/sbin/apache2')) {
	list($rc, $out) = $ask();
	$got = array_filter(array_map(function ($run) { return $run['results']['tests/unit/zz_asks_web_test.php'] ?? null; }, iterator_to_array(gate_records_load($tmp . '/gate'), false)));
	$got = reset($got) ?: array();
	check($rc === 0 && preg_match('/PASS zz_asks_web +2\/2 /', $out) === 1 && strpos($out, 'shared tree') === false && strpos($out, 'runs again') === false, 'the copy\'s own server answers it', $out);
	check(!empty($got['web_traced']) && !empty($got['reach_complete']) && in_array('public_html/serve.php', $got['files'] ?? array()) && in_array('public_html/includes/RouteHelper.php', $got['files'] ?? array()),
		'what the page ran is on its record, so the pass can be lent', json_encode(array_diff_key($got, array('sections' => 1, 'files' => 1))));
	exec('pgrep -f ' . escapeshellarg(preg_quote(dirname($copy_root, 2) . '/web') . '/(fpm|apache)\\.conf') . ' | xargs -r ps -o comm= -p', $left);
	check(!preg_grep('/fpm|apache/', $left), 'and the server went with the run', implode(' ', $left));
} else {
	harness_skip('the copy\'s own server answers it', 'Apache or PHP-FPM is not here');
}
unlink($copy_root . $probe_file);

section('A run that waited looks at the tree again');
$waited = function ($touch) use ($tmp, $copy_root) {
	$lock = gate_lock_open($tmp . '/gate');
	if (!gate_try_lock($lock)) return 'the test could not take its own gate';
	$out = $tmp . '/waited.txt';
	$p = proc_open('env -u ' . PRIVATE_COPY_ENV . ' JOINERY_GATE_CUTOFF=0 JOINERY_GATE_DIR=' . escapeshellarg($tmp . '/gate') . ' ' . WORKER_DATABASE_ENV . '=' . escapeshellarg((string)Globalvars::get_instance()->get_setting('dbname')) . ' '
		. escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($copy_root . '/tests/run.php') . ' --fresh --only=tests/unit/dns_resolver_test.php',
		array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $out, 'w'), 2 => array('file', $out, 'a')), $pipes);
	for ($i = 0; $i < 300 && strpos((string)@file_get_contents($out), 'Waiting (') === false; $i++) usleep(100000);
	if ($touch) file_put_contents($copy_root . '/includes/ZzEditedDuringTheWait.php', "<?php\n");
	flock($lock, LOCK_UN); // closing is not enough: the child has the same open file
	fclose($lock);
	proc_close($p);
	return (string)file_get_contents($out);
};
$out = $waited(false);
check(strpos($out, 'Gate acquired') !== false && strpos($out, 'The tree changed') === false && strpos($out, 'RESULT: PASS') !== false, 'nothing changed: it goes on as planned', $out);
$out = $waited(true);
check(strpos($out, 'The tree changed during the wait') !== false && strpos($out, 'RESULT: PASS') !== false, 'the tree changed: it chooses its suites again', $out);
$records = glob($tmp . '/gate/runs/*.json');
sort($records);
$rec = json_decode((string)file_get_contents(end($records)), true);
check(($rec['tree'] ?? '') === gate_tree_id(dirname($copy_root)), 'and its record names the tree as it is now');

harness_finish();
