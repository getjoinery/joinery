<?php
/**
 * Generic inbound email webhook dispatcher.
 *
 * Looks up an inbound provider by ?provider=<key>, verifies it is the
 * active provider (so a stale webhook from a previously-configured
 * service cannot smuggle mail in once the admin has switched providers),
 * delegates signature verification + payload extraction to the provider,
 * and then hands off to InboundEmailRouter::processDelivery().
 *
 * @version 1.3 - a message is routed to every recipient the provider names
 * @version 1.2 - a delivery whose signature does not cover its message is taken once (the provider's once value)
 * @version 1.1 - writes after verification are the server's own (declared_permissions 3.2)
 * @version 1.0
 */
require_once(__DIR__ . '/../../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundProviderRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	http_response_code(405);
	echo 'Method Not Allowed';
	exit();
}

$settings = Globalvars::get_instance();
if (!$settings->get_setting('mailbox_enabled')) {
	// Mirror the pipe handler — silently accept when disabled.
	http_response_code(200);
	echo 'inbound_email disabled';
	exit();
}

$key = isset($_GET['provider']) ? trim((string)$_GET['provider']) : '';
if ($key === '') {
	http_response_code(400);
	echo 'Missing provider';
	exit();
}

$class = InboundProviderRegistry::get($key);
if ($class === null) {
	http_response_code(404);
	echo 'Unknown provider';
	exit();
}

$active = trim((string)$settings->get_setting('mailbox_provider'));
if ($active === '') {
	$active = 'postfix';
}
if ($active !== $key) {
	http_response_code(403);
	echo 'Provider not active';
	exit();
}

if (!$class::isWebhook()) {
	http_response_code(404);
	echo 'Provider does not accept webhooks';
	exit();
}

$raw_body = file_get_contents('php://input');
$provider = new $class();

try {
	$result = $provider->handleInbound($_POST, (string)$raw_body);
} catch (\Throwable $e) {
	error_log('inbound_email_webhook: provider error: ' . $e->getMessage());
	http_response_code(500);
	echo 'Provider error';
	exit();
}

if ($result === null) {
	http_response_code(406);
	echo 'Rejected';
	exit();
}

// A provider whose signature does not cover the message names what was signed
// ('once'): that is taken for one delivery. A second arrival carrying it is a
// retry of mail already answered, or the signed part of an old delivery sent
// again with another message beside it. It is recorded only once the answer
// is final, so a delivery this server asked to have retried is taken again.
$once = isset($result['once']) ? substr((string)$result['once'], 0, 64) : '';
if ($once !== '' && !RequestLogger::rate_limit_state('mailbox_inbound_once', 1, 2 * 86400, true, null, $once)['allowed']) {
	http_response_code(406);
	echo 'Already delivered';
	exit();
}

// The provider's signature verified above is the authority: no person is behind what this
// writes, so every write from here on is the server's own (spec
// declared_permissions 3.2).
SystemBase::$allow_get_mutation = true;

try {
	$router = new InboundEmailRouter();
	$exit_code = $router->processDelivery($result['raw_mime'], $result['recipients'] ?? array($result['recipient']),
		$result['auth'] ?? null, $result['spam'] ?? null, (string)($result['delivery_id'] ?? ''));
} catch (\Throwable $e) {
	error_log('inbound_email_webhook: router error: ' . $e->getMessage());
	http_response_code(503);
	echo 'Temporary failure';
	exit();
}

if ($once !== '' && ($exit_code === 0 || $exit_code === 67)) {
	RequestLogger::log('mailbox_inbound_once', $key, true, array('key' => $once));
}

if ($exit_code === 0) {
	http_response_code(200);
	echo 'OK';
} elseif ($exit_code === 75) {
	http_response_code(503);
	echo 'Temporary failure';
} elseif ($exit_code === 67) {
	http_response_code(406);
	echo 'Unknown recipient';
} else {
	http_response_code(500);
	echo 'Unexpected exit code: ' . intval($exit_code);
}
exit();
?>
