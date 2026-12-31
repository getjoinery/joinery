<?php
/**
 * BlocklistSources - the category -> URL list the DNS servers block from.
 *
 * The list is data, in plugins/dns_filtering/blocklist_sources.json: each
 * category key (a filter key a block can turn on) maps to the URLs whose
 * domains that category blocks, mirrors maps one of those URLs to the other
 * addresses the same list is published at, and skip_domains names entries every
 * list carries that are never blocked (localhost and the like). The
 * resolver_snapshot action hands it to the DNS servers, which download and
 * parse the lists themselves.
 *
 * @version 1.1 - mirrors: a list's other addresses, tried in order when its own does not answer
 * @version 1.0
 */
class BlocklistSources {

	const FILE = 'plugins/dns_filtering/blocklist_sources.json';

	/**
	 * The parsed list: ['categories' => [key => [url, ...]], 'mirrors' => [url => [url, ...]],
	 * 'skip_domains' => [...]]. Categories keep the file's order; every category
	 * holds at least one URL. 'mirrors' is there only when the file names some:
	 * an empty PHP array would reach the DNS server as a JSON list, not a map.
	 *
	 * @throws BlocklistSourcesException when the file is missing or malformed —
	 *   a DNS server handed a broken list would stop refreshing, so this fails
	 *   loudly rather than returning an empty one.
	 */
	public static function load(): array {
		$path = PathHelper::getIncludePath(self::FILE);
		$raw = is_file($path) ? file_get_contents($path) : false;
		if ($raw === false) {
			throw new BlocklistSourcesException(self::FILE . ' is missing.');
		}
		return self::parse($raw);
	}

	/**
	 * Read the file's text, refusing whatever a DNS server could not use.
	 *
	 * @throws BlocklistSourcesException
	 */
	public static function parse(string $raw): array {
		$data = json_decode($raw, true);
		if (!is_array($data) || !isset($data['categories']) || !is_array($data['categories'])) {
			throw new BlocklistSourcesException(self::FILE . ' has no categories object.');
		}

		$categories = array();
		foreach ($data['categories'] as $key => $urls) {
			if (!is_string($key) || !preg_match('/^[a-z0-9_]+$/', $key)) {
				throw new BlocklistSourcesException(self::FILE . ': category key ' . json_encode($key) . ' is not a filter key.');
			}
			$categories[$key] = self::urls("category $key", $urls);
		}

		$mirrors = array();
		$listed = array_merge(array(), ...array_values($categories));
		foreach (is_array($data['mirrors'] ?? null) ? $data['mirrors'] : array() as $url => $others) {
			if (!in_array($url, $listed, true)) {
				throw new BlocklistSourcesException(self::FILE . ': mirrors names ' . json_encode($url) . ', which no category lists.');
			}
			$mirrors[$url] = self::urls("the mirrors of $url", $others);
		}

		$skip = isset($data['skip_domains']) && is_array($data['skip_domains'])
			? array_values(array_map('strtolower', $data['skip_domains']))
			: array();

		return array('categories' => $categories)
			+ ($mirrors === array() ? array() : array('mirrors' => $mirrors))
			+ array('skip_domains' => $skip);
	}

	/** A list of at least one https URL, in order. */
	private static function urls(string $what, $urls): array {
		if (!is_array($urls) || $urls === array()) {
			throw new BlocklistSourcesException(self::FILE . ": $what lists no URLs.");
		}
		foreach ($urls as $url) {
			if (!is_string($url) || strpos($url, 'https://') !== 0) {
				throw new BlocklistSourcesException(self::FILE . ": $what has a URL that is not https: " . json_encode($url));
			}
		}
		return array_values($urls);
	}
}

class BlocklistSourcesException extends Exception {}
