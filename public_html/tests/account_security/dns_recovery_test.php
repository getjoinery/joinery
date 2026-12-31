<?php
/** @joinery-test
 * name: dns_recovery
 * tier: test-db
 * env: dev-only
 * needs: []
 * timeout: 300
 */
/**
 * DNS account recovery (DnsRecovery; docs/account_security.md).
 *
 * A person who lost their password, and perhaps their second factor,
 * publishes a TXT record on the domain of their account's email address and
 * gets back in. A fake sender stands in for the domain's nameservers, so
 * nothing here touches the network.
 *
 * What is held to: the asking page answers alike for every address; the
 * record must be on every nameserver; an account with no factor waits an
 * hour, one with a factor three days; every way of stopping a wait stops it;
 * Finish alone changes nothing; the password save removes the authenticator
 * app and nothing else; the recovered account is held to a new factor and
 * may not strip the old ones for 30 days; and no vault row or window is
 * touched anywhere.
 *
 * Run: php tests/run.php test-db --filter=dns_recovery
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();
// A top administrator who signs in stops every three-day wait of the site, and attempts
// are counted by address: on the box's own database other suites would do both to this one.
harness_test_mode();
require_once(PathHelper::getIncludePath('tests/lib/mail_capture.php'));
// This suite proves the address rule itself: the strict one, as a web request has it.
IpAddress::$test_documentation_is_public = false;
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
require_once(PathHelper::getIncludePath('tests/dns/fixtures/FakeDnsDriver.php'));
require_once(PathHelper::getIncludePath('includes/dns/DnsReconciler.php'));
require_once(PathHelper::getIncludePath('tasks/DnsRecoveryWatch.php'));
foreach (array('security', 'password_reset_dns', 'password_reset_dns_check', 'password_reset_dns_cancel',
		'password_reset_2', 'passkey_revoke', 'passkey_register_options', 'vault_key_file', 'dns_recovery_status') as $logic) {
	require_once(PathHelper::getIncludePath('logic/' . $logic . '_logic.php'));
}

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('DNS account recovery suite', 'no session could be started on the CLI');
	harness_finish();
}

harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('dns_recovery', 'password_and_factor');

// Mail in a dry run and every state change are one error_log line each: read here.
$log_file = harness_scratch_dir('dns_recovery') . '/error.log';
$old_log = ini_set('error_log', $log_file);
harness_defer(function () use ($old_log) { ini_set('error_log', (string)$old_log); });
function dr_log(): string {
	global $log_file;
	return (string)@file_get_contents($log_file);
}
function dr_log_clear(): void {
	global $log_file;
	@file_put_contents($log_file, '');
}

// Each run comes from an address of its own, so the pages' attempt limits
// count only this run.
$_SERVER['REMOTE_ADDR'] = '198.' . random_int(18, 19) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
$_SERVER['REQUEST_METHOD'] = 'POST';

$session = SessionControl::get_instance();
$db = DbConnector::get_instance()->get_db_link();
// One copy of this suite at a time on this database: it counts every account's requests, and its
// top administrator stops every three-day wait. Held until the process ends.
$db->query("SELECT pg_advisory_lock(hashtext('dns_recovery_test'))");
DnsRecovery::$count_cli_sessions = true;
harness_defer(function () { DnsRecovery::$count_cli_sessions = false; AuthoritativeDns::reset(); });

const DR_DOMAIN = HARNESS_FIXTURE_DOMAIN;
const DR_NS1 = '198.41.0.4';
const DR_NS2 = '199.9.14.201';
const DR_NS2_V6 = '2001:500:2::c';

function dr_name(string $name): string {
	$out = '';
	foreach (explode('.', rtrim($name, '.')) as $l) { $out .= chr(strlen($l)) . $l; }
	return $out . "\0";
}

/** A reply to $query with $answers [[name, type, rdata]] and the given flags. */
function dr_reply(string $query, array $answers, int $flags = 0x8400): string {
	$qend = 12;
	while (ord($query[$qend]) !== 0) { $qend += 1 + ord($query[$qend]); }
	$msg = substr($query, 0, 2) . pack('nnnnn', $flags, 1, count($answers), 0, 0) . substr($query, 12, $qend + 5 - 12);
	foreach ($answers as list($name, $type, $rdata)) {
		$msg .= dr_name($name) . pack('nnNn', $type, 1, 300, strlen($rdata)) . $rdata;
	}
	return $msg;
}

/**
 * The nameservers: $hosts is host => [ip, ...]; $answers is ip => what that
 * address says: a TXT value, '' (clean, no record), null (silent), 'CNAME'
 * or 'REFERRAL'. Returns the list of addresses asked, by reference.
 */
function dr_nameservers(array $hosts, array $answers, array &$asked = array()): void {
	AuthoritativeDns::reset();
	AuthoritativeDns::setNameserverHosts(DR_DOMAIN, $hosts);
	$asked = array();
	AuthoritativeDns::$sender = function (string $ip, string $packet) use ($answers, &$asked) {
		$asked[] = $ip;
		$say = $answers[$ip] ?? null;
		$name = DnsRecovery::recordName(DR_DOMAIN);
		if ($say === null) { return null; }
		if ($say === 'CNAME') { return dr_reply($packet, array(array($name, 5, dr_name('elsewhere.example.net')))); }
		if ($say === 'REFERRAL') { return dr_reply($packet, array(), 0x8000); }
		if ($say === '') { return dr_reply($packet, array()); }
		return dr_reply($packet, array(array($name, 16, chr(strlen($say)) . $say)));
	};
}

/** Both nameservers of the fixture domain showing $value (or whatever $answers says). */
function dr_publish(?string $value, array $answers = array()): void {
	$unused = array();
	dr_nameservers(array('ns1.example.net' => array(DR_NS1), 'ns2.example.net' => array(DR_NS2)),
		$answers + array(DR_NS1 => $value, DR_NS2 => $value), $unused);
}

function dr_user(string $suffix, int $permission = 0): User {
	$user = make_user($suffix, $permission);
	$user->set('usr_email_is_verified', true);
	$user->save();
	$user->load();
	return $user;
}

function dr_reload(User $user): User {
	SessionControl::forget_user((int)$user->key);
	return new User((int)$user->key, TRUE);
}

/** Nobody signed in, as when an app or a reset page calls. */
function dr_sign_out(): void {
	unset($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION['initial_usr_user_id']);
	SessionControl::forget_user();
}

/** Forget this session's step-up, so the next action is asked for one. */
function dr_forget_stepup(): void {
	global $db;
	$db->prepare("DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'stepup'")->execute(array(session_id()));
}

function dr_wait(User $user): ?DnsRecoveryWait {
	return (new MultiDnsRecoveryWait(array('user_id' => (int)$user->key), array('drw_dns_recovery_wait_id' => 'DESC')))->first();
}

/** Move a wait's end into the past, so Finish may be pressed. */
function dr_elapse(User $user): void {
	global $db;
	$db->prepare("UPDATE drw_dns_recovery_waits SET drw_wait_until = NOW() - INTERVAL '1 minute'
		WHERE drw_usr_user_id = ? AND drw_state = 'waiting'")->execute(array((int)$user->key));
}

/** Forget the account's earlier waits, so the two-a-day cap does not shape a later section. */
function dr_forget(User $user): void {
	global $db;
	$db->prepare('DELETE FROM drw_dns_recovery_waits WHERE drw_usr_user_id = ?')->execute(array((int)$user->key));
}

/** Ask, publish, check: a wait is running for $user. Returns the request. */
function dr_start(User $user): array {
	$request = DnsRecovery::request((string)$user->get('usr_email'));
	dr_publish($request['value']);
	$request['status'] = DnsRecovery::check($request['address'], $request['secret']);
	return $request;
}

/** Set a new password with a reset code, as /password-reset-2 does. */
function dr_set_password(string $url, string $password): LogicResult {
	parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
	$_POST = array('act_code' => $query['act_code'] ?? '', 'usr_password' => $password, 'usr_password_again' => $password);
	$result = password_reset_2_logic($_POST);
	$_POST = array();
	return $result;
}

/** Every vault and passkey row of an account, as one string to compare before and after. */
function dr_vault_rows(int $user_id): string {
	global $db;
	$out = '';
	foreach (array(
		'SELECT * FROM pkc_passkey_credentials WHERE pkc_usr_user_id = ? ORDER BY 1',
		'SELECT * FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ? ORDER BY 1',
		'SELECT w.* FROM uew_user_encryption_wrappings w JOIN uev_user_encryption_vaults v
		   ON v.uev_user_encryption_vault_id = w.uew_uev_user_encryption_vault_id WHERE v.uev_usr_user_id = ? ORDER BY 1',
	) as $sql) {
		$q = $db->prepare($sql);
		$q->execute(array($user_id));
		$out .= json_encode($q->fetchAll(PDO::FETCH_ASSOC)) . "\n";
	}
	return $out;
}

try {

// ---------------------------------------------------------------------------
section('1. Asking: the same answer for every address, and a row only for an eligible account');

$plain = dr_user('DrPlain');
$count_codes = function () use ($db) {
	return (int)$db->query('SELECT COUNT(*) FROM act_activation_codes WHERE act_purpose = ' . (int)Activation::DNS_RECOVERY)->fetchColumn();
};
$before = $count_codes();
$known = password_reset_dns_logic(array('email' => (string)$plain->get('usr_email')))->data['request'];
check($count_codes() === $before + 1, 'an eligible account\'s request is kept');
check($known['name'] === '_joinery-recovery.' . DR_DOMAIN && strpos($known['value'], 'joinery-recovery=') === 0
	&& strlen($known['value']) === 17 + 64, 'the record is named on the address\'s domain and valued with a sha256',
	$known['name'] . ' ' . $known['value']);
check(strpos($known['link'], '/password-reset-dns-check#' . $known['address'] . ':' . $known['secret']) !== false,
	'the private link carries the address and secret after the #');
$q = $db->prepare('SELECT act_code FROM act_activation_codes WHERE act_usr_user_id = ? AND act_purpose = ?');
$q->execute(array((int)$plain->key, Activation::DNS_RECOVERY));
$stored = (string)$q->fetchColumn();
check($stored === DnsRecovery::codeFor($known['secret']) && $stored !== $known['secret'], 'the secret itself is never stored');
check(strpos($known['value'], $stored) === false && $known['value'] === 'joinery-recovery=' . hash('sha256', $known['secret']),
	'and what is stored is not what DNS publishes');

$before = $count_codes();
$unknown = password_reset_dns_logic(array('email' => 'nobody_' . bin2hex(random_bytes(4)) . '@' . DR_DOMAIN))->data['request'];
check($count_codes() === $before, 'nothing is kept for an address with no account');
check(array_keys($unknown) === array_keys($known) && strlen($unknown['value']) === strlen($known['value']),
	'the answer has the same shape');

$username_result = password_reset_dns_logic(array('email' => 'just_a_username'));
check($username_result->error !== null && $count_codes() === $before, 'a username is not accepted', (string)$username_result->error);

$off = dr_user('DrRecoveryOff');
$off->set('usr_password_recovery_disabled', true);
$off->save();
$r = password_reset_dns_logic(array('email' => (string)$off->get('usr_email')))->data['request'];
check($count_codes() === $before && array_keys($r) === array_keys($known), 'an account with recovery turned off gets the same answer and no row');
check(!DnsRecovery::eligible(dr_reload($off)), 'and is not eligible');

// ---------------------------------------------------------------------------
section('2. The proof: every nameserver, clean answers only, never an address on the deny list');

$value = $known['value'];
dr_publish($value);
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check($p['strict'] && $p['lenient'] && $p['hosts'] === 2 && $p['hosts_seen'] === 2, 'seen on both nameservers: strict holds');

dr_publish($value, array(DR_NS2 => null));
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check(!$p['strict'] && $p['lenient'], 'a silent nameserver fails the strict rule and passes the lenient one');

dr_publish($value, array(DR_NS2 => ''));
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check(!$p['strict'] && !$p['lenient'] && $p['missing'], 'one clean answer without the value fails both rules');

dr_publish($value, array(DR_NS2 => 'joinery-recovery=' . str_repeat('0', 64)));
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check(!$p['strict'] && $p['missing'], 'another value at the name is a miss');

foreach (array('CNAME', 'REFERRAL') as $kind) {
	dr_publish($value, array(DR_NS2 => $kind));
	$p = DnsRecovery::proof(DR_DOMAIN, $value);
	check(!$p['strict'] && !$p['missing'], 'a ' . $kind . ' at the name is not a clean answer');
}
dr_publish(null);
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check(!$p['strict'] && !$p['lenient'], 'no clean answer at all fails both rules');

// A host with two addresses: one clean answer from it is enough.
$asked = array();
dr_nameservers(array('ns1.example.net' => array(DR_NS1), 'ns2.example.net' => array(DR_NS2, DR_NS2_V6)),
	array(DR_NS1 => $value, DR_NS2 => null, DR_NS2_V6 => $value), $asked);
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check($p['strict'] && in_array(DR_NS2_V6, $asked, true), 'a host answers through its IPv6 address when its IPv4 is silent');

// Two hosts that share one address are both answered by it.
dr_nameservers(array('ns1.example.net' => array(DR_NS1), 'ns2.example.net' => array(DR_NS1)), array(DR_NS1 => $value), $asked);
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check($p['strict'] && $p['hosts_seen'] === 2 && $asked === array(DR_NS1), 'two nameserver hosts sharing one address both count, asked once',
	json_encode($p));

$denied = array('127.0.0.1', '10.1.2.3', '172.16.5.5', '192.168.1.1', '169.254.1.1', '100.64.0.1', '100.127.255.254',
	'198.18.0.1', '198.19.255.1', '224.0.0.1', '240.0.0.1', '255.255.255.255', '0.0.0.0', '192.0.2.1',
	'::1', '::', 'fe80::1', 'fc00::1', 'fd12:3456::1', 'ff02::1', '::ffff:10.0.0.1', '::ffff:100.64.0.1',
	'64:ff9b::a00:1', '64:ff9b::6440:1', '2002:0a00:0001::1', '2002:6440:0001::1', '2002:c0a8:0101::1',
	'2001:db8::1', '2001::1', 'not an address', '');
$wrongly_allowed = array_values(array_filter($denied, function ($ip) { return IpAddress::isPublic($ip); }));
check($wrongly_allowed === array(), 'every private, shared, wrapped and reserved address is denied, IPv4 and IPv6',
	implode(', ', $wrongly_allowed));
$allowed = array(DR_NS1, DR_NS2, DR_NS2_V6, '2606:4700:4700::1111', '::ffff:198.41.0.4', '2002:c629:0004::1');
$wrongly_denied = array_values(array_filter($allowed, function ($ip) { return !IpAddress::isPublic($ip); }));
check($wrongly_denied === array(), 'public addresses are asked, a wrapped public IPv4 among them', implode(', ', $wrongly_denied));

$asked = array();
dr_nameservers(array('ns1.example.net' => array(DR_NS1), 'ns2.example.net' => array('100.64.0.9', '2002:0a00:0001::1')),
	array(DR_NS1 => $value, '100.64.0.9' => $value, '2002:0a00:0001::1' => $value), $asked);
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check($asked === array(DR_NS1), 'a denied address is never asked', implode(',', $asked));
check(!$p['strict'], 'and a nameserver with only denied addresses fails the strict rule');

$many = array();
$answers = array();
for ($i = 1; $i <= 12; $i++) {
	$many['ns' . $i . '.example.net'] = array('198.41.0.' . $i, '199.9.14.' . $i);
	$answers['198.41.0.' . $i] = $value;
	$answers['199.9.14.' . $i] = $value;
}
$asked = array();
dr_nameservers($many, $answers, $asked);
$p = DnsRecovery::proof(DR_DOMAIN, $value);
check(count($asked) === DnsRecovery::MAX_ADDRESSES && $p['hosts'] === DnsRecovery::MAX_ADDRESSES,
	'at most ' . DnsRecovery::MAX_ADDRESSES . ' addresses are asked', (string)count($asked));

$asked = array();
AuthoritativeDns::reset();
AuthoritativeDns::$sender = function (string $ip, string $packet) use (&$asked) { $asked[] = $ip; usleep(60000); return null; };
$rows = AuthoritativeDns::probeAddresses(DnsRecovery::recordName(DR_DOMAIN), DNS_TXT, array(DR_NS1, DR_NS2, DR_NS2_V6), 50);
check($asked === array(DR_NS1) && count($rows) === 3 && $rows[DR_NS2]['reason'] === 'no_reply',
	'past the time budget no further address is asked', implode(',', $asked));

// Finding the nameservers is bounded too: the zone is whatever a stranger typed.
$looked = array();
$slow_zone = function (int $ms) use (&$looked) {
	return function (string $name, int $type) use (&$looked, $ms) {
		$looked[] = $type . ' ' . $name;
		usleep($ms * 1000);
		if ($type === DNS_NS) {
			$ns = array();
			for ($i = 1; $i <= 40; $i++) { $ns[] = array('target' => 'ns' . $i . '.slow.example'); }
			return $name === 'slow.example' ? $ns : array();
		}
		return $type === DNS_A ? array(array('ip' => '198.41.0.4')) : array();
	};
};
AuthoritativeDns::reset();
AuthoritativeDns::$resolver = $slow_zone(0);
$found = AuthoritativeDns::nameserverHosts('slow.example', DnsRecovery::MAX_ADDRESSES, 10000);
check(count($found) === DnsRecovery::MAX_ADDRESSES && count($looked) === 1 + 2 * DnsRecovery::MAX_ADDRESSES,
	'of 40 nameserver hosts only ' . DnsRecovery::MAX_ADDRESSES . ' have their addresses looked up', count($looked) . ' lookups');
$looked = array();
AuthoritativeDns::reset();
AuthoritativeDns::$resolver = $slow_zone(40);
$found = AuthoritativeDns::nameserverHosts('slow.example', DnsRecovery::MAX_ADDRESSES, 100);
check(count($looked) <= 4 && count($found) === DnsRecovery::MAX_ADDRESSES && end($found) === array(),
	'past the time budget no further lookup begins, and a host not reached has no address', count($looked) . ' lookups');
$looked = array();
AuthoritativeDns::reset();
AuthoritativeDns::$resolver = $slow_zone(40);
AuthoritativeDns::nameserverHosts(implode('.', array_fill(0, 30, 'a')) . '.nozone.example', DnsRecovery::MAX_ADDRESSES, 100);
check(count($looked) <= 4, 'nor does the walk up a long name go on past it', count($looked) . ' lookups');
AuthoritativeDns::reset();

// ---------------------------------------------------------------------------
section('3. No second factor: the one-hour hold, then the reset page, once');

dr_log_clear();
PushSender::clear_queue();
$request = dr_start($plain);
$status = $request['status'];
$wait = dr_wait($plain);
check($status['state'] === 'waiting' && $status['waives'] === false, 'the record seen, the hold starts', json_encode($status));
check($wait && abs($wait->time_of('drw_wait_until') - (time() + DnsRecovery::HOLD_SECONDS)) < 30, 'it ends an hour out');
check(strpos(dr_log(), 'not sent to ' . $plain->get('usr_email')) !== false, 'the account\'s address is mailed');
check(strpos(dr_log(), '[DNS_RECOVERY] user ' . (int)$plain->key) !== false && strpos(dr_log(), $request['secret']) === false
	&& strpos(dr_log(), $request['value']) === false, 'the state change is logged, without the secret or the value');
check(count(PushSender::queued()) === 1, 'the account\'s apps are sent a push');

$r = DnsRecovery::finish($request['address'], $request['secret']);
check($r['state'] === 'waiting', 'Finish is refused before the hour', $r['state']);
$other_secret = ($request['secret'][0] === 'f' ? '0' : 'f') . substr($request['secret'], 1);   // one in sixteen starts with f
check(DnsRecovery::check($request['address'], $other_secret)['state'] !== 'waiting',
	'another secret reads nothing of the wait');

dr_elapse($plain);
dr_publish($request['value'], array(DR_NS2 => null));
$r = DnsRecovery::finish($request['address'], $request['secret']);
check($r['state'] === 'not_proved', 'Finish checks the record again, by the strict rule', $r['state']);
dr_publish($request['value']);
$first = DnsRecovery::finish($request['address'], $request['secret']);
check($first['state'] === 'reset' && strpos($first['url'], '/password-reset-2?act_code=') === 0, 'then it hands over the reset page');
// Pressed again while the code is good: another in its place, good no longer than it was.
$held = function () use ($db, $plain): array {
	$q = $db->prepare('SELECT act_activation_code_id, act_expires_time FROM act_activation_codes WHERE act_activation_code_id = ?');
	$q->execute(array((int)dr_wait($plain)->get('drw_reset_code_id')));
	return (array)$q->fetch(PDO::FETCH_NUM);
};
$held_before = $held();
$r = DnsRecovery::finish($request['address'], $request['secret']);
$opens = function (array $answer): bool {
	return Activation::checkTempCode(substr((string)$answer['url'], strlen('/password-reset-2?act_code=')), Activation::PASSWORD_RESET);
};
check($r['state'] === 'reset' && $opens($r) && !$opens($first), 'a second Finish hands over a link that works, and the first link ends', json_encode(array($r['state'], $opens($first))));
check($held() === $held_before, 'it is good for as long as the first one was', json_encode(array($held_before, $held())));

// The code opens the password page and nothing else: the email-verify page
// would sign the account in with the recovery never completed.
require_once(PathHelper::getIncludePath('logic/verify_email_logic.php'));
$reset_code = substr($r['url'], strlen('/password-reset-2?act_code='));
dr_sign_out();
$verify = verify_email_logic(array('act_code' => $reset_code));
check($verify->redirect === null && ($verify->data['state'] ?? '') === 'invalid' && !$session->get_user_id(),
	'the reset code is refused at the email-verify page', json_encode(array($verify->redirect, $verify->data['state'] ?? null)));
check(dr_wait($plain)->get('drw_state') === 'waiting' && Activation::checkTempCode($reset_code, Activation::PASSWORD_RESET),
	'and that refusal spends nothing');

// Whoever controls the domain controls where its mail goes: the address is
// confirmed too, so the account is not left waiting for a mail it cannot get.
$plain = dr_reload($plain);
$plain->set('usr_email_is_verified', false);
$plain->save();
$old_hash = (string)dr_reload($plain)->get('usr_password');
$result = dr_set_password($r['url'], 'NewPassword_Plain_1!');
$plain = dr_reload($plain);
check($result->error === null && $plain->check_password('NewPassword_Plain_1!') && $plain->get('usr_password') !== $old_hash,
	'the new password is set', (string)$result->error);
check((bool)$plain->get('usr_email_is_verified'), 'and the address is confirmed: the DNS record is the proof of it');
check(dr_wait($plain)->get('drw_state') === 'completed', 'the wait is completed');
check($plain->get('usr_factor_recovery_until') === null && $plain->get('usr_dns_recovered_until') === null,
	'an account with no factor is left with no waiver and no brake');
$result = dr_set_password($r['url'], 'AnotherPassword_2!');
check($result->error !== null && dr_reload($plain)->check_password('NewPassword_Plain_1!'), 'the code cannot be used twice');
check(DnsRecovery::finish($request['address'], $request['secret'])['state'] === 'completed', 'and the link reads completed');
check(DnsRecovery::check($request['address'], $request['secret'])['state'] === 'completed', 'the request cannot start another wait');

// ---------------------------------------------------------------------------
section('4. With a second factor: the three-day wait, and who is told');

$admin = dr_user('DrAdmin', 10);
$other_admin = dr_user('DrOtherAdmin', 10);
$holder = dr_user('DrHolder');
$holder->enable_totp('JBSWY3DPEHPK3PXP');
$holder_passkey = vault_fixture_passkey((int)$holder->key, 'Holder old passkey');
$db->prepare("UPDATE pkc_passkey_credentials SET pkc_create_time = NOW() - INTERVAL '90 days' WHERE pkc_passkey_credential_id = ?")
	->execute(array((int)$holder_passkey->key));
$holder = dr_reload($holder);

dr_log_clear();
$request = dr_start($holder);
$wait = dr_wait($holder);
check($request['status']['state'] === 'waiting' && $request['status']['waives'] === true, 'the wait is the three-day one',
	json_encode($request['status']));
check(abs($wait->time_of('drw_wait_until') - (time() + DnsRecovery::WAIT_SECONDS)) < 30, 'it ends 72 hours out');
check(strpos(dr_log(), 'not sent to ' . $holder->get('usr_email')) !== false
	&& strpos(dr_log(), 'not sent to ' . $admin->get('usr_email')) !== false
	&& strpos(dr_log(), 'not sent to ' . $other_admin->get('usr_email')) !== false, 'the account and every top administrator are mailed');
check(DnsRecovery::finish($request['address'], $request['secret'])['state'] === 'waiting', 'Finish is refused before the end');
check(dr_reload($holder)->has_totp_enabled(), 'nothing on the account has changed');

$notice = DnsRecoveryNotice::forWait($wait, false);
check(strpos($notice, (string)$holder->get('usr_email')) !== false && strpos($notice, 'name="wait_id" value="' . (int)$wait->key . '"') !== false,
	'the administrators\' notice names the account and carries Cancel');
check(strpos(DnsRecoveryNotice::forWait($wait, true), 'your account') !== false, 'the account\'s own banner says it is theirs');
check((DnsRecoveryNotice::pendingFor((int)$holder->key)['wait_id'] ?? 0) === (int)$wait->key
	&& DnsRecoveryNotice::pendingFor((int)$plain->key) === null, 'the API notice is set for that account alone');

// An address the holder never confirmed, or one changed lately, keeps its factor.
$unverified = make_user('DrUnverified');
$unverified->enable_totp('JBSWY3DPEHPK3PXP');
$r = dr_start(dr_reload($unverified));
check($r['status']['state'] === 'waiting' && $r['status']['waives'] === false, 'an unconfirmed address gets the hold, and keeps its factor');
$moved = dr_user('DrMoved');
$moved->enable_totp('JBSWY3DPEHPK3PXP');
$moved->set('usr_email', 'moved_' . (string)$moved->get('usr_email'));
$moved->save();
$moved = dr_reload($moved);
check($moved->get('usr_email_changed_time') !== null, 'a changed address is stamped');
$moved->set('usr_email_is_verified', true);
$moved->save();
$r = dr_start(dr_reload($moved));
check($r['status']['waives'] === false, 'an address changed in the last 30 days keeps its factor too');
$db->prepare("UPDATE usr_users SET usr_email_changed_time = NOW() - INTERVAL '31 days' WHERE usr_user_id = ?")->execute(array((int)$moved->key));
check(DnsRecovery::mayWaiveFactor(dr_reload($moved)), 'after 30 days the address counts');

// ---------------------------------------------------------------------------
section('5. What stops a wait, and what does not');

$stops = function (string $label, callable $event, string $reason, bool $read_mail = false) use ($holder) {
	dr_forget($holder);
	$request = array();
	$start = function () use (&$request, $holder) { $request = dr_start($holder); };
	if ($read_mail) { $mails = harness_captured_mail($start); $request['mails'] = $mails; } else { $start(); }
	if ($request['status']['state'] !== 'waiting') {
		check(false, $label . ': the wait did not start', json_encode($request['status']));
		return;
	}
	$event($request);
	$wait = dr_wait($holder);
	check($wait->get('drw_state') === 'cancelled' && $wait->get('drw_cancel_reason') === $reason, $label . ' stops it',
		$wait->get('drw_state') . ' / ' . $wait->get('drw_cancel_reason'));
	check(DnsRecovery::finish($request['address'], $request['secret'])['state'] === 'cancelled', $label . ': Finish reads cancelled');
};
$leaves = function (string $label, callable $event) use ($holder) {
	dr_forget($holder);
	$request = dr_start($holder);
	$event($request);
	check(dr_wait($holder)->get('drw_state') === 'waiting', $label . ' does not stop it', (string)dr_wait($holder)->get('drw_cancel_reason'));
};

$stops('the account signing in', function () use ($holder) {
	Login::record((int)$holder->key, Login::LOGIN_FORM);
}, DnsRecovery::REASON_ACCOUNT_SIGNED_IN);
$leaves('a remembered browser resuming the account', function () use ($holder) {
	Login::record((int)$holder->key, Login::LOGIN_COOKIE);
});
$leaves('an app sign-in stopped for want of the factor', function () use ($holder) {
	$r = ApiAuth::attemptLogin((string)$holder->get('usr_email'), 'TestPassword_DrHolder');
	check($r['ok'] === false && ($r['reason'] ?? '') === 'second_factor_required', 'the password alone is asked for the factor',
		json_encode(array($r['ok'], $r['reason'] ?? null)));
});
$stops('a step-up by the account', function () use ($holder, $session) {
	$session->store_session_variables($holder);
	$session->stamp_second_factor();
}, DnsRecovery::REASON_FACTOR_PROVED);
$stops('a passkey of the account answering', function () use ($holder_passkey) {
	DnsRecovery::notePasskeyProved($holder_passkey);
}, DnsRecovery::REASON_FACTOR_PROVED);
$stops('a vault unlock by the account', function () use ($holder) {
	DnsRecovery::noteFactorProved((int)$holder->key);
}, DnsRecovery::REASON_FACTOR_PROVED);
check(strpos((string)file_get_contents(PathHelper::getIncludePath('includes/VaultUnlock.php')), 'DnsRecovery::noteFactorProved($user_id)') !== false
	&& strpos((string)file_get_contents(PathHelper::getIncludePath('includes/PasskeyService.php')), 'DnsRecovery::notePasskeyProved($passkey)') !== false,
	'the vault unlock and every passkey assertion report the proof');
$stops('another top administrator opening a session (any website door, the app bridge included)', function () use ($admin, $session) {
	$session->store_session_variables($admin);
}, DnsRecovery::REASON_SUPERADMIN);
$stops('a top administrator\'s remembered browser opening its session on a page view', function () use ($admin, $session) {
	$was = array(GuardedPdo::$sapi, $_SERVER, ini_get('error_log'));
	$log = tempnam(sys_get_temp_dir(), 'drlog');
	ini_set('error_log', $log);
	GuardedPdo::$sapi = 'fpm-fcgi';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI'] = '/admin/admin_users';
	try {
		$session->store_session_variables($admin);
	} finally {
		GuardedPdo::$sapi = $was[0];
		$_SERVER = $was[1];
		ini_set('error_log', (string)$was[2]);
	}
	$lines = (string)file_get_contents($log);
	unlink($log);
	check(strpos($lines, '[GET_WRITE]') === false, 'the stop counts as the server\'s own write, not the page\'s', $lines);
}, DnsRecovery::REASON_SUPERADMIN);
$leaves('Log in as user: the session becomes the account\'s without a sign-in', function () use ($holder, $session) {
	$session->store_session_variables($holder);
});
$leaves('a member below the top level signing in', function () use ($plain, $session) {
	$session->store_session_variables($plain);
	Login::record((int)$plain->key, Login::LOGIN_FORM);
});
$stops('a top administrator pressing Cancel', function () use ($holder, $other_admin, $session) {
	DnsRecovery::$count_cli_sessions = false;
	$session->store_session_variables($other_admin);
	DnsRecovery::$count_cli_sessions = true;
	$_POST = array('wait_id' => (int)dr_wait($holder)->key);
	$r = password_reset_dns_cancel_logic($_POST);
	$_POST = array();
	check($r->data['done'] === true, 'the page says it was stopped');
}, DnsRecovery::REASON_ADMIN_CANCELLED);
$leaves('another member pressing Cancel on a wait that is not theirs', function () use ($holder, $plain, $session) {
	$session->store_session_variables($plain);
	check(DnsRecovery::cancelBySession((int)dr_wait($holder)->key, $session) === false, 'it is refused');
});
$stops('the account pressing Cancel', function () use ($holder, $session) {
	$session->store_session_variables($holder);
	$r = dns_recovery_status_logic(array('action' => 'cancel'));
	check($r->data['cancelled'] === true && $r->data['pending'] === false, 'the status action reports it');
}, DnsRecovery::REASON_ACCOUNT_CANCELLED);
$stops('the Cancel link in the warning mail', function (array $request) {
	$code = preg_match('~/password-reset-dns-cancel\?c=([0-9a-f]+)~', implode("\n", array_column($request['mails'], 'text')), $m) ? $m[1] : '';
	check(DnsRecovery::cancelByCode('wrong' . $code) === false, 'a wrong code stops nothing');
	check(password_reset_dns_cancel_logic(array('code' => $code))->data['done'] === true, 'the mailed code stops it');
	check(DnsRecovery::cancelByCode($code) === false, 'and is spent');
}, DnsRecovery::REASON_LINK_CANCELLED, true);
$original_email = (string)$holder->get('usr_email');
$stops('the account\'s email address changing', function () use (&$holder) {
	$holder->set('usr_email', 'changed_' . $holder->get('usr_email'));
	$holder->save();
}, DnsRecovery::REASON_EMAIL_CHANGED);
$holder->set('usr_email', $original_email);
$holder->save();
$db->prepare('UPDATE usr_users SET usr_email_changed_time = NULL WHERE usr_user_id = ?')->execute(array((int)$holder->key));
$holder = dr_reload($holder);

$session->store_session_variables($plain);
dr_log_clear();
dr_forget($holder);
$request = dr_start($holder);
DnsRecovery::cancel(dr_wait($holder), DnsRecovery::REASON_SUPERADMIN, (int)$admin->key);
check(strpos(dr_log(), 'not sent to ' . $admin->get('usr_email')) !== false && substr_count(dr_log(), 'not sent to ' . $holder->get('usr_email')) >= 2,
	'a stopped wait mails the same people');
$status = DnsRecovery::check($request['address'], $request['secret']);
check(strpos((string)($status['reason_words'] ?? ''), 'ask them') !== false, 'the requester is told to ask the administrator', json_encode($status));

// ---------------------------------------------------------------------------
section('6. The hourly watch');

dr_forget($holder);
$request = dr_start($holder);
dr_publish($request['value'], array(DR_NS2 => null));
$seen = DnsRecovery::watch();
check(dr_wait($holder)->get('drw_state') === 'waiting' && $seen['confirmed'] >= 1, 'one nameserver showing the record is enough for the watch');
dr_publish(null);
$db->prepare("UPDATE drw_dns_recovery_waits SET drw_last_confirmed_time = NOW() - INTERVAL '2 hours' WHERE drw_usr_user_id = ?")->execute(array((int)$holder->key));
DnsRecovery::watch();
check(dr_wait($holder)->get('drw_state') === 'waiting', 'two hours with no answer do not stop it');
$db->prepare("UPDATE drw_dns_recovery_waits SET drw_last_confirmed_time = NOW() - INTERVAL '25 hours' WHERE drw_usr_user_id = ?")->execute(array((int)$holder->key));
DnsRecovery::watch();
check(dr_wait($holder)->get('drw_cancel_reason') === DnsRecovery::REASON_UNCONFIRMED, 'a day with no answer does');

dr_forget($holder);
$request = dr_start($holder);
dr_publish($request['value'], array(DR_NS2 => ''));
DnsRecovery::watch();
check(dr_wait($holder)->get('drw_cancel_reason') === DnsRecovery::REASON_RECORD_REMOVED, 'a clean answer without the record stops it');

dr_forget($holder);
$request = dr_start($holder);
$task = (new DnsRecoveryWatch())->run(array());
check(($task['status'] ?? '') === 'success' && dr_wait($holder)->get('drw_state') === 'waiting', 'the task runs the watch', json_encode($task));
$db->prepare("UPDATE drw_dns_recovery_waits SET drw_wait_until = NOW() - INTERVAL '49 hours' WHERE drw_usr_user_id = ?")->execute(array((int)$holder->key));
DnsRecovery::watch();
check(dr_wait($holder)->get('drw_cancel_reason') === DnsRecovery::REASON_EXPIRED, 'a wait nobody finished in two days is stopped');

// The hourly task stood still: Finish holds the wait to the same two limits.
foreach (array(
	array("drw_wait_until = NOW() - INTERVAL '49 hours'", DnsRecovery::REASON_EXPIRED, 'Finish refuses a wait nobody finished in two days'),
	array("drw_wait_until = NOW() - INTERVAL '1 minute', drw_last_confirmed_time = NOW() - INTERVAL '25 hours'",
		DnsRecovery::REASON_UNCONFIRMED, 'and one whose record nobody saw for a day'),
) as list($set, $reason, $label)) {
	dr_forget($holder);
	$request = dr_start($holder);
	$db->prepare("UPDATE drw_dns_recovery_waits SET $set WHERE drw_usr_user_id = ?")->execute(array((int)$holder->key));
	dr_publish($request['value']);
	$r = DnsRecovery::finish($request['address'], $request['secret']);
	check($r['state'] === 'cancelled' && dr_wait($holder)->get('drw_cancel_reason') === $reason, $label, json_encode($r));
}

// A domain that takes no mail: losing the mail is why people come here.
$no_mail = new class { public int $asked = 0; public function getRecords($name, $type) { $this->asked++; return array(); } };
$mx_before = (string)Globalvars::get_instance()->get_setting('email_validation_mx_check', false, true);
harness_set_setting_mem('email_validation_mx_check', '1');
DnsResolver::setBackend($no_mail);
dr_forget($holder);
$request = dr_start($holder);
check($request['status']['state'] === 'waiting', 'a wait starts for a domain that takes no mail', json_encode($request['status']));
DnsRecovery::watch();
check(dr_wait($holder)->get('drw_state') === 'waiting', 'and the watch does not stop it for that');
check($no_mail->asked === 0, 'nobody asks where the mail of the domain goes', (string)$no_mail->asked);
DnsResolver::setBackend(null);
harness_set_setting_mem('email_validation_mx_check', $mx_before);

// ---------------------------------------------------------------------------
section('7. Finish alone changes nothing on the account');

$session->store_session_variables($plain);
dr_forget($holder);
$holder = dr_reload($holder);
$before_row = json_encode(array($holder->get('usr_password'), $holder->get('usr_totp_enabled_time'), $holder->get('usr_second_factor_hmac_key'),
	$holder->get('usr_session_generation')));
$request = dr_start($holder);
dr_elapse($holder);
$r = DnsRecovery::finish($request['address'], $request['secret']);
check($r['state'] === 'reset', 'after the wait, Finish hands over the reset page', json_encode($r));
$holder = dr_reload($holder);
check($before_row === json_encode(array($holder->get('usr_password'), $holder->get('usr_totp_enabled_time'), $holder->get('usr_second_factor_hmac_key'),
	$holder->get('usr_session_generation'))), 'the password, the app, the device key and the sessions are as they were');
check($holder->get('usr_factor_recovery_until') === null && Login2fa::owesFactor($holder), 'sign-in still asks for the factor');
check(dr_wait($holder)->get('drw_state') === 'waiting', 'the wait is still waiting');

// The code lapses unused: Finish can be pressed again.
$db->prepare("UPDATE act_activation_codes SET act_expires_time = NOW() - INTERVAL '1 minute' WHERE act_activation_code_id = ?")
	->execute(array((int)dr_wait($holder)->get('drw_reset_code_id')));
$lapsed = dr_set_password($r['url'], 'Lapsed_Password_1!');
check($lapsed->error !== null && dr_reload($holder)->has_totp_enabled() && dr_wait($holder)->get('drw_state') === 'waiting',
	'a lapsed code sets nothing and leaves the wait waiting');
$r2 = DnsRecovery::finish($request['address'], $request['secret']);
check($r2['state'] === 'reset' && $r2['url'] !== $r['url'], 'Finish issues a fresh code');

// A wait stopped between Finish and the password page ends its code.
DnsRecovery::cancel(dr_wait($holder), DnsRecovery::REASON_ADMIN_CANCELLED, (int)$admin->key);
$stopped = dr_set_password($r2['url'], 'Stopped_Password_1!');
check($stopped->error !== null && dr_reload($holder)->has_totp_enabled() && !dr_reload($holder)->check_password('Stopped_Password_1!'),
	'a recovery stopped after Finish sets no password');

// ---------------------------------------------------------------------------
section('8. Setting the password: the app goes, the passkeys stay, every other way in ends');

dr_forget($holder);
$holder = dr_reload($holder);
$key = ApiKey::CreateSessionKey((int)$holder->key, 'DNS recovery probe');
harness_register_key_id((int)$key['api_key']->key);
$db->prepare('UPDATE usr_users SET usr_remember_tokens = ? WHERE usr_user_id = ?')
	->execute(array(json_encode(array(array('hash' => hash('sha256', 'x'), 'expires' => time() + 86400))), (int)$holder->key));
$holder = dr_reload($holder);
$generation = (int)$holder->get('usr_session_generation');
$old_hmac = (string)$holder->get('usr_second_factor_hmac_key');
$passkeys_before = dr_vault_rows((int)$holder->key);

dr_log_clear();
$request = dr_start($holder);
dr_elapse($holder);
$r = DnsRecovery::finish($request['address'], $request['secret']);
$result = dr_set_password($r['url'], 'Recovered_Password_1!');
$holder = dr_reload($holder);
check($result->error === null && $holder->check_password('Recovered_Password_1!'), 'the new password is set', (string)$result->error);
check(!$holder->has_totp_enabled() && $holder->get('usr_totp_secret') === null && $holder->get('usr_totp_backup_codes') === null,
	'the authenticator app and its backup codes are gone');
check(dr_vault_rows((int)$holder->key) === $passkeys_before, 'no passkey row was touched');
check((string)$holder->get('usr_second_factor_hmac_key') !== $old_hmac, 'the trusted-device key is rotated');
check((int)$holder->get('usr_session_generation') > $generation && $holder->get('usr_remember_tokens') === null,
	'other sessions and remembered devices are ended');
$key['api_key']->load();
check($key['api_key']->get('apk_delete_time') !== null, 'its session keys are revoked');
check(dr_wait($holder)->get('drw_state') === 'completed', 'the wait is completed');
check(substr_count(dr_log(), 'not sent to ' . $admin->get('usr_email')) >= 2 && strpos(dr_log(), ': completed') !== false,
	'the same people are told it completed');
check(DnsRecovery::factorWaived($holder) && DnsRecovery::recentlyRecovered($holder), 'the waiver and the brake are set');

check(!Login2fa::owesFactor($holder) && Login2fa::owesFactor($holder, true),
	'password sign-in is not asked the passkey it still holds; a caller that always asks still is');
dr_sign_out();
$signed = ApiAuth::attemptLogin((string)$holder->get('usr_email'), 'Recovered_Password_1!');
check($signed['ok'] === true, 'the app sign-in goes through on the password', json_encode($signed['reason'] ?? null));
if (!empty($signed['api_key'])) { harness_register_key_id((int)$signed['api_key']->key); }
check((AccountHold::owed($holder)['owed'] ?? '') === 'second_factor', 'the API holds the account to a new factor');

$session->store_session_variables($holder);
check(strpos((string)$session->navigation_gate_target('/profile'), '/profile/security') === 0
	&& $session->navigation_gate_target('/profile/security') === null
	&& $session->navigation_gate_target('/profile/verify-stepup') === null
	&& strpos((string)$session->navigation_gate_target('/profile/password_edit'), '/profile/security') === 0,
	'the session is held on the security page');
$r = vault_key_file_logic(array());
check($r->error !== null && strpos($r->error, 'This account was recovered') !== false, 'the vault key file is refused', (string)$r->error);

// ---------------------------------------------------------------------------
section('9. The new factor');

dr_forget_stepup();
$r = passkey_register_options_logic(array());
check(!empty($r->data['second_factor_required']), 'registering a passkey is not excepted: it asks for a factor the account holds');
unset($_SESSION['totp_setup_secret']);
$r = security_logic(array('action' => 'start_enable'));
check((string)($r->redirect ?? '') === '' && !empty($_SESSION['totp_setup_secret']),
	'setting up an authenticator app is let past the step-up', 'redirect: ' . (string)($r->redirect ?? ''));
unset($_SESSION['totp_setup_secret']);
$holder->enable_totp('JBSWY3DPEHPK3PXP');
$holder = dr_reload($holder);
check(!DnsRecovery::factorWaived($holder) && Login2fa::owesFactor($holder), 'enrolling the app ends the waiver: sign-in asks for a factor again');
check($session->navigation_gate_target('/profile') === null, 'and the session is released');
check(DnsRecovery::recentlyRecovered($holder), 'the 30-day brake stays');

// A second recovery inside the 30 days resets the password and no more: it
// may not move the day the brake counts passkeys from.
check(!DnsRecovery::mayWaiveFactor($holder), 'in the 30 days the account cannot be recovered past its factor again');
dr_sign_out();
dr_forget($holder);
$brake_until = (string)$holder->get('usr_dns_recovered_until');
$again = dr_start($holder);
check($again['status']['state'] === 'waiting' && $again['status']['waives'] === false, 'a second recovery gets the one-hour hold',
	json_encode($again['status']));
dr_elapse($holder);
$r = DnsRecovery::finish($again['address'], $again['secret']);
$result = dr_set_password($r['url'] ?? '', 'Second_Recovery_1!');
$holder = dr_reload($holder);
check($result->error === null && $holder->has_totp_enabled() && (string)$holder->get('usr_dns_recovered_until') === $brake_until
	&& Login2fa::owesFactor($holder), 'and leaves the app, the factor ask and the brake\'s day as they were', (string)$result->error);
dr_forget($holder);
$session->store_session_variables($holder);

// The waiver lapses by itself.
$lapse = dr_user('DrLapse');
vault_fixture_passkey((int)$lapse->key, 'Lapse passkey');
$db->prepare("UPDATE usr_users SET usr_factor_recovery_until = NOW() + INTERVAL '1 day' WHERE usr_user_id = ?")->execute(array((int)$lapse->key));
check(!Login2fa::owesFactor(dr_reload($lapse)), 'inside the waiver nothing is asked');
$db->prepare("UPDATE usr_users SET usr_factor_recovery_until = NOW() - INTERVAL '1 minute' WHERE usr_user_id = ?")->execute(array((int)$lapse->key));
check(Login2fa::owesFactor(dr_reload($lapse)), 'after seven days with nothing enrolled, sign-in asks for the old passkey again');

// ---------------------------------------------------------------------------
section('10. The 30 days after: the new app cannot strip the old factors; an old passkey can');

$session->store_session_variables($holder);
$session->stamp_second_factor();
$r = passkey_revoke_logic(array('credential_id' => (int)$holder_passkey->key));
check($r->error !== null && strpos($r->error, 'recovered through DNS') !== false, 'revoking a passkey is refused with the new app\'s step-up',
	(string)$r->error);
$holder_passkey->load();
check($holder_passkey->get('pkc_delete_time') === null, 'the passkey is still there');
$r = security_logic(array('action' => 'set_cadence', 'cadence' => 'sensitive_only'));
check(dr_reload($holder)->two_factor_cadence() === 'every_login', 'changing the cadence is refused');
$r = security_logic(array('action' => 'remove_recovery_email'));
check(DnsRecovery::brakeMessage(dr_reload($holder)) !== null, 'the brake names itself', (string)DnsRecovery::brakeMessage(dr_reload($holder)));
foreach (array('vault_passkey_deactivate', 'vault_passphrase_remove', 'vault_regenerate_codes', 'vault_client_remove_wrapping',
		'vault_client_replace_recovery', 'account_edit',
		// No vault is set up in the 30 days: one made by whoever recovered the
		// account would shield a passkey they added from removal.
		'vault_setup_options', 'vault_setup_verify', 'vault_setup_passphrase', 'vault_client_setup') as $logic) {
	$src = (string)file_get_contents(PathHelper::getIncludePath('logic/' . $logic . '_logic.php'));
	check(strpos($src, 'DnsRecovery::brakeMessage(') !== false, $logic . ' asks the brake');
}
check(strpos((string)file_get_contents(PathHelper::getIncludePath('adm/logic/admin_user_logic.php')), 'DnsRecovery::brakeMessage($acting)') !== false,
	'an administrator\'s reset of another account\'s factors asks the brake');
if (class_exists('MailboxViewer')) {
	$db->prepare("UPDATE usr_users SET usr_dns_recovered_until = NOW() + INTERVAL '10 days' WHERE usr_user_id = ?")->execute(array((int)$admin->key));
	$admin->enable_totp('JBSWY3DPEHPK3PXP');
	$session->store_session_variables(dr_reload($admin));
	$session->stamp_second_factor();
	check(!MailboxViewer::fromSession($session)->isAllAccess(), 'a recovered administrator has no every-mailbox oversight');
	$db->prepare('UPDATE usr_users SET usr_dns_recovered_until = NULL WHERE usr_user_id = ?')->execute(array((int)$admin->key));
	SessionControl::forget_user((int)$admin->key);
	check(MailboxViewer::fromSession($session)->isAllAccess(), 'and has it back once the brake is gone');
	$session->store_session_variables($holder);
	$session->stamp_second_factor();
}

// Another administrator cannot do it for them either.
require_once(PathHelper::getIncludePath('adm/logic/admin_user_logic.php'));
$other_admin->enable_totp('JBSWY3DPEHPK3PXP');
$other_admin = dr_reload($other_admin);
$session->store_session_variables($other_admin);
$session->stamp_second_factor();
check(admin_user_second_factor_gate($session, $holder) !== null && DnsRecovery::brakeMessageAbout($holder) !== '',
	'an administrator with a factor and a step-up is refused the recovered account\'s factors');
check(admin_user_second_factor_gate($session, $plain) === null, 'and is not refused another account\'s');
// Nor may the recovered account borrow another administrator's session.
require_once(PathHelper::getIncludePath('adm/logic/admin_user_login_as_logic.php'));
$db->prepare("UPDATE usr_users SET usr_dns_recovered_until = NOW() + INTERVAL '10 days' WHERE usr_user_id = ?")->execute(array((int)$admin->key));
SessionControl::forget_user((int)$admin->key);
$session->store_session_variables(dr_reload($admin));
$as = admin_user_login_as_logic(array('usr_user_id' => (int)$other_admin->key));
check($as->error !== null && (int)$session->get_user_id() === (int)$admin->key,
	'a recovered administrator may not log in as another account', (string)$as->error);
$db->prepare('UPDATE usr_users SET usr_dns_recovered_until = NULL WHERE usr_user_id = ?')->execute(array((int)$admin->key));
SessionControl::forget_user((int)$admin->key);
$session->store_session_variables($other_admin);
$session->stamp_second_factor();
check(DnsRecovery::deleteRefusal($other_admin, $holder) !== null && DnsRecovery::deleteRefusal($holder, $plain) !== null
	&& DnsRecovery::deleteRefusal($other_admin, $plain) === null,
	'a recovered account is not deleted by an administrator, and deletes no one; any other delete goes on');
foreach (array('adm/logic/admin_users_permanent_delete_logic.php' => 'permanent_delete()', 'adm/logic/admin_user_logic.php' => 'soft_delete()') as $rel => $call) {
	$src = (string)file_get_contents(PathHelper::getIncludePath($rel));
	$at = strpos($src, 'DnsRecovery::deleteRefusal(');
	check($at !== false && $at < strpos($src, '$user->' . $call), $rel . ' asks before its ' . $call);
}
$edit_src = (string)file_get_contents(PathHelper::getIncludePath('adm/logic/admin_users_edit_logic.php'));
check(strpos($edit_src, 'DnsRecovery::brakeMessage($acting)') !== false && strpos($edit_src, 'DnsRecovery::recentlyRecovered($user)') !== false
	&& strpos($edit_src, 'admin_user_second_factor_gate($session, $user)') !== false,
	'the admin edit page asks the brake before an address or a level changes, and its authenticator reset goes through the gate');
$session->store_session_variables($holder);
$session->stamp_second_factor();

// A passkey made after the recovery opens nothing. One from before opens the
// review to its own session, and lifts nothing until that session answers.
require_once(PathHelper::getIncludePath('logic/recovery_review_logic.php'));
$new_passkey = vault_fixture_passkey((int)$holder->key, 'Made after the recovery');
DnsRecovery::notePasskeyProved($new_passkey);
check(DnsRecovery::recentlyRecovered(dr_reload($holder)) && !DnsRecovery::holderPresent(dr_reload($holder)),
	'a passkey newer than the recovery lifts nothing and opens no review');
check(DnsRecoveryNotice::reviewBanner(dr_reload($holder)) === '', 'and its session is shown no review banner');
$r = recovery_review_logic(array('action' => 'mine'));
check($r->error !== null && DnsRecovery::recentlyRecovered(dr_reload($holder)),
	'a session that proved no old passkey cannot answer the review', (string)$r->error);
$db->prepare("UPDATE usr_users SET usr_factor_recovery_until = NOW() + INTERVAL '2 days' WHERE usr_user_id = ?")->execute(array((int)$holder->key));
SessionControl::forget_user((int)$holder->key);
DnsRecovery::notePasskeyProved($holder_passkey);
check(DnsRecovery::recentlyRecovered(dr_reload($holder)), 'a passkey older than the recovery does not lift the 30 days by itself');
check(!DnsRecovery::factorWaived(dr_reload($holder)), 'it ends the password-only sign-in at once');
check(DnsRecovery::holderPresent(dr_reload($holder)), 'and marks its session as the earlier holder\'s');
$session->store_session_variables(dr_reload($holder));
$session->stamp_second_factor();
check(DnsRecovery::holderPresent(dr_reload($holder)), 'the mark outlives the sign-in that follows a passkey\'s answer');
check(strpos(DnsRecoveryNotice::reviewBanner(dr_reload($holder)), DnsRecoveryNotice::REVIEW_URL) !== false, 'that session is shown the way to the review');
$r = passkey_revoke_logic(array('credential_id' => (int)$new_passkey->key));
check($r->error !== null, 'the refusals hold until the review is answered', (string)$r->error);
$_SERVER['REQUEST_METHOD'] = 'GET';
$r = recovery_review_logic(array('action' => 'mine'));
check($r->data['done'] === null && $r->data['holder'] === true && DnsRecovery::recentlyRecovered(dr_reload($holder)),
	'opening the review answers nothing');
check($r->data['facts']['app_since'] !== null && count($r->data['facts']['passkeys_since']) === 1,
	'it lists the app and the passkey added since', json_encode($r->data['facts']));
$_SERVER['REQUEST_METHOD'] = 'POST';
$r = recovery_review_logic(array('action' => 'mine'));
$holder = dr_reload($holder);
check($r->error === null && $r->data['done'] === 'mine' && !DnsRecovery::recentlyRecovered($holder), 'That was me lifts the 30 days', (string)$r->error);
check($holder->get('usr_totp_enabled_time') !== null && !DnsRecovery::holderPresent($holder), 'and changes nothing else');
$r = passkey_revoke_logic(array('credential_id' => (int)$new_passkey->key));
check($r->error === null && !empty($r->data['revoked']), 'and the action then goes through', (string)$r->error);

// That was not me: what the recovery let in goes, then the 30 days.
$db->prepare("UPDATE usr_users SET usr_dns_recovered_until = NOW() + INTERVAL '30 days' WHERE usr_user_id = ?")->execute(array((int)$holder->key));
SessionControl::forget_user((int)$holder->key);
sleep(1);
$added = vault_fixture_passkey((int)$holder->key, 'Added by whoever recovered it');
$holder = dr_reload($holder);
$generation = (int)$holder->get('usr_session_generation');
$session->store_session_variables($holder);
$session->stamp_second_factor();
DnsRecovery::notePasskeyProved($holder_passkey);
$minted = ApiKey::CreateSessionKey((int)$holder->key, 'Signed in since the recovery');
$minted_key = is_array($minted) ? ($minted['api_key'] ?? reset($minted)) : $minted;
harness_register_key_id((int)$minted_key->key);
$password_before = (string)$holder->get('usr_password');
// The other person is still at it: they hold a second passkey, and the moment
// the first is removed they are back in with it and leave every way in they can.
$second = vault_fixture_passkey((int)$holder->key, 'The other one added since');
$back_in = null;
PasskeyService::onPostRevoke(function (int $user_id, int $credential_id) use (&$back_in, $holder, $second) {
	if ($back_in !== null || $user_id !== (int)$holder->key) { return; }
	$back_in = array();
	$other = new User($user_id, TRUE);
	$other->set('usr_password', User::GeneratePassword('Back_In_Again_1!'));
	$other->save();
	$other->enable_totp('JBSWY3DPEHPK3PXP');
	$third = vault_fixture_passkey($user_id, 'Added while the first was removed');
	$key = ApiKey::CreateSessionKey($user_id, 'Back in with the second passkey');
	$key = is_array($key) ? ($key['api_key'] ?? reset($key)) : $key;
	harness_register_key_id((int)$key->key);
	$back_in = array('passkeys' => array((int)$second->key, (int)$third->key), 'key' => (int)$key->key,
		'generation' => (int)(new User($user_id, TRUE))->get('usr_session_generation'));
});
dr_log_clear();
$r = recovery_review_logic(array('action' => 'not_mine'));
$holder = dr_reload($holder);
check((string)$holder->get('usr_password') !== $password_before && (string)$holder->get('usr_password') !== '',
	'the password the recovery set no longer works, and the account is not left without one');
check((new ApiKey((int)$minted_key->key, TRUE))->get('apk_delete_time') !== null, 'an app sign-in made since the recovery is ended');
check($r->error === null && $r->data['done'] === 'not_mine' && $r->data['kept'] === array(), 'That was not me goes through', (string)$r->error);
check($holder->get('usr_totp_enabled_time') === null && $holder->get('usr_totp_secret') === null, 'the app enrolled since is removed');
$live = array();
foreach (new MultiPasskey(array('user_id' => (int)$holder->key, 'any_domain' => true)) as $pk) { $live[] = (int)$pk->key; }
check(!in_array((int)$added->key, $live, true) && in_array((int)$holder_passkey->key, $live, true),
	'the passkey added since is removed, the earlier one is not');
check($back_in && !array_intersect($live, $back_in['passkeys']), 'and so are the second, and one added while the first was being removed');
check($back_in && (new ApiKey($back_in['key'], TRUE))->get('apk_delete_time') !== null
	&& (int)$holder->get('usr_session_generation') > $back_in['generation'], 'the app and browser sign-ins made meanwhile are ended');
check(!$holder->check_password('Back_In_Again_1!'), 'the password set meanwhile does not work');
check((int)$holder->get('usr_session_generation') > $generation, 'every other session of the account is ended');
check(!DnsRecovery::recentlyRecovered($holder) && !DnsRecovery::factorWaived($holder), 'the 30 days end');
check(strpos((string)$r->data['reset_url'], '/password-reset-2?act_code=') === 0, 'the holder is handed a link to set a new password');
check(strpos(dr_log(), 'not sent to ' . $other_admin->get('usr_email')) !== false && strpos(dr_log(), 'disowned its recovery') !== false,
	'the top administrators are told, and it is logged');
$holder->enable_totp('JBSWY3DPEHPK3PXP');
$holder = dr_reload($holder);
$session->store_session_variables($other_admin);
$session->stamp_second_factor();
check(admin_user_second_factor_gate($session, dr_reload($holder)) === null, 'and an administrator may act on the account again');
$session->store_session_variables($holder);

// ---------------------------------------------------------------------------
section('11. A vault holder, end to end: no vault row and no window is touched');

dr_sign_out();
$fx = vault_fixture_vault('DrVault');
$vault_user = $fx['user'];
$vault_user->set('usr_email_is_verified', true);
$vault_user->save();
$vault_user->enable_totp('JBSWY3DPEHPK3PXP');
$vault_user = dr_reload($vault_user);
$vault_before = dr_vault_rows((int)$vault_user->key);
check(substr_count($vault_before, 'uew_') > 0, 'the fixture holds a vault with unlockers');

$session->store_session_variables($plain);
$request = dr_start($vault_user);
check($request['status']['state'] === 'waiting' && $request['status']['waives'] === true, 'the wait starts');
dr_elapse($vault_user);
$r = DnsRecovery::finish($request['address'], $request['secret']);
$result = dr_set_password($r['url'], 'Vault_Recovered_1!');
$vault_user = dr_reload($vault_user);
check($result->error === null && !$vault_user->has_totp_enabled(), 'the recovery completes');
check(dr_vault_rows((int)$vault_user->key) === $vault_before, 'every passkey, vault and wrapping row is unchanged');
check(!VaultUnlock::isOpen((int)$vault_user->key), 'no unlock window is open: sealed content is still refused');
$session->store_session_variables($vault_user);
check(vault_key_file_logic(array())->error !== null, 'the wrapped keys are not handed to the recovered session');
$r = passkey_revoke_logic(array('credential_id' => (int)$fx['passkey']->key));
check(empty($r->data['revoked']) && dr_vault_rows((int)$vault_user->key) === $vault_before, 'the vault\'s passkey cannot be revoked');

// ---------------------------------------------------------------------------
section('12. The setting');

$session->store_session_variables($plain);
$setting_user = dr_user('DrSetting');
$setting_user->enable_totp('JBSWY3DPEHPK3PXP');
$setting_user = dr_reload($setting_user);

harness_set_setting_mem('dns_recovery', 'password');
$request = dr_start($setting_user);
check($request['status']['state'] === 'waiting' && $request['status']['waives'] === false, 'password: the hold, never the three-day wait');
dr_elapse($setting_user);
$r = DnsRecovery::finish($request['address'], $request['secret']);
$result = dr_set_password($r['url'], 'Setting_Password_1!');
$setting_user = dr_reload($setting_user);
check($result->error === null && $setting_user->check_password('Setting_Password_1!') && $setting_user->has_totp_enabled()
	&& Login2fa::owesFactor($setting_user) && !DnsRecovery::factorWaived($setting_user),
	'password: the password is reset and the factor is still asked');

harness_set_setting_mem('dns_recovery', 'password_and_factor');
dr_forget($setting_user);
$request = dr_start($setting_user);
check($request['status']['waives'] === true, 'a three-day wait starts');
harness_set_setting_mem('dns_recovery', 'password');
DnsRecovery::watch();
check(dr_wait($setting_user)->get('drw_cancel_reason') === DnsRecovery::REASON_SETTING, 'turning the setting to password stops it');

harness_set_setting_mem('dns_recovery', 'off');
$before = $count_codes();
check(password_reset_dns_logic(array('email' => (string)$setting_user->get('usr_email')))->data['request'] === null
	&& $count_codes() === $before, 'off: the asking page offers nothing');
check(DnsRecovery::request((string)$setting_user->get('usr_email')) !== null && $count_codes() === $before, 'off: no request is kept');
check(DnsRecovery::check($request['address'], $request['secret'])['state'] === 'invalid'
	&& DnsRecovery::finish($request['address'], $request['secret'])['state'] === 'invalid', 'off: check and Finish refuse');
check(!DnsRecovery::eligible($setting_user), 'off: no account is eligible');
harness_set_setting_mem('dns_recovery', 'password_and_factor');

// ---------------------------------------------------------------------------
section('13. The platform never writes the record itself');

$driver = new FakeDnsDriver(array('api_token' => 'unused'));
$driver->zones['example.com'] = array();
$reconciler = new DnsReconciler(new MemoryDnsOwnershipStore());
$plan = new DnsRecordPlan('example.com', 'mailbox');
$plan->addRecord('TXT', '_joinery-recovery.example.com', 'anything');
$plan->addRecord('TXT', '_Joinery-Recovery.sub.example.com', 'anything');
$plan->addRecord('CNAME', 'x._joinery-recovery.example.com', 'elsewhere.example.net');
$plan->addRecord('TXT', '*.example.com', 'Joinery-Recovery=' . str_repeat('a', 64));
$plan->addRecord('TXT', 'example.com', 'joinery-recovery=' . str_repeat('b', 64));
$plan->addRecord('TXT', 'mail.example.com', '"joinery-" "recovery=' . str_repeat('c', 64) . '"');
$plan->addRecord('TXT', 'example.com', 'v=spf1 -all');
$refused = 0;
$written = 0;
foreach ($reconciler->apply($driver, 'example.com', $plan) as $row) {
	if ($row['action'] === 'failed' && !$row['ok']) { $refused++; }
	if ($row['action'] === 'created') { $written++; }
}
check($refused === 6 && $written === 1 && count($driver->writes) === 1,
	'the label at any depth and the value at any name, wildcard and split strings included, are refused; an ordinary record is written',
	$refused . ' refused, ' . $written . ' written: ' . implode(' | ', $driver->writes));
$driver->seed('example.com', array(new DnsRecord('TXT', '_joinery-recovery.example.com', 'anything')));
$adopted = $reconciler->apply($driver, 'example.com', (new DnsRecordPlan('example.com', 'mailbox'))->addRecord('TXT', '_joinery-recovery.example.com', 'anything'));
check($adopted[0]['action'] === 'failed', 'one already published is not adopted either', $adopted[0]['action']);

// Every place that hands a record to a DNS host asks first.
$unasked = array();
$tree = tree_walk(PathHelper::getIncludePath(''));
foreach ($tree as $file) {
	$path = str_replace('\\', '/', $file->getPathname());
	if (substr($path, -4) !== '.php' || preg_match('#/(tests|vendor|node_modules|specs|uploads)/|/includes/dns/drivers/|/includes/dns/Dns[A-Za-z]*DriverBase\.php$#', $path)) {
		continue;
	}
	$src = (string)file_get_contents($path);
	$writes = preg_match_all('/->(createRecord|updateRecord)\(/', $src);
	if ($writes > 0 && substr_count($src, 'DnsRecovery::refuseRecord(') < $writes) {
		$unasked[] = substr($path, strlen(PathHelper::getIncludePath('')));
	}
}
check($unasked === array(), 'every createRecord() and updateRecord() call in the tree has its DnsRecovery::refuseRecord()', implode(', ', $unasked));
try {
	DnsRecovery::refuseRecord('TXT', '_joinery-recovery.example.com', 'x');
	check(false, 'refuseRecord() throws for a recovery record');
} catch (DnsProviderException $e) {
	check(true, 'refuseRecord() throws for a recovery record');
}

// ---------------------------------------------------------------------------
section('14. Two waits an account a day');

$capped = dr_user('DrCapped');
foreach (array(1, 2) as $n) {
	$request = dr_start($capped);
	check($request['status']['state'] === 'waiting', 'wait ' . $n . ' starts', json_encode($request['status']));
	$second = DnsRecovery::request((string)$capped->get('usr_email'));
	dr_publish($second['value']);
	if ($n === 1) {
		check(DnsRecovery::check($second['address'], $second['secret'])['state'] === 'busy', 'one wait at a time per account');
	}
	DnsRecovery::cancelFor((int)$capped->key, DnsRecovery::REASON_ACCOUNT_CANCELLED);
}
$request = dr_start($capped);
check($request['status']['state'] === 'limit', 'a third in one day is refused', json_encode($request['status']));

// ---------------------------------------------------------------------------
section('14b. That was not me, answered on two of the holder\'s devices at once');

$two = dr_user('DrTwoDevices');
$earlier = vault_fixture_passkey((int)$two->key, 'The holder, from before');
$db->prepare("UPDATE pkc_passkey_credentials SET pkc_create_time = NOW() - INTERVAL '90 days' WHERE pkc_passkey_credential_id = ?")->execute(array((int)$earlier->key));
$since = array(vault_fixture_passkey((int)$two->key, 'Added since'), vault_fixture_passkey((int)$two->key, 'Added since too'));
$db->prepare("UPDATE usr_users SET usr_dns_recovered_until = NOW() + INTERVAL '29 days' WHERE usr_user_id = ?")->execute(array((int)$two->key));
$two = dr_reload($two);
$session->store_session_variables($two);
$session->stamp_second_factor();
$other_answered = false;
PasskeyService::onPostRevoke(function (int $user_id, int $credential_id) use (&$other_answered, $two, $db) {
	if ($other_answered || $user_id !== (int)$two->key) { return; }
	$other_answered = true;                  // the other device's answer has just ended the 30 days
	$db->prepare('UPDATE usr_users SET usr_dns_recovered_until = NULL WHERE usr_user_id = ?')->execute(array($user_id));
});
$kept = DnsRecovery::disown($two);
$live = array();
foreach (new MultiPasskey(array('user_id' => (int)$two->key, 'any_domain' => true)) as $pk) { $live[] = (int)$pk->key; }
check($other_answered && in_array((int)$earlier->key, $live, true), 'the passkey from before the recovery stays');
check($kept === array() && !array_intersect($live, array((int)$since[0]->key, (int)$since[1]->key)), 'the ones added since go');
$password_now = (string)dr_reload($two)->get('usr_password');
check(DnsRecovery::disown(dr_reload($two)) === array() && (string)dr_reload($two)->get('usr_password') === $password_now,
	'an account with no recovery to answer for is left as it is');

// ---------------------------------------------------------------------------
section('15. A wait stopped while Finish is under way leaves no code that works');

dr_sign_out();
$race = dr_user('DrRace');
$request = dr_start($race);
dr_elapse($race);
$stale = dr_wait($race);                 // read before Finish stores its code, as a Stop waiting on Finish would
$r = DnsRecovery::finish($request['address'], $request['secret']);
check($r['state'] === 'reset', 'Finish issues its code');
$code_id = (int)dr_wait($race)->get('drw_reset_code_id');
check(DnsRecovery::cancel($stale, DnsRecovery::REASON_LINK_CANCELLED), 'the Stop goes through');
$q = $db->prepare('SELECT act_delete_time FROM act_activation_codes WHERE act_activation_code_id = ?');
$q->execute(array($code_id));
check($code_id > 0 && $q->fetchColumn() !== null, 'the code Finish issued is ended, though the Stop never saw it');
$result = dr_set_password($r['url'], 'Race_Password_1!');
check($result->error !== null && !dr_reload($race)->check_password('Race_Password_1!'), 'it sets no password');

// Even a code that outlived its wait sets nothing.
$db->prepare('UPDATE act_activation_codes SET act_delete_time = NULL WHERE act_activation_code_id = ?')->execute(array($code_id));
$result = dr_set_password($r['url'], 'Race_Password_2!');
check($result->error !== null && strpos((string)$result->error, 'stopped') !== false && !dr_reload($race)->check_password('Race_Password_2!'),
	'a live code of a stopped wait is refused by the password page', (string)$result->error);
$q->execute(array($code_id));
check($q->fetchColumn() !== null, 'and is ended there');

// A password set meanwhile by the account itself, or by an administrator.
dr_forget($race);
$request = dr_start(dr_reload($race));
check(!dr_wait($race)->get('drw_waives_factor'), 'a one-hour hold is for a password alone');
$race = dr_reload($race);
$race->set('usr_password', User::GeneratePassword('Race_Password_3!'));
$race->save();
check(dr_wait($race)->get('drw_cancel_reason') === DnsRecovery::REASON_PASSWORD_CHANGED, 'a new password on the account stops it');
dr_forget($race);
$race = dr_reload($race);
$race->enable_totp('JBSWY3DPEHPK3PXP');
$request = dr_start(dr_reload($race));
check((bool)dr_wait($race)->get('drw_waives_factor'), 'a three-day wait is for a lost factor');
$race = dr_reload($race);
$race->set('usr_password', User::GeneratePassword('Race_Password_4!'));
$race->save();
check(dr_wait($race)->get('drw_state') === 'waiting', 'and goes on: a password does not bring the factor back');

$finish_src = (string)file_get_contents(PathHelper::getIncludePath('includes/DnsRecovery.php'));
$fn = substr($finish_src, strpos($finish_src, 'public static function finish('));
check(strpos($fn, 'self::proof(') < strpos($fn, 'FOR UPDATE'), 'Finish asks the nameservers before it locks the wait');

// ---------------------------------------------------------------------------
section('The pages: opening changes nothing, and the checks are limited');

$_SERVER['REQUEST_METHOD'] = 'GET';
$page = password_reset_dns_check_logic(array('address' => $request['address'], 'secret' => $request['secret']));
check($page->data['status'] === null, 'opening the check page runs no check');
$page = password_reset_dns_cancel_logic(array('c' => 'whatever'));
check($page->data['done'] === null, 'opening the Cancel link stops nothing');
$_SERVER['REQUEST_METHOD'] = 'POST';
dr_publish(null);
$limited = false;
for ($i = 0; $i < 12; $i++) {
	$page = password_reset_dns_check_logic(array('address' => 'nobody@' . DR_DOMAIN, 'secret' => str_repeat('a', 64), 'action' => 'check'));
	if ($page->error !== null) { $limited = true; break; }
	if ($i === 0) {
		check(($page->data['status']['state'] ?? '') === 'not_proved', 'an address with no account reads as any other until the record is seen',
			json_encode($page->data['status']));
	}
}
check($limited && $i === 10, 'the eleventh check in 15 minutes from one network is refused', 'refused at ' . $i);

} catch (Throwable $e) {
	echo dr_log();
	check(false, "unexpected exception", get_class($e) . ": " . $e->getMessage() . " @ " . $e->getFile() . ":" . $e->getLine() . "\n" . $e->getTraceAsString());
}

dr_forget_stepup();
harness_finish();
