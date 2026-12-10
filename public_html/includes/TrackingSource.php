<?php
/**
 * TrackingSource — a kind of thing that may need following: a received fault,
 * an incident. Tracking (includes/Tracking.php) asks it what waits for a
 * person and tells it what happened where its tickets are followed.
 *
 * A plugin declares one class per source in its plugin.json:
 *
 *   "contracts": { "tracking_source": [
 *       { "key": "server_manager.incident", "class": "IncidentTrackingSource" } ] }
 *
 * The class takes no constructor arguments and answers key() with the
 * declared key. Every method that shows something receives the session and
 * answers for its own viewer; on() may be called with no one signed in (a
 * scheduled task, a report arriving). A method that throws is logged and
 * skipped, and the caller's own action stands.
 *
 * See docs/tracking.md.
 *
 * @version 1.0.0
 */
interface TrackingSource {

	/** "{plugin}.{thing}": lowercase letters, digits and underscores each side. */
	public function key(): string;

	/** The source's name ("Problem reports from sites"). */
	public function label(): string;

	/**
	 * What waits for this viewer, for the admin header's line: needs_you,
	 * urgent, sentence, url, link, level ('info'|'warning'|'danger'). Null
	 * when this source adds nothing to the line.
	 */
	public function count($session): ?array;

	/**
	 * The rows that wait for this viewer, for the inbox: each ref, title,
	 * detail, when (UTC 'Y-m-d H:i:s'), url, urgent.
	 */
	public function items($session, int $limit): array;

	/** One ticket: title, text, url, state. Null when it is gone or this viewer may not read it. */
	public function describe(string $ref, $session): ?array;

	/** The choices triage() accepts, do => words. Empty when the inbox offers none. */
	public function triageOptions(): array;

	/** Apply one choice. Refuses a tracked ticket and a viewer who may not write, by throwing. */
	public function triage(string $ref, string $do, $session): void;

	/**
	 * Something happened where a ticket is followed. $event is one of
	 * Tracking::EVENTS (linked, finished, reopened, released, dropped); $link
	 * is TrackingLink::as_array().
	 */
	public function on(string $event, string $ref, array $link): void;
}
