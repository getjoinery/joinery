<?php
/** @joinery-test
 * name: vault_key_writers
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/**, maintenance_scripts/**]
 */
/**
 * The proof gate (FortressGate) trusts "the row's seal checks" to mean "the
 * owner's vault key is the key the seal names" (specs/fortress_new_material_anchors.md
 * E19). A seal is rebuilt from the owner's current key, and a vault key change
 * re-seals every fact naming it, so that holds only while every way a vault's
 * key changes is itself proven or held by the server:
 *   - VaultClientCustody::createVault() (a content vault: the root's proof)
 *     and the rotation's commit (the vault's own proof);
 *   - VaultCeremonies setup and rotation (server-held vaults: no Fortress
 *     fact names them);
 *   - deletes of orphans whose user is already gone, and the dev fixture.
 *
 * This test lists every line outside the tests that writes uev_public_key or
 * deletes a vault row, and fails on any line not below. A new one must be
 * proven, or shown to need no proof, before it is added here and to E19.
 *
 * Run: php tests/run.php safe --filter=vault_key_writers
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$repo = dirname(PathHelper::getIncludePath(''));
$pattern = "/set\\(\\s*'uev_public_key'|(SET|,)\\s*uev_public_key\\s*=|INSERT INTO uev_user_encryption_vaults|DELETE FROM uev_user_encryption_vaults/";

/** file (repo-relative) => how many such lines it may hold */
$allowed = array(
	'public_html/includes/VaultCeremonies.php'            => 3,   // server-held setup (empty, then the key) and rotation
	'public_html/includes/VaultClientCustody.php'         => 2,   // createVault() (root proof) and commit() (the vault's proof)
	'public_html/migrations/cleanup_orphaned_fk_rows.php' => 1,   // vaults of users already deleted
	'maintenance_scripts/dev_tools/walk_fixture.php'      => 2,   // the dev walk fixture, never on a site
);

$found = array();
$files = new AppendIterator();
foreach (array('public_html', 'maintenance_scripts') as $top) {
	$files->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/' . $top, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD));
}
foreach ($files as $file) {
	$path = (string)$file;
	if (substr($path, -4) !== '.php') {
		continue;
	}
	$rel = substr($path, strlen($repo) + 1);
	if (!preg_match('#^(public_html|maintenance_scripts)/#', $rel)
			|| preg_match('#(^|/)(tests|specs|vendor|node_modules|theme-sources|\.claude)/#', $rel)) {
		continue;
	}
	$src = @file_get_contents($path);
	if ($src === false || (strpos($src, 'uev_public_key') === false && strpos($src, 'uev_user_encryption_vaults') === false)) {
		continue;
	}
	foreach (explode("\n", $src) as $n => $line) {
		if (preg_match($pattern, $line)) {
			$found[$rel][] = ($n + 1) . ': ' . trim($line);
		}
	}
}

section('Every line that writes a vault key or deletes a vault row is one E19 names');

foreach ($found as $rel => $lines) {
	$may = $allowed[$rel] ?? 0;
	check(count($lines) <= $may, $rel . ' writes a vault key or deletes a vault row ' . count($lines) . ' time(s); E19 allows ' . $may,
		implode(' | ', $lines));
}
foreach ($allowed as $rel => $may) {
	check(isset($found[$rel]), $rel . ' is still found (the scan still sees it)');
}

harness_finish();
