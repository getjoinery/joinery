<?php
/**
 * CRUD API authorization — functional test suite
 *
 * Covers the three authorization layers and the field floors introduced by
 * specs/implemented/api_crud_resource_authorization.md, plus the AI model
 * surface's parity with the shared floors. Companion to session_keys_test.php
 * (key lifecycle / auth mechanics); both share api_test_harness.php.
 *
 * What is exercised (spec §9 test plan):
 *   - Layer 1 resource exposure: an unexposed model 404s; an exposed one is
 *     reachable; a read-only resource is gated per-verb (in-process assert —
 *     no production model is readable-but-not-writable, so a synthetic class
 *     stands in for that branch).
 *   - Layer 2 row scope (deny-by-default: the owner, else the model's class
 *     level): owner reads own row, a non-owner is refused, staff at the
 *     class's read level reads any row; public-read models
 *     ($api_public_read) skip the scope.
 *   - Ownership integrity: POST stamps the owner server-side (a body-supplied
 *     owner cannot spoof); the owner column is unwritable on PUT; PUT authorizes
 *     the loaded row so you cannot update a row you do not own.
 *   - Layer 3 write floor: privileged ($api_unwritable_fields, e.g.
 *     usr_permission) and credential (regex) columns are dropped from CRUD
 *     writes, including the User::CreateNew() fast-path; a normal field on the
 *     same request still applies.
 *   - Collection scoping: a caller below the read level gets num_results for
 *     only their own rows (no count disclosure); staff at it sees the
 *     unfiltered set.
 *   - Nested embed floor: a User export's embedded child objects carry no
 *     unreadable-floor field.
 *   - A write's answer: the row as a read gives it, or its number alone for a
 *     model the API may write and not read (QueuedEmail).
 *   - AI parity: the AI read surface excludes the shared unreadable floor on a
 *     real model (User); the AI write surface strips the shared unwritable
 *     floor (synthetic probe — no production model declares $ai_writable_fields
 *     yet, so the write-strip is verified mechanically).
 *   - Contract envelope (docs/api.md § Contract): success/error envelope keys,
 *     bare error message (no prefix), object error data, integer pagination
 *     fields, and timestamps as UTC 'Y-m-d H:i:s' strings (never serialized
 *     DateTime objects), including through derived embeds.
 *
 * USAGE (CLI only):
 *   php tests/functional/api/crud_authorization_test.php [base_url] [origin_ip]
 *
 * Creates its own users / keys / rows and removes them afterwards.
 */

/** @joinery-test
 * name: api_crud_authorization
 * tier: db
 * env: dev-only
 * needs: []
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);

// Model fixtures driven over CRUD.
require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));  // Bucket B, owner usa_usr_user_id
require_once(PathHelper::getIncludePath('data/settings_class.php')); // Bucket C, unexposed

// AI surface (PHP-level parity checks). ModelRegistry pulls in ModelSchemaBuilder.
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ModelRegistry.php'));

/**
 * Layer 1 in-process fixture: a readable-but-not-writable resource. No
 * production model carries this combination, so the per-verb gate's read-only
 * branch is asserted against this synthetic class rather than over HTTP.
 */
class ApiReadOnlyProbe extends SystemBase {
	public static $prefix = 'rop';
	public static $tablename = 'rop_readonly_probe';
	public static $pkey_column = 'rop_id';
	public static $field_specifications = array('rop_id' => array('type' => 'int4'));
	public static $api_readable = true;
	public static $api_writable = false;
}

/**
 * AI write-floor fixture: an AI-writable model whose writable declaration
 * includes a privileged column (awp_permission, on the shared unwritable floor)
 * and a credential-suffixed column (awp_api_secret). No production model
 * declares $ai_writable_fields today, so this stands in to prove the AI surface
 * strips the shared write floor.
 */
class AiWriteFloorProbe extends SystemBase {
	public static $prefix = 'awp';
	public static $tablename = 'awp_probe';
	public static $pkey_column = 'awp_id';
	public static $field_specifications = array(
		'awp_id'         => array('type' => 'int4'),
		'awp_name'       => array('type' => 'varchar(50)'),
		'awp_permission' => array('type' => 'int2'),
		'awp_api_secret' => array('type' => 'varchar(64)'),
	);
	public static $ai_readable = true;
	public static $ai_description = 'AI write-floor probe.';
	public static $ai_writable_fields = array('awp_name', 'awp_permission', 'awp_api_secret');
	public static $api_unwritable_fields = array('awp_permission');
}

/**
 * Fail-closed export fixture: an export_as_array() override that injects derived keys.
 * One is allowlisted (safe_derived), one is an undeclared smuggle, one is an undeclared
 * credential-named token. export_for_api() must emit only declared columns + the
 * allowlist, dropping both undeclared keys regardless of name.
 */
class FailClosedProbe extends SystemBase {
	public static $prefix = 'fcp';
	public static $tablename = 'fcp_probe';
	public static $pkey_column = 'fcp_id';
	public static $field_specifications = array(
		'fcp_id'   => array('type' => 'int4'),
		'fcp_name' => array('type' => 'varchar(20)'),
	);
	public static $api_derived_fields = array('safe_derived');
	function export_as_array() {
		return array(
			'fcp_id'        => 1,
			'fcp_name'      => 'ok',
			'safe_derived'  => 'shown',   // allowlisted derived → kept
			'smuggle'       => 'hidden',  // undeclared derived → dropped
			'fcp_api_token' => 'SECRET',  // undeclared (credential-named) derived → dropped
		);
	}
}

// Recursively true if any value anywhere is a serialized PHP DateTime
// (an array carrying 'date' + 'timezone_type') — the shape the contract bans.
function has_datetime_blob($data) {
	if (!is_array($data)) return false;
	if (array_key_exists('date', $data) && array_key_exists('timezone_type', $data)) return true;
	foreach ($data as $v) {
		if (is_array($v) && has_datetime_blob($v)) return true;
	}
	return false;
}

// Recursively true if any array key anywhere matches the credential pattern.
function has_credential_key($data) {
	if (!is_array($data)) return false;
	foreach ($data as $k => $v) {
		if (is_string($k) && preg_match('/_(password|secret|key|token|hash)$/i', $k)) return true;
		if (is_array($v) && has_credential_key($v)) return true;
	}
	return false;
}

// Create an owned Address directly (not via the API) and register it for cleanup.
function make_address($owner_id, $city) {
	$a = new Address(NULL);
	$a->set('usa_usr_user_id', $owner_id);
	$a->set('usa_city', $city);
	$a->save();
	$a->load();
	harness_register_row(Address::$tablename, Address::$pkey_column, $a->key);
	return $a;
}

try {
	$suffix = strtoupper(LibraryFunctions::random_string(6));
	echo "Base URL: $BASE_URL\nTest suffix: $suffix\n";

	// ------------------------------------------------------------------
	section('Setup');
	$user_a = make_user($suffix . 'A');         // non-staff owner A
	$user_b = make_user($suffix . 'B');         // non-staff owner B
	$staff  = make_user($suffix . 'S', 8);      // staff at Address's levels (personal: 6 to read, 8 to write)
	echo "  Users A=" . $user_a->key . " B=" . $user_b->key . " staff=" . $staff->key . "\n";

	// Full-capability machine keys (apk_permission 4 = read+write+delete).
	$ka = make_machine_key($user_a->key, 'crud-a-' . $suffix, 4);
	$kb = make_machine_key($user_b->key, 'crud-b-' . $suffix, 4);
	$ks = make_machine_key($staff->key,  'crud-s-' . $suffix, 4);
	$ha = key_headers($ka['api_key']->get('apk_public_key'), $ka['secret_key']);
	$hb = key_headers($kb['api_key']->get('apk_public_key'), $kb['secret_key']);
	$hs = key_headers($ks['api_key']->get('apk_public_key'), $ks['secret_key']);

	// Fixtures: A owns two addresses, B owns one; B owns a public page.
	$addr_a1 = make_address($user_a->key, 'Atown1');
	$addr_a2 = make_address($user_a->key, 'Atown2');
	$addr_b1 = make_address($user_b->key, 'Btown1');

	// Page: Bucket A, $api_public_read. Published: an unpublished one is not
	// public (public_rows_test.php).
	$page_b = new Page(NULL);
	$page_b->set('pag_usr_user_id', $user_b->key);
	$page_b->set('pag_title', 'Public Page ' . $suffix);
	$page_b->set('pag_link', 'crud-public-page-' . strtolower($suffix));
	$page_b->set('pag_published_time', gmdate('Y-m-d H:i:s'));
	$page_b->save();
	$page_b->load();
	harness_register_row(Page::$tablename, Page::$pkey_column, $page_b->key);

	// ------------------------------------------------------------------
	section('Layer 1 — resource exposure');
	$r = api_request('GET', '/api/v1/Setting/1', $ha);
	check($r['status'] === 404, 'GET unexposed model (Setting) → 404', $r['raw']);
	$r = api_request('GET', '/api/v1/Settings', $ha);
	check($r['status'] === 404, 'GET unexposed collection (Settings) → 404', $r['raw']);
	$r = api_request('GET', '/api/v1/User/' . $user_a->key, $ha);
	check($r['status'] === 200, 'GET exposed model (own User) → 200', $r['raw']);

	// An unknown public key finds no row (null): the 400, with no PHP warning
	// on the way (ApiAuth 1.13.1; php_warnings catches one if it returns).
	$r = api_request('GET', '/api/v1/User/' . $user_a->key, key_headers('public_nosuchkey', 'nosuchsecret'));
	check($r['status'] === 400 && strpos((string)$r['raw'], 'Unable to find the api key') !== false,
		'GET with an unknown public key → 400 Unable to find the api key', $r['raw']);

	// Read-only resource branch (in-process — no production model has this combo).
	check(ApiReadOnlyProbe::$api_readable === true && ApiReadOnlyProbe::$api_writable === false,
		'read-only resource is representable (readable, not writable)');
	check(SystemBase::$api_readable === false && SystemBase::$api_writable === false,
		'SystemBase defaults both flags closed (opt-in)');
	$probe_set = array('ApiReadOnlyProbe');
	$readable = array_filter($probe_set, fn($c) => (bool)$c::$api_readable);
	$writable = array_filter($probe_set, fn($c) => (bool)$c::$api_writable);
	check(in_array('ApiReadOnlyProbe', $readable) && !in_array('ApiReadOnlyProbe', $writable),
		'exposure filter gates the read-only resource per-verb (readable, not writable)');

	// ------------------------------------------------------------------
	section('Contract envelope (docs/api.md § Contract)');
	// Success envelope: fixed keys, object data, contract timestamps.
	$r = api_request('GET', '/api/v1/User/' . $user_a->key, $ha);
	check(($r['json']['api_version'] ?? '') === '1.0', 'success envelope carries api_version 1.0');
	check(is_string($r['json']['success_message'] ?? null), 'success envelope carries success_message string');
	$data = $r['json']['data'] ?? null;
	check(is_array($data) && !empty($data), 'single-resource data is an object');
	check(!has_datetime_blob($data), 'no serialized DateTime object anywhere in the export (incl. embeds)');
	$ts_ok = true; $ts_seen = 0;
	foreach ($data as $k => $v) {
		if (preg_match('/_(time|date)$/', $k) && $v !== null) {
			$ts_seen++;
			if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) $ts_ok = false;
		}
	}
	check($ts_ok && $ts_seen > 0, 'timestamps are UTC Y-m-d H:i:s strings (' . $ts_seen . ' checked)');

	// Collection envelope: integer pagination fields.
	$r = api_request('GET', '/api/v1/Addresss?numperpage=50&page=0', $ha);
	check(is_int($r['json']['num_results'] ?? null), 'collection num_results is an integer');
	check(is_int($r['json']['page'] ?? null), 'collection page is an integer');
	check(is_int($r['json']['numperpage'] ?? null), 'collection numperpage is an integer');
	check(is_array($r['json']['data'] ?? null), 'collection data is an array');

	// Error envelope: fixed keys, bare message, object data.
	$r = api_request('GET', '/api/v1/Setting/1', $ha);
	check(($r['json']['api_version'] ?? '') === '1.0', 'error envelope carries api_version 1.0');
	check(is_string($r['json']['errortype'] ?? null) && ($r['json']['errortype'] ?? '') !== '',
		'error envelope carries errortype');
	$err = $r['json']['error'] ?? '';
	check(is_string($err) && strpos($err, 'Error: ') !== 0, 'error string is the bare message (no prefix)');
	check(is_array($r['json']['data'] ?? null), 'error data is an object, not a string');

	// ------------------------------------------------------------------
	section('Layer 2 — per-record row scope (deny-by-default owner-or-staff)');
	$r = api_request('GET', '/api/v1/Address/' . $addr_a1->key, $ha);
	check($r['status'] === 200, 'owner A reads own Address → 200', $r['raw']);
	check(($r['json']['data']['usa_usr_user_id'] ?? null) == $user_a->key, 'returned row is owned by A');

	$r = api_request('GET', '/api/v1/Address/' . $addr_a1->key, $hb);
	check($r['status'] >= 400, 'non-owner B reading A\'s Address → denied', $r['raw']);

	$r = api_request('GET', '/api/v1/Address/' . $addr_a1->key, $hs);
	check($r['status'] === 200, 'staff reads any Address → 200', $r['raw']);

	// ------------------------------------------------------------------
	section('Public-read override ($api_public_read)');
	$r = api_request('GET', '/api/v1/Page/' . $page_b->key, $ha);
	check($r['status'] === 200, 'A reads another user\'s public Page → 200', $r['raw']);
	check(($r['json']['data']['pag_usr_user_id'] ?? null) == $user_b->key, 'public Page is B\'s row');

	// ------------------------------------------------------------------
	section('Collection scoping — count must not leak (run before ownership mutations)');
	$r = api_request('GET', '/api/v1/Addresss?numperpage=50', $ha);
	$rows_a = $r['json']['data'] ?? array();
	check(($r['json']['num_results'] ?? -1) === 2, 'A num_results == 2 (only A\'s rows)',
		'got ' . ($r['json']['num_results'] ?? 'null'));
	$all_a_owned = true;
	foreach ($rows_a as $row) { if (($row['usa_usr_user_id'] ?? null) != $user_a->key) $all_a_owned = false; }
	check($all_a_owned && count($rows_a) === 2, 'A collection contains only A\'s rows');

	$r = api_request('GET', '/api/v1/Addresss?numperpage=50', $hb);
	check(($r['json']['num_results'] ?? -1) === 1, 'B num_results == 1 (only B\'s row)',
		'got ' . ($r['json']['num_results'] ?? 'null'));

	$r = api_request('GET', '/api/v1/Addresss?numperpage=50', $hs);
	$staff_count = $r['json']['num_results'] ?? -1;
	check($staff_count >= 3, 'staff num_results is the unfiltered total (>= 3)', 'got ' . $staff_count);

	// A model with its own read rule and no owner column (Message): listed at
	// its read level only, whatever the order, the page or the filter asked for.
	$staff_user = new User($staff->key, TRUE);
	$msgs = array();
	foreach (array(1, 2) as $n) {
		$msg = new Message(NULL);
		$msg->set('msg_usr_user_id_sender', $staff_user->key);
		$msg->set('msg_usr_user_id_recipient', $user_b->key);
		$msg->set('msg_body', 'count scoping ' . $suffix . ' ' . $n);
		$msg->set('msg_sent_time', 'now');
		SystemBase::rule_checked_write(function () use ($msg) { $msg->save(); });
		harness_register_row('msg_messages', 'msg_message_id', $msg->key);
		$msgs[] = $msg;
	}
	$asked = array('', '?numperpage=50&user_id_recipient=' . $user_b->key, '?numperpage=1&sort=msg_body&sdirection=ASC',
		'?user_id_sender=' . $user_a->key, '?message_ids[]=' . $msgs[0]->key, '?deleted=true');
	$answers = array();
	foreach ($asked as $query) {
		$r = api_request('GET', '/api/v1/Messages' . $query, $ha);
		$answers[$r['status'] . ' ' . $r['raw']] = true;
	}
	check(count($answers) === 1 && $r['status'] === 403 && !isset($r['json']['num_results']),
		'A, a member, is refused the list, with one and the same answer whatever was asked', json_encode(array_keys($answers)));
	$r = api_request('GET', '/api/v1/Messages?numperpage=50&user_id_recipient=' . $user_b->key, $hs);
	check(($r['json']['num_results'] ?? -1) >= 2, 'staff at the read level get the whole count', 'got ' . json_encode($r['json']['num_results'] ?? null));

	// Deleted for everyone: its text is read back by nobody in the room, not
	// one at a time and not by asking the list for the deleted ones.
	$room = SystemBase::rule_checked_write(function () use ($user_a, $user_b) {
		return Conversation::get_or_create_conversation($user_a->key, $user_b->key);
	});
	harness_register_row('cnv_conversations', 'cnv_conversation_id', $room->key);
	$said = SystemBase::rule_checked_write(function () use ($room, $user_a, $suffix) {
		return $room->add_message((int)$user_a->key, 'taken back ' . $suffix);
	});
	$kb = make_machine_key($user_b->key, 'crud-b-' . $suffix, 4);
	$hb = key_headers($kb['api_key']->get('apk_public_key'), $kb['secret_key']);
	$reads = function (array $h, string $extra = '') use ($said, $room, $suffix) {
		$one = api_request('GET', '/api/v1/Message/' . $said->key, $h);
		$list = api_request('GET', '/api/v1/Messages?numperpage=50&conversation_id=' . $room->key . $extra, $h);
		return array(strpos($one['raw'], 'taken back ' . $suffix) !== false, strpos($list['raw'], 'taken back ' . $suffix) !== false);
	};
	check($reads($hb) === array(true, false) && $reads($ha) === array(true, false), 'a message is read by the room it was sent to, by its number');
	check($reads($hs) === array(true, true), 'staff at the read level read it both ways');
	$said->set('msg_delete_time', gmdate('Y-m-d H:i:s'));
	SystemBase::rule_checked_write(function () use ($said) { $said->save(); });
	check($reads($hb, '&deleted=true') === array(false, false), 'deleted, the others in the room read it no more', json_encode($reads($hb, '&deleted=true')));
	check($reads($ha, '&deleted=true') === array(false, false), 'nor does the person who took it back', json_encode($reads($ha, '&deleted=true')));
	check($reads($hs)[0], 'staff at the read level still can: a report has to be judged');
	// The same for an address: a member cannot learn whether another person
	// has an account by asking for it. The answer is the same for an address
	// that has one and an address that has none.
	$taken = api_request('GET', '/api/v1/Users?usr_email=' . rawurlencode((string)$user_b->get('usr_email')), $ha);
	$free = api_request('GET', '/api/v1/Users?usr_email=' . rawurlencode('nobody-' . $suffix . '@example.invalid'), $ha);
	check($taken['status'] === $free['status'] && $taken['raw'] === $free['raw'],
		'asking for a registered address answers exactly as for an unknown one', $taken['status'] . ' / ' . $free['status']);

	// ------------------------------------------------------------------
	section('A save the database refuses never answers with the stored row');
	$row_words = 'count scoping ' . $suffix;
	$told_nothing = function (array $r) use ($row_words): bool {
		return !preg_match('~SQLSTATE|Failing row|DETAIL|violates|syntax for type~i', $r['raw']) && strpos($r['raw'], $row_words) === false;
	};
	$r = api_request('PUT', '/api/v1/Message/' . $msgs[0]->key, $hs, array('msg_key_generation' => null));
	check($r['status'] === 400 && ($r['json']['errortype'] ?? '') === 'TransactionError', 'an empty value for a column that needs one → 400', $r['raw']);
	check($told_nothing($r) && strpos($r['raw'], 'the database refused a value') !== false, '  in one fixed sentence, with nothing of the row', substr($r['raw'], 0, 300));
	$r = api_request('GET', '/api/v1/User/99999999999999999999', $hs);
	check($r['status'] === 400 && $told_nothing($r), 'a number no key can be → 400, and not the database\'s words', $r['raw']);
	$note = DbConnector::get_instance()->get_db_link()->prepare("SELECT rql_note FROM rql_request_logs WHERE rql_usr_user_id = ? AND rql_was_success = false ORDER BY rql_request_log_id DESC LIMIT 2");
	$note->execute([(int)$staff->key]);
	$notes = $note->fetchAll(PDO::FETCH_COLUMN);
	check(count($notes) === 2 && $told_nothing(array('raw' => implode(' ', $notes))), 'nor does the request log keep them', json_encode($notes));
	$r = api_request('PUT', '/api/v1/Address/' . $addr_b1->key, $ha, array('usa_city' => 'Mine'));
	check($r['status'] === 400 && strpos($r['raw'], 'needs level 8.') !== false, 'a refusal of the model\'s own keeps its words', $r['raw']);

	// ------------------------------------------------------------------
	section('Layer 3 — write floor (privileged + credential columns dropped)');
	$before = new User($user_a->key, TRUE);
	$pw_before = $before->get('usr_password');
	$r = api_request('PUT',
		'/api/v1/User/' . $user_a->key . '?usr_permission=10&usr_first_name=FloorOk&usr_password=hacked',
		$ha);
	check($r['status'] === 200, 'PUT own User with privileged+credential fields → 200', $r['raw']);
	$after = new User($user_a->key, TRUE);
	check((int)$after->get('usr_permission') === 0, 'usr_permission unchanged (dropped from write)',
		'got ' . $after->get('usr_permission'));
	check($after->get('usr_password') === $pw_before, 'usr_password unchanged (credential dropped)');
	check($after->get('usr_first_name') === 'FloorOk', 'non-floor field (usr_first_name) WAS applied');

	// A member's PUT of their own row sets their own details and nothing else:
	// not what the site records about the account, nor what its own pages
	// change behind a check (User::$api_owner_writable_fields).
	$r = api_request('PUT', '/api/v1/User/' . $user_a->key
		. '?usr_recovery_email=' . rawurlencode(harness_fixture_email('crud_rec_' . $suffix))
		. '&usr_recovery_email_verified_time=' . rawurlencode('2020-01-01 00:00:00')
		. '&usr_totp_last_used_step=1&usr_force_password_change=1&usr_allowed_ips=203.0.113.9'
		. '&usr_is_activated=0&usr_terms_accepted_time=' . rawurlencode('2020-01-01 00:00:00')
		. '&usr_2fa_cadence=never&usr_private_ai_consent=1&usr_nickname=OwnDetail', $ha);
	$after2 = new User($user_a->key, TRUE);
	$held = array();
	foreach (array('usr_recovery_email', 'usr_recovery_email_verified_time', 'usr_totp_last_used_step', 'usr_force_password_change',
			'usr_allowed_ips', 'usr_is_activated', 'usr_terms_accepted_time', 'usr_2fa_cadence', 'usr_private_ai_consent') as $col) {
		if ($after2->get($col) != $after->get($col)) {
			$held[] = $col;
		}
	}
	check($r['status'] === 200 && $held === array(), 'a member\'s PUT changes none of the account\'s sign-in or standing columns', json_encode($held));
	check($after2->get('usr_nickname') === 'OwnDetail', 'and does set their own details');
	// A name the model does not have is passed over, and writes nothing: a
	// caller chooses how many there are.
	$site_log = PathHelper::getSiteRoot() . '/logs/error.log';
	clearstatcache();
	$logged_before = is_file($site_log) ? (int)filesize($site_log) : 0;
	$unknown = array('usa_city' => 'Named ' . $suffix);
	for ($i = 0; $i < 50; $i++) {
		$unknown['usa_nosuch_' . $suffix . '_' . $i] = 'x';
	}
	$r = api_request('PUT', '/api/v1/Address/' . $addr_a1->key, $ha, $unknown);
	clearstatcache();
	$logged = is_file($site_log) ? (string)file_get_contents($site_log, false, null, $logged_before) : '';
	check($r['status'] === 200 && ($r['json']['data']['usa_city'] ?? '') === 'Named ' . $suffix, 'PUT with 50 names the model does not have sets the one it has', $r['raw']);
	check(strpos($logged, 'usa_nosuch_' . $suffix) === false, '  and writes none of them to the error log', strlen($logged) . ' bytes: ' . substr($logged, 0, 200));
	// A record type with no trash is refused in its own words, and is no fault of the site's.
	$errors_before = (int)DbConnector::get_instance()->get_db_link()->query('SELECT COALESCE(MAX(err_general_error_id), 0) FROM err_general_errors')->fetchColumn();
	$r = api_request('DELETE', '/api/v1/Address/' . $addr_a1->key, $ha);
	$recorded = array();
	foreach (new MultiGeneralError(array(), array('err_general_error_id' => 'DESC'), 20) as $row) {
		if ((int)$row->key > $errors_before && strpos((string)$row->get('err_message'), 'usa_delete_time') !== false) { $recorded[] = (int)$row->key; }
	}
	check($r['status'] === 400 && $recorded === array(), 'DELETE of a record that has no trash is a 400 and records nothing', $r['status'] . ' ' . json_encode($recorded));
	// Nor may staff at the write level, on a member's row or their own: a new
	// recovery address is a way in, and each of the three is changed on its own
	// page behind a check no API update makes.
	foreach (array('a member\'s' => $user_a->key, 'their own' => $staff->key) as $whose => $id) {
		$was = new User($id, TRUE);
		$r = api_request('PUT', '/api/v1/User/' . $id
			. '?usr_recovery_email=' . rawurlencode(harness_fixture_email('crud_way_in_' . $suffix))
			. '&usr_2fa_cadence=sensitive_only&usr_private_ai_consent=any&usr_nickname=ByStaff', $hs);
		$is = new User($id, TRUE);
		$changed = array_values(array_filter(array('usr_recovery_email', 'usr_2fa_cadence', 'usr_private_ai_consent'),
			function ($col) use ($was, $is) { return (string)$was->get($col) !== (string)$is->get($col); }));
		check($r['status'] === 200 && $is->get('usr_nickname') === 'ByStaff' && $changed === array(),
			'staff\'s PUT on ' . $whose . ' row changes neither recovery address, cadence nor AI consent', $r['status'] . ' ' . json_encode($changed));
	}
	// Every user column is placed: the owner's, staff's at the write level, or
	// no one's here. A new column fails this until someone decides which.
	$staff_only = array('usr_terms_accepted_time', 'usr_setup_dismissed_time', 'usr_setup_reviewed_time',
		'usr_setup_seen_steps', 'usr_contact_preference_last_changed', 'usr_allowed_ips', 'usr_force_password_change');
	$unplaced = array();
	foreach (array_keys(User::$field_specifications) as $col) {
		$places = (int)in_array($col, User::$api_owner_writable_fields, true) + (int)in_array($col, $staff_only, true)
			+ (int)(User::is_unwritable_field($col) || in_array($col, User::$api_create_only_fields, true) || $col === User::$pkey_column);
		if ($places !== 1) {
			$unplaced[] = $col;
		}
	}
	check($unplaced === array(), 'every user column is the owner\'s, staff\'s, or unwritable: exactly one', json_encode($unplaced));

	// A create-only column: the sign-in email changes only through the account
	// page's confirm-by-link flow, never by a PUT that skips its checks (B120).
	$email_before = $after->get('usr_email');
	$r = api_request('PUT', '/api/v1/User/' . $user_a->key . '?usr_email='
		. rawurlencode(harness_fixture_email('crud_email_' . $suffix)), $ha);
	check($r['status'] === 200, 'PUT own User with usr_email → 200 (the field is dropped, not refused)', $r['raw']);
	check((new User($user_a->key, TRUE))->get('usr_email') === $email_before,
		'usr_email unchanged ($api_create_only_fields)');

	// ------------------------------------------------------------------
	section('A write answers with the row only where the API may read it');
	$r = api_request('PUT', '/api/v1/Address/' . $addr_b1->key, $hs, array('usa_city' => 'Btown1'));
	check($r['status'] === 200 && ($r['json']['data'] ?? null) == (api_request('GET', '/api/v1/Address/' . $addr_b1->key, $hs)['json']['data'] ?? false),
		'a model the API reads: as a read gives it', substr($r['raw'], 0, 300));
	$mail_words = 'queued body ' . $suffix;
	$r = api_request('POST', '/api/v1/QueuedEmail', $hs, array('equ_from' => 'crud@example.com', 'equ_from_name' => 'Crud', 'equ_to' => 'crud@example.com',
		'equ_to_name' => 'Crud', 'equ_subject' => $mail_words, 'equ_body' => $mail_words, 'equ_status' => QueuedEmail::DELETED), true);
	$mail_id = (int)($r['json']['data']['equ_queued_email_id'] ?? 0);
	if ($mail_id) harness_register_model('QueuedEmail', $mail_id);
	$id_alone = array('equ_queued_email_id' => $mail_id);
	check($mail_id > 0 && $r['json']['data'] === $id_alone, 'a model it does not: a create gives the number alone', substr($r['raw'], 0, 300));
	$r = api_request('GET', '/api/v1/QueuedEmail/' . $mail_id, $hs);
	check($r['status'] === 404, '  which a read does not open', $r['raw']);
	$r = api_request('PUT', '/api/v1/QueuedEmail/' . $mail_id, $hs, array('equ_to_name' => 'Crud Two'));
	check($r['status'] === 200 && $r['json']['data'] === $id_alone && (new QueuedEmail($mail_id, TRUE))->get('equ_body') === $mail_words,
		'  an update gives it alone', substr($r['raw'], 0, 300));
	$r = api_request('DELETE', '/api/v1/QueuedEmail/' . $mail_id, $hs);
	check($r['status'] === 400 && strpos($r['raw'], $mail_words) === false, '  and a deletion, which the outbox does not take, shows none of it', substr($r['raw'], 0, 300));

	// ------------------------------------------------------------------
	section('CreateNew fast-path also honors the write floor (§4.4)');
	// harness_fixture_email() rather than a hand-rolled address: creating this
	// user sends a real welcome mail from inside Apache, which reads the site's
	// own email settings and so never sees this process's test-mode redirect.
	// The shared naming is what lets teardown recognise and remove it.
	$new_email = harness_fixture_email('createnew_' . $suffix);
	// Creating a user needs User's write level (personal, 8): the staff key.
	$r = api_request('POST', '/api/v1/User', $hs, array(
		'usr_email'      => $new_email,
		'usr_first_name' => 'Created',
		'usr_last_name'  => 'ViaApi',
		'usr_permission' => 10,
	), true);
	check($r['status'] === 200, 'POST /User (CreateNew path) → 200', $r['raw']);
	$created = User::GetByColumn('usr_email', $new_email);
	if ($created && $created->key) {
		harness_register_user($created);
		check((int)$created->get('usr_permission') !== 10,
			'created user is NOT elevated (floor stripped before CreateNew)',
			'got ' . $created->get('usr_permission'));
		check(!$created->never_signed_up(), 'and let in as one added on the admin page is: they may choose a password whether or not the site takes sign-ups');
	} else {
		check(false, 'created user row could be loaded for assertion', $r['raw']);
	}

	// ------------------------------------------------------------------
	// A member is below User's write level: the create is refused before any
	// row is made, on the model's own factory as on the plain path.
	$member_email = harness_fixture_email('createnew_member_' . $suffix);
	$r = api_request('POST', '/api/v1/User', $ha, array(
		'usr_email'      => $member_email,
		'usr_first_name' => 'Made',
		'usr_last_name'  => 'ByMember',
		'send_emails'    => 0,
	), true);
	$made = User::GetByColumn('usr_email', $member_email, true);
	if ($made && $made->key) {
		harness_register_user($made);
	}
	check($r['status'] === 403 && !$made, 'a member\'s POST /User is refused and makes no account',
		'status ' . $r['status'] . ' ' . $r['raw']);
	// User's factory answers an address that has an account with that account:
	// the refusal comes first, so the answer tells a member nothing about B.
	$r = api_request('POST', '/api/v1/User', $ha, array(
		'usr_email' => $user_b->get('usr_email'), 'usr_first_name' => 'Probe', 'send_emails' => 0), true);
	check($r['status'] === 403 && strpos($r['raw'], (string)$user_b->get('usr_last_name')) === false
		&& strpos($r['raw'], 'usr_user_id') === false,
		'a member\'s POST /User naming B\'s address is refused and shows nothing of B', 'status ' . $r['status'] . ' ' . $r['raw']);

	// ------------------------------------------------------------------
	section('Owning a row is not standing to write it ($api_owner_writes)');
	// A membership row belongs to its member, and a member who could make one
	// here would walk into any conversation: A is in none of B's.
	$room = Conversation::create_conversation(array((int)$user_b->key, (int)$staff->key), 'crud standing ' . $suffix);
	harness_register_row('cnv_conversations', 'cnv_conversation_id', $room->key);
	$r = api_request('POST', '/api/v1/ConversationParticipant', $ha, array(
		'cnp_cnv_conversation_id' => $room->key,
		'cnp_is_admin'            => 1,
	), true);
	check($r['status'] === 403, 'a member cannot make themselves a participant → 403', 'status ' . $r['status'] . ' ' . $r['raw']);
	check(!(new Conversation($room->key, TRUE))->has_participant((int)$user_a->key), 'and is not in the conversation');
	$r = api_request('GET', '/api/v1/Messages?numperpage=50&conversation_id=' . $room->key, $ha);
	check($r['status'] === 403, 'nor shown its messages', $r['raw']);
	// B's own row: read state and mute are B's; admin and the room are not.
	$b_row = (new MultiConversationParticipant(array('conversation_id' => $room->key, 'user_id' => $user_b->key)))->first();
	$other_room = Conversation::create_conversation(array((int)$user_a->key, (int)$staff->key), 'crud standing other ' . $suffix);
	harness_register_row('cnv_conversations', 'cnv_conversation_id', $other_room->key);
	$b_admin_before = (bool)$b_row->get('cnp_is_admin');
	$r = api_request('PUT', '/api/v1/ConversationParticipant/' . $b_row->key
		. '?cnp_is_muted=1&cnp_is_admin=' . ($b_admin_before ? 0 : 1) . '&cnp_cnv_conversation_id=' . $other_room->key, $hb);
	$b_after = new ConversationParticipant($b_row->key, TRUE);
	check($r['status'] === 200 && (bool)$b_after->get('cnp_is_muted'), 'a member mutes their own membership', $r['raw']);
	check((bool)$b_after->get('cnp_is_admin') === $b_admin_before && (int)$b_after->get('cnp_cnv_conversation_id') === (int)$room->key,
		'and cannot make it an admin\'s or move it to another conversation');
	// Rows that are a person's and never theirs to write: each is made by an
	// action that carries its rules.
	foreach (array('Message' => array('msg_cnv_conversation_id' => $room->key, 'msg_body' => 'x'),
			'Reaction' => array('rct_entity_type' => 'post', 'rct_entity_id' => 1),
			'PhoneNumber' => array('phn_phone_number' => '5550100', 'phn_is_verified' => 1),
			'Notification' => array('ntf_type' => 'x', 'ntf_title' => 'x')) as $model => $fields) {
		$r = api_request('POST', '/api/v1/' . $model, $ha, $fields, true);
		check($r['status'] === 403, "a member's POST /$model → 403", 'status ' . $r['status'] . ' ' . $r['raw']);
	}
	// A person's own notification: they mark it read. Its words and its link are
	// the site's, and staff and the AI read them as such.
	$ntf = Notification::create_notification((int)$user_a->key, 'system', 'The site wrote this', 'And this', '/profile');
	harness_register_model('Notification', (int)$ntf->key);
	$r = api_request('PUT', '/api/v1/Notification/' . $ntf->key, $ha, array('ntf_is_read' => 1, 'ntf_title' => 'mine',
		'ntf_body' => 'mine', 'ntf_link' => 'https://evil.example/', 'ntf_type' => 'mine'));
	$ntf = new Notification($ntf->key, TRUE);
	check($r['status'] === 200 && (bool)$ntf->get('ntf_is_read'), 'a member marks their notification read', $r['raw']);
	check(array($ntf->get('ntf_title'), $ntf->get('ntf_body'), $ntf->get('ntf_link'), $ntf->get('ntf_type'))
		=== array('The site wrote this', 'And this', '/profile', 'system'), 'and cannot rewrite its words, link or type', json_encode($ntf->export_as_array()));
	// Every model the record endpoints write says what its owner may do, and
	// the ones that say anything are listed here: a new one is a decision.
	$owner_writers = array();
	foreach (LibraryFunctions::discover_model_classes(array('require_tablename' => true, 'include_plugins' => true)) as $model) {
		if ($model::$api_writable && $model::$api_owner_writes) {
			$owner_writers[$model] = $model::$api_owner_writes;
		}
	}
	ksort($owner_writers);
	check($owner_writers === array(
		'Address' => array('create', 'update', 'delete'),
		'ConversationParticipant' => array('update'),
		'Notification' => array('update', 'delete'),
		'NotificationPreference' => array('create', 'update'),
		'User' => array('update'),
	), 'the models whose owner writes them here are the five listed', json_encode($owner_writers));

	section('Ownership integrity (§4.4)');
	// POST stamps the owner server-side — a body-supplied owner cannot spoof.
	$r = api_request('POST', '/api/v1/Address', $ha, array(
		'usa_usr_user_id' => $user_b->key,   // attempt to create a row owned by B
		'usa_city'        => 'StampTest',
	), true);
	check($r['status'] === 200, 'POST /Address → 200', $r['raw']);
	$stamped_owner = $r['json']['data']['usa_usr_user_id'] ?? null;
	check($stamped_owner == $user_a->key, 'created Address is owned by caller A, not body-supplied B',
		'got owner ' . $stamped_owner);
	if (isset($r['json']['data'][Address::$pkey_column])) {
		harness_register_row(Address::$tablename, Address::$pkey_column, $r['json']['data'][Address::$pkey_column]);
	}

	// Owner column is unwritable on PUT; a normal field still applies.
	$r = api_request('PUT',
		'/api/v1/Address/' . $addr_a1->key . '?usa_usr_user_id=' . $user_b->key . '&usa_city=Reassigned',
		$ha);
	check($r['status'] === 200, 'PUT own Address with forged owner → 200', $r['raw']);
	$addr_a1_after = new Address($addr_a1->key, TRUE);
	check($addr_a1_after->get('usa_usr_user_id') == $user_a->key, 'owner column NOT reassigned (dropped)');
	check($addr_a1_after->get('usa_city') === 'Reassigned', 'non-owner field (usa_city) WAS applied');

	// PUT authorizes the loaded row — cannot update a row you do not own.
	$r = api_request('PUT', '/api/v1/Address/' . $addr_b1->key . '?usa_city=Hijacked', $ha);
	check($r['status'] >= 400, 'A updating B\'s Address → denied', $r['raw']);
	$addr_b1_after = new Address($addr_b1->key, TRUE);
	check($addr_b1_after->get('usa_city') === 'Btown1', 'B\'s Address row unchanged');

	// ------------------------------------------------------------------
	section('Fail-closed field read (export_for_api allowlist) + nested embed floor');
	$r = api_request('GET', '/api/v1/User/' . $user_a->key, $ha);
	$data = $r['json']['data'] ?? array();
	check(!isset($data['usr_password']), 'User export has no usr_password (top-level floor)');
	$no_unreadable = true;
	foreach (User::$api_unreadable_fields as $f) { if (array_key_exists($f, $data)) $no_unreadable = false; }
	check($no_unreadable, 'User export has none of $api_unreadable_fields');

	// Fail-closed invariant: every emitted key is a declared column OR an opted-in derived key.
	$allowed = array_merge(array_keys(User::$field_specifications), User::$api_derived_fields);
	$stowaways = array_diff(array_keys($data), $allowed);
	check(empty($stowaways), 'User export emits only declared columns + $api_derived_fields',
		'stowaways: ' . implode(',', $stowaways));

	// The activation-token leak is gone by construction (was credential-named + a _qs twin).
	check(!array_key_exists('user_activation_key', $data) && !array_key_exists('user_activation_key_qs', $data),
		'activation-token derived keys are absent from the export');
	// Opted-in derived keys still flow.
	check(array_key_exists('display_name', $data), 'allowlisted derived key (display_name) is present');
	check(array_key_exists('address', $data) || array_key_exists('phone', $data),
		'allowlisted embed key (phone/address) is present');
	check(!has_credential_key($data), 'no credential-suffixed key anywhere in the User export (incl. embeds)');

	// Direct invariant on a synthetic override that injects undeclared derived keys.
	$probe = new FailClosedProbe(NULL);
	$exported = $probe->export_for_api();
	check(!array_key_exists('smuggle', $exported), 'undeclared derived key is dropped (smuggle)');
	check(!array_key_exists('fcp_api_token', $exported),
		'undeclared credential-named derived key is dropped (fcp_api_token)');
	check(array_key_exists('safe_derived', $exported) && array_key_exists('fcp_name', $exported),
		'allowlisted derived key + declared column survive');

	// ------------------------------------------------------------------
	section('AI surface parity with the shared floors');
	// Read: the AI surface excludes the shared unreadable floor on a real model.
	$visible = ModelSchemaBuilder::visibleFields('User');
	check(!in_array('usr_password', $visible, true), 'AI read surface excludes usr_password (credential regex)');
	check(!in_array('usr_authhash', $visible, true),
		'AI read surface excludes usr_authhash (shared $api_unreadable_fields, merged in)');
	check(in_array('usr_email', $visible, true), 'AI read surface still includes a normal field (usr_email)');

	// Write: the AI surface strips the shared unwritable floor (synthetic probe;
	// no production model declares $ai_writable_fields yet).
	echo "  (note: no production model declares \$ai_writable_fields; AI write-floor strip verified via probe)\n";
	$probe = ModelRegistry::get('AiWriteFloorProbe');
	$w = $probe['writable_fields'] ?? array();
	check(in_array('awp_name', $w, true), 'AI writable keeps a normal field (awp_name)');
	check(!in_array('awp_permission', $w, true),
		'AI writable strips $api_unwritable_fields column (awp_permission)');
	check(!in_array('awp_api_secret', $w, true), 'AI writable strips credential-suffixed column (awp_api_secret)');
	$has_floor_warning = false;
	foreach (ModelRegistry::warnings() as $warn) {
		if (($warn['class'] ?? '') === 'AiWriteFloorProbe' && ($warn['kind'] ?? '') === 'writable_unwritable_floor') {
			$has_floor_warning = true;
		}
	}
	check($has_floor_warning, 'ModelRegistry emits a writable_unwritable_floor warning for the stripped column');

} catch (\Throwable $e) {
	// Record the crash as a failing check so it reaches the result contract.
	// (The old `$failed++` incremented an undefined local, not the harness
	// counter, so a mid-suite exception produced a GREEN contract.)
	check(false, 'unhandled exception mid-suite', $e->getMessage());
	echo "\nEXCEPTION: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
} finally {
	section('Cleanup');
	harness_teardown_data();
}

harness_finish();
