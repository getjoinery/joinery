<?php
/**
 * joinery_ai/ai_host_offer — an admin chooses which of a paired computer's
 * other models this site offers. Its own model (the one it prepared for
 * itself) is always offered and is not part of the choice; every other model
 * it serves is offered only when ticked here.
 *
 * @version 1.0.1 - asks for the level that may change keys (keys:write)
 * @version 1.0.0
 */

function ai_host_offer_logic(array $input): LogicResult {
	$host = new AiHost((int)$input['host_id'], TRUE);
	if (!$host->key || $host->get('aih_delete_time')) {
		return LogicResult::error('That computer is not in the list any more.');
	}
	$asked = is_array($input['models'] ?? null) ? array_map('strval', $input['models']) : array();
	$own = $host->ownModel();
	$offered = array();
	foreach (array_column($host->models(), 'id') as $id) {
		if ($id !== $own && in_array((string)$id, $asked, true)) {
			$offered[] = (string)$id;
		}
	}
	$host->set('aih_offered_models', $offered);
	$host->save();
	AiEndpointRegistry::clearCache();
	return LogicResult::render(array('host_id' => (int)$host->key, 'offered' => $offered));
}

function ai_host_offer_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth'             => array('min_user_permission' => 'keys:write', 'requires_browser_session' => true),
		'description'      => 'Choose which of a paired computer\'s other models this site offers',
		'input'            => array(
			'host_id' => array('type' => 'int', 'required' => true, 'label' => 'Computer'),
			'models'  => array('type' => 'array', 'required' => false, 'label' => 'Ids of the models to offer'),
		),
	);
}
?>
