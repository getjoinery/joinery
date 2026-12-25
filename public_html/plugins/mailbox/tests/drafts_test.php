<?php
/** @joinery-test
 * name: drafts
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/mailbox/logic/**.php]
 */
/**
 * Compose maturity Phase 2 — saved drafts (specs/mailbox_compose_maturity.md § Phase 2).
 *
 * Covers:
 *  - MailboxDrafts save/get/delete lifecycle; autosave creates once, then updates.
 *  - Draft state round-trip (mode/source/to/cc split restored from iem_draft_state).
 *  - Sealed drafts: save-while-locked succeeds (public-key only); locked reopen →
 *    locked:true; in-window reopen decrypts; stable-DEK reuse across saves.
 *  - Drafts excluded from every non-draft surface (listThreads, getThread,
 *    messageIdsInThread, listMailboxes counts, FTS index) and present in the Drafts
 *    view + drafts count.
 *
 * Compose maturity fix pack (specs/mailbox_compose_maturity_fix_pack.md):
 *  - Fix 1 author scoping: a co-grantee and an all-access superadmin are denied
 *    get/save-update/delete + drafts count/list; the author retains full access.
 *  - Fix 5 From-alias change persists to the draft row (alias + domain); a
 *    sealed→standard change flips iem_content_sealed off and retains iem_sealed_key.
 *  - Fix 3/7 deleteDraftAttachment (author-scoped, non-inline only), getDraft inline
 *    round-trip (content_id + signed url), and stale-inline prune on save.
 *
 * Also: a send that names a draft already sent or deleted is refused, saying which
 * (MailboxDraftRefusal), and one that names none is not.
 *
 * The live send draft-morph's attachment reuse, the sealed-window preflight
 * (Fix 2), and the refold queue (Fix 6, see drafts_fts_test.php) need a real transport
 * or an open window and are verified there / on dev with Playwright (§ Tests).
 *
 * @version 1.6 - a draft does not give back the conversation of a message its writer may not read
 * @version 1.5 - sending a draft (EmailSender::$capture, nothing leaves): it is personal mail, one request sends
 *   it at a time, and one already sent or deleted is refused with a reason code
 * @version 1.4 - a file whose upload ends after newer words were saved (words_saved)
 * @version 1.3 - the quote state round-trips (original by default, in_body when the writer edited it);
 *   buildBody adds no quote to a body that holds one
 * @version 1.2 - the sealing fixture carries a Private level; a vault-holding owner
 *   on a Standard mailbox no longer seals anything (specs/bugfix_self_addressed_send.md).
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxViewer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxDrafts.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxIndex.php'));

$db = DbConnector::get_instance()->get_db_link();

// ── Fixtures: a Standard alias + user (no vault) and a sealing alias + owner ──
// The sealing one carries a Private level of its own. A vault-holding owner is
// not what makes a mailbox seal — the MAILBOX's posture is
// (specs/bugfix_self_addressed_send.md), and drafts read it through the same
// resolver every other ingress path uses.
$std_user = make_user('DraftStd', 5);
$std_uid = (int)$std_user->key;

$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'draft-' . bin2hex(random_bytes(4)) . '.example');
$domain->set('ied_is_enabled', true);
$domain->save();
harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);

$make_alias = function ($local) use ($domain) {
	$a = new InboundEmailAlias(NULL);
	$a->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
	$a->set('iea_alias', $local);
	$a->set('iea_delivery_mode', 'store');
	$a->set('iea_is_enabled', true);
	$a->prepare();
	$a->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$a->key);
	return (int)$a->key;
};
$grant = function ($alias_id, $uid) {
	$g = new InboundEmailMailboxGrant(NULL);
	$g->set('ieg_iea_inbound_email_alias_id', $alias_id);
	$g->set('ieg_usr_user_id', $uid);
	$g->save();
	harness_register_row('ieg_inbound_email_mailbox_grants', 'ieg_inbound_email_mailbox_grant_id', (int)$g->key);
};

$std_alias = $make_alias('std');
$grant($std_alias, $std_uid);

$std_viewer = MailboxViewer::forUser($std_uid, 5);
$std_drafts = new MailboxDrafts($std_viewer);
$std_service = new MailboxService($std_viewer);

// ── Lifecycle (Standard, unsealed) ───────────────────────────────────────────
section('Draft lifecycle (unsealed)');

$res = $std_drafts->saveDraft(array(
	'alias_id' => $std_alias, 'mode' => 'reply', 'source_id' => 0,
	'to' => 'alice@x.com', 'cc' => 'carol@x.com', 'bcc' => 'secret@x.com',
	'subject' => 'Draft one', 'body_html' => '<p>Hello <b>there</b></p>',
));
$did = intval($res['draft_id']);
check($did > 0, 'saveDraft created a draft and returned an id', json_encode($res));

$row = new InboundEmailMessage($did, TRUE);
check($row->get('iem_direction') === 'draft', 'row stored with direction=draft');
check($row->get('iem_message_id_header') === null, 'draft has no Message-ID header');

$got = $std_drafts->getDraft($did);
check($got['to'] === 'alice@x.com' && $got['cc'] === 'carol@x.com', 'draft_get restores To/Cc split from draft_state', json_encode(array($got['to'], $got['cc'])));
check($got['bcc'] === 'secret@x.com', 'draft_get restores Bcc');
check($got['mode'] === 'reply', 'draft_get restores mode');
check(strpos($got['body_html'], '<b>there</b>') !== false, 'draft_get restores sanitized body_html', $got['body_html']);
check($got['quote'] === 'original', 'a draft saved without a quote state reads as original: its quote is placed again on reopen');

// Autosave creates once, then updates the SAME row.
$res2 = $std_drafts->saveDraft(array(
	'alias_id' => $std_alias, 'draft_id' => $did, 'mode' => 'reply',
	'to' => 'alice@x.com', 'subject' => 'Draft one edited', 'body_html' => '<p>edited</p><blockquote>trimmed quote</blockquote>',
	'quote' => 'in_body',
));
check(intval($res2['draft_id']) === $did, 'second save with draft_id updates the same row (no new draft)');
$got2 = $std_drafts->getDraft($did);
check($got2['subject'] === 'Draft one edited', 'update persisted the new subject', $got2['subject']);
check($got2['cc'] === '', 'update cleared the removed Cc', $got2['cc']);
check($got2['quote'] === 'in_body' && strpos($got2['body_html'], 'trimmed quote') !== false,
	'a draft whose writer edited the quote keeps it in the body and says so (quote=in_body)', json_encode($got2['quote']));

// A send with quote=in_body adds nothing to the body; any other adds the original.
$build = new ReflectionMethod('MailboxSender', 'buildBody');
$sender_probe = (new ReflectionClass('MailboxSender'))->newInstanceWithoutConstructor();
$orig = array('html' => '<p>original words</p>', 'plain' => '', 'sender' => 'ann@x.com',
	'received_time' => '2026-12-01 10:00:00', 'subject' => 'S', 'recipient' => 'me@x.com', 'from_browser' => false);
check(strpos($build->invoke($sender_probe, 'reply', '<p>mine</p>', null), 'original words') === false
	&& strpos($build->invoke($sender_probe, 'forward', '<p>mine</p>', null), 'Forwarded message') === false,
	'a body that holds its quote (quote=in_body reaches buildBody as no quote) gets none added');
check(strpos($build->invoke($sender_probe, 'reply', '<p>mine</p>', $orig), 'original words') !== false,
	'an untouched quote (quote=original) is the original, added by the server');
$tz_prop = new ReflectionProperty('MailboxSender', 'quoteTimeZone');
$tz_prop->setValue($sender_probe, 'America/New_York');
$replied = $build->invoke($sender_probe, 'reply', '<p>mine</p>', $orig);
check(strpos($replied, 'On Tue, Dec 1, 2026 at 5:00 AM EST, ann@x.com wrote:') !== false,
	'the quote\'s date is the browser\'s zone, with the weekday, as the compose showed it', $replied);
check(strpos($replied, '<blockquote style="' . MailboxSender::QUOTE_STYLE . '">') !== false, 'the quote carries its bar');
$fwd = $build->invoke($sender_probe, 'forward', '<p>mine</p>', $orig + array('to' => 'me@x.com', 'cc' => 'bo@x.com'));
check(strpos($fwd, 'To: me@x.com<br>Cc: bo@x.com') !== false, 'a forward\'s header names Cc when the original had one', $fwd);

$count_before = intval($db->query("SELECT COUNT(*) FROM iem_inbound_email_messages WHERE iem_direction='draft' AND iem_iea_inbound_email_alias_id=" . $std_alias)->fetchColumn());
check($count_before === 1, 'exactly one draft row after create+update', (string)$count_before);

// ── Exclusion from every non-draft surface ───────────────────────────────────
section('Drafts excluded from normal views');

$list = $std_service->listThreads($std_alias, array(), 1, 50);
check(count($list['threads']) === 0, 'listThreads (normal) hides the draft', json_encode($list['threads']));

// Drafts are counted PER MAILBOX (each mailbox has its own Drafts folder), so the
// count is read off that mailbox's switcher entry. Returns null when the mailbox is
// absent entirely, which must not read the same as a zero count — a scoping bug that
// hid the mailbox would otherwise pass as "0 drafts".
$drafts_count_for = function (array $payload, $alias_id) {
	foreach ($payload['mailboxes'] as $m) {
		if (intval($m['alias_id']) === intval($alias_id)) { return intval($m['drafts']); }
	}
	return null;
};

$mb = $std_service->listMailboxes();
$std_box = null;
foreach ($mb['mailboxes'] as $m) { if ($m['alias_id'] === $std_alias) { $std_box = $m; } }
check($std_box !== null && intval($std_box['total']) === 0, 'listMailboxes alias total excludes drafts', json_encode($std_box['total'] ?? null));
check($drafts_count_for($mb, $std_alias) === 1, 'listMailboxes reports the mailbox drafts count', json_encode($std_box['drafts'] ?? null));

// A draft shares no thread; messageIdsInThread on its singleton key must be empty
// through the normal (non-draft) scope.
$ids = $std_service->messageIdsInThread($std_alias, 'm:' . $did);
check(count($ids) === 0, 'messageIdsInThread (normal scope) excludes the draft', json_encode($ids));
check(count($std_service->getThread($std_alias, 'm:' . $did)) === 0, 'getThread cannot open a draft as a thread');

// The Drafts view DOES show it.
$dlist = $std_service->listThreads($std_alias, array('drafts' => true), 1, 50);
check(count($dlist['threads']) === 1, 'Drafts view lists the draft');
check(intval($dlist['threads'][0]['latest_id']) === $did, 'Drafts view row carries the draft id as latest_id', json_encode($dlist['threads'][0]['latest_id'] ?? null));

// FTS index skips drafts.
$idx_ids = $db->query("SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
	WHERE iem_iea_inbound_email_alias_id = $std_alias AND iem_direction IS DISTINCT FROM 'draft'")->fetchAll(PDO::FETCH_COLUMN);
check(!in_array((string)$did, array_map('strval', $idx_ids), true), 'the FTS index candidate query excludes the draft');

// ── Delete ───────────────────────────────────────────────────────────────────
section('Draft delete');
check($std_drafts->deleteDraft($did) === true, 'deleteDraft returns true');
check(intval($db->query("SELECT COUNT(*) FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $did")->fetchColumn()) === 0, 'draft row is hard-deleted');
check(empty($std_drafts->getDraft($did)), 'draft_get on a deleted draft is empty');

// A draft outside the viewer's scope cannot be deleted.
$other_user = make_user('DraftOther', 5);
$other_did = intval($std_drafts->saveDraft(array('alias_id' => $std_alias, 'to' => 'x@y.com', 'subject' => 's', 'body_html' => '<p>x</p>'))['draft_id']);
$other_viewer = MailboxViewer::forUser((int)$other_user->key, 5); // no grant on std_alias
$other_drafts = new MailboxDrafts($other_viewer);
check($other_drafts->deleteDraft($other_did) === false, 'a non-grantee cannot delete the draft');
check(empty($other_drafts->getDraft($other_did)), 'a non-grantee cannot read the draft');
$std_drafts->deleteDraft($other_did);

// ── Sealed drafts ────────────────────────────────────────────────────────────
section('Sealed drafts');

$box = new SealedBox();
$sealed_user = make_user('DraftSealed', 5);
$suid = (int)$sealed_user->key;
$kp = $box->generateKeypair();

$vault = new UserEncryptionVault(NULL);
$vault->set('uev_usr_user_id', $suid);
$vault->set('uev_scope', UserEncryptionVault::SCOPE_USER);
$vault->set('uev_custody', UserEncryptionVault::CUSTODY_SERVER);
$vault->set('uev_public_key', $kp['public']);
$vault->set('uev_salt', $box->generateSalt());
$vault->set('uev_key_generation', 1);
$vault->save();
harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$vault->key);

$sealed_alias = $make_alias('sealed');
$grant($sealed_alias, $suid);
$sealed_row = new InboundEmailAlias($sealed_alias, TRUE);
$sealed_row->set('iea_security_level', InboundEmailDomain::LEVEL_PRIVATE);
$sealed_row->save();
$sviewer = MailboxViewer::forUser($suid, 5);
$sdrafts = new MailboxDrafts($sviewer);

// This CLI test has no browser session, so the owner's unlock window is always
// closed (VaultUnlock::secretKey → null). That is exactly the "autosave never
// blocks" and "locked reopen" surface; the in-window decrypt is exercised here by
// opening the ciphertext directly with the keypair (an open window would do the
// same unwrap). The full in-window reopen is verified on dev with Playwright.
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
$vc = new VaultCrypto();

$sres = $sdrafts->saveDraft(array(
	'alias_id' => $sealed_alias, 'mode' => 'new',
	'to' => 'bob@x.com', 'subject' => 'Sealed draft', 'body_html' => '<p>secret body</p>',
));
$sid = intval($sres['draft_id']);
check($sid > 0, 'save-while-locked succeeds (autosave never blocks)', json_encode($sres));
$srow = $db->query("SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $sid")->fetch(PDO::FETCH_ASSOC);
check(!empty($srow['iem_content_sealed']), 'sealed draft flagged content_sealed');
check($srow['iem_body_html'] !== '<p>secret body</p>' && !empty($srow['iem_draft_state']), 'body + draft_state stored as ciphertext');

// Reopen while locked (no session/window) → locked:true.
check(($sdrafts->getDraft($sid)['locked'] ?? false) === true, 'reopen while locked returns locked:true');

// The sealed content opens correctly under the owner's key + the field AD.
$dek = $vc->openItemDek($srow['iem_sealed_key'], vault_fixture_key($kp['secret']));
$body = $vc->openField($srow['iem_body_html'], $dek, InboundEmailMessage::sealAd($sid, 'iem_body_html'));
$state = json_decode($vc->openField($srow['iem_draft_state'], $dek, InboundEmailMessage::sealAd($sid, 'iem_draft_state')), true);
check(strpos($body, 'secret body') !== false, 'sealed draft body opens back to the original', $body);
check(($state['to'] ?? '') === 'bob@x.com', 'sealed draft_state opens back to the original', json_encode($state));

// A locked update with NO attachments mints a fresh DEK (still no block) and the
// new content opens under it.
$sdrafts->saveDraft(array('alias_id' => $sealed_alias, 'draft_id' => $sid, 'mode' => 'new',
	'to' => 'bob@x.com', 'subject' => 'Sealed edited', 'body_html' => '<p>secret body 2</p>'));
$srow2 = $db->query("SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $sid")->fetch(PDO::FETCH_ASSOC);
$dek2 = $vc->openItemDek($srow2['iem_sealed_key'], vault_fixture_key($kp['secret']));
$body2 = $vc->openField($srow2['iem_body_html'], $dek2, InboundEmailMessage::sealAd($sid, 'iem_body_html'));
check(strpos($body2, 'secret body 2') !== false, 'locked update re-seals the new content (opens under its DEK)', $body2);

$sdrafts->deleteDraft($sid);

// ── Fix 1: drafts are author-owned (co-grantee + superadmin denied) ───────────
section('Draft authorization (author-scoped)');

// A co-grantee of the SAME mailbox, and an all-access superadmin, must not see or
// touch another user's draft.
$co_user = make_user('DraftCoGrantee', 5);
$co_uid = (int)$co_user->key;
$grant($std_alias, $co_uid);                     // co-grantee on std_alias (shared)
$co_viewer = MailboxViewer::forUser($co_uid, 5);
$co_drafts = new MailboxDrafts($co_viewer);
$co_service = new MailboxService($co_viewer);

$super_user = make_user('DraftSuper', 10);
$super_viewer = MailboxViewer::confirmedForTest((int)$super_user->key, 10); // all-access (oversight confirmed, as a stepped-up session would be)
$super_drafts = new MailboxDrafts($super_viewer);
$super_service = new MailboxService($super_viewer);

$authz_did = intval($std_drafts->saveDraft(array('alias_id' => $std_alias,
	'to' => 'a@x.com', 'subject' => 'Author only', 'body_html' => '<p>mine</p>'))['draft_id']);

check(empty($co_drafts->getDraft($authz_did)), 'co-grantee cannot draft_get the author\'s draft');
check(empty($super_drafts->getDraft($authz_did)), 'superadmin cannot draft_get the author\'s draft');
check($co_drafts->deleteDraft($authz_did) === false, 'co-grantee cannot delete the author\'s draft');
check($super_drafts->deleteDraft($authz_did) === false, 'superadmin cannot delete the author\'s draft');

// A reply names its source by a number anyone can count to. Its conversation is
// told only to somebody who may read the message.
$sources = array();
foreach (array('own' => $std_alias, 'other' => $sealed_alias) as $which => $in_alias) {
	$src = new InboundEmailMessage(NULL);
	$src->set('iem_iea_inbound_email_alias_id', $in_alias);
	$src->set('iem_ied_inbound_email_domain_id', (int)$domain->key);
	$src->set('iem_message_id', '<' . $which . '-' . bin2hex(random_bytes(6)) . '@far.example>');
	$src->set('iem_thread_key', $which . '-thread@far.example');
	$src->set('iem_recipient', 'x@far.example');
	$src->set('iem_sender', 'writer@far.example');
	$src->save(); $src->load();
	harness_register_row('iem_inbound_email_messages', 'iem_inbound_email_message_id', $src->key);
	$sources[$which] = (int)$src->key;
}
foreach (array('own' => 'own-thread@far.example', 'other' => null) as $which => $want) {
	$reply = intval($co_drafts->saveDraft(array('alias_id' => $std_alias, 'mode' => 'reply', 'source_id' => $sources[$which],
		'to' => 'a@x.com', 'subject' => 'Re', 'body_html' => '<p>r</p>'))['draft_id']);
	$key = $db->query('SELECT iem_thread_key FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ' . $reply)->fetchColumn();
	check(($key ?: null) === $want, $want === null ? 'a reply to a message in a mailbox its writer cannot open learns no conversation'
		: 'a reply to a message in a mailbox they share joins its conversation', var_export($key, true));
	$co_drafts->deleteDraft($reply);
}

// draft_save with the foreign draft_id must not hijack it (loadDraftInScope fails
// closed → "no longer exists").
$hijack_blocked = false;
try {
	$co_drafts->saveDraft(array('alias_id' => $std_alias, 'draft_id' => $authz_did,
		'to' => 'evil@x.com', 'subject' => 'hijack', 'body_html' => '<p>x</p>'));
} catch (MailboxDraftsException $e) { $hijack_blocked = true; }
check($hijack_blocked, 'co-grantee cannot update (hijack) the author\'s draft via draft_id');

// Drafts count: the author sees 1; the co-grantee and superadmin see 0. Asserted
// with ===, so a mailbox missing from the payload (null) fails rather than reading
// as an empty Drafts folder — these are the author-scoping checks, and they have to
// distinguish "0 drafts here" from "no answer".
check($drafts_count_for($std_service->listMailboxes(), $std_alias) === 1,
	'author\'s drafts count includes the draft');
check($drafts_count_for($co_service->listMailboxes(), $std_alias) === 0,
	'co-grantee\'s drafts count excludes the author\'s draft');
check($drafts_count_for($super_service->listMailboxes(), $std_alias) === 0,
	'superadmin\'s drafts count excludes the author\'s draft');

// The Drafts view is likewise empty for the co-grantee, non-empty for the author.
check(count($co_service->listThreads($std_alias, array('drafts' => true), 1, 50)['threads']) === 0,
	'co-grantee\'s Drafts view excludes the author\'s draft');
check(count($std_service->listThreads($std_alias, array('drafts' => true), 1, 50)['threads']) === 1,
	'author\'s Drafts view shows the draft');

// Opening it by its number, which the reader's other pages take: its source, its
// timeline, who it is to, what is attached, the conversation it opens at, and as
// the message a reply quotes.
$authz_row = new InboundEmailMessage($authz_did, TRUE);
check($std_viewer->canReadMessage($authz_row), 'the author may read the draft by its number');
check(!$co_viewer->canReadMessage($authz_row), 'a co-grantee may not');
check(!$super_viewer->canReadMessage($authz_row), 'nor may an all-access viewer');
$authz_file = File::createFromBytes('draft text', 'draft-note.txt', 'text/plain', $std_uid, array('fil_private' => true));
harness_register_model('File', (int)$authz_file->key);
$authz_att = InboundMessageAttachment::CreateEntry(array('ima_iem_inbound_email_message_id' => $authz_did,
	'ima_filename' => 'draft-note.txt', 'ima_content_type' => 'text/plain', 'ima_size_bytes' => 10,
	'ima_mime_part' => 'draft:authz', 'ima_fil_file_id' => (int)$authz_file->key));
harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', (int)$authz_att->key);
foreach (array('message_source', 'message_timeline', 'sender_context', 'attachment_text', 'profile_attachment', 'profile_mailbox') as $f) {
	require_once(PathHelper::getIncludePath('plugins/mailbox/logic/' . $f . '_logic.php'));
}
$as = function (User $who, string $logic, array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->set_api_user((int)$who->key, null, 5);
	try { return $logic($input); } finally { $session->clear_api_user(); }
};
$closed = 'You do not have access to this mailbox.';
foreach (array('message_source_logic' => array('its source', array('message_id' => $authz_did), $closed),
		'message_timeline_logic' => array('its timeline', array('message_id' => $authz_did), $closed),
		'sender_context_logic' => array('who it is to', array('message_id' => $authz_did), 'Not authorized.'),
		'attachment_text_logic' => array('the text of its attachment', array('attachment_id' => (int)$authz_att->key), $closed))
		as $logic => list($what, $input, $refusal)) {
	$got = $as($co_user, $logic, $input);
	check($got->error === $refusal, "a co-grantee does not get $what", $got->error . ' ' . substr(json_encode($got->data), 0, 120));
	check($as($std_user, $logic, $input)->error !== $refusal, "the author does get $what");
}
$got = $as($co_user, 'profile_attachment_logic', array('ima_inbound_message_attachment_id' => (int)$authz_att->key));
check(strpos(json_encode($got), $closed) !== false, 'a co-grantee does not get the attachment', substr(json_encode($got), 0, 200));
check($as($co_user, 'profile_mailbox_logic', array('open' => $authz_did))->data['open_message'] === null, 'the mailbox page does not open at it for a co-grantee');
$quoted = '';
try {
	(new MailboxSender($co_viewer))->send(array('mode' => 'reply', 'alias_id' => $std_alias, 'source_id' => $authz_did, 'to' => 'a@x.com', 'subject' => 's', 'body_html' => '<p>b</p>'));
} catch (MailboxSenderException $e) { $quoted = $e->getMessage(); }
check($quoted === $closed, 'a reply of a co-grantee cannot quote it', $quoted);

// Everyone who opens a message by its number asks the one rule.
$own_rule = array();
foreach (glob(PathHelper::getIncludePath('plugins/mailbox/logic') . '/*.php') as $path) {
	$code = php_strip_whitespace($path);
	if (preg_match('/InboundEmailMessage\(/', $code) && preg_match('/->(canAccess|isAllAccess)\(/', $code)) { $own_rule[] = basename($path); }
}
check(!$own_rule, 'no page decides for itself who may read a message', implode(', ', $own_rule));

// The author retains full access.
check(!empty($std_drafts->getDraft($authz_did)), 'author can still draft_get their own draft');

// ── Fix 5: a From-alias change persists to the draft row ──────────────────────
section('From-alias change persists to the draft');

$std_alias2 = $make_alias('std2');
$grant($std_alias2, $std_uid);
// Fresh viewer — MailboxViewer caches its accessible-alias set at construction, so a
// viewer made before the new grant would not see std_alias2.
$std_drafts_fa = new MailboxDrafts(MailboxViewer::forUser($std_uid, 5));
$fa_did = intval($std_drafts_fa->saveDraft(array('alias_id' => $std_alias,
	'to' => 'a@x.com', 'subject' => 'From A', 'body_html' => '<p>a</p>'))['draft_id']);
$std_drafts_fa->saveDraft(array('alias_id' => $std_alias2, 'draft_id' => $fa_did,
	'to' => 'a@x.com', 'subject' => 'From B now', 'body_html' => '<p>b</p>'));
$fa_row = new InboundEmailMessage($fa_did, TRUE);
check(intval($fa_row->get('iem_iea_inbound_email_alias_id')) === $std_alias2, 'draft row records the new From alias after the change');
check(intval($fa_row->get('iem_ied_inbound_email_domain_id')) === intval($domain->key), 'draft row records the matching domain');
check(intval($std_drafts_fa->getDraft($fa_did)['alias_id']) === $std_alias2, 'draft_get returns the new From alias');
$std_drafts_fa->deleteDraft($fa_did);

// ── Fix 5: sealed → standard From change flips the content flag, keeps the key ─
section('Sealed → standard posture flip');

// A shared alias (suid + std_uid) has no single owner, so it never seals — the
// "standard" target for a From change away from the owner's sealed alias.
$shared_alias = $make_alias('shared');
$grant($shared_alias, $suid);
$grant($shared_alias, $std_uid);
// Fresh viewer so suid's accessible set includes the just-granted shared alias.
$sdrafts = new MailboxDrafts(MailboxViewer::forUser($suid, 5));

$flip_did = intval($sdrafts->saveDraft(array('alias_id' => $sealed_alias, 'mode' => 'new',
	'to' => 'bob@x.com', 'subject' => 'Sealed then standard', 'body_html' => '<p>was secret</p>'))['draft_id']);
$flip_before = $db->query("SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $flip_did")->fetch(PDO::FETCH_ASSOC);
check(!empty($flip_before['iem_content_sealed']), 'sealed draft starts content_sealed');
$sealed_key_before = $flip_before['iem_sealed_key'];

// Change From to the shared (standard) alias.
$sdrafts->saveDraft(array('alias_id' => $shared_alias, 'draft_id' => $flip_did, 'mode' => 'new',
	'to' => 'bob@x.com', 'subject' => 'Now standard', 'body_html' => '<p>now plaintext</p>'));
$flip_after = $db->query("SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $flip_did")->fetch(PDO::FETCH_ASSOC);
check(empty($flip_after['iem_content_sealed']), 'content_sealed cleared after sealed→standard From change');
check($flip_after['iem_sealed_key'] === $sealed_key_before && !empty($flip_after['iem_sealed_key']),
	'iem_sealed_key retained (already-sealed attachments stay decryptable)');
check(strpos((string)$flip_after['iem_body_html'], 'now plaintext') !== false,
	'content columns now hold readable plaintext', $flip_after['iem_body_html']);
check(intval($flip_after['iem_iea_inbound_email_alias_id']) === $shared_alias, 'row filed under the standard alias');
$sdrafts->deleteDraft($flip_did);

// ── Fix 3/7: deleteDraftAttachment + inline persistence + prune ───────────────
section('Draft attachments: delete + inline round-trip + prune');

$att_did = intval($std_drafts->saveDraft(array('alias_id' => $std_alias,
	'to' => 'a@x.com', 'subject' => 'With attachments', 'body_html' => '<p>see cid:pic1</p>'))['draft_id']);

// Directly create one regular + one inline attachment (a real upload needs
// is_uploaded_file(), unavailable in CLI; the fix-pack methods under test are
// storage-side and agnostic to how the row was created).
$mk_att = function ($did, $inline, $cid) use ($std_uid) {
	$bytes = 'PNGDATA-' . bin2hex(random_bytes(4));
	$file = File::createFromBytes($bytes, ($inline ? 'pic.png' : 'doc.pdf'),
		($inline ? 'image/png' : 'application/pdf'), $std_uid,
		array('fil_private' => true, 'fil_source' => AttachmentByteCustody::FILE_SOURCE));
	harness_register_model('File', (int)$file->key);
	$att = InboundMessageAttachment::CreateEntry(array(
		'ima_iem_inbound_email_message_id' => $did,
		'ima_filename' => ($inline ? 'pic.png' : 'doc.pdf'),
		'ima_content_type' => ($inline ? 'image/png' : 'application/pdf'),
		'ima_size_bytes' => strlen($bytes),
		'ima_mime_part' => ($inline ? 'draftinl:x' : 'draft:x') . bin2hex(random_bytes(2)),
		'ima_content_id' => $inline ? $cid : null,
		'ima_is_inline' => $inline,
		'ima_fil_file_id' => (int)$file->key,
		'ima_is_sealed' => false,
	));
	harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', (int)$att->key);
	return (int)$att->key;
};
$reg_att = $mk_att($att_did, false, null);
$inl_att = $mk_att($att_did, true, 'pic1');

$got_att = $std_drafts->getDraft($att_did);
check(count($got_att['attachments']) === 1 && $got_att['attachments'][0]['id'] === $reg_att,
	'getDraft lists the regular attachment (not the inline one)', json_encode($got_att['attachments']));
check(count($got_att['inline']) === 1 && $got_att['inline'][0]['content_id'] === 'pic1' && !empty($got_att['inline'][0]['url']),
	'getDraft returns the inline part with content_id + signed url', json_encode($got_att['inline']));

// deleteDraftAttachment: author-scoped, non-inline only.
check($co_drafts->deleteDraftAttachment($att_did, $reg_att) === false, 'co-grantee cannot delete the author\'s draft attachment');
check($std_drafts->deleteDraftAttachment($att_did, $inl_att) === false, 'deleteDraftAttachment refuses an inline row');
check($std_drafts->deleteDraftAttachment($att_did, $reg_att) === true, 'author removes the regular attachment');
check(intval($db->query("SELECT COUNT(*) FROM ima_inbound_message_attachments WHERE ima_inbound_message_attachment_id = $reg_att")->fetchColumn()) === 0,
	'the regular attachment row is hard-deleted');

// Prune: a save whose body no longer references cid:pic1 drops the inline part.
$std_drafts->saveDraft(array('alias_id' => $std_alias, 'draft_id' => $att_did,
	'to' => 'a@x.com', 'subject' => 'Image removed', 'body_html' => '<p>no image now</p>'));
check(intval($db->query("SELECT COUNT(*) FROM ima_inbound_message_attachments WHERE ima_inbound_message_attachment_id = $inl_att")->fetchColumn()) === 0,
	'the orphaned inline part is pruned when its cid leaves the body');
$std_drafts->deleteDraft($att_did);

// ── A file that is up late leaves the words as they are ─────────────────────
section('A file that is up after newer words were saved (B549)');

$part_given = function (string $name, string $bytes): array {
	return array(array('name' => $name, 'type' => 'text/plain', 'bytes' => $bytes));
};
$late = array('alias_id' => $std_alias, 'to' => 'a@x.com', 'subject' => 'Older', 'body_html' => '<p>older words cid:pic2</p>');
$late_did = intval($std_drafts->saveDraft($late)['draft_id']);
harness_register_model('InboundEmailMessage', $late_did);
$std_drafts->saveDraft(array('alias_id' => $std_alias, 'draft_id' => $late_did, 'to' => 'a@x.com, b@x.com',
	'subject' => 'Newer', 'body_html' => '<p>newer words</p>'));
$late_res = $std_drafts->saveDraft($late + array('draft_id' => $late_did, 'words_saved' => true), $part_given('one.txt', 'one'));
$late_got = $std_drafts->getDraft($late_did);
check($late_got['subject'] === 'Newer' && strpos($late_got['body_html'], 'newer words') !== false && $late_got['to'] === 'a@x.com, b@x.com',
	'the newer words stay', json_encode($late_got));
check(array_column($late_res['attachments'], 'filename') === array('one.txt') && count($late_got['attachments']) === 1, 'and the file is on the draft', json_encode($late_res));
$mk_att($late_did, true, 'pic2');
$std_drafts->saveDraft($late + array('draft_id' => $late_did, 'words_saved' => true), $part_given('two.txt', 'two'));
check(count($std_drafts->getDraft($late_did)['inline']) === 0 && count($std_drafts->getDraft($late_did)['attachments']) === 2,
	'a pasted image the newer words no longer show does not stay on it');
$std_drafts->saveDraft($late + array('draft_id' => $late_did), $part_given('three.txt', 'three'));
check($std_drafts->getDraft($late_did)['subject'] === 'Older', 'a save that does not say so writes its words, files or not');
$std_drafts->deleteDraft($late_did);

// Sealed, with the vault closed: nothing can open the draft's key to seal the
// file beside its words, so words and file are sealed together under a new one.
$late_sealed = array('alias_id' => $sealed_alias, 'mode' => 'new', 'to' => 'bob@x.com', 'subject' => 'Sealed', 'body_html' => '<p>sealed words</p>');
$late_sid = intval($sdrafts->saveDraft($late_sealed)['draft_id']);
harness_register_model('InboundEmailMessage', $late_sid);
$late_res = $sdrafts->saveDraft($late_sealed + array('draft_id' => $late_sid, 'words_saved' => true), $part_given('one.txt', 'one'));
$late_row = $db->query("SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = $late_sid")->fetch(PDO::FETCH_ASSOC);
$late_dek = $vc->openItemDek($late_row['iem_sealed_key'], vault_fixture_key($kp['secret']));
$late_part = (new MultiInboundMessageAttachment(array('ima_iem_inbound_email_message_id' => $late_sid)))->first();
check($late_part && $vc->openField((new File(intval($late_part->get('ima_fil_file_id')), TRUE))->read_bytes('original'), $late_dek,
		InboundEmailMessage::attachmentAd($late_sid, (string)$late_part->get('ima_mime_part'))) === 'one'
	&& strpos($vc->openField($late_row['iem_body_html'], $late_dek, InboundEmailMessage::sealAd($late_sid, 'iem_body_html')), 'sealed words') !== false,
	'on a sealed draft both open under its one key', json_encode($late_res));

// With the vault open the file goes under the draft's own key, and the words stay.
if (vault_ensure_session()) {
	vault_fixture_open_window($suid, $kp['secret']);
	$sdrafts->saveDraft(array('draft_id' => $late_sid, 'subject' => 'Sealed, newer', 'body_html' => '<p>newer sealed words</p>') + $late_sealed);
	$sdrafts->saveDraft($late_sealed + array('draft_id' => $late_sid, 'words_saved' => true), $part_given('two.txt', 'two'));
	$late_got = $sdrafts->getDraft($late_sid);
	check(($late_got['subject'] ?? '') === 'Sealed, newer' && strpos($late_got['body_html'] ?? '', 'newer sealed words') !== false
		&& count($late_got['attachments'] ?? array()) === 2, 'open: the newer sealed words stay, and both files are there', json_encode($late_got));
	$opened = array();
	foreach (new MultiInboundMessageAttachment(array('ima_iem_inbound_email_message_id' => $late_sid)) as $late_part) {
		$opened[] = InboundEmailMessage::openSealedAttachment(new InboundEmailMessage($late_sid, TRUE), $late_part,
			(new File(intval($late_part->get('ima_fil_file_id')), TRUE))->read_bytes('original'));
	}
	sort($opened);
	check($opened === array('one', 'two'), 'and both open', json_encode($opened));
	VaultUnlock::lockAll($suid);
}
$sdrafts->deleteDraft($late_sid);

// ── A saved part that cannot be read refuses the send ────────────────────────
section('Send: a saved attachment that cannot be read');

$send_did = intval($std_drafts->saveDraft(array('alias_id' => $std_alias,
	'to' => 'a@x.com', 'subject' => 'Send with saved parts', 'body_html' => '<p>see cid:pic2</p>'))['draft_id']);
$good_att = $mk_att($send_did, false, null);
$send_row = new InboundEmailMessage($send_did, TRUE);
$attach_stored = new ReflectionMethod('MailboxSender', 'attachStoredAttachments');
$attach_inline = new ReflectionMethod('MailboxSender', 'attachStoredInline');
$added = $attach_stored->invoke($sender_probe, new EmailMessage(), $send_row, null);
check($added > 0, 'a readable saved attachment is attached', (string)$added);

// Its file goes away under it: the send says so instead of going without it.
$lose_file = function ($att_id) {
	$att = new InboundMessageAttachment($att_id, TRUE);
	$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
	SystemBase::rule_checked_write(function () use ($file) { $file->soft_delete(); });
};
$lose_file($good_att);
$refused = '';
try {
	$attach_stored->invoke($sender_probe, new EmailMessage(), $send_row, null);
} catch (MailboxSenderException $e) {
	$refused = $e->getMessage();
}
check(strpos($refused, 'doc.pdf') === 0 && strpos($refused, 'nothing was sent') !== false,
	'an unreadable saved attachment refuses the send and names the file', $refused);

$bad_inline = $mk_att($send_did, true, 'pic2');
$lose_file($bad_inline);
$refused = '';
try {
	$attach_inline->invoke($sender_probe, new EmailMessage(), $send_row, '<p>see cid:pic2</p>', null, 0);
} catch (MailboxSenderException $e) {
	$refused = $e->getMessage();
}
check(strpos($refused, 'pic.png') === 0, 'an unreadable saved inline image the body shows refuses the send', $refused);
$quiet = true;
try {
	$attach_inline->invoke($sender_probe, new EmailMessage(), $send_row, '<p>no image</p>', null, 0);
} catch (MailboxSenderException $e) {
	$quiet = false;
}
check($quiet, 'an inline image the body no longer shows is left out without complaint');

// A reply that quoted sealed mail has opened it, so the write guard is on. The
// Sent copy still keeps an uploaded part whose name is long.
$long_name = str_repeat('quarterly-report-', 5) . 'final.pdf';
$viewer_prop = new ReflectionProperty('MailboxSender', 'viewer');
$viewer_prop->setValue($sender_probe, $std_viewer);
$persist_part = new ReflectionMethod('MailboxSender', 'persistSealedPart');
$track_part = function ($att) {
	harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', (int)$att->key);
	$f = new File(intval($att->get('ima_fil_file_id')), TRUE);
	harness_register_model('File', (int)$f->key);
	return $f;
};
// Run $work with the write guard on, as after $owners' sealed mail was opened.
$while_hot = function (array $owners, callable $work) {
	$out = array('value' => null, 'error' => '');
	SealedEgressGuard::isolate(function () use (&$out, $owners, $work) {
		foreach ($owners as $o) SealedEgressGuard::noteScopeOpened($o);
		SealedEgressGuard::markHot('test:a quoted sealed message');
		try {
			$out['value'] = $work();
		} catch (Throwable $e) {
			$out['error'] = get_class($e) . ': ' . substr($e->getMessage(), 0, 120);
		}
	});
	return $out;
};
$part_bytes = function () { return 'PDFBYTES-' . bin2hex(random_bytes(8)); };

// An unsealed row, one owner's mail open.
$r = $while_hot(array($std_uid), function () use ($persist_part, $sender_probe, $send_did, $long_name, $part_bytes) {
	return $persist_part->invoke($sender_probe, $send_did, $part_bytes(), $long_name,
		'application/pdf', 'upload:9', null, false, null, false);
});
check(strlen($long_name) > 64 && $r['value'] !== null && $r['value']->get('ima_filename') === $long_name,
	'a Sent copy keeps a long-named upload after sealed mail was opened', $r['error']);
if ($r['value'] !== null) {
	$kept_file = $track_part($r['value']);
	check(strpos((string)$kept_file->get('fil_name'), 'quarterly') === false,
		'its File is stored under a neutral name', (string)$kept_file->get('fil_name'));
}

// A sealed row of a Private mailbox (a DEK, not browser-sealed): the shape of
// a reply from a sealed mailbox.
$part_dek = random_bytes(32);
$r = $while_hot(array($std_uid), function () use ($persist_part, $sender_probe, $send_did, $long_name, $part_bytes, $part_dek) {
	return $persist_part->invoke($sender_probe, $send_did, $part_bytes(), $long_name,
		'application/pdf', 'upload:10', null, false, $part_dek, false);
});
check($r['value'] !== null && $r['value']->get('ima_filename') === $long_name && $r['value']->get('ima_is_sealed'),
	'a sealed Sent copy keeps a long-named upload after sealed mail was opened', $r['error']);
if ($r['value'] !== null) {
	$sealed_file = $track_part($r['value']);
	check(strpos((string)$sealed_file->get('fil_name'), 'quarterly') === false
		&& (string)$sealed_file->get('fil_type') === 'application/pdf',
		'its File has a neutral name and the part\'s type', $sealed_file->get('fil_name') . ' ' . $sealed_file->get('fil_type'));
}

// Two owners' mail open: no declaration counts, so the row keeps the name cut.
$r = $while_hot(array($std_uid, $std_uid + 1000000), function () use ($persist_part, $sender_probe, $send_did, $long_name, $part_bytes) {
	return $persist_part->invoke($sender_probe, $send_did, $part_bytes(), $long_name,
		'application/pdf', 'upload:11', null, false, null, false);
});
$cut = $r['value'] !== null ? (string)$r['value']->get('ima_filename') : '';
check($cut !== '' && strlen($cut) === 64 && substr($cut, -4) === '.pdf' && strpos($long_name, substr($cut, 0, 60)) === 0,
	'with two owners\' mail open the part is kept under its name cut to 64 with the extension', $r['error'] . ' ' . $cut);
if ($r['value'] !== null) $track_part($r['value']);
check(MailboxSender::nameWithinGuard('short.pdf') === 'short.pdf'
	&& strlen(MailboxSender::nameWithinGuard(str_repeat('é', 60) . '.docx')) <= 64
	&& mb_check_encoding(MailboxSender::nameWithinGuard(str_repeat('é', 60) . '.docx'), 'UTF-8'),
	'a cut name stays whole characters and within the limit');

// A part whose row cannot be written leaves no File behind.
$files_named = function ($like) use ($db) {
	$q = $db->prepare('SELECT COUNT(*) FROM fil_files WHERE fil_name LIKE ?');
	$q->execute(array($like));
	return intval($q->fetchColumn());
};
// Cold, so the File is made under the upload's own name and the row is what fails.
$orphan_name = 'orphancheck-' . bin2hex(random_bytes(4));
$orphan_error = '';
SealedEgressGuard::isolate(function () use (&$orphan_error, $persist_part, $sender_probe, $send_did, $part_bytes, $orphan_name) {
	try {
		$persist_part->invoke($sender_probe, $send_did, $part_bytes(), $orphan_name . '.pdf',
			'application/pdf', 'upload:' . str_repeat('x', 60), null, false, null, false); // ima_mime_part is varchar(40)
	} catch (Throwable $e) {
		$orphan_error = get_class($e);
	}
});
check($orphan_error !== '' && strpos($orphan_error, 'Egress') === false && $files_named($orphan_name . '%') === 0,
	'a part whose row cannot be written takes its File with it', $orphan_error);

// A draft save made with the guard on keeps a long-named upload too.
$r = $while_hot(array($std_uid), function () use ($std_drafts, $std_alias, $send_did, $long_name, $part_bytes) {
	return $std_drafts->saveDraft(array('alias_id' => $std_alias, 'draft_id' => $send_did,
		'to' => 'a@x.com', 'subject' => 'Send with saved parts', 'body_html' => '<p>hello</p>'),
		array(array('bytes' => $part_bytes(), 'name' => $long_name, 'type' => 'application/pdf')));
});
$draft_names = array_map(function ($a) { return $a['filename']; }, (array)($r['value']['attachments'] ?? array()));
check(in_array($long_name, $draft_names, true), 'a draft saved after sealed mail was opened keeps a long-named upload',
	$r['error'] . ' ' . json_encode($draft_names));
foreach ((array)($r['value']['attachments'] ?? array()) as $a) {
	$row_a = new InboundMessageAttachment(intval($a['id']), TRUE);
	if ($row_a->key && intval($row_a->get('ima_fil_file_id')) > 0) harness_register_model('File', intval($row_a->get('ima_fil_file_id')));
}
$std_drafts->deleteDraft($send_did);

// ── A draft that was already sent, or is gone ────────────────────────────────
section('Send: a draft already sent or deleted elsewhere');

require_once(PathHelper::getIncludePath('plugins/mailbox/logic/send_logic.php'));
$went = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$went, $db) {
	$locks = intval($db->query("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()")->fetchColumn());
	$went[] = array('message' => $message, 'locks' => $locks);
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });
SessionControl::get_instance()->set_api_user($std_uid, null);
harness_defer(function () { SessionControl::get_instance()->clear_api_user(); });
/** One press of Send: [outbound id, reason code, message]. */
$press = function (int $draft_id, array $extra = array()) use ($std_alias) {
	$r = send_logic($extra + array('mode' => 'new', 'alias_id' => $std_alias, 'to' => 'ann@x.example, bob@x.example',
		'cc' => 'carol@x.example', 'bcc' => 'secret@x.example', 'subject' => 'The letter', 'body_html' => '<p>words</p>',
		'draft_id' => $draft_id));
	$id = intval($r->data['outbound_id'] ?? 0);
	if ($id > 0) harness_register_model('InboundEmailMessage', $id);
	return array($id, (string)($r->data['reason'] ?? ''), (string)$r->error);
};
$new_draft = function () use ($std_drafts, $std_alias) {
	return intval($std_drafts->saveDraft(array('alias_id' => $std_alias, 'to' => 'ann@x.example', 'subject' => 'The letter', 'body_html' => '<p>words</p>'))['draft_id']);
};

$sent_did = $new_draft();
list($first) = $press($sent_did);
check($first === $sent_did && count($went) === 1, 'the first press sends it: the draft is the Sent row', json_encode(array($first, $sent_did, count($went))));
$m = $went[0]['message'] ?? null;
check($m !== null && method_exists($m, 'isPersonal') && $m->isPersonal(),
	'what goes out is marked personal, so a provider shows everyone in To and Cc');
check(($went[0]['locks'] ?? 0) === 1 && intval($db->query("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()")->fetchColumn()) === 0,
	'the draft is held for one request while it goes, and let go after', (string)($went[0]['locks'] ?? 0));
list($second, $reason, $error) = $press($sent_did);
check($second === 0 && $reason === 'draft_sent' && count($went) === 1, 'the second press sends nothing', json_encode(array($second, $reason, count($went))));
check(strpos($error, 'already sent') !== false, 'and says it was sent', $error);

$gone_did = $new_draft();
$std_drafts->deleteDraft($gone_did);
list($id_gone, $reason, $error) = $press($gone_did);
check($id_gone === 0 && $reason === 'draft_gone' && count($went) === 1 && strpos($error, 'Nothing was sent') !== false,
	'a deleted draft is refused, saying so', json_encode(array($id_gone, $reason, $error)));

// Opening one says the same, in words that name no send.
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/draft_get_logic.php'));
$open = draft_get_logic(array('draft_id' => $gone_did));
check(($open->data['reason'] ?? '') === 'draft_gone' && strpos((string)$open->error, 'sent or deleted') !== false && strpos((string)$open->error, 'Nothing was sent') === false,
	'opening a deleted draft gives the same reason', json_encode(array($open->error, $open->data)));
$open = draft_get_logic(array('draft_id' => $sent_did));
check(($open->data['reason'] ?? '') === 'draft_sent' && strpos((string)$open->error, 'already sent') !== false,
	'and opening a sent one says it was sent', json_encode(array($open->error, $open->data)));

// A sent Fortress draft leaves no row: its send notes the id.
$log_before = intval($db->query('SELECT COALESCE(MAX(rql_request_log_id), 0) FROM rql_request_logs')->fetchColumn());
RequestLogger::log('mailbox_draft_sent', 'send', true, array('user_id' => $std_uid, 'key' => (string)$gone_did));
$noted = intval($db->query("SELECT rql_request_log_id FROM rql_request_logs WHERE rql_feature = 'mailbox_draft_sent' AND rql_key = '$gone_did'
	AND rql_request_log_id > $log_before")->fetchColumn());
harness_register_model('RequestLog', $noted);
list(, $reason) = $press($gone_did);
check($reason === 'draft_sent' && count($went) === 1, 'one whose send was noted (a Fortress draft) is said to be sent', $reason);

// It went, and only its Sent copy could not be stored: still a draft, already sent.
$unkept_did = $new_draft();
$attempt_id = (int)MailboxSendAttempt::record(array('mst_kind' => MailboxSendAttempt::KIND_COMPOSE, 'mst_iea_inbound_email_alias_id' => $std_alias,
	'mst_usr_user_id' => $std_uid, 'mst_iem_inbound_email_message_id' => $unkept_did, 'mst_outcome' => MailboxSendAttempt::OUTCOME_SENT));
harness_register_model('MailboxSendAttempt', $attempt_id);
list(, $reason) = $press($unkept_did);
check($attempt_id > 0 && $reason === 'draft_sent' && count($went) === 1, 'so is one that went while its Sent copy could not be stored', $reason);
$std_drafts->deleteDraft($unkept_did);

SessionControl::get_instance()->set_api_user($co_uid, null);
list(, $reason) = $press($authz_did);
check($reason === 'draft_gone' && count($went) === 1, 'another person\'s draft is refused as not there', $reason);
$open = draft_get_logic(array('draft_id' => $authz_did));
check(($open->data['reason'] ?? '') === 'draft_gone', 'and opening it says no more than that', json_encode(array($open->error, $open->data)));
SessionControl::get_instance()->set_api_user($std_uid, null);

list($fresh, $reason, $error) = $press(0);
check($fresh > 0 && $reason === '' && count($went) === 2, 'the same words without a draft go as a new message', json_encode(array($fresh, $reason, $error)));
EmailSender::$capture = null;

$std_drafts->deleteDraft($authz_did);

harness_finish();
