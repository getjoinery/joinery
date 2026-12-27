<?php
/** @joinery-test
 * name: mail_archive_import
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A mail archive import end to end, against a real mailbox.
 *
 * The reader layer is proved separately and without a database
 * (mail_archive_readers_test.php). What this covers is everything that only
 * exists once mail is actually stored:
 *
 *  - the scan writes one entry per message, with the right folder and class, and
 *    stores no mail at all
 *  - the selection leaves Spam out and accounts for it as skipped, not as missing
 *  - importing files mail into the chosen mailbox while recording the address it
 *    was really delivered to, carries read/starred state, reproduces labels, and
 *    files sent mail as outbound
 *  - re-importing the same archive stores nothing new — the property that makes
 *    resume, retry and "did I already do this" all safe
 *  - INBOUND FILTERS DO NOT RUN on imported mail, which is the one behaviour a
 *    reader test could never catch and the one most likely to regress
 *  - undo removes exactly what the run created and nothing else
 *  - a corrupt entry fails on its own and the rest of the batch still lands
 *  - one import at a time: a run holds the slot until it FINISHES, including while
 *    it sits waiting to be told which folders to bring
 *  - the next form opens on the mailbox and addresses the last run used
 *
 * Run: php tests/run.php db --filter=mail_archive_import
 *
 * @version 1.8 - the runs belong to a person who holds the mailbox: the task ends one whose starter does not
 * @version 1.7 - what a scan left out is kept on the run, and a tar with names in an old encoding is imported
 * @version 1.6 - teardown removes each run's working area before its row
 * @version 1.5 - a batch that died part way leaves no message uncounted (B68)
 * @version 1.4
 * @changelog 1.4 - Teardown matches labels on an id floor rather than getByName(),
 *   so the labels undo soft-deleted no longer survive as tombstones.
 * @changelog 1.3 - D2: every duplicate names which message it duplicated, and a
 *   cross-mailbox collision says so in a reason the reconciliation recognises.
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_filters_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_label_members_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/import/MailArchiveImporter.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

class MailArchiveImportTest {

	private $db;
	private $suffix;
	private $domain_id;
	private $alias;
	/** @var User who holds the mailbox and starts every run */
	private $holder;
	private $file_ids = array();
	private $run_ids = array();
	private $fixtures;
	// Highest label id before this run. Everything above it, this run minted.

	function __construct() {
		$this->db = DbConnector::get_instance()->get_db_link();
		$this->fixtures = __DIR__ . '/fixtures/import';
	}

	private function out($m) { echo (php_sapi_name() === 'cli' ? '' : '<br>') . $m . "\n"; }

	function run() {
		section('Mail archive import, end to end');
		try {
			$this->setUp();
			$this->testTaskDrivesTheRun();
			$this->testScanSaysWhatItLeftOut();
			$this->testUnpacksWhereNobodyElseCanLook();
			$this->testScanFindsEverythingAndStoresNothing();
			$this->testSelectionSkipsSpam();
			$this->testImportStoresAndFiles();
			$this->testAttachmentsBecomeTaggedFiles();
			$this->testFiltersDoNotRun();
			$this->testReimportDedups();
			$this->testCrossMailboxDedupIsNotAFailure();
			$this->testCorruptEntryFailsAlone();
			$this->testDeadBatchLosesNoCounts();
			$this->testUndoRemovesOnlyWhatItCreated();
			$this->testArchiveRetention();
			$this->testOneImportAtATime();
		} catch (\Throwable $e) {
			check(false, 'EXCEPTION', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
		} finally {
			$this->tearDown();
		}
	}

	// ------------------------------------------------------------------ setup

	private function setUp() {
		// A place of this run's own: the site's folder belongs to the web server's account.
		MailImportRun::$root_for_tests = sys_get_temp_dir() . '/mail_import_test_' . bin2hex(random_bytes(4));
		$this->preClean();
		$this->suffix = substr(md5(uniqid('mai', true)), 0, 8);
		// Taken before anything imports: an id, not a clock, so no timezone or
		// server-time assumption sits between this and teardown.
		$domain = new InboundEmailDomain(NULL);
		$domain->set('ied_domain', 'import-test-' . $this->suffix . '.example');
		$domain->set('ied_is_enabled', true);
		$domain->save();
		$this->domain_id = intval($domain->key);

		$alias = new InboundEmailAlias(NULL);
		$alias->set('iea_ied_inbound_email_domain_id', $this->domain_id);
		$alias->set('iea_alias', 'box' . $this->suffix);
		$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
		$alias->set('iea_is_enabled', true);
		$alias->prepare();
		$alias->save();
		$alias->load();
		$this->alias = $alias;
		$this->holder = make_user('MaiH' . $this->suffix, 0);
		InboundEmailMailboxGrant::sync_for_alias(intval($alias->key), array(intval($this->holder->key)));

		$this->out('  fixtures ready (suffix ' . $this->suffix . ')');
	}

	/** A run over a copy of the named fixture, started by the mailbox's holder. */
	private function makeRun(string $fixture, string $displayName): MailImportRun {
		$bytes = file_get_contents($fixture[0] === '/' ? $fixture : $this->fixtures . '/' . $fixture);
		// Tagged exactly as an uploaded archive is in production. Without the tag
		// the retention path treats it as the user's own file and refuses to
		// reclaim it — a difference that only shows up if the fixture is honest.
		$file = File::createFromBytes($bytes, $this->suffix . '-' . $displayName,
			'application/octet-stream', intval($this->holder->key),
			array('fil_private' => true, 'fil_source' => MailImportService::FILE_SOURCE));
		$this->file_ids[] = intval($file->key);

		$run = new MailImportRun(NULL);
		$run->set('mir_iea_inbound_email_alias_id', intval($this->alias->key));
		$run->set('mir_usr_user_id', intval($this->holder->key));
		$run->set('mir_fil_file_id', intval($file->key));
		$run->set('mir_source_name', $displayName);
		$run->set('mir_state', MailImportRun::STATE_QUEUED);
		$run->set('mir_own_addresses', "me@example.test\nold@example.test");
		$run->prepare();
		$run->save();
		$run->load();
		$this->run_ids[] = intval($run->key);
		return $run;
	}

	/** Scan a run to completion, however many passes it takes. */
	private function scanToEnd(MailArchiveImporter $importer): array {
		$last = array('done' => false);
		for ($i = 0; $i < 20 && empty($last['done']); $i++) {
			$last = $importer->scanBatch(microtime(true) + 20, 5000);
		}
		return $last;
	}

	/** Import a run to completion. */
	private function importToEnd(MailArchiveImporter $importer): array {
		$totals = array('stored' => 0, 'dedup' => 0, 'failed' => 0, 'seen' => 0);
		for ($i = 0; $i < 50; $i++) {
			$batch = $importer->importBatch(50);
			foreach (array('stored', 'dedup', 'failed', 'seen') as $k) {
				$totals[$k] += intval($batch[$k]);
			}
			if (!empty($batch['exhausted'])) {
				break;
			}
		}
		return $totals;
	}

	private function messages(array $filters = array()): MultiInboundEmailMessage {
		$m = new MultiInboundEmailMessage(array_merge(
			array('alias_id' => intval($this->alias->key)), $filters));
		$m->load();
		return $m;
	}

	private function messageCount(): int {
		$stmt = $this->db->prepare('SELECT COUNT(*) FROM iem_inbound_email_messages
			WHERE iem_iea_inbound_email_alias_id = ?');
		$stmt->execute(array(intval($this->alias->key)));
		return intval($stmt->fetchColumn());
	}

	// ------------------------------------------------------------------ tests

	private $mainRun = null;

	/**
	 * The scheduled task, not the importer underneath it. What is actually at risk
	 * here is the claim: a conditional UPDATE that has to pick exactly one run,
	 * stamp it, and hand it back — and a run that stops at `scanned` rather than
	 * charging on into storing mail nobody asked for.
	 */
	private function testTaskDrivesTheRun() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/tasks/RunMailImports.php'));

		$run = $this->makeRun('takeout.mbox', 'task-driven.mbox');
		$task = new RunMailImports();

		// Enough passes for the claim to reach this run even if another is queued.
		for ($i = 0; $i < 8; $i++) {
			$result = $task->run(array());
			check(is_array($result) && isset($result['status']),
				'task: pass ' . ($i + 1) . ' returned a task result');
			$run->load();
			if ((string)$run->get('mir_state') === MailImportRun::STATE_SCANNED) {
				break;
			}
		}

		check((string)$run->get('mir_state') === MailImportRun::STATE_SCANNED,
			'task: the run scanned and then STOPPED, waiting for the user to choose',
			(string)$run->get('mir_state'));
		check(intval($run->get('mir_total_entries')) === 3,
			'task: the scan found every message', (string)$run->get('mir_total_entries'));
		check($this->messageCount() === 0,
			'task: no mail was stored before anybody chose anything', (string)$this->messageCount());

		// The claim must be HANDED BACK at the end of a pass. It exists to stop two
		// passes overlapping, not to space passes out — a run that stayed claimed
		// could only advance once per stale window, so a large import would crawl.
		check($run->get('mir_claim_time') === null,
			'task: a completed pass releases its claim, so the next pass can continue the run',
			var_export($run->get('mir_claim_time'), true));

		// The cap counts runs UNDERWAY, never runs merely waiting. Counting queued
		// runs would mean that once more were queued than the cap allowed, none of
		// them could ever start.
		check(MailImportRun::inFlightCount() === 0,
			'task: a run waiting on the user does not count against the concurrency cap',
			(string)MailImportRun::inFlightCount());

		$queued = $this->makeRun('takeout.mbox', 'queued-behind.mbox');
		check(MailImportRun::inFlightCount() === 0,
			'task: a queued run does not count against the cap either, so it can still start',
			(string)MailImportRun::inFlightCount());
		$queued->moveTo(MailImportRun::STATE_DONE);

		// Release it so it cannot compete with the runs the later tests create.
		$run->moveTo(MailImportRun::STATE_DONE);
	}

	/**
	 * A tar from an old server: its names are not UTF-8, which the database
	 * refuses, and beside the message it holds a file that is none and an archive.
	 */
	private function testScanSaysWhatItLeftOut() {
		$tar = sys_get_temp_dir() . '/' . $this->suffix . '-old.tar';
		// Written out by hand: PHP's own writer takes no such name.
		$bytes = '';
		foreach (array(
			"mail/Priv\xe9/caf\xe9.eml" => "From: friend@elsewhere.test\nSubject: old name\n"
				. "Message-ID: <old-name@example.test>\nDate: Mon, 01 Jun 2026 10:00:00 +0000\n\nHello.\n",
			"mail/note\xe9.txt" => 'no message',
			'mail/older.zip'    => 'not opened',
		) as $name => $body) {
			$head = str_pad($name, 100, "\0") . sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0644, 0, 0, strlen($body), 1780000000)
				. '        0' . str_repeat("\0", 100) . "ustar\00000" . str_repeat("\0", 247);
			$head = substr_replace($head, sprintf("%06o\0 ", array_sum(unpack('C*', $head))), 148, 8);
			$bytes .= $head . str_pad($body, (int)ceil(strlen($body) / 512) * 512, "\0");
		}
		file_put_contents($tar, $bytes . str_repeat("\0", 1024));
		$run = $this->makeRun($tar, 'old.tar');
		unlink($tar);

		$task = new RunMailImports();
		for ($i = 0; $i < 8 && (string)$run->get('mir_state') !== MailImportRun::STATE_SCANNED; $i++) {
			$task->run(array());
			$run->load();
		}
		check((string)$run->get('mir_state') === MailImportRun::STATE_SCANNED && intval($run->get('mir_total_entries')) === 1,
			'left out: a tar whose names are not UTF-8 is scanned', $run->get('mir_state') . ' ' . $run->get('mir_error'));
		check((string)$run->get('mir_error') === 'Nested archives were not opened: mail/older.zip. '
			. "1 file in the archive is not a message and was left out: mail/note\u{e9}.txt.",
			'left out: the run itself says what was not taken, for the page that asks what to import', (string)$run->get('mir_error'));
		$folders = array_column(MailImportEntry::folderCounts(intval($run->key)), 'folder');
		check($folders === array("Priv\u{e9}"), 'left out: the folder keeps its name', json_encode($folders));

		$importer = new MailArchiveImporter($run);
		$importer->applySelection($folders, false, false);
		$totals = $this->importToEnd($importer);
		check($totals['stored'] === 1 && $totals['failed'] === 0,
			'left out: and its message is found again by its exact name and stored', json_encode($totals));
		$importer->undo();
		$run->load();
		$run->moveTo(MailImportRun::STATE_DONE);
	}

	/**
	 * What cannot be read in place is unpacked, and it is somebody's mail: into a
	 * folder of the run's own that no other account can open or put a file in.
	 */
	private function testUnpacksWhereNobodyElseCanLook() {
		$mbox = file_get_contents($this->fixtures . '/takeout.mbox');
		$member = 'Takeout/Mail/All mail.mbox';
		$zip_path = sys_get_temp_dir() . '/' . $this->suffix . '-takeout.zip';
		$zip = new ZipArchive();
		$zip->open($zip_path, ZipArchive::CREATE);
		$zip->addFromString($member, $mbox);
		$zip->close();
		$tar_path = sys_get_temp_dir() . '/' . $this->suffix . '-mail.tar';
		$tar = new PharData($tar_path);
		$tar->addFromString('mail/Inbox/one.eml', "From: a@example.test\nSubject: one\nMessage-ID: <unpack-one@example.test>\n\nHello.\n");
		unset($tar);

		foreach (array('a zip holding an mbox' => array($zip_path, 'takeout.zip', 3), 'a tar' => array($tar_path, 'mail.tar', 1)) as $what => list($path, $name, $count)) {
			$run = $this->makeRun($path, $name);
			unlink($path);
			// The guessable folder in the shared temp folder, with a file in it that
			// would be taken for the archive's.
			$planted = sys_get_temp_dir() . '/joinery-mail-import-' . intval($run->key);
			mkdir($planted . '/tree', 0777, true);
			file_put_contents($planted . '/tree/.joinery-extracted', 'x');
			file_put_contents($planted . '/' . sha1($member) . '.mbox', "From x\nSubject: planted\n\nplanted\n");
			$run->writeColumns(array('mir_work_dir' => $planted));

			$importer = new MailArchiveImporter($run);
			$this->scanToEnd($importer);
			$run->load();
			check(intval($run->get('mir_total_entries')) === $count, "unpack: $what is read, and not what was planted for it", $run->get('mir_total_entries') . ' ' . $run->get('mir_error'));
			$dir = (string)$run->get('mir_work_dir');
			check(strpos($dir, MailImportRun::workRoot() . '/') === 0 && count(glob($dir . '/*')) > 0, 'unpack: into the folder of the run', $dir);
			$open = array_filter(array(MailImportRun::workRoot(), $dir), fn($d) => (fileperms($d) & 0077) !== 0);
			check(!$open, 'unpack: which no other account can open', json_encode(array_values($open)));
			$importer->cleanup();
			check(!is_dir($dir), 'unpack: and which goes with the run');
			MailImportRun::removeTree($planted);
			$run->moveTo(MailImportRun::STATE_DONE);
		}
		check(substr(sprintf('%o', MailImportRun::workRoot() === '' ? 0 : fileperms(MailImportRun::workRoot())), -3) === '700', 'unpack: the folder above is the site\'s own');
	}

	private function testScanFindsEverythingAndStoresNothing() {
		$before = $this->messageCount();
		$run = $this->makeRun('takeout.mbox', 'takeout.mbox');
		$this->mainRun = $run;

		$importer = new MailArchiveImporter($run);
		$result = $this->scanToEnd($importer);
		$run->load();

		check(!empty($result['done']), 'scan: the walk finished');
		check(intval($run->get('mir_total_entries')) === 3,
			'scan: one entry per message in the archive', 'got ' . $run->get('mir_total_entries'));
		check($this->messageCount() === $before,
			'scan: no mail is stored while scanning — that is the import phase\'s job');

		$counts = MailImportEntry::folderCounts(intval($run->key));
		$byClass = array();
		foreach ($counts as $row) {
			$byClass[$row['class']] = ($byClass[$row['class']] ?? 0) + $row['count'];
		}
		check(($byClass['spam'] ?? 0) === 1, 'scan: the spam-labelled message is classified as spam',
			json_encode($byClass));
		check(($byClass['normal'] ?? 0) === 2, 'scan: the rest are normal', json_encode($byClass));

		// Direction is settled at scan, while the headers are already in hand.
		$sent = new MultiMailImportEntry(array('run_id' => intval($run->key), 'state' => 'pending'));
		$sent->load();
		$outbound = 0;
		foreach ($sent as $entry) {
			if ((string)$entry->get('mie_direction') === 'outbound') { $outbound++; }
		}
		check($outbound === 1, 'scan: the message in Sent is recorded as outbound', 'got ' . $outbound);
	}

	private function testSelectionSkipsSpam() {
		$run = $this->mainRun;
		$run->moveTo(MailImportRun::STATE_SCANNED);

		$importer = new MailArchiveImporter($run);
		$preview = $importer->preview();
		check($preview['spam'] === 1, 'preview: the spam count is shown separately',
			json_encode($preview));
		check($preview['total'] === 3, 'preview: every message found is counted');

		// Take everything except spam, which is how the screen arrives by default.
		$skipped = $importer->applySelection(array('*'), false, false);
		$run->load();

		check($skipped === 1, 'selection: the spam message is skipped', 'got ' . $skipped);
		check((string)$run->get('mir_state') === MailImportRun::STATE_IMPORTING,
			'selection: confirming releases the run to import');
		check(intval($run->get('mir_skipped')) === 1,
			'selection: a skipped message is ACCOUNTED for, not merely absent');
		check(intval($run->get('mir_processed')) === 1,
			'selection: skipping counts as processed, so the reconciliation adds up');
	}

	private function testImportStoresAndFiles() {
		$run = $this->mainRun;
		$importer = new MailArchiveImporter($run);
		$totals = $this->importToEnd($importer);
		$run->load();

		check($totals['stored'] === 2, 'import: both selected messages are stored',
			json_encode($totals));
		check(intval($run->get('mir_stored')) === 2, 'import: the run counter agrees');

		// stored + dedup + skipped + failed must equal what the scan found.
		$accounted = intval($run->get('mir_stored')) + intval($run->get('mir_dedup'))
			+ intval($run->get('mir_skipped')) + intval($run->get('mir_failed'));
		check($accounted === intval($run->get('mir_total_entries')),
			'import: every message the scan found is accounted for',
			$accounted . ' of ' . $run->get('mir_total_entries'));

		$stored = $this->messages();
		check(count($stored) === 2, 'import: the mailbox holds exactly the imported mail',
			'got ' . count($stored));

		$byId = array();
		foreach ($stored as $m) {
			$byId[(string)$m->get('iem_message_id_header')] = $m;
		}

		$receipt = $byId['<takeout-one@example.test>'] ?? null;
		check($receipt !== null, 'import: the received message is there');
		if ($receipt) {
			check(intval($receipt->get('iem_iea_inbound_email_alias_id')) === intval($this->alias->key),
				'import: it is filed in the chosen mailbox');
			// Filing and delivery address are independent, which is the point.
			check((string)$receipt->get('iem_recipient') === 'me@example.test',
				'import: it records the address it was really delivered to, not the mailbox address',
				(string)$receipt->get('iem_recipient'));
			check((string)$receipt->get('iem_direction') === 'inbound', 'import: recorded as inbound');
			check(!$this->truthy($receipt->get('iem_is_read')),
				'import: the Unread label carried across');
			check(substr((string)$receipt->get('iem_received_time'), 0, 10) === '2015-01-05',
				'import: it sorts by its own Date header, not the import clock',
				(string)$receipt->get('iem_received_time'));
			check(strpos((string)$receipt->get('iem_body_plain'), 'Thanks for your order') !== false,
				'import: the body was parsed and stored');
			check(intval($receipt->get('iem_mir_mail_import_run_id')) === intval($run->key),
				'import: the row is tagged with its run, which is what makes undo possible');

			// A source folder that is not one of the platform's own buckets becomes
			// a label of the same name.
			$label = InboundEmailLabel::getByName(intval($this->alias->key), 'Receipts');
			check($label !== null && InboundLabelMember::isMember(intval($receipt->key), intval($label->key)),
				'import: the source label is reproduced');
		}

		$sent = $byId['<takeout-two@example.test>'] ?? null;
		check($sent !== null, 'import: the sent message is there');
		if ($sent) {
			check((string)$sent->get('iem_direction') === 'outbound',
				'import: mail from the user is filed as sent');
			check((string)$sent->get('iem_recipient') === 'friend@elsewhere.test',
				'import: sent mail records its recipient',
				(string)$sent->get('iem_recipient'));
			check($this->truthy($sent->get('iem_is_starred')), 'import: the Starred label carried across');
		}

		$run->load();
		check((string)$run->get('mir_state') === MailImportRun::STATE_IMPORTING
			|| (string)$run->get('mir_state') === MailImportRun::STATE_DONE,
			'import: the run is still governed by its state machine');
	}

	/**
	 * Imported mail is stored WHOLE, not reference-backed like an IMAP feed, so its
	 * attachments genuinely land on platform storage: each non-text part becomes a
	 * private File linked from the message's manifest.
	 *
	 * The File carries the email_attachment origin tag, which is what keeps it out
	 * of the member's Drive listing and quota — an attachment is not something the
	 * user put in their Drive, and a mailbox import of thirty thousand messages must
	 * not silently fill it.
	 */
	private function testAttachmentsBecomeTaggedFiles() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_message_attachments_class.php'));

		$run = $this->makeRun('with_attachment.eml', 'photo.eml');
		$importer = new MailArchiveImporter($run);
		$this->scanToEnd($importer);
		$run->load();
		$run->moveTo(MailImportRun::STATE_SCANNED);
		$importer->applySelection(array('*'), true, true);
		$totals = $this->importToEnd($importer);

		check($totals['stored'] === 1, 'attachments: the message stored', json_encode($totals));

		$stmt = $this->db->prepare('SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			WHERE iem_message_id_header = ? AND iem_iea_inbound_email_alias_id = ?');
		$stmt->execute(array('<attach-one@example.test>', intval($this->alias->key)));
		$messageId = intval($stmt->fetchColumn());
		check($messageId > 0, 'attachments: the message row exists');
		if ($messageId <= 0) {
			return;
		}

		$manifest = new MultiInboundMessageAttachment(array('message_id' => $messageId, 'file_backed' => true));
		$manifest->load();
		check(count($manifest) === 1, 'attachments: the attachment was split out into a File',
			'manifest rows: ' . count($manifest));

		foreach ($manifest as $att) {
			$fileId = intval($att->get('ima_fil_file_id'));
			check($fileId > 0, 'attachments: the manifest row points at a File');

			$file = new File($fileId, TRUE);
			// Through the accessor, not a fil_size column — there is no such column,
			// because the byte count belongs to the shared blob.
			check($file->key && $file->size_bytes() > 0,
				'attachments: the File has real bytes, so the import stored them rather than a reference',
				'size_bytes: ' . ($file->key ? $file->size_bytes() : 'no file'));
			check((string)$file->get('fil_source') === AttachmentByteCustody::FILE_SOURCE,
				'attachments: the File is tagged email_attachment, so it stays out of Drive',
				(string)$file->get('fil_source'));
			check((bool)$file->get('fil_private'),
				'attachments: the File is private — mail attachments are never reachable by URL');
			$this->file_ids[] = $fileId;
		}

		// Undo has to reclaim those bytes too, or reversing an import would leave
		// its attachments behind on disk forever.
		$importer->undo();
		$stmt->execute(array('<attach-one@example.test>', intval($this->alias->key)));
		check($stmt->fetchColumn() === false, 'attachments: undo removed the message');

		$after = new MultiInboundMessageAttachment(array('message_id' => $messageId));
		$after->load();
		check(count($after) === 0, 'attachments: undo took the manifest rows with it',
			'left behind: ' . count($after));
	}

	private function testFiltersDoNotRun() {
		// A filter that would catch everything, of the kind that fires a visible
		// side effect. Imported mail must pass it by: the archive already reflects
		// whatever filtering its source applied, and firing live rules on years-old
		// mail would act on messages nobody just received.
		$filter = new InboundEmailFilter(NULL);
		$filter->set('ief_ied_inbound_email_domain_id', $this->domain_id);
		$filter->set('ief_iea_inbound_email_alias_id', intval($this->alias->key));
		$filter->set('ief_name', 'catch everything ' . $this->suffix);
		$filter->set('ief_is_enabled', true);
		$filter->set('ief_match_subject', 'a');   // matches any subject containing "a"
		$filter->set('ief_action_archive', true);
		$filter->set('ief_action_mark_spam', true);
		$filter->save();
		$filter->load();

		$run = $this->makeRun('proton/user@example.test/aaa.eml', 'statement.eml');
		$importer = new MailArchiveImporter($run);
		$this->scanToEnd($importer);
		$run->load();
		$run->moveTo(MailImportRun::STATE_SCANNED);
		$importer->applySelection(array('*'), true, true);
		$this->importToEnd($importer);

		$stmt = $this->db->prepare('SELECT iem_is_archived, iem_spam_verdict FROM iem_inbound_email_messages
			WHERE iem_message_id_header = ? AND iem_iea_inbound_email_alias_id = ?');
		$stmt->execute(array('<proton-aaa@example.test>', intval($this->alias->key)));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);

		check($row !== false, 'filters: the imported message stored');
		if ($row !== false) {
			check(!$this->truthy($row['iem_is_archived']),
				'filters: the archive action did NOT fire on imported mail');
			check((string)$row['iem_spam_verdict'] !== 'spam',
				'filters: the mark-spam action did NOT fire on imported mail',
				(string)$row['iem_spam_verdict']);
		}

		try { $filter->permanent_delete(); } catch (\Throwable $e) {}
	}

	private function testReimportDedups() {
		$before = $this->messageCount();

		// The same archive again, as a brand new run — exactly what happens when
		// somebody imports twice by accident, or a run is retried after a crash.
		$run = $this->makeRun('takeout.mbox', 'takeout-again.mbox');
		$importer = new MailArchiveImporter($run);
		$this->scanToEnd($importer);
		$run->load();
		$run->moveTo(MailImportRun::STATE_SCANNED);
		$importer->applySelection(array('*'), false, false);
		$totals = $this->importToEnd($importer);
		$run->load();

		check($totals['stored'] === 0, 'reimport: nothing new is stored', json_encode($totals));
		check($totals['dedup'] === 2, 'reimport: both messages are recognised as already here',
			json_encode($totals));
		check($this->messageCount() === $before,
			'reimport: the mailbox is unchanged', $this->messageCount() . ' vs ' . $before);

		// The second run must not have tagged anything, or undoing IT would remove
		// mail the FIRST run brought in.
		$stmt = $this->db->prepare('SELECT COUNT(*) FROM iem_inbound_email_messages
			WHERE iem_mir_mail_import_run_id = ?');
		$stmt->execute(array(intval($run->key)));
		check(intval($stmt->fetchColumn()) === 0,
			'reimport: a deduped message is never tagged, so undo cannot remove mail it did not create');
	}

	/**
	 * The platform's dedup key has no mailbox in it — a message is stored once,
	 * site-wide. So importing the same archive into a SECOND mailbox meets mail
	 * that is already there, and that has to read as a duplicate rather than as a
	 * failure. It surfaces through the model's own pre-validation rather than the
	 * database constraint, which is the path that used to be unhandled.
	 */
	private function testCrossMailboxDedupIsNotAFailure() {
		$second = new InboundEmailAlias(NULL);
		$second->set('iea_ied_inbound_email_domain_id', $this->domain_id);
		$second->set('iea_alias', 'other' . $this->suffix);
		$second->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
		$second->set('iea_is_enabled', true);
		$second->prepare();
		$second->save();
		$second->load();

		$run = $this->makeRun('takeout.mbox', 'second-mailbox.mbox');
		$run->writeColumns(array('mir_iea_inbound_email_alias_id' => intval($second->key)));
		$run->load();

		$importer = new MailArchiveImporter($run);
		$this->scanToEnd($importer);
		$run->load();
		$run->moveTo(MailImportRun::STATE_SCANNED);
		$importer->applySelection(array('*'), false, false);
		$totals = $this->importToEnd($importer);

		check($totals['failed'] === 0,
			'cross-mailbox: mail already on the site is not reported as a failure',
			json_encode($totals));
		check($totals['dedup'] === 2,
			'cross-mailbox: it is reported as a duplicate instead', json_encode($totals));

		$stmt = $this->db->prepare("SELECT mie_reason FROM mie_mail_import_entries
			WHERE mie_mir_mail_import_run_id = ? AND mie_state = 'dedup' LIMIT 1");
		$stmt->execute(array(intval($run->key)));
		check(stripos((string)$stmt->fetchColumn(), 'already') !== false,
			'cross-mailbox: the entry says so in words the user can act on');

		// D2 (specs/mail_import_loss_proof.md). This is the ONE dedup outcome that
		// can legitimately mean "this mailbox does not hold it", so it must never be
		// recorded blind. Every entry has to name the row it collided with, and say
		// that the row lives somewhere else.
		$stmt = $this->db->prepare("SELECT mie_reason, mie_iem_inbound_email_message_id
			FROM mie_mail_import_entries
			WHERE mie_mir_mail_import_run_id = ? AND mie_state = 'dedup'");
		$stmt->execute(array(intval($run->key)));
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		$named = 0;
		$elsewhere = 0;
		foreach ($rows as $row) {
			if (intval($row['mie_iem_inbound_email_message_id']) > 0) { $named++; }
			if (strncmp((string)$row['mie_reason'], MailImportEntry::REASON_DEDUP_ELSEWHERE,
					strlen(MailImportEntry::REASON_DEDUP_ELSEWHERE)) === 0) {
				$elsewhere++;
			}
		}
		check($named === count($rows) && count($rows) > 0,
			'cross-mailbox: every duplicate names WHICH message it duplicated',
			$named . ' of ' . count($rows) . ' carry a message id');
		check($elsewhere === count($rows),
			'cross-mailbox: and says the copy is in another mailbox, which is the finding',
			$elsewhere . ' of ' . count($rows));

		// The reconciliation reads these back by prefix, so a reason that drifts out
		// of the shared set would silently empty a report section.
		foreach ($rows as $row) {
			$matched = false;
			foreach (MailImportEntry::SUSPICIOUS_REASONS as $prefix) {
				if (strncmp((string)$row['mie_reason'], $prefix, strlen($prefix)) === 0) {
					$matched = true;
					break;
				}
			}
			check($matched, 'cross-mailbox: the reason is one the reconciliation recognises',
				(string)$row['mie_reason']);
			break;
		}

		// Prefix matching is only sound while no reason opens with another one's
		// text. Break that and a report section silently absorbs the wrong rows —
		// which reads as a clean run rather than as a bug.
		$reasons = array(
			MailImportEntry::REASON_DEDUP_HERE,
			MailImportEntry::REASON_DEDUP_RACE,
			MailImportEntry::REASON_DEDUP_ELSEWHERE,
			MailImportEntry::REASON_DEDUP_UNRESOLVABLE,
			MailImportEntry::REASON_DEDUP_NO_MANIFEST,
		);
		$collisions = array();
		foreach ($reasons as $a) {
			foreach ($reasons as $b) {
				if ($a !== $b && strncmp($a, $b, strlen($b)) === 0) {
					$collisions[] = "\"$b\" is a prefix of \"$a\"";
				}
			}
		}
		check(!$collisions, 'dedup reasons: no reason opens with another one, so prefix matching is sound',
			implode('; ', $collisions));

		try { $second->permanent_delete(); } catch (\Throwable $e) {}
	}

	private function testCorruptEntryFailsAlone() {
		$run = $this->makeRun('truncated.mbox', 'damaged.mbox');
		$importer = new MailArchiveImporter($run);
		$this->scanToEnd($importer);
		$run->load();

		// Point one entry at a position the archive does not have, leaving the real
		// one alone. One unreadable message must not cost the rest of the batch —
		// which is the whole reason failures are recorded per entry.
		$this->db->prepare("INSERT INTO mie_mail_import_entries
			(mie_mir_mail_import_run_id, mie_locator, mie_ordinal, mie_source_folder,
			 mie_direction, mie_class, mie_state)
			VALUES (?, 'not-a-position', 99, 'Inbox', 'inbound', 'normal', 'pending')")
			->execute(array(intval($run->key)));
		$run->writeColumns(array('mir_total_entries' => intval($run->get('mir_total_entries')) + 1));

		$run->moveTo(MailImportRun::STATE_SCANNED);
		$importer->applySelection(array('*'), true, true);
		$totals = $this->importToEnd($importer);
		$run->load();

		check($totals['failed'] === 1, 'failure: the unreadable entry failed', json_encode($totals));
		check($totals['stored'] === 1, 'failure: the readable entry still stored', json_encode($totals));

		$stmt = $this->db->prepare("SELECT mie_reason FROM mie_mail_import_entries
			WHERE mie_mir_mail_import_run_id = ? AND mie_state = 'failed'");
		$stmt->execute(array(intval($run->key)));
		$reason = (string)$stmt->fetchColumn();
		check($reason !== '', 'failure: the entry records WHY it failed, not just that it did', $reason);
	}

	/**
	 * B68. A batch writes each entry's outcome as it decides it, but used to add
	 * the batch's counts only at its end; a batch that died part way left messages
	 * stored and uncounted, and the run finished short (98,296 found, 97,914
	 * processed, nothing failed). The counters are now recounted from the
	 * entries, so the run that follows the dead batch counts its work too.
	 */
	private function testDeadBatchLosesNoCounts() {
		$run = $this->makeRun('takeout.mbox', 'dead-batch.mbox');
		$importer = new MailArchiveImporter($run);
		$this->scanToEnd($importer);
		$run->moveTo(MailImportRun::STATE_SCANNED);
		$importer->applySelection(array('*'), true, true);

		// The dead batch: one entry decided and written, its count never added.
		$stmt = $this->db->prepare("SELECT mie_mail_import_entry_id FROM mie_mail_import_entries
			WHERE mie_mir_mail_import_run_id = ? AND mie_state = 'pending' ORDER BY mie_ordinal LIMIT 1");
		$stmt->execute(array(intval($run->key)));
		MailImportEntry::recordOutcome(intval($stmt->fetchColumn()), MailImportEntry::STATE_FAILED, 'the batch died here');

		$this->importToEnd($importer);
		$importer->finish();
		$run->load();
		$counts = MailImportEntry::stateCounts(intval($run->key));
		check(intval($run->get('mir_processed')) === intval($run->get('mir_total_entries'))
			&& intval($run->get('mir_total_entries')) === array_sum($counts)
			&& intval($run->get('mir_failed')) === intval($counts['failed'] ?? 0) && intval($run->get('mir_failed')) >= 1,
			'dead batch: the run counts the entry the dead batch decided, and processed reaches total',
			'run ' . json_encode(array($run->get('mir_processed'), $run->get('mir_total_entries'), $run->get('mir_failed'))) . ' entries ' . json_encode($counts));
		$service = new MailImportService(MailboxViewer::forUser(intval($this->holder->key), 0));
		check(!isset($service->describe($run)['attention']['unaccounted']),
			'dead batch: a finished run whose every entry is decided reports nothing unaccounted');

		// And the tripwire still fires on a real gap: an entry left undecided under DONE.
		$this->db->prepare("UPDATE mie_mail_import_entries SET mie_state = 'pending'
			WHERE mie_mail_import_entry_id = (SELECT mie_mail_import_entry_id FROM mie_mail_import_entries
				WHERE mie_mir_mail_import_run_id = ? AND mie_state = 'stored' LIMIT 1)")->execute(array(intval($run->key)));
		MailImportRun::recount(intval($run->key));
		$run->load();
		$attention = $service->describe($run)['attention'] ?? array();
		check(($attention['unaccounted'] ?? 0) === 1, 'dead batch: an entry never decided under a finished run is unaccounted for',
			json_encode($attention));
	}

	private function testUndoRemovesOnlyWhatItCreated() {
		$run = $this->mainRun;
		$run->load();

		// Something the import did not create, standing right beside its mail.
		$bystander = new InboundEmailMessage(NULL);
		$bystander->set('iem_ied_inbound_email_domain_id', $this->domain_id);
		$bystander->set('iem_iea_inbound_email_alias_id', intval($this->alias->key));
		$bystander->set('iem_sender', 'someone@elsewhere.test');
		$bystander->set('iem_recipient', (string)$this->alias->get_full_address());
		$bystander->set('iem_subject', 'Arrived normally');
		$bystander->set('iem_message_id_header', '<bystander-' . $this->suffix . '@example.test>');
		$bystander->save();
		$bystander->load();

		$stmt = $this->db->prepare('SELECT COUNT(*) FROM iem_inbound_email_messages
			WHERE iem_mir_mail_import_run_id = ?');
		$stmt->execute(array(intval($run->key)));
		$tagged = intval($stmt->fetchColumn());
		check($tagged === 2, 'undo: the run created two messages going in', 'got ' . $tagged);

		$importer = new MailArchiveImporter($run);
		$result = $importer->undo();
		$run->load();

		check($result['removed'] === 2, 'undo: it removed exactly what the run created',
			json_encode($result));
		check($result['failed'] === 0, 'undo: nothing resisted removal');
		check((string)$run->get('mir_state') === MailImportRun::STATE_UNDONE,
			'undo: the run is marked reversed');

		$stmt->execute(array(intval($run->key)));
		check(intval($stmt->fetchColumn()) === 0, 'undo: no tagged message survives');

		$survivor = new InboundEmailMessage(intval($bystander->key), TRUE);
		check($survivor->key && (string)$survivor->get('iem_subject') === 'Arrived normally',
			'undo: mail that arrived normally is untouched');

		// The run keeps its entries, so the report of what happened outlives the
		// reversal.
		$entries = new MultiMailImportEntry(array('run_id' => intval($run->key)));
		$entries->load();
		check(count($entries) === 3, 'undo: the run keeps its record of what it did',
			'got ' . count($entries));

		try { $bystander->permanent_delete(); } catch (\Throwable $e) {}
	}

	/**
	 * What happens to the source archive once an import is over.
	 *
	 * An archive is routinely hundreds of megabytes, so keeping every one forever
	 * leaks exactly the resource this feature is most expensive in. But deleting on
	 * completion is worse: undoing an import and running it again is a normal thing
	 * to do and needs the same bytes. Hence a grace period, and the three
	 * properties that make it safe.
	 */
	private function testArchiveRetention() {

		// 1. A live run's archive is never taken, whatever the retention window.
		$live = $this->makeRun('takeout.mbox', 'still-going.mbox');
		$refused = (new MailArchiveImporter($live))->discardArchive();
		check(empty($refused['ok']),
			'retention: a run still importing keeps its archive — it is the only copy',
			json_encode($refused));

		// 2. A finished run inside the grace period keeps its archive, so an undo
		//    and re-run is still possible.
		$recent = $this->makeRun('takeout.mbox', 'just-finished.mbox');
		$recent->moveTo(MailImportRun::STATE_DONE);
		$kept = MailImportRun::finishedBefore(7);
		check(!in_array(intval($recent->key), $kept, true),
			'retention: a run that finished moments ago is not swept');

		// 3. Past the window it is collected.
		$this->db->prepare("UPDATE mir_mail_import_runs SET mir_finish_time = now() - INTERVAL '30 days'
			WHERE mir_mail_import_run_id = ?")->execute(array(intval($recent->key)));
		check(in_array(intval($recent->key), MailImportRun::finishedBefore(7), true),
			'retention: a run finished long ago is swept');

		$file_id = intval($recent->get('mir_fil_file_id'));
		$result = (new MailArchiveImporter($recent))->discardArchive();
		check(!empty($result['ok']) && $result['freed'] > 0,
			'retention: discarding reclaims the bytes', json_encode($result));

		$stmt = $this->db->prepare('SELECT 1 FROM fil_files WHERE fil_file_id = ? AND fil_delete_time IS NULL');
		$stmt->execute(array($file_id));
		check($stmt->fetchColumn() === false, 'retention: the archive file is gone');

		$recent->load();
		check($recent->get('mir_fil_file_id') === null,
			'retention: the run no longer points at bytes that do not exist');

		// The run itself SURVIVES: the report of what was imported outlives the
		// archive it came from.
		check((string)$recent->get('mir_state') === MailImportRun::STATE_DONE,
			'retention: the run and its report survive losing the archive');

		// 4. An archive the user picked from their own Drive is released, never
		//    deleted — the importer reclaims only what the importer created.
		$owned = $this->makeRun('takeout.mbox', 'from-my-drive.mbox');
		$owned_file = intval($owned->get('mir_fil_file_id'));
		$this->db->prepare('UPDATE fil_files SET fil_source = ? WHERE fil_file_id = ?')
			->execute(array(File::SOURCE_DRIVE, $owned_file));
		$owned->moveTo(MailImportRun::STATE_DONE);

		$released = (new MailArchiveImporter($owned))->discardArchive();
		check(!empty($released['ok']) && intval($released['freed']) === 0,
			'retention: a Drive-picked archive frees nothing because it is not deleted',
			json_encode($released));

		$stmt->execute(array($owned_file));
		check($stmt->fetchColumn() !== false,
			'retention: the user still has their own file');

		$live->moveTo(MailImportRun::STATE_DONE);
	}

	/**
	 * One import at a time, and the form that remembers what you told it.
	 *
	 * Both are decisions MailImportService makes, so both are checked there rather
	 * than through the page: `mailbox/mail_import_start` refuses on exactly this
	 * answer, and the panel hides the start form on exactly this answer, so the
	 * rule holding here is the rule holding in both places.
	 *
	 * The interesting case is `scanned`. Nothing is moving — the run has stopped to
	 * ask which folders to bring — and a naive "is anything running" would hand the
	 * slot back and let a second import be started on top of an unanswered question.
	 */
	private function testOneImportAtATime() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailImportService.php'));

		// Settle everything this test made first, so the slot is provably free
		// before the rule is exercised on a run of its own.
		if ($this->run_ids) {
			$this->db->exec("UPDATE mir_mail_import_runs SET mir_state = 'done'
				WHERE mir_mail_import_run_id IN (" . implode(',', array_map('intval', $this->run_ids)) . ")");
		}

		$service = new MailImportService(
			MailboxViewer::forUser(intval($this->holder->key), 0));

		check($service->activeRun() === null,
			'one at a time: with nothing going, the start form is offered');

		$run = $this->makeRun('takeout.mbox', 'slot-holder.mbox');
		$active = $service->activeRun();
		check($active !== null && $active['id'] === intval($run->key),
			'one at a time: a queued run holds the slot',
			json_encode($active));

		$run->moveTo(MailImportRun::STATE_SCANNED);
		$active = $service->activeRun();
		check($active !== null && $active['id'] === intval($run->key) && !empty($active['can_choose']),
			'one at a time: a run waiting to be answered still holds the slot',
			json_encode($active));

		$run->moveTo(MailImportRun::STATE_DONE);
		check($service->activeRun() === null,
			'one at a time: finishing hands the slot back');

		// And what the next form opens on: the mailbox and the address list that
		// run used, not the defaults the very first import started from.
		$last = $service->lastChoices();
		check($last !== null && $last['alias_id'] === intval($this->alias->key),
			'remembered: the next form opens on the mailbox last imported into',
			json_encode($last));
		check($last !== null && $last['own_addresses'] === "me@example.test\nold@example.test",
			'remembered: and on the addresses declared for it',
			json_encode($last));
	}

	private function truthy($v): bool {
		return ($v === true || $v === 't' || $v === 1 || $v === '1' || $v === 'true');
	}

	// --------------------------------------------------------------- teardown

	/**
	 * The fixture messages carry FIXED Message-IDs, and the platform's dedup key
	 * has no mailbox in it — a message is stored once, site-wide. So a leftover
	 * copy from any earlier run (or from someone importing the same fixture by
	 * hand) would dedup this run's mail and the assertions would be measuring the
	 * leftovers. Clear them by id, not just by this test's own domain.
	 */
	private function preClean() {
		try {
			$dids = $this->db->query("SELECT ied_inbound_email_domain_id FROM ied_inbound_email_domains
				WHERE ied_domain LIKE 'import-test-%'")->fetchAll(PDO::FETCH_COLUMN);
			foreach ($dids as $did) {
				$this->purgeDomain(intval($did));
			}
			$this->purgeFixtureMessages();
		} catch (\Throwable $e) {}
	}

	/** Every message any import of these fixtures could have created, anywhere. */
	private function purgeFixtureMessages(): void {
		$ids = array('<takeout-one@example.test>', '<takeout-two@example.test>',
			'<takeout-three@example.test>', '<truncated-one@example.test>',
			'<proton-aaa@example.test>', '<proton-bbb@example.test>',
			'<apple-one@example.test>', '<maildir-one@example.test>', '<attach-one@example.test>');
		$in = implode(',', array_map(array($this->db, 'quote'), $ids));

		$this->db->exec("DELETE FROM ilm_inbound_label_members WHERE ilm_iem_inbound_email_message_id IN
			(SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			 WHERE iem_message_id_header IN ($in))");
		$this->db->exec("UPDATE mie_mail_import_entries SET mie_iem_inbound_email_message_id = NULL
			WHERE mie_iem_inbound_email_message_id IN
			(SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			 WHERE iem_message_id_header IN ($in))");
		$this->db->exec("DELETE FROM iem_inbound_email_messages WHERE iem_message_id_header IN ($in)");
		// Synthesized ids for the fixture with no Message-ID of its own.
		$this->db->exec("DELETE FROM iem_inbound_email_messages WHERE iem_message_id_header LIKE '%@import.invalid'");
	}

	private function purgeDomain(int $domainId): void {
		$aids = $this->db->query("SELECT iea_inbound_email_alias_id FROM iea_inbound_email_aliases
			WHERE iea_ied_inbound_email_domain_id = " . $domainId)->fetchAll(PDO::FETCH_COLUMN);
		if ($aids) {
			$ain = implode(',', array_map('intval', $aids));
			$this->db->exec("DELETE FROM mie_mail_import_entries WHERE mie_mir_mail_import_run_id IN
				(SELECT mir_mail_import_run_id FROM mir_mail_import_runs
				 WHERE mir_iea_inbound_email_alias_id IN ($ain))");
			$this->db->exec("DELETE FROM mir_mail_import_runs WHERE mir_iea_inbound_email_alias_id IN ($ain)");
			$this->db->exec("DELETE FROM ilm_inbound_label_members WHERE ilm_iem_inbound_email_message_id IN
				(SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
				 WHERE iem_iea_inbound_email_alias_id IN ($ain))");
			// A label belongs to one mailbox, so every label of these fixture
			// mailboxes is one this suite's runs made.
			$this->db->exec("DELETE FROM ilm_inbound_label_members WHERE ilm_ilb_inbound_email_label_id IN
				(SELECT ilb_inbound_email_label_id FROM ilb_inbound_email_labels WHERE ilb_iea_inbound_email_alias_id IN ($ain))");
			$this->db->exec("DELETE FROM ilb_inbound_email_labels WHERE ilb_iea_inbound_email_alias_id IN ($ain)");
			$this->db->exec("DELETE FROM ief_inbound_email_filters WHERE ief_iea_inbound_email_alias_id IN ($ain)");
		}
		$this->db->exec("DELETE FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = " . $domainId);
		$this->db->exec("DELETE FROM iea_inbound_email_aliases WHERE iea_ied_inbound_email_domain_id = " . $domainId);
		$this->db->exec("DELETE FROM ied_inbound_email_domains WHERE ied_inbound_email_domain_id = " . $domainId);
	}

	private function tearDown() {
		try {
			$this->db->exec("DELETE FROM evl_event_logs WHERE evl_event LIKE '"
				. MailArchiveImporter::RUN_EVENT . "%' AND evl_note LIKE '%takeout%'");

			foreach ($this->run_ids as $rid) {
				// A run that stopped at `scanned` keeps its working area for the
				// user's choice; with the row gone nothing would ever claim it.
				try {
					(new MailArchiveImporter(new MailImportRun(intval($rid), TRUE)))->cleanup();
				} catch (\Throwable $e) {}
				$this->db->exec('DELETE FROM mie_mail_import_entries WHERE mie_mir_mail_import_run_id = ' . intval($rid));
				$this->db->exec('DELETE FROM mir_mail_import_runs WHERE mir_mail_import_run_id = ' . intval($rid));
			}
			if ($this->alias) {
				InboundEmailMailboxGrant::sync_for_alias(intval($this->alias->key), array());
			}
			if ($this->domain_id) {
				$this->purgeDomain(intval($this->domain_id));
			}
			$this->purgeFixtureMessages();

			// Runs reaching `scanned` or `done` announce themselves to their owner,
			// so a test run leaves real notifications in a real person's list. Clear
			// the ones this suite's fixtures produced.
			$this->db->exec("DELETE FROM ntf_notifications
				WHERE ntf_link = '/profile/mailbox/import'
				  AND (ntf_title LIKE '%.mbox %' OR ntf_title LIKE '%.eml %'
				       OR ntf_title LIKE 'task-driven%' OR ntf_title LIKE 'damaged%'
				       OR ntf_title LIKE 'photo.eml%' OR ntf_title LIKE 'second-mailbox%'
				       OR ntf_title LIKE 'queued-behind%' OR ntf_title LIKE 'statement.eml%')");

			foreach ($this->file_ids as $fid) {
				try {
					$file = new File(intval($fid), TRUE);
					if ($file->key) { $file->permanent_delete(); }
				} catch (\Throwable $e) {}
			}
			@rmdir(MailImportRun::workRoot());
		} catch (\Throwable $e) {
			// A teardown that cannot clean up is this suite's OWN failure. Left
			// silent, its debris reds referential_integrity later with no leaker
			// named; red HERE, in the suite that knows whose rows they are.
			check(false, 'fixtures cleaned up at teardown', $e->getMessage());
		}
	}

}

$test = new MailArchiveImportTest();
$test->run();
harness_finish();
