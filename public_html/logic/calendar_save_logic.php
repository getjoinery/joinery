<?php
/**
 * API action: calendar_save — make a calendar, or change one of the member's own.
 *
 * POST /api/v1/action/calendar_save (session key). Params:
 *   calendar_id  int, optional — change that one; left out, make one
 *   name         string — required for a new one; no two of a member's calendars share a name
 *   color        one of Calendar::COLORS; left out on a new one, the first color not in use
 *   hidden       bool — the checkbox, cleared
 *   is_default   true only — to change the default, make another one the default
 *
 * Only what is sent is changed. Returns calendar_id and the new list
 * (calendar_list's shape).
 *
 * @version 1.0
 */

function calendar_save_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::error('Sign in required.');
	}
	$subject = CalendarSubject::user($session->get_user_id());

	$in = array();
	foreach (array('name', 'color') as $key) {
		if (isset($input[$key])) {
			$in[$key] = (string)$input[$key];
		}
	}
	foreach (array('hidden', 'is_default') as $key) {
		if (isset($input[$key])) {
			$in[$key] = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN);
		}
	}

	try {
		$calendar = CalendarList::save($subject, (int)($input['calendar_id'] ?? 0), $in);
	} catch (CalendarException $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render(array('calendar_id' => (int)$calendar->key) + CalendarList::forSubject($subject));
}

function calendar_save_logic_descriptor(): array {
	return array(
		'auth'             => array('min_user_permission' => 0),
		'requires_session' => true,
		'mutates'          => true,
		'description'      => 'Make a calendar, or change the name, color, checkbox or default of one of your own',
		'input'            => array(
			'calendar_id' => array('type' => 'int',    'required' => false, 'label' => 'Calendar ID (change when present)'),
			'name'        => array('type' => 'string', 'required' => false, 'label' => 'Name'),
			'color'       => array('type' => 'string', 'required' => false, 'enum' => array_keys(Calendar::COLORS), 'label' => 'Color'),
			'hidden'      => array('type' => 'bool',   'required' => false, 'label' => 'Hidden from the calendar page'),
			'is_default'  => array('type' => 'bool',   'required' => false, 'label' => 'Make it the default'),
		),
	);
}
?>
