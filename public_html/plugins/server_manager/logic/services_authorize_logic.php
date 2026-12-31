<?php
/**
 * Logic for the authorise page (/services/authorize): link a self-hosted
 * site to the signed-in getjoinery account.
 *
 * (specs/services_phase2_platform.md §4). The site's wizard step sent its
 * owner here with four things: the site's hostname, where to send them back,
 * a single-use state the site minted, and the hash of a proof it kept.
 * Signed out, the visitor goes through the platform's own sign-in, which
 * offers sign-up beside it, and comes back here; signed in, the page names the
 * site and the account and takes one click. The approval is a POST (a link is a GET, and a browser
 * performs a GET whenever it is told to); the redirect carries a one-time
 * code and the state back, and the site collects its key with the code and the
 * proof (services_redeem).
 *
 * The return address must be on the site's own host over https, so a
 * crafted link cannot send a code elsewhere; the site checks the state and
 * its own origin again on landing.
 *
 * An administrator in the account through Log in as user links nothing to it:
 * the site's key would act as the account long after the visit.
 *
 * @version 1.3 - no site is linked to an account entered through Log in as user
 * @version 1.2 - a link without the proof's hash makes no key
 * @version 1.1 - a one-time code in the address, not the key
 * @version 1.0
 */

function services_authorize_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	$session = SessionControl::get_instance();
	$is_post = (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST');

	$host = JoineryServices::cleanHost((string)($input['site'] ?? ''));
	$state = trim((string)($input['state'] ?? ''));
	$challenge = trim((string)($input['challenge'] ?? ''));
	$return = $host === '' ? '' : ServicesConnect::cleanReturn((string)($input['return'] ?? ''), $host);

	$problem = '';
	if ($host === '') {
		$problem = 'This link does not name a site. Start again from your site\'s setup page.';
	} elseif ($return === '') {
		$problem = 'This link\'s return address is not on the site it names, or is not https. Start again from your site\'s setup page.';
	} elseif ($challenge === '') {
		$problem = 'This site needs the newest Joinery release before it can be linked. Update it, then press Connect again.';
	} elseif ($state === '' || strlen($state) > 200 || !preg_match('/^[A-Za-z0-9._~-]+$/', $state)
			|| !preg_match('/^[0-9a-f]{64}$/D', $challenge)) {
		$problem = 'This link has expired or is incomplete. Start again from your site\'s setup page.';
	}

	$self_url = '/services/authorize?' . http_build_query(array('site' => $host, 'return' => (string)($input['return'] ?? ''), 'state' => $state, 'challenge' => $challenge));

	$user_id = (int)$session->get_user_id();
	if (!$user_id && $problem === '') {
		// The platform's own sign-in, which offers sign-up beside it; both
		// handlers read the return slot and land back here.
		$session->set_return($self_url);
		return LogicResult::redirect('/login?return=' . urlencode($self_url));
	}

	$user = $user_id ? new User($user_id, TRUE) : null;
	$account = $user && $user->key ? (string)$user->get('usr_email') : '';
	if ($problem === '') {
		$problem = (string)ApiKey::visitorRefusal($user_id);
	}

	if ($is_post && $problem === '') {
		$formwriter = new FormWriterV2HTML5('services_authorize');
		if (!$formwriter->validateCSRF($input)) {
			$problem = 'That request token has expired. Approve the link again.';
		} elseif ((string)($input['decision'] ?? '') === 'decline') {
			return LogicResult::redirect(ServicesConnect::returnUrl($return, array('state' => $state, 'error' => 'declined')));
		} else {
			return LogicResult::redirect(ServicesConnect::returnUrl($return,
				array('code' => ServicesConnect::issueCode($user_id, $host, $challenge), 'state' => $state)));
		}
	}

	return LogicResult::render(array(
		'session'  => $session,
		'host'     => $host,
		'return'   => (string)($input['return'] ?? ''),
		'state'    => $state,
		'challenge' => $challenge,
		'account'  => $account,
		'problem'  => $problem,
		'self_url' => $self_url,
		'already'  => $host !== '' && $user_id ? count(ServiceTenant::forHost($user_id, $host)) > 0 : false,
	));
}
