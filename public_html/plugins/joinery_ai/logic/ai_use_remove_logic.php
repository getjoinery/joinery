<?php
/**
 * joinery_ai/ai_use_remove — an admin removes a computer that uses this site's
 * AI, whichever admin added it, or the address a computer's app shows
 * (AiHost::programAddress()). It stops working at once.
 *
 * @version 1.0.0
 */

function ai_use_remove_logic(array $input): LogicResult {
	$credential = AiUse::computers()[(int)$input['credential_id']] ?? null;
	if (!$credential) {
		return LogicResult::error('That computer is not on the list.');
	}
	$credential->soft_delete();
	return LogicResult::render(array('removed' => true, 'credential_id' => (int)$credential->key));
}

function ai_use_remove_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth'             => array('min_user_permission' => 'config:write', 'requires_browser_session' => true),
		'description'      => 'Remove a computer that uses this site\'s AI; its address stops working at once',
		'input'            => array(
			'credential_id' => array('type' => 'int', 'required' => true, 'label' => 'Computer'),
		),
	);
}
?>
