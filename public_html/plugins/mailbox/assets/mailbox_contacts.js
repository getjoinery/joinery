/**
 * The Contacts page (/profile/mailbox/contacts): add, import, download, edit,
 * delete, and the unlock for a sealed store. Every change is one mailbox API
 * action — contacts_import, contact_save, contact_delete — and then the page
 * reloads on the same mailbox and the same page of its list, so the
 * server-rendered list is always what is stored. Download is contacts_export, saved as a file in place.
 *
 * Page contract: the page's #mailbox-contacts-config JSON block = {alias_id, edit_id, offset}; the forms
 * #contact-add-form, #contact-import-form and #contact-edit-form (in the
 * [data-contacts-dialog] dialog); one .mbx-cp-row per contact carrying
 * data-contact-id / data-name / data-address; edit_id opens that contact's
 * dialog on arrival (the mail page's pencil).
 *
 * @version 1.4 - a change comes back to the page of the list it was made on
 * @version 1.3 - a contact whose mail would go by Joinery Direct gets the mail page's blue fade
 * @version 1.2 - its page settings come from a JSON block the page writes (no inline script); a read before the block exists is not kept
 * Vanilla JS. @version 1.1 - Download vCard / Download CSV ([data-contacts-export])
 */
(function () {
	'use strict';

	var cfg = window.MAILBOX_CONTACTS || (window.MAILBOX_CONTACTS = (window.joineryPageData && joineryPageData('mailbox-contacts-config')) || null) || {};
	var here = '/profile/mailbox/contacts?mailbox=' + encodeURIComponent(cfg.alias_id || '')
		+ (cfg.offset > 0 ? '&offset=' + encodeURIComponent(cfg.offset) : '');

	function note(sel, text) {
		var n = document.querySelector(sel);
		if (!n) return;
		n.textContent = text || '';
		n.hidden = !text;
	}

	function reload() { window.location.href = here; }

	function busy(form, on) {
		var btn = form.querySelector('[type="submit"]');
		if (btn) btn.disabled = on;
	}

	// A contact whose mail from this mailbox would go by Joinery Direct carries
	// the mail page's short blue fade. Same question as the compose hint
	// (mailbox/direct_status), asked once for the page of the list; a failed ask
	// marks no one.
	function markDirectContacts() {
		var rows = Array.prototype.slice.call(document.querySelectorAll('.mbx-cp-row[data-address]'));
		if (!rows.length || !cfg.alias_id || !window.joineryApi) return;
		var addrs = rows.map(function (r) { return (r.getAttribute('data-address') || '').toLowerCase(); });
		window.joineryApi.post('mailbox/direct_status', {
			to: addrs.join(', '),
			alias_id: String(cfg.alias_id)
		}).then(function (d) {
			var map = (d && d.addresses) || {};
			rows.forEach(function (r, i) { r.classList.toggle('mbx-contact-direct', map[addrs[i]] === true); });
		}, function () {});
	}

	document.addEventListener('DOMContentLoaded', function () {
		markDirectContacts();

		var unlock = document.querySelector('[data-contacts-unlock]');
		if (unlock) {
			unlock.addEventListener('click', function () {
				if (!window.JoineryVaultLock) { reload(); return; }
				unlock.disabled = true;
				Promise.resolve(window.JoineryVaultLock.unlock()).then(function (ok) {
					if (ok) reload(); else unlock.disabled = false;
				}, function () { unlock.disabled = false; });
			});
		}

		var add = document.getElementById('contact-add-form');
		if (add) {
			add.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var address = add.querySelector('[name="new_contact_email"]').value.trim();
				if (!address) { note('[data-contacts-add-note]', 'Enter an email address.'); return; }
				busy(add, true);
				note('[data-contacts-add-note]', 'Adding…');
				window.joineryApi.post('mailbox/contacts_import', {
					alias_id: String(cfg.alias_id),
					address: address,
					name: add.querySelector('[name="new_contact_name"]').value,
				}).then(reload, function (e) {
					busy(add, false);
					note('[data-contacts-add-note]', (e && e.message) || 'The contact could not be added.');
				});
			});
		}

		var imp = document.getElementById('contact-import-form');
		if (imp) {
			imp.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var file = imp.querySelector('[name="contact_file"]');
				if (!file || !file.files || !file.files.length) { note('[data-contacts-import-note]', 'Choose a .vcf or .csv file first.'); return; }
				var fd = new FormData();
				fd.append('file', file.files[0], file.files[0].name);
				fd.append('alias_id', String(cfg.alias_id));
				busy(imp, true);
				note('[data-contacts-import-note]', 'Importing…');
				window.joineryApi.postForm('mailbox/contacts_import', fd).then(function (d) {
					d = d || {};
					note('[data-contacts-import-note]', 'Imported ' + (d.imported || 0) + ', skipped ' + (d.skipped || 0) + '. Reloading…');
					setTimeout(reload, 900);
				}, function (e) {
					busy(imp, false);
					note('[data-contacts-import-note]', (e && e.message) || 'The contacts could not be imported.');
				});
			});
		}

		// Download: the file comes back in the API response and is handed to the
		// browser as a blob, so nothing is written on the server.
		document.querySelectorAll('[data-contacts-export]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				btn.disabled = true;
				note('[data-contacts-export-note]', '');
				window.joineryApi.post('mailbox/contacts_export', {
					alias_id: String(cfg.alias_id),
					format: btn.getAttribute('data-contacts-export'),
				}).then(function (d) {
					btn.disabled = false;
					var url = URL.createObjectURL(new Blob([d.content], { type: d.content_type }));
					var a = document.createElement('a');
					a.href = url;
					a.download = d.filename;
					document.body.appendChild(a);
					a.click();
					a.remove();
					setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
				}, function (e) {
					btn.disabled = false;
					note('[data-contacts-export-note]', (e && e.message) || 'The contacts could not be downloaded.');
				});
			});
		});

		var dialog = document.querySelector('[data-contacts-dialog]');
		var edit = document.getElementById('contact-edit-form');
		if (!dialog || !edit) return;
		var idField = edit.querySelector('[name="edit_contact_id"]');
		var nameField = edit.querySelector('[name="edit_contact_name"]');
		var addrField = edit.querySelector('[name="edit_contact_email"]');

		function openFor(row) {
			idField.value = row.getAttribute('data-contact-id');
			nameField.value = row.getAttribute('data-name') || '';
			addrField.value = row.getAttribute('data-address') || '';
			note('[data-contacts-edit-note]', '');
			busy(edit, false);
			dialog.showModal();
			(nameField.value ? addrField : nameField).focus();
		}

		document.querySelectorAll('[data-contacts-edit]').forEach(function (btn) {
			btn.addEventListener('click', function () { openFor(btn.closest('.mbx-cp-row')); });
		});
		dialog.querySelector('[data-contacts-cancel]').addEventListener('click', function () { dialog.close(); });

		edit.addEventListener('submit', function (ev) {
			ev.preventDefault();
			busy(edit, true);
			note('[data-contacts-edit-note]', 'Saving…');
			window.joineryApi.post('mailbox/contact_save', {
				contact_id: idField.value,
				name: nameField.value,
				address: addrField.value.trim(),
			}).then(reload, function (e) {
				busy(edit, false);
				note('[data-contacts-edit-note]', (e && e.message) || 'The contact could not be saved.');
			});
		});

		dialog.querySelector('[data-contacts-delete]').addEventListener('click', function () {
			var who = nameField.value || addrField.value;
			var ask = window.JoineryModal && window.JoineryModal.confirmAsync
				? window.JoineryModal.confirmAsync('Delete ' + who + ' from your contacts?')
				: Promise.resolve(window.confirm('Delete ' + who + ' from your contacts?'));
			ask.then(function (yes) {
				if (!yes) return;
				note('[data-contacts-edit-note]', 'Deleting…');
				window.joineryApi.post('mailbox/contact_delete', { contact_id: idField.value }).then(reload, function (e) {
					note('[data-contacts-edit-note]', (e && e.message) || 'The contact could not be deleted.');
				});
			});
		});

		// Arriving from the mail page's pencil beside a contact.
		if (cfg.edit_id) {
			var row = document.querySelector('.mbx-cp-row[data-contact-id="' + parseInt(cfg.edit_id, 10) + '"]');
			if (row) {
				row.scrollIntoView({ block: 'center' });
				openFor(row);
			}
		}
	});
})();
