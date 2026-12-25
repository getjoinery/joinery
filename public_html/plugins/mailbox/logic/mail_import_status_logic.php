<?php
/**
 * API action: mailbox/mail_import_status — how an import is getting on.
 *
 * With no run id, the caller's recent runs plus whichever of them is still going;
 * with one, that run plus — when it has finished scanning — the per-folder counts
 * the choose-what-to-bring screen is built from.
 *
 * This is what the page polls, so it is deliberately cheap: counters live on the
 * run row and are advanced by the importer as it goes, and the folder breakdown
 * is one GROUP BY rather than half a million loaded models.
 *
 * @version 1.3 - the folder counts go to who may choose from them (MailImportService::maySteer())
 * @version 1.2
 * @changelog 1.2 - the history answer carries next_batch: the countdown to the
 *   worker's next pass, its batch size, and a stall verdict.
 */

function mail_import_status_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailImportService.php'));

	$session = SessionControl::get_instance();
	if (!intval($session->get_user_id())) {
		return LogicResult::error('Sign in required.');
	}

	$service = MailImportService::fromSession($session);
	$run_id = intval($input['run_id'] ?? 0);

	if ($run_id <= 0) {
		$alias_id = intval($input['alias_id'] ?? 0);
		return LogicResult::render(array(
			'runs' => $service->history($alias_id > 0 ? $alias_id : null),
			// The run holding the caller's one-at-a-time slot, or null when they are
			// free to start one. Answered here rather than left for the page to work
			// out from the history, so the page and the start action cannot disagree
			// about whether a second import is allowed.
			'busy_run' => $service->activeRun(),
			// When the worker next picks the run up and how much it takes per
			// pass — the page's countdown — plus how long the worker has been
			// silent when it appears to be stuck.
			'next_batch' => MailImportService::nextBatch(),
		));
	}

	$run = $service->loadRun($run_id);
	if ($run === null) {
		return LogicResult::error('That import could not be found.');
	}

	$payload = array('run' => $service->describe($run));

	// The choice is only meaningful once the scan has counted everything; before
	// that the numbers would be a running total presented as a total.
	// The folder names are the archive's, so they go to whoever may choose.
	if ($payload['run']['can_choose']) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/import/MailArchiveImporter.php'));
		$importer = new MailArchiveImporter($run);
		$payload['preview'] = $importer->preview();
	}

	return LogicResult::render($payload);
}

function mail_import_status_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'description'      => 'Progress of a mail archive import, or the caller\'s recent imports.',
		'requires_session' => true,
		'mutates'          => false,
		'input'            => array(
			'run_id'   => array('type' => 'int', 'required' => false, 'label' => 'One import run'),
			'alias_id' => array('type' => 'int', 'required' => false, 'label' => 'Limit the history to one mailbox'),
		),
	);
}
?>
