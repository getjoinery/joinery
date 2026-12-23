<?php
/**
 * MailboxDrafts — save / open / delete a compose draft (specs/mailbox_compose_maturity.md
 * § Phase 2). A draft is an iem_inbound_email_messages row with iem_direction='draft';
 * no new table (the sealing plumbing, attachment manifest, and alias FK come free).
 *
 * A draft row carries: iem_iea_inbound_email_alias_id (the From identity), iem_subject /
 * iem_body_html / iem_body_plain as composed so far, iem_recipient (To + Cc combined),
 * iem_bcc, and iem_draft_state — a sealed JSON {mode, source_id, to, cc, quote} that restores the
 * exact fields (iem_recipient alone can't tell To from Cc). iem_message_id_header stays
 * NULL; iem_thread_key is the source thread's key for a reply/forward draft, NULL for a new.
 *
 * Sealing (Private owner): content + recipient + bcc + draft_state seal under a
 * per-draft DEK. Autosave never blocks on the unlock window — a fresh DEK seals with only
 * the owner's public key. To keep already-persisted draft attachments (sealed under the
 * draft's DEK) readable across edits, an UPDATE to a sealed draft re-seals its content
 * under the SAME DEK, unwrapped in-window; the one case that needs the window is editing a
 * sealed draft that already has attachments after the window lapsed — that returns
 * locked:true so the client prompts a one-tap unlock (a text-only draft never blocks).
 *
 * Every method is scoped through the MailboxViewer, so a viewer can only touch drafts in a
 * mailbox they hold a grant for. Discard is a hard delete (row + ima_ manifest + Files) —
 * there is no draft trash.
 *
 * End-to-end (Fortress) mailboxes (specs/client_custody_mail.md § R6): the server never
 * sees a draft. The browser seals the fields and the attachment bytes under the draft's
 * own DEK and posts ciphertext (saveFortressDraft); getDraft hands the sealed shape back
 * for the browser to open. saveDraft refuses such a mailbox, so a plaintext draft
 * cannot land there.
 *
 * @version 1.13 - a file sent with words_saved leaves the draft's words as they are: they were saved before it, and an
 *   upload that ends late held older ones (B549)
 * @version 1.12 - a draft over a limit is refused before anything is saved (checkUploads()); a draft kept as plain
 *   text opens with its text
 * @version 1.11 - text cut to a length is cut between characters, never inside one
 * @version 1.10 - a draft's uploaded part is stored by MailboxSender::storeUploadedPart(), so a save made
 *   after sealed mail was opened keeps a long-named upload
 * @version 1.9 - draft_state keeps quote (in_body or original); getDraft() returns it and the thread key
 * @version 1.8 - attachment rows are marked ima_inline_by_body: decided by the body they were written with (B5)
 * @version 1.7 - a draft's own purges (discard, a removed part, a dropped inline image) run as
 *               rule_checked_write(): the viewer's grant and authorship are checked first
 * @version 1.6 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.5 - saveDraft() takes parts given as bytes ({name, type, bytes, content_id}) as well
 *   as HTTP uploads: a mail program's draft, parsed from its MIME
 * @version 1.4 - a Fortress draft's parts carry signed URLs to their ciphertext (specs/fortress_mobile_apps.md § R12)
 * @version 1.3.2 - a new part may not repeat a part name (review by public-html-91, B15)
 * @version 1.3.1 - review of 2026-09-27: only a browser-sealed or truly hollow draft is a Fortress
 *   draft (B2, B9); the part limits count the parts a save keeps (B7)
 * @version 1.3 - Fortress drafts: saveFortressDraft() stores what the browser sealed, getDraft()
 *   returns the sealed shape, saveDraft() refuses a Fortress mailbox or draft
 * @version 1.2.1 - comment wording: Private plus the relay-sealing and sending-lock add-ons
 * @version 1.2 - the sealing posture comes from the mailbox (MailboxSender::sealTargetFor),
 *   not from whether its owner holds a vault, so a Standard mailbox's drafts stay plaintext
 *   like its mail (specs/bugfix_self_addressed_send.md).
 */

require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // VaultLockedException + isOpen/secretKey
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxViewer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxSender.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxHtmlSanitizer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_message_attachments_class.php'));

class MailboxDraftsException extends Exception {}

class MailboxDrafts {

	/** @var MailboxViewer */
	private $viewer;

	public function __construct(MailboxViewer $viewer) {
		$this->viewer = $viewer;
	}

	/**
	 * Create or update a draft. $params: alias_id (From), draft_id (optional, for
	 * update), mode, source_id, to, cc, bcc, subject, body_html / body. New uploads
	 * ($files, same shape as send) persist immediately onto the draft; an entry
	 * may instead carry its content as `bytes` (with `name`, `type`, and
	 * `content_id` for an inline part) — a mail program's draft arrives as MIME,
	 * not as an upload. `words_saved` says the words were saved before these
	 * files: they are written only where the files cannot be stored without them.
	 * Returns ['draft_id'=>int], or ['locked'=>true] when a sealed draft with attachments
	 * needs the unlock window it doesn't have.
	 */
	public function saveDraft(array $params, array $files = array()): array {
		$alias_id = intval($params['alias_id'] ?? 0);
		if ($alias_id <= 0) {
			throw new MailboxDraftsException('Choose a mailbox to draft from.');
		}
		if (!$this->viewer->canAccess($alias_id)) {
			throw new MailboxDraftsException('You do not have access to this mailbox.');
		}
		$alias = new InboundEmailAlias($alias_id, TRUE);
		if (!$alias->key || $alias->get('iea_delete_time')) {
			throw new MailboxDraftsException('That mailbox no longer exists.');
		}

		$existing = null;
		$draft_id = intval($params['draft_id'] ?? 0);
		if ($draft_id > 0) {
			$existing = $this->loadDraftInScope($draft_id);
			if ($existing === null) {
				throw new MailboxDraftsException('That draft no longer exists.');
			}
		}
		// Its words, the mailbox it is written from among them, are on the draft.
		$files_only = $existing !== null && $files && !empty($params['words_saved']);
		if ($files_only && intval($existing->get('iem_iea_inbound_email_alias_id')) !== $alias_id) {
			$alias_id = intval($existing->get('iem_iea_inbound_email_alias_id'));
			$alias = new InboundEmailAlias($alias_id, TRUE);
		}
		// A Fortress draft is sealed in the browser (saveFortressDraft); this path
		// would carry its words to the server in the clear.
		if (self::isFortressAlias($alias) || ($existing !== null && InboundEmailMessage::isBrowserSealed($existing))) {
			throw new MailboxDraftsException(self::FORTRESS_REFUSAL);
		}

		// Compose state.
		$mode = (string)($params['mode'] ?? 'new');
		if (!in_array($mode, array('reply', 'reply_all', 'forward', 'new'), true)) {
			$mode = 'new';
		}
		$source_id = intval($params['source_id'] ?? 0);
		$to = trim((string)($params['to'] ?? ''));
		$cc = trim((string)($params['cc'] ?? ''));
		$bcc = trim((string)($params['bcc'] ?? ''));
		$subject = mb_substr((string)($params['subject'] ?? ''), 0, 4000);

		$body_html_param = trim((string)($params['body_html'] ?? ''));
		$body_html = $body_html_param !== ''
			? MailboxHtmlSanitizer::sanitize($body_html_param, true)
			: '';
		$body_plain = $body_html !== ''
			? MailboxHtmlSanitizer::toPlainText($body_html)
			: trim((string)($params['body'] ?? ''));

		// iem_recipient mirrors an outbound row: To + Cc combined. draft_state keeps
		// the split so reopening restores the exact fields.
		$recipient = trim(implode(', ', array_filter(array($to, $cc), function ($v) { return $v !== ''; })));
		// quote: in_body when the body holds the quote as the writer left it. Absent
		// means original: the body holds none, so reopening places the source's quote
		// again. Written only when it says something, so the state stays as short as
		// it was (a sealed draft's state, opened in the same request, is compared).
		$state = array('mode' => $mode, 'source_id' => $source_id, 'to' => $to, 'cc' => $cc);
		if (($params['quote'] ?? '') === 'in_body') {
			$state['quote'] = 'in_body';
		}
		$draft_state = json_encode($state);

		$thread_key = null;
		if (($mode === 'reply' || $mode === 'reply_all' || $mode === 'forward') && $source_id > 0) {
			$src = new InboundEmailMessage($source_id, TRUE);
			if ($src->key) {
				$tk = trim((string)$src->get('iem_thread_key'));
				$thread_key = $tk !== '' ? substr($tk, 0, 255) : null;
			}
		}

		$sender = strtolower($alias->get_full_address());
		$this->checkUploads($existing !== null ? intval($existing->key) : 0, $files);

		// Sealing posture — the MAILBOX's, resolved through the one resolver every
		// ingress path uses (MailboxSender::sealTargetFor). A draft is the same
		// content as the send it becomes, so the two must answer this identically
		// or a Standard mailbox's draft would seal and its Sent copy would not.
		$seal = MailboxSender::sealTargetFor($alias);
		$owner_id = $seal['owner_id'];
		$vault = $seal['vault'];
		$sealing = $seal['sealing'];

		// DEK strategy for a sealed UPDATE: reuse the existing DEK (in-window) so
		// already-persisted attachments stay readable; a sealed draft that already has
		// attachments and no open window can't be re-sealed → locked.
		$reuse_dek = null;
		if ($sealing && $existing !== null && $existing->get('iem_content_sealed') && $existing->get('iem_sealed_key')) {
			// Unwrap under the DEK's RECORDED owner (immune to a From-change to a
			// different sealed alias — the invariant guarantees the same owner, but
			// resolve it from the row rather than the new alias to be exact).
			$recorded_owner = intval($existing->get('iem_sealed_owner_user_id'));
			if ($recorded_owner <= 0) {
				$recorded_owner = (int)($owner_id ?? 0);
			}
			$reuse_dek = InboundEmailMessage::unwrapDekInWindow($recorded_owner, (string)$existing->get('iem_sealed_key'));
			if ($reuse_dek === null && $this->draftHasAttachments((int)$existing->key)) {
				return array('locked' => true);
			}
		}

		// Inline (pasted) image manifest: local-id => filename, matched against the
		// uploads below so a pasted image persists as an inline part carrying its
		// local id as Content-ID (specs fix pack Fix 7).
		$inline_manifest = MailboxSender::parseInlineManifest($params['inline_manifest'] ?? '');

		// The words stay as they are where the files can be stored beside them:
		// in the clear, or under the draft's own DEK. With no window to open that,
		// words and files are sealed together under a new one.
		if ($files_only && (bool)$sealing === (bool)$existing->get('iem_content_sealed') && (!$sealing || $reuse_dek !== null)) {
			$message_id = intval($existing->key);
			$this->persistDraftUploads($message_id, $files, $reuse_dek, $inline_manifest);
			// A pasted image the writer took out while it was being uploaded.
			$kept_html = (string)(new InboundEmailMessage($message_id, TRUE))->get('iem_body_html');
			if (trim($kept_html) !== '') {
				$this->pruneStaleInline($message_id, $kept_html);
			}
			return $this->savedDraft($message_id);
		}

		// Content columns: plaintext at Standard; empty placeholders when sealing
		// (sealAndPersistContent writes the ciphertext right after).
		$content = array(
			// The From identity — persisted on every save so a mid-draft From change
			// (Fix 5) files the eventual Sent copy into the right mailbox.
			'iem_iea_inbound_email_alias_id'  => $alias_id,
			'iem_ied_inbound_email_domain_id' => intval($alias->get('iea_ied_inbound_email_domain_id')),
			'iem_thread_key'   => $thread_key,
			'iem_received_time' => gmdate('Y-m-d H:i:s'),
			'iem_is_read'      => true,
			'iem_sender'       => $sealing ? '' : substr($sender, 0, 500),
			'iem_recipient'    => $sealing ? '' : $recipient,
			'iem_bcc'          => ($sealing || $bcc === '') ? null : $bcc,
			'iem_subject'      => $sealing ? '' : $subject,
			'iem_body_plain'   => $sealing ? '' : $body_plain,
			'iem_body_html'    => $sealing ? '' : $body_html,
			'iem_draft_state'  => $sealing ? null : $draft_state,
		);

		// Sealed → standard From change (Fix 5): the new alias doesn't seal, so the
		// content columns above are plaintext — flip iem_content_sealed off so reads
		// return them straight. iem_sealed_key/owner stay in place: the draft's
		// already-sealed attachments remain decryptable through them (per-attachment
		// ima_is_sealed governs each read).
		if (!$sealing && $existing !== null && $existing->get('iem_content_sealed')) {
			$content['iem_content_sealed'] = false;
		}

		if ($existing === null) {
			$row = new InboundEmailMessage(NULL);
			$row->set('iem_ied_inbound_email_domain_id', $alias->get('iea_ied_inbound_email_domain_id'));
			$row->set('iem_iea_inbound_email_alias_id', $alias_id);
			$row->set('iem_direction', 'draft');
			$row->set('iem_message_id_header', null);
			// A draft is personal compose state — owned by its author, never a
			// co-grantee or an all-access superadmin (Fix 1).
			$row->set('iem_draft_author_user_id', $this->viewer->getUserId());
			foreach ($content as $col => $val) {
				$row->set($col, $val);
			}
			$row->save();
			$message_id = intval($row->key);
		} else {
			// A targeted UPDATE — never $existing->save(), which would read (and try to
			// decrypt) the loaded row's sealed columns, blocking on the unlock window
			// autosave must survive.
			$message_id = intval($existing->key);
			InboundEmailMessage::updateColumns($message_id, $content);
		}

		$dek = null;
		if ($sealing) {
			$dek = InboundEmailMessage::sealAndPersistContent($message_id, $vault, $sender,
				$recipient, $subject, $body_plain, $body_html, true, $bcc, $draft_state, $reuse_dek);
		}

		if (!empty($files)) {
			$this->persistDraftUploads($message_id, $files, $dek, $inline_manifest);
		}

		// Prune inline parts the user deleted from the editor (Fix 7): once the body
		// HTML is authoritative, any stored inline attachment whose cid: no longer
		// appears is orphaned — drop its File + manifest row.
		if ($body_html_param !== '') {
			$this->pruneStaleInline($message_id, $body_html);
		}

		return $this->savedDraft($message_id);
	}

	/** What a save answers: the draft, and the parts it holds. */
	private function savedDraft(int $message_id): array {
		return array(
			'draft_id'    => $message_id,
			'attachments' => $this->draftAttachments($message_id),
			'inline'      => $this->draftInline($message_id),
		);
	}

	/**
	 * The decrypted compose state for a draft (or ['locked'=>true] when sealed and
	 * the owner's window is closed). Empty array when the draft is not in scope.
	 */
	public function getDraft(int $draft_id): array {
		$row = $this->loadDraftInScope($draft_id);
		if ($row === null) {
			return array();
		}
		$alias_id = intval($row->get('iem_iea_inbound_email_alias_id'));

		if (InboundEmailMessage::isBrowserSealed($row) || $this->isHollowFortressDraft($row)) {
			return $this->fortressDraftShape($row);
		}

		if ($row->get('iem_content_sealed')) {
			$owner_id = intval($row->get('iem_sealed_owner_user_id'));
			if ($owner_id <= 0) {
				$owner_id = (int)(InboundEmailMessage::singleOwnerUserId($alias_id) ?? 0);
			}
			if ($owner_id <= 0 || !VaultUnlock::isOpen($owner_id)) {
				return array('locked' => true);
			}
		}

		try {
			$state = json_decode((string)$row->get('iem_draft_state'), true);
			$body_html = (string)$row->get('iem_body_html');
			if (trim($body_html) === '') {
				// A mail program's plain draft: the compose edits HTML.
				$body_html = MailboxSender::textToHtml((string)$row->get('iem_body_plain'));
			}
			$bcc = (string)($row->get('iem_bcc') ?? '');
			$subject = (string)$row->get('iem_subject');
		} catch (VaultLockedException $e) {
			return array('locked' => true);
		}
		if (!is_array($state)) {
			$state = array();
		}

		return array(
			'draft_id'    => intval($row->key),
			'alias_id'    => $alias_id,
			'mode'        => (string)($state['mode'] ?? 'new'),
			'source_id'   => intval($state['source_id'] ?? 0),
			'to'          => (string)($state['to'] ?? ''),
			'cc'          => (string)($state['cc'] ?? ''),
			'bcc'         => $bcc,
			'subject'     => $subject,
			'body_html'   => $body_html,
			// A draft saved before the quote was placed in the compose has no say: its
			// body never held the quote, so it reads as original.
			'quote'       => ($state['quote'] ?? '') === 'in_body' ? 'in_body' : 'original',
			'thread_key'  => (string)($row->get('iem_thread_key') ?? ''),
			'attachments' => $this->draftAttachments($draft_id),
			'inline'      => $this->draftInline($draft_id),
		);
	}

	// ── Fortress drafts (specs/client_custody_mail.md § R6) ──────────────────

	const FORTRESS_REFUSAL = 'This mailbox is end-to-end encrypted, so its drafts are sealed in your browser. '
		. 'Reload the page and try again.';

	/** The sealed columns a Fortress draft carries; the browser seals each one. */
	const FORTRESS_DRAFT_FIELDS = array('iem_sender', 'iem_recipient', 'iem_subject', 'iem_body_plain',
		'iem_body_html', 'iem_to', 'iem_cc', 'iem_bcc', 'iem_draft_state', 'iem_snippet', 'iem_attachment_manifest');

	/** A draft part's MIME-part name, chosen by the browser before it seals the bytes. */
	const FORTRESS_PART_PATTERN = '/^draft(inl)?:[0-9a-f]{12,32}$/';

	/** True when this mailbox's drafts are sealed in the browser. */
	public static function isFortressAlias(InboundEmailAlias $alias): bool {
		return InboundEmailMessage::isBrowserVault(MailboxSender::sealTargetFor($alias)['vault']);
	}

	/**
	 * Save a Fortress draft from what the browser sealed. Two calls, as
	 * JoinerySealed.save makes them:
	 *
	 *  - without sealed_dek: create the row with its clear columns only (the
	 *    mailbox, the conversation it joins) and answer {draft_id, id,
	 *    sealed_ad_prefix} so the browser can seal for it;
	 *  - with sealed_dek: the draft's DEK sealed to the owner's mail key, every
	 *    field as v1.edge. ciphertext, and any new attachment as bytes the
	 *    browser sealed under the same DEK (AD mail:{id}:att:{part}), stored as
	 *    they came. `keep` names every part the draft still has; the rest go.
	 *
	 * The browser keeps one DEK for the draft's life, so saved parts stay
	 * openable across saves. Nothing here can open any of it.
	 *
	 * $params: alias_id, draft_id, mode, source_id, sealed_dek, public_key,
	 * fields (column => ciphertext), parts ([{mime_part, size, inline}] for the
	 * uploads, each file named by its part), keep ([mime_part]).
	 */
	public function saveFortressDraft(array $params, array $files = array()): array {
		$alias_id = intval($params['alias_id'] ?? 0);
		if ($alias_id <= 0 || !$this->viewer->canAccess($alias_id)) {
			throw new MailboxDraftsException('You do not have access to this mailbox.');
		}
		$alias = new InboundEmailAlias($alias_id, TRUE);
		if (!$alias->key || $alias->get('iea_delete_time')) {
			throw new MailboxDraftsException('That mailbox no longer exists.');
		}
		if (!self::isFortressAlias($alias)) {
			throw new MailboxDraftsException('This mailbox is not end-to-end encrypted; save the draft as usual.');
		}

		$existing = null;
		$draft_id = intval($params['draft_id'] ?? 0);
		if ($draft_id > 0) {
			$existing = $this->loadDraftInScope($draft_id);
			if ($existing === null) {
				throw new MailboxDraftsException('That draft no longer exists.');
			}
			// A draft saved another way (in the clear, or sealed by the server)
			// holds content and parts the browser does not: it stays where it is.
			if (!InboundEmailMessage::isBrowserSealed($existing) && !self::isHollowDraft($existing)) {
				throw new MailboxDraftsException('This draft was saved in a mailbox that is not end-to-end encrypted. '
					. 'Start a new message to write from this one.');
			}
		}

		$mode = (string)($params['mode'] ?? 'new');
		if (!in_array($mode, array('reply', 'reply_all', 'forward', 'new'), true)) {
			$mode = 'new';
		}
		$clear = array(
			'iem_iea_inbound_email_alias_id'  => $alias_id,
			'iem_ied_inbound_email_domain_id' => intval($alias->get('iea_ied_inbound_email_domain_id')),
			'iem_thread_key'    => $this->sourceThreadKey($mode, intval($params['source_id'] ?? 0)),
			'iem_received_time' => gmdate('Y-m-d H:i:s'),
			'iem_is_read'       => true,
		);

		$sealed_dek = (string)($params['sealed_dek'] ?? '');
		if ($sealed_dek === '') {
			if ($existing !== null) {
				InboundEmailMessage::updateColumns(intval($existing->key), $clear);
				$message_id = intval($existing->key);
			} else {
				$row = new InboundEmailMessage(NULL);
				$row->set('iem_direction', 'draft');
				$row->set('iem_message_id_header', null);
				$row->set('iem_draft_author_user_id', $this->viewer->getUserId());
				foreach ($clear as $col => $val) {
					$row->set($col, $val);
				}
				foreach (array('iem_sender', 'iem_recipient', 'iem_subject', 'iem_body_plain', 'iem_body_html') as $col) {
					$row->set($col, '');
				}
				$row->save();
				$message_id = intval($row->key);
			}
			return array('draft_id' => $message_id, 'id' => $message_id,
				'sealed_ad_prefix' => InboundEmailMessage::sealedAdPrefix());
		}

		if ($existing === null) {
			throw new MailboxDraftsException('Save the draft before sealing it.');
		}
		$message_id = intval($existing->key);

		// Everything is checked before anything is written.
		$fields = is_array($params['fields'] ?? null) ? $params['fields'] : array();
		foreach ($fields as $col => $value) {
			if (!in_array($col, self::FORTRESS_DRAFT_FIELDS, true)) {
				throw new MailboxDraftsException('A draft does not carry "' . $col . '".');
			}
			if ($value !== null && $value !== '' && (!is_string($value) || strncmp($value, 'v1.edge.', 8) !== 0)) {
				throw new MailboxDraftsException(self::FORTRESS_REFUSAL);
			}
		}
		$keep = array();
		foreach ((array)($params['keep'] ?? array()) as $part) {
			$keep[(string)$part] = true;
		}
		$uploads = $this->fortressUploads($message_id, $params['parts'] ?? array(), $files, $keep);
		foreach ($uploads as $u) {
			$keep[$u['mime_part']] = true;
		}

		// New parts first, then the row in one transaction; parts the draft no
		// longer has go last, once the save is kept. A refused save removes the
		// parts it added and leaves the draft as it was.
		$made = array();
		$db = DbConnector::get_instance()->get_db_link();
		try {
			foreach ($uploads as $u) {
				$made[] = $this->persistFortressPart($message_id, $u);
			}
			$db->beginTransaction();
			InboundEmailMessage::updateColumns($message_id, $clear);
			InboundEmailMessage::acceptBrowserSealed($message_id, $sealed_dek, $fields,
				(string)($params['public_key'] ?? '') ?: null);
			$db->commit();
		} catch (Throwable $e) {
			if ($db->inTransaction()) { $db->rollBack(); }
			// The parts this save just made; the mailbox grant is checked above.
			SystemBase::rule_checked_write(function () use ($made) {
				foreach ($made as $m) {
					try { $m['file']->permanent_delete(); } catch (Throwable $e2) { /* best-effort */ }
					try { $m['att']->permanent_delete(); } catch (Throwable $e2) { /* best-effort */ }
				}
			});
			error_log('MailboxDrafts: Fortress draft ' . $message_id . ' refused: ' . $e->getMessage());
			throw new MailboxDraftsException('The draft could not be saved.');
		}
		$this->dropFortressParts($message_id, $keep);
		return array('draft_id' => $message_id, 'parts' => $this->fortressParts($message_id));
	}

	/** The conversation a reply or forward draft files into (a clear column). */
	private function sourceThreadKey(string $mode, int $source_id): ?string {
		if ($mode === 'new' || $source_id <= 0) {
			return null;
		}
		$src = new InboundEmailMessage($source_id, TRUE);
		if (!$src->key) {
			return null;
		}
		$alias_id = intval($src->get('iem_iea_inbound_email_alias_id'));
		if ($alias_id <= 0 || !$this->viewer->canAccess($alias_id)) {
			return null;
		}
		$tk = trim((string)$src->get('iem_thread_key'));
		return $tk !== '' ? substr($tk, 0, 255) : null;
	}

	/**
	 * The new parts of a Fortress draft save, matched to their uploads and
	 * checked: a part name the browser chose, ciphertext in the browser's
	 * format, and the plaintext size it declares within the compose limits.
	 */
	private function fortressUploads(int $message_id, $parts, array $files, array $keep): array {
		$by_name = array();
		foreach ($files as $f) {
			if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
				continue;
			}
			if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
				throw new MailboxDraftsException('An attachment failed to upload.');
			}
			$by_name[(string)($f['name'] ?? '')] = $f;
		}
		// The limits count what the draft will hold: the parts it keeps, and these.
		$count = 0;
		$running = 0;
		foreach ($this->fortressParts($message_id) as $held) {
			if (isset($keep[$held['mime_part']])) {
				$count++;
				$running += $held['size_bytes'];
			}
		}
		$held = array();
		foreach ($this->fortressParts($message_id) as $h) {
			$held[$h['mime_part']] = true;
		}
		$out = array();
		foreach ((is_array($parts) ? $parts : array()) as $p) {
			$part = (string)($p['mime_part'] ?? '');
			if (!preg_match(self::FORTRESS_PART_PATTERN, $part) || !isset($by_name[$part])) {
				throw new MailboxDraftsException('An attachment could not be read.');
			}
			// One part, one file: a name listed twice, or one the draft already holds.
			if (isset($held[$part])) {
				throw new MailboxDraftsException('An attachment could not be read.');
			}
			$held[$part] = true;
			$tmp = (string)($by_name[$part]['tmp_name'] ?? '');
			if ($tmp === '' || !is_uploaded_file($tmp)) {
				throw new MailboxDraftsException('An attachment could not be read.');
			}
			$size = intval($p['size'] ?? -1);
			$stored = intval($by_name[$part]['size'] ?? 0);
			// base64 of IV + ciphertext + tag, behind the v1.edge. prefix.
			if ($size < 0 || $stored !== 8 + 4 * intval(ceil(($size + 28) / 3))) {
				throw new MailboxDraftsException('An attachment could not be read.');
			}
			self::addWithinLimits($size, $count, $running);
			$bytes = file_get_contents($tmp);
			if ($bytes === false || strncmp($bytes, 'v1.edge.', 8) !== 0) {
				throw new MailboxDraftsException(self::FORTRESS_REFUSAL);
			}
			$out[] = array('mime_part' => $part, 'bytes' => $bytes, 'size' => $size,
				'inline' => !empty($p['inline']) && $p['inline'] !== 'false');
		}
		return $out;
	}

	/** Store one part as it came: a File named by message and part, and a blank ima_ row. */
	private function persistFortressPart(int $message_id, array $u): array {
		$file = InboundEmailMessage::storeFortressPartFile($message_id, (int)$this->viewer->getUserId(), $u);
		$att = InboundMessageAttachment::CreateEntry(array(
			'ima_iem_inbound_email_message_id' => $message_id,
			'ima_filename'     => '',
			'ima_content_type' => '',
			'ima_size_bytes'   => $u['size'],
			'ima_mime_part'    => $u['mime_part'],
			'ima_content_id'   => '',
			'ima_is_inline'    => $u['inline'],
			'ima_inline_by_body' => true, // decided by the body it was written with
			'ima_fil_file_id'  => (int)$file->key,
			'ima_is_sealed'    => true,
		));
		return array('file' => $file, 'att' => $att);
	}

	/** Remove every part of the draft not named in $keep (mime_part => true). */
	private function dropFortressParts(int $message_id, array $keep): void {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT ima_inbound_message_attachment_id, ima_mime_part, ima_fil_file_id
			FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ?');
		$stmt->execute(array($message_id));
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			if (isset($keep[(string)$r['ima_mime_part']])) {
				continue;
			}
			// The caller (saveFortressDraft) checked the grant and the draft's author.
			self::purgePart(intval($r['ima_inbound_message_attachment_id']), intval($r['ima_fil_file_id']));
		}
	}

	/**
	 * Permanently delete one of a draft's parts: its File, then its manifest row.
	 * Only for a draft whose mailbox grant and author the caller has checked
	 * (saveDraft, saveFortressDraft, loadDraftInScope): a member may not destroy
	 * rows by level, so their own draft's purge says that rule decided it.
	 */
	private static function purgePart(int $attachment_id, int $fil_id): void {
		SystemBase::rule_checked_write(function () use ($attachment_id, $fil_id) {
			if ($fil_id > 0) {
				$file = new File($fil_id, TRUE);
				if ($file->key) {
					try { $file->permanent_delete(); } catch (Throwable $e) { /* best-effort */ }
				}
			}
			$att = new InboundMessageAttachment($attachment_id, TRUE);
			if ($att->key) {
				try { $att->permanent_delete(); } catch (Throwable $e) { /* best-effort */ }
			}
		});
	}

	/** A Fortress draft's parts, as the browser needs them to fetch and open each. */
	private function fortressParts(int $message_id): array {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT ima_inbound_message_attachment_id, ima_mime_part, ima_size_bytes, ima_is_inline, ima_fil_file_id
			FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ?
			ORDER BY ima_inbound_message_attachment_id ASC');
		$stmt->execute(array($message_id));
		$out = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$inline = $r['ima_is_inline'];
			// A signed URL to the part's stored ciphertext, for a phone app that
			// reopens a draft (the browser fetches through its session page).
			$url = null;
			if ($r['ima_fil_file_id'] !== null) {
				$file = new File(intval($r['ima_fil_file_id']), TRUE);
				if ($file->key && !$file->get('fil_delete_time')) {
					$url = $file->mintSignedUrl('original', 900, 'full');
				}
			}
			$out[] = array(
				'id'         => intval($r['ima_inbound_message_attachment_id']),
				'mime_part'  => (string)$r['ima_mime_part'],
				'size_bytes' => intval($r['ima_size_bytes']),
				'inline'     => ($inline === true || $inline === 't' || $inline === 1 || $inline === '1'),
				'url'        => $url,
			);
		}
		return $out;
	}

	/**
	 * A draft the first Fortress call created and no sealed save has filled
	 * yet: nothing sealed, no compose state (every other save writes one), no
	 * content, no parts. Anything else holds something the browser must not
	 * overwrite.
	 */
	public static function isHollowDraft(InboundEmailMessage $row): bool {
		if ($row->get('iem_content_sealed') || InboundEmailMessage::isBrowserSealed($row)
				|| $row->get('iem_draft_state') !== null
				|| (string)$row->get('iem_subject') !== '' || (string)$row->get('iem_body_plain') !== ''
				|| (string)$row->get('iem_body_html') !== '') {
			return false;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT 1 FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ? LIMIT 1');
		$q->execute(array(intval($row->key)));
		return !$q->fetchColumn();
	}

	/** A hollow draft on a mailbox whose drafts are sealed in the browser. */
	private function isHollowFortressDraft(InboundEmailMessage $row): bool {
		if (!self::isHollowDraft($row)) {
			return false;
		}
		$alias = new InboundEmailAlias(intval($row->get('iem_iea_inbound_email_alias_id')), TRUE);
		try {
			return $alias->key && self::isFortressAlias($alias);
		} catch (Throwable $e) {
			return false;   // no seal target: not a Fortress mailbox this draft can be saved to
		}
	}

	/** getDraft()'s answer for a Fortress draft: the sealed columns, for the browser to open. */
	private function fortressDraftShape(InboundEmailMessage $row): array {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
		$stmt->execute(array(intval($row->key)));
		$raw = $stmt->fetch(PDO::FETCH_ASSOC) ?: array();
		return array(
			'draft_id' => intval($row->key),
			'alias_id' => intval($row->get('iem_iea_inbound_email_alias_id')),
			'fortress' => true,
			'sealed_ad_prefix' => InboundEmailMessage::sealedAdPrefix(),
			// The conversation a reply or forward draft joins, for the browser to
			// open its source again when it sends.
			'thread_key' => (string)($raw['iem_thread_key'] ?? ''),
			// A hollow draft has nothing sealed yet: the browser opens an empty compose.
			'sealed'   => InboundEmailMessage::isBrowserSealed($raw)
				? InboundEmailMessage::sealedForBrowser($raw, self::FORTRESS_DRAFT_FIELDS) : null,
			'parts'    => $this->fortressParts(intval($row->key)),
		);
	}

	/** Hard-delete a draft: row + ima_ manifest + backing Files (no draft trash). */
	public function deleteDraft(int $draft_id): bool {
		$row = $this->loadDraftInScope($draft_id);
		if ($row === null) {
			return false;
		}
		// loadDraftInScope() checked the mailbox grant and that the viewer wrote it.
		SystemBase::rule_checked_write(function () use ($row) {
			$row->permanent_delete();
		});
		return true;
	}

	/**
	 * Remove one regular (non-inline) attachment from a draft (the saved-chip ×,
	 * Fix 3): permanent-delete the backing File then the manifest row. The draft
	 * is author-scoped via loadDraftInScope; the ima_ row must belong to it and be
	 * non-inline (inline parts are managed by the body HTML, not the chip strip).
	 */
	public function deleteDraftAttachment(int $draft_id, int $attachment_id): bool {
		$row = $this->loadDraftInScope($draft_id);
		if ($row === null || $attachment_id <= 0) {
			return false;
		}
		$att = new InboundMessageAttachment($attachment_id, TRUE);
		if (!$att->key
			|| intval($att->get('ima_iem_inbound_email_message_id')) !== intval($row->key)
			|| $this->isInline($att)) {
			return false;
		}
		// loadDraftInScope() checked the mailbox grant and that the viewer wrote it.
		$fil_id = intval($att->get('ima_fil_file_id'));
		SystemBase::rule_checked_write(function () use ($att, $fil_id) {
			if ($fil_id > 0) {
				$file = new File($fil_id, TRUE);
				if ($file->key) {
					try { $file->permanent_delete(); } catch (Throwable $e) { /* best-effort */ }
				}
			}
			$att->permanent_delete();
		});
		return true;
	}

	// ── internals ────────────────────────────────────────────────────────────

	/** Load a draft row iff it is a draft, not deleted, and in the viewer's scope. */
	private function loadDraftInScope(int $draft_id): ?InboundEmailMessage {
		if ($draft_id <= 0) {
			return null;
		}
		$row = new InboundEmailMessage($draft_id, TRUE);
		if (!$row->key || $row->get('iem_delete_time') || $row->get('iem_direction') !== 'draft') {
			return null;
		}
		$alias_id = intval($row->get('iem_iea_inbound_email_alias_id'));
		if ($alias_id <= 0 || !$this->viewer->canAccess($alias_id)) {
			return null;
		}
		// A draft belongs to its author alone (Fix 1) — a co-grantee of the shared
		// mailbox or an all-access superadmin cannot open/edit/send/delete it. A
		// null/legacy author fails closed.
		if (intval($row->get('iem_draft_author_user_id')) !== $this->viewer->getUserId()) {
			return null;
		}
		return $row;
	}

	private function draftHasAttachments(int $message_id): bool {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT 1 FROM ima_inbound_message_attachments
			WHERE ima_iem_inbound_email_message_id = ? LIMIT 1');
		$stmt->execute(array($message_id));
		return (bool)$stmt->fetchColumn();
	}

	/** Non-inline attachment list for the reopen composer (chips). */
	private function draftAttachments(int $message_id): array {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT ima_inbound_message_attachment_id, ima_filename,
			ima_content_type, ima_size_bytes
			FROM ima_inbound_message_attachments
			WHERE ima_iem_inbound_email_message_id = ? AND ima_is_inline = false
			ORDER BY ima_inbound_message_attachment_id ASC');
		$stmt->execute(array($message_id));
		$out = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$out[] = array(
				'id'           => intval($r['ima_inbound_message_attachment_id']),
				'filename'     => $r['ima_filename'] ?: 'attachment',
				'content_type' => $r['ima_content_type'] ?: 'application/octet-stream',
				'size_bytes'   => intval($r['ima_size_bytes']),
			);
		}
		return $out;
	}

	/**
	 * The draft's inline (pasted-image) parts for the reopen composer (Fix 7):
	 * each carries its Content-ID and a short-lived signed URL to the decrypted
	 * bytes (the File decrypt hook serves a sealed inline image in the clear
	 * in-window; getDraft already gated on an open window for a sealed draft).
	 * The client rewrites cid:{content_id} img srcs to these URLs on open.
	 */
	private function draftInline(int $message_id): array {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php')); // INLINE_IMAGE_TTL
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT ima_content_id, ima_filename, ima_fil_file_id
			FROM ima_inbound_message_attachments
			WHERE ima_iem_inbound_email_message_id = ? AND ima_is_inline = true
			ORDER BY ima_inbound_message_attachment_id ASC');
		$stmt->execute(array($message_id));
		$out = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$cid = trim((string)$r['ima_content_id']);
			$fil_id = intval($r['ima_fil_file_id']);
			if ($cid === '' || $fil_id <= 0) {
				continue;
			}
			$file = new File($fil_id, TRUE);
			if (!$file->key || $file->get('fil_delete_time')) {
				continue;
			}
			$out[] = array(
				'content_id' => $cid,
				'filename'   => $r['ima_filename'] ?: 'image',
				'url'        => $file->mintSignedUrl('original', MailboxService::INLINE_IMAGE_TTL, 'full'),
			);
		}
		return $out;
	}

	/**
	 * Drop any inline part of the draft the user deleted from the editor (Fix 7):
	 * a stored inline attachment whose cid:{content_id} no longer appears in the
	 * sanitized body HTML is orphaned — remove its File + manifest row.
	 */
	private function pruneStaleInline(int $message_id, string $sanitized_html): void {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT ima_inbound_message_attachment_id, ima_content_id, ima_fil_file_id
			FROM ima_inbound_message_attachments
			WHERE ima_iem_inbound_email_message_id = ? AND ima_is_inline = true');
		$stmt->execute(array($message_id));
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$cid = trim((string)$r['ima_content_id']);
			if ($cid !== '' && strpos($sanitized_html, 'cid:' . $cid) !== false) {
				continue; // still referenced by the body
			}
			// The caller (saveDraft) checked the grant and the draft's author.
			self::purgePart(intval($r['ima_inbound_message_attachment_id']), intval($r['ima_fil_file_id']));
		}
	}

	/** Robust truthiness for ima_is_inline across PDO bool representations. */
	private function isInline(InboundMessageAttachment $att): bool {
		$v = $att->get('ima_is_inline');
		return ($v === true || $v === 't' || $v === 'true' || $v === '1' || $v === 1);
	}

	/** Count one more part of $size bytes on a draft, or refuse it: the compose limits. */
	private static function addWithinLimits(int $size, int &$count, int &$running): void {
		if ($size > MailboxSender::MAX_UPLOAD_BYTES) {
			throw new MailboxDraftsException('An attachment exceeds the per-file size limit.');
		}
		if (++$count > MailboxSender::MAX_UPLOAD_FILES) {
			throw new MailboxDraftsException('Too many attachments on this draft.');
		}
		$running += $size;
		if ($running > MailboxSender::MAX_TOTAL_BYTES) {
			throw new MailboxDraftsException('The draft attachments exceed the total size limit.');
		}
	}

	/**
	 * A part handed over as bytes (a mail program's draft, parsed from its MIME)
	 * rather than as an HTTP upload: no file to read, so none of the upload
	 * checks apply, and it may name its own Content-ID.
	 */
	private static function isGiven(array $f): bool {
		return array_key_exists('bytes', $f);
	}

	/**
	 * Refuse a save whose new files cannot all go on the draft: one that did not
	 * upload, or one past the per-file, count or total caps, counted with what
	 * the draft already holds ($message_id 0 for a new one). Asked before
	 * anything is written, so a refused save leaves nothing behind.
	 */
	private function checkUploads(int $message_id, array $files): void {
		if (!$files) {
			return;
		}
		$running = $message_id > 0 ? $this->draftAttachmentBytes($message_id) : 0;
		$count = $message_id > 0 ? $this->draftAttachmentCount($message_id) : 0;
		foreach ($files as $f) {
			$given = self::isGiven($f);
			if (!$given && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
				continue;
			}
			if (!$given && ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
				throw new MailboxDraftsException('An attachment failed to upload.');
			}
			$tmp = (string)($f['tmp_name'] ?? '');
			if (!$given && ($tmp === '' || !is_uploaded_file($tmp))) {
				throw new MailboxDraftsException('An attachment could not be read.');
			}
			self::addWithinLimits($given ? strlen((string)$f['bytes']) : intval($f['size'] ?? 0), $count, $running);
		}
	}

	/**
	 * Persist newly-uploaded files (checkUploads() took them) as private Files +
	 * ima_ manifest rows on the draft, sealed under the draft DEK when sealing.
	 * Mirrors MailboxSender's outbound-upload persistence.
	 */
	private function persistDraftUploads(int $message_id, array $files, ?string $dek, array $inline_manifest = array()): void {
		$crypto = null;
		if ($dek !== null) {
			require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
			$crypto = new VaultCrypto();
		}
		$pending_inline = $inline_manifest; // consumed as matching uploads arrive

		$index = 0;
		foreach ($files as $f) {
			$given = self::isGiven($f);
			if (!$given && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
				continue;
			}
			$bytes = $given ? (string)$f['bytes'] : file_get_contents((string)$f['tmp_name']);
			if ($bytes === false) {
				throw new MailboxDraftsException('An attachment could not be read.');
			}
			$name = $this->safeFilename((string)($f['name'] ?? 'attachment'));
			$index++;
			// A pasted inline image (matched by filename against the manifest) persists
			// as an inline part carrying its local id as Content-ID, so a reopened draft
			// resolves cid:{localId} back to the stored bytes (Fix 7). A part given as
			// bytes carries its Content-ID with it.
			$localId = ($given && trim((string)($f['content_id'] ?? '')) !== '')
				? substr(trim((string)$f['content_id'], '<> '), 0, 255)
				: MailboxSender::matchInlineLocalId($pending_inline, (string)($f['name'] ?? ''), $name);
			$is_inline = ($localId !== null);
			try {
				$mime = ($given && trim((string)($f['type'] ?? '')) !== '')
					? substr(trim((string)$f['type']), 0, 255)
					: (File::detect_mime_bytes($bytes) ?: 'application/octet-stream');
				$original_size = strlen($bytes);
				$prefix = $is_inline ? 'draftinl:' : 'draft:';
				$part_id = $prefix . $message_id . ':' . $index . ':' . bin2hex(random_bytes(3));
				$stored = $bytes;
				if ($crypto !== null) {
					$stored = $crypto->sealField($bytes, $dek, InboundEmailMessage::attachmentAd($message_id, $part_id));
				}
				MailboxSender::storeUploadedPart($message_id, $part_id, $stored, $name, $mime,
					$this->viewer->getUserId(), $crypto !== null, array(
						'ima_content_type' => $mime,
						'ima_size_bytes'   => $original_size,
						'ima_mime_part'    => substr($part_id, 0, 40),
						'ima_content_id'   => $is_inline ? $localId : null,
						'ima_is_inline'    => $is_inline,
					));
			} catch (Throwable $e) {
				error_log('MailboxDrafts: failed to persist draft upload "' . $name . '" on draft '
					. $message_id . ': ' . $e->getMessage());
			}
		}
	}

	private function draftAttachmentBytes(int $message_id): int {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT COALESCE(SUM(ima_size_bytes),0) FROM ima_inbound_message_attachments
			WHERE ima_iem_inbound_email_message_id = ?');
		$stmt->execute(array($message_id));
		return intval($stmt->fetchColumn());
	}

	private function draftAttachmentCount(int $message_id): int {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT COUNT(*) FROM ima_inbound_message_attachments
			WHERE ima_iem_inbound_email_message_id = ?');
		$stmt->execute(array($message_id));
		return intval($stmt->fetchColumn());
	}

	private function safeFilename(string $name): string {
		$name = str_replace(array("\r", "\n", '"', '\\', '/'), '', $name);
		$name = trim($name);
		return $name !== '' ? mb_substr($name, 0, 255) : 'attachment';
	}
}
?>
