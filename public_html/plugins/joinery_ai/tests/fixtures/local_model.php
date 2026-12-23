<?php
/**
 * A local model of the test's own, held in this process's memory.
 *
 * A suite that saves a recipe or resolves a chat needs some model to be on
 * offer. Without this it borrows whatever the box has: a paired computer that
 * somebody may switch off. Nothing is stored and nothing listens at the
 * address, so a suite that would really ask the model fails at once. Its size
 * makes it a standard model, which is what the shipped recipes ask for.
 *
 * @version 1.0
 */
function joinery_ai_test_local_model(string $id = 'qwen3:32b'): string {
	$base = 'http://127.0.0.1:1/v1';
	harness_set_setting_mem('joinery_ai_local_base_url', $base);
	harness_set_setting_mem('joinery_ai_local_models_seen', json_encode(array(
		'base_url' => $base, 'source' => 'typed', 'models' => array(array('id' => $id)))));
	AiLocalModels::clearCache();
	AiEndpointRegistry::clearCache();
	return $id;
}
