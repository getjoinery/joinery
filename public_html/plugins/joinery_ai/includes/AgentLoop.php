<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ToolContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RiskHeuristic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/LlmProviderInterface.php'));

/**
 * Bounded tool-use loop shared by every AI surface. Given a provider, a
 * system prompt, the conversation so far, and a tool allow-list, it drives
 * build-params → createMessage → dispatch tool calls → feed results back, up
 * to max_iterations or until the per-turn token budget is spent.
 *
 * Surface-specific behavior is reached through the context, never baked in:
 *   - shouldContinue(): per-iteration guard (recipe = kill-flag + wall clock;
 *     chat = per-turn timeout). Returns {stop_reason, detail} to halt or null.
 *   - queuesWrites()/enqueueProposedAction(): the deferred-write boundary
 *     (specs/implemented/ai_action_queue.md). On an interactive surface a mutating call
 *     never executes in the turn — it is queued for the owner's approval and
 *     the model receives a "queued" tool result, so the conversation
 *     continues. False for recipes, so the hook is inert and every call runs
 *     exactly as the recipe runner always has.
 *   - heldContent(): what the run holds. Every finished call is reported to it,
 *     and once it holds both content of this site and text somebody outside
 *     wrote, a web call waits for the person (approverPresent()) or is refused.
 *   - beginToolCall()/finishToolCall(): durable per-call audit.
 *
 * Returns an array:
 *   assistant_text, earlier_texts, input_tokens, output_tokens,
 *   cache_write_tokens, cache_read_tokens, messages (updated), stop_reason,
 *   detail, provider_exception.
 * assistant_text is the last step's text: a recipe's output. earlier_texts is
 *   what the model wrote beside its tool calls; reply() joins them for a person
 *   who watched the answer appear (chat, support desk).
 * stop_reason is one of: end_turn, max_iterations, token_budget, refusal,
 *   tool_errors, provider_error, or any reason the context's shouldContinue()
 *   returns (cancelled, wall_clock). 'cancelled' also arises mid-stream when the
 *   context's shouldAbort() halts a generation (the provider reports 'aborted',
 *   mapped to cancelled here) — one user-cancel signal, two stopping points.
 *   'provider_error' is a provider that would not answer: the tokens the turn's
 *   earlier calls spent travel with the result, detail is what a run records
 *   (LlmProviderException::recordedError()), and provider_exception is the
 *   exception itself, for a surface that words the failure its own way.
 */
class AgentLoop {

    /** Floor on the output tokens allowed for one model response, used when the
     *  catalog names no per-model ceiling.
     *
     *  This used to be a pair of constants selected by provider identity, both
     *  set to the same number, chosen as a lowest common denominator BECAUSE the
     *  code could not see which model it was talking to. The catalog can, so the
     *  real ceiling comes from the resolved model's own default and this is only
     *  the fallback. Sized to hold a reasoning pass plus a full answer, since
     *  reasoning models spend output tokens thinking before they answer. The
     *  turn-wide budget is enforced separately via $token_budget. */
    const PER_CALL_MAX_TOKENS = 16000;

    /** Abort the turn if this many consecutive iterations return a tool error. */
    const CONSECUTIVE_TOOL_ERROR_LIMIT = 3;

    // --- model-control resolution (shared by ChatRunner and RecipeRunner) ---
    // Every knob resolves most-specific-wins: the row's own value, else the
    // plugin-setting default, else a floor. Kept here so both surfaces resolve
    // identically and a scheduled run is steered like an interactive chat.

    /** row → setting → null. Empty/NULL at both levels yields null (provider default). */
    public static function resolveFloat($row_value, $setting_value): ?float {
        $v = ($row_value === null || $row_value === '') ? $setting_value : $row_value;
        return ($v === null || $v === '') ? null : (float)$v;
    }

    /** row → setting → floor, as an int with a hard minimum. */
    public static function resolveInt($row_value, $setting_value, int $floor): int {
        $v = ($row_value === null || $row_value === '') ? $setting_value : $row_value;
        return max($floor, (int)$v);
    }

    /** row → setting → 'off', validated against the level ladder. */
    public static function resolveThinkingLevel($row_value, $setting_value): string {
        $v = ($row_value === null || $row_value === '') ? $setting_value : $row_value;
        $v = strtolower((string)$v);
        return isset(AiModelRequirement::THINKING_LEVELS[$v]) ? $v : 'off';
    }

    /**
     * A finished run as a reply to the person who watched it stream: everything the
     * model wrote, step by step. A model may answer and call one more tool in the
     * same breath, and its last step alone would lose that answer. When it ended
     * without a last word, $note says why, unless it simply had nothing to add.
     */
    public static function reply(array $result, string $note): string {
        $said = $result['earlier_texts'] ?? [];
        $text = (string)($result['assistant_text'] ?? '');
        if (trim($text) !== '') $said[] = $text;
        elseif (!$said || ($result['stop_reason'] ?? '') !== 'end_turn') $said[] = $note;
        return implode("\n\n", $said);
    }

    /** Short display label for a model id, sized for a one-line status
     *  ("accounts/fireworks/models/glm-5p2" → "glm-5p2"). */
    public static function modelShortLabel(string $model): string {
        $label = trim($model);
        $slash = strrpos($label, '/');
        if ($slash !== false) $label = substr($label, $slash + 1);
        return $label !== '' ? $label : 'the model';
    }

    public static function run(
        AiModelResolution $resolution,
        array $system,
        array $messages,
        array $allowed_tools,
        ToolContext $context,
        int $max_iterations,
        int $token_budget,
        ?float $temperature = null,
        ?float $top_p = null,
        ?array $thinking = null
    ): array {
        $model = $resolution->modelId();
        // Every tool in this loop answers a model on this endpoint: what it
        // reads may travel only as far as its source allows (a mail domain's
        // AI consent, ModelQueryExecutor).
        $context->setEndpointTrust($resolution->trust());
        $thinking = $thinking ?? $resolution->thinkingDirective();
        $tool_schemas = RecipeToolRegistry::schemasFor($allowed_tools);
        foreach (RecipeToolRegistry::unknown($allowed_tools) as $unknown_name) {
            $context->appendToolCall([
                'name'     => $unknown_name,
                'note'     => 'tool not found in registry; ignored',
                'is_error' => true,
            ]);
        }

        $in = 0; $out = 0; $cw = 0; $cr = 0;
        // $in sums every call in the loop — right for cost, wrong for describing the
        // context window. $baseline_in is the FIRST call's prompt: system prompt +
        // the whole conversation + this turn's message, before any tool result joins
        // it. That is the conversation's own size, it grows every turn, and it is
        // what the context badge reports.
        $baseline_in = null;
        $consecutive_tool_errors = 0;
        $assistant_text = '';
        $earlier_texts = [];
        $provider_exception = null;
        $stop_reason = 'max_iterations';
        $detail = 'iteration budget exhausted at ' . $max_iterations . ' iterations';

        for ($iter = 0; $iter < $max_iterations; $iter++) {
            // Surface-specific continuation guard (recipe: kill flag, then
            // wall clock). Token budget is shared, so it lives here.
            $halt = $context->shouldContinue();
            if ($halt !== null) {
                $stop_reason = $halt['stop_reason'];
                $detail = $halt['detail'] ?? '';
                break;
            }
            // Budget caps *generated* (output) tokens per turn — its documented
            // meaning ("max output tokens per turn"). Counting input here would
            // conflate the budget with the size of the (cached) system prompt:
            // a large model-schema catalog would exhaust the budget before the
            // model could reply at all. Input/total cost is bounded separately
            // by the per-call cap and the monthly CostGuard ceilings.
            if ($out >= $token_budget) {
                $stop_reason = 'token_budget';
                $detail = 'output token budget exhausted';
                break;
            }

            $params = [
                'model'      => $model,
                'max_tokens' => $resolution->maxOutputTokens(self::PER_CALL_MAX_TOKENS),
                'system'     => $system,
                'messages'   => $messages,
            ];
            if (!empty($tool_schemas)) {
                $params['tools'] = $tool_schemas;
            }
            // Model-control knobs, set once and forwarded per provider. Omitted
            // keys mean "use the provider/server default" — so the default path
            // is unchanged. See the chat-model-control spec.
            if ($temperature !== null) $params['temperature'] = $temperature;
            if ($top_p !== null)       $params['top_p'] = $top_p;
            // The thinking DIRECTIVE, decided once by the resolver against the
            // chosen model's declared capability. Providers translate it into
            // their own wire field and never consult a table of model names, so
            // there is no second catalog to disagree with the first.
            $params['thinking'] = $thinking;

            // One provider call path: always stream. The context's emitText is
            // the sink — chat forwards it to the live partial-row writer; recipes
            // no-op it, so this is transparent to the autonomous surface.
            // send() may fail over to an approved sibling before the first token
            // arrives; $model is re-read each iteration so the status line and
            // the request agree about what is running.
            $context->noteActivity('Waiting for ' . self::modelShortLabel($model) . '…'
                . ($iter > 0 ? ' (step ' . ($iter + 1) . ')' : ''));
            try {
                $response = $resolution->send($params, [$context, 'emitText'], [$context, 'shouldAbort']);
            } catch (LlmProviderException $e) {
                // The calls before this one were paid for, so the turn ends with
                // its totals and does not throw them away.
                $provider_exception = $e;
                $stop_reason = 'provider_error';
                $detail = LlmProviderException::recordedError($e);
                break;
            }
            $model = $resolution->modelId();

            $usage = $response['usage'] ?? [];
            // A cached prompt reports its tokens split across input/cache_read, so
            // this one call's true prompt size is their sum.
            if ($baseline_in === null) {
                $baseline_in = (int)($usage['input_tokens'] ?? 0)
                             + (int)($usage['cache_read_input_tokens'] ?? 0)
                             + (int)($usage['cache_creation_input_tokens'] ?? 0);
            }
            $in += (int)($usage['input_tokens'] ?? 0);
            $out += (int)($usage['output_tokens'] ?? 0);
            $cw += (int)($usage['cache_creation_input_tokens'] ?? 0);
            $cr += (int)($usage['cache_read_input_tokens'] ?? 0);

            $api_stop = $response['stop_reason'] ?? '';
            $content  = $response['content'] ?? [];

            $tool_uses = [];
            $iter_text = '';
            foreach ($content as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $iter_text .= ($block['text'] ?? '');
                } elseif (($block['type'] ?? '') === 'tool_use') {
                    $tool_uses[] = $block;
                }
            }

            // The provider aborted this generation mid-stream because the context's
            // shouldAbort() went true (the user hit Cancel). Keep whatever text
            // streamed and stop the turn as cancelled. This MUST precede the
            // end_turn branch: an aborted stream carries no tool_uses, so that
            // branch would otherwise misread it as a normal completion.
            if ($api_stop === 'aborted') {
                $assistant_text = $iter_text;
                $stop_reason = 'cancelled';
                $detail = 'cancelled by user';
                break;
            }

            // Before the end_turn branch too: a refusal usually carries no tool
            // call, and read there it would pass for a finished, empty answer.
            if ($api_stop === 'refusal') {
                $assistant_text = $iter_text;
                $stop_reason = 'refusal';
                $detail = 'Model refused: ' . ($iter_text ?: '(no message)');
                break;
            }

            if ($api_stop === 'end_turn' || empty($tool_uses)) {
                $assistant_text = $iter_text;
                $stop_reason = 'end_turn';
                $detail = '';
                break;
            }

            if (trim($iter_text) !== '') {
                $earlier_texts[] = trim($iter_text);
                $context->emitText("\n\n");   // the next step's text is a paragraph of its own
            }

            // Append assistant turn, then build a user turn of tool_result
            // blocks for the next iteration. Normalize tool_use.input so an
            // empty {} from the API doesn't round-trip as a JSON [] (PHP
            // assoc-decode collapses {} into [] which json_encode emits as
            // an array — Anthropic then rejects with "Input should be an
            // object").
            $messages[] = ['role' => 'assistant', 'content' => self::normalizeAssistantContent($content)];

            // Dispatch the batch. Read tools run in order; on a surface that
            // defers writes (interactive chat) every mutating call — and every
            // web call that must be asked about first (RiskHeuristic::
            // asksBeforeSending()) — is QUEUED for the
            // owner's approval instead of executing: the model gets a "queued"
            // tool result and the turn continues, so a hostile message's best
            // possible outcome is a proposal the owner saw and declined
            // (specs/implemented/ai_action_queue.md, the hot-turn egress
            // approval spec). An agent recipe that reads content written by
            // other people queues the same way (security_inventory S16); its
            // own workspace is the one write it keeps inline (executesInline).
            // A recipe that reads nothing outside runs its writes inline. A web
            // call that must be asked about is refused in every recipe: nobody is
            // there to approve it, and by the time they did the run that wanted
            // the page would be over.
            $held_both = $context->heldContent()->mixed();
            $tool_result_blocks = [];
            $iter_had_error = false;
            foreach ($tool_uses as $tu) {
                // Only the tools this run offered run. The registry knows every
                // tool of every plugin, and a model that names one it was not
                // offered (from a transcript, a fetched page, a guess) must get
                // a refusal, not the tool: a chat with Web search off would
                // otherwise still fetch a URL by naming fetch_url.
                if (!in_array((string)($tu['name'] ?? ''), $allowed_tools, true)) {
                    $tool_result_blocks[] = self::refuseUnoffered($tu, $context);
                    $iter_had_error = true;
                    continue;
                }
                $asks_first = RiskHeuristic::asksBeforeSending($tu, $held_both);
                if ($context->queuesWrites()
                        && ($asks_first ? $context->approverPresent() : RiskHeuristic::isMutating($tu))
                        && !$context->executesInline((string)($tu['name'] ?? ''))) {
                    // Queued for the owner's approval. A SUCCESSFUL enqueue is
                    // not an error, but a FAILED one (e.g. no vault to seal the
                    // proposal to) comes back is_error and must count toward the
                    // abort limit exactly like an execution failure — otherwise
                    // a model retrying an unqueueable call spins for the whole
                    // iteration budget instead of aborting after a few tries.
                    $result_block = $context->enqueueProposedAction($tu);
                    $tool_result_blocks[] = $result_block;
                    if (!empty($result_block['is_error'])) $iter_had_error = true;
                    continue;
                }
                if ($asks_first) {
                    // Policy refusal on an autonomous run. The block carries
                    // is_error so the model stops retrying, but this is NOT a
                    // tool failure: it must not feed the consecutive-error abort,
                    // or a run that legitimately continues "with the data already
                    // available" would be killed after three refusals.
                    $tool_result_blocks[] = self::refuseWebCall($tu, $context);
                    continue;
                }
                $result_block = self::executeToolUse($tu, $context);
                $tool_result_blocks[] = $result_block;
                if (!empty($result_block['is_error'])) $iter_had_error = true;
            }

            if ($iter_had_error) {
                $consecutive_tool_errors++;
                if ($consecutive_tool_errors >= self::CONSECUTIVE_TOOL_ERROR_LIMIT) {
                    $stop_reason = 'tool_errors';
                    $detail = 'consecutive_tool_failures: aborting after ' . $consecutive_tool_errors
                            . ' iterations of tool errors';
                    break;
                }
            } else {
                $consecutive_tool_errors = 0;
            }

            $messages[] = ['role' => 'user', 'content' => $tool_result_blocks];
        }

        return [
            'assistant_text'     => $assistant_text,
            'earlier_texts'      => $earlier_texts,
            'input_tokens'       => $in,
            'context_tokens'     => (int)($baseline_in ?? 0),
            'output_tokens'      => $out,
            'cache_write_tokens' => $cw,
            'cache_read_tokens'  => $cr,
            'messages'           => $messages,
            'stop_reason'        => $stop_reason,
            'detail'             => $detail,
            'provider_exception' => $provider_exception,
            // The operative context window: the smaller of the catalog's
            // nominal figure and what the host is actually serving right now.
            // Colors the per-reply context number by how close it is to the
            // limit. Best-effort — null when neither number is available.
            'context_window'     => $resolution->usableContext(),
            'model'              => $resolution->servedBy(),
            'endpoint'           => $resolution->endpointKey(),
        ];
    }

    /**
     * Execute a single tool call that the owner has approved out-of-band (an
     * approved queued action — ActionQueue::resolve()), through the same
     * audited path the loop uses, so approval re-runs every guard the tool
     * always runs. Returns the tool_result block.
     */
    public static function executeApproved(array $tool_use, ToolContext $ctx): array {
        return self::executeToolUse($tool_use, $ctx);
    }

    /**
     * A web call that a person would have to see first, in a run where nobody is
     * there to ask: refused before any validator or HTTP client is touched, and
     * the run continues. Audited like every other call outcome.
     */
    private static function refuseWebCall(array $tool_use, ToolContext $ctx): array {
        $name = $tool_use['name'] ?? '';
        $why = SealedEgressGuard::egressGated() ? 'protected (sealed) content has been read'
            : 'this run has read both content of this site and text written by somebody outside it';
        $msg = "'$name' is not available for the rest of this run: $why, and nobody is here to "
             . 'approve what would be sent out. Do not retry it; continue with '
             . 'the data already available.';
        $ctx->heldContent()->noteRefused();
        // Audit through the begin/finish lifecycle, not a one-shot appendToolCall:
        // on a recipe run those methods flush rcr_tool_calls immediately, so an
        // attempted exfiltration is durably recorded before the next provider
        // call. appendToolCall() only buffers in memory — a run OOM-killed right
        // after the refusal would leave no trace of the exact event this audit
        // trail exists to capture.
        $started = gmdate('Y-m-d H:i:s.u');
        $ctx->beginToolCall([
            'name'           => $name,
            'input'          => $tool_use['input'] ?? [],
            'started_time'   => $started,
            'completed_time' => null,
            'is_error'       => false,
            'output'         => null,
            'duration_ms'    => null,
        ]);
        $ctx->finishToolCall([
            'name'           => $name,
            'input'          => $tool_use['input'] ?? [],
            'started_time'   => $started,
            'completed_time' => gmdate('Y-m-d H:i:s.u'),
            'is_error'       => true,
            'output'         => 'refused: ' . $why . ', and nobody is here to approve a web call',
            'duration_ms'    => 0,
        ]);
        return ['type' => 'tool_result', 'tool_use_id' => $tool_use['id'] ?? '',
            'content' => $msg, 'is_error' => true];
    }

    /**
     * A call to a tool this run did not offer: refused before anything is
     * looked up, and audited, so a model reaching for a tool it was not given
     * leaves a trace. A surface that wants to know which tools were reached
     * for reads the trace.
     */
    private static function refuseUnoffered(array $tool_use, ToolContext $ctx): array {
        $name = (string)($tool_use['name'] ?? '');
        $msg = "Tool '$name' is not available here. Use only the tools you were given.";
        $now = gmdate('Y-m-d H:i:s.u');
        $ctx->appendToolCall([
            'name'           => $name,
            'input'          => $tool_use['input'] ?? [],
            'started_time'   => $now,
            'completed_time' => $now,
            'is_error'       => true,
            'output'         => 'refused: not offered in this run',
            'duration_ms'    => 0,
        ]);
        return ['type' => 'tool_result', 'tool_use_id' => $tool_use['id'] ?? '',
            'content' => $msg, 'is_error' => true];
    }

    private static function normalizeAssistantContent(array $content): array {
        foreach ($content as &$block) {
            if (($block['type'] ?? '') === 'tool_use') {
                if (!isset($block['input']) || (is_array($block['input']) && empty($block['input']))) {
                    $block['input'] = new stdClass();
                }
            }
        }
        return $content;
    }

    private static function executeToolUse(array $tool_use, ToolContext $ctx): array {
        $block = self::runToolUse($tool_use, $ctx);
        // An error counts as well: its words can quote what the tool read.
        $ctx->heldContent()->noteCall((string)($tool_use['name'] ?? ''), (array)($tool_use['input'] ?? []), $block['content']);
        return $block;
    }

    private static function runToolUse(array $tool_use, ToolContext $ctx): array {
        $name = $tool_use['name'] ?? '';
        $id   = $tool_use['id']   ?? '';
        $input = $tool_use['input'] ?? [];
        $started = microtime(true);

        // Record a "started but not completed" entry before the call (the
        // context flushes it to the DB so the dispatcher reaper can name the
        // last call that started if the run hangs). The completion fields are
        // filled in and handed back through finishToolCall() once the call
        // returns.
        $entry = [
            'name'           => $name,
            'input'          => $input,
            'started_time'   => gmdate('Y-m-d H:i:s.u'),
            'completed_time' => null,
            'is_error'       => false,
            'output'         => null,
            'duration_ms'    => null,
        ];
        $ctx->beginToolCall($entry);

        $finish = function (string $content, bool $is_error) use (&$entry, $ctx, $started): void {
            $entry['completed_time'] = gmdate('Y-m-d H:i:s.u');
            $entry['is_error']       = $is_error;
            $entry['output']         = $content;
            $entry['duration_ms']    = (int)((microtime(true) - $started) * 1000);
            $ctx->finishToolCall($entry);
        };

        $tool = RecipeToolRegistry::get($name);
        if ($tool === null) {
            $msg = "Tool '$name' is not available to this recipe.";
            $finish($msg, true);
            return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $msg, 'is_error' => true];
        }

        try {
            $result = $tool->execute(is_array($input) ? $input : [], $ctx);
        } catch (Exception $e) {
            $msg = get_class($e) . ': ' . $e->getMessage();
            $finish($msg, true);
            return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $msg, 'is_error' => true];
        } catch (Error $e) {
            // A fault in the tool's own code ends this call, not the run. What it
            // says names files and types, which are the log's to hold.
            error_log("AgentLoop: tool '$name' failed: " . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $msg = "The tool '$name' failed with an internal error, which is logged on this site.";
            $finish($msg, true);
            return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $msg, 'is_error' => true];
        }

        // A tool result is normally text, but a tool may return content BLOCKS
        // (an image/document, e.g. view_attachment handing back a full PDF) by
        // setting content to an array. Those pass through to the tool_result
        // verbatim; the audit trail stores a short text summary, never the blob.
        $is_error = false;
        $result_content = '';                 // string or block-array → tool_result
        $audit = '';                          // always a string → trace/output
        if (is_array($result)) {
            $is_error = !empty($result['is_error']);
            $rc = $result['content'] ?? '';
            if (is_array($rc)) {
                $result_content = $rc;
                $audit = self::summarizeBlocks($rc);
            } else {
                $result_content = (string)$rc;
                $audit = $result_content;
            }
        } else {
            $result_content = (string)$result;
            $audit = $result_content;
        }

        $finish($audit, $is_error);

        $block = ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $result_content];
        if ($is_error) $block['is_error'] = true;
        return $block;
    }

    /** A one-line text summary of a tool's returned content blocks, for the audit
     *  trail (which stores text, not a base64 payload). */
    private static function summarizeBlocks(array $blocks): string {
        $parts = [];
        foreach ($blocks as $b) {
            $t = $b['type'] ?? '?';
            if ($t === 'text') {
                $parts[] = 'text(' . mb_strlen((string)($b['text'] ?? '')) . ' chars)';
            } elseif ($t === 'image' || $t === 'document') {
                $mt = $b['source']['media_type'] ?? '';
                $parts[] = $t . ($mt !== '' ? "($mt)" : '');
            } else {
                $parts[] = (string)$t;
            }
        }
        return '[returned content blocks: ' . implode(', ', $parts) . ']';
    }

}
