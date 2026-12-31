<?php
/**
 * joinery_ai/ai_host_address — a paired computer gets an address for programs
 * (AiUse), which its app shows with a button to copy it. One a computer: a new
 * one ends the one before.
 *
 * Nobody confirms it here, unlike an address made on Your Computers. Adding the
 * computer was confirmed, asked for a higher level than an address does, and
 * gave the computer more: it is sent what people here ask the AI. The address
 * opens this site's AI alone, and ends with the computer (AiHost::remove()).
 *
 * The password is in this answer and nowhere else: the site keeps its hash.
 *
 * @version 1.0.0
 */

function ai_host_address_logic(array $input): LogicResult {
	$host = AiHostAction::callingHost();
	if (!$host) {
		return AiHostAction::unpaired();
	}
	try {
		return LogicResult::render(array('password' => $host->newProgramAddress()));
	} catch (ApiKeyException $e) {
		return LogicResult::error($e->getMessage());
	}
}

function ai_host_address_logic_descriptor(): array {
	return AiHostAction::descriptor(
		'A paired computer gets an address for programs that use this site\'s AI, in place of the one it has; answers the password in it once'
	);
}
?>
