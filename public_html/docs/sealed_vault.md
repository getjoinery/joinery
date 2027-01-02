# Sealed Vault

A per-user encryption identity shared by every feature that seals content the
server should only read while the user has proven presence. One lock (a
passkey, a recovery code, or — only where no passkey can hold a key — a
passphrase), one touch that opens every vault the person holds (see
[One vault](#one-vault)), one bounded unlock window, and any number of consumers behind it — Private mail, AI chat,
[protected conversations](social_features.md#protection-levels) and
[Drive's Private files](drive_encryption.md#private-files--server-custody) seal
server-custody content; the [password manager](../plugins/vault/docs/overview.md),
[Drive's Fortress folders](drive_encryption.md) and
[Fortress mail](../plugins/mailbox/docs/overview.md) are client-custody consumers
(their keys are unwrapped only in the browser). Custody is chosen per row, so
one consumer can hold both: a Private mailbox's rows seal to `user`, a Fortress
mailbox's to `mail`. The vault owns the identity and
the lock; each consumer owns what it seals and how it presents locked state.

A plugin's hooks are entries in its `plugin.json`; core's own consumers register theirs in code.
Who consumes the vault is instance configuration, not a list in core: a plugin
declares itself under `vaultConsumer` in its `plugin.json`, and a core consumer
— Drive is one, since it has no plugin — in `vault_consumers.json` at the
`public_html/` root. See [Registering a consumer](#registering-a-consumer), and
[Building a vault consumer](plugin_developer_guide.md#building-a-vault-consumer)
for the developer-facing walkthrough.

## The shape of it

Each user gets an X-Wing keypair (the hybrid of ML-KEM-768 and X25519, so a
seal holds against a quantum computer as well as today's attacks) per **scope** (`uev_scope`). `user` is the
server-custody scope, shared by Private mail, chat and every other consumer the
server reads for while the member is present; every other scope — `mail` for
Fortress mail, `drive`, `passwords`, … — is client custody. The
**public** key is cleartext at rest — anything can seal to it, even while the
user is offline. The **secret** key never touches disk unwrapped: it exists
only as **wrappings**, one per enrolled unlocker (a passkey's WebAuthn PRF
output, a recovery code, a passphrase), and is unwrapped only transiently into
server RAM for the duration of an **unlock window**.

**A passphrase only where no passkey can hold the key.** A phrase can be
guessed and phished where a tapped passkey cannot, so an account holds one
only when `Passkey::userNeedsPassphraseFallback()` says every passkey it has is
provably unable to derive a key (see
[When a passkey cannot hold the key](#when-a-passkey-cannot-hold-the-key)).
An account with a working passkey has no passphrase: a lost device is what the
recovery codes are for. `vault_passphrase_enroll`, `vault_client_setup` and
`VaultCeremonies::setup()`/`rotate()` refuse one otherwise, and a passkey
unlock removes any phrase an account no longer qualifies for, telling the
person why.

**One unlock opens everything.** A single passkey tap puts the account
secret key in the window and, from the same touch, opens the root vault in
the browser, which opens every browser-held vault ([One vault](#one-vault)); every server-custody consumer's
`VaultUnlock::secretKey()` call sees it open at once. That is the UX win and
the accepted cost: an attacker resident during an active window reads every
consumer's in-window content, not just one — bounded by the idle timeout,
seal-after-use, and key rotation, and, where the unseal daemon holds the key
([The unseal daemon](#the-unseal-daemon)), without the key itself. A consumer that needs genuine isolation
declares a **client-custody** scope of its own and accepts that no server-side
feature can ever read it; isolation *with* server readability is the one
combination the platform does not offer.

## One vault

*(Design and decisions: specs/one_vault_experience.md.)*

Two kinds of key stay two — the **account vault** (`user`, server custody,
opened in server RAM) and the **browser-held vaults** (client custody) — but a
person has one thing to unlock, one set of recovery codes, and at most one
passphrase.

**The root vault.** `root` is a client-custody scope (`vault_scopes.json`)
that every unlocker opens: each passkey's second PRF output from the same
touch (`prf.eval.second`, context `vault-root-kek`), each recovery code's root
half, and the passphrase's root half where one exists. A **content vault**
(`mail`, `drive`, `passwords`, …; `VaultScopes::contentScopes()`) holds one
`root` wrapping: its secret under `HKDF(root secret, 'joinery-vault:scope:v1:'
+ scope)`, derived only inside the root's keyring session
(`session.scopeKek(scope)`), so each content vault has its own key and the
root's secret never leaves its closure. `VaultClientCustody::persistWrappings()`
enforces the split: the root takes only unlockers, and a content vault that
opens through the root takes only its `root` wrapping. A content vault made
before the root keeps its own unlockers (its rotation still writes them); it
opens once by its own ceremony and is then given its `root` wrapping.

**A session's key is its secret's own.** The server reports each vault's
public key and stores its wrappings, so the browser takes neither on trust
together: every path that opens a secret (`VaultKeyring.provenSession()`:
passkey, passphrase, recovery code, the root, a content vault through the
root) derives the public key from the opened secret and refuses a session
when the server named another, before a recovery code is spent.
`JoinerySealed.resealScope()` makes the same check on a pending key it did
not make itself before any row moves, and a reload reopens a key only when the
kept secret owns it. A wrapping of one key shown beside another key's public
half therefore opens nothing and moves nothing. Pinned by
`tests/vault/session_key_proof_gate.sh` and `rotation_resume_gate.sh`.

**Stored keys leave a browser-held vault only on the person's yes.**
`JoinerySealed.changeCustody()` moves row keys to a key the server names, and
the server is also what says a move is due, so it asks first, before the vault
is opened: whether the change the consumer names is theirs (`opts.changes`,
for mail the mailbox and the level it is at now: "Did you change
jo@example.com to Standard?"), how many stored items are about to be handed
over, and that the server can then read them. Anything but the explicit yes (a no, a closed dialog, a page with no
dialog) opens nothing and moves nothing; a no or a closed dialog is written to
the audit log (`vault_custody_declined`). Pinned by
`tests/vault/custody_confirm_gate.sh`.

**One touch.** `vault_unlock_options {with_root}` asks for both PRF outputs.
`JoineryPasskeys.derive()` takes the second out of the response it hands back,
so the posted credential carries the first only, exactly as the server has
always verified it; `VaultCeremonies::assertNoSecondPrfOutput()` refuses a
response that still carries the second. The browser opens the root with the
second output and every content vault through the root
(`JoinerySealed.openAllThroughRoot()`). An authenticator that returns only the
first output gets a second touch for the root alone
(`vault_client_prf_options {scope: root, credential}` — the same salt, and only
the passkey that just answered is asked). A passkey that
opens the account vault but has no root wrapping yet (it was enrolled before
the root existed, or its wrapping is bad) asks once for another way in: a
recovery code, the passphrase where one exists, or a passkey the root knows.
The root was made on one device under that device's passkey, so on any other
device the code is the way that is always there. The browser opens the root
from its keyring view alone (`VaultKeyring.openRootWith`); nothing is posted,
so the code is not used up and the recovery kill-switch does not fire. The
root then learns the passkey from the output already in hand, or from one more
touch where the authenticator returns one output at a time
(`vault_client_add_wrapping`, no step-up for a passkey the account vault
already has). A content vault set up before the root has no `root` wrapping,
so the root cannot open it: the one unlock finishes by running that vault's
own ceremony once more, with a line saying why, and `JoinerySealed.session()`
then gives it a `root` wrapping, so the next unlock is one touch.

**One set of recovery codes, never seen by the server.** The browser makes the
codes (`VaultKeyring.makeCodeSet`) and derives two halves from each, both
salted by the **root vault's salt**: the account half `HKDF-SHA256(code, salt,
'joinery-vault:recovery:account:v1')`, posted as `code_set: {id, entries:
[{index, kek}]}`, and the root half `SHA-256(salt ‖ code)`, which wraps the
root's secret in the browser. Every wrapping from a set carries its id and the
code's index (`uew_code_set`, `uew_code_index`) on both vaults.
`vault_unlock_recovery {code_kek}` finds the account wrapping the posted half
opens and, in one transaction, spends it and its root twin, returning the twin
(`root_wrapping`) for the browser to open. A use also ends every window,
stamps `uev_recovery_time` on every vault the person holds (a reload's resume
half kept before it is refused — `VaultClientResume::get()`), and clears the
vault keys of every linked device (`VaultClientCustody::forgetDevices()`).
Setup, rotation, regeneration and the code-set adoption below always change
both halves in one transaction: the root is created with the account vault
(`VaultClientCustody::createVault()` inside `VaultCeremonies::setup()`), and
its twins are replaced with the account's codes
(`VaultClientCustody::replaceRootRecovery()`). The key file names the code
salt and derivation (`code_kdf`), so a code plus the file still rebuilds the
account key offline.

**One passphrase.** One Argon2id run over the phrase with the root salt and
KDF params; HKDF splits the result into the account half
(`joinery-vault:passphrase:account:v1`, posted as `passphrase_kek`) and the
root half (`…:root:v1`, kept). What it costs, said plainly: both wrappings sit
in the database beside their salt, so a copy of the database is enough to guess
phrases offline, one Argon2id run a guess. The account vault is therefore as
strong as the phrase, and the passphrase form says so. The browser refuses
stored KDF params outside the range a vault can be made with
(`VaultCrypto.vaultKdfParams()`), so a site cannot name cheap ones and guess
the phrase from the half it is posted.

A keyboard may write an accented letter as one character or as the letter and
its accent, and the two hash differently. A phrase is set in its composed form
(Unicode NFC), so it opens the vault from another computer whichever way that
one writes it. Unlocking tries the composed form, the fully split form (NFD) and
the phrase exactly as typed (`VaultCrypto.passphraseForms()`), for vaults whose
phrase was hashed as typed. More than one Argon2id run happens only for a phrase
with accents that does not fit the first time. The browser tries its root
wrapping to learn which form fits and posts one account half.

**Nothing is kept under a root a passphrase opens.** What opens the root opens
every content vault under it, so a guessable phrase must never be a way in to
end-to-end content. Two rules in `VaultClientCustody` hold that, and neither
depends on a consumer remembering it:

- `createVault()` refuses a content vault (`mail`, `drive`, `passwords`, any
  client-custody scope but the root) while `rootOpensByPassphrase()`: the
  root's current key has a passphrase wrapping that still holds its blob. The
  message tells the person to add a passkey that can hold a key.
- `persistWrappings()` refuses a passphrase wrapping on a root whose owner
  `hasContentVaults()`, and on any content vault.

So a passphrase account has a root with nothing under it: Fortress mail,
Fortress folders and the password manager need a passkey that can hold a key.
Once such a passkey opens both the account vault and the root, the unlock
removes the phrase (`vault_unlock_passkey`) and the root takes content from
then on. While the root has not learned the passkey the phrase stays, being
what opens it.

**A removed passphrase leaves no blob.** On either vault, a passphrase wrapping
that is removed keeps its row for the record and has its
`uew_wrapped_secret_key` replaced with `scrubbed`
(`UserEncryptionWrapping::soft_delete()`, so every path that retires one does
it): a secret under a phrase can be guessed against a copy of the database for
as long as the blob exists. Passkey and recovery wrappings keep theirs; their
keys cannot be guessed, and a retired passkey wrapping still opens an old
generation. Pinned by `tests/vault/vault_ceremonies_test.php`.

**One setup.** The Security page and the setup wizard make the account vault,
the root vault and the codes in one step (`VaultKeyring.setupVault()`, over
`vault_setup_verify` / `vault_setup_passphrase` with `code_set` and `root`). A
content vault is created silently the first time a feature needs it while the
root is open (`VaultKeyring.contentSession()`): a keypair in the browser and
its `root` wrapping, nothing to set up and nothing to remember. A root vault
is never created on its own beside an account vault (a second set of codes):
`createVault()` refuses it.

**An account vault whose codes carry no set id** (codes the server made) gets
a browser-made set, and the root vault, at its next passkey unlock:
`vault_unlock_passkey {adopt_code_set, root}` opens under the tapped passkey
with the new wrappings in its wrap list and creates the root in the same
transaction (`UserEncryptionWrapping::adoptCodeSet()`); the padlock then shows
the new codes once.

**One name.** Everything a person reads says "vault". The registry labels
(`vault_scopes.json`, a plugin's `vaultScopes`) name each scope on the
Security page's detail list and in logs.

## Crypto core

`includes/SealedBox.php` — the asymmetric sibling of
[SecretBox](secret_box.md). Versioned, self-describing base64url blobs, same
philosophy as SecretBox: fail closed, never return half-verified plaintext.
It needs `ext-sodium` (the AEAD, X25519) and ML-KEM-768, which PHP reaches
through FFI to OpenSSL 3.5 (`includes/MlKem768.php`; Ubuntu 26.04 or later
with `ffi.enable = On`, or `preload` with the class bound at PHP's start, see [Installation](installation.md)). `SealedBox::pqReady()`
says whether this process can reach it, and `pqReadyReason()` why not; the
setup step, Recovery Readiness and the vault health check report the same.

```php
$box = new SealedBox();
$keypair = $box->generateKeypair();               // ['public'=>b64, 'secret'=>b64, 'version'=>2] X-Wing
$sealed  = $box->sealDek($bytes, $public_key);     // v2.seal. - anyone can seal
$bytes   = $box->openDek($sealed, $secret_key);       // the frame names the version
$blob    = $box->aeadEncrypt($plaintext, $key, $ad);   // xchacha20poly1305_ietf
$plain   = $box->aeadDecrypt($blob, $key, $ad);        // throws on tamper or AD mismatch
$wrapped = $box->wrapKey($secret_key, $kek, $ad);      // same AEAD primitive, wrapping a key
$secret  = $box->unwrapKey($wrapped, $kek, $ad);
$kek     = $box->kekFromRecoveryCode($code, $salt);    // crypto_generichash; the readiness dry run of a vault with no root vault
$salt    = $box->generateSalt();                       // a vault row's uev_salt
$code    = $box->generateRecoveryCode();               // 26 Crockford-base32 chars, >=128 bits, grouped
```

**The seal.** Every key the platform seals to a public key, in every runtime
(PHP, the browser, the relay and agent in Go, the Drive client in Rust, both
phone apps), is one format, `v2`:

```
key pair  secret: a 32-byte X-Wing seed;  public: 1216 bytes (ML-KEM-768 1184 ‖ X25519 32)
raw       ct[1120] ‖ iv[12] ‖ AES-256-GCM(plaintext) ‖ tag[16]
key       HKDF-SHA256(ikm = X-Wing shared secret, salt = '', info = 'joinery-seal:v2:' ‖ scope)
```

`scope` keeps uses apart: every key seal (a row's DEK, a wrapped secret, a
Drive grant, a device handoff, a backup recipient) is `dek`, and each approval
challenge has its own, so a box made for one never opens as another
(`SealedBox::sealV2()`/`openV2()`). A holder that decapsulates elsewhere, a
browser that keeps the seed, hands over the `dek`-scope key
(`SealedBox::v2Key()`), never the shared secret, and the receiver finishes with
`openV2WithKey()`. The framings are `v2.seal.` + base64url (a server-custody
key), `v2.edgeseal.{scope}.` + base64 (a client-custody key), and bare base64
or raw bytes where the recipient key is known from context. `tests/vault/xwing_vector_test.php`
and its fixture `tests/vault/fixtures/xwing_vector.json` are the vectors every
runtime reproduces byte for byte.

**Every key is X-Wing.** A public key that is not 1216 bytes (a 32-byte
X25519 key included) is refused as malformed by every sealer and opener, and a
frame other than `v2.seal.` or `v2.edgeseal.{scope}.` is malformed. A wrapped
vault secret is `v2.` + the base64url seed (`PoolVaultKey::wrappedForm()`);
anything else is refused.

The server derives no KEK from a code or a phrase a person holds: the browser
does, and posts only the account half (see [One vault](#one-vault)).
`includes/VaultUnlockerKdf.php` writes those derivations out in PHP for the
tests to build exactly what a browser sends; nothing in production calls it.

```php
$account = VaultUnlockerKdf::codeKekAccount($code, $root_salt_b64);  // HKDF-SHA256, info joinery-vault:recovery:account:v1
$root    = VaultUnlockerKdf::codeKekRoot($code, $root_salt_b64);     // SHA-256(salt ‖ code) = VaultCrypto.kekFromRecoveryCode
[$a, $r] = VaultUnlockerKdf::passphraseSplit($argon2id_output);     // HKDF per half
$kek     = VaultUnlockerKdf::scopeKek($root_secret, 'mail');         // a content vault's key from the root
```

`includes/VaultCrypto.php` names the per-item envelope-encryption dance every
consumer repeats, thin over `SealedBox`:

```php
$crypto = new VaultCrypto();
$key    = VaultUnlock::secretKey($user_id);              // ?VaultKey — null means locked
$dek    = $crypto->newItemDek();                        // random 32B, one per content item
$sealed = $crypto->sealItemDek($dek, $key->publicKey()); // store on the consumer's own row
$dek    = $crypto->openItemDek($sealed, $key);           // one row; memoized per key id + blob
$deks   = $crypto->openItemDeks($sealed_list, $key);     // a page of rows in ONE VaultKey::unseal()
$blob   = $crypto->sealField($plaintext, $dek, $ad);     // $ad is the CONSUMER's row-binding string
$plain  = $crypto->openField($blob, $dek, $ad);          // e.g. 'mail:{message_id}:body_plain'
$crypto->sealFieldFile($src, $dst, $dek, $ad);           // whole FILE, path-to-path, memory bounded
$crypto->openFieldFile($src, $dst, $dek, $ad);           //   by a chunk (a SealedFileContainer, $ad its content id)
```

The AD (additional data) is entirely the consumer's convention — a stable
per-item identity string. Binding it means a ciphertext can never be spliced
onto a different row and still decrypt.

The file form checks the container's content id against `$ad` before it
writes anything, and writes the plaintext to a 0600 temp that is renamed in
only on success. A container cut exactly at a chunk boundary opens as a
shorter file rather than failing (its size comes from its length); the search
index this serves then fails SQLite's own integrity check and is rebuilt.

**A vault key is used, never read.** `VaultUnlock::secretKey()` returns a
`VaultKey` (`includes/VaultKey.php`): `unseal(array $sealed)` opens
DEKs sealed to its public half, `publicKey()` is that
half, and `id()` is a stable non-secret identity the DEK memo keys on. There
is no getter for the bytes and no wrap method. `DaemonVaultKey` holds a
handle to a key in the unseal daemon (§ The unseal daemon) and
`openPrevious()` opens a retired key the same way. `PoolVaultKey` is the
implementation that holds the bytes in PHP; the `SealedBox` primitives that
take or produce a vault secret (`openDek`, `openBinary`, `unwrapKey`,
`wrapKey`, `generateKeypair`) are pinned to that one file by
`tests/vault/sealed_read_paths_test.php`, so a consumer cannot reach the raw
secret by any path the tree contains. Wrapping the secret under a new
unlocker happens only inside `VaultUnlock::open()`/`openKey()`, in the
request that presented an unlocker for it.

## Key hierarchy

- **`uev_user_encryption_vaults`** (`UserEncryptionVault`) — one row per
  (user, scope): `uev_public_key` (cleartext), `uev_salt` (the current
  generation's KDF salt for the recovery/passphrase unlockers), `uev_custody`
  (`server` for the `user` scope — Private mail, chat; `client` for the browser-only
`mail`/`drive`/`passwords` scopes),
  `uev_key_generation`.
- **`uew_user_encryption_wrappings`** (`UserEncryptionWrapping`) — one row per
  enrolled unlocker: `uew_unlocker_type` (`passkey`/`recovery`/`passphrase`, and `app` for
  [a phone that opens the vault](#a-phone-that-opens-the-vault)),
  `uew_wrapped_secret_key` (AEAD-wrapped, AD = `vault:{vault_id}:{wrapping_id}`
  via `UserEncryptionWrapping::adFor()`), `uew_salt` (the KDF salt this
  wrapping's KEK was derived under — recovery/passphrase only, null for
  passkeys — so a rotation replacing `uev_salt` never strands a live
  wrapping), `uew_key_generation` (which generation's secret it wraps),
  `uew_is_used` (recovery codes are one-time), `uew_delete_time` (soft delete
  retires a wrapping).

A wrapping is made in two phases because its AD binds the row's own id.
`UserEncryptionWrapping::reserve($vault_id, $type, $credential_id = null,
$label = null, $key_generation = null, $salt = null)` saves the row with an
empty wrapping; the row's `wrapEntry($kek)` goes into the wrap list of the
`VaultUnlock::open()`/`openKey()` call that unwraps (or mints) the secret;
`storeWrapped()` (or `storeWrappings()` for a batch) persists what that call
returned. Nothing else produces a wrapping: the secret is wrapped only in the
request that presented an unlocker for it, or that minted it. `$key_generation`
null resolves to the vault's current generation (correct for every enrollment
ceremony); rotation passes its computed `new_key_generation` explicitly.
A rotation ends every other window the member has open, since each holds the
retired key; those devices ask to unlock again. The end of the re-seal does it
once more (`VaultUnlock::lockHolding()`), for a window opened on the older key
while the re-seal ran.
Unlock paths derive each wrapping's KEK from the wrapping's own `uew_salt`
(falling back to `uev_salt` for a null) and hand `unlocker($kek)` to
`open()`, so codes and passphrases from a not-yet-drained generation keep
working in a two-generation state.

Neither table is an API resource; consumers never touch them directly.

## Every account holds one; using it is optional

Holding a vault and using a vault are separate things. A vault that seals
nothing costs its holder nothing, so the setup wizard's `encryption_key` step
is mandatory and offers no decline — an estate where every account already
holds a key needs no capability check before offering a private folder, a
sealed mailbox, or a protected conversation.

Two conditions stand between an account and a vault, and code that assumes
universal vaults must still handle them:

- **No PRF-capable passkey.** `Passkey::vault_capability()` answers
  `incapable` for an authenticator that cannot derive a secret. See the
  fallback below.
- **No account password.** `vault_setup_options` refuses with
  `requires_password`, because a vault holder keeps password sign-in as the
  second door.

The wizard routes around both with a `SetupDecision` row so the account can
still finish setup, and keeps offering the ceremony afterwards. What an account
without a vault is missing, until it has one:

- Mail is stored unsealed — readable to anyone who can reach the database or
  a backup archive.
- No private Drive folders (`logic/drive_folder_create_logic.php` refuses) and
  no saved passwords (the keyring is sealed under this key).
- No encrypted chat. A conversation cannot be raised to Private
  while any member holds no vault — `Conversation::members_without_vault()`
  names them, so one member without a key caps the whole conversation.

Creating a vault later turns all of it on; the decision row is only a
tie-breaker and real state always wins over it.

## When a passkey cannot hold the key

*(Rationale and the rejected alternatives: specs/vault_passphrase_fallback.md.)*

PRF is a narrower requirement than passkey support: iPhones before iOS 18,
Windows 10, older Firefox, older Android and most security keys enrol a passkey
happily and then cannot derive a secret from it. For those accounts a vault is
bootstrapped under a **passphrase** instead, with no `TYPE_PASSKEY`
wrapping at all; the same phrase opens the root vault
([One vault](#one-vault)).

This is a compatibility fallback, never a preference. A phrase can be guessed
and phished where a tapped passkey cannot, so an account that could use a
passkey must:

- `Passkey::userNeedsPassphraseFallback()` is the single gate: the account
  holds at least one credential **and every one of them is provably
  incapable**. The count requirement closes the owning-nothing route: an
  account with no credentials at all is not eligible, so deleting your passkeys
  is not a way to opt into weaker crypto.
- The **failure stamp** comes only from a verified ceremony.
  `PasskeyService::verifyDerivation()` stamps `pkc_prf_failed_time` after the
  assertion checks out, never before, so a forged request cannot mark someone
  else's credential incapable. A later success clears the stamp — another
  browser, a firmware or an OS update can make a credential capable — so the
  security page offers a stamped passkey **Try activating again**. The stamp is one of two evidence
  sets: registration-time signals alone can also prove a credential incapable,
  and must, since a U2F-only key cannot pass a UV-required assertion and so
  could never earn a stamp.
- **The trust boundary of that evidence is the client.** The assertion
  signature covers the authenticator data and the client data hash;
  `clientExtensionResults` — where the PRF output travels — is assembled by
  the browser and unsigned, and registration-time signals are client-reported
  too. Remote proof that a credential *cannot* derive does not exist in
  WebAuthn, so capability evidence is best-effort against accident, not
  against a client that lies about its own account. Where signed corroboration
  exists it is used: a CTAP authenticator that evaluated PRF carries the
  hmac-secret output inside the signed authenticator data, and a missing
  client result is not stamped when that shows an evaluation happened. The
  backstops for a wrong stamp are the ceremony gate, the step-up on minting,
  and the clear-on-success rule.
- `VaultCeremonies::setup()` re-asks the same question before writing a
  passkeyless vault, and requires a phrase when it does. The gate is in the
  ceremony, not in the page that hides the button, so no other caller can
  route around it.
- `logic/vault_setup_passphrase_logic.php` is the only action that reaches
  this path.
- Before the phrase is chosen, the person reads what it costs (guessable,
  no Fortress mailboxes, Fortress folders or password manager) and the passkeys
  that can hold a key, then picks the phrase with its own button: the setup
  wizard's encryption step and the security page both render
  `includes/vault_passphrase_fallback_notice.php` for this.

Accepted trade: no passkey opens such a vault — only the phrase or a recovery
code, both memorized or written-down secrets. It is the best available on
hardware that cannot do better, and it is temporary by design — `vault_add_passkey_*` wraps the same
key under a real passkey once the holder has a capable device, after which the
phrase can be removed.

## Enrollment

All in `logic/vault_*_logic.php`, gated on `passkeys_enabled` and a signed-in
session. Every enrollment ceremony (add passkey, enroll passphrase,
regenerate codes) refuses while the vault has live wrappings in more than one
generation — an unfinished rotation, whose only exit is re-running the
rotation — because a wrapping it created could not be tagged with a single
truthful generation. An enrolment and a rotation exclude each other:
`VaultCeremonies::enrol()` makes the new way in inside
`VaultUnlock::holdUnlockers()`, reading the generation there, and a rotation reads
who opens the vault under the same lock, so nobody is handed a wrapping of a key
that was just retired. Every vault endpoint declares `requires_browser_session` (see
[API § Authentication](api.md#authentication)): the unlock window is keyed to
the browser session id, so these actions are reachable only through the
browser-session credential, never an API key — the boundary is stated in the
contract rather than left to fail incidentally.

| Action pair | Purpose |
|---|---|
| `vault_setup_options` / `vault_setup_verify` | First-time setup: generate the keypair, wrap it under the enrolling passkey and the browser-made code set (`code_set`), create the root vault the browser made (`root`) in the same transaction, open the window. `with_root` on the options asks the same touch for the root's output. Requires an account password first (see *The vault-activation flip*) and an explicit permanent-loss acknowledgment. |
| `vault_add_passkey_options` / `vault_add_passkey_verify` | Wrap the secret key under another PRF-capable passkey — "activating" that passkey for the vault. The verify step takes the new passkey's derivation and a fresh `unlocker` in the same request. `passkey_register_verify` does the same activation at enrolment when the request carries an `unlocker` (and, for a new passkey that made no secret when it was created, its `derivation`), so passkeys end up vault-active by default; each passkey row carries a vault badge with activate/deactivate in its Actions menu. |
| `vault_passkey_deactivate` | Remove one passkey's wrapping from every vault it opens, the account vault, the root and any content vault (it still signs in; it can no longer unlock), and end every unlock window. Requires a recent step-up; refused if it would break the unlocker floor of any of them. |
| `vault_regenerate_codes` | Replace every recovery code with a browser-made set (`code_set`) and the root's twins of it (`root_wrappings`), in one transaction. Requires a recent step-up and a fresh `unlocker`. |
| `vault_passphrase_enroll` / `vault_passphrase_remove` | Change or remove the passphrase, only for an account whose passkeys cannot hold a key. Enroll takes the account half (`passphrase_kek`) and the root's wrapping of the same phrase (`root_passphrase`); remove takes both away. Requires a recent step-up; enroll also takes a fresh `unlocker`. |
| `vault_status` | Read-only: set-up/unlock state and the wrapping list (no secret material) for the keyring UI. |

**Every enrolment presents a fresh unlocker.** A wrapping is produced only
in the request that presented a real unlocker for the vault — a tap of an
enrolled passkey (`unlocker: {credential}`, minted by `vault_unlock_options`),
the passphrase's account half (`{passphrase_kek}`) or a recovery code's
(`{code_kek}`, consumed with its root twin) — never from an open window, and
never the phrase or the code itself (refused as an out-of-date page). `VaultCeremonies::openWithUnlocker()` resolves
the input, opens under it with the new wrappings in the wrap list, and arms
the resulting window for the session. In the browser
`JoineryVaultLock.collectUnlocker(purpose)` offers whichever of the three the
vault has, derives the KEK in the browser, opens the root on the way where it
can, and returns the shape to send. An enrolment that goes on without one
(adding a passkey) passes what happens then as a second argument: it is shown,
and the way out reads Skip.

**One touch is the step-up too.** Adding a passkey and replacing the recovery
codes owe a recent step-up as well as an unlocker. A passkey's answer sent as
the `unlocker` is both: `VaultCeremonies::confirmWithUnlocker()` checks it, the
action stamps the step-up, and `openWithUnlocker()` on the same object uses the
checked answer once. It has verified its person, as a step-up requires, and
belongs to the signed-in account. A passphrase or a recovery code sent as the
unlocker confirms nothing there, and neither does an answer whose challenge has
lapsed (five minutes): the action then answers `second_factor_required` and has
changed nothing. In the browser `JoineryVaultLock.confirmWithPasskey()` gathers
that answer, naming the passkeys first as a step-up does.

A passkey enrolment verifies two assertions in one request; `PasskeyService`
keeps one pending challenge per purpose per session, and the add-passkey
derivation carries the tag `add` so it stands beside the unlocker's own
`vault-kek` ceremony.

**Which passkeys a vault prompt offers** is one rule, shared by every ceremony
above and by unlock and rotation:
`VaultUnlock::offerableCredentialIds($user_id, $scope)` returns the credentials
holding a wrapping for that scope's vault; if none do, this is an enrollment, so
it returns everything except the credentials
[known to be incapable](passkeys.md#capability-detection) of ever deriving a
secret. The two halves answer different questions and the first is much the
stronger: which credentials hold a wrapping is a stored fact about this vault, so
unlock and rotation — the paths where a wrong answer means someone cannot reach
their own sealed content — never consult capability at all. A partially-rotated
vault holds wrappings across generations and the offer is their union. Client-
custody scopes need no special case: the server cannot read those KEKs, but it
does store each scope's wrapping rows tagged with the credential id, so it knows
*which* credentials unlock a scope without knowing *what* they unlock. An empty
result means "no opinion" and offers every live credential — never nothing, since
an empty `allowCredentials` on the unlock path is a lockout.

Adding an unlocker is the exception: `vault_add_passkey_options` takes a
`credential_id` and scopes the ceremony to that one passkey, because the browser
otherwise decides which credential answers — pick the security key's row, tap
Touch ID at the prompt, and Touch ID would get the wrapping while the row that
was clicked still read *Not activated*. `vault_add_passkey_verify` echoes the
credential id and label it actually activated, so a caller that forgets to scope
cannot activate one silently.

## The unlock window

`includes/VaultUnlock.php` — a window is a slot in the RAM store
(`includes/RamStore.php`: small JSON files on tmpfs, in a directory private to
the web user, that cannot hold an object), keyed
`vault:{session_id}:{user_id}:{scope}`, TTL = `vault_unlock_idle_minutes`
(default 30), extended by use, at most once a minute (activity extension). Window entries are
bound to the PHP-FPM master that opened them: a PHP-FPM restart or reload ends
every window, a deploy does not, and a process outside PHP-FPM (cron, a script)
never sees one. On a node with the unseal daemon (§ The unseal daemon) the
secret key lives in the daemon and the slot holds the daemon's handle for it,
not the key: a handle opens rows only through this site's socket while the
window lives, and is worthless once it ends. Without one the slot holds the
key itself. What callers
hold is a `VaultKey`, never the bytes:

```php
// $unlocker = $wrapping->unlocker($kek) — the row's wrapping, the KEK the
// credential derived, the row's AD; null mints a fresh keypair (setup, rotation).
// $wrap_under = [$row->wrapEntry($kek), ...] — the wrappings to produce.
// $reveal = chain entries whose KEKs to hand back (a rotation's re-seal only).
VaultUnlock::open($user_id, $unlocker, $wrap_under = [], $scope = 'user', $caps = null, $via)
    : array{key: VaultKey, wrappings: string[]};          // opens AND arms the session's window
VaultUnlock::openKey($user_id, $unlocker, $wrap_under = [], $scope = 'user', $reveal = [], $caps = null, $rescope_chain = true): array;  // the key, no window
VaultUnlock::openOnce($user_id, $unlocker, $wrap_under = [], $reveal = [], $scope = 'user'): array;  // openKey, released at once
VaultUnlock::release(VaultKey $key): void;                  // done with a key no window holds
VaultUnlock::arm($user_id, VaultKey $key, $scope = 'user', $caps = null, $via): void;  // make it the window
VaultUnlock::isOpen($user_id, $scope = 'user'): bool;
VaultUnlock::secretKey($user_id, $scope = 'user'): ?VaultKey;  // null = locked
VaultUnlock::close($user_id, $scope = 'user'): void;         // current session
VaultUnlock::lock($user_id, $session_id, $scope = 'user'): void;  // a specific session
VaultUnlock::lockAll($user_id, $reason, ?VaultKey ...$keep): void;  // every scope, every session; spares the keys named
VaultUnlock::hasAnyOpenWindow($user_id, $scope = 'user'): bool;  // ANY session, any SAPI
```

`openKey()` exists for the two callers that need a key without a window: the
rotation ceremony, whose old-generation key every resealer uses and which
must never become the window, and the recovery-code / passphrase probes
(and the recovery-readiness dry run), which try each wrapping until one
opens. A wrong unlocker throws and yields nothing. A key no window holds is
closed by `release()` where its caller is done with it, and otherwise when the
request ends; `openOnce()` is the shape for a key needed for one step (a
rotation revealing its chain).

Every content read calls `secretKey()` and treats `null` as **locked** — a
one-tap unlock prompt, never an error; code that only asks whether the window
is open calls `isOpen()`. `lock()`/`lockAll()` are the generic
wipe surface; *when* to call them (explicit lock, a credential event, a
heartbeat/IP-change policy, a permission cap) is entirely consumer-defined.

`hasAnyOpenWindow()` answers "does any session hold a window for this user"
for a consumer's passive-close sweep (e.g. reclaiming `/dev/shm` working
copies from cron). Its signal is a secret-free store entry,
`vaultwin:{user_id}:{scope}`, whose expiry is the window's current expiry,
extended by `open()`/`secretKey()`. It is a plain entry, not one bound to
PHP-FPM, so a cron process reads it although it can never read a window. A
single-session `lock()` leaves it (another session may still hold a window); it
expires with the idle TTL, so a sweep is at worst delayed one interval, never
wrong about an open window. `lockAll()` removes the user's entries outright.

Unlock endpoints (`logic/vault_unlock_options_logic.php` and its
`vault_unlock_passkey` / `vault_unlock_recovery` / `vault_unlock_passphrase`
siblings, plus `vault_lock`) mint the WebAuthn PRF assertion options with
`userVerification: required` (`PasskeyService::getDerivationOptions()`) —
every passkey unlock demands device user verification, not merely preferred.
The recovery code and the passphrase each open the vault on their own, from
the account half the browser derived (`code_kek`, `passphrase_kek`). The
account's sign-in second factor never takes part in opening a vault: an
authenticator code confirms sign-ins and sensitive changes, and opens nothing.
A recovery code can confirm a sensitive change as well (`stepup_recovery_code`,
[Account Security](account_security.md#confirming-with-a-recovery-code)): it is
spent, with its root twin, and no window opens. The last unused one confirms
nothing: it is kept for opening the vault.

### The unseal daemon

A member's secret key decrypts everything ever sealed to them, against any
copy of the database, forever. So it is held outside the PHP pool: in
`joinery-unseal`, a small Go process under its own system user, one per site.
A break-in to the pool during an open window can use the key while the window
lasts, by asking the daemon to open the rows it wants, but cannot carry the
key away.

**What it is.** The source is `maintenance_scripts/install_tools/joinery_unseal/`
(the README has the wire format and the error codes); `UnsealDaemonPublisher`
builds it at publish for each architecture, and a failed build refuses the
release. Per site, keyed by the basename of the site root
(`UnsealDaemon::key()`): unit `joinery-unseal-KEY`, socket
`/run/joinery-unseal/KEY/unseal.sock`, install record
`/etc/joinery-unseal/KEY/installed`, builds and launcher in
`/var/lib/joinery-unseal/KEY/`. The socket's directory is
`joinery-unseal:www-data 0750` and the daemon answers only a peer whose uid
is the site's pool user. It has no network, reads no database, opens no file
after startup, locks every page of its memory, is never dumped, and zeroes a
key when its window ends. It refuses to run as root. Under a bounded
memory-lock limit (a site container, which cannot raise its own) it serves
unlocked only while swap never reaches a disk: every active swap device is a
block device the kernel lists (`partition`) that sysfs shows, and is zram
with no backing device or dm-crypt; or there is none. A swap file, or a name
sysfs does not know, is a disk whatever it is called. It reads `/proc/swaps`
and sysfs at startup and every second after, and the moment that stops
holding it ends every window and exits with status 3; on swap that can reach a
disk it refuses to start, also with 3. `joinery-unseal swapcheck` answers the
same rule (exit 0, or 3 naming the device). What this leaves: an active zram
cannot gain a backing device without being switched off and reset, so the
only way to a disk is a new swap device added by the host's root, and pages
the kernel swaps out in the second before the guard sees it can land there
(zram's higher priority usually takes them first). The rule's cases are one
corpus, `joinery_unseal/testdata/swap_rule_cases.json`, walked by the
daemon's Go test, `VaultHealth::checkSwapSafe()`'s test and the agent's,
whose copy must stay byte-identical (the health test compares them).

**What PHP holds.** `DaemonVaultKey` (`includes/DaemonVaultKey.php`): the
daemon's handle for the window, the public key, and nothing secret, over
`UnsealClient` with one connection per request. Five operations:

| Op | Does |
|---|---|
| `open` | Unwraps a stored wrapping under the KEK the unlocker derived (or mints a fresh key, for setup and rotation) and keeps it, answering a handle. Its wrap list is the only way the secret ever leaves the daemon, wrapped, and only in the request that presented an unlocker; its reveal list is the only way a retired-key chain KEK leaves, likewise |
| `unwrap` | Opens a list of sealed DEKs under a handle, `dek` scope only. A page of rows or a fold batch of 200 is one trip |
| `open_previous` | Opens a retired-key chain entry inside the daemon as a child window of the handle (same clocks, closed with it); what comes back is a child handle and the retired key's public half, never its KEK or secret |
| `close` | Ends a window by handle, answering its unwrap count |
| `status` | Version, window count, uptime, whether it is held, whether its memory is locked (`memory_locked`) and whether it serves unlocked on swap that never reaches a disk (`swap_ram_only`); asked about one user, whether that user has a window. It never lists who is open |

**Which holder.** `openKey()` opens in the daemon when the install record
exists and the process is its pool user (`VaultUnlock::daemonRecord()`). Any
other process (a shell as root, a test user), and a site with no record,
holds the key in the pool as `PoolVaultKey`; a site with no record logs that
once per process.

**One idle clock.** The daemon ends a window itself, whether or not PHP asks
again: idle after the smaller of `vault_unlock_idle_minutes` and the hardened
idle cap, absolute at the folded cap or its own seven-day ceiling, both on
the monotonic clock. Only an `unwrap` flagged as activity that opened every
blob moves its idle clock. Each window carries a small blob sealed to its own
key at open, and `VaultUnlock::account()`, which counts a content read, opens
it as activity, so the daemon's clock moves exactly when PHP's does. PHP's
read-time checks of the same numbers stay the earlier end, with the
heartbeat, an IP change and an explicit lock.

**A window the daemon ended** (`unknown_handle`) reads as locked and is closed
in every slot this request read that still names it (a slot read later closes
on its own read), with the reason from the daemon's status: `sentinel_drop`
while held, `daemon_restart` when the daemon's uptime is shorter than the
window or its status does not answer, `idle_expired` otherwise. **A restart ends every
window**: after an upgrade that changes the binary, or a crash, every member
taps once to unlock again. The installer restarts the daemon only when
something it installs changed: the build, the launcher, the unit or the
install record.

**Closing.** `lock()` closes the daemon's window when no slot of that user
still names the handle (borrowed slots share their person's). `lockAll()`
closes, one by one, the handle each of the user's slots names and this
request's own unarmed keys; never every window of the user at once, which
would also end a rotation still draining in another request. A recovery
unlock passes the key it just opened as `$keep`.

**The retired-key chain.** Chain KEKs are sealed under their own scope,
`previous-key` (`VaultCrypto::sealChainKek()`), which `unwrap` refuses, so a
window cannot hand back a retired key. Reading content on a retired key goes
through `open_previous` (`VaultKey::openPrevious()`). An unlock that finds
entries sealed under `dek` re-seals them under `previous-key` with the
compare-and-swap store. A rotation reveals the whole chain with `openOnce()`
under the unlocker that authorized it and re-seals it to the new key.

**One trip per page.** `SystemMultiBase::load()` hands a collection of a
model with sealed fields to `prefetchSealedDeks()`, which opens the page's
DEKs in one `unwrap` per owner into `VaultCrypto`'s memo (not counted as
activity: the rows' own reads count), only for a daemon key. A batch that
does not open whole leaves each row to open on its own. Measured on localdev:
a 50-row thread list's DEKs take 14.3 ms prefetched (17.1 ms with the key in
the pool); a 200-row fold batch takes 56.5 ms in one trip (66.6 ms in the
pool). A round trip is under 0.05 ms.

**When it does not answer: the ladder.** Nobody is ever asked to open a
shell, and an unlock never reads as a wrong passkey.

1. **Held** (the hold file, or the daemon's own `held`): the open refuses with
   `VaultHeldException`, worded as a security hold.
2. **Silent:** the request asks again after three seconds (it holds a spent
   passkey assertion, so the retry is the server's, not the page's), then
   refuses with `VaultServiceUnavailableException`, "restarting, try again
   shortly". Both exceptions extend `VaultStoreUnavailableException`, so
   every unlock endpoint words them, and a recovery-code or phrase probe
   stops instead of calling the code wrong. `assertStoreUsable()` asks the
   daemon too, so a ceremony refuses before it spends a code. Meanwhile the
   supervisor restarts the daemon within seconds (systemd: restart in 5 s, a
   30 s watchdog; in a container, a cron keepalive that pings every minute).
   A build that does not stay up hands over to the previous build: the
   fourth start with no run since that lasted five minutes starts
   `joinery-unseal.previous`, and the site stays on it until a changed build
   installs.
3. **Five silent minutes:** counted from when this site first found the
   daemon silent (a RAM-store entry the next answer clears), new windows
   open in the pool, logged every time, and the health row says so. Never
   while held. A window opened in the pool ends on its own terms; the next
   unlock after the daemon answers uses it.

**The hold.** When the agent's sentinel has an open infiltration case, its
`unseal_hold` word (`launch hold --all`) writes `/run/joinery-unseal/KEY.hold`
(a root-owned directory neither the pool nor the daemon can write) and sends
the daemon `SIGUSR1`, which zeroes every key it holds and refuses every
`open`. Every member reads as locked on their next request, audited as
`sentinel_drop`. The daemon reads the hold file at startup, so a crash
restarts it held, and PHP reads it before the pool rung, so a held site never
falls back. Only root lifts it: `sudo /var/lib/joinery-unseal/KEY/launch lift --all`
removes the file and sends `SIGUSR2`. There is no lift word, so a compromised
management node cannot undo a hold.

**Installing.** `install_unseal_daemon.sh` is a core host installer
(`CORE_INSTALLERS`, after the parser jail's), run at every root moment and by
hand with
`sudo bash /var/www/html/SITE/maintenance_scripts/install_tools/install_unseal_daemon.sh`.
It installs the prebuilt for `uname -m` only when its bytes changed and its
`--selftest` passes as the daemon's user, keeps the build it replaced, writes
the unit (or the keepalive), the install record, and ends by asking the
daemon for its status as the pool user. Where it cannot apply (not root, no
prebuilt for the machine, a container whose memory-lock limit cannot be
raised on a server whose swap can reach a disk, by the shipped build's
`swapcheck`) it installs nothing and the site keeps its keys in the pool;
that refusal leaves `/etc/joinery-unseal/KEY/refused` for the health row:
`reason=disk_swap` with the device in `detail=`, or `reason=check_failed`
with the error when the check could not answer. A container that cannot
raise the limit on RAM-only swap installs, and the launcher starts the daemon
without raising it. Before each start the container's keepalive asks the
current build's `swapcheck`; on a disk swap it starts nothing, writes
`/var/lib/joinery-unseal/KEY/swap_refused` naming the device, and records one
`swap_refused` event, never a crash or a counted start, so a swap refusal
never moves the site to its previous build. When swap is RAM-only again it
removes the file, records `swap_cleared` and starts the daemon; a daemon its
guard ended is recorded as `swap_exit`, and the starts are cleared with it. The
keepalive, the hold and the lift find the running daemon by its executable, or,
where root cannot read that link (a site container holds no `CAP_SYS_PTRACE`),
by its command line among the daemon user's processes. Where the limit can be raised (a
container rebuilt with a memory budget) the daemon locks, and the keepalive
clears an old `swap_refused` the same way. The agent reports `swap_refused` as
its own word, an incident on the fleet dashboard. A site container with a memory budget runs with
`--ulimit memlock=-1:-1` (`_site_run_spec.sh`), so its daemon locks: Go's
locked arena reservation fits no finite limit, and locked pages count
against the container's own budget. The launcher's event log
(`/var/lib/joinery-unseal/KEY/events`, one JSON object per line, the newest
200: every start, stop, fallback, hold and lift) is what the agent reads into
`check_status` and its poll's `unseal_daemon` field, so the fleet dashboard
shows a degraded node, and what `UnsealDaemon::facts()` reads for the health
row. The daemon's own output is in the journal, or under the cron keepalive
in `/var/log/joinery-unseal-KEY.log`. The agent
reads files and the process table; only the pool user can ask the daemon.

**`hasAnyOpenWindow()` stays on its marker** (above): the daemon answers only
the pool user, and the sweep that asks may run as another user under cron.

Tests: `tests/vault/unseal_daemon_test.php` (the protocol, on the shipped
binary), `tests/vault/daemon_vault_key_test.php` (`VaultUnlock` pointed at the
shipped binary: setup, unlock, reads, rotation, lock and the ladder),
`tests/vault/unseal_install_test.php`, the Go suite through
`tests/vault/unseal_daemon_go_gate.sh`, and the installed daemon's gate
`tests/security/unseal_daemon_gate.sh` (needs `unseal-daemon`: the socket
directory's owner and mode, another uid refused, memory locked and undumpable, no
network, `ptrace_scope` at 1 or above, the hold directory out of the pool's
reach).

### Borrowed windows

A program signed in with an **app credential** (`docs/api.md` § App credentials — a mail app's app password) has no browser session and never unlocks anything. When its purpose declares `borrowsUnlock`, it **borrows** the person's website unlock instead:

- **Arming.** `arm()` from a browser session, scope `user`, also arms the same key into one slot per live app credential of that person whose purpose borrows: `vault:~apk{key_id}:{user_id}:user`, with the same caps, measured from that moment. Unlocking again re-arms them and restarts their caps. The audit row says `via=app_borrow` and names the credential (`session=apk{key_id}`). `~` cannot appear in a PHP session id, so no browser session can name a credential's slot.
- **Reading.** `ApiAuth` calls `VaultUnlock::useCredentialWindow($key_id, $user_id)` once such a credential has authenticated. For the rest of the request every `VaultUnlock` read is that slot's: `secretKey()`, `isOpen()`, `endedByPolicy()`, the egress guard and the audit run unchanged.
- **Staying open.** A content read refreshes the slot as it does a browser's. A check that reads nothing (a mail program asking "anything new?") calls `VaultUnlock::touchActivity()`, which refreshes the idle time and content stamp the same way and refuses outside a borrowing credential's request. This is the one place presence keeps a key in memory. The absolute cap (§ How long a window lasts) still bounds it, and the person is told before making the credential. No heartbeat applies to a borrowed slot, and neither does the IP-change rule.
- **Ending.** The caps end it at read time. **Lock** on the website ends every borrowed slot with the browser's window (`vault_lock` calls `lockBorrowed()`). A credential event ends it (`lockAll()` matches the slots). Revoking the credential ends its slot (`ApiKey::soft_delete()` → `lockCredentialWindow()`). Signing out of one browser session does not: signing out is about that browser.
- **Visible.** `VaultUnlock::borrowedWindows($user_id)` lists the open slots — device name, purpose label, and when the absolute cap ends them. `vault_status` returns them as `borrowed`, and the lock chip's popover names them ("Also unlocked for: Laptop (Mail apps), until Oct 18").

An expiry nobody saw happen is still written down: arming leaves a marker (`vaultbrw:`) the credential's next request finds, the way a browser session's `$_SESSION` record serves its own window.

### A phone that opens the vault

The Joinery app on a phone can hold a key of its own behind Face ID or a fingerprint, and open the account vault with it, without a browser and without a passkey each time. `AppUnlock` (`includes/AppUnlock.php`) is the whole of it; the seven `app_unlock_*` actions are in [API § A phone that opens Private content](api.md#a-phone-that-opens-private-content).

**What is stored.** One `uew` row per signed-in app, type `app`, in the account vault only. `uew_apk_api_key_id` names the app's session key, `uew_approved_by_wrapping_id` the passkey or passphrase row that let the phone in, and `uew_app_unlock` keeps the phone's two public keys, the site address it signed in to, and the bytes sealed to it. The row is written over in place at every unlock, never added to.

**The two keys.** The phone makes an X-Wing pair (X25519 and ML-KEM-768), which the app keeps, and a P-256 pair in its security chip, where it has one. The site draws 32 random bytes, seals them to the X-Wing key (`SealedBox::sealV2()`, scope `appunlock`), and agrees a second secret with the chip's key from a pair used once. The KEK that wraps the vault's secret is made from both:

```
KEK = HKDF-SHA256(key  = opened bytes || agreed secret,
                  salt = SHA-256(sealed bytes || one-time public point),
                  info = 'joinery-app-unlock-v1:' + site address + ':' + session key id)
```

A phone with no chip sends no chip key, and the second half is empty. `tests/vault/fixtures/app_unlock_vectors.json` holds the site and both apps to this rule.

**Setting a phone up** takes a passkey or the passphrase, once, on a page the app opens in the phone's own browser sheet:

1. `app_unlock_start`: the app sends its public keys and gets a page address, `/unlock_app#REQUEST`. The request is in the fragment, so no log or `Referer` has it, and lasts five minutes. It is a RAM store entry; nothing is in the database yet.
2. `app_unlock_options` and `app_unlock_confirm`: the page asks for a passkey that opens the vault. An account whose passkeys cannot hold the key uses its passphrase, and its authenticator code where it has a second factor; one whose only second factor is a passkey that opens no vault turns on an authenticator app first. Nobody is signed in on that page, and whoever is signed in in that browser plays no part: the request names the person, and its passkey challenge is kept under the request, not the session.
3. The page goes back to the app with a code: to the app's own scheme on an iPhone, to its package on Android. The site returns only to a scheme named in `app_return_schemes`. What the page proved waits one minute, sealed under the code.
4. `app_unlock_finish`: the app, with its own sign-in, brings the code. The row is made, the window opens, and the person gets an email.

**Opening.** `app_unlock_status` gives the phone the sealed bytes, the phone works out the KEK behind Face ID, and `app_unlock_open` unwraps the vault's secret with it, wraps it again under a fresh KEK, and arms the window. An answer therefore works once: the same one again is refused, as is one for bytes that are no longer the row's (`ask_again`: ask for the new ones and try once more). Ten wrong answers from one phone in 15 minutes stop it for the rest of them.

**The window** is the app's own slot, `vault:~apk{key_id}:{user_id}:user`, as a borrowed one is, and no other program reads through it. It was armed for a secret the app made and kept in memory: the app sends it as `X-Joinery-Unlock`, the slot keeps only its SHA-256, and a request of the same sign-in without it reads as locked (`VaultUnlock::useAppWindow()`). A copied session key therefore opens nothing. The window lasts as the person's other windows do, and never more than 24 hours or past the app's own sign-in (`VaultUnlock::capsForApp()`).

**An app that reads lowers nothing.** Changing a protection level is for the website alone: the five level actions require a browser session, and `drive_move` does not open a Private file for good for an app. In `vault_deferred_work` an app may ask for foreground work only.

**What removes a phone.** Its row goes, its window ends, and a set-up under way is dropped:

| What happens | Which phones |
|---|---|
| Its app signs out, or the sign-in is revoked, ends or belongs to an account that is closed | that one |
| The passkey or passphrase that let it in is removed or changed | the ones it let in |
| The vault's key is rotated | all |
| A recovery code is used | all |

The five actions that remove a passkey or passphrase, or rotate the key, answer `phones_removed`, the names of the phones that stopped, and the Security page says them. A row is also refused at use when its approver or its key generation is no longer the vault's.

**Never a way back in.** A phone does not count toward [the unlocker floor](#the-unlocker-floor--revocation-veto), confirms nothing and is not in the key file.

**Opening and removing at once.** A phone's row is opened and rewritten inside `VaultUnlock::holdUnlockersToOpen()`, and the window is armed in a second hold that asks for the row again. A removal writes first and ends the window last. Whichever comes first, a removed phone has no window.

### Host hardening

`includes/VaultHealth.php` checks the facts that keep key material in the
PHP workers off disk during a live window: the per-item keys every read
opens, and the secret key itself wherever the pool holds it (a site with no
daemon, a process that is not the pool user, the five-minute fallback):

- The unseal daemon (`unseal_daemon`): installed, answering, on the current
  build, not held, its memory locked or serving unlocked on swap that never
  reaches a disk (the verified row says which). Unmet names what is wrong and the fix:
  the installer's command, a container refused for disk swap (with the
  device) or a swap check that did not answer, the launcher not starting it
  while swap can reach a disk, the
  daemon's log, the open security case, or new windows held in the pool
  after five silent minutes. A shell cannot ask the daemon (only the pool
  user can), so the row run from `check_vault_health.php` reads `unknown`
  while the process runs. `UnsealDaemonNotice` carries an unmet row to
  superadmins on every admin page.
- The RAM store's directory is on tmpfs, a real directory owned by the web
  user, and mode 0700 (otherwise the store refuses and no window opens), and
  the web server is PHP-FPM with OPcache readable, which is what ties a window
  to the master's lifetime.
- APCu, which holds only the class autoloader's two entries (the class map and
  the names of the core classes a theme or plugin overrides), backed by anonymous shared memory
  (`apc.mmap_file_mask` unset).
- The PHP worker's core dumps disabled. `rlimit_core = 0` in the pool is the
  whole answer only when `kernel.core_pattern` names a file. When it pipes to
  a handler the kernel ignores the rlimit: Ubuntu's apport reads the entire
  core into its `/var/crash` report, so the check is `unmet` while apport is
  enabled (`sudo systemctl disable --now apport`, and `enabled=0` in
  `/etc/default/apport` — on the host, since `core_pattern` is not
  namespaced and a container reads the host's). `systemd-coredump` honours
  the rlimit; any other handler reports `unknown`, naming it.
- Exception traces omit their arguments (`zend.exception_ignore_args = On`).
  A KEK or a pool-held secret key is a string argument on the unlock and
  `SealedBox` paths, and with it off a logged uncaught exception carries its
  leading bytes.
- Swap off, or every active swap device encrypted. The device-mapper type is
  read from `/sys/block/dm-N/dm/uuid`: `CRYPT-` is dm-crypt and verified,
  `LVM-` is a plain volume and unmet. A swap file is unmet. zram is accepted
  when sysfs shows the device and `/sys/block/zramN/backing_dev` reads `none`
  (or is absent): compressed RAM, and its writeback feature is what would
  write idle pages to that device. A container sees the host's devices in
  `/proc/swaps` but not in its `/dev`, so a device is found in sysfs by name,
  a device-mapper one by `dm/name`. A device in this `/dev` that is not a
  whole device in sysfs (a partition, which sysfs lists under its disk) is a
  plain device and unmet; one neither `/dev` nor sysfs shows is `unknown`.
  This is the daemon's rule, on the same corpus.
  The installer's `host_swap.sh` sets up zram (the size of memory, up to
  4 GiB) with no backing device, and switches off plain swap (a swap file, or
  a block device neither zram nor device-mapper, such as Linode's swap disk)
  once memory can take back what it holds: zeroed, made swap again under its
  own UUID, its fstab line commented behind `#joinery-host-swap`, its swap
  unit masked. Zeroed means read back as zero (`cmp`); a swap that could not
  be zeroed is said so and tried again each run, and every plain swap that is off
  (retired, or a disk with a swap signature and no fstab line) and has no
  record of it (`/var/lib/joinery/host_swap_zeroed`) is zeroed. A machine that wants disk swap encrypts it; device-mapper swap
  is never touched. New Linodes are created with no swap disk
  (`LinodeComputeDriver`, `swap_size` 0 unless a caller names one).

Best-effort and advisory (a check that can't be verified reports `unknown`,
never a false pass), and never a gate. Where they show:

- **The admin notice** (`VaultHostNotice`): an unmet one of these five
  (APCu, the RAM store, core dumps, exception arguments, swap) is named to the
  superadmin, with the check's own reason. The rows that have their own notice
  (parser jail, unseal daemon, host converger, certificates) are not repeated.
  `VaultHostHealth` runs the five from the web process, the one that holds
  windows, and caches its answer for an hour.
- **The management node:** the node's stats carry `vault_host`, counts and
  check names only, never a reason (which can name a path or device). Unlocking
  a vault on the website records the answer in the `vault_host_report` setting
  (`VaultHostHealth::record()`, at most hourly unless it changed), which the
  agent's `check_status` carries; a node where no vault has been unlocked sends
  none. An unmet
  check ambers the node's badge and shows in its Overview as *Vault key safety*;
  it is posture, not an incident.
- **The shell:** `php maintenance_scripts/dev_tools/check_vault_health.php`
  prints every row (exits non-zero on any `unmet` check, mirroring
  `check_provisioning.php`'s convention).

Two facts about the window store these checks guard:

- The store overwrites every entry with zeros before its file is freed, on a
  lock, an expiry, a replacement or the sweep, so a freed tmpfs page holds no
  key or handle. A window a PHP-FPM restart ended stays a 0600 file in tmpfs
  until the next sweep removes its generation. A read in progress holds the
  row's per-item key, and a pool-held window its secret key, in the worker's
  memory, which is what the no-core and encrypted-swap checks cover. The
  unlocker's KEK passes through the worker serving the unlock; the unseal
  client zeroes its request frame once it is sent.
- Each site has its own store directory, named for its root and database, and
  only its pool user can open it. Two sites served by one php-fpm as the same
  user can still read each other's slots, as code running as the web user
  reads every file that user owns. With the daemon a slot holds a handle, so
  the other site can open that window's rows while it lasts, through this
  site's socket, and cannot take the key; a pool-held window gives it the
  key.

The mailbox search index's working copy lies in a folder of the site's own
`RamStore` directory (`RamStore::folder()`: 0700, one per site and process
user), so two sites of one machine never open each other's. It is created
0600 before its first write, at both of its creation points, and `VaultCrypto::openFieldFile()` makes its plaintext
temp file private before the first decrypted byte lands.

## The lock chip

The platform-wide "what is unlocked" idiom: one padlock in a fixed place on
every signed-in page for a user with any vault. It reads **open**
(success-colored) only while everything is: the server unlock window (when the
person has an account vault), the root vault (`data-root-vault="1"`) and every
browser-held vault the page reads (`JoinerySealed.want`); anything less reads
partly locked. Clicking the closed padlock runs the one unlock in place
([One vault](#one-vault)), offering what the vault has — a passkey, the
passphrase or a recovery code. Clicking the open padlock opens a popover with
one line, "Vault", and one action: **Lock now** locks everything (the server
window, every window a program borrowed from it, and every browser-held vault),
**Unlock** runs the one unlock. While programs read through a borrowed window,
or a phone through its own, the popover adds one line naming them ("Also
unlocked for: Laptop (Mail apps), until Oct 18"). In a browser that is locked
itself (`data-borrowed="1"`) the padlock opens the popover too, and that line
has its own **Lock now**: a person who lost a phone ends its window without
unlocking anything first. The
server window ending anywhere locks the browser-held vaults too. A user with no
account vault sees the chip only while a browser-held vault is open. Users with no vault at all, on pages that open none, never load
any of it.

`PublicPageBase` drives it: for a signed-in user with any vault row, or on a
page that declared `needs_vault_client()`, it emits
`<meta name="joinery-vault" content="locked|open" data-idle-minutes="N"
data-client-idle-minutes="M" data-server-vault="0|1" data-root-vault="0|1" data-borrowed="0|1" data-server-label="…">`
(`content` and `data-idle-minutes` are the server window's; the client idle time
is `vault_client_autolock_minutes`) and includes `assets/js/vault-lock.js` +
`assets/css/vault-lock.css`, plus `passkeys.js` and the client modules
(`vault-crypto.js`, `vault-keyring.js`, `joinery-sealed.js`) the one unlock
needs, so a reload reopens what was open on every page. The chip
mounts into the page's `[data-vault-lock-slot]` element — the core page classes
emit one from their header icon cluster via
`PublicPageBase::render_vault_lock_slot()` (which emits nothing for chip-less
users, so headers never carry an empty gap) — and falls back to a fixed
bottom-right chip on any theme without a slot, so the idiom holds everywhere
with zero theme work.

**One clock.** For someone with an account vault, the vaults the browser holds
(the root, the password vault, Fortress folders and mail) live and lock with
the account vault's server window. They keep no idle clock of their own
(`JoinerySealed.followsServerWindow()`): when the window ends, the beacon's
`joinery:vault-locked` locks them on the open page, and the server answers no
resume half while the window is shut (`VaultClientResume::get`), so no tab
reopens one on its own and a page loaded after the window ended drops its
halves. The chip therefore never reads partly locked because a tab sat still.
A new tab is the one honest exception: the root's key never reaches the
server, so a tab that has not held it asks for the unlock once.

Content the browser opens never passes through `secretKey()`, so the actions
that serve it count it themselves with `VaultUnlock::noteClientContentRead()`:
the password vault's entry list, a mail thread or thread list holding Fortress
mail, and a Drive listing of a Fortress folder. It does the same accounting a
content decrypt does, after the same policy checks, for a browser session
only and never under background work. Reading what a page already fetched
sends no request, so a person who only does that locks after
`vault_unlock_idle_minutes`, the same rule as for content the server rendered.
A scope held while the window is shut (the root a rotation-owed unlock opens,
a content vault opened by its own ceremony) has no window to lock it, so it
keeps the browser's idle clock (`vault_client_autolock_minutes`). A page the
back/forward cache restores ignores its own meta, which predates any unlock it
saw, and asks the server for its resume halves.

**The ceremony surface.** `window.JoineryVaultLock` is the one client-side
unlock/lock ceremony: `unlock()` (resolves `true` on success), `lock()`, and
`state()`. Consumer surfaces (the mail reader's unlock banners, a
sending-lock compose) delegate to it when present rather than calling the vault actions
directly, so every ceremony updates the chip and announces itself.

**An action behind an unlock (`VaultGate`).** A server-rendered button that only
an open vault can carry out renders behind `VaultGate` while the vault is locked:
`VaultGate::behind($html, $locked)` puts it on the page hidden
(`data-vault-open`), `VaultGate::unlockButton($label, $reason)` shows an Unlock in
its place (`data-vault-locked`), and `VaultGate::whileLocked($html, $locked)`
shows anything else only while locked, such as a warning. `assets/js/vault-gate.js`
runs `JoineryVaultLock.unlock()` from the Unlock button and swaps the two on the
lock-chip events, so the button appears the moment the vault opens and goes again
if it locks. With no `JoineryVaultLock` on the page (the person has no vault), the
Unlock goes to `/profile/security`. The gate decides nothing: the handler checks
the vault again when the action arrives.

**The event contract.** Two document-level events keep every surface on the
page — chip, presence beacon, consumer UIs — in one state:

- `joinery:vault-unlocked` — dispatched after any successful unlock. The chip
  flips open, `vault-presence.js` starts beating, and consumer surfaces may
  refresh sealed placeholders in place.
- `joinery:vault-locked` — dispatched after any explicit lock, by
  `vault-presence.js` when a heartbeat answers `alive:false` (the window
  ended elsewhere — another session's lock, a credential event, a cap), and
  by `joinery-api.js` when an answer carries `X-Joinery-Vault: locked`, which
  `VaultUnlock::lock()` sends on any request that ends its own session's
  window (a read that found the daemon's window gone after a restart, a cap
  noticed at read time). The chip flips closed, the beacon stops, the
  browser-held vaults lock with it, and consumer surfaces re-seal their
  content to placeholders.
- `joinery:vault-scope-unlocked` / `joinery:vault-scope-locked` (`detail.scope`)
  — the same for a vault this browser holds; the chip follows them.

## The unlocker floor + revocation veto

A wrapping delete is refused when it would leave fewer than 1 **live** passkey
wrapping **and** fewer than 3 unused recovery codes — the refusal names what
to enroll first. `VaultUnlock::assertWrappingDeleteSafe($vault_id,
$exclude_credential_id = null)` is the shared counting logic behind every such
refusal: passkey revocation (excluding the credential being revoked from the
count) and passphrase removal (nothing to exclude — a passphrase never
counts toward the floor itself, so removing one only matters when the
passkey/recovery counts are already at the floor). Only a wrapping of the key in
use counts (`VaultUnlock::unlockersOf()`): after an unfinished rotation one of the
older key opens nothing that is sealed from then on. A passkey wrapping counts only if its
credential row is still live (`pkc_delete_time IS NULL`) — belt-and-suspenders
against old data predating the cleanup below — and was made for the site's
current domain: a passkey left behind by a domain move cannot unlock anything
here ([Passkeys](passkeys.md)), so it never counts, and revoking one is never
vetoed (`assertRevocationSafe()` returns at once for it). One whose domain is not
recorded (`Passkey::address_known()`) does not count until it has answered here
once, and the refusal says to check it. A credential the platform knows to
be [PRF-incapable](passkeys.md#capability-detection) can never count toward the
floor, and needs no special case to be excluded: it cannot have completed a
derivation, so it holds no wrapping to count.

A content vault that opens through the root (a live `root` wrapping for its key
in use) has no unlocker of its own, so the floor counts the root's: whatever
opens the root opens it. It is refused only when the root itself would fall
below the floor, or when the `root` wrapping is the row being removed.
Removing a passkey that holds no wrapping in a vault takes nothing from it, so
it is allowed however few unlockers that vault has left.

A passkey can open the account vault while the root does not know it: one
added while the root was shut, until its first unlock. The security page shows
it as *Opens part of your vault*, with **Finish activating**. The refusal
(`VaultUnlock::passkeyFloorRefusal()`) checks every vault and, when only the
content behind the root would be lost, says to unlock once with the other
passkey, not to add one.

`VaultUnlock::passkeysToKeep()` answers for all of a user's passkeys at once:
the ids of every one that opens a vault with fewer than 3 unused codes. The
[server's reset](account_security.md#reset-from-the-server) keeps those and
removes the rest. Removing one by one until the floor refuses would keep
whichever came last.

`VaultUnlock::registerRevocationHooks()` (called once, from
`logic/passkey_revoke_logic.php`) subscribes to both of
`PasskeyService`'s revocation registries:

- **`onPreRevoke`** → `VaultUnlock::assertRevocationSafe()` calls the shared
  floor and throws `PasskeyRevocationVetoException` when it would strand the
  vault; `PasskeyService::revoke()` propagates it without deleting the
  credential.
- **`onPostRevoke`** → `VaultUnlock::cleanupRevokedCredential()` soft-deletes
  every `uew` wrapping tied to the now-revoked credential — a wrapping for a
  dead credential can never be re-derived (its PRF output is gone with it),
  and left alive it would otherwise miscount as a usable passkey in the floor.

A count and the removal it allows are one step: every removal of a passkey, a
vault unlocker or the authenticator app runs inside
`VaultUnlock::holdUnlockers()`, one at a time per account, so two at once cannot
each count what the other takes.

Unlocking with a recovery code is exempt from the floor, and may spend the last
one; confirming with one never does. An open window adds no unlocker (each
enrolment takes an unlocker of its own), so the unlock dialog says before the
last code is spent that somebody who has lost their passkey should use it on the
security page instead, for new codes or a new passkey. Either drops the vault into
`regenerate_recommended` (surfaced by `vault_status` and the unlock response)
once fewer than 3 remain unused.

## The generic consumer hooks

A server-custody consumer never builds its own decrypt plumbing — it declares
into one of the generic hooks and the vault (or the reader that already
exists) does the rest.

**Sealed-`File` decrypt hook** — a plugin with sealed attachments lists a
decryptor for a `fil_source` tag of its own in `plugin.json`:

```json
"contracts": {
  "file_decrypt": [
    { "source": "email_attachment", "class": "MailboxVaultHooks", "method": "openAttachment" }
  ]
}
```

```php
public static function openAttachment(string $ciphertext, File $file): string {
    $key = VaultUnlock::secretKey($file->get('fil_usr_user_id'));
    if ($key === null) throw new VaultLockedException();
    // ... $crypto->openItemDek($sealed_key, $key), then the AEAD blob, return plaintext bytes
}
```

The `source` must be a tag the plugin lists under its own `contracts.file_source`. Core's
own consumers register in code (`File::registerDecryptHook()`).

`File::serve_from_path()` calls the decryptor between reading the
stored bytes and writing the response; a `VaultLockedException` becomes a
generic `423 Locked` response, never a raw error or ciphertext.

**Streaming `File` decrypt hook** — the shape for sealed content too large to
hold in memory, and the one that can answer a Range request honestly. A plugin
lists an opener under `contracts.file_decrypt_stream` (same three fields); it
returns a `FileStreamingDecryptor`. Core's Drive registers its own in code:

```php
File::registerStreamingDecryptHook('drive', function (File $file, $size_key = null) {
    return $file->is_sealed() ? new DriveSealedStream($file, $size_key) : null;  // null = stream unchanged
});
```

A file is never sent as its stored bytes while who opens its tag is unknown:
when the declared hooks cannot be read, or the plugin that owns the tag lists a
hook that was not read or cannot be called, the answer is a `503`, and a listing
treats the tag as one a hook opens (`File::source_opens_through_hook()`).

The opener is handed the size key being served — `'original'` or an image
variant — because a consumer's integrity checks differ between the two: a file's
row records the plaintext size of its original and knows nothing about a
variant's. A caller that cannot say passes `null`, which means *unknown*, never
*original*.

The decryptor answers three questions: `prepare($path)` acquires the in-window
key (and throws `VaultLockedException` if there is none), `plainSize($path)`
reports the plaintext length, and `stream($path, $sink, $offset, $length)`
decrypts a span. `serve_from_path()` resolves the key **before** writing any
header — so a locked vault is a clean 423 — then advertises `Accept-Ranges:
bytes` and serves 206 against plaintext offsets. Whole-file content should use
this shape; the whole-bytes hook above suits small sealed attachments.

**Blob-only sealing** — a consumer whose ciphertext lives entirely outside the
database declares no `$sealed_fields` at all. It still needs the four sealing
columns, and records its key with `SystemBase::recordSealedKey($row_id, $vault,
$dek)`, which wraps a key the consumer already minted (a file's bytes have to be
sealed before the row that will point at them exists) rather than minting its
own the way `sealColumns()` must. Such a row is still sealed: `save()` protects
its key wrapping exactly as it does for a column-sealing model.

**Sealed-field model hook** — a model declares which columns hold protected
content and adds four columns. That is the whole integration: no crypto code,
no key handling, no AD string of its own.

```php
class MailboxContact extends SystemBase {
    public static $sealed_fields = ['imc_address', 'imc_display_name'];

    public static $field_specifications = [
        // ... the content columns above, declared 'text' (base64 + AEAD
        // overhead outgrows any varchar cap), plus:
        'imc_content_sealed'       => ['type'=>'bool', 'is_nullable'=>false, 'default'=>false],
        'imc_sealed_key'           => ['type'=>'text', 'is_nullable'=>true],
        'imc_sealed_owner_user_id' => ['type'=>'int8', 'is_nullable'=>true],
        'imc_key_generation'       => ['type'=>'int4', 'is_nullable'=>false, 'default'=>0],
    ];
}
```

### Sealing is per row, not per model

The flag lives on the row because sensitivity does. The same table holds sealed
and plaintext rows side by side — a Private domain's mail and a Standard
domain's mail are the same model — and only the row knows which it is. A row
with `{prefix}_content_sealed` false reads and writes as ordinary plaintext and
costs nothing.

### Many readers: the one variation on the shape

Every model above seals to a **single owner**, whose wrapping lives on the row.
A conversation has many readers, so the messenger varies exactly that one part
and nothing else (docs/social_features.md § Protection levels): the key is
wrapped once per participant in `ckg_conversation_key_grants`, `Message`
overrides `decryptSealedFieldStatic()` to resolve it through whichever present
participant's grant opens, and the row's own wrapping columns stay null.
Everything else is the shipped machinery — `sealColumns()` with a supplied key
writes the ciphertext, `save()` leaves a sealed row's content columns alone, a
closed window is `VaultLockedException`, and rotation re-wraps grants without
rewriting a single message.

A consumer with the same shape (several people reading one item) should copy
that arrangement rather than inventing a third. A consumer with one owner should
not: the generic path is less code and less to get wrong.

### Reading

`SystemBase::get()` decrypts automatically whenever the requested key is in
`$sealed_fields`, which covers ordinary field access and everything built on it
(`export_as_array()`, `export_for_api()`). `ModelQueryExecutor` (the AI
`query_model` tool's raw-row reader) calls `decryptSealedFieldStatic()` on a raw
associative row instead, since it never instantiates the model. Both paths run
the same implementation, so they cannot drift apart.

A locked vault raises `VaultLockedException` — never a return of ciphertext,
which would look like data. At the edges that becomes a `423 Locked` response
(File hook) or a `[locked - unlock your vault to view]` placeholder (the raw-row
path, so an LLM sees a legible state rather than a stack trace).

### Writing

`save()` seals. A consumer writes its content the way it writes anything else:

```php
$note = new AcmeNote(NULL);
$note->set('acn_usr_user_id', $user_id);
$note->set('acn_body', $body);
$note->save();          // sealed
```

`set()` records which sealed columns the caller supplied, and `save()` lifts
exactly those out of the ordinary column build and seals them once the row id
exists. Everything that can fail — resolving the owner, finding their vault,
recovering an existing row's key — happens before any SQL runs, and the insert
and its seal share one transaction, so a save either seals or changes nothing.

**Whether a row seals is a per-row policy decision.** The default is *seal when
this row's owner has an active vault*, which is right for a consumer whose
premise is that its content is private and needs no declaration. A consumer
whose policy is dynamic — a per-domain security level, a per-conversation
setting — overrides one method:

```php
protected static function shouldSeal(array $row): bool {
    return $row['acn_visibility'] === 'private';
}
```

**Ownership** resolves through `sealedOwnerUserIdFor()`, falling back to the
conventional `{prefix}_usr_user_id` column — which the consumer sets on the row
anyway, and is why the write path needs no vault lookup of its own.

**Create works offline; updating sealed content needs the window.** That
asymmetry is the crypto, not the API: sealing needs only the owner's public key,
so any process can seal to a member at any time — an ingest path writes into a
locked vault and there is never a reason to store protected content in the clear
because "the window might close". Reusing an existing row's key means
*unwrapping* it, which needs the secret, so a sealed-column update against a
closed window raises `VaultLockedException`, exactly as `get()` does.

That asymmetry is what lets an unattended job add protected content to something
that already exists. Mail attachment adoption is the worked example: a message
ingested over IMAP holds only references to its attachments, and an archive
import that later turns up the real bytes stores them — sealed, in cron, with
nobody signed in. It can only do that because the bytes go into a **self-sealed
`File`** carrying its own key wrapped to the owner's vault, the same shape Drive
uses, rather than borrowing the message's DEK (which would mean opening it, and
so needing a window). Per-file keys also mean the existing Drive reseal sweep
re-wraps them on rotation with no new code — the sweep selects on
`fil_content_sealed` and the generation, deliberately **not** on `fil_source`.

**An update reuses the row's existing key** rather than minting a fresh one.
Minting would rewrite the wrapping and orphan every sealed column the update did
not itself rewrite. Whether the row is sealed is the **database's** answer, not
the instance's: `sealColumns()` writes with a targeted UPDATE that never touches
an already-loaded instance, so "loaded before the row sealed" is an ordinary
state (a deferred ingest, another request), and a save that trusted its own
stale flag would mint over the live wrapping. For the same reason `save()`
treats the seal flag and wrapping columns as owned by the sealing path on a
sealed row — a stale instance's `false`/`NULL` copies are never written back.
An update writes only the columns the caller set; sealed columns among them
travel through the seal plan, and the copy reads every other column back from
the row, ciphertext included, exactly as a load would, except a sealed column
it still holds the caller's plaintext for.

**A first-time seal of an existing row seals the whole row**, not just the
columns the edit touched. A row created plaintext (its owner had no vault yet,
or the policy declined) and sealed later must not end up half-and-half:
plaintext in a sealed column of a sealed row is leaked at rest and an exception
on every later read, so every populated `$sealed_fields` column is lifted into
that first seal.

**Null clears; non-scalars are refused.** Setting a sealed column to `null` (or
`''`) stores the empty value bare — never an AEAD blob of nothing — so `IS
NULL` queries stay honest and reads return the same shape a plaintext model
would. An array or object value throws: a silent string cast would durably seal
the literal `"Array"`. Encode structured values to a string before `set()`.
The write path also honors `sealedFieldIsActive()`, the same per-row predicate
the read path checks: a column that is metadata on this row travels the
ordinary column build in the clear, because sealing it would hand later readers
the raw blob as data.

`$seal_on_save = false` opts a model out, for a consumer that owns its own
sealing path — one that seals blobs under the same key, or decides in code that
predates this. Those call `sealColumns()` directly:

```php
MailboxContact::sealColumns($contact_id, $owner_vault, [
    'imc_address'      => $address,
    'imc_display_name' => $name,
]);
```

It mints the row's DEK, wraps it to the owner's vault public key, seals each
value, sets the flag and writes one UPDATE — returning the raw DEK so the caller
can seal related blobs (attachments, raw messages) under the same key. Pass a
DEK as the fourth argument to re-seal under an existing one, which leaves the
key wrapping untouched and keeps anything already sealed beside it readable. The
row must exist first: the AD binds every value to the primary key. On such a
model `save()` skips the `$sealed_fields` columns entirely on a sealed row, so
an ordinary metadata edit cannot write decrypted content back into them.

### The override surface

Two hooks, for the cases the defaults cannot answer:

- `sealedOwnerUserIdFor($row)` — whose vault this row opens against. The default
  is the owner recorded at seal time, which is immune to later membership
  changes. Override for an indirect owner (chat resolves through the
  conversation) or a fallback for rows sealed before the column existed.
- `sealedFieldIsActive($field, $row)` — whether a column holds content on this
  particular row. Override where a column is content on some rows and metadata
  on others: an inbound message's recipient is the routing alias, written in the
  clear, while an outbound message's recipient is a real address list.

`sealAd($row_id, $field)` builds the AD binding a value to its row and column —
the splice defense, so a ciphertext moved elsewhere fails to open rather than
decrypting into the wrong place. The default is `{prefix}:{id}:{field}`; models
that predate it override it and keep their own literal (`mail:`, `contact:`),
because changing an AD strands every row already sealed under it.

A model that declares `$sealed_fields` without the flag and key columns, and
without overriding the hooks, throws on first read. Failing loudly beats
returning ciphertext that looks like a value.

### Derived content

A record derived from protected material is itself protected material. An AI
summary of a sealed body, a run log quoting a sealed subject, a note written
from a sealed thread — all of it seals, on the same per-row terms, to the same
owner. Where a pointer will do, store the pointer: an id resolved through the
sealed reader at display time cannot leak and cannot go stale. See
`specs/implemented/sealed_content_egress.md`.

**The spam filter is the one deliberate exception.** It must decide at ingest,
with no window open, so a few facts derived from sealed mail stay clear on every
mailbox. None is content in a form that can be read back; each answers only a
question asked with a guess:

| What | What someone holding the database (and the keys, which are in it) can learn |
|---|---|
| `iem_sender_fingerprint`, `isr_inbound_sender_records` | For a guessed address: did it write to this mailbox, how often, when; has the mailbox written to it; how the owner taught its mail. The envelope sender is already clear in `iel_inbound_email_logs`; this adds the header From. |
| `imc_sender_fingerprint` | For a guessed address: is it one of this mailbox's contacts. |
| `iem_spam_reason`, `iem_spam_meta` | How a message relates to its owner (a reply to their mail, a contact, a first contact), with no address. |
| `ibt_inbound_bayes_tokens` | For a guessed word, word pair or URL host: how often it appeared in mail taught spam or ham across the deployment, sealed mail included. Aggregate only, with no link to any message, mailbox or time. It is in backups and site copies. |

The corpus is written only as integer token hashes, never a string of content, so the
egress guard holds for the process that teaches it. See the mailbox plugin's
[Spam filtering](../plugins/mailbox/docs/overview.md#spam-filtering).

## The hot-turn rule

Reading protected content correctly still breaks the promise the moment the
reader writes what it read somewhere else. The rule that stops that is one rule
at one place, in `includes/SealedEgressGuard.php`:

> Once a process has actually opened sealed content, any long string it writes
> to the database must land somewhere that protects it.

A process is **cold** until `VaultCrypto::openField()` hands out a plaintext
(or its streaming sibling `openFieldFile()` writes one to disk), and **hot**
from then on. Cold is virtually every request, and costs one boolean
check per statement. Hot, an INSERT or UPDATE carrying a string longer than
`SealedEgressGuard::THRESHOLD` (64 characters) must satisfy one of:

- every long value is already a sealed blob (`v1.aead.` or `v2.seal.`, or the
  browser's `v1.edge.` or `v2.edgeseal.{scope}.`) — this is how `sealColumns()`
  writes through the rule it sits behind;
- every long value is a list of integers (a JSON array or comma list of ids,
  `SealedEgressGuard::isIntegerList()`) — ids are references to content, never
  content, so a queue of message ids passes at any length;
- the statement updates a single row already sealed to the owner whose scope
  this process opened;
- every long value is one the owner approved, or a piece of one (see
  **Approved values** below);
- the write runs inside a declared content-free site (see **Content-free
  writes** below).

Anything else throws `SealedContentEgressException` naming the destination table
and what was read. The exception is the fix instruction, in preference order:
store a reference instead of a copy, give the destination the Layer 0 sealing
columns and seal the value, or do not write the content. There is deliberately
no way to declare a table exempt; the two allowances below are claims about
values at named call sites.

**A new row from a hot process** follows the Layer 0 order all the way through:
insert it with its content empty and its long plain metadata left out, seal it,
then write that metadata onto the now-sealed row, where the third allowance
covers it. An INSERT never qualifies for that allowance — the row has to exist
before anything can be sealed into it. Metadata that is not content but runs
long, such as a Message-ID or a carrier's receipt, is where this bites: the
Sent copy of a reply (`MailboxSender::storeOutboundRow()`) and its send attempt
(`MailboxSendAttempt::record()`) are both written this way.

The rule anchors at the PDO statement layer (`includes/GuardedPdo.php`), under
models, Multi collections, hand-written SQL and plugins alike, because there is
no single write path above it. Owner attribution comes from
`VaultUnlock::secretKey()`, which every read must pass through first; a process
that opened two people's content can name neither, so only ciphertext writes
pass.

**Mail is refused outright.** `EmailSender::send()` will not send from a hot
process unless the call site passes one of the `EmailSender::EGRESS_*`
assertions — `CONTENT_FREE` (built from counts, ids, links and fixed prose),
`USER_COMPOSE` (the user is sending their own message from their own mailbox),
or `ACKNOWLEDGED_FORWARD` (a filter whose owner acknowledged the egress in
writing). Refusing the send is also what keeps protected content out of
`equ_queued_emails`: a message that is never sent is never queued for retry.
An asserted send is attempted **once** — the retry queue stores bodies in the
clear, so a hot process never queues one, whatever the message contains. A
transport failure on a hot send is logged and final.

**AI web egress defers to the owner.** The AI web tools' arguments (a URL, a
search query) leave the box verbatim, so when sealed content is in play they
stop executing inline: in chat the call queues as a pending action whose card
shows the complete outbound argument, and on an autonomous recipe run it is
refused — see the passage on web calls in
`plugins/joinery_ai/docs/overview.md#proposed-actions`.

**Sealed content is opened only in a protected chat.** Protection is a
conversation-level property, so a standard chat that opened sealed content would
be hot but plaintext — unable to persist its next reply or protect what it read.
Rather than patch that, the AI simply does not open sealed content in a standard
chat: `ToolContext::sealedReadsAllowed()` is true for a protected chat and for a
recipe (its whole run is the protected unit), false for a standard chat, and the
read executor excludes an actually-sealed row when it is false — the same
exclusion a locked vault triggers. A standard turn therefore never goes hot, and a
fetch approved because of sealed content rides back only into a protected
conversation, where the transcript seals. A backstop fails a standard turn cleanly (pointing to
a private chat) if some other path decrypts anyway.

Egress reads a wider predicate than the write-guard, `SealedEgressGuard::
egressGated()`: the process is hot, **or** the conversation is durably
egress-restricted. The hot flag alone is a per-process signal, but a chat
conversation carries sealed-derived context across turns in its transcript, and
each turn is a fresh process. So the first time any turn in a conversation opens
sealed content — a tool reading protected mail or drive, or (on a protected
conversation) decrypting its own sealed history — the conversation is marked
`aic_egress_restricted`, and every later turn arms `restrictEgress()` from that
mark before dispatch. The mark never clears: once the transcript holds
sealed-derived context, a later cold turn could otherwise smuggle it out inside
an outbound URL, so web tools gate behind the owner's approval for the life of
the conversation. A protected conversation gates from its first turn; a standard
conversation gates only after it actually touches sealed content, and never
before. Arming restriction does not arm the write-guard, so an ordinary standard
conversation keeps writing its plaintext transcript normally.

**A person's own values.** `SealedEgressGuard::consentToValues()` declares
values the person supplied themselves, none of which came out of anything
opened. From then on, in that request, a long value that is one of those
strings, or a piece of one (the destination trims and caps), passes. A value
that contains a declared string plus anything else is still refused, and the
declaration counts only while the process is hot on that owner alone. It has two
callers:

- Approving a sealed AI proposal (`ActionQueue::resolve()`) opens its arguments,
  which makes the approving request hot — yet writing those arguments is the
  whole point: a calendar entry read from protected mail goes on the owner's
  calendar, which is not sealed. The owner was shown the literal arguments on
  the card and said yes, so the approve step declares them.
- A reply that quotes sealed mail is hot when it stores the files the writer
  uploaded with it. `MailboxSender::storeUploadedPart()`, the one writer of an
  uploaded part for a Sent copy and for a draft, declares the upload's file name
  so the attachment row keeps it whole. The File itself is stored under the
  message and part it belongs to. With several owners' mail open no declaration
  counts, and the row keeps the name cut to the guard's threshold with its
  extension.

**Content-free writes.** `SealedEgressGuard::contentFree($site, $write)` runs a
write whose call site claims it carries metadata only — closed vocabularies,
numbers, digests — the database twin of the mail boundary's `CONTENT_FREE`
assertion. `$site` must be listed in `SealedEgressGuard::CONTENT_FREE_WRITE_SITES`;
the sites are `vault_audit` (a vault window that closes on a hot request is
still recorded), `vault_keys` (an account vault row's own key material),
`mail_read_audit` (the record that someone else's mail was read), `email_outbox`
(the outbox row of a content-free send), `direct_capability` (a cached DNS
answer), `vault_host` (the recorded host checks: counts and names) and
`mail_access_stopped` (the record that a mailbox lost the mail of its stored
address). `tests/vault/sealed_egress_guard_test.php` enumerates the callers
of both this and `consentToValues()`.

**Units of work.** `SealedEgressGuard::isolate()` runs one independent unit with
its own hot state and restores the caller's afterwards, so a process that does
several unrelated things in a row — a drain slice working through one user's
pending AI runs — does not let the first protected run poison every later one.
The caller is asserting that nothing the unit decrypted is still in play when it
returns; an outer hot state survives, so nesting cannot launder a process cold.
It is a boundary between units, never a wrapper around a write site.

**One sanctioned non-arming open.** Mail held in transit for a protected
domain — mail sealed at the relay waiting, sealed to the owner's key, for
the owner to appear — is opened with `VaultCrypto::openHeldDeliveryBlob()`,
which does not arm the rule. Opening it is first-time delivery arriving late:
the plaintext is exactly what receive-time ingest holds, cold, for the same
message on any server, so it is not a read of stored sealed content. It is
the only such exception, and `tests/vault/sealed_read_paths_test.php` pins
the entire caller set of the low-level decrypt primitives — a new direct
caller fails the suite and has to argue its case against that criterion in
review. Everything stored sealed is read through `openField()` (strings) or
`openFieldFile()` (whole files, streamed), both of which arm.

**The accepted gap.** Any copy shorter than the threshold passes. That is a
deliberate trade: the surfaces that actually carry short protected content —
subjects in run rows, summaries on message rows — are sealed structurally by the
record-level rule above, and every new write site prefers a reference anyway.

## Key rotation

`logic/vault_rotate_options_logic.php` / `vault_rotate_verify_logic.php`: a
fresh PRF assertion from an already-enrolled passkey both proves possession
(unwrapping the current secret) and supplies a KEK the ceremony can act on
immediately. (The ceremony bodies for setup, rotation, and the
recovery/passphrase unlocks live in `includes/VaultCeremonies.php` — the
logic files are shells owning gates and WebAuthn; the cores are driven by
tests with synthetic KEKs.) The authorizing wrapping is the presented
credential's **lowest-generation** live wrapping — after a partial failure
both generations' wrappings are live, and a retry must unwrap the oldest
secret, the one still holding un-resealed content. From there, in
crash-safety order:

1. Generate a new keypair and salt; compute `new_key_generation` (`uev_key_generation + 1`);
   note `old_key_generation` (the authorizing wrapping's generation).
2. **Persist the new generation first**, while the old wrappings are still
   live: the authorizing passkey's wrapping, 10 fresh recovery-code
   wrappings, and a resupplied passphrase's wrapping — each tagged
   `uew_key_generation = new_key_generation` — then flip the `uev` row
   (public key, salt, generation, updated time).
3. **Only then** walk every consumer's re-seal callback
   (`VaultUnlock::resealCallbacks()`, in declared order; signature
   `function(int $user_id, VaultKey $old_key, int $old_key_generation,
   string $new_public_key, int $new_key_generation): void`) — the old
   generation's key is open to open with (`$crypto->openItemDek($sealed,
   $old_key)`), the new public key to seal to. A callback
   re-seals **exactly** the items whose per-item generation equals
   `$old_key_generation` (the only generation `$old_key` can open),
   attempts every item, and **throws** if any failed. Any callback throw
   aborts the ceremony here with an error: nothing is retired, every
   unlocker still works, and re-running the rotation converges.
4. **Only after every callback confirms the drain**, soft-delete the drained
   generation's wrappings (`uew_key_generation = old_key_generation`) —
   never the whole pre-rotation list, so wrappings of any other live
   generation survive until a later rotation drains them.

**The answer goes before the re-seal.** Step 2's commit is the point after
which the rotation always completes, so a web request answers there (the new
codes and key file, `resealing_in_background = true`) and runs steps 3 and 4
after the response has gone (`fastcgi_finish_request()`;
`VaultCeremonies::drainAfterResponse`). A vault with a lot of content takes
minutes to re-seal, and a proxy in front of the site (Cloudflare: 100 s)
would otherwise hand the browser its own error page in place of the codes.
The command line and the tests re-seal inside the call. The window opens on
the new key at once; a row the re-seal has not reached yet reads as locked
("being re-secured", `SystemBase::rowAwaitsReseal`), not as a broken row. One
re-seal per member runs at a time: `rotate()` takes a per-member advisory lock
on its first step and the re-seal releases it when it ends, so a second rotate
meanwhile, or an enrolment gated on two live generations, is told to wait
(`VaultCeremonies::DRAIN_RUNNING_MESSAGE`, `unfinishedRotationMessage()`).
Each re-seal write is a compare-and-swap on the wrapped key and generation it
read (`SystemBase::resealRows`), so a row rewritten meanwhile keeps what it
holds.

A crash or callback failure at any point up through step 3 leaves both
generations' wrappings live and both secrets recoverable — old wrappings
still unwrap the old secret, and each wrapping's own `uew_key_generation`
says which secret it belongs to (recovery/passphrase wrappings also carry
their own `uew_salt`, so they stay derivable after the vault row's salt has
moved on).

**Re-running the rotation completes it rather than repeating it.** When the
authorizing wrapping's generation is BELOW the vault row's — the signature of
an interrupted rotation — the ceremony runs in completion mode: no new
keypair, no new wrappings, no salt change. It drains the old generation to
the vault's existing current key and retires it, converging to a single live
generation. (Minting a fresh generation on every retry would instead leave
the vault permanently split across two generations — each pass retiring one
and creating another — with every unlock able to read only half the
content.) The completion response carries `completed_pending = true`, no
recovery codes (the current generation's were made and shown by the attempt
that was interrupted, and may not have been saved), and
`regenerate_recommended = true`. It is finished with a passkey that already
opens the new key, normally the one that began it: one that opens only the old
key is refused, by name of the one to use, while such a passkey is there.
Enrollment ceremonies refuse while two generations are live, so completion is the one
road out of the interrupted state.

**Retired keys stay reachable through the current one.** Content can reach an
old key after the re-seal has passed it: mail a relay sealed before it learned
the new key, a row written at the wrong moment. So a rotation keeps each key it
retires in `uev_previous_keys` (`VaultPreviousKeys`): the retired secret wrapped
under a random KEK (AD `vault:user:previous:{generation}`), and that KEK sealed
to the new public key the way a row's DEK is. The next rotation re-seals every
KEK to its own new key, so the chain follows the vault, and it keeps every
retired key (a KEK that will not open fails the rotation rather than shorten
the chain); an unlock adds to it with a compare-and-swap. While the vault is
open, a read that the current key does not open tries the retired keys and
re-seals that row to the current key on the spot
(`SystemBase::openWithPreviousKeys`), and a message waiting to be parsed that
is sealed to one is moved to the current key and parsed (`DeferredIngest`). Its
owner does nothing. Whoever holds the current key can reach the previous ones,
so a window on the current key reads whatever is still on an older generation
(a row a re-seal failed on, a stranded relay blob): rotating after a suspected
compromise of the current window does not cut those leftovers off. No retired
unlocker comes back. A key retired before
the chain existed joins it at its owner's next passkey unlock: the passkey's PRF
output is the same for every generation, so it still opens that generation's
retired wrapping (`VaultPreviousKeys::adoptRetired`).

**Leftovers on a retired key move without being read.** The chain sweep
(`VaultChainSweep`, deferred work declared in `vault_consumers.json`) runs in
the owner's window for each chain generation not yet marked `swept`. It calls
every registered re-seal callback as a rotation would, from the retired key and
its generation to the current key and generation. Callbacks made by
`VaultUnlock::modelReseal()` go in batches (`resealRows()` with a limit and a
starting key) against the slice's deadline. A consumer's own callback runs
whole. A slice that runs out of time records its place on the chain entry
(`sweep_at`), and the next one goes on from there. When every step has run, the
entry is marked `swept` with the sweep's pass (`VaultChainSweep::PASS`), and
later unlocks skip it. A rotation keeps the mark on the entries it carries
over; the generation it retires starts unswept, so one sweep follows each
rotation. When a re-seal callback starts finding rows it passed by before,
`PASS` goes up, and every entry marked with a lower pass is swept again.

Every callback selects by generation, so running one again moves nothing
twice. A callback that holds material it cannot select by generation (mailbox's
DKIM and Direct signing keys) checks `VaultUnlock::sweepingPreviousKey()`. When
the sweep runs and the retired key does not open that material, it has already
moved and is not a failure. A row the retired key does not open is logged and
passed by; it stays readable through the chain. The sweep holds the member's
drain lock (`VaultCeremonies::withDrainLock`), so it never runs beside a
rotation's re-seal.

**Every wrapping not re-derivable during this same request is invalidated**,
not left dangling — a KEK for another enrolled passkey can only come from
that passkey's own live WebAuthn assertion, which the ceremony doesn't have.
Leaving such a wrapping in place would let it silently unwrap to the
now-superseded secret. The response lists which passkeys (and whether the
passphrase) need re-adding via the ordinary enrollment endpoints afterward.

## Backups

`uev`/`uew` are never excluded from backup sets — losing them is the one
unrecoverable thing (every consumer's content is otherwise-unreadable
ciphertext). The **key file** is an optional offline copy of the vault's
locked key: the wrapped-key rows, public key, salt, and the code salt and
derivation (`VaultCeremonies::keyFile()`). It is useless without a live
unlocker, but with one recovery code it rebuilds the account key without the
server — the thing that makes a restored backup's wrappings reconstructible if
a `uew` row is ever lost independently of the vault row itself. Since nothing
in it is secret, it is built fresh on request (`vault_key_file`) and offered
only as **Actions → Download Key File (optional)** on the security page, where
it always matches the current key and unlockers; the setup wizard asks the
member to save their recovery codes alone. The setup and rotation ceremonies
also return the same payload as `key_file`.

## Registering a consumer

A consumer is a package that seals content under the vault. A plugin registers
by declaring, in `plugin.json`, and runs no code to do it: what it owes the
vault goes in `vaultConsumer`, and each hook is an entry under `contracts`
naming a public static method.

```json
"vaultConsumer": {
  "order": 20,
  "reseals": true,
  "caches": true
},
"contracts": {
  "vault_reseal":       [ { "class": "AcmeVaultHooks", "method": "reseal" } ],
  "vault_reseal_model": [ { "class": "AcmeNote" } ],
  "vault_wipe":         [ { "class": "AcmeVaultHooks", "method": "wipe" } ]
}
```

The ten vault contracts, read by `VaultDeclaredHooks` (all are for Joinery's own
plugins; entries from a plugin Joinery did not build are not read):

| Contract | An entry | The method |
|---|---|---|
| `vault_reseal` | `class`, `method` | `(int $user_id, VaultKey $old_key, int $old_key_generation, string $new_public_key, int $new_key_generation): void` |
| `vault_reseal_model` | `class`: a model with `$sealed_fields` | none: re-sealed by `VaultUnlock::modelReseal()` |
| `vault_wipe` | `class`, `method` | `(int $user_id, ?string $scope): void` |
| `vault_window_caps` | `class`, `method` | `(int $user_id): array{idle:?int, absolute:?int}` |
| `vault_client_reseal` | `scope`, and a model `class` or a `script` under the plugin's `assets/` | none |
| `vault_client_rotation` | `scope`, `class`, `method` | `(int $user_id, string $phase): void` |
| `vault_client_rotation_commit` | `scope`, `class`, `method` | `(int $user_id): ?string` |
| `vault_deferred_work` | `id`, `class`, `has_work`, `drain`, optional `lane`, `foreground` | `(int $user_id): bool` and `(int $user_id, VaultKey $key, float $deadline): int` |
| `file_decrypt` | `source`, `class`, `method` | `(string $ciphertext, File $file): string` |
| `file_decrypt_stream` | `source`, `class`, `method` | `(File $file, $size_key = null): ?FileStreamingDecryptor` |

A core consumer declares in `vault_consumers.json` at the `public_html/` root;
each entry there carries a `bootstrap` path relative to `public_html`, a core
file that registers the consumer's hooks in code (`VaultUnlock::onReseal()`,
`onWipe()`, `onWindowCaps()`, `clientReseal()`, `VaultDeferredWork::register()`,
`File::registerStreamingDecryptHook()`). `VaultUnlock::loadConsumerBootstraps()`
loads those files once per request, in declared order. No plugin file is loaded:
an active plugin whose `plugin.json` carries a top-level `bootstrap` key counts
as a consumer that did not load, so unlock windows take the hardened caps and a
key rotation is refused until the key is removed.

- **`order`** — lower runs first, ties broken by consumer name; default `100`.
  Core's consumers and the plugins' are merged by it. Order is load-bearing
  rather than cosmetic: mail parsing must precede AI judging, because an
  unparsed message has no fields to read, and it is the order `VaultDeferredWork`
  drains in. Within one plugin, hooks run in the order the manifest lists them;
  its `vault_reseal` entries come first and its `vault_reseal_model` entries
  follow as one model re-seal. The re-seal list is the same list on every
  request: the chain sweep stores a position in it.
- **`reseals`** — this consumer stores sealed content and must list a
  `vault_reseal` or `vault_reseal_model` entry. Unmet **refuses key rotation**.
- **`caches`** — this consumer keeps disposable in-window plaintext outside the
  sealed columns and must list a `vault_wipe` entry. Unmet **logs**.
- **`client_reseals`** — a list of client-custody scopes this consumer keeps
  keys under (`["passwords"]`). It must list a `vault_client_reseal` entry for
  each; unmet **refuses that scope's rotation**, the way `reseals` does for the
  server scope, including for a deactivated plugin that was ever used. See
  [Rotating a client-custody key](#rotating-a-client-custody-key).

**What meets an obligation.** The plugin is active, lists at least one entry,
and every entry it lists under that contract was read and names something that
can be called. One unusable entry leaves the whole obligation unmet, by the
plugin's name. A plugin is refused when it is switched on if a flag has no
entry or an entry has no flag, and a sync warns of the same; nothing relies on
that check having run, because a release replaces a manifest after activation.

**When a plugin's part cannot be read**, every site takes the closed answer.
That covers a plugin whose entry is malformed or not callable, a plugin Joinery
did not build, an active plugin whose `plugin.json` does not parse, and the
active plugins not being readable at all:

| Site | Answer |
|---|---|
| Key rotation (`resealCallbacks()`, the rotation guard) | refused, nothing changed |
| Window length (`capsForUser()`) | the hardened caps are folded in |
| Client-custody rotation and its commit | refused |
| Serving a file with that plugin's tag | `503`, never the stored bytes |
| Window close | cannot refuse: logged, and every wipe that was read still runs |
| Rotation listeners, deferred work | logged; what was read runs |

The two obligations read symmetrically and deliberately do not behave
symmetrically. Rotation is an operation the platform may refuse; locking is not.
The only moment a missing wipe becomes observable is window close, and
refusing to close a window would leave the vault **open** — a live unlocked
vault traded for a stale plaintext file, which is worse than the thing being
guarded. A wipe that throws is logged and the rest still run. So `caches` is
worth declaring mainly for what it makes visible: a reviewer reading
`plugin.json` can see which consumers hold member plaintext outside the sealed
columns without reading their code. It is not checkable the way `reseals` is —
`$sealed_fields` is a filesystem fact, while nothing in the tree betrays a
consumer writing plaintext to `/dev/shm` — so it catches the
honest-but-forgetful only.

A deactivated plugin's consumer is simply absent: its hooks are not read, its
window caps lapse, and its sealed rows are untouched. Rotation still refuses
while it owes `reseals`, because deactivation removes the hooks but not the
content. What it owes is its flag or what its manifest lists: a re-seal entry
counts with no flag beside it, and a switched-off plugin whose `plugin.json`
does not parse counts for everything, since what it holds is unknown. A plugin
that was **never activated** on the instance does not refuse: with no
activation there are no sealed rows (often no tables), and holding every
member's rotation hostage to a feature nobody switched on would be the guard
misfiring. Activation history (`plg_plugins`) draws the line, so
deactivated-after-use still refuses.

The two core registry files are part of the tree, and a deploy that loses or
corrupts one fails **loudly**: `VaultScopes`/`VaultConsumers` throw rather than
serving an empty registry, because an empty registry is the quiet version of
the worst outcome — no scope resolves a PRF context, no consumer's hooks load,
and the rotation guard has nothing to refuse on. The `user` scope additionally
has a structural floor: the ceremonies hardcode it, so no edit to
`vault_scopes.json` can remove it.

A core consumer's registrations are attributed to whichever consumer's file is
loading, which is what lets a missing obligation be reported by name. That
holds only while those files load through `VaultUnlock::loadConsumerBootstraps()`
and nowhere else; the loader checks and logs loudly if one was included some
other way first. So code that needs core's hooks live (Drive logic needing
`DriveSealed`'s) calls `VaultUnlock::loadConsumerBootstraps()` rather than
`require_once`-ing the file.

## The consumer contract (server-custody)

1. Declare a `vaultConsumer` block in your `plugin.json`, with `reseals: true`
   if you store sealed content, and list each hook under `contracts`.
2. Declare `$sealed_fields` plus the four convention columns on your models, and
   write with ordinary `set()`/`save()`. Decide deliberately whose key each item
   seals to, including items that have no obvious owner — mail resolves the
   mailbox's single owner, falling back to the domain's owner for mail that
   belongs to no mailbox, because an item with no resolvable owner is stored in
   the clear.
3. Read via `SystemBase::get()`, or `VaultUnlock::secretKey($user_id)` where you
   need the `VaultKey` itself (for `VaultCrypto::openItemDek()` or its
   `publicKey()`); treat a locked vault as a one-tap prompt, never an error.
4. Reuse the File decrypt hook for sealed attachments
   (`contracts.file_decrypt`) and the sealed-field model hook for generic
   reads (`$sealed_fields` + `decryptSealedField()`/`decryptSealedFieldStatic()`).
5. List a re-seal for rotation. For rows that live in models, that is one
   entry per model:

   ```json
   "vault_reseal_model": [ { "class": "MailboxContact" }, { "class": "MailboxSendAttempt" } ]
   ```

   `SystemBase::resealRows()` does one model's pass: it re-seals exactly the
   rows on `$old_key_generation`, honors `sealedOwnerUserIdFor()`, attempts every
   row and reports failures so the caller throws. A consumer that also seals
   material outside model columns — mailbox's DKIM keys, Drive's blob keys —
   writes its own method (`contracts.vault_reseal`) and may list models alongside. Whichever you
   write, the contract is the same: re-seal exactly the items on
   `$old_key_generation`, attempt every item, and throw if any failed, because a
   swallowed failure lets the ceremony retire the only path to that content. The
   callback must cover **every** sealed asset the user can own, unconditionally —
   the mailbox callback re-seals protected-domain DKIM keys (live and
   rotation-pending) for a domain owner even when that user holds no mailbox
   grants at all.
6. List a wipe if you keep any disposable in-window cache
   (`contracts.vault_wipe`), e.g. a plaintext search index, and declare
   `caches: true`.
7. Own your own levels, scope, and locked-state surfaces (list placeholders,
   a content-action unlock prompt, a native `locked` flag) — the vault
   provides everything below the content. Run web unlock/lock ceremonies
   through `JoineryVaultLock` and listen for the two lock-chip events (see
   *The lock chip*) so your surface and the chip stay in one state.

**One unlock opens every server-custody consumer** — the accepted tradeoff, and
the reason a consumer needing genuine isolation declares a client-custody scope
instead (see *Client-custody scopes*).

## How long a window lasts

Every server-custody consumer shares one window, so its length is a fold of
every consumer's opinion. A plugin lists a provider
(`contracts.vault_window_caps`), a method that answers for one member:

```php
public static function windowCaps(int $user_id): array {
    return ['idle' => 7200, 'absolute' => 86400];
}
```

`capsForUser()` folds every provider by taking the **strictest** value per
field — the minimum non-null `idle`, the minimum non-null `absolute`. One
window cannot honor two lengths, and a member who configured a tight window on
any consumer expressed a preference about their unlock window as a whole. A null
field is an abstention, not a cap of zero, and with no providers the window is
uncapped.

An error resolving a policy must never hand an uncapped window to someone who
may have configured the strictest one: a declared provider that throws
contributes the hardened caps (`VaultUnlock::HARDENED_*_CAP_SECONDS`). A core
consumer registering in code (`VaultUnlock::onWindowCaps()`) passes its own
fail-closed pair as the second argument, the hardened caps by default.

A borrowed window (§ Borrowed windows) is armed with the same fold. A program's checks keep it alive while it is checking, so for it the idle cap matters only when the program stops checking; the absolute cap is what ends it — 7 days, or 24 hours for a member with a hardened add-on.

A phone's own window (§ A phone that opens the vault) takes the same fold with an absolute cap of at most 24 hours, and no longer than the app's sign-in lasts.

Fail-closed covers what could not be read too: `capsForUser()` folds the
hardened caps in whenever a plugin lists a provider that was not read or cannot
be called, an active plugin's manifest does not parse, the declared hooks cannot
be read at all, or a core consumer's file did not load. A user already under
them sees no difference; everyone else gets a tighter-than-usual window until
the fault is fixed.

## The audit log

The window lives in the RAM store, which keeps no history, so
nothing about a past window is recoverable from the running system: whether it
was open at a given moment, how it was armed, or why it ended. `VaultAudit`
writes that down, into the platform's general event log (`evl_event_logs`)
alongside the rest of the audit trail.

Two events, one row per state **transition**:

| Event | Written when |
|---|---|
| `vault_window_opened` | `VaultUnlock::open()` arms a window |
| `vault_window_closed` | the window ends, for any reason |

A third event, `vault_custody_declined`, records a person refusing a
hand-over of stored keys their browser was asked for (*Stored keys leave a
browser-held vault only on the person's yes*, above): `scope`, `answer` (`no`
for the No button, `closed` for a dialog closed without an answer), `items`
(how many rows were waiting, by this server's count) and the session handle.
An honest lowering is answered yes, so the row means a slip or a change
somebody else made. The browser posts it through `vault_custody_declined`.

A beacon beats every 25 seconds for as long as a tab is open. Those are not
transitions and are not logged — burying the two facts that matter under
thousands that do not is how an audit log stops being read.

Each opened row records `via`: `passkey`, `passphrase`, `recovery`, `setup`,
`rotate`, `reenroll`, `app_borrow` (a program's borrowed window), `app` (a phone
with its own key), or `unknown`. It also records the caps this window
resolved to and the configured `vault_unlock_idle_minutes`, because between
them those decide how late a legitimate read can arrive, and `holder`: where
the key is held, `daemon` or `pool`, with `fallback=pool_rung` on a pool
window the daemon's five silent minutes sent there
(§ The unseal daemon).

`VaultAudit::parseNote($event, $note)` reads a note back into its fields,
every value checked against the class's own lists (anything else reads as
`other`). The management node's vault window view reads the rows through
the agent's `log_table_tail` and pairs each open with its close by the
`session` handle.

Each closed row records `reason` and `open_seconds`:

| Reason | Meaning |
|---|---|
| `idle_cap` | a cap fired: no content decrypt within the consumer's idle limit |
| `absolute_cap` | a cap fired: armed too long ago, however much it was used |
| `heartbeat_stale` | the browser stopped answering |
| `idle_expired` | the key aged out of the store after `vault_unlock_idle_minutes` |
| `explicit_lock` | someone pressed Lock now |
| `unlock_failed` | a phone app's unlock was undone after its window was made, so the window went too |
| `logout` / `ip_change` | the session ended, or moved network |
| `credential_event` | password change or reset, recovery-code use, 2FA change |
| `app_credential_revoked` | the program's or the phone's sign-in was revoked, or the phone no longer opens the vault |
| `daemon_restart` | the unseal daemon restarted, and the window went with it |
| `sentinel_drop` | root's hold ended every window in the unseal daemon |
| `replaced` | a later unlock or ceremony in the same session took the window's place |

A close of a daemon window by `lock()` or `lockAll()` also records `unwraps`,
the number of opens the daemon served for it.

The three end-events run code and write their own row. A store expiry does not
— it is a file's time passing, with nothing to hook — so the row is written by
whoever next **notices**, which is why a session remembers in `$_SESSION` that
it armed a window at all. Normally the beacon notices within one beat, because
it is the only thing still asking once the user has gone.

Where a window is wiped by a session other than the one that owns it —
`lockAll()` on a credential event — the locking session writes the row and
leaves a short-lived tombstone, so the owning session reports nothing rather
than mistaking the vanished key for an expiry. `lockAll()` writes one row per
`(session, scope)`: a credential event that closes three devices reads as three
windows ending, which is what it was.

**What is never written:** the secret key, any wrapping, any sealed content, and
the session id. A session id is a bearer credential; the log carries
`VaultAudit::handle()` instead — a truncated one-way digest, enough to tie an
open to its close and useless to anyone reading the log.

Losing a row must never break the request that noticed, so the write is wrapped
in `SystemBase::server_initiated_write()` (a close is an observation the server
makes on whatever request happened to see it, often a GET) and any failure is
swallowed to `error_log`.

`evl_event_logs` has no retention policy, so these rows persist until something
prunes them. At one row per open and one per close, that is a handful per user
per day.

## Deferred work in the window

Some work over sealed content cannot happen when the user asks for it — mail
arrives while they are logged out, and AI features want to run continuously.
That work cannot run from cron either: the secret key is keyed to the
**browser session** and bound to the PHP-FPM master, so a CLI process never
finds a window and `VaultUnlock::secretKey()` returns null there by
construction. It has to run
inside a web request carrying a live window.

`includes/VaultDeferredWork.php` schedules it. A plugin lists a consumer in
`plugin.json`; a core consumer registers the same three things in code
(`VaultDeferredWork::register()`):

```json
"vault_deferred_work": [
  { "id": "mailbox_parse", "class": "MailboxVaultHooks",
    "has_work": "parseHasWork", "drain": "parseDrain", "foreground": true }
]
```

```php
public static function parseHasWork(int $user_id): bool { ... }                            // cheap, indexed, no decrypt
public static function parseDrain(int $user_id, VaultKey $key, float $deadline): int { ... } // work until the deadline
```

`"foreground": true` marks work a page may wait on; `"lane": "long"` marks work
that may wait on a model. Consumers run in declared order (§ Registering a
consumer).

**What starts it.** `assets/js/vault-presence.js` beats `vault_heartbeat`
every 25s from every signed-in page with an open vault. The beat also reports
`work_pending` (slice-lane work) and `long_pending` (long-lane work, below), and
the client fires the separate `vault_deferred_work` action
when it is true, chaining while work remains. Drains observe a 10-second quiet
period after the beacon starts (an unlock, or a page load with the window
already open): `work_pending` schedules the drain for the end of the period
rather than firing it, so the page's own requests — the mail-list refresh an
unlock triggers, a fresh page's content fetches — get the workers and the
database first. The backlog is background work and loses nothing by starting
a few seconds late. Chained drains are paced, 15 seconds between one slice
ending and the next starting, because a long backlog of work nobody is looking
at should not keep a one-CPU box busy for an hour. A drain the server refuses (a
429, or any failure) backs off for a minute before the next attempt, and nothing
cuts that short.

A signed-in phone app whose own window is open (§ A phone that opens the vault)
may ask for one foreground slice at a time, which parses mail that arrived
sealed. Anything else of this action is refused to it.

A page whose own content is waiting on a consumer starts a foreground run with
`JoineryVaultPresence.drainNow()`, past the quiet period and the chain gap. Each
slice posts `foreground`, and the server runs only consumers registered with
`'foreground' => true`, in a slice of at most 3 seconds. The next slice starts one
second after the last ended, up to 30 in a row. Background pacing takes over when
the answer's `foreground_more` is false, a slice completes nothing (another tab
holds the lock, or every pending row failed to parse), the page is hidden, the cap
is reached, or the beacon stops. The cap's count clears only when no foreground
work remains or the beacon stops, so a row that fails to parse every time costs
thirty short requests a page and no more. On a hidden page `drainNow()` starts the
beacon if none is running and changes nothing else.

**Two lanes.** A consumer is in the slice lane, the default, or the long lane
(`'lane' => 'long'`): work that may block on something outside the site for as
long as one call takes, a language model. `ai_pipeline` (the AI recipes) is the
long-lane consumer. The lanes never share a request. `vault_deferred_work` runs
the slice lane, and with `lane=long` the long lane: one turn per long consumer
that has work, one pass, no loop. The browser sends long requests on a track of
its own: one at a time per tab, the same quiet period after the beacon starts,
15 seconds between one ending and the next starting, a minute's back-off after a
failure. It keeps going in a hidden tab and stops with the beacon. The slice
track never waits on it, so a page's foreground run starts at once while a model
call is in flight, and every slice keeps to its budget. A drain answer's `more`
is the slice lane's, `long_more` the long lane's. A long consumer cannot be
foreground, and a foreground long drain is refused.

A model call is never cut off. A long turn ends a slice after it starts, which
only decides when the consumer stops starting items; the item in flight
finishes and is saved. A long request runs with no PHP time limit and
`ignore_user_abort`, so a proxy that stops waiting (Cloudflare answers 524
after 100 seconds) fails only the browser's wait: the server finishes the call,
and the browser's long track backs off and picks up from there.

Every drain that answers dispatches `joinery:vault-work-done` on `document` with
the server's `{done, more}` (`done` maps consumer id to items completed), so the
page re-reads what the drain made readable. The mail reader does both for
relay-sealed mail: its list answers `parsing` instead of parsing, it calls
`drainNow()`, and it refreshes on `done.mailbox_parse`. It refreshes on
`done.ai_pipeline` the same way, since triage files mail into folders.

The work never runs inside the beat. A batch can involve a language model whose
timeout is measured in minutes; a beat blocked that long would stack up behind
itself while the window it exists to protect lapsed.

**Order and budget.** Consumers run in registration order — the `order` each
declares in its `vaultConsumer` block. Parsing leads across lanes: a long-lane
consumer reports no work while any foreground consumer (mail parsing) reports
work for that user, because an unparsed message has no fields to read and a
recipe would judge half a backlog. Each slice-lane batch is bounded by
`vault_deferred_work_slice_seconds` (default 10), shared round-robin so one slow
consumer cannot starve another. Foreground consumers go first in each pass. A
foreground consumer's first turn is an equal share; if it completed something it
carries on to the slice deadline, and if it completed nothing it loses the lead for
the rest of that drain and shares like any other. The rest take equal shares of what
is left. While one foreground consumer keeps progressing, a second one waits. The
deadline is checked **between** items, never
inside one — an in-flight model call cannot be cut off cleanly, so a batch may
overrun by a single item. Each consumer's turn holds a Postgres advisory lock on
`(user, consumer)`, so two open tabs never double-process; a held lock is
skipped, not waited on. A consumer that throws is logged and skipped for that
batch, and retried on the next.

**Timing.** Each drain answer carries `ms`, a map of consumer id to the
milliseconds its turns took in that slice, so `ms.mailbox_parse` divided by
`done.mailbox_parse` is milliseconds per message. A turn that overruns its end by
more than 2 seconds is logged once per slice as `VaultDeferredWork: consumer X
overran its turn by N s (user U)`. A long-lane turn is never logged this way: it
runs past its end by one model call by design, and a streamed model call has no
total cap, only a bound on silence between tokens. Its time is in `ms`. A consumer whose `has_work` answer takes more
than 250 ms is logged as `VaultDeferredWork: consumer X took N ms to answer whether
it has work (user U)`: every heartbeat asks the consumers in turn until one says
yes, so that line names what a slow heartbeat waits on.

**Background work is not user activity.** `secretKey()` normally stamps the
content-decrypt time the hardened idle cap measures from. If a drain's reads
counted, a tab left open at an empty desk would hold the window open forever and
the idle cap would stop existing. Every batch therefore runs inside
`VaultDeferredWork::withBackgroundWork()`, which sets
`VaultUnlock::setActivitySuppressed(true)` for the duration: the key is still
returned and every policy check still applies, but the TTL is not re-stored, the
`/dev/shm` marker is not touched, and the content stamp is not refreshed. It is a
request-scoped flag rather than a separate accessor because consumer code below
the drain reaches `secretKey()` on its own.

A test asserts the property directly: a window whose only reads come from
background work still expires on schedule.

## The vault-activation flip

A passkey never opens both session sign-in and the vault on the same account
— the platform-wide rule is stated in [Account
Security](account_security.md); this section is the vault's half of the
mechanics. `vault_setup_options`/`vault_setup_verify` refuse to start until the
account has a working password (prompting the user to set one via the
existing password-change flow first) — a vault holder always keeps password
sign-in as the second factor alongside their passkey.

The other half of the flip: once an account has a vault, its passkey stops
signing it in. `logic/passkey_login_verify_logic.php` checks
`UserEncryptionVault::loadForUser($user_id)` once the WebAuthn assertion has
verified and before `PasskeyService::verifyAuthentication()` opens a session,
and, if a vault exists, refuses with a message pointing the user at their
password. `logic/passkey_login_options_logic.php`
makes the same check for an email-scoped request (the discoverable/usernameless
flow can't know the account in advance, so the verify-side check is the actual
enforcement — the options-side check is only an earlier, friendlier rejection
for the common case). Passkey-as-step-up and passkey-as-vault-unlock remain
available on every account regardless of vault status — only passwordless
sign-in is withdrawn.

## Exports

A member's downloads of their own data follow the level the data is kept at,
and none of them leaves sealed content readable on disk. Most are built in the
request that sends them; a whole mailbox is built ahead, in pieces, and kept
sealed until it is downloaded.

- **Standard:** the server builds the file at any time.
- **Private (server custody):** the server builds it only inside the owner's
  window. With the window shut the download is refused, never answered with
  placeholders or an empty file: `calendar_export` answers an error carrying
  `locked: true` and the calendar page runs the unlock and asks again
  ([Calendar](calendar.md)); `mailbox/contacts_export` refuses a sealed contacts
  store, which the contacts page shows locked with its own Unlock; a Private
  Drive folder's zip answers `423` and the Drive page unlocks and follows. The
  Drive zip resolves every sealed file's key when it starts, inside the window,
  and holds them only for that request ([Drive](drive.md) § Downloading a folder).
  A Private mailbox's download is built as the owner's deferred work (consumer
  `mailbox_export`), a slice at a time in their window; each piece is sealed as
  it is written (`SealedFileContainer::sealIterable()`, plaintext never on disk)
  under a key of the run's own, wrapped to the owner's vault on the run row
  (`mxr_sealed_key`); the zip opens those pieces in the window as it streams.
  The email saying it is ready goes from cron, not from the window's request,
  which writes nothing long outside a seal (mailbox overview § Downloading a
  mailbox).
- **Fortress (client custody):** the browser builds it. A Fortress Drive folder
  is decrypted and zipped in the tab; the server sends only ciphertext and
  refuses to zip it itself. A Fortress mailbox is opened, rebuilt message by
  message and zipped in the tab the same way.

## Fortress facts: the anchor seal and the vault proof

Some settings decide who can read Fortress material: a vault's public key, a
Fortress mailbox's owner and level, a domain's owner, a Fortress folder's or
file's readers. Someone who can write the database could change one of them
and have new mail or files sealed to their own key. Two things stop that.

**The anchor seal** (`FortressAnchor`, `FortressAnchorRows`,
`FortressAnchorStore`). Each such row carries an HMAC seal over its fields and a
counter, keyed from `secret_box_key` in the config file, never from the
database (`SecretBox::purposeKey()`). Every model that names `$anchor_fact`
is checked before `SystemBase::save()` or `permanent_delete()` writes it, and
re-sealed after; raw writes go through `FortressAnchorRows::write()` or
`bulkWrite()`. The functions that answer from these rows
(`sealingPublicKey()`, `statusPayload()`, both mailbox and domain
`security_level()`s, the owner lookups, the Drive reader functions) check the
row first. A replaced seal is retired in a per-database SQLite store
(`storage/fortress_anchor/<database>.sqlite`), so a row put back from an old
copy is refused too. The same store keeps the Fortress file and address sets
and the drain-owed marks.

**The vault proof** (`FortressProof`). An app change that makes a fact weaker
is sealed honestly by the app, so it also needs proof that the owner's vault is
open. The client asks `vault_proof_challenge` for a challenge naming the change
(an action, its rows as `{fact, id}`, its new values). The server seals 32
random bytes to the key the fact's seal names, under the proof's own scope
(`joinery.vault-proof.v1`, never `dek`, so a challenge planted as a file's
wrapped key cannot be re-wrapped to anyone), and keeps the hash of the change
and of the expected answer for one use and five minutes: in the PHP session for
a browser, in the anchor store under the API credential for a client without a
session. The client opens the bytes with `VaultCrypto.answerProof()`, which
takes only that scope, and answers HMAC-SHA256 of the change as the server
wrote it, keyed by the bytes; `VaultKeyring.prove(session, action, rows,
values)` does the round trip and refuses a challenge for any other change or
any other key. The action that makes the change sends `proof: {id, mac}` and
calls `FortressProof::required()`. The action that makes a challenge and every
action that spends one declare `auth.session_write`: the API lets a browser's
session go before an action runs unless the action keeps it, and the browser's
record is in that session. `VaultKeyring.tryProve()` gives no proof when the
browser cannot answer a challenge, and throws when the server will not make
one, so the change stops and the person is told.

A rotation's commit promotes only the pending key its proof named: a pending
key that changed between the check and the write refuses the commit.

| Action | Proven by |
|---|---|
| `vault.begin` (`vault_client_rotate_begin`) | the vault's key in use |
| `vault.commit` (`vault_client_rotate_commit`) | the vault's key in use |
| `vault.create` (`vault_client_setup`, a content vault) | the root vault |
| `folder.change` | the folder's owner, by their Drive key |
| `file.change` | the owner of the file's Fortress folder, by their Drive key; the file's own owner when its folder is below Fortress |
| `mailbox.change` | the mailbox's owner, by their mail key |
| `domain.change` | the domain's owner, by their mail key |

**The proof gate** (`FortressGate`). The four `.change` actions are not asked
for by any one action. Every sealed write runs inside a sealed unit
(`FortressAnchorRows::atomically()`): it checks the row as stored before it
writes and re-seals it after. The first check of a row in the outermost unit
keeps the fact it found, and as that unit ends, still inside its transaction,
the gate judges each row once: its first fact against its last, whatever
writes and re-seals ran between, and whether or not the row still carries a
seal. What it finds weaker needs the owner's proof; anything else needs none.
A refusal rolls back the whole unit.

| Fact (at Fortress before the write) | Needs the proof | Needs none |
|---|---|---|
| Folder | owner changed, level below Fortress, a reader added | a reader removed, a raise that lists the owner alone |
| Folder (below Fortress before) | a raise that lists anyone but the owner (a raise starts with the owner alone) | |
| File | level below Fortress, anyone new able to read it (its folder's list and owner, or its owner alone, plus its own list) | a move among folders with the same readers or fewer |
| Mailbox | owner changed (to anyone else, or to no one), domain or address changed, level below Fortress | a first owner where there was none |
| Domain | owner changed (as for a mailbox), level, catch-all mode or address, sealing at the relay switched off | a first owner, sealing at the relay switched on |

The values a proof names are the weakened fields' new values as text: an owner
or folder by id, a level by name, a reader list as everyone but the owner, by
user id, sorted and comma-separated. A client sends the proof with the write
through `FortressProof::offer()` ({id, mac, change}, the change as the challenge
returned it), and the gate finds it by its change. One unit is one proof per
row: `FileAccessGrant::sync_for_entity()` is one unit, so a share adding two
readers takes one proof naming both. A folder below Fortress keeps no reader
list once refusing.

Only the owner gets a challenge for these actions, and only while the row's
seal checks: a row whose seal fails (a vault replaced, a row edited) takes no
proof.

**Loud changes.** A Fortress folder trashed or renamed without its owner's
proof, and a Fortress mailbox deleted (soft or permanent, proof or not), go
through as a security event: the vault audit log (outcome `unproven_trash`,
`unproven_rename` or `mailbox_deleted`), the error log, the site's error
reporting, and, once the write commits, the signal
`fortress.unproven_change`, which tells the owner and the site's admins.

**Log-only.** While `FortressAnchor::ENFORCE` is false, a failed check, a
missing proof (`proof_missing`), a wrong one (`proof_failed`) or one a
request had no session to look up (`proof_unread`, a site fault) is a security
event (the error log under `[fortress-anchor]`, the vault audit log as
`fortress_anchor_failed`, the site's error reporting) and nothing is refused.

## Tests

The vault test estate lives in `tests/vault/` (crypto refusals, the unlock
window, the audit trail, ceremony state machines, rotation crash-injection) plus
`plugins/mailbox/tests/mailbox_reseal_test.php` (the consumer contract
against real rows); shared fixtures in `tests/lib/vault_fixtures.php`. A CLI
test opens windows as the web does, in its own store directory, so every window
suite runs under plain `php`.

## Settings

- `vault_unlock_idle_minutes` (default `30`) — the server unlock window's idle
  timeout.
- `vault_client_autolock_minutes` (default `15`) — for someone with no account
  vault, how long a vault the browser holds (the password vault, Fortress
  folders, Fortress mail) stays unlocked without activity. A person can choose
  a shorter or longer time for their own browser (the password manager's
  select; stored in `localStorage` as `jy_vault_client_autolock`). With an
  account vault it does not apply: see § The lock chip.

No RP-ID, origin, or PRF-context setting here — see [Passkeys](passkeys.md)
for those (the vault uses the `vault-kek` PRF context).

## Client-custody scopes

A client-custody scope (`uev_custody = 'client'`) is unwrapped **only in the
browser** — the server never holds the secret key and never sees plaintext.
Everything a consumer needs lives in **core**, so a consumer writes no crypto,
no ceremony and no session code:

- **`assets/js/vault-crypto.js`** — the browser crypto module: WebCrypto
  AES-GCM, X-Wing from the vendored `@noble/post-quantum` bundle
  (`assets/vendor/noble/`, loaded on demand and pinned by its Subresource
  Integrity hash), the vendored Argon2id WASM for the passphrase KDF, pinned the same way,
  KEK derivation (passkey PRF / recovery / passphrase), wrap/unwrap of the vault
  secret key, ECIES seal/open of a data key, and `encrypt(str, key, ad?)` /
  `decrypt(blob, key, ad?)`. `selfCheck()` proves this engine and the server
  agree on the bytes (the shared vectors in `tests/vault/fixtures/edge_vector.json`
  and `xwing_vector.json`). A client-custody secret is the same bare 32-byte
  seed as a server one.
- **`assets/js/vault-keyring.js`** — `VaultKeyring.ensureUnlocked(scope, opts)`,
  the one ceremony: setup (then the recovery codes), unlock, or nothing.
- **`assets/js/joinery-sealed.js`** — `JoinerySealed`: opening and sealing rows,
  the per-scope session and its lock, and key rotation.
- **`includes/VaultClientCustody.php`** + the core `logic/vault_client_*`
  actions — opaque-blob storage: the keypair record, the keyring view,
  add/remove/replace unlocker wrappings, consume a one-time recovery key (which
  emails the account — the server can't verify code knowledge, so visibility is
  the defense against a session-rider burning codes). The same file holds the rest of
  client custody's server side: `VaultClientRotation` (key rotation),
  `VaultCustodyChange` (rows moving between custodies) and `VaultClientResume`
  (reopening after a reload).

Each client scope has its **own** keypair and its **own** PRF context, so
unlocking one never opens another. The context is DERIVED from the scope name
(`vault-{scope}-kek`, with `user` grandfathered to `vault-kek`), never declared:
a declared context lets a copy-pasted declaration silently merge two scopes'
unlocks, and deriving it makes that mistake unrepresentable. Which scopes exist
is instance configuration — core scopes in `vault_scopes.json`, a plugin's own
under `vaultScopes` in its `plugin.json`:

```json
"vaultScopes": {
  "passwords": { "custody": "client", "label": "Password vault" }
}
```

A scope a plugin declares is always client custody: `user` is the only
server-custody scope, and `VaultScopes` refuses a plugin declaring
`custody: server`. A name collision is refused rather than merged — core wins
over a plugin, and two plugins claiming one name are both refused — because a
shared name means a shared PRF context, which is the isolation failure
derivation exists to prevent. A vault row whose scope nothing declares is inert:
no card, no unlock, and the rows are never deleted, so reactivating the plugin
restores access.

The built consumers are the [password manager](../plugins/vault/docs/overview.md)
(scope `passwords`), [Drive encryption](drive_encryption.md) (scope `drive`,
adding per-file content encryption and multi-user key sharing on top), and
[Fortress mail](../plugins/mailbox/docs/overview.md) (scope `mail`, declared by
the mailbox plugin; its PRF context derives to `vault-mail-kek`).

### One row shape for both custodies

A `$sealed_fields` model seals to a client-custody scope with the same four
columns server custody uses. **Custody is per row**, chosen by one write-side
hook, because one table can hold a Private mailbox's rows beside a Fortress
mailbox's:

```php
protected static function sealScopeForWrite(array $row): string {
    return $row['acn_end_to_end'] ? 'acme_notes' : 'user';
}
```

The default is `user`, so a model that never overrides it is server custody. A
scope nothing registers throws on first use, naming it.

The sealed key is **self-describing**, which is how a reader knows the custody
with no extra column:

| Blob | Server custody | Client custody |
|---|---|---|
| sealed DEK | `v2.seal.` + base64url of the v2 seal | `v2.edgeseal.{scope}.` + base64 of the v2 seal, made by `vault-crypto.js` to the scope's public key |
| field | `v1.aead.` + XChaCha20-Poly1305 | `v1.edge.` + base64(IV ‖ ct ‖ tag), AES-256-GCM under the DEK, AD = the model's `sealAd($row_id, $field)` |

The prefixes belong to the row layer (`SystemBase`, `joinery-sealed.js`); the
primitives (`SealedBox::sealEdge`/`openEdge`/`aeadEncryptGcm`/`aeadDecryptGcm`,
`vault-crypto.js`) emit raw bytes. `VaultCrypto::openItemDek()`/`openField()`
open whichever prefix they find (`VaultKey::unsealEdge()` for a DEK sealed in
the browser format to a key the server holds); writers emit the format their
custody dictates.

**Reading on the server.** `get()` — and `decryptSealedFieldStatic()`, which the
AI surface uses — throws `VaultSealedForBrowserException` for a sealed field of
a client-custody row. Not "wait for the window": no server code reads that row,
open window or not. The one place it is caught is the API export.

What makes a row the browser's is the **scope its key is sealed to**, not the
frame: `VaultCrypto::clientCustodyScope($sealed_key)` names the scope when it is
client custody (or declared by nothing active) and is null otherwise. A key in
the browser's format sealed to a server scope — `v2.edgeseal.user.`, what a row
moved off client custody carries — opens in the window like a `v2.seal.` key,
and its `v1.edge.` fields open with it. Every "only the browser opens this"
check asks `clientCustodyScope()`; a consumer's SQL names its client scope
with `VaultCrypto::EDGE_SEAL_LIKE_PREFIX` (`'v_.edgeseal.'`, so both versions
match: `iem_sealed_key LIKE 'v_.edgeseal.mail.%'`), never the bare frame.

**The API representation.** `export_for_api()` hands such a row to the browser
as stored: every plain column normally, each sealed field as its ciphertext,
plus three derived keys — `sealed_scope`, `sealed_dek` (the key column's value;
the column itself ends in `_key`, so the credential floor keeps it out under its
own name) and `sealed_ad_prefix` (`sealedAdPrefix()`: the part of `sealAd()`
before the row id, so a legacy literal works too). The AD of each field is
`{sealed_ad_prefix}{key}:{field}`.

**Writing from the server** (ingest, a webhook) is unchanged for the caller:
`save()` and `sealColumns()` seal plaintext, in the browser format when the row's
scope is client custody, to the owner's vault of that scope (no such vault: the
row stays plaintext, as for a member with no vault). A server writer never holds
the client secret, so it cannot reuse a row's DEK: an update of a sealed field
on a client-sealed row must supply **every** sealed field, and mints a new DEK;
a partial update throws `VaultSealedForBrowserException`. The same holds for a
row changing scope.

**Writing from the browser** is two steps, because the AD needs the row id:
create the row with its sealed columns empty, then post the ciphertext. The
ciphertext enters only through `SystemBase::acceptBrowserSealed($row_id,
$sealed_dek, $fields)`, which checks the `v2.edgeseal.{scope}.` prefix (and that
its version is the scope key's), that the
scope is the row's `sealScopeForWrite()` and client custody, that `shouldSeal()`
does not keep the row plaintext, that every field is declared and carries
`v1.edge.`, and that no populated sealed field is left behind, then writes the
four columns and the fields in one statement. **Authorization is the caller's**:
the consumer's save logic proves the caller owns the row first. `save()` refuses
a `v1.edge.` value, so ciphertext cannot be stored as though it were plaintext.

A second, narrower door **adds fields to a row the browser already holds the
key to**: `SystemBase::acceptBrowserSealedFields($row_id, $fields)`, for
content the browser derives from a row it opened (an AI verdict on Fortress
mail). It takes `column => v1.edge. ciphertext` sealed with the row's own DEK
under the row's AD, and only for columns the model lists in
`$browser_appendable_fields` (mail: `iem_ai_summary`, `iem_ai_scan`), which
must also be `$sealed_fields`. It requires the row's stored key to be
an edge-sealed key (`v2.edgeseal.{scope}.`) for a client-custody scope (a row lowered to a server
scope is the server's to write), lets the model refuse for a reason of its
own (`browserAppendRefusal()`: a mail row still awaiting its browser parse),
and writes those columns and nothing else. The row's key, generation and
owner stay as they are, so a value appended during a pending rotation still
opens after the rotation commits. Authorization is the caller's, as above.

### Moving rows between custodies

A row changes custody when its `sealScopeForWrite()` answer changes (a mailbox
raised to Fortress, or lowered from it). The DEK never changes, so anything
else sealed under it (a consumer's files) stays addressable; only the fields'
format and whose key wraps the DEK move.

- **The raise** is the server's, row by row in the owner's window:
  `SystemBase::convertRowToClientCustody($row_id, $old_key, $scope_vault)` opens
  the DEK with the server key, re-encrypts every populated sealed field into
  `v1.edge.` under the same DEK and AD, seals the DEK to the client vault's key
  (the pending one during a rotation), and writes fields, key, generation and
  owner in one UPDATE. It refuses a row not sealed, one already under a
  client-custody vault, a vault that is not client custody or not the owner's,
  and a scope the row's hook does not name, and returns the DEK so the consumer
  can re-encrypt its own blobs.
- **The lowering** is the browser's, since only it opens the DEK.
  `JoinerySealed.changeCustody(scope, {progress, reason})` walks
  `vault_custody_rows` (`VaultCustodyChange::page()`: the caller's rows of the
  models declared for the scope's client re-seal, whose hook **now** names
  another vault, each with that vault's public key), opens each DEK with the
  scope's session, seals it to the target key and posts `vault_row_custody`.
  `SystemBase::acceptBrowserCustodyChange()` checks the row is the caller's,
  under a client-custody key, that its hook names another vault and that the
  key is sealed to exactly that one; with the owner's server window open it
  also opens a field with the key first, so a wrong key never replaces a good
  one. The UPDATE is conditional on the key it read. A moved row is not listed
  again, so the walk resumes wherever it stopped. The row is left with a
  `v2.edgeseal.user.` key and its `v1.edge.` fields (see Reading on the server).
  `browserCustodyPage()` asks the hook of every row the scope holds. Its
  count, `browserCustodyBacklog()`, is null unless a model overrides it: a
  model with many rows overrides both with SQL that states the hook's rule
  (mail does), and the walk's first page carries `remaining` only when every
  model can count.
- **Rotation.** A server rotation re-seals a lowered row's key into `v2.seal.`;
  `resealRows()` leaves a row under a client-custody key to the browser's
  rotation.

### The browser side

```js
const note = await JoinerySealed.open(rowFromApi, refetch);   // plaintext fields, or an unlock prompt
await JoinerySealed.save('acme/note_save', values, { scope: 'acme_notes', sealedFields: ['acn_title', 'acn_body'] });
```

- `open(row, refetch, opts)` — a plain row resolves as is; a server-custody row
  with `content_locked` runs `JoineryVaultLock.unlock()` then resolves
  `refetch()`; a row with `sealed_scope` opens `sealed_dek` with the scope's
  session and decrypts every `v1.edge.` field. Opened values are cached per
  scope session and dropped on lock.
- `seal(scope, id, adPrefix, values)` — mints a DEK, seals it to the scope's
  public key (no unlock needed; a scope not set up runs setup) and each field
  under its AD. Empty values stay bare.
- `save(action, values, opts)` — the two-step write as one call: posts `values`
  minus `opts.sealedFields` to `action`, reads `id` and `sealed_ad_prefix` from
  the reply, seals, and posts `{id, sealed_dek, fields}` to the same action.

A page that uses any of this calls `$page->needs_vault_client()` before its
header; the head then carries `passkeys.js`, `vault-crypto.js`,
`vault-keyring.js` and `joinery-sealed.js` (`joinery-api.js` is on every page).
`AdminPage` has the same method. A page that rotates keys calls
`needs_vault_rotation()` instead, which adds every consumer's re-seal hook.

### The ceremony

`JoinerySealed.session(scope)` opens a content vault through the root
([One vault](#one-vault)): with the root shut it runs the one unlock
(`JoineryVaultLock.unlock()`), then opens the vault with its `root` wrapping,
or creates it silently when it does not exist yet. There is no separate setup
and no separate prompt per vault. A person with no vault is sent to their
Security page, where the account vault, the root and the codes are made
together.

`VaultKeyring.ensureUnlocked(scope, opts)` remains for a content vault that
holds unlockers of its own and no `root` wrapping: it reads
`vault_client_status` and runs the unlock inside one `JoineryModal`, offering
only what that keyring has; the session is then given its `root` wrapping, so
it is the last time. `opts.reason` reads in the prompt ("You need it to open
this file").

### Sessions and the lock

`JoinerySealed` holds one session per scope per tab, the root's among them
(`session(scope)` runs the ceremony on a miss; `adopt(scope, session)` holds
one the lock chip's unlock opened) and never hands out key bytes: a session opens and seals,
it cannot reveal. Every open scope locks together after
`vault_client_autolock_minutes` without keyboard or pointer activity (a
person's own choice for this browser overrides it).

**Reloads reopen.** A scope stays open across a reload, or a move to another
page, in the same tab. When it opens, its secret is wrapped (`AD
vault:{scope}:resume`) under `HKDF-SHA256(server half ‖ tab half, info
'joinery-vault-resume:v1:{scope}')`, two random 32-byte halves. The tab keeps
the wrapped secret and its half in `sessionStorage`; the server keeps the
other half in the sign-in's PHP session (`vault_client_resume`,
`VaultClientResume` in `includes/VaultClientCustody.php`, keyed by scope and a random per-tab id).
Neither half opens anything alone, and shares are never logged. At load
`JoinerySealed.ready` settles once every scope the tab had open has reopened
(`joinery:vault-scope-unlocked` with `detail.resumed`) or been given up — a
stored public key a rotation retired, a tab idle past its limit, a session
that ended. `session()` waits for `ready`, so a page never runs a ceremony for
a scope that is about to reopen; a consumer deciding a scope is shut waits for
it too.

`pagehide` drops only the in-memory key, and a back/forward-cache restore
(`pageshow` with `persisted`) drops it and reopens through the halves — a
restored page never shows plaintext with a key it did not re-derive. Every
other lock is real and forgets both halves. Closing the tab loses the tab's
half; signing out loses the server's. A new tab asks once.

`JoinerySealed.lock(scope)` / `lockAll()` are the explicit entries;
`onLock(scope, fn)` registers a callback and `document` receives
`joinery:vault-scope-locked`. Core drops the session and its cache of opened
values. **The consumer owns wiping its own DOM and caches**: decrypted names
written into elements, raw key bytes it kept, inputs and detail panes, object
URLs.

### Rotating a client-custody key

Only the browser holds the secret, so only the browser can rotate it
(`JoinerySealed.resealScope(scope)`). Every **linked device must re-link**
afterwards (it holds the old secret). What else it costs depends on how the
vault opens:

- **A content vault that opens through the root** (every one made since the
  root exists; `VaultClientCustody::opensThroughRoot()`) costs nothing more
  than the root being open. The new key takes one `root` wrapping, made with
  the root's `scopeKek(scope)`, and nothing else; the root's passkeys, phrase
  and codes are its way back in and do not change. The Security page lists
  these vaults under **Vault Keys** (`VaultClientCustody::throughRootVaults()`),
  since they have no recovery card of their own. A vault made before the root
  and since given its `root` wrapping rotates the same way: the passkeys and
  codes it kept of its own open only the old key and retire with it. The
  browser proves the new wrapping before it is sent, and again from the stored
  copy (opened through the root, as the next page will) before anything moves
  onto the new key. A committed rotation leaves the new key open in the tab.
- **A vault with unlockers of its own** costs **new recovery codes** (the
  browser never held the old ones), the **passphrase again** if there is one,
  and **one passkey tap per enrolled passkey**. Its recovery card offers it.

The steps are the same for both:

1. `vault_client_rotate_begin` stores the new public key and its wrappings as
   generation N+1, **pending**. The key in use and all its unlockers keep
   working; changing its unlockers is refused meanwhile. It needs a recent
   step-up; the browser asks first with `dry_run`, before collecting any
   passkey tap or the passphrase.
2. The batch moves every sealed DEK onto the new key: rows of the models a
   consumer registered through `vault_client_reseal_rows` (only rows still on
   generation N) and `vault_row_reseal` (key column and generation only, the
   caller's own rows, the blob's scope must be the row's), then each consumer's
   `JoinerySealed.onReseal(scope, fn)` hook for keys kept elsewhere.
3. `vault_client_rotate_commit` — refused while any registered row is left on
   generation N — retires generation N's wrappings, makes the pending key the
   key, and takes the scope off every linked device (`sde_vault_scopes`). Any
   key a hook skipped is named in the result.

Both `vault_client_rotate_begin` and `vault_client_rotate_commit` carry the old
key's **vault proof** (§ Fortress facts above): the key in use approves the new
one, and then the switch to it.

What gets re-sealed is declared. A plugin lists entries in `plugin.json`:

```json
"vault_client_reseal": [
  { "scope": "acme_notes", "class": "AcmeNote" },
  { "scope": "passwords", "script": "plugins/vault/assets/js/vault-reseal.js" }
]
```

a model whose rows the browser walks, or a script for keys kept elsewhere, and
names the scope in `"client_reseals"` in its `vaultConsumer` block. A core
consumer registers the same in code (`VaultUnlock::clientReseal()`). A
hook script registers `JoinerySealed.onReseal(scope, async ctx => …)`, receiving
`{oldSession, newSession, newPublicKey, progress, skip}`; it must be safe to run
twice (a key the new session opens was moved already), and a key neither
session opens — unreadable before the rotation too — is left and reported with
`ctx.skip()` rather than holding the rotation back. Drive re-seals its `FileKeyGrant` rows through `drive_key_grants_reseal`
(the member's own grants only, only while a rotation is pending); the password
manager its store key through `vault/keyring_replace` (accepted only while a
rotation is pending; `keyring_save` stays create-only).

A consumer that publishes a scope's sealing key somewhere else hears it
through a `contracts.vault_client_rotation` entry (`scope`, `class`, `method`;
the method takes `int $user_id, string $phase`), called with `'create'` when the vault is set up and `'begin'` and
`'commit'` as a rotation stores each step; a listener that throws is logged and
changes nothing. The mailbox uses it to push the relay routing map for `mail`,
so a new Fortress mailbox's relay seals to the browser's key from the start.

A consumer whose published key something may still be sealing to can hold the
commit back: a `contracts.vault_client_rotation_commit` entry names a method
(`int $user_id`, returning `?string`) that returns null to allow it, or the
sentence the person sees; a guard that throws, or cannot be read, refuses. The commit asks every guard before it retires anything.
The mailbox's guard waits until the relay has accepted the map that names the
new key and a pull has since read the relay's whole listing, so no mail sealed
to the old key is still on the relay when that key retires.

**While a rotation is pending, new material seals to the pending key**
(`UserEncryptionVault::sealingPublicKey()`): the server sealer, the keys
`drive_public_keys` hands out, and `JoinerySealed.seal()` all use it, and a
browser write names the key it sealed to (`acceptBrowserSealed(..., $public_key)`)
so the row is stamped with that key's generation. Nothing sealed during the
rotation is left on the key the commit retires.

The one rotation an operator may discard is a through-root one whose stored
wrapping failed the browser's proof: the browser moved nothing onto that key,
so once no row carries the pending generation, clearing the vault's
`uev_pending_public_key` and `uev_pending_key_generation` and soft-deleting the
pending generation's wrappings returns it to the key in use.

A rotation that stops part way is **finished, never discarded**: what it moved
opens only with the new key, and keys a consumer's hook moved (Drive's grants,
the password store key) carry no generation the server could count, so there is
no telling "nothing moved" from "everything moved". The card then says that
what moved will not open until the rotation is finished and offers "Finish
rotating", which unlocks both keys (the new one with the unlockers it was given,
or through the root) and runs the batch again — everything in it resumes. A new begin is refused
while one is pending. The status payload lists the key in use's wrappings in
`wrappings` and the pending ones apart in `pending_wrappings`.

### Handing a vault to a device

The device-link page (`/profile/devices/link`) offers a checkbox for each
browser-held vault the user has set up that the device uses: Drive's
(`enable_vault`, its key in `sealed_vault_key`, the field the shipped sync
client reads) and one per other scope (its key in `sealed_vault_keys`,
`{scope: blob}`). The boxes show once the code says what is asking. A link the
device opened itself, with no purpose, is the Drive app on a computer, and it
uses Drive's key alone; an app already signed in (below) can take any content
vault. `DeviceLink::vault_scopes_it_takes()` is the list, `drive_device_link_info`
returns it as `vault_scopes`, and approval refuses a key for any vault not on it.
The computer's API key opens Drive alone too
([API § A linked computer's key](api.md#a-linked-computers-key)), so it cannot
start a second link for another vault. The person gets a mail when a computer is
linked and when an app is handed a vault's key.
Each chosen vault is
unlocked and its secret sealed to the device's public key in the browser
(`session.sealSecretKeyTo()`), one unlock per vault. The device collects both
fields once on its claim, and `sde_vault_scopes` records what it holds.

The page is open to a user when there is something to hand a device: Drive is
on, or they hold a client-custody content vault (`DeviceLink::
linking_available()`).

**A device that is already signed in** (a phone app, holding the session key
`auth/login` gave it) does not run the credential half of the ceremony. It
calls `device_key_enroll` with `{device_pubkey, platform, device_name}`, which
opens a link **bound** to the caller (`dlk_bound`, `dlk_usr_user_id` and
`dlk_apk_api_key_id` set at begin) and answers the same `{link_code,
verify_url, poll_token, expires_time}` as `auth/device_link`. On the page, a
bound link is visible to, and approvable and deniable by, its own user only.
Approval mints nothing: it creates or updates the `SyncDevice` row for the
calling key (platform `ios` or `android`) with the device key and the handed
scopes — keeping the scopes it already held when the device key is the same —
and requires at least one vault. The poll returns `{status: 'approved',
device_id, sealed_vault_keys}` once and no credential; a second poll is 409.
Re-enrolling after a rotation or a recovery-code use re-uses the row.

A native client learns a scope's public key and key generation — and so
notices a rotation — from `vault_client_probe` (any registered client scope,
session-key reachable, no unlock material). The probe also answers
`pending_public_key` (a rotation in progress) and `held_by_this_device`
(whether the calling key's device row still lists the scope), and
`device_linked` (whether the calling key has a device row at all — false before
the first handover and after an unlink). A rotation or a
recovery-code use takes the scope off every device
(`VaultClientRotation::forgetScopeOnDevices`, `VaultClientCustody::
forgetDevices`), so a device learns from the probe that the secret it holds is
retired, wipes it, and enrolls again. A call from a device stamps it seen.

Revoking a session key (sign-out, the Security page, a password change)
soft-deletes the device row that owns it: a device is the identity of its key,
and a revoked one can reach nothing.
