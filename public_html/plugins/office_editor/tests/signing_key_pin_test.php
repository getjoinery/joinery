<?php
/** @joinery-test
 * name: office_editor_signing_key_pin
 * tier: safe
 * env: any
 * needs: []
 * timeout: 30
 * covers: [public_html/plugins/office_editor/provisioning/install_office_editor.sh]
 */

/**
 * Root trusts the editor's apt repository through one keyring. The installer
 * accepts that keyring only when it holds exactly the pinned key, both when it
 * downloads it and when it is already in place (specs/no_plugin_root.md B2).
 * Pinned here by running the installer's own check against keyrings built in
 * a scratch directory: Ubuntu's archive key (another key), the two together
 * (more than one), and a file that is no keyring at all. When this machine has
 * the real keyring, it must pass.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$installer = PathHelper::getIncludePath('plugins/office_editor/provisioning/install_office_editor.sh');
$src = (string)file_get_contents($installer);

section('the installer checks the key before trusting it');
check((bool)preg_match('/^KEY_FPR="([0-9A-F]{40})"$/m', $src, $m), 'a 40-hex fingerprint is pinned');
$download_at = strpos($src, 'collaboraonline-release-keyring.gpg -o "${KEYRING}.new"');
$check_new_at = strpos($src, 'keyring_is_pinned "${KEYRING}.new"');
$check_live_at = strpos($src, 'keyring_is_pinned "${KEYRING}" \\');
$apt_at = strpos($src, 'apt-get update');
check($download_at !== false && $check_new_at > $download_at, 'a downloaded keyring is checked before it is moved into place');
check($check_live_at !== false && $apt_at !== false && $check_live_at < $apt_at, 'the keyring in place is checked before apt reads the repository');

section('the check, run against keyrings');
$has_gpg = trim((string)shell_exec('command -v gpg 2>/dev/null')) !== '';
$ubuntu = '/usr/share/keyrings/ubuntu-archive-keyring.gpg';
if (!$has_gpg || !is_file($ubuntu)) {
	check(true, 'skipped: this machine has no gpg or no Ubuntu archive keyring to build fixtures from');
	harness_finish();
}
preg_match('/^KEY_FPR=.*?^}$/ms', $src, $fn);
check(!empty($fn[0]), 'the check function is found');
$dir = harness_scratch_dir('office_editor_key_pin');
file_put_contents($dir . '/check.sh', $fn[0] . "\nkeyring_is_pinned \"\$1\" && echo pinned || echo refused\n");
$run = function ($file) use ($dir) {
	return trim((string)shell_exec('bash ' . escapeshellarg($dir . '/check.sh') . ' ' . escapeshellarg($file) . ' 2>&1'));
};
file_put_contents($dir . '/junk.gpg', "not a key\n");
check($run($ubuntu) === 'refused', 'another key is refused');
check($run($dir . '/junk.gpg') === 'refused', 'a file that is no keyring is refused');
$real = '/usr/share/keyrings/collaboraonline-release-keyring.gpg';
if (is_file($real)) {
	check($run($real) === 'pinned', 'the real keyring on this machine passes');
	file_put_contents($dir . '/two.gpg', file_get_contents($real) . file_get_contents($ubuntu));
	check($run($dir . '/two.gpg') === 'refused', 'the pinned key beside another is refused');
}

harness_finish();
