<?php
/**
 * joinery_ai/ai_host_remove — an admin removes a paired computer. Its
 * credential is revoked, so its next check-in is refused and the app offers
 * to pair again or uninstall; any job it was running fails at once.
 *
 * @version 1.0.1 - asks for the level that may change keys (keys:write)
 * @version 1.0.0
 */

function ai_host_remove_logic(array $input): LogicResult {
	$host = new AiHost((int)$input['host_id'], TRUE);
	if (!$host->key || $host->get('aih_delete_time')) {
		return LogicResult::error('That computer is not in the list any more.');
	}
	$host->remove();
	return LogicResult::render(array('removed' => true, 'host_id' => (int)$host->key));
}

function ai_host_remove_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth'             => array('min_user_permission' => 'keys:write', 'requires_browser_session' => true),
		'description'      => 'Remove a computer paired with this site for AI work; its credential is revoked',
		'input'            => array(
			'host_id' => array('type' => 'int', 'required' => true, 'label' => 'Computer'),
		),
	);
}
?>
