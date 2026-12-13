<?php
/**
 * TrackingTracker — a place a thing can be followed to done: a card on a
 * board. Tracking (includes/Tracking.php) offers it on every source's pages
 * and carries messages to it.
 *
 * A plugin declares one class per tracker in its plugin.json:
 *
 *   "contracts": { "tracking_tracker": [
 *       { "key": "boards.card", "class": "BoardsCardTracker" } ] }
 *
 * The class takes no constructor arguments and answers key() with the
 * declared key. note(), released() and finished_before() may be called with
 * no one signed in.
 * A method that throws is logged and skipped.
 *
 * See docs/tracking.md.
 *
 * @version 1.1.0 - finished_before(): what a release ships is what the tracker holds finished
 * @version 1.0.0
 */
interface TrackingTracker {

	/** "{plugin}.{thing}": lowercase letters, digits and underscores each side. */
	public function key(): string;

	/** The button's words ("Make a card"). */
	public function label(): string;

	/**
	 * The same-site path of this tracker's page for starting on a ticket; the
	 * button adds back=, the page the person was on.
	 */
	public function start(string $source, string $ref): string;

	/** One tracked thing: label, url. Null when it is gone or closed to this viewer. */
	public function describe(string $ref, $session): ?array;

	/** Record a line on a tracked thing. */
	public function note(string $ref, string $text): void;

	/** A release shipped what a tracked thing was for; $detail names it. */
	public function released(string $ref, string $detail): void;

	/**
	 * The tracked things a release made at $time ships: those finished by
	 * then that no release has been told to yet. $time is a database
	 * timestamp (UTC). Refs; none when this tracker follows nothing to a release.
	 *
	 * @return string[]
	 */
	public function finished_before(string $time): array;
}
