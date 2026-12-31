/* Drive — member file storage client. Vanilla JS, talks to /api/v1 drive_*
 * actions through the shared joineryApi transport (browser-session credential).
 *
 * Views: 'mine' (folder browse), 'shared', 'starred', 'trash', and 'source' —
 * the member's own files another feature stored (mail attachments, chat
 * uploads, photos), listed read-only from the rail's "Also in your account".
 *
 * The page's #drive-config and #drive-initial JSON blocks carry its settings and
 * first listing.
 *
 * @version 1.8 - a text file is edited in the page (JoineryTextEditor), and New makes one
 * @version 1.7 - a file is read in the page (JoineryFilePreview): an eye on each file that can be shown and a pencil on
 *   each an opener edits; clicking a file with no opener previews it, and one that cannot be shown downloads
 * @version 1.6 - the file's owner deletes old versions from the version history, one or all, after a confirm
 * @version 1.5 - an encrypted file's stored bytes are held to their recorded length and hash before it is opened (S101)
 * @version 1.4 - an encrypted file's windows show its real name (B659); a person no longer shared with is said so, not "no member found" (S45)
 * @version 1.3 - uploads go through the shared transport (assets/js/drive-upload.js, JoineryDriveUpload)
 * @version 1.2 - notices show inside an open dialog and stay longer for longer messages */
(function () {
	'use strict';

	var api = window.joineryApi;
	var CFG = (window.joineryPageData && joineryPageData('drive-config')) || {};
	var INITIAL = window.joineryPageData ? joineryPageData('drive-initial') : null;
	var DC = window.DriveCrypto;
	var SCOPE = CFG.vaultScope || 'drive';
	var state = {
		view: 'mine',
		source: null,          // origin tag while view === 'source'
		sourceLabel: '',
		otherSources: [],      // [{key,label,count}] for the rail
		folderId: 0,
		folderEncrypted: false,
		viewMode: 'list',
		items: [],
		breadcrumb: [],
		usage: null,
		createOptions: []      // what the New menu can make besides a folder
	};

	// The unlocked drive vault session is held by JoinerySealed (one per scope
	// per tab) — client custody has no server unlock window. Per-file
	// keys/metadata are cached here after first decrypt.
	var fkCache = {}; // fileId -> { fkKey, fkBytes, meta }
	var thumbUrls = []; // object URLs of decrypted thumbnails, revoked on lock

	// ---- tiny DOM helpers --------------------------------------------------
	function $(id) { return document.getElementById(id); }
	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}

	var ICONS = {
		folder: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>',
		file: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>',
		image: '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>',
		star: '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
		more: '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg>'
	};

	function humanBytes(n) {
		n = Number(n) || 0;
		if (n < 1024) return n + ' B';
		var u = ['KB', 'MB', 'GB', 'TB'], i = -1;
		do { n /= 1024; i++; } while (n >= 1024 && i < u.length - 1);
		return n.toFixed(n < 10 ? 1 : 0) + ' ' + u[i];
	}
	function fmtDate(s) {
		if (!s) return '';
		var d = new Date((s + '').replace(' ', 'T') + 'Z');
		return isNaN(d) ? '' : d.toLocaleDateString();
	}

	// err: the rejected call, when the notice reports one. A recorded server
	// error adds a "Report a problem" link and keeps the notice up long enough
	// to reach it.
	// Drive's messages sit at the top of the window: the cookie banner holds the
	// bottom corner, and on a narrow window it would cover them.
	var TOAST_CSS = 'position:fixed;top:20px;left:50%;transform:translateX(-50%);background:#333;color:#fff;padding:.6rem 1rem;border-radius:8px;z-index:1000;font-size:.9rem;max-width:calc(100vw - 32px)';

	function toast(msg, err) {
		var t = el('div', 'drv-toast', msg);
		t.style.cssText = TOAST_CSS;
		var link = api.reportLink(err);
		if (link) {
			link.style.cssText = 'color:#fff;text-decoration:underline;margin-left:.5rem';
			t.appendChild(link);
		}
		// An open modal dialog sits in the top layer, above anything on the
		// body, so a notice raised while one is open goes inside it; if the
		// dialog closes first, the notice moves out to the page. It stays long
		// enough to read: longer messages stay longer.
		var dlg = document.querySelector('dialog[open]');
		var host = dlg || document.body;
		host.appendChild(t);
		if (dlg) {
			dlg.addEventListener('close', function () {
				if (t.isConnected) document.body.appendChild(t);
			}, { once: true });
		}
		var ms = Math.max(3200, String(msg).length * 60);
		setTimeout(function () { t.remove(); }, link ? Math.max(10000, ms) : ms);
	}

	// ---- vault unlock (client-custody, scope 'drive') ----------------------
	// JoinerySealed holds the one drive session for this tab and runs the core
	// ceremony (setup, recovery codes, unlock) when there is none.
	function ensureUnlocked() {
		return window.JoinerySealed ? JoinerySealed.session(SCOPE, { reason: 'to open your encrypted files' })
			: Promise.reject(new Error('Encryption is unavailable on this page.'));
	}

	// ---- encrypted-file helpers --------------------------------------------
	// Resolve a file's AES key + decrypted metadata (cached), unwrapping the
	// caller's wrapped_file_key with the unlocked session.
	async function fileKeyFor(it) {
		if (fkCache[it.id]) return fkCache[it.id];
		var session = await ensureUnlocked();
		var wrapped = it.wrapped_file_key;
		if (!wrapped) {
			// Not in the listing (e.g. deep link) — fetch the caller's own grant.
			var r = await api.post('drive_key_grants', { file_ids: [it.id] });
			wrapped = r.keys && r.keys[it.id];
			if (!wrapped) throw new Error('You do not hold a key for this file.');
		}
		var fkBytes = await DC.openWrappedFileKey(session, wrapped);
		var fkKey = await DC.importFileKey(fkBytes);
		var meta = it.encrypted_metadata ? await DC.decryptMetadata(it.encrypted_metadata, fkKey) : {};
		var entry = { fkKey: fkKey, fkBytes: fkBytes, meta: meta };
		fkCache[it.id] = entry;
		return entry;
	}

	// ---- rendering ---------------------------------------------------------
	function render(data) {
		// The server's answer says which view it listed (the first paint can
		// arrive at ?view=…&source=…), so the rail follows the listing.
		if (data.view && data.view !== 'folders') {
			state.view = data.view;
			state.source = (data.view === 'source') ? (data.source || null) : null;
			setActiveNav(state.view);
		}
		state.items = data.items || [];
		state.breadcrumb = data.breadcrumb || [];
		state.folderEncrypted = !!(data.folder && data.folder.encrypted);
		state.folderLevel = (data.folder && data.folder.protection_level) || 'standard';
		if (data.usage) state.usage = data.usage;
		if (typeof data.site_storage !== 'undefined') renderSiteMeter(data.site_storage);
		if (typeof data.folder_id !== 'undefined') state.folderId = data.folder_id || 0;
		if (data.other_sources) { state.otherSources = data.other_sources; }
		if (data.create_options) { state.createOptions = data.create_options; }
		if (state.view === 'source') {
			state.otherSources.forEach(function (src) { if (src.key === state.source) state.sourceLabel = src.label; });
		}
		renderOtherSources();
		renderBreadcrumb();
		renderItems();
		renderMeter();
		renderToolbar();
		if (data.truncated) toast('Showing the first 2000 items.');
	}

	function renderBreadcrumb() {
		var bc = $('drvBreadcrumb');
		bc.innerHTML = '';
		if (state.view !== 'mine') {
			var label = { shared: 'Shared with me', starred: 'Starred', trash: 'Trash', source: state.sourceLabel }[state.view] || '';
			bc.appendChild(el('span', 'crumb', label));
			return;
		}
		var root = el('a', 'crumb', 'My Drive');
		root.onclick = function () { openFolder(0); };
		bc.appendChild(root);
		(state.breadcrumb || []).forEach(function (c) {
			bc.appendChild(el('span', 'sep', '/'));
			var a = el('a', 'crumb', c.name);
			a.onclick = function () { openFolder(c.id); };
			bc.appendChild(a);
		});
	}

	// The rail's second list: every other place this member's files live, with
	// a count. Absent entirely when there is nothing to show.
	function renderOtherSources() {
		var wrap = $('drvOtherSources'), nav = $('drvOtherNav');
		if (!wrap || !nav) return;
		nav.innerHTML = '';
		var list = state.otherSources || [];
		wrap.hidden = !list.length;
		list.forEach(function (src) {
			var b = el('button', 'drv-nav-item' + (state.view === 'source' && state.source === src.key ? ' active' : ''), src.label);
			b.type = 'button';
			b.dataset.view = 'source';
			b.dataset.source = src.key;
			b.appendChild(el('span', 'drv-nav-count', String(src.count)));
			b.onclick = function () { switchView('source', src.key, src.label); };
			nav.appendChild(b);
		});
	}

	// What the toolbar offers depends on where we are: a source view lists
	// files another feature owns, so there is nothing to create or upload here.
	function renderToolbar() {
		var isSource = state.view === 'source';
		$('drvNewFolderBtn').hidden = isSource;
		// In a folder the button opens a New menu; elsewhere it makes a folder.
		$('drvNewFolderBtn').textContent = state.view === 'mine' ? 'New' : 'New folder';
		$('drvUploadBtn').hidden = isSource;
		var note = $('drvSourceNote');
		if (note) {
			note.hidden = !isSource;
			note.textContent = isSource ? 'These files were stored by another feature. Open or download them here; manage them where they came from.' : '';
		}
	}

	function renderItems() {
		var wrap = $('drvItems');
		wrap.innerHTML = '';
		wrap.className = 'drv-items ' + (state.viewMode === 'grid' ? 'drv-view-grid' : 'drv-view-list');
		if (!state.items.length) { $('drvEmpty').hidden = false; return; }
		$('drvEmpty').hidden = true;
		state.items.forEach(function (it) { wrap.appendChild(renderItem(it)); });
		maybeDecryptVisible();
	}

	// Decrypt names/thumbnails for the encrypted files on screen. Inside an
	// encrypted folder we proactively unlock (the user came here to read them);
	// elsewhere we only decrypt if the vault is already open, so a mixed listing
	// never forces an unlock prompt.
	function hasEncryptedItems() {
		return state.items.some(function (it) { return it.entity_type === 'file' && it.encrypted; });
	}
	function maybeDecryptVisible() {
		if (!hasEncryptedItems()) return;
		if (window.JoinerySealed && JoinerySealed.isOpen(SCOPE)) { decryptVisible(); return; }
		if (state.folderEncrypted) {
			ensureUnlocked().then(decryptVisible).catch(function () {/* left locked */});
		}
	}
	function decryptVisible() {
		state.items.forEach(function (it) {
			if (it.entity_type !== 'file' || !it.encrypted) return;
			var row = document.querySelector('.drv-item[data-id="' + it.id + '"][data-type="file"]');
			if (!row) return;
			fileKeyFor(it).then(function (entry) {
				it._name = entry.meta.name || it.name;
				it._mime = entry.meta.mime || '';
				fillTools(row.querySelector('.drv-item-tools'), it);
				var nameEl = row.querySelector('.drv-item-name');
				if (nameEl) nameEl.textContent = it._name;
				// The listing's size is the ciphertext the server holds; the
				// file's own size travels in its encrypted metadata.
				var metaEl = row.querySelector('.drv-item-meta');
				if (metaEl && typeof entry.meta.size === 'number') {
					metaEl.textContent = humanBytes(entry.meta.size) + ' · ' + fmtDate(it.create_time);
				}
				// Type-aware icon + optional decrypted thumbnail.
				var icon = row.querySelector('.drv-item-icon');
				if (icon) {
					var isImg = (it._mime || '').indexOf('image/') === 0;
					icon.innerHTML = isImg ? ICONS.image : ICONS.file;
					if (isImg && entry.meta.thumb && it.thumb_url) {
						loadEncryptedThumb(it, entry, icon);
					}
				}
			}).catch(function () {/* stays as a locked placeholder */});
		});
	}
	// JoinerySealed dropped the drive session (idle, leaving the page, Lock
	// now). What this page made with it is this page's to wipe: the file keys
	// (zeroed), the decrypted names and thumbnails. The list redraws as the
	// locked placeholders it started as, without asking to unlock again.
	function wipeDecrypted() {
		if (shownEncrypted) { shownEncrypted.close(); shownEncrypted = null; }
		Object.keys(fkCache).forEach(function (id) {
			var e = fkCache[id];
			if (e && e.fkBytes && e.fkBytes.fill) e.fkBytes.fill(0);
		});
		fkCache = {};
		thumbUrls.forEach(function (u) { URL.revokeObjectURL(u); });
		thumbUrls = [];
		state.items.forEach(function (it) { delete it._name; delete it._mime; });
		var wrap = $('drvItems');
		if (wrap && state.items.length) {
			wrap.innerHTML = '';
			state.items.forEach(function (it) { wrap.appendChild(renderItem(it)); });
		}
	}

	function loadEncryptedThumb(it, entry, icon) {
		fetch(it.thumb_url).then(function (r) { return r.ok ? r.arrayBuffer() : null; }).then(function (buf) {
			if (!buf) return;
			return DC.decryptThumbnail(new Uint8Array(buf), entry.fkKey, entry.meta.cid);
		}).then(function (blob) {
			if (!blob) return;
			var img = new Image();
			img.className = 'drv-item-thumb';
			img.alt = '';
			img.src = URL.createObjectURL(blob);
			thumbUrls.push(img.src);
			icon.innerHTML = '';
			icon.appendChild(img);
		}).catch(function () {/* keep the type icon */});
	}

	function renderItem(it) {
		var row = el('div', 'drv-item');
		row.setAttribute('role', 'listitem');
		row.dataset.type = it.entity_type;
		row.dataset.id = it.id;

		var icon = el('div', 'drv-item-icon');
		if (it.entity_type === 'file' && it.encrypted) {
			// Ciphertext thumbnail can't be an <img src> — decryptVisible() fills
			// the real name + thumb once the vault is open. Start with a file icon.
			icon.innerHTML = ICONS.file;
		} else if (it.entity_type === 'file' && it.thumb_url) {
			var img = new Image();
			img.className = 'drv-item-thumb';
			img.alt = '';
			// Fall back to the generic image icon if the thumbnail variant is missing.
			img.onerror = function () { icon.innerHTML = ICONS.image; };
			img.src = it.thumb_url;
			icon.appendChild(img);
		} else {
			icon.innerHTML = it.entity_type === 'folder' ? ICONS.folder : (it.is_image ? ICONS.image : ICONS.file);
		}
		row.appendChild(icon);

		// Encrypted files show a locked placeholder until decryptVisible() swaps in
		// the real name; encrypted folders get a lock badge next to their name.
		var name = el('div', 'drv-item-name', shownName(it));
		// One badge, one meaning. Fortress says "only your browser can read this";
		// Private says "the server can, but only while you're here".
		if (it.encrypted) {
			var lk = el('span', 'drv-item-lock', '🔒');
			lk.title = 'Fortress — encrypted by your browser';
			name.appendChild(lk);
		} else if (it.protection_level === 'private') {
			var pv = el('span', 'drv-item-lock', '🔑');
			pv.title = it.entity_type === 'folder'
				? 'Private — opened only while you\'re signed in and unlocked. Not synced to your devices.'
				: 'Private — opened only while you\'re signed in and unlocked';
			name.appendChild(pv);
		}
		row.appendChild(name);

		var meta = el('div', 'drv-item-meta');
		if (it.entity_type === 'file') meta.textContent = humanBytes(it.size) + ' · ' + fmtDate(it.create_time);
		else meta.textContent = fmtDate(it.create_time);
		row.appendChild(meta);

		if (it.entity_type === 'file') {
			var tools = el('div', 'drv-item-tools jy-fp-tools');
			fillTools(tools, it);
			row.appendChild(tools);
		}

		if (it.entity_type === 'file' && state.view !== 'trash' && state.view !== 'source') {
			var star = el('button', 'drv-star' + (it.starred ? '' : ' off'));
			star.type = 'button';
			star.innerHTML = ICONS.star;
			star.title = it.starred ? 'Unstar' : 'Star';
			star.onclick = function (e) { e.stopPropagation(); toggleStar(it, star); };
			row.appendChild(star);
		}

		var more = el('button', 'drv-item-more');
		more.type = 'button';
		more.innerHTML = ICONS.more;
		more.setAttribute('aria-label', 'More actions');
		more.onclick = function (e) { e.stopPropagation(); openMenu(e, it); };
		row.appendChild(more);

		row.onclick = function () { activate(it); };
		row.oncontextmenu = function (e) { e.preventDefault(); openMenu(e, it); };
		return row;
	}

	// The eye and the pencil: read it here, or open it where it can be edited.
	// Filled again once an encrypted file is opened, which is when its name and
	// type are known.
	function fillTools(box, it) {
		if (!box) return;
		box.innerHTML = '';
		if (previewKind(it)) {
			var eye = JoineryFilePreview.tool('eye', 'Preview', shownName(it));
			eye.onclick = function (e) { e.stopPropagation(); openPreview(it); };
			box.appendChild(eye);
		}
		var op = state.view === 'trash' ? null : (openerOf(it) || (it.open_with || [])[0]);
		var text = !(op && op.url) && textEditorOf(it);
		if (!op && !text) return;
		var pencil = JoineryFilePreview.tool('pencil', text ? 'Edit' : op.label, shownName(it));
		if (text) {
			pencil.onclick = function (e) { e.stopPropagation(); openTextEditor(it); };
		} else if (op.url) {
			pencil.onclick = function (e) { e.stopPropagation(); window.location.href = op.url; };
		} else {
			pencil.setAttribute('aria-disabled', 'true');
			pencil.title = op.explain;
			pencil.onclick = function (e) { e.stopPropagation(); toast(op.explain); };
		}
		box.appendChild(pencil);
	}

	function renderMeter() {
		if (!state.usage) return;
		var used = state.usage.bytes_used || 0, quota = state.usage.quota_bytes || 0;
		var pct = quota > 0 ? Math.min(100, Math.round(used / quota * 100)) : 0;
		var fill = $('drvMeterFill');
		fill.style.width = pct + '%';
		fill.classList.toggle('full', pct >= 100);
		// Quota 0 is no quota: the number stands alone and the bar stays empty.
		$('drvMeterLabel').textContent = quota > 0
			? humanBytes(used) + ' of ' + humanBytes(quota) + ' used'
			: humanBytes(used) + ' used';
		var up = $('drvUpgrade');
		if (quota > 0 && used >= quota) {
			up.hidden = false;
			up.innerHTML = '<a class="btn btn-primary" href="/pricing">Get more storage</a>';
		} else {
			up.hidden = true;
		}
	}

	// The admin's site-wide meter: what everyone's files weigh as stored, and
	// what the server has left. Only present in the payload for an admin.
	function renderSiteMeter(site) {
		var box = $('drvSiteMeter');
		if (!box) return;
		if (!site) { box.hidden = true; return; }
		box.hidden = false;
		var used = site.bytes_used || 0, avail = site.bytes_available;
		var usedText = humanBytes(used) + ' used by ' + (site.files || 0).toLocaleString() + ' files';
		if (site.bytes_cloud) usedText += ' (' + humanBytes(site.bytes_cloud) + ' of it in cloud storage)';
		$('drvSiteUsed').textContent = usedText;
		$('drvSiteAvail').textContent = (avail === null || typeof avail === 'undefined')
			? 'Free space on this server: unknown'
			: humanBytes(avail) + ' available on this server';
		// The bar is local bytes against local bytes + what's left: how full the disk is.
		var local = site.bytes_local || 0;
		var pct = (avail !== null && typeof avail !== 'undefined' && (local + avail) > 0) ? Math.min(100, Math.round(local / (local + avail) * 100)) : 0;
		var fill = $('drvSiteMeterFill');
		fill.style.width = pct + '%';
		fill.classList.toggle('full', pct >= 95);
	}

	// ---- data --------------------------------------------------------------
	function load() {
		var body = { view: state.view };
		if (state.view === 'mine') body.folder_id = state.folderId;
		if (state.view === 'source') body.source = state.source;
		return api.post('drive_list', body).then(render).catch(function (e) { toast(e.message || 'Could not load Drive.', e); });
	}

	function openFolder(id) {
		state.view = 'mine';
		state.folderId = id || 0;
		setActiveNav('mine');
		load();
	}

	function activate(it) {
		if (it.entity_type === 'folder') {
			if (state.view === 'trash') return; // trashed folders are not browsable
			openFolder(it.id);
		} else if (state.view !== 'trash' && openerOf(it)) {
			// Something can open it here: go there, the way a document opens in
			// any online drive. Preview and Download stay in the menu.
			window.location.href = openerOf(it).url;
		} else if (it.encrypted && state.view !== 'trash') {
			// What it is shows once it is opened.
			fileKeyFor(it).then(function (entry) {
				it._name = entry.meta.name || it.name;
				it._mime = entry.meta.mime || '';
				if (previewKind(it)) openPreview(it);
				else if (textEditorOf(it)) openTextEditor(it);
				else downloadEncrypted(it);
			}).catch(function (e) { toast(e.message || 'Could not decrypt file.', e); });
		} else if (previewKind(it)) {
			openPreview(it);
		} else {
			downloadItem(it);
		}
	}

	// The first opener that can open this file now, or null.
	function openerOf(it) {
		var list = it.open_with || [];
		for (var i = 0; i < list.length; i++) {
			if (list[i].url) return list[i];
		}
		return null;
	}

	// ---- preview -----------------------------------------------------------

	// What the preview window can show this file as, or null. The listing says
	// for a file the server can read; an encrypted one is known here, once it
	// has been opened.
	function previewKind(it) {
		if (it.entity_type !== 'file' || state.view === 'trash') return null;
		if (!it.encrypted) return it.preview_kind || null;
		return it._name ? JoineryFilePreview.kindFor(it._mime, it._name) : null;
	}

	var shownEncrypted = null; // the open preview of an encrypted file, closed when the vault locks

	function openPreview(it) {
		var op = openerOf(it);
		var edit = op ? { label: op.label, url: op.url } : null;
		if (!op && textEditorOf(it)) edit = { label: 'Edit', press: function () { openTextEditor(it); } };
		var file = {
			id: it.id, name: shownName(it), size: it.size, kind: previewKind(it), url: it.download_url,
			sealed: it.protection_level === 'private' || !!it.requires_window,
			edit: edit
		};
		// A sealed file's download needs the vault open; any other is its address.
		if (it.encrypted || file.sealed) file.download = function () { downloadItem(it); };
		if (!it.encrypted) { JoineryFilePreview.open(JoineryFilePreview.serverFile(file)); return; }
		var meta = (fkCache[it.id] || { meta: {} }).meta;
		if (typeof meta.size === 'number') file.size = meta.size;
		file.onDevice = true;
		file.bytes = function () { return decryptedBytes(it); };
		file.text = async function () {
			var out;
			// Refused from its recorded size, before it is fetched or opened.
			if (file.size > CFG.previewMaxBytes) {
				out = { status: 'too_large' };
			} else {
				out = await JoineryDocText.read(await decryptedBytes(it), it._mime, file.name,
					{ maxBytes: CFG.previewMaxBytes, maxChars: CFG.previewMaxChars });
			}
			out.size_bytes = file.size;
			return out;
		};
		shownEncrypted = JoineryFilePreview.open(file);
	}

	// ---- the text editor -----------------------------------------------------

	// What the text editor opens this file as ('markdown' or 'text'), or null.
	// The listing says; for a Fortress file it says 'device', and the answer is
	// known here once its name has been opened.
	function textEditorOf(it) {
		if (it.entity_type !== 'file' || state.view === 'trash' || !it.text_editor) return null;
		if (it.text_editor !== 'device') return it.text_editor;
		return it._name ? JoineryDocText.editorFor(it._mime, it._name) : null;
	}

	function openTextEditor(it) {
		JoineryTextEditor.open({
			id: it.id, name: shownName(it), editor: textEditorOf(it), sealed: it.protection_level === 'private',
			device: it.encrypted ? DEVICE_TEXT : null,
			onClose: function (saved) {
				if (!saved) return;
				delete fkCache[it.id]; // its metadata has the new size
				load();
			}
		});
	}

	// How the text editor reads and writes a Fortress file: opened and sealed here.
	var DEVICE_TEXT = {
		scope: SCOPE,
		unlock: ensureUnlocked,
		open: decryptedBytes,
		seal: async function (item, blob) {
			// A copy of the key: a lock wipes the cached one, and bytes sealed
			// under a wiped key would be lost.
			var entry = await fileKeyFor(item);
			var key = entry.fkBytes.slice();
			try {
				// A new version keeps the file's key and content id, and the name it
				// has now: another device may have renamed it since the listing.
				var meta = await DC.decryptMetadata(item.encrypted_metadata, entry.fkKey);
				var packed = await DC.encryptFileWith(blob, key, meta.cid);
				packed.meta.name = meta.name;
				packed.meta.mime = meta.mime || packed.meta.mime;
				return {
					body: packed.blob,
					complete: {
						encrypted_metadata: await DC.encryptMetadata(packed.meta, packed.fkKey),
						base_metadata_sha256: await JoineryDriveUpload.sha256Hex(new Blob([item.encrypted_metadata]))
					}
				};
			} finally {
				key.fill(0);
			}
		}
	};

	/** An encrypted file's plaintext, opened in this browser. */
	async function decryptedBytes(it) {
		var entry = await fileKeyFor(it);
		var buf = await storedBytes(it, fetchByLink);
		return new Uint8Array(await DC.decryptContent(buf, entry.fkKey, entry.meta.cid));
	}

	// The one action every file has, whatever custody it is under.
	function downloadItem(it) {
		if (it.encrypted) { downloadEncrypted(it); }
		else if (it.protection_level === 'private' || it.requires_window) { openSealed(it); }
		else if (it.download_url) { window.open(it.download_url, '_blank'); }
	}

	// A Private file's bytes are opened by the SERVER, inside the owner's unlock
	// window — so there is nothing to decrypt here. The only thing this has to
	// get right is the locked case: a 423 is the locked shape, and JoinerySealed
	// runs the shared unlock (assets/js/vault-lock.js, which keeps the header
	// chip and the presence beacon in step) and then re-runs the request.
	function openSealed(it) {
		if (!it.download_url) return;
		var follow = function () { window.open(it.download_url, '_blank'); };
		fetch(it.download_url, { method: 'HEAD' }).then(function (r) {
			if (r.status !== 423) { follow(); return; }
			if (!window.JoinerySealed) { toast('Unlock your vault to open this file.'); return; }
			return JoinerySealed.open({ content_locked: true }, follow).catch(function (e) {
				if (!/cancel/i.test(e.message || '')) toast(e.message || 'Unlock your vault to open this file.', e);
			});
		}, function () {
			// A HEAD that cannot be made is not a reason to refuse the download;
			// let the browser follow the link and show whatever comes back.
			window.open(it.download_url, '_blank');
		});
	}

	// An encrypted file's stored bytes, held to the length and hash the server
	// recorded (S101): a copy cut, emptied or mixed in the store would decrypt
	// without a word. A listing goes stale once another device saves, so a
	// mismatch asks once more for the file's numbers and bytes before refusing.
	// `fetchFirst` fetches by the listing's own link; the second try uses the
	// fresh one drive_stat signs.
	async function storedBytes(it, fetchFirst) {
		var buf = await fetchFirst(it);
		try {
			await DC.checkStored(buf, Number(it.size), it.content_sha256);
			return buf;
		} catch (e) {
			if (!e.stored) throw e;
		}
		var r = await api.post('drive_stat', { entities: [{ entity_type: 'file', entity_id: it.id }], urls: true });
		var fresh = (r.items || [])[0];
		if (!fresh || !fresh.download_url) throw new Error('This file is no longer here.');
		buf = await fetchByLink(fresh);
		try {
			await DC.checkStored(buf, Number(fresh.size), fresh.content_sha256);
		} catch (e) {
			if (e.stored) e.message += ' It was not opened: what is stored is not the file that was saved.';
			throw e;
		}
		return buf;
	}

	async function fetchByLink(it) {
		var resp = await fetch(it.download_url);
		if (!resp.ok) throw new Error('Download failed.');
		return resp.arrayBuffer();
	}

	// Fetch ciphertext, decrypt in the browser, and hand the plaintext to the user
	// as a download under its real name. The server never sees a key or plaintext.
	async function downloadEncrypted(it) {
		try {
			var entry = await fileKeyFor(it);
			toast('Decrypting ' + (entry.meta.name || 'file') + '…');
			var blob = new Blob([await decryptedBytes(it)], { type: entry.meta.mime || 'application/octet-stream' });
			var url = URL.createObjectURL(blob);
			var a = document.createElement('a');
			a.href = url; a.download = entry.meta.name || 'download';
			document.body.appendChild(a); a.click(); a.remove();
			setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
		} catch (e) { toast(e.message || 'Could not decrypt file.', e); }
	}

	// ---- folder download ---------------------------------------------------
	// A Standard or Private folder is zipped by the server as it streams
	// (/drive/zip/{id}). A HEAD first turns a locked Private folder into the
	// shared unlock, and any other refusal into a message rather than a
	// downloaded error page. A Fortress folder can only be read in this tab, so
	// it is decrypted and zipped here (assets/js/zip-writer.js).
	function downloadFolder(it) {
		if (it.encrypted) { zipEncryptedFolder(it); return; }
		var url = '/drive/zip/' + encodeURIComponent(it.id);
		var follow = function () {
			var a = document.createElement('a');
			a.href = url; a.download = '';
			document.body.appendChild(a); a.click(); a.remove();
			toast('Your zip is downloading.');
		};
		fetch(url, { method: 'HEAD', credentials: 'same-origin' }).then(function (r) {
			if (r.ok) { follow(); return; }
			if (r.status === 423) {
				if (!window.JoinerySealed) { toast('Unlock your vault to download this folder.'); return; }
				return JoinerySealed.open({ content_locked: true }, follow).catch(function (e) {
					if (!/cancel/i.test(e.message || '')) toast(e.message || 'Unlock your vault to download this folder.', e);
				});
			}
			toast(r.status === 404 ? 'That folder was not found.' : 'The folder could not be downloaded.');
		}, function () {
			// A HEAD that cannot be made is not a reason to refuse; the download
			// itself shows whatever comes back.
			follow();
		});
	}

	var NOTE_NAME = 'Files not included.txt';
	var NOTE_TEXT = 'These files are in the folder but their contents could not be read, so they are not in this zip:\n\n';

	async function zipEncryptedFolder(it) {
		var Z = window.JoineryZip;
		if (!Z) { toast('Zip download is unavailable on this page.'); return; }
		var base = Z.cleanName(it.name || 'Folder');
		// Chrome and Edge write one file straight to disk as it is built. The
		// save dialog comes first, while the click still counts as the
		// member's: a browser offers it only then.
		var writable = null;
		if (window.showSaveFilePicker) {
			try {
				var handle = await window.showSaveFilePicker({ suggestedName: base + '.zip',
					types: [{ description: 'Zip archive', accept: { 'application/zip': ['.zip'] } }] });
				writable = await handle.createWritable();
			} catch (e) {
				if (e && e.name === 'AbortError') return; // they closed the save dialog
				toast(e.message || 'Could not start the download.', e);
				return;
			}
		}
		var progress = progressNote('Preparing your zip…');
		try {
			await ensureUnlocked();
			var plan = await planEncryptedTree(it, base, progress);
			var parts = new Z.Parts({
				partBytes: writable ? Infinity : Z.PART_BYTES,
				openPart: writable ? writableSink(writable) : heldPart(base, plan.bytes > Z.PART_BYTES, progress)
			});
			var count = await writeEncryptedTree(parts, plan, progress);
			var n = await parts.finish();
			progress.done();
			toast(count.files + (count.files === 1 ? ' file' : ' files') + ' zipped'
				+ (n > 1 ? ', saved as ' + n + ' parts.' : '.')
				+ (count.missing ? ' ' + count.missing + ' could not be read; the zip names them in ' + NOTE_NAME + '.' : ''));
		} catch (e) {
			if (writable) { try { writable.abort(); } catch (x) { /* already closed */ } }
			progress.done();
			toast(e.message || 'Could not zip this folder.', e);
		}
	}

	// The whole tree, listed and named before a byte is written: one folder,
	// then its files, then each subfolder, the order the server's zip uses,
	// with names made unique the same way (folders claim theirs first, and the
	// note takes a name no real file in the top folder has). Its size decides
	// whether a zip held in the tab is saved whole or in parts.
	async function planEncryptedTree(root, base, progress) {
		var plan = { entries: [], bytes: 0, missing: [], notePath: null };
		var walk = async function (folderId, path, createTime, isTop) {
			plan.entries.push({ dir: true, path: path, date: toDate(createTime) });
			progress.set('Listing ' + path + '…');
			var items = await listWholeFolder(folderId);
			var taken = {};
			var subs = [];
			items.forEach(function (x) {
				if (x.entity_type === 'folder') subs.push({ it: x, path: path + '/' + JoineryZip.uniqueName(JoineryZip.cleanName(x.name), taken) });
			});
			for (var i = 0; i < items.length; i++) {
				var f = items[i];
				if (f.entity_type !== 'file') continue;
				var key;
				try {
					key = f.encrypted ? await fileKeyFor(f) : { meta: { name: f.name, mime: f.mime } };
				} catch (e) {
					// No key this member holds: left out and named in the note,
					// as the server's zip does with a file it cannot read.
					plan.missing.push(path + '/' + JoineryZip.cleanName(f.name || ('file ' + f.id)));
					continue;
				}
				var name = JoineryZip.uniqueName(JoineryZip.cleanName(key.meta.name || f.name), taken);
				plan.entries.push({ dir: false, path: path + '/' + name, item: f, folderId: folderId, key: key, date: toDate(f.create_time) });
				plan.bytes += Number(f.size) || 0;
			}
			if (isTop) plan.notePath = path + '/' + JoineryZip.uniqueName(NOTE_NAME, taken);
			for (var j = 0; j < subs.length; j++) {
				await walk(subs[j].it.id, subs[j].path, subs[j].it.create_time, false);
			}
		};
		await walk(root.id, base, root.create_time, true);
		return plan;
	}

	async function writeEncryptedTree(parts, plan, progress) {
		var files = 0;
		var missing = plan.missing.slice();
		for (var i = 0; i < plan.entries.length; i++) {
			var e = plan.entries[i];
			if (e.dir) { await parts.addDirectory(e.path + '/', e.date); continue; }
			progress.set('Zipping ' + e.path.split('/').pop() + '… (' + (files + 1) + ')');
			var plain;
			try {
				// A refused file goes in the note with the rest left out.
				plain = e.item.encrypted
					? await DC.decryptContent(await storedBytes(e.item, function (f) { return fetchFileBytes(f, e.folderId); }), e.key.fkKey, e.key.meta.cid)
					: await fetchFileBytes(e.item, e.folderId);
			} catch (x) {
				// One file that will not come down or open does not cost the rest.
				missing.push(e.path);
				continue;
			}
			await parts.addFile(e.path, new Uint8Array(plain), { date: e.date, mime: e.key.meta.mime });
			files++;
		}
		if (missing.length) {
			await parts.addFile(plan.notePath, NOTE_TEXT + missing.join('\n') + '\n');
		}
		return { files: files, missing: missing.length };
	}

	async function listWholeFolder(folderId) {
		var out = [], offset = 0, more = true;
		while (more) {
			var r = await api.post('drive_list', { view: 'mine', folder_id: folderId, offset: offset });
			var items = r.items || [];
			out = out.concat(items);
			more = !!r.truncated;
			if (more && !items.length) throw new Error('Could not list the whole folder.');
			offset += items.length;
		}
		return out;
	}

	// A file's bytes by its signed link. The links last an hour, so a link that
	// has run out on a long zip is replaced by listing its folder again.
	async function fetchFileBytes(f, folderId) {
		var resp = f.download_url ? await fetch(f.download_url) : null;
		if (!resp || !resp.ok) {
			var fresh = (await listWholeFolder(folderId)).filter(function (x) { return x.entity_type === 'file' && x.id === f.id; })[0];
			resp = fresh && fresh.download_url ? await fetch(fresh.download_url) : null;
			if (!resp || !resp.ok) throw new Error('Could not download ' + (f.name || 'a file') + '.');
		}
		return resp.arrayBuffer();
	}

	function writableSink(writable) {
		return function () {
			return { write: function (u8) { return writable.write(u8); }, close: function () { return writable.close(); } };
		};
	}

	// Held in the tab, one part at a time. A browser saves a file for a page
	// only from a click, so each finished part waits for the member to press
	// Save, and the next part is built after. A folder bigger than one part is
	// named in parts from the first ({folder}-part-01.zip, …).
	function heldPart(base, inParts, progress) {
		return function (n) {
			var chunks = [];
			return {
				write: function (u8) { chunks.push(u8); },
				close: function () {
					var blob = new Blob(chunks, { type: 'application/zip' });
					chunks = [];
					var name = inParts ? base + '-part-' + (n < 10 ? '0' : '') + n + '.zip' : base + '.zip';
					return new Promise(function (resolve) {
						progress.offer(name + ' is ready (' + humanBytes(blob.size) + ').', 'Save', function () {
							var url = URL.createObjectURL(blob);
							var a = document.createElement('a');
							a.href = url; a.download = name;
							document.body.appendChild(a); a.click(); a.remove();
							setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
							resolve();
						});
					});
				}
			};
		};
	}

	// The zip's running note. offer() adds a button the member presses to go on.
	function progressNote(first) {
		var t = el('div', 'drv-toast');
		t.setAttribute('role', 'status');
		t.style.cssText = TOAST_CSS + ';display:flex;gap:.75rem;align-items:center';
		var text = el('span', '', first || '');
		text.style.cssText = 'overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0';
		var btn = el('button', 'btn btn-primary btn-sm', '');
		btn.type = 'button';
		btn.hidden = true;
		t.appendChild(text);
		t.appendChild(btn);
		document.body.appendChild(t);
		return {
			set: function (msg) { text.textContent = msg; btn.hidden = true; },
			offer: function (msg, label, onPress) {
				text.textContent = msg;
				btn.textContent = label;
				btn.hidden = false;
				btn.onclick = function () { btn.hidden = true; btn.onclick = null; onPress(); };
				btn.focus();
			},
			done: function () { t.remove(); }
		};
	}

	function toDate(s) {
		var d = s ? new Date((s + '').replace(' ', 'T') + 'Z') : new Date();
		return isNaN(d) ? new Date() : d;
	}

	function toggleStar(it, btn) {
		api.post('reaction_toggle', { entity_type: 'file', entity_id: it.id, reaction_type: 'like' })
			.then(function (r) {
				it.starred = (r.action === 'reacted');
				btn.classList.toggle('off', !it.starred);
				if (state.view === 'starred' && !it.starred) load();
			})
			.catch(function (e) { toast(e.message || 'Could not update star.', e); });
	}

	// ---- context menu ------------------------------------------------------
	function openMenu(e, it) {
		var opts = [];
		if (state.view === 'trash') {
			opts.push(['Restore', function () { doRestore(it); }]);
			opts.push(['Delete forever', function () { confirmDelete(it); }, true]);
		} else if (state.view === 'source') {
			// Another feature's file: Drive can show it and hand it over, nothing more.
			if (previewKind(it)) opts.push(['Preview', function () { openPreview(it); }]);
			opts.push(['Download', function () { downloadItem(it); }]);
		} else {
			// What can open it, above Download. One that cannot right now shows
			// greyed, with its reason underneath.
			(it.open_with || []).forEach(function (op) {
				if (op.url) opts.push([op.label, function () { window.location.href = op.url; }]);
				else opts.push([op.label, null, false, op.explain]);
			});
			if (!openerOf(it) && textEditorOf(it)) opts.push(['Edit', function () { openTextEditor(it); }]);
			if (previewKind(it)) opts.push(['Preview', function () { openPreview(it); }]);
			if (it.entity_type === 'file') opts.push(['Download', function () { downloadItem(it); }]);
			if (it.entity_type === 'folder') opts.push(['Download as zip', function () { downloadFolder(it); }]);
			opts.push(['Rename', function () { openRename(it); }]);
			opts.push(['Move to…', function () { openMove(it); }]);
			if (it.entity_type === 'file') opts.push([it.starred ? 'Unstar' : 'Star', function () { toggleStar(it, {classList:{toggle:function(){}}}); }]);
			// Protection belongs to a whole tree, so it is offered on top-level
			// folders only — and only between the two levels the server can
			// convert (a Fortress tree is the browser's to make, at creation).
			if (it.entity_type === 'folder' && it.owner_id === CFG.userId
				&& !it.parent_id && it.protection_level !== 'fortress') {
				opts.push(['Protection…', function () { openProtection(it); }]);
			}
			if (it.owner_id === CFG.userId) opts.push(['Share', function () { openShare(it); }]);
			if (it.entity_type === 'file') opts.push(['Version history', function () { openVersions(it); }]);
			opts.push(['Delete', function () { doTrash(it); }, true]);
		}
		showMenu(e.clientX, e.clientY, opts);
	}

	// opts: [label, onPick, danger, explain]; an entry with no onPick is shown
	// greyed with its explanation underneath.
	function showMenu(x, y, opts) {
		var menu = $('drvMenu');
		menu.innerHTML = '';
		opts.forEach(function (o) {
			var b = el('button', o[2] ? 'danger' : '', o[0]);
			b.type = 'button';
			if (o[1]) {
				b.onclick = function () { hideMenu(); o[1](); };
			} else {
				b.disabled = true;
				b.className = 'drv-menu-off';
				if (o[3]) b.appendChild(el('span', 'drv-menu-why', o[3]));
			}
			menu.appendChild(b);
		});
		menu.hidden = false;
		var r = menu.getBoundingClientRect();
		if (x + r.width > window.innerWidth) x = window.innerWidth - r.width - 8;
		if (y + r.height > window.innerHeight) y = window.innerHeight - r.height - 8;
		menu.style.left = (x + window.scrollX) + 'px';
		menu.style.top = (y + window.scrollY) + 'px';
	}
	function hideMenu() { $('drvMenu').hidden = true; }

	// ---- mutations ---------------------------------------------------------
	function doTrash(it) {
		api.post('drive_trash', { entity_type: it.entity_type, entity_id: it.id })
			.then(load).catch(function (e) { toast(e.message || 'Delete failed.', e); });
	}
	function doRestore(it) {
		var body = { entity_type: it.entity_type, entity_id: it.id };
		api.post('drive_restore', body)
			.catch(function (err) {
				// A Fortress folder restored to the top of the Drive changes who
				// reads its files: their keys go with it, as on a move.
				if (!(err && err.data && err.data.reason === 'keys_needed')) throw err;
				return rekeyForMove(err.data.files || []).then(function (fileKeys) {
					body.file_keys = fileKeys;
					return api.post('drive_restore', body);
				});
			})
			.then(load).catch(function (e) { toast(e.message || 'Restore failed.', e); });
	}
	function confirmDelete(it) {
		api.post('drive_delete_forever', { entity_type: it.entity_type, entity_id: it.id })
			.then(function (r) {
				var im = r.impact || { files: 0, folders: 0, bytes: 0 };
				$('drvConfirmBody').textContent = 'This permanently deletes ' + im.files + ' file(s) and ' + im.folders + ' folder(s) (' + humanBytes(im.bytes) + '). This cannot be undone.';
				var dlg = $('drvConfirmDialog');
				$('drvConfirmOk').onclick = function () {
					api.post('drive_delete_forever', { entity_type: it.entity_type, entity_id: it.id, confirm: true })
						.then(function () { dlg.close(); load(); })
						.catch(function (e) { toast(e.message || 'Delete failed.', e); });
				};
				dlg.showModal();
			})
			.catch(function (e) { toast(e.message || 'Delete failed.', e); });
	}

	// ---- dialogs -----------------------------------------------------------
	function dialogForm(dlg) { return dlg.querySelector('form'); }

	// Take over a FormWriter dialog form's submission. The form's
	// JoineryValidator owns the submit event and re-submits natively via
	// form.submit() when valid (a full-page POST) — so the handler must be
	// installed as its submitHandler, not as a second submit listener that the
	// native re-submit would navigate over. The listener path is the fallback
	// for a form without a validator.
	function interceptSubmit(form, handler) {
		if (!form) return;
		var wrapped = function (e) { if (e && e.preventDefault) e.preventDefault(); handler(e || { preventDefault: function () {} }); };
		var attach = function () {
			if (form.joineryValidator) {
				form.joineryValidator.submitHandler = function () { wrapped(null); };
			} else {
				form.addEventListener('submit', wrapped);
			}
		};
		// This script is deferred, so it runs before the FormWriter inline
		// scripts' DOMContentLoaded handlers create the validators — wait for
		// them, or the takeover would land on a form whose validator then
		// native-submits right past it.
		if (form.joineryValidator || document.readyState === 'complete') attach();
		else document.addEventListener('DOMContentLoaded', attach);
	}

	// The New button: in a folder, a menu of Folder, Text file and each creator
	// a plugin registered; elsewhere straight to the folder dialog.
	function onNewButton(e) {
		if (state.view !== 'mine') { openNewFolder(); return; }
		e.stopPropagation();
		var opts = [['Folder', openNewFolder], ['Text file', function () { openNewFile(TEXT_FILE); }]];
		state.createOptions.forEach(function (c) {
			if (c.action) opts.push([c.label, function () { openNewFile(c); }]);
			else opts.push([c.label, null, false, c.explain]);
		});
		var r = e.currentTarget.getBoundingClientRect();
		showMenu(r.left, r.bottom + 4, opts);
	}

	// Drive's own creator: an empty file, uploaded as any other is, then opened
	// to type in. A name the text editor would not open gets .txt.
	var TEXT_FILE = {
		label: 'Text file',
		make: async function (name) {
			if (!JoineryDocText.editorFor('', name)) name += '.txt';
			var made = (await sendNew(new File([], name), null)).file;
			$('drvNewFileDialog').close();
			load();
			made._name = name;
			made.text_editor = made.encrypted ? 'device' : JoineryDocText.editorFor('', name);
			openTextEditor(made);
		}
	};

	var newFileCreator = null, making = false;
	function openNewFile(creator) {
		newFileCreator = creator;
		$('drvNewFileTitle').textContent = 'New ' + creator.label.toLowerCase();
		$('drvNewFileName').value = '';
		$('drvNewFileDialog').showModal();
		setTimeout(function () { $('drvNewFileName').focus(); }, 30);
	}
	function submitNewFile(e) {
		e.preventDefault();
		var name = $('drvNewFileName').value.trim();
		if (!name || !newFileCreator) return;
		if (newFileCreator.make) {
			if (making) return;
			making = true;
			newFileCreator.make(name)
				.catch(function (err) { toast(err.message || 'Could not create the file.', err); })
				.then(function () { making = false; });
			return;
		}
		var body = { name: name };
		var params = newFileCreator.params || {};
		Object.keys(params).forEach(function (k) { body[k] = params[k]; });
		if (state.view === 'mine' && state.folderId) body.folder_id = state.folderId;
		api.post(newFileCreator.action, body)
			.then(function (r) {
				$('drvNewFileDialog').close();
				if (r && r.url) window.location.href = r.url; else load();
			})
			.catch(function (err) { toast(err.message || 'Could not create the file.', err); });
	}

	function openNewFolder() {
		var dlg = $('drvNewFolderDialog');
		$('drvNewFolderName').value = '';
		// A protected tree is a top-level tree, so the level is chosen once, at
		// the root. Inside any folder the new subfolder inherits its parent's
		// level and there is nothing to ask (the server refuses anything else).
		var wrap = $('drvNewFolderLevelWrap');
		var atRoot = (state.view === 'mine' && !state.folderId);
		if (wrap) wrap.hidden = !atRoot;
		if (atRoot) {
			var std = document.querySelector('input[name="drv_new_folder_level"][value="standard"]');
			if (std) std.checked = true;
		}
		dlg.showModal();
		setTimeout(function () { $('drvNewFolderName').focus(); }, 30);
	}
	function newFolderLevel() {
		var picked = document.querySelector('input[name="drv_new_folder_level"]:checked');
		return picked ? picked.value : 'standard';
	}
	function submitNewFolder(e) {
		e.preventDefault();
		var name = $('drvNewFolderName').value.trim();
		if (!name) return;
		var body = { name: name };
		var inFolder = (state.view === 'mine' && state.folderId);
		if (inFolder) body.parent_id = state.folderId;
		// Only the root offers a choice; elsewhere the server inherits it.
		body.protection_level = inFolder ? (state.folderLevel || 'standard') : newFolderLevel();
		var proceed = function () {
			api.post('drive_folder_create', body)
				.then(function () { $('drvNewFolderDialog').close(); load(); })
				.catch(function (e) { toast(e.message || 'Could not create folder.', e); });
		};
		// Fortress needs the Drive vault this browser holds (set up here if it is
		// not yet). Private seals to the server-custody vault instead, which the
		// server checks for itself and names in its refusal.
		if (body.protection_level === 'fortress') {
			ensureUnlocked().then(proceed).catch(function (e) {
				if (!/cancel/i.test((e && e.message) || '')) toast(e.message || 'Vault unlock needed.', e);
			});
		} else {
			proceed();
		}
	}

	// ---- protection level --------------------------------------------------
	// Changing a folder's level is two steps on purpose: the promise changes at
	// once (everything uploaded from here on lands at the new level), and the
	// files already inside are converted afterwards, in bounded batches, with a
	// progress row that says where it is. The batch loop is the shared one every
	// converge-afterwards change uses (assets/js/ceremony-batch.js).
	var protectionTarget = null;
	// Whether the owner has already been shown, and accepted, what going Private
	// will end. It lives with the DIALOG, not with a request body: the server
	// answers `needs_confirmation` to the first Apply and the owner's answer is
	// the SECOND Apply, which builds a fresh request. Anything recorded on the
	// first request's body is gone by then.
	var protectionConfirmed = false;
	function openProtection(it) {
		protectionTarget = it;
		protectionConfirmed = false;
		var dlg = $('drvProtectionDialog');
		if (!dlg) return;
		$('drvProtectionFolder').textContent = it.name;
		var current = it.protection_level || 'standard';
		var picked = document.querySelector('input[name="drv_protection_level"][value="' + current + '"]');
		if (picked) picked.checked = true;
		$('drvProtectionProgress').hidden = true;
		$('drvProtectionWarning').hidden = true;
		$('drvProtectionApply').disabled = false;
		dlg.showModal();
	}

	function submitProtection(e) {
		e.preventDefault();
		if (!protectionTarget) return;
		var picked = document.querySelector('input[name="drv_protection_level"]:checked');
		var target = picked ? picked.value : 'standard';
		// The level it already has still goes to the server: a conversion that
		// stopped part-way comes back as `remaining` and resumes here.

		var body = { folder_id: protectionTarget.id, protection_level: target };
		if (protectionConfirmed) body.confirm_revoke_sharing = true;

		$('drvProtectionApply').disabled = true;
		withStepUp(function () { return api.post('drive_level_change', body); }).then(function (d) {
			// The server reports what going Private will end before it ends it.
			if (d && d.needs_confirmation) {
				var warn = $('drvProtectionWarning');
				warn.textContent = (d.blockers || []).map(function (b) { return b.label; }).join(' · ')
					+ ' — apply again to continue.';
				warn.hidden = false;
				$('drvProtectionApply').disabled = false;
				protectionConfirmed = true;
				return;
			}
			if (d && d.unchanged && !d.remaining) { $('drvProtectionDialog').close(); return; }
			startProtectionBatch(protectionTarget.id, d && d.remaining ? d.remaining : 0, target);
		}).catch(function (err) {
			var warn = $('drvProtectionWarning');
			warn.textContent = err.message || 'Could not change the protection level.';
			warn.hidden = false;
			$('drvProtectionApply').disabled = false;
		});
	}

	// A level change asks the owner to confirm it is them (requires_stepup):
	// confirm with a passkey and apply again, or, without one, go through the
	// confirmation page and come back here.
	function withStepUp(call) {
		var back = location.pathname + location.search;
		if (window.JoineryPasskeys && window.JoineryPasskeys.withStepUp) {
			return window.JoineryPasskeys.withStepUp(call, back);
		}
		return call().catch(function (e) {
			if (!(e && e.data && e.data.requires_stepup)) throw e;
			window.location = '/profile/verify-stepup?return=' + encodeURIComponent(back);
			return new Promise(function () {});
		});
	}

	function startProtectionBatch(folderId, remaining, target) {
		var box = $('drvProtectionProgress');
		box.hidden = false;
		var verb = (target === 'private') ? 'Sealing' : 'Opening';
		box.setAttribute('data-ceremony-batch', JSON.stringify({
			action: 'drive_level_batch',
			payload: { folder_id: folderId },
			remaining: remaining,
			doneKey: 'converted',
			labels: {
				working: verb + ' files — {remaining} to go…',
				done: '{total} file{s:total} converted',
				none: 'No files needed converting',
				stuck: '{remaining} file{s:remaining} could not be converted — they keep their old protection.',
				paused: 'Paused — it carries on while your vault is unlocked, or apply again here.'
			}
		}));
		delete box.dataset.ceremonyStarted;
		box.addEventListener('ceremony:done', function () {
			setTimeout(function () { $('drvProtectionDialog').close(); load(); }, 1200);
		}, { once: true });
		if (window.JoineryCeremonyBatch) JoineryCeremonyBatch.run(box);
	}

	var renameTarget = null;
	function openRename(it) {
		renameTarget = it;
		// An encrypted file's real name is the decrypted metadata name, not the
		// opaque fil_title.
		$('drvRenameName').value = (it.entity_type === 'file' && it.encrypted) ? (it._name || '') : it.name;
		$('drvRenameDialog').showModal();
		setTimeout(function () { $('drvRenameName').select(); }, 30);
	}
	function submitRename(e) {
		e.preventDefault();
		if (!renameTarget) return;
		var name = $('drvRenameName').value.trim();
		if (!name) return;
		var it = renameTarget;
		var post;
		if (it.entity_type === 'file' && it.encrypted) {
			// The name lives INSIDE the encrypted metadata: decrypt, swap the
			// name, re-encrypt with the same file key, submit the opaque blob —
			// the plaintext name never reaches the server (which refuses one).
			post = fileKeyFor(it).then(function (entry) {
				entry.meta.name = name; // cache mutates too, so listings show it
				return DC.encryptMetadata(entry.meta, entry.fkKey);
			}).then(function (blob) {
				return api.post('drive_rename', { entity_type: 'file', entity_id: it.id, encrypted_metadata: blob });
			});
		} else {
			post = api.post('drive_rename', { entity_type: it.entity_type, entity_id: it.id, name: name });
		}
		post.then(function () { $('drvRenameDialog').close(); load(); })
			.catch(function (e) { toast(e.message || 'Rename failed.', e); });
	}

	var moveTarget = null;
	function openMove(it) {
		moveTarget = it;
		var sel = $('drvMoveParent');
		sel.innerHTML = '<option value="0">My Drive (root)</option>';
		api.post('drive_list', { view: 'folders' }).then(function (r) {
			(r.folders || []).forEach(function (f) {
				if (it.entity_type === 'folder' && f.id === it.id) return; // can't move into self
				var o = document.createElement('option');
				o.value = f.id; o.textContent = f.path;
				sel.appendChild(o);
			});
			$('drvMoveDialog').showModal();
		}).catch(function (e) { toast(e.message || 'Could not load folders.', e); });
	}
	function submitMove(e) {
		e.preventDefault();
		if (!moveTarget) return;
		var pid = parseInt($('drvMoveParent').value, 10) || 0;
		var body = { entity_type: moveTarget.entity_type, entity_id: moveTarget.id, parent_id: pid };
		api.post('drive_move', body)
			.catch(function (err) {
				// A Fortress move that changes who can read its files carries
				// their keys: the refusal names each file, this browser's own
				// wrapped key for it and the readers to wrap it to. Wrapped and
				// sent once; the move and the keys then land together.
				if (!(err && err.data && err.data.reason === 'keys_needed')) throw err;
				return rekeyForMove(err.data.files || []).then(function (fileKeys) {
					body.file_keys = fileKeys;
					return api.post('drive_move', body);
				});
			})
			.then(function () { $('drvMoveDialog').close(); load(); })
			.catch(function (e) { toast(e.message || 'Move failed.', e); });
	}

	// Wrap each named file's key to each of its new readers:
	// { file_id: { user_id: wrapped_file_key } }.
	async function rekeyForMove(files) {
		var session = await ensureUnlocked();
		var fileKeys = {};
		var withoutKey = 0;
		for (var i = 0; i < files.length; i++) {
			var f = files[i];
			if (!f.wrapped_file_key) { withoutKey++; continue; }
			var fkBytes = await session.openSealed(f.wrapped_file_key);
			var perUser = {};
			for (var j = 0; j < (f.readers || []).length; j++) {
				var r = f.readers[j];
				perUser[r.user_id] = await DC.wrapFileKeyTo(fkBytes, r.public_key);
			}
			fileKeys[f.file_id] = perUser;
		}
		if (withoutKey) {
			throw new Error('You do not hold the key for ' + withoutKey + ' of these encrypted files, so they cannot go where other people read them.');
		}
		return fileKeys;
	}

	// ---- sharing -----------------------------------------------------------
	var shareTarget = null;
	var shareGrants = []; // current [{user_id, email, name, role}]

	// The name a person sees for an item. An encrypted file's stored name is a
	// placeholder: its real one is decrypted into _name (decryptVisible()).
	function shownName(it) {
		return (it.entity_type === 'file' && it.encrypted) ? (it._name || 'Encrypted file') : it.name;
	}

	function openShare(it) {
		shareTarget = it;
		$('drvShareTitle').textContent = 'Share "' + shownName(it) + '"';
		$('drvNewLink').hidden = true; $('drvNewLink').innerHTML = '';
		$('drvShareDialog').showModal();
		loadShares();
	}

	function loadShares() {
		// Returned so syncGrants can await the refreshed shareGrants before the
		// key-grant sync reads it — syncing the stale list would skip new
		// grantees' keys and silently re-write removed users' (no revocation).
		return api.post('drive_shares', { entity_type: shareTarget.entity_type, entity_id: shareTarget.id })
			.then(function (r) {
				shareGrants = r.grants || [];
				renderGrants();
				renderLinks(r.links || []);
				// Public links can't carry an encrypted folder's many keys, so the
				// section is hidden for encrypted folders (files are fine — one key
				// rides the URL fragment).
				var noFolderLink = shareTarget.encrypted && shareTarget.entity_type === 'folder';
				$('drvShareLinksSection').hidden = !r.share_links_enabled || noFolderLink;
			})
			.catch(function (e) { toast(e.message || 'Could not load sharing.', e); });
	}

	function grantMap(extra) {
		var m = {};
		shareGrants.forEach(function (g) { m[g.user_id] = g.role; });
		if (extra) { for (var k in extra) m[k] = extra[k]; }
		return m;
	}
	function syncGrants(map) {
		return api.post('drive_share_sync', { entity_type: shareTarget.entity_type, entity_id: shareTarget.id, grants: map })
			.then(function (r) {
				// A number comes back only for someone no longer shared with (another
				// window took them off); the server adds a new person by email alone.
				// One notice: a second drawn at the same spot would hide the first.
				var skipped = (r && r.skipped) || [];
				var gone = skipped.filter(function (k) { return /^\d+$/.test(String(k)); });
				var unknown = skipped.filter(function (k) { return !/^\d+$/.test(String(k)); });
				var said = [];
				if (unknown.length) {
					said.push('No member found for: ' + unknown.join(', ') + '.');
				}
				if (gone.length) {
					said.push('Someone on this list was taken off it elsewhere, so they were not added back. Add them again by email.');
				}
				if (said.length) {
					toast(said.join(' '));
				}
				return loadShares();
			})
			.then(function () {
				// For an encrypted entity, keep the key grants aligned with access:
				// re-wrap the file key(s) to exactly the current set of grantees.
				if (shareTarget.encrypted) { return syncEncryptedKeys(); }
			})
			.catch(function (e) { toast(e.message || 'Update failed.', e); });
	}

	// Re-wrap encrypted file keys to everyone who reads each file now (a file,
	// or every encrypted file under a shared folder). The server names each
	// file's readers -- grants above this folder and on files inside it
	// included, not only this dialog's grantees -- with this browser's own
	// wrapped key; the browser unwraps each file key once and seals it to each.
	async function syncEncryptedKeys() {
		try {
			var session = await ensureUnlocked();
			var plan = await api.post('drive_public_keys', { entity_type: shareTarget.entity_type, entity_id: shareTarget.id });
			if (plan.without_vault) toast('Some people who can open these files have no Drive vault yet and can\'t open encrypted files.');
			var fileKeys = {};
			var files = plan.files || [];
			var withoutKey = 0;
			for (var i = 0; i < files.length; i++) {
				var f = files[i];
				if (!f.wrapped_file_key) { withoutKey++; continue; }
				var fkBytes = await session.openSealed(f.wrapped_file_key);
				var perUser = {};
				for (var j = 0; j < f.readers.length; j++) {
					perUser[f.readers[j].user_id] = await DC.wrapFileKeyTo(fkBytes, f.readers[j].public_key);
				}
				fileKeys[f.file_id] = perUser; // the owner's own key is never rewritten
			}
			if (Object.keys(fileKeys).length) {
				await api.post('drive_key_grants_sync', { file_keys: fileKeys });
			}
			if (withoutKey) toast(withoutKey + ' encrypted file(s) here you hold no key for were left as they are.');
		} catch (e) { toast(e.message || 'Could not update encrypted access.', e); }
	}

	function renderGrants() {
		var box = $('drvShareGrants');
		box.innerHTML = '';
		if (!shareGrants.length) { box.appendChild(el('div', 'drv-share-empty', 'Not shared with anyone yet.')); return; }
		shareGrants.forEach(function (g) {
			var row = el('div', 'drv-share-row');
			row.appendChild(el('span', '', (g.name && g.name.trim()) ? (g.name + ' (' + g.email + ')') : g.email));
			var right = el('span');
			var sel = document.createElement('select');
			['viewer', 'editor'].forEach(function (r) { var o = document.createElement('option'); o.value = r; o.textContent = r.charAt(0).toUpperCase() + r.slice(1); if (r === g.role) o.selected = true; sel.appendChild(o); });
			sel.onchange = function () { var m = grantMap(); m[g.user_id] = sel.value; syncGrants(m); };
			right.appendChild(sel);
			var rm = el('button', 'drv-link-del', 'Remove');
			rm.type = 'button';
			rm.onclick = function () { var m = grantMap(); delete m[g.user_id]; syncGrants(m); };
			right.appendChild(rm);
			row.appendChild(right);
			box.appendChild(row);
		});
	}

	function renderLinks(links) {
		var box = $('drvShareLinks');
		box.innerHTML = '';
		var live = links.filter(function (l) { return l.live; });
		if (!live.length) { box.appendChild(el('div', 'drv-share-empty', 'No active links.')); return; }
		live.forEach(function (l) {
			var row = el('div', 'drv-share-row');
			row.appendChild(el('span', '', 'Active link · ' + l.access_count + ' view(s)' + (l.has_password ? ' · 🔒' : '') + (l.expires_time ? ' · expires ' + fmtDate(l.expires_time) : '')));
			var rm = el('button', 'drv-link-del', 'Revoke');
			rm.type = 'button';
			rm.onclick = function () { api.post('drive_link_revoke', { link_id: l.link_id }).then(loadShares).catch(function (e) { toast(e.message || 'Revoke failed.', e); }); };
			row.appendChild(rm);
			box.appendChild(row);
		});
	}

	function submitAddPerson(e) {
		e.preventDefault();
		var email = $('drvShareEmail').value.trim();
		if (!email) return;
		var role = $('drvShareRole').value || 'viewer';
		var extra = {}; extra[email] = role;
		$('drvShareEmail').value = '';
		syncGrants(grantMap(extra));
	}

	// Raw bytes -> base64url (no padding), for the URL fragment key.
	function bytesToB64url(bytes) {
		var bin = '';
		for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
		return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
	}

	function submitCreateLink(e) {
		e.preventDefault();
		var days = parseInt($('drvLinkExpires').value, 10) || 0;
		var pw = $('drvLinkPw').value;
		var body = { entity_type: shareTarget.entity_type, entity_id: shareTarget.id, expires_days: days };
		if (pw) body.password = pw;

		var mint = function (fragment) {
			api.post('drive_link_create', body).then(function (r) {
				$('drvLinkPw').value = '';
				var nl = $('drvNewLink');
				nl.hidden = false;
				nl.innerHTML = '<div>Link created — copy it now, it won\'t be shown again:</div>';
				var inp = document.createElement('input');
				inp.type = 'text'; inp.readOnly = true;
				inp.value = (r.url || r.path) + (fragment || '');
				inp.onclick = function () { inp.select(); };
				nl.appendChild(inp);
				loadShares();
			}).catch(function (e) { toast(e.message || 'Could not create link.', e); });
		};

		// For an encrypted file the link must carry the file key in its fragment
		// (never sent to the server). Unwrap our own key, encode it, append it.
		if (shareTarget.encrypted && shareTarget.entity_type === 'file') {
			ensureUnlocked().then(function (session) {
				return session.openSealed(shareTarget.wrapped_file_key);
			}).then(function (fkBytes) {
				mint('#' + bytesToB64url(fkBytes));
			}).catch(function (e) { toast(e.message || 'Could not prepare the encrypted link.', e); });
		} else {
			mint('');
		}
	}

	// ---- version history ---------------------------------------------------
	function openVersions(it) {
		$('drvVersionsTitle').textContent = 'Version history — ' + shownName(it);
		$('drvVersionsDialog').showModal();
		listVersions(it);
	}

	function listVersions(it) {
		var dlg = $('drvVersionsDialog');
		var body = $('drvVersionsBody');
		var owner = it.owner_id === CFG.userId;
		body.innerHTML = 'Loading…';
		api.post('drive_versions', { file_id: it.id }).then(function (r) {
			body.innerHTML = '';
			var head = el('div', 'drv-version-row');
			head.appendChild(el('span', 'drv-version-label', 'Current (' + humanBytes(it.size) + ')'));
			body.appendChild(head);
			if (!r.versions || !r.versions.length) {
				body.appendChild(el('div', 'drv-version-empty', 'No earlier versions.'));
				return;
			}
			r.versions.forEach(function (v) {
				var row = el('div', 'drv-version-row');
				var label = 'v' + v.version_number + ' · ' + humanBytes(v.size) + ' · ' + fmtDate(v.create_time);
				row.appendChild(el('span', 'drv-version-label', label));
				var actions = el('span', 'drv-version-actions');
				var b = el('button', 'btn btn-secondary', 'Restore');
				b.type = 'button';
				b.onclick = function () {
					api.post('drive_version_restore', { file_id: it.id, version_id: v.version_id })
						.then(function () { dlg.close(); load(); })
						.catch(function (e) { toast(e.message || 'Restore failed.', e); });
				};
				actions.appendChild(b);
				if (owner) {
					var d = el('button', 'btn btn-secondary', 'Delete');
					d.type = 'button';
					d.onclick = function () {
						confirmVersionDelete(it, { version_id: v.version_id },
							'This deletes version v' + v.version_number + ' (' + humanBytes(v.size) + ') for good.');
					};
					actions.appendChild(d);
				}
				row.appendChild(actions);
				body.appendChild(row);
			});
			if (owner) {
				var total = r.versions.reduce(function (n, v) { return n + (v.size || 0); }, 0);
				var all = el('button', 'btn btn-danger', 'Delete all old versions');
				all.type = 'button';
				all.onclick = function () {
					var n = r.versions.length;
					confirmVersionDelete(it, { all: true }, (n === 1
						? 'This deletes the one old version'
						: 'This deletes all ' + n + ' old versions') + ' (' + humanBytes(total) + ') for good.');
				};
				var foot = el('div', 'drv-version-row');
				foot.appendChild(all);
				body.appendChild(foot);
			}
		}).catch(function (e) { body.textContent = e.message || 'Could not load versions.'; });
	}

	// The owner deletes old versions: no trash, and those the file is shared
	// with can no longer restore them. The current content is not touched.
	function confirmVersionDelete(it, which, what) {
		var dlg = $('drvConfirmDialog');
		$('drvConfirmBody').textContent = what + ' It does not go to the trash, and nobody can restore it afterwards. The current content stays as it is.';
		$('drvConfirmOk').onclick = function () {
			api.post('drive_version_delete', Object.assign({ file_id: it.id }, which))
				.then(function () { dlg.close(); listVersions(it); load(); })
				.catch(function (e) { toast(e.message || 'Delete failed.', e); });
		};
		dlg.showModal();
	}

	// ---- upload (resumable chunk protocol, per-file progress) --------------
	function uploadFiles(files) {
		if (!files || !files.length) return;
		if (state.view === 'source') { toast('Switch to My Drive to upload.'); return; }
		Array.prototype.forEach.call(files, function (f) { uploadOne(f); });
	}

	async function uploadOne(file) {
		var uploads = $('drvUploads');
		var row = el('div', 'drv-upload-row');
		row.appendChild(el('span', 'drv-upload-name', file.name));
		var bar = el('div', 'drv-upload-bar'); var span = el('span'); bar.appendChild(span); row.appendChild(bar);
		var pct = el('span', 'drv-upload-pct', '0%'); row.appendChild(pct);
		uploads.appendChild(row);
		function progress(f) { var p = Math.round(f * 100); span.style.width = p + '%'; pct.textContent = p + '%'; }
		function fail(msg) { row.classList.add('error'); pct.textContent = msg || 'failed'; }
		function done() { row.classList.add('done'); span.style.width = '100%'; pct.textContent = 'done'; setTimeout(function () { row.remove(); }, 1500); load(); }

		if (CFG.maxFileBytes && file.size > CFG.maxFileBytes) { fail('too large'); return; }

		try {
			await sendNew(file, progress);
			done();
		} catch (e) {
			fail((e && e.message) ? e.message : 'failed');
		}
	}

	/** Put a new file in the folder shown, at the level that folder has: a promise of JoineryDriveUpload.send()'s answer. */
	async function sendNew(file, progress) {
		// Read once: the person may open another folder while this one's keys are fetched.
		var folderId = state.view === 'mine' ? state.folderId : 0;
		var encrypted = folderId && state.folderEncrypted;
		var body;          // upload body (Blob): ciphertext when encrypted, else the file
		var initBody = { size_bytes: file.size, mime_type: file.type || 'application/octet-stream' };
		var completeExtra = {};

		if (encrypted) {
			var session = await ensureUnlocked();
			var packed = await DC.encryptFile(file);
			// Seal the file key to the destination's FULL reader set — the
			// folder owner plus every grantee — so the file lands readable by
			// everyone who can already reach it (an uploader-only key would
			// permanently lock the owner out of a file in their own vault;
			// the server requires the owner's entry).
			var pk = await api.post('drive_public_keys', { folder_id: folderId });
			var wrappedKeys = {};
			var haveSelf = false, missingVault = 0;
			var readers = pk.keys || [];
			for (var ri = 0; ri < readers.length; ri++) {
				var rk = readers[ri];
				if (!rk.user_id) continue;
				if (!rk.public_key) { missingVault++; continue; }
				wrappedKeys[rk.user_id] = await DC.wrapFileKeyTo(packed.fkBytes, rk.public_key);
				if (rk.user_id === CFG.userId) haveSelf = true;
			}
			if (!haveSelf) wrappedKeys[CFG.userId] = await session.sealTo(packed.fkBytes);
			if (missingVault) toast('Some members of this folder have no Drive vault yet and can\'t open this file.');
			body = packed.blob;
			initBody.name = 'enc-' + packed.contentId;      // opaque; real name is in metadata
			initBody.size_bytes = body.size;                 // ciphertext size (billed)
			initBody.mime_type = 'application/octet-stream';
			completeExtra.encrypted_metadata = await DC.encryptMetadata(packed.meta, packed.fkKey);
			completeExtra.wrapped_file_keys = wrappedKeys;
			if (packed.thumbB64) completeExtra.encrypted_thumbnail = packed.thumbB64;
		} else {
			body = file;
			initBody.name = file.name;
			// Hash small/medium files client-side to enable the dedup short-circuit.
			var sha = file.size <= 64 * 1024 * 1024 ? await JoineryDriveUpload.sha256Hex(file) : null;
			if (sha) initBody.sha256 = sha;
		}
		if (folderId) initBody.folder_id = folderId;

		return JoineryDriveUpload.send(body, initBody, completeExtra, progress);
	}

	// ---- nav / view --------------------------------------------------------
	function setActiveNav(view) {
		var btns = document.querySelectorAll('#drvNav .drv-nav-item');
		Array.prototype.forEach.call(btns, function (b) { b.classList.toggle('active', b.dataset.view === view); });
	}
	function switchView(view, source, sourceLabel) {
		state.view = view; state.folderId = 0;
		state.source = (view === 'source') ? (source || null) : null;
		state.sourceLabel = (view === 'source') ? (sourceLabel || '') : '';
		setActiveNav(view);
		renderOtherSources();
		load();
	}
	function toggleViewMode() {
		state.viewMode = state.viewMode === 'grid' ? 'list' : 'grid';
		$('drvViewToggle').textContent = state.viewMode === 'grid' ? 'List' : 'Grid';
		renderItems();
	}

	var searchTimer = null;
	function onSearch() {
		clearTimeout(searchTimer);
		var q = $('drvSearch').value.trim();
		searchTimer = setTimeout(function () {
			if (!q) { load(); return; }
			// Inside a source view the search stays in that source; elsewhere it
			// spans the member's Drive files and what is shared with them.
			var body = { search: q };
			if (state.view === 'source') { body.view = 'source'; body.source = state.source; }
			api.post('drive_list', body).then(render).catch(function (e) { toast(e.message || 'Search failed.', e); });
		}, 300);
	}

	// ---- wiring ------------------------------------------------------------
	function wire() {
		document.querySelectorAll('#drvNav .drv-nav-item').forEach(function (b) {
			b.onclick = function () { switchView(b.dataset.view); };
		});
		$('drvNewFolderBtn').onclick = onNewButton;
		$('drvUploadBtn').onclick = function () { $('drvFileInput').click(); };
		$('drvFileInput').onchange = function () { uploadFiles(this.files); this.value = ''; };
		$('drvViewToggle').onclick = toggleViewMode;
		$('drvSearch').oninput = onSearch;

		interceptSubmit(dialogForm($('drvNewFolderDialog')), submitNewFolder);
		interceptSubmit(dialogForm($('drvNewFileDialog')), submitNewFile);
		interceptSubmit(dialogForm($('drvRenameDialog')), submitRename);
		interceptSubmit(dialogForm($('drvMoveDialog')), submitMove);
		interceptSubmit(dialogForm($('drvProtectionDialog')), submitProtection);
		interceptSubmit($('drvShareEmail').closest('form'), submitAddPerson);
		interceptSubmit($('drvLinkExpires').closest('form'), submitCreateLink);
		document.querySelectorAll('.drv-dialog [data-close]').forEach(function (b) {
			b.onclick = function () { b.closest('dialog').close(); };
		});

		// drag & drop
		var dz = $('drvDropzone');
		['dragenter', 'dragover'].forEach(function (ev) {
			dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('dragover'); });
		});
		['dragleave', 'drop'].forEach(function (ev) {
			dz.addEventListener(ev, function (e) { e.preventDefault(); if (ev === 'drop' || e.target === dz) dz.classList.remove('dragover'); });
		});
		dz.addEventListener('drop', function (e) {
			if (e.dataTransfer && e.dataTransfer.files) uploadFiles(e.dataTransfer.files);
		});

		document.addEventListener('click', function (e) {
			if (!$('drvMenu').contains(e.target)) hideMenu();
		});
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hideMenu(); });
	}

	function init() {
		if (!api) { console.error('joineryApi missing'); return; }
		wire();
		if (window.JoinerySealed) JoinerySealed.onLock(SCOPE, wipeDecrypted);
		if (INITIAL && INITIAL.items) {
			render(INITIAL);
		} else {
			load();
		}
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
	else init();
})();
