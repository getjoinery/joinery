/*
 * The Auto-notes button (includes/ReleaseNotesDrafter.php): drafts release
 * notes into the box its data-target names. data-through, when set, is the
 * version the draft runs to; data-node, when set, the managed node whose
 * publish it drafts.
 *
 * @version 1.2 - data-node: another node's publish
 * @version 1.1 - a filled box says so (an input event), so what reads it follows
 * @version 1.0
 */
(function () {
	var btn = document.getElementById('auto_notes_btn');
	var status = document.getElementById('auto_notes_status');
	if (!btn) return;
	var box = document.querySelector(btn.getAttribute('data-target'));
	btn.addEventListener('click', function () {
		btn.disabled = true;
		status.textContent = 'Writing a draft…';
		var params = {};
		if (btn.getAttribute('data-through')) params.through = btn.getAttribute('data-through');
		if (btn.getAttribute('data-node')) params.node_id = parseInt(btn.getAttribute('data-node'), 10);
		window.joineryApi.post('server_manager/release_notes_draft', params).then(function (data) {
			if (data && data.ok) {
				box.value = data.notes;
				box.dispatchEvent(new Event('input', { bubbles: true }));
				status.textContent = 'Drafted from ' + data.source + ' by ' + data.model + '. Read it over before publishing.';
			} else {
				status.textContent = (data && data.message) || 'No draft came back.';
			}
		}).catch(function (err) {
			status.textContent = 'The draft failed: ' + err.message;
		}).then(function () {
			btn.disabled = false;
		});
	});
})();
