<?php
/**
 * joinery_ai/ai_host_unlink — a paired computer removes itself from this site
 * (the app's Remove from this Mac). Its credential is revoked with it, so this
 * is the last call it can make.
 *
 * @version 1.0.0
 */

function ai_host_unlink_logic(array $input): LogicResult {
	$host = AiHostAction::callingHost();
	if (!$host) {
		return AiHostAction::unpaired();
	}
	$host->remove();
	return LogicResult::render(array('removed' => true));
}

function ai_host_unlink_logic_descriptor(): array {
	return AiHostAction::descriptor('A paired computer removes itself from this site; its credential is revoked');
}
?>
