<?php
/** @joinery-test
 * name: relay_auth_trust
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * Tests for InboundEmailRouter::authFromRelayMeta() — which Authentication-Results
 * stamps a pulled relay message is allowed to be trusted for.
 *
 * The trusted name is the RELAY's mail hostname, not this deployment's. The relay
 * runs the verifying milter (rspamd) and stamps under its own name, and that
 * same rspamd strips every Authentication-Results line a message arrives with
 * (rspamd_stateless.sh), so it is the one authserv-id on a pulled message that a sender
 * cannot have written. Matching against the deployment's own mail hostname
 * instead silently records every relayed message as 'unverified' whenever the
 * relay is not colocated — which is every fronted topology.
 *
 * Covers:
 *   - a relay-stamped line under the relay's hostname is trusted (source='relay')
 *   - the same meta judged against the deployment's hostname is NOT trusted
 *     (the regression this suite exists for)
 *   - first-wins: a forged line lower in the block cannot beat the milter's
 *     (specs/mailbox_relay_fix_pack.md § Fix 2, now under the relay's name)
 *   - a line under any other authserv-id is ignored
 *   - an unasserted method reads 'none'; no list and no name read 'unverified'
 *   - the legacy single-string meta shape still parses
 *
 *   - a DMARC pass counts only for the address the message shows
 *
 * Run: php plugins/mailbox/tests/relay_auth_trust_test.php
 *
 * @version 1.2 - a DMARC pass for another address than the one shown is none
 * @version 1.1 - the DMARC policy rides with its verdict on the relay path
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/AuthenticationResults.php'));

const RELAY_HOST = 'relay1.getjoinery.com';
const DEPLOY_HOST = 'mail.jeremytunnell.com';

try {
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
	$router = new InboundEmailRouter();
} catch (\Throwable $e) {
	harness_skip('router not loadable in this bootstrap', $e->getMessage());
	harness_finish();
	return;
}

/** @return array{dkim:string,spf:string,dmarc:string,source:string} */
function relay_auth($router, array $ar_lines, ?string $authserv_id) {
	return $router->authFromRelayMeta(array('authentication_results' => $ar_lines), $authserv_id);
}

section('the relay is the trusted stamper');

$stamped = array(RELAY_HOST . '; spf=pass; dkim=pass; dmarc=pass');

$trusted = relay_auth($router, $stamped, RELAY_HOST);
check($trusted['source'] === 'relay', 'relay-stamped line is trusted',
	'source=' . $trusted['source']);
check($trusted['spf'] === 'pass' && $trusted['dkim'] === 'pass' && $trusted['dmarc'] === 'pass',
	'all three verdicts read off the relay stamp',
	'spf=' . $trusted['spf'] . ' dkim=' . $trusted['dkim'] . ' dmarc=' . $trusted['dmarc']);

// The regression guard. Judging the relay's stamp against this deployment's own
// mail hostname matches nothing, and every pulled message lands 'unverified'.
$wrong_name = relay_auth($router, $stamped, DEPLOY_HOST);
check($wrong_name['source'] === 'none', 'relay stamp judged against the deployment hostname is refused',
	'source=' . $wrong_name['source']);
check($wrong_name['dmarc'] === 'unverified', 'refused stamp records unverified, never a verdict',
	'dmarc=' . $wrong_name['dmarc']);

section('forged lines cannot win');

// Milters PREPEND, so the trustworthy stamp is the earliest line. A sender who
// embeds their own line bearing the relay's name sits below it.
$forged_below = array(
	RELAY_HOST . '; spf=fail; dkim=fail; dmarc=fail',   // milter, top
	RELAY_HOST . '; spf=pass; dkim=pass; dmarc=pass',   // forged, lower
);
$first_wins = relay_auth($router, $forged_below, RELAY_HOST);
check($first_wins['dmarc'] === 'fail', 'first matching line wins over a lower forged one',
	'dmarc=' . $first_wins['dmarc']);

$other_name = relay_auth($router, array('mx.attacker.example; spf=pass; dkim=pass; dmarc=pass'), RELAY_HOST);
check($other_name['source'] === 'none', 'a line under another authserv-id is ignored',
	'source=' . $other_name['source']);

section('partial and empty stamps');

$spf_only = relay_auth($router, array(RELAY_HOST . '; spf=pass'), RELAY_HOST);
check($spf_only['source'] === 'relay' && $spf_only['spf'] === 'pass',
	'a partial stamp is still trusted');
check($spf_only['dkim'] === 'none' && $spf_only['dmarc'] === 'none',
	'a method the relay did not assert reads none, not a verdict',
	'dkim=' . $spf_only['dkim'] . ' dmarc=' . $spf_only['dmarc']);

$empty = relay_auth($router, array(), RELAY_HOST);
check($empty['source'] === 'none' && $empty['spf'] === 'unverified',
	'no stamps at all reads unverified');

// An empty name must trust nothing rather than fall through to a match-all.
$no_name = $router->authFromRelayMeta(
	array('authentication_results' => $stamped, 'recipient' => 'x@example.com'), '');
check(in_array($no_name['source'], array('none', 'relay'), true),
	'an empty authserv-id resolves to the deployment hostname or trusts nothing',
	'source=' . $no_name['source']);

section('which name the relay row resolves to');

// The consumer asks the relay row for the stamping name. On a fleet slot the MX
// hostname is a per-tenant record the shard never stamps under, so a recorded
// authserv-id has to win — and mrl_name is a human label there, never a host.
try {
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));

	$self_hosted = new MailboxRelay(NULL);
	$self_hosted->set('mrl_name', RELAY_HOST);
	$self_hosted->set('mrl_mx_hostname', RELAY_HOST);
	check($self_hosted->authservId() === RELAY_HOST,
		'a self-hosted relay resolves to its MX hostname', $self_hosted->authservId());

	$slot = new MailboxRelay(NULL);
	$slot->set('mrl_is_hosted', true);
	$slot->set('mrl_name', 'Hosted fleet slot');
	$slot->set('mrl_mx_hostname', 'main.mx.fleet.example');   // per-tenant record
	$slot->set('mrl_authserv_id', 'shard3.fleet.example');    // what the shard stamps
	check($slot->authservId() === 'shard3.fleet.example',
		'a fleet slot resolves to the shard authserv-id, not its per-tenant MX',
		$slot->authservId());

	$bare = new MailboxRelay(NULL);
	$bare->set('mrl_name', 'Hosted fleet slot');
	check($bare->authservId() === '',
		'a human label is never mistaken for a hostname', $bare->authservId());
} catch (\Throwable $e) {
	harness_skip('MailboxRelay not constructible in this bootstrap', $e->getMessage());
}

section('the DMARC policy rides with its verdict');

// A fail under p=none from a relay stamp: the newsletter case (ghost.io is a public suffix).
$ghost = relay_auth($router, array(
	RELAY_HOST . '; dkim=pass header.d=m.ghost.io; spf=pass smtp.mailfrom=m.ghost.io',
	RELAY_HOST . '; dmarc=fail reason="SPF not aligned (relaxed), DKIM not aligned (relaxed)" header.from=ghost.io (policy=none)',
), RELAY_HOST);
check($ghost['dmarc'] === 'fail' && $ghost['dmarc_policy'] === 'none',
	'a relay DMARC fail carries the policy of its own line (p=none)',
	'dmarc=' . $ghost['dmarc'] . ' policy=' . var_export($ghost['dmarc_policy'], true));

// The milter's fail (reject) is the first dmarc line; a forged pass under p=none sits below it.
$forged_policy = relay_auth($router, array(
	RELAY_HOST . '; spf=fail; dkim=fail; dmarc=fail (policy=reject)',
	RELAY_HOST . '; dmarc=pass (policy=none)',
), RELAY_HOST);
check($forged_policy['dmarc'] === 'fail' && $forged_policy['dmarc_policy'] === 'reject',
	'a lower forged line cannot change the policy either',
	'dmarc=' . $forged_policy['dmarc'] . ' policy=' . var_export($forged_policy['dmarc_policy'], true));

// The policy comes from the line that supplied the dmarc verdict, not from an earlier line.
$from_dmarc_line = relay_auth($router, array(
	RELAY_HOST . '; spf=pass; dkim=pass (policy=quarantine)',
	RELAY_HOST . '; dmarc=fail (policy=none)',
), RELAY_HOST);
check($from_dmarc_line['dmarc_policy'] === 'none',
	'the policy is read from the dmarc line, not from a spf or dkim one',
	'policy=' . var_export($from_dmarc_line['dmarc_policy'], true));

$no_policy = relay_auth($router, array(RELAY_HOST . '; spf=pass; dkim=pass; dmarc=pass'), RELAY_HOST);
check($no_policy['dmarc_policy'] === null, 'no policy named → null (fail-safe: a fail stays spam)',
	'policy=' . var_export($no_policy['dmarc_policy'], true));

$unstamped = relay_auth($router, array(), RELAY_HOST);
check(array_key_exists('dmarc_policy', $unstamped) && $unstamped['dmarc_policy'] === null,
	'an unstamped default carries a null policy key');

// The provider branch (the relay spool hands its verdicts in as provider_auth) passes it through.
$read = new ReflectionMethod('InboundEmailRouter', 'readAuthResults');
$via_provider = $read->invoke($router, '', array('source' => 'relay', 'dmarc' => 'fail', 'dmarc_policy' => 'none'));
check($via_provider['dmarc_policy'] === 'none',
	'readAuthResults passes the relay policy through the provider branch',
	'policy=' . var_export($via_provider['dmarc_policy'], true));

section('a DMARC pass counts for the address the message shows');

$judge = function (string $head, array $auth) use ($read, $router): string {
	return $read->invoke($router, $head . "\r\nSubject: x\r\n\r\nb", $auth)['dmarc'];
};
$stamp = function (string $domain) use ($router): array {
	return relay_auth($router, array(RELAY_HOST . '; spf=pass; dkim=pass; dmarc=pass' . ($domain === '' ? '' : ' header.from=' . $domain)), RELAY_HOST);
};
foreach (array(
	array('pass', 'From: Shop <news@shop.example>', 'shop.example', 'the domain itself'),
	array('pass', 'From: Shop <news@Mail.Shop.example>', 'shop.example', 'a name under it'),
	array('none', 'From: Bank <service@bank.example>', 'evil.example', 'another domain'),
	array('none', 'From: Bank <service@notshop.example>', 'shop.example', 'a domain that only ends the same way'),
	array('none', 'From: Shop <news@shop.example>', 'mail.shop.example', 'a name above the one that passed'),
	array('none', 'From: <a@shop.example>, <b@bank.example>', 'shop.example', 'a line with two senders'),
	array('none', "From: a@shop.example\r\nFrom: b@bank.example", 'shop.example', 'two From lines'),
	array('none', 'From: Shop <news@shop.example>', '', 'a pass that names no domain'),
) as list($want, $head, $domain, $what)) {
	$got = $judge($head, $stamp($domain));
	check($got === $want, $what . ': ' . $want, $got);
}
$got = $judge('From: Shop <news@shop.example>', array('source' => 'ses', 'dmarc' => 'pass'));
check($got === 'pass', 'a provider that names no domain is believed for the one sender shown', $got);
$got = $judge('From: <a@shop.example>, <b@bank.example>', array('source' => 'ses', 'dmarc' => 'pass'));
check($got === 'none', 'and for no line that shows two', $got);
$got = $judge('From: <a@shop.example>, <b@bank.example>', array('source' => 'relay', 'dmarc' => 'fail'));
check($got === 'fail', 'a fail stays a fail whatever the line shows', $got);

section('from the message as it arrived to what its reader is told');

$own = strtolower(trim((string)Globalvars::get_instance()->get_setting('mailbox_mail_hostname'))) ?: 'mx.test.example';
harness_set_setting_mem('mailbox_mail_hostname', $own);
$told = function (string $head, string $line) use ($read, $router, $own): string {
	$auth = $read->invoke($router, "Authentication-Results: $own; $line\r\n$head\r\nSubject: x\r\n\r\nb", null);
	return InboundEmailMessage::authReadout($auth['source'], $auth['spf'], $auth['dkim'], $auth['dmarc'])['state'];
};
$passes = function (string $domain): string {
	return "dkim=pass header.d=$domain header.s=s header.b=abc; spf=pass ($domain: designates 192.0.2.1) smtp.mailfrom=x@$domain; dmarc=pass (policy=none) header.from=$domain";
};
foreach (array(
	array('verified', 'From: Shop <news@shop.example>', $passes('shop.example'), 'mail of the sender it shows'),
	array('partial', 'From: Bank <service@bank.example>', $passes('evil.example'), 'mail checked for another domain'),
	array('partial', 'From: Bank <service@bank.example>', preg_replace('/; dmarc=.*/', '', $passes('evil.example')), 'the same without a DMARC answer'),
	array('partial', "From: a@bank.example\r\nFrom: x@evil.example", $passes('evil.example'), 'mail with two From lines'),
	array('partial', 'From: <a@bank.example>, <x@evil.example>', $passes('evil.example'), 'mail with two senders'),
) as list($want, $head, $line, $what)) {
	$got = $told($head, $line);
	check($got === $want, $what . ': ' . $want, $got);
}

// The same question, as a handler asks it of a stored message without a DMARC pass.
$attested = function (string $line) use ($own): bool {
	$m = new InboundEmailMessage(NULL);
	$m->set('iem_sender', '"Bank" <service@bank.example>');
	$m->set('iem_raw_headers', "Authentication-Results: $own; $line");
	foreach (array('iem_auth_source' => 'milter', 'iem_spf_result' => 'pass', 'iem_dkim_result' => 'none', 'iem_dmarc_result' => 'none') as $c => $v) { $m->set($c, $v); }
	return $m->senderAttested();
};
$spf = function (string $from): string { return "dkim=none; dmarc=none; spf=pass ($from designates 192.0.2.1 as permitted sender) smtp.mailfrom=$from"; };
check($attested($spf('service@bank.example')) === true, 'an envelope sender of the domain shown vouches for it');
check($attested($spf('x@evil.example')) === false, 'one of another domain does not');
check($attested($spf('"x smtp.mailfrom=bank.example "@evil.example')) === false, 'nor one that writes the domain into its own name');

section('legacy meta shape');

// Older sealers wrote a single string rather than a list.
$legacy = $router->authFromRelayMeta(
	array('authentication_results' => RELAY_HOST . '; spf=pass; dkim=pass; dmarc=pass'), RELAY_HOST);
check($legacy['source'] === 'relay' && $legacy['dmarc'] === 'pass',
	'a legacy single-string meta still parses', 'source=' . $legacy['source']);

harness_finish();
