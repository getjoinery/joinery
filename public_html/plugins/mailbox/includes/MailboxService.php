<?php
/**
 * MailboxService - scope-checked reads and state mutations for the Mailbox
 * Reader.
 *
 * Constructed with a MailboxViewer; EVERY method funnels its visibility through
 * the viewer's scope so a viewer can never read or mutate a message outside its
 * grants. List/thread reads are grouped aggregations that don't fit a model, so
 * they use DbConnector directly with safe (intval'd id lists, bound text
 * params) SQL. Mutations are a single scoped bulk UPDATE — out-of-scope ids are
 * filtered in SQL and silently affect nothing.
 *
 * Threading: rows group by iem_thread_key. A row with no thread key is a
 * singleton, keyed by 'm:<message_id>' so the client always has a stable thread
 * handle. getThread()/messageIdsInThread() understand both forms.
 *
 * Unmatched mail (NULL alias) belongs to no mailbox; it is invisible to
 * grant-scoped viewers and surfaces only in a superadmin's unconstrained
 * "All mail" view.
 *
 * getThread() also returns the per-message SPF/DKIM/DMARC verdicts and their
 * source (iem_auth_source) so the reader can show sourced verdicts or an honest
 * "unverified" — it never recomputes authentication.
 *
 * Spam (specs/inbound_email_spam_filtering.md): the default list/switcher hide
 * judged-spam rows (iem_spam_verdict='spam'); the Spam view shows only them.
 * setSpamVerdict() is the manual "Mark as spam"/"Not spam" correction — which, with
 * learning on, SpamLearning teaches the deployment's spam corpus
 * (spam_learning_in_core.md). getThread() returns the recorded scanner
 * score (iem_spam_score) for display only.
 *
 * Archive (specs/implemented/inbound_email_filters.md): the default Inbox view hides
 * archived rows (iem_is_archived); All Mail shows them. setArchived() is the manual
 * Archive / Move-to-Inbox action, symmetric with a filter's archive action.
 *
 * Trash (specs/mailbox_trash_folder.md): softDelete() stamps iem_delete_time and
 * every read scope pins that column NULL, so a trashed message leaves every view.
 * The Trash view inverts the pin (trashScopeSql) and is the ONLY read that sees
 * those rows; restoreFromTrash() and purgeFromTrash() are the only mutations that
 * reach them (trashMutationScopeSql). The retention sweep purges on a window.
 *
 * Native clients (specs/implemented/mobile_native_email_server_api_and_ios.md): withSignedTransport() enriches a
 * getThread() payload with short-lived signed URLs (docs/file_signed_urls.md) so
 * sessionless API clients can fetch attachments and render inline cid: images.
 * Inline cid: rewriting lives in resolveInlineImages() — the one shared
 * implementation, used by every reader (web and native alike). It always mints
 * signed URLs: the sandbox="" reader iframe has an opaque origin that sends no
 * cookies, and mailbox-grant visibility is not expressible in
 * File::is_viewable() (its owner alone), so a session-gated /uploads URL can
 * never authorize this content.
 *
 * @version 1.79 - each conversation of the list and each message of an opened one says itself whether it is `locked`
 * @version 1.78 - a page of the list and an opened thread cost the same whatever the size of the mails on them: a preview
 *                reads only what it needs, a thread carries bodies up to a limit (text_left_out, $only)
 * @version 1.77 - what an attachment can be shown as is FilePreview::kindFor(), the rule for every file on the site
 * @version 1.76 - purgeFromTrash() ends the drain of a lowered mailbox whose last sealed message it deleted
 * @version 1.75 - text cut to a length is cut between characters, never inside one
 * @version 1.74 - a list row whose newest message the member sent carries recipients (its To list)
 * @version 1.73 - a PDF attachment previews as 'pdf' (pages and words drawn in the browser)
 * @version 1.72 - a message carries reply_to (iem_reply_to, or its retained header block's Reply-To)
 * @version 1.71 - the list preview never shows an AI summary of a sent message
 * @version 1.70 - the sender-check readout knows a Joinery Direct row (InboundEmailMessage::authOrigin)
 * @version 1.69 - previewMaxBytes(): the text preview's limit, one place for the server's
 *                preview and the browser's (Fortress) one
 * @version 1.68 - end-to-end mail still waiting for its owner's browser to open it lists nowhere and counts as no unread
 *                (awaitingDeviceSql); the list carries `fortress_pending` so the reader opens it and shows the waiting line
 * @version 1.67 - listMailboxes() says why a level-10 viewer is not all-access (oversight, mail_access_hardening WP3)
 * @version 1.66 - getThread() and listThreads() write down an all-access viewer's foreign reads (MailboxReadAudit, mail_access_hardening WP1)
 * @version 1.65 - the reader reads cid: references through InlineParts, the same rule ingest uses (B5)
 * @version 1.64 - a singleton thread key (m:<id>) expands to the thread its message joined when replied to
 * @version 1.63 - purgeFromTrash() deletes as rule_checked_write(): trashMutationScopeSql() limits it to the viewer's mailboxes
 * @version 1.62 - fortressExportMessages(): a mailbox export pages through Fortress rows in the thread payload's shape
 * @version 1.61 - a label belongs to one mailbox: the no-feed rail lists the mailbox's own, setMembership()
 *   touches only messages of the label's mailbox, deleteLabel() and a listThreads() label refuse another
 *   mailbox's (mailbox_per_mailbox_labels.md)
 * @version 1.60 - viewScopeSql(): what each view of a mailbox holds, defined once; the
 *   reader's list composes its WHERE from the same fragments
 * @version 1.59 - a search lists threads strictly newest first, never sectioned unread/starred/other
 * @version 1.58 - allowSender() and Not spam (setSpamVerdict ham) refuse a message its sender's domain disowns; the reader carries spam_disowned
 * @version 1.57 - allowSender's SELECT carries the verdict columns decryptThreadRow() reads
 * @version 1.56 - the reader's spam_auth_rule reads iem_dmarc_policy: a fail under p=none is not an auth-rule filing
 * @version 1.55 - setSpamVerdict stamps the correction to the microsecond, so a two-way IMAP feed (which
 *   marks a correction sent by copying that stamp) never mistakes a second one for the first
 * @version 1.54 - thread messages carry spam_reason_text; setSpamVerdict hands the correction to SpamLearning, which teaches the spam corpus in the request
 * @version 1.53 - Trash lists newest-first with no unread/starred sections; rows carry no purge_time
 * @version 1.52 - setSpamVerdict stamps iem_spam_corrected_time (what spam learning teaches)
 * @version 1.51 - the list never parses relay-sealed mail (it says `parsing`); opening a thread parses its pending rows
 * @version 1.50 - Fortress parts carry signed URLs to their ciphertext (withFortressPartUrls); mailboxes carry newest_unread_id
 * @version 1.49 - a relay-sealed row no vault here can open is marked sealed.unopenable
 * @version 1.48 - a Fortress row sealed to someone else carries `sealed.foreign` (an all-access viewer)
 * @version 1.47 - `device_search`: a search over end-to-end mail alone carries only the ids
 *   the browser found, no term (review of 2026-09-27, B4)
 * @version 1.46 - search takes `device_hits`: the message ids a Fortress owner's browser
 *   found in its own index, unioned with the server's search (specs/client_custody_mail.md § R5)
 * @version 1.45 - Fortress rows carry the AI verdicts and the header block sealed, and the
 *   danger score and scan time in the clear (specs/fortress_mail_device_ai.md § R4)
 * @version 1.44 - Fortress (specs/client_custody_mail.md § R4): list and thread carry a
 *   browser-sealed message as `sealed` (its columns as stored) with the clear fields
 *   empty and `fortress` set; its parts are listed without names or URLs, and the
 *   inline-image rewrite and signed transport leave it alone
 * @version 1.43 - thread rows carry source_gone; a source-gone remote row offers no
 *   live original (specs/implemented/imap_client_hardening.md F15)
 * @version 1.42 - each mailbox row carries protection_addons: the domain's add-ons
 *   in force, shown beside the level chip
 * @version 1.41 - listThreads() rows carry label_ids: the custom labels any message
 *                 in the thread holds, so a selection's Labels panel can show what
 *                 the selected conversations already carry
 * @version 1.40 - deleteLabel(): a custom label is removed from the site — every
 *                 membership dropped, every feed binding unbound and untracked,
 *                 the messages themselves untouched
 * @version 1.39 - getThread() returns each message's to / cc lists (iem_to /
 *                 iem_cc, or derived from the retained header block on a row
 *                 stored before those columns existed)
 * @version 1.38 - the thread list reads its HTML-only previews in one
 *                 subprocess (MailboxHtmlSanitizer::toReadableTextMany), not
 *                 one per row, now that received HTML opens in the parser jail
 * @version 1.37 - allowSender(): the Spam view's "always allow this sender",
 *                 which writes the explicit never_spam filter and clears the
 *                 messages in hand (specs/mailbox_contact_spam_bypass.md)
 * @version 1.36 - each mailbox in the switcher payload carries send_ok /
 *                 send_error (MailboxSender::sendCapabilityFor), so the reader
 *                 can say a mailbox cannot send BEFORE a message is written
 *                 (specs/imap_source_domain_boundaries.md §5.2)
 * @version 1.35
 * @changelog 1.35 - the reader's per-page cost on a large mailbox: the Inbox
 *   list and rail counts read the mailbox-scoped indexes instead of scanning
 *   the table (archived = false, totals and unread as two index-shaped
 *   queries); a page opens only the content it shows (senders for every
 *   message, subject/body/summary for the newest per thread, HTML only when
 *   the plain part has no preview); the full-text index is partial on
 *   unsealed rows (FULLTEXT_INDEX_PREDICATE, iem_016).
 * @version 1.34
 * @changelog 1.34 - a search consults the VIEWER's sealed index for every scope
 *   it covers — all mailboxes included — unioned with the Postgres search for
 *   the rest of the scope. The index was consulted only for a single-mailbox
 *   scope, and the reader opens on all mailboxes, where a fully sealed
 *   mailbox searched ciphertext and found nothing.
 * @version 1.33
 * @changelog 1.33 - Sent and Drafts are strictly reverse-chronological: the
 *   unread/starred sectioning is an Inbox affordance and meant nothing on mail
 *   the member sent or wrote, but it sorted every never-opened outbound row
 *   above today's send. The per-mailbox unread badge stops counting outbound
 *   rows, which the Inbox it lands on has never shown
 *   (specs/bugfix_sent_view_ordering.md).
 * @version 1.32
 * @changelog 1.32 - Sent view (filters[sent]): a pseudo-folder like Spam,
 *   listing conversations that carry an outbound row. Row-level filter,
 *   thread-level effect; Trash still wins; a Sent search stays bounded to
 *   sent mail (an explicit scope, not the default tab).
 * @version 1.31
 * @changelog 1.31 - a search is never narrowed by the Inbox tab: the query
 *   covers All Mail (archived and sent included) and the response carries
 *   search_scope so the reader labels it. Explicit scopes (Trash, Spam,
 *   Drafts, labels) still bound their own searches.
 * @version 1.30
 * @changelog 1.30 - list snippets clean the plain part through
 *   MailboxHtmlSanitizer::previewText(): received plain parts carry literal
 *   entities and invisible preheader padding (&zwnj;, &#847;) that rendered
 *   as garbage in the preview line; a padding-only plain part now falls
 *   through to the HTML preview.
 * @version 1.29
 * @changelog 1.29 - a sealed-mailbox search folds the index for at most
 *   SEARCH_FOLD_BUDGET_SECONDS and searches what is indexed; an incomplete
 *   index surfaces as search_indexing {remaining, total} in the response
 *   (specs/mailbox_search_incremental_fold.md), and the deferred-work drain
 *   finishes the backlog. A 100k-message import used to make every search
 *   attempt refold the whole backlog inside one web request and die on
 *   max_execution_time, with the high-water mark never advancing.
 * @version 1.28
 * @changelog 1.28 - thread payload says WHERE a message's original can come
 *   from (original_source: stored | imap | headers | none,
 *   specs/mailbox_show_original_coverage.md) instead of a stored-only boolean,
 *   so the reader can offer Show original for reference-backed rows (live
 *   IMAP fetch) and header-retaining lean records (labeled reconstruction).
 * @version 1.27
 * @changelog 1.27 - sealed attachment and inline-image URLs carry a serve
 *   grant (includes/FileServeGrant.php, specs/bugfix_sealed_inline_images.md):
 *   the key is resolved through the caller's open window at mint time and
 *   stashed server-side, so the cookie-less sandbox iframe and sessionless
 *   native clients can decrypt what the signature already lets them fetch.
 *   A closed window mints no grant and the URL serves 423 as before.
 * @version 1.26
 * @changelog 1.26 - a damaged column no longer raises content_locked
 *   (specs/bugfix_promoted_sent_row_sealing.md): that flag is the reader's
 *   "unlock your vault" prompt, and no unlock fixes a column that will not
 *   open — it still renders the placeholder and logs, but only a genuinely
 *   locked window or a pending-parse row raises the banner
 * @version 1.25
 * @changelog 1.25 - FULLTEXT_SQL left()-caps each column: an uncapped expression
 *   made any message past the 1 MiB tsvector limit unstorable at INSERT
 *   (migration iem_014 rebuilds the index to match)
 * @changelog 1.24 - each mailbox in the switcher reports its OWN protection level
 * @changelog 1.23 - The Inbox view excludes outbound rows: a sent-only thread lives in All Mail until a reply arrives
 */

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // declares VaultLockedException
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxViewer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxIndex.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxHtmlSanitizer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_folders_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_label_members_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));

class MailboxService {

	/** Prefix marking a synthetic singleton thread key (no real thread header). */
	const SINGLETON_PREFIX = 'm:';

	/**
	 * Sentinel alias-scope meaning "unmatched (NULL-alias) mail only" — the
	 * superadmin-only pseudo-mailbox for mail that routed to no alias. A real
	 * alias id is always a positive serial, so -1 can never collide.
	 */
	const UNMATCHED = -1;

	/**
	 * Unmatched mail is offered PER DOMAIN, because that is the unit it actually
	 * belongs to: a catch-all message seals to the domain's owner, so one lumped box
	 * can hold mail sealed to several different people and can show no honest
	 * protection level. "Unmatched for domain D" encodes as UNMATCHED_DOMAIN_BASE - D.
	 *
	 * The encoding rides in the same int the alias scope already travels as, rather
	 * than a second parameter, because that scope is decoded in exactly two places
	 * (readScopeSql / trashScopeSql) and passed through everywhere else — widening the
	 * signature would touch every caller to serve two of them. Real alias ids are
	 * positive serials and the base is well below UNMATCHED, so nothing can collide.
	 */
	const UNMATCHED_DOMAIN_BASE = -1000;

	/**
	 * Parse an alias_id request parameter into a scope value for the read/mutation
	 * methods: '' / absent → null (all accessible); 'unmatched' → UNMATCHED;
	 * 'unmatched:{domain_id}' → that domain's unmatched box; else the integer alias
	 * id. One parser shared by every reader endpoint.
	 *
	 * @param mixed $raw
	 * @return int|null
	 */
	public static function parseAliasParam($raw): ?int {
		if ($raw === null || $raw === '') {
			return null;
		}
		if ($raw === 'unmatched') {
			return self::UNMATCHED;
		}
		if (is_string($raw) && strpos($raw, 'unmatched:') === 0) {
			$domain_id = intval(substr($raw, strlen('unmatched:')));
			// A malformed domain id degrades to the aggregate unmatched scope rather
			// than to alias 0, which would read as a real (non-existent) mailbox.
			return $domain_id > 0 ? (self::UNMATCHED_DOMAIN_BASE - $domain_id) : self::UNMATCHED;
		}
		return intval($raw);
	}

	/**
	 * The domain id inside a domain-scoped unmatched sentinel, or null when $aliasId
	 * is anything else (a real mailbox, aggregate unmatched, or all-mail).
	 */
	private static function unmatchedDomainId(?int $aliasId): ?int {
		if ($aliasId === null || $aliasId > self::UNMATCHED_DOMAIN_BASE) {
			return null;
		}
		$domain_id = self::UNMATCHED_DOMAIN_BASE - $aliasId;
		return $domain_id > 0 ? $domain_id : null;
	}

	/** SQL expression for a row's grouping key (real thread key, or m:<id>). */
	const GROUP_KEY_SQL = "COALESCE(NULLIF(iem_thread_key,''), 'm:' || iem_inbound_email_message_id)";

	/**
	 * The searchable-text expression for unsealed mail. Declared once as a
	 * constant because the GIN index that serves it (iem_013) must be built over
	 * a BYTE-IDENTICAL expression — two copies of this string in two files is how
	 * an index silently stops being used. The migration references this constant.
	 *
	 * Matching iem_body_html directly is deliberate and costs nothing in noise:
	 * PostgreSQL's text-search parser classifies markup as `tag` and skips it, so
	 * a stylesheet inside the document contributes no lexemes and an <a href>
	 * indexes only its link text. (A preview built with strip_tags gets no such
	 * help, which is why MailboxHtmlSanitizer::toReadableText exists for the
	 * reader — the two problems look alike and are not.)
	 *
	 * Each column is capped with left() because a tsvector has a hard 1 MiB
	 * limit and the expression is evaluated on INSERT (the GIN index), so one
	 * multi-megabyte body would otherwise make the message UNSTORABLE — the
	 * insert itself fails with "string is too long for tsvector". The caps sum
	 * to ~½ MiB of input, comfortably inside the limit even for pathological
	 * word shapes; search inside the first 250 KB of each body is the whole of
	 * what a person searches for, and the messages this size are almost always
	 * markup or encoded blobs anyway.
	 */
	/**
	 * The full-text index is partial: a sealed row's content columns are
	 * ciphertext, which never matches a query, so indexing them only grew the
	 * index (3 GB of a 5 GB table on a fully sealed mailbox) and taxed every
	 * write. The predicate here MUST be byte-identical to the index's WHERE
	 * (iem_016) and appear in every full-text query, or the planner will not
	 * use the index. A row entering or leaving the sealed state moves into or
	 * out of the index on its own.
	 */
	const FULLTEXT_INDEX_PREDICATE = 'iem_content_sealed IS NOT TRUE';

	const FULLTEXT_SQL = "to_tsvector('english',
					left(coalesce(iem_sender, ''), 1000)        || ' ' ||
					left(coalesce(iem_subject, ''), 4000)       || ' ' ||
					left(coalesce(iem_body_plain, ''), 250000)  || ' ' ||
					left(coalesce(iem_body_html, ''), 250000))";

	/**
	 * Neutral product placeholder shown wherever sealed content cannot be read
	 * — a locked vault, or a relay-sealed pending-parse row still sealed to the
	 * owner (specs/mailbox_security_levels.md § The Locked-State Surface
	 * Contract). One string, no bracket syntax; the reader keys off the result's
	 * `locked` flag to offer a one-tap unlock, never a third visible state.
	 */
	const SEALED_PLACEHOLDER = 'Sealed message';

	/** The list preview of a sealed message too large to be opened for one line. */
	const LARGE_PLACEHOLDER = 'Large message';

	/** A body up to this many bytes as stored is read whole for a list preview. */
	const PREVIEW_READ_BYTES = 524288;

	/** The letters of a plain body a preview is made from. */
	const PREVIEW_PLAIN = 4000;

	/** The bodies, address lists and header blocks one thread answer carries, in bytes as stored. */
	const THREAD_TEXT_BYTES = 12582912;

	/** A message whose bodies and lists are larger is not shown. */
	const MESSAGE_TEXT_BYTES = 8388608;

	/** An address list up to this long comes even where the message's text stays behind: about 100 addresses. */
	const LIST_BYTES = 4096;

	/** A larger header block is not read for a thread. */
	const HEADER_BLOCK_BYTES = 262144;

	/** @var MailboxViewer */
	private $viewer;

	/** Set true whenever the most recent listThreads()/getThread() substituted a
	 *  sealed placeholder (locked window or pending-parse row). Read via
	 *  contentLocked() to raise the result's top-level `locked` flag. */
	/** Wall-clock budget for the in-request index fold on a sealed-mailbox
	 *  search. Small enough to clear any sane max_execution_time and proxy
	 *  timeout with the query itself still to run; the deferred-work drain
	 *  ('mailbox_fts_fold', MailboxVaultHooks::ftsFoldDrain()) is what
	 *  actually catches a large backlog up. */
	const SEARCH_FOLD_BUDGET_SECONDS = 5.0;

	private $content_locked = false;

	/** Set when a search ran against an index that does not yet cover the
	 *  mailbox: {remaining, total}, emitted as search_indexing so the reader
	 *  can say results may be incomplete. */
	private $search_indexing = null;

	public function __construct(MailboxViewer $viewer) {
		$this->viewer = $viewer;
	}

	/** True when the last read substituted a sealed placeholder for any row. */
	public function contentLocked(): bool {
		return $this->content_locked;
	}

	// ---------------------------------------------------------------- scope

	private function db() {
		return DbConnector::get_instance()->get_db_link();
	}

	/**
	 * WHERE fragment scoping a READ to what $aliasId resolves to for this viewer.
	 * Always pins iem_delete_time IS NULL. The superadmin "All mail" (null +
	 * all-access) case is unconstrained so NULL-alias unmatched mail surfaces.
	 */
	/**
	 * Every normal read/mutation excludes draft rows (specs/mailbox_compose_maturity.md
	 * § Phase 2) — a draft is compose scratch, visible ONLY in the Drafts view
	 * (draftScopeSql). A reply/forward draft even shares its source's thread key, so
	 * without this a draft would surface inside that conversation.
	 */
	const NO_DRAFTS = " AND iem_direction IS DISTINCT FROM 'draft'";

	/**
	 * The alias ids in $aliasId's scope that the viewer's own search index
	 * covers: the scope's aliases intersected with the viewer's grants
	 * (MailboxIndex folds exactly InboundEmailMailboxGrant::alias_ids_for_user).
	 * Empty for the unmatched sentinels and for a mailbox the viewer reads
	 * without a grant (an all-access view of someone else's) — those search
	 * Postgres only.
	 *
	 * @return int[]
	 */
	private function sealedIndexScope(?int $aliasId): array {
		if ($aliasId !== null && $aliasId <= 0) {
			return array();
		}
		$viewer_id = $this->viewer->getUserId();
		if ($viewer_id <= 0) {
			return array();
		}
		$scope = array_map('intval', $this->viewer->scopeAliasIds($aliasId));
		$granted = array_map('intval', InboundEmailMailboxGrant::alias_ids_for_user($viewer_id));
		return array_values(array_intersect($scope, $granted));
	}

	private function readScopeSql(?int $aliasId): string {
		// "Unmatched, domain D" — the per-domain catch-all box. Superadmin-only, same
		// as the aggregate below; the domain id is an int by construction (decoded from
		// the sentinel), never interpolated user text.
		$unmatched_domain = self::unmatchedDomainId($aliasId);
		if ($unmatched_domain !== null) {
			return $this->viewer->isAllAccess()
				? 'iem_delete_time IS NULL AND iem_iea_inbound_email_alias_id IS NULL'
					. ' AND iem_ied_inbound_email_domain_id = ' . intval($unmatched_domain) . self::NO_DRAFTS
				: '1=0';
		}
		// "Unmatched" — NULL-alias mail that belongs to no mailbox. Superadmin-only;
		// everyone else gets a no-match scope even if they craft the parameter.
		if ($aliasId === self::UNMATCHED) {
			return $this->viewer->isAllAccess()
				? 'iem_delete_time IS NULL AND iem_iea_inbound_email_alias_id IS NULL' . self::NO_DRAFTS
				: '1=0';
		}
		if ($aliasId === null && $this->viewer->isAllAccess()) {
			return 'iem_delete_time IS NULL' . self::NO_DRAFTS;
		}
		$ids = array_map('intval', $this->viewer->scopeAliasIds($aliasId));
		$in = count($ids) ? implode(',', $ids) : 'NULL';
		return 'iem_delete_time IS NULL AND iem_iea_inbound_email_alias_id IN (' . $in . ')' . self::NO_DRAFTS;
	}

	/**
	 * WHERE fragment scoping a READ to the TRASHED rows $aliasId resolves to for
	 * this viewer — readScopeSql() with the delete pin inverted, branch for branch.
	 * The Trash view is the only read that sees a soft-deleted row.
	 *
	 * Every branch is reproduced rather than parameterised: dropping the
	 * "unmatched" case would show an all-access viewer a Trash that disagrees with
	 * their inbox, and dropping the grant restriction would show one viewer
	 * another mailbox's discarded mail.
	 */
	private function trashScopeSql(?int $aliasId): string {
		$unmatched_domain = self::unmatchedDomainId($aliasId);
		if ($unmatched_domain !== null) {
			return $this->viewer->isAllAccess()
				? 'iem_delete_time IS NOT NULL AND iem_iea_inbound_email_alias_id IS NULL'
					. ' AND iem_ied_inbound_email_domain_id = ' . intval($unmatched_domain) . self::NO_DRAFTS
				: '1=0';
		}
		if ($aliasId === self::UNMATCHED) {
			return $this->viewer->isAllAccess()
				? 'iem_delete_time IS NOT NULL AND iem_iea_inbound_email_alias_id IS NULL' . self::NO_DRAFTS
				: '1=0';
		}
		if ($aliasId === null && $this->viewer->isAllAccess()) {
			return 'iem_delete_time IS NOT NULL' . self::NO_DRAFTS;
		}
		$ids = array_map('intval', $this->viewer->scopeAliasIds($aliasId));
		$in = count($ids) ? implode(',', $ids) : 'NULL';
		return 'iem_delete_time IS NOT NULL AND iem_iea_inbound_email_alias_id IN (' . $in . ')' . self::NO_DRAFTS;
	}

	/**
	 * READ scope for a Drafts view: the viewer's own draft rows. Drafts live in each
	 * mailbox's own Drafts folder, so $aliasId normally names one mailbox; null keeps
	 * the cross-mailbox form (every accessible mailbox at once), which is what an
	 * "All mail" Drafts read would want.
	 *
	 * Never all-access-broad — drafts are personal compose state, keyed by their From
	 * alias (a grant the viewer holds). An unmatched sentinel resolves to no mailbox at
	 * all: unmatched mail has no From identity, so it can hold no drafts.
	 */
	private function draftScopeSql(?int $aliasId = null): string {
		if ($aliasId !== null && ($aliasId === self::UNMATCHED || self::unmatchedDomainId($aliasId) !== null)) {
			return '1=0';
		}
		$accessible = array_map('intval', $this->viewer->accessibleAliasIds());
		$ids = ($aliasId !== null)
			? array_values(array_intersect($accessible, array(intval($aliasId))))
			: $accessible;
		$in = count($ids) ? implode(',', $ids) : 'NULL';
		// A draft belongs to its author alone (fix pack Fix 1) — never a co-grantee
		// of a shared mailbox, never an all-access superadmin.
		return "iem_delete_time IS NULL AND iem_direction = 'draft'"
			. ' AND iem_iea_inbound_email_alias_id IN (' . $in . ')'
			. ' AND iem_draft_author_user_id = ' . intval($this->viewer->getUserId());
	}

	// ---------------------------------------------------------------- views

	/**
	 * What each view of a mailbox holds, defined once. The reader's list
	 * (listThreads()) composes its WHERE from these same fragments, and any
	 * other reader of a mailbox's folders (the mail apps plugin's IMAP folders)
	 * asks viewScopeSql() — so "what Inbox means" cannot drift between them.
	 */

	/** The Inbox: not archived, and not mail the member sent — except a message
	 *  they addressed to this mailbox, which was delivered here
	 *  (iem_self_delivered). "= false", not IS NOT TRUE: the column is NOT
	 *  NULL, so they mean the same thing, and only the equality lets the
	 *  planner seek the (mailbox, archived) index range — the Inbox is a
	 *  fraction of a percent of a large mailbox. */
	const INBOX_SQL = "iem_is_archived = false AND (iem_direction IS DISTINCT FROM 'outbound' OR iem_self_delivered)";

	/** Sent: messages the member sent (the direction column, so local and IMAP
	 *  mailboxes alike). */
	const SENT_SQL = "iem_direction = 'outbound'";

	/** Archive: mail moved out of the Inbox — what the Inbox would show if
	 *  it were not archived. */
	const ARCHIVE_SQL = "iem_is_archived = true AND (iem_direction IS DISTINCT FROM 'outbound' OR iem_self_delivered)";

	/** The views viewScopeSql() answers for. */
	const VIEWS = array('inbox', 'sent', 'drafts', 'archive', 'spam', 'trash', 'all', 'label');

	/**
	 * Not end-to-end mail still waiting for its owner's browser to open it: a
	 * relay sealed it whole to their key, and no spam check, rule or folder has
	 * run on it yet. It belongs to no view until it is opened and filed — shown
	 * in the Inbox, it read as an unopenable message with the vault open, then
	 * left for Junk when the spam check ran. The reader's waiting line counts
	 * it instead (MailboxFortressParse::pendingCount, the same rows). A row no
	 * device can open (generation 0) still lists, so it can be deleted.
	 */
	private static function awaitingDeviceSql(): string {
		return 'NOT (iem_pending_parse = true AND ' . InboundEmailMessage::mailKeySql()
			. ' AND iem_key_generation > 0 AND iem_relay_sealed_raw IS NOT NULL)';
	}

	/** Judged spam (the Spam view), or everything else (every other view but Trash). */
	private static function spamSql(bool $spam): string {
		return $spam ? "iem_spam_verdict = 'spam'" : "iem_spam_verdict IS DISTINCT FROM 'spam'";
	}

	/** Messages carrying custom label $labelId. */
	private static function labelSql(int $labelId): string {
		return 'iem_inbound_email_message_id IN (SELECT ilm_iem_inbound_email_message_id
					FROM ilm_inbound_label_members
					WHERE ilm_ilb_inbound_email_label_id = ' . intval($labelId) . ' AND ilm_present_local = true)';
	}

	/**
	 * One WHERE fragment over iem_inbound_email_messages selecting what one
	 * view of one mailbox holds, for this viewer: its grants, the delete pin
	 * (Trash inverts it), drafts only in Drafts and only the viewer's own, spam
	 * only in Spam. Per message, not per thread.
	 *
	 *   inbox    the Inbox (INBOX_SQL), spam excluded
	 *   sent     mail the member sent
	 *   drafts   the viewer's own drafts
	 *   archive  archived mail (ARCHIVE_SQL)
	 *   spam     judged spam
	 *   trash    discarded mail, spam included
	 *   all      All Mail: everything but spam, trash and drafts
	 *   label    All Mail narrowed to custom label $labelId
	 *
	 * An unknown view, a label view without a label, or a mailbox the viewer
	 * cannot read matches nothing.
	 */
	public function viewScopeSql(int $aliasId, string $view, ?int $labelId = null): string {
		if ($aliasId <= 0 || !in_array($view, self::VIEWS, true)) {
			return '1=0';
		}
		switch ($view) {
			case 'drafts':
				return $this->draftScopeSql($aliasId) . ' AND ' . self::spamSql(false);
			case 'trash':
				return $this->trashScopeSql($aliasId);
			case 'spam':
				return $this->readScopeSql($aliasId) . ' AND ' . self::spamSql(true);
		}
		$parts = array($this->readScopeSql($aliasId), self::spamSql(false), self::awaitingDeviceSql());
		if ($view === 'inbox') {
			$parts[] = self::INBOX_SQL;
		} elseif ($view === 'sent') {
			$parts[] = self::SENT_SQL;
		} elseif ($view === 'archive') {
			$parts[] = self::ARCHIVE_SQL;
		} elseif ($view === 'label') {
			if ($labelId === null || $labelId <= 0) {
				return '1=0';
			}
			$parts[] = self::labelSql($labelId);
		}
		return implode(' AND ', $parts);
	}

	/**
	 * WHERE fragment scoping a MUTATION to the rows this viewer may change.
	 * All-access may touch any non-deleted row (including NULL-alias); everyone
	 * else only rows in mailboxes they hold a grant for.
	 */
	private function mutationScopeSql(): string {
		// A draft is never a target of read/star/archive/spam/delete thread actions.
		$base = 'iem_delete_time IS NULL' . self::NO_DRAFTS;
		if ($this->viewer->isAllAccess()) {
			return $base;
		}
		$ids = array_map('intval', $this->viewer->accessibleAliasIds());
		$in = count($ids) ? implode(',', $ids) : 'NULL';
		return $base . ' AND iem_iea_inbound_email_alias_id IN (' . $in . ')';
	}

	/**
	 * MUTATION scope for the two actions that act ON a trashed row — restore and
	 * delete-forever. Identical to mutationScopeSql() with the delete pin inverted.
	 *
	 * restoreFromTrash() and purgeFromTrash() are its ONLY callers and must stay
	 * so. The IS NULL pin every other mutation carries is what keeps discarded
	 * mail out of the read/star/archive/spam/label paths, so it must never become
	 * a parameter those methods can be handed.
	 */
	private function trashMutationScopeSql(): string {
		$base = 'iem_delete_time IS NOT NULL' . self::NO_DRAFTS;
		if ($this->viewer->isAllAccess()) {
			return $base;
		}
		$ids = array_map('intval', $this->viewer->accessibleAliasIds());
		$in = count($ids) ? implode(',', $ids) : 'NULL';
		return $base . ' AND iem_iea_inbound_email_alias_id IN (' . $in . ')';
	}

	/**
	 * How many days mail stays in Trash before the retention sweep deletes it for
	 * good; 0 means never. Read from the declared setting, so the reader's purge
	 * dates and the task's cutoff can never disagree.
	 */
	public static function trashRetentionDays(): int {
		$days = intval(Globalvars::get_instance()->get_setting('mailbox_trash_retention_days'));
		return $days > 0 ? $days : 0;
	}

	// ------------------------------------------------------------ switcher

	/**
	 * Switcher data: one entry per accessible mailbox (address, domain, unread, total,
	 * any-starred, plus that mailbox's own draft count). For an all-access superadmin,
	 * adds an "All mail" pseudo-mailbox and one "Unmatched" entry PER DOMAIN that holds
	 * NULL-alias mail.
	 *
	 * @return array
	 */
	public function listMailboxes(): array {
		$alias_ids = $this->viewer->accessibleAliasIds();
		$db = $this->db();

		// The aliases the viewer actually holds a GRANT for (a personal signature
		// lives on a grant). For a plain member this equals the accessible set; for
		// an all-access superadmin it is the subset they are truly a member of —
		// the mailboxes they can sign as, and the ones the signature settings page
		// offers.
		$own_alias_ids = array();
		foreach (InboundEmailMailboxGrant::alias_ids_for_user($this->viewer->getUserId()) as $gid) {
			$own_alias_ids[intval($gid)] = true;
		}

		// Per-alias aggregates for the accessible set.
		$agg = array();
		if (count($alias_ids)) {
			$in = implode(',', array_map('intval', $alias_ids));
			// The badge counts the INBOX's unread, because the Inbox is where
			// clicking the badge lands: judged spam is excluded (it lives in the
			// Spam view — specs/inbound_email_spam_filtering.md) and so is archived
			// mail, matching listThreads' inbox filter exactly — outbound rows
			// included (bar a self-addressed send, which the Inbox does list),
			// since the Inbox does not list those either and their
			// unread flag is whatever the source's \Seen said, never something the
			// member set. A count that spans a view the click cannot reach sends
			// the reader looking for unread mail the Inbox does not hold.
			//
			// `total` deliberately stays mailbox-wide: it answers "does this box
			// hold anything at all", which decides whether the box is offered in
			// the rail. Narrowing it to the Inbox would hide a fully-archived
			// mailbox and its Trash with it.
			//
			// Two queries, not one with a FILTER: the totals run index-only over
			// the live-rows-by-mailbox index (every column they touch is in it),
			// and the unread count seeks the (mailbox, archived=false, read=false)
			// range and reads the handful of rows there for iem_self_delivered.
			// One query with a FILTER referencing that column would fetch the
			// heap for every row of the mailbox — a 100k-message mailbox at
			// ~190 ms per page load, the same cost as no index at all.
			$sql = "SELECT iem_iea_inbound_email_alias_id AS alias_id, COUNT(*) AS total
					FROM iem_inbound_email_messages
					WHERE iem_delete_time IS NULL
					AND iem_spam_verdict IS DISTINCT FROM 'spam'" . self::NO_DRAFTS . "
					AND iem_iea_inbound_email_alias_id IN ($in)
					GROUP BY iem_iea_inbound_email_alias_id";
			foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$agg[intval($r['alias_id'])] = array('total' => intval($r['total']), 'unread' => 0, 'newest_unread_id' => null);
			}
			// newest_unread_id rides the same range: an app polling for new mail
			// compares it with the highest id it last told the person about
			// (specs/fortress_mobile_apps.md § R15). New mail raises it; reading
			// lowers or clears it. Only mail never read counts, so marking an old
			// message unread again is not announced as new (iem_read_time stays
			// set once a message has been read).
			$sql = "SELECT iem_iea_inbound_email_alias_id AS alias_id, COUNT(*) AS unread,
						MAX(iem_inbound_email_message_id) FILTER (WHERE iem_read_time IS NULL) AS newest_unread_id
					FROM iem_inbound_email_messages
					WHERE iem_delete_time IS NULL
					AND iem_is_archived = false AND iem_is_read = false
					AND iem_spam_verdict IS DISTINCT FROM 'spam'" . self::NO_DRAFTS . "
					AND " . self::awaitingDeviceSql() . "
					AND (iem_direction IS DISTINCT FROM 'outbound' OR iem_self_delivered)
					AND iem_iea_inbound_email_alias_id IN ($in)
					GROUP BY iem_iea_inbound_email_alias_id";
			foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$aid = intval($r['alias_id']);
				if (isset($agg[$aid])) {
					$agg[$aid]['unread'] = intval($r['unread']);
					$agg[$aid]['newest_unread_id'] = $r['newest_unread_id'] !== null ? intval($r['newest_unread_id']) : null;
				}
			}
		}

		// Resolve addresses (alias local-part + domain) for the accessible set.
		$mailboxes = array();
		if (count($alias_ids)) {
			$domains = new MultiInboundEmailDomain(array());
			$domains->load();
			$domain_map = array();
			$domain_addons = array();
			foreach ($domains as $d) {
				$domain_map[intval($d->key)] = $d->get('ied_domain');
				// The add-ons in force show beside the level, wherever it is shown.
				$domain_addons[intval($d->key)] = $d->is_imap_source() ? array() : $d->addon_labels();
			}
			// A mailbox is `locked` for the switcher when its domain seals content
			// and the viewer holds no open unlock window — the native switcher then
			// shows the sealed placeholder and offers a one-tap unlock. The window
			// is per-user (the viewer's), so one check covers every mailbox.
			$viewer_unlocked = VaultUnlock::isOpen($this->viewer->getUserId());

			$aliases = new MultiInboundEmailAlias(array('deleted' => false),
				array('iea_alias' => 'ASC'));
			$aliases->load();
			foreach ($aliases as $a) {
				$aid = intval($a->key);
				if (!in_array($aid, array_map('intval', $alias_ids), true)) {
					continue;
				}
				$domain_id = intval($a->get('iea_ied_inbound_email_domain_id'));
				$domain = $domain_map[$domain_id] ?? '?';
				// Each mailbox states its OWN level (specs/mailbox_connect_flow.md
				// § D) — two pulled-in mailboxes on the same provider domain can
				// legitimately differ, and the chip beside each name has to say so.
				$level = $a->security_level();
				$seals = $a->seals_content();
				$row = $agg[$aid] ?? null;
				$mailboxes[] = array(
					'alias_id'       => $aid,
					'address'        => $a->get('iea_alias') . '@' . $domain,
					'domain'         => $domain,
					'security_level' => $level,
					// A hosted mailbox inherits its domain's add-ons; a pulled-in one
					// has none (they belong to a domain this deployment hosts).
					'protection_addons' => $seals ? ($domain_addons[$domain_id] ?? array()) : array(),
					'locked'         => ($seals && !$viewer_unlocked),
					'unread'         => $row ? intval($row['unread']) : 0,
					'newest_unread_id' => $row ? $row['newest_unread_id'] : null,
					'total'          => $row ? intval($row['total']) : 0,
					// The viewer's own compose signature for this mailbox (§ Phase 3),
					// inserted client-side on compose open. Personal per grant. `own`
					// marks a mailbox the viewer is a member of, and so one they can
					// set a signature for.
					'own'            => isset($own_alias_ids[$aid]),
					'signature'      => isset($own_alias_ids[$aid])
						? InboundEmailMailboxGrant::signatureFor($this->viewer->getUserId(), $aid) : '',
				);
				// Tracked membership folders for the reader's folder rail + the move/
				// labels control; the \All coverage view is excluded (the mailbox root
				// is the folder-unfiltered "All Mail" view). `folders_exclusive` drives
				// whether the reader offers single-folder "Move" or multi-label toggles.
				$info = $this->mailboxFolderInfo($aid);
				$mailboxes[count($mailboxes) - 1]['folders'] = $info['folders'];
				$mailboxes[count($mailboxes) - 1]['folders_exclusive'] = $info['exclusive'];
				// Whether this mailbox pulls from a source server. The Trash view says
				// so, because restore and delete-forever act locally — the copy in the
				// provider's own Trash goes on the provider's schedule.
				$mailboxes[count($mailboxes) - 1]['has_feed'] = $info['has_feed'];
				// Whether a compose from this mailbox can leave at all, decided by
				// the same code the send runs, so the compose banner and the send
				// refusal never disagree. Configures a transport, opens nothing.
				try {
					$capability = MailboxSender::sendCapabilityFor($a);
				} catch (Throwable $e) {
					$capability = array('ok' => false, 'error' => $e->getMessage());
				}
				$mailboxes[count($mailboxes) - 1]['send_ok'] = $capability['ok'];
				$mailboxes[count($mailboxes) - 1]['send_error'] = $capability['ok'] ? '' : (string)$capability['error'];
			}
		}

		$result = array(
			'all_access' => $this->viewer->isAllAccess(),
			// Why a level-10 viewer is not all-access, when they are not: the
			// switcher offers the way to confirm (mail_access_hardening WP3).
			'oversight'  => $this->viewer->oversightState(),
			'mailboxes'  => $mailboxes,
		);

		// Drafts (specs/mailbox_compose_maturity.md § Phase 2), counted PER MAILBOX for
		// each mailbox's own Drafts folder. Every draft is bound to the From mailbox it
		// was saved against (MailboxDrafts::save rejects a draft with no alias), so a
		// draft always has exactly one mailbox to sit under and none can be stranded.
		// Personal compose state, so scoped by author even for a superadmin.
		$drafts_by_alias = array();
		if (count($alias_ids)) {
			$in = implode(',', array_map('intval', $alias_ids));
			$stmt = $db->query("SELECT iem_iea_inbound_email_alias_id AS alias_id, COUNT(*) AS total
				FROM iem_inbound_email_messages
				WHERE iem_delete_time IS NULL AND iem_direction = 'draft'
				AND iem_iea_inbound_email_alias_id IN ($in)
				AND iem_draft_author_user_id = " . intval($this->viewer->getUserId()) . "
				GROUP BY iem_iea_inbound_email_alias_id");
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$drafts_by_alias[intval($r['alias_id'])] = intval($r['total']);
			}
		}
		foreach ($mailboxes as $i => $mb) {
			$mailboxes[$i]['drafts'] = $drafts_by_alias[intval($mb['alias_id'])] ?? 0;
		}
		$result['mailboxes'] = $mailboxes;

		if ($this->viewer->isAllAccess()) {
			// "All mail" — every non-deleted, non-spam row, including NULL-alias.
			$row = $db->query("SELECT COUNT(*) AS total,
					COUNT(*) FILTER (WHERE iem_is_read = false AND " . self::awaitingDeviceSql() . ") AS unread
				FROM iem_inbound_email_messages
				WHERE iem_delete_time IS NULL AND iem_spam_verdict IS DISTINCT FROM 'spam'" . self::NO_DRAFTS . "")
				->fetch(PDO::FETCH_ASSOC);
			$result['all_mail'] = array(
				'unread' => intval($row['unread']),
				'total'  => intval($row['total']),
			);

			// "Unmatched" — rows that belong to no mailbox, one box PER DOMAIN.
			//
			// Per domain because that is the unit the mail actually belongs to: a
			// catch-all message seals to its DOMAIN's owner, so a single lumped box can
			// hold mail sealed to several different people and can state no honest
			// protection level for what it contains.
			//
			// `trashed` is counted because a box is only offered when it has something
			// in it, and Trash is scoped to the selected box. Count live rows alone and
			// emptying it hides it — along with the only route to its own trash, leaving
			// discarded mail recoverable in the database and unreachable in the interface
			// until retention purges it (specs/mailbox_unmatched_sealing.md § unmatched
			// mail you cannot reach). `unread` excludes archived, judged spam and
			// trashed rows for the same reason the per-mailbox badge does: selecting a
			// box opens its Inbox view, so the count has to describe what that view
			// shows — a badge counting mail sitting in Spam or Trash sends the reader
			// looking for unread mail the Inbox does not hold.
			//
			// Live and trashed are two queries so each reads its own partial
			// index (live rows by mailbox, trashed rows by mailbox — both seek
			// alias IS NULL); one query spanning both matched neither and
			// scanned the table on every superadmin page load.
			$counts = array();
			$stmt = $db->query("SELECT iem_ied_inbound_email_domain_id AS domain_id,
					COUNT(*) AS total,
					COUNT(*) FILTER (WHERE iem_is_read = false AND iem_is_archived = false
					AND iem_spam_verdict IS DISTINCT FROM 'spam' AND " . self::awaitingDeviceSql() . ") AS unread
				FROM iem_inbound_email_messages
				WHERE iem_delete_time IS NULL AND iem_iea_inbound_email_alias_id IS NULL" . self::NO_DRAFTS . "
				GROUP BY iem_ied_inbound_email_domain_id");
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$counts[intval($r['domain_id'])] = array('domain_id' => $r['domain_id'],
					'total' => intval($r['total']), 'unread' => intval($r['unread']), 'trashed' => 0);
			}
			$stmt = $db->query("SELECT iem_ied_inbound_email_domain_id AS domain_id, COUNT(*) AS trashed
				FROM iem_inbound_email_messages
				WHERE iem_delete_time IS NOT NULL AND iem_iea_inbound_email_alias_id IS NULL" . self::NO_DRAFTS . "
				GROUP BY iem_ied_inbound_email_domain_id");
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$did = intval($r['domain_id']);
				if (!isset($counts[$did])) {
					$counts[$did] = array('domain_id' => $r['domain_id'], 'total' => 0, 'unread' => 0, 'trashed' => 0);
				}
				$counts[$did]['trashed'] = intval($r['trashed']);
			}

			// Domain names + their protection level, so each box can carry an honest
			// chip. A row whose domain record has gone is still listed, under its id —
			// unreachable mail is the failure this box exists to prevent.
			$unmatched_domains = new MultiInboundEmailDomain(array());
			$unmatched_domains->load();
			$name_map = array();
			$umlevel_map = array();
			foreach ($unmatched_domains as $d) {
				$name_map[intval($d->key)] = $d->get('ied_domain');
				$umlevel_map[intval($d->key)] = $d->security_level();
			}

			$unmatched = array();
			foreach ($counts as $r) {
				$did = intval($r['domain_id']);
				$unmatched[] = array(
					'domain_id'      => $did,
					'domain'         => $name_map[$did] ?? ('#' . $did),
					'security_level' => $umlevel_map[$did] ?? InboundEmailDomain::LEVEL_STANDARD,
					'unread'         => intval($r['unread']),
					'total'          => intval($r['total']),
					'trashed'        => intval($r['trashed']),
				);
			}
			// Stable, name-ordered so the rail does not reshuffle as counts move.
			usort($unmatched, function ($a, $b) { return strcmp($a['domain'], $b['domain']); });
			$result['unmatched'] = $unmatched;
		}

		return $result;
	}

	/**
	 * The label rail for a mailbox (folder rail + the move/labels control), keyed by the
	 * custom-label id (ilb_). A label belongs to one mailbox, and the same id spans the
	 * mailbox's local and IMAP mail, so the reader never sees IMAP folder ids.
	 *
	 * A mailbox with a bound IMAP feed lists that feed's tracked custom-label folders
	 * (each carries its bound label id, displayed by its remote folder name), and the
	 * feed's cardinality drives Move-vs-Labels. A mailbox with no feed lists its own
	 * labels — applying one is pure (clean) membership with no remote to sync.
	 * Special-use folders (Sent/Trash/Junk/…) and the \All coverage view are excluded:
	 * their state is a column on iem_inbound_email_messages, not a label.
	 *
	 * @return array{folders: array[], exclusive: bool, has_feed: bool}
	 */
	private function mailboxFolderInfo(int $aliasId): array {
		$accounts = new MultiInboundImapAccount(array(
			'alias_id' => $aliasId, 'enabled' => true, 'deleted' => false,
		));
		$accounts->load();
		$account = count($accounts) ? new InboundImapAccount($accounts->get(0)->key, TRUE) : null;

		if ($account && $account->key) {
			$folders = new MultiInboundImapFolder(array(
				'account_id' => intval($account->key), 'tracked' => true,
			), array('iif_name' => 'ASC'));
			$folders->load();
			$out = array();
			foreach ($folders as $row) {
				$f = new InboundImapFolder($row->key, TRUE);
				$labelId = $f->ensureLabel();
				if ($labelId === null) {
					continue; // special-use / coverage: a column, not a label
				}
				$out[] = array(
					'id'   => $labelId,
					'name' => $f->get('iif_name'),
					'role' => $f->get('iif_role'),
				);
			}
			return array('folders' => $out, 'exclusive' => $account->foldersExclusive(),
				'has_feed' => true);
		}

		// No feed: the mailbox's own labels, applied as pure membership (never synced).
		$labels = new MultiInboundEmailLabel(array('alias_id' => $aliasId, 'deleted' => false),
			array('ilb_label_name' => 'ASC'));
		$out = array();
		foreach ($labels as $l) {
			$out[] = array(
				'id'   => intval($l->key),
				'name' => $l->get('ilb_label_name'),
				'role' => InboundImapFolder::ROLE_CUSTOM,
			);
		}
		return array('folders' => $out, 'exclusive' => false, 'has_feed' => false);
	}

	/**
	 * The custom-label ids a thread currently carries — the union of its in-scope
	 * messages' present_local memberships. Pre-checks the reader's move/labels control.
	 * The reader matches these against the active mailbox's rail and ignores any not shown.
	 *
	 * @return int[]
	 */
	public function threadFolderIds(?int $aliasId, string $thread_key, bool $trashed = false): array {
		$ids = $this->messageIdsInThread($aliasId, $thread_key, $trashed);
		if (!count($ids)) {
			return array();
		}
		$in = implode(',', array_map('intval', $ids));
		$rows = $this->db()->query(
			"SELECT DISTINCT ilm_ilb_inbound_email_label_id AS lid
			 FROM ilm_inbound_label_members
			 WHERE ilm_iem_inbound_email_message_id IN ($in) AND ilm_present_local = true")
			->fetchAll(PDO::FETCH_COLUMN);
		$out = array();
		foreach ($rows as $lid) {
			$out[] = intval($lid);
		}
		return $out;
	}

	/**
	 * Apply or remove a custom label for a set of messages — the reader's move / labels
	 * control. InboundLabelMember::apply/remove is the truth write; it resolves whether
	 * the label is bound to the message's feed and records the dirtiness accordingly, so
	 * two-way push later reconciles a bound change to the source as a COPY (label add) /
	 * MOVE (exclusive) / EXPUNGE (label remove), while an unbound (local) label never
	 * touches a remote. Scoped to messages the viewer may mutate. Returns the count changed.
	 */
	public function setMembership(array $message_ids, int $labelId, bool $present): int {
		$ids = $this->intList($message_ids);
		if (!count($ids) || $labelId <= 0) {
			return 0;
		}
		// The label must still exist (a stale rail entry no-ops rather than mis-applies),
		// and only messages of its own mailbox are touched: a label belongs to one
		// mailbox, so another mailbox's message never carries it. This is the one check
		// every path shares — reader, mobile apps, mail apps, filters.
		$labelAlias = InboundEmailLabel::aliasOf($labelId);
		if ($labelAlias === null) {
			return 0;
		}

		$in = implode(',', $ids);
		$rows = $this->db()->query(
			"SELECT iem_inbound_email_message_id AS id FROM iem_inbound_email_messages
			 WHERE iem_inbound_email_message_id IN ($in) AND iem_iea_inbound_email_alias_id = " . intval($labelAlias)
			. " AND " . $this->mutationScopeSql())
			->fetchAll(PDO::FETCH_COLUMN);

		$count = 0;
		foreach ($rows as $mid) {
			$mid = intval($mid);
			if ($present) {
				InboundLabelMember::apply($mid, $labelId);
			} else {
				InboundLabelMember::remove($mid, $labelId);
			}
			$count++;
		}
		return $count;
	}

	/**
	 * Create a label for a mailbox from the reader, returning {id (the label id), name,
	 * role} or null when the viewer can't mutate the mailbox or the name is empty.
	 *
	 * A label is an ilb_ row of this mailbox. When the mailbox has an IMAP feed,
	 * the label is also bound to a tracked, pending `iif_` folder that does not yet exist
	 * on the source — the sync push issues the IMAP CREATE and clears the pending flag
	 * (§14) so the label materializes as a remote folder. With no feed the label is
	 * membership-only. Idempotent: a same-named label/folder is reused (and re-tracked).
	 */
	public function createFolder(int $aliasId, string $name): ?array {
		$name = trim(str_replace(array("\r", "\n", '"'), '', $name));
		if ($name === '' || $aliasId <= 0) {
			return null;
		}
		$name = mb_substr($name, 0, 255);
		if (!$this->viewer->isAllAccess() && !$this->viewer->canAccess($aliasId)) {
			return null;
		}

		// The mailbox's label — created regardless of feed.
		$label = InboundEmailLabel::findOrCreate($aliasId, $name);
		if ($label === null) {
			return null;
		}
		$labelId = intval($label->key);

		// With a feed, also bind a tracked, pending folder so the sync push CREATEs it on
		// the source and files membership into it. Reuse a same-named folder (re-track it).
		$accounts = new MultiInboundImapAccount(array(
			'alias_id' => $aliasId, 'enabled' => true, 'deleted' => false,
		));
		$accounts->load();
		if (count($accounts)) {
			$accountId = intval($accounts->get(0)->key);
			$existing = new MultiInboundImapFolder(array('account_id' => $accountId, 'name' => $name));
			$existing->load();
			if (count($existing)) {
				$folder = new InboundImapFolder($existing->get(0)->key, TRUE);
				if (!$folder->get('iif_is_tracked')) {
					$folder->set('iif_is_tracked', true);
					$folder->prepare();
					$folder->save();
				}
			} else {
				$folder = new InboundImapFolder(NULL);
				$folder->set('iif_iia_inbound_imap_account_id', $accountId);
				$folder->set('iif_name', $name);
				$folder->set('iif_role', InboundImapFolder::ROLE_CUSTOM);
				$folder->set('iif_is_tracked', true);
				$folder->set('iif_pending_remote_create', true);
				$folder->prepare();
				$folder->save();
				$folder->load();
			}
			$folder->ensureLabel(); // bind the folder to the (same-named) label
		}
		return array('id' => $labelId, 'name' => $label->get('ilb_label_name'),
			'role' => InboundImapFolder::ROLE_CUSTOM);
	}

	/**
	 * Delete one of a mailbox's labels. It comes off every message that carries it
	 * (all of them this mailbox's) and out of the mailbox's list — the messages
	 * themselves are not touched. Every feed folder bound to it is unbound and untracked, so
	 * the next sync neither re-materializes memberships nor re-mints the label from
	 * the folder name (rediscovery never flips iif_is_tracked on an existing row).
	 * The remote folder/label on the source is left as it is: nothing is deleted
	 * on a provider by this call.
	 *
	 * Not reversible. Returns the deleted label's name and how many messages
	 * carried it, or null when the label does not exist, is already deleted, is
	 * another mailbox's, or the viewer cannot act on the mailbox the request came
	 * from (one answer for all four).
	 */
	public function deleteLabel(int $aliasId, int $labelId): ?array {
		if ($labelId <= 0 || $aliasId <= 0) {
			return null;
		}
		if (!$this->viewer->isAllAccess() && !$this->viewer->canAccess($aliasId)) {
			return null;
		}
		$db = DbConnector::get_instance()->get_db_link();
		if (InboundEmailLabel::aliasOf($labelId) !== $aliasId) {
			return null; // unknown, already deleted, or another mailbox's
		}
		$label = new InboundEmailLabel($labelId, TRUE);

		$stmt = $db->prepare('SELECT COUNT(*) FROM ilm_inbound_label_members
			WHERE ilm_ilb_inbound_email_label_id = ? AND ilm_present_local = true');
		$stmt->execute(array($labelId));
		$carried = intval($stmt->fetchColumn());

		// Every feed binding (all of them this mailbox's feeds'): unbind and stop tracking. A folder
		// still pending its remote CREATE is simply never created.
		$bindings = new MultiInboundImapFolder(array('label_id' => $labelId));
		$bindings->load();
		foreach ($bindings as $row) {
			$folder = new InboundImapFolder($row->key, TRUE);
			$folder->set('iif_ilb_inbound_email_label_id', null);
			$folder->set('iif_is_tracked', false);
			$folder->set('iif_pending_remote_create', false);
			$folder->prepare();
			$folder->save();
		}

		$name = (string)$label->get('ilb_label_name');
		$label->softDelete(); // drops every membership row, then stamps the label
		return array('id' => $labelId, 'name' => $name, 'messages' => $carried);
	}

	// -------------------------------------------------------------- threads

	/**
	 * Conversation list within scope, grouped by thread, latest-first.
	 *
	 * @param int|null $aliasId  null = all accessible (unconstrained for superadmin)
	 * @param array    $filters  q, unread_only, starred_only, spam
	 * @param int      $page     1-based
	 * @param int      $perpage
	 * @return array  ['threads'=>[...], 'has_more'=>bool, 'page'=>int]
	 */
	public function listThreads(?int $aliasId, array $filters = array(), int $page = 1, int $perpage = 50, ?int $folderId = null): array {
		$this->content_locked = false;
		$db = $this->db();
		$page = max(1, $page);
		$perpage = max(1, min(200, $perpage));
		$offset = ($page - 1) * $perpage;

		// Drafts view (specs/mailbox_compose_maturity.md § Phase 2): the viewer's saved
		// drafts, each a singleton (grouped by its own id, not a shared thread key).
		// Every other view excludes drafts via readScopeSql.
		$drafts = !empty($filters['drafts']);
		// Trash view (specs/mailbox_trash_folder.md): the soft-deleted rows in scope.
		// Mutually exclusive with every other view — a discarded message is in Trash
		// and nowhere else, whatever its read/archive/spam/label state says.
		$trash = !$drafts && !empty($filters['trash']);
		$where = array($drafts ? $this->draftScopeSql($aliasId)
			: ($trash ? $this->trashScopeSql($aliasId) : $this->readScopeSql($aliasId)));
		$params = array();

		// Spam disposition (specs/inbound_email_spam_filtering.md): the Spam view shows
		// only judged-spam rows; every other view hides them. A verdict is independent
		// of folder membership, so this works for local and IMAP mailboxes alike.
		// Trash is the exception: it holds everything discarded, spam-judged included,
		// or mail a filter trashed on arrival would be invisible in both views.
		if (!$trash) {
			$where[] = self::spamSql(!empty($filters['spam']));
			$where[] = self::awaitingDeviceSql();
		}

		// Inbox view (specs/implemented/inbound_email_filters.md): the default list
		// is the Inbox — archived mail ("Skip the Inbox") is hidden. The "All Mail"
		// view passes no inbox flag, so archived conversations remain reachable.
		// IS NOT TRUE (not "= false") so a NULL iem_is_archived counts as not-archived
		// — messages stored before the column existed are never-archived, not hidden.
		//
		// Outbound rows are not inbox material either: a conversation the member
		// just started lives in All Mail (tagged Sent) until a reply arrives —
		// the reply row is what puts the thread in the Inbox. Row-level filter,
		// thread-level effect: a thread with any qualifying inbound row still
		// lists, with its full history in the thread view.
		//
		// The one outbound row the Inbox does admit is a message the member
		// addressed to THIS mailbox (specs/bugfix_self_addressed_send.md). It was
		// delivered here, so it is inbox material, and it is a single row rather
		// than a Sent copy plus a delivered copy — the delivered copy reconciles
		// onto the composer's row at ingest. iem_self_delivered is that row saying
		// so; without it a self-send would appear in Sent and nowhere else.
		//
		// Sent view: conversations carrying a message the member sent. A
		// pseudo-folder like Spam — it reads a column (the direction), not
		// folder membership, so it works for local and IMAP mailboxes alike.
		// Row-level filter, thread-level effect: the thread lists with its
		// latest SENT message as the row, and opening it shows the full
		// history. Trash still wins (a discarded sent message is in Trash and
		// nowhere else), and drafts are already outside every read scope.
		$sent = !$trash && !$drafts && !empty($filters['sent']);
		if ($sent) {
			$where[] = self::SENT_SQL;
		}

		// A SEARCH is never narrowed by this default tab: the Inbox flag shapes
		// the list, but a query from the Inbox covers All Mail — archived and
		// sent included — because a search that silently drops matches over
		// which tab happened to be open reads as broken, not as scoped (an
		// imported Gmail archive made 96% of hits vanish this way). Explicit
		// scopes — Trash, Spam, Drafts, a label — still bound their own
		// searches; the response says the widening happened (search_scope) so
		// the reader can label it.
		// A device-only search (every mailbox in view end-to-end) is a search
		// with no term: the browser found the ids and kept the words.
		$searching = !empty($filters['q']) || !empty($filters['device_search']);
		if (!$trash && !$sent && !empty($filters['inbox']) && !$searching) {
			$where[] = self::INBOX_SQL;
		}

		// Label dimension: restrict to messages carrying the chosen custom label.
		// $folderId is a label id (ilb_). Null = the label-unfiltered "All Mail" view, so
		// unlabeled messages are reachable at the mailbox root. Each message row is
		// unique, so the thread aggregation is not double-counted.
		if ($folderId !== null && $folderId > 0) {
			// A label of another mailbox (or none at all) lists nothing.
			$labelAlias = InboundEmailLabel::aliasOf($folderId);
			$where[] = ($labelAlias === null || ($aliasId !== null && $aliasId > 0 && $labelAlias !== $aliasId))
				? 'FALSE' : self::labelSql($folderId);
		}

		// Full-text search (specs/implemented/inbound_email_encryption_at_rest.md §
		// 6): a sealed mailbox's content columns are ciphertext, unsearchable in
		// SQL — MailboxIndex (a sealed, in-window SQLite FTS5 working copy) is the
		// only way to search it. The index is per VIEWER and covers every mailbox
		// the viewer holds a grant for, so it serves whatever part of the current
		// scope is the viewer's own — one mailbox or all of them. The reader opens
		// on "all mailboxes", and a member whose every message is sealed used to
		// get nothing there: the index was consulted only for a single-mailbox
		// scope, and the Postgres search below never matches ciphertext (a
		// 100k-message Gmail import answered "new orleans" with 0 of its 236 hits).
		//
		// The two searches are unioned. The index answers for the viewer's own
		// mailboxes; the Postgres tsvector search answers for anything else in
		// scope — another member's unsealed mailbox under an all-access view,
		// unmatched mail — and is inert on a sealed row, which simply never
		// matches its own ciphertext. Locked (a vault-holding viewer with sealed
		// content in scope and no open window) is an explicit signal, not a
		// silently empty result: the Postgres half still runs, so unsealed hits
		// show under the unlock prompt. A scope with no sealed content left
		// (a fully-converged lowered mailbox, specs/mailbox_lowering_unseal.md)
		// needs no unlock and no index.
		$search_locked = false;
		if (!empty($filters['q'])) {
			$fts_sql = '(' . self::FULLTEXT_SQL . " @@ websearch_to_tsquery('english', ?) AND "
				. self::FULLTEXT_INDEX_PREDICATE . ')';
			$viewer_id = $this->viewer->getUserId();
			$index_scope = $this->sealedIndexScope($aliasId);
			$vault = count($index_scope) ? UserEncryptionVault::loadForUser($viewer_id) : null;

			if ($vault !== null && InboundEmailMessage::scopeSealedContentActive($index_scope)) {
				$key = VaultUnlock::secretKey($viewer_id);
				if ($key === null) {
					$search_locked = true;
					$search_sql = $fts_sql;
				} else {
					// Budgeted: fold a bounded slice of any backlog, then search
					// what is indexed. A backlog too large for the slice (a bulk
					// import, a long-offline owner) drains in the background via
					// the 'mailbox_fts_fold' deferred-work consumer; until it
					// catches up, the response says the index is still building.
					$index = new MailboxIndex();
					$fold = $index->fold($viewer_id, $key,
						microtime(true) + self::SEARCH_FOLD_BUDGET_SECONDS);
					if (empty($fold['complete'])) {
						$this->search_indexing = array(
							'remaining' => intval($fold['remaining']),
							'total'     => intval($fold['total']),
						);
					}
					$ids = $index->search($viewer_id, $filters['q']);
					$search_sql = '(' . (count($ids)
						? 'iem_inbound_email_message_id IN (' . implode(',', array_map('intval', $ids)) . ')'
						: '1=0') . ' OR ' . $fts_sql . ')';
				}
			} else {
				// The expression MUST stay byte-identical to iem_016's GIN index
				// expression (plugins/mailbox/migrations/migrations.php), and the
				// predicate to its WHERE, or the planner will not use the index.
				// websearch_to_tsquery tolerates arbitrary user input (stray
				// quotes/operators won't raise).
				$search_sql = $fts_sql;
			}
			// A Fortress owner's browser searched its own index of their end-to-end
			// mail (specs/client_custody_mail.md § R5), which the server cannot
			// read; its hits join the server's, exactly as MailboxIndex ids do. The
			// scope conditions above are the authorization: an id outside them
			// matches nothing.
			if (isset($filters['device_hits']) && is_array($filters['device_hits'])) {
				$search_sql = '(iem_inbound_email_message_id = ANY(?::bigint[]) OR ' . $search_sql . ')';
				$params[] = '{' . implode(',', array_map('intval', $filters['device_hits'])) . '}';
			}
			$where[] = $search_sql;
			$params[] = $filters['q'];
		} elseif (!empty($filters['device_search'])) {
			// Every mailbox in view is end-to-end, so the reader sent no term:
			// sending it would tell the server which of these messages hold
			// that word (specs/client_custody_mail.md § R5). The ids alone.
			$where[] = 'iem_inbound_email_message_id = ANY(?::bigint[])';
			$params[] = '{' . implode(',', array_map('intval', $filters['device_hits'] ?? array())) . '}';
		}

		// Thread-level filters.
		$having = array();
		if (!empty($filters['unread_only'])) {
			$having[] = 'COUNT(*) FILTER (WHERE iem_is_read = false) > 0';
		}
		if (!empty($filters['starred_only'])) {
			$having[] = 'BOOL_OR(iem_is_starred)';
		}

		$gk = $drafts ? "'m:' || iem_inbound_email_message_id" : self::GROUP_KEY_SQL;

		// Sectioning (unread first, then starred, then the rest) answers "what
		// still needs me?" — an Inbox question. On a view of mail the member SENT
		// or WROTE there is no such question: an outbound row's unread flag is
		// whatever the source's \Seen said when it was pulled, or the ingest
		// default of false, and never something the member decided. Ranking by it
		// sorted 25,000 never-opened imported sent messages above today's send, so
		// the top of Sent was months old. Trash has no such question either: it
		// is discarded mail, and what the member looks for there is something
		// they just threw away. Those three views are strictly
		// reverse-chronological instead, which is also what every mail client
		// does. Emitting rank 2 (rather than dropping the column) keeps the reader
		// rendering one plain list with no section header
		// (specs/bugfix_sent_view_ordering.md).
		// A search is the same: what the member wants is the newest match, not
		// the unread ones from ten years ago.
		$sectioned = !$sent && !$drafts && !$trash && !$searching;
		$rank_sql = $sectioned
			? "CASE
						WHEN COUNT(*) FILTER (WHERE iem_is_read = false) > 0 THEN 0
						WHEN BOOL_OR(iem_is_starred) THEN 1
						ELSE 2
					END"
			: '2';
		// section_rank buckets each thread for the Gmail-style sectioned list:
		// 0 = has unread, 1 = starred (all read), 2 = everything else. Ordering by
		// it first keeps the buckets contiguous across pages, so the client renders
		// one header per section even with pagination. On the unsectioned views it
		// is the constant 2 (see $rank_sql above), which leaves the same ORDER BY
		// sorting purely by time.
		//
		// No content columns (sender/subject/body) are aggregated here — they may
		// be ciphertext (specs/implemented/inbound_email_encryption_at_rest.md §
		// 6.1). member_ids carries every message id in the thread so the caller can
		// decrypt (or read plain) each one in PHP via the Sealed Vault raw-row hook.
		$sql = "SELECT
					$gk AS thread_key,
					MAX(iem_received_time) AS latest_time,
					COUNT(*) AS msg_count,
					COUNT(*) FILTER (WHERE iem_is_read = false) AS unread_count,
					BOOL_OR(iem_is_starred) AS any_starred,
					BOOL_OR(iem_is_archived) AS any_archived,
					MAX(iem_ai_danger_score) AS danger_score,
					BOOL_OR(iem_direct_verified) AS any_direct_verified,
					$rank_sql AS section_rank,
					ARRAY_AGG(iem_inbound_email_message_id) AS member_ids,
					(ARRAY_AGG(iem_inbound_email_message_id ORDER BY iem_received_time DESC, iem_inbound_email_message_id DESC))[1] AS latest_id
				FROM iem_inbound_email_messages
				WHERE " . implode(' AND ', $where) . "
				GROUP BY $gk";
		if (count($having)) {
			$sql .= ' HAVING ' . implode(' AND ', $having);
		}
		$sql .= " ORDER BY section_rank ASC, latest_time DESC
				LIMIT ? OFFSET ?";

		// Fetch one extra to detect a further page.
		$params[] = $perpage + 1;
		$params[] = $offset;

		$stmt = $db->prepare($sql);
		$stmt->execute($params);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		$has_more = count($rows) > $perpage;
		if ($has_more) {
			$rows = array_slice($rows, 0, $perpage);
		}

		// Batch-decrypt every message on this page in one query (mirrors
		// ModelQueryExecutor::decryptSealedFields()) — bounded to the page's
		// threads, not the whole mailbox.
		$page_ids = array();
		foreach ($rows as $r) {
			foreach ($this->pgIntArray($r['member_ids']) as $mid) {
				$page_ids[] = $mid;
			}
		}
		$latest_ids = array();
		foreach ($rows as $r) {
			$latest_ids[] = intval($r['latest_id']);
		}
		$content = $this->fetchAndDecryptContent(array_unique($page_ids), $latest_ids);
		// Which of this page's messages carry a real attachment, for the list
		// paperclip. Presence only — the manifest itself is a thread-open cost.
		$clipped = $this->messageIdsWithAttachments(array_unique($page_ids));
		// Which custom labels each of this page's messages carries, for the
		// selection's Labels panel (ticked when every selected conversation
		// has the label, mixed when some do). One query for the page.
		$labels_of = $this->labelIdsByMessage(array_unique($page_ids));

		$section_for = array(0 => 'unread', 1 => 'starred', 2 => 'other');
		$any_fortress = false;
		$empty_latest = array('sender' => '', 'subject' => '', 'body_plain' => '', 'body_html' => '', 'recipients' => '');

		// Previews first, for the whole page: the plain part in place, and every
		// HTML-only message through ONE extraction subprocess (received HTML
		// opens in the parser jail — specs/parser_jail.md — and fifty spawns
		// would be fifty times the cost of one). The HTML is passed up to the
		// extractor's own limit: a short prefix of a marketing email is all
		// stylesheet. The plain prefix must clear a
		// preheader padding run (commonly over a thousand characters of
		// entities), or the cleaner sees only padding and a cut mid-entity
		// leaves a fragment as the whole preview.
		$preview = array();
		$html_needed = array();
		foreach ($rows as $i => $r) {
			$latest = $content[intval($r['latest_id'])] ?? $empty_latest;
			$text = MailboxHtmlSanitizer::previewText((string)$latest['body_plain']);
			if ($text === '' && (string)$latest['body_html'] !== '') {
				$html_needed[$i] = (string)$latest['body_html'];
			}
			$preview[$i] = $text;
		}
		foreach (MailboxHtmlSanitizer::toReadableTextMany($html_needed) as $i => $text) {
			$preview[$i] = $text;
		}

		$threads = array();
		foreach ($rows as $i => $r) {
			$rank = intval($r['section_rank']);
			$latest_id = intval($r['latest_id']);
			$latest = $content[$latest_id] ?? $empty_latest;

			$senders = array();
			$has_attachment = false;
			$label_ids = array();
			foreach ($this->pgIntArray($r['member_ids']) as $mid) {
				$s = trim((string)($content[$mid]['sender'] ?? ''));
				if ($s !== '' && !in_array($s, $senders, true)) {
					$senders[] = $s;
				}
				if (isset($clipped[$mid])) {
					$has_attachment = true;
				}
				foreach ($labels_of[$mid] ?? array() as $lid) {
					$label_ids[$lid] = true;
				}
			}

			$threads[] = array(
				'thread_key'   => $r['thread_key'],
				'subject'      => $latest['subject'],
				'senders'      => implode(', ', $senders),
				'sender'       => $latest['sender'],
				// Who the shown message went to, when the member sent it: its To
				// list in stored form, '' otherwise. The reader names them on
				// the row in place of the member's own name.
				'recipients'   => (string)($latest['recipients'] ?? ''),
				'snippet'      => $this->snippetLine($preview[$i]),
				// AI triage (specs/implemented/joinery_ai_email_triage.md): the latest
				// message's one-line AI summary, empty if untriaged. The reader shows
				// this in place of the snippet when present.
				'ai_summary'   => trim((string)($latest['ai_summary'] ?? '')),
				'section'      => $section_for[$rank] ?? 'other',
				'msg_count'    => intval($r['msg_count']),
				'unread_count' => intval($r['unread_count']),
				'any_starred'  => (bool)$this->pgBool($r['any_starred']),
				'any_archived' => (bool)$this->pgBool($r['any_archived']),
				// True when any message in the thread has a real (non-inline)
				// attachment — the list shows a paperclip beside the time.
				'has_attachment' => $has_attachment,
				// The custom labels (ilb_ ids) any message in the thread carries —
				// the same union threadFolderIds() reports for an open thread.
				'label_ids'    => array_map('intval', array_keys($label_ids)),
				// AI security scan (specs/joinery_ai_email_security_scan.md):
				// the highest danger score among the thread's messages, or
				// null if none has been scanned. The list badge is silent
				// below 3 — see the reader JS.
				'danger_score' => $r['danger_score'] !== null ? intval($r['danger_score']) : null,
				// Joinery Direct (docs/joinery_direct.md § The social signal): true
				// when any message in the thread arrived on the direct channel AND
				// its sender is in this recipient's contacts. Applied by the
				// receiver from verified transport plus contact membership, so
				// nothing in a message's content can reproduce it.
				'direct_verified' => (bool)$this->pgBool($r['any_direct_verified']),
				'latest_time'  => $r['latest_time'],
				// The shown message is sealed and no unlock window is open: its
				// subject, sender and snippet are SEALED_PLACEHOLDER. A column
				// that is damaged shows the same words and is not locked.
				'locked'       => !empty($latest['locked']),
				// Placeholder so every thread carries the key; filled below for a
				// Fortress thread.
				'sealed'       => null,
				'latest_id'    => $latest_id,
			);
			// A Fortress thread's newest message (specs/client_custody_mail.md
			// § R4): subject, sender and snippet stay sealed for the reader to
			// open ({key, sealed_scope, sealed_dek, sealed_ad_prefix, iem_sender,
			// iem_subject, iem_snippet}, `pending` for a relay-sealed row not yet
			// parsed); the clear fields are empty and there is no AI summary.
			$last = count($threads) - 1;
			if (isset($latest['sealed'])) {
				$threads[$last]['sealed'] = $latest['sealed'];
				unset($threads[$last]['ai_summary']);
				$any_fortress = true;
			} else {
				unset($threads[$last]['sealed']);
			}
		}

		// The page's previews are content: an all-access viewer listing mailboxes
		// they hold no grant on is written down, one row per mailbox on the page
		// (mail_access_hardening WP1).
		MailboxReadAudit::messages($this->viewer, MailboxReadAudit::SURFACE_LIST, $latest_ids);

		$result = array(
			'threads'  => $threads,
			'has_more' => $has_more,
			'page'     => $page,
		);
		if ($trash) {
			// The window itself, so the Trash view can say what it is (0 = nothing
			// purges) without the client inferring it from absent dates.
			$result['trash_retention_days'] = self::trashRetentionDays();
		}
		if ($search_locked) {
			// The vault-holding mailbox being searched has no open window — the
			// reader prompts to unlock rather than showing an empty result forever.
			$result['search_locked'] = true;
		}
		if ($this->search_indexing !== null) {
			// The search ran, but against an index that does not yet cover the
			// mailbox — the reader says so instead of letting missing results
			// read as missing mail.
			$result['search_indexing'] = $this->search_indexing;
		}
		// End-to-end mail waiting for this viewer's browser to open it lists
		// nowhere (awaitingDeviceSql); the count lets the reader open it now
		// and say it is on its way.
		$fortress_pending = $this->fortressPendingCount();
		if ($fortress_pending > 0) {
			$result['fortress_pending'] = $fortress_pending;
		}
		if ($this->parseKey() !== null) {
			// Relay-sealed mail is waiting for the viewer's open window to parse
			// it (DeferredIngest). The list never parses — one message can wait
			// seconds on the spam scanner — so it lists those rows sealed and
			// says so; the reader starts the background drain at once and
			// refreshes as it lands.
			$result['parsing'] = true;
		}
		if ($searching && !$trash && !$sent && !empty($filters['inbox'])) {
			// The Inbox tab was open but the search covered All Mail (see the
			// scope block above) — the reader shows a one-line note so results
			// beyond the Inbox are explained, not surprising.
			$result['search_scope'] = 'all_mail';
		}
		if ($this->content_locked) {
			// At least one row rendered a sealed placeholder (locked window or a
			// relay-sealed pending-parse row). The reader shows metadata now and turns
			// any content action into a one-tap unlock prompt.
			$result['locked'] = true;
		}
		if ($any_fortress) {
			// Some thread's newest message is end-to-end sealed: only the owner's
			// devices open it. A client that cannot (the native apps, until they
			// hold the mail key) shows that state and hands off to the web reader.
			$result['fortress'] = true;
		}
		return $result;
	}

	/**
	 * Content for a page of threads, resolved through the Sealed Vault raw-row
	 * read hook (docs/sealed_vault.md) — decrypted when sealed and in-window, a
	 * locked placeholder when sealed and locked, plain as-is when never sealed.
	 * Mirrors plugins/joinery_ai/includes/ModelQueryExecutor.php's
	 * decryptSealedFields().
	 *
	 * Only what the list shows is fetched and opened. A thread row shows its
	 * newest message's subject, snippet and AI summary, and the senders of
	 * every message in it — so every id in $ids yields its sender, and only
	 * the ids in $full_ids (the newest per thread) yield the rest. Of a body
	 * only what a preview needs comes back, and the HTML body is fetched only
	 * when the plain part gives no preview. What a page costs does not grow
	 * with the size of the mails on it (previewTextSql()).
	 *
	 * Every entry carries all six keys, so callers never branch on shape.
	 * recipients is the To list of a shown message the member sent (the whole
	 * recipient list where the row kept no To list), and '' on any other row.
	 *
	 * @param int[] $ids       every message id on the page
	 * @param int[] $full_ids  the ids whose subject/body/summary are shown
	 * @return array<int, array{sender:string,subject:string,body_plain:string,body_html:string,ai_summary:string,recipients:string}>
	 */
	private function fetchAndDecryptContent(array $ids, array $full_ids = array()): array {
		$out = array();
		if (!count($ids)) {
			return $out;
		}
		$full = array_flip(array_map('intval', $full_ids));
		$in = implode(',', array_map('intval', $ids));
		$in_full = count($full) ? implode(',', array_keys($full)) : '0';
		$sql = "SELECT iem_inbound_email_message_id, iem_iea_inbound_email_alias_id, iem_direction,
					iem_content_sealed, iem_sealed_key, iem_sealed_owner_user_id, iem_pending_parse,
					iem_key_generation, iem_sender,
					CASE WHEN iem_inbound_email_message_id IN ($in_full) THEN iem_subject END AS iem_subject,
					CASE WHEN iem_inbound_email_message_id IN ($in_full) THEN " . self::previewTextSql('iem_body_plain', self::PREVIEW_PLAIN) . " END AS iem_body_plain,
					COALESCE(octet_length(iem_body_plain), 0) AS plain_bytes,
					-- An AI summary of the member's own sent mail is never shown:
					-- as a thread's preview it reads as the other side replying.
					CASE WHEN iem_inbound_email_message_id IN ($in_full) AND iem_direction = 'inbound'
						THEN iem_ai_summary END AS iem_ai_summary,
					CASE WHEN iem_inbound_email_message_id IN ($in_full) THEN iem_snippet END AS iem_snippet,
					-- Who a shown sent message went to: the list names them, since
					-- its sender is always the member.
					CASE WHEN iem_inbound_email_message_id IN ($in_full) AND iem_direction = 'outbound'
						THEN iem_to END AS iem_to,
					CASE WHEN iem_inbound_email_message_id IN ($in_full) AND iem_direction = 'outbound'
						THEN iem_recipient END AS iem_recipient
				FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id IN ($in)";

		$fields = array('iem_sender' => 'sender', 'iem_subject' => 'subject',
			'iem_body_plain' => 'body_plain', 'iem_ai_summary' => 'ai_summary');
		$html_wanted = array();
		foreach ($this->db()->query($sql, PDO::FETCH_ASSOC) as $row) {
			$mid = intval($row['iem_inbound_email_message_id']);
			$entry = array();
			// A relay-sealed pending-parse row is sealed to the owner and not yet
			// parsed — its content columns are empty. It renders the SAME
			// placeholder as a locked sealed row, never a visible third state.
			$pending = $this->pgBool($row['iem_pending_parse'] ?? false);
			if (InboundEmailMessage::isBrowserSealed($row)) {
				// Fortress (specs/client_custody_mail.md § R4): nothing here opens
				// it. The newest message travels sealed for the reader to open;
				// the others contribute nothing to the senders line.
				$entry = array('sender' => '', 'subject' => '', 'body_plain' => '', 'body_html' => '', 'ai_summary' => '',
					'recipients' => '');
				if (isset($full[$mid])) {
					$entry['sealed'] = InboundEmailMessage::sealedForBrowser($row,
						array('iem_sender', 'iem_subject', 'iem_snippet', 'iem_ai_summary', 'iem_to', 'iem_recipient'));
					if ($pending) {
						$entry['sealed']['pending'] = true;
						if ($this->sealedToNoHeldKey($row)) {
							$entry['sealed']['unopenable'] = true;
						}
					}
					if ($this->sealedForSomeoneElse($row)) {
						$entry['sealed']['foreign'] = true;
					}
				}
				$out[$mid] = $entry;
				continue;
			}
			$locked_before = $this->content_locked;
			$this->content_locked = false;
			$wanted = isset($full[$mid]) ? $fields : array('iem_sender' => 'sender');
			foreach ($fields as $col => $key) {
				if (!isset($wanted[$col])) {
					$entry[$key] = '';
					continue;
				}
				if ($pending) {
					$entry[$key] = self::SEALED_PLACEHOLDER;
					$this->content_locked = true;
					continue;
				}
				if ($col === 'iem_body_plain' && $row[$col] === null && intval($row['plain_bytes']) > 0) {
					$entry[$key] = self::LARGE_PLACEHOLDER;
					continue;
				}
				$entry[$key] = $this->openListColumn($col, $row[$col], $row, $mid);
			}
			$entry['body_plain'] = mb_substr($entry['body_plain'], 0, self::PREVIEW_PLAIN);
			$entry['body_html'] = '';
			if (isset($full[$mid]) && !$pending && MailboxHtmlSanitizer::previewText($entry['body_plain']) === '') {
				$html_wanted[] = $mid;
			}
			// Both columns are NULL unless this is a shown message the member sent.
			$recipients = $this->openListColumn('iem_to', $row['iem_to'], $row, $mid);
			if ($recipients === '') {
				$recipients = $this->openListColumn('iem_recipient', $row['iem_recipient'], $row, $mid);
			}
			// A list that will not open names nobody; the row falls back to its sender.
			$entry['recipients'] = ($recipients === self::SEALED_PLACEHOLDER) ? '' : $recipients;
			$entry['locked'] = $this->content_locked;
			$this->content_locked = $locked_before || $entry['locked'];
			$out[$mid] = $entry;
		}
		if ($html_wanted) {
			$sql = "SELECT iem_inbound_email_message_id, iem_iea_inbound_email_alias_id, iem_direction,
						iem_content_sealed, iem_sealed_key, iem_sealed_owner_user_id, iem_key_generation,
						" . self::previewTextSql('iem_body_html', MailboxHtmlSanitizer::READABLE_INPUT_LIMIT) . " AS iem_body_html,
						COALESCE(octet_length(iem_body_html), 0) AS html_bytes
					FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id IN (" . implode(',', $html_wanted) . ")";
			foreach ($this->db()->query($sql, PDO::FETCH_ASSOC) as $row) {
				$mid = intval($row['iem_inbound_email_message_id']);
				if ($row['iem_body_html'] === null && intval($row['html_bytes']) > 0) {
					$out[$mid]['body_plain'] = self::LARGE_PLACEHOLDER;
					continue;
				}
				$out[$mid]['body_html'] = mb_substr($this->openListColumn('iem_body_html', $row['iem_body_html'], $row, $mid),
					0, MailboxHtmlSanitizer::READABLE_INPUT_LIMIT);
			}
		}
		return $out;
	}

	/**
	 * SQL: as much of a text column as a list preview needs. PostgreSQL knows a
	 * text's stored size without reading it, so a large one costs the page
	 * nothing: of a readable text its first $letters, of a sealed one, which
	 * opens whole or not at all, NULL.
	 */
	private static function previewTextSql(string $col, int $letters): string {
		return "CASE WHEN " . InboundEmailMessage::mailKeySql() . " THEN NULL
				WHEN octet_length($col) <= " . self::PREVIEW_READ_BYTES . " THEN $col
				WHEN iem_content_sealed IS NOT TRUE THEN left($col, $letters) END";
	}

	/**
	 * One list column through the raw-row read hook. A locked vault yields the
	 * placeholder and raises content_locked (the reader's unlock prompt); a
	 * column that will not open — a damaged blob, or one left plaintext under
	 * a sealed flag by a rogue write path — yields the placeholder and a log
	 * line naming the message and column, with content_locked left down: no
	 * unlock fixes a damaged column, and raising it here made a write-path bug
	 * masquerade as a locked vault (specs/bugfix_promoted_sent_row_sealing.md).
	 * One bad row must never take down the whole thread list.
	 */
	private function openListColumn(string $col, $value, array $row, int $mid): string {
		if ($value === null || $value === '') {
			return '';
		}
		try {
			return (string)InboundEmailMessage::decryptSealedFieldStatic($col, $value, $row);
		} catch (VaultLockedException $e) {
			$this->content_locked = true;
			return self::SEALED_PLACEHOLDER;
		} catch (Throwable $e) {
			error_log('MailboxService: could not read ' . $col . ' on message ' . $mid . ': ' . $e->getMessage());
			return self::SEALED_PLACEHOLDER;
		}
	}

	/** Parse a Postgres integer array literal ("{1,2,3}", PDO returns it as a string) to int[]. */
	private function pgIntArray($raw): array {
		$raw = trim((string)$raw, "{}");
		if ($raw === '') {
			return array();
		}
		return array_map('intval', explode(',', $raw));
	}

	/**
	 * One-line preview of the latest message for the list row, from the text
	 * listThreads() prepared: the plain body cleaned through
	 * MailboxHtmlSanitizer::previewText() — a received plain part is generated
	 * from the sender's HTML often enough to carry literal entities and
	 * invisible preheader padding, and a part that was NOTHING but padding
	 * cleans to '' so the HTML preview takes over instead of an empty line —
	 * or, for an HTML-only message, MailboxHtmlSanitizer::toReadableText(),
	 * which parses rather than pattern-matches so a sender's embedded
	 * stylesheet cannot surface as the preview. Whitespace is collapsed and
	 * the result trimmed to a short, single line.
	 */
	private function snippetLine(string $text): string {
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		if (function_exists('mb_strimwidth')) {
			return mb_strimwidth($text, 0, 160, '…', 'UTF-8');
		}
		return strlen($text) > 160 ? substr($text, 0, 159) . '…' : $text;
	}

	/**
	 * The viewer's open-window key when relay-sealed mail of theirs is waiting
	 * to be parsed (DeferredIngest), else null. Only the viewer's own backlog:
	 * the window that parses a row is its owner's, keyed to their browser
	 * session. Cheap when there is nothing waiting (one indexed LIMIT 1, no
	 * vault read); never throws into the caller.
	 */
	/** How many relay-sealed end-to-end rows the viewer's own browser still has to open. */
	private function fortressPendingCount(): int {
		$viewer_id = intval($this->viewer->getUserId());
		if ($viewer_id <= 0) {
			return 0;
		}
		try {
			return MailboxFortressParse::pendingCount($viewer_id);
		} catch (\Throwable $e) {
			error_log('MailboxService: end-to-end waiting count failed for user ' . $viewer_id . ': ' . $e->getMessage());
			return 0;
		}
	}

	private function parseKey(): ?VaultKey {
		$viewer_id = intval($this->viewer->getUserId());
		if ($viewer_id <= 0) {
			return null;
		}
		try {
			if (!DeferredIngest::hasWork($viewer_id)) {
				return null;
			}
			return VaultUnlock::secretKey($viewer_id);
		} catch (\Throwable $e) {
			error_log('MailboxService: relay backlog check failed for user ' . $viewer_id . ': ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * All in-scope messages in a thread, chronological, each with read/star
	 * flags AND its plain/HTML body (rendered client-side in a sandboxed iframe).
	 * Empty if the thread is outside scope.
	 *
	 * The bodies come from the newest message back, as many as one answer carries
	 * (textsLeftOut()). A message whose bodies stayed behind says so in its plain
	 * body, and carries text_left_out: {size_bytes, alone}. alone means that it is
	 * shown when it is asked for by itself ($only).
	 *
	 * @param int $only  one message of the thread, 0 for all of them
	 * @return array[]  message rows
	 */
	public function getThread(?int $aliasId, string $thread_key, bool $trashed = false, int $only = 0): array {
		$this->content_locked = false;
		$ids = $this->messageIdsInThread($aliasId, $thread_key, $trashed);
		if ($only > 0) {
			$ids = array_values(array_intersect(array_map('intval', $ids), array($only)));
		}
		if (!count($ids)) {
			return array();
		}
		// A relay-sealed message the viewer's open window has not parsed yet is
		// parsed now, only this thread's: the list shows such a row sealed while
		// the background drain works, and opening it must show the mail, not a
		// placeholder. Never throws into the read.
		$key = $this->parseKey();
		if ($key !== null) {
			try {
				$pending = DeferredIngest::pendingAmong(intval($this->viewer->getUserId()), $ids);
				if ($pending) {
					DeferredIngest::parseMessages(intval($this->viewer->getUserId()), $key, $pending);
				}
			} catch (\Throwable $e) {
				error_log('MailboxService: parse on open failed for thread ' . $thread_key . ': ' . $e->getMessage());
			}
		}
		$in = implode(',', array_map('intval', $ids));
		$db = $this->db();
		$left_out = $this->textsLeftOut($ids);
		$sql = "SELECT " . self::threadColumnsSql(array_keys($left_out), $only > 0 ? self::MESSAGE_TEXT_BYTES : self::LIST_BYTES) . "
				FROM iem_inbound_email_messages
				WHERE iem_inbound_email_message_id IN ($in)
				ORDER BY iem_received_time ASC, iem_inbound_email_message_id ASC";

		// Scope decided, content about to leave: an all-access viewer opening a
		// thread they hold no grant on is written down (mail_access_hardening WP1).
		MailboxReadAudit::messages($this->viewer, MailboxReadAudit::SURFACE_THREAD, $ids);

		// Per-message attachment list for the reader (non-inline parts only — inline
		// cid: parts belong to the HTML body). One query for the whole thread.
		$att_by_msg = $this->attachmentsForMessages($ids);

		$out = array();
		foreach ($db->query($sql, PDO::FETCH_ASSOC) as $r) {
			$mid = intval($r['iem_inbound_email_message_id']);
			if (InboundEmailMessage::isBrowserSealed($r)) {
				$out[] = self::withTextLeftOut($this->fortressThreadMessage($r), $left_out[$mid] ?? 0);
				continue;
			}
			$locked_before = $this->content_locked;
			$this->content_locked = false;
			$decrypted = $this->decryptThreadRow($r);
			$lists = $this->addressListsFor($r, $decrypted);
			$locked = $this->content_locked;
			$this->content_locked = $locked_before || $locked;
			$out[] = self::withTextLeftOut(array(
				'id'                => intval($r['iem_inbound_email_message_id']),
				'alias_id'          => $r['iem_iea_inbound_email_alias_id'] !== null
										? intval($r['iem_iea_inbound_email_alias_id']) : null,
				'sender'            => $decrypted['iem_sender'],
				'recipient'         => $decrypted['iem_recipient'],
				// Bcc: real content only on an outbound (Sent) row; the reader shows a
				// separate "Bcc:" line when present. Its own sealed column, so it never
				// leaks into iem_recipient / a reply-all.
				'bcc'               => $decrypted['iem_bcc'],
				// The To and Cc lists as the message carried them, every direction
				// (iem_to / iem_cc): what the reader shows and Reply All draws
				// from. '' when the message carried none.
				'to'                => $lists['to'],
				'cc'                => $lists['cc'],
				// Where the sender asked replies to go (iem_reply_to): Reply sends
				// there. '' when the message named none.
				'reply_to'          => $lists['reply_to'],
				'subject'           => $decrypted['iem_subject'],
				'received_time'     => $r['iem_received_time'],
				'is_read'           => (bool)$this->pgBool($r['iem_is_read']),
				'is_starred'        => (bool)$this->pgBool($r['iem_is_starred']),
				'read_time'         => $r['iem_read_time'],
				'dkim_result'       => $r['iem_dkim_result'],
				'spf_result'        => $r['iem_spf_result'],
				'dmarc_result'      => $r['iem_dmarc_result'],
				'auth_source'       => $r['iem_auth_source'],
				// Plain-language authentication readout, resolved server-side so the
				// web reader and every native/API consumer say the same thing — and
				// so no client keeps its own list of which sources count as verified.
				'auth'              => InboundEmailMessage::authReadout(
										$r['iem_auth_source'], $r['iem_spf_result'],
										$r['iem_dkim_result'], $r['iem_dmarc_result'],
										InboundEmailMessage::authOrigin($r['iem_transport'] ?? null,
											$r['iem_mir_mail_import_run_id'], $r['iem_iia_inbound_imap_account_id'])),
				// Content-spam score (specs/inbound_email_content_spam_filtering.md):
				// display only, NULL when none reported. Never drives disposition.
				'spam_score'        => ($r['iem_spam_score'] !== null) ? (float)$r['iem_spam_score'] : null,
				// Which step of the verdict order decided, in the words the timeline
				// uses (spam_learning_in_core.md § Explaining a verdict).
				'spam_reason_text'  => InboundEmailMessage::spamReasonText($r['iem_spam_reason'] ?? null,
										$r['iem_spam_verdict'] ?? null, $r['iem_spam_score'], $r['iem_spam_meta'] ?? null),
				// Why this message would be filed as spam by the AUTH rule, asked of
				// the row's own stored verdicts (specs/mailbox_contact_spam_bypass.md).
				// The reader shows the "allow this sender" offer only for 'auth',
				// because that is the one filing a contact entry cannot lift: the
				// From is unattested, so trusting it has to be a deliberate act.
				'spam_auth_rule'    => InboundEmailMessage::authRuleSaysSpam(array(
										'spf'          => (string)$r['iem_spf_result'],
										'dkim'         => (string)$r['iem_dkim_result'],
										'dmarc'        => (string)$r['iem_dmarc_result'],
										'dmarc_policy' => (string)($r['iem_dmarc_policy'] ?? ''))),
				// The From domain disowned it (DMARC fail under an enforcing policy): no
				// allow rule lifts it, so the reader explains instead of offering one.
				'spam_disowned'     => InboundEmailMessage::rowSenderDomainDisowns($r),
				// How the message reached the box, and whether it earned the
				// verified-direct mark. The mark asserts exactly two things: the
				// sending instance was cryptographically verified, and the sender
				// is in this recipient's contacts. Never "trusted human".
				'transport'         => (string)($r['iem_transport'] ?? ''),
				'direct_verified'   => (bool)$this->pgBool($r['iem_direct_verified']),
				'size_bytes'        => intval($r['iem_size_bytes']),
				'message_id_header' => $r['iem_message_id_header'],
				'direction'         => $r['iem_direction'] ?: 'inbound',
				// Sealed, and no unlock window is open: every content field is
				// SEALED_PLACEHOLDER (a damaged column alone is not `locked`).
				'locked'            => $locked,
				'body_plain'        => $decrypted['iem_body_plain'],
				'body_html'         => $decrypted['iem_body_html'],
				// AI security scan (specs/joinery_ai_email_security_scan.md):
				// null score/scan = not yet scanned by any recipe.
				'ai_danger_score'   => ($r['iem_ai_danger_score'] !== null) ? intval($r['iem_ai_danger_score']) : null,
				// Sealed on a protected row, so it goes through the decrypted map
				// like the body does — never straight off $r.
				'ai_scan'           => self::decodeScan($decrypted['iem_ai_scan']),
				'ai_scan_time'      => $r['iem_ai_scan_time'],
				// AI triage (specs/implemented/joinery_ai_email_triage.md): carried for
				// native/API consumers. The web thread view does not render it — the
				// full body is already on screen, so a summary of it is noise there.
				'ai_summary'        => $decrypted['iem_ai_summary'],
				// Where "the original" of this message can come from — drives the
				// reader's Show original / Download .eml items
				// (specs/mailbox_show_original_coverage.md). 'stored' and 'imap'
				// are the true RFC822 bytes (stored, or fetched live from the
				// source mailbox); 'headers' is a lean record whose retained
				// header block supports a labeled reconstruction (no .eml);
				// 'none' hides both items rather than offering dead ends.
				'original_source'   => $this->originalSource($r),
				// The source server no longer holds this message anywhere a
				// tracked folder can find it. The message is kept here; parts
				// that were never saved here can no longer be fetched
				// (specs/implemented/imap_client_hardening.md F15).
				'source_gone'       => $r['iem_source_gone_time'] !== null,
				'attachments'       => $att_by_msg[$mid] ?? array(),
			), $left_out[$mid] ?? 0);
		}
		return $out;
	}

	/**
	 * The messages whose texts do not fit into one answer, with their size: a
	 * message over MESSAGE_TEXT_BYTES, and from the newest back every one after
	 * the answer is full. Its texts are its bodies, its address lists and its
	 * sealed list of attachments. The sizes are asked before any text is read.
	 *
	 * @param int[] $ids
	 * @return array<int,int> message id => bytes
	 */
	private function textsLeftOut(array $ids): array {
		$left = array();
		$used = 0;
		$sql = "SELECT iem_inbound_email_message_id AS id,
					COALESCE(octet_length(iem_body_plain), 0) + COALESCE(octet_length(iem_body_html), 0)
						+ COALESCE(octet_length(iem_to), 0) + COALESCE(octet_length(iem_cc), 0)
						+ COALESCE(octet_length(iem_reply_to), 0) + COALESCE(octet_length(iem_bcc), 0)
						+ COALESCE(octet_length(iem_attachment_manifest), 0) AS texts,
					LEAST(COALESCE(octet_length(iem_raw_headers), 0), " . self::HEADER_BLOCK_BYTES . ") AS headers
				FROM iem_inbound_email_messages
				WHERE iem_inbound_email_message_id IN (" . implode(',', array_map('intval', $ids)) . ")
				ORDER BY iem_received_time DESC, iem_inbound_email_message_id DESC";
		foreach ($this->db()->query($sql, PDO::FETCH_ASSOC) as $row) {
			$bytes = intval($row['texts']) + intval($row['headers']);
			if (intval($row['texts']) > self::MESSAGE_TEXT_BYTES || $used + $bytes > self::THREAD_TEXT_BYTES) {
				$left[intval($row['id'])] = intval($row['texts']);
				continue;
			}
			$used += $bytes;
		}
		return $left;
	}

	/** A thread message whose texts stayed behind says so where its text would be. */
	private static function withTextLeftOut(array $message, int $bytes): array {
		if ($bytes <= 0) {
			return $message;
		}
		$alone = $bytes <= self::MESSAGE_TEXT_BYTES;
		$size = round($bytes / 1048576) . ' MB';
		$message['text_left_out'] = array('size_bytes' => $bytes, 'alone' => $alone);
		if (!$alone) {
			$message['body_plain'] = 'This message is too large to show (' . $size . ').';
		} elseif ($bytes >= 1048576) {
			$message['body_plain'] = 'This message is large (' . $size . ') and is not shown with the rest of the conversation.';
		} else {
			$message['body_plain'] = 'This conversation is long, so this message is not shown with the rest of it.';
		}
		return $message;
	}

	/**
	 * The columns a thread payload is built from (getThread, fortressExportMessages).
	 *
	 * @param int[] $without_texts  messages whose bodies and header block stay behind,
	 *                              and each list of theirs longer than $list_bytes
	 */
	private static function threadColumnsSql(array $without_texts = array(), int $list_bytes = self::LIST_BYTES): string {
		$with = "iem_inbound_email_message_id NOT IN (" . implode(',', array_merge(array(0), array_map('intval', $without_texts))) . ")";
		$header_fits = "$with AND octet_length(iem_raw_headers) <= " . self::HEADER_BLOCK_BYTES;
		$lists = '';
		foreach (array('iem_bcc', 'iem_to', 'iem_cc', 'iem_reply_to', 'iem_attachment_manifest') as $column) {
			$lists .= "CASE WHEN $with OR octet_length($column) <= $list_bytes THEN $column END AS $column, ";
		}
		return "iem_inbound_email_message_id, iem_iea_inbound_email_alias_id,
					iem_sender, iem_recipient, $lists iem_subject, iem_received_time,
					iem_is_read, iem_is_starred, iem_read_time, iem_dkim_result,
					iem_spf_result, iem_dmarc_result, iem_dmarc_policy, iem_auth_source, iem_spam_score,
					iem_spam_verdict, iem_spam_reason, iem_spam_meta,
					iem_mir_mail_import_run_id, iem_iia_inbound_imap_account_id,
					iem_size_bytes, iem_message_id_header, iem_direction,
					CASE WHEN $with THEN iem_body_plain END AS iem_body_plain,
					CASE WHEN $with THEN iem_body_html END AS iem_body_html, iem_content_sealed, iem_sealed_key,
					iem_sealed_owner_user_id, iem_pending_parse, iem_key_generation, iem_ai_danger_score, iem_ai_scan, iem_ai_scan_time,
					iem_ai_summary, iem_transport, iem_direct_verified,
					iem_raw_storage_driver, iem_raw_storage_key, iem_source_gone_time,
					(COALESCE(octet_length(iem_raw_message), 0) > 0) AS iem_has_inline_raw,
					(COALESCE(octet_length(iem_raw_headers), 0) > 0) AS iem_has_raw_headers,
					CASE WHEN ((iem_to IS NULL AND iem_cc IS NULL) OR iem_reply_to IS NULL) AND $header_fits THEN iem_raw_headers END AS iem_raw_headers_for_lists,
					CASE WHEN " . InboundEmailMessage::mailKeySql() . " AND $header_fits THEN iem_raw_headers END AS iem_raw_headers";
	}

	/**
	 * Fortress rows for a mailbox export (MailExport::fortressPage), in the
	 * thread payload's shape (fortressThreadMessage) so the owner's browser
	 * opens them exactly as the reader does. Only rows this viewer may read
	 * and that are sealed to a browser key; ids in, in id order.
	 */
	public function fortressExportMessages(array $ids): array {
		$ids = array_values(array_filter(array_map('intval', $ids), function ($id) { return $id > 0; }));
		$aliases = array_map('intval', $this->viewer->accessibleAliasIds());
		if (!$ids || !$aliases) {
			return array();
		}
		$sql = "SELECT " . self::threadColumnsSql() . "
				FROM iem_inbound_email_messages
				WHERE iem_inbound_email_message_id IN (" . implode(',', $ids) . ")
				  AND iem_iea_inbound_email_alias_id IN (" . implode(',', $aliases) . ")
				ORDER BY iem_inbound_email_message_id ASC";
		$out = array();
		foreach ($this->db()->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
			if (InboundEmailMessage::isBrowserSealed($r)) {
				$out[] = $this->fortressThreadMessage($r);
			}
		}
		return $out;
	}

	/**
	 * A Fortress message for the thread payload (specs/client_custody_mail.md
	 * § R4): the routing metadata and flags a Private message carries, content
	 * fields empty, and `sealed` holding the sealed columns as stored for the
	 * owner's browser to open — {key, sealed_scope, sealed_dek,
	 * sealed_ad_prefix, iem_sender, iem_subject, iem_body_plain, iem_body_html,
	 * iem_to, iem_cc, iem_attachment_manifest, and iem_recipient / iem_bcc on
	 * a composed row}. `attachments` lists every part, inline ones included,
	 * by id, MIME part, size and inline flag only: the names are in the sealed
	 * manifest. `fortress` marks it for clients that cannot open it.
	 */
	/**
	 * A Fortress row sealed to another person's key: an all-access viewer
	 * reading someone else's mailbox. No unlock of theirs opens it, so the
	 * reader says whose devices can, rather than asking them to unlock.
	 */
	/**
	 * A relay-sealed row stored though no vault holding its mailbox has the key
	 * it was sealed to (InboundEmailMessage::RELAY_UNOPENABLE_GENERATION): no
	 * device can open it, and the reader says so instead of "waiting".
	 */
	private function sealedToNoHeldKey(array $row): bool {
		return array_key_exists('iem_key_generation', $row)
			&& intval($row['iem_key_generation']) === InboundEmailMessage::RELAY_UNOPENABLE_GENERATION;
	}

	private function sealedForSomeoneElse(array $row): bool {
		return intval($row['iem_sealed_owner_user_id'] ?? 0) !== intval($this->viewer->getUserId());
	}

	private function fortressThreadMessage(array $r): array {
		$mid = intval($r['iem_inbound_email_message_id']);
		$direction = $r['iem_direction'] ?: 'inbound';
		$pending = (bool)$this->pgBool($r['iem_pending_parse'] ?? false);
		// The AI verdicts the owner's browser sealed, and the header block its
		// digest reads, travel sealed too (specs/fortress_mail_device_ai.md § R4).
		$sealed = InboundEmailMessage::sealedForBrowser($r, array('iem_sender', 'iem_subject', 'iem_body_plain',
			'iem_body_html', 'iem_to', 'iem_cc', 'iem_reply_to', 'iem_recipient', 'iem_bcc', 'iem_attachment_manifest',
			'iem_ai_summary', 'iem_ai_scan', 'iem_raw_headers'));
		if ($pending) {
			$sealed['pending'] = true;
			if ($this->sealedToNoHeldKey($r)) {
				$sealed['unopenable'] = true;
			}
		}
		if ($this->sealedForSomeoneElse($r)) {
			$sealed['foreign'] = true;
		}
		return array(
			'id'                => $mid,
			'alias_id'          => $r['iem_iea_inbound_email_alias_id'] !== null
									? intval($r['iem_iea_inbound_email_alias_id']) : null,
			'sender'            => '',
			// An inbound row's recipient is the routing address, stored in the clear.
			'recipient'         => InboundEmailMessage::isComposedDirection($direction) ? '' : (string)$r['iem_recipient'],
			'bcc'               => '',
			'to'                => '',
			'cc'                => '',
			'subject'           => '',
			'received_time'     => $r['iem_received_time'],
			'is_read'           => (bool)$this->pgBool($r['iem_is_read']),
			'is_starred'        => (bool)$this->pgBool($r['iem_is_starred']),
			'read_time'         => $r['iem_read_time'],
			'dkim_result'       => $r['iem_dkim_result'],
			'spf_result'        => $r['iem_spf_result'],
			'dmarc_result'      => $r['iem_dmarc_result'],
			'auth_source'       => $r['iem_auth_source'],
			'auth'              => InboundEmailMessage::authReadout(
									$r['iem_auth_source'], $r['iem_spf_result'],
									$r['iem_dkim_result'], $r['iem_dmarc_result'],
									InboundEmailMessage::authOrigin($r['iem_transport'] ?? null,
										$r['iem_mir_mail_import_run_id'] ?? null, $r['iem_iia_inbound_imap_account_id'] ?? null)),
			'spam_score'        => ($r['iem_spam_score'] !== null) ? (float)$r['iem_spam_score'] : null,
			'spam_reason_text'  => InboundEmailMessage::spamReasonText($r['iem_spam_reason'] ?? null,
									$r['iem_spam_verdict'] ?? null, $r['iem_spam_score'], $r['iem_spam_meta'] ?? null),
			'spam_auth_rule'    => InboundEmailMessage::authRuleSaysSpam(array(
									'spf'          => (string)$r['iem_spf_result'],
									'dkim'         => (string)$r['iem_dkim_result'],
									'dmarc'        => (string)$r['iem_dmarc_result'],
									'dmarc_policy' => (string)($r['iem_dmarc_policy'] ?? ''))),
			// The From domain disowned it (DMARC fail under an enforcing policy): no
			// allow rule lifts it, so the reader explains instead of offering one.
			'spam_disowned'     => InboundEmailMessage::rowSenderDomainDisowns($r),
			'transport'         => (string)($r['iem_transport'] ?? ''),
			'direct_verified'   => (bool)$this->pgBool($r['iem_direct_verified']),
			'size_bytes'        => intval($r['iem_size_bytes']),
			'message_id_header' => $r['iem_message_id_header'],
			'direction'         => $direction,
			'body_plain'        => '',
			'body_html'         => '',
			// The score and scan time are clear metadata, as on a Private row;
			// the scan itself is sealed and opened in the browser.
			'ai_danger_score'   => ($r['iem_ai_danger_score'] !== null) ? intval($r['iem_ai_danger_score']) : null,
			'ai_scan'           => null,
			'ai_scan_time'      => $r['iem_ai_scan_time'],
			'ai_summary'        => '',
			// No raw is kept for a Fortress row, and its header block is sealed.
			'original_source'   => 'none',
			'source_gone'       => false,
			'attachments'       => $this->fortressAttachments($mid),
			'sealed'            => $sealed,
			'fortress'          => true,
		);
	}

	/**
	 * A Fortress message's parts for the reader: id, MIME part, size, inline
	 * flag. The browser names them from the sealed manifest and fetches the
	 * ciphertext by id; `url` is null because there is no URL a sessionless
	 * client could use — it holds no key to open the bytes with.
	 */
	private function fortressAttachments(int $message_id): array {
		$q = $this->db()->prepare("SELECT ima_inbound_message_attachment_id, ima_mime_part, ima_size_bytes, ima_is_inline
			FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ?
			ORDER BY ima_inbound_message_attachment_id ASC");
		$q->execute(array($message_id));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $a) {
			$out[] = array(
				'id'         => intval($a['ima_inbound_message_attachment_id']),
				'mime_part'  => (string)$a['ima_mime_part'],
				'size_bytes' => intval($a['ima_size_bytes']),
				'inline'     => (bool)$this->pgBool($a['ima_is_inline']),
				'url'        => null,
			);
		}
		return $out;
	}

	/**
	 * Does this row have a whole RFC822 original to export? Reads the storage
	 * descriptor (see InboundEmailMessage's header): 'remote' rows never have
	 * one, file/object-backed rows have one when they carry a key, and an
	 * 'inline' row has one when the column is non-empty. Says nothing about
	 * whether a sealed one can be opened right now — that is the vault's answer,
	 * given when the export is actually asked for.
	 */
	private function hasStoredOriginal(array $row): bool {
		$driver = (string)($row['iem_raw_storage_driver'] ?? '') ?: 'inline';
		if ($driver === 'remote') {
			return false;
		}
		if ($driver === 'local' || $driver === 'cloud') {
			return trim((string)($row['iem_raw_storage_key'] ?? '')) !== '';
		}
		return (bool)$this->pgBool($row['iem_has_inline_raw'] ?? false);
	}

	/**
	 * Where "the original" of this row can come from
	 * (specs/mailbox_show_original_coverage.md) — the thread payload's
	 * original_source. Mirrors mailbox_resolve_original()'s dispatch so the
	 * menu never offers what the endpoint would refuse:
	 *   'stored'  — a whole raw is stored here (hasStoredOriginal)
	 *   'imap'    — reference-backed with its source account still connected;
	 *               fetched live when asked for
	 *   'headers' — a lean record that retained its wire header block; Show
	 *               original renders a labeled reconstruction, no .eml
	 *   'none'    — nothing to offer (rows from before header retention)
	 */
	private function originalSource(array $row): string {
		if ($this->hasStoredOriginal($row)) {
			return 'stored';
		}
		$driver = (string)($row['iem_raw_storage_driver'] ?? '') ?: 'inline';
		if ($driver === 'remote') {
			return (intval($row['iem_iia_inbound_imap_account_id'] ?? 0) > 0
				&& ($row['iem_source_gone_time'] ?? null) === null) ? 'imap' : 'none';
		}
		return $this->pgBool($row['iem_has_raw_headers'] ?? false) ? 'headers' : 'none';
	}

	/**
	 * Decrypt a getThread() row's sealed fields (docs/sealed_vault.md raw-row
	 * hook) — sender/subject/body_plain/body_html/ai_summary always; recipient only for an
	 * outbound row (InboundEmailMessage's $sealed_fields / decryptSealedFieldStatic
	 * apply the same direction check). A locked vault becomes a placeholder per
	 * field, never a thrown error into the reader.
	 *
	 * @return array<string,string> the same column names, decrypted (or unchanged)
	 */
	/**
	 * A message's To / Cc / Reply-To lists for the reader. The stored columns
	 * when the row has them; what a row lacks (stored before the column existed,
	 * or a message that carried no Reply-To) is answered from its retained wire
	 * header block (parsed in memory, never written back — a page view writes
	 * nothing), and a row with neither says ''. A locked sealed column renders
	 * the same placeholder as every other locked content field; a locked
	 * Reply-To is '' (Reply falls back to the sender, never to a placeholder).
	 *
	 * @return array{to:string,cc:string,reply_to:string}
	 */
	private function addressListsFor(array $row, array $decrypted): array {
		$lists = array('to' => (string)($decrypted['iem_to'] ?? ''), 'cc' => (string)($decrypted['iem_cc'] ?? ''),
			'reply_to' => (string)($decrypted['iem_reply_to'] ?? ''));
		if ($lists['reply_to'] === self::SEALED_PLACEHOLDER) {
			$lists['reply_to'] = '';
		}
		$need_lists = ($lists['to'] === '' && $lists['cc'] === '');
		$need_reply_to = ($lists['reply_to'] === '');
		if (!$need_lists && !$need_reply_to) {
			return $lists;
		}
		$block = $row['iem_raw_headers_for_lists'] ?? null;
		if (!is_string($block) || $block === '') {
			return $lists;
		}
		try {
			$block = InboundEmailMessage::decryptSealedFieldStatic('iem_raw_headers', $block, $row);
		} catch (VaultLockedException $e) {
			$this->content_locked = true;
			if ($need_lists) {
				$lists['to'] = self::SEALED_PLACEHOLDER;
				$lists['cc'] = self::SEALED_PLACEHOLDER;
			}
			return $lists;
		} catch (Throwable $e) {
			return $lists;
		}
		$found = MailAddressList::fromHeaderBlock((string)$block);
		if ($need_lists) {
			$lists['to'] = $found['to'];
			$lists['cc'] = $found['cc'];
		}
		if ($need_reply_to) {
			$lists['reply_to'] = $found['reply_to'];
		}
		return $lists;
	}

	private function decryptThreadRow(array $row): array {
		$fields = array('iem_sender', 'iem_recipient', 'iem_bcc', 'iem_subject', 'iem_body_plain', 'iem_body_html', 'iem_ai_summary', 'iem_ai_scan');
		// iem_to / iem_cc are read by getThread only; a caller that did not select
		// them (allowSender) gets no key for them rather than a warning.
		foreach (array('iem_to', 'iem_cc', 'iem_reply_to') as $col) {
			if (array_key_exists($col, $row)) {
				$fields[] = $col;
			}
		}
		// A relay-sealed pending-parse row is sealed to the owner and not yet parsed —
		// its content columns are empty. Recipient stays cleartext metadata; the
		// content fields render the same placeholder as a locked sealed row.
		$pending = $this->pgBool($row['iem_pending_parse'] ?? false);
		$content_fields = array('iem_sender' => true, 'iem_subject' => true,
			'iem_body_plain' => true, 'iem_body_html' => true, 'iem_ai_summary' => true,
			'iem_ai_scan' => true);
		$out = array();
		foreach ($fields as $col) {
			if ($pending && isset($content_fields[$col])) {
				$out[$col] = self::SEALED_PLACEHOLDER;
				$this->content_locked = true;
				continue;
			}
			$value = $row[$col];
			if ($value !== null && $value !== '') {
				try {
					$value = InboundEmailMessage::decryptSealedFieldStatic($col, $value, $row);
				} catch (VaultLockedException $e) {
					$value = self::SEALED_PLACEHOLDER;
					$this->content_locked = true;
				} catch (Throwable $e) {
					// A column that will not open — a damaged blob, or one left
					// plaintext under a sealed flag by a rogue write path. The
					// thread list already survives this per column
					// (fetchAndDecryptContent); opening the conversation has to as
					// well, or one bad column makes the whole thread unreadable
					// while the row beside it renders fine. Renders as unreadable
					// and says so in the log, naming the message and column.
					// content_locked stays down: it drives the reader's "unlock
					// your vault" banner, and no unlock fixes a damaged column
					// (specs/bugfix_promoted_sent_row_sealing.md).
					error_log('MailboxService: could not read ' . $col . ' on message '
						. intval($row['iem_inbound_email_message_id'] ?? 0) . ': ' . $e->getMessage());
					$value = self::SEALED_PLACEHOLDER;
				}
			}
			$out[$col] = (string)$value;
		}
		return $out;
	}

	/**
	 * The largest attachment the text preview reads, in bytes (the
	 * mailbox_preview_max_bytes setting, 15 MiB when unset): refused before a
	 * byte is fetched on the server, and before a byte is read in the browser.
	 */
	public static function previewMaxBytes(): int {
		$v = intval(Globalvars::get_instance()->get_setting('mailbox_preview_max_bytes'));
		return $v > 0 ? $v : FilePreview::MAX_BYTES;
	}

	/**
	 * The non-inline attachment manifest for a set of messages, grouped by message
	 * id — what the reader lists below each message. Each entry carries what a
	 * download chip needs: the manifest id (the download endpoint's key), filename,
	 * content type, size, and which kind of preview (if any) to offer.
	 * Inline (cid:) parts are excluded (they belong to the HTML body). Bytes are
	 * never loaded here — the chip links to the gated per-attachment download
	 * endpoint.
	 *
	 * @param int[] $message_ids
	 * @return array<int, array<int, array>>  message_id => [ {id, filename, content_type, size_bytes, preview_kind}, ... ]
	 */
	private function attachmentsForMessages(array $message_ids): array {
		if (!count($message_ids)) {
			return array();
		}
		$in = implode(',', array_map('intval', $message_ids));
		$db = $this->db();
		$sql = "SELECT ima_inbound_message_attachment_id, ima_iem_inbound_email_message_id,
					ima_filename, ima_content_type, ima_size_bytes
				FROM ima_inbound_message_attachments
				WHERE ima_iem_inbound_email_message_id IN ($in) AND ima_is_inline = false
				ORDER BY ima_inbound_message_attachment_id ASC";
		$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

		$by_msg = array();
		foreach ($rows as $r) {
			$mid = intval($r['ima_iem_inbound_email_message_id']);
			$filename = $r['ima_filename'] ?: 'attachment';
			$declared = $r['ima_content_type'] ?: 'application/octet-stream';
			$by_msg[$mid][] = array(
				'id'           => intval($r['ima_inbound_message_attachment_id']),
				'filename'     => $filename,
				'content_type' => $declared,
				'size_bytes'   => intval($r['ima_size_bytes']),
				// What the Preview button offers, if anything: 'text', 'image',
				// or null.
				'preview_kind' => FilePreview::kindFor($declared, $filename),
			);
		}
		return $by_msg;
	}

	/**
	 * Which of the given messages carry at least one real attachment, as a set
	 * keyed by message id. Same rule as attachmentsForMessages() — inline (cid:)
	 * parts belong to the HTML body and are not attachments a reader would look
	 * for. Ids only: the thread list needs to know whether to draw a paperclip,
	 * not what the files are.
	 *
	 * @param int[] $message_ids
	 * @return array<int, true>
	 */
	private function messageIdsWithAttachments(array $message_ids): array {
		if (!count($message_ids)) {
			return array();
		}
		$in = implode(',', array_map('intval', $message_ids));
		$sql = "SELECT DISTINCT ima_iem_inbound_email_message_id AS mid
				FROM ima_inbound_message_attachments
				WHERE ima_iem_inbound_email_message_id IN ($in) AND ima_is_inline = false";
		$out = array();
		foreach ($this->db()->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$out[intval($r['mid'])] = true;
		}
		return $out;
	}

	/**
	 * The custom-label ids each of these messages currently carries
	 * (present_local), keyed by message id; a message with no label has no entry.
	 * @return array<int, int[]>
	 */
	private function labelIdsByMessage(array $message_ids): array {
		if (!count($message_ids)) {
			return array();
		}
		$in = implode(',', array_map('intval', $message_ids));
		$sql = "SELECT ilm_iem_inbound_email_message_id AS mid, ilm_ilb_inbound_email_label_id AS lid
				FROM ilm_inbound_label_members
				WHERE ilm_iem_inbound_email_message_id IN ($in) AND ilm_present_local = true";
		$out = array();
		foreach ($this->db()->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$out[intval($r['mid'])][] = intval($r['lid']);
		}
		return $out;
	}

	/**
	 * Enrich a getThread() payload for sessionless clients (the native mail
	 * screens): every file-backed attachment gains a short-lived signed
	 * download URL ('url', absolute), and each HTML body has its cid:
	 * references rewritten via resolveInlineImages(). Minting is the
	 * authorization statement — this runs only on a payload getThread()
	 * already scope-checked. Attachments whose bytes are not a private File
	 * (IMAP on-demand / raw-section parts) get url=null; they stream only
	 * through the sessioned member endpoint.
	 *
	 * @param array $messages getThread() rows
	 * @param int   $ttl_seconds Signed-URL lifetime
	 * @return array The same rows, enriched
	 */
	public function withSignedTransport(array $messages, int $ttl_seconds = 900): array {
		$messages = self::resolveInlineImages($messages, $ttl_seconds);

		$ids = array();
		$fortress_ids = array();
		foreach ($messages as $m) {
			if (empty($m['fortress'])) {
				$ids[] = intval($m['id']);
			} else {
				$fortress_ids[] = intval($m['id']);
			}
		}
		require_once(PathHelper::getIncludePath('data/files_class.php'));
		// A Fortress message's parts, inline ones included, get a plain signed
		// URL to their stored ciphertext: the app that holds the key opens the
		// bytes and resolves the body's cid: references itself. No serve grant —
		// the server has nothing to open (specs/fortress_mobile_apps.md § R4).
		$messages = $this->withFortressPartUrls($messages, $fortress_ids, $ttl_seconds);
		if (!count($ids)) {
			return $messages;
		}

		// getThread()'s manifest lists non-inline parts only; inline parts ride
		// inside the body, rewritten by resolveInlineImages() above.
		$in = implode(',', array_map('intval', $ids));
		$sql = "SELECT ima_inbound_message_attachment_id, ima_fil_file_id, ima_is_sealed,
					ima_iem_inbound_email_message_id
				FROM ima_inbound_message_attachments
				WHERE ima_iem_inbound_email_message_id IN ($in)
					AND ima_is_inline = false AND ima_fil_file_id IS NOT NULL";
		$rows = $this->db()->query($sql)->fetchAll(PDO::FETCH_ASSOC);

		$signed_by_att = array();   // attachment id => signed url
		foreach ($rows as $r) {
			$file = new File(intval($r['ima_fil_file_id']), TRUE);
			if (!$file->key || $file->get('fil_delete_time')) {
				continue;
			}
			// Sealed attachments get the same decryption grant inline images do,
			// which is what makes the URL work for a sessionless native client
			// (specs/bugfix_sealed_inline_images.md).
			$signed_by_att[intval($r['ima_inbound_message_attachment_id'])] =
				$file->mintSignedUrl('original', $ttl_seconds, 'full')
				. self::serveGrantParam($file, $r['ima_is_sealed'],
					intval($r['ima_iem_inbound_email_message_id']), $ttl_seconds);
		}

		foreach ($messages as &$m) {
			if (!empty($m['fortress'])) {
				continue;
			}
			foreach ($m['attachments'] as &$att) {
				$att['url'] = $signed_by_att[intval($att['id'])] ?? null;
			}
			unset($att);
		}
		unset($m);
		return $messages;
	}

	/** Signed URLs for Fortress messages' parts (withSignedTransport()). */
	private function withFortressPartUrls(array $messages, array $message_ids, int $ttl_seconds): array {
		if (!count($message_ids)) {
			return $messages;
		}
		$in = implode(',', array_map('intval', $message_ids));
		$rows = $this->db()->query("SELECT ima_inbound_message_attachment_id, ima_fil_file_id
			FROM ima_inbound_message_attachments
			WHERE ima_iem_inbound_email_message_id IN ($in) AND ima_fil_file_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
		$signed = array();
		foreach ($rows as $r) {
			$file = new File(intval($r['ima_fil_file_id']), TRUE);
			if ($file->key && !$file->get('fil_delete_time')) {
				$signed[intval($r['ima_inbound_message_attachment_id'])] = $file->mintSignedUrl('original', $ttl_seconds, 'full');
			}
		}
		foreach ($messages as &$m) {
			if (empty($m['fortress'])) {
				continue;
			}
			foreach ($m['attachments'] as &$att) {
				$att['url'] = $signed[intval($att['id'])] ?? null;
			}
			unset($att);
		}
		unset($m);
		return $messages;
	}

	/**
	 * Signed-URL lifetime for inline images in the web readers, which mint once
	 * per page/thread open and don't refresh while the page sits idle. A link
	 * that outlives this renders broken until the message is reopened (which
	 * mints fresh ones) — the accepted trade-off of a self-authorizing URL.
	 */
	const INLINE_IMAGE_TTL = 3600;

	/**
	 * Rewrite each message's cid: references to short-lived signed URLs
	 * (docs/file_signed_urls.md) for that message's inline file-backed parts.
	 * The only cid-rewrite implementation — shared by the web thread endpoint,
	 * the admin single-message page, and withSignedTransport().
	 *
	 * Always signed, never session-gated: the bodies render inside a
	 * sandbox="" iframe whose opaque origin sends no cookies, and mail
	 * visibility is a mailbox-grant decision that File::is_viewable()
	 * (owner-or-admin) cannot express — so a gated /uploads URL can never
	 * authorize this content for any reader. Minting is the authorization
	 * statement: callers run this only on messages they have already
	 * scope-checked (MailboxViewer, or the admin permission gate).
	 *
	 * @param array $messages Rows each carrying 'id' and 'body_html'
	 * @param int   $ttl_seconds Signed-URL lifetime
	 * @return array The same rows, bodies rewritten
	 */
	public static function resolveInlineImages(array $messages, int $ttl_seconds = self::INLINE_IMAGE_TTL): array {
		$ids = array();
		foreach ($messages as $m) {
			// A Fortress body is opened, and its cid: images resolved, in the
			// owner's browser (specs/client_custody_mail.md § R4); nothing here
			// can open either.
			if ((string)($m['body_html'] ?? '') !== '' && empty($m['fortress'])) {
				$ids[] = intval($m['id']);
			}
		}
		if (!count($ids)) {
			return $messages;
		}
		require_once(PathHelper::getIncludePath('data/files_class.php'));

		$in = implode(',', array_map('intval', $ids));
		$sql = "SELECT ima_iem_inbound_email_message_id, ima_content_id, ima_fil_file_id, ima_is_sealed
					FROM ima_inbound_message_attachments
					WHERE ima_iem_inbound_email_message_id IN ($in)
						AND ima_is_inline = true AND ima_fil_file_id IS NOT NULL";
		$rows = DbConnector::get_instance()->get_db_link()->query($sql)->fetchAll(PDO::FETCH_ASSOC);

		$cids_by_msg = array();   // message id => [content id => signed url]
		foreach ($rows as $r) {
			$cid = trim((string)$r['ima_content_id'], " \t<>");
			if ($cid === '') {
				continue;
			}
			$file = new File(intval($r['ima_fil_file_id']), TRUE);
			if (!$file->key || $file->get('fil_delete_time')) {
				continue;
			}
			$url = $file->mintSignedUrl('original', $ttl_seconds, 'full');
			// Sealed bytes need a decryption grant beside the signature: the
			// reader's sandbox iframe sends no cookies, so the serve path can
			// never see this caller's window (specs/bugfix_sealed_inline_images.md).
			$url .= self::serveGrantParam($file, $r['ima_is_sealed'],
				intval($r['ima_iem_inbound_email_message_id']), $ttl_seconds);
			$cids_by_msg[intval($r['ima_iem_inbound_email_message_id'])][$cid] = $url;
		}

		foreach ($messages as &$m) {
			$mid = intval($m['id']);
			if (empty($cids_by_msg[$mid]) || (string)($m['body_html'] ?? '') === '') {
				continue;
			}
			$map = $cids_by_msg[$mid];
			$m['body_html'] = preg_replace_callback(
				InlineParts::CID_URL,
				function ($matches) use ($map) {
					$id = InlineParts::idFromReference($matches[1]);
					return isset($map[$id]) ? $map[$id] : $matches[0];
				},
				(string)$m['body_html']
			);
		}
		unset($m);
		return $messages;
	}

	/**
	 * The '&grant=…' suffix for a signed URL to a SEALED attachment file, or ''
	 * (a plaintext file, or no open window to resolve the key with).
	 *
	 * Minting is the authorization statement, extended to decryption
	 * (specs/bugfix_sealed_inline_images.md): this runs only where signed URLs
	 * are minted — on messages the caller already scope-checked, in a request
	 * whose window just decrypted the bodies — and it resolves the content key
	 * through that same window. The key goes into FileServeGrant's server-side
	 * store; only the random token rides the URL. A closed window mints no
	 * grant and the URL serves 423 exactly as before — the reader is showing
	 * sealed placeholders in that state anyway.
	 *
	 * Two sealed shapes, same dispatch order as openSealedAttachment():
	 * a self-sealed container File carries its own key; otherwise a sealed
	 * manifest row's bytes open under the owning message's DEK.
	 */
	private static function serveGrantParam(File $file, $ima_is_sealed, int $message_id, int $ttl_seconds): string {
		static $dek_cache = array();   // message id => DEK|false, per request

		$shape = null;
		$key = null;
		if ($file->get('fil_content_sealed')) {
			try {
				$key = DriveSealed::fileKey($file);
				$shape = FileServeGrant::SHAPE_FILE_KEY;
			} catch (VaultLockedException $e) {
				return '';
			} catch (Throwable $e) {
				error_log('MailboxService: could not resolve the sealed key for file '
					. intval($file->key) . ': ' . $e->getMessage());
				return '';
			}
		} elseif ($ima_is_sealed === true || $ima_is_sealed === 't' || $ima_is_sealed === '1' || $ima_is_sealed === 1) {
			if (!array_key_exists($message_id, $dek_cache)) {
				$dek_cache[$message_id] = false;
				$msg = new InboundEmailMessage($message_id, TRUE);
				$owner = $msg->key ? InboundEmailMessage::sealedOwnerFor($msg) : null;
				$sealed_key = $msg->key ? (string)$msg->get('iem_sealed_key') : '';
				if ($owner !== null && $sealed_key !== '') {
					$dek = InboundEmailMessage::unwrapDekInWindow($owner, $sealed_key);
					if ($dek !== null) {
						$dek_cache[$message_id] = $dek;
					}
				}
			}
			if ($dek_cache[$message_id] === false) {
				return '';
			}
			$key = $dek_cache[$message_id];
			$shape = FileServeGrant::SHAPE_MESSAGE_DEK;
		} else {
			return ''; // plaintext bytes — the signature alone serves them
		}

		$token = FileServeGrant::mint(intval($file->key), 'original', $shape, $key, $ttl_seconds);
		return $token !== null ? '&grant=' . $token : '';
	}

	/**
	 * Resolve a thread key to its in-scope message ids — the only
	 * thread-expansion logic, reused by every thread-level action.
	 *
	 * $trashed swaps the read scope for the Trash view's, so a discarded
	 * conversation expands for restore / delete-forever and for nothing else.
	 *
	 * @return int[]
	 */
	public function messageIdsInThread(?int $aliasId, string $thread_key, bool $trashed = false): array {
		$db = $this->db();
		$scope = $trashed ? $this->trashScopeSql($aliasId) : $this->readScopeSql($aliasId);

		// Synthetic singleton key (m:<id>) → that one message, if in scope.
		if (strncmp($thread_key, self::SINGLETON_PREFIX, strlen(self::SINGLETON_PREFIX)) === 0) {
			$mid = intval(substr($thread_key, strlen(self::SINGLETON_PREFIX)));
			if ($mid <= 0) {
				return array();
			}
			$stmt = $db->prepare("SELECT iem_inbound_email_message_id, iem_thread_key FROM iem_inbound_email_messages
					WHERE iem_inbound_email_message_id = ? AND $scope");
			$stmt->execute(array($mid));
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				return array();
			}
			// A message with no Message-ID joins a real thread when it is replied
			// to (MailboxSender::resolveThreadKey()); a reader still holding its
			// singleton key is shown the thread it joined, the reply included.
			$thread_key = trim((string)$row['iem_thread_key']);
			if ($thread_key === '') {
				return array(intval($row['iem_inbound_email_message_id']));
			}
		}

		$stmt = $db->prepare("SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
				WHERE iem_thread_key = ? AND $scope");
		$stmt->execute(array($thread_key));
		return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
	}

	// ------------------------------------------------------------ mutations

	/**
	 * Mark in-scope rows read/unread. Sets iem_read_time on first read.
	 * @return int rows affected
	 */
	public function markRead(array $message_ids, bool $read): int {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return 0;
		}
		$in = implode(',', $ids);
		// Stamp the flag-dirty signal so two-way sync pushes the change (§7.1); inert
		// for non-IMAP rows, which are never synced.
		if ($read) {
			$sql = "UPDATE iem_inbound_email_messages
					SET iem_is_read = true, iem_read_time = COALESCE(iem_read_time, now()),
						iem_local_state_modified = now()
					WHERE iem_inbound_email_message_id IN ($in) AND " . $this->mutationScopeSql();
		} else {
			$sql = "UPDATE iem_inbound_email_messages
					SET iem_is_read = false, iem_local_state_modified = now()
					WHERE iem_inbound_email_message_id IN ($in) AND " . $this->mutationScopeSql();
		}
		$stmt = $this->db()->prepare($sql);
		$stmt->execute();
		return $stmt->rowCount();
	}

	/**
	 * Star/unstar in-scope rows.
	 * @return int rows affected
	 */
	public function setStarred(array $message_ids, bool $starred): int {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return 0;
		}
		$in = implode(',', $ids);
		$sql = "UPDATE iem_inbound_email_messages
				SET iem_is_starred = " . ($starred ? 'true' : 'false') . ",
					iem_local_state_modified = now()
				WHERE iem_inbound_email_message_id IN ($in) AND " . $this->mutationScopeSql();
		$stmt = $this->db()->prepare($sql);
		$stmt->execute();
		return $stmt->rowCount();
	}

	/**
	 * Archive ("Skip the Inbox") or restore in-scope rows
	 * (specs/implemented/inbound_email_filters.md). Archived mail is hidden from the
	 * default Inbox view but stays in All Mail; orthogonal to read/star/spam.
	 * @return int rows affected
	 */
	public function setArchived(array $message_ids, bool $archived): int {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return 0;
		}
		$in = implode(',', $ids);
		$sql = "UPDATE iem_inbound_email_messages
				SET iem_is_archived = " . ($archived ? 'true' : 'false') . ",
					iem_local_state_modified = now()
				WHERE iem_inbound_email_message_id IN ($in) AND " . $this->mutationScopeSql();
		$stmt = $this->db()->prepare($sql);
		$stmt->execute();
		return $stmt->rowCount();
	}

	/**
	 * Manual spam correction (specs/inbound_email_spam_filtering.md): set the verdict
	 * on in-scope rows — 'spam' (Mark as spam) moves them to the Spam view, 'ham'
	 * (Not spam) returns them to the inbox. Rejects any other value. 'ham' skips a
	 * message its From domain disowned (InboundEmailMessage::senderDomainDisowns).
	 * @return int rows affected
	 */
	public function setSpamVerdict(array $message_ids, string $verdict): int {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return 0;
		}
		if (!in_array($verdict, array(
				InboundEmailMessage::SPAM_VERDICT_SPAM,
				InboundEmailMessage::SPAM_VERDICT_HAM), true)) {
			return 0;
		}
		// "Not spam" never lifts a message its From domain disowned (DMARC fail under
		// an enforcing policy, InboundEmailMessage::senderDomainDisowns): nothing on
		// this side overrides the sender domain's own word that the mail is not theirs.
		if ($verdict === InboundEmailMessage::SPAM_VERDICT_HAM) {
			$rows = $this->db()->query("SELECT iem_inbound_email_message_id, iem_dmarc_result, iem_dmarc_policy
					FROM iem_inbound_email_messages
					WHERE iem_inbound_email_message_id IN (" . implode(',', $ids) . ")")->fetchAll(PDO::FETCH_ASSOC);
			foreach ($rows as $r) {
				if (InboundEmailMessage::rowSenderDomainDisowns($r)) {
					$ids = array_values(array_diff($ids, array(intval($r['iem_inbound_email_message_id']))));
				}
			}
			if (!count($ids)) {
				return 0;
			}
		}
		$in = implode(',', $ids);
		$now = microtime(true);
		$stamp = gmdate('Y-m-d H:i:s', (int)$now) . sprintf('.%06d', (int)(($now - floor($now)) * 1000000));
		$sql = "UPDATE iem_inbound_email_messages
				SET iem_spam_verdict = " . $this->db()->quote($verdict) . ",
					iem_spam_corrected_time = " . $this->db()->quote($stamp) . "
				WHERE iem_inbound_email_message_id IN ($in) AND " . $this->mutationScopeSql() . "
				RETURNING iem_inbound_email_message_id";
		$stmt = $this->db()->prepare($sql);
		$stmt->execute();
		$changed = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: array());
		// The correction is evidence for the spam filter: SpamLearning records it on
		// the rows it may teach from and teaches the ones stored in the clear now.
		// A teaching failure never undoes the correction the user sees.
		try {
			SpamLearning::recordEvidence($changed, $verdict);
		} catch (\Throwable $e) {
			error_log('MailboxService::setSpamVerdict: recording the correction for the spam filter failed: ' . $e->getMessage());
		}
		return count($changed);
	}

	/**
	 * Always allow this sender: write the explicit never_spam filter the Spam view
	 * offers, and lift the messages in hand out of Spam right now
	 * (specs/mailbox_contact_spam_bypass.md).
	 *
	 * This is the ONE way a sender whose domain fails authentication reaches the
	 * inbox — except a message the From domain itself has disowned (a DMARC fail
	 * under quarantine or reject, InboundEmailMessage::senderDomainDisowns): that
	 * one is left in Spam, cleared of nothing and given no rule, because a rule
	 * keyed on the From address would let anyone forging it through. It is
	 * deliberately not something the address book can do on its own —
	 * a DMARC failure means the From header is unattested, so "this address is a
	 * contact" is a claim about an address nobody verified, and anyone spoofing it
	 * would inherit the same pass. Making it a filter the user creates means the
	 * trust is granted knowingly, is visible on the Filters page beside every other
	 * rule, and can be taken back there.
	 *
	 * The filter is scoped to the mailbox the message arrived in, matches the bare
	 * address (substring, case-insensitive — the same match every filter uses), and
	 * is flagged for the "also apply to existing" backfill so mail already sitting
	 * in Spam from that sender is swept up too. The messages the caller named are
	 * ALSO marked ham inline, so the click has a visible effect immediately rather
	 * than at the next backfill pass.
	 *
	 * Re-allowing an address that already has a rule is a no-op on the filter (the
	 * existing one is re-flagged for backfill rather than duplicated) and still
	 * clears the messages in hand.
	 *
	 * @param array $message_ids
	 * @return array{count:int,addresses:string[],disowned:int} rows cleared, the addresses
	 *         allowed, and how many named messages were refused as disowned
	 */
	public function allowSender(array $message_ids): array {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return array('count' => 0, 'addresses' => array(), 'disowned' => 0);
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_filters_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxContacts.php'));

		$in = implode(',', $ids);
		$sql = "SELECT iem_inbound_email_message_id, iem_iea_inbound_email_alias_id, iem_sender,
					iem_recipient, iem_bcc, iem_subject, iem_body_plain, iem_body_html,
					iem_ai_summary, iem_ai_scan, iem_pending_parse,
					iem_content_sealed, iem_sealed_key, iem_sealed_owner_user_id,
					iem_spf_result, iem_dkim_result, iem_dmarc_result, iem_dmarc_policy
				FROM iem_inbound_email_messages
				WHERE iem_inbound_email_message_id IN ($in) AND " . $this->mutationScopeSql();
		$rows = $this->db()->query($sql)->fetchAll(PDO::FETCH_ASSOC);

		$addresses = array();
		$cleared = array();
		$disowned = 0;
		foreach ($rows as $r) {
			if (InboundEmailMessage::rowSenderDomainDisowns($r)) {
				$disowned++;
				continue;
			}
			$alias_id = intval($r['iem_iea_inbound_email_alias_id']);
			if ($alias_id <= 0) {
				continue; // catch-all store row: no mailbox to hang a filter on
			}
			// A Fortress message's sender opens only on the owner's device, so no
			// rule can be written for it here; the message still leaves Spam.
			if (InboundEmailMessage::isBrowserSealed($r)) {
				$cleared[] = intval($r['iem_inbound_email_message_id']);
				continue;
			}
			// The sender rides through the same decryption the reader uses, so this
			// works on a sealed mailbox exactly as it does on a plaintext one — the
			// user is right there with an open window.
			$decrypted = $this->decryptThreadRow($r);
			$parsed = MailboxContacts::parseAddress((string)$decrypted['iem_sender']);
			if ($parsed === null || $parsed[0] === '') {
				continue;
			}
			$address = $parsed[0];
			if ($this->writeAllowSenderFilter($alias_id, $address)) {
				$addresses[$address] = true;
			}
			$cleared[] = intval($r['iem_inbound_email_message_id']);
		}

		$count = count($cleared)
			? $this->setSpamVerdict($cleared, InboundEmailMessage::SPAM_VERDICT_HAM) : 0;
		return array('count' => $count, 'addresses' => array_keys($addresses), 'disowned' => $disowned);
	}

	/**
	 * Create (or re-arm) the never_spam filter for one address on one mailbox.
	 * Returns false only when the filter could not be written, so the caller can
	 * still report the messages it cleared.
	 */
	private function writeAllowSenderFilter(int $alias_id, string $address): bool {
		try {
			$alias = new InboundEmailAlias($alias_id, TRUE);
			if (!$alias->key) {
				return false;
			}
			// An existing rule for the same address on the same mailbox is re-armed
			// for backfill rather than duplicated — clicking twice must not leave two
			// rules saying the same thing.
			// alias_id is the collection's own option; ief_match_from resolves through
			// the declared-column path, which types and binds the value itself — so
			// both take a plain scalar, never a [value, type] pair.
			$existing = new MultiInboundEmailFilter(array(
				'alias_id'       => $alias_id,
				'ief_match_from' => $address,
				'deleted'        => FALSE,
			));
			$filter = null;
			foreach ($existing as $candidate) {
				$filter = $candidate;
				break;
			}
			if ($filter === null) {
				$filter = new InboundEmailFilter();
				$filter->set('ief_iea_inbound_email_alias_id', $alias_id);
				$filter->set('ief_ied_inbound_email_domain_id',
					intval($alias->get('iea_ied_inbound_email_domain_id')));
				$filter->set('ief_name', 'Always allow ' . $address);
				$filter->set('ief_match_from', $address);
			}
			$filter->set('ief_is_enabled', true);
			$filter->set('ief_action_never_spam', true);
			$filter->set('ief_action_mark_spam', false);
			$filter->requestApplyExisting();
			$filter->prepare();
			$filter->save();
			return true;
		} catch (\Throwable $e) {
			error_log('MailboxService::allowSender filter write failed for alias '
				. $alias_id . ': ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Soft-delete in-scope rows (hidden from the list; the retention purge task
	 * hard-deletes later).
	 * @return int rows affected
	 */
	public function softDelete(array $message_ids): int {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return 0;
		}
		$in = implode(',', $ids);
		$sql = "UPDATE iem_inbound_email_messages
				SET iem_delete_time = now()
				WHERE iem_inbound_email_message_id IN ($in) AND " . $this->mutationScopeSql();
		$stmt = $this->db()->prepare($sql);
		$stmt->execute();
		$affected = $stmt->rowCount();

		// The soft-delete column is the truth; two-way sync's pushTrash relocates the
		// source message to its Trash folder (§7.5). No membership bridge is needed —
		// trashing is column-driven, not a label.

		return $affected;
	}

	/**
	 * Take in-scope messages back out of Trash (specs/mailbox_trash_folder.md).
	 * Clearing the column is the whole restore: read, star, archive, spam verdict
	 * and label membership were never touched by trashing, so the message returns
	 * exactly as it left. Nothing to do for the search index either — it holds
	 * every stored message and the read scope decides what a search returns.
	 *
	 * An IMAP-backed message returns here while the source copy stays in the
	 * provider's own Trash; the reader says so in the Trash view.
	 *
	 * @return int rows affected
	 */
	public function restoreFromTrash(array $message_ids): int {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return 0;
		}
		$in = implode(',', $ids);
		$sql = "UPDATE iem_inbound_email_messages
				SET iem_delete_time = NULL, iem_local_state_modified = now()
				WHERE iem_inbound_email_message_id IN ($in) AND " . $this->trashMutationScopeSql();
		$stmt = $this->db()->prepare($sql);
		$stmt->execute();
		return $stmt->rowCount();
	}

	/**
	 * Delete in-scope trashed messages for good — the reader's "Delete forever"
	 * and what the retention sweep does on a timer.
	 *
	 * Row by row through the model, never a bulk DELETE: permanent_delete()
	 * reclaims the attachment Files and the stored raw object, and raw SQL would
	 * drop the row and leak both. Each id is enqueued for refold first, so the
	 * owner's sealed search index drops the entry at their next fold.
	 *
	 * @return int messages deleted
	 */
	public function purgeFromTrash(array $message_ids): int {
		$ids = $this->intList($message_ids);
		if (!count($ids)) {
			return 0;
		}
		$in = implode(',', $ids);
		$rows = $this->db()->query(
			"SELECT iem_inbound_email_message_id AS id, iem_iea_inbound_email_alias_id AS alias_id
			 FROM iem_inbound_email_messages
			 WHERE iem_inbound_email_message_id IN ($in) AND " . $this->trashMutationScopeSql())
			->fetchAll(PDO::FETCH_ASSOC);

		$count = 0;
		foreach ($rows as $row) {
			$mid = intval($row['id']);
			$alias_id = intval($row['alias_id']);
			if ($alias_id > 0) {
				MailboxIndex::enqueueRefold($alias_id, $mid);
			}
			$msg = new InboundEmailMessage($mid, TRUE);
			if (!$msg->key) {
				continue;
			}
			// The query above (trashMutationScopeSql) admitted only the viewer's mailboxes.
			SystemBase::rule_checked_write(function () use ($msg) {
				$msg->permanent_delete();
			});
			$count++;
		}
		InboundEmailMessage::endFinishedDrains();
		return $count;
	}

	// --------------------------------------------------------------- helpers

	private function intList(array $ids): array {
		$out = array();
		foreach ($ids as $id) {
			$id = intval($id);
			if ($id > 0) {
				$out[] = $id;
			}
		}
		return array_values(array_unique($out));
	}

	/** Normalize a PDO-returned boolean (PostgreSQL yields 't'/'f' or bool). */
	private function pgBool($value): bool {
		if (is_bool($value)) {
			return $value;
		}
		return ($value === 't' || $value === 'true' || $value === '1' || $value === 1 || $value === true);
	}

	/** Decode iem_ai_scan (jsonb, PDO returns it as a JSON string) to
	 *  {verdict, red_flags, summary, model, recipe_id}, or null when unset. */
	private static function decodeScan($raw): ?array {
		if ($raw === null || $raw === '') return null;
		$decoded = json_decode((string)$raw, true);
		return is_array($decoded) ? $decoded : null;
	}
}
?>
