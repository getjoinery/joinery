<?php
/**
 * DirectKinds - which payloads this instance serves on Joinery Direct.
 *
 * Registration is declarative, the same idiom the platform already uses for
 * settings, menus and signals. Core kinds are declared in `direct_kinds.json`;
 * a plugin lists its own under `contracts.direct_kind` in `plugin.json`:
 *
 *   "contracts": {
 *     "direct_kind": [ { "kind": "chat", "class": "ChatDirectHandler", "gate": "contacts" } ]
 *   }
 *
 * The class resolves by name and implements DirectKindHandler; with no `gate`
 * the handler supplies its own. In direct_kinds.json a kind names a handler
 * file instead (the string shorthand `"kind": "includes/XHandler.php"` works).
 * A kind is one holder's: a plugin cannot take a kind core or an earlier
 * plugin serves.
 *
 * The registry is INSTANCE CONFIGURATION, readable without loading plugin code,
 * so "does this instance serve kind X" is answerable the moment a preflight
 * arrives. A kind whose plugin is deactivated is simply absent from the served
 * set, so its preflights refuse exactly like an unknown kind's — the
 * partially-upgraded-federation behavior falls out with no special case, and the
 * refusal is request-level, issued before any handler code runs.
 *
 * A kind also declares WHO it can land on with `recipient` — a requirement over
 * the facts `DirectRecipients::resolve()` reports, judged by the framework at
 * every gate site, so no kind re-implements it and no kind can skip it:
 *
 *   (absent)        any existing recipient
 *   "owner"         a single consenting user must resolve (chat needs a person
 *                   whose conversation list the message lands in)
 *   "email_store"   email delivered here must land in a local store and only a
 *                   local store (mail declines a forwarding alias and falls back
 *                   to SMTP, which runs both legs)
 *
 * @version 1.3 - a plugin's kinds are contracts.direct_kind entries naming a class; a kind already served is not taken over
 * @version 1.2
 * @changelog 1.1 - a leading-underscore key in a registry file is a JSON
 *   comment, not a kind; left in, the served set advertised one.
 * @changelog 1.2 - declarative `recipient` requirement; an unknown requirement
 *   word makes the declaration unusable (the kind refuses as unserved) rather
 *   than silently meaning "anyone".
 */

require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectProtocol.php'));

class DirectKinds {

	/** The canned gate name a kind declares instead of writing its own. */
	const GATE_CONTACTS = 'contacts';

	/** The recipient-requirement vocabulary a kind may declare. */
	const RECIPIENT_OWNER       = 'owner';
	const RECIPIENT_EMAIL_STORE = 'email_store';

	/** @var array<string,array>|null request-scoped registry cache */
	private static $registry = null;

	/** @var array<string,DirectKindHandler> instantiated handlers, per request */
	private static $handlers = array();

	/**
	 * kind => ['handler' => path, 'gate' => name|'', 'recipient' => requirement|'', 'plugin' => name|'']
	 *
	 * Core entries first, plugin entries after. A kind already held is kept:
	 * a later plugin's entry for it is logged and left out. A plugin entry has
	 * no handler path ('handler' => ''): its class resolves by name.
	 */
	public static function served(): array {
		if (self::$registry !== null) {
			return self::$registry;
		}

		$merged = array();

		$core_file = PathHelper::getIncludePath('direct_kinds.json');
		if (is_file($core_file)) {
			$decoded = json_decode((string)file_get_contents($core_file), true);
			if (is_array($decoded)) {
				foreach ($decoded as $kind => $declaration) {
					$normalized = self::normalize($kind, $declaration, '');
					if ($normalized !== null) {
						$merged[$normalized['kind']] = $normalized;
					}
				}
			} else {
				error_log('[DirectKinds] direct_kinds.json is not valid JSON.');
			}
		}

		try {
			foreach (PluginContracts::entries('direct_kind') as $entry) {
				$normalized = self::normalize($entry['kind'], $entry, (string)$entry['_plugin']);
				if ($normalized === null) {
					continue;
				}
				if (isset($merged[$normalized['kind']])) {
					error_log('[DirectKinds] plugin "' . $entry['_plugin'] . '" lists kind "' . $normalized['kind']
						. '", which is already served; its entry is left out.');
					continue;
				}
				$merged[$normalized['kind']] = $normalized;
			}
			// An entry left out at read time is a kind this site refuses.
			foreach (PluginContracts::unusableIn('direct_kind') as $plugin_name => $why) {
				error_log("[DirectKinds] plugin '{$plugin_name}' lists Direct kinds that could not all be read; the ones left out are not served.");
			}
		} catch (\Throwable $e) {
			error_log('[DirectKinds] plugin kind registry read failed: ' . $e->getMessage());
		}

		return self::$registry = $merged;
	}

	/** Just the names, which is all the relay ever needs (it compares opaque strings). */
	public static function servedNames(): array {
		return array_keys(self::served());
	}

	public static function isServed(string $kind): bool {
		return array_key_exists(self::normalizeName($kind), self::served());
	}

	/** The declaration for one kind, or null when this instance does not serve it. */
	public static function declaration(string $kind): ?array {
		$served = self::served();
		$kind = self::normalizeName($kind);
		return $served[$kind] ?? null;
	}

	/** True when this kind uses the framework's canned contact gate. */
	public static function usesContactGate(string $kind): bool {
		$declaration = self::declaration($kind);
		return $declaration !== null && $declaration['gate'] === self::GATE_CONTACTS;
	}

	/**
	 * Can this kind land on this resolved recipient? Judged wherever the gate
	 * runs — live at Standard, at commit or unlock at the sealed tiers — and a
	 * failure folds into the gate's own decline, so it is never a third answer.
	 */
	public static function recipientAcceptable(string $kind, array $resolved): bool {
		$declaration = self::declaration($kind);
		if ($declaration === null) {
			return false;
		}
		return self::recipientMeets((string)($declaration['recipient'] ?? ''), $resolved);
	}

	/** One requirement word against one resolved-recipient fact set. */
	public static function recipientMeets(string $requirement, array $resolved): bool {
		switch ($requirement) {
			case '':
				return true;
			case self::RECIPIENT_OWNER:
				return (int)($resolved['user_id'] ?? 0) > 0;
			case self::RECIPIENT_EMAIL_STORE:
				return !empty($resolved['stores_email']);
		}
		return false;
	}

	/**
	 * The handler for one kind, instantiated once per request.
	 *
	 * Returns null when the kind is not served or its handler file is missing or
	 * does not implement the contract — all of which the caller treats as
	 * "not served", so a broken declaration degrades to a clean request-level
	 * refusal rather than a 500.
	 */
	public static function handler(string $kind): ?DirectKindHandler {
		$kind = self::normalizeName($kind);
		if (isset(self::$handlers[$kind])) {
			return self::$handlers[$kind];
		}
		$declaration = self::declaration($kind);
		if ($declaration === null) {
			return null;
		}

		$class = $declaration['class'];
		if ($declaration['plugin'] === '') {
			// A core kind names its handler file.
			$path = $declaration['handler'];
			$full = PathHelper::getIncludePath(ltrim($path, '/'));
			if (!is_file($full)) {
				error_log('[DirectKinds] handler file for kind "' . $kind . '" not found at ' . $full);
				return null;
			}
			require_once($full);
			if ($class === '' || !class_exists($class)) {
				// Fall back to the filename, which is the convention every handler
				// follows; a declaration may name the class explicitly instead.
				$class = pathinfo($path, PATHINFO_FILENAME);
			}
		}
		if (!class_exists($class) || !in_array('DirectKindHandler', class_implements($class) ?: array(), true)) {
			error_log('[DirectKinds] kind "' . $kind . '" declares ' . $class . ', which is not a DirectKindHandler.');
			return null;
		}

		return self::$handlers[$kind] = new $class();
	}

	/** Normalize one declaration; null when it is unusable. */
	private static function normalize($kind, $declaration, string $plugin): ?array {
		// JSON has no comments, so a registry file documents itself with a
		// leading-underscore key. Those are notes, not kinds: left in, the
		// served set would answer "yes, I serve _comment" to a preflight and
		// then try to load a handler from a sentence.
		if (strncmp((string)$kind, '_', 1) === 0) {
			return null;
		}
		$kind = self::normalizeName((string)$kind);
		if ($kind === '') {
			return null;
		}
		if (is_string($declaration)) {
			$declaration = array('handler' => $declaration);
		}
		if (!is_array($declaration) || ($plugin === '' ? empty($declaration['handler']) : empty($declaration['class']))) {
			error_log('[DirectKinds] kind "' . $kind . '" declares no handler; skipped.');
			return null;
		}
		$recipient = (string)($declaration['recipient'] ?? '');
		if (!in_array($recipient, array('', self::RECIPIENT_OWNER, self::RECIPIENT_EMAIL_STORE), true)) {
			// A requirement word this framework does not know cannot mean
			// "anyone" — that would drop the kind's own precondition on a typo.
			error_log('[DirectKinds] kind "' . $kind . '" declares unknown recipient requirement "'
				. $recipient . '"; skipped.');
			return null;
		}
		return array(
			'kind'      => $kind,
			'handler'   => (string)($declaration['handler'] ?? ''),
			'class'     => (string)($declaration['class'] ?? ''),
			'gate'      => (string)($declaration['gate'] ?? ''),
			'recipient' => $recipient,
			'plugin'    => $plugin,
		);
	}

	private static function normalizeName(string $kind): string {
		$kind = strtolower(trim($kind));
		return preg_match('/^[a-z0-9_]{1,32}$/', $kind) ? $kind : '';
	}

	/** Drop the registry cache. Tests only — plugin activation changes it. */
	public static function resetForTests(): void {
		self::$registry = null;
		self::$handlers = array();
	}
}
