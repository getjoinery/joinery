<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
$settings = Globalvars::get_instance();
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

require_once(PathHelper::getIncludePath('data/groups_class.php'));
require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
require_once(PathHelper::getIncludePath('data/phone_numbers_class.php'));
require_once(PathHelper::getIncludePath('data/activation_codes_class.php'));
require_once(PathHelper::getIncludePath('data/visitor_events_class.php'));

class UserException extends SystemBaseException {}
class DisplayableUserException extends UserException implements DisplayableErrorMessage {}

class User extends SystemBase {	public static $prefix = 'usr';
	public static $tablename = 'usr_users';
	public static $access_class = 'personal';
	public static $pkey_column = 'usr_user_id';

	// Universal unreadable floor (stripped from every API export). usr_password,
	// usr_totp_secret and usr_second_factor_hmac_key are caught by
	// CREDENTIAL_FIELD_PATTERN; these are the real secrets whose names do NOT match it.
	public static $api_unreadable_fields = array(
		'usr_authhash', 'usr_remember_tokens', 'usr_totp_backup_codes',
		'usr_password_exposed_time',
		// The state a DNS account recovery leaves (DnsRecovery).
		'usr_factor_recovery_until', 'usr_dns_recovered_until', 'usr_email_changed_time',
	);

	// REST CRUD exposure (Layer 1) + write floor (Layer 3). User is readable and
	// writable, but privileged columns can never be set through a CRUD/AI write:
	// usr_permission (the escalation field) and the account-status flags. Credentials
	// (usr_password, usr_totp_*) are caught by CREDENTIAL_FIELD_PATTERN automatically.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_owner_writes = array('update');
	public static $api_unwritable_fields = array(
		'usr_permission', 'usr_is_disabled', 'usr_disabled_time', 'usr_is_machine',
		// Both flags say the email was proved; only the flows that prove it set them.
		'usr_is_activated', 'usr_email_is_verified', 'usr_password_recovery_disabled', 'usr_session_generation',
		'usr_password_exposed_time',
		'usr_factor_recovery_until', 'usr_dns_recovered_until', 'usr_email_changed_time',
		// What the site records about an account, and its sign-in state: set
		// by the flows that prove them, by no one's API update.
		'usr_authhash', 'usr_remember_tokens', 'usr_totp_backup_codes', 'usr_totp_enabled_time',
		'usr_totp_last_used_step', 'usr_email_is_verified_time',
		'usr_recovery_email_verified_time', 'usr_signup_date', 'usr_signup_ip', 'usr_lastlogin_time',
		'usr_delete_time', 'usr_pic_picture_id', 'usr_phn_phone_number_id',
		// The account's own choices that its pages change behind a check the
		// API has no place for: a link mailed to the new recovery address, a
		// second-factor confirmation, the consent's own page.
		'usr_recovery_email', 'usr_2fa_cadence', 'usr_private_ai_consent',
	);
	// A member's own details. Everything else on the row (the address list,
	// a forced password change, the terms) is changed by its own page, or by
	// staff at the write level.
	public static $api_owner_writable_fields = array(
		'usr_first_name', 'usr_last_name', 'usr_nickname', 'usr_bio', 'usr_timezone',
		'usr_organization_name', 'usr_date_of_birth', 'usr_gender', 'usr_profile_visibility',
		'usr_contact_preferences',
	);
	// The sign-in identifiers change only through the account page, behind a
	// second-factor re-check (and, for an email, a link mailed to the new address:
	// account_edit_logic, email_change), never by an API update that skips it.
	public static $api_create_only_fields = array('usr_email', 'usr_username');

	// The model tester fills the email: an account needs an email or a username
	// (check_identifiers()), a rule no single field's spec can say.
	public static $test_fixture = array('generate' => array('usr_email'));

	// Each sign-in identifier is unique regardless of capitals among live accounts;
	// check_identifiers() also keeps a deleted account's identifiers taken.
	public static $index_specifications = array(
		array('columns' => array('LOWER(usr_email)'), 'unique' => true, 'where' => 'usr_delete_time IS NULL'),
		array('columns' => array('LOWER(usr_username)'), 'unique' => true, 'where' => 'usr_delete_time IS NULL'),
	);
	// Derived keys export_as_array() injects that may leave over the API (fail-closed
	// allowlist). The activation-token derivation is deliberately NOT here and is removed
	// from export_as_array() — see the export_as_array() override below.
	public static $api_derived_fields = array(
		'key', 'display_name', 'usr_day_since_register', 'usr_days_since_last_email',
		'phone', 'address',
	);

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = 'usr_user_id'; // a member reads only their own user row (the pk)
	public static $ai_description     = 'Platform users — admin records, customers, members. Includes contact info, account status, and admin flags.';
	// Relevance/noise trims for the AI surface only. True secrets live in
	// $api_unreadable_fields (the shared floor); they are merged in automatically by
	// ModelSchemaBuilder::excludedFor(), so they are not repeated here.
	public static $ai_excluded_fields = [
		'usr_totp_last_used_step', 'usr_signup_ip', 'usr_allowed_ips',
		'usr_force_password_change', 'usr_password_recovery_disabled',
		'usr_session_generation',
	];
	public static $ai_untrusted_fields = [
		'usr_bio', 'usr_first_name', 'usr_last_name',
		'usr_nickname', 'usr_organization_name',
		'usr_email', 'usr_username', 'usr_recovery_email',
		'usr_timezone', 'usr_gender', 'usr_contact_preferences',
	];

	//SPECIAL USER IDS
	const USER_SYSTEM = 2;
	const USER_DELETED = 3;

	/** What anyone is told when an address they typed belongs to a deleted account. */
	const CLOSED_ACCOUNT_MESSAGE = 'That address belongs to a closed account. Contact us to reopen it.';

	/**
	 * A signed-in person with no email who asked for something that needs one
	 * (checkout, a mailing list) goes to their account page, where they can add
	 * an address, and the page says why ($why: "to check out ..."). Plain text.
	 */
	public static function add_email_first(string $why): LogicResult {
		SessionControl::get_instance()->save_message(new DisplayMessage(
			'Add an email address to your account ' . $why . '.', 'Email needed',
			'/\/profile\/account_edit.*/', DisplayMessage::MESSAGE_WARNING,
			DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'userbox', TRUE));
		return LogicResult::redirect('/profile/account_edit');
	}

	/** Why checkout needs one. */
	const CHECKOUT_NEEDS_EMAIL = 'to check out: your receipt and what you buy are sent there';

	/**
	 * The system and deleted-user rows stand in for "nobody in particular": a
	 * task runs as the system user, a departed member's rows are re-owned by the
	 * deleted user. Neither is a person. Their email addresses are placeholders
	 * on a domain nobody here controls, so anything that talks TO a user — a
	 * notification, a queued email — has nobody to talk to and must skip them.
	 */
	public static function is_placeholder($user_id) {
		$user_id = (int)$user_id;
		return $user_id === self::USER_SYSTEM || $user_id === self::USER_DELETED;
	}

	protected static $foreign_key_actions = [
		// 'pic' isn't a model prefix (the column stores a File id directly),
		// so it doesn't fit the {prefix}_{target_prefix}_..._id convention.
		'usr_pic_picture_id' => ['action' => 'null', 'source_table' => 'fil_files'],
		// A phone number is an attribute of the user, not its owner. Without this
		// the inferred default is 'cascade', which flat-deletes the user row when
		// their phone number is deleted — orphaning every table that hangs off it.
		'usr_phn_phone_number_id' => ['action' => 'null'],
	];

	// Password-change detection for API session key revocation. The hash as
	// loaded from the database is snapshotted on every load path; save()
	// compares against it. The suppress flag lets check_password()'s silent
	// hash upgrades (same plaintext, new hash) skip revocation.
	private $loaded_password_hash = NULL;
	private $suppress_session_key_revocation = FALSE;
	// Whether the account could act as loaded (actions_allowed()); NULL for a user
	// not loaded. A save that disables it signs every browser out (save()).
	private $loaded_could_act = NULL;

		/**
	 * Field specifications define database column properties and validation rules
	 * 
	 * Database schema properties (used by update_database):
	 *   'type' => 'varchar(255)' | 'int4' | 'int8' | 'text' | 'timestamp' | 'bool' | etc.
	 *   'is_nullable' => true/false - Whether NULL values are allowed
	 *   'serial' => true/false - Auto-incrementing field
	 * 
	 * Validation and behavior properties (used by SystemBase):
	 *   'required' => true/false - Field must have non-empty value on save
	 *   'default' => mixed - Default value for new records (applied on INSERT only)
	 *   'zero_on_create' => true/false - Set to 0 when creating if NULL (INSERT only)
	 * 
	 * Note: Timestamp fields are auto-detected based on type for smart_get() and export_as_array()
	 */
	public static $field_specifications = array(
	    'usr_user_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'usr_first_name' => array('type'=>'varchar(64)', 'required'=>true),
	    'usr_last_name' => array('type'=>'varchar(64)'),
	    'usr_email' => array('type'=>'varchar(64)', 'validation' => array('email' => true)),
	    // An account has an email, a username, or both (check_identifiers()).
	    'usr_username' => array('type'=>'varchar(32)'),
	    'usr_signup_date' => array('type'=>'date', 'default'=>'now()'),
	    'usr_password' => array('access_class' => 'restricted', 'type'=>'varchar(255)'),
	    'usr_permission' => array('type'=>'int4', 'zero_on_create'=>true),
	    'usr_timezone' => array('type'=>'varchar(32)', 'required'=>true, 'default'=>'America/New_York', 'validation'=>array('time_zone'=>true)),
	    'usr_email_is_verified' => array('type'=>'bool', 'default'=>false),
	    'usr_email_is_verified_time' => array('type'=>'timestamp(6)'),
	    'usr_is_activated' => array('type'=>'bool', 'default'=>false),
	    'usr_is_disabled' => array('type'=>'bool', 'default'=>false),
	    // A machine account belongs to a program, not a person: it never holds a
	    // website session or an API session, and only its machine keys work
	    // (machine_accounts.md).
	    'usr_is_machine' => array('type'=>'bool', 'default'=>false),
	    'usr_lastlogin_time' => array('type'=>'timestamp(6)'),
	    'usr_terms_accepted_time' => array('type'=>'timestamp(6)'),
	    // When the user chose "Finish later" on the /setup wizard: the login
	    // interrupt and the header pill both stop. Completion is never stored
	    // (specs/setup_wizard.md).
	    'usr_setup_dismissed_time' => array('type'=>'timestamp(6)'),
	    // When the user reached the wizard's final checklist and left for the
	    // site: the login interrupt stops, the header pill stays until every
	    // step is green.
	    'usr_setup_reviewed_time' => array('type'=>'timestamp(6)'),
	    // The wizard steps this user had in front of them when they last left it
	    // (step keys). A step not listed that applies to them now and is not done
	    // brings the wizard back once, at just that step (SetupSteps::unseenSteps).
	    'usr_setup_seen_steps' => array('type'=>'jsonb', 'is_nullable'=>true),
	    'usr_pic_picture_id' => array('type'=>'int4'),
	    'usr_phn_phone_number_id' => array('type'=>'int4'),
	    'usr_contact_preferences' => array('type'=>'varchar(32)'),
	    'usr_disabled_time' => array('type'=>'timestamp(6)'),
	    'usr_nickname' => array('type'=>'varchar(32)'),
	    'usr_authhash' => array('access_class' => 'restricted', 'type'=>'varchar(32)'),
	    'usr_signup_ip' => array('type'=>'varchar(64)'),
	    'usr_contact_preference_last_changed' => array('type'=>'timestamp(6)'),
	    'usr_organization_name' => array('type'=>'varchar(128)'),
	    'usr_delete_time' => array('type'=>'timestamp(6)'),
	    'usr_password_recovery_disabled' => array('type'=>'bool'),
	    'usr_allowed_ips' => array('access_class' => 'config', 'type'=>'jsonb'),
	    'usr_remember_tokens' => array('access_class' => 'restricted', 'type'=>'jsonb', 'is_nullable'=>true),
	    // Moves on with every real password change; a browser session stamped
	    // with an older value is signed out (SessionControl::end_other_sessions()).
	    'usr_session_generation' => array('type'=>'int4', 'default'=>0),
	    'usr_force_password_change' => array('type'=>'bool', 'default'=>false),
	    // When a password of this account last crossed a plain-http request
	    // (PlainHttpPassword); the first sign-in over HTTPS asks for a new one.
	    'usr_password_exposed_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    // DNS account recovery (DnsRecovery). Until the first: password sign-in
	    // does not ask the second factor and the account is held to enrolling a
	    // new one. Until the second: the account's most damaging actions need a
	    // passkey older than the recovery. The third: when the email last changed.
	    'usr_factor_recovery_until' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    'usr_dns_recovered_until' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    'usr_email_changed_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    'usr_bio' => array('type'=>'varchar(500)'),
	    'usr_date_of_birth' => array('type'=>'date'),
	    'usr_gender' => array('type'=>'varchar(30)'),
	    'usr_profile_visibility' => array('type'=>'varchar(20)', 'default'=>'members_only'),
	    // A SecretBox blob (TOTP_SECRET_LOCATOR), never plain text: totp_secret() opens it.
	    'usr_totp_secret' => array('access_class' => 'keys', 'type'=>'text'),
	    'usr_totp_backup_codes' => array('access_class' => 'restricted', 'type'=>'jsonb'),
	    'usr_totp_enabled_time' => array('type'=>'timestamp(6)'),
	    'usr_totp_last_used_step' => array('type'=>'int8'),
	    // Signs trusted-device cookies (sf_trusted) for ANY second-factor method.
	    // Minted lazily when the first cookie is issued; rotating it is how every
	    // trusted device is revoked at once (specs/second_factor_ux_coherence.md).
	    // A SecretBox blob (HMAC_KEY_LOCATOR): second_factor_hmac_key() opens it.
	    'usr_second_factor_hmac_key' => array('access_class' => 'keys', 'type'=>'text'),
	    // 2FA cadence (specs/mailbox_security_levels.md § 5.2): 'every_login' asks
	    // the second factor on each password sign-in; 'sensitive_only' signs in
	    // password-only and defers the factor to sensitive actions (step-up).
	    'usr_2fa_cadence' => array('type'=>'varchar(20)', 'default'=>'every_login'),
	    // External recovery address (specs/mailbox_security_levels.md § Password
	    // reset, Population 3): an out-of-band inbox a reset link is also sent to,
	    // so a Population-2 user whose login email is a hosted mailbox still has a
	    // path in. Only counts as a reset path once verified.
	    'usr_recovery_email' => array('type'=>'varchar(64)'),
	    'usr_recovery_email_verified_time' => array('type'=>'timestamp(6)'),
	    // Where this member's Private content may be read by AI: the most
	    // permissive endpoint trust class it may reach — local | trusted | cloud
	    // (PrivateContentConsent). Starts at local: private content never
	    // travels until the member says so.
	    'usr_private_ai_consent' => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'local'),
	);

/**
	 * A name as a person writes it: every character kept (accents, spaces,
	 * any script), spacing tidied, and re-cased only when it was typed all
	 * lower or all upper case ("josé" and "JOSÉ" become "José"; "McDonald"
	 * and "van der Berg" are left as they are).
	 */
	private static function UcName($string) {
		$string = trim(preg_replace('/\s+/u', ' ', (string)$string));
		$letters = preg_replace('/[^\p{L}]/u', '', $string);
		if ($letters === '' || (mb_strtolower($letters, 'UTF-8') !== $letters && mb_strtoupper($letters, 'UTF-8') !== $letters)) {
			return $string;
		}
		$string = mb_convert_case(mb_strtolower($string, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
		// A part after a hyphen or an apostrophe is a name of its own (Smith-Jones, O'Brien).
		return preg_replace_callback("~(?<=[-'])\\p{Ll}~u", function ($m) {
			return mb_strtoupper($m[0], 'UTF-8');
		}, $string);
	}

	/**
	 * Guess first and last name from an email address.
	 * Returns ['first_name' => string, 'last_name' => string].
	 */
	static function guessNameFromEmail($email) {
		$prefix = explode('@', $email)[0];

		// Strip trailing digits (e.g. john.smith99)
		$prefix = preg_replace('/\d+$/', '', $prefix);

		// Split on dots, underscores, or hyphens
		$parts = preg_split('/[._\-]+/', $prefix);

		// Filter out empty parts
		$parts = array_values(array_filter($parts, function($p) { return $p !== ''; }));

		if (count($parts) >= 2) {
			$first = ucfirst(strtolower($parts[0]));
			$last = ucfirst(strtolower($parts[count($parts) - 1]));
			return ['first_name' => $first, 'last_name' => $last];
		}

		// Single token — just use as first name
		$name = !empty($parts) ? ucfirst(strtolower($parts[0])) : $prefix;
		return ['first_name' => $name, 'last_name' => ''];
	}

	static function CreateNew($data){
	
			if(!$first_name = $data['usr_first_name']){
				throw new SystemDisplayablePermanentError("Missing first name in create user.");
			}
			
			// A last name is optional: one name is a whole name for many people,
			// and an address alone (bob@example.com) gives only one.
			$last_name = (string)($data['usr_last_name'] ?? '');
				
			$email = strtolower(trim((string)($data['usr_email'] ?? '')));
			$username = trim((string)($data['usr_username'] ?? ''));
			if ($email === '' && $username === '') {
				throw new SystemDisplayablePermanentError("Missing email or username in create user.");
			}
					
			if(!$password = ($data['password'] ?? null)){
				$password = NULL;
			}
			
			$send_emails = array_key_exists('send_emails', $data) ? $data['send_emails'] : true;

			//PREVENT DUPLICATES. A closed account's address is refused, never reused:
			// reopening an account is a person's decision, not a side effect.
			if($email !== '' && $user = User::GetByEmail($email)){
				if ($user->get('usr_delete_time')) {
					throw new DisplayableUserException(self::CLOSED_ACCOUNT_MESSAGE);
				}
				if (!empty($data['let_in'])) {
					$user->let_in();
				}
				return $user;
			}
	
			// The welcome email is told only whether the member has a password of
			// their own. The password itself is never one of its values, so no
			// template, shipped or edited, can mail it.
			if($password){
					$email_fill = array('password_temporary' => false);
					$temp_password_hashed = User::GeneratePassword($password);
			}
			else{
					// None is stored: that is what says nobody has signed up with
					// this account yet (never_signed_up()). A caller whose own rule
					// admits the person passes let_in.
					$temp_password_hashed = NULL;
					$email_fill = array('password_temporary' => true);
			}
	
			$user = new User(NULL);
			$user->set('usr_email', $email !== '' ? strip_tags($email) : NULL);
			$user->set('usr_username', $username !== '' ? $username : NULL);
			// Activation proves control of an address; with none, there is nothing to prove.
			if ($email === '') {
				$user->set('usr_is_activated', true);
				$send_emails = false;
			}
			$user->set('usr_first_name', strip_tags(trim($first_name)));
			$last_name = strip_tags(trim($last_name));
			$user->set('usr_last_name', $last_name !== '' ? $last_name : null);
			$user->set('usr_password', $temp_password_hashed);	
			$user->set('usr_signup_ip', $_SERVER['REMOTE_ADDR'] ?? null);
			if(!empty($data['usr_nickname'])){
				$user->set('usr_nickname', strip_tags(trim($data['usr_nickname'])));
			}		

			if(!empty($data['usr_timezone'])){
				$zone = LibraryFunctions::time_zone_name($data['usr_timezone']);
				if ($zone !== '') {
					$user->set('usr_timezone', $zone);
				} else {
					require_once(__DIR__ . '/../includes/Exceptions/ValidationException.php');
					throw new ValidationException('The timezone you entered is invalid.');
				}
			}
			
			$user->prepare();
			$user->save();
			$user->load();
			if (!empty($data['let_in'])) {
				$user->let_in();
			}
			
			// Both mails are about an account to sign in to.
			if($send_emails && !$user->waits_for_sign_ups()){
				$settings = Globalvars::get_instance();
				require_once(PathHelper::getIncludePath('includes/EmailTemplateRenderer.php'));
				require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
				require_once(PathHelper::getIncludePath('includes/Activation.php'));
				
				//SEND NEW USER WELCOME EMAIL
				EmailSender::sendTemplate('new_account_content',
					$user->get('usr_email'),
					array_merge($email_fill, ['recipient' => $user->export_as_array()])
				);	
				
				//SEND ACTIVATION EMAIL
				Activation::email_activate_send($user);
			}
			
			if($user){
				return $user;
			}
			else{
				throw new SystemDisplayablePermanentError("Failed to create user.");
			}
	}

	/**
	 * The account for an address, made when there is none, with its phone
	 * number and address. $let_in: the caller decided this person may sign in
	 * (let_in()). $log_in opens this browser's session on it, unless it is one
	 * nobody can sign in to yet.
	 */
	static function CreateCompleteNew($data, $send_emails, $log_in, $set_cookie, $let_in = false){
		$settings = Globalvars::get_instance();
		$session = SessionControl::get_instance();
		
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$dblink->beginTransaction();
		
		$is_new_user = false;
		try {

			$user = User::GetByEmail(trim((string)($data['usr_email'] ?? '')));
			if ($user && $user->get('usr_delete_time')) {
				throw new DisplayableUserException(self::CLOSED_ACCOUNT_MESSAGE);
			}
			if ($user && $let_in) {
				$user->let_in();
			}
			if(!$user){
				$tdata = array(
					'let_in' => $let_in,
					'usr_first_name' => $data['usr_first_name'],
					'usr_last_name' => $data['usr_last_name'] ?? '',
					'usr_email' => $data['usr_email'] ?? '',
					'usr_username' => $data['usr_username'] ?? '',
					'send_emails' => $send_emails
				);

				if(!empty($data['password'])){
					$tdata['password'] = $data['password'];
				}

				if(!empty($data['usr_nickname'])){
					$tdata['usr_nickname'] = $data['usr_nickname'];
				}

				if(!empty($data['usr_timezone'])){
					$tdata['usr_timezone'] = $data['usr_timezone'];
				}

				if(!empty($data['usr_timezone'])){
					$tdata['usr_timezone'] = $data['usr_timezone'];
				}

				$user = User::CreateNew($tdata);
				$is_new_user = true;
			}

			$dblink->commit();
		}
		// Roll back on ANY failure, not just TTClassException. CreateNew reaches
		// GeneratePassword, which throws DisplayableUserException for a password
		// that fails the rules — an ordinary, expected outcome of a bad signup.
		// Catching only TTClassException let that escape with the transaction
		// still open: a web request papered over it by dying, but any long-lived
		// process (CLI, queue worker, test run) kept a poisoned connection and
		// failed every subsequent write with "There is already an active
		// transaction".
		catch (\Throwable $e) {
			if ($dblink->inTransaction()) {
				$dblink->rollBack();
			}
			throw $e;
		}

		/*
		$address = new Address(NULL);
		$address->set('usa_city', $zip_data->zip_city);
		$address->set('usa_state', $zip_data->zip_state);
		$address->set('usa_zip_code_id', $zip_data->zip_code_id);
		$address->set('usa_type', 'HM');
		$address->set('usa_usr_user_id', $user->key);
		$address->set('usa_is_default', TRUE);
		$address->set('usa_privacy', 2);
		$address->save();
		$address->update_coordinates();
		*/

		if($log_in && !$user->waits_for_sign_ups()){
			// This browser only typed the address. With a password in place that
			// nobody knows, choosing one, or adding a passkey, takes the mailed link.
			$user->let_in();
			$session->clear_formfields();
			$session->store_session_variables($user);
			$session->set_initial_user_id($user->key);
			if ($set_cookie) {
				$session->save_user_to_cookie();
			}
		}

		// Record SIGNUP conversion event — only for genuinely new users (not admin-
		// created, not re-login of existing account during guest checkout).
		if ($is_new_user) {
			require_once(PathHelper::getIncludePath('data/visitor_events_class.php'));
			$session->save_visitor_event(VisitorEvent::TYPE_SIGNUP, FALSE, 'user', $user->key);
		}


		//IF THE USER ENTERED A PHONE NUMBER, SAVE THAT
		if(!$user->phone() && !empty($data['phn_phone_number'])){
			$phone_number = PhoneNumber::CreateFromForm($data, $user->key, NULL, FALSE);
		}
		
		//IF THE USER ENTERED AN ADDRESS, SAVE THAT
		if(!$user->address() && !empty($data['address'])){
			$address = $data['address'];
			if(!$address->get('usa_usr_user_id')){
				$address->set('usa_usr_user_id', $user->key);
				$address->save();
			}
		}		
		
	return $user;
	}

	/**
	 * A person's exported row as an email template may print it. Who writes a
	 * template reads what it prints.
	 */
	public static function for_template(array $row): array {
		foreach (array_keys($row) as $field) {
			if (static::withheld_from_templates((string)$field)) {
				unset($row[$field]);
			}
		}
		return $row;
	}

	/**
	 * Whether a column needs more than reading a person does, so no template
	 * prints it. usr_authhash is printed: it is the unsubscribe link of a mail to
	 * this person, and opens their contact preferences alone.
	 */
	public static function withheld_from_templates(string $field): bool {
		return $field !== 'usr_authhash'
			&& (static::is_unreadable_field($field) || static::column_access_class($field) !== null);
	}

	public function export_as_array() {
		$user_data = parent::export_as_array();

		$signup = (string)$this->get('usr_signup_date');
		$user_data['usr_day_since_register'] = $signup !== ''
			? intval(time() / 86400) - intval(date_create($signup)->format('U') / 86400)
			: 0;

		// No secret of the account leaves with its row (a form, a mail, a webhook).
		// usr_authhash stays: it is the unsubscribe link of a mail to this person.
		foreach (array_keys($user_data) as $field) {
			if ($field !== 'usr_authhash' && static::is_unreadable_field($field)) {
				unset($user_data[$field]);
			}
		}

		$user_data['display_name'] = $this->display_name();

		// Embed children via export_for_api() (not export_as_array()) so the unreadable
		// floor is honored through the nested back door too (§5.5).
		$phone = $this->phone();
		$user_data['phone'] = $phone ? $phone->export_for_api() : NULL;

		$address = $this->address();
		$user_data['address'] = $address ? $address->export_for_api() : NULL;

		//$user_data['NEWSLETTER'] = self::NEWSLETTER;
		//$user_data['EMAIL_OFFERS'] = self::EMAIL_OFFERS;
		//$user_data['EMAIL_UPDATES'] = self::EMAIL_UPDATES;
		//$user_data['EMAIL_USER_FEEDBACK'] = self::EMAIL_USER_FEEDBACK;
		
		$user_data['usr_days_since_last_email'] = $user_data['usr_day_since_register'];


		// Output the top 3 progress items for this user
		// and select only those progress items that are marked to
		// be shown in the upsell email
		/*
		$base_progress = Progress::GetFilteredProgressList(Progress::SHOW_IN_UPSELL_EMAIL);
		$progress = Progress::GetNextProgressItems($this->key, $base_progress, 3);
		$user_data['progress_1'] = @$progress[0];
		$user_data['progress_2'] = @$progress[1];
		$user_data['progress_3'] = @$progress[2];
		*/

		//$user_data['usr_member_level_text'] = $this->get_member_level_text();

		return $user_data;
	}

	public function prepare() {
		// Uniqueness and the email-or-username rule are save()'s (check_identifiers()),
		// which every write passes through; this is the friendly address check.
		// The friendly word on an address that is not one, as it is set or
		// changed. Its form only: whether the domain takes mail is the declared
		// email rule's, which save() runs (asking DNS once, not twice).
		if ($this->get('usr_email') !== NULL && $this->column_value_changed('usr_email')
				&& !filter_var($this->get('usr_email'), FILTER_VALIDATE_EMAIL)) {
			throw new DisplayableUserException(
				'Sorry, that email address "'.$this->get('usr_email').'" you entered is invalid.  Please try again.');
		}
		// An address is refused, never cut to fit: cut, it is another address.
		if ($this->get('usr_email') !== NULL && $this->column_value_changed('usr_email')
				&& ($refusal = self::email_too_long($this->get('usr_email'))) !== null) {
			throw new DisplayableUserException($refusal);
		}

		// Capitalization tidies a name as it is typed: only a name this save
		// changes, so an unrelated save never rewrites one stored as it is.
		foreach (array('usr_first_name', 'usr_last_name') as $column) {
			if ($this->column_value_changed($column)) {
				$this->set($column, User::UcName($this->get($column)));
			}
		}

		// A name longer than its column is cut to fit, never refused: a form's
		// maxlength is only the browser's, and names also arrive from a checkout
		// already paid, from another site's sign-in and from the API.
		foreach (array('usr_first_name', 'usr_last_name', 'usr_nickname', 'usr_organization_name') as $column) {
			if ($this->get($column) !== NULL && $this->column_value_changed($column)
					&& preg_match('/\((\d+)\)/', self::$field_specifications[$column]['type'], $width)
					&& mb_strlen((string)$this->get($column)) > (int)$width[1]) {
				$this->set($column, rtrim(mb_substr((string)$this->get($column), 0, (int)$width[1])));
			}
		}
	}

	/**
	 * Why $email is too long for an account to have, in words to show (as
	 * text: it names the address), or null. The width is the column's own.
	 */
	public static function email_too_long($email): ?string {
		if (!preg_match('/\((\d+)\)/', self::$field_specifications['usr_email']['type'], $width)
				|| mb_strlen((string)$email) <= (int)$width[1]) {
			return null;
		}
		return 'The email address ' . $email . ' is too long: use one of ' . (int)$width[1] . ' characters or fewer.';
	}

	/**
	 * The account holding $email, the live one first: a deleted account and a
	 * live one can share an address, and the live one is the one that answers
	 * to it. A deleted account is returned only when no live one has the
	 * address, so a closed account's address still reads as taken.
	 */
	public static function GetByEmail($email) {
		$email = strtolower(trim((string)$email));
		if ($email === '') {
			return NULL;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT * FROM usr_users WHERE LOWER(usr_email) = ?
			  ORDER BY usr_delete_time IS NOT NULL, usr_user_id LIMIT 1');
		$q->execute(array($email));
		$data = $q->fetch(PDO::FETCH_OBJ);

		if ($data === FALSE) {
			return NULL;
		}

		$user = new User($data->usr_user_id);
		$user->load_from_data($data, array_keys(User::$field_specifications));
		return $user;
	}

	/**
	 * The account holding $username, regardless of capitals, the live one first.
	 * A deleted account is returned only with $include_deleted, for the check
	 * that keeps a closed account's username taken.
	 */
	public static function GetByUsername($username, $include_deleted = false) {
		$username = strtolower(trim((string)$username));
		if ($username === '') {
			return NULL;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT * FROM usr_users WHERE LOWER(usr_username) = ?'
			. ($include_deleted ? '' : ' AND usr_delete_time IS NULL')
			. ' ORDER BY usr_delete_time IS NOT NULL, usr_user_id LIMIT 1');
		$q->execute(array($username));
		$data = $q->fetch(PDO::FETCH_OBJ);
		if ($data === FALSE) {
			return NULL;
		}
		$user = new User($data->usr_user_id);
		$user->load_from_data($data, array_keys(User::$field_specifications));
		return $user;
	}

	/**
	 * The live account a person signing in means by what they typed: text with
	 * an @ is an email, anything else a username (a username never holds an @).
	 * Never a deleted account. Every sign-in path that starts from typed text
	 * asks this; GetByEmail() is for "who has this address". Text holding a NUL,
	 * or that is not UTF-8, names nobody.
	 */
	public static function GetByLogin($identifier) {
		$identifier = (string)$identifier;
		if (strpos($identifier, "\0") !== false || !mb_check_encoding($identifier, 'UTF-8')) {
			return NULL;
		}
		$identifier = trim($identifier);
		if ($identifier === '') {
			return NULL;
		}
		$user = strpos($identifier, '@') !== false
			? self::GetByEmail($identifier)
			: self::GetByUsername($identifier);
		return ($user && !$user->get('usr_delete_time')) ? $user : NULL;
	}

	/** 3 to 32 letters, digits, dots, dashes or underscores, starting with a letter or digit. */
	public static function IsValidUsername($username) {
		return is_string($username) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,31}$/', $username) === 1;
	}

	/** Who this account is, for a list or a picker: the email, else @username. */
	function login_label() {
		$email = (string)$this->get('usr_email');
		return $email !== '' ? $email : '@' . $this->get('usr_username');
	}

	/** A blank sign-in identifier is stored as NULL, never '', so blanks never collide. */
	function set($key, $value, $check_existance=TRUE) {
		if (($key === 'usr_email' || $key === 'usr_username') && is_string($value) && trim($value) === '') {
			$value = NULL;
		}
		parent::set($key, $value, $check_existance);
	}

	/**
	 * The rules every save keeps for the sign-in identifiers: an account has an
	 * email, a username, or both; a username has the allowed form; and neither
	 * may be one another account holds, a deleted account included, so a closed
	 * account's identifiers are never handed to someone else. Only an identifier
	 * this save sets (or a new row's) is checked, so an old row is never refused
	 * for a value it already had.
	 */
	private function check_identifiers() {
		$email = $this->get('usr_email');
		$username = $this->get('usr_username');
		if ($email === NULL && $username === NULL) {
			throw new DisplayableUserException('An account needs an email address or a username.');
		}
		if ($username !== NULL && $this->identifier_set_here('usr_username')) {
			if (!self::IsValidUsername($username)) {
				throw new DisplayableUserException('A username is 3 to 32 letters, digits, dots, dashes or underscores, starting with a letter or digit.');
			}
			$holder = self::GetByUsername($username, true);
			if ($holder && (int)$holder->key !== (int)$this->key) {
				throw new DisplayableUserException('The username "' . $username . '" is taken. Please choose another.');
			}
		}
		if ($email !== NULL && $this->identifier_set_here('usr_email')) {
			$holder = self::GetByEmail($email);
			if ($holder && (int)$holder->key !== (int)$this->key) {
				throw new DisplayableUserException($holder->get('usr_delete_time')
					? self::CLOSED_ACCOUNT_MESSAGE
					: 'Sorry, that email address "' . $email . '" has already been used.  Please try again.');
			}
		}
	}

	/**
	 * A deleted account comes back only while its identifiers are still its own:
	 * an old row can share an address with a live account (accounts made before
	 * the save rules), and the live-only unique index would refuse it with a
	 * database error instead of saying so.
	 */
	function undelete() {
		$email = self::GetByEmail((string)$this->get('usr_email'));
		$username = self::GetByUsername((string)$this->get('usr_username'));
		foreach (array('email address' => $email, 'username' => $username) as $what => $holder) {
			if ($holder && (int)$holder->key !== (int)$this->key && !$holder->get('usr_delete_time')) {
				throw new DisplayableUserException('This account cannot be restored: its ' . $what
					. ' now belongs to another account (user ' . (int)$holder->key . '). Change that account first.');
			}
		}
		return parent::undelete();
	}

	/**
	 * A changed address list is one is_ip_allowed() can use: a list whose every
	 * entry IpAddress::entryProblem() finds nothing wrong with, or no list at
	 * all. Every way of saving an account passes here (the admin page, the
	 * REST update), so a list nobody can match is refused where it is written,
	 * not found at the next sign-in. A list stored before is left alone.
	 */
	private function check_allowed_ips() {
		if (!in_array('usr_allowed_ips', $this->changed_columns(), true)) {
			return;
		}
		$list = self::allowed_ip_list($this->get('usr_allowed_ips'));
		if ($list === null) {
			throw new DisplayableUserException('Allowed Login IPs must be a list of addresses.');
		}
		foreach ($list as $entry) {
			$problem = is_string($entry) ? IpAddress::entryProblem($entry) : 'an entry that is not text';
			if ($problem !== null) {
				throw new DisplayableUserException('Allowed Login IPs: ' . $problem . '.');
			}
		}
	}

	private function identifier_set_here($column) {
		if ($this->key === NULL) {
			return true;
		}
		return in_array($column, $this->changed_columns(), true)
			&& strtolower((string)$this->access_stored($column)) !== strtolower((string)$this->get($column));
	}

	/**
	 * Argon2id parameters for every password-family hash this class makes.
	 * Production: PHP's defaults (64 MB, 4 passes) — an empty array. A harness
	 * test process (JOINERY_TEST_FAST_HASH, set by harness_boot, CLI only):
	 * cheap parameters, because half a second and 64 MB per hash turned
	 * fixture users and sign-in matrices into whole seconds of every gate run.
	 * The hash string carries its own parameters, so password_verify() never
	 * cares. The counterpart rule lives in check_password(): a marked process
	 * never REHASHES, or every production hash a test verified would be
	 * silently rewritten at test cost.
	 */
	/** One suite may opt back into rehash-on-login for its OWN fixture — the
	 *  session-keys suite proves the silent upgrade preserves session keys,
	 *  which needs the upgrade to actually run. Scoped and explicit; the
	 *  default stays off so no other suite can weaken a real row by accident. */
	public static $allow_test_rehash = false;

	public static function password_hash_options() {
		if (PHP_SAPI === 'cli' && defined('JOINERY_TEST_FAST_HASH')) {
			return array('memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1);
		}
		return array();
	}

	/**
	 * Spend the time a password check takes, for a sign-in naming no account:
	 * without it an unknown email is answered faster than a known one with a
	 * wrong password, which says which emails have accounts. The hash is of a
	 * random string nobody knows, made with the production Argon2id
	 * parameters, so the work matches a real check and never succeeds.
	 */
	const SPEND_CHECK_HASH = '$argon2id$v=19$m=65536,t=4,p=1$TU1xTDgvU3U4cktERjVvVQ$GpdtAY06bygnogDhbfbjplUHJ3XD0E/OAck099I7eVk';
	/** The same, with password_hash_options()'s test parameters: a test process's own hashes are made with those, so it spends what its real checks cost. */
	const SPEND_CHECK_HASH_TEST = '$argon2id$v=19$m=8192,t=1,p=1$UXNLOVBRTnQ3Z09HbFNObQ$leRhoMZa/91ojEhlHUuUsRaJwRkCn5RZebI61qBpQh4';

	public static function spend_password_check($password): void {
		password_verify(trim((string)$password), self::password_hash_options() ? self::SPEND_CHECK_HASH_TEST : self::SPEND_CHECK_HASH);
	}

	/** The fewest characters a new password may have. */
	const PASSWORD_MIN_LENGTH = 8;

	public static function GeneratePassword($password) {
		$password = trim($password);
		if (strlen($password) < self::PASSWORD_MIN_LENGTH) {
			throw new DisplayableUserException('Your password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters');
		}

		return password_hash($password, PASSWORD_ARGON2ID, self::password_hash_options());
	}

	/** The longest a signed-in session may go on guessing: ten wrong passwords an account in fifteen minutes. */
	const PASSWORD_CONFIRM_LIMIT = array(10, 900);

	/**
	 * The current password, asked again of someone who is signed in already.
	 * A session in the wrong hands must not become a way to guess it, so every
	 * page that asks shares one count for the account, whatever network the
	 * guesses come from. The count is its own: filling it keeps nobody from
	 * signing in. An empty field is no guess.
	 *
	 * @return string '' when it is right, else 'wrong' or 'limited' (not tried)
	 */
	function confirm_password($typed): string {
		$typed = is_string($typed) ? $typed : '';
		if ($typed === '') {
			return 'wrong';
		}
		list($max, $seconds) = self::PASSWORD_CONFIRM_LIMIT;
		$row = array('user_id' => (int)$this->key, 'key' => 'password:' . (int)$this->key);
		if (!RequestLogger::account_limit_state('password_confirm', $max, $seconds, $row['key'])['allowed']) {
			return 'limited';
		}
		if ($this->check_password($typed)) {
			return '';
		}
		RequestLogger::log('password_confirm', 'password_confirm', false, $row);
		return 'wrong';
	}

	/** What a page says when confirm_password() answers 'limited'. */
	const PASSWORD_CONFIRM_LIMITED = 'Too many wrong passwords. Please wait 15 minutes and try again.';

	/**
	 * True when $password is this account's. A good password that just
	 * crossed plain http marks the account (usr_password_exposed_time): every
	 * caller receives a password the person typed, whether at the sign-in, the
	 * API sign-in, a password change or a passkey enrolment.
	 */
	function check_password($password) {
		$ok = $this->check_password_hash($password);
		if ($ok && $this->key && PlainHttpPassword::exposing_request()) {
			$this->mark_password_exposed();
		}
		return $ok;
	}

	/** Record that this account's password just crossed plain http. */
	private function mark_password_exposed(): void {
		$now = gmdate('Y-m-d H:i:s');
		try {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'UPDATE usr_users SET usr_password_exposed_time = :t WHERE usr_user_id = :id');
			$q->execute(array(':t' => $now, ':id' => (int)$this->key));
			$this->set_as_stored('usr_password_exposed_time', $now);
			SessionControl::forget_user((int)$this->key);
		} catch (\Throwable $e) {
			error_log('mark_password_exposed: user ' . $this->key . ': ' . $e->getMessage());
		}
		unset($_SESSION['password_exposed']);
	}

	private function check_password_hash($password) {
		$password = trim($password);
		$stored = trim((string)$this->get('usr_password'));

		// Try modern PHP password_verify first (bcrypt or Argon2id)
		if (password_verify($password, $stored)) {
			// Silently upgrade hash to Argon2id if needed. Same plaintext, new
			// hash — not a credential change, so session keys must survive.
			// Never in a test process (password_hash_options() non-empty):
			// there every production hash "needs" a rehash by the cheap test
			// parameters, and acting on that would overwrite a real user's
			// strong hash with a weak one on the first test sign-in.
			if ((self::password_hash_options() === array() || self::$allow_test_rehash)
					&& password_needs_rehash($stored, PASSWORD_ARGON2ID)) {
				$this->suppress_session_key_revocation = TRUE;
				try {
					$this->set('usr_password', static::GeneratePassword($password));
					// The server's own decision, made before anyone is signed in:
					// the password just proved is the authority, not a session.
					SystemBase::server_initiated_write(function () { $this->save(); });
				} catch (Exception $e) {
					error_log('Password rehash failed for user ' . $this->key . ': ' . $e->getMessage());
				} finally {
					$this->suppress_session_key_revocation = FALSE;
				}
			}
			return true;
		}

		// Fall back to legacy phpass hashes and upgrade on success. Same
		// plaintext, new hash — not a credential change. Not in a test
		// process, for the same reason as above: the upgrade would write a
		// cheap-parameter hash onto a real row.
		require_once(PathHelper::getIncludePath('includes/PasswordHash.php'));
		$hasher = new PasswordHash(8, TRUE);
		if ($hasher->CheckPassword($password, $stored)) {
			if (self::password_hash_options() !== array() && !self::$allow_test_rehash) {
				return true;
			}
			$this->suppress_session_key_revocation = TRUE;
			try {
				$this->set('usr_password', static::GeneratePassword($password));
				$this->save();
			} catch (Exception $e) {
				error_log('Password rehash failed for user ' . $this->key . ': ' . $e->getMessage());
			} finally {
				$this->suppress_session_key_revocation = FALSE;
			}
			return true;
		}

		// An old hash, or an account with no password yet, is refused in no
		// time at all: that would say which emails have an account, as a
		// refusal for an unknown email must not (spend_password_check()).
		if (password_get_info($stored)['algo'] === null) {
			self::spend_password_check($password);
		}
		return false;
	}

	/**
	 * Check whether 2FA (TOTP) is enabled for this user
	 * Single source of truth: usr_totp_enabled_time IS NOT NULL
	 */
	function has_totp_enabled() {
		return !empty($this->get('usr_totp_enabled_time'));
	}

	/**
	 * The account's 2FA cadence (specs/mailbox_security_levels.md § 5.2):
	 * 'every_login' (the second factor is asked on each password sign-in) or
	 * 'sensitive_only' (sign-in is password-only; the factor is deferred to
	 * sensitive actions). Defaults to 'every_login' for any unrecognized value.
	 */
	function two_factor_cadence() {
		$v = strtolower(trim((string)$this->get('usr_2fa_cadence')));
		return $v === 'sensitive_only' ? 'sensitive_only' : 'every_login';
	}

	/**
	 * The account's verified external recovery address, or '' when none is set
	 * or the pending one is unverified (specs/mailbox_security_levels.md
	 * § Password reset). Only a verified address is a reset path — an unverified
	 * one is a claim, not a capability.
	 */
	function recovery_email() {
		if (empty($this->get('usr_recovery_email_verified_time'))) {
			return '';
		}
		return trim((string)$this->get('usr_recovery_email'));
	}

	/** True when the account holds a verified external recovery address. */
	function has_verified_recovery_email() {
		return $this->recovery_email() !== '';
	}

	/**
	 * Why this account may not be given another way in yet, in words for the
	 * person, or null when it may. A passkey, an authenticator app and a
	 * recovery address all outlive a password reset, so whoever registers with
	 * somebody else's address must not hold one when that person takes the
	 * account over: the address is confirmed first. Every door that adds one
	 * asks here (PasskeyService, security_logic, recovery_verify_logic).
	 *
	 * Either flag says the address was proved. Nothing is asked of an account
	 * with no email, which has nothing to prove, or on a site that cannot send
	 * mail, which has no way to ask.
	 */
	function confirm_email_first(): ?string {
		$email = trim((string)$this->get('usr_email'));
		if ($email === '' || $this->get('usr_is_activated') || $this->get('usr_email_is_verified')
				|| !EmailSender::canSendMail()) {
			return null;
		}
		return 'Confirm your email address first: open the link we mailed to ' . $email
			. '. Your Security page can send it again.';
	}

	/**
	 * True when the account has an active Sealed Vault (any Private
	 * mailbox). The vault-holder branch of the password-reset authorizers keys
	 * off this: reset re-issues the session, never the vault, so a vault holder's
	 * passkey reset additionally demands the account's second factor
	 * (specs/mailbox_security_levels.md § Password reset).
	 */
	function has_active_vault() {
		$vault_class = PathHelper::getIncludePath('data/user_encryption_vaults_class.php');
		if (!is_file($vault_class)) {
			return false;
		}
		require_once($vault_class);
		return UserEncryptionVault::loadForUser((int)$this->key) !== null;
	}

	/**
	 * Enable TOTP for this user. Stores the Base32 secret, sets enabled time,
	 * and saves.
	 *
	 * @param string $secret Base32-encoded TOTP secret (already validated against a TOTP code)
	 */
	function enable_totp($secret) {
		$this->set('usr_totp_secret', (new SecretBox())->seal(self::TOTP_SECRET_LOCATOR, (string)$secret));
		$this->set('usr_totp_enabled_time', gmdate('Y-m-d H:i:s'));
		$this->set('usr_totp_last_used_step', null);
		// A factor newer than a DNS recovery: sign-in asks for it from here.
		$this->set('usr_factor_recovery_until', null);
		$this->save();
	}

	/**
	 * Rotate the trusted-device HMAC key. Every outstanding trusted-device
	 * cookie embeds an HMAC under this key, so rotation signs them all out of
	 * the skip-second-factor grant at once — the shared revocation for every
	 * factor-removal event (forget trusted devices, TOTP turn-off, passkey
	 * revocation). The factors themselves are untouched.
	 */
	/**
	 * Make sure the account holds a readable second-factor key, minting one only
	 * when it holds none (or one that can no longer be opened). Written with one
	 * conditional UPDATE, never a full save(): a sign-in must not fail on an
	 * unrelated field, and two sign-ins completing at once agree on one key
	 * rather than each rotating away the other's proof. The stored value is
	 * then re-read, so this object and the row say the same thing.
	 */
	function ensure_second_factor_hmac_key(): void {
		if ($this->second_factor_hmac_key() !== null) {
			return;
		}
		$old = $this->get('usr_second_factor_hmac_key');
		$db = DbConnector::get_instance()->get_db_link();
		// A blank stored value counts as none, whichever way it was written.
		if ($old === null || $old === '') {
			$q = $db->prepare("UPDATE usr_users SET usr_second_factor_hmac_key = ?
				WHERE usr_user_id = ? AND (usr_second_factor_hmac_key IS NULL OR usr_second_factor_hmac_key = '')");
			$q->execute(array(self::new_sealed_hmac_key(), (int)$this->key));
		} else {
			$q = $db->prepare('UPDATE usr_users SET usr_second_factor_hmac_key = ?
				WHERE usr_user_id = ? AND usr_second_factor_hmac_key = ?');
			$q->execute(array(self::new_sealed_hmac_key(), (int)$this->key, $old));
		}
		SessionControl::forget_user((int)$this->key);
		$r = $db->prepare('SELECT usr_second_factor_hmac_key FROM usr_users WHERE usr_user_id = ?');
		$r->execute(array((int)$this->key));
		$this->set_as_stored('usr_second_factor_hmac_key', $r->fetchColumn());
	}

	function rotate_second_factor_hmac_key() {
		$this->set('usr_second_factor_hmac_key', self::new_sealed_hmac_key());
		$this->save();
	}

	/** A fresh contact-preferences link token: 128 random bits as 32 hex characters. */
	public static function new_authhash(): string {
		return bin2hex(random_bytes(16));
	}

	/** Where the two second-factor secrets live, as declared in settings.json sealed_secrets. */
	const TOTP_SECRET_LOCATOR = 'usr_users.usr_totp_secret';
	const HMAC_KEY_LOCATOR = 'usr_users.usr_second_factor_hmac_key';

	/** A fresh trusted-device signing key, sealed for storage. */
	private static function new_sealed_hmac_key(): string {
		return (new SecretBox())->seal(self::HMAC_KEY_LOCATOR, bin2hex(random_bytes(64)));
	}

	/**
	 * A stored second-factor secret, opened. Null when none is stored or it can no
	 * longer be opened (the database moved to a site with another secret_box_key);
	 * the caller treats that as not set. A value from before these were sealed reads
	 * as itself until the reconciler's next cold pass seals it.
	 */
	private function open_secret_column(string $column): ?string {
		$opened = (new SecretBox())->open($this->get($column));
		return in_array($opened['state'], array(SecretBox::OPEN_OK, SecretBox::OPEN_PLAINTEXT), true)
			&& (string)$opened['value'] !== '' ? (string)$opened['value'] : null;
	}

	/** The TOTP shared secret (Base32), or null. */
	function totp_secret(): ?string {
		return $this->open_secret_column('usr_totp_secret');
	}

	/** The key that signs this user's trusted-device cookies, or null until the first trust grant. */
	function second_factor_hmac_key(): ?string {
		return $this->open_secret_column('usr_second_factor_hmac_key');
	}

	/**
	 * Disable TOTP for this user. Clears all TOTP state and rotates the
	 * trusted-device HMAC key — removing a factor is the moment device trust
	 * re-earns.
	 */
	function disable_totp() {
		$this->clear_totp();
		$this->save();
	}

	/**
	 * disable_totp() without the save, for a caller that removes the app in
	 * the same save as another change (a DNS recovery sets the new password
	 * with it, so the account never holds the old password and no factor).
	 */
	function clear_totp() {
		$this->set('usr_totp_secret', null);
		$this->set('usr_totp_enabled_time', null);
		$this->set('usr_totp_backup_codes', null);
		$this->set('usr_totp_last_used_step', null);
		$this->set('usr_second_factor_hmac_key', self::new_sealed_hmac_key());
	}

	/**
	 * Verify a 6-digit TOTP code against the stored secret.
	 * Allows +-1 time-step window (30s each) for clock drift.
	 * Rejects codes from the same or earlier step than the last accepted code (replay prevention).
	 * On success the step is spent in the database (claim_totp_step()).
	 *
	 * @param string $code 6-digit TOTP code
	 * @return bool true if valid and not replayed
	 */
	function verify_totp($code) {
		$secret = $this->totp_secret();
		if (empty($secret)) {
			return false;
		}

		$code = preg_replace('/[\s-]+/', '', (string)$code);
		if (!preg_match('/^\d{6}$/', $code)) {
			return false;
		}

		require_once(PathHelper::getComposerAutoloadPath());

		$totp = \OTPHP\TOTP::createFromSecret($secret);

		$current_step = (int)floor(time() / 30);
		$last_used = (int)$this->get('usr_totp_last_used_step');

		// Try current and +-1 step
		for ($delta = -1; $delta <= 1; $delta++) {
			$candidate_step = $current_step + $delta;
			if ($candidate_step <= $last_used) {
				continue; // Replay prevention
			}
			$ts = $candidate_step * 30;
			if (hash_equals($totp->at($ts), $code)) {
				return $this->claim_totp_step($candidate_step);
			}
		}

		return false;
	}

	/**
	 * Spend a time step: true for the one request that moves the account's
	 * last used step on to it. The comparison and the write are one statement,
	 * so of two requests carrying the same code at the same moment one signs
	 * in and the other is refused as a replay. The code just proved is the
	 * authority; nobody is signed in yet.
	 */
	private function claim_totp_step(int $step): bool {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE usr_users SET usr_totp_last_used_step = :step
			  WHERE usr_user_id = :id AND usr_delete_time IS NULL
			    AND (usr_totp_last_used_step IS NULL OR usr_totp_last_used_step < :step_before)');
		$q->execute(array(':step' => $step, ':step_before' => $step, ':id' => (int)$this->key));
		SessionControl::forget_user((int)$this->key);
		$won = $q->rowCount() === 1;
		if (!$won) {
			// What the other request left, so totp_code_already_used() can say why.
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT usr_totp_last_used_step FROM usr_users WHERE usr_user_id = ?');
			$q->execute(array((int)$this->key));
			$step = (int)$q->fetchColumn();
		}
		$this->set_as_stored('usr_totp_last_used_step', $step);
		return $won;
	}

	/**
	 * Whether $code is the right code for a step this account has already
	 * signed in with (one verify_totp() refuses as a replay), within the same
	 * window verify_totp() accepts. Only says why a refusal happened, so the
	 * page can say "that code was just used" rather than "did not match"; it
	 * never lets a code through.
	 */
	function totp_code_already_used($code) {
		$secret = $this->totp_secret();
		$code = preg_replace('/[\s-]+/', '', (string)$code);
		if (empty($secret) || !preg_match('/^\d{6}$/', $code)) {
			return false;
		}
		require_once(PathHelper::getComposerAutoloadPath());
		$totp = \OTPHP\TOTP::createFromSecret($secret);
		$current_step = (int)floor(time() / 30);
		$last_used = (int)$this->get('usr_totp_last_used_step');
		for ($delta = -1; $delta <= 1; $delta++) {
			$candidate_step = $current_step + $delta;
			if ($candidate_step <= $last_used && hash_equals($totp->at($candidate_step * 30), $code)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Generate 10 backup codes, store Argon2id hashes in usr_totp_backup_codes,
	 * and return the plaintext codes for one-time display to the user.
	 * Display format is XXXX-XXXX (8 alphanumeric chars + dash for readability).
	 * Hashes are computed against the canonical (dash-stripped) form.
	 *
	 * @return array<string> Array of 10 plaintext codes formatted as XXXX-XXXX
	 */
	function generate_backup_codes() {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // Skip 0/O, 1/I/L for readability
		$display_codes = [];
		$hashes = [];
		for ($i = 0; $i < 10; $i++) {
			$raw = '';
			for ($j = 0; $j < 8; $j++) {
				$raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
			}
			$display_codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
			$hashes[] = password_hash($raw, PASSWORD_ARGON2ID, User::password_hash_options());
		}
		$this->set('usr_totp_backup_codes', json_encode($hashes));
		$this->save();
		return $display_codes;
	}

	/**
	 * Verify a backup code against the stored hashes. Strips dashes and
	 * whitespace before comparison so users can paste with or without the dash.
	 * On success the used code is taken out of the stored list, in one
	 * statement: of two requests carrying the same code, one is accepted.
	 *
	 * @param string $code 8-character backup code (with or without dash)
	 * @return bool true if valid
	 */
	function verify_backup_code($code) {
		$code = strtoupper(preg_replace('/[\s-]+/', '', (string)$code));
		if (!preg_match('/^[A-Z0-9]{8}$/', $code)) {
			return false;
		}

		$hashes = $this->get('usr_totp_backup_codes');
		if (is_string($hashes)) {
			$hashes = json_decode($hashes, true);
		}
		if (!is_array($hashes) || empty($hashes)) {
			return false;
		}

		foreach ($hashes as $hash) {
			if (is_string($hash) && password_verify($code, $hash)) {
				// The backup code just proved is the authority; nobody is signed in yet.
				$q = DbConnector::get_instance()->get_db_link()->prepare(
					'UPDATE usr_users SET usr_totp_backup_codes = usr_totp_backup_codes - :used::text
					  WHERE usr_user_id = :id AND usr_delete_time IS NULL
					    AND jsonb_exists(usr_totp_backup_codes, :held)
					  RETURNING usr_totp_backup_codes');
				$q->execute(array(':used' => $hash, ':held' => $hash, ':id' => (int)$this->key));
				$left = $q->fetchColumn();
				SessionControl::forget_user((int)$this->key);
				if ($left === false) {
					return false;
				}
				$this->set_as_stored('usr_totp_backup_codes', $left);
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if the given IP address is allowed to login for this user.
	 * Each entry is an address in any spelling, a prefix of either family
	 * (104.23.253.0/24, 2001:db8:abcd::/48) or an IPv4 wildcard (104.23.*);
	 * IpAddress::matchesEntry() reads them.
	 *
	 * @param string $ip The IP address to check
	 * @return bool True if allowed (no list = no limit). A stored value that is
	 *         not a list allows nobody: a limit was meant and cannot be read.
	 */
	function is_ip_allowed($ip) {
		$allowed_ips = self::allowed_ip_list($this->get('usr_allowed_ips'));
		if ($allowed_ips === null) {
			error_log('Allowed login addresses of user ' . (int)$this->key . ' cannot be read: nobody is let in until the list is saved again.');
			return false;
		}
		if (!$allowed_ips) {
			return true;
		}
		foreach ($allowed_ips as $allowed) {
			if (is_string($allowed) && IpAddress::matchesEntry((string)$ip, $allowed)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * usr_allowed_ips as the list it holds: empty when no limit is set (NULL,
	 * an empty text, JSON null, [] or {}), null when it holds something else.
	 */
	private static function allowed_ip_list($stored): ?array {
		if ($stored === null || $stored === '') {
			return array();
		}
		if (is_string($stored)) {
			$stored = json_decode($stored, true);
			if ($stored === null) {
				return json_last_error() === JSON_ERROR_NONE ? array() : null;
			}
		}
		return is_array($stored) && array_is_list($stored) ? $stored : null;
	}

	/**
	 * Mark the account's address verified. $method names how it was proved
	 * (activation, password_reset, email_change, admin); with one, and a save,
	 * account.email_verified fires after the save so a plugin can act on the
	 * proof (spec email_lists_plugin G16). $source_user_id is who acted: the
	 * member by default, the admin for method admin.
	 *
	 * The signal fires when this returns. With $use_transaction FALSE inside a
	 * caller's own transaction that is before the commit, so such a caller
	 * passes no $method and dispatches the signal itself after committing.
	 */
	function email_verify_user($use_transaction=TRUE, $and_save=TRUE, $method=NULL, $source_user_id=NULL) {
		$verify = function () use ($and_save) {
			$this->set('usr_is_activated', TRUE);
			$this->set('usr_email_is_verified', TRUE);
			$this->set('usr_email_is_verified_time', 'now');

			if ($and_save) {
				$this->save();
			}
		};
		$use_transaction ? DbConnector::transaction($verify) : $verify();

		if ($method !== NULL && $and_save) {
			SignalBus::dispatch('account.email_verified', array(
				'user_id'        => (int)$this->key,
				'email'          => (string)$this->get('usr_email'),
				'method'         => (string)$method,
				'source_user_id' => (int)($source_user_id !== NULL ? $source_user_id : $this->key),
			));
		}
	}

	function display_name() {

		if($this->get('usr_first_name') || $this->get('usr_last_name')){		
			$returnval = trim($this->get('usr_first_name') . ' ' . $this->get('usr_last_name'));
			if($this->get('usr_nickname')){
				$returnval .= ' ('. $this->get('usr_nickname').')';
			}
		}
		else if($this->get('usr_nickname')){
			$returnval = ' ('. $this->get('usr_nickname').')';	
		}
		else if($this->get('usr_organization_name')){
			$returnval = $this->get('usr_organization_name');
		}
		else{
			$returnval = 'Unnamed User';
		}

		return $returnval;
		
	}

	/**
	 * A program's account: no sign-in on the website or by password over the
	 * API, by any door; its machine API keys and its email keep working.
	 */
	function is_machine_account(): bool {
		return (bool)$this->get('usr_is_machine');
	}

	/** What a person whose account waits_for_sign_ups() is told. */
	const SIGN_UPS_CLOSED = 'This site is not taking sign-ups at the moment, and nobody has signed up with this address. What the site sends you still arrives. If you need to sign in, contact the site.';

	/**
	 * Whether nobody has signed up with this account: a booking, a waiting
	 * list, a newsletter or an order made it in passing. The account shows it
	 * by itself, so there is no mark to keep right: it has no password, never
	 * had a passkey, has no authenticator app, and nobody gave it a level. A
	 * passkey taken away counts as one: its person was here, and may come back
	 * by choosing a password.
	 */
	function never_signed_up(): bool {
		return trim((string)$this->get('usr_password')) === '' && !$this->has_totp_enabled()
			&& !Access::allows(Access::staffLevel(), (int)$this->get('usr_permission'))
			&& !($this->key && Passkey::ever_held_by((int)$this->key));
	}

	/**
	 * Whether this account cannot be signed in to until the site takes
	 * sign-ups (register_active). Choosing a first password is signing up, so
	 * it follows the same setting, asked when the person tries: nothing on the
	 * account has to change when the setting does. One person is let in sooner
	 * by let_in(). Asked where every website sign-in opens its session
	 * (SessionControl::store_session_variables()) and where a mailed code sets
	 * a password (password_reset_2_logic).
	 */
	function waits_for_sign_ups(): bool {
		return !Globalvars::get_instance()->get_setting('register_active') && $this->never_signed_up();
	}

	/**
	 * Whether a visitor who types this account's address (an order, a booking,
	 * a waiting list) has to sign in to it first. Typing an address proves
	 * nothing about owning it, so they do, except where nobody can sign in to
	 * it (waits_for_sign_ups()): there it is taken as an address with no
	 * account is, and no session is ever opened on it.
	 */
	function needs_sign_in_by($signed_in_id): bool {
		return (int)$this->key !== (int)$signed_in_id && !$this->waits_for_sign_ups();
	}

	/**
	 * Let this account's person sign in, whether or not the site takes
	 * sign-ups: a password nobody knows stands where they have chosen none, so
	 * Forgot password works for them as for any member. For whoever decided it
	 * (a staff member, a paid order, a home site's sign-in); returns whether
	 * anything had to change. Read from the database first: a password chosen
	 * meanwhile stays.
	 */
	function let_in(): bool {
		$stored = new User((int)$this->key, TRUE);
		if (!$stored->never_signed_up()) {
			return false;
		}
		$stored->set('usr_password', self::GeneratePassword(bin2hex(random_bytes(32))));
		// Nobody chose a password: what choosing one ends (a link already
		// mailed, a recovery under way) goes on.
		$stored->suppress_session_key_revocation = TRUE;
		SystemBase::rule_checked_write(function () use ($stored) { $stored->save(); });
		$this->set_as_stored('usr_password', $stored->get('usr_password'));
		$this->loaded_password_hash = $this->get('usr_password');
		return true;
	}

	function actions_allowed() {
		if ($this->get('usr_is_disabled')) {
			return FALSE;
		}
		return TRUE;
	}

	/** A user owns their own row: the owner rule reads the key, not a column. */
	public function access_owner_is($user_id): bool {
		return $this->key !== NULL && (int)$user_id > 0 && (int)$this->key === (int)$user_id;
	}

	function authenticate_write($data) {
		$actor = (int)$data['current_user_permission'];
		if (!$this->access_owner_is($data['current_user_id'] ?? 0)) {
			if (!Access::allows(static::access_level('write'), $actor)) {
				throw new SystemAuthenticationError(
					'Changing a user needs level ' . static::access_level('write') . '.');
			}
			// The target rule: staff change only a user strictly below their own
			// level, so a 9 cannot reset a 10's password and sign in as them. 10 is
			// exempt, so two owners can manage each other.
			if (!Access::allows(10, $actor) && $this->key && Access::allows($actor, $this->stored_permission())) {
				throw new SystemAuthenticationError(
					'Only a user above level ' . $this->stored_permission() . ' may change this user.');
			}
		}
		// And grant at most their own level, to anyone, themselves included.
		$granted = (int)$this->get('usr_permission');
		if (!Access::allows(10, $actor) && $granted !== $this->stored_permission()
			&& !Access::allows($granted, $actor)) {
			throw new SystemAuthenticationError(
				'A user at level ' . $actor . ' cannot grant level ' . $granted . '.');
		}
	}

	/** The level this user holds in the database (0 for one not saved yet). */
	private function stored_permission(): int {
		if (!$this->key) {
			return 0;
		}
		if ($this->loaded_permission === NULL) {
			$db = DbConnector::get_instance()->get_db_link();
			$q = $db->prepare('SELECT usr_permission FROM usr_users WHERE usr_user_id = ?');
			$q->execute(array($this->key));
			$this->loaded_permission = (int)$q->fetchColumn();
		}
		return $this->loaded_permission;
	}

	/** usr_permission as loaded; NULL until a load (stored_permission() reads it then). */
	private $loaded_permission = NULL;

	function load() {
		$result = parent::load();
		$this->loaded_password_hash = ($this->data !== NULL && isset($this->data->usr_password))
			? $this->data->usr_password : NULL;
		$this->loaded_could_act = $this->data !== NULL ? ($this->actions_allowed() === TRUE) : NULL;
		$this->remember_profile();
		return $result;
	}

	function load_from_data($data, $fields) {
		parent::load_from_data($data, $fields);
		$this->loaded_password_hash = $this->get('usr_password');
		$this->loaded_could_act = ($this->actions_allowed() === TRUE);
		$this->remember_profile();
	}

	/** The profile fields whose change is the account.updated signal. */
	const PROFILE_FIELDS = array('first_name', 'last_name', 'nickname', 'organization_name', 'email', 'timezone');

	/** The profile as loaded, to tell what a save changed; null for a user not loaded. */
	private $loaded_profile = NULL;

	private function remember_profile(): void {
		$this->loaded_profile = array();
		foreach (self::PROFILE_FIELDS as $field) {
			$this->loaded_profile[$field] = (string)$this->get('usr_' . $field);
		}
		$this->loaded_permission = $this->data !== NULL ? (int)$this->get('usr_permission') : NULL;
		$this->loaded_could_approve = Access::allows(SandboxConsent::APPROVER_PERMISSION, (int)$this->get('usr_permission'))
			&& !$this->get('usr_is_disabled');
	}

	/**
	 * Tell the address an account had that it has a different one now (or
	 * none): how the real owner hears of a change they did not make. Called by
	 * save() for every change of usr_email on an existing account, whoever
	 * made it: the member's confirmed change, a staff edit, the account's home
	 * site at a single sign-on. The new address is shown masked, so the
	 * notice does not hand it to whoever reads the old inbox.
	 *
	 * A notice that cannot be sent never fails the save: it is logged.
	 */
	private function tell_old_address(string $old_email): void {
		$old_email = strtolower(trim($old_email));
		$new_email = strtolower(trim((string)$this->get('usr_email')));
		if ($old_email === '' || $old_email === $new_email) {
			return;
		}
		$now = 'The account now has no email address.';
		if ($new_email !== '') {
			$at = strrpos($new_email, '@');
			$now = 'It is now ' . ($at ? substr($new_email, 0, 1) . '***' . substr($new_email, $at) : '***') . '.';
		}
		try {
			$message = EmailMessage::fromTemplate('email_changed_notice', array(
				'new_address_line' => $now,
				'web_dir'          => LibraryFunctions::get_absolute_url(''),
				'recipient'        => $this->export_as_array(),
			));
			$message->to($old_email);
			(new EmailSender())->send($message);
		} catch (Throwable $e) {
			error_log('[EMAIL_CHANGED_NOTICE] not sent for user ' . (int)$this->key . ': ' . $e->getMessage());
		}
	}

	/** Whether, as loaded, this user's approval of a sandboxed plugin stood. */
	private $loaded_could_approve = FALSE;

	function save($debug=false) {
		// A changed hash on an existing, previously loaded user is a credential
		// change — the single choke point for every password-changing flow.
		$password_changed = ($this->key !== NULL
			&& $this->loaded_password_hash !== NULL
			&& $this->get('usr_password') !== NULL
			&& $this->get('usr_password') !== $this->loaded_password_hash);

		// A password chosen in a request that carried it across plain http
		// crossed unprotected too: the account is marked. A real change made
		// any other way (HTTPS, the server itself, the console) clears the
		// mark. A silent rehash at sign-in is the same password: no change.
		$clears_exposure = FALSE;
		$first_password = $this->loaded_password_hash === NULL && $this->get('usr_password') !== NULL;
		$new_password = ($password_changed || $first_password) && !$this->suppress_session_key_revocation;
		if ($new_password) {
			if (PlainHttpPassword::exposing_request()) {
				$this->set('usr_password_exposed_time', gmdate('Y-m-d H:i:s'));
			} elseif ($this->get('usr_password_exposed_time') !== NULL) {
				$this->set('usr_password_exposed_time', NULL);
				$clears_exposure = TRUE;
			}
		}

		// Only what this save set counts as a change: the copy is read back
		// after the save, so a field another save changed since this copy was
		// loaded is not this save's change.
		$set_by_caller = $this->changed_columns();

		// A changed email on an existing account is stamped: a DNS account
		// recovery gets past a second factor only for an address that has
		// stood for 30 days (DnsRecovery::mayWaiveFactor()).
		$email_changed = $this->key !== NULL && $this->loaded_profile !== NULL
			&& in_array('usr_email', $set_by_caller, true)
			&& strtolower(trim((string)$this->get('usr_email'))) !== strtolower(trim($this->loaded_profile['email']));
		if ($email_changed) {
			$this->set('usr_email_changed_time', gmdate('Y-m-d H:i:s'));
		}
		$recovery_changed = $this->key !== NULL && in_array('usr_recovery_email', $set_by_caller, true)
			&& $this->value_changes('usr_recovery_email');
		// The confirmed mark is the old address's: a new one starts without it,
		// unless this save says it was confirmed too.
		if ($recovery_changed && !in_array('usr_recovery_email_verified_time', $set_by_caller, true)
				&& strtolower(trim((string)$this->access_stored('usr_recovery_email'))) !== strtolower(trim((string)$this->get('usr_recovery_email')))) {
			$this->set('usr_recovery_email_verified_time', NULL);
		}

		$this->check_identifiers();
		$this->check_allowed_ips();
		parent::save($debug);
		// The session's copy of this row is out of date from here.
		SessionControl::forget_user((int)$this->key);
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		// A new password or address ends the links mailed before it: a change of
		// address or a recovery address asked for, a password reset. A first password on an account
		// that had none counts; a silent rehash at sign-in is the same password.
		$password_set = $this->loaded_profile !== NULL && !$this->suppress_session_key_revocation
			&& in_array('usr_password', $set_by_caller, true) && $this->get('usr_password') !== NULL
			&& $this->get('usr_password') !== $this->loaded_password_hash;
		if ($email_changed || $password_set) {
			Activation::endAccountLinks($this->key);
		}
		// Nor does a link outlive the address it went to: a signup link mailed
		// to the old one would confirm the new one, and a reset mailed to a
		// recovery address given up would still set the password.
		if ($email_changed) {
			Activation::deleteUserCodes($this->key, Activation::EMAIL_VERIFY);
		}
		if ($recovery_changed) {
			Activation::deleteUserCodes($this->key, Activation::PASSWORD_RESET);
		}

		// A DNS recovery waiting on the old address stops with it.
		if ($email_changed) {
			DnsRecovery::cancelFor((int)$this->key, DnsRecovery::REASON_EMAIL_CHANGED);
		}
		// One waiting to set a password stops when another is set.
		if ($password_set) {
			DnsRecovery::notePasswordChanged((int)$this->key);
		}

		// A superadmin demoted or disabled by this save: the sandboxed plugins
		// they approved stop acting as them (SandboxCredentials).
		if ($this->loaded_profile !== NULL && $this->loaded_could_approve
				&& (!Access::allows(SandboxConsent::APPROVER_PERMISSION, (int)$this->get('usr_permission')) || $this->get('usr_is_disabled'))) {
			$this->loaded_could_approve = FALSE;
			SandboxCredentials::lapseApprovalsOf((int)$this->key);
		}

		// A loaded user whose profile this save changed: the account.updated
		// signal, naming what changed.
		if ($this->loaded_profile !== NULL) {
			$changed = array();
			foreach (self::PROFILE_FIELDS as $field) {
				if (in_array('usr_' . $field, $set_by_caller, true)
						&& (string)$this->get('usr_' . $field) !== $this->loaded_profile[$field]) {
					$changed[] = $field;
				}
			}
			if ($changed) {
				if (in_array('email', $changed, true)) {
					$this->tell_old_address($this->loaded_profile['email']);
				}
				$this->remember_profile();
				SignalBus::dispatch('account.updated', array(
					'user_id'        => (int)$this->key,
					'display_name'   => $this->display_name(),
					'email'          => (string)$this->get('usr_email'),
					'changed'        => implode(',', $changed),
					'source_user_id' => isset($_SESSION['usr_user_id']) ? (int)$_SESSION['usr_user_id'] : null,
				));
			}
		} else {
			// Saved without being loaded (a new account): what it holds now
			// is what a later save on this same object is compared with.
			$this->remember_profile();
		}

		// Revoke all active API session keys when the password changes —
		// the lost-phone / compromised-credential path. Machine keys survive
		// (an admin changing their password must not break integrations).
		if ($password_changed && !$this->suppress_session_key_revocation) {
			require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
			ApiKey::RevokeSessionKeysForUser($this->key);
			// And every other way back in: the other browser sessions, and the
			// remembered devices but this one.
			// A password that crossed plain http takes this browser's
			// remembered device and session id with it: their cookies crossed
			// unprotected too.
			SessionControl::get_instance()->end_other_sessions($this, !$clears_exposure);
		}
		if ($new_password && $this->key) {
			unset($_SESSION['password_exposed']);
		}
		// Disabled by this save (by the person or an admin): every remembered
		// browser and every other session goes, so re-enabling the account later
		// brings back no browser that was signed in before. This browser's own
		// remembered device goes too; a disabled account acts nowhere anyway.
		$could_act = ($this->actions_allowed() === TRUE);
		if ($this->key && $this->loaded_could_act === TRUE && !$could_act) {
			SessionControl::get_instance()->end_other_sessions($this, false);
			$this->end_vault_access();
		}
		$this->loaded_could_act = $could_act;
		$this->loaded_password_hash = $this->get('usr_password');
		$this->loaded_permission = (int)$this->get('usr_permission');

		// The token in this user's mailing-list footer links (contact preferences):
		// random, so no one can work out another user's link.
		if($this->get('usr_authhash') === NULL){
			$authhash = self::new_authhash();
			$sql = "UPDATE usr_users SET usr_authhash = :usr_authhash WHERE usr_user_id = :usr_user_id";

			try{
				$q = $dblink->prepare($sql);
				$q->bindParam(':usr_authhash', $authhash, PDO::PARAM_STR);
				$q->bindParam(':usr_user_id', $this->key, PDO::PARAM_INT);
				$q->execute();
				$this->set_as_stored('usr_authhash', $authhash);
				SessionControl::forget_user((int)$this->key);
			}
			catch(PDOException $e){
				$dbhelper->handle_query_error($e);
			}
		}
	}

	// Set the default address for the user to the given address
	function set_default_address($address_id, $use_transaction=TRUE) {
		Address::SetDefaultAddressForUser($this->key, $address_id, $use_transaction);
	}

	function get_default_address() {
		return Address::GetDefaultAddressForUser($this->key);
	}

	function phone() {
		if ($phone = $this->get_default_phone()) {
			return $phone;
		}
		return NULL;
	}

	function address() {
		$default_address = $this->get_default_address();
		if ($default_address) {
			return new Address($default_address, TRUE);
		}
		return NULL;
	}

	function get_default_phone() {
		if($this->get('usr_phn_phone_number_id')){
			$phone = new PhoneNumber($this->get('usr_phn_phone_number_id'), TRUE);
			return $phone;
		}
		else{
			return FALSE;
		}
	}

	/**
	 * A soft-deleted user's keys stop authenticating, so the same refusal as
	 * permanent_delete() applies: see refuse_while_scoped_key_is_live(). The
	 * sandboxed plugins they approved lapse, as on a demotion.
	 */
	/**
	 * A user row written column by column is a changed row like any other:
	 * the session's copy of it (SessionControl::get_user()) is dropped.
	 */
	public static function updateColumns(int $id, array $columns): void {
		parent::updateColumns($id, $columns);
		SessionControl::forget_user($id);
	}

	function soft_delete(){
		if($this->key === NULL || $this->key === ''){
			return parent::soft_delete();
		}
		$this->refuse_while_scoped_key_is_live();
		$result = parent::soft_delete();
		SessionControl::forget_user((int)$this->key);
		if($result){
			SandboxCredentials::lapseApprovalsOf((int)$this->key);
			$this->end_vault_access();
		}
		return $result;
	}

	/**
	 * Every open unlock window of this account ends, and every phone that opens
	 * its Private content by itself stops: the account was disabled or deleted.
	 */
	private function end_vault_access(): void {
		VaultUnlock::lockAll((int)$this->key);
		AppUnlock::forget((int)$this->key);
	}

	/**
	 * Refuse to delete an account that owns a live scoped machine key. Such a
	 * key is another machine's credential for one job (a DNS server reading
	 * its snapshot, an integration reading one model), and it acts as this
	 * account. Deleting the account would silently cut that machine off, and
	 * permanent deletion would take the key with it; the key is deleted
	 * first, on its own page.
	 *
	 * A sandboxed plugin's key is not refused: deleting the admin who approved
	 * the plugin ends that approval, as demoting them does, and the plugin
	 * waits on another admin's (SandboxConsent::approver()).
	 */
	private function refuse_while_scoped_key_is_live(){
		require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
		$keys = new MultiApiKey(array(
			'user_id' => $this->key,
			'type' => ApiKey::TYPE_MACHINE,
			'deleted' => false,
		));
		$now_utc = gmdate('Y-m-d H:i:s');
		foreach($keys as $key){
			// A key that is switched off or past its expiry is in use by nothing.
			$expired = $key->get('apk_expires_time') && $key->get('apk_expires_time') < $now_utc;
			if($key->is_scoped() && $key->get('apk_is_active') && !$expired && $key->sandbox_plugin() === null){
				throw new SystemDisplayableError(
					'This account owns the key "' . $key->get('apk_name') . '", which is limited to '
					. $key->scope_label() . ' and is in use by another machine. Delete that key first, at '
					. '/admin/admin_api_key?apk_api_key_id=' . (int)$key->key
					. '; deleting the account would cut that machine off.');
			}
		}
	}

	/** The rules' preview, plus the protected chats permanent_delete() takes as well. */
	public function permanent_delete_dry_run() {
		$results = parent::permanent_delete_dry_run();
		$conversations = $this->key ? Conversation::protected_only_member((int)$this->key) : array();
		if ($conversations) {
			foreach ($conversations as $conversation) {
				$results['total_affected'] += $conversation->permanent_delete_dry_run()['total_affected']
					+ count($conversation->file_ids());
			}
			$results['dependencies'][] = array(
				'table'        => 'cnv_conversations',
				'column'       => 'cnv_conversation_id',
				'count'        => count($conversations),
				'action'       => 'permanent_delete',
				'action_value' => null,
				'message'      => 'Protected chats with no other member. Their messages and photos are deleted and cannot be recovered.',
			);
		}
		return $results;
	}

	function permanent_delete($debug=false){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		// No key, no row: the delete already happened, or the object was never
		// saved. Either way there is nothing left to remove, and the cascade
		// prep below cannot run without one — it would ask Group to drop member
		// '' and get back an exception about a missing id, which describes the
		// empty key rather than the double delete that produced it.
		if($this->key === NULL || $this->key === ''){
			return true;
		}

		if(User::is_placeholder($this->key)){
			throw new SystemAuthenticationError(
					'You cannot delete this user.');
		}

		$this->refuse_while_scoped_key_is_live();
		// Asked before the group removals and the cascade below, which the
		// parent's delete would ask only after they ran.
		$this->guard_raw_write('permanent_delete');
		if(!$debug){
			$this->end_vault_access();
		}

		$this_transaction = false;
		if(!$dblink->inTransaction()){
			$dblink->beginTransaction();
			$this_transaction = true;
		}

		// A deletion that fails must ROLL BACK before it propagates. A dependent
		// rule can legitimately refuse this delete (a protected mailbox refusing
		// to lose its only member, say), and without this the refusal escaped
		// with the transaction still open — so every later statement in the
		// request ran inside a doomed transaction and quietly did nothing.
		try {
			//DELETE ANY GROUP MEMBERSHIPS
			$groups = Group::get_groups_in_category('user', false, 'objects');
			foreach($groups as $group){
				$group->remove_member($this->key);
			}

			//DELETE CALENDAR OWNERSHIP: schedules + native entries (polymorphic owner,
			//so not reachable by the generic FK cascade — see CalendarSubject::purge).
			if(!$debug){
				require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
				CalendarSubject::user($this->key)->purge();
			}

			//DELETE THE DRIVE. A member's Drive is owned content — private storage
			//that is meaningless without its owner — so it goes with them. Left to
			//the generic FK rules, folders and Drive files were re-homed under the
			//USER_DELETED tombstone, where they piled up (17 folders and 644 files
			//on dev by 2026-09-02) and collided on the per-owner sibling-name
			//index, so the delete itself failed. The tree walk releases blob
			//references the way "delete forever" does; files from other sources
			//(uploads referenced by surviving content) keep the set_value rule.
			if(!$debug){
				require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
				$q = $dblink->prepare("SELECT fol_folder_id FROM fol_folders WHERE fol_usr_user_id = ? AND fol_parent_folder_id IS NULL");
				$q->execute(array($this->key));
				foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $fol_id) {
					$root_folder = DriveHelper::load_folder((int)$fol_id);
					if ($root_folder) {
						DriveHelper::permanent_delete_tree(DriveHelper::ENTITY_FOLDER, $root_folder);
					}
				}
				$q = $dblink->prepare("SELECT fil_file_id FROM fil_files WHERE fil_usr_user_id = ? AND fil_source = ? AND fil_fol_folder_id IS NULL");
				$q->execute(array($this->key, File::SOURCE_DRIVE));
				foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $fil_id) {
					$root_file = DriveHelper::load_file((int)$fil_id);
					if ($root_file) {
						DriveHelper::permanent_delete_tree(DriveHelper::ENTITY_FILE, $root_file);
					}
				}
			}

			//DELETE THE PROTECTED CHATS NOBODY IS LEFT IN. Their messages and photos
			//open only with a member's key, and this is the last member's.
			if(!$debug){
				Conversation::delete_protected_left_by((int)$this->key);
			}

			//DO ANY PREP ABOVE THIS LINE
			SessionControl::forget_user((int)$this->key);
			parent::permanent_delete($debug);
		} catch (\Throwable $e) {
			if($this_transaction && $dblink->inTransaction()){
				$dblink->rollBack();
			}
			throw $e;
		}

		if($this_transaction){
			$dblink->commit();
		}

		return true;

	}
	
	//TESTS FOR THIS CLASS
	static function test($debug=false, $verbose=false, $read_only=false){
		parent::test($debug, $verbose, $read_only);
		
		// Skip test database operations in read-only mode
		if ($read_only) {
			return true;
		}
		
		$dbhelper = DbConnector::get_instance();
		$dbhelper->set_test_mode();
		$dblink = $dbhelper->get_db_link();		
		
		$email = LibraryFunctions::random_string(10).'@test.com';
		//NEW USER
		
		$data = array(
			'usr_first_name' => LibraryFunctions::random_string(10),
			'usr_last_name' => LibraryFunctions::random_string(10),
			'usr_email' => $email,
			'password' => 'testpass',
			'send_emails' => false
		);
		$user = User::CreateNew($data);
	
		$user = User::GetByEmail($email);
		if(!$user){
			$dbhelper->close_test_mode(); 
			return false;
		}

		$user->permanent_delete();

		$user = User::GetByEmail($email);
		if($user){
			$dbhelper->close_test_mode(); 
			return false;
		}
		
		$dbhelper->close_test_mode();

		return true;

	}

	// ===== Entity Photo Methods =====

	/**
	 * Set a photo as the primary photo for this user
	 *
	 * @param int $photo_id EntityPhoto ID to set as primary
	 */
	function set_primary_photo($photo_id) {
		// Only one of this user's own photos (EntityPhoto::fileOfPhotoFor()).
		$this->set('usr_pic_picture_id', EntityPhoto::fileOfPhotoFor($photo_id, 'user', $this->key));
		$this->save();
	}

	/**
	 * Clear the primary photo for this user
	 */
	function clear_primary_photo() {
		$this->set('usr_pic_picture_id', NULL);
		$this->save();
	}

	/**
	 * Get all photos for this user
	 *
	 * @return MultiEntityPhoto
	 */
	function get_photos() {
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'user', 'entity_id' => $this->key, 'deleted' => false],
			['eph_sort_order' => 'ASC']
		);
		$photos->load();
		return $photos;
	}

	/**
	 * Get the primary photo EntityPhoto object
	 *
	 * @return EntityPhoto|null
	 */
	function get_primary_photo() {
		$file_id = $this->get('usr_pic_picture_id');
		if (!$file_id) return null;
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'user', 'entity_id' => $this->key, 'file_id' => $file_id, 'deleted' => false],
			[], 1
		);
		$photos->load();
		return $photos->count() > 0 ? $photos->get(0) : null;
	}

	/**
	 * Get picture URL for display
	 *
	 * @param string $size_key Image size key (default 'avatar')
	 * @return string URL or default avatar path
	 */
	function get_picture_link($size_key = 'avatar') {
		$file_id = $this->get('usr_pic_picture_id');
		if (!$file_id) {
			return '/assets/images/blank-avatar.png';
		}
		$file = new File($file_id, TRUE);
		// A photo whose record or bytes are gone is the blank avatar, not a broken image.
		if (!$file->key || $file->get('fil_delete_time') || !$file->bytes_present()) {
			return '/assets/images/blank-avatar.png';
		}
		return $file->get_url($size_key);
	}

}

class MultiUser extends SystemMultiBase {
	protected static $model_class = 'User';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $item) {
			$items[$item->key] = $item->display_name().' - '.$item->login_label();
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}
	/**
	 * 'any' => [option => value, ...] takes this collection's own options as
	 * terms of which at least one must match (a search over several fields),
	 * beside every option given outside it.
	 */
	protected function getMultiResults($only_count = false, $debug = false) {
        // Pairs, so two options on one column (user_id and not_system_users) both hold.
        $filters = $this->option_filters();
        $any = $this->any_option_filters('usr_users', $this->options['any'] ?? null, function () {
            return $this->option_filters();
        });
        return $this->_get_resultsv2('usr_users', $filters, $this->order_by, $only_count, $debug, $any);
    }

	/** The words of a typed name search: letters of any alphabet and digits, without the punctuation between them. */
	private static function search_words($typed): array {
        return preg_split('/[^\p{L}\p{M}\p{N}]+/u', (string)$typed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
	}

	/** What $this->options asks for, as a list of [column, condition] pairs. */
	private function option_filters() {
        $filters = [];

        // A full name ('jane doe') is matched on first and last name together,
        // in place of either name's own term.
        $full_name = null;
        if (isset($this->options['name_like'])) {
            $searchwords = self::search_words($this->options['name_like']);
            if (count($searchwords) >= 2) {
                $full_name = $searchwords;
            }
        }

        if (isset($this->options['user_id'])) {
            $filters[] = ['usr_user_id', [$this->options['user_id'], PDO::PARAM_INT]];
        }

        if (isset($this->options['user_id_list'])) {
            // Ids only: each is made a number before it reaches the SQL.
            $ids = array_map('intval', (array)$this->options['user_id_list']);
            if(count($ids)) {
                $filters[] = ['usr_user_id', SqlCondition::bind('IN (?)', $ids)];
            }
        }

        if ($full_name === null && isset($this->options['first_name_like'])) {
            $filters[] = ['usr_first_name', SqlCondition::bind('ILIKE ?', '%'.$this->options['first_name_like'].'%')];
        }

        if ($full_name === null && isset($this->options['last_name_like'])) {
            $filters[] = ['usr_last_name', SqlCondition::bind('ILIKE ?', '%'.$this->options['last_name_like'].'%')];
        }
        
        if (isset($this->options['nickname_like'])) {
            $filters[] = ['usr_nickname', SqlCondition::bind('ILIKE ?', '%'.$this->options['nickname_like'].'%')];
        }

        if (isset($this->options['username_like'])) {
            $filters[] = ['usr_username', SqlCondition::bind('ILIKE ?', '%'.$this->options['username_like'].'%')];
        }

        if ($full_name !== null) {
            $filters[] = ['usr_first_name', SqlCondition::bind('ILIKE ? AND usr_last_name ILIKE ?', '%'.$full_name[0].'%', '%'.$full_name[1].'%')];
        }

        if (isset($this->options['email_like'])) {
            $filters[] = ['usr_email', SqlCondition::bind('ILIKE ?', '%'.$this->options['email_like'].'%')];
        }

        if (isset($this->options['email_verified'])) {
            $filters[] = ['usr_email_is_verified', $this->options['email_verified'] ? "= TRUE" : "= FALSE"];
        }

        if (isset($this->options['disabled'])) {
            $filters[] = ['usr_is_disabled', $this->options['disabled'] ? "= TRUE" : "= FALSE"];
        }
        
        
        if (isset($this->options['not_system_users'])) {
            $filters[] = ['usr_user_id', SqlCondition::bind('!= ? AND usr_user_id != ?', (int)User::USER_SYSTEM, (int)User::USER_DELETED)];
        }

        if (isset($this->options['permission_range'])) {
            // A [low, high] pair of levels, each made a number before it reaches the SQL.
            $range = array_values((array)$this->options['permission_range']);
            $low = (int)($range[0] ?? 0);
            $high = (int)($range[1] ?? $low);
            $filters[] = ['usr_permission', SqlCondition::bind('>= ? AND usr_permission <= ?', $low, $high)];
        }

        if (isset($this->options['user_name_fulltext'])) {
            $fsearch = implode(' | ', self::search_words($this->options['user_name_fulltext']));
            // COALESCE: a person with no last name is still found by their first.
            $filters[] = ['to_tsvector(\'english\', COALESCE(usr_first_name, \'\') || \' \' || COALESCE(usr_last_name, \'\'))', SqlCondition::bind("@@ to_tsquery('english', ?)", $fsearch)];
        }

        return $filters;
    }

}

?>
