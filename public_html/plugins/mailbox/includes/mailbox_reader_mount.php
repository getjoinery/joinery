<?php
/**
 * Mailbox Reader mount — the reader UI, mounted by the member page
 * (/profile/mailbox/mailbox), where staff and members alike read mail. Emits
 * the reader config, the two-pane skeleton, the compose form, and the reader
 * script. The page hands it the URLs the reader uses; the endpoints scope
 * every read and write via MailboxViewer.
 *
 * Compose attachment UX matches the AI chat composer (paperclip button, pending
 * chips with remove, drag-and-drop onto the open panel) — see
 * specs/implemented/inbound_email_compose_attachments.md. The caps advertised
 * in the page's #mailbox-reader-config block (max_files/max_file_bytes/max_total_bytes) are read
 * from MailboxSender's constants so the client-side preflight can never drift
 * from the server's real policy.
 *
 * A "New message" button in the list header opens the same compose panel in
 * `new` mode (no source thread): the reader JS shows a From selector (the
 * `alias_id` dropinput below, hidden and populated from the already-loaded
 * mailbox list for reply/forward modes) and clears the recipient/subject/body
 * fields. See specs/implemented/inbound_email_new_message_compose.md.
 *
 * Compose maturity (specs/mailbox_compose_maturity.md § Phase 1): the plain body
 * textarea is a rich-text contenteditable + toolbar; the Cc and Bcc fields hide
 * behind toggles; inline images paste/drag into the editor. The toolbar buttons
 * carry tabindex=-1 so tabbing from Subject lands in the message body, not on
 * seven formatting buttons. The reader JS owns all of it.
 *
 * The mount also emits the quiet lowering convergence
 * (specs/mailbox_lowering_unseal.md § 6): a signed-in holder with sealed rows
 * on non-sealing domains converges them in the background via
 * mailbox/unseal_batch, silently stopping while their vault is locked.
 *
 * The conversation list is headed by a Gmail-style toolbar (select-all + its
 * selection menu, Refresh, and the bulk-action icons that appear with a
 * selection) rather than by the mailbox name — the rail already says which
 * mailbox is open. See plugins/mailbox/docs/overview.md § The list toolbar and
 * multi-select.
 *
 * @version 1.44.0 - loads mail_addresses.js
 * @version 1.43.0 - open_mailbox takes unmatched:D, a domain's mail for addresses nobody created
 * @version 1.42.0 - the Fortress banner links to where the messages that could not move are listed
 * @version 1.41.0 - compose_to: an address to open a new message to
 * @version 1.40.0 - loads joinery-pdf-pages.js for the PDF page preview
 * @version 1.39.0 - loads zip-writer.js for Download all (a message's attachments in one zip)
 * @version 1.38.0 - the compose names the message it answers (#mbx-compose-context)
 * @version 1.37.0 - attachmentOpeners (Drive's opener offers: "Open in editor" saves a copy to Drive), the shared
 *                   Drive upload script; a Fortress reader loads the document reader with the preview's limits
 * @version 1.36.0 - open_mailbox: a link can name the mailbox to show
 * @version 1.35.0 - the lowering banner carries what was changed (data-changes), for the question asked before the move
 * @version 1.34.0 - the relay-pending banner is always present for a vault client (hidden at none), so the reader
 *                   can show it when end-to-end mail arrives while the page is open
 * @version 1.33.0 - no inline script: the reader's settings are a JSON block, the unseal loop and the catch-up
 *   button are assets/mailbox_reader_tasks.js
 * @version 1.32.0 - the AI catch-up button drains the long lane, where AI work runs
 * @version 1.31.0 - openMessage: the conversation a ?open=N link asks the reader to open
 * @version 1.30.0 - messageActions: the buttons other plugins declare (MailboxMessageActions)
 * @version 1.29.0 - contactsPageUrl: the contacts pane's pencils open the Contacts page
 * @version 1.28.0 - mailbox_filter_match.js: mail rules run on end-to-end mail in the browser
 * @version 1.27.0 - relayPinMailboxes in the config: the mailboxes whose relay pin the browser checks
 * @version 1.26.0 - relay-sealed Fortress mail: mailbox_mime.js, the pending banner, and the
 *                  Fortress client loaded while any waits to be parsed (B46)
 * @version 1.25.0 - the unseal convergence probe is mailbox_protection_owner_has_unseal_work()
 * @version 1.24.0 - Fortress search: mailbox_search.js, and the worker and index-code URLs in the config
 * @version 1.23.0 - Fortress mail (specs/client_custody_mail.md § R4): `fortress` loads
 *   mailbox_fortress.js, which the reader calls to open browser-sealed rows;
 *   mailbox_reader_fortress_visible() tells a page to load the vault client
 * @version 1.22.1 - the compose form carries no _csrf_token field: the send is an
 *                  /api/v1 call authenticated by the X-Joinery-Csrf header
 * @version 1.22.0 - messageTimelineUrl: the ⋮ menu's Show logs panel
 *                  (specs/mailbox_message_timeline.md)
 * @version 1.21.0 - phone layout (specs/mailbox_reader_phone_layout.md): the
 *                  rail carries a drawer close button, a scrim sits beside it,
 *                  and a scope bar heads the list view
 * @version 1.20.0 - a compose preflight banner (#mbx-compose-preflight) sits
 *   above the form: a mailbox that cannot send says so before a word is written
 *   (specs/imap_source_domain_boundaries.md §5.2)
 * @version 1.19.0
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxSender.php'));

/**
 * Render the reader.
 *
 * @param object $page AdminPage or PublicPage — anything with getFormWriter().
 * @param array  $opts
 *   - initial_mailboxes   (array, required)  switcher seed data
 *   - attachment_url_base (string, required) per-attachment download endpoint
 *   - setup_url_base      (string|null)      admin Setup page prefix, ready for an
 *                                            alias id. Its presence is also what
 *                                            turns on the setup check: the reader
 *                                            asks mailbox/setup_status for the
 *                                            open mailbox and banners a verdict
 *                                            of `attention` at the top of the
 *                                            list. Both mounts pass it for a viewer
 *                                            at permission 5 and above and null
 *                                            otherwise: mail setup is operator
 *                                            work, and a member
 *                                            reading their own mail has no
 *                                            business being sent to it.
 *   - fortress            (bool)             a visible mailbox is Fortress
 *                                            (mailbox_reader_fortress_visible()):
 *                                            the page called needs_vault_client()
 *                                            before its header, and the reader
 *                                            opens browser-sealed rows through
 *                                            window.MailboxFortress.
 *   - open_message        (array|null)       a conversation to open on load
 *                                            (alias_id, thread_key, subject)
 *   - open_mailbox        (string|null)      a mailbox to show on load in place of
 *                                            the last one viewed: its id, or
 *                                            unmatched:<domain id>; ignored unless
 *                                            it is in initial_mailboxes
 *   - compose_to          (string|null)      an address to open a new message to on load
 */
/**
 * Does the viewer see a Fortress mailbox (its own level, or an unmatched box on
 * a Fortress domain) in this seed data? A page mounting the reader asks before
 * its header, and calls needs_vault_client() on yes, so the browser holds the
 * modules that open end-to-end mail (specs/client_custody_mail.md § R4).
 */
function mailbox_reader_fortress_visible(array $initial_mailboxes): bool {
	foreach (array('mailboxes', 'unmatched') as $group) {
		foreach ($initial_mailboxes[$group] ?? array() as $box) {
			if (($box['security_level'] ?? '') === 'fortress') {
				return true;
			}
		}
	}
	// A mailbox moved off Fortress whose messages are not all back on the
	// server's key: the browser still opens those, and moves them (R8). That
	// includes relay-sealed mail still waiting to be parsed, which only this
	// client opens, and which joins the lowering once it has (B46).
	$user_id = (int)SessionControl::get_instance()->get_user_id();
	return MailboxFortressLevel::loweringBacklogCount($user_id) > 0 || MailboxFortressParse::pendingCount($user_id) > 0;
}

/**
 * The banner over the reader while the viewer's mail is moving onto or off
 * end-to-end (specs/client_custody_mail.md § R8), driven by
 * mailbox_fortress_level.js: "N messages still being moved to your device key"
 * (the moving runs while the page is open and the vault unlocked), or "Finish
 * moving this mailbox off end-to-end: N messages" with the one button that has
 * this browser move them.
 */
function mailbox_reader_emit_fortress_banner(callable $asset_ver, bool $vault_client): void {
	$user_id = (int)SessionControl::get_instance()->get_user_id();
	if (!$user_id) {
		return;
	}
	try {
		$raise = MailboxFortressLevel::backlogCount($user_id);
		$lower = MailboxFortressLevel::loweringBacklogCount($user_id);
	} catch (\Throwable $e) {
		return; // a probe failure must never break the reader
	}
	if ($raise === 0 && $lower === 0) {
		return;
	}
	$plural = function (int $n) { return $n . ' message' . ($n === 1 ? '' : 's'); };
	if ($lower > 0 && !$vault_client) {
		// A page without the vault client cannot finish a lowering here; the
		// member's mailbox page carries it when a visible mailbox needs it.
		$lower = 0;
		if ($raise === 0) {
			return;
		}
	}
	if ($lower > 0) {
		echo '<div class="mbx-catchup-banner" data-fortress-level data-direction="lower" data-backlog="' . $lower . '"'
			. ' data-changes="' . htmlspecialchars(json_encode(MailboxFortressLevel::loweringChanges($user_id)), ENT_QUOTES) . '">'
			. '<span class="mbx-catchup-text" data-fortress-text>Finish moving this mailbox off end-to-end: '
			. htmlspecialchars($plural($lower)) . '.</span>'
			. '<button type="button" class="mbx-catchup-btn" data-fortress-lower>Move them</button></div>';
	} else {
		echo '<div class="mbx-catchup-banner" data-fortress-level data-direction="raise" data-backlog="' . $raise . '">'
			. '<span class="mbx-catchup-text" data-fortress-text>' . htmlspecialchars($plural($raise))
			. ' still being moved to your device key. Until then they read as before.</span>';
		// Shown once nothing else can move (mailbox_fortress_level.js), to someone who may open the page it is on.
		$stuck = MailboxFortressLevel::notMovedIds($user_id, 0, 1);
		if ($stuck && Access::permits('config:write')) {
			echo ' <a href="/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . reset($stuck)
				. '" data-fortress-not-moved hidden>See which</a>';
		}
		echo '</div>';
	}
	echo '<script src="' . htmlspecialchars($asset_ver('mailbox_fortress_level.js')) . '"></script>';
}

/**
 * The banner over the reader while end-to-end mail a relay sealed to the
 * viewer's key waits to be parsed in their browser (specs/client_custody_mail.md
 * § R9). Such mail lists nowhere until it is opened (MailboxService::
 * awaitingDeviceSql), so this line is where it shows. MailboxFortress.showPending()
 * keeps its count from every list read and hides it at none; the element is
 * always written for a vault client, hidden at none, so mail arriving while the
 * page is open has a place to show.
 */
function mailbox_reader_emit_relay_pending_banner(bool $vault_client): void {
	$user_id = (int)SessionControl::get_instance()->get_user_id();
	if (!$user_id || !$vault_client) {
		return;
	}
	try {
		$n = MailboxFortressParse::pendingCount($user_id);
	} catch (\Throwable $e) {
		return; // a probe failure must never break the reader
	}
	echo '<div class="mbx-catchup-banner" data-fortress-pending' . ($n === 0 ? ' hidden' : '') . '>'
		. '<span class="mbx-catchup-text" data-fortress-pending-text>'
		. htmlspecialchars($n . ' new end-to-end message' . ($n === 1 ? '' : 's'))
		. ' waiting to be opened on this device. Unlock your vault to read ' . ($n === 1 ? 'it' : 'them') . '.</span></div>';
}

function mailbox_render_mailbox_reader($page, array $opts): void {
	// Reader script — cache-busted by file mtime so CDN/browser caches never
	// serve a stale script after an edit. The stylesheet (mailbox_reader.css)
	// loads via the plugin "styles" declaration in plugin.json, not here.
	$asset_ver = function ($rel) {
		$path = PathHelper::getIncludePath('plugins/mailbox/assets/' . $rel);
		return '/plugins/mailbox/assets/' . $rel . '?v=' . (is_file($path) ? filemtime($path) : '1');
	};

	// Config + seed data for the vanilla-JS reader.
	$config = array(
		'mailboxesUrl'      => '/api/v1/action/mailbox/mailboxes',
		'listUrl'           => '/api/v1/action/mailbox/thread_list',
		'threadUrl'         => '/api/v1/action/mailbox/thread',
		'actionUrl'         => '/api/v1/action/mailbox/thread_action',
		'sendUrl'           => '/api/v1/action/mailbox/send',
		'draftSaveUrl'      => '/api/v1/action/mailbox/draft_save',
		'draftGetUrl'       => '/api/v1/action/mailbox/draft_get',
		'draftDeleteUrl'    => '/api/v1/action/mailbox/draft_delete',
		'draftAttachmentDeleteUrl' => '/api/v1/action/mailbox/draft_attachment_delete',
		'messageSourceUrl'  => '/api/v1/action/mailbox/message_source',
		'messageTimelineUrl' => '/api/v1/action/mailbox/message_timeline',
		'attachmentTextUrl' => '/api/v1/action/mailbox/attachment_text',
		// .eml download + print sheet. One grant-scoped endpoint: a superadmin
		// reaches every mailbox through it exactly as they do in the reader, so
		// there is no separate staff route.
		'exportUrlBase'     => '/profile/mailbox/original',
		'contactsUrl'       => '/api/v1/action/mailbox/contacts',
		// The contacts pane's pencils: the Contacts page, where they are managed.
		// Contacts are the calling person's own on either mount.
		'contactsPageUrl'   => '/profile/mailbox/contacts',
		'contactsImportUrl' => '/api/v1/action/mailbox/contacts_import',
		'senderContextUrl'  => '/api/v1/action/mailbox/sender_context',
		'directStatusUrl'   => '/api/v1/action/mailbox/direct_status',
		'setupStatusUrl'    => '/api/v1/action/mailbox/setup_status',
		// Refresh's "go get my mail" leg: runs the delivery chain's pull lanes
		// (relay spool pull + IMAP feed fetch) now, ahead of the scheduled passes.
		'checkMailUrl'      => '/api/v1/action/mailbox/check_mail',
		// Every mailbox user gets the Contact panel (their own contact store); the
		// endpoint decides what goes in it — the site-account half is admin-only,
		// because member records are operator data.
		'canSeeContext'     => TRUE,
		'setupUrlBase'      => $opts['setup_url_base'] ?? null,
		'attachmentUrlBase' => (string)$opts['attachment_url_base'],
		'initialMailboxes'  => $opts['initial_mailboxes'],
		'maxFiles'          => MailboxSender::MAX_UPLOAD_FILES,
		'maxFileBytes'      => MailboxSender::MAX_UPLOAD_BYTES,
		'maxTotalBytes'     => MailboxSender::MAX_TOTAL_BYTES,
		'fortress'          => !empty($opts['fortress']),
		// Buttons other plugins add to a message (plugin.json contracts mailbox.message_action);
		// the script offers them on Standard-level mailboxes only.
		// A conversation another feature's link asked the reader to open (?open=N): the
		// mailbox and thread, already checked against the viewer's grants.
		'openMessage'       => $opts['open_message'] ?? null,
		// A mailbox a link asked for (?mailbox=N, a mailbox's Read link on the admin Accounts
		// page; ?mailbox=unmatched:D, the mail of domain D for addresses nobody created); the
		// script shows it only when the viewer's seed holds it.
		'openMailbox'       => $opts['open_mailbox'] ?? null,
		// An address a link asked to write to (?compose=ADDRESS).
		'composeTo'         => $opts['compose_to'] ?? null,
		// What a copy of an attachment saved to the member's Drive could open in
		// (the document editor's "Open in editor"): the reader draws the button
		// on an attachment whose extension one takes. The mailbox names no
		// editor; any plugin that registers an opener with `available` is here.
		'attachmentOpeners' => DriveHelper::opener_offers((int)SessionControl::get_instance()->get_user_id()),
		'messageActions'    => array_map(function ($a) {
			return array('key' => $a['key'], 'label' => $a['label'], 'icon' => $a['icon'], 'url' => $a['url']);
		}, MailboxMessageActions::declared()),
	);
	if (!empty($opts['fortress'])) {
		// Search over Fortress mail runs on the device (specs/client_custody_mail.md
		// § R5): the worker that keeps this browser's index, and the pure index
		// code it loads.
		$config['searchWorkerUrl'] = $asset_ver('mailbox_search_worker.js');
		$config['searchCoreUrl'] = $asset_ver('mailbox_search_core.js');
		// The text preview of a Fortress attachment is read on the device
		// (JoineryDocText), under the server preview's own limits.
		$config['previewMaxBytes'] = MailboxService::previewMaxBytes();
		$config['previewMaxChars'] = FilePreview::MAX_CHARS;
		// The mailboxes whose mail the relay seals for this browser: it asks the
		// relay which key it seals each to and checks the answer against the
		// relay it pinned (§ R10, MailboxFortress.checkRelayPins).
		try {
			$config['relayPinMailboxes'] = MailboxRelayPin::mailboxesToCheck((int)SessionControl::get_instance()->get_user_id());
		} catch (\Throwable $e) {
			$config['relayPinMailboxes'] = array();
		}
	}
	echo PageScript::json('mailbox-reader-config', $config);
	?>
<div id="mbx-reader" class="mbx-reader">
	<aside class="mbx-rail" id="mbx-rail" aria-label="Mailboxes">
		<div class="mbx-rail-section">
			<div class="mbx-rail-head">
				<h2 class="mbx-rail-title">Mailboxes</h2>
				<!-- Phone only: the rail is a drawer there, and this closes it. -->
				<button type="button" class="mbx-rail-close" id="mbx-rail-close" aria-label="Close mailbox list">&times;</button>
			</div>
			<ul id="mbx-mailboxes" class="mbx-mailbox-list"></ul>
		</div>
	</aside>
	<!-- Phone only: the scrim behind the open drawer; a tap on it closes the drawer. -->
	<div class="mbx-scrim" id="mbx-scrim" aria-hidden="true"></div>

	<section class="mbx-main"><?php
	// Compose panel — a real FormWriter form rendered once, hidden; the reader's
	// JS shows it and populates To/Cc/Subject + the hidden context fields per the
	// clicked conversation, then submits it via fetch (no reload). FormWriter's
	// single-use/expiring token would only get in the way of a long-lived
	// reader — disabled (csrf => false); the send is an API action and carries
	// the browser session's own header. @see specs/outbound_reply_forward.md §4
	$compose = $page->getFormWriter('mbx_compose_form', array(
		'action'  => '/api/v1/action/mailbox/send',
		'method'  => 'POST',
		'enctype' => 'multipart/form-data',
		'csrf'    => false,
	));
	?>
		<div class="mbx-compose" id="mbx-compose" hidden>
			<div class="mbx-compose-head">
				<span class="mbx-compose-title" id="mbx-compose-title">Reply</span>
				<button type="button" class="mbx-iconbtn" id="mbx-compose-discard" title="Discard draft">&#128465;</button>
				<button type="button" class="mbx-iconbtn" id="mbx-compose-close" title="Save &amp; close">&times;</button>
			</div>
			<div class="mbx-compose-context" id="mbx-compose-context" hidden></div>
			<div class="mbx-compose-error" id="mbx-compose-error" hidden></div>
			<?php
			// The send-capability preflight (MailboxService's send_ok / send_error
			// per mailbox): a connected account that is paused, unauthorized, or
			// has no SMTP is named here when the compose opens, not after the
			// message is written. The form stays usable — hiding it would hide
			// the diagnosis — and the send refuses with the same words.
			?>
			<div class="mbx-compose-preflight" id="mbx-compose-preflight" hidden></div>
			<?php
			$compose->begin_form();
			$compose->hiddeninput('mode', '', array('value' => '', 'id' => 'mbx_mode'));
			$compose->hiddeninput('source_id', '', array('value' => '', 'id' => 'mbx_source_id'));
			// No FormWriter validation rules: the reader submits this form by fetch,
			// and FormWriter's client validator does a native (full-page) submit when
			// it passes — which would break the SPA. Validation is the reader JS (To
			// non-empty) plus full server-side validation in MailboxSender.
			?>
			<div class="mbx-from-row" id="mbx-from-row" hidden>
			<?php
			// Options filled client-side from state.mailboxes (the switcher data
			// already loaded at init) — reply/reply_all/forward keep their implicit
			// identity and never show this; new-message mode always shows it, even
			// with a single grant, as a plain statement of the sending address.
			$compose->dropinput('alias_id', 'From', array('id' => 'mbx_alias_id', 'options' => array()));
			?>
			</div>
			<?php
			// No separator helptext: the send path accepts commas, semicolons,
			// spaces, or tabs between addresses, so there is nothing to teach.
			$compose->textinput('to', 'To', array('id' => 'mbx_to'));
			// Joinery Direct's compose indicator (docs/joinery_direct.md § The
			// social signal). This is the lever, not the reward: showing which
			// path a message will take BEFORE you send is what makes people want
			// the good one and nudge their correspondents onto it. It states only
			// what the sender can honestly know — whether the recipient's domain
			// speaks the channel — because whether that person accepts a direct
			// delivery is theirs to answer, live, and is deliberately not
			// queryable.
			echo '<div class="mbx-direct-hint" id="mbx-direct-hint" hidden></div>';
			// Cc and Bcc both hide behind toggles (Gmail-style); the reader JS
			// reveals a field that arrives populated (reply-all, a saved draft).
			// Bcc rides its own sealed column server-side (iem_bcc), never merged
			// into the recipient list.
			echo '<div class="mbx-bcc-toggle-row">'
				. '<button type="button" class="mbx-bcc-toggle" id="mbx-cc-toggle">Add Cc</button>'
				. '<button type="button" class="mbx-bcc-toggle" id="mbx-bcc-toggle">Add Bcc</button>'
				. '</div>';
			echo '<div class="mbx-cc-row" id="mbx-cc-row" hidden>';
			$compose->textinput('cc', 'Cc', array('id' => 'mbx_cc', 'placeholder' => 'Optional'));
			echo '</div>';
			echo '<div class="mbx-bcc-row" id="mbx-bcc-row" hidden>';
			$compose->textinput('bcc', 'Bcc', array('id' => 'mbx_bcc',
				'placeholder' => 'Blind copy — hidden from other recipients'));
			echo '</div>';
			$compose->textinput('subject', 'Subject', array('id' => 'mbx_subject'));
			// Rich-text editor: a minimal, dependency-free contenteditable + toolbar
			// (specs/mailbox_compose_maturity.md § Phase 1). The reader JS serializes
			// its HTML into body_html (server-sanitized, authoritative) and its text
			// into the plaintext `body` fallback; the plain textarea is gone.
			?>
			<div class="mbx-field mbx-richwrap">
				<span class="mbx-rich-label">Message</span>
				<div class="mbx-toolbar" id="mbx-toolbar" role="toolbar" aria-label="Formatting">
					<button type="button" class="mbx-tb" tabindex="-1" data-cmd="bold" title="Bold (Ctrl+B)"><b>B</b></button>
					<button type="button" class="mbx-tb" tabindex="-1" data-cmd="italic" title="Italic (Ctrl+I)"><em>I</em></button>
					<button type="button" class="mbx-tb" tabindex="-1" data-cmd="underline" title="Underline (Ctrl+U)"><span style="text-decoration:underline">U</span></button>
					<span class="mbx-tb-sep" aria-hidden="true"></span>
					<button type="button" class="mbx-tb" tabindex="-1" data-cmd="insertUnorderedList" title="Bulleted list">&#8226; List</button>
					<button type="button" class="mbx-tb" tabindex="-1" data-cmd="insertOrderedList" title="Numbered list">1. List</button>
					<span class="mbx-tb-sep" aria-hidden="true"></span>
					<button type="button" class="mbx-tb" tabindex="-1" data-cmd="createLink" title="Insert link">&#128279;</button>
					<button type="button" class="mbx-tb" tabindex="-1" data-cmd="removeFormat" title="Clear formatting">&#10005;</button>
				</div>
				<div class="mbx-rich" id="mbx_body_rich" contenteditable="true" role="textbox" aria-multiline="true" data-placeholder="Write your message…"></div>
			</div>
			<div class="mbx-attach-strip" id="mbx-attach-strip" hidden></div>
			<div class="mbx-compose-actions">
				<input type="file" id="mbx-file-input" class="mbx-file-input" multiple>
				<button type="button" id="mbx-attach-btn" class="mbx-iconbtn mbx-attach-btn" title="Attach files" aria-label="Attach files">
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
				</button>
				<?php $compose->submitbutton('mbx_send', 'Send'); ?>
			</div>
			<?php
			$compose->end_form();
			?>
		</div>
		<div class="mbx-list-view" id="mbx-list-view">
			<!-- Phone only (specs/mailbox_reader_phone_layout.md): the mailbox and
			     folder the list is showing, and the button that opens the rail as a
			     drawer. The reader JS keeps its text in step with the rail, and moves
			     the page's app-bar actions (AI, Actions) into the slot beside it. -->
			<div class="mbx-scope-row">
				<button type="button" class="mbx-scope" id="mbx-scope"
					aria-haspopup="true" aria-expanded="false" aria-controls="mbx-rail">
					<span class="mbx-scope-text">
						<span class="mbx-scope-mailbox" id="mbx-scope-mailbox"></span>
						<span class="mbx-scope-folder" id="mbx-scope-folder"></span>
						<span class="mbx-scope-caret" aria-hidden="true">&#9662;</span>
					</span>
					<span class="mbx-badge" id="mbx-scope-unread" hidden></span>
				</button>
				<div class="mbx-scope-actions" id="mbx-scope-actions">
					<!-- Reveals the search line under the row; the reader JS keeps it
					     immediately left of the Actions menu once that has moved here. -->
					<button type="button" class="btn btn-secondary mbx-scope-search" id="mbx-scope-search"
						aria-label="Search mail" title="Search mail" aria-pressed="false"
						aria-controls="mbx-search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></button>
				</div>
			</div>
			<div class="mbx-list-header">
				<!-- Toolbar over the list, Gmail's placement: the select-all box and
				     its selection menu, then Refresh, then the bulk actions that
				     appear only once something is ticked. The reader JS fills
				     #mbx-select-panel and #mbx-bulk; the protection chip trails the
				     row for a mailbox that has a level worth naming. -->
				<div class="mbx-list-tools">
					<span class="mbx-selectall">
						<input type="checkbox" id="mbx-select-all" class="mbx-check-input"
							aria-label="Select all conversations">
						<button type="button" id="mbx-select-caret" class="mbx-select-caret"
							aria-haspopup="true" aria-expanded="false" aria-label="Selection options">&#9662;</button>
						<div class="mbx-select-panel" id="mbx-select-panel" hidden></div>
					</span>
					<button type="button" id="mbx-refresh" class="mbx-toolbtn" title="Refresh" aria-label="Refresh"></button>
					<span class="mbx-tool-sep" id="mbx-tool-sep" hidden aria-hidden="true"></span>
					<div class="mbx-bulk" id="mbx-bulk" hidden></div>
					<span class="mbx-select-count" id="mbx-select-count" hidden></span>
					<span id="mbx-level-chip" class="mbx-level-badge" hidden></span>
				</div>
				<!-- Search sits in the middle of the list header, centred between the
				     toolbar and the compose button. -->
				<div class="mbx-searchbar">
					<input type="search" id="mbx-search" class="mbx-search" placeholder="Search mail…" autocomplete="off">
				</div>
				<div class="mbx-list-header-actions">
					<button type="button" id="mbx-new-message" class="mbx-new-btn" hidden>+ New message</button>
				</div>
			</div>
			<ul id="mbx-threads" class="mbx-threads"></ul>
			<div class="mbx-list-footer">
				<button type="button" id="mbx-more" class="mbx-more" hidden>Load more</button>
			</div>
		</div>

		<div class="mbx-read-view" id="mbx-read-pane">
			<div class="mbx-thread" id="mbx-thread"></div>
		</div>
	</section>
	<!-- The right column: one slot a plugin docks a panel into (the joinery_ai
	     panel today), and the reader's own member-context panel (§ Phase 5) —
	     who the correspondent is on this platform, admin-only and lazy-filled on
	     thread open. Each panel collapses on its own; the column shows while
	     either has something and becomes a labelled spine when both are
	     collapsed. A docked panel marks itself data-collapsed and fires
	     'joinerypanelcontent' when what it holds changes, which is the whole
	     contract between the column and whatever is in it. Hidden below a width
	     breakpoint. -->
	<aside class="mbx-context" id="mbx-context" hidden>
		<div class="mbx-context-slot" id="mbx-context-ai"></div>
		<div class="mbx-context-slot" id="mbx-context-people" hidden></div>
	</aside>
</div>
<!-- WebAuthn helper for the in-reader vault unlock ceremony (locked-state contract).
     Not deferred: it must define window.JoineryPasskeys before the reader script
     below runs. Same include convention as views/login.php and profile/security.php. -->
<script src="/assets/js/passkeys.js?v=<?php echo @filemtime(PathHelper::getIncludePath('assets/js/passkeys.js')) ?: '1'; ?>"></script>
<!-- An attachment's preview: the window every file on the site is read in, with the
     reader for end-to-end attachments where there are any. -->
<?php echo FilePreview::tags(!empty($opts['fortress'])); ?>
<!-- Download all: a message's attachments zipped in the tab (JoineryZip). -->
<script src="/assets/js/zip-writer.js?v=<?php echo @filemtime(PathHelper::getIncludePath('assets/js/zip-writer.js')) ?: '1'; ?>"></script>
<?php if (!empty($config['attachmentOpeners'])): ?>
<script src="/assets/js/drive-upload.js?v=<?php echo @filemtime(PathHelper::getIncludePath('assets/js/drive-upload.js')) ?: '1'; ?>"></script>
<?php endif; ?>
<script src="<?php echo htmlspecialchars($asset_ver('mail_addresses.js')); ?>"></script>
<?php if (!empty($opts['fortress'])): ?>
<script src="<?php echo htmlspecialchars($asset_ver('mailbox_mime.js')); ?>"></script>
<script src="<?php echo htmlspecialchars($asset_ver('mailbox_filter_match.js')); ?>"></script>
<script src="<?php echo htmlspecialchars($asset_ver('mailbox_fortress.js')); ?>"></script>
<script src="<?php echo htmlspecialchars($asset_ver('mailbox_search.js')); ?>"></script>
<?php endif; ?>
<script src="<?php echo htmlspecialchars($asset_ver('mailbox_reader.js')); ?>"></script>
	<?php
	mailbox_reader_emit_fortress_banner($asset_ver, !empty($opts['fortress']));
	mailbox_reader_emit_relay_pending_banner(!empty($opts['fortress']));
	mailbox_reader_emit_unseal_convergence();
	mailbox_reader_emit_ai_catchup();
}

/**
 * Quiet lowering convergence (specs/mailbox_lowering_unseal.md § 6): when the
 * signed-in user still owns sealed (or pending-parse) rows on domains that no
 * longer seal, loop mailbox/unseal_batch in the background until done. The
 * domain owner already made the decision when they lowered the level — no
 * banner, no prompt. Window closed → the action answers locked and the loop
 * stops silently; the next unlock-and-visit converges the rest.
 */
function mailbox_reader_emit_unseal_convergence(): void {
	$user_id = (int)SessionControl::get_instance()->get_user_id();
	if (!$user_id) {
		return;
	}
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));
	try {
		// "No longer sealed" is the MAILBOX's answer (specs/mailbox_connect_flow.md
		// § D) — the same predicate the unseal pass itself uses, so this probe can
		// never start a loop with nothing to converge, or miss one that has work.
		if (!mailbox_protection_owner_has_unseal_work($user_id)) {
			return;
		}
	} catch (\Throwable $e) {
		return; // a probe failure must never break the reader
	}
	?>
<span hidden data-mbx-unseal-convergence></span>
<?php echo mailbox_reader_tasks_script(); ?>
	<?php
}

/**
 * Catch-up prompt for AI email processing
 * (specs/in_window_deferred_work.md § Catching up).
 *
 * On a sealed domain the AI email features can only run while the owner is
 * signed in with their vault open, so a spell away leaves mail unsummarized.
 * Ordinary background batches clear a small backlog on their own within a
 * session or two — this prompt exists for the case where someone comes back to
 * a pile, and appears only then.
 *
 * The button runs the same deferred-work drains the background batches run,
 * under the same advisory locks, just repeatedly and with the count visible.
 * AI work is the long lane, and it waits while mail is still to be parsed, so
 * a pass that the server says is held by parsing runs a slice drain instead
 * (foreground while the answer says foreground_more). A pass that completes
 * nothing (another tab holds the lock, mid model call) waits a few seconds;
 * after a run of those it stops and says so rather than spin.
 *
 * joinery_ai is looked up defensively: mail works perfectly well with the AI
 * plugin absent or inactive, and the dependency only ever points
 * mailbox <- joinery_ai.
 */
function mailbox_reader_emit_ai_catchup(): void {
	$user_id = (int)SessionControl::get_instance()->get_user_id();
	if (!$user_id) {
		return;
	}
	// Below this, background batches will have it done shortly and a prompt
	// would be noise.
	$threshold = 20;
	$outstanding = 0;
	try {
		$scope_class = PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeVaultScope.php');
		if (!is_file($scope_class)) {
			return;
		}
		require_once($scope_class);
		if (!class_exists('RecipeVaultScope')) {
			return;
		}
		$outstanding = RecipeVaultScope::outstandingItemCount($user_id);
	} catch (\Throwable $e) {
		return; // a probe failure must never break the reader
	}
	if ($outstanding < $threshold) {
		return;
	}
	$label = $outstanding . ' message' . ($outstanding === 1 ? '' : 's');
	?>
<div class="mbx-catchup-banner" data-outstanding="<?php echo (int)$outstanding; ?>">
	<span class="mbx-catchup-text"><?php echo htmlspecialchars($label); ?> waiting to be summarized.</span>
	<span class="mbx-catchup-progress" role="status" aria-live="polite"></span>
	<button type="button" class="mbx-catchup-btn">Catch up</button>
</div>
<?php echo mailbox_reader_tasks_script(); ?>
	<?php
}

/**
 * The script for the reader's background tasks (the unseal loop and the AI
 * catch-up button), once per page.
 */
function mailbox_reader_tasks_script(): string {
	static $done = false;
	if ($done) {
		return '';
	}
	$done = true;
	return PageScript::src('plugins/mailbox/assets/mailbox_reader_tasks.js');
}
