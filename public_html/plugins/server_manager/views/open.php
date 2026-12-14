<?php
/**
 * Forwarding address (/server_manager/open?service=smtp2go): sends a visitor
 * on to an outside service's sign-up page, by this management node's stored
 * referral link for it where there is one, else by the service's own address.
 * Sites this node serves link here (ServicesClient::signupUrl), so the
 * referral link is kept in one place and never copied to them.
 *
 * Only the services JoineryServices::signupTarget() names are forwarded, each
 * to a fixed address or the stored link: nothing in the request chooses where
 * the visitor lands.
 *
 * @version 1.0
 */
StaticPageCache::skipThisRequest();

$open_target = JoineryServices::signupTarget((string)($_GET['service'] ?? ''));
if ($open_target === null) {
	http_response_code(404);
	header('Content-Type: text/plain; charset=utf-8');
	echo 'Not found';
	return;
}
header('Location: ' . $open_target, true, 302);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
