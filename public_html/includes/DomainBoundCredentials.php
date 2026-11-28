<?php
/**
 * DomainBoundCredentials - what stops working on this site if its domain changes.
 *
 * A passkey belongs to the domain it was made on (PasskeyService's relying
 * party is the site's host), so after a domain change every passkey made
 * under the old name is neither offered by the browser nor accepted by the
 * site: passkey sign-in, step-up, and every sealed-vault unlock wrapped from
 * a passkey's PRF output stop. manage_domain.sh asks this before it moves a
 * site (maintenance_scripts/sysadmin_tools/domain_bound_credentials.php) and
 * stops unless the operator confirms. Every remedy it names is one to take
 * BEFORE the move, while the passkeys still work.
 *
 * Only passkeys made for the current domain are counted (Passkey::works_here()):
 * one left behind by an earlier move already does not work here.
 *
 * Counts only: never a user id, a name or a credential. Machine accounts,
 * which never sign in on the web, are left out.
 *
 * @version 1.2 - counts only passkeys made for the current domain (pkc_rp_id)
 * @version 1.1 - the sign-in counts follow when the second step is asked (cadence, passkeys_enabled);
 *   the people an administrator could not help after the move (the unlocker floor refuses removing
 *   their last passkey) are counted apart; vault counts are per vault and per current key generation;
 *   remedies are steps to take before the move
 * @version 1.0
 */
class DomainBoundCredentials {

	/** VaultUnlock::assertWrappingDeleteSafe()'s floor: with no passkey left, this many unused codes. */
	const FLOOR_RECOVERY_CODES = 3;

	/**
	 * The counts, for the site's own database:
	 *   passkeys              live passkeys of live people
	 *   passkey_users         people holding one
	 *   signin_blocked_users  of them, those asked a second step at every
	 *                         sign-in with no authenticator app: after the move
	 *                         they cannot sign in
	 *   signin_stuck_users    of those, the ones an administrator could not
	 *                         help after the move: a vault of theirs has fewer
	 *                         than 3 unused recovery codes, so the unlocker
	 *                         floor refuses removing their last passkey
	 *   vault_passkey_users   people with a vault a passkey unlocks
	 *   vault_lost_users      people with a vault only passkeys unlock (no
	 *                         unused recovery code, no passphrase): it cannot
	 *                         be opened after the move
	 */
	public static function count(): array {
		$db = DbConnector::get_instance()->get_db_link();
		$passkeys_on = (bool)Globalvars::get_instance()->get_setting('passkeys_enabled');

		// A person is asked a second step at sign-in when they hold one and their
		// cadence is every_login (anything but 'sensitive_only' reads as that,
		// User::two_factor_cadence()), with passkeys switched on for the site.
		$every_login = "LOWER(TRIM(COALESCE(u.usr_2fa_cadence, ''))) <> 'sensitive_only'";
		$blocked = $passkeys_on
			? "u.usr_totp_enabled_time IS NULL AND $every_login"
			: "FALSE";
		$rp_id = Passkey::current_rp_id();
		$here = "(:rp = '' OR pkc.pkc_rp_id = :rp OR pkc.pkc_rp_id IS NULL)";
		$stmt = $db->prepare("SELECT COUNT(*) AS passkeys,
				COUNT(DISTINCT u.usr_user_id) AS passkey_users,
				COUNT(DISTINCT CASE WHEN $blocked THEN u.usr_user_id END) AS signin_blocked_users,
				COUNT(DISTINCT CASE WHEN $blocked AND EXISTS (
					SELECT 1 FROM uev_user_encryption_vaults v
					WHERE v.uev_usr_user_id = u.usr_user_id
					  AND (SELECT COUNT(*) FROM uew_user_encryption_wrappings w
						WHERE w.uew_uev_user_encryption_vault_id = v.uev_user_encryption_vault_id
						  AND w.uew_delete_time IS NULL AND w.uew_unlocker_type = 'recovery'
						  AND NOT w.uew_is_used) < " . self::FLOOR_RECOVERY_CODES . "
				) THEN u.usr_user_id END) AS signin_stuck_users
			FROM pkc_passkey_credentials pkc
			JOIN usr_users u ON u.usr_user_id = pkc.pkc_usr_user_id
			WHERE pkc.pkc_delete_time IS NULL AND u.usr_delete_time IS NULL AND $here
			  AND NOT COALESCE(u.usr_is_machine, FALSE)");
		$stmt->execute(array(':rp' => $rp_id));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);

		// Per vault, its current key generation's unlocks only (the generation
		// VaultClientCustody lists; a pending rotation's wrappings open a key not
		// yet in use). Root-wrapped content scopes open from the root.
		$stmt = $db->prepare("SELECT COUNT(DISTINCT user_id) FILTER (WHERE has_passkey) AS vault_passkey_users,
				COUNT(DISTINCT user_id) FILTER (WHERE has_passkey AND NOT has_other) AS vault_lost_users
			FROM (
				SELECT v.uev_usr_user_id AS user_id,
					COALESCE(bool_or(w.uew_unlocker_type = 'passkey' AND pkc.pkc_passkey_credential_id IS NOT NULL), FALSE) AS has_passkey,
					COALESCE(bool_or((w.uew_unlocker_type = 'recovery' AND NOT w.uew_is_used)
						OR (w.uew_unlocker_type = 'passphrase' AND w.uew_wrapped_secret_key NOT IN ('', 'scrubbed'))), FALSE) AS has_other
				FROM uev_user_encryption_vaults v
				JOIN usr_users u ON u.usr_user_id = v.uev_usr_user_id AND u.usr_delete_time IS NULL
					AND NOT COALESCE(u.usr_is_machine, FALSE)
				JOIN uew_user_encryption_wrappings w ON w.uew_uev_user_encryption_vault_id = v.uev_user_encryption_vault_id
					AND w.uew_delete_time IS NULL AND w.uew_unlocker_type <> 'root'
					AND w.uew_key_generation = v.uev_key_generation
				LEFT JOIN pkc_passkey_credentials pkc ON pkc.pkc_passkey_credential_id = w.uew_pkc_passkey_credential_id
					AND pkc.pkc_delete_time IS NULL AND $here
				GROUP BY v.uev_user_encryption_vault_id, v.uev_usr_user_id
			) per_vault");
		$stmt->execute(array(':rp' => $rp_id));
		$vault = $stmt->fetch(PDO::FETCH_ASSOC);

		return array(
			'passkeys'             => (int)$row['passkeys'],
			'passkey_users'        => (int)$row['passkey_users'],
			'signin_blocked_users' => (int)$row['signin_blocked_users'],
			'signin_stuck_users'   => (int)$row['signin_stuck_users'],
			'vault_passkey_users'  => (int)$vault['vault_passkey_users'],
			'vault_lost_users'     => (int)$vault['vault_lost_users'],
		);
	}

	/** True when a domain change would stop anything these counts name. */
	public static function any(array $c): bool {
		return ($c['passkeys'] ?? 0) > 0;
	}

	/**
	 * What a domain change does to these counts, one plain sentence per line,
	 * for the operator who is about to run it, each remedy a step to take
	 * before the move. [] when nothing is affected.
	 */
	public static function describe(array $c): array {
		if (!self::any($c)) {
			return array();
		}
		// '1 person signs', '3 people sign'.
		$who = function (int $n, string $one, string $many): string {
			return $n === 1 ? '1 person ' . $one : $n . ' people ' . $many;
		};
		$n = function (string $key) use ($c): int { return (int)($c[$key] ?? 0); };
		$lines = array();
		$lines[] = $who($n('passkey_users'), 'uses', 'use') . ' a passkey here (' . $n('passkeys')
			. ($n('passkeys') === 1 ? ' passkey' : ' passkeys') . '). Passkeys belong to the domain they were made on,'
			. ' so after the move none of them works here, for signing in or for confirming it is you.'
			. ' Each person can make a new one once signed in on the new domain.';
		$blocked = $n('signin_blocked_users');
		$stuck = $n('signin_stuck_users');
		if ($blocked - $stuck > 0) {
			$lines[] = $who($blocked - $stuck, 'is', 'are') . ' asked for a second step at every sign-in with no'
				. ' authenticator app, so they cannot sign in after the move. Before it, have them set up an'
				. ' authenticator app; after it, an administrator can remove their old passkey on their user page.';
		}
		if ($stuck > 0) {
			$lines[] = $who($stuck, 'is', 'are') . ' asked for a second step at every sign-in with no authenticator'
				. ' app and fewer than ' . self::FLOOR_RECOVERY_CODES . ' unused recovery codes for their sealed data,'
				. ' so after the move they cannot sign in and an administrator cannot remove the old passkey either.'
				. ' Before the move, have them set up an authenticator app.';
		}
		if ($n('vault_passkey_users') > 0) {
			$lines[] = $who($n('vault_passkey_users'), 'unlocks', 'unlock') . ' sealed data with a passkey, and will need'
				. ' a recovery code or passphrase instead.';
		}
		if ($n('vault_lost_users') > 0) {
			$lines[] = $who($n('vault_lost_users'), 'has', 'have') . ' sealed data that only a passkey unlocks (no'
				. ' recovery code or passphrase), so it cannot be opened after the move. Before it, have them make'
				. ' recovery codes.';
		}
		return $lines;
	}
}
