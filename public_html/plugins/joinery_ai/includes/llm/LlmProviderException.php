<?php

/**
 * Base exception for every LLM provider. Both surfaces catch this type (never a
 * provider-specific subclass) so error handling is provider-agnostic.
 *
 * AnthropicException extends this for backward compatibility with any in-plugin
 * references; new providers throw LlmProviderException directly.
 *
 * A provider's HTTP failure carries the status as the exception code and reads
 * "<Provider> 4xx: <error type>: <the provider's message>" (or 5xx).
 *
 * @version 1.4 - a 429 is a rate limit whatever its words; 'too large' knows how a local model server says it
 * @version 1.3 - the hosted endpoint's billing refusal says the site's AI credit is used up and
 *   names "Buy more AI credit" on the hosting banner (isHostedCredit(), recordedError())
 * @version 1.2 - memberMessage(): a member's row never quotes the provider and names
 *   no settings page; 'model ... does not exist' is read from the provider's words,
 *   not the provider's label; the 404 and rate-limit texts fit a local host too
 * @version 1.1 - classify() reads the HTTP status and the provider's error type,
 *   with codes for a key without permission, an unknown model, an account out of
 *   credit and a request too large; operatorMessage() adds the provider's own
 *   words where they say what to change
 */
class LlmProviderException extends Exception {

    /**
     * The codes whose message carries the provider's own words: each is a
     * refusal about this install's key, account, model or request, and the
     * provider's sentence names the exact thing to change (a workspace header,
     * a model id, a credit balance). Network, timeout, rate-limit and server
     * failures keep the friendly text alone.
     */
    const CODES_WITH_PROVIDER_WORDS = [
        'api_auth_failed', 'api_permission_denied', 'api_model_not_found',
        'api_billing', 'api_request_too_large', 'api_request_invalid',
    ];

    /**
     * The provider label TrustedRouterProvider puts in front of its errors
     * ("Hosted AI credit 4xx: ..."). It is how a failure, and the row it was
     * recorded on, is known to come from the AI credit a site's hosting
     * includes, whose remedy is buying more credit rather than visiting a
     * provider's dashboard.
     */
    const HOSTED_PROVIDER_LABEL = 'Hosted AI credit';

    /** api_billing on the hosted endpoint, for the site's administrator. */
    const HOSTED_BILLING_MESSAGE = 'This site’s AI credit is used up. Use “Buy more AI credit” on the hosting banner to add more, or enter your own AI provider key on the Joinery AI settings page.';

    /** api_billing on the hosted endpoint, for a member. */
    const HOSTED_BILLING_MEMBER_MESSAGE = 'The assistant cannot answer right now because this site’s AI credit is used up. Let the site administrator know.';

    /** The longest stretch of the provider's message put on a row. */
    const PROVIDER_WORDS_MAX = 300;

    /**
     * Classify a provider failure into a stable code. Shared by RecipeRunner
     * (records [code] on the run) and the chat endpoints (maps to a user-facing
     * message) so both surfaces read failures the same way. Codes:
     * api_not_configured, api_network_error, api_no_response, api_auth_failed,
     * api_permission_denied, api_model_not_found, api_billing,
     * api_quota_exceeded (rate limited), api_request_too_large,
     * api_request_invalid, api_server_error.
     */
    public static function classify(Throwable $e): string {
        $msg = strtolower($e->getMessage());
        $status = (int)$e->getCode();
        $has = function (array $needles) use ($msg): bool {
            foreach ($needles as $n) {
                if (strpos($msg, $n) !== false) return true;
            }
            return false;
        };

        // Nothing was ever sent: the provider's required setting is empty, so the
        // factory refused to build it. A distinct code because the remedy is to
        // configure a setting, not to retry — every provider phrases this as
        // "<setting> is empty" (see LlmProviderFactory). Checked before the 4xx
        // branch: this failure has no HTTP status to key on.
        if (strpos($msg, 'is empty') !== false) {
            return 'api_not_configured';
        }
        // Local provider: connection refused to the configured base URL.
        if (strpos($msg, 'not reachable') !== false) {
            return 'api_network_error';
        }
        // Local provider: connected, but the model did not begin streaming within
        // the first-token bound (cold model load / overloaded host).
        if (strpos($msg, 'did not start responding') !== false) {
            return 'api_no_response';
        }
        if (strpos($msg, '4xx') !== false || ($status >= 400 && $status < 500)) {
            // Out of credit or over a spending limit. Anthropic answers a 400
            // invalid_request_error ("Your credit balance is too low"), OpenAI-style
            // hosts a 429 insufficient_quota or a 402; ahead of the status checks
            // because those statuses mean something else on their own.
            if ($status === 402 || $has(['credit balance', 'insufficient_quota', 'billing', 'spend limit', 'spending limit'])) {
                return 'api_billing';
            }
            // The key itself: Anthropic's authentication_error ("invalid x-api-key"),
            // OpenAI-style "incorrect api key" / "invalid api key" / unauthorized.
            if ($status === 401 || $has(['authentication_error', 'invalid x-api-key', 'incorrect api key',
                    'invalid api key', 'unauthorized'])) {
                return 'api_auth_failed';
            }
            // A good key that may not do this: Anthropic's permission_error, a 403.
            if ($status === 403 || $has(['permission_error', 'forbidden'])) {
                return 'api_permission_denied';
            }
            // 'model ... does not exist' only in the provider's own words: the
            // label in front ('Local model 4xx') names a model on every message.
            $said = self::providerWords($e->getMessage());
            $words = strtolower($said['words'] ?? '');
            if ($status === 404 || $has(['not_found_error', 'model not found', 'model_not_found'])
                    || preg_match('/\bmodel\b.{0,80}\bdoes not exist\b/s', $words)) {
                return 'api_model_not_found';
            }
            // Ahead of 'too many tokens', which a rate limit says too ("Too many
            // tokens, please wait before trying again").
            if ($status === 429 || $has(['rate_limit', 'rate limit', 'too many requests'])) {
                return 'api_quota_exceeded';
            }
            if ($status === 413 || $has(['request_too_large', 'prompt is too long', 'context length', 'context_length',
                    'maximum context', 'too many tokens', 'exceed_context_size', 'available context size',
                    'maximum number of tokens allowed'])) {
                return 'api_request_too_large';
            }
            return 'api_request_invalid';
        }
        if (strpos($msg, '5xx') !== false || strpos($msg, 'overloaded') !== false || $status >= 500) {
            return 'api_server_error';
        }
        if (strpos($msg, 'transport') !== false || strpos($msg, 'curl') !== false
            || strpos($msg, 'network') !== false || strpos($msg, 'timeout') !== false
            || strpos($msg, 'connection') !== false) {
            return 'api_network_error';
        }
        return 'api_server_error';
    }

    /**
     * The message to put on a failed row. A misconfiguration is reported in the
     * provider's own words: those messages are written here in the plugin, name a
     * setting rather than a value, and tell the operator exactly what to fill in.
     * A refusal about the key, account, model or request gets the friendly text
     * plus what the provider said, since that sentence names the fix ("this API
     * key is not scoped to a workspace", "your credit balance is too low").
     * Everything else keeps the friendly text; the full message still reaches the
     * worker log via the callers.
     */
    public static function operatorMessage(Throwable $e): string {
        $code = self::classify($e);
        if ($code === 'api_not_configured') {
            return $e->getMessage();
        }
        $friendly = ($code === 'api_billing' && self::isHostedCredit($e))
            ? self::HOSTED_BILLING_MESSAGE : self::friendlyMessage($code);
        if (in_array($code, self::CODES_WITH_PROVIDER_WORDS, true)) {
            $said = self::providerWords($e->getMessage());
            if ($said !== null) {
                return $friendly . ' ' . $said['provider'] . ' said: “' . $said['words'] . '”';
            }
        }
        return $friendly;
    }

    /**
     * The codes a member can do nothing about: the fix is a setting, a key or the
     * provider account, all the site administrator's. Not api_request_invalid:
     * that refusal can be the member's own input (an attachment the provider
     * will not take), and its friendly sentence blames no one.
     */
    const CODES_FOR_THE_ADMINISTRATOR = [
        'api_not_configured', 'api_network_error', 'api_auth_failed', 'api_permission_denied',
        'api_model_not_found', 'api_billing',
    ];

    /**
     * The message for a failed row a member reads. Never the provider's words:
     * a provider, or whatever answers in front of it, can put a key fragment, an
     * internal address or a proxy's error page in its message. A failure only
     * the administrator can fix says so instead of naming their settings page.
     */
    public static function memberMessage(Throwable $e): string {
        $code = self::classify($e);
        if ($code === 'api_billing' && self::isHostedCredit($e)) {
            return self::HOSTED_BILLING_MEMBER_MESSAGE;
        }
        return self::memberMessageFor($code);
    }

    /** Did this failure come from the hosted endpoint (TrustedRouterProvider)? */
    public static function isHostedCredit(Throwable $e): bool {
        return strncmp(ltrim($e->getMessage()), self::HOSTED_PROVIDER_LABEL . ' ',
            strlen(self::HOSTED_PROVIDER_LABEL) + 1) === 0;
    }

    /**
     * The error a recipe run or pipeline records: "[code] " and the provider's
     * full message, which the run page and the failure email show the owner.
     * The hosted endpoint's billing refusal leads with what to do about it,
     * since the provider's own words point at an account the site never sees.
     */
    public static function recordedError(Throwable $e): string {
        $code = self::classify($e);
        if ($code === 'api_billing' && self::isHostedCredit($e)) {
            return '[' . $code . '] ' . self::HOSTED_BILLING_MESSAGE . ' (' . $e->getMessage() . ')';
        }
        return '[' . $code . '] ' . $e->getMessage();
    }

    /** memberMessage() for a classify() code. */
    public static function memberMessageFor(string $code): string {
        if (in_array($code, self::CODES_FOR_THE_ADMINISTRATOR, true)) {
            return 'The assistant cannot answer right now because of a problem with how this site reaches its AI provider. Let the site administrator know.';
        }
        return self::friendlyMessage($code);
    }

    /**
     * The provider's name and its own sentence from a "<Provider> 4xx: ..." message,
     * without the error-type prefix ("invalid_request_error: "); null when the
     * message has no such shape.
     */
    public static function providerWords(string $message): ?array {
        if (!preg_match('/^\s*(.+?)(?:\s+API)?\s+[45]xx(?:\s*\(\d+\))?:\s*(.+)$/s', $message, $m)) {
            return null;
        }
        $words = trim(preg_replace('/^[a-z_]+_error:\s*/', '', trim($m[2])));
        if ($words === '') {
            return null;
        }
        if (mb_strlen($words) > self::PROVIDER_WORDS_MAX) {
            $words = rtrim(mb_substr($words, 0, self::PROVIDER_WORDS_MAX)) . '…';
        }
        return array('provider' => trim($m[1]), 'words' => $words);
    }

    /** A user-facing message for a classify() code (for the chat surface). */
    public static function friendlyMessage(string $code): string {
        switch ($code) {
            case 'api_not_configured':
                return 'The AI provider is not configured — a required API key or model setting is empty. Set it on the Joinery AI settings page.';
            case 'api_network_error':
                return 'Could not reach the AI provider. Check the provider settings (or that the local model server is running) and try again.';
            case 'api_no_response':
                return 'The model didn’t start responding in time — it may be loading a large model or under heavy load. Try again in a moment.';
            case 'api_auth_failed':
                return 'The AI provider did not accept the API key. Check the key on the Joinery AI settings page.';
            case 'api_permission_denied':
                return 'The AI provider accepted the API key but does not allow it to do this; the model may not be enabled for the key’s account or workspace.';
            case 'api_model_not_found':
                return 'The AI provider did not find this model, or the address the request went to. Check the model name, and for a local host its base URL.';
            case 'api_billing':
                return 'The AI provider account is out of credit or over its spending limit. Add credit or raise the limit with the provider.';
            case 'api_quota_exceeded':
                return 'The AI provider is limiting how fast requests can be sent. Wait a moment and try again.';
            case 'api_request_too_large':
                return 'This conversation is too long for the model. Start a new chat, attach less, or pick a model with a larger context.';
            case 'api_request_invalid':
                return 'The AI provider refused the request.';
            case 'api_server_error':
            default:
                return 'The AI provider returned an error. Try again in a moment.';
        }
    }
}
