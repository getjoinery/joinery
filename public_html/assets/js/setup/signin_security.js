/*
 * The sign-in security step: adding a passkey (includes/setup_steps/signin_security.php).
 * Loaded by views/setup.php for this step.
 *
 * @version 1.4 - a confirmation that lapsed while the passkey was made is asked for again, not passed over
 * @version 1.3 - that question can be skipped, and says what happens then
 * @version 1.2 - asks for a way into the vault only when the new passkey made a key to wrap
 * @version 1.1 - passkey only: the backup-codes screen is gone with the authenticator app
 */
document.addEventListener('DOMContentLoaded', function () {
	var btn = document.getElementById('setup-pk-add');
	var hint = document.getElementById('setup-pk-hint');
	if (!btn) { return; }
	if (!window.JoineryPasskeys || !JoineryPasskeys.isSupported()) {
		btn.disabled = true;
		var pwRow = document.getElementById('setup-pk-password-row');
		if (pwRow) { pwRow.style.display = 'none'; }
		hint.textContent = window.isSecureContext
			? 'This browser does not support passkeys. Try another browser, or set up an authenticator app from your security page.'
			: 'Passkeys only work on the secure version of the site — finish the "Secure connection" step first.';
		return;
	}
	btn.addEventListener('click', async function () {
		hint.textContent = '';
		btn.disabled = true;
		try {
			var body = {};
			var pw = document.getElementById('setup-pk-password');
			if (pw) { body.current_password = pw.value; }
			var opts = await joineryApi.post('passkey_register_options', body);
			if (opts.second_factor_required) {
				// Confirm with the second factor this account has (its
				// authenticator app, before any passkey), then come back here.
				hint.textContent = 'Taking you to confirm with your second factor…';
				window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/setup?step=signin_security');
				return;
			}
			var credential = await JoineryPasskeys.register(opts.options);
			// If a vault already exists, the creation just derived its key and
			// the verify can write the wrapping when an unlocker the vault
			// already has confirms it — the same activation the security page
			// runs. Best-effort: backing out leaves the passkey enrolled and
			// the security page can finish it, as it does for a key that makes
			// no secret until it is used (most security keys).
			var madeKey = !!(((credential.clientExtensionResults || {}).prf || {}).results || {}).first;
			var unlocker = null;
			if (madeKey && window.JoineryVaultLock && window.JoineryVaultLock.collectUnlocker) {
				try {
					unlocker = await JoineryVaultLock.collectUnlocker('to let the new passkey open your vault',
						'Don\'t have one? Choose Skip: the passkey is still added and signs you in, and can be activated for your vault later.');
				} catch (e) { unlocker = null; }
			}
			var res = await joineryApi.post('passkey_register_verify', {
				credential: credential,
				label: 'Added during setup',
				unlocker: unlocker
			});
			if (res.second_factor_required) {
				// The confirmation lapsed while the passkey was made: nothing was saved.
				throw new Error('That took too long, so the passkey was not added. Choose Add a passkey to try again.');
			}
			window.location = '/setup?step=signin_security';
		} catch (e) {
			hint.textContent = e.message || 'The passkey could not be added.';
			btn.disabled = false;
		}
	});
});
