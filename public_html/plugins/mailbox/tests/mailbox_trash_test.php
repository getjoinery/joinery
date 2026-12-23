<?php
/** @joinery-test
 * name: mailbox_trash
 * tier: db
 * env: dev-only
 * needs: []
 * alone: true   # the retention sweep it runs removes the search files in /dev/shm that no open window holds, another suite's too
 */
/**
 * The Trash folder (specs/mailbox_trash_folder.md): discarded mail is visible in
 * exactly one view, only two actions can reach it, and a timed purge reclaims
 * everything it owns.
 *
 * Covers:
 *  - the Trash scope: a trashed thread leaves Inbox / All Mail / Spam and appears
 *    in Trash, per mailbox and never across a grant boundary
 *  - the mutation pin: read/star/archive/spam/label all refuse a trashed row, so
 *    a future refactor cannot quietly parameterise iem_delete_time IS NULL away
 *  - restore: the message returns with read, star, archive and label state intact
 *  - getThread: opens under the Trash scope, refused under the read scope
 *  - purge: the row, the attachment File and the refold queue entry
 *  - order and dates: Trash is newest-first with no unread section, rows show
 *    their received date, and the view reports the retention window
 *  - a sealed (relay-sealed, pending-parse) message purges with no unlock window
 *  - the retention rule: the declared policy, the window, and 0 = never purge
 *  - the search index holds trashed mail and the read scope decides (Change 2a),
 *    including the restore-then-search regression that change exists to fix
 *
 * Search visibility is asserted at both layers rather than through one path: the
 * sealed half against MailboxIndex directly (what the index contains), the
 * unsealed half through listThreads (what a scope returns). The intersection of
 * the two is the same code either way, so this covers the sealed mailbox without
 * needing an unlock window.
 *
 * Run: php plugins/mailbox/tests/mailbox_trash_test.php
 *
 * @version 1.2 - Trash order and dates replace purge dates (rows carry no purge_time)
 * @version 1.1 - the second window on this table: unmatched-mail retention
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_mailbox_search_index_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxViewer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxIndex.php'));

$db = DbConnector::get_instance()->get_db_link();

// Retention is read from the setting, so pin it for the whole run (in-memory only).
// Both of this table's windows are pinned: the sweep runs every rule, so leaving
// the unmatched window at its default would let this test's result depend on it.
harness_set_setting_mem('mailbox_trash_retention_days', '30');
harness_set_setting_mem('mailbox_unmatched_retention_days', '90');

// ---- fixtures ------------------------------------------------------------
$owner = make_user('TrashOwner', 5);
$other = make_user('TrashOther', 5);
$owner_id = (int)$owner->key;
$other_id = (int)$other->key;

$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'trash-' . bin2hex(random_bytes(4)) . '.example');
$domain->set('ied_is_enabled', true);
$domain->set('ied_owner_usr_user_id', $owner_id);
$domain->save();
$domain_id = (int)$domain->key;
harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', $domain_id);

$make_alias = function ($local) use ($domain_id) {
	$a = new InboundEmailAlias(NULL);
	$a->set('iea_ied_inbound_email_domain_id', $domain_id);
	$a->set('iea_alias', $local);
	$a->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$a->set('iea_is_enabled', true);
	$a->prepare();
	$a->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$a->key);
	return (int)$a->key;
};
$mine_alias  = $make_alias('mine');
$theirs_alias = $make_alias('theirs');

$grant = function ($alias_id, $user_id) {
	$g = new InboundEmailMailboxGrant(NULL);
	$g->set('ieg_iea_inbound_email_alias_id', $alias_id);
	$g->set('ieg_usr_user_id', $user_id);
	$g->save();
	harness_register_row('ieg_inbound_email_mailbox_grants', 'ieg_inbound_email_mailbox_grant_id', (int)$g->key);
};
$grant($mine_alias, $owner_id);
$grant($theirs_alias, $other_id);

$make_msg = function ($alias_id, $thread_key, $subject, $body, $spam = false) use ($domain_id) {
	$m = new InboundEmailMessage(NULL);
	$m->set('iem_ied_inbound_email_domain_id', $domain_id);
	$m->set('iem_iea_inbound_email_alias_id', $alias_id);
	$m->set('iem_sender', 'sender@example.com');
	$m->set('iem_recipient', 'mine@example.com');
	$m->set('iem_subject', $subject);
	$m->set('iem_body_plain', $body);
	$m->set('iem_body_html', '');
	$m->set('iem_thread_key', $thread_key);
	$m->set('iem_message_id_header', 'trash-' . bin2hex(random_bytes(8)) . '@example.com');
	$m->set('iem_received_time', gmdate('Y-m-d H:i:s'));
	if ($spam) { $m->set('iem_spam_verdict', InboundEmailMessage::SPAM_VERDICT_SPAM); }
	$m->save();
	harness_register_model('InboundEmailMessage', (int)$m->key);
	return (int)$m->key;
};

$viewer = MailboxViewer::forUser($owner_id, 5);
$svc = new MailboxService($viewer);
$other_svc = new MailboxService(MailboxViewer::forUser($other_id, 5));

$keys = function ($result) {
	$out = array();
	foreach ($result['threads'] as $t) { $out[] = $t['thread_key']; }
	return $out;
};
$col = function ($id, $column) use ($db) {
	$q = $db->prepare("SELECT $column FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?");
	$q->execute(array($id));
	$v = $q->fetchColumn();
	return $v === false ? null : $v;
};
$is_true = function ($v) { return ($v === true || $v === 't' || $v === 'true' || $v === '1' || $v === 1); };
$row_exists = function ($id) use ($db) {
	$q = $db->prepare('SELECT 1 FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
	$q->execute(array($id));
	return (bool)$q->fetchColumn();
};

// ---- the trash scope -----------------------------------------------------
section('the Trash scope');

$m_keep  = $make_msg($mine_alias, '<keep@x>', 'Keep me', 'keepbody');
$m_trash = $make_msg($mine_alias, '<gone@x>', 'Throw me away', 'gonebody');
$m_spam  = $make_msg($mine_alias, '<spam@x>', 'Cheap pills', 'spambody', true);

check(count($keys($svc->listThreads($mine_alias, array('trash' => true)))) === 0,
	'Trash starts empty');

$svc->softDelete(array($m_trash));

$inbox = $keys($svc->listThreads($mine_alias, array('inbox' => true)));
check(in_array('<keep@x>', $inbox, true) && !in_array('<gone@x>', $inbox, true),
	'a trashed thread leaves the Inbox view', json_encode($inbox));
$all = $keys($svc->listThreads($mine_alias, array()));
check(!in_array('<gone@x>', $all, true), 'a trashed thread leaves All Mail', json_encode($all));
$spam_view = $keys($svc->listThreads($mine_alias, array('spam' => true)));
check(!in_array('<gone@x>', $spam_view, true), 'a trashed thread leaves the Spam view', json_encode($spam_view));

$trash = $keys($svc->listThreads($mine_alias, array('trash' => true)));
check($trash === array('<gone@x>'), 'the Trash view shows exactly the trashed thread', json_encode($trash));

// Spam-judged mail that gets trashed belongs to Trash, not to both.
$svc->softDelete(array($m_spam));
$trash = $keys($svc->listThreads($mine_alias, array('trash' => true)));
check(in_array('<spam@x>', $trash, true), 'Trash holds spam-judged mail too', json_encode($trash));
check(!in_array('<spam@x>', $keys($svc->listThreads($mine_alias, array('spam' => true))), true),
	'trashed spam has left the Spam view');
$svc->restoreFromTrash(array($m_spam));

// Across a grant boundary.
check(count($keys($other_svc->listThreads(null, array('trash' => true)))) === 0,
	'another mailbox holder sees none of it in their Trash');
check($other_svc->restoreFromTrash(array($m_trash)) === 0, 'they cannot restore it');
check($other_svc->purgeFromTrash(array($m_trash)) === 0, 'they cannot purge it');
check($row_exists($m_trash), 'the message survived both out-of-scope attempts');

// All-access sees it in the all-mail Trash, the way it sees the all-mail Spam.
$super = new MailboxService(MailboxViewer::confirmedForTest(0, 10));
check(in_array('<gone@x>', $keys($super->listThreads(null, array('trash' => true))), true),
	'a superadmin All mail Trash includes it');
check(count($keys($super->listThreads(MailboxService::UNMATCHED, array('trash' => true)))) === 0,
	'the Unmatched Trash holds no alias-matched mail');

// ---- the mutation pin ----------------------------------------------------
section('every other mutation refuses a trashed row');

$label = InboundEmailLabel::findOrCreate((int)$mine_alias, 'TrashTestLabel-' . bin2hex(random_bytes(3)));
harness_register_row('ilb_inbound_email_labels', 'ilb_inbound_email_label_id', (int)$label->key);

check($svc->markRead(array($m_trash), true) === 0, 'markRead refuses it');
check($svc->setStarred(array($m_trash), true) === 0, 'setStarred refuses it');
check($svc->setArchived(array($m_trash), true) === 0, 'setArchived refuses it');
check($svc->setSpamVerdict(array($m_trash), InboundEmailMessage::SPAM_VERDICT_SPAM) === 0,
	'setSpamVerdict refuses it');
check($svc->setMembership(array($m_trash), (int)$label->key, true) === 0, 'setMembership refuses it');
check($svc->softDelete(array($m_trash)) === 0, 'a second trash is a no-op');
check(!$is_true($col($m_trash, 'iem_is_read')) && !$is_true($col($m_trash, 'iem_is_starred')),
	'none of them left a mark on the row');

// ---- getThread -----------------------------------------------------------
section('getThread scope');
check(count($svc->getThread($mine_alias, '<gone@x>')) === 0,
	'the read scope cannot open a trashed conversation');
check(count($svc->getThread($mine_alias, '<gone@x>', true)) === 1,
	'the Trash scope opens it');
check(count($svc->messageIdsInThread($mine_alias, '<gone@x>')) === 0
	&& count($svc->messageIdsInThread($mine_alias, '<gone@x>', true)) === 1,
	'messageIdsInThread expands it under the Trash scope only');

// ---- restore -------------------------------------------------------------
section('restore');

// State to survive the round trip: read, starred, archived, and a label.
$m_state = $make_msg($mine_alias, '<state@x>', 'Stateful', 'statebody');
$svc->markRead(array($m_state), true);
$svc->setStarred(array($m_state), true);
$svc->setArchived(array($m_state), true);
$svc->setMembership(array($m_state), (int)$label->key, true);
$svc->softDelete(array($m_state));
check($svc->restoreFromTrash(array($m_state)) === 1, 'restore reports the row');
check($col($m_state, 'iem_delete_time') === null, 'the delete time is cleared');
check($is_true($col($m_state, 'iem_is_read')) && $is_true($col($m_state, 'iem_is_starred'))
	&& $is_true($col($m_state, 'iem_is_archived')),
	'read, star and archive state survived the round trip');
check(in_array((int)$label->key, $svc->threadFolderIds($mine_alias, '<state@x>'), true),
	'label membership survived the round trip');
check(in_array('<state@x>', $keys($svc->listThreads($mine_alias, array())), true),
	'the message is back in All Mail');
check(count($keys($svc->listThreads($mine_alias, array('trash' => true)))) === 1,
	'and out of Trash');

// ---- order and dates -----------------------------------------------------
// Trash is newest-first by received date, never sectioned by unread: 370 unread
// discards once buried every read message someone had just deleted. Each row's
// date is its received date, as in every other list.
section('Trash order and dates');

$m_old_unread = $make_msg($mine_alias, '<old-unread@x>', 'Old unread', 'oldunreadbody');
$m_new_read = $make_msg($mine_alias, '<new-read@x>', 'New read', 'newreadbody');
$old_time = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
$new_time = gmdate('Y-m-d H:i:s', time() - 3600);
InboundEmailMessage::updateColumns($m_old_unread, array('iem_received_time' => $old_time));
InboundEmailMessage::updateColumns($m_new_read, array('iem_received_time' => $new_time));
$svc->markRead(array($m_new_read), true);
$svc->softDelete(array($m_old_unread, $m_new_read));

$listed = $svc->listThreads($mine_alias, array('trash' => true));
check($keys($listed) === array('<gone@x>', '<new-read@x>', '<old-unread@x>'),
	'newest first, the read message above the older unread one', json_encode($keys($listed)));
$by_key = array();
foreach ($listed['threads'] as $t) { $by_key[$t['thread_key']] = $t; }
check(strpos((string)($by_key['<new-read@x>']['latest_time'] ?? ''), $new_time) === 0,
	'a row carries its received date', json_encode($by_key['<new-read@x>']['latest_time'] ?? null));
check(!array_key_exists('purge_time', $by_key['<new-read@x>'] ?? array()), 'and no purge date');
check(count(array_unique(array_column($listed['threads'], 'section'))) === 1,
	'one section: nothing is grouped by unread or starred',
	json_encode(array_column($listed['threads'], 'section')));
check($listed['trash_retention_days'] === 30, 'the view reports the window');
check(!isset($svc->listThreads($mine_alias, array())['trash_retention_days']),
	'no other view reports one');
harness_set_setting_mem('mailbox_trash_retention_days', '0');
check($svc->listThreads($mine_alias, array('trash' => true))['trash_retention_days'] === 0,
	'retention 0 reports 0');
harness_set_setting_mem('mailbox_trash_retention_days', '30');
$svc->purgeFromTrash(array($m_old_unread, $m_new_read));

// ---- purge reclaims ------------------------------------------------------
section('delete forever reclaims');

$m_att = $make_msg($mine_alias, '<att@x>', 'With a file', 'attbody');
$file = File::createFromBytes('trash test bytes', 'trash.txt', 'text/plain', $owner_id,
	array('fil_private' => true, 'fil_source' => AttachmentByteCustody::FILE_SOURCE));
$file_id = (int)$file->key;
$db->prepare("INSERT INTO ima_inbound_message_attachments
	(ima_iem_inbound_email_message_id, ima_filename, ima_content_type, ima_size_bytes,
	 ima_is_inline, ima_fil_file_id)
	VALUES (?, ?, ?, ?, 'f', ?)")
	->execute(array($m_att, 'trash.txt', 'text/plain', 16, $file_id));

// An index row for the owner, so the purge has somewhere to queue the refold.
$bk = InboundMailboxSearchIndex::loadOrCreateForUser($owner_id);
harness_register_row('imi_inbound_mailbox_search_index', 'imi_inbound_mailbox_search_index_id', (int)$bk->key);
$bk->set('imi_refold_ids', null);
$bk->save();

$svc->softDelete(array($m_att));
check($svc->purgeFromTrash(array($m_att)) === 1, 'purge reports the message');
check(!$row_exists($m_att), 'the message row is gone');
$att_left = $db->prepare('SELECT COUNT(*) FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ?');
$att_left->execute(array($m_att));
check((int)$att_left->fetchColumn() === 0, 'the attachment manifest row is gone');
$fil_left = $db->prepare('SELECT COUNT(*) FROM fil_files WHERE fil_file_id = ?');
$fil_left->execute(array($file_id));
check((int)$fil_left->fetchColumn() === 0, 'the attachment File is gone (bytes reclaimed)');
$queued = json_decode((string)InboundMailboxSearchIndex::loadOrCreateForUser($owner_id)->get('imi_refold_ids'), true);
check(is_array($queued) && in_array($m_att, array_map('intval', $queued), true),
	'the purged id was queued for refold', json_encode($queued));

// ---- a sealed mailbox purges locked -------------------------------------
section('a sealed message purges with the vault locked');

$box = new SealedBox();
$kp = $box->generateKeypair();
$vault = new UserEncryptionVault(NULL);
$vault->set('uev_usr_user_id', $owner_id);
$vault->set('uev_scope', UserEncryptionVault::SCOPE_USER);
$vault->set('uev_custody', UserEncryptionVault::CUSTODY_SERVER);
$vault->set('uev_public_key', $kp['public']);
$vault->set('uev_salt', $box->generateSalt());
$vault->set('uev_key_generation', 1);
$vault->save();
harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$vault->key);

$m_sealed = $make_msg($mine_alias, '<sealed@x>', 'subject', 'plain');
InboundEmailMessage::sealAndPersistContent($m_sealed, $vault, 'sender@example.com',
	'mine@example.com', 'Sealed subject', 'sealed body text', '<p>sealed body text</p>');
check($is_true($col($m_sealed, 'iem_content_sealed')), 'the message is sealed at rest');
check(VaultUnlock::secretKey($owner_id) === null, 'no unlock window is open');

$svc->softDelete(array($m_sealed));
$purged_sealed = 0;
try {
	$purged_sealed = $svc->purgeFromTrash(array($m_sealed));
} catch (\Throwable $e) {
	check(false, 'purging a sealed message threw', $e->getMessage());
}
check($purged_sealed === 1 && !$row_exists($m_sealed),
	'a sealed message purges with no vault window — permanent_delete never reads plaintext');

// ---- the search index holds everything ----------------------------------
section('the index holds trashed mail; the scope decides');

if (!is_dir(MailboxIndex::SHM_DIR)) {
	harness_skip('index coverage', MailboxIndex::SHM_DIR . ' unavailable');
} else {
	$idx = new MailboxIndex();
	$idx->wipe($owner_id);
	InboundMailboxSearchIndex::loadOrCreateForUser($owner_id)->set('imi_fts_high_water', 0);

	// The regression Change 2a exists for: a message trashed BEFORE its first fold,
	// then restored. The watermark advances past every row the pass saw, so a fold
	// that skipped trashed rows could never come back for this one.
	$m_early = $make_msg($mine_alias, '<early@x>', 'Early', 'earlykeyword');
	$svc->softDelete(array($m_early));
	$m_later = $make_msg($mine_alias, '<later@x>', 'Later', 'laterkeyword');

	$idx->rebuild($owner_id);
	check($idx->search($owner_id, 'laterkeyword') === array($m_later),
		'an ordinary message is indexed');
	check($idx->search($owner_id, 'earlykeyword') === array($m_early),
		'a message trashed before its first fold is indexed too',
		json_encode($idx->search($owner_id, 'earlykeyword')));

	$hw = (int)InboundMailboxSearchIndex::loadOrCreateForUser($owner_id)->get('imi_fts_high_water');
	check($hw >= $m_later, 'the watermark advanced past both', "hw=$hw later=$m_later");

	$svc->restoreFromTrash(array($m_early));
	$idx->fold($owner_id, vault_fixture_dummy_key());
	check($idx->search($owner_id, 'earlykeyword') === array($m_early),
		'restore-then-search finds it, with no index bookkeeping at all');

	// Read scope still decides what a search returns, on the Postgres path.
	$svc->softDelete(array($m_early));
	$found_inbox = $keys($svc->listThreads($mine_alias, array('q' => 'earlykeyword', 'inbox' => true)));
	check(!in_array('<early@x>', $found_inbox, true),
		'searching the Inbox never returns trashed mail', json_encode($found_inbox));
	$found_all = $keys($svc->listThreads($mine_alias, array('q' => 'earlykeyword')));
	check(!in_array('<early@x>', $found_all, true), 'nor does searching All Mail', json_encode($found_all));
	$found_trash = $keys($svc->listThreads($mine_alias, array('q' => 'earlykeyword', 'trash' => true)));
	check($found_trash === array('<early@x>'), 'searching inside Trash finds it', json_encode($found_trash));

	// Purge prunes because the row is gone, not because a flag says so.
	$svc->purgeFromTrash(array($m_early));
	$idx->fold($owner_id, vault_fixture_dummy_key());
	check($idx->search($owner_id, 'earlykeyword') === array(),
		'the purged message left the index at the next fold',
		json_encode($idx->search($owner_id, 'earlykeyword')));

	$idx->wipe($owner_id);
}

// ---- the retention rule --------------------------------------------------
// Trash purging is declared as InboundEmailMessage::$retention_policy and run by
// the platform's daily Retention Sweep. The window is the setting the mail
// reader already shows members as each message's purge date.
section('Trash retention rule');

// The class declares a LIST of windows — Trash is one of them, unmatched mail is
// the other. Pick this rule out by key rather than assuming a position, so adding
// a third window later cannot silently repoint these assertions at it.
$policies = array();
foreach (InboundEmailMessage::$retention_policy as $p) { $policies[$p['key']] = $p; }
check(count($policies) >= 2,
	'the class declares more than one retention window', implode(', ', array_keys($policies)));

$policy = $policies['trash'] ?? array();
check(($policy['window_setting'] ?? null) === 'mailbox_trash_retention_days',
	'the rule reads the same setting the reader shows members', json_encode($policy));
check(is_callable(array('InboundEmailMessage', $policy['purge_method'] ?? '')),
	'the declared purge method exists on the class');

$old_one = $make_msg($mine_alias, '<old1@x>', 'Old one', 'oldbody1');
$old_two = $make_msg($mine_alias, '<old2@x>', 'Old two', 'oldbody2');
$recent  = $make_msg($mine_alias, '<recent@x>', 'Recent', 'recentbody');
$svc->softDelete(array($old_one, $old_two, $recent));
$db->exec("UPDATE iem_inbound_email_messages
	SET iem_delete_time = now() - interval '40 days'
	WHERE iem_inbound_email_message_id IN ($old_one, $old_two)");

// A window of 0 means never purge. The sweep enforces that by not calling the
// rule at all, so the guarantee is tested where it lives.
harness_set_setting_mem('mailbox_trash_retention_days', '0');
require_once(PathHelper::getIncludePath('tasks/RetentionSweep.php'));
$sweep = new RetentionSweep();
$sweep->run(array());
check($row_exists($old_one) && $row_exists($old_two),
	'a window of 0 means never purge — the sweep skips the rule entirely');

harness_set_setting_mem('mailbox_trash_retention_days', '30');
$res = InboundEmailMessage::purgeExpiredTrash(30);
check(isset($res['removed']) && isset($res['message']),
	'the purge method returns the removed/message contract', json_encode($res));
// The purge is site-wide and other suites share this database, so the count is
// read from this test's own ids, never from the total.
$went = array_map('intval', $res['ids'] ?? array());
check(in_array($old_one, $went, true) && in_array($old_two, $went, true) && !in_array($recent, $went, true),
	'both past-window messages were counted, and the recent one was not', json_encode($res));
check((int)$res['removed'] === count($went) && (int)$res['removed'] >= 2,
	'the count is the number of ids that went', json_encode($res));
check(!$row_exists($old_one) && !$row_exists($old_two), 'both past-window messages are gone');
check($row_exists($recent), 'a message trashed today is untouched');

// ---- unmatched mail ------------------------------------------------------
// The second window on this table. Mail stored for an address no alias claims
// sits in no mailbox, so nobody ever trashes it and the window above never sees
// it. Before this rule existed nothing removed it at all.
section('Unmatched-mail retention rule');

$policy_u = $policies['unmatched'] ?? array();
check(($policy_u['window_setting'] ?? null) === 'mailbox_unmatched_retention_days',
	'the unmatched rule has its own window setting', json_encode($policy_u));
check(($policy_u['window_setting'] ?? null) !== ($policy['window_setting'] ?? null),
	'the two windows are genuinely separate settings');
check(is_callable(array('InboundEmailMessage', $policy_u['purge_method'] ?? '')),
	'the declared unmatched purge method exists on the class');

$unm_old    = $make_msg(NULL, '<unm-old@x>', 'Unmatched old', 'unmatchedbody1');
$unm_recent = $make_msg(NULL, '<unm-new@x>', 'Unmatched recent', 'unmatchedbody2');
$claimed    = $make_msg($mine_alias, '<claimed@x>', 'Claimed old', 'claimedbody');
$db->exec("UPDATE iem_inbound_email_messages
	SET iem_received_time = now() - interval '120 days'
	WHERE iem_inbound_email_message_id IN ($unm_old, $claimed)");

// The exclusions that make this rule safe, asserted before the purge that would
// otherwise hide them: an outbound row and a pending-parse row can both carry a
// NULL alias without being unmatched arriving mail.
$unm_outbound = $make_msg(NULL, '<unm-out@x>', 'Outbound', 'outboundbody');
$unm_pending  = $make_msg(NULL, '<unm-pend@x>', 'Pending', 'pendingbody');
$db->exec("UPDATE iem_inbound_email_messages
	SET iem_received_time = now() - interval '120 days', iem_direction = 'outbound'
	WHERE iem_inbound_email_message_id = $unm_outbound");
$db->exec("UPDATE iem_inbound_email_messages
	SET iem_received_time = now() - interval '120 days', iem_pending_parse = true
	WHERE iem_inbound_email_message_id = $unm_pending");

// 0 means never purge, enforced by the sweep skipping the rule — same guarantee
// as Trash, asserted through the same path.
harness_set_setting_mem('mailbox_unmatched_retention_days', '0');
$sweep->run(array());
check($row_exists($unm_old),
	'a window of 0 means never purge — 120-day-old unmatched mail survives');

harness_set_setting_mem('mailbox_unmatched_retention_days', '90');
$res_u = InboundEmailMessage::purgeExpiredUnmatched(90);
check(isset($res_u['removed']) && isset($res_u['message']),
	'the unmatched purge returns the removed/message contract', json_encode($res_u));
$went_u = array_map('intval', $res_u['ids'] ?? array());
check(array_values(array_intersect($went_u, array($unm_old, $unm_recent, $claimed, $unm_outbound, $unm_pending))) === array($unm_old),
	'of this test\'s rows, exactly the one past-window unmatched row went', json_encode($res_u));
check(!$row_exists($unm_old), 'unmatched mail past the window is gone');
check($row_exists($unm_recent), 'unmatched mail inside the window is untouched');
check($row_exists($claimed),
	'a 120-day-old message in a real mailbox is untouched — this window is not a mail expiry');
check($row_exists($unm_outbound),
	'an outbound NULL-alias row is not unmatched arriving mail and survives');
check($row_exists($unm_pending),
	'a pending-parse row still on its way to a mailbox survives');

// Trashed unmatched mail belongs to the Trash clock, not this one. Its window is
// 30 here and the row was trashed today, so this rule must leave it for Trash.
$unm_trashed = $make_msg(NULL, '<unm-trash@x>', 'Unmatched trashed', 'unmtrashbody');
$db->exec("UPDATE iem_inbound_email_messages
	SET iem_received_time = now() - interval '120 days', iem_delete_time = now()
	WHERE iem_inbound_email_message_id = $unm_trashed");
InboundEmailMessage::purgeExpiredUnmatched(90);
check($row_exists($unm_trashed),
	'already-trashed unmatched mail is left to the Trash window and its own clock');

harness_finish();
