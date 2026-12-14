<?php

/**
 * Looks for an AI server already running on this site's own server.
 *
 * Asks each port a local model server usually listens on for its model list
 * (GET /v1/models, which Ollama, LM Studio, llama.cpp, vLLM and the rest all
 * answer) and reports the ones that answered with a list. Only this server's
 * own loopback address is asked, and only the fixed ports below, so the scan
 * cannot be pointed anywhere. Nothing is saved: the setup wizard's AI step
 * shows what was found and the owner saves the address they choose.
 *
 * @version 1.0
 */
class AiLocalDetect {

    /** Port => what usually listens there. Asked in this order. */
    const PORTS = [
        11434 => 'Ollama',
        1234  => 'LM Studio',
        8080  => 'llama.cpp or LocalAI',
        8000  => 'vLLM',
        1337  => 'Jan',
        5000  => 'text-generation-webui',
        5001  => 'KoboldCpp',
        4891  => 'GPT4All',
    ];

    /** How many model names one found server reports back. */
    const MAX_NAMES = 8;

    /** @var callable|null test substitute for HTTP: fn(string $url): ?array */
    private static $transport = null;

    /**
     * Substitute the HTTP transport, for tests. The callable takes the URL and
     * returns ['status' => int, 'body' => string], or null when nothing
     * answered. Returns the previous one.
     */
    public static function useTransport(?callable $transport): ?callable {
        $prev = self::$transport;
        self::$transport = $transport;
        return $prev;
    }

    /** The address a port's server is saved under. */
    public static function urlFor(int $port): string {
        return 'http://localhost:' . $port . '/v1';
    }

    /**
     * Every port that answered with a model list, in PORTS order:
     * ['url', 'name', 'count', 'models' (up to MAX_NAMES ids)]. A server that
     * answers with an empty list is reported too: it is there, with nothing
     * pulled yet. Never throws.
     */
    public static function scan(): array {
        $found = [];
        foreach (self::PORTS as $port => $name) {
            $url = self::urlFor($port);
            $res = self::http($url . '/models');
            if ($res === null || (int)$res['status'] < 200 || (int)$res['status'] >= 300) continue;
            $data = json_decode((string)$res['body'], true);
            if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) continue;
            $ids = [];
            foreach ($data['data'] as $m) {
                $id = is_array($m) ? trim((string)($m['id'] ?? '')) : '';
                if ($id !== '' && stripos($id, 'embed') === false && !in_array($id, $ids, true)) $ids[] = $id;
            }
            $found[] = [
                'url'    => $url,
                'name'   => $name,
                'count'  => count($ids),
                'models' => array_slice($ids, 0, self::MAX_NAMES),
            ];
        }
        return $found;
    }

    private static function http(string $url): ?array {
        if (self::$transport !== null) {
            return (self::$transport)($url);
        }
        try {
            require_once(PathHelper::getComposerAutoloadPath());
            // A closed port on this server refuses at once; the limits are for
            // a port something else holds open without answering.
            $http = new GuzzleHttp\Client(['timeout' => 2, 'connect_timeout' => 1]);
            $res = $http->request('GET', $url, ['http_errors' => false, 'allow_redirects' => false]);
            return ['status' => $res->getStatusCode(), 'body' => substr((string)$res->getBody(), 0, 262144)];
        } catch (Throwable $e) {
            return null;
        }
    }
}
