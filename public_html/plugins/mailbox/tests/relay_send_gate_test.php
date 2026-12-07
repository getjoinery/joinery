<?php
/** @joinery-test
 * name: relay_send_gate
 * tier: db
 * env: any
 * needs: []
 * timeout: 60
 *
 * The relay is inbound only (specs/relay_without_a_shell.md Q1), so every sent
 * message on a hidden-origin deployment leaves through the provider - and the
 * gate on that is a MEASUREMENT, not a provider class: an API provider passes
 * by construction, an SMTP path passes only once the origin-leak probe has
 * round-tripped clean within its freshness window, and everything else is
 * refused with the probe named as the remedy.
 *
 * The probe rows are fixtures in iem_inbound_email_messages, registered for
 * teardown; the provider is switched in memory only.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));

$settings_before = harness_settings_snapshot();
harness_defer(function () use ($settings_before) { harness_settings_restore($settings_before); });

// ---------------------------------------------------------------------------
section('An API provider passes by construction');

harness_set_setting_mem('email_service', 'mailgun');
harness_set_setting_mem('mailbox_public_ip', '203.0.113.7');
$v = InboundEmailHealth::hiddenOriginSendAllowed();
check($v['allowed'] === true, 'Mailgun submits over an API: allowed without a probe', json_encode($v));

// ---------------------------------------------------------------------------
section('An SMTP provider needs a fresh clean probe');

harness_set_setting_mem('email_service', 'smtp');
$v = InboundEmailHealth::hiddenOriginSendAllowed();
check($v['allowed'] === false && strpos($v['reason'], 'origin-leak probe') !== false,
	'with no probe, SMTP is refused and the probe is named as the remedy', $v['reason']);
check(($v['probe']['state'] ?? '') === 'none' || ($v['probe']['state'] ?? '') === 'failed' || ($v['probe']['state'] ?? '') === 'passed',
	'the verdict carries the probe state');

// A clean probe, delivered just now. The header block carries the marker and
// nothing of this server. The message needs a domain to belong to.
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'relay-send-gate-' . substr(md5(uniqid()), 0, 6) . '.example');
$domain->set('ied_is_enabled', true);
$domain->save();
harness_register_model('InboundEmailDomain', $domain->key);
$stored = 0;
// The verdict reads the newest probe: each fixture is stamped a second after
// the last (never backdated, so a real probe row cannot outrank one).
$stamp_base = time();
$stamp = function () use (&$stored, $stamp_base) { return gmdate('Y-m-d H:i:s', $stamp_base + $stored); };
$mk = function (string $raw) use (&$stored, $domain, $stamp) {
	$m = new InboundEmailMessage(NULL);
	$m->set('iem_ied_inbound_email_domain_id', intval($domain->key));
	$m->set('iem_recipient', 'probe-target@relay-send-gate.example');
	$m->set('iem_sender', 'probe-target@relay-send-gate.example');
	$m->set('iem_subject', 'origin probe');
	$m->set('iem_raw_message', $raw);
	$m->set('iem_received_time', $stamp());
	$m->save();
	harness_register_model('InboundEmailMessage', $m->key);
	$stored++;
	return $m;
};
$clean = "Received: from relay.example (relay.example [198.51.100.9])\r\n"
	. InboundEmailHealth::ORIGIN_PROBE_HEADER . ": gate-test\r\nSubject: origin probe\r\n\r\nbody";
$mk($clean);
$v = InboundEmailHealth::hiddenOriginSendAllowed();
check($v['allowed'] === true && ($v['probe']['state'] ?? '') === 'passed',
	'a clean probe in the window clears an SMTP path', json_encode($v['probe'] ?? null));

$leaky = "Received: from box.internal (box.internal [203.0.113.7])\r\n"
	. InboundEmailHealth::ORIGIN_PROBE_HEADER . ": gate-test\r\nSubject: origin probe\r\n\r\nbody";
$mk($leaky);
$v = InboundEmailHealth::hiddenOriginSendAllowed();
check($v['allowed'] === false && ($v['probe']['state'] ?? '') === 'failed' && strpos($v['reason'], 'exposed') !== false,
	'a probe that exposed this server refuses SMTP and says what leaked', json_encode($v));

// A probe whose raw message is not kept (offloaded, or never stored) is found
// by its header block, which is what the scan reads anyway.
$h = new InboundEmailMessage(NULL);
$h->set('iem_ied_inbound_email_domain_id', intval($domain->key));
$h->set('iem_recipient', 'probe-target@relay-send-gate.example');
$h->set('iem_sender', 'probe-target@relay-send-gate.example');
$h->set('iem_subject', 'origin probe');
$h->set('iem_raw_message', '');
$h->set('iem_raw_headers', "Received: from relay.example (relay.example [198.51.100.9])\r\n"
	. InboundEmailHealth::ORIGIN_PROBE_HEADER . ": gate-test\r\nSubject: origin probe\r\n");
$h->set('iem_received_time', $stamp());
$h->save();
harness_register_model('InboundEmailMessage', $h->key);
$v = InboundEmailHealth::originProbeVerdict();
check(($v['state'] ?? '') === 'passed', 'a probe kept only as its header block is found and passes', json_encode($v));

// A host that calls itself localhost leaks nothing by the word: the relay's
// scanner signs its own header with it.
check(InboundEmailHealth::scanHeadersForOrigin("X-Rspamd-Server: localhost\r\nReceived: from relay.example\r\n", '203.0.113.7', 'localhost') === array(),
	'a loopback hostname is not searched for (X-Rspamd-Server: localhost is the relay naming itself)');
check(InboundEmailHealth::scanHeadersForOrigin("Received: from box7.internal (box7.internal [10.0.0.2])\r\n", '203.0.113.7', 'box7.internal') !== array(),
	'a real hostname still is');

// An API provider is unaffected by a failed probe: it passes by construction.
harness_set_setting_mem('email_service', 'mailgun');
$v = InboundEmailHealth::hiddenOriginSendAllowed();
check($v['allowed'] === true, 'a failed probe does not stop an API provider');
check(array_key_exists('probe', $v) && $v['probe'] === null,
	'and the API answer never reads the probe: finding it searches recent raw mail, once per mailbox per reader load');

// ---------------------------------------------------------------------------
section('The setup check reads the same verdict');

$checked = 'no exception';
try {
	// No active relay on this deployment: the check is a no-op, which is the
	// colocated answer. The verdict logic above is what a fronted deployment
	// would hit.
	InboundEmailHealth::checkOutboundTransportClass();
} catch (ProvisioningCheckFailed $e) {
	$checked = $e->getMessage();
}
check($checked === 'no exception' || strpos($checked, 'origin-leak probe') !== false,
	'checkOutboundTransportClass is a no-op without a relay, or names the probe with one', $checked);

harness_finish();
