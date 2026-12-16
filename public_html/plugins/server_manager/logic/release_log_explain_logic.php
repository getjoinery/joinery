<?php
/**
 * server_manager/release_log_explain: a master admin records why one entry in
 * the public log, signed with our key and absent from the release ledger, is
 * ours (ReleaseLogExplanation). ReleaseLogTail then stops raising it.
 *
 * This quiets the alarm that would report a stolen statement key, so it asks
 * the most there is: level 10, an account that holds a second factor, and
 * that factor confirmed in the last five minutes. Only an entry the tail
 * holds as unaccounted for now can be explained, once. The owner is mailed
 * each time one is recorded (the operator alert address).
 *
 * @version 1.0
 */
function release_log_explain_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();

	if (!Access::permits(10, $session)) {
		return LogicResult::error('Only a master admin can explain a log entry.');
	}
	$user = new User($user_id, TRUE);
	if (!$session->user_has_second_factor($user)) {
		return LogicResult::error('Add a second factor to your account first: explaining a log entry needs one confirmed.');
	}
	if ($session->step_up_outstanding($user, 300)) {
		return LogicResult::error('Confirm it is you before explaining a log entry.', array('requires_stepup' => true));
	}
	if (!ReleaseLogWatch::watches()) {
		return LogicResult::error('This site does not publish releases.');
	}

	$origin = trim((string)($input['origin'] ?? ''));
	$index = (int)($input['index'] ?? -1);
	try {
		$row = ReleaseLogExplanation::explain(
			ReleaseLogTail::unaccounted(ReleaseLogTail::state(), ReleaseLogTail::ledger(), ReleaseLogExplanation::all()),
			$origin, $index, (string)($input['note'] ?? ''), $user_id);
	} catch (ReleaseLogExplanationException $e) {
		return LogicResult::error($e->getMessage());
	}

	// The incident clears without a word, so the owner is told a person cleared it.
	ProvisionHostedAi::notify_ops('A public log entry under our release key was marked as explained',
		release_log_explain_notice($origin, $index, (string)$row->get('rlx_note'), (string)$user->get('usr_email'), gmdate('Y-m-d H:i') . ' UTC'));

	return LogicResult::render(array('explained' => true, 'origin' => $origin, 'index' => $index));
}

/** The notice the owner is sent each time an entry is explained. Pure. */
function release_log_explain_notice(string $origin, int $index, string $note, string $who, string $when): string {
	return "Someone recorded why an entry in the public log, signed with our release key and absent from our record of releases, is ours.\n"
		. "The critical incident for that entry no longer raises.\n\n"
		. "Entry: {$origin} index {$index}\n"
		. "By: {$who}\n"
		. "When: {$when}\n"
		. "Explanation: {$note}\n\n"
		. "If you did not expect this, treat it as the alarm it quieted: someone with a master admin session and its second factor "
		. "silenced a report of a release statement this site did not write. Every explanation is listed at /admin/server_manager/release_log.\n";
}

function release_log_explain_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'mutates'          => true,
		'auth'             => array('min_user_permission' => 10, 'requires_browser_session' => true),
		'description'      => 'Record why one public log entry signed with our release key, which the release ledger does not hold, is ours; the log reader stops raising it. Needs a recent confirmation (requires_stepup).',
		'input'            => array(
			'origin' => array('type' => 'string', 'required' => true, 'label' => 'Log', 'max_length' => 255),
			'index'  => array('type' => 'integer', 'required' => true, 'label' => 'Entry index'),
			'note'   => array('type' => 'string', 'required' => true, 'label' => 'How this entry came to be written', 'max_length' => 2000),
		),
	);
}
