<?php
/** @joinery-test
 * name: mail_read_audit
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Reading mail you hold no grant on is written down (mail_access_hardening WP1,
 * MailboxReadAudit).
 *
 *  - A level-10 viewer with no grant opens a thread: exactly one
 *    mail_foreign_read row, naming the mailbox, the surface and the thread's ids.
 *  - The grant holder opens the same thread: no row. A member with no grant
 *    gets nothing back and no row. The message's sealed owner is a holder too.
 *  - A list page over a mailbox the viewer holds no grant on: one row per
 *    mailbox, with the previewed ids. A download started: one row, the count.
 *  - An administrator who came into the holder's account with Log in as user is
 *    written down under their own name, whatever the account holds.
 *  - The row still lands when the process is hot (sealed content was opened)
 *    and the id list is longer than the egress guard's threshold.
 *  - parseNote() reads every note back; forMailbox() finds the mailbox's rows
 *    by the note's first word.
 *
 * Run: php tests/run.php db --filter=mail_read_audit
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('mailbox')) { harness_skip('mailbox plugin inactive'); harness_finish(); }

$db = DbConnector::get_instance()->get_db_link();
$router = new InboundEmailRouter();
$suffix = bin2hex(random_bytes(4));

/** The mail_foreign_read rows $viewer_id has written since this test began, newest last; each is registered for cleanup. */
$rows_for = function (int $viewer_id) use ($db): array {
	$q = $db->prepare("SELECT evl_event_log_id, evl_note FROM evl_event_logs WHERE evl_usr_user_id = ? AND evl_event = ?
		AND evl_create_time > now() - interval '10 minutes' ORDER BY evl_event_log_id ASC");
	$q->execute(array($viewer_id, MailboxReadAudit::EVENT));
	$out = array();
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
		harness_register_row('evl_event_logs', 'evl_event_log_id', (int)$r['evl_event_log_id']);
		$out[] = (string)$r['evl_note'];
	}
	return $out;
};

// ---- Fixtures --------------------------------------------------------------
$holder = make_user('RdAuH' . $suffix, 0);
$admin  = make_user('RdAuA' . $suffix, 10);
$member = make_user('RdAuM' . $suffix, 0);
$hid = (int)$holder->key; $aid = (int)$admin->key; $mid = (int)$member->key;

$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'rdau-' . $suffix . '.example');
$domain->set('ied_owner_usr_user_id', $hid);
$domain->set('ied_is_enabled', true);
$domain->save();
harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);

$alias = new InboundEmailAlias(NULL);
$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
$alias->set('iea_alias', 'inbox');
$alias->set('iea_delivery_mode', 'store');
$alias->set('iea_is_enabled', true);
$alias->save();
harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$alias->key);
$alias_id = (int)$alias->key;

$grant = new InboundEmailMailboxGrant(NULL);
$grant->set('ieg_iea_inbound_email_alias_id', $alias_id);
$grant->set('ieg_usr_user_id', $hid);
$grant->save();
harness_register_row('ieg_inbound_email_mailbox_grants', 'ieg_inbound_email_mailbox_grant_id', (int)$grant->key);

$address = 'inbox@' . $domain->get('ied_domain');
$store = function (string $token) use ($router, $alias, $domain, $address): InboundEmailMessage {
	$raw = implode("\r\n", array(
		'From: Sender <sender@example.com>',
		'To: ' . $address,
		'Subject: Audit ' . $token,
		'Message-ID: <' . $token . '@example.com>',
		'Date: Mon, 25 Aug 2026 12:00:00 +0000',
		'MIME-Version: 1.0',
		'Content-Type: text/plain; charset=UTF-8',
		'',
		'Body of ' . $token . '.',
		'',
	));
	$res = $router->storeMessage($raw, $router->parseEmail($raw), $alias, $domain, $address);
	harness_register_model('InboundEmailMessage', (int)$res['message']->key);
	return $res['message'];
};
$m1 = $store('rdau-one-' . $suffix);
$m2 = $store('rdau-two-' . $suffix);
$id1 = (int)$m1->key; $id2 = (int)$m2->key;
$thread1 = (string)(new InboundEmailMessage($id1, TRUE))->get('iem_thread_key');

// ---------------------------------------------------------------------------
section('an all-access viewer opening a thread they hold no grant on is written down');

$admin_svc = new MailboxService(MailboxViewer::confirmedForTest($aid, 10));
$thread = $admin_svc->getThread($alias_id, $thread1);
check(count($thread) === 1 && (int)$thread[0]['id'] === $id1, 'the level-10 viewer reads the thread (precondition)');
$rows = $rows_for($aid);
check(count($rows) === 1, 'exactly one mail_foreign_read row', implode(' | ', $rows));
$f = MailboxReadAudit::parseNote($rows[0] ?? '');
check(($f['alias'] ?? null) === $alias_id && ($f['domain'] ?? null) === (int)$domain->key,
	'it names the mailbox and its domain', $rows[0] ?? '');
check(($f['surface'] ?? null) === MailboxReadAudit::SURFACE_THREAD && ($f['count'] ?? null) === 1 && ($f['ids'] ?? null) === array($id1),
	'with the surface, the count and the thread\'s ids', $rows[0] ?? '');
check(strpos($rows[0] ?? '', 'Audit') === false && strpos($rows[0] ?? '', 'sender@') === false,
	'and never a subject or an address');

// ---------------------------------------------------------------------------
section('a grant holder is never written down, a member reaches nothing');

$holder_svc = new MailboxService(MailboxViewer::forUser($hid, 0));
$thread = $holder_svc->getThread($alias_id, $thread1);
check(count($thread) === 1, 'the holder reads their own thread (precondition)');
check($rows_for($hid) === array(), 'and writes no row');

$member_svc = new MailboxService(MailboxViewer::forUser($mid, 0));
check($member_svc->getThread($alias_id, $thread1) === array(), 'a member with no grant gets nothing back');
check($rows_for($mid) === array(), 'and writes no row');

// The message's sealed owner holds it whatever their grants: not foreign.
$db->prepare('UPDATE iem_inbound_email_messages SET iem_sealed_owner_user_id = ? WHERE iem_inbound_email_message_id = ?')
	->execute(array($aid, $id1));
$admin_svc->getThread($alias_id, $thread1);
check(count($rows_for($aid)) === 1, 'a level-10 viewer who is the message\'s sealed owner is a holder: no new row');
$db->prepare('UPDATE iem_inbound_email_messages SET iem_sealed_owner_user_id = NULL WHERE iem_inbound_email_message_id = ?')
	->execute(array($id1));

// ---------------------------------------------------------------------------
section('a list page writes one row per mailbox with the previewed ids; a download its count');

$page = $admin_svc->listThreads($alias_id, array(), 1, 50);
check(count($page['threads']) === 2, 'the level-10 viewer lists both threads (precondition)');
$rows = $rows_for($aid);
check(count($rows) === 2, 'one more row: the list page', implode(' | ', $rows));
$f = MailboxReadAudit::parseNote($rows[1] ?? '');
check(($f['surface'] ?? null) === MailboxReadAudit::SURFACE_LIST && ($f['count'] ?? null) === 2 && ($f['ids'] ?? null) === array($id1, $id2),
	'surface list, both previewed ids, sorted', $rows[1] ?? '');

$holder_svc->listThreads($alias_id, array(), 1, 50);
check($rows_for($hid) === array(), 'the holder\'s list page writes none');

MailboxReadAudit::mailbox(MailboxViewer::confirmedForTest($aid, 10), MailboxReadAudit::SURFACE_EXPORT, $alias_id, 2);
$rows = $rows_for($aid);
$f = MailboxReadAudit::parseNote($rows[2] ?? '');
check(count($rows) === 3 && ($f['surface'] ?? null) === MailboxReadAudit::SURFACE_EXPORT
		&& ($f['count'] ?? null) === 2 && ($f['ids'] ?? null) === array(),
	'a download started: surface export, the count, no ids', $rows[2] ?? '');
MailboxReadAudit::mailbox(MailboxViewer::confirmedForTest($hid, 10), MailboxReadAudit::SURFACE_EXPORT, $alias_id, 2);
check($rows_for($hid) === array(), 'a level-10 holder downloading their own mailbox writes none');

// ---------------------------------------------------------------------------
section('the row lands on a hot request with a long id list');

SealedEgressGuard::reset();
SealedEgressGuard::markHot('mail:' . $id1 . ':body');
$many = range(100000, 100039);
MailboxReadAudit::foreign($aid, $alias_id, (int)$domain->key, MailboxReadAudit::SURFACE_AI_QUERY, $many);
SealedEgressGuard::reset();
$rows = $rows_for($aid);
$f = MailboxReadAudit::parseNote($rows[3] ?? '');
check(count($rows) === 4 && ($f['ids'] ?? null) === $many && ($f['count'] ?? null) === 40,
	'forty ids (longer than the guard\'s threshold) written while hot', $rows[3] ?? '');

// ---------------------------------------------------------------------------
section('parseNote reads every note back; a value off its list is other');

$f = MailboxReadAudit::parseNote('alias=0 domain=0 surface=forensic count=1 ids=7');
check($f === array('alias' => 0, 'domain' => 0, 'surface' => 'forensic', 'count' => 1, 'ids' => array(7)),
	'unmatched mail: alias 0, domain 0', json_encode($f));
$f = MailboxReadAudit::parseNote('alias=x domain=5 surface=telepathy count=-1 ids=1,,2 extra=1');
check($f['alias'] === 'other' && $f['surface'] === 'other' && $f['count'] === 'other' && $f['ids'] === 'other'
		&& $f['domain'] === 5 && !array_key_exists('extra', $f),
	'bad words, numbers and lists read as other; an unknown field is dropped', json_encode($f));
check(MailboxReadAudit::parseNote('alias=3 surface=list') === array('alias' => 3, 'surface' => 'list'),
	'a field the note lacks is absent, never guessed');
$threw = false;
try { MailboxReadAudit::foreign($aid, $alias_id, null, 'telepathy', array(1)); } catch (InvalidArgumentException $e) { $threw = true; }
check($threw, 'writing an unknown surface is a programming error, not a row');

// ---------------------------------------------------------------------------
section('the holder finds every read of their mailbox');

$reads = MailboxReadAudit::forMailbox($alias_id);
check(count($reads) === 4, 'four reads of this mailbox', json_encode($reads));
$surfaces = array_column($reads, 'surface');
sort($surfaces);
check($surfaces === array('ai_query', 'export', 'list', 'thread'), 'one of each surface written above', implode(',', $surfaces));
check(count(array_unique(array_column($reads, 'viewer_id'))) === 1 && $reads[0]['viewer_id'] === $aid,
	'all by the level-10 viewer');
check(MailboxReadAudit::forMailbox($alias_id, 0) === array() || count(MailboxReadAudit::forMailbox($alias_id, 1)) === 4,
	'the window is in days (today\'s reads are within one day)');

// ---------------------------------------------------------------------------
section('an administrator in the holder\'s account is written down, not the holder');

$visitor = make_user('RdAuV' . $suffix, 10);
$vid = (int)$visitor->key;
$session = SessionControl::get_instance();
$session->set_api_user($hid);
$holder_svc->getThread($alias_id, $thread1);
check($rows_for($hid) === array(), 'the holder, signed in as themselves, writes no row (precondition)');
$session->set_initial_user_id($vid);   // what Log in as user leaves on the session
$holder_svc->getThread($alias_id, $thread1);
$holder_svc->listThreads($alias_id, array(), 1, 50);
MailboxReadAudit::mailbox(MailboxViewer::forUser($hid, 0), MailboxReadAudit::SURFACE_EXPORT, $alias_id, 2);
$rows = $rows_for($vid);
check(array_map(function ($n) { return MailboxReadAudit::parseNote($n)['surface']; }, $rows) === array('thread', 'list', 'export'),
	'the thread, the list and the download, one row each, under the administrator', implode(' | ', $rows));
check($rows_for($hid) === array(), 'and none under the holder');
check(count(array_filter(MailboxReadAudit::forMailbox($alias_id), function ($r) use ($vid) { return $r['viewer_id'] === $vid; })) === 3,
	'so the holder\'s list of who has looked shows them');
// A download the holder asked for themselves, taken by the administrator. It ends
// the request that sends it, so it runs in a process of its own.
$run = new MailExportRun(NULL);
$run->set('mxr_iea_inbound_email_alias_id', $alias_id);
$run->set('mxr_usr_user_id', $hid);
$run->set('mxr_state', MailExportRun::STATE_READY);
$run->set('mxr_total', 2);
SystemBase::server_initiated_write(function () use ($run) { $run->save(); });
harness_register_row('mxr_mail_export_runs', 'mxr_mail_export_run_id', (int)$run->key);
$take = function (?int $behind) use ($run, $hid): string {
	$code = 'require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';'
		. 'require_once PathHelper::getIncludePath("plugins/mailbox/logic/profile_export_download_logic.php");'
		. '$s = SessionControl::get_instance(); $s->set_api_user(' . $hid . ');'
		. ($behind ? '$s->set_initial_user_id(' . $behind . ');' : '')
		. '$r = profile_export_download_logic(array("run_id" => ' . (int)$run->key . ')); echo "REFUSED " . json_encode($r->data);';
	return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
};
$sent = $take(null);
check(strncmp($sent, "PK", 2) === 0 && $rows_for($hid) === array(), 'the holder takes their own download: no row', bin2hex(substr($sent, 0, 8)));
$sent = $take($vid);
$f = MailboxReadAudit::parseNote($rows_for($vid)[3] ?? '');
check(strncmp($sent, "PK", 2) === 0 && ($f['surface'] ?? null) === MailboxReadAudit::SURFACE_EXPORT && ($f['count'] ?? null) === 2,
	'the administrator takes it: written down, with the count', json_encode($f) . ' ' . bin2hex(substr($sent, 0, 8)));
$own = new InboundEmailMailboxGrant(NULL);
$own->set('ieg_iea_inbound_email_alias_id', $alias_id);
$own->set('ieg_usr_user_id', $vid);
SystemBase::server_initiated_write(function () use ($own) { $own->save(); });
harness_register_row('ieg_inbound_email_mailbox_grants', 'ieg_inbound_email_mailbox_grant_id', (int)$own->key);
$holder_svc->getThread($alias_id, $thread1);
check(count($rows_for($vid)) === 4, 'an administrator who holds the mailbox too is a holder: no new row');

// A saved draft is its author's alone, whoever else holds the mailbox.
$draft = new InboundEmailMessage(NULL);
$draft->set('iem_direction', 'draft');
$draft->set('iem_iea_inbound_email_alias_id', $alias_id);
$draft->set('iem_ied_inbound_email_domain_id', (int)$domain->key);
$draft->set('iem_draft_author_user_id', $hid);
$draft->set('iem_subject', 'Draft ' . $suffix);
$draft->set('iem_body_html', '<p>Not sent yet.</p>');
SystemBase::server_initiated_write(function () use ($draft) { $draft->save(); });
harness_register_model('InboundEmailMessage', (int)$draft->key);
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/draft_get_logic.php'));
$open = function () use ($draft) { return draft_get_logic(array('draft_id' => (int)$draft->key)); };
$r = $open();
$f = MailboxReadAudit::parseNote($rows_for($vid)[4] ?? '');
check(($r->data['subject'] ?? '') === 'Draft ' . $suffix && ($f['surface'] ?? null) === MailboxReadAudit::SURFACE_DRAFT && ($f['ids'] ?? null) === array((int)$draft->key),
	'the administrator opens the holder\'s draft: written down', json_encode(array($f, $r->error)));
$session->clear_api_user();
$session->set_api_user($hid);
$r = $open();
check(($r->data['subject'] ?? '') === 'Draft ' . $suffix && $rows_for($hid) === array(), 'its author opens it: no row', (string)$r->error);
$session->clear_api_user();

// A chat turn runs in a program of its own with no session; the request that
// starts it hands over who is signed in.
if (PluginHelper::isPluginActive('joinery_ai')) {
	$own->permanent_delete();
	// A member's chat reads the mail recorded as theirs, here by a model on this server.
	$m1 = new InboundEmailMessage($id1, TRUE);
	$m1->set('iem_sealed_owner_user_id', $hid);
	SystemBase::server_initiated_write(function () use ($m1) { $m1->save(); });
	$ask = function (int $person) use ($hid, $id1): string {
		$code = 'require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ';'
			. 'Access::setPerson(' . $hid . ', ' . $person . ');'
			. '$chat = new AiConversation(NULL); $chat->set("aic_owner_user_id", ' . $hid . '); $chat->set("aic_data_access", true);'
			. '$ctx = new ChatTurnContext($chat, ' . $hid . ', 0, ""); $ctx->setEndpointTrust("local");'
			. 'echo count(ModelQueryExecutor::query("InboundEmailMessage", array("iem_inbound_email_message_id" => ' . $id1 . '), array(), 5, array("iem_subject"), $ctx));';
		return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
	};
	$read = $ask($hid);
	check($read === '1' && $rows_for($hid) === array(), 'the holder has their chat read a message: no row', $read);
	$read = $ask($vid);
	$f = MailboxReadAudit::parseNote($rows_for($vid)[5] ?? '');
	check($read === '1' && ($f['surface'] ?? null) === MailboxReadAudit::SURFACE_AI_QUERY && ($f['ids'] ?? null) === array($id1) && $rows_for($hid) === array(),
		'the administrator has it read one: written down under their name', $read . ' ' . json_encode($f));
	$src = function (string $path): string { return (string)file_get_contents(PathHelper::getIncludePath('plugins/joinery_ai/' . $path)); };
	check(strpos($src('logic/chat_send_logic.php'), 'ChatWorkerSpawner::spawn((int)$assistant_msg->key, Access::person($uid))') !== false
		&& strpos($src('cli/run_chat_turn.php'), 'Access::setPerson($uid, (int)($argv[2] ?? 0));') !== false,
		'the request hands that to the worker, and the worker takes it');
} else {
	harness_skip('joinery_ai plugin inactive: no chat to read mail through');
}

harness_finish();
