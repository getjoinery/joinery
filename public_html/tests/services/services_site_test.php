<?php
/** @joinery-test
 * name: services_site
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * The site side of Joinery-run services (specs/services_phase2_platform.md
 * §4, §9 — build item 6, without the managed target):
 *
 *   - The Connect flow: the button mints a single-use state and builds the
 *     operator's authorise URL; the landing refuses a spent or foreign state,
 *     a declined approval, an address with no code (a key in it is not read)
 *     and a malformed key; it trades the code and its session's proof for the
 *     pair, seals it and reads the account from the operator.
 *   - The getjoinery email provider: "register" is the enrol call; not
 *     entitled says the operator's sentence and writes nothing; entitled
 *     writes the nine send settings through HostedMailSettingsMap and keeps
 *     the records; the sending-domain state follows the operator's answer.
 *   - The daily poll writes the five banner settings under the services
 *     state, and HostedPlanNotice renders them with the first door at 80%.
 *   - The switch-over: once another provider is proven, the getjoinery mail
 *     service is released and its dead credential cleared.
 *
 * The operator is a php -S on a loopback port answering canned JSON per
 * action and logging what it was asked. Writes go to the test database.
 *
 * Run: php tests/run.php --only=tests/services/services_site_test.php
 *
 * @version 1.9 - the Email step for a site at a name that is part of a domain offers no DNS move
 * @version 1.8 - the one-time code
 * @version 1.7 - a site that stops using a service is told the subscription goes on and where to cancel it
 * @version 1.6 - backup storage and no recovery key: the banner says backups are off, and the status call says why
 * @version 1.5 - the status call says the backup schedule of a site with backup storage there
 * @version 1.4 - the enrol records the included-mail identity
 * @version 1.3 - HostedMailSettingsMap::defaultFrom gives a blank site hello@ its domain, once (B166)
 * @version 1.2 - the operator fakes name the host itself as the sending domain
 * @version 1.1 - disconnect releases both services
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();
// A live session before any \$_SESSION write: FormWriter and OAuth2State start
// one when none is active, which would replace what the test put there.
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
require_once(PathHelper::getIncludePath('tests/lib/logic.php'));
require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
require_once(PathHelper::getIncludePath('tasks/ServicesStatusPoll.php'));

// ── The operator, faked ─────────────────────────────────────────────────────
function svc_operator_start(): ?array {
	$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	if (!$sock) { return null; }
	$name = stream_socket_get_name($sock, false);
	fclose($sock);
	$port = (int)substr((string)$name, strrpos((string)$name, ':') + 1);
	$dir = sys_get_temp_dir() . '/svcop_' . getmypid() . '_' . $port;
	@mkdir($dir, 0777, true);
	$router = $dir . '/router.php';
	file_put_contents($router, '<?php
$dir = __DIR__;
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (!preg_match("#^/api/v1/action/server_manager/([a-z_]+)$#", $path, $m)) { http_response_code(404); echo "{}"; exit; }
$action = $m[1];
$headers = function_exists("getallheaders") ? getallheaders() : array();
$log = array("action" => $action, "body" => json_decode(file_get_contents("php://input"), true),
	"public_key" => (string)($headers["public-key"] ?? $headers["Public-Key"] ?? ""),
	"secret_key" => (string)($headers["secret-key"] ?? $headers["Secret-Key"] ?? ""));
file_put_contents($dir . "/requests.log", json_encode($log) . "\n", FILE_APPEND);
$file = $dir . "/" . $action . ".json";
if (!is_file($file)) { http_response_code(404); echo json_encode(array("error" => "no canned answer for " . $action)); exit; }
$canned = json_decode(file_get_contents($file), true);
http_response_code((int)($canned["http"] ?? 200));
header("Content-Type: application/json");
echo json_encode($canned["reply"]);
');
	$descriptors = array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w'));
	$proc = proc_open(array('php', '-S', '127.0.0.1:' . $port, $router), $descriptors, $pipes);
	if (!is_resource($proc)) { return null; }
	for ($i = 0; $i < 100; $i++) {
		$s = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
		if ($s) { fclose($s); return array('proc' => $proc, 'port' => $port, 'dir' => $dir); }
		usleep(50000);
	}
	proc_terminate($proc);
	return null;
}
function svc_operator_answer(array $op, string $action, array $reply, int $http = 200): void {
	file_put_contents($op['dir'] . '/' . $action . '.json', json_encode(array('http' => $http, 'reply' => $reply)));
}
function svc_operator_requests(array $op): array {
	$out = array();
	foreach (file($op['dir'] . '/requests.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $line) {
		$out[] = json_decode($line, true);
	}
	@unlink($op['dir'] . '/requests.log');
	return $out;
}

$op = svc_operator_start();
if ($op === null) {
	section('fixture');
	harness_skip('no loopback operator could start');
	harness_finish();
	exit;
}
harness_defer(function () use ($op) {
	if (is_resource($op['proc'])) { proc_terminate($op['proc']); proc_close($op['proc']); }
	foreach (glob($op['dir'] . '/*') ?: array() as $f) { @unlink($f); }
	@rmdir($op['dir']);
});
$operator_url = 'http://127.0.0.1:' . $op['port'];

// The site: its host is what webDir says. Settings are written to the test
// database; the ones this touches are restored to blank at the end.
$site_host = 'site-' . substr(md5(uniqid('', true)), 0, 6) . '.example.com';
harness_set_setting_mem('webDir', $site_host);
$touched = array('services_url', 'services_api_public_key', 'services_api_secret_key', 'services_account',
	'services_mail_state', 'email_service', 'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password',
	'smtp_sender', 'smtp_helo', 'smtp_hostname', 'smtp_auth', 'hosted_plan_state', 'hosted_plan_until_time',
	'hosted_plan_notice', 'hosted_plan_allowances', 'hosted_plan_manage_url', 'email_test_send_last_success',
	'defaultemail', 'defaultreplyto', 'dns_move_pending', 'included_mail_identity', 'backup_target_id',
	BackupRecoveryKey::PUBLIC_KEY_SETTING, BackupRecoveryKey::PROOF_SETTING);
$before = array();
foreach ($touched as $name) { $before[$name] = (string)get_setting_raw($name); }
harness_defer(function () use ($touched, $before) {
	foreach ($touched as $name) {
		Setting::put($name, $before[$name]);
		Globalvars::get_instance()->forget_setting($name);
	}
});
$put = function (string $name, string $value) {
	Setting::put($name, $value);
	Globalvars::get_instance()->forget_setting($name);
};
$put('services_url', $operator_url);
$put('services_api_public_key', '');
$put('services_api_secret_key', '');
$put('services_account', '');
$put('services_mail_state', '');
$put('email_service', '');
$put('hosted_plan_state', '');
foreach (array('smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_sender', 'smtp_helo', 'smtp_hostname', 'smtp_auth') as $name) {
	$put($name, '');
}

// ── Connect ─────────────────────────────────────────────────────────────────
section('connect: the button mints a state and builds the authorise URL');
$saved_session = $_SESSION ?? array();
$_SESSION = array('loggedin' => 1, 'usr_user_id' => 1, 'permission' => 10);
check(!ServicesClient::connected(), 'a fresh site is not connected');
check(ServicesClient::host() === $site_host, 'the site names itself by webDir');
$url = ServicesClient::connectUrl('mail_send');
$parsed = parse_url($url);
parse_str((string)($parsed['query'] ?? ''), $q);
check(strpos($url, $operator_url . '/services/authorize?') === 0, 'the authorise URL is on the operator');
check(($q['site'] ?? '') === $site_host && ($q['return'] ?? '') === 'https://' . $site_host . '/services_connected',
	'it carries the site and its own return address', json_encode($q));
check(strlen((string)($q['state'] ?? '')) === 64, 'and a 64-character state', (string)($q['state'] ?? ''));
$state = (string)$q['state'];
$proof = (string)($_SESSION[OAuth2State::SESSION_KEY][$state]['payload']['proof'] ?? '');
check(strlen($proof) === 64 && ($q['challenge'] ?? '') === hash('sha256', $proof) && strpos($url, $proof) === false,
	'and the hash of a proof that stays in the session');

section('connect: the landing refuses what it should');
$gives = function (array $data, int $http = 200) use ($op) { svc_operator_answer($op, 'services_redeem', $data, $http); };
$gives(array('status' => 'success', 'data' => array('public_key' => 'nope', 'secret_key' => 'secret_abc12345')));
$r = ServicesClient::finishConnect(array('state' => 'not-a-state', 'code' => 'c1'));
check(!$r['ok'] && strpos($r['message'], 'expired or was already used') !== false, 'an unknown state is refused');
$r = ServicesClient::finishConnect(array('state' => $state, 'error' => 'declined'));
check(!$r['ok'] && strpos($r['message'], 'not approved') !== false && $r['step'] === 'mail_send', 'a declined approval is refused, and the state is spent');
$r = ServicesClient::finishConnect(array('state' => $state, 'code' => 'c1'));
check(!$r['ok'], 'the same state does not land twice');
check(svc_operator_requests($op) === array(), 'and the operator was asked nothing');
$state2 = (string)parse_url(ServicesClient::connectUrl('backups'), PHP_URL_QUERY);
parse_str($state2, $q2);
$r = ServicesClient::finishConnect(array('state' => $q2['state'], 'code' => 'c1'));
check(!$r['ok'] && strpos($r['message'], 'shape') !== false && $r['step'] === 'backups', 'a malformed key is refused; the step it came from is kept');
parse_str((string)parse_url(ServicesClient::connectUrl('backups'), PHP_URL_QUERY), $q2);
$r = ServicesClient::finishConnect(array('state' => $q2['state'], 'public_key' => 'public_abc12345', 'secret_key' => 'secret_abc12345'));
check(!$r['ok'] && strpos($r['message'], 'no connection code') !== false, 'a key in the address is not read', $r['message']);
$gives(array('error' => 'That connection code has expired or was already used. Press Connect again.'), 400);
parse_str((string)parse_url(ServicesClient::connectUrl('backups'), PHP_URL_QUERY), $q2);
$r = ServicesClient::finishConnect(array('state' => $q2['state'], 'code' => 'c1'));
check(!$r['ok'] && strpos($r['message'], 'already used') !== false && $r['step'] === 'backups', 'the operator\'s refusal is what the owner reads', $r['message']);
check(!ServicesClient::connected(), 'nothing was stored by any refusal');
svc_operator_requests($op);

section('connect: a good landing seals the pair and reads the account');
svc_operator_answer($op, 'services_status', array('status' => 'success', 'data' => array(
	'connected' => true, 'account' => 'owner@example.com', 'manage_url' => 'https://op.example/profile/server_manager/services', 'services' => array())));
$state3 = (string)parse_url(ServicesClient::connectUrl('mail_send'), PHP_URL_QUERY);
parse_str($state3, $q3);
$gives(array('status' => 'success', 'data' => array('public_key' => 'public_sitekey123', 'secret_key' => 'secret_sitekey123')));
$r = ServicesClient::finishConnect(array('state' => $q3['state'], 'code' => 'c3'));
check($r['ok'] && strpos($r['message'], 'owner@example.com') !== false, 'the landing succeeds and names the account', $r['message']);
check(ServicesClient::connected() && ServicesClient::account() === 'owner@example.com', 'the site is connected');
$stored = (string)get_setting_raw('services_api_secret_key');
check($stored !== 'secret_sitekey123' && (SecretBox::looksEncrypted($stored) || $stored === ''), 'the secret is sealed at rest', substr($stored, 0, 12));
$reqs = svc_operator_requests($op);
$traded = array_shift($reqs);
check($traded['action'] === 'services_redeem' && $traded['body']['code'] === 'c3' && $traded['body']['host'] === $site_host
	&& hash('sha256', $traded['body']['proof']) === $q3['challenge'] && $traded['public_key'] . $traded['secret_key'] === '',
	'the site traded the code and its proof for the pair, with no key of its own', json_encode($traded));
check(count($reqs) === 1 && $reqs[0]['action'] === 'services_status' && $reqs[0]['public_key'] === 'public_sitekey123'
	&& $reqs[0]['secret_key'] === 'secret_sitekey123' && ($reqs[0]['body']['host'] ?? '') === $site_host,
	'the status call went over the new key pair with the host', json_encode($reqs));
if (ServicesClient::serviceTarget() === null) {
	check(!array_key_exists('verify_every_days', $reqs[0]['body']), 'a site with no backup storage there says nothing of its backups', json_encode($reqs[0]['body']));
}
$shelf = new BackupTarget(NULL);
$shelf->set('bkt_name', harness_fixture_name('Site shelf'));
$shelf->set('bkt_provider', StorageProvider::SERVICE);
$shelf->set('bkt_bucket', 'shelf-bucket');
$shelf->set('bkt_enabled', true);
$shelf->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $shelf->key);
(new ServicesClient())->status();
$body = svc_operator_requests($op)[0]['body'];
check(($body['host'] ?? '') === $site_host && ($body['verify_every_days'] ?? null) === BackupRunner::verify_every_days()
	&& array_key_exists('backup_frequency', $body) && $body['backup_frequency'] === BackupNightly::frequency(),
	'one with backup storage there says how often it backs up and verifies', json_encode($body));
$shelf->permanent_delete();

section('connect: the landing page logic');
$_SERVER['HTTP_HOST'] = $site_host;
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
$state4 = (string)parse_url(ServicesClient::connectUrl('mail_send'), PHP_URL_QUERY);
parse_str($state4, $q4);
$res = harness_call_logic('logic/services_connected_logic.php', 'services_connected_logic',
	array('state' => $q4['state'], 'code' => 'c4'), 'GET');
check($res->redirect === '/setup?step=mail_send' && !empty($_SESSION['setup_services_connect_result']['ok']),
	'the landing redirects to the wizard step with its message', (string)$res->redirect);
$signed_in = $_SESSION;
$_SESSION = array();
$res = harness_call_logic('logic/services_connected_logic.php', 'services_connected_logic', array('state' => 'st', 'code' => 'c5', 'secret_key' => 'x'), 'GET');
check((string)$res->redirect === '/login' && SessionControl::get_instance()->get_return() === '/services_connected?state=st&code=c5',
	'signed out: the code waits for the sign-in', (string)SessionControl::get_instance()->get_return());
$_SESSION = $signed_in;
$_SERVER['HTTP_HOST'] = 'other.example.com';
$res = harness_call_logic('logic/services_connected_logic.php', 'services_connected_logic', array('state' => 'x'), 'GET');
check(strpos((string)($res->data['error'] ?? ''), 'not addressed to this site') !== false, 'a landing on another host is refused');
$_SERVER['HTTP_HOST'] = $site_host;
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty';
$res = harness_call_logic('logic/services_connected_logic.php', 'services_connected_logic', array('state' => 'x'), 'GET');
check(strpos((string)($res->data['error'] ?? ''), 'opened as a page') !== false, 'a non-navigation fetch is refused');
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
$res = harness_call_logic('logic/services_connected_logic.php', 'services_connected_logic', array('state' => 'x'), 'POST');
check(strpos((string)($res->data['error'] ?? ''), 'link, not a form') !== false, 'a POST landing is refused');
$_SESSION['permission'] = 5;
$res = harness_call_logic('logic/services_connected_logic.php', 'services_connected_logic', array('state' => 'x'), 'GET');
check(strpos((string)($res->data['error'] ?? ''), 'owner') !== false, 'only the owner connects');
$_SESSION['permission'] = 10;
unset($_SESSION['setup_services_connect_result']);

// ── The provider ────────────────────────────────────────────────────────────
section('provider: not entitled says the operator\'s sentence and writes nothing');
$plan = EmailSender::getDiscoveredProviders();
check(isset($plan['joinery_services']) && $plan['joinery_services'] === 'JoineryServicesProvider', 'the getjoinery provider is discovered');
check(in_array('SendingDomainRegistrar', class_implements('JoineryServicesProvider'), true)
	&& in_array('DkimRecordSource', class_implements('JoineryServicesProvider'), true), 'it registers a sending domain and reports records');
svc_operator_answer($op, 'services_enroll', array('status' => 'success', 'data' => array(
	'service' => 'mail', 'entitled' => false, 'state' => 'unpaid', 'paid_until' => null,
	'notice' => '', 'manage_url' => 'https://op.example/profile/server_manager/services')));
$reg = JoineryServicesProvider::createSendingDomain($site_host);
check($reg['status'] === 'error' && strpos($reg['error'], 'not entitled') !== false && strpos($reg['error'], 'https://op.example') !== false,
	'not entitled: an error with the sentence and the manage link', json_encode($reg));
check((string)get_setting_raw('email_service') === '' && (string)get_setting_raw('smtp_host') === '', 'nothing written');
check(JoineryServicesProvider::getSendingDomainState($site_host) === 'not_registered', 'the domain is not registered');
svc_operator_requests($op);
$v = JoineryServicesProvider::validateConfiguration();
check(!$v['valid'] && strpos($v['errors'][0], 'not set up') !== false, 'the provider says it is not set up');

section('provider: entitled writes the nine settings and keeps the records');
$records = array(
	array('type' => 'CNAME', 'name' => 's2g._domainkey.' . $site_host, 'value' => 'dkim.smtp2go.net', 'purpose' => 'DKIM'),
	array('type' => 'CNAME', 'name' => 'em.' . $site_host, 'value' => 'return.smtp2go.net', 'purpose' => 'Return-Path'),
);
svc_operator_answer($op, 'services_enroll', array('status' => 'success', 'data' => array(
	'service' => 'mail', 'entitled' => true, 'state' => 'active', 'paid_until' => '2030-01-01 23:59:59', 'notice' => '',
	'manage_url' => 'https://op.example/profile/server_manager/services',
	'domain' => $site_host, 'domain_state' => 'domain_added', 'records' => $records,
	'mail' => array('service' => 'smtp', 'host' => 'mail.smtp2go.com', 'port' => 587, 'username' => 't9-abc123',
		'password' => 'Pw ' . str_repeat('x', 25), 'sender' => 'bounces@' . $site_host,
		'helo' => $site_host, 'hostname' => $site_host,
		'domain' => $site_host, 'domain_state' => 'domain_added', 'records' => $records))));
$reg = JoineryServicesProvider::createSendingDomain($site_host);
check($reg['status'] === 'ok', 'entitled: registered', json_encode($reg));
$reqs = svc_operator_requests($op);
check(count($reqs) === 1 && ($reqs[0]['body']['service'] ?? '') === 'mail' && ($reqs[0]['body']['host'] ?? '') === $site_host, 'one enrol call, for mail, naming the host');
check((string)get_setting_raw('email_service') === 'joinery_services', 'email_service is joinery_services');
check((string)get_setting_raw('smtp_host') === 'mail.smtp2go.com' && (string)get_setting_raw('smtp_port') === '587'
	&& (string)get_setting_raw('smtp_username') === 't9-abc123'
	&& Setting::openStored('smtp_password', (string)get_setting_raw('smtp_password')) === 'Pw ' . str_repeat('x', 25)
	&& (string)get_setting_raw('smtp_sender') === 'bounces@' . $site_host && (string)get_setting_raw('smtp_helo') === $site_host
	&& (string)get_setting_raw('smtp_hostname') === $site_host && (string)get_setting_raw('smtp_auth') === '1',
	'the SMTP values land through the shared map, the password untrimmed');
check(ServicesClient::mailEnrolled(), 'the site sends through getjoinery');
check((string)get_setting_raw('included_mail_identity') === 'mail.smtp2go.com|t9-abc123' && EmailSender::usesIncludedMail(),
	'the credential is recorded as included mail', (string)get_setting_raw('included_mail_identity'));
$ms = ServicesClient::mailState();
check($ms['domain'] === $site_host && $ms['domain_state'] === 'domain_added' && count($ms['records']) === 2
	&& $ms['paid_until'] === '2030-01-01 23:59:59', 'the operator\'s answer is kept, without the password', json_encode($ms));
check(strpos((string)get_setting_raw('services_mail_state'), 'Pw ') === false, 'no password in the recorded state');
check(JoineryServicesProvider::validateConfiguration()['valid'], 'the provider is configured');
check(JoineryServicesProvider::getSendingDomainState($site_host) === 'unverified', 'the sender domain is unverified while the records pend');
$dk = JoineryServicesProvider::getDkimStatus($site_host);
check($dk['status'] === 'ok' && count($dk['records']) === 2 && $dk['records'][1]['purpose'] === 'Return-Path', 'the records come back for the publish box');
check(EmailSender::activeServiceKey() === 'joinery_services', 'EmailSender sees the active service');

section('provider: it answers for the enrolled domain only (B45)');
$other = 'second-domain.example';
check(JoineryServicesProvider::getSendingDomainState($other) === 'not_registered', 'another mail domain of the site is not registered');
check(JoineryServicesProvider::getDkimStatus($other) === array('status' => 'not_registered', 'records' => array()), 'and gets none of the first domain\'s records');
$reg = JoineryServicesProvider::createSendingDomain($other);
check($reg['status'] === 'error' && strpos($reg['error'], $site_host) !== false && strpos($reg['error'], $other) !== false,
	'registering it says which domain the service sends for', json_encode($reg));
check(JoineryServicesProvider::getSendingDomainState(strtoupper('Mail.' . $site_host)) === 'unverified'
	&& JoineryServicesProvider::getSendingDomainState(DnsAuthChecker::organisationalDomain($site_host)) === 'unverified',
	'a name under the same main domain is answered for: the signature counts there');
svc_operator_requests($op);

section('the Email step for a site at a name that is part of a domain: its DNS is not offered to be moved');
require_once(PathHelper::getThemeFilePath('setup_logic.php', 'logic'));
/** What the Email step shows with $keys in the session. */
$step = function (array $keys) use ($site_host) {
	$_SESSION = $keys + $_SESSION;
	$viewer = new User(1, TRUE);
	$settings = Globalvars::get_instance();
	$site_name = $site_host;
	$page = new PublicPage();
	ob_start();
	include(PathHelper::getIncludePath('includes/setup_steps/mail_send.php'));
	return ob_get_clean();
};
harness_set_setting_mem('defaultemail', 'hello@' . $site_host);
harness_defer(function () use ($site_host) {   // the step makes the site's own mail domain and mailbox
	$made = class_exists('InboundEmailDomain') ? InboundEmailDomain::GetByDomain($site_host) : null;
	if ($made) { $made->permanent_delete(); }
});
(new ReflectionProperty('DnsPublishBox', 'ns_cache'))->setValue(null, array($site_host => array('dns1.registrar-servers.com')));
$said = $step(array());
check(strpos($said, 'Where is your domain managed?') !== false, 'the step asks where the domain is managed', substr(strip_tags($said), 0, 500));
check(strpos($said, 'I will move DNS management to Linode') === false && strpos($said, 'data-move-instead') === false
	&& strpos($said, 'mail_send_move') === false, 'no choice, no notice and no form begins a move');
check(strpos($said, $site_host . ' is part of example.com. Moving its DNS would mean changing the nameservers of example.com') !== false,
	'whoever picks Linode reads why not');
$begun = json_encode(array('domain' => $site_host, 'target' => 'linode', 'target_label' => 'Linode DNS',
	'nameservers' => array('ns1.linode.com'), 'copied' => array(), 'summary' => '', 'time' => gmdate('Y-m-d H:i:s')));
harness_set_setting_mem('dns_move_pending', $begun);
foreach (array('before the change' => 'dns1.registrar-servers.com', 'after it' => 'ns1.linode.com') as $when => $ns) {
	(new ReflectionProperty('DnsPublishBox', 'ns_cache'))->setValue(null, array($site_host => array($ns)));
	$said = $step(array());
	check(strpos($said, 'Do not change the nameservers of example.com') !== false && strpos($said, 'set them back') !== false
		&& strpos($said, 'One step remains') === false, 'a move begun for it says to leave them alone or set them back, ' . $when);
}
harness_set_setting_mem('dns_move_pending', '');
$tester = $_SESSION['usr_user_id'];
$_SESSION['usr_user_id'] = (int)make_user('SvcOwner', 10)->key;
SetupSteps::resetViewer();
harness_call_logic('logic/setup_logic.php', 'setup_logic', array('action' => 'mail_send_move', 'step' => 'mail_send',
	'dns_move_target' => 'linode', 'move_cred_access_token' => 'none'), 'POST');
check(strpos((string)($_SESSION['setup_mail_send_result']['move']['error'] ?? ''), $site_host . ' is part of example.com') !== false
	&& (string)get_setting_raw('dns_move_pending') === '', 'a press that arrives all the same is refused in the same words and begins nothing',
	json_encode($_SESSION['setup_mail_send_result'] ?? null));
$said = $step(array());
check(substr_count($said, 'Moving this DNS is not offered.') === 1 && strpos($said, 'mail_send_move') === false, 'and the step shows the reason, with no form to press again');
$put('dns_move_pending', $begun);
$put('email_service', '');
harness_call_logic('logic/setup_logic.php', 'setup_logic', array('action' => 'mail_send_move_cancel', 'step' => 'mail_send'), 'POST');
check((string)get_setting_raw('dns_move_pending') === '', 'the owner\'s answer ends it, whichever service the site sends with');
$put('email_service', ServicesClient::MAIL_SERVICE_KEY);
$_SESSION['usr_user_id'] = $tester;
SetupSteps::resetViewer();

svc_operator_answer($op, 'services_status', array('status' => 'success', 'data' => array(
	'connected' => true, 'account' => 'owner@example.com', 'manage_url' => 'https://op.example/profile/server_manager/services',
	'services' => array('mail' => array('service' => 'mail', 'state' => 'active', 'paid_until' => '2030-01-01 23:59:59', 'entitled' => true,
		'figure' => 812, 'allowance' => 1000, 'unit' => 'sends', 'label' => 'Email sent this month', 'used_label' => '812',
		'allowance_label' => '1,000', 'percent' => 81, 'notice' => '', 'action_label' => 'Use your own email account',
		'action_url' => 'https://smtp2go.example/ref', 'manage_url' => 'https://op.example/profile/server_manager/services',
		'domain' => $site_host, 'domain_state' => 'domain_verified', 'records' => $records)))));
check(JoineryServicesProvider::verifySendingDomain($site_host) === 'active', 'Refresh asks the operator and sees the domain verified');
svc_operator_requests($op);

// ── The banner ──────────────────────────────────────────────────────────────
section('the daily poll writes the banner under the services state');
$task = new ServicesStatusPoll();
$out = $task->run(array());
check($out['status'] === 'success' && strpos($out['message'], '1 service') !== false, 'the poll ran', json_encode($out));
check((string)get_setting_raw('hosted_plan_state') === 'services', 'hosted_plan_state = services');
check((string)get_setting_raw('hosted_plan_until_time') === '2030-01-01 23:59:59', 'the paid-through date is the banner date');
$rows = json_decode((string)get_setting_raw('hosted_plan_allowances'), true);
check(is_array($rows) && count($rows) === 1 && $rows[0]['label'] === 'Email sent this month' && $rows[0]['percent'] === 81
	&& $rows[0]['action_url'] === 'https://smtp2go.example/ref', 'the allowance row carries the first door');
check((string)get_setting_raw('hosted_plan_manage_url') === 'https://op.example/profile/server_manager/services', 'the manage link is the account\'s page');
check(HostedPlanNotice::applies(), 'HostedPlanNotice renders the services state');
$html = HostedPlanNotice::render();
check(strpos($html, 'getjoinery') !== false && strpos($html, 'Email sent this month') !== false
	&& strpos($html, 'https://smtp2go.example/ref') !== false && strpos($html, 'Your sites on getjoinery') !== false,
	'the banner names the services, the allowance and the door at 81%');
check(strpos($html, 'subscription') === false && strpos($html, 'card') === false, 'no billing sentence');

section('backup storage and no recovery key: the banner says the backups are off');
$put(BackupRecoveryKey::PUBLIC_KEY_SETTING, '');
$put(BackupRecoveryKey::PROOF_SETTING, '');
$put('backup_target_id', '0');
$off = 'Your backups are off until you create your recovery key';
$banner = function (string $shelf_state) {
	ServicesStatusPoll::writeBanner(array('services' => array(
		'mail' => array('service' => 'mail', 'state' => 'active', 'label' => 'Email sent this month', 'paid_until' => '2030-01-01 23:59:59'),
		'shelf' => array('service' => 'shelf', 'state' => $shelf_state, 'label' => 'Backups stored', 'paid_until' => '2030-01-01 23:59:59'))));
	return HostedPlanNotice::render();
};
check(strpos($html, $off) === false, 'a site that only sends email through us is not warned');
$shown = $banner('active');
check(strpos($shown, $off) !== false && strpos($shown, 'href="/admin/admin_backups"') !== false && strpos($shown, 'jy-hosted-plan--urgent') !== false,
	'one that rents backup storage is, urgently, with the page where the key is made', $shown);
check(strpos($banner('suspended'), $off) === false && strpos($banner('unpaid'), $off) === false, 'not while the storage is stopped, or never switched on');
check(!ManagementNodeStatus::backs_up_this_site(), 'and it does not read as a site its management node backs up');
svc_operator_requests($op);
(new ServicesClient())->status();
check((svc_operator_requests($op)[0]['body']['backups'] ?? '') === 'no_key', 'the status call says the key is missing');
$raw_key = random_bytes(XWing::PUBLIC_KEY_BYTES);
$put(BackupRecoveryKey::PUBLIC_KEY_SETTING, base64_encode($raw_key));
check(ServicesClient::backupWord() === 'no_key', 'a key never proven is no key yet');
$put(BackupRecoveryKey::PROOF_SETTING, hash('sha256', $raw_key));
check(strpos($banner('active'), $off) === false && ServicesClient::backupWord() === 'ready', 'a proven key ends both');
$bucket = new BackupTarget(NULL);
foreach (array('bkt_name' => harness_fixture_name('own bucket'), 'bkt_provider' => 'b2', 'bkt_bucket' => 'svc-own', 'bkt_enabled' => true) as $k => $v) { $bucket->set($k, $v); }
$bucket->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $bucket->key);
$put('backup_target_id', (string)$bucket->key);
check(ServicesClient::backupWord() === 'elsewhere', 'backups kept in a bucket of the site\'s own are said to be elsewhere');
$put('backup_target_id', '0');
$put(BackupRecoveryKey::PUBLIC_KEY_SETTING, '');
$put(BackupRecoveryKey::PROOF_SETTING, '');

$_SERVER['REQUEST_METHOD'] = 'GET';
$cleared = ServicesStatusPoll::writeBanner(array('services' => array('mail' => array('state' => 'released'))));
check($cleared === 0 && (string)get_setting_raw('hosted_plan_state') === '' && !HostedPlanNotice::applies(), 'a site with no live service clears the banner');

// ── The switch-over ─────────────────────────────────────────────────────────
section('the switch-over: proving another provider releases getjoinery mail');
require_once(PathHelper::getThemeFilePath('setup_logic.php', 'logic'));
check(_setup_services_release_mail_if_switched() === null, 'while the site still sends through getjoinery nothing is released');
svc_operator_requests($op);
$put('email_service', 'mailgun');
svc_operator_answer($op, 'services_release', array('status' => 'success', 'data' => array(
	'service' => 'mail', 'state' => 'released', 'released' => true, 'domain' => $site_host, 'records' => $records,
	'notice' => 'Outbound mail through getjoinery is closed.',
	'paying' => array('cancel_url' => 'https://op.example/profile/store/subscriptions', 'still_on' => array('shelf')))));
$rel = _setup_services_release_mail_if_switched();
check(is_array($rel) && $rel['error'] === '' && count($rel['records']) === 2 && $rel['domain'] === $site_host,
	'the release happens and lists the records to remove', json_encode($rel));
$reqs = svc_operator_requests($op);
check(count($reqs) === 1 && $reqs[0]['action'] === 'services_release' && ($reqs[0]['body']['service'] ?? '') === 'mail', 'one release call for mail');
check((string)get_setting_raw('smtp_password') === '' && (string)get_setting_raw('smtp_username') === '' && (string)get_setting_raw('smtp_host') === ''
	&& (string)get_setting_raw('email_service') === 'mailgun', 'the dead credential is cleared; the new provider stays');
check(_setup_services_release_mail_if_switched() === null, 'a second proof releases nothing (the state is released)');

section('the subscription goes on: the Email step says so, and where its owner cancels it');
$said = $step(array('setup_services_released' => $rel));
check(strpos($said, 'still renews on its own') !== false && strpos($said, 'href="https://op.example/profile/store/subscriptions"') !== false
	&& strpos($said, 'also pays for this site&#039;s backup storage') + strpos($said, 'also pays for this site\'s backup storage') > 0,
	'after the switch: it still renews, the link to cancel it, and that backup storage ends with it', substr($said, 0, 900));
$said = $step(array('setup_services_released' => array('paying' => null) + $rel));
check(strpos($said, 'email through getjoinery is closed') !== false && strpos($said, 'renews on its own') === false,
	'a site not known to pay by a subscription is told nothing of one');
$said = $step(array('setup_services_left' => array('released' => array('mail', 'shelf'),
	'paying' => array('cancel_url' => 'https://op.example/profile/store/subscriptions', 'still_on' => array()))));
check(strpos($said, 'no longer linked') !== false && strpos($said, 'cancel it on your Joinery account') !== false
	&& strpos($said, 'also pays') === false, 'after a disconnect: the same, with nothing left on');
check(strpos($step(array()), 'cancel it on your Joinery account') === false, 'said once');
check(ServicesClient::stillPayingLine(array('cancel_url' => 'javascript:alert(1)', 'still_on' => array())) === '', 'only an https address is linked');

section('disconnect releases both services, and a service never held is no refusal');
svc_operator_requests($op);
svc_operator_answer($op, 'services_release', array('status' => 'error', 'error' => 'This site holds no mail service to release.'), 400);
check(_setup_services_disconnect()['released'] === array(), 'a plane that holds neither service: nothing released, nothing raised');
$reqs = svc_operator_requests($op);
$asked = array_map(function ($r) { return (string)($r['body']['service'] ?? ''); }, $reqs);
check($asked === array('mail', 'shelf'), 'both services are asked for', json_encode($asked));
svc_operator_answer($op, 'services_release', array('status' => 'success', 'data' => array('service' => 'shelf', 'state' => 'released', 'released' => true,
	'paying' => array('cancel_url' => 'https://op.example/profile/store/subscriptions', 'still_on' => array()))));
$left = _setup_services_disconnect();
check($left['released'] === array('mail', 'shelf'), 'what the plane releases is answered');
check(($left['paying']['cancel_url'] ?? '') === 'https://op.example/profile/store/subscriptions', 'and the subscription that goes on paying');
svc_operator_requests($op);

section('the map is one list');
check(count(HostedMailSettingsMap::MAP) === 9 && HostedMailSettingsMap::MAP['email_service'] === 'service'
	&& HostedMailSettingsMap::MAP['smtp_password'] === 'password' && HostedMailSettingsMap::MAP['smtp_dkim_key_name'] === 'dkim_key_name', 'nine values (the DKIM key name among them), ten settings with smtp_auth');
$script = file_get_contents(PathHelper::getIncludePath('utils/hosted_mail_settings.php'));
check(strpos($script, 'HostedMailSettingsMap::apply') !== false && strpos($script, "'smtp_username' =>") === false,
	'the node-side script writes through the map and carries no second list');

section('a site with no From address is given one, once');
$put('defaultemail', '');
$put('defaultreplyto', '');
$owner = new User(NULL);
$owner->set('usr_email', 'owner-' . substr(md5(uniqid('', true)), 0, 6) . '@example.net');
$owner->set('usr_first_name', 'Owner');
$owner->set('usr_permission', 10);
$owner->save();
harness_defer(function () use ($owner) { $owner->permanent_delete(); });
$given = HostedMailSettingsMap::defaultFrom($site_host);
check($given === array('defaultemail', 'defaultreplyto')
	&& (string)get_setting_raw('defaultemail') === 'hello@' . $site_host, 'blank: hello@ the sending domain', json_encode($given));
check(filter_var((string)get_setting_raw('defaultreplyto'), FILTER_VALIDATE_EMAIL) !== false,
	'replies go to an owner account address', (string)get_setting_raw('defaultreplyto'));
$put('defaultemail', 'chosen@' . $site_host);
$put('defaultreplyto', 'me@example.org');
check(HostedMailSettingsMap::defaultFrom('other.example.com') === array()
	&& (string)get_setting_raw('defaultemail') === 'chosen@' . $site_host
	&& (string)get_setting_raw('defaultreplyto') === 'me@example.org', 'an address the owner chose is never overwritten');
check(strpos($script, 'HostedMailSettingsMap::defaultFrom') !== false, 'the node-side script gives the default after the credential');

$_SESSION = $saved_session;
harness_finish();
