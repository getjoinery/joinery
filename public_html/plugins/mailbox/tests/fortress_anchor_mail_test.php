<?php
/** @joinery-test
 * name: fortress_anchor_mail
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/FortressAnchorRows.php, public_html/includes/SystemBase.php, public_html/plugins/mailbox/data/inbound_email_aliases_class.php, public_html/plugins/mailbox/data/inbound_email_domains_class.php, public_html/plugins/mailbox/data/inbound_email_mailbox_grants_class.php, public_html/plugins/mailbox/includes/MailboxProtectionLevel.php, public_html/plugins/mailbox/data/inbound_email_messages_class.php, public_html/plugins/mailbox/includes/InboundEmailRouter.php]
 */
/**
 * The Fortress anchor on mailboxes and domains, against the test database
 * (specs/fortress_new_material_anchors.md, WP3).
 *
 * Pins: a domain and a mailbox saved through their models carry seals that
 * check; a level lowered by SQL, an unconverted-row trick (the level-set time
 * cleared), a switched-off domain, a member added by SQL and a planted owner
 * key each fail; a member change through the app re-seals the mailbox; the
 * owner's first mail vault, and its delete, re-seal the owner's mailboxes and
 * domains; a forwarded message leaves the seal alone.
 *
 * Runs against a scratch store; the test database's own store is not touched.
 *
 * Run: php tests/run.php test-db --filter=fortress_anchor_mail
 *
 * @version 1.5 - a drain lasts while a sealed message is in Trash, and a purge ends it
 * @version 1.4 - reviewer2 R11, R12
 * @version 1.3 - reviewer2 R5, R6; a switched-off mailbox counted apart
 * @version 1.2 - the Fortress address set
 * @version 1.1 - drain-owed marks (D3)
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
if (!class_exists('SQLite3')) {
	harness_skip('the sqlite3 extension is not loaded');
	harness_finish();
}
harness_test_mode();

$scratch = harness_scratch_dir('fortress_anchor_mail');
FortressAnchorStore::useForTest($scratch . '/anchor.sqlite');
if (FortressAnchor::key() === null) {
	FortressAnchor::useKeyForTest(random_bytes(32));
}
harness_defer(function () {
	FortressAnchorStore::useForTest(null);
	FortressAnchor::forgetKey();
});
FortressAnchor::markMigrated('mailbox');
FortressAnchor::markMigrated('domain');
$db = DbConnector::get_instance()->get_db_link();

function fam_fresh(): void {
	FortressAnchor::newRequest();
	FortressAnchorRows::forget();
}

function fam_check(string $fact, int $id): string {
	fam_fresh();
	return FortressAnchorRows::verifyStored($fact, $id);
}

function fam_sql(string $sql, array $args): void {
	DbConnector::get_instance()->get_db_link()->prepare($sql)->execute($args);
}

function fam_mail_vault(int $user_id): UserEncryptionVault {
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $user_id);
	$vault->set('uev_scope', 'mail');
	$vault->set('uev_custody', UserEncryptionVault::CUSTODY_CLIENT);
	$vault->set('uev_public_key', base64_encode(random_bytes(32)));
	$vault->set('uev_salt', base64_encode(random_bytes(16)));
	$vault->set('uev_key_generation', 1);
	SealedEgressGuard::isolate(function () use ($vault) {
		$vault->save();
	});
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$vault->key);
	return $vault;
}

try {
	$owner = make_user('AnchorMailOwner');
	$oid = (int)$owner->key;

	section('A domain and a mailbox saved through their models are sealed');

	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'harnesstest-fam-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_owner_usr_user_id', $oid);
	$domain->set_security_level(InboundEmailDomain::LEVEL_STANDARD);
	$domain->save();
	$did = (int)$domain->key;
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', $did);
	check(fam_check('domain', $did) === FortressAnchor::OK, 'a new domain checks');

	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', $did);
	$alias->set('iea_alias', 'fam');
	$alias->set('iea_delivery_mode', 'store');
	$alias->set('iea_is_enabled', true);
	$alias->prepare();
	$alias->save();
	$aid = (int)$alias->key;
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', $aid);
	check(fam_check('mailbox', $aid) === FortressAnchor::OK, 'a new mailbox checks');

	section('A member change through the app re-seals the mailbox');

	InboundEmailMailboxGrant::sync_for_alias($aid, array($oid));
	$fields = FortressAnchorRows::fields('mailbox', $aid, function ($c) use ($aid) {
		return FortressAnchorRows::row('mailbox', $aid)[$c] ?? null;
	});
	check($fields['owner'] === $oid && $fields['owner_key'] === FortressAnchor::NO_VAULT_YET,
		'the mailbox names its one member, who has no mail vault yet');
	check(fam_check('mailbox', $aid) === FortressAnchor::OK, 'and checks after the grant');

	section('The owner\'s first mail vault re-seals what names them');

	$vault = fam_mail_vault($oid);
	check(fam_check('mailbox', $aid) === FortressAnchor::OK, 'the mailbox checks against the new key');
	check(fam_check('domain', $did) === FortressAnchor::OK, 'and so does the domain');

	section('Hand edits fail');

	$before = FortressAnchorRows::row('domain', $did);
	fam_sql('UPDATE ied_inbound_email_domains SET ied_security_level = ? WHERE ied_inbound_email_domain_id = ?',
		array('private', $did));
	check(fam_check('domain', $did) === FortressAnchor::MISMATCH, 'a domain level changed by SQL fails');
	fam_sql('UPDATE ied_inbound_email_domains SET ied_security_level = ? WHERE ied_inbound_email_domain_id = ?',
		array($before['ied_security_level'], $did));
	check(fam_check('domain', $did) === FortressAnchor::OK, '(setup) put back, it checks');

	fam_sql('UPDATE ied_inbound_email_domains SET ied_is_enabled = false WHERE ied_inbound_email_domain_id = ?', array($did));
	check(fam_check('domain', $did) === FortressAnchor::MISMATCH, 'a domain switched off by SQL fails');
	fam_sql('UPDATE ied_inbound_email_domains SET ied_is_enabled = true WHERE ied_inbound_email_domain_id = ?', array($did));

	// A Fortress domain read as Private once its level-set time is cleared (L9).
	$fortress = new InboundEmailDomain($did, TRUE);
	$fortress->set_security_level(InboundEmailDomain::LEVEL_FORTRESS);
	$fortress->save();
	check(fam_check('domain', $did) === FortressAnchor::OK, '(setup) the domain raised to Fortress checks');
	fam_sql('UPDATE ied_inbound_email_domains SET ied_level_set_time = NULL WHERE ied_inbound_email_domain_id = ?', array($did));
	check(fam_check('domain', $did) === FortressAnchor::MISMATCH,
		'clearing the level-set time (which reads as Private) fails');
	fam_sql('UPDATE ied_inbound_email_domains SET ied_level_set_time = ? WHERE ied_inbound_email_domain_id = ?',
		array($fortress->get('ied_level_set_time'), $did));

	fam_sql('UPDATE iea_inbound_email_aliases SET iea_security_level = ? WHERE iea_inbound_email_alias_id = ?',
		array('private', $aid));
	check(fam_check('mailbox', $aid) === FortressAnchor::MISMATCH, 'a mailbox given its own level by SQL fails');
	fam_sql('UPDATE iea_inbound_email_aliases SET iea_security_level = NULL WHERE iea_inbound_email_alias_id = ?', array($aid));
	check(fam_check('mailbox', $aid) === FortressAnchor::OK, '(setup) put back, it checks');

	$intruder = make_user('AnchorMailIntruder');
	fam_sql('INSERT INTO ieg_inbound_email_mailbox_grants (ieg_iea_inbound_email_alias_id, ieg_usr_user_id) VALUES (?, ?)',
		array($aid, (int)$intruder->key));
	check(fam_check('mailbox', $aid) === FortressAnchor::MISMATCH, 'a member added by SQL fails');
	fam_sql('DELETE FROM ieg_inbound_email_mailbox_grants WHERE ieg_iea_inbound_email_alias_id = ? AND ieg_usr_user_id = ?',
		array($aid, (int)$intruder->key));

	$honest_key = (string)$vault->get('uev_public_key');
	fam_sql('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?',
		array(base64_encode(random_bytes(32)), (int)$vault->key));
	check(fam_check('mailbox', $aid) === FortressAnchor::MISMATCH, 'a planted owner key fails the mailbox');
	check(fam_check('domain', $did) === FortressAnchor::MISMATCH, 'and the domain');
	fam_sql('UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_user_encryption_vault_id = ?',
		array($honest_key, (int)$vault->key));
	check(fam_check('mailbox', $aid) === FortressAnchor::OK, '(setup) the honest key back, it checks');

	section('A forward leaves the seal alone');

	$sealed = FortressAnchorRows::row('mailbox', $aid);
	$loaded = new InboundEmailAlias($aid, TRUE);
	$loaded->record_forward();
	$after = FortressAnchorRows::row('mailbox', $aid);
	check((int)$after['iea_forward_count'] === (int)$sealed['iea_forward_count'] + 1, 'the forward is counted');
	check($after['iea_anchor_seal'] === $sealed['iea_anchor_seal']
		&& (int)$after['iea_anchor_counter'] === (int)$sealed['iea_anchor_counter'], 'and the seal is untouched');
	check(fam_check('mailbox', $aid) === FortressAnchor::OK, 'and still checks');

	section('The answering functions check');

	$events = function () use ($db): int {
		return (int)$db->query("SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed'")->fetchColumn();
	};
	fam_sql('UPDATE iea_inbound_email_aliases SET iea_security_level = ? WHERE iea_inbound_email_alias_id = ?',
		array('private', $aid));
	fam_fresh();
	$n = $events();
	(new InboundEmailAlias($aid, TRUE))->seals_content();
	check($events() === $n + 1, 'a mailbox\'s seals_content() reports its hand edit');
	fam_sql('UPDATE iea_inbound_email_aliases SET iea_security_level = NULL WHERE iea_inbound_email_alias_id = ?', array($aid));

	fam_sql('UPDATE ied_inbound_email_domains SET ied_owner_usr_user_id = ? WHERE ied_inbound_email_domain_id = ?',
		array((int)$intruder->key, $did));
	fam_fresh();
	$n = $events();
	InboundEmailMessage::domainOwnerUserId($did);
	check($events() === $n + 1, 'domainOwnerUserId() reports a domain owner changed by SQL');
	fam_fresh();
	$n = $events();
	(new InboundEmailDomain($did, TRUE))->is_fortress();
	check($events() === $n + 1, 'and so does the domain\'s is_fortress()');
	fam_sql('UPDATE ied_inbound_email_domains SET ied_owner_usr_user_id = ? WHERE ied_inbound_email_domain_id = ?',
		array($oid, $did));

	fam_sql('INSERT INTO ieg_inbound_email_mailbox_grants (ieg_iea_inbound_email_alias_id, ieg_usr_user_id) VALUES (?, ?)',
		array($aid, (int)$intruder->key));
	fam_fresh();
	$n = $events();
	InboundEmailMessage::singleOwnerUserId($aid);
	check($events() === $n + 1, 'singleOwnerUserId() reports a member added by SQL');
	fam_sql('DELETE FROM ieg_inbound_email_mailbox_grants WHERE ieg_iea_inbound_email_alias_id = ? AND ieg_usr_user_id = ?',
		array($aid, (int)$intruder->key));

	// A level set on the object and not saved yet is no hand edit.
	fam_fresh();
	$n = $events();
	$editing = new InboundEmailAlias($aid, TRUE);
	$editing->set('iea_security_level', 'private');
	$editing->seals_content();
	check($events() === $n, 'a mailbox holding an unsaved level reports nothing');

	section('The owner\'s mail vault deleted through the model');

	$vault_seal = (string)FortressAnchorRows::row('vault', (int)$vault->key)['uev_anchor_seal'];
	$vault->permanent_delete();
	FortressAnchor::settleNow();
	check(FortressAnchor::store()->isRetired($vault_seal), 'the vault\'s last seal is retired');
	check(fam_check('mailbox', $aid) === FortressAnchor::OK && fam_check('domain', $did) === FortressAnchor::OK,
		'the mailbox and domain are re-sealed to "no vault yet"');

	section('Unsealing acts only where the app lowered (D3)');

	FortressAnchor::markDrainsMigrated();
	$dom_events = function (int $domain_id) use ($db): int {
		$q = $db->prepare("SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_note LIKE ?");
		$q->execute(array('fact=domain row=' . $domain_id . ' %'));
		return (int)$q->fetchColumn();
	};
	$d2 = new InboundEmailDomain(NULL);
	$d2->set('ied_domain', 'harnesstest-fam2-' . bin2hex(random_bytes(4)) . '.example');
	$d2->set('ied_is_enabled', true);
	$d2->set_security_level(InboundEmailDomain::LEVEL_PRIVATE);
	$d2->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$d2->key);
	$never = new InboundEmailDomain(NULL);
	$never->set('ied_domain', 'harnesstest-fam3-' . bin2hex(random_bytes(4)) . '.example');
	$never->set('ied_is_enabled', true);
	$never->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$never->key);

	(new MailboxDomainLevel(new InboundEmailDomain((int)$d2->key, TRUE), $oid))->flip(InboundEmailDomain::LEVEL_STANDARD);
	check(FortressAnchor::store()->hasDrain('domain', (int)$d2->key), 'lowering a domain marks the drain it owes');
	fam_fresh();
	$n = $dom_events((int)$d2->key);
	check(InboundEmailMessage::drainAllowed(array('iem_iea_inbound_email_alias_id' => null,
			'iem_ied_inbound_email_domain_id' => (int)$d2->key, 'iea_security_level' => null), $oid)
		&& $dom_events((int)$d2->key) === $n, 'a message on the lowered domain may be unsealed, nothing reported');
	$n = $dom_events((int)$never->key);
	InboundEmailMessage::drainAllowed(array('iem_iea_inbound_email_alias_id' => null,
		'iem_ied_inbound_email_domain_id' => (int)$never->key, 'iea_security_level' => null), $oid);
	check($dom_events((int)$never->key) === $n + 1, 'one on a domain never lowered (moved there by hand) is reported');
	$box_events = function (int $alias_id) use ($db): int {
		$q = $db->prepare("SELECT COUNT(*) FROM evl_event_logs WHERE evl_event = 'fortress_anchor_failed' AND evl_note LIKE ?");
		$q->execute(array('fact=mailbox row=' . $alias_id . ' %'));
		return (int)$q->fetchColumn();
	};
	fam_fresh();
	$n = $box_events($aid);
	InboundEmailMessage::drainAllowed(array('iem_iea_inbound_email_alias_id' => $aid,
		'iem_ied_inbound_email_domain_id' => (int)$d2->key, 'iea_security_level' => 'standard'), $oid);
	check($box_events($aid) === $n + 1,
		'a mailbox with a level of its own answers for itself: never lowered, it is reported though its domain drains');
	(new MailboxDomainLevel(new InboundEmailDomain((int)$d2->key, TRUE), $oid))->flip(InboundEmailDomain::LEVEL_PRIVATE);
	check(!FortressAnchor::store()->hasDrain('domain', (int)$d2->key), 'a raise ends the drain');

	section('The Fortress address set (section 4)');

	$dname = (string)(new InboundEmailDomain($did, TRUE))->get('ied_domain');
	$box = new InboundEmailAlias(NULL);
	$box->set('iea_ied_inbound_email_domain_id', $did);
	$box->set('iea_alias', 'vaultbox');
	$box->set('iea_delivery_mode', 'store');
	$box->set('iea_is_enabled', true);
	$box->prepare();
	$box->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$box->key);
	check(FortressAnchorRows::addressListed('vaultbox', $dname), 'a mailbox on a Fortress domain has its address listed');
	check(FortressAnchorRows::addressListed('VaultBox+tag', strtoupper($dname)), 'case and a +tag cannot make it miss');

	$router = (new ReflectionClass('InboundEmailRouter'))->newInstanceWithoutConstructor();
	$hold = new ReflectionMethod('InboundEmailRouter', 'holdFortressAddress');
	$domain_obj = new InboundEmailDomain($did, TRUE);
	fam_fresh();
	$n = $dom_events($did);
	$hold->invoke($router, 'vaultbox', $domain_obj);
	check($dom_events($did) === $n + 1, 'mail for it that finds no live mailbox (here: asked directly) is reported');
	fam_fresh();
	$n = $dom_events($did);
	$hold->invoke($router, 'nobody', $domain_obj);
	check($dom_events($did) === $n, 'mail for an address never at Fortress is not');

	$renamed = new InboundEmailAlias((int)$box->key, TRUE);
	$renamed->set('iea_alias', 'vaultbox2');
	$renamed->save();
	check(FortressAnchorRows::addressListed('vaultbox2', $dname) && !FortressAnchorRows::addressListed('vaultbox', $dname),
		'(log-only) the app\'s rename lists the new address and takes the old one off');

	fam_sql('UPDATE iea_inbound_email_aliases SET iea_is_enabled = false WHERE iea_inbound_email_alias_id = ?', array((int)$box->key));
	check(FortressAnchorRows::addressListed('vaultbox2', $dname), 'a Fortress mailbox switched off by SQL keeps its address listed');

	(new InboundEmailAlias((int)$box->key, TRUE))->permanent_delete();
	check(!FortressAnchorRows::addressListed('vaultbox2', $dname), '(log-only) the app\'s delete takes it off');

	section('reviewer2 R5: an address comes off only with a write that commits');

	$keep = new InboundEmailAlias(NULL);
	$keep->set('iea_ied_inbound_email_domain_id', $did);
	$keep->set('iea_alias', 'keepme');
	$keep->set('iea_delivery_mode', 'store');
	$keep->set('iea_is_enabled', true);
	$keep->prepare();
	$keep->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$keep->key);
	check(FortressAnchorRows::addressListed('keepme', $dname), '(setup) listed');
	$db->beginTransaction();
	(new InboundEmailAlias((int)$keep->key, TRUE))->permanent_delete();
	$db->rollBack();
	FortressAnchor::settleNow();
	check(FortressAnchorRows::addressListed('keepme', $dname), 'a delete that rolls back leaves the address listed');
	$db->beginTransaction();
	try {
		DbConnector::savepoint('r5_test', function () use ($keep) {
			(new InboundEmailAlias((int)$keep->key, TRUE))->permanent_delete();
			throw new RuntimeException('take it back');
		});
	} catch (RuntimeException $e) {
		// rolled back to the savepoint; the outer transaction commits
	}
	$db->commit();
	FortressAnchor::settleNow();
	check(FortressAnchorRows::addressListed('keepme', $dname) && FortressAnchorRows::row('mailbox', (int)$keep->key) !== null,
		'one rolled back to a savepoint under a committed transaction too');

	fam_sql('UPDATE iea_inbound_email_aliases SET iea_security_level = ? WHERE iea_inbound_email_alias_id = ?',
		array('private', (int)$keep->key));
	fam_fresh();
	$domain_again = new InboundEmailDomain($did, TRUE);
	$domain_again->set('ied_catch_all_address', 'r5-' . bin2hex(random_bytes(3)) . '@example.com');
	$domain_again->save();
	FortressAnchor::settleNow();
	check(FortressAnchorRows::addressListed('keepme', $dname),
		'a domain save does not take off the address of a mailbox lowered by SQL');
	fam_sql('UPDATE iea_inbound_email_aliases SET iea_security_level = NULL WHERE iea_inbound_email_alias_id = ?', array((int)$keep->key));

	section('reviewer2 R11, R12: a rename that rolls back, and savepoint marks');

	$r11 = new InboundEmailAlias(NULL);
	$r11->set('iea_ied_inbound_email_domain_id', $did);
	$r11->set('iea_alias', 'r11a');
	$r11->set('iea_delivery_mode', 'store');
	$r11->set('iea_is_enabled', true);
	$r11->prepare();
	$r11->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$r11->key);
	$db->beginTransaction();
	$renaming = new InboundEmailAlias((int)$r11->key, TRUE);
	$renaming->set('iea_alias', 'r11b');
	$renaming->save();
	$db->rollBack();
	FortressAnchor::settleNow();
	(new InboundEmailAlias((int)$r11->key, TRUE))->permanent_delete();
	FortressAnchor::settleNow();
	check(!FortressAnchorRows::addressListed('r11a', $dname),
		'after a rename rolled back, the honest delete still takes the real address off');

	$marks = new ReflectionProperty('FortressAnchor', 'marks');
	$before_marks = count($marks->getValue());
	$db->beginTransaction();
	DbConnector::savepoint('r12_test', function () {
		return true;
	});
	$db->commit();
	check(count($marks->getValue()) === $before_marks, 'a released savepoint leaves no mark behind');

	section('reviewer2 R6: a mark alone does not let a lowering by SQL unseal');

	$r6 = new InboundEmailDomain(NULL);
	$r6->set('ied_domain', 'harnesstest-fam6-' . bin2hex(random_bytes(4)) . '.example');
	$r6->set('ied_is_enabled', true);
	$r6->set_security_level(InboundEmailDomain::LEVEL_PRIVATE);
	$r6->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$r6->key);
	FortressAnchor::lowered('domain', (int)$r6->key);   // left by a lowering that rolled back
	fam_sql('UPDATE ied_inbound_email_domains SET ied_security_level = ? WHERE ied_inbound_email_domain_id = ?',
		array('standard', (int)$r6->key));
	fam_fresh();
	$n = $dom_events((int)$r6->key);
	InboundEmailMessage::drainAllowed(array('iem_iea_inbound_email_alias_id' => null,
		'iem_ied_inbound_email_domain_id' => (int)$r6->key, 'iea_security_level' => null), $oid);
	check($dom_events((int)$r6->key) === $n + 1, 'the domain\'s level is checked as well as its mark: the SQL lowering is reported');
	InboundEmailMessage::endFinishedDrains();
	check(!FortressAnchor::store()->hasDrain('domain', (int)$r6->key), 'a domain with no sealed mail left ends its drain, whatever pass looks');

	section('A sealed message in Trash keeps the drain open');

	$d7 = new InboundEmailDomain(NULL);
	$d7->set('ied_domain', 'harnesstest-fam7-' . bin2hex(random_bytes(4)) . '.example');
	$d7->set('ied_is_enabled', true);
	$d7->set_security_level(InboundEmailDomain::LEVEL_PRIVATE);
	$d7->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$d7->key);
	(new MailboxDomainLevel(new InboundEmailDomain((int)$d7->key, TRUE), $oid))->flip(InboundEmailDomain::LEVEL_STANDARD);
	$b7 = new InboundEmailAlias(NULL);
	$b7->set('iea_ied_inbound_email_domain_id', (int)$d7->key);
	$b7->set('iea_alias', 'fam7');
	$b7->set('iea_delivery_mode', 'store');
	$b7->set('iea_is_enabled', true);
	$b7->set('iea_security_level', InboundEmailDomain::LEVEL_STANDARD);
	$b7->prepare();
	$b7->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$b7->key);
	InboundEmailMailboxGrant::sync_for_alias((int)$b7->key, array($oid));
	FortressAnchor::lowered('mailbox', (int)$b7->key);   // as the mailbox's own lowering does
	/** A message still sealed from before the lowering, put in Trash two days ago. */
	$trashed = function (?int $alias_id) use ($d7, $oid): int {
		$m = new InboundEmailMessage(NULL);
		$m->set('iem_ied_inbound_email_domain_id', (int)$d7->key);
		$m->set('iem_iea_inbound_email_alias_id', $alias_id);
		$m->set('iem_direction', 'inbound');
		$m->set('iem_sender', 'sender@elsewhere.example');
		$m->set('iem_recipient', 'fam7@harnesstest.example');
		$m->set('iem_subject', 'in trash');
		$m->save();
		harness_register_model('InboundEmailMessage', (int)$m->key);
		fam_sql("UPDATE iem_inbound_email_messages SET iem_content_sealed = true, iem_sealed_owner_user_id = ?,
			iem_delete_time = now() - INTERVAL '2 days' WHERE iem_inbound_email_message_id = ?", array($oid, (int)$m->key));
		return (int)$m->key;
	};
	$bare = $trashed(null);
	$boxed = $trashed((int)$b7->key);
	$service = new MailboxService(MailboxViewer::forUser($oid, 0));
	$marked = function (string $fact, $row): bool {
		return FortressAnchor::store()->hasDrain($fact, (int)$row->key);
	};

	InboundEmailMessage::endFinishedDrains();
	check($marked('domain', $d7) && $marked('mailbox', $b7), 'a pass that finds no live mail leaves the mark while one is in Trash');
	check(mailbox_protection_unseal_counts($d7, $oid) === array('own' => 0, 'others' => 0)
		&& !mailbox_protection_owner_has_unseal_work($oid), 'the owner is shown nothing left to do');

	$service->restoreFromTrash(array($boxed));
	fam_sql('UPDATE iem_inbound_email_messages SET iem_delete_time = NULL WHERE iem_inbound_email_message_id = ?', array($bare));
	fam_fresh();
	$n = $dom_events((int)$d7->key) + $box_events((int)$b7->key);
	$item = array('iem_ied_inbound_email_domain_id' => (int)$d7->key);
	check(InboundEmailMessage::drainAllowed($item + array('iem_iea_inbound_email_alias_id' => null, 'iea_security_level' => null), $oid)
		&& InboundEmailMessage::drainAllowed($item + array('iem_iea_inbound_email_alias_id' => (int)$b7->key, 'iea_security_level' => 'standard'), $oid)
		&& $dom_events((int)$d7->key) + $box_events((int)$b7->key) === $n, 'restored, both may be unsealed and nothing is reported');
	check(mailbox_protection_unseal_counts($d7, $oid)['own'] === 2 && mailbox_protection_owner_has_unseal_work($oid),
		'and they are work again');

	fam_sql("UPDATE iem_inbound_email_messages SET iem_delete_time = now() - INTERVAL '2 days' WHERE iem_inbound_email_message_id IN (?, ?)",
		array($bare, $boxed));
	check($service->purgeFromTrash(array($boxed)) === 1 && !$marked('mailbox', $b7) && $marked('domain', $d7),
		'deleting the mailbox\'s last one forever ends the mailbox\'s drain, not the domain\'s');
	$purged = InboundEmailMessage::purgeExpiredTrash(1);
	check(in_array($bare, $purged['ids'], true) && !$marked('domain', $d7), 'and the timed purge ends the domain\'s');

	section('A Fortress mailbox switched off by an admin is held apart, not counted');

	$off = new InboundEmailAlias(NULL);
	$off->set('iea_ied_inbound_email_domain_id', $did);
	$off->set('iea_alias', 'offbox');
	$off->set('iea_delivery_mode', 'store');
	$off->set('iea_is_enabled', true);
	$off->prepare();
	$off->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$off->key);
	$off = new InboundEmailAlias((int)$off->key, TRUE);
	$off->set('iea_is_enabled', false);
	$off->save();
	fam_fresh();
	$n = $dom_events($did);
	$hold->invoke($router, 'offbox', new InboundEmailDomain($did, TRUE));
	check($dom_events($did) === $n, 'its mail raises no security event');
} catch (\Throwable $e) {
	check(false, 'suite ran', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
