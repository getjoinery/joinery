/**
 * JoineryPasskeys - vanilla WebAuthn helper wrapping navigator.credentials
 * create()/get(). Handles base64url conversion and PRF extension wiring so
 * page scripts only deal with plain JSON: fetch the server's options,
 * pass them to register()/authenticate()/derive(), then POST the returned
 * object back to the matching verify action.
 *
 * @version 1.14 - confirmForms(): asks again once the confirmation given has run out, waits longer for a
 *   person back from /profile/verify-stepup, takes data-stepup-when, and starts by itself on a page
 *   with a #form-stepup block
 * @version 1.13 - the refusal of a person who chose another way says so (anotherWay)
 * @version 1.12 - confirming(): names the passkeys and asks, for any ceremony; create() keeps a new passkey's root secret in the browser
 * @version 1.11 - stepUp() names the passkeys that can answer before the browser asks, until one has answered in this browser
 * @version 1.10 - a vault secret a key made without verifying its person is dropped at creation: unlock never gets that one
 * @version 1.9 - a dismissed prompt and a device that already has a passkey are said in plain words; the browser's
 *   error is the cause
 * @version 1.8 - confirmForms(): a form marked data-stepup is confirmed here before it posts, and
 *   remembered across a /profile/verify-stepup trip and submitted on return
 * @version 1.7 - stepUp() and withStepUp(): the one browser path for an API
 *   action that answers requires_stepup
 * @version 1.6 - derive() hands back a second PRF output apart and strips it from the response
 * @version 1.5
 * @changelog 1.5 - runFlow() reads the error message out of whatever envelope
 *   the failure arrived in (the API's error string, or an exception handler's
 *   {message, type} object), so a server fault alerts as words, never
 *   "[object Object]".
 * @changelog 1.4 - Registration responses forward authenticatorAttachment, one
 *   of the signals behind a credential's vault capability.
 * @changelog 1.3 - runFlow() merges extraBody into the verify POST too, so
 *   per-attempt choices (e.g. trust_device) reach the completing action.
 * @changelog 1.2 - Automatic failure telemetry: every register/authenticate
 *   rejection is reported to passkey_client_report (surface, error name,
 *   timing, focus state) so browser-layer refusals are visible server-side.
 */
window.JoineryPasskeys = (function () {
	'use strict';

	function isSupported() {
		return !!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.create);
	}

	/**
	 * Best-effort PRF availability probe. Never load-bearing - callers must
	 * treat a false/failed result as "offer a non-PRF fallback," not as
	 * definitive proof the authenticator lacks PRF (many authenticators only
	 * reveal support at the first real evaluation).
	 */
	async function isPrfLikely() {
		if (!isSupported()) return false;
		try {
			if (window.PublicKeyCredential.getClientCapabilities) {
				var caps = await window.PublicKeyCredential.getClientCapabilities();
				if (typeof caps.extension_prf === 'boolean') return caps.extension_prf;
			}
		} catch (e) { /* fall through to the coarser probe below */ }
		try {
			return await window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
		} catch (e) {
			return false;
		}
	}

	function b64urlToBuffer(b64url) {
		var base64 = String(b64url).replace(/-/g, '+').replace(/_/g, '/');
		while (base64.length % 4) base64 += '=';
		var binary = atob(base64);
		var bytes = new Uint8Array(binary.length);
		for (var i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
		return bytes.buffer;
	}

	function bufferToB64url(buffer) {
		var bytes = new Uint8Array(buffer);
		var binary = '';
		for (var i = 0; i < bytes.byteLength; i++) binary += String.fromCharCode(bytes[i]);
		return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
	}

	function decodeExtensions(extensions) {
		var out = Object.assign({}, extensions);
		if (extensions.prf && extensions.prf.eval) {
			out.prf = { eval: { first: b64urlToBuffer(extensions.prf.eval.first) } };
			if (extensions.prf.eval.second) {
				out.prf.eval.second = b64urlToBuffer(extensions.prf.eval.second);
			}
		}
		return out;
	}

	function decodeCreationOptions(options) {
		var publicKey = Object.assign({}, options);
		publicKey.challenge = b64urlToBuffer(options.challenge);
		publicKey.user = Object.assign({}, options.user, { id: b64urlToBuffer(options.user.id) });
		if (options.excludeCredentials) {
			publicKey.excludeCredentials = options.excludeCredentials.map(function (c) {
				return Object.assign({}, c, { id: b64urlToBuffer(c.id) });
			});
		}
		if (options.extensions) publicKey.extensions = decodeExtensions(options.extensions);
		return publicKey;
	}

	function decodeRequestOptions(options) {
		var publicKey = Object.assign({}, options);
		publicKey.challenge = b64urlToBuffer(options.challenge);
		if (options.allowCredentials) {
			publicKey.allowCredentials = options.allowCredentials.map(function (c) {
				return Object.assign({}, c, { id: b64urlToBuffer(c.id) });
			});
		}
		if (options.extensions) publicKey.extensions = decodeExtensions(options.extensions);
		return publicKey;
	}

	/** clientExtensionResults carries ArrayBuffers (PRF output) that must be
	 *  base64url-encoded before the object can be JSON.stringify'd and posted. */
	function encodeClientExtensionResults(credential) {
		var raw = credential.getClientExtensionResults ? credential.getClientExtensionResults() : {};
		var out = Object.assign({}, raw);
		if (raw.prf) {
			out.prf = Object.assign({}, raw.prf);
			if (raw.prf.results) {
				out.prf.results = {};
				if (raw.prf.results.first) out.prf.results.first = bufferToB64url(raw.prf.results.first);
				if (raw.prf.results.second) out.prf.results.second = bufferToB64url(raw.prf.results.second);
			}
		}
		return out;
	}

	/** Whether the key checked who holds it (a PIN, a fingerprint) as it was
	 *  created: the UV bit of the authenticator data's flags. True where the
	 *  browser cannot say; the server reads the same bit and has the last word. */
	function verifiedAtCreation(response) {
		if (!response.getAuthenticatorData) return true;
		return (new Uint8Array(response.getAuthenticatorData())[32] & 0x04) !== 0;
	}

	function encodeAttestationResponse(credential) {
		var response = credential.response;
		var extensions = encodeClientExtensionResults(credential);
		// A key keeps one secret for a verified person and another for a bare
		// touch. Vault unlock always verifies, so the second opens nothing.
		if (extensions.prf && !verifiedAtCreation(response)) delete extensions.prf.results;
		return {
			id: credential.id,
			rawId: bufferToB64url(credential.rawId),
			type: credential.type,
			// Whether the credential lives on a removable security key or is
			// built into this device. Combined with credProps.rk (which arrives
			// through clientExtensionResults for free) it tells the server
			// whether the browser fell back to CTAP1 — a key that can never
			// unlock a vault. Not every browser reports it; absent is absent,
			// and the server treats it as unknown rather than as a negative.
			authenticatorAttachment: credential.authenticatorAttachment || null,
			response: {
				clientDataJSON: bufferToB64url(response.clientDataJSON),
				attestationObject: bufferToB64url(response.attestationObject),
				transports: (response.getTransports && response.getTransports()) || [],
			},
			clientExtensionResults: extensions,
		};
	}

	function encodeAssertionResponse(credential) {
		var response = credential.response;
		return {
			id: credential.id,
			rawId: bufferToB64url(credential.rawId),
			type: credential.type,
			response: {
				clientDataJSON: bufferToB64url(response.clientDataJSON),
				authenticatorData: bufferToB64url(response.authenticatorData),
				signature: bufferToB64url(response.signature),
				userHandle: response.userHandle ? bufferToB64url(response.userHandle) : null,
			},
			clientExtensionResults: encodeClientExtensionResults(credential),
		};
	}

	/**
	 * Failure telemetry: a browser-layer refusal (NotAllowedError etc.) never
	 * reaches any server action, so the helper posts it to
	 * passkey_client_report - surface, error name, timing, and focus state.
	 * Fire-and-forget with keepalive (survives an immediate navigation);
	 * diagnostics must never break or delay the ceremony itself.
	 */
	function reportFailure(kind, err, startedMs) {
		try {
			var headers = { 'Content-Type': 'application/json' };
			var m = document.cookie.match(/(?:^|; )joinery_api_csrf=([^;]+)/);
			var token = m ? decodeURIComponent(m[1])
				: ((document.querySelector('meta[name="joinery-api-csrf"]') || {}).content || '');
			if (token) headers['X-Joinery-Csrf'] = token;
			fetch('/api/v1/action/passkey_client_report', {
				method: 'POST',
				headers: headers,
				keepalive: true,
				body: JSON.stringify({
					context: kind + ':' + location.pathname,
					error_name: (err && err.name) || 'Error',
					error_message: String((err && err.message) || err).slice(0, 140),
					focus: document.hasFocus(),
					visibility: document.visibilityState,
					elapsed_ms: Math.round(performance.now() - startedMs),
				}),
			}).catch(function () {});
		} catch (e) { /* never let telemetry interfere */ }
	}

	// One WebAuthn ceremony at a time, enforced at the helper layer: the
	// browser rejects an interrupted ceremony with an opaque NotAllowedError,
	// so a racing second call must fail HERE with a message that names the
	// real problem instead of reaching the platform authenticator.
	var ceremonyInFlight = false;

	// The browser words a refusal for developers, with a link to the WebAuthn
	// standard. A person sees what happened instead. The name stays (callers
	// read it) and the browser's error rides along as the cause.
	function inOurWords(kind, err) {
		var words = null;
		if (err && err.name === 'NotAllowedError') {
			words = 'The passkey prompt was cancelled or timed out. Try again.';
		} else if (err && err.name === 'InvalidStateError' && kind === 'register') {
			words = 'This device already has a passkey for this account.';
		}
		if (words === null) return err;
		var ours = new Error(words, { cause: err });
		ours.name = err.name;
		return ours;
	}

	async function exclusiveCeremony(kind, run) {
		var started = performance.now();
		if (ceremonyInFlight) {
			var lockErr = new Error('A passkey request is already in progress. Finish or dismiss it, then try again.');
			lockErr.name = 'CeremonyLockError';
			reportFailure(kind, lockErr, started);
			throw lockErr;
		}
		ceremonyInFlight = true;
		try {
			return await run();
		} catch (err) {
			reportFailure(kind, err, started);
			throw inOurWords(kind, err);
		} finally {
			ceremonyInFlight = false;
		}
	}

	/** Runs the creation ceremony; returns a JSON-ready object for passkey_register_verify. */
	async function register(optionsJson) {
		return (await create(optionsJson)).response;
	}

	/**
	 * register(), with the root vault's secret of the same touch where the
	 * options asked for it and the device made it (most make none until they are
	 * used): { response, secondOutput, verified }. As in derive(), it is taken OUT
	 * of response, so a page posting that can never send it. verified: whether the
	 * key checked who holds it; one that did not opens no vault.
	 */
	async function create(optionsJson) {
		return exclusiveCeremony('register', async function () {
			var publicKey = decodeCreationOptions(optionsJson);
			var credential = await navigator.credentials.create({ publicKey: publicKey });
			if (!credential) throw new Error('Passkey creation was cancelled.');
			var response = encodeAttestationResponse(credential);
			var results = (response.clientExtensionResults.prf || {}).results || null;
			var second = results && results.second ? results.second : null;
			if (results) delete results.second;
			return { response: response, secondOutput: second, verified: verifiedAtCreation(credential.response) };
		});
	}

	/** Runs the request ceremony; returns a JSON-ready object for the login/step-up verify actions. */
	async function authenticate(optionsJson) {
		return exclusiveCeremony('authenticate', async function () {
			var publicKey = decodeRequestOptions(optionsJson);
			var credential = await navigator.credentials.get({ publicKey: publicKey });
			if (!credential) throw new Error('Passkey sign-in was cancelled.');
			answered(function (ids) { return ids.concat(bufferToB64url(credential.rawId)); });
			return encodeAssertionResponse(credential);
		});
	}

	/**
	 * Like authenticate(), but for options carrying a PRF extension request.
	 * Returns { response, prfOutput, secondOutput } - response is the same
	 * JSON-ready object authenticate() returns (POST it to the consumer's
	 * derive-verify action); prfOutput is the base64url-encoded derived secret
	 * for immediate local use. secondOutput is the second secret, when the
	 * options asked for one (the root vault's, specs/one_vault_experience.md
	 * § R1): it is taken OUT of response here, so a page posting the response
	 * can never send it. The server refuses a response that still carries it.
	 */
	async function derive(optionsJson) {
		var response = await authenticate(optionsJson);
		var results = response.clientExtensionResults && response.clientExtensionResults.prf
			? response.clientExtensionResults.prf.results : null;
		var second = results && results.second ? results.second : null;
		if (results) delete results.second;
		return {
			response: response,
			prfOutput: results && results.first ? results.first : null,
			secondOutput: second,
		};
	}

	/**
	 * The full options -> authenticate -> verify round trip shared by every
	 * password-flow passkey button (sign-in, password reset, reset second factor).
	 * POSTs {} (plus any extraBody) to optionsUrl, runs the request ceremony, POSTs
	 * the credential (plus any extraBody — e.g. the interstitial's trust_device
	 * choice) to verifyUrl, and resolves with verify's `data` object (e.g.
	 * { redirect, second_factor_required }). Throws with the server error message on
	 * any failure so callers can surface it uniformly.
	 */
	/** The server's error message as a string, whatever envelope it arrived in. */
	function serverError(json, fallback) {
		var e = json && json.error;
		if (typeof e === 'string' && e) return e;
		if (e && typeof e.message === 'string' && e.message) return e.message;
		return fallback;
	}

	async function runFlow(optionsUrl, verifyUrl, extraBody) {
		var optRes = await fetch(optionsUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(extraBody || {}),
		});
		var optJson = await optRes.json();
		if (!optRes.ok) throw new Error(serverError(optJson, 'Unable to start passkey ceremony.'));

		var credential = await authenticate(optJson.data.options);

		var verRes = await fetch(verifyUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(Object.assign({}, extraBody || {}, { credential: credential })),
		});
		var verJson = await verRes.json();
		if (!verRes.ok) throw new Error(serverError(verJson, 'Passkey verification failed.'));

		return (verJson && verJson.data) || {};
	}

	// The passkeys that have answered in this browser (their ids, newest last),
	// kept in this site's own localStorage. The browser never says which of an
	// account's passkeys it can reach; one that answered here before is the
	// only sign there is. change(ids) returns the list to keep.
	var ANSWERED = 'joinery_passkeys_answered';
	function answered(change) {
		var ids = [];
		try {
			ids = JSON.parse(localStorage.getItem(ANSWERED) || '[]');
			if (!Array.isArray(ids)) ids = [];
			if (change) {
				ids = change(ids).filter(function (id, i, all) { return all.lastIndexOf(id) === i; }).slice(-20);
				localStorage.setItem(ANSWERED, JSON.stringify(ids));
			}
		} catch (e) { /* no storage: every confirmation is named first */ }
		return ids;
	}
	function askedFor(options) {
		return (options.allowCredentials || []).map(function (c) { return String(c.id).replace(/=+$/, ''); });
	}

	/**
	 * Say which passkeys can answer before the browser asks for one: its own
	 * prompt names none, and a passkey on another device, or a key that was
	 * reset, only fails there. Resolves true when the person was asked and
	 * said go on, false when there was nothing to ask (one of these passkeys
	 * has answered in this browser before, or another dialog is open).
	 * Choosing another way is a refusal, as dismissing the prompt is; its
	 * anotherWay tells a page that offers a second try that none is wanted.
	 */
	async function nameThem(opt) {
		var names = opt.passkeys || [];
		var here = answered();
		if (!names.length || !window.JoineryModal || document.querySelector('dialog[open]')
			|| askedFor(opt.options).some(function (id) { return here.indexOf(id) !== -1; })) return false;
		var go = await window.JoineryModal.confirmAsync('Confirm it\u2019s you with a passkey this account already has:\n'
			+ names.map(function (n) { return '\u2022 ' + n; }).join('\n')
			+ '\n\nNone of these with you? Choose \u201cConfirm another way\u201d.'
			+ (opt.unfamiliar ? '\n\n' + opt.unfamiliar : ''),
			{ confirmLabel: 'Use a passkey', cancelLabel: 'Confirm another way', confirmStyle: 'primary' });
		if (go) return true;
		var no = new Error('No passkey was used.');
		no.name = 'NotAllowedError';
		no.anotherWay = true;
		throw no;
	}

	/**
	 * Ask a passkey to confirm something: name the ones that can answer, then
	 * run ceremony(options). fetchOptions() gets fresh options from the server.
	 */
	async function confirming(fetchOptions, ceremony, named) {
		var opt = await fetchOptions();
		if (!opt || !opt.options) throw new Error('Could not start the confirmation.');
		if (named !== true && await nameThem(opt)) {
			// The dialog may have stood open longer than a challenge lasts.
			opt = await fetchOptions();
		}
		try {
			return await ceremony(opt.options);
		} catch (e) {
			// None answered: name them again next time.
			var asked = askedFor(opt.options);
			answered(function (ids) { return ids.filter(function (id) { return asked.indexOf(id) === -1; }); });
			throw e;
		}
	}

	/**
	 * Confirm it is you with a passkey (the step-up): the server stamps a
	 * short-lived confirmation on this session. Resolves when it has. `named`
	 * is for a page that has already said which passkeys can answer; `only`,
	 * one passkey's id, asks for that one, to find out whether it works.
	 */
	async function stepUp(named, only) {
		if (!isSupported() || !window.joineryApi) throw new Error('No passkey is available here.');
		var credential = await confirming(function () {
			return window.joineryApi.post('passkey_stepup_options', only ? { credential_id: only } : {});
		}, authenticate, named);
		var res = await window.joineryApi.post('passkey_stepup_verify', { credential: credential });
		if (res && res.success === false) throw new Error(res.message || 'The confirmation did not finish.');
		return res;
	}

	/**
	 * Run call() (a promise-returning API call). When it is refused with
	 * requires_stepup, confirm with a passkey and run it once more. Without a
	 * usable passkey, or when the ceremony is dismissed, send the person to
	 * /profile/verify-stepup — which also takes an authenticator code — and bring them
	 * back to returnUrl; with no returnUrl the refusal is rethrown.
	 */
	async function withStepUp(call, returnUrl) {
		try {
			return await call();
		} catch (e) {
			if (!(e && e.data && e.data.requires_stepup)) throw e;
			try {
				await stepUp();
			} catch (ceremonyError) {
				if (!returnUrl) throw e;
				window.location = '/profile/verify-stepup?return=' + encodeURIComponent(returnUrl);
				return new Promise(function () {});
			}
			return call();
		}
	}

	/**
	 * Forms that post an action the server gates on a fresh second-factor
	 * confirmation carry data-stepup="KEY" on the form tag (FormWriter:
	 * getFormWriter($id, ['data-stepup' => KEY])), KEY unique on the page.
	 * confirmForms(cfg) confirms with a passkey right here and then lets the
	 * submit go on, so nothing the person entered is lost. cfg is what
	 * SessionControl::form_stepup() answers, { needed, lasts, passkey }:
	 * whether a confirmation is owed now, for how many seconds more the one
	 * given counts (null: none is ever owed), and whether the person has a
	 * passkey to give it with. A page that writes it as the JSON block
	 * #form-stepup needs no script of its own.
	 *
	 * A form only some of whose fields are gated names them,
	 * data-stepup-when="a b": it is confirmed when one of them was changed.
	 *
	 * Without one (an authenticator app only), or when the passkey prompt is
	 * dismissed, the form submits anyway and the server sends the person to
	 * /profile/verify-stepup. The form is remembered for that trip (this site's own
	 * sessionStorage: a link from elsewhere cannot set it, as a URL could) and,
	 * back on this page with the confirmation given, submitted again. A
	 * password field's value is never kept: it is asked for again instead.
	 *
	 * The listener sits on window, so it runs after every form and document
	 * handler; one that has already called preventDefault (a confirm dialog,
	 * the validator) owns that round, and the round it submits comes here.
	 */
	var FORM_RESUME = 'joinery_stepup_form_resume';

	// How long a remembered form waits: for the person back from the
	// confirmation page as long as finding a phone takes, else only briefly.
	var RESUME_MS = 180000;
	var RESUME_BACK_MS = 1800000;
	// A confirmation about to run out is asked for again: the post takes time too.
	var LASTS_MARGIN_S = 15;

	function backFromStepUp() {
		try {
			var from = new URL(document.referrer);
			return from.origin === location.origin && from.pathname === '/profile/verify-stepup';
		} catch (x) { return false; }
	}

	/** Whether what this form posts is gated: always, or when a field it names was changed. */
	function gated(form) {
		var names = (form.getAttribute('data-stepup-when') || '').split(/\s+/).filter(Boolean);
		return !names.length || names.some(function (name) {
			var el = form.elements[name];
			return !!el && el.value !== el.defaultValue;
		});
	}

	function stepupKey(form) {
		return form.hasAttribute('data-stepup') ? form.getAttribute('data-stepup') : null;
	}

	// Submit again what the person already said yes to: a form with a kit
	// confirm (data-jy-confirm, base.js) is not asked a second time.
	// Deferred a tick: a browser ignores requestSubmit() made while the form's
	// own submit event is still being dispatched, which is where the
	// no-passkey path calls it from.
	function submitAgain(form) {
		if (form.hasAttribute('data-jy-confirm')) form.dataset.jyConfirmed = '1';
		setTimeout(function () {
			if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
		}, 0);
	}

	function skippedField(el) {
		return !el.name || el.type === 'password' || el.type === 'file' || /csrf/i.test(el.name);
	}

	function rememberForm(form, key) {
		var fields = {};
		var secret = false;
		Array.prototype.forEach.call(form.elements, function (el) {
			if (el.type === 'password' && el.value) secret = true;
			if (skippedField(el)) return;
			if ((el.type === 'radio' || el.type === 'checkbox') && !el.checked) return;
			fields[el.name] = el.value;
		});
		try {
			sessionStorage.setItem(FORM_RESUME, JSON.stringify({
				t: Date.now(), path: location.pathname, key: key, fields: fields, secret: secret,
			}));
		} catch (x) {}
	}

	function resumeForm(cfg) {
		var r;
		try {
			r = JSON.parse(sessionStorage.getItem(FORM_RESUME) || 'null');
			sessionStorage.removeItem(FORM_RESUME);
		} catch (x) { return; }
		// Only the trip just made, back on the page it left: a confirmation
		// abandoned and a visit later submits nothing.
		if (!r || r.path !== location.pathname || !(Date.now() - r.t < (backFromStepUp() ? RESUME_BACK_MS : RESUME_MS))) return;
		var form = Array.prototype.find.call(document.querySelectorAll('form'), function (f) {
			return stepupKey(f) === r.key;
		});
		if (!form) return;
		Array.prototype.forEach.call(form.elements, function (el) {
			if (skippedField(el) || !Object.prototype.hasOwnProperty.call(r.fields, el.name)) return;
			if (el.type === 'radio' || el.type === 'checkbox') { el.checked = el.value === r.fields[el.name]; return; }
			el.value = r.fields[el.name];
		});
		if (cfg.needed) return; // the confirmation was not given: nothing goes ahead
		if (r.secret) {
			var pw = form.querySelector('input[type="password"]');
			var note = document.createElement('div');
			note.className = 'jy-alert jy-alert-info jy-mt-1';
			note.setAttribute('role', 'status');
			note.textContent = 'Confirmed. Enter it again to finish: it was not kept while you confirmed.';
			form.insertBefore(note, form.firstChild);
			if (pw) pw.focus();
			return;
		}
		submitAgain(form);
	}

	function confirmForms(cfg) {
		cfg = cfg || {};
		var drawn = Date.now();
		var owed = function () {
			return !!cfg.needed || (cfg.lasts != null && Date.now() - drawn > (cfg.lasts - LASTS_MARGIN_S) * 1000);
		};
		var start = function () { resumeForm(cfg); };
		if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
		window.addEventListener('submit', function (e) {
			var form = e.target;
			if (!owed() || e.defaultPrevented || !form || !form.hasAttribute) return;
			var key = stepupKey(form);
			if (key === null || !gated(form)) return;
			e.preventDefault();
			var go = function () {
				cfg.needed = false; cfg.lasts = null; // given here, or owed to the server's redirect: either way not asked twice
				submitAgain(form);
			};
			var away = function () { rememberForm(form, key); go(); };
			if (!cfg.passkey) { away(); return; }
			stepUp().then(go, away);
		});
	}

	function confirmPageForms() {
		var cfg = window.joineryPageData && joineryPageData('form-stepup');
		if (cfg) confirmForms(cfg);
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', confirmPageForms); } else { confirmPageForms(); }

	return {
		isSupported: isSupported,
		stepUp: stepUp,
		backFromStepUp: backFromStepUp,
		confirming: confirming,
		withStepUp: withStepUp,
		confirmForms: confirmForms,
		isPrfLikely: isPrfLikely,
		register: register,
		create: create,
		authenticate: authenticate,
		derive: derive,
		runFlow: runFlow,
		bufferToB64url: bufferToB64url,
		b64urlToBuffer: b64urlToBuffer,
	};
})();
