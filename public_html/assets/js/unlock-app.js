/*
 * The page that lets a phone open its person's Private content (/unlock_app,
 * includes/AppUnlock.php). The Joinery app opens it in the phone's browser
 * sheet with a request in the address after the #. A passkey, or the
 * passphrase and a code, confirms it, and the answer is a link back to the app.
 *
 * Nobody is signed in here: the calls carry the request and nothing else.
 *
 * @version 1.0
 */
(function () {
	'use strict';

	var request = '';
	var offer = null;   // what app_unlock_options answered; its passkey challenge works once

	function el(id) { return document.getElementById(id); }
	function show(id, on) { el(id).hidden = !on; }
	function say(text) { el('unlock-app-status').textContent = text || ''; }

	function post(action, body) {
		return window.joineryApi.post(action, Object.assign({ request: request }, body || {}));
	}

	function options() { return post('app_unlock_options'); }

	// The server names the address; it can only be an app's (or Android's way of
	// naming one), never a web page or a script.
	function appAddress(url) {
		return typeof url === 'string' && /^(intent|[a-z][a-z0-9+-]*(\.[a-z0-9+-]+)+):\/\/unlocked\?/.test(url) ? url : null;
	}

	function done(answer) {
		var back = appAddress(answer && answer.return_url);
		if (!back) { say('This could not be finished. Go back to the app and try again.'); return; }
		show('unlock-app-ask', false);
		el('unlock-app-title').textContent = 'Done';
		say('Go back to the app to read your mail.');
		el('unlock-app-back-link').setAttribute('href', back);
		show('unlock-app-back', true);
		window.location.href = back;
	}

	// An ended request cannot be tried again here: the app starts a new one.
	function failed(e, fallback) {
		var reason = e && e.data && e.data.reason;
		if (reason === 'expired') {
			show('unlock-app-ask', false);
			el('unlock-app-title').textContent = 'This page has expired';
			say('Go back to the app and try again.');
			return;
		}
		say((e && e.message) || fallback);
	}

	async function withPasskey() {
		var btn = el('unlock-app-passkey-btn');
		btn.disabled = true;
		say('');
		try {
			var mine = offer || await options();
			offer = null;
			var derived = await JoineryPasskeys.derive(mine.options);
			say('One moment.');
			done(await post('app_unlock_confirm', { credential: derived.response }));
		} catch (e) {
			failed(e, 'The passkey was not used. Try again.');
		}
		btn.disabled = false;
	}

	async function withPassphrase(event) {
		event.preventDefault();
		var phrase = document.querySelector('#unlock-app-form [name="unlock_app_phrase"]').value;
		var code = document.querySelector('#unlock-app-form [name="unlock_app_code"]').value.trim();
		if (!phrase) { say('Enter your passphrase.'); return; }
		if (offer.needs_code && !code) { say('Enter the code from your authenticator app.'); return; }
		var btn = document.querySelector('#unlock-app-form [type="submit"]');
		btn.disabled = true;
		say('One moment.');
		try {
			var keks = await VaultKeyring.passphraseAccountKeks(offer.root.salt, offer.root.kdf_params, phrase);
			done(await post('app_unlock_confirm', { passphrase_kek: keks, totp_code: code }));
		} catch (e) {
			failed(e, 'That did not work. Try again.');
		}
		btn.disabled = false;
	}

	async function start() {
		request = (window.location.hash || '').replace(/^#/, '');
		if (!/^[0-9a-f]{64}$/.test(request)) {
			el('unlock-app-title').textContent = 'Nothing to set up';
			say('This page is opened by the Joinery app on your phone. Tap Set Up there.');
			return;
		}
		try {
			offer = await options();
		} catch (e) {
			el('unlock-app-title').textContent = 'Nothing to set up';
			failed(e, 'This page could not be loaded. Go back to the app and try again.');
			return;
		}
		el('unlock-app-title').textContent = 'Let this ' + offer.kind + ' open your Private content from now on?';
		if (offer.name) {
			el('unlock-app-name').textContent = 'It calls itself \u201c' + offer.name + '\u201d.';
			show('unlock-app-name', true);
		}
		if (offer.way === 'passkey') {
			if (!window.JoineryPasskeys || !JoineryPasskeys.isSupported()) {
				say('This browser cannot use a passkey.');
				return;
			}
			show('unlock-app-passkey', true);
			el('unlock-app-passkey-btn').addEventListener('click', withPasskey);
		} else {
			show('unlock-app-passphrase', true);
			show('unlock-app-code', !!offer.needs_code);
			el('unlock-app-form').addEventListener('submit', withPassphrase);
		}
		show('unlock-app-ask', true);
		say('');
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();
