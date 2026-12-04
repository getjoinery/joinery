<?php
/**
 * API action: joinery_markets/markets_disconnect — forget the brokerage sign-in.
 *
 * POST /api/v1/action/joinery_markets/markets_disconnect
 *
 * Erases the calling member's stored tokens. Their chart runs on demo data
 * until they connect again. Their layout, watchlist and lines are untouched.
 *
 * @version 1.0.0
 */

function markets_disconnect_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) {
		MarketConnections::disconnect($user_id);
		return array('ok' => true, 'connection' => MarketConnections::state($user_id), 'demo' => true);
	});
}

function markets_disconnect_logic_descriptor(): array {
	return array(
		'description'      => 'Disconnect the calling member\'s brokerage account from their charts.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => true,
		'input'            => array(),
		'auth'             => array('min_user_permission' => 0),
	);
}
