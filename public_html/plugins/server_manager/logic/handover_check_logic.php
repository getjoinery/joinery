<?php
/**
 * handover_check - the receiving management node's word on machines another
 * management node means to hand it (specs/management_handover.md): for each,
 * the row it would land in, and what stops it or will be missing. Writes
 * nothing. Only a handover code's key can call it.
 *
 * @version 1.0
 */
function handover_check_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	$key_id = intval(SessionControl::get_instance()->get_api_key_id());
	$out = array();
	foreach ((array)($input['nodes'] ?? array()) as $n) {
		if (!is_array($n) || !isset($n['slug'])) {
			continue;
		}
		$out[(string)$n['slug']] = ManagementHandover::receiver_check_one($n, $key_id);
	}
	return LogicResult::render(array('nodes' => $out));
}

function handover_check_logic_descriptor(): array {
	return array(
		'description'      => 'For a management handover: what this management node would do with each machine offered (which row it lands in, what stops it, what will be missing). For a handover code\'s key only.',
		'requires_session' => true,
		'mutates'          => false,
		'auth'             => array(
			'min_user_permission'  => 10,
			'capability'           => 'read',
			'requires_machine_key' => true,
			'requires_scoped_key'  => true,
		),
		'input'            => array(
			'nodes' => array('type' => 'array', 'required' => false, 'label' => 'The machines offered', 'max_items' => 500,
				'items' => array('type' => 'object')),
		),
	);
}
?>
