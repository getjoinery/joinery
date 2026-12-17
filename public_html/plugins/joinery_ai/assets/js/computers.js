/**
 * Your Computers (plugins/joinery_ai/views/admin/computers.php): approving a
 * computer that asked to pair.
 *
 * The pairing form is a popup: Pair a computer opens it, and so does arriving
 * with a code.
 *
 * The Joinery Local AI app opens this page with ?code=. The page shows what is
 * asking (joinery_ai/ai_host_link_info), and Pair this computer approves it
 * (joinery_ai/ai_host_link_approve). An approval asks for a fresh confirmation
 * that it is the admin; the server says so (requires_stepup) and the page goes
 * through the shared confirmation and back here with the code kept, where the
 * pairing the admin already pressed for goes ahead. What says so is a note in
 * this tab's sessionStorage, never the address: a link cannot ask this page to
 * approve a code.
 *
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
	/** sessionStorage: the code whose pairing waits on the confirmation step. */
	var PENDING = 'aih-pairing-after-confirm';

	function alertBox(message, kind) {
		var box = $('aihAlert');
		if (!box) { return; }
		box.className = 'jy-alert jy-alert-' + (kind || 'info');
		box.textContent = message;
		box.hidden = !message;
	}

	function field(name) { return document.querySelector('#aih_pair [name="' + name + '"], form [name="' + name + '"]'); }
	function code() { var f = field('code'); return f ? (f.value || '').trim() : ''; }

	function lockForm() {
		document.querySelectorAll('form [name="code"], form [name="name"], form button').forEach(function (el) {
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
			window.location = '/admin/joinery_ai/computers?paired=' + encodeURIComponent(res.name || '');
		} catch (e) {
			if (e && e.data && e.data.requires_stepup) {
				// The name typed so far comes back with the code, and the
				// pairing goes ahead on return.
				try { sessionStorage.setItem(PENDING, code()); } catch (ignore) {}
				var back = '/admin/joinery_ai/computers?code=' + encodeURIComponent(code())
					+ (name && name.value ? '&name=' + encodeURIComponent(name.value.trim()) : '');
				window.location = '/profile/verify-stepup?return=' + encodeURIComponent(back);
				return;
			}
			alertBox((e && e.message) || 'The computer could not be paired.', 'danger');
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

	/** The form, in the kit popup. */
	function openForm() {
		var box = $('aihPairBox');
		if (!box || !window.JoineryModal) { return; }
		box.hidden = false;
		// The popup's own row carries the actions, so they stay on screen
		// however short the window; the form's copies are put away (its submit
		// button stays in the form, so Enter still pairs).
		var form = box.querySelector('form');
		box.querySelectorAll('form button').forEach(function (b) { b.hidden = true; });
		JoineryModal.open(box, { buttons: [
			{ label: 'Close', style: 'secondary' },
			{ label: 'Not mine, refuse', style: 'secondary', close: false, onClick: function () { deny(); } },
			{ label: 'Pair this computer', style: 'primary', close: false, onClick: function () {
				if (form && form.requestSubmit) { form.requestSubmit(); } else { approve(); }
			} }
		] });
		var f = field(code() ? 'name' : 'code');
		if (f) { f.focus(); }
	}

	function init() {
		var f = field('code');
		if (!f) { return; }
		if ($('aihPairOpen')) { $('aihPairOpen').onclick = openForm; }
		if (CFG.code) { openForm(); }
		f.addEventListener('change', resolve);
		interceptSubmit(f.closest('form'), approve);
		if ($('aihDeny')) { $('aihDeny').onclick = deny; }
		// Back from confirming a pairing this tab asked for: finish it. The
		// code is used up by that, so it is not also looked up.
		var pending = null;
		try { pending = sessionStorage.getItem(PENDING); sessionStorage.removeItem(PENDING); } catch (ignore) {}
		if (pending && pending === code()) { approve(); }
		else if (CFG.code) { resolve(); }
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
	else { init(); }
})();
