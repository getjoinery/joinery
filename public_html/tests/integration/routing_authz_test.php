<?php
/** @joinery-test
 * name: routing_authz
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/**views/admin/*.php]
 */
/**
 * Routing authorization suite — the HTTP half of the routing-security coverage
 * (the in-process path-traversal filter is pinned separately by
 * tests/integration/routing_security_test.php).
 *
 * Proves the front controller's gates over real HTTP against the running site:
 *
 *   1. Sensitive server files are never served: /includes/*.php, /data/*.php,
 *      and a direct /adm/*.php request all 404 (routing goes through serve.php,
 *      which never exposes source by path).
 *   2. Anonymous access to a permission-gated route redirects to /login rather
 *      than rendering it.
 *   3. The permission gate is enforced for an authenticated-but-underprivileged
 *      user: a permission-0 member is refused /admin/* and a permission-6 staff
 *      user is refused /tests/*, while the correctly-privileged user is allowed
 *      (positive controls, so the test cannot pass by refusing everything).
 *   4. A private file is 404 (not 403) to a stranger over HTTP — the ownership
 *      gate hides existence rather than advertising it.
 *
 * Run: php tests/integration/routing_authz_test.php [base_url] [origin_ip]
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/http.php');
harness_http_boot($argv);
harness_boot();

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

/** Activate a fixture user so the web login (activation_required_login) accepts it. */
function authz_activate($user) {
	$user->set('usr_is_activated', true);
	$user->save();
}

try {
	$run_id = substr(md5(uniqid('authz', true)), 0, 6);

	section('Sensitive server files are never served by path');
	foreach (array(
		'/includes/RouteHelper.php' => 'core include',
		'/data/users_class.php'     => 'data model class',
		'/adm/admin_users.php'      => 'admin page by .php path',
	) as $path => $label) {
		$r = harness_request('GET', $path, array('accept' => null));
		check($r['status'] === 404, "$label ($path) → 404", 'status ' . $r['status']);
	}

	section('Anonymous access to a gated route redirects to /login');
	foreach (array('/admin/admin_users', '/tests/') as $path) {
		$r = harness_request('GET', $path, array('accept' => null, 'follow' => false));
		$to_login = ($r['status'] === 302 || $r['status'] === 301)
			&& preg_match('#/login#', $r['redirect_url']);
		check((bool)$to_login, "anonymous $path → redirect to /login",
			'status ' . $r['status'] . ' → ' . $r['redirect_url']);
	}

	section("A plugin's admin page is gated at every address that reaches its file");
	// /{plugin}/admin/{page} resolves to the same views/admin/ file as
	// /admin/{plugin}/{page}. The spellings are ones that arrive as written:
	// libcurl and Apache both work out ./ and ../ before the router sees them.
	$gated = 0;
	$probed = 0;
	foreach (array_keys(PluginHelper::getActivePlugins()) as $plugin) {
		$pages = glob(PathHelper::getAbsolutePath("plugins/$plugin/views/admin") . '/*.php') ?: array();
		foreach (array_slice($pages, 0, 3) as $file) {
			$name = basename($file, '.php');
			foreach (array("/$plugin/admin/$name", "/$plugin//admin/$name", "/$plugin/admin//$name", "/$plugin/admin/$name/") as $path) {
				$r = harness_request('GET', $path, array('accept' => null, 'follow' => false));
				$to_login = ($r['status'] === 302 || $r['status'] === 301) && preg_match('#/login#', $r['redirect_url']);
				// 404: a page an explicit route serves answers only there.
				check($to_login || $r['status'] === 404, "anonymous $path → /login or 404",
					'status ' . $r['status'] . ' → ' . $r['redirect_url']);
				$probed++;
				if ($to_login) $gated++;
			}
		}
	}
	check($probed > 0, 'at least one plugin admin page was probed', 'no active plugin has views/admin pages');
	check($probed === 0 || $gated > 0, 'at least one probe reached a page and was sent to sign in', "$probed probes, none redirected");

	section('An address has one spelling');
	// //login is served as /login, and a page stores and redirects to the
	// address it was asked for: a browser is sent to the clean one, and any
	// other client is answered as before.
	$r = harness_request('GET', '//login', array('accept' => 'text/html', 'follow' => false));
	check($r['status'] === 301 && preg_match('#^(https?://[^/]+)?/login$#', (string)$r['redirect_url']),
		'a browser asking for //login is sent to /login', 'status ' . $r['status'] . ' → ' . $r['redirect_url']);
	check(stripos($r['header_string'], 'cache-control: no-store') !== false,
		'the redirect is not kept by the browser');
	$r = harness_request('GET', '//login', array('accept' => null, 'follow' => false));
	check($r['status'] === 200, 'another client asking for //login is answered', 'status ' . $r['status']);
	$r = harness_request('GET', '/login', array('accept' => 'text/html', 'follow' => false));
	check($r['status'] === 200, 'the clean address is not redirected', 'status ' . $r['status'] . ' → ' . $r['redirect_url']);

	section('Switches a visitor may not flip');
	// Route debugging is for a signed-in superadmin. A visitor who asks for it
	// gets the page, undebugged.
	$r = harness_request('GET', '/login?debug_routes=1', array('follow' => false));
	check($r['status'] === 200, 'a visitor asking for ?debug_routes=1 gets the page', 'status ' . $r['status']);
	$r = harness_request('GET', '/login', array('follow' => false, 'headers' => array('X-Debug-Routes: 1')));
	check($r['status'] === 200, 'a visitor sending X-Debug-Routes gets the page', 'status ' . $r['status']);

	// A session id the server did not issue is not adopted (strict mode): the
	// visitor is given a fresh one, so nobody can plant an id in advance.
	$planted = 'planted' . bin2hex(random_bytes(10));
	$r = harness_request('GET', '/login', array('follow' => false, 'headers' => array('Cookie: PHPSESSID=' . $planted)));
	$issued = preg_match('/^set-cookie:\s*PHPSESSID=([^;\s]+)/mi', $r['header_string'], $m) ? $m[1] : '';
	check($issued !== '' && $issued !== $planted, 'a planted session id is replaced by one the server issued',
		$issued === '' ? 'no session cookie was set' : 'the planted id was kept');
	$r = harness_request('GET', '/login', array('follow' => false, 'headers' => array('Cookie: PHPSESSID=' . $issued)));
	check(stripos($r['header_string'], 'set-cookie: PHPSESSID=') === false, 'an id the server issued is kept', $r['header_string']);

	// A page's background request on an id the server no longer has (a page
	// left open past its session) is given a fresh session, as a page view is.
	foreach (array('Sec-Fetch-Dest: empty' => 'a fetch', 'X-Requested-With: XMLHttpRequest' => 'an XHR') as $header => $what) {
		$stale = 'stale' . bin2hex(random_bytes(10));
		$r = harness_request('GET', '/login', array('follow' => false, 'headers' => array('Cookie: PHPSESSID=' . $stale, $header)));
		$given = preg_match('/^set-cookie:\s*PHPSESSID=([^;\s]+)/mi', $r['header_string'], $m) ? $m[1] : '';
		check($r['status'] === 200 && $given !== '' && $given !== $stale,
			"$what on a session id the server does not have is given a fresh session", 'status ' . $r['status']);
	}

	// The code-only password reset gives one answer to every refusal.
	$r = harness_request('POST', '/password-reset-totp', array('follow' => false, 'encode' => 'form',
		'body' => array('email' => 'nobody-' . $run_id . '@example.invalid', 'totp_code' => '000000')));
	check(strpos($r['body'], 'combination was not recognized') !== false && strpos($r['body'], 'reset with your passkey') !== false,
		'an unknown name gets the one answer, passkey hint included', 'status ' . $r['status'] . ' ' . substr(trim(strip_tags($r['body'])), 0, 300));
	$reset_src = (string)file_get_contents(PathHelper::getIncludePath('logic/password_reset_totp_logic.php'));
	// Two are set: none yet, and the one that follows the code check. That one says
	// something else only for the typed name's own count, which a name nobody has fills too.
	check(substr_count($reset_src, "\$page_vars['error'] = ") === 2
			&& preg_match('/\\$page_vars\[\'error\'\] = \\$checked\[\'reason\'\] === \'limited_name\'\s*\?[^;]*?: \\$generic;/', $reset_src) === 1,
		'the reset logic has no answer of its own for a kind of account');

	section('Permission gate for authenticated-but-underprivileged users');
	// A permission-0 member and a permission-6 staff user, each logged into a
	// real web session; then probe a route above each one's level and one at or
	// below it (the positive control).
	$member = make_user('AzM' . $run_id, 0);
	$staff  = make_user('AzS' . $run_id, 6);   // admin_users is personal: 6 to open
	$super  = make_user('AzX' . $run_id, 10);
	authz_activate($member);
	authz_activate($staff);
	authz_activate($super);

	$member_jar = harness_jar_new('authz');
	$staff_jar  = harness_jar_new('authz');
	$super_jar  = harness_jar_new('authz');
	harness_request('GET', '/login', array('jar' => $member_jar, 'accept' => null));
	$replaced_id = (string)harness_jar_cookie($member_jar, 'PHPSESSID');
	check(harness_web_login($member_jar, $member->get('usr_email'), 'TestPassword_AzM' . $run_id) !== null,
		'permission-0 member logged in');
	check(harness_web_login($staff_jar, $staff->get('usr_email'), 'TestPassword_AzS' . $run_id) !== null,
		'permission-6 staff logged in');
	check(harness_web_login($super_jar, $super->get('usr_email'), 'TestPassword_AzX' . $run_id) !== null,
		'permission-10 superadmin logged in');

	// A background request that arrives on the id a sign-in replaced a moment
	// before is answered with no session cookie: a late one would overwrite
	// the signed-in cookie.
	check($replaced_id !== '' && $replaced_id !== harness_jar_cookie($member_jar, 'PHPSESSID'), 'the sign-in replaced the session id');
	foreach (array('Sec-Fetch-Dest: empty' => 'a fetch', 'X-Requested-With: XMLHttpRequest' => 'an XHR') as $header => $what) {
		$r = harness_request('GET', '/login', array('follow' => false, 'headers' => array('Cookie: PHPSESSID=' . $replaced_id, $header)));
		check($r['status'] === 200 && stripos($r['header_string'], 'set-cookie: PHPSESSID=') === false,
			"$what on the id a sign-in just replaced is sent no session cookie", 'status ' . $r['status']);
	}

	// /admin/* requires permission 5; /tests/* requires permission 10. An
	// authenticated user below the bar gets 401 (check_permission throws
	// SystemAuthenticationError with a 401 status), NOT a redirect and NOT a 200.
	$r = harness_request('GET', '/admin/admin_users', array('jar' => $member_jar, 'accept' => null, 'follow' => false));
	check($r['status'] === 401, 'permission-0 member refused /admin/* with 401', 'status ' . $r['status']);

	$r = harness_request('GET', '/tests/', array('jar' => $staff_jar, 'accept' => null, 'follow' => false));
	check($r['status'] === 401, 'permission-6 staff refused /tests/* with 401', 'status ' . $r['status']);

	// Positive controls: the privileged user is actually let in, so the refusals
	// above are the gate working and not the pages being broken for everyone.
	$r = harness_request('GET', '/admin/admin_users', array('jar' => $staff_jar, 'accept' => null, 'follow' => false));
	check($r['status'] === 200, 'permission-6 staff allowed /admin/* (positive control)', 'status ' . $r['status']);

	$r = harness_request('GET', '/tests/', array('jar' => $super_jar, 'accept' => null, 'follow' => false));
	check($r['status'] === 200, 'permission-10 superadmin allowed /tests/* (positive control)', 'status ' . $r['status']);

	section('A private file is 404 (not 403) to a stranger');
	// 404, not 403: the gate hides the file's existence rather than confirming it
	// and refusing. Minted here, fetched with no session.
	$bytes = 'routing-authz-private-' . bin2hex(random_bytes(6));
	$pfile = File::createFromBytes($bytes, 'authz_private_' . $run_id . '.txt', 'text/plain',
		$member->key, array('fil_private' => true));
	check($pfile && $pfile->key, 'fixture: private file created');
	harness_defer(function () use ($pfile) {
		if ($pfile && $pfile->key) { $pfile->permanent_delete(); }
	});

	$r = harness_request('GET', $pfile->get_url(), array('accept' => null, 'follow' => false));
	check($r['status'] === 404, 'anonymous fetch of a private file → 404 (existence hidden, not 403)',
		'status ' . $r['status']);

} finally {
	harness_teardown_data();
}

harness_finish();
