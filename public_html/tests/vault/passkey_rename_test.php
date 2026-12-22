<?php
/** @joinery-test
 * name: passkey_rename
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/user_encryption_wrappings_class.php, public_html/includes/PasskeyService.php, public_html/includes/VaultCeremonies.php, public_html/includes/VaultClientCustody.php, public_html/logic/vault_status_logic.php, public_html/assets/js/profile-security.js]
 */
/**
 * PURPOSE: a passkey has one name. Renaming it renames it wherever the vault
 * names its unlockers: the vault status, the browser's view of a vault it holds
 * the key of, and the passkeys a rotation asks to be added again (finished at
 * once, or completed later). A name longer than its column is cut, not refused.
 *
 * Run:  php tests/run.php db --filter=passkey_rename
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(__DIR__ . '/../lib/vault_fixtures.php');
if (!vault_ensure_session()) {
	harness_skip('passkey rename suite', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('passkeys_enabled', '1');

$fx = vault_fixture_vault('Rename');
$user = $fx['user'];
$vault_id = (int)$fx['vault']->key;
SessionControl::get_instance()->store_session_variables($user);
$service = new PasskeyService();

// A second passkey that opens the vault. Its wrapping is never opened here.
$second = vault_fixture_passkey((int)$user->key, 'Old name');
$row = UserEncryptionWrapping::reserve($vault_id, UserEncryptionWrapping::TYPE_PASSKEY, (int)$second->key, 'Old name');
$row->storeWrapped('fixture');
$row = function () use ($row) { return new UserEncryptionWrapping((int)$row->key, TRUE); };

section('The name shown for an unlocker');
check($row()->display_label() === 'Old name', 'a passkey unlocker shows the passkey\'s name');
$service->rename((int)$second->key, $user, 'New name');
check($row()->display_label() === 'New name' && $row()->get('uew_label') === 'Old name', 'and its new name once renamed');

$labels = function (array $wrappings): array { return array_values(array_filter(array_map(function ($w) { return $w['unlocker_type'] === 'passkey' ? $w['label'] : null; }, $wrappings))); };
$status = harness_call_logic('logic/vault_status_logic.php', 'vault_status_logic', array(), 'POST');
check(in_array('New name', $labels($status->data['wrappings'] ?? array()), true) && !in_array('Old name', $labels($status->data['wrappings'] ?? array()), true),
	'the vault status lists the new name', json_encode($labels($status->data['wrappings'] ?? array())));

$others = array_filter(vault_live_wrappings($vault_id), function ($w) { return $w->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_RECOVERY; });
check($others && count(array_filter($others, function ($w) { return $w->display_label() !== $w->get('uew_label'); })) === 0, 'a recovery code\'s label is its own');

$root = UserEncryptionVault::loadForUser((int)$user->key, VaultScopes::ROOT_SCOPE);
$root_row = UserEncryptionWrapping::reserve((int)$root->key, UserEncryptionWrapping::TYPE_PASSKEY, (int)$second->key, 'Old name');
$root_row->storeWrapped('fixture');
$payload = VaultClientCustody::statusPayload((int)$user->key, VaultScopes::ROOT_SCOPE);
check(in_array('New name', $labels($payload['wrappings']), true) && !in_array('Old name', $labels($payload['wrappings']), true),
	'and so does the browser\'s view of a vault it holds the key of', json_encode($labels($payload['wrappings'])));

section('The passkeys a rotation asks to be added again');
$fail = true;
VaultUnlock::onReseal(function () use (&$fail) { if ($fail) { throw new RuntimeException('synthetic consumer failure'); } });
$rotate = function () use ($fx, $user, $vault_id) {
	SealedEgressGuard::reset();
	$set = vault_fixture_code_set($fx['root_salt'], 10);
	return (new VaultCeremonies())->rotate($user, new UserEncryptionVault($vault_id, TRUE), (int)$fx['passkey']->key, 'label', $fx['kek'], '',
		$set['set'], array('recovery' => vault_fixture_root_recovery($fx['root_salt'], $set, $fx['root_secret'])), false);
};
$dropped = function (array $r): array { return array_map(function ($p) { return $p['label']; }, $r['dropped_passkeys']); };
try { $rotate(); check(false, 'the first rotation stops part way'); } catch (Exception $e) { check(true, 'the first rotation stops part way'); }
$fail = false;
$r = $rotate();
check($r['completed_pending'] === true && $dropped($r) === array('New name'), 'one completed later names it by its new name', json_encode($r['dropped_passkeys']));
$again = UserEncryptionWrapping::reserve($vault_id, UserEncryptionWrapping::TYPE_PASSKEY, (int)$second->key, 'Old name');
$again->storeWrapped('fixture');
$r = $rotate();
check($r['completed_pending'] === false && $dropped($r) === array('New name'), 'and so does one finished at once', json_encode($r['dropped_passkeys']));

section('Names that do not fit, and names that are missing');
$service->rename((int)$second->key, $user, str_repeat('é', 300));
$stored = (new Passkey((int)$second->key, TRUE))->get('pkc_label');
check($stored === str_repeat('é', 255), 'a 300-letter name is cut to the 255 its column holds', (string)mb_strlen((string)$stored));
$nameless = new Passkey((int)$second->key, TRUE);
$nameless->set('pkc_label', null);
$nameless->save();
check($again->display_label() === 'Old name', 'a passkey with no name falls back to the label the unlocker was made with');

section('The page');
$js = (string)file_get_contents(PathHelper::getIncludePath('assets/js/profile-security.js'));
check(preg_match("/addEventListener\\('joinery:passkey-renamed', function \\(\\) \\{(.*?)\\n    \\}\\);/s", $js, $m) === 1
	&& strpos($m[1], 'renderWrappings(') !== false && strpos($m[1], 'refresh(') === false,
	'a rename redraws the unlocker table alone, so recovery codes on screen stay');

harness_finish();
