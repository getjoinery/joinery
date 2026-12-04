<?php
/**
 * Page logic for the chart (/profile/joinery_markets).
 *
 * Gathers what the page needs to draw itself and hands it over as JSON, so the
 * chart paints without a round trip; everything after that goes through the
 * markets_* API actions. A page view only reads: nothing is saved here.
 *
 * Not an API action, so there is no descriptor.
 *
 * @version 1.1.0
 */

function markets_page_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::redirect('/login?return=' . urlencode('/profile/joinery_markets'));
	}

	try {
		$user_id = Markets::requireMember();
	} catch (MarketsRefusal $e) {
		return LogicResult::render(array('unavailable' => $e->getMessage(), 'boot' => null));
	}

	$workspace = MarketWorkspace::forUser($user_id);
	$layout = $workspace ? $workspace->get_json_decoded('mkw_layout') : null;
	$watchlist = $workspace ? $workspace->get_json_decoded('mkw_watchlist') : null;

	// The drawings of the symbol the member left open, so the first paint has them.
	$drawings = array();
	$open_symbol = null;
	if (is_array($layout) && !empty($layout['symbol'])) {
		try {
			$open_symbol = Markets::symbol($layout['symbol']);
			$drawings = Markets::drawingsFor($user_id, $open_symbol);
		} catch (MarketsRefusal $e) {
			$open_symbol = null;
		}
	}

	// The page view only reads the connection's state. Building the source
	// could refresh a token, which is a save, and that belongs to the actions.
	$connection = Markets::connectionState($user_id);

	$boot = array(
		'user_id'     => $user_id,
		'settings'    => Markets::clientSettings(),
		'layout'      => is_array($layout) ? $layout : null,
		'watchlist'   => is_array($watchlist) ? $watchlist : null,
		'drawings'    => $drawings,
		'drawings_symbol' => $open_symbol,
		'connection'  => $connection,
		'demo'        => $connection['status'] === 'none',
		'server_time' => time(),
	);

	return LogicResult::render(array('boot' => $boot));
}
