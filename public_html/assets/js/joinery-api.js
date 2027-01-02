/**
 * Joinery API browser transport — the single page-JS implementation of the
 * /api/v1 action call contract (docs/api.md § Authentication).
 *
 * window.joineryApi.post(action, body) POSTs JSON to /api/v1/action/{action}
 * with the browser-session CSRF header and resolves with the success
 * envelope's `data`. It rejects (Error with .status and .errorType) on an
 * error envelope or network failure — logic-level soft failures the action
 * returns inside `data` (e.g. {ok: false}) pass through resolved.
 *
 * The action is a name ('word' or 'plugin/word') or an address of the API
 * ('/api/v1/...', letters, digits, '_', '-' and '/' only). Anything else is
 * refused without a request: a caller's own words never become another address.
 *
 * window.joineryApi.postForm(action, formData) is the same call carrying a
 * multipart body (file uploads). Same envelope, same CSRF header, same
 * stale-token retry — an upload after an idle session recovers exactly like
 * every other call, which is why page JS must never hand-roll its own fetch
 * for one.
 *
 * window.joineryApi.csrf() reads the token cookie-first (docs/api.md § Browser
 * sessions): the joinery_api_csrf mirror cookie tracks the CURRENT session —
 * resynced on every response, including after a logout in another tab — while
 * the signed-in meta tag is frozen at render and serves as the cookie-less
 * fallback. Sessionless actions need no token; post() simply omits the header
 * when none is present.
 *
 * Stale-token recovery: a page that sat idle past server-side session expiry
 * holds a token the server no longer knows. The failing request itself starts
 * a fresh session — re-syncing the mirror cookie and restoring login from the
 * remember-me cookie — so on a 403 AuthenticationError, post() re-reads the
 * cookie and, if the server rotated it, retries the request once with the new
 * token. The token-changed guard keeps genuine denials from looping.
 *
 * Error references: an error envelope for a recorded error carries
 * `error_ref` ({id, hash, report_url}); the rejection carries it as
 * err.errorRef. window.joineryApi.reportLink(err) turns it into a "Report a
 * problem" link element, or null when there is nothing to report (no recorded
 * error, or a guest, who is given no report_url). A page's notice helper
 * appends that element after the message.
 *
 * Loaded unconditionally by PublicPageBase::public_header() on every page,
 * before any inline page script.
 *
 * Signed out: a page rendered for a signed-in visitor (it carries the
 * joinery-api-csrf meta tag) whose call is still refused 401 after the
 * stale-token retry, or refused 400 AuthenticationError because no session
 * cookie arrived at all (a browser restart dropped it), has lost its session
 * for good. The rejection says so
 * (err.signedOut, and a message saying to sign in again), and the page shows
 * one notice at the top with a Sign in again link back to this page, so no
 * caller has to tell "signed out" apart from "something broke".
 *
 * window.joineryApi.listed(list, address) is the lookup of a script that serves
 * several actions: the one the page names, when it is on the script's own list.
 *
 * @version 1.8.0 - an action that is no name and no address of the API is refused (actionUrl); listed()
 * @version 1.7.3 - an answer that is not JSON rejects whatever its status (a 200 carrying a page used to resolve
 *   with no result in it)
 * @version 1.7.2 - the signed-out notice dispatches 'joinery:signed-out' (pollers stop on it) and its link
 *   leaves any frame the page is in
 * @version 1.7.1 - the no-credential 400 from a signed-in page (its session cookie gone) is signed out too
 * @version 1.7.0 - a signed-in page's final 401 says the visitor was signed out and shows one Sign in again
 *   notice linking back to the page (signedOut)
 * @version 1.6.0 - an answer whose request ended this session's vault window (X-Joinery-Vault: locked,
 *   VaultUnlock::lock()) dispatches 'joinery:vault-locked', so the lock chip and the browser-held vaults
 *   lock at once instead of at the presence beacon's next beat
 * @version 1.5.0 - an answer that is not JSON (a proxy's error page) gets a sentence saying what it means,
 *   by status: the server did not answer in time, or could not be reached (notJsonMessage)
 * @version 1.4.0 - postForm(action, formData, opts): opts.keepalive lets an
 *   unload-time save outlive the page
 * @version 1.3.0 - err.errorRef and reportLink()
 */
(function () {
	'use strict';

	function csrf() {
		var m = document.cookie.match(/(?:^|; )joinery_api_csrf=([^;]+)/);
		if (m) return decodeURIComponent(m[1]);
		var meta = document.querySelector('meta[name="joinery-api-csrf"]');
		return (meta && meta.content) || '';
	}

	// Where the site's actions are.
	var ACTIONS = '/api/v1/action/';

	/** The address of an action's name ('calendar_feed', 'store/checkout_apply_coupon') or of an API address, else ''. */
	function actionUrl(action) {
		action = String(action);
		if (/^[\w-]+(\/[\w-]+)?$/.test(action)) return ACTIONS + action;
		return /^\/api\/v1(\/[\w-]+)+$/.test(action) ? action : '';
	}

	/**
	 * The action `address` names (its name, or its API address), or '' when it is no
	 * key of `list`. A script that serves several actions keeps them in such a
	 * list, and the page only says which one.
	 */
	function listed(list, address) {
		var name = String(address || '').split('?')[0].replace(ACTIONS, '');
		return Object.prototype.hasOwnProperty.call(list, name) ? name : '';
	}

	function post(action, body) {
		return send(actionUrl(action), body, false);
	}

	/**
	 * A multipart POST (file uploads). opts.keepalive lets a save made as the
	 * page unloads finish after it is gone (the browser caps such a body).
	 */
	function postForm(action, formData, opts) {
		return send(actionUrl(action), formData, false, opts);
	}

	function send(url, body, isRetry, opts) {
		if (!url) return Promise.reject(new Error('This page asked for something the site does not offer.'));
		var token = csrf();
		// A FormData body sets its own multipart Content-Type (with boundary);
		// naming one here would break it.
		var isForm = (typeof FormData !== 'undefined') && (body instanceof FormData);
		var headers = {};
		if (!isForm) headers['Content-Type'] = 'application/json';
		if (token) headers['X-Joinery-Csrf'] = token;
		return fetch(url, {
			method: 'POST',
			headers: headers,
			credentials: 'same-origin',
			keepalive: !!(opts && opts.keepalive),
			body: isForm ? body : JSON.stringify(body || {})
		}).then(function (r) {
			if (r.headers && r.headers.get('X-Joinery-Vault') === 'locked') {
				document.dispatchEvent(new CustomEvent('joinery:vault-locked'));
			}
			return r.json().catch(function () { return { error: notJsonMessage(r.status), notJson: true }; }).then(function (env) {
				// An answer that is not JSON is a failure whatever its status: a
				// 200 carrying a warning or a proxy's page has no result in it.
				if (!r.ok || (env && env.notJson)) {
					// Stale-token recovery (see header): the 403 response has
					// already re-synced the mirror cookie; a changed value means
					// the session rotated under us, so the same request with the
					// fresh token is a brand-new attempt, not a repeat denial.
					if (!isRetry && r.status === 403
							&& env && env.errortype === 'AuthenticationError') {
						var fresh = csrf();
						if (fresh && fresh !== token) {
							return send(url, body, true, opts);
						}
					}
					// Error envelope keys per api_error(): errortype + error.
					var err = new Error((env && env.error) || 'Request failed (' + r.status + ')');
					err.status = r.status;
					err.errorType = env && env.errortype;
					// An error envelope still carries a data payload, and some
					// refusals are instructions rather than dead ends — the
					// step-up gates answer with requires_stepup so the caller can
					// send the user to confirm and then retry. Dropping it would
					// turn "prove it is you" into "something went wrong".
					err.data = (env && env.data) || {};
					err.validationErrors = env && env.validation_errors;
					err.errorRef = (env && env.error_ref) || null;
					// 401: the server knows the session ended. 400 with an
					// AuthenticationError: no session cookie arrived at all (a
					// browser restart dropped it while this tab stayed open), the
					// server's no-credential answer. From a signed-in page both mean
					// the visitor is signed out.
					if ((r.status === 401 || (r.status === 400 && err.errorType === 'AuthenticationError'))
							&& wasSignedIn()) {
						err.signedOut = true;
						err.message = 'You have been signed out. Sign in again to continue.';
						showSignedOutNotice();
					}
					throw err;
				}
				return (env && env.data !== undefined) ? env.data : env;
			});
		});
	}

	/**
	 * What to say when the answer was a web page, not the API's JSON: almost
	 * always a proxy in front of the site (Cloudflare) answering for it. A
	 * timeout does not mean the server stopped: it may still be finishing.
	 */
	function notJsonMessage(status) {
		if (status === 504 || status === 524 || status === 522) {
			return 'The server took too long to answer, so the connection gave up (' + status + '). '
				+ 'It may still be finishing: wait a minute and reload the page to see.';
		}
		if (status === 502 || status === 503 || status === 520 || status === 521 || status === 523) {
			return 'The server could not be reached (' + status + '). Try again in a minute.';
		}
		return 'The server answered with a web page instead of a result (' + status + '). Reload the page and try again.';
	}

	// Whether this page was rendered for a signed-in visitor: only then is the
	// meta tag emitted (PublicPageBase::public_header()).
	function wasSignedIn() {
		return !!document.querySelector('meta[name="joinery-api-csrf"]');
	}

	// One notice per page, at the top, with the way back in. Styled through
	// the element's own style properties so it shows on every theme.
	var signedOutShown = false;
	function showSignedOutNotice() {
		if (signedOutShown || !document.body || /^\/login(\/|$)/.test(location.pathname)) return;
		signedOutShown = true;
		var bar = document.createElement('div');
		bar.className = 'jy-signed-out-notice';
		bar.setAttribute('role', 'alert');
		var st = bar.style;
		st.position = 'fixed'; st.top = '0'; st.left = '0'; st.right = '0'; st.zIndex = '10000';
		st.padding = '.75rem 1rem'; st.background = '#fffbeb'; st.color = '#78350f';
		st.borderBottom = '1px solid #fcd34d'; st.fontSize = '.95rem'; st.textAlign = 'center';
		bar.appendChild(document.createTextNode('You have been signed out. '));
		var a = document.createElement('a');
		a.href = signInUrl();
		a.textContent = 'Sign in again';
		a.target = '_top';   // an admin preview frame must not hold the sign-in page
		a.style.fontWeight = '600';
		bar.appendChild(a);
		document.body.appendChild(bar);
		// Anything polling on this page (the vault presence beat) stops: every
		// further call would be refused the same way.
		document.dispatchEvent(new CustomEvent('joinery:signed-out'));
	}
	function signInUrl() {
		return '/login?return=' + encodeURIComponent(location.pathname + location.search + location.hash);
	}

	// A "Report a problem" link for a rejected call, or null.
	function reportLink(err) {
		var ref = err && err.errorRef;
		if (!ref || !ref.report_url) return null;
		var a = document.createElement('a');
		a.href = ref.report_url;
		a.className = 'jy-report-link';
		a.textContent = 'Report a problem';
		return a;
	}

	window.joineryApi = { post: post, postForm: postForm, listed: listed, csrf: csrf, reportLink: reportLink, notJsonMessage: notJsonMessage,
		signInUrl: signInUrl };
})();
