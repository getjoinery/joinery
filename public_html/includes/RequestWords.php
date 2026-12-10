<?php
/**
 * RequestWords — the query words a plugin acts on.
 *
 * A plugin that must act when a page address carries a word (the store's
 * ?coupon=CODE) declares it in plugin.json under contracts.request_word:
 *
 *   { "word": "coupon", "class": "ShoppingCart", "method": "capture_coupon_word" }
 *
 * The method is public and static and takes the word's value as a string. It
 * is called once per routed web request, and only when the address carries
 * the word: no plugin code runs on a request that does not. A word belongs to
 * the first active plugin that declares it. Whatever the method prints is
 * thrown away, and a method that throws is logged and does not stop the page.
 *
 * @version 1.0
 */
class RequestWords {

	/** Call the declared method of every word this request's address carries. */
	public static function run(): void {
		if (empty($_GET)) {
			return;
		}
		// Nothing here may stop the page: a declaration that cannot be read, or a
		// class that does not load, costs the word its effect and is logged.
		try {
			foreach (PluginContracts::entries('request_word') as $entry) {
				$word = $entry['word'];
				if (!isset($_GET[$word]) || !is_string($_GET[$word])) {
					continue;
				}
				$method = PluginContracts::callableOf($entry);
				if ($method === null) {
					continue;
				}
				ob_start();
				try {
					$method($_GET[$word]);
				} catch (Throwable $e) {
					error_log("[RequestWords] plugin '{$entry['_plugin']}', word '{$word}': " . $e->getMessage());
				}
				ob_end_clean();
			}
		} catch (Throwable $e) {
			error_log('[RequestWords] not run: ' . $e->getMessage());
		}
	}
}
