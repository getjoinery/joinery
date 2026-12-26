<?php
/**
 * A web server of a private copy's own.
 *
 * A suite that asks the site for a page is answered by the site's Apache, which
 * runs the real tree: every session's unfinished edits, and code the runner
 * cannot see. So such a suite tested the wrong tree, ran by itself, and its pass
 * could never be used again. A run in a private copy (private_copy.php) starts this
 * server instead: the machine's own Apache and PHP-FPM, as this user, on a loopback
 * port, with the copy as the site and the installer's virtual host as the routing.
 *
 * tests/lib/http.php sends a suite's requests here by the address alone
 * (CURLOPT_CONNECT_TO), so the URL, the host name and https stay the site's own and a
 * suite cannot tell. The server uses one database, the one it was started with; a
 * suite on another is refused and runs again on that one (private_copy_asked_web()).
 *
 * Every request leaves a note of what it ran: the files it loaded, the functions
 * it ran, and the file its address names. private_web_reach() hands a suite's notes to
 * its result, which is then as complete as that of a suite that asks no page. The
 * client writes down each request it makes, so one that never ended (killed, out of
 * memory in its shutdown), or that never reached PHP, is missed, and the result is then
 * not lent. The server's own make-up (PRIVATE_WEB_PARTS) is part of every such reach.
 *
 * One thing still reaches the real site: core's own request to itself for a sandboxed
 * plugin (SandboxRelay::loopback()), which goes to this machine's port 443 whoever asks.
 * The suites about it say `needs: [installed-site]`; a result that shows it is never lent.
 *
 * It ends with the run: a keeper process waits for the runner to go, however it
 * goes, and stops both servers.
 *
 * @version 1.0
 */

/** Set for a run with a server of its own: the server's folder. */
const PRIVATE_WEB_ENV = 'JOINERY_TEST_WEB';
/** The suite a request belongs to: its result path, in the environment and on the request. */
const PRIVATE_WEB_SUITE_ENV = 'JOINERY_TEST_WEB_SUITE';
const PRIVATE_WEB_SUITE_HEADER = 'X-Joinery-Test-Suite';
/** Answered by this server alone, so a port taken by something else is noticed. */
const PRIVATE_WEB_MARK_HEADER = 'X-Joinery-Private-Web';

/** Core's request to this machine's own site, which no server of a copy receives: [the function, its file]. */
const PRIVATE_WEB_TO_REAL_SITE = array('SandboxRelay::loopback', 'public_html/includes/SandboxRelay.php');

/** What every answer hangs on beside the site's code: the routing, how the server is made, and what is noted of a request. */
const PRIVATE_WEB_PARTS = array('maintenance_scripts/install_tools/default_virtualhost.conf',
	'public_html/tests/lib/private_web.php', 'public_html/tests/lib/private_web_note.php');

/** What the server says of itself, or null without one: address, cert, database. */
function private_web_about($dir = null) {
	static $read = array();
	$dir = $dir ?? (string)getenv(PRIVATE_WEB_ENV);
	if ($dir === '') return null;
	if (!isset($read[$dir])) $read[$dir] = json_decode((string)@file_get_contents($dir . '/about.json'), true) ?: null;
	return $read[$dir];
}

/** Why this process may not ask the site for a page, or ''. Only a process of a private copy is ever refused. */
function private_web_refusal() {
	if ((string)getenv(PRIVATE_COPY_ENV) === '') return '';
	$about = private_web_about();
	if ($about === null) return "This is a private copy, and the site's web server answers from the real tree: run this suite there.";
	if ($about['database'] !== (string)getenv(WORKER_DATABASE_ENV)) return "This copy's web server is on another database than this suite: run the suite on the site's.";
	return '';
}

/** The site's host name, which the copy's server answers to. */
function private_web_host() {
	return rtrim(preg_replace('#^https?://#', '', (string)Globalvars::get_instance()->get_setting('webDir')), '/');
}

/** Point a request that was going to this site at the copy's server, and write down that it was made. Returns the headers to add. */
function private_web_aim($ch, $host) {
	$about = private_web_about();
	if ($about === null) return array();
	$suite = private_web_note_name(getenv(PRIVATE_WEB_SUITE_ENV));
	$id = bin2hex(random_bytes(8));
	if ($suite !== '') {
		$own = getenv(PRIVATE_WEB_ENV) . '/notes/' . $suite;
		if (!is_dir($own)) @mkdir($own, 0700, true);
		touch("$own/$id.asked");
	}
	curl_setopt($ch, CURLOPT_CONNECT_TO, array("$host:443:" . $about['https'], "$host:80:" . $about['http']));
	curl_setopt($ch, CURLOPT_CAINFO, $about['cert']);
	return array(PRIVATE_WEB_SUITE_HEADER . ": $suite/$id");
}

/**
 * Where the server of the copy at $copy keeps its files. A suite may start a run of its own
 * in the copy it is in (gate_lock_test.php): that one's server gets a folder inside, since
 * starting in the first would stop the server the outer run is using.
 */
function private_web_dir($copy) {
	$dir = dirname($copy) . '/web';
	$runner = (int)@file_get_contents($dir . '/runner.pid');
	return $runner > 1 && $runner !== getmypid() && private_web_keeper($dir) && is_dir("/proc/$runner") ? $dir . '/run-' . getmypid() . '/web' : $dir;
}

/**
 * Start the server for the copy at $copy, keeping its files in $dir, on $database.
 * Returns '' and leaves PRIVATE_WEB_ENV set, or says why there is none; the suites that
 * ask for a page then run from the real tree.
 */
function private_web_start($copy, $dir, $database, $host) {
	putenv(PRIVATE_WEB_ENV); // of a run around this one: with no server here, nothing may ask that one
	foreach (array('/usr/sbin/apache2', private_web_fpm(), '/usr/bin/openssl') as $bin) {
		if ($bin === '' || !is_executable($bin)) return 'Apache, PHP-FPM or openssl is not installed here';
	}
	if (function_exists('posix_geteuid') && posix_geteuid() === 0) return 'the run is root\'s';
	private_web_clear($dir);
	if (!@mkdir($dir . '/notes', 0700, true) && !is_dir($dir . '/notes')) return "$dir could not be made";
	chmod($dir, 0700);
	$tls = $dir . '/tls/' . $host;
	mkdir($tls, 0700, true);
	exec('/usr/bin/openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 8 -subj ' . escapeshellarg('/CN=' . $host)
		. ' -addext ' . escapeshellarg('subjectAltName=DNS:' . $host) . ' -keyout ' . escapeshellarg($tls . '/privkey.pem') . ' -out ' . escapeshellarg($tls . '/fullchain.pem') . ' 2>&1', $out, $rc);
	if ($rc !== 0) return 'its certificate could not be made: ' . end($out);
	// The template's second site, which nothing here asks for, still needs its folders.
	mkdir($dir . '/test_site/logs', 0700, true);
	mkdir($dir . '/test_site/public_html');
	touch($copy . '/logs/error.log'); // the runner marks where it ends
	$mark = bin2hex(random_bytes(8));
	for ($try = 1; $try <= 3; $try++) { // another program may take a port between the choosing and the start
		@unlink($dir . '/keeper.pid');
		list($http, $https) = private_web_ports();
		file_put_contents($dir . '/fpm.conf', private_web_fpm_conf($copy, $dir, $database));
		file_put_contents($dir . '/apache.conf', private_web_apache_conf($copy, $dir, $host, $http, $https, $mark));
		file_put_contents($dir . '/note.php', '<?php (require ' . var_export($copy . '/public_html/tests/lib/private_web_note.php', true) . ")(__DIR__);\n");
		private_web_keep($dir);
		$why = private_web_answers($dir, $host, $https, $mark);
		if ($why === '') {
			file_put_contents($dir . '/about.json', json_encode(array('http' => "127.0.0.1:$http", 'https' => "127.0.0.1:$https",
				'cert' => $tls . '/fullchain.pem', 'database' => $database)));
			exec('rm -rf -- ' . escapeshellarg($dir . '/notes/unnamed')); // this process's own asking
			putenv(PRIVATE_WEB_ENV . '=' . $dir);
			return '';
		}
		private_web_stop($dir);
		if (stripos($why, 'address already in use') === false) break;
	}
	return $why;
}

/** The PHP-FPM of the PHP that runs the suites, or ''. */
function private_web_fpm() {
	$bin = '/usr/sbin/php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
	return is_file($bin) ? $bin : '';
}

/** Two free loopback ports. */
function private_web_ports() {
	$held = array();
	$ports = array();
	for ($i = 0; $i < 2; $i++) {
		$held[$i] = stream_socket_server('tcp://127.0.0.1:0');
		$ports[] = (int)substr(strrchr(stream_socket_get_name($held[$i], false), ':'), 1);
	}
	array_map('fclose', $held);
	return $ports;
}

function private_web_fpm_conf($copy, $dir, $database) {
	return "[global]\nerror_log = $dir/fpm.log\ndaemonize = no\n[copy]\nlisten = $dir/fpm.sock\npm = ondemand\npm.max_children = 12\npm.process_idle_timeout = 30s\n"
		. "clear_env = no\nenv[" . WORKER_DATABASE_ENV . "] = $database\n"
		. "php_admin_value[auto_prepend_file] = $dir/note.php\nphp_admin_value[error_log] = $copy/logs/error.log\nphp_admin_flag[log_errors] = on\n";
}

/** The installer's virtual host with this copy, these ports and this certificate in it. */
function private_web_apache_conf($copy, $dir, $host, $http, $https, $mark) {
	$site = file_get_contents($copy . '/maintenance_scripts/install_tools/default_virtualhost.conf');
	$site = strtr($site, array('/var/www/html/{{SITE_NAME}}/' => $copy . '/', '/var/www/html/{{SITE_NAME}}_test/' => $dir . '/test_site/',
		'{{DOMAIN_NAME}}' => $host, '{{SITE_NAME}}' => 'copy',
		// The logs' writer becomes the web user, which only root can; here it stays who runs the test.
		'/usr/bin/setpriv --reuid=www-data --regid=www-data --init-groups ' => '',
		// Plain http is redirected where the site has a real certificate, as the site does it.
		'/etc/ssl/joinery/' => $dir . '/tls/', '/etc/letsencrypt/live/' => $dir . (is_dir('/etc/letsencrypt/live/' . $host) ? '/tls/' : '/none/'), '*:80>' => "127.0.0.1:$http>", '*:443>' => "127.0.0.1:$https>"));
	$mods = '';
	foreach (array('mpm_event', 'authz_core', 'authz_host', 'alias', 'dir', 'env', 'filter', 'headers', 'mime', 'proxy', 'proxy_fcgi', 'rewrite',
		'setenvif', 'socache_shmcb', 'ssl', 'deflate', 'reqtimeout') as $m) {
		$so = "/usr/lib/apache2/modules/mod_$m.so";
		if (is_file($so)) $mods .= "LoadModule {$m}_module $so\n";
	}
	return "ServerRoot $dir\nPidFile $dir/apache.pid\nMutex file:$dir default\n{$mods}Listen 127.0.0.1:$http\nListen 127.0.0.1:$https\n"
		. "TypesConfig /etc/mime.types\nErrorLog $dir/apache.log\nServerName $host\n<Directory />\n\tRequire all denied\n</Directory>\n"
		. "Header always set " . PRIVATE_WEB_MARK_HEADER . " $mark\n"
		// As Ubuntu's php-fpm.conf does for the site.
		. "SetEnvIfNoCase ^Authorization$ \"(.+)\" HTTP_AUTHORIZATION=$1\n<FilesMatch \"\\.php$\">\n\tSetHandler \"proxy:unix:$dir/fpm.sock|fcgi://copy\"\n</FilesMatch>\n" . $site;
}

/**
 * Start both servers under a keeper that stops them when this process is gone, even
 * killed. Nothing of this process's is left open in them: a pipe or a lock
 * they held would outlive the run.
 */
function private_web_keep($dir) {
	$q = 'escapeshellarg';
	file_put_contents($dir . '/runner.pid', (string)getmypid());
	$trace = extension_loaded('xhprof') ? ' -d extension=xhprof' : '';
	$keeper = 'for fd in $(seq 3 31); do eval "exec $fd>&-"; done; '
		. $q(private_web_fpm()) . $trace . ' -F -y ' . $q($dir . '/fpm.conf') . ' & fpm=$!; '
		. '/usr/sbin/apache2 -f ' . $q($dir . '/apache.conf') . ' -DFOREGROUND & web=$!; '
		. 'trap "kill $web $fpm 2>/dev/null; wait; exit" TERM; echo $$ > ' . $q($dir . '/keeper.pid') . '; '
		. 'while kill -0 ' . (int)getmypid() . ' 2>/dev/null && kill -0 $web 2>/dev/null && kill -0 $fpm 2>/dev/null; do sleep 0.5 & wait $!; done; kill $web $fpm 2>/dev/null; wait';
	exec('setsid bash -c ' . $q($keeper) . ' ' . $q('keeper of ' . $dir) . ' </dev/null >' . $q($dir . '/keeper.log') . ' 2>&1 &');
}

/** Wait until the server answers as this one. Returns '' or why it does not. */
function private_web_answers($dir, $host, $https, $mark) {
	$until = microtime(true) + 10;
	do {
		$ch = curl_init("https://$host/robots.txt");
		$seen = '';
		curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECT_TO => array("$host:443:127.0.0.1:$https"),
			CURLOPT_CAINFO => $dir . '/tls/' . $host . '/fullchain.pem', CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$seen) { $seen .= $line; return strlen($line); }));
		curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		if ($code > 0 && $code < 500 && stripos($seen, PRIVATE_WEB_MARK_HEADER . ': ' . $mark) !== false) return '';
		usleep(50000);
		// The keeper goes when either server does.
		$kept = is_file($dir . '/keeper.pid') ? is_dir('/proc/' . (int)file_get_contents($dir . '/keeper.pid')) : true;
	} while ($kept && microtime(true) < $until);
	$said = trim((string)@file_get_contents($dir . '/keeper.log') . "\n" . (string)@file_get_contents($dir . '/apache.log'));
	return 'it did not answer (' . ($code ?: curl_error($ch)) . '): ' . substr($said, -300);
}

/** Did this reach include a request to the real site? $functions is null where no trace ran. */
function private_web_left(array $files, ?array $functions) {
	list($fn, $file) = PRIVATE_WEB_TO_REAL_SITE;
	return $functions !== null ? in_array($fn, $functions, true) : in_array($file, $files, true);
}

/** The pid of the keeper of the server in $dir, or 0. A pid on record that another program has by now is not one. */
function private_web_keeper($dir) {
	$pid = (int)@file_get_contents($dir . '/keeper.pid');
	return $pid > 1 && strpos((string)@file_get_contents("/proc/$pid/cmdline"), 'keeper of ' . $dir . "\0") !== false ? $pid : 0;
}

/** Stop the server kept in $dir and wait for it to be gone. */
function private_web_stop($dir) {
	$pid = private_web_keeper($dir);
	if ($pid === 0) return;
	posix_kill($pid, SIGTERM);
	for ($i = 0; $i < 200 && private_web_keeper($dir) === $pid; $i++) usleep(50000);
}

/** Stop what an earlier run left in $dir, and empty it. */
function private_web_clear($dir) {
	private_web_stop($dir);
	if (basename($dir) === 'web' && is_dir($dir) && !is_link($dir)) exec('rm -rf -- ' . escapeshellarg($dir));
}

/** The name a suite's notes are kept under. */
function private_web_note_name($suite) {
	return preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$suite);
}

/**
 * What the requests of the suite at $rel ran since $since: ['files' => repo paths, 'functions' =>
 * keys or null, 'complete' => bool], and its notes are used up. A request with no suite's name
 * came from a program some suite started: it counts for every suite that was running then.
 */
function private_web_reach($rel, $since) {
	$dir = (string)getenv(PRIVATE_WEB_ENV);
	$out = array('files' => array(), 'functions' => array(), 'complete' => $dir !== '');
	if ($dir === '') return $out;
	$own = $dir . '/notes/' . private_web_note_name($rel);
	$until = microtime(true) + 3;
	do { // the answer may be read before the request that gave it has written its note
		clearstatcache();
		// A note is named for the request it is of; one that was followed to another page leaves several.
		$asked = array_filter(glob($own . '/*.asked') ?: array(), function ($f) { return !glob(substr($f, 0, -6) . '-*.began'); });
		$began = array_merge(glob($own . '/*.began') ?: array(), array_filter(glob($dir . '/notes/unnamed/*.began') ?: array(),
			function ($f) use ($since) { return filemtime($f) >= (int)$since; }));
		$open = array_filter($began, function ($f) { return !is_file(substr($f, 0, -6) . '.json'); });
	} while (($open || $asked) && microtime(true) < $until && usleep(50000) === null);
	if ($open || $asked || !$began) $out['complete'] = false;
	foreach (array_diff($began, $open) as $f) {
		$note = json_decode((string)@file_get_contents(substr($f, 0, -6) . '.json'), true);
		if (!is_array($note)) { $out['complete'] = false; continue; }
		foreach ($note['files'] as $file) $out['files'][$file] = true;
		if (!is_array($note['functions'])) $out['functions'] = null;
		elseif ($out['functions'] !== null) foreach ($note['functions'] as $fn) $out['functions'][$fn] = true;
	}
	exec('rm -rf -- ' . escapeshellarg($own));
	$out['files'] = array_values(array_unique(array_merge(array_keys($out['files']), PRIVATE_WEB_PARTS)));
	// Only the runner runs the functions of this file, and each of them shapes the answers.
	if ($out['functions'] !== null) $out['functions'] = array_values(array_unique(array_merge(array_keys($out['functions']), preg_grep('/^private_web_/', get_defined_functions()['user']))));
	return $out;
}
