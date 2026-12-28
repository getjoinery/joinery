<?php
/**
 * joinery_ai/ai_host_update — an admin has a paired computer update its Ollama,
 * as its own Update button does. The computer found, and will check, the new
 * version itself: a site says when, and never what. It is told at its next
 * check-in (ai_host_poll), and only while it still offers that version.
 *
 * The app itself is updated at the computer: a Mac asks for its password.
 *
 * @version 1.0.0
 */

function ai_host_update_logic(array $input): LogicResult {
	$host = new AiHost((int)$input['host_id'], TRUE);
	if (!$host->key || $host->get('aih_delete_time')) {
		return LogicResult::error('That computer is not in the list any more.');
	}
	$version = $host->ollamaOnOffer();
	if ($version === null || $version !== (string)$input['version']) {
		return LogicResult::error('That computer does not offer this version any more. Look at the list again.');
	}
	$host->set('aih_update_asked', $version);
	$host->save();
	return LogicResult::render(array('host_id' => (int)$host->key, 'version' => $version));
}

function ai_host_update_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth'             => array('min_user_permission' => 'keys:write', 'requires_browser_session' => true),
		'description'      => 'Have a paired computer update its Ollama to the version it offers',
		'input'            => array(
			'host_id' => array('type' => 'int', 'required' => true, 'label' => 'Computer'),
			'version' => array('type' => 'string', 'required' => true, 'label' => 'The version it offers'),
		),
	);
}
?>
