<?php
/**
 * A run on a private copy of the tree (--mine, --copy).
 *
 * Several sessions edit one working tree. A run in it tests everybody's
 * unfinished edits, and a file saved while it runs changes what the later
 * suites test. These two options run the suites in a folder of their own:
 *
 *   --mine   the last commit plus the files this session changed, and only the
 *            suites those files can reach (it implies --changed)
 *   --copy   the whole tree exactly as it stands when the run is started
 *   --copy=HEAD  the last commit, with nobody's edits (the night run)
 *
 * The copy is a git clone that shares the real repository's objects. Its HEAD is
 * the real HEAD and its uncommitted files are the ones under test, so every
 * part of the runner that asks git (the selection, the tree id, the reuse of
 * earlier results) gets the right answer without knowing it is in a copy.
 *
 * One thing stays shared because the box has only one of it: the gate (its
 * lock, its holder and the run records), through JOINERY_GATE_DIR, and with it
 * the coverage map, through PRIVATE_COPY_ENV. The site's database is the box's too;
 * suites that can do without its rows get one of their own (worker_databases.php).
 *
 * A suite that asks the site for a page is answered by a web server the run starts for
 * its copy (private_web.php). One that says with `needs: [installed-site]` (or another of
 * PRIVATE_COPY_SITE_NEEDS) that it tests the installed site has nothing to test in a
 * copy. It runs from the real tree, and its result is never lent to a later run, since that
 * tree is not the one the record names.
 *
 * A copy is kept between runs (compiled code and all) and brought up to date by
 * git, so only the first run of a session pays for making one. One unused for
 * PRIVATE_COPY_TTL_S is removed.
 *
 * @version 1.5 - private_copy_dropped_table(): a copy never brings back a table the tree has dropped since
 * @version 1.4 - --files: the last commit plus the files named, and no others
 * @version 1.3 - --copy=HEAD: the last commit alone
 * @version 1.2 - a kept copy follows the tree it is asked for, not the one that first made it
 * @version 1.1 - a suite that asks for a page is answered by the copy's own server (private_web.php)
 * @version 1.0
 */

require_once(__DIR__ . '/worker_databases.php'); // worker_database_settings()
require_once(__DIR__ . '/private_web.php');      // the copy's own web server

/** Set for a run in a copy: the public_html of the real tree. */
const PRIVATE_COPY_ENV = 'JOINERY_TEST_SHARED_ROOT';
/** A copy no run has used for this long is removed. */
const PRIVATE_COPY_TTL_S = 7 * 86400;
/** Proof that a folder is one of these copies; nothing without it is removed. */
const PRIVATE_COPY_LOCK = 'private-copy.lock';
/** Where suites read the agent's source, when set. Set it yourself to test uncommitted agent work. */
const PRIVATE_COPY_AGENT_ENV = 'JOINERY_AGENT_SOURCE';

/** Needs only the real tree's folder can meet: its root-owned helpers, its installed state. */
const PRIVATE_COPY_SITE_NEEDS = array('installed-site', 'parser-jail', 'unseal-daemon', 'host-converger');

/** What a site has beside its committed code that suites only read: built or installed, and ignored by git. */
const PRIVATE_COPY_LINKED = array('vendor', 'static_files', 'content_packs', 'RELEASE_MANIFEST', 'RELEASE_MANIFEST.sig',
	'maintenance_scripts/joinery-install.sql.gz', 'public_html/RELEASE_STATEMENT', 'public_html/CLAUDE.md', 'public_html/GEMINI.md', 'public_html/agent_dist',
	'public_html/plugins/mailbox/provisioning/bin', 'public_html/plugins/mail_apps/provisioning/bin',
	'public_html/theme/default/RELEASE_MANIFEST', 'public_html/theme/default/RELEASE_MANIFEST.sig');

/** What a site has beside its code that a copy has of its own, since runs write there. */
const PRIVATE_COPY_OWN = array('config', 'cache/tests', 'logs', 'uploads/staging', 'storage', 'backups');

/** The real tree's public_html when $root is a private copy, else null. */
function private_copy_shared_root($root) {
	$shared = getenv(PRIVATE_COPY_ENV);
	if (!is_string($shared) || $shared === '' || !is_file($shared . '/tests/run.php')) return null;
	if (realpath($root) !== realpath(dirname(__DIR__, 2)) || realpath($root) === realpath($shared)) return null;
	return $shared;
}

/**
 * Why a copy may not make $table in $database, or '' when it may (DatabaseUpdater asks
 * before it makes one). The site's database is the box's: a table the tree has dropped
 * since this copy was made would come back, and the migration that dropped it does not
 * run twice. Dropped means that the last commit the two share declares it and the tree's
 * last commit does not, so work on a new table is never refused. A database made for
 * tests is the copy's own to change.
 *
 * It goes by the copy itself, never by PRIVATE_COPY_ENV, which only the runner sets.
 */
function private_copy_dropped_table($copy_site_root, $table, $database) {
	if (strpos($database, 'test_') === 0 || preg_match(WORKER_DATABASE_NAME, $database)) return '';
	$no = "The table $table was not made: this is a private copy of the tree ($copy_site_root), and ";
	list($rc, $out) = private_copy_git($copy_site_root, array('config', '--get', 'remote.origin.url'));
	$site = $rc === 0 ? trim((string)end($out)) : '';
	list($rc, $out) = $site === '' ? array(1, array()) : private_copy_git($site, array('rev-parse', 'HEAD'));
	$head = $rc === 0 ? trim((string)end($out)) : '';
	list($rc, $out) = $head === '' ? array(1, array()) : private_copy_git($copy_site_root, array('merge-base', 'HEAD', $head));
	if ($rc !== 0) return $no . 'git cannot say whether the site\'s own tree still has it.';
	$shared = trim((string)end($out));
	if ($shared === $head) return '';
	$declared = array();
	foreach (array($shared, $head) as $commit) {
		list($rc) = private_copy_git($copy_site_root, array('grep', '-qE', 'tablename[[:space:]]*=[[:space:]]*.' . preg_quote($table) . '[^a-z0-9_]', $commit, '--', 'public_html/*_class.php'));
		if ($rc > 1) return $no . 'git cannot read commit ' . substr($commit, 0, 9) . '.';
		$declared[] = $rc === 0;
	}
	return $declared === array(true, false)
		? $no . $site . ' has dropped that table since (its last commit is ' . substr($head, 0, 9) . '). Bring the copy up to that commit first.' : '';
}

/** Where this process and the suites it starts find the agent's source. */
function private_copy_agent_source() {
	return rtrim((string)getenv(PRIVATE_COPY_AGENT_ENV) ?: (string)Globalvars::get_instance()->get_setting('server_manager_agent_source_path') ?: '/home/user1/joinery-agent', '/');
}

/** The tree whose cache/ holds what runs share: the real one, for a copy. */
function private_copy_state_root($root) {
	return private_copy_shared_root($root) ?? $root;
}

/** Must this suite run from the real tree? */
function private_copy_in_place(array $meta) {
	return (bool)array_intersect(PRIVATE_COPY_SITE_NEEDS, $meta['needs'] ?? array());
}

/** Does this suite ask the site for pages? $entry is its coverage map entry. */
function private_copy_asks_web(array $meta, array $entry) {
	return !empty($entry['web']) || in_array('dev-web', $meta['needs'] ?? array(), true);
}

/**
 * Did this suite turn out to ask for a page where none could be given: from a copy with no
 * server, or from a worker's database, which the server is not on? Its request was refused
 * (http.php), so $r says nothing about it, pass or fail, and it runs again.
 */
function private_copy_asked_web(array $r, $shared_root) {
	return $shared_root !== null && !empty($r['web']) && empty($r['in_place']) && empty($r['reused_from'])
		&& (private_web_about() !== null ? !empty($r['worker_database']) : is_file($shared_root . '/' . $r['path']));
}

/**
 * What to do about them ($asked: path => the refused result): [the suites to run again, on the
 * site's database where the copy's server is, else from the real tree; the results of any that is not declared]. Those count as failures:
 * a suite that ran never ends without a result.
 */
function private_copy_run_again(array $asked, array $declared, $root, $shared_root) {
	$again = array();
	foreach ($declared as $d) {
		$rel = harness_rel($d['path'], $root);
		if (!isset($asked[$rel])) continue;
		$again[] = private_web_about() !== null ? array('_web' => true) + $d : array('_in_place' => $shared_root) + $d;
		unset($asked[$rel]);
	}
	$lost = array();
	foreach ($asked as $r) {
		$r['stats']['failed'] = max(1, (int)($r['stats']['failed'] ?? 0));
		$lost[] = array('status' => 'fail', 'note' => 'it asked for a page where the copy has no server for it, and could not be run again') + $r;
	}
	return array($again, $lost);
}

/**
 * Where the copies live. Every folder above a copy has to let other users in: the
 * document sandbox reads the copy's code as a user of its own, which could not
 * enter ~/.cache.
 */
function private_copy_home() {
	$env = getenv('JOINERY_TEST_COPIES');
	if (is_string($env) && $env !== '') return rtrim($env, '/');
	$home = (string)getenv('HOME');
	if ($home === '' && function_exists('posix_getpwuid')) $home = (string)(posix_getpwuid(posix_geteuid())['dir'] ?? '');
	return $home === '' ? null : $home . '/.joinery-tests';
}

/** The first folder on the way to $dir that other users cannot enter, or null. */
function private_copy_closed_at($dir) {
	for ($p = $dir; ; $p = dirname($p)) {
		if (is_dir($p) && !(fileperms($p) & 0001)) $closed = $p;
		if ($p === dirname($p)) return $closed ?? null;
	}
}

/**
 * A folder for this run: [path, open lock]. Each session has its own; a second
 * run of one session at the same time gets the next one. One holding a file named
 * KEEP is somebody's to work in: no run resets it, and none removes it.
 */
function private_copy_claim($home, $name) {
	$name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $name);
	$old = umask(0022);
	if (!is_dir($home)) @mkdir($home, 0755, true);
	// A backup that honours the mark leaves the copies out.
	if (!is_file($home . '/CACHEDIR.TAG')) @file_put_contents($home . '/CACHEDIR.TAG', "Signature: 8a477f597d28d172789f06886806bc55\n");
	umask($old);
	for ($i = 1; $i <= 20; $i++) {
		$dir = $home . '/' . $name . ($i > 1 ? '-' . $i : '');
		if (file_exists($dir . '/KEEP')) continue;
		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return null;
		$fh = @fopen($dir . '/' . PRIVATE_COPY_LOCK, 'c');
		if ($fh && flock($fh, LOCK_EX | LOCK_NB)) {
			touch($dir . '/' . PRIVATE_COPY_LOCK);
			return array($dir, $fh);
		}
	}
	return null;
}

/** Remove the copies no run has used for $ttl seconds. Returns their names. */
function private_copy_prune($home, $ttl = PRIVATE_COPY_TTL_S) {
	$gone = array();
	foreach (glob($home . '/*/' . PRIVATE_COPY_LOCK) ?: array() as $lock) {
		if (time() - (int)@filemtime($lock) < $ttl || file_exists(dirname($lock) . '/KEEP')) continue;
		$fh = @fopen($lock, 'c');
		if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) continue;
		exec('rm -rf -- ' . escapeshellarg(dirname($lock)) . ' 2>/dev/null');
		fclose($fh);
		$gone[] = basename(dirname($lock));
	}
	return $gone;
}

/** Run git in $repo with $input on stdin: [exit code, output lines]. */
function private_copy_git($repo, array $args, $env = '', $input = '') {
	// Nothing a caller exported may point git at another index or object store.
	$clean = 'env -u GIT_INDEX_FILE -u GIT_OBJECT_DIRECTORY -u GIT_COMMON_DIR -u GIT_DIR -u GIT_WORK_TREE ';
	$cmd = $clean . $env . 'git -C ' . escapeshellarg($repo);
	foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
	$in = tempnam(sys_get_temp_dir(), 'joinery-copy-in-');
	file_put_contents($in, $input);
	exec($cmd . ' < ' . escapeshellarg($in) . ' 2>&1', $out, $rc);
	@unlink($in);
	return array($rc, $out);
}

/**
 * The tree to test, as [git tree id, error]: the last commit plus $files as
 * they stand (one that is gone from disk is gone from the tree), or everything
 * as it stands when $files is null. Made in a temporary index, so no index
 * anybody uses is touched.
 */
function private_copy_tree($site_root, ?array $files) {
	if ($files === null) {
		$tree = gate_tree_id($site_root);
		return $tree === null ? array(null, 'git cannot say what the tree holds') : private_copy_code_only($site_root, $tree);
	}
	$tmp = tempnam(sys_get_temp_dir(), 'joinery-copy-index-');
	@unlink($tmp); // git wants a real index there or none
	$env = 'GIT_INDEX_FILE=' . escapeshellarg($tmp) . ' ';
	list($rc, $out) = private_copy_git($site_root, array('read-tree', 'HEAD'), $env);
	if ($rc === 0 && $files) {
		list($rc, $out) = private_copy_git($site_root,
			array('--literal-pathspecs', 'add', '-A', '--pathspec-from-file=-', '--pathspec-file-nul'), $env, implode("\0", $files));
	}
	if ($rc === 0) list($rc, $out) = private_copy_git($site_root, array('write-tree'), $env);
	@unlink($tmp);
	$tree = trim((string)end($out));
	return $rc === 0 && preg_match('/^[0-9a-f]{40,64}$/', $tree) ? private_copy_code_only($site_root, $tree) : array(null, implode("\n", $out));
}

/**
 * $tree without what a site has beside its code, as [tree id, error]. A clone
 * made for testing has links there, to the real site's config or vendor, and a
 * link is not ignored where the folder is (.gitignore says /config/). In the
 * copy such a link would lead what the run writes to the real site. What the
 * last commit holds stays.
 */
function private_copy_code_only($site_root, $tree) {
	$beside = array_merge(array_map(function ($d) { return strtok($d, '/'); }, PRIVATE_COPY_OWN), PRIVATE_COPY_LINKED);
	$in = function ($of) use ($site_root, $beside) {
		list($rc, $out) = private_copy_git($site_root, array_merge(array('ls-tree', '--name-only', '--full-tree', $of, '--'), $beside));
		return $rc === 0 ? $out : null;
	};
	$has = $in($tree);
	$committed = $in('HEAD');
	if ($has === null || $committed === null) return array(null, 'git cannot say what the tree holds beside the code');
	$drop = array_values(array_diff($has, $committed));
	if (!$drop) return array($tree, '');
	$tmp = tempnam(sys_get_temp_dir(), 'joinery-copy-index-');
	@unlink($tmp);
	$env = 'GIT_INDEX_FILE=' . escapeshellarg($tmp) . ' ';
	foreach (array(array('read-tree', $tree), array_merge(array('rm', '-r', '-f', '-q', '--cached', '--'), $drop), array('write-tree')) as $step) {
		list($rc, $out) = private_copy_git($site_root, $step, $env);
		if ($rc !== 0) break;
	}
	@unlink($tmp);
	$tree = trim((string)end($out));
	return $rc === 0 && preg_match('/^[0-9a-f]{40,64}$/', $tree) ? array($tree, '') : array(null, implode("\n", $out));
}

/**
 * Make $dir hold exactly $tree on top of the real repository's HEAD, reusing what
 * is there. Returns [the copy's site root, error]. The folder is named as the
 * real site's is: suites and scripts read the site's name from it.
 */
function private_copy_build($site_root, $tree, $dir) {
	$copy = $dir . '/' . basename($site_root);
	$old = umask(0022);
	try {
		list($rc, $out) = private_copy_git($site_root, array('rev-parse', 'HEAD'));
		$head = trim((string)end($out));
		if ($rc !== 0) return array(null, 'no commit to start from');
		if (!is_dir($copy . '/.git')) {
			list($rc, $out) = private_copy_git($site_root, array('clone', '--quiet', '--shared', '--no-checkout', $site_root, $copy));
			if ($rc !== 0) return array(null, implode("\n", $out));
		} else {
			$err = private_copy_follow($site_root, $copy);
			if ($err !== '') return array(null, $err);
		}
		// What the site has beside its code. None of it is the copy's to report as changed.
		file_put_contents($copy . '/.git/info/exclude', "/config\n/" . implode("\n/", PRIVATE_COPY_LINKED) . "\n");
		// The runner carries the mark of a test run, and an earlier run left the
		// guard hooks here (repo_guard.php), which refuse a marked process moving
		// HEAD. They protect the real repository from suites; this is the runner, in the
		// copy's own repository, named outright so that git can take no other.
		$own = '-u ' . REPO_GUARD_ENV . ' GIT_DIR=' . escapeshellarg($copy . '/.git') . ' GIT_WORK_TREE=' . escapeshellarg($copy) . ' ';
		foreach (array(
			array('update-ref', '--no-deref', 'HEAD', $head),
			array('read-tree', '--reset', '-u', $tree),
			array('clean', '-ffdq'),          // what an earlier run left; ignored files (compiled code) stay
			array('read-tree', $head),        // the files under test then show as uncommitted
			array('update-index', '-q', '--refresh'),
		) as $step) {
			list($rc, $out) = private_copy_git($copy, $step, $own);
			// update-index says 1 when files differ from HEAD, which is the point.
			if ($rc !== 0 && $step[0] !== 'update-index') return array(null, 'git ' . $step[0] . ': ' . implode("\n", $out));
		}
		$err = private_copy_surroundings($site_root, $copy);
		if ($err !== '') return array(null, $err);
	} finally {
		umask($old);
	}
	$now = gate_tree_id($copy);
	return $now === $tree ? array($copy, '') : array(null, "the copy holds tree $now, not $tree");
}

/**
 * A kept copy reads the commits and files of the repository it was cloned from out
 * of that one's store (--shared). A session may since work in another tree of the
 * site: the store is then the wrong one, short of what was committed here since, or
 * gone with its tree. Point the copy at $site_root's. Returns '', or what went wrong.
 */
function private_copy_follow($site_root, $copy) {
	list($rc, $out) = private_copy_git($site_root, array('rev-parse', '--path-format=absolute', '--git-path', 'objects'));
	$store = trim((string)end($out));
	if ($rc !== 0 || !is_dir($store)) return "git cannot say where $site_root keeps its commits: " . implode("\n", $out);
	$file = $copy . '/.git/objects/info/alternates';
	if (is_file($file) && trim((string)file_get_contents($file)) === $store) return '';
	if (!is_dir(dirname($file))) mkdir(dirname($file), 0755, true);
	if (file_put_contents($file, $store . "\n") === false) return "$file cannot be written";
	list($rc, $out) = private_copy_git($copy, array('config', 'remote.origin.url', $site_root),
		'-u ' . REPO_GUARD_ENV . ' GIT_DIR=' . escapeshellarg($copy . '/.git') . ' ');
	return $rc === 0 ? '' : 'git config: ' . implode("\n", $out);
}

/**
 * The folders a site has beside its code: its own where runs write, the real ones
 * where they only read. Uploaded files stay the site's (its upload_dir setting):
 * the rows that name them are in the database both share. Returns '', or why
 * nothing was written.
 */
function private_copy_surroundings($site_root, $copy) {
	foreach (PRIVATE_COPY_OWN as $d) {
		// A link on the way leads out of the copy, so it goes, and what it leads to stays.
		$at = $copy;
		foreach (explode('/', $d) as $part) {
			$at .= '/' . $part;
			if (is_link($at)) unlink($at);
		}
		if (!is_dir($at)) mkdir($at, 0755, true);
		clearstatcache(true);
		if (realpath($at) !== realpath($copy) . '/' . $d) return "$at is not a folder of the copy's own";
	}
	// Which runs are alive (harness.php): both use the site's database, and a run
	// clears what dead ones left there, so each has to see the other's.
	$live = '/cache/tests/live';
	if (!is_dir($site_root . $live)) @mkdir($site_root . $live, 0777, true);
	if (is_dir($copy . $live) && !is_link($copy . $live)) {
		array_map('unlink', glob($copy . $live . '/*') ?: array());
		rmdir($copy . $live);
	}
	$link = function ($from, $to) {
		if (is_link($to) && readlink($to) === $from) return;
		if (is_link($to)) unlink($to);
		if (!file_exists($to) && file_exists($from)) symlink($from, $to);
	};
	$link($site_root . $live, $copy . $live);
	foreach (PRIVATE_COPY_LINKED as $d) $link($site_root . '/' . $d, $copy . '/' . $d);
	foreach (scandir($site_root . '/config') ?: array() as $f) {
		if ($f[0] !== '.' && $f !== 'Globalvars_site.php') $link($site_root . '/config/' . $f, $copy . '/config/' . $f);
	}
	// The site's own settings, read from where they are: only the folder differs.
	// Shell scripts read this file as text, so what it says is also written out,
	// all but the key to the site's sealed values. That includes this box's
	// database password, so nobody else may read the file.
	$real = $site_root . '/config/Globalvars_site.php';
	$settings = (function ($file) { $this->settings = array(); require $file; return $this->settings; })->call(new class { public $settings; }, $real);
	// Nor what a worker database changes (worker_databases.php), so a script that asks gets no answer, not the site's.
	unset($settings['secret_box_key'], $settings['dbname'], $settings['upload_dir']);
	$settings['siteDir'] = $copy . '/public_html';
	$settings['baseDir'] = dirname($copy) . '/'; // with site_template it names the site's folder, and its git
	$text = "<?php\nrequire " . var_export($real, true) . ";\n";
	foreach ($settings as $name => $value) {
		if (is_scalar($value)) $text .= '$this->settings[' . var_export((string)$name, true) . '] = ' . var_export($value, true) . ";\n";
	}
	$text .= "if (getenv('" . PRIVATE_COPY_AGENT_ENV . "')) \$this->settings['server_manager_agent_source_path'] = getenv('" . PRIVATE_COPY_AGENT_ENV . "');\n";
	$file = $copy . '/config/Globalvars_site.php';
	if (is_link($file)) unlink($file);
	if (!file_exists($file)) touch($file);
	chmod($copy . '/config', 0750);
	chmod($file, 0600);
	file_put_contents($file, $text . worker_database_settings());
	return '';
}

/**
 * The agent's source, in $dir: $tree, or its last commit when that is null. It is a
 * repository of its own that sessions edit too, and suites hold the site's code against
 * it, so a copy takes both the same way: an edit made in both is in both or in neither.
 * Returns the folder, or '' when $source is not a repository.
 */
function private_copy_agent($source, $dir, $tree = null) {
	if (!is_dir($source . '/.git')) return '';
	$copy = $dir . '/joinery-agent';
	list($rc, $out) = private_copy_git($source, array('rev-parse', 'HEAD'));
	if ($rc !== 0) return '';
	$head = trim((string)end($out));
	if (!is_dir($copy . '/.git') && private_copy_git($source, array('clone', '--quiet', '--shared', '--no-checkout', $source, $copy))[0] !== 0) return '';
	// Named outright: with a broken .git here, git would look for one further up.
	$here = array('--git-dir=' . $copy . '/.git', '--work-tree=' . $copy);
	foreach (array(array('update-ref', '--no-deref', 'HEAD', $head), array('read-tree', '--reset', '-u', $tree ?? $head), array('clean', '-ffdq'), array('read-tree', $head)) as $step) {
		if (private_copy_git($copy, array_merge($here, $step))[0] !== 0) return '';
	}
	return $copy;
}

/**
 * The files --mine tests: [paths, lines to print, error]. $named are the paths
 * given with --mine=. The rest is what `work --mine` says of this session, from the
 * log of who changed what: its own files, and any it cannot tell are not its
 * own, because leaving out a file the session did change would pass a test that
 * never saw the change.
 *
 * With $only_named ($option is then --files) the names are the whole list, as for the
 * files of one commit, and what the log calls this session's beside them is printed.
 */
function private_copy_mine($site_root, array $named, ?array $log, $only_named = false) {
	$files = array(); $say = array();
	$option = $only_named ? '--files' : '--mine';
	foreach ($named as $p) {
		$p = strpos($p, $site_root . '/') === 0 ? substr($p, strlen($site_root) + 1) : $p;
		// By git's own names, as the log has them: a folder is the changed files in it, and ./x is x.
		$dirty = array();
		foreach (array_unique(array($p, 'public_html/' . $p)) as $try) {
			list($rc, $out) = private_copy_git($site_root, array('--no-optional-locks', '--literal-pathspecs', 'status', '--porcelain', '-z', '--no-renames', '--untracked-files=all', '--', $try));
			foreach ($rc === 0 ? explode("\0", implode("\n", $out)) : array() as $entry) {
				if (preg_match('/^[ MTADRCU?]{2} (.+)\z/ms', $entry, $m)) $dirty[$m[1]] = true;
			}
			if ($dirty) break;
		}
		if (!$dirty) return array(null, array(), "$option: '$p' has no uncommitted change.");
		$files += $dirty;
	}
	if ($only_named) {
		if (!$files) return array(null, array(), '--files tests the files it names, and it names none: --files=PATH,PATH');
		if ($log === null) $say[] = '`work --mine` gave no answer, so this run cannot say which other files are yours.';
		$log = $log ?? array();
		$shared = array_intersect_key(($log['shared'] ?? array()) + ($log['unclear'] ?? array()) + ($log['outranked'] ?? array()), $files);
		$beside = array_diff(array_merge($log['mine'] ?? array(), array_keys($log['unclear'] ?? array())), array_keys($files));
		if ($beside) {
			$say[] = 'Not named, so not tested, though yours or perhaps yours by the log (' . count($beside) . '):';
			foreach ($beside as $p) $say[] = '  ' . $p . (isset($log['unclear'][$p]) ? '  (or ' . implode(', ', $log['unclear'][$p]) . ')' : '');
		}
		$log = array('shared' => $shared);
	} elseif ($log === null) {
		if (!$files) return array(null, array(), '--mine cannot tell which files are yours: `work --mine` gave no answer. Name them: --mine=PATH,PATH');
		return array(array_keys($files), array('`work --mine` gave no answer, so only the files you named are tested.'), '');
	}
	foreach (array_merge($log['mine'] ?? array(), array_keys($log['unclear'] ?? array())) as $p) $files[$p] = true;
	if (!empty($log['shared'])) {
		$say[] = 'Also edited by another session, whose edits are in the copy too, since a file is taken whole:';
		foreach ($log['shared'] as $p => $who) $say[] = '  ' . $p . '  (' . implode(', ', $who) . ')';
	}
	if (!empty($log['unclear'])) {
		$say[] = 'Yours or another session\'s, the log cannot tell, so taken as yours (' . count($log['unclear']) . '):';
		foreach ($log['unclear'] as $p => $who) $say[] = '  ' . $p . '  (or ' . implode(', ', $who) . ')';
	}
	$outranked = array_diff_key($log['outranked'] ?? array(), $files);
	if ($outranked) {
		$say[] = 'LEFT OUT, ' . count($outranked) . ' changed while a command of yours ran, but another session is the likelier author (add one with --mine=PATH, or test the whole tree with --copy):';
		foreach ($outranked as $p => $who) $say[] = '  ' . $p . '  (' . implode(', ', $who) . ')';
	}
	$left = array_diff($log['unowned'] ?? array(), array_keys($files));
	if ($left) {
		$say[] = 'Left out, nobody logged changing them (add one with --mine=PATH):';
		foreach ($left as $p) $say[] = '  ' . $p;
	}
	return array(array_keys($files), $say, '');
}

/** What `work --mine --json` says of this session, or null without it. */
function private_copy_ask_work() {
	exec('command -v work >/dev/null 2>&1 && work --mine --json 2>/dev/null', $out, $rc);
	$log = $rc === 0 ? json_decode(implode('', $out), true) : null;
	return is_array($log) && isset($log['mine']) ? $log : null;
}

/**
 * Make the copy and become the runner in it. Returns only on failure, with an
 * exit code. $args are this runner's own, without --mine, --files and --copy.
 */
function private_copy_run($root, $mode, array $named, array $args, $debug_on, $quiet) {
	$fail = function ($why) { fwrite(STDERR, $why . "\n"); return 2; };
	$site_root = dirname($root);
	if (private_copy_shared_root($root) !== null) return $fail("--$mode: this already is a private copy.");
	if (!$debug_on || !is_dir($site_root . '/.git')) return $fail("--$mode needs a development box: a git repository, and the debug setting on.");
	if (!function_exists('pcntl_exec')) return $fail("--$mode needs PHP's pcntl extension.");
	$say = function ($line) use ($quiet) { if (!$quiet) echo $line . "\n"; };

	$files = $mode === 'copy=HEAD' ? array() : null;
	if ($mode === 'mine' || $mode === 'files') {
		list($files, $lines, $err) = private_copy_mine($site_root, $named, private_copy_ask_work(), $mode === 'files');
		if ($err !== '') return $fail($err);
		foreach ($lines as $l) $say($l);
		$args[] = '--changed';
	}
	list($tree, $err) = private_copy_tree($site_root, $files);
	if ($tree === null) return $fail("--$mode: $err");
	// The agent as it stands is taken at the same moment, so an edit saved in
	// both repositories is in both copies or in neither.
	$agent = $agent_tree = null;
	if ((string)getenv(PRIVATE_COPY_AGENT_ENV) === '') {
		$agent = private_copy_agent_source();
		if ($files === null && is_dir($agent)) $agent_tree = gate_tree_id($agent);
	}
	$home = private_copy_home();
	if ($home === null) return $fail("--$mode: no home folder to keep the copy in.");
	private_copy_prune($home);
	$who = gate_session_identity();
	$claim = private_copy_claim($home, $who['session_name'] ?? ($who['session_id'] !== null ? substr($who['session_id'], 0, 8) : 'terminal'));
	if ($claim === null) return $fail("--$mode: no room for a copy under $home.");
	$closed = private_copy_closed_at($claim[0]);
	if ($closed !== null) $say("Other users cannot enter $closed, so suites that use the document sandbox will fail in this copy.");
	$t0 = microtime(true);
	list($copy, $err) = private_copy_build($site_root, $tree, $claim[0]);
	if ($copy === null) return $fail("--$mode: could not make the copy in {$claim[0]}: $err");
	// The copy's own runner takes over, so it has to be one that knows what a
	// copy shares. Without that it would select from an empty map.
	if (!is_file($copy . '/public_html/tests/lib/private_copy.php')) {
		return $fail("--$mode: the last commit's runner cannot run in a private copy. Use --changed until tests/lib/private_copy.php is committed.");
	}
	$say(($files === null ? 'Testing a copy of the whole tree as it stands' : ($mode === 'copy=HEAD' ? 'Testing the last commit' : 'Testing the last commit plus ' . count($files) . ' file' . (count($files) === 1 ? '' : 's') . ($mode === 'files' ? ' you named' : ' of yours')))
		. sprintf(', in %s (ready in %.1f s)', $copy, microtime(true) - $t0));

	// The same process goes on as the copy's runner, so a signal reaches it and
	// the open lock keeps the folder its own until the run ends.
	$env = getenv();
	$env['JOINERY_GATE_DIR'] = gate_dir($root, $debug_on);
	$env[PRIVATE_COPY_ENV] = $root;
	$env[WORKER_DATABASE_ENV] = (string)Globalvars::get_instance()->get_setting('dbname');
	if ($agent !== null) {
		$agent_copy = $files === null && $agent_tree === null ? '' : private_copy_agent($agent, $claim[0], $agent_tree);
		if ($agent_copy !== '') {
			$env[PRIVATE_COPY_AGENT_ENV] = $agent_copy;
			if ($agent_tree === null && private_copy_git($agent, array('--no-optional-locks', 'status', '--porcelain'))[1]) $say("The agent is taken at its last commit. To test its uncommitted files, set " . PRIVATE_COPY_AGENT_ENV . "=$agent.");
		} elseif (is_dir($agent)) {
			$say("The agent could not be copied, so suites read $agent itself, and an edit made there during the run is in it.");
		}
	}
	chdir($copy . '/public_html');
	@ob_end_flush();
	flush();
	pcntl_exec(PHP_BINARY, array_merge(array($copy . '/public_html/tests/run.php'), $args), $env);
	return $fail("--$mode: could not start the copy's runner: " . pcntl_strerror(pcntl_get_last_error()));
}
