<?php
/** @joinery-test
 * name: setup_topology
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Topology-aware Setup tab verdicts (specs/mailbox_setup_topology_aware.md).
 *
 * Every prescription on the Setup tab derives from the deployment's receive
 * topology (colocated / self-hosted relay / hosted fleet slot). This test
 * drives InboundEmailSetupCheck's verdict derivations offline: DNS goes
 * through the FakeDnsBackend fixture and the topology / fleet state are
 * injected by reflection, so no relay rows are created and no network or
 * fleet API is touched.
 *
 *  - Colocated MX/SPF verdicts (the regression floor — unchanged behavior).
 *  - Fronted MX matrix: exact-match against the relay MX hostname, resolution
 *    to the relay IP, and the fleet/self-hosted split when the operator's A
 *    record is missing (INFO vs REQUIRED FAIL).
 *  - Fronted SPF: a record naming the box FAILS (it publishes the address the
 *    relay hides); the provider mechanism must be covered; never prescribes
 *    the box IP.
 *  - domain.ownership rows from fleet state: proven / pending (with the
 *    copy-ready TXT fix) / API-unreachable UNKNOWN.
 *  - Relay mail-host identity rows (A + PTR) with the operator/tenant split.
 *  - plugin.relay_enable renders INFO while DNS is still moving.
 *  - Provider getSpfMechanism shapes (static includes, local '' cases).
 *  - DKIM plan branching (specs/mailbox_provider_dkim.md): the local signer only
 *    when mail rides local Postfix, provider-driven rows under provider
 *    outbound — and provider DKIM row rendering
 *    (records verified against DNS, not_registered / unreachable verdicts)
 *    via a fake DkimRecordSource provider.
 *
 * Run: php tests/run.php db --filter=setup_topology
 *
 * @version 1.7 - a server and a relay known by an IPv6 address: compared as addresses, prescribed as AAAA and ip6
 * @version 1.6 - a record naming only the relay is a warning only where mail leaves with that name (B616)
 * @version 1.5 - the SPF term of a mail server given as an address in numbers
 * @version 1.4 - the forwarding subdomain's SPF, by who sends the forwards
 * @version 1.3 - records left behind when send protection is switched off, and the service's own signing key
 * @version 1.2 - behind a relay where the app signs, the on-disk key is prescribed beside the provider's
 * @version 1.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/dns_fixtures.php');
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));

const BOX_IP   = '203.0.113.10';
const RELAY_IP = '198.51.100.7';
// The same addresses as the DNS fixtures give them, in another spelling.
const BOX_IP6   = '2001:DB8:0:0::25';
const RELAY_IP6 = '2001:db8:0:9::7';
const RELAY_MX = 't9.mx.operator.example';
const SELF_MX  = 'relay.tenant.example';

/** Build a checker with injected topology/fleet state and a fixed box identity. */
function topo_checker(?array $topology, ?array $fleet_state = null): InboundEmailSetupCheck {
	$checker = new InboundEmailSetupCheck();
	$ref = new ReflectionClass(InboundEmailSetupCheck::class);
	$props = array(
		'publicIp'          => BOX_IP,
		'publicIpIsPrivate' => false,
		'mailHostname'      => 'mail.box.example',
		'topology'          => $topology,
		'fleet_state'       => $fleet_state,
		// Asked of the live database otherwise; a case that needs it true says so.
		'signs_standard_in_app' => false,
	);
	foreach ($props as $name => $value) {
		$p = $ref->getProperty($name);
		$p->setValue($checker, $value);
	}
	return $checker;
}

function topo(string $mode, string $mx = '', string $ip = '', bool $enabled = false): array {
	return array('mode' => $mode, 'relay' => null, 'mx_hostname' => $mx,
		'public_ip' => $ip, 'enabled' => $enabled);
}

function set_private($obj, string $name, $value): void {
	(new ReflectionProperty(get_class($obj), $name))->setValue($obj, $value);
}

function call_private($obj, string $method, ...$args) {
	$m = new ReflectionMethod(get_class($obj), $method);
	return $m->invoke($obj, ...$args);
}

/** Scriptable DkimRecordSource double — the setup check calls it by class name. */
if (!class_exists('FakeDkimRecordProvider', false)) {
	class FakeDkimRecordProvider {
		public static $status = array('status' => 'ok', 'records' => array());
		public static function getDkimStatus(string $domain): array { return self::$status; }
	}
}

// One fixture map serves every section.
DnsResolver::setBackend(new FakeDnsBackend(array(
	// The box's own identity (colocated floor).
	'mail.box.example|' . DNS_A       => array(array('ip' => BOX_IP)),
	'mail.box.example|' . DNS_CNAME   => array(),
	// The relay's identity.
	RELAY_MX . '|' . DNS_A            => array(array('ip' => RELAY_IP)),
	RELAY_MX . '|' . DNS_CNAME        => array(),
	SELF_MX . '|' . DNS_A             => array(),
	// Hosts known by an IPv6 address.
	'mail6.box.example|' . DNS_AAAA   => array(array('ipv6' => '2001:db8::25')),
	'relay6.tenant.example|' . DNS_AAAA => array(array('ipv6' => '2001:db8:0:9:0:0:0:7')),
	'7.100.51.198.in-addr.arpa|' . DNS_PTR => array(array('target' => RELAY_MX . '.')),
	// A stale MX target still resolving to the box.
	'mail.oldhost.example|' . DNS_A   => array(array('ip' => '192.0.2.44')),
	'mail.oldhost.example|' . DNS_CNAME => array(),
	// Provider SPF policies for chain expansion.
	'mailgun.org|' . DNS_TXT          => array(array('txt' => 'v=spf1 ip4:198.51.100.99/32 -all')),
	'umbrella.example|' . DNS_TXT     => array(array('txt' => 'v=spf1 include:mailgun.org -all')),
	'otherprovider.example|' . DNS_TXT => array(array('txt' => 'v=spf1 ip4:192.0.2.55 -all')),
	// Provider DKIM records (specs/mailbox_provider_dkim.md).
	'krs._domainkey.signed.example|' . DNS_TXT   => array(array('txt' => 'k=rsa; p=MIGfPUBLICKEY')),
	'krs._domainkey.wrong.example|' . DNS_TXT    => array(array('txt' => 'k=rsa; p=SOMEOTHERKEY')),
	'krs._domainkey.broken.example|' . DNS_TXT   => false,
	'tok1._domainkey.cname.example|' . DNS_CNAME => array(array('target' => 'tok1.dkim.amazonses.com')),
)));

try {

	// -----------------------------------------------------------------------
	section('colocated floor: MX and SPF verdicts unchanged');

	$c = topo_checker(topo('colocated'));
	$r = call_private($c, 'mxResult', 'example.test', 'mail.box.example', 10, 'mail.box.example');
	check($r['status'] === InboundEmailSetupCheck::PASS, 'colocated MX at the box PASSES', $r['summary']);

	$plan = call_private($c, 'spfPlan', 'example.test');
	check($plan['prescribe'] === 'record', 'colocated SPF plan prescribes a record');
	check(strpos($plan['value'], 'ip4:' . BOX_IP) !== false, 'colocated prescription carries the box IP', $plan['value']);

	$r = call_private($c, 'spfResult', 'example.test', 'v=spf1 ip4:' . BOX_IP . ' -all',
		array('prescribe' => 'record', 'value' => 'v=spf1 ip4:' . BOX_IP . ' -all', 'mechanism' => '', 'label' => ''));
	check($r['status'] === InboundEmailSetupCheck::PASS, 'colocated SPF authorizing the box PASSES', $r['summary']);

	$r = call_private($c, 'spfResult', 'example.test', 'v=spf1 ip4:192.0.2.44 -all',
		array('prescribe' => 'record', 'value' => 'v=spf1 ip4:' . BOX_IP . ' -all', 'mechanism' => '', 'label' => ''));
	check($r['status'] === InboundEmailSetupCheck::FAIL, 'colocated SPF omitting the box FAILS', $r['summary']);

	// -----------------------------------------------------------------------
	section('fronted MX matrix: exact match + relay resolution');

	$self = topo_checker(topo('self_hosted', RELAY_MX, RELAY_IP));
	$fleet = topo_checker(topo('fleet', RELAY_MX, RELAY_IP));

	$r = call_private($self, 'frontedMxResult', 'example.test', 'mail.oldhost.example', 10);
	check($r['status'] === InboundEmailSetupCheck::FAIL, 'wrong MX target FAILS under a relay', $r['summary']);
	check(($r['fix']['dns_record']['value'] ?? '') === RELAY_MX, 'the fix prescribes the relay MX hostname');
	check(($r['fix']['dns_record']['priority'] ?? null) === 10, 'MX priority rides its own field');

	$r = call_private($self, 'frontedMxResult', 'example.test', RELAY_MX, 10);
	check($r['status'] === InboundEmailSetupCheck::PASS, 'relay-targeted MX resolving to the relay PASSES', $r['summary']);

	// Same wrong-target under fleet: the owned-target heuristic must not apply.
	$r = call_private($fleet, 'frontedMxResult', 'example.test', 'mail.oldhost.example', 10);
	check($r['status'] === InboundEmailSetupCheck::FAIL, 'fleet: only the exact slot hostname is the correct target', $r['summary']);

	// Correct target, operator A record missing: tenant cannot act on a fleet
	// slot (INFO); a self-hosted tenant owns the zone (REQUIRED FAIL + A fix).
	$self2 = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP));
	$fleet2 = topo_checker(topo('fleet', SELF_MX, RELAY_IP));
	$r = call_private($fleet2, 'frontedMxResult', 'example.test', SELF_MX, 10);
	check($r['status'] === InboundEmailSetupCheck::INFO, 'fleet: missing operator A record renders INFO', $r['summary']);
	check($r['fix'] === null, 'fleet: no tenant fix for an operator-owned record');
	$r = call_private($self2, 'frontedMxResult', 'example.test', SELF_MX, 10);
	check($r['status'] === InboundEmailSetupCheck::FAIL, 'self-hosted: missing A record is a REQUIRED FAIL', $r['summary']);
	check(($r['fix']['dns_record']['type'] ?? '') === 'A', 'self-hosted fix prescribes the A record');

	// -----------------------------------------------------------------------
	section('fronted SPF: never the box, always the mechanism');

	$mg_plan = array('prescribe' => 'record', 'value' => 'v=spf1 include:mailgun.org -all',
		'mechanism' => 'include:mailgun.org', 'label' => 'Mailgun');

	$r = call_private($self, 'spfResult', 'example.test', 'v=spf1 ip4:' . BOX_IP . ' include:mailgun.org -all', $mg_plan);
	check($r['status'] === InboundEmailSetupCheck::FAIL, 'SPF naming the box FAILS under a relay', $r['summary']);

	$r = call_private($self, 'spfResult', 'example.test', 'v=spf1 include:mailgun.org -all', $mg_plan);
	check($r['status'] === InboundEmailSetupCheck::PASS, 'mechanism-only SPF PASSES under a relay', $r['summary']);

	$r = call_private($self, 'spfResult', 'example.test', 'v=spf1 include:otherprovider.example -all', $mg_plan);
	check($r['status'] === InboundEmailSetupCheck::WARN, 'SPF missing the outbound mechanism WARNS', $r['summary']);
	check(($r['fix']['dns_record']['value'] ?? '') === 'v=spf1 include:mailgun.org -all',
		'the fix is the copy-ready mechanism record');

	// Chain coverage: a needed mechanism found through an intermediate include.
	check(call_private($self, 'spfCoversMechanism', 'v=spf1 include:umbrella.example -all', 'include:mailgun.org') === true,
		'mechanism coverage expands the include chain');
	check(call_private($self, 'spfCoversMechanism', 'v=spf1 a:smtp.custom.example -all', 'a:smtp.custom.example') === true,
		'a: mechanisms match by term');
	check(call_private($self, 'spfCoversMechanism', 'v=spf1 include:otherprovider.example -all', 'include:mailgun.org') === false,
		'uncovered mechanism is not matched');

	// An SMTP host names itself in SPF, except SMTP2GO's, which sends from
	// its own return-path domain whichever way mail is handed to it.
	$smtp_snapshot = harness_settings_snapshot();
	$smtp_set = function ($host) use ($smtp_snapshot) {
		harness_settings_restore(array_merge($smtp_snapshot, array('smtp_host' => $host)));
		return SmtpProvider::getSpfMechanism('example.test');
	};
	check($smtp_set('smtp.custom.example') === 'a:smtp.custom.example', 'an SMTP host is the authorized sender');
	check($smtp_set('mail.smtp2go.com') === '' && $smtp_set('mail-eu.smtp2go.com') === '',
		'a host at SMTP2GO asks nothing of the domain\'s SPF');
	check($smtp_set('203.0.113.9') === 'ip4:203.0.113.9' && $smtp_set('2001:DB8::25') === 'ip6:2001:db8::25'
		&& $smtp_set('[2001:db8::25]') === 'ip6:2001:db8::25', 'an address in numbers is authorized as an address, not as a name');
	check($smtp_set('notsmtp2go.com') === 'a:notsmtp2go.com', 'a host that only ends like SMTP2GO is not SMTP2GO');
	harness_settings_restore($smtp_snapshot);

	// -----------------------------------------------------------------------
	section('ownership proofs from fleet state');

	$claim = array('claim_id' => 5, 'domain' => 'd.example', 'status' => 'verified',
		'txt_host' => '_joinery-fleet-challenge.d.example', 'txt_value' => 'joinery-fleet-verify-abc');
	$ok_state = array('ok' => true, 'error' => '', 'enrolled' => true, 'claims' => array('d.example' => $claim));

	$f = topo_checker(topo('fleet', RELAY_MX, RELAY_IP), $ok_state);
	$r = call_private($f, 'ownershipResult', 'd.example');
	check($r['status'] === InboundEmailSetupCheck::PASS, 'verified proof PASSES', $r['summary']);

	$pending = $ok_state;
	$pending['claims']['d.example']['status'] = 'pending';
	$f = topo_checker(topo('fleet', RELAY_MX, RELAY_IP), $pending);
	$r = call_private($f, 'ownershipResult', 'd.example');
	check($r['status'] === InboundEmailSetupCheck::FAIL, 'pending proof FAILS with guidance', $r['summary']);
	check(strpos($r['summary'], 'Prove you own d.example') === 0, 'row speaks plainly — no claim/verify vocabulary');
	check(($r['fix']['dns_record']['type'] ?? '') === 'TXT'
		&& ($r['fix']['dns_record']['name'] ?? '') === '_joinery-fleet-challenge.d.example'
		&& ($r['fix']['dns_record']['value'] ?? '') === 'joinery-fleet-verify-abc',
		'the fix is the copy-ready TXT challenge');

	$down = array('ok' => false, 'error' => 'Could not reach the fleet service: timeout', 'enrolled' => false, 'claims' => array());
	$f = topo_checker(topo('fleet', RELAY_MX, RELAY_IP), $down);
	$r = call_private($f, 'ownershipResult', 'd.example');
	check($r['status'] === InboundEmailSetupCheck::UNKNOWN, 'fleet API failure renders one UNKNOWN row', $r['summary']);
	check(strpos((string)$r['detail'], 'timeout') !== false, 'the UNKNOWN row names the error');

	$released = array('ok' => true, 'error' => '', 'enrolled' => false, 'claims' => array());
	$f = topo_checker(topo('fleet', RELAY_MX, RELAY_IP), $released);
	$r = call_private($f, 'ownershipResult', 'd.example');
	check($r['status'] === InboundEmailSetupCheck::FAIL, 'a released slot FAILS the ownership row', $r['summary']);

	// -----------------------------------------------------------------------
	section('relay mail-host identity rows (A + PTR)');

	$rows = call_private($self, 'frontedMailHostResults');
	$by_id = array();
	foreach ($rows as $row) { $by_id[$row['id']] = $row; }
	check(($by_id['mailhost.a_record']['status'] ?? '') === InboundEmailSetupCheck::PASS,
		'relay hostname resolving to the relay PASSES', $by_id['mailhost.a_record']['summary'] ?? '');
	check(($by_id['mailhost.ptr']['status'] ?? '') === InboundEmailSetupCheck::PASS,
		'relay PTR naming the relay PASSES', $by_id['mailhost.ptr']['summary'] ?? '');

	$rows = call_private($fleet2, 'frontedMailHostResults'); // fleet, A missing
	$by_id = array();
	foreach ($rows as $row) { $by_id[$row['id']] = $row; }
	check(($by_id['mailhost.a_record']['status'] ?? '') === InboundEmailSetupCheck::INFO,
		'fleet: operator A record missing renders INFO', $by_id['mailhost.a_record']['summary'] ?? '');

	$rows = call_private($self2, 'frontedMailHostResults'); // self-hosted, A missing
	$by_id = array();
	foreach ($rows as $row) { $by_id[$row['id']] = $row; }
	check(($by_id['mailhost.a_record']['status'] ?? '') === InboundEmailSetupCheck::FAIL,
		'self-hosted: missing A record is a REQUIRED FAIL', $by_id['mailhost.a_record']['summary'] ?? '');

	// -----------------------------------------------------------------------
	section('IPv6 addresses are compared as addresses');

	$v6 = topo_checker(topo('colocated'));
	set_private($v6, 'publicIp', BOX_IP6);
	set_private($v6, 'mailHostname', 'mail6.box.example');
	$r = call_private($v6, 'mxResult', 'example.test', 'mail6.box.example', 10, 'mail6.box.example');
	check($r['status'] === InboundEmailSetupCheck::PASS, 'an MX at an IPv6-only server PASSES, however the address is written', $r['summary']);
	$r = call_private($v6, 'mxResult', 'box.example', 'gone.box.example', 10, 'mail6.box.example');
	check($r['status'] === InboundEmailSetupCheck::FAIL && ($r['fix']['dns_record']['type'] ?? '') === 'AAAA'
		&& ($r['fix']['dns_record']['value'] ?? '') === BOX_IP6, 'one with no address is told to publish an AAAA record', json_encode($r));
	$plan6 = call_private($v6, 'spfPlan', 'example.test');
	check(strpos($plan6['value'], 'ip6:' . BOX_IP6) !== false, 'its SPF record names it with ip6', $plan6['value']);
	foreach (array('ip6:2001:db8::25' => InboundEmailSetupCheck::PASS, 'ip6:2001:db8::/64' => InboundEmailSetupCheck::PASS,
		'a:mail6.box.example' => InboundEmailSetupCheck::PASS, 'ip6:2001:db8:1::/64' => InboundEmailSetupCheck::FAIL,
		'ip4:' . BOX_IP => InboundEmailSetupCheck::FAIL) as $term => $expected) {
		$r = call_private($v6, 'spfResult', 'example.test', 'v=spf1 ' . $term . ' -all',
			array('prescribe' => 'record', 'value' => '', 'mechanism' => '', 'label' => ''));
		check($r['status'] === $expected, 'SPF ' . $term . ' reads ' . $expected, $r['summary']);
	}

	$self6 = topo_checker(topo('self_hosted', 'relay6.tenant.example', RELAY_IP6));
	$r = call_private($self6, 'frontedMxResult', 'example.test', 'relay6.tenant.example', 10);
	check($r['status'] === InboundEmailSetupCheck::PASS, 'an MX at a relay known by IPv6 PASSES', $r['summary']);
	$rows = call_private($self6, 'frontedMailHostResults');
	check($rows[0]['status'] === InboundEmailSetupCheck::PASS, 'so does its own address record', $rows[0]['summary']);
	check(call_private($self6, 'spfNamesOnlyTheRelay', 'v=spf1 ip6:2001:db8:0:9::7 -all') === true
		&& call_private($self6, 'spfNamesOnlyTheRelay', 'v=spf1 ip6:2001:db8:0:9::/64 -all') === false,
		'an SPF record for that relay alone is known by its address, and a whole network is not that relay');

	// Behind a relay the server's IPv6 address is as hidden as its IPv4 one.
	$self46 = topo_checker(topo('self_hosted', RELAY_MX, RELAY_IP));
	set_private($self46, 'publicIpv6', BOX_IP6);
	$r = call_private($self46, 'spfResult', 'example.test', 'v=spf1 ip6:2001:db8::25 include:mailgun.org -all', $mg_plan);
	check($r['status'] === InboundEmailSetupCheck::FAIL && strpos($r['summary'], BOX_IP6) !== false,
		'SPF naming this server\'s IPv6 address FAILS under a relay, and the row names that address', $r['summary']);

	// -----------------------------------------------------------------------
	section('cutover completion row');

	// Under the fixture every real domain's MX lookup returns [], so DNS can
	// never read as fully cut over here — the row must be the neutral INFO.
	$f = topo_checker(topo('fleet', RELAY_MX, RELAY_IP, false), $ok_state);
	$r = call_private($f, 'relayEnableResult');
	check($r['id'] === 'plugin.relay_enable' && $r['status'] === InboundEmailSetupCheck::INFO,
		'relay-enable row is INFO while DNS is still moving', $r['summary']);

	// -----------------------------------------------------------------------
	section('provider SPF mechanisms');

	require_once(PathHelper::getIncludePath('includes/email_providers/MailgunProvider.php'));
	require_once(PathHelper::getIncludePath('includes/email_providers/SesProvider.php'));
	require_once(PathHelper::getIncludePath('includes/email_providers/PostfixProvider.php'));
	check(MailgunProvider::getSpfMechanism('example.test') === 'include:mailgun.org', 'Mailgun mechanism');
	check(SesProvider::getSpfMechanism('example.test') === 'include:amazonses.com', 'SES mechanism');
	check(PostfixProvider::getSpfMechanism('example.test') === '', 'local sendmail has no mechanism');

	// -----------------------------------------------------------------------
	section('dkim plan: signing path by topology and outbound mode');

	harness_set_setting_mem('email_service', 'mailgun');

	$c = topo_checker(topo('colocated'));
	$plan = call_private($c, 'dkimPlan');
	check($plan['local'] === true, 'colocated: this server signs what the box submits');
	check($plan['provider'] === true && $plan['class'] === 'MailgunProvider',
		'colocated + API provider: provider records verified too');

	$c = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP, true));
	set_private($c, 'signs_standard_in_app', false);
	$plan = call_private($c, 'dkimPlan');
	check($plan['local'] === false, 'fronted, the app not signing: no local signing key is prescribed');
	check($plan['provider'] === true && $plan['class'] === 'MailgunProvider',
		'fronted provider outbound: the provider is the signer');
	check(!array_key_exists('smarthost', $plan), 'fronted: the relay sends nothing, so there is no smarthost gap to state');

	// Behind a relay the app signs ordinary mail with the on-disk key too
	// (MailboxDkimSigner::standardFilesystemSigner), so its record is prescribed
	// beside the provider's, or that signature names a record nobody published.
	$c = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP, true));
	set_private($c, 'signs_standard_in_app', true);
	if (call_private($c, 'hasMailServer')) {
		$plan = call_private($c, 'dkimPlan');
		check($plan['local'] === true && $plan['provider'] === true && $plan['class'] === 'MailgunProvider',
			'fronted, the app signing with the on-disk key: that key and the provider\'s records both');
		check($c->signsWithLocalKey(), 'so a domain with no key here has nothing of its own signing it');
	} else {
		harness_skip('this box has no mail server, so nothing here signs with an on-disk key');
	}

	harness_set_setting_mem('email_service', 'smtp');
	$c = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP, true));
	$plan = call_private($c, 'dkimPlan');
	check($plan['provider'] === true && $plan['class'] === null,
		'provider without the capability: generic guidance (class null), still never the local signer');
	$c = topo_checker(topo('colocated'));
	$plan = call_private($c, 'dkimPlan');
	check($plan['local'] === true && $plan['provider'] === false,
		'colocated + local-submission provider: local signer row only');

	harness_set_setting_mem('email_service', 'mailgun');

	// -----------------------------------------------------------------------
	section('provider DKIM rows: verified against DNS, one row per record');

	$cls = 'FakeDkimRecordProvider';
	$c = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP, true));

	FakeDkimRecordProvider::$status = array('status' => 'ok', 'records' => array(
		array('type' => 'TXT', 'name' => 'krs._domainkey.signed.example', 'value' => 'k=rsa; p=MIGfPUBLICKEY'),
	));
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'signed.example', 'domain.dkim');
	check(count($rows) === 1 && $rows[0]['status'] === 'pass', 'published matching TXT record passes');

	FakeDkimRecordProvider::$status = array('status' => 'ok', 'records' => array(
		array('type' => 'TXT', 'name' => 'krs._domainkey.unsigned.example', 'value' => 'k=rsa; p=MIGfPUBLICKEY'),
	));
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'unsigned.example', 'domain.dkim');
	check($rows[0]['status'] === 'warn', 'missing record warns');
	check(($rows[0]['fix']['dns_record']['name'] ?? '') === 'krs._domainkey.unsigned.example'
		&& ($rows[0]['fix']['dns_record']['type'] ?? '') === 'TXT', 'fix carries the copy-ready record');

	FakeDkimRecordProvider::$status = array('status' => 'ok', 'records' => array(
		array('type' => 'TXT', 'name' => 'krs._domainkey.wrong.example', 'value' => 'k=rsa; p=MIGfPUBLICKEY'),
	));
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'wrong.example', 'domain.dkim');
	check($rows[0]['status'] === 'warn', 'mismatched published key warns (compared by p= body)');

	FakeDkimRecordProvider::$status = array('status' => 'ok', 'records' => array(
		array('type' => 'CNAME', 'name' => 'tok1._domainkey.cname.example', 'value' => 'tok1.dkim.amazonses.com'),
		array('type' => 'CNAME', 'name' => 'tok2._domainkey.cname.example', 'value' => 'tok2.dkim.amazonses.com'),
	));
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'cname.example', 'domain.dkim');
	check(count($rows) === 2, 'one row per required record');
	check($rows[0]['id'] === 'domain.dkim' && $rows[1]['id'] === 'domain.dkim.1', 'row ids stay unique');
	check($rows[0]['status'] === 'pass', 'published CNAME matches by target');
	check($rows[1]['status'] === 'warn'
		&& ($rows[1]['fix']['dns_record']['type'] ?? '') === 'CNAME', 'unpublished CNAME warns with its record');

	FakeDkimRecordProvider::$status = array('status' => 'ok', 'records' => array(
		array('type' => 'TXT', 'name' => 'krs._domainkey.broken.example', 'value' => 'k=rsa; p=MIGfPUBLICKEY'),
	));
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'broken.example', 'domain.dkim');
	check($rows[0]['status'] === 'unknown', 'a failed DNS lookup renders unknown, never a fabricated verdict');

	FakeDkimRecordProvider::$status = array('status' => 'not_registered', 'records' => array());
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'absent.example', 'domain.dkim');
	check($rows[0]['status'] === 'warn' && strpos($rows[0]['summary'], 'not registered') !== false,
		'unregistered domain warns toward the provider dashboard');
	check(strpos($rows[0]['summary'], 'DMARC alignment') !== false, 'the alignment consequence is stated');

	FakeDkimRecordProvider::$status = array('status' => 'unreachable', 'records' => array());
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'offline.example', 'domain.dkim');
	check($rows[0]['status'] === 'unknown', 'an unreachable provider API renders unknown');

	FakeDkimRecordProvider::$status = array('status' => 'ok', 'records' => array());
	$rows = call_private($c, 'providerDkimRows', $cls, 'FakeMail', 'byodkim.example', 'domain.dkim');
	check($rows[0]['status'] === 'pass', 'registered with nothing left to publish passes');

	$rows = call_private($c, 'providerDkimRows', null, 'SomeMail', 'generic.example', 'domain.dkim');
	check($rows[0]['status'] === 'warn' && strpos($rows[0]['summary'], 'SomeMail') !== false,
		'capability-less provider gets a generic row naming it — never a local signing key prescription');

	// -----------------------------------------------------------------------
	section('Forwarding subdomain SPF: whatever sends the forwards, never the relay');

	$fwd_model = new InboundEmailDomain(NULL);
	$fwd_model->set('ied_domain', 'prot.example');
	$fwd_model->set('ied_forwarding_subdomain', 'fwd.prot.example');
	$fwd_model->set('ied_send_lock_requested', true);
	$fwd_model->set('ied_security_level', 'private');
	$providers = array(
		'mailgun' => array('mode' => 'provider', 'label' => 'Mailgun', 'provider_class' => 'MailgunProvider'),
		'mailgun, then smtp' => array('mode' => 'provider', 'label' => 'Mailgun', 'provider_class' => 'MailgunProvider',
			'smtp_fallback' => true),
		'smtp'    => array('mode' => 'provider', 'label' => 'SMTP', 'provider_class' => 'SmtpProvider'),
		'own'     => array('mode' => 'smtp', 'label' => 'SMTP relay', 'provider_class' => ''),
	);
	/** The row and the planned record, with $spf published at the subdomain ('' none). */
	$fwd = function (string $provider, string $spf, string $mode = 'self_hosted') use ($fwd_model, $providers) {
		DnsResolver::setBackend(new FakeDnsBackend(array(
			'fwd.prot.example|' . DNS_TXT => $spf === '' ? array() : array(array('txt' => $spf)),
			'mailgun.org|' . DNS_TXT => array(array('txt' => 'v=spf1 ip4:198.51.100.99/32 -all')),
		)));
		$topology = $mode === 'colocated' ? topo('colocated') : topo($mode, SELF_MX, RELAY_IP, true);
		$c = topo_checker($topology);
		set_private($c, 'relay_info', $providers[$provider]);
		$plan = new DnsRecordPlan('prot.example', 'mailbox');
		call_private($c, 'signingStageRecords', $plan, 'prot.example', $fwd_model, $mode !== 'colocated', $topology, SELF_MX);
		$planned = '';
		foreach ($plan->getRecords() as $record) {
			if ($record->type === 'TXT' && $record->name === 'fwd.prot.example') { $planned = $record->value; }
		}
		return call_private($c, 'forwardingSubdomainSpfResult', $fwd_model) + array('planned' => $planned);
	};
	$old = 'v=spf1 ip4:' . RELAY_IP . ' -all';
	$blocks_key_removal = function (array $row): bool {   // setup_fix_actions.php, destroy_local_key
		return $row['severity'] === InboundEmailSetupCheck::REQUIRED && $row['status'] !== InboundEmailSetupCheck::PASS;
	};

	$r = $fwd('mailgun', '');
	check($r['status'] === InboundEmailSetupCheck::PASS && $r['planned'] === '' && !$blocks_key_removal($r),
		'Mailgun behind a relay sends with its own return address: nothing is asked for or planned', $r['summary']);
	$r = $fwd('mailgun', $old);
	check($r['status'] === InboundEmailSetupCheck::PASS && $r['planned'] === '',
		'a record naming only the relay touches no mail there: no warning', $r['summary']);
	$r = $fwd('mailgun, then smtp', $old);
	check($r['status'] === InboundEmailSetupCheck::WARN && !$blocks_key_removal($r) && strpos($r['fix']['text'], 'Remove') === 0,
		'with a retry over SMTP set up, that retry is refused: the record is one to remove', $r['summary']);
	$r = $fwd('own', $old);
	check($r['status'] === InboundEmailSetupCheck::WARN && strpos($r['fix']['text'], 'Remove') === 0,
		'a service whose addresses are not known sends with our name: the record is one to remove', $r['summary']);

	$smtp_before = harness_settings_snapshot();
	harness_set_setting_mem('smtp_host', 'smtp.custom.example');
	$want = 'v=spf1 a:smtp.custom.example -all';
	$r = $fwd('smtp', $old);
	check($r['status'] === InboundEmailSetupCheck::FAIL && $r['planned'] === $want
			&& ($r['fix']['dns_record']['value'] ?? '') === $want,
		'an SMTP service sends with our envelope: the relay\'s address fails, and the service is prescribed', $r['summary']);
	$r = $fwd('smtp', $want);
	check($r['status'] === InboundEmailSetupCheck::PASS && $r['planned'] === $want, 'a record naming the service passes', $r['summary']);
	$r = $fwd('smtp', '');
	check($r['status'] === InboundEmailSetupCheck::FAIL && $r['planned'] === $want, 'no record: the service is prescribed', $r['summary']);
	$r = $fwd('smtp', 'v=spf1 include:mailgun.org -all');
	check($r['status'] === InboundEmailSetupCheck::WARN && !$blocks_key_removal($r) && $r['fix'] === null && $r['planned'] === ''
			&& strpos($r['summary'], 'smtp.custom.example') !== false,
		'another record may be the one the service gave: said, blocking nothing, and never planned over', $r['summary']);
	harness_settings_restore($smtp_before);

	$r = $fwd('own', '');
	check($r['status'] === InboundEmailSetupCheck::INFO && $r['planned'] === '' && !$blocks_key_removal($r),
		'a mail service we cannot name: a note, and no guess', $r['summary']);
	$r = $fwd('own', $old);
	check($r['status'] === InboundEmailSetupCheck::WARN, 'there too the relay\'s record is one to remove', $r['summary']);

	if (call_private(topo_checker(topo('colocated')), 'boxIsMailServer')) {
		$box = 'v=spf1 ip4:' . BOX_IP . ' include:mailgun.org -all';
		$r = $fwd('mailgun', $box, 'colocated');
		check($r['status'] === InboundEmailSetupCheck::PASS && $r['planned'] === $box,
			'where the box is the mail server: its address and the provider\'s terms', $r['summary'] . ' / ' . $r['planned']);
		$r = $fwd('mailgun', $old, 'colocated');
		check($r['status'] === InboundEmailSetupCheck::FAIL, 'and another address fails', $r['summary']);
	} else {
		harness_skip('this box has no mail server of its own');
	}

	// -----------------------------------------------------------------------
	section('Send protection switched off: the row says when leftover records reject the domain\'s own mail');

	$left = 'left-' . bin2hex(random_bytes(4)) . '.example';
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', $left);
	$domain->prepare();
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_security_level', 'private');   // a sending lock counts only on a domain that seals
	$domain->save();
	harness_defer(function () use ($domain) { $domain->permanent_delete(); });

	/**
	 * The domain's whole check, as the Setup tab runs it. $published is what
	 * krs._domainkey answers (null nothing, false a failed lookup).
	 */
	$whole = function (array $case) use ($domain, $left) {
		$case += array('sealed' => true, 'asked' => false, 'strict' => true, 'published' => null, 'service' => 'mailgun',
			'extra' => array(), 'other' => array());
		$domain->set('ied_dkim_sealed_key', $case['sealed'] ? 'harness-sealed-key' : null);
		$domain->set('ied_dkim_selector', $case['sealed'] ? 'sealed1' : null);
		$domain->set('ied_send_lock_requested', $case['asked']);
		$domain->save();
		$answers = $case['other'] + array(
			$left . '|' . DNS_TXT => array(array('txt' => $case['strict'] ? 'v=spf1 -all' : 'v=spf1 include:mailgun.org ~all')),
			'_dmarc.' . $left . '|' . DNS_TXT => array(array('txt' => 'v=DMARC1; p=reject; adkim=s; aspf=s')),
		);
		if ($case['published'] !== null) {
			$answers['krs._domainkey.' . $left . '|' . DNS_TXT] = $case['published'] === false
				? false : array(array('txt' => $case['published']));
		}
		DnsResolver::setBackend(new FakeDnsBackend($answers));
		harness_set_setting_mem('email_service', $case['service']);
		$c = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP, true));
		set_private($c, 'dkim_statuses', array('MailgunProvider|' . $left => array('status' => 'ok', 'records' => array_merge(
			array(array('type' => 'TXT', 'name' => 'krs._domainkey.' . $left, 'value' => 'k=rsa; p=MIGfPUBLICKEY')), $case['extra']))));
		foreach (call_private($c, 'checkDomain', $left, true) as $row) {
			if ($row['id'] === 'domain.send_protection') { return $row; }
		}
		return null;
	};
	$rejecting = function (?array $row): bool {
		return $row !== null && $row['status'] === 'fail' && strpos($row['summary'], 'rejecting your own mail') !== false;
	};
	$say = function (?array $row): string { return $row === null ? 'no row' : $row['status'] . ': ' . $row['summary']; };

	$row = $whole(array());
	check($rejecting($row), 'a kept sealed key, strict records and no ordinary key published: the row fails', $say($row));
	check(strpos((string)($row['fix']['link']['url'] ?? ''), 'domain_id=' . (int)$domain->key . '&dns_show=1') !== false
		&& strpos((string)$row['fix']['text'], 'Publish the ordinary records') === 0,
		'  and it leads to the DNS difference, not back to turning protection on', json_encode($row['fix'] ?? null));
	$row = $whole(array('published' => 'k=rsa; p='));
	check($rejecting($row), 'an ordinary key that was revoked counts as none', $say($row));
	$row = $whole(array('published' => 'k=rsa; p=MIGfPUBLICKEY'));
	check($row === null, 'the ordinary key is published: its mail passes, so nothing is said', $say($row));
	$row = $whole(array('published' => false));
	check($row === null, 'the lookup failed: not a reason to alarm', $say($row));
	$row = $whole(array('sealed' => false));
	check($row === null, 'strict records on a domain that never held a sealed key: nothing is said', $say($row));
	$row = $whole(array('strict' => false));
	check($row === null, 'ordinary records and a kept sealed key: nothing is said', $say($row));

	$return_path = array('extra' => array(array('type' => 'CNAME', 'name' => 'em.' . $left, 'value' => 'return.mail.example',
		'purpose' => 'return path')), 'other' => array('em.' . $left . '|' . DNS_CNAME => array(array('target' => 'return.mail.example'))));
	$row = $whole($return_path);
	check($rejecting($row), 'the service\'s return-path record is not a signature', $say($row));

	$row = $whole(array('asked' => true, 'published' => 'k=rsa; p=MIGfPUBLICKEY'));
	check($row !== null && !$rejecting($row) && strpos($row['summary'], 'is not finished') !== false,
		'a lock asked for while the ordinary key signs is not finished, and nothing is rejected', $say($row));
	$row = $whole(array('asked' => true));
	check($rejecting($row) && ($row['fix']['link']['label'] ?? '') === 'Finish send protection',
		'a lock asked for with nothing signing rejects its own mail, and finishing is one way out', $say($row));

	$row = $whole(array('service' => 'smtp'));
	check($rejecting($row), 'a service that cannot report its records, and no signing key found: the row fails', $say($row));
	$row = $whole(array('service' => 'smtp', 'other' => array('k1._domainkey.' . $left . '|' . DNS_TXT
		=> array(array('txt' => 'k=rsa; p=MIGfPUBLICKEY')))));
	check($row === null, 'the same service with a live key at a known name: nothing is said', $say($row));

	section('A service\'s live signing key is found at the name the service gives');
	DnsResolver::setBackend(new FakeDnsBackend(array('krs._domainkey.' . $left . '|' . DNS_TXT
		=> array(array('txt' => 'k=rsa; p=MIGfPUBLICKEY')))));
	harness_set_setting_mem('email_service', 'mailgun');
	foreach (array('ok' => 'krs', 'not_registered' => null, 'unreachable' => null) as $status => $want) {
		$c = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP, true));
		set_private($c, 'dkim_statuses', array('MailgunProvider|' . $left => array('status' => $status, 'records' => $status === 'ok'
			? array(array('type' => 'TXT', 'name' => 'krs._domainkey.' . $left, 'value' => 'k=rsa; p=MIGfPUBLICKEY')) : array())));
		$signer = call_private($c, 'foreignDkimSigner', $left, $domain);
		check(($signer['selector'] ?? null) === $want, 'the service answers ' . $status . ': ' . ($want ?? 'no key named'),
			json_encode($signer));
	}

	// The service may hold another domain, or a sending subdomain of this one.
	// Those keys belong there: neither the row nor the plan may ask for them.
	$domain->set('ied_is_protected_identity', true);
	$domain->set('ied_dkim_sealed_key', 'harness-sealed-key');
	$domain->set('ied_dkim_selector', 'sealed1');
	$domain->save();
	foreach (array('other-shop.example' => false, 'mail.' . $left => false, $left => true) as $holds => $flagged) {
		$key_name = 's77._domainkey.' . $holds;
		DnsResolver::setBackend(new FakeDnsBackend(array(
			$left . '|' . DNS_TXT => array(array('txt' => 'v=spf1 -all')),
			$key_name . '|' . DNS_CNAME => array(array('target' => 'dkim.service.example')))));
		$c = topo_checker(topo('self_hosted', SELF_MX, RELAY_IP, true));
		set_private($c, 'dkim_statuses', array('MailgunProvider|' . $left => array('status' => 'ok',
			'records' => array(array('type' => 'CNAME', 'name' => $key_name, 'value' => 'dkim.service.example')))));
		$provider_row = null;
		foreach (call_private($c, 'checkDomain', $left, true) as $r) {
			if ($r['id'] === 'domain.provider') { $provider_row = $r; }
		}
		$removes = array();
		foreach ($c->dnsPlan($left)->getRecords() as $rec) {
			if ($rec->absent) { $removes[] = $rec->name; }
		}
		$who = $holds === $left ? 'this domain' : ($holds === 'mail.' . $left ? 'its sending subdomain' : 'another domain');
		check($provider_row !== null && ($provider_row['status'] === 'fail') === $flagged,
			'the service holds ' . $who . ': the row ' . ($flagged ? 'fails' : 'passes'), $say($provider_row));
		check(in_array($key_name, $removes, true) === $flagged,
			'  and the plan ' . ($flagged ? 'offers to remove its key' : 'leaves its key alone'), json_encode($removes));
	}

} catch (\Throwable $e) {
	check(false, 'uncaught ' . get_class($e), $e->getMessage());
} finally {
	DnsResolver::clearBackend();
}

harness_finish();
