<?php
/**
 * handover_vouch - the giving management node names the key a handed-over
 * machine's agent will join with (specs/management_handover.md), and asks
 * where its arrival stands. The join with that key, under that name, is
 * approved here without a person, within the minute. Asked again with the
 * same key it answers the same, so a lost answer costs nothing. Only a
 * handover code's key can call it, and only for a machine a code delivered.
 *
 * @version 1.1
 */
function handover_vouch_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	try {
		$said = ManagementHandover::vouch(intval($input['node_id'] ?? 0), (string)($input['slug'] ?? ''),
			strtolower(trim((string)($input['fingerprint'] ?? ''))), intval(SessionControl::get_instance()->get_api_key_id()));
	} catch (ManagementHandoverException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render($said);
}

function handover_vouch_logic_descriptor(): array {
	return array(
		'description'      => 'For a management handover: the key a handed-over machine\'s agent will join with, vouched for by the management node it leaves; answers where the arrival stands. For a handover code\'s key only.',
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
			'fingerprint' => array('type' => 'string', 'required' => true, 'label' => 'The new agent key\'s fingerprint'),
		),
	);
}
?>
