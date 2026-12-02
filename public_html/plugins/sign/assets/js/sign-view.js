/**
 * sign-view.js - the Signatures status page's buttons.
 *
 * Each button names an API action (data-sign-action) and carries what it
 * needs as data attributes: data-confirm asks first, data-ask asks for a line
 * of text and sends it under data-ask-name. The action's answer may carry
 * `message` (shown), `open_url` (opened) or `go_url` (the page goes there);
 * otherwise the page reloads to show the result.
 *
 * @version 1.0.0
 */
(function () {
	'use strict';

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
		if (!button) {
			return;
		}
		var body = { request_id: Number(button.getAttribute('data-request')) };
		['signer', 'purge', 'undo'].forEach(function (name) {
			if (button.hasAttribute('data-' + name)) {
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
			body[button.getAttribute('data-ask-name')] = answer;
		}
		button.disabled = true;
		say('Working…');
		window.joineryApi.post('sign/' + button.getAttribute('data-sign-action'), body).then(function (data) {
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
