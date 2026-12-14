<?php
/**
 * joinery_ai/detect_local — look for an AI server already running on this
 * site's own server (AiLocalDetect). Takes no input and saves nothing: the
 * setup wizard's AI step shows what answered and the owner saves an address.
 *
 * @version 1.0
 */

function detect_local_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	$session = SessionControl::get_instance();
	if (!Access::decide(10, $session)) {
		return LogicResult::error('Only the site owner can look for an AI server.');
	}

	return LogicResult::render(array(
		'found' => AiLocalDetect::scan(),
		'ports' => array_keys(AiLocalDetect::PORTS),
	));
}

function detect_local_logic_descriptor(): array {
	return [
		'description' => 'Look for an AI server on this site\'s own server by asking each usual local port for its model list. Owner only; saves nothing.',
		'mutates'     => false,
		'requires_session' => true,
		'auth'        => [
			'min_user_permission' => 10,
			'requires_browser_session' => true,
		],
		'input'       => [],
	];
}
