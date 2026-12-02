<?php
/**
 * What a person reads before choosing a passphrase over a passkey for their
 * encryption key: what a passphrase costs, and the passkeys that can hold a
 * key, so the choice is made knowing the better route. The caller puts its own
 * "Use a passphrase instead of a passkey" button right after it: the setup
 * wizard's encryption step (includes/setup_steps/encryption_key.php) and the
 * security page (views/profile/security.php), which reveals it when a passkey
 * fails to derive a key.
 *
 * The list is of passkeys that can derive a key (the WebAuthn PRF extension),
 * as known in 2026. It is guidance only: whether a passkey can is proved by
 * trying, never by this list (docs/sealed_vault.md § When a passkey cannot
 * hold the key).
 *
 * @version 1.1 - Proton Pass can; Windows Hello since its February 2026 update
 * @version 1.0
 */
?>
<div class="jy-callout jy-callout-warning">
	<div class="jy-callout-title">Your passkeys can't hold an encryption key</div>
	<p>They can sign you in, but the device or app they live in can't lock your private data with them. You can use a passphrase instead, but:</p>
	<ul>
		<li><strong>It's less secure.</strong> A passphrase can be guessed or phished. Anyone with a copy of the site's database could keep guessing until one works.</li>
		<li><strong>No Fortress features.</strong> Fortress mailboxes, Fortress folders and the password manager need a passkey.</li>
	</ul>
</div>
<div class="jy-mt-2">
	<p><strong>These passkeys can hold a key.</strong> Add one under Passkeys on your security page, and set up your encryption key with it:</p>
	<ul>
		<li>An iPhone or iPad on iOS 18.4 or later, or a Mac on macOS 15 or later, with the passkey saved in Apple Passwords (iCloud Keychain).</li>
		<li>An Android phone, or Chrome on any computer, with the passkey saved in Google Password Manager.</li>
		<li>1Password or Proton Pass.</li>
		<li>A FIDO2 security key such as a YubiKey 5 (not through Safari on an iPhone or iPad).</li>
		<li>Windows 11 with Windows Hello, updated since February 2026 (not passkeys saved in Microsoft Password Manager).</li>
		<li>Your phone from this computer: when the browser asks for a passkey, choose to use a phone or tablet and scan the code. This works on a computer whose own passkeys can't, such as Linux or Windows 10.</li>
	</ul>
	<p class="jy-muted">These usually can't: Windows 10, iPhones before iOS 18.4, older security keys, and some password managers (Bitwarden, Dashlane, KeePassXC). Use an up-to-date browser either way.</p>
</div>
