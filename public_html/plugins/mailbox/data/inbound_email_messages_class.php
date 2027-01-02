<?php
/**
 * InboundEmailMessage - Stored inbound email messages (local mailbox).
 *
 * Persisted by InboundEmailRouter when an alias or catch-all is in
 * "store" or "forward_and_store" delivery mode. The admin Mailbox tab
 * reads from this table; tests query it instead of the Mailgun-stored
 * legacy iem_inbound_emails table.
 *
 * The unique_with constraint on (iem_message_id_header, iem_recipient,
 * iem_direction) is the dedup mechanism — see InboundEmailRouter::
 * storeMessage(). Direction is part of the key because mail between two
 * hosted mailboxes produces two legitimate rows for the same Message-ID +
 * address: the sender's outbound (Sent) copy and the recipient's inbound
 * copy. Sent-folder reconciliation (outbound vs outbound) and inbound
 * redelivery (inbound vs inbound) still dedup.
 *
 * Threading + state columns (iem_thread_key, iem_is_read, iem_is_starred,
 * iem_read_time) power the Gmail-style Mailbox Reader. Because each inbound
 * message becomes one row per (message, recipient) — one row per mailbox —
 * read/star state is simply a property of the row, shared among everyone with
 * access to that mailbox (team-inbox semantics). See MailboxService.
 *
 * Authentication verdicts (iem_dkim_result / iem_spf_result / iem_dmarc_result)
 * are NOT computed by the app — they are read from the message's
 * Authentication-Results header (stamped by the verifying MTA milters) via
 * AuthenticationResults. iem_auth_source records where the verdict came from —
 * 'milter' (our own MTA), 'relay' (the fronting relay's milters), a webhook
 * provider key ('mailgun' / 'sendgrid' / 'ses'), or 'none'. When no trusted
 * verdict is present the columns read 'unverified', never a hand-rolled 'fail'.
 * authIsVerified() / authReadout() below are the ONE place that turns a source
 * into "does this row's verdict mean anything, and what does it mean to a
 * person" — display surfaces ask them rather than keeping their own list.
 * See InboundEmailRouter and AuthenticationResults.
 *
 * IMAP-sourced messages are reference-backed: the poller stores headers + body
 * columns but leaves iem_raw_message empty and records a locator
 * (iem_iia_inbound_imap_account_id + iem_imap_uid/uidvalidity/folder) so
 * individual MIME parts can be re-fetched on demand. A non-null
 * iem_iia_inbound_imap_account_id marks a row reference-backed. See ImapIngestor
 * and specs/inbound_imap_provider.md.
 *
 * RAW-MESSAGE STORAGE DESCRIPTOR (specs/inbound_raw_message_storage.md). The heavy
 * RFC822 raw lives OUT of the database; iem_raw_storage_driver is the single source
 * of truth for where:
 *   - 'inline'  → in iem_raw_message (legacy rows + the write-failure fallback)
 *   - 'local'   → a file under {site_root}/storage/, located by iem_raw_storage_key
 *   - 'cloud'   → an object in the verified-private store, same key (set by the
 *                 shared CloudOffloadEngine; reversible)
 *   - 'remote'  → no platform copy; parts fetched on demand from IMAP (locator cols)
 * getRawMessage()/getRawMimePart() resolve the descriptor so callers are
 * transport- and tier-blind; RawMessageStore owns the byte I/O and key scheme.
 *
 * SPAM VERDICT (specs/inbound_email_spam_filtering.md). iem_spam_verdict is the
 * first-class disposition the reader filters on: 'spam' is held out of the inbox
 * and shown in the Spam view; 'ham'/NULL pass. It is set by the router's DMARC
 * rule for locally-received mail, by the IMAP junk-folder mapping for polled mail,
 * and by manual reader corrections. NULL means not evaluated (filtering disabled).
 *
 * CONTENT SPAM (specs/inbound_email_content_spam_filtering.md). A content scanner
 * (rspamd milter on the Postfix path; the provider's own spam flag on webhook paths)
 * is a second source OR'd into iem_spam_verdict by the router. iem_spam_score records
 * its numeric score. iem_spam_reason names which step of the verdict order
 * decided (spam_learning_in_core.md); iem_train_verdict is what the user's
 * own behaviour says about the message and iem_learned_verdict what SpamLearning
 * has taught the corpus (ibt_inbound_bayes_tokens). iem_sender_fingerprint ties
 * the row to its sender record (isr_inbound_sender_records).
 *
 * ENCRYPTION AT REST (specs/implemented/inbound_email_encryption_at_rest.md). When the
 * owning user (the alias's single grantee) holds a Sealed Vault (docs/sealed_vault.md),
 * InboundEmailRouter::storeMessage seals iem_sender/iem_subject/iem_body_plain/
 * iem_body_html under a per-message DEK (iem_sealed_key, sealed to the owner's vault
 * public key); iem_content_sealed marks a row sealed and iem_key_generation matches the
 * vault generation the DEK is sealed to (0 = never sealed — a Standard-tier mailbox with
 * no vault, or a row from before the owner had one). $sealed_fields + decryptSealedField()/
 * decryptSealedFieldStatic() are the generic Sealed Vault read hook: SystemBase::get()
 * decrypts automatically for a loaded model, and the raw-row paths (MailboxService,
 * ModelQueryExecutor) call decryptSealedFieldStatic() directly. A locked vault raises
 * VaultLockedException; an unsealed row (iem_content_sealed = false) is returned as-is —
 * there is nothing to decrypt. iem_sealed_owner_user_id records WHOSE vault the row is
 * sealed to at seal time — decryption resolves the owner from the row itself, immune to
 * later grant-list or alias changes. sealAd()/attachmentAd()/rawAd() are the single
 * source of the AD (additional data) row-binding convention every sealer/opener must
 * agree on byte-for-byte. Attachment Files record their own sealed state per file
 * (ima_is_sealed); a sealed-mailbox extraction-failure fallback stores the raw as one
 * AEAD blob (iem_raw_sealed) that getRawMessage() opens in-window.
 *
 * AI TRIAGE (specs/implemented/joinery_ai_email_triage.md). iem_ai_summary is the one AI-authored
 * message field the email_triage pipeline job writes — a one-line gist for the inbox,
 * content in miniature, so it is a $sealed_fields member like the body columns above.
 *
 * DEFERRED INGEST (specs/inbound_email_hardened_ingest_relay_executor.md § Phase 5). On a
 * relay-fronted deployment, MX-path relay-sealed mail arrives sealed to the owner's vault public
 * key and is stored PENDING-PARSE (iem_pending_parse) with the sealed blob in
 * iem_relay_sealed_raw until the next unlock, when DeferredIngest parses and seals it under a
 * fresh DEK. iem_relay_spool_id is the pull dedup key.
 *
 * COMPOSE MATURITY (specs/mailbox_compose_maturity.md). iem_bcc holds a composed row's
 * Bcc list in its own sealed column (never merged into iem_recipient, so reply-all on a
 * Sent copy can't re-leak it). iem_draft_state is a sealed JSON scratch column on
 * iem_direction='draft' rows (saved drafts). Both are compose-only sealed fields — see
 * isComposeOnlyField()/isComposedDirection() and the direction guard in decryptSealedField*().
 *
 * LOWERING UNSEAL (specs/mailbox_lowering_unseal.md). unsealAndPersistContent() is the
 * per-row inverse of sealing — owner-window-only, recovery-safe ordering (key wrapping
 * cleared last). aliasSealedContentActive() is the search-path key: the sealed FTS index
 * serves a mailbox only while sealed content actually remains.
 *
 * @version 1.71 - authReadout(): SPF and DKIM stand in for DMARC only where the service reports none; senderAttested() asks
 *                AuthenticationResults::passedDomains()
 * @version 1.70 - save() refuses a new row while the site's own disk is nearly full too, but not a member's draft
 *                or sent copy there
 * @version 1.69 - every column the sender's words reach is marked for the AI
 * @version 1.68 - a stopped lowering's row put right on a page view too, as the server's own write
 * @version 1.67 - an opened raw copy and the row that names it change under the row's lock (B565); a lowering says on the row
 *   that it has begun, and settleStoppedLowering() seals again what a stopped one left open once the mailbox seals again
 *   (B539, B573); an opened attachment is told by its decoded length, whatever it begins with (B568, B574); sealStoredRaw()
 *   keeps a raw copy whole, sealed (B545); rightRawRow() finds the opened copy a row does not name (B551)
 * @version 1.66 - sealPlainAttachments(): a raise seals the attachments that have files of their own (B585)
 * @version 1.65 - a lowering that was stopped is taken up again: a copy it had opened already, the raw or an attachment's,
 *   is read as the opened one it is, though the row still says sealed (B525); bytes in the browser's format are never
 *   taken for opened ones (B566), and a read says on the row that the raw copy is an opened one (B567)
 * @version 1.64 - a lowered message names the opened raw copy it was left with, not the sealed one in the row or the file
 *                store; a row lowered without that is read, and put right, from the file (loweredRaw(), B518)
 * @version 1.63 - iem_seal_attempt_time also notes a try at sealing a promoted row's recipient (PromotedRowRepair)
 * @version 1.62 - iem_seal_attempt_time also notes a try at parsing relay-sealed mail (DeferredIngest); iem_raw_sync_last_error
 *                also names listed attachments the raw copy did not have
 * @version 1.61 - endFinishedDrains() counts sealed messages in Trash as mail left; a Trash purge ends a finished drain too
 * @version 1.60 - an index of the rows on the mail key whose raw copy would not go (MailboxFortressLevel);
 *                iem_raw_sync_last_error also says a raw copy was missing when its message was sealed
 * @version 1.59 - iem_reply_to: the Reply-To list as the message carried it, sealed like iem_to
 * @version 1.58 - drainAllowed() checks the mailbox and domain rows too; endFinishedDrains() (reviewer2 R6)
 * @version 1.57 - drainAllowed(): the Fortress lowering walk acts only where the app lowered (D3)
 * @version 1.56 - singleOwnerUserId() and domainOwnerUserId() check the Fortress anchor seal of the row they answer from
 * @version 1.55 - authReadout() reads a Joinery Direct row as verified (origin 'direct', authOrigin())
 * @version 1.54 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.53 - the retention purges return the ids that went, so a caller can tell its own rows from the site's
 * @version 1.52 - PROMOTED_RESEAL_OWED_SQL and an index of exactly those rows by owner (PromotedRowRepair);
 *                live rows waiting to be parsed, by owner (DeferredIngest)
 * @version 1.51 - indexes for the Fortress raise backlog (rows by mailbox and domain not yet on the mail key)
 *                and the lowering's settle backlog (rows by owner with an attachment manifest)
 * @version 1.50 - $read_permission = 10: reading another person's message is the reader's all-access level (mail_access_hardening WP0)
 * @version 1.49 - ai_travel_filter(): an agent or chat read keeps to each domain's AI consent
 * @version 1.48 - access_owner_is(): a message is its mailbox's grant holders' and its sealed owner's (a draft its author's),
 *               so a holder below the personal level may change their own mail (MailboxViewer::holdsMessageRow)
 * @version 1.47 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.46 - senderDomainDisowns(): a DMARC fail under an enforcing policy, which no allow rule lifts
 * @version 1.45 - iem_dmarc_policy: the DMARC policy the verifier read; authRuleSaysSpam() exempts a fail under p=none
 * @version 1.44 - an offloaded raw records its file store and full key (iem_raw_bkt_backup_target_id,
 *                 iem_raw_remote_key); reads and deletes follow them (specs/storage_targets.md WP6)
 * @version 1.43 - save() refuses a new row at the site's disk allowance (MailboxAtDiskAllowance)
 * @version 1.42 - iem_spam_synced_time: the correction a two-way IMAP feed last carried to the
 *   source's Junk folder (ImapSyncer::pushSpam)
 * @version 1.41 - spamReasonText(); spam learning in core: iem_train_verdict, iem_learned_tokenizer, iem_spam_reason,
 *   iem_spam_meta, iem_sender_fingerprint, iem_sender_recorded
 * @version 1.40 - iem_spam_corrected_time: when a member marked the row spam / not spam, which is
 *   what the spam-learning pass teaches (a scanner's own verdict is never a correction)
 * @version 1.39 - iem_unseal_attempt_time / iem_seal_attempt_time: a level change passes a row that
 *   failed to convert by for a while; unsealAndPersistContent() reports its outcome
 * @version 1.38 - adoptRelayClientKey(): a relay-sealed Fortress arrival keeps the relay's DEK
 *                (generation RELAY_UNOPENABLE_GENERATION marks one no vault holding the mailbox
 *                can open); acceptRelayParse() stores the browser's parse of it under that key
 * @version 1.37 - index on sealed live rows by (owner, mailbox, domain), for the reader's
 *   per-load unseal question
 * @version 1.36 - isBrowserSealed() and unwrapDekInWindow() go by the key's custody, so a
 *   row moved back off end-to-end (v2.edgeseal.user.) reads in the window; its
 *   v1.edge. fields unseal and an outbound recipient in that format is sealed;
 *   unsealing such a row puts its attachment names back first and leaves no Fortress-only
 *   column behind (FORTRESS_DERIVED); browserCustodyPage() and browserCustodyBacklog()
 *   answer the lowering walk in SQL; MAIL_KEY_PREFIX / mailKeySql() are the one spelling of
 *   "sealed to the mail key"; iem_fortress_move_attempt_time
 * @version 1.35 - search text capped at 32768 characters; iem_search_written_time, set by
 *   sealedWriteMarks() in the UPDATE that writes iem_search_text: what a browser's search
 *   index catches up by (specs/client_custody_mail.md § R5)
 * @version 1.34 - $browser_appendable_fields (the AI verdicts) and browserAppendRefusal()
 *   for SystemBase::acceptBrowserSealedFields() (specs/fortress_mail_device_ai.md § R4)
 * @version 1.33 - Fortress (specs/client_custody_mail.md): sealScopeForWrite()
 *   answers `mail` for a Fortress mailbox, isBrowserSealed(), and the sealed
 *   iem_search_text / iem_snippet / iem_attachment_manifest columns
 * @version 1.32 - iem_source_message_key, iem_source_gone_time, iem_push_attempts,
 *   iem_push_retry_after (specs/implemented/imap_client_hardening.md F6, F15, F11)
 * @version 1.31.1 - comment wording: Private plus the relay-sealing and sending-lock add-ons
 * @version 1.31 - iem_raw_sync_last_error: why the last offload attempt did not move the raw message
 * @version 1.30
 * @changelog 1.30 - iem_to / iem_cc: the To and Cc lists as the message carried
 *   them (MailAddressList canonical form), sealed on every direction, so a
 *   received message shows who else it went to and Reply All includes them.
 * @version 1.29
 * @changelog 1.29 - authRuleSaysSpam(): the one definition of the authentication
 *   spam rule, asked at ingest and again by the reader to explain a filing.
 * @version 1.28
 * @changelog 1.28 - two mailbox-scoped partial indexes (live rows, trashed rows)
 *   so the reader's list and count queries stop scanning the whole table.
 * @version 1.27
 * @changelog 1.27 - scopeSealedContentActive(): the sealed-content check over a
 *   set of mailboxes, for a search that spans every mailbox the viewer holds.
 * @version 1.26
 * @changelog 1.26 - iem_self_delivered + markSelfDelivered(): a message sent to
 *   the mailbox that composed it reconciles onto the composer's row instead of
 *   storing the delivered copy as a second one, and the flag carries that one row
 *   into the Inbox (specs/bugfix_self_addressed_send.md).
 * @version 1.25
 * @changelog 1.25 - a second retention window, purgeExpiredUnmatched(): stored mail
 *   for an address no alias claims ages out on its own setting. Nothing removed it
 *   before — it is in no mailbox, so nobody trashes it, and the Trash window only
 *   ever sees a row somebody threw away. purgeSelected() is the shared reclaimer.
 * @changelog 1.24 - iem_raw_headers: the RFC822 header block retained at push
 *   ingest (specs/mailbox_show_original_coverage.md), a sealed optional field
 *   on every direction, so Show original can answer a lean record with the
 *   wire headers instead of nothing.
 * @version 1.23
 * @changelog 1.23 - openSealedAttachment() honors a redeemed serve grant
 *   (includes/FileServeGrant.php) for both sealed shapes, so a cookie-less
 *   signed fetch decrypts what its signature already authorizes
 *   (specs/bugfix_sealed_inline_images.md). No grant → the owner's window,
 *   exactly as before.
 * @version 1.22
 * @changelog 1.22 - iem_reseal_pending + a narrow decryptSealedFieldStatic()
 *   override (specs/bugfix_promoted_sent_row_sealing.md): a Sent-folder
 *   direction promotion leaves the inbound-written plaintext recipient on a now-
 *   outbound sealed row. The override hands that one enumerated shape back as
 *   the true value instead of tripping the corruption check; PromotedRowRepair
 *   seals it under the row DEK at the owner's next unlocked visit.
 * @version 1.21
 * @changelog 1.21 - getRawMimePart() parses through MimeParse, so a message
 *   whose body quotes its own MIME boundary answers null instead of hanging
 *   the request
 * @version 1.20
 * @changelog 1.20 - openSealedAttachment() understands the self-sealed File
 *   shape (specs/mailbox_attachment_byte_custody.md) alongside the legacy
 *   message-DEK one, so no reader can hand back container bytes as plaintext.
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class InboundEmailMessageException extends SystemBaseException {}

/**
 * A server-side reader reached a Fortress row (InboundEmailMessage::
 * isBrowserSealed()): its content is sealed to a key only the owner's devices
 * hold, so there is nothing here to open. Readers that walk many rows check the
 * predicate first and leave such a row out; this is what the ones that open a
 * single named row throw (specs/client_custody_mail.md § R7).
 */
class MailboxBrowserSealedException extends RuntimeException {}

class InboundEmailMessage extends SystemBase {

	/**
	 * A new message row is refused while there is no room for more mail
	 * (DiskAllowance::isFull()): this site at its disk allowance on a shared host
	 * (specs/multi_tenant_docker_hosts.md WP4), or its own disk nearly full. This
	 * is the one write every way mail arrives shares (the router, the IMAP feed,
	 * Direct, an import). Each caller defers on MailboxStoreDeclined, so the
	 * message waits at its source and lands once room is made. An existing row
	 * saves, and so does what a member writes on a site with no allowance: a
	 * draft, and the copy of what they sent.
	 */
	function save($debug = false) {
		if (!$this->key && DiskAllowance::isFull()
				&& (DiskAllowance::state() !== null
					|| !in_array($this->get('iem_direction'), array('draft', 'outbound'), true))) {
			throw new MailboxAtDiskAllowance('This site has no room for more mail; the message is not stored');
		}
		return parent::save($debug);
	}

	public static $prefix = 'iem';
	public static $tablename = 'iem_inbound_email_messages';
	public static $access_class = 'personal';
	/**
	 * Reading a message one holds no grant on is the reader's all-access rule,
	 * level 10 (MailboxViewer::isAllAccess()), not the personal class's 6. The
	 * two must agree: a level 6 to 9 staff chat with data access on is then
	 * scoped to its own rows by ChatTurnContext::ownerScopedReads(), the same
	 * fence the mailbox reader puts in front of such an account.
	 */
	public static $read_permission = 10;
	public static $pkey_column = 'iem_inbound_email_message_id';

	/**
	 * The owner rule (spec declared_permissions 3.2): a message belongs to the
	 * holders of a grant on its mailbox and to the owner whose vault it is sealed
	 * to (as $ai_owner_field says), and a draft to its author alone. Unmatched
	 * mail sealed to no one has no owner and is level-only.
	 */
	public function access_owner_is($user_id): bool {
		return MailboxViewer::holdsMessageRow((int)$user_id,
			(int)$this->access_stored('iem_iea_inbound_email_alias_id'),
			(string)$this->access_stored('iem_direction'),
			(int)$this->access_stored('iem_draft_author_user_id'),
			(int)$this->access_stored('iem_sealed_owner_user_id'));
	}

	// Retention: two windows, because this table holds two kinds of row an
	// operator would answer "how long do we keep it?" about differently. Mail a
	// member threw away is theirs and they decided; mail nobody was addressed by
	// was never anyone's. Answering one does not answer the other, so they are
	// separate settings rather than one window quietly governing both.
	//
	// Both are the method form rather than an age column: each row owns
	// attachment Files and a stored raw object that a bulk DELETE would leak.
	// 0 in either setting means never purge.
	public static $retention_policy = array(
		array(
			'key'            => 'trash',
			'label'          => 'Mailbox trash',
			'purge_method'   => 'purgeExpiredTrash',
			'window_setting' => 'mailbox_trash_retention_days',
		),
		array(
			'key'            => 'unmatched',
			'label'          => 'Unmatched mail',
			'purge_method'   => 'purgeExpiredUnmatched',
			'window_setting' => 'mailbox_unmatched_retention_days',
		),
		array(
			'key'            => 'stopped_writes',
			'label'          => 'Unfinished copies of mail',
			'purge_method'   => 'purgeStoppedWrites',
			'window_setting' => null,
		),
	);

	// Spam disposition (specs/inbound_email_spam_filtering.md). A NULL verdict
	// means the message was not evaluated (filtering disabled).
	const SPAM_VERDICT_HAM  = 'ham';
	const SPAM_VERDICT_SPAM = 'spam';

	// Sealed Vault generic read hook (docs/sealed_vault.md) — decrypted transparently
	// by SystemBase::get() for a loaded model; raw-row readers call
	// decryptSealedFieldStatic() directly (see class docblock). iem_recipient is
	// sealed ONLY on an outbound row (§ 4.6 — the recipient list is real content
	// worth sealing there; an inbound row's iem_recipient is the receiving
	// alias address, routing metadata, and is never sealed even on an otherwise
	// sealed row) — see the iem_direction check in decryptSealedField() below.
	// iem_recipient and iem_bcc are "compose-only" sealed fields: real content on a
	// composed row (outbound Sent copy or a saved draft), routing-only/absent on an
	// inbound row — the direction guard in decryptSealedField*() seals them only when
	// iem_direction is 'outbound' or 'draft'. iem_draft_state (compose scratch JSON)
	// is likewise sealed and only ever set on a draft row.
	// iem_to / iem_cc (the To and Cc lists as the message carried them) are content
	// on EVERY direction — who else a received message went to is as much the
	// owner's business as who they wrote to — so they seal like iem_sender, with no
	// direction guard. iem_reply_to (where the sender asked replies to go) is the
	// same kind of content and seals the same way.
	// iem_search_text / iem_snippet / iem_attachment_manifest (FORTRESS_DERIVED)
	// exist only on a Fortress row (specs/client_custody_mail.md § R2), where the
	// server can open nothing: they carry what the server derives from the
	// plaintext on every other row (the search index input, the list preview, the
	// attachment names). A row leaving Fortress drops them.
	public static $sealed_fields = array('iem_sender', 'iem_subject', 'iem_body_plain', 'iem_body_html', 'iem_recipient', 'iem_bcc', 'iem_draft_state', 'iem_ai_summary', 'iem_ai_scan', 'iem_raw_headers', 'iem_to', 'iem_cc', 'iem_reply_to', 'iem_search_text', 'iem_snippet', 'iem_attachment_manifest');

	// Sealing runs through this class's own sealAndPersistContent() /
	// sealExistingRow() paths,
	// which reuse the message DEK so attachments and the raw message stay
	// readable under the same key.
	public static $seal_on_save = false;

	/**
	 * Sealed columns that are legitimately absent on a given row: a message may
	 * never have been AI-triaged, and only a composed row carries bcc or draft
	 * state. An empty value in one of these is nothing rather than ciphertext,
	 * so the unseal pass skips it instead of trying to AEAD-open ''.
	 *
	 * Declared beside $sealed_fields on purpose. It used to be an array literal
	 * buried in unsealAndPersistContent(), which meant adding a sealed optional
	 * column silently broke unsealing until someone ran the lowering test — the
	 * same "the safe thing is the thing you have to remember" shape this file's
	 * updateContentColumns() note describes.
	 */
	/**
	 * The AI verdicts a Fortress owner's browser computes and seals under the
	 * row's own key (specs/fortress_mail_device_ai.md § R4), and nothing else —
	 * never a body, a subject or a sender (SystemBase::acceptBrowserSealedFields()).
	 */
	public static $browser_appendable_fields = array('iem_ai_summary', 'iem_ai_scan');

	public static $optional_sealed_fields = array('iem_bcc', 'iem_draft_state', 'iem_ai_summary', 'iem_ai_scan', 'iem_raw_headers', 'iem_to', 'iem_cc', 'iem_reply_to', 'iem_search_text', 'iem_snippet', 'iem_attachment_manifest');

	// AI surface (docs/example_class.php § AI): recipes may read mail through the
	// query_model tool. On a protected domain a locked row is EXCLUDED from
	// results (never a placeholder) and stays pending for post-unlock catch-up —
	// ModelQueryExecutor::decryptSealedFields() enforces this against $sealed_fields.
	// Message content is untrusted input (anyone can mail you), so the executor
	// wraps sender/subject/body with the per-run injection nonce.
	//
	// Member read-scope: a non-admin member's AI reads are contained to rows they
	// own by iem_sealed_owner_user_id — so a member's recipe reads their OWN
	// sealed mail (in-window), never anyone else's. Standard (unsealed) rows carry
	// no owner in that column, so they stay invisible to members' recipes; admins
	// always read cross-user.
	public static $ai_readable = true;
	public static $ai_description = 'Received and sent email messages (subject, sender, body, AI triage summary).';
	// Drafts (specs/mailbox_compose_maturity.md § Phase 2) are compose scratch: never
	// triaged, summarized, or readable through the query_model AI tool. ModelQueryExecutor
	// appends this fixed predicate to every AI read of this model.
	public static $ai_read_filter = "iem_direction IS DISTINCT FROM 'draft'";
	public static $ai_owner_field = 'iem_sealed_owner_user_id';
	// Everything the sender wrote, and what was made from it: the search text, the
	// snippet, the spam filter's notes and the AI's own summary all repeat their words.
	public static $ai_untrusted_fields = array('iem_sender', 'iem_subject', 'iem_body_plain', 'iem_body_html',
		'iem_raw_message', 'iem_raw_headers', 'iem_recipient', 'iem_to', 'iem_cc', 'iem_bcc', 'iem_reply_to',
		'iem_message_id_header', 'iem_search_text', 'iem_snippet', 'iem_attachment_manifest', 'iem_spam_meta',
		'iem_ai_scan', 'iem_ai_summary');

	/**
	 * The rows a model on an endpoint of this trust class may read: those whose
	 * domain's AI consent reaches that far (ModelQueryExecutor). A local model
	 * reads every domain's mail; a trusted one, mail its domain lets reach
	 * trusted vendors or any cloud; anything else, mail its domain lets reach
	 * any cloud. A consent that is not one of the three reads as local, as
	 * InboundEmailDomain::ai_processing_consent() reads it.
	 */
	public static function ai_travel_filter(string $endpoint_trust): ?string {
		if ($endpoint_trust === InboundEmailDomain::CONSENT_LOCAL) {
			return null;
		}
		$allowed = $endpoint_trust === InboundEmailDomain::CONSENT_TRUSTED
			? array(InboundEmailDomain::CONSENT_TRUSTED, InboundEmailDomain::CONSENT_CLOUD)
			: array(InboundEmailDomain::CONSENT_CLOUD);
		return 'iem_ied_inbound_email_domain_id IN (SELECT ied_inbound_email_domain_id FROM '
			. InboundEmailDomain::$tablename . " WHERE lower(trim(ied_ai_processing_consent)) IN ('"
			. implode("', '", $allowed) . "'))";
	}

	protected static $foreign_key_actions = [
		// permanent_delete, not cascade: this model's permanent_delete() override
		// deletes file-backed attachment bytes, and a flat SQL delete skips it.
		'iem_ied_inbound_email_domain_id' => ['action' => 'permanent_delete'],
		'iem_iea_inbound_email_alias_id'  => ['action' => 'null'],
		'iem_iia_inbound_imap_account_id' => ['action' => 'null'],
		// Deleting the import run must never delete the mail it brought in — that
		// is what Undo is for, and it is an explicit choice. Losing the tag only
		// costs the ability to reverse the run later.
		'iem_mir_mail_import_run_id'      => ['action' => 'null'],
		// The file store an offloaded raw is in: never removed for good under it.
		'iem_raw_bkt_backup_target_id'    => ['action' => 'prevent', 'source_table' => 'bkt_backup_targets',
			'message' => 'offloaded mail is still stored in this file store; move it or pull it back first'],
	];

	public static $field_specifications = array(
		'iem_inbound_email_message_id'    => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'iem_ied_inbound_email_domain_id' => array('type'=>'int4', 'is_nullable'=>false),
		'iem_iea_inbound_email_alias_id'  => array('type'=>'int4'),
		// iem_sender/iem_subject/iem_recipient hold ciphertext once sealed, so all
		// are 'text' — varchar caps are too small for base64 + AEAD overhead
		// (iem_recipient carries a sealed outbound row's full recipient list).
		'iem_sender'              => array('type'=>'text'),
		'iem_recipient'           => array('type'=>'text'),
		// Bcc on a composed row (specs/mailbox_compose_maturity.md § Phase 1). Its OWN
		// sealed column, never merged into iem_recipient — so reply-all on your own Sent
		// copy can structurally never re-leak a bcc'd address. NULL on inbound rows.
		'iem_bcc'                 => array('type'=>'text', 'is_nullable'=>true),
		// The To and Cc lists as the message carried them, in MailAddressList's
		// canonical form ("Name" <addr>, ...), on every direction: an inbound row's
		// iem_recipient is only the one routing address the envelope delivered to,
		// so without these the reader cannot show who else a received message went
		// to, and Reply All cannot include them. NULL on a row stored before these
		// columns existed (the read path then falls back to iem_raw_headers).
		'iem_to'                  => array('type'=>'text', 'is_nullable'=>true),
		'iem_cc'                  => array('type'=>'text', 'is_nullable'=>true),
		// The Reply-To list as the message carried it (canonical form), sealed like
		// iem_to: where Reply sends. NULL when the message had none, or on a row
		// stored before the column (the read path falls back to iem_raw_headers).
		'iem_reply_to'            => array('type'=>'text', 'is_nullable'=>true),
		// Draft scratch state (specs/mailbox_compose_maturity.md § Phase 2): a sealed JSON
		// string {mode, source_id, to, cc} holding what the existing columns can't (To vs Cc
		// split, reply/forward source + mode) so reopening a draft restores the exact fields.
		// Only ever set on an iem_direction='draft' row; NULL everywhere else.
		'iem_draft_state'         => array('type'=>'text', 'is_nullable'=>true),
		// Draft author (compose maturity fix pack): a draft is PERSONAL compose state,
		// owned by the user who is writing it — never shared with co-grantees of the
		// alias and never visible to an all-access superadmin. Set only while
		// iem_direction='draft'; cleared on morph to outbound.
		'iem_draft_author_user_id' => array('type'=>'int8', 'is_nullable'=>true),
		'iem_subject'             => array('type'=>'text'),
		'iem_body_plain'          => array('type'=>'text'),
		'iem_body_html'           => array('type'=>'text'),
		'iem_raw_message'         => array('type'=>'text'), // legacy/'inline' only — new push writes leave this empty
		// The RFC822 header block, retained at push ingest even though the lean
		// record discards the raw (specs/mailbox_show_original_coverage.md): the
		// wire truth (Received chain, charsets, DKIM as sent) that debugging
		// needs and no parsed column preserves. Sealed content (a $sealed_fields
		// member — headers name correspondents); absent on rows stored before
		// the column existed and on composed rows, which have no wire original.
		'iem_raw_headers'         => array('type'=>'text', 'is_nullable'=>true),
		// Encryption at rest (specs/implemented/inbound_email_encryption_at_rest.md).
		// iem_sealed_key is the per-message DEK, sealed to the owner's vault public key
		// (null when never sealed). iem_key_generation matches the vault generation the
		// DEK is sealed to; 0 = not sealed (Standard-tier / no vault). iem_content_sealed
		// marks a row whose content columns hold ciphertext; a row can exist with
		// iem_content_sealed = false and empty content columns mid-ingest (the crash
		// window InboundEmailRouter::storeMessage's UPDATE closes) or permanently for a
		// Standard-tier message, which is never sealed and holds plaintext throughout.
		'iem_sealed_key'          => array('access_class' => 'keys', 'type'=>'text', 'is_nullable'=>true),
		'iem_key_generation'      => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
		'iem_content_sealed'      => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// Whose vault this row's DEK is sealed to, recorded AT SEAL TIME — the
		// decrypt paths resolve the owner from here, so later grant-list or
		// alias changes can never strand already-sealed mail (null only on a
		// legacy row; readers fall back to the live single-grantee resolution).
		'iem_sealed_owner_user_id' => array('type'=>'int8', 'is_nullable'=>true),
		// The stored raw (fallback shape) is itself an AEAD blob under the
		// message DEK — set by the sealed-mailbox extraction-failure fallback
		// (InboundEmailRouter::persistRawAndManifest); getRawMessage() opens it.
		'iem_raw_sealed'          => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// Deferred ingest — hardened ingest relay (specs/inbound_email_hardened_ingest_relay_executor.md
		// § Phase 5). For MX-path relay-sealed mail the relay seals the WHOLE raw message to the
		// owner's vault public key (an X-Wing seal → SealedBox::openDek, NOT the per-message
		// DEK). While the owner is logged out the pull consumer (the relay reconcile task) can only store
		// operational metadata + this sealed blob in a PENDING-PARSE state: threading and unread
		// counts work, but subject/sender/body/attachments do not exist as fields yet. At the next
		// unlock DeferredIngest opens iem_relay_sealed_raw, runs the full pipeline (parse, filters,
		// attachment split, seal fields under a fresh per-message DEK), then clears both columns.
		// Standard/Private MX mail is opened at pull with the ambient transport key and ingested
		// immediately, so it is never pending. iem_relay_spool_id is the pull dedup key (a re-pull
		// of an un-acked-but-stored item is a no-op via the unique constraint).
		'iem_pending_parse'       => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'iem_relay_sealed_raw'    => array('type'=>'text', 'is_nullable'=>true),
		'iem_relay_spool_id'      => array('type'=>'varchar(255)', 'is_nullable'=>true, 'unique'=>true),
		// Sealing debt from a Sent-folder direction promotion (specs/bugfix_promoted_sent_row_sealing.md).
		// An IMAP-stored row is sealed as INBOUND — recipient in the clear, which is
		// correct there — and a later promotion to outbound makes that plaintext a
		// sealed-contract violation the promoting cron process cannot pay (sealing
		// under the row's existing DEK needs the owner's in-window secret). This flag
		// marks the debt; PromotedRowRepair (a VaultDeferredWork consumer) pays it at
		// the owner's next unlocked visit. The repair predicate ALSO matches rows
		// where the flag was never set (a plaintext recipient on a sealed outbound
		// row is the debt, flag or no flag), so pre-existing broken rows heal too.
		'iem_reseal_pending'      => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// How this message reached the box, and whether it earned the
		// verified-direct mark (docs/joinery_direct.md § The social signal).
		//
		// The mark asserts exactly two things: the sending INSTANCE was
		// cryptographically verified, and the sender is in THIS recipient's
		// contacts. Not "trusted human". It is applied by the receiver from
		// verified transport plus contact membership, never from anything in the
		// message itself, which is what makes it unforgeable from content — and
		// it never appears on the SMTP fallback path.
		'iem_transport'           => array('type'=>'varchar(20)', 'is_nullable'=>true), // null = SMTP/IMAP as before; 'joinery_direct'
		'iem_direct_verified'     => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// Raw-message storage descriptor (specs/inbound_raw_message_storage.md).
		'iem_raw_storage_driver'    => array('type'=>'varchar(16)', 'default'=>'inline'), // inline | local | cloud | remote
		'iem_raw_storage_key'       => array('type'=>'varchar(500)'),                     // relative key (local/cloud); null for inline/remote
		'iem_raw_bkt_backup_target_id' => array('type'=>'int8'),                          // cloud: the file store the raw is in
		'iem_raw_remote_key'        => array('type'=>'varchar(1024)'),                    // cloud: the full key it was written under
		'iem_raw_sync_failed_count' => array('type'=>'int4', 'default'=>0),               // offload retry counter (engine failure cap)
		'iem_raw_sync_last_attempt' => array('type'=>'timestamp(6)'),                     // offload breadcrumb
		'iem_raw_sync_last_error'   => array('type'=>'varchar(255)'),                     // why the last offload attempt did not move it, or what was missing (the copy, or a part of it) when the message was sealed
		'iem_message_id_header'   => array('type'=>'varchar(255)', 'unique_with'=>array('iem_recipient', 'iem_direction')),
		'iem_thread_key'          => array('type'=>'varchar(255)'), // indexed via migration iem_001 (no declarative non-unique index support)
		'iem_direction'           => array('type'=>'varchar(10)', 'default'=>'inbound', 'is_nullable'=>false), // inbound | outbound (reply/forward sent from the reader)
		// A composed message that was ALSO delivered to the mailbox that sent it —
		// mail addressed to yourself (specs/bugfix_self_addressed_send.md). The
		// composer's row is the only row: the delivered copy reconciles onto it
		// rather than storing a second one, and this flag is what puts that one row
		// in the Inbox as well as in Sent. Without it the Inbox, which is defined as
		// "not outbound", could not show a message the member sent.
		'iem_self_delivered'      => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'iem_is_read'             => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'iem_is_starred'          => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		// "Skip the Inbox" (specs/implemented/inbound_email_filters.md). An archived
		// message is hidden from the default Inbox view but still reachable in All
		// Mail; orthogonal to read/star. Set by the Archive reader action or a filter.
		'iem_is_archived'         => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'iem_read_time'           => array('type'=>'timestamp(6)'),
		'iem_dkim_result'         => array('type'=>'varchar(16)'),
		'iem_spf_result'          => array('type'=>'varchar(16)', 'default'=>'unverified'),
		'iem_dmarc_result'        => array('type'=>'varchar(16)', 'default'=>'unverified'),
		// The DMARC policy the sender's domain published (none | quarantine | reject), as the
		// verifier read it. NULL when the verifier did not say. The auth rule needs it: a fail
		// under p=none is a signal, not a verdict (authRuleSaysSpam).
		'iem_dmarc_policy'        => array('type'=>'varchar(16)', 'is_nullable'=>true),
		'iem_auth_source'         => array('type'=>'varchar(20)', 'default'=>'none'),
		// Spam disposition (specs/inbound_email_spam_filtering.md): 'ham' | 'spam';
		// NULL = not evaluated (filtering disabled). Drives the reader's inbox/Spam split.
		'iem_spam_verdict'        => array('type'=>'varchar(10)'),
		// Content spam (specs/inbound_email_content_spam_filtering.md). Recorded score
		// from the scanner/provider (display/tuning only, NEVER read for disposition);
		// NULL = none reported. iem_learned_verdict is the last verdict actually taught
		// to the spam corpus (ibt_inbound_bayes_tokens) — SpamLearning teaches a
		// row whenever iem_train_verdict diverges from it; NULL = never taught.
		'iem_spam_score'          => array('type'=>'numeric'),
		'iem_learned_verdict'     => array('type'=>'varchar(10)'),
		// When a member last marked this row spam / not spam (UTC); NULL = never
		// corrected. Shown on the message timeline.
		'iem_spam_corrected_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// On an IMAP-polled row, the iem_spam_corrected_time a two-way feed last
		// carried to the source (moved into or out of its Junk folder). The row's
		// correction is unsent while iem_spam_corrected_time is later; NULL = none
		// sent. A verdict the source's own folders give the row never overrides an
		// unsent correction.
		'iem_spam_synced_time'    => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// What the user's own behaviour says about this message (specs/
		// spam_learning_in_core.md § Teaching): 'spam' from Mark as spam, 'ham'
		// from Not spam, Always allow, or a reply the user sent to it. NULL = no
		// evidence, so a verdict ingest wrote is never taught and the classifier
		// never trains on its own output.
		'iem_train_verdict'       => array('type'=>'varchar(10)', 'is_nullable'=>true),
		// SpamBayes::TOKENIZER_VERSION the row was taught under. Unteaching a row
		// taught by an older tokenizer skips the token subtraction.
		'iem_learned_tokenizer'   => array('type'=>'int2', 'is_nullable'=>true),
		// The step of the verdict order that decided iem_spam_verdict
		// (InboundEmailRouter::classifySpam): auth, scanner, reply, contact,
		// correspondent, rescued, sender_history, bayes, none, or rule when a mail
		// rule had the last word. Clear on every row, sealed ones included.
		'iem_spam_reason'         => array('type'=>'varchar(20)', 'is_nullable'=>true),
		// The meta tokens computed at ingest from clear facts (first contact,
		// catch-all, auth results, scanner band, burst) and whether Bayes was
		// voting then, in SpamMeta's short code form. Never a content word, so it
		// is clear on sealed rows; teaching reads the same facts the verdict saw.
		'iem_spam_meta'           => array('type'=>'text', 'is_nullable'=>true),
		// HMAC of the header From address under mailbox_sender_fingerprint_key,
		// computed while the plaintext is in hand (SpamSenderRecords). '' = the
		// From had no usable address. NULL on Fortress mail, which the server
		// never reads, and on rows the backfill has not reached.
		'iem_sender_fingerprint'  => array('type'=>'varchar(64)', 'is_nullable'=>true),
		// Whether this row's facts are in the sender record (isr_): an inbound
		// row's arrival, an outbound row's recipients. Ingest and sending set it;
		// the backfill takes the rows from before.
		'iem_sender_recorded'     => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// AI security scan (specs/joinery_ai_email_security_scan.md). A danger
		// score (0-10) plus the model's verdict/red-flags/summary for mail that
		// passes the auth/spam filters above but is malicious in content — what
		// those filters structurally cannot catch. Written ONLY by
		// EmailSecurityScanJob::recordVerdict() (not $ai_writable_fields); NULL
		// score/scan/time = not yet scanned by any recipe.
		'iem_ai_danger_score'     => array('type'=>'int2'),
		// {verdict, red_flags, summary, model, recipe_id}, stored as JSON text.
		// text rather than jsonb because it is a $sealed_fields member: on a
		// sealed row the column holds an AEAD blob, which is not JSON. Readers
		// json_decode it after decryption, exactly as before.
		'iem_ai_scan'             => array('type'=>'text'),
		'iem_ai_scan_time'        => array('type'=>'timestamp(6)'),
		// AI triage (specs/implemented/joinery_ai_email_triage.md). One-line gist for the
		// inbox, written ONLY by EmailTriageJob::recordVerdict() (not
		// $ai_writable_fields). Content in miniature, so it is a sealed field
		// like the message body on a protected domain (see $sealed_fields) —
		// labels stay cleartext (operational metadata).
		// The prompt caps the summary at 280 characters, but this column is a
		// $sealed_fields member and must hold the SEALED form: 'v1.aead.' plus a
		// base64 nonce and ciphertext, which is roughly 1.4x the plaintext plus
		// 42 characters. varchar(280) overflowed for any summary past ~170
		// characters, so a sealed row's first summary was a Postgres error.
		'iem_ai_summary'          => array('type'=>'text'),
		// Fortress-only sealed fields (specs/client_custody_mail.md § R2), NULL on
		// every other row. All 'text' for the reason iem_ai_summary gives: the
		// column holds the sealed form, which outgrows any varchar sized for the
		// plaintext.
		//   iem_search_text — what the server's search index would fold (sender,
		//     subject, bodies' readable text, attachment names), capped at
		//     SEARCH_TEXT_MAX_CHARS; 'gz:' + base64(gzip) when that saves a third
		//     or more. Each of the owner's browsers reads it once, into its own
		//     search index (MailboxDeviceSearch).
		//   iem_snippet — the first 240 characters of the readable body: the
		//     list preview.
		//   iem_attachment_manifest — JSON [{id, filename, content_type,
		//     content_id, mime_part, inline, size}]: the attachment names and
		//     types, which the ima_ rows of a Fortress message leave blank.
		'iem_search_text'         => array('type'=>'text', 'is_nullable'=>true),
		'iem_snippet'             => array('type'=>'text', 'is_nullable'=>true),
		'iem_attachment_manifest' => array('type'=>'text', 'is_nullable'=>true),
		// When iem_search_text was last written (UTC), set in the same UPDATE
		// (sealedWriteMarks). A browser's index catches up by it, not by id: a
		// row's search text can come long after the row (a relay message parsed
		// on the device, a raise to Fortress, a draft becoming its Sent row).
		'iem_search_written_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// When a move to the mail key last failed for this row
		// (MailboxFortressLevel): the raise passes it by for a while, so one
		// message that cannot move never holds up the ones behind it.
		// MailboxFortressLevel::KEPT: its owner keeps it as it is.
		'iem_fortress_move_attempt_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// When unsealing this row last failed (MailboxUnsealConvergence): the
		// lowering's passes take the rows behind it for a while, so a row that
		// cannot open never stalls the ones that can. It stays counted. It is set
		// from before a row's files are opened until the row is done, too, to a time
		// long enough ago that the next pass takes it (markLoweringBegun()): on a
		// row that is sealed it says that some of its files may not be, and a raise
		// settles those (settleStoppedLowering()).
		'iem_unseal_attempt_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// The same for sealing a row during a raise (MailboxSealConvergence), and, on a
		// row waiting to be parsed (DeferredIngest) or for its recipient to be sealed
		// (PromotedRowRepair), when that was last tried: it goes last.
		'iem_seal_attempt_time'   => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'iem_size_bytes'          => array('type'=>'int4'),
		// IMAP locator (populated only for reference-backed, IMAP-sourced rows;
		// a non-null iem_iia_inbound_imap_account_id marks the row reference-backed
		// and tells the attachment endpoint to fetch parts on demand from IMAP).
		'iem_iia_inbound_imap_account_id' => array('type'=>'int8'),
		'iem_imap_uid'            => array('type'=>'int8'),
		'iem_imap_uidvalidity'    => array('type'=>'int8'),
		'iem_imap_folder'         => array('type'=>'varchar(255)'),
		// The source's own identity for a message that carries no Message-ID:
		// 'hdr:' + sha256 of its raw header block, which is byte-identical in every
		// folder of the same server. The (Message-ID, recipient) dedup key cannot
		// see such a message, so without this each folder pass and each rescan
		// stored it again (specs/implemented/imap_client_hardening.md F6).
		'iem_source_message_key'  => array('type'=>'varchar(80)'),
		// Set when the source no longer holds this message anywhere a tracked
		// folder can find it (moved to an untracked folder, or deleted there). The
		// row is kept — Joinery is the archive — and the reader says the parts can
		// no longer be fetched instead of failing on click (F15).
		'iem_source_gone_time'    => array('type'=>'timestamp(6)'),
		// Two-way sync flag-state tracking (specs/two_way_imap_sync.md §5, §7.1).
		// local_modified is stamped by MailboxService when flags change locally;
		// synced_state_time is stamped by push. A flag row is dirty iff
		// local_modified > synced_state_time. Custom-label dirtiness lives in the single
		// ilm_ row (present_local vs present_base); see specs/inbound_email_labels.md.
		'iem_local_state_modified' => array('type'=>'timestamp(6)'),
		'iem_synced_state_time'    => array('type'=>'timestamp(6)'),
		// Push back-off (F11): a flag or trash push that keeps failing (its folder
		// was deleted on the source) waits out iem_push_retry_after instead of
		// holding the head of the push queue and starving every newer change.
		'iem_push_attempts'        => array('type'=>'int4', 'default'=>'0', 'is_nullable'=>false),
		'iem_push_retry_after'     => array('type'=>'timestamp(6)'),
		// The archive import run that created this row (specs/mail_archive_import.md
		// §3.3). NULL for everything that arrived normally, and this tag IS the undo
		// mechanism: reversing a run permanently deletes exactly the rows carrying its
		// id. A message that deduped against mail already present is never tagged —
		// the tag is only written on a fresh insert — so undo cannot remove mail the
		// import did not create.
		'iem_mir_mail_import_run_id' => array('type'=>'int8', 'is_nullable'=>true, 'index'=>true),
		'iem_received_time'       => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'iem_create_time'         => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'iem_delete_time'         => array('type'=>'timestamp(6)'),
	);

	/**
	 * "Has mail ever arrived for this address" — the Setup tab's end-to-end check
	 * and the Accounts listing's badge both ask it, and both must filter on
	 * lower(iem_recipient) because stored addresses are genuinely mixed-case.
	 * A plain btree on the raw column cannot serve that, so this is an
	 * expression index.
	 *
	 * Partial on inbound, which is both smaller and semantically right:
	 * iem_recipient is the plain routing address only on an inbound row. On a
	 * composed row (outbound or draft) it is sealed content, and indexing
	 * ciphertext by lower() would be meaningless.
	 */
	public static $index_specifications = array(
		array('columns' => array('LOWER(iem_recipient)'), 'where' => "iem_direction = 'inbound'"),
		// Live rows by mailbox. Every reader page load reads this table by
		// mailbox — the Inbox list (mailbox + not archived), the rail's unread
		// badge (mailbox + not archived + unread) and the per-mailbox totals —
		// and without it each of those is a sequential scan of the whole table
		// (160-190 ms on a 100k-message mailbox, three to four times per load,
		// on one CPU). The columns after the mailbox are exactly the ones those
		// queries filter on, so a count runs index-only and the Inbox list
		// touches the heap for its 0.2% of rows. Partial on live rows because
		// that is every read scope but Trash, which has its own index below.
		array('columns' => array('iem_iea_inbound_email_alias_id', 'iem_is_archived', 'iem_is_read',
			'iem_spam_verdict', 'iem_direction'), 'where' => 'iem_delete_time IS NULL'),
		// Trash by mailbox: the discarded rows are a sliver of the table and
		// the Trash view must not scan the live 99.9% to find them.
		array('columns' => array('iem_iea_inbound_email_alias_id'), 'where' => 'iem_delete_time IS NOT NULL'),
		// Sealed live rows by owner, then (mailbox, domain): the reader asks on every
		// page load whether any of the viewer's sealed mail sits in a mailbox that no
		// longer seals (mailbox_protection_owner_has_unseal_work). The answer turns on
		// the few distinct pairs, which this lets it skip-scan — one probe per pair —
		// where the rows themselves are the whole mailbox (300-900 ms on 99k sealed
		// messages, on one CPU).
		array('columns' => array('iem_sealed_owner_user_id', 'iem_iea_inbound_email_alias_id',
			'iem_ied_inbound_email_domain_id'),
			'where' => '(iem_content_sealed = true OR iem_pending_parse = true) AND iem_delete_time IS NULL'),
		// Rows not yet on the mail key, by mailbox and domain: the Fortress
		// raise backlog (MailboxFortressLevel), asked on every vault heartbeat.
		// Looked up only for the user's Fortress mailboxes, whose rows are on
		// the mail key once raised, so the probe finds nothing in a few index
		// pages where reading the mailbox itself is the whole mailbox.
		array('columns' => array('iem_iea_inbound_email_alias_id', 'iem_ied_inbound_email_domain_id'),
			'where' => "iem_pending_parse = false AND (iem_sealed_key IS NULL OR NOT iem_sealed_key LIKE '"
				. self::MAIL_KEY_LIKE . "%')"),
		// The rows the same raise moved whose raw copy would not go: none as a
		// rule, asked on the same heartbeat.
		array('columns' => array('iem_iea_inbound_email_alias_id', 'iem_ied_inbound_email_domain_id'),
			'where' => "iem_sealed_key LIKE '" . self::MAIL_KEY_LIKE . "%' AND iem_raw_storage_driver IN ('local', 'cloud')"),
		// Rows with an attachment manifest, by owner: only Fortress mail has
		// one, and a lowered row keeps it until it settles (MailboxFortressLevel's
		// settle backlog, asked on every vault heartbeat).
		array('columns' => array('iem_sealed_owner_user_id'),
			'where' => "iem_attachment_manifest IS NOT NULL AND iem_attachment_manifest <> ''"),
		// Live rows waiting to be parsed, by owner (DeferredIngest, asked on
		// every vault heartbeat): a handful at most, where the owner's sealed
		// rows are their whole mailbox.
		array('columns' => array('iem_sealed_owner_user_id'),
			'where' => 'iem_pending_parse = true AND iem_delete_time IS NULL'),
		// Promoted rows still owing their recipient seal, by owner: asked on
		// every vault heartbeat, and normally empty, where the owner's sealed
		// rows are their whole mailbox.
		array('columns' => array('iem_sealed_owner_user_id'),
			'where' => self::PROMOTED_RESEAL_OWED_SQL),
		// Rows with something to teach (SpamLearning): a handful in a whole
		// mailbox, looked up by owner on every vault heartbeat.
		array('columns' => array('iem_sealed_owner_user_id'),
			'where' => 'iem_train_verdict IS NOT NULL'),
		// The sender record's relationship lookups by mailbox and sender.
		array('columns' => array('iem_iea_inbound_email_alias_id', 'iem_sender_fingerprint'),
			'where' => 'iem_sender_fingerprint IS NOT NULL'),
		// Rows the sender-record backfill has not reached; empty once it is done.
		array('columns' => array('iem_sealed_owner_user_id'),
			'where' => 'iem_sender_recorded = false'),
		// The no-Message-ID dedup lookup (F6) — per feed, only rows that have a key.
		array('columns' => array('iem_iia_inbound_imap_account_id', 'iem_source_message_key'),
			'where' => 'iem_source_message_key IS NOT NULL'),
	);

	// ---------------------------------------------------------- encryption at rest

	/**
	 * Fields sealed only on a COMPOSED row (an outbound Sent copy or a saved draft):
	 * iem_recipient/iem_bcc carry real content there, but on an inbound row
	 * iem_recipient is the routing alias address (never sealed) and iem_bcc is absent;
	 * iem_draft_state exists only on a draft. The direction guard in decryptSealedField*()
	 * uses this so a broad read never tries to open an unsealed inbound recipient.
	 */
	public static function isComposeOnlyField(string $field): bool {
		return $field === 'iem_recipient' || $field === 'iem_bcc' || $field === 'iem_draft_state';
	}

	/** True for a row direction whose recipient/bcc/draft columns are sealed content. */
	public static function isComposedDirection(?string $direction): bool {
		return $direction === 'outbound' || $direction === 'draft';
	}

	/**
	 * Human names for the things that can verify a message, keyed by
	 * iem_auth_source. A source absent from this map is a source nothing here
	 * checked — see authIsVerified().
	 */
	private static $AUTH_SOURCE_NAMES = array(
		'milter'   => 'this mail server',
		'relay'    => 'your mail relay',
		'mailgun'  => 'Mailgun',
		'sendgrid' => 'SendGrid',
		'ses'      => 'Amazon SES',
	);

	/** The services that take mail in and report no DMARC verdict of their own. */
	private static $AUTH_SOURCES_WITHOUT_DMARC = array('mailgun', 'sendgrid');

	/**
	 * Whether a stored verdict came from something trusted, i.e. whether the
	 * SPF/DKIM/DMARC columns mean anything on this row.
	 *
	 * Derived from the source map, never from a hand-kept list at each call site:
	 * every consumer that hardcoded its own pair of source names silently called
	 * relay- and SES-verified mail "unverified" for as long as that list lagged
	 * the router.
	 */
	public static function authIsVerified(?string $source): bool {
		return isset(self::$AUTH_SOURCE_NAMES[strtolower(trim((string)$source))]);
	}

	/**
	 * Does the AUTHENTICATION rule alone file this message as spam?
	 *
	 * The single definition of that rule. InboundEmailRouter::classifySpam() calls
	 * it to decide a verdict at ingest; the reader calls it against a stored row to
	 * explain WHY a message is sitting in Spam, so the two can never drift into
	 * saying different things about the same message.
	 *
	 *   - DMARC fail → spam, unless the domain publishes p=none. DMARC is
	 *     alignment-based and already subsumes SPF/DKIM, so it is the one signal
	 *     worth acting on directly. A p=none domain has asked for no action on
	 *     failures, so its failure is not a verdict here; it reaches the scoring
	 *     corpus as the dmarc_monitored_fail meta token instead (SpamMeta).
	 *     A fail with the policy unknown is still spam.
	 *   - DMARC absent (none/unverified/empty) AND both SPF and DKIM fail → spam.
	 *     The fallback for providers that supply SPF/DKIM but no DMARC. BOTH must
	 *     fail: raw SPF/DKIM lack DMARC's alignment check, and a single failure
	 *     has too many legitimate causes (forwarding breaks SPF; some legitimate
	 *     mail breaks DKIM).
	 *
	 * Deliberately knows nothing about content scores, contacts or filters — it is
	 * one input to a disposition, never the disposition.
	 *
	 * @param array{dkim?:string,spf?:string,dmarc?:string,dmarc_policy?:?string} $auth
	 */
	public static function authRuleSaysSpam(array $auth): bool {
		$dmarc = strtolower(trim((string)($auth['dmarc'] ?? '')));
		if ($dmarc === 'fail') {
			return self::senderDomainDisowns($auth);
		}
		if ($dmarc === '' || $dmarc === 'none' || $dmarc === 'unverified') {
			$spf  = strtolower(trim((string)($auth['spf'] ?? '')));
			$dkim = strtolower(trim((string)($auth['dkim'] ?? '')));
			return ($spf === 'fail' && $dkim === 'fail');
		}
		return false;
	}

	/**
	 * Has the domain in the From address disowned this message?
	 *
	 * True when DMARC failed and the domain publishes an enforcing policy
	 * (quarantine or reject), or a policy we could not read. The domain's owner has
	 * said that mail failing its checks is not theirs, so no choice on this side —
	 * an "Always allow" rule, any never_spam filter — can lift it out of Spam: an
	 * allow keyed on the From address would let anyone forging that address through.
	 * A fail under p=none is not a disowning (the owner asked for no action), and
	 * neither is the no-DMARC fallback in authRuleSaysSpam(); the user may allow those.
	 *
	 * @param array{dmarc?:string,dmarc_policy?:?string} $auth
	 */
	public static function senderDomainDisowns(array $auth): bool {
		return strtolower(trim((string)($auth['dmarc'] ?? ''))) === 'fail'
			&& strtolower(trim((string)($auth['dmarc_policy'] ?? ''))) !== 'none';
	}

	/** senderDomainDisowns() asked of a stored row's own columns. */
	public static function rowSenderDomainDisowns(array $row): bool {
		return self::senderDomainDisowns(array(
			'dmarc'        => (string)($row['iem_dmarc_result'] ?? ''),
			'dmarc_policy' => (string)($row['iem_dmarc_policy'] ?? ''),
		));
	}

	/**
	 * Why a message is (or is not) in Spam, in plain words — the deciding step of
	 * the verdict order (iem_spam_reason, spam_learning_in_core.md). The
	 * message timeline and the Spam view say the same thing, so both ask here.
	 * Null when the row records no reason (filing was off, or it was decided
	 * before reasons were recorded).
	 *
	 * @param string|null $meta_json iem_spam_meta, for whether the filter was voting
	 */
	public static function spamReasonText(?string $reason, ?string $verdict, $score = null, ?string $meta_json = null): ?string {
		$reason = (string)$reason;
		$spam = ($verdict === self::SPAM_VERDICT_SPAM);
		$texts = array(
			'auth'           => 'Spam: the sender\'s domain failed authentication',
			'reply'          => 'Not spam: a reply to mail you sent',
			'contact'        => 'Not spam: the sender is one of your contacts',
			'correspondent'  => 'Not spam: you have written to this sender',
			'rescued'        => 'Not spam: you marked this sender\'s mail as not spam before',
			'sender_history' => 'Spam: you marked this sender as spam at least twice',
		);
		if (isset($texts[$reason])) {
			return $texts[$reason];
		}
		switch ($reason) {
			case 'bayes':
				return $spam ? 'Spam: learned from your corrections' : 'Not spam: learned from your corrections';
			case 'rule':
				return $spam ? 'Spam: one of your mail rules' : 'Not spam: one of your mail rules';
			case 'scanner':
			case 'none':
				$text = ($reason === 'none') ? 'Not spam: nothing flagged it'
					: (($score !== null && $score !== '' && (float)$score >= InboundEmailRouter::SCANNER_FLOOR)
						? 'Spam: the scanner\'s score was very high' : 'Spam: the scanner flagged it');
				if ($reason === 'scanner' && $score !== null && $score !== '' && (float)$score >= InboundEmailRouter::SCANNER_FLOOR) {
					return $text;
				}
				$bayes = SpamMeta::decode($meta_json)['bayes'];
				if ($bayes === 'untrained') {
					$text .= ' (the filter was still learning and not voting yet)';
				} elseif ($bayes === 'undecided') {
					$text .= ' (the filter was undecided)';
				}
				return $text;
		}
		return null;
	}

	/**
	 * How a row arrived, in the words authReadout() takes as $origin.
	 * Direct first: its verification is the transport's own.
	 */
	public static function authOrigin($transport, $import_run_id, $imap_account_id): ?string {
		if ((string)$transport === 'joinery_direct') return 'direct';
		if (intval($import_run_id) > 0) return 'import';
		if (intval($imap_account_id) > 0) return 'imap';
		return null;
	}

	/**
	 * A plain-language readout of a message's authentication state, for every
	 * surface that shows one (the reader, the admin message view).
	 *
	 * Leads with what it means to a person — did this really come from who it
	 * says? — and keeps SPF/DKIM/DMARC as supporting detail rather than the
	 * headline. Where nothing checked the message it says WHY, because the
	 * commonest reason by far is benign: imported and IMAP-collected mail was
	 * never received by a mail server of ours, so there was nothing to verify.
	 *
	 * This is a READOUT, not a disposition. What a verdict does to a message is
	 * InboundEmailRouter::classifySpam()'s call and nothing here should be read
	 * as duplicating it — the states below are deliberately coarser (a reader
	 * needs "can I trust this sender", not the filing rule).
	 *
	 * @param string|null $source  iem_auth_source
	 * @param string|null $spf     iem_spf_result
	 * @param string|null $dkim    iem_dkim_result
	 * @param string|null $dmarc   iem_dmarc_result
	 * @param string|null $origin  'direct' | 'import' | 'imap' | null — how the
	 *                             row arrived (authOrigin()). A Joinery Direct
	 *                             message is verified by its transport, not by
	 *                             SPF/DKIM/DMARC; the others explain an
	 *                             unchecked message.
	 * @return array{state:string,headline:string,detail:string,checked_by:?string}
	 *         state is 'verified' | 'failed' | 'partial' | 'unchecked'.
	 */
	public static function authReadout(?string $source, ?string $spf, ?string $dkim,
			?string $dmarc, ?string $origin = null): array {
		$norm = function ($v) { return strtolower(trim((string)$v)); };

		// Joinery Direct accepts nothing without a valid instance signature
		// checked against the key the sender's domain publishes in DNS
		// (docs/joinery_direct.md § Receiving: the framework and the wire discipline), so every stored Direct row was
		// verified on arrival. SPF/DKIM/DMARC are SMTP checks and never ran.
		if ($origin === 'direct') {
			return array('state' => 'verified', 'headline' => 'Sender verified',
				'detail' => 'signed by the sending server and checked against its domain\'s published key',
				'checked_by' => null);
		}

		if (!self::authIsVerified($source)) {
			if ($origin === 'import') {
				$detail = 'imported from a mail archive, so it never arrived here to be checked';
			} elseif ($origin === 'imap') {
				$detail = 'collected from another mailbox, which did its own checks';
			} else {
				$detail = 'this message did not arrive through your mail server';
			}
			return array('state' => 'unchecked', 'headline' => 'Sender not checked',
				'detail' => $detail, 'checked_by' => null);
		}

		$spf = $norm($spf); $dkim = $norm($dkim); $dmarc = $norm($dmarc);
		$checked_by = self::$AUTH_SOURCE_NAMES[$norm($source)];

		// DMARC is alignment-based and subsumes the other two, so where it has an
		// opinion it is the whole answer. SPF and DKIM passing say only that SOME
		// domain sent it, which need not be the one shown, so they stand in for
		// DMARC only where the service that took the mail in reports none.
		if ($dmarc === 'pass') {
			$state = 'verified';
		} elseif ($dmarc === 'fail') {
			$state = 'failed';
		} elseif ($spf === 'pass' && $dkim === 'pass' && in_array($norm($source), self::$AUTH_SOURCES_WITHOUT_DMARC, true)) {
			$state = 'verified';
		} elseif ($spf === 'fail' && $dkim === 'fail') {
			$state = 'failed';
		} else {
			$state = 'partial';
		}

		$headlines = array(
			'verified' => 'Sender verified',
			'failed'   => 'Sender could NOT be verified',
			'partial'  => 'Sender partly verified',
		);
		$detail = 'SPF ' . ($spf ?: 'none') . ' · DKIM ' . ($dkim ?: 'none')
			. ' · DMARC ' . ($dmarc ?: 'none');

		return array('state' => $state, 'headline' => $headlines[$state],
			'detail' => $detail, 'checked_by' => $checked_by);
	}

	/**
	 * The AD (additional data) row-binding string for a sealed content field —
	 * the single source of this convention (docs/sealed_vault.md § AD). Every
	 * sealer (InboundEmailRouter::storeMessage, MailboxSender::storeOutboundRow,
	 * the rotation re-seal callback) and every opener (decryptSealedField(),
	 * decryptSealedFieldStatic()) must build the identical string, or the AEAD
	 * open fails (by design — the splice defense).
	 */
	public static function sealAd(int $message_id, string $field): string {
		return 'mail:' . $message_id . ':' . $field;
	}

	/**
	 * Which vault a row seals to (specs/client_custody_mail.md § R1): `mail`, the
	 * owner's client-custody vault, when the row's mailbox is at Fortress; the
	 * server-custody `user` vault otherwise. The mailbox answers — its own level
	 * when it has one, else its domain's — and a row with no mailbox (catch-all,
	 * domain-owned) follows its domain.
	 *
	 * sealColumns() writes the browser format for a client-custody vault, so the
	 * ingest, Sent-copy and raise paths seal a Fortress row with the code that
	 * seals a Private one; this decides only which vault row they are handed
	 * (InboundEmailRouter::resolveSealTarget).
	 */
	protected static function sealScopeForWrite(array $row): string {
		$alias_id  = intval($row['iem_iea_inbound_email_alias_id'] ?? 0);
		$domain_id = intval($row['iem_ied_inbound_email_domain_id'] ?? 0);
		return self::sealScopeFor($alias_id ?: null, $domain_id ?: null);
	}

	/** Per-request memo of sealScopeFor(), keyed by mailbox and domain. */
	private static $seal_scope_memo = array();

	/**
	 * sealScopeForWrite() by ids, for a caller that has no row yet (ingest
	 * resolves the vault before it inserts). Memoized for the request, because a
	 * raise or a custody walk asks once per row; every save of a domain, mailbox
	 * or grant forgets the memo (NotifiesRelayMapOnChange), so a level changed in
	 * this request is read fresh.
	 */
	public static function sealScopeFor(?int $alias_id, ?int $domain_id): string {
		$memo_key = intval($alias_id) . ':' . intval($domain_id);
		if (isset(self::$seal_scope_memo[$memo_key])) {
			return self::$seal_scope_memo[$memo_key];
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
		$level = InboundEmailDomain::LEVEL_STANDARD;
		$alias = $alias_id ? new InboundEmailAlias($alias_id, TRUE) : null;
		if ($alias && $alias->key) {
			$level = $alias->security_level();
		} elseif ($domain_id) {
			$domain = new InboundEmailDomain($domain_id, TRUE);
			if ($domain->key) {
				$level = $domain->security_level();
			}
		}
		return self::$seal_scope_memo[$memo_key] =
			($level === InboundEmailDomain::LEVEL_FORTRESS) ? self::SEAL_SCOPE_FORTRESS : UserEncryptionVault::SCOPE_USER;
	}

	/**
	 * The lowering walk over mail (SystemBase::browserCustodyPage()), in SQL:
	 * the caller's rows on the mail key whose mailbox is no longer Fortress
	 * (InboundEmailAlias::effectiveLevelSql(), the hook's own rule), reading only
	 * the columns the walk needs. The generic walk reads every row the scope
	 * holds, bodies and all, to ask the hook; a large Fortress mailbox beside a
	 * small lowered one would make that the cost of every page. A relay-sealed
	 * row still waiting to be parsed is left for the parse first: its body is
	 * under the key the lowering would re-wrap (B45).
	 */
	/**
	 * May an unseal pass act on this message? Only where the app lowered the
	 * row that gives it its level: its mailbox when the mailbox has a level of
	 * its own, else its domain (FortressAnchor::mayDrain(); spec D3). A message
	 * moved by hand into a pair that was never lowered is reported, and once
	 * the anchor refuses, left sealed. $row carries iem_iea_inbound_email_alias_id,
	 * iem_ied_inbound_email_domain_id and the mailbox's iea_security_level.
	 */
	public static function drainAllowed(array $row, int $owner_user_id): bool {
		$alias_id = intval($row['iem_iea_inbound_email_alias_id'] ?? 0);
		$domain_id = intval($row['iem_ied_inbound_email_domain_id'] ?? 0);
		// "Below sealing" came from the rows' level columns: both rows must be
		// what the server sealed, as well as marked (reviewer2 R6).
		$checked = ($alias_id <= 0 || FortressAnchorRows::verifyStored('mailbox', $alias_id) === FortressAnchor::OK)
			&& FortressAnchorRows::verifyStored('domain', $domain_id) === FortressAnchor::OK;
		if (!$checked && FortressAnchor::ENFORCE) {
			return false;
		}
		if ($alias_id > 0 && trim((string)($row['iea_security_level'] ?? '')) !== '') {
			return FortressAnchor::mayDrain('mailbox', $alias_id, $owner_user_id);
		}
		return FortressAnchor::mayDrain('domain', $domain_id, $owner_user_id);
	}

	/**
	 * End the drain of every marked mailbox and domain with no sealed mail
	 * left (reviewer2 R6): a pair's mark lasts only while its pair drains,
	 * whichever pass emptied it. A sealed message in Trash is mail left: it is
	 * opened once it is restored, and the pass may do that only under the mark.
	 * So a purge ends a drain too. Nothing the owner is shown reads the mark:
	 * what a lowering still owes counts live mail (MailboxUnsealConvergence).
	 * Never inside a batch's transaction (D3).
	 */
	public static function endFinishedDrains(): void {
		$db = DbConnector::get_instance()->get_db_link();
		if ($db->inTransaction()) {
			return;
		}
		try {
			$store = FortressAnchor::store();
			$left_in_mailbox = $db->prepare('SELECT 1 FROM iem_inbound_email_messages
				WHERE iem_iea_inbound_email_alias_id = ? AND (iem_content_sealed = true OR iem_pending_parse = true) LIMIT 1');
			foreach ($store->drainsOf('mailbox') as $id) {
				$left_in_mailbox->execute(array($id));
				if (!$left_in_mailbox->fetchColumn()) {
					FortressAnchor::drained('mailbox', $id);
				}
			}
			// A domain's level reaches its messages with no mailbox and those
			// whose mailbox has no level of its own.
			$left_in_domain = $db->prepare('SELECT 1 FROM iem_inbound_email_messages m
				LEFT JOIN iea_inbound_email_aliases a ON a.iea_inbound_email_alias_id = m.iem_iea_inbound_email_alias_id
				WHERE m.iem_ied_inbound_email_domain_id = ? AND (m.iem_content_sealed = true OR m.iem_pending_parse = true)
				  AND COALESCE(TRIM(a.iea_security_level), \'\') = \'\' LIMIT 1');
			foreach ($store->drainsOf('domain') as $id) {
				$left_in_domain->execute(array($id));
				if (!$left_in_domain->fetchColumn()) {
					FortressAnchor::drained('domain', $id);
				}
			}
		} catch (\Throwable $e) {
			error_log('[fortress-anchor] could not end finished drains: ' . $e->getMessage());
		}
	}

	public static function browserCustodyPage(int $user_id, string $scope, int $after_id, int $limit): array {
		if ($scope !== self::SEAL_SCOPE_FORTRESS) {
			return parent::browserCustodyPage($user_id, $scope, $after_id, $limit);
		}
		$limit = max(1, min(self::CUSTODY_SCAN_MAX, $limit));
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT m.iem_inbound_email_message_id, m.iem_sealed_key,
				m.iem_iea_inbound_email_alias_id, m.iem_ied_inbound_email_domain_id, a.iea_security_level
			FROM iem_inbound_email_messages m
			LEFT JOIN iea_inbound_email_aliases a ON a.iea_inbound_email_alias_id = m.iem_iea_inbound_email_alias_id
			JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = m.iem_ied_inbound_email_domain_id
			WHERE m.iem_sealed_owner_user_id = ? AND ' . self::mailKeySql('m.iem_sealed_key') . '
			  AND ' . InboundEmailAlias::effectiveLevelSql('a', 'd') . ' <> \'' . InboundEmailDomain::LEVEL_FORTRESS . '\'
			  AND m.iem_pending_parse = false
			  AND m.iem_inbound_email_message_id > ?
			ORDER BY m.iem_inbound_email_message_id LIMIT ' . $limit);
		$stmt->execute(array($user_id, $after_id));
		$rows = array();
		$last = $after_id;
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$last = intval($r['iem_inbound_email_message_id']);
			if (!self::drainAllowed($r, $user_id)) {
				continue;
			}
			$rows[] = array('id' => $last, 'sealed_dek' => (string)$r['iem_sealed_key'],
				'target_scope' => static::resolveSealScope($r));
		}
		return array('rows' => $rows, 'last_id' => $last, 'done' => count($rows) < $limit);
	}

	/** How many of the caller's messages the lowering walk would list (browserCustodyPage()). */
	public static function browserCustodyBacklog(int $user_id, string $scope): ?int {
		if ($scope !== self::SEAL_SCOPE_FORTRESS) {
			return parent::browserCustodyBacklog($user_id, $scope);
		}
		return MailboxFortressLevel::loweringBacklogCount($user_id);
	}

	/** Forget sealScopeFor()'s memo — any level, mailbox or grant may have changed. */
	public static function forgetSealScopes(): void {
		self::$seal_scope_memo = array();
	}

	/** The client-custody vault scope Fortress mail seals to (plugin.json vaultScopes). */
	const SEAL_SCOPE_FORTRESS = 'mail';

	/** How a message key sealed to the mail key begins when written (v2). */
	const MAIL_KEY_PREFIX = VaultCrypto::EDGE_SEAL_PREFIX . self::SEAL_SCOPE_FORTRESS . '.';

	/** LIKE prefix for a key sealed to the mail key in either seal version ('mail' holds no wildcard). */
	/**
	 * A promoted outbound row still owing its recipient seal (PromotedRowRepair):
	 * marked for a reseal, or its recipient still in plain text. One string for
	 * the query and the partial index that serves it, so the planner can match
	 * them. Normally no row matches.
	 */
	const PROMOTED_RESEAL_OWED_SQL = "iem_direction = 'outbound' AND iem_content_sealed = true AND iem_delete_time IS NULL"
		. " AND (iem_reseal_pending = true OR (iem_recipient IS NOT NULL AND iem_recipient <> ''"
		. " AND iem_recipient NOT LIKE 'v1.aead.%' AND iem_recipient NOT LIKE 'v1.edge.%'))";

	const MAIL_KEY_LIKE = VaultCrypto::EDGE_SEAL_LIKE_PREFIX . self::SEAL_SCOPE_FORTRESS . '.';

	/** Is $key sealed to the mail key (a Fortress message), in either seal version? */
	public static function isMailKey(?string $key): bool {
		return $key !== null && VaultCrypto::parseEdgeScope($key) === self::SEAL_SCOPE_FORTRESS;
	}

	/**
	 * The generation a relay-sealed row records when no vault holding its
	 * mailbox has the key it was sealed to (RelaySpoolConsumer::ingestClient).
	 * No real generation is 0, so the row is on no rotation's walk and no
	 * device is handed it to parse; the reader says what it is.
	 */
	const RELAY_UNOPENABLE_GENERATION = 0;

	/**
	 * Give a just-inserted pending row the key a relay sealed its body under
	 * (specs/client_custody_mail.md § R9). The relay made the DEK, sealed the
	 * raw message under it and sealed it to the owner's browser-held mail key;
	 * the server never holds it. The row records that key, the generation it
	 * belongs to and its owner, and is marked sealed, so every field the
	 * browser later posts lands under the key that opens the body.
	 *
	 * Only a pending row whose content is still empty takes one: anything
	 * already sealed under another key would stay under a key nothing records.
	 */
	public static function adoptRelayClientKey(int $id, string $sealed_dek, UserEncryptionVault $vault, int $generation): void {
		if (VaultCrypto::parseEdgeScope($sealed_dek) !== self::SEAL_SCOPE_FORTRESS) {
			throw new RuntimeException('InboundEmailMessage: a relay client key must be sealed to the mail vault.');
		}
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT * FROM ' . static::$tablename . ' WHERE ' . static::$pkey_column . ' = ?');
		$stmt->execute(array($id));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$row || !in_array($row['iem_pending_parse'], array(true, 't', 1, '1'), true)) {
			throw new RuntimeException('InboundEmailMessage: only a pending row takes a relay client key.');
		}
		foreach (static::$sealed_fields as $col) {
			if ((string)($row[$col] ?? '') !== '' && $col !== 'iem_recipient') {
				throw new RuntimeException('InboundEmailMessage: row ' . $id . ' already holds ' . $col . '.');
			}
		}
		$wrap = static::sealKeyAssignments($sealed_dek, $vault, $generation);
		$sets = array_merge($wrap['sets'], array('iem_content_sealed = true'));
		$params = array_merge($wrap['params'], array($id));
		$db->prepare('UPDATE ' . static::$tablename . ' SET ' . implode(', ', $sets)
			. ' WHERE ' . static::$pkey_column . ' = ?')->execute($params);
	}

	/**
	 * Store what the owner's browser parsed out of a relay-sealed row, under the
	 * key the row already has (MailboxFortressParse). The fields are `v1.edge.`
	 * values sealed under that key, or ''.
	 *
	 * Unlike acceptBrowserSealed() this does not ask which vault the row's
	 * mailbox seals to now. The key is what the relay sealed the body under,
	 * and a mailbox moved off Fortress since still needs its waiting mail
	 * opened before the lowering walk can move it (specs/client_custody_mail.md
	 * B45). The caller holds the row locked and has checked its owner and key.
	 */
	public static function acceptRelayParse(int $id, array $fields): void {
		$sets = array();
		$params = array();
		$written = array();
		foreach ($fields as $col => $value) {
			if (!in_array($col, static::$sealed_fields, true) || self::isComposeOnlyField($col)) {
				throw new RuntimeException('InboundEmailMessage: a parsed message does not carry ' . $col . '.');
			}
			if ($value !== '' && (!is_string($value) || !VaultCrypto::isEdgeField($value))) {
				throw new RuntimeException('InboundEmailMessage: ' . $col . ' is not v1.edge. ciphertext.');
			}
			$sets[] = $col . ' = ?';
			$params[] = $value;
			if ($value !== '') {
				$written[] = $col;
			}
		}
		if (!$sets) {
			return;
		}
		$sets = array_merge($sets, $written ? static::sealedWriteMarks($written) : array());
		$params[] = $id;
		DbConnector::get_instance()->get_db_link()->prepare('UPDATE ' . static::$tablename . ' SET ' . implode(', ', $sets)
			. ' WHERE ' . static::$pkey_column . ' = ?')->execute($params);
	}

	/** The columns only a Fortress row carries (see $sealed_fields). */
	const FORTRESS_DERIVED = array('iem_search_text', 'iem_snippet', 'iem_attachment_manifest');

	/** SQL: $col holds a key sealed to the mail key (a Fortress message). */
	public static function mailKeySql(string $col = 'iem_sealed_key'): string {
		return $col . " LIKE '" . self::MAIL_KEY_LIKE . "%'";
	}

	/**
	 * $owner_id's vault for $scope (a sealScopeFor() answer), or null when they
	 * hold none. The one place a mail path turns "whose key, which scope" into a
	 * vault row, so no caller loads the server-custody vault for a Fortress
	 * mailbox by habit.
	 */
	public static function loadSealVault(int $owner_id, string $scope): ?UserEncryptionVault {
		if ($owner_id <= 0) {
			return null;
		}
		if ($scope === UserEncryptionVault::SCOPE_USER) {
			return UserEncryptionVault::loadForUser($owner_id);
		}
		return VaultClientCustody::loadVault($owner_id, $scope);
	}

	/** Stamp iem_search_written_time whenever iem_search_text is written (SystemBase::sealedWriteMarks). */
	protected static function sealedWriteMarks(array $columns): array {
		return in_array('iem_search_text', $columns, true)
			? array("iem_search_written_time = (clock_timestamp() AT TIME ZONE 'UTC')")
			: array();
	}

	/** True when $vault is a client-custody vault: what it seals, only the owner's devices open. */
	public static function isBrowserVault($vault): bool {
		return static::vaultIsClientCustody($vault);
	}

	/** Search text longer than this is cut before sealing (specs/client_custody_mail.md § R2). */
	const SEARCH_TEXT_MAX_CHARS = 32768;
	/** The list preview a Fortress row carries in iem_snippet. */
	const SNIPPET_MAX_CHARS = 240;
	/** The content type a Fortress attachment's File is stored as: the real one is in the manifest. */
	const FORTRESS_FILE_TYPE = 'application/octet-stream';

	/**
	 * What a Fortress row's search matches against: the recipe MailboxIndex
	 * folds for a server-searched row (sender, subject, attachment names, plain
	 * body, the HTML body's readable text), whitespace folded and cut at
	 * SEARCH_TEXT_MAX_CHARS. The short fields lead, so the cap only ever trims
	 * body text. Stored as 'gz:' + base64(gzip) when that is a third or more
	 * shorter; the browser inflates it with DecompressionStream.
	 *
	 * @param array{sender?:string, subject?:string, body_plain?:string,
	 *              readable_html?:string, filenames?:string[]} $parts
	 */
	public static function searchTextFor(array $parts): string {
		$text = implode(' ', array(
			(string)($parts['sender'] ?? ''), (string)($parts['subject'] ?? ''),
			implode(' ', array_map('strval', $parts['filenames'] ?? array())),
			(string)($parts['body_plain'] ?? ''), (string)($parts['readable_html'] ?? ''),
		));
		$text = trim((string)preg_replace('/\s+/u', ' ', $text));
		if (mb_strlen($text, 'UTF-8') > self::SEARCH_TEXT_MAX_CHARS) {
			$text = mb_substr($text, 0, self::SEARCH_TEXT_MAX_CHARS, 'UTF-8');
		}
		$gz = 'gz:' . base64_encode((string)gzencode($text, 9));
		return (strlen($gz) * 3 <= strlen($text) * 2) ? $gz : $text;
	}

	/**
	 * The list preview for a Fortress row: the plain body cleaned the way the
	 * list cleans it (MailboxHtmlSanitizer::previewText), else the HTML body's
	 * readable text, on one line, cut at SNIPPET_MAX_CHARS.
	 */
	public static function snippetFor(string $body_plain, string $readable_html): string {
		$text = MailboxHtmlSanitizer::previewText(mb_substr($body_plain, 0, 4000, 'UTF-8'));
		if ($text === '') {
			$text = $readable_html;
		}
		$text = trim((string)preg_replace('/\s+/u', ' ', $text));
		return mb_substr($text, 0, self::SNIPPET_MAX_CHARS, 'UTF-8');
	}

	/**
	 * Seal a Fortress row's derived fields — search text, snippet, attachment
	 * manifest — under the DEK its content was just sealed with. They are what
	 * the server derives from plaintext for every other row, and on this one it
	 * keeps none of it (specs/client_custody_mail.md § R2). Called by whoever
	 * sealed the row, after its attachments exist, since the manifest names them.
	 *
	 * @param array $content  sender, subject, body_plain, body_html
	 * @param array $manifest [{id, filename, content_type, content_id, mime_part, inline, size}]
	 */
	public static function sealFortressDerived(int $message_id, UserEncryptionVault $vault, string $dek,
			array $content, array $manifest): void {
		$html = (string)($content['body_html'] ?? '');
		$readable = trim($html) === '' ? '' : MailboxHtmlSanitizer::toReadableText($html);
		$plain = (string)($content['body_plain'] ?? '');
		$filenames = array();
		foreach ($manifest as $entry) {
			if ((string)($entry['filename'] ?? '') !== '') {
				$filenames[] = (string)$entry['filename'];
			}
		}
		static::sealColumns($message_id, $vault, array(
			'iem_search_text' => self::searchTextFor(array(
				'sender' => (string)($content['sender'] ?? ''), 'subject' => (string)($content['subject'] ?? ''),
				'body_plain' => $plain, 'readable_html' => $readable, 'filenames' => $filenames)),
			'iem_snippet' => self::snippetFor($plain, $readable),
			'iem_attachment_manifest' => json_encode(array_values($manifest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
		), $dek);
	}

	/** One manifest entry for iem_attachment_manifest, from an ima_ row's values. */
	public static function manifestEntry(int $attachment_id, ?string $filename, string $content_type,
			?string $content_id, string $mime_part, bool $inline, int $size): array {
		return array(
			'id' => $attachment_id, 'filename' => (string)$filename, 'content_type' => $content_type,
			'content_id' => (string)$content_id, 'mime_part' => $mime_part, 'inline' => $inline, 'size' => $size,
		);
	}

	/**
	 * Seal one attachment's bytes under the message DEK, bound to its MIME part
	 * (attachmentAd()): the browser's `v1.edge.` field format for a Fortress row,
	 * which the owner's browser opens with the DEK it already holds for the row,
	 * the server's format otherwise.
	 */
	public static function sealAttachmentBytes(string $bytes, string $dek, int $message_id, string $mime_part,
			bool $for_browser): string {
		$crypto = new VaultCrypto();
		$ad = self::attachmentAd($message_id, $mime_part);
		return $for_browser ? $crypto->sealFieldForBrowser($bytes, $dek, $ad) : $crypto->sealField($bytes, $dek, $ad);
	}

	/**
	 * The name a Fortress attachment's File is stored under: the message and
	 * part it belongs to, nothing of the file itself. The File's name reaches
	 * the blob store's object name, so the real one lives in the sealed
	 * manifest only.
	 */
	public static function fortressAttachmentName(int $message_id, string $mime_part): string {
		return 'mail-' . $message_id . '-part-' . preg_replace('/[^0-9A-Za-z]+/', '-', $mime_part) . '.bin';
	}

	/**
	 * Store one browser-sealed Fortress part as a private File owned by
	 * $owner_id, under its neutral name. $u carries the part's 'bytes' (the
	 * browser's ciphertext) and 'mime_part'. The one writer behind the relay
	 * parse and the Fortress draft.
	 */
	public static function storeFortressPartFile(int $message_id, int $owner_id, array $u): File {
		require_once(PathHelper::getIncludePath('data/files_class.php'));
		$file = File::createFromBytes($u['bytes'], self::fortressAttachmentName($message_id, $u['mime_part']),
			self::FORTRESS_FILE_TYPE, $owner_id, array(
				'fil_private' => true,
				'fil_source'  => AttachmentByteCustody::FILE_SOURCE,
			));
		// Magic-byte detection on save() saw ciphertext: keep the stored type.
		$file->set('fil_type', self::FORTRESS_FILE_TYPE);
		$file->save();
		return $file;
	}

	/**
	 * Throw MailboxBrowserSealedException for a Fortress row — the refusal a
	 * server-custody tool gives instead of trying to open it.
	 *
	 * @param array|self $row
	 */
	public static function refuseBrowserSealed($row, string $what): void {
		if (self::isBrowserSealed($row)) {
			$id = is_array($row) ? intval($row['iem_inbound_email_message_id'] ?? 0) : intval($row->key);
			throw new MailboxBrowserSealedException('Message ' . $id . ' is end-to-end encrypted: only its '
				. 'owner\'s devices can open it, so ' . $what . ' cannot run on it here.');
		}
	}

	/**
	 * True when this row's content is sealed to a browser-held key: its DEK is
	 * sealed to the client-custody `mail` vault, which nothing on the server can
	 * open. A key in the browser's format sealed to the server's `user` vault
	 * (a mailbox moved back off end-to-end, R8) is not: the window opens it. The one
	 * predicate every server-side reader of message content checks before it
	 * touches a row (specs/client_custody_mail.md § R7) — such a row is left
	 * out, never opened and never an error.
	 *
	 * @param array|self $row a raw row (keyed by column) or a loaded message
	 */
	public static function isBrowserSealed($row): bool {
		$key = is_array($row) ? ($row['iem_sealed_key'] ?? '') : (is_object($row) ? $row->get('iem_sealed_key') : '');
		return VaultCrypto::clientCustodyScope((string)$key) !== null;
	}

	/**
	 * A browser-sealed row's columns as the owner's browser opens them
	 * (JoinerySealed.open): {key, sealed_scope, sealed_dek, sealed_ad_prefix}
	 * plus each named column as stored, ciphertext untouched — the shape
	 * SystemBase::export_for_api_sealed_for_browser() gives, for the raw-row
	 * readers (the thread list, a thread, the search entries). Nothing here is
	 * opened; the server holds no key that could.
	 *
	 * @param array    $row     a raw row carrying iem_inbound_email_message_id and iem_sealed_key
	 * @param string[] $columns the sealed columns to carry
	 */
	public static function sealedForBrowser(array $row, array $columns): array {
		$sealed_key = (string)($row['iem_sealed_key'] ?? '');
		$out = array(
			'key'              => intval($row['iem_inbound_email_message_id'] ?? 0),
			'sealed_scope'     => (string)VaultCrypto::parseEdgeScope($sealed_key),
			'sealed_dek'       => $sealed_key,
			'sealed_ad_prefix' => static::sealedAdPrefix(),
		);
		foreach ($columns as $col) {
			if (!in_array($col, static::$sealed_fields, true)) {
				continue;
			}
			$value = $row[$col] ?? null;
			if ($value === null || $value === '') {
				continue;
			}
			// A plaintext column (an inbound row's routing recipient) is not
			// ciphertext for the browser to open; it travels in the clear shape.
			if (strncmp((string)$value, 'v1.edge.', 8) !== 0) {
				continue;
			}
			$out[$col] = (string)$value;
		}
		return $out;
	}

	/**
	 * The AD for a sealed attachment File's bytes — see sealAd(). Bound to the
	 * MIME part id (e.g. "2", "1.2"), not the ima_ manifest row's serial id:
	 * the part id is known before the manifest row is inserted (the seal
	 * happens while minting the File, one step before the manifest insert —
	 * InboundEmailRouter::extractAttachmentsToFiles), so there is no
	 * chicken-and-egg with an id that doesn't exist yet.
	 */
	public static function attachmentAd(int $message_id, string $mime_part): string {
		return 'mail:' . $message_id . ':att:' . $mime_part;
	}

	/**
	 * The AD for a sealed stored raw (the extraction-failure fallback shape on
	 * a sealed mailbox — see InboundEmailRouter::persistRawAndManifest) — see
	 * sealAd().
	 */
	public static function rawAd(int $message_id): string {
		return 'mail:' . $message_id . ':raw';
	}

	/**
	 * Record that a composed row's message was also DELIVERED to the mailbox that
	 * sent it — a message addressed to yourself
	 * (specs/bugfix_self_addressed_send.md).
	 *
	 * The delivered copy is not stored: it is the same message, and a second row
	 * puts it in the conversation twice — once tagged Sent, once reading as a
	 * reply. Both ingress paths (Postfix/MX via InboundEmailRouter, and the
	 * source mailbox's Inbox folder via ImapIngestor) call this on the composer's
	 * row instead, and the Inbox view admits the flag alongside inbound mail.
	 *
	 * Idempotent, and deliberately writes nothing else: the row keeps the
	 * composer's timestamp and its read state (you wrote it — it is not unread).
	 * The delivery's authentication verdicts are adopted only where the composed
	 * row still holds its placeholders, so a re-delivery cannot overwrite a real
	 * verdict with a weaker one.
	 *
	 * @param array|null $auth ['dkim','spf','dmarc','source'] from the delivery
	 */
	public static function markSelfDelivered(int $message_id, ?array $auth = null): void {
		if ($message_id <= 0) {
			return;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('UPDATE iem_inbound_email_messages SET iem_self_delivered = true
			 WHERE iem_inbound_email_message_id = ?')->execute(array($message_id));
		if ($auth === null) {
			return;
		}
		$db->prepare("UPDATE iem_inbound_email_messages
			 SET iem_dkim_result = ?, iem_spf_result = ?, iem_dmarc_result = ?, iem_dmarc_policy = ?, iem_auth_source = ?
			 WHERE iem_inbound_email_message_id = ?
			   AND COALESCE(iem_auth_source, 'none') = 'none'")->execute(array(
			$auth['dkim'] ?? 'unverified', $auth['spf'] ?? 'unverified',
			$auth['dmarc'] ?? 'unverified', $auth['dmarc_policy'] ?? null, $auth['source'] ?? 'none', $message_id));
	}

	/**
	 * The single grantee who owns this alias's mailbox. Sealing only applies to
	 * a single-reader mailbox (the ProtonMail model this package targets), so a
	 * shared mailbox has no single owner and returns null.
	 *
	 * This answers only "who owns this MAILBOX". For "whose key does this
	 * MESSAGE seal to" — which also covers mail that belongs to no mailbox —
	 * use sealOwnerUserId().
	 */
	public static function singleOwnerUserId(?int $alias_id): ?int {
		if (!$alias_id) {
			return null;
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
		// The owner is part of the mailbox's seal (log-only until FortressAnchor::ENFORCE).
		FortressAnchorRows::verifyStored('mailbox', (int)$alias_id);
		$grantees = InboundEmailMailboxGrant::user_ids_for_alias($alias_id);
		return (count($grantees) === 1) ? intval($grantees[0]) : null;
	}

	/**
	 * Whose vault a message seals to (specs/mailbox_unmatched_sealing.md).
	 *
	 * A message in a mailbox seals to that mailbox's single owner. A message
	 * that belongs to NO mailbox — accepted by the domain's catch-all for an
	 * address nobody created, like postmaster@ or a typo — seals to the DOMAIN's
	 * owner. It arrived for that domain, so the domain's owner is whose it is.
	 * Without this fallback such mail has no key at all and is written in
	 * plaintext on a domain whose whole purpose is that it is not, and the only
	 * remedy would be creating a mailbox for every address a stranger invents.
	 *
	 * The fallback is deliberately ONLY for "no mailbox". A mailbox with no
	 * owner, or with several, still returns null: sealing that to the domain
	 * owner would hand someone else's mail to a third party and quietly defeat
	 * the one-reader rule the protection ceremony enforces. Those stay blocked
	 * until an operator fixes the mailbox.
	 *
	 * Returns null when nothing resolves — the caller stores plaintext (Standard)
	 * or leaves the row in the backlog (a sealing level).
	 */
	public static function sealOwnerUserId(?int $alias_id, ?int $domain_id): ?int {
		if ($alias_id) {
			return self::singleOwnerUserId($alias_id);
		}
		return self::domainOwnerUserId($domain_id);
	}

	/**
	 * The domain's owner (ied_owner_usr_user_id) — the same person whose vault
	 * seals the domain's DKIM key. Null when the domain has none, which the
	 * protection ceremony refuses to allow at a sealing level.
	 */
	public static function domainOwnerUserId(?int $domain_id): ?int {
		if (!$domain_id) {
			return null;
		}
		// The owner is part of the domain's seal (log-only until FortressAnchor::ENFORCE).
		FortressAnchorRows::verifyStored('domain', (int)$domain_id);
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT ied_owner_usr_user_id FROM ied_inbound_email_domains
			WHERE ied_inbound_email_domain_id = ? AND ied_delete_time IS NULL');
		$q->execute(array($domain_id));
		$owner = $q->fetchColumn();
		return ($owner !== false && intval($owner) > 0) ? intval($owner) : null;
	}

	/**
	 * The vault owner a sealed row decrypts against: the owner recorded at
	 * seal time (iem_sealed_owner_user_id — immune to later grant/alias
	 * changes), falling back to the live single-grantee resolution only for a
	 * legacy row sealed before the column existed.
	 */
	private static function sealedOwnerUserId($sealed_owner, $alias_id): ?int {
		if ($sealed_owner !== null && intval($sealed_owner) > 0) {
			return intval($sealed_owner);
		}
		return self::singleOwnerUserId($alias_id !== null ? intval($alias_id) : null);
	}

	/**
	 * Whose vault a message's sealed content belongs to: the owner recorded at
	 * seal time, with a live grantee lookup as the fallback for a row sealed
	 * before that column existed. Public so a consumer sealing something ONTO an
	 * existing message (the byte-custody upgrade,
	 * specs/mailbox_attachment_byte_custody.md) wraps it to the same vault the
	 * message's own content is under, rather than re-deriving the answer and
	 * risking a different one.
	 */
	public static function sealedOwnerFor(InboundEmailMessage $msg): ?int {
		return self::sealedOwnerUserId(
			$msg->get('iem_sealed_owner_user_id'),
			$msg->get('iem_iea_inbound_email_alias_id')
		);
	}

	/**
	 * Sealed Vault read hooks (docs/sealed_vault.md). Both the loaded-model path
	 * (SystemBase::get()) and the raw-row path (MailboxService's direct SQL reads,
	 * joinery_ai's ModelQueryExecutor) are the SystemBase Layer 0 generics; the
	 * four convention columns are declared above, so this class supplies only the
	 * two things that are genuinely its own.
	 *
	 * A row that was never sealed (iem_content_sealed = false / no iem_sealed_key —
	 * Standard tier, or a row mid-ingest before Phase 4's UPDATE lands) reads back
	 * unchanged; a sealed row with the owner's window closed throws
	 * VaultLockedException.
	 *
	 * First: iem_recipient/iem_bcc/iem_draft_state hold real content only on a
	 * composed row. On an inbound row the recipient IS the routing alias, written
	 * in the clear at insert, so a broad read must not try to open it.
	 */
	/**
	 * A relay-sealed row still waiting for its browser parse takes no appended
	 * field: the parse writes the whole row and would refuse a value it did not
	 * write (acceptBrowserSealed()'s leaves-a-field-out rule).
	 */
	protected static function browserAppendRefusal(array $row): ?string {
		$pending = $row['iem_pending_parse'] ?? false;
		if ($pending === true || $pending === 't' || $pending === '1' || $pending === 1) {
			return 'the message is still waiting to be read on the device.';
		}
		return null;
	}

	protected static function sealedFieldIsActive(string $field, array $row): bool {
		if (!self::isComposeOnlyField($field)) {
			return true;
		}
		return self::isComposedDirection($row['iem_direction'] ?? 'inbound');
	}

	/**
	 * Second: the owner recorded at seal time wins, with a live grantee lookup as
	 * the fallback for a row sealed before that column existed.
	 */
	protected static function sealedOwnerUserIdFor(array $row): ?int {
		return self::sealedOwnerUserId(
			$row['iem_sealed_owner_user_id'] ?? null,
			$row['iem_iea_inbound_email_alias_id'] ?? null
		);
	}

	/**
	 * Third: one enumerated exception to the plaintext-on-sealed-row tripwire
	 * (specs/bugfix_promoted_sent_row_sealing.md). A Sent-folder direction
	 * promotion (ImapIngestor::markDirectionOutbound) turns an inbound row —
	 * whose iem_recipient is legitimately cleartext routing metadata — into an
	 * outbound row, where the direction guard expects that column sealed. The
	 * promoting cron process cannot seal it (no unlock window), so until
	 * PromotedRowRepair pays the debt in-window, the stored plaintext IS the
	 * true recipient: hand it back rather than throwing.
	 *
	 * Deliberately narrow — iem_recipient only, outbound only. A draft, any
	 * other column, or any other shape of plaintext under a sealed flag still
	 * trips the parent's corruption check, which is the tripwire's whole job.
	 */
	public static function decryptSealedFieldStatic($field, $ciphertext, array $row) {
		if ($field === 'iem_recipient'
				&& ($row['iem_direction'] ?? '') === 'outbound'
				&& is_string($ciphertext) && $ciphertext !== ''
				&& strpos($ciphertext, 'v1.aead.') !== 0 && !VaultCrypto::isEdgeField($ciphertext)
				&& static::rowArrayIsSealed($row)) {
			return $ciphertext;
		}
		return parent::decryptSealedFieldStatic($field, $ciphertext, $row);
	}

	/**
	 * Open one attachment's stored bytes for a message — the one
	 * implementation the File decrypt hook (plugins/mailbox/includes/
	 * bootstrap.php), the download endpoints (includes/attachment_retrieval.php)
	 * and a forward's re-attach path (MailboxSender::readOriginalPartBytes) all
	 * call, so the owner/window/vault resolution lives once. Throws
	 * VaultLockedException when the owner's window is closed or no owner is
	 * resolvable.
	 *
	 * TWO SEALED SHAPES, dispatched in this order — self-sealed File, then
	 * legacy message-DEK, then plaintext:
	 *
	 *  - fil_content_sealed on the FILE (specs/mailbox_attachment_byte_custody.md):
	 *    the bytes are a SealedFileContainer under the File's OWN key, wrapped to
	 *    the owner's vault. This is the shape every other sealed consumer uses,
	 *    and the only one that can be written without an open window — which is
	 *    what lets a background import seal bytes onto an existing message.
	 *  - ima_is_sealed on the ATTACHMENT row: an AEAD blob under the owning
	 *    MESSAGE's DEK. A per-file fact (a raised message's body is sealed before
	 *    its Files are), never inferred from the message's own flags.
	 *
	 * The two are never both true on one attachment. $file is optional purely to
	 * save a re-load: a caller that does not pass it still gets plaintext, never
	 * container bytes, because the File is resolved from the row.
	 */
	public static function openSealedAttachment(InboundEmailMessage $msg, InboundMessageAttachment $att, string $bytes,
			?File $file = null): string {
		// A Fortress attachment opens in its owner's browser, under the row DEK
		// only that browser can unseal (specs/client_custody_mail.md § R4).
		self::refuseBrowserSealed($msg, 'opening an attachment');
		// Self-sealed File first: it carries its own key, so nothing about the
		// message is consulted. A redeemed serve grant (includes/
		// FileServeGrant.php) supplies the key on a cookie-less signed fetch;
		// otherwise the owner's window, as always.
		$fil_id = intval($att->get('ima_fil_file_id'));
		if ($fil_id > 0) {
			if ($file === null || intval($file->key) !== $fil_id) {
				$file = new File($fil_id, TRUE);
			}
			if ($file->key && $file->get('fil_content_sealed')) {
				$fk = FileServeGrant::activeKey($fil_id, FileServeGrant::SHAPE_FILE_KEY);
				if ($fk === null) {
					$fk = DriveSealed::fileKey($file); // throws VaultLockedException when closed
				}
				$plain = SealedFileContainer::openBytes($bytes, $fk);
				DriveSealed::assertLengthIsWhole($file, strlen($plain));
				return $plain;
			}
		}

		if (!$att->get('ima_is_sealed')) {
			return $bytes; // stored plaintext - nothing to open
		}
		$message_id = intval($msg->key);
		if ($fil_id > 0) {
			// Message-DEK shape under a grant: the DEK was unwrapped at mint
			// time, in-window; the AD is rebuilt from the manifest row exactly
			// as the vault path below rebuilds it.
			$dek = FileServeGrant::activeKey($fil_id, FileServeGrant::SHAPE_MESSAGE_DEK);
			if ($dek !== null) {
				require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
				$crypto = new VaultCrypto();
				return self::openAttachmentBytes($crypto, $dek, $att, $message_id, $bytes);
			}
		}
		$owner_id = self::sealedOwnerUserId($msg->get('iem_sealed_owner_user_id'), $msg->get('iem_iea_inbound_email_alias_id'));
		if ($owner_id === null || !$msg->get('iem_sealed_key')) {
			require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
			throw new VaultLockedException();
		}
		$crypto = self::openMessageDekCrypto($owner_id, (string)$msg->get('iem_sealed_key'));
		return self::openAttachmentBytes($crypto['crypto'], $crypto['dek'], $att, $message_id, $bytes);
	}

	/**
	 * Unwrap a sealed row's per-message DEK (raw bytes) for its owner, in-window.
	 * Returns null when the owner's unlock window is closed. Used by the draft
	 * save path to re-seal an existing draft's content under its SAME DEK, keeping
	 * already-persisted draft attachments (sealed under that DEK) readable.
	 */
	public static function unwrapDekInWindow(int $owner_id, string $sealed_key): ?string {
		if (VaultCrypto::clientCustodyScope($sealed_key) !== null) {
			return null;   // a Fortress row: no window here opens it
		}
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
		$key = VaultUnlock::secretKey($owner_id);
		if ($key === null) {
			return null;
		}
		$crypto = new VaultCrypto();
		return $crypto->openItemDek($sealed_key, $key);
	}

	/** @return array{crypto:VaultCrypto,dek:string} */
	private static function openMessageDekCrypto(int $owner_id, string $sealed_key): array {
		self::refuseBrowserSealed(array('iem_sealed_key' => $sealed_key), 'opening its key');
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));

		$key = VaultUnlock::secretKey($owner_id);
		if ($key === null) {
			throw new VaultLockedException();
		}
		$crypto = new VaultCrypto();
		$dek = $crypto->openItemDek($sealed_key, $key);
		return array('crypto' => $crypto, 'dek' => $dek);
	}

	/**
	 * Seal a just-inserted row's content columns and UPDATE it in place —
	 * shared by InboundEmailRouter::storeMessage (inbound) and
	 * MailboxSender::storeOutboundRow (outbound; also seals $recipient, since
	 * an outbound row's recipient list is real content — see $sealed_fields).
	 * $vault is the OWNER's vault (the alias's single grantee), which is who
	 * the DEK seals to either direction. Returns the per-message DEK (raw
	 * bytes) so the caller can also seal this message's attachments under the
	 * same key.
	 */
	public static function sealAndPersistContent(int $message_id, UserEncryptionVault $vault, string $sender,
			string $recipient, string $subject, string $body_plain, string $body_html,
			bool $seal_recipient = false, string $bcc = '', ?string $draft_state = null,
			?string $reuse_dek = null, ?string $raw_headers = null,
			?string $to = null, ?string $cc = null, ?string $reply_to = null): string {
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

		// The always-sealed content columns. iem_recipient/iem_bcc are added only
		// for a composed row ($seal_recipient) — an inbound row's iem_recipient is
		// the routing alias, already written at insert and left alone here; iem_bcc
		// and iem_draft_state exist only on composed/draft rows.
		$columns = array(
			'iem_sender'     => $sender,
			'iem_subject'    => $subject,
			'iem_body_plain' => $body_plain,
			'iem_body_html'  => $body_html,
		);
		if ($seal_recipient) {
			$columns['iem_recipient'] = $recipient;
			if ($bcc !== '') {
				$columns['iem_bcc'] = $bcc;
			}
		}
		if ($draft_state !== null) {
			$columns['iem_draft_state'] = $draft_state;
		}
		// The retained wire header block (specs/mailbox_show_original_coverage.md).
		// Present only on ingested push rows — composed rows have no wire original,
		// so their callers pass nothing and the optional column stays empty.
		if ($raw_headers !== null && $raw_headers !== '') {
			$columns['iem_raw_headers'] = $raw_headers;
		}
		// The To / Cc lists, every direction (see $sealed_fields). An empty list
		// stays NULL: the read path treats NULL as "nothing to show", never as
		// ciphertext, exactly as it does for iem_bcc.
		if ($to !== null && $to !== '') {
			$columns['iem_to'] = $to;
		}
		if ($cc !== null && $cc !== '') {
			$columns['iem_cc'] = $cc;
		}
		if ($reply_to !== null && $reply_to !== '') {
			$columns['iem_reply_to'] = $reply_to;
		}

		// SystemBase::sealColumns() mints or reuses the DEK, seals each value under
		// this class's sealAd(), records the wrapping (iem_sealed_key/generation/
		// owner) on a fresh DEK only, sets the row flag, and UPDATEs — one statement.
		// Recording the owner ON the row is what keeps decryption independent of how
		// the grant list looks later: a grant addition or alias deletion must never
		// strand sealed mail.
		return static::sealColumns($message_id, $vault, $columns, $reuse_dek);
	}

	/**
	 * Seal an EXISTING plaintext row — the level-raise path (a Standard domain
	 * promoted to Private, whose stored mail must catch up).
	 *
	 * Unlike sealAndPersistContent(), which is handed the values at ingest, this
	 * reads the row and seals every $sealed_fields column that currently holds
	 * plaintext. That difference matters: a message triaged while the domain was
	 * Standard carries derived content — iem_ai_summary, iem_ai_scan — that an
	 * enumerated column list silently leaves in the clear under a sealed flag.
	 * Which is both the leak this whole area exists to close, and a broken read:
	 * every later read of that column would try to AEAD-open plaintext.
	 *
	 * Column selection uses sealedFieldIsActive() — the same predicate the READ
	 * path uses — so the two can never disagree about which columns hold content
	 * on this row's direction, and a sealed column added later is covered here
	 * without anyone remembering to add it.
	 *
	 * Takes UNSEALED rows only — an already-sealed row throws, because sealing
	 * mints a fresh DEK and replacing the row's key wrapping would strand the
	 * existing ciphertext. Returns the row DEK for sealing this message's
	 * attachments.
	 */
	public static function sealExistingRow(InboundEmailMessage $msg, UserEncryptionVault $vault): string {
		$message_id = intval($msg->key);
		if ($message_id <= 0) {
			throw new InboundEmailMessageException('sealExistingRow() needs a persisted row.');
		}

		// Straight from the row: the model's get() would decrypt, and this pass
		// needs the stored bytes to tell plaintext from an existing seal.
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
		$stmt->execute(array($message_id));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$row) {
			throw new InboundEmailMessageException('sealExistingRow(): row ' . $message_id . ' not found.');
		}
		// Refuse an already-sealed row rather than silently re-wrapping it:
		// sealColumns() below MINTS a fresh DEK, and writing that wrapping over
		// iem_sealed_key would strand every column and attachment sealed under
		// the old one. Both callers select iem_content_sealed = false; this
		// guard is for the caller that one day doesn't.
		if (static::rowArrayIsSealed($row)) {
			throw new InboundEmailMessageException(
				'sealExistingRow(): row ' . $message_id . ' is already sealed — '
				. 're-sealing would replace its key wrapping and strand the existing ciphertext.');
		}

		$columns = array();
		foreach (static::$sealed_fields as $field) {
			if (!static::sealedFieldIsActive($field, $row)) {
				continue; // metadata on this direction, not content
			}
			$value = $row[$field] ?? null;
			if (!is_string($value) || $value === '') {
				continue; // nothing stored yet
			}
			if (strpos($value, 'v1.aead.') === 0) {
				continue; // already sealed
			}
			$columns[$field] = $value;
		}

		return static::sealColumns($message_id, $vault, $columns);
	}

	/**
	 * Seal the attachments that a sealed message still keeps in files in the
	 * clear. A message that came in at Standard, or was lowered to it, has one for
	 * each attachment and no raw copy, and sealExistingRow() seals its text alone.
	 *
	 * Each is stored again under a key of its own (AttachmentByteCustody), which
	 * takes no window, and the file in the clear goes in the same transaction. Bytes
	 * that another file has too, such as a copy saved to Drive, stay for that file.
	 * One in the trash stays there, sealed, and can still be taken out. One whose bytes
	 * are certainly gone stays listed, without a file. One that cannot
	 * be read stays as it is, and the first such error is thrown once the others
	 * are done. Its caller holds no transaction. Returns how many bytes were sealed.
	 *
	 * $in_doubt is for a message whose lowering was stopped: one of its files may
	 * be an opened one that is still marked sealed, and is told by its bytes.
	 */
	public static function sealPlainAttachments(int $message_id, bool $in_doubt = false): int {
		$msg = new InboundEmailMessage($message_id, TRUE);
		if (!$msg->key || !$msg->get('iem_content_sealed') || self::isBrowserSealed($msg)) {
			return 0;
		}
		$owner_id = intval(self::sealedOwnerFor($msg));
		$sealed = 0;
		$failed = null;
		foreach (new MultiInboundMessageAttachment(array('message_id' => $message_id, 'file_backed' => true)) as $att) {
			try {
				$sealed += DbConnector::transaction(function () use ($att, $owner_id, $in_doubt): int {
					// Held until the commit, and asked again: another pass may have done it.
					DbConnector::get_instance()->get_db_link()->prepare('SELECT 1 FROM ima_inbound_message_attachments
						WHERE ima_inbound_message_attachment_id = ? FOR UPDATE')->execute(array(intval($att->key)));
					$att->load();
					$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
					$marked = $att->get('ima_is_sealed') || $file->get('fil_content_sealed');
					if (!$file->key || ($marked && !$in_doubt)) {
						return 0;
					}
					$bytes = $file->read_bytes('original');
					if ($bytes === null) {
						if (!MailboxFortressLevel::fileIsGone($file)) {
							throw new RuntimeException('its file cannot be read');
						}
						if ($marked) {
							return 0;
						}
						InboundMessageAttachment::updateColumns(intval($att->key), array('ima_fil_file_id' => null));
					} elseif ($marked && ($file->get('fil_content_sealed')
							? strncmp($bytes, SealedFileContainer::MAGIC, strlen(SealedFileContainer::MAGIC)) === 0 : self::isSealedBytes($bytes))) {
						return 0;
					} elseif (!AttachmentByteCustody::adoptBytes($att, $bytes, true, $owner_id, true)) {
						throw new RuntimeException('it could not be stored');
					} elseif ($file->get('fil_delete_time')) {
						$att->load();
						File::updateColumns(intval($att->get('ima_fil_file_id')), array('fil_delete_time' => $file->get('fil_delete_time')));
					}
					InboundMessageAttachment::updateColumns(intval($att->key), array('ima_is_sealed' => false));
					// Whoever may start the pass may finish it; a delete of its own asks for more.
					SystemBase::rule_checked_write(function () use ($file) { $file->permanent_delete(); });
					return strlen((string)$bytes);
				});
			} catch (\Throwable $e) {
				$failed = $failed ?? new RuntimeException('message ' . $message_id . ' is sealed; its attachment '
					. intval($att->key) . ' is not: ' . $e->getMessage(), 0, $e);
			}
			// The file saw a transaction open, and left its bytes to the end of that.
			FileBlob::flushDeferredReclaims();
		}
		if ($failed !== null) {
			throw $failed;
		}
		return $sealed;
	}

	/**
	 * Unseal one row back to plaintext — the inverse of sealAndPersistContent(),
	 * for a domain that no longer seals (specs/mailbox_lowering_unseal.md). Runs
	 * only inside the sealed OWNER's unlock window: unsealing needs the
	 * per-message DEK, which unwraps only with their in-window secret key.
	 * Returns false — row untouched — when the window is closed, no owner
	 * resolves, or any decrypt or write fails (logged). $outcome says which:
	 * 'unsealed', 'locked' (the window), 'failed', or 'skipped' (nothing to do).
	 *
	 * Recovery-safe ordering: every ciphertext decrypts into memory FIRST (any
	 * failure aborts before a byte is written), attachment and raw bytes write
	 * back next (per-file/per-flag as each write lands — readers key on those
	 * flags, so a partial pass stays consistent), and the column UPDATE that
	 * clears the key wrapping runs LAST. An interruption always leaves a
	 * still-sealed row whose next pass converges — never a stranded ciphertext
	 * whose key was already discarded.
	 *
	 * What an interruption leaves can be told from the row alone. The row says
	 * the pass has begun before the first file is written (markLoweringBegun());
	 * an attachment's length is its decoded one before its file is opened; and
	 * the raw copy counts as not sealed before the opened one is written. So the
	 * next pass carries on, and a raise that comes first settles it
	 * (settleStoppedLowering()).
	 */
	public static function unsealAndPersistContent(InboundEmailMessage $msg, ?string &$outcome = null): bool {
		$outcome = 'skipped';
		require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_message_attachments_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RawMessageStore.php'));

		$message_id = intval($msg->key);
		if (!$message_id || !$msg->get('iem_content_sealed')) {
			return false;
		}
		$owner_id = self::sealedOwnerUserId($msg->get('iem_sealed_owner_user_id'), $msg->get('iem_iea_inbound_email_alias_id'));
		$db = DbConnector::get_instance()->get_db_link();

		// Ciphertext straight from the row — the model's get() decrypts sealed
		// fields, and this pass needs the stored bytes.
		$stmt = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
		$stmt->execute(array($message_id));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($row) {
			// Lowering a Fortress row is its owner's browser's walk
			// (JoinerySealed.changeCustody), never this server-custody pass.
			self::refuseBrowserSealed($row, 'unsealing');
		}
		if (!$row || empty($row['iem_sealed_key']) || $owner_id === null) {
			return false;
		}
		// A row moved off end-to-end whose attachment names are still only in
		// its sealed manifest gets them back first; unsealed, the manifest would
		// no longer be read, and the parts would stay nameless. (A manifest on a
		// row not on the mail key is exactly that: the frame of its key may
		// have changed since, by a rotation.)
		if ((string)($row['iem_attachment_manifest'] ?? '') !== '') {
			$window = VaultUnlock::secretKey($owner_id);
			if ($window === null) {
				$outcome = 'locked';
				return false;
			}
			try {
				MailboxFortressLevel::settleLowered($message_id, $window);
			} catch (\Throwable $e) {
				error_log('unsealAndPersistContent: settling message ' . $message_id . ' failed: ' . $e->getMessage());
				$outcome = 'failed';
				return false;
			}
			$stmt->execute(array($message_id));
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
		}
		$dek = self::unwrapDekInWindow($owner_id, (string)$row['iem_sealed_key']);
		if ($dek === null) {
			$outcome = 'locked';
			return false; // window closed — locked, not an error
		}
		$crypto = new VaultCrypto();

		try {
			// 1. Decrypt every sealed column into memory. The compose-only
			// fields open only on composed directions; optional columns only
			// when they hold ciphertext.
			$composed = self::isComposedDirection((string)($row['iem_direction'] ?? 'inbound'));
			$columns = array();
			foreach (static::$sealed_fields as $field) {
				if ((self::isComposeOnlyField($field) && !$composed) || in_array($field, self::FORTRESS_DERIVED, true)) {
					continue;
				}
				$stored = (string)($row[$field] ?? '');
				// Only what is actually sealed comes back. A column can hold
				// nothing (an empty body, an optional column never written) —
				// the seal path skips those, so the unseal path must too, or a
				// row with one empty content column can never be lowered.
				if ($stored === '' || (strpos($stored, 'v1.aead.') !== 0 && !VaultCrypto::isEdgeField($stored))) {
					continue;
				}
				$columns[$field] = $crypto->openField($stored, $dek, self::sealAd($message_id, $field));
			}

			// 2. Decrypt sealed attachment bytes into memory. Both sealed shapes
			// have to be lowered here, or a message that has gone plaintext would
			// keep an attachment that still demands an unlock window.
			$att_writes = array();
			$self_sealed = array();
			$atts = new MultiInboundMessageAttachment(array('message_id' => $message_id));
			$atts->load();
			foreach ($atts as $att) {
				if (!$att->get('ima_fil_file_id')) {
					continue;
				}
				$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
				if (!$file->key) {
					continue;
				}
				// A self-sealed File (specs/mailbox_attachment_byte_custody.md)
				// holds its bytes under its OWN key, so this message's DEK cannot
				// open it and the Drive lower does the work instead.
				if ($file->get('fil_content_sealed')) {
					$self_sealed[] = $file;
					continue;
				}
				if (!$att->get('ima_is_sealed')) {
					continue;
				}
				$bytes = $file->read_bytes('original');
				if ($bytes === null) {
					throw new \RuntimeException('attachment bytes unreadable for File ' . $file->key);
				}
				$att_writes[] = array(
					'att' => $att, 'file' => $file,
					'plain' => self::openAttachmentBytes($crypto, $dek, $att, $message_id, $bytes),
				);
			}

			// 3. Decrypt a sealed stored raw (extraction-failure fallback shape). Its
			// bytes say whether it is: a pass that stopped at it had cleared the flag.
			$raw_plain = null;
			$kept = $msg->storedRaw();
			if ($kept === null && in_array((string)$msg->get('iem_raw_storage_driver'), array('local', 'cloud'), true)
					&& !RawMessageStore::isGone(RawMessageStore::descriptorOf($msg))) {
				// It may be sealed, and this clears the only key to it.
				throw new \RuntimeException('the raw copy cannot be read');
			}
			if (!empty($row['iem_raw_sealed'])) {
				unset($kept);
				$raw = $msg->getRawMessage(); // opens in-window; plaintext out
				if ($raw === null) {
					throw new \RuntimeException('sealed raw unreadable');
				}
				$raw_plain = $raw;
			} elseif ($kept !== null && self::isSealedBytes($kept)) {
				try {
					$raw_plain = $crypto->openField($kept, $dek, self::rawAd($message_id));
				} catch (\Throwable $e) {
					// Under a key that went with an earlier lowering (loweredRaw()): the one
					// cleared here never opened it, and the copy stays as it is.
					error_log('unsealAndPersistContent: the raw copy of message ' . $message_id . ' is not under its key: ' . $e->getMessage());
				}
			}
		} catch (\Throwable $e) {
			error_log('unsealAndPersistContent: decrypt failed for message ' . $message_id . ': ' . $e->getMessage());
			$outcome = 'failed';
			return false;
		}

		// 4. Write back. Attachments first (per-file flags keep readers
		// consistent mid-pass), raw next, the key-clearing column UPDATE last.
		try {
			if ($att_writes || $self_sealed || $raw_plain !== null) {
				self::markLoweringBegun($message_id);
			}
			foreach ($att_writes as $w) {
				// Its length first: what is that long is the opened one, for sealed
				// bytes are always longer. An IMAP source gave the encoded length.
				if (intval($w['att']->get('ima_size_bytes')) !== strlen($w['plain'])) {
					$w['att']->set('ima_size_bytes', strlen($w['plain']));
					InboundMessageAttachment::updateColumns(intval($w['att']->key), array('ima_size_bytes' => strlen($w['plain'])));
				}
				if (!$w['file']->replace_bytes($w['plain'])) {
					throw new \RuntimeException('attachment write-back failed for File ' . $w['file']->key);
				}
				$w['att']->set('ima_is_sealed', false);
				$w['att']->save();
			}
			// Self-sealed attachment Files lower through the shared Drive helper,
			// which is idempotent and resumes an interrupted pass — so it obeys
			// the same "a partial pass stays consistent" rule as the loop above.
			foreach ($self_sealed as $file) {
				DriveSealed::unsealExistingFile($file);
			}
			// No Fortress-only column outlives the row's sealing: on a plaintext
			// row nothing reads them, and opened they would be a second copy.
			foreach (self::FORTRESS_DERIVED as $field) {
				$columns[$field] = null;
			}
			$columns['iem_search_written_time'] = null;
			$columns['iem_content_sealed'] = false;
			$columns['iem_sealed_key'] = null;
			$columns['iem_sealed_owner_user_id'] = null;
			$columns['iem_key_generation'] = 0;
			$columns['iem_unseal_attempt_time'] = null;
			RawMessageStore::holding($message_id, function () use ($message_id, $columns, $raw_plain, $msg) {
				if ($raw_plain === null) {
					self::updateColumns($message_id, $columns);
					return;
				}
				// Opened, it is a file here, and the row names that one: a copy in
				// the row or in the file store is the sealed one still. Until the row
				// does, it says that its copy may not be sealed.
				self::updateColumns($message_id, array('iem_raw_sealed' => false));
				$columns += RawMessageStore::columnsFor(RawMessageStore::write($message_id, $raw_plain));
				$columns['iem_raw_sealed'] = false;
				self::updateColumns($message_id, $columns);
				RawMessageStore::removeOffloaded($message_id, RawMessageStore::descriptorOf($msg));
			});
		} catch (\Throwable $e) {
			error_log('unsealAndPersistContent: write-back failed for message ' . $message_id . ': ' . $e->getMessage());
			$outcome = 'failed';
			return false;
		}
		$outcome = 'unsealed';
		return true;
	}

	/**
	 * Say on a sealed row that some of its files may be opened ones. A time long
	 * enough ago that a lowering takes the row at its next pass, as one that
	 * was stopped and did not fail.
	 */
	private static function markLoweringBegun(int $message_id): void {
		SystemBase::server_initiated_write(function () use ($message_id) {
			self::updateColumns($message_id, array('iem_unseal_attempt_time' =>
				gmdate('Y-m-d H:i:s', time() - MailboxUnsealConvergence::RETRY_SECONDS - 1)));
		});
	}

	/**
	 * Settle what a stopped lowering left of a sealed message whose mailbox seals
	 * again, so that what the row says of its files is so. Nothing for one that
	 * holds nothing in doubt; true when there was something. The owner's public key
	 * is all it takes: no window.
	 *
	 * An attachment whose bytes are not sealed is stored again, sealed
	 * (sealPlainAttachments()). A raw copy is what its bytes say it is: a sealed one
	 * is marked so, and the opened one a lowering left beside it goes; one that is
	 * not sealed is marked so, and is then the raise's to finish as any other. What
	 * cannot be read throws, and the row stays in doubt.
	 *
	 * Its caller holds no transaction.
	 */
	public static function settleStoppedLowering(InboundEmailMessage $msg): bool {
		$message_id = intval($msg->key);
		$msg->load();
		$has_raw = function (InboundEmailMessage $msg): bool {
			return in_array((string)$msg->get('iem_raw_storage_driver'), array('local', 'cloud'), true) || (string)$msg->get('iem_raw_message') !== '';
		};
		$began = (string)$msg->get('iem_unseal_attempt_time');
		if (!$msg->get('iem_content_sealed') || self::isBrowserSealed($msg)
				|| ($began === '' && (!$has_raw($msg) || $msg->get('iem_raw_sealed')))) {
			return false;
		}
		if ($began !== '') {
			self::sealPlainAttachments($message_id, true);
		}
		RawMessageStore::holding($message_id, function () use ($msg, $message_id, $has_raw, $began) {
			$was = DbConnector::transaction(function () use ($msg, $message_id, $has_raw, $began) {
				DbConnector::get_instance()->get_db_link()->prepare('SELECT 1 FROM iem_inbound_email_messages
					WHERE iem_inbound_email_message_id = ? FOR UPDATE')->execute(array($message_id));
				$msg->load();
				if (!$msg->get('iem_content_sealed') || !in_array((string)$msg->get('iem_unseal_attempt_time'), array($began, ''), true)) {
					throw new RuntimeException('message ' . $message_id . ' changed while what a stopped lowering left was put right');
				}
				$was = RawMessageStore::descriptorOf($msg);
				self::updateColumns($message_id, ($has_raw($msg) ? $msg->settledRawColumns() : array()) + array('iem_unseal_attempt_time' => null));
				return $was;
			});
			$msg->load();
			if (RawMessageStore::descriptorOf($msg) !== $was) {
				RawMessageStore::removeOffloaded($message_id, $was);
			}
		});
		return true;
	}

	/** settleStoppedLowering()'s raw copy: the columns that say what it is. An opened one beside a sealed one is removed. */
	private function settledRawColumns(): array {
		$raw = $this->storedRaw();
		if ($raw === null) {
			if (RawMessageStore::isGone(RawMessageStore::descriptorOf($this))) {
				return array('iem_raw_sealed' => false);
			}
			throw new RuntimeException('the raw copy of message ' . intval($this->key) . ' cannot be read');
		}
		$columns = array('iem_raw_sealed' => self::isSealedBytes($raw));
		if (!$columns['iem_raw_sealed'] || (string)$this->get('iem_raw_storage_driver') === 'local') {
			return $columns;
		}
		$here = array('driver' => 'local', 'key' => RawMessageStore::keyFor(intval($this->key)));
		if (is_file(RawMessageStore::localPathForKey($here['key']))) {
			if (self::isSealedBytes(RawMessageStore::read($here))) {
				// The same one, or the one left when its object went (sealStoredRaw()).
				return $columns + RawMessageStore::columnsFor($here);
			}
			RawMessageStore::remove($here);
		}
		return $columns;
	}

	/**
	 * Seal the raw copy a sealed message is kept with, whole and as it is, under
	 * the message's own key: for one that may not be used up
	 * (InboundEmailRouter::rawFallsShort()). It is a file here afterwards. The
	 * sealed one takes the place of the one on disk in one step; a copy in the
	 * file store is deleted before the row stops naming it, so one that will not
	 * go throws and stays named. A run that stops in between is settled by the
	 * next (settleStoppedLowering()).
	 */
	public static function sealStoredRaw(int $message_id, string $dek): void {
		RawMessageStore::holding($message_id, function () use ($message_id, $dek) {
			$msg = new InboundEmailMessage($message_id, TRUE);
			$raw = $msg->storedRaw();
			if ($raw === null || self::isSealedBytes($raw)) {
				throw new RuntimeException('the raw copy of message ' . $message_id . ' cannot be read, or is sealed');
			}
			$written = RawMessageStore::write($message_id, (new VaultCrypto())->sealField($raw, $dek, self::rawAd($message_id)));
			$was = RawMessageStore::descriptorOf($msg);
			if ($was['driver'] === 'cloud') {
				RawMessageStore::remove(array('key' => '') + $was);
			}
			self::updateColumns($message_id, array('iem_raw_sealed' => true) + RawMessageStore::columnsFor($written));
		});
	}

	/**
	 * Whether a single-mailbox scope still has sealed content to honor — its
	 * domain seals, or sealed rows remain from an earlier protection level
	 * (specs/mailbox_lowering_unseal.md § search follows posture). The search
	 * path keys on this: the sealed FTS index serves the scope only while this
	 * is true; a fully-converged lowered mailbox searches plain Postgres FTS
	 * with no unlock.
	 */
	public static function aliasSealedContentActive(int $alias_id): bool {
		return self::scopeSealedContentActive(array($alias_id));
	}

	/**
	 * aliasSealedContentActive() over a set of mailboxes — true when any of
	 * them still has sealed content to honor. This is what a search over the
	 * viewer's whole set of mailboxes asks.
	 *
	 * @param int[] $alias_ids
	 */
	public static function scopeSealedContentActive(array $alias_ids): bool {
		$alias_ids = array_values(array_filter(array_map('intval', $alias_ids), function ($id) {
			return $id > 0;
		}));
		if (!count($alias_ids)) {
			return false;
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		try {
			// The mailbox's own posture where it has one, the domain's otherwise
			// (specs/mailbox_connect_flow.md § D).
			foreach ($alias_ids as $alias_id) {
				$alias = new InboundEmailAlias($alias_id, TRUE);
				if ($alias->key && $alias->seals_content()) {
					return true;
				}
			}
		} catch (\Throwable $e) {
			return true; // unresolvable — fail toward the sealed path, never a silent leak
		}
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			'SELECT 1 FROM iem_inbound_email_messages
			 WHERE iem_iea_inbound_email_alias_id IN (' . implode(',', $alias_ids) . ')
			   AND (iem_content_sealed = true OR iem_pending_parse = true)
			   AND iem_delete_time IS NULL LIMIT 1');
		$stmt->execute();
		return (bool)$stmt->fetchColumn();
	}

	/**
	 * The whole raw RFC822 message, resolved through the storage descriptor.
	 * Returns null when there is no stored raw (empty inline, or a 'remote' row
	 * whose whole message is never reconstructed — only its parts are fetched
	 * on demand). 'cloud' reads degrade to null on a transient store outage so
	 * callers never fatal.
	 */
	function getRawMessage(): ?string {
		$raw = $this->storedRaw();
		if ($raw === null) {
			return null;
		}

		// A sealed-mailbox extraction-failure fallback stores the raw as one
		// AEAD blob under the message DEK (InboundEmailRouter::
		// persistRawAndManifest) — open it in-window; a closed window raises
		// VaultLockedException like every other sealed read. The flag is cleared
		// before a lowering opens the copy, and set after a raise sealed it, so
		// on a sealed message the bytes say it too.
		if ($this->get('iem_raw_sealed') || ($this->get('iem_content_sealed') && self::isSealedBytes($raw))) {
			$owner_id = self::sealedOwnerUserId($this->get('iem_sealed_owner_user_id'), $this->get('iem_iea_inbound_email_alias_id'));
			if ($owner_id === null || !$this->get('iem_sealed_key')) {
				require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
				throw new VaultLockedException();
			}
			$crypto = self::openMessageDekCrypto($owner_id, (string)$this->get('iem_sealed_key'));
			if ($this->isOpenedRaw($raw)) {
				// Sealed content all the same; and the row says what the copy is from
				// here on, so that a pass that seals this message takes it up.
				SealedEgressGuard::markHot(self::rawAd(intval($this->key)));
				SystemBase::server_initiated_write(function () {
					self::updateColumns(intval($this->key), array('iem_raw_sealed' => false));
				});
				$this->set('iem_raw_sealed', false);
				return $raw;
			}
			return $crypto['crypto']->openField($raw, $crypto['dek'], self::rawAd(intval($this->key)));
		}
		return self::isSealedBytes($raw) ? $this->loweredRaw() : $raw;
	}

	/** The raw copy's bytes as they are kept, sealed or not; null when there is none, or it cannot be read. */
	private function storedRaw(): ?string {
		$driver = (string)$this->get('iem_raw_storage_driver') ?: 'inline';

		$raw = null;
		if ($driver === 'inline') {
			$inline = $this->get('iem_raw_message');
			$raw = ($inline === null || $inline === '') ? null : (string)$inline;
		} elseif ($driver === 'local' || $driver === 'cloud') {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RawMessageStore.php'));
			try {
				$raw = RawMessageStore::read(RawMessageStore::descriptorOf($this));
			} catch (Throwable $e) {
				error_log('InboundEmailMessage::getRawMessage failed (driver=' . $driver
					. ', id=' . $this->key . '): ' . $e->getMessage());
				return null;
			}
		}
		// 'remote' — the whole raw is never reconstructed; callers fetch the one
		// part they need via ImapIngestor::fetchPart().
		return $raw;
	}

	/**
	 * Are these sealed, in the server's format or the browser's? Those are one
	 * line of base64 behind a prefix, so a text that begins with the prefix is not.
	 */
	private static function isSealedBytes(string $bytes): bool {
		return (strncmp($bytes, 'v1.aead.', 8) === 0 || VaultCrypto::isEdgeField($bytes))
			&& strspn($bytes, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=-_.') === strlen($bytes);
	}

	/**
	 * The bytes of an attachment sealed under its message's key, opened; as they
	 * are, when a lowering that was stopped opened them and could not say so on
	 * the attachment any more: in no sealed format, or in one that does not open,
	 * and as long as the attachment is. The message is marked then: a raise that
	 * comes before the next lowering has that file to seal.
	 */
	private static function openAttachmentBytes(VaultCrypto $crypto, string $dek, InboundMessageAttachment $att,
			int $message_id, string $bytes): string {
		$ad = self::attachmentAd($message_id, (string)$att->get('ima_mime_part'));
		$sealed = self::isSealedBytes($bytes);
		$whole = strlen($bytes) === intval($att->get('ima_size_bytes')) || (!$sealed && self::isEncodedLengthOf($att, strlen($bytes)));
		if ($sealed || !$whole) {
			try {
				return $crypto->openField($bytes, $dek, $ad);
			} catch (\Throwable $e) {
				if (!$whole) {
					throw $e;
				}
			}
		}
		SealedEgressGuard::markHot($ad);
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT iem_unseal_attempt_time FROM iem_inbound_email_messages
			WHERE iem_inbound_email_message_id = ?');
		$q->execute(array($message_id));
		if ((string)$q->fetchColumn() === '') {
			self::markLoweringBegun($message_id);
		}
		return $bytes;
	}

	/**
	 * Is an attachment's recorded length that of $length bytes in base64? An IMAP
	 * source gives the encoded one, and it is kept until the bytes are stored by
	 * a path that has them in hand. Lines are 60 to 76 characters long.
	 */
	private static function isEncodedLengthOf(InboundMessageAttachment $att, int $length): bool {
		$encoded = 4 * intdiv($length + 2, 3);
		$recorded = intval($att->get('ima_size_bytes'));
		return strcasecmp((string)$att->get('ima_encoding'), 'base64') === 0
			&& $recorded >= $encoded && $recorded <= $encoded + 2 * (intdiv($encoded, 60) + 1);
	}

	/**
	 * Is this the message itself, in the place of its sealed copy? A lowering
	 * that stops after it put the opened copy there, and before the row says so,
	 * leaves that. It starts as a message does and is no shorter than the one
	 * that arrived; anything else is neither, and does not open.
	 */
	private function isOpenedRaw(string $raw): bool {
		return preg_match('/\A(?:From |[!-9;-~]++[ \t]*:)/', substr($raw, 0, 1000)) === 1
			&& strlen($raw) >= intval($this->get('iem_size_bytes'));
	}

	/**
	 * The raw of a message that is not sealed, though its row names a sealed
	 * copy: a lowering opened it into the local store and cleared the key, and
	 * the row went on naming the sealed one. It is read from there, and the row
	 * names it from then on. Null when it is not there: the key of the sealed
	 * one is gone, so nobody can open that.
	 */
	private function loweredRaw(): ?string {
		$id = intval($this->key);
		$opened = array('driver' => 'local', 'key' => RawMessageStore::keyFor($id));
		try {
			$raw = RawMessageStore::read($opened);
		} catch (RawMessageStoreException $e) {
			$raw = '';
		}
		if ($raw === '' || self::isSealedBytes($raw)) {
			error_log('InboundEmailMessage: the raw copy of message ' . $id . ' is sealed under a key that is gone');
			return null;
		}
		$was = RawMessageStore::descriptorOf($this);
		$columns = RawMessageStore::columnsFor($opened);
		// Whoever reads it: the lowering's own work, finished late.
		SystemBase::server_initiated_write(function () use ($id, $columns, $was) {
			RawMessageStore::holding($id, function () use ($id, $columns, $was) {
				self::updateColumns($id, $columns);
				RawMessageStore::removeOffloaded($id, $was);
			});
		});
		foreach ($columns as $column => $value) {
			$this->set($column, $value);
		}
		return $raw;
	}

	/**
	 * Put a row right that does not say what a lowering left of its raw copy,
	 * from the files here alone: no window, and nothing asked of the file store.
	 * True when it did. On a message that is not sealed, the opened copy is a file
	 * the row does not name, and what it names is sealed under a key that is gone:
	 * the row names the file (loweredRaw()). On a sealed one, an opened copy is
	 * where the sealed one was, or beside it: the row says that its copy is not
	 * sealed, and the raise settles it (settleStoppedLowering()).
	 */
	public static function rightRawRow(int $message_id): bool {
		return RawMessageStore::holding($message_id, function () use ($message_id): bool {
			return self::_right_raw_row($message_id);
		});
	}

	private static function _right_raw_row(int $message_id): bool {
		$msg = new InboundEmailMessage($message_id, TRUE);
		$driver = $msg->key ? ((string)$msg->get('iem_raw_storage_driver') ?: 'inline') : '';
		$inline = (string)$msg->get('iem_raw_message');
		if (!in_array($driver, array('inline', 'local', 'cloud'), true) || ($driver === 'inline' && $inline === '')
				|| $msg->get('iem_pending_parse') || self::isBrowserSealed($msg)) {
			return false;
		}
		$path = RawMessageStore::localPathForKey(RawMessageStore::keyFor($message_id));
		$here = is_file($path) ? (string)@file_get_contents($path) : '';
		if ($here === '' || self::isSealedBytes($here)) {
			return false;
		}
		if ($msg->get('iem_content_sealed')) {
			if ($msg->get('iem_raw_sealed')) {
				self::updateColumns($message_id, array('iem_raw_sealed' => false));
				return true;
			}
			return false;
		}
		// In the file store, a file here that is the message whole and was written
		// after the offload is the lowering's: one that waits for the backups is older.
		if ($driver === 'inline' ? self::isSealedBytes($inline)
				: $driver === 'cloud' && $msg->isOpenedRaw($here)
					&& RawMessageStore::writtenSince($path, (string)$msg->get('iem_raw_sync_last_attempt'))) {
			return $msg->loweredRaw() !== null;
		}
		return false;
	}

	/**
	 * rightRawRow() over every message that may need it, and the attachments a
	 * stopped lowering opened said on their messages (markLoweringBegun()), so
	 * that none waits until somebody reads it. $ids narrows it to those messages.
	 * Returns how many rows it put right.
	 */
	public static function rightStoppedLowerings(?array $ids = null): int {
		$only = $ids === null ? '' : ' AND m.iem_inbound_email_message_id IN (' . (implode(',', array_map('intval', $ids)) ?: '0') . ')';
		$db = DbConnector::get_instance()->get_db_link();
		$righted = 0;
		// The file's place is worked out here as RawMessageStore::keyFor() does, so
		// that a message with none costs no more than the look.
		$q = $db->query("SELECT m.iem_inbound_email_message_id AS id,
				'mailbox/' || to_char(COALESCE(m.iem_received_time, now()), 'YYYY/MM') || '/' || m.iem_inbound_email_message_id || '.eml' AS file
			FROM iem_inbound_email_messages m
			WHERE m.iem_pending_parse = false
			  AND ((m.iem_content_sealed = true AND m.iem_raw_sealed = true)
			       OR (m.iem_content_sealed = false AND (m.iem_raw_storage_driver = 'cloud'
			           OR (COALESCE(m.iem_raw_storage_driver, 'inline') = 'inline' AND m.iem_raw_message <> ''))))" . $only);
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			try {
				if (is_file(RawMessageStore::localPathForKey((string)$row['file'])) && self::rightRawRow(intval($row['id']))) {
					$righted++;
				}
			} catch (\Throwable $e) {
				error_log('rightStoppedLowerings: message ' . $row['id'] . ' is left as it is: ' . $e->getMessage());
			}
		}
		$q = $db->query("SELECT m.iem_inbound_email_message_id AS id, f.fil_file_id
			FROM ima_inbound_message_attachments t
			JOIN iem_inbound_email_messages m ON m.iem_inbound_email_message_id = t.ima_iem_inbound_email_message_id
			JOIN fil_files f ON f.fil_file_id = t.ima_fil_file_id
			JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id
			WHERE t.ima_is_sealed = true AND f.fil_content_sealed = false AND b.fbb_size_bytes = t.ima_size_bytes
			  AND m.iem_content_sealed = true AND m.iem_unseal_attempt_time IS NULL AND NOT " . self::mailKeySql('m.iem_sealed_key') . $only);
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			try {
				$bytes = (new File(intval($row['fil_file_id']), TRUE))->read_bytes('original');
				if ($bytes !== null && !self::isSealedBytes($bytes)) {
					self::markLoweringBegun(intval($row['id']));
					$righted++;
				}
			} catch (\Throwable $e) {
				error_log('rightStoppedLowerings: message ' . $row['id'] . ' is left as it is: ' . $e->getMessage());
			}
		}
		return $righted;
	}

	/**
	 * One decoded MIME part of the stored raw: ['content','type','filename'].
	 * For stored-raw drivers (inline/local/cloud) it MIME-parses the raw and
	 * extracts the section. Returns null when the raw is unavailable or the part
	 * is gone. 'remote' is NOT handled here — its parts come from the source
	 * mailbox via ImapIngestor::fetchPart(); the caller routes 'remote'
	 * separately (the dispatch is unified on iem_raw_storage_driver).
	 */
	function getRawMimePart(string $section): ?array {
		$driver = (string)$this->get('iem_raw_storage_driver') ?: 'inline';
		if ($driver === 'remote') {
			return null;
		}
		// local parses from the file's bytes, cloud from a pulled-then-unlinked
		// temp, inline from the column — all surfaced as a string by the accessor.
		$raw = $this->getRawMessage();
		if ($raw === null || $raw === '') {
			return null;
		}

		try {
			$message = MimeParse::parseMessage($raw);
			$part = $message->getPart($section);
			if ($part === null) {
				return null;
			}
			return array(
				'content'  => (string)$part->getContents(),
				'type'     => (string)$part->getType(),
				'filename' => $part->getName() ?: null,
			);
		} catch (Throwable $e) {
			error_log('InboundEmailMessage::getRawMimePart parse failed (id=' . $this->key
				. ', section=' . $section . '): ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * Hard delete: reclaim the message's attachment bytes before the row goes.
	 * Under the lean-record model those bytes are file-backed attachment Files
	 * (specs/implemented/inbound_email_attachment_storage.md); on the fallback path they are
	 * inside the stored raw object (local file or private-store object). Both are
	 * reclaimed here — the single reclaim path, no separate orphan sweep. Soft
	 * delete leaves everything in place (the row is recoverable). The ima_
	 * manifest itself cascades via $foreign_key_actions.
	 */
	function permanent_delete($debug = false) {
		// File-backed attachments: delete each linked File (bytes live only there).
		// Collect BEFORE the manifest rows cascade away in parent::permanent_delete().
		try {
			require_once(PathHelper::getIncludePath('data/files_class.php'));
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_message_attachments_class.php'));
			$manifest = new MultiInboundMessageAttachment(array('message_id' => intval($this->key), 'file_backed' => true));
			$manifest->load();
			foreach ($manifest as $att) {
				$fil_id = intval($att->get('ima_fil_file_id'));
				if ($fil_id > 0) {
					$file = new File($fil_id, TRUE);
					if ($file->key) {
						try { $file->permanent_delete(); }
						catch (Throwable $e) {
							error_log('InboundEmailMessage: attachment File reclaim on purge failed (fil=' . $fil_id
								. ', id=' . $this->key . '): ' . $e->getMessage());
						}
					}
				}
			}
		} catch (Throwable $e) {
			error_log('InboundEmailMessage: attachment File reclaim enumeration failed (id=' . $this->key
				. '): ' . $e->getMessage());
		}

		// A message whose row holds a sealed copy may have an opened one, a file,
		// that a lowering left: it goes too.
		if (self::isSealedBytes((string)$this->get('iem_raw_message'))) {
			$here = array('driver' => 'local', 'key' => RawMessageStore::keyFor(intval($this->key)));
			if (is_file(RawMessageStore::localPathForKey($here['key']))) {
				RawMessageStore::delete($here, (int)$this->key);
			}
		}

		// Fallback path: reclaim the stored raw object if one was persisted.
		$driver = (string)$this->get('iem_raw_storage_driver');
		if ($driver === 'local' || $driver === 'cloud') {
			try {
				require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RawMessageStore.php'));
				RawMessageStore::delete(RawMessageStore::descriptorOf($this), (int)$this->key);
			} catch (Throwable $e) {
				// Best-effort: never let a reclaim failure block the row delete.
				error_log('InboundEmailMessage: raw object reclaim on purge failed (id=' . $this->key
					. '): ' . $e->getMessage());
			}
		}
		return parent::permanent_delete($debug);
	}

	/**
	 * Create and persist a stored inbound message in one call.
	 *
	 * Returns the saved InboundEmailMessage. The caller is responsible for
	 * detecting unique-violation retries (SQLSTATE 23505) — when dedup
	 * fires, the underlying save() throws and the caller swallows it as
	 * "already stored, retry succeeded."
	 */
	static function CreateEntry(array $row): InboundEmailMessage {
		$msg = new InboundEmailMessage(NULL);
		foreach ($row as $field => $value) {
			$msg->set($field, $value);
		}
		$msg->save();
		return $msg;
	}

	/**
	 * Write content columns onto an existing message, sealing whichever of them
	 * are $sealed_fields when the row itself is sealed.
	 *
	 * This is the ONLY correct way for a later consumer — the AI triage and
	 * security-scan jobs, anything that annotates a message after ingest — to
	 * store derived content on a message it has read.
	 *
	 * The two wrong ways it exists to replace:
	 *
	 *  - `save()`, which rebuilds every column from get() and therefore writes
	 *    DECRYPTED sender/subject/bodies back into the sealed columns while
	 *    iem_content_sealed stays true. That is a leak and a corruption at once:
	 *    every later read AEAD-opens plaintext and throws 'malformed AEAD blob'.
	 *  - `updateColumns()` with a raw value for a sealed field, which stores
	 *    plaintext in a column every reader will try to decrypt.
	 *
	 * A row that is not sealed takes the values as-is, so a standard mailbox is
	 * unaffected. Sealing reuses the row's existing DEK, so the values sit under
	 * the same key as the body they describe, and the caller must hold the
	 * owner's unlock window — which any consumer that just READ the message
	 * necessarily does.
	 *
	 * @param array $columns column name => plaintext value
	 * @throws VaultLockedException when the row is sealed and no window is open
	 */
	public static function updateContentColumns(int $message_id, array $columns): void {
		if ($message_id <= 0 || empty($columns)) {
			return;
		}

		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			'SELECT iem_content_sealed, iem_sealed_key, iem_sealed_owner_user_id,
			        iem_iea_inbound_email_alias_id
			 FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?'
		);
		$q->execute(array($message_id));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if ($row === false) {
			return;
		}

		$sealed = !empty($row['iem_content_sealed']) && $row['iem_content_sealed'] !== 'f'
			&& !empty($row['iem_sealed_key']);

		if ($sealed) {
			$owner_id = self::sealedOwnerUserId(
				$row['iem_sealed_owner_user_id'] ?? null,
				$row['iem_iea_inbound_email_alias_id'] ?? null
			);
			if ($owner_id === null) {
				require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
				throw new VaultLockedException();
			}
			$crypto = self::openMessageDekCrypto($owner_id, (string)$row['iem_sealed_key']);
			foreach ($columns as $col => $value) {
				if (!in_array($col, static::$sealed_fields, true)) continue;
				$columns[$col] = $crypto['crypto']->sealField(
					(string)$value, $crypto['dek'], self::sealAd($message_id, $col)
				);
			}
		}

		self::updateColumns($message_id, $columns);
	}

	// Targeted column writes (pending-parse clear, spool-id stamp, spam verdict,
	// trash stamp) go through SystemBase::updateColumns() — sealed-mailbox ingest
	// writes columns behind the model's back (sealAndPersistContent /
	// persistRawAndManifest UPDATE by id), so a full save() from a stale
	// in-memory object would clobber the sealed sender/subject/body/key/raw-
	// storage descriptor with empty values.

	/** What a stopped RawMessageStore::write() left beside the original copies. */
	public static function purgeStoppedWrites(): array {
		$gone = LibraryFunctions::purge_stopped_writes(RawMessageStore::localBase() . 'mailbox');
		return array('removed' => $gone, 'message' => $gone ? $gone . ' part-file(s)' : '');
	}

	/** Backlog cap per run, so a long-neglected Trash drains over several runs. */
	const PURGE_MAX_PER_RUN = 500;

	/**
	 * Permanently delete mail that has sat in Trash past the retention window.
	 *
	 * Trashing is column-driven (iem_delete_time); this is the only thing that
	 * ever makes it final. Selection only — purgeSelected() does the reclaiming.
	 *
	 * Sealed mailboxes purge locked: permanent_delete() works on columns and
	 * storage keys, never on plaintext, so a relay-sealed mailbox needs no vault
	 * window here.
	 *
	 * @param int $days  Retention window from the setting
	 * @return array     removed, message
	 */
	public static function purgeExpiredTrash($days) {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			"SELECT iem_inbound_email_message_id AS id, iem_iea_inbound_email_alias_id AS alias_id
			   FROM iem_inbound_email_messages
			  WHERE iem_delete_time IS NOT NULL
			    AND iem_delete_time < now() - (INTERVAL '1 day' * :days)
			  ORDER BY iem_delete_time ASC
			  LIMIT :cap");
		$stmt->bindValue(':days', (int)$days, PDO::PARAM_INT);
		$stmt->bindValue(':cap', self::PURGE_MAX_PER_RUN, PDO::PARAM_INT);
		$stmt->execute();
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		if (!count($rows)) {
			return array('removed' => 0, 'ids' => array(), 'message' => 'no mail past the ' . (int)$days . '-day window');
		}

		return self::purgeSelected($rows, 'purgeExpiredTrash');
	}

	/**
	 * Permanently delete stored mail that arrived for an address no alias
	 * claims, once it is past the retention window.
	 *
	 * A domain set to store unmatched mail keeps every message sent to every
	 * address nobody defined — mistyped locals, addresses retired years ago, and
	 * whatever a spam run guesses. Nothing else ever removes those: they sit in
	 * no member's mailbox, so no member trashes them, and the Trash window above
	 * only ever sees a row somebody threw away. Without this the pile is
	 * unbounded on every deployment that stores unmatched mail at all.
	 *
	 * Deliberately not filtered on read state. Unmatched mail is unread by
	 * definition — nobody was addressed by it — so treating unread as "still
	 * wanted" would exempt the entire category and leave the window doing
	 * nothing.
	 *
	 * Three exclusions, each load-bearing:
	 *  - already trashed rows belong to the Trash window, which has its own
	 *    setting and its own clock; sweeping them here would apply this window
	 *    to a decision a member already made.
	 *  - outbound rows can also carry a NULL alias (a compose that belongs to a
	 *    member, not to a mailbox). This window is about mail that ARRIVED.
	 *  - pending-parse rows have not been routed yet: their content is sealed
	 *    until the owner unlocks, and the deferred parse can still assign an
	 *    alias. Purging one would delete mail on the way to a real mailbox.
	 *
	 * @param int $days  Retention window from the setting
	 * @return array     removed, message
	 */
	public static function purgeExpiredUnmatched($days) {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			"SELECT iem_inbound_email_message_id AS id, iem_iea_inbound_email_alias_id AS alias_id
			   FROM iem_inbound_email_messages
			  WHERE iem_iea_inbound_email_alias_id IS NULL
			    AND iem_delete_time IS NULL
			    AND iem_direction = 'inbound'
			    AND iem_pending_parse = false
			    AND iem_received_time < now() - (INTERVAL '1 day' * :days)
			  ORDER BY iem_received_time ASC
			  LIMIT :cap");
		$stmt->bindValue(':days', (int)$days, PDO::PARAM_INT);
		$stmt->bindValue(':cap', self::PURGE_MAX_PER_RUN, PDO::PARAM_INT);
		$stmt->execute();
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		if (!count($rows)) {
			return array('removed' => 0, 'ids' => array(), 'message' => 'no unmatched mail past the ' . (int)$days . '-day window');
		}

		return self::purgeSelected($rows, 'purgeExpiredUnmatched');
	}

	/**
	 * Permanently delete a selected batch, row by row, and describe what went.
	 *
	 * Shared by both retention windows because the reclamation is the same
	 * question whichever window chose the row: permanent_delete() per row so the
	 * attachment Files and stored raw object go with it, one failure never
	 * stranding the rest of the backlog, and the per-run cap reported so a
	 * neglected backlog visibly drains over several runs rather than looking
	 * stuck.
	 *
	 * @param array  $rows    id + alias_id, already filtered by the caller
	 * @param string $context the calling window, for the error log
	 * @return array          removed, ids (the message ids that went), message
	 */
	private static function purgeSelected(array $rows, string $context) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxIndex.php'));

		$purged = 0;
		$purged_ids = array();
		$failed = 0;
		foreach ($rows as $row) {
			$id = (int)$row['id'];
			$alias_id = (int)$row['alias_id'];
			try {
				// Queued BEFORE the row goes — the refold pass re-inserts only if
				// the message still exists, so a purged id drops out of the
				// owner's sealed search index at their next fold. Unmatched mail
				// has no alias and so is in no index to correct.
				if ($alias_id > 0) {
					MailboxIndex::enqueueRefold($alias_id, $id);
				}
				$message = new self($id, TRUE);
				if (!$message->key) {
					continue;
				}
				$message->permanent_delete();
				$purged++;
				$purged_ids[] = $id;
			} catch (Throwable $e) {
				// One unreclaimable message must not strand the rest of the backlog.
				$failed++;
				error_log('InboundEmailMessage::' . $context . ': failed for message ' . $id . ': ' . $e->getMessage());
			}
		}

		self::endFinishedDrains();

		$message = $purged . ' message(s)';
		if (count($rows) >= self::PURGE_MAX_PER_RUN) {
			$message .= ' (hit the ' . self::PURGE_MAX_PER_RUN . '-per-run cap; the rest drains next run)';
		}
		if ($failed) {
			$message .= '; ' . $failed . ' failed (see the error log)';
		}
		return array('removed' => $purged, 'ids' => $purged_ids, 'message' => $message);
	}

	/**
	 * The bare lowercase address the message says it is from, parsed out of
	 * iem_sender ("Name" <addr>), or '' when it cannot be read — an unparseable
	 * sender, or a sealed row while the vault is locked. Never throws.
	 */
	public function senderAddress(): string {
		try {
			$parsed = MailboxContacts::parseAddress((string)$this->get('iem_sender'));
		} catch (\Throwable $e) {
			return '';
		}
		return $parsed === null ? '' : $parsed[0];
	}

	/**
	 * Did the sending domain vouch for this message's From address? One rule for
	 * every handler, built on the verdicts the router recorded at ingest
	 * (iem_dmarc_result, iem_dkim_result, iem_spf_result):
	 *
	 *   - DMARC pass; or, because some providers report no DMARC verdict,
	 *   - DKIM pass whose signing domain (d=) is the From domain, or
	 *   - SPF pass whose envelope domain (Return-Path) is the From domain.
	 *
	 * The aligned domain is read from the verifying server's own
	 * Authentication-Results line when the verdict came from one (our milter or the
	 * relay's): a forged DKIM-Signature header naming the victim's domain beside a
	 * valid one for another cannot pass that way. Where the provider gave only a
	 * verdict (Mailgun and the like), the DKIM-Signature and Return-Path headers
	 * stand in.
	 *
	 * False for anything it cannot establish: unverified mail, a sealed row, no From.
	 */
	public function senderAttested(): bool {
		$address = $this->senderAddress();
		$at = strrpos($address, '@');
		if ($at === false) {
			return false;
		}
		$from_domain = substr($address, $at + 1);

		if (strtolower(trim((string)$this->get('iem_dmarc_result'))) === 'pass') {
			return true;
		}

		$headers = (string)$this->get('iem_raw_headers');
		$dkim_pass = strtolower(trim((string)$this->get('iem_dkim_result'))) === 'pass';
		$spf_pass = strtolower(trim((string)$this->get('iem_spf_result'))) === 'pass';
		if (!$dkim_pass && !$spf_pass) {
			return false;
		}
		$domainOf = function (?string $v): string {
			$v = strtolower(trim((string)$v));
			$a = strrpos($v, '@');
			return $a === false ? $v : substr($v, $a + 1);
		};

		$source = strtolower(trim((string)$this->get('iem_auth_source')));
		$trusted_line = null;
		if (in_array($source, array('milter', 'relay'), true) && $headers !== '') {
			$authserv = strtolower(trim((string)Globalvars::get_instance()->get_setting('mailbox_mail_hostname')));
			$trusted_line = AuthenticationResults::fromMessage($headers, $authserv);
		}

		if ($trusted_line !== null) {
			return in_array($from_domain, $trusted_line->passedDomains(), true);
		}
		if ($dkim_pass) {
			foreach (AuthenticationResults::extractHeaders($headers, 'dkim-signature') as $sig) {
				if (preg_match('/(?:^|[;\s])d\s*=\s*([^;\s]+)/i', $sig, $m) && strtolower(trim($m[1])) === $from_domain) {
					return true;
				}
			}
		}
		if ($spf_pass) {
			foreach (AuthenticationResults::extractHeaders($headers, 'return-path') as $rp) {
				$parsed = MailboxContacts::parseAddress(trim($rp));
				if ($parsed !== null && $domainOf($parsed[0]) === $from_domain) {
					return true;
				}
			}
		}
		return false;
	}
}

class MultiInboundEmailMessage extends SystemMultiBase {
	protected static $model_class = 'InboundEmailMessage';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['domain_id'])) {
			$filters['iem_ied_inbound_email_domain_id'] = [$this->options['domain_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['alias_id'])) {
			$filters['iem_iea_inbound_email_alias_id'] = [$this->options['alias_id'], PDO::PARAM_INT];
		}

		// IN-list of alias ids — the Mailbox Reader's scope (the set of mailboxes
		// the viewer may see) is fed in here. An empty list matches nothing.
		if (isset($this->options['alias_ids'])) {
			$ids = array();
			foreach ((array)$this->options['alias_ids'] as $id) {
				$ids[] = intval($id);
			}
			$filters['iem_iea_inbound_email_alias_id'] = SqlCondition::bind('IN (?)', $ids);
		}

		// IN-list of domain ids.
		if (isset($this->options['domain_ids'])) {
			$ids = array();
			foreach ((array)$this->options['domain_ids'] as $id) {
				$ids[] = intval($id);
			}
			$filters['iem_ied_inbound_email_domain_id'] = SqlCondition::bind('IN (?)', $ids);
		}


		if (isset($this->options['thread_key'])) {
			$filters['iem_thread_key'] = [$this->options['thread_key'], PDO::PARAM_STR];
		}

		// subject/body/sender ILIKE search removed (specs/implemented/
		// inbound_email_encryption_at_rest.md § 4.5) — those columns hold
		// ciphertext once sealed and can never be scanned in SQL. Full-text
		// search is MailboxIndex's FTS5 id-whitelist (plugins/mailbox/includes/
		// MailboxIndex.php), joined into MailboxService::listThreads() instead.

		if (isset($this->options['is_read'])) {
			$filters['iem_is_read'] = $this->options['is_read'] ? '= true' : '= false';
		}

		if (isset($this->options['is_starred'])) {
			$filters['iem_is_starred'] = $this->options['is_starred'] ? '= true' : '= false';
		}

		if (isset($this->options['recipient']) && $this->options['recipient'] !== '') {
			$term = '%' . str_replace(array('%', '_'), array('\\%', '\\_'), $this->options['recipient']) . '%';
			$filters['iem_recipient'] = SqlCondition::bind('ILIKE ?', $term);
		}

		if (isset($this->options['message_id_header'])) {
			$filters['iem_message_id_header'] = [$this->options['message_id_header'], PDO::PARAM_STR];
		}

		if (isset($this->options['direction'])) {
			$filters['iem_direction'] = [$this->options['direction'], PDO::PARAM_STR];
		}

		// Everything one archive import brought in — what Undo reverses.
		if (isset($this->options['import_run_id'])) {
			$filters['iem_mir_mail_import_run_id'] = [$this->options['import_run_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['received_since'])) {
			$filters['iem_received_time'] = SqlCondition::bind('>= ?', (string)$this->options['received_since']);
		}


		// Spam disposition (specs/inbound_email_spam_filtering.md).
		if (isset($this->options['spam_verdict'])) {
			$filters['iem_spam_verdict'] = [$this->options['spam_verdict'], PDO::PARAM_STR];
		}

		// not_spam: exclude judged-spam rows (NULL and 'ham' pass). The default
		// inbox view's hide-spam clause.
		if (!empty($this->options['not_spam'])) {
			$filters['iem_spam_verdict'] = "IS DISTINCT FROM 'spam'";
		}

		return $this->_get_resultsv2('iem_inbound_email_messages', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
