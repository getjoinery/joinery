/*
 * /profile/security: the two-step, passkey, vault, private-AI and key-rotation
 * panels (views/profile/security.php). Each part does nothing when its panel
 * is not on the page. The page's values come from #profile-security-config:
 *   user_id   the signed-in user, for the passkey list;
 *   lab_hint  whether a failed activation may point at /admin/admin_passkey_lab;
 *   stepup    the step-up state handed to JoineryPasskeys.confirmForms;
 *   in_app   whether this page is shown inside the phone app, whose sign-in ends with every other one;
 *   only_touch  whether the account's keys can only be touched, so none confirms a sensitive action.
 *
 * Loaded deferred, after passkeys.js, vault-crypto.js and recovery-readiness.js.
 *
 * @version 1.16 - what a person removes or changes names the phones that no longer open their Private content
 * @version 1.15 - removing a passkey offers to sign out everywhere else with it
 * @version 1.14 - new recovery codes are shown in the dialog that closes only once they are saved, and shown too when the answer
 *   to storing them was lost; a passkey that gave no vault key once can be tried again
 * @version 1.13 - adding a passkey, and replacing the recovery codes, ask for one touch of a passkey already there, not two
 * @version 1.12 - a passkey that cannot work at this site's address is labelled beside its name, vault or not; one not known
 *   to work there says so, and can be checked
 * @version 1.11 - a key that gives no vault secret when it is created (most security keys) is activated in a second step;
 *   a passkey the root vault does not know says it opens part of the vault, and how to finish; removing or
 *   deactivating a passkey locks the vault here too; a key with no PIN is told to get one before it is activated
 * @version 1.10 - a key that cannot unlock the vault is no longer called U2F-only: a PIN or another app may be what it lacks
 * @version 1.9 - the page to return to is tested with joinerySameSitePath(), like every other
 * @version 1.8 - an account whose keys can only be touched sets up an authenticator app with its password and a touch, is
 *   told so when it adds the key, and is not asked for a confirmation its key cannot give
 * @version 1.7 - renaming a passkey redraws the vault's unlocker table, and leaves recovery codes on screen
 * @version 1.6 - every action call goes through joineryApi.post(): the session's current token, one retry on a stale
 *   one, and the signed-out notice
 * @version 1.5 - the change-passphrase button also asks the second factor before the phrase is typed
 * @version 1.4 - the passphrase button asks the second factor before the phrase is typed
 * @version 1.3 - a passkey that cannot hold a key reveals #vault-phrase-fallback (the passphrase's cost and the
 *                passkeys that can); the phrase is chosen by that panel's own button, not a confirm
 * @version 1.2 - passkeys made on another domain are listed apart, as not working here, with Remove only
 * @version 1.1 - the passphrase prompts say a vault a passphrase opens holds nothing only the devices may open
 * @version 1.0
 */
(function () {
'use strict';
var CFG = (window.joineryPageData && joineryPageData('profile-security-config')) || {};

// ── Used by the passkey panel and the vault's ─────────────────────────────
// The phones that a passkey or a passphrase had let open Private content
// stop with it (includes/AppUnlock.php). The sentence that names them, or ''.
function phonesRemoved(data) {
    var names = (data && data.phones_removed) || [];
    if (!names.length) return '';
    return (names.length === 1 ? 'This phone can no longer open your Private content: ' : 'These phones can no longer open your Private content: ')
        + names.join(', ') + '. Set ' + (names.length === 1 ? 'it' : 'them') + ' up again in the app.';
}
async function sayPhonesRemoved(data, before) {
    var said = [before, phonesRemoved(data)].filter(Boolean).join(' ');
    if (said) await JoineryModal.alertAsync(said);
    // The lists of apps and linked computers are drawn by the server.
    if (phonesRemoved(data)) window.location.reload();
}

// ── Two-step: the menu's Regenerate and Turn off ──────────────────────────
document.addEventListener('DOMContentLoaded', function () {
    if (!document.getElementById('totp-regen-menu-btn')) return;
    document.getElementById('totp-regen-menu-btn').addEventListener('click', function () {
        var f = document.getElementById('totp-regen-form');
        if (f.requestSubmit) f.requestSubmit(); else f.submit();
    });
    document.getElementById('totp-disable-menu-btn').addEventListener('click', function () {
        var block = document.getElementById('totp-disable-block');
        block.classList.remove('d-none');
        block.querySelector('input[name="confirm_code"]').focus();
    });
});

// ── Authenticator app, for keys that can only be touched ─────────────────
// The password and a touch prove the set-up; the form then posts without the
// password, and the page starts the set-up as it does for anyone.
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('app-setup-form');
    if (!form || !window.JoineryPasskeys) return;
    var password = document.getElementById('app-setup-password');
    var button = form.querySelector('[type="submit"]');
    // On the window and before the form's own handlers: the validator leaves a
    // submit alone that is already stopped, and would post the password otherwise.
    window.addEventListener('submit', async function (e) {
        if (e.target !== form) return;
        e.preventDefault();
        if (button.disabled) return;
        if (!password.value) { password.focus(); return; }
        button.disabled = true;
        try {
            var answer = await joineryApi.post('totp_setup_passkey_options', {});
            if (!answer.second_factor_required) {
                var credential = await JoineryPasskeys.authenticate(answer.options);
                answer = await joineryApi.post('totp_setup_passkey_verify',
                    { credential: credential, current_password: password.value });
            }
            if (answer.second_factor_required) {
                window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/profile/security');
                return;
            }
            password.disabled = true;
            form.submit();
        } catch (err) {
            button.disabled = false;
            JoineryModal.alert((err && err.message) || 'Could not set up the app.');
        }
    }, true);
});

// ── Guided-flow return ────────────────────────────────────────────────────
// Guided-flow return (specs/mailbox_protection_ceremony.md): a page that
// sent the user here to set up a vault or passkey passes ?return=<path>;
// completing that setup navigates straight back. A path on this site only
// (joinerySameSitePath() in base.js, the one test for it).
window.jyMaybeReturn = function () {
    var target = new URLSearchParams(window.location.search).get('return') || '';
    if (typeof window.joinerySameSitePath !== 'function' || !window.joinerySameSitePath(target)) {
        return false;
    }
    window.location.assign(target);
    return true;
};

// ── Passkeys ──────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', function () {
    var panel = document.getElementById('passkeys-panel');
    if (!panel) return;
    if (!window.JoineryPasskeys || !JoineryPasskeys.isSupported()) return;
    panel.classList.remove('d-none');

    var tableBody = document.getElementById('passkeys-table-body');
    var table = document.getElementById('passkeys-table');
    var empty = document.getElementById('passkeys-empty');
    var addBtn = document.getElementById('passkey-add-btn');
    var credentialCount = 0;

    // An action call goes through the shared transport (joineryApi.post():
    // the session's current token, one retry on a stale one, the signed-out
    // notice) and comes back in the envelope shape the callers read (.data).
    // The one GET, the passkey list, is a plain read.
    function apiFetch(url, options) {
        options = options || {};
        if (options.method === 'POST') {
            return joineryApi.post(url, options.body ? JSON.parse(options.body) : {}).then(function (data) {
                var json = { data: data };
                // Sensitive action needs a fresh second-factor step-up (a 2xx
                // render carrying the flag, not an error): confirm identity, then
                // return here to retry (specs/mailbox_security_levels.md § 5.5).
                // Halt the chain with a never-resolving promise — the page is
                // navigating away, so no caller's catch should fire an alert.
                // withSecondFactor() takes the flag back to try a passkey here first.
                if (json.data && json.data.second_factor_required && !options.stepUpHere) {
                    return goVerifyStepUp();
                }
                return json;
            }, function (err) {
                // A server refusal carries its one precise reason;
                // the flag lets failure surfaces show it alone
                // instead of guessing at browser-prompt causes.
                if (err && err.status) err.fromServer = true;
                throw err;
            });
        }
        return fetch(url, { headers: { 'X-Joinery-Csrf': joineryApi.csrf() }, credentials: 'same-origin' }).then(async function (res) {
            var json;
            try {
                json = await res.json();
            } catch (parseError) {
                throw new Error(joineryApi.notJsonMessage(res.status));
            }
            if (!res.ok) {
                var err = new Error(json.error || 'Request failed.');
                err.fromServer = true;
                throw err;
            }
            return json;
        });
    }

    function goVerifyStepUp() {
        window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/profile/security');
        return new Promise(function () {});
    }

    // Vault activation state for the badge column. null = no vault
    // set up (column hidden, no vault menu items).
    var vaultStatus = null;
    function loadVaultStatus() {
        return apiFetch('vault_status', { method: 'POST', body: '{}' }).then(function (json) {
            vaultStatus = (json.data && json.data.set_up) ? json.data : null;
        }).catch(function () { vaultStatus = null; });
    }
    function vaultActiveIds() {
        var ids = {};
        if (vaultStatus) {
            (vaultStatus.wrappings || []).forEach(function (w) {
                if (w.unlocker_type === 'passkey' && w.credential_id) ids[w.credential_id] = true;
            });
        }
        return ids;
    }

    // Which part of the vault this passkey opens: 'all', 'account' (not the
    // end-to-end content, which opens through the root vault), 'root', or ''.
    // A passkey added while the root was shut opens the account part only,
    // until its first unlock teaches the root.
    function vaultReach(passkey, activeIds) {
        var account = !!activeIds[passkey.pkc_passkey_credential_id];
        var root = (vaultStatus && vaultStatus.root) || {};
        if (!root.set_up) return account ? 'all' : '';
        var opensRoot = (root.wrappings || []).some(function (w) {
            return w.unlocker_type === 'passkey' && w.credential_id === passkey.pkc_credential_id;
        });
        return account && opensRoot ? 'all' : (account ? 'account' : (opensRoot ? 'root' : ''));
    }

    // The server has ended every unlock window: lock what this browser still
    // holds, and draw the passkeys and the vault again.
    async function passkeyRemoved() {
        if (vaultStatus && window.JoineryVaultLock) await JoineryVaultLock.lock();
        document.dispatchEvent(new CustomEvent('joinery:vault-changed'));
        await reloadAll();
    }

    function menuItem(label, handler, danger) {
        var b = document.createElement('button');
        b.type = 'button';
        if (danger) b.className = 'jy-action-danger';
        b.textContent = label;
        b.addEventListener('click', handler);
        return b;
    }

    // Whether a passkey works at all is said beside its name, on every account;
    // the Vault column is only there with a vault.
    function nameTag(cell, text, className) {
        var tag = document.createElement('span');
        tag.className = 'badge ' + className;
        tag.textContent = text;
        cell.appendChild(document.createTextNode(' '));
        cell.appendChild(tag);
    }

    function renderRow(passkey, activeIds) {
        var tr = document.createElement('tr');

        var nameTd = document.createElement('td');
        nameTd.textContent = passkey.pkc_label || 'Passkey';
        var elsewhere = passkey.works_here === false;
        if (elsewhere) {
            // Made for another domain this site used to have: it can never
            // sign in here again, so it is only offered for removal.
            nameTag(nameTd, 'Doesn\u2019t work here', 'badge-danger');
            var note = document.createElement('div');
            note.className = 'text-muted';
            note.textContent = 'Made for ' + (passkey.pkc_rp_id || 'another address') + ', which this site no longer uses. Add a new passkey or an authenticator app, then remove this one.';
            nameTd.appendChild(note);
        }
        // From before the site recorded which address a passkey was made for,
        // and not used since: it may be from an earlier address.
        var unproven = !elsewhere && passkey.address_known === false;
        if (unproven) {
            nameTag(nameTd, 'May not work here', 'badge-warning');
            var doubt = document.createElement('div');
            doubt.className = 'text-muted';
            doubt.textContent = 'It could be from an earlier address of this site. '
                + (passkey.touch_only ? 'Sign in with it once to find out.' : 'Choose Check from Actions to find out.');
            nameTd.appendChild(doubt);
        }
        tr.appendChild(nameTd);

        var createdTd = document.createElement('td');
        createdTd.textContent = passkey.pkc_create_time ? new Date(passkey.pkc_create_time + 'Z').toLocaleDateString() : '';
        tr.appendChild(createdTd);

        var lastUsedTd = document.createElement('td');
        lastUsedTd.textContent = passkey.pkc_last_used_time ? new Date(passkey.pkc_last_used_time + 'Z').toLocaleString() : 'Never';
        tr.appendChild(lastUsedTd);

        var reach = vaultReach(passkey, activeIds);
        var capability = passkey.vault_capability || 'unknown';
        var triedAndFailed = capability === 'incapable' && !!passkey.pkc_prf_failed_time && !passkey.touch_only;
        if (vaultStatus) {
            var vaultTd = document.createElement('td');
            var badge = document.createElement('span');
            if (elsewhere || unproven) {
                badge.className = 'text-muted';
                badge.textContent = '\u2013'; // the tag beside its name says why
            } else if (reach === 'all') {
                badge.className = 'badge badge-success';
                badge.textContent = 'Vault active';
            } else if (reach) {
                badge.className = 'badge badge-warning';
                badge.textContent = 'Opens part of your vault';
                badge.title = reach === 'account'
                    ? 'This passkey does not open your end-to-end encrypted content yet. Choose Finish activating from Actions.'
                    : 'This passkey opens only your end-to-end encrypted content. Activate it from Actions to open the rest.';
            } else if (capability === 'incapable') {
                // Not a warning: nothing is wrong. The reason is not known
                // here: an old U2F key, an app that cannot hold a key
                // (Bitwarden), or a newer key added with no PIN set.
                badge.className = 'badge badge-muted';
                badge.textContent = 'Sign-in only';
                badge.title = triedAndFailed
                    ? 'This passkey signs you in. When it was asked for a vault key it gave none, which can be the browser\'s doing: try activating it again in another browser, from Actions.'
                    : 'This passkey signs you in, but it cannot unlock your vault. If it is a newer security key, such as a YubiKey 5, set a PIN on it, then remove it here and add it again.';
            } else {
                badge.className = 'badge badge-warning';
                badge.textContent = 'Not activated';
                badge.title = passkey.touch_only
                    ? 'This key signs you in, but it has only ever answered to a touch, and unlocking your vault needs its PIN. Set a PIN on it, then activate it from Actions.'
                    : capability === 'capable'
                    ? 'This passkey signs you in but cannot unlock your vault yet — activate it from Actions.'
                    : 'This passkey signs you in but cannot unlock your vault yet. Activating will test whether this authenticator supports vault unlock.';
            }
            vaultTd.appendChild(badge);
            tr.appendChild(vaultTd);
        }

        var actionsTd = document.createElement('td');
        actionsTd.className = 'text-end';

        var dd = document.createElement('details');
        dd.className = 'jy-actions-dropdown';
        var summary = document.createElement('summary');
        summary.className = 'btn btn-secondary';
        summary.textContent = 'Actions';
        dd.appendChild(summary);
        var menu = document.createElement('div');
        menu.className = 'jy-actions-menu';
        if (!elsewhere) {
            menu.appendChild(menuItem('Rename', function () { renamePasskey(passkey); }));
        }
        if (unproven && !passkey.touch_only) {
            menu.appendChild(menuItem('Check', function () { checkPasskey(passkey); }));
        }
        if (vaultStatus && !elsewhere) {
            if (reach === 'account') {
                menu.appendChild(menuItem('Finish activating', function () { finishActivation(passkey); }));
            }
            if (reach) {
                menu.appendChild(menuItem('Deactivate for vault', function () { deactivateForVault(passkey); }));
            }
            if (reach !== 'all' && reach !== 'account' && (capability !== 'incapable' || triedAndFailed)) {
                // Offered for 'unknown' too: registration-time reporting
                // is not proof, and the ceremony is the real test. Withheld
                // only from a key that can hold no secret by its make. One
                // that gave none when it was tried may in another browser.
                menu.appendChild(menuItem(triedAndFailed ? 'Try activating again' : 'Activate for vault', function () { activateForVault(passkey); }));
            }
        }
        menu.appendChild(menuItem('Remove', function () { revokePasskey(passkey); }, true));
        dd.appendChild(menu);
        actionsTd.appendChild(dd);

        tr.appendChild(actionsTd);
        return tr;
    }

    function loadPasskeys() {
        // numperpage is REQUIRED, not a tuning knob: an API collection
        // read defaults to 3 rows per page (docs/api.md), so without it
        // a fourth passkey enrolls successfully and then never appears —
        // unrenamable, unrevokable, and unactivatable, with the browser
        // still refusing to enroll it again because it is already there.
        // This list is never paged, so it asks for all of them.
        // any_domain: passkeys made on another domain too, so they can be
        // seen and removed; they are not counted (works_here false).
        return apiFetch('/api/v1/Passkeys?numperpage=200&any_domain=1&user_id=' + encodeURIComponent(CFG.user_id || 0) + '').then(function (json) {
            var all = json.data || [];
            var credentials = all.filter(function (p) { return p.works_here !== false; });
            // A collection read applies no ORDER BY unless one is asked
            // for, so without this the rows arrive in whatever order the
            // database returns them. Oldest first, matching what the
            // Added column implies.
            credentials.sort(function (a, b) {
                return String(a.pkc_create_time || '').localeCompare(String(b.pkc_create_time || ''));
            });
            credentialCount = credentials.length;
            // The vault panel offers setup only to an account with a
            // passkey to wrap the key under; it reads the count here.
            window.joineryPasskeyCount = credentials.length;
            document.dispatchEvent(new CustomEvent('joinery:passkeys-loaded', { detail: { count: credentials.length } }));
            var activeIds = vaultActiveIds();
            document.getElementById('passkeys-vault-th').classList.toggle('d-none', !vaultStatus);
            tableBody.innerHTML = '';
            credentials.forEach(function (passkey) { tableBody.appendChild(renderRow(passkey, activeIds)); });
            all.filter(function (p) { return p.works_here === false; })
                .forEach(function (passkey) { tableBody.appendChild(renderRow(passkey, {})); });
            table.classList.toggle('d-none', !all.length);
            empty.classList.toggle('d-none', !!all.length);
        });
    }
    function reloadAll() {
        return loadVaultStatus().then(loadPasskeys);
    }
    document.addEventListener('joinery:vault-changed', reloadAll);

    // Ask for this one passkey. An answer proves it works at this address, and
    // the server records that.
    async function checkPasskey(passkey) {
        var name = '\u201c' + (passkey.pkc_label || 'This passkey') + '\u201d';
        try {
            await JoineryPasskeys.stepUp(true, passkey.pkc_passkey_credential_id);
        } catch (e) {
            JoineryModal.alert(e && e.name === 'NotAllowedError'
                ? name + ' did not answer. If you have it with you, it does not work here: remove it, then add it again.'
                : (e && e.message) || 'Could not check this passkey.');
            return;
        }
        await reloadAll();
        JoineryModal.alert(name + ' works here.');
    }

    async function renamePasskey(passkey) {
        var label = await JoineryModal.promptAsync('Rename this passkey:', { defaultValue: passkey.pkc_label || '', confirmLabel: 'Rename' });
        if (label === null || label.trim() === '') return;
        try {
            await apiFetch('passkey_rename', {
                method: 'POST',
                body: JSON.stringify({ credential_id: passkey.pkc_passkey_credential_id, label: label.trim() }),
            });
            await loadPasskeys();
            document.dispatchEvent(new CustomEvent('joinery:passkey-renamed'));
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not rename passkey.');
        }
    }

    // Which removal: 'only' the passkey, 'everywhere' for a device that is
    // gone and may still be signed in, or null.
    function askRemoval(label) {
        return new Promise(function (resolve) {
            var choice = null;
            var body = document.createElement('div');
            [
                'Remove "' + label + '"? It will no longer be able to sign in to this account.',
                'Browsers and apps that are already signed in stay signed in. If a device was lost or stolen, sign out everywhere else too: '
                    + 'other browsers, phone apps, mail programs and linked computers then have to sign in again. ' + (CFG.in_app ? 'This app is signed out too.' : 'This browser stays signed in.'),
            ].forEach(function (text) {
                var p = document.createElement('p');
                p.textContent = text;
                body.appendChild(p);
            });
            var opened = JoineryModal.open(body, { buttons: [
                { label: 'Cancel', style: 'secondary' },
                { label: 'Remove', style: 'danger', onClick: function () { choice = 'only'; } },
                { label: 'Remove and sign out everywhere else', style: 'danger', onClick: function () { choice = 'everywhere'; } },
            ] });
            opened.dialog.addEventListener('close', function () { resolve(choice); }, { once: true });
        });
    }

    async function revokePasskey(passkey) {
        var choice = await askRemoval(passkey.pkc_label || 'this passkey');
        if (!choice) return;
        try {
            // Removing is a sensitive action: the server asks for a fresh
            // second-factor confirmation.
            var answer = await withSecondFactor('passkey_revoke', JSON.stringify({
                credential_id: passkey.pkc_passkey_credential_id,
                sign_out_elsewhere: choice === 'everywhere',
            }));
            await passkeyRemoved();
            if (choice !== 'everywhere' || !answer || !answer.data) {
                await sayPhonesRemoved(answer && answer.data);
                return;
            }
            await JoineryModal.alertAsync(answer.data.signed_out_elsewhere
                ? (CFG.in_app ? 'The passkey is removed, and everything is signed out, this app too. Sign in again to go on.'
                    : 'The passkey is removed, and everything else is signed out.')
                : 'The passkey is removed, but the other browsers could not be signed out. Change your password to sign them out.');
            // The lists of apps and linked computers are drawn by the server.
            window.location.reload();
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not remove the passkey.');
        }
    }

    // Run an action the server answers with second_factor_required until
    // a step-up is fresh. A passkey on this device confirms it right here;
    // when none answers (the one being replaced or revoked may be the
    // lost one), /profile/verify-stepup takes the authenticator app or a vault
    // recovery code instead and comes back, and the next try needs no
    // confirmation.
    async function withSecondFactor(url, body, hint) {
        var json = await apiFetch(url, { method: 'POST', body: body, stepUpHere: true });
        if (!(json.data && json.data.second_factor_required)) return json;
        if (credentialCount === 0 || CFG.only_touch) return goVerifyStepUp();
        if (hint) showFlowHint(hint);
        try {
            await JoineryPasskeys.stepUp();
        } catch (e) {
            return goVerifyStepUp();
        }
        return apiFetch(url, { method: 'POST', body: body });
    }

    // Wrap the vault key under one named passkey (an unlock-capable
    // "activation"). The credential id scopes the ceremony to that
    // passkey — without it the browser would accept any enrolled
    // credential and activate whichever one the user happened to
    // touch, leaving the row they clicked still reading "Not
    // activated". Two prompts: the NEW passkey derives its key,
    // then an unlocker the vault already has confirms it's you —
    // the wrapping is produced only in the request that presents
    // both. Returns the label the server actually activated.
    async function runVaultActivation(credentialId) {
        var options = await apiFetch('vault_add_passkey_options', {
            method: 'POST',
            body: JSON.stringify({ credential_id: credentialId, with_root: 1 }),
        });
        // The same touch gives the root vault's output, kept here
        // (specs/one_vault_experience.md § R1).
        var derived = await JoineryPasskeys.derive(options.data.options);
        var unlocker = await JoineryVaultLock.collectUnlocker('to let this passkey open your vault');
        if (!unlocker) { throw new Error('Confirmation was cancelled.'); }
        var result = await apiFetch('vault_add_passkey_verify', { method: 'POST', body: JSON.stringify({ credential: derived.response, unlocker: unlocker }) });
        var whole = await rootLearnsPasskey(derived.response.rawId || derived.response.id, derived.secondOutput);
        document.dispatchEvent(new CustomEvent('joinery:vault-changed'));
        if (!whole && unlocker.code_kek) await codeSpentHalfWay();
        return (result.data && result.data.label) || 'Passkey';
    }

    // A passkey that opens the account vault also opens the root, so
    // one touch keeps opening everything. Needs the root open here and
    // that passkey's root output; best effort — a passkey the root
    // does not know yet catches up at its first unlock. Resolves whether the
    // root knows it now.
    async function rootLearnsPasskey(credentialB64, secondOutput) {
        if (!window.JoinerySealed || !JoinerySealed.rootSession() || !credentialB64) return false;
        // A key that returns one output at a time is touched once more.
        if (!secondOutput) showFlowHint('Last step — use the same passkey once more, so it opens your end-to-end content too.');
        var learned = false;
        try {
            await VaultKeyring.addRootPasskey(JoinerySealed.rootSession(), credentialB64, secondOutput);
            learned = true;
        } catch (e) { /* caught up at its first unlock */ }
        if (!secondOutput) clearFlowHint();
        return learned;
    }

    // Catching up takes another way into the root. After a recovery code that
    // may be gone (the code is spent, the old passkey lost), so it is finished
    // here, while this page still holds the root open.
    async function codeSpentHalfWay() {
        await JoineryModal.alertAsync('This passkey opens your vault, but not your end-to-end encrypted content yet, and the recovery code you gave is used up. '
            + 'Before you leave this page, make sure you still have a way in: make new recovery codes now, from the vault\'s Actions menu, and save them.');
    }

    // The root output of a passkey registered just now: one touch of
    // it, asked for only while the root is open.
    // None is needed when making it already gave that output (secondOutput).
    async function rootLearnsNewPasskey(internalId, credentialB64, secondOutput) {
        if (!window.JoinerySealed || !JoinerySealed.rootSession()) return;
        if (secondOutput) return rootLearnsPasskey(credentialB64, secondOutput);
        showFlowHint('Last step — tap the new passkey once more so it opens your end-to-end content too.');
        try {
            var options = await apiFetch('vault_add_passkey_options', {
                method: 'POST', body: JSON.stringify({ credential_id: internalId, with_root: 1 }) });
            var derived = await JoineryPasskeys.derive(options.data.options);
            await rootLearnsPasskey(derived.response.rawId || derived.response.id, derived.secondOutput);
        } catch (e) { /* caught up at its first unlock */ }
    }

    // A server refusal (no unlock window, no PRF output, step-up
    // needed) states its one reason — show that reason alone. Only
    // the browser prompt itself is opaque: it reports refusal,
    // cancel, wrong authenticator and a PIN-less key identically,
    // by design, so only that path names the live possibilities —
    // and says which passkey was expected, since tapping the wrong
    // authenticator fails here rather than silently activating it.
    function activationFailureMessage(passkey, err) {
        var label = passkey.pkc_label || 'this passkey';
        var labHint = CFG.lab_hint ? ' Test the authenticator one variable at a time at /admin/admin_passkey_lab.' : '';
        if (err && err.fromServer) {
            return 'Could not activate "' + label + '" for your vault: ' + err.message + labHint;
        }
        return 'Could not activate "' + label + '" for your vault — the browser reported '
            + 'a failed prompt without saying why (it never does). Make sure you answer the '
            + 'prompt with "' + label + '" itself, not another passkey; a security key also '
            + 'needs a PIN set. If you cancelled, just try again.'
            + (err && err.message ? ' (' + err.message + ')' : '')
            + labHint;
    }

    async function activateForVault(passkey) {
        if (!await JoineryModal.confirmAsync('Activate "' + (passkey.pkc_label || 'this passkey') + '" for your vault? Use that passkey when the browser prompts.', { confirmLabel: 'Activate', confirmStyle: 'primary' })) return;
        try {
            var activated = await runVaultActivation(passkey.pkc_passkey_credential_id);
            JoineryModal.alert('"' + activated + '" can now unlock your vault.');
        } catch (e) {
            JoineryModal.alert(activationFailureMessage(passkey, e));
        }
    }

    // The one unlock, answered with this passkey: it asks once for another way
    // into the root vault, which then learns this passkey (vault-lock.js).
    async function finishActivation(passkey) {
        var label = passkey.pkc_label || 'this passkey';
        if (!await JoineryModal.confirmAsync('Unlock your vault with "' + label + '". You are then asked once for a recovery code or another passkey, and after that "'
            + label + '" opens everything.', { confirmLabel: 'Continue', confirmStyle: 'primary' })) return;
        if (await JoineryVaultLock.unlock({ reason: 'with "' + label + '"' })) await reloadAll();
    }

    async function deactivateForVault(passkey) {
        if (!await JoineryModal.confirmAsync('Deactivate "' + (passkey.pkc_label || 'this passkey') + '" for your vault? It will still sign you in, but can no longer unlock your sealed content.', { confirmLabel: 'Deactivate' })) return;
        try {
            // Sensitive: the server demands a recent step-up.
            var answer = await withSecondFactor('vault_passkey_deactivate',
                JSON.stringify({ credential_id: passkey.pkc_passkey_credential_id }));
            await passkeyRemoved();
            await sayPhonesRemoved(answer && answer.data);
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not deactivate this passkey for your vault.');
        }
    }

    var pwRow = document.getElementById('passkey-password-row');
    var pwInput = document.getElementById('passkey-current-password');

    var flowHint = document.getElementById('passkey-flow-hint');
    function showFlowHint(text) {
        flowHint.textContent = text;
        flowHint.classList.remove('d-none');
    }
    function clearFlowHint() {
        flowHint.classList.add('d-none');
        flowHint.textContent = '';
    }

    async function addPasskey(currentPassword) {
        var label = await JoineryModal.promptAsync('Label this passkey (e.g. "MacBook Touch ID"):', { confirmLabel: 'Continue' });
        if (label === null) return;
        addBtn.disabled = true;
        try {
            var body = { with_root: 1 };
            if (currentPassword) body.current_password = currentPassword;
            var stepOne = 'Step 1 of 2 — Confirm it\'s you with a passkey you already have. The prompt to create the new one comes next.';
            var unlocker = null;
            var options;
            if (credentialCount > 0 && !CFG.only_touch && window.JoineryVaultLock && JoineryVaultLock.passkeyOpens(vaultStatus)) {
                // One touch of a passkey that opens the vault confirms it is
                // you and lets the new one open the vault: it goes with
                // passkey_register_verify, which takes it as both.
                options = await apiFetch('passkey_register_options', { method: 'POST', body: JSON.stringify(body), stepUpHere: true });
                if (options.data.second_factor_required) {
                    showFlowHint(stepOne);
                    try {
                        unlocker = await JoineryVaultLock.confirmWithPasskey();
                    } catch (e) {
                        return goVerifyStepUp();
                    }
                    body.confirm_with_unlocker = 1;
                    options = await apiFetch('passkey_register_options', { method: 'POST', body: JSON.stringify(body) });
                }
            } else {
                options = await withSecondFactor('passkey_register_options', JSON.stringify(body), stepOne);
            }
            if (credentialCount > 0) {
                showFlowHint('Step 2 of 2 — Now create the new passkey. This is where you pick a security key or another device.');
            }
            var made = await JoineryPasskeys.create(options.data.options);
            var credential = made.response;
            // Vault-active by default. Where the creation itself derived
            // the vault key, the same request can write its wrapping when
            // an unlocker the vault already has confirms it's you. Most
            // security keys derive nothing until they are used: those are
            // activated in a second step, below. Backing out of either
            // leaves the passkey enrolled and not yet activated — the
            // Activate action remains.
            var madeKey = !!(((credential.clientExtensionResults || {}).prf || {}).results || {}).first;
            if (!unlocker && vaultStatus && madeKey && window.JoineryVaultLock) {
                showFlowHint('One more step — confirm with a passkey, your passphrase or a recovery code you already have, so the new passkey can open your vault too.');
                try {
                    unlocker = await JoineryVaultLock.collectUnlocker('to let the new passkey open your vault',
                        'Don\'t have one? Choose Skip: the passkey is still added and signs you in, and can be activated for your vault later.');
                } catch (e) {
                    unlocker = null;
                }
            }
            // The touch in hand also lets a key that derived nothing open the
            // vault, if that key is used once more before it is sent.
            var used = null, useFailed = null;
            var offered = !!(unlocker && !madeKey && made.verified);
            if (offered && await JoineryModal.confirmAsync('Use "' + label + '" once more now, so it can open your encrypted vault too.',
                { confirmLabel: 'Continue', cancelLabel: 'Not now', confirmStyle: 'primary' })) {
                clearFlowHint();
                try {
                    var use = (await apiFetch('vault_add_passkey_options', { method: 'POST', body: JSON.stringify({ with_root: 1 }) })).data.options;
                    // The server does not know the new passkey yet; it takes
                    // no other one's answer for it.
                    use.allowCredentials = [{ type: 'public-key', id: credential.rawId }];
                    used = await JoineryPasskeys.derive(use);
                } catch (e) { useFailed = e; }
            }
            // A confirmation that went stale meanwhile is asked for again here.
            var regResult = await withSecondFactor('passkey_register_verify',
                JSON.stringify({ credential: credential, label: label, unlocker: unlocker, derivation: used ? used.response : null }));
            // First factor enrolled: sign-in behavior just changed — say so
            // inline, once, right where the enrollment happened.
            if (regResult.data && regResult.data.became_second_factor) {
                document.getElementById(regResult.data.touch_only ? 'touch-only-notice' : 'passkey-second-factor-notice')
                    .classList.remove('d-none');
            }
            pwRow.classList.add('d-none');
            pwInput.value = '';
            await reloadAll();

            var newPasskey = (regResult.data && regResult.data.passkey) || {};
            var newId = newPasskey.pkc_passkey_credential_id;

            // A key that only answered to a touch cannot unlock a vault, so
            // running the activation ceremony on it would only produce the
            // browser's opaque "this security key can't be used". Say so
            // here instead, and make the user answer for it. An old U2F key
            // never will; a newer one with no PIN set looks the same in a
            // browser that does not report what the key can do.
            //
            // The modal necessarily lands AFTER the credential exists —
            // capability is only knowable from the registration response,
            // so there is nothing to warn about until the key is
            // enrolled. That is why the second button removes it rather
            // than cancelling: the choice offered has to be a real one.
            if (vaultStatus && newPasskey.vault_capability === 'incapable') {
                var remove = await JoineryModal.confirmAsync(
                    'Your key was added and will sign you in, but it only answered to a touch, so it cannot unlock your encrypted vault. '
                    + 'If it is a newer key, such as a YubiKey 5, remove it, set a PIN on it and add it again. '
                    + 'An older U2F key can only sign you in. Keep it as a sign-in key, or remove it?',
                    { confirmLabel: 'Remove it', cancelLabel: 'Keep for sign-in', confirmStyle: 'danger' });
                if (remove) {
                    try {
                        // The step-up at the top of this flow already
                        // satisfies the server's recent-second-factor
                        // demand, so there is no second prompt here.
                        await apiFetch('passkey_revoke', {
                            method: 'POST',
                            body: JSON.stringify({ credential_id: newId }),
                        });
                        await passkeyRemoved();
                    } catch (e) {
                        JoineryModal.alert(e.message || 'Could not remove the passkey. You can remove it from its Actions menu.');
                    }
                    // Nothing was enrolled in the end, so a guided flow
                    // that sent the user here has not been satisfied —
                    // stay put rather than returning as if it had.
                    return;
                }
                if (window.jyMaybeReturn && jyMaybeReturn()) return;
                return;
            }

            // The activation rode inside passkey_register_verify
            // (the reload above already painted the Vault active
            // badge). A refusal says why; a cancelled confirmation
            // says nothing and leaves the Activate action in the
            // passkey's menu.
            if (regResult.data && !regResult.data.vault_activated && regResult.data.vault_activation_error) {
                JoineryModal.alert('The passkey was added, but is not activated for your vault yet: '
                    + regResult.data.vault_activation_error + ' You can activate it any time from its Actions menu.');
            } else if (regResult.data && regResult.data.vault_activated && newId) {
                clearFlowHint();
                if (used) await rootLearnsPasskey(credential.rawId, used.secondOutput);
                else await rootLearnsNewPasskey(newId, credential.rawId, made.secondOutput);
                await reloadAll();
            } else if (vaultStatus && newId && newPasskey.touch_only) {
                // It can hold a vault key, and needs a PIN before it will.
                await JoineryModal.alert('"' + (newPasskey.pkc_label || label) + '" was added and signs you in. It only answered to a touch, so it cannot open your encrypted vault yet. '
                    + 'Set a PIN on it (in your browser or system settings, or the maker\'s app), then choose Activate for vault from its Actions menu.');
            } else if (useFailed) {
                JoineryModal.alert(activationFailureMessage(newPasskey, useFailed) + ' The passkey still signs you in, and you can activate it any time from its Actions menu.');
            } else if (vaultStatus && newId && !madeKey && !offered) {
                clearFlowHint();
                if (await JoineryModal.confirmAsync('"' + (newPasskey.pkc_label || label) + '" was added and signs you in. To let it open your encrypted vault too, '
                    + 'use it once more now, then confirm with a passkey, your passphrase or a recovery code you already have.',
                    { confirmLabel: 'Continue', cancelLabel: 'Not now', confirmStyle: 'primary' })) {
                    try {
                        await runVaultActivation(newId);
                    } catch (e) {
                        await reloadAll();
                        JoineryModal.alert(activationFailureMessage(newPasskey, e) + ' The passkey still signs you in, and you can activate it any time from its Actions menu.');
                    }
                }
            }
            if (window.jyMaybeReturn && jyMaybeReturn()) return;
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not add passkey.');
        } finally {
            clearFlowHint();
            addBtn.disabled = false;
        }
    }

    addBtn.addEventListener('click', function () {
        // First passkey: confirm the account password (there is no
        // existing credential to step up with). Later passkeys step up.
        if (credentialCount === 0 && pwRow.classList.contains('d-none')) {
            pwRow.classList.remove('d-none');
            pwInput.focus();
            return;
        }
        if (credentialCount > 0) addPasskey('');
    });
    document.getElementById('passkey-password-continue').addEventListener('click', function () {
        addPasskey(pwInput.value);
    });
    document.getElementById('passkey-password-cancel').addEventListener('click', function () {
        pwRow.classList.add('d-none');
        pwInput.value = '';
    });
    reloadAll();
});

// ── Private AI consent, then the vault ────────────────────────────────────
// Where private content may be read by AI: a card click saves at
// once; loosening confirms it is you (a passkey in place, or the
// confirmation page), then saves.
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('private-ai-consent-form');
    var note = document.getElementById('private-ai-consent-alert');
    if (!form || !window.joineryApi) return;
    var radios = Array.prototype.slice.call(form.querySelectorAll('[name="private_ai_consent"]'));
    var current = (form.querySelector('[name="private_ai_consent"]:checked') || {}).value || 'local';
    function say(msg, kind) { note.hidden = !msg; note.className = 'alert alert-' + (kind || 'info'); note.textContent = msg || ''; }
    function reset() { radios.forEach(function (r) { r.checked = (r.value === current); }); }
    radios.forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (!radio.checked || radio.value === current) return;
            var call = function () { return joineryApi.post('private_ai_consent', { action: 'save', consent: radio.value }); };
            var run = (window.JoineryPasskeys && JoineryPasskeys.withStepUp)
                ? JoineryPasskeys.withStepUp(call, location.pathname + '#private-ai-consent-block') : call();
            run.then(function (d) {
                current = (d && d.consent) || radio.value;
                reset();
                say('Saved. Private chats follow this from their next message.', 'success');
            }).catch(function (err) {
                reset();
                say((err && err.message) || 'The change could not be saved.', 'danger');
            });
        });
    });
});
document.addEventListener('DOMContentLoaded', function () {
    var panel = document.getElementById('vault-panel');
    if (!panel) return;
    if (!window.JoineryPasskeys || !JoineryPasskeys.isSupported()) return;
    panel.classList.remove('d-none');

    var notSetUp = document.getElementById('vault-not-set-up');
    var locked = document.getElementById('vault-locked');
    var unlocked = document.getElementById('vault-unlocked');
    var actionsDd = document.getElementById('vault-actions-dropdown');
    function setActionsVisible(visible) {
        actionsDd.classList.toggle('d-none', !visible);
        if (!visible) actionsDd.removeAttribute('open');
    }

    // Setup wraps the key under a passkey: with none enrolled, say
    // so in place of a button that could only fail.
    function applyPasskeyGate(count) {
        document.getElementById('vault-needs-passkey').classList.toggle('d-none', count > 0);
        document.getElementById('vault-setup-btn').classList.toggle('d-none', count === 0);
    }
    document.addEventListener('joinery:passkeys-loaded', function (e) { applyPasskeyGate(e.detail.count); });
    if (typeof window.joineryPasskeyCount === 'number') { applyPasskeyGate(window.joineryPasskeyCount); }

    // Every call here is an action POST: through the shared transport
    // (joineryApi.post()), back in the envelope shape the callers read (.data).
    // A refusal keeps its data (err.data), which the step-up gates answer with.
    function apiFetch(url, options) {
        options = options || {};
        return joineryApi.post(url, options.body ? JSON.parse(options.body) : {}).then(function (data) {
            var json = { data: data };
            // Shared second-factor step-up handling (§ 5.5): a 2xx render
            // carrying the flag redirects to the ceremony, then back here.
            // Never-resolving promise halts the chain during navigation.
            if (json.data && json.data.second_factor_required) {
                window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/profile/security');
                return new Promise(function () {});
            }
            return json;
        });
    }

    // The codes are shown once, in a dialog that closes only when they are
    // proven kept: a refresh of this panel, or another message, must not put
    // them away unseen. Then the panel and the passkey badges are drawn again
    // (a rotation drops other passkeys' wrappings).
    async function showCodes(recoveryCodes, answer, afterwards) {
        await VaultKeyring.showRecoveryCodes(VaultKeyring.ROOT, 'vault', recoveryCodes,
            (answer && answer.unconfirmed ? VaultKeyring.CODES_UNCONFIRMED : '')
            + 'Each code can be used once. They replace any codes you had, and this is the only time they are shown. '
            + 'Download them, or copy them somewhere safe and type the last one below.');
        if (afterwards) await JoineryModal.alertAsync(afterwards);
        if (window.jyMaybeReturn && jyMaybeReturn()) return;
        document.dispatchEvent(new CustomEvent('joinery:vault-changed'));
    }

    var unlockerNames = { passkey: 'Passkey', recovery: 'Recovery code', passphrase: 'Passphrase', app: 'Phone app' };
    var hasPassphrase = false;
    var lastStatus = null;

    function renderWrappings(status) {
        var body = document.getElementById('vault-wrappings-body');
        body.innerHTML = '';
        (status.wrappings || []).forEach(function (w) {
            var tr = document.createElement('tr');
            var nameTd = document.createElement('td');
            nameTd.textContent = (unlockerNames[w.unlocker_type] || w.unlocker_type) + (w.label ? ' (' + w.label + ')' : '');
            var addedTd = document.createElement('td');
            addedTd.textContent = w.created_time ? new Date(w.created_time + 'Z').toLocaleDateString() : '';
            var statusTd = document.createElement('td');
            statusTd.textContent = w.is_used ? 'Used' : 'Active';
            tr.appendChild(nameTd); tr.appendChild(addedTd); tr.appendChild(statusTd);
            body.appendChild(tr);
        });
        document.getElementById('vault-regen-note').classList.toggle('d-none', !status.regenerate_recommended);
    }

    // The unlocker table names each passkey, and only the table changes.
    document.addEventListener('joinery:passkey-renamed', function () {
        apiFetch('vault_status', { method: 'POST', body: '{}' }).then(function (json) {
            if (json.data && json.data.set_up) { renderWrappings(json.data); }
        }).catch(function () { /* the next load shows the name */ });
    });

    function refresh() {
        return apiFetch('vault_status', { method: 'POST', body: '{}' }).then(function (json) {
            var status = json.data;
            lastStatus = status;
            hasPassphrase = !!status.has_passphrase;
            // Presence beacon (assets/js/vault-presence.js): follow the
            // window state, so an unlock on this page starts site-wide
            // presence without a reload and a lock stops it.
            if (window.JoineryVaultPresence) {
                if (status.set_up && status.unlocked) { JoineryVaultPresence.start(); }
                else { JoineryVaultPresence.stop(); }
            }
            // A passphrase exists only where no passkey can hold the key
            // (specs/one_vault_experience.md § R8): offered only then.
            document.getElementById('vault-passphrase-enroll-btn').classList.toggle('d-none', !status.passphrase_allowed);
            document.getElementById('vault-passphrase-remove-btn').classList.toggle('d-none', !status.has_passphrase);
            // Every passkey proved unable to hold a key: show what a passphrase
            // costs and the passkeys that can, beside Set Up.
            var fallback = document.getElementById('vault-phrase-fallback');
            if (fallback) { fallback.classList.toggle('d-none', !(!status.set_up && status.passphrase_allowed)); }
            if (!status.set_up) {
                notSetUp.classList.remove('d-none');
                locked.classList.add('d-none');
                unlocked.classList.add('d-none');
                setActionsVisible(false);
            } else if (!status.unlocked) {
                notSetUp.classList.add('d-none');
                locked.classList.remove('d-none');
                unlocked.classList.add('d-none');
                // Every action here confirms with an unlocker of its
                // own, so none needs the window open first.
                setActionsVisible(true);
            } else {
                notSetUp.classList.add('d-none');
                locked.classList.add('d-none');
                unlocked.classList.remove('d-none');
                setActionsVisible(true);
                renderWrappings(status);
            }
        });
    }

    // The root vault's session, opening it (the one unlock) when shut:
    // new codes and a new phrase are made for both halves at once.
    // Always BEFORE the action's own passkey ceremony: every vault-kek
    // ceremony keeps one pending challenge per session, so an unlock
    // run between an assertion and its post would replace the
    // challenge that assertion was signed against.
    async function rootOpen() {
        if (JoinerySealed.rootSession()) return JoinerySealed.rootSession();
        return JoinerySealed.session(VaultKeyring.ROOT, { reason: 'to change what opens it' });
    }

    // Code regeneration and a passphrase change need a recent step-up
    // as well as an unlocker. Ask for it FIRST: refused at the end, the
    // person has done every other ceremony for nothing and the page
    // leaves for /profile/verify-stepup, dropping the click. A passkey here
    // confirms it in place; otherwise the authenticator app on
    // /profile/verify-stepup, which comes back to this page.
    async function stepUpFirst() {
        var st = (await apiFetch('vault_status', { method: 'POST', body: '{}' })).data;
        if (!st.step_up_outstanding) return true;
        try {
            await JoineryPasskeys.stepUp();
            return true;
        } catch (e) {
            window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/profile/security');
            return false;
        }
    }

    // The fresh unlocker an enrolment presents, and the root it is made
    // with. The unlocker FIRST: its own ceremony opens the root on the
    // way (one touch, not two), and that root comes from the server's
    // current wrapping. Only when it could not (a passkey with no root
    // wrapping) is the root opened by its own ceremony, and the unlocker
    // collected again: that ceremony replaced the one the first unlocker
    // was signed against.
    async function unlockerAndRoot(purpose) {
        var unlocker = await JoineryVaultLock.collectUnlocker(purpose);
        if (!unlocker) return null;
        var root = JoinerySealed.rootSession();
        if (!root) {
            root = await rootOpen();
            unlocker = await JoineryVaultLock.collectUnlocker(purpose);
            if (!unlocker) return null;
        }
        return { unlocker: unlocker, root: root };
    }

    // The same for a change that also owes a step-up: one touch of a passkey
    // that opens the vault is both. Otherwise the step-up, then the unlocker.
    async function confirmedUnlockerAndRoot(purpose) {
        var st = (await apiFetch('vault_status', { method: 'POST', body: '{}' })).data;
        if (st.step_up_outstanding && JoineryVaultLock.passkeyOpens(st)) {
            var unlocker;
            try {
                unlocker = await JoineryVaultLock.confirmWithPasskey();
            } catch (e) {
                window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/profile/security');
                return null;
            }
            var root = JoinerySealed.rootSession();
            if (root) return { unlocker: unlocker, root: root };
        }
        return await stepUpFirst() ? unlockerAndRoot(purpose) : null;
    }

    function secondFactorRedirect(data) {
        if (data && data.second_factor_required) {
            window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/profile/security');
            return true;
        }
        return false;
    }

    document.getElementById('vault-setup-btn').addEventListener('click', async function () {
        try {
            await apiFetch('vault_setup_options', { method: 'POST', body: '{}' });
        } catch (e) {
            if (e.data && e.data.requires_password) {
                JoineryModal.alert('Set an account password first (see the top of this page), then try again.');
            } else {
                JoineryModal.alert(e.message || 'Could not begin vault setup.');
            }
            return;
        }
        if (!await JoineryModal.confirmAsync('If you lose every unlocker (your passkey and your recovery codes), everything sealed in your vault is permanently lost - there is no support-desk recovery. Continue?', { confirmLabel: 'I understand' })) return;
        try {
            var made = await VaultKeyring.setupVault({ acknowledged: true });
            JoinerySealed.adopt(VaultKeyring.ROOT, made.rootSession);
            await showCodes(made.codes, made.result);
        } catch (e) {
            // The hardware-limit refusal reveals the compatibility
            // fallback here too — this page is the step's permanent
            // home. Eligibility stays server-decided: the action
            // refuses an account with any working passkey route.
            if (e.data && e.data.prf_unsupported) {
                // The server has recorded the failure: if no passkey on the
                // account can hold a key, the status now offers the panel.
                await refresh();
                var panel = document.getElementById('vault-phrase-fallback');
                if (panel && !panel.classList.contains('d-none')) {
                    panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                } else {
                    JoineryModal.alert('This passkey cannot hold an encryption key. Try another of your passkeys, or add one that can.');
                }
                return;
            }
            JoineryModal.alert(e.message || 'Could not set up your vault.');
        }
    });

    // Chosen only after reading #vault-phrase-fallback: the cost and the
    // passkeys that could do better are on the page above this button.
    var phraseFallbackBtn = document.getElementById('vault-phrase-fallback-btn');
    if (phraseFallbackBtn) {
        phraseFallbackBtn.addEventListener('click', async function () {
            if (!await JoineryModal.confirmAsync('If you forget your passphrase and lose your recovery codes, everything sealed in your vault is permanently lost - nobody can recover it for you. Continue?', { confirmLabel: 'I understand' })) return;
            // The second factor before the phrase is typed, so a step-up never
            // throws a typed phrase away (the setup wizard does the same).
            if (!await stepUpFirst()) return;
            var phrase = await JoineryModal.promptAsync('Set a passphrase (12+ characters):', { inputType: 'password', confirmLabel: 'Create' });
            if (!phrase) return;
            if (phrase.length < 12) { JoineryModal.alert('Use a passphrase of at least 12 characters.'); return; }
            try {
                var created = await VaultKeyring.setupVault({ acknowledged: true, passphrase: phrase });
                if (secondFactorRedirect(created.result)) return;
                JoinerySealed.adopt(VaultKeyring.ROOT, created.rootSession);
                await showCodes(created.codes, created.result);
            } catch (e) {
                JoineryModal.alert(e.message || 'Could not set up your vault.');
            }
        });
    }

    document.getElementById('vault-unlock-btn').addEventListener('click', async function () {
        if (await JoineryVaultLock.unlock()) { await refresh(); }
    });

    document.getElementById('vault-lock-btn').addEventListener('click', async function () {
        await JoineryVaultLock.lock();
        await refresh();
    });

    document.getElementById('vault-regenerate-codes-btn').addEventListener('click', async function () {
        if (!await JoineryModal.confirmAsync('This replaces all your recovery codes, for all of your vault. Continue?', { confirmLabel: 'Regenerate' })) return;
        try {
            var got = await confirmedUnlockerAndRoot('to replace your recovery codes');
            if (!got) return;
            var st = (await apiFetch('vault_status', { method: 'POST', body: '{}' })).data;
            var fresh = await VaultKeyring.replacementCodes(st.root, got.root);
            var stored = await VaultKeyring.sendCodes(fresh.code_set.id, function () {
                return apiFetch('vault_regenerate_codes', { method: 'POST', body: JSON.stringify({
                    unlocker: got.unlocker, code_set: fresh.code_set, root_wrappings: fresh.root_wrappings }) });
            });
            await showCodes(fresh.codes, stored);
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not regenerate recovery codes.');
        }
    });

    document.getElementById('vault-passphrase-enroll-btn').addEventListener('click', async function () {
        if (!await JoineryModal.confirmAsync('Your passkeys cannot hold an encryption key, so your vault opens with a passphrase. What your vault holds is then as safe from a copied database as the passphrase is hard to guess, so use something long and unique. Fortress mail, Fortress folders and the password manager stay unavailable until you add a passkey that can hold a key.', { confirmLabel: 'I understand' })) return;
        if (!await stepUpFirst()) return;
        var passphrase = await JoineryModal.promptAsync('Set a new passphrase (12+ characters):', { inputType: 'password', confirmLabel: 'Save' });
        if (!passphrase) return;
        if (passphrase.length < 12) { JoineryModal.alert('Use a passphrase of at least 12 characters.'); return; }
        try {
            var got = await unlockerAndRoot('to change your passphrase');
            if (!got) return;
            var st = (await apiFetch('vault_status', { method: 'POST', body: '{}' })).data;
            var halves = await VaultKeyring.passphraseEnrolment(st.root, got.root, passphrase);
            var changed = await apiFetch('vault_passphrase_enroll', { method: 'POST', body: JSON.stringify({
                unlocker: got.unlocker, passphrase_kek: halves.passphrase_kek, root_passphrase: halves.root_passphrase }) });
            await refresh();
            await sayPhonesRemoved(changed.data, 'Passphrase changed.');
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not change your passphrase.');
        }
    });

    document.getElementById('vault-passphrase-remove-btn').addEventListener('click', async function () {
        if (!await JoineryModal.confirmAsync('Remove your passphrase?', { confirmLabel: 'Remove' })) return;
        try {
            var removed = await apiFetch('vault_passphrase_remove', { method: 'POST', body: '{}' });
            await refresh();
            await sayPhonesRemoved(removed.data);
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not remove your passphrase.');
        }
    });

    document.getElementById('vault-rotate-btn').addEventListener('click', async function () {
        var keepPhrase = hasPassphrase && lastStatus && lastStatus.passphrase_allowed;
        if (!await JoineryModal.confirmAsync('Rotate your vault key now? Passkeys other than the one you use here' + (keepPhrase ? ', and your passphrase unless re-entered,' : '') + ' will need to be re-added afterward, and you get new recovery codes. Continue?', { confirmLabel: 'Rotate' })) return;
        var passphrase = '';
        if (keepPhrase) {
            passphrase = await JoineryModal.promptAsync('Re-enter your passphrase to carry it forward, or leave blank to drop it:', { inputType: 'password', confirmLabel: 'Continue' });
            if (passphrase === null) return;
        }
        try {
            var root = await rootOpen();
            var st = (await apiFetch('vault_status', { method: 'POST', body: '{}' })).data;
            var options = await apiFetch('vault_rotate_options', { method: 'POST', body: '{}' });
            var derived = await JoineryPasskeys.derive(options.data.options);
            var fresh = await VaultKeyring.replacementCodes(st.root, root);
            var body = { credential: derived.response, acknowledged: true, code_set: fresh.code_set,
                root_unlockers: { recovery: fresh.root_wrappings } };
            if (passphrase) {
                var halves = await VaultKeyring.passphraseEnrolment(st.root, root, passphrase);
                body.passphrase_kek = halves.passphrase_kek;
                body.root_unlockers.passphrase = [halves.root_passphrase];
            }
            var stored = await VaultKeyring.sendCodes(fresh.code_set.id, function () {
                return apiFetch('vault_rotate_verify', { method: 'POST', body: JSON.stringify(body) });
            });
            var done = stored.data || {};
            // One message after the codes: a second dialog takes the place of the first.
            var said = [];
            if (done.resealing_in_background) {
                said.push('Your stored content is being re-secured under the new key in the background; '
                    + 'with a lot of mail this takes a few minutes, and until it finishes some older items may not open.');
            }
            if (done.dropped_passkeys && done.dropped_passkeys.length) {
                said.push('These passkeys need to be re-added to your vault: ' + done.dropped_passkeys.map(function (p) { return p.label || 'Passkey'; }).join(', ') + '.');
            } else if (stored.answer_lost) {
                said.push('Passkeys other than the one you used need to be re-added to your vault.');
            }
            if (phonesRemoved(done)) {
                said.push(phonesRemoved(done));
                // A new key ends every phone. No reload here: the codes are shown next.
                document.querySelectorAll('[data-opens-private]').forEach(function (line) { line.remove(); });
            }
            if (done.completed_pending) {
                // This finished a rotation that had stopped: the codes made
                // here were not used.
                said.unshift('Your key rotation is finished. If you did not save the recovery codes it showed when you started it, '
                    + 'make a new set now: Actions → Regenerate Recovery Codes.');
                await JoineryModal.alertAsync(said.join(' '));
                document.dispatchEvent(new CustomEvent('joinery:vault-changed'));
            } else {
                await showCodes(fresh.codes, stored, said.length ? 'Your vault is on its new key. ' + said.join(' ') : null);
            }
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not rotate your vault key.');
        }
    });

    // An offline copy of the locked key: with one recovery code it
    // rebuilds the key without this server. Nothing in it is secret,
    // so it is built fresh on request and always matches the vault.
    document.getElementById('vault-download-keyfile-btn').addEventListener('click', async function () {
        actionsDd.removeAttribute('open');
        var keyFile;
        try {
            keyFile = (await apiFetch('vault_key_file', { method: 'POST', body: '{}' })).data.key_file;
        } catch (e) {
            JoineryModal.alert(e.message || 'Could not build your key file.');
            return;
        }
        var blob = new Blob([JSON.stringify(keyFile, null, 2)], { type: 'application/json' });
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = 'vault-key-file.json';
        a.click();
        URL.revokeObjectURL(url);
    });

    document.addEventListener('joinery:vault-changed', refresh);
    refresh();
});

// ── Rotating a browser-held vault's key ───────────────────────────────────
document.addEventListener('DOMContentLoaded', function () {
    // recovery-readiness.js wires the code checks from #rr-page-config itself.
    // Rotating a browser-held vault's key runs here, in the browser.
    var ROTATE_RESUME = 'joinery_vault_rotate_resume';
    document.querySelectorAll('[data-vault-rotate]').forEach(function (card) {
        var scope = card.getAttribute('data-vault-rotate');
        var btn = card.querySelector('[data-vault-rotate-btn]');
        var status = card.querySelector('[data-vault-rotate-status]');
        // Back from /profile/verify-stepup for this rotation: the confirmation is
        // given, and the rotation's own passkey prompts need a click.
        try {
            var back = JSON.parse(sessionStorage.getItem(ROTATE_RESUME) || 'null');
            if (back && back.scope === scope && Date.now() - back.t < 180000) {
                sessionStorage.removeItem(ROTATE_RESUME);
                status.textContent = 'Confirmed. Click the button again to rotate.';
                btn.focus();
            }
        } catch (x) {}
        btn.addEventListener('click', function rotate(ev, confirmed) {
            if (!window.JoinerySealed) { status.textContent = 'Rotating is unavailable on this page.'; return; }
            btn.disabled = true;
            status.textContent = '';
            JoinerySealed.resealScope(scope, { progress: function (t) { status.textContent = t; } })
                .then(function (r) {
                    var skipped = (r && r.skipped) || [];
                    status.textContent = 'Done. The vault is on its new key' + (r && r.key_generation ? ' (generation ' + r.key_generation + ')' : '') + '. Link your computers again to give them the new key.'
                        + (skipped.length ? ' ' + skipped.length + ' item' + (skipped.length === 1 ? '' : 's') + ' could not be opened with the old key either and ' + (skipped.length === 1 ? 'was' : 'were') + ' left as ' + (skipped.length === 1 ? 'it was' : 'they were') + ' (' + skipped.slice(0, 5).join(', ') + (skipped.length > 5 ? ', …' : '') + ').' : '');
                    if (!skipped.length) setTimeout(function () { window.location.reload(); }, 2500);
                })
                .catch(function (e) {
                    btn.disabled = false;
                    if (e && e.data && e.data.requires_stepup && !confirmed) {
                        // Confirm with a passkey here and carry on; without
                        // one, the trip to /profile/verify-stepup remembers the scope.
                        status.textContent = 'Confirm it is you to rotate.';
                        JoineryPasskeys.stepUp().then(function () { rotate(ev, true); }, function () {
                            try { sessionStorage.setItem(ROTATE_RESUME, JSON.stringify({ t: Date.now(), scope: scope })); } catch (x) {}
                            window.location = '/profile/verify-stepup?return=' + encodeURIComponent('/profile/security');
                        });
                        return;
                    }
                    var msg = (e && e.message) || 'The rotation stopped.';
                    status.textContent = /cancel/i.test(msg) ? '' : msg;
                });
        });
    });
});

// ── Step-up forms ─────────────────────────────────────────────────────────
// Every form here that posts a step-up-gated action is marked
// data-stepup: confirmed with a passkey before it posts, and carried
// across a trip to /profile/verify-stepup.
document.addEventListener('DOMContentLoaded', function () {
    if (window.JoineryPasskeys && JoineryPasskeys.confirmForms) {
        JoineryPasskeys.confirmForms(CFG.stepup || { needed: false, passkey: false });
    }
});
})();
