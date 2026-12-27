<?php
/** @joinery-test
 * name: relay_map_notify
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/mailbox/includes/NotifiesRelayMapOnChange.php, public_html/plugins/mailbox/data/inbound_email_domains_class.php, public_html/plugins/mailbox/data/inbound_email_aliases_class.php, public_html/plugins/mailbox/data/inbound_email_mailbox_grants_class.php]
 */
/**
 * Every save and permanent delete of a row the relay map is built from tells
 * the relay and forgets the per-request memo of which vault a message seals
 * to (NotifiesRelayMapOnChange), even on a model that writes its own save()
 * or permanent_delete() around the trait's.
 *
 * The memo standing empty after the write is the sign the hook ran: the relay
 * push itself is a no-op on a site with no relay.
 *
 * Run: php tests/run.php test-db --filter=relay_map_notify
 *
 * RelayMapSync::once() holds the push until the work inside it is over.
 *
 * @version 1.1 - once()
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$memo = new ReflectionProperty('InboundEmailMessage', 'seal_scope_memo');

function rmn_plant(ReflectionProperty $memo): void {
	$memo->setValue(null, array('planted' => 'x'));
}

function rmn_forgotten(ReflectionProperty $memo): bool {
	return $memo->getValue() === array();
}

try {
	section('A domain (its own save() and permanent_delete())');

	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'harnesstest-rmn-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	rmn_plant($memo);
	$domain->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);
	check(rmn_forgotten($memo), 'creating a domain runs the relay hook');

	rmn_plant($memo);
	$domain->set('ied_reject_unmatched', true);
	$domain->save();
	check(rmn_forgotten($memo), 'changing a domain runs the relay hook');

	section('Several changes in one piece of work');

	$holding = new ReflectionProperty('RelayMapSync', 'holding');
	$waiting = new ReflectionProperty('RelayMapSync', 'waiting');
	RelayMapSync::once(function () use ($domain, $waiting) {
		RelayMapSync::once(function () use ($domain) { $domain->save(); });
		check($waiting->getValue() === true, 'a change inside once() waits, also when the call inside it is over');
	});
	check($holding->getValue() === 0 && $waiting->getValue() === false, 'and is pushed when the outermost one is');
	try { RelayMapSync::once(function () use ($domain) { $domain->save(); throw new RuntimeException('stop'); }); } catch (RuntimeException $e) {}
	check($holding->getValue() === 0 && $waiting->getValue() === false, 'work that fails leaves nothing held');

	section('An alias');

	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
	$alias->set('iea_alias', 'rmn');
	$alias->set('iea_delivery_mode', 'store');
	$alias->set('iea_is_enabled', true);
	$alias->prepare();
	rmn_plant($memo);
	$alias->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$alias->key);
	check(rmn_forgotten($memo), 'saving an alias runs the relay hook');

	section('A member grant (its own permanent_delete())');

	$member = make_user('RelayMapNotify');
	rmn_plant($memo);
	InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array((int)$member->key));
	check(rmn_forgotten($memo), 'adding a member runs the relay hook');
	rmn_plant($memo);
	InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array());
	check(rmn_forgotten($memo), 'removing a member runs the relay hook');

	rmn_plant($memo);
	$alias->permanent_delete();
	check(rmn_forgotten($memo), 'deleting an alias runs the relay hook');

	section('Deleting the domain');

	rmn_plant($memo);
	$domain->permanent_delete();
	check(rmn_forgotten($memo), 'deleting a domain runs the relay hook');
} catch (\Throwable $e) {
	check(false, 'suite ran', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
