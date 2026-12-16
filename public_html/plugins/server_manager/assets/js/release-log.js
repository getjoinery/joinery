/**
 * Log entries we did not publish (plugins/server_manager/views/admin/release_log.php).
 *
 * Recording an explanation needs a second factor just confirmed. The forms are
 * marked data-stepup; the passkey script confirms one in place before it posts,
 * and carries what was typed across a trip to /profile/verify-stepup.
 *
 * @version 1.0
 */
(function () {
	'use strict';
	var el = document.getElementById('release-log-config');
	var cfg = null;
	try { cfg = el ? JSON.parse(el.textContent) : null; } catch (e) { cfg = null; }
	if (cfg && window.JoineryPasskeys && window.JoineryPasskeys.confirmForms) {
		window.JoineryPasskeys.confirmForms(cfg.stepup || { needed: false, passkey: false });
	}
})();
