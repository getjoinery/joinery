<?php
/** @joinery-test
 * name: relay_address_plan
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/mailbox/includes/relay_admin.php, public_html/plugins/mailbox/logic/admin_mailbox_server_logic.php, public_html/data/server_rollouts_class.php]
 */
/**
 * The records the Server tab offers for a relay's own mail hostname
 * (admin_mailbox_relay_address_plan()): offered while the name does not point
 * at the relay, as on its first birth; never for a hosted relay, a relay
 * switched off, a name already right over IPv4 and IPv6, or a lookup that failed.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('tests/lib/dns_fixtures.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_admin.php'));
harness_defer(function () { DnsResolver::clearBackend(); });

const RAP_HOST = 'mx.relay-address.example';
const RAP_IP = '198.51.100.20';

function rap_dns(array $map): void {
	$data = array();
	foreach ($map as $type => $answer) { $data[RAP_HOST . '|' . $type] = $answer; }
	DnsResolver::setBackend(new FakeDnsBackend($data));
}

function rap_plan(): ?array {
	$plan = admin_mailbox_relay_address_plan();
	return $plan === null ? null : array_map(function ($r) {
		return ($r->absent ? 'no ' : '') . $r->type . ' ' . $r->name . ($r->absent ? '' : ' ' . $r->value);
	}, $plan->getRecords());
}

if (MailboxRelay::active() !== null || admin_mailbox_relay_live_run() !== null) {
	harness_skip('the relay address plan', 'the test database already holds a relay or a live relay run');
	harness_finish();
}

section('No relay');
rap_dns(array());
check(rap_plan() === null, 'nothing is offered');

$run = new ServerRollout(NULL);
$run->set('sro_payload', 'relay');
$run->set('sro_provider', 'linode');
$run->set('sro_status', 'done');
$run->set('sro_instance_ip', RAP_IP);
$run->set('sro_instance_ipv6', '2001:db8::20');
$run->save();
harness_register_row('sro_server_rollouts', 'sro_server_rollout_id', $run->key);

$relay = new MailboxRelay(NULL);
$relay->set('mrl_name', RAP_HOST);
$relay->set('mrl_mx_hostname', RAP_HOST);
$relay->set('mrl_public_ip', RAP_IP);
$relay->set('mrl_is_enabled', true);
$relay->set('mrl_sro_server_rollout_id', (int)$run->key);
$relay->save();
harness_register_row('mrl_mailbox_relays', 'mrl_mailbox_relay_id', $relay->key);

section('A new relay whose name answers nothing');
check(rap_plan() === array('A ' . RAP_HOST . ' ' . RAP_IP), 'the A record at the relay is offered, and no AAAA', json_encode(rap_plan()));

section('A name that points somewhere else');
rap_dns(array(DNS_A => array(array('ip' => '203.0.113.9')), DNS_AAAA => array(array('ipv6' => '2001:db8::9'))));
check(rap_plan() === array('A ' . RAP_HOST . ' ' . RAP_IP, 'AAAA ' . RAP_HOST . ' 2001:db8::20'),
	'both records move to the relay', json_encode(rap_plan()));
$run->set('sro_instance_ip', '198.51.100.99');
$run->save();
check(rap_plan() === array('A ' . RAP_HOST . ' ' . RAP_IP, 'no AAAA ' . RAP_HOST),
	'an IPv6 address from a run for another server is not used: the stale AAAA goes', json_encode(rap_plan()));

section('The A record is right and the AAAA record is not');
$both = function (string $v6) { rap_dns(array(DNS_A => array(array('ip' => RAP_IP)), DNS_AAAA => array(array('ipv6' => $v6)))); };
$run->set('sro_instance_ip', RAP_IP);
$run->save();
$both('2001:db8::9');
check(rap_plan() === array('A ' . RAP_HOST . ' ' . RAP_IP, 'AAAA ' . RAP_HOST . ' 2001:db8::20'),
	'an AAAA record at another server moves to the relay', json_encode(rap_plan()));
$both('2001:0db8:0:0::0020');
check(rap_plan() === null, 'the relay\'s own address, written another way, is right', json_encode(rap_plan()));
$run->set('sro_instance_ipv6', '');
$run->save();
$both('2001:db8::9');
check(rap_plan() === array('A ' . RAP_HOST . ' ' . RAP_IP, 'no AAAA ' . RAP_HOST),
	'a relay with no IPv6 address: the AAAA record goes', json_encode(rap_plan()));
$relay->set('mrl_sro_server_rollout_id', null);
$relay->save();
check(rap_plan() === null, 'a relay whose IPv6 address is not known: the record may be its own, so it is left', json_encode(rap_plan()));

section('Nothing to offer');
rap_dns(array(DNS_A => array(array('ip' => RAP_IP))));
check(rap_plan() === null, 'the name already points at the relay');
rap_dns(array(DNS_A => false));
check(rap_plan() === null, 'a lookup that failed offers nothing');
rap_dns(array());
$relay->set('mrl_is_hosted', true);
$relay->save();
check(rap_plan() === null, 'a hosted relay\'s name is its operator\'s to publish');
$relay->set('mrl_is_hosted', false);
$relay->set('mrl_is_enabled', false);
$relay->save();
check(rap_plan() === null, 'a relay switched off is not offered');

harness_finish();
