/*
 * The shell publish command on the Upgrades page: the publisher's command
 * line with the notes box's text in it, single-quoted for the shell, and a
 * Copy button for it.
 *
 * @version 1.0
 */
(function () {
	var pre = document.getElementById('shell_publish_command');
	if (!pre) return;
	var box = document.querySelector(pre.getAttribute('data-notes'));
	var copy = document.getElementById('shell_publish_copy');
	var status = document.getElementById('shell_publish_copy_status');
	function quote(text) {
		return "'" + text.replace(/'/g, "'\\''") + "'";
	}
	function update() {
		pre.textContent = pre.getAttribute('data-base') + ' ' + quote(box ? box.value.trim() : '');
	}
	if (box) box.addEventListener('input', update);
	update();
	copy.addEventListener('click', function () {
		if (box && box.value.trim() === '') {
			status.textContent = 'Write the notes first.';
			return;
		}
		navigator.clipboard.writeText(pre.textContent).then(function () {
			status.textContent = 'Copied.';
		}, function () {
			status.textContent = 'Copy failed: select the command and copy it by hand.';
		});
	});
})();
