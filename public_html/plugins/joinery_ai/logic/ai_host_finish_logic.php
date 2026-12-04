<?php
/**
 * joinery_ai/ai_host_finish — a paired computer reports that a job's answer is
 * complete, or that it failed and why (in one line the site shows as the
 * error). Only a running job of its own moves.
 *
 * @version 1.0.0
 */

function ai_host_finish_logic(array $input): LogicResult {
	$host = AiHostAction::callingHost();
	if (!$host) {
		return AiHostAction::unpaired();
	}
	AiHostAction::touch($host);
	$finished = AiHostJob::finish((int)$input['job_id'], (int)$host->key, !empty($input['ok']),
		trim((string)($input['error'] ?? '')));
	return LogicResult::render(array('finished' => $finished));
}

function ai_host_finish_logic_descriptor(): array {
	return AiHostAction::descriptor(
		'A paired computer reports a job finished, or failed with a reason',
		array(
			'job_id' => array('type' => 'int', 'required' => true, 'label' => 'Job'),
			'ok'     => array('type' => 'bool', 'required' => true, 'label' => 'The answer is complete'),
			'error'  => array('type' => 'string', 'required' => false, 'label' => 'Why it failed', 'max_length' => 500),
		)
	);
}
?>
