<?php
/**
 * API action: joinery_markets/markets_drawing_save — add a drawing, or change one.
 *
 * POST /api/v1/action/joinery_markets/markets_drawing_save
 *
 * Params:
 *   id      the drawing to change; absent adds a new one
 *   symbol  the chart it is on (a new drawing only; a drawing never changes symbol)
 *   kind    one of MarketDrawing::KINDS (a new drawing only)
 *   points  as many anchors as the kind takes: hline [{p}], every other {t, p}
 *   style   colour, width, dash, the tool's switches and levels, text (Markets::cleanStyle)
 *
 * Answers { drawing } as stored.
 *
 * @version 1.2.0
 */

function markets_drawing_save_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) use ($input) {
		if (!empty($input['id'])) {
			$drawing = Markets::drawingFor($input['id'], $user_id);
			$kind = (string)$drawing->get('mkd_kind');
		} else {
			$symbol = Markets::symbol($input['symbol'] ?? '');
			$kind = (string)($input['kind'] ?? '');
			if (!array_key_exists($kind, MarketDrawing::KINDS)) {
				throw new MarketsRefusal('Unknown kind of drawing.');
			}
			$existing = new MultiMarketDrawing(array('mkd_usr_user_id' => $user_id, 'mkd_symbol' => $symbol, 'deleted' => FALSE));
			if ($existing->count() >= Markets::MAX_DRAWINGS_PER_SYMBOL) {
				throw new MarketsRefusal('This chart already holds ' . Markets::MAX_DRAWINGS_PER_SYMBOL . ' drawings. Remove some to add more.');
			}
			$drawing = new MarketDrawing(NULL);
			$drawing->set('mkd_usr_user_id', $user_id);
			$drawing->set('mkd_symbol', $symbol);
			$drawing->set('mkd_kind', $kind);
		}
		$drawing->set('mkd_points', Markets::cleanPoints($kind, $input['points'] ?? null));
		$drawing->set('mkd_style', Markets::cleanStyle($input['style'] ?? null) ?: new stdClass());
		$drawing->save();
		$drawing->load();

		return array('ok' => true, 'drawing' => $drawing->payload());
	});
}

function markets_drawing_save_logic_descriptor(): array {
	return array(
		'description'      => 'Add a drawing to one of the calling member\'s charts, or move or restyle one.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => true,
		'input'            => array(
			'id'     => array('type' => 'int', 'required' => false, 'label' => 'Drawing'),
			'symbol' => array('type' => 'string', 'required' => false, 'max_length' => 32, 'label' => 'Symbol'),
			'kind'   => array('type' => 'string', 'required' => false, 'enum' => array_keys(MarketDrawing::KINDS), 'label' => 'Kind'),
			'points' => array('type' => 'array', 'required' => true, 'max_items' => max(max(MarketDrawing::KINDS), MarketDrawing::MAX_POINTS), 'label' => 'Anchors',
				'items' => array(
					't' => array('type' => 'int', 'required' => false, 'label' => 'Time'),
					'p' => array('type' => 'float', 'required' => true, 'label' => 'Price'),
					'f' => array('type' => 'float', 'required' => false, 'label' => 'Place within the bar'),
				)),
			'style'  => array('type' => 'object', 'required' => false, 'label' => 'Style'),
		),
		'auth'             => array('min_user_permission' => 0),
	);
}
