<?php
/**
 * API action: event_register, where the signed-in person can register for an
 * event: what the registration box on the event's page shows them.
 *
 * The answer, and nothing else of the page's variables:
 *   is_registered         bool    they hold a registration for it
 *   tier_locked           bool    it is kept for a subscription tier they do not have
 *   registration_message  string  the page's sentence ('' when there is none)
 *   register_urls         list    {label, link}: where to register, or join the waiting list
 *
 * It registers no one: a registration is made by what a link leads to (a
 * product's checkout, or the event's own external page).
 *
 * @version 1.1 - answers with the four fields above, not the page's variables, which for a date of a series with no
 *                record of its own held the whole event (the notes for registrants, a description kept for a tier)
 */
require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
require_once(PathHelper::getThemeFilePath('event_logic.php', 'logic', 'system', null, 'event_manager', false));

function event_register_logic(array $input): LogicResult {
	$event_id = $input['evt_event_id'] ?? null;
	if (!$event_id) {
		return LogicResult::error('evt_event_id is required');
	}

	// The page is asked for by its address; here an id is, which anyone can
	// count through, so an event they may not open is not there from the start.
	$event = new Event($event_id, TRUE);
	if (!PublicRows::mayView($event, SessionControl::get_instance())) {
		return LogicResult::not_found();
	}

	$result = event_logic(array(
		'slug'         => $event->get('evt_link'),
		'evt_event_id' => $event->key,
		'date'         => $input['instance_date'] ?? null,
	));
	// Not there, or a series asked for without a date: the next date's address.
	if ($result->error || $result->redirect) {
		return $result;
	}

	$page = $result->data;
	// As on the page: kept for a tier, the way to register is too.
	$tier_locked = empty($page['tier_access']['allowed']);
	$locked_message = $tier_locked && empty($page['is_virtual']);
	return LogicResult::render(array(
		'is_registered'        => (bool)$page['is_registered'],
		'tier_locked'          => $tier_locked,
		'registration_message' => $locked_message ? 'Upgrade your subscription to register for this event.' : (string)$page['registration_message'],
		'register_urls'        => $tier_locked ? array() : $page['register_urls'],
	));
}

function event_register_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Where the current user can register for an event: whether they are registered, and the links to register at. It does not register them.',
		'requires_session' => true,
		'mutates'          => false,
		'ai_agent'         => 'auto',
		'input'            => [
			'evt_event_id' => ['type' => 'int', 'required' => true, 'label' => 'Event ID'],
			'instance_date' => ['type' => 'date', 'required' => false, 'label' => 'Instance date (recurring events)'],
		],
	];
}
?>
