<?php
/**
 * MailArchiveImporter - the engine behind one import run.
 *
 * Three phases, each resumable, none of which ever holds the archive in memory:
 *
 * SCAN walks the source once and writes one mie_ entry per message. It stores no
 * mail. When it finishes the run stops at `scanned` and waits for the user, who
 * has now been shown exact counts rather than an estimate.
 *
 * IMPORT works the entries in bounded batches, oldest first. Per entry: read the
 * bytes back at their locator, resolve who the message was for, store it,
 * reproduce the source's labels and read state, record the outcome on the entry.
 *
 * UNDO permanently deletes every message the run created, and only those.
 *
 * Almost none of the storing is new code. Live delivery already parses bodies,
 * splits attachments into private Files, computes thread keys, seals content to
 * the owner's vault, and treats a unique violation as a successful dedup — so the
 * importer points the existing store path at a different source of bytes and
 * inherits all of it. What it adds is the accounting.
 *
 * Two properties of the existing schema carry the design. Dedup is keyed on the
 * message id, so re-running an import over the same archive stores nothing new
 * and resume-after-a-crash costs at most a batch. And a message's mailbox
 * (iem_iea_inbound_email_alias_id) is independent of the address it records
 * (iem_recipient), so mail can be filed where the user wants it while still
 * saying honestly where it was delivered.
 *
 * See specs/mail_archive_import.md.
 *
 * @version 1.15 - applySelection() is one transaction, and refuses a run that is no longer waiting
 * @version 1.14 - the working area is the run's own (MailImportRun::workDir())
 * @version 1.13 - a scan passes on what it left out of the archive (left_out, left_out_names)
 * @version 1.12 - the run's counters are recounted from the entries after each batch (B68)
 * @version 1.11 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.10 - labels are the run's mailbox's (mailbox_per_mailbox_labels.md)
 * @version 1.9
 * @changelog 1.9 - readerAndPath() retired with the To/Cc backfill
 * @changelog 1.8 - readerAndPath(): the run's archive opened for a reader outside the
 *   import (TEMPORARY caller: AddressListBackfill, specs/mailbox_to_cc_lists.md § 5b;
 *   remove with it)
 * @changelog 1.7 - importBatch() time-boxes every entry (ENTRY_TIMEOUT_SECONDS,
 *   SIGALRM): a message that sends any parser into a loop becomes one failed
 *   entry with a reason, never a cron worker pinned until someone notices.
 * @changelog 1.6 - a seal-target refusal HOLDS the batch (entries stay pending,
 *   the run stays importing) instead of failing every remaining entry of a
 *   repairable mailbox
 * @version 1.5
 * @changelog 1.5 - estimatedStorageBytes()/storageTargets(): what an import will
 *   cost on disk and where it lands, so the run can be refused before it starts
 *   and held mid-flight rather than filling the filesystem.
 * @changelog 1.4 - every duplicate names WHICH message it duplicated and where
 *   that message lives (D2/D3, specs/mail_import_loss_proof.md). A site-wide
 *   collision is no longer recorded blind, and a stored copy that lists no
 *   attachments under an archive copy that has some is called out rather than
 *   accepted.
 * @changelog 1.3 - the adoption machinery moved to AttachmentByteCustody so
 *   the live SMTP dedup path adopts too; parts now stream to disk instead of
 *   materializing in memory.
 * @changelog 1.2 - a deduped message hands over its attachment bytes rather
 *   than dropping them (specs/mailbox_attachment_byte_custody.md), so
 *   connecting IMAP and importing an archive reach the same end state in
 *   either order.
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/data/mail_import_runs_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/mail_import_entries_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_label_members_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailRunRecord.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/import/MailArchiveReaderRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/import/MailImportIdentity.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

class MailArchiveImporter {

	/** evl_event value for the run record. */
	const RUN_EVENT = 'mail_archive_import';

	/** Entries written to the database per INSERT while scanning. */
	const ENTRY_INSERT_CHUNK = 500;

	/** Imported mail carries no verdict this deployment can vouch for. */
	const IMPORT_AUTH = array('dkim' => 'unverified', 'spf' => 'unverified',
		'dmarc' => 'unverified', 'source' => 'none');

	/**
	 * Wall-clock seconds one entry may take before it is failed and the batch
	 * moves on. Generous by an order of magnitude — the biggest legitimate
	 * message observed (28 MB with attachments, sealed) stores in seconds —
	 * because its job is not pacing, it is making an infinite loop survivable.
	 * A cron worker has no execution limit, so without this a single message
	 * that hangs a parser wedges the import (and its "already running" lock)
	 * until a person finds the pinned process.
	 */
	const ENTRY_TIMEOUT_SECONDS = 300;

	/** @var MailImportRun */
	private $run;
	/** @var InboundEmailAlias|null */
	private $alias = null;
	/** @var InboundEmailDomain|null */
	private $domain = null;
	/** @var InboundEmailRouter|null */
	private $router = null;
	/** @var MailArchiveReader|null */
	private $reader = null;
	/** @var string|null */
	private $path = null;

	public function __construct(MailImportRun $run) {
		$this->run = $run;
	}

	public function run(): MailImportRun {
		return $this->run;
	}

	// ------------------------------------------------------------------ source

	/**
	 * Where this run may expand things it cannot read in place, and nothing more:
	 * the path is NAMED here but deliberately not created.
	 *
	 * Most formats never need it — an mbox is seeked directly and a zip of saved
	 * messages is read through the stream wrapper — so creating it up front left an
	 * empty directory behind for every import that had no use for one. The two
	 * readers that do expand (a zip holding an mbox, a tar) create it at the moment
	 * they write, which means a directory existing is now evidence that something
	 * was actually put in it.
	 */
	public function workDir(): string {
		// A run that began in another folder starts over in this one: only what is
		// unpacked here is known to be the archive's.
		$dir = $this->run->workDir();
		if ((string)$this->run->get('mir_work_dir') !== $dir) {
			$this->run->writeColumns(array('mir_work_dir' => $dir));
		}
		return $dir;
	}

	/**
	 * Where the archive's bytes are, and the reader that understands them.
	 *
	 * A Drive file whose folder is encrypted is refused rather than hidden: its
	 * plaintext exists only in the browser, so the server genuinely cannot read it,
	 * and a user who cannot find their archive is worse off than one told why.
	 */
	private function open(): void {
		if ($this->reader !== null) {
			return;
		}
		$file = new File(intval($this->run->get('mir_fil_file_id')), TRUE);
		if (!$file->key) {
			throw new RuntimeException('The archive file is no longer available.');
		}
		if ($file->is_encrypted()) {
			throw new RuntimeException(self::ENCRYPTED_FILE_REASON);
		}
		if ($file->is_sealed()) {
			throw new RuntimeException(self::SEALED_FILE_REASON);
		}

		$path = $file->get_filesystem_path();
		if (!is_file($path)) {
			throw new RuntimeException('The archive file could not be found on this server.');
		}

		$name = (string)($this->run->get('mir_source_name') ?: $file->get('fil_title') ?: $file->get('fil_name'));

		// A run that already knows its format keeps it, so a re-detect on a later
		// pass can never silently switch readers mid-import and invalidate every
		// locator already written.
		$key = (string)$this->run->get('mir_format');
		$reader = $key !== '' ? MailArchiveReaderRegistry::fromKey($key) : MailArchiveReaderRegistry::detect($path, $name);
		if ($reader === null) {
			throw new RuntimeException('That file is not a mail archive this platform can read. '
				. 'Supported: ' . implode(', ', MailArchiveReaderRegistry::acceptedExtensions()) . '.');
		}
		$refusal = $reader->refusal();
		if ($refusal !== null) {
			throw new RuntimeException($refusal);
		}

		// The name the person uploaded, not the one on disk — the file store appends
		// a uniquifier, and a folder named after it is unreadable noise.
		$reader->setSourceName($name);

		$this->reader = $reader;
		$this->path = $reader->prepare($path, $this->workDir());
	}

	const ENCRYPTED_FILE_REASON = 'That file is in a Fortress folder, so only your browser can read it — '
		. 'the server cannot. Put a copy in a Standard folder and import that.';

	// A Private file's bytes are sealed on disk and open only inside the owner's
	// unlock window; an import runs as a background job, which by design has no
	// window (docs/sealed_vault.md). Refused rather than half-worked.
	const SEALED_FILE_REASON = 'That file is in a Private folder, so it can only be opened while you are '
		. 'signed in and unlocked — an import runs in the background. Put a copy in a Standard folder and import that.';

	// ------------------------------------------------------------- disk budget

	/**
	 * Bytes an import writes for every byte of archive it reads.
	 *
	 * An archive is not copied — it is unpacked into more places than it came
	 * from, and the total is larger than the source:
	 *
	 *   - the RFC822 raw of every stored message, which is essentially the archive
	 *     again minus its separators (RawMessageStore, {site_root}/storage/)
	 *   - every attachment, extracted and stored as its own File. Those bytes are
	 *     already inside the raw, so they are stored TWICE overall — and they
	 *     shrink on the way out, since MIME carries them base64-encoded at about
	 *     4 bytes per 3
	 *   - the message rows themselves: headers and the plain/html bodies
	 *
	 * Measured against a real Gmail Takeout rather than guessed: a 6.3 GB archive
	 * of 98,296 messages carried 3.33 GB of decoded attachments, so raw + attachments
	 * alone came to about 1.5x, and the body columns take it past that. 2x is the
	 * honest round number, and erring high is the safe direction for a check whose
	 * whole purpose is to refuse before the disk is gone.
	 */
	const STORAGE_MULTIPLIER = 2;

	/** What importing an archive of this size will cost on disk, in bytes. */
	public static function estimatedStorageBytes(int $archiveBytes): int {
		return max(0, $archiveBytes) * self::STORAGE_MULTIPLIER;
	}

	/**
	 * The directories an import writes into, for a free-space question.
	 *
	 * Two of them, and they are not guaranteed to share a filesystem: raw messages
	 * go to {site_root}/storage/, attachments to the configured upload directory.
	 * A deployment that mounts one of those separately is exactly the deployment
	 * where checking only the other would miss the full disk.
	 */
	public static function storageTargets(): array {
		$paths = array(rtrim(PathHelper::getSiteRoot(), '/') . '/storage/');
		$uploads = (string)Globalvars::get_instance()->get_setting('upload_dir');
		if ($uploads !== '') {
			$paths[] = $uploads;
		}
		return $paths;
	}

	/** The mailbox this run files into, and the domain that governs its protection. */
	private function target(): array {
		if ($this->alias === null) {
			$this->alias = new InboundEmailAlias(intval($this->run->get('mir_iea_inbound_email_alias_id')), TRUE);
			if (!$this->alias->key) {
				throw new RuntimeException('The target mailbox no longer exists.');
			}
			$this->domain = new InboundEmailDomain(intval($this->alias->get('iea_ied_inbound_email_domain_id')), TRUE);
			if (!$this->domain->key) {
				throw new RuntimeException('The target mailbox has no domain.');
			}
		}
		return array($this->alias, $this->domain);
	}

	private function router(): InboundEmailRouter {
		if ($this->router === null) {
			$this->router = new InboundEmailRouter();
		}
		return $this->router;
	}

	// -------------------------------------------------------------------- scan

	/**
	 * Walk more of the archive, writing entries, until the deadline or the batch
	 * limit. Returns ['found'=>int, 'done'=>bool, 'nested'=>string[], 'left_out'=>int,
	 * 'left_out_names'=>string[]] — the last three over the whole walk so far.
	 *
	 * Nothing is stored here and nothing is decided: the scan's only job is to make
	 * the archive's contents queryable, so that the choice the user is asked to
	 * make is backed by exact numbers.
	 */
	public function scanBatch(float $deadline, int $limit): array {
		$this->open();
		list($alias, ) = $this->target();

		$state = $this->run->scanState();
		$state['limit'] = $limit;
		$own = $this->run->ownAddresses();
		$fallback = strtolower((string)$alias->get_full_address());

		$buffer = array();
		$found = 0;

		$emit = function (array $descriptor) use (&$buffer, &$found, $own, $fallback) {
			// Direction is settled now, while the headers are in hand — the import
			// pass would otherwise re-derive it for every message it stores.
			$descriptor['direction'] = MailImportIdentity::direction(
				$descriptor['headers'], $own, $descriptor['source_folder'], $descriptor['labels']);
			unset($descriptor['headers']); // not persisted; re-read from the bytes
			$buffer[] = $descriptor;
			$found++;
			if (count($buffer) >= self::ENTRY_INSERT_CHUNK) {
				MailImportEntry::insertBatch(intval($this->run->key), $buffer);
				$buffer = array();
			}
		};

		$newState = $this->reader->scan($this->path, $emit, $state, $deadline);

		if ($buffer) {
			MailImportEntry::insertBatch(intval($this->run->key), $buffer);
		}

		$this->run->writeColumns(array(
			'mir_scan_state'    => json_encode($newState),
			'mir_total_entries' => intval($this->run->get('mir_total_entries')) + $found,
		));

		return array('found' => $found, 'done' => !empty($newState['done']),
			'nested' => (array)($newState['nested'] ?? array()),
			'left_out' => intval($newState['left_out'] ?? 0),
			'left_out_names' => (array)($newState['left_out_names'] ?? array()));
	}

	/**
	 * The scanned screen's numbers: how many messages sit in each source folder,
	 * and which of them are spam or trash. Straight aggregation — nothing loads
	 * half a million models to count them.
	 */
	public function preview(): array {
		$rows = MailImportEntry::folderCounts(intval($this->run->key));
		$folders = array();
		$spam = 0; $trash = 0; $total = 0;
		foreach ($rows as $row) {
			$total += $row['count'];
			if ($row['class'] === MailImportEntry::CLASS_SPAM)  { $spam  += $row['count']; continue; }
			if ($row['class'] === MailImportEntry::CLASS_TRASH) { $trash += $row['count']; continue; }
			$name = $row['folder'] !== '' ? $row['folder'] : 'Imported';
			$folders[$name] = ($folders[$name] ?? 0) + $row['count'];
		}
		arsort($folders);
		return array('folders' => $folders, 'spam' => $spam, 'trash' => $trash, 'total' => $total);
	}

	/**
	 * Record what the user ticked and move the run to importing. Everything not
	 * selected is marked skipped in one statement, so it is accounted for rather
	 * than merely absent — and the reconciliation at the end can tell the
	 * difference.
	 *
	 * One transaction with the run's row locked: a choice is made whole or not at
	 * all, and only once. Throws MailImportRunException when the run was chosen
	 * from, or ended, meanwhile.
	 */
	public function applySelection(array $folders, bool $includeSpam, bool $includeTrash): int {
		return DbConnector::transaction(function () use ($folders, $includeSpam, $includeTrash) {
			if (!$this->run->lockForChoice()) {
				throw new MailImportRunException(self::NOT_WAITING);
			}
			$sel = $this->run->selection();
			$sel['folders'] = array_values($folders);
			$sel['include_spam'] = $includeSpam;
			$sel['include_trash'] = $includeTrash;
			$this->run->writeColumns(array('mir_selection' => json_encode($sel)));

			$skipped = MailImportEntry::applySelection(intval($this->run->key), $folders, $includeSpam, $includeTrash);
			MailImportRun::recount(intval($this->run->key));
			$this->run->moveTo(MailImportRun::STATE_IMPORTING);
			return $skipped;
		});
	}

	/** What a caller is told who chooses from a run that is not waiting for it. */
	const NOT_WAITING = 'That import is not waiting for a choice.';

	// ------------------------------------------------------------------ import

	/**
	 * Store the next batch of pending entries. Returns the batch's counters.
	 *
	 * A failure is recorded on its entry and never aborts the batch — one
	 * unreadable message must not cost the other thirty-five thousand.
	 */
	public function importBatch(int $limit): array {
		$this->open();
		list($alias, $domain) = $this->target();

		$entries = new MultiMailImportEntry(
			array('run_id' => intval($this->run->key), 'state' => MailImportEntry::STATE_PENDING),
			array('mie_ordinal' => 'ASC'),
			$limit
		);
		$entries->load();

		$counts = array('seen' => 0, 'stored' => 0, 'dedup' => 0, 'failed' => 0, 'skipped' => 0);
		$detail = array();

		// The watchdog: fail an entry that overruns rather than letting it pin
		// the process. SIGALRM interrupts a loop stuck between PHP opcodes —
		// which is what a parser loop is — and the throw lands in the same
		// per-entry catch as any other failure. CLI-only by nature (pcntl does
		// not exist under FPM), which matches where batches run: the cron task.
		$watchdog = function_exists('pcntl_alarm') && function_exists('pcntl_async_signals');
		if ($watchdog) {
			pcntl_async_signals(true);
			pcntl_signal(SIGALRM, function () {
				throw new RuntimeException('Entry exceeded ' . self::ENTRY_TIMEOUT_SECONDS
					. 's and was aborted — the message likely hangs a parser.');
			});
		}

		foreach ($entries as $entry) {
			$counts['seen']++;
			try {
				if ($watchdog) {
					pcntl_alarm(self::ENTRY_TIMEOUT_SECONDS);
				}
				try {
					$outcome = $this->importEntry($entry, $alias, $domain);
				} finally {
					if ($watchdog) {
						pcntl_alarm(0);
					}
				}
				$counts[$outcome]++;
			} catch (MailboxStoreDeclined $e) {
				// The mailbox cannot seal right now, so the store REFUSED — and
				// declining always means "try again later", never a recorded
				// failure (specs/mailbox_connect_flow.md § E). The entry stays
				// pending, and the batch stops here: every remaining entry would
				// refuse identically, and burning them all to FAILED would turn a
				// repairable pause into thirty-five thousand rows of noise. Once
				// the mailbox is repaired the next batch imports them unchanged.
				$counts['seen']--;
				$counts['held_reason'] = $e->getMessage();
				$detail[] = array('locator' => (string)$entry->get('mie_locator'),
					'folder' => (string)$entry->get('mie_source_folder'),
					'reason' => 'Held, not failed: ' . $e->getMessage());
				break;
			} catch (Throwable $e) {
				$counts['failed']++;
				$reason = $e->getMessage();
				$detail[] = array('locator' => (string)$entry->get('mie_locator'),
					'folder' => (string)$entry->get('mie_source_folder'), 'reason' => $reason);
				MailImportEntry::recordOutcome(intval($entry->key), MailImportEntry::STATE_FAILED, $reason);
			}
		}

		if ($watchdog) {
			// Leave the process as it was found: the runner executes other tasks
			// after this one, and none of them expect an armed SIGALRM handler.
			pcntl_alarm(0);
			pcntl_signal(SIGALRM, SIG_DFL);
		}

		// The counters are recounted from the entries, not added to: every outcome
		// above was written to its entry as it was decided, so a batch that died
		// part way left its stored messages on record, and this count finds them.
		MailImportRun::recount(intval($this->run->key));
		// The recount wrote the row directly, so this copy is now behind it.
		// Re-read, or anything reporting on the run — the task's own summary
		// included — describes it as it was before this batch.
		$this->run->load();

		if ($counts['seen'] > 0) {
			$this->record($counts, $detail);
		}

		// A held batch is never exhausted: the entries it stopped on are still
		// pending, and finishing the run now would strand them behind a DONE
		// state. The run stays importing; the next pass retries them.
		$counts['exhausted'] = empty($counts['held_reason']) && ($counts['seen'] < $limit);
		return $counts;
	}

	/**
	 * One message, end to end. Returns the bucket it landed in: stored, dedup or
	 * skipped.
	 */
	private function importEntry(MailImportEntry $entry, $alias, $domain): string {
		$raw = $this->reader->read($this->path, (string)$entry->get('mie_locator'));
		if (trim($raw) === '') {
			throw new RuntimeException('The archive holds no content at this position.');
		}

		$headers = MailArchiveReader::parseHeaders(MailArchiveReader::headerBlock($raw));
		$messageId = MailArchiveReader::messageId($headers, $raw);

		// A message with no Message-ID gets a stable synthetic one written INTO the
		// stored copy, so the row and its raw agree and threading still works. It is
		// derived from the bytes, so the same message scanned again produces the
		// same id and still dedups.
		if (MailArchiveReader::header($headers, 'message-id') === '') {
			$raw = 'Message-ID: ' . $messageId . "\r\n" . $raw;
			$headers['message-id'] = $messageId;
		}

		$direction = (string)$entry->get('mie_direction') ?: 'inbound';
		$own = $this->run->ownAddresses();
		$recipient = MailImportIdentity::deliveryAddress($headers, $own,
			strtolower((string)$alias->get_full_address()), $direction);

		// Already here? The unique constraint would catch a true repeat, but its key
		// includes the recipient, and a composed row's recipient is sealed content on
		// a protected mailbox — so it cannot be matched on a second run. Asking
		// whether this mailbox already holds this message is both stronger and
		// always answerable.
		$existing = self::existingMessageId($messageId, intval($alias->key), $direction);
		if ($existing !== null) {
			// Holding this message's real bytes. If the copy already here is only a
			// reference to somebody else's mailbox, take them
			// (specs/mailbox_attachment_byte_custody.md) — otherwise which of the
			// two things the user did first would decide whether they keep their
			// own attachments.
			$adopted = AttachmentByteCustody::adopt($existing, $raw, $this->router());
			MailImportEntry::recordOutcome(intval($entry->key), MailImportEntry::STATE_DEDUP,
				$this->dedupReason($existing, $raw, $adopted), $existing);
			return 'dedup';
		}

		$parsed = $this->router()->parseEmail($raw);
		$parsed['headers']['message-id'] = $messageId;

		$class = (string)$entry->get('mie_class');
		$folder = (string)$entry->get('mie_source_folder');

		$result = $this->router()->storeMessage($raw, $parsed, $alias, $domain, $recipient,
			self::IMPORT_AUTH,
			// Spam is the source's own verdict, fed through the platform's classifier
			// rather than written onto the row, so the deployment's spam setting still
			// governs whether a verdict is recorded at all.
			array('signal' => $class === MailImportEntry::CLASS_SPAM ? 'spam' : 'none', 'score' => null),
			array(
				'run_filters'   => false,
				'import_run_id' => intval($this->run->key),
				'direction'     => $direction,
				'received_time' => MailImportIdentity::receivedTime($headers),
				'is_read'       => (bool)$entry->get('mie_is_read'),
				'is_starred'    => (bool)$entry->get('mie_is_starred'),
				'is_archived'   => self::isArchivedFolder($folder),
			)
		);

		if (!empty($result['dedup']) || empty($result['message'])) {
			// The store's own dedup, which is mailbox-agnostic: the platform holds a
			// message once. Reached when the same message was already brought in under
			// another address or into another mailbox.
			//
			// This is the ONE outcome that can legitimately mean "this mailbox does
			// not hold it", so it must never be recorded blind (D2,
			// specs/mail_import_loss_proof.md). Resolve the row it collided with
			// using the same lookup the store used, and say which of the three
			// things happened. No adoption here: storeMessage already handed the
			// bytes over on this path whenever it could resolve the row.
			list($reason, $collided) = $this->collisionOutcome($messageId, $recipient, $direction, $alias);
			MailImportEntry::recordOutcome(intval($entry->key), MailImportEntry::STATE_DEDUP,
				$reason, $collided);
			return 'dedup';
		}

		$messageRowId = intval($result['message']->key);
		$this->applyLabels($messageRowId, $entry, $folder);

		// The platform models Trash as a soft delete, so a message the source had in
		// the bin arrives in the bin. A targeted update — storeMessage seals content
		// behind the model's back and a full save() here would blank it.
		if ($class === MailImportEntry::CLASS_TRASH) {
			InboundEmailMessage::updateColumns($messageRowId, array('iem_delete_time' => gmdate('Y-m-d H:i:s')));
		}

		MailImportEntry::recordOutcome(intval($entry->key), MailImportEntry::STATE_STORED, null, $messageRowId);
		return 'stored';
	}

	/**
	 * Why this entry was a duplicate of a message already in THIS mailbox.
	 *
	 * Ordinary in every case — but when the stored copy lists no attachments at
	 * all and the archive copy plainly has some, the two disagree about what the
	 * message is, and that is worth naming (D3). Since a message and its manifest
	 * are written in one transaction, the shape cannot be a half-finished write
	 * caught mid-flight; it is persistent — a row from before that guarantee, or
	 * one stored by a path that writes no manifest.
	 *
	 * The cheap COUNT gates the expensive part enumeration, so an ordinary
	 * duplicate never pays to parse a MIME document it has no question about.
	 */
	private function dedupReason(int $existing, string $raw, int $adopted): string {
		if ($adopted > 0) {
			return MailImportEntry::REASON_DEDUP_HERE . ' — attachment bytes taken.';
		}
		if (AttachmentByteCustody::manifestRowCount($existing) === 0) {
			try {
				$parts = $this->router()->enumerateNonTextParts($raw);
				if (count($parts) > 0) {
					return MailImportEntry::REASON_DEDUP_NO_MANIFEST . ', but the archive copy has '
						. count($parts) . '. Message ' . $existing . '.';
				}
			} catch (\Throwable $e) {
				// An unparsable archive copy is not evidence of anything about the
				// stored one — fall through to the ordinary reason.
			}
		}
		return MailImportEntry::REASON_DEDUP_HERE . '.';
	}

	/**
	 * Which message the site-wide unique key collided with, and what that means.
	 *
	 * Three shapes, and the difference is the whole point of asking:
	 *   - the row is in this run's alias — the message IS here; the poll or another
	 *     writer stored it between this entry's own check and its insert;
	 *   - the row is in a different mailbox — this mailbox may genuinely not hold
	 *     it, which is the finding the reconciliation exists to surface;
	 *   - nothing resolves — a known shape rather than a bug: a sealed recipient
	 *     cannot be matched by this lookup, which is exactly why the router guards
	 *     its own adoption on this path the same way.
	 *
	 * @return array{0:string,1:?int} the reason, and the colliding id when known.
	 */
	private function collisionOutcome(string $messageId, string $recipient, string $direction, $alias): array {
		$collided = $this->router()->duplicateMessageId($messageId, $recipient, $direction);
		if ($collided === null) {
			return array(MailImportEntry::REASON_DEDUP_UNRESOLVABLE . '.', null);
		}

		$row = new InboundEmailMessage($collided, TRUE);
		$row_alias = $row->key ? intval($row->get('iem_iea_inbound_email_alias_id')) : 0;
		if ($row_alias === intval($alias->key)) {
			return array(MailImportEntry::REASON_DEDUP_RACE . '. Message ' . $collided . '.', $collided);
		}
		return array(MailImportEntry::REASON_DEDUP_ELSEWHERE . '. Message ' . $collided . '.', $collided);
	}

	// The byte-custody machinery (part matching, adoption, sealing) is shared
	// with every other dedup site that can be holding a message's real bytes —
	// see AttachmentByteCustody.

	/**
	 * Reproduce the source's filing. A folder becomes a label of the same name in the
	 * mailbox the run imports into, so "Receipts" in the old account is "Receipts" here; the standard buckets are
	 * columns on the message and are handled by the store, not by a label.
	 */
	private function applyLabels(int $messageId, MailImportEntry $entry, string $folder): void {
		$names = $entry->labels();
		if ($folder !== '' && !self::isStandardFolder($folder)) {
			$names[] = $folder;
		}
		foreach (array_unique($names) as $name) {
			if (trim($name) === '' || self::isStandardFolder($name)) {
				continue;
			}
			try {
				$label = InboundEmailLabel::findOrCreate(intval($this->run->get('mir_iea_inbound_email_alias_id')), $name);
				if ($label !== null) {
					InboundLabelMember::apply($messageId, intval($label->key));
				}
			} catch (Throwable $e) {
				// A label is filing, not content. Losing one must not cost the message.
				error_log('MailArchiveImporter: could not apply label ' . $name
					. ' to message ' . $messageId . ' — ' . $e->getMessage());
			}
		}
	}

	/** Buckets the platform already models as columns, so never labels. */
	public static function isStandardFolder(string $name): bool {
		return in_array(strtolower(trim($name)), array('inbox', 'sent', 'sent mail', 'sent items',
			'spam', 'junk', 'trash', 'deleted items', 'drafts', 'starred', 'all mail',
			'archived', 'archive', 'imported'), true);
	}

	/** A folder that means "not in the inbox" — the source had it filed away. */
	public static function isArchivedFolder(string $name): bool {
		return in_array(strtolower(trim($name)), array('all mail', 'archived', 'archive'), true);
	}

	/**
	 * The id of a message this mailbox already holds with this message id and
	 * direction, or null. Deleted rows count: re-importing must not resurrect mail
	 * the user has since thrown away.
	 */
	public static function existingMessageId(string $messageIdHeader, int $aliasId, string $direction): ?int {
		if ($messageIdHeader === '') {
			return null;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			WHERE iem_message_id_header = ? AND iem_iea_inbound_email_alias_id = ? AND iem_direction = ?
			LIMIT 1');
		$stmt->execute(array(substr($messageIdHeader, 0, 255), $aliasId, $direction));
		$id = $stmt->fetchColumn();
		return $id === false ? null : intval($id);
	}

	// -------------------------------------------------------------- run record

	/**
	 * One evl_event_logs row per batch that did something, with failures rolled up
	 * by reason. The reconciliation tripwire applies: everything seen must land in
	 * exactly one bucket, and a shortfall marks the batch unsuccessful and names
	 * itself, because a message that vanishes without a reason is the failure a
	 * counter alone hides.
	 */
	private function record(array $counts, array $detail): void {
		$counts['failed_detail'] = $detail;
		$subject = 'run ' . $this->run->key . ' (' . ($this->run->get('mir_source_name') ?: 'archive') . ')';
		$summary = MailRunRecord::summarize($counts, $subject, MailRunRecord::DIMENSIONS_IMPORT);

		MailRunRecord::write(self::RUN_EVENT, $summary, $detail,
			function (array $f): string {
				return 'failed at ' . $f['locator'] . ' in ' . ($f['folder'] !== '' ? $f['folder'] : 'the archive')
					. ' — ' . $f['reason'];
			},
			intval($this->run->get('mir_usr_user_id')));
	}

	// --------------------------------------------------------------- finishing

	/** Everything imported, or nothing left that can be. */
	public function finish(): void {
		$this->cleanup();
		$this->run->moveTo(MailImportRun::STATE_DONE);
	}

	public function fail(string $reason): void {
		$this->cleanup();
		$this->run->moveTo(MailImportRun::STATE_FAILED, substr($reason, 0, 4000));
	}

	/**
	 * Discard the run's source archive, reclaiming its bytes.
	 *
	 * Only ever deletes a file the IMPORTER created. A Drive-picked archive belongs
	 * to the user — they put it there, it counts against their quota, and they may
	 * well want it after the import — so it is detached from the run and left
	 * entirely alone. The origin tag is what tells the two apart, which is the
	 * reason uploads are tagged in the first place.
	 *
	 * Refuses while the run is still live: the archive is the only copy of what is
	 * being imported, and deleting it mid-run would strand the run with no way to
	 * finish and no way to retry.
	 *
	 * Returns ['ok'=>bool, 'freed'=>int bytes, 'message'=>string].
	 */
	public function discardArchive(): array {
		if (!$this->run->isFinished()) {
			return array('ok' => false, 'freed' => 0,
				'message' => 'The archive is still being imported.');
		}

		$file_id = intval($this->run->get('mir_fil_file_id'));
		if ($file_id <= 0) {
			$this->cleanup();
			return array('ok' => true, 'freed' => 0, 'message' => 'The archive was already discarded.');
		}

		$freed = 0;
		try {
			$file = new File($file_id, TRUE);
			if ($file->key) {
				$source = (string)$file->get('fil_source');
				if ($source !== MailImportService::FILE_SOURCE) {
					// Somebody's own file, picked from their Drive. Let go of it
					// without touching it.
					$this->run->writeColumns(array('mir_fil_file_id' => null));
					$this->cleanup();
					return array('ok' => true, 'freed' => 0,
						'message' => 'That archive is your own file, so it was left where it is.');
				}
				$freed = $file->size_bytes();
				$file->permanent_delete();
			}
		} catch (Throwable $e) {
			return array('ok' => false, 'freed' => 0,
				'message' => 'The archive could not be removed: ' . $e->getMessage());
		}

		// Drop the reference before the working area, so a failure half way through
		// never leaves the run pointing at bytes that are gone.
		$this->run->writeColumns(array('mir_fil_file_id' => null));
		$this->cleanup();

		return array('ok' => true, 'freed' => $freed,
			'message' => 'Archive discarded' . ($freed > 0 ? ', freeing ' . self::formatBytes($freed) : '') . '.');
	}

	/** Bytes as something a person reads without counting digits. */
	public static function formatBytes(int $bytes): string {
		$units = array('B', 'KB', 'MB', 'GB', 'TB');
		$i = 0;
		$n = max(0, $bytes);
		while ($n >= 1024 && $i < count($units) - 1) { $n /= 1024; $i++; }
		return ($i === 0 ? (int)$n : round($n, 1)) . ' ' . $units[$i];
	}

	/** Remove the working area. The source file itself is not ours to delete. */
	public function cleanup(): void {
		if (is_dir($this->run->workDir())) {
			MailImportRun::removeTree($this->run->workDir());
		}
	}

	// -------------------------------------------------------------------- undo

	/**
	 * Reverse the run: permanently delete every message carrying its id, and only
	 * those. Mail that deduped against something already present was never tagged,
	 * so it is untouched — as is anything that arrived afterwards.
	 *
	 * Deleting goes through the message model's own permanent delete, so attachment
	 * Files, manifest rows, label memberships and stored raw objects all go with
	 * it rather than being orphaned.
	 *
	 * The run keeps its entries and moves to `undone`, so the report of what
	 * happened survives the reversal.
	 */
	public function undo(): array {
		$runId = intval($this->run->key);
		$db = DbConnector::get_instance()->get_db_link();

		$stmt = $db->prepare('SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			WHERE iem_mir_mail_import_run_id = ?');
		$stmt->execute(array($runId));
		$ids = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

		// Which labels this run touched, captured BEFORE the memberships go, so the
		// empty ones can be tidied afterwards.
		$labelStmt = $db->prepare('SELECT DISTINCT ilm_ilb_inbound_email_label_id
			FROM ilm_inbound_label_members
			WHERE ilm_iem_inbound_email_message_id IN (
				SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
				WHERE iem_mir_mail_import_run_id = ?)');
		$labelStmt->execute(array($runId));
		$labelIds = array_map('intval', $labelStmt->fetchAll(PDO::FETCH_COLUMN, 0));

		// Memberships only find the labels that stuck. A label created for a message
		// that then failed to store, or whose membership could not be written, holds
		// nothing and would otherwise survive undo forever as an empty folder.
		foreach ($this->labelNamesNamedBy($runId) as $name) {
			$label = InboundEmailLabel::getByName(intval($this->run->get('mir_iea_inbound_email_alias_id')), $name);
			if ($label !== null && $label->key) {
				$labelIds[] = intval($label->key);
			}
		}
		$labelIds = array_values(array_unique($labelIds));

		$removed = 0; $failed = 0;
		foreach ($ids as $id) {
			try {
				$message = new InboundEmailMessage(intval($id), TRUE);
				if ($message->key) {
					$message->permanent_delete();
					$removed++;
				}
			} catch (Throwable $e) {
				$failed++;
				error_log('MailArchiveImporter: undo could not remove message ' . $id . ' — ' . $e->getMessage());
			}
		}

		$labelsRemoved = $this->removeEmptyLabels($labelIds);

		$this->cleanup();
		$this->run->moveTo(MailImportRun::STATE_UNDONE);

		MailRunRecord::write(self::RUN_EVENT . '_undo', array(
			'note'    => 'run ' . $runId . ': removed ' . $removed . ' message(s), '
				. $labelsRemoved . ' now-empty label(s); ' . $failed . ' could not be removed.',
			'success' => ($failed === 0),
		), array(), null, intval($this->run->get('mir_usr_user_id')));

		return array('removed' => $removed, 'failed' => $failed, 'labels_removed' => $labelsRemoved);
	}

	/**
	 * Every label name this run's entries would have produced — their own labels,
	 * plus any source folder that is not one of the standard buckets. Read from the
	 * entries rather than from what was written, so a label whose message never
	 * made it is still accounted for.
	 *
	 * @return string[]
	 */
	private function labelNamesNamedBy(int $runId): array {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT DISTINCT mie_labels, mie_source_folder
			FROM mie_mail_import_entries WHERE mie_mir_mail_import_run_id = ?');
		$stmt->execute(array($runId));

		$names = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$candidates = preg_split('/\r\n|\r|\n/', (string)$row['mie_labels']) ?: array();
			$candidates[] = (string)$row['mie_source_folder'];
			foreach ($candidates as $name) {
				$name = trim($name);
				if ($name !== '' && !self::isStandardFolder($name)) {
					$names[$name] = true;
				}
			}
		}
		return array_keys($names);
	}

	/**
	 * Drop labels the import created that now hold nothing. A label that existed
	 * beforehand, or that still holds mail from elsewhere, is left alone — undo
	 * reverses the import, not the user's filing.
	 */
	private function removeEmptyLabels(array $labelIds): int {
		$removed = 0;
		$db = DbConnector::get_instance()->get_db_link();
		foreach ($labelIds as $labelId) {
			if ($labelId <= 0) {
				continue;
			}
			$stmt = $db->prepare('SELECT 1 FROM ilm_inbound_label_members
				WHERE ilm_ilb_inbound_email_label_id = ? LIMIT 1');
			$stmt->execute(array($labelId));
			if ($stmt->fetchColumn() !== false) {
				continue; // still in use
			}
			try {
				$label = new InboundEmailLabel($labelId, TRUE);
				if ($label->key) {
					$label->softDelete();
					$removed++;
				}
			} catch (Throwable $e) {
				error_log('MailArchiveImporter: could not remove empty label ' . $labelId . ' — ' . $e->getMessage());
			}
		}
		return $removed;
	}
}
?>
