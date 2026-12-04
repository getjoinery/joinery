<?php
/**
 * API action: joinery_markets/markets_connect — start the brokerage sign-in.
 *
 * POST /api/v1/action/joinery_markets/markets_connect
 *
 * Answers with the address of the brokerage's own sign-in page, carrying a
 * one-time state held in the member's session. The page sends the browser
 * there; the brokerage sends it back through the site's OAuth callback to
 * MarketConnectionConsumer.
 *
 * Returns { ok, url }.
 *
 * @version 1.1.0
 */

function markets_connect_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) {
		if (!SchwabOAuthProvider::isConfigured()) {
			throw new MarketsRefusal('An admin of this site has to register a brokerage app before an account can be connected.');
		}
		try {
			$url = (new OAuth2Client())->beginConsent(
				MarketConnections::PROVIDER,
				array(),
				MarketConnections::PURPOSE,
				array('user_id' => $user_id),
				MarketConnections::PAGE_URL . '?connect=cancelled'
			);
		} catch (OAuth2Exception $e) {
			error_log('Markets connect: beginConsent failed for user ' . $user_id . ' (' . $e->getMessage() . ')');
			throw new MarketsRefusal('The sign-in could not be started. Try again in a moment.');
		}
		return array('ok' => true, 'url' => $url);
	});
}

function markets_connect_logic_descriptor(): array {
	return array(
		'description'      => 'Start connecting the calling member\'s brokerage account: answers with the brokerage sign-in address to send the browser to.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => true,
		'input'            => array(),
		'auth'             => array('min_user_permission' => 0),
	);
}
