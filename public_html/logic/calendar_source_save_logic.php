<?php
/**
 * API action: calendar_source_save — hide events, bookings or boards on the
 * member's calendar, or show them again.
 *
 * POST /api/v1/action/calendar_source_save (session key). Params: source (a key
 * from calendar_list's sources), hidden (bool). Returns the new list
 * (calendar_list's shape). What is hidden still takes up the member's time.
 *
 * @version 1.0
 */

function calendar_source_save_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::error('Sign in required.');
	}
	$subject = CalendarSubject::user($session->get_user_id());

	try {
		CalendarList::saveSource($subject, (string)($input['source'] ?? ''), filter_var($input['hidden'] ?? false, FILTER_VALIDATE_BOOLEAN));
	} catch (CalendarException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render(CalendarList::forSubject($subject));
}

function calendar_source_save_logic_descriptor(): array {
	return array(
		'auth'             => array('min_user_permission' => 0),
		'requires_session' => true,
		'mutates'          => true,
		'description'      => 'Show or hide one of the other sources (events, bookings, boards) on your calendar',
		'input'            => array(
			'source' => array('type' => 'string', 'required' => true, 'label' => 'Source key'),
			'hidden' => array('type' => 'bool',   'required' => true, 'label' => 'Hidden from the calendar page'),
		),
	);
}
?>
