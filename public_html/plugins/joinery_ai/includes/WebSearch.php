<?php
/**
 * WebSearch — the one place this site asks its search service, Brave.
 *
 * Two uses. The assistant's own search (WebSearchTool) gets a list of results
 * with short excerpts, results(). A program on a paired computer gets the text
 * of the pages found, pages(), because it has no other way to read one.
 *
 * What is searched for is neither stored nor logged here. How much may be spent
 * is a monthly limit in the Brave account; past it Brave refuses and pages()
 * says so.
 *
 * @version 1.0.0
 */

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

require_once(PathHelper::getComposerAutoloadPath());

class WebSearch {

	const RESULTS_URL = 'https://api.search.brave.com/res/v1/web/search';
	const PAGES_URL = 'https://api.search.brave.com/res/v1/llm/context';

	/** What one search may bring, in tokens: Brave takes no fewer, and no model here needs more. */
	const MIN_TOKENS = 1024;
	const MAX_TOKENS = 8192;

	/** The longest question Brave takes. */
	const MAX_CHARS = 600;
	const MAX_WORDS = 75;

	/** Tests put a client with prepared answers here, and do not wait. */
	public static ?Client $client = null;
	public static int $wait_ms = 1100;

	public static function key(): string {
		return trim((string)Globalvars::get_instance()->get_setting('joinery_ai_brave_search_api_key'));
	}

	/** May programs on paired computers search the web through this site? */
	public static function offered(): bool {
		return self::key() !== '' && (string)Globalvars::get_instance()->get_setting('joinery_ai_use_web_search') === '1';
	}

	/**
	 * Brave's answer to an ordinary search, as text.
	 *
	 * @throws GuzzleException when it refuses or cannot be reached
	 */
	public static function results(string $query, int $count): string {
		return self::ask(self::RESULTS_URL, array('q' => $query, 'count' => $count));
	}

	/**
	 * The pages found for $query with their text, about $tokens of it.
	 *
	 * @return array list of array(title, url, text => list of strings)
	 * @throws WebSearchException with the reason, for a person to read
	 */
	public static function pages(string $query, int $tokens): array {
		$words = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: array();
		$query = mb_substr(implode(' ', array_slice($words, 0, self::MAX_WORDS)), 0, self::MAX_CHARS);
		if ($query === '') {
			throw new WebSearchException('The search had no question.');
		}
		$ask = array('q' => $query, 'maximum_number_of_tokens' => max(self::MIN_TOKENS, min(self::MAX_TOKENS, $tokens)));
		try {
			try {
				$answer = self::ask(self::PAGES_URL, $ask);
			} catch (RequestException $e) {
				// Too many in one second, by everybody with this key: once more after it.
				if ($e->getResponse()?->getStatusCode() !== 429 || self::usedUp((string)$e->getResponse()->getBody())) {
					throw $e;
				}
				usleep(self::$wait_ms * 1000);
				$answer = self::ask(self::PAGES_URL, $ask);
			}
		} catch (RequestException $e) {
			if (!$e->hasResponse()) {
				throw new WebSearchException('Brave could not be reached.');
			}
			throw new WebSearchException(self::reason($e->getResponse()->getStatusCode(), (string)$e->getResponse()->getBody()));
		} catch (GuzzleException $e) {
			throw new WebSearchException('Brave could not be reached.');
		}
		$answer = json_decode($answer, true);
		if (!is_array($answer)) {
			throw new WebSearchException('Brave\'s answer could not be read.');
		}
		$pages = array();
		foreach ((array)($answer['grounding']['generic'] ?? array()) as $page) {
			if (!is_array($page) || !is_string($page['url'] ?? null) || $page['url'] === '') {
				continue;
			}
			$pages[] = array(
				'title' => is_string($page['title'] ?? null) ? trim($page['title']) : '',
				'url'   => $page['url'],
				'text'  => array_values(array_filter((array)($page['snippets'] ?? array()), 'is_string')),
			);
		}
		return $pages;
	}

	private static function ask(string $url, array $query): string {
		$client = self::$client ?? new Client(array('timeout' => 15, 'connect_timeout' => 5));
		return (string)$client->get($url, array(
			'headers' => array(
				'X-Subscription-Token' => self::key(),
				'Accept'               => 'application/json',
				'Accept-Encoding'      => 'gzip',
			),
			'query' => $query,
		))->getBody();
	}

	/** Is it that the searches of the month are used up? */
	private static function usedUp(string $body): bool {
		return in_array(json_decode($body, true)['error']['code'] ?? '', array('QUOTA_LIMITED', 'USAGE_LIMIT_EXCEEDED', 'CREDIT_EXHAUSTED'), true);
	}

	/** Brave's refusal in words. */
	private static function reason(int $status, string $body): string {
		$error = json_decode($body, true)['error'] ?? array();
		$code = is_string($error['code'] ?? null) ? $error['code'] : '';
		if ($status === 402 || self::usedUp($body)) {
			return 'The searches of this month are used up at Brave.';
		}
		if ($status === 401 || $code === 'SUBSCRIPTION_TOKEN_INVALID') {
			return 'Brave does not know this site\'s key.';
		}
		if ($status === 429) {
			return 'Brave is asked too often at the moment.';
		}
		return 'Brave refused (' . $status . ')' . (is_string($error['detail'] ?? null) ? ': ' . mb_substr($error['detail'], 0, 200) : '.');
	}
}

/** Why a search was not made, in words for a person. */
class WebSearchException extends Exception {}
?>
