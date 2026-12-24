/*
 * Mailbox Reader — vanilla-JS Gmail-style inbox over the scoped AJAX endpoints.
 * @version 3.32 - an end-to-end draft sent or deleted elsewhere says so too, where its saved files went with it
 * @version 3.31 - the line that says a message goes directly is shown for a message to one person only, and never left over
 *   from the compose before
 * @version 3.30 - a send whose draft was sent or deleted elsewhere says so and keeps what was typed; sent again, it goes
 *   as a new message, once the writer confirms
 * @version 3.29 - a link can open a new message to an address (CFG.composeTo, ?compose=ADDRESS)
 * @version 3.28 - a draft's file is sent as one whose words are saved already, so an upload that ends late puts no older
 *   words back (B549); a page left while its message is on its way asks first, and saves that message as a draft only when
 *   it does go (B547); the sender card is the open conversation's, in whatever order the answers come (B537)
 * @version 3.27 - a conversation that loads late takes nothing over: another conversation, a draft or a list opened
 *   meanwhile stays, and so does a message begun while it loaded (B527)
 * @version 3.26 - a draft being opened is shown only while it is still what the writer went to: a compose, a conversation
 *   or another draft opened meanwhile stays as it is (B517)
 * @version 3.25 - a send belongs to the compose it was pressed in: whatever is opened after, that message goes, whole,
 *   and nothing else (B497); its end closes, clears and reports in its own compose alone, and one that fails with no
 *   compose left is a draft and says so (B498); a sealed draft's save goes on past a file that is refused (B501)
 * @version 3.24 - leaving a compose (closing it, opening another) saves what was written while an earlier save was
 *   still running, each file once, and one hidden by opening a conversation goes on being saved (B482); a draft
 *   discarded during its first save is deleted when that ends (B483)
 * @version 3.23 - a draft's words are saved before its files, each file in a save of its own, and a save that is
 *   refused says so in the compose; a pasted image over a limit is refused at once, as an attached file is (B434)
 * @version 3.22 - an open conversation's heading follows its messages when the vault locks or opens, and a sealed one offers no reply
 * @version 3.21 - MailboxReader.refreshMail(): the list and the unread numbers, for mail this device filed or moved
 * @version 3.20 - the list refresh made when background work finishes asks as background, so it does not keep the unlock window open
 * @version 3.19 - a list row whose shown message you sent names who it went to ("To: Ana, Bob") in place of your own name
 * @version 3.18 - the correspondent panel draws what other plugins record about a member from the answer's sections
 * @version 3.17 - a search that finds nothing says "No mail matches this search." under the all-mail scope note,
 *   which reads as a result ("Results from all mail ...") rather than a search still running
 * @version 3.16 - a PDF attachment's eye opens its pages, drawn in the tab by pdf.js, with Show text for its words;
 *                 the same on every level, Fortress included
 * @version 3.15 - a message with two or more attachments offers Download all: one zip built in the tab, on every level
 * @version 3.14 - Reply and Reply All answer the message's Reply-To when it names one; the message shows a
 *                 Reply-To line when it differs from the sender
 * @version 3.13 - a reply or forward shows its quote in the composer, folded behind Show quoted text, to read,
 *                 trim or delete; left untouched the server still adds the original, edited or removed the
 *                 body is sent as written (quote=in_body)
 * @version 3.12 - an unread message opens expanded wherever it sits in the conversation, and the reload after a
 *                 send marks read what it shows (a reply that arrived mid-compose left the conversation unread)
 * @version 3.11 - every message in a conversation offers Reply / Reply All / Forward (a reply arrow and the ⋮ menu);
 *                 the compose names the message it answers; a reply to your own Sent message goes to its recipients
 * @version 3.10 - a contact whose mail would go by Joinery Direct gets the same fade (contacts pane rows, the Contact card)
 * @version 3.9 - verified-direct shows as a short pale blue fade at the left edge (list row, opened message, compose hint); the star glyph is retired
 * @version 3.8 - the verified-direct line reads Sent Joinery Direct from the signing domain (end to end only on a
 *   Fortress row) and stands in for the sender-check line
 * @version 3.7 - a list read refused because the visitor was signed out says so (joinery-api.js signedOut)
 * @version 3.6 - Open in editor's copy is typed for every format the editor opens (.doc, .xls, .ppt, templates); a
 *   filename's trailing space no longer hides the button
 * @version 3.5 - an end-to-end attachment's text preview is read on this device (MailboxFortress.attachmentText) and its
 *   modal closes when the vault locks; "Open in editor" on an attachment a Drive opener takes saves a copy to the
 *   member's "Mail attachments" folder and opens it (asked first on Private and Fortress mail)
 * @version 3.4 - a list read hands its fortress_pending count to MailboxFortress.showPending: the waiting line
 *   shows it, and mail that arrived while the page was open is opened now
 * @version 3.3 - its page settings come from a JSON block the page writes (no inline script); a read before the block exists is not kept
 * No framework. @version 3.3 — a link can name the mailbox to show (CFG.openMailbox, ?mailbox=N); @version 3.2 — an AI run (done.ai_pipeline) redraws the list like a parse does; @version 3.1 — a drain's redraw leaves a list opened past its first page alone; @version 3.0 — one trip to the step-up ceremony per read budget pause (reviewer2 B2); @version 2.99 — a level-10 account reads every mailbox only after confirming a second factor: the rail offers "Every mailbox (confirm it is you)" or the way to add a factor (mail_access_hardening WP3); @version 2.98 — a read budget pause (requires_stepup) sends the page to confirm it is this person and back; a wait is said where the content would be; @version 2.97 — an all-access viewer with no mailboxes is linked to where one is added; @version 2.96 — Download .eml on every message the server can read (a lean record is rebuilt); @version 2.95 — the conversation's label control acts on the conversation's own mailbox (in the all-mailboxes view too); @version 2.94 — a link from another feature can open a conversation (CFG.openMessage, ?open=N); @version 2.93 — the Spam view offers no "Always allow" or "Not spam" for a message its
 *   sender's domain disowned (spam_disowned): it explains that the domain says the message is not from them
 * @version 2.92 — the contacts pane lists contacts with a pencil each (and one in its
 * header) to the Contacts page; its add/import form and delete button moved there; a quieter locked note
 * @version 2.91 — the Spam view says which step filed a message (spam_reason_text)
 * @version 2.90 — "Load more" no longer repeats the notes above the list
 * (Trash retention, unlock-to-search, search scope, still indexing)
 * @version 2.89 — Trash rows show the received date, like every other list
 * @version 2.88 — relay-sealed mail waiting to be parsed starts the drain at
 * once (`parsing`) and refreshes the list as it lands; the list read no longer parses.
 * @version 2.87 — one fmtDate and one fmtBytes (B1); every multipart post
 *   goes through joineryApi.postForm, keepalive for the unload save (B2); unlockVault()
 *   is the lock chip's unlock only (no second ceremony of its own).
 * @version 2.86 — a context-column slot below a docked panel still loading its
 *   first content (data-loading) waits out of the layout, so the panel's growth shifts nothing.
 * @version 2.85 — the header icons, compose autocomplete and the contacts panel share one
 *   contacts request per mailbox (held 60 s, forgotten on a change here); opening a message asked twice.
 * @version 2.84 — end-to-end (Fortress) compose: drafts are sealed in this browser
 *   (MailboxFortress.saveDraft), a reopened one is opened here, and a send carries the saved parts,
 *   the quote of an end-to-end source and a forward's parts (specs/client_custody_mail.md § R6);
 *   reply chips on an opened end-to-end message; composerHtml() clones into an inert document.
 *   Review of 2026-09-27: opening a draft resets the compose (B1); any custody change starts a new
 *   draft (B3); a Fortress save keeps the text first and shows a failure (B7); upload_count (B6);
 *   the no-module fallback marks a placeholder (B8).
 *   Review by public-html-91: a Fortress save chain finishes after its compose closes (B13); a
 *   vault lock saves and closes an end-to-end compose and empties it (B14); reopening a draft waits
 *   for its own save still in flight (B16).
 * @version 2.83 — a search over only end-to-end mailboxes sends the server no term
 *   (device_only), and a search note no longer re-searches without progress.
 * @version 2.82 — a search over Fortress mail runs on this device (MailboxSearch) and
 *   its hits ride along as device_hits; a note says how far the index has got.
 * @version 2.81 — the Fortress banner's Unlock says why it failed instead of swallowing it.
 * @version 2.80 — an opened Fortress message carries the on-demand AI bar (Summarize, Scan now).
 * @version 2.79 — MailboxReader.refreshList(); the danger banner names the model that judged.
 * @version 2.78 — MailboxReader.currentIsFortress() for the AI panel's own-model section.
 * @version 2.77 — one vault: "Unlock your vault"; the first unlock makes the mail key.
 * @version 2.76 — a reload that reopens the mail vault renders open the first time.
 * @version 2.75 — opening the mail vault clears its banner at once and re-asks
 * the setup verdict past its cache.
 * @version 2.74 — the Fortress list banner is laid out like the setup banner.
 * @version 2.73 — end-to-end (Fortress) rows are opened in this
 * browser by MailboxFortress (mailbox_fortress.js) before the list or a thread
 * renders; their attachments download and preview from bytes opened here, and a
 * mail-vault lock re-renders both from the sealed server copies.
 * @version 2.73 — Send waits for a draft save still running to finish, however
 * long, and its button says it is saving attachments meanwhile; a file refused
 * for size or count stays in the strip as a note and a send asks before going
 * without it.
 * @version 2.72 — a send whose Sent copy could not be stored closes
 * the compose as sent and shows the server's warning; the send no longer posts
 * a form token (the API call carries X-Joinery-Csrf).
 * @version 2.71 — every address in a message header carries a
 * small add-to-contacts icon, shown only while that address is not a contact.
 * @version 2.70 — a message gone from its source server says so
 * above its attachments (source_gone).
 * @version 2.69 — the selection's Labels panel shows what the
 * ticked conversations already carry (ticked / mixed / clear per label) and
 * stays open across changes; the thread re-opened in place after a send keeps
 * its labels ticked.
 *
 * The conversation list updates in place after mutations
 * (specs/implemented/mailbox_reader_list_persistence.md): actions that take rows out of
 * the current view remove exactly those rows (removeThreadRows), everything
 * else re-reads the same view without blanking it first (refreshThreads).
 * Blank-and-rebuild (loadThreads(true)) is reserved for context changes —
 * mailbox/view switches and searches — where the old rows are different mail.
 *
 * Two-pane layout: the main pane swaps between the conversation list and an
 * opened conversation (toggled by the `reading` class on #mbx-reader); a back
 * arrow returns to the list. Visibility is enforced server-side
 * (MailboxViewer/MailboxService); this client only renders what the endpoints
 * return and never decides access.
 */
(function () {
	'use strict';

	var CFG = window.MAILBOX_READER || (window.MAILBOX_READER = (window.joineryPageData && joineryPageData('mailbox-reader-config')) || null) || {};

	var state = {
		aliasId: null,        // null = all accessible (or "All mail" for superadmin)
		folderLabel: 'Inbox', // the open folder's name, as the phone scope bar shows it
		allAccess: false,
		filter: 'all',        // retained for the list endpoint; sectioned view shows all
		lastSection: null,    // last section header emitted (for sectioned rendering)
		search: '',
		page: 1,
		hasMore: false,
		threadKey: null,
		folderId: null,       // null = folder-unfiltered (the mailbox's "All Mail")
		inboxView: true,      // the Inbox view (non-archived); the default landing view
		spamView: false,      // the Spam pseudo-folder (judged-spam, hidden from inbox)
		sentView: false,      // the Sent pseudo-folder (threads carrying an outbound row)
		trashView: false,     // the Trash pseudo-folder (discarded mail, awaiting purge)
		trashRetentionDays: 0, // the purge window the server reported for the Trash view
		mailboxLabel: '',     // the active mailbox label, for composing folder titles
		draftsView: false,    // the Drafts pseudo-mailbox (saved drafts)
		mailboxes: [],
		messages: [],     // messages of the currently-open thread
		// Compose draft state (specs/mailbox_compose_maturity.md § Phase 2).
		draftId: null,        // the saved draft's id once autosaved (null = not yet saved)
		draftAlias: null,     // the From alias id the current compose is bound to
		draftDirty: false,    // unsaved changes since the last autosave
		draftSaving: false,   // an autosave is in flight
		draftAttachments: [], // server-side attachments of a reopened draft (read-only chips)
		fortressDraft: null,  // an end-to-end draft's key and parts (MailboxFortress), else null
		contacts: [],         // the OPEN MAILBOX's contacts (§ Phase 4), for autocomplete
		setupStatus: {},      // alias id → the Setup tab's verdict for that mailbox
		// List multi-select: thread_key → the thread payload of every ticked row.
		// Holding the payload (not just the key) is what lets the toolbar decide
		// which way each action points — Archive vs Move to Inbox, Mark as read vs
		// unread — without re-asking the server for rows it just rendered.
		selected: {},
		lastCheckedKey: null,  // anchor for shift-click range selection
		listContext: ''        // what the list is showing, for the list's aria-label
	};

	// ---- tiny DOM helpers ----
	function $(sel, root) { return (root || document).querySelector(sel); }
	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text != null) n.textContent = text;
		return n;
	}
	// ---- toolbar icons ----
	// Line icons drawn in the same 24-grid, stroke-only style as the paperclip the
	// mount already ships, so the toolbar reads as one set. Keyed by role, not by
	// shape: an action renames without redrawing.
	var ICONS = {
		refresh: '<polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/>'
			+ '<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>',
		archive: '<polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/>'
			+ '<line x1="10" y1="12" x2="14" y2="12"/>',
		inbox: '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/>'
			+ '<path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
		spam: '<polygon points="7.86 2 16.14 2 22 7.86 22 16.14 16.14 22 7.86 22 2 16.14 2 7.86"/>'
			+ '<line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
		notspam: '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
		trash: '<polyline points="3 6 5 6 21 6"/>'
			+ '<path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>'
			+ '<line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/>',
		mailRead: '<path d="M3 9l9-6 9 6v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="3 9 12 15 21 9"/>',
		mailUnread: '<rect x="2" y="4" width="20" height="16" rx="2"/><polyline points="22 6 12 13 2 6"/>',
		folder: '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
		tag: '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/>'
			+ '<line x1="7" y1="7" x2="7.01" y2="7"/>',
		restore: '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>',
		addContact: '<path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/>'
			+ '<line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/>',
		added: '<polyline points="20 6 9 17 4 12"/>'
	};

	function iconSvg(name) {
		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
			+ ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
			+ (ICONS[name] || '') + '</svg>';
	}

	// A toolbar icon button: the icon carries the meaning, the title/aria-label
	// carry the words.
	function toolBtn(icon, label, danger, onClick) {
		var b = el('button', 'mbx-toolbtn' + (danger ? ' danger' : ''));
		b.type = 'button';
		b.title = label;
		b.setAttribute('aria-label', label);
		b.innerHTML = iconSvg(icon);
		b.addEventListener('click', function (e) { e.stopPropagation(); onClick(e); });
		return b;
	}

	// ── The timestamp ladder ───────────────────────────────────────────────
	//
	// A timestamp answers a different question as mail ages. Minutes old, what
	// matters is how long ago; earlier today, the clock time; this year, roughly
	// when in the day and on what date; older than that, just the date. So the
	// format coarsens in four steps — under an hour, under twelve hours, under
	// six months, and beyond (specs/mailbox_timestamp_ladder.md).
	//
	// The clock is composed here rather than delegated to toLocaleTimeString:
	// the ladder names am/pm, and a locale that prefers 24-hour would render
	// "15:45" beside "3pm Jan 3" one row down. The MONTH name still comes from
	// the viewer's locale, which is where the real translation value is.

	function ampm(d) { return d.getHours() < 12 ? 'am' : 'pm'; }
	function hour12(d) { return d.getHours() % 12 || 12; }
	function pad2(n) { return (n < 10 ? '0' : '') + n; }

	/** 3:45 pm — the clock, for something earlier the same half-day. */
	function clockTime(d) { return hour12(d) + ':' + pad2(d.getMinutes()) + ' ' + ampm(d); }

	/** 3pm — the hour alone; on an older message the minute is noise. */
	function hourOfDay(d) { return hour12(d) + ampm(d); }

	/** Jan 3, in the viewer's locale. */
	function monthDay(d) { return d.toLocaleDateString([], { month: 'short', day: 'numeric' }); }

	/**
	 * Six calendar months before $now. JavaScript rolls a short month over
	 * (Aug 31 minus six months lands on Mar 2 or 3), which can move the boundary
	 * by a day — immaterial for choosing a display format, and not worth the
	 * clamping code it would cost to avoid.
	 */
	function sixMonthsBefore(now) {
		var d = new Date(now.getTime());
		d.setMonth(d.getMonth() - 6);
		return d;
	}

	function fmtTime(iso) {
		if (!iso) return '';
		// DB times are UTC ISO strings; every comparison below is in local time.
		var d = new Date(iso.replace(' ', 'T') + 'Z');
		if (isNaN(d.getTime())) return iso;
		var now = new Date();
		var minutes = Math.floor((now.getTime() - d.getTime()) / 60000);

		// Under a minute, and anything dated ahead of now. Clock skew between
		// this browser and the server routinely puts a just-arrived message a few
		// seconds into the future, and "-1 minutes ago" reads as a bug; for the
		// reader's purpose the message is current either way.
		if (minutes < 1) return 'just now';
		if (minutes < 60) return minutes + (minutes === 1 ? ' minute ago' : ' minutes ago');
		if (minutes < 720) return clockTime(d);
		if (d >= sixMonthsBefore(now)) return hourOfDay(d) + ' ' + monthDay(d);
		return monthDay(d) + ', ' + d.getFullYear();
	}

	// A calendar date in the viewer's own timezone — for a purge date, where the
	// day is the whole point and the hour is noise.
	function fmtDate(iso) {
		if (!iso) return '';
		var d = new Date(String(iso).replace(' ', 'T') + 'Z');
		if (isNaN(d.getTime())) return iso;
		var opts = { month: 'short', day: 'numeric' };
		if (d.getFullYear() !== new Date().getFullYear()) { opts.year = 'numeric'; }
		return d.toLocaleDateString([], opts);
	}

	// The reader's endpoints are /api/v1 actions, called through the shared
	// joineryApi transport. apiGet keeps its query-string call convention: it
	// parses the query off the configured action URL into a JSON body.
	//
	// It REJECTS on failure rather than resolving {}. A request that did not
	// answer is not the same fact as a mailbox holding nothing, and a caller
	// that cannot tell them apart states the wrong one confidently — a failed
	// list read rendered as "No conversations.", which reads as data loss on a
	// mailbox full of mail. Every caller handles its own failure below.
	function apiGet(url, extra) {
		var qpos = url.indexOf('?');
		var base = qpos === -1 ? url : url.slice(0, qpos);
		var payload = {};
		if (qpos !== -1) {
			new URLSearchParams(url.slice(qpos + 1)).forEach(function (v, k) { payload[k] = v; });
		}
		if (extra) Object.assign(payload, extra);
		return joineryApi.post(base, payload);
	}
	function apiAction(payload) {
		var body = { action: payload.action };
		if (payload.aliasId != null) body.alias_id = String(payload.aliasId);
		if (payload.threadKey != null) body.thread_key = payload.threadKey;
		if (payload.threadKeys) body.thread_keys = payload.threadKeys.map(String);
		if (payload.ids) body.ids = payload.ids.map(function (id) { return String(id); });
		if (payload.folderId != null) body.folder_id = String(payload.folderId);
		if (payload.present != null) body.present = payload.present ? '1' : '0';
		if (payload.name != null) body.name = String(payload.name);
		return joineryApi.post(CFG.actionUrl, body).catch(function () { return {}; });
	}

	// ---- end-to-end (Fortress) rows (specs/client_custody_mail.md § R4) ----
	// A Fortress row arrives with its content under `sealed`; MailboxFortress opens
	// it here before anything renders. With no Fortress mailbox visible the module
	// is not loaded, and a stray sealed row (one mid-way through a level change)
	// shows a placeholder rather than an empty line.
	function fortressReady() { return !!(CFG.fortress && window.MailboxFortress); }
	function fortressList(data) {
		if (fortressReady()) return MailboxFortress.openList(data);
		((data && data.threads) || []).forEach(function (t) {
			if (t && t.sealed) { t.snippet = 'End-to-end encrypted.'; t.fortress_placeholder = true; }
		});
		return data;
	}
	function fortressThread(data) {
		if (fortressReady()) return MailboxFortress.openThread(data);
		((data && data.messages) || []).forEach(function (m) {
			if (m && m.sealed) { m.body_plain = 'End-to-end encrypted.'; m.attachments = []; m.fortress_placeholder = true; }
		});
		return data;
	}
	// The banner a locked vault puts above a list or a thread: one button runs
	// the one unlock, which also makes the mail key on first use
	// (specs/one_vault_experience.md § R4). The session opening
	// re-renders the list and the open thread (the joinery:vault-scope-unlocked
	// listener in init).
	function fortressUnlockBanner(tag, text, label) {
		var banner = el(tag, 'mbx-unlock-banner');
		banner.appendChild(el('span', 'mbx-unlock-text', text));
		var btn = el('button', 'mbx-unlock-btn', label || 'Unlock your vault');
		btn.type = 'button';
		btn.addEventListener('click', async function () {
			btn.disabled = true;
			try {
				if (await MailboxFortress.unlock()) { return; }
			} catch (e) { /* cancelled or failed: the button comes back */ }
			btn.disabled = false;
		});
		banner.appendChild(btn);
		return banner;
	}
	// A Fortress mailbox in view (the open one, or any of them under All mail)
	// and the vault shut: say so above the list, sealed rows or none. With no
	// mail key yet, mail to the mailbox is held until one exists; the first
	// unlock here makes it, silently (specs/one_vault_experience.md § R4).
	// Search over Fortress mail runs on this device (MailboxSearch, § R5): its
	// hits ride along with the server's search as device_hits.
	function deviceSearchInView() {
		return fortressReady() && !!window.MailboxSearch && MailboxSearch.supported() && fortressMailboxInView();
	}
	// Every mailbox in view is end-to-end: the search term stays in this browser.
	// Sent with the hits it would tell the server which of these messages hold
	// that word, and the server can search none of them anyway.
	function fortressOnlyInView() {
		if (!fortressReady()) return false;
		// An all-access viewer's All mailboxes also holds unmatched mail, which
		// is in no listed mailbox and which the server searches by the term.
		if (state.aliasId == null && state.allAccess) return false;
		var inView = (state.mailboxes || []).filter(function (m) {
			return state.aliasId == null || String(m.alias_id) === String(state.aliasId);
		});
		return inView.length > 0 && inView.every(function (m) { return m.security_level === 'fortress'; });
	}
	function deviceSearchNote(r) {
		var st = (r && r.status) || {};
		var li = el('li', 'mbx-search-scope-note mbx-device-search-note');
		var text;
		if (st.failed === 'unsupported') {
			li.appendChild(el('span', null, "This browser can't search end-to-end encrypted mail."));
			return li;
		}
		if (st.failed === 'storage') {
			li.appendChild(el('span', null, "Search couldn't save its index in this browser, so end-to-end encrypted mail was not searched."));
			return li;
		}
		if (st.failed) {
			text = 'Search on this device stopped (' + st.failed + '). Reload the page to try again, or rebuild it.';
		} else if (st.building) {
			text = 'Indexing mail on this device: ' + Math.min(st.indexed, st.total).toLocaleString() + ' of '
				+ st.total.toLocaleString() + '. Results so far.';
		} else {
			text = 'End-to-end encrypted mail was searched on this device.';
		}
		li.appendChild(el('span', null, text + ' '));
		var again = el('button', 'mbx-device-search-btn', 'Rebuild');
		again.type = 'button';
		again.title = 'Build this browser\'s search index again from your mail';
		again.addEventListener('click', function () {
			again.disabled = true;
			MailboxSearch.rebuild().then(function () { refreshThreads(); }, function () { again.disabled = false; });
		});
		var drop = el('button', 'mbx-device-search-btn', 'Remove from this browser');
		drop.type = 'button';
		drop.title = 'Delete the search index this browser keeps; your next search here builds it again';
		drop.addEventListener('click', function () {
			drop.disabled = true;
			MailboxSearch.remove().then(function () { li.remove(); }, function () { drop.disabled = false; });
		});
		li.appendChild(again);
		li.appendChild(drop);
		return li;
	}
	function fortressMailboxInView() {
		return (state.mailboxes || []).some(function (m) {
			if (m.security_level !== 'fortress') return false;
			return state.aliasId == null || String(m.alias_id) === String(state.aliasId);
		});
	}
	// Laid out like the setup banner ("This mailbox needs attention"): a title,
	// the reason, and the one button that fixes it.
	function showFortressListBanner(listEl, seq) {
		if (!fortressReady() || !fortressMailboxInView()) return;
		MailboxFortress.ready().then(function () {
			return MailboxFortress.isOpen() ? null : MailboxFortress.isSetUp();
		}).then(function (setUp) {
			if (setUp === null && MailboxFortress.isOpen()) return;   // reopened by a reload's resume
			if (seq !== listSeq || MailboxFortress.isOpen()) return;   // a newer list, or opened meanwhile
			var li = el('li', 'mbx-setup-banner mbx-fortress-banner');
			var body = el('div', 'mbx-setup-banner-body');
			body.appendChild(el('span', 'mbx-setup-banner-title', setUp === false
				? 'Unlock your vault to receive mail here' : 'This mailbox is end-to-end encrypted'));
			body.appendChild(el('span', 'mbx-setup-banner-reason', setUp === false
				? 'This mailbox is end-to-end encrypted. Mail to it is held until you unlock your vault here once, '
					+ 'which makes the key only your devices can open.'
				: 'Unlock your vault to read it.'));
			li.appendChild(body);
			var btn = el('button', 'mbx-setup-banner-btn', 'Unlock your vault');
			btn.type = 'button';
			btn.addEventListener('click', async function () {
				btn.disabled = true;
				try {
					if (await MailboxFortress.unlock()) { return; }   // the unlock listener re-renders
				} catch (e) {
					// A cancel is the person's choice; anything else is said, not swallowed.
					var msg = (e && e.message) || '';
					if (msg && !/cancel/i.test(msg)) {
						if (window.JoineryModal) JoineryModal.alert(msg); else alert(msg);
					}
				}
				btn.disabled = false;
			});
			li.appendChild(btn);
			listEl.insertBefore(li, listEl.firstChild);
		});
	}

	function fortressDownload(a) {
		if (a.fortress_locked) {
			// Opening the vault re-renders the thread with real chips.
			MailboxFortress.unlock().catch(function () {});
			return;
		}
		MailboxFortress.download(a).catch(function (err) {
			alert((err && err.message) || 'This attachment could not be opened.');
		});
	}

	// ---- vault unlock (locked-state contract) ----
	// A locked/pending row arrives with cleartext metadata and a neutral "Sealed
	// message" placeholder; any content action (open a thread, search, download,
	// sending-lock compose) runs the built passkey ceremony and then re-runs the
	// original request without navigation (specs/mailbox_security_levels.md § 4).
	function apiV1(action, payload) {
		return joineryApi.post(action, payload || {});
	}

	// Run the passkey unlock ceremony; resolves true on success. Delegates to
	// the shared platform ceremony (assets/js/vault-lock.js) when it's loaded,
	// so the header lock chip and the presence beacon stay in sync with
	// reader-initiated unlocks; the inline ceremony is the fallback for a page
	// without the chip. selfUnlocking suppresses the generic vault-unlocked
	// refresh listener while a reader action is about to re-run itself with
	// fresher state.
	var selfUnlocking = false;
	async function unlockVault() {
		selfUnlocking = true;
		try {
			// The lock chip's module is on every page of someone who holds a vault
			// (PublicPageBase), so without it there is no vault of theirs to open —
			// an admin with none, reading a locked mailbox in the admin reader.
			if (!window.JoineryVaultLock) {
				alert('This mail opens with its reader\'s vault, and you have no vault to unlock here.');
				return false;
			}
			return await JoineryVaultLock.unlock();
		} finally {
			selfUnlocking = false;
		}
	}

	// Presence is site-wide, not mail-page-only: the vault-presence beacon
	// (assets/js/vault-presence.js, included by the page header for signed-in
	// users) beats vault_heartbeat from EVERY Joinery page while a window is
	// open, so navigating away from the reader never ends the window. The
	// reader only announces state changes to it. With the beacon absent the
	// window simply stays unmonitored (idle TTL + caps still apply) — never a
	// false lock.
	function startHeartbeat() {
		if (window.JoineryVaultPresence) JoineryVaultPresence.start();
	}
	function stopHeartbeat() {
		if (window.JoineryVaultPresence) JoineryVaultPresence.stop();
	}

	// ---- mailbox switcher (left rail) ----

	/** The rail's "every mailbox" row for a level-10 account yet to confirm, or null. */
	function oversightRow(state) {
		if (state !== 'needs_stepup' && state !== 'needs_second_factor') { return null; }
		var li = el('li', 'mbx-mailbox mbx-oversight');
		var link = el('a', 'mbx-mailbox-addr');
		if (state === 'needs_stepup') {
			link.textContent = 'Every mailbox (confirm it is you)';
			link.href = '/profile/verify-stepup?return=' + encodeURIComponent(location.pathname + location.search + location.hash);
			li.title = 'Reading mailboxes you are not a member of needs a fresh confirmation that it is you.';
		} else {
			link.textContent = 'Every mailbox (needs a second factor)';
			link.href = '/profile/security';
			li.title = 'Reading mailboxes you are not a member of needs a second factor on your account. Add one under Security.';
		}
		li.appendChild(link);
		return li;
	}

	function renderMailboxes(data) {
		state.allAccess = !!data.all_access;
		state.mailboxes = data.mailboxes || [];
		// A sealed mailbox with an open window (sealed but not locked) means a
		// live unlock window — make sure the presence beacon is beating.
		var anyOpen = state.mailboxes.some(function (m) {
			return m.security_level && m.security_level !== 'standard' && !m.locked;
		});
		if (anyOpen) { startHeartbeat(); }
		var list = $('#mbx-mailboxes');
		list.innerHTML = '';

		// The rail lists WHERE MAIL LIVES and nothing else. Drafts is a folder inside
		// each mailbox (renderFolderRail), and Contacts is the right-hand panel — both
		// belong to a mailbox, so neither is a sibling of one.
		state.mailboxes.forEach(function (m) {
			list.appendChild(mailboxItem(m.address, m.alias_id, m.unread, m.folders));
		});
		// Unmatched, ONE BOX PER DOMAIN: catch-all mail seals to its domain's owner, so
		// a single lumped box could hold mail sealed to several different people and
		// state no honest protection level.
		//
		// A box is offered whenever it holds anything at all, live OR discarded. Hiding
		// an emptied box also hides its trash, because Trash is scoped to the selected
		// box — that made deleted mail unreachable through the UI even though it was
		// still there (specs/mailbox_unmatched_sealing.md).
		if (state.allAccess && Array.isArray(data.unmatched)) {
			data.unmatched.forEach(function (u) {
				if (!(u.total > 0 || u.trashed > 0)) { return; }
				var li = mailboxItem('Unmatched · ' + u.domain, 'unmatched:' + u.domain_id, u.unread, []);
				li.title = 'Mail for ' + u.domain + ' that matched no mailbox';
				list.appendChild(li);
			});
		}
		// A level-10 account reads every mailbox only after confirming a second
		// factor (mail_access_hardening WP3). Until then the rail says so, with
		// the way to confirm, or the way to add a factor when there is none.
		var oversight = oversightRow(data.oversight);
		if (oversight) { list.appendChild(oversight); }

		// Highlight current selection + render the active mailbox's folder rail.
		highlightMailbox();
		renderFolderRail();
		// The switcher data is what says how a mailbox is protected, so the chip
		// beside the list title can only be right once this has run. The phone
		// scope bar's unread count comes from the same data, so it follows too.
		updateLevelChip();
		renderScopeBar();

		// New message is only ever composable when the viewer has at least one
		// accessible mailbox to send as (canCompose, mirrored client-side).
		var newBtn = $('#mbx-new-message');
		if (newBtn) newBtn.hidden = !state.mailboxes.length;
	}

	// ---- list context + protection chip ----
	// What the list is showing is said by the rail (the selected mailbox and
	// folder are highlighted there), so the list header carries the toolbar
	// instead of a name. The context still names the list for a screen reader,
	// which has no rail highlight to read.
	function setListContext(text) {
		state.listContext = text || '';
		var list = $('#mbx-threads');
		if (list) list.setAttribute('aria-label', state.listContext || 'Conversations');
		updateLevelChip();
		renderScopeBar();
	}

	// ---- phone scope bar + rail drawer (specs/mailbox_reader_phone_layout.md) ----
	// Below the phone breakpoint the rail is a drawer and the scope bar is what
	// the rail highlight is on a desktop: the mailbox and folder the list shows.
	// It is fed from the state the rail already keeps, so it can never disagree
	// with it. The elements exist in every layout; CSS decides whether they show.
	function renderScopeBar() {
		var bar = $('#mbx-scope');
		if (!bar) return;
		$('#mbx-scope-mailbox').textContent = state.mailboxLabel || 'All mail';
		$('#mbx-scope-folder').textContent = state.folderLabel || 'Inbox';
		// Unread follows the switcher data, exactly as the rail badge does; an
		// unmatched pseudo-box is not in that list and shows no count.
		var unread = 0;
		state.mailboxes.forEach(function (m) {
			if (String(m.alias_id) === String(state.aliasId)) { unread = m.unread || 0; }
		});
		var badge = $('#mbx-scope-unread');
		badge.hidden = !(unread > 0);
		badge.textContent = unread > 0 ? String(unread) : '';
	}

	// On a phone the page's app-bar actions (the AI button, the Actions menu)
	// sit on the scope row instead of under a page title, and the app bar is
	// marked so the CSS can drop it. The nodes themselves move — the AI panel
	// keeps its anchor — and move back when the viewport widens again. The
	// same hook places the two list-header pieces that outlive the header on a
	// phone (the header itself only shows for a selection or an open search):
	// New message becomes a floating pill at the foot of the list, and the
	// protection chip joins the scope row.
	var PHONE = window.matchMedia ? window.matchMedia('(max-width: 768px)') : null;
	function placeAppBarActions() {
		var phone = !!(PHONE && PHONE.matches);
		var bar = document.querySelector('.jy-app-bar');
		var source = bar && bar.querySelector('.jy-app-bar-action');
		var slot = $('#mbx-scope-actions');
		if (source && slot) {
			var search = $('#mbx-scope-search');
			var moved = Array.prototype.filter.call(phone ? source.childNodes : slot.childNodes,
				function (n) { return n !== search; });
			moved.forEach(function (n) { (phone ? slot : source).appendChild(n); });
			// The search icon sits immediately left of the Actions menu.
			var actions = slot.querySelector('.jy-actions-dropdown');
			if (search && actions) { slot.insertBefore(search, actions); }
			bar.classList.toggle('mbx-app-bar-moved', phone);
		}
		var newBtn = $('#mbx-new-message');
		if (newBtn) {
			(phone ? $('#mbx-list-view') : document.querySelector('.mbx-list-header-actions')).appendChild(newBtn);
			newBtn.classList.toggle('mbx-fab', phone);
		}
		var chip = $('#mbx-level-chip');
		if (chip) {
			(phone ? document.querySelector('.mbx-scope-text') : $('.mbx-list-tools')).appendChild(chip);
		}
	}

	// Phone: the search line is folded away until asked for. Closing it with a
	// term in the box cancels the search — a hidden filter would leave the list
	// silently narrowed.
	function toggleSearch() {
		var reader = $('#mbx-reader');
		var open = !reader.classList.contains('search-open');
		reader.classList.toggle('search-open', open);
		$('#mbx-scope-search').setAttribute('aria-pressed', open ? 'true' : 'false');
		var input = $('#mbx-search');
		if (open) { input.focus(); return; }
		if (input.value || state.search) {
			input.value = '';
			state.search = '';
			loadThreads(true);
		}
	}

	function railOpen() {
		return $('#mbx-reader').classList.contains('rail-open');
	}

	function openRail() {
		if (railOpen()) { return; }
		$('#mbx-reader').classList.add('rail-open');
		$('#mbx-scope').setAttribute('aria-expanded', 'true');
		enterHistory('mbxRail');   // phone Back closes the drawer, not the reader
	}

	// Idempotent: a pick inside the drawer closes it directly AND hands back the
	// history entry, whose popstate closes it again a moment later.
	function closeRail(fromHistory) {
		if (!railOpen()) { return; }
		$('#mbx-reader').classList.remove('rail-open');
		$('#mbx-scope').setAttribute('aria-expanded', 'false');
		if (!fromHistory) { leaveHistory('mbxRail'); }
	}

	function updateLevelChip() {
		var chip = $('#mbx-level-chip');
		if (!chip) return;
		var level = '';
		var addons = [];
		// Only a single open mailbox has a level to state. The all-mail view spans
		// mailboxes that may differ, and a Drafts folder holds compose scratch rather
		// than delivered mail.
		if (!state.draftsView && state.aliasId != null) {
			state.mailboxes.forEach(function (m) {
				if (String(m.alias_id) !== String(state.aliasId)) return;
				if (m.security_level && m.security_level !== 'standard') {
					level = m.security_level;
					addons = m.protection_addons || [];
				}
			});
		}
		// "Private+" when an add-on is on; hover names them.
		chip.hidden = !level;
		chip.textContent = level
			? level.charAt(0).toUpperCase() + level.slice(1) + (addons.length ? '+' : '') : '';
		chip.className = 'mbx-level-badge' + (level ? ' mbx-level-' + level : '');
		chip.title = level
			? 'Mail protection level (set on the domain)' + (addons.length ? '. Extra protection: ' + addons.join(', ') : '')
			: '';
	}

	// True for a real mailbox id (a positive serial) as opposed to a pseudo-box such as
	// an `unmatched:{domain_id}` entry. Anything that needs a grant, a signature, a
	// contact store or a Drafts folder is gated on this.
	function isRealMailbox(aliasId) {
		return aliasId != null && aliasId !== '' && !isNaN(Number(aliasId)) && Number(aliasId) > 0;
	}

	function mailboxItem(label, aliasId, unread, folders) {
		var li = el('li', 'mbx-mailbox');
		li.dataset.alias = (aliasId == null ? '' : String(aliasId));
		li._folders = folders || [];
		var addr = el('span', 'mbx-mailbox-addr', label);
		li.appendChild(addr);
		var badge = el('span', 'mbx-badge' + (unread ? '' : ' zero'), String(unread || 0));
		li.appendChild(badge);
		li.addEventListener('click', function () { selectMailbox(aliasId, label); });
		return li;
	}

	// ---- folder rail (membership-driven, under the active mailbox) ----
	function activeMailboxLi() {
		var cur = (state.aliasId == null ? '' : String(state.aliasId));
		var hit = null;
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-mailbox'), function (li) {
			if (li.dataset.alias === cur) hit = li;
		});
		return hit;
	}

	function renderFolderRail() {
		// Remove any prior rail, then render the active mailbox's rail: "All Mail"
		// (folder-unfiltered root), any tracked IMAP folders, and the "Spam" and
		// "Trash" views. Both are always present — they read a column (the verdict,
		// the delete time), not folder membership, so they work for local and IMAP
		// mailboxes alike.
		var prior = $('#mbx-folder-rail');
		if (prior) prior.parentNode.removeChild(prior);

		var li = activeMailboxLi();
		if (!li) return;
		var folders = li._folders || [];

		var ul = el('ul', 'mbx-folders');
		ul.id = 'mbx-folder-rail';
		// Inbox (non-archived) is the default; All Mail shows everything, archived
		// included. Tracked IMAP folders and the Spam view follow.
		ul.appendChild(folderItem('inbox', 'Inbox'));
		// Sent reads the direction column, so like Spam and Trash it is always
		// present — a conversation the member started is findable by where it
		// came from, not only by scrolling All Mail.
		ul.appendChild(folderItem('sent', 'Sent'));
		// Drafts sits inside the mailbox it composes from: every draft is bound to a
		// From mailbox at save time, so it always has exactly one place to live. A
		// pseudo-box (unmatched) has no From identity and so gets no Drafts folder.
		if (isRealMailbox(state.aliasId)) {
			var draftCount = 0;
			state.mailboxes.forEach(function (m) {
				if (String(m.alias_id) === String(state.aliasId)) { draftCount = m.drafts || 0; }
			});
			ul.appendChild(folderItem('drafts', 'Drafts', draftCount));
		}
		ul.appendChild(folderItem(null, 'All Mail'));
		folders.forEach(function (f) { ul.appendChild(folderItem(f.id, f.name)); });
		ul.appendChild(folderItem('spam', 'Spam'));
		ul.appendChild(folderItem('trash', 'Trash'));
		li.parentNode.insertBefore(ul, li.nextSibling);
		highlightFolder();
	}

	function folderItem(folderId, name, badge) {
		var li = el('li', 'mbx-folder');
		li.dataset.folder = (folderId == null ? '' : String(folderId));
		li.appendChild(el('span', 'mbx-folder-name', name));
		// A count only where one is meaningful; Drafts is the only folder that carries
		// one, and it shows even at zero so the folder never looks broken when emptied.
		if (badge != null) {
			li.appendChild(el('span', 'mbx-badge' + (badge ? '' : ' zero'), String(badge)));
		}
		li.addEventListener('click', function (e) {
			e.stopPropagation();
			selectFolder(folderId, name);
		});
		return li;
	}

	function highlightFolder() {
		var cur = state.draftsView ? 'drafts'
			: state.spamView ? 'spam'
			: state.sentView ? 'sent'
			: state.trashView ? 'trash'
			: state.inboxView ? 'inbox'
			: (state.folderId == null ? '' : String(state.folderId));
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-folder'), function (li) {
			li.classList.toggle('active', li.dataset.folder === cur);
		});
	}

	function selectFolder(folderId, name) {
		closeThread();                    // leave any open conversation → show the list
		closeRail();                      // a pick from the phone drawer closes it
		state.draftsView = false;
		state.inboxView = false;
		state.spamView = false;
		state.sentView = false;
		state.trashView = false;
		if (folderId === 'inbox') {
			state.inboxView = true;
			state.folderId = null;
		} else if (folderId === 'drafts') {
			// The mailbox's own Drafts folder — its alias stays selected, so the list
			// is this mailbox's drafts alone rather than every mailbox's at once.
			state.draftsView = true;
			state.folderId = null;
		} else if (folderId === 'spam') {
			state.spamView = true;
			state.folderId = null;
		} else if (folderId === 'sent') {
			state.sentView = true;
			state.folderId = null;
		} else if (folderId === 'trash') {
			state.trashView = true;
			state.folderId = null;
		} else {
			state.folderId = folderId;    // null = All Mail; a number = a tracked folder
		}
		state.folderLabel = state.inboxView ? 'Inbox' : (name || 'All Mail');
		// Inbox is the mailbox's default, so its title is just the mailbox; the other
		// views append their name.
		setListContext((state.mailboxLabel || 'All mail')
			+ (state.inboxView ? '' : ' / ' + (name || 'All Mail')));
		highlightFolder();
		loadThreads(true);
	}

	function highlightMailbox() {
		var cur = (state.aliasId == null ? '' : String(state.aliasId));
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-mailbox'), function (li) {
			if (li.dataset.alias === undefined) return;
			li.classList.toggle('active', li.dataset.alias === cur && li.style.cursor !== 'default');
		});
	}

	// Remember the last-opened mailbox so a page refresh returns to it instead of
	// snapping to whatever sorts first (the rail order shifts as unread changes).
	var LAST_MAILBOX_KEY = 'mbx.lastAlias';
	function rememberMailbox(aliasId) {
		try { window.localStorage.setItem(LAST_MAILBOX_KEY, String(aliasId)); } catch (e) {}
	}
	function recallMailbox() {
		try { return window.localStorage.getItem(LAST_MAILBOX_KEY); } catch (e) { return null; }
	}

	function selectMailbox(aliasId, label) {
		closeThread();                    // leave any open conversation → show the list
		closeRail();                      // a pick from the phone drawer closes it
		rememberMailbox(aliasId);
		state.aliasId = aliasId;
		state.draftsView = false;
		state.folderId = null;            // reset to the folder-unfiltered view
		state.inboxView = true;           // default to the Inbox (non-archived) view
		state.spamView = false;
		state.sentView = false;
		state.trashView = false;
		state.mailboxLabel = label || 'All mail';
		state.folderLabel = 'Inbox';
		setListContext(state.mailboxLabel);
		highlightMailbox();
		renderFolderRail();
		// The contacts panel follows the mailbox: switching boxes must not leave the
		// previous mailbox's contacts on screen (they are a different store).
		refreshContactsPanel();
		loadThreads(true);
		// Host surface for page-level components (the AI panel): the reader's
		// context moved, so anything rendered against the open mailbox refreshes.
		document.dispatchEvent(new CustomEvent('joineryareacontextchange'));
	}

	// The address of the mailbox currently open in the rail, or '' when the view
	// is not one real mailbox (All mail, Drafts, an unmatched pseudo-box). The
	// AI panel's getContext reads this — see JoineryAiPanel.mount in the member
	// mount.
	function currentMailboxAddress() {
		if (!isRealMailbox(state.aliasId)) return '';
		var address = '';
		state.mailboxes.forEach(function (m) {
			if (String(m.alias_id) === String(state.aliasId)) { address = m.address || ''; }
		});
		return address;
	}
	// Whether the mailbox open in the rail is end-to-end encrypted (Fortress).
	// The AI panel's "Your AI, your model" section shows only then.
	function currentMailboxIsFortress() {
		if (!isRealMailbox(state.aliasId)) return false;
		return (state.mailboxes || []).some(function (m) {
			return String(m.alias_id) === String(state.aliasId) && m.security_level === 'fortress';
		});
	}
	// A soft refresh of the list — selection kept — for a page component that
	// changed what a row shows (a summary the owner's own model just wrote).
	function refreshList() { listLoad(true, true); }
	// The same, with the unread numbers beside the mailboxes: for a component
	// that filed new mail or moved some (mailbox_fortress.js).
	function refreshMail() { refreshMailboxes(); refreshList(); }
	window.MailboxReader = { currentAddress: currentMailboxAddress, currentIsFortress: currentMailboxIsFortress,
		refreshList: refreshList, refreshMail: refreshMail };

	// ---- setup banner ----
	// The Setup tab's own verdict for the open mailbox, fetched once per mailbox
	// and remembered for the page's life (the endpoint caches it server-side too,
	// so a reload is not a fresh round of DNS lookups). A mailbox that is all
	// green says nothing at all: silence is the normal state, so a banner means
	// something when it appears.
	//
	// Only ever asked for a single open mailbox. All mail has no one mailbox to check,
	// a Drafts folder holds nothing delivered, and the member mount has no
	// setupUrlBase — mail setup is operator work.
	function setupCheckable() {
		return !!CFG.setupUrlBase && isRealMailbox(state.aliasId) && !state.draftsView;
	}

	// Ask (or re-use the answer) and paint. `fresh` forces a re-run server-side;
	// `reask` keeps the server's memory but skips this page's, for when the
	// answer may have changed under us (see the visibility handler).
	function updateSetupBanner(fresh, reask) {
		if (!setupCheckable()) return;
		var aliasId = state.aliasId;
		var known = state.setupStatus[aliasId];
		if (known && !fresh && !reask) { paintSetupBanner(aliasId, known); return; }
		joineryApi.post(CFG.setupStatusUrl, { alias_id: String(aliasId), fresh: fresh ? '1' : '0' })
			.then(function (data) {
				state.setupStatus[aliasId] = data || {};
				paintSetupBanner(aliasId, state.setupStatus[aliasId]);
			})
			.catch(function () { /* an unanswered check is not a verdict — stay quiet */ });
	}

	// The banner sits where the first conversation would be — the one place in
	// the reader an operator is already looking, and the place an empty inbox
	// raises the question the banner answers.
	function paintSetupBanner(aliasId, status) {
		// The list may have moved on while the check ran.
		if (String(aliasId) !== String(state.aliasId) || !setupCheckable()) return;
		var listEl = $('#mbx-threads');
		// The Fortress banner shares the look, not the slot (showFortressListBanner).
		var existing = $('.mbx-setup-banner:not(.mbx-fortress-banner)', listEl);
		if (existing) listEl.removeChild(existing);
		if (!status || status.status !== 'attention') return;

		var li = el('li', 'mbx-setup-banner');
		var body = el('div', 'mbx-setup-banner-body');
		body.appendChild(el('span', 'mbx-setup-banner-title', 'This mailbox needs attention'));
		body.appendChild(el('span', 'mbx-setup-banner-reason',
			(status.label ? status.label + ': ' : '') + (status.reason || '')));
		li.appendChild(body);
		var link = el('a', 'mbx-setup-banner-btn', 'Check setup');
		link.href = status.url || (CFG.setupUrlBase + encodeURIComponent(aliasId));
		li.appendChild(link);
		listEl.insertBefore(li, listEl.firstChild);
	}

	function refreshMailboxes() {
		// A failed switcher read leaves the rail exactly as it was — repainting it
		// from nothing would empty the mailbox list the reader navigates by.
		return apiGet(CFG.mailboxesUrl).then(renderMailboxes).catch(function () {});
	}

	// ---- list multi-select (Gmail-style) ----
	// A row's checkbox ticks its conversation; the toolbar above the list then acts
	// on the whole selection in ONE request (thread_keys[]), so a bulk archive is a
	// single round trip and a single scope check. The selection is keyed by
	// thread_key, which survives "Load more" appending rows beneath it and is
	// cleared whenever the list is rebuilt from scratch (a new view, a search, a
	// refresh — anything where the rows underneath may no longer be the same mail).

	function selectedKeys() { return Object.keys(state.selected); }
	function selectedThreads() {
		return selectedKeys().map(function (k) { return state.selected[k]; });
	}

	// Checkboxes wherever a bulk action can land — every list view renders
	// conversations, and a Drafts folder gets them for delete alone.
	function selectionAvailable() { return true; }

	function clearSelection() {
		state.selected = {};
		state.lastCheckedKey = null;
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-thread-item'), function (li) {
			li.classList.remove('selected');
			var cb = li.querySelector('.mbx-check-input');
			if (cb) cb.checked = false;
		});
		syncSelectionUI();
	}

	function setRowSelected(li, t, on) {
		if (on) { state.selected[t.thread_key] = t; }
		else { delete state.selected[t.thread_key]; }
		li.classList.toggle('selected', on);
		var cb = li.querySelector('.mbx-check-input');
		if (cb) cb.checked = on;
	}

	function renderedRows() {
		return Array.prototype.slice.call(document.querySelectorAll('#mbx-threads .mbx-thread-item'));
	}

	// Shift-click selects the run between the last box touched and this one — the
	// one interaction that makes "select these forty" bearable.
	function onRowCheckClick(t, li, e) {
		var box = li.querySelector('.mbx-check-input');
		var on = box ? box.checked : !state.selected[t.thread_key];
		if (e.shiftKey && state.lastCheckedKey && state.lastCheckedKey !== t.thread_key) {
			var rows = renderedRows();
			var from = -1, to = -1;
			rows.forEach(function (r, i) {
				if (r._thread && r._thread.thread_key === state.lastCheckedKey) from = i;
				if (r === li) to = i;
			});
			if (from !== -1 && to !== -1) {
				var lo = Math.min(from, to), hi = Math.max(from, to);
				for (var i = lo; i <= hi; i++) {
					if (rows[i]._thread) setRowSelected(rows[i], rows[i]._thread, on);
				}
			} else {
				setRowSelected(li, t, on);
			}
		} else {
			setRowSelected(li, t, on);
		}
		state.lastCheckedKey = t.thread_key;
		syncSelectionUI();
	}

	// Paint everything that depends on how much is ticked: the select-all box's
	// three states, the count, and which bulk actions are on offer.
	function syncSelectionUI() {
		var rows = renderedRows();
		var count = selectedKeys().length;

		var all = $('#mbx-select-all');
		if (all) {
			all.disabled = !selectionAvailable() || !rows.length;
			all.checked = count > 0 && count >= rows.length;
			all.indeterminate = count > 0 && count < rows.length;
		}
		var caret = $('#mbx-select-caret');
		if (caret) caret.hidden = !selectionAvailable();

		var label = $('#mbx-select-count');
		if (label) {
			label.hidden = count === 0;
			label.textContent = count === 1 ? '1 selected' : count + ' selected';
		}
		var sep = $('#mbx-tool-sep');
		if (sep) sep.hidden = count === 0;
		renderBulkActions();
	}

	// The bulk toolbar, rebuilt per selection because what a selection can do
	// depends on where it is (Trash restores, Spam un-spams) and on what is in it
	// (an all-archived selection moves to the Inbox; an all-read one marks unread).
	function renderBulkActions() {
		var bar = $('#mbx-bulk');
		if (!bar) return;
		bar.innerHTML = '';
		var keys = selectedKeys();
		bar.hidden = !keys.length;
		if (!keys.length) return;

		var threads = selectedThreads();

		// A bulk action fires on the click. Mail actions undo by doing the opposite —
		// Delete lands in Trash, Archive comes back from All Mail — so a dialog in
		// front of every one of them is a step charged to every use to guard against
		// a mistake the next click already fixes.
		if (state.draftsView) {
			// A draft is not a conversation: it is deleted through the draft endpoint,
			// so delete is the only bulk action the Drafts view can honestly offer.
			bar.appendChild(toolBtn('trash', 'Delete drafts', true, function () {
				Promise.all(threads.map(function (t) {
					return joineryApi.post(CFG.draftDeleteUrl, { draft_id: String(t.latest_id) })
						.catch(function () { });
				})).then(function () { afterBulk(keys); });
			}));
			return;
		}

		if (state.trashView) {
			bar.appendChild(toolBtn('restore', 'Restore', false, function () {
				bulkAction('restore');
			}));
			bar.appendChild(toolBtn('trash', 'Delete forever', true, function () {
				bulkAction('purge');
			}));
			return;
		}

		// Archive / Move to Inbox — a selection that is already entirely archived can
		// only come back, so the icon points the one way that does anything.
		if (!state.spamView) {
			var allArchived = threads.every(function (t) { return !!t.any_archived; });
			bar.appendChild(allArchived
				? toolBtn('inbox', 'Move to Inbox', false, function () { bulkAction('unarchive'); })
				: toolBtn('archive', 'Archive', false, function () { bulkAction('archive'); }));
		}

		// No spam reporting in the Sent view — the selection is the member's own
		// outbound mail, and a verdict on it means nothing.
		if (!state.sentView) {
			bar.appendChild(state.spamView
				? toolBtn('notspam', 'Not spam', false, function () { bulkAction('mark_not_spam'); })
				: toolBtn('spam', 'Report spam', false, function () { bulkAction('mark_spam'); }));
		}

		bar.appendChild(toolBtn('trash', 'Delete', true, function () {
			bulkAction('delete');
		}));

		bar.appendChild(el('span', 'mbx-tool-sep'));

		// One read/unread control, pointing wherever the selection isn't: anything
		// unread in it reads as "mark these read".
		var anyUnread = threads.some(function (t) { return (t.unread_count || 0) > 0; });
		bar.appendChild(anyUnread
			? toolBtn('mailRead', 'Mark as read', false, function () { bulkAction('mark_read'); })
			: toolBtn('mailUnread', 'Mark as unread', false, function () { bulkAction('mark_unread'); }));

		// Move / Labels, only for a single open mailbox with tracked folders — the
		// aggregate views span mailboxes whose folder sets are different things.
		var folderCtl = bulkFolderControl();
		if (folderCtl) {
			bar.appendChild(el('span', 'mbx-tool-sep'));
			bar.appendChild(folderCtl);
		}
	}

	// Fire one action over the whole selection. Actions that take their rows out
	// of the current view remove exactly those rows; anything else re-reads the
	// same view in place, keeping the ticks that still apply
	// (specs/implemented/mailbox_reader_list_persistence.md).
	function bulkAction(action) {
		var keys = selectedKeys();
		if (!keys.length) return;
		var removes = bulkRemoves(action);
		apiAction({ action: action, threadKeys: keys, aliasId: state.aliasId })
			.then(function () { afterBulk(removes ? keys : null); });
	}

	// Whether this action removes the acted rows from the CURRENT view.
	function bulkRemoves(action) {
		switch (action) {
			case 'delete': case 'purge': case 'restore':
			case 'mark_spam':
				return true;
			case 'mark_not_spam':
				return false;             // a disowned message stays in Spam: re-read the list
			case 'archive':
				return state.inboxView;   // in All Mail an archived row stays put
			default:
				return false;             // unarchive, read/unread, folder ops
		}
	}

	function afterBulk(removedKeys) {
		refreshMailboxes();
		if (removedKeys && removedKeys.length) { removeThreadRows(removedKeys); }
		else { refreshThreads(); }
	}

	// A list row's custom labels (label_ids on the thread payload), read and
	// kept current by both Labels panels so a row ticked in the list agrees with
	// the conversation it opens into.
	function threadHasLabel(t, labelId) {
		return (t.label_ids || []).some(function (id) { return String(id) === String(labelId); });
	}
	function setThreadLabel(t, labelId, present) {
		var ids = (t.label_ids || []).filter(function (id) { return String(id) !== String(labelId); });
		if (present) { ids.push(labelId); }
		t.label_ids = ids;
	}

	/**
	 * Move/Labels for the selection. Same panel as the open conversation's control
	 * (shared markup and CSS). A label's box reads the selection the way Gmail's
	 * does: ticked when every selected conversation carries it, mixed
	 * (indeterminate) when some do, clear when none does — each row's label_ids
	 * comes with the list. Ticking puts all of them in; clearing takes all of
	 * them out. A change updates the rows in hand and leaves the panel open, so
	 * several labels can be set in one visit. Returns null outside a single
	 * mailbox's scope.
	 *
	 * A mailbox with no labels yet still gets the control: the panel's New label…
	 * field is the only place a label is made, so hiding the button on an empty
	 * mailbox is hiding the way to fill it.
	 */
	function bulkFolderControl() {
		if (state.aliasId == null || isNaN(Number(state.aliasId))) return null;
		var info = mailboxFolders(state.aliasId);

		var keys = selectedKeys();
		var threads = selectedThreads();
		var wrap = el('div', 'mbx-folder-ctl');
		var btn = toolBtn(info.exclusive ? 'folder' : 'tag',
			info.exclusive ? 'Move to' : 'Labels', false, function (e) {
				var willOpen = panel.hidden;
				closeAllFolderPanels();
				closeAllKebabs();
				panel.hidden = !willOpen;
				if (willOpen) { keepPanelOnScreen(panel); }
			});
		var panel = el('div', 'mbx-folder-panel');
		panel.hidden = true;

		info.folders.forEach(function (f) {
			if (info.exclusive) {
				var item = el('div', 'mbx-folder-opt', f.name);
				item.addEventListener('click', function () {
					panel.hidden = true;
					apiAction({ action: 'set_membership', threadKeys: keys, aliasId: state.aliasId,
						folderId: f.id, present: true }).then(function () { afterBulk(null); });
				});
				panel.appendChild(item);
			} else {
				var lab = el('label', 'mbx-folder-opt');
				var cb = document.createElement('input');
				cb.type = 'checkbox';
				var carrying = threads.filter(function (t) { return threadHasLabel(t, f.id); }).length;
				cb.checked = carrying > 0 && carrying === threads.length;
				cb.indeterminate = carrying > 0 && carrying < threads.length;
				cb.addEventListener('change', function () {
					// A mixed box becomes ticked on click: "all of these", never
					// "none of these" — the browser leaves checked=true, and
					// present follows it.
					var present = cb.checked;
					cb.disabled = true;
					apiAction({ action: 'set_membership', threadKeys: keys, aliasId: state.aliasId,
						folderId: f.id, present: present })
						.then(function () {
							cb.disabled = false;
							cb.indeterminate = false;
							cb.checked = present;
							threads.forEach(function (t) { setThreadLabel(t, f.id, present); });
							refreshMailboxes();
							// Taking the open label off the selection takes its rows
							// out of this view; nothing else changes what the list shows.
							if (!present && state.folderId != null && String(state.folderId) === String(f.id)) {
								afterBulk(keys);
							}
						});
				});
				lab.appendChild(cb);
				lab.appendChild(el('span', null, ' ' + f.name));
				lab.appendChild(labelTrashBtn(f, state.aliasId, panel, function () {
					afterLabelDelete(f, function () { afterBulk(null); renderBulkActions(); });
				}));
				panel.appendChild(lab);
			}
		});

		var newRow = el('div', 'mbx-folder-newrow');
		var input = document.createElement('input');
		input.type = 'text';
		input.placeholder = info.exclusive ? 'New folder…' : 'New label…';
		input.className = 'mbx-folder-newinput';
		var addBtn = el('button', 'mbx-folder-newbtn', '+');
		addBtn.type = 'button';
		var submit = function () {
			var name = input.value.trim();
			if (name === '') { input.focus(); return; }
			addBtn.disabled = true;
			apiAction({ action: 'create_folder', threadKeys: keys, aliasId: state.aliasId, name: name })
				.then(function (resp) {
					addBtn.disabled = false;
					if (!resp || !resp.folder) { alert('Could not create the label.'); return; }
					input.value = '';
					panel.hidden = true;
					afterBulk(null);
				});
		};
		addBtn.addEventListener('click', submit);
		input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); submit(); } });
		newRow.appendChild(input);
		newRow.appendChild(addBtn);
		panel.appendChild(newRow);

		// Clicks inside stay inside — the document handler dismisses open panels.
		panel.addEventListener('click', function (e) { e.stopPropagation(); });
		wrap.appendChild(btn);
		wrap.appendChild(panel);
		return wrap;
	}

	// The select-all menu (Gmail's caret): the bulk selections worth having as one
	// click rather than as forty.
	var SELECT_PRESETS = [
		{ label: 'All',       match: function () { return true; } },
		{ label: 'None',      match: null },
		{ label: 'Read',      match: function (t) { return !(t.unread_count > 0); } },
		{ label: 'Unread',    match: function (t) { return t.unread_count > 0; } },
		{ label: 'Starred',   match: function (t) { return !!t.any_starred; } },
		{ label: 'Unstarred', match: function (t) { return !t.any_starred; } }
	];

	function applySelectPreset(preset) {
		if (!preset.match) { clearSelection(); return; }
		renderedRows().forEach(function (li) {
			if (li._thread) setRowSelected(li, li._thread, !!preset.match(li._thread));
		});
		state.lastCheckedKey = null;
		syncSelectionUI();
	}

	// ---- thread list (center) ----
	function buildListQuery() {
		var p = new URLSearchParams();
		if (state.draftsView) {
			// A mailbox's Drafts folder: this mailbox's own drafts. The alias rides
			// along so the server scopes to it; with none selected the server falls
			// back to every accessible mailbox. Always the viewer's own drafts, never
			// a co-grantee's. No other filters apply to compose scratch.
			p.set('drafts', '1');
			if (state.aliasId != null) p.set('alias_id', String(state.aliasId));
			p.set('page', String(state.page));
			return CFG.listUrl + '?' + p.toString();
		}
		if (state.aliasId != null) p.set('alias_id', String(state.aliasId));
		if (state.filter === 'unread') p.set('unread_only', '1');
		if (state.filter === 'starred') p.set('starred_only', '1');
		if (state.search) { p.set('q', state.search); }
		if (state.trashView) { p.set('trash', '1'); }
		else if (state.spamView) { p.set('spam', '1'); }
		else if (state.sentView) { p.set('sent', '1'); }
		else if (state.folderId != null) { p.set('folder_id', String(state.folderId)); }
		else if (state.inboxView) { p.set('inbox', '1'); }
		p.set('page', String(state.page));
		return CFG.listUrl + '?' + p.toString();
	}

	// Gmail-style section labels, keyed by the server-provided `section` bucket.
	var SECTION_LABELS = { unread: 'Unread', starred: 'Starred', other: 'Everything else' };

	// In-place list updates (specs/implemented/mailbox_reader_list_persistence.md): a hard
	// load (loadThreads) is for context changes — the old rows are different
	// mail, so blank first. A soft refresh (refreshThreads) is for mutations in
	// the SAME view: the rows stay on screen until the response arrives, then
	// swap in one synchronous pass — no flash, scroll kept, surviving ticks kept.
	// One token covers every list load so a stale response never paints over a
	// newer one.
	var listSeq = 0;

	function loadThreads(reset) { listLoad(reset, false); }
	function refreshThreads() { listLoad(true, true); }

	// background: the page refreshes on its own (background work finished),
	// not because the person did anything, so the read is not activity.
	function listLoad(reset, soft, background) {
		if (reset) { state.page = 1; state.lastSection = null; }
		var listEl = $('#mbx-threads');
		if (reset && !soft) {
			// A rebuilt list is different mail — a selection made against the old rows
			// must not survive into it. "Load more" appends, so it keeps its ticks.
			state.selected = {};
			state.lastCheckedKey = null;
			listEl.innerHTML = '';
			listEl.appendChild(loadingRow());
		}
		var seq = ++listSeq;
		var deviceSearch = null;
		var searching = state.search && !state.draftsView;
		var onDevice = searching && deviceSearchInView();
		var fortressOnly = searching && fortressOnlyInView();
		var request = (onDevice || fortressOnly)
			? (onDevice ? MailboxSearch.hits(state.search) : Promise.resolve(null)).then(function (r) {
				deviceSearch = onDevice ? r : { status: { failed: 'unsupported' } };
				var extra = (r && typeof r.packed === 'string') ? { device_hits: r.packed } : null;
				if (fortressOnly) {
					// No term leaves the browser; with the vault shut the list is
					// empty under the unlock banner.
					extra = extra || { device_hits: '' };
					extra.device_only = '1';
					extra.q = '';
				}
				if (background) { extra = Object.assign(extra || {}, { background: '1' }); }
				return apiGet(buildListQuery(), extra);
			})
			: apiGet(buildListQuery(), background ? { background: '1' } : null);
		request.then(fortressList).then(function (data) {
			if (seq !== listSeq) { return; }   // superseded by a newer load
			if (soft) {
				// Keep only the ticks the refreshed list still shows — rows re-tick
				// themselves from state.selected as they render.
				var present = {};
				(data.threads || []).forEach(function (t) { present[t.thread_key] = true; });
				selectedKeys().forEach(function (k) { if (!present[k]) { delete state.selected[k]; } });
				if (state.lastCheckedKey && !present[state.lastCheckedKey]) { state.lastCheckedKey = null; }
			}
			if (reset) { listEl.innerHTML = ''; state.lastSection = null; }
			(data.threads || []).forEach(function (t) {
				// The list arrives ordered by section, so emit a header each time the
				// bucket changes — works seamlessly across paginated "Load more" calls.
				var section = t.section || 'other';
				if (section !== state.lastSection) {
					listEl.appendChild(sectionHeader(section));
					state.lastSection = section;
				}
				listEl.appendChild(threadRow(t));
			});
			// Every note pinned above the rows is drawn on a reset render only: "Load
			// more" appends the next page below what is there, and the notes from the
			// first page are still on screen.
			if (reset && data.search_locked) {
				// A search over a sealed mailbox with no open window — prompt unlock,
				// then re-run the same query.
				var row = el('li', 'mbx-unlock-banner');
				row.appendChild(el('span', 'mbx-unlock-text', 'Unlock to search sealed mail.'));
				var sbtn = el('button', 'mbx-unlock-btn', 'Unlock');
				sbtn.type = 'button';
				sbtn.addEventListener('click', async function () {
					sbtn.disabled = true;
					if (await unlockVault()) { refreshThreads(); } else { sbtn.disabled = false; }
				});
				row.appendChild(sbtn);
				listEl.insertBefore(row, listEl.firstChild);
			}
			if (reset) { showFortressListBanner(listEl, seq); }
			if (reset && data.search_scope === 'all_mail') {
				// The Inbox tab is open but the search covered All Mail (archived
				// and sent included) — say so, or a hit outside the Inbox looks
				// like it leaked in from nowhere.
				listEl.insertBefore(el('li', 'mbx-search-scope-note',
					'Results from all mail, including archived and sent.'), listEl.firstChild);
			}
			if (deviceSearch && reset) {
				listEl.insertBefore(deviceSearchNote(deviceSearch), listEl.firstChild);
			}
			if (reset && data.search_indexing) {
				// The index does not cover the whole mailbox yet (it catches up in
				// the background while the vault is open) — without this, mail the
				// index has not reached would read as mail that does not exist.
				var left = data.search_indexing.remaining || 0;
				var irow = el('li', 'mbx-indexing-banner');
				irow.appendChild(el('span', 'mbx-indexing-text',
					'Still indexing this mailbox for search ('
					+ left.toLocaleString() + ' message' + (left === 1 ? '' : 's')
					+ ' to go) — results may be incomplete.'));
				listEl.insertBefore(irow, listEl.firstChild);
			}
			// The scope note describes results; on its own it is no answer, so a
			// search that found nothing still says so beneath it.
			if (!listEl.querySelector(':scope > :not(.mbx-search-scope-note)')) {
				listEl.appendChild(emptyRow(searching ? 'No mail matches this search.'
					: state.trashView ? 'Trash is empty.'
					: state.sentView ? 'No sent mail.' : 'No conversations.'));
			}
			// The retention line sits above whatever the list holds, empty included —
			// an empty Trash is exactly when someone wonders where it all went.
			if (reset && state.trashView) {
				state.trashRetentionDays = data.trash_retention_days || 0;
				listEl.insertBefore(trashNoteRow(), listEl.firstChild);
			}
			// Setup banner above everything, including the unlock prompt and the
			// empty-list row — an unfinished mailbox is why the list is empty.
			// Only on a reset render; "Load more" appends below what is there.
			if (reset) { updateSetupBanner(false); }
			state.hasMore = !!data.has_more;
			$('#mbx-more').hidden = !state.hasMore;
			syncSelectionUI();
			// Relay-sealed mail is waiting for this open vault to parse it. The list
			// showed those rows sealed rather than wait on the parse; start it now,
			// not after the beacon's quiet period — the rows fill in as it lands.
			if (data.parsing && window.JoineryVaultPresence && JoineryVaultPresence.drainNow) {
				JoineryVaultPresence.drainNow();
			}
			// End-to-end mail a relay sealed to this person's key lists nowhere
			// until their browser opens it and the server files it (Inbox or
			// Junk); the waiting line counts it, and an open vault opens it now.
			if (reset && fortressReady() && MailboxFortress.showPending) {
				MailboxFortress.showPending(data.fortress_pending || 0);
			}
		}).catch(function (err) {
			if (seq !== listSeq) { return; }
			if (err && err.data && err.data.read_budget_paused && err.data.requires_stepup && !justSteppedUp()) {
				goStepUp();
				return;
			}
			// The read failed. Say that — an unanswered request must never render
			// as an empty mailbox. "Load more" leaves the rows it already has, and a
			// soft refresh keeps everything on screen: a list that has mail is never
			// blanked because a refresh failed.
			if (soft) {
				var prior = listEl.querySelector('.mbx-list-refresh-error');
				if (prior) { prior.remove(); }
				var notice = errorRow(
					(err && err.signedOut) ? err.message
						: 'Could not refresh this mailbox' + (err && err.status ? ' (' + err.status + ')' : '') + '.',
					function () { refreshThreads(); }, err);
				notice.classList.add('mbx-list-refresh-error');
				listEl.insertBefore(notice, listEl.firstChild);
				syncSelectionUI();
				return;
			}
			if (reset) { listEl.innerHTML = ''; }
			listEl.appendChild(errorRow(
				(err && err.signedOut) ? err.message
					: 'Could not load this mailbox' + (err && err.status ? ' (' + err.status + ')' : '') + '.',
				function () { listLoad(reset, soft); }, err));
			$('#mbx-more').hidden = true;
			syncSelectionUI();
		});
	}

	// The one line the Trash view says about itself: how long things stay, and — on
	// a mailbox that pulls from a source server — that restore and delete-forever
	// act here, not there.
	function trashNoteRow() {
		var li = el('li', 'mbx-trash-note');
		var days = state.trashRetentionDays;
		var text = days > 0
			? 'Mail here is permanently deleted ' + days + ' days after you delete it.'
			: 'Mail here is kept until you delete it permanently.';
		var hit = state.mailboxes.filter(function (m) {
			return String(m.alias_id) === String(state.aliasId);
		})[0];
		if (hit && hit.has_feed) {
			text += ' Restoring brings a message back here and leaves the copy on the source server alone.';
		}
		li.textContent = text;
		return li;
	}

	function sectionHeader(section) {
		var li = el('li', 'mbx-section', SECTION_LABELS[section] || section);
		li.dataset.section = section;   // removal recomputes the append cursor from this
		return li;
	}

	// Surgical update (specs/implemented/mailbox_reader_list_persistence.md): an action whose
	// only effect on the current view is that rows leave it takes them out of the
	// DOM directly — no refetch, no flash, scroll and the remaining ticks intact.
	function removeThreadRows(keys) {
		var listEl = $('#mbx-threads');
		keys.forEach(function (k) {
			delete state.selected[k];
			if (state.lastCheckedKey === k) { state.lastCheckedKey = null; }
			var rows = renderedRows();
			for (var i = 0; i < rows.length; i++) {
				if (rows[i]._thread && rows[i]._thread.thread_key === k) { rows[i].remove(); break; }
			}
		});
		// A header with no rows under it labels nothing. Banners and notes sit
		// above the first header, so "next sibling isn't a thread row" is exact.
		Array.prototype.forEach.call(listEl.querySelectorAll('.mbx-section'), function (h) {
			var n = h.nextElementSibling;
			if (!n || !n.classList.contains('mbx-thread-item')) { h.remove(); }
		});
		// Keep the "Load more" append cursor honest about the last section shown.
		var headers = listEl.querySelectorAll('.mbx-section');
		state.lastSection = headers.length ? headers[headers.length - 1].dataset.section : null;
		if (!listEl.querySelector('.mbx-thread-item')) {
			if (state.hasMore) { refreshThreads(); }
			else if (!listEl.querySelector('.mbx-loading')) {
				listEl.appendChild(emptyRow(state.trashView ? 'Trash is empty.'
					: state.sentView ? 'No sent mail.' : 'No conversations.'));
			}
		}
		syncSelectionUI();
	}

	function loadingRow() { var li = el('li', 'mbx-loading', 'Loading…'); return li; }
	function emptyRow(text) { var li = el('li', 'mbx-loading', text); return li; }

	// A list that could not be read says so, and offers the retry — never the
	// empty-state wording, which would claim the mail is gone.
	// err: the rejected call; a recorded server error adds "Report a problem".
	function errorRow(text, retry, err) {
		var li = el('li', 'mbx-loading mbx-load-error');
		li.appendChild(el('span', 'mbx-load-error-text', text));
		var report = window.joineryApi.reportLink(err);
		if (report) { li.appendChild(report); }
		if (retry) {
			var btn = el('button', 'mbx-unlock-btn', 'Retry');
			btn.type = 'button';
			btn.addEventListener('click', function () { btn.disabled = true; retry(); });
			li.appendChild(btn);
		}
		return li;
	}

	// Mail providers where the person is the identity and the domain says nothing:
	// a bare address here falls back to the local part, not to 'Gmail'.
	var CONSUMER_MAIL_DOMAINS = {
		'gmail': 1, 'googlemail': 1, 'outlook': 1, 'hotmail': 1, 'live': 1, 'msn': 1,
		'yahoo': 1, 'ymail': 1, 'aol': 1, 'icloud': 1, 'me': 1, 'mac': 1,
		'proton': 1, 'protonmail': 1, 'pm': 1, 'fastmail': 1, 'hey': 1, 'zoho': 1,
		'gmx': 1, 'web': 1, 'mail': 1, 'yandex': 1, 'qq': 1, '163': 1, '126': 1
	};

	// Registry-ish second levels, so example.co.uk yields 'example' and not 'co'.
	var REGISTRY_SECOND_LEVELS = {
		'co': 1, 'com': 1, 'net': 1, 'org': 1, 'edu': 1, 'gov': 1, 'ac': 1, 'or': 1, 'ne': 1
	};

	// Mailboxes no person owns. A role address is infrastructure, so its local part is
	// never the identity — the sending organization is, even at a consumer provider:
	// no-reply@notify.proton.me is Proton writing to you, not somebody named No-Reply.
	var ROLE_LOCAL_PARTS = {
		'noreply': 1, 'donotreply': 1, 'notify': 1, 'notification': 1, 'notifications': 1,
		'alert': 1, 'alerts': 1, 'bounce': 1, 'bounces': 1, 'postmaster': 1,
		'mailerdaemon': 1, 'abuse': 1, 'webmaster': 1, 'root': 1, 'support': 1,
		'help': 1, 'info': 1, 'billing': 1, 'sales': 1, 'admin': 1, 'contact': 1
	};

	// A role mailbox by name: exact match on the punctuation-stripped local part, or a
	// no-reply marker anywhere in it (AmericanExpress-no-reply, DOTServicesnoreply).
	function isRoleLocalPart(local) {
		var key = String(local).toLowerCase().replace(/[^a-z0-9]+/g, '');
		if (ROLE_LOCAL_PARTS[key]) return true;
		return key.indexOf('noreply') !== -1 || key.indexOf('donotreply') !== -1;
	}

	// True when the address sits BELOW a domain rather than at it (notify.proton.me vs
	// proton.me). A personal mailbox is never at a subdomain of its provider, so this
	// is what separates a provider's own outbound infrastructure from its users.
	function hasSubdomain(host) {
		var parts = String(host).toLowerCase().split('.').filter(Boolean);
		if (parts.length < 2) return false;
		parts.pop();
		if (parts.length > 1 && REGISTRY_SECOND_LEVELS[parts[parts.length - 1]]) {
			parts.pop();
		}
		return parts.length > 1;
	}

	// 'jeremy.tunnell' -> 'Jeremy Tunnell', 'e-trade' -> 'E-Trade'.
	function titleCase(label) {
		return label.replace(/[._+]+/g, ' ')
			.replace(/\s+/g, ' ')
			.trim()
			.replace(/(^|[\s-])([a-z])/g, function (all, lead, ch) { return lead + ch.toUpperCase(); });
	}

	// The organization label out of a host: accounts.google.com -> 'google',
	// mail.notifications.example.co.uk -> 'example'. Taking the LAST remaining
	// label after the public suffix drops infrastructure subdomains for free.
	function orgLabel(host) {
		var parts = String(host).toLowerCase().split('.').filter(Boolean);
		if (parts.length < 2) return parts[0] || '';
		parts.pop();                                                  // the TLD
		if (parts.length > 1 && REGISTRY_SECOND_LEVELS[parts[parts.length - 1]]) {
			parts.pop();                                              // a ccTLD's second level
		}
		return parts[parts.length - 1] || '';
	}

	// Pull a human display name from a "Name <addr>" / bare-address sender string,
	// hiding the email address (it stays on the row's hover title and on the open
	// message). With no display name the sending ORGANIZATION is the identity —
	// hello@fireworks.ai reads as 'Fireworks', not 'hello' — except at a consumer
	// mail provider, where the local part is the only identity there is. That
	// exception holds only for what could actually be a person's mailbox: a role
	// address, or one below the provider's own domain, is the company writing.
	function senderName(raw) {
		if (!raw) return '(unknown)';
		raw = String(raw).trim();
		var m = /^\s*"?([^"<]*?)"?\s*<[^>]+>\s*$/.exec(raw);
		if (m && m[1].trim()) return m[1].trim();

		var addr = raw.replace(/^[^<]*</, '').replace(/>.*$/, '').trim() || raw;
		var at = addr.lastIndexOf('@');
		if (at < 1) return addr.replace(/[<>]/g, '').trim() || '(unknown)';

		var local = addr.slice(0, at);
		var host = addr.slice(at + 1);
		var org = orgLabel(host);
		if (!org) return titleCase(local) || local;
		var personal = CONSUMER_MAIL_DOMAINS[org] && !hasSubdomain(host) && !isRoleLocalPart(local);
		return personal ? (titleCase(local) || local) : titleCase(org);
	}

	// The open message shows name AND address — the address is what survived DKIM,
	// and a display name is only ever as trustworthy as the domain behind it. The
	// stored form quotes the name; render it unquoted.
	// The bare address out of a From header, lowercased — what an "allow this
	// sender" rule matches on, and what the Spam banner names so the user sees the
	// address rather than only the display name a spoofer chooses freely.
	function senderAddress(raw) {
		if (!raw) return '';
		raw = String(raw).trim();
		var m = /<([^>]+)>/.exec(raw);
		var addr = (m ? m[1] : raw).trim();
		return addr.indexOf('@') > 0 ? addr.toLowerCase() : '';
	}

	function senderFull(raw) {
		if (!raw) return '(unknown)';
		raw = String(raw).trim();
		var m = /^\s*"([^"]*)"\s*(<[^>]+>)\s*$/.exec(raw);
		return m ? (m[1].trim() + ' ' + m[2]) : raw;
	}

	function threadRow(t) {
		var li = el('li', 'mbx-thread-item' + (t.unread_count > 0 ? ' unread' : ''));
		li.dataset.threadKey = t.thread_key;
		li._thread = t;                  // the payload the toolbar reads when ticked

		// Select box, left of the star (Gmail's column order). A click here ticks
		// the row rather than opening it, and shift-click takes the run from the
		// last box touched.
		if (selectionAvailable()) {
			if (state.selected[t.thread_key]) {
				li.classList.add('selected');
				// A soft refresh re-renders a still-ticked row from fresh data; the
				// toolbar must read the same fresh payload, not the tick-time one.
				state.selected[t.thread_key] = t;
			}
			var check = el('span', 'mbx-thread-check');
			var cb = document.createElement('input');
			cb.type = 'checkbox';
			cb.className = 'mbx-check-input';
			cb.checked = !!state.selected[t.thread_key];
			cb.setAttribute('aria-label', 'Select conversation');
			// Click, not change: it carries shiftKey, which the range select needs.
			// The browser has already toggled this box by the time the handler runs,
			// so its new state IS the intent — never preventDefault here, or the
			// clicked box alone would snap back while its row stayed picked.
			cb.addEventListener('click', function (e) {
				e.stopPropagation();
				onRowCheckClick(t, li, e);
			});
			// The target is the circle around the box, not the 13-pixel box itself
			// (see .mbx-thread-check): a click anywhere in it ticks the row, carrying
			// shiftKey so a range select works from the padding too. A click on the
			// box itself never reaches here — its own handler stops it — so this
			// cannot double-toggle.
			check.addEventListener('click', function (e) {
				e.stopPropagation();
				if (e.target === cb) return;
				cb.checked = !cb.checked;
				onRowCheckClick(t, li, e);
			});
			check.appendChild(cb);
			li.appendChild(check);
		}

		var star = el('span', 'mbx-thread-star' + (t.any_starred ? ' on' : ''), '★');
		star.title = t.any_starred ? 'Unstar' : 'Star';
		star.addEventListener('click', function (e) {
			e.stopPropagation();
			var turnOn = !t.any_starred;
			apiAction({ action: turnOn ? 'star' : 'unstar', threadKey: t.thread_key, aliasId: state.aliasId })
				.then(function () {
					t.any_starred = turnOn;
					star.classList.toggle('on', turnOn);
					refreshMailboxes();
					// A ticked row that just changed its star changes what the
					// "Starred" preset would pick, so keep the toolbar honest.
					if (state.selected[t.thread_key]) { syncSelectionUI(); }
				});
		});
		li.appendChild(star);

		// Verified-direct row (docs/joinery_direct.md § Mail): a short pale blue
		// fade at the row's left edge, no glyph and no banner. It asserts exactly
		// two things: the sending instance was cryptographically verified, and
		// this sender is in your contacts.
		if (t.direct_verified) {
			li.classList.add('mbx-thread-direct');
			li.title = 'Delivered directly from a verified Joinery instance — and this sender is in your contacts.';
		}

		// Sender name (address hidden), fixed left column.
		// A message you sent names who it went to: your own name on every row
		// of Sent tells you nothing.
		var sentTo = splitEntries(t.recipients || '');
		var from = el('span', 'mbx-thread-from', sentTo.length
			? 'To: ' + sentTo.map(senderName).join(', ')
			: senderName(t.sender || t.senders));
		// Hover keeps the address reachable without widening the column. Ingest
		// strips quotes out of names, so the only quotes here are the stored form's.
		from.title = String(sentTo.length ? 'To: ' + sentTo.join(', ') : (t.senders || '')).replace(/"/g, '');
		li.appendChild(from);

		// Subject + snippet share one clipped line: "Subject — preview text…".
		var mid = el('div', 'mbx-thread-mid');
		var subj = el('span', 'mbx-thread-subject',
			threadSubject(t));
		mid.appendChild(subj);
		if (t.msg_count > 1) {
			mid.appendChild(el('span', 'mbx-thread-count', String(t.msg_count)));
		}
		// AI security scan badge (specs/joinery_ai_email_security_scan.md):
		// silent below 5 -- an unremarkable inbox is the common case, and the
		// low band is where ordinary bulk mail lands.
		if (t.danger_score !== null && t.danger_score !== undefined && t.danger_score >= 5) {
			var red = t.danger_score >= 7;
			mid.appendChild(el('span', 'mbx-danger-badge ' + (red ? 'red' : 'amber'),
				(red ? 'Danger ' : 'Caution ') + t.danger_score + '/10'));
		}
		// AI triage summary (specs/implemented/joinery_ai_email_triage.md) replaces
		// the body snippet as the preview when the message has been triaged -- it
		// is the better snippet, so the two never stack.
		var preview = t.ai_summary || t.snippet;
		if (preview) {
			var previewCls = t.ai_summary ? 'mbx-thread-snippet mbx-thread-ai' : 'mbx-thread-snippet';
			var span = el('span', previewCls, ' — ' + preview);
			if (t.ai_summary) { span.title = 'AI summary'; }
			mid.appendChild(span);
		}
		li.appendChild(mid);

		// Paperclip beside the time when the thread carries a real attachment
		// (inline cid: images don't count — they're part of the body).
		if (t.has_attachment) {
			var clip = el('span', 'mbx-thread-clip');
			clip.title = 'Has an attachment';
			clip.setAttribute('aria-label', 'Has an attachment');
			clip.setAttribute('role', 'img');
			clip.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor"'
				+ ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
				+ '<path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66'
				+ 'l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>';
			li.appendChild(clip);
		}

		li.appendChild(el('span', 'mbx-thread-time', fmtTime(t.latest_time)));

		li.addEventListener('click', function () {
			if (state.draftsView) { openDraft(t.latest_id); }
			else { openThread(t, li); }
		});
		return li;
	}

	// ---- reading pane (right) ----
	// Raised whenever the reading pane is given something else to show: a load
	// still on its way then has nowhere to go.
	var threadLoad = 0;

	function openThread(t, rowEl) {
		enterHistory('mbxReading');   // give Back something to return to
		state.threadKey = t.thread_key;
		state.openThread = t;
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-thread-item'), function (n) {
			n.classList.remove('active');
		});
		if (rowEl) rowEl.classList.add('active');
		$('#mbx-reader').classList.add('reading');
		$('#mbx-read-pane').scrollTop = 0;

		var pane = $('#mbx-thread');
		parkCompose();        // the compose box lives inside an open thread — move it
		                      // out before clearing, or re-opening a thread in place
		                      // (the unlock-and-reopen path) destroys it
		pane.innerHTML = '<div class="mbx-loading">Loading…</div>';

		var url = CFG.threadUrl + '?thread_key=' + encodeURIComponent(t.thread_key)
			+ (state.aliasId != null ? '&alias_id=' + encodeURIComponent(state.aliasId) : '')
			// A discarded conversation is invisible to the read scope, so the Trash
			// view has to say which scope it is asking under.
			+ (state.trashView ? '&trash=1' : '');
		// The load is for this click: a conversation, a draft or a list opened after
		// it has the pane, and keeps it.
		var load = ++threadLoad;
		var wanted = function () { return load === threadLoad && state.threadKey === t.thread_key; };
		apiGet(url).then(fortressThread).then(function (data) {
			if (!wanted()) return;
			// Track the thread's locked state so content actions within it (e.g. an
			// attachment download) can prompt one-tap unlock first (§ 4.1).
			state.threadLocked = !!data.locked;
			renderThread(t, data.messages || [], data.folders || []);
			loadSenderContext(data.messages || []); // member-context panel (§ Phase 5)
			if (data.fortress_locked && fortressReady()) {
				pane.insertBefore(fortressUnlockBanner('div', 'This mail is end-to-end encrypted.'),
					pane.firstChild);
			}
			if (data.locked) {
				// Sealed thread: metadata rendered, content is placeholders. Offer a
				// one-tap unlock that re-runs this exact open on success — no navigation.
				var banner = el('div', 'mbx-unlock-banner');
				banner.appendChild(el('span', 'mbx-unlock-text', 'This mail is sealed.'));
				var btn = el('button', 'mbx-unlock-btn', 'Unlock to read');
				btn.type = 'button';
				btn.addEventListener('click', async function () {
					btn.disabled = true;
					if (await unlockVault()) { refreshMail(); if (wanted()) openThread(t, rowEl); }
					else { btn.disabled = false; }
				});
				banner.appendChild(btn);
				pane.insertBefore(banner, pane.firstChild);
			}
			markShownRead(t, data.messages || []);
		}).catch(function (err) {
			if (!wanted() || readBudgetPaused(err)) { return; }
			// A conversation that would not open says so in the reading pane; the
			// list beside it keeps its rows.
			var pane = $('#mbx-thread');
			pane.innerHTML = '';
			pane.appendChild(errorRow(
				'Could not open this conversation' + (err && err.status ? ' (' + err.status + ')' : '') + '.',
				function () { openThread(t, rowEl); }, err));
		});
	}

	// The read budget (mail_access_hardening WP2): past an unusual amount of
	// mail opened in an hour, a content read answers requires_stepup, and the
	// page goes to confirm it is this person and comes back here; an account
	// with no second factor is told to wait, in the server's words, where the
	// content would have been. True when the refusal was handled.
	// One trip to the ceremony per pause: if the page came back from it less than
	// three minutes ago and is paused again, it says so instead of going again
	// (the ceremony answers at once for a session that just confirmed, which
	// would otherwise loop).
	var STEPUP_TRIP = 'mbx.stepupTrip';
	function goStepUp() {
		try { sessionStorage.setItem(STEPUP_TRIP, String(Date.now())); } catch (x) {}
		window.location = '/profile/verify-stepup?return=' + encodeURIComponent(location.pathname + location.search + location.hash);
	}
	function justSteppedUp() {
		try { return Date.now() - Number(sessionStorage.getItem(STEPUP_TRIP) || 0) < 180000; } catch (x) { return false; }
	}
	function readBudgetPaused(err) {
		var d = err && err.data;
		if (!d || !d.read_budget_paused) { return false; }
		if (d.requires_stepup && !justSteppedUp()) {
			goStepUp();
			return true;
		}
		var pane = $('#mbx-thread');
		if (pane) {
			pane.innerHTML = '';
			var note = document.createElement('div');
			note.className = 'mbx-thread-empty';
			note.textContent = err.message || 'Reading is paused for a while.';
			pane.appendChild(note);
		}
		return true;
	}

	// The tracked folders + cardinality for a mailbox (by alias id), from the
	// switcher data. Returns { folders:[{id,name,role}], exclusive:bool }.
	function mailboxFolders(aliasId) {
		var hit = state.mailboxes.filter(function (m) { return String(m.alias_id) === String(aliasId); })[0];
		if (!hit) return { folders: [], exclusive: true };
		return { folders: hit.folders || [], exclusive: !!hit.folders_exclusive };
	}

	// The heading and a reply's subject are the newest message's, as the list
	// shows it, taken from what was just loaded: the row it was opened from may
	// have been drawn before the vault opened, or before it locked.
	function takeSubject(t, messages) {
		var newest = messages.filter(function (m) { return String(m.id) === String(t.latest_id); })[0]
			|| messages[messages.length - 1];
		if (!newest) return;
		t.fortress_placeholder = !!newest.fortress_placeholder;
		t.subject = newest.fortress_placeholder ? '' : (newest.subject || '');
	}

	function threadSubject(t) {
		return t.subject || (t.fortress_placeholder ? 'Encrypted message' : '(no subject)');
	}

	function renderThread(t, messages, threadFolders) {
		state.messages = messages || [];
		takeSubject(t, state.messages);
		state.threadFolders = threadFolders || [];
		var pane = $('#mbx-thread');
		// Move the compose box out before clearing the pane. One opened while the
		// conversation loaded is out of it already, and stays open where it is.
		if (composeHidden()) parkCompose();
		pane.innerHTML = '';

		var header = el('div', 'mbx-thread-header');

		var back = el('button', 'mbx-thread-back', null);
		back.type = 'button';
		back.appendChild(el('span', 'mbx-back-arrow', '←'));
		back.appendChild(el('span', null, 'Back to list'));
		back.addEventListener('click', function () { closeThread(); });
		header.appendChild(back);

		// The subject, with the conversation's star at the right end of its line.
		// A star is the one thing here you set ON a conversation rather than do to
		// it, so it sits apart from the row of actions below.
		var titleRow = el('div', 'mbx-thread-title');
		titleRow.appendChild(el('h1', null, threadSubject(t)));
		if (!state.trashView) { titleRow.appendChild(threadStarBtn(t)); }
		header.appendChild(titleRow);

		var actions = el('div', 'mbx-thread-actions');
		if (state.trashView) {
			// A discarded conversation has two things it can do: come back, or go for
			// good. Read/star/archive/spam are all refused server-side while it sits
			// here, so offering them would be offering nothing.
			actions.appendChild(toolBtn('restore', 'Restore', false, function () {
				apiAction({ action: 'restore', threadKey: t.thread_key, aliasId: state.aliasId })
					.then(function () { closeThread(); refreshMailboxes(); removeThreadRows([t.thread_key]); });
			}));
			actions.appendChild(toolBtn('trash', 'Delete forever', true, function () {
				apiAction({ action: 'purge', threadKey: t.thread_key, aliasId: state.aliasId })
					.then(function () { closeThread(); refreshMailboxes(); removeThreadRows([t.thread_key]); });
			}));
			header.appendChild(actions);
			pane.appendChild(header);
			renderThreadMessages(pane, t, messages);
			syncContactIcons();
			return;
		}
		// The same controls the list toolbar offers, drawn with the same icons and
		// laid out in the same order — one row of actions to learn, whether you are
		// acting on a tickbox selection or on the conversation you have open.

		// Archive ("Skip the Inbox") / Move to Inbox — symmetric with star/spam, which
		// also have manual + filter-driven paths. Hidden in the Spam view (a spam
		// message archives nowhere useful).
		if (!state.spamView) {
			var archived = !!t.any_archived;
			actions.appendChild(toolBtn(archived ? 'inbox' : 'archive',
				archived ? 'Move to Inbox' : 'Archive', false, function () {
				apiAction({ action: archived ? 'unarchive' : 'archive', threadKey: t.thread_key, aliasId: state.aliasId })
					.then(function () {
						t.any_archived = !archived;
						closeThread();
						refreshMailboxes();
						// Archiving from the Inbox removes the row; everywhere else
						// (All Mail, a folder, unarchive) the row stays — re-read in place.
						if (!archived && state.inboxView) { removeThreadRows([t.thread_key]); }
						else { refreshThreads(); }
					});
			}));
		}
		// Spam correction: in the Spam view, restore to the inbox; elsewhere, mark spam.
		// A message its sender's domain disowned (spam_disowned) never leaves Spam, so
		// a conversation made only of those offers no "Not spam"; one that mixes them
		// re-reads the list, since the disowned part stays behind.
		var inbound = (messages || []).filter(function (m) { return m.direction !== 'outbound'; });
		var disowned = inbound.filter(function (m) { return m.spam_disowned; }).length;
		if (!(state.spamView && inbound.length && disowned === inbound.length)) {
			actions.appendChild(toolBtn(state.spamView ? 'notspam' : 'spam',
				state.spamView ? 'Not spam' : 'Report spam', false, function () {
				apiAction({ action: state.spamView ? 'mark_not_spam' : 'mark_spam',
					threadKey: t.thread_key, aliasId: state.aliasId })
					.then(function () {
						closeThread(); refreshMailboxes();
						if (state.spamView && disowned) { refreshThreads(); }
						else { removeThreadRows([t.thread_key]); }
					});
			}));
		}
		actions.appendChild(toolBtn('trash', 'Delete', true, function () {
			apiAction({ action: 'delete', threadKey: t.thread_key, aliasId: state.aliasId })
				.then(function () { closeThread(); refreshMailboxes(); removeThreadRows([t.thread_key]); });
		}));

		actions.appendChild(el('span', 'mbx-tool-sep'));

		// Opening a conversation marked it read, so the only direction left is back
		// to unread — the list's one read/unread control, pointing the one way.
		actions.appendChild(toolBtn('mailUnread', 'Mark as unread', false, function () {
			apiAction({ action: 'mark_unread', threadKey: t.thread_key, aliasId: state.aliasId })
				.then(function () { refreshMailboxes(); refreshThreads(); });
		}));
		// Move (exclusive feed) / Labels (non-exclusive) — drives membership sync.
		var threadAlias = null;
		for (var mi = 0; mi < messages.length; mi++) {
			if (messages[mi].alias_id != null) { threadAlias = messages[mi].alias_id; break; }
		}
		var folderCtl = threadAlias != null ? buildFolderControl(t, threadAlias) : null;
		if (folderCtl) {
			actions.appendChild(el('span', 'mbx-tool-sep'));
			actions.appendChild(folderCtl);
		}
		header.appendChild(actions);
		pane.appendChild(header);

		// Expanded: the newest message, and any unread one wherever it sits (Gmail
		// does the same), so mail that arrived while you were writing is not
		// folded away above your own reply.
		messages.forEach(function (m, idx) {
			var onReply = canReplyTo(m) ? function (mode) { openCompose(mode, t, m); } : null;
			var expanded = idx === messages.length - 1 || m.is_read === false;
			pane.appendChild(messageBlock(m, expanded, t.thread_key, onReply));
		});
		syncContactIcons();

		// Gmail-style: Reply / Reply All / Forward chips at the bottom of the
		// conversation act on the latest message; each message's own reply arrow
		// and ⋮ menu answer that message instead.
		var latest = lastInboundOrLast(messages);
		if (latest && canReplyTo(latest)) {
			var chips = el('div', 'mbx-reply-actions');
			chips.hidden = !composeHidden();
			chips.appendChild(replyChip('↩ Reply', function () { openCompose('reply', t, latest); }));
			chips.appendChild(replyChip('↩ Reply All', function () { openCompose('reply_all', t, latest); }));
			chips.appendChild(replyChip('↪ Forward', function () { openCompose('forward', t, latest); }));
			pane.appendChild(chips);
		}

		// Move the single (hidden) compose box to the bottom of this conversation,
		// so it opens inline beneath the chips like Gmail.
		var compose = document.getElementById('mbx-compose');
		if (compose && composeHidden()) { pane.appendChild(compose); }
	}

	// Whether a message can be answered from here: only in a real mailbox (not
	// the superadmin "Unmatched" view). An end-to-end message is quoted from what
	// this browser opened (specs/client_custody_mail.md § R6), so one not opened
	// here — the vault shut, or still waiting to be opened — offers no reply
	// until it is. Nor does a sealed conversation: its sender and words are
	// placeholders, and a reply would be addressed to one.
	function canReplyTo(m) {
		return !!m && m.alias_id != null && !m.fortress_placeholder && !state.threadLocked;
	}

	// The message blocks alone — what the Trash view renders. No reply/forward
	// chips: writing back from a conversation that is on its way out invites a
	// reply whose source disappears on the retention clock. Restore it first.
	function renderThreadMessages(pane, t, messages) {
		messages.forEach(function (m, idx) {
			pane.appendChild(messageBlock(m, idx === messages.length - 1, t.thread_key));
		});
	}

	function replyChip(label, onClick) {
		var b = el('button', 'mbx-reply-btn', label);
		b.type = 'button';
		b.addEventListener('click', onClick);
		return b;
	}

	// The conversation's star, at the top right of the reading pane. Same glyph
	// and same colours as the list's star column, so a starred conversation looks
	// starred whichever surface you are looking at it on.
	function threadStarBtn(t) {
		var b = el('button', 'mbx-thread-starbtn', '\u2605');
		b.type = 'button';
		var sync = function () {
			b.classList.toggle('on', !!t.any_starred);
			b.title = t.any_starred ? 'Unstar' : 'Star';
			b.setAttribute('aria-label', b.title);
			b.setAttribute('aria-pressed', t.any_starred ? 'true' : 'false');
		};
		sync();
		b.addEventListener('click', function (e) {
			e.stopPropagation();
			var turnOn = !t.any_starred;
			apiAction({ action: turnOn ? 'star' : 'unstar', threadKey: t.thread_key, aliasId: state.aliasId })
				.then(function () { t.any_starred = turnOn; sync(); refreshMailboxes(); refreshThreads(); });
		});
		return b;
	}

	/**
	 * Build the Move/Labels control for the open thread. Exclusive feeds get a
	 * single-pick folder button (choosing a folder relocates the thread); non-exclusive
	 * feeds (Gmail) get a label button with a checkbox per folder (toggling adds/removes
	 * the label). Each change calls set_membership; two-way sync pushes it upstream.
	 *
	 * A mailbox with no labels yet still gets the control, holding only its New
	 * label… field — the field is the one way to make the first label, so the
	 * button has to be there before there is anything to list.
	 */
	function buildFolderControl(t, aliasId) {
		var info = mailboxFolders(aliasId);

		var wrap = el('div', 'mbx-folder-ctl');
		var btn = toolBtn(info.exclusive ? 'folder' : 'tag',
			info.exclusive ? 'Move to' : 'Labels', false, function () { togglePanel(); });
		var panel = el('div', 'mbx-folder-panel');
		panel.hidden = true;

		var current = {};
		(state.threadFolders || []).forEach(function (id) { current[String(id)] = true; });

		info.folders.forEach(function (f) {
			if (info.exclusive) {
				var item = el('div', 'mbx-folder-opt' + (current[String(f.id)] ? ' current' : ''), f.name);
				item.addEventListener('click', function () {
					apiAction({ action: 'set_membership', threadKey: t.thread_key, aliasId: aliasId,
						folderId: f.id, present: true })
						.then(function () { panel.hidden = true; closeThread(); refreshMailboxes(); refreshThreads(); });
				});
				panel.appendChild(item);
			} else {
				var lab = el('label', 'mbx-folder-opt');
				var cb = document.createElement('input');
				cb.type = 'checkbox';
				cb.checked = !!current[String(f.id)];
				cb.addEventListener('change', function () {
					apiAction({ action: 'set_membership', threadKey: t.thread_key, aliasId: aliasId,
						folderId: f.id, present: cb.checked })
						.then(function () {
							current[String(f.id)] = cb.checked;
							setThreadLabel(t, f.id, cb.checked); // the list row behind this thread
							refreshMailboxes();
							if (state.folderId != null) { refreshThreads(); } // a filtered view may change
						});
				});
				lab.appendChild(cb);
				lab.appendChild(el('span', null, ' ' + f.name));
				lab.appendChild(labelTrashBtn(f, aliasId, panel, function () {
					// The control lists labels from the switcher, so re-open the
					// thread once the rail has been re-read and the label is gone.
					afterLabelDelete(f, function () { openThread(t); });
				}));
				panel.appendChild(lab);
			}
		});

		// "New label / New folder" — create locally; the sync push creates it on the
		// source (CREATE) and files the thread into it.
		var newRow = el('div', 'mbx-folder-newrow');
		var input = document.createElement('input');
		input.type = 'text';
		input.placeholder = info.exclusive ? 'New folder…' : 'New label…';
		input.className = 'mbx-folder-newinput';
		var addBtn = el('button', 'mbx-folder-newbtn', '+');
		addBtn.type = 'button';
		var submit = function () {
			var name = input.value.trim();
			if (name === '') { input.focus(); return; }
			addBtn.disabled = true;
			apiAction({ action: 'create_folder', threadKey: t.thread_key, aliasId: aliasId, name: name })
				.then(function (resp) {
					addBtn.disabled = false;
					if (!resp || !resp.folder) { alert('Could not create the label.'); return; }
					input.value = '';
					panel.hidden = true;
					// Refresh the switcher (new folder in the rail) and re-open the thread
					// so the control rebuilds with the new label checked.
					refreshMailboxes().then(function () { openThread(t); });
				});
		};
		addBtn.addEventListener('click', submit);
		input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); submit(); } });
		newRow.appendChild(input);
		newRow.appendChild(addBtn);
		panel.appendChild(newRow);

		// Toggle open. toolBtn stops the click propagating, so the document handler
		// (which dismisses open panels) doesn't immediately re-close it. Clicks inside
		// the panel are likewise contained so ticking labels / typing a new name keeps
		// it open — it closes on an outside click or Esc, like the kebab menu.
		function togglePanel() {
			var willOpen = panel.hidden;
			closeAllFolderPanels();
			closeAllKebabs();
			panel.hidden = !willOpen;
			if (willOpen) { keepPanelOnScreen(panel); }
		}
		panel.addEventListener('click', function (e) { e.stopPropagation(); });
		wrap.appendChild(btn);
		wrap.appendChild(panel);
		return wrap;
	}

	/**
	 * The trash can at the right edge of a label row in the Labels panel. It is
	 * quiet by default (low contrast, shown when the row is hovered or the button
	 * focused — see .mbx-label-trash) because deleting a label is the rare act on
	 * a row whose common act is a tick. The row is a <label> wrapping a checkbox,
	 * so the click must be stopped before it toggles the box.
	 */
	function labelTrashBtn(f, aliasId, panel, after) {
		var b = el('button', 'mbx-label-trash');
		b.type = 'button';
		b.title = 'Delete label “' + f.name + '”';
		b.setAttribute('aria-label', b.title);
		b.innerHTML = iconSvg('trash');
		b.addEventListener('click', function (e) {
			e.preventDefault();
			e.stopPropagation();
			panel.hidden = true;
			confirmLabelDelete(f, aliasId, after);
		});
		return b;
	}

	/**
	 * Deleting a label cannot be undone, so the confirmation says the two things
	 * that matter — no mail is deleted, and there is no way back — and takes the
	 * label's name typed back before it will act.
	 */
	function confirmLabelDelete(f, aliasId, after) {
		var overlay = el('div', 'mbx-modal-overlay');
		var modal = el('div', 'mbx-modal mbx-confirm-modal');
		modal.appendChild(el('h3', 'mbx-modal-title', 'Delete label'));
		modal.appendChild(el('p', 'mbx-modal-help',
			'You are about to delete the “' + f.name + '” label. '
			+ 'Deleting a label does not delete any emails, but is not reversible.'));

		var field = el('label', 'mbx-confirm-field');
		var prompt = el('span', 'mbx-confirm-prompt', 'Type ');
		prompt.appendChild(el('strong', null, f.name));
		prompt.appendChild(document.createTextNode(' to confirm'));
		field.appendChild(prompt);
		var input = document.createElement('input');
		input.type = 'text';
		input.className = 'mbx-confirm-input';
		input.setAttribute('autocomplete', 'off');
		input.setAttribute('spellcheck', 'false');
		field.appendChild(input);
		modal.appendChild(field);

		var note = el('p', 'mbx-modal-help mbx-confirm-error', '');
		note.hidden = true;
		modal.appendChild(note);

		var actions = el('div', 'mbx-modal-actions');
		var cancel = el('button', 'mbx-action', 'Cancel');
		cancel.type = 'button';
		var confirm = el('button', 'mbx-action danger', 'Delete label');
		confirm.type = 'button';
		confirm.disabled = true;
		actions.appendChild(cancel);
		actions.appendChild(confirm);
		modal.appendChild(actions);

		function dismiss() {
			document.removeEventListener('keydown', onKey);
			closeModal(overlay);
		}
		function onKey(e) {
			if (e.key !== 'Escape') return;
			dismiss();
		}
		function matches() { return input.value.trim() === f.name; }
		function submit() {
			if (!matches() || confirm.disabled) return;
			confirm.disabled = true;
			note.hidden = true;
			apiAction({ action: 'delete_label', aliasId: aliasId, folderId: f.id }).then(function (resp) {
				if (!resp || !resp.label) {
					note.textContent = 'The label could not be deleted.';
					note.hidden = false;
					confirm.disabled = !matches();
					return;
				}
				dismiss();
				if (after) after();
			});
		}
		input.addEventListener('input', function () { confirm.disabled = !matches(); });
		input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); submit(); } });
		confirm.addEventListener('click', submit);
		cancel.addEventListener('click', dismiss);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) dismiss(); });
		document.addEventListener('keydown', onKey);

		overlay.appendChild(modal);
		document.body.appendChild(overlay);
		input.focus();
	}

	// A deleted label is gone from the switcher, so re-read the rail; a list that
	// was filtered to it has nothing to show, so it falls back to the mailbox's
	// Inbox. `then` runs once the rail is current, for the caller's own rebuild.
	function afterLabelDelete(f, then) {
		var viewingIt = state.folderId != null && String(state.folderId) === String(f.id);
		refreshMailboxes().then(function () {
			if (viewingIt) { selectMailbox(state.aliasId, state.mailboxLabel); return; }
			if (then) then();
		});
	}

	function closeAllFolderPanels() {
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-folder-panel'), function (p) {
			p.hidden = true;
		});
	}

	// A dropdown panel hangs from the left edge of its button. On a phone a
	// button in the right half of the row hangs its panel past the screen edge,
	// so once shown the panel is measured and slid left just far enough to fit,
	// never past the screen's left edge (specs/mailbox_reader_phone_layout.md).
	function keepPanelOnScreen(panel) {
		panel.style.left = '';
		var margin = 8;
		var rect = panel.getBoundingClientRect();
		var limit = document.documentElement.clientWidth - margin;
		var shift = 0;
		if (rect.right > limit) { shift = limit - rect.right; }
		if (rect.left + shift < margin) { shift = margin - rect.left; }
		if (shift) { panel.style.left = shift + 'px'; }
	}

	// SPF/DKIM/DMARC verdicts are READ from the message's Authentication-Results
	// header, never computed. The plain-language reading of them is resolved
	// server-side (InboundEmailMessage::authReadout) so this view, the admin
	// message view and any native client cannot drift apart — and so no client
	// keeps its own list of which auth_source values count as verified.
	//
	// The line leads with what it means to a person and keeps the acronyms as
	// supporting detail: "Sender verified · checked by your mail relay", with
	// "SPF pass · DKIM pass · DMARC pass" on hover.
	function authText(m) {
		var a = m.auth;
		var base;
		if (a && a.headline) {
			base = a.headline;
			if (a.checked_by) base += ' · checked by ' + a.checked_by;
			else if (a.detail) base += ' — ' + a.detail;
		} else {
			base = 'Sender not checked';
		}
		// Content-spam score (specs/inbound_email_content_spam_filtering.md): shown for
		// transparency when the scanner reported one; never affects disposition.
		if (m.spam_score !== null && m.spam_score !== undefined) {
			base += ' · spam score ' + m.spam_score;
		}
		return base;
	}

	// The acronyms behind the headline, for the line's title attribute. A checked
	// message shows its three verdicts; an unchecked one shows why nothing checked
	// it, which is the question the headline actually raises.
	function authTitle(m) {
		var a = m.auth;
		if (!a) return '';
		if (a.state === 'unchecked') return a.detail || '';
		return a.detail + (a.checked_by ? ' (verified by ' + a.checked_by + ')' : '');
	}

	// AI security scan (specs/joinery_ai_email_security_scan.md). ai_scan is
	// null until a pipeline recipe judges the message. The score is the source
	// of truth for the tier, not the stored verdict word -- a row scanned under
	// an earlier band mapping still renders under the current one. safe renders
	// as a small, low-key green line rather than a full alert box: a clean
	// verdict is reassurance, not a warning.
	function dangerBanner(m) {
		if (m.ai_danger_score === null || m.ai_danger_score === undefined || !m.ai_scan) return null;
		var scan = m.ai_scan;
		var tier = m.ai_danger_score >= 7 ? 'dangerous' : (m.ai_danger_score >= 5 ? 'caution' : 'safe');
		var head = tier === 'dangerous' ? 'Danger' : (tier === 'caution' ? 'Caution' : 'Security scan');

		var banner = el('div', 'mbx-danger-banner ' + tier);
		banner.appendChild(el('div', 'mbx-danger-banner-head', head + ': ' + m.ai_danger_score + '/10'));
		if (scan.summary) banner.appendChild(el('div', null, scan.summary));
		// Which model judged it: the platform's, or the owner's own on a Fortress
		// message (specs/fortress_mail_device_ai.md § R9).
		if (scan.model) banner.appendChild(el('div', 'mbx-danger-banner-model', 'Judged by ' + scan.model));
		if (tier !== 'safe' && Array.isArray(scan.red_flags) && scan.red_flags.length) {
			var list = el('ul', 'mbx-danger-banner-flags');
			scan.red_flags.forEach(function (flag) {
				list.appendChild(el('li', null, flag.finding || ''));
			});
			banner.appendChild(list);
		}
		return banner;
	}

	// Why this message is in Spam, and the one way past it
	// (specs/mailbox_contact_spam_bypass.md).
	//
	// Shown only in the Spam view, and only when the AUTH rule is what filed the
	// message (spam_auth_rule, decided server-side from the row's own verdicts so
	// this never keeps its own copy of the filing rule). That is the one case the
	// address book cannot lift on its own: the sender's domain fails
	// authentication, so their From header is unattested and being in contacts is
	// a claim about an address nobody verified.
	//
	// It says that in plain words and offers the deliberate act instead — an
	// explicit "always allow" filter the user can see and undo on the Filters
	// page. Not when the From domain has disowned the message (spam_disowned: a
	// DMARC fail under quarantine or reject): no rule lifts that, because a rule
	// keyed on the address would let anyone forging it through, so the banner
	// only explains. Any other filing gets one line saying which step decided
	// (spam_reason_text, the same words the message timeline uses): "Not spam"
	// already teaches the filter, and adding the sender to contacts lifts them.
	function spamReasonBanner(m, threadKey) {
		if (!state.spamView || m.direction === 'outbound') return null;
		if (!m.spam_auth_rule) {
			if (!m.spam_reason_text) return null;
			var line = el('div', 'mbx-spam-reason');
			line.appendChild(el('div', 'mbx-spam-reason-head', m.spam_reason_text));
			return line;
		}
		var addr = senderAddress(m.sender);
		var domain = addr && addr.indexOf('@') > 0 ? addr.slice(addr.indexOf('@') + 1) : '';
		var banner = el('div', 'mbx-spam-reason');
		if (m.spam_disowned) {
			banner.appendChild(el('div', 'mbx-spam-reason-head',
				'This is in Spam because ' + (domain || 'the sender\u2019s domain')
				+ ' says it did not send it'));
			banner.appendChild(el('div', null,
				'The owner of ' + (domain || 'that domain') + ' publishes a rule saying mail '
				+ 'that fails its checks is not from them, and this message failed. It may be '
				+ 'forged. If you expected mail from them, their setup is broken; ask them to '
				+ 'fix it. It cannot be allowed from here, because a rule letting '
				+ (addr || 'that address') + ' through would let forgeries through too.'));
			return banner;
		}
		banner.appendChild(el('div', 'mbx-spam-reason-head',
			'This is in Spam because the sender\u2019s domain failed authentication'));
		banner.appendChild(el('div', null,
			senderName(m.sender) + '\u2019s mail failed its authentication checks, so it '
			+ 'cannot be proved to come from them. Anyone can put ' + (addr || 'that address')
			+ ' on a message. If you know this sender and trust them anyway, you can let '
			+ 'their mail through from now on.'));
		var act = el('div', 'mbx-spam-reason-actions');
		var btn = el('button', 'mbx-spam-reason-btn', 'Always allow ' + (addr || 'this sender'));
		btn.type = 'button';
		btn.addEventListener('click', function () {
			btn.disabled = true;
			apiAction({ action: 'allow_sender', ids: [m.id], aliasId: state.aliasId })
				.then(function (resp) {
					// apiAction swallows transport errors into {}, so a run that
					// cleared nothing must not look like a success — the message
					// would vanish from the view while still being filed as spam.
					if (!resp || !resp.count) {
						btn.disabled = false;
						alert('That sender could not be allowed. Try again, or add the '
							+ 'rule yourself under Settings \u203a Filters.');
						return;
					}
					closeThread();
					refreshMailboxes();
					removeThreadRows([threadKey]);
				});
		});
		act.appendChild(btn);
		act.appendChild(el('span', 'mbx-spam-reason-note',
			'Adds a rule you can remove any time under Settings \u203a Filters, and '
			+ 'rescues mail already in Spam from this sender.'));
		banner.appendChild(act);
		return banner;
	}

	// Splice <base target="_blank"> into a message document so every link in it
	// opens a new tab. Placement matters: anything ahead of a leading <!DOCTYPE>
	// puts the frame in quirks mode and reflows the email, so the tag goes after
	// the <head>/<html>/doctype the sender actually wrote, and only leads the
	// document when there is none.
	function withBaseTarget(html) {
		var BASE = '<base target="_blank">';
		var at = function (m) { return m.index + m[0].length; };
		var head = /<head\b[^>]*>/i.exec(html);
		if (head) return html.slice(0, at(head)) + BASE + html.slice(at(head));
		var htmlTag = /<html\b[^>]*>/i.exec(html);
		if (htmlTag) return html.slice(0, at(htmlTag)) + '<head>' + BASE + '</head>' + html.slice(at(htmlTag));
		var doctype = /^\s*<!doctype\b[^>]*>/i.exec(html);
		if (doctype) return html.slice(0, at(doctype)) + BASE + html.slice(at(doctype));
		return BASE + html;
	}

	// onReply(mode), when given, answers this message: a reply arrow in the head
	// and Reply / Reply All / Forward at the top of its ⋮ menu. The Trash view
	// passes none.
	function messageBlock(m, expanded, threadKey, onReply) {
		var outbound = (m.direction === 'outbound');
		var wrap = el('div', 'mbx-message' + (outbound ? ' mbx-outbound' : '') + (expanded ? '' : ' mbx-collapsed'));

		var head = el('div', 'mbx-message-head');
		var left = el('div', 'mbx-message-left');
		var from = el('div', 'mbx-message-from', senderFull(m.sender));
		appendContactIcon(from, m.sender || '', m.alias_id);
		if (outbound) from.appendChild(el('span', 'mbx-sent-tag', 'Sent'));
		left.appendChild(from);
		// A subtle accent and one plain-language line, never a loud coloured
		// block. A direct message is only ever rendered in a Joinery inbox, so
		// the mark can be tasteful and consistent — and it is applied from
		// verified transport plus contact membership, so message content cannot
		// reproduce it.
		// It names the DOMAIN because that is what the signature proves: the
		// message was signed by that domain's server, checked against the key
		// the domain publishes. It stands in for the sender-check line below,
		// which would only repeat it.
		var directMark = !outbound && m.direct_verified;
		if (directMark) {
			wrap.classList.add('mbx-message-direct');
			// "End to end" is claimed only for a Fortress row, the one case where
			// nothing but the owner's devices can read it; a Standard or Private
			// row crossed under TLS and the receiving server could read it.
			var addr = senderAddress(m.sender);
			var domain = addr ? addr.slice(addr.lastIndexOf('@') + 1) : '';
			var line = el('div', 'mbx-message-meta mbx-direct-line',
				'Verified \u00b7 Sent Joinery Direct' + (domain ? ' from ' + domain : '')
				+ (m.fortress ? ', encrypted end to end' : ', encrypted in transit, no third party'));
			line.title = 'Signed by ' + (domain || 'the sending server') + ' and checked against the key its domain publishes. '
				+ 'No mail provider or relay handled it, and the sender is in your contacts.'
				+ (m.fortress ? ' Only your own devices can open it.' : '');
			left.appendChild(line);
		}
		// To / Cc as the message carried them (iem_to / iem_cc). A row stored
		// before those existed and without a retained header block falls back
		// to the one routing address it has.
		left.appendChild(addressLine('to', m.to || m.recipient || '', m.alias_id));
		if (m.cc) left.appendChild(addressLine('Cc:', m.cc, m.alias_id));
		// Reply-To, when it names someone other than the sender: Reply goes there.
		if (!outbound && m.reply_to && /@/.test(m.reply_to)
				&& splitAddrs(m.reply_to).some(function (a) {
					return extractEmail(a).toLowerCase() !== extractEmail(m.sender || '').toLowerCase();
				})) {
			left.appendChild(addressLine('Reply-To:', m.reply_to, m.alias_id));
		}
		// Bcc line: only your own Sent copy carries it (its own sealed column).
		if (outbound && m.bcc) left.appendChild(addressLine('Bcc:', m.bcc, m.alias_id));
		if (!outbound && !directMark) {
			var authLine = el('div',
				'mbx-message-meta mbx-auth mbx-auth-' + ((m.auth && m.auth.state) || 'unchecked'),
				authText(m));
			authLine.title = authTitle(m);
			left.appendChild(authLine);
		}
		head.appendChild(left);

		var right = el('div', 'mbx-message-right');
		right.appendChild(el('span', 'mbx-message-time', fmtTime(m.received_time)));
		if (onReply) {
			var replyBtn = el('button', 'mbx-message-reply', '↩');
			replyBtn.type = 'button';
			replyBtn.title = 'Reply';
			replyBtn.setAttribute('aria-label', 'Reply to this message');
			replyBtn.addEventListener('click', function (e) {
				e.stopPropagation();   // the head toggles collapse
				closeAllKebabs();
				onReply('reply');
			});
			right.appendChild(replyBtn);
		}
		// Every mount gets the kebab: Show original reads through an API action
		// scoped to the caller's own grants, so it needs no admin detail page.
		right.appendChild(kebabMenu(m, onReply));
		head.appendChild(right);

		head.addEventListener('click', function () { wrap.classList.toggle('mbx-collapsed'); });
		wrap.appendChild(head);

		// AI security scan banner (specs/joinery_ai_email_security_scan.md) --
		// a sibling of the body (not inside it), so it stays visible even when
		// the message is collapsed.
		var banner = dangerBanner(m);
		if (banner) wrap.appendChild(banner);

		// An opened Fortress message: the owner's own model can summarize or scan
		// it now (specs/fortress_mail_device_ai.md § R6). The AI panel's module
		// builds the bar, or nothing when no model is set up in this browser.
		if (m.sealed && !m.fortress_placeholder && window.MailboxDeviceAi && window.MailboxDeviceAi.messageActions) {
			var aiBar = window.MailboxDeviceAi.messageActions(m);
			if (aiBar) wrap.appendChild(aiBar);
		}

		// Why it is in Spam, when the reason is one only the user can overrule.
		var reason = spamReasonBanner(m, threadKey);
		if (reason) wrap.appendChild(reason);

		var body = el('div', 'mbx-message-body');
		if (m.body_html) {
			// Render the sender-authored (untrusted) HTML in a locked-down
			// iframe: no allow-scripts and no allow-same-origin, so no JS runs
			// and the frame can't reach the session or the surrounding page.
			//
			// The two popup grants are what makes a link in an email clickable.
			// allow-popups lets the frame open a new tab at all; without
			// allow-popups-to-escape-sandbox the opened site would inherit this
			// frame's restrictions (opaque origin, no scripts) and load broken.
			// The injected <base> (withBaseTarget) sends every link to a new tab
			// rather than navigating the message frame itself — which is what a
			// reader wants, and it also keeps the frame from being replaced by a
			// hostile page. Browsers imply rel=noopener on target=_blank, so the
			// opened tab gets no handle back on us.
			var iframe = document.createElement('iframe');
			iframe.setAttribute('sandbox', 'allow-popups allow-popups-to-escape-sandbox');
			iframe.setAttribute('srcdoc', withBaseTarget(m.body_html));
			body.appendChild(iframe);
		} else if (m.body_plain) {
			body.appendChild(el('pre', null, m.body_plain));
		} else {
			body.appendChild(el('em', null, 'No text body. Use the ⋮ menu → Show original.'));
		}

		wrap.appendChild(body);

		// Gmail-style attachment chips below the content area.
		if (m.attachments && m.attachments.length) {
			wrap.appendChild(attachmentsBlock(m.attachments, !!m.source_gone, m));
		}

		return wrap;
	}

	// A row of chips for a message's attachments. Each chip is a container, not
	// a link: the download is the link inside it, and an eye button sits beside
	// it for anything we can read as text (a button cannot legally nest inside
	// a link, which is why the chip itself is a div).
	function attachmentsBlock(atts, sourceGone, m) {
		var box = el('div', 'mbx-attachments');
		var label = el('div', 'mbx-attachments-label',
			atts.length + (atts.length === 1 ? ' attachment' : ' attachments'));
		if (atts.length > 1 && window.JoineryZip) label.appendChild(downloadAllButton(atts, m));
		box.appendChild(label);
		// The source server no longer holds this message: attachments that were
		// only ever fetched from it on demand cannot be opened any more. Said up
		// front rather than as an error on each click.
		if (sourceGone) {
			box.appendChild(el('div', 'mbx-attachments-note',
				'This message is no longer on the source mail server, so attachments not saved here can\'t be opened.'));
		}

		var grid = el('div', 'mbx-attachment-grid');
		atts.forEach(function (a) {
			var name = a.filename || 'attachment';
			var size = fmtBytes(a.size_bytes);
			var chip = el('div', 'mbx-attachment');

			var open = el('a', 'mbx-attachment-open');
			open.href = CFG.attachmentUrlBase + '?ima_inbound_message_attachment_id='
				+ encodeURIComponent(a.id);
			open.target = '_blank';
			open.rel = 'noopener';
			open.title = name + ' (' + size + ')';

			// Downloading a sealed attachment is a content action: while the thread
			// is locked, prompt one-tap unlock, then open the download (§ 4.1).
			open.addEventListener('click', function (ev) {
				if (a.fortress) {
					// End-to-end: the bytes are ciphertext until this browser opens them.
					ev.preventDefault();
					fortressDownload(a);
					return;
				}
				if (!state.threadLocked) return; // unlocked / Standard — download directly
				ev.preventDefault();
				unlockVault().then(function (ok) {
					if (ok) { state.threadLocked = false; window.open(open.href, '_blank', 'noopener'); }
				});
			});

			open.appendChild(fileIcon(a.content_type, name));
			var meta = el('div', 'mbx-attachment-meta');
			meta.appendChild(el('div', 'mbx-attachment-name', name));
			meta.appendChild(el('div', 'mbx-attachment-size', size));
			open.appendChild(meta);
			chip.appendChild(open);

			if (a.preview_kind) {
				var isImage = a.preview_kind === 'image';
				var isPdf = a.preview_kind === 'pdf';
				var eye = el('button', 'mbx-attachment-preview');
				eye.type = 'button';
				eye.title = isImage ? 'View the picture' : (isPdf ? 'Preview the pages' : 'Preview as text');
				eye.setAttribute('aria-label', isImage ? ('View ' + name)
					: (isPdf ? ('Preview the pages of ' + name) : ('Preview ' + name + ' as text')));
				eye.innerHTML = '<svg viewBox="0 0 24 24" width="17" height="17" aria-hidden="true">'
					+ '<path fill="none" stroke="currentColor" stroke-width="1.8" '
					+ 'd="M1.8 12S5.5 5.5 12 5.5 22.2 12 22.2 12 18.5 18.5 12 18.5 1.8 12 1.8 12z"/>'
					+ '<circle cx="12" cy="12" r="3.1" fill="none" stroke="currentColor" stroke-width="1.8"/>'
					+ '</svg>';
				eye.addEventListener('click', function (ev) {
					ev.preventDefault();
					ev.stopPropagation();
					openAttachmentPreview(a, open.href);
				});
				chip.appendChild(eye);
			}

			var offer = openerFor(a);
			if (offer) {
				var edit = el('button', 'mbx-attachment-edit' + (offer.explain ? ' mbx-attachment-edit--off' : ''));
				edit.type = 'button';
				edit.title = offer.explain || offer.label;
				edit.setAttribute('aria-label', offer.label + ': ' + name + (offer.explain ? '. ' + offer.explain : ''));
				if (offer.explain) edit.setAttribute('aria-disabled', 'true');
				edit.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">'
					+ '<path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" '
					+ 'd="M4 20h4L19 9l-4-4L4 16v4zM13.5 6.5l4 4"/></svg>';
				edit.addEventListener('click', function (ev) {
					ev.preventDefault();
					ev.stopPropagation();
					copyToEditor(a, m, offer, open.href);
				});
				chip.appendChild(edit);
			}

			grid.appendChild(chip);
		});
		box.appendChild(grid);
		return box;
	}

	// Download all: every attachment of one message in a single zip, built in
	// this tab (JoineryZip) from the same bytes each chip downloads, so it works
	// on every level: an end-to-end attachment is opened on this device, a
	// Private one after the vault opens. One that cannot be fetched is left out,
	// and the zip names it in a note.
	var DOWNLOAD_ALL_NOTE = 'NOT INCLUDED.txt';
	function downloadAllButton(atts, m) {
		var wrap = el('span', 'mbx-attachments-all');
		var btn = el('button', 'mbx-attachments-all-btn', 'Download all');
		btn.type = 'button';
		btn.title = 'Download all ' + atts.length + ' attachments as one zip';
		var status = el('span', 'mbx-attachments-all-status');
		status.setAttribute('aria-live', 'polite');
		btn.addEventListener('click', function (ev) {
			ev.preventDefault();
			ev.stopPropagation();
			if (atts.some(function (a) { return a.fortress_locked; })) {
				// Opening the vault re-renders the thread with real chips.
				MailboxFortress.unlock().catch(function () {});
				return;
			}
			btn.disabled = true;
			downloadAll(atts, m, function (text) { status.textContent = text; })
				.catch(function (err) { status.textContent = (err && err.message) || 'The zip could not be made.'; })
				.then(function () { btn.disabled = false; });
		});
		wrap.appendChild(btn);
		wrap.appendChild(status);
		return wrap;
	}

	async function downloadAll(atts, m, say) {
		var Z = window.JoineryZip, chunks = [], taken = {}, missed = [];
		var date = m && m.received_time ? new Date(m.received_time) : new Date();
		if (isNaN(date.getTime())) date = new Date();
		var zip = new Z.Writer({ write: function (u8) { chunks.push(u8); }, close: function () {} });
		for (var i = 0; i < atts.length; i++) {
			var a = atts[i];
			var name = Z.uniqueName(Z.cleanName(String(a.filename || '').trim() || 'attachment'), taken);
			say('Getting ' + (i + 1) + ' of ' + atts.length + '…');
			try {
				var url = CFG.attachmentUrlBase + '?ima_inbound_message_attachment_id=' + encodeURIComponent(a.id);
				var blob = await attachmentCopyBlob(a, url);
				var bytes = new Uint8Array(await blob.arrayBuffer());
				await zip.addFile(name, bytes, { date: date, mime: a.content_type || '' });
				taken[name.toLowerCase()] = true;
			} catch (err) {
				// A locked vault stops the whole download: every other one would fail the same way.
				if (/vault is locked/i.test((err && err.message) || '')) throw err;
				missed.push(name + ': ' + ((err && err.message) || 'could not be fetched'));
			}
		}
		if (missed.length === atts.length) throw new Error('None of the attachments could be fetched.');
		if (missed.length) {
			await zip.addFile(DOWNLOAD_ALL_NOTE, new TextEncoder().encode(
				'These attachments could not be fetched, so they are not in this zip:\r\n\r\n'
				+ missed.join('\r\n') + '\r\n'), { date: date });
		}
		await zip.finish();
		var base = String((m && m.subject) || '').replace(/[^\w\- ]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 60);
		var fileName = (base || 'attachments') + ' - attachments.zip';
		var href = URL.createObjectURL(new Blob(chunks, { type: 'application/zip' }));
		var link = document.createElement('a');
		link.href = href; link.download = fileName;
		document.body.appendChild(link); link.click(); link.remove();
		setTimeout(function () { URL.revokeObjectURL(href); }, 60000);
		say(missed.length ? (missed.length + ' could not be fetched; the zip names them in ' + DOWNLOAD_ALL_NOTE + '.') : '');
	}

	// Read an attachment WITHOUT opening it. Two shapes, and the difference is
	// stated in the modal rather than glossed over:
	//
	//   text  — the endpoint returns the document's words and the modal writes
	//           them with textContent. Nothing in the file is rendered, parsed
	//           as markup, or fetched. A third of real PDFs land somewhere other
	//           than "here is your text" (scanned, encrypted, oversized), so
	//           each outcome gets its own sentence.
	//
	//   image — there is no text in a picture to pull out, so this one really is
	//           decoded, by the browser's image decoder. It is still the smaller
	//           exposure than the alternative it replaces, which is downloading
	//           the file and opening it on your own computer. The bytes are
	//           fetched through the same gated download endpoint and given an
	//           image type here, so a sender's declared type never decides how
	//           the response is treated.
	//
	//   pdf   — the pages are drawn as pictures by pdf.js in this tab
	//           (JoineryPdfPages): no script, link or form field in the file
	//           runs. Show text reads its words, also here. The bytes come the
	//           same way as a picture's, so this is the one path on every level.
	function openAttachmentPreview(att, downloadUrl) {
		var name = att.filename || 'attachment';
		var isImage = att.preview_kind === 'image';
		var isPdf = att.preview_kind === 'pdf' && !!window.JoineryPdfPages;
		var overlay = el('div', 'mbx-modal-overlay');
		var modal = el('div', 'mbx-modal mbx-preview-modal');
		modal.appendChild(el('h3', 'mbx-modal-title', name));
		var note = el('p', 'mbx-modal-help', isImage ? 'Loading the picture…' : (isPdf ? 'Opening the PDF…' : 'Reading…'));
		modal.appendChild(note);

		var pages = el('div', 'mbx-preview-pdf');
		pages.hidden = true;
		modal.appendChild(pages);
		var pdfDoc = null, pdfView = null, pdfText = null, closed = false;

		var pre = el('pre', 'mbx-preview-text');
		pre.hidden = true;
		modal.appendChild(pre);

		var img = el('img', 'mbx-preview-image');
		img.alt = name;
		img.hidden = true;
		modal.appendChild(img);
		var blobUrl = null;

		var actions = el('div', 'mbx-modal-actions');
		var copy = el('button', 'mbx-action', 'Copy');
		copy.type = 'button';
		copy.disabled = true;
		copy.addEventListener('click', function () {
			var write = navigator.clipboard && navigator.clipboard.writeText
				? navigator.clipboard.writeText(pre.textContent) : Promise.reject();
			write.then(function () {
				copy.textContent = 'Copied';
				setTimeout(function () { copy.textContent = 'Copy'; }, 1500);
			}).catch(function () { copy.textContent = 'Press Ctrl+C'; });
		});
		var download = el('a', 'mbx-action', 'Download');
		download.href = downloadUrl;
		download.target = '_blank';
		download.rel = 'noopener';
		// Same rule as the chip's own download link: on a locked thread, a plain
		// GET would render the endpoint's raw refusal text — run the one-tap
		// unlock ceremony instead, then open the download.
		download.addEventListener('click', function (ev) {
			if (att.fortress) { ev.preventDefault(); fortressDownload(att); return; }
			if (!state.threadLocked) return; // unlocked / Standard — download directly
			ev.preventDefault();
			unlockVault().then(function (ok) {
				if (ok) { state.threadLocked = false; window.open(download.href, '_blank', 'noopener'); }
			});
		});
		var close = el('button', 'mbx-action mbx-primary', 'Close');
		close.type = 'button';
		close.addEventListener('click', function () { dismiss(); });
		// A PDF opens on its pages; this switches to its words and back.
		var toggle = el('button', 'mbx-action', 'Show text');
		toggle.type = 'button';
		toggle.disabled = true;
		toggle.addEventListener('click', function () { showPdfText(!pages.hidden); });
		if (isPdf) actions.appendChild(toggle);
		// Copying a picture is not what the Copy button does — it copies the
		// extracted text — so it is left out entirely rather than offered dead.
		if (!isImage) actions.appendChild(copy);
		actions.appendChild(download);
		actions.appendChild(close);
		modal.appendChild(actions);

		overlay.appendChild(modal);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) dismiss(); });
		document.body.appendChild(overlay);

		// An end-to-end attachment's decrypted text or picture does not outlive
		// the vault: a lock closes the modal.
		var offLock = (att.fortress && window.MailboxFortress && MailboxFortress.onLock)
			? MailboxFortress.onLock(function () { dismiss(); }) : null;

		// The blob URL holds the picture's bytes in memory until it is revoked,
		// so every way out of this modal goes through here.
		function dismiss() {
			closed = true;
			if (pdfView) { pdfView.destroy(); pdfView = null; }
			if (pdfDoc) { pdfDoc.destroy(); pdfDoc = null; }
			if (offLock) { offLock(); offLock = null; }
			if (blobUrl) { URL.revokeObjectURL(blobUrl); blobUrl = null; }
			document.removeEventListener('keydown', onKey);
			closeModal(overlay);
		}

		function onKey(e) {
			if (e.key !== 'Escape') return;
			dismiss();
		}
		document.addEventListener('keydown', onKey);

		// Columns and manifests need alignment; extracted prose is unreadable in
		// a monospace column.
		var MONOSPACE = { text: 1, xlsx: 1, archive: 1, xml: 1 };

		var STATUS_NOTE = {
			empty: 'This looks like a scanned document — there is no text layer to read. '
				+ 'Download it to view the pages.',
			secured: 'This document is password-protected or restricted, so its text cannot be read.',
			failed: 'This file could not be read as text.',
			too_large: 'This file is too large to preview. Download it to read it.'
		};

		function render(data) {
			data = data || {};
			if (data.locked) {
				// A sealed attachment is a content action like any other: offer
				// the one-tap ceremony, then ask again with the window open.
				note.textContent = 'Your vault is locked. Unlocking…';
				unlockVault().then(function (ok) {
					if (!ok) { note.textContent = 'Your vault is locked, so this attachment stays sealed.'; return; }
					state.threadLocked = false;
					note.textContent = 'Reading…';
					load();
				});
				return;
			}
			if (data.previewable === false) {
				note.textContent = data.reason || 'This kind of file cannot be shown as text.';
				return;
			}
			if (data.status !== 'ok') {
				note.textContent = STATUS_NOTE[data.status] || 'This file could not be read as text.';
				return;
			}

			pre.textContent = data.text || '';
			pre.classList.toggle('mbx-preview-mono', !!MONOSPACE[data.category]);
			pre.hidden = false;
			copy.disabled = false;

			var what = (data.category === 'archive') ? 'Contents' : 'Text only';
			if (att.fortress) what = 'Text only, read on this device';
			note.textContent = what + '. Nothing in this file is opened or run. '
				+ fmtBytes(data.size_bytes)
				+ (data.truncated ? ' — shown in part; the download has the rest.' : '.');
		}

		// Extensions to image types. The response's own Content-Type is not
		// trusted for this: it is whatever the sender declared, and most real
		// attachments declare octet-stream, which no browser will render.
		var IMAGE_TYPES = {
			png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif',
			webp: 'image/webp', avif: 'image/avif', bmp: 'image/bmp'
		};

		function loadImage() {
			// A sealed attachment needs an open window before the bytes exist to
			// fetch — otherwise the endpoint answers with its refusal page and
			// the picture would just fail to decode for the wrong reason.
			if (state.threadLocked) {
				note.textContent = 'Your vault is locked. Unlocking…';
				unlockVault().then(function (ok) {
					if (!ok) { note.textContent = 'Your vault is locked, so this attachment stays sealed.'; return; }
					state.threadLocked = false;
					note.textContent = 'Loading the picture…';
					loadImage();
				});
				return;
			}

			// An end-to-end picture is ciphertext on the server; MailboxFortress
			// fetches it and opens it here.
			var fetched = att.fortress ? MailboxFortress.attachmentBlob(att)
				: fetch(downloadUrl, { credentials: 'same-origin' }).then(function (res) {
				var type = res.headers.get('content-type') || '';
				// The download endpoint renders an HTML page for its own refusals
				// (no access, no longer available) rather than failing the request.
				if (!res.ok || /text\/html/i.test(type)) {
					throw new Error('This picture could not be loaded.');
				}
				return res.blob();
			});
			fetched.then(function (blob) {
				var ext = name.toLowerCase().split('.').pop();
				var typed = (blob.type && blob.type.indexOf('image/') === 0)
					? blob : new Blob([blob], { type: IMAGE_TYPES[ext] || 'image/png' });
				blobUrl = URL.createObjectURL(typed);
				img.onload = function () {
					img.hidden = false;
					note.textContent = 'The picture only — decoded as an image, and nothing else in '
						+ 'the file is opened or run. ' + fmtBytes(att.size_bytes) + '.';
				};
				img.onerror = function () {
					note.textContent = 'This file is not a picture your browser can show. '
						+ 'Download it if you want to open it yourself.';
				};
				img.src = blobUrl;
			}).catch(function (err) {
				note.textContent = (err && err.message) || 'This picture could not be loaded.';
			});
		}

		function load() {
			// End-to-end: the server holds ciphertext, so the words are read
			// here, from the bytes this browser opens (MailboxDocText).
			if (att.fortress) {
				MailboxFortress.attachmentText(att).then(render).catch(function (err) {
					note.textContent = (err && err.message) || 'This attachment could not be read.';
				});
				return;
			}
			apiV1(CFG.attachmentTextUrl, { attachment_id: String(att.id) })
				.then(render)
				.catch(function (err) {
					// The endpoint's own refusal is the useful sentence ("You do
					// not have access to this mailbox"); the generic line is only
					// for a request that never answered.
					note.textContent = (err && err.message) || 'This attachment could not be read.';
				});
		}

		// The PDF's plaintext bytes: opened here on Fortress, fetched through
		// the download endpoint otherwise (after the unlock on a locked thread).
		async function pdfBytes() {
			if (att.fortress) return MailboxFortress.attachmentBytes(att);
			if (state.threadLocked) {
				note.textContent = 'Your vault is locked. Unlocking…';
				if (!(await unlockVault())) throw new Error('Your vault is locked, so this attachment stays sealed.');
				state.threadLocked = false;
				note.textContent = 'Opening the PDF…';
			}
			var res = await fetch(downloadUrl, { credentials: 'same-origin' });
			var type = res.headers.get('content-type') || '';
			// The download endpoint renders an HTML page for its own refusals.
			if (!res.ok || /text\/html/i.test(type)) throw new Error('This PDF could not be fetched.');
			return new Uint8Array(await res.arrayBuffer());
		}

		function pagesNote() {
			note.textContent = (pdfDoc.count === 1 ? '1 page' : pdfDoc.count + ' pages')
				+ ', drawn as pictures' + (att.fortress ? ' on this device' : '')
				+ '. Nothing in this file is run, and its links do not open. '
				+ fmtBytes(att.size_bytes) + '.';
		}

		async function loadPdf() {
			try {
				var doc = await JoineryPdfPages.open(await pdfBytes());
				if (closed) { doc.destroy(); return; }
				pdfDoc = doc;
				pages.hidden = false;
				pdfView = await doc.mount(pages);
				if (closed) return;
				pagesNote();
				toggle.disabled = false;
			} catch (err) {
				if (closed) return;
				pages.hidden = true;
				var why = (err && err.name === 'PasswordException')
					? 'This PDF is password-protected, so its pages cannot be shown.'
					: ((err && /vault|fetched/i.test(err.message || '')) ? err.message
						: 'This file could not be opened as a PDF. Download it if you want to open it yourself.');
				note.textContent = why;
			}
		}

		function showPdfText(on) {
			pages.hidden = on;
			pre.hidden = !on || !pre.textContent;
			copy.disabled = !on || !pre.textContent;
			toggle.textContent = on ? 'Show pages' : 'Show text';
			if (!on) { pagesNote(); if (pdfView) pdfView.redraw(); return; }
			if (pdfText) { note.textContent = pdfText; return; }
			note.textContent = 'Reading…';
			pdfDoc.text().then(function (got) {
				if (closed) return;
				if (!got.text) {
					pdfText = 'There are no words to read in this PDF: it looks like a scanned '
						+ 'document. Show pages to see it.';
				} else {
					pre.textContent = got.text;
					pre.classList.remove('mbx-preview-mono');
					pre.hidden = !pages.hidden;
					pdfText = 'Text only' + (att.fortress ? ', read on this device' : '')
						+ '. Nothing in this file is run.'
						+ (got.truncated ? ' Shown in part; the download has the rest.' : '');
				}
				// Still on the text view (pages hidden) when the words arrive.
				if (pages.hidden) { note.textContent = pdfText; copy.disabled = !pre.textContent; }
			}).catch(function () {
				pdfText = 'The words in this PDF could not be read.';
				if (pages.hidden) note.textContent = pdfText;
			});
		}

		if (isImage) loadImage(); else if (isPdf) loadPdf(); else load();
	}

	// ---- Open a copy in the editor (Drive's opener offers) ----
	//
	// A Drive opener (the document editor) opens Drive files only, so an
	// attachment is opened by saving a copy of it into the member's Drive, in a
	// top-level "Mail attachments" folder made Standard on first use, and opening
	// that. The email's own attachment is never changed. The copy is an ordinary
	// Standard Drive file the server can read, so on a Private or Fortress
	// mailbox the member is told so, naming the file, before anything is saved.
	// The bytes travel through this browser on every level: an end-to-end
	// attachment can only be opened here, so that is the one path.

	var COPY_FOLDER = 'Mail attachments';

	// Office types by extension: the copy's type comes from its name, never
	// from what the sender declared.
	var OFFICE_MIME = {
		docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		odt: 'application/vnd.oasis.opendocument.text',
		ods: 'application/vnd.oasis.opendocument.spreadsheet',
		odp: 'application/vnd.oasis.opendocument.presentation',
		docm: 'application/vnd.ms-word.document.macroEnabled.12',
		dotx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
		dotm: 'application/vnd.ms-word.template.macroEnabled.12',
		xlsm: 'application/vnd.ms-excel.sheet.macroEnabled.12',
		xlsb: 'application/vnd.ms-excel.sheet.binary.macroEnabled.12',
		xltx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.template',
		xltm: 'application/vnd.ms-excel.template.macroEnabled.12',
		pptm: 'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
		potx: 'application/vnd.openxmlformats-officedocument.presentationml.template',
		potm: 'application/vnd.ms-powerpoint.template.macroEnabled.12',
		ott: 'application/vnd.oasis.opendocument.text-template',
		ots: 'application/vnd.oasis.opendocument.spreadsheet-template',
		otp: 'application/vnd.oasis.opendocument.presentation-template',
		doc: 'application/msword', dot: 'application/msword',
		xls: 'application/vnd.ms-excel', xlt: 'application/vnd.ms-excel',
		ppt: 'application/vnd.ms-powerpoint', pot: 'application/vnd.ms-powerpoint',
		rtf: 'application/rtf',
		txt: 'text/plain',
		csv: 'text/csv'
	};

	function extensionOf(name) {
		name = String(name || '').trim().toLowerCase();
		var dot = name.lastIndexOf('.');
		return dot > 0 ? name.slice(dot + 1) : '';
	}

	/** The opener offer for this attachment, by its extension, or null. */
	function openerFor(a) {
		var offers = CFG.attachmentOpeners || [];
		// A locked placeholder has no filename to go by.
		if (!offers.length || a.fortress_locked || !window.JoineryDriveUpload) return null;
		var ext = extensionOf(a.filename);
		if (!ext) return null;
		for (var i = 0; i < offers.length; i++) {
			if ((offers[i].extensions || []).indexOf(ext) !== -1) return offers[i];
		}
		return null;
	}

	/** 'fortress', 'private', 'standard', or '' when no mailbox says (a catch-all). */
	function attachmentLevel(a, m) {
		if (a.fortress) return 'fortress';
		var box = (m && m.alias_id != null) ? mailboxById(m.alias_id) : null;
		if (box) return box.security_level || 'standard';
		return '';
	}

	/** The attachment's plaintext as a Blob, on any level. */
	async function attachmentCopyBlob(a, downloadUrl) {
		if (a.fortress) {
			return new Blob([await MailboxFortress.attachmentBytes(a)]);
		}
		// A sealed (Private) attachment opens only inside an open window.
		if (state.threadLocked) {
			if (!(await unlockVault())) throw new Error('Your vault is locked, so this attachment stays sealed.');
			state.threadLocked = false;
		}
		var res = await fetch(downloadUrl, { credentials: 'same-origin' });
		var type = res.headers.get('content-type') || '';
		// The download endpoint renders an HTML page for its own refusals.
		if (!res.ok || /text\/html/i.test(type)) throw new Error('This attachment could not be fetched.');
		return res.blob();
	}

	/** Every item of one Drive folder (0 = the top), paging past the listing cap. */
	async function driveItems(folderId) {
		var items = [];
		for (var guard = 0; guard < 100; guard++) {
			var body = { view: 'mine', offset: items.length };
			if (folderId) body.folder_id = folderId;
			var r = await apiV1('drive_list', body);
			var page = (r && r.items) || [];
			items = items.concat(page);
			if (!r || !r.truncated || !page.length) break;
		}
		return items;
	}

	/** The member's "Mail attachments" folder, made Standard when there is none. */
	async function copyFolder() {
		var found = null;
		(await driveItems(0)).forEach(function (it) {
			if (!found && it.entity_type === 'folder' && !it.deleted && it.name === COPY_FOLDER) found = it;
		});
		if (!found) {
			try {
				found = (await apiV1('drive_folder_create', { name: COPY_FOLDER, protection_level: 'standard' })).folder;
			} catch (err) {
				// Made a moment ago, in another tab: use that one.
				if (!(err && err.data && err.data.reason === 'name_taken')) throw err;
				(await driveItems(0)).forEach(function (it) {
					if (!found && it.entity_type === 'folder' && !it.deleted && it.name === COPY_FOLDER) found = it;
				});
				if (!found) throw err;
			}
		}
		if (found.protection_level && found.protection_level !== 'standard') {
			throw new Error('Your "' + COPY_FOLDER + '" folder is ' + found.protection_level.charAt(0).toUpperCase()
				+ found.protection_level.slice(1) + ', so the editor can\'t open files in it. '
				+ 'Change its protection in Drive, or rename it.');
		}
		return found;
	}

	/** "Budget (2).xlsx", counting up past every name the folder holds. */
	function freeCopyName(name, taken) {
		var dot = name.lastIndexOf('.');
		var stem = dot > 0 ? name.slice(0, dot) : name;
		var ext = dot > 0 ? name.slice(dot) : '';
		for (var n = 2; n < 1000; n++) {
			var candidate = stem + ' (' + n + ')' + ext;
			if (!taken[candidate]) return candidate;
		}
		return stem + ' (' + Date.now() + ')' + ext;
	}

	/** The opener's answer on a Drive listing entry: {url} or {explain}. */
	function openWith(file, offer) {
		var list = (file && file.open_with) || [];
		for (var i = 0; i < list.length; i++) {
			if (list[i].key === offer.key) return list[i];
		}
		return { explain: 'The copy was saved in "' + COPY_FOLDER + '" in your Drive, but it can\'t be opened in the editor.' };
	}

	function copyToEditor(a, m, offer, downloadUrl) {
		// Trimmed: Drive names the copy's type by its extension.
		var name = String(a.filename || '').trim() || 'attachment';
		var level = attachmentLevel(a, m);

		var overlay = el('div', 'mbx-modal-overlay');
		var modal = el('div', 'mbx-modal mbx-copy-modal');
		var title = el('h3', 'mbx-modal-title', offer.label);
		var text = el('p', 'mbx-modal-help');
		var bar = el('div', 'mbx-copy-progress');
		var fill = el('span');
		bar.appendChild(fill);
		bar.hidden = true;
		var actions = el('div', 'mbx-modal-actions');
		modal.appendChild(title);
		modal.appendChild(text);
		modal.appendChild(bar);
		modal.appendChild(actions);
		overlay.appendChild(modal);

		var tab = null;
		var busy = false;
		var gone = false;   // dismissed (or the vault locked): nothing more happens
		function closeTab() {
			if (tab) { try { tab.close(); } catch (e) { /* already gone */ } tab = null; }
		}
		function onKey(e) { if (e.key === 'Escape' && !busy) dismiss(); }
		// Every way out closes a blank tab this dialog still holds.
		function dismiss() {
			gone = true;
			closeTab();
			if (offLock) { offLock(); offLock = null; }
			document.removeEventListener('keydown', onKey);
			closeModal(overlay);
		}
		// An end-to-end attachment's plaintext does not outlive the vault: a
		// lock closes the dialog and its tab, and drops what was opened.
		var offLock = (a.fortress && window.MailboxFortress && MailboxFortress.onLock)
			? MailboxFortress.onLock(function () { dismiss(); }) : null;
		function button(label, primary, fn) {
			var b = el('button', 'mbx-action' + (primary ? ' mbx-primary' : ''), label);
			b.type = 'button';
			b.addEventListener('click', fn);
			actions.appendChild(b);
			return b;
		}
		function say(sentence) {
			text.textContent = '';
			if (sentence instanceof Node) text.appendChild(sentence); else text.textContent = sentence;
		}
		function stop(sentence) {
			busy = false;
			if (gone) return;
			closeTab();
			bar.hidden = true;
			say(sentence);
			actions.textContent = '';
			button('Close', true, dismiss);
		}
		// The editor opens in a new tab. A browser blocks a tab opened once the
		// upload is done (the press that asked is long over), so it is opened
		// empty on the press and pointed at the editor when the copy is saved.
		function openBlankTab() {
			var w = null;
			try { w = window.open('', '_blank'); } catch (e) { w = null; }
			if (w) {
				try { w.opener = null; } catch (e) { /* not ours to change */ }
				// The new tab has the focus, so it says what is happening.
				try {
					w.document.title = 'Opening ' + name + '…';
					var line = w.document.createElement('p');
					line.style.cssText = 'font:16px system-ui,sans-serif;color:#52606d;margin:3rem auto;max-width:32rem;text-align:center';
					line.textContent = 'Saving a copy of ' + name + ' to your Drive, then opening it in the editor…';
					w.document.body.appendChild(line);
				} catch (e) { /* fine */ }
			}
			return w;
		}
		function finish(answer) {
			busy = false;
			if (gone) return;
			// The member closed the blank tab while the copy was saved.
			if (tab && tab.closed) tab = null;
			if (answer.url) {
				if (tab) {
					tab.location.href = answer.url;
					tab = null;
					dismiss();
					return;
				}
				// The browser refused even the empty tab: a link the member presses.
				bar.hidden = true;
				var p = document.createDocumentFragment();
				p.appendChild(document.createTextNode('The copy is saved in "' + COPY_FOLDER + '" in your Drive. '));
				var link = el('a', null, 'Open in editor');
				link.href = answer.url;
				link.target = '_blank';
				link.rel = 'noopener';
				link.addEventListener('click', function () { setTimeout(dismiss, 0); });
				p.appendChild(link);
				say(p);
				actions.textContent = '';
				button('Close', false, dismiss);
				return;
			}
			stop(answer.explain || 'The copy was saved, but it can\'t be opened in the editor.');
		}

		async function save(folder, blob, saveName) {
			bar.hidden = false;
			fill.style.width = '0%';
			say('Saving a copy…');
			actions.textContent = '';
			var init = {
				name: saveName,
				size_bytes: blob.size,
				mime_type: OFFICE_MIME[extensionOf(saveName)] || 'application/octet-stream',
				folder_id: folder.id
			};
			var sha = blob.size <= 64 * 1024 * 1024 ? await JoineryDriveUpload.sha256Hex(blob) : null;
			if (sha) init.sha256 = sha;
			var done = await JoineryDriveUpload.send(blob, init, null, function (f) {
				fill.style.width = Math.round(f * 100) + '%';
			});
			return done.file;
		}

		async function run() {
			busy = true;
			actions.textContent = '';
			bar.hidden = true;
			say('Saving a copy…');
			try {
				var blob = await attachmentCopyBlob(a, downloadUrl);
				var folder = await copyFolder();
				var file;
				try {
					file = await save(folder, blob, name);
				} catch (err) {
					if (!(err && err.data && err.data.reason === 'name_taken')) throw err;
					busy = false;
					if (gone) return;
					bar.hidden = true;
					askAboutTaken(folder, blob, err.data);
					return;
				}
				finish(openWith(file, offer));
			} catch (err) {
				stop((err && err.message) || 'The copy could not be saved.');
			}
		}

		// A file of that name is already in the folder: open it, or save another.
		function askAboutTaken(folder, blob, holder) {
			title.textContent = offer.label;
			var p = document.createDocumentFragment();
			p.appendChild(el('em', null, name));
			p.appendChild(document.createTextNode(' is already in "' + COPY_FOLDER + '".'));
			say(p);
			actions.textContent = '';
			if (holder && holder.holder_id) {
				button('Open that one', true, function () {
					if (!tab) tab = openBlankTab();
					busy = true;
					actions.textContent = '';
					say('Opening…');
					driveItems(folder.id).then(function (items) {
						var it = items.filter(function (x) { return x.entity_type === 'file' && x.id === holder.holder_id; })[0];
						if (!it) throw new Error('That copy is no longer in "' + COPY_FOLDER + '".');
						finish(openWith(it, offer));
					}).catch(function (err) { stop((err && err.message) || 'That copy could not be opened.'); });
				});
			}
			button('Save another copy', !(holder && holder.holder_id), function () {
				if (!tab) tab = openBlankTab();
				busy = true;
				actions.textContent = '';
				say('Saving a copy…');
				(async function () {
					var taken = {};
					(await driveItems(folder.id)).forEach(function (it) { if (!it.deleted) taken[it.name] = 1; });
					for (var attempt = 0; attempt < 5; attempt++) {
						var other = freeCopyName(name, taken);
						try {
							return await save(folder, blob, other);
						} catch (err) {
							// Taken a moment ago: count on.
							if (!(err && err.data && err.data.reason === 'name_taken')) throw err;
							taken[other] = 1;
						}
					}
					throw new Error('A free name for the copy could not be found.');
				})().then(function (file) { finish(openWith(file, offer)); })
					.catch(function (err) { stop((err && err.message) || 'The copy could not be saved.'); });
			});
			button('Cancel', false, dismiss);
		}

		document.addEventListener('keydown', onKey);
		overlay.addEventListener('click', function (e) { if (e.target === overlay && !busy) dismiss(); });

		// The member's plan has no editing (or the like): say so, nothing else.
		if (offer.explain) {
			say(offer.explain);
			button('Close', true, dismiss);
			document.body.appendChild(overlay);
			return;
		}

		// A sealed (Private) attachment on a locked thread opens only after the
		// unlock, and the passkey prompt needs this page focused: unlock first,
		// before any tab takes the focus, then a second press opens the tab.
		function start() {
			if (a.fortress || !state.threadLocked) {
				tab = openBlankTab();
				run();
				return;
			}
			busy = true;
			actions.textContent = '';
			say('Your vault is locked. Unlocking…');
			unlockVault().then(function (ok) {
				busy = false;
				if (gone) return;
				if (!ok) { stop('Your vault is locked, so this attachment stays sealed.'); return; }
				state.threadLocked = false;
				var ready = document.createDocumentFragment();
				ready.appendChild(document.createTextNode('Unlocked. Save the copy of '));
				ready.appendChild(el('em', null, name));
				ready.appendChild(document.createTextNode(' and open it?'));
				say(ready);
				button('Save a copy and open', true, start);
				button('Cancel', false, dismiss);
			}).catch(function () {
				stop('Your vault is locked, so this attachment stays sealed.');
			});
		}

		if (level === 'standard' && !state.threadLocked) {
			document.body.appendChild(overlay);
			start();
			return;
		}

		title.textContent = 'Open a copy in the editor?';
		var ask = document.createDocumentFragment();
		ask.appendChild(document.createTextNode('This saves a copy of '));
		ask.appendChild(el('em', null, name));
		ask.appendChild(document.createTextNode(' in your Drive, in "' + COPY_FOLDER + '", so the editor can open it. '
			+ 'The server can read that copy.'
			+ (level === 'private' || level === 'fortress' ? ' The email itself stays encrypted.' : '')));
		say(ask);
		button('Save a copy and open', true, start);
		button('Cancel', false, dismiss);
		document.body.appendChild(overlay);
	}

	// Human-readable byte size.
	function fmtBytes(n) {
		n = Number(n) || 0;
		if (n < 1024) return n + ' B';
		if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';
		return (n / (1024 * 1024)).toFixed(1) + ' MB';
	}

	// A file-type icon element, using the SAME image assets the admin Files page
	// uses (pdf / Word / Excel), an image placeholder for pictures, and a neutral
	// document glyph for types the Files page doesn't special-case.
	function fileIcon(type, name) {
		type = (type || '').toLowerCase();
		var lname = (name || '').toLowerCase();
		function ends(suf) { return lname.length >= suf.length && lname.slice(-suf.length) === suf; }

		var src = null;
		if (type.indexOf('image/') === 0) {
			src = '/assets/images/image_placeholder.png';
		} else if (type.indexOf('application/pdf') !== -1 || ends('.pdf')) {
			src = '/assets/images/pdf_icon_80px.png';
		} else if (type.indexOf('msword') !== -1 || type.indexOf('wordprocessingml.document') !== -1 ||
			ends('.doc') || ends('.docx')) {
			src = '/assets/images/microsoft_word_icon_80px.png';
		} else if (type.indexOf('spreadsheetml') !== -1 || type.indexOf('ms-excel') !== -1 ||
			ends('.xls') || ends('.xlsx')) {
			src = '/assets/images/excel_icon_80px.png';
		}

		if (src) {
			var img = el('img', 'mbx-attachment-icon');
			img.src = src;
			img.alt = '';
			img.loading = 'lazy';
			return img;
		}

		// Neutral document glyph (inline SVG so it always renders).
		var span = el('span', 'mbx-attachment-icon mbx-attachment-icon--generic');
		span.innerHTML = '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true">'
			+ '<path fill="#9aa5b1" d="M6 2h8l6 6v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z"/>'
			+ '<path fill="#e4e7eb" d="M14 2l6 6h-6z"/></svg>';
		return span;
	}

	// Do plugin-declared message actions apply to this message? Only to mail in a
	// Standard-level mailbox that is readable as plain text (never a sealed row),
	// and never to mail with no mailbox (a catch-all, whose level is its domain's).
	function messageActionsApply(m) {
		if (!CFG.messageActions || !CFG.messageActions.length) return false;
		if (!m || m.sealed || m.fortress_placeholder || !m.alias_id) return false;
		var box = (state.mailboxes || []).filter(function (b) {
			return String(b.alias_id) === String(m.alias_id);
		})[0];
		return !!box && (!box.security_level || box.security_level === 'standard');
	}

	// Gmail-style per-message kebab (⋮) menu — the per-message actions that are
	// not worth a button, kept out of the way until asked for.
	//
	// Show original follows original_source (specs/
	// mailbox_show_original_coverage.md): 'stored' and 'imap' answer with the
	// true RFC822 bytes (stored, or fetched live from the source mailbox);
	// 'headers' is a lean record whose retained header block it shows,
	// labeled; 'none' hides it rather than offering a dead end. Download .eml
	// is on every message the server can read: what it cannot find whole it
	// rebuilds from what is kept. Print works from the parsed body, so it is
	// always available.
	function kebabMenu(m, onReply) {
		var wrap = el('div', 'mbx-kebab-wrap');
		var btn = el('button', 'mbx-kebab', '⋮');
		btn.type = 'button';
		btn.title = 'More';
		btn.setAttribute('aria-label', 'More options');

		var menu = el('div', 'mbx-kebab-menu');
		menu.hidden = true;

		if (onReply) {
			[['reply', 'Reply'], ['reply_all', 'Reply all'], ['forward', 'Forward']].forEach(function (r) {
				var item = el('button', 'mbx-kebab-item', r[1]);
				item.type = 'button';
				item.addEventListener('click', function () {
					closeAllKebabs();
					onReply(r[0]);
				});
				menu.appendChild(item);
			});
			menu.appendChild(el('div', 'mbx-kebab-sep'));
		}

		var src = m.original_source || 'none';
		if (src !== 'none') {
			var original = el('button', 'mbx-kebab-item', 'Show original');
			original.type = 'button';
			original.addEventListener('click', function () {
				closeAllKebabs();
				openMessageSource(m);
			});
			menu.appendChild(original);
		}
		if (!m.sealed) {
			var download = el('a', 'mbx-kebab-item', 'Download .eml');
			download.href = CFG.exportUrlBase + '?message_id=' + encodeURIComponent(m.id);
			download.addEventListener('click', function () { closeAllKebabs(); });
			menu.appendChild(download);
		}

		// The print sheet is built on the server, which cannot read an end-to-end message.
		if (!m.sealed) {
			var print = el('a', 'mbx-kebab-item', 'Print');
			print.href = CFG.exportUrlBase + '?format=print&message_id=' + encodeURIComponent(m.id);
			print.target = '_blank';
			print.rel = 'noopener';
			print.addEventListener('click', function () { closeAllKebabs(); });
			menu.appendChild(print);
		}

		// Actions other plugins declare (plugin.json contracts mailbox.message_action), such as
		// Boards' "Make a card". Offered only on a message the server holds in the clear
		// at a Standard-level mailbox: the target page reads it through the same checks,
		// and putting decrypted text into a plugin's tables would break the promise of
		// the Private and Fortress levels.
		if (messageActionsApply(m)) {
			(CFG.messageActions || []).forEach(function (a) {
				var item = el('a', 'mbx-kebab-item', a.label);
				item.href = a.url + (a.url.indexOf('?') === -1 ? '?' : '&') + 'message_id=' + encodeURIComponent(m.id);
				item.target = '_blank';
				item.rel = 'noopener';
				item.addEventListener('click', function () { closeAllKebabs(); });
				menu.appendChild(item);
			});
		}

		// Every message has a history — an arrival, a send, or at least a saved
		// draft — so the timeline is offered on all of them.
		var logs = el('button', 'mbx-kebab-item', 'Show logs');
		logs.type = 'button';
		logs.addEventListener('click', function () {
			closeAllKebabs();
			openMessageTimeline(m);
		});
		menu.appendChild(logs);

		// Don't let kebab/menu clicks collapse the message (the head toggles it).
		btn.addEventListener('click', function (e) {
			e.stopPropagation();
			var willOpen = menu.hidden;
			closeAllKebabs();
			closeAllFolderPanels();
			menu.hidden = !willOpen;
		});
		menu.addEventListener('click', function (e) { e.stopPropagation(); });

		wrap.appendChild(btn);
		wrap.appendChild(menu);
		return wrap;
	}

	function closeAllKebabs() {
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-kebab-menu'), function (mn) {
			mn.hidden = true;
		});
	}

	// ---- compose-time direct indicator (docs/joinery_direct.md § The social signal) ----
	//
	// This is iMessage's blue/green compose field, and it is the part that
	// actually drives behaviour: you see the good path is available before you
	// send, so you want it. It states only what a sender can honestly know —
	// that the recipient's domain speaks the channel. Whether that person
	// accepts a direct delivery from you is theirs to answer live and is
	// deliberately not queryable, so the hint promises "can", never "will".
	// A message to one person only: one to several, in To, Cc or Bcc, goes to all
	// of them as ordinary email (DirectMailTransport::staysWhole()).
	var directHintTimer = null;
	var directHintAsk = 0;   // which question the line waits for: an older answer is not shown
	function queueDirectHint() {
		if (!CFG.directStatusUrl) return;
		clearTimeout(directHintTimer);
		directHintTimer = setTimeout(refreshDirectHint, 400);
	}
	function refreshDirectHint() {
		var hint = document.getElementById('mbx-direct-hint');
		var field = document.getElementById('mbx_to');
		if (!hint || !field) return;
		var ask = ++directHintAsk;
		var to = field.value.trim();
		var copies = ['mbx_cc', 'mbx_bcc'].some(function (id) {
			var f = document.getElementById(id);
			return !!f && f.value.trim() !== '';
		});
		if (!to || copies) { hint.hidden = true; return; }

		// The From mailbox goes along: a message only goes direct from a domain
		// this site holds a signing identity for, so a connected account's
		// address (or an unpublished hosted one) never earns the mark.
		joineryApi.post(CFG.directStatusUrl, { to: to, alias_id: composeAliasId() }).then(function (data) {
			if (ask !== directHintAsk) return;
			var map = (data && data.addresses) || {};
			var names = Object.keys(map);
			// Silence rather than a green-bubble counterpart: telling someone
			// their ordinary email is ordinary every time they address a
			// message is noise, and the absence of the fade is the signal.
			hint.hidden = names.length !== 1 || !map[names[0]];
			if (!hint.hidden) hint.textContent = 'Goes directly — no third party in the middle.';
		}).catch(function () { if (ask === directHintAsk) hint.hidden = true; });
	}

	// ---- compose attachments (AI chat pattern: paperclip, chips, drag-and-drop) ----
	// Held client-side (not the form's own file input) so a chip can be removed;
	// submitCompose() builds the FormData manually from this array.
	var pendingFiles = [];

	function renderAttachStrip() {
		var strip = $('#mbx-attach-strip');
		if (!strip) return;
		var existing = state.draftAttachments || [];
		if (!pendingFiles.length && !existing.length && !refusedFiles.length) { strip.hidden = true; strip.innerHTML = ''; return; }
		strip.hidden = false;
		strip.innerHTML = '';
		// Files that were not attached, each saying why, until the writer removes the note.
		refusedFiles.forEach(function (r, idx) {
			var chip = el('span', 'mbx-attach-chip mbx-attach-refused');
			chip.setAttribute('role', 'alert');
			chip.appendChild(el('span', 'mbx-attach-chip-name', r.name));
			chip.appendChild(el('span', 'mbx-attach-chip-size', 'Not attached: ' + r.why));
			var rm = el('button', 'mbx-attach-chip-remove', '×');
			rm.type = 'button';
			rm.setAttribute('aria-label', 'Remove the note about ' + r.name);
			rm.addEventListener('click', function () { refusedFiles.splice(idx, 1); renderAttachStrip(); });
			chip.appendChild(rm);
			strip.appendChild(chip);
		});
		// A reopened draft's already-saved attachments (they ride along on send via
		// draft_id, so they are not re-uploaded here). The × removes the file + its
		// manifest row from the draft server-side (Fix 3).
		existing.forEach(function (a) {
			var chip = el('span', 'mbx-attach-chip mbx-attach-saved');
			chip.appendChild(el('span', 'mbx-attach-chip-name', a.filename));
			chip.appendChild(el('span', 'mbx-attach-chip-size', fmtBytes(a.size_bytes)));
			chip.title = 'Saved on this draft';
			var rm = el('button', 'mbx-attach-chip-remove', '×');
			rm.type = 'button';
			rm.setAttribute('aria-label', 'Remove ' + a.filename);
			rm.addEventListener('click', function () { removeSavedAttachment(a.id); });
			chip.appendChild(rm);
			strip.appendChild(chip);
		});
		pendingFiles.forEach(function (file, idx) {
			var chip = el('span', 'mbx-attach-chip');
			chip.appendChild(el('span', 'mbx-attach-chip-name', file.name));
			chip.appendChild(el('span', 'mbx-attach-chip-size', fmtBytes(file.size)));
			var rm = el('button', 'mbx-attach-chip-remove', '×');
			rm.type = 'button';
			rm.setAttribute('aria-label', 'Remove ' + file.name);
			rm.addEventListener('click', function () {
				pendingFiles.splice(idx, 1);
				renderAttachStrip();
			});
			chip.appendChild(rm);
			strip.appendChild(chip);
		});
	}

	// Remove one already-saved attachment from the open draft (the saved-chip ×).
	function removeSavedAttachment(attId) {
		if (!state.draftId) { return; }
		joineryApi.post(CFG.draftAttachmentDeleteUrl, {
			draft_id: String(state.draftId), attachment_id: String(attId)
		}).then(function (data) {
			if (data && data.deleted) {
				state.draftAttachments = (state.draftAttachments || []).filter(function (a) { return a.id !== attId; });
				if (state.fortressDraft) {
					// The sealed manifest still names it until the next save rewrites it.
					state.fortressDraft.parts = state.fortressDraft.parts.filter(function (p) { return p.id !== attId; });
					markDraftDirty();
				}
				renderAttachStrip();
			}
		}).catch(function () {});
	}

	// Client-side preflight only (fast, friendly message); the server is the
	// authority and re-validates every file and the running total. A file
	// refused here stays in the strip as a note (refusedFiles) until the writer
	// removes it, and a send asks first: a file the writer chose never just
	// goes missing from the message.
	var refusedFiles = [];

	// Why one more file of `size` bytes cannot go on this message, or ''. What it
	// holds is counted as the server counts it: a pasted image is a file too.
	function whyRefused(size) {
		var maxFiles = CFG.maxFiles || 10;
		var maxFileBytes = CFG.maxFileBytes || 10485760;
		var maxTotalBytes = CFG.maxTotalBytes || 26214400;
		var sizes = pendingFiles.map(function (f) { return f.size; })
			.concat((state.draftAttachments || []).map(function (a) { return Number(a.size_bytes) || 0; }))
			.concat(shownImages().map(function (im) { return im.file ? im.file.size : 0; }));
		if (sizes.length >= maxFiles) return 'a message takes up to ' + maxFiles + ' files';
		if (size > maxFileBytes) return 'over the ' + fmtBytes(maxFileBytes) + ' per-file limit';
		if (sizes.reduce(function (sum, n) { return sum + n; }, size) > maxTotalBytes) {
			return 'it takes the attachments over the ' + fmtBytes(maxTotalBytes) + ' total limit';
		}
		return '';
	}

	function addFiles(list) {
		for (var i = 0; i < list.length; i++) {
			var why = whyRefused(list[i].size);
			if (why) refusedFiles.push({ name: list[i].name, why: why });
			else pendingFiles.push(list[i]);
		}
		renderAttachStrip();
		markDraftDirty();
	}

	// The files the strip says were not attached, as one sentence; '' for none.
	function refusedSummary() {
		return refusedFiles.map(function (r) { return r.name + ' (' + r.why + ')'; }).join('; ');
	}

	function clearPendingFiles() {
		pendingFiles = [];
		refusedFiles = [];
		renderAttachStrip();
	}

	// ---- rich-text composer (contenteditable + toolbar, no dependency) ----
	// Inline (pasted/dragged) images are held here (not in pendingFiles, so they
	// don't show as attachment chips); each carries a local id used as its cid:
	// placeholder. composerHtml() rewrites the display blob URL to cid:{localId};
	// the server embeds the file and rewrites cid:{localId} → a real Content-ID.
	var inlineImages = [];
	var inlineSeq = 0;

	function richEl() { return document.getElementById('mbx_body_rich'); }

	// The inline images the body still shows; one the writer deleted is not part
	// of the message (and is again if an undo brings it back).
	function shownImages() {
		if (!inlineImages.length) return [];
		var html = composerHtml();
		return inlineImages.filter(function (im) { return html.indexOf('cid:' + im.localId) !== -1; });
	}

	function updateRichPlaceholder() {
		var r = richEl();
		if (!r) return;
		var empty = r.textContent.trim() === '' && !r.querySelector('img');
		r.classList.toggle('mbx-rich-empty', empty);
	}

	function revokeInlineUrls() {
		inlineImages.forEach(function (im) {
			if (im.url) { try { URL.revokeObjectURL(im.url); } catch (e) {} }
		});
	}

	function clearComposer() {
		var r = richEl();
		if (r) r.innerHTML = '';
		revokeInlineUrls();
		inlineImages = [];
		quotePlaced = null;
		quoteInDraft = false;
		syncQuoteToggle();
		updateRichPlaceholder();
	}

	function setComposerHtml(html) {
		var r = richEl();
		if (r) r.innerHTML = html || '';
		updateRichPlaceholder();
	}

	// Reopen a draft's stored inline images (Fix 7): swap each cid:{content_id} img
	// src for its signed URL and stamp data-mbx-cid, so the image renders in the editor
	// and composerHtml() maps it back to cid:{content_id} for the next save/send.
	function rewriteInlineCids(html, inline) {
		if (!inline || !inline.length) { return html; }
		var map = {};
		inline.forEach(function (im) { if (im.content_id && im.url) map[im.content_id] = im.url; });
		var tmp = document.createElement('div');
		tmp.innerHTML = html || '';
		Array.prototype.forEach.call(tmp.querySelectorAll('img'), function (img) {
			var src = img.getAttribute('src') || '';
			if (src.indexOf('cid:') === 0) {
				var cid = src.slice(4);
				if (map[cid]) {
					img.setAttribute('src', map[cid]);
					img.setAttribute('data-mbx-cid', cid);
				}
			}
		});
		return tmp.innerHTML;
	}

	// The outgoing HTML: clone the editor, swap each inline image's display blob
	// URL for its cid: placeholder, and drop the editing-only data attribute.
	// The clone lives in an inert document: in this one, an <img> given a cid:
	// src starts a load, which the page's CSP refuses with a console error.
	function composerHtml(withoutQuote) {
		var r = richEl();
		if (!r) return '';
		var clone = document.implementation.createHTMLDocument('').importNode(r, true);
		var q = clone.querySelector('[data-mbx-quote]');
		if (q && withoutQuote) q.parentNode.removeChild(q);
		else if (q) {
			// The quote's CSS gap goes with the class: a blank line keeps it.
			q.removeAttribute('data-mbx-quote');
			q.removeAttribute('class');
			q.parentNode.insertBefore(clone.ownerDocument.createElement('br'), q);
		}
		Array.prototype.forEach.call(clone.querySelectorAll('img'), function (img) {
			var lid = img.getAttribute('data-mbx-cid');
			if (lid) { img.setAttribute('src', 'cid:' + lid); img.removeAttribute('data-mbx-cid'); }
		});
		var html = clone.innerHTML.trim();
		// An empty editor serializes to '' or a stray <br> — normalize to empty.
		return (html === '<br>' || html === '<div><br></div>') ? '' : html;
	}

	// Plaintext fallback (mobile / degraded clients); the server re-derives its own
	// from the sanitized HTML, so this is only the `body` param backstop.
	function composerText(withoutQuote) {
		var r = richEl();
		if (!r) return '';
		var q = r.querySelector('[data-mbx-quote]');
		var tidy = function (t) { return String(t || '').replace(/ /g, ' ').trim(); };
		if (!withoutQuote || !q) return tidy(r.innerText);
		// Read around the quote, never moving it: taking the live node out and
		// back would throw the writer's caret and selection out of it.
		if (q.parentNode !== r) {
			var whole = r.innerText, inner = q.innerText, at = inner ? whole.indexOf(inner) : -1;
			return tidy(at === -1 ? whole : whole.slice(0, at) + whole.slice(at + inner.length));
		}
		var parts = [];
		Array.prototype.forEach.call(r.childNodes, function (n) {
			if (n === q) return;
			parts.push(n.nodeType === 1 ? n.innerText : (n.nodeType === 3 ? n.nodeValue : ''));
		});
		return tidy(parts.join('\n'));
	}

	// ---- the quote of a reply or forward ----
	// A reply or forward opens with the message it answers in the composer,
	// below the writer's text and folded behind Show quoted text, to read, trim
	// or delete. quotePlaced is what the quote held when it was put there. While
	// the quote still holds exactly that, the send carries the writer's text
	// alone and the server adds the original as it always has, with its
	// formatting and images whole (quote=original). Once the writer edits or
	// deletes it, the send carries the body as written (quote=in_body) and the
	// server adds nothing.
	var quotePlaced = null;
	// A reopened draft whose body already holds the quote as the writer left it.
	var quoteInDraft = false;

	function quoteEl() { var r = richEl(); return r ? r.querySelector('[data-mbx-quote]') : null; }

	// What a send or draft says about the quote: in_body once the writer changed
	// the one placed, else original (nothing placed, or placed and untouched).
	function quoteMode() {
		if (quoteInDraft) return 'in_body';
		if (quotePlaced === null) return 'original';
		var q = quoteEl();
		if (!q || q.innerHTML !== quotePlaced) return 'in_body';
		// Words or an image below the quote: sent as written, or the server's
		// quote would go under them and move them above it.
		var r = richEl();
		for (var n = q; n && n !== r; n = n.parentNode) {
			for (var sib = n.nextSibling; sib; sib = sib.nextSibling) {
				if ((sib.textContent || '').replace(/ /g, ' ').trim() !== '') return 'in_body';
				if (sib.nodeName === 'IMG' || (sib.querySelector && sib.querySelector('img'))) return 'in_body';
			}
		}
		return 'original';
	}

	// The tags the server's sanitizer keeps (MailboxHtmlSanitizer); block tags
	// it would flatten become div, so the quote reads in lines; what cannot be
	// shown safely in the composer (scripts, styles, frames, forms, images,
	// media) is left out, an image keeping its alt text. Untrusted mail is
	// parsed in an inert document and rebuilt node by node, so nothing of it
	// runs or loads here.
	var QUOTE_KEEP = { P: 'p', BR: 'br', DIV: 'div', B: 'b', STRONG: 'strong', I: 'i', EM: 'em', U: 'u', A: 'a',
		UL: 'ul', OL: 'ol', LI: 'li', BLOCKQUOTE: 'blockquote' };
	var QUOTE_BLOCK = /^(H[1-6]|TABLE|TBODY|THEAD|TFOOT|TR|TD|TH|CAPTION|SECTION|ARTICLE|HEADER|FOOTER|MAIN|NAV|ASIDE|CENTER|PRE|ADDRESS|FIGURE|FIGCAPTION|DL|DT|DD|HR)$/;
	var QUOTE_DROP = /^(SCRIPT|STYLE|HEAD|TITLE|META|LINK|BASE|IFRAME|FRAME|FRAMESET|OBJECT|EMBED|APPLET|SVG|MATH|NOSCRIPT|TEMPLATE|FORM|INPUT|BUTTON|SELECT|TEXTAREA|IMG|PICTURE|SOURCE|VIDEO|AUDIO|TRACK|CANVAS|MAP|AREA)$/;

	function cleanQuoteHtml(html) {
		var doc = new DOMParser().parseFromString(String(html || ''), 'text/html');
		var out = document.implementation.createHTMLDocument('');
		var root = out.createElement('div');
		var walk = function (from, to) {
			Array.prototype.forEach.call(from.childNodes, function (n) {
				if (n.nodeType === 3) { to.appendChild(out.createTextNode(n.nodeValue)); return; }
				if (n.nodeType !== 1) return;
				var tag = String(n.tagName).toUpperCase();
				if (QUOTE_DROP.test(tag)) {
					var alt = tag === 'IMG' ? String(n.getAttribute('alt') || '').trim() : '';
					if (alt) to.appendChild(out.createTextNode('[' + alt + ']'));
					return;
				}
				var keep = QUOTE_KEEP[tag] || (QUOTE_BLOCK.test(tag) ? 'div' : null);
				if (!keep) { walk(n, to); return; }
				var made = out.createElement(keep);
				if (keep === 'a') {
					var href = String(n.getAttribute('href') || '').trim();
					if (/^(https?:\/\/|mailto:)/i.test(href)) made.setAttribute('href', href);
				}
				walk(n, made);
				// A layout table's empty cells and wrappers show nothing: left out.
				if (keep === 'div' && !made.textContent.trim() && !made.querySelector('br')) return;
				to.appendChild(made);
			});
		};
		walk(doc.body || doc.documentElement, root);
		return root.innerHTML;
	}

	function plainQuoteHtml(text) {
		var out = document.implementation.createHTMLDocument('');
		var root = out.createElement('div');
		String(text || '').replace(/\r\n?/g, '\n').split('\n').forEach(function (line, i) {
			if (i) root.appendChild(out.createElement('br'));
			root.appendChild(out.createTextNode(line));
		});
		return root.innerHTML;
	}

	// This browser's time zone: the quote's date is written in it, here and,
	// for an untouched quote, by the server (quote_tz), so both say one time.
	function quoteTimeZone() {
		try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { return ''; }
	}

	// "Tue, Dec 1, 2026 at 10:00 AM EST": the server's form (MailboxSender::displayDate).
	function quoteDate(iso) {
		var d = new Date(String(iso || '').replace(' ', 'T') + 'Z');
		if (isNaN(d.getTime())) return String(iso || '');
		try {
			var p = {};
			new Intl.DateTimeFormat('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric',
				hour: 'numeric', minute: '2-digit', hour12: true, timeZoneName: 'short' })
				.formatToParts(d).forEach(function (x) { p[x.type] = x.value; });
			return p.weekday + ', ' + p.month + ' ' + p.day + ', ' + p.year + ' at ' + p.hour + ':' + p.minute
				+ ' ' + String(p.dayPeriod || '').toUpperCase() + ' ' + p.timeZoneName;
		} catch (e) {
			return d.toLocaleString();
		}
	}

	// The quote's HTML for a source message as this browser holds it ('' when
	// it holds no readable body: an end-to-end message not opened here).
	function quoteHtmlFor(mode, source) {
		if (!source || source.fortress_placeholder) return '';
		var body = source.body_html ? cleanQuoteHtml(source.body_html) : plainQuoteHtml(source.body_plain);
		var esc = function (v) { return plainQuoteHtml(String(v || '').replace(/\s+/g, ' ').trim()); };
		if (mode === 'forward') {
			return '<div>---------- Forwarded message ----------<br>From: ' + esc(source.sender)
				+ '<br>Date: ' + esc(quoteDate(source.received_time)) + '<br>Subject: ' + esc(source.subject)
				+ '<br>To: ' + esc(source.to || source.recipient)
				+ (source.cc ? '<br>Cc: ' + esc(source.cc) : '') + '</div><br><div>' + body + '</div>';
		}
		return '<div>On ' + esc(quoteDate(source.received_time)) + ', ' + esc(source.sender) + ' wrote:</div>'
			+ '<blockquote>' + body + '</blockquote>';
	}

	// Put the quote of `source` at the end of the composer: a reply's folded,
	// a forward's open (what is forwarded is the message, as in every client).
	// A message that cannot be shown leaves a compose without one, and the
	// server adds the original on send, as for any client.
	function placeQuote(mode, source) {
		try {
			var r = richEl();
			if (!r || mode === 'new' || quoteEl()) return;
			var html = quoteHtmlFor(mode, source);
			if (!html) return;
			var block = document.createElement('div');
			block.className = 'mbx-quote-block' + (mode === 'forward' ? '' : ' mbx-quote-folded');
			block.setAttribute('data-mbx-quote', '1');
			// The gap above it is CSS, not a line inside it: a line inside would be
			// where the caret lands and the first keystroke would edit the quote.
			block.innerHTML = html;
			// The writer's line, outside the quote, when nothing else is (no
			// signature): composerHtml() reads a lone blank line as empty.
			if (!r.firstChild) r.innerHTML = '<div><br></div>';
			r.appendChild(block);
			quotePlaced = block.innerHTML;
			state.composeSourceMsg = source;
		} catch (e) {
			var stray = quoteEl();
			if (stray) stray.parentNode.removeChild(stray);
			quotePlaced = null;
		}
		syncQuoteToggle();
		updateRichPlaceholder();
	}

	// The Show quoted text button under the composer: there while a quote is.
	function syncQuoteToggle() {
		var r = richEl();
		if (!r) return;
		var btn = document.getElementById('mbx-quote-toggle');
		if (!btn) {
			btn = document.createElement('button');
			btn.type = 'button';
			btn.id = 'mbx-quote-toggle';
			btn.className = 'mbx-quote-toggle';
			btn.addEventListener('click', function () {
				var q = quoteEl();
				if (!q) { syncQuoteToggle(); return; }
				q.classList.toggle('mbx-quote-folded');
				syncQuoteToggle();
			});
			r.parentNode.insertBefore(btn, r.nextSibling);
		}
		var q = quoteEl();
		btn.hidden = !q;
		if (q) {
			var folded = q.classList.contains('mbx-quote-folded');
			var fwd = document.getElementById('mbx_mode').value === 'forward';
			btn.textContent = folded ? (fwd ? '··· Show forwarded message' : '··· Show quoted text')
				: (fwd ? 'Hide forwarded message' : 'Hide quoted text');
			btn.setAttribute('aria-expanded', folded ? 'false' : 'true');
		}
	}

	function execCmd(cmd) {
		var r = richEl();
		if (r) r.focus();
		if (cmd === 'createLink') {
			var url = window.prompt('Link URL:', 'https://');
			if (!url) return;
			if (!/^(https?:\/\/|mailto:)/i.test(url)) { url = 'https://' + url; }
			document.execCommand('createLink', false, url);
		} else {
			document.execCommand(cmd, false, null);
		}
		updateRichPlaceholder();
	}

	function insertInlineImage(file) {
		if (!file || file.type.indexOf('image/') !== 0) return;
		var why = whyRefused(file.size);
		if (why) {
			refusedFiles.push({ name: file.name || 'Pasted image', why: why });
			renderAttachStrip();
			return;
		}
		var localId = 'inl' + (++inlineSeq) + Math.random().toString(36).slice(2, 6);
		// Unique filename so the server matches this upload to its manifest entry.
		var uniqueName = localId + '-' + (file.name || 'image.png').replace(/[^A-Za-z0-9._-]/g, '_');
		var renamed = new File([file], uniqueName, { type: file.type });
		var url = URL.createObjectURL(renamed);
		inlineImages.push({ localId: localId, file: renamed, url: url });
		var r = richEl();
		if (r) r.focus();
		document.execCommand('insertHTML', false,
			'<img src="' + url + '" data-mbx-cid="' + localId + '" style="max-width:100%">');
		updateRichPlaceholder();
		markDraftDirty();
	}

	function onRichPaste(e) {
		var items = e.clipboardData && e.clipboardData.items;
		if (!items) return;
		for (var i = 0; i < items.length; i++) {
			if (items[i].kind === 'file' && items[i].type.indexOf('image/') === 0) {
				var file = items[i].getAsFile();
				if (file) { e.preventDefault(); insertInlineImage(file); }
			}
		}
	}

	function mailboxById(aliasId) {
		return state.mailboxes.filter(function (m) { return String(m.alias_id) === String(aliasId); })[0] || null;
	}

	function closeModal(overlay) {
		if (overlay && overlay.parentNode) overlay.parentNode.removeChild(overlay);
	}

	// "Show original" — the message as it arrived on the wire (headers and
	// all), read through mailbox/message_source. The endpoint scopes the read
	// to the caller's own grants, so this is the same answer on the member mount
	// and the admin one. The source may be stored here, fetched live from the
	// message's source mailbox, or — for a lean record that kept only its
	// header block — a reconstruction the endpoint flags and the note labels.
	//
	// A huge original is cut short rather than poured into a modal, and one may
	// be unavailable after all (expunged at the source). The endpoint says which
	// happened and the modal repeats it, because "there is no original" and "we
	// failed to read it" are different facts.
	function openMessageSource(m) {
		var overlay = el('div', 'mbx-modal-overlay');
		var modal = el('div', 'mbx-modal mbx-source-modal');
		modal.appendChild(el('h3', 'mbx-modal-title', 'Original message'));
		var note = el('p', 'mbx-modal-help', 'Loading…');
		modal.appendChild(note);

		var pre = el('pre', 'mbx-source');
		pre.hidden = true;
		modal.appendChild(pre);

		var actions = el('div', 'mbx-modal-actions');
		var copy = el('button', 'mbx-action', 'Copy');
		copy.type = 'button';
		copy.disabled = true;
		copy.addEventListener('click', function () {
			var write = navigator.clipboard && navigator.clipboard.writeText
				? navigator.clipboard.writeText(pre.textContent) : Promise.reject();
			write.then(function () {
				copy.textContent = 'Copied';
				setTimeout(function () { copy.textContent = 'Copy'; }, 1500);
			}).catch(function () { copy.textContent = 'Press Ctrl+C'; });
		});
		var close = el('button', 'mbx-action mbx-primary', 'Close');
		close.type = 'button';
		close.addEventListener('click', function () { closeModal(overlay); });
		actions.appendChild(copy);
		actions.appendChild(close);
		modal.appendChild(actions);

		overlay.appendChild(modal);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) closeModal(overlay); });
		document.body.appendChild(overlay);

		// Esc closes, and the listener leaves with the modal.
		function onKey(e) {
			if (e.key !== 'Escape') return;
			document.removeEventListener('keydown', onKey);
			closeModal(overlay);
		}
		document.addEventListener('keydown', onKey);

		function render(data) {
			data = data || {};
			if (data.locked) {
				// A sealed original is a content action like any other: offer the
				// one-tap ceremony, then ask again with the window open.
				note.textContent = 'Your vault is locked. Unlocking…';
				unlockVault().then(function (ok) {
					if (!ok) { note.textContent = 'Your vault is locked, so the original stays sealed.'; return; }
					state.threadLocked = false;
					note.textContent = 'Loading…';
					load();
				});
				return;
			}
			if (data.available === false) {
				note.textContent = data.reason || 'No original was stored for this message.';
				return;
			}
			if (typeof data.source !== 'string') {
				note.textContent = 'The original could not be read.';
				return;
			}
			pre.textContent = data.source;
			if (data.reconstructed) {
				note.textContent = 'Original headers plus the decoded text body — '
					+ 'the raw wire bytes were not retained.';
			} else {
				note.textContent = data.truncated
					? ('The message exactly as it arrived — showing the first '
						+ fmtBytes(data.source.length) + ' of ' + fmtBytes(data.size_bytes) + '.')
					: ('The message exactly as it arrived, headers and all — '
						+ fmtBytes(data.size_bytes) + '.');
			}
			pre.hidden = false;
			copy.disabled = false;
		}

		function load() {
			apiV1(CFG.messageSourceUrl, { message_id: String(m.id) })
				.then(render)
				.catch(function (err) {
					// The endpoint's own refusal is the useful sentence ("You do
					// not have access to this mailbox"); the generic line is only
					// for a request that never answered.
					note.textContent = (err && err.message) || 'The original could not be read.';
				});
		}
		load();
	}

	// ── Show logs: the message timeline ──────────────────────────────────
	//
	// Everything the platform recorded about one message, oldest first
	// (specs/mailbox_message_timeline.md). Each line is a stored fact or the
	// carrier's live answer; the notes under the list are the honest "no answer"
	// sentences. A delivery line whose carrier can be asked again carries a
	// Check again button; a sealed message with a closed window shows what it
	// can and offers the unlock.

	/** 16 Sep 2026, 2:02:11 pm — the exact moment, because a timeline is about order. */
	function fmtMoment(iso) {
		if (!iso) return '';
		var d = new Date(iso.replace(' ', 'T') + 'Z');
		if (isNaN(d.getTime())) return iso;
		var day = d.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' });
		return day + ', ' + hour12(d) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds()) + ' ' + ampm(d);
	}

	function openMessageTimeline(m) {
		var overlay = el('div', 'mbx-modal-overlay');
		var modal = el('div', 'mbx-modal mbx-timeline-modal');
		modal.appendChild(el('h3', 'mbx-modal-title', 'Message timeline'));
		var note = el('p', 'mbx-modal-help', 'Loading…');
		modal.appendChild(note);

		var list = el('ol', 'mbx-timeline');
		list.hidden = true;
		modal.appendChild(list);
		var notes = el('ul', 'mbx-timeline-notes');
		notes.hidden = true;
		modal.appendChild(notes);

		var actions = el('div', 'mbx-modal-actions');
		var close = el('button', 'mbx-action mbx-primary', 'Close');
		close.type = 'button';
		close.addEventListener('click', function () { closeModal(overlay); });
		actions.appendChild(close);
		modal.appendChild(actions);

		overlay.appendChild(modal);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) closeModal(overlay); });
		document.body.appendChild(overlay);

		function onKey(e) {
			if (e.key !== 'Escape') return;
			document.removeEventListener('keydown', onKey);
			closeModal(overlay);
		}
		document.addEventListener('keydown', onKey);

		var unlockOffered = false;
		function render(data) {
			data = data || {};
			var events = Array.isArray(data.events) ? data.events : [];
			list.innerHTML = '';
			notes.innerHTML = '';

			if (!events.length) {
				note.textContent = 'Nothing has been recorded about this message.';
				list.hidden = true;
				notes.hidden = true;
				return;
			}
			note.textContent = events.length + (events.length === 1 ? ' event' : ' events')
				+ ', oldest first. Times are in your timezone.';

			var checkAgain = null;
			events.forEach(function (ev) {
				var li = el('li', 'mbx-timeline-item kind-' + (ev.kind || 'event'));
				var when = el('span', 'mbx-timeline-time', ev.time ? fmtMoment(ev.time) : '');
				if (!ev.time) when.classList.add('is-timeless');
				li.appendChild(when);
				var body = el('div', 'mbx-timeline-body');
				body.appendChild(el('div', 'mbx-timeline-title', ev.title || ''));
				if (ev.detail) body.appendChild(el('div', 'mbx-timeline-detail', ev.detail));
				var meta = ev.meta || {};
				if (ev.kind === 'delivery' && meta.refreshable) {
					var sub = el('div', 'mbx-timeline-detail is-muted');
					sub.textContent = meta.checked_time ? ('checked ' + fmtTime(meta.checked_time)) : '';
					body.appendChild(sub);
					checkAgain = checkAgain || meta.carrier || 'the carrier';
				}
				li.appendChild(body);
				list.appendChild(li);
			});
			list.hidden = false;

			(data.notes || []).forEach(function (n) { notes.appendChild(el('li', null, n)); });
			notes.hidden = !notes.children.length;

			// One Check again for the whole panel: it re-asks every carrier that
			// can be asked, which is what a person pressing it means.
			var old = actions.querySelector('.mbx-timeline-refresh');
			if (old) old.remove();
			if (checkAgain) {
				var again = el('button', 'mbx-action mbx-timeline-refresh', 'Check ' + checkAgain + ' again');
				again.type = 'button';
				again.addEventListener('click', function () {
					again.disabled = true;
					again.textContent = 'Checking…';
					load(true);
				});
				actions.insertBefore(again, close);
			}

			if (data.locked && !unlockOffered) {
				// Sealed lines are missing; offer the one-tap ceremony once, then
				// ask again with the window open.
				unlockOffered = true;
				note.textContent += ' Some lines are sealed — unlocking…';
				unlockVault().then(function (ok) {
					if (!ok) { note.textContent += ' Your vault stayed locked, so those lines are hidden.'; return; }
					state.threadLocked = false;
					load(false);
				});
			}
		}

		function load(refresh) {
			var payload = { message_id: String(m.id) };
			if (refresh) payload.refresh_delivery = '1';
			apiV1(CFG.messageTimelineUrl, payload)
				.then(render)
				.catch(function (err) {
					note.textContent = (err && err.message) || 'The timeline could not be read.';
				});
		}
		load(false);
	}

	// Place the caret at the very start of an element (so the user types ABOVE an
	// inserted signature).
	function placeCaretAtStart(elem) {
		try {
			var range = document.createRange();
			range.setStart(elem, 0);
			range.collapse(true);
			var sel = window.getSelection();
			sel.removeAllRanges();
			sel.addRange(range);
		} catch (e) {}
	}

	// Insert the mailbox's signature into an EMPTY composer, with blank room above
	// it and the caret at the top. No-op when there is no signature.
	function insertSignature(aliasId) {
		var mb = mailboxById(aliasId);
		var sig = mb && mb.signature ? mb.signature : '';
		var r = richEl();
		if (!sig || !r) return;
		var q = quoteEl();
		r.innerHTML = '<div><br></div><div><br></div><div class="mbx-sig-block">' + sig + '</div>';
		if (q) r.appendChild(q);
		updateRichPlaceholder();
		placeCaretAtStart(r);
	}

	// The composer holds nothing but (optionally) an inserted signature block —
	// safe to swap the signature when the From identity changes.
	function isComposerEmptyExceptSignature() {
		var r = richEl();
		if (!r) return true;
		var clone = r.cloneNode(true);
		var sig = clone.querySelector('.mbx-sig-block');
		if (sig) sig.parentNode.removeChild(sig);
		var q = clone.querySelector('[data-mbx-quote]');
		if (q) q.parentNode.removeChild(q);
		return (clone.innerText || '').replace(/ /g, ' ').trim() === '' && !clone.querySelector('img');
	}

	// ---- contact panel (§ Phase 5) ----
	var contextCache = {}; // message_id -> payload, per session
	var contextAsk = 0;    // counts what the panel was last given to show: an answer asked for before that is not painted

	// ---- the right column ----
	//
	// Two panels stacked: whatever a plugin has docked in the top slot (the
	// joinery_ai panel today) and the reader's own Contact/Contacts panel below.
	// Neither knows about the other. The column shows while EITHER holds
	// something, and collapses to a labelled spine only when every panel in it
	// is collapsed — so one open panel keeps the column its full width.
	//
	// A docked panel's whole contract: mark its root data-collapsed="true" while
	// collapsed and data-loading="true" while its first content is on the way,
	// and fire a bubbling 'joinerypanelcontent' event whenever either or what it
	// holds changes.
	function peopleSlot() { return $('#mbx-context-people'); }

	function syncContextColumn() {
		var aside = $('#mbx-context');
		if (!aside) return;
		var slots = aside.querySelectorAll('.mbx-context-slot');
		var filled = false;
		var allCollapsed = true;
		Array.prototype.forEach.call(slots, function (slot) {
			if (slot.hidden || !slot.childElementCount) return;
			filled = true;
			// The reader's own panel says it is collapsed with the class it has
			// always used; a docked panel says so with the data attribute.
			var collapsed = slot.classList.contains('mbx-context-collapsed')
				|| !!slot.querySelector('[data-collapsed="true"]');
			if (!collapsed) allCollapsed = false;
		});
		aside.hidden = !filled;
		// A docked panel still loading its first content (data-loading) is about
		// to grow; every slot below it stays out of the layout until it settles,
		// so the growth pushes nothing down the column. A collapsed panel does not
		// grow, so it holds nothing back.
		var holding = false;
		Array.prototype.forEach.call(slots, function (slot) {
			slot.classList.toggle('mbx-context-waiting', holding);
			if (!slot.hidden && slot.querySelector('[data-loading="true"]:not([data-collapsed="true"])')) holding = true;
		});
		var spine = filled && allCollapsed;
		aside.classList.toggle('mbx-context-collapsed', spine);
		// The other half of the contract: a docked panel is told when the column
		// it lives in has narrowed to a spine, so it can turn its own header on
		// its side the way the reader's does. It cannot read our classes, and
		// should not have to.
		Array.prototype.forEach.call(slots, function (slot) {
			slot.setAttribute('data-spine', spine ? 'true' : 'false');
		});
	}

	// Lazily fetch + render who the thread's counterparty is: their entry in the
	// caller's contact store, plus (admin only, CFG.canSeeContext) their account here.
	// The client sends a message id (never an address), so the endpoint can't be a
	// membership oracle.
	function loadSenderContext(messages) {
		var panel = peopleSlot();
		if (!panel) return;
		if (!CFG.canSeeContext) { hidePeoplePanel(); return; }
		contextAsk++;
		var target = lastInboundOrLast(messages);
		// Nothing to say about a counterparty here (no message, mail belonging to no
		// mailbox, or a discarded conversation the endpoint declines to describe):
		// the panel goes back to the mailbox's contacts rather than blanking, so the
		// column does not appear and vanish as threads open.
		if (!target || target.alias_id == null || state.trashView) { refreshContactsPanel(); return; }
		var mid = target.id;
		if (contextCache[mid]) { renderSenderContext(contextCache[mid]); return; }
		fetchSenderContext(mid);
	}

	function fetchSenderContext(mid) {
		var ask = contextAsk;
		// Emptied meanwhile (a lock, a contact added): this answer is from before.
		var cache = contextCache;
		joineryApi.post(CFG.senderContextUrl, { message_id: String(mid) }).then(function (data) {
			data = data || {};
			var shown = ask === contextAsk;
			// An end-to-end message's addresses open only here, so the server has
			// no one to describe.
			if (data.locked || data.fortress) { if (shown) hidePeoplePanel(); return; }
			cache[mid] = data;
			if (shown) renderSenderContext(data);
		}).catch(function () { if (ask === contextAsk) hidePeoplePanel(); });
	}

	/** Nothing to say about a person here — this panel steps out of the column. */
	function hidePeoplePanel() {
		contextAsk++;
		var panel = peopleSlot();
		if (!panel) return;
		panel.hidden = true;
		panel.innerHTML = '';
		syncContextColumn();
	}

	function contextSection(t) { return el('div', 'mbx-context-section', t); }

	// "Name <address>" when the message carried a display name — what the contact
	// store stores, so a one-click add keeps the name it showed in the thread.
	function contactToken(data) {
		var name = (data.display_name || '').replace(/["<>]/g, '').trim();
		return name ? ('"' + name + '" <' + data.address + '>') : data.address;
	}

	// "Not in Contacts" plus the one-click Add that keeps {address, display_name}
	// in the mailbox's store and re-reads the panel from the server's answer.
	// One row serves the counterparty card and every "also on this message" card.
	function addContactRow(person, aliasId) {
		var row = el('div', 'mbx-context-addrow');
		row.appendChild(el('span', 'mbx-context-note', 'Not in Contacts'));
		var add = el('button', 'mbx-context-add', '+ Add');
		add.type = 'button';
		add.title = 'Add ' + person.address + ' to this mailbox\'s contacts';
		add.addEventListener('click', function () {
			add.disabled = true;
			add.textContent = 'Adding…';   // the round trip can take a moment; say so
			joineryApi.post(CFG.contactsImportUrl,
					{ address: contactToken(person), alias_id: String(aliasId) })
				.then(function () { contactAdded(aliasId); })
				.catch(function () { add.disabled = false; add.textContent = 'Could not add'; });
		});
		row.appendChild(add);
		return row;
	}

	// A contact was just saved from the open conversation — by the panel's Add or
	// by an address icon in a message header. Everything that says who is and is
	// not a contact re-reads from the server: the header icons, compose
	// autocomplete, and this panel.
	function contactAdded(aliasId) {
		forgetContactList(aliasId);
		syncContactIcons();
		loadContacts(aliasId);
		contextCache = {};
		loadSenderContext(state.messages);
	}

	// ---- add-to-contacts icons in message headers ----
	//
	// Every address a message header names (From, To, Cc, Bcc) carries a small
	// icon that saves it to the contacts of the mailbox the message belongs to —
	// the same add the panel's + Add makes. An icon starts hidden and shows only
	// once that mailbox's contact list has said the address is not in it; a
	// locked store answers for no one, so its icons stay hidden rather than
	// offering adds that cannot land. The viewer's own mailbox addresses never
	// get one, and neither does mail belonging to no mailbox: there is no store
	// to add it to.
	// One request per mailbox for its contact list, shared by everything that
	// reads it — these icons, compose autocomplete and the contacts panel — so
	// opening a conversation asks once, not once per reader. An answer is reused
	// for CONTACT_LIST_FRESH_MS (contacts also fill in as mail is sent and read,
	// on the server); a change made here forgets it at once.
	var CONTACT_LIST_FRESH_MS = 60000;
	var contactLists = {}; // alias id -> {p: promise of the contacts answer, at: ms}

	function contactList(aliasId) {
		var key = String(aliasId);
		var held = contactLists[key];
		if (held && Date.now() - held.at < CONTACT_LIST_FRESH_MS) return held.p;
		var p = joineryApi.post(CFG.contactsUrl, { alias_id: key }).then(function (data) {
			data = data || {};
			if (data.locked || !data.contacts) dropContactList(key, p);
			return data;
		}, function (err) {
			dropContactList(key, p);
			throw err;
		});
		contactLists[key] = { p: p, at: Date.now() };
		return p;
	}

	// A locked or failed answer is not kept, so the next read (after an
	// unlock, say) asks again — unless a newer request has already replaced it.
	function dropContactList(key, p) {
		if (contactLists[key] && contactLists[key].p === p) delete contactLists[key];
	}

	/** This mailbox's contacts changed here; the next read of them goes to the server. */
	function forgetContactList(aliasId) {
		delete contactLists[String(aliasId)];
	}

	// Promise of {address: true}, or of null when the list is unreadable.
	function contactSet(aliasId) {
		return contactList(aliasId).then(function (data) {
			if (data.locked || !data.contacts) return null;
			var set = {};
			data.contacts.forEach(function (c) { set[String(c.address).toLowerCase()] = true; });
			return set;
		}).catch(function () { return null; });
	}

	// Show or hide every icon in the open conversation against its mailbox's list.
	function syncContactIcons() {
		var pane = $('#mbx-thread');
		if (!pane) return;
		var byAlias = {};
		Array.prototype.forEach.call(pane.querySelectorAll('.mbx-addcontact'), function (b) {
			(byAlias[b.dataset.alias] = byAlias[b.dataset.alias] || []).push(b);
		});
		Object.keys(byAlias).forEach(function (aliasId) {
			contactSet(aliasId).then(function (set) {
				byAlias[aliasId].forEach(function (b) {
					// The one just clicked shows its check until it fades on its own.
					if (b.classList.contains('mbx-addcontact-done')) return;
					b.hidden = !set || !!set[b.dataset.address];
				});
			});
		});
	}

	function isOwnAddress(address) {
		return state.mailboxes.some(function (m) { return (m.address || '').toLowerCase() === address; });
	}

	// The display name an address entry carries ('"Ann Lee" <ann@example.com>'
	// gives 'Ann Lee'), or '' for a bare address.
	function entryName(entry) {
		var m = /<[^>]+>/.exec(entry || '');
		if (!m) return '';
		return entry.slice(0, m.index).trim().replace(/^"|"$/g, '').replace(/\\(.)/g, '$1').trim();
	}

	// Put an address's icon at the end of it. The address's last character and
	// the icon share one unbreakable span, so a wrapping line never leaves the
	// icon alone on the next line, while the address itself can still wrap
	// anywhere on a narrow screen. (A word joiner would not do: Chrome breaks
	// before a button regardless.)
	function appendContactIcon(parent, entry, aliasId) {
		var add = addContactIcon(entry, aliasId);
		if (!add) return;
		var tail = el('span', 'mbx-addcontact-tail');
		var last = parent.lastChild;
		if (last && last.nodeType === 3 && last.textContent.length > 1) {
			tail.textContent = last.textContent.slice(-1);
			last.textContent = last.textContent.slice(0, -1);
		}
		tail.appendChild(add);
		parent.appendChild(tail);
	}

	// The icon for one address entry, or null when that address gets none.
	function addContactIcon(entry, aliasId) {
		var address = extractEmail(entry);
		var key = address.toLowerCase();
		if (!isRealMailbox(aliasId) || key.indexOf('@') < 1 || isOwnAddress(key)) return null;
		var b = el('button', 'mbx-addcontact');
		b.type = 'button';
		b.hidden = true;
		b.dataset.alias = String(aliasId);
		b.dataset.address = key;
		b.title = 'Add ' + address + ' to contacts';
		b.setAttribute('aria-label', b.title);
		b.innerHTML = iconSvg('addContact');
		b.addEventListener('click', function (e) {
			e.stopPropagation();   // the header behind it collapses the message
			b.disabled = true;
			b.classList.remove('mbx-addcontact-failed');
			joineryApi.post(CFG.contactsImportUrl, {
				address: contactToken({ address: address, display_name: entryName(entry) }),
				alias_id: String(aliasId)
			}).then(function () {
				b.classList.add('mbx-addcontact-done');
				b.innerHTML = iconSvg('added');
				b.title = address + ' added to contacts';
				b.setAttribute('aria-label', b.title);
				setTimeout(function () { b.hidden = true; }, 1500);
				contactAdded(aliasId);
			}).catch(function (err) {
				b.disabled = false;
				b.classList.add('mbx-addcontact-failed');
				b.title = (err && err.message) || 'Could not add to contacts';
				b.setAttribute('aria-label', b.title);
			});
		});
		return b;
	}

	// Put an address in the search box and run it — the panel's "all mail" link.
	function searchForAddress(address) {
		var box = $('#mbx-search');
		if (box) box.value = address;
		state.search = address;
		closeThread();
		loadThreads(true);
	}

	function renderSenderContext(data) {
		var panel = peopleSlot();
		if (!panel) return;
		// The counterparty card is the reason the panel is open, so it always shows
		// expanded — the collapsed spine belongs to the list view's contacts mode.
		panel.classList.remove('mbx-context-collapsed');
		panel.hidden = false;
		panel.innerHTML = '';

		var head = el('div', 'mbx-context-head');
		head.appendChild(el('span', 'mbx-context-title', 'Contact'));
		var hide = el('button', 'mbx-iconbtn', '×');
		hide.type = 'button'; hide.title = 'Hide';
		hide.addEventListener('click', function () { panel.hidden = true; });
		head.appendChild(hide);
		panel.appendChild(head);

		if (!data.address) { panel.hidden = false; return; }

		var m = data.is_member ? data.member : null;
		var contact = data.contact || null;
		var card = el('div', 'mbx-context-card');

		// Best name available: what the contact store holds, else the account name,
		// else the display name off the message, else nothing but the address.
		var name = (contact && contact.name) || (m && m.name) || data.display_name || '';
		if (name && name !== data.address) card.appendChild(el('div', 'mbx-context-name', name));
		card.appendChild(el('div', 'mbx-context-email',
			data.address + (m && m.email_verified ? ' ✓' : '')));

		if (contact && contact.locked) {
			// A sealed contact store with no open window: whether they are a contact is
			// unknown, so say that rather than claiming they are not one.
			var lockRow = el('div', 'mbx-context-addrow');
			lockRow.appendChild(el('span', 'mbx-context-note', 'Contacts locked'));
			var unlock = el('button', 'mbx-context-add', 'Unlock');
			unlock.type = 'button';
			unlock.addEventListener('click', async function () {
				if (await unlockVault()) fetchSenderContext(data.message_id);
			});
			lockRow.appendChild(unlock);
			card.appendChild(lockRow);
		} else if (contact) {
			// A row exists at all only because the user added or imported it — nothing
			// files itself here — so its presence is the whole answer.
			card.appendChild(el('div', 'mbx-context-badge', 'In Contacts'));
		} else if (isRealMailbox(data.alias_id)) {
			// Saving needs a mailbox to save INTO, and contacts are per-mailbox. Mail
			// that belongs to no mailbox (unmatched) has no store to add to, so the
			// control is absent rather than offering a save that cannot land.
			card.appendChild(addContactRow(data, data.alias_id));
		}

		if (contact && !contact.locked && contact.added_time) {
			// When they were put here, and by which route. The store knows nothing about
			// how much mail was exchanged — it never watched the traffic.
			var how = (contact.source === 'import') ? 'Imported ' : 'Added ';
			card.appendChild(el('div', 'mbx-context-since', how + fmtDate(contact.added_time)));
		}

		var all = el('a', 'mbx-context-link', 'All mail with this address →');
		all.href = '#';
		all.addEventListener('click', function (e) { e.preventDefault(); searchForAddress(data.address); });
		card.appendChild(all);
		panel.appendChild(card);
		// Only someone already kept is a contact card; an unsaved address is not.
		if (contact && !contact.locked && isRealMailbox(data.alias_id)) {
			markDirectContacts(data.alias_id, [{ address: data.address, node: card }]);
		}

		// Everyone else the message names (its To and Cc, minus this mailbox and
		// the counterparty) who is not yet in this mailbox's contacts, each with
		// the same one-click Add. Someone already kept needs nothing from this
		// panel, so they are not listed; a locked store can answer for no one.
		var others = (data.others || []).filter(function (o) { return !o.contact; });
		if (others.length && isRealMailbox(data.alias_id)) {
			panel.appendChild(contextSection('Also on this message'));
			others.forEach(function (o) {
				var oc = el('div', 'mbx-context-card mbx-context-card-minor');
				var oname = o.display_name || '';
				if (oname && oname !== o.address) oc.appendChild(el('div', 'mbx-context-name', oname));
				var line = el('div', 'mbx-context-email', o.address + ' ');
				line.appendChild(el('span', 'mbx-context-field', o.field === 'cc' ? 'Cc' : 'To'));
				oc.appendChild(line);
				oc.appendChild(addContactRow(o, data.alias_id));
				panel.appendChild(oc);
			});
		}

		// Site account: admins only. For everyone else the server never looked, so the
		// section is absent rather than reporting an absence it can't vouch for.
		if (data.account_visible) {
			panel.appendChild(contextSection('Site account'));
			if (!m) {
				panel.appendChild(el('div', 'mbx-context-note', 'No account on this site'));
			} else {
				if (m.member_since) {
					panel.appendChild(el('div', 'mbx-context-row', 'Joined ' + fmtDate(m.member_since)));
				}
				var link = el('a', 'mbx-context-link', 'Open account →');
				link.href = m.edit_url; link.target = '_blank'; link.rel = 'noopener';
				panel.appendChild(link);
			}
		}

		// What plugins record about this member, each a title, rows and an optional note.
		(data.sections || []).forEach(function (s) {
			panel.appendChild(contextSection(s.title));
			s.rows.forEach(function (r) {
				if (!r.detail) {
					panel.appendChild(el('div', 'mbx-context-row', r.text));
					return;
				}
				var row = el('div', 'mbx-context-row');
				row.appendChild(el('span', null, r.text));
				row.appendChild(el('span', 'mbx-context-muted', r.detail));
				panel.appendChild(row);
			});
			if (s.note) panel.appendChild(el('div', 'mbx-context-note', s.note));
		});
		if (data.conversations && data.conversations.count) {
			panel.appendChild(contextSection('Messaging'));
			panel.appendChild(el('div', 'mbx-context-row',
				data.conversations.count + ' conversation' + (data.conversations.count === 1 ? '' : 's')));
		}
		panel.hidden = false;
		syncContextColumn();
	}

	// ---- contacts (§ Phase 4): autocomplete + management ----

	// Fetch the (small) contact list for ONE mailbox. Called on compose open and again
	// whenever the From identity changes, because contacts are per-mailbox: suggestions
	// must follow the address you are writing from, or a work compose would offer the
	// addresses kept in a personal mailbox. A locked vault returns no contacts →
	// autocomplete is silently absent (typing by hand still works).
	function loadContacts(aliasId) {
		var target = (aliasId != null) ? aliasId : state.draftAlias;
		if (!isRealMailbox(target)) { state.contacts = []; return Promise.resolve(); }
		return contactList(target).then(function (data) {
			// A slow response for a mailbox the user has since switched away from must
			// not overwrite the list they are now typing against.
			if (String(data.alias_id) !== String(target)) { return; }
			state.contacts = (data.locked || !data.contacts) ? [] : data.contacts;
		}).catch(function () { state.contacts = []; });
	}

	// Contacts matching the typed token, minus anyone already named in To, Cc
	// or Bcc — a person is offered once, not again in every field.
	function matchContacts(token, taken) {
		token = (token || '').trim().toLowerCase();
		if (!token) return [];
		taken = taken || {};
		return state.contacts.filter(function (c) {
			if (taken[c.address.toLowerCase()]) return false;
			return c.address.indexOf(token) !== -1
				|| (c.name && c.name.toLowerCase().indexOf(token) !== -1);
		}).slice(0, 8);
	}

	// Every address already in the three recipient fields, keyed lowercase. The
	// field being typed in contributes only what sits before the current token.
	function takenRecipients(input) {
		var taken = {};
		['mbx_to', 'mbx_cc', 'mbx_bcc'].forEach(function (id) {
			var f = document.getElementById(id);
			if (!f) return;
			var v = (f === input) ? f.value.slice(0, tokenBoundary(f.value)) : f.value;
			splitAddrs(v).forEach(function (a) { taken[a.toLowerCase()] = true; });
		});
		return taken;
	}

	// The compose fields accept commas, semicolons, and whitespace between
	// addresses, so the token being typed starts after the last of any of them.
	function tokenBoundary(value) {
		var m = /[,;\s][^,;\s]*$/.exec(value);
		return m ? m.index + 1 : 0;
	}
	function currentToken(value) {
		return value.slice(tokenBoundary(value));
	}
	// A chosen contact goes in as '"Name" <address>' so the recipient's name
	// travels in the header, not just their address. The name is always quoted:
	// an imported one may read 'Last, First', and the comma inside the quotes
	// must not read as a separator (the server's parser honours the quotes).
	function commitToken(input, contact) {
		var v = input.value;
		var prefix = v.slice(0, tokenBoundary(v));
		if (prefix && !/\s$/.test(prefix)) prefix += ' ';
		var name = (contact.name || '').replace(/["<>]/g, '').trim();
		var entry = name ? '"' + name + '" <' + contact.address + '>' : contact.address;
		input.value = prefix + entry + ', ';
		input.focus();
	}

	// A vanilla recipient-autocomplete on a To/Cc/Bcc input, filtering the fetched
	// list client-side (no server prefix-search over ciphertext). The top match is
	// highlighted as soon as the list shows, so Enter/Tab takes it without an
	// arrow key first; typing by hand is always available. Enter in an address
	// field never submits the form: with no suggestion showing it does nothing,
	// because a form-submit here is a Send, and Enter after typing an address is
	// a habit, not a decision to send.
	function attachAutocomplete(input) {
		if (!input || input._acAttached) return;
		input._acAttached = true;
		var wrap = input.parentNode;
		if (wrap) wrap.style.position = 'relative';
		var dd = el('div', 'mbx-ac-dropdown');
		dd.hidden = true;
		if (wrap) wrap.appendChild(dd);
		var items = [];
		var active = -1;

		function hide() { dd.hidden = true; active = -1; }
		function render() {
			items = matchContacts(currentToken(input.value), takenRecipients(input));
			dd.innerHTML = '';
			if (!items.length) { dd.hidden = true; active = -1; return; }
			if (active < 0 || active >= items.length) active = 0;
			items.forEach(function (c, idx) {
				var row = el('div', 'mbx-ac-item' + (idx === active ? ' active' : ''));
				row.appendChild(el('span', 'mbx-ac-name', c.name || c.address));
				if (c.name) row.appendChild(el('span', 'mbx-ac-addr', c.address));
				row.addEventListener('mousedown', function (e) {
					e.preventDefault();
					commitToken(input, c); hide(); markDraftDirty();
				});
				dd.appendChild(row);
			});
			dd.hidden = false;
		}

		input.addEventListener('input', function () { active = 0; render(); });
		input.addEventListener('keydown', function (e) {
			if (dd.hidden) { if (e.key === 'Enter') e.preventDefault(); return; }
			if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(active + 1, items.length - 1); render(); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, 0); render(); }
			else if (e.key === 'Enter') { e.preventDefault(); if (active >= 0 && items[active]) { commitToken(input, items[active]); markDraftDirty(); } hide(); }
			else if (e.key === 'Tab') { if (active >= 0 && items[active]) { e.preventDefault(); commitToken(input, items[active]); markDraftDirty(); } hide(); }
			// Esc dismisses the suggestions and nothing more — the reader's own Esc
			// handler unwinds a layer per press, and this press was spent here.
			else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); hide(); }
		});
		input.addEventListener('blur', function () { setTimeout(hide, 150); });
	}

	// ---- contacts panel (list, with pencils to the Contacts page) ----
	//
	// Contacts live in the right-hand aside, not the left rail: the rail lists where
	// mail LIVES, and a contact store belongs to a mailbox rather than sitting beside
	// one. The aside has two states over the same element:
	//
	//   list view    → the selected mailbox's contacts, COLLAPSED to a spine by
	//                  default (it is reference material, not the task at hand). Each
	//                  carries a pencil that opens it on the Contacts page, and the
	//                  header's pencil opens that page for the mailbox: adding,
	//                  importing, editing and deleting all happen there.
	//   open message → the counterparty card, expanded (renderSenderContext)
	//
	// The collapsed/expanded choice is remembered, because whether contacts are
	// worth a column is a working style rather than a per-message decision.
	var CONTACTS_OPEN_KEY = 'mbx.contactsOpen';
	function contactsPanelOpen() {
		try { return window.localStorage.getItem(CONTACTS_OPEN_KEY) === '1'; } catch (e) { return false; }
	}
	function setContactsPanelOpen(open) {
		try { window.localStorage.setItem(CONTACTS_OPEN_KEY, open ? '1' : '0'); } catch (e) {}
	}

	// Point the aside at whatever the reader is currently showing. Called on every
	// mailbox switch and whenever a thread opens or closes.
	function refreshContactsPanel() {
		var panel = peopleSlot();
		if (!panel) return;
		// A thread is open — the counterparty card owns the panel (loadSenderContext
		// paints it); leave it alone.
		if (state.threadKey) return;
		// No real mailbox selected (All mail, or an unmatched box) means no one contact
		// store to show, so the panel steps aside entirely.
		if (!isRealMailbox(state.aliasId)) {
			hidePeoplePanel();
			return;
		}
		contextAsk++;
		panel.hidden = false;
		renderContactsPanel();
	}

	// ---- Joinery Direct contacts ----
	// A contact whose mail from this mailbox would go by Joinery Direct carries
	// the same short blue fade as a Direct message's row. The answer is the
	// compose hint's (mailbox/direct_status: the From mailbox signs, and the
	// contact's domain publishes a Direct endpoint), asked once per mailbox and
	// address and kept for the page's life; a failed ask marks no one.
	var directContactAnswers = {}; // alias id -> {address: true|false}
	function markDirectContacts(aliasId, items) {
		if (!CFG.directStatusUrl || !items.length) return;
		var key = String(aliasId);
		var known = directContactAnswers[key] || (directContactAnswers[key] = {});
		var apply = function () {
			items.forEach(function (it) {
				it.node.classList.toggle('mbx-contact-direct', known[it.address.toLowerCase()] === true);
			});
		};
		var ask = [];
		items.forEach(function (it) {
			var a = it.address.toLowerCase();
			if (!(a in known) && ask.indexOf(a) < 0) ask.push(a);
		});
		if (!ask.length) { apply(); return; }
		joineryApi.post(CFG.directStatusUrl, { to: ask.join(', '), alias_id: key }).then(function (data) {
			var map = (data && data.addresses) || {};
			ask.forEach(function (a) { known[a] = map[a] === true; });
			apply();
		}).catch(function () {});
	}

	function renderContactsPanel() {
		var panel = peopleSlot();
		if (!panel) return;
		var aliasId = state.aliasId;
		var open = contactsPanelOpen();
		panel.classList.toggle('mbx-context-collapsed', !open);
		panel.innerHTML = '';

		// The spine: always present, and the only thing rendered when collapsed. It is
		// the affordance that says the panel exists at all.
		var head = el('div', 'mbx-context-head');
		// The same disclosure triangle a docked panel uses: both panels in this
		// column open downward, so both say so the same way.
		var toggle = el('button', 'mbx-context-toggle', open ? '\u25be' : '\u25b8');
		toggle.type = 'button';
		toggle.title = open ? 'Hide contacts' : 'Show contacts';
		toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		toggle.addEventListener('click', function () {
			setContactsPanelOpen(!contactsPanelOpen());
			renderContactsPanel();
		});
		head.appendChild(toggle);
		head.appendChild(el('span', 'mbx-context-title', 'Contacts'));
		if (open) head.appendChild(contactsPencil(contactsPageHref(aliasId), 'Manage contacts'));
		panel.appendChild(head);
		syncContextColumn();
		if (!open) return;

		var body = el('div', 'mbx-context-body');
		body.appendChild(el('div', 'mbx-loading', 'Loading contacts…'));
		panel.appendChild(body);

		contactList(aliasId).then(function (data) {
			// The mailbox may have changed while this was in flight.
			if (String(state.aliasId) !== String(aliasId)) { return; }
			body.innerHTML = '';

			if (data.locked) {
				// Sealed to the vault, and the window is shut: a quiet note in the
				// column's own voice, not an alarm — nothing is wrong.
				var lb = el('div', 'mbx-contacts-locked');
				lb.appendChild(el('p', 'mbx-contacts-locked-text', 'Your contacts are locked with your vault.'));
				var ub = el('button', 'mbx-contacts-locked-btn', 'Unlock'); ub.type = 'button';
				ub.addEventListener('click', async function () { if (await unlockVault()) renderContactsPanel(); });
				lb.appendChild(ub);
				body.appendChild(lb);
				return;
			}
			state.contacts = data.contacts || [];

			var list = el('div', 'mbx-contacts-list');
			if (!state.contacts.length) {
				list.appendChild(el('div', 'mbx-contacts-empty', 'No contacts in this mailbox yet.'));
			}
			var directItems = [];
			state.contacts.forEach(function (c) {
				var rowEl = el('div', 'mbx-contact-row');
				if (c.address) directItems.push({ address: c.address, node: rowEl });
				var info = el('div', 'mbx-contact-info');
				info.appendChild(el('span', 'mbx-contact-name', c.name || c.address));
				if (c.name) info.appendChild(el('span', 'mbx-contact-addr', c.address));
				rowEl.appendChild(info);
				rowEl.appendChild(contactsPencil(contactsPageHref(aliasId, c.id), 'Edit ' + (c.name || c.address)));
				list.appendChild(rowEl);
			});
			body.appendChild(list);
			markDirectContacts(aliasId, directItems);
		}).catch(function () {
			if (String(state.aliasId) !== String(aliasId)) { return; }
			body.innerHTML = '<div class="mbx-loading">Contacts could not be loaded.</div>';
		});
	}

	// The Contacts page for a mailbox, opened on one contact when given.
	function contactsPageHref(aliasId, contactId) {
		return (CFG.contactsPageUrl || '/profile/mailbox/contacts') + '?mailbox=' + encodeURIComponent(aliasId)
			+ (contactId ? '&edit=' + encodeURIComponent(contactId) : '');
	}

	function contactsPencil(href, label) {
		var a = el('a', 'mbx-contact-edit');
		a.href = href;
		a.title = label;
		a.setAttribute('aria-label', label);
		a.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
			+ ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
			+ '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>';
		return a;
	}

	// ---- compose (reply / reply all / forward) ----

	// Pull the email out of a "Name <email>" display string (or a bare address).
	function extractEmail(s) {
		if (!s) return '';
		var m = /<([^>]+)>/.exec(s);
		return (m ? m[1] : s).trim();
	}

	// Split a stored address list into its entries. A comma or semicolon
	// separates entries only OUTSIDE double quotes and angle brackets: the
	// server stores display names quoted ("Ford, Tom" <tford@example.com>), so
	// the comma inside a name is text, not a separator.
	function splitEntries(s) {
		if (!s) return [];
		var out = [], buf = '', inQuote = false, inAngle = false;
		for (var i = 0; i < s.length; i++) {
			var c = s[i];
			if (inQuote) {
				if (c === '\\' && i + 1 < s.length) { buf += c + s[++i]; continue; }
				if (c === '"') inQuote = false;
				buf += c;
				continue;
			}
			if (c === '"') { inQuote = true; buf += c; continue; }
			if (c === '<') inAngle = true;
			if (c === '>') inAngle = false;
			if ((c === ',' || c === ';') && !inAngle) { out.push(buf); buf = ''; continue; }
			buf += c;
		}
		out.push(buf);
		return out.map(function (e) { return e.trim(); }).filter(Boolean);
	}

	// Split a stored recipient string into individual addresses.
	function splitAddrs(s) {
		return splitEntries(s).map(extractEmail).filter(Boolean);
	}

	// One "to" / "Cc" / "Bcc" meta line: each entry in its own span so a name
	// that contains a comma still reads as one person. The add-to-contacts icon
	// sits inside the span, so it wraps with the address it belongs to.
	function addressLine(label, list, aliasId) {
		var line = el('div', 'mbx-message-meta mbx-address-line', label + ' ');
		splitEntries(list).forEach(function (entry, i) {
			if (i > 0) line.appendChild(document.createTextNode(', '));
			var span = el('span', 'mbx-address', senderFull(entry));
			span.title = extractEmail(entry);
			appendContactIcon(span, entry, aliasId);
			line.appendChild(span);
		});
		return line;
	}

	// The current mailbox's own address (to drop from Reply-All), by alias id.
	function addressForAlias(aliasId) {
		if (aliasId == null) return '';
		var hit = state.mailboxes.filter(function (m) { return String(m.alias_id) === String(aliasId); })[0];
		return hit ? (hit.address || '') : '';
	}

	// Prefer the latest inbound message as the reply target; fall back to the last.
	function lastInboundOrLast(messages) {
		if (!messages || !messages.length) return null;
		for (var i = messages.length - 1; i >= 0; i--) {
			if (messages[i].direction !== 'outbound') return messages[i];
		}
		return messages[messages.length - 1];
	}

	function ensurePrefix(subject, prefix, altRe) {
		subject = subject || '';
		return altRe.test(subject) ? subject : (prefix + ' ' + subject);
	}

	// Reset Bcc to hidden-behind-toggle with an empty field, on every compose open.
	function resetBcc() {
		var row = document.getElementById('mbx-bcc-row');
		if (row) row.hidden = true;
		var toggle = document.getElementById('mbx-bcc-toggle');
		if (toggle) toggle.hidden = false;
		var f = document.getElementById('mbx_bcc');
		if (f) f.value = '';
	}

	// Cc hides behind its own toggle exactly like Bcc. Setting a value decides
	// the presentation: a populated field (reply-all, a saved draft) is shown, an
	// empty one goes back behind its toggle. Every compose is filled through here,
	// so the line under To is worked out again for the new one's people.
	function setCc(value) {
		queueDirectHint();
		var row = document.getElementById('mbx-cc-row');
		var toggle = document.getElementById('mbx-cc-toggle');
		var f = document.getElementById('mbx_cc');
		if (f) f.value = value || '';
		var show = !!value;
		if (row) row.hidden = !show;
		if (toggle) toggle.hidden = show;
	}

	function openCompose(mode, t, source) {
		saveOnLeaving();   // a compose already open gives its place
		var titles = { reply: 'Reply', reply_all: 'Reply All', forward: 'Forward' };
		$('#mbx-compose-title').textContent = titles[mode] || 'Reply';
		hideComposeError();

		// Reply / reply-all / forward keep their implicit sending identity (the
		// source message's mailbox) and never show the From selector.
		var fromRow = document.getElementById('mbx-from-row');
		if (fromRow) fromRow.hidden = true;

		document.getElementById('mbx_mode').value = mode;
		document.getElementById('mbx_source_id').value = source.id;

		var own = (addressForAlias(source.alias_id) || '').toLowerCase();
		var sender = extractEmail(source.sender);

		// Which message this answers, named under the title: with a reply arrow
		// on every message, the bottom-of-thread compose could be about any of them.
		setComposeContext((mode === 'forward' ? 'Forwarding ' : 'Replying to ')
			+ senderName(source.sender) + ', ' + fmtTime(source.received_time));

		var to = '', cc = '';
		if (mode === 'forward') {
			to = '';
		} else if (source.direction === 'outbound') {
			// Answering your own Sent message goes on to the people it went to
			// (Gmail does the same), never back to this mailbox. Reply takes its
			// To; Reply All also keeps its Cc.
			var seenOut = {};
			var keep = function (a) {
				var la = a.toLowerCase();
				if (la === own || seenOut[la]) return false;
				seenOut[la] = true;
				return true;
			};
			to = splitAddrs(source.to || source.recipient).filter(keep).join(', ');
			if (mode === 'reply_all') cc = splitAddrs(source.cc).filter(keep).join(', ');
		} else {
			// Where the sender asked replies to go (Reply-To: a mailing list, a
			// support desk behind a no-reply sender, the person who filled in a
			// form), else the sender, as every mail program does. Only real
			// addresses count, and never this mailbox itself.
			var replyTo = splitAddrs(source.reply_to || '').filter(function (a) {
				var e = extractEmail(a).toLowerCase();
				return e.indexOf('@') > 0 && e !== own;
			});
			to = replyTo.length ? replyTo.join(', ') : sender;
			if (mode === 'reply_all') {
				// Everyone the message went to (To + Cc), minus this mailbox, the
				// sender and whoever is already in To. A row with neither list
				// stored has only its routing address to offer.
				var seen = {};
				splitAddrs(to).forEach(function (a) { seen[extractEmail(a).toLowerCase()] = true; });
				var everyone = (source.to || source.cc)
					? splitAddrs(source.to).concat(splitAddrs(source.cc))
					: splitAddrs(source.recipient);
				cc = everyone.filter(function (a) {
					var la = a.toLowerCase();
					var e = extractEmail(a).toLowerCase();
					if (la === own || e === own || e === sender.toLowerCase() || seen[e]) return false;
					seen[e] = true;
					return true;
				}).join(', ');
			}
		}
		document.getElementById('mbx_to').value = to;
		setCc(cc);

		var subj = t.subject || source.subject || '';
		subj = (mode === 'forward')
			? ensurePrefix(subj, 'Fwd:', /^\s*(fwd?|fw)\s*:/i)
			: ensurePrefix(subj, 'Re:', /^\s*re\s*:/i);
		document.getElementById('mbx_subject').value = subj;

		clearComposer();
		resetBcc();
		clearPendingFiles();
		resetDraftState();
		state.draftAlias = source.alias_id;   // implicit From identity for autosave
		insertSignature(source.alias_id);     // signature at the bottom, caret above (§ Phase 3)
		placeQuote(mode, source);             // the message answered, folded under the text
		loadContacts();                       // recipient autocomplete (§ Phase 4)
		showSendPreflight(source.alias_id);   // can this mailbox send at all?

		var chips = document.querySelector('.mbx-reply-actions');
		if (chips) chips.hidden = true;
		var compose = $('#mbx-compose');
		$('#mbx-thread').appendChild(compose);   // under the conversation it answers
		compose.hidden = false;
		compose.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
		document.getElementById('mbx_to').focus();
	}

	// Fill the From select from the already-loaded mailbox list (no new fetch),
	// preselecting the given alias when it's one of the options, else the first.
	function populateFromSelect(preselectAliasId) {
		var sel = document.getElementById('mbx_alias_id');
		if (!sel) return;
		sel.innerHTML = '';
		state.mailboxes.forEach(function (m) {
			var opt = document.createElement('option');
			opt.value = String(m.alias_id);
			opt.textContent = m.address;
			sel.appendChild(opt);
		});
		var want = preselectAliasId != null ? String(preselectAliasId) : null;
		var hasWant = want !== null && state.mailboxes.some(function (m) { return String(m.alias_id) === want; });
		if (hasWant) {
			sel.value = want;
		} else if (state.mailboxes.length) {
			sel.value = String(state.mailboxes[0].alias_id);
		}
	}

	// New message: no source thread/message, so identity comes from the From
	// selector — always shown in this mode (even with a single grant, as a plain
	// statement of the sending address, per the new-message compose spec). `to` is
	// the address a link named, if one did.
	function openComposeNew(to) {
		saveOnLeaving();   // a compose already open gives its place
		$('#mbx-compose-title').textContent = 'New message';
		setComposeContext('');
		hideComposeError();

		document.getElementById('mbx_mode').value = 'new';
		document.getElementById('mbx_source_id').value = '';

		populateFromSelect(state.aliasId);
		var fromRow = document.getElementById('mbx-from-row');
		if (fromRow) fromRow.hidden = false;

		document.getElementById('mbx_to').value = to || '';
		setCc('');
		document.getElementById('mbx_subject').value = '';
		clearComposer();
		resetBcc();
		clearPendingFiles();
		resetDraftState();
		var aliasSel = document.getElementById('mbx_alias_id');
		state.draftAlias = aliasSel ? aliasSel.value : state.aliasId;
		insertSignature(state.draftAlias);    // signature for the chosen From (§ Phase 3)
		loadContacts();                       // recipient autocomplete (§ Phase 4)
		showSendPreflight(state.draftAlias);  // can this mailbox send at all?

		var chips = document.querySelector('.mbx-reply-actions');
		if (chips) chips.hidden = true;
		var compose = $('#mbx-compose');
		compose.hidden = false;
		compose.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
		document.getElementById('mbx_to').focus();
	}

	// ---- drafts (autosave / reopen / discard) ----
	var draftTimer = null;
	// Incremented every time the compose panel is reset/reopened (resetDraftState);
	// an in-flight autosave captures it and ignores its own resolution if it changed,
	// so a stale save can never write its draft id into the next message (Fix 4).
	var composeGen = 0;

	// The From alias the compose is bound to: the From selector when it's shown
	// (new/draft), else the implicit source-message alias (reply/forward).
	function composeAliasId() {
		var fromRow = document.getElementById('mbx-from-row');
		var sel = document.getElementById('mbx_alias_id');
		if (fromRow && !fromRow.hidden && sel) return sel.value;
		return state.draftAlias != null ? String(state.draftAlias) : '';
	}

	// The files of this compose that no save has stored yet: the attached ones, and
	// each pasted image the body shows. A stored one is never sent again: the server
	// holds its bytes and embeds it from there on send.
	function unsavedParts() {
		return pendingFiles.map(function (f) { return { file: f, image: null }; })
			.concat(shownImages().filter(function (im) { return !im.saved; })
				.map(function (im) { return { file: im.file, image: im }; }));
	}

	function appendParts(body, parts) {
		var manifest = {};
		parts.forEach(function (p) {
			body.append('attachments[]', p.file, p.file.name);
			if (p.image) manifest[p.image.localId] = p.file.name;
		});
		if (Object.keys(manifest).length) body.append('inline_manifest', JSON.stringify(manifest));
	}

	// The shared compose payload (used by both autosave → draft_save and submit → send).
	// includeFiles=false omits attachment bytes + the inline manifest: the words alone.
	function buildComposeBody(includeFiles) {
		var body = new FormData();
		body.append('mode', document.getElementById('mbx_mode').value);
		body.append('source_id', document.getElementById('mbx_source_id').value);
		body.append('alias_id', composeAliasId());
		body.append('to', document.getElementById('mbx_to').value);
		body.append('cc', document.getElementById('mbx_cc').value);
		var bccEl = document.getElementById('mbx_bcc');
		body.append('bcc', bccEl ? bccEl.value : '');
		body.append('subject', document.getElementById('mbx_subject').value);
		var quote = quoteMode();
		body.append('body_html', composerHtml(quote === 'original'));
		body.append('body', composerText(quote === 'original'));
		body.append('quote', quote);
		body.append('quote_tz', quoteTimeZone());
		if (includeFiles) appendParts(body, unsavedParts());
		return body;
	}

	// True when the compose has anything worth saving (never create an empty draft).
	function hasComposeContent() {
		var v = function (id) { var e = document.getElementById(id); return e ? e.value.trim() : ''; };
		var hasImg = !!richEl() && !!richEl().querySelector('img');
		return !!(v('mbx_to') || v('mbx_cc') || v('mbx_bcc') || v('mbx_subject')
			|| composerText(true) || hasImg || pendingFiles.length);
	}

	// Counts the writer's changes, so a save knows whether any came while it ran.
	var draftEdits = 0;

	function markDraftDirty() {
		if (composeHidden()) return;
		draftEdits++;
		saveSoon();
	}

	function saveSoon() {
		state.draftDirty = true;
		clearTimeout(draftTimer);
		draftTimer = setTimeout(function () { autosaveDraft(false); }, 3000);
	}

	// Saves still running, each with the draft state it writes, the compose it
	// came from and the changes that compose had seen when it began (draftEdits).
	// A save outlives its compose, so reopening that draft waits for it: two
	// composes saving one draft would each undo the other. `send` = the send this
	// save waits for, or null (saveOnLeaving).
	var saveChains = [];

	function trackSave(d, chain, edits, send) {
		var entry = { d: d, gen: composeGen, edits: edits, followed: false, send: send || null, done: chain.catch(function () {}) };
		saveChains.push(entry);
		entry.done.then(function () { saveChains.splice(saveChains.indexOf(entry), 1); });
		return entry;
	}

	// The save of the open compose that is still running, or null.
	function runningSave() {
		if (!state.draftSaving) return null;
		return saveChains.filter(function (c) { return c.gen === composeGen; }).pop() || null;
	}

	// The compose is about to be closed or to give its place to another one: what
	// it holds goes to its own draft. Call it while the fields still hold it. One
	// that is hidden but not closed (parkCompose) still has its words to save.
	// One whose Send was pressed is the send's: it goes on without the compose,
	// with the message as it stands here. Only if it fails is that saved, as a
	// draft, and the writer is told, whatever is on screen by then.
	function saveOnLeaving(cb) {
		var send = composeSend;
		if (!send) {
			if (state.draftDirty && hasComposeContent()) autosaveDraft(false, cb, true);
			return;
		}
		send.message = takeMessage();
		autosaveDraft(false, function (saved) {
			if (cb) cb();
			if (send.error) alert((send.draftGone ? '' : 'Not sent: ') + send.error + (saved ? ' The message is in Drafts.' : ''));
		}, true);
	}

	// A save of the open compose has ended; `whole` = it kept everything the
	// compose held when it began. What was written while it ran is saved next:
	// its own timer may have found this one running.
	function saveEnded(edits, whole) {
		state.draftSaving = false;
		state.draftDirty = !whole;
		if (edits !== draftEdits) saveSoon();
		if (whole && draftErrorShown) hideComposeError();
	}

	// A save that kept less than the compose holds says so: nothing else would
	// tell the writer. `open` = the compose it came from is still the one on screen.
	function draftNotSaved(message, err, open) {
		if (open && !composeHidden()) {
			showComposeError(message, err);
			draftErrorShown = true;
		} else {
			alert(message + ' Open it from Drafts to check what was kept.');
		}
	}

	// Persist the current compose as a draft: the words first, then each new file
	// in a save of its own, so a file the server refuses costs neither the words
	// nor the other files. sync=true is the save made as the page goes: the words
	// alone, by a keepalive fetch (its body is capped at about 64 KB). cb runs when
	// it is done, with whether the words were saved.
	// Only one save of a compose runs at a time, and none beside its send, but for
	// that one: what runs then may be cut off with the page.
	// leaving=true is the last one it gets (saveOnLeaving): it follows a save still
	// running, for what was written since that began, on the same draft and without
	// the files that one stored; and it follows a send, saving nothing if that went.
	// It works from its own snapshot and draft id whatever happens to the compose
	// meanwhile (closed, another draft opened), and touches the screen only while
	// that compose is still the one open.
	function autosaveDraft(sync, cb, leaving) {
		var running = runningSave();
		var send = composeSend;
		if (!hasComposeContent() || ((running || send) && !sync && !leaving)) { if (cb) cb(); return; }
		// The save that runs already holds everything written so far.
		if (running && !(send && leaving) && running.edits === draftEdits) { if (cb) running.done.then(cb); return; }
		// An end-to-end mailbox's draft is sealed here first; on the way out of the
		// page that is a best effort, as the sealing is asynchronous.
		if (composeIsFortress()) {
			if (running && !leaving) { if (cb) cb(); return; }
			autosaveFortress(cb, running, leaving ? send : null);
			return;
		}
		// The page is going and cannot wait for the save that runs, which may be cut
		// off: the words go beside it, to its draft if that has an id by now.
		var beside = !!(running && !leaving);
		var gen = composeGen;
		var mine = function () { return gen === composeGen && !beside; };
		var edits = draftEdits;
		var d = running && leaving ? running.d : { id: running ? running.d.id : state.draftId, stored: [], dropped: false };
		var words = Array.from(buildComposeBody(false).entries());
		var parts = sync ? [] : unsavedParts();
		var refused = null;
		state.draftSaving = true;
		var save = function (some) {
			var body = new FormData();
			words.forEach(function (w) { body.append(w[0], w[1]); });
			appendParts(body, some);
			if (d.id) body.append('draft_id', String(d.id));
			// Its words were saved before it, and newer ones may be by the time it is up.
			if (some.length) body.append('words_saved', '1');
			return window.joineryApi.postForm(CFG.draftSaveUrl, body, { keepalive: !!sync }).then(function (data) {
				if (!data || !data.draft_id) throw new Error((data && data.message) || 'the server did not confirm it');
				d.id = data.draft_id;
				some.forEach(function (p) { d.stored.push(p.file); if (p.image) p.image.saved = true; });
				if (!mine()) return;
				state.draftId = d.id;
				// Only what this save stored leaves the queue; the server's list
				// replaces the saved chips.
				some.forEach(function (p) {
					var i = pendingFiles.indexOf(p.file);
					if (i !== -1) pendingFiles.splice(i, 1);
				});
				state.draftAttachments = data.attachments || [];
				renderAttachStrip();
			});
		};
		var follows = leaving && waitsFor(d, running, send);
		var first = follows ? follows.then(function () { return d.dropped ? null : save([]); }) : save([]);
		var chain = parts.reduce(function (before, p) {
			return before.then(function () {
				// Stored by the save before this one; or discarded, or taken off the
				// message, while the others were saved.
				if (d.stored.indexOf(p.file) !== -1 || d.dropped || (mine() && !p.image && pendingFiles.indexOf(p.file) === -1)) return;
				return save([p]).catch(function (err) { refused = refused || { part: p, err: err }; });
			});
		}, first);
		if (running && leaving) running.followed = true;
		var entry = beside ? null : trackSave(d, chain, edits, leaving ? send : null);
		onSaveEnd(chain, { d: d, edits: edits, entry: entry, mine: mine, sync: sync, refused: function () { return refused; } }, cb);
	}

	// What the last save of a compose waits for: its send, which itself waits for
	// the save that runs, or that save alone. Null when nothing runs. A message
	// that went leaves nothing to save.
	function waitsFor(d, running, send) {
		if (send) return send.done.then(function () {
			if (send.sent) d.dropped = true;
			// Its draft was sent or deleted elsewhere: these words get one of their own.
			if (send.draftGone) Object.assign(d, { id: null, stored: [], parts: [], dek: null });
		});
		return running ? running.done : null;
	}

	// The end of a save, plain or sealed. `s`: its draft state `d`, the changes it
	// had seen (`edits`), its entry in saveChains, mine() = its compose is still the
	// one open, refused() = the first part the server refused, {part, err}, or null.
	function onSaveEnd(chain, s, cb) {
		// Quiet when discarded, and when a later save takes over what this one leaves.
		var quiet = function () { return s.d.dropped || (s.entry && s.entry.followed); };
		chain.then(function () {
			var refused = s.refused();
			if (s.mine()) saveEnded(s.edits, !refused);
			if (refused && !quiet()) {
				draftNotSaved((refused.part.image ? 'A pasted image' : refused.part.file.name) + ' is not saved with this draft: '
					+ ((refused.err && refused.err.message) || 'unknown error'), refused.err, s.mine());
			}
			if (cb) cb(true);
		}, function (err) {
			if (s.mine()) {
				saveEnded(s.edits, false);
				// The row may exist though a sealed save failed: keep its id so the
				// next save fills it instead of starting another.
				if (s.d.id) state.draftId = s.d.id;
			}
			// On the way out of the page there is nobody left to tell.
			if (!s.sync && !quiet()) {
				draftNotSaved('This draft could not be saved: ' + ((err && err.message) || 'unknown error'), err, s.mine());
			}
			if (cb) cb(false);
		});
	}

	function resetDraftState() {
		clearTimeout(draftTimer);
		// Bump the compose generation so a still-in-flight autosave's resolve handler
		// knows its draft id belongs to a compose that is no longer open (Fix 4).
		composeGen++;
		state.draftId = null;
		state.draftAlias = null;
		state.draftDirty = false;
		state.draftAttachments = [];
		state.draftThreadKey = '';
		state.composeSourceMsg = null;
		// Dropped, not wiped: a save still in flight holds it until it finishes.
		state.fortressDraft = null;
		// A save still in flight belongs to the compose just reset; it no longer
		// holds this one's saves back. Nor does a send.
		state.draftSaving = false;
		composeSend = null;
		draftGone = '';
		showSendButton();
	}

	// ---- end-to-end (Fortress) compose (specs/client_custody_mail.md § R6) ----
	// The server never sees a Fortress draft: MailboxFortress seals it here and
	// posts ciphertext. Sending is plaintext to the server (it signs and hands
	// the message on), so a send carries what this browser holds: the draft's
	// saved parts opened, and for an end-to-end source its quote and, on a
	// forward, its parts.

	function mailboxFor(aliasId) {
		for (var i = 0; i < state.mailboxes.length; i++) {
			if (String(state.mailboxes[i].alias_id) === String(aliasId)) return state.mailboxes[i];
		}
		return null;
	}

	function composeIsFortress() {
		var m = mailboxFor(composeAliasId());
		return !!(m && m.security_level === 'fortress');
	}

	// The saved parts this compose still wants: every chip, and each inline
	// image still in the body.
	function fortressKeep() {
		var html = composerHtml();
		var keep = (state.draftAttachments || []).map(function (a) { return a.mime_part; }).filter(Boolean);
		inlineImages.forEach(function (im) {
			if (im.saved && im.part && html.indexOf('cid:' + im.localId) !== -1) keep.push(im.part);
		});
		return keep;
	}

	function fortressCompose() {
		var aliasId = composeAliasId();
		return {
			alias_id: aliasId,
			mode: document.getElementById('mbx_mode').value,
			source_id: document.getElementById('mbx_source_id').value,
			sender: addressForAlias(aliasId) || '',
			to: document.getElementById('mbx_to').value,
			cc: document.getElementById('mbx_cc').value,
			bcc: (document.getElementById('mbx_bcc') || {}).value || '',
			subject: document.getElementById('mbx_subject').value,
			body_html: composerHtml(quoteMode() === 'original'),
			body_plain: composerText(quoteMode() === 'original'),
			quote: quoteMode()
		};
	}

	// One sealed save for the text, then one per new part, so a part that
	// cannot be saved (a limit, a request too large) never costs the words.
	// The chain finishes whatever happens to the compose meanwhile (closing it,
	// opening another draft): it works from its own snapshot and its own draft
	// state `d`, and touches the screen only while its compose is still the one
	// open. A failure is shown: nothing else would tell the writer. `running` and
	// `send` are what this one follows (autosaveDraft's leaving), or null.
	function autosaveFortress(cb, running, send) {
		if (!fortressReady()) { if (cb) cb(); return; }
		var gen = composeGen;
		var mine = function () { return gen === composeGen; };
		if (!state.fortressDraft) state.fortressDraft = MailboxFortress.newDraftState();
		var d = state.fortressDraft;
		var edits = draftEdits;
		var base = fortressCompose();
		var files = pendingFiles.slice();
		var inline = inlineImages.filter(function (im) {
			return !im.saved && base.body_html.indexOf('cid:' + im.localId) !== -1;
		});
		var refused = null;
		var steps = [{ files: [], inline: [] }];
		files.forEach(function (f) { steps.push({ files: [f], inline: [] }); });
		inline.forEach(function (im) { steps.push({ files: [], inline: [im] }); });
		// The first save keeps what this compose still wants; each later one
		// keeps everything the draft holds by then, its own additions included.
		var firstKeep = fortressKeep();
		var partNames = function () { return d.parts.map(function (p) { return p.mime_part; }); };
		var known = partNames();
		if (!running) d.stored = [];
		state.draftSaving = true;
		var run = function (i) {
			if (i >= steps.length || d.dropped) return Promise.resolve();
			// Stored by the save before this one.
			var step = steps[i].files.concat(steps[i].inline.map(function (im) { return im.file; }));
			if (step.some(function (f) { return d.stored.indexOf(f) !== -1; })) return run(i + 1);
			var c = Object.assign({}, base, {
				files: steps[i].files,
				inline: steps[i].inline.map(function (im) { return { localId: im.localId, file: im.file }; }),
				// What the save before this one added came after firstKeep was read.
				keep: i > 0 ? partNames() : firstKeep.concat(partNames().filter(function (p) { return known.indexOf(p) === -1; }))
			});
			return MailboxFortress.saveDraft(d, c).then(function () {
				step.forEach(function (f) { d.stored.push(f); });
				steps[i].inline.forEach(function (im) {
					var part = d.parts.filter(function (p) { return p.inline && p.content_id === im.localId; })[0];
					if (part) { im.saved = true; im.part = part.mime_part; }
				});
				if (mine()) {
					state.draftId = d.id;
					steps[i].files.forEach(function (f) {
						var at = pendingFiles.indexOf(f);
						if (at !== -1) pendingFiles.splice(at, 1);
					});
					state.draftAttachments = fortressChips(d);
					renderAttachStrip();
				}
			}, function (err) {
				// Without the words there is no draft to add a file to.
				if (i === 0) throw err;
				var image = steps[i].inline[0] || null;
				refused = refused || { part: { file: step[0], image: image }, err: err };
			}).then(function () { return run(i + 1); });
		};
		var follows = waitsFor(d, running, send);
		var chain = follows ? follows.then(function () { return run(0); }) : run(0);
		if (running) running.followed = true;
		var entry = trackSave(d, chain, edits, send);
		onSaveEnd(chain, { d: d, edits: edits, entry: entry, mine: mine, refused: function () { return refused; } }, cb);
	}

	function fortressChips(d) {
		return d.parts.filter(function (p) { return !p.inline; }).map(function (p) {
			return { id: p.id, filename: p.filename, content_type: p.content_type, size_bytes: p.size, mime_part: p.mime_part };
		});
	}

	// The message a reply or forward answers, as this browser opened it: from
	// the open conversation, or, for a draft reopened from Drafts, its
	// conversation fetched and opened again.
	async function composeSource(sourceId) {
		if (!sourceId) return null;
		var match = function (list) {
			return (list || []).filter(function (m) { return String(m.id) === String(sourceId); })[0] || null;
		};
		var kept = state.composeSourceMsg;
		if (kept && String(kept.id) === String(sourceId)) return kept;
		var m = match(state.messages);
		if (m) return m;
		var tk = state.draftThreadKey || (state.fortressDraft && state.fortressDraft.threadKey);
		if (!tk) return null;
		var data = await apiGet(CFG.threadUrl + '?thread_key=' + encodeURIComponent(tk)
			+ '&alias_id=' + encodeURIComponent(composeAliasId())).then(fortressThread);
		return match(data.messages);
	}

	/**
	 * What a send adds for end-to-end mail: the quote of an end-to-end source
	 * (source_open), a forward's parts, and for a Fortress mailbox every part of
	 * the message opened — the server holds none of them readable. `m` = the
	 * message (takeMessage). Appends to `body`.
	 */
	async function addFortressSendParts(body, m) {
		var manifest = {};
		var src = null;
		try {
			src = await m.source;
		} catch (e) {
			// Only end-to-end mail needs the source here; a standard compose sends
			// without it, and the server quotes what it reads itself.
			if (m.fortress) throw e;
		}
		if (src && src.sealed) {
			if (!fortressReady()) throw new Error('This page cannot open end-to-end encrypted mail.');
			var open = MailboxFortress.sourceOpen(src);
			if (!open) throw new Error('Unlock your vault, open the message again, then send.');
			body.append('source_open', JSON.stringify(open));
			if (body.get('mode') === 'forward') {
				var fwd = await MailboxFortress.sourceFiles(src);
				fwd.files.forEach(function (f) { body.append('attachments[]', f, f.name); });
				// An edited forward's body shows none of the original's images, so its
				// inline parts go as ordinary attachments (no Content-ID nothing names).
				if (body.get('quote') !== 'in_body') {
					Object.keys(fwd.inline).forEach(function (k) { manifest[k] = fwd.inline[k]; });
				}
			}
		}
		if (!m.fortress) return manifest;
		// Not on the draft when the message was taken: as a Private send posts them.
		m.parts.forEach(function (p) { if (!p.image) body.append('attachments[]', p.file, p.file.name); });
		// Saved on the draft: opened here and posted with the rest.
		if (m.draft.dek) {
			var saved;
			try {
				saved = await MailboxFortress.draftFiles(m.draft, m.chips);
			} catch (e) {
				throw (await goneDraft(m.draft.id)) || e;
			}
			saved.forEach(function (f) { body.append('attachments[]', f, f.name); });
		}
		// Every inline image still in the body, saved or not.
		m.images.forEach(function (im) {
			if (!im.file) return;
			manifest[im.localId] = im.file.name;
			body.append('attachments[]', im.file, im.file.name);
		});
		return manifest;
	}

	// A draft sent or deleted elsewhere took its files with it, so opening them
	// fails before the server can refuse the send. The server's word that the
	// draft is gone, as an error; null while it is there, or nobody can say.
	async function goneDraft(id) {
		try {
			await joineryApi.post(CFG.draftGetUrl, { draft_id: id });
		} catch (e) {
			if (saysDraftGone(e)) return e;
		}
		return null;
	}

	function saysDraftGone(err) {
		var reason = err && err.data && err.data.reason;
		return reason === 'draft_sent' || reason === 'draft_gone';
	}

	function aliasIsFortress(aliasId) {
		var m = mailboxFor(aliasId);
		return !!(m && m.security_level === 'fortress');
	}

	// The compose goes on without the draft it was saved to: its next save makes a
	// new one, and a send names none. The saved chips live on the old draft, so
	// they are not part of this one; an image still held here is stored again.
	function leaveDraft() {
		composeGen++;
		state.draftSaving = false;
		state.draftId = null;
		state.fortressDraft = null;
		state.draftAttachments = [];
		inlineImages.forEach(function (im) { im.saved = false; im.part = null; });
		renderAttachStrip();
	}

	// A From change across custody: the saved draft's parts are under a key the
	// other side does not use, so the compose continues as a new draft and the
	// old one stays in Drafts as it was. A save still in flight belongs to the
	// old draft (the generation bump makes it touch nothing here), so this runs
	// whether or not a draft id has come back yet.
	function startFreshDraftIfCustodyChanged(fromAliasId, toAliasId) {
		if (aliasIsFortress(fromAliasId) === aliasIsFortress(toAliasId)) return;
		leaveDraft();
	}

	// Open a saved draft from the Drafts list into the composer.
	function openDraft(draftId) {
		// A clean compose first: the one on screen must not lend this draft its
		// id, its key, its images or a save still in flight. It is closed, its own
		// unsaved words saved to its own draft, so nothing is written in it while
		// this one loads.
		closeCompose();
		clearComposer();
		clearPendingFiles();
		// The load is for this click: whatever is opened or closed after it (each
		// starts a compose anew, or is a conversation) has the screen, and keeps it.
		var gen = composeGen, thread = state.threadKey;
		var wanted = function () { return gen === composeGen && thread === state.threadKey; };
		var saving = saveChains.filter(function (c) { return String(c.d.id) === String(draftId); })
			.map(function (c) { return c.done; });
		Promise.all(saving).then(function () {
			return wanted() ? joineryApi.post(CFG.draftGetUrl, { draft_id: String(draftId) }) : null;
		}).then(async function (data) {
			if (!wanted()) return;
			data = data || {};
			if (data.locked) {
				if (await unlockVault() && wanted()) { openDraft(draftId); }
				return;
			}
			if (!data.draft_id) { alert('This draft could not be opened.'); return; }
			if (data.fortress) { openFortressDraft(data, wanted); return; }
			showDraftComposer(data);
		}).catch(function () { if (wanted()) alert('This draft could not be opened.'); });
	}

	// An end-to-end draft opens here: its fields, its saved parts, its key.
	// wanted() = it is still the draft the writer went to (openDraft).
	function openFortressDraft(data, wanted) {
		if (!fortressReady()) { alert('This page cannot open end-to-end encrypted drafts.'); return; }
		MailboxFortress.openDraft(data).then(function (r) {
			if (!wanted()) {
				r.fields.inline.forEach(function (im) { try { URL.revokeObjectURL(im.url); } catch (e) {} });
				return;
			}
			showDraftComposer(r.fields);
			state.fortressDraft = r.d;
			state.draftAttachments = r.fields.attachments;
			renderAttachStrip();
			revokeInlineUrls();
			inlineImages = r.fields.inline.map(function (im) {
				return { localId: im.content_id, file: im.file, url: im.url, saved: true, part: im.mime_part };
			});
		}).catch(function (err) {
			if (wanted()) alert((err && err.message) || 'This draft could not be opened.');
		});
	}

	// Render the reading pane as just the composer (a draft has no conversation).
	function showDraftComposer(data) {
		enterHistory('mbxReading');   // a full-pane view, so Back returns from it too
		$('#mbx-reader').classList.add('reading');
		$('#mbx-read-pane').scrollTop = 0;
		var pane = $('#mbx-thread');
		threadLoad++;
		parkCompose();
		pane.innerHTML = '';

		var header = el('div', 'mbx-thread-header');
		var back = el('button', 'mbx-thread-back', null);
		back.type = 'button';
		back.appendChild(el('span', 'mbx-back-arrow', '←'));
		back.appendChild(el('span', null, 'Back to drafts'));
		back.addEventListener('click', function () { closeThread(); });
		header.appendChild(back);
		header.appendChild(el('h1', null, data.subject || '(no subject)'));
		pane.appendChild(header);

		var compose = document.getElementById('mbx-compose');
		pane.appendChild(compose);
		populateComposerFromDraft(data);
	}

	function populateComposerFromDraft(data) {
		$('#mbx-compose-title').textContent = 'Draft';
		setComposeContext('');
		hideComposeError();
		document.getElementById('mbx_mode').value = data.mode || 'new';
		document.getElementById('mbx_source_id').value = data.source_id || '';

		populateFromSelect(data.alias_id);
		var fromRow = document.getElementById('mbx-from-row');
		if (fromRow) fromRow.hidden = false;

		document.getElementById('mbx_to').value = data.to || '';
		setCc(data.cc || '');
		if (data.bcc) {
			document.getElementById('mbx_bcc').value = data.bcc;
			var row = document.getElementById('mbx-bcc-row'); if (row) row.hidden = false;
			var tgl = document.getElementById('mbx-bcc-toggle'); if (tgl) tgl.hidden = true;
		} else {
			resetBcc();
		}
		document.getElementById('mbx_subject').value = data.subject || '';
		// Rewrite each cid:{content_id} img src to its signed URL and tag it with
		// data-mbx-cid so the editor displays the stored inline image and composerHtml()
		// re-emits cid:{content_id} on later saves/sends (Fix 7). The bytes are never
		// re-uploaded — the server re-embeds them from storage on send.
		setComposerHtml(rewriteInlineCids(data.body_html || '', data.inline || []));
		quotePlaced = null;
		quoteInDraft = !!(data.mode && data.mode !== 'new' && data.quote === 'in_body');
		syncQuoteToggle();
		clearPendingFiles();

		// A draft whose quote was left as it came holds the writer's text alone:
		// the quote is placed again from the message it answers, once that is
		// read (until then the send carries quote=original, as before).
		state.draftThreadKey = data.thread_key || '';
		if (data.mode && data.mode !== 'new' && data.quote !== 'in_body' && data.source_id) {
			var gen = composeGen;
			composeSource(data.source_id).then(function (src) {
				if (gen === composeGen && src) placeQuote(data.mode, src);
			}, function () {});
		}

		state.draftId = data.draft_id;
		state.draftAlias = data.alias_id;
		showSendPreflight(data.alias_id);     // can this mailbox send at all?
		state.draftDirty = false;
		state.draftAttachments = data.attachments || [];
		loadContacts();                       // recipient autocomplete (§ Phase 4)
		renderAttachStrip();

		var chips = document.querySelector('.mbx-reply-actions');
		if (chips) chips.hidden = true;
		$('#mbx-compose').hidden = false;
		document.getElementById('mbx_to').focus();
	}

	// Close the compose panel. discard=true deletes the saved draft; otherwise the
	// panel saves-and-closes (the panel is always safe to close, §Phase 2).
	function closeCompose(discard) {
		clearTimeout(draftTimer);
		var refreshLists = function () { refreshMailboxes(); if (state.draftsView) refreshThreads(); };
		if (discard === true) {
			var dropDraft = function (id) {
				joineryApi.post(CFG.draftDeleteUrl, { draft_id: String(id) }).then(refreshLists).catch(function () {});
			};
			// A save still running stops there, and has nothing to say. If it is the
			// first, the draft it makes is known, and goes, when it is done.
			var running = runningSave();
			if (running) running.d.dropped = true;
			if (state.draftId) dropDraft(state.draftId);
			else if (running) running.done.then(function () { if (running.d.id) dropDraft(running.d.id); });
		} else {
			saveOnLeaving(refreshLists);
		}
		resetDraftState();
		var panel = $('#mbx-compose');
		if (panel) panel.hidden = true;
		var chips = document.querySelector('.mbx-reply-actions');
		if (chips) chips.hidden = false;
	}

	// True when there is no open compose panel — either it is hidden or (defensively)
	// it is not in the DOM. Navigation must never depend on the panel being present:
	// closeThread() runs closeCompose() first, so a throw here would strand the reader
	// in the reading view with a dead back button and a dead mailbox rail.
	function composeHidden() {
		var panel = $('#mbx-compose');
		return !panel || panel.hidden;
	}

	// The compose box is a single element moved into the open thread. Park it back
	// on the main pane (hidden) before a thread's innerHTML is cleared, so clearing
	// the thread never destroys it. One whose message is on its way is left for
	// good: the send goes on without it (saveOnLeaving).
	function parkCompose() {
		if (composeSend) closeCompose();
		var c = document.getElementById('mbx-compose');
		if (c) { c.hidden = true; $('.mbx-main').appendChild(c); }
	}

	// The compose error on screen is about saving the draft: the next save that
	// keeps everything takes it away. Any other one is not a save's to clear.
	var draftErrorShown = false;

	// err: the failed call ({errorRef}); a recorded server error adds a
	// "Report a problem" link.
	function showComposeError(msg, err) {
		draftErrorShown = false;
		var e = $('#mbx-compose-error');
		e.textContent = msg;
		var report = window.joineryApi.reportLink(err);
		if (report) { e.appendChild(document.createTextNode(' ')); e.appendChild(report); }
		e.hidden = false;
	}
	// The "Replying to Ann, 3:14 PM" line under the compose title; '' hides it.
	function setComposeContext(text) {
		var c = document.getElementById('mbx-compose-context');
		if (!c) return;
		c.textContent = text;
		c.hidden = !text;
	}

	function hideComposeError() {
		draftErrorShown = false;
		var e = $('#mbx-compose-error');
		e.hidden = true;
		e.textContent = '';
	}

	// Send-capability preflight: can the From mailbox send at all? The answer
	// rides the switcher payload (send_ok / send_error per mailbox, decided by
	// the same server code the send runs), so opening a compose on a paused or
	// unauthorized connected account says so before a word is written. The
	// form stays usable — hiding it would hide the diagnosis.
	function showSendPreflight(aliasId) {
		var box = document.getElementById('mbx-compose-preflight');
		if (!box) return;
		var want = aliasId != null ? String(aliasId) : '';
		var m = null;
		for (var i = 0; i < state.mailboxes.length; i++) {
			if (String(state.mailboxes[i].alias_id) === want) { m = state.mailboxes[i]; break; }
		}
		if (m && m.send_ok === false && m.send_error) {
			box.textContent = m.send_error;
			box.hidden = false;
		} else {
			box.textContent = '';
			box.hidden = true;
		}
	}

	function submitCompose(e) {
		e.preventDefault();
		hideComposeError();

		var to = document.getElementById('mbx_to').value.trim();
		if (!to) { showComposeError('Add at least one recipient.'); return; }

		// Already on its way (Enter in a field submits the form again).
		if (composeSend) return;
		// A file the strip says was not attached: the writer says to go without it.
		if (refusedFiles.length) {
			if (!confirm('Not attached: ' + refusedSummary() + '.\n\nSend without ' + (refusedFiles.length === 1 ? 'it' : 'them') + '?')) return;
			refusedFiles = [];
			renderAttachStrip();
		}
		// Its draft was sent or deleted elsewhere, and the writer was told: what is
		// here goes only if they say so.
		if (draftGone && !confirm(draftGone + '\n\nSend what is here as a new message?')) return;
		draftGone = '';
		clearTimeout(draftTimer);
		var send = { threadKey: state.threadKey, message: null, waiting: false, posted: false, stopped: false, sent: false, error: '', done: null };
		composeSend = send;
		send.done = runSend(send).catch(function (err) {
			sendFailed(send, (err && err.message) || 'The message could not be sent.', err);
		});
	}

	// The send of the message in the compose, from the press of the button until
	// the server has answered, or null. It belongs to the compose it was pressed
	// in: left meanwhile (another one opened, a conversation opened), the send goes
	// on by itself and is no longer this one (saveOnLeaving, resetDraftState).
	//   message  the message as it stood when the compose was left, or null
	//   waiting  a save of the draft has to finish first
	//   posted   the server has it: it can no longer be called off
	//   stopped  the writer closed the compose before that
	//   sent, error, done   how it ended: sent, or why not; settled at its end
	var composeSend = null;

	// A save still running holds the send until it has finished, however long
	// its uploads take: the send then carries what the save stored plus what
	// is still unsaved, each file once, and never runs beside a save of the
	// same draft. The button says so meanwhile.
	async function runSend(send) {
		var open = function () { return composeSend === send; };
		for (;;) {
			var save = runningSave();
			while (open() && save) {
				send.waiting = true;
				showSendButton();
				await save.done;
				save = runningSave();
			}
			send.waiting = false;
			if (open()) showSendButton();
			if (send.stopped) return;

			var body;
			try {
				body = await sendBody(open() ? takeMessage() : send.message);
			} catch (err) {
				throw saysDraftGone(err) ? err : new Error((err && err.message) || 'The message could not be prepared for sending.');
			}
			if (send.stopped) return;

			// Multipart (attachments), through the shared transport and its
			// rotated-token retry.
			var data;
			send.posted = true;
			try {
				data = (await window.joineryApi.postForm(CFG.sendUrl, body)) || {};
			} catch (err) {
				if (!(err && err.data && err.data.locked)) {
					sendFailed(send, err && err.status ? (err.message || 'The message could not be sent.') : 'A network error prevented sending.', err);
					return;
				}
				data = err.data;
			}
			// sent: the carrier took it. A warning rides along when its Sent copy
			// could not be stored — still a success, so the compose closes and
			// nothing invites a second send.
			if (data.sent || data.outbound_id) { sendDone(send, data); return; }
			send.posted = false;
			if (!data.locked) throw new Error('The message could not be sent.');

			// A sending-lock compose while locked: one-tap unlock, then the same
			// message again without re-navigation (specs/mailbox_security_levels.md § 4.1).
			if (open()) showComposeError('Your vault is locked. Unlocking…');
			if (!(await unlockVault())) throw new Error('Unlock is needed to send from this address.');
			if (open()) hideComposeError();
		}
	}

	// The message went. Its own compose is closed, if it is still open; one opened
	// since is not this send's to close, to clear or to take off the screen.
	function sendDone(send, data) {
		send.sent = true;
		var open = composeSend === send;
		var wasDrafts = state.draftsView;
		if (open) {
			// The draft (if any) was morphed into the Sent row server-side — drop
			// our handle without a save-and-close.
			resetDraftState();
			closeCompose();
		}
		if (open && wasDrafts) {
			// Sent from the Drafts view — return to the (now shorter) list.
			closeThread();
			refreshThreads();
		} else if (composeHidden() && state.threadKey != null && state.threadKey === send.threadKey) {
			// Re-open the thread so the new outbound row renders in the dialog.
			reopenCurrentThread();
		} else {
			// New message: no thread was open — refresh the list so the new
			// conversation appears without a manual reload.
			refreshThreads();
		}
		refreshMailboxes();
		if (data.warning) alert(data.warning);
	}

	// The server refused a send because its draft was sent or deleted from another
	// window or device. What was typed stays, on no draft from here on. The files
	// saved with that draft are not here any more, so they are named.
	// draftGone = what the writer was told, until they send this as a new message.
	var draftGone = '';

	function draftIsGone(text) {
		var lost = (state.draftAttachments || []).map(function (a) { return a.filename; });
		var held = inlineImages.filter(function (im) { return im.file; }).map(function (im) { return 'cid:' + im.localId; });
		if ((composerHtml().match(/cid:[^"']+/g) || []).some(function (c) { return held.indexOf(c) === -1; })) lost.push('the pictures in the text');
		leaveDraft();
		draftGone = text;
		return text + ' What you typed is still here: press Send again to send it as a new message.'
			+ (lost.length ? ' First attach again: ' + lost.join(', ') + '.' : '');
	}

	// The message did not go. Its compose says why, if it is still open; else the
	// save that waits for this send does, once the message is a draft again.
	function sendFailed(send, text, err) {
		send.posted = false;
		send.error = text;
		send.draftGone = saysDraftGone(err);
		if (composeSend !== send) return;
		composeSend = null;
		showSendButton();
		if (send.draftGone) text = draftIsGone(text);
		showComposeError(text, err);
		if (state.draftDirty) saveSoon();
	}

	// The writer closes the compose (×, Esc, discard) while its send still waits:
	// nothing is sent, and closing without discarding says so. One the server has
	// already goes on.
	function closeByWriter(discard) {
		var send = composeSend;
		var stops = !!send && !send.posted;
		var kept = !!(state.draftDirty || state.draftId);
		if (stops) { send.stopped = true; composeSend = null; }
		closeCompose(discard && !composeSend);
		if (stops && !discard) alert('This message was not sent.' + (kept ? ' It is kept in Drafts.' : ''));
	}

	// The Send button follows the message on screen: off while that one is on its way.
	var sendButtonText = null;
	function showSendButton() {
		var btn = document.getElementById('mbx_send');
		if (!btn) return;
		if (sendButtonText === null) sendButtonText = sendLabel(btn);
		btn.disabled = !!composeSend;
		sendLabel(btn, composeSend && composeSend.waiting ? 'Saving attachments…' : sendButtonText);
	}

	// The Send button's words: read with one argument, written with two.
	function sendLabel(btn, text) {
		if (!btn) return '';
		var input = btn.tagName === 'INPUT';
		if (text === undefined) return input ? btn.value : btn.textContent;
		if (input) btn.value = text; else btn.textContent = text;
		return text;
	}

	// The message in the compose, whole, to be sent without looking at the screen
	// again: its words, its files and images, and its draft. `draft` is the state
	// a save still running writes, so what that one stores is known by the time
	// the send is built. `source` = the message it answers.
	function takeMessage() {
		var fortress = composeIsFortress();
		var running = runningSave();
		var body = buildComposeBody(false);
		var source = body.get('mode') === 'new' ? Promise.resolve(null) : composeSource(body.get('source_id'));
		source.catch(function () {});   // read, and answered for, where it is awaited
		return {
			fortress: fortress,
			words: Array.from(body.entries()),
			parts: unsavedParts(),
			images: shownImages(),
			chips: (state.draftAttachments || []).map(function (a) { return a.mime_part; }),
			draft: (fortress && state.fortressDraft) || (running && running.d) || { id: state.draftId, stored: [] },
			source: source
		};
	}

	// The send payload of a message (takeMessage): the shared compose payload (rich
	// HTML + plaintext + attachments + inline manifest) plus draft_id (a saved draft
	// morphs into the Sent row, reusing its already-uploaded attachments). End-to-end
	// mail adds what only this browser holds (addFortressSendParts); a Fortress
	// draft's parts all ride along, so its fields-only shape is built instead.
	async function sendBody(m) {
		var body = new FormData();
		m.words.forEach(function (w) { body.append(w[0], w[1]); });
		if (!m.fortress) appendParts(body, m.parts.filter(function (p) { return m.draft.stored.indexOf(p.file) === -1; }));
		if (m.draft.id) body.append('draft_id', String(m.draft.id));
		var manifest = await addFortressSendParts(body, m);
		body.append('upload_count', String(body.getAll('attachments[]').length));
		if (Object.keys(manifest).length) {
			var existing = body.get('inline_manifest');
			if (existing) {
				var prior = JSON.parse(existing);
				Object.keys(prior).forEach(function (k) { manifest[k] = prior[k]; });
			}
			body.set('inline_manifest', JSON.stringify(manifest));
		}
		return body;
	}

	// Reload the open thread's messages in place (after a send). The thread's
	// labels come back with the messages and are handed on, as openThread does —
	// the Labels panel is rebuilt from them, and without them every box shows
	// unticked until the thread is opened again from the list.
	function reopenCurrentThread() {
		var key = state.threadKey;
		var url = CFG.threadUrl + '?thread_key=' + encodeURIComponent(key)
			+ (state.aliasId != null ? '&alias_id=' + encodeURIComponent(state.aliasId) : '');
		// Through the same Fortress open step a thread load takes, or end-to-end
		// messages repaint sealed.
		apiGet(url).then(fortressThread).then(function (data) {
			// Another conversation is on screen by now, or a compose was opened in
			// this one: a repaint would take it away.
			if (state.threadKey !== key || !composeHidden()) return;
			var t = state.openThread || { thread_key: state.threadKey, subject: '' };
			threadLoad++;
			state.threadLocked = !!data.locked;
			renderThread(t, data.messages || [], data.folders || []);
			// A reply that arrived while this one was being written is on screen
			// now: it is read, or the list shows the conversation as new mail.
			markShownRead(t, data.messages || []);
		}).catch(function () {
			// The send already succeeded — a failed repaint must not blank the
			// thread, so leave what is on screen and let the next open refresh it.
		});
	}

	// Showing a conversation marks it read (shared per mailbox). Decided by the
	// messages just fetched, not the list's count from when the row was drawn:
	// the reload after a send shows mail the list never knew about. Not in Trash:
	// every other mutation pins the row as not-deleted, so this would be a round
	// trip that changes nothing.
	function markShownRead(t, messages) {
		if (state.trashView) return;
		var unread = (t.unread_count > 0) || messages.some(function (m) { return m.is_read === false; });
		if (!unread) return;
		apiAction({ action: 'mark_read', threadKey: t.thread_key, aliasId: state.aliasId })
			.then(function () {
				t.unread_count = 0;
				Array.prototype.forEach.call(document.querySelectorAll('.mbx-thread-item'), function (n) {
					if (n.dataset.threadKey === t.thread_key) { n.classList.remove('unread'); }
				});
				refreshMailboxes();
			});
	}

	function closeThread(fromHistory) {
		closeCompose();
		parkCompose();        // preserve the compose box before clearing the thread
		state.threadKey = null;
		state.messages = [];
		$('#mbx-thread').innerHTML = '';
		// Leaving a conversation hands the panel back from the counterparty card to
		// the mailbox's contacts (collapsed unless the viewer opened it before).
		refreshContactsPanel();
		$('#mbx-reader').classList.remove('reading');
		Array.prototype.forEach.call(document.querySelectorAll('.mbx-thread-item'), function (n) {
			n.classList.remove('active');
		});
		// Hand the history entry back unless Back is what closed us — otherwise it
		// lingers and the next Back press is spent going nowhere.
		if (!fromHistory) { leaveHistory('mbxReading'); }
	}

	// ---- browser history: Back undoes the last in-reader step, not the reader ----
	// Opening a conversation replaces the list with it, and on a phone opening
	// the drawer covers it, so Back should undo that step — the browser button,
	// a phone's hardware back, an edge-swipe. Each step pushes a history entry
	// marked with its name ('mbxReading', 'mbxRail') to have something to go
	// back TO; the entry carries no URL change, because a thread key is not a
	// route the server can serve and a reload must land on the list rather than
	// on a conversation the URL promises and the page cannot restore.
	var HISTORY_MARKERS = ['mbxReading', 'mbxRail'];

	function historyEntryActive(marker) {
		return !!(window.history.state && window.history.state[marker]);
	}

	function enterHistory(marker) {
		if (historyEntryActive(marker)) { return; }   // already inside one — reopening in place
		var entry = {};
		entry[marker] = true;
		try { window.history.pushState(entry, ''); } catch (e) {}
	}

	function leaveHistory(marker) {
		if (historyEntryActive(marker)) {
			try { window.history.back(); } catch (e) {}
		}
	}

	// ---- wiring ----
	function init() {
		// A reload while reading (or with the drawer open) keeps the entry we
		// pushed but lands on the list, so clear the marker first — otherwise the
		// reader would think it is one Back away from a view that is no longer
		// open, and spend that press.
		if (HISTORY_MARKERS.some(historyEntryActive)) {
			try { window.history.replaceState(null, ''); } catch (e) {}
		}

		// Back (browser button, phone back key, edge-swipe) off one of our entries
		// undoes that step: the drawer closes, the conversation returns to the
		// list. Any other entry is not ours — let it navigate.
		window.addEventListener('popstate', function (e) {
			var entry = e.state || {};
			var reader = $('#mbx-reader');
			if (!entry.mbxRail && reader.classList.contains('rail-open')) { closeRail(true); }
			if (!entry.mbxReading && reader.classList.contains('reading')) { closeThread(true); }
		});

		// Phone drawer: the scope bar opens it; its close button and the scrim
		// close it. Picking a mailbox or folder closes it from inside select*().
		$('#mbx-scope').addEventListener('click', openRail);
		$('#mbx-rail-close').addEventListener('click', function () { closeRail(); });
		$('#mbx-scrim').addEventListener('click', function () { closeRail(); });
		placeAppBarActions();
		// A plugin panel docked in the right column tells the column when what it
		// holds changes; the column decides from that whether to show at all and
		// whether it is down to a spine.
		var contextAside = $('#mbx-context');
		if (contextAside) {
			contextAside.addEventListener('joinerypanelcontent', syncContextColumn);
		}
		syncContextColumn();
		$('#mbx-scope-search').addEventListener('click', toggleSearch);
		if (PHONE) {
			var onPhoneChange = function () { placeAppBarActions(); };
			if (PHONE.addEventListener) { PHONE.addEventListener('change', onPhoneChange); }
			else if (PHONE.addListener) { PHONE.addListener(onPhoneChange); }
		}

		// Debounced search.
		var searchTimer = null;
		$('#mbx-search').addEventListener('input', function (e) {
			clearTimeout(searchTimer);
			var v = e.target.value.trim();
			searchTimer = setTimeout(function () { state.search = v; loadThreads(true); }, 300);
		});
		// Enter commits the search now and leaves any open conversation — the
		// reading view replaces the list entirely, so results would otherwise
		// land behind the message being read. Same idiom as selectFolder /
		// selectMailbox: a view switch closes the thread first.
		$('#mbx-search').addEventListener('keydown', function (e) {
			if (e.key !== 'Enter') { return; }
			e.preventDefault();
			clearTimeout(searchTimer);
			state.search = e.target.value.trim();
			closeThread();
			loadThreads(true);
		});

		var refreshBtn = $('#mbx-refresh');
		refreshBtn.innerHTML = iconSvg('refresh');
		var refreshing = false;
		refreshBtn.addEventListener('click', function () {
			if (refreshing) return;
			refreshing = true;
			refreshBtn.classList.add('mbx-refreshing');
			// Refresh means "go get my mail": first activate the delivery chain's
			// pull lanes (relay spool pull + IMAP feed fetch), THEN re-read. On a
			// relay-fronted deployment pulled relay-sealed rows list sealed and the
			// re-read's `parsing` starts their parse, which refreshes the list.
			// A failed or cooled-down check still re-reads — refresh never breaks.
			var checkMail = CFG.checkMailUrl
				? joineryApi.post(CFG.checkMailUrl, {}).catch(function () {})
				: Promise.resolve();
			checkMail.then(function () {
				return Promise.all([
					refreshMailboxes(),
					loadThreads(true)
				]);
			}).then(function () {
				updateSetupBanner(true);   // Refresh means "check again", setup included
			}).finally(function () {
				refreshing = false;
				refreshBtn.classList.remove('mbx-refreshing');
			});
		});

		// Select-all: ticks every rendered row, or clears when anything is ticked
		// (Gmail's behaviour — a partial selection collapses to none).
		var selectAll = $('#mbx-select-all');
		if (selectAll) selectAll.addEventListener('click', function (e) {
			e.preventDefault();
			if (selectedKeys().length) { clearSelection(); }
			else { applySelectPreset(SELECT_PRESETS[0]); }
		});

		// The caret menu beside it: All / None / Read / Unread / Starred / Unstarred.
		var caret = $('#mbx-select-caret');
		var selectPanel = $('#mbx-select-panel');
		if (caret && selectPanel) {
			SELECT_PRESETS.forEach(function (p) {
				var item = el('div', 'mbx-select-opt', p.label);
				item.addEventListener('click', function () {
					selectPanel.hidden = true;
					caret.setAttribute('aria-expanded', 'false');
					applySelectPreset(p);
				});
				selectPanel.appendChild(item);
			});
			caret.addEventListener('click', function (e) {
				e.stopPropagation();
				var willOpen = selectPanel.hidden;
				closeAllFolderPanels();
				closeAllKebabs();
				selectPanel.hidden = !willOpen;
				caret.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
			});
			selectPanel.addEventListener('click', function (e) { e.stopPropagation(); });
			document.addEventListener('click', function () {
				selectPanel.hidden = true;
				caret.setAttribute('aria-expanded', 'false');
			});
		}
		syncSelectionUI();

		// Coming back to a reader left open in another tab: the operator may have
		// been off fixing the very thing the banner is complaining about (the
		// Setup tab stamps its verdict as it renders), so re-ask rather than
		// trusting what this page decided minutes ago. Cheap — the server answers
		// from its own memory unless that has aged out.
		document.addEventListener('visibilitychange', function () {
			if (!document.hidden) { updateSetupBanner(false, true); }
		});
		$('#mbx-more').addEventListener('click', function () { state.page += 1; loadThreads(false); });

		// Any lock — the header chip's Lock now, or a heartbeat learning the
		// window ended elsewhere — re-seals the reader: sealed rows back to
		// placeholders. Explicit lock lives on the platform lock chip
		// (docs/sealed_vault.md § The lock chip), not in the reader.
		document.addEventListener('joinery:vault-locked', function () {
			stopHeartbeat();
			contextCache = {};   // who a sealed message is from is sealed with it
			refreshMailboxes();
			refreshThreads();
			// Collapse any open sealed thread back to placeholders.
			if (state.threadKey) {
				var open = state.openThread || { thread_key: state.threadKey, subject: '' };
				openThread(open, null);
			}
		});

		// An unlock that happened outside the reader (the header chip) reveals
		// sealed content in place; a reader-initiated unlock re-runs its own
		// action instead (selfUnlocking).
		document.addEventListener('joinery:vault-unlocked', function () {
			if (selfUnlocking) { return; }
			refreshMailboxes();
			refreshThreads();
		});

		// A background drain parsed relay-sealed mail: those rows were listed
		// sealed, so re-read them (counts too — a mail rule may have filed one).
		// An AI run (triage) may have filed mail into folders the same way.
		document.addEventListener('joinery:vault-work-done', function (e) {
			var done = (e && e.detail && e.detail.done) || {};
			if (!(done.mailbox_parse > 0) && !(done.ai_pipeline > 0)) { return; }
			refreshMailboxes();
			// A soft refresh goes back to page 1. Someone who pressed "Load more"
			// keeps their place; a thread they open is parsed as it opens.
			if (state.page === 1) { listLoad(true, true, true); }
		});

		// The mail key (end-to-end mail) locks with the rest of the vault — idle, the lock
		// chip, pagehide. MailboxFortress has dropped every key and revoked every
		// object URL by now; re-render so no opened text stays on screen. An open
		// from elsewhere (another tab's ceremony does not reach here; this tab's
		// does) fills the rows in place.
		if (fortressReady()) {
			var fortressRerender = function () {
				refreshThreads();
				if (state.threadKey && state.openThread) {
					openThread(state.openThread, $('.mbx-thread-item.active'));
				}
			};
			// A lock takes an end-to-end compose off the screen too: it is saved
			// (sealing needs only the public key and the draft's own key, which the
			// save holds until it finishes) and closed, its fields emptied, and a
			// draft opened from Drafts goes back to the list.
			MailboxFortress.onLock(function () {
				if (!composeHidden() && composeIsFortress()) {
					if (state.draftsView && state.threadKey == null) closeThread();
					else closeCompose();
					['mbx_to', 'mbx_cc', 'mbx_bcc', 'mbx_subject'].forEach(function (id) {
						var f = document.getElementById(id);
						if (f) f.value = '';
					});
					clearComposer();
					clearPendingFiles();
				}
				fortressRerender();
			});
			// A first build saves every few thousand messages: fill the results
			// in as it goes, while the search that started it is on screen.
			if (window.MailboxSearch) {
				MailboxSearch.onStatus(function () {
					if (state.search && document.querySelector('.mbx-device-search-note')) refreshThreads();
				});
			}
			document.addEventListener('joinery:vault-scope-unlocked', function (e) {
				if (!(e && e.detail && e.detail.scope === 'mail')) return;
				// A reload's resume lands before the first render reads the vault
				// (MailboxFortress waits for it), so there is nothing to redo.
				if (e.detail.resumed) return;
				// The vault banner goes at once, not when the list reload lands,
				// and the setup verdict is asked again past its cache: a first
				// unlock is usually what makes the mail key and clears that step.
				Array.prototype.forEach.call(document.querySelectorAll('.mbx-fortress-banner'), function (b) {
					b.parentNode.removeChild(b);
				});
				fortressRerender();
				updateSetupBanner(true);
			});
		}

		var newMsgBtn = $('#mbx-new-message');
		if (newMsgBtn) newMsgBtn.addEventListener('click', function () { openComposeNew(); });

		// Compose: × is save-and-close (the panel is always safe to close, § Phase 2);
		// the 🗑 discards after a confirm; a fetch-intercepted submit sends.
		var closeBtn = $('#mbx-compose-close');
		if (closeBtn) closeBtn.addEventListener('click', function () { closeByWriter(false); });
		var discardBtn = $('#mbx-compose-discard');
		if (discardBtn) discardBtn.addEventListener('click', function () {
			if (state.draftId || hasComposeContent()) {
				if (!confirm('Discard this draft?')) { return; }
			}
			closeByWriter(true);
		});
		var composeForm = document.getElementById('mbx_compose_form');
		if (composeForm) composeForm.addEventListener('submit', submitCompose);

		// Autosave: any edit to a compose field marks the draft dirty (debounced save).
		['mbx_to', 'mbx_cc', 'mbx_bcc', 'mbx_subject'].forEach(function (id) {
			var f = document.getElementById(id);
			if (f) f.addEventListener('input', markDraftDirty);
		});
		['mbx_to', 'mbx_cc', 'mbx_bcc'].forEach(function (id) {
			var f = document.getElementById(id);
			if (f) f.addEventListener('input', queueDirectHint);
		});
		var aliasSel = document.getElementById('mbx_alias_id');
		if (aliasSel) aliasSel.addEventListener('change', function () {
			var fromAlias = state.draftAlias;
			state.draftAlias = aliasSel.value;
			startFreshDraftIfCustodyChanged(fromAlias, aliasSel.value);
			// Swap the signature to the newly-chosen From, but only when the user
			// hasn't started writing (never clobber real content).
			if (isComposerEmptyExceptSignature()) { insertSignature(aliasSel.value); }
			// Re-scope recipient suggestions to the new From. Contacts belong to the
			// mailbox they were added to, so changing who you are writing AS changes
			// which addresses may be suggested — the work mailbox must never offer
			// what was kept in a personal one. Addresses already typed stay put;
			// only the suggestion list changes.
			loadContacts(aliasSel.value);
			// The From changed, so both "can it send" and "can it go direct" did.
			showSendPreflight(aliasSel.value);
			queueDirectHint();
			markDraftDirty();
		});
		// Recipient autocomplete on To/Cc/Bcc (§ Phase 4).
		['mbx_to', 'mbx_cc', 'mbx_bcc'].forEach(function (id) { attachAutocomplete(document.getElementById(id)); });
		// Enter in Subject goes on to the message, never to Send.
		var subjectInput = document.getElementById('mbx_subject');
		if (subjectInput) subjectInput.addEventListener('keydown', function (e) {
			if (e.key !== 'Enter') return;
			e.preventDefault();
			var rich = document.getElementById('mbx_body_rich');
			if (rich) rich.focus();
		});

		// Last-ditch save when the page is being torn down mid-compose.
		var saveOnGoing = function () {
			if (state.draftDirty && hasComposeContent()) autosaveDraft(true);
		};
		window.addEventListener('beforeunload', function (e) {
			// A message still on its way, its compose open or left, would be cut
			// off: the browser asks before the page goes. Nothing is saved for the
			// open one yet: a writer who stays would find a draft beside the letter.
			if (composeSend || saveChains.some(function (c) { return c.send; })) e.preventDefault();
			if (!composeSend) saveOnGoing();
		});
		// Gone all the same: that message may not have reached the server, so its
		// words are kept, even if it did and the draft is one too many.
		window.addEventListener('pagehide', function () { if (composeSend) saveOnGoing(); });

		// Rich-text toolbar: mousedown-preventDefault keeps the caret/selection in the
		// editor while a button is pressed, so execCommand acts on the right range.
		var toolbar = document.getElementById('mbx-toolbar');
		if (toolbar) {
			toolbar.addEventListener('mousedown', function (e) { e.preventDefault(); });
			toolbar.addEventListener('click', function (e) {
				var btn = e.target.closest ? e.target.closest('.mbx-tb') : null;
				if (!btn) return;
				e.preventDefault();
				execCmd(btn.getAttribute('data-cmd'));
			});
		}
		var rich = richEl();
		if (rich) {
			rich.addEventListener('input', function () { updateRichPlaceholder(); syncQuoteToggle(); markDraftDirty(); });
			rich.addEventListener('paste', onRichPaste);
			// Image dropped onto the editor → inline; other files → attachments. Stop
			// propagation so the panel-level drop handler doesn't also add them.
			rich.addEventListener('drop', function (e) {
				if (!e.dataTransfer || !e.dataTransfer.files || !e.dataTransfer.files.length) return;
				e.preventDefault();
				e.stopPropagation();
				var nonImg = [];
				Array.prototype.forEach.call(e.dataTransfer.files, function (f) {
					if (f.type.indexOf('image/') === 0) { insertInlineImage(f); }
					else { nonImg.push(f); }
				});
				if (nonImg.length) { addFiles(nonImg); }
				var panel = $('#mbx-compose');
				if (panel) panel.classList.remove('mbx-compose-dragover');
			});
			updateRichPlaceholder();
		}

		// Cc / Bcc reveal (Gmail-style): each toggle shows its field, then hides itself.
		var ccToggle = document.getElementById('mbx-cc-toggle');
		if (ccToggle) ccToggle.addEventListener('click', function () {
			var row = document.getElementById('mbx-cc-row');
			if (row) row.hidden = false;
			ccToggle.hidden = true;
			var f = document.getElementById('mbx_cc');
			if (f) f.focus();
		});
		var bccToggle = document.getElementById('mbx-bcc-toggle');
		if (bccToggle) bccToggle.addEventListener('click', function () {
			var row = document.getElementById('mbx-bcc-row');
			if (row) row.hidden = false;
			bccToggle.hidden = true;
			var f = document.getElementById('mbx_bcc');
			if (f) f.focus();
		});

		// Compose attachments: paperclip → hidden input; change → add; drag-and-drop
		// onto the open compose panel also adds files.
		var attachBtn = $('#mbx-attach-btn');
		var fileInput = $('#mbx-file-input');
		if (attachBtn && fileInput) {
			attachBtn.addEventListener('click', function () { fileInput.click(); });
			fileInput.addEventListener('change', function () {
				if (fileInput.files && fileInput.files.length) addFiles(fileInput.files);
				fileInput.value = ''; // allow re-selecting the same file
			});
		}
		var composePanel = $('#mbx-compose');
		if (composePanel) {
			['dragenter', 'dragover'].forEach(function (ev) {
				composePanel.addEventListener(ev, function (e) {
					e.preventDefault(); composePanel.classList.add('mbx-compose-dragover');
				});
			});
			['dragleave', 'drop'].forEach(function (ev) {
				composePanel.addEventListener(ev, function (e) {
					e.preventDefault(); composePanel.classList.remove('mbx-compose-dragover');
				});
			});
			composePanel.addEventListener('drop', function (e) {
				if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
					addFiles(e.dataTransfer.files);
				}
			});
		}

		// A click anywhere else closes any open kebab (⋮) menu or Move/Labels panel.
		document.addEventListener('click', function () { closeAllKebabs(); closeAllFolderPanels(); });

		// Esc unwinds one layer at a time: an open menu or panel, then compose, then
		// the conversation, then the selection.
		document.addEventListener('keydown', function (e) {
			if (e.key !== 'Escape') return;
			// An open modal owns Esc: it closes itself, and nothing under it moves.
			if (document.querySelector('.mbx-modal-overlay')) return;
			var open = document.querySelector(
				'.mbx-kebab-menu:not([hidden]), .mbx-folder-panel:not([hidden]), .mbx-select-panel:not([hidden])');
			if (open) {
				closeAllKebabs();
				closeAllFolderPanels();
				var sp = $('#mbx-select-panel');
				if (sp) { sp.hidden = true; }
			}
			else if (!composeHidden()) { closeByWriter(false); }
			else if (state.threadKey != null) { closeThread(); }
			else if (selectedKeys().length) { clearSelection(); }
		});

		// Seed switcher, then pick a default mailbox.
		var seed = CFG.initialMailboxes || { mailboxes: [], all_access: false };
		renderMailboxes(seed);

		if (seed.mailboxes && seed.mailboxes.length) {
			// A mailbox the link named (?mailbox=N), else the last-viewed one if it's
			// still available; else the first.
			var want = CFG.openMailbox != null ? String(CFG.openMailbox) : recallMailbox();
			var pick = null;
			if (want != null) {
				pick = seed.mailboxes.filter(function (m) {
					return String(m.alias_id) === want;
				})[0];
				// An unmatched box was last open. It is remembered as
				// `unmatched:{domain_id}`, and is only restorable while that domain
				// still HAS unmatched mail — an emptied box is no longer in the rail,
				// so restoring it would land the reader on an entry it cannot see.
				if (!pick && seed.all_access && String(want).indexOf('unmatched:') === 0) {
					var wantDomain = String(want).slice('unmatched:'.length);
					(seed.unmatched || []).forEach(function (u) {
						if (String(u.domain_id) !== wantDomain) { return; }
						if (!(u.total > 0 || u.trashed > 0)) { return; }
						selectMailbox(want, 'Unmatched · ' + u.domain);
						pick = true;
					});
				}
			}
			if (pick === true) { /* already selected the unmatched box above */ }
			else if (pick) { selectMailbox(pick.alias_id, pick.address); }
			else { selectMailbox(seed.mailboxes[0].alias_id, seed.mailboxes[0].address); }
			// A link from another feature (?open=N, a Boards card's "Open the original
			// email") names a conversation in one of the mailboxes the page was seeded with.
			var deep = CFG.openMessage;
			if (deep && deep.thread_key) {
				var box = seed.mailboxes.filter(function (m) { return String(m.alias_id) === String(deep.alias_id); })[0];
				if (box) {
					selectMailbox(box.alias_id, box.address);
					openThread({ thread_key: deep.thread_key, subject: deep.subject || '', unread_count: 0 }, null);
				}
			}
			// A link that names someone to write to (?compose=ADDRESS, Messages' "Send an email instead").
			// Used once: a reload after the message went opens no second one.
			if (CFG.composeTo) {
				var here = new URL(window.location.href);
				here.searchParams.delete('compose');
				try { window.history.replaceState(window.history.state, '', here); } catch (e) {}
				openComposeNew(CFG.composeTo);
			}
		} else if (seed.oversight === 'needs_stepup' || seed.oversight === 'needs_second_factor') {
			// A level-10 account with no mailbox of its own: the rail already
			// offers the way to every mailbox; the list says what is in between.
			var gate = emptyRow(seed.oversight === 'needs_stepup'
				? 'Reading every mailbox needs a fresh confirmation that it is you. '
				: 'Reading every mailbox needs a second factor on your account. ');
			var go = el('a', '', seed.oversight === 'needs_stepup' ? 'Confirm it is you' : 'Add a second factor');
			go.href = seed.oversight === 'needs_stepup'
				? '/profile/verify-stepup?return=' + encodeURIComponent(location.pathname + location.search + location.hash)
				: '/profile/security';
			gate.appendChild(go);
			$('#mbx-threads').appendChild(gate);
		} else {
			var none = emptyRow(seed.all_access
				? 'No mailboxes yet. '
				: 'No mailboxes have been shared with you.');
			if (seed.all_access) {
				var add = el('a', '', 'Add one');
				add.href = '/plugins/mailbox/admin/admin_mailbox_alias';
				none.appendChild(add);
				none.appendChild(document.createTextNode(' with the address it receives mail for.'));
			}
			$('#mbx-threads').appendChild(none);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
