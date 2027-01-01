<?php
/**
 * API action: calendar_delete — delete one of the member's own calendars.
 *
 * POST /api/v1/action/calendar_delete (session key). Params:
 *   calendar_id  int
 *   entries      'move' | 'delete' — what happens to the entries on it
 *   move_to      int — with 'move': the calendar they go to
 *
 * The default calendar is refused: another has to be made the default first.
 * Works on a Private calendar while it is locked. Returns the new list
 * (calendar_list's shape).
 *
 * @version 1.0
 */

function calendar_delete_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::error('Sign in required.');
	}
	$subject = CalendarSubject::user($session->get_user_id());

	// Said, never assumed: one of the two deletes the member's entries.
	$entries = $input['entries'] ?? '';
	if ($entries !== 'move' && $entries !== 'delete') {
		return LogicResult::error('Say whether to move the entries or delete them too.');
	}

	try {
		CalendarList::delete($subject, (int)($input['calendar_id'] ?? 0), $entries === 'move' ? (int)($input['move_to'] ?? 0) : null);
	} catch (CalendarException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render(CalendarList::forSubject($subject));
}

function calendar_delete_logic_descriptor(): array {
	return array(
		'auth'             => array('min_user_permission' => 0),
		'requires_session' => true,
		'mutates'          => true,
		'description'      => 'Delete one of your calendars; its entries move to another one or are deleted with it',
		'input'            => array(
			'calendar_id' => array('type' => 'int',    'required' => true,  'label' => 'Calendar ID'),
			'entries'     => array('type' => 'string', 'required' => false, 'label' => 'What happens to its entries: move or delete'),
			'move_to'     => array('type' => 'int',    'required' => false, 'label' => 'Calendar ID the entries move to'),
		),
	);
}
?>
