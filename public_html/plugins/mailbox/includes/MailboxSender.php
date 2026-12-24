<?php
/**
 * MailboxSender - compose + send a Reply / Reply-All / Forward AS a mailbox, then
 * store the sent copy as an outbound row so the reader shows the full dialog.
 *
 * Every send funnels through the one outbound pipeline: the mailbox is resolved to
 * a transport (resolveOutboundTransport) and the message is sent via
 * EmailSender::send($msg, false, $transport). This class owns the reader-feature
 * concerns ONLY — building the message (quote/forward body, threading headers,
 * re-attached originals + uploads), the scope check, and persisting the local
 * outbound row. It never re-decides transport.
 *
 * Scope: the source (replied-to / forwarded) message must belong to a mailbox the
 * viewer may access; that mailbox is also the sending identity. Unmatched
 * (NULL-alias) mail has no mailbox to send AS and is rejected.
 *
 * Failure is synchronous (queue_on_failure = false): a failed send stores NO row
 * and returns an error the reader shows inline; the draft stays in the compose
 * panel for "fix and Send again" (spec §10). Once the carrier has taken the
 * message it has left, so nothing after that point fails the send: a Sent copy
 * that cannot be stored comes back as sent, with a warning saying so.
 *
 * Forward re-attach is ONE manifest-driven loop dispatching each row on where its
 * bytes live (specs/implemented/inbound_email_attachment_storage.md): a file-backed row
 * (ima_fil_file_id) reads its private File; a 'remote' row fetches the part from
 * the IMAP source; a legacy raw row extracts it from the stored raw. Inline (cid:)
 * parts are re-embedded with their Content-ID via EmailMessage::attachInlineData()
 * so forwarded inline images still render.
 *
 * User uploads (not forwarded originals) persist on the SENT copy: after the
 * transport send succeeds, each accepted upload is stored as a private File
 * (fil_source = email_attachment, owned by the sending user) with an ima_
 * manifest row on the new outbound message — the same manifest/serving
 * plumbing that already renders and downloads inbound attachments, so the
 * sent copy shows what went out with no new rendering code
 * (specs/implemented/inbound_email_compose_attachments.md).
 *
 * A fourth mode, `new` (MODE_NEW), starts a conversation from scratch: there
 * is no source message, so identity comes directly from `alias_id` (still
 * gated by the same viewer->canAccess() grant), the subject is sent as
 * entered with no Re:/Fwd: prefix, the body carries no quote block, and no
 * reply threading headers are set. The stored row's thread key is the new
 * message's own Message-ID — the same "singleton thread" rule inbound
 * ingest uses — so a recipient's reply threads back into this conversation
 * (specs/implemented/inbound_email_new_message_compose.md).
 *
 * COMPOSE MATURITY (specs/mailbox_compose_maturity.md § Phase 1). send() also accepts
 * `bcc` (parsed like To/Cc, delivered as true envelope Bcc, stored in the sealed
 * iem_bcc column — never merged into iem_recipient), `body_html` (the rich composer's
 * HTML, server-sanitized via MailboxHtmlSanitizer and authoritative; the plaintext
 * `body` param still works for degraded clients), and `inline_manifest` (local-id =>
 * filename for pasted/dragged inline images, embedded with a minted Content-ID and
 * cid-rewritten into the stored/sent HTML). The stored iem_body_plain is derived from
 * the final sanitized HTML.
 *
 * @version 1.39 - whatBecameOf() says what happened to a draft that is no longer there, without a send
 * @version 1.38 - a send that names a draft already sent or deleted elsewhere is refused (MailboxDraftRefusal), and
 *   one draft is sent by one request at a time; a compose is marked personal, so everyone sees its To and Cc
 * @version 1.37.1 - Cc and Bcc people the message could not be sent to are named too
 * @version 1.37 - a send Joinery Direct had partly delivered when the carrier failed is recorded partial, and the words
 *   say who has the message already (failedSend())
 * @version 1.36 - a send Joinery Direct and the carrier shared, with everyone reached, is recorded sent, not partial
 * @version 1.35 - a program's From, To, Cc and Reply-To are split first and decoded after (headerRecipients()), so an
 *   encoded name may hold a comma or a bracket
 * @version 1.34 - a send attempt holds a Direct list only when Direct took some recipient
 * @version 1.33 - the browser's zone is read by LibraryFunctions::time_zone_name()
 * @version 1.32 - text cut to a length is cut between characters, never inside one
 * @version 1.31 - a part saved on a draft whose bytes cannot be read refuses the send (it was skipped);
 *   a send whose Sent copy could not keep an upload says so in its warning; a Sent copy's part keeps a
 *   name of any length after sealed mail was opened: storeUploadedPart(), the one writer of an uploaded
 *   part for a Sent copy and a draft (neutral File name, the name declared the writer's own, cut when
 *   several owners' mail is open; a part whose row fails takes its File with it)
 * @version 1.30 - quote=in_body: the body already holds the quote or forwarded message as the writer
 *   left it, so none is added; its blockquotes get the quote bar, a forward's inline parts go as
 *   attachments; the quote's date is written in the browser's zone (quote_tz) with the weekday;
 *   a forward's header names Cc
 * @version 1.29 - attachment rows are marked ima_inline_by_body: decided by the body they were written with (B5)
 * @version 1.28 - a sent Fortress draft's delete runs as rule_checked_write() (loadDraftInScope checked it)
 * @version 1.27 - a carried-over header keeps its raw UTF-8 (MailHeaderText, B30)
 * @version 1.26 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.25 - sendRaw(): send what a mail program composed (whole MIME + envelope) through
 *   the same pipeline, carried over part for part; storeRawOutbound(): store one as Sent
 * @version 1.24 - a send records its recipients in the sender records and a reply teaches its source ham
 *   (spam_learning_in_core.md)
 * @version 1.23.1 - review of 2026-09-27: a Fortress mailbox sends only a browser-sealed or hollow
 *   draft (B2); a failed send is recorded on a Fortress draft (B10); upload_count refuses a send
 *   PHP cut short (B6)
 * @version 1.23 - a Fortress source is quoted from what the browser opened (source_open), a forward
 *   carries the parts the browser re-uploads, and a Fortress draft is sent from what the browser
 *   posts and then deleted, never morphed (specs/client_custody_mail.md § R6)
 * @version 1.22 - a Fortress source is refused for reply and forward, with a clear message
 * @version 1.21 - a Fortress Sent copy: attachments seal in the browser format with nothing
 *   about the file in the clear, search text / snippet / manifest are sealed beside it,
 *   and a Fortress mailbox never APPENDs a copy to a provider
 * @version 1.20 - the Sent row takes its Message-ID and thread key after it is sealed:
 *   a reply has opened the sealed original, and SealedEgressGuard refuses a long
 *   plain string on an INSERT, so a reply sent before any draft was saved lost its
 *   Sent row. A Sent copy that cannot be stored no longer fails a send the carrier
 *   already took — send() returns it as sent, with a warning and a log reference
 * @version 1.19.1 - comment wording: Private plus the relay-sealing and sending-lock add-ons
 * @version 1.19 - every send writes a MailboxSendAttempt row — sent, failed, or partly
 *   Direct-delivered — with the transport, the carrier's receipt and the error, so
 *   a refused send is no longer a toast nobody can find again
 *   (specs/mailbox_message_timeline.md A2, B2)
 * @version 1.18 - typed recipients keep their display names: parseAddressList()
 *                 returns email + name (quoted names honoured) and the name
 *                 reaches the To/Cc/Bcc headers and the Sent row's iem_to / iem_cc
 * @version 1.17 - the Sent row records its To and Cc lists separately
 *                 (iem_to / iem_cc) beside the merged iem_recipient
 * @version 1.16 - sendCapabilityFor(): the one answer to "can this mailbox send
 *                  right now", shared by send() itself, the reader's compose
 *                  preflight and the Setup tab's Sending row. An IMAP-source
 *                  mailbox whose feed is disabled, unauthorized, or generic-IMAP
 *                  without SMTP is refused BEFORE a message is written, with the
 *                  same words the send would fail with
 *                  (specs/imap_source_domain_boundaries.md §5, §7)
 * @version 1.15 - buildRawMime() assembles the APPENDed Sent copy through
 *                  SmtpMailer::applyMessage() + preSend(), the mapping every SMTP
 *                  send uses. Horde_Mime_Mail::getRaw() throws "No base part set"
 *                  unless a send() has run first, so every APPEND to a source Sent
 *                  folder had failed since the feature shipped (logged, swallowed)
 * @version 1.14 - sealTargetFor(): the mailbox's posture decides whether a Sent
 *                  copy is sealed, not whether its owner holds a vault, so a
 *                  Standard mailbox stops encrypting its own sent mail
 *                  (specs/bugfix_self_addressed_send.md)
 * @version 1.13 - a compose send always stores its outbound row; the filed
 *                  Sent copy reconciles to it by Message-ID
 */

require_once(PathHelper::getIncludePath('includes/EmailMessage.php'));
require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
require_once(PathHelper::getIncludePath('includes/OutboundTransport.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // declares VaultLockedException
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxViewer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxHtmlSanitizer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxIndex.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_message_attachments_class.php'));

/**
 * A user-facing send failure (bad input, transport unavailable, original gone).
 * The code says whether trying again could help: REFUSED for the message
 * itself (it will be refused again as it is), 0 for anything else.
 */
class MailboxSenderException extends Exception {
	const REFUSED = 554;
}

/**
 * A send blocked because the vault window is closed — a content action under the
 * locked-state contract (specs/mailbox_security_levels.md § 4.2). Distinct from a
 * plain send failure so the native API can return `locked: true` (prompt one-tap
 * unlock, then resume) rather than an error; the web reader's existing
 * MailboxSenderException catch still surfaces the message.
 */
class MailboxLockedException extends MailboxSenderException {}

/**
 * The draft a send names can no longer be sent as that draft, so nothing was
 * sent: a send without it would leave out the attachments saved with it.
 * $reason is the code an API caller reads; the caller may send what it holds
 * as a new message by leaving draft_id out.
 */
class MailboxDraftRefusal extends MailboxSenderException {
	/** It was sent. */
	const SENT = 'draft_sent';
	/** It is not there any more: sent or deleted, or never this person's. */
	const GONE = 'draft_gone';
	/** Another request is sending it at this moment. */
	const SENDING = 'draft_sending';

	/** What became of a draft that is not there any more. */
	const BECAME = array(
		self::SENT => 'This message was already sent, from another window or device.',
		self::GONE => 'This draft was sent or deleted in another window or on another device.',
	);

	const WORDS = array(
		self::SENT    => self::BECAME[self::SENT] . ' It was not sent again.',
		self::GONE    => self::BECAME[self::GONE] . ' Nothing was sent now.',
		self::SENDING => 'This message is being sent from another window or device. Look in Sent in a minute.',
	);

	/** @var string one of the constants above */
	public $reason;

	public function __construct(string $reason) {
		parent::__construct(self::WORDS[$reason]);
		$this->reason = $reason;
	}
}

class MailboxSender {

	const MODE_REPLY      = 'reply';
	const MODE_REPLY_ALL  = 'reply_all';
	const MODE_FORWARD    = 'forward';
	const MODE_NEW        = 'new';

	/** Upload caps (server-side enforcement, §10). */
	const MAX_UPLOAD_FILES = 10;
	const MAX_UPLOAD_BYTES = 10485760;   // 10 MB per file
	const MAX_TOTAL_BYTES  = 26214400;   // 25 MB total (incl. re-attached originals)

	/** The request-log feature a sent Fortress draft's id is noted under. */
	const DRAFT_SENT_FEATURE = 'mailbox_draft_sent';

	/** @var MailboxViewer */
	private $viewer;

	public function __construct(MailboxViewer $viewer) {
		$this->viewer = $viewer;
	}

	/**
	 * Compose and send. Returns ['ok'=>true, 'outbound_id'=>int] on success —
	 * outbound_id 0 plus a 'warning' when the message left but its Sent copy
	 * could not be stored. Throws MailboxSenderException with a user-facing
	 * message on any failure before the message left (validation, transport,
	 * original-no-longer-available, send failure). A send that names a draft
	 * (draft_id) which was already sent or deleted throws MailboxDraftRefusal.
	 *
	 * @param array $params  mode, source_id (reply/reply_all/forward) or
	 *                       alias_id (new), to, cc, subject, body
	 * @param array $files   normalized upload entries (name,type,tmp_name,size,error)
	 */
	public function send(array $params, array $files = array()): array {
		$draft_id = intval($params['draft_id'] ?? 0);
		if ($draft_id <= 0) {
			return $this->compose($params, $files);
		}
		// One request at a time sends a draft: a second one (the button pressed in
		// two windows) waits here and then finds it sent.
		$db = DbConnector::get_instance()->get_db_link();
		$lock = 'mailbox_draft_send:' . $draft_id;
		try {
			$db->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute(array($lock));
		} catch (PDOException $e) {
			if ($e->getCode() !== '55P03') { throw $e; }   // anything but a wait that ran out
			throw new MailboxDraftRefusal(MailboxDraftRefusal::SENDING);
		}
		try {
			return $this->compose($params, $files);
		} finally {
			$db->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute(array($lock));
		}
	}

	/** send(), once the draft it names (if any) is this request's alone. */
	private function compose(array $params, array $files): array {
		$mode = (string)($params['mode'] ?? '');
		if (!in_array($mode, array(self::MODE_REPLY, self::MODE_REPLY_ALL, self::MODE_FORWARD, self::MODE_NEW), true)) {
			throw new MailboxSenderException('Unknown compose action.');
		}

		if ($mode === self::MODE_NEW) {
			// No source message: identity comes straight from the selected mailbox,
			// gated by the same "a grant means full access" rule as every other mode.
			$source = null;
			$alias_id = intval($params['alias_id'] ?? 0);
			if ($alias_id <= 0) {
				throw new MailboxSenderException('Choose a mailbox to send as.');
			}
			if (!$this->viewer->canAccess($alias_id)) {
				throw new MailboxSenderException('You do not have access to this mailbox.');
			}
			$alias = new InboundEmailAlias($alias_id, TRUE);
			if (!$alias->key || $alias->get('iea_delete_time')) {
				throw new MailboxSenderException('The selected mailbox no longer exists.');
			}
		} else {
			$source = $this->loadSourceInScope(intval($params['source_id'] ?? 0));
			$alias_id = intval($source->get('iem_iea_inbound_email_alias_id'));
			$alias = new InboundEmailAlias($alias_id, TRUE);
			if (!$alias->key || $alias->get('iea_delete_time')) {
				throw new MailboxSenderException('The mailbox for this conversation no longer exists.');
			}
		}
		$alias_address = strtolower($alias->get_full_address());

		// Resolve "send AS this mailbox" — connected IMAP account or hosted alias.
		// The same answer the compose preflight gave, so the refusal a person
		// sees before writing is the refusal the send would give after.
		$capability = self::sendCapabilityFor($alias);
		if (!$capability['ok']) {
			throw new MailboxSenderException($capability['error']);
		}
		$account = $capability['account'];
		$transport = $capability['transport'];
		$from_address = $transport->fromAddress ?: $alias_address;

		// Recipients: trust the (admin-entered) To/Cc/Bcc; for reply-all the client
		// pre-populates To/Cc, but the server is the authority on what is sent. Bcc
		// is accepted in every mode (a private copy list is orthogonal to Cc, which
		// forward suppresses).
		$to = $this->parseAddressList($params['to'] ?? '');
		$cc = ($mode === self::MODE_FORWARD) ? array() : $this->parseAddressList($params['cc'] ?? '');
		$bcc = $this->parseAddressList($params['bcc'] ?? '');
		if (empty($to)) {
			throw new MailboxSenderException('Add at least one recipient.');
		}

		// The user's own body portion. body_html (rich composer) is server-sanitized
		// against the strict allowlist and is authoritative; the plaintext `body`
		// param remains the path for mobile / degraded clients. Reading the source's
		// sealed subject for normalizeSubject requires an open window — composing is
		// always in-window (specs/implemented/inbound_email_encryption_at_rest.md §
		// 4.6), but a window can close mid-compose; surface that cleanly.
		$body_html_param = trim((string)($params['body_html'] ?? ''));
		$userHtml = $body_html_param !== ''
			? MailboxHtmlSanitizer::sanitize($body_html_param, true)
			: $this->textToHtml((string)($params['body'] ?? ''));
		try {
			$quote = $source !== null ? $this->sourceQuote($source, $params['source_open'] ?? null) : null;
			$subject = $this->normalizeSubject((string)($params['subject'] ?? ''), $mode,
				$quote !== null ? $quote['subject'] : '');
		} catch (VaultLockedException $e) {
			throw new MailboxLockedException('Your vault is locked — unlock it to reply to or forward this message.');
		}
		$message_id = $this->generateMessageId($from_address);

		$email = new EmailMessage();
		$email->from($from_address, $alias->get('iea_description') ?: null);
		foreach ($to as $r) { $email->to($r['email'], $r['name'] !== '' ? $r['name'] : null); }
		foreach ($cc as $r) { $email->cc($r['email'], $r['name'] !== '' ? $r['name'] : null); }
		foreach ($bcc as $r) { $email->bcc($r['email'], $r['name'] !== '' ? $r['name'] : null); }
		$email->subject($subject);
		$email->messageId($message_id);
		$email->personal();

		// Threading: replies are In-Reply-To/References the original; a forward
		// starts a fresh external thread (no reply headers) but still files into
		// this conversation locally (§5). A new message has no original to thread
		// from — the recipient's reply threads back via its own Message-ID (§6 of
		// the new-message spec, resolveThreadKey()/storeOutboundRow() below).
		if ($mode !== self::MODE_FORWARD && $mode !== self::MODE_NEW) {
			$this->applyThreadingHeaders($email, $source);
		}

		// Forward re-attaches the original's attachments; uploads ride along in
		// every mode. Inline (cid:) images among the uploads are embedded and their
		// placeholder cid rewritten into the user's HTML before it is quoted/sent.
		// An end-to-end source's parts are opened in the browser, which posts them
		// with the uploads (inline ones under their Content-ID as the local id).
		$total = 0;
		// A forward whose writer edited the message shown (quote=in_body) carries
		// a body with none of the original's images in it, so its inline parts go
		// as ordinary attachments: kept, and not orphaned under a Content-ID
		// nothing names.
		$quote_in_body = ($params['quote'] ?? '') === 'in_body';
		if ($mode === self::MODE_FORWARD && !InboundEmailMessage::isBrowserSealed($source)) {
			$total += $this->attachOriginal($email, $source, $quote_in_body);
		}
		// Draft-morph (specs/mailbox_compose_maturity.md § Phase 2): sending from a
		// saved draft reuses its row and its already-persisted attachments in place.
		// Re-attach those stored parts to the outgoing message (they were uploaded on
		// an earlier autosave, so they are not in this request's $files).
		//
		// A Fortress draft is sealed in the browser, which re-posts its parts with
		// this send; its Sent row is a fresh one, and the draft is deleted after.
		$draft = null;
		$draft_id = intval($params['draft_id'] ?? 0);
		$morph_dek = null;
		$fortress_draft = null;
		if ($draft_id > 0) {
			$draft = $this->draftToSend($draft_id);
			if ($this->isFortressDraft($draft, $alias)) {
				$fortress_draft = $draft;
				$draft = null;
			}
			if ($draft !== null) {
				// Unwrap the sealed draft's DEK ONCE, up front (Fix 2): a sealed draft
				// with a closed window fails here — before anything reaches the wire —
				// and the same DEK decrypts its stored attachments/inline parts and is
				// threaded into the morph so its sealed wrapping is never overwritten.
				$morph_dek = $this->assertDraftSendable($draft);
				$total += $this->attachStoredAttachments($email, $draft, $morph_dek);
				$total += $this->attachStoredInline($email, $draft, $userHtml, $morph_dek, $total);
			}
		}

		// PHP drops files past max_file_uploads with only a warning; a send that
		// says how many it posted is refused rather than sent without some.
		$declared = intval($params['upload_count'] ?? -1);
		if ($declared >= 0 && $declared !== count($files)) {
			throw new MailboxSenderException('Too many files for one message: this server takes '
				. intval(ini_get('max_file_uploads')) . '. Nothing was sent.');
		}
		$inline_manifest = self::parseInlineManifest($params['inline_manifest'] ?? '');
		// A forward of an end-to-end message posts the original's parts as uploads,
		// so the file count allows as many more as the original really has.
		$forwarded_parts = ($mode === self::MODE_FORWARD && InboundEmailMessage::isBrowserSealed($source))
			? count(new MultiInboundMessageAttachment(array('message_id' => intval($source->key)))) : 0;
		$uploads = $this->attachUploads($email, $files, $total, $inline_manifest, $forwarded_parts);
		if (!empty($uploads['cid_replace'])) {
			$userHtml = strtr($userHtml, $uploads['cid_replace']);
			if ($quote !== null && $quote['from_browser']) {
				$quote['html'] = strtr($quote['html'], $uploads['cid_replace']);
			}
		}

		// Wrap the (cid-rewritten) user HTML with the server-side quote/forward
		// block, then derive the stored plaintext from the final HTML. A compose
		// whose writer edited or removed the quote it was shown posts the body
		// with the quote in it (quote=in_body), and nothing is added but the
		// quote bar the sanitizer took off its blockquotes.
		if ($quote_in_body) {
			$userHtml = preg_replace('/<blockquote>/i', '<blockquote style="' . self::QUOTE_STYLE . '">', $userHtml);
		}
		$this->quoteTimeZone = LibraryFunctions::time_zone_name($params['quote_tz'] ?? '');
		try {
			$body_html = $this->buildBody($mode, $userHtml, $quote_in_body ? null : $quote);
		} catch (VaultLockedException $e) {
			throw new MailboxLockedException('Your vault is locked — unlock it to reply to or forward this message.');
		}
		$email->html($body_html);
		$email->text(MailboxHtmlSanitizer::toPlainText($body_html));

		// The attempt record (specs/mailbox_message_timeline.md A2): written once
		// the transport has answered, whatever it answered, so a refused send leaves
		// the same kind of row a delivered one does. Recording never fails the send.
		$sender = new EmailSender();
		$attempt = function (string $outcome, ?string $error, ?int $row_id, ?string $sent_copy = null)
				use ($sender, $alias, $account, $transport, $source, $draft, $message_id, $from_address, $to, $cc, $bcc) {
			$this->recordAttempt($sender->lastSendReport(), $outcome, $error, $row_id, $sent_copy,
				$alias, $account, $transport, $source, $draft, $message_id, $from_address, $to, $cc, $bcc);
		};
		$draft_row_id = $draft !== null ? intval($draft->key)
			: ($fortress_draft !== null ? intval($fortress_draft->key) : null);

		// One pipeline, synchronous (no retry-queue): success/failure is shown now.
		try {
			// Building the body opens the quoted source and the sealed DKIM key,
			// so this process is hot by the time it gets here. The egress is the
			// whole point and the user authorised it by pressing send in their own
			// session, on their own mailbox — see EmailSender::EGRESS_USER_COMPOSE.
			$ok = $sender->send($email, false, $transport->transport, EmailSender::EGRESS_USER_COMPOSE);
		} catch (VaultLockedException $e) {
			// Signing a protected identity domain unwraps its sealed DKIM key, so it
			// is a content action under the locked-state contract: a closed window
			// (never opened, or lapsed mid-compose) prompts the same one-tap unlock
			// rather than escaping an unsigned/ambient send. Nothing reached a
			// transport, so there is no attempt to record.
			throw new MailboxLockedException('Your vault is locked — unlock it to send from this address.');
		} catch (Throwable $e) {
			error_log('MailboxSender: send threw for alias ' . $alias_id . ': ' . $e->getMessage());
			throw self::failedSend($sender, $email, $attempt, $draft_row_id, $e->getMessage());
		}
		if (!$ok) {
			throw self::failedSend($sender, $email, $attempt, $draft_row_id);
		}

		// §9 Sent / compose interop, only when the feed opted into compose/Sent sync.
		// Dedup is Message-ID only: the source Sent copy (provider-filed or APPENDed)
		// reconciles to one row on the next Sent ingest by Message-ID.
		//
		// The send always stores its own row below, whichever way the copy gets
		// filed. The Message-ID this message carries is the one the provider
		// keeps, so the ingest matches its filed copy to that row and adopts the
		// locator onto it rather than inserting a second one.
		$sent_copy = MailboxSendAttempt::SENT_COPY_NOT_APPLICABLE;
		// A Fortress mailbox never APPENDs: the copy would sit in plaintext on the
		// provider. It cannot have a feed (the level refuses one); this holds anyway.
		if ($account && $account->showCompose() && !$alias->is_fortress()) {
			if ($transport->filesSent) {
				$sent_copy = MailboxSendAttempt::SENT_COPY_PROVIDER;
			} else {
				// The provider's SMTP does not file Sent (generic / self-hosted): APPEND
				// the exact MIME ourselves, carrying the same Message-ID so the ingest
				// dedups. Best-effort — a failed APPEND never fails the send.
				$sent_copy = $this->appendSentCopy($account, $email)
					? MailboxSendAttempt::SENT_COPY_APPENDED : MailboxSendAttempt::SENT_COPY_APPEND_FAILED;
			}
		}

		try {
			$stored = $this->storeOutboundRow($source, $alias, $mode, $from_address,
				$to, $cc, $bcc, $subject, $email, $message_id, $draft, $morph_dek);
		} catch (Throwable $e) {
			// The message LEFT; the local copy failed to store. The attempt says so,
			// on the draft when there was one, so the send is not a mystery later.
			// Reporting it as a failure would invite the person to send it again.
			$attempt(MailboxSendAttempt::OUTCOME_SENT, null, $draft_row_id, $sent_copy);
			$this->recordForSpamFilter($alias, $mode, $to, $cc, $bcc, $source, null);
			$ref = self::errorReference();
			error_log('MailboxSender [' . $ref . ']: sent for alias ' . $alias_id . ', but the Sent copy could not be stored: '
				. get_class($e) . ': ' . $e->getMessage());
			return array('ok' => true, 'outbound_id' => 0, 'warning' => self::unsavedCopyWarning($sent_copy, $ref));
		}
		$attempt(MailboxSendAttempt::OUTCOME_SENT, null, intval($stored['id']), $sent_copy);
		$this->recordForSpamFilter($alias, $mode, $to, $cc, $bcc, $source, intval($stored['id']));
		$unkept = $this->storeCopyParts($stored, $uploads, $from_address, $subject, $email);
		if ($fortress_draft !== null) {
			// The draft goes and its Sent row is another one, so this is what tells a
			// second send of it that it was sent (draftToSend()).
			RequestLogger::log(self::DRAFT_SENT_FEATURE, 'send', true,
				array('user_id' => $this->viewer->getUserId(), 'key' => (string)intval($fortress_draft->key)));
			try {
				// loadDraftInScope() checked the mailbox grant and that the viewer wrote it.
				SystemBase::rule_checked_write(function () use ($fortress_draft) {
					$fortress_draft->permanent_delete();
				});
			} catch (Throwable $e) {
				error_log('MailboxSender: sent draft ' . $fortress_draft->key . ' could not be deleted: ' . $e->getMessage());
			}
		}

		// A draft morphed IN PLACE into the Sent row (same id, now at-or-below every
		// index's high-water mark), so a plain `id > since` fold never revisits it.
		// Queue the id on each grantee's search-index bookkeeping for an explicit
		// refold (Fix 6). Best-effort — never fails the send.
		if ($draft !== null) {
			MailboxIndex::enqueueRefold(intval($alias->key), intval($stored['id']));
		}

		// Sending does NOT touch the contact store (§ Phase 4). A contact is something
		// the user chose to keep, so it is added by hand or imported — never as a side
		// effect of traffic, in either direction.

		$result = array('ok' => true, 'outbound_id' => $stored['id']);
		if ($unkept > 0) {
			// The message left whole; only this site's Sent copy is short. Said, or
			// the writer reads the Sent copy as what the recipient got.
			$result['warning'] = 'Your message was sent with all of its attachments. '
				. ($unkept === 1 ? 'One of them' : $unkept . ' of them')
				. ' could not be kept in the Sent copy here, so that copy shows fewer than were sent.';
		}
		return $result;
	}

	/**
	 * Send a message a mail program composed — whole MIME plus its envelope —
	 * AS $alias, through the same pipeline as a reader send: the send
	 * capability (connected account or hosted alias, the hidden-origin rules),
	 * EmailSender with the injected transport (in-app DKIM, test mode, Joinery
	 * Direct, the hot-turn egress rule), the attempt record and the spam
	 * filter's sender records. The program's bytes are not replayed: the
	 * message is carried over part for part into an EmailMessage and sent as
	 * Joinery sends everything, so it leaves signed as this mailbox.
	 *
	 * What carries over: From display name (the address must be this mailbox),
	 * To, Cc, the envelope's other recipients as Bcc, Subject, Reply-To,
	 * In-Reply-To / References, the plain and HTML bodies, attachments, and
	 * inline (cid:) parts with their Content-IDs. The Message-ID is kept when
	 * its right side is this mailbox's domain, otherwise one is minted here.
	 * What cannot: a message signed or encrypted as a whole (PGP/MIME,
	 * S/MIME) — re-sending it part for part would break the signature, so it is
	 * refused, saying why.
	 *
	 * The Sent copy is the program's own message (Bcc kept, local headers and
	 * the program's Message-ID replaced as sent), stored through
	 * storeRawOutbound().
	 *
	 * @param string   $mail_from the program's envelope sender, kept for the
	 *        record only: the envelope sender is always the mailbox's own,
	 *        decided by its transport (hidden origin, SRS), whatever a program asks
	 * @param string[] $rcpt_to the envelope recipients
	 * @return array{ok:bool, outbound_id:int, message_id:string, warning?:string}
	 * @throws MailboxSenderException (MailboxLockedException when the signing key
	 *         needs an unlock that is not open)
	 */
	public function sendRaw(InboundEmailAlias $alias, string $raw_mime, string $mail_from, array $rcpt_to): array {
		if (!$alias->key || $alias->get('iea_delete_time')) {
			throw new MailboxSenderException('That mailbox no longer exists.', MailboxSenderException::REFUSED);
		}
		if (!$this->viewer->canAccess(intval($alias->key))) {
			throw new MailboxSenderException('You do not have access to this mailbox.', MailboxSenderException::REFUSED);
		}
		if ($alias->is_fortress()) {
			throw new MailboxSenderException('Fortress mail is sent from your own devices only.', MailboxSenderException::REFUSED);
		}
		if (strlen($raw_mime) > self::MAX_TOTAL_BYTES + 2097152) {
			throw new MailboxSenderException('This message is larger than the 25 MB this mailbox sends.', MailboxSenderException::REFUSED);
		}
		$alias_address = strtolower($alias->get_full_address());

		$capability = self::sendCapabilityFor($alias);
		if (!$capability['ok']) {
			throw new MailboxSenderException($capability['error'], MailboxSenderException::REFUSED);
		}
		$account = $capability['account'];
		$transport = $capability['transport'];
		$from_address = $transport->fromAddress ?: $alias_address;

		$carried = $this->carryOverRaw($raw_mime, $rcpt_to, $alias, $from_address);
		$email = $carried['email'];
		$message_id = $carried['message_id'];
		$to = $carried['to'];
		$cc = $carried['cc'];
		$bcc = $carried['bcc'];
		$source = $carried['source'];

		$sender = new EmailSender();
		$attempt = function (string $outcome, ?string $error, ?int $row_id, ?string $sent_copy = null)
				use ($sender, $alias, $account, $transport, $source, $message_id, $from_address, $to, $cc, $bcc) {
			$this->recordAttempt($sender->lastSendReport(), $outcome, $error, $row_id, $sent_copy,
				$alias, $account, $transport, $source, null, $message_id, $from_address, $to, $cc, $bcc);
		};

		try {
			// The person wrote this message and handed it to their own mail
			// program to send as their own mailbox — the same claim a reader
			// send makes (EmailSender::EGRESS_USER_COMPOSE).
			$ok = $sender->send($email, false, $transport->transport, EmailSender::EGRESS_USER_COMPOSE);
		} catch (VaultLockedException $e) {
			throw new MailboxLockedException('Your vault is locked — unlock it to send from this address.');
		} catch (Throwable $e) {
			error_log('MailboxSender: raw send threw for alias ' . $alias->key . ': ' . $e->getMessage());
			throw self::failedSend($sender, $email, $attempt, null, $e->getMessage());
		}
		if (!$ok) {
			throw self::failedSend($sender, $email, $attempt, null);
		}

		$sent_copy = MailboxSendAttempt::SENT_COPY_NOT_APPLICABLE;
		if ($account && $account->showCompose()) {
			if ($transport->filesSent) {
				$sent_copy = MailboxSendAttempt::SENT_COPY_PROVIDER;
			} else {
				$sent_copy = $this->appendSentCopy($account, $email)
					? MailboxSendAttempt::SENT_COPY_APPENDED : MailboxSendAttempt::SENT_COPY_APPEND_FAILED;
			}
		}

		$mode = $carried['mode'];
		try {
			$row_id = $this->storeRawOutbound($alias, $carried['stored_raw']);
		} catch (Throwable $e) {
			$attempt(MailboxSendAttempt::OUTCOME_SENT, null, null, $sent_copy);
			$this->recordForSpamFilter($alias, $mode, $to, $cc, $bcc, $source, null);
			$ref = self::errorReference();
			error_log('MailboxSender [' . $ref . ']: raw send for alias ' . $alias->key . ' left, but the Sent copy could not be stored: '
				. get_class($e) . ': ' . $e->getMessage());
			return array('ok' => true, 'outbound_id' => 0, 'message_id' => $message_id,
				'warning' => self::unsavedCopyWarning($sent_copy, $ref));
		}
		$attempt(MailboxSendAttempt::OUTCOME_SENT, null, $row_id, $sent_copy);
		$this->recordForSpamFilter($alias, $mode, $to, $cc, $bcc, $source, $row_id);
		return array('ok' => true, 'outbound_id' => $row_id, 'message_id' => $message_id);
	}

	/**
	 * Store a message a mail program composed as an outbound (Sent) row of
	 * $alias, without sending it: the program put it in Sent itself (its copy of
	 * something it sent elsewhere, or a sent message it moved there). The same
	 * store an archive's Sent mail takes (InboundEmailRouter::storeMessage(),
	 * direction outbound): attachments split into private Files, the header
	 * block kept, sealed where the mailbox seals, read. Returns the row id — the
	 * existing row's when this Message-ID is already stored as this mailbox's
	 * Sent mail.
	 *
	 * @throws MailboxSenderException
	 */
	public function storeRawOutbound(InboundEmailAlias $alias, string $raw_mime): int {
		if (!$alias->key || $alias->get('iea_delete_time')) {
			throw new MailboxSenderException('That mailbox no longer exists.');
		}
		if (!$this->viewer->canAccess(intval($alias->key))) {
			throw new MailboxSenderException('You do not have access to this mailbox.');
		}
		if ($alias->is_fortress()) {
			throw new MailboxSenderException('Fortress mail is stored from your own devices only.');
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
		$router = new InboundEmailRouter();
		$parsed = $router->parseEmail($raw_mime);
		$domain = new InboundEmailDomain(intval($alias->get('iea_ied_inbound_email_domain_id')), TRUE);

		// iem_recipient on an outbound row is who it went to (content), the To
		// and Cc as the message carried them.
		$lists = $router->addressListsFromHeaders($parsed['headers'] ?? array());
		$recipients = array();
		foreach (array('to', 'cc') as $kind) {
			try {
				foreach ($this->parseAddressList(self::withoutGroups((string)($lists[$kind] ?? ''))) as $r) {
					$recipients[] = $r['email'];
				}
			} catch (MailboxSenderException $e) {
				// A list that does not parse still stores; the message carries it.
			}
		}

		$date = (string)(is_array($parsed['headers']['date'] ?? null)
			? $parsed['headers']['date'][0] : ($parsed['headers']['date'] ?? ''));
		$ts = $date !== '' ? strtotime($date) : false;
		$received = ($ts !== false && $ts > 0 && $ts <= time() + 86400) ? gmdate('Y-m-d H:i:s', $ts) : gmdate('Y-m-d H:i:s');

		$stored = $router->storeMessage($raw_mime, $parsed, $alias, $domain, implode(', ', $recipients),
			array('spf' => 'unverified', 'dkim' => 'unverified', 'dmarc' => 'unverified', 'source' => 'none'),
			array('score' => null, 'decision' => array('verdict' => null, 'reason' => null, 'meta' => null, 'fingerprint' => null)),
			array('direction' => 'outbound', 'is_read' => true, 'run_filters' => false, 'received_time' => $received));
		if (!empty($stored['message'])) {
			return intval($stored['message']->key);
		}
		$message_id_header = trim((string)(is_array($parsed['headers']['message-id'] ?? null)
			? $parsed['headers']['message-id'][0] : ($parsed['headers']['message-id'] ?? '')));
		$existing = $message_id_header !== ''
			? $router->duplicateMessageId(substr($message_id_header, 0, 255), implode(', ', $recipients), 'outbound') : null;
		if ($existing === null) {
			throw new MailboxSenderException('The message could not be stored.');
		}
		return intval($existing);
	}

	/**
	 * Carry a program-composed MIME message over into an EmailMessage sent as
	 * $alias (see sendRaw()), and the copy to store as Sent.
	 *
	 * @return array{email:EmailMessage, message_id:string, to:array, cc:array, bcc:array,
	 *               source:?InboundEmailMessage, stored_raw:string}
	 * @throws MailboxSenderException
	 */
	private function carryOverRaw(string $raw_mime, array $rcpt_to, InboundEmailAlias $alias, string $from_address): array {
		require_once(PathHelper::getIncludePath('includes/MimeParse.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
		$router = new InboundEmailRouter();
		$parsed = $router->parseEmail($raw_mime);
		$headers = $parsed['headers'] ?? array();
		$first = function (string $name) use ($headers): string {
			$v = $headers[$name] ?? '';
			return trim((string)(is_array($v) ? ($v[0] ?? '') : $v));
		};
		$decode = function (string $value): string {
			return MailHeaderText::decode($value);
		};

		try {
			$mime = MimeParse::parseMessage($raw_mime);
		} catch (Throwable $e) {
			throw new MailboxSenderException('The message could not be read: ' . $e->getMessage(), MailboxSenderException::REFUSED);
		}
		$top = strtolower((string)$mime->getType());
		if (in_array($top, array('multipart/signed', 'multipart/encrypted', 'application/pkcs7-mime',
				'application/x-pkcs7-mime'), true)) {
			throw new MailboxSenderException('This mailbox signs everything it sends as itself, which would break a '
				. 'message signed or encrypted as a whole (PGP/MIME or S/MIME). Send it without that, or use inline PGP.', MailboxSenderException::REFUSED);
		}

		// The From must be this mailbox. The display name the program set is kept.
		$from_list = $this->headerRecipients($first('from'));
		if (count($from_list) !== 1 || !in_array(strtolower($from_list[0]['email']),
				array(strtolower($alias->get_full_address()), strtolower($from_address)), true)) {
			throw new MailboxSenderException('This message is not from ' . $alias->get_full_address()
				. ', so it cannot be sent as this mailbox.', MailboxSenderException::REFUSED);
		}

		// The envelope is the authority on who receives it; the headers say who
		// was To and who was Cc, and everyone else on the envelope was Bcc.
		$envelope = array();
		foreach ($rcpt_to as $r) {
			$r = strtolower(trim((string)$r, " \t<>"));
			if ($r === '') {
				continue;
			}
			// A recipient the program was told would be tried, and that cannot
			// be sent to, is refused by name: never dropped while the rest go.
			if (!filter_var($r, FILTER_VALIDATE_EMAIL)) {
				throw new MailboxSenderException('This mailbox cannot send to ' . $r . '.', MailboxSenderException::REFUSED);
			}
			$envelope[$r] = true;
		}
		if (!$envelope) {
			throw new MailboxSenderException('Add at least one recipient.', MailboxSenderException::REFUSED);
		}
		$keep = function (array $list) use (&$envelope): array {
			$out = array();
			foreach ($list as $r) {
				$addr = strtolower($r['email']);
				if (isset($envelope[$addr])) {
					$out[] = $r;
					unset($envelope[$addr]);
				}
			}
			return $out;
		};
		$to = $keep($this->headerRecipients($headers['to'] ?? ''));
		$cc = $keep($this->headerRecipients($headers['cc'] ?? ''));
		$bcc = array();
		foreach (array_keys($envelope) as $addr) {
			$bcc[] = array('email' => $addr, 'name' => '');
		}
		if (!$to && !$cc) {
			// Everyone was Bcc ("To: undisclosed-recipients:;" is how a program
			// writes that). The message still needs a To, and it must name none
			// of them, or each would see every other: it is addressed to the
			// mailbox itself, and every recipient stays Bcc.
			$to = array(array('email' => $from_address, 'name' => ''));
		}

		// Keep the program's Message-ID when it names this mailbox's domain;
		// otherwise it may name the machine it was written on, so mint one.
		$domain = strtolower(substr(strrchr($alias->get_full_address(), '@') ?: '@', 1));
		$their_id = $first('message-id');
		$message_id = (preg_match('/^<[^<>@\s]+@([^<>@\s]+)>$/', $their_id, $m) && strtolower($m[1]) === $domain)
			? $their_id : $this->generateMessageId($from_address);

		$email = new EmailMessage();
		$email->from($from_address, $from_list[0]['name'] !== '' ? $from_list[0]['name'] : ($alias->get('iea_description') ?: null));
		foreach ($to as $r) { $email->to($r['email'], $r['name'] !== '' ? $r['name'] : null); }
		foreach ($cc as $r) { $email->cc($r['email'], $r['name'] !== '' ? $r['name'] : null); }
		foreach ($bcc as $r) { $email->bcc($r['email'], null); }
		$email->subject($decode($first('subject')));
		$email->messageId($message_id);
		$email->personal();
		$reply_to = $this->headerRecipients($first('reply-to'));
		if ($reply_to) {
			$email->replyTo($reply_to[0]['email']);
		}
		// Threading, and the headers a person sets in their program that change
		// what the recipient's program does: a read-receipt request, priority,
		// language, the Autocrypt/OpenPGP key announcements. Nothing else is
		// carried — every other header is Joinery's to write.
		foreach (array('in-reply-to' => 'In-Reply-To', 'references' => 'References',
				'disposition-notification-to' => 'Disposition-Notification-To', 'x-priority' => 'X-Priority',
				'importance' => 'Importance', 'priority' => 'Priority', 'content-language' => 'Content-Language',
				'organization' => 'Organization', 'autocrypt' => 'Autocrypt', 'openpgp' => 'OpenPGP',
				'user-agent' => 'User-Agent') as $key => $name) {
			$value = trim(preg_replace('/\s+/', ' ', $first($key)));
			if ($value !== '') {
				$email->header($name, substr($value, 0, 4000));
			}
		}

		// Bodies and parts.
		$plain = null;
		$html = null;
		$total = 0;
		$inside = null; // the MIME id of an attached message whose parts are its own, not ours
		foreach ($mime->partIterator() as $part) {
			$mime_id = (string)$part->getMimeId();
			if ($inside !== null && strpos($mime_id, $inside . '.') === 0) {
				continue;
			}
			if ($part->getPrimaryType() === 'multipart') {
				continue;
			}
			// A forwarded message attached whole ("forward as attachment") is
			// one part; the iterator would otherwise walk into it and send its
			// insides again as loose attachments.
			if ($part->getPrimaryType() === 'message') {
				$inside = $mime_id;
			}
			$type = strtolower((string)$part->getType());
			$name = (string)($part->getName() ?? '');
			$disposition = strtolower((string)$part->getDisposition());
			$content_id = trim((string)$part->getContentId(), '<> ');
			$is_body_text = ($type === 'text/plain' || $type === 'text/html') && $disposition !== 'attachment' && $name === '';
			if ($is_body_text && $content_id === '') {
				$text = (string)$part->getContents();
				$charset = (string)$part->getCharset();
				if ($charset !== '' && strtolower($charset) !== 'utf-8' && strtolower($charset) !== 'us-ascii') {
					$converted = @mb_convert_encoding($text, 'UTF-8', $charset);
					$text = $converted === false ? $text : $converted;
				}
				if ($type === 'text/plain' && $plain === null) { $plain = $text; continue; }
				if ($type === 'text/html' && $html === null) { $html = $text; continue; }
			}
			$bytes = (string)$part->getContents();
			$total += strlen($bytes);
			if ($total > self::MAX_TOTAL_BYTES) {
				throw new MailboxSenderException('This message is larger than the 25 MB this mailbox sends.', MailboxSenderException::REFUSED);
			}
			if ($name === '') {
				$name = ($type === 'text/calendar') ? 'invite.ics'
					: (($type === 'message/rfc822') ? 'forwarded-message.eml' : 'attachment');
			}
			$content_type = $type;
			if ($type === 'text/calendar' && ($method = $part->getContentTypeParameter('method'))) {
				$content_type .= '; method=' . preg_replace('/[^A-Za-z]/', '', (string)$method);
			}
			if ($content_id !== '' && $disposition !== 'attachment') {
				$email->attachInlineData($bytes, $content_id, $name, $content_type);
			} else {
				$email->attachData($bytes, $name, $content_type);
			}
		}
		if ($html !== null && trim($html) !== '') {
			$email->html($html);
			$email->text($plain !== null ? $plain : MailboxHtmlSanitizer::toPlainText($html));
		} else {
			$email->text($plain !== null ? $plain : '');
		}

		// The replied-to message, when it is in this mailbox: the attempt record
		// and the spam filter hear a reply as a reply.
		$source = null;
		$parent = $first('in-reply-to');
		if (preg_match('/<[^<>]+>/', $parent, $pm)) {
			$stmt = DbConnector::get_instance()->get_db_link()->prepare(
				"SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
				 WHERE iem_message_id_header = ? AND iem_iea_inbound_email_alias_id = ?
				   AND iem_delete_time IS NULL AND iem_direction IS DISTINCT FROM 'draft'
				 ORDER BY iem_inbound_email_message_id DESC LIMIT 1");
			$stmt->execute(array(substr($pm[0], 0, 255), intval($alias->key)));
			$sid = intval($stmt->fetchColumn());
			if ($sid > 0) {
				$source = new InboundEmailMessage($sid, TRUE);
			}
		}

		// A forward names its original in X-Forwarded-Message-Id (and in
		// In-Reply-To too): the spam filter hears it as a forward, not a reply.
		$mode = $first('x-forwarded-message-id') !== '' ? self::MODE_FORWARD
			: ($source !== null ? self::MODE_REPLY : self::MODE_NEW);

		return array(
			'email'      => $email,
			'message_id' => $message_id,
			'to'         => $to,
			'cc'         => $cc,
			'bcc'        => $bcc,
			'source'     => $source,
			'mode'       => $mode,
			'stored_raw' => self::sentCopyOf($raw_mime, $message_id, array_column($bcc, 'email')),
		);
	}

	/**
	 * An address list with RFC 5322 group syntax taken apart: an empty group
	 * ("undisclosed-recipients:;", what a program writes when everyone is Bcc)
	 * goes, and a named group's members stay as plain addresses.
	 */
	private static function withoutGroups(string $list): string {
		$list = preg_replace('/(^|,)\s*[^,:<>"@]+:\s*;/', '$1', $list);
		$list = preg_replace('/(^|,)\s*[^,:<>"@]+:/', '$1', $list);
		return trim(str_replace(';', ',', $list), " ,");
	}

	/**
	 * The program's message as this mailbox keeps it in Sent: its own bytes,
	 * minus the headers that describe the machine it was written on (Received,
	 * X-Originating-IP), with the Message-ID it was sent under. Bcc stays —
	 * the Sent copy is the sender's own record of who they wrote to — and
	 * when the program left it out (a submission carries none; the envelope
	 * named those recipients), it is written in from $bcc.
	 *
	 * @param string[] $bcc envelope recipients that were neither To nor Cc
	 */
	public static function sentCopyOf(string $raw_mime, string $message_id, array $bcc = array()): string {
		$split = strpos($raw_mime, "\r\n\r\n");
		$eol = "\r\n";
		if ($split === false) {
			$split = strpos($raw_mime, "\n\n");
			$eol = "\n";
		}
		if ($split === false) {
			return $raw_mime;
		}
		$head = substr($raw_mime, 0, $split);
		$body = substr($raw_mime, $split);
		$lines = preg_split('/\r?\n/', $head);
		$out = array();
		$skip = false;
		$had_id = false;
		foreach ($lines as $line) {
			if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
				if (!$skip) { $out[] = $line; }
				continue;
			}
			$name = strtolower(trim((string)strstr($line, ':', true)));
			$skip = in_array($name, array('received', 'x-originating-ip', 'message-id'), true);
			if ($name === 'message-id') {
				$out[] = 'Message-ID: ' . $message_id;
				$had_id = true;
				continue;
			}
			if (!$skip) { $out[] = $line; }
		}
		if (!$had_id) {
			$out[] = 'Message-ID: ' . $message_id;
		}
		$had_bcc = false;
		foreach ($out as $line) {
			if (stripos($line, 'bcc:') === 0) {
				$had_bcc = true;
			}
		}
		$bcc = array_values(array_filter($bcc, function ($a) { return filter_var($a, FILTER_VALIDATE_EMAIL); }));
		if (!$had_bcc && $bcc) {
			$out[] = 'Bcc: ' . implode(', ', $bcc);
		}
		return implode($eol, $out) . $body;
	}

	/**
	 * What a send tells the spam filter (spam_learning_in_core.md): the
	 * user writes to these addresses (their sender records count a composed
	 * send, so their mail reads as from a correspondent), and a reply says the
	 * message replied to is not spam. A forward says neither. Never fails the
	 * send: the message has already left.
	 */
	private function recordForSpamFilter(InboundEmailAlias $alias, string $mode, array $to, array $cc, array $bcc,
			?InboundEmailMessage $source, ?int $row_id): void {
		try {
			// The Sent copy is settled either way, so the backfill never counts it:
			// a forward's recipients are not people the user writes to.
			if ($row_id !== null && $row_id > 0) {
				InboundEmailMessage::updateColumns($row_id, array('iem_sender_recorded' => true));
			}
			if ($mode === self::MODE_FORWARD) {
				return;
			}
			$addresses = array_column(array_merge($to, $cc, $bcc), 'email');
			SpamSenderRecords::recordSent(intval($alias->key), $addresses);
			if ($source !== null && ($mode === self::MODE_REPLY || $mode === self::MODE_REPLY_ALL)) {
				SpamLearning::recordEvidence(array(intval($source->key)), InboundEmailMessage::SPAM_VERDICT_HAM);
			}
		} catch (Throwable $e) {
			error_log('MailboxSender: recording the send for the spam filter failed: ' . $e->getMessage());
		}
	}

	/**
	 * A short tag written into the error log beside a send problem and shown to
	 * the person with it, so the one line that explains their message can be
	 * found again without a timestamp hunt.
	 */
	public static function errorReference(): string {
		return 'mbx-' . bin2hex(random_bytes(3));
	}

	/**
	 * What to tell the person when the message left but its Sent copy could not
	 * be stored. Where the account's own Sent folder holds a copy, the next sync
	 * brings it into the conversation; otherwise there is no copy here at all,
	 * and the thing to prevent is a second send.
	 */
	private static function unsavedCopyWarning(string $sent_copy, string $ref): string {
		if ($sent_copy === MailboxSendAttempt::SENT_COPY_PROVIDER || $sent_copy === MailboxSendAttempt::SENT_COPY_APPENDED) {
			return 'Your message was sent. Its copy could not be saved here, but your Sent folder has one, and it '
				. 'appears in this conversation after the next mail check. (Reference ' . $ref . ')';
		}
		return 'Your message was sent, but its copy could not be saved to Sent. Do not send it again. '
			. '(Reference ' . $ref . ')';
	}

	// ── source + identity ──────────────────────────────────────────────────

	/** Load the replied-to/forwarded message, enforcing the viewer's scope. */
	private function loadSourceInScope(int $source_id): InboundEmailMessage {
		if ($source_id <= 0) {
			throw new MailboxSenderException('No source message specified.');
		}
		$source = new InboundEmailMessage($source_id, TRUE);
		if (!$source->key || $source->get('iem_delete_time')) {
			throw new MailboxSenderException('The message you are replying to no longer exists.');
		}
		$alias_id = intval($source->get('iem_iea_inbound_email_alias_id'));
		if ($alias_id <= 0) {
			throw new MailboxSenderException('This message belongs to no mailbox, so it cannot be replied to.');
		}
		if (!$this->viewer->canAccess($alias_id)) {
			throw new MailboxSenderException('You do not have access to this mailbox.');
		}
		return $source;
	}

	/**
	 * Can this mailbox send right now, and through what?
	 *
	 * One answer for every surface that asks: send() itself, the reader's
	 * compose preflight (so the banner appears before a message is written, not
	 * after), and the Setup tab's Sending row. A mailbox on a connected
	 * account's domain (specs/imap_source_domain_boundaries.md §2.3) sends ONLY
	 * through that account's own SMTP — so a feed that is disabled, that has no
	 * SMTP host (generic IMAP), or that is not authorized to send is refused
	 * here with the fix named; there is no platform-egress fallback for it
	 * (OutboundTransport::forHostedAlias() refuses too, as the backstop).
	 *
	 * Nothing here connects anywhere: a transport is configured, not opened.
	 *
	 * @return array{ok: bool, error: ?string, account: ?InboundImapAccount, transport: ?OutboundTransport}
	 */
	public static function sendCapabilityFor(InboundEmailAlias $alias): array {
		$alias_address = strtolower($alias->get_full_address());
		$accounts = new MultiInboundImapAccount(array(
			'alias_id' => intval($alias->key),
			'deleted'  => false,
		));
		$accounts->load();
		$account = null;
		$any_feed = null;
		foreach ($accounts as $candidate) {
			$any_feed = $any_feed ?: $candidate;
			if ($candidate->get('iia_is_enabled')) {
				$account = $candidate;
				break;
			}
		}

		if ($account === null) {
			$domain = new InboundEmailDomain(intval($alias->get('iea_ied_inbound_email_domain_id')), TRUE);
			if ($domain->key && $domain->is_imap_source()) {
				$error = ($any_feed === null)
					? 'This mailbox has no connected account to send through. Connect one under '
						. 'Mailbox → Accounts.'
					: 'This mailbox sends through its connected account, which is currently disabled. '
						. 'Re-enable it under Mailbox → Accounts to send from this address.';
				return array('ok' => false, 'error' => $error, 'account' => null, 'transport' => null);
			}
		}

		$transport = resolveOutboundTransport($account ?: $alias_address);
		if ($transport->error) {
			return array('ok' => false, 'error' => $transport->error, 'account' => $account, 'transport' => $transport);
		}
		return array('ok' => true, 'error' => null, 'account' => $account, 'transport' => $transport);
	}

	// ── message building ───────────────────────────────────────────────────

	/**
	 * Add Re:/Fwd: only when the (possibly user-edited) subject lacks it. A new
	 * message is sent exactly as entered — no prefix, no fallback to a source
	 * subject (there is none), empty allowed.
	 */
	private function normalizeSubject(string $subject, string $mode, string $original): string {
		$subject = trim($subject);
		if ($mode === self::MODE_NEW) {
			return $subject;
		}
		if ($subject === '') {
			$subject = trim($original);
		}
		if ($mode === self::MODE_FORWARD) {
			return preg_match('/^\s*(fwd?|fw)\s*:/i', $subject) ? $subject : 'Fwd: ' . $subject;
		}
		return preg_match('/^\s*re\s*:/i', $subject) ? $subject : 'Re: ' . $subject;
	}

	/** The left bar of a quoted reply, on the server's quote and an edited one alike. */
	const QUOTE_STYLE = 'margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex';

	/** The browser's time zone for the quote's date (quote_tz), '' for the session's. */
	private $quoteTimeZone = '';

	/**
	 * Build the outgoing HTML body: the user's note + a quoted/forwarded
	 * original. $userHtml is already the finished (sanitized, cid-rewritten) user
	 * portion — from the rich composer's body_html or textToHtml() of a plaintext
	 * body. A new message ($source === null) carries only that portion — there is
	 * nothing to quote.
	 */
	private function buildBody(string $mode, string $userHtml, ?array $quote): string {
		if ($mode === self::MODE_NEW || $quote === null) {
			return '<div>' . $userHtml . '</div>';
		}
		$origHtml = trim($quote['html']);
		$origPlain = trim($quote['plain']);
		$quoted = $origHtml !== '' ? $origHtml : ($origPlain !== '' ? $this->textToHtml($origPlain) : '');

		$sender = htmlspecialchars($quote['sender']);
		$date = htmlspecialchars($this->displayDate($quote['received_time']));

		if ($mode === self::MODE_FORWARD) {
			$subject = htmlspecialchars($quote['subject']);
			$to = htmlspecialchars(($quote['to'] ?? '') !== '' ? $quote['to'] : $quote['recipient']);
			$cc = htmlspecialchars((string)($quote['cc'] ?? ''));
			return '<div>' . $userHtml . '</div><br>'
				. '<div class="gmail_quote">---------- Forwarded message ----------<br>'
				. 'From: ' . $sender . '<br>Date: ' . $date . '<br>'
				. 'Subject: ' . $subject . '<br>To: ' . $to . ($cc !== '' ? '<br>Cc: ' . $cc : '') . '<br><br>'
				. $quoted . '</div>';
		}

		return '<div>' . $userHtml . '</div><br>'
			. '<div class="gmail_quote">On ' . $date . ', ' . $sender . ' wrote:<br>'
			. '<blockquote style="' . self::QUOTE_STYLE . '">'
			. $quoted . '</blockquote></div>';
	}

	/**
	 * What a reply or forward quotes of its source. A server-readable source is
	 * read here; an end-to-end one is opened only in the owner's browser, which
	 * posts what it opened as `source_open` ({sender, subject, recipient,
	 * body_html, body_plain}) — the same values, which the server could not
	 * read itself. Its HTML is quoted as the sender wrote it, as a
	 * server-readable source's is.
	 */
	private function sourceQuote(InboundEmailMessage $source, $source_open): array {
		$received = (string)$source->get('iem_received_time');
		if (!InboundEmailMessage::isBrowserSealed($source)) {
			return array(
				'sender' => (string)$source->get('iem_sender'), 'subject' => (string)$source->get('iem_subject'),
				'recipient' => (string)$source->get('iem_recipient'), 'html' => (string)$source->get('iem_body_html'),
				'to' => (string)($source->get('iem_to') ?? ''), 'cc' => (string)($source->get('iem_cc') ?? ''),
				'plain' => (string)$source->get('iem_body_plain'), 'received_time' => $received, 'from_browser' => false,
			);
		}
		if (is_string($source_open)) {
			$source_open = json_decode($source_open, true);
		}
		if (!is_array($source_open)) {
			throw new MailboxSenderException('This message is end-to-end encrypted. Open it again, then reply or forward.');
		}
		$field = function (string $name) use ($source_open): string {
			$v = $source_open[$name] ?? '';
			return is_scalar($v) ? (string)$v : '';
		};
		return array(
			'sender' => $field('sender'), 'subject' => $field('subject'), 'recipient' => $field('recipient'),
			'to' => $field('to'), 'cc' => $field('cc'),
			'html' => $field('body_html'), 'plain' => $field('body_plain'), 'received_time' => $received,
			'from_browser' => true,
		);
	}

	/**
	 * Is this draft sealed in the browser? A browser-sealed draft is; so is one
	 * the first Fortress save created and nothing sealed yet. A draft whose
	 * custody does not match the mailbox it is sent from is refused: its parts
	 * are under a key the other side does not hold.
	 */
	private function isFortressDraft(InboundEmailMessage $draft, InboundEmailAlias $alias): bool {
		$browser = InboundEmailMessage::isBrowserSealed($draft);
		$fortress_alias = $alias->is_fortress();
		if ($browser && !$fortress_alias) {
			throw new MailboxSenderException('This draft is end-to-end encrypted. Send it from its own mailbox.');
		}
		if (!$fortress_alias) {
			return false;
		}
		// From a Fortress mailbox the browser posts everything the draft holds,
		// which it can only do for a draft it sealed (or one still empty).
		if (!$browser && !MailboxDrafts::isHollowDraft($draft)) {
			throw new MailboxSenderException('This draft was saved in a mailbox that is not end-to-end encrypted. '
				. 'Send it from that mailbox, or start a new message.');
		}
		return true;
	}

	/** Plain text as the HTML that shows it: escaped, its line breaks kept. */
	public static function textToHtml(string $text): string {
		return nl2br(htmlspecialchars($text));
	}

	/** The quote's date: "Tue, Dec 1, 2026 at 10:00 AM EST", as the compose showed it. */
	private function displayDate(string $utc): string {
		if ($utc === '') {
			return '';
		}
		// The zone the writer's browser showed the quote in (quote_tz), else the session's.
		$tz = $this->quoteTimeZone;
		if ($tz === '') {
			$tz = 'UTC';
			try {
				$tz = SessionControl::get_instance()->get_timezone() ?: 'UTC';
			} catch (Throwable $e) { /* fall back to UTC */ }
		}
		$out = LibraryFunctions::convert_time($utc, 'UTC', $tz, 'D, M j, Y \a\t g:i A T');
		return $out ?: $utc;
	}

	/**
	 * Set In-Reply-To and References from the replied-to message so the recipient's
	 * client threads the reply. References = the conversation root (when stored as a
	 * real Message-ID) followed by the replied-to Message-ID. Wire-only — nothing is
	 * persisted (§5).
	 */
	private function applyThreadingHeaders(EmailMessage $email, InboundEmailMessage $source): void {
		$parent = trim((string)$source->get('iem_message_id_header'));
		if ($parent === '') {
			return;
		}
		$email->header('In-Reply-To', $parent);

		$refs = array();
		$root = trim((string)$source->get('iem_thread_key'));
		if ($root !== '' && $root !== $parent && strncmp($root, 'm:', 2) !== 0) {
			$refs[] = $root;
		}
		$refs[] = $parent;
		$email->header('References', implode(' ', $refs));
	}

	private function generateMessageId(string $fromAddress): string {
		$domain = 'localhost';
		$at = strrpos($fromAddress, '@');
		if ($at !== false) {
			$domain = substr($fromAddress, $at + 1) ?: 'localhost';
		}
		return '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>';
	}

	// ── attachments ────────────────────────────────────────────────────────

	/**
	 * Re-attach the forwarded original's attachments. Returns the total bytes added.
	 * Dispatch is unified on the raw-storage driver flag:
	 *   - 'remote'                    → load the ima_ manifest and fetchPart() each
	 *                                   from the source mailbox (no MIME walk).
	 *   - 'inline'/'local'/'cloud'    → parse the stored raw (via getRawMessage())
	 *                                   with Horde_Mime and walk its parts.
	 * A reference-backed original no longer in the source mailbox fails the forward
	 * (§10) rather than sending empty.
	 */
	/**
	 * Re-attach the source message's original parts to a forward: ONE
	 * manifest-driven loop dispatching each row on WHERE its bytes live
	 * (specs/implemented/inbound_email_attachment_storage.md):
	 *   - ima_fil_file_id set   → read the private File (push mail, lean record);
	 *   - else 'remote'         → fetch the part from the IMAP source on demand;
	 *   - else (legacy raw row) → extract the part from the stored raw.
	 * An inline (cid:) part is re-embedded with its original Content-ID via
	 * attachInlineData() so the forwarded HTML body's cid: references still resolve
	 * in the recipient's client; every other part attaches normally. The whole
	 * message is rebuilt fresh (forwarding re-signs DKIM/SRS), so byte-exact replay
	 * was never on the wire. Returns the total bytes re-attached.
	 */
	private function attachOriginal(EmailMessage $email, InboundEmailMessage $source, bool $inline_as_files = false): int {
		$manifest = new MultiInboundMessageAttachment(array(
			'message_id' => intval($source->key),
		));
		$manifest->load();
		if (!count($manifest)) {
			return 0; // nothing to carry
		}

		$ingestor = null; // opened lazily for the first 'remote' row, reused, closed below
		$total = 0;
		try {
			foreach ($manifest as $att) {
				$bytes = $this->readOriginalPartBytes($att, $source, $ingestor);
				if ($bytes === null) {
					throw new MailboxSenderException('An original attachment is no longer available, so this message cannot be forwarded.');
				}

				$total += strlen($bytes);
				if ($total > self::MAX_TOTAL_BYTES) {
					throw new MailboxSenderException('The forwarded attachments exceed the size limit.');
				}

				$filename = $att->get('ima_filename') ?: 'attachment';
				$type = (string)$att->get('ima_content_type') ?: 'application/octet-stream';
				$cid  = trim((string)$att->get('ima_content_id'));

				if ($this->isInlineRow($att) && $cid !== '' && !$inline_as_files) {
					$email->attachInlineData($bytes, $cid, $filename, $type);
				} else {
					$email->attachData($bytes, $filename, $type);
				}
			}
		} finally {
			if ($ingestor !== null) {
				$ingestor->close();
			}
		}

		return $total;
	}

	/**
	 * Fetch one original part's bytes by where they live (see attachOriginal).
	 * Returns null when the bytes are gone (deleted File, IMAP miss, missing raw
	 * section), which attachOriginal turns into a user-facing forward failure.
	 * $ingestor is opened on the first 'remote' row and reused for the rest.
	 */
	private function readOriginalPartBytes(InboundMessageAttachment $att, InboundEmailMessage $source, &$ingestor): ?string {
		$fil_id = intval($att->get('ima_fil_file_id'));
		if ($fil_id > 0) {
			require_once(PathHelper::getIncludePath('data/files_class.php'));
			$file = new File($fil_id, TRUE);
			if (!$file->key || $file->get('fil_delete_time')) {
				return null;
			}
			$bytes = $file->read_bytes('original');
			if ($bytes === null) {
				return null;
			}
			// read_bytes() returns raw on-disk bytes, bypassing File's decrypt hook
			// (which only fires through serve_from_path()/HTTP serving) — a sealed
			// attachment (ima_is_sealed) must be opened explicitly here. Composing
			// is always in-window (specs/implemented/inbound_email_encryption_at_rest.md
			// § 4.6), so the owner's window should be open; a VaultLockedException
			// (window closed mid-compose) surfaces as the same "no longer available"
			// forward failure the caller already handles for a missing part.
			try {
				return InboundEmailMessage::openSealedAttachment($source, $att, $bytes, $file);
			} catch (VaultLockedException $e) {
				return null;
			}
		}

		$driver = (string)$source->get('iem_raw_storage_driver') ?: 'inline';
		if ($driver === 'remote') {
			if ($ingestor === null) {
				$ingestor = $this->openImapIngestor($source);
			}
			$res = $ingestor->fetchPart(
				(string)$att->get('ima_mime_part'),
				intval($source->get('iem_imap_uid')),
				$source->get('iem_imap_uidvalidity') !== null ? intval($source->get('iem_imap_uidvalidity')) : null,
				(string)$source->get('iem_imap_folder'),
				$source->get('iem_message_id_header')
			);
			return empty($res['ok']) ? null : (string)$res['content'];
		}

		// Legacy raw row (inline/local/cloud stored raw): extract the one part.
		// A sealed stored raw with the window closed mid-compose surfaces as the
		// same "no longer available" failure the file-backed branch returns.
		try {
			$part = $source->getRawMimePart((string)$att->get('ima_mime_part'));
		} catch (VaultLockedException $e) {
			return null;
		}
		return $part === null ? null : (string)$part['content'];
	}

	/** Open (and validate) the IMAP ingestor for a 'remote' source message. */
	private function openImapIngestor(InboundEmailMessage $source): ImapIngestor {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ImapIngestor.php'));
		$account = new InboundImapAccount(intval($source->get('iem_iia_inbound_imap_account_id')), TRUE);
		if (!$account->key) {
			throw new MailboxSenderException('The source mailbox for this message no longer exists, so it cannot be forwarded.');
		}
		return new ImapIngestor($account);
	}

	/** Robust truthiness for the ima_is_inline bool across PDO representations. */
	private function isInlineRow(InboundMessageAttachment $att): bool {
		$v = $att->get('ima_is_inline');
		return ($v === true || $v === 't' || $v === 'true' || $v === '1' || $v === 1);
	}

	/**
	 * The draft a send names, or a refusal saying what became of it. One that
	 * went out while its Sent copy could not be stored is still a draft row; its
	 * attempt says it was sent.
	 *
	 * @throws MailboxDraftRefusal
	 */
	private function draftToSend(int $draft_id): InboundEmailMessage {
		$draft = $this->loadDraftInScope($draft_id);
		if ($draft !== null) {
			$went = new MultiMailboxSendAttempt(array('message_id' => $draft_id,
				'mst_outcome' => MailboxSendAttempt::OUTCOME_SENT));
			if ($went->count_all() > 0) {
				throw new MailboxDraftRefusal(MailboxDraftRefusal::SENT);
			}
			return $draft;
		}
		throw new MailboxDraftRefusal($this->whatBecameOf($draft_id));
	}

	/**
	 * What became of a draft this person does not have (any more):
	 * MailboxDraftRefusal::SENT or ::GONE. A sent draft is known by its row,
	 * which became the Sent row, or, for a Fortress one, by the line its send
	 * left in the request log.
	 */
	public function whatBecameOf(int $draft_id): string {
		$row = new InboundEmailMessage($draft_id, TRUE);
		$sent = $row->key && $row->get('iem_direction') === 'outbound'
			&& $this->viewer->canAccess(intval($row->get('iem_iea_inbound_email_alias_id')));
		if (!$row->key) {
			$sent = (new MultiRequestLog(array('feature' => self::DRAFT_SENT_FEATURE,
				'user_id' => $this->viewer->getUserId(), 'rql_key' => (string)$draft_id)))->count_all() > 0;
		}
		return $sent ? MailboxDraftRefusal::SENT : MailboxDraftRefusal::GONE;
	}

	/**
	 * Load a draft row iff it is a draft, not deleted, and in the viewer's scope
	 * (§ Phase 2 draft-morph). Returns null otherwise.
	 */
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
		// A draft belongs to its author alone (fix pack Fix 1) — a co-grantee or an
		// all-access superadmin can never send-morph someone else's draft. A
		// null/legacy author fails closed.
		if (intval($row->get('iem_draft_author_user_id')) !== $this->viewer->getUserId()) {
			return null;
		}
		return $row;
	}

	/**
	 * Preflight a draft-morph send (Fix 2): unwrap the draft's sealed per-message
	 * DEK once, up front — BEFORE any attach or SMTP work — so a sealed draft with a
	 * closed window fails loudly (MailboxLockedException) with nothing on the wire,
	 * and the raw DEK can be threaded through the attach + morph paths so the sealed
	 * wrapping is never re-minted. Returns null when there is nothing sealed on the
	 * draft (a Standard-tier draft), else the raw DEK bytes.
	 */
	private function assertDraftSendable(InboundEmailMessage $draft): ?string {
		$sealed_key = (string)$draft->get('iem_sealed_key');
		if ($sealed_key === '') {
			return null; // nothing sealed anywhere on this draft
		}
		$owner_id = intval($draft->get('iem_sealed_owner_user_id'));
		if ($owner_id <= 0) {
			$owner_id = (int)(InboundEmailMessage::singleOwnerUserId(intval($draft->get('iem_iea_inbound_email_alias_id'))) ?? 0);
		}
		$dek = ($owner_id > 0) ? InboundEmailMessage::unwrapDekInWindow($owner_id, $sealed_key) : null;
		if ($dek === null) {
			throw new MailboxLockedException('Your vault is locked — unlock it to send this draft.');
		}
		return $dek;
	}

	/**
	 * Open one stored draft attachment's bytes for send, whichever sealed shape
	 * they are in — the ONE place the stored-attachment loops resolve sealed
	 * state, so "container bytes leave as a real attachment" has a single gate.
	 *
	 * A self-sealed File (specs/mailbox_attachment_byte_custody.md) holds its
	 * bytes under its OWN key, which the draft's DEK cannot open — a draft's
	 * attachments are always minted by its own upload path, so that shape is
	 * unreachable today, but it goes through the shared opener anyway. A row
	 * sealed under the draft's message DEK (ima_is_sealed) opens with the
	 * preflight DEK directly (no TOCTOU window); a null DEK there throws
	 * (defensive — unreachable after assertDraftSendable). Plaintext passes
	 * through. $crypto is the caller's lazily-built VaultCrypto, shared across
	 * its loop.
	 */
	private function openStoredAttachmentBytes(InboundEmailMessage $draft, InboundMessageAttachment $att,
			File $file, string $bytes, ?string $dek, &$crypto): string {
		if ($file->get('fil_content_sealed')) {
			try {
				return InboundEmailMessage::openSealedAttachment($draft, $att, $bytes, $file);
			} catch (VaultLockedException $e) {
				throw new MailboxLockedException('Your vault is locked — unlock it to send this draft.');
			}
		}
		if ($this->isSealedRow($att)) {
			if ($dek === null) {
				throw new MailboxLockedException('Your vault is locked — unlock it to send this draft.');
			}
			if ($crypto === null) {
				require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
				$crypto = new VaultCrypto();
			}
			return $crypto->openField($bytes, $dek,
				InboundEmailMessage::attachmentAd(intval($draft->key), (string)$att->get('ima_mime_part')));
		}
		return $bytes;
	}

	/**
	 * Re-attach a draft's already-persisted (file-backed) attachments to the outgoing
	 * message — they were uploaded on an earlier autosave, so they are not in this
	 * send's $files. Sealed shapes resolve through openStoredAttachmentBytes().
	 * A missing/gone File is skipped (best-effort). Returns bytes added.
	 */
	private function attachStoredAttachments(EmailMessage $email, InboundEmailMessage $draft, ?string $dek = null): int {
		$manifest = new MultiInboundMessageAttachment(array(
			'message_id' => intval($draft->key), 'is_inline' => false,
		));
		$manifest->load();
		$crypto = null;
		$total = 0;
		foreach ($manifest as $att) {
			$fil_id = intval($att->get('ima_fil_file_id'));
			$file = $fil_id > 0 ? new File($fil_id, TRUE) : null;
			$bytes = ($file !== null && $file->key && !$file->get('fil_delete_time'))
				? $file->read_bytes('original') : null;
			if ($bytes === null) {
				throw new MailboxSenderException($this->unreadableStored($att));
			}
			$bytes = $this->openStoredAttachmentBytes($draft, $att, $file, $bytes, $dek, $crypto);
			$total += strlen($bytes);
			if ($total > self::MAX_TOTAL_BYTES) {
				throw new MailboxSenderException('The draft attachments exceed the size limit.');
			}
			$email->attachData($bytes, $att->get('ima_filename') ?: 'attachment',
				(string)$att->get('ima_content_type') ?: 'application/octet-stream');
		}
		return $total;
	}

	/** What the writer is told when a part saved on the draft cannot be read. */
	private function unreadableStored(InboundMessageAttachment $att): string {
		$name = trim((string)$att->get('ima_filename'));
		return ($name !== '' ? $name : 'An attachment') . ' is saved on this draft but could not be read, so nothing was sent. '
			. 'Remove it from the draft and attach it again.';
	}

	/**
	 * Re-embed a draft's stored inline (pasted) images on send (Fix 7). Each inline
	 * row whose cid:{content_id} still appears in the user's HTML is embedded with
	 * that same Content-ID (the outgoing HTML already carries cid:{content_id}, so no
	 * rewrite is needed); unreferenced rows are skipped (pruned in the normal flow).
	 * Sealing + cap handling mirror attachStoredAttachments. Returns bytes added.
	 */
	private function attachStoredInline(EmailMessage $email, InboundEmailMessage $draft, string $userHtml, ?string $dek = null, int $runningTotal = 0): int {
		$manifest = new MultiInboundMessageAttachment(array(
			'message_id' => intval($draft->key), 'is_inline' => true,
		));
		$manifest->load();
		$crypto = null;
		$added = 0;
		foreach ($manifest as $att) {
			$cid = trim((string)$att->get('ima_content_id'));
			if ($cid === '' || strpos($userHtml, 'cid:' . $cid) === false) {
				continue; // not referenced by the body being sent
			}
			$fil_id = intval($att->get('ima_fil_file_id'));
			$file = $fil_id > 0 ? new File($fil_id, TRUE) : null;
			$bytes = ($file !== null && $file->key && !$file->get('fil_delete_time'))
				? $file->read_bytes('original') : null;
			if ($bytes === null) {
				throw new MailboxSenderException($this->unreadableStored($att));
			}
			$bytes = $this->openStoredAttachmentBytes($draft, $att, $file, $bytes, $dek, $crypto);
			$added += strlen($bytes);
			if ($runningTotal + $added > self::MAX_TOTAL_BYTES) {
				throw new MailboxSenderException('The draft attachments exceed the size limit.');
			}
			$email->attachInlineData($bytes, $cid, $att->get('ima_filename') ?: 'image',
				(string)$att->get('ima_content_type') ?: 'application/octet-stream');
		}
		return $added;
	}

	/** Robust truthiness for the ima_is_sealed bool across PDO representations. */
	private function isSealedRow(InboundMessageAttachment $att): bool {
		$v = $att->get('ima_is_sealed');
		return ($v === true || $v === 't' || $v === 'true' || $v === '1' || $v === 1);
	}

	/**
	 * Attach validated uploads. $runningTotal carries any forwarded-original bytes.
	 * An upload named in $inline_manifest (local-id => filename) is an inline image:
	 * it is embedded with a freshly-minted Content-ID and the placeholder
	 * `cid:{local-id}` in the user's HTML is mapped to `cid:{real-cid}` (returned in
	 * 'cid_replace'). Every other upload is a normal attachment. Caps (count,
	 * per-file, running total) apply to inline and regular uploads alike.
	 *
	 * @return array{regular: array<int,array{bytes:string,name:string}>,
	 *               inline: array<int,array{bytes:string,name:string,type:string,cid:string}>,
	 *               cid_replace: array<string,string>}
	 */
	private function attachUploads(EmailMessage $email, array $files, int $runningTotal, array $inline_manifest = array(),
			int $extra_files = 0): array {
		$count = 0;
		$regular = array();
		$inline = array();
		$cid_replace = array();
		$pending_inline = $inline_manifest; // consumed as matching uploads arrive

		foreach ($files as $f) {
			if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
				continue;
			}
			if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
				throw new MailboxSenderException('An attachment failed to upload.');
			}
			$tmp = (string)($f['tmp_name'] ?? '');
			if ($tmp === '' || !is_uploaded_file($tmp)) {
				throw new MailboxSenderException('An attachment could not be read.');
			}
			$size = intval($f['size'] ?? 0);
			if ($size > self::MAX_UPLOAD_BYTES) {
				throw new MailboxSenderException('An attachment exceeds the ' . (self::MAX_UPLOAD_BYTES / 1048576) . ' MB per-file limit.');
			}
			if (++$count > self::MAX_UPLOAD_FILES + $extra_files) {
				throw new MailboxSenderException('Too many attachments (max ' . self::MAX_UPLOAD_FILES . ').');
			}
			$runningTotal += $size;
			if ($runningTotal > self::MAX_TOTAL_BYTES) {
				throw new MailboxSenderException('The attachments exceed the total size limit.');
			}
			$bytes = file_get_contents($tmp);
			if ($bytes === false) {
				throw new MailboxSenderException('An attachment could not be read.');
			}
			$name = $this->safeFilename((string)($f['name'] ?? 'attachment'));
			$type = (string)($f['type'] ?? 'application/octet-stream');

			$localId = self::matchInlineLocalId($pending_inline, (string)($f['name'] ?? ''), $name);
			if ($localId !== null) {
				$cid = 'mbxinl-' . bin2hex(random_bytes(8));
				$email->attachInlineData($bytes, $cid, $name, $type);
				$inline[] = array('bytes' => $bytes, 'name' => $name, 'type' => $type, 'cid' => $cid);
				$cid_replace['cid:' . $localId] = 'cid:' . $cid;
			} else {
				$email->attachData($bytes, $name, $type);
				$regular[] = array('bytes' => $bytes, 'name' => $name);
			}
		}
		return array('regular' => $regular, 'inline' => $inline, 'cid_replace' => $cid_replace);
	}

	/**
	 * Parse the inline manifest param (a JSON object, or an already-decoded array)
	 * of local-id => filename. Empty/invalid → no inline images.
	 *
	 * @return array<string,string>
	 */
	public static function parseInlineManifest($raw): array {
		if (is_array($raw)) {
			$decoded = $raw;
		} else {
			$raw = trim((string)$raw);
			if ($raw === '') {
				return array();
			}
			$decoded = json_decode($raw, true);
		}
		if (!is_array($decoded)) {
			return array();
		}
		$out = array();
		foreach ($decoded as $localId => $filename) {
			$lid = trim((string)$localId);
			$fn = trim((string)$filename);
			if ($lid !== '' && $fn !== '') {
				$out[$lid] = $fn;
			}
		}
		return $out;
	}

	/**
	 * Find (and consume) the manifest local-id for an uploaded file, matched by
	 * filename against either the raw or sanitized name. Returns null when the
	 * upload is not an inline image.
	 */
	public static function matchInlineLocalId(array &$pending, string $rawName, string $safeName): ?string {
		foreach ($pending as $localId => $filename) {
			if ($filename === $rawName || $filename === $safeName) {
				unset($pending[$localId]);
				return (string)$localId;
			}
		}
		return null;
	}

	private function safeFilename(string $name): string {
		$name = str_replace(array("\r", "\n", '"', '\\', '/'), '', $name);
		$name = trim($name);
		return $name !== '' ? mb_substr($name, 0, 255) : 'attachment';
	}

	/**
	 * Persist each accepted upload as a private File plus an ima_ manifest row on
	 * the just-created outbound message — the same manifest/serving plumbing that
	 * already renders and downloads inbound attachments, so the sent copy shows
	 * what went out with no new rendering code. Ownership is the sending session
	 * user (we know exactly who uploaded, unlike inbound mail's grant-based guess);
	 * serving still authorizes via mailbox grants, not File ownership.
	 *
	 * Never throws: the message is already on the wire, so a storage failure here
	 * only degrades the sent copy to showing no attachments (logged for follow-up).
	 *
	 * @param array<int, array{bytes:string, name:string}> $accepted
	 */
	private function persistOutboundUploads(int $message_id, array $accepted, ?string $dek = null,
			bool $for_browser = false): array {
		$sealing = ($dek !== null);
		$for_browser = $sealing && $for_browser;
		$manifest = array();
		$index = 0;
		foreach ($accepted as $a) {
			$index++;
			try {
				$mime = File::detect_mime_bytes($a['bytes']) ?: 'application/octet-stream';
				$bytes = $a['bytes'];
				$original_size = strlen($bytes);
				// A stable-enough part id for an upload (no real MIME part, since
				// this bypasses MIME parsing entirely) — unique per message, which
				// is all attachmentAd()'s row-binding needs.
				$part_id = 'upload:' . $index;
				$att = $this->persistSealedPart($message_id, $bytes, $a['name'], $mime, $part_id, null, false,
					$dek, $for_browser);
				$manifest[] = InboundEmailMessage::manifestEntry(intval($att->key), $a['name'], $mime, null,
					$part_id, false, $original_size);
			} catch (Throwable $e) {
				error_log('MailboxSender: failed to persist outbound upload on message '
					. $message_id . ': ' . $e->getMessage());
			}
		}
		return $manifest;
	}

	/**
	 * The rest of a stored Sent copy once its row exists: the uploaded
	 * attachments and inline images under the row's DEK, and on a Fortress row
	 * the search text, preview and attachment names sealed beside the content
	 * (specs/client_custody_mail.md § R6). The message has already left, so a
	 * failure here degrades this copy, never the send.
	 *
	 * @param array $stored  storeOutboundRow()'s answer
	 * @param array $uploads attachUploads()' answer (regular, inline)
	 * @return int how many uploaded parts this copy does not hold
	 */
	private function storeCopyParts(array $stored, array $uploads, string $from_address, string $subject,
			EmailMessage $email): int {
		$expected = count($uploads['regular'] ?? array()) + count($uploads['inline'] ?? array());
		$manifest = array();
		if (!empty($uploads['regular'])) {
			$manifest = array_merge($manifest,
				$this->persistOutboundUploads($stored['id'], $uploads['regular'], $stored['dek'], $stored['for_browser']));
		}
		if (!empty($uploads['inline'])) {
			$manifest = array_merge($manifest,
				$this->persistInlineUploads($stored['id'], $uploads['inline'], $stored['dek'], $stored['for_browser']));
		}
		$unkept = max(0, $expected - count($manifest));
		if (!$stored['for_browser']) {
			return $unkept;
		}
		try {
			InboundEmailMessage::sealFortressDerived(intval($stored['id']), $stored['vault'], $stored['dek'], array(
				'sender' => $from_address, 'subject' => $subject,
				'body_plain' => (string)$email->getTextBody(), 'body_html' => (string)$email->getHtmlBody(),
			), $manifest);
		} catch (Throwable $e) {
			error_log('MailboxSender: could not seal the search text of Sent message ' . $stored['id'] . ': '
				. $e->getMessage());
		}
		return $unkept;
	}
	/**
	 * One stored part of a composed row: its bytes sealed under the row DEK
	 * (the browser's format on a Fortress row), a private File and its ima_ row.
	 * On a Fortress row nothing about the file is written in the clear — the
	 * File is named by message and part, typed octet-stream, and the ima_ name,
	 * type and Content-ID are blank; the caller's manifest carries them.
	 */
	private function persistSealedPart(int $message_id, string $bytes, string $name, string $mime, string $part_id,
			?string $content_id, bool $inline, ?string $dek, bool $for_browser): InboundMessageAttachment {
		$original_size = strlen($bytes);
		$sealing = ($dek !== null);
		if ($sealing) {
			$bytes = InboundEmailMessage::sealAttachmentBytes($bytes, $dek, $message_id, $part_id, $for_browser);
		}
		$row = array(
			'ima_content_type' => $for_browser ? '' : $mime,
			'ima_size_bytes'   => $original_size,
			'ima_mime_part'    => $part_id,
			'ima_content_id'   => $for_browser ? '' : $content_id,
			'ima_is_inline'    => $inline,
		);
		if ($for_browser) {
			$row['ima_filename'] = ''; // the name lives in the sealed manifest only
		}
		return self::storeUploadedPart($message_id, $part_id, $bytes, $name,
			$for_browser ? InboundEmailMessage::FORTRESS_FILE_TYPE : $mime,
			$this->viewer->getUserId(), $sealing, $row);
	}

	/**
	 * Store one part a writer uploaded with a message or a draft: its bytes as
	 * a private File, and the manifest row that names it. The one writer of
	 * both, for a Sent copy and for a draft.
	 *
	 * $name must be the name that came with this request's upload and nothing
	 * else: it is declared to the write guard as the writer's own.
	 *
	 * A request that opened sealed mail (a reply quoting it) has the write
	 * guard on, which refuses a plain string over its threshold. So:
	 *  - the File is stored under the message and part it belongs to whenever
	 *    the part is sealed or the guard is on. Its bytes say nothing of the
	 *    name, and every reader takes the name from the manifest row;
	 *  - the row keeps the whole name by declaring it to the guard, which
	 *    counts while one owner's mail is open. With several owners' open no
	 *    declaration counts, and the row keeps the name cut to the guard's
	 *    threshold with its extension.
	 * A part is stored whole or not at all: a row that cannot be written
	 * takes its File with it.
	 *
	 * @param string $bytes     the bytes as stored (ciphertext when $sealed)
	 * @param string $file_type the File's type
	 * @param array  $row       the row's other columns; 'ima_filename' given
	 *                          here is kept as given (a browser-sealed row's '')
	 */
	public static function storeUploadedPart(int $message_id, string $part_id, string $bytes, string $name,
			string $file_type, int $file_owner_id, bool $sealed, array $row): InboundMessageAttachment {
		$hot = SealedEgressGuard::isHot();
		$file = File::createFromBytes($bytes,
			($sealed || $hot) ? InboundEmailMessage::fortressAttachmentName($message_id, $part_id) : $name,
			$file_type, $file_owner_id, array(
				'fil_private' => true,
				'fil_source'  => AttachmentByteCustody::FILE_SOURCE,
			));
		try {
			if ($sealed) {
				// Magic-byte detection on save() saw ciphertext — restore the type.
				$file->set('fil_type', substr($file_type, 0, 128));
				$file->save();
			}
			if (!array_key_exists('ima_filename', $row)) {
				$row['ima_filename'] = $name;
				if ($hot) {
					// The declaration is keyed by the owner whose mail is open, since
					// that is whose scope the guard weighs the write against. It says
					// where the name came from, not who approved it, so the writer's
					// own id (a delegate's, on a shared mailbox) would never match.
					$open_owner = SealedEgressGuard::ownerUserId();
					if ($open_owner !== null) {
						SealedEgressGuard::consentToValues(array($name), $open_owner, 'mail_upload:' . $message_id);
					} else {
						$row['ima_filename'] = self::nameWithinGuard($name);
					}
				}
			}
			return InboundMessageAttachment::CreateEntry(array_merge($row, array(
				'ima_iem_inbound_email_message_id' => $message_id,
				'ima_inline_by_body' => true, // decided by the body it was written with
				'ima_fil_file_id'    => (int)$file->key,
				'ima_is_sealed'      => $sealed,
			)));
		} catch (Throwable $e) {
			try {
				SystemBase::rule_checked_write(function () use ($file) { $file->permanent_delete(); });
			} catch (Throwable $cleanup) {
				error_log('MailboxSender: File ' . $file->key . ' of a part that could not be stored was not removed: '
					. $cleanup->getMessage());
			}
			throw $e;
		}
	}

	/** $name cut to the write guard's threshold, its extension kept. */
	public static function nameWithinGuard(string $name): string {
		$limit = SealedEgressGuard::THRESHOLD;
		if (strlen($name) <= $limit) {
			return $name;
		}
		$ext = pathinfo($name, PATHINFO_EXTENSION);
		$ext = ($ext !== '' && strlen($ext) <= 12) ? '.' . $ext : '';
		return mb_strcut($name, 0, $limit - strlen($ext), 'UTF-8') . $ext;
	}

	/**
	 * Persist each embedded inline image as a private File + an ima_ manifest row
	 * flagged inline (ima_is_inline=true) carrying its Content-ID (ima_content_id),
	 * so the stored HTML body's cid: reference resolves through the SAME
	 * resolveInlineImages() rewrite that renders received inline images. Ownership
	 * and sealing mirror persistOutboundUploads(); never throws (the message is
	 * already sent, so a storage failure only degrades the Sent copy's inline art).
	 *
	 * @param array<int, array{bytes:string, name:string, type:string, cid:string}> $inline
	 */
	private function persistInlineUploads(int $message_id, array $inline, ?string $dek = null,
			bool $for_browser = false): array {
		$for_browser = ($dek !== null) && $for_browser;
		$manifest = array();
		$index = 0;
		foreach ($inline as $a) {
			$index++;
			try {
				$mime = File::detect_mime_bytes($a['bytes']) ?: ($a['type'] ?: 'application/octet-stream');
				$part_id = 'inline:' . $index;
				$att = $this->persistSealedPart($message_id, $a['bytes'], $a['name'], $mime, $part_id, $a['cid'], true,
					$dek, $for_browser);
				$manifest[] = InboundEmailMessage::manifestEntry(intval($att->key), $a['name'], $mime, $a['cid'],
					$part_id, true, strlen($a['bytes']));
			} catch (Throwable $e) {
				error_log('MailboxSender: failed to persist inline image on message '
					. $message_id . ': ' . $e->getMessage());
			}
		}
		return $manifest;
	}

	/**
	 * Normalize the multipart `attachments` upload(s) into a flat list of
	 * ['name','type','tmp_name','size','error'], tolerating both a single file and
	 * the array (`attachments[]`) shape. Shared by both send surfaces (the ajax
	 * endpoint and the API action) so they cannot drift.
	 */
	public static function collectUploads(): array {
		$files = array();
		if (!isset($_FILES['attachments'])) {
			return $files;
		}
		$f = $_FILES['attachments'];
		if (is_array($f['name'])) {
			$n = count($f['name']);
			for ($i = 0; $i < $n; $i++) {
				$files[] = array(
					'name'     => $f['name'][$i] ?? '',
					'type'     => $f['type'][$i] ?? '',
					'tmp_name' => $f['tmp_name'][$i] ?? '',
					'size'     => $f['size'][$i] ?? 0,
					'error'    => $f['error'][$i] ?? UPLOAD_ERR_NO_FILE,
				);
			}
			return $files;
		}
		// Single-file (non-array) shape, e.g. a client that posts one `attachments`
		// field rather than `attachments[]`.
		if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE || ($f['tmp_name'] ?? '') !== '') {
			$files[] = array(
				'name'     => $f['name'] ?? '',
				'type'     => $f['type'] ?? '',
				'tmp_name' => $f['tmp_name'] ?? '',
				'size'     => $f['size'] ?? 0,
				'error'    => $f['error'] ?? UPLOAD_ERR_NO_FILE,
			);
		}
		return $files;
	}

	// ── Sent / compose interop (§9) ──────────────────────────────────────────

	/**
	 * APPEND the just-sent message into the source mailbox's Sent folder (§9), for
	 * a connected feed whose SMTP does not auto-file. Best-effort: a failure is
	 * logged but never fails the user's send (the local row still shows it, and the
	 * copy will simply be absent from the source Sent folder).
	 */
	private function appendSentCopy(InboundImapAccount $account, EmailMessage $email): bool {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ImapIngestor.php'));
		try {
			$raw = $this->buildRawMime($email);
			if ($raw === '') {
				return false;
			}
			$ingestor = new ImapIngestor($account);
			try {
				$ingestor->appendToSent($raw);
			} finally {
				$ingestor->close();
			}
			return true;
		} catch (Throwable $e) {
			error_log('MailboxSender: APPEND-to-Sent failed: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Write the compose's attempt row (specs/mailbox_message_timeline.md A2) from
	 * what EmailSender reported. The transport named is the one that carried the
	 * message: Joinery Direct when it delivered every recipient, the connected
	 * account's SMTP when sending as one, else the platform provider the report
	 * names. Never throws.
	 */
	private function recordAttempt(array $report, string $outcome, ?string $error, ?int $row_id, ?string $sent_copy,
			InboundEmailAlias $alias, $account, OutboundTransport $transport, ?InboundEmailMessage $source,
			?InboundEmailMessage $draft, string $message_id, string $from_address, array $to, array $cc, array $bcc): void {
		try {
			$recipients = array();
			foreach (array('to' => $to, 'cc' => $cc, 'bcc' => $bcc) as $kind => $list) {
				foreach ($list as $r) {
					$recipients[] = array('email' => $r['email'], 'name' => $r['name'], 'kind' => $kind);
				}
			}
			$direct = $report['direct_delivered'] ?? array();
			$all_direct = !empty($direct) && count($direct) >= count($recipients);

			if ($all_direct) {
				$key = 'joinery_direct';
				$label = 'Joinery Direct';
			} elseif ($account !== null && $transport->transport !== null) {
				$key = 'connected_account';
				$label = $account->providerLabel() . ' (your connected account)';
			} else {
				$key = $report['transport'] ?? null;
				$labels = EmailSender::getAvailableServices();
				$label = ($key !== null && isset($labels[$key])) ? $labels[$key] : ($key ?: 'no transport');
			}

			MailboxSendAttempt::record(array(
				'mst_kind'                     => MailboxSendAttempt::KIND_COMPOSE,
				'mst_iea_inbound_email_alias_id' => intval($alias->key),
				'mst_usr_user_id'              => $this->viewer->getUserId(),
				'mst_iem_inbound_email_message_id' => $row_id,
				'mst_source_iem_inbound_email_message_id' => $source !== null ? intval($source->key) : null,
				'mst_message_id_header'        => substr($message_id, 0, 255),
				'mst_from_address'             => substr($from_address, 0, 255),
				'mst_recipients'               => $recipients,
				'mst_transport'                => $key,
				'mst_transport_label'          => substr((string)$label, 0, 120),
				'mst_outcome'                  => $outcome,
				'mst_error'                    => $error,
				'mst_receipt'                  => $report['receipt'] ?? null,
				'mst_direct_delivered'         => $direct ?: null, // Direct's share; that it took some shows with the window closed too
				'mst_sent_copy_filed'          => $sent_copy,
			));
		} catch (\Throwable $e) {
			error_log('MailboxSender: could not record the send attempt: ' . $e->getMessage());
		}
	}

	/**
	 * Serialize an EmailMessage to raw RFC822 MIME for the APPEND, carrying the same
	 * Message-ID + threading headers so the Sent ingest dedups by Message-ID.
	 */
	private function buildRawMime(EmailMessage $email): string {
		// The same EmailMessage → PHPMailer mapping every SMTP send goes through
		// (SmtpMailer::applyMessage), so the APPENDed copy is the message as sent:
		// pinned Message-ID, threading headers, HTML + plain alternative, regular and
		// inline (cid:) attachments. preSend() assembles the MIME without connecting
		// to anything; getSentMIMEMessage() hands back the bytes.
		require_once(PathHelper::getComposerAutoloadPath());

		$mailer = new SmtpMailer();
		$mailer->applyMessage($email);
		if (!$mailer->preSend()) {
			error_log('MailboxSender: could not assemble the Sent copy: ' . $mailer->ErrorInfo);
			return '';
		}
		$raw = $mailer->getSentMIMEMessage();
		return is_string($raw) ? $raw : '';
	}

	// ── storage ────────────────────────────────────────────────────────────

	/**
	 * Persist the sent message as an outbound iem_ row in the same thread. When the
	 * source was a singleton (no stored thread key), backfill it so both rows group
	 * together (§6). A new message ($source === null) has no thread to join: its
	 * own Message-ID becomes the thread root — the same "singleton thread" rule
	 * inbound ingest uses — so a recipient's reply resolves back to this row.
	 *
	 * Encryption at rest (specs/implemented/inbound_email_encryption_at_rest.md §
	 * 4.6): composing is always in-window, so when the sending alias's owner
	 * holds a Sealed Vault, the row is inserted with empty content columns
	 * (mirroring InboundEmailRouter::storeMessage) and immediately sealed —
	 * including iem_recipient, which on an outbound row is real content (who
	 * you emailed), unlike an inbound row's routing-only alias address.
	 *
	 * The Message-ID and thread key are written last, onto the row once it is
	 * sealed. They are threading metadata, not content, but they are long plain
	 * strings (a Message-ID passes 64 characters on four messages in ten), and a
	 * reply or forward has opened the sealed original by now, so
	 * SealedEgressGuard refuses them on the INSERT and accepts them on a row
	 * already sealed to the same owner. The whole sequence is one transaction.
	 *
	 * @return array{id:int,dek:?string} the row id, and the per-message DEK
	 *         (raw bytes) when sealed — persistOutboundUploads() reuses it to
	 *         seal any re-uploaded attachments under the same key.
	 */
	private function storeOutboundRow(?InboundEmailMessage $source, InboundEmailAlias $alias,
			string $mode, string $from_address, array $to, array $cc, array $bcc, string $subject,
			EmailMessage $email, string $message_id, ?InboundEmailMessage $morph = null,
			?string $morph_dek = null): array {

		$thread_key = $source !== null
			? $this->resolveThreadKey($source, $message_id)
			: substr($message_id, 0, 255);

		// Never truncated: the full list is real content (iem_recipient is text;
		// a sealed row stores its AEAD blob, which outgrows any plaintext cap).
		$recipient_str = implode(', ', array_column(array_merge($to, $cc), 'email'));
		// The same two lists kept apart (iem_to / iem_cc), the shape every row
		// carries whichever way it arrived, so the reader shows To and Cc as sent.
		$to_str = MailAddressList::format($to);
		$cc_str = MailAddressList::format($cc);
		// Bcc rides its OWN sealed column, never merged into iem_recipient (§ Phase 1)
		// so reply-all on this Sent copy can never re-leak a bcc'd address.
		$bcc_str = implode(', ', array_column($bcc, 'email'));
		$body_plain = (string)$email->getTextBody();
		$body_html = (string)$email->getHtmlBody();
		$subject_trunc = mb_substr($subject, 0, 4000);

		$seal = self::sealTargetFor($alias);
		$vault = $seal['vault'];
		$sealing = $seal['sealing'];
		$for_browser = $sealing && InboundEmailMessage::isBrowserVault($vault);

		// The columns common to a fresh Sent row and a draft-morph. Content is empty
		// when sealing (sealAndPersistContent writes the ciphertext right after).
		$cols = array(
			'iem_sender'       => $sealing ? '' : substr($from_address, 0, 500),
			'iem_recipient'    => $sealing ? '' : $recipient_str,
			'iem_bcc'          => ($sealing || $bcc_str === '') ? null : $bcc_str,
			'iem_to'           => ($sealing || $to_str === '') ? null : $to_str,
			'iem_cc'           => ($sealing || $cc_str === '') ? null : $cc_str,
			'iem_subject'      => $sealing ? '' : $subject_trunc,
			'iem_body_plain'   => $sealing ? '' : $body_plain,
			'iem_body_html'    => $sealing ? '' : $body_html,
			'iem_raw_message'  => '',
			'iem_is_read'      => true,
			'iem_is_starred'   => false,
			'iem_dkim_result'  => 'unverified',
			'iem_spf_result'   => 'unverified',
			'iem_dmarc_result' => 'unverified',
			'iem_auth_source'  => 'none',
			'iem_received_time' => gmdate('Y-m-d H:i:s'),
		);

		// Written last, onto the row once it is sealed (see the method comment).
		$threading = array(
			'iem_message_id_header' => substr($message_id, 0, 255),
			'iem_thread_key'        => $thread_key,
		);

		// Draft-morph (§ Phase 2): reuse the draft row and its attachments in place —
		// direction flips to outbound, message-id/thread key are set, draft_state
		// cleared. Its existing attachments are sealed under the DRAFT's DEK, so re-seal
		// content under that SAME DEK (unwrapped in-window; sending is always in-window)
		// rather than minting a new one, which would strand those attachments. The morph
		// is a targeted UPDATE, never $morph->save() — a full-row save would try to
		// decrypt the loaded draft's sealed columns.
		$reuse_dek = null;
		$db = DbConnector::get_instance()->get_db_link();
		$dek = null;

		if ($morph !== null) {
			$message_id_row = intval($morph->key);
			if ($sealing && $morph->get('iem_content_sealed') && $morph->get('iem_sealed_key')) {
				// The sealed draft's DEK comes from the send() preflight (Fix 2) — never
				// re-unwrapped or re-minted here, so the sealed wrapping and the draft's
				// already-sealed attachments stay intact.
				$reuse_dek = $morph_dek;
				if ($reuse_dek === null) {
					throw new MailboxLockedException('Your vault is locked — unlock it to send this draft.');
				}
			}
			$cols['iem_direction'] = 'outbound';
			$cols['iem_draft_state'] = null;
			// The From identity the draft is finally sent under (Fix 5): a mid-draft
			// From change files the Sent copy into the right mailbox and threads replies
			// there. The row is no longer a draft, so clear its author (Fix 1).
			$cols['iem_iea_inbound_email_alias_id']  = intval($alias->key);
			$cols['iem_ied_inbound_email_domain_id'] = intval($alias->get('iea_ied_inbound_email_domain_id'));
			$cols['iem_draft_author_user_id']        = null;
			if (!$sealing && $morph->get('iem_content_sealed')) {
				// Sealed draft sent from a standard alias: the content columns above are
				// plaintext, so clear the sealed flag. iem_sealed_key/owner stay put so
				// the draft's already-sealed attachments remain decryptable (per-file).
				$cols['iem_content_sealed'] = false;
			}
			try {
				$db->beginTransaction();
				InboundEmailMessage::updateColumns($message_id_row, $cols);
				if ($sealing) {
					$dek = InboundEmailMessage::sealAndPersistContent($message_id_row, $vault,
						substr($from_address, 0, 500), $recipient_str, $subject_trunc, $body_plain, $body_html,
						true, $bcc_str, null, $reuse_dek, null, $to_str, $cc_str);
				}
				InboundEmailMessage::updateColumns($message_id_row, $threading);
				$db->commit();
			} catch (\Throwable $e) {
				if ($db->inTransaction()) { $db->rollBack(); }
				throw $e;
			}
			return array('id' => $message_id_row, 'dek' => $dek, 'vault' => $vault, 'for_browser' => $for_browser);
		}

		// A fresh Sent row. The empty-content insert, its seal UPDATE and its threading
		// metadata are one transaction — the hollow row must never survive a seal
		// failure (mirrors InboundEmailRouter::storeMessage; the mail is already on the wire).
		$row = new InboundEmailMessage(NULL);
		$row->set('iem_ied_inbound_email_domain_id', $source !== null
			? $source->get('iem_ied_inbound_email_domain_id')
			: $alias->get('iea_ied_inbound_email_domain_id'));
		$row->set('iem_iea_inbound_email_alias_id', $alias->key);
		$row->set('iem_direction', 'outbound');
		foreach ($cols as $col => $val) {
			$row->set($col, $val);
		}
		try {
			$db->beginTransaction();
			$row->save();
			if ($sealing) {
				$dek = InboundEmailMessage::sealAndPersistContent(intval($row->key), $vault,
					substr($from_address, 0, 500), $recipient_str, $subject_trunc, $body_plain, $body_html,
					true, $bcc_str, null, $reuse_dek, null, $to_str, $cc_str);
			}
			InboundEmailMessage::updateColumns(intval($row->key), $threading);
			$db->commit();
		} catch (\Throwable $e) {
			if ($db->inTransaction()) { $db->rollBack(); }
			throw $e;
		}

		return array('id' => intval($row->key), 'dek' => $dek, 'vault' => $vault, 'for_browser' => $for_browser);
	}

	/**
	 * Whose key a message composed in this mailbox seals to — the MAILBOX's
	 * posture, never merely "does its owner happen to hold a vault".
	 *
	 * Composing is an ingress path like any other, so it asks the one resolver
	 * every other path asks (InboundEmailRouter::resolveSealTarget). Deciding it
	 * locally is how a Standard mailbox came to store sealed Sent mail while its
	 * delivered mail stayed plaintext: unreadable outside the owner's unlock
	 * window, and outside search, on a mailbox nobody asked to encrypt.
	 *
	 * A sealing mailbox with no usable key throws rather than downgrading — the
	 * same refusal delivery makes, surfaced here as a send/save failure, because
	 * writing the composer's own words in the clear on a Private
	 * mailbox is the one outcome that must never happen quietly.
	 *
	 * @return array{sealing:bool,vault:?UserEncryptionVault,owner_id:?int}
	 * @throws MailboxSenderException when the mailbox seals but no key resolves
	 */
	public static function sealTargetFor(InboundEmailAlias $alias): array {
		$domain_id = intval($alias->get('iea_ied_inbound_email_domain_id'));
		$domain = $domain_id > 0 ? new InboundEmailDomain($domain_id, TRUE) : null;
		try {
			return (new InboundEmailRouter())->resolveSealTarget($alias, $domain);
		} catch (MailboxSealTargetMissing $e) {
			throw new MailboxSenderException($e->getMessage());
		}
	}

	/**
	 * The thread key the outbound row joins. Reuse the source's stored key; if the
	 * source was a singleton (no key), establish a real root (the source's
	 * Message-ID, else the new send's Message-ID) and backfill the source row so the
	 * two group as a conversation.
	 */
	private function resolveThreadKey(InboundEmailMessage $source, string $message_id): string {
		$tk = trim((string)$source->get('iem_thread_key'));
		if ($tk !== '') {
			return substr($tk, 0, 255);
		}
		$root = trim((string)$source->get('iem_message_id_header'));
		if ($root === '') {
			$root = $message_id;
		}
		$root = substr($root, 0, 255);

		// By primary key alone, $tk having just been read empty. The source is the
		// row this reply opened, sealed to the same owner, so SealedEgressGuard lets a
		// long key onto it — but only through a single-row UPDATE it can recognise;
		// any further WHERE condition reads as a write it cannot place, and is refused.
		InboundEmailMessage::updateColumns(intval($source->key), array('iem_thread_key' => $root));
		return $root;
	}

	// ── address parsing ──────────────────────────────────────────────────────

	/**
	 * Parse a typed To/Cc/Bcc field into validated recipients, display names
	 * kept: '"Ford, Tom" <tford@example.com>' is one entry whose name travels in
	 * the header. Accepts 'Name <email>' groups and bare addresses, separated by
	 * any mix of commas, semicolons, spaces and tabs — whatever a person types
	 * — and honours double quotes around a name, so the comma in an imported
	 * 'Last, First' never reads as a separator. Throws on any token that is not
	 * an address: a typed recipient is never dropped silently (which is why
	 * this is not MailAddressList::parse(), a header reader that skips what it
	 * cannot read).
	 *
	 * @return array<int, array{email:string,name:string}>
	 */
	private function parseAddressList($raw): array {
		$raw = trim((string)$raw);
		if ($raw === '') {
			return array();
		}
		$out = array();
		$add = function (string $email, string $name) use (&$out) {
			$email = trim($email);
			if ($email === '') {
				return;
			}
			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
				throw new MailboxSenderException('Not a valid email address: ' . $email, MailboxSenderException::REFUSED);
			}
			$key = strtolower($email);
			if (!isset($out[$key])) {
				$out[$key] = array('email' => $email, 'name' => $name);
			} elseif ($name !== '' && $out[$key]['name'] === '') {
				$out[$key]['name'] = $name;
			}
		};
		// 'Name <email>' groups come out first: a display name may contain the
		// very whitespace treated as a separator between bare addresses below,
		// and a quoted one the very comma.
		$rest = preg_replace_callback('/((?:"(?:[^"\\\\]|\\\\.)*"|[^,;<>"])*)<([^<>]*)>/', function ($m) use ($add) {
			$name = trim($m[1]);
			if (strlen($name) >= 2 && $name[0] === '"' && substr($name, -1) === '"') {
				$name = stripcslashes(substr($name, 1, -1));
			}
			$name = trim(str_replace(array('"', '<', '>', "\r", "\n", "\t"), ' ', $name));
			$add($m[2], preg_replace('/\s+/', ' ', $name));
			return ' ';
		}, $raw);
		// Whatever remains is bare addresses.
		foreach (preg_split('/[\s,;]+/', (string)$rest, -1, PREG_SPLIT_NO_EMPTY) as $token) {
			$add($token, '');
		}
		return array_values($out);
	}

	/**
	 * The people in an address header a mail program wrote (a repeated header is
	 * one list), split as it came and each name decoded after. As with a typed
	 * list, an entry that is not an address refuses the message.
	 *
	 * @param string|string[] $value
	 * @return array<int, array{email:string,name:string}>
	 */
	private function headerRecipients($value): array {
		$unread = array();
		$list = MailAddressList::parse(implode(', ', (array)$value), $unread);
		foreach (array_merge($unread, array_column($list, 'email')) as $email) {
			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
				throw new MailboxSenderException('Not a valid email address: ' . $email, MailboxSenderException::REFUSED);
			}
		}
		return $list;
	}

	/**
	 * A send the transport threw on ($thrown, its words) or refused: records the
	 * attempt and returns the exception to throw. Where Joinery Direct had
	 * already taken some of the recipients, the attempt is partial.
	 */
	private static function failedSend(EmailSender $sender, EmailMessage $email, callable $attempt, ?int $row_id,
			?string $thrown = null): MailboxSenderException {
		$report = $sender->lastSendReport();
		if ($thrown !== null) {
			$report['error'] = $thrown;
		}
		$attempt(empty($report['direct_delivered']) ? MailboxSendAttempt::OUTCOME_FAILED : MailboxSendAttempt::OUTCOME_PARTIAL,
			$report['error'] ?: 'The transport refused the message.', $row_id);
		// The sender takes whom Direct delivered to off the message, so who is left on it is still owed.
		$owed = array_merge($email->getRecipients(), $email->getCc(), $email->getBcc());
		return new MailboxSenderException(self::refusedMessage($report, array_column($owed, 'email')));
	}

	/**
	 * What the person sees when the transport refused the message: the reason
	 * the send report gives (no email service is configured, the service is
	 * missing its settings, the provider refused it), so a reader compose or a
	 * mail program's 451 says what to fix. Only a refusal with no reason falls
	 * back to checking the mailbox connection. Where Joinery Direct had taken
	 * some recipients it names them, and $owed, those it could not be sent to.
	 */
	public static function refusedMessage(array $report, array $owed = array()): string {
		$why = trim((string)($report['error'] ?? ''));
		$has_it = $report['direct_delivered'] ?? array();
		if ($has_it) {
			$has_it = implode(', ', $has_it);
			return 'Joinery Direct delivered the message to ' . $has_it . ', but it could not be sent to '
				. ($owed ? implode(', ', $owed) : 'the others') . ($why === '' ? '' : ': ' . rtrim($why, '.')) . '. Take '
				. $has_it . ' out before you send it again, or they get it twice.';
		}
		if ($why === '') {
			return 'The message could not be sent. Check the mailbox connection and try again.';
		}
		if (preg_match('/^No email service is configured/i', $why)) {
			return 'The message could not be sent: this site has no email service for sending yet. '
				. 'An administrator chooses one under Settings, Email.';
		}
		return 'The message could not be sent: ' . rtrim($why, '.') . '.';
	}
}
?>
