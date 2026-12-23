<?php
/** @joinery-test
 * name: mailbox_imap_edit_second_factor
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/mailbox/logic/admin_mailbox_imap_edit_logic.php, public_html/includes/ProtectionLevelChange.php]
 */
/**
 * An IMAP account with no mailbox of its own yet, saved in the editor under a
 * username that names a mailbox already there, changes THAT mailbox: making it
 * Private in the same save asks an admin who has a second factor for it first.
 * Where the username names no mailbox, the save makes one, and its level is a
 * first choice, which asks nothing.
 *
 * Each case runs in a transaction that is rolled back.
 *
 * Run: php tests/run.php db --filter=mailbox_imap_edit_second_factor
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
require_once(PathHelper::getIncludePath('tests/lib/logic.php'));
// The session starts before harness_boot(), which may print and so make a later
// session_start() impossible on the CLI.
$has_session = vault_ensure_session();
harness_boot();

$db = DbConnector::get_instance()->get_db_link();
harness_set_setting_mem('passkeys_enabled', '1');

/** An admin with a second factor and a vault, so only the confirmation can stand in the way. */
function ies_admin(): User {
	$admin = make_user('IesAdmin', 10);
	vault_fixture_server_vault(intval($admin->key));
	$admin->enable_totp('JBSWY3DPEHPK3PXP');
	return $admin;
}

function ies_domain(): InboundEmailDomain {
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'harnesstest-ies-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_is_imap_source', true);
	$domain->save();
	$domain->load();
	return $domain;
}

/** An account no mailbox is bound to. */
function ies_account(InboundEmailDomain $domain, string $local): InboundImapAccount {
	$account = new InboundImapAccount(NULL);
	$account->set('iia_label', 'Unbound');
	$account->set('iia_provider_key', 'imap_generic');
	$account->set('iia_imap_host', 'imap.test');
	$account->set('iia_username', $local . '@' . $domain->get('ied_domain'));
	$account->prepare();
	$account->save();
	return new InboundImapAccount(intval($account->key), TRUE);
}

function ies_mailbox(InboundEmailDomain $domain, string $local, int $holder_id): InboundEmailAlias {
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', intval($domain->key));
	$alias->set('iea_alias', $local);
	$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$alias->set('iea_is_enabled', true);
	$alias->prepare();
	$alias->save();
	$alias->load();
	InboundEmailMailboxGrant::sync_for_alias(intval($alias->key), array($holder_id));
	return $alias;
}

/** Post the editor's save of $account under $domain, choosing Private, as $admin. */
function ies_save(InboundEmailDomain $domain, InboundImapAccount $account, User $admin): LogicResult {
	$session = SessionControl::get_instance();
	$session->set_api_user($admin->key);
	try {
		return harness_call_logic('plugins/mailbox/logic/admin_mailbox_imap_edit_logic.php', 'admin_mailbox_imap_edit_logic', array(
			'_submitted'                => '1',
			'domain_id'                 => intval($domain->key),
			'edit_primary_key_value'    => intval($account->key),
			'iia_provider_key'          => 'imap_generic',
			'iia_label'                 => $account->get('iia_label'),
			'iia_username'              => $account->get('iia_username'),
			'iia_imap_host'             => 'imap.test',
			'iia_imap_port'             => 993,
			'iia_imap_encryption'       => 'ssl',
			'iia_imap_folder'           => 'INBOX',
			'iia_poll_interval_seconds' => 300,
			'iia_sync_mode'             => InboundImapAccount::SYNC_OFF,
			'iea_security_level'        => InboundEmailDomain::LEVEL_PRIVATE,
			'users_with_access'         => array(intval($admin->key)),
		));
	} finally {
		$session->clear_api_user();
	}
}

function ies_mailbox_named(InboundEmailDomain $domain, string $local): ?InboundEmailAlias {
	return (new MultiInboundEmailAlias(array('domain_id' => intval($domain->key), 'alias' => $local, 'deleted' => false)))->first();
}

// ---------------------------------------------------------------------------
section('The username names a mailbox that is already there');

$db->beginTransaction();
try {
	$admin = ies_admin();
	$holder = make_user('IesHolder');
	$domain = ies_domain();
	$mailbox = ies_mailbox($domain, 'inbox', intval($holder->key));
	$account = ies_account($domain, 'inbox');
	check(!$account->get('iia_iea_inbound_email_alias_id'), 'the account has no mailbox before the save');

	$r = ies_save($domain, $account, $admin);
	$to = (string)$r->redirect;
	check(strpos($to, '/profile/verify-stepup?return=') === 0, 'choosing Private asks for the second factor first',
		$to . ' ' . (string)($r->data['error'] ?? ''));
	$back = rawurldecode((string)substr($to, strlen('/profile/verify-stepup?return=')));
	check(strpos($back, 'alias_id=' . intval($mailbox->key)) !== false && strpos($back, 'target_level=private') !== false,
		'and comes back to that mailbox with the choice kept', $back);
	$after = ies_mailbox_named($domain, 'inbox');
	check($after !== null && intval($after->key) === intval($mailbox->key)
		&& $after->security_level() === InboundEmailDomain::LEVEL_STANDARD, 'the mailbox is Standard as before');
	check(InboundEmailMailboxGrant::user_ids_for_alias(intval($mailbox->key)) == array(intval($holder->key)),
		'and its reader is who it was', json_encode(InboundEmailMailboxGrant::user_ids_for_alias(intval($mailbox->key))));
} finally {
	$db->rollBack();
}

// ---------------------------------------------------------------------------
section('The username names no mailbox');

$db->beginTransaction();
try {
	$admin = ies_admin();
	$domain = ies_domain();
	$r = ies_save($domain, ies_account($domain, 'fresh'), $admin);
	check(strpos((string)$r->redirect, 'verify-stepup') === false && empty($r->data['error']),
		'its first level asks for nothing', (string)$r->redirect . ' ' . (string)($r->data['error'] ?? ''));
	$made = ies_mailbox_named($domain, 'fresh');
	check($made !== null && $made->security_level() === InboundEmailDomain::LEVEL_PRIVATE, 'and the mailbox is made Private');
} finally {
	$db->rollBack();
}

harness_finish();
