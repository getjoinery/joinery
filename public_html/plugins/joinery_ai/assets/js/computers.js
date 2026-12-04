/**
 * Your Computers (plugins/joinery_ai/views/admin/computers.php): approving a
 * computer that asked to pair.
 *
 * The Joinery Local AI app opens this page with ?code=. The page shows what is
 * asking (joinery_ai/ai_host_link_info), and Pair this computer approves it
 * (joinery_ai/ai_host_link_approve). An approval asks for a fresh confirmation
 * that it is the admin; the server says so (requires_stepup) and the page goes
 * through the shared confirmation and back here with the code kept.
 *
 * @version 1.0.1 - the name typed so far survives the confirmation step
 * @version 1.0.0
 */
(function () {
	'use strict';

	var CFG = (window.joineryPageData && joineryPageData('ai-computers-config')) || {};
	var api = window.joineryApi;
	var $ = function (id) { return document.getElementById(id); };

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
			alertBox(res.name + ' is paired. Go back to the app: it picks this up in a few seconds, '
				+ 'then downloads its model. This page lists it once it checks in.', 'success');
			lockForm();
		} catch (e) {
			if (e && e.data && e.data.requires_stepup) {
				// The name typed so far comes back with the code.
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

	function init() {
		var f = field('code');
		if (!f) { return; }
		f.addEventListener('change', resolve);
		interceptSubmit(f.closest('form'), approve);
		if ($('aihDeny')) { $('aihDeny').onclick = deny; }
		if (CFG.code) { resolve(); }
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
	else { init(); }
})();
