/**
 * sign-view.js - the Signatures status page's buttons.
 *
 * Each button names one of ACTIONS below (data-sign-action) and carries what it
 * needs as data attributes: data-confirm asks first, data-ask asks for a line
 * of text and sends it under data-ask-name. An action is sent the request and
 * the fields ACTIONS gives it, nothing else. Its answer may carry `message`
 * (shown), `open_url` (opened) or `go_url` (the page goes there); otherwise the
 * page reloads to show the result.
 *
 * @version 1.1.0 - the actions and their fields are on a fixed list (ACTIONS)
 * @version 1.0.0
 */
(function () {
	'use strict';

	// The API actions a button may call, each with the fields it sends besides
	// the request.
	var ACTIONS = {
		'sign/request_retry': [],
		'sign/request_sign_myself': ['signer'],
		'sign/request_remind': [],
		'sign/request_void': ['reason'],
		'sign/request_copy': [],
		'sign/request_verify': [],
		'sign/request_delete': ['purge', 'undo'],
		'sign/request_email': ['signer', 'email']
	};

	var root = document.getElementById('sign-view');
	var status = document.getElementById('sign-view-status');
	if (!root || !window.joineryApi) {
		return;
	}

	function say(text, isError) {
		status.textContent = text;
		status.classList.toggle('is-error', !!isError);
	}

	root.addEventListener('click', function (event) {
		var button = event.target.closest('[data-sign-action]');
		var action = button ? joineryApi.listed(ACTIONS, 'sign/' + button.getAttribute('data-sign-action')) : '';
		if (!action) {
			return;
		}
		var fields = ACTIONS[action];
		var body = { request_id: Number(button.getAttribute('data-request')) };
		['signer', 'purge', 'undo'].forEach(function (name) {
			if (fields.indexOf(name) !== -1 && button.hasAttribute('data-' + name)) {
				body[name] = Number(button.getAttribute('data-' + name));
			}
		});
		if (button.hasAttribute('data-confirm') && !window.confirm(button.getAttribute('data-confirm'))) {
			return;
		}
		if (button.hasAttribute('data-ask')) {
			var answer = window.prompt(button.getAttribute('data-ask'), '');
			if (answer === null) {
				return;
			}
			var asked = button.getAttribute('data-ask-name');
			if (fields.indexOf(asked) !== -1) {
				body[asked] = answer;
			}
		}
		button.disabled = true;
		say('Working…');
		window.joineryApi.post(action, body).then(function (data) {
			button.disabled = false;
			if (data.open_url) {
				window.open(data.open_url, '_blank', 'noopener');
			}
			if (data.go_url) {
				window.location.href = data.go_url;
				return;
			}
			if (data.message) {
				say(data.message, data.ok === false);
				return;
			}
			window.location.reload();
		}).catch(function (error) {
			button.disabled = false;
			say((error && error.message) || 'That did not work.', true);
		});
	});
})();
