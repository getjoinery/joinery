<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ToolContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ModelRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ActionRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversations_class.php'));

/**
 * Run context for one interactive chat turn. The interactive counterpart to
 * RecipeRunContext: it answers queuesWrites() = true, so the shared AgentLoop
 * queues every mutating call for the owner's approval instead of running it
 * (specs/implemented/ai_action_queue.md) — the tool result says "queued" and the turn
 * continues.
 *
 * Identity, timezone, and capability allowlists come from the conversation and
 * its owning admin. The tool-call audit accumulates in memory and is handed to
 * the send/confirm endpoint via toolCalls() to persist on the assistant message
 * (aim_tool_calls) — unlike a recipe there is no hang-and-reap path, so no
 * mid-turn DB flush is needed. The continuation guard is a per-turn wall clock
 * (no kill flag — a chat turn is a single synchronous request the user can
 * simply abandon).
 */
class ChatTurnContext implements ToolContext {

    /** Hard per-turn wall-clock ceiling. Generous because a local model turn
     *  with several tool calls is slow; the composer shows a thinking
     *  indicator meanwhile. */
    const PER_TURN_SECONDS = 240;


    /** @var AiConversation */
    private $conversation;

    /** @var int */
    private $acting_user_id;

    /** @var int  the RUNNING assistant row this turn writes into; 0 when the turn
     *  runs without a pollable row (unit tests). Drives the cancel re-read. */
    private $message_id;

    /** @var int  the acting user's permission level, from their user row */
    private $acting_permission;

    /** @var string */
    private $owner_timezone;

    /** @var string */
    private $nonce;

    /** @var float */
    private $turn_started_at;

    /** @var bool  JoinerySiteTool::RULES already sent this turn */
    private $joinery_rules_sent = false;

    /** @var int  joinery_site looks made this turn */
    private $looks = 0;

    /** @var array  accumulated tool-call trace entries for this turn */
    private $tool_calls = [];

    /** @var callable|null  live sink for streamed answer text (set by the endpoint) */
    private $stream_sink = null;

    /** @var callable|null  live sink for stage labels (set by the endpoint) */
    private $activity_stamper = null;

    /** @var HeldContent */
    private $held_content;

    /** @var string  the browser session this turn runs in ('' when there is none:
     *  a test, or a turn with no request). The mail reader's oversight marker is
     *  keyed by it (mail_access_hardening WP3). */
    private $session_id;

    public function __construct(AiConversation $conversation, int $acting_user_id, int $message_id = 0, ?string $session_id = null) {
        $this->conversation = $conversation;
        $this->acting_user_id = $acting_user_id;
        $this->message_id = $message_id;
        $this->acting_permission = self::resolvePermission($acting_user_id);
        $this->owner_timezone = self::resolveTimezone($acting_user_id);
        $this->nonce = bin2hex(random_bytes(4));
        $this->turn_started_at = microtime(true);
        $this->session_id = $session_id ?? (string)session_id();
        $this->held_content = new HeldContent((bool)$conversation->get('aic_holds_site_content'),
            (bool)$conversation->get('aic_holds_outside_text'), [$this, 'keepHeldContent']);
    }

    /** What this chat holds, from every turn so far (HeldContent). */
    public function heldContent(): HeldContent {
        return $this->held_content;
    }

    /** The person is in the chat, and its page shows them the card. */
    public function approverPresent(): bool {
        return true;
    }

    /** Onto the row at once, so a turn that dies after a read leaves the mark behind.
     *  Only what is held is written, never that something is not: an approval or a
     *  second tab may have noted the other half since this turn read the row.
     *  Two yes/no facts: a turn that opened sealed content may write them too. */
    public function keepHeldContent(bool $site, bool $outside): void {
        $held = array_filter(['aic_holds_site_content' => $site, 'aic_holds_outside_text' => $outside]);
        foreach ($held as $column => $yes) $this->conversation->set($column, $yes);
        if ($this->conversation->key) AiConversation::updateColumns((int)$this->conversation->key, $held);
    }

    public function actingUserId(): int {
        return $this->acting_user_id;
    }

    /**
     * The mailbox viewer this turn reads other people's mail as: the acting
     * person at their level, with oversight decided by this browser session's
     * step-up marker, exactly as the mail reader decides it (MailboxViewer::
     * fromSession()). A level-10 chat with no fresh marker is not all-access,
     * and ModelQueryExecutor refuses the read across users with the same
     * answer the reader gives (mail_access_hardening WP3, B13).
     */
    public function mailOversightViewer(): MailboxViewer {
        return MailboxViewer::withOversight($this->acting_user_id, (int)$this->acting_permission, $this->session_id);
    }

    // --- chat-only accessors ------------------------------------------------
    // Surface-specific data a chat-only tool (view_attachment) reaches through
    // the concrete context, exactly as recipe-only tools reach RecipeRunContext.
    // Not on the ToolContext interface — RecipeRunContext has no conversation.

    /** The conversation this turn runs in — scopes an attachment ref lookup. */
    public function conversationId(): int {
        return (int)$this->conversation->key;
    }

    /** The conversation owner, for the send-time File ownership re-check (§5). */
    public function conversationOwnerId(): int {
        return (int)$this->conversation->get('aic_owner_user_id');
    }

    /** The chat's selected model (may be '' → caller resolves the default). */
    public function conversationModel(): string {
        return (string)$this->conversation->get('aic_model');
    }

    public function ownerTimezone(): string {
        return $this->owner_timezone;
    }

    public function untrustedNonce(): string {
        return $this->nonce;
    }

    /** Who sees what a tool reads: the loop's endpoint (ToolContext). */
    private $endpoint_trust = 'cloud';
    public function endpointTrust(): string { return $this->endpoint_trust; }
    public function setEndpointTrust(string $trust): void { $this->endpoint_trust = $trust; }

    /** Sealed content is confined to protected chats (see ToolContext). A standard
     *  conversation cannot open protected mail / sealed drive: the read executor
     *  excludes those rows instead of decrypting them, so the turn never goes hot. */
    public function sealedReadsAllowed(): bool {
        return $this->conversation->isProtected();
    }

    /** Set when this turn's history carries an approved web-fetch result, so the
     *  system prompt emits the untrusted-input contract for it (framed content
     *  the model must treat as data). */
    private $has_carried_result = false;
    /** Whether this turn has yet to send JoinerySiteTool::RULES; true once, then false. */
    public function takeJoineryRules(): bool {
        if ($this->joinery_rules_sent) return false;
        $this->joinery_rules_sent = true;
        return true;
    }

    /** Count one look at a page (joinery_site look) this turn; the count after it. */
    public function countLook(): int { return ++$this->looks; }

    /** Whether the conversation has Data access on. */
    public function dataAccessOn(): bool { return (bool)$this->conversation->get('aic_data_access'); }

    public function noteCarriedResult(): void {
        $this->has_carried_result = true;
        $this->held_content->note(false, true);
    }
    public function hasCarriedResult(): bool { return $this->has_carried_result; }

    /** @var string */
    private $typed_text = '';

    /** The person's own newest message, set while the history is built. Memories are
     *  matched against it alone: a fetched page or a file must not choose which of
     *  them come in. */
    public function noteTypedText(string $text): void {
        if (trim($text) !== '') $this->typed_text = $text;
    }
    public function typedText(): string { return $this->typed_text; }

    /** Data access on → every readable model in scope; off → none. For a member
     *  caller (owner-scoped), models with ambiguous or undeclared ownership are
     *  dropped — a member never sees a model the read fence can't contain — and
     *  so is a model with no owner that does not say which rows are public. */
    public function allowedModels(): array {
        if (!$this->conversation->get('aic_data_access')) return [];
        $models = ModelRegistry::all();
        $out = [];
        foreach ($models as $name => $info) {
            if (!$this->ownerScopedReads($name)
                    || OwnerScopeResolver::openToMember($name, $info['owner_scope'] ?? [])) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** Data access on → every agent-callable action in scope; off → none.
     *  Actions are withheld from a non-admin member: `invoke_action` runs
     *  arbitrary registered actions with no per-action member-authorization yet,
     *  so a member's data-access chat gets owner-scoped model reads/writes but
     *  not the action surface (admins are unaffected). */
    public function allowedActions(): array {
        if (!$this->conversation->get('aic_data_access')) return [];
        if ($this->ownerScopedReads()) return [];
        return ActionRegistry::agentCallableActionNames();
    }

    /** The deferred-write boundary: every mutating call in an interactive
     *  chat is queued for the owner's approval, never executed in the turn. */
    public function queuesWrites(): bool {
        return true;
    }

    /**
     * Queue one proposed mutating call for the conversation owner's approval
     * and hand the model its tool result. The owner — not the acting user —
     * owns the queue entry: resolving is theirs alone. A call that cannot be
     * queued (no renderer, unsealable protected content) is refused, never
     * silently executed.
     */
    public function enqueueProposedAction(array $tool_use): array {
        require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ActionQueue.php'));
        $name = (string)($tool_use['name'] ?? '');
        $id   = (string)($tool_use['id'] ?? '');
        $input = isset($tool_use['input']) && is_array($tool_use['input']) ? $tool_use['input'] : [];

        try {
            $row = ActionQueue::enqueue($this->conversationOwnerId(), $name, $input,
                (int)$this->conversation->key);
        } catch (ActionQueueException $e) {
            $this->appendToolCall([
                'name' => $name, 'input' => $input,
                'started_time' => gmdate('Y-m-d H:i:s.u'),
                'completed_time' => gmdate('Y-m-d H:i:s.u'),
                'is_error' => true, 'output' => 'not queued: ' . $e->getMessage(),
                'duration_ms' => 0,
            ]);
            return ['type' => 'tool_result', 'tool_use_id' => $id,
                'content' => $e->getMessage(), 'is_error' => true];
        }

        $this->appendToolCall([
            'name' => $name, 'input' => $input,
            'started_time' => gmdate('Y-m-d H:i:s.u'),
            'completed_time' => gmdate('Y-m-d H:i:s.u'),
            'is_error' => false,
            'output' => 'queued for the owner\'s approval as action #' . (int)$row->key,
            'duration_ms' => 0,
        ]);
        // An approved web call starts the next turn itself (ai_action_resolve's
        // card says 'continues'), so the model can stop and wait for the page.
        $then = in_array($name, RiskHeuristic::WEB_EGRESS_TOOLS, true)
            ? 'say in one line what you asked to open and stop: once they approve, the chat goes on by itself and you get the result.'
            : 'tell the user it is waiting for their approval and continue.';
        return ['type' => 'tool_result', 'tool_use_id' => $id,
            'content' => 'Queued for approval as pending action #' . (int)$row->key
                . '. It has NOT run: the owner will approve or decline it on the approval '
                . 'card this chat shows them. Do not retry this call or assume its outcome — '
                . $then];
    }

    /** Chat queues everything; nothing runs inline. */
    public function executesInline(string $tool_name): bool {
        return false;
    }

    /** Every chat write ran because the owner approved its card. */
    public function writeProvenance(): string {
        return 'chat #' . (int)$this->conversation->key . ', approved by you';
    }

    /** A non-admin member's reads are contained to their own rows; an admin
     *  reads cross-user, exactly as the admin-only chat always has. */
    public function ownerScopedReads(?string $model_class = null): bool {
        if (!Access::allows(Access::staffLevel(), (int)$this->acting_permission)) return true;
        return $model_class !== null && is_subclass_of($model_class, 'SystemBase')
            && !Access::allows($model_class::access_level('read'), (int)$this->acting_permission);
    }

    /** Per-turn continuation guard: the user's mid-flight Cancel (checked first,
     *  it is the responsive path), then a hard wall clock. The cancel flag is
     *  written by the chat_cancel endpoint in another process, so it is re-read
     *  fresh from the DB — the in-memory row can't be trusted. This catches a
     *  cancel that lands BETWEEN tool steps; the mid-generation case goes through
     *  shouldAbort() inside the stream. */
    public function shouldContinue(): ?array {
        if ($this->isCancelRequested()) {
            return ['stop_reason' => 'cancelled', 'detail' => 'cancelled by user'];
        }
        if (microtime(true) - $this->turn_started_at > self::PER_TURN_SECONDS) {
            return ['stop_reason' => 'wall_clock', 'detail' => 'per-turn timeout'];
        }
        return null;
    }

    /**
     * Has the user requested cancellation of this turn? Re-reads the running
     * row's aim_cancel_requested flag straight from the DB (not the in-memory
     * copy) — the chat_cancel endpoint set it in a different process. Modeled on
     * RecipeRunContext::isKillRequested(). No message id (unit-test path) → never
     * cancelled.
     */
    public function isCancelRequested(): bool {
        if ($this->message_id <= 0) return false;
        $db = DbConnector::get_instance()->get_db_link();
        $q = $db->prepare('SELECT aim_cancel_requested FROM aim_conversation_messages WHERE aim_conversation_message_id = ?');
        $q->execute([$this->message_id]);
        return (bool)$q->fetchColumn();
    }

    /** Mid-generation abort predicate, polled per stream chunk by the provider.
     *  Same flag as shouldContinue() reads, through the same fresh SELECT, so one
     *  signal drives both the between-steps and the in-stream stop. The provider
     *  throttles how often it calls this. */
    public function shouldAbort(): bool {
        return $this->isCancelRequested();
    }

    public function beginToolCall(array $entry): void {
        $this->tool_calls[] = $entry;
        // A tool run is the longest quiet stretch of a turn — name it while
        // it executes. The next provider call re-stamps the waiting label.
        $name = trim((string)($entry['name'] ?? ''));
        if ($name !== '') {
            $this->noteActivity("Running tool: {$name}…");
        }
    }

    public function finishToolCall(array $entry): void {
        $name = $entry['name'] ?? '';
        $started_time = $entry['started_time'] ?? '';
        for ($i = count($this->tool_calls) - 1; $i >= 0; $i--) {
            if (($this->tool_calls[$i]['name'] ?? '') !== $name) continue;
            if (($this->tool_calls[$i]['started_time'] ?? '') !== $started_time) continue;
            $this->tool_calls[$i] = $entry;
            return;
        }
        // No matching start (shouldn't happen) — append so nothing is lost.
        $this->tool_calls[] = $entry;
    }

    public function appendToolCall(array $entry): void {
        $this->tool_calls[] = $entry;
    }

    /** Install the live text sink (a throttled writer onto the assistant row).
     *  Until set, emitText is a no-op — e.g. the non-fpm synchronous path. */
    public function setStreamSink(callable $sink): void {
        $this->stream_sink = $sink;
    }

    /** Forward a streamed answer-text fragment to the live sink, if any. */
    public function emitText(string $delta): void {
        if ($this->stream_sink !== null) {
            ($this->stream_sink)($delta);
        }
    }

    /** Install the live stage-label sink (a writer onto the assistant row's
     *  aim_activity). Until set, noteActivity is a no-op — e.g. the
     *  synchronous fallback path before the row exists. */
    public function setActivityStamper(callable $stamper): void {
        $this->activity_stamper = $stamper;
    }

    /** Forward a stage label to the live stamper, if any. */
    public function noteActivity(string $label): void {
        if ($this->activity_stamper !== null) {
            ($this->activity_stamper)($label);
        }
    }

    /** The accumulated per-turn trace, for the endpoint to store on the
     *  assistant message (aim_tool_calls). */
    public function toolCalls(): array {
        return $this->tool_calls;
    }

    private static function resolveTimezone(int $user_id): string {
        if ($user_id <= 0) {
            return Globalvars::get_instance()->get_setting('default_timezone') ?: 'UTC';
        }
        require_once(PathHelper::getIncludePath('data/users_class.php'));
        $user = new User($user_id, true);
        $tz = $user->get('usr_timezone');
        return $tz ?: 'UTC';
    }

    /** The acting user's permission, read from their user row. A missing or
     *  anonymous user resolves to 0 — the most contained (member) scope, so an
     *  unresolved identity fails closed rather than reading cross-user. */
    private static function resolvePermission(int $user_id): int {
        if ($user_id <= 0) return 0;
        require_once(PathHelper::getIncludePath('data/users_class.php'));
        $user = new User($user_id, true);
        if (!$user->key) return 0;
        return (int)$user->get('usr_permission');
    }

}
