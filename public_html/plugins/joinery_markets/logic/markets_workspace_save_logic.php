<?php
/**
 * API action: joinery_markets/markets_workspace_save — keep how the member left their chart.
 *
 * POST /api/v1/action/joinery_markets/markets_workspace_save
 *
 * Params (either or both):
 *   layout     the chart's layout: symbol, interval, indicators, pane sizes (at most 64 KB)
 *   watchlist  the member's symbols, in their order (at most 50)
 *
 * What is absent is left as it was.
 *
 * @version 1.0.0
 */

function markets_workspace_save_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) use ($input) {
		$has_layout = array_key_exists('layout', $input) && $input['layout'] !== null;
		$has_watchlist = array_key_exists('watchlist', $input) && $input['watchlist'] !== null;
		if (!$has_layout && !$has_watchlist) {
			throw new MarketsRefusal('Nothing to save.');
		}
		$layout = $has_layout ? Markets::cleanLayout($input['layout']) : null;
		$watchlist = $has_watchlist ? Markets::cleanWatchlist($input['watchlist']) : null;

		$workspace = MarketWorkspace::forUser($user_id);
		if ($workspace === null) {
			$workspace = new MarketWorkspace(NULL);
			$workspace->set('mkw_usr_user_id', $user_id);
		}
		if ($has_layout) {
			$workspace->set('mkw_layout', $layout);
		}
		if ($has_watchlist) {
			$workspace->set('mkw_watchlist', $watchlist);
		}
		$workspace->save();

		return array('ok' => true);
	});
}

function markets_workspace_save_logic_descriptor(): array {
	return array(
		'description'      => 'Save the calling member\'s chart layout and watchlist.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => true,
		'input'            => array(
			'layout'    => array('type' => 'object', 'required' => false, 'label' => 'Layout'),
			'watchlist' => array('type' => 'array', 'required' => false, 'max_items' => 50,
				'items' => array('type' => 'string', 'max_length' => 32), 'label' => 'Watchlist'),
		),
		'auth'             => array('min_user_permission' => 0),
	);
}
