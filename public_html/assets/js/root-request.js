/*
 * The root request panel (AdminPage::root_request_panel()): shows a queued
 * root request's state and transcript as it runs, polling the read-only
 * root_request_status action every two seconds until it is done or failed.
 * Each .jy-rootreq box carries its request id (data-request) and, for a
 * package that may not verify, where to go on exit 3 (data-unverified-url).
 * An install refused because its package is from a newer release (exit 4)
 * shows the sentence the run printed after "refused: ".
 *
 * @version 1.2 - exit 4 shows the run's own sentence
 * @version 1.1 - polls through joineryApi.post() (current token, stale-token retry); a refusal
 *   is shown and ends the poll, and a signed-out answer slows it
 * @version 1.0
 */
(function () {
	'use strict';
	function watch(box) {
	var id = box.getAttribute('data-request');
	var unverifiedUrl = box.getAttribute('data-unverified-url') || '';
	// Same-site only, never an open redirect (the server checks it too).
	if (unverifiedUrl.charAt(0) !== '/' || unverifiedUrl.charAt(1) === '/' || /[\x00-\x20\x7f\\]/.test(unverifiedUrl)) { unverifiedUrl = ''; }
	var stateEl = box.querySelector('.jy-rootreq__state');
	var noteEl  = box.querySelector('.jy-rootreq__note');
	var logEl   = box.querySelector('.jy-rootreq__log');
	var words   = { queued: 'Queued', running: 'Running', done: 'Done', failed: 'Failed' };

	// The sentence on the last "refused: " line of a transcript, or ''.
	function refusal(transcript) {
		var lines = String(transcript || '').split('\n').filter(function (l) { return l.indexOf('refused: ') === 0; });
		return lines.length ? lines[lines.length - 1].slice('refused: '.length) : '';
	}

	function tick() {
		window.joineryApi.post('root_request_status', { id: id }).then(function (data) {
			if (!data || !data.state) { setTimeout(tick, 5000); return; }
			box.setAttribute('data-state', data.state);
			stateEl.textContent = words[data.state] || data.state;
			if (data.transcript && data.transcript !== logEl.textContent) {
				logEl.textContent = data.transcript;
				logEl.scrollTop = logEl.scrollHeight;
			}
			if (data.state === 'failed' && data.exit_code === 3 && unverifiedUrl) {
				// Not ours: the warning page decides what happens next.
				noteEl.textContent = 'the package did not verify — opening the warning';
				window.location = unverifiedUrl;
				return;
			}
			if (data.state === 'queued' && data.actor !== 'present') {
				noteEl.textContent = 'waiting for this machine’s root actor';
			} else if (data.state === 'failed' && data.abandoned) {
				noteEl.textContent = 'interrupted — the run carrying it out was killed; submit it again';
			} else if (data.state === 'failed' && data.exit_code === 4 && refusal(data.transcript)) {
				noteEl.textContent = refusal(data.transcript);
			} else if (data.state === 'failed') {
				noteEl.textContent = 'exit ' + (data.exit_code === null ? '?' : data.exit_code);
			} else {
				noteEl.textContent = '';
			}
			if (!data.finished) { setTimeout(tick, 2000); }
		}).catch(function (e) {
			// Signed out: joineryApi has put the way back in at the top of the
			// page. Asked again slowly, since a site in the middle of an upgrade
			// may answer wrongly for a moment; the next real answer clears the note.
			if (e && e.signedOut) {
				noteEl.textContent = 'signed out — sign in again to follow this request';
				setTimeout(tick, 30000);
				return;
			}
			// A refusal that asking again cannot change: say it and stop.
			if (e && e.status >= 400 && e.status < 500 && e.status !== 429) {
				noteEl.textContent = e.message;
				return;
			}
			setTimeout(tick, 5000);
		});
	}
	tick();
	}
	function start() {
		document.querySelectorAll('.jy-rootreq[data-request]').forEach(watch);
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
