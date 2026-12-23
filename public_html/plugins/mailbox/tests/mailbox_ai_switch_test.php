<?php
/** @joinery-test
 * name: mailbox_ai_switch
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/mailbox/includes/MailboxAliasConfig.php, public_html/plugins/mailbox/data/inbound_email_aliases_class.php, public_html/plugins/mailbox/includes/MailboxDeviceAi.php, public_html/plugins/joinery_ai/includes/EmailJobCandidates.php, public_html/plugins/joinery_ai/includes/EmailPipelineJobBase.php, public_html/plugins/mailbox/logic/admin_mailbox_imap_edit_logic.php, public_html/plugins/mailbox/admin/admin_mailbox_imap_edit.php]
 */
/**
 * The AI question is asked of the MAILBOX, not its domain alone.
 *
 * A mailbox can carry a protection level of its own (a pulled-in mailbox set
 * to Private on a domain that is not). Read from the domain alone it was
 * Standard: no vault scope, no opt-in asked, and with its reader's window open
 * a scheduled run read its sealed mail. Pins:
 *
 *  - a mailbox sealed at a level of its own reads as sealed, asks for the
 *    window, and answers the AI question with ITS switch, off until turned on,
 *    whatever its domain's switch says;
 *  - a mailbox inheriting a sealed domain's level answers with the domain's
 *    switch, its own column ignored;
 *  - a Standard mailbox on a Private domain reads as not sealed (no consent
 *    needed: the server reads it anyway);
 *  - lowering a mailbox (MailboxAliasLevel::flip()) clears its own switch;
 *  - every caller names the right switch: the recipe refusal, the AI panel
 *    notice (with the mailbox's editor as the link), the device-AI refusal;
 *  - an unknown address is a no.
 *
 * Run: php tests/run.php db --filter=mailbox_ai_switch
 *
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - a lowering clears the switch
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('joinery_ai')) {
	harness_skip('joinery_ai is not active here');
	harness_finish();
}

function mas_domain(string $level, bool $ai_ok, bool $imap_source = false): InboundEmailDomain {
	$dom = new InboundEmailDomain(NULL);
	$dom->set('ied_domain', 'mas-' . bin2hex(random_bytes(4)) . '.example');
	$dom->set('ied_is_enabled', true);
	$dom->set('ied_security_level', $level);
	$dom->set('ied_ai_processing_enabled', $ai_ok);
	if ($imap_source) {
		$dom->set('ied_is_imap_source', true);
	}
	$dom->save();
	$dom->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($dom->key));
	return $dom;
}

/** A mailbox held by $holder_id; $own_level null inherits the domain's. */
function mas_alias(InboundEmailDomain $dom, string $local, int $holder_id, ?string $own_level, bool $own_ai = false): array {
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', intval($dom->key));
	$alias->set('iea_alias', $local);
	$alias->set('iea_delivery_mode', 'store');
	$alias->set('iea_destinations', '');
	$alias->set('iea_is_enabled', true);
	if ($own_level !== null) {
		$alias->set('iea_security_level', $own_level);
	}
	$alias->set('iea_ai_processing_enabled', $own_ai);
	$alias->save();
	$alias->load();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', intval($alias->key));
	InboundEmailMailboxGrant::sync_for_alias($alias->key, array($holder_id));
	return array($alias, $local . '@' . $dom->get('ied_domain'));
}

function mas_refusal($job, string $address, int $owner_id): ?string {
	$recipe = new Recipe(NULL);
	$recipe->set('rcp_owner_user_id', $owner_id);
	$recipe->set('rcp_name', harness_fixture_name('mas recipe'));
	$recipe->set('rcp_pipeline_job', 'email_triage');
	try {
		$job->validateConfig(array('mailbox_aliases' => array($address)), $recipe);
		return null;
	} catch (InvalidArgumentException $e) {
		return $e->getMessage();
	}
}

try {
	$owner = make_user('MasOwner');
	$owner_id = intval($owner->key);
	// A protected mailbox's member needs a vault to seal to.
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $owner_id);
	$vault->set('uev_public_key', (new SealedBox())->generateKeypair()['public']);
	$vault->set('uev_salt', SealedBox::b64url(random_bytes(16)));
	$vault->save();
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', intval($vault->key));
	$job = PipelineJobRegistry::get('email_triage');

	section('A mailbox sealed at a level of its own, on a Standard domain whose switch is on');

	$plain = mas_domain(InboundEmailDomain::LEVEL_STANDARD, true, true);
	list($own, $own_addr) = mas_alias($plain, 'own', $owner_id, InboundEmailDomain::LEVEL_PRIVATE);
	MailboxAliasConfig::clearPostureCache();
	check(MailboxAliasConfig::securityLevelForAddress($own_addr) === 'private', 'its level is its own: private',
		var_export(MailboxAliasConfig::securityLevelForAddress($own_addr), true));
	check(MailboxAliasConfig::isSealedAtRest($own_addr), 'it reads as sealed at rest');
	check($own->ai_switch_is_own(), 'its AI switch is its own');
	check(!MailboxAliasConfig::aiProcessingAllowed($own_addr), 'AI may not read it: its own switch is off, the domain\'s on does not count');
	check(EmailJobCandidates::requiredVaultScope(array('mailbox_aliases' => array($own_addr))) === UserEncryptionVault::SCOPE_USER,
		'a recipe on it needs the owner\'s window');
	check(!in_array(intval($own->key), EmailJobCandidates::readableAliasIds(array('mailbox_aliases' => array($own_addr)),
		$owner_id, PipelineJobInterface::POSTURE_STANDARD), true), 'and a scheduled (standard) run never selects it');

	$off = MailboxAliasConfig::aiOffSwitch($own_addr);
	check($off !== null && $off['switch'] === 'mailbox', 'the switch keeping AI off is the mailbox\'s', json_encode($off));
	check($off !== null && strpos((string)$off['url'], 'admin_mailbox_imap_edit') !== false
		&& strpos((string)$off['url'], 'alias_id=' . intval($own->key)) !== false, 'and it links to that mailbox\'s editor', json_encode($off));
	$msg = (string)mas_refusal($job, $own_addr, $owner_id);
	check(strpos($msg, "this mailbox's mail") !== false, 'saving a recipe on it is refused, naming the mailbox\'s switch', $msg);
	$notice = $job->contextNotice(array('mailbox' => $own_addr), 10);
	check($notice !== null && strpos($notice['text'], $own_addr) !== false && strpos((string)$notice['url'], 'admin_mailbox_imap_edit') !== false,
		'the AI panel names the mailbox and links an admin to its editor', json_encode($notice));
	$notice = $job->contextNotice(array('mailbox' => $own_addr), 0);
	check($notice !== null && $notice['url'] === null, 'and gives a member no link', json_encode($notice));
	check(MailboxDeviceAi::consentRefusal($owner_id, intval($own->key)) === 'AI is turned off for this mailbox.',
		'on-device AI is refused, naming the mailbox', (string)MailboxDeviceAi::consentRefusal($owner_id, intval($own->key)));

	$own->set('iea_ai_processing_enabled', true);
	$own->save();
	MailboxAliasConfig::clearPostureCache();
	check(MailboxAliasConfig::aiProcessingAllowed($own_addr), 'its own switch on: AI may read it');
	check(MailboxAliasConfig::aiOffSwitch($own_addr) === null, 'and nothing is named as off');
	check(mas_refusal($job, $own_addr, $owner_id) === null, 'and a recipe on it saves');

	$plain->set('ied_ai_processing_enabled', false);
	$plain->save();
	MailboxAliasConfig::clearPostureCache();
	check(MailboxAliasConfig::aiProcessingAllowed($own_addr), 'the domain\'s switch turned off does not reach it either');

	section('Lowering a mailbox clears its own switch');

	(new MailboxAliasLevel($plain, new InboundEmailAlias(intval($own->key), TRUE), $owner_id))->flip(InboundEmailDomain::LEVEL_STANDARD);
	$lowered = new InboundEmailAlias(intval($own->key), TRUE);
	check($lowered->security_level() === 'standard' && !(bool)$lowered->get('iea_ai_processing_enabled'),
		'a flip to Standard clears the switch, so a later raise starts from off and asks again');

	section('A mailbox inheriting a Private domain answers with the domain\'s switch');

	$sealed = mas_domain(InboundEmailDomain::LEVEL_PRIVATE, false);
	list($inh, $inh_addr) = mas_alias($sealed, 'inh', $owner_id, null, true);
	MailboxAliasConfig::clearPostureCache();
	check(MailboxAliasConfig::isSealedAtRest($inh_addr), 'it reads as sealed');
	check(!$inh->ai_switch_is_own(), 'its switch is the domain\'s');
	check(!MailboxAliasConfig::aiProcessingAllowed($inh_addr), 'domain off: AI may not read it, its own column ignored');
	$off = MailboxAliasConfig::aiOffSwitch($inh_addr);
	check($off !== null && $off['switch'] === 'domain' && strpos((string)$off['url'], 'admin_mailbox_domains') !== false,
		'the switch named is the domain\'s', json_encode($off));
	$msg = (string)mas_refusal($job, $inh_addr, $owner_id);
	check(strpos($msg, (string)$sealed->get('ied_domain')) !== false, 'the recipe refusal names the domain', $msg);
	check(MailboxDeviceAi::consentRefusal($owner_id, intval($inh->key)) === 'AI is turned off for this mailbox\'s domain.',
		'on-device AI is refused, naming the domain');
	$sealed->set('ied_ai_processing_enabled', true);
	$sealed->save();
	MailboxAliasConfig::clearPostureCache();
	check(MailboxAliasConfig::aiProcessingAllowed($inh_addr), 'domain on: AI may read it');

	section('A Standard mailbox on a Private domain');

	list($std, $std_addr) = mas_alias($sealed, 'std', $owner_id, InboundEmailDomain::LEVEL_STANDARD);
	$sealed->set('ied_ai_processing_enabled', false);
	$sealed->save();
	MailboxAliasConfig::clearPostureCache();
	check(MailboxAliasConfig::securityLevelForAddress($std_addr) === 'standard', 'its level is its own: standard');
	check(!MailboxAliasConfig::isSealedAtRest($std_addr), 'it does not read as sealed');
	check(MailboxAliasConfig::aiProcessingAllowed($std_addr), 'mail stored ready to read needs no consent');

	section('An address that resolves to nothing');

	$nobody = 'nobody-' . bin2hex(random_bytes(3)) . '@' . $plain->get('ied_domain');
	check(MailboxAliasConfig::securityLevelForAddress($nobody) === null, 'no level');
	check(!MailboxAliasConfig::aiProcessingAllowed($nobody), 'AI may not read it');
	check(MailboxAliasConfig::aiOffSwitch($nobody) === null, 'and no switch is named');
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
