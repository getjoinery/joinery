<?php
/**
 * ContentReportRegistry — the handlers for every kind of content members can
 * report, keyed by entity type.
 *
 * A feature declares its ContentReportHandler in its plugin.json:
 *
 *   "contracts": { "content_report_handler": [
 *       { "type": "forum_post", "class": "ForumReportHandler" } ] }
 *
 * The class takes no constructor arguments and answers entityType() with the
 * declared type; one that answers another type is left out. A type whose
 * plugin is inactive has no handler: its reports stay in the queue and can
 * only be dismissed. register() is for a test's stand-in, which holds its
 * type over a declared handler.
 *
 * See docs/social_features.md § Content reports.
 *
 * @version 1.1.0 - handlers are declared in plugin.json (contract content_report_handler); no bootstrap is loaded
 * @version 1.0.0
 */
class ContentReportRegistry {
	/** @var array<string, ContentReportHandler> registered in code */
	private static $handlers = array();

	/** @var array<string,true> declared handlers already reported as unusable, once per process */
	private static $reported = array();

	/** Register a handler in code. Registering a type again replaces its handler. */
	public static function register(ContentReportHandler $handler): void {
		self::$handlers[$handler->entityType()] = $handler;
	}

	/** The handler for a type, or null when nothing reportable has that type. */
	public static function get(string $entity_type): ?ContentReportHandler {
		return self::all()[$entity_type] ?? null;
	}

	/** @return array<string, ContentReportHandler> every handler, by type: those registered in code, then the declared ones */
	public static function all(): array {
		$handlers = self::$handlers;
		foreach (PluginContracts::instances('content_report_handler') as $made) {
			$type = $made['entry']['type'];
			if (isset($handlers[$type])) {
				continue;
			}
			// One handler that throws or answers another type is left out alone.
			try {
				$answers = $made['object']->entityType();
			} catch (\Throwable $e) {
				$answers = '(threw ' . get_class($e) . ')';
			}
			if ($answers !== $type) {
				if (!isset(self::$reported[$type])) {
					self::$reported[$type] = true;
					error_log("[ContentReportRegistry] plugin '{$made['entry']['_plugin']}' declares type '{$type}' but "
						. get_class($made['object']) . " reports type '{$answers}'; left out.");
				}
				continue;
			}
			$handlers[$type] = $made['object'];
		}
		return $handlers;
	}

	/** Forget every registration made in code (tests only). */
	public static function resetForTests(): void {
		self::$handlers = array();
	}
}
?>
