<?php
/**
 * API action: joinery_markets/markets_quotes — current prices for a list of symbols.
 *
 * POST /api/v1/action/joinery_markets/markets_quotes
 *
 * The chart's live loop: the page asks for the charted symbol and its watchlist
 * together, every few seconds while the tab is visible
 * (assets/js/joinery-poll.js).
 *
 * Params:
 *   symbols  up to 51: the charted symbol and a full watchlist
 *
 * Answers { quotes: { SYMBOL: quote }, source, demo, connection, server_time }.
 * A symbol the source does not know is absent from `quotes`.
 *
 * @version 1.0.0
 */

function markets_quotes_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) use ($input) {
		$symbols = array();
		foreach ((array)($input['symbols'] ?? array()) as $value) {
			$symbol = Markets::symbol($value);
			$symbols[$symbol] = $symbol;
		}
		if (count($symbols) > Markets::MAX_WATCHLIST + 1) {
			throw new MarketsRefusal('Too many symbols in one request.');
		}

		$source = Markets::sourceFor($user_id);
		$quotes = $symbols ? $source->quotes(array_values($symbols)) : array();

		return array(
			'ok'          => true,
			'quotes'      => $quotes ?: new stdClass(),
			'source'      => $source::key(),
			'demo'        => Markets::isDemo($source),
			'connection'  => Markets::connectionState($user_id),
			'server_time' => time(),
		);
	});
}

function markets_quotes_logic_descriptor(): array {
	return array(
		'description'      => 'Current prices for a list of symbols, from the calling member\'s price source.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => false,
		'input'            => array(
			'symbols' => array('type' => 'array', 'required' => false, 'max_items' => 51,
				'items' => array('type' => 'string', 'max_length' => 32), 'label' => 'Symbols'),
		),
		'auth'             => array('min_user_permission' => 0, 'capability' => 'read'),
	);
}
