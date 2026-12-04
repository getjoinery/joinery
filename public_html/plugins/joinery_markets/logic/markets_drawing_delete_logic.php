<?php
/**
 * API action: joinery_markets/markets_drawing_delete — remove a drawing.
 *
 * POST /api/v1/action/joinery_markets/markets_drawing_delete
 *
 * Params:
 *   id  the drawing
 *
 * A soft delete: a member may remove their own drawing, and the row leaves
 * every list. The page's undo puts a drawing back by saving it again.
 *
 * @version 1.1.0
 */

function markets_drawing_delete_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) use ($input) {
		$drawing = Markets::drawingFor($input['id'] ?? 0, $user_id);
		$drawing->soft_delete();
		return array('ok' => true);
	});
}

function markets_drawing_delete_logic_descriptor(): array {
	return array(
		'description'      => 'Remove a line from one of the calling member\'s charts.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => true,
		'input'            => array(
			'id' => array('type' => 'int', 'required' => true, 'label' => 'Drawing'),
		),
		'auth'             => array('min_user_permission' => 0),
	);
}
