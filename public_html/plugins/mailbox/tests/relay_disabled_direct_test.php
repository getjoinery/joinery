<?php
/** @joinery-test
 * name: relay_disabled_direct
 * tier: test-db
 * env: dev-only
 * needs: []
 */
/**
 * What the setup checks say once a relay is disabled to receive directly.
 *
 * Disable relay stores receive mode 'direct' beside the flag, and tells the
 * owner to point the domains' MX records here because "the checks show what to
 * change". So from then on the checks and the DNS plan name this server; while
 * every domain's mail still goes to the relay, one row says it waits there; and
 * once the mail comes here nothing goes on failing. Enabling the relay turns
 * all of it round again. A relay that is not switched on yet, and a site with
 * no mail server of its own, keep the relay's guidance.
 *
 * And once that relay is deleted: the mail server check goes on saying the mail
 * goes to it for as long as the domains' MX records do, and stops when they, or
 * the relay's own name, point at this server. A lookup that does not answer
 * changes nothing, whichever way the mail goes.
 *
 * Real rows and the real Enable / Disable action, on the test database. DNS is
 * a fixture map.
 *
 * Run: php tests/run.php test-db --filter=relay_disabled_direct
 *
 * @version 1.4 - a server with an IPv6 address alone, and one whose address is not known
 * @version 1.3 - the relay's old name pointed at this server's IPv6 address
 * @version 1.2 - local mail that came back after an uninstall: the checks name the buttons the Relay section shows
 * @version 1.1 - a deleted relay, a lookup that does not answer, and port 25 closed with no relay
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/../../../tests/lib/dns_fixtures.php');
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_admin.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));

const RDD_BOX_IP   = '203.0.113.10';
const RDD_BOX_MX   = 'mail.harnesstest-box.example';
const RDD_RELAY_IP = '198.51.100.7';
const RDD_RELAY_MX = 'relay.harnesstest-box.example';

foreach (new MultiMailboxRelay(array('deleted' => false)) as $r) {
	harness_skip('the test database already holds a relay row', 'the topology would be that relay\'s');
	harness_finish();
}
foreach (new MultiInboundEmailDomain(array('deleted' => false, 'enabled' => true)) as $d) {
	harness_skip('the test database already holds an enabled mail domain', 'the cutover verdict counts every one');
	harness_finish();
}

// What the action writes is put back as it was, on the test database.
foreach (array('mailbox_receive_mode', 'mailbox_relay_cutover_complete') as $name) {
	$before = get_setting_raw($name);
	harness_defer(function () use ($name, $before) {
		if ($before === null) {
			DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM stg_settings WHERE stg_name = ?')->execute(array($name));
		} else {
			set_setting_raw($name, $before);
		}
		Globalvars::get_instance()->forget_setting($name);
	});
}
harness_set_setting_mem('deployment_environment', 'baremetal');
harness_set_setting_mem('mailbox_provider', 'postfix');
harness_set_setting_mem('email_service', 'smtp');
harness_set_setting_mem('smtp_host', 'smtp.example.net');
harness_set_setting_mem('mailbox_mail_hostname', RDD_BOX_MX);
harness_set_setting_mem('mailbox_public_ip', RDD_BOX_IP);

$domain = 'harnesstest-rdd-' . substr(md5(uniqid('', true)), 0, 6) . '.example';
$row = new InboundEmailDomain(NULL);
$row->set('ied_domain', $domain);
$row->set('ied_is_enabled', true);
$row->save();
harness_register_model('InboundEmailDomain', $row->key);

/** Point the domain's MX at $target ('' = the lookup does not answer), and the relay's name at $relay_ip (likewise). */
$mx_at = function (string $target, string $relay_ip = RDD_RELAY_IP) use ($domain) {
	DnsResolver::setBackend(new FakeDnsBackend(array(
		$domain . '|' . DNS_MX       => $target === '' ? false : array(array('target' => $target, 'pri' => 10)),
		RDD_BOX_MX . '|' . DNS_A     => array(array('ip' => RDD_BOX_IP)),
		RDD_RELAY_MX . '|' . DNS_A   => $relay_ip === '' ? false : (strpos($relay_ip, ':') === false ? array(array('ip' => $relay_ip)) : array()),
		RDD_RELAY_MX . '|' . DNS_AAAA => strpos($relay_ip, ':') === false ? array() : array(array('ipv6' => $relay_ip)),
	)));
};
harness_defer(function () { DnsResolver::clearBackend(); });

$call = function ($obj, string $method, ...$args) {
	return (new ReflectionMethod(get_class($obj), $method))->invoke($obj, ...$args);
};
/** One engine run: the topology, the domain's MX row, the cutover row and the MX the DNS plan writes. */
$look = function () use ($domain, $call): array {
	$c = new InboundEmailSetupCheck();
	$mx = null;
	foreach ($call($c, 'checkDomain', $domain, false) as $r) {
		if ($r['id'] === 'domain.mx') { $mx = $r; }
	}
	$cutover = null;
	foreach ($call($c, 'checkPlugin') as $r) {
		if ($r['id'] === 'plugin.relay_enable') { $cutover = $r; }
	}
	$plan_mx = null;
	foreach ($c->dnsPlan($domain)->toArray()['records'] as $r) {
		if (strtoupper((string)$r['type']) === 'MX' && (string)$r['name'] === $domain) { $plan_mx = (string)$r['value']; }
	}
	(new ReflectionProperty('MailboxSpamPolicy', 'setup_check'))->setValue(null, null);
	return array('mode' => $c->topology()['mode'], 'mx' => $mx, 'cutover' => $cutover,
		'plan_mx' => $plan_mx, 'scanner' => MailboxSpamPolicy::upstreamScanner());
};
/** The mail server check's complaint, '' when it has none about a relay. */
$gone_relay = function (): string {
	try {
		InboundEmailHealth::checkInboundMailServer();
	} catch (ProvisioningCheckFailed $e) {
		return strpos($e->getMessage(), 'a relay this deployment no longer has') !== false ? $e->getMessage() : '';
	}
	return '';
};
$session = SessionControl::get_instance();
$press = function (string $action, MailboxRelay $relay) use ($session): string {
	$_SESSION['mailbox_relay_notice'] = null;
	admin_mailbox_relay_tenant_actions(array('action' => $action, 'mrl_mailbox_relay_id' => $relay->key), $session, '/admin/x');
	return (string)($_SESSION['mailbox_relay_notice']['message'] ?? '');
};

$relay = new MailboxRelay(NULL);
$relay->set('mrl_name', harness_fixture_name('relay disabled direct'));
$relay->set('mrl_tenant_slug', 'main');
$relay->set('mrl_mx_hostname', RDD_RELAY_MX);
$relay->set('mrl_public_ip', RDD_RELAY_IP);
$relay->set('mrl_is_enabled', false);
$relay->save();
harness_register_model('MailboxRelay', $relay->key);

section('a relay not switched on yet keeps the relay\'s guidance');

$mx_at(RDD_RELAY_MX);
Setting::put('mailbox_receive_mode', '');
$seen = $look();
check($seen['mode'] === 'self_hosted', 'no choice stored: the relay is the target', $seen['mode']);
check($seen['plan_mx'] === RDD_RELAY_MX, 'and the DNS plan names it', (string)$seen['plan_mx']);
Setting::put('mailbox_receive_mode', 'relay');
$relay->set('mrl_is_hosted', true);
$relay->save();
check($look()['mode'] === 'fleet', 'nor is a hosted slot on its way in set aside');
$relay->set('mrl_is_hosted', false);
$relay->save();

section('enabled');

$press('enable', $relay);
$seen = $look();
check($seen['mode'] === 'self_hosted' && $seen['mx']['status'] === InboundEmailSetupCheck::PASS,
	'an MX at the relay is right', $seen['mx']['summary']);
check(($seen['cutover']['status'] ?? '') === InboundEmailSetupCheck::PASS, 'and the cutover is done');
check($seen['scanner'] === 'relay', 'the relay scans the mail');

section('disabled to receive directly, the mail still going to the relay');

$notice = $press('disable', $relay);
check(strpos($notice, 'the checks show what to change') !== false, 'the page says the checks show what to change', $notice);
$seen = $look();
check($seen['mode'] === 'colocated', 'the relay is no longer in front', $seen['mode']);
check($seen['mx']['status'] === InboundEmailSetupCheck::FAIL, 'an MX at the relay is wrong', $seen['mx']['status'] . ': ' . $seen['mx']['summary']);
check(($seen['mx']['fix']['dns_record']['value'] ?? '') === RDD_BOX_MX || strpos(json_encode($seen['mx']['fix']), RDD_BOX_MX) !== false,
	'and the row says to point it at this server', json_encode($seen['mx']['fix']));
check($seen['plan_mx'] === RDD_BOX_MX, 'so does the DNS plan the publish box applies', (string)$seen['plan_mx']);
check(($seen['cutover']['status'] ?? '') === InboundEmailSetupCheck::FAIL
	&& strpos($seen['cutover']['fix']['text'] ?? '', 'at this server') !== false,
	'one row says all the mail still goes to the disabled relay, and both ways out', json_encode($seen['cutover']));
check($gone_relay() !== '', 'and the mail server check fails for the same reason');
check($seen['scanner'] === 'none', 'this server\'s own scanner is the one that checks mail', $seen['scanner']);

section('the mail moved here, as the page asked');

$mx_at(RDD_BOX_MX);
$seen = $look();
check($seen['mx']['status'] === InboundEmailSetupCheck::PASS, 'the MX row passes', $seen['mx']['status'] . ': ' . $seen['mx']['summary']);
check($seen['plan_mx'] === RDD_BOX_MX, 'the DNS plan leaves the mail here', (string)$seen['plan_mx']);
check($seen['cutover'] === null, 'nothing more is said about the relay', json_encode($seen['cutover']));
check((string)Globalvars::get_instance()->get_setting('mailbox_relay_cutover_complete', true, true) === '0' && $gone_relay() === '',
	'and the mail server check stops saying the mail goes to a relay', $gone_relay());

section('enabled again');

$press('enable', $relay);
$seen = $look();
check($seen['mode'] === 'self_hosted' && $seen['plan_mx'] === RDD_RELAY_MX, 'the relay\'s guidance is back', $seen['mode'] . ' ' . $seen['plan_mx']);
check($seen['mx']['status'] === InboundEmailSetupCheck::FAIL && strpos($seen['mx']['summary'], 'not the relay') !== false,
	'an MX here is wrong again', $seen['mx']['summary']);
check($seen['scanner'] === 'relay', 'and the relay scans the mail');

section('a lookup that does not answer');

$verdict = function (): string {
	return (string)Globalvars::get_instance()->get_setting('mailbox_relay_cutover_complete', true, true);
};
$mx_at(RDD_RELAY_MX);
$look();
check($verdict() === '1', 'the mail goes to the enabled relay: recorded (precondition)', $verdict());
$mx_at('');
$state = (new InboundEmailSetupCheck())->relayCutoverState();
check(!$state['complete'] && strpos($state['reason'], 'lookup') !== false, 'the page says the lookup failed', json_encode($state));
check($verdict() === '1', 'and the recorded answer stands, so sent mail keeps leaving through the relay', $verdict());

section('the relay deleted, the mail still going to it');

/** What the Relay section says about it. */
$section_says = function (): bool {
	return !empty(admin_mailbox_relay_tenant_vars()['mx_points_at_gone_relay']);
};
$mx_at(RDD_RELAY_MX);
$press('disable', $relay);
$press('delete', $relay);
$relay = new MailboxRelay(intval($relay->key), TRUE);
check((string)$relay->get('mrl_delete_time') !== '' && $look()['mode'] === 'colocated', 'no relay is left (precondition)');
check($gone_relay() !== '' && $section_says(), 'the mail server check and the Relay section say where the mail goes');
$mx_at('');
check($gone_relay() !== '' && $verdict() === '1', 'and go on saying it while the MX lookup does not answer', $verdict());
$mx_at(RDD_RELAY_MX, '');
check($gone_relay() !== '' && $verdict() === '1', 'or the lookup of the relay\'s own name', $verdict());

section('then moved here');

$mx_at(RDD_BOX_MX);
check(!$section_says() && $verdict() === '0', 'the Relay section stops saying it', $verdict());
Setting::put('mailbox_relay_cutover_complete', '1');
check($gone_relay() === '' && $verdict() === '0', 'so does the mail server check', $gone_relay());
Setting::put('mailbox_relay_cutover_complete', '1');
$mx_at(RDD_RELAY_MX, RDD_BOX_IP);
check($gone_relay() === '' && $verdict() === '0', 'the relay\'s old name pointed here is mail that comes here too', $gone_relay());
Setting::put('mailbox_relay_cutover_complete', '1');
harness_set_setting_mem('mailbox_public_ip', '2001:db8:0:0::25');
$mx_at(RDD_RELAY_MX, '2001:db8::25');
check($gone_relay() === '' && $verdict() === '0', 'so is one pointed at its IPv6 address, however that is written', $gone_relay());
harness_set_setting_mem('mailbox_public_ip', RDD_BOX_IP);
/** A checker on a server that knows these addresses of itself and no others. */
$knows = function (string $ip, string $ipv6): InboundEmailSetupCheck {
	$c = new InboundEmailSetupCheck();
	foreach (array('publicIp' => $ip, 'publicIpv6' => $ipv6) as $name => $value) {
		(new ReflectionProperty('InboundEmailSetupCheck', $name))->setValue($c, $value);
	}
	return $c;
};
$state = $knows('', '2001:db8:0:0::25')->relayCutoverState();
check(!$state['complete'] && strpos($state['reason'], 'points at this server') !== false,
	'a server with an IPv6 address alone is asked the same', json_encode($state));
Setting::put('mailbox_relay_cutover_complete', '0');
$state = $knows('', '')->relayCutoverState();
check(!$state['complete'] && $verdict() === '0', 'and one whose address is not known records nothing', json_encode($state));

section('port 25 closed after the local listener was uninstalled');

$port25 = function () use ($call): array {
	return $call(new InboundEmailSetupCheck(), 'port25Result', true, false);
};
$row25 = $port25();
check($row25['status'] === InboundEmailSetupCheck::FAIL && $row25['severity'] === InboundEmailSetupCheck::REQUIRED
	&& strpos($row25['summary'], 'no relay is enabled') !== false && strpos($row25['fix']['text'], 'Reinstall local mail') !== false,
	'with no relay it says no mail can arrive, and both ways out', json_encode($row25));
$relay->undelete();
$row25 = $port25();
check($row25['status'] === InboundEmailSetupCheck::FAIL, 'a disabled relay is no way in either', json_encode($row25));
$press('enable', $relay);
$row25 = $port25();
check($row25['status'] === InboundEmailSetupCheck::PASS && strpos($row25['summary'], 'the relay is the only mail door') !== false,
	'an enabled one is the way in', json_encode($row25));

section('local mail that came back after an uninstall');

require_once(PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
class RddStubPage {
	public function begin_box(array $o): void {}
	public function end_box(): void {}
}
/** The listener buttons a text names, or a box draws. */
$named = function (string $text): array {
	return array_values(array_filter(array('Uninstall local mail', 'Reinstall local mail'),
		function ($label) use ($text) { return strpos($text, $label) !== false; }));
};
$drawn = function (bool $listening = true): array {
	ob_start();
	mailbox_listener_box_render(new RddStubPage(), array('setting' => 'decommissioned', 'listening' => $listening, 'postfix_running' => true,
		'helper_installed' => true, 'relay_enabled' => MailboxRelay::active() !== null, 'guardrail_failures' => array()));
	preg_match_all('#<button[^>]*>([^<]*)</button>#', (string)ob_get_clean(), $m);
	return $m[1];
};
/** The advice of both rows for it, as the owner reads it. */
$advice = function () use ($call): array {
	$row = $call(new InboundEmailSetupCheck(), 'port25Result', true, true);
	return array($row['status'], $row['detail'] . ' ' . ($row['fix']['text'] ?? ''));
};
foreach (array('enable' => array('Uninstall local mail', 'Reinstall local mail'), 'disable' => array('Reinstall local mail')) as $state => $want) {
	$press($state, $relay);
	list($status, $text) = $advice();
	$box = $drawn();
	sort($want);
	sort($box);
	$says = $named($text);
	sort($says);
	check($status === InboundEmailSetupCheck::FAIL && $says === $want && $box === $want,
		'relay ' . $state . 'd: the port 25 row names the buttons the box has, all and only those',
		json_encode(array('row' => $text, 'box' => $box)));
	$box = $drawn(false);
	sort($box);
	check($box === $want, 'and they are there for the Postfix row too, when Postfix runs but port 25 is silent', json_encode($box));
}
$setup_src = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
check(substr_count($setup_src, '$this->listenerBackFix())') === 2, 'the Postfix row gives the same advice');

$press('enable', $relay);
harness_set_setting_mem('mailbox_local_listener', 'decommissioned');
$sock = @stream_socket_client('tcp://127.0.0.1:25', $en, $es, 2);
if ($sock) {
	fclose($sock);
	$said = '';
	try {
		InboundEmailHealth::checkInboundMailServer();
	} catch (ProvisioningCheckFailed $e) {
		$said = $e->getMessage();
	}
	$says = $named($said);
	$box = $drawn();
	sort($says);
	sort($box);
	check($said !== '' && $says === $box, 'so does the mail server check', $said);
} else {
	harness_skip('the mail server check\'s advice', 'nothing answers on port 25 here');
}
harness_set_setting_mem('mailbox_local_listener', 'active');

section('a site with no mail server of its own');

harness_set_setting_mem('deployment_environment', 'docker');
$press('disable', $relay);
Setting::put('mailbox_receive_mode', 'direct');   // as an older release could leave it
check($look()['mode'] === 'self_hosted', 'stays behind its relay: nothing else can take its mail in', $look()['mode']);

harness_finish();
