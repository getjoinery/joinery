<?php
/** @joinery-test
 * name: test_user_deletes
 * tier: safe
 * env: any
 * needs: []
 * parallel: true
 * covers: [public_html/tests/**, public_html/plugins/**_test.php, public_html/plugins/**_fixture.php]
 */
/**
 * Tests delete the users they made through the model (harness_delete_users(),
 * or a registered User), never with a raw DELETE FROM usr_users: a raw delete
 * skips the deletion rules, leaves the rows the user owned (API keys, devices,
 * paired computers), and referential_integrity then fails on whichever suite
 * runs next.
 *
 * The files listed below delete a user raw on purpose, to prove what the
 * database itself does with one; nothing else may.
 *
 * Run: php tests/unit/test_user_deletes_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getRootDir();
$allowed = array(
	// The database refuses the delete while a fortress anchor names the user.
	'tests/vault/fortress_anchor_drive_test.php',
	// The database's own cascade removes the person's addresses.
	'plugins/mailbox/tests/inbound_personal_address_test.php',
);

section('No test deletes a user with raw SQL');

$files = array_merge(
	glob($root . '/tests/{*,*/*,*/*/*,*/*/*/*}.php', GLOB_BRACE) ?: array(),
	glob($root . '/plugins/*/tests/{*,*/*,*/*/*}.php', GLOB_BRACE) ?: array()
);
$offenders = array();
$seen_allowed = array();
foreach ($files as $f) {
	$rel = substr($f, strlen($root) + 1);
	if ($rel === 'tests/unit/test_user_deletes_test.php') continue;
	$src = (string)file_get_contents($f);
	if (!preg_match_all('/DELETE\s+FROM\s+usr_users\b/i', $src, $m, PREG_OFFSET_CAPTURE)) continue;
	if (in_array($rel, $allowed, true)) { $seen_allowed[] = $rel; continue; }
	foreach ($m[0] as $hit) {
		$offenders[] = $rel . ':' . (substr_count(substr($src, 0, $hit[1]), "\n") + 1);
	}
}
check(count($files) > 100, 'the test files are found (' . count($files) . ')');
check($offenders === array(), 'every user a test deletes goes through the model (harness_delete_users())', implode("\n", $offenders));
check(count(array_unique($seen_allowed)) === count($allowed), 'each file allowed a raw delete still has one (else take it off the list)',
	implode(', ', array_diff($allowed, $seen_allowed)));

harness_finish();
