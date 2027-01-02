<?php
require_once(__DIR__ . '/../includes/PathHelper.php');


/**
 * A refusal the visitor can act on — a blank field, an address already
 * registered, a hosted-mailbox address, a wrong anti-spam answer — is handed
 * back WITH the page data, so process_logic() re-renders the form with the
 * message above it and the typed values kept. A refusal returned with no
 * data is thrown as the generic error page, which is right only for the
 * feature being off or the honeypot firing.
 */
function register_logic(array $input): LogicResult{
	// Check if the page was requested with jQuery, if so, we should process this page differently

	require_once(PathHelper::getIncludePath('includes/Activation.php'));
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/EmailTemplateRenderer.php'));

	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
	require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;
	if(!$settings->get_setting('register_active')){
		return LogicResult::error('This feature is turned off');
	}

	$page_vars['LOGIN_MESSAGES'] = array(
		'phone_reveal' => 'Before you can view this phone number, please log in or register with us.',
	);

	if ($session->get_user_id()) {
		return LogicResult::redirect('/profile/profile');
	}

	if (!empty($_POST)) {

		// Rate limit account creation per IP. The captcha and honeypot below stop
		// a naive bot, but both are client-side puzzles: neither caps how fast one
		// source can create accounts once it can answer them. Every other
		// credential entry point (login, both reset paths) is throttled — this one
		// was not. Counts all attempts, not just failures, because a flood of
		// SUCCESSFUL signups is the abuse being bounded here.
		require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
		if (!RequestLogger::check_attempt_limit('register', 5, 900, NULL)) {
			return LogicResult::error('Too many sign-up attempts from this location. Please wait a few minutes and try again.', $page_vars);
		}
		RequestLogger::log('register', 'register_attempt', TRUE);

		// The new account is signed in from birth, so another site's form could
		// sign a visitor into an account it made: the form's token must be one
		// this session issued.
		if (!SessionControl::form_token_issued($input['_csrf_token'] ?? '')) {
			return LogicResult::error('This sign-up form expired. Reload the page and try again.', $page_vars);
		}

		$formwriter = new FormWriterV2HTML5('form1');
		if(!$formwriter->honeypot_check($input)){
			return LogicResult::error('This feature is turned off');
		}

		if(!$formwriter->antispam_question_check($input)){
			return LogicResult::error('Please type the correct value into the anti-spam field.', $page_vars);
		}

		$captcha_success = $formwriter->captcha_check($input);
		if (!$captcha_success) {
			$errormsg = 'Sorry, '.strip_tags($input['usr_first_name']).' '.strip_tags($input['usr_last_name']).', you must click the CAPTCHA to submit the form.';
			return LogicResult::error($errormsg, $page_vars);
		}

		if(isset($input['prevformname'])){
			$session->save_formfields($input['prevformname']);
		}

		$required_fields = array(
			'usr_email' => 'Email Address',
			'usr_first_name' => 'First Name',
			'usr_last_name' => 'Last Name',
			//'usa_zip_code_id' => 'Zip Code',
			'password' => 'Password'
		);

		$fixed_fields = array();
		$error_fields = array();

		// Since each registration field may either be "name" or "lbx_reg_name", we have to go
		// through and pull them both out, and put them in fixed_fields
		foreach ($required_fields as $field => $description) {
			if (isset($input[$field])) {
				$fixed_fields[$field] = trim($input[$field]);
			} else if (isset($input['lbx_reg_' . $field])) {
				$fixed_fields[$field] = trim($input['lbx_reg_' . $field]);
			} else {
				$error_fields[] = $description;
				continue;
			}

			if (!$fixed_fields[$field]) {
				$error_fields[] = $description;
			}
		}

		// The form's time zone list is not required, so it is not in the loop
		// above: left out here, the answer was dropped and every account took
		// the site's default zone.
		$chosen_timezone = trim((string)($input['usr_timezone'] ?? $input['lbx_reg_usr_timezone'] ?? ''));
		if ($chosen_timezone !== '' && isset(Address::get_timezone_drop_array()[$chosen_timezone])) {
			$fixed_fields['usr_timezone'] = $chosen_timezone;
		}

		// Asked for only on a site that shows one, and kept as the account page keeps it.
		if ($settings->get_setting('nickname_display_as')) {
			$typed = (string)($input['usr_nickname'] ?? $input['lbx_reg_usr_nickname'] ?? '');
			$fixed_fields['usr_nickname'] = mb_substr(trim(strip_tags(preg_replace('/[\x00-\x1F\x7F]/u', '', $typed))), 0, 32);
		}

		if (isset($input['setcookie']) || isset($input['lbx_reg_setcookie'])) {
			$fixed_fields['setcookie'] = TRUE;
		} else {
			$fixed_fields['setcookie'] = FALSE;
		}

		if ($error_fields) {
			return LogicResult::error("The following required fields were left blank: " . implode(', ', $error_fields) . '.  Please try again.', $page_vars);
		}

		// Said here, on the form, before anything is made: the model refuses a
		// short password by throwing, which a visitor meets as an error page.
		if (strlen($fixed_fields['password']) < 8) {
			return LogicResult::error('Choose a password of at least 8 characters.', $page_vars);
		}

		// The shared sign-up form asks for agreement to the site's terms when
		// it names any (register_logic_form marks that it asked). An account is
		// not made, and no agreement recorded, for a box left unticked.
		if (!empty($input['terms_asked']) && empty($input['accept_terms'])) {
			$site_terms = TermsOwed::siteTerms();
			return LogicResult::error('Please tick the box to agree to '
				. ($site_terms ? TermsOwed::names($site_terms) : 'the terms') . '.', $page_vars);
		}

		$existing = User::GetByEmail($fixed_fields['usr_email']);
		if ($existing && $existing->get('usr_delete_time')) {
			return LogicResult::error(User::CLOSED_ACCOUNT_MESSAGE, $page_vars);
		}
		else if ($existing && $existing->never_signed_up()) {
			// From a booking, a waiting list, a newsletter or an order. The mailed
			// link proves the address is theirs before anyone gets in to it.
			return LogicResult::error('We know this email address from a booking, an order or a mailing list, but nobody has signed up with it yet. To sign up, <a href="/password-reset-1?e='
				. htmlspecialchars(rawurlencode((string)$existing->get('usr_email')), ENT_QUOTES, 'UTF-8') . '">ask for a link by email</a> and choose a password.', $page_vars);
		}
		else if ($existing) {
			return LogicResult::error('An account has already been registered with this email address.  Please go back and double check the email you entered or <a href="/password-reset-1">click here</a> if you forgot your password.', $page_vars);
		}
		// Population-2 precondition at account creation
		// (specs/mailbox_security_levels.md § Password reset): a login email that is
		// a mailbox hosted on this platform is circular — a forgotten-password link
		// would land in an inbox that requires this very account to read. A brand-new
		// account holds no non-email reset path yet, so choosing such an address up
		// front is refused; the user signs up with an external address and may switch
		// to a hosted one later (account_edit) once a passkey/authenticator/recovery
		// address exists. State the locked-out floor now, not during the crisis.
		else if (_register_email_is_platform_hosted($fixed_fields['usr_email'])) {
			return LogicResult::error('That address is a mailbox hosted here, so it cannot be your login email yet: a forgotten-password link would land in an inbox you would be locked out of. Sign up with an outside email address (Gmail, Outlook, etc.). Once you are in, you can add a passkey or authenticator app and then switch your login to a hosted address.', $page_vars);
		}
		else{
			// No one is signed in yet: the sign-up rules above admitted this
			// account, so its rows are written past the model check.
			$user = SystemBase::rule_checked_write(function () use ($fixed_fields) {
				$user = User::CreateCompleteNew($fixed_fields, true, true, $fixed_fields['setcookie']);
				$user->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
				$user->save();
				return $user;
			});
			$_SESSION['terms_accepted'] = true;
		}

		// Fields plugins added to the form act on the new account. Its writes
		// are the sign-up's, admitted by the rules above.
		SystemBase::rule_checked_write(function () use ($user, $input) {
			SignupFieldRegistry::handle($user, $input, SignupFieldRegistry::CONTEXT_REGISTER);
		});

		require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
		SignalBus::dispatch('account.signup', array(
			'user_id'        => $user->key,
			'email'          => $user->get('usr_email'),
			'display_name'   => trim($user->display_name()),
			'source_user_id' => $user->key,
		));

		// The page that sent this visitor to sign in (a Managed site's configure
		// page, a shared chat) is in the same slot the sign-in form reads, and
		// the account is signed in from birth, so the new member lands there.
		$returnurl = $session->get_return();
		$session->clear_return();

		if ($returnurl && SessionControl::is_safe_return($returnurl)) {
			return LogicResult::redirect($returnurl);
		}
		// A core page, never a content page a site may not have (a fresh
		// install has no /page/register-thanks, and /page/ needs Pages on).
		$session->save_message(new DisplayMessage(EmailSender::canSendMail()
				? 'Welcome! We sent you an email with a link to confirm your address; open it when you can (check your spam folder if it is not there in a few minutes).'
				: 'Welcome! Your account is ready.',
			'Account created', '/^\/profile/', DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'profilebox', TRUE));
		return LogicResult::redirect('/profile');

	}
	else {

		$form_fields = $session->get_formfields('register');

		$session->set_formfields_save("register");
	}
	return LogicResult::render($page_vars);
}

/**
 * True when the email's domain is a mailbox domain hosted on this platform
 * (specs/mailbox_security_levels.md § Password reset, Population 2). The mailbox
 * plugin may be absent; treat "no plugin" as "not hosted".
 */
function _register_email_is_platform_hosted(string $email): bool {
	$at = strrpos($email, '@');
	if ($at === false) {
		return false;
	}
	$domain = strtolower(trim(substr($email, $at + 1)));
	if ($domain === '') {
		return false;
	}
	$domain_class = PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php');
	if (!is_file($domain_class)) {
		return false;
	}
	require_once($domain_class);
	if (!class_exists('InboundEmailDomain')) {
		return false;
	}
	try {
		return InboundEmailDomain::isHostedEmailAddress($email);
	} catch (\Throwable $e) {
		// Plugin files ship everywhere but its tables exist only where it has
		// been activated; a missing table means no hosted domains here.
		return false;
	}
}

/**
 * Form builder — single source for the web register form and the JSON form
 * definition (GET /api/v1/form/register). Web-only bot defences (antispam,
 * honeypot, captcha) stay in the web view, not here.
 */
function register_logic_form($formwriter, $user = null, $input = [], string $submit_label = 'Register Now') {
	require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
	$settings = Globalvars::get_instance();

	// A form shown again after a refusal keeps what was typed (never the password).
	$kept = function (string $name) use ($input): string {
		return is_string($input[$name] ?? null) ? trim($input[$name]) : '';
	};
	$formwriter->textinput('usr_first_name', 'First Name:', [
		'maxlength' => 64,
		'required' => true,
		'value' => $kept('usr_first_name'),
	]);
	$formwriter->textinput('usr_last_name', 'Last Name:', [
		'maxlength' => 64,
		'required' => true,
		'value' => $kept('usr_last_name'),
	]);

	$nickname_display = $settings->get_setting('nickname_display_as');
	if ($nickname_display) {
		$formwriter->textinput('usr_nickname', htmlspecialchars($nickname_display) . ':', [
			'maxlength' => 32,
			'value' => $kept('usr_nickname'),
		]);
	}

	$formwriter->textinput('usr_email', 'Email Address:', [
		'type' => 'email',
		'maxlength' => 64,
		'required' => true,
		'value' => $kept('usr_email'),
	]);

	$formwriter->passwordinput('password', 'Choose Password:', [
		'maxlength' => 255,
		'required' => true,
		'validation' => [
			'required' => true,
			'minlength' => 8,
			'messages' => ['minlength' => 'Choose at least 8 characters'],
		],
	]);

	// A form shown again keeps the zone the visitor chose.
	$timezone_options = Address::get_timezone_drop_array($settings->get_setting('default_timezone'));
	$posted_timezone = (string)($input['usr_timezone'] ?? '');
	$formwriter->dropinput('usr_timezone', 'Timezone:', [
		'options' => $timezone_options,
		'value' => isset($timezone_options[$posted_timezone]) ? $posted_timezone : $settings->get_setting('default_timezone'),
	]);

	// The site's own terms and privacy policy, when it names either
	// (terms_url, privacy_url); a site that names neither asks nothing.
	// Labels are plain text — FormWriter escapes every label (docs/formwriter.md
	// § Labels) — so the links are in a line above the box.
	$site_terms = TermsOwed::siteTerms();
	if ($site_terms) {
		echo '<p class="jy-auth-note">Please read ' . TermsOwed::linksHtml($site_terms) . '.</p>';
		$formwriter->checkboxinput('accept_terms', TermsOwed::labelText($site_terms), [
			'value' => 'yes',
			'checked' => !empty($input['accept_terms']),
			'validation' => [
				'required' => true,
				'messages' => ['required' => 'Please tick this box to continue'],
			],
		]);
		// Tells the handler this form asked, so it can refuse an unticked box.
		$formwriter->hiddeninput('terms_asked', '', ['value' => '1']);
	}
	SignupFieldRegistry::render($formwriter, SignupFieldRegistry::CONTEXT_REGISTER, $input);
	$formwriter->checkboxinput('setcookie', 'Keep me logged in', [
		'value' => 'yes',
		'checked' => true,
	]);

	$formwriter->submitbutton('btn_submit', $submit_label);
}

function register_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Create a new user account.',
		'requires_session' => false,
		'mutates'          => true,
		'ai_agent'         => 'confirm',
		'input'            => [
			'usr_email' => ['type' => 'email', 'required' => true, 'label' => 'Email address'],
			'usr_first_name' => ['type' => 'string', 'required' => true, 'label' => 'First name'],
			'usr_last_name' => ['type' => 'string', 'required' => true, 'label' => 'Last name'],
			'password' => ['type' => 'password', 'required' => true, 'label' => 'Password'],
			'setcookie' => ['type' => 'bool', 'required' => false, 'label' => 'Remember me'],
		],
	];
}
?>
