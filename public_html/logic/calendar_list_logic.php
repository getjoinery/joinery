<?php
/**
 * API action: calendar_list — the signed-in member's list of calendars.
 *
 * POST /api/v1/action/calendar_list (session key). No params. Returns
 *   calendars: [{id, name, color, hex, hidden, is_default, entries}]  oldest first
 *   sources:   [{key, name, hex, hidden}]  what else can be on the grid (events, bookings, boards)
 *
 * The names are readable whatever the calendar's protection level
 * (docs/calendar.md § Several calendars).
 *
 * @version 1.0
 */

function calendar_list_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::error('Sign in required.');
	}
	return LogicResult::render(CalendarList::forSubject(CalendarSubject::user($session->get_user_id())));
}

function calendar_list_logic_descriptor(): array {
	return array(
		'auth'             => array('min_user_permission' => 0, 'capability' => 'read'),
		'requires_session' => true,
		'mutates'          => false,
		'description'      => 'The signed-in member\'s calendars, and the other sources shown on their calendar',
		'input'            => array(),
	);
}
?>
