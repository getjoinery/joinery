<?php
/**
 * handover_receive - take one machine in from the management node handing it
 * over (specs/management_handover.md): its row here (taken back, or 0 for a
 * new one) is chosen and checked, and its settings and backup folders wait
 * to land there when the join of the key the giver vouches for is approved.
 * Called again for the same machine by the same code, it answers the same.
 * Only a handover code's key can call it.
 *
 * @version 1.1
 */
function handover_receive_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	$session = SessionControl::get_instance();
	try {
		$done = ManagementHandover::receive((array)($input['bundle'] ?? array()),
			intval($session->get_api_key_id()), intval($session->get_user_id()));
	} catch (ManagementHandoverException $e) {
		return LogicResult::error($e->getMessage());
	} catch (StorageSpaceException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render($done);
}

function handover_receive_logic_descriptor(): array {
	return array(
		'description'      => 'For a management handover: take one machine in (its settings and backup folders) and wait for the key its agent will join with. For a handover code\'s key only.',
		'requires_session' => true,
		'mutates'          => true,
		'auth'             => array(
			'min_user_permission'  => 10,
			'capability'           => 'write',
			'requires_machine_key' => true,
			'requires_scoped_key'  => true,
		),
		'input'            => array(
			'bundle' => array('type' => 'object', 'required' => true, 'label' => 'The machine and its settings'),
		),
	);
}
?>
