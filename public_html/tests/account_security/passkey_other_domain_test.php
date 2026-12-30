<?php
/** @joinery-test
 * name: passkey_other_domain
 * tier: test-db
 * env: any
 * needs: []
 * covers: [public_html/data/passkey_credentials_class.php, public_html/includes/VaultUnlock.php, public_html/includes/AdminSecondFactorNotice.php, public_html/includes/PasskeyService.php]
 */
/**
 * A passkey belongs to the domain it was made on (pkc_rp_id). Once the site
 * has moved to another domain it can never sign in or unlock anything here,
 * so it does not count: not as a second factor, not as a vault unlocker for
 * the unlocker floor, not in the admin second-factor notice. It is still
 * listed (PasskeyService::listCredentials) so its owner can remove it, and
 * removing it is never refused.
 *
 * Run: php tests/run.php test-db --filter=passkey_other_domain
 *
 * @version 1.2 - the domain-move gate (owner Q1 b)
 * @version 1.1 - the domain comes from webDir in lower case, never the Host header (reviewer2 B1, B2)
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/../lib/vault_fixtures.php');

$suffix = substr(md5((string)microtime(true)), 0, 6);
$passkeys_on = (bool)Globalvars::get_instance()->get_setting('passkeys_enabled');
$session = SessionControl::get_instance();

// A vault opened by one passkey, with only 2 recovery codes left unused:
// below the floor's 3, so that passkey is the vault's last working unlocker.
$fx = vault_fixture_vault('od' . $suffix);
$user = $fx['user'];
$pk = $fx['passkey'];
$vault_id = (int)$fx['vault']->key;
DbConnector::get_instance()->get_db_link()->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = TRUE
	WHERE uew_user_encryption_wrapping_id IN (SELECT uew_user_encryption_wrapping_id FROM uew_user_encryption_wrappings
		WHERE uew_unlocker_type = 'recovery' AND uew_delete_time IS NULL AND uew_uev_user_encryption_vault_id IN
			(SELECT uev_user_encryption_vault_id FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ?)
		ORDER BY uew_user_encryption_wrapping_id OFFSET 2)")->execute(array((int)$user->key));

section('Made for this domain: it counts');
check($pk->works_here(), 'a passkey with no domain recorded, or this one, works here');
check(count(new MultiPasskey(array('user_id' => (int)$user->key))) === 1, 'the collection returns it');
if ($passkeys_on) {
	check($session->user_has_second_factor($user), 'it is the account\'s second factor');
}
$vetoed = false;
try { VaultUnlock::assertRevocationSafe((int)$user->key, (int)$pk->key); } catch (PasskeyRevocationVetoException $e) { $vetoed = true; }
check($vetoed, 'removing it is refused: it is the vault\'s last unlocker and fewer than 3 codes remain');

section('Made for a domain the site has moved off: it counts nowhere');
$pk->set('pkc_rp_id', 'old-domain-' . $suffix . '.example');
$pk->save();
$pk = new Passkey((int)$pk->key, TRUE);
check(!$pk->works_here(), 'works_here() says no');
check(count(new MultiPasskey(array('user_id' => (int)$user->key))) === 0, 'the collection leaves it out by default');
check(count(new MultiPasskey(array('user_id' => (int)$user->key, 'any_domain' => true))) === 1, 'any_domain still returns it');
check(count((new PasskeyService())->listCredentials($user)) === 1, 'listCredentials() lists it, so its owner can remove it');
check(($pk->export_as_array()['works_here'] ?? null) === false, 'the API row says works_here false');
if ($passkeys_on) {
	check(!$session->user_has_second_factor($user), 'it is no second factor: the account signs in with its password');
}
$floor_refused = false;
try { VaultUnlock::assertWrappingDeleteSafe($vault_id); } catch (RuntimeException $e) { $floor_refused = true; }
check($floor_refused, 'the floor does not count it as an unlocker');
$vetoed = false;
try { VaultUnlock::assertRevocationSafe((int)$user->key, (int)$pk->key); } catch (PasskeyRevocationVetoException $e) { $vetoed = true; }
check(!$vetoed, 'removing it is never refused: it unlocks nothing');
$counts = (new ReflectionMethod('RecoveryReadiness', 'wrappingCounts'))->invoke(null, $vault_id);
check($counts['passkey'] === 0, 'the recovery readiness page does not count it as a way in (got ' . $counts['passkey'] . ')');
$label = (string)$user->get('usr_email');
$named = false;
foreach (RecoveryReadiness::vaultAggregate(0, 5000) as $row) {
	if ($row['email'] === $label && strpos($row['issues'], 'no passkey') !== false) { $named = true; }
}
check($named, 'and its list of vaults at risk names this one as having no passkey');

section('The admin second-factor notice');
$admin = make_user_row('odadmin' . $suffix, 5);
$apk = vault_fixture_passkey((int)$admin->key, 'Admin old passkey');
$listed = function () use ($admin): bool {
	foreach (AdminSecondFactorNotice::adminsWithoutSecondFactor() as $row) {
		if ($row['id'] === (int)$admin->key) {
			return true;
		}
	}
	return false;
};
if ($passkeys_on) {
	check(!$listed(), 'an admin with a passkey made here holds a second factor');
	$apk->set('pkc_rp_id', 'old-domain-' . $suffix . '.example');
	$apk->save();
	check($listed(), 'an admin whose only passkey was made for another domain is named as holding none');
	$apk->set('pkc_rp_id', Passkey::current_rp_id());
	$apk->set('pkc_delete_time', gmdate('Y-m-d H:i:s'));
	$apk->save();
	check($listed(), 'nor does a revoked passkey count');
} else {
	check($listed(), 'passkeys are off on this site: only an authenticator app counts');
}

section('The domain-move gate: no working factor left, so a new one is enrolled first');
if ($passkeys_on) {
	$moved = make_user_row('odmoved' . $suffix, 5);
	$mpk = vault_fixture_passkey((int)$moved->key, 'Moved passkey');
	$saved_session = $_SESSION;
	$_SESSION['usr_user_id'] = (int)$moved->key;
	$_SESSION['loggedin'] = true;
	check(!$session->must_reenroll_after_domain_move(), 'a passkey made here: no gate');
	$mpk->set('pkc_rp_id', 'old-domain-' . $suffix . '.example');
	$mpk->save();
	check($session->must_reenroll_after_domain_move(), 'only a passkey of another domain and no authenticator app: gated (an admin with no vault too)');
	$target = (string)$session->navigation_gate_target('/admin/admin_users');
	check(strpos($target, '/profile/security') === 0 && strpos(urldecode($target), 'moved to a new address') !== false,
		'a page sends them to the security page, saying why: ' . $target);
	check(strpos(urldecode((string)$session->navigation_gate_target('/profile/security')), 'moved to a new address') === false,
		'the security page itself is not gated, so a factor can be added there');
	require_once(PathHelper::getIncludePath('logic/passkey_register_options_logic.php'));
	$moved->set('usr_password', User::GeneratePassword('Moved_1234'));
	$moved->save();
	if (session_id() === '') {
		$held = $_SESSION;
		@session_start();
		$_SESSION = $held;
	}
	$sid = session_id();
	harness_defer(function () use ($sid) {
		DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ?')->execute(array($sid));
	});
	$_SESSION['permission'] = 5;
	$r = passkey_register_options_logic(array('current_password' => 'Moved_1234'));
	check(empty($r->data['second_factor_required']) && !empty($r->data['options']),
		'adding a new one takes the password: the old one is not asked for, it could never answer', json_encode(array($r->error, array_keys((array)$r->data))));
	$moved->enable_totp('JBSWY3DPEHPK3PXP');
	$moved->load();
	check(!$session->must_reenroll_after_domain_move(), 'adding an authenticator app clears the gate at once');
	$_SESSION = $saved_session;
} else {
	check(!$session->must_reenroll_after_domain_move(), 'passkeys are off on this site: no domain-move gate');
}

section('The domain is the webDir setting, in lower case, never the request');
$_SERVER['HTTP_HOST'] = 'forged-' . $suffix . '.example';
check(Passkey::current_rp_id() !== 'forged-' . $suffix . '.example', 'a request\'s Host header does not decide which passkeys count');
harness_set_setting_mem('webDir', 'https://Mixed-Case-' . $suffix . '.Example/');
check(Passkey::current_rp_id() === 'mixed-case-' . $suffix . '.example', 'a webDir with capitals is read in lower case');
check(strtolower((string)parse_url(LibraryFunctions::get_absolute_url(), PHP_URL_HOST)) === Passkey::current_rp_id(),
	'what registration stamps (the ceremony host, lower-cased) is the domain the filter asks for');
$mixed = vault_fixture_passkey((int)$user->key, 'Mixed case passkey');
$mixed->set('pkc_rp_id', strtolower((string)parse_url(LibraryFunctions::get_absolute_url(), PHP_URL_HOST)));
$mixed->save();
$mixed = new Passkey((int)$mixed->key, TRUE);
$found = false;
foreach (new MultiPasskey(array('user_id' => (int)$user->key)) as $row) {
	if ((int)$row->key === (int)$mixed->key) { $found = true; }
}
check($mixed->works_here() && $found, 'a passkey made on a mixed-case domain counts there');

harness_finish();
