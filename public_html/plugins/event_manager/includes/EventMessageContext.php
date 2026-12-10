<?php
/**
 * The label and admin link of the event a message is about, for core's
 * message page (MessageContextRegistry). Named in plugin.json under
 * contracts.message_context for the type 'event'.
 *
 * @version 1.0
 */
class EventMessageContext {

	/** @return array{label:string,url:string}|null null when the event is gone */
	public static function resolve(int $id): ?array {
		try {
			$event = new Event($id, TRUE);
		} catch (\Throwable $e) {
			return null;
		}
		if (!$event->key) {
			return null;
		}
		return [
			'label' => '(' . $event->key . ') ' . $event->get('evt_name'),
			'url'   => '/plugins/event_manager/admin/admin_event?evt_event_id=' . $event->key,
		];
	}
}
