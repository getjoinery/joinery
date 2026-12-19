/**
 * The DNS account recovery page (/password-reset-dns-check).
 *
 * The private link carries the account's address and the recovery's secret
 * after the '#', which a browser never sends to a server. This reads them and
 * puts them in the page's buttons, so they travel only in POST bodies. After
 * a POST the server hands them back in the buttons; the address bar is given
 * its '#' part again so the page can be reloaded or kept.
 */
(function () {
	'use strict';

	function fromHash() {
		var hash = (window.location.hash || '').replace(/^#/, '');
		var cut = hash.lastIndexOf(':');
		if (cut < 1) { return null; }
		var address, secret = hash.slice(cut + 1).toLowerCase();
		try { address = decodeURIComponent(hash.slice(0, cut)); } catch (e) { address = hash.slice(0, cut); }
		if (!/^[0-9a-f]{64}$/.test(secret) || address.indexOf('@') < 1) { return null; }
		return { address: address, secret: secret };
	}

	function each(selector, fn) {
		Array.prototype.forEach.call(document.querySelectorAll(selector), fn);
	}

	var forms = document.querySelectorAll('.js-dns-recovery-form');
	var posted = null;
	if (forms.length) {
		var a = forms[0].querySelector('input[name="address"]').value;
		var s = forms[0].querySelector('input[name="secret"]').value;
		if (a && s) { posted = { address: a, secret: s }; }
	}

	var held = posted || fromHash();
	if (!held) { return; }

	each('.js-dns-recovery-form', function (form) {
		form.querySelector('input[name="address"]').value = held.address;
		form.querySelector('input[name="secret"]').value = held.secret;
	});
	each('.js-dns-recovery-ready', function (el) { el.hidden = false; });
	each('.js-dns-recovery-missing', function (el) { el.hidden = true; });

	if (posted && window.history && window.history.replaceState) {
		window.history.replaceState(null, '', window.location.pathname + '#' + held.address + ':' + held.secret);
	}
})();
