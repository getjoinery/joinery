<?php
/**
 * /php_sandbox_proof - the answer root asks this site for after it fences the
 * PHP service (host_housekeeping.sh, docs/deploy_and_upgrade.md). It says
 * whether PHP can still write each of the site's data folders. Only a request
 * from this machine carrying the token of a proof under way is answered;
 * every other request gets the site's not-found page.
 *
 * A route handler, not a view: a file in views/ is a page, and this is not one.
 *
 * @version 1.0
 */
if (!PhpSandbox::proofAllowed((string)($_SERVER['REMOTE_ADDR'] ?? ''), (string)($_SERVER['HTTP_X_JOINERY_PROOF'] ?? ''))) {
	LibraryFunctions::display_404_page();
	exit;
}
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo implode("\n", PhpSandbox::proof()) . "\n";
exit;
