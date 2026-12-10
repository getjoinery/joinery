<?php
/**
 * MailIdentityGuard - the core, crypto-agnostic entry point for protected
 * sending identities (specs/mailbox_outbound_send_protection.md).
 *
 * Core send code (EmailSender, SmtpProvider) must never name a mailbox symbol
 * directly — the same discipline as File::resolve_decrypt_hook(). Instead the
 * one plugin that holds protected identities declares two public static
 * methods in its plugin.json (contract mail_identity, one holder):
 *
 *   "contracts": { "mail_identity": [
 *       { "class": "MailboxDkimSigner", "protected_domain": "isProtected", "dkim_signer": "resolveFor" } ] }
 *
 *   - protected_domain — "is this From-domain a protected sending identity?"
 *     — read by EmailSender's ambient-send guard;
 *   - dkim_signer — "give me the in-app DKIM signer for this From-domain" —
 *     read by SmtpProvider's compose-time signing hook.
 *
 * With no active plugin declaring it, isProtectedDomain() is always false and
 * resolveDkimSigner() always null, so core send behavior is unchanged on a
 * deployment without the mailbox plugin. Where a plugin declares it and that
 * cannot be read or called, both throw: "could not ask" is never "not
 * protected". The register calls name the two in code (a test's stand-in).
 *
 * @version 1.1 - the two hooks are declared in plugin.json (contract mail_identity); could-not-ask throws
 * @version 1.0
 */

class MailIdentityGuard {

	/** @var callable|null fn(string $domain): bool */
	private static $protected_check = null;

	/** @var callable|null fn(string $domain): ?array — may throw VaultLockedException */
	private static $dkim_signer = null;

	/**
	 * Name the "is this domain a protected sending identity" predicate in
	 * code (a test's stand-in).
	 */
	public static function registerProtectedDomainCheck(callable $fn): void {
		self::$protected_check = $fn;
	}

	/**
	 * Name the DKIM signer resolver in code (a test's stand-in). The resolver returns an array
	 * ['domain','selector','private_string'] for a protected, in-window domain,
	 * null for a non-protected domain, and throws VaultLockedException for a
	 * protected domain with no open unlock window.
	 */
	public static function registerDkimSigner(callable $fn): void {
		self::$dkim_signer = $fn;
	}

	/** Lowercased domain part of an email address, or '' when there is none. */
	public static function domainOf(string $address): string {
		$at = strrpos($address, '@');
		return $at === false ? '' : strtolower(trim(substr($address, $at + 1)));
	}

	/**
	 * True when $domain is a protected sending identity.
	 *
	 * @throws RuntimeException when a plugin declares the check and it cannot be read or called
	 */
	public static function isProtectedDomain(string $domain): bool {
		if ($domain === '') {
			return false;
		}
		$check = self::$protected_check ?? self::declared('protected_domain');
		if ($check === null) {
			return false;
		}
		return (bool) call_user_func($check, $domain);
	}

	/**
	 * The declared method for one of the two hooks, or null when no active
	 * plugin declares the contract.
	 *
	 * @throws RuntimeException when one does and it cannot be read or called
	 */
	private static function declared(string $field): ?callable {
		$entry = PluginContracts::sole('mail_identity');
		return $entry === null ? null : PluginContracts::requireCallable($entry, $field);
	}

	/**
	 * The in-app DKIM signer for $domain, or null when the domain is not a
	 * protected identity (rspamd signs those, or they are unsigned). Throws
	 * VaultLockedException when the domain is protected but no unlock window is
	 * open — the compose path turns that into the locked-state unlock prompt.
	 *
	 * @return array{domain:string,selector:string,private_string:string}|null
	 */
	public static function resolveDkimSigner(string $domain): ?array {
		if ($domain === '') {
			return null;
		}
		$signer = self::$dkim_signer ?? self::declared('dkim_signer');
		if ($signer === null) {
			return null;
		}
		return call_user_func($signer, $domain);
	}
}
