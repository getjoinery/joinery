<?php
/**
 * joinery_ai/ai_host_stream — a paired computer sends the next part of a
 * job's answer: whole lines of the model's streamed reply, as Ollama sent
 * them. The answer says whether the job is still wanted; `cancelled` tells
 * the computer to close the model's request and free it.
 *
 * @version 1.0.0
 */

function ai_host_stream_logic(array $input): LogicResult {
	$host = AiHostAction::callingHost();
	if (!$host) {
		return AiHostAction::unpaired();
	}
	$lines = (string)($input['lines'] ?? '');
	if (strlen($lines) > AiHostJob::MAX_APPEND_BYTES) {
		return LogicResult::error('That part of the answer is too large; send it in smaller pieces.');
	}
	if ($lines !== '' && !mb_check_encoding($lines, 'UTF-8')) {
		return LogicResult::error('That part of the answer is not whole UTF-8 text; send whole lines.');
	}
	AiHostAction::touch($host);
	$job_id = (int)$input['job_id'];
	$status = $lines === ''
		? AiHostJob::statusFor($job_id, (int)$host->key)
		: AiHostJob::append($job_id, (int)$host->key, $lines);
	if ($status === null) {
		return LogicResult::error('That job is not this computer\'s.', array('status' => 'unknown'));
	}
	return LogicResult::render(array('status' => $status));
}

function ai_host_stream_logic_descriptor(): array {
	return AiHostAction::descriptor(
		'A paired computer sends the next whole lines of a job\'s streamed answer; the reply says whether to go on',
		array(
			'job_id' => array('type' => 'int', 'required' => true, 'label' => 'Job'),
			'lines'  => array('type' => 'text', 'required' => false, 'label' => 'Whole lines of the streamed answer'),
		)
	);
}
?>
