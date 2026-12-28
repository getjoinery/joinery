<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ToolContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipes_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipe_runs_class.php'));

/**
 * Context passed to every tool's execute(). Carries the in-flight Recipe
 * and RecipeRun plus owner/timezone so tools can read/write owner-scoped
 * data and append to the run's tool-call trace without reaching for a
 * global session.
 *
 * The deferred-write boundary (specs/security_inventory.md S16): an agent
 * recipe that can read content written by other people — an untrusted model
 * field, a fetched web page, its own carried workspace — queues every
 * mutating call for the owner's approval, exactly as chat does, and the
 * approval executes it later under ApprovedActionContext. A recipe that
 * reads nothing outside runs its writes inline. The one write that always
 * stays inline is the recipe's own workspace (OWN_STATE_TOOLS): nothing but
 * this recipe reads it, and it is wrapped as untrusted when it does.
 *
 * @version 2.3 - heldContent(): a run that holds site content and an outsider's text sends no more web calls
 * @version 2.2 - a recipe is owner-scoped on mail: no browser session, so no oversight step-up, so no read of
 *   mail across users (mail_access_hardening WP3, Q5)
 * @version 2.1 - resolveTimezone() is public, for a browser run's system prompt
 * @version 2.0 - queues writes for a tainted-capable agent recipe (S16);
 *   writeProvenance() for memories (S18)
 */
class RecipeRunContext implements ToolContext {

    /** Mutating tools that write state only this recipe reads: never queued. */
    const OWN_STATE_TOOLS = ['set_workspace'];

    /** The taint evaluation for this recipe, computed once. */
    private $taint_eval;

    /** How many calls this run queued for the owner's approval. */
    private $queued_count = 0;

    /** @var Recipe */
    public $recipe;

    /** @var RecipeRun */
    public $run;

    /** @var int */
    public $owner_user_id;

    /** @var string */
    public $owner_timezone;

    /**
     * Per-run hex nonce used to wrap user-generated text in tool results
     * (see $ai_untrusted_fields on data models). 32 bits is enough that an
     * attacker can't pre-embed a closing tag in their content; rotated each
     * run so seeing one prior run's nonce doesn't help guess the next.
     *
     * @var string
     */
    public $untrusted_input_nonce;

    /** @var HeldContent */
    private $held_content;

    /** Hard wall-clock timeout for a recipe run (sync mode). */
    const WALL_CLOCK_SECONDS = 90;

    /** Monotonic clock captured when the context is built; the wall-clock
     *  guard in shouldContinue() measures elapsed time from here. */
    public $loop_started_at;

    public function __construct(Recipe $recipe, RecipeRun $run) {
        $this->recipe = $recipe;
        $this->run = $run;
        $this->owner_user_id = (int)$recipe->get('rcp_owner_user_id');
        $this->owner_timezone = self::resolveTimezone($this->owner_user_id);
        $this->untrusted_input_nonce = bin2hex(random_bytes(4));
        $this->loop_started_at = microtime(true);
        require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/TaintGate.php'));
        $this->taint_eval = TaintGate::forRecipe($recipe);
        $this->held_content = new HeldContent(false, false, null, $this->readsSite());
    }

    /** What this run holds so far (HeldContent). */
    public function heldContent(): HeldContent {
        return $this->held_content;
    }

    /** A run has nobody watching it. */
    public function approverPresent(): bool {
        return false;
    }

    /** May this recipe read the site at all? One that only looks things up on the
     *  web keeps nothing of the site's in its workspace or its past output. */
    private function readsSite(): bool {
        if ($this->allowedModels() || $this->allowedActions()) return true;
        return (bool)array_diff(self::decodeJsonArray($this->recipe->get('rcp_allowed_tools')),
            RiskHeuristic::WEB_EGRESS_TOOLS, HeldContent::PLATFORM_TEXT, HeldContent::EARLIER_RUNS);
    }

    /** The user whose identity the loop acts under (owner-or-staff writes,
     *  SessionControl-reading logic files, the risk heuristic's owner check). */
    public function actingUserId(): int {
        return $this->owner_user_id;
    }

    public function ownerTimezone(): string {
        return $this->owner_timezone;
    }

    public function untrustedNonce(): string {
        return $this->untrusted_input_nonce;
    }

    /** Who sees what a tool reads: the loop's endpoint (ToolContext). */
    private $endpoint_trust = 'cloud';
    public function endpointTrust(): string { return $this->endpoint_trust; }
    public function setEndpointTrust(string $trust): void { $this->endpoint_trust = $trust; }

    /** Models in scope for this recipe (decoded rcp_allowed_models). */
    public function allowedModels(): array {
        return self::decodeJsonArray($this->recipe->get('rcp_allowed_models'));
    }

    /** Actions in scope for this recipe (decoded rcp_allowed_actions). */
    public function allowedActions(): array {
        return self::decodeJsonArray($this->recipe->get('rcp_allowed_actions'));
    }

    /** Decode a jsonb column that may arrive as a JSON string or an array. */
    private static function decodeJsonArray($value): array {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($value) ? $value : [];
    }

    /**
     * Per-iteration continuation guard consulted by AgentLoop. Returns a
     * {stop_reason, detail} pair to halt the turn, or null to continue. Recipe
     * guards: the admin's mid-run Stop (kill flag) and the hard wall clock.
     */
    public function shouldContinue(): ?array {
        if ($this->isKillRequested()) {
            return ['stop_reason' => 'cancelled', 'detail' => 'cancelled by admin'];
        }
        if (microtime(true) - $this->loop_started_at > self::WALL_CLOCK_SECONDS) {
            return ['stop_reason' => 'wall_clock', 'detail' => 'wall-clock timeout'];
        }
        return null;
    }

    /**
     * Has the admin requested cancellation of this run? Re-reads the row's
     * kill flag from the database (rather than the in-memory copy) — the Stop
     * button updates the DB directly, so the in-memory row can't be trusted.
     * Public: PipelineRunner checks this directly per item (its loop has no
     * wall-clock guard, so it doesn't go through shouldContinue()).
     */
    public function isKillRequested(): bool {
        $db = DbConnector::get_instance()->get_db_link();
        $q = $db->prepare("SELECT rcr_kill_requested FROM rcr_recipe_runs WHERE rcr_recipe_run_id = ?");
        $q->execute([(int)$this->run->key]);
        return (bool)$q->fetchColumn();
    }

    /**
     * Mid-generation abort predicate, polled per stream chunk. A recipe's own
     * single long generation is now interruptible by the same admin Stop flag
     * that halts it at step boundaries — one mechanism, both stopping points.
     * A fresh SELECT (isKillRequested); the provider throttles how often it asks.
     */
    public function shouldAbort(): bool {
        return $this->isKillRequested();
    }

    /**
     * An agent recipe that can read content written by other people queues
     * its writes; one that cannot runs them inline. A pipeline recipe never
     * reaches the tool loop — its one write door is the verdict handler,
     * behind the owner's standing approval.
     */
    public function queuesWrites(): bool {
        return (string)$this->recipe->get('rcp_mode') !== Recipe::MODE_PIPELINE
            && !empty($this->taint_eval['tainted_capable']);
    }

    /** Does this recipe read content written by other people? */
    public function readsOutsideContent(): bool {
        return !empty($this->taint_eval['tainted_capable']);
    }

    /**
     * Queue one proposed mutating call for the recipe owner's approval and
     * hand the model its tool result. The proposal is recipe-sourced with no
     * conversation; on approval it executes under ApprovedActionContext with
     * this recipe's allow-lists. A call that cannot be queued (no card
     * renderer, unsealable protected content) is refused, never executed.
     */
    public function enqueueProposedAction(array $tool_use): array {
        require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ActionQueue.php'));
        $name = (string)($tool_use['name'] ?? '');
        $id   = (string)($tool_use['id'] ?? '');
        $input = isset($tool_use['input']) && is_array($tool_use['input']) ? $tool_use['input'] : [];
        $now = gmdate('Y-m-d H:i:s.u');

        try {
            $row = ActionQueue::enqueue($this->owner_user_id, $name, $input, null, '',
                AiQueuedAction::SOURCE_RECIPE, (int)$this->recipe->key);
        } catch (ActionQueueException $e) {
            $this->appendToolCall([
                'name' => $name, 'input' => $input,
                'started_time' => $now, 'completed_time' => $now,
                'is_error' => true, 'output' => 'not queued: ' . $e->getMessage(),
                'duration_ms' => 0,
            ]);
            return ['type' => 'tool_result', 'tool_use_id' => $id,
                'content' => $e->getMessage(), 'is_error' => true];
        }

        $this->queued_count++;
        $this->appendToolCall([
            'name' => $name, 'input' => $input,
            'started_time' => $now, 'completed_time' => $now,
            'is_error' => false,
            'output' => 'queued for the owner\'s approval as action #' . (int)$row->key,
            'duration_ms' => 0,
        ]);
        return ['type' => 'tool_result', 'tool_use_id' => $id,
            'content' => 'Queued for approval as pending action #' . (int)$row->key
                . '. It has NOT run: the recipe owner will approve or decline it from their '
                . 'pending-actions list. Do not retry this call or assume its outcome — '
                . 'say in your output that it is waiting for approval and continue.'];
    }

    /** The recipe's own workspace is written in the turn even when writes queue. */
    public function executesInline(string $tool_name): bool {
        return in_array($tool_name, self::OWN_STATE_TOOLS, true);
    }

    /** How many calls this run queued for the owner's approval. */
    public function queuedCount(): int {
        return $this->queued_count;
    }

    /** The recipe and run, and whether the recipe reads content written by other people. */
    public function writeProvenance(): string {
        $line = 'recipe ' . trim((string)$this->recipe->get('rcp_name'));
        if ($this->run->key) $line .= ', run #' . (int)$this->run->key;
        if ($this->readsOutsideContent()) {
            $line .= '; the recipe reads content written by other people';
        }
        return $line;
    }

    /**
     * Recipes read cross-user, unchanged from the admin-only launch: a recipe
     * is authored and taint-gated by an admin, who already has full read reach.
     * The day a member-owned recipe surface lands, this flips to a permission
     * check on the recipe owner — the same fence the chat context applies.
     *
     * Mail is the exception (mail_access_hardening WP3, Q5): reading other
     * people's mail is deliberate, a level-10 person confirming a second factor
     * in a browser session, and a recipe runs in none, so no recipe reads mail
     * across users. It reads its owner's own mail, as a staff chat does.
     */
    public function ownerScopedReads(?string $model_class = null): bool {
        return $model_class === 'InboundEmailMessage';
    }

    /**
     * Record a tool call that has started but not completed, then flush it
     * immediately to the run row. The dispatcher reaper reads rcr_tool_calls
     * from the DB, so a hung run that never returns still names the last call
     * that started — that's the offender. Best-effort: a DB failure during
     * audit logging logs a warning and proceeds (the action's effect on the
     * touched models is the source of truth).
     *
     * Entry shape: { name, input, started_time, completed_time, is_error,
     * output, duration_ms } with the completion fields null until finish.
     */
    /** Recipes read sealed content by design — the sealed-run machinery reads and
     *  re-seals under the owner's window. (Confinement to protected contexts is a
     *  chat concern; a recipe's whole run is the protected unit.) */
    public function sealedReadsAllowed(): bool {
        return true;
    }

    public function beginToolCall(array $entry): void {
        $this->appendToolCall($entry);
        $this->flushToolCalls();
    }

    /**
     * Update the matching started-but-not-completed entry with its completion
     * data, then flush. Matched by name + started_time, which is
     * high-resolution enough to be unique within a run.
     */
    public function finishToolCall(array $entry): void {
        $name = $entry['name'] ?? '';
        $started_time = $entry['started_time'] ?? '';
        $entries = $this->currentToolCalls();
        for ($i = count($entries) - 1; $i >= 0; $i--) {
            if (($entries[$i]['name'] ?? '') !== $name) continue;
            if (($entries[$i]['started_time'] ?? '') !== $started_time) continue;
            $entries[$i] = $entry;
            break;
        }
        $this->tool_calls = $entries;
        $this->flushToolCalls();
    }

    /**
     * Append a tool-call trace entry to the run's rcr_tool_calls JSON column
     * in memory. Used for one-shot notes (e.g. an unknown tool name) that
     * have no start/end lifecycle; the start/end audit path goes through
     * beginToolCall()/finishToolCall().
     */
    public function appendToolCall(array $entry): void {
        $existing = $this->currentToolCalls();
        $existing[] = $entry;
        $this->tool_calls = $existing;
    }

    /**
     * Append one already-complete record and persist immediately. Used by
     * PipelineRunner for per-item records — unlike a tool call, an item's
     * judgment is a single blocking exchange with no separate start/finish
     * halves to reconcile.
     */
    public function appendAndFlush(array $entry): void {
        $this->appendToolCall($entry);
        $this->flushToolCalls();
    }

    /** Recipes produce a one-shot report, not a live transcript — streamed text
     *  has nowhere to go, so this is a no-op. */
    public function emitText(string $delta): void {}

    /** No live polling UI on a recipe run — stage labels have nowhere to go.
     *  (The tool-call audit already records what ran, for the report.) */
    public function noteActivity(string $label): void {}

    /**
     * The trace as it stands, held here rather than on the run row: on a sealed
     * run the row's column is ciphertext, and round-tripping the working copy
     * through it would mean decrypting on every append.
     */
    private $tool_calls = null;

    private function currentToolCalls(): array {
        if ($this->tool_calls === null) {
            $this->tool_calls = $this->run->toolCalls();
        }
        return $this->tool_calls;
    }

    /**
     * Persist the in-memory trace to the run row. Best-effort.
     *
     * This is the write that produced the leak the sealing work exists to fix
     * (specs/implemented/sealed_content_egress.md): on a pipeline run the trace holds one
     * record per item — the item's label, which is the mail subject, and the
     * model's verdict, which describes the body. writeContent() seals it on a
     * sealed run and leaves it plain on any other.
     */
    private function flushToolCalls(): void {
        try {
            $this->run->writeContent(array(
                'rcr_tool_calls' => json_encode($this->currentToolCalls(), JSON_UNESCAPED_SLASHES),
            ));
        } catch (Throwable $e) {
            error_log('[joinery_ai] flushToolCalls failed: ' . $e->getMessage());
        }
    }

    /** $user_id's timezone (usr_timezone), or the site default for no user; UTC when neither is set. */
    public static function resolveTimezone(int $user_id): string {
        if ($user_id <= 0) {
            $settings = Globalvars::get_instance();
            return $settings->get_setting('default_timezone') ?: 'UTC';
        }
        require_once(PathHelper::getIncludePath('data/users_class.php'));
        $user = new User($user_id, true);
        $tz = $user->get('usr_timezone');
        return $tz ?: 'UTC';
    }

}
