<?php
/**
 * handover_withdraw - the giving management node takes back a machine it was
 * handing over here (specs/management_handover.md), before it joined: the
 * arrival ends and its join, by the fingerprint named or vouched, is refused,
 * so the agent stays where it is. Answers where the arrival stands; one that
 * already joined is not undone. Only a handover code's key can call it, and
 * only for a machine a code delivered.
 *
 * @version 1.0
 */
function handover_withdraw_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	try {
		$said = ManagementHandover::withdraw(intval($input['node_id'] ?? 0), (string)($input['slug'] ?? ''),
			strtolower(trim((string)($input['fingerprint'] ?? ''))), intval(SessionControl::get_instance()->get_api_key_id()));
	} catch (ManagementHandoverException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render($said);
}

function handover_withdraw_logic_descriptor(): array {
	return array(
		'description'      => 'For a management handover: the management node a machine was leaving takes it back before it joined; its join here is refused. For a handover code\'s key only.',
		'requires_session' => true,
		'mutates'          => true,
		'auth'             => array(
			'min_user_permission'  => 10,
			'capability'           => 'write',
			'requires_machine_key' => true,
			'requires_scoped_key'  => true,
		),
		'input'            => array(
			'node_id'     => array('type' => 'int', 'required' => true, 'label' => 'This management node\'s node id (0 for a new one)'),
			'slug'        => array('type' => 'string', 'required' => true, 'label' => 'The machine\'s name'),
			'fingerprint' => array('type' => 'string', 'required' => false, 'label' => 'The new agent key\'s fingerprint, when known'),
		),
	);
}
?>
