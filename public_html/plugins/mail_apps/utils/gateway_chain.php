<?php
/**
 * gateway_chain.php - carry out one change to the mail gateway in the background.
 *
 * The Mail Apps admin page's Allow, Switch and Stop buttons start it
 * (MailAppGateway::startChain()). Turning mail apps on or off is one to five
 * calls to the host's root helper, each asked for through root's request
 * queue, and any of them can wait behind an upgrade or an install. So the
 * button's request does not run them: this worker does, holding one kernel
 * lock for the whole change and writing each step to a record the page reads
 * (MailAppGateway::runChain()).
 *
 * Two workers for one site are harmless: the second finds the lock held and
 * exits. A worker ended half-way (a PHP restart ends it) leaves the host
 * safe, and MailAppGateway::settle() brings the site's record into line with
 * whatever the host ended up doing.
 *
 * Usage: php gateway_chain.php allow|disallow ID   (ID: twelve hex digits, the page's name for this run)
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(404);
	exit("This worker runs from the command line only.\n");
}

require_once(__DIR__ . '/../../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));

exit(MailAppGateway::runChain((string)($argv[1] ?? ''), (string)($argv[2] ?? '')) ? 0 : 1);
