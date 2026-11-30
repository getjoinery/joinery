<?php
use GuzzleHttp\Client;

/**
 * Venice AI provider.
 *
 * Venice exposes an OpenAI-compatible /chat/completions endpoint, so this
 * rides OpenAiCompatibleProvider's wire translation. What it adds:
 *
 *   - venice_parameters.include_venice_system_prompt = false on every
 *     request. Venice otherwise prepends a system prompt of its own beside
 *     ours, and recipes and chat are written against our prompt alone.
 *   - thinking off also sets venice_parameters.disable_thinking, Venice's own
 *     switch, beside reasoning_effort "none".
 *
 * Which Venice models are used, and why only its private ones, is declared in
 * plugins/joinery_ai/ai_endpoints.json (the venice endpoint's _models_note).
 *
 * @version 1.0
 */
class VeniceProvider extends OpenAiCompatibleProvider {

    const DEFAULT_BASE_URL = 'https://api.venice.ai/api/v1';
    const DEFAULT_MODEL    = 'openai-gpt-oss-120b';

    /**
     * @param string      $api_key  Venice key, sent as a Bearer token
     * @param string      $base_url defaults to the public Venice endpoint
     * @param string      $model    fallback model; each request names its own
     * @param int         $timeout  per-call read timeout (remote, fast)
     * @param Client|null $http     injectable for tests
     */
    public function __construct(string $api_key, string $base_url = self::DEFAULT_BASE_URL,
            string $model = self::DEFAULT_MODEL, int $timeout = 120, ?Client $http = null) {
        if ($api_key === '') {
            throw new LlmProviderException(
                'Venice API key is empty. Configure joinery_ai_venice_api_key.'
            );
        }
        if ($base_url === '') $base_url = self::DEFAULT_BASE_URL;
        if ($model === '')    $model = self::DEFAULT_MODEL;
        parent::__construct($base_url, $model, $api_key, $timeout, $http);
    }

    public function id(): string {
        return 'venice';
    }

    /** Remote cloud host — no local-style pre-flight probe; the real call handles transport errors. */
    public function reachabilityProbe(): ?string {
        return null;
    }

    /** A cloud API's first token is prompt; the per-call timeout governs. */
    protected function firstTokenTimeoutSeconds(): int {
        return 0;
    }

    /** reasoning_effort as the base sends it; thinking off also flips Venice's own switch. */
    protected function applyReasoning(array &$request, array $directive): void {
        parent::applyReasoning($request, $directive);
        if (empty($directive['enabled'])) {
            $request['venice_parameters']['disable_thinking'] = true;
        }
    }

    /** Our system prompt only: Venice adds one of its own unless told not to. */
    protected function applyProviderFields(array &$request): void {
        $request['venice_parameters']['include_venice_system_prompt'] = false;
    }

    protected function providerLabel(): string {
        return 'Venice';
    }

    protected function unreachableMessage(): string {
        return "Venice API not reachable at {$this->base_url} (connection error)";
    }
}
