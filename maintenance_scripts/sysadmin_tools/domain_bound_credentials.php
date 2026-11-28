<?php
/**
 * domain_bound_credentials.php - what a domain change would stop on this site.
 *
 * Prints one line on stdout: DOMAIN_BOUND= and a JSON object of counts
 * (DomainBoundCredentials::count(): passkeys, the people holding them, those
 * whose second sign-in step is a passkey alone, and sealed vaults a passkey
 * unlocks), then one EFFECT: line per plain sentence saying what the move
 * would do to them. manage_domain.sh runs it before it moves a site and stops
 * unless the operator confirms.
 *
 *   sudo php maintenance_scripts/sysadmin_tools/domain_bound_credentials.php
 *
 * It reads and never writes. Counts only: never a user, a name or a key.
 *
 * Exit 0 with the line; exit 1 with an ERROR: line when it could not count.
 *
 * Validate with `php -l` only - never the file validator, which executes the
 * file it is checking.
 *
 * @version 1.0
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}
if (count($argv) > 1) {
	fwrite(STDERR, "Usage: php domain_bound_credentials.php (it takes no arguments)\n");
	exit(2);
}
require_once(__DIR__ . '/../../public_html/includes/PathHelper.php');
try {
	$counts = DomainBoundCredentials::count();
} catch (\Throwable $e) {
	echo 'ERROR: could not count what a domain change affects: ' . $e->getMessage() . "\n";
	exit(1);
}
echo 'DOMAIN_BOUND=' . json_encode($counts) . "\n";
foreach (DomainBoundCredentials::describe($counts) as $line) {
	echo 'EFFECT: ' . $line . "\n";
}
exit(0);
