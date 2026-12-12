<?php
/**
 * UserFacts - what each plugin records about one user, asked in one place.
 *
 * A plugin that keeps records about users (orders, registrations, hosted
 * sites) says so once, by listing a public static method in plugin.json under
 * contracts.user_facts:
 *
 *     { "key": "store_orders", "class": "StoreUserFacts", "method": "recentOrders", "audiences": ["staff"] }
 *
 * Anything that wants to show a user's records (the mail reader's
 * correspondent panel, the support desk's assistant) calls about() and draws
 * what comes back. The asker never names the plugin that answers, and the
 * plugin never names the asker.
 *
 * Who is reading decides what may be said, so every entry lists the audiences
 * it answers and is asked for no other:
 *   - staff:  a signed-in person who may read users' personal data.
 *   - self:   the user the facts are about, or something speaking to them
 *             (the support assistant).
 * The caller vouches for the audience: it has already checked that the reader
 * is one. about() checks nothing about who is signed in.
 *
 * The method is called as method(int $user_id, string $audience, array $context)
 * and returns null for nothing to show, or
 *     ['title' => string,
 *      'rows'  => [['text' => string, 'detail' => string (optional)], ...],   most recent first
 *      'note'  => string (optional)]   one sentence a reader needs to use the rows
 * $context is what the caller knows about where it is asking from; today one
 * key, 'route', the page a user asked from. Plain text only: the caller
 * escapes it for where it is shown.
 *
 * @version 1.0
 */
class UserFacts {

	const AUDIENCES = array('staff', 'self');
	const MAX_ROWS  = 25;
	const MAX_TEXT  = 600;

	/** key => ['audiences' => string[], 'call' => callable], named in code (tests). */
	private static $offered = array();

	/**
	 * What every active plugin records about this user, for this audience.
	 *
	 * @return array list of ['key' => string, 'plugin' => string, 'title' => string,
	 *               'rows' => [['text' => string, 'detail' => string], ...], 'note' => string]
	 * @throws InvalidArgumentException for an audience this class does not name
	 */
	public static function about(int $user_id, string $audience, array $context = array()): array {
		if (!in_array($audience, self::AUDIENCES, true)) {
			throw new InvalidArgumentException("UserFacts: unknown audience '$audience'.");
		}
		if ($user_id <= 0) {
			return array();
		}
		$providers = array();
		foreach (self::$offered as $key => $offer) {
			$providers[$key] = $offer + array('plugin' => '');
		}
		try {
			foreach (PluginContracts::entries('user_facts') as $entry) {
				$key = (string)$entry['key'];
				if (!isset($providers[$key]) && ($call = PluginContracts::callableOf($entry)) !== null) {
					$providers[$key] = array('audiences' => (array)$entry['audiences'], 'call' => $call, 'plugin' => (string)$entry['_plugin']);
				}
			}
		} catch (Throwable $e) {
			error_log('[UserFacts] declared providers not read: ' . $e->getMessage());
		}
		$sections = array();
		foreach ($providers as $key => $provider) {
			if (($unknown = array_diff($provider['audiences'], self::AUDIENCES)) !== array()) {
				error_log("[UserFacts] provider '$key' lists an audience nobody asks for: " . implode(', ', $unknown));
			}
			// Default disallow: a provider is asked only for an audience it lists.
			if (!in_array($audience, $provider['audiences'], true)) {
				continue;
			}
			try {
				$section = self::section(($provider['call'])($user_id, $audience, $context));
			} catch (Throwable $e) {
				// One plugin's failure costs its own section, never the others.
				error_log("[UserFacts] provider '$key' failed: " . $e->getMessage());
				continue;
			}
			if ($section !== null) {
				$sections[] = array('key' => (string)$key, 'plugin' => $provider['plugin']) + $section;
			}
		}
		return $sections;
	}

	/** One provider's answer made regular, or null when it shows nothing. */
	private static function section($got): ?array {
		if (!is_array($got) || !isset($got['rows']) || !is_array($got['rows'])) {
			return null;
		}
		$title = self::text($got['title'] ?? '');
		$rows = array();
		foreach ($got['rows'] as $row) {
			if (count($rows) >= self::MAX_ROWS) {
				break;
			}
			$text = is_array($row) ? self::text($row['text'] ?? '') : '';
			if ($text !== '') {
				$rows[] = array('text' => $text, 'detail' => self::text($row['detail'] ?? ''));
			}
		}
		if ($title === '' || !$rows) {
			return null;
		}
		return array('title' => $title, 'rows' => $rows, 'note' => self::text($got['note'] ?? ''));
	}

	/** One line of plain text, bounded. */
	private static function text($value): string {
		if (!is_scalar($value)) {
			return '';
		}
		return mb_substr(trim((string)preg_replace('/\s+/', ' ', (string)$value)), 0, self::MAX_TEXT);
	}

	/**
	 * Name a provider in code, for a test's stand-in. Plugins declare theirs
	 * in plugin.json.
	 *
	 * @throws LogicException outside the CLI
	 */
	public static function offer(string $key, array $audiences, callable $call): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('UserFacts::offer is for test processes only.');
		}
		self::$offered[$key] = array('audiences' => $audiences, 'call' => $call);
	}

	/** Forget every provider named in code (tests). */
	public static function forget(): void {
		self::$offered = array();
	}
}
