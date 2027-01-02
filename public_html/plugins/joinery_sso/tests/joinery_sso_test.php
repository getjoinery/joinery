<?php
/** @joinery-test
 * name: joinery_sso
 * tier: db
 * env: any
 * needs: []
 */
/**
 * Single sign-on between Joinery sites (specs/single_sign_on.md).
 *
 * Both halves run on this one site with no network: the home site's half is
 * driven directly (the approve page, the code, redeem), and the arriving
 * site's call to its home site is handed in as a function.
 *
 * Pinned here:
 *  - an address is https://host and nothing else, and a site cannot list itself;
 *  - the home site: a site not on the vouch list is sent nowhere; a visitor
 *    signs in first; Continue is asked once per site; a code is single use,
 *    expires, and is refused with the wrong proof, for the wrong site, or for
 *    an account that was disabled or arrived from elsewhere itself;
 *  - the arriving site: the ticket is this browser's and single use; every
 *    row of the matching table; staff never arrive; name and confirmed email
 *    follow the home site; an existing account is changed by nothing until
 *    its own rules are met (standing, and any second factor it holds before
 *    its first link); an account that cannot reset its password by email is
 *    not linked; the link is on the home site's random name for the account,
 *    never its row number;
 *  - the sign-in page is offered one button per accepted site, drawn above
 *    the site's own form;
 *  - an account made for an arriving person is not taken to the set-up wizard.
 *
 * Run: php tests/run.php db --filter=joinery_sso
 *
 * @version 1.2 - the button's place on the sign-in page; a new arrival and the set-up wizard
 * @version 1.1 - an address of its own for each run, whose failures it removes; where an arrival with no page to go to lands
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('joinery_sso')) {
	harness_skip('joinery_sso is not active on this site', 'activate it to run these checks');
	harness_finish();
	exit;
}

require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/sso_start_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/sso_approve_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/sso_callback_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/redeem_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/sso_finish_logic.php'));

$_SERVER['HTTPS'] = 'on';
$own = JoinerySso::ownAddress();
if ($own === null) {
	harness_skip('this site has no https address of its own', 'single sign-on is off without one');
	harness_finish();
	exit;
}

// An address of this run's own. The callback refuses an address after 30
// failures in 15 minutes, which a third run from one address reached.
$_SERVER['REMOTE_ADDR'] = '2001:db8:' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)) . '::1';
harness_defer(function () {
	DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')
		->execute(array($_SERVER['REMOTE_ADDR']));
});

if (session_id() === '') { @session_start(); }   // a confirmation is kept under the session's id
$suffix = strtolower(LibraryFunctions::random_string(6));
$home_address   = 'https://home-' . $suffix . '.example';
$arrive_address = 'https://arrive-' . $suffix . '.example';
harness_set_setting_mem('joinery_sso_create_accounts', '1');

/** Run something as an admin's POST, then put the request back. */
function sso_as_admin(User $admin, callable $fn) {
	$saved_session = $_SESSION;
	$saved_method = $_SERVER['REQUEST_METHOD'] ?? null;
	SessionControl::get_instance()->store_session_variables($admin);
	$_SERVER['REQUEST_METHOD'] = 'POST';
	try {
		return $fn();
	} finally {
		$_SESSION = $saved_session;
		SessionControl::forget_user();
		if ($saved_method === null) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD'] = $saved_method; }
	}
}

function sso_refused(callable $fn): ?string {
	try {
		$fn();
	} catch (JoinerySsoRefusal $e) {
		return $e->getMessage();
	}
	return null;
}

/** A fresh, signed-out browser. */
function sso_fresh_browser(): void {
	$_SESSION = array();
	SessionControl::forget_user();
	$_SERVER['REQUEST_METHOD'] = 'GET';
}

/** The query of an address, as an array. */
function sso_query(string $url): array {
	parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
	return $query;
}

// ---------------------------------------------------------------- addresses

section('An address is https://host and nothing else');

check(JoinerySso::normalizeAddress('HTTPS://Example.COM/') === 'https://example.com', 'capitals and a trailing slash are dropped');
check(JoinerySso::normalizeAddress('example.com') === 'https://example.com', 'a bare domain is read as https');
check(JoinerySso::normalizeAddress('https://example.com:8443') === 'https://example.com:8443', 'a port other than 443 is kept');
check(JoinerySso::normalizeAddress('https://example.com:443') === 'https://example.com', 'and 443 is not');
check(JoinerySso::normalizeAddress('https://[2001:db8::1]') === 'https://[2001:db8::1]', 'an IPv6 address in brackets is an address');
foreach (array('http://example.com', 'https://example.com/path', 'https://example.com?x=1', 'https://user@example.com',
	'https://exa mple.com', 'javascript://example.com', 'https://', '') as $bad) {
	check(JoinerySso::normalizeAddress($bad) === null, 'refused: ' . var_export($bad, true));
}

$admin = make_user('SsoAdmin' . $suffix, 10);

$accept = sso_as_admin($admin, function () use ($home_address) { return JoinerySso::addSite(SsoSite::ROLE_ACCEPT, $home_address . '/'); });
harness_register_model('SsoSite', $accept->key);
$vouch = sso_as_admin($admin, function () use ($arrive_address) { return JoinerySso::addSite(SsoSite::ROLE_VOUCH, $arrive_address); });
harness_register_model('SsoSite', $vouch->key);
check($accept->get('jss_address') === $home_address, 'a site is stored by its normal address');
check(sso_refused(function () use ($admin, $own) { sso_as_admin($admin, function () use ($own) { JoinerySso::addSite(SsoSite::ROLE_ACCEPT, $own); }); }) !== null,
	'a site cannot list itself');
check(sso_refused(function () use ($admin, $home_address) { sso_as_admin($admin, function () use ($home_address) { JoinerySso::addSite(SsoSite::ROLE_ACCEPT, $home_address); }); }) !== null,
	'nor list a site twice on one list');
check(JoinerySso::findSite(SsoSite::ROLE_VOUCH, $home_address) === null, 'a site on the accept list is not thereby on the vouch list');

$labels = array_column((array)JoinerySsoSiteLinks::signInOptions(), 'url', 'label');
check(($labels['Sign in with home-' . $suffix . '.example'] ?? '') === '/joinery_sso/start?site=' . (int)$accept->key,
	'the sign-in page is offered a button for an accepted site', json_encode($labels));

$login_page = (function (): string {
	sso_fresh_browser();
	$_SERVER['REQUEST_URI'] = '/login';
	$_POST = $_GET = $_REQUEST = array();
	$params = array();
	ob_start();
	include(PathHelper::getIncludePath('views/login.php'));
	return (string)ob_get_clean();
})();
$button_at = strpos($login_page, 'href="/joinery_sso/start?site=' . (int)$accept->key . '"');
$form_at   = strpos($login_page, 'name="password"');
check($button_at !== false && $form_at !== false && $button_at < $form_at && substr_count($login_page, '/joinery_sso/start?site=' . (int)$accept->key . '"') === 1,
	'and draws it once, above the form for this site\'s own passwords', var_export($button_at, true) . ' / ' . var_export($form_at, true));

// ------------------------------------------------------------ the home site

section('The home site: who it vouches for, and to whom');

$member = make_user('SsoHome' . $suffix);
$member->set('usr_is_activated', true);
$member->save();
$member->load();

$proof = bin2hex(random_bytes(32));
$ask = array('site' => $arrive_address, 'ticket' => bin2hex(random_bytes(16)), 'challenge' => JoinerySso::challengeOf($proof));

sso_fresh_browser();
$res = sso_approve_logic(array('site' => 'https://stranger-' . $suffix . '.example') + $ask);
check(!$res->redirect && !empty($res->data['refusal']), 'a site that is not on the vouch list is sent nowhere');
$res = sso_approve_logic(array('ticket' => 'short') + $ask);
check(!$res->redirect && !empty($res->data['refusal']), 'nor is a request with a malformed ticket');

$res = sso_approve_logic($ask);
check(strpos((string)$res->redirect, '/login?return=') === 0
	&& SessionControl::is_safe_return(rawurldecode(substr((string)$res->redirect, strlen('/login?return=')))),
	'a visitor who is not signed in signs in first and comes back', (string)$res->redirect);

SessionControl::get_instance()->store_session_variables($member);
$res = sso_approve_logic($ask);
check(!$res->redirect && empty($res->data['refusal']) && $res->data['site']->key == $vouch->key, 'the first time for a site, the page asks');
check(!JoinerySso::hasApproved($member, $vouch), 'and opening it approves nothing');

$_SERVER['REQUEST_METHOD'] = 'POST';
$res = sso_approve_logic($ask + array('approve' => '1'));
$_SERVER['REQUEST_METHOD'] = 'GET';
$sent = sso_query((string)$res->redirect);
check(strpos((string)$res->redirect, $arrive_address . '/joinery_sso/callback?') === 0 && ($sent['ticket'] ?? '') === $ask['ticket']
	&& preg_match('/^[0-9a-f]{64}$/', (string)($sent['code'] ?? '')),
	'Continue sends the browser to the listed site\'s callback with a code and the ticket', (string)$res->redirect);
check(JoinerySso::hasApproved($member, $vouch), 'and the approval is remembered');

$res = sso_approve_logic($ask);
$forward = (string)($res->data['forward'] ?? '');
check(!$res->redirect && strpos($forward, $arrive_address . '/joinery_sso/callback?') === 0,
	'so the next arrival is sent straight on, by a page and not a redirect (a sign-in form\'s redirect may not leave the site)', $forward);
$second_code = sso_query($forward)['code'];

// The view's half, read from its source: the forwarding branch sends the
// Refresh header and allows no form destination; only the consent branch does.
$view = (string)file_get_contents(PathHelper::getIncludePath('plugins/joinery_sso/views/approve.php'));
$at_forward = strpos($view, "if (!empty(\$page_vars['forward'])) {");
$at_refresh = strpos($view, "header('Refresh: 0;url=' . \$page_vars['forward']);");
$at_consent = strpos($view, "} elseif (!empty(\$page_vars['site'])) {");
$at_allow   = strpos($view, "\$page->allow_form_action_origin((string)\$page_vars['site']->get('jss_address'));");
check($at_forward !== false && $at_refresh > $at_forward && $at_consent > $at_refresh,
	'the page that sends the browser on does it with a Refresh header');
check($at_allow > $at_consent && substr_count($view, 'allow_form_action_origin') === 1,
	'and the listed site is allowed as a form destination on the consent branch only');

section('The home site: a code is good once, briefly, with its proof, for its site');

$identity = JoinerySso::redeem($sent['code'], $proof, $arrive_address);
check(preg_match('/^[0-9a-f]{32}$/', (string)$identity['account']) && (string)$identity['account'] !== (string)$member->key,
	'the account is named by a random value, never its row number', (string)$identity['account']);
check($identity['home'] === $own && $identity['audience'] === $arrive_address
	&& $identity['email'] === strtolower($member->get('usr_email')) && $identity['email_verified'] === true,
	'redeemed with its proof, it says who signed in, where, and for which site', json_encode($identity));
check(sso_refused(function () use ($sent, $proof, $arrive_address) { JoinerySso::redeem($sent['code'], $proof, $arrive_address); }) !== null,
	'a second redeem of the same code is refused');
check(sso_refused(function () use ($second_code, $arrive_address) { JoinerySso::redeem($second_code, bin2hex(random_bytes(32)), $arrive_address); }) !== null,
	'a code with the wrong proof is refused');
check(sso_refused(function () use ($second_code, $proof, $arrive_address) { JoinerySso::redeem($second_code, $proof, $arrive_address); }) !== null,
	'and that attempt spent it');

$issue = function (User $who) use ($vouch, $ask) {
	return sso_query(JoinerySso::issueCode($who, $vouch, $ask['ticket'], $ask['challenge']))['code'];
};

$code = $issue($member);
check(sso_refused(function () use ($code, $proof, $home_address) { JoinerySso::redeem($code, $proof, $home_address); }) !== null,
	'a code is refused for a site other than the one it was issued for');

$code = $issue($member);
DbConnector::get_instance()->get_db_link()->prepare(
	"UPDATE jsc_sso_codes SET jsc_expires_time = now() - interval '1 second' WHERE jsc_code_hash = ?")->execute(array(hash('sha256', $code)));
check(sso_refused(function () use ($code, $proof, $arrive_address) { JoinerySso::redeem($code, $proof, $arrive_address); }) !== null,
	'a code past its minute is refused');

$code = $issue($member);
$member->set('usr_is_disabled', true);
sso_as_admin($admin, function () use ($member) { $member->save(); });
check(sso_refused(function () use ($code, $proof, $arrive_address) { JoinerySso::redeem($code, $proof, $arrive_address); }) !== null,
	'a code for an account disabled since it was issued is refused');
$member->set('usr_is_disabled', false);
sso_as_admin($admin, function () use ($member) { $member->save(); });

$code = $issue($member);
$res = redeem_logic(array('code' => $code, 'proof' => $proof, 'site' => $arrive_address));
check(!$res->error && ($res->data['account'] ?? '') === $identity['account'], 'the redeem action answers with the identity, under the same name each time');
$res = redeem_logic(array('code' => $code, 'proof' => $proof, 'site' => $arrive_address));
check((bool)$res->error && empty($res->data), 'and refuses with no detail');

$unconfirmed = make_user('SsoUnconf' . $suffix);
$unconfirmed->set('usr_is_activated', false);
$unconfirmed->save();
check(JoinerySso::vouchRefusal($unconfirmed) !== null, 'an account whose email is not confirmed is not vouched for');
check(JoinerySso::vouchRefusal($member) === null, 'an account whose home is here is');
sso_fresh_browser();
SessionControl::get_instance()->store_session_variables($member);
SessionControl::get_instance()->set_initial_user_id((int)$admin->key);
check(strpos((string)JoinerySso::vouchRefusal($member), 'Log in as user') !== false,
	'an administrator in that account through Log in as user is not vouched for');
sso_fresh_browser();

// -------------------------------------------------------- the arriving site

section('The arriving site: the ticket is this browser\'s, once');

/** Start an arrival in a fresh browser and return the callback's input for it. */
$start = function (string $return = '') use ($accept): array {
	sso_fresh_browser();
	$res = sso_start_logic(array('site' => (int)$accept->key, 'return' => $return));
	$sent = sso_query((string)$res->redirect);
	return array('url' => (string)$res->redirect, 'ticket' => (string)($sent['ticket'] ?? ''), 'code' => bin2hex(random_bytes(32)), 'sent' => $sent);
};
/** The home site's answer, handed in. */
$answer = function (array $identity) use ($home_address, $own): callable {
	return function ($home, $code, $proof, $audience) use ($identity, $home_address, $own) {
		return $identity + array('home' => $home_address, 'audience' => $own, 'email_verified' => true, 'first_name' => 'Ada', 'last_name' => 'Arrival');
	};
};

$trip = $start('/forum');
check(strpos($trip['url'], $home_address . '/joinery_sso/approve?') === 0 && $trip['sent']['site'] === $own
	&& preg_match('/^[0-9a-f]{32}$/', $trip['ticket']) && preg_match('/^[A-Za-z0-9_\-]{43}$/', (string)$trip['sent']['challenge']),
	'starting sends the browser to the accepted site with this site\'s address, a ticket and a challenge', $trip['url']);
$kept = $_SESSION[JoinerySso::ATTEMPTS_KEY][$trip['ticket']] ?? array();
check(JoinerySso::challengeOf((string)($kept['proof'] ?? '')) === $trip['sent']['challenge'] && strpos($trip['url'], (string)($kept['proof'] ?? 'x')) === false,
	'the proof stays in the session; only its hash travels');

$new_email = harness_fixture_email('SsoNew' . $suffix);
$name_of = function (int $n) use ($suffix): string { return substr(hash('sha256', $suffix . ':' . $n), 0, 32); };
$new_account = $name_of(0);
$stolen = array('ticket' => $trip['ticket'], 'code' => $trip['code']);
$trip_session = $_SESSION;

sso_fresh_browser();
$res = sso_callback_logic($stolen, $answer(array('account' => $new_account, 'email' => $new_email)));
check(!$res->redirect && !empty($res->data['refusal']) && User::GetByEmail($new_email) === null,
	'a callback in a browser that did not start the sign-in is refused, and makes nobody');

section('The arriving site: matching the person to an account');

$_SESSION = $trip_session;
$res = sso_callback_logic($stolen, $answer(array('account' => $new_account, 'email' => $new_email)));
$arrived = User::GetByEmail($new_email);
if ($arrived) { harness_register_user($arrived); }
check($res->redirect === '/forum' && $arrived && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$arrived->key,
	'someone with no account here gets one, is signed in, and lands where they started', json_encode($res->redirect));
check($arrived && $arrived->get('usr_is_activated') && $arrived->get('usr_email_is_verified') && (int)$arrived->get('usr_permission') === 0
	&& $arrived->get('usr_first_name') === 'Ada' && JoinerySso::homeOf($arrived) === $home_address,
	'the account is a member, its email confirmed, its name the home site\'s, its home recorded');
check($arrived && JoinerySso::vouchRefusal($arrived) !== null, 'and this site does not vouch for it onward');
check($arrived && SetupSteps::leftWizard($arrived) && !SetupSteps::unseenSteps($arrived, 0),
	'and it is not taken to the set-up wizard, which asks for a password it does not have');

$res = sso_callback_logic($stolen, $answer(array('account' => $new_account, 'email' => $new_email)));
check(!$res->redirect && !empty($res->data['refusal']), 'the same ticket a second time is refused');

$moved_email = harness_fixture_email('SsoMoved' . $suffix);
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $new_account, 'email' => $moved_email, 'first_name' => 'Adela')));
$again = $arrived ? new User($arrived->key, TRUE) : null;
check($res->redirect && $again && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$again->key && User::GetByEmail($new_email) === null,
	'the same home account arrives at the same local account, whatever its email is now');
check($again && strtolower($again->get('usr_email')) === strtolower($moved_email) && $again->get('usr_first_name') === 'Adela',
	'and its name and confirmed email follow the home site');

$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $new_account, 'email' => strtolower($member->get('usr_email')))));
$again = $arrived ? new User($arrived->key, TRUE) : null;
check($res->redirect && $again && strtolower($again->get('usr_email')) === strtolower($moved_email),
	'an email another local account already has is left alone');

$ghost_email = harness_fixture_email('SsoGhost' . $suffix);
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(1), 'email' => $ghost_email, 'email_verified' => false)));
check(!$res->redirect && !empty($res->data['refusal']) && User::GetByEmail($ghost_email) === null && empty($_SESSION['loggedin']),
	'an email the home site has not confirmed makes no account and signs nobody in');

harness_set_setting_mem('joinery_sso_create_accounts', '0');
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(1), 'email' => $ghost_email)));
check(!$res->redirect && User::GetByEmail($ghost_email) === null, 'with new accounts switched off, a stranger is refused');
$open = Globalvars::get_instance()->get_setting('register_active');
harness_set_setting_mem('register_active', '0');
$passing = User::CreateNew(array('usr_first_name' => 'In', 'usr_last_name' => 'Passing', 'usr_email' => harness_fixture_email('SsoPassing' . $suffix), 'send_emails' => false));
harness_register_user($passing);
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(70), 'email' => $passing->get('usr_email'))));
check(!$res->redirect && empty($_SESSION['loggedin']) && JoinerySso::homeOf($passing) === null && (new User($passing->key, TRUE))->never_signed_up(),
	'and so is one whose address a booking or a list left here: nobody has signed up with it');
harness_set_setting_mem('joinery_sso_create_accounts', '1');
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(70), 'email' => $passing->get('usr_email'))));
$now = new User($passing->key, TRUE);
check($res->redirect && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$passing->key && JoinerySso::homeOf($passing) === $home_address,
	'switched on, they arrive at that account, whether or not the site takes sign-ups', json_encode($res->data['refusal'] ?? null));
check(!$now->never_signed_up() && $now->get('usr_email_is_verified') && $now->get('usr_is_activated') && SetupSteps::leftWizard($now),
	'as a new one: the address confirmed, and no set-up wizard');
$trip = $start();
$new_closed = harness_fixture_email('SsoClosed' . $suffix);
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(71), 'email' => $new_closed)));
$made = User::GetByEmail($new_closed);
if ($made) { harness_register_user($made); }
check($res->redirect && $made && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$made->key && !$made->waits_for_sign_ups(), 'and somebody with no account gets one there, and is let in');
harness_set_setting_mem('register_active', $open);

$local = make_user('SsoLocal' . $suffix);
$local->set('usr_is_activated', true);
$local->set('usr_setup_dismissed_time', null);   // make_user() leaves the wizard for every fixture
$local->set('usr_setup_reviewed_time', null);
$local->save();
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(2), 'email' => $local->get('usr_email'))));
check($res->redirect && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$local->key && JoinerySso::homeOf($local) === $home_address,
	'an existing member with the same confirmed email is linked and signed in');
check(!SetupSteps::leftWizard(new User($local->key, TRUE)), 'and where they stand in the set-up wizard is left as it was');

$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(3), 'email' => $unconfirmed->get('usr_email'))));
check(!$res->redirect && JoinerySso::homeOf($unconfirmed) === null && empty($_SESSION['loggedin']),
	'an existing account whose email was never confirmed here is not linked');

$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(4), 'email' => $admin->get('usr_email'))));
check(!$res->redirect && JoinerySso::homeOf($admin) === null && empty($_SESSION['loggedin']),
	'a staff account is never linked or signed in from another site');

$local->set('usr_permission', Access::staffLevel());
sso_as_admin($admin, function () use ($local) { $local->save(); });
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(2), 'email' => $local->get('usr_email'))));
check(!$res->redirect && empty($_SESSION['loggedin']), 'a linked account raised to staff stops arriving');
$local->set('usr_permission', 0);
sso_as_admin($admin, function () use ($local) { $local->save(); });

$trip = $start();
$res = sso_callback_logic($trip, function () use ($new_account, $new_email, $own) {
	return array('home' => 'https://elsewhere.example', 'audience' => $own, 'account' => $new_account, 'email' => $new_email, 'email_verified' => true);
});
check(!$res->redirect && empty($_SESSION['loggedin']), 'an answer naming another home site is refused');
$trip = $start();
$res = sso_callback_logic($trip, function () use ($new_account, $new_email, $home_address) {
	return array('home' => $home_address, 'audience' => 'https://elsewhere.example', 'account' => $new_account, 'email' => $new_email, 'email_verified' => true);
});
check(!$res->redirect && empty($_SESSION['loggedin']), 'and so is an answer meant for another site');

section('The arriving site: nothing changes before the account\'s own rules are met');

// $local is linked and holds a second factor at every sign-in.
$local->enable_totp('JBSWY3DPEHPK3PXP');
$local->set('usr_2fa_cadence', 'every_login');
sso_as_admin($admin, function () use ($local) { $local->save(); });
$local->load();
$local_email = strtolower($local->get('usr_email'));
$taken_email = harness_fixture_email('SsoTaken' . $suffix);

$trip = $start('/forum');
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(2), 'email' => $taken_email, 'first_name' => 'Mallory')));
$seen = new User($local->key, TRUE);
check($res->redirect === '/verify-totp' && empty($_SESSION['loggedin'])
	&& (int)($_SESSION['totp_pending_user_id'] ?? 0) === (int)$local->key && ($_SESSION['totp_pending_return'] ?? '') === '/joinery_sso/finish',
	'a second factor the local account holds is asked before any session opens', json_encode($res->redirect));
check(strtolower($seen->get('usr_email')) === $local_email && $seen->get('usr_first_name') !== 'Mallory',
	'and until it is proved the account\'s email and name are as they were');

// The factor is proved (the factor page's own completion), then the finish page.
$dest = Login2fa::completePendingLogin(new User($local->key, TRUE));
check($dest === '/joinery_sso/finish' && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$local->key, 'proving the factor signs in and sends the browser to the finish page');
$res = sso_finish_logic(array());
$seen = new User($local->key, TRUE);
check($res->redirect === '/forum' && strtolower($seen->get('usr_email')) === strtolower($taken_email) && $seen->get('usr_first_name') === 'Mallory',
	'which brings the account up to date and sends the person where they were headed', json_encode($res->redirect));
harness_set_setting_mem('alternate_loggedin_homepage', '/welcome');
$res = sso_finish_logic(array());
check($res->redirect !== '/forum' && empty($res->data['refusal']), 'the waiting arrival is used once');
check($res->redirect === '/', 'and with no page to go to, a signed-in homepage drawn at / is reached there', json_encode($res->redirect));

sso_fresh_browser();
$_SESSION[JoinerySso::PENDING_KEY] = array('user_id' => (int)$local->key, 'home' => $home_address,
	'identity' => array('account' => $name_of(2), 'email' => $local_email, 'email_verified' => true), 'return' => '/forum', 'expires' => time() + 600);
SessionControl::get_instance()->store_session_variables($member);
$res = sso_finish_logic(array());
check(strtolower((new User($local->key, TRUE))->get('usr_email')) === strtolower($taken_email),
	'a waiting arrival does nothing in a session signed in as somebody else');

// A factor on the sensitive_only cadence: later arrivals sign in without it, as a password would, and the email stays.
$local->load();
$local->set('usr_2fa_cadence', 'sensitive_only');
sso_as_admin($admin, function () use ($local) { $local->save(); });
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(2), 'email' => harness_fixture_email('SsoLater' . $suffix), 'first_name' => 'Mallory')));
check($res->redirect && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$local->key
	&& strtolower((new User($local->key, TRUE))->get('usr_email')) === strtolower($taken_email),
	'an account whose factor this arrival did not ask keeps its email');
check($res->redirect === '/', 'an arrival that asked for no page lands on the signed-in homepage, at /', json_encode($res->redirect));
harness_set_setting_mem('alternate_loggedin_homepage', '/profile');

section('The arriving site: a first link needs no less than Forgot Password');

$quiet = make_user('SsoQuiet' . $suffix);
$quiet->set('usr_is_activated', true);
$quiet->enable_totp('JBSWY3DPEHPK3PXP');
$quiet->set('usr_2fa_cadence', 'sensitive_only');
$quiet->save();
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(5), 'email' => $quiet->get('usr_email'))));
check($res->redirect === '/verify-totp' && empty($_SESSION['loggedin']) && JoinerySso::homeOf($quiet) === null,
	'an existing account that holds a factor is asked for it before its first link, whatever its cadence', json_encode($res->redirect));
// Signed in at the sign-in page meanwhile, which does not ask this account its factor.
SessionControl::get_instance()->store_session_variables(new User($quiet->key, TRUE));
$res = sso_finish_logic(array());
check(strpos((string)$res->redirect, '/profile/verify-stepup') === 0 && JoinerySso::homeOf($quiet) === null,
	'signing in without the factor does not stand for it: the finish page asks', json_encode($res->redirect));
SessionControl::get_instance()->stamp_second_factor();
sso_finish_logic(array());
check(JoinerySso::homeOf($quiet) === $home_address, 'and it is linked once it is proved');

$back = make_user('SsoRecovered' . $suffix);
$back->set('usr_is_activated', true);
$back->save();
$days = function (User $u, ?string $until) {
	DbConnector::get_instance()->get_db_link()->prepare('UPDATE usr_users SET usr_dns_recovered_until = NOW() + CAST(? AS INTERVAL) WHERE usr_user_id = ?')->execute(array($until, (int)$u->key));
	SessionControl::forget_user((int)$u->key);
};
$days($back, '10 days');
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(8), 'email' => $back->get('usr_email'))));
check(strpos((string)($res->data['refusal'] ?? ''), 'recovered through DNS') !== false && JoinerySso::homeOf($back) === null,
	'an account recovered through DNS in the last 30 days is not linked', json_encode($res->redirect));
$days($back, null);
$trip = $start();
sso_callback_logic($trip, $answer(array('account' => $name_of(8), 'email' => $back->get('usr_email'))));
check(JoinerySso::homeOf($back) === $home_address, 'and is after them');
$days($back, '10 days');
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(8), 'email' => harness_fixture_email('SsoElsewhere' . $suffix))));
check((int)($_SESSION['usr_user_id'] ?? 0) === (int)$back->key
	&& strtolower((new User($back->key, TRUE))->get('usr_email')) === strtolower($back->get('usr_email')),
	'one linked before them still signs in, and its email address stays', json_encode($res->redirect));
$days($back, null);

$sealed = make_user('SsoNoReset' . $suffix);
$sealed->set('usr_is_activated', true);
$sealed->set('usr_password_recovery_disabled', true);
$sealed->save();
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(6), 'email' => $sealed->get('usr_email'))));
check(!$res->redirect && empty($_SESSION['loggedin']) && JoinerySso::homeOf($sealed) === null,
	'an account that does not allow a password reset by email is never linked');

section('The arriving site: the link is the home site\'s name for the account');

// The home site was rebuilt: the same person now carries another name.
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(7), 'email' => $moved_email)));
$again = $arrived ? new User($arrived->key, TRUE) : null;
check($res->redirect && $again && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$again->key,
	'a person whose home site names them anew is linked again by their confirmed email');
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $new_account, 'email' => harness_fixture_email('SsoThief' . $suffix))));
$thief = User::GetByEmail(harness_fixture_email('SsoThief' . $suffix));
if ($thief) { harness_register_user($thief); }
check($res->redirect && $thief && $arrived && (int)$thief->key !== (int)$arrived->key && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$thief->key,
	'and whoever carries the old name afterwards is a stranger, not that person');

$local->load();
$local->set('usr_is_disabled', true);
sso_as_admin($admin, function () use ($local) { $local->save(); });
$trip = $start();
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(2), 'email' => harness_fixture_email('SsoDis' . $suffix), 'first_name' => 'Zed')));
$seen = new User($local->key, TRUE);
check(!$res->redirect && empty($_SESSION['loggedin']) && empty($_SESSION['totp_pending_user_id'])
	&& strtolower($seen->get('usr_email')) === strtolower($taken_email) && $seen->get('usr_first_name') !== 'Zed',
	'a disabled local account is refused, and nothing about it changes');

$trip = $start();
sso_as_admin($admin, function () use ($accept) { $accept->permanent_delete(); });
$res = sso_callback_logic($trip, $answer(array('account' => $name_of(7), 'email' => $moved_email)));
check(!$res->redirect && empty($_SESSION['loggedin']), 'a site taken off the accept list mid-trip is no longer accepted');
check($arrived && JoinerySso::homeOf(new User($arrived->key, TRUE)) === $home_address, 'and the accounts that came from it keep their record of it');
check(JoinerySsoSiteLinks::signInOptions() === null || !in_array('Sign in with home-' . $suffix . '.example', array_column((array)JoinerySsoSiteLinks::signInOptions(), 'label'), true),
	'its button is gone from the sign-in page');

// ---------------------------------------------------------------------------
section('Adding a site is confirmed');

require_once(__DIR__ . '/../../../tests/lib/logic.php');
sso_fresh_browser();
$admin->enable_totp('JBSWY3DPEHPK3PXP');
SessionControl::get_instance()->store_session_variables($admin);
$listed = 'https://listed-' . $suffix . '.example';
$add = function () use ($listed): LogicResult {
	return harness_call_logic('plugins/joinery_sso/logic/admin_sso_sites_logic.php', 'admin_sso_sites_logic',
		array('action' => 'add', 'jss_role' => SsoSite::ROLE_ACCEPT, 'address_' . SsoSite::ROLE_ACCEPT => $listed), 'POST');
};
$r = $add();
check(strpos((string)$r->redirect, '/profile/verify-stepup') === 0 && JoinerySso::findSite(SsoSite::ROLE_ACCEPT, $listed) === null,
	'unconfirmed, the administrator is asked first and nothing is added', (string)$r->redirect);
SessionControl::get_instance()->stamp_second_factor();
$r = $add();
$added = JoinerySso::findSite(SsoSite::ROLE_ACCEPT, $listed);
check($added !== null, 'confirmed, it is added', (string)$r->redirect);
if ($added) { sso_as_admin($admin, function () use ($added) { $added->permanent_delete(); }); }
DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));

sso_fresh_browser();
harness_finish();
