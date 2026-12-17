<?php

/**
 * The models the operator's own server serves, as last reported by it.
 *
 * The local endpoint lists whatever its server answers, kept in one managed
 * setting (the snapshot) so a page never waits on the server and a sleeping
 * server changes nothing: an answer replaces the snapshot, no answer keeps it.
 * refresh() asks; a scheduled task calls it every cron tick and the Test
 * action calls it first. Everything else only reads.
 *
 * What the server lists is graded local trust (ai_endpoints.json), so the
 * refresh keeps out what would make that untrue or unsafe: Ollama's cloud
 * models, ids another endpoint already declares, and models that cannot chat.
 * A reference entry may still lower a listed model's trust to cloud
 * (AiEndpointRegistry::gradeHostModel()).
 *
 * See specs/joinery_ai_local_model_autodetect.md.
 *
 * @version 1.2 - answering(): whether the server answered its last check, kept in joinery_ai_local_answering
 * @version 1.1 - lastRefreshAnswered(): whether the last refresh heard the server, so a caller can
 *   tell a kept list from a fresh one
 * @version 1.0
 */
class AiLocalModels {

    const SNAPSHOT_SETTING = 'joinery_ai_local_models_seen';
    const OFFER_SETTING    = 'joinery_ai_local_offer_model';
    const ANSWERING_SETTING = 'joinery_ai_local_answering';
    const MAX_MODELS       = 200;

    /** @var array|null per-request memo of the stored snapshot */
    private static $snapshot = null;

    /** @var bool did the last refresh() get a model list from the server */
    private static $answered = false;

    /** @var callable|null test substitute for HTTP: fn(string $method, string $url, array $opts): ?array */
    private static $transport = null;

    /**
     * Substitute the HTTP transport, for tests. The callable takes
     * (method, url, ['json' => ?array, 'headers' => array]) and returns
     * ['status' => int, 'body' => string], or null when the server could not
     * be reached (connect failure or timeout). Returns the previous one.
     */
    public static function useTransport(?callable $transport): ?callable {
        $prev = self::$transport;
        self::$transport = $transport;
        return $prev;
    }

    public static function clearCache(): void {
        self::$snapshot = null;
    }

    /** The address as stored, without a trailing slash; '' when local is off. */
    public static function baseUrl(): string {
        return rtrim(trim((string)Globalvars::get_instance()->get_setting('joinery_ai_local_base_url')), '/');
    }

    /** The stored snapshot, whatever address it was taken from, or null. */
    private static function stored(): ?array {
        if (self::$snapshot === null) {
            $raw = (string)Globalvars::get_instance()->get_setting(self::SNAPSHOT_SETTING);
            $data = $raw === '' ? null : json_decode($raw, true);
            self::$snapshot = is_array($data) ? $data : [];
        }
        return self::$snapshot ?: null;
    }

    /**
     * The snapshot for the current address, or null. A snapshot taken from
     * another address is never shown: changing the address must not keep
     * offering the old server's models.
     */
    public static function current(): ?array {
        $base = self::baseUrl();
        if ($base === '') return null;
        $snap = self::stored();
        if ($snap === null || (string)($snap['base_url'] ?? '') !== $base) return null;
        return $snap;
    }

    /** The current snapshot's models, keyed by id, in snapshot order. */
    public static function models(): array {
        $out = [];
        foreach ((array)(self::current()['models'] ?? []) as $m) {
            $id = is_array($m) ? trim((string)($m['id'] ?? '')) : '';
            if ($id !== '' && !isset($out[$id])) $out[$id] = $m;
        }
        return $out;
    }

    /** Does the current address have models? What "own machine is set up" means. */
    public static function hasModels(): bool {
        return count(self::models()) > 0;
    }

    /**
     * A model's mechanical facts from the snapshot, in probeFacts()' shape, or
     * null when the server did not report them (the endpoint's defaults apply).
     */
    public static function factsFor(string $id): ?array {
        $m = self::models()[$id] ?? null;
        if (!is_array($m) || !array_key_exists('tools', $m)) return null;
        $facts = [
            'tools'       => (bool)$m['tools'],
            'thinking'    => (string)($m['thinking'] ?? 'none'),
            'attachments' => ['vision' => !empty($m['vision']), 'document' => false],
        ];
        if ((int)($m['context'] ?? 0) > 0) $facts['context'] = (int)$m['context'];
        return $facts;
    }

    // ================= asking the server =================

    /**
     * Ask the server what it serves and store the answer when it changed.
     *
     * Ids an endpoint with a fixed model list declares are never taken: the
     * local endpoint comes first in the catalog, so a proxy listing
     * claude-opus-5-5 would otherwise take that name, and requests meant for
     * Anthropic would go to the proxy, graded local.
     * Returns the snapshot now in force for the current address (the old one
     * when the server did not answer), or null when local is off or nothing
     * has ever answered. Never throws.
     */
    public static function refresh(): ?array {
        self::$answered = false;
        try {
            $snap = self::doRefresh();
        } catch (Throwable $e) {
            error_log('AiLocalModels::refresh: ' . $e->getMessage());
            $snap = self::current();
        }
        if (self::baseUrl() !== '') {
            self::noteAnswering(self::$answered);
        }
        return $snap;
    }

    /**
     * Did the server answer the last time it was asked? Its list is kept while
     * it does not (it may be asleep), so this is what tells a server that is
     * there from one that is not: a model a paired computer also serves goes
     * to the paired computer while this is false (AiEndpointRegistry).
     */
    public static function answering(): bool {
        return (string)Globalvars::get_instance()->get_setting(self::ANSWERING_SETTING) !== '0';
    }

    /** Keep the answer to answering(); written only when it changes. */
    private static function noteAnswering(bool $answered): void {
        if ($answered === self::answering()) return;
        try {
            Setting::put(self::ANSWERING_SETTING, $answered ? '1' : '0');
            AiEndpointRegistry::clearCache();
        } catch (Throwable $e) {
            error_log('AiLocalModels::noteAnswering: ' . $e->getMessage());
        }
    }

    private static function doRefresh(): ?array {
        $base = self::baseUrl();
        if ($base === '') return null;
        $root = preg_replace('#/v1$#', '', $base);
        $old = self::current();
        $old_by_digest = [];
        foreach ((array)($old['models'] ?? []) as $m) {
            if (is_array($m) && (string)($m['digest'] ?? '') !== '') $old_by_digest[(string)$m['digest']] = $m;
        }

        $tags = self::http('GET', $root . '/api/tags');
        // Unreachable: keep what we have. Never fall back on a timeout — the
        // fallback cannot see Ollama's cloud markers, so a slow Ollama must not
        // be re-read through it.
        if ($tags === null) return $old;

        $list = self::decodeList($tags, 'models');
        if ($list !== null) {
            $models = self::fromOllama($list, $root, $old_by_digest);
            $source = 'ollama';
        } else {
            $headers = [];
            $key = trim((string)Globalvars::get_instance()->get_setting('joinery_ai_local_api_key'));
            if ($key !== '') $headers['Authorization'] = 'Bearer ' . $key;
            $res = self::http('GET', $base . '/models', ['headers' => $headers]);
            $list = $res === null ? null : self::decodeList($res, 'data');
            if ($list === null) return $old;
            $models = self::fromOpenAi($list);
            $source = 'openai';
        }

        $models = self::order($models);
        $models = array_slice($models, 0, self::MAX_MODELS);
        self::store(['base_url' => $base, 'source' => $source, 'models' => $models]);
        self::$answered = true;
        return self::current();
    }

    /** Did the last refresh() get a model list from the server? False when it
     *  kept the list it had (no answer, or an answer that was not a list). */
    public static function lastRefreshAnswered(): bool {
        return self::$answered;
    }

    /** The list under $key in a 2xx JSON answer, or null when it is not one. */
    private static function decodeList(array $res, string $key): ?array {
        if ((int)$res['status'] < 200 || (int)$res['status'] >= 300) return null;
        $data = json_decode((string)$res['body'], true);
        if (!is_array($data) || !isset($data[$key]) || !is_array($data[$key])) return null;
        return $data[$key];
    }

    /** An /api/tags model list, kept to local chat models, with their facts. */
    private static function fromOllama(array $list, string $root, array $old_by_digest): array {
        $declared = AiEndpointRegistry::fixedModelIds();
        $out = [];
        foreach ($list as $m) {
            if (!is_array($m)) continue;
            $name = trim((string)($m['name'] ?? $m['model'] ?? ''));
            if ($name === '' || self::isOllamaCloud($m, $name)) continue;
            $id = preg_replace('/:latest$/i', '', $name);
            if (isset($declared[$id])) continue;
            $digest = (string)($m['digest'] ?? '');

            $caps = isset($m['capabilities']) && is_array($m['capabilities'])
                ? array_map('strval', $m['capabilities']) : null;
            if ($caps !== null && !in_array('completion', $caps, true)) continue;

            // A model already seen keeps its facts; only a new digest costs an
            // /api/show (its context, and its capabilities on an Ollama whose
            // list does not carry them).
            if ($digest !== '' && isset($old_by_digest[$digest]) && array_key_exists('tools', $old_by_digest[$digest])) {
                $entry = $old_by_digest[$digest];
                $entry['id'] = $id;
            } else {
                $show = self::show($root, $name);
                if ($caps === null) $caps = $show['capabilities'];
                if ($caps === null || !in_array('completion', $caps, true)) continue;
                $entry = [
                    'id'       => $id,
                    'digest'   => $digest,
                    'tools'    => in_array('tools', $caps, true),
                    'thinking' => in_array('thinking', $caps, true) ? 'optional' : 'none',
                    'vision'   => in_array('vision', $caps, true),
                    'context'  => $show['context'],
                ];
            }
            if (!isset($out[$id])) $out[$id] = $entry;
        }
        return array_values($out);
    }

    /** A model Ollama runs on ollama.com rather than on this server. */
    private static function isOllamaCloud(array $m, string $name): bool {
        if (!empty($m['remote_host']) || !empty($m['remote_model'])) return true;
        return (bool)preg_match('/[-:]cloud$/i', $name);
    }

    /** One /api/show: ['capabilities' => ?array, 'context' => ?int]. */
    private static function show(string $root, string $name): array {
        $res = self::http('POST', $root . '/api/show', ['json' => ['model' => $name]]);
        $data = ($res !== null && (int)$res['status'] === 200) ? json_decode((string)$res['body'], true) : null;
        if (!is_array($data)) return ['capabilities' => null, 'context' => null];
        $caps = isset($data['capabilities']) && is_array($data['capabilities'])
            ? array_map('strval', $data['capabilities']) : null;
        return ['capabilities' => $caps, 'context' => AiEndpointRegistry::contextFromShow($data)];
    }

    /** A /v1/models list: ids only, embedding models left out. */
    private static function fromOpenAi(array $list): array {
        $declared = AiEndpointRegistry::fixedModelIds();
        $out = [];
        foreach ($list as $m) {
            $id = is_array($m) ? trim((string)($m['id'] ?? '')) : '';
            if ($id === '' || stripos($id, 'embed') !== false || isset($out[$id]) || isset($declared[$id])) continue;
            $out[$id] = ['id' => $id];
        }
        return array_values($out);
    }

    /**
     * Measured reference entries first, then research, then ladder-graded,
     * each by id. Catalog order is a recipe's last tie-break, so a model
     * nobody has rated never displaces a measured one by sorting first.
     */
    private static function order(array $models): array {
        $rank = ['measured' => 0, 'research' => 1];
        usort($models, function ($a, $b) use ($rank) {
            $ea = AiEndpointRegistry::referenceEntryFor((string)$a['id']);
            $eb = AiEndpointRegistry::referenceEntryFor((string)$b['id']);
            $ra = $rank[(string)($ea['basis'] ?? '')] ?? 2;
            $rb = $rank[(string)($eb['basis'] ?? '')] ?? 2;
            return $ra <=> $rb ?: strcmp((string)$a['id'], (string)$b['id']);
        });
        return $models;
    }

    /** Write the snapshot and the offer model, each only when it changed. */
    private static function store(array $snap): void {
        $json = json_encode($snap, JSON_UNESCAPED_SLASHES);
        if ($json !== (string)Globalvars::get_instance()->get_setting(self::SNAPSHOT_SETTING)) {
            Setting::put(self::SNAPSHOT_SETTING, $json);
        }
        AiEndpointRegistry::clearCache();   // also clears this class's memo
        self::$snapshot = $snap;

        $offer = self::offerModel();
        if ($offer !== (string)Globalvars::get_instance()->get_setting(self::OFFER_SETTING)) {
            Setting::put(self::OFFER_SETTING, $offer);
        }
    }

    /**
     * Seed the snapshot from the operator's typed list, for the upgrade: the
     * local endpoint must not have zero models until the server first answers.
     * Ids as typed, no facts (the endpoint's defaults apply). The first real
     * answer replaces it.
     */
    public static function seedFromTyped(string $typed): bool {
        $base = self::baseUrl();
        if ($base === '' || self::stored() !== null) return false;
        $models = [];
        foreach (array_map('trim', explode(',', $typed)) as $id) {
            if ($id !== '' && !isset($models[$id])) $models[$id] = ['id' => $id];
        }
        if (!$models) return false;
        // Typed order is kept: the operator chose it, and it was the tie-break.
        self::store(['base_url' => $base, 'source' => 'typed', 'models' => array_values($models)]);
        return true;
    }

    /**
     * The one local model a browser is offered (Mailbox's device AI): the site
     * default when the server lists it and chat shows it, else the first the
     * chat shows, else ''. Only a model graded local: a cloud-only name a
     * proxy lists is never offered as the person's own.
     */
    public static function offerModel(): string {
        $ids = array_keys(self::models());
        $visible = array_values(array_filter($ids, function ($id) {
            $entry = AiEndpointRegistry::model((string)$id);
            return $entry !== null && (string)$entry['trust'] === AiModelRequirement::TRUST_LOCAL
                && !AiEndpointRegistry::isKnownBasic((string)$id);
        }));
        $default = trim((string)Globalvars::get_instance()->get_setting('joinery_ai_default_model'));
        if ($default !== '' && in_array($default, $visible, true)) return $default;
        return (string)($visible[0] ?? '');
    }

    private static function http(string $method, string $url, array $opts = []): ?array {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $opts + ['json' => null, 'headers' => []]);
        }
        try {
            require_once(PathHelper::getComposerAutoloadPath());
            $http = new GuzzleHttp\Client(['timeout' => 3, 'connect_timeout' => 2]);
            $req = ['http_errors' => false, 'headers' => (array)($opts['headers'] ?? [])];
            if (isset($opts['json'])) $req['json'] = $opts['json'];
            $res = $http->request($method, $url, $req);
            return ['status' => $res->getStatusCode(), 'body' => (string)$res->getBody()];
        } catch (Throwable $e) {
            return null;
        }
    }
}
