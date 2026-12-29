<?php
/**
 * joinery_ai/ai_host_search — a paired computer has this site search the web,
 * for the model of a program that uses the computer's AI.
 *
 * Whether it may is asked here too: a computer can still believe the answer of
 * an earlier check-in. A search that was not made is a plain error (422) with
 * the reason, never a 401 or 403: a computer takes those as its removal.
 *
 * What was searched for and found is not kept.
 *
 * @version 1.0.0
 */

function ai_host_search_logic(array $input): LogicResult {
	$host = AiHostAction::callingHost();
	if (!$host) {
		return AiHostAction::unpaired();
	}
	if (!WebSearch::offered()) {
		return LogicResult::error('This site does not search the web for programs.');
	}
	$query = is_string($input['query'] ?? null) ? $input['query'] : '';
	try {
		$pages = WebSearch::pages($query, (int)($input['tokens'] ?? WebSearch::MIN_TOKENS));
	} catch (WebSearchException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render(array('pages' => $pages));
}

function ai_host_search_logic_descriptor(): array {
	return AiHostAction::descriptor(
		'A paired computer has this site search the web; answers with the text of the pages found',
		array(
			'query'  => array('type' => 'string', 'required' => true, 'label' => 'What to search for'),
			'tokens' => array('type' => 'int', 'required' => false, 'label' => 'About how much text to answer with (1,024 to 8,192 tokens)'),
		)
	);
}
?>
