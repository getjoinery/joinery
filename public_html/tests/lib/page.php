<?php
/**
 * Ask for one page file in a process of its own.
 *
 * Requires tests/lib/harness.php. For a page that ends its request after a save
 * (redirect, then exit), and for a check on what a request does when nothing
 * earlier in the process has loaded a class: either would end or spoil the
 * test's own process. A test that only draws a page can include it itself.
 *
 * @version 1.2 - harness_child_php(): a child uses the compile cache its suite was started with
 * @version 1.1 - the child checks a signed-in person's saves, and has the suite's database, mail settings and root queue
 * @version 1.0
 */

/**
 * The start of a command line that runs PHP in a process of its own. The runner
 * starts a suite with a compile cache (opcache_flags() in launch.php), and what
 * the suite starts this way uses the same one, or it would compile the platform
 * from source each time: a third of what a page takes. A suite started without
 * a cache starts its children without one.
 */
function harness_child_php(): string {
	$cmd = escapeshellarg(PHP_BINARY);
	if (!ini_get('opcache.enable_cli') || (string)ini_get('opcache.file_cache') === '') return $cmd;
	foreach (array('enable_cli', 'file_cache', 'file_cache_only', 'validate_timestamps', 'revalidate_freq', 'blacklist_filename') as $name) {
		$cmd .= ' -d ' . escapeshellarg('opcache.' . $name . '=' . ini_get('opcache.' . $name));
	}
	return $cmd;
}

/**
 * Open the page file $path (relative to public_html) as a browser would.
 *
 * $request keys, all optional:
 *   uri      the address asked for (default: / and the path without .php)
 *   get      the query as page code reads it
 *   post     the form sent; given, the request is a POST
 *   cookie   the cookies the browser holds
 *   server   more $_SERVER values
 *   user     the id of the account signed in, with
 *   level    its permission level
 *   settings setting => value, for that process only
 *   code     PHP to run in place of the page (then $path is '')
 *
 * The page runs under the suite's own conditions: a signed-in person's save is
 * checked, refusing, as on the web; the database is the one the suite is on;
 * mail and requests for root go where the suite's go.
 *
 * @return array{0: string, 1: int, 2: string} what was sent, the status code, and what went to stderr
 */
function harness_page_in_child(string $path, array $request = array()): array {
	$cmd = harness_child_php() . ' ' . escapeshellarg(PathHelper::getIncludePath('tests/integration/fixtures/page_in_child.php'));
	$proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('file', $errors = tempnam(sys_get_temp_dir(), 'page_in_child_'), 'w')), $pipes);
	$mail = array();
	foreach (array('email_service', 'email_fallback_service', 'smtp_host', 'smtp_port', 'smtp_auth', 'email_test_mode', 'email_test_recipient') as $name) {
		$mail[$name] = Globalvars::get_instance()->get_setting($name);
	}
	$request['settings'] = (array)($request['settings'] ?? array()) + $mail;
	fwrite($pipes[0], json_encode(array('path' => $path) + $request + array(
		'test_database' => DbConnector::get_instance()->in_test_mode(), 'root_queue' => RootRequest::$queue_stand_in)));
	fclose($pipes[0]);
	$sent = (string)stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	proc_close($proc);
	$err = (string)file_get_contents($errors);
	@unlink($errors);
	$status = preg_match('/CHILD_STATUS=(\d+)/', $err, $m) ? (int)$m[1] : 0;
	return array($sent, $status, $err);
}
