/**
 * VaultKeyring - the Sealed Vault's shared client-custody enrollment, unlock,
 * and recovery ceremony, orchestrating VaultCrypto against the core
 * vault_client_* server actions.
 *
 * Scope-parameterized: the password manager drives it with scope 'passwords',
 * Drive will drive it with scope 'drive'. Nothing here knows about passwords or
 * files - it manages the vault IDENTITY (the keypair and its unlockers). What a
 * consumer seals with the unlocked secret key (a store DEK, a per-file key) is
 * the consumer's concern; this module just hands back an unlocked session.
 *
 * Zero-knowledge is preserved end to end: KEKs are derived here and used here;
 * the secret key is unwrapped here; only opaque wrapped blobs cross to the
 * server. A passkey's PRF output is read locally and never posted.
 *
 * ensureUnlocked(scope, opts) is the one ceremony every consumer uses: it
 * reads the scope's status and runs setup (with the recovery codes and their
 * proof), unlock, or nothing, as steps inside one JoineryModal, and resolves an
 * unlocked session. JoinerySealed calls it and holds the session; a page never
 * builds its own setup or unlock dialog.
 *
 * Depends on VaultCrypto (assets/js/vault-crypto.js), JoineryPasskeys
 * (assets/js/passkeys.js), joineryApi (assets/js/joinery-api.js), and for
 * ensureUnlocked() JoineryModal (assets/js/base.js).
 *
 * @version 1.21 - passphraseAccountKeks(): a phrase's account half, for a page that holds only the salt
 * @version 1.20 - a phrase with an accent opens from every keyboard (VaultCrypto.passphraseForms()); a new one is set
 *   in its composed form
 * @version 1.19 - a passphrase is hashed only with settings VaultCrypto.vaultKdfParams() lets through; a browser that
 *   could not load the encryption is told to reload first
 * @version 1.18 - a right recovery code whose use could not be recorded says so, not that the code is wrong
 * @version 1.17 - sendCodes(): new recovery codes are shown even when the server's answer to them was lost
 * @version 1.16 - a second touch for the root asks only the passkey that just answered; the root learns a passkey that
 *   returns one output at a time
 * @version 1.15 - tryProve(): a server that will not make a challenge stops the change, loudly (a site
 *   fault); only a browser that cannot answer one goes on without a proof (reviewer2 WP2 point 5)
 * @version 1.14 - prove()/tryProve() and a session's answerProof(): the vault proof a change that weakens a
 *   Fortress fact carries (FortressProof); createThroughRoot() sends the root's proof of the new key
 * @version 1.13 - provenSession(): a session is opened only on the public key its own secret gives; a key
 *   the server named that the opened secret does not own is refused, before a recovery code is spent
 * @version 1.12 - v1 retired (v1_key_retirement WP2): no rotation_required answer or redirect, no
 *   rootKeyReplacement() (only an old X25519 root needed one)
 * @version 1.11 - a passphrase is at least 12 characters, as SealedBox::PASSPHRASE_MIN_CHARS says (it said 10)
 * @version 1.10 - replacementCodes() names the root key its twins are wrapped under (public_key), which the
 *   server checks against the root's current key
 * @version 1.9 - rotationAware(): an unlock the server refuses for a rotation owed still opens the root
 * @version 1.8 - rootKeyReplacement(): the root vault's new key for the account rotation; a server answer of rotation_required (an old X25519 vault key) sends the unlock to the Security page;
 *   a content vault on an old key opens only to be rotated (specs/post_quantum_sealing.md R7)
 * @version 1.7 - session.mac() and session.derivedPublicKey(): the relay pin
 * @version 1.6 - rotationPlan() for a vault that opens through the root: one `root` wrapping,
 *   no codes, no taps; pendingStatus() exported for finishing its rotation
 * @version 1.5 - openRootWith(): a code, the phrase or another passkey opens the root for a passkey
 *   that is catching up, with nothing posted (the code stays unused, no window is ended)
 * @version 1.4 - the one vault: the root, one touch, one set of codes, content vaults through the root
 * @version 1.3 - rotationPlan()/showRecoveryCodes()/sessionFrom() for a key rotation;
 *   ensureUnlocked({pending}) opens a rotation's new key; buildWrappings() shared with setup
 * @version 1.2 - a close during the recovery-codes step re-opens it (setup is already
 *   committed, so the ceremony never rejects after it); has_second_factor note at setup
 * @version 1.1 - ensureUnlocked(): the setup / recovery / unlock ceremony in core
 * @version 1.0
 */
window.VaultKeyring = (function () {
	'use strict';

	var CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
	var RECOVERY_CODE_CHARS = 26;   // ~130 bits at 5 bits/char
	var DEFAULT_RECOVERY_COUNT = 10;

	// The row-binding AD for a client-custody wrapping. Stable and reconstructable
	// at unlock from scope + unlocker (never the row id), so wrapping happens
	// before the row exists - no two-phase insert.
	function adFor(scope, type, credentialId) {
		if (type === 'passkey') return 'vault:' + scope + ':passkey:' + credentialId;
		return 'vault:' + scope + ':' + type;
	}

	function generateRecoveryCode() {
		var bytes = VaultCrypto.randomBytes(RECOVERY_CODE_CHARS);
		var out = '';
		for (var i = 0; i < RECOVERY_CODE_CHARS; i++) {
			out += CROCKFORD[bytes[i] & 31];
			if (i % 4 === 3 && i !== RECOVERY_CODE_CHARS - 1) out += '-';
		}
		return out;
	}

	function api(action, body) {
		return joineryApi.post(action, body || {});
	}

	// An unlocked session: the vault secret key held in a closure, plus the ops a
	// consumer needs. lock() zeroes the key bytes. No plaintext lives here; the
	// consumer holds its own DEK/plaintext and discards it on lock too.
	function makeSession(scope, secretKeyBytes, publicKeyB64) {
		var secret = secretKeyBytes;   // Uint8Array; nulled on lock()
		return {
			scope: scope,
			publicKey: publicKeyB64,
			locked: function () { return secret === null; },
			// open a blob sealed to this vault's public key (e.g. the store DEK)
			openSealed: function (blob) {
				if (secret === null) return Promise.reject(new Error('Vault is locked.'));
				return VaultCrypto.openFromSecretKey(blob, secret, publicKeyB64);
			},
			// seal bytes to a public key (this vault's own, or a share recipient's)
			sealTo: function (bytes, publicKeyB64Target) {
				return VaultCrypto.sealToPublicKey(bytes, publicKeyB64Target || publicKeyB64);
			},
			// Seal the vault's own SECRET key to another public key — the device
			// handoff. This is the one operation that lets the vault identity
			// itself leave this browser, so it stays inside the session closure
			// rather than exposing the raw bytes to the caller: a consumer can
			// hand the key to a device it names, and cannot read it.
			//
			// The recipient (a sync client with its private half in the OS
			// keychain) opens the result and can then unwrap file keys exactly as
			// the browser does.
			sealSecretKeyTo: function (targetPublicKeyB64) {
				if (secret === null) return Promise.reject(new Error('Vault is locked.'));
				if (!targetPublicKeyB64) return Promise.reject(new Error('No recipient key to seal to.'));
				return VaultCrypto.sealToPublicKey(secret, targetPublicKeyB64);
			},
			// re-wrap the secret key under a fresh KEK (adding an unlocker)
			wrapUnder: function (kek, type, credentialId) {
				if (secret === null) return Promise.reject(new Error('Vault is locked.'));
				return VaultCrypto.wrapSecretKey(secret, kek, adFor(scope, type, credentialId));
			},
			// The root vault only: the key a content vault's `root` wrapping is
			// under (specs/one_vault_experience.md § R2). The root's secret
			// never leaves this closure; each content vault gets its own key.
			scopeKek: function (targetScope) {
				if (scope !== ROOT) return Promise.reject(new Error('Only your vault derives the others\' keys.'));
				if (secret === null) return Promise.reject(new Error('Vault is locked.'));
				return VaultCrypto.scopeKek(secret, targetScope);
			},
			// A MAC only this vault can make or check: HMAC-SHA256 under a key
			// derived from the secret (info 'sealed-vault:pin'). The mail vault
			// MACs the relay identity it pinned for a mailbox with it, so a pin
			// the server writes or alters fails (specs/client_custody_mail.md § R10).
			mac: function (bytes) {
				if (secret === null) return Promise.reject(new Error('Vault is locked.'));
				return VaultCrypto.macFromSecret(secret, 'sealed-vault:pin', bytes);
			},
			// Answer a vault proof challenge (FortressProof) for the change the
			// server wrote. The opened bytes stay inside VaultCrypto.answerProof.
			answerProof: function (challengeB64, changeString) {
				if (secret === null) return Promise.reject(new Error('Vault is locked.'));
				return VaultCrypto.answerProof(challengeB64, secret, publicKeyB64, changeString);
			},
			// This session's public key worked out from its secret. `publicKey`
			// above is what the server reported; this one nobody else can move.
			derivedPublicKey: function () {
				if (secret === null) return Promise.reject(new Error('Vault is locked.'));
				return VaultCrypto.publicKeyFromSecret(secret);
			},
			lock: function () {
				if (secret) { secret.fill(0); secret = null; }
			},
		};
	}

	// ---- the vault proof (includes/FortressProof.php) -------------------------

	function canonical(v) {
		if (Array.isArray(v)) return '[' + v.map(canonical).join(',') + ']';
		if (v && typeof v === 'object') {
			return '{' + Object.keys(v).sort().map(function (k) { return JSON.stringify(k) + ':' + canonical(v[k]); }).join(',') + '}';
		}
		return JSON.stringify(v);
	}

	// Proof that `session`'s vault is open, for one change: { id, mac } to send
	// as the change's `proof`. `rows` is a list of [fact, id]; `values` names
	// each new value as text. The answer covers the change as the server wrote
	// it, so that must be the change asked for, sealed to this session's key.
	async function prove(session, action, rows, values) {
		rows = (rows || []).map(function (r) { return [String(r[0]), Number(r[1])]; });
		var asked = {};
		Object.keys(values || {}).forEach(function (k) { asked[k] = values[k] == null ? null : String(values[k]); });
		var c;
		try {
			c = await api('vault_proof_challenge', {
				action: action,
				rows: rows.map(function (r) { return { fact: r[0], id: r[1] }; }),
				values: asked,
			});
		} catch (e) {
			var refused = new Error('This site could not ask your vault to approve this change, so nothing was changed. Tell your site admin: '
				+ (e && e.message ? e.message : e));
			refused.siteFault = true;
			throw refused;
		}
		var got = null;
		try { got = JSON.parse(c.change); } catch (e) { got = null; }
		if (!got || got.action !== action || canonical(got.rows) !== canonical(rows) || canonical(got.values) !== canonical(asked)) {
			throw new Error('This site asked your vault to approve a change other than the one you made, so it was not approved.');
		}
		if (c.public_key !== session.publicKey) {
			throw new Error('This site asked a key other than your vault\'s to approve the change, so it was not approved.');
		}
		return { id: c.id, mac: await session.answerProof(c.challenge, c.change) };
	}

	// prove(), or null when this browser could not answer the challenge (the
	// server decides what a change without a proof gets; the reason is kept in
	// the console). A server that will not make a challenge is a site fault:
	// that is thrown, so the change stops and the person is told, rather than
	// every honest change going without a proof unseen.
	async function tryProve(session, action, rows, values) {
		try {
			return await prove(session, action, rows, values);
		} catch (e) {
			if (e && e.siteFault) throw e;
			if (window.console) console.warn('Vault proof not made: ' + (e && e.message ? e.message : e));
			return null;
		}
	}

	// ---- passkey helpers ------------------------------------------------------

	// Run the PRF assertion for a scope; returns { kek, credentialId } with the
	// KEK derived LOCALLY from the PRF output (never posted). credentialId asks
	// that one passkey only.
	async function derivePasskeyKek(scope, credentialId) {
		var body = { scope: scope };
		if (credentialId) body.credential = credentialId;
		var opt = await api('vault_client_prf_options', body);
		var derived = await JoineryPasskeys.derive(opt.options);
		if (!derived.prfOutput) {
			throw new Error('This passkey did not return a derived secret. It may not support PRF - use your passphrase or recovery key.');
		}
		var kek = await VaultCrypto.kekFromPrf(derived.prfOutput);
		return { kek: kek, credentialId: derived.response.rawId };
	}

	// ---- setup ----------------------------------------------------------------

	/**
	 * Create a brand-new client-custody vault for a scope.
	 * opts: {
	 *   passkey: { kek, credentialId } | null,   // from derivePasskeyKek()
	 *   passphrase: string | null,               // optional fallback (or primary if no passkey)
	 *   recoveryCount: int,                       // default 10
	 *   acknowledged: bool                        // permanent-loss acknowledgment
	 * }
	 * Returns { session, recoveryCodes:[...], publicKey }.
	 */
	/**
	 * Wrap a secret key under every unlocker a vault gets: passkeys (each a
	 * {kek, credentialId}), fresh recovery codes, and an optional passphrase.
	 * Setup and a key rotation both build the same set.
	 * Returns { wrappings, recoveryCodes }.
	 */
	async function buildWrappings(scope, secretKeyBytes, opts) {
		var wrappings = [];
		var passkeys = opts.passkeys || [];
		for (var p = 0; p < passkeys.length; p++) {
			var pkBlob = await VaultCrypto.wrapSecretKey(secretKeyBytes, passkeys[p].kek, adFor(scope, 'passkey', passkeys[p].credentialId));
			wrappings.push({ unlocker_type: 'passkey', credential_id: passkeys[p].credentialId, wrapped_secret_key: pkBlob });
		}

		var count = opts.recoveryCount || DEFAULT_RECOVERY_COUNT;
		var recoveryCodes = [];
		for (var i = 0; i < count; i++) {
			var code = generateRecoveryCode();
			recoveryCodes.push(code);
			var rkek = await VaultCrypto.kekFromRecoveryCode(code, opts.salt);
			var rblob = await VaultCrypto.wrapSecretKey(secretKeyBytes, rkek, adFor(scope, 'recovery'));
			wrappings.push({ unlocker_type: 'recovery', wrapped_secret_key: rblob, salt: opts.salt });
		}

		if (opts.passphrase) {
			var ppkek = await VaultCrypto.kekFromPassphrase(VaultCrypto.passphraseForms(opts.passphrase)[0], opts.salt, VaultCrypto.vaultKdfParams(opts.kdfParams));
			var ppblob = await VaultCrypto.wrapSecretKey(secretKeyBytes, ppkek, adFor(scope, 'passphrase'));
			wrappings.push({ unlocker_type: 'passphrase', wrapped_secret_key: ppblob, salt: opts.salt });
		}
		return { wrappings: wrappings, recoveryCodes: recoveryCodes };
	}

	async function setup(scope, opts) {
		opts = opts || {};
		if (!opts.passkey && !opts.passphrase) {
			throw new Error('Set up a passkey or a passphrase to unlock your vault.');
		}

		var pair = await VaultCrypto.generateVaultKeypair();
		var saltB64 = VaultCrypto.b64encode(VaultCrypto.randomBytes(16));
		var kdfParams = VaultCrypto.DEFAULT_KDF_PARAMS;
		var built = await buildWrappings(scope, pair.secretKeyBytes, {
			passkeys: opts.passkey ? [opts.passkey] : [],
			passphrase: opts.passphrase || null,
			recoveryCount: opts.recoveryCount,
			salt: saltB64,
			kdfParams: kdfParams,
		});
		var wrappings = built.wrappings;
		var recoveryCodes = built.recoveryCodes;

		await api('vault_client_setup', {
			scope: scope,
			public_key: pair.publicKeyB64,
			salt: saltB64,
			kdf_params: kdfParams,
			acknowledged: opts.acknowledged ? 1 : 0,
			wrappings: wrappings,
		});

		var session = makeSession(scope, pair.secretKeyBytes, pair.publicKeyB64);
		return { session: session, recoveryCodes: recoveryCodes, publicKey: pair.publicKeyB64 };
	}

	// ---- unlock ---------------------------------------------------------------

	async function status(scope) {
		return api('vault_client_status', { scope: scope });
	}

	// Unlock via passkey PRF. Needs a { kek, credentialId } from derivePasskeyKek.
	async function unlockWithPasskey(scope, kek, credentialId, st) {
		st = st || await status(scope);
		if (!st.set_up) throw new Error('Your vault is not set up.');
		var wrap = st.wrappings.find(function (w) {
			return w.unlocker_type === 'passkey' && w.credential_id === credentialId;
		});
		if (!wrap) throw new Error('This passkey is not enrolled on your vault.');
		var secret = await VaultCrypto.unwrapSecretKey(wrap.wrapped_secret_key, kek, adFor(scope, 'passkey', credentialId));
		return provenSession(scope, secret, st.public_key);
	}

	// Unlock via the optional passphrase.
	async function unlockWithPassphrase(scope, passphrase, st) {
		st = st || await status(scope);
		if (!st.set_up) throw new Error('Your vault is not set up.');
		var ad = adFor(scope, 'passphrase');
		var pp = st.wrappings.filter(function (w) { return w.unlocker_type === 'passphrase'; });
		var forms = VaultCrypto.passphraseForms(passphrase);
		for (var f = 0; f < forms.length; f++) {
			var kek = await VaultCrypto.kekFromPassphrase(forms[f], st.salt, VaultCrypto.vaultKdfParams(st.kdf_params));
			for (var i = 0; i < pp.length; i++) {
				try {
					var secret = await VaultCrypto.unwrapSecretKey(pp[i].wrapped_secret_key, kek, ad);
					return await provenSession(scope, secret, st.public_key);
				} catch (e) { if (e && e.keyMismatch) throw e; /* wrong passphrase for this row - try next */ }
			}
		}
		throw new Error('Incorrect passphrase.');
	}

	// Unlock via a one-time recovery key. On success, marks it used server-side.
	async function unlockWithRecovery(scope, code, st) {
		st = st || await status(scope);
		if (!st.set_up) throw new Error('Your vault is not set up.');
		var ad = adFor(scope, 'recovery');
		var candidates = st.wrappings.filter(function (w) { return w.unlocker_type === 'recovery' && !w.is_used; });
		// One KEK per distinct salt (they share uev_salt), then try each blob.
		var kekBySalt = {};
		for (var i = 0; i < candidates.length; i++) {
			var salt = candidates[i].salt || st.salt;
			if (!kekBySalt[salt]) kekBySalt[salt] = await VaultCrypto.kekFromRecoveryCode(code, salt);
			var opened = null;
			try {
				var secret = await VaultCrypto.unwrapSecretKey(candidates[i].wrapped_secret_key, kekBySalt[salt], ad);
				// Proved before the code is spent: a key that is not this vault's costs no code.
				opened = await provenSession(scope, secret, st.public_key);
			} catch (e) { if (e && e.keyMismatch) throw e; /* wrong code for this row - try next */ }
			if (!opened) continue;
			// The code is right. Marking it used can still fail, and then that is what is said.
			await api('vault_client_consume_recovery', { scope: scope, wrapping_id: candidates[i].id });
			return { session: opened, consumedWrappingId: candidates[i].id };
		}
		throw new Error('Invalid or already-used recovery key.');
	}

	// A session on a secret this browser just opened, refused unless the public
	// key the server named is that secret's own. The server reports the key and
	// stores the wrappings, so a wrapping of one key shown beside another key's
	// public half (a planted rotation) opens here and must stop here: every
	// seal made through the session, and every row a rotation moves, goes to
	// the public key the session carries.
	async function provenSession(scope, secret, publicKeyB64) {
		var derived = null;
		try { derived = await VaultCrypto.publicKeyFromSecret(secret); } catch (e) { derived = null; }
		if (derived === null || derived !== publicKeyB64) {
			secret.fill(0);
			var err = new Error('This site named a key for your vault that is not the one your vault opens, so it was not opened and nothing was sealed to it. Do not retry; tell your site admin.');
			err.keyMismatch = true;
			throw err;
		}
		return makeSession(scope, secret, publicKeyB64);
	}

	// The keyring view of a rotation's PENDING key: its own wrappings and public
	// key, the vault's salt and KDF parameters. Unlocking with it yields the new
	// key, for the browser finishing a rotation that stopped.
	function pendingStatus(st) {
		var list = st.pending_wrappings || [];
		return {
			set_up: true, scope: st.scope, label: st.label, passkeys_enabled: st.passkeys_enabled,
			public_key: st.pending_public_key, salt: st.salt, kdf_params: st.kdf_params,
			wrappings: list,
			passkey_wrapping_count: list.filter(function (w) { return w.unlocker_type === 'passkey'; }).length,
			has_passphrase: list.some(function (w) { return w.unlocker_type === 'passphrase'; }),
			unused_recovery_code_count: list.filter(function (w) { return w.unlocker_type === 'recovery' && !w.is_used; }).length,
		};
	}

	// ---- the ceremony ---------------------------------------------------------
	// Setup, the recovery codes and unlock are steps rendered into ONE
	// JoineryModal content element: the modal is a singleton and cannot nest.

	// SealedBox::PASSPHRASE_MIN_CHARS: the server only ever receives a key derived
	// from the phrase, so this is the one place its length is checked
	// (tests/unit/vault_passphrase_minimum_test.php keeps the two equal).
	var MIN_PASSPHRASE = 12;

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}
	function button(label, style, onClick) {
		var b = el('button', 'btn btn-' + (style || 'secondary'), label);
		b.type = 'button';
		b.addEventListener('click', onClick);
		return b;
	}
	function input(type, placeholder, autocomplete) {
		var i = el('input', 'form-control');
		i.type = type;
		i.placeholder = placeholder || '';
		if (autocomplete) i.autocomplete = autocomplete;
		return i;
	}
	function onEnter(inp, fn) {
		inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); fn(); } });
	}

	// A passkey that cannot derive a key says so in WebAuthn's words; say it in ours.
	function friendly(e, usingPasskey) {
		var msg = (e && e.message) || String(e || '');
		if (usingPasskey && /PRF|derived secret|PRF-capable/i.test(msg)) {
			return 'This device\'s passkey can\'t derive an encryption key. Use a passkey that supports it, or a passphrase or recovery code instead.';
		}
		if (usingPasskey && /NotAllowedError|not allowed|timed out|cancel/i.test(msg)) {
			return 'The passkey prompt was cancelled or timed out. Try again.';
		}
		return msg || 'Something went wrong. Try again.';
	}

	function normalizeCode(s) {
		return String(s).toUpperCase().replace(/O/g, '0').replace(/[IL]/g, '1').replace(/[^A-Z0-9]/g, '');
	}

	// JoineryModal is one <dialog> reused by every flow, and a close event is
	// delivered after the call that caused it. A flow that opens straight after
	// another closed would take that stale event as its own close; so a close
	// counts only when the dialog is really shut, and the watcher stays until it
	// has seen one.
	function watchClose(dialog, fn) {
		var handler = function () {
			if (dialog.open) return;
			dialog.removeEventListener('close', handler);
			fn();
		};
		dialog.addEventListener('close', handler);
	}

	// The recovery codes, shown once, and the proof they were kept: the last code
	// typed back, or the download. onDone runs on Done, once proven.
	function fillRecoveryCodes(root, scope, label, codes, intro, onDone) {
		root.appendChild(el('p', null, intro));
		var list = el('ol', 'jy-vault-ceremony-codes');
		codes.forEach(function (c) { list.appendChild(el('li', null, c)); });
		root.appendChild(list);
		var last = codes[codes.length - 1];
		var proven = false;
		var done = button('Done', 'primary', function () {
			if (!proven) return;
			list.innerHTML = '';
			onDone();
		});
		done.disabled = true;
		var dl = button('Download codes', 'secondary', function () {
			var text = 'Recovery codes for your ' + label + ' (' + location.host + ')\n'
				+ 'Keep these somewhere safe and private. Each one opens the vault once if you lose your passkey and passphrase.\n\n'
				+ codes.join('\n') + '\n';
			var a = document.createElement('a');
			a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
			a.download = 'recovery-codes-' + scope + '.txt';
			document.body.appendChild(a); a.click(); a.remove();
			setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
			proven = true; done.disabled = false;
		});
		var proofLabel = el('label', 'jy-vault-ceremony-label', 'Type the last code to confirm you saved them');
		var proof = input('text', last.replace(/[A-Z0-9]/g, '•'), 'off');
		proof.spellcheck = false;
		proof.addEventListener('input', function () {
			proven = proven || (normalizeCode(proof.value) !== '' && normalizeCode(proof.value) === normalizeCode(last));
			done.disabled = !proven;
		});
		onEnter(proof, function () { done.click(); });
		root.appendChild(proofLabel);
		root.appendChild(proof);
		var row = el('div', 'jy-vault-ceremony-actions');
		row.appendChild(dl);
		row.appendChild(done);
		root.appendChild(row);
	}

	/**
	 * Show recovery codes in their own modal until they are proven kept. They are
	 * the only copy, so the modal cannot be dismissed: a close re-opens it.
	 */
	function showRecoveryCodes(scope, label, codes, intro) {
		return new Promise(function (resolve) {
			var root = el('div', 'jy-vault-ceremony');
			var finished = false;
			var handle = JoineryModal.open(root, { buttons: [] });
			var dialog = handle.dialog;
			var onCancel = function (e) { if (!finished) e.preventDefault(); };
			dialog.addEventListener('cancel', onCancel);
			function onClose() {
				if (finished) { dialog.removeEventListener('cancel', onCancel); return; }
				try { dialog.showModal(); watchClose(dialog, onClose); }
				catch (e) { finished = true; resolve(false); }
			}
			watchClose(dialog, onClose);
			root.appendChild(el('h3', 'jy-vault-ceremony-title', 'Save your new recovery codes'));
			fillRecoveryCodes(root, scope, label, codes, intro, function () {
				finished = true;
				dialog.close();
				resolve(true);
			});
		});
	}

	/**
	 * The person's side of rotating a client-custody vault's key: say what it
	 * costs, then collect what the new key is wrapped under — one tap for each
	 * enrolled passkey and the passphrase again if there is one — and mint new
	 * recovery codes. A vault that opens through the root (st.root_wrapped)
	 * costs nothing more: its new key is wrapped under rootSession alone and
	 * recoveryCodes is null. Nothing is sent: resolves { wrappings,
	 * recoveryCodes } for the new secret, or rejects 'Rotation cancelled.'.
	 */
	function rotationPlan(scope, st, secretKeyBytes, rootSession) {
		var label = st.label || 'vault';
		var enrolled = {};
		(st.wrappings || []).forEach(function (w) {
			if (w.unlocker_type === 'passkey' && w.credential_id) enrolled[w.credential_id] = w.label || 'Passkey';
		});
		var passkeyIds = Object.keys(enrolled);
		return new Promise(function (resolve, reject) {
			var root = el('div', 'jy-vault-ceremony');
			var settled = false;
			var handle = JoineryModal.open(root, { buttons: [{ label: 'Cancel', style: 'secondary' }] });
			var dialog = handle.dialog;
			watchClose(dialog, function () {
				if (!settled) { settled = true; reject(new Error('Rotation cancelled.')); }
			});
			var passkeys = [];   // [{kek, credentialId}]
			var phrase = null;

			function frame(title) {
				root.innerHTML = '';
				root.appendChild(el('h3', 'jy-vault-ceremony-title', title));
				var err = el('p', 'jy-vault-ceremony-error');
				err.hidden = true;
				err.setAttribute('role', 'alert');
				return function (msg) { err.textContent = msg || ''; err.hidden = !msg; if (!err.parentNode) root.appendChild(err); };
			}

			function renderRootCost() {
				var showError = frame('Rotate the key of your ' + label);
				// A vault made before the root keeps unlockers of its own beside its
				// root wrapping; they open only the old key and retire with it.
				var own = (st.wrappings || []).some(function (w) { return w.unlocker_type !== 'root'; });
				root.appendChild(el('p', null, 'This makes a new key for your ' + label + ' and moves everything in it onto the new key, in this browser. '
					+ (own
						? 'Your vault opens the new key as it opens this one. The passkeys and recovery codes set up for this ' + label + ' alone stop opening it; your vault\'s own keep working.'
						: 'Your vault opens the new key as it opens this one: your passkeys, passphrase and recovery codes do not change.')));
				var ul = el('ul');
				ul.appendChild(el('li', null, 'Keep this page open until it says it is done.'));
				ul.appendChild(el('li', null, 'Every computer linked to this vault must be linked again.'));
				root.appendChild(ul);
				var row = el('div', 'jy-vault-ceremony-actions');
				row.appendChild(button('Rotate the key', 'primary', async function () {
					showError('');
					try {
						var kek = await rootSession.scopeKek(scope);
						var blob = await VaultCrypto.wrapSecretKey(secretKeyBytes, kek, adFor(scope, 'root'));
						// The only way into the new key is this blob: prove it opens to
						// the new secret before anything is stored.
						var back = await VaultCrypto.unwrapSecretKey(blob, await rootSession.scopeKek(scope), adFor(scope, 'root'));
						var same = back.length === secretKeyBytes.length && back.every(function (b, i) { return b === secretKeyBytes[i]; });
						back.fill(0);
						if (!same) throw new Error('The new key could not be prepared. Nothing was changed.');
						settled = true;
						dialog.close();
						resolve({ wrappings: [{ unlocker_type: 'root', wrapped_secret_key: blob }], recoveryCodes: null });
					} catch (e) {
						showError((e && e.message) || 'Could not prepare the new key.');
					}
				}));
				root.appendChild(row);
			}

			function renderCost() {
				frame('Rotate the key of your ' + label);
				root.appendChild(el('p', null, 'This makes a new key for this vault and moves everything in it onto the new key, in this browser. What it costs:'));
				var ul = el('ul');
				ul.appendChild(el('li', null, 'New recovery codes. The ones you have stop working.'));
				if (st.has_passphrase) ul.appendChild(el('li', null, 'Your passphrase again (or a new one).'));
				if (passkeyIds.length) ul.appendChild(el('li', null, 'One tap for each of your ' + passkeyIds.length + ' passkey' + (passkeyIds.length === 1 ? '' : 's') + '.'));
				ul.appendChild(el('li', null, 'Every computer linked to this vault must be linked again.'));
				root.appendChild(ul);
				var row = el('div', 'jy-vault-ceremony-actions');
				row.appendChild(button('Continue', 'primary', function () { passkeyIds.length ? renderPasskeys() : renderPassphrase(); }));
				root.appendChild(row);
			}

			function renderPasskeys() {
				var showError = frame('Tap each passkey');
				var left = passkeyIds.filter(function (id) { return !passkeys.some(function (p) { return p.credentialId === id; }); });
				if (!left.length) { renderPassphrase(); return; }
				root.appendChild(el('p', null, 'Each passkey that opens this vault opens the new key only after it is tapped here. '
					+ (passkeyIds.length - left.length) + ' of ' + passkeyIds.length + ' done.'));
				var busy = false;
				var row = el('div', 'jy-vault-ceremony-actions');
				row.appendChild(button('Tap a passkey', 'primary', async function () {
					if (busy) return;
					busy = true;
					showError('');
					try {
						var d = await derivePasskeyKek(scope);
						if (left.indexOf(d.credentialId) < 0) {
							showError('That passkey is already done, or does not open this vault. Tap another.');
						} else {
							passkeys.push(d);
							renderPasskeys();
						}
					} catch (e) { showError(friendly(e, true)); }
					finally { busy = false; }
				}));
				var skip = button('Skip the rest', 'link', function () {
					if (!st.has_passphrase && !passkeys.length) {
						showError('The new key needs a passkey or a passphrase. Tap at least one passkey.');
						return;
					}
					renderPassphrase();
				});
				row.appendChild(skip);
				root.appendChild(row);
				root.appendChild(el('p', 'jy-vault-ceremony-reason', 'A passkey you skip keeps signing you in, but no longer opens this vault.'));
				showError('');
			}

			function renderPassphrase() {
				if (!st.has_passphrase) { finishPlan(); return; }
				var showError = frame('Your passphrase');
				root.appendChild(el('p', null, 'Enter your passphrase, or a new one. It will open the new key.'));
				var pp = input('password', 'Passphrase (at least ' + MIN_PASSPHRASE + ' characters)', 'new-password');
				var pp2 = input('password', 'Type it again', 'new-password');
				var fields = el('div', 'jy-vault-ceremony-fields');
				fields.appendChild(pp);
				fields.appendChild(pp2);
				root.appendChild(fields);
				var go = function () {
					if ((pp.value || '').length < MIN_PASSPHRASE) { showError('Use a passphrase of at least ' + MIN_PASSPHRASE + ' characters.'); return; }
					if (pp.value !== pp2.value) { showError('The passphrases don\'t match.'); return; }
					phrase = pp.value;
					pp.value = pp2.value = '';
					finishPlan();
				};
				onEnter(pp2, go);
				var row = el('div', 'jy-vault-ceremony-actions');
				row.appendChild(button('Continue', 'primary', go));
				root.appendChild(row);
				showError('');
				pp.focus();
			}

			async function finishPlan() {
				var showError = frame('Preparing the new key…');
				try {
					var built = await buildWrappings(scope, secretKeyBytes, {
						passkeys: passkeys, passphrase: phrase, salt: st.salt, kdfParams: st.kdf_params,
					});
					settled = true;
					dialog.close();
					resolve(built);
				} catch (e) {
					showError((e && e.message) || 'Could not prepare the new key.');
				}
			}

			if (st.root_wrapped) {
				if (!rootSession) { settled = true; dialog.close(); reject(new Error('Unlock your vault to rotate this key.')); return; }
				renderRootCost();
			} else {
				renderCost();
			}
		});
	}

	/**
	 * Resolve an unlocked session for `scope`, running whatever the scope needs:
	 * setup (then the recovery codes, which must be proven saved), or unlock
	 * (passkey, passphrase, or a recovery code — only what the keyring has).
	 * Rejects 'Unlock cancelled.' when the person closes it.
	 * opts.reason reads in the prompt: "to open this file".
	 */
	async function ensureUnlocked(scope, opts) {
		opts = opts || {};
		if (!window.JoineryModal) throw new Error('Unlocking is unavailable on this page.');
		if (!(await VaultCrypto.isSupported())) {
			await JoineryModal.alertAsync('This page could not start its encryption. Reload it and try again. If it keeps happening, use a current Chrome, Edge, Firefox or Safari.');
			throw new Error('This browser cannot open encrypted content.');
		}
		var st = await status(scope);
		var label = st.label || 'vault';
		if (opts.pending) {
			if (!st.pending_key_generation) throw new Error('No key rotation is under way for your ' + label + '.');
			st = pendingStatus(st);
		}

		return new Promise(function (resolve, reject) {
			var root = el('div', 'jy-vault-ceremony');
			var settled = false;
			var handle = JoineryModal.open(root, { buttons: [{ label: 'Cancel', style: 'secondary' }] });
			var dialog = handle.dialog;
			var actions = dialog.querySelector('.dialog-actions');
			// While codes are on screen they are the only copy: no Esc, no Cancel.
			// A browser may still close the dialog (a second Escape can skip the
			// cancel event), and by then setup has been committed on the server:
			// the vault exists and this is its only session. So a close in that
			// step re-opens the dialog with the codes still in it, and nothing
			// after setup ever rejects.
			var holdOpen = false;
			var recoverySession = null;
			var onCancel = function (e) { if (holdOpen) e.preventDefault(); };
			dialog.addEventListener('cancel', onCancel);
			function cleanup() {
				dialog.removeEventListener('cancel', onCancel);
				if (actions) actions.hidden = false;
			}
			function onClose() {
				if (settled) { cleanup(); return; }
				if (holdOpen && recoverySession) {
					try {
						dialog.showModal();
						watchClose(dialog, onClose);
						return;
					} catch (e) {
						settled = true;
						cleanup();
						recoverySession.label = label;
						recoverySession.recoveryUnsaved = true;
						resolve(recoverySession);
						setTimeout(function () {
							JoineryModal.alert('Your ' + label + ' is set up, but its recovery codes were closed before you saved them. '
								+ 'Keep the passkey or passphrase you set it up with: without them it cannot be opened.');
						}, 0);
						return;
					}
				}
				cleanup();
				settled = true;
				reject(new Error('Unlock cancelled.'));
			}
			watchClose(dialog, onClose);

			function finish(session) {
				session.label = label;
				settled = true;
				dialog.close();
				resolve(session);
			}
			function frame(title) {
				root.innerHTML = '';
				root.appendChild(el('h3', 'jy-vault-ceremony-title', title));
				if (opts.reason) root.appendChild(el('p', 'jy-vault-ceremony-reason', 'You need it ' + opts.reason + '.'));
				var err = el('p', 'jy-vault-ceremony-error');
				err.hidden = true;
				err.setAttribute('role', 'alert');
				return function showError(msg) { err.textContent = msg || ''; err.hidden = !msg; if (!err.parentNode) root.appendChild(err); };
			}

			// ---- setup ----
			function renderSetup() {
				var showError = frame('Set up your ' + label);
				if (!st.passkeys_enabled) {
					// vault_client_setup refuses every setup while passkeys are off,
					// passphrase-only included, so offer nothing that would fail.
					root.appendChild(el('p', null, 'Setting up your ' + label + ' needs passkeys, and passkeys are turned off on this site. A site administrator can turn them on in the site settings.'));
					var cancelBtn = actions && actions.querySelector('button');
					if (cancelBtn) cancelBtn.textContent = 'Close';
					return;
				}
				root.appendChild(el('p', null, 'Your ' + label + ' is encrypted in this browser before it is stored, so only you can open it. '
					+ 'If you lose every way in (your passkey, your passphrase and your recovery codes) what it holds is gone for good. Nobody can recover it for you.'));
				if (st.has_second_factor === false) {
					// The re-enrollment gate holds a factorless vault holder at the
					// security page; say so now rather than after the fact.
					root.appendChild(el('p', 'jy-vault-ceremony-note', 'A vault needs a second way to sign in to your account: a passkey or an authenticator app. '
						+ 'You have neither yet, so once this is set up the site asks you to add one before you carry on.'));
				}
				var ackRow = el('label', 'jy-vault-ceremony-check');
				var ack = el('input');
				ack.type = 'checkbox';
				ackRow.appendChild(ack);
				ackRow.appendChild(document.createTextNode(' I understand'));
				root.appendChild(ackRow);

				var ppWrap = el('div', 'jy-vault-ceremony-fields');
				ppWrap.hidden = true;
				var pp = input('password', 'Passphrase (at least ' + MIN_PASSPHRASE + ' characters)', 'new-password');
				var pp2 = input('password', 'Type the passphrase again', 'new-password');
				ppWrap.appendChild(pp);
				ppWrap.appendChild(pp2);

				var passkeyBtn = button('Set up with a passkey', 'primary', function () { run(true); });
				var ppBtn = button('Set up with a passphrase only', 'secondary', function () { run(false); });
				ppBtn.hidden = true;
				var toggle = button('Add a passphrase', 'link', function () {
					ppWrap.hidden = false; ppBtn.hidden = false; toggle.hidden = true; pp.focus();
				});
				var row = el('div', 'jy-vault-ceremony-actions');
				row.appendChild(passkeyBtn);
				row.appendChild(toggle);
				root.appendChild(row);
				root.appendChild(ppWrap);
				var row2 = el('div', 'jy-vault-ceremony-actions');
				row2.appendChild(ppBtn);
				root.appendChild(row2);

				async function run(usePasskey) {
					showError('');
					if (!ack.checked) { showError('Tick "I understand" to continue.'); return; }
					var phrase = pp.value || '';
					if (phrase !== '' || pp2.value !== '' || !usePasskey) {
						if (phrase.length < MIN_PASSPHRASE) { showError('Use a passphrase of at least ' + MIN_PASSPHRASE + ' characters.'); return; }
						if (phrase !== pp2.value) { showError('The passphrases don\'t match.'); return; }
					}
					passkeyBtn.disabled = ppBtn.disabled = true;
					try {
						var setupOpts = { acknowledged: true, passphrase: phrase || null };
						if (usePasskey) setupOpts.passkey = await derivePasskeyKek(scope);
						var res = await setup(scope, setupOpts);
						pp.value = pp2.value = '';
						renderRecovery(res.session, res.recoveryCodes);
					} catch (e) {
						showError(friendly(e, usePasskey));
						passkeyBtn.disabled = ppBtn.disabled = false;
					}
				}
			}

			// ---- the recovery codes, shown once, proven saved ----
			function renderRecovery(session, codes) {
				holdOpen = true;
				recoverySession = session;
				if (actions) actions.hidden = true;
				var showError = frame('Save your recovery codes');
				fillRecoveryCodes(root, scope, label, codes, 'Each code opens your ' + label + ' once if you lose your passkey and passphrase. '
					+ 'This is the only time they are shown. Download them, or copy them somewhere safe and type the last one below.',
					function () { holdOpen = false; finish(session); });
				showError('');
			}

			// ---- unlock ----
			function renderUnlock() {
				var showError = frame(opts.pending ? 'Unlock the new key of your ' + label : 'Unlock your ' + label);
				if (opts.pending) {
					root.appendChild(el('p', null, 'A rotation of this vault\'s key stopped part way. Unlock the new key with what you set up for it: its passphrase, a passkey, or one of the new recovery codes.'));
				}
				var canPasskey = st.passkeys_enabled && st.passkey_wrapping_count > 0;
				var busy = false;
				async function attempt(fn, usingPasskey) {
					if (busy) return;
					busy = true;
					showError('');
					try { finish(await fn()); }
					catch (e) { showError(friendly(e, usingPasskey)); }
					finally { busy = false; }
				}
				if (canPasskey) {
					var row = el('div', 'jy-vault-ceremony-actions');
					row.appendChild(button('Unlock with a passkey', 'primary', function () {
						attempt(async function () {
							var d = await derivePasskeyKek(scope);
							return unlockWithPasskey(scope, d.kek, d.credentialId, st);
						}, true);
					}));
					root.appendChild(row);
				}
				if (st.has_passphrase) {
					var pp = input('password', 'Passphrase', 'current-password');
					var go = function () {
						attempt(async function () {
							var s = await unlockWithPassphrase(scope, pp.value || '', st);
							pp.value = '';
							return s;
						}, false);
					};
					onEnter(pp, go);
					var ppRow = el('div', 'jy-vault-ceremony-fields');
					ppRow.appendChild(pp);
					ppRow.appendChild(button('Unlock with passphrase', canPasskey ? 'secondary' : 'primary', go));
					root.appendChild(ppRow);
				}
				var recWrap = el('div', 'jy-vault-ceremony-fields');
				var rec = input('text', 'Recovery code', 'off');
				rec.spellcheck = false;
				var goRec = function () {
					attempt(async function () {
						var r = await unlockWithRecovery(scope, rec.value || '', st);
						rec.value = '';
						return r.session;
					}, false);
				};
				onEnter(rec, goRec);
				recWrap.appendChild(rec);
				recWrap.appendChild(button('Unlock with recovery code', 'secondary', goRec));
				if (canPasskey || st.has_passphrase) {
					recWrap.hidden = true;
					var show = button('Use a recovery code', 'link', function () { recWrap.hidden = false; show.hidden = true; rec.focus(); });
					root.appendChild(show);
				}
				root.appendChild(recWrap);
				showError('');
			}

			if (st.set_up) renderUnlock(); else renderSetup();
		});
	}

	// ---- the one vault (specs/one_vault_experience.md) -------------------------
	// Two kinds of key stay two: the account vault (server custody, opened by
	// the vault_* actions) and the browser-held ones. The ROOT vault joins them:
	// a browser-held vault every unlocker opens — the passkey's second output
	// from the same touch, each recovery code's root half, the passphrase's root
	// half — and whose secret derives each content vault's key (`root`
	// wrappings). One touch opens the account vault and the root; the root opens
	// everything else here, in the browser. Its salt keys every code and phrase
	// derivation (VaultCrypto.codeKeks/passphraseKeks), and only the account
	// halves are ever posted.

	var ROOT = 'root';

	function rootAd(type, credentialId) { return adFor(ROOT, type, credentialId); }

	// A fresh root vault's keys, made before anything is posted.
	async function newRoot() {
		var pair = await VaultCrypto.generateVaultKeypair();
		return { pair: pair, salt: VaultCrypto.b64encode(VaultCrypto.randomBytes(16)), kdfParams: VaultCrypto.DEFAULT_KDF_PARAMS };
	}

	// A new set of recovery codes for the root salt: the codes to show, the
	// code_set to post (account halves), and each code's root half kept here.
	async function makeCodeSet(rootSaltB64, count) {
		count = count || DEFAULT_RECOVERY_COUNT;
		var id = Array.prototype.map.call(VaultCrypto.randomBytes(16), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
		var codes = [], entries = [], rootKeks = [];
		for (var i = 0; i < count; i++) {
			var code = generateRecoveryCode();
			var k = await VaultCrypto.codeKeks(code, rootSaltB64);
			codes.push(code);
			entries.push({ index: i, kek: VaultCrypto.b64urlEncode(k.account) });
			k.account.fill(0);
			rootKeks.push(k.root);
		}
		return { codes: codes, post: { id: id, entries: entries }, rootKeks: rootKeks, salt: rootSaltB64 };
	}

	// The root's recovery wrappings of a set: wrap(kek, type) wraps the root's
	// secret (a root session's wrapUnder, or a fresh secret's).
	async function rootCodeWrappings(set, wrap) {
		var out = [];
		for (var i = 0; i < set.rootKeks.length; i++) {
			out.push({ unlocker_type: 'recovery', salt: set.salt, code_set: set.post.id, code_index: i,
				wrapped_secret_key: await wrap(set.rootKeks[i], 'recovery') });
		}
		return out;
	}

	var CODES_UNCONFIRMED = 'The connection dropped before the site answered, so it is not certain that these codes were stored. '
		+ 'Save them anyway, and keep your old ones too until you have unlocked your vault again. ';

	/**
	 * Send a request that stores the code set setId and retires the old codes.
	 * A lost answer (the connection dropped, a proxy gave up) does not say the
	 * codes were not stored, and codes nobody has seen would be all that is
	 * left: so the server is asked which set it holds. Resolves the answer, or
	 * { answer_lost: true } when the set is there; with unconfirmed too when
	 * the server could not be asked. Rejects when it was refused or not stored.
	 */
	async function sendCodes(setId, send, wait) {
		try {
			return await send();
		} catch (e) {
			if (e && (e.signedOut || (e.status >= 400 && e.status < 500 && e.status !== 408))) throw e;
			var asked = false;
			for (var i = 0; i < 4; i++) {
				await new Promise(function (r) { setTimeout(r, wait === undefined ? 2000 : wait); });
				try {
					var now = await api('vault_status', {});
					asked = true;
					if (now && now.root && now.root.code_set === setId) return { answer_lost: true };
				} catch (e2) { /* still cut off: ask again */ }
			}
			if (asked) throw e;
			return { answer_lost: true, unconfirmed: true };
		}
	}

	function freshWrap(secretBytes) {
		return function (kek, type, credentialId) {
			return VaultCrypto.wrapSecretKey(secretBytes, kek, rootAd(type, credentialId));
		};
	}

	/**
	 * The root vault to post beside a new account vault or a code set it adopts
	 * (VaultClientCustody::createVault's input). opts: { passkey: {credentialId,
	 * kek}, phraseRootKek }. Resolves { payload, session }.
	 */
	async function rootPayload(fresh, set, opts) {
		opts = opts || {};
		var wrap = freshWrap(fresh.pair.secretKeyBytes);
		var wrappings = [];
		if (opts.passkey) {
			wrappings.push({ unlocker_type: 'passkey', credential_id: opts.passkey.credentialId,
				wrapped_secret_key: await wrap(opts.passkey.kek, 'passkey', opts.passkey.credentialId) });
		}
		if (opts.phraseRootKek) {
			wrappings.push({ unlocker_type: 'passphrase', salt: fresh.salt,
				wrapped_secret_key: await wrap(opts.phraseRootKek, 'passphrase') });
		}
		wrappings = wrappings.concat(await rootCodeWrappings(set, wrap));
		return {
			payload: { public_key: fresh.pair.publicKeyB64, salt: fresh.salt, kdf_params: fresh.kdfParams, wrappings: wrappings },
			session: makeSession(ROOT, fresh.pair.secretKeyBytes, fresh.pair.publicKeyB64),
		};
	}

	// Open the root from its keyring view with a KEK for one of its wrappings.
	// Resolves a session, or null when no wrapping of that kind opens.
	async function openRoot(rootSt, kek, type, credentialId) {
		if (!rootSt || !rootSt.set_up) return null;
		var list = (rootSt.wrappings || []).filter(function (w) {
			return w.unlocker_type === type && (type !== 'passkey' || w.credential_id === credentialId)
				&& !(type === 'recovery' && w.is_used);
		});
		for (var i = 0; i < list.length; i++) {
			try {
				var secret = await VaultCrypto.unwrapSecretKey(list[i].wrapped_secret_key, kek, rootAd(type, credentialId));
				return await provenSession(ROOT, secret, rootSt.public_key);
			} catch (e) { if (e && e.keyMismatch) throw e; /* not this one */ }
		}
		return null;
	}

	// A content vault's session through the root. Resolves null when the vault
	// has no `root` wrapping yet (made before the root existed).
	async function openThroughRoot(rootSession, scope, st) {
		var w = (st.wrappings || []).find(function (x) { return x.unlocker_type === 'root'; });
		if (!w) return null;
		var kek = await rootSession.scopeKek(scope);
		var secret = await VaultCrypto.unwrapSecretKey(w.wrapped_secret_key, kek, adFor(scope, 'root'));
		var s = await provenSession(scope, secret, st.public_key);
		s.label = st.label;
		return s;
	}

	// Give a content vault opened some other way its `root` wrapping, so the
	// next touch opens it with everything else. Best effort.
	async function addRootWrapping(rootSession, scope, contentSession) {
		var kek = await rootSession.scopeKek(scope);
		var blob = await contentSession.wrapUnder(kek, 'root');
		return api('vault_client_add_wrapping', { scope: scope, wrapping: { unlocker_type: 'root', wrapped_secret_key: blob } });
	}

	// Create a content vault silently, the first time a feature needs it while
	// the root is open (§ R4): nothing to set up, nothing to remember.
	async function createThroughRoot(rootSession, scope, label) {
		var pair = await VaultCrypto.generateVaultKeypair();
		var kek = await rootSession.scopeKek(scope);
		var blob = await VaultCrypto.wrapSecretKey(pair.secretKeyBytes, kek, adFor(scope, 'root'));
		// The root proves the new vault's key (FortressProof 'vault.create').
		var proof = await tryProve(rootSession, 'vault.create', [], { scope: scope, public_key: pair.publicKeyB64 });
		await api('vault_client_setup', {
			scope: scope, public_key: pair.publicKeyB64, salt: VaultCrypto.b64encode(VaultCrypto.randomBytes(16)),
			acknowledged: 1, wrappings: [{ unlocker_type: 'root', wrapped_secret_key: blob }], proof: proof,
		});
		var s = makeSession(scope, pair.secretKeyBytes, pair.publicKeyB64);
		s.label = label;
		return s;
	}

	/**
	 * A content vault's session with the root open: through its `root`
	 * wrapping, or created on the spot when it does not exist yet. Resolves
	 * null for a vault made before the root (its own ceremony opens it once;
	 * the caller then adds the root wrapping).
	 */
	async function contentSession(rootSession, scope) {
		var st = await status(scope);
		if (!st.set_up) return createThroughRoot(rootSession, scope, st.label);
		return openThroughRoot(rootSession, scope, st);
	}

	// A passkey touch for the root alone, for an authenticator that returned
	// only the first output: credentialId is the one that answered, and no other
	// is asked. Resolves { kek, credentialId } or rejects.
	async function rootPasskeyKek(credentialId) {
		return derivePasskeyKek(ROOT, credentialId);
	}

	// Import a base64url PRF output as a KEK.
	function prfKek(b64url) { return VaultCrypto.kekFromPrf(b64url); }

	/**
	 * The one touch (§ R1). Asks the passkey for both outputs, posts the first
	 * only (JoineryPasskeys.derive has already taken the second out), and — for
	 * an account whose codes predate code sets — makes the new set and the root
	 * vault in the same request (§ R6). Resolves { res, second, credentialId,
	 * codes }: codes is the new set to show, or null.
	 */
	async function passkeyUnlock(st) {
		var opt = await api('vault_unlock_options', { with_root: 1 });
		if (!opt || !opt.options) throw new Error('Could not start unlock.');
		var derived = await JoineryPasskeys.derive(opt.options);
		var credentialId = derived.response.rawId || derived.response.id;
		var body = { credential: derived.response };
		var codes = null, made = null;
		if (!st.has_code_set) {
			var rootSt = st.root || {};
			if (rootSt.set_up) {
				// A root without a set cannot be: codes and root are made together.
				throw new Error('Your vault needs attention. Reload the page and try again.');
			}
			var fresh = await newRoot();
			var set = await makeCodeSet(fresh.salt);
			var secondKek = derived.secondOutput ? await prfKek(derived.secondOutput) : (await rootPasskeyKek(credentialId)).kek;
			made = await rootPayload(fresh, set, { passkey: { credentialId: credentialId, kek: secondKek } });
			body.adopt_code_set = set.post;
			body.root = made.payload;
			codes = set.codes;
		}
		var res = !made ? await api('vault_unlock_passkey', body)
			: await sendCodes(body.adopt_code_set.id, function () { return api('vault_unlock_passkey', body); });
		if (res && res.answer_lost) { res.code_set_adopted = true; }
		// The server adopts only when it can (not during an unfinished
		// rotation): otherwise the codes and the root made here were not kept.
		if (made && !(res && res.code_set_adopted)) {
			made.session.lock();
			made = null;
			codes = null;
		}
		return { res: res, second: derived.secondOutput, credentialId: credentialId, codes: codes,
			rootSession: made ? made.session : null };
	}

	// A typed phrase against the root: { account, rootSession }, the account
	// half to post and the root it opens. The root is tried here first, so it
	// says which way the phrase was written when it was set
	// (VaultCrypto.passphraseForms()); where it knows no form, rootSession is
	// null and the account half is the phrase's exactly as typed.
	async function openRootWithPhrase(rootSt, phrase) {
		var forms = VaultCrypto.passphraseForms(phrase);
		var asTyped = null;
		for (var i = 0; i < forms.length; i++) {
			var k = await VaultCrypto.passphraseKeks(forms[i], rootSt.salt, rootSt.kdf_params);
			var rootSession = await openRoot(rootSt, k.root, 'passphrase');
			if (rootSession) {
				if (asTyped) asTyped.fill(0);
				return { account: k.account, rootSession: rootSession };
			}
			if (forms[i] === String(phrase)) asTyped = k.account; else k.account.fill(0);
		}
		return { account: asTyped, rootSession: null };
	}

	// The account half of a typed phrase, base64url, for each way it may have
	// been written when it was set: for a page that has the vault's salt and no
	// more, so nothing tells it which way is right (/unlock_app).
	async function passphraseAccountKeks(salt, kdfParams, phrase) {
		var out = [];
		var forms = VaultCrypto.passphraseForms(phrase);
		for (var i = 0; i < forms.length; i++) {
			var k = await VaultCrypto.passphraseKeks(forms[i], salt, kdfParams);
			out.push(VaultCrypto.b64urlEncode(k.account));
			k.account.fill(0);
		}
		return out;
	}

	// The passphrase: one Argon2id run for each way it may be written, the
	// account half posted, the root half kept. Resolves { res, rootSession }.
	async function passphraseUnlock(st, phrase) {
		var rootSt = st.root || {};
		if (!rootSt.set_up) throw new Error('Your vault is not set up for a passphrase on this account.');
		var k = await openRootWithPhrase(rootSt, phrase);
		try {
			var res = await api('vault_unlock_passphrase', { passphrase_kek: VaultCrypto.b64urlEncode(k.account) });
			if (res && res.success === false && k.rootSession) {
				k.rootSession.lock();
				k.rootSession = null;
			}
			return { res: res, rootSession: k.rootSession };
		} catch (e) {
			if (k.rootSession) k.rootSession.lock();
			throw e;
		} finally {
			k.account.fill(0);
		}
	}

	// A recovery code: the account half posted, which spends it with its root
	// twin; the twin comes back and the root half opens it here.
	async function codeUnlock(st, code) {
		var rootSt = st.root || {};
		if (!rootSt.set_up) throw new Error('That code is from a set this account no longer uses. Unlock with your passkey instead.');
		var k = await VaultCrypto.codeKeks(code, rootSt.salt);
		var res = await api('vault_unlock_recovery', { code_kek: VaultCrypto.b64urlEncode(k.account) });
		k.account.fill(0);
		var root = null;
		if (res && res.root_wrapping) {
			try {
				var secret = await VaultCrypto.unwrapSecretKey(res.root_wrapping.wrapped_secret_key, k.root, rootAd('recovery'));
				root = await provenSession(ROOT, secret, rootSt.public_key);
			} catch (e) { if (e && e.keyMismatch) throw e; root = null; }
		}
		return { res: res, rootSession: root };
	}

	/**
	 * A fresh unlocker for an enrolment (§ R6, R7: the server takes KEKs, never
	 * a code or a phrase), opening the root on the way where it can. method is
	 * 'passkey', 'passphrase' or 'code'; value the phrase or code. Resolves
	 * { unlocker, rootSession }. confirms: the same touch is also the person's
	 * confirmation of a sensitive change, so the passkeys are named first.
	 */
	async function enrolmentUnlocker(st, method, value, confirms) {
		var rootSt = st.root || {};
		if (method === 'passkey') {
			var derived = await JoineryPasskeys.confirming(function () { return api('vault_unlock_options', { with_root: 1 }); },
				JoineryPasskeys.derive, !confirms);
			var credentialId = derived.response.rawId || derived.response.id;
			var root = derived.secondOutput ? await openRoot(rootSt, await prfKek(derived.secondOutput), 'passkey', credentialId) : null;
			return { unlocker: { credential: derived.response }, rootSession: root };
		}
		if (!rootSt.set_up) throw new Error('Unlock your vault with your passkey first: that finishes setting it up.');
		if (method === 'passphrase') {
			var p = await openRootWithPhrase(rootSt, value);
			var u = { passphrase_kek: VaultCrypto.b64urlEncode(p.account) };
			p.account.fill(0);
			return { unlocker: u, rootSession: p.rootSession };
		}
		var c = await VaultCrypto.codeKeks(value, rootSt.salt);
		var cu = { code_kek: VaultCrypto.b64urlEncode(c.account) };
		c.account.fill(0);
		return { unlocker: cu, rootSession: await openRoot(rootSt, c.root, 'recovery') };
	}

	/**
	 * A new set of codes for an account whose root is open: the set to post
	 * (account halves) and the root's twins, made with the root session.
	 * Resolves { codes, code_set, root_wrappings }.
	 */
	async function replacementCodes(rootSt, rootSession, count) {
		var set = await makeCodeSet(rootSt.salt, count);
		var twins = await rootCodeWrappings(set, function (kek, type) { return rootSession.wrapUnder(kek, type); });
		twins.forEach(function (t) { t.public_key = rootSession.publicKey; });
		return { codes: set.codes, code_set: set.post, root_wrappings: twins };
	}

	/**
	 * A passphrase's two halves for an enrolment with the root open: the
	 * account KEK to post and the root's wrapping of the same phrase.
	 */
	async function passphraseEnrolment(rootSt, rootSession, phrase) {
		var k = await VaultCrypto.passphraseKeks(VaultCrypto.passphraseForms(phrase)[0], rootSt.salt, rootSt.kdf_params);
		var out = {
			passphrase_kek: VaultCrypto.b64urlEncode(k.account),
			root_passphrase: { unlocker_type: 'passphrase', salt: rootSt.salt,
				wrapped_secret_key: await rootSession.wrapUnder(k.root, 'passphrase') },
		};
		k.account.fill(0);
		return out;
	}

	/**
	 * First-time setup of the account vault and the root together (§ R4, R6):
	 * the codes are made here and shown once the server has both. opts:
	 * { acknowledged, passphrase } — a passphrase only for an account whose
	 * passkeys cannot hold a key (R8), in which case no passkey is used.
	 * Resolves { result, codes, rootSession }.
	 */
	async function setupVault(opts) {
		opts = opts || {};
		var fresh = await newRoot();
		var set = await makeCodeSet(fresh.salt);
		if (opts.passphrase) {
			var k = await VaultCrypto.passphraseKeks(VaultCrypto.passphraseForms(opts.passphrase)[0], fresh.salt, fresh.kdfParams);
			var made = await rootPayload(fresh, set, { phraseRootKek: k.root });
			var phraseKek = VaultCrypto.b64urlEncode(k.account);
			k.account.fill(0);
			var result = await sendCodes(set.post.id, function () {
				return api('vault_setup_passphrase', { acknowledged: 1,
					passphrase_kek: phraseKek, code_set: set.post, root: made.payload });
			});
			return { result: result, codes: set.codes, rootSession: made.session };
		}
		var opt = await api('vault_setup_options', { with_root: 1 });
		var derived = await JoineryPasskeys.derive(opt.options);
		if (!derived.prfOutput) {
			// The server records a passkey that cannot hold a key (it is what
			// makes the passphrase route available) and refuses with
			// prf_unsupported: post the attempt for it to see.
			await api('vault_setup_verify', { acknowledged: 1, credential: derived.response, code_set: set.post, root: {} });
			throw new Error('This passkey did not return a derived secret.');
		}
		var credentialId = derived.response.rawId || derived.response.id;
		var secondKek = derived.secondOutput ? await prfKek(derived.secondOutput) : (await rootPasskeyKek(credentialId)).kek;
		var madeP = await rootPayload(fresh, set, { passkey: { credentialId: credentialId, kek: secondKek } });
		var res = await sendCodes(set.post.id, function () {
			return api('vault_setup_verify', { acknowledged: 1, credential: derived.response, code_set: set.post, root: madeP.payload });
		});
		return { result: res, codes: set.codes, rootSession: madeP.session };
	}

	/**
	 * Give the root a wrapping for a passkey that opens the account vault but
	 * not yet the root (enrolled before the root existed, or just added):
	 * secondOutput is that passkey's root output from its own touch, or null for
	 * an authenticator that returns one output: it is then touched once more.
	 */
	/**
	 * Open the root without the passkey in hand (a passkey that opens the
	 * account vault but not the root, specs/one_vault_experience.md § D5).
	 * 'code' and 'passphrase' derive the root half here and try the root's own
	 * wrappings from its keyring view; 'passkey' is a second touch for the
	 * root's PRF context. Nothing is posted: the code is not used up and no
	 * window or linked device is ended, because nothing was lost — one passkey
	 * is catching up. Resolves a root session, or null when the value opens
	 * no wrapping.
	 */
	async function openRootWith(st, method, value) {
		var rootSt = st.root || {};
		if (!rootSt.set_up) return null;
		if (method === 'passkey') {
			var d = await rootPasskeyKek();
			return openRoot(rootSt, d.kek, 'passkey', d.credentialId);
		}
		if (method === 'passphrase') {
			var p = await openRootWithPhrase(rootSt, value);
			p.account.fill(0);
			return p.rootSession;
		}
		var c = await VaultCrypto.codeKeks(value, rootSt.salt);
		c.account.fill(0);
		return openRoot(rootSt, c.root, 'recovery');
	}

	async function addRootPasskey(rootSession, credentialId, secondOutput) {
		var kek = secondOutput ? await prfKek(secondOutput) : (await rootPasskeyKek(credentialId)).kek;
		var blob = await rootSession.wrapUnder(kek, 'passkey', credentialId);
		return api('vault_client_add_wrapping', { scope: ROOT, wrapping: {
			unlocker_type: 'passkey', credential_id: credentialId, wrapped_secret_key: blob } });
	}

	return {
		DEFAULT_RECOVERY_COUNT: DEFAULT_RECOVERY_COUNT,
		ensureUnlocked: ensureUnlocked,
		rotationPlan: rotationPlan,
		pendingStatus: pendingStatus,
		showRecoveryCodes: showRecoveryCodes,
		sessionFrom: function (scope, secretKeyBytes, publicKeyB64) { return makeSession(scope, secretKeyBytes, publicKeyB64); },
		adFor: adFor,
		isSupported: function () { return VaultCrypto.isSupported(); },
		status: status,
		derivePasskeyKek: derivePasskeyKek,
		setup: setup,
		unlockWithPasskey: unlockWithPasskey,
		unlockWithPassphrase: unlockWithPassphrase,
		unlockWithRecovery: unlockWithRecovery,
		// the one vault
		ROOT: ROOT,
		makeCodeSet: makeCodeSet,
		sendCodes: sendCodes,
		CODES_UNCONFIRMED: CODES_UNCONFIRMED,
		openRoot: openRoot,
		openThroughRoot: openThroughRoot,
		contentSession: contentSession,
		addRootWrapping: addRootWrapping,
		addRootPasskey: addRootPasskey,
		openRootWith: openRootWith,
		rootPasskeyKek: rootPasskeyKek,
		passkeyUnlock: passkeyUnlock,
		passphraseUnlock: passphraseUnlock,
		passphraseAccountKeks: passphraseAccountKeks,
		codeUnlock: codeUnlock,
		enrolmentUnlocker: enrolmentUnlocker,
		replacementCodes: replacementCodes,
		passphraseEnrolment: passphraseEnrolment,
		setupVault: setupVault,
		prove: prove,
		tryProve: tryProve,
	};
})();
