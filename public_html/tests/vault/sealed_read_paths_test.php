<?php
/** @joinery-test
 * name: sealed_read_paths
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * Every read of sealed content goes through a watched door — pinned.
 *
 * The hot-turn rule (docs/sealed_vault.md § The hot-turn rule) arms in exactly
 * one place: VaultCrypto::openField(). That only protects anything if code
 * cannot quietly decrypt sealed content some other way, so this test walks the
 * whole tree and asserts that the low-level SealedBox decrypt primitives
 * (openDek / openBinary / openEdge / aeadDecrypt / aeadDecryptGcm; openEdge
 * and aeadDecryptGcm are the browser format) are
 * called from a
 * closed, named set of files:
 *
 *  - includes/SealedBox.php      — defines the primitives, uses them internally;
 *  - includes/VaultCrypto.php    — the sanctioned wrapper: openField() (arms),
 *                                  openItemDek() (unwraps KEYS, not content; the
 *                                  content open that follows arms),
 *                                  openHeldDeliveryBlob() and openBulkDelivery()
 *                                  (the non-arming content opens — a Direct
 *                                  message held in transit, base64 DEK form and
 *                                  raw bulk form respectively, opened to complete
 *                                  first-time delivery);
 *  - plugins/mailbox/includes/RelaySpoolConsumer.php
 *                                — opens relay spool envelopes with the SERVER's
 *                                  own transport key; no owner key is involved,
 *                                  so it sits outside the rule's premise.
 *
 * Whole sealed files are SealedFileContainer, not a SealedBox primitive; the
 * stored index's file open (VaultCrypto::openFieldFile) arming the rule is
 * pinned by plugins/mailbox/tests/mailbox_index_container_test.php.
 *
 * A new direct caller anywhere else fails this test. That is the point: the
 * exemption list is a test, not folklore — a second candidate has to argue its
 * case against the held-in-transit criterion in review, loudly, instead of
 * copying the pattern.
 *
 * A second, narrower pin covers the vault SECRET (specs/unseal_daemon.md § The
 * PHP seam): the primitives that take or produce it — SealedBox::openDek,
 * openBinary, openEdge, unwrapKey, wrapKey and generateKeypair — are called from
 * PoolVaultKey (the one class that holds the bytes), SealedBox itself, and
 * the two places that use SealedBox with a key that is NOT a vault key (the
 * relay transport keypair). VaultCrypto opens through VaultKey::unseal() and
 * touches none of them. So the bytes are unreachable outside PoolVaultKey by
 * test, not by convention, and a standalone wrap anywhere (spec B1) fails
 * the suite.
 *
 * Test files are excluded: suites drive the primitives directly to test them.
 *
 * Run: php tests/run.php safe --filter=sealed_read_paths
 *
 * @version 1.5 - AppUnlock: the key a passkey proved, kept between two steps of setting up a phone
 * @version 1.4 - VaultSealedForBrowserException is caught only by the API export
 * @version 1.3 - the browser-format opens (openEdge, aeadDecryptGcm) join both pins
 * @version 1.3 - the v2 openers (openV2, openV2WithKey) join the decrypt pin; the backup envelope and
 *                the copy live test's own recovery key are their only callers outside SealedBox
 * @version 1.2 - the vault-secret pin (openDek/openBinary/unwrapKey/wrapKey/generateKeypair)
 * @version 1.1
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Call-shaped uses only: `->openDek(` / `::aeadDecrypt(` etc. A mention in
 *  prose or a docblock without the call parenthesis does not count. */
const SRP_PATTERN = '/(?:->|::)\s*(?:openDek|openBinary|openEdge|openV2|openV2WithKey|aeadDecrypt|aeadDecryptGcm)\s*\(/';

/** The closed set, relative to public_html. */
$allowed = array(
	'includes/PoolVaultKey.php',
	'includes/SealedBox.php',
	'includes/VaultCrypto.php',
	'plugins/mailbox/includes/RelaySpoolConsumer.php',
	'includes/AppUnlock.php',                             // a phone being set up: the approver's key for one minute, under a code only the app gets; no content
	'includes/BackupEnvelope.php',                        // a backup's data key, with the site or recovery key: no vault key
	'plugins/server_manager/includes/SiteCopyLiveRun.php', // the live test's own throwaway recovery key
);

/** Instance calls only (`->openDek(`): every SealedBox primitive is an instance
 *  method, and the instance shape keeps MailboxDkimSigner::generateKeypair()
 *  (RSA, a static of another class) out of the match. */
const SRP_SECRET_PATTERN = '/->\s*(?:openDek|openBinary|openEdge|unwrapKey|wrapKey|generateKeypair)\s*\(/';

/** Where the vault secret may be unwrapped, wrapped, minted or used to open. */
$secret_allowed = array(
	'includes/PoolVaultKey.php',                          // holds the bytes; the pool `open` and `unwrap`
	'includes/SealedBox.php',                             // openDek() is unframeSeal() + openBinary()
	'plugins/mailbox/includes/RelaySpoolConsumer.php',    // the SERVER's relay transport key, not a vault key
	'plugins/mailbox/data/mailbox_relays_class.php',       // mints that transport keypair
);

$root = realpath(__DIR__ . '/../..');

section('the low-level decrypt primitives have a closed caller set');

/** Every production .php file under public_html. */
function srp_php_files(string $root): RecursiveIteratorIterator {
	return new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
			function ($current) {
				$name = $current->getFilename();
				// Never descend into version control or dependency trees; test
				// estates drive the primitives on purpose and are out of scope.
				if ($current->isDir()) {
					return $name !== '.git' && $name !== 'node_modules' && $name !== 'vendor'
						&& $name !== 'tests';
				}
				return substr($name, -4) === '.php';
			}
		)
	);
}

$callers = array();
foreach (srp_php_files($root) as $file) {
	$source = @file_get_contents($file->getPathname());
	if ($source === false || !preg_match(SRP_PATTERN, $source)) {
		continue;
	}
	$callers[] = str_replace($root . '/', '', $file->getPathname());
}
sort($callers);

$unexpected = array_diff($callers, $allowed);
check(count($unexpected) === 0,
	'no file outside the sanctioned set calls SealedBox::openDek/openBinary/aeadDecrypt directly — '
	. 'sealed reads go through VaultCrypto::openField()/openFieldFile(), which arm the hot-turn rule',
	count($unexpected) ? ('new callers: ' . implode(', ', $unexpected)
		. ' — if one is genuinely held-in-transit delivery, argue it against the criterion in '
		. 'VaultCrypto::openHeldDeliveryBlob() and add it here in the same review') : '');

section('and the pinned set is still real, so this test cannot rot');

foreach ($allowed as $expected) {
	check(in_array($expected, $callers, true),
		$expected . ' still uses the primitives it is allowlisted for',
		in_array($expected, $callers, true) ? '' : 'it no longer matches — prune the allowlist');
}

section('the vault secret is unreachable outside PoolVaultKey');

$secret_callers = array();
foreach (srp_php_files($root) as $file) {
	$source = @file_get_contents($file->getPathname());
	if ($source === false || !preg_match(SRP_SECRET_PATTERN, $source)) {
		continue;
	}
	$secret_callers[] = str_replace($root . '/', '', $file->getPathname());
}
sort($secret_callers);

$unexpected = array_diff($secret_callers, $secret_allowed);
check(count($unexpected) === 0,
	'no file outside PoolVaultKey (and the two non-vault transport-key users) calls SealedBox::openDek/openBinary/'
	. 'unwrapKey/wrapKey/generateKeypair — a vault key is used through VaultKey, and a wrapping is produced only by '
	. 'VaultUnlock::open()/openKey() (specs/unseal_daemon.md B1)',
	count($unexpected) ? ('new callers: ' . implode(', ', $unexpected)) : '');

foreach ($secret_allowed as $expected) {
	check(in_array($expected, $secret_callers, true),
		$expected . ' still uses the secret-taking primitives it is allowlisted for',
		in_array($expected, $secret_callers, true) ? '' : 'it no longer matches — prune the allowlist');
}

section('only the API export turns a browser-sealed row into output');

// A row sealed to a client-custody scope throws VaultSealedForBrowserException
// on every server read. SystemBase's API export catches it to hand the stored
// ciphertext to the browser; anywhere else, catching it is how server code
// would start quietly returning that row's content (or its absence) as data.
$browser_catchers = array();
foreach (srp_php_files($root) as $file) {
	$source = @file_get_contents($file->getPathname());
	if ($source !== false && preg_match('/catch\s*\([^)]*\bVaultSealedForBrowserException\b/', $source)) {
		$browser_catchers[] = str_replace($root . '/', '', $file->getPathname());
	}
}
sort($browser_catchers);
check($browser_catchers === array('includes/SystemBase.php'),
	'VaultSealedForBrowserException is caught only by the API export in SystemBase',
	'catchers: ' . implode(', ', $browser_catchers));

check(!file_exists($root . '/includes/VaultKey.php')
		|| !preg_match('/function\s+(?:secret|bytes|export|wrap)\w*\s*\(/i', (string)file_get_contents($root . '/includes/VaultKey.php')),
	'the VaultKey interface has no getter for the bytes and no wrap method');

harness_finish();
