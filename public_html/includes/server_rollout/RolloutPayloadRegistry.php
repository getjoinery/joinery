<?php
/**
 * RolloutPayloadRegistry - payload key to class (specs/server_rollouts.md D2).
 *
 * Core's payloads are listed in CORE. A plugin lists its own in its
 * plugin.json under contracts (an internal contract, a key is one holder's):
 *
 *   "contracts": { "rollout_payload": [ { "key": "relay", "class": "RelayRolloutPayload" } ] }
 *
 * and they resolve only while the plugin is active, so a run whose payload's
 * plugin was turned off has no payload and cannot advance or be believed.
 *
 * @version 1.2 - a plugin's payloads are contracts.rollout_payload entries; core's keys are not taken over
 * @version 1.1 - core payload management_node (specs/server_rollouts.md D7)
 * @version 1.0
 */

class RolloutPayloadRegistry {

	/** Core payloads: key => class. */
	const CORE = array(
		'management_node' => 'ManagementNodeRolloutPayload',
	);

	/**
	 * Test seam: key => class name or a ready RolloutPayload object. A key set
	 * here wins. Nothing in production sets it.
	 *
	 * @var array<string, string|RolloutPayload>
	 */
	public static $extra = array();

	/** @var array|null key => class, read once per process */
	private static $declared = null;

	/** Every payload this site has: key => class name (or a test's object). */
	public static function all(): array {
		if (self::$declared === null) {
			$found = self::CORE;
			try {
				foreach (PluginContracts::entries('rollout_payload') as $entry) {
					$key = $entry['key'];
					if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) && !isset($found[$key])) {
						$found[$key] = $entry['class'];
					}
				}
			} catch (\Throwable $e) {
				error_log('[RolloutPayloadRegistry] plugin payload read failed: ' . $e->getMessage());
			}
			self::$declared = $found;
		}
		return self::$extra + self::$declared;
	}

	/** Is there a payload with this key here. */
	public static function known(string $key): bool {
		return isset(self::all()[$key]);
	}

	/**
	 * The payload for a key.
	 *
	 * @throws RolloutRefused when this site has none by that key
	 */
	public static function get(string $key): RolloutPayload {
		$entry = self::all()[$key] ?? null;
		if ($entry instanceof RolloutPayload) {
			return $entry;
		}
		if (!is_string($entry) || !class_exists($entry)) {
			throw new RolloutRefused("This site has nothing to put on a server called '{$key}'.");
		}
		$payload = new $entry();
		if (!($payload instanceof RolloutPayload)) {
			throw new RolloutRefused("'{$key}' is not a rollout payload.");
		}
		return $payload;
	}

	/** Forget the plugin declarations read so far (a test, or a plugin toggled in this process). */
	public static function forget(): void {
		self::$declared = null;
	}
}
