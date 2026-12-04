<?php
/**
 * API action: joinery_markets/markets_drawings — the member's drawings on one symbol.
 *
 * POST /api/v1/action/joinery_markets/markets_drawings
 *
 * Params:
 *   symbol  the charted symbol
 *
 * Answers { drawings: [{ id, symbol, kind, points, style }, ...] }, oldest first.
 *
 * @version 1.0.0
 */

function markets_drawings_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) use ($input) {
		$symbol = Markets::symbol($input['symbol'] ?? '');
		return array('ok' => true, 'symbol' => $symbol, 'drawings' => Markets::drawingsFor($user_id, $symbol));
	});
}

function markets_drawings_logic_descriptor(): array {
	return array(
		'description'      => 'The calling member\'s drawings on one symbol\'s chart.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => false,
		'input'            => array(
			'symbol' => array('type' => 'string', 'required' => true, 'max_length' => 32, 'label' => 'Symbol'),
		),
		'auth'             => array('min_user_permission' => 0, 'capability' => 'read'),
	);
}
