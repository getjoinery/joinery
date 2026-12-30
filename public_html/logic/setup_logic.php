<?php
/**
 * /setup — the first-login setup wizard (specs/setup_wizard.md).
 *
 * A sequential, chrome-less presentation of the SetupSteps registry. Every
 * step mounts an existing ceremony or panel; this logic owns only the shell:
 * step resolution, dismissal, "not now" decisions, and the welcome save.
 *
 * @version 2.28 - an account that owes a new second factor after a recovery sets it up before the wizard goes on
 * @version 2.27 - leaving Joinery's email or unlinking keeps the subscription that goes on paying, for the step to say
 *                 (setup_services_left); a site already managed names the node that manages it
 * @version 2.26 - _setup_mail_sending_state(): what the provider says of the sending domain, for utils/install_mail_provider.php
 * @version 2.25 - beta_permissions_save no longer saves an emergency root access answer: there is none
 * @version 2.24 - the beta_permissions step's Connect saves no box: the step shows its boxes only once the site has asked
 * @version 2.23 - an action is taken only on a step the person is shown: a member could save the sending settings, a
 *                 plugin step's settings, or a site step's Not now (mail_send_save, step_settings_save, decline_step)
 * @version 2.22 - the beta_permissions step's Connect to getjoinery (btn_help_connect): saves the log box and asks
 *                the agent to join services_url; every save that changes the wizard's state also records the
 *                setup progress report (_setup_state_changed, specs/wizard_help_from_getjoinery.md)
 * @version 2.21 - the sign-in security step is passkey only: authenticator codes are set up from the security page
 * @version 2.20 - a failed SMTP test send to a server that never answered says the host may block the port
 *                (SmtpProvider::unansweredPortNote) instead of asking to check the credentials
 * @version 2.19 - the Secure connection step is diagnosed when done too, for the IPv6 record (https_ipv6_box)
 * @version 2.18 - both ways out (Finish later, Go to your site) return to the page the login interrupt took the
 *                 person from (SetupSteps::takeDestination), else /admin, /profile or / as before
 * @version 2.17 - leaving (Finish later, Go to your site) records the steps shown (usr_setup_seen_steps); someone
 *                 who left and has a step never shown to them walks just those steps (SetupSteps::unseenSteps)
 * @version 2.16 - the final checklist releases the login interrupt for the rest of the session, so an owner who
 *                 leaves it by a link rather than "Go to your site" is not sent back; "Go to your site" goes to
 *                 the site's home page (specs/easy_signup_completion.md WP6)
 * @version 2.15 - services_shelf_use joins the forwarded backups actions: getjoinery backup storage from the step
 * @version 2.14 - the backups actions forward only at the backups page's level (its header, 10): the logic no longer checks itself
 * @version 2.14 - beta_permissions_save also records the automatic problem reports answer
 * @version 2.13 - action beta_permissions_save: the Beta permissions step's answer (emergency root access, one-way, and
 *                 log access), written with Setting::put as the Management Node page writes it
 * @version 2.12 - every action, and the DNS box's, runs only on a POST: opening a step changes nothing
 * @version 2.11 - a saved backup target is made the scheduled one by save_target itself; the newest-enabled guess is gone
 * @version 2.10 - the Calendar step's protection level (action calendar_level)
 * @version 2.9.1
 * @changelog 2.9.1 - services_disconnect releases both services, mail and shelf
 * @changelog 2.11 - mail_address_save takes the name alone and adds the site's domain
 * @changelog 2.10 - mail_address_save: on a site whose email was set up for it, the owner picks
 *   the address it sends from and receives at (hosting_purchase_walkthrough_test Q7)
 * @changelog 2.9 - services_connect / services_disconnect link this site to a getjoinery
 *   account; "It arrived" releases a getjoinery mail service the site no longer sends
 *   through (specs/services_phase2_platform.md §4, §9, E8)
 * @version 2.8
 * @changelog 2.8 - action=leave ("Go to your site" on the final checklist)
 *   records usr_setup_reviewed_time so the login interrupt stops; skipped
 *   steps stay in the header pill.
 * @version 2.7
 * @changelog 2.7 - The email step's provider registration and DNS publish are
 *   two functions (_setup_mail_register, _setup_mail_publish) the wizard's
 *   POSTs and utils/install_mail_provider.php both call, so an installer that
 *   holds the sending key runs the same ceremony the wizard does.
 * @version 2.6
 * @changelog 2.6 - the Secure connection screen mounts the DNS publish box for
 *   the site's own address record (setup_https_dns_plan); its dns_action
 *   posts are handled here before anything renders.
 * @version 2.5
 * @changelog 2.5 - the wizard redirects to the forced password change and the terms
 *   page before rendering, as check_permission() would for any other page.
 * @version 2.4
 * @changelog 2.3 - backup_task_activate and the run_backup / save_recovery_key
 *   forwarding are gone with the wizard's section 3 and by-hand fold; the
 *   backups step posts only target actions and the unproven-state forms.
 * @version 2.2
 * @changelog 2.2 - Nightly backups turn themselves on (BackupNightly) when the
 *   target and the proven key both exist; backup_task_activate remains only as
 *   the fallback switch.
 * @version 2.1
 * @changelog 2.1 - mail_send_move refuses a lived-in domain
 *   (DnsRelocation::foreignUse) — the same rule that hides the offer on the
 *   page holds when the POST arrives anyway.
 * @version 2.0
 * @changelog 2.0 - Email is one step, sending and receiving: the save also
 *   provisions the owner's mailbox from the From address (domain row, store
 *   alias, grant — the one address question is the whole consent), the DNS
 *   actions publish the FULL mail plan (MX and the receiving stack included),
 *   and Refresh re-grades the receiving domain's verdict alongside the
 *   provider check. The separate receiving step no longer exists.
 * @changelog 1.9 - A successful move persists as dns_move_pending (domain,
 *   target, nameservers, copied records) so the handover survives reloads
 *   while delegation propagates; mail_send_move_cancel forgets it.
 * @changelog 1.8 - mail_send_move runs the guided DNS move: seeds the chosen
 *   open-API host's zone (deployment records + what the domain visibly
 *   answers) before the operator's one nameserver change, via DnsRelocation.
 * @changelog 1.7 - Save and register also ensure the mailbox receiving-domain
 *   row exists (domain only, no alias, no MX) — authority is what lets the
 *   Direct signing identity mint, which puts the two Joinery Direct records
 *   into the sending step's DNS plan.
 * @changelog 1.6 - The sending step does the provider's dashboard errand
 *   itself: mail_send_save derives mailgun_domain from the From address and
 *   registers it at the provider (SendingDomainRegistrar); new actions
 *   mail_send_register / mail_send_verify / mail_send_publish drive the DNS
 *   stage — publish writes the sendingDnsPlan() records APPLY_ADDITIVE
 *   through a DNS driver with a credential used once and never stored.
 * @changelog 1.5 - mail_send_save maps the wizard's single From question
 *   (wizard_from_address) to defaultemail and defaults an empty
 *   defaultemailname to the owner's name.
 * @changelog 1.4 - Runs the HTTPS step's diagnosis server-side when that step
 *   is on screen: the step exists because the site is on plain HTTP, where the
 *   API face correctly refuses to answer — so the page cannot fetch it itself.
 */

function setup_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/SetupSteps.php'));

	$session = SessionControl::get_instance();
	if (!$session->is_logged_in()) {
		return LogicResult::redirect('/login');
	}
	// The wizard stands behind the same three gates every page does (the ones
	// SessionControl::check_permission() applies, in its order): a forced
	// password change, the terms, and the new second factor an account owes
	// after a recovery. It never calls check_permission itself,
	// so it says so here.
	if ($session->must_change_password()) {
		return LogicResult::redirect('/change-password-required');
	}
	if ($session->must_accept_terms()) {
		return LogicResult::redirect('/terms-accept');
	}
	if ($session->must_enroll_after_recovery()) {
		return LogicResult::redirect('/profile/security?msgtext=' . urlencode(DnsRecovery::enrolMessage($session->get_user())));
	}
	$settings = Globalvars::get_instance();
	$viewer = SetupSteps::viewerUser();
	if (!$viewer || !$viewer->key) {
		return LogicResult::redirect('/login');
	}
	$permission = (int)$session->get_permission();
	$steps = SetupSteps::stepsForViewer($permission, $viewer);
	if (!$steps) {
		return LogicResult::redirect('/');
	}
	$shown_keys = array_map(function ($s) { return $s['key']; }, $steps);
	// Someone who left the wizard and is back for steps never shown to them
	// walks just those, unless they asked for another step by name (the
	// header pill, a link from a page that needs one).
	if (SetupSteps::leftWizard($viewer)) {
		$unseen = SetupSteps::unseenSteps($viewer, $permission);
		$unseen_keys = array_map(function ($s) { return $s['key']; }, $unseen);
		$asked = (string)($input['step'] ?? ($input['step_key'] ?? ''));
		if ($unseen && ($asked === '' || $asked === 'done' || in_array($asked, $unseen_keys, true))) {
			$steps = $unseen;
		}
	}

	$error = '';
	// Every action here is a button (POST); opening a step is a GET and changes
	// nothing a person asked for.
	$action = LibraryFunctions::isFormSubmission() ? (string)($input['action'] ?? '') : '';

	// An action is taken only on a step this person is shown: a site step is
	// the owner's, and a step whose feature is off is nobody's. The step is
	// the action's own, or the one step_key names where one action serves
	// every step. An action for another step is dropped and the page renders.
	$action_step = array(
		'welcome_save' => 'welcome',
		'decline_step' => (string)($input['step_key'] ?? ''),
		'step_settings_save' => (string)($input['step_key'] ?? ''),
		'calendar_import' => 'calendar', 'calendar_level' => 'calendar', 'calendar_prefs' => 'calendar',
		'mail_send_save' => 'mail_send', 'mail_send_test' => 'mail_send', 'mail_send_confirm' => 'mail_send',
	);
	if (isset($action_step[$action]) && !in_array($action_step[$action], $shown_keys, true)) {
		$action = '';
	}

	// The Secure connection screen's DNS publish box: the site's own address
	// record, written through the domain's DNS host. The box's actions arrive
	// as dns_action; the plan is built only when one does.
	if (!empty($input['dns_action']) && (string)($input['step'] ?? '') === 'https' && Access::decide(10, $session)) {
		require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
		require_once(PathHelper::getIncludePath('logic/setup_https_check_logic.php'));
		$dns_redirect = DnsPublishBox::handle($input, 'setup_https_dns_plan', '/setup?step=https');
		if ($dns_redirect !== null) {
			return $dns_redirect;
		}
	}

	// "Finish later" — the one thing dismissal stores (honest friction: the
	// dialog listed what is outstanding and required the checkbox).
	if ($action === 'dismiss') {
		if (empty($input['understand'])) {
			$error = 'Check "I understand" to finish later.';
		} else {
			$viewer->set('usr_setup_dismissed_time', gmdate('Y-m-d H:i:s'));
			SetupSteps::recordSeen($viewer, $permission);
			$viewer->save();
			_setup_state_changed();
			return LogicResult::redirect(SetupSteps::takeDestination(Access::permits(10, $session) ? '/admin' : '/profile'));
		}
	}

	// "Go to your site" from the final checklist. The owner has seen every
	// step, so the login interrupt stops; what they skipped stays counted in
	// the header pill until it is done.
	if ($action === 'leave') {
		if (!$viewer->get('usr_setup_reviewed_time')) {
			$viewer->set('usr_setup_reviewed_time', gmdate('Y-m-d H:i:s'));
		}
		SetupSteps::recordSeen($viewer, $permission);
		$viewer->save();
		_setup_state_changed();
		return LogicResult::redirect(SetupSteps::takeDestination('/'));
	}

	// "Not now" on an optional step: records a decision, never completion.
	// Only steps that declare a decision scope accept one, and the step's own
	// can_decline predicate is asked here, server-side — a refused decline
	// re-renders the step rather than settling it.
	if ($action === 'decline_step') {
		$key = (string)($input['step_key'] ?? '');
		$step = SetupSteps::get($key);
		if ($step && !empty($step['decision'])) {
			if (SetupSteps::canDecline($step, $viewer)) {
				$user_id = ($step['decision'] === 'user') ? (int)$viewer->key : NULL;
				SetupSteps::recordDecision($key, $user_id);
				_setup_state_changed();
				return LogicResult::redirect('/setup?step=' . urlencode(_setup_next_key($steps, $key)));
			}
			$error = "This step can't be skipped — your account is able to complete it.";
		} else {
			return LogicResult::redirect('/setup');
		}
	}

	// Welcome: name + timezone, and the site name for the owner.
	if ($action === 'welcome_save') {
		$first = strip_tags(trim((string)($input['usr_first_name'] ?? '')));
		$last = strip_tags(trim((string)($input['usr_last_name'] ?? '')));
		$tz = LibraryFunctions::time_zone_name($input['usr_timezone'] ?? '');
		if ($first === '') {
			$error = 'Enter your name.';
		} elseif ($tz === '') {
			$error = 'Choose a valid timezone.';
		}
		if ($error === '') {
			$viewer->set('usr_first_name', $first);
			if ($last !== '') {
				$viewer->set('usr_last_name', $last);
			}
			$viewer->set('usr_timezone', $tz);
			$viewer->save();
			$session->set_timezone($tz);
			if (Access::permits(10, $session)) {
				require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
				$site_name = trim((string)(SettingsWriter::posted($input)['site_name'] ?? ''));   // never the page's address
				if ($site_name !== '') {
					require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
					$write = SettingsWriter::write(array('site_name' => $site_name), array(
						'page' => 'setup',
						'source' => 'core',
						'names' => array('site_name'),
					));
					if (!empty($write['errors'])) {
						$error = reset($write['errors'])[0] ?? 'The site name could not be saved.';
					}
				}
			}
		}
		if ($error === '') {
			_setup_state_changed();
			return LogicResult::redirect('/setup?step=' . urlencode(_setup_next_key($steps, 'welcome')));
		}
	}

	// Help from Joinery (the beta_permissions step): managed settings, which the generic settings save
	// refuses, so the step has its own action (BetaPermissions holds the
	// rules).
	if ($action === 'beta_permissions_save' && Access::decide(10, $session)) {
		require_once(PathHelper::getIncludePath('includes/BetaPermissions.php'));
		// Connect to getjoinery (specs/wizard_help_from_getjoinery.md): asks the
		// agent to join services_url, the request the Management Node page
		// makes. It saves and answers nothing on the step; the step then shows
		// its boxes for Save and continue.
		if (!empty($input['btn_help_connect'])) {
			$state = BetaPermissions::join_state();
			if (HostedPlanNotice::hostedHere()) {
				$error = BetaPermissions::manager_name() . ' already manages this site.';
			} elseif (in_array((string)($state['status'] ?? ''), array('connected', 'pending'), true)) {
				$error = 'This site is already connected or connecting. See the Management Node page.';
			} else {
				$refusal = BetaPermissions::ask_to_join((string)$settings->get_setting('services_url'));
				if ($refusal !== null) {
					$error = 'getjoinery\'s address on this site (services_url) cannot be used: ' . $refusal;
				} else {
					_setup_state_changed();
					return LogicResult::redirect('/setup?step=beta_permissions');
				}
			}
		}
		if ($error === '' && empty($input['btn_help_connect'])) {
			BetaPermissions::set_log_access(!empty($input['allow_log_access']));
			Setting::put('problem_reports_auto_send', !empty($input['allow_auto_reports']) ? '1' : '0');
			SetupSteps::recordDecision('beta_permissions', NULL);
			_setup_state_changed();
			return LogicResult::redirect('/setup?step=' . urlencode(_setup_next_key($steps, 'beta_permissions')));
		}
	}

	// Backups: the wizard submits the backups page's own actions — including
	// the RecoveryKeySetupPanel's unproven-state forms — and this forwards
	// them whole, to whoever may open the backups page (its header, which the
	// router asks of the page and nothing asks here); return_to bounces its
	// redirect back here.
	$backup_actions = array('save_target', 'test_target', 'services_shelf_use',
		'verify_recovery_key', 'clear_recovery_key');
	if (in_array($action, $backup_actions, true)
			&& Access::decide(AdminPageAccess::levelForFile('adm/admin_backups.php'), $session)) {
		require_once(PathHelper::getIncludePath('adm/logic/admin_backups_logic.php'));
		$result = admin_backups_logic(array_merge($input, array('return_to' => '/setup')));
		// A first target becomes the scheduled one inside save_target itself,
		// named by the save that made it.
		_setup_state_changed();
		return $result;
	}

	// Generic declared-settings save for steps that declare their own
	// allow-list (settings_source + settings_names on the step definition) —
	// the plugin that owns the settings owns the list.
	if ($action === 'step_settings_save') {
		$key = (string)($input['step_key'] ?? '');
		$step = SetupSteps::get($key);
		if ($step && !empty($step['settings_source']) && !empty($step['settings_names'])) {
			require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
			$write = SettingsWriter::write($input, array(
				'page' => 'setup',
				'source' => (string)$step['settings_source'],
				'names' => (array)$step['settings_names'],
			));
			if (!empty($write['errors'])) {
				$first = reset($write['errors']);
				$error = is_array($first) ? (string)reset($first) : (string)$first;
			} else {
				_setup_state_changed();
				return LogicResult::redirect('/setup?step=' . urlencode($key) . '&saved=1');
			}
		}
	}

	// Calendar: the .ics import (the same IcsImporter path the calendar page
	// uses) and the reminder preferences (forwarded to the calendar_settings
	// action — one ceremony, two mounts).
	$calendar_import_summary = null;
	if ($action === 'calendar_import') {
		require_once(PathHelper::getIncludePath('includes/calendar/IcsImporter.php'));
		require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
		$tmp = (string)($_FILES['ics_file']['tmp_name'] ?? '');
		if (empty($_FILES['ics_file']) || $tmp === '' || !is_uploaded_file($tmp)) {
			$error = 'Choose an .ics file to import.';
		} elseif ($_FILES['ics_file']['error'] !== UPLOAD_ERR_OK) {
			$error = 'The file could not be uploaded. Please try again.';
		} elseif ($_FILES['ics_file']['size'] > 5 * 1024 * 1024) {
			$error = 'That file is too large (the limit is 5 MB).';
		} else {
			$contents = file_get_contents($tmp);
			if ($contents === false || stripos($contents, 'BEGIN:VCALENDAR') === false) {
				$error = 'That does not look like a calendar (.ics) file.';
			} else {
				$parsed = IcsImporter::parse($contents);
				$calendar_import_summary = IcsImporter::import($parsed,
					CalendarSubject::user((int)$viewer->key), $session->get_timezone());
				_setup_state_changed();
			}
		}
	}

	// The calendar's protection level: the same change the settings page makes
	// (calendar_level_change), run here as a form post. A fresh calendar asks
	// no step-up; one with entries follows every rule the action applies. The
	// step stays open afterwards so the import lands under the chosen level.
	$calendar_level_saved = false;
	if ($action === 'calendar_level') {
		require_once(PathHelper::getIncludePath('logic/calendar_level_change_logic.php'));
		$lvl = calendar_level_change_logic(array('level' => (string)($input['protection_level'] ?? '')));
		if ($lvl->error) {
			if (!empty($lvl->data['requires_stepup'])) {
				return SessionControl::stepup_redirect('/setup?step=calendar');
			}
			$error = $lvl->error;
		} else {
			$calendar_level_saved = true;
			_setup_state_changed();
		}
	}

	if ($action === 'calendar_prefs') {
		require_once(PathHelper::getThemeFilePath('calendar_settings_logic.php', 'logic'));
		$cal = calendar_settings_logic(array_merge($input, array('action' => 'save')));
		if ($cal->error) {
			$error = $cal->error;
		} else {
			_setup_state_changed();
			return LogicResult::redirect('/setup?step=' . urlencode(_setup_next_key($steps, 'calendar')));
		}
	}

	// Joinery-run services: Connect starts the link (a POST minting the
	// single-use state, then the operator's authorise page); Disconnect
	// deactivates this site's key there and forgets the pair here. Both
	// are the owner's acts (specs/services_phase2_platform.md §4).
	if ($action === 'services_connect' && Access::decide(10, $session)) {
		try {
			return LogicResult::redirect(ServicesClient::connectUrl((string)($input['step'] ?? 'mail_send')));
		} catch (\Throwable $e) {
			$error = $e->getMessage();
		}
	}
	if ($action === 'services_disconnect' && Access::decide(10, $session)) {
		$shelf_target = ServicesClient::serviceTarget();
		if (ServicesClient::mailEnrolled()) {
			$error = 'This site still sends its email through getjoinery. Switch to your own provider first; the release happens when the new one is proven.';
		} elseif ($shelf_target !== null && $shelf_target->get('bkt_enabled')
				&& (int)Globalvars::get_instance()->get_setting('backup_target_id') === (int)$shelf_target->key) {
			$error = 'This site\'s backups still go to getjoinery backup storage. Choose storage of your own on the Backups page first.';
		} else {
			$_SESSION['setup_services_left'] = _setup_services_disconnect();
			ServicesClient::clearConnection();
			_setup_state_changed();
			return LogicResult::redirect('/setup?step=' . urlencode((string)($input['step'] ?? 'mail_send')));
		}
	}

	// Sending email: the same declared settings the email settings page
	// writes, validated first exactly as that page does.
	if ($action === 'mail_send_save') {
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
		require_once(PathHelper::getIncludePath('includes/SettingsFieldRenderer.php'));
		// The wizard asks one question about the From identity — the address —
		// and derives the rest: defaultemail comes from the answer, and an
		// empty defaultemailname defaults to the owner's name (site name for a
		// nameless account). Both stay editable on the email settings page.
		$from_address = trim((string)($input['wizard_from_address'] ?? ''));
		if ($from_address !== '') {
			$input['defaultemail'] = $from_address;
			if (trim((string)$settings->get_setting('defaultemailname')) === '') {
				$from_name = trim(trim((string)$viewer->get('usr_first_name')) . ' ' . trim((string)$viewer->get('usr_last_name')));
				if ($from_name === '') {
					$from_name = trim((string)$settings->get_setting('site_name'));
				}
				if ($from_name !== '') {
					$input['defaultemailname'] = $from_name;
				}
			}
		}
		// Credentials arrive in this same POST, so write first, then validate
		// the chosen service against what was just saved.
		$service = trim((string)($input['email_service'] ?? ''));
		// The Mailgun sending domain is the From address's domain — the wizard
		// asks no separate question for it.
		if ($service === 'mailgun' && $from_address !== '' && strrpos($from_address, '@') !== false) {
			$input['mailgun_domain'] = strtolower(rtrim(substr($from_address, strrpos($from_address, '@') + 1), '.'));
		}
		$names = array('email_service', 'defaultemail', 'defaultemailname');
		foreach (EmailSender::getDiscoveredProviders() as $provider_key => $provider_class) {
			$names = array_merge($names, SettingsFieldRenderer::namesFor('email_provider_' . $provider_key, 'core'));
		}
		$write = SettingsWriter::write($input, array(
			'page' => 'setup',
			'source' => 'core',
			'names' => $names,
		));
		$reg = null;
		if (!empty($write['errors'])) {
			$first = reset($write['errors']);
			$error = is_array($first) ? (string)reset($first) : (string)$first;
		} elseif ($service === ServicesClient::MAIL_SERVICE_KEY) {
			// getjoinery's service is configured BY registering: the enrol
			// call answers the send values, so it runs before validation, and
			// a site that is not entitled is told the operator's sentence.
			$reg = _setup_mail_register($viewer, $service);
			if ($reg['registered'] === false) {
				$error = $reg['register_error'] !== '' ? $reg['register_error']
					: 'getjoinery could not set up email for this site.';
			}
		}
		if ($error === '' && $service !== '') {
			$validation = EmailSender::validateService($service);
			if (empty($validation['valid'])) {
				$error = 'That service is not fully configured: ' . implode(', ', $validation['errors'] ?? array());
			}
		}
		if ($error === '') {
			if ($reg === null) {
				$reg = _setup_mail_register($viewer, $service);
			}
			if ($reg['registered'] !== null) {
				$_SESSION['setup_mail_send_result'] = array(
					'registered' => $reg['registered'],
					'register_error' => $reg['register_error'],
					'publish_summary' => '', 'publish_error' => '', 'checked_state' => '',
				);
			}
			_setup_state_changed();
			return LogicResult::redirect('/setup?step=mail_send');
		}
	}

	// A site whose email was set up for it (a hosted site, by its management
	// node) was never asked the wizard's one address question: it sends from a
	// placeholder nobody chose and has no mailbox for replies to land in. The
	// owner picks their address here; it becomes the From address and their
	// mailbox. The domain stays the one email was set up for.
	if ($action === 'mail_address_save' && Access::decide(10, $session)) {
		require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
		$address = strtolower(trim((string)($input['wizard_from_address'] ?? '')));
		$current = strtolower(trim((string)$settings->get_setting('defaultemail')));
		$domain = strrpos($current, '@') !== false ? substr($current, strrpos($current, '@') + 1) : '';
		// Just the name is enough: the domain is the one already on the page.
		if ($address !== '' && strpos($address, '@') === false && $domain !== '') {
			$address .= '@' . $domain;
		}
		if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
			$error = 'That does not look like an email address.';
		} elseif ($domain !== '' && substr($address, strrpos($address, '@') + 1) !== $domain) {
			$error = 'Use an address at ' . $domain . ': that is the domain this site\'s email is set up for.';
		} else {
			$fields = array('defaultemail' => $address);
			$owner_name = trim(trim((string)$viewer->get('usr_first_name')) . ' ' . trim((string)$viewer->get('usr_last_name')));
			if ($owner_name !== '') {
				$fields['defaultemailname'] = $owner_name;
			}
			$write = SettingsWriter::write($fields, array('page' => 'setup', 'source' => 'core', 'names' => array_keys($fields)));
			if (!empty($write['errors'])) {
				$first = reset($write['errors']);
				$error = is_array($first) ? (string)reset($first) : (string)$first;
			} else {
				_setup_ensure_receiving_mailbox($viewer);
				_setup_state_changed();
				return LogicResult::redirect('/setup?step=mail_send');
			}
		}
	}

	// The sending step's DNS stage: three buttons against the From domain.
	// Register re-runs the provider-side registration; verify asks the
	// provider to re-check DNS now; publish writes the sending records through
	// a DNS driver with a credential used once and never stored. State is
	// always re-derived on render — nothing here trusts the POST beyond which
	// button was pressed.
	if (in_array($action, array('mail_send_register', 'mail_send_verify', 'mail_send_publish',
			'mail_send_move', 'mail_send_move_cancel'), true) && Access::decide(10, $session)) {
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		$notice = array('registered' => null, 'register_error' => '',
			'publish_summary' => '', 'publish_error' => '', 'checked_state' => '', 'move' => null);
		$sending_domain = _setup_sending_domain();
		$service = EmailSender::activeServiceKey();
		$provider_class = ($service !== '') ? (EmailSender::getDiscoveredProviders()[$service] ?? null) : null;
		$registrar = $provider_class !== null
			&& in_array('SendingDomainRegistrar', class_implements($provider_class) ?: array(), true);
		if ($sending_domain === '' || !$registrar) {
			return LogicResult::redirect('/setup?step=mail_send');
		}

		// Idempotent, and cheap once the rows exist — run for every button so
		// a site that reached this stage without a wizard save (or before this
		// code existed) still gains the mailbox and, with it, the Direct
		// records on its next press.
		_setup_ensure_receiving_mailbox($viewer);

		if ($action === 'mail_send_register') {
			$reg = $provider_class::createSendingDomain($sending_domain);
			$notice['registered'] = (($reg['status'] ?? '') === 'ok');
			$notice['register_error'] = (string)($reg['error'] ?? '');
		}

		if ($action === 'mail_send_verify') {
			$notice['checked_state'] = is_callable(array($provider_class, 'verifySendingDomain'))
				? (string)$provider_class::verifySendingDomain($sending_domain)
				: (string)$provider_class::getSendingDomainState($sending_domain);
			// One Refresh answers for the whole step: the receiving verdict
			// (MX and friends) is re-graded now, not left to the daily pass.
			_setup_refresh_receiving_verdict($sending_domain);
		}

		if ($action === 'mail_send_publish') {
			if (!class_exists('InboundEmailSetupCheck')) {
				$notice['publish_error'] = 'Publishing needs the mailbox plugin — add the records at your DNS host instead.';
			} else {
				$plan = _setup_wizard_dns_plan($sending_domain);
				if ($plan === null || $plan->isEmpty()) {
					$notice['publish_error'] = 'No records to publish yet — press Refresh and try again.';
				} else {
					require_once(PathHelper::getIncludePath('includes/dns/DnsDriverRegistry.php'));
					require_once(PathHelper::getIncludePath('includes/dns/DnsReconciler.php'));
					$driver_class = DnsDriverRegistry::get(trim((string)($input['dns_provider'] ?? '')));
					if ($driver_class === null) {
						$notice['publish_error'] = 'Choose a DNS provider to publish the records.';
					} elseif ($driver_class::credentialMode() !== DnsProvider::CREDENTIAL_API) {
						$notice['publish_error'] = $driver_class::getLabel()
							. ' publishes through a sign-in consent flow — use the mail Setup tab for that, or add the records yourself.';
					} else {
						$credential = array('account_id' => trim((string)($input['dns_account'] ?? '')));
						$missing = false;
						foreach ($driver_class::credentialFields() as $field => $spec) {
							$credential[$field] = trim((string)($input['dns_cred_' . $field] ?? ''));
							if ($credential[$field] === '' && empty($spec['optional'])
									&& $field !== 'session_token' && $field !== 'client_ip') {
								$missing = true;
							}
						}
						// A credential the installer kept for this one publish
						// stands in for a blank form — and is deleted before it
						// is used, so no outcome can leave it behind.
						if ($missing) {
							$install_cred = DnsInstallCredential::stored();
							if ($install_cred !== null && DnsDriverRegistry::get($install_cred['driver']) === $driver_class) {
								$credential = array_merge($credential, $install_cred['credential']);
								$missing = false;
								DnsInstallCredential::consume();
							}
							unset($install_cred);
						}
						if ($missing) {
							$notice['publish_error'] = 'Enter the ' . $driver_class::getLabel() . ' credential to publish.';
						} else {
							$published = _setup_mail_publish($driver_class, $credential, $plan, $sending_domain, $provider_class);
							unset($credential);   // the only copy, gone before the response is built
							$notice['publish_summary'] = $published['summary'];
							$notice['publish_error'] = $published['error'];
							$notice['checked_state'] = $published['checked_state'];
						}
					}
				}
			}
		}

		// The guided move to an open-API DNS host: create and seed the
		// destination zone — the deployment's records plus everything the
		// domain visibly answers — BEFORE the operator's one manual step, the
		// nameserver change at their registrar. Idempotent; the credential
		// lives inside this request only.
		if ($action === 'mail_send_move') {
			require_once(PathHelper::getIncludePath('includes/dns/DnsRelocation.php'));
			$targets = DnsRelocation::targets();
			$target = trim((string)($input['dns_move_target'] ?? ''));
			if (!isset($targets[$target])) {
				$notice['move'] = array('error' => 'Choose where your DNS should live.');
			} else {
				$target_class = $targets[$target];
				$credential = array('account_id' => '');
				$missing = false;
				foreach ($target_class::credentialFields() as $field => $spec) {
					$credential[$field] = trim((string)($input['move_cred_' . $field] ?? ''));
					if ($credential[$field] === '' && empty($spec['optional'])
							&& $field !== 'session_token' && $field !== 'client_ip') {
						$missing = true;
					}
				}
				if ($missing) {
					$notice['move'] = array('error' => 'Enter the ' . $target_class::getLabel()
						. ' credential to set up your DNS there.');
				} elseif (($setup_foreign = DnsRelocation::foreignUse($sending_domain,
						_setup_wizard_dns_plan($sending_domain))) !== '') {
					// The page hides the offer for a lived-in domain; a POST
					// that arrives anyway (a stale page, a changed domain) is
					// refused for the same reason it was hidden.
					$notice['move'] = array('error' => 'Moving this domain\'s DNS is not offered: '
						. $setup_foreign . '. Add the records by hand instead — a move cannot see '
						. 'records on names it does not know about, and would leave them behind.');
				} else {
					$own_plan = _setup_wizard_dns_plan($sending_domain)
						?? new DnsRecordPlan($sending_domain, 'setup_wizard');
					$move = DnsRelocation::seed($target_class, $credential, $sending_domain, $own_plan);
					unset($credential);   // the only copy, gone before the response is built
					$move['target'] = $target;
					$move['target_label'] = $target_class::getLabel();
					$notice['move'] = $move;
					if (($move['error'] ?? '') === '') {
						// The move now outlives this page load: delegation takes
						// hours to days, so the handover face must survive every
						// reload until the domain's NS records answer from the
						// target (the dns stage clears this when they do) or the
						// operator cancels. Nothing here is secret — it is the
						// same record data the manual tab prints.
						Setting::put('dns_move_pending', json_encode(array(
							'domain'       => $sending_domain,
							'target'       => $target,
							'target_label' => $target_class::getLabel(),
							'nameservers'  => $move['nameservers'],
							'copied'       => $move['copied'],
							'summary'      => $move['summary'],
							'time'         => gmdate('Y-m-d H:i:s'),
						)));
					}
				}
			}
		}

		// The operator changed their mind mid-move: forget the pending state
		// and the dns stage asks its question fresh. The seeded zone stays at
		// the destination — records at a host nothing delegates to are inert.
		if ($action === 'mail_send_move_cancel') {
			Setting::put('dns_move_pending', '');
		}

		$_SESSION['setup_mail_send_result'] = $notice;
		_setup_state_changed();
		return LogicResult::redirect('/setup?step=mail_send');
	}

	// Test send goes to the acting user; success is recorded only when they
	// confirm it arrived — provider acceptance is not delivery.
	if ($action === 'mail_send_test') {
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		$blocker = EmailSender::transactionalSendBlocker();
		if ($blocker !== null) {
			$error = $blocker;
		} elseif ((string)$settings->get_setting('email_dry_run') === '1') {
			$error = 'Email dry-run mode is on (Settings → Email), so nothing can really send.';
		} else {
			$to = (string)$viewer->get('usr_email');
			// A failed send is this step's expected weather, not an exceptional
			// condition — a throw here must land as the step's error, never
			// escape the view (an escaped exception renders as the 404 page).
			try {
				$ok = EmailSender::quickSend($to, 'Test: your site can send email',
					"This is the setup wizard's test message. If you are reading it, sending works — go back and press \"It arrived\".");
			} catch (Throwable $e) {
				$ok = false;
				$error = 'The test send failed: ' . $e->getMessage();
			}
			if ($ok) {
				return LogicResult::redirect('/setup?step=mail_send&sent=1');
			}
			if ($error === '' && (string)$settings->get_setting('email_service') === SmtpProvider::getKey()) {
				$port_note = SmtpProvider::unansweredPortNote((string)$settings->get_setting('smtp_host'),
					(int)($settings->get_setting('smtp_port') ?: 25));
				if ($port_note !== null) {
					$error = 'The test send failed. ' . $port_note;
				}
			}
			if ($error === '') {
				$error = 'The test send failed — check the provider credentials and try again.';
			}
		}
	}

	if ($action === 'mail_send_confirm') {
		require_once(PathHelper::getIncludePath('data/settings_class.php'));
		Setting::put('email_test_send_last_success', gmdate('Y-m-d H:i:s'));
		// The switch-over (specs/services_phase2_platform.md §9, E8): the new
		// provider is proven, so a getjoinery mail service this site still
		// holds is released now — its subaccount closed on the plane, its
		// dead credential cleared here when it no longer drives the send
		// path — and the records the plane published are listed to remove.
		$_SESSION['setup_services_released'] = _setup_services_release_mail_if_switched();
		_setup_state_changed();
		return LogicResult::redirect('/setup?step=mail_send');
	}

	// Live statuses for every step in scope, plus the steps that are green
	// only because the viewer answered "not now" — those still render their
	// controls, so the choice can be changed in place.
	$statuses = array();
	$declined = array();
	foreach ($steps as $step) {
		$statuses[$step['key']] = SetupSteps::statusFor($step, $viewer);
		$declined[$step['key']] = SetupSteps::isDeclinedOnly($step, $viewer);
	}

	// Current step: an explicit ?step= wins ('done' is the final checklist);
	// otherwise the first non-green step, auto-advancing past finished ones.
	$keys = array_map(function ($s) { return $s['key']; }, $steps);
	$requested = (string)($input['step'] ?? '');
	$current_key = '';
	if ($requested === 'done') {
		$current_key = 'done';
	} elseif ($requested !== '' && in_array($requested, $keys, true)) {
		$current_key = $requested;
	} else {
		foreach ($steps as $step) {
			if ($statuses[$step['key']] !== SetupSteps::STATUS_GREEN) {
				$current_key = $step['key'];
				break;
			}
		}
		if ($current_key === '') {
			$current_key = 'done';
		}
	}

	$current_index = ($current_key === 'done') ? count($keys) : (int)array_search($current_key, $keys, true);

	// The HTTPS step's live diagnosis (DNS, TLS probe, retry-timer state) —
	// run only when its panel will actually render, since the checks talk to
	// the network and take a few seconds. "Check again" is simply a reload of
	// this page: every render re-runs the checks fresh.
	$https_diagnosis = null;
	if ($current_key === 'https' && Access::permits(10, $session)) {
		require_once(PathHelper::getIncludePath('logic/setup_https_check_logic.php'));
		$https_diagnosis = setup_https_diagnose();
	}
	// The publish box for that screen: offered when the name does not point
	// here yet and is not in use elsewhere. Rendering is credential-free; the
	// box reads live DNS and, on dns_show, the diff.
	$https_dns_box = null;
	if (is_array($https_diagnosis) && !empty($https_diagnosis['applicable']) && empty($https_diagnosis['dns_match'])) {
		$https_plan = setup_https_address_plan((string)$https_diagnosis['domain'],
			(array)$https_diagnosis['dns_a'], (array)$https_diagnosis['dns_aaaa'],
			(string)$https_diagnosis['server_ip4'], (string)$https_diagnosis['server_ip6']);
		if ($https_plan !== null) {
			require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
			$https_dns_box = DnsPublishBox::build($https_plan, $input, '/setup?step=https');
		}
	}
	// Once the name points here, the IPv6 record it may still lack: offered
	// on the done step, optional (the site works without it).
	$https_ipv6_box = null;
	$https_ipv6_plan = is_array($https_diagnosis) ? setup_https_ipv6_plan($https_diagnosis) : null;
	if ($https_ipv6_plan !== null) {
		require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
		$https_ipv6_box = DnsPublishBox::build($https_ipv6_plan, $input, '/setup?step=https');
	}

	// The done screen surfaces the scheduled-task heartbeat only when it is
	// broken — imports, reminders, and backups all silently stall without it.
	$heartbeat_warning = '';
	if ($current_key === 'done') {
		// The owner has now seen every step. Only "Go to your site" records
		// that (a page view writes nothing), but leaving by any other link
		// must not land them back here for the rest of this visit.
		$_SESSION[SetupSteps::SESSION_CLEAR] = 1;
		$last_tick = (string)$settings->get_setting('scheduled_tasks_last_cron_run');
		$stale = true;
		if ($last_tick !== '') {
			$stale = (time() - strtotime($last_tick . ' UTC')) > 1800;
		}
		if ($stale) {
			$heartbeat_warning = 'The background task runner has not ticked in over 30 minutes. '
				. 'Imports, email reminders, and backups will not run until it does — check the cron setup on the server.';
		}
	}

	return LogicResult::render(array(
		'session' => $session,
		'settings' => $settings,
		'viewer' => $viewer,
		'permission' => $permission,
		'steps' => $steps,
		'statuses' => $statuses,
		'declined' => $declined,
		'current_key' => $current_key,
		'current_index' => $current_index,
		'total' => count($keys),
		'error' => $error,
		'heartbeat_warning' => $heartbeat_warning,
		'calendar_import_summary' => $calendar_import_summary,
		'calendar_level_saved'    => $calendar_level_saved,
		'https_diagnosis' => $https_diagnosis,
		'https_dns_box' => $https_dns_box,
		'https_ipv6_box' => $https_ipv6_box,
	));
}

/** The key of the step after $after_key in flow order, or 'done'. */
/**
 * Ensure the mailbox plugin's receiving-domain row exists for the sending
 * domain (idempotent, domain only — no alias, no MX record, so where the
 * domain's mail arrives does not move). The row is what makes this deployment
 * authoritative for the domain, which is what lets a Joinery Direct signing
 * identity be minted, which is what puts the two Direct records (SRV +
 * signing key) into the sending step's DNS plan — the operator hands over a
 * DNS credential once, so those ride along. Without the mailbox plugin this
 * quietly does nothing.
 */
function _setup_ensure_receiving_domain(string $domain): void {
	if ($domain === '' || !class_exists('InboundEmailDomain')) {
		return;
	}
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/provisioning.php'));
	$result = mailbox_provision_domain($domain);
	if (!empty($result['error'])) {
		error_log('setup_logic: could not ensure receiving domain ' . $domain . ': ' . $result['error']);
	}
}

/**
 * Ensure the owner's mailbox exists for the stored From address: the domain
 * row, the store-mode alias, and the grant, in one idempotent call (grants
 * are added by union, so nobody's existing access narrows). The wizard's one
 * address question is the whole receiving consent — mail to that address
 * arrives at this site — so the mailbox switch flips on with it. Quietly
 * nothing without the mailbox plugin or a stored From address.
 */
function _setup_ensure_receiving_mailbox(User $viewer): void {
	$email = trim((string)Globalvars::get_instance()->get_setting('defaultemail'));
	$at = strrpos($email, '@');
	if ($at === false || !class_exists('InboundEmailDomain')) {
		return;
	}
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/provisioning.php'));
	$result = mailbox_provision_mailbox(
		strtolower(rtrim(substr($email, $at + 1), '.')),
		substr($email, 0, $at),
		(int)$viewer->key
	);
	if (!empty($result['error'])) {
		error_log('setup_logic: could not ensure the mailbox for ' . $email . ': ' . $result['error']);
		return;
	}
	if ((string)Globalvars::get_instance()->get_setting('mailbox_enabled') !== '1') {
		Setting::put('mailbox_enabled', '1');
	}
}

/**
 * What follows a saved provider, for the wizard's save and for an installer
 * that holds the key: the owner's mailbox for the From address (domain row,
 * store alias, grant — the one address question is the whole consent), then
 * the provider's dashboard errand, registering the From domain as a sending
 * domain where the provider's API can. A registration failure is not fatal:
 * the DNS stage names it and offers a retry button.
 *
 * @return array{registered: ?bool, register_error: string} registered is
 *   null when the provider has no registrar API (nothing was attempted).
 */
function _setup_mail_register(User $viewer, string $service): array {
	require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
	$out = array('registered' => null, 'register_error' => '');
	_setup_ensure_receiving_mailbox($viewer);
	$sending_domain = _setup_sending_domain();
	$provider_class = EmailSender::getDiscoveredProviders()[$service] ?? null;
	if ($sending_domain !== '' && $provider_class !== null
			&& in_array('SendingDomainRegistrar', class_implements($provider_class) ?: array(), true)) {
		$reg = $provider_class::createSendingDomain($sending_domain);
		$out['registered'] = (($reg['status'] ?? '') === 'ok');
		$out['register_error'] = (string)($reg['error'] ?? '');
	}
	return $out;
}

/**
 * What the provider says of the sending domain, or '' when it holds none
 * (SMTP has no domains to ask about).
 */
function _setup_mail_sending_state(string $provider_class, string $sending_domain): string {
	return in_array('SendingDomainRegistrar', class_implements($provider_class) ?: array(), true)
		? (string)$provider_class::getSendingDomainState($sending_domain) : '';
}

/**
 * Write the mail plan through a DNS driver with a credential that lives in
 * this call only, then ask the provider to look at the fresh records right
 * away — a publish worth doing is worth checking. Shared by the wizard's
 * publish button and utils/install_mail_provider.php.
 *
 * @return array{summary: string, error: string, checked_state: string}
 */
function _setup_mail_publish(string $driver_class, array $credential, DnsRecordPlan $plan,
		string $sending_domain, ?string $provider_class): array {
	require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
	require_once(PathHelper::getIncludePath('includes/dns/DnsReconciler.php'));
	$out = array('summary' => '', 'error' => '', 'checked_state' => '');
	$publish = DnsPublishBox::publish($driver_class, $credential, $plan, array(), DnsReconciler::APPLY_ADDITIVE);
	unset($credential);
	$out['summary'] = DnsPublishBox::summarizeResults($publish);
	if (!empty($publish['error'])) {
		$out['error'] = (string)$publish['error'];
	}
	if ($out['error'] === '' && $provider_class !== null && is_callable(array($provider_class, 'verifySendingDomain'))) {
		$out['checked_state'] = (string)$provider_class::verifySendingDomain($sending_domain);
	}
	return $out;
}

/**
 * The wizard's DNS plan for the mail domain: the FULL mail shape — MX and
 * the receiving stack included — because the wizard sets up email as one
 * thing and the operator hands over a DNS credential exactly once. The
 * outbound-only slice remains for a domain that cannot receive here: no
 * enabled receiving row, or an IMAP source whose mail arrives by pull.
 * Null without the mailbox plugin.
 */
function _setup_wizard_dns_plan(string $domain): ?DnsRecordPlan {
	if ($domain === '' || !class_exists('InboundEmailSetupCheck')) {
		return null;
	}
	$checker = new InboundEmailSetupCheck();
	$model = InboundEmailDomain::GetByDomain($domain);
	if ($model && $model->get('ied_is_enabled') && !$model->get('ied_is_imap_source')) {
		return $checker->dnsPlan($domain);
	}
	return $checker->sendingDnsPlan($domain);
}

/**
 * Re-grade the receiving domain's DNS verdict now — the same check entry
 * point and the same grading rules as the daily CheckDomainSetup pass — so
 * one Refresh answers for arriving mail as well as for the provider.
 */
function _setup_refresh_receiving_verdict(string $domain): void {
	if ($domain === '' || !class_exists('InboundEmailSetupCheck')) {
		return;
	}
	$model = InboundEmailDomain::GetByDomain($domain);
	if (!$model || $model->get('ied_is_imap_source')) {
		return;
	}
	require_once(PathHelper::getIncludePath('plugins/mailbox/tasks/CheckDomainSetup.php'));
	try {
		$status = CheckDomainSetup::verdictFor((new InboundEmailSetupCheck())->runDomainChecks($domain));
	} catch (Throwable $e) {
		return;
	}
	// Nothing evaluable is no new information — keep the standing verdict.
	if ($status === 'unknown' && (string)$model->get('ied_setup_status') !== '') {
		return;
	}
	$model->set('ied_setup_status', $status);
	$model->set('ied_setup_checked_time', gmdate('Y-m-d H:i:s'));
	$model->save();
}

/**
 * Disconnect's release: every service this site holds on the plane, mail and
 * shelf, released over the key before the site forgets it. A service the
 * site never held ("holds no ... service") is the same outcome as a release
 * and says nothing; any other refusal — a key the operator already cut off —
 * is logged, since the outcome is the same and the site is leaving anyway.
 * Answers the services released, and the subscription that goes on paying
 * for the site as the last release told it (null when none).
 */
function _setup_services_disconnect(): array {
	$released = array();
	$paying = null;
	if (!ServicesClient::connected()) {
		return array('released' => $released, 'paying' => $paying);
	}
	$client = new ServicesClient();
	foreach (array('mail', 'shelf') as $service) {
		try {
			$paying = $client->release($service)['paying'] ?? null;
			$released[] = $service;
		} catch (\Throwable $e) {
			if (strpos($e->getMessage(), 'holds no') === false) {
				error_log('setup: services release of ' . $service . ' on disconnect: ' . $e->getMessage());
			}
		}
	}
	return array('released' => $released, 'paying' => $paying);
}

/**
 * The mail switch-over's release. Called once the new provider is proven:
 * when this site is connected to getjoinery and holds a mail service there
 * but no longer sends through it, the service is released and the SMTP
 * settings that carried its credential are cleared unless the provider in
 * use is plain SMTP with its own values. Answers the records the plane
 * published (for the operator to remove) or null when nothing was released.
 */
function _setup_services_release_mail_if_switched(): ?array {
	if (!ServicesClient::connected() || ServicesClient::mailEnrolled()) {
		return null;
	}
	$state = ServicesClient::mailState();
	if (($state['domain'] ?? '') === '' || in_array((string)($state['state'] ?? ''), array('', 'unpaid', 'released'), true)) {
		return null;
	}
	try {
		$answer = (new ServicesClient())->release('mail');
	} catch (\Throwable $e) {
		error_log('setup: services mail release failed: ' . $e->getMessage());
		return array('error' => $e->getMessage(), 'records' => (array)($state['records'] ?? array()));
	}
	// The credential is dead now. Where the site's provider is not SMTP the
	// smtp_* rows still hold it; clear them. An SMTP provider with the
	// operator's values still in place would fail on its own, which is the
	// honest outcome — the owner typed those on purpose or not at all.
	$service = trim((string)Globalvars::get_instance()->get_setting('email_service', false, true));
	if ($service !== 'smtp') {
		$blank = array();
		foreach (HostedMailSettingsMap::MAP as $key) {
			$blank[$key] = '';
		}
		$blank['service'] = $service;   // the provider in use stays
		try {
			HostedMailSettingsMap::apply($blank);
		} catch (\Throwable $e) {
			error_log('setup: clearing the dead SMTP settings: ' . $e->getMessage());
		}
	}
	return array('error' => '', 'records' => (array)($answer['records'] ?? $state['records'] ?? array()),
		'domain' => (string)($answer['domain'] ?? $state['domain'] ?? ''), 'paying' => $answer['paying'] ?? null);
}

/**
 * Domain of the stored From address — what the sending step registers at the
 * provider and publishes DNS for. Empty when no From address is stored yet.
 */
function _setup_sending_domain(): string {
	$email = trim((string)Globalvars::get_instance()->get_setting('defaultemail'));
	$at = strrpos($email, '@');
	return ($at !== false) ? strtolower(rtrim(substr($email, $at + 1), '.')) : '';
}

function _setup_next_key(array $steps, string $after_key): string {
	$found = false;
	foreach ($steps as $step) {
		if ($found) {
			return $step['key'];
		}
		if ($step['key'] === $after_key) {
			$found = true;
		}
	}
	return 'done';
}

/**
 * A save changed what the wizard shows: drop the session's cached counts and
 * record the site's setup progress for its management node
 * (SetupProgressReport). Recording never fails the save.
 */
function _setup_state_changed(): void {
	SetupSteps::invalidateSessionCache();
	SetupProgressReport::record();
}
