<?php
/** @joinery-test
 * name: mail_import_access
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Who may do what with an archive import: mail goes into a mailbox the caller
 * holds, or into any for whoever may change a mailbox (8); staff below that are
 * members here, on the page and through the actions. An import whose starter
 * loses the mailbox before choosing is ended. The archive is the caller's own file
 * at every level, and a run is steered (what to bring in, undo, discard, the
 * folder names) by the person who started it or by staff who may change it. A
 * person who holds the same mailbox sees that it runs and what it counted.
 *
 * Also here: the level that puts a person on a mailbox takes them off it.
 *
 * @version 1.1 - staff at 5 to 7 reach only the mailboxes they hold; the page's ?alias_id; a run whose starter is gone
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('mailbox')) { harness_skip('mailbox plugin inactive'); harness_finish(); }

foreach (array('start', 'status', 'select', 'undo', 'discard') as $action) {
	require_once(PathHelper::getIncludePath("plugins/mailbox/logic/mail_import_{$action}_logic.php"));
}
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/mailbox_import_page_logic.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/tasks/RunMailImports.php'));

$suffix = bin2hex(random_bytes(4));
$starter = make_user('MiaS' . $suffix, 0);
$holder = make_user('MiaH' . $suffix, 0);
$staff = make_user('MiaT' . $suffix, 5);
$manager = make_user('MiaM' . $suffix, 7);
$owner_level = make_user('MiaA' . $suffix, 8);

$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'mia-' . $suffix . '.example');
$domain->set('ied_owner_usr_user_id', (int)$owner_level->key);
$domain->set('ied_is_enabled', true);
$domain->save();
harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);
$alias = new InboundEmailAlias(NULL);
$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
$alias->set('iea_alias', 'shared');
$alias->set('iea_delivery_mode', 'store');
$alias->set('iea_is_enabled', true);
$alias->save();
harness_register_model('InboundEmailAlias', (int)$alias->key);
InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array((int)$starter->key, (int)$holder->key));
// A second mailbox, which only the staff member and the manager hold.
$staff_alias = new InboundEmailAlias(NULL);
$staff_alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
$staff_alias->set('iea_alias', 'desk');
$staff_alias->set('iea_delivery_mode', 'store');
$staff_alias->set('iea_is_enabled', true);
$staff_alias->save();
harness_register_model('InboundEmailAlias', (int)$staff_alias->key);
InboundEmailMailboxGrant::sync_for_alias((int)$staff_alias->key, array((int)$staff->key, (int)$manager->key));

$archive = function (User $of) use ($suffix): File {
	$mbox = "From a@example.test Thu Jan 01 00:00:00 2015\nMessage-ID: <mia-" . $suffix . bin2hex(random_bytes(3)) . "@example.test>\n"
		. "X-Gmail-Labels: Divorce papers\nFrom: a@example.test\nTo: shared@example.test\nSubject: One\nDate: Thu, 01 Jan 2015 00:00:00 +0000\n\nBody\n";
	$file = File::createFromBytes($mbox, 'mia-' . $suffix . '.mbox', 'application/mbox', (int)$of->key,
		array('fil_private' => true, 'fil_source' => MailImportService::FILE_SOURCE));
	harness_register_model('File', (int)$file->key);
	return $file;
};

/** Run one of the import actions as $who. */
$as = function (User $who, string $action, array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->set_api_user((int)$who->key, null, (int)$who->get('usr_permission'));
	try {
		return ('mail_import_' . $action . '_logic')($input);
	} finally {
		$session->clear_api_user();
	}
};
$service = function (User $who): MailImportService {
	return new MailImportService(MailboxViewer::forUser((int)$who->key, (int)$who->get('usr_permission')));
};
$start = function (User $who, File $file, ?InboundEmailAlias $into = null) use ($service, $alias): string {
	try {
		$run = $service($who)->startRun((int)($into ?? $alias)->key, (int)$file->key, array('shared@example.test'));
		harness_register_model('MailImportRun', (int)$run->key);
		return 'started';
	} catch (RuntimeException $e) {
		return $e->getMessage();
	}
};

/** The import page as $who sees it. */
$page = function (User $who, array $input = array()): array {
	$session = SessionControl::get_instance();
	$session->set_api_user((int)$who->key, null, (int)$who->get('usr_permission'));
	try {
		return mailbox_import_page_logic($input)->data;
	} finally {
		$session->clear_api_user();
	}
};

section('which mailboxes mail may go into');

$both = array((int)$alias->key, (int)$staff_alias->key);
foreach (array('staff at level 5' => $staff, 'a manager (7)' => $manager) as $who => $user) {
	check($start($user, $archive($user)) === 'You do not have access to that mailbox.', "$who may not import into a mailbox they do not hold");
	$refused = $as($user, 'start', array('alias_id' => (int)$alias->key, 'file_id' => 1, 'own_addresses' => 'a@example.test'));
	check($refused->error === 'You do not have access to that mailbox.', 'nor through the action', (string)$refused->error);
	check(array_keys($page($user)['aliases']) === array((int)$staff_alias->key), 'and is offered only the one they hold', json_encode($page($user)['aliases']));
}
check($start($staff, $archive($staff), $staff_alias) === 'started', 'staff at level 5 may import into the one they hold');
(new MultiMailImportRun(array('user_id' => (int)$staff->key)))->first()->moveTo(MailImportRun::STATE_DONE);
check(array_intersect($both, array_keys($page($owner_level)['aliases'])) === $both, 'level 8 is offered every mailbox');
check($start($owner_level, $archive($owner_level)) === 'started', 'and may import into one they do not hold');
$by_admin = (new MultiMailImportRun(array('user_id' => (int)$owner_level->key)))->first();
check(MailImportService::starterMayImport($by_admin), 'which the task goes on with');
$by_admin->moveTo(MailImportRun::STATE_DONE);

$address = strtolower((string)$alias->get_full_address());
$form = $page($staff, array('alias_id' => (int)$alias->key));
check($form['alias_id'] === (int)$staff_alias->key && strpos($form['own_addresses'], $address) === false,
	'a mailbox named in the page\'s address is not opened, and its address not shown, to who may not import into it',
	$form['alias_id'] . ' ' . json_encode($form['own_addresses']));
$form = $page($holder, array('alias_id' => (int)$alias->key));
check($form['alias_id'] === (int)$alias->key && strpos($form['own_addresses'], $address) === 0, 'and is to who may', json_encode($form['own_addresses']));

section('the archive is the caller\'s own');

$file = $archive($starter);
check($start($holder, $file) === 'That file is not yours.', 'another holder of the mailbox cannot import a member\'s archive');
check($start($owner_level, $file) === 'That file is not yours.', 'nor can level 8');
check($start($starter, $file) === 'started', 'the member can');

$run = (new MultiMailImportRun(array('user_id' => (int)$starter->key)))->first();
$importer = new MailArchiveImporter($run);
for ($i = 0; $i < 20 && (string)$run->get('mir_state') !== MailImportRun::STATE_SCANNED; $i++) {
	if ((string)$run->get('mir_state') === MailImportRun::STATE_QUEUED) { $run->moveTo(MailImportRun::STATE_SCANNING); }
	$scan = $importer->scanBatch(microtime(true) + 20, 5000);
	$run->load();
	if (!empty($scan['done'])) { $run->moveTo(MailImportRun::STATE_SCANNED); }
}
check((string)$run->get('mir_state') === MailImportRun::STATE_SCANNED && (int)$run->get('mir_total_entries') === 1, 'the archive is read and waits for a choice',
	$run->get('mir_state') . ' ' . $run->get('mir_total_entries'));

section('a run waiting for a choice');

$id = array('run_id' => (int)$run->key);
$pick = $id + array('folders' => array('*'));
$status = $as($holder, 'status', $id);
check(empty($status->error) && (int)$status->data['run']['total'] === 1, 'another holder of the mailbox sees that it is there and what it counted', (string)$status->error);
check(!isset($status->data['preview']) && !$status->data['run']['can_choose'], 'and not the folders in it', json_encode($status->data['preview'] ?? null));
check($status->data['run']['state_label'] === 'Waiting for the person who started it', 'and reads whom it waits for', $status->data['run']['state_label']);
check($as($holder, 'select', $pick)->error === MailImportService::NOT_YOURS, 'and may not choose for them');
$not_there = 'That import could not be found.';
foreach (array('staff at level 5' => $staff, 'a manager (7)' => $manager) as $who => $user) {
	check($as($user, 'status', $id)->error === $not_there, "$who, not on the mailbox, is not told about it");
	check($as($user, 'status', array('alias_id' => (int)$alias->key))->data['runs'] === array()
		&& !in_array((int)$run->key, array_column($as($user, 'status', array())->data['runs'], 'id'), true), 'in no list either');
	check($as($user, 'select', $pick)->error === $not_there, 'and may not choose');
}
$run->load();
check((string)$run->get('mir_state') === MailImportRun::STATE_SCANNED, 'the run still waits', (string)$run->get('mir_state'));
foreach (array('who started it' => $starter, 'level 8' => $owner_level) as $who => $user) {
	$status = $as($user, 'status', $id);
	check(isset($status->data['preview']) && $status->data['run']['can_choose'], "$who gets the folders to choose from", (string)$status->error);
}
check(empty($as($starter, 'select', $pick)->error), 'the member chooses');

section('a run that is over');

for ($i = 0; $i < 20; $i++) { $done = $importer->importBatch(50); if (!empty($done['exhausted'])) { break; } }
$importer->finish();
$run->load();
check((string)$run->get('mir_state') === MailImportRun::STATE_DONE && (int)$run->get('mir_stored') === 1, 'the message is in the mailbox',
	$run->get('mir_state') . ' ' . $run->get('mir_stored'));
$seen = $as($holder, 'status', $id)->data['run'];
check(!$seen['can_undo'] && !$seen['can_discard'], 'another holder of the mailbox is offered neither undo nor discard');
foreach (array('another holder of the mailbox' => array($holder, MailImportService::NOT_YOURS), 'staff at level 5' => array($staff, $not_there)) as $who => list($user, $answer)) {
	check($as($user, 'undo', $id)->error === $answer, "$who is refused undo");
	check($as($user, 'discard', $id)->error === $answer, 'and discard');
}
$run->load();
check((string)$run->get('mir_state') === MailImportRun::STATE_DONE && (int)$run->get('mir_fil_file_id') === (int)$file->key, 'the mail and the archive are where they were');
$seen = $as($starter, 'status', $id)->data['run'];
check($seen['can_undo'] && $seen['can_discard'], 'who started it is offered both');
$result = $as($owner_level, 'discard', $id);
check(empty($result->error), 'level 8 can discard the archive', (string)$result->error);
$result = $as($starter, 'undo', $id);
check(empty($result->error) && (int)$result->data['removed'] === 1, 'and who started it can undo the import', (string)$result->error);

section('the person who started it loses the mailbox');

$pass = function () { return (new RunMailImports())->run(array()); };
$runs = array();
foreach (array(MailImportRun::STATE_SCANNED => $starter, MailImportRun::STATE_QUEUED => $holder) as $state => $who) {
	check($start($who, $archive($who)) === 'started', "an import is $state");
	$runs[$state] = (new MultiMailImportRun(array('user_id' => (int)$who->key), array('mir_mail_import_run_id' => 'DESC')))->first();
	$runs[$state]->moveTo($state);
}
// Chosen already: its one entry is still to be stored.
$chosen = new MailImportRun(NULL);
foreach (array('mir_iea_inbound_email_alias_id' => (int)$alias->key, 'mir_usr_user_id' => (int)$starter->key, 'mir_source_name' => 'chosen.mbox',
	'mir_format' => 'mbox', 'mir_state' => MailImportRun::STATE_IMPORTING) as $column => $value) {
	$chosen->set($column, $value);
}
$chosen->save();
harness_register_model('MailImportRun', (int)$chosen->key);

$runs['queued']->writeColumns(array('mir_claim_time' => gmdate('Y-m-d H:i:s')));
InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array());
check($service($starter)->activeRun() !== null, 'it holds their one import at a time');
$pass();
foreach ($runs as $r) { $r->load(); }
$chosen->load();
check((string)$runs['scanned']->get('mir_state') === MailImportRun::STATE_FAILED
	&& (string)$runs['scanned']->get('mir_error') === RunMailImports::STARTER_GONE, 'one that waits for their choice is ended, and says why',
	$runs['scanned']->get('mir_state') . ' ' . $runs['scanned']->get('mir_error'));
check((string)$runs['queued']->get('mir_state') === MailImportRun::STATE_QUEUED, 'one another pass is working on is left to it', (string)$runs['queued']->get('mir_state'));
check((string)$chosen->get('mir_error') !== RunMailImports::STARTER_GONE, 'one they had chosen from goes on', (string)$chosen->get('mir_error'));
$runs['queued']->writeColumns(array('mir_claim_time' => null));
$pass();
$runs['queued']->load();
check((string)$runs['queued']->get('mir_state') === MailImportRun::STATE_FAILED, 'and ended by the next pass');
check($service($holder)->activeRun() === null, 'so its starter can start another');

section('level 8 chooses for them while the task looks');

/** A run of $starter's that is read, and whose starter has then lost the mailbox. */
$waiting = function () use ($start, $starter, $archive, $alias): MailImportRun {
	InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array((int)$starter->key));
	check($start($starter, $archive($starter)) === 'started', 'an import is started');
	$run = (new MultiMailImportRun(array('user_id' => (int)$starter->key), array('mir_mail_import_run_id' => 'DESC')))->first();
	$scan = array();
	for ($i = 0; $i < 20 && empty($scan['done']); $i++) { $scan = (new MailArchiveImporter($run))->scanBatch(microtime(true) + 20, 5000); }
	$run->moveTo(MailImportRun::STATE_SCANNED);
	InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array());
	return $run;
};

// The choice is stopped half way, on an entry this second connection holds.
$run = $waiting();
$settings = Globalvars::get_instance();
$other = new PDO('pgsql:host=localhost dbname=' . DbConnector::get_instance()->get_db_link()->query('SELECT current_database()')->fetchColumn(),
	(string)$settings->get_setting('dbusername', true, true), (string)$settings->get_setting('dbpassword', true, true), array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$other->beginTransaction();
$q = $other->prepare('SELECT mie_mail_import_entry_id FROM mie_mail_import_entries WHERE mie_mir_mail_import_run_id = ? FOR UPDATE');
$q->execute(array((int)$run->key));
check(count($q->fetchAll()) === 1, 'the archive has its one message');

$worker = harness_scratch_dir('mail_import_access') . '/choose.php';
file_put_contents($worker, "<?php\nrequire_once(" . var_export(PathHelper::getRootDir() . '/includes/PathHelper.php', true) . ");\n" . <<<'WORKER'
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/mail_import_select_logic.php'));
SessionControl::get_instance()->set_api_user((int)$argv[1], null, 8);
$r = mail_import_select_logic(array('run_id' => (int)$argv[2], 'folders' => array('Another folder')));
echo 'RESULT:' . ($r->error ?? 'chosen') . "\n";
WORKER);
$proc = proc_open(array(PHP_BINARY, $worker, (string)(int)$owner_level->key, (string)(int)$run->key),
	array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, getenv());
$blocked = $other->prepare("SELECT count(*) FROM pg_locks WHERE NOT granted AND locktype = 'transactionid' AND transactionid = pg_current_xact_id()::xid");
for ($until = microtime(true) + 20, $half_way = false; !$half_way && microtime(true) < $until; usleep(20000)) {
	$blocked->execute();
	$half_way = (int)$blocked->fetchColumn() > 0;
}
check($half_way, 'the choice is half way');
$pass();
$other->rollBack();
$said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
proc_close($proc);
$run->load();
check(strpos($said, 'RESULT:chosen') !== false && (string)$run->get('mir_state') === MailImportRun::STATE_IMPORTING && (string)$run->get('mir_error') === '',
	'a pass of the task leaves the run to it', trim($said) . ' | ' . $run->get('mir_state') . ' ' . $run->get('mir_error'));
$run->moveTo(MailImportRun::STATE_DONE);

// The other order: the run is ended after the page read it.
$run = $waiting();
$seen_before = new MailArchiveImporter(new MailImportRun((int)$run->key, TRUE));
$pass();
try {
	$seen_before->applySelection(array('*'), true, true);
	$said = 'chosen';
} catch (MailImportRunException $e) {
	$said = $e->getMessage();
}
$run->load();
check($said === MailArchiveImporter::NOT_WAITING && (string)$run->get('mir_state') === MailImportRun::STATE_FAILED
	&& (string)$run->get('mir_error') === RunMailImports::STARTER_GONE, 'a choice that comes after the end is refused, and the run stays ended',
	$said . ' | ' . $run->get('mir_state') . ' ' . $run->get('mir_error'));
InboundEmailMailboxGrant::sync_for_alias((int)$alias->key, array((int)$starter->key, (int)$holder->key));

section('the level that puts a person on a mailbox takes them off it');

$session = SessionControl::get_instance();
$grant = (new MultiInboundEmailMailboxGrant(array('ieg_iea_inbound_email_alias_id' => (int)$alias->key, 'ieg_usr_user_id' => (int)$holder->key)))->first();
foreach (array(5 => array($staff, false), 8 => array($owner_level, true)) as $level => list($user, $may)) {
	$session->set_api_user((int)$user->key, null, $level);
	$can = $grant->can_write($session) && $grant->can_delete($session, true);
	$session->clear_api_user();
	check($can === $may, "level $level " . ($may ? 'does both' : 'does neither'));
}

harness_finish();
