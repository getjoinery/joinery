<?php

/**
 * Thin HTTP client for the persona browser service (the Node+Playwright reader
 * running on the Mac — see specs/persona_browser_service.md). Reads its endpoint
 * and bearer token from settings and calls the service over the tailnet.
 *
 * The service opens a hand-logged-in Firefox profile headlessly and returns the
 * raw markup of each captured post plus the images it cached; this class
 * shuttles requests, runs the markup through FacebookFeedExtractor, and
 * normalizes the result into one of a few states the caller cares about.
 */
class PersonaBrowserClient {

    private $endpoint;
    private $token;

    public function __construct() {
        $settings = Globalvars::get_instance();
        $this->endpoint = rtrim((string)$settings->get_setting('persona_browser_endpoint'), '/');
        $this->token = (string)$settings->get_setting('persona_browser_token');
    }

    public function is_configured(): bool {
        return $this->endpoint !== '' && $this->token !== '';
    }

    /**
     * One feed read is ~100-120s of scrolling, and the service runs reads one at
     * a time per persona — so a caller that arrives while another site's hourly
     * fetch is in progress waits for that read AND its own. The wait covers two
     * reads with margin; a shorter one made the second caller time out every
     * hour while the service was busy doing exactly what it was asked.
     */
    private function http() {
        require_once(PathHelper::getComposerAutoloadPath());
        return new \GuzzleHttp\Client(['timeout' => 300, 'connect_timeout' => 5]);
    }

    /**
     * Fetch the feed for a persona.
     *
     * @return array{state:string, items:array, stories:array, url:?string, error:?string}
     *   state is one of: 'ok', 'needs_login', 'not_configured', 'unreachable'.
     *   Each item carries the full extractor shape and each story the tray-teaser
     *   shape (see FacebookFeedExtractor's docblocks); media[] are the service's
     *   cached image filenames. The service returns raw post markup;
     *   FacebookFeedExtractor turns it into these items.
     */
    public function get_feed(string $persona = 'facebook'): array {
        if (!$this->is_configured()) {
            return ['state' => 'not_configured', 'items' => [], 'stories' => [], 'url' => null, 'error' => null];
        }

        try {
            $response = $this->http()->post($this->endpoint . '/content', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->token,
                    'Content-Type'  => 'application/json',
                ],
                'body' => json_encode(['persona' => $persona]),
            ]);
        } catch (\Exception $e) {
            return ['state' => 'unreachable', 'items' => [], 'stories' => [], 'url' => null, 'error' => $e->getMessage()];
        }

        $decoded = json_decode((string)$response->getBody(), true);
        if (!is_array($decoded)) {
            return ['state' => 'unreachable', 'items' => [], 'stories' => [], 'url' => null, 'error' => 'non-JSON response'];
        }
        if (!empty($decoded['needsLogin']) || empty($decoded['loggedIn'])) {
            return ['state' => 'needs_login', 'items' => [], 'stories' => [], 'url' => $decoded['url'] ?? null, 'error' => null];
        }

        $posts = array_values(array_filter((array)($decoded['posts'] ?? []), 'is_string'));
        $media = is_array($decoded['media'] ?? null) ? $decoded['media'] : [];
        // One subprocess reads the whole capture (the parser jail, specs/parser_jail.md).
        $read = FacebookFeedExtractor::extractAll($posts, $media);
        $items = $read['items'];
        $stories = $read['stories'];

        return ['state' => 'ok', 'items' => $items, 'stories' => $stories, 'url' => $decoded['url'] ?? null, 'error' => null];
    }

    /**
     * Read one page in the Mac's Google Chrome, signed in to nothing. The
     * service opens only the hosts its config.json lists under "pageHosts".
     *
     * @param string  $url  the page's address
     * @param ?string $name a variable the page's script sets (name = '...');
     *   value is then its text as written in the page, null when it has none.
     *   Without a name, value is the whole reply.
     * @return array{state:string, status:int, url:string, value:?string, start:string, error:?string}
     *   state is 'ok' (the page answered, whatever its status), 'failed' (this
     *   page could not be read), 'unreachable' (the service did not answer) or
     *   'not_configured'. start is the head of the page's reply.
     */
    public function read_page(string $url, ?string $name = null): array {
        $answer = ['state' => 'not_configured', 'status' => 0, 'url' => $url, 'value' => null, 'start' => '', 'error' => null];
        if (!$this->is_configured()) {
            return $answer;
        }
        try {
            $response = $this->http()->post($this->endpoint . '/read', [
                'headers' => ['Authorization' => 'Bearer ' . $this->token],
                'json' => ['url' => $url, 'name' => $name],
                'timeout' => 90,
                'http_errors' => false,
            ]);
        } catch (\Exception $e) {
            return ['state' => 'unreachable', 'error' => $e->getMessage()] + $answer;
        }
        $decoded = json_decode((string)$response->getBody(), true);
        $code = $response->getStatusCode();
        if ($code !== 200 || !is_array($decoded)) {
            // 401 and 404: the service is there but has not been set up for this.
            $words = is_array($decoded) ? trim(($decoded['error'] ?? '') . ': ' . ($decoded['detail'] ?? ''), ': ') : '';
            return ['state' => $code === 500 ? 'failed' : 'unreachable', 'error' => "the service answered $code $words"] + $answer;
        }
        return [
            'state'  => 'ok',
            'status' => (int)($decoded['status'] ?? 0),
            'url'    => (string)($decoded['url'] ?? $url),
            'value'  => is_string($decoded['value'] ?? null) ? $decoded['value'] : null,
            'start'  => (string)($decoded['start'] ?? ''),
            'error'  => null,
        ];
    }

    /**
     * Download one cached media file from the service to a local path.
     * Returns true on success. Skips (returns true) if the destination exists.
     */
    public function fetch_media(string $file, string $dest_path): bool {
        if (!$this->is_configured()) return false;
        $file = basename($file);
        if ($file === '' || strpos($file, '..') !== false) return false;
        if (file_exists($dest_path)) return true;

        try {
            $response = $this->http()->get($this->endpoint . '/media/' . rawurlencode($file), [
                'headers' => ['Authorization' => 'Bearer ' . $this->token],
            ]);
        } catch (\Exception $e) {
            return false;
        }
        if ($response->getStatusCode() !== 200) return false;
        return file_put_contents($dest_path, (string)$response->getBody()) !== false;
    }
}
