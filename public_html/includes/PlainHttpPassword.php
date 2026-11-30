<?php
/**
 * PlainHttpPassword — did this request carry a password across the internet
 * unprotected? (specs/plain_http_sign_in.md)
 *
 * A site with no certificate yet runs on plain http, and its owner still signs
 * in there. The sign-in is allowed; the account remembers that its password
 * crossed unprotected (usr_password_exposed_time), and the first sign-in over
 * HTTPS asks for a new one (SessionControl::must_change_password()).
 *
 * A request exposes a password when it is a web request, it is not secure
 * (LibraryFunctions::isSecure()), and it does not come from the server itself:
 * an SSH tunnel to the box is a safe way in, over IPv4 or IPv6.
 *
 * @version 1.0
 */
class PlainHttpPassword {

	/** Tests only: stand in for PHP_SAPI !== 'cli' (null = ask PHP). */
	public static $web_request_override = null;

	/** True when a password in this request crossed the internet unprotected. */
	public static function exposing_request(): bool {
		$web = self::$web_request_override ?? (PHP_SAPI !== 'cli');
		if (!$web) {
			return false;
		}
		if (LibraryFunctions::isSecure()) {
			return false;
		}
		return !self::from_this_server();
	}

	/** True when the client is the server itself: loopback, IPv4 or IPv6 (IpAddress reads ::ffff:127.0.0.1 as IPv4). */
	public static function from_this_server(): bool {
		$ip = (string)SessionControl::get_client_ip(true);
		if ($ip === '') {
			return false;
		}
		return IpAddress::inPrefix($ip, '127.0.0.0/8') || IpAddress::inPrefix($ip, '::1/128');
	}
}
