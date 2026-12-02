/**
 * sign-admin.js - the Signatures list page: choose a PDF, send it up, open the
 * editor on the draft it becomes.
 *
 * The file travels over the platform's chunked upload (upload_init, PUT
 * /api/v1/drive_upload/{token}, upload_complete) with purpose `sign_document`,
 * then sign/request_create turns it into a draft.
 *
 * @version 1.0.0
 */
(function () {
	'use strict';

	var box = document.getElementById('sign-new');
	if (!box || !window.joineryApi) {
		return;
	}
	var api = window.joineryApi;
	var maxBytes = Number(box.getAttribute('data-max-bytes')) || 15728640;

	var input = document.createElement('input');
	input.type = 'file';
	input.accept = 'application/pdf,.pdf';
	input.setAttribute('aria-label', 'Choose a PDF to send for signature');
	input.disabled = box.getAttribute('data-ready') !== '1';
	var status = document.createElement('p');
	status.className = 'jy-sign-status';
	status.setAttribute('role', 'status');
	box.appendChild(input);
	box.appendChild(status);

	function say(text, isError) {
		status.textContent = text;
		status.classList.toggle('is-error', !!isError);
	}

	function send(file) {
		return api.post('upload_init', {
			purpose: 'sign_document', name: file.name, size_bytes: file.size, mime_type: 'application/pdf'
		}).then(function (init) {
			var chunk = init.chunk_bytes || 8388608;
			var offset = 0;
			function next() {
				if (offset >= file.size) {
					return api.post('upload_complete', { upload_token: init.upload_token });
				}
				var end = Math.min(offset + chunk, file.size);
				return fetch('/api/v1/drive_upload/' + encodeURIComponent(init.upload_token), {
					method: 'PUT',
					headers: {
						'X-Joinery-Csrf': api.csrf(),
						'Content-Range': 'bytes ' + offset + '-' + (end - 1) + '/' + file.size,
						'Content-Type': 'application/octet-stream'
					},
					body: file.slice(offset, end)
				}).then(function (response) {
					return response.json().then(function (answer) {
						if (response.status === 409) {
							offset = (answer.data && answer.data.received_bytes) || 0;
							return next();
						}
						if (!response.ok) {
							throw new Error((answer && answer.message) || 'The upload did not finish.');
						}
						offset = answer.data.received_bytes;
						say('Uploading: ' + Math.round(offset / file.size * 100) + '%');
						return next();
					});
				});
			}
			return next();
		});
	}

	input.addEventListener('change', function () {
		var file = input.files && input.files[0];
		if (!file) {
			return;
		}
		if (!/\.pdf$/i.test(file.name)) {
			say('Only a PDF can be sent for signature.', true);
			input.value = '';
			return;
		}
		if (file.size > maxBytes) {
			say('That file is larger than ' + Math.round(maxBytes / 1048576) + ' MB.', true);
			input.value = '';
			return;
		}
		input.disabled = true;
		say('Uploading…');
		send(file).then(function (done) {
			say('Preparing the document…');
			return api.post('sign/request_create', { file_id: done.file.id });
		}).then(function (made) {
			window.location.href = made.edit_url;
		}).catch(function (error) {
			say((error && error.message) || 'The document could not be uploaded.', true);
			input.disabled = false;
			input.value = '';
		});
	});
})();
