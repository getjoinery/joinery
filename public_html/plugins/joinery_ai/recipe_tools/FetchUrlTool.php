<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeRunContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/QueueableToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ProposedActionFacts.php'));
// Its file also declares the exceptions caught below.
require_once(PathHelper::getIncludePath('includes/SafeHttpClient.php'));

/**
 * Fetch a URL and return readable text.
 *
 * The page is fetched with SafeHttpClient: every hop is checked and pinned (5
 * redirects at most), and the transfer stops at the size limit, which counts
 * unpacked bytes.
 *
 * The page's bytes are never opened here. This class downloads and converts
 * the charset; FetchUrlReader turns the HTML into text inside the parser jail
 * (DocumentText::parseWith(), specs/parser_jail.md), where libxml2 runs as a
 * user that holds nothing. Reader-mode escalation and the full-page flatten
 * both live there.
 *
 * @version 1.3 - a page naming a charset nobody knows is read by what its bytes look like, and plain text with a byte
 *                that is no text comes back with that byte replaced, not empty
 * @version 1.2 - the page is fetched with SafeHttpClient, which stops at the limit
 * @version 1.1 - the DOM work moves to FetchUrlReader, behind the jail
 *
 * Queueable (hot-turn egress approval): on a hot turn the URL itself is the
 * egress channel, so the call queues and the card shows the COMPLETE literal
 * URL — wrapped, never truncated, because smuggled data would sit in the
 * cut-off tail.
 */
class FetchUrlTool implements RecipeToolInterface, QueueableToolInterface {

    public function renderProposedAction(array $input): array {
        $url = trim((string)($input['url'] ?? ''));
        $host = '';
        if ($url !== '') {
            $parts = @parse_url($url);
            $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
        }
        $lines = ['Fetch a web page from ' . ($host !== '' ? $host : '(no host)')];
        $lines = array_merge($lines, ProposedActionFacts::verbatim('URL', $url));
        $mode = strtolower(trim((string)($input['mode'] ?? '')));
        if ($mode === 'full') $lines[] = 'Mode: full page text';
        return $lines;
    }

    const MAX_REDIRECTS = 5;
    const MAX_BODY_BYTES = 2 * 1024 * 1024;     // 2 MB raw download cap
    const MAX_OUTPUT_CHARS = 50000;              // cap returned text to keep tokens bounded
    const TIMEOUT = 15;
    const CONNECT_TIMEOUT = 5;

    public static function name(): string {
        return 'fetch_url';
    }

    public static function description(): string {
        return 'Fetch a URL and return its readable content. Two modes: '
             . 'mode="reader" (default) returns just the main article as clean '
             . 'Markdown — headings, lists, tables, and links survive; navigation, '
             . 'ads, cookie banners, scripts, and styles are removed. This is the '
             . 'token-cheap view and the right choice almost always. mode="full" '
             . 'returns the whole page flattened to plain text — use it only for '
             . 'pages that are not a single article (search results, link hubs, '
             . 'directory/index pages, dashboards) where the main-content view would '
             . 'discard what you need. Reader mode automatically falls back to a '
             . 'page\'s embedded data (JSON-LD / framework JSON / OpenGraph) for '
             . 'JavaScript-rendered pages, and then to full-page text, when the '
             . 'visible content is empty — you do not need to request that. Use this '
             . 'after web_search to read full page contents. Returns up to 50,000 '
             . 'characters. Only http(s) URLs to public hosts are allowed; private '
             . 'and local addresses are blocked for safety.';
    }

    public static function inputSchema(): array {
        return [
            'type' => 'object',
            'properties' => [
                'url' => [
                    'type' => 'string',
                    'description' => 'The full http(s) URL to fetch.',
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => ['reader', 'full'],
                    'description' => 'How to extract the page. "reader" (default): '
                        . 'main article only, as Markdown. "full": entire page as '
                        . 'flat text — only for non-article pages (search results, '
                        . 'link hubs, indexes).',
                ],
            ],
            'required' => ['url'],
        ];
    }

    public function execute(array $input, ToolContext $ctx) {
        $url = trim((string)($input['url'] ?? ''));
        if ($url === '') {
            return ['content' => 'fetch_url error: empty URL.', 'is_error' => true];
        }
        $mode = strtolower(trim((string)($input['mode'] ?? 'reader')));
        if ($mode !== 'full') $mode = 'reader';

        try {
            return $this->fetchWithRedirects($url, $mode);
        } catch (UnsafeUrlException $e) {
            return ['content' => 'fetch_url blocked: ' . $e->getMessage(), 'is_error' => true];
        } catch (Exception $e) {
            return ['content' => 'fetch_url error: ' . $e->getMessage(), 'is_error' => true];
        }
    }

    private function fetchWithRedirects(string $url, string $mode = 'reader') {
        $response = (new SafeHttpClient([
            'allow_redirects'    => true,
            'max_redirects'      => self::MAX_REDIRECTS,
            'connect_timeout'    => self::CONNECT_TIMEOUT,
            'timeout'            => self::TIMEOUT,
            'max_response_bytes' => self::MAX_BODY_BYTES,
            'keep_partial'       => true,
            'unpack'             => true,
            'user_agent'         => 'Joinery AI Recipe Runner / fetch_url',
        ]))->get($url, ['Accept' => 'text/html,application/xhtml+xml,text/plain;q=0.9,*/*;q=0.8']);
        if ($response->status >= 400) {
            throw new Exception('HTTP ' . $response->status . ' from ' . $response->final_url);
        }
        return self::extractReadableBody($response, $response->final_url, $mode);
    }

    private static function extractReadableBody(SafeHttpResponse $response, string $url, string $mode = 'reader'): string {
        $body = $response->body;

        $content_type = strtolower($response->header('Content-Type'));
        $is_html = strpos($content_type, 'html') !== false;

        $charset = self::detectCharset($content_type, $body);
        if ($charset && $charset !== 'utf-8') {
            $body = DocumentText::toUtf8($body, $charset);
        }

        // Note carried into the output: raw-download cap is independent of mode.
        $note = '';
        if ($response->truncated) {
            $note .= "\n…(raw body capped at " . self::MAX_BODY_BYTES . " bytes; later content not shown)";
        }

        // Non-HTML (JSON, plain text, CSV, …) bypasses extraction in either mode.
        if (!$is_html) {
            // A download cut at the limit can end inside a character.
            return self::cap("Source: $url\n\n", self::collapseWhitespace(mb_scrub($body, 'UTF-8')), $note);
        }

        // HTML opens in the jail: reader mode (visible DOM walk → embedded-data
        // harvest → full strip) and full mode both run in FetchUrlReader.
        $r = DocumentText::parseWith('FetchUrlReader', $body, ['mode' => $mode]);
        if ($r['status'] !== DocumentText::OK && $r['status'] !== DocumentText::EMPTY) {
            throw new Exception('the page could not be read: ' . (string)$r['detail']);
        }
        $answer = json_decode($r['text'], true);
        $text = is_array($answer) && isset($answer['text']) ? (string)$answer['text'] : '';
        $tier_note = is_array($answer) && isset($answer['note']) ? (string)$answer['note'] : '';
        return self::cap("Source: $url\n\n", $text, $tier_note . $note);
    }

    /**
     * Apply the output cap and assemble the final block. Truncation is marked
     * inside the text region; any tier/raw note follows it.
     */
    private static function cap(string $header, string $text, string $note): string {
        if (mb_strlen($text) > self::MAX_OUTPUT_CHARS) {
            $text = mb_substr($text, 0, self::MAX_OUTPUT_CHARS)
                  . "\n…(truncated at " . self::MAX_OUTPUT_CHARS . " chars)";
        }
        return $header . $text . $note;
    }

    private static function detectCharset(string $content_type, string $body): ?string {
        if (preg_match('#charset=([\w-]+)#i', $content_type, $m)) {
            return strtolower($m[1]);
        }
        if (preg_match('#<meta[^>]*charset=["\']?([\w-]+)#i', substr($body, 0, 4096), $m)) {
            return strtolower($m[1]);
        }
        return null;
    }

    private static function collapseWhitespace(string $text): string {
        $text = preg_replace("/[ \t]+/u", ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

}
