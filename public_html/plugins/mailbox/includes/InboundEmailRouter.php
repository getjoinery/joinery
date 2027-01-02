<?php
/**
 * InboundEmailRouter - Core inbound email routing logic.
 *
 * Parses raw email, looks up alias, reads authentication results, checks rate
 * limits, and either forwards or stores locally (or both, depending on the
 * alias / catch-all delivery mode). Handles SRS bounce processing.
 *
 * Forwarding relays through the selected outbound provider when that provider
 * implements RawMessageRelay (Mailgun, SMTP, SES) — reusing its credential, no
 * separate SMTP password. It uses a raw-SMTP relay (the forwarding-specific
 * mailbox_forwarding_smtp_* settings, else base smtp_*) for providers
 * without raw-MIME relay, or whenever an explicit forwarding-SMTP host override
 * is set. The path is chosen in resolveRelayProvider(). When the provider relay
 * is primary, destinations it fails are retried over the SMTP relay
 * (primary→fallback, like outbound EmailSender) — see relay().
 *
 * Authentication (SPF/DKIM/DMARC) verdicts are NOT computed here. They come
 * from one of two trusted sources, in precedence order (see readAuthResults):
 *   1. A webhook provider that verified the message upstream and delivered it
 *      over its authenticated path passes the verdicts in as $provider_auth.
 *   2. Otherwise they are read from the message's Authentication-Results header
 *      (stamped by the verifying MTA milters) via AuthenticationResults — the
 *      app trusts only a line carrying our own authserv-id.
 * When neither is present the message is recorded 'unverified'. SPF/DMARC are
 * structurally impossible to compute at this layer anyway (the connecting
 * client IP never reaches the pipe). See specs/inbound_dkim_verification_fix.md
 * and specs/inbound_mailgun_verification.md.
 *
 * The IMAP poller (ImapIngestor) is reference-backed and never parses a raw: it
 * already holds the decoded bodies + headers, so it calls storeExtracted() to
 * write a row with an empty iem_raw_message plus the IMAP locator columns. Dedup
 * (UNIQUE on iem_message_id_header, iem_recipient) is shared with the push path,
 * so re-fetching a message stores nothing new. See specs/inbound_imap_provider.md.
 *
 * A stored push message is a LEAN RECORD (specs/implemented/inbound_email_attachment_storage.md):
 * headers + decoded text bodies + the ima_ manifest, with each non-text MIME part
 * extracted at ingest into a private File (linked by ima_fil_file_id). The bytes live
 * in exactly one place — the File — so nothing is stored twice; the offload drain and
 * per-attachment encryption come for free from the File machinery. On the happy path
 * NO raw is retained (iem_raw_storage_driver stays 'inline' with an empty body). The
 * extraction is all-or-nothing per message: if any File write fails (disk full), the
 * message's Files are rolled back and it FALLS BACK to persisting the whole raw via
 * RawMessageStore (descriptor: driver='local' + key) with a section-pointer manifest —
 * today's storage shape — and a local-write failure falls back again to an inline
 * write. Ingest never aborts. The degradation chain is lean record → raw-to-disk →
 * inline-in-DB. IMAP ('remote') mail is untouched — its parts stay on the server and
 * are fetched on demand. See specs/inbound_raw_message_storage.md.
 *
 * Spam disposition (spam_learning_in_core.md): classifySpam() is the one
 * decision, an ordered list of steps where the first that answers wins — the auth
 * rule (DMARC fail; SPF and DKIM both failing where there is no DMARC), an rspamd
 * score at its own reject level, the user's relationship with the sender (a reply
 * to their mail, a contact, someone they write to, a sender they rescued), the
 * sender's teaching history, the deployment's Bayes corpus (SpamBayes), and last
 * the scanner signal that arrived with the message. spamDecision() gathers those
 * facts while the plaintext is in hand and records the deciding step on the row
 * (iem_spam_reason) beside the sender fingerprint and the meta tokens. A judged-spam
 * message is never relayed — the forward is suppressed (logged spam_held) while
 * forward_and_store still keeps a reviewable copy.
 *
 * The scanner signal (resolveContentSpam) is READ, never computed: the X-Spam
 * headers a relay's or this box's rspamd stamped (readSpamHeader), or a webhook
 * provider's own flag passed in as $provider_spam, tagged with who produced the
 * score so scales never mix. Nothing here talks to a scanner.
 *
 * Inbound filters (specs/implemented/inbound_email_filters.md): after a locally-received
 * message is persisted and its spam verdict set, storeMessage runs every in-scope operator
 * filter via InboundEmailFilter::runForMessage — one hook covering the Postfix and webhook
 * paths alike. Mail that did not just arrive is exempt: IMAP-polled feeds (which use
 * storeExtracted) and archive imports (which pass run_filters => false).
 * forwardStoredMessage() relays a copy for a filter's "Forward to" action, reusing the
 * alias-forward envelope rebuild + relay.
 *
 * Sender display names: iem_sender stores the From display name beside the address
 * ("Name" <addr>) so the reader can show who mail is from rather than a local part.
 * senderDisplayString() owns the decode-and-sanitize; the IMAP and archive paths get
 * the same shape from Horde's envelope.
 *
 * Byte custody (specs/mailbox_attachment_byte_custody.md): a dedup hit while
 * this path is HOLDING the message's real bytes hands them to the stored copy
 * when that copy is only a reference to a source mailbox — storeMessage's
 * dedup return adopts from the raw in hand, storeDirectMessage's from the
 * delivered parts. See AttachmentByteCustody.
 *
 * @version 1.78 - a From line names one address or none (MailAddressList::oneSender); a forward without one leaves from the site address
 *   and carries the line as X-Original-From; a DMARC pass counts only for the address shown (forShownSender())
 * @version 1.77 - a message that cannot be forwarded is stored in the mailbox it came for, logged `kept` with why;
 *   the domain's limit holds the catch-all's forwards too, and a limit of 0 is no limit
 * @version 1.76 - a message that cannot be taken apart at a bounded cost is stored with its text and itself as its one
 *   attachment (partsToStore()); what is read of a header block, a plain split and the types of files is bounded
 * @version 1.75 - an answer of 75 says why (whyLater()); a message whose text the database refuses is stored with cut
 *   text and its whole original; a message from a relay carries its spool id from its first moment (nowRouting())
 * @version 1.74 - a message is reported as stored only when it is: each step of keeping its attachments and its original
 *                is behind a savepoint, and the last of them throws
 * @version 1.73 - a mailbox that may not forward hands its mail to the one mailbox here it names that keeps it as safe
 * @version 1.72 - a forward or catch-all to a mailbox on this site is delivered here, as mail sent to it (deliverHere())
 * @version 1.71 - an SRS bounce notice is sent only for a delivery report, in fixed words, and only while SRS has its secret
 * @version 1.70 - a raw copy is written, or destroyed, together with what its row says of it (RawMessageStore::holding(), B565);
 *                one is whole only when its closing line is one, with no part after it, and one shorter than the message was
 *                ends there (B546); one that cannot be parsed is not used up either (B545)
 * @version 1.69 - describeRelay() says whether a failed forward is retried over SMTP (B616)
 * @version 1.68 - a raw copy that may be cut short is not used up: neither read for the attachments nor deleted
 *   (rawFallsShort()); a listed attachment that is not in a whole one stays listed when the list is written again (B499)
 * @version 1.67 - a listed attachment that is certainly not in its raw copy no longer keeps a sealed message waiting:
 *   it stays listed without a file, and the row says so (sealAttachmentsFromRaw(), B486)
 * @version 1.66 - a raw copy that will not go, in the file store as on disk, keeps its message waiting
 *   (destroyRawAfterBackfill()); one that was already gone is noted on the row; an empty attachment taken from a
 *   raw copy gets its own file
 * @version 1.65 - processDelivery(): one message a provider took for several addresses is routed to each, and a
 *   retry goes only to the ones still without a final answer
 * @version 1.64 - a forward rewrites From and Reply-To as whole header fields, its From name quoted or
 *   encoded; a rule's forward carries the message as it arrived, and the loop guard reads it; the
 *   level-change seal re-splits attachments; Reply-To crosses on Direct; a spam-held copy that
 *   cannot be stored is asked for again; an IMAP message is stored with its read and starred state
 * @version 1.63 - mail no mailbox answers is routed by InboundEmailDomain::unmatched_policy()
 * @version 1.62 - mail for a Fortress address no live mailbox answers is reported (held once the
 *   anchor refuses; specs/fortress_new_material_anchors.md section 4)
 * @version 1.61 - the delivery-failure notice is unrecorded: it carries the inbound message (specs/email_outbox.md)
 * @version 1.60 - a part is inline only when the HTML body shows it by cid: (InlineParts), whatever its
 *                Content-Disposition says; persistRawAndManifest() takes the body HTML, and Direct
 *                mail decides it from its own body rather than the sender's flag (B5)
 * @version 1.59 - parseEmail makes every header value text (MailHeaderText::block), so the routing log's
 *               From, the Message-ID and the thread key carry no raw Latin-1; those two cut between
 *               characters (B66)
 * @version 1.58 - the kept header block is UTF-8: a Latin-1 header line reads as Windows-1252, so its
 *               message is stored instead of failing the insert and deferring until it expired (B66)
 * @version 1.57 - a header keeps its raw UTF-8: Subject and names decode through MailHeaderText (B30)
 * @version 1.56 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.55 - a part inside an attached message (message/*, forward as attachment) is never this message's body: extractBodies() and enumerateNonTextParts() skip it as a body and still list it as a part
 * @version 1.54 - handler aliases: `base+tag` resolves to a handler alias and each newly stored message is handed to the plugin handler (handOver)
 * @version 1.53 - comments: a never_spam rule does not lift a message the From domain disowned
 * @version 1.52 - authFromRelayMeta() takes the policy from the line that gave the dmarc verdict; readAuthResults' provider branch passes it through (relay path)
 * @version 1.51 - the DMARC policy rides with the verdicts (readAuthResults, iem_dmarc_policy): a fail under p=none is not spam by the auth rule and is a dmarc_monitored_fail meta token for the corpus
 * @version 1.50 - a raw reset to inline forgets its file store and key; a stored raw is deleted by its row's descriptor
 * @version 1.49 - stores nothing at the site's disk allowance (DiskAllowance): the message is deferred
 *                 for retry on every path, the spam-held copy included, and the deferral logged once
 *                 a window like the store cap. MailboxStoreDeclined is the parent of every "try again
 *                 later" refusal (MailboxSealTargetMissing, MailboxAtDiskAllowance) its callers catch
 * @version 1.48 - forwards reach only destinations whose owner confirmed them (ForwardConfirmation);
 *   a mailbox or catch-all whose level does not offer forwarding stores instead; the catch-all
 *   forward is held as spam like the alias forward; logTransaction() keeps the ids it wrote for
 *   the relay pull's dedup (specs/relay_receive_only_forwarding.md)
 * @version 1.47 - the verdict order of spam_learning_in_core.md: classifySpam() decides from
 *   facts spamDecision() gathers (relationships, sender record, the Bayes corpus); the
 *   ingest re-scan through the rspamd controller and the contact elevation are gone
 * @version 1.46 - forwardStoredMessage() takes the raw an end-to-end message's device opened
 * @version 1.45 - storeRelayPending() takes a Fortress arrival the relay sealed to the
 *                browser-held key: the row keeps the relay's DEK as its own key
 * @version 1.44 - Fortress rows at ingest (storeMessage, storeDirectMessage): attachments
 *   seal in the browser format with nothing about the file in the clear, the
 *   search text / snippet / manifest are sealed beside the content, and a failed
 *   split defers instead of keeping a raw
 * @version 1.43 - Fortress: resolveSealTarget() loads the vault for the row's seal scope
 *   (the `mail` vault at Fortress); a sealing mailbox's log line carries the
 *   envelope address alone, never the From display name
 * @version 1.42 - storeExtracted clips header columns UTF-8-safely, carries
 *   iem_source_message_key, and lets a database error out as itself
 *   (specs/implemented/imap_client_hardening.md F5, F6)
 * @version 1.41.1 - comment wording: Private plus the relay-sealing and sending-lock add-ons
 * @version 1.41
 * @changelog 1.41 - relay() names the transport for the attempt row only when the
 *   relay is an EmailServiceProvider; RawMessageRelay promises no getKey(), and a
 *   bare relay (the forward-loop test's recorder) crashed the forward.
 * @changelog 1.40 - the address book elevates a sender past the CONTENT score on
 *   every ingest path (elevateForContact), never past the auth rule; the auth
 *   rule itself moves to InboundEmailMessage::authRuleSaysSpam() so the reader
 *   can ask it too (specs/mailbox_contact_spam_bypass.md).
 * @version 1.39
 * @changelog 1.39 - parsePendingMessage enqueues a search-index refold when it
 *   clears the pending state (specs/mailbox_search_incremental_fold.md): the
 *   index folds a pending row as a no-op, so the parsed content was never
 *   entering the index at all.
 * @version 1.38
 * @changelog 1.38 - push ingest retains the RFC822 header block in
 *   iem_raw_headers (specs/mailbox_show_original_coverage.md) — captured by
 *   rawHeaderBlock() in storeMessage and parsePendingMessage, sealed with the
 *   rest of the content on a sealing mailbox — so a lean record keeps the wire
 *   headers the discarded raw used to carry
 * @version 1.37
 * @changelog 1.37 - deliverability reports (DMARC aggregate, TLS-RPT, ARF) are
 *   detected and filed during ingest instead of delivered
 *   (specs/deliverability_report_ingest.md): processEmail intercepts before
 *   the alias branch, and parsePendingMessage intercepts at unlock — the
 *   relay-sealed path's first plaintext moment — removing the pending row
 *   once the report's derived rows are written
 * @version 1.37
 * @changelog 1.37 - forward loop guard (specs/security_inventory.md S14): every
 *   forward stamps Auto-Submitted: auto-forwarded beside X-Forwarded-By, and
 *   no forward path relays a message that already carries either marker or
 *   has crossed FORWARD_MAX_HOPS relays; the message is kept or dropped as
 *   its delivery mode says, never bounced (a bounce could loop too)
 * @version 1.37
 * @changelog 1.37 - a routing-log line names the message row it stored and
 *   carries the subject (plaintext mailboxes only); a forward records a send
 *   attempt on the stored message it relayed, so the message timeline can show
 *   how it was routed and where it went (specs/mailbox_message_timeline.md A1/A2)
 * @version 1.37
 * @changelog 1.37 - a domain is routed only when is_authoritative() (never an IMAP-feed anchor such as
 *   gmail.com); an SRS bounce address with SRS off is dropped and logged, as the relay pull
 *   consumer drops it, and postmaster on a domain that refuses unmatched mail is accepted and
 *   (unless it carried a report, filed before this) dropped: the SMTP-time recipient lookup
 *   accepts both, so neither may be refused after acceptance, which would bounce
 * @version 1.36
 * @changelog 1.36 - every raw MIME parse goes through MimeParse (a message
 *   quoting its own boundary mid-line hangs Horde's parser; observed pinning
 *   the import cron worker for 8 hours), and toUtf8 delegates to the shared
 *   DocumentText ladder so a sender-declared charset PHP does not recognise
 *   degrades the conversion instead of failing the whole message
 * @version 1.35
 * @changelog 1.35 - the spam-held store path defers (75) on a seal-target
 *   refusal like every other path, instead of reporting delivery for a message
 *   no row holds
 * @version 1.34
 * @changelog 1.34 - one resolveSealTarget() decides sealing for every ingest path:
 *   the posture is the mailbox's, IMAP-polled mail seals like pushed mail, and a
 *   sealing mailbox with no key DECLINES the message instead of writing plaintext
 * @version 1.33
 * @changelog 1.33 - a database-raised unique violation in storeExtracted() now
 *   throws InboundStoreCollisionException instead of being reported as a dedup:
 *   it aborts the enclosing Postgres transaction, so a caller storing a message
 *   and its manifest as one unit has to roll back and retry, not carry on
 *   (D1, specs/mail_import_loss_proof.md). duplicateMessageId() made public so
 *   the archive importer can name the row it collided with.
 */

require_once(PathHelper::getIncludePath('includes/DnsResolver.php'));
require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_logs_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_message_attachments_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RawMessageStore.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/AuthenticationResults.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/SRSRewriter.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // declares VaultLockedException

/**
 * A store lost the race for a (Message-ID, recipient) that another process
 * inserted first, and the database — not the pre-validate SELECT — raised it.
 *
 * It exists because that distinction is not cosmetic: a database-raised unique
 * violation aborts the enclosing Postgres transaction, so a caller storing a
 * message and its attachments as one unit cannot recover inline. Catching this
 * means "roll this message back and let it be retried", never "carry on".
 */
class InboundStoreCollisionException extends RuntimeException {}

/**
 * A store declined for now, for a reason the message did not cause and a
 * later attempt may not meet: every caller treats it as "try again later"
 * (Postfix tempfails, the webhook answers non-2xx, the IMAP feed leaves the
 * message on the source, a Direct sender keeps it, an import holds the entry).
 */
class MailboxStoreDeclined extends RuntimeException {}

/**
 * This site is at its disk allowance on a shared host (DiskAllowance): no new
 * message row is written until room is made (specs/multi_tenant_docker_hosts.md
 * WP4). Thrown by InboundEmailMessage::save() for a new row, the one write
 * every way mail arrives shares.
 */
class MailboxAtDiskAllowance extends MailboxStoreDeclined {}

/**
 * A mailbox that seals content could not produce a key to seal to
 * (specs/mailbox_connect_flow.md § E).
 *
 * Storing the message in plaintext would be the worst option available: it
 * breaks the mailbox's one promise and hides that it did, and the read path
 * dispatches on the row's own iem_content_sealed column, so a row that lands in
 * plaintext renders in plaintext forever. So the store is DECLINED instead, and
 * declining always means "try again later", never a bounce — every ingress
 * treats this as transient (Postfix tempfails, the webhook answers non-2xx, the
 * IMAP feed leaves the message on the source, a Direct sender keeps it). Once
 * the mailbox is repaired the held mail flows in on its own.
 *
 * With the grant invariant in InboundEmailMailboxGrant::sync_for_alias() this is
 * unreachable through every grant-writing door that exists; it is the backstop
 * that makes a future bypass — or a vault that fails to load at delivery time —
 * loud and recoverable instead of a silent leak.
 */
class MailboxSealTargetMissing extends MailboxStoreDeclined {}

/** Mail for a Fortress address no live mailbox answers: held, as a missing seal target is. */
class MailboxFortressAddressHeld extends MailboxSealTargetMissing {}


class InboundEmailRouter {

	// Content-spam header contract (specs/inbound_email_content_spam_filtering.md).
	// rspamd's milter_headers module stamps these on the Postfix path and
	// readSpamHeader() parses the same names — this is the single place the name is
	// pinned. The rspamd config in provisioning/rspamd_stateless.sh stamps the
	// IDENTICAL names; keep the two in step. SPAM_FLAG_HEADER is the binary flag ('X-Spam: Yes').
	// The numeric score is read from SPAM_SCORE_HEADER when present (SpamAssassin-style
	// 'X-Spam-Score'), else from the 'score=' field of SPAM_STATUS_HEADER (rspamd's
	// native 'X-Spam-Status: Yes, score=N').
	const SPAM_FLAG_HEADER   = 'X-Spam';
	const SPAM_SCORE_HEADER  = 'X-Spam-Score';
	const SPAM_STATUS_HEADER = 'X-Spam-Status';

	// rspamd's own reject level. A score this high is spam whatever else is known
	// about the sender (classifySpam step 2) — only for a score rspamd produced,
	// never a webhook provider's scale.
	const SCANNER_FLOOR = 15.0;

	// The burst meta token: one envelope sender reaching this many of the
	// deployment's mailboxes within BURST_WINDOW_MINUTES.
	const BURST_ALIASES = 5;
	const BURST_WINDOW_MINUTES = 10;

	// The note a stored message's log line carries when its mailbox or catch-all
	// forwards but its level does not offer forwarding.
	const FORWARD_NOT_OFFERED = 'kept here, not forwarded: forwarding is not offered at this protection level';

	private $settings;

	/** @var int[] routing-log ids written since the last takeLoggedIds() */
	private $logged_ids = array();

	/**
	 * @var string[] the addresses the message being routed is passing through,
	 * innermost last, while deliverHere() hands it to mailboxes on this site
	 */
	private $route = array();

	/** @var array{site:bool,reason:string} why the last message is to be tried again later */
	private $why_later = array('site' => true, 'reason' => '');

	/** @var string|null the relay's spool id of the message being routed */
	private $spool_id = null;

	/** What a part of a message keeps of its text when the database refuses the whole, in characters. */
	const CUT_TEXT_CHARS = 60000;

	/** How much of a header block is read into names and values. */
	const HEADER_BYTES = 1048576;

	/** The attachment that holds the whole of a message MimeParse refuses: its name, and its part number. */
	const WHOLE_MESSAGE_NAME = 'original-message.eml';
	const WHOLE_MESSAGE_PART = 'original';

	/** A message with more attachments than this is not taken apart: each one costs some 10 ms and a file. */
	const MAX_FILES = 250;

	/** Of one message, so many attachments have their type asked of libmagic (16 ms each); the rest are unknown bytes. */
	const TYPES_ASKED = 50;

	// The note a log line carries when a forward's every mailbox on this site
	// already had the message on this route.
	const HERE_LOOP = 'Forward loop guard: already delivered on this route';

	function __construct() {
		$this->settings = Globalvars::get_instance();
	}

	/**
	 * Why the last message got the answer 75. 'site': this site cannot take it
	 * now (an hourly limit, a full disk, no key to seal to, a database that is
	 * away), and the same message will do later. Otherwise the message itself
	 * failed, and may fail again.
	 *
	 * @return array{site:bool,reason:string}
	 */
	public function whyLater(): array {
		return $this->why_later;
	}

	/** Answer 75, and say why. */
	private function later(bool $site, string $reason): int {
		$this->why_later = array('site' => $site, 'reason' => $reason);
		return 75;
	}

	/** Answer 75 for an error, which says itself whose it is. */
	private function laterFor(\Throwable $e): int {
		// Connection lost; a deadlock; out of room, memory or connections; a lock not free; stopped; a disk or system error.
		return $this->later($e instanceof MailboxStoreDeclined
			|| in_array(substr(self::sqlState($e), 0, 2), array('08', '40', '53', '55', '57', '58'), true), $e->getMessage());
	}

	/** The SQLSTATE of a database error, however it was wrapped, or ''. */
	private static function sqlState(\Throwable $e): string {
		$state = '';
		for (; $e !== null; $e = $e->getPrevious()) {
			if ($e instanceof PDOException) {
				$state = (string)($e->errorInfo[0] ?? $e->getCode());
			}
		}
		return $state;
	}

	/**
	 * The message routed next came from a relay as this spool entry; null when
	 * it is done. A message stored as it is, for the address it was sent to,
	 * carries the id from its first moment, so that the relay's entry is
	 * recognised when the program dies before it said so, also without a
	 * Message-ID.
	 */
	public function nowRouting(?string $spool_id): void {
		$this->spool_id = $spool_id;
		if ($spool_id !== null) {
			$this->why_later = array('site' => true, 'reason' => ''); // the last one's is read after it is done
		}
	}

	/**
	 * Route a message a webhook provider handed over to every address it is for.
	 *
	 * A provider has one answer for the whole delivery, so one address that must
	 * be tried again (75) has the provider hand all of it over again. Each address
	 * that took the message is recorded under the delivery's id and left out of
	 * that retry: the stored row's own check does not know a message without a
	 * Message-ID, and a forward has none.
	 *
	 * @param string   $raw_email     Raw email content
	 * @param string[] $recipients    Envelope recipients, each once
	 * @param array|null $provider_auth see processEmail()
	 * @param array|null $provider_spam see processEmail()
	 * @param string   $delivery_id   What is the same on every retry of this delivery,
	 *                                or '' when the provider names nothing
	 * @return int 75 when any address asks for a retry; else 0 when any address
	 *             took the message; else 67
	 */
	public function processDelivery(string $raw_email, array $recipients, $provider_auth = null, $provider_spam = null, string $delivery_id = ''): int {
		$codes = array();
		foreach ($recipients as $recipient) {
			$mark = $delivery_id === '' ? '' : hash('sha256', $delivery_id . "\n" . $recipient);
			if ($mark !== '' && !RequestLogger::rate_limit_state('mailbox_inbound_once', 1, 2 * 86400, true, null, $mark)['allowed']) {
				$codes[] = 0;
				continue;
			}
			try {
				$code = $this->processEmail($raw_email, $recipient, $provider_auth, $provider_spam);
			} catch (\Throwable $e) {
				// One address's failure is not the others': they are still tried.
				error_log('InboundEmailRouter: routing one of ' . count($recipients) . ' recipients failed: ' . $e->getMessage());
				$code = $this->laterFor($e);
			}
			if ($mark !== '' && $code === 0) {
				RequestLogger::log('mailbox_inbound_once', 'recipient', true, array('key' => $mark));
			}
			$codes[] = $code;
		}
		if (in_array(75, $codes, true)) {
			return 75;
		}
		return in_array(0, $codes, true) ? 0 : 67;
	}

	/**
	 * Deliver a message here to destinations the caller found to be mailboxes
	 * on this site (InboundEmailAlias::is_here()), as if it had been sent to
	 * each: it is
	 * routed again for that address, by that mailbox's own mode, level,
	 * filters, spam rules and contacts, with the verdicts it arrived with
	 * (specs/mailbox_forward_here.md).
	 *
	 * The arriving address goes on $route first, and a destination already on
	 * it is left out, so a mailbox never delivers to itself, a loop ends, and a
	 * chain (a to b to c) still arrives. processDelivery() marks each address
	 * that took the message under one id for the message, so a retry delivers
	 * only to the ones that did not.
	 *
	 * @param string   $envelope_recipient the address the message is passing through
	 * @param string[] $destinations       destinations that are mailboxes here. Not asked again: one
	 *                                     switched off since then answers 67, and the retry forwards it
	 *                                     as an outside address
	 * @return array{0:int,1:string[]} 75 when it must be tried again later, else 0;
	 *         and the addresses it was delivered to (empty when every one was already on the route)
	 */
	private function deliverHere(string $raw_email, string $envelope_recipient, array $destinations, $provider_auth, $provider_spam): array {
		$this->route[] = strtolower($envelope_recipient);
		try {
			$here = array();
			foreach ($destinations as $dest) {
				$dest = strtolower(trim((string)$dest));
				if ($dest !== '' && !in_array($dest, $this->route, true) && !in_array($dest, $here, true)) {
					$here[] = $dest;
				}
			}
			if (!$here) {
				return array(0, array());
			}
			$code = $this->processDelivery($raw_email, $here, $provider_auth, $provider_spam,
				'here:' . hash('sha256', $raw_email));
			// A 67 comes only when a mailbox was switched off since is_here()
			// answered: the retry then takes the ordinary forward path.
			return array($code === 0 ? 0 : 75, $here);
		} finally {
			array_pop($this->route);
		}
	}

	/**
	 * Process a raw email from stdin.
	 *
	 * @param string $raw_email          Raw email content from Postfix
	 * @param string $envelope_recipient Envelope recipient from Postfix ${recipient}
	 * @param array|null $provider_auth  Optional upstream verdicts from a webhook
	 *                                   provider (the 'auth' key its handleInbound
	 *                                   returned). Preferred over the message's
	 *                                   Authentication-Results header when present.
	 * @param array|null $provider_spam  Optional content-spam signal a webhook provider
	 *                                   supplied (the 'spam' key its handleInbound
	 *                                   returned: ['result'=>spam|ham|none, 'score'=>?float,
	 *                                   'source'=>key]). A content-spam signal is NOT an
	 *                                   auth verdict, so it is a sibling argument, never
	 *                                   folded into $provider_auth. The Postfix path leaves
	 *                                   this null — its signal is read from the milter's
	 *                                   X-Spam header on the raw.
	 * @return int Exit code (0=success, 67=unknown user, 75=temp failure)
	 */
	public function processEmail($raw_email, $envelope_recipient, $provider_auth = null, $provider_spam = null) {
		// SRS bounce addresses carry a case-sensitive hash in the local part (the
		// pipe preserves it — flags=DRh), so the SRS check runs on the raw
		// recipient; everything after it lowercases (lookups are case-insensitive).
		$envelope_recipient = trim($envelope_recipient);
		$parsed = $this->parseEmail($raw_email);

		// 1. SRS bounce check
		$srs_result = $this->handleSrsBounceIfApplicable($parsed, $raw_email, $envelope_recipient);
		if ($srs_result !== null) {
			return $srs_result;
		}
		if (SRSRewriter::isSRSAddress($envelope_recipient)) {
			// SRS is off, so nothing can decode this: a bounce in flight from
			// before the setting changed, or a forgery. Dropped, never refused —
			// the address was accepted while the sender was connected, and a
			// refusal now would be bounced to whoever the message claims sent it.
			$this->logTransaction($parsed, null, InboundEmailLog::STATUS_DISCARDED, $envelope_recipient, null,
				'SRS bounce address while SRS is off or has no secret');
			return 0;
		}
		$envelope_recipient = strtolower($envelope_recipient);

		// 2. Look up alias
		$parts = explode('@', $envelope_recipient, 2);
		if (count($parts) !== 2) {
			return 67;
		}
		$local_part = $parts[0];
		$domain_name = $parts[1];

		// Look up domain
		// Only a domain this deployment receives for: never the anchor row of a
		// connected Gmail/Outlook feed (is_authoritative()).
		$domain = InboundEmailDomain::GetByDomain($domain_name);
		if (!$domain || !$domain->is_authoritative()) {
			return 67;
		}

		// 3. Size cap applies to every path (forward, store, catch-all)
		if (strlen($raw_email) > 25 * 1024 * 1024) {
			$this->logTransaction($parsed, null, InboundEmailLog::STATUS_REJECTED, $envelope_recipient, null, 'Message too large', $domain->key);
			return 0;
		}

		// Authentication results (informational — we record them either way).
		// Prefer verdicts the webhook provider supplied; otherwise read the
		// message's Authentication-Results header. No verdict => 'unverified'.
		$auth = $this->readAuthResults($raw_email, $provider_auth);

		// The scanner signal that arrived with the message (the X-Spam header a
		// relay or local milter stamped; the provider's own spam flag on webhook
		// paths). No scanner verdict on the message => signal 'none'. One input to
		// classifySpam(), which owns the verdict.
		$content_spam = $this->resolveContentSpam($raw_email, $provider_spam);

		// Deliverability report? (specs/deliverability_report_ingest.md) Runs
		// BEFORE the alias branch so a report to an address with no alias is
		// still caught (D1): postmaster@, where the rua we prescribe points and
		// which the SMTP-time recipient lookup accepts on every domain. (Any
		// other unknown address on a domain that refuses unmatched mail is
		// refused before it gets here.) A recognised report is filed as source
		// rows, never delivered (D3); anything not recognised falls through.
		if (DeliverabilityReportIngest::intercept($this, $raw_email, $parsed, $domain, $envelope_recipient) !== null) {
			return 0;
		}

		// Look up alias
		$alias = $this->lookupAlias($local_part, $domain);
		if (!$alias) {
			// A Fortress address that matches no live mailbox (deleted, switched
			// off or renamed outside a proven change) is held, never sent to the
			// catch-all (specs/fortress_new_material_anchors.md section 4).
			// While the anchor only logs, it is reported and goes on as before.
			$this->holdFortressAddress($local_part, $domain);

			// What becomes of mail no mailbox answers is the domain's one answer
			// (InboundEmailDomain::unmatched_policy()), which the status word
			// and the Setup tab report too.
			switch ($domain->unmatched_policy()) {
				case InboundEmailDomain::UNMATCHED_STORE:
					// A storing catch-all, or a forwarding address on a domain
					// sealed to a key the server does not hold (Fortress, or Seal
					// at the relay): a forward would hand out a readable copy, so
					// the mail is kept here instead.
					if ((string)$domain->get('ied_catch_all_mode') === InboundEmailDomain::CATCHALL_STORE) {
						return $this->handleStoreOnly($parsed, $raw_email, $envelope_recipient, $domain, null, $auth, $content_spam);
					}
					return $this->handleStoreOnly($parsed, $raw_email, $envelope_recipient, $domain, null, $auth, $content_spam,
						self::FORWARD_NOT_OFFERED);

				case InboundEmailDomain::UNMATCHED_FORWARD:
				case InboundEmailDomain::UNMATCHED_FORWARD_UNCONFIRMED:
					// A catch-all address that is a mailbox on this site is
					// delivered here, as mail sent to it, before any spam gate:
					// that mailbox's own rules judge it.
					$catch_all = strtolower(trim((string)$domain->get('ied_catch_all_address')));
					if (InboundEmailAlias::is_here($catch_all)) {
						list($here_code, $delivered) = $this->deliverHere($raw_email, $envelope_recipient,
							array($catch_all), $provider_auth, $provider_spam);
						if ($here_code !== 0) {
							return 75;
						}
						if (!$delivered) {
							return $this->handleStoreOnly($parsed, $raw_email, $envelope_recipient, $domain, null, $auth, $content_spam,
								null, self::HERE_LOOP);
						}
						$this->logTransaction($parsed, null, InboundEmailLog::STATUS_STORED, $envelope_recipient,
							'delivered here to ' . implode(', ', $delivered), null, $domain->key);
						return 0;
					}
					// forwardToCatchAll() makes its own confirmation split: it asks an
					// address that was never asked, and keeps the mail until it confirms.
					return $this->forwardToCatchAll($parsed, $raw_email, $envelope_recipient, $domain,
						$domain->get('ied_catch_all_address'), $auth, $content_spam);

				case InboundEmailDomain::UNMATCHED_REFUSE:
					// postmaster is accepted on every domain (RFC 5321 §4.5.1, and
					// our DMARC rua) by the SMTP-time recipient lookup too; a report
					// to it was filed above, and anything else to it is dropped here.
					if ($local_part !== 'postmaster') {
						$this->logTransaction($parsed, null, InboundEmailLog::STATUS_REJECTED, $envelope_recipient, null, 'No matching alias', $domain->key);
						return 67; // Reject
					}
					// fall through: postmaster with no mailbox is dropped
				default:
					$this->logTransaction($parsed, null, InboundEmailLog::STATUS_DISCARDED, $envelope_recipient, null, null, $domain->key);
					return 0; // Discard silently
			}
		}

		// The verdict, decided once for the message: the forward decision below and
		// the stored row both read it, so a contact's mail is not held from
		// forwarding either.
		$content_spam['decision'] = $this->spamDecision($alias, $auth, $content_spam, $parsed,
			$this->extractBodies($raw_email, $parsed));

		// 4. Delivery mode (auth verdicts were resolved above as $auth).
		$mode = $alias->get('iea_delivery_mode') ?: InboundEmailAlias::MODE_FORWARD;
		$forwards = ($mode === InboundEmailAlias::MODE_FORWARD || $mode === InboundEmailAlias::MODE_FORWARD_AND_STORE);
		$stores = ($mode === InboundEmailAlias::MODE_STORE || $mode === InboundEmailAlias::MODE_FORWARD_AND_STORE);

		// A mailbox whose level does not offer forwarding (Fortress, or Seal at the
		// relay) hands its mail to the one mailbox here it names when that mailbox
		// keeps it at least as safe (handoff_end(): 4a below delivers it there; a
		// mailbox on a loop keeps its own mail).
		// One that still carries any other forwarding mode, from before the level
		// was raised, stores instead: nothing leaves, nothing is lost, and the log says why.
		$store_note = null;
		if ($forwards && !$alias->forwarding_offered() && $alias->handoff_end() === null) {
			$forwards = false;
			$stores = true;
			$store_note = self::FORWARD_NOT_OFFERED;
		}

		// 4a. Destinations that are mailboxes on this site are delivered here, as
		// mail sent to them (specs/mailbox_forward_here.md): no confirmation, no
		// rewriting, no relay, and none of the forward-side gates below. It
		// comes before the spam gate, so a message judged spam reaches the
		// target's Spam view instead of being held and kept nowhere, and before
		// the arrival record, so a retry does not count the sender twice. Only
		// what is left, the outside destinations, takes the forward path.
		$outside = array();
		$got_here = array(); // the mailboxes here that have it
		$here_only = false;  // nothing is left to forward outside
		if ($forwards) {
			$outside = $alias->outside_destinations();
			if (count($outside) < count($alias->get_destinations_array())) {
				list($here_code, $got_here) = $this->deliverHere($raw_email, $envelope_recipient,
					array_diff($alias->get_destinations_array(), $outside), $provider_auth, $provider_spam);
				if ($here_code !== 0) {
					// Each address here that took it is marked, so the retry
					// delivers only to the ones that did not.
					return 75;
				}
				if (!$outside) {
					$forwards = false;
					$here_only = true;
					if ($stores && $got_here) {
						$store_note = 'delivered here to ' . implode(', ', $got_here);
					}
				}
			}
		}

		// A mailbox that only forwards stores no row for a message that went on or
		// was held as spam, so its sender record counts the arrival here;
		// otherwise every message to it would read as a first contact, a token
		// whose weight the corpus learned from stored mail. Where a row is stored,
		// the store counts it.
		$arrived = function () use ($stores, $alias, $content_spam): void {
			if (!$stores) {
				SpamSenderRecords::recordArrival(intval($alias->key), (string)$content_spam['decision']['fingerprint']);
			}
		};
		// A message that cannot be forwarded stays in the mailbox it came for, and
		// its row says why: the sender is told it arrived, so it has to be somewhere.
		$keep = function (string $why) use ($parsed, $raw_email, $envelope_recipient, $domain, $alias, $auth, $content_spam): int {
			return $this->handleStoreOnly($parsed, $raw_email, $envelope_recipient, $domain, $alias, $auth, $content_spam, null, $why);
		};

		// A forward-only mailbox whose every destination is a mailbox here keeps
		// nothing itself: its row says where the message went. Not 'forwarded',
		// which the forwarding rate limits count. When every one of them already
		// had it on this route, it ends here.
		if ($here_only && !$stores) {
			if (!$got_here) {
				return $keep(self::HERE_LOOP);
			}
			$arrived();
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_STORED, $envelope_recipient,
				'delivered here to ' . implode(', ', $got_here), null, $domain->key);
			return 0;
		}

		// Pure-store mode skips forwarding-side gates (rate limit, From-header check)
		// because they only apply to relay attempts.
		if (!$forwards) {
			return $this->handleStoreOnly($parsed, $raw_email, $envelope_recipient, $domain, $alias, $auth, $content_spam, $store_note);
		}

		// 4b. Spam disposition (specs/inbound_email_spam_filtering.md): a judged-spam
		// message is never relayed — forwarding spam burns the platform's sending
		// reputation and can relay abuse. The forward is suppressed and logged
		// spam_held; a forward_and_store alias still keeps the message (with its spam
		// verdict) so it stays reviewable in the reader's Spam view.
		if ($content_spam['decision']['verdict'] === InboundEmailMessage::SPAM_VERDICT_SPAM) {
			$held_id = null;
			if ($stores) {
				try {
					$saved = $this->storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam);
					$held_id = $saved['message'] ? intval($saved['message']->key) : null;
				} catch (MailboxAtDiskAllowance $e) {
					return $this->deferAtDiskAllowance($parsed, $alias, $envelope_recipient, $domain);
				} catch (MailboxStoreDeclined $e) {
					// Declining always means "try again later", on every path —
					// including this one. Returning 0 here would tell the sender's
					// queue the message was delivered while no row exists anywhere:
					// the one outcome the refusal exists to prevent. The retry's
					// re-store dedups (23505), so deferring cannot double-store.
					error_log('InboundEmailRouter: ' . $e->getMessage());
					$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_ERROR, $envelope_recipient, null, $e->getMessage(), $domain->key);
					return $this->laterFor($e);
				} catch (\Throwable $e) {
					// The copy is all that is kept of this message, so a store that
					// fails defers it, as every other store path does. No log row:
					// each retry would add one.
					error_log('InboundEmailRouter: store of spam-held message failed, deferring for retry: ' . $e->getMessage());
					return $this->laterFor($e);
				}
			}
			$arrived();
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_SPAM_HELD, $envelope_recipient, null, null, $domain->key, $held_id);
			return 0;
		}

		// 5. forward_and_store persists the retained copy BEFORE anything on the
		// forward side runs (specs/mailbox_data_loss_fixes.md, Fix 5). The copy is
		// the whole point of forward_and_store, so it must not depend on the
		// forward succeeding — nor be silently skipped when a forward-side gate
		// (rate limit, missing From) blocks the relay, which is what happened when
		// the store was a best-effort tail after the forward. On a store failure
		// we temp-fail (75 pipe / 503 webhook) so the sender retries: the forward
		// has not run on this pass, so the retry's forward is the FIRST forward
		// (no duplicate), and a re-store dedups (23505) and proceeds. If the store
		// backend is genuinely down, forwarding is delayed until it recovers
		// rather than forwarding and dropping the copy — the correct priority when
		// the copy is the point.
		$stored_id = null; // the forward_and_store copy, which the forward's log line and attempt name
		if ($stores) {
			try {
				$saved = $this->storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam);
				$stored_id = $saved['message'] ? intval($saved['message']->key) : null;
			} catch (\Throwable $e) {
				error_log('InboundEmailRouter: forward_and_store copy failed, deferring for retry: ' . $e->getMessage());
				return $this->laterFor($e); // sender retries; no forward happened this pass, so no double-forward
			}
		}

		// 6. Only to destinations whose owner agreed (rule 4 of
		// specs/relay_receive_only_forwarding.md). The rest are logged and skipped;
		// a destination never asked is asked now. One that has not agreed is not
		// waiting for this mail, so nothing is kept for it while another has it,
		// outside or in a mailbox here.
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ForwardConfirmation.php'));
		$split = ForwardConfirmation::partition(intval($domain->key), intval($alias->key), $outside);
		$destinations = $split['confirmed'];
		if (!$destinations && !$stores && !$got_here) {
			return $keep(self::notConfirmed($split['unconfirmed']));
		}

		// 7. May it be forwarded at all: the hourly limits, a sender, no loop. This
		// gates the FORWARD only: a forward_and_store message keeps the copy stored
		// above, and a mailbox that only forwards keeps the message instead. It is
		// never bounced: a bounce to a forwarder is a loop by another route.
		$blocked = $destinations ? $this->forwardBlocked($parsed, $alias, $domain) : null;
		if ($blocked !== null) {
			if (!$stores) {
				return $keep($blocked['why'] . self::gotIt($got_here));
			}
			$this->logTransaction($parsed, $alias, $blocked['status'], $envelope_recipient, null, $blocked['why'], $domain->key, $stored_id);
			return 0;
		}
		if ($split['unconfirmed']) {
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_UNCONFIRMED, $envelope_recipient,
				implode(',', $split['unconfirmed']), null, $domain->key, $stored_id);
		}
		if (!$destinations) {
			$arrived();
			return 0;
		}

		// 8. Forward. Whoever got it stands on a line of its own, which the limits
		// count, also where the mail service refused it for another.
		$results = $this->forwardEmail($raw_email, $parsed, $alias, $domain, $destinations);
		$sent = array_keys(array_filter($results));
		$failed = array_values(array_diff($destinations, $sent));
		if ($sent) {
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_FORWARDED, $envelope_recipient, implode(',', $sent), null, $domain->key, $stored_id);
			$alias->record_forward();
		}
		if (!$failed) {
			$arrived();
		} elseif (!$stores) {
			$why = self::refusedFor($failed) . self::gotIt(array_merge($sent, $got_here));
			$code = $keep($why);
			if ($code === 0 || !$sent) {
				return $code;
			}
			// Somebody has it, and a retry would send it to them again.
			$arrived();
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_ERROR, $envelope_recipient, implode(',', $failed),
				$why . '. It could not be kept here: ' . $this->why_later['reason'], $domain->key);
			return 0;
		} else {
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_ERROR, $envelope_recipient, implode(',', $failed), 'Failed to deliver to: ' . implode(', ', $failed), $domain->key, $stored_id);
		}
		$this->recordForwardAttempt($alias, $stored_id, $parsed, $envelope_recipient, $results);

		return 0;
	}

	/**
	 * Why this message may not be forwarded now, whoever it would go to, or null
	 * when it may: an hourly limit is reached, it names no sender, or it is
	 * itself an automatic forward, and relaying it again is how two forwarders
	 * loop. $alias is null for the domain's catch-all, which the domain's limit
	 * holds too.
	 *
	 * @return array{status:string,why:string}|null the log line's status, and the words for a person
	 */
	private function forwardBlocked(array $parsed, $alias, $domain): ?array {
		if ($alias && !$this->checkAliasRateLimit($alias->key)) {
			return array('status' => InboundEmailLog::STATUS_RATE_LIMITED, 'why' => 'the limit of forwards for this address was reached');
		}
		if (!$this->checkDomainRateLimit($domain->key)) {
			return array('status' => InboundEmailLog::STATUS_RATE_LIMITED, 'why' => 'the limit of forwards for ' . $domain->get('ied_domain') . ' was reached');
		}
		if (empty($parsed['from'])) {
			return array('status' => InboundEmailLog::STATUS_REJECTED, 'why' => 'it has no From header');
		}
		$loop = self::forwardLoopRefusal($parsed);
		return $loop === null ? null
			: array('status' => InboundEmailLog::STATUS_REJECTED, 'why' => 'Forward loop guard: ' . $loop);
	}

	/** @param string[] $addresses */
	private static function notConfirmed(array $addresses): string {
		return 'not confirmed yet: ' . implode(', ', $addresses);
	}

	/** @param string[] $failed the destinations the mail service refused it for */
	private static function refusedFor(array $failed): string {
		return 'the mail service refused it for ' . implode(', ', $failed);
	}

	/** @param string[] $addresses who has the message although it could not go to everybody */
	private static function gotIt(array $addresses): string {
		return $addresses ? '; ' . implode(', ', $addresses) . ' got it' : '';
	}

	/**
	 * The forward's send-attempt row (specs/mailbox_message_timeline.md A2): what
	 * the relay did with a stored message, so its timeline can say where it went
	 * and whether the carrier took it. Only for a message that HAS a row — a
	 * pure-forward alias stores nothing, and an attempt no timeline can show is
	 * debris. Never throws; a failure to record is logged and swallowed.
	 *
	 * @param array $results ['destination' => bool] from relay()
	 */
	private function recordForwardAttempt($alias, ?int $message_id, array $parsed, string $from_address, array $results): void {
		if ($message_id === null || empty($results)) {
			return;
		}
		try {
			$sent = array_keys(array_filter($results));
			$failed = array_keys(array_filter($results, function ($ok) { return !$ok; }));
			$outcome = empty($failed) ? MailboxSendAttempt::OUTCOME_SENT
				: (empty($sent) ? MailboxSendAttempt::OUTCOME_FAILED : MailboxSendAttempt::OUTCOME_PARTIAL);
			$recipients = array();
			foreach (array_keys($results) as $dest) {
				$recipients[] = array('email' => (string)$dest, 'name' => '', 'kind' => 'forward');
			}
			$transport = $this->last_relay_transport;
			MailboxSendAttempt::record(array(
				'mst_kind'                     => MailboxSendAttempt::KIND_FORWARD,
				'mst_iea_inbound_email_alias_id' => ($alias && $alias->key) ? intval($alias->key) : null,
				'mst_source_iem_inbound_email_message_id' => $message_id,
				'mst_message_id_header'        => DocumentText::clip((string)(trim((string)($parsed['headers']['message-id'] ?? ''))), 255),
				'mst_from_address'             => DocumentText::clip((string)($from_address), 255),
				'mst_recipients'               => $recipients,
				'mst_transport'                => $transport,
				'mst_transport_label'          => $this->relayTransportLabel($transport),
				'mst_outcome'                  => $outcome,
				'mst_error'                    => empty($failed) ? null : 'The relay could not deliver to: ' . implode(', ', $failed),
				'mst_sent_copy_filed'          => MailboxSendAttempt::SENT_COPY_NOT_APPLICABLE,
			));
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: could not record the forward attempt: ' . $e->getMessage());
		}
	}

	/** The relay transport's human name for the attempt row. */
	private function relayTransportLabel(?string $key): string {
		if ($key === null || $key === '') {
			return 'the forwarding relay';
		}
		if ($key === 'smtp') {
			return 'SMTP relay';
		}
		$labels = EmailSender::getAvailableServices();
		return $labels[$key] ?? $key;
	}

	/**
	 * Pure-store path: persist the message and return success/temp-fail.
	 * Used by alias-store mode AND domain catch-all-store mode (alias=null).
	 *
	 * Exit code: 0 on success or successful dedup; 75 on transient DB
	 * failure OR when the per-domain volume cap is reached, so the sender
	 * retries (the cap defers, it never drops). The dedup mechanism is the
	 * UNIQUE constraint on (iem_message_id_header, iem_recipient).
	 *
	 * @param string|null $note     what the log line says of where it went
	 * @param string|null $kept_why why a message that was to be forwarded is stored instead: its
	 *                              line says `kept` and this, and the people of the mailbox are
	 *                              told of it (KeptForwards)
	 */
	private function handleStoreOnly($parsed, $raw_email, $envelope_recipient, $domain, $alias, $auth = null, $content_spam = null, ?string $note = null, ?string $kept_why = null) {
		if ($auth === null) {
			$auth = $this->readAuthResults($raw_email);
		}

		// Volume cap (per-domain stores within forwarding window). The cap
		// throttles, it never drops: over the cap we temp-fail (75) so the
		// sender retries and the message stores once the window rolls. A
		// sustained over-cap flood bounces at the sender after its retry window
		// (sender is informed) — we never silently lose a message. Logging is
		// throttled to at most one row per domain per window so the retries do
		// not spam the transaction log (the transient-DB path below stays
		// silent for the same reason).
		// A site on a shared host at its disk allowance stores nothing more
		// (DiskAllowance): deferred, so the sender retries and the message
		// stores once room is made. Logged at most once a window, like the cap.
		if (DiskAllowance::isFull()) {
			return $this->deferAtDiskAllowance($parsed, $alias, $envelope_recipient, $domain);
		}
		$cap = intval($this->settings->get_setting('mailbox_max_per_window'));
		if ($cap > 0) {
			$window = intval($this->settings->get_setting('mailbox_forwarding_rate_limit_window')) ?: 3600;
			$count = $this->countStoresInWindow($domain->key, $window);
			if ($count >= $cap) {
				if (!$this->storeCapLoggedInWindow($domain->key, $window)) {
					$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_STORE_CAPPED, $envelope_recipient, null, 'Store volume cap reached (' . $cap . '); deferring for retry', $domain->key);
				}
				return $this->later(true, 'Store volume cap reached (' . $cap . ')');
			}
		}

		try {
			// Not for a mailbox reached by way of another: the entry is done with only when every one of them has it.
			$saved = $this->storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam,
				$this->spool_id !== null && !$this->route ? array('relay_spool_id' => $this->spool_id) : array());
			if ($kept_why !== null && KeptForwards::isNotice($parsed)) {
				// The notice about kept mail, kept itself: told of, it would be the next day's notice, for ever.
				list($note, $kept_why) = array('not forwarded: ' . $kept_why, null);
			}
			$this->logTransaction(
				$parsed,
				$alias,
				$kept_why !== null && !$saved['dedup'] ? InboundEmailLog::STATUS_KEPT : InboundEmailLog::STATUS_STORED,
				$envelope_recipient,
				$saved['dedup'] ? 'duplicate (Message-ID already stored)' : $note,
				$saved['dedup'] ? null : $kept_why,
				$domain->key,
				$saved['message'] ? intval($saved['message']->key) : null
			);

			// A handler alias hands the stored message to its plugin. After the store has
			// committed and been logged: nothing the handler does can lose the mail.
			if (!$saved['dedup'] && $saved['message'] && $alias && $alias->has_handler()) {
				$this->handOver($alias, $saved['message'], $parsed, $envelope_recipient, $domain);
			}
			return 0;
		} catch (MailboxAtDiskAllowance $e) {
			return $this->deferAtDiskAllowance($parsed, $alias, $envelope_recipient, $domain);
		} catch (MailboxStoreDeclined $e) {
			// A protected mailbox with nobody to seal to. Deferring is right (the
			// sender retries and the mail lands once it is repaired), but unlike a
			// transient DB blip this will not fix itself, and the sender's queue
			// expires in hours to days — so it IS logged, loudly, with the reason.
			// The same condition raises the sealing_mailbox_holders health check.
			error_log('InboundEmailRouter: ' . $e->getMessage());
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_ERROR,
				$envelope_recipient, null, $e->getMessage(), $domain->key);
			return $this->laterFor($e);
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: store failed: ' . $e->getMessage());
			// No alias.record_forward() etc — and DO NOT log here because
			// returning 75 will cause Postfix to retry; logging would create
			// noise rows for transient failures. The retry succeeds via the
			// DB unique constraint.
			return $this->laterFor($e);
		}
	}

	/**
	 * Persist a message to iem_inbound_email_messages.
	 *
	 * Returns ['message' => InboundEmailMessage|null, 'dedup' => bool].
	 * On unique-violation (SQLSTATE 23505), treats the store as a successful
	 * retry — returns dedup=true with message=null. Other PDO errors propagate.
	 *
	 * Always stores the ORIGINAL raw_email (never the header-rewritten copy
	 * forwardEmail() builds for relay), so forward_and_store preserves the
	 * faithful message.
	 *
	 * $auth is the verdict array from readAuthResults()
	 * (['dkim','spf','dmarc','source']); when null it is read here so a direct
	 * caller still records honest verdicts.
	 *
	 * $content_spam is the scanner signal from resolveContentSpam()
	 * (['signal'=>spam|ham|none, 'score'=>?float, 'source'=>?string]), carrying
	 * the spamDecision() under 'decision' when the live path already made it;
	 * when null it is resolved here (Postfix milter X-Spam header), so a direct
	 * caller still records it.
	 *
	 * $options tunes the store for callers that are not live delivery:
	 *   run_filters   (bool, default true)  run the inbound filters after the store
	 *   import_run_id (?int, default null)  stamp the archive-import run that created
	 *                                       the row, which is what Undo reverses
	 *   direction     (?string)             'outbound' for a message the user sent,
	 *                                       recovered from an archive's Sent folder
	 *   received_time (?string)             UTC 'Y-m-d H:i:s' from the message's own
	 *                                       Date header, so imported mail sorts by
	 *                                       when it was sent, not when it was read in
	 *   is_read / is_starred / is_archived (bool) source state carried across
	 */
	/**
	 * Hand a stored message to the plugin handler its alias names (InboundHandlerRegistry).
	 *
	 * The message is already stored and logged, so spam checks, duplicate detection,
	 * attachment Files and retention have all happened and a failing handler loses
	 * nothing: the mail stays readable in the mailbox. Every outcome is written to the
	 * routing log. Never throws.
	 *
	 * Withheld (stored, not handed over): an alias that seals content; mail the spam
	 * decision filed for a hard reason (failed authentication or the scanner's high
	 * score). A junk verdict from the learned guesses (sender_history, bayes) does not
	 * withhold it: nobody trains a handler alias's mailbox, so a wrong guess would
	 * silently drop a genuine message.
	 */
	private function handOver(InboundEmailAlias $alias, InboundEmailMessage $msg, array $parsed, string $envelope_recipient, $domain): void {
		$key = $alias->handler_key();
		$log = function (string $outcome, ?string $error = null) use ($parsed, $alias, $envelope_recipient, $domain, $msg, $key) {
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_HANDLER, $envelope_recipient,
				$key . ': ' . $outcome, $error, $domain->key, intval($msg->key));
		};
		try {
			if ($alias->seals_content()) {
				$log('withheld (the mailbox seals its content)');
				return;
			}
			if ($msg->get('iem_spam_verdict') === InboundEmailMessage::SPAM_VERDICT_SPAM
					&& in_array((string)$msg->get('iem_spam_reason'), array('auth', 'scanner'), true)) {
				$log('withheld (filed as junk: ' . $msg->get('iem_spam_reason') . ')');
				return;
			}
			$handler = InboundHandlerRegistry::handlerFor($key);
			if ($handler === null) {
				$log('handler not available');
				return;
			}
			$tag = $this->subaddressTag($envelope_recipient, $alias);
			$handled = $handler->handle($msg, $tag);
			$log($handled ? 'handled' : 'not mine');
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: handler "' . $key . '" threw on message ' . $msg->key . ': ' . $e->getMessage());
			try {
				$log('error', DocumentText::clip((string)($e->getMessage()), 500));
			} catch (\Throwable $ignored) {
			}
		}
	}

	/**
	 * The `+tag` a recipient used on a handler alias, or null for the bare address.
	 */
	private function subaddressTag(string $envelope_recipient, InboundEmailAlias $alias): ?string {
		$local = strtolower(explode('@', $envelope_recipient, 2)[0]);
		if ($local === strtolower((string)$alias->get('iea_alias'))) {
			return null;
		}
		$plus = strpos($local, '+');
		return $plus === false ? null : substr($local, $plus + 1);
	}

	/**
	 * A message deferred because this site is at its disk allowance
	 * (DiskAllowance): the sender retries, and it stores once room is made.
	 * Logged at most once a window per domain, like the store cap, so the
	 * retries write nothing into the database's headroom.
	 */
	private function deferAtDiskAllowance($parsed, $alias, $envelope_recipient, $domain): int {
		$window = intval($this->settings->get_setting('mailbox_forwarding_rate_limit_window')) ?: 3600;
		if (!$this->storeCapLoggedInWindow($domain->key, $window)) {
			$this->logTransaction($parsed, $alias, InboundEmailLog::STATUS_STORE_CAPPED, $envelope_recipient, null,
				'There is no room for it on this server; deferring for retry', $domain->key);
		}
		return $this->later(true, 'There is no room for it on this server');
	}

	public function storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth = null, $content_spam = null, array $options = array()) {
		try {
			return $this->storeMessageOnce($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam, $options);
		} catch (\Throwable $e) {
			// The database refuses the text itself: letters it does not take (class 22), or more
			// different words than its search index holds (54). It would refuse it every time. Not
			// inside a caller's transaction, where nothing more can be written.
			if (!in_array(substr(self::sqlState($e), 0, 2), array('22', '54'), true)
					|| DbConnector::get_instance()->get_db_link()->inTransaction()) {
				throw $e;
			}
			error_log('InboundEmailRouter: the database refused the text of a message, storing its beginning and the whole original: '
				. $e->getMessage());
			return $this->storeMessageOnce($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam,
				array('cut_text' => true) + $options);
		}
	}

	/** One try of storeMessage(). 'cut_text' in $options: the beginning of the text, and the original kept whole. */
	private function storeMessageOnce($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam, array $options) {
		// Before any work: InboundEmailMessage::save() refuses the new row at
		// the allowance anyway, on every path that stores.
		if (DiskAllowance::isFull()) {
			throw new MailboxAtDiskAllowance('There is no room for it on this server; the message is not stored');
		}
		if ($auth === null) {
			$auth = $this->readAuthResults($raw_email);
		}
		if ($content_spam === null) {
			$content_spam = $this->resolveContentSpam($raw_email);
		}
		$bodies = $this->extractBodies($raw_email, $parsed);
		if (!empty($options['cut_text'])) {
			$bodies = self::cutBodies($bodies);
		}

		$message_id_header = isset($parsed['headers']['message-id'])
			? (is_array($parsed['headers']['message-id'])
				? $parsed['headers']['message-id'][0]
				: $parsed['headers']['message-id'])
			: '';
		$message_id_header = trim((string)$message_id_header);
		if ($message_id_header === '') {
			$message_id_header = null;
		} else {
			$message_id_header = DocumentText::clip($message_id_header, 255);
		}

		// A message this mailbox sent to ITSELF comes back through MX as an ordinary
		// delivery (specs/bugfix_self_addressed_send.md). MailboxSender already stored
		// it as the Sent copy, so storing the delivery too would put one message in the
		// conversation twice — once tagged Sent, once reading as a reply to it. The
		// composer's row is the message: reconcile onto it, and let the flag carry it
		// into the Inbox as well as Sent.
		//
		// The lookup is Message-ID scoped to the MAILBOX, never the (Message-ID,
		// recipient, direction) unique key: the directions differ, so that key can
		// never fire here, and on a sealing mailbox the composed row's iem_recipient is
		// ciphertext besides. This is the same reason ImapIngestor dedups this way.
		$direction = (string)($options['direction'] ?? 'inbound');
		if ($direction === 'inbound' && $alias && $alias->key && $message_id_header !== null) {
			$composed_id = $this->composedMessageId(intval($alias->key), $message_id_header);
			if ($composed_id > 0) {
				InboundEmailMessage::markSelfDelivered($composed_id, $auth);
				return ['message' => null, 'dedup' => true];
			}
		}

		$subject_raw = $parsed['subject'] ?? '';
		$subject = DocumentText::clip((string)($this->decodeMimeHeader($subject_raw)), 4000);
		$sender = $this->senderDisplayString($parsed);

		// The verdict. The live forward path decided it already; store-only,
		// catch-all-store and archive-import callers decide it here. An archive
		// import is old mail, not an arrival: no corpus vote and no burst.
		// An outbound row (an archive's Sent mail) is the user's own message and
		// is never judged as a sender.
		$importing = !empty($options['import_run_id']);
		if ($direction !== 'inbound') {
			$decision = array('verdict' => $this->classifySpam(array('auth' => $auth, 'scanner' => $content_spam))['verdict'],
				'reason' => null, 'meta' => null, 'fingerprint' => null);
		} else {
			$decision = $content_spam['decision']
				?? $this->spamDecision($alias, $auth, $content_spam, $parsed, $importing ? null : $bodies, !$importing);
		}

		// Conversation grouping for the Mailbox Reader. Computed in-memory from
		// the already-parsed In-Reply-To / References headers — the raw headers
		// themselves are not persisted (recoverable from iem_raw_message).
		$thread_key = $this->computeThreadKey($parsed, $message_id_header);

		// Encryption at rest (specs/implemented/inbound_email_encryption_at_rest.md
		// § 4.1), resolved BEFORE the insert: whose key this seals to and, if they
		// hold a Sealed Vault, the key material. A sealing row is built with EMPTY
		// content columns from the start — no plaintext is ever written, even
		// transiently.
		//
		// Attachment ownership and SEALING ownership are different questions and
		// must not share an answer: mail with no mailbox seals to the DOMAIN owner
		// (specs/mailbox_unmatched_sealing.md), while its attachment Files keep the
		// system ownership they have always had.
		$owner_id = $this->attachmentOwnerId($alias);
		// Posture decides (specs/mailbox_security_levels.md § Level → mechanism-
		// branch switch): a Standard mailbox stores plaintext even when its owner
		// holds a vault, and a sealing mailbox with no key DECLINES the message
		// rather than quietly writing it in the clear — the throw unwinds before
		// any row exists, and every caller treats it as "try again later"
		// (specs/mailbox_connect_flow.md § E).
		$seal = $this->resolveSealTarget($alias, $domain);
		$sealing = $seal['sealing'];
		$vault = $seal['vault'];
		// Fortress: sealed to a key only the owner's devices hold, so everything the
		// server would derive from the plaintext later is derived now and sealed too.
		$for_browser = $sealing && InboundEmailMessage::isBrowserVault($vault);

		// A composed row (an archive's Sent mail arrives as one) treats iem_recipient
		// as CONTENT, not as the routing address — that is what decryptSealedField
		// does with it — so on a sealing mailbox it has to go through the seal like
		// the body. Live delivery never hits this: its rows are always inbound.
		// ($direction was resolved above, where the self-addressed reconcile needs it.)
		$seal_recipient = ($sealing && InboundEmailMessage::isComposedDirection($direction));
		$recipient_value = DocumentText::clip((string)((string)$envelope_recipient), 500);

		// The wire header block survives the lean record
		// (specs/mailbox_show_original_coverage.md). Content like the body:
		// plaintext rows store it at insert, sealing rows seal it below.
		$raw_headers = $this->rawHeaderBlock($raw_email);
		// Who else the message went to (iem_to / iem_cc): content like the body,
		// plaintext at insert on a plaintext row, sealed below on a sealing one.
		$lists = $this->addressListsFromHeaders($parsed['headers'] ?? array());

		$row = [
			'iem_ied_inbound_email_domain_id' => $domain->key,
			'iem_iea_inbound_email_alias_id'  => $alias ? $alias->key : null,
			'iem_sender'      => $sealing ? '' : $sender,
			'iem_recipient'   => $recipient_value,
			'iem_subject'     => $sealing ? '' : $subject,
			'iem_body_plain'  => $sealing ? '' : $bodies['plain'],
			'iem_body_html'   => $sealing ? '' : $bodies['html'],
			'iem_raw_headers' => $sealing ? null : $raw_headers,
			'iem_raw_message' => '', // raw goes to the store after insert (see below)
			'iem_message_id_header' => $message_id_header,
			'iem_thread_key'  => $thread_key,
			'iem_direction'   => $direction,
			'iem_dkim_result'  => $auth['dkim'],
			'iem_spf_result'   => $auth['spf'],
			'iem_dmarc_result' => $auth['dmarc'],
			'iem_dmarc_policy' => $auth['dmarc_policy'] ?? null,
			'iem_auth_source'  => $auth['source'],
			'iem_spam_verdict' => $decision['verdict'],
			'iem_spam_reason'  => $decision['reason'],
			'iem_spam_meta'    => $decision['meta'],
			'iem_spam_score'   => $content_spam['score'],
			'iem_sender_fingerprint' => $decision['fingerprint'],
			// An inbound row's arrival is recorded in this transaction (below); an
			// outbound one's recipients are counted by the backfill.
			'iem_sender_recorded' => ($direction === 'inbound'),
			'iem_size_bytes'  => strlen($raw_email),
			// Imported mail carries its own Date header, so a decade-old message sorts
			// where it belongs rather than all of them landing at the import's clock.
			'iem_received_time' => (string)($options['received_time'] ?? '') !== ''
				? $options['received_time'] : gmdate('Y-m-d H:i:s'),
		] + $this->addressListColumns($lists, $sealing);

		// Source state an importer carries across, and the run tag that makes the
		// import reversible. All absent for live delivery, which wants the defaults.
		if (!empty($options['is_read']))     { $row['iem_is_read'] = true; }
		if (!empty($options['is_starred']))  { $row['iem_is_starred'] = true; }
		if (!empty($options['is_archived'])) { $row['iem_is_archived'] = true; }
		if (!empty($options['import_run_id'])) {
			$row['iem_mir_mail_import_run_id'] = intval($options['import_run_id']);
		}
		if (!empty($options['relay_spool_id'])) {
			$row['iem_relay_spool_id'] = substr((string)$options['relay_spool_id'], 0, 255);
		}

		// The whole store — the row insert, the content seal (when sealing), and
		// the attachment/raw persistence — is ONE transaction, committed only
		// once the message is fully materialized (specs/mailbox_data_loss_fixes.md,
		// Fix 4). If the process dies before the commit (kill, OOM, deploy
		// restart, power loss), the entire unit rolls back — no row — so the
		// sender's retry rebuilds from a clean slate. This is what makes the dedup
		// short-circuit safe: a committed row ALWAYS carries its attachments, so a
		// 23505 dedup hit genuinely means "fully stored" and can never discard a
		// retry that would have repaired a bare, attachment-less row (on the
		// sealed lean-record path the attachment Files are the only copy, so that
		// window was real content loss).
		//
		// A sealing row is doubly protected: its empty-content insert must never
		// survive a seal failure either, or the retry's dedup hit would report
		// success on a permanently empty message.
		$db = DbConnector::get_instance()->get_db_link();
		$owns_tx = !$db->inTransaction();
		if ($owns_tx) {
			$db->beginTransaction();
		}

		try {
			$msg = InboundEmailMessage::CreateEntry($row);
			if ($direction === 'inbound' && $alias && $alias->key) {
				SpamSenderRecords::recordArrival(intval($alias->key), (string)$decision['fingerprint'], $row['iem_received_time']);
			}
		} catch (\Throwable $e) {
			if ($owns_tx && $db->inTransaction()) {
				$db->rollBack();
			}
			// Dedup: the message is already stored, so treat this as a successful
			// retry. Rolled back before any file was written, so no stored object is
			// orphaned.
			//
			// It surfaces TWO ways, and both count. SystemBase::save() pre-validates
			// the unique_with (message-id, recipient, direction) and throws a
			// DisplayableUserException; a concurrent insert instead trips the database
			// UNIQUE (SQLSTATE 23505, sometimes wrapped). Recognising only the second
			// left the first as an unhandled failure — the same pairing storeExtracted
			// already uses.
			if ($this->isUniqueViolation($e)
					|| $this->duplicateMessageExists($message_id_header, $row['iem_recipient'], $direction)) {
				// Local bytes win (specs/mailbox_attachment_byte_custody.md): this
				// path is holding the message's real bytes. If the copy already
				// stored is only a reference to a source mailbox — an alias
				// delivered over SMTP while also fed over IMAP, or an archive
				// import deduping against another mailbox's IMAP row — hand the
				// bytes over before reporting the dedup. Never throws, and a
				// no-op for a self-contained copy.
				$dup_id = $this->duplicateMessageId($message_id_header, $row['iem_recipient'], $direction);
				if ($dup_id !== null) {
					AttachmentByteCustody::adopt($dup_id, $raw_email, $this);
				}
				return ['message' => null, 'dedup' => true];
			}
			throw $e;
		}

		try {
			// With key material: seal the content columns now the row has its
			// serial id (the AD row-binding needs it) and UPDATE. $dek carries
			// through to attachment sealing (persistRawAndManifest below) — one DEK
			// seals the whole message, body and attachments alike.
			$dek = null;
			if ($sealing) {
				$dek = $this->sealMessageContent(intval($msg->key), $vault, $sender, $subject,
					$bodies['plain'], $bodies['html'], $seal_recipient ? $recipient_value : null,
					$raw_headers, $lists);
			}

			// Row inserted (we now have the serial id): split attachments into
			// private Files and store the lean record (or fall back to raw storage
			// on failure). Runs INSIDE the transaction so the row and its
			// attachments/raw commit together — never a bare row.
			if (!empty($options['cut_text']) && !$for_browser) {
				$this->keepWhole(intval($msg->key), $raw_email, (string)$bodies['html'], $dek);
				$manifest = array();
			} else {
				$manifest = $this->persistRawAndManifest(intval($msg->key), $raw_email, (string)$bodies['html'], $alias, $dek, $for_browser);
			}
			if ($for_browser) {
				InboundEmailMessage::sealFortressDerived(intval($msg->key), $vault, $dek, array(
					'sender' => $sender, 'subject' => $subject,
					'body_plain' => $bodies['plain'], 'body_html' => $bodies['html'],
				), $manifest);
			}

			if ($owns_tx) {
				$db->commit();
			}
		} catch (\Throwable $e) {
			if ($owns_tx && $db->inTransaction()) {
				$db->rollBack();
			}
			// handleStoreOnly / the forward path returns 75 so the sender retries;
			// no half-materialized row survives to poison dedup. Attachment File
			// bytes / any local .eml already written are orphaned on disk —
			// reclaimable garbage, never data loss.
			throw $e;
		}

		// Inbound filters (specs/implemented/inbound_email_filters.md). storeMessage
		// is the single local-only post-persist point, reached by every locally-
		// received path (Postfix milter + provider webhook) — so this one call runs
		// filters identically for all of them.
		//
		// Two ingest paths are exempt, for the same reason: the mail did not just
		// arrive. IMAP-polled mail never reaches here (it uses storeExtracted), and
		// archive imports pass run_filters => false. An archive already reflects
		// whatever filtering its source applied, and running years-old mail through
		// live rules would fire forwards and notifications for messages nobody
		// received today (specs/mail_archive_import.md § Deliberately not doing).
		//
		// It runs AFTER the spam verdict is set, so a filter's
		// never_spam/mark_spam is the last word on disposition — except that
		// never_spam does not lift a message the From domain disowned
		// (InboundEmailFilter::applyActionSet). Best-effort: a filter
		// failure is logged but never aborts ingest (the message is already stored).
		//
		// Filters match on the plaintext this method already has in hand, NEVER on
		// $msg's own columns (specs/implemented/inbound_email_encryption_at_rest.md
		// § 4.2): ingest runs with no unlock window, so a sealed row's iem_sender/
		// iem_subject/iem_body_* would raise VaultLockedException on read.
		if (!array_key_exists('run_filters', $options) || $options['run_filters']) {
			try {
				require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_filters_class.php'));
				InboundEmailFilter::runForMessage($msg, $parsed, $alias, [
					'sender' => $sender, 'from_line' => $parsed['from'] ?? '', 'subject' => $subject,
					'body_plain' => $bodies['plain'], 'body_html' => $bodies['html'],
				], $raw_email, $this);
			} catch (\Throwable $e) {
				error_log('InboundEmailRouter: inbound filter run failed for message ' . $msg->key . ': ' . $e->getMessage());
			}
		}

		return ['message' => $msg, 'dedup' => false];
	}

	/**
	 * Deferred ingest (specs/inbound_email_hardened_ingest_relay_executor.md § Phase 5).
	 *
	 * A relay-sealed message from the hardened relay lands PENDING-PARSE: the pull
	 * consumer stored operational metadata + the whole raw message sealed to the
	 * owner's vault public key (iem_relay_sealed_raw, an X-Wing seal),
	 * but subject/sender/body/attachments do not exist yet. This runs at the next
	 * unlock (the owner's vault secret is in hand), unseals that blob, and folds
	 * the message into its existing row through the SAME pipeline receive-time
	 * ingest uses — parse, seal fields under a fresh per-message DEK, split
	 * attachments, run filters — then clears the pending state. The message row's
	 * identity (id, thread key, unread state) is preserved; only the parsed
	 * content is added.
	 *
	 * $secret_key is the in-window vault secret for the row's sealed owner. Returns
	 * true when the row was parsed, false when there was nothing to do (already
	 * parsed, or no sealed blob). Throws only on a genuine crypto/parse failure so
	 * the caller can leave the row pending and retry at the next unlock.
	 */
	public function parsePendingMessage(InboundEmailMessage $msg, VaultKey $key): bool {
		if (!$msg->get('iem_pending_parse')) {
			return false;
		}
		$sealed_raw = (string)$msg->get('iem_relay_sealed_raw');
		if ($sealed_raw === '') {
			// Pending flag with no blob is an inconsistent row; clear the flag so
			// it stops being retried forever, but surface nothing to parse. Targeted
			// UPDATE: save() reads every column for its checks, sealed ones included.
			InboundEmailMessage::updateColumns(intval($msg->key), array('iem_pending_parse' => false));
			return false;
		}

		// The named non-arming open, deliberately: this blob is mail held in
		// transit, and opening it is delivery arriving late — the same plaintext
		// receive-time ingest holds cold for the same message on any server. It
		// is NOT a read of stored sealed content, which is why the hot-turn rule
		// stays off here and only here. See the method's contract.
		require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
		$raw = (new VaultCrypto())->openHeldDeliveryBlob($sealed_raw, $key);

		$parsed = $this->parseEmail($raw);

		// Deliverability report? (specs/deliverability_report_ingest.md § D2)
		// This is the second plaintext moment — a relay-sealed message's
		// content first exists here, at unlock — so the same detector that
		// receive-time ingest runs must run too, or protected domains would
		// silently get no sender inventory. A recognised report is filed as
		// derived rows and its pending message row removed: no content columns
		// exist yet, so there is nothing else to clean up.
		$domain_row = null;
		try {
			$domain_row = new InboundEmailDomain(intval($msg->get('iem_ied_inbound_email_domain_id')), TRUE);
		} catch (\Throwable $e) { /* no domain row — skip detection, parse as mail */ }
		if ($domain_row !== null) {
			// server_initiated_write: the drain runs on mailbox page views —
			// lazy processing a scheduled task could never do, because only
			// the owner's in-window secret opens the blob.
			$filed = SystemBase::server_initiated_write(function () use ($raw, $parsed, $domain_row, $msg) {
				if (DeliverabilityReportIngest::intercept(
						$this, $raw, $parsed, $domain_row, (string)$msg->get('iem_recipient')) === null) {
					return false;
				}
				$msg->permanent_delete();
				return true;
			});
			if ($filed) {
				return true;
			}
		}

		$bodies = $this->extractBodies($raw, $parsed);
		$subject = DocumentText::clip((string)($this->decodeMimeHeader($parsed['subject'] ?? '')), 4000);
		$sender  = $this->senderDisplayString($parsed);

		$owner_id = intval($msg->get('iem_sealed_owner_user_id'));
		$vault = ($owner_id > 0) ? $this->loadOwnerVault($owner_id, UserEncryptionVault::SCOPE_USER) : null;
		if ($vault === null) {
			// A relay-sealed row must have a vault owner; without one there is no key
			// to seal to. Leave pending — the owner may still be enrolling.
			throw new \RuntimeException('parsePendingMessage: no vault for owner ' . $owner_id . ' on message ' . $msg->key);
		}

		$alias = null;
		$alias_id = $msg->get('iem_iea_inbound_email_alias_id');
		if ($alias_id) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
			try { $alias = new InboundEmailAlias(intval($alias_id), TRUE); } catch (\Throwable $e) { $alias = null; }
		}

		// Seal the content columns under a fresh DEK and UPDATE the row (the same
		// helper receive-time ingest uses), then split attachments under that DEK.
		// The header block rides along — this is the row's one plaintext moment,
		// exactly like receive-time ingest (specs/mailbox_show_original_coverage.md).
		$dek = $this->sealMessageContent(intval($msg->key), $vault, $sender, $subject,
			$bodies['plain'], $bodies['html'], null, $this->rawHeaderBlock($raw),
			$this->addressListsFromHeaders($parsed['headers'] ?? array()));
		$this->persistRawAndManifest(intval($msg->key), $raw, (string)$bodies['html'], $alias, $dek);

		// The verdict now runs on the parsed plaintext, exactly as storeMessage
		// does — the relay stamps X-Spam inside the sealed raw, and the auth
		// verdicts were stored at pull time. Reuse the row's stored verdicts as the
		// auth signal so classifySpam sees the same inputs receive-time ingest
		// would. (specs/mailbox_relay_fix_pack.md § Fix 8.) Only here is the From
		// line known that a DMARC pass has to be for. The domain of the pass stands
		// in the first result line: the relay takes out every one a message arrives
		// with and puts its own on top.
		$auth = array(
			'dkim'   => (string)$msg->get('iem_dkim_result'),
			'spf'    => (string)$msg->get('iem_spf_result'),
			'dmarc'  => (string)$msg->get('iem_dmarc_result'),
			'dmarc_policy' => $msg->get('iem_dmarc_policy') ?: null,
			'source' => (string)$msg->get('iem_auth_source'),
		);
		$stamped = AuthenticationResults::extractHeaders($raw, 'authentication-results');
		$stamper = strtok((string)($stamped[0] ?? ''), " \t;");
		$auth = self::forShownSender(array(
			'dmarc_domain' => $stamper === false ? null : $this->authFromRelayMeta(
				array('authentication_results' => $stamped[0]), $stamper)['dmarc_domain'],
		) + $auth, $raw);
		$content_spam = $this->resolveContentSpam($raw);
		$decision = $this->spamDecision($alias, $auth, $content_spam, $parsed, $bodies);

		// Clear the pending state, discard the sealed raw blob, and record the spam
		// verdict/score — all via a TARGETED update: the sealed content columns
		// were just written behind the model's back, and save() reads every column
		// for its checks, sealed ones included.
		InboundEmailMessage::updateColumns(intval($msg->key), array(
			'iem_pending_parse'      => false,
			'iem_relay_sealed_raw'   => null,
			'iem_seal_attempt_time'  => null,   // DeferredIngest's note of the try
			'iem_dmarc_result'       => $auth['dmarc'],
			'iem_spam_verdict'       => $decision['verdict'],
			'iem_spam_reason'        => $decision['reason'],
			'iem_spam_meta'          => $decision['meta'],
			'iem_spam_score'         => $content_spam['score'],
			'iem_sender_fingerprint' => $decision['fingerprint'],
			'iem_sender_recorded'    => true,
		));
		if ($alias && $alias->key) {
			SpamSenderRecords::recordArrival(intval($alias->key), (string)$decision['fingerprint'],
				(string)$msg->get('iem_received_time'));
		}

		// The search index folds a pending row as a no-op (its content fields
		// did not exist); now they do, so the entry is owed a rebuild — the
		// refold queue is how content that appears behind the high-water mark
		// gets in. Best-effort by enqueueRefold's own contract.
		if (!empty($alias_id)) {
			MailboxIndex::enqueueRefold(intval($alias_id), intval($msg->key));
		}

		// Reload the row so the filter run sees the fully-parsed, sealed state (never
		// the stale pre-parse object, which would also re-save it). Filters match on
		// the plaintext in hand, never on the row's now-sealed columns.
		try {
			$fresh = new InboundEmailMessage(intval($msg->key), TRUE);
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_filters_class.php'));
			InboundEmailFilter::runForMessage($fresh, $parsed, $alias, [
				'sender' => $sender, 'from_line' => $parsed['from'] ?? '', 'subject' => $subject,
				'body_plain' => $bodies['plain'], 'body_html' => $bodies['html'],
			], $raw, $this);
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: deferred-ingest filter run failed for message ' . $msg->key . ': ' . $e->getMessage());
		}

		return true;
	}

	/**
	 * Store a pulled relay-sealed blob as a PENDING-PARSE row (specs/…hardened_ingest_relay §
	 * Phase 5.1). The raw is sealed to the owner's vault and cannot be opened while
	 * logged out, so only operational metadata + the sealed blob are stored now;
	 * threading and unread counts work, and DeferredIngest fills in the content at the
	 * next unlock. Dedup is keyed on the spool id (idempotent re-pull) and, as a
	 * backstop, the message-id unique constraint. $owner_id is the alias's single
	 * grantee (recorded so deferred ingest knows whose vault to unseal with).
	 * $authserv_id is the relay's mail hostname — see authFromRelayMeta().
	 *
	 * $client is set for a Fortress arrival the relay sealed in the browser's
	 * format (specs/client_custody_mail.md § R9): ['sealed_dek' => the
	 * `v2.edgeseal.mail.` key, 'vault' => the owner's mail vault, 'generation'
	 * => the generation that key belongs to]. The row takes that key as its own
	 * in the same transaction as the insert, so a row never exists under a key
	 * that does not open its body; the owner's browser parses it, not
	 * DeferredIngest.
	 */
	public function storeRelayPending(array $meta, string $sealed_raw, $domain, $alias, int $owner_id, ?string $authserv_id = null,
			?array $client = null): array {
		$recipient = strtolower(trim((string)($meta['recipient'] ?? '')));
		$message_id_header = trim((string)($meta['message_id'] ?? ''));
		$message_id_header = ($message_id_header !== '') ? DocumentText::clip((string)($message_id_header), 255) : null;

		$parsed = array('headers' => array(
			'references'  => (string)($meta['references'] ?? ''),
			'in-reply-to' => (string)($meta['in_reply_to'] ?? ''),
		));
		$thread_key = $this->computeThreadKey($parsed, $message_id_header);
		$auth = $this->authFromRelayMeta($meta, $authserv_id);

		// A Fortress arrival is parsed on the owner's device, which never shows the
		// server its From. The one relationship the server can still see is a reply
		// to mail the user sent, from the Message-IDs the relay carried in the
		// clear; it is noted now and read when the device's parse sets the verdict
		// (spamFromBrowserHeaders). Such a row has no sender for the backfill.
		$fortress_reply = ($client !== null && $alias && $alias->key
			&& SpamSenderRecords::repliesToComposed(intval($alias->key),
				SpamSenderRecords::referencedIds((string)($meta['references'] ?? ''), (string)($meta['in_reply_to'] ?? ''))));

		$row = array(
			'iem_ied_inbound_email_domain_id' => $domain->key,
			'iem_iea_inbound_email_alias_id'  => $alias ? $alias->key : null,
			'iem_sender'      => '',
			'iem_recipient'   => DocumentText::clip((string)($recipient), 500),
			'iem_subject'     => '',
			'iem_body_plain'  => '',
			'iem_body_html'   => '',
			'iem_raw_message' => '',
			'iem_message_id_header' => $message_id_header,
			'iem_thread_key'  => $thread_key,
			'iem_dkim_result'  => $auth['dkim'],
			'iem_spf_result'   => $auth['spf'],
			'iem_dmarc_result' => $auth['dmarc'],
			'iem_dmarc_policy' => $auth['dmarc_policy'] ?? null,
			'iem_auth_source'  => $auth['source'],
			'iem_size_bytes'  => intval($meta['size'] ?? 0),
			'iem_received_time' => (string)($meta['received_utc'] ?? gmdate('Y-m-d H:i:s')),
			'iem_pending_parse' => true,
			'iem_relay_sealed_raw' => $sealed_raw,
			'iem_relay_spool_id' => substr((string)($meta['spool_id'] ?? ''), 0, 255),
			'iem_sealed_owner_user_id' => $owner_id > 0 ? $owner_id : null,
			'iem_spam_reason' => $fortress_reply ? 'reply' : null,
			'iem_sender_recorded' => ($client !== null),
		);

		$db = DbConnector::get_instance()->get_db_link();
		$owns_transaction = ($client !== null && !$db->inTransaction());
		try {
			if ($owns_transaction) {
				$db->beginTransaction();
			}
			$saved = InboundEmailMessage::CreateEntry($row);
			if ($client !== null) {
				InboundEmailMessage::adoptRelayClientKey(intval($saved->key), (string)$client['sealed_dek'],
					$client['vault'], intval($client['generation']));
			}
			if ($owns_transaction) {
				$db->commit();
			}
			return array('message' => $saved, 'dedup' => false);
		} catch (\Throwable $e) {
			if ($owns_transaction && $db->inTransaction()) {
				$db->rollBack();
			}
			if ($this->isUniqueViolation($e) || $this->duplicateMessageExists($message_id_header, $row['iem_recipient'])) {
				return array('message' => null, 'dedup' => true);
			}
			throw $e;
		}
	}

	/**
	 * Store a message that arrived over Joinery Direct (docs/joinery_direct.md).
	 *
	 * Direct receives PARTS, not a MIME document, so this is deliberately not a
	 * detour through raw assembly: the body text, the HTML alternative and each
	 * attachment already arrive in the shape the database wants them, and
	 * reassembling a blob only to take it apart again would throw that away —
	 * along with the property that makes sender-side sealing worth having. Each
	 * part was sealed SEPARATELY to the same recipient key, so unlike PGP/MIME
	 * (which encrypts the whole tree into one opaque object) the structure
	 * survives encryption: attachments land as individual rows, listable and
	 * previewable, without anything having been readable in transit.
	 *
	 * $verified_direct is the gate's outcome, and it decides ELEVATION ONLY,
	 * never placement. A contact's message is elevated past content scoring —
	 * that is what the address book buys. A non-contact's is spam-scored and
	 * filter-sorted exactly as if it had arrived over SMTP, so the direct path
	 * bypasses the spam apparatus for no one; it is simply filed, never bounced
	 * and never returned to the sender.
	 *
	 * The envelope's vault key is present only on the deferred path (the sealed
	 * tiers, at unlock), where it opens the sealed parts. On the live path the
	 * parts arrived plaintext under TLS and it is null.
	 *
	 * @param array $meta  sender (the envelope's bare address), from_name, subject,
	 *                     recipient, message_id, references,
	 *                     in_reply_to, to, cc, reply_to, received_time
	 * @param array $parts ['body_plain'=>string, 'body_html'=>string,
	 *                      'attachments'=>[['filename','content_type','content_id',
	 *                                       'is_inline','bytes']]]
	 * @return array{message:?InboundEmailMessage,dedup:bool}
	 */
	public function storeDirectMessage(array $meta, array $parts, $alias, $domain, string $envelope_recipient,
			bool $verified_direct): array {
		// The address is the one the sending site signed; the header part gives
		// only a name to put beside it. An envelope sender that is not written as
		// an address is never shown as one.
		$envelope_sender = trim((string)($meta['sender'] ?? ''));
		$readable = LibraryFunctions::IsEmailShaped($envelope_sender);
		$verified_direct = $verified_direct && $readable;
		$sender = MailAddressList::senderText(
			$readable ? array('name' => (string)($meta['from_name'] ?? ''), 'email' => $envelope_sender) : null,
			DirectProtocol::domainOf($envelope_sender));
		$subject = DocumentText::clip((string)((string)($meta['subject'] ?? '')), 4000);
		$body_plain = (string)($parts['body_plain'] ?? '');
		$body_html  = (string)($parts['body_html'] ?? '');
		$attachments = is_array($parts['attachments'] ?? null) ? $parts['attachments'] : array();

		$message_id_header = trim((string)($meta['message_id'] ?? ''));
		$message_id_header = ($message_id_header === '') ? null : DocumentText::clip($message_id_header, 255);
		$thread_key = $this->computeThreadKey(array('headers' => array(
			'references'  => (string)($meta['references'] ?? ''),
			'in-reply-to' => (string)($meta['in_reply_to'] ?? ''),
		)), $message_id_header);

		// The instance signature IS the authentication here, and it is stronger
		// than DKIM/SPF: mandatory, over the exact bytes, and verified against a
		// key the sending domain publishes. The legacy verdict columns have
		// nothing honest to say about a message that never crossed SMTP, so they
		// record 'unverified' and the SOURCE names what actually vouched.
		$auth = array('dkim'=>'unverified', 'spf'=>'unverified', 'dmarc'=>'unverified', 'source'=>'joinery_direct');

		// A self-addressed send reconciles here too, on the same terms as the SMTP
		// store above: Direct discovery can resolve a domain this very deployment
		// hosts, so a message can leave over the channel and arrive back at the
		// mailbox that composed it. The composer's row is the message either way,
		// and a store path that opted out of the rule would put it in the
		// conversation twice on one transport and once on the other.
		if ($alias && $alias->key && $message_id_header !== null) {
			$composed_id = $this->composedMessageId(intval($alias->key), $message_id_header);
			if ($composed_id > 0) {
				InboundEmailMessage::markSelfDelivered($composed_id, $auth);
				return array('message' => null, 'dedup' => true);
			}
		}

		// Consent elevates past scoring; anything else is judged exactly as SMTP
		// mail would be, by the same verdict order. Sender-sealed content carries
		// no scanner verdict — no machine in the path could read it — so the
		// classifier here is the first thing to read the content, which is
		// inherent to the guarantee.
		$content_spam = array('signal' => 'none', 'score' => null, 'source' => null);
		$direct_parsed = array('from' => $sender, 'from_email' => $readable ? $envelope_sender : '',
			'headers' => array('references' => (string)($meta['references'] ?? ''),
				'in-reply-to' => (string)($meta['in_reply_to'] ?? '')));
		$decision = $this->spamDecision($alias, $auth, $content_spam, $direct_parsed,
			array('plain' => $body_plain, 'html' => $body_html), true, $subject);
		if ($verified_direct) {
			$decision['verdict'] = $this->spamFilingEnabled() ? InboundEmailMessage::SPAM_VERDICT_HAM : null;
			$decision['reason'] = $this->spamFilingEnabled() ? 'contact' : null;
		}

		$owner_id = $this->attachmentOwnerId($alias);
		// Identical posture rule and identical refusal to the SMTP store above —
		// a Direct sender gets a retryable error and keeps the message.
		$seal = $this->resolveSealTarget($alias, $domain);
		$sealing = $seal['sealing'];
		$vault = $seal['vault'];
		$for_browser = $sealing && InboundEmailMessage::isBrowserVault($vault);

		$size_bytes = strlen($body_plain) + strlen($body_html);
		foreach ($attachments as $attachment) {
			$size_bytes += strlen((string)($attachment['bytes'] ?? ''));
		}

		// The sender's header part carries To / Cc / Reply-To
		// (MailDirectHandler::buildParts), already in canonical form by way of
		// parseHeaderPart.
		$lists = $this->addressListsFromHeaders(array(
			'to' => (string)($meta['to'] ?? ''), 'cc' => (string)($meta['cc'] ?? ''),
			'reply-to' => (string)($meta['reply_to'] ?? '')));

		$row = array(
			'iem_ied_inbound_email_domain_id' => $domain->key,
			'iem_iea_inbound_email_alias_id'  => $alias ? $alias->key : null,
			'iem_sender'      => $sealing ? '' : $sender,
			'iem_recipient'   => DocumentText::clip((string)(strtolower($envelope_recipient)), 500),
			'iem_subject'     => $sealing ? '' : $subject,
			'iem_body_plain'  => $sealing ? '' : $body_plain,
			'iem_body_html'   => $sealing ? '' : $body_html,
			'iem_raw_message' => '',
			'iem_message_id_header' => $message_id_header,
			'iem_thread_key'  => $thread_key,
			'iem_direction'   => 'inbound',
			'iem_dkim_result'  => $auth['dkim'],
			'iem_spf_result'   => $auth['spf'],
			'iem_dmarc_result' => $auth['dmarc'],
			'iem_dmarc_policy' => $auth['dmarc_policy'] ?? null,
			'iem_auth_source'  => $auth['source'],
			'iem_spam_verdict' => $decision['verdict'],
			'iem_spam_reason'  => $decision['reason'],
			'iem_spam_meta'    => $decision['meta'],
			'iem_spam_score'   => $content_spam['score'],
			'iem_sender_fingerprint' => $decision['fingerprint'],
			'iem_sender_recorded' => true,
			'iem_size_bytes'   => $size_bytes,
			'iem_transport'    => 'joinery_direct',
			// The mark is applied by the RECEIVER from verified transport plus
			// contact membership, never from anything in the message, which is
			// what makes it unforgeable from content.
			'iem_direct_verified' => $verified_direct,
			'iem_received_time' => (string)($meta['received_time'] ?? '') !== ''
				? $meta['received_time'] : gmdate('Y-m-d H:i:s'),
		) + $this->addressListColumns($lists, $sealing);

		// One transaction, exactly as the SMTP store uses: a committed row always
		// carries its attachments, so a dedup hit genuinely means "fully stored".
		$db = DbConnector::get_instance()->get_db_link();
		$owns_tx = !$db->inTransaction();
		if ($owns_tx) {
			$db->beginTransaction();
		}

		try {
			$msg = InboundEmailMessage::CreateEntry($row);
			if ($alias && $alias->key) {
				SpamSenderRecords::recordArrival(intval($alias->key), (string)$decision['fingerprint'], $row['iem_received_time']);
			}
		} catch (\Throwable $e) {
			if ($owns_tx && $db->inTransaction()) {
				$db->rollBack();
			}
			if ($this->isUniqueViolation($e)
					|| $this->duplicateMessageExists($message_id_header, $row['iem_recipient'], 'inbound')) {
				// Local bytes win (specs/mailbox_attachment_byte_custody.md):
				// Direct delivered the decoded parts, so if the stored copy is an
				// IMAP reference they land as its Files. Never throws, and a
				// no-op for a self-contained copy.
				if (!empty($attachments)) {
					$dup_id = $this->duplicateMessageId($message_id_header, $row['iem_recipient'], 'inbound');
					if ($dup_id !== null) {
						AttachmentByteCustody::adoptParts($dup_id, $attachments, $this);
					}
				}
				$this->logTransaction(array('from' => $sealing ? '' : $sender), $alias,
					InboundEmailLog::STATUS_STORED, $envelope_recipient,
					'duplicate (Message-ID already stored)', null, $domain->key);
				return array('message' => null, 'dedup' => true);
			}
			throw $e;
		}

		try {
			$dek = null;
			if ($sealing) {
				$dek = $this->sealMessageContent(intval($msg->key), $vault, $sender, $subject, $body_plain, $body_html,
					null, null, $lists);
			}
			$manifest = $this->storeDirectAttachments(intval($msg->key), $attachments, $body_html, $owner_id, $dek, $for_browser);
			if ($for_browser) {
				InboundEmailMessage::sealFortressDerived(intval($msg->key), $vault, $dek, array(
					'sender' => $sender, 'subject' => $subject, 'body_plain' => $body_plain, 'body_html' => $body_html,
				), $manifest);
			}
			if ($owns_tx) {
				$db->commit();
			}
		} catch (\Throwable $e) {
			if ($owns_tx && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}

		// Filters match on the plaintext in hand, never on the row's now-sealed
		// columns — ingest runs with no unlock window on the live path.
		try {
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_filters_class.php'));
			InboundEmailFilter::runForMessage($msg, array('headers' => array(), 'from' => $sender), $alias, array(
				'sender' => $sender, 'subject' => $subject,
				'body_plain' => $body_plain, 'body_html' => $body_html,
			), function () use ($sender, $envelope_recipient, $subject, $body_plain, $body_html, $message_id_header, $attachments) {
				return $this->composeRawForForward($sender, strtolower($envelope_recipient), $subject,
					$body_plain, $body_html, (string)$message_id_header, $attachments);
			}, $this);
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: Direct filter run failed for message ' . $msg->key . ': ' . $e->getMessage());
		}

		// A Direct delivery was invisible on the Logs tab; log it exactly as an
		// SMTP store does. The stored MESSAGE ROW is what the per-domain volume cap
		// counts (countStoresInWindow), so a Direct delivery already counts toward
		// that cap; this row makes the delivery itself auditable. The sender is kept
		// out of the log for a sealed message, matching the sealed row.
		$this->logTransaction(array('from' => $sealing ? '' : $sender), $alias,
			InboundEmailLog::STATUS_STORED, $envelope_recipient, null, null, $domain->key, intval($msg->key));

		return array('message' => $msg, 'dedup' => false);
	}

	/**
	 * Write one attachment row per delivered part, minting a private File for
	 * each — the same lean-record shape the MIME split produces, reached without
	 * a MIME document to split.
	 *
	 * $dek is the message's per-item DEK, non-null only when the body was
	 * sealed; attachments seal under the SAME key, exactly as on the SMTP path,
	 * and on a Fortress row ($for_browser) in the same shape
	 * extractAttachmentsToFiles() gives one.
	 *
	 * @return array manifest entries (InboundEmailMessage::manifestEntry())
	 */
	private function storeDirectAttachments(int $message_id, array $attachments, string $html, int $owner_id,
			?string $dek, bool $for_browser = false): array {
		if (empty($attachments)) {
			return array();
		}
		// Inline is what this body shows (InlineParts), not the sender's flag:
		// a peer on an older release may still send the old rule's answer.
		$shown = InlineParts::referencedIds($html);
		$sealing = ($dek !== null);
		$for_browser = $sealing && $for_browser;

		$created_files = array();
		$rows = array();
		$manifest = array();
		try {
			foreach (array_values($attachments) as $index => $attachment) {
				$bytes = (string)($attachment['bytes'] ?? '');
				$name  = trim((string)($attachment['filename'] ?? ''));
				$name  = $name !== '' ? DocumentText::clip((string)($name), 500) : null;
				$type  = trim((string)($attachment['content_type'] ?? '')) ?: 'application/octet-stream';
				$cid   = trim((string)($attachment['content_id'] ?? ''));
				// The manifest carries a part index rather than a MIME section
				// number; it is the same job — naming which part a row describes.
				$mime_part = 'direct.' . $index;

				$original_size = strlen($bytes);
				if ($sealing) {
					$bytes = InboundEmailMessage::sealAttachmentBytes($bytes, $dek, $message_id, $mime_part, $for_browser);
				}
				$stored_type = $for_browser ? InboundEmailMessage::FORTRESS_FILE_TYPE : $type;

				$file = File::createFromBytes(
					$bytes,
					$for_browser ? InboundEmailMessage::fortressAttachmentName($message_id, $mime_part)
						: ($name !== null ? $name : 'attachment'),
					$stored_type,
					$owner_id,
					array('fil_private' => true, 'fil_source' => AttachmentByteCustody::FILE_SOURCE)
				);
				if ($sealing) {
					// The on-disk bytes are ciphertext, so type detection saw noise —
					// restore the content type for the reader.
					$file->set('fil_type', substr($stored_type, 0, 128));
					$file->save();
				}
				$created_files[] = $file;

				$content_id = $cid !== '' ? DocumentText::clip((string)(trim($cid, '<>')), 255) : null;
				$rows[] = array(
					'ima_iem_inbound_email_message_id' => $message_id,
					'ima_filename'     => $for_browser ? '' : $name,
					'ima_content_type' => $for_browser ? '' : DocumentText::clip((string)($type), 255),
					'ima_size_bytes'   => $original_size,
					'ima_mime_part'    => substr($mime_part, 0, 40),
					'ima_encoding'     => 'binary', // no base64: parts transfer as bytes
					'ima_content_id'   => $for_browser ? '' : $content_id,
					'ima_is_inline'    => InlineParts::isInline($cid, $shown),
					'ima_inline_by_body' => true,
					'ima_fil_file_id'  => intval($file->key),
					'ima_is_sealed'    => $sealing,
				);
				$manifest[] = array('filename' => $name, 'content_type' => DocumentText::clip((string)($type), 255),
					'content_id' => $content_id);
			}

			foreach ($rows as $i => $row) {
				$att = InboundMessageAttachment::CreateEntry($row);
				$manifest[$i] = InboundEmailMessage::manifestEntry(intval($att->key), $manifest[$i]['filename'],
					$manifest[$i]['content_type'], $manifest[$i]['content_id'], (string)$row['ima_mime_part'],
					(bool)$row['ima_is_inline'], intval($row['ima_size_bytes']));
			}
		} catch (\Throwable $e) {
			foreach ($created_files as $file) {
				try { $file->permanent_delete(); } catch (\Throwable $ignore) {}
			}
			$this->deleteManifestRows($message_id);
			throw $e;
		}
		return $manifest;
	}

	/**
	 * Turn the relay's forwarded Authentication-Results (carried in the .meta
	 * sidecar) into verdict columns — the relay is a trusted verdict source
	 * (specs/…hardened_ingest_relay § Phase 5.3), parsed exactly like the milter
	 * path but tagged source='relay'. Falls back to 'unverified' when the relay
	 * stamped nothing trustworthy.
	 *
	 * $authserv_id is the name whose stamps to trust, and it is the RELAY's mail
	 * hostname — the relay's rspamd verified this message, so the relay is the
	 * authserv-id on the line worth trusting. It pairs exactly with the relay's
	 * rspamd stripping every Authentication-Results line a message arrives with
	 * (rspamd_stateless.sh, milter_headers.conf) before it stamps its own: the
	 * one name a forger cannot smuggle in is the one name accepted here.
	 *
	 * Omitting it falls back to this deployment's own mail hostname, which is
	 * correct only where the relay is colocated (the two names are then the same
	 * host). A fronting relay — self-hosted or a fleet slot — always carries its
	 * own name, so callers holding the relay row must pass it; otherwise nothing
	 * ever matches and every relayed message records 'unverified'.
	 *
	 * `dmarc_domain` in the answer is the domain the relay names beside a DMARC
	 * pass. What the pass is worth is decided where the From line is known
	 * (forShownSender).
	 *
	 * @param array       $meta        The .meta sidecar the sealer wrote.
	 * @param string|null $authserv_id The relay's mail hostname; null = this box's.
	 */
	public function authFromRelayMeta(array $meta, ?string $authserv_id = null): array {
		$default = array('dkim'=>'unverified','spf'=>'unverified','dmarc'=>'unverified','dmarc_policy'=>null,'dmarc_domain'=>null,'source'=>'none');

		// The relay records EVERY Authentication-Results header in document order.
		// Milters prepend, so the trusted (milter-stamped) verdicts are the earliest
		// entries; a sender-forged A-R sits below. Walk top-down and take the FIRST
		// verdict per method from a header whose authserv-id is the trusted one —
		// first-wins
		// mirrors the milter prepend and never lets a lower forged line beat it.
		// (specs/mailbox_relay_fix_pack.md § Fix 2.) Back-compat: tolerate a legacy
		// single string.
		$list = $meta['authentication_results'] ?? array();
		if (is_string($list)) {
			$list = ($list === '') ? array() : array($list);
		}
		if (!is_array($list) || empty($list)) {
			return $default;
		}

		$authserv_id = strtolower(trim((string)$authserv_id));
		if ($authserv_id === '') {
			$authserv_id = strtolower(trim((string)$this->settings->get_setting('mailbox_mail_hostname')));
		}
		if ($authserv_id === '') {
			return $default; // nothing to match against; trust nothing
		}
		$verdict = array('dkim'=>null, 'spf'=>null, 'dmarc'=>null);
		// The DMARC policy and domain belong to the dmarc verdict they came with: taken
		// from the same first line that supplied the dmarc verdict, never from a later one.
		$dmarc_policy = null;
		$dmarc_domain = null;
		$matched = false;

		foreach ($list as $ar) {
			$ar = trim((string)$ar);
			if ($ar === '') {
				continue;
			}
			$synthetic = "Authentication-Results: " . $ar . "\r\n\r\n";
			$parsed = AuthenticationResults::fromMessage($synthetic, $authserv_id);
			if ($parsed === null) {
				continue; // authserv-id mismatch — untrusted (e.g. a forged line)
			}
			$matched = true;
			foreach (array('dkim', 'spf', 'dmarc') as $method) {
				if ($verdict[$method] === null) {
					$val = $parsed->$method();
					if ($val !== null && $val !== '') {
						$verdict[$method] = $val;
						if ($method === 'dmarc') {
							$dmarc_policy = $parsed->dmarcPolicy();
							$dmarc_domain = $parsed->dmarcDomain();
						}
					}
				}
			}
			if ($verdict['dkim'] !== null && $verdict['spf'] !== null && $verdict['dmarc'] !== null) {
				break;
			}
		}

		if (!$matched) {
			return $default;
		}
		return array(
			'dkim'   => $verdict['dkim']  ?: 'none',
			'spf'    => $verdict['spf']   ?: 'none',
			'dmarc'  => $verdict['dmarc'] ?: 'none',
			'dmarc_policy' => $dmarc_policy,
			'dmarc_domain' => $dmarc_domain,
			'source' => 'relay',
		);
	}

	/**
	 * A DMARC pass says that the domain it names stands behind the message. It
	 * says nothing about another address, so where the message shows one that is
	 * not of that domain, or names no single sender, the pass counts as none. A
	 * fail stays a fail, and nothing becomes one here.
	 *
	 * The relay and our own milter name the domain. A webhook provider does not:
	 * its pass is for the From line it read, and stands while that line names one
	 * sender.
	 *
	 * @param array $auth readAuthResults() or authFromRelayMeta()
	 */
	private static function forShownSender(array $auth, string $raw_email): array {
		$domain = (string)($auth['dmarc_domain'] ?? '');
		unset($auth['dmarc_domain']);
		if (strtolower((string)$auth['dmarc']) !== 'pass') {
			return $auth;
		}
		$one = MailAddressList::oneSender(MailAddressList::fromLine(AuthenticationResults::extractHeaders($raw_email, 'from')));
		$shown = strtolower((string)substr((string)strrchr($one['email'] ?? '', '@'), 1));
		$named = in_array($auth['source'], array('milter', 'relay'), true);
		if ($shown === '' || ($named && ($domain === '' || !str_ends_with('.' . $shown, '.' . $domain)))) {
			$auth['dmarc'] = 'none';
		}
		return $auth;
	}

	/**
	 * The owner's vault for $scope, or null when they hold none: the
	 * server-custody `user` vault for Private mail, the client-custody `mail`
	 * vault for Fortress mail (specs/client_custody_mail.md § R1).
	 */
	private function loadOwnerVault(int $owner_id, string $scope) {
		return InboundEmailMessage::loadSealVault($owner_id, $scope);
	}

	/**
	 * Whose key this message seals to, resolved BEFORE any row is written — the
	 * one answer every ingress path uses so they can never disagree about
	 * whether a message is sealed or who holds it.
	 *
	 * Returns ['sealing' => bool, 'vault' => ?UserEncryptionVault,
	 *          'owner_id' => ?int].
	 *
	 * The posture comes from the MAILBOX (specs/mailbox_connect_flow.md § D) —
	 * its own level when it has one, the domain's otherwise — and mail with no
	 * mailbox asks the domain, which is whose mail it is. Which of the owner's
	 * vaults it seals to is the message model's per-row answer
	 * (InboundEmailMessage::sealScopeFor): the `mail` vault at Fortress, whose
	 * secret only the owner's devices hold, the `user` vault at Private.
	 *
	 * @throws MailboxSealTargetMissing when the mailbox seals but no key resolves.
	 */
	public function resolveSealTarget($alias, $domain): array {
		$alias_id  = ($alias && $alias->key) ? intval($alias->key) : null;
		$domain_id = ($domain && $domain->key) ? intval($domain->key) : null;

		$seals = ($alias_id !== null) ? $alias->seals_content()
			: ($domain && $domain->key && $domain->seals_content());
		if (!$seals) {
			return array('sealing' => false, 'vault' => null, 'owner_id' => null);
		}

		$scope = InboundEmailMessage::sealScopeFor($alias_id, $domain_id);
		$owner_id = InboundEmailMessage::sealOwnerUserId($alias_id, $domain_id);
		$vault = ($owner_id !== null) ? $this->loadOwnerVault($owner_id, $scope) : null;
		if ($vault === null) {
			// Decline rather than downgrade. Naming the mailbox matters: this
			// message is being held, and the operator needs to know which mailbox
			// to repair before the sender's own retry window runs out.
			$where = ($alias_id !== null && $alias->key)
				? $alias->get_full_address()
				: (($domain && $domain->key) ? (string)$domain->get('ied_domain') : 'this mailbox');
			$which = ($scope === UserEncryptionVault::SCOPE_USER) ? 'a vault' : 'a ' . VaultScopes::labelFor($scope);
			throw new MailboxSealTargetMissing(
				'Refusing to store mail for ' . $where . ' unprotected: it is a protected mailbox with '
				. ($owner_id === null ? 'no single member to seal to' : 'a member who holds no '
					. (($scope === UserEncryptionVault::SCOPE_USER) ? 'vault' : VaultScopes::labelFor($scope)))
				. '. The message stays where it is and will be delivered once the mailbox has one member '
				. 'with ' . $which . '.');
		}
		return array('sealing' => true, 'vault' => $vault, 'owner_id' => $owner_id);
	}

	/**
	 * Seal a just-inserted message's content columns and UPDATE the row.
	 * Returns the per-message DEK (raw bytes) so the caller can also seal this
	 * message's attachments under the SAME key.
	 */
	private function sealMessageContent(int $message_id, $vault, string $sender, string $subject, string $body_plain, string $body_html, ?string $recipient = null, ?string $raw_headers = null, array $lists = array()): string {
		// On an INBOUND row iem_recipient is the receiving alias address — routing
		// metadata, not content — so it stays cleartext exactly as storeMessage wrote
		// it at insert. $recipient is non-null only for a COMPOSED row (imported Sent
		// mail), where the address list is genuinely content and the read path expects
		// ciphertext. $lists carries the To / Cc header lists (iem_to / iem_cc), which
		// are content on every direction.
		return InboundEmailMessage::sealAndPersistContent($message_id, $vault, $sender,
			(string)$recipient, $subject, $body_plain, $body_html, $recipient !== null,
			'', null, null, $raw_headers,
			(string)($lists['to'] ?? ''), (string)($lists['cc'] ?? ''), (string)($lists['reply_to'] ?? ''));
	}

	/**
	 * The To, Cc and Reply-To lists from a parsed header set, in MailAddressList's
	 * canonical form — what iem_to / iem_cc / iem_reply_to hold. '' when the
	 * header is absent.
	 *
	 * @return array{to:string,cc:string,reply_to:string}
	 */
	public function addressListsFromHeaders(array $headers): array {
		return array(
			'to' => MailAddressList::fromHeader($headers['to'] ?? ''),
			'cc' => MailAddressList::fromHeader($headers['cc'] ?? ''),
			'reply_to' => MailAddressList::fromHeader($headers['reply-to'] ?? ''),
		);
	}

	/** iem_to / iem_cc / iem_reply_to column values for a row insert: NULL for an empty list. */
	private function addressListColumns(array $lists, bool $sealing): array {
		return array(
			'iem_to' => ($sealing || $lists['to'] === '') ? null : $lists['to'],
			'iem_cc' => ($sealing || $lists['cc'] === '') ? null : $lists['cc'],
			'iem_reply_to' => ($sealing || ($lists['reply_to'] ?? '') === '') ? null : $lists['reply_to'],
		);
	}

	/**
	 * Store a freshly-inserted push message as a LEAN RECORD: split every
	 * non-text MIME part into a private File and link it from the manifest,
	 * retaining NO raw (specs/implemented/inbound_email_attachment_storage.md).
	 *
	 * All-or-nothing per message:
	 *  - Happy path — every part extracts to a File: the manifest links each and
	 *    the raw is not persisted (iem_raw_storage_driver stays 'inline', body
	 *    empty; getRawMessage() then returns null).
	 *  - Failure path — any File write fails (disk full, the pressure this design
	 *    relieves): roll back this message's Files + manifest rows, then fall back
	 *    to today's raw storage — RawMessageStore::write() the raw with a
	 *    section-pointer manifest, and if that fails too, an inline write.
	 *
	 * A message lands in whichever shape succeeded; when none did (the database
	 * takes neither), this throws and the caller's transaction takes the row with
	 * it, so the sender is asked to come again and is never told it was stored.
	 * The fallback is logged (a distinct marker) so an operator sees disk pressure.
	 *
	 * Each shape is tried behind a savepoint: a statement the database refused
	 * leaves the caller's whole transaction broken, and the commit of a broken
	 * transaction answers yes and keeps nothing.
	 *
	 * $dek: the message's per-item DEK (raw bytes), non-null only when
	 * sealMessageContent() sealed the message body — attachments seal under
	 * the SAME key (specs/implemented/inbound_email_encryption_at_rest.md § 5.1).
	 * A sealed message's raw fallback is itself SEALED (one AEAD blob under the
	 * DEK, iem_raw_sealed = true) before it reaches the raw store — the raw
	 * path never writes a sealed mailbox's plaintext to disk, and the message
	 * keeps the same durability a plaintext mailbox gets.
	 *
	 * A Fortress row ($for_browser) has no raw fallback: no raw is ever kept for
	 * it (specs/client_custody_mail.md § R2), so a failed split throws and the
	 * caller's transaction takes the row with it — the sender retries later.
	 *
	 * @return array the attachment manifest entries (InboundEmailMessage::manifestEntry())
	 *               the lean record wrote; empty on the raw fallback
	 */
	protected function persistRawAndManifest(int $message_id, string $raw_email, string $html, $alias = null,
			?string $dek = null, bool $for_browser = false): array {
		try {
			// lean record: Files written, manifest linked, no raw retained
			return DbConnector::savepoint('mail_parts', function () use ($message_id, $raw_email, $html, $alias, $dek, $for_browser) {
				return $this->extractAttachmentsToFiles($message_id, $raw_email, $html, $alias, $dek, $for_browser);
			});
		} catch (\Throwable $e) {
			// extractAttachmentsToFiles() rolled back its own Files + manifest rows, and the savepoint what it could not.
			if ($for_browser) {
				error_log('INBOUND_FORTRESS_ATTACHMENT_EXTRACTION_FAILED message_id=' . $message_id
					. ' (deferring: a Fortress message keeps no raw): ' . $e->getMessage());
				throw new \RuntimeException('Attachment extraction failed for an end-to-end mailbox, which keeps no '
					. 'raw copy to fall back on; the message is deferred for retry.', 0, $e);
			}
			error_log('INBOUND_ATTACHMENT_EXTRACTION_FAILED message_id=' . $message_id
				. ' (falling back to raw storage): ' . $e->getMessage());
		}

		$this->keepWhole($message_id, $raw_email, $html, $dek);
		return array();
	}

	/**
	 * Keep the whole message as it came, with a list of its attachments that
	 * points into it: what a message that is not split into Files stands on.
	 */
	private function keepWhole(int $message_id, string $raw_email, string $html, ?string $dek): void {
		if ($dek !== null) {
			// A sealed message: seal the whole RFC822 as one AEAD blob under the
			// same message DEK before it hits the raw store. The section-pointer
			// manifest is parsed from the in-memory plaintext as usual;
			// getRawMessage() opens the blob in-window (iem_raw_sealed), so the
			// download/forward paths keep working exactly like the plaintext
			// one — just gated on the owner's unlock window. The sealed
			// mailbox loses nothing a plaintext mailbox would have kept.
			$sealed_raw = (new VaultCrypto())->sealField($raw_email, $dek, InboundEmailMessage::rawAd($message_id));
			$this->persistRawFallback($message_id, $sealed_raw);
			DbConnector::get_instance()->get_db_link()
				->prepare('UPDATE iem_inbound_email_messages SET iem_raw_sealed = true WHERE iem_inbound_email_message_id = ?')
				->execute([$message_id]);
		} else {
			$this->persistRawFallback($message_id, $raw_email);
		}
		$this->writeManifestBeside($message_id, $raw_email, $html);
	}

	/** The beginning of each text, as text every database takes, under a line that says so. */
	private static function cutBodies(array $bodies): array {
		$say = 'The text of this message could not be stored whole. This is its beginning. Show original has all of it.';
		$cut = function (string $text): string {
			return mb_substr(DocumentText::clip($text, 4 * self::CUT_TEXT_CHARS), 0, self::CUT_TEXT_CHARS);
		};
		$html = $cut((string)$bodies['html']);
		return array('plain' => '[' . $say . "]\n\n" . $cut((string)$bodies['plain']),
			'html' => $html === '' ? '' : '<p>[' . $say . ']</p>' . $html);
	}

	/**
	 * The lean-record split. MIME-parse the raw, and for each non-text part mint
	 * a private File (owner-or-admin via fil_private) and a manifest row linking
	 * it. Throws on any failure AFTER rolling back every File + manifest row it
	 * created for this message, so the caller's fallback starts from a clean slate.
	 *
	 * Files are created first (the failure-prone step — disk I/O); the manifest
	 * rows are written only once every File exists, so a partial File failure
	 * never leaves dangling links.
	 *
	 * On a Fortress row ($for_browser) the bytes seal in the browser's format
	 * under the same DEK, and nothing about the file is written in the clear:
	 * the File is named by message and part, typed octet-stream, and the ima_
	 * name, type and Content-ID are blank — the returned manifest carries them
	 * into the row's sealed iem_attachment_manifest.
	 *
	 * @return array manifest entries (InboundEmailMessage::manifestEntry()), one per row written
	 */
	private function extractAttachmentsToFiles(int $message_id, string $raw_email, string $html, $alias,
			?string $dek = null, bool $for_browser = false): array {
		$owner_id = $this->attachmentOwnerId($alias);
		$parts    = $this->partsToStore($raw_email);
		$shown    = InlineParts::referencedIds($html);
		$sealing  = ($dek !== null);
		$for_browser = $sealing && $for_browser;

		$created_files = array(); // File[] — for rollback
		$rows = array();          // pending ima_ row arrays
		$manifest = array();

		$may_ask = MimeSniffer::$may_ask;
		MimeSniffer::$may_ask = self::TYPES_ASKED;
		try {
			// Phase 1: mint a private File per part (all-or-nothing).
			foreach ($parts as $part) {
				$bytes = (string)$part->getContents();
				$cid   = $part->getContentId();
				$isInline = InlineParts::isInline($cid, $shown);
				$name = $part->getName() ? DocumentText::clip((string)($part->getName()), 500) : null;
				$type = (string)$part->getType() ?: 'application/octet-stream';
				$mime_part = (string)$part->getMimeId();

				// Encryption at rest: with a DEK in hand, seal this part's bytes
				// under it before the File is written — the File then stores
				// ciphertext, and fil_source is the marker the decrypt hook
				// (MailboxVaultHooks) keys on.
				$original_size = strlen($bytes);
				if ($sealing) {
					$bytes = InboundEmailMessage::sealAttachmentBytes($bytes, $dek, $message_id, $mime_part, $for_browser);
				}
				$stored_type = $for_browser ? InboundEmailMessage::FORTRESS_FILE_TYPE : $type;

				// No resize()/variants — email attachments are served as their
				// original; skipping resize is exactly the small-VPS relief.
				$file = File::createFromBytes(
					$bytes,
					$for_browser ? InboundEmailMessage::fortressAttachmentName($message_id, $mime_part)
						: ($name !== null ? $name : 'attachment'),
					$stored_type,
					$owner_id,
					array('fil_private' => true, 'fil_source' => AttachmentByteCustody::FILE_SOURCE)
				);
				if ($sealing) {
					// createFromBytes()/save() detects fil_type from the on-disk bytes,
					// which are now ciphertext (never a recognizable magic-byte
					// signature) — restore the content-type the caller supplied,
					// so the reader shows the correct type once the hook decrypts.
					$file->set('fil_type', substr($stored_type, 0, 128));
					$file->save();
				}
				$created_files[] = $file;

				$content_id = $cid ? DocumentText::clip((string)(trim($cid, '<>')), 255) : null;
				$rows[] = array(
					'ima_iem_inbound_email_message_id' => $message_id,
					'ima_filename'     => $for_browser ? '' : $name,
					'ima_content_type' => $for_browser ? '' : DocumentText::clip((string)($type), 255),
					'ima_size_bytes'   => $original_size,
					'ima_mime_part'    => substr((string)$part->getMimeId(), 0, 40),
					'ima_encoding'     => substr($this->partTransferEncoding($part), 0, 40),
					'ima_content_id'   => $for_browser ? '' : $content_id,
					'ima_is_inline'    => $isInline,
					'ima_inline_by_body' => true,
					'ima_fil_file_id'  => intval($file->key),
					// Per-file sealed state — every reader of the File bytes keys
					// on this (InboundEmailMessage::openSealedAttachment).
					'ima_is_sealed'    => $sealing,
				);
				$manifest[] = array('filename' => $name, 'content_type' => DocumentText::clip((string)($type), 255),
					'content_id' => $content_id);
			}

			// Phase 2: write the manifest rows now every File exists.
			foreach ($rows as $i => $row) {
				$att = InboundMessageAttachment::CreateEntry($row);
				$manifest[$i] = InboundEmailMessage::manifestEntry(intval($att->key), $manifest[$i]['filename'],
					$manifest[$i]['content_type'], $manifest[$i]['content_id'], (string)$row['ima_mime_part'],
					(bool)$row['ima_is_inline'], intval($row['ima_size_bytes']));
			}
		} catch (\Throwable $e) {
			foreach ($created_files as $f) {
				try { $f->permanent_delete(); } catch (\Throwable $ignore) {}
			}
			$this->deleteManifestRows($message_id);
			throw $e;
		} finally {
			MimeSniffer::$may_ask = $may_ask;
		}
		return $manifest;
	}

	/**
	 * The parts that become Files: a message's attachments, or the message
	 * itself as its one attachment where MimeParse refuses it or it has more than
	 * MAX_FILES. Only storing asks here. Whoever matches parts to a list that
	 * exists already asks enumerateNonTextParts().
	 *
	 * @return Horde_Mime_Part[]
	 */
	private function partsToStore(string $raw_email): array {
		try {
			$parts = $this->enumerateNonTextParts($raw_email);
			if (count($parts) <= self::MAX_FILES) {
				return $parts;
			}
			$why = 'it has ' . count($parts) . ' attachments';
		} catch (MimeParseHazardException $e) {
			$why = $e->getMessage();
		}
		error_log('InboundEmailRouter: a message is stored with itself as its one attachment: ' . $why);
		$whole = new Horde_Mime_Part();
		$whole->setType('message/rfc822');
		$whole->setDisposition('attachment');
		$whole->setName(self::WHOLE_MESSAGE_NAME);
		$whole->setMimeId(self::WHOLE_MESSAGE_PART);
		$whole->setContents($raw_email, array('encoding' => 'binary'));
		return array($whole);
	}

	/**
	 * The user who owns a message's attachment Files. With fil_private the owner
	 * IS the access subject, at no staff level anybody else (the tag is
	 * owner_only), so this decides who can see them:
	 *  - a single-grantee alias (an individual mailbox) → that user, so a
	 *    permission-0 owner sees their own attachments;
	 *  - a shared alias (several grantees) or an ownerless catch-all/NULL alias →
	 *    User::USER_SYSTEM, which matches no human, so only admins see them
	 *    (the accepted shared-mailbox tradeoff; see the spec's Access model).
	 *
	 * Public for the same reason enumerateNonTextParts() is: a File adopted onto
	 * an existing message later (specs/mailbox_attachment_byte_custody.md) has to
	 * be visible to exactly the same people as one the receive path minted, and
	 * two copies of this rule would eventually disagree.
	 */
	public function attachmentOwnerId($alias): int {
		if ($alias && $alias->key) {
			$grantees = InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key));
			if (count($grantees) === 1) {
				return intval($grantees[0]);
			}
		}
		return User::USER_SYSTEM;
	}

	/**
	 * The non-text MIME parts of a raw message (attachments AND inline cid:
	 * parts), mirroring ImapIngestor::writeManifest()'s enumeration: the first
	 * inline text/plain and text/html parts are the bodies (skipped), every other
	 * non-multipart part is returned. Shared by the lean-record split and the
	 * fallback manifest writer so both see exactly the same part set.
	 *
	 * Public because the byte-custody upgrade
	 * (specs/mailbox_attachment_byte_custody.md) matches an archive's parts
	 * against manifest rows written from an IMAP BODYSTRUCTURE, and "attachment"
	 * has to mean the same thing on both paths or the two would disagree about
	 * which parts even exist.
	 *
	 * @return Horde_Mime_Part[]
	 */
	public function enumerateNonTextParts(string $raw_email): array {
		$message = MimeParse::parseMessage($raw_email);

		$bodyPlainId = null; $bodyHtmlId = null; $parts = array();
		$enclosing = array();
		foreach ($message->partIterator() as $part) {
			if ($part->getPrimaryType() === 'multipart') { continue; }
			$id   = (string)$part->getMimeId();
			$type = strtolower((string)$part->getType());
			$name = $part->getName();
			$disp = $part->getDisposition();
			$isInlineText = ($type === 'text/plain' || $type === 'text/html')
				&& $disp !== 'attachment' && ($name === null || $name === '')
				&& !self::insideAttachedMessage($id, $enclosing);
			if ($part->getPrimaryType() === 'message') { $enclosing[] = $id . '.'; }
			if ($isInlineText && $type === 'text/plain' && $bodyPlainId === null) { $bodyPlainId = $id; continue; }
			if ($isInlineText && $type === 'text/html'  && $bodyHtmlId  === null) { $bodyHtmlId  = $id; continue; }
			$parts[] = $part;
		}

		return $parts;
	}

	/**
	 * True when MIME id $id sits inside an attached message (a message/* part,
	 * "forward as attachment") whose id-plus-dot prefix is in $enclosing. Such a
	 * part is the attached message's own body or attachment, never this one's:
	 * it is not a body here, whatever its type (extractBodies() and
	 * enumerateNonTextParts() both ask, so they agree). It is still listed as a
	 * part, so every part an earlier enumeration recorded is still found.
	 */
	private static function insideAttachedMessage(string $id, array $enclosing): bool {
		foreach ($enclosing as $prefix) {
			if (strpos($id, $prefix) === 0) {
				return true;
			}
		}
		return false;
	}

	/** Hard-delete every manifest row for a message (rollback of a failed split). */
	private function deleteManifestRows(int $message_id) {
		try {
			$rows = new MultiInboundMessageAttachment(array('message_id' => $message_id));
			$rows->load();
			foreach ($rows as $row) {
				try { $row->permanent_delete(); } catch (\Throwable $ignore) {}
			}
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: manifest rollback failed for message ' . $message_id . ': ' . $e->getMessage());
		}
	}

	/**
	 * The raise's backlog seal (MailboxSealConvergence, after
	 * InboundEmailMessage::sealExistingRow()): re-split a still-raw message's
	 * attachments into SEALED Files under $dek. Deletes the
	 * section-pointer manifest rows the original ingest wrote (the raw-fallback
	 * shape) first, so re-extraction never duplicates the attachment list. One
	 * the split does not find again keeps its row, and is finished as on a
	 * half-sealed message (sealAttachmentsFromRaw(), whose note this returns).
	 * The caller holds the transaction the seal is in: a split that fails takes
	 * the seal, and the deleted list, back with it. The caller also asked
	 * rawFallsShort(): the copy goes when this is done.
	 */
	public function resealBackfillAttachments(int $message_id, string $raw_email, string $dek): ?string {
		$msg = new InboundEmailMessage($message_id, TRUE);
		InboundEmailMessage::refuseBrowserSealed($msg, 'the attachment backfill');
		$found = array();
		foreach ($this->enumerateNonTextParts($raw_email) as $part) {
			$found[] = substr((string)$part->getMimeId(), 0, 40);
		}
		$left = false;
		foreach (new MultiInboundMessageAttachment(array('message_id' => $message_id)) as $att) {
			if (in_array((string)$att->get('ima_mime_part'), $found, true)) {
				$att->permanent_delete();
			} else {
				$left = true;
			}
		}
		$alias_id = $msg->get('iem_iea_inbound_email_alias_id');
		$alias = $alias_id ? new InboundEmailAlias(intval($alias_id), TRUE) : null;
		$bodies = $this->extractBodies($raw_email, $this->parseEmail($raw_email));
		$this->extractAttachmentsToFiles($message_id, $raw_email, (string)$bodies['html'], $alias, $dek);
		return $left ? $this->sealAttachmentsFromRaw($msg, $raw_email) : null;
	}

	/**
	 * The attachments of a message that is sealed while its raw copy is not: one
	 * whose seal stopped between the two. They are taken from that copy and
	 * stored sealed, and its attachment list is written again where it is gone.
	 *
	 * The message's own key opens only in its owner's window, and this runs
	 * without one, so each file is sealed under a key of its own, the shape
	 * bytes that turn up later always take (AttachmentByteCustody). A part that
	 * already has its File is left as it is, so a stopped run carries on.
	 *
	 * A copy that may be cut short fails the run (rawFallsShort()). In any other,
	 * a listed part that is not there never was: it stays listed without a file.
	 * Returns a note of such parts for the row (destroyRawAfterBackfill()), or
	 * null when there are none.
	 */
	public function sealAttachmentsFromRaw(InboundEmailMessage $msg, string $raw_email): ?string {
		InboundEmailMessage::refuseBrowserSealed($msg, 'the attachment backfill');
		$message_id = intval($msg->key);
		$short = $this->rawFallsShort($msg, $raw_email);
		if ($short !== null) {
			throw new \RuntimeException('the raw copy of message ' . $message_id . ' may be cut short: ' . $short);
		}
		$owner_id = intval(InboundEmailMessage::sealedOwnerFor($msg));
		$parts = array();
		foreach ($this->enumerateNonTextParts($raw_email) as $part) {
			$parts[substr((string)$part->getMimeId(), 0, 40)] = $part;
		}
		if ($parts && AttachmentByteCustody::manifestRowCount($message_id) === 0) {
			$bodies = $this->extractBodies($raw_email, $this->parseEmail($raw_email));
			$this->writeManifestFromRaw($message_id, $raw_email, (string)$bodies['html']);
		}
		$parsed = null;
		$absent = array();
		foreach (new MultiInboundMessageAttachment(array('message_id' => $message_id, 'file_backed' => false)) as $att) {
			$section = (string)$att->get('ima_mime_part');
			$part = $parts[$section] ?? null;
			if ($part === null) {
				// Listed, but not one of the attachments this copy is read as having:
				// what the copy has under that number is what the reader hands over.
				$parsed = $parsed ?? MimeParse::parseMessage($raw_email);
				$part = $parsed->getPart($section);
			}
			if ($part === null) {
				$absent[] = $section;
				continue;
			}
			// An empty part is stored like any other: its row may not go on
			// pointing into a raw copy that is about to go.
			if (!AttachmentByteCustody::adoptBytes($att, (string)$part->getContents(), true, $owner_id, true)) {
				throw new \RuntimeException('attachment ' . intval($att->key) . ' of message ' . $message_id
					. ' could not be stored');
			}
		}
		if (!$absent) {
			return null;
		}
		error_log('InboundEmailRouter: message ' . $message_id . ' was sealed without attachments its raw copy does not have (parts '
			. implode(', ', $absent) . ')');
		// Short: a pass that has opened sealed content may store no more.
		return DocumentText::clip('not in the raw copy: part ' . implode(', ', $absent), 64);
	}

	/**
	 * Why a message's raw copy may not be used up (read for its attachments, then
	 * deleted), or null when it may. A copy that falls short is kept, and so is
	 * the attachment list as it is: what is missing from the copy is nowhere else,
	 * and neither is what is still in it. Private keeps it sealed
	 * (MailboxSealConvergence); Fortress keeps no raw copy, so such a message does
	 * not move there.
	 *
	 * It may be used up when it is certainly whole (rawIsWhole()), and when it is
	 * as long as the message was on arrival and has every attachment listed as
	 * being in it. A message from before lengths were recorded is judged by its
	 * list, written from the whole message: every one of those attachments is in
	 * the copy, at its length. One in a single piece that is its text has nothing
	 * the row does not hold. One that never had an end, and has neither length nor
	 * list, cannot be told from a cut one, and counts as such; so does one that no
	 * parser can take apart (MimeParse).
	 *
	 * The recorded length does not decide first, because a whole copy may be
	 * shorter: for a message brought over from an IMAP mailbox it is what that
	 * server said, and some only estimate it.
	 */
	public function rawFallsShort(InboundEmailMessage $msg, string $raw_email): ?string {
		try {
			$parsed = MimeParse::parseMessage($raw_email);
		} catch (MimeParseHazardException | \Horde_Exception $e) {
			return 'it cannot be taken apart: ' . $e->getMessage();
		}
		if (self::rawIsWhole($msg, $raw_email, $parsed)) {
			return null;
		}
		$size = intval($msg->get('iem_size_bytes'));
		if (strlen($raw_email) < $size) {
			return 'it is ' . strlen($raw_email) . ' of ' . $size . ' bytes long';
		}
		$message_id = intval($msg->key);
		foreach (new MultiInboundMessageAttachment(array('message_id' => $message_id, 'file_backed' => false)) as $att) {
			$part = $parsed->getPart((string)$att->get('ima_mime_part'));
			if ($part === null) {
				return 'attachment ' . intval($att->key) . ' is not in it';
			}
			if ($size > 0) {
				continue; // the copy is as long as the message was
			}
			if (MimeParse::isCutOff($part)) {
				return 'attachment ' . intval($att->key) . ' stands at its end, which may be missing';
			}
			// A list written by an earlier reader may count one byte too many in each 8 KB.
			$listed = intval($att->get('ima_size_bytes'));
			if (strlen((string)$part->getContents()) < $listed - intdiv($listed, 8192) - 1) {
				return 'attachment ' . intval($att->key) . ' is shorter in it than it was';
			}
		}
		if ($size === 0 && AttachmentByteCustody::manifestRowCount($message_id) === 0
				&& ($parsed->getPrimaryType() === 'multipart' || $this->enumerateNonTextParts($raw_email))) {
			return 'it does not reach its end, and there is no list of what was in it';
		}
		return null;
	}

	/**
	 * Whether a raw copy is certainly all of its message, and was read as such.
	 * Every multipart in it must reach its closing boundary, a line of its own
	 * that no part of it begins after (the same words may stand earlier, in a
	 * text): the last part of one that does not may be cut off. A copy shorter than the message was must end with it,
	 * too. A message in one piece must be as long as it was when it arrived.
	 */
	private static function rawIsWhole(InboundEmailMessage $msg, string $raw_email, Horde_Mime_Part $parsed): bool {
		$size = intval($msg->get('iem_size_bytes'));
		$as_long = $size > 0 && strlen($raw_email) >= $size;
		if ($parsed->getPrimaryType() !== 'multipart') {
			return $as_long;
		}
		$end = 0;   // of the last closing line: the one around all the others
		foreach ($parsed->partIterator() as $part) {
			if ($part->getPrimaryType() !== 'multipart') { continue; }
			$line = '--' . trim((string)$part->getContentTypeParameter('boundary'), '"');
			$closed = $line !== '--' ? self::lastLine($raw_email, $line . '--') : null;
			if ($closed === null || $closed < (int)self::lastLine($raw_email, $line)) {
				return false;
			}
			$end = max($end, $closed + strlen($line) + 2);
		}
		return $as_long || $size === 0 || trim(substr($raw_email, $end)) === '';
	}

	/** Where $line last stands as a line of its own in $text (blanks may follow it), or null. */
	private static function lastLine(string $text, string $line): ?int {
		$length = $from = strlen($text);
		while ($from > 0 && ($at = strrpos($text, "\n" . $line, $from - 1 - $length)) !== false) {
			$after = $at + 1 + strlen($line);
			$rest = substr($text, $after, strcspn($text, "\n", $after));
			if (trim($rest) === '') {
				return $at + 1;
			}
			$from = $at;
		}
		return null;
	}

	/**
	 * Destroy a message's raw once its content and attachments are sealed — not
	 * marked done until the raw is actually gone
	 * (specs/implemented/inbound_email_encryption_at_rest.md § 9): a copy that
	 * will not go, on disk or in the file store, throws, and the row goes on
	 * naming it. Nothing moves the copy meanwhile (RawMessageStore::holding()).
	 *
	 * A copy that was already gone leaves a note of where it had been on the
	 * row (iem_raw_sync_last_error), and in the log. $note is one to leave there
	 * otherwise (sealAttachmentsFromRaw()).
	 */
	public function destroyRawAfterBackfill(int $message_id, ?string $note = null): void {
		RawMessageStore::holding($message_id, function () use ($message_id, $note) {
			$this->_destroy_raw($message_id, $note);
		});
	}

	private function _destroy_raw(int $message_id, ?string $note): void {
		$msg = new InboundEmailMessage($message_id, TRUE);
		$raw = RawMessageStore::descriptorOf($msg);
		if ($raw['driver'] === 'local' || $raw['driver'] === 'cloud') {
			if (RawMessageStore::isGone($raw)) {
				// Short: a pass that has opened sealed content may store no more.
				$note = DocumentText::clip('raw copy missing: ' . ($raw['driver'] === 'cloud' ? 'store ' . $raw['target_id'] . ' ' : '')
					. $raw['key'], 64);
				error_log('InboundEmailRouter: message ' . $message_id . ' was sealed without its raw copy, which is gone ('
					. ($raw['driver'] === 'cloud' ? 'file store ' . $raw['target_id'] . ', ' . $raw['remote_key'] : $raw['key']) . ')');
			}
			try {
				RawMessageStore::remove($raw);
			} catch (RawMessageStoreException $e) {
				throw new \RuntimeException('the raw copy of message ' . $message_id . ' could not be removed: ' . $e->getMessage(), 0, $e);
			}
		}
		$db = DbConnector::get_instance()->get_db_link();
		$clear = $db->prepare(
			"UPDATE iem_inbound_email_messages
			 SET iem_raw_message = '', iem_raw_sealed = false, iem_raw_storage_driver = 'inline', iem_raw_storage_key = NULL,
			     iem_raw_bkt_backup_target_id = NULL, iem_raw_remote_key = NULL, iem_raw_sync_last_error = ?
			 WHERE iem_inbound_email_message_id = ? AND COALESCE(iem_raw_storage_driver, '') = ?
			   AND COALESCE(iem_raw_remote_key, '') = ?");
		$clear->execute([$note, $message_id, $raw['driver'], $raw['remote_key']]);
		if ($clear->rowCount() === 0) {
			throw new \RuntimeException('the raw copy of message ' . $message_id . ' moved while it was being removed');
		}
	}

	/**
	 * The attachment list of a message that keeps its raw copy. It is worth
	 * less than the message: when it cannot be written, the message stands
	 * without one.
	 */
	private function writeManifestBeside(int $message_id, string $raw_email, string $html): void {
		try {
			DbConnector::savepoint('mail_part_list', function () use ($message_id, $raw_email, $html) {
				$this->writeManifestFromRaw($message_id, $raw_email, $html);
			});
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: attachment manifest write failed for message ' . $message_id . ': ' . $e->getMessage());
		}
	}

	/**
	 * Persist the whole raw off-row (the fallback when attachment extraction
	 * fails): RawMessageStore::write() → LOCAL file + descriptor (driver='local',
	 * key); the shared engine offloads to the private store later. A local-write
	 * failure keeps the raw inline (iem_raw_message) so nothing is lost — the one
	 * place a new 'inline' write still happens. Throws when that is refused too:
	 * nothing holds the message then.
	 */
	private function persistRawFallback(int $message_id, string $raw_email) {
		$db = DbConnector::get_instance()->get_db_link();

		try {
			DbConnector::savepoint('mail_raw_hold', function () use ($db, $message_id, $raw_email) {
				RawMessageStore::holding($message_id, function () use ($db, $message_id, $raw_email) {
					$made = null; // the file, when there was none before
					try {
						// A savepoint of its own: letting go of the message's lock is a statement too.
						DbConnector::savepoint('mail_raw_row', function () use ($db, $message_id, $raw_email, &$made) {
							$path = RawMessageStore::localPathForKey(RawMessageStore::keyFor($message_id));
							$made = is_file($path) ? null : $path;
							$descriptor = RawMessageStore::write($message_id, $raw_email);
							$upd = $db->prepare(
								"UPDATE iem_inbound_email_messages
								 SET iem_raw_storage_driver = ?, iem_raw_storage_key = ?
								 WHERE iem_inbound_email_message_id = ?");
							$upd->execute([$descriptor['driver'], $descriptor['key'], $message_id]);
						});
					} catch (\Throwable $e) {
						if ($made !== null && is_file($made)) {
							@unlink($made); // no row names it
						}
						throw $e;
					}
				});
			});
		} catch (\Throwable $e) {
			// Disk full / perms: keep the raw inline so nothing is lost.
			error_log('INBOUND_RAW_LOCAL_WRITE_FAILED message_id=' . $message_id . ': ' . $e->getMessage());
			try {
				$fallback = $db->prepare(
					"UPDATE iem_inbound_email_messages
					 SET iem_raw_message = ?, iem_raw_storage_driver = 'inline', iem_raw_storage_key = NULL
					 WHERE iem_inbound_email_message_id = ?");
				$fallback->execute([$raw_email, $message_id]);
			} catch (\Throwable $e2) {
				error_log('INBOUND_RAW_INLINE_FALLBACK_FAILED message_id=' . $message_id . ': ' . $e2->getMessage());
				throw $e2;
			}
		}
	}

	/**
	 * Write one ima_ section-pointer manifest row per non-text MIME part (the
	 * fallback path — bytes stay inside the stored raw, ima_fil_file_id is null).
	 * The MIME-section ids (getMimeId) match what getRawMimePart() resolves, since
	 * both parse the same raw with the same Horde method.
	 */
	private function writeManifestFromRaw(int $message_id, string $raw_email, string $html) {
		$parts = $this->enumerateNonTextParts($raw_email);
		$shown = InlineParts::referencedIds($html);

		foreach ($parts as $part) {
			$cid  = $part->getContentId();
			$isInline = InlineParts::isInline($cid, $shown);
			InboundMessageAttachment::CreateEntry(array(
				'ima_iem_inbound_email_message_id' => $message_id,
				'ima_filename'     => $part->getName() ? DocumentText::clip((string)$part->getName(), 500) : null,
				'ima_content_type' => DocumentText::clip((string)$part->getType(), 255),
				'ima_size_bytes'   => strlen((string)$part->getContents()),
				'ima_mime_part'    => substr((string)$part->getMimeId(), 0, 40),
				'ima_encoding'     => substr($this->partTransferEncoding($part), 0, 40),
				'ima_content_id'   => $cid ? DocumentText::clip(trim($cid, '<>'), 255) : null,
				'ima_is_inline'    => $isInline,
				'ima_inline_by_body' => true,
			));
		}
	}

	/** The transfer encoding for a parsed Horde_Mime_Part (best-effort, informational). */
	private function partTransferEncoding($part): string {
		try {
			$ref = new ReflectionProperty('Horde_Mime_Part', '_transferEncoding');
			$enc = (string)$ref->getValue($part);
			return $enc !== '' ? $enc : '7bit';
		} catch (Throwable $e) {
			return '';
		}
	}

	/**
	 * Store a reference-backed message from pre-extracted parts (the IMAP path).
	 *
	 * Unlike storeMessage(), there is no raw to parse: the IMAP ingestor already
	 * holds the decoded text bodies and the headers, so it hands them in directly.
	 * iem_raw_message is left empty and the IMAP locator columns
	 * (account id / uid / uidvalidity / folder) are written so individual MIME
	 * parts can be re-fetched on demand. iem_size_bytes records the message's
	 * RFC822.SIZE (for display), NOT the body length.
	 *
	 * $msg keys (all optional unless noted):
	 *   sender, subject, body_plain, body_html, message_id_header (string|null),
	 *   headers (assoc array for thread-key computation; or pass thread_key
	 *   directly), size_bytes, received_time (UTC 'Y-m-d H:i:s'),
	 *   imap_account_id (required), imap_uid, imap_uidvalidity, imap_folder.
	 *
	 * $auth is a verdict array (['dkim','spf','dmarc','source']); IMAP-sourced mail
	 * has no trusted local verdict, so the ingestor passes 'unverified'/'none'.
	 *
	 * Returns ['message' => InboundEmailMessage|null, 'dedup' => bool], matching
	 * storeMessage() — a unique violation (SQLSTATE 23505) is a successful dedup.
	 */
	public function storeExtracted(array $msg, $alias, $domain, $envelope_recipient, array $auth): array {
		$message_id_header = $msg['message_id_header'] ?? null;
		if ($message_id_header !== null) {
			$message_id_header = trim((string)$message_id_header);
			$message_id_header = ($message_id_header === '') ? null : DocumentText::clip($message_id_header, 255);
		}

		$thread_key = $msg['thread_key'] ?? null;
		if ($thread_key === null) {
			$thread_key = $this->computeThreadKey(
				array('headers' => $msg['headers'] ?? array()),
				$message_id_header
			);
		}

		// Pulled-in mail seals exactly like pushed mail (specs/mailbox_connect_flow.md
		// § D): the posture is the MAILBOX's, since gmail.com is somebody else's
		// domain and two people pulling their own Gmail into one deployment must be
		// able to differ. A sealing mailbox with no key declines the message — the
		// throw leaves it on the source and the feed reports why it stopped, which
		// costs nothing because the mail is still in the remote mailbox.
		$seal = $this->resolveSealTarget($alias, $domain);
		$sealing = $seal['sealing'];

		// Clipped, never byte-cut: a cut through a multi-byte character makes the
		// UTF-8 database refuse the whole row (specs/implemented/imap_client_hardening.md F5).
		$sender  = DocumentText::clip((string)($msg['sender'] ?? ''), 500);
		$subject = DocumentText::clip((string)($msg['subject'] ?? ''), 1000);
		$plain   = (string)($msg['body_plain'] ?? '');
		$html    = (string)($msg['body_html'] ?? '');
		$lists   = $this->addressListsFromHeaders(is_array($msg['headers'] ?? null) ? $msg['headers'] : array());

		$row = array(
			'iem_ied_inbound_email_domain_id' => $domain->key,
			'iem_iea_inbound_email_alias_id'  => $alias ? $alias->key : null,
			'iem_sender'      => $sealing ? '' : $sender,
			'iem_recipient'   => DocumentText::clip((string)$envelope_recipient, 500),
			'iem_subject'     => $sealing ? '' : $subject,
			'iem_body_plain'  => $sealing ? '' : $plain,
			'iem_body_html'   => $sealing ? '' : $html,
			'iem_raw_message' => '', // reference-backed: parts fetched on demand
			// 'remote' is the single source of truth for "fetch parts from IMAP";
			// the locator columns below say which source/message. iem_raw_storage_key
			// stays null — the IMAP locator tuple IS the key.
			'iem_raw_storage_driver' => 'remote',
			'iem_message_id_header' => $message_id_header,
			'iem_thread_key'  => $thread_key,
			'iem_dkim_result'  => $auth['dkim'] ?? 'unverified',
			'iem_spf_result'   => $auth['spf'] ?? 'unverified',
			'iem_dmarc_result' => $auth['dmarc'] ?? 'unverified',
			'iem_dmarc_policy' => $auth['dmarc_policy'] ?? null,
			'iem_auth_source'  => $auth['source'] ?? 'none',
			'iem_size_bytes'  => intval($msg['size_bytes'] ?? 0),
			'iem_iia_inbound_imap_account_id' => intval($msg['imap_account_id'] ?? 0) ?: null,
			'iem_imap_uid'         => isset($msg['imap_uid']) ? intval($msg['imap_uid']) : null,
			'iem_imap_uidvalidity' => isset($msg['imap_uidvalidity']) ? intval($msg['imap_uidvalidity']) : null,
			'iem_imap_folder'      => $msg['imap_folder'] ?? null,
			'iem_source_message_key' => $msg['source_message_key'] ?? null,
			'iem_received_time' => $msg['received_time'] ?? gmdate('Y-m-d H:i:s'),
			// The source's own read and starred marks. Never iem_local_state_modified:
			// that says a member changed them here, and would push them back.
			'iem_is_read'     => !empty($msg['is_read']),
			'iem_read_time'   => !empty($msg['is_read']) ? gmdate('Y-m-d H:i:s') : null,
			'iem_is_starred'  => !empty($msg['is_starred']),
		) + $this->addressListColumns($lists, $sealing);

		try {
			$saved = InboundEmailMessage::CreateEntry($row);
		} catch (\Throwable $e) {
			// Dedup surfaces two ways, and the difference matters because the caller
			// now stores the message and its manifest in one transaction (D1,
			// specs/mail_import_loss_proof.md).
			//
			// A DATABASE-raised unique violation (SQLSTATE 23505) aborts the whole
			// Postgres transaction: every later statement fails until it unwinds,
			// including the "does the row exist?" question below. So it cannot be
			// answered here and the message must not be reported as stored. Let it
			// out instead — the caller rolls its message unit back, and the retry
			// resolves the same collision through the pre-validate path, which reads
			// cleanly because it runs before any INSERT. A savepoint would preserve
			// the old catch-and-continue, but at the cost of the guarantee the
			// transaction exists to give.
			if ($this->isUniqueViolation($e)) {
				throw new InboundStoreCollisionException(
					'Another process stored this message first; it resolves on the next pass.', 0, $e);
			}
			// Any other error the DATABASE raised (an encoding it refused, a value
			// too long) has aborted the transaction too, so the dedup question
			// below cannot be asked — it would only fail with "current transaction
			// is aborted" and bury the real reason in the run record. Let the
			// original out.
			if ($e instanceof PDOException || $e->getPrevious() instanceof PDOException) {
				throw $e;
			}
			// SystemBase::save() pre-validates the unique_with
			// (iem_message_id_header, iem_recipient) and throws a
			// DisplayableUserException before attempting the INSERT, so nothing has
			// aborted and the row genuinely exists: an ordinary dedup.
			if ($this->duplicateMessageExists($message_id_header, $row['iem_recipient'])) {
				return array('message' => null, 'dedup' => true);
			}
			throw $e;
		}

		// Seal outside the insert's catch: the row now exists, so a seal failure
		// caught there would find its own row and report a false dedup. Sealing
		// happens once the row has its serial id (the AD binds to it), inside the
		// ingestor's per-message transaction — a seal failure rolls the row back
		// with it and the next poll retries, so a permanently empty row can never
		// be reported as stored.
		if ($sealing) {
			$this->sealMessageContent(intval($saved->key), $seal['vault'],
				$sender, $subject, $plain, $html, null, null, $lists);
		}
		return array('message' => $saved, 'dedup' => false);
	}

	/**
	 * True if a row with this (message-id, recipient) already exists — the unique
	 * key, which is deliberately mailbox-agnostic: a message is stored once.
	 *
	 * $direction narrows it to the full key when the caller knows it. Omitting it
	 * matches the IMAP path's older, looser question, which is right there because
	 * that path only ever stores inbound.
	 */
	private function duplicateMessageExists(?string $message_id_header, string $recipient, ?string $direction = null): bool {
		return $this->duplicateMessageId($message_id_header, $recipient, $direction) !== null;
	}

	/**
	 * The id of an already-stored message with this (message-id, recipient[,
	 * direction]) identity, or null. The dedup paths use it to find the row a
	 * unique violation collided with — the copy that may be about to receive
	 * this delivery's bytes (AttachmentByteCustody).
	 *
	 * Public because the archive importer asks the same question for a different
	 * reason: to name, on the entry it is about to mark as a duplicate, WHICH
	 * message it duplicated (D2, specs/mail_import_loss_proof.md). Both callers
	 * must resolve the collision the same way or the ledger would disagree with
	 * the store about what happened.
	 */
	public function duplicateMessageId(?string $message_id_header, string $recipient, ?string $direction = null): ?int {
		if ($message_id_header === null || $message_id_header === '') {
			return null;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			 WHERE iem_message_id_header = ? AND iem_recipient = ?";
		$params = array($message_id_header, $recipient);
		if ($direction !== null) {
			$sql .= ' AND iem_direction = ?';
			$params[] = $direction;
		}
		$stmt = $db->prepare($sql . ' LIMIT 1');
		$stmt->execute($params);
		$id = $stmt->fetchColumn();
		return $id === false ? null : intval($id);
	}

	/**
	 * The id of the COMPOSER's live row for this Message-ID in this mailbox, or 0.
	 *
	 * Composed directions only (outbound and draft) — the directions where
	 * iem_recipient holds the address list as content rather than the routing
	 * address, so the (Message-ID, recipient, direction) unique key structurally
	 * cannot recognise the row and this Message-ID-scoped lookup is the only one
	 * that can. Mirrors ImapIngestor::aliasMessageIdByMessageId($composedOnly),
	 * including its deterministic outbound-before-draft ordering: the two ingress
	 * paths must resolve a self-addressed delivery to the same row or they would
	 * disagree about which copy is the message.
	 *
	 * A trashed composed row is not a hit — the member threw their Sent copy away,
	 * and the delivery is then ordinary inbound mail that stores on its own.
	 */
	private function composedMessageId(int $alias_id, string $message_id_header): int {
		if ($alias_id <= 0 || trim($message_id_header) === '') {
			return 0;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			"SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			 WHERE iem_iea_inbound_email_alias_id = ? AND iem_message_id_header = ?
			   AND iem_delete_time IS NULL
			   AND iem_direction IN ('outbound', 'draft')
			 ORDER BY CASE iem_direction WHEN 'outbound' THEN 0 ELSE 1 END,
			   iem_inbound_email_message_id ASC
			 LIMIT 1");
		$stmt->execute(array($alias_id, DocumentText::clip((string)(trim($message_id_header)), 255)));
		$id = $stmt->fetchColumn();
		return $id ? intval($id) : 0;
	}

	/** True if the throwable is (or wraps) a SQLSTATE 23505 unique violation. */
	private function isUniqueViolation(\Throwable $e): bool {
		if ($e instanceof PDOException && $e->getCode() === '23505') {
			return true;
		}
		$prev = $e->getPrevious();
		return $prev instanceof PDOException && $prev->getCode() === '23505';
	}

	/**
	 * Materialize a reference-backed ('remote') message into a self-contained
	 * local copy (specs/mailbox_data_loss_fixes.md, Fix 8): fetch the full RFC822
	 * from IMAP while the account is still connected, split its attachments into
	 * private Files (a lean record, exactly like the Postfix store), and drop the
	 * IMAP locator so the message stays fully functional after its account is
	 * deleted. The plaintext bodies are already stored on the row, so only the
	 * on-demand parts need to be brought local.
	 *
	 * The caller opens the ImapIngestor once and reuses it across the batch, then
	 * close()s it. Returns ['ok'=>bool, 'message'=>?string].
	 */
	public function materializeRemoteMessage(InboundEmailMessage $message, ImapIngestor $ingestor): array {
		if ((string)$message->get('iem_raw_storage_driver') !== 'remote') {
			return array('ok' => true, 'message' => 'already self-contained'); // idempotent no-op
		}
		if ((bool)$message->get('iem_content_sealed')) {
			// Reference-backed rows are stored plaintext; a sealed one is
			// unexpected and would need the owner's DEK to re-seal attachments.
			// Refuse rather than mishandle — surfaced to the caller as a failure.
			return array('ok' => false, 'message' => 'a sealed reference-backed message cannot be materialized automatically');
		}

		$uid = intval($message->get('iem_imap_uid'));
		$uidvalidity = ($message->get('iem_imap_uidvalidity') !== null && $message->get('iem_imap_uidvalidity') !== '')
			? intval($message->get('iem_imap_uidvalidity')) : null;
		$folder = (string)$message->get('iem_imap_folder');
		$messageId = trim((string)$message->get('iem_message_id_header'));

		$fetched = $ingestor->fetchFullRaw($uid, $uidvalidity, $folder, $messageId !== '' ? $messageId : null);
		if (empty($fetched['ok'])) {
			return array('ok' => false, 'message' => $fetched['message'] ?? 'could not fetch the message from the source mailbox');
		}
		$raw = (string)$fetched['raw'];
		$message_id = intval($message->key);

		$alias_id = intval($message->get('iem_iea_inbound_email_alias_id'));
		$alias = $alias_id > 0 ? new InboundEmailAlias($alias_id, TRUE) : null;
		if ($alias && !$alias->key) { $alias = null; }

		$db = DbConnector::get_instance()->get_db_link();
		$owns_tx = !$db->inTransaction();
		if ($owns_tx) { $db->beginTransaction(); }
		try {
			// Drop the reference-backed manifest rows (no Files) before re-persisting
			// the same parts as file-backed attachments.
			$this->deleteManifestRows($message_id);
			// Lean split — plaintext Files + manifest (dek=null: remote rows are plaintext).
			$this->persistRawAndManifest($message_id, $raw, (string)$message->get('iem_body_html'), $alias, null);
			// Flip the row to a self-contained lean record and drop the IMAP locator.
			// The lean path leaves the driver as-is, so 'remote' → 'inline'; a
			// raw-storage fallback already set its own driver, so leave that alone.
			$db->prepare(
				"UPDATE iem_inbound_email_messages
				 SET iem_raw_storage_driver = CASE WHEN iem_raw_storage_driver = 'remote' THEN 'inline' ELSE iem_raw_storage_driver END,
					 iem_iia_inbound_imap_account_id = NULL,
					 iem_imap_uid = NULL, iem_imap_uidvalidity = NULL, iem_imap_folder = NULL
				 WHERE iem_inbound_email_message_id = ?"
			)->execute(array($message_id));
			if ($owns_tx) { $db->commit(); }
		} catch (\Throwable $e) {
			if ($owns_tx && $db->inTransaction()) { $db->rollBack(); }
			error_log('InboundEmailRouter::materializeRemoteMessage failed for message ' . $message_id . ': ' . $e->getMessage());
			return array('ok' => false, 'message' => $e->getMessage());
		}
		return array('ok' => true);
	}

	/**
	 * Compute the conversation root key for threading, from already-parsed
	 * headers. Precedence:
	 *   1. References present → the FIRST Message-ID token (the thread root).
	 *   2. Else In-Reply-To present → that Message-ID.
	 *   3. Else the message's own Message-ID (a singleton thread).
	 *   4. No Message-ID at all → null (reader treats null as a singleton).
	 *
	 * Out-of-order arrivals still converge because References normally carries
	 * the root id. Result is truncated to 255 to fit iem_thread_key.
	 *
	 * @param array       $parsed             Parsed email (with ['headers'])
	 * @param string|null $message_id_header  This message's own Message-ID (already trimmed)
	 * @return string|null
	 */
	public function computeThreadKey(array $parsed, ?string $message_id_header): ?string {
		$headers = $parsed['headers'] ?? array();
		// The IMAP path hands its own fetched headers in, so the value is made
		// text here too, and every cut lands between characters (B66).
		$cut = function ($value) { return DocumentText::clip(MailHeaderText::block((string)$value), 255); };

		$references = $headers['references'] ?? '';
		if (is_array($references)) { $references = $references[0] ?? ''; }
		$references = trim((string)$references);
		if ($references !== '') {
			if (preg_match('/<[^>]+>/', $references, $m)) {
				return $cut($m[0]);
			}
			// References with no angle-bracketed token — fall back to first whitespace token.
			$first = preg_split('/\s+/', $references)[0] ?? '';
			if ($first !== '') {
				return $cut($first);
			}
		}

		$in_reply_to = $headers['in-reply-to'] ?? '';
		if (is_array($in_reply_to)) { $in_reply_to = $in_reply_to[0] ?? ''; }
		$in_reply_to = trim((string)$in_reply_to);
		if ($in_reply_to !== '') {
			if (preg_match('/<[^>]+>/', $in_reply_to, $m)) {
				return $cut($m[0]);
			}
			return $cut($in_reply_to);
		}

		if ($message_id_header !== null && $message_id_header !== '') {
			return $cut($message_id_header);
		}

		return null;
	}

	/**
	 * Count non-deleted store rows for a domain in the given window
	 * (seconds back from now). Used by the volume cap.
	 */
	private function countStoresInWindow($domain_id, $window_seconds) {
		$db = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT COUNT(*) AS cnt FROM iem_inbound_email_messages
				WHERE iem_ied_inbound_email_domain_id = ?
				AND iem_delete_time IS NULL
				AND iem_received_time > NOW() - INTERVAL '" . intval($window_seconds) . " seconds'";
		$stmt = $db->prepare($sql);
		$stmt->execute([$domain_id]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return intval($row['cnt'] ?? 0);
	}

	/**
	 * True if a store_capped transaction was already logged for this domain
	 * within the current window. Used to throttle the deferred-store log so a
	 * sustained over-cap burst (each message retried repeatedly by the sender)
	 * records at most one store_capped row per domain per window.
	 */
	private function storeCapLoggedInWindow($domain_id, $window_seconds) {
		$db = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT 1 FROM iel_inbound_email_logs
				WHERE iel_ied_inbound_email_domain_id = ?
				AND iel_status = ?
				AND iel_delete_time IS NULL
				AND iel_create_time > NOW() - INTERVAL '" . intval($window_seconds) . " seconds'
				LIMIT 1";
		$stmt = $db->prepare($sql);
		$stmt->execute([$domain_id, InboundEmailLog::STATUS_STORE_CAPPED]);
		return $stmt->fetchColumn() !== false;
	}

	/**
	 * The RFC822 header block of a raw message as it arrived — everything up to
	 * the first blank line, original line endings kept
	 * (specs/mailbox_show_original_coverage.md). This is what iem_raw_headers
	 * retains when the lean record discards the raw: the wire truth (Received
	 * chain, Content-Type/charset, DKIM as sent) no parsed column preserves.
	 *
	 * Kept as text, so it is UTF-8: a line an old client wrote in Latin-1 is
	 * read as Windows-1252 (MailHeaderText::block), every other byte is as it
	 * came. The database refuses any other bytes, and the message with them
	 * would never be stored.
	 *
	 * Capped at 64 KB — real header blocks are a few KB, and past the cap the
	 * value is a hostile message, not headers. A message with no blank line at
	 * all is one giant header block; the cap covers that shape too.
	 */
	public function rawHeaderBlock(string $raw_email): string {
		$pos = strpos($raw_email, "\r\n\r\n");
		if ($pos === false) {
			$pos = strpos($raw_email, "\n\n");
		}
		$block = ($pos === false) ? $raw_email : substr($raw_email, 0, $pos);
		return MailHeaderText::block(substr($block, 0, 65536), strlen($block) > 65536);
	}

	/**
	 * Parse a raw email into structured data.
	 *
	 * @param string $raw_email Raw email content
	 * @return array Parsed email with: from (the line as it came), from_email and
	 *         from_name ('' when the line names no single address), to, subject,
	 *         headers, body
	 */
	public function parseEmail($raw_email) {
		// Handle both \r\n and \n line endings
		$normalized = str_replace("\r\n", "\n", $raw_email);

		// Split headers from body at first blank line
		$split_pos = strpos($normalized, "\n\n");
		if ($split_pos === false) {
			return array('from' => '', 'from_email' => '', 'from_name' => '', 'to' => '', 'subject' => '', 'headers' => array(), 'body' => $normalized);
		}

		// Real header blocks are a few KB. What a longer one says past the limit is not read.
		$header_block = substr($normalized, 0, min($split_pos, self::HEADER_BYTES));
		$body = substr($normalized, $split_pos + 2);

		// Parse headers, handling continuation lines
		$headers = array();
		$current_key = null;
		foreach (explode("\n", $header_block) as $line) {
			if (preg_match('/^\s+/', $line) && $current_key !== null) {
				// Continuation line — when the header repeated (Received:)
				// the value is an array; the fold belongs to its last entry.
				if (is_array($headers[$current_key])) {
					$headers[$current_key][count($headers[$current_key]) - 1] .= ' ' . trim($line);
				} else {
					$headers[$current_key] .= ' ' . trim($line);
				}
			} elseif (preg_match('/^([^:]+):\s*(.*)$/', $line, $m)) {
				$current_key = strtolower(trim($m[1]));
				if (isset($headers[$current_key])) {
					// Duplicate header — append (for things like Received:)
					if (!is_array($headers[$current_key])) {
						$headers[$current_key] = array($headers[$current_key]);
					}
					$headers[$current_key][] = trim($m[2]);
				} else {
					$headers[$current_key] = trim($m[2]);
				}
			}
		}

		// Every value is text from here on: a line an old client wrote in raw
		// Latin-1 reads as Windows-1252, so no column, log line or query built
		// from a header can carry bytes the database refuses (B66).
		foreach ($headers as $key => $value) {
			$headers[$key] = is_array($value) ? array_map(array('MailHeaderText', 'block'), $value) : MailHeaderText::block($value);
		}

		$from = MailAddressList::fromLine($headers['from'] ?? '');
		$to = is_array($headers['to'] ?? '') ? ($headers['to'][0] ?? '') : ($headers['to'] ?? '');
		$subject = is_array($headers['subject'] ?? '') ? ($headers['subject'][0] ?? '') : ($headers['subject'] ?? '');

		// Who it is from: one address or none (MailAddressList::oneSender), so the
		// reply address, the contact lookup, the filters and the forward's envelope
		// all see the address the reader shows.
		$one = MailAddressList::oneSender($from);

		return array(
			'from' => $from,
			'from_email' => $one['email'] ?? '',
			'from_name' => $one['name'] ?? '',
			'to' => $to,
			'subject' => $subject,
			'headers' => $headers,
			'body' => $body,
		);
	}

	/**
	 * Look up an alias for the given local part and domain. `base+tag` finds
	 * `base` when that is a handler alias (InboundEmailAlias::resolveRecipient).
	 *
	 * @param string $local_part Local part of the address
	 * @param InboundEmailDomain $domain Domain object
	 * @return InboundEmailAlias|null
	 */
	/**
	 * Report mail for a listed Fortress address that found no live mailbox,
	 * and once the anchor refuses, hold it (MailboxFortressAddressHeld).
	 */
	private function holdFortressAddress(string $local_part, InboundEmailDomain $domain): void {
		try {
			$listed = FortressAnchorRows::addressListed($local_part, (string)$domain->get('ied_domain'));
		} catch (\Throwable $e) {
			error_log('[fortress-anchor] could not read the Fortress address set: ' . $e->getMessage());
			$listed = FortressAnchor::ENFORCE;
		}
		if (!$listed) {
			return;
		}
		// A Fortress mailbox an admin switched off is an honest state: its mail
		// is held all the same, but logged apart so the fleet's count of
		// failures stays a count of hand edits.
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT iea_inbound_email_alias_id FROM iea_inbound_email_aliases
			WHERE iea_ied_inbound_email_domain_id = ? AND LOWER(iea_alias) = ? AND iea_delete_time IS NULL AND iea_is_enabled = false');
		$q->execute(array((int)$domain->key, strtolower(trim($local_part))));
		$off = $q->fetchColumn();
		if ($off !== false && FortressAnchorRows::verifyStored('mailbox', (int)$off) === FortressAnchor::OK) {
			error_log('[fortress-anchor] mail for switched-off Fortress mailbox ' . (int)$off
				. (FortressAnchor::ENFORCE ? ' held' : ' (log-only release: not held)'));
			if (FortressAnchor::ENFORCE) {
				throw new MailboxFortressAddressHeld('Holding mail for ' . $local_part . '@' . $domain->get('ied_domain')
					. ': its Fortress mailbox is switched off. The message stays where it is and is delivered once it is back on.');
			}
			return;
		}
		if (FortressAnchor::failed('domain', (int)$domain->key, FortressAnchor::ADDRESS_UNMATCHED,
				(int)$domain->get('ied_owner_usr_user_id'))) {
			throw new MailboxFortressAddressHeld('Holding mail for ' . $local_part . '@' . $domain->get('ied_domain')
				. ': it is a Fortress address and no mailbox answers it now. The message stays where it is and is '
				. 'delivered once the mailbox is back, or its owner lets the address go.');
		}
	}

	public function lookupAlias($local_part, $domain) {
		list($alias) = InboundEmailAlias::resolveRecipient(intval($domain->key), (string)$local_part);
		return $alias;
	}

	/**
	 * Forward the raw email to all destinations.
	 *
	 * @param string $raw_email Raw email content
	 * @param array $parsed Parsed email data
	 * @param InboundEmailAlias $alias Alias object
	 * @param InboundEmailDomain $domain Domain object
	 * @param array $destinations Array of destination email addresses
	 * @return array ['destination' => bool success]
	 */
	public function forwardEmail($raw_email, $parsed, $alias, $domain, $destinations) {
		$forwarding_domain = $domain->get('ied_domain');
		$alias_address = $alias->get('iea_alias') . '@' . $forwarding_domain;

		list($raw_mime, $envelope_sender) = $this->buildForwardMessage($raw_email, $parsed, $domain, $alias_address);

		return $this->relay($raw_mime, $envelope_sender, $destinations);
	}

	/**
	 * Relay a copy of an already-stored message to extra destinations — the
	 * filter "Forward to" action (specs/implemented/inbound_email_filters.md).
	 * Reuses the exact envelope rebuild + relay the alias forward uses, so
	 * deliverability headers (From rewrite, Reply-To, SRS) are identical, and it
	 * works for a catch-all-stored message (no alias) because it keys off the
	 * stored recipient/domain, not an alias row. Best-effort: returns the
	 * per-destination relay result and never throws.
	 *
	 * $raw is the message as it arrived, from a caller that holds it: a rule run
	 * at ingest (the row keeps no raw, and a sealed row cannot be read back
	 * there), or the owner's device that opened an end-to-end message.
	 *
	 * @param InboundEmailMessage $msg          a persisted message (raw resolvable)
	 * @param array               $destinations target addresses
	 * @param string|null         $raw          the message as it arrived, when the caller holds it
	 * @return array ['destination' => bool], lowercase, for each one the relay was asked to
	 *               deliver to; a destination that is not in it was not tried
	 */
	public function forwardStoredMessage(InboundEmailMessage $msg, array $destinations, ?string $raw = null): array {
		$destinations = array_values(array_filter(array_map('trim', $destinations), 'strlen'));
		if (!count($destinations)) {
			return array();
		}
		try {
			$raw = ($raw !== null && $raw !== '') ? $raw : $msg->getRawMessage();
			// The loop guard reads the headers the message ARRIVED with. A lean
			// record keeps no raw but keeps its header block, and the synthesized
			// forward below carries none of the arrival headers — so the guard
			// looks before the synthesis, at whichever of the two this row has.
			$arrival = ($raw !== null && $raw !== '') ? $raw : (string)$msg->get('iem_raw_headers');
		} catch (VaultLockedException $e) {
			$raw = null; // sealed raw and no open window — treated as unavailable below
			$arrival = '';
		}
		if ($arrival !== '') {
			$loop = self::forwardLoopRefusal($this->parseEmail(rtrim($arrival) . "\n\n"));
			if ($loop !== null) {
				error_log('InboundEmailRouter::forwardStoredMessage: not forwarding message ' . $msg->key
					. ' — ' . $loop);
				return array();
			}
		}
		if ($raw === null || $raw === '') {
			// A Joinery Direct delivery never became a MIME document (and a lean
			// record retains no raw), so there is nothing to relay verbatim.
			// Synthesize a forward-quality raw from the message's own content so a
			// filter "Forward to" is not silently dropped for a Direct sender.
			$raw = $this->synthesizeRawForForward($msg);
		}
		if ($raw === null || $raw === '') {
			error_log('InboundEmailRouter::forwardStoredMessage: no raw available for message ' . $msg->key);
			return array();
		}
		$domain = new InboundEmailDomain(intval($msg->get('iem_ied_inbound_email_domain_id')), TRUE);
		if (!$domain->key) {
			return array();
		}
		// Only to destinations whose owner agreed, under the same row the
		// mailbox's own forward asks (specs/relay_receive_only_forwarding.md, rule 4).
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ForwardConfirmation.php'));
		$msg_alias_id = intval($msg->get('iem_iea_inbound_email_alias_id'));
		$split = ForwardConfirmation::partition(intval($domain->key), $msg_alias_id > 0 ? $msg_alias_id : null, $destinations);
		if ($split['unconfirmed']) {
			error_log('InboundEmailRouter::forwardStoredMessage: not forwarding message ' . $msg->key
				. ' to ' . implode(', ', $split['unconfirmed']) . ' — destination not confirmed yet');
		}
		$destinations = $split['confirmed'];
		if (!$destinations) {
			return array();
		}
		// Reading the raw message above opens it, so this process is now hot.
		// Relaying is the one send that is allowed to carry the content itself,
		// and only because someone acknowledged in writing that it would — the
		// caller has already checked that acknowledgment (see
		// InboundEmailFilter::forwardConsentSatisfied). Naming it here means the
		// relay path is covered by the same rule as EmailSender, rather than
		// slipping past it by using a different transport.
		require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		SealedEgressGuard::assertSendAllowed(EmailSender::EGRESS_ACKNOWLEDGED_FORWARD);

		$parsed = $this->parseEmail($raw);
		list($raw_mime, $envelope_sender) = $this->buildForwardMessage(
			$raw, $parsed, $domain, (string)$msg->get('iem_recipient'));

		$results = $this->relay($raw_mime, $envelope_sender, $destinations);
		$alias_id = intval($msg->get('iem_iea_inbound_email_alias_id'));
		$this->recordForwardAttempt($alias_id > 0 ? new InboundEmailAlias($alias_id, TRUE) : null,
			intval($msg->key), $parsed, (string)$msg->get('iem_recipient'), $results);
		return $results;
	}

	/**
	 * Build a forward-quality raw MIME for a message that retains none — a Joinery
	 * Direct delivery, which never crossed the wire as a MIME document, or a lean
	 * record whose raw was not kept. Rebuilt from the message's OWN content
	 * (subject, bodies, attachment Files), which reads through the same in-window
	 * Sealed Vault getters every other content read uses.
	 *
	 * Returns null when the content cannot be read RIGHT NOW — a sealed message
	 * with no open unlock window. That is not new behaviour for Direct: a sealed
	 * SMTP message's forward is the identical no-op, because you cannot forward what
	 * you cannot read, and the caller already logs the miss. The tractable win is
	 * the common case — an unencrypted mailbox (a group alias, a vaultless owner)
	 * whose columns are plaintext.
	 */
	private function synthesizeRawForForward(InboundEmailMessage $msg): ?string {
		if (InboundEmailMessage::isBrowserSealed($msg)) {
			return null;   // Fortress: only the owner's devices can read it, so nothing here can forward it
		}
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_message_attachments_class.php'));

		try {
			$sender    = (string)$msg->get('iem_sender');
			$recipient = (string)$msg->get('iem_recipient');
			$subject   = (string)$msg->get('iem_subject');
			$plain     = (string)$msg->get('iem_body_plain');
			$html      = (string)$msg->get('iem_body_html');
			$messageId = (string)$msg->get('iem_message_id_header');
		} catch (VaultLockedException $e) {
			return null; // sealed, no window — the same no-op a sealed SMTP forward hits
		}

		$parts = array();
		$attachments = new MultiInboundMessageAttachment(array('message_id' => intval($msg->key)));
		$attachments->load();
		foreach ($attachments as $att) {
			if (!$att->get('ima_fil_file_id')) {
				continue; // a 'remote' (IMAP) part, fetched on demand — not file-backed here
			}
			$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
			if (!$file->key) {
				continue;
			}
			$bytes = $file->read_bytes('original');
			if ($bytes === null) {
				continue;
			}
			try {
				// Decrypts a sealed attachment in-window; returns bytes as-is for an
				// unsealed one. A sealed attachment we cannot open aborts the whole
				// synthesis rather than forwarding a message missing a part.
				$bytes = InboundEmailMessage::openSealedAttachment($msg, $att, $bytes, $file);
			} catch (VaultLockedException $e) {
				return null;
			}
			$parts[] = array(
				'content_type' => (string)$att->get('ima_content_type'),
				'filename'     => (string)$att->get('ima_filename'),
				'content_id'   => (string)$att->get('ima_content_id'),
				'is_inline'    => (bool)$att->get('ima_is_inline'),
				'bytes'        => $bytes,
			);
		}
		return $this->composeRawForForward($sender, $recipient, $subject, $plain, $html, $messageId, $parts);
	}

	/**
	 * A forward-quality raw MIME from content in hand: the row's own
	 * (synthesizeRawForForward()), or a Joinery Direct delivery's as it is stored.
	 *
	 * @param array $attachments each ['content_type', 'filename', 'content_id', 'is_inline', 'bytes']
	 */
	private function composeRawForForward(string $sender, string $recipient, string $subject, string $plain,
			string $html, string $messageId, array $attachments): ?string {
		require_once(PathHelper::getComposerAutoloadPath());

		// Build the MIME tree directly and serialize it. Horde_Mime_Mail::getRaw()
		// only works after a send() has populated its base part, so the raw is
		// assembled the way getRaw() does internally — a base Horde_Mime_Part plus a
		// Horde_Mime_Headers, rendered with toString().
		$body = new Horde_Mime_Part();
		if ($html !== '') {
			$body->setType('text/html');
			$body->setContents($html);
		} else {
			$body->setType('text/plain');
			$body->setContents($plain);
		}
		$body->setCharset('UTF-8');

		$att_parts = array();
		foreach ($attachments as $attachment) {
			$part = new Horde_Mime_Part();
			$part->setType(trim((string)($attachment['content_type'] ?? '')) ?: 'application/octet-stream');
			$part->setContents((string)($attachment['bytes'] ?? ''));
			$part->setName(trim((string)($attachment['filename'] ?? '')) ?: 'attachment');
			$part->setDisposition(!empty($attachment['is_inline']) ? 'inline' : 'attachment');
			$content_id = trim((string)($attachment['content_id'] ?? ''), " \t<>");
			if ($content_id !== '') {
				$part->setContentId($content_id);
			}
			$att_parts[] = $part;
		}

		if (empty($att_parts)) {
			$base = $body;
		} else {
			$base = new Horde_Mime_Part();
			$base->setType('multipart/mixed');
			$base->addPart($body);
			foreach ($att_parts as $part) {
				$base->addPart($part);
			}
		}

		$headers = new Horde_Mime_Headers();
		$headers->addHeader('From', $sender !== '' ? $sender : ('postmaster@' . $this->hostDomainOf($recipient)));
		if ($recipient !== '') {
			$headers->addHeader('To', $recipient);
		}
		$headers->addHeader('Subject', $subject);
		$headers->addHeader('Date', gmdate('r'));
		if ($messageId !== '') {
			$headers->addHeader('Message-ID', $messageId);
		}
		// Without it a reader takes the message for plain text, and its parts for
		// part of that text.
		$headers->addHeader('MIME-Version', '1.0');

		$raw = $base->toString(array(
			'headers' => $headers,
			'encode'  => Horde_Mime_Part::ENCODE_7BIT | Horde_Mime_Part::ENCODE_8BIT | Horde_Mime_Part::ENCODE_BINARY,
		));
		return (is_string($raw) && $raw !== '') ? $raw : null;
	}

	/** The domain part of an address, for a synthesized From fallback. */
	private function hostDomainOf(string $address): string {
		$at = strrpos($address, '@');
		return $at === false ? 'localhost' : substr($address, $at + 1);
	}

	/** The X-Forwarded-By value every forward carries; the loop guard's own marker. */
	const FORWARD_MARKER = 'Joinery Inbound Email';

	/** A message that has crossed this many relays is not forwarded again. */
	const FORWARD_MAX_HOPS = 30;

	/**
	 * Why this message must not be forwarded again, or null when it may be
	 * (specs/security_inventory.md S14). Every forward path asks before it
	 * relays: the alias forward, forward_and_store, the catch-all forward and
	 * the filter action. Two owners forwarding to each other, or one forwarding
	 * to an address that lands back on a matching rule, would otherwise relay
	 * one message through the relay until something rate-limits — and a
	 * stranger can start that with one message.
	 *
	 * Three signals, any one of which is enough:
	 *   - our own X-Forwarded-By marker (a Joinery node already forwarded it);
	 *   - Auto-Submitted: auto-forwarded, the RFC 3834 declaration a foreign
	 *     forwarder makes; other auto-* values (a bounce, a vacation reply) are
	 *     left alone, because forwarding those to the owner is wanted;
	 *   - FORWARD_MAX_HOPS Received headers, the classic hop count, for a loop
	 *     through a system that strips both of the above.
	 *
	 * @param array $parsed the parseEmail() result; header keys are lowercase,
	 *                      a repeated header is an array of values
	 */
	public static function forwardLoopRefusal(array $parsed): ?string {
		$headers = is_array($parsed['headers'] ?? null) ? $parsed['headers'] : array();
		$values = function ($name) use ($headers) {
			$v = $headers[$name] ?? null;
			if ($v === null || $v === '') return array();
			return is_array($v) ? $v : array($v);
		};
		foreach ($values('x-forwarded-by') as $v) {
			if (stripos((string)$v, self::FORWARD_MARKER) !== false) {
				return 'already forwarded by a Joinery mailbox (X-Forwarded-By)';
			}
		}
		foreach ($values('auto-submitted') as $v) {
			if (stripos(ltrim((string)$v), 'auto-forwarded') === 0) {
				return 'the message is an automatic forward (Auto-Submitted: auto-forwarded)';
			}
		}
		$hops = count($values('received'));
		if ($hops >= self::FORWARD_MAX_HOPS) {
			return 'too many hops (' . $hops . ' Received headers)';
		}
		return null;
	}

	/**
	 * Build the forwarded message and its envelope sender, shared by the alias
	 * forward and the catch-all forward. Rewrites the From header to the site's
	 * verified address (deliverability), preserves the original sender in
	 * Reply-To, stamps the X-Forwarded-* headers, and SRS-rewrites the envelope
	 * sender when SRS is enabled. The original message bytes are otherwise kept
	 * intact, so attachments and MIME structure survive the relay.
	 *
	 * @param string $original_to_address  The address mail arrived for (alias
	 *                                      address, or the envelope recipient for
	 *                                      catch-all), recorded in X-Original-To.
	 * @return array{0:string,1:string}    [raw_mime (CRLF), envelope_sender]
	 */
	private function buildForwardMessage($raw_email, $parsed, $domain, $original_to_address) {
		// The SRS envelope leaves from the forwarding subdomain, not the bare
		// domain (specs/mailbox_outbound_send_protection.md, closure 3): under a
		// protected domain's strict alignment (aspf=s) the forwarding subdomain's
		// SPF pass can never align the bare domain, so forwarding keeps working
		// while locked without handing the box any spoofing capability. For a
		// non-protected domain with no override, forwarding_subdomain() returns
		// the bare domain — today's behavior.
		$forwarding_domain = $domain->forwarding_subdomain();

		$default_from = $this->settings->get_setting('defaultemail');

		// SRS rewrite envelope sender. A message whose From line names no single
		// address leaves from the site's own, which then hears of a bounce; so does
		// one whose address has its front in quotes, which SRS cannot carry.
		$original_from = (string)($parsed['from_email'] ?? '');
		$has_address = strpos($original_from, '@') !== false;
		$envelope_sender = $has_address && $original_from[0] !== '"' ? $original_from : $default_from;
		if (SRSRewriter::ready()) {
			$srs = new SRSRewriter();
			$envelope_sender = $srs->rewrite($envelope_sender, $forwarding_domain);
		}

		// The sender chose this name, so it goes out as one quoted or encoded
		// phrase: a comma, a quote or an accent in it must not change the field.
		$original_sender_name = DocumentText::clip((string)($parsed['from_name'] ?? ''), 200);
		$from_field = 'From: ' . MessageRebuild::encodePhrase($this->forwardedFromDisplay($original_sender_name, $original_from === ''))
			. ' <' . $default_from . '>';

		$normalized = str_replace("\r\n", "\n", $raw_email);

		// Split into header block and body
		$split_pos = strpos($normalized, "\n\n");
		if ($split_pos === false) {
			$header_block = $normalized;
			$body_block = '';
		} else {
			$header_block = substr($normalized, 0, $split_pos);
			$body_block = substr($normalized, $split_pos + 2);
		}

		// From becomes the verified sender (for deliverability), and Reply-To goes:
		// ours is added below. Every other field keeps its bytes, and so does a From
		// line that names no single sender, as X-Original-From.
		$header_block = self::replaceFromAndReplyTo($header_block, str_replace("\r\n", "\n", $from_field), $original_from === '');

		// Add forwarding headers and Reply-To. X-Forwarded-By is the marker
		// forwardLoopRefusal() recognises as our own; Auto-Submitted is the
		// RFC 3834 one every other mail system recognises. An original that
		// already declares itself auto-submitted (auto-replied, auto-generated)
		// keeps that declaration — a second would be noise, and a foreign
		// responder honours either value.
		$extra_headers = $has_address ? "Reply-To: " . $original_from . "\n" : '';
		$extra_headers .= "X-Original-To: " . $original_to_address . "\n";
		$extra_headers .= "X-Forwarded-For: " . $original_to_address . "\n";
		$extra_headers .= "X-Forwarded-By: " . self::FORWARD_MARKER;
		if (!preg_match('/^Auto-Submitted:/mi', $header_block)) {
			$extra_headers .= "\nAuto-Submitted: auto-forwarded";
		}

		$header_block .= "\n" . $extra_headers;

		// Reassemble with \r\n for SMTP / raw-MIME relay
		$modified_header = str_replace("\n", "\r\n", $header_block);
		$modified_body = str_replace("\n", "\r\n", $body_block);

		return array($modified_header . "\r\n\r\n" . $modified_body, $envelope_sender);
	}

	/**
	 * A header block (LF line ends) with its From field replaced by $from_field
	 * and its Reply-To taken out. A field is its first line and every folded line
	 * under it, so both are handled whole: a fold left behind would read as part
	 * of the field above it. The other fields are kept as they are, and with
	 * $keep_from the From lines too, each as an X-Original-From.
	 */
	private static function replaceFromAndReplyTo(string $header_block, string $from_field, bool $keep_from = false): string {
		$fields = array();
		$from_written = false;
		foreach (preg_split('/\n(?![ \t])/', trim($header_block, "\n")) as $field) {
			$name = preg_match('/^([^:\s]+)[ \t]*:/', $field, $m) ? strtolower($m[1]) : '';
			if ($keep_from && $name === 'from') {
				$fields[] = 'X-Original-From' . substr($field, strlen($m[1]));
			}
			if ($field === '' || $name === 'reply-to' || ($name === 'from' && $from_written)) {
				continue;
			}
			if ($name === 'from') {
				$field = $from_field;
				$from_written = true;
			}
			$fields[] = $field;
		}
		return implode("\n", $fields);
	}

	/**
	 * Relay a fully-formed raw message to the given destinations.
	 *
	 * When a provider raw-MIME relay is resolved it is the primary path; any
	 * destinations it fails are retried over the SMTP relay — mirroring the
	 * outbound primary→fallback in EmailSender. Only the failed destinations are
	 * retried, so a partial provider success never causes a double-send. The
	 * SMTP retry is skipped when it could not help: when no SMTP relay host is
	 * configured, or when the provider IS the SMTP relay (same transport).
	 *
	 * When no provider relay is resolved, SMTP is the primary (and only) path.
	 *
	 * Returns ['destination' => bool] per recipient.
	 */
	private function relay($raw_mime, $envelope_sender, array $destinations) {
		$provider = $this->resolveRelayProvider();
		if (!($provider instanceof RawMessageRelay)) {
			$this->last_relay_transport = 'smtp';
			return $this->relayViaSmtpFallback($raw_mime, $envelope_sender, $destinations);
		}

		// Primary: provider raw-MIME relay. The attempt row names the transport
		// by the provider's key; a bare RawMessageRelay (the interface promises
		// no key) is recorded as what it is.
		$this->last_relay_transport = ($provider instanceof EmailServiceProvider)
			? $provider::getKey() : 'relay';
		$results = $provider->relayRawMessage($raw_mime, $envelope_sender, $destinations);

		// Fallback: retry only the destinations the provider failed, over SMTP.
		$failed = array_keys(array_filter($results, function ($ok) { return $ok === false; }));
		if ($failed && $this->smtpFallbackAvailable($provider)) {
			error_log('InboundEmailRouter: provider relay failed for ' . implode(', ', $failed)
				. ' — retrying over SMTP fallback');
			foreach ($this->relayViaSmtpFallback($raw_mime, $envelope_sender, $failed) as $dest => $ok) {
				$results[$dest] = $ok; // SMTP outcome supersedes the provider failure
				if ($ok) {
					$this->last_relay_transport = 'smtp'; // the fallback is what carried it
				}
			}
		}

		return $results;
	}

	/** @var ?string the provider key the most recent relay() handed the message to — for the attempt row */
	private $last_relay_transport = null;

	/**
	 * The SMTP forwarding fallback — raw-MIME relay through SmtpProvider configured
	 * with the forwarding SMTP coordinates (SmtpConfig::fromForwardingSettings()).
	 * The SMTP transaction itself lives once in SmtpProvider::relayRawMessage();
	 * this method only supplies the configured provider, so there is no duplicate
	 * MAIL FROM / RCPT TO / DATA copy. Returns ['destination' => bool].
	 */
	private function relayViaSmtpFallback($raw_mime, $envelope_sender, array $destinations) {
		require_once(PathHelper::getIncludePath('includes/SmtpConfig.php'));
		require_once(PathHelper::getIncludePath('includes/email_providers/SmtpProvider.php'));

		$provider = new SmtpProvider(SmtpConfig::fromForwardingSettings());
		return $provider->relayRawMessage($raw_mime, $envelope_sender, $destinations);
	}

	/**
	 * Whether retrying over the SMTP relay can meaningfully differ from the
	 * given provider relay. False when the provider IS the SMTP relay (same
	 * transport, nothing to gain) or when no base SMTP host is configured (the
	 * retry could only fail again). Note the forwarding-specific SMTP override
	 * is never set on the provider path — it would have forced the SMTP path in
	 * resolveRelayProvider() — so the base smtp_host is what the retry uses.
	 */
	private function smtpFallbackAvailable($provider) {
		$class = get_class($provider);
		if ($class::getKey() === 'smtp') {
			return false;
		}
		return (bool)$this->settings->get_setting('smtp_host');
	}

	/**
	 * Resolve the relay provider for forwarding — the single decision point.
	 *
	 * Returns a RawMessageRelay provider instance when the active outbound
	 * provider (email_service, the same resolution EmailSender uses) implements
	 * RawMessageRelay AND no explicit mailbox_forwarding_smtp_host
	 * override is set. Otherwise returns null, meaning the SMTP fallback path
	 * (relayViaSmtpFallback, a SmtpProvider on the forwarding SmtpConfig) is used.
	 *
	 * Public so the provisioning check (InboundEmailHealth::checkForwardingRelay)
	 * verifies the exact relay the router will use.
	 *
	 * @return RawMessageRelay|null
	 */
	public function resolveRelayProvider() {
		// An explicit forwarding-SMTP host override always forces the SMTP path,
		// so an operator pointing forwarding at a dedicated relay keeps it.
		if ($this->settings->get_setting('mailbox_forwarding_smtp_host')) {
			return null;
		}

		$service = EmailSender::activeServiceKey();
		if ($service === '') {
			return null;
		}
		$providers = EmailSender::getDiscoveredProviders();
		$class = $providers[$service] ?? null;
		if ($class && in_array('RawMessageRelay', class_implements($class))) {
			return new $class();
		}

		return null;
	}

	/**
	 * Describe the resolved forwarding relay for status display (Setup tab).
	 * Returns ['mode' => 'provider'|'smtp', 'label' => string,
	 * 'provider_class' => string, 'smtp_fallback' => bool] — provider_class is
	 * the EmailServiceProvider class name behind the relay ('' on the SMTP path),
	 * which callers use for per-domain lookups like relaySpfMechanism();
	 * smtp_fallback is whether what the provider fails is retried over SMTP.
	 */
	public function describeRelay() {
		$provider = $this->resolveRelayProvider();
		if ($provider instanceof RawMessageRelay) {
			$class = get_class($provider);
			return array('mode' => 'provider', 'label' => $class::getLabel(),
				'provider_class' => $class, 'smtp_fallback' => $this->smtpFallbackAvailable($provider));
		}
		return array('mode' => 'smtp', 'label' => 'SMTP relay', 'provider_class' => '', 'smtp_fallback' => false);
	}

	/**
	 * The SPF mechanism a sending domain must carry for mail relayed through
	 * the resolved forwarding relay to pass SPF (the provider's
	 * getSpfMechanism()), or '' when none applies — the SMTP relay path, or a
	 * provider with nothing to prescribe.
	 */
	public function relaySpfMechanism(string $domain): string {
		$relay = $this->describeRelay();
		if ($relay['provider_class'] === '') {
			return '';
		}
		$class = $relay['provider_class'];
		return (string)$class::getSpfMechanism($domain);
	}

	/**
	 * Forward to a catch-all address.
	 *
	 * Relays the original message bytes through the resolved relay (same path as
	 * the alias forward), so attachments and MIME structure are preserved — the
	 * earlier rebuild-from-parsed-parts approach was lossy. A message that
	 * cannot be forwarded is kept with the domain's other mail for addresses
	 * nobody created.
	 */
	private function forwardToCatchAll($parsed, $raw_email, $envelope_recipient, $domain, $catch_all_address, array $auth, array $content_spam) {
		// Never relay spam, as the alias forward does not: a catch-all forwards
		// whatever is addressed to anything at the domain, which is most of the spam.
		$content_spam['decision'] = $this->spamDecision(null, $auth, $content_spam, $parsed, $this->extractBodies($raw_email, $parsed));
		if ($content_spam['decision']['verdict'] === InboundEmailMessage::SPAM_VERDICT_SPAM) {
			$this->logTransaction($parsed, null, InboundEmailLog::STATUS_SPAM_HELD, $envelope_recipient, null, null, $domain->key);
			return 0;
		}
		$keep = function (string $why) use ($parsed, $raw_email, $envelope_recipient, $domain, $auth, $content_spam): int {
			return $this->handleStoreOnly($parsed, $raw_email, $envelope_recipient, $domain, null, $auth, $content_spam, null, $why);
		};
		$blocked = $this->forwardBlocked($parsed, null, $domain);
		if ($blocked !== null) {
			return $keep($blocked['why']);
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ForwardConfirmation.php'));
		$split = ForwardConfirmation::partition(intval($domain->key), null, array($catch_all_address));
		if (!$split['confirmed']) {
			return $keep(self::notConfirmed($split['unconfirmed']));
		}
		list($raw_mime, $envelope_sender) = $this->buildForwardMessage($raw_email, $parsed, $domain, $envelope_recipient);

		if (!array_filter($this->relay($raw_mime, $envelope_sender, $split['confirmed']))) {
			return $keep(self::refusedFor($split['confirmed']));
		}
		$this->logTransaction($parsed, null, InboundEmailLog::STATUS_FORWARDED, $envelope_recipient, $catch_all_address, null, $domain->key);
		return 0;
	}

	/**
	 * Handle an SRS bounce — decode and notify the original sender.
	 *
	 * Unlike the forward paths, this is NOT a raw-MIME relay: it generates a
	 * fresh delivery-failure notification with our own From, so it is a normal
	 * transactional send. It goes through EmailSender (the same provider
	 * abstraction outbound mail uses), reusing the provider credential — no
	 * dependence on a separate SMTP password.
	 */
	/**
	 * If $recipient is an SRS-rewritten bounce address (and SRS is ready), decode
	 * it and deliver a delivery-failure notice to the original sender; returns the
	 * exit code. Returns null when it is not an SRS address, so the caller continues
	 * normal routing. Shared by the receive-time router (processEmail) and the relay
	 * pull consumer, so relay-fronted bounces are handled identically to colocated
	 * ones (specs/mailbox_relay_fix_pack.md § Fix 6).
	 */
	public function handleSrsBounceIfApplicable(array $parsed, string $raw_email, string $recipient): ?int {
		if (SRSRewriter::ready() && SRSRewriter::isSRSAddress($recipient)) {
			return $this->handleSRSBounce($parsed, $raw_email, $recipient);
		}
		return null;
	}

	private function handleSRSBounce($parsed, $raw_email, $envelope_recipient) {
		$srs = new SRSRewriter();

		if (!$srs->validate($envelope_recipient)) {
			$this->logTransaction($parsed, null, InboundEmailLog::STATUS_DISCARDED, $envelope_recipient, null, 'Invalid/expired SRS address');
			return 0;
		}

		// Whoever received a forwarded message has seen the address, and an
		// automatic reply goes to it too: only a delivery report (RFC 3464) says
		// that a message was not delivered.
		$content_type = $parsed['headers']['content-type'] ?? '';
		$content_type = (string)(is_array($content_type) ? ($content_type[0] ?? '') : $content_type);
		if (!preg_match('#^\s*multipart/report\b#i', $content_type) || !preg_match('#report-type\s*=\s*"?delivery-status\b#i', $content_type)) {
			$this->logTransaction($parsed, null, InboundEmailLog::STATUS_DISCARDED, $envelope_recipient, null, 'Mail to an SRS address that is not a delivery report');
			return 0;
		}

		$original_sender = $srs->decode($envelope_recipient);
		if (!$original_sender) {
			return 0;
		}

		try {
			// Our own words only. The report is a stranger's text, and this notice
			// goes out under the site's name.
			$message = new EmailMessage();
			$message->to($original_sender)
				->subject('Your email could not be delivered')
				->text("An email you sent to an address at " . substr((string)strrchr($envelope_recipient, '@'), 1)
					. " was forwarded to another mailbox, and that mailbox did not accept it.\n\n"
					. "The person you wrote to may not have seen your email.\n")
				->unrecorded('the mail log has the bounce');

			// No explicit From: EmailSender stamps its platform default — the
			// identity the ambient provider is verified and DKIM-aligned for,
			// so the notice itself is deliverable. A customer-domain From here
			// (protected or not) would fail the provider's alignment and get
			// the failure notice itself rejected. The platform From is never a
			// protected identity, so the ambient-send guard is satisfied by
			// construction.
			$sender = new EmailSender();
			$sender->send($message);
			$this->logTransaction($parsed, null, InboundEmailLog::STATUS_BOUNCE_FORWARDED, $envelope_recipient, $original_sender);
		} catch (Exception $e) {
			error_log('InboundEmailRouter: Failed to forward bounce to ' . $original_sender . ': ' . $e->getMessage());
			$this->logTransaction($parsed, null, InboundEmailLog::STATUS_ERROR, $envelope_recipient, $original_sender, $e->getMessage());
		}

		return 0;
	}

	/**
	 * Create a SmtpMailer for the forwarding relay, configured from
	 * SmtpConfig::fromForwardingSettings() (mailbox_forwarding_smtp_*, else
	 * base smtp_*).
	 *
	 * Used by InboundEmailHealth::checkForwardingRelay() to connection-test the
	 * exact relay the SMTP fallback would use (relayViaSmtpFallback sends through a
	 * SmtpProvider on the same SmtpConfig). When a provider raw-MIME relay is
	 * active instead, the health check verifies the provider credential rather than
	 * this mailer.
	 */
	public function createMailer() {
		require_once(PathHelper::getIncludePath('includes/SmtpMailer.php'));
		require_once(PathHelper::getIncludePath('includes/SmtpConfig.php'));

		// The forwarding relay's SMTP coordinates are a third SmtpConfig source
		// (mailbox_forwarding_smtp_*, falling back to base smtp_*), so the
		// manual override block is gone — one construction model builds the mailer.
		return new SmtpMailer(SmtpConfig::fromForwardingSettings());
	}

	/**
	 * Resolve SPF/DKIM/DMARC verdicts for a message, in precedence order:
	 *
	 *   1. $provider_auth — verdicts a webhook provider verified upstream and
	 *      handed in (it owns the authenticated POST/SNS payload, so these are
	 *      trusted; see each provider's handleInbound and the spec's Security
	 *      section). iem_auth_source becomes the provider key (mailgun/sendgrid/ses).
	 *   2. The message's Authentication-Results header, stamped by our verifying
	 *      MTA's milter (rspamd) and trusted only on a
	 *      line carrying our own authserv-id (== the configured mail hostname).
	 *      iem_auth_source = 'milter'.
	 *   3. Neither present → 'unverified' (never a hand-rolled 'fail').
	 *
	 * In tiers 1 and 2, a method the source did not assert reads 'none', and a
	 * DMARC pass counts only for the address the message shows (forShownSender).
	 *
	 * The app NEVER computes these verdicts itself.
	 *
	 * @param string     $raw_email
	 * @param array|null $provider_auth  Optional upstream verdicts: keys
	 *                                   spf/dkim/dmarc (each ?string) + source.
	 * @return array{dkim:string,spf:string,dmarc:string,source:string}
	 */
	private function readAuthResults($raw_email, $provider_auth = null) {
		// 1. Provider-supplied verdicts (only honored with a non-empty source).
		if (is_array($provider_auth) && !empty($provider_auth['source'])) {
			return self::forShownSender(array(
				'dkim'   => ($provider_auth['dkim']  ?? null) ?: 'none',
				'spf'    => ($provider_auth['spf']   ?? null) ?: 'none',
				'dmarc'  => ($provider_auth['dmarc'] ?? null) ?: 'none',
				'dmarc_policy' => $provider_auth['dmarc_policy'] ?? null,
				'dmarc_domain' => $provider_auth['dmarc_domain'] ?? null,
				'source' => (string)$provider_auth['source'],
			), (string)$raw_email);
		}

		// 2. Standard Authentication-Results (Postfix milter path).
		$authserv_id = strtolower(trim((string)$this->settings->get_setting('mailbox_mail_hostname')));
		$ar = AuthenticationResults::fromMessage($raw_email, $authserv_id);
		if ($ar) {
			return self::forShownSender(array(
				'dkim'   => $ar->dkim()  ?: 'none',
				'spf'    => $ar->spf()   ?: 'none',
				'dmarc'  => $ar->dmarc() ?: 'none',
				'dmarc_policy' => $ar->dmarcPolicy(),
				'dmarc_domain' => $ar->dmarcDomain(),
				'source' => 'milter',
			), (string)$raw_email);
		}

		// 3. Nothing trusted.
		return array(
			'dkim'   => 'unverified',
			'spf'    => 'unverified',
			'dmarc'  => 'unverified',
			'dmarc_policy' => null,
			'source' => 'none',
		);
	}

	/**
	 * The spam verdict (spam_learning_in_core.md § The verdict, in order).
	 * Pure: every fact it reads was gathered beforehand (spamDecision), so the
	 * order itself is testable with no database. The first step that answers wins:
	 *
	 *   0. filing off                                      → NULL
	 *   1. the auth rule (InboundEmailMessage::authRuleSaysSpam) → spam   'auth'
	 *   2. an rspamd score at or over SCANNER_FLOOR        → spam   'scanner'
	 *   3. a relationship                                  → ham    'reply' | 'contact'
	 *                                                               | 'correspondent' | 'rescued'
	 *   4. the sender record: taught spam twice, never ham → spam   'sender_history'
	 *   5. the corpus is voting and p ≥ SpamBayes::SPAM_AT → spam   'bayes'
	 *   6. the corpus is voting and p ≤ SpamBayes::HAM_AT  → ham    'bayes'
	 *   7. the scanner signal says spam                    → spam   'scanner'
	 *   8. otherwise                                       → ham    'none'
	 *
	 * Nothing overrides step 1: a DMARC failure under an enforcing policy means the
	 * From is unattested, so no claim about the sender can rescue it. A failure under
	 * p=none is not step 1's to decide; it reaches the corpus as a meta token. Nothing but a mail rule overrides
	 * step 2: a score rspamd itself would reject at is spam even from a contact,
	 * because a compromised correspondent passes DMARC and thread-hijack phishing
	 * replays real Message-IDs. The Spam view's "Always allow sender" rule is the
	 * deliberate way past both, with one exception no rule lifts: a DMARC fail
	 * under an enforcing policy, where the From domain has disowned the message
	 * (InboundEmailMessage::senderDomainDisowns). Mail rules run after this and are
	 * otherwise final.
	 *
	 * Relationships other than `reply` count only when DMARC passed, so a spammer
	 * cannot borrow a contact's address; `reply` needs no DMARC, because knowing a
	 * private Message-ID is the proof. Any spam teaching for the sender cancels
	 * `contact`, `correspondent` and `rescued`.
	 *
	 * The verdict is recorded on the row and is never rejection: a judged-spam
	 * message is held out of the inbox and never forwarded, and a wrong guess
	 * costs a click.
	 *
	 * @param array $f auth (array), scanner (['signal','score','source']), reply (bool),
	 *                 contact (bool), record (?array: sent, spam, ham), bayes
	 *                 (['state' => off|untrained|scored, 'p' => ?float])
	 * @return array{verdict:?string, reason:?string}
	 */
	private function classifySpam(array $f): array {
		if (!$this->spamFilingEnabled()) {
			return array('verdict' => null, 'reason' => null);
		}
		$spam = function (string $reason) { return array('verdict' => InboundEmailMessage::SPAM_VERDICT_SPAM, 'reason' => $reason); };
		$ham  = function (string $reason) { return array('verdict' => InboundEmailMessage::SPAM_VERDICT_HAM, 'reason' => $reason); };

		$auth = (array)($f['auth'] ?? array());
		if (InboundEmailMessage::authRuleSaysSpam($auth)) {
			return $spam('auth');
		}

		$scanner = (array)($f['scanner'] ?? array());
		$score = $scanner['score'] ?? null;
		if (($scanner['source'] ?? null) === 'rspamd' && $score !== null && (float)$score >= self::SCANNER_FLOOR) {
			return $spam('scanner');
		}

		$record = is_array($f['record'] ?? null) ? $f['record'] : array('sent' => 0, 'spam' => 0, 'ham' => 0);
		if (!empty($f['reply'])) {
			return $ham('reply');
		}
		if (strtolower((string)($auth['dmarc'] ?? '')) === 'pass' && intval($record['spam']) === 0) {
			if (!empty($f['contact'])) {
				return $ham('contact');
			}
			if (intval($record['sent']) >= 1) {
				return $ham('correspondent');
			}
			if (intval($record['ham']) >= 1) {
				return $ham('rescued');
			}
		}

		if (intval($record['spam']) >= 2 && intval($record['ham']) === 0) {
			return $spam('sender_history');
		}

		$bayes = (array)($f['bayes'] ?? array());
		if (($bayes['state'] ?? '') === 'scored' && $bayes['p'] !== null) {
			if ((float)$bayes['p'] >= SpamBayes::SPAM_AT) {
				return $spam('bayes');
			}
			if ((float)$bayes['p'] <= SpamBayes::HAM_AT) {
				return $ham('bayes');
			}
		}

		if (($scanner['signal'] ?? 'none') === 'spam') {
			return $spam('scanner');
		}
		return $ham('none');
	}

	/** Whether suspected spam is filed at all (the one switch most owners answer). */
	private function spamFilingEnabled(): bool {
		return (bool)$this->settings->get_setting('mailbox_spam_filtering_enabled');
	}

	/**
	 * Gather everything the verdict reads about one arriving message, decide it,
	 * and return what the row stores. The plaintext is in hand here and nowhere
	 * later on a sealing mailbox, so the sender fingerprint and the meta tokens
	 * are derived now, from clear facts.
	 *
	 * @param InboundEmailAlias|null $alias  the mailbox; null for catch-all mail
	 * @param array      $auth          readAuthResults()
	 * @param array      $content_spam  the arriving scanner signal (resolveContentSpam)
	 * @param array      $parsed        parseEmail() shape: from, from_email, headers
	 * @param array|null $bodies        ['plain','html'] for the corpus vote; null = no vote
	 * @param bool       $arriving      false for mail that did not just arrive (an archive
	 *                                  import): no burst token
	 * @param string|null $subject      the decoded subject when $parsed has none to decode
	 * @return array{verdict:?string, reason:?string, meta:?string, fingerprint:?string}
	 */
	public function spamDecision($alias, array $auth, array $content_spam, array $parsed, ?array $bodies,
			bool $arriving = true, ?string $subject = null): array {
		$alias_id = ($alias && $alias->key) ? intval($alias->key) : 0;
		$sender = $this->senderDisplayString($parsed);
		$fingerprint = SpamSenderRecords::fingerprintOfSender($sender);
		$record = ($alias_id > 0) ? SpamSenderRecords::get($alias_id, $fingerprint) : null;

		$meta = $this->spamMetaTokens($alias_id, $auth, $content_spam, $record,
			$arriving ? (string)($parsed['from_email'] ?? '') : '');

		// Steps 1 and 2 need none of what follows. Mail they decide — the kind that
		// arrives in bursts — skips the relationship lookups and the corpus vote.
		$at_floor = ($content_spam['source'] ?? null) === 'rspamd' && ($content_spam['score'] ?? null) !== null
			&& (float)$content_spam['score'] >= self::SCANNER_FLOOR;
		if (InboundEmailMessage::authRuleSaysSpam($auth) || $at_floor) {
			$early = $this->classifySpam(array('auth' => $auth, 'scanner' => $content_spam));
			return array(
				'verdict'     => $early['verdict'],
				'reason'      => $early['reason'],
				'meta'        => self::spamMetaString($meta, array('state' => 'off')),
				'fingerprint' => $fingerprint,
			);
		}

		$headers = $parsed['headers'] ?? array();
		$header = function (string $name) use ($headers): string {
			$v = $headers[$name] ?? '';
			return is_array($v) ? (string)($v[0] ?? '') : (string)$v;
		};
		$reply = ($alias_id > 0) && SpamSenderRecords::repliesToComposed($alias_id,
			SpamSenderRecords::referencedIds($header('references'), $header('in-reply-to')));

		$bayes = array('state' => 'off', 'p' => null);
		if ($bodies !== null && MailboxSpamPolicy::learningEnabled()) {
			$bayes = SpamBayes::classify(SpamBayes::hashes(SpamBayes::tokens(array(
				'subject'    => $subject ?? $this->decodeMimeHeader((string)($parsed['subject'] ?? '')),
				'body_plain' => (string)($bodies['plain'] ?? ''),
				'body_html'  => (string)($bodies['html'] ?? ''),
				'sender'     => $sender,
				'meta'       => $meta,
			))));
		}

		$verdict = $this->classifySpam(array(
			'auth'    => $auth,
			'scanner' => $content_spam,
			'reply'   => $reply,
			'contact' => $alias_id > 0 && SpamSenderRecords::isContact($alias_id, $fingerprint),
			'record'  => $record,
			'bayes'   => $bayes,
		));
		return array(
			'verdict'     => $verdict['verdict'],
			'reason'      => $verdict['reason'],
			'meta'        => self::spamMetaString($meta, $bayes),
			'fingerprint' => $fingerprint,
		);
	}

	/**
	 * The meta tokens: weak signals the corpus learns the weight of from the
	 * user's own teaching instead of from weights tuned by hand. Computed from
	 * clear facts only.
	 *
	 * @param string $burst_address the From address to test for a burst; '' skips it
	 * @return string[]
	 */
	public function spamMetaTokens(int $alias_id, array $auth, array $content_spam, ?array $record,
			string $burst_address = ''): array {
		$tokens = array();
		if ($record === null || intval($record['messages']) === 0) {
			$tokens[] = 'first_contact';
		}
		if ($alias_id <= 0) {
			$tokens[] = 'catch_all';
		}
		foreach (array('dmarc', 'spf', 'dkim') as $k) {
			$tokens[] = $k . ':' . SpamMeta::canonicalAuth((string)($auth[$k] ?? ''));
		}
		// A DMARC fail the domain asked us not to act on (p=none). The auth rule does not
		// file it, so the corpus learns its weight from the user's teaching instead.
		if (SpamMeta::canonicalAuth((string)($auth['dmarc'] ?? '')) === 'fail'
				&& strtolower(trim((string)($auth['dmarc_policy'] ?? ''))) === 'none') {
			$tokens[] = 'dmarc_monitored_fail';
		}
		$source = (string)($content_spam['source'] ?? '');
		$score = $content_spam['score'] ?? null;
		if ($source !== '' && $score !== null && is_numeric($score)) {
			$band = (int)(floor(max(-20.0, min(40.0, (float)$score)) / 2) * 2);
			$tokens[] = 'scanner:' . SpamMeta::canonicalSource($source) . ':' . $band;
		}
		if ($burst_address !== '' && $this->isBurst($burst_address, $alias_id)) {
			$tokens[] = 'burst';
		}
		return $tokens;
	}

	/** iem_spam_meta: the meta tokens and whether the corpus was voting (SpamMeta's short form). */
	private static function spamMetaString(array $tokens, array $bayes): string {
		$state = (string)($bayes['state'] ?? 'off');
		if ($state === 'scored') {
			$p = (float)$bayes['p'];
			$state = ($p >= SpamBayes::SPAM_AT) ? 'spam' : (($p <= SpamBayes::HAM_AT) ? 'ham' : 'undecided');
		}
		return SpamMeta::encode($tokens, $state);
	}

	/**
	 * Did this sender reach BURST_ALIASES or more of this deployment's mailboxes
	 * within the last BURST_WINDOW_MINUTES? Read from the routing log, which
	 * carries the From (or, on a sealing mailbox, the envelope sender) of every
	 * delivery. Never fails ingest.
	 */
	private function isBurst(string $address, int $alias_id): bool {
		$address = strtolower(trim($address, " \t<>"));
		if ($address === '' || strpos($address, '@') === false) {
			return false;
		}
		try {
			$stmt = DbConnector::get_instance()->get_db_link()->prepare(
				"SELECT COUNT(DISTINCT iel_iea_inbound_email_alias_id) FROM iel_inbound_email_logs
				  WHERE iel_create_time > NOW() - INTERVAL '" . intval(self::BURST_WINDOW_MINUTES) . " minutes'
				    AND iel_iea_inbound_email_alias_id IS NOT NULL
				    AND iel_iea_inbound_email_alias_id <> ?
				    AND LOWER(iel_from_address) LIKE ?");
			$stmt->execute(array($alias_id, '%' . addcslashes($address, '%_\\') . '%'));
			// The mailbox this message reached counts too.
			return intval($stmt->fetchColumn()) + 1 >= self::BURST_ALIASES;
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: burst lookup failed: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * The spam disposition of a Fortress row its owner's browser parsed
	 * (mailbox/fortress_parse_store): the X-Spam* header values the browser
	 * read out of the relay-sealed message, read by readSpamHeader() exactly
	 * as they would be off the raw, and the auth verdicts the pull stored.
	 * The server never sees the From, so the only relationship is a reply to
	 * mail the user sent, noted at pull time ($prior_reason 'reply',
	 * storeRelayPending), and there is no content for the corpus.
	 *
	 * @param array $spam_headers x_spam, x_spam_flag, x_spam_score, x_spam_status
	 * @param array{dkim:string,spf:string,dmarc:string,source:string} $auth
	 * @return array{verdict:?string, reason:?string, meta:?string, score:?float}
	 */
	public function spamFromBrowserHeaders(array $spam_headers, array $auth, ?string $prior_reason = null,
			int $alias_id = 0): array {
		$names = array('x_spam' => self::SPAM_FLAG_HEADER, 'x_spam_flag' => self::SPAM_FLAG_HEADER . '-Flag',
			'x_spam_score' => self::SPAM_SCORE_HEADER, 'x_spam_status' => self::SPAM_STATUS_HEADER);
		$block = '';
		foreach ($names as $key => $name) {
			$value = trim(str_replace(array("\r", "\n"), ' ', (string)($spam_headers[$key] ?? '')));
			if ($value !== '') {
				$block .= $name . ': ' . substr($value, 0, 500) . "\r\n";
			}
		}
		$content = ($block === '') ? array('signal' => 'none', 'score' => null, 'source' => null)
			: $this->readSpamHeader($block . "\r\n");
		$verdict = $this->classifySpam(array(
			'auth'    => $auth,
			'scanner' => $content,
			'reply'   => ($prior_reason === 'reply'),
			'bayes'   => array('state' => 'off', 'p' => null),
		));
		// No sender, so no sender record: first_contact is unknowable and left out.
		$meta = array_values(array_diff($this->spamMetaTokens($alias_id, $auth, $content, array('messages' => 1)),
			array('first_contact')));
		return array('verdict' => $verdict['verdict'], 'reason' => $verdict['reason'],
			'meta' => self::spamMetaString($meta, array('state' => 'off')), 'score' => $content['score']);
	}

	/**
	 * The scanner signal that arrived WITH the message
	 * (spam_learning_in_core.md): a webhook provider's own flag, or the
	 * X-Spam header a relay or this box's milter stamped. Never computes
	 * anything, and never asks a scanner: rspamd stamps headers on the way in and
	 * the app reads them. Returns ['signal' => spam|ham|none, 'score' => ?float,
	 * 'source' => ?string], where source names who produced the score — 'rspamd'
	 * for a header, the provider key for a webhook flag — so scales never mix.
	 *
	 *   - Webhook providers (Mailgun/SendGrid/SES) supply their own content/reputation
	 *     spam flag in the authenticated payload; the dispatcher hands it in as
	 *     $provider_spam. It is a content signal, NOT an auth verdict, so it arrives as
	 *     a sibling argument rather than inside $provider_auth.
	 *   - Postfix path ($provider_spam null): read the rspamd milter's X-Spam header off
	 *     the raw, trusted on the same basis as the Authentication-Results line (the
	 *     milter is ours; an external X-Spam is stripped by rspamd before it re-stamps).
	 *
	 * @param string     $raw_email
	 * @param array|null $provider_spam  ['result'=>spam|ham|none,'score'=>?float,'source'=>key]
	 * @return array{signal:string,score:?float,source:?string}
	 */
	private function resolveContentSpam($raw_email, $provider_spam = null): array {
		// Webhook provider signal (only honored with a non-empty source).
		if (is_array($provider_spam) && !empty($provider_spam['source'])) {
			$result = strtolower(trim((string)($provider_spam['result'] ?? 'none')));
			$signal = in_array($result, array('spam', 'ham'), true) ? $result : 'none';
			$score  = (isset($provider_spam['score']) && is_numeric($provider_spam['score']))
				? (float)$provider_spam['score'] : null;
			return array('signal' => $signal, 'score' => $score,
				'source' => strtolower(substr((string)$provider_spam['source'], 0, 20)));
		}

		// Postfix milter / relay header path.
		return $this->readSpamHeader((string)$raw_email);
	}

	/**
	 * Parse the rspamd milter's X-Spam headers off a raw message into a scanner
	 * signal (specs/inbound_email_content_spam_filtering.md). Mirrors
	 * readAuthResults: it reads a verdict the milter stamped, never computing one.
	 *
	 * rspamd's milter_headers 'spam' routine adds 'X-Spam: Yes' (and an
	 * 'X-Spam-Flag: YES') only when it flags the message, so a present-and-affirmative
	 * flag is the spam signal and its absence is 'none' — the header never asserts
	 * ham. The score is read from X-Spam-Score when present, else from the score=
	 * field of X-Spam-Status, which rspamd stamps on every message it scans, flagged
	 * or not: the verdict order's SCANNER_FLOOR and the scanner meta token read it.
	 * Only the header block (before the first blank line) is scanned, so body text
	 * cannot spoof it.
	 *
	 * @param string $raw_email
	 * @return array{signal:string,score:?float,source:?string}
	 */
	private function readSpamHeader($raw_email): array {
		$normalized = str_replace("\r\n", "\n", (string)$raw_email);
		$split_pos = strpos($normalized, "\n\n");
		$header_block = ($split_pos === false) ? $normalized : substr($normalized, 0, $split_pos);

		$flag = $this->firstHeaderValue($header_block, self::SPAM_FLAG_HEADER);
		// Also accept the X-Spam-Flag: YES variant rspamd stamps alongside X-Spam.
		if ($flag === null) {
			$flag = $this->firstHeaderValue($header_block, self::SPAM_FLAG_HEADER . '-Flag');
		}
		$is_spam = ($flag !== null) && in_array(strtolower(trim($flag)), array('yes', 'true', '1'), true);

		$score = null;
		$score_raw = $this->firstHeaderValue($header_block, self::SPAM_SCORE_HEADER);
		if ($score_raw !== null && preg_match('/-?\d+(\.\d+)?/', $score_raw, $m)) {
			$score = (float)$m[0];
		} else {
			// rspamd-native: X-Spam-Status: Yes, score=5.20 required=5.00
			$status = $this->firstHeaderValue($header_block, self::SPAM_STATUS_HEADER);
			if ($status !== null && preg_match('/score=\s*(-?\d+(\.\d+)?)/i', $status, $m)) {
				$score = (float)$m[1];
			}
		}

		$stamped = ($flag !== null || $score !== null);
		return array(
			'signal' => $is_spam ? 'spam' : 'none',
			'score'  => $score,
			'source' => $stamped ? 'rspamd' : null,
		);
	}

	/**
	 * First value of a header (case-insensitive) from an already-isolated header
	 * block, or null if absent. Continuation lines are not needed for the short
	 * single-token X-Spam* values, so this reads the first matching line only.
	 */
	private function firstHeaderValue($header_block, $name): ?string {
		foreach (explode("\n", $header_block) as $line) {
			if (preg_match('/^' . preg_quote($name, '/') . '\s*:\s*(.*)$/i', $line, $m)) {
				return $m[1];
			}
		}
		return null;
	}

	/** A limit of forwards per window as it is set; 0 is no limit. */
	private function forwardLimit(string $setting, int $default): int {
		$value = trim((string)$this->settings->get_setting($setting));
		return $value === '' ? $default : max(0, intval($value));
	}

	/**
	 * Check per-alias rate limit using the inbound email log table.
	 */
	protected function checkAliasRateLimit($alias_id) {
		$db = DbConnector::get_instance()->get_db_link();
		$window = intval($this->settings->get_setting('mailbox_forwarding_rate_limit_window')) ?: 3600;
		$max = $this->forwardLimit('mailbox_forwarding_rate_limit_per_alias', 50);
		if ($max === 0) {
			return true;
		}

		$sql = "SELECT COUNT(*) as cnt FROM iel_inbound_email_logs
				WHERE iel_iea_inbound_email_alias_id = ?
				AND iel_status = 'forwarded'
				AND iel_create_time > NOW() - INTERVAL '" . intval($window) . " seconds'";
		$stmt = $db->prepare($sql);
		$stmt->execute([$alias_id]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);

		return ($row['cnt'] < $max);
	}

	/**
	 * Check per-domain rate limit using the inbound email log table.
	 *
	 * Uses iel_ied_inbound_email_domain_id directly — populated on every
	 * transaction since the local-mailbox change, so catch-all stores are
	 * also visible to per-domain counting without joining the alias table.
	 */
	protected function checkDomainRateLimit($domain_id) {
		$db = DbConnector::get_instance()->get_db_link();
		$window = intval($this->settings->get_setting('mailbox_forwarding_rate_limit_window')) ?: 3600;
		$max = $this->forwardLimit('mailbox_forwarding_rate_limit_per_domain', 200);
		if ($max === 0) {
			return true;
		}

		$sql = "SELECT COUNT(*) as cnt FROM iel_inbound_email_logs
				WHERE iel_ied_inbound_email_domain_id = ?
				AND iel_status = 'forwarded'
				AND iel_create_time > NOW() - INTERVAL '" . intval($window) . " seconds'";
		$stmt = $db->prepare($sql);
		$stmt->execute([$domain_id]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);

		return ($row['cnt'] < $max);
	}

	/**
	 * Log an inbound email transaction.
	 *
	 * $domain_id is recorded directly on the log row so the Logs viewer's
	 * domain filter and the per-domain rate-limit query work without a
	 * join through the alias table — and so catch-all stores (alias null)
	 * remain visible to the domain filter.
	 *
	 * The log is not sealed, so a mailbox that seals its mail leaves no content
	 * in it: no subject (logSubjectFor()), and the sender is the envelope
	 * address alone (logFromFor()). A plaintext mailbox logs both. The body is
	 * never logged.
	 */
	public function logTransaction($parsed, $alias, $status, $to_address, $destinations = null, $error = null, $domain_id = null, $message_id = null) {
		$entry = InboundEmailLog::CreateEntry(
			$this->logFromFor($parsed, $alias, $domain_id),
			$to_address,
			$this->logSubjectFor($parsed, $alias),
			$destinations,
			$status,
			$alias ? $alias->key : null,
			$error,
			$domain_id,
			$message_id
		);
		$this->logged_ids[] = intval($entry->key);
		if (count($this->logged_ids) > 512) {
			// A long-running caller that never takes them (a mail import) keeps
			// only the recent ones; the relay pull takes them after every entry.
			$this->logged_ids = array_slice($this->logged_ids, -256);
		}
	}

	/**
	 * The routing-log ids written since the last call, and forget them. The relay
	 * pull stamps its spool id on the lines one entry produced, which is how a
	 * re-pulled entry (its ack lost) is recognised and not routed twice.
	 *
	 * @return int[]
	 */
	public function takeLoggedIds(): array {
		$ids = $this->logged_ids;
		$this->logged_ids = array();
		return $ids;
	}

	/**
	 * The sender a routing-log line may carry. On a plaintext mailbox, the From
	 * header as it arrived. On a sealing one (Private or Fortress) the log is
	 * not sealed, so it carries the envelope sender's bare address — the
	 * Return-Path the MTA stamped, else the From header's addr-spec — and never
	 * the display name, which is content the sealed row keeps to itself. With
	 * no mailbox the domain's posture decides.
	 */
	private function logFromFor($parsed, $alias, $domain_id): string {
		$from = (string)($parsed['from'] ?? '');
		if ($from === '') {
			return '';
		}
		if ($alias && $alias->key) {
			$sealing = $alias->seals_content();
		} else {
			$domain = intval($domain_id) > 0 ? new InboundEmailDomain(intval($domain_id), TRUE) : null;
			$sealing = $domain && $domain->key && $domain->seals_content();
		}
		if (!$sealing) {
			return $from;
		}
		$return_path = $parsed['headers']['return-path'] ?? '';
		if (is_array($return_path)) {
			$return_path = (string)($return_path[0] ?? '');
		}
		$return_path = trim((string)$return_path, " \t<>");
		if ($return_path !== '' && strpos($return_path, '@') !== false) {
			return $return_path;
		}
		$address = trim((string)($parsed['from_email'] ?? ''), " \t<>");
		return (strpos($address, '@') !== false) ? $address : '';
	}

	/**
	 * The subject a routing-log line may carry: the decoded header on a plaintext
	 * mailbox, nothing on a sealing one (the log is not sealed, and a subject is
	 * content). With no alias the line belongs to a rejection or a catch-all,
	 * whose posture is the domain's; the domain is not in hand here, so those
	 * lines carry no subject either.
	 */
	private function logSubjectFor($parsed, $alias): string {
		if (!$alias || !$alias->key || $alias->seals_content()) {
			return '';
		}
		return $this->decodeMimeHeader((string)($parsed['subject'] ?? ''));
	}

	/**
	 * A header value (Subject, display names) as readable UTF-8: encoded words
	 * decoded, raw UTF-8 kept (MailHeaderText).
	 */
	private function decodeMimeHeader($value) {
		if ($value === '' || $value === null) {
			return '';
		}
		return MailHeaderText::decode((string)$value);
	}

	/**
	 * Split a raw MIME message into best-effort plain and html bodies.
	 *
	 * Primary path: a full Horde_Mime_Part walk using the SAME inline-text
	 * rule as enumerateNonTextParts() — the bodies are the first inline
	 * text/plain and text/html parts at ANY nesting depth, so the standard
	 * Gmail shape (mixed → related → alternative) resolves correctly and the
	 * body/attachment enumerations can never disagree about which parts are
	 * the bodies. Falls back to the legacy hand-rolled splitter if the MIME
	 * parse throws. The original raw_email is always preserved separately
	 * (iem_raw_message), so imperfect decoding never loses data.
	 *
	 * Returns ['plain' => string, 'html' => string].
	 */
	public function extractBodies($raw_email, $parsed) {
		try {
			$message = MimeParse::parseMessage($raw_email);

			$result = ['plain' => '', 'html' => ''];
			$enclosing = array();
			foreach ($message->partIterator() as $part) {
				if ($part->getPrimaryType() === 'multipart') { continue; }
				$id   = (string)$part->getMimeId();
				$type = strtolower((string)$part->getType());
				$name = $part->getName();
				$disp = $part->getDisposition();
				$isInlineText = ($type === 'text/plain' || $type === 'text/html')
					&& $disp !== 'attachment' && ($name === null || $name === '')
					&& !self::insideAttachedMessage($id, $enclosing);
				if ($part->getPrimaryType() === 'message') { $enclosing[] = $id . '.'; }
				if (!$isInlineText) { continue; }
				$text = $this->toUtf8((string)$part->getContents(), $part->getCharset());
				if ($type === 'text/html' && $result['html'] === '') {
					$result['html'] = $text;
				} elseif ($type === 'text/plain' && $result['plain'] === '') {
					$result['plain'] = $text;
				}
				if ($result['plain'] !== '' && $result['html'] !== '') { break; }
			}
			return $result;
		} catch (\Throwable $e) {
			error_log('InboundEmailRouter: MIME body walk failed, using legacy splitter: ' . $e->getMessage());
		}

		return $this->extractBodiesLegacy($raw_email, $parsed);
	}

	/**
	 * Hand-rolled body splitter (multipart handled two levels deep): the
	 * bodies of a message that MimeParse refuses, from its first thousand parts.
	 *
	 * Returns ['plain' => string, 'html' => string].
	 */
	protected function extractBodiesLegacy($raw_email, $parsed) {
		$result = ['plain' => '', 'html' => ''];

		$headers = $parsed['headers'] ?? [];
		$ct_raw = $headers['content-type'] ?? '';
		if (is_array($ct_raw)) { $ct_raw = $ct_raw[0]; }
		$cte = $headers['content-transfer-encoding'] ?? '';
		if (is_array($cte)) { $cte = $cte[0]; }

		// Get the full message body (everything after the first blank line)
		$normalized = str_replace("\r\n", "\n", $raw_email);
		$split_pos = strpos($normalized, "\n\n");
		$body = ($split_pos !== false) ? substr($normalized, $split_pos + 2) : $normalized;

		// Single-part: no multipart, treat as html or plain by content-type
		if (stripos($ct_raw, 'multipart/') === false) {
			$decoded = $this->decodePartBody($body, $cte);
			$charset = $this->extractCharset($ct_raw);
			$decoded = $this->toUtf8($decoded, $charset);
			if (stripos($ct_raw, 'text/html') !== false) {
				$result['html'] = $decoded;
			} else {
				$result['plain'] = $decoded;
			}
			return $result;
		}

		// Multipart — extract boundary
		if (!preg_match('/boundary\s*=\s*"?([^";\s]+)"?/i', $ct_raw, $bm)) {
			$result['plain'] = $this->toUtf8($body, $this->extractCharset($ct_raw));
			return $result;
		}
		$boundary = $bm[1];
		$left = MimeParse::MAX_PARTS;
		$take = function (array $p) use (&$result): void {
			$type = (string)($p['headers']['content-type'] ?? '');
			$which = stripos($type, 'text/html') !== false ? 'html' : ($type === '' || stripos($type, 'text/plain') !== false ? 'plain' : null);
			if ($which !== null && $result[$which] === '') {
				$result[$which] = $this->toUtf8($this->decodePartBody($p['body'], $p['headers']['content-transfer-encoding'] ?? ''),
					$this->extractCharset($type));
			}
		};

		$parts = $this->splitMultipart($body, $boundary);
		if (!$parts) {
			$result['plain'] = $this->toUtf8($body, $this->extractCharset($ct_raw)); // its border is not in it
		}
		foreach ($parts as $part) {
			if (--$left < 0 || ($result['plain'] !== '' && $result['html'] !== '')) {
				break;
			}
			$p = $this->parseMimePart($part);
			$type = (string)($p['headers']['content-type'] ?? '');
			if (stripos($type, 'multipart/') === false) {
				$take($p);
				continue;
			}
			if (preg_match('/boundary\s*=\s*"?([^";\s]+)"?/i', $type, $inner)) {
				foreach ($this->splitMultipart($p['body'], $inner[1]) as $sub) {
					if (--$left < 0) {
						break;
					}
					$take($this->parseMimePart($sub));
				}
			}
		}

		return $result;
	}

	private function splitMultipart($body, $boundary) {
		$delim = '--' . $boundary;
		$end = '--' . $boundary . '--';
		// Strip off everything before the first boundary and the closing terminator
		$pos = strpos($body, $delim);
		if ($pos === false) {
			return [];
		}
		$body = substr($body, $pos);
		$end_pos = strpos($body, $end);
		if ($end_pos !== false) {
			$body = substr($body, 0, $end_pos);
		}
		// Split on the boundary delimiter
		$raw_parts = array_slice(preg_split('/(^|\n)--' . preg_quote($boundary, '/') . '\r?\n/', $body, MimeParse::MAX_PARTS + 2) ?: [],
			0, MimeParse::MAX_PARTS + 1); // what stands before the first border is the first
		$parts = [];
		foreach ($raw_parts as $rp) {
			$rp = trim($rp);
			if ($rp !== '' && substr($rp, 0, 2) !== '--') {
				$parts[] = $rp;
			}
		}
		return $parts;
	}

	private function parseMimePart($part) {
		$normalized = str_replace("\r\n", "\n", $part);
		$split_pos = strpos($normalized, "\n\n");
		if ($split_pos === false) {
			return ['headers' => [], 'body' => $normalized];
		}
		$header_block = substr($normalized, 0, min($split_pos, self::HEADER_BYTES));
		$body = substr($normalized, $split_pos + 2);
		$headers = [];
		$current = null;
		foreach (explode("\n", $header_block) as $line) {
			if (preg_match('/^\s+/', $line) && $current !== null) {
				$headers[$current] .= ' ' . trim($line);
			} elseif (preg_match('/^([^:]+):\s*(.*)$/', $line, $m)) {
				$current = strtolower(trim($m[1]));
				$headers[$current] = trim($m[2]);
			}
		}
		return ['headers' => $headers, 'body' => $body];
	}

	private function decodePartBody($body, $encoding) {
		$encoding = strtolower(trim($encoding));
		if ($encoding === 'quoted-printable') {
			return quoted_printable_decode($body);
		}
		if ($encoding === 'base64') {
			return base64_decode($body) ?: '';
		}
		// 7bit / 8bit / binary / unspecified
		return $body;
	}

	private function extractCharset($content_type) {
		if (preg_match('/charset\s*=\s*"?([^";\s]+)"?/i', $content_type, $m)) {
			return strtoupper(trim($m[1]));
		}
		return '';
	}

	private function toUtf8($text, $charset) {
		if ($text === '' || $text === null) {
			return '';
		}
		// DocumentText::toUtf8 is the platform's one answer to "make these
		// sender-authored bytes valid UTF-8". Senders declare charsets PHP has
		// never heard of (KS_C_5601-1987, WINDOWS-1256, a literal "charset=US-
		// ASCII"), and on PHP 8 an unknown name makes mb_convert_encoding THROW
		// — @ silences warnings, not ValueError — which was failing whole
		// messages whose raw bytes were fine. The shared ladder catches both
		// converters, falls back to detection, and always returns usable text;
		// the pristine original is preserved in iem_raw_message regardless.
		return DocumentText::toUtf8((string)$text, (string)$charset);
	}

	/**
	 * Build the From-header display name for a forwarded message. The original
	 * sender's address is replaced with the site's verified address for
	 * deliverability, so the display name is what carries who the mail is
	 * really from. The mailing-list style "via <site>" suffix can be turned
	 * off with the mailbox_from_show_via setting.
	 */
	private function forwardedFromDisplay($original_sender_name, bool $unreadable = false) {
		$original_sender_name = $unreadable ? 'Unreadable sender' : $original_sender_name;
		$site = $this->settings->get_setting('defaultemailname') ?: 'Inbound Email';
		if ((string)$this->settings->get_setting('mailbox_from_show_via') === '0') {
			return $original_sender_name ? $original_sender_name : 'Forwarded';
		}
		return $original_sender_name
			? $original_sender_name . ' via ' . $site
			: 'Forwarded via ' . $site;
	}

	/**
	 * The sender string stored in iem_sender: '"Name" <addr>', or the bare
	 * address when the header carries no usable name.
	 *
	 * The reader shows the name and keeps the address on hover, so keeping only
	 * the address left recipients reading local parts — "no-reply", "meet",
	 * "product". The name is text a stranger chose: MailAddressList reads the
	 * line strictly and cleans the name before it goes beside the address.
	 */
	private function senderDisplayString(array $parsed): string {
		return MailAddressList::senderFromHeader((string)($parsed['from'] ?? ''));
	}
}
?>
