<?php
/** @joinery-test
 * name: mail_import_access
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Who may do what with an archive import: the archive is the caller's own file
 * at every level, and a run is steered (what to bring in, undo, discard, the
 * folder names) by the person who started it or by staff who may change it. A
 * person who holds the same mailbox sees that it runs and what it counted.
 *
 * Also here: the level that puts a person on a mailbox takes them off it.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('mailbox')) { harness_skip('mailbox plugin inactive'); harness_finish(); }

foreach (array('start', 'status', 'select', 'undo', 'discard') as $action) {
	require_once(PathHelper::getIncludePath("plugins/mailbox/logic/mail_import_{$action}_logic.php"));
}

$suffix = bin2hex(random_bytes(4));
$starter = make_user('MiaS' . $suffix, 0);
$holder = make_user('MiaH' . $suffix, 0);
$staff = make_user('MiaT' . $suffix, 5);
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
$start = function (User $who, File $file) use ($service, $alias): string {
	try {
		$run = $service($who)->startRun((int)$alias->key, (int)$file->key, array('shared@example.test'));
		harness_register_model('MailImportRun', (int)$run->key);
		return 'started';
	} catch (RuntimeException $e) {
		return $e->getMessage();
	}
};

section('the archive is the caller\'s own');

$file = $archive($starter);
check($start($staff, $file) === 'That file is not yours.', 'staff at level 5 cannot import a member\'s archive');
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
foreach (array('another holder of the mailbox' => $holder, 'staff at level 5' => $staff) as $who => $user) {
	$status = $as($user, 'status', $id);
	check(empty($status->error) && (int)$status->data['run']['total'] === 1, "$who sees that it is there and what it counted", (string)$status->error);
	check(!isset($status->data['preview']) && !$status->data['run']['can_choose'], 'and not the folders in it', json_encode($status->data['preview'] ?? null));
	check($status->data['run']['state_label'] === 'Waiting for the person who started it', 'and reads whom it waits for', $status->data['run']['state_label']);
	check($as($user, 'select', $pick)->error === MailImportService::NOT_YOURS, 'and may not choose for them');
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
foreach (array('another holder of the mailbox' => $holder, 'staff at level 5' => $staff) as $who => $user) {
	$seen = $as($user, 'status', $id)->data['run'];
	check(!$seen['can_undo'] && !$seen['can_discard'], "$who is offered neither undo nor discard");
	check($as($user, 'undo', $id)->error === MailImportService::NOT_YOURS, 'undo is refused');
	check($as($user, 'discard', $id)->error === MailImportService::NOT_YOURS, 'and so is discard');
}
$run->load();
check((string)$run->get('mir_state') === MailImportRun::STATE_DONE && (int)$run->get('mir_fil_file_id') === (int)$file->key, 'the mail and the archive are where they were');
$seen = $as($starter, 'status', $id)->data['run'];
check($seen['can_undo'] && $seen['can_discard'], 'who started it is offered both');
$result = $as($owner_level, 'discard', $id);
check(empty($result->error), 'level 8 can discard the archive', (string)$result->error);
$result = $as($starter, 'undo', $id);
check(empty($result->error) && (int)$result->data['removed'] === 1, 'and who started it can undo the import', (string)$result->error);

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
