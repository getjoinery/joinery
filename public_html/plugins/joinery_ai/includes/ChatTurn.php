<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversations_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversation_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatRunner.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatAsync.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatSeal.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/LlmProviderException.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/PairedHostProvider.php'));
require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));

/**
 * The turn-execution half of chat: run one turn onto the assistant
 * placeholder row, roll up token totals, and mark failure/title. Shared by
 * the web AJAX endpoints (views/admin/chat_send.php) and the /api/v1 chat
 * actions so both surfaces run a turn identically — one place owns the
 * finalize sequence, no drift between them. Mutating tool calls never
 * execute inside a turn: they land on the owner's approval queue
 * (specs/implemented/ai_action_queue.md) and resolve out-of-band.
 */
class ChatTurn {

    /**
     * Run one turn and write the result onto the pre-created placeholder row,
     * then roll up the conversation token totals. Any failure marks the row
     * FAILED with an error the poller surfaces. Never echoes.
     */
    public static function runAndFinalize(AiConversation $conversation, int $uid,
            AiConversationMessage $assistant_msg): void {
        $sealed = ChatSeal::isProtectedLevel($conversation->get('aic_security_level'));
        $stamper = ChatAsync::activityStamper($assistant_msg);
        $stamper('Starting…');
        $unreachable = self::reachabilityError($conversation);
        if ($unreachable !== null) {
            ChatAsync::log('[chat] preflight unreachable: ' . $unreachable);
            self::markFailed($assistant_msg, self::isOperator($conversation)
                ? LlmProviderException::friendlyMessage('api_network_error')
                : LlmProviderException::memberMessageFor('api_network_error'));
            return;
        }
        try {
            // A person is waiting: a paired computer takes this before background work.
            $turn = PairedHostProvider::asInteractive(function () use ($conversation, $uid, $assistant_msg, $sealed, $stamper) {
                return ChatRunner::runTurn($conversation, $uid, (int)$assistant_msg->key,
                    ChatAsync::streamSink($assistant_msg, '', $sealed,
                        (int)$conversation->get('aic_owner_user_id')), $stamper);
            });
        } catch (LlmProviderException $e) {
            self::providerFailed($conversation, $assistant_msg, $e);
            return;
        } catch (Throwable $e) {
            ChatAsync::log('[chat] turn failed on message #' . (int)$assistant_msg->key . ': '
                . get_class($e) . ': ' . $e->getMessage());
            self::markFailed($assistant_msg, 'The assistant could not complete this turn.');
            return;
        }

        $result = $turn['result'];
        $ctx    = $turn['context'];

        // What the turn spent, on the row and the conversation however it ended:
        // a turn that failed part way still paid for the calls before that.
        $usage = self::usageColumns($result);
        self::rollupUsage($conversation, $usage['aim_input_tokens'] + $usage['aim_cache_read_tokens']
            + $usage['aim_cache_write_tokens'], $usage['aim_output_tokens']);

        // Confinement backstop. Sealed content is only meant to be opened in a
        // protected chat (the read executor excludes sealed rows otherwise), but a
        // residual vector — an action that itself decrypts — could still turn a
        // standard turn hot. A hot turn on a non-protected conversation cannot
        // persist the plaintext reply the guard would refuse, so fail it cleanly
        // with guidance rather than crashing or writing a half-sealed transcript.
        // Message kept short (< the guard's 64-char plaintext threshold) so the
        // failure itself writes even while hot.
        if (!$sealed && SealedEgressGuard::isHot()) {
            self::markFailed($assistant_msg, 'Protected content needs a private chat.', $usage);
            return;
        }

        if (($result['stop_reason'] ?? '') === 'provider_error') {
            self::providerFailed($conversation, $assistant_msg, $result['provider_exception'], $usage);
            return;
        }

        // Operational columns, written with the content by ChatSeal::finalizeTurn()
        // (which seals the content on a protected chat, window open or not).
        $cols = $usage;
        $cols['aim_context_used']  = (int)($result['context_tokens'] ?? 0);
        if (isset($result['context_window']) && $result['context_window'] !== null) {
            $cols['aim_context_window'] = (int)$result['context_window'];
        }
        // A user Cancel (between steps or mid-stream) funnels to stop_reason
        // 'cancelled' — persist the terminal CANCELLED state, keeping whatever
        // partial answer already streamed (resolveAssistantText returns it, or a
        // short "Cancelled" marker when nothing streamed).
        $cols['aim_status']        = (($result['stop_reason'] ?? '') === 'cancelled')
            ? AiConversationMessage::STATUS_CANCELLED
            : AiConversationMessage::STATUS_COMPLETE;
        $cols['aim_activity']      = null;
        // Clear the request flag on every finalize path so a cancel that arrived
        // just after the turn settled never leaves a stale "please stop" on the row.
        $cols['aim_cancel_requested'] = false;
        try {
            ChatSeal::finalizeTurn($conversation, (int)$assistant_msg->key,
                ChatRunner::resolveAssistantText($result), $ctx->toolCalls(), $cols);
        } catch (Throwable $e) {
            // Defensive: a content write the egress write-guard refuses (a hot turn
            // that slipped past the backstop above) must not surface as a 500.
            ChatAsync::log('[chat] finalize write refused on message #'
                . (int)$assistant_msg->key . ': ' . $e->getMessage());
            self::markFailed($assistant_msg, 'Could not save this turn.', $usage);
            return;
        }
        ChatAsync::clearScratch((int)$assistant_msg->key);   // the sealed content now lives in aim_content
    }

    /** What a loop result spent, as the message row's columns. */
    private static function usageColumns(array $result): array {
        return [
            'aim_input_tokens'       => (int)($result['input_tokens'] ?? 0),
            'aim_output_tokens'      => (int)($result['output_tokens'] ?? 0),
            'aim_cache_read_tokens'  => (int)($result['cache_read_tokens'] ?? 0),
            'aim_cache_write_tokens' => (int)($result['cache_write_tokens'] ?? 0),
            'aim_cost_estimate'      => self::costOf($result),
        ];
    }

    /** The turn failed because the provider would not answer: logged in the
     *  provider's words, and put on the row in the reader's. */
    private static function providerFailed(AiConversation $conversation, AiConversationMessage $msg,
            LlmProviderException $e, array $usage = []): void {
        ChatAsync::log('[chat] provider error (' . LlmProviderException::classify($e)
            . ') on message #' . (int)$msg->key . ': ' . $e->getMessage());
        self::markFailed($msg, self::isOperator($conversation)
            ? LlmProviderException::operatorMessage($e)
            : LlmProviderException::memberMessage($e), $usage);
    }

    /** A loop result's price at the catalog rates of the model that answered:
     *  0 for a catalog model that declares no cost (it is free), null for a model
     *  the catalog does not know, so the monthly cap counts it rather than
     *  reading an unknown price as free. */
    public static function costOf(array $result): ?float {
        try {
            if (AiEndpointRegistry::model((string)($result['model'] ?? '')) === null) {
                return null;
            }
            return AiModelResolution::costFor((string)($result['model'] ?? ''), [
                'input_tokens'                => (int)($result['input_tokens'] ?? 0),
                'output_tokens'               => (int)($result['output_tokens'] ?? 0),
                'cache_creation_input_tokens' => (int)($result['cache_write_tokens'] ?? 0),
                'cache_read_input_tokens'     => (int)($result['cache_read_tokens'] ?? 0),
            ]);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Add a turn's tokens to the conversation totals and bump its update time.
     *  A targeted UPDATE, so a rename landing mid-turn is never overwritten by
     *  this instance's stale copy of the title. */
    private static function rollupUsage(AiConversation $conversation, int $in, int $out): void {
        AiConversation::updateColumns((int)$conversation->key, [
            'aic_total_input_tokens'  => (int)$conversation->get('aic_total_input_tokens') + $in,
            'aic_total_output_tokens' => (int)$conversation->get('aic_total_output_tokens') + $out,
            'aic_update_time'         => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * A fast pre-turn reachability probe of the conversation's provider, so an
     * offline or sleeping local model server fails the turn in a couple of seconds
     * instead of stalling the full streaming call. Returns the probe's diagnostic
     * message when the host is unreachable, or null when reachable / no probe
     * applies (cloud providers). A provider that can't even be constructed returns
     * null — the real call's exception path surfaces that with its own message.
     */
    private static function reachabilityError(AiConversation $conversation): ?string {
        try {
            // Probe the endpoint this turn will actually run on. Resolving here
            // is deliberate and outside the run's one-resolution rule: this is a
            // separate decision made before the turn starts, and its only output
            // is a diagnostic string. The turn itself resolves once, in drive().
            $resolution = AiModelResolver::tryResolve(
                AiModelRequirementBuilder::forConversation($conversation));
            return $resolution === null ? null : $resolution->provider()->reachabilityProbe();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Whether the conversation's owner administers this site: an administrator's
     * failed row names the fix, with the provider's own words; a member's does not.
     */
    private static function isOperator(AiConversation $conversation): bool {
        $owner = (int)$conversation->get('aic_owner_user_id');
        if ($owner <= 0) {
            return false;
        }
        try {
            return Access::allows(Access::staffLevel(), (int)(new User($owner, TRUE))->get('usr_permission'));
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Settle the row as failed with $error. $usage: what the turn spent before it did (usageColumns()). */
    public static function markFailed(AiConversationMessage $msg, string $error, array $usage = []): void {
        // Seals the error on a protected conversation (it may echo provider detail);
        // writeFailure resolves the conversation itself and writes plain for Standard.
        ChatSeal::writeFailure($msg, $error, [
            'aim_status'           => AiConversationMessage::STATUS_FAILED,
            'aim_activity'         => null,
            'aim_cancel_requested' => false,   // no stale flag on a settled row (§5)
        ] + $usage);
        ChatAsync::clearScratch((int)$msg->key);
    }

    /** A short thread title derived from the first user message. */
    public static function deriveTitle(string $message): string {
        $t = trim(preg_replace('/\s+/', ' ', $message));
        if (mb_strlen($t) > 60) $t = mb_substr($t, 0, 57) . '…';
        return $t !== '' ? $t : 'New chat';
    }

    public static function decodeTrace($value): array {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($value) ? $value : [];
    }
}
