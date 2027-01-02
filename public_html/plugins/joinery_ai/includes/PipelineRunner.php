<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipes_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipe_item_log_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeRunContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/PipelineJobRegistry.php'));
require_once(PathHelper::getIncludePath('includes/DescriptorValidator.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/AiPromptBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/AgentLoop.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/LlmProviderInterface.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // declares VaultLockedException

/**
 * Item-pipeline execution mode: PHP drives, the model judges one item at a
 * time in a fresh exchange, platform-validated output, platform-managed
 * idempotency. See specs/joinery_ai_item_pipeline.md for the full design.
 *
 * Returns the same result shape AgentLoop::run() returns (assistant_text,
 * input_tokens, output_tokens, cache_write_tokens, cache_read_tokens,
 * messages, stop_reason, detail) so RecipeRunner's existing
 * finishFromResult() maps it onto the run's terminal state unchanged:
 *   end_turn / max_iterations -> success (assistant_text is always non-empty
 *     here, even with zero items, so this never falls into "incomplete")
 *   cancelled     -> admin hit Stop mid-batch
 *   token_budget  -> output token budget exhausted
 *   tool_errors   -> 3 consecutive items without a usable verdict, or a fault
 *     of our own; what was spent until then travels with the result
 *   deadline      -> the slice's time was up, or the owner's vault closed
 *   provider_error -> the provider stopped answering mid-drain; the items
 *     already judged and the tokens already spent travel with the result
 *
 * @version 1.6 - one item never ends the run: what cannot be read, stored or fits no model is
 *   logged and passed over, and whatever throws, the tokens spent go back with the result
 * @version 1.5 - a provider that fails on the second try of an item no longer loses the tokens of the first
 * @version 1.4 - an item the model declines is skipped at once; a retry after an empty answer sends no empty turn
 * @version 1.3 - a provider failure is recorded with LlmProviderException::recordedError()
 * @version 1.2
 * @changelog 1.2 - systemText(): the system prompt as text, public, for a run
 *   in the person's own browser (specs/fortress_mail_device_ai.md § R5)
 * @changelog 1.1 - the system prompt states the current date/time in the
 *   owner's timezone, so a judge asked about "past" events has a today
 */
class PipelineRunner {

    /** One try, one retry with the specific validator error appended — never
     *  more. A verdict that's still invalid on retry skips the item rather
     *  than looping forever on the same bad response. */
    const MAX_VERDICT_ATTEMPTS = 2;

    /** Abort the run if this many consecutive items fail to produce a valid
     *  verdict. Same ceiling AgentLoop uses for consecutive tool errors. */
    const CONSECUTIVE_ITEM_ERROR_LIMIT = 3;

    public static function run(
        AiModelResolution $resolution,
        Recipe $recipe,
        RecipeRunContext $ctx,
        int $max_iterations,
        int $token_budget,
        ?float $temperature,
        ?float $top_p,
        ?array $thinking = null,
        ?float $deadline = null
    ): array {
        $thinking = $thinking ?? $resolution->thinkingDirective();
        $job = PipelineJobRegistry::get((string)$recipe->get('rcp_pipeline_job'));
        $config = DescriptorValidator::coerce($job->configDescriptor(), Recipe::decodeSourceConfig($recipe));
        $verdict_descriptor = $job->verdictDescriptor();
        $system = self::buildSystem($recipe, $job, $ctx);

        // What the binding does NOT cover right now (a revoked grant, a
        // disabled mailbox) — rendered on the tally so coverage never shrinks
        // silently. A note failure must not cost the run itself.
        try {
            $coverage_notes = $job->coverageNotes($config, $recipe);
        } catch (\Throwable $e) {
            $coverage_notes = [];
        }

        $in = 0; $out = 0; $cw = 0; $cr = 0;
        $consecutive_errors = 0;
        $tally = [];
        $items_done = 0;

        // Is the owner's vault window one this run had and has lost? A sealed
        // item can also be unreadable with the window open (it waits to be
        // sealed to the owner's new key), and that is no ordinary end.
        $owner_id = (int)$recipe->get('rcp_owner_user_id');
        $scope = $job->requiresVaultScope($config);
        $had_window = $scope !== null && VaultUnlock::isOpen($owner_id, $scope);

        while ($items_done < $max_iterations) {
            if ($ctx->isKillRequested()) {
                return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
                    'cancelled', 'cancelled by admin');
            }
            if ($out >= $token_budget) {
                return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
                    'token_budget', 'output token budget exhausted');
            }
            // In-window slice bound (specs/in_window_deferred_work.md). Checked
            // BEFORE starting an item, never inside one: an in-flight model call
            // cannot be cut off cleanly, so a slice may overrun by one item.
            if ($deadline !== null && microtime(true) >= $deadline) {
                return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
                    'deadline', 'slice ended at ' . $items_done . ' items; more remain');
            }

            // What the run has judged and spent so far is real, whatever throws
            // from here on: it goes back with the result, never lost to an
            // exception, or the monthly cap would not see it.
            try {
                // The job is TOLD how much room it got, so it can size its digest
                // against the model actually running rather than a constant chosen
                // blind. The mirror of a min_context requirement, which is the job
                // demanding room before a model is chosen.
                $item = $job->nextItem($config, $recipe, $resolution);
                if ($item === null) {
                    return self::result(self::renderTally($tally, true, $coverage_notes), $in, $out, $cw, $cr, 'end_turn', '');
                }

                $item_key = (string)($item['item_key'] ?? '');
                $label    = (string)($item['label'] ?? $item_key);
                $record   = ['item_key' => $item_key, 'label' => $label];

                // An item that cannot be put before the model is its own trouble,
                // not the run's: logged as an error, and on to the next. It cost
                // nothing and says nothing about the model, so it does not count
                // towards the consecutive failures that end a run.
                $unreadable = (string)($item['error'] ?? '');
                $digest_content = (string)($item['digest'] ?? '');
                if ($unreadable === '' && $job->untrustedDigest()) {
                    try {
                        $digest_content = UntrustedEnvelope::wrapBlock($digest_content, $ctx->untrustedNonce());
                    } catch (\RuntimeException $e) {
                        $unreadable = $e->getMessage();
                    }
                }
                if ($unreadable !== '') {
                    self::skipItem($recipe, $ctx, $record, $unreadable, $tally);
                    $items_done++;
                    continue;
                }

                // A provider that will not answer (candidates exhausted, or an
                // error no sibling would fix) ends the run as failed.
                [$verdict, $call_in, $call_out, $call_cw, $call_cr, $error, $provider_exception] = self::judgeItem(
                    $resolution, $system, $digest_content, $verdict_descriptor,
                    $temperature, $top_p, $thinking, $job
                );
                $in += $call_in; $out += $call_out; $cw += $call_cw; $cr += $call_cr;
                if ($provider_exception !== null
                        && LlmProviderException::classify($provider_exception) === 'api_request_too_large') {
                    // About this item, where any other refusal would meet the next
                    // one too. Several in a row say the model has too little room
                    // for anything, so it counts like a verdict nobody could use.
                    $error = 'too long for the model';
                } elseif ($provider_exception !== null) {
                    $tally[] = "- **$label** — not judged: the provider did not answer.";
                    return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
                        'provider_error', LlmProviderException::recordedError($provider_exception));
                }

                if ($verdict !== null) {
                    try {
                        // What ACTUALLY judged this item — not the first choice, in
                        // case the drain failed over partway through.
                        $job->recordVerdict($item_key, $verdict, $recipe, $resolution->servedBy());
                    } catch (VaultLockedException $e) {
                        throw $e;
                    } catch (\Throwable $e) {
                        error_log('[joinery_ai] verdict on item ' . $item_key . ' of recipe ' . (int)$recipe->key
                            . ' could not be stored: ' . get_class($e) . ': ' . $e->getMessage());
                        $verdict = null;
                        $error = 'the verdict could not be stored';
                    }
                }

                if ($verdict === null) {
                    $consecutive_errors++;
                    self::skipItem($recipe, $ctx, $record, (string)$error, $tally);
                    $items_done++;
                    if ($consecutive_errors >= self::CONSECUTIVE_ITEM_ERROR_LIMIT) {
                        return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr, 'tool_errors',
                            "consecutive_item_failures: aborting after $consecutive_errors items without a verdict, the last one: $error");
                    }
                    continue;
                }

                $record['status']  = 'done';
                $record['verdict'] = $verdict;
                $ctx->appendAndFlush($record);
                self::logItem($recipe, $ctx, $item_key, AipRecipeItemLog::STATUS_DONE);

                $tally[] = "- **$label** — " . self::verdictGist($verdict);
                $consecutive_errors = 0;
                $items_done++;
            } catch (VaultLockedException $e) {
                // Nothing is wrong with the item, so it is not logged. Where the
                // owner's window closed under the run, the next one judges it. An
                // item not readable yet with the window open fails the run, so
                // the next one waits.
                if (!$had_window || VaultUnlock::isOpen($owner_id, $scope)) {
                    return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
                        'tool_errors', 'item_not_readable_yet: ' . $e->getMessage());
                }
                return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
                    'deadline', 'the vault closed at ' . $items_done . ' items; more remain');
            } catch (\Throwable $e) {
                return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
                    'tool_errors', get_class($e) . ': ' . $e->getMessage());
            }
        }

        return self::result(self::renderTally($tally, false, $coverage_notes), $in, $out, $cw, $cr,
            'max_iterations', 'batch size reached at ' . $max_iterations . ' items');
    }

    /** An item that got no verdict: recorded, logged so no later run meets it
     *  again, and named in the tally. */
    private static function skipItem(Recipe $recipe, RecipeRunContext $ctx, array $record, string $error, array &$tally): void {
        $record['status'] = 'error';
        $record['error'] = $error;
        $ctx->appendAndFlush($record);
        self::logItem($recipe, $ctx, $record['item_key'], AipRecipeItemLog::STATUS_ERROR);
        $tally[] = "- **{$record['label']}** — error: $error";
    }

    /**
     * The cached-prefix system prompt, built once per run (not per item) —
     * the job, recipe prompt, and verdict shape don't change item to item, so
     * this is a stable prefix across every exchange in the run (cacheable on
     * providers that support it, free on local).
     */
    private static function buildSystem(Recipe $recipe, PipelineJobInterface $job, RecipeRunContext $ctx): array {
        $parts = self::systemText($recipe, $job, $ctx->owner_timezone, $ctx->untrustedNonce());
        return AiPromptBuilder::systemBlocks($parts['text'], $parts['untrusted']);
    }

    /**
     * The judge's system prompt as text: the framing, today's date in the
     * owner's timezone, the recipe's instructions (its job's default prompt
     * when the recipe has none, or when there is no recipe) and the verdict
     * format, plus the untrusted-input block for $nonce when the job's digest
     * carries outside text ('' otherwise). The one wording a server run and a
     * run in the person's browser both use
     * (specs/fortress_mail_device_ai.md § R5).
     *
     * @return array{text: string, untrusted: string}
     */
    public static function systemText(?Recipe $recipe, PipelineJobInterface $job, string $owner_timezone, string $nonce): array {
        $instructions = $recipe ? trim((string)$recipe->get('rcp_prompt')) : '';
        if ($instructions === '') $instructions = $job->defaultPrompt();

        // The judge must know what day it is: an item carries its own dates
        // (an email's Date header, the times it names), and "past" or "soon"
        // means nothing without today's to measure against. Stated once per
        // run — the prefix stays stable across the run's exchanges.
        $today_local = LibraryFunctions::convert_time(
            gmdate('Y-m-d H:i:s'), 'UTC', $owner_timezone, 'l, F j, Y g:i A T');

        $text = "You are a Joinery AI pipeline judge. You are shown exactly one item "
              . "and must return a single verdict for it — nothing else about any other "
              . "item, and no chat.\n\n"
              . "Current date/time (owner timezone): $today_local\n\n"
              . "## Instructions\n\n" . $instructions . "\n\n"
              . "## Output format\n\n" . DescriptorValidator::renderOutputInstruction($job->verdictDescriptor());

        $untrusted = $job->untrustedDigest()
            ? AiPromptBuilder::untrustedInputBlock([], $nonce,
                ['The item digest in the next message, which may contain content written by an external party.'])
            : '';

        return array('text' => $text, 'untrusted' => $untrusted);
    }

    /**
     * One fresh exchange (no conversation carry-over from prior items — the
     * measured reliability win). One retry on an invalid verdict, feeding the
     * model its own bad answer plus the specific validator error; a second
     * failure gives up on this item.
     *
     * @return array [verdict|null, input_tokens, output_tokens,
     *   cache_write_tokens, cache_read_tokens, error|null,
     *   LlmProviderException|null when the provider would not answer: the
     *   attempt before it was paid for, so it comes back with the tokens]
     */
    private static function judgeItem(
        AiModelResolution $resolution, array $system, string $digest_content,
        array $verdict_descriptor, ?float $temperature, ?float $top_p, array $thinking,
        PipelineJobInterface $job
    ): array {
        $max_tokens = $resolution->maxOutputTokens(AgentLoop::PER_CALL_MAX_TOKENS);

        $messages = [['role' => 'user', 'content' => $digest_content]];
        $in = 0; $out = 0; $cw = 0; $cr = 0;
        $last_error = '';

        for ($attempt = 1; $attempt <= self::MAX_VERDICT_ATTEMPTS; $attempt++) {
            $params = [
                'model'      => $resolution->modelId(),
                'max_tokens' => $max_tokens,
                'system'     => $system,
                'messages'   => $messages,
            ];
            if ($temperature !== null) $params['temperature'] = $temperature;
            if ($top_p !== null)       $params['top_p'] = $top_p;
            $params['thinking'] = $thinking;

            // Through the resolution, so a first choice that will not load fails
            // over to an approved, no-more-expensive sibling rather than failing
            // the whole drain.
            try {
                $response = $resolution->send($params, static function (string $d): void {});
            } catch (LlmProviderException $e) {
                return [null, $in, $out, $cw, $cr, null, $e];
            }

            $usage = $response['usage'] ?? [];
            $in += (int)($usage['input_tokens'] ?? 0);
            $out += (int)($usage['output_tokens'] ?? 0);
            $cw += (int)($usage['cache_creation_input_tokens'] ?? 0);
            $cr += (int)($usage['cache_read_input_tokens'] ?? 0);

            // The model declined this item. Asked again it would decline again.
            if (($response['stop_reason'] ?? '') === 'refusal') {
                return [null, $in, $out, $cw, $cr, 'the model declined to judge this item', null];
            }

            $text = self::responseText($response);
            [$verdict, $error] = self::parseVerdict($text, $verdict_descriptor, $job);

            if ($verdict !== null) {
                return [$verdict, $in, $out, $cw, $cr, null, null];
            }

            $last_error = $error;
            if ($attempt < self::MAX_VERDICT_ATTEMPTS) {
                // An empty turn is refused by the provider, and that would end the drain.
                if (trim($text) !== '') $messages[] = ['role' => 'assistant', 'content' => $text];
                $messages[] = ['role' => 'user', 'content' =>
                    "That response was invalid: $error\n\nRespond again with ONLY the corrected JSON object."];
            }
        }

        return [null, $in, $out, $cw, $cr, $last_error, null];
    }

    private static function responseText(array $response): string {
        $content = $response['content'] ?? [];
        $text = '';
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text') $text .= (string)($block['text'] ?? '');
        }
        return $text;
    }

    /**
     * Strip any <think> remnant, extract the first balanced {...} JSON
     * object, coerce it against the verdict descriptor, and run the job's
     * own cross-field check. All three failure modes (unparseable, schema
     * mismatch, semantic rejection) return the same [null, error] shape, so
     * the one-retry logic in judgeItem() treats them identically.
     *
     * @return array [verdict|null, error|null]
     */
    private static function parseVerdict(string $text, array $verdict_descriptor, PipelineJobInterface $job): array {
        $stripped = preg_replace('/<think>.*?<\/think>/s', '', $text);
        $stripped = trim($stripped ?? $text);

        $json = self::extractFirstJsonObject($stripped);
        if ($json === null) {
            return [null, 'no JSON object found in the model response'];
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [null, 'model response was not valid JSON: ' . json_last_error_msg()];
        }

        try {
            $verdict = DescriptorValidator::coerce($verdict_descriptor, $decoded);
            $job->validateVerdict($verdict);
            return [$verdict, null];
        } catch (InvalidArgumentException $e) {
            return [null, $e->getMessage()];
        }
    }

    /**
     * Scan for the first '{' and return the substring through its matching
     * '}', respecting string literals so a brace inside a quoted value can't
     * throw off the depth count. A naive greedy regex would instead span to
     * the LAST '}' in the text, which overshoots on nested verdict objects
     * (type 'array' verdict fields) or any trailing prose after the JSON.
     */
    private static function extractFirstJsonObject(string $text): ?string {
        $start = strpos($text, '{');
        if ($start === false) return null;

        $depth = 0;
        $in_string = false;
        $escaped = false;
        $len = strlen($text);
        for ($i = $start; $i < $len; $i++) {
            $ch = $text[$i];
            if ($escaped) { $escaped = false; continue; }
            if ($ch === '\\') { $escaped = true; continue; }
            if ($ch === '"') { $in_string = !$in_string; continue; }
            if ($in_string) continue;
            if ($ch === '{') $depth++;
            elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) return substr($text, $start, $i - $start + 1);
            }
        }
        return null;
    }

    private static function logItem(Recipe $recipe, RecipeRunContext $ctx, string $item_key, string $status): void {
        $log = new AipRecipeItemLog(NULL);
        $log->set('aip_rcp_recipe_id', (int)$recipe->key);
        $log->set('aip_item_key', $item_key);
        $log->set('aip_rcr_recipe_run_id', (int)$ctx->run->key);
        $log->set('aip_status', $status);
        $log->prepare();
        $log->save();
    }

    /** A short one-line gist of a verdict for the run tally — the first
     *  couple of scalar fields, since verdict shape is job-specific. */
    private static function verdictGist(array $verdict): string {
        $parts = [];
        foreach ($verdict as $field => $value) {
            if (is_array($value)) continue;
            $parts[] = $field . '=' . (is_bool($value) ? ($value ? 'true' : 'false') : (string)$value);
            if (count($parts) >= 3) break;
        }
        return implode(', ', $parts);
    }

    private static function renderTally(array $lines, bool $caught_up = false, array $coverage_notes = []): string {
        $count = count($lines);
        $header = '## Pipeline run — ' . $count . ' item' . ($count === 1 ? '' : 's') . ' processed';
        if (empty($lines)) {
            $body = $caught_up ? '_No new items to process — already caught up._' : '_No items processed._';
        } else {
            $body = implode("\n", $lines);
        }
        $out = $header . "\n\n" . $body;
        if (!empty($coverage_notes)) {
            $out .= "\n\n**Not covered this run:**\n"
                 . implode("\n", array_map(fn($n) => '- ' . $n, $coverage_notes));
        }
        return $out;
    }

    private static function result(string $text, int $in, int $out, int $cw, int $cr,
            string $stop_reason, string $detail): array {
        return [
            'assistant_text'     => $text,
            'input_tokens'       => $in,
            'output_tokens'      => $out,
            'cache_write_tokens' => $cw,
            'cache_read_tokens'  => $cr,
            'messages'           => [],
            'stop_reason'        => $stop_reason,
            'detail'             => $detail,
        ];
    }

}
