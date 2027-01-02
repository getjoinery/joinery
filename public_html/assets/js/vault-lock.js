/**
 * Vault lock chip (docs/sealed_vault.md § The lock chip).
 *
 * The platform-wide "you're locked" idiom: every signed-in page for a user
 * with a set-up server-custody vault shows a padlock in a fixed place —
 * closed while the vault is locked (click runs the unlock ceremony right
 * there: a passkey, the passphrase or a recovery code, whichever it has), open while an unlock window is live (click opens a
 * small popover with a Lock now control). PublicPageBase includes this script
 * only when the user's vault exists and emits
 * <meta name="joinery-vault" content="locked|open" data-idle-minutes="30">.
 *
 * Mounting: the chip renders into the page's [data-vault-lock-slot] element
 * (the core page classes emit one in their header icon cluster); a theme
 * without a slot gets a fixed-position chip in the bottom-right corner
 * instead, so the idiom holds on every theme with zero theme work.
 *
 * Events (the cross-surface contract):
 *  - 'joinery:vault-unlocked' — dispatched on document after any successful
 *    unlock ceremony. The chip flips open; vault-presence starts beating; any
 *    consumer surface (mail reader, etc.) may refresh sealed placeholders.
 *  - 'joinery:vault-locked' — dispatched after any explicit lock, and by
 *    vault-presence when a heartbeat learns the window ended elsewhere. The
 *    chip flips closed; consumer surfaces re-seal their content.
 *
 * Ceremony surface for consumers: JoineryVaultLock.unlock() resolves true on
 * success (alerting on failure), JoineryVaultLock.lock() ends the window —
 * both keep the chip and events in sync, so page code should always go
 * through them rather than calling the vault actions directly.
 * JoineryVaultLock.collectUnlocker(purpose) gathers the fresh unlocker every
 * enrolment must present in its own request (adding a passkey, a bypass
 * phrase, new recovery codes): a wrapping is produced only in the request
 * that proved it may be (specs/unseal_daemon.md B1). Where the enrolment goes
 * on without one, the caller passes a second argument saying what happens then:
 * it is shown, and the way out reads Skip. confirmWithPasskey(), offered while
 * passkeyOpens(status), gathers a passkey's answer that is the step-up of the
 * same request too, for a change that owes both.
 *
 * One chip, one vault (specs/one_vault_experience.md § R3): it reads open
 * only while the account vault's window is open (when there is one) and every
 * browser-held vault that should be — the root (data-root-vault="1") and each
 * one the page reads (JoinerySealed.want). Its menu is one line: Unlock runs
 * the one ceremony, Lock now locks everything. The meta's data-server-vault="0"
 * means this person has no account vault: the chip then shows only while a
 * browser-held vault is open. It follows 'joinery:vault-scope-unlocked' /
 * 'joinery:vault-scope-locked' for those.
 *
 * @version 3.0 - a locked chip whose vault is still open in a mail program or on a phone shows its menu, with Lock now for them
 * @version 2.9 - Unlock says so before the last recovery code is spent; codes whose answer was lost are marked as
 *   uncertain; a Lock that failed says it failed
 * @version 2.8 - confirmWithPasskey(): one touch confirms a sensitive change and opens the vault for it
 * @version 2.7 - collectUnlocker() says what happens without one, where the enrolment goes on, and offers Skip
 * @version 2.6 - unlock() resolves once the root has learned the passkey, so a page redrawn after it shows that; the
 *   root also learns a passkey that returns one output at a time, by one more touch
 * @version 2.5 - a signed-out unlock goes to sign-in with a return to this page (joineryApi.signInUrl)
 * @version 2.4 - v1 retired (v1_key_retirement WP2): no rotation_required answer to handle
 * @version 2.3 - a vault that owes a key rotation still opens its root from the same touch, so the
 *   rotation can run (specs/post_quantum_sealing.md R7)
 * @version 2.2 - the one unlock finishes: a vault set up before the root (no root wrapping) is
 *   opened by its own ceremony once more, with a line saying why, and joins the root
 * @version 2.1 - a passkey catching up on the root can prove the vault with a recovery code or the
 *   passphrase, not only with a passkey the root knows (which lives on the device the root was made on)
 * @version 2.0 - the one vault: one unlock opens the account vault, the root and every browser-held vault;
 *   one line in the menu; Lock now locks everything; the server gets KEKs, never a code or a phrase
 * @version 1.7 - the open popover names the programs reading through this unlock ("Also
 *   unlocked for: Laptop (Mail apps), until Oct 18") from vault_status.borrowed
 * @version 1.6 - the chip reads open only when every vault the page needs is open
 *   (JoinerySealed.want); its menu offers Unlock for each one still shut
 * @version 1.5 - a bypass phrase or recovery code opens the vault on its own, with no step-up page
 * @version 1.4 - unlock() offers every method the vault has, not only a passkey
 * @version 1.3 - one chip for the server window and browser-held vaults
 * @version 1.2 - collectUnlocker(): the shared "confirm it's you" step for enrolments
 * @version 1.1
 */
(function () {
	'use strict';

	if (window.JoineryVaultLock) { return; }

	var meta = document.querySelector('meta[name="joinery-vault"]');
	var state = meta && meta.getAttribute('content') === 'open' ? 'open' : 'locked';
	var idleMinutes = meta ? parseInt(meta.getAttribute('data-idle-minutes'), 10) || 30 : 30;
	var serverVault = !meta || meta.getAttribute('data-server-vault') !== '0';
	var rootVault = !!meta && meta.getAttribute('data-root-vault') === '1';
	// Locked in this browser, open in a mail program or on a phone.
	var openElsewhere = !!meta && meta.getAttribute('data-borrowed') === '1';
	var chip = null;
	var popover = null;
	var busy = false;

	var ICON_LOCKED = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
	var ICON_OPEN = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/></svg>';

	function api(action, payload) {
		return window.joineryApi.post(action, payload || {});
	}

	// What the vault can be opened with, from vault_status.
	function choicesFor(status) {
		var choices = [];
		if (status.passkey_wrapping_count > 0 && window.JoineryPasskeys) { choices.push('passkey'); }
		if (status.has_passphrase) { choices.push('passphrase'); }
		if (status.unused_recovery_code_count > 0) { choices.push('code'); }
		return choices;
	}

	function keyringReady() {
		return !!(window.VaultKeyring && VaultKeyring.passkeyUnlock && window.VaultCrypto && window.JoinerySealed);
	}

	// Run the one unlock (specs/one_vault_experience.md § R3); resolves true on
	// success. THE shared ceremony: one touch opens the account vault, the root
	// vault from the same touch, and through the root every browser-held vault
	// — consumer surfaces delegate here so every unlock updates the chip and
	// announces itself. It offers what the vault has (a passkey, the
	// passphrase, a recovery code), the same choices collectUnlocker() does.
	// The server is sent the account half of a KEK, never a code or a phrase.
	async function unlock(opts) {
		opts = opts || {};
		if (busy) { return false; }
		if (!window.JoineryModal) {
			alert('Unlocking is unavailable on this page.');
			return false;
		}
		if (!keyringReady()) {
			JoineryModal.alert('This page could not load what unlocking needs. Reload it and try again.');
			return false;
		}
		busy = true;
		if (chip) { chip.classList.add('jy-vault-lock--busy'); }
		try {
			var status = await api('vault_status', {});
			if (!status || !status.set_up) { throw new Error('Set up your vault first, on your security page.'); }
			var choices = choicesFor(status);
			if (!choices.length) {
				throw new Error('Nothing can unlock your vault here: it has no working passkey, passphrase or recovery code.');
			}
			var method = choices.length === 1 ? choices[0]
				: await chooseUnlocker(opts.reason ? opts.reason : 'to unlock your vault', choices);
			if (!method) { return false; }
			var res, root = null, heal = null, codes = null;
			if (method === 'passkey') {
				var r = await VaultKeyring.passkeyUnlock(status);
				res = r.res;
				root = r.rootSession;
				codes = r.codes;
				if (!root && status.root && status.root.set_up) {
					if (r.second) {
						root = await VaultKeyring.openRoot(status.root, await VaultCrypto.kekFromPrf(r.second), 'passkey', r.credentialId);
						// This passkey opens the account vault but not yet the root:
						// once the root is open another way, it learns this one.
						if (!root) { heal = { credentialId: r.credentialId, second: r.second }; }
					} else if (rootKnows(status, r.credentialId)) {
						// An authenticator that returns one output: a second touch for the root.
						try {
							var d = await VaultKeyring.rootPasskeyKek(r.credentialId);
							root = await VaultKeyring.openRoot(status.root, d.kek, 'passkey', d.credentialId);
						} catch (e) { root = null; }
					} else {
						// The same, not known to the root yet: its second touch comes
						// once the root is open and can learn it.
						heal = { credentialId: r.credentialId, second: null };
					}
				}
			} else if (method === 'passphrase') {
				var phrase = await JoineryModal.promptAsync('Enter your passphrase:',
					{ inputType: 'password', confirmLabel: 'Unlock', confirmStyle: 'primary' });
				if (!phrase) { return false; }
				var p = await VaultKeyring.passphraseUnlock(status, phrase);
				res = p.res;
				root = p.rootSession;
			} else {
				// Each way of adding a way in wants one of its own beside it, so an
				// open vault does not help somebody whose last code opened it.
				if (status.unused_recovery_code_count === 1 && !status.has_passphrase && !await JoineryModal.confirmAsync(
						'This is your last recovery code, and unlocking uses it up. If you still have a passkey that opens your vault, go on. '
						+ 'If you have lost it, stop here: after this nothing could open your vault again. Use the code on your Security page '
						+ 'instead, to make new recovery codes or to activate a new passkey.',
						{ confirmLabel: 'Unlock anyway', cancelLabel: 'Stop' })) { return false; }
				var code = await JoineryModal.promptAsync('Enter a recovery code. The code is used up by this:',
					{ confirmLabel: 'Unlock', confirmStyle: 'primary' });
				if (!code) { return false; }
				var c = await VaultKeyring.codeUnlock(status, code);
				res = c.res;
				root = c.rootSession;
			}
			if (res && res.success === false) { throw new Error(res.message || 'Unlock failed.'); }
			setState('open');
			document.dispatchEvent(new CustomEvent('joinery:vault-unlocked'));

			if (!root && heal) { root = await openRootAnotherWay(status, heal.credentialId); }
			if (root) {
				JoinerySealed.adopt(VaultKeyring.ROOT, root);
				if (heal && (heal.second || await JoineryModal.confirmAsync(
						'Last step: use the same passkey once more, so it opens everything on its own from here on.',
						{ confirmLabel: 'Continue', cancelLabel: 'Not now', confirmStyle: 'primary' }))) {
					await VaultKeyring.addRootPasskey(root, heal.credentialId, heal.second).catch(function () { /* asks again next time */ });
				}
				await JoinerySealed.openAllThroughRoot(status.content || {});
				await joinStragglers();
			}
			render();
			if (codes) {
				await VaultKeyring.showRecoveryCodes(VaultKeyring.ROOT, 'vault', codes,
					(res.unconfirmed ? VaultKeyring.CODES_UNCONFIRMED : '') + 'Your vault has new recovery codes: one set now opens all of it, including end-to-end content. '
					+ 'Your old codes no longer work. This is the only time these are shown. Download them, or copy them somewhere safe and type the last one below.');
			}
			if (res && res.passphrase_removed) {
				JoineryModal.alert('Your passphrase was removed: your passkey can hold your key, and your recovery codes cover a lost device.'
					+ (res.phones_removed && res.phones_removed.length
						? ' These phones were set up with it and have to be set up again in the app: ' + res.phones_removed.join(', ') + '.' : ''));
			} else if (res && res.regenerate_recommended) {
				JoineryModal.alert('Unlocked. Fewer than 3 unused recovery codes remain — make a new set on your security page.');
			}
			return true;
		} catch (e) {
			if (e && (e.signedOut || e.status === 401)) {
				// The session is gone (idle past expiry, no remember-me) — the
				// transport's stale-token retry already ran, so this denial is
				// real. Unlocking needs a signed-in session; go get one, and come
				// back here after it.
				window.location.href = joineryApi.signInUrl();
				return false;
			}
			JoineryModal.alert(e.message || 'Could not unlock your vault.');
			return false;
		} finally {
			busy = false;
			if (chip) { chip.classList.remove('jy-vault-lock--busy'); }
		}
	}

	// Whether the root vault has a key for this passkey (its WebAuthn id).
	function rootKnows(status, credentialId) {
		return ((status.root || {}).wrappings || []).some(function (w) {
			return w.unlocker_type === 'passkey' && w.credential_id === credentialId;
		});
	}

	// A vault this page reads that was set up before the root existed has no
	// root wrapping, so the root cannot open it (specs/one_vault_experience.md
	// § D3): its own ceremony opens it once more, with a line saying why, and
	// JoinerySealed.session() then teaches it to the root, so the next unlock
	// is one touch. Without this the chip read "partly locked" and its Unlock
	// reran the account unlock forever, never reaching the older vault. A
	// scope whose own ceremony is already under way — the one that ran this
	// unlock from inside its session() — is skipped, so nothing waits on
	// itself; a cancelled ceremony leaves that vault shut and the chip says so.
	async function joinStragglers() {
		if (!window.JoinerySealed || !JoinerySealed.session) { return; }
		var shut = clientShut().filter(function (s) {
			return s !== VaultKeyring.ROOT && !(JoinerySealed.isPending && JoinerySealed.isPending(s));
		});
		for (var i = 0; i < shut.length; i++) {
			try {
				await JoinerySealed.session(shut[i], { reason: 'once more: it was set up before your vault became one, and this unlock joins it' });
			} catch (e) { /* cancelled or failed: it stays shut, and the chip says so */ }
		}
	}

	// The passkey opened the account vault but not the root: it was enrolled
	// before the root existed, or its root wrapping is bad (§ D9). The root
	// was made on some other device, under that device's passkey, so offer
	// every way the root opens WITHOUT this passkey: a recovery code (the
	// root always carries the account's codes, and the person was handed
	// them where the root was made), the passphrase where one exists, and a
	// passkey the root already knows. Once the root is open, the caller
	// teaches it this passkey and it opens everything from then on. A wrong
	// code or phrase comes back to this choice; Not now leaves the root shut
	// until the next unlock asks again.
	async function openRootAnotherWay(status, failedCredentialId) {
		var rootSt = status.root || {};
		var ws = rootSt.wrappings || [];
		var has = function (type) {
			return ws.some(function (w) {
				return w.unlocker_type === type && !(type === 'recovery' && w.is_used)
					&& !(type === 'passkey' && w.credential_id === failedCredentialId);
			});
		};
		var ways = [];
		if (has('recovery')) { ways.push({ method: 'code', label: 'Use a recovery code' }); }
		if (has('passphrase')) { ways.push({ method: 'passphrase', label: 'Use my passphrase' }); }
		if (has('passkey') && window.JoineryPasskeys) { ways.push({ method: 'passkey', label: 'Use another passkey' }); }
		if (!ways.length) {
			JoineryModal.alert('Your vault is open, but this passkey cannot open its end-to-end content, '
				+ 'and nothing else on this account can open it either.');
			return null;
		}
		var intro = 'Your vault is open, but this passkey cannot yet open its end-to-end content. '
			+ 'Confirm once, another way, that this vault is yours';
		if (has('passkey')) { intro += ': with a recovery code, or with the passkey on the device where your recovery codes were shown'; }
		intro += '. After that, this passkey opens everything on its own.';
		for (;;) {
			var method = await new Promise(function (resolve) {
				var picked = null;
				var text = document.createElement('p');
				text.textContent = intro;
				var buttons = ways.map(function (w, i) {
					return { label: w.label, style: i === 0 ? 'primary' : 'secondary', onClick: function () { picked = w.method; } };
				});
				buttons.push({ label: 'Not now', style: 'secondary' });
				var handle = JoineryModal.open(text, { buttons: buttons });
				handle.dialog.addEventListener('close', function () { resolve(picked); }, { once: true });
			});
			if (!method) { return null; }
			var value = null;
			if (method === 'code') {
				value = await JoineryModal.promptAsync('Enter a recovery code. It is not used up by this: it only shows the codes are yours.',
					{ confirmLabel: 'Continue', confirmStyle: 'primary' });
				if (!value) { continue; }
			} else if (method === 'passphrase') {
				value = await JoineryModal.promptAsync('Enter your passphrase:',
					{ inputType: 'password', confirmLabel: 'Continue', confirmStyle: 'primary' });
				if (!value) { continue; }
			}
			var root = null;
			try {
				root = await VaultKeyring.openRootWith(status, method, value);
			} catch (e) {
				root = null;
			}
			if (root) { return root; }
			await JoineryModal.alertAsync(method === 'code' ? 'That code does not open your vault. Check it and try again.'
				: method === 'passphrase' ? 'That passphrase does not open your vault.'
				: 'That passkey does not open it either.');
		}
	}

	// A fresh unlocker for an enrolment. Resolves {credential} (a vault-kek
	// assertion from a passkey that already unlocks the vault), {passphrase_kek}
	// or {code_kek} (the account half, derived here: the phrase and the code
	// never leave the browser), which the caller sends as `unlocker` beside its
	// own request — or null when the person backed out of the prompt. The root
	// vault opens on the way where it can (JoinerySealed.rootSession()), for an
	// enrolment that also changes the root. `purpose` reads in the prompts: "to
	// let this passkey open your vault".
	async function collectUnlocker(purpose, without) {
		var cancelLabel = without ? 'Skip' : 'Cancel';
		var ending = without ? ' ' + without : '';
		if (!window.JoineryModal) { throw new Error('Confirming is unavailable on this page.'); }
		if (!keyringReady()) { throw new Error('This page could not load what confirming needs. Reload it and try again.'); }
		var status = await api('vault_status', {});
		if (!status || !status.set_up) { throw new Error('Set up your vault first.'); }
		var choices = choicesFor(status);
		if (!choices.length) {
			throw new Error('Nothing can confirm this: your vault has no working passkey, passphrase or recovery code.');
		}
		var method = choices.length === 1 ? choices[0] : await chooseUnlocker(purpose, choices, ending, cancelLabel);
		if (!method) { return null; }
		var value = null;
		if (method === 'passphrase') {
			value = await JoineryModal.promptAsync('Enter your passphrase ' + purpose + (without ? '.' + ending : ':'),
				{ inputType: 'password', confirmLabel: 'Continue', confirmStyle: 'primary', cancelLabel: cancelLabel });
			if (!value) { return null; }
		} else if (method === 'code') {
			value = await JoineryModal.promptAsync('Enter a recovery code ' + purpose + '. The code is used up by this' + (without ? '.' + ending : ':'),
				{ confirmLabel: 'Continue', confirmStyle: 'primary', cancelLabel: cancelLabel });
			if (!value) { return null; }
		}
		var got = await VaultKeyring.enrolmentUnlocker(status, method, value);
		if (got.rootSession) { JoinerySealed.adopt(VaultKeyring.ROOT, got.rootSession); }
		return got.unlocker;
	}

	// Whether a passkey opens this vault, going by vault_status.
	function passkeyOpens(status) {
		return !!status && keyringReady() && choicesFor(status).indexOf('passkey') !== -1;
	}

	// One touch for a change that owes a step-up and the vault opened: the
	// unlocker this resolves is taken as both by the action it is sent to
	// (VaultCeremonies::confirmWithUnlocker()). Rejects when none answered.
	async function confirmWithPasskey() {
		var got = await VaultKeyring.enrolmentUnlocker(await api('vault_status', {}), 'passkey', null, true);
		if (got.rootSession) { JoinerySealed.adopt(VaultKeyring.ROOT, got.rootSession); }
		return got.unlocker;
	}

	// One button per method the vault has; resolves the method picked, or null.
	function chooseUnlocker(purpose, choices, ending, cancelLabel) {
		return new Promise(function (resolve) {
			var labels = { passkey: 'Use a passkey', passphrase: 'Use my passphrase', code: 'Use a recovery code' };
			var picked = null;
			var buttons = choices.map(function (c) {
				return { label: labels[c], style: c === 'passkey' ? 'primary' : 'secondary', onClick: function () { picked = c; } };
			});
			buttons.push({ label: cancelLabel || 'Cancel', style: 'secondary' });
			var text = document.createElement('p');
			text.textContent = 'Confirm it’s you ' + purpose + '.' + (ending || '');
			var handle = JoineryModal.open(text, { buttons: buttons });
			handle.dialog.addEventListener('close', function () { resolve(picked); }, { once: true });
		});
	}

	// Lock everything (§ R3): the account vault's window and every vault this
	// browser holds, and announce it.
	async function lock() {
		if (window.JoinerySealed) { JoinerySealed.lockAll(); }
		try {
			await api('vault_lock', {});
		} catch (e) {
			// Signed out: the window went with the session. Anything else: it may
			// still be open there, and the chip must not say otherwise.
			if (!(e && (e.signedOut || e.status === 401))) {
				render();
				JoineryModal.alert('The site could not be reached, so your vault may still be open. Try Lock again. It closes by itself after '
					+ idleMinutes + ' minutes without use.');
				return;
			}
		}
		openElsewhere = false;
		setState('locked');
		// Drawn again even where this browser was locked all along: what was
		// open elsewhere has ended.
		render();
		hidePopover();
		document.dispatchEvent(new CustomEvent('joinery:vault-locked'));
	}

	function setState(next) {
		if (state === next) { return; }
		state = next;
		render();
	}

	// Vaults this browser holds open right now (none on a page without JoinerySealed).
	function clientOpen() {
		return window.JoinerySealed ? JoinerySealed.openScopes() : [];
	}
	// Browser-held vaults that are shut but should be open: the ones this page
	// reads (JoinerySealed.want) and the root, when the person has one.
	function clientShut() {
		if (!window.JoinerySealed || !JoinerySealed.wantedScopes) { return []; }
		var want = JoinerySealed.wantedScopes().slice();
		if (rootVault && want.indexOf('root') < 0) { want.push('root'); }
		return want.filter(function (s) { return !JoinerySealed.isOpen(s); });
	}
	function serverOpen() { return serverVault && state === 'open'; }
	function anyOpen() { return serverOpen() || clientOpen().length > 0; }
	// Open means everything this page reads is open: the server window (when
	// there is a server vault) and every browser-held vault the page named.
	function allOpen() { return anyOpen() && (!serverVault || serverOpen()) && clientShut().length === 0; }
	// Something to list in the menu: an open vault to lock, or a named one to open.
	function hasMenu() { return anyOpen() || clientShut().length > 0 || lockedButOpenElsewhere(); }
	function lockedButOpenElsewhere() { return serverVault && openElsewhere && !serverOpen(); }

	function render() {
		if (!chip) { return; }
		var open = allOpen();
		var partly = !open && anyOpen();
		chip.hidden = !serverVault && !hasMenu();
		chip.setAttribute('data-state', open ? 'open' : 'locked');
		var btn = chip.querySelector('.jy-vault-lock-btn');
		btn.innerHTML = open ? ICON_OPEN : ICON_LOCKED;
		btn.setAttribute('aria-label', open
			? 'Vault unlocked — sealed content is readable. Click for options.'
			: (partly ? 'Vault partly locked — click to unlock the rest'
				: (lockedButOpenElsewhere() ? 'Vault locked here, open elsewhere — click for options' : 'Vault locked — click to unlock')));
		btn.title = open ? 'Vault unlocked' : (partly ? 'Vault partly locked' : (lockedButOpenElsewhere() ? 'Vault locked here, open elsewhere' : 'Unlock your vault'));
		if (!hasMenu()) { hidePopover(); }
		else if (popover && !popover.hidden) { fillPopover(); }
	}

	function hidePopover() {
		if (popover) { popover.hidden = true; }
	}

	function togglePopover() {
		if (!popover) { return; }
		if (popover.hidden) { fillPopover(); }
		popover.hidden = !popover.hidden;
	}

	// One line per vault: its name and what can be done with it now.
	function popLine(name, note, actionLabel, action) {
		var row = document.createElement('div');
		row.className = 'jy-vault-lock-pop-row';
		var text = document.createElement('div');
		text.className = 'jy-vault-lock-pop-name';
		text.textContent = name;
		if (note) {
			var n = document.createElement('span');
			n.className = 'jy-vault-lock-pop-note';
			n.textContent = ' ' + note;
			text.appendChild(n);
		}
		row.appendChild(text);
		var b = document.createElement('button');
		b.type = 'button';
		b.className = 'jy-vault-lock-pop-btn';
		b.textContent = actionLabel;
		b.addEventListener('click', function () {
			b.disabled = true;
			Promise.resolve(action()).finally(function () { b.disabled = false; });
		});
		row.appendChild(b);
		return row;
	}

	// One line for the one vault (§ R3): open or locked, and the one action.
	function fillPopover() {
		popover.innerHTML = '';
		var title = document.createElement('div');
		title.className = 'jy-vault-lock-pop-title';
		title.textContent = 'Your vault';
		popover.appendChild(title);
		var open = allOpen();
		popover.appendChild(open
			? popLine('Vault', '(unlocked)', 'Lock now', lock)
			: popLine('Vault', anyOpen() ? '(partly locked)' : '(locked)', 'Unlock', function () {
				hidePopover();
				return unlock();
			}));
		var body = document.createElement('div');
		body.className = 'jy-vault-lock-pop-body';
		body.textContent = open
			? 'Everything sealed is readable while you’re here. It all locks together after a while away, or when you press Lock now.'
			: 'One unlock opens all of it.';
		popover.appendChild(body);
		if (serverVault && (open || lockedButOpenElsewhere())) { fillBorrowed(); }
	}

	// Programs reading through an unlock (a mail app signed in with an app
	// password borrows one, docs/sealed_vault.md § Borrowed windows) and phones
	// with a window of their own: one line naming each and when it ends. Lock now
	// ends them too, and where this browser is locked the line has its own:
	// whoever lost the phone must not have to unlock first.
	function fillBorrowed() {
		api('vault_status', {}).then(function (status) {
			var list = (status && status.borrowed) || [];
			if (!popover || popover.hidden) { return; }
			if (!list.length) { openElsewhere = false; return; }
			var old = popover.querySelector('.jy-vault-lock-pop-borrowed');
			if (old) { old.remove(); }
			var named = list.map(function (b) {
				var until = b.ends_at
					? ', until ' + new Date(b.ends_at * 1000).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
					: '';
				return b.name + ' (' + b.label + ')' + until;
			}).join('; ') + '.';
			var line;
			if (lockedButOpenElsewhere()) {
				line = popLine('Still unlocked for: ' + named, '', 'Lock now', lock);
				line.classList.add('jy-vault-lock-pop-borrowed');
			} else {
				line = document.createElement('div');
				line.className = 'jy-vault-lock-pop-body jy-vault-lock-pop-borrowed';
				line.textContent = 'Also unlocked for: ' + named;
			}
			popover.appendChild(line);
		}).catch(function () { /* the line is a courtesy; the chip works without it */ });
	}

	function buildChip() {
		chip = document.createElement('div');
		chip.className = 'jy-vault-lock';

		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'jy-vault-lock-btn';
		btn.addEventListener('click', function () {
			// Locked goes straight to the one unlock; open (or partly, or open in
			// a mail program or on a phone) shows the menu with Lock now.
			if (anyOpen() || lockedButOpenElsewhere()) { togglePopover(); }
			else if (serverVault) { unlock(); }
			else if (hasMenu()) { togglePopover(); }
		});
		chip.appendChild(btn);

		popover = document.createElement('div');
		popover.className = 'jy-vault-lock-pop';
		popover.hidden = true;
		chip.appendChild(popover);

		// Click-away closes the popover.
		document.addEventListener('click', function (e) {
			if (popover && !popover.hidden && !chip.contains(e.target)) { hidePopover(); }
		});

		var slot = document.querySelector('[data-vault-lock-slot]');
		if (slot) {
			slot.appendChild(chip);
		} else {
			chip.classList.add('jy-vault-lock--floating');
			document.body.appendChild(chip);
		}
		render();
	}

	// Stay in sync with ceremonies and locks that happen anywhere else on the
	// page (a consumer's own unlock banner, a heartbeat learning the window
	// ended in another session, a browser-held vault opening or locking).
	document.addEventListener('joinery:vault-unlocked', function () { setState('open'); });
	// The account vault's window ending anywhere (Lock now in another tab, its
	// idle lock) ends the browser-held ones here too: they lock together.
	document.addEventListener('joinery:vault-locked', function () {
		if (window.JoinerySealed) { JoinerySealed.lockAll(); }
		setState('locked');
	});
	document.addEventListener('joinery:vault-scope-unlocked', render);
	document.addEventListener('joinery:vault-scope-locked', render);
	document.addEventListener('joinery:vault-scope-wanted', render);

	window.JoineryVaultLock = {
		unlock: unlock,
		lock: lock,
		collectUnlocker: collectUnlocker,
		passkeyOpens: passkeyOpens,
		confirmWithPasskey: confirmWithPasskey,
		state: function () { return state; }
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', buildChip);
	} else {
		buildChip();
	}
})();
