/**
 * Your Computers (plugins/joinery_ai/views/admin/computers.php): adding a
 * computer that runs AI, by the code its app shows, and one that uses it.
 *
 * Each form is a popup. Add a computer in the header of its list opens it, and
 * so does the address that button links to (?code, ?add).
 *
 * The Joinery Local AI app opens this page with ?code=. The page shows what is
 * asking (joinery_ai/ai_host_link_info), and Add this computer approves it
 * (joinery_ai/ai_host_link_approve). An approval asks for a fresh confirmation
 * that it is the admin; the server says so (requires_stepup) and the page goes
 * through the shared confirmation and back here with the code kept, where the
 * pairing the admin already pressed for goes ahead. What says so, and the name
 * typed so far, is a note in this tab's sessionStorage, never the address: a
 * link cannot ask this page to approve a code, nor say what to call the
 * computer.
 *
 * Adding one that uses AI makes the address a program on that computer is given: an app
 * password (app_password_create) in the site's address for it. It is shown in
 * the popup once and kept nowhere. The confirmation goes as above, the name
 * kept in the note.
 *
 * @version 1.1.2 - a name typed so far is kept in the tab, never in the address
 * @version 1.1.1 - the buttons are links in the table headers; a person reads add, never pair
 * @version 1.1.0 - Add a computer
 * @version 1.0.3 - the form is a popup (JoineryModal) behind Pair a computer; arriving with a code opens it
 * @version 1.0.2 - coming back from the confirmation finishes the pairing without a second press; a pairing ends on the list, with the computer in it
 * @version 1.0.1 - the name typed so far survives the confirmation step
 * @version 1.0.0
 */
(function () {
	'use strict';

	var CFG = (window.joineryPageData && joineryPageData('ai-computers-config')) || {};
	var api = window.joineryApi;
	var $ = function (id) { return document.getElementById(id); };
	/** sessionStorage: the code whose pairing waits on the confirmation step, and the name typed for it. */
	var PENDING = 'aih-pairing-after-confirm';
	var PENDING_NAME = 'aih-pairing-name';
	/** sessionStorage: the name of the computer whose adding waits on it. */
	var ADDING = 'aih-adding-after-confirm';

	function note(key, value) { try { sessionStorage.setItem(key, value); } catch (ignore) {} }
	function takeNote(key) {
		try { var v = sessionStorage.getItem(key); sessionStorage.removeItem(key); return v; } catch (ignore) { return null; }
	}

	function alertBox(message, kind, id) {
		var box = $(id || 'aihAlert');
		if (!box) { return; }
		box.className = 'jy-alert jy-alert-' + (kind || 'info');
		box.textContent = message;
		box.hidden = !message;
	}

	function field(name) { return document.querySelector('#aih_pair [name="' + name + '"], form [name="' + name + '"]'); }
	function code() { var f = field('code'); return f ? (f.value || '').trim() : ''; }

	function lockForm() {
		$('aihPairBox').querySelectorAll('input, button').forEach(function (el) {
			el.disabled = true;
		});
		if ($('aihDeny')) { $('aihDeny').disabled = true; }
	}

	async function resolve() {
		$('aihDetails').hidden = true;
		if (code().length < 8) { return; }
		try {
			var info = await api.post('joinery_ai/ai_host_link_info', { code: code() });
			$('aihName').textContent = info.name || '';
			$('aihIp').textContent = info.request_ip || 'unknown address';
			$('aihDetails').hidden = false;
			var name = field('name');
			if (name && !name.value) { name.placeholder = info.name || ''; }
			alertBox('');
		} catch (e) {
			alertBox((e && e.message) || 'That code could not be checked.', 'danger');
		}
	}

	async function approve() {
		if (!code()) { alertBox('Enter the code the app shows.', 'danger'); return; }
		var name = field('name');
		try {
			var res = await api.post('joinery_ai/ai_host_link_approve', {
				code: code(),
				name: name ? (name.value || '').trim() : ''
			});
			lockForm();
			// On to the list, which now has the computer in it.
			window.location = '/admin/joinery_ai/computers?added=' + encodeURIComponent(res.host_id);
		} catch (e) {
			if (e && e.data && e.data.requires_stepup) {
				// The pairing goes ahead on return, with the name typed so far.
				note(PENDING, code());
				note(PENDING_NAME, name ? name.value.trim() : '');
				var back = '/admin/joinery_ai/computers?code=' + encodeURIComponent(code());
				window.location = '/profile/verify-stepup?return=' + encodeURIComponent(back);
				return;
			}
			alertBox((e && e.message) || 'The computer could not be added.', 'danger');
		}
	}

	async function deny() {
		if (!code()) { alertBox('Enter the code the app shows.', 'danger'); return; }
		try {
			await api.post('joinery_ai/ai_host_link_deny', { code: code() });
			alertBox('Refused. The app has been told no.', 'success');
			lockForm();
		} catch (e) {
			alertBox((e && e.message) || 'That could not be refused.', 'danger');
		}
	}

	/**
	 * Take the form's one validated submission. A FormWriter form re-submits
	 * natively after validating, so a plain submit listener would run twice
	 * (the second approval finding the code already used).
	 */
	function interceptSubmit(form, handler) {
		if (!form) { return; }
		var wrapped = function (e) { if (e && e.preventDefault) { e.preventDefault(); } handler(); };
		var attach = function () {
			if (form.joineryValidator) {
				form.joineryValidator.submitHandler = function () { wrapped(null); };
			} else {
				form.addEventListener('submit', wrapped);
			}
		};
		if (form.joineryValidator || document.readyState === 'complete') { attach(); }
		else { document.addEventListener('DOMContentLoaded', attach); }
	}

	/** A header button opens its popup here; in a new tab, its address does. */
	function onHeaderButton(query, open) {
		document.querySelectorAll('a[href="/admin/joinery_ai/computers?' + query + '"]').forEach(function (a) {
			a.addEventListener('click', function (e) {
				if (e.ctrlKey || e.metaKey || e.shiftKey) { return; }
				e.preventDefault();
				open();
			});
		});
	}

	/** The form, in the kit popup. */
	function openForm() {
		var box = $('aihPairBox');
		if (!box || !window.JoineryModal) { return; }
		box.hidden = false;
		// The popup's own row carries the actions, so they stay on screen
		// however short the window; the form's copies are put away (its submit
		// button stays in the form, so Enter still works).
		var form = box.querySelector('form');
		box.querySelectorAll('form button').forEach(function (b) { b.hidden = true; });
		JoineryModal.open(box, { buttons: [
			{ label: 'Close', style: 'secondary' },
			{ label: 'Not mine, refuse', style: 'secondary', close: false, onClick: function () { deny(); } },
			{ label: 'Add this computer', style: 'primary', close: false, onClick: function () {
				if (form && form.requestSubmit) { form.requestSubmit(); } else { approve(); }
			} }
		] });
		var f = field(code() ? 'name' : 'code');
		if (f) { f.focus(); }
	}

	// ---- adding a computer that uses the AI ----------------------------------

	function openAdd() {
		var box = $('aihAddBox');
		if (!box || !window.JoineryModal) { return; }
		box.hidden = false;
		alertBox('', 'info', 'aihAddAlert');
		var form = box.querySelector('form');
		box.querySelectorAll('form button').forEach(function (b) { b.hidden = true; });
		JoineryModal.open(box, { buttons: [
			{ label: 'Close', style: 'secondary' },
			{ label: 'Add this computer', style: 'primary', close: false, onClick: function () {
				if (form && form.requestSubmit) { form.requestSubmit(); } else { add(); }
			} }
		] });
		field('user_name').focus();
	}

	/** The address, in place of the form. The list has the computer in it once the popup is closed. */
	function showAddress(name, password) {
		var box = $('aihAddBox');
		$('aihAddForm').hidden = true;
		$('aihAddress').hidden = false;
		$('aihAddedName').textContent = name;
		var text = $('aihAddressText');
		text.value = CFG.address.replace('PASSWORD', password);
		text.onfocus = function () { text.select(); };
		// Closing is told a moment later, so what follows waits for it.
		var dialog = box.closest('dialog');
		dialog.addEventListener('close', function () { openAddress(box, text); }, { once: true });
		dialog.close();
	}

	function openAddress(box, text) {
		var popup = JoineryModal.open(box, { buttons: [
			{ label: 'Done', style: 'secondary' },
			{ label: 'Copy the address', style: 'primary', close: false, onClick: async function () {
				try {
					await navigator.clipboard.writeText(text.value);
				} catch (e) {
					text.select();
					alertBox('Press Ctrl+C (on a Mac: Command+C) to copy the address.', 'info', 'aihAddAlert');
					return;
				}
				alertBox('Copied.', 'success', 'aihAddAlert');
			} }
		] });
		popup.dialog.addEventListener('close', function () { window.location = '/admin/joinery_ai/computers'; }, { once: true });
	}

	var addingNow = false;
	async function add() {
		var name = (field('user_name').value || '').trim();
		if (!name) { alertBox('Give the computer a name.', 'danger', 'aihAddAlert'); return; }
		if (addingNow) { return; }
		addingNow = true;
		var call = function () { return api.post('app_password_create', { purpose: CFG.purpose, device_name: name }); };
		note(ADDING, name);
		try {
			var made = window.JoineryPasskeys
				? await window.JoineryPasskeys.withStepUp(call, '/admin/joinery_ai/computers?add')
				: await call();
			showAddress(made.device_name, made.password);
		} catch (e) {
			alertBox((e && e.message) || 'The computer could not be added.', 'danger', 'aihAddAlert');
		} finally {
			addingNow = false;
			takeNote(ADDING);
		}
	}

	function initAdd() {
		var f = field('user_name');
		if (!f) { return; }
		onHeaderButton('add', openAdd);
		interceptSubmit(f.closest('form'), add);
		var pending = takeNote(ADDING);
		if (CFG.add) { openAdd(); }
		if (CFG.add && pending) { f.value = pending; add(); }
	}

	function init() {
		initAdd();
		var f = field('code');
		if (!f) { return; }
		onHeaderButton('code', openForm);
		if (CFG.connect) { openForm(); }
		f.addEventListener('change', resolve);
		interceptSubmit(f.closest('form'), approve);
		if ($('aihDeny')) { $('aihDeny').onclick = deny; }
		// Back from confirming a pairing this tab asked for: finish it. The
		// code is used up by that, so it is not also looked up.
		var pending = takeNote(PENDING), named = takeNote(PENDING_NAME);
		if (pending && pending === code()) {
			if (named && field('name')) { field('name').value = named; }
			approve();
		}
		else if (CFG.code) { resolve(); }
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
	else { init(); }
})();
