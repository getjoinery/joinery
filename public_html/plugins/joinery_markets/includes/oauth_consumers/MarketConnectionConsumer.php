<?php
/**
 * MarketConnectionConsumer — receives a member's brokerage sign-in.
 *
 * The Connect button on the Markets page starts a consent flow with purpose
 * 'market_connection' and the member's id as its payload. When the brokerage
 * grants a token the site's OAuth callback hands it here, and it is stored on
 * that member's connection row.
 *
 * @version 1.0.0
 */

class MarketConnectionConsumer implements OAuth2Consumer {

	public static function getPurpose(): string {
		return MarketConnections::PURPOSE;
	}

	public function onTokenGranted(OAuth2Token $token, array $payload): string {
		$user_id = (int)($payload['user_id'] ?? 0);
		if ($user_id <= 0) {
			return MarketConnections::PAGE_URL;
		}
		MarketConnections::connected($user_id, $token);
		return MarketConnections::PAGE_URL . '?connected=1';
	}
}
