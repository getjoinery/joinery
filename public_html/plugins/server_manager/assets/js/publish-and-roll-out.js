/*
 * Publish and roll out (views/admin/publish_upgrade.php): one press drafts the
 * release notes with the Auto-notes call (ReleaseNotesDrafter), puts them in
 * its form, and posts it: the publish form's own post, rolled out as far as the boxes in it say.
 * data-through, when set, is the version the draft runs to.
 *
 * @version 1.0
 */
(function () {
	var btn = document.getElementById('one_press_btn');
	var status = document.getElementById('one_press_status');
	if (!btn) return;
	var form = document.getElementById(btn.getAttribute('data-form'));
	if (!form) return;
	btn.addEventListener('click', function () {
		btn.disabled = true;
		status.textContent = 'Writing the release notes…';
		var through = btn.getAttribute('data-through');
		window.joineryApi.post('server_manager/release_notes_draft', through ? { through: through } : {}).then(function (data) {
			if (!(data && data.ok && data.notes)) {
				status.textContent = ((data && data.message) || 'No notes came back.') + ' Nothing was published.';
				btn.disabled = false;
				return;
			}
			form.querySelector('[name="release_notes"]').value = data.notes;
			status.textContent = 'Notes written by ' + data.model + '. Publishing…';
			// requestSubmit: the form's own submit listeners (validation, a step-up) still run.
			form.requestSubmit();
		}).catch(function (err) {
			status.textContent = 'The notes could not be written (' + err.message + '). Nothing was published.';
			btn.disabled = false;
		});
	});
})();
