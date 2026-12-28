<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/ai_queued_actions_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversations_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversation_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/QueueableToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolRegistry.php'));
require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

class ActionQueueException extends Exception {}

/**
 * The AI proposed-action queue (specs/implemented/ai_action_queue.md): the one deferred
 * write door. A chat write tool call lands here as a pending row and the
 * conversation continues; the call executes only at the moment the owner
 * approves it — in that request, as the owner, through the same audited tool
 * path — or resolves declined/expired/failed and never runs.
 *
 * Every card fact is rendered from the stored literal arguments
 * (QueueableToolInterface::renderProposedAction()), never from model prose.
 *
 * Queued web-egress calls (the hot-turn egress rule) differ from writes in
 * one way only: a write's value is its side effect, a fetch's value is its
 * content — so an approved egress action's full result is carried back into
 * the conversation through the resolution event row, where the next turn can
 * reason over it.
 *
 * @version 1.11 - the card of a web call says why it asks, and that the chat goes on
 * @version 1.10 - one request at a time resolves an action, so two approvals run it once
 * @version 1.9 - a card's long line is wrapped, never cut
 * @version 1.8
 * @changelog 1.7 - a declined or failed action can still be approved while it
 *   has not expired (the AI panel's Past list); the card carries labelled
 *   fields from a ProposalFieldsInterface tool, and can_approve
 * @changelog 1.6 - approving a sealed proposal consents to its literal values
 *   (SealedEgressGuard::consentToValues), so the action can write them; the
 *   card states a failure in plain words
 * @changelog 1.5 - propose()/enqueue() take an optional expiry that wins when
 *   it comes before the default
 * @changelog 1.4 - factsFor() passes the owner's user id to the tool's renderer
 * @changelog 1.3 - propose(): a recipe-sourced proposal that replaces a pending
 *   one with the same provenance; approve executes a recipe-sourced action
 *   under ApprovedActionContext (specs/security_inventory.md S17); the card
 *   names the proposing recipe
 */
class ActionQueue {

    /** Resolved states an owner may still approve, until the action expires. */
    const REAPPROVABLE = [AiQueuedAction::STATUS_DECLINED, AiQueuedAction::STATUS_FAILED];

    /** Longest rendered fact line; a longer one is wrapped, never cut. */
    const FACT_LINE_MAX = 200;

    /** pg advisory lock namespace for resolving one action (resolve()). */
    const LOCK_CLASS = 42006;

    /** Ceiling on a verbatim result carried in an event row. Above the web
     *  tools' own 50k output caps, so in practice nothing is cut; a hard
     *  bound so a misbehaving tool cannot balloon the transcript. */
    const EVENT_RESULT_MAX = 60000;

    /** On the card of a web call: what the person is there to look for. */
    const WHY_WEB_ASKS = 'This chat holds content of yours and text somebody else wrote. '
        . 'Check that nothing of yours is in what would be sent.';

    /**
     * Queue one proposed tool call for $owner_id. Returns the created row.
     *
     * Sealing (the queue is a declared sealed sink from day one): when the
     * enqueueing process is hot, the arguments must land sealed to the owner —
     * and when they cannot be (no single attributable owner, a different
     * owner's scope, or no vault), the enqueue is REFUSED rather than stored
     * in the clear.
     *
     * @throws ActionQueueException when the tool cannot be queued
     */
    public static function enqueue(int $owner_id, string $tool_name, array $input,
            ?int $conversation_id = null, string $area = '',
            string $source_type = AiQueuedAction::SOURCE_CHAT, ?int $recipe_id = null,
            ?string $expires_utc = null): AiQueuedAction {
        if ($owner_id <= 0) {
            throw new ActionQueueException('A queued action needs an owner.');
        }
        $tool = RecipeToolRegistry::get($tool_name);
        if ($tool === null || !($tool instanceof QueueableToolInterface)) {
            // The one-card rule: no renderer, no queue entry — refuse the call.
            throw new ActionQueueException(
                "'$tool_name' cannot be queued for approval (it declares no card renderer), "
                . 'so it is not available here.');
        }

        $hot = SealedEgressGuard::isHot();
        $vault = null;
        if ($hot) {
            $hot_owner = SealedEgressGuard::ownerUserId();
            if ($hot_owner === null || (int)$hot_owner !== $owner_id) {
                throw new ActionQueueException(
                    'This proposal may quote protected content that cannot be attributed to '
                    . 'you alone, so it cannot be queued.');
            }
            $vault = UserEncryptionVault::loadForUser($owner_id);
            if ($vault === null || !$vault->key) {
                throw new ActionQueueException(
                    'This proposal may quote protected content and you have no vault to seal '
                    . 'it to, so it cannot be queued.');
            }
        }

        $row = new AiQueuedAction(NULL);
        $row->set('aqa_owner_user_id', $owner_id);
        $row->set('aqa_area', $area);
        $row->set('aqa_source_type', $source_type);
        $row->set('aqa_aic_conversation_id', $conversation_id ?: null);
        $row->set('aqa_rcp_recipe_id', $recipe_id ?: null);
        $row->set('aqa_tool', $tool_name);
        $row->set('aqa_status', AiQueuedAction::STATUS_PENDING);
        $row->set('aqa_create_time', gmdate('Y-m-d H:i:s'));
        $row->set('aqa_expires_time', self::expiryFor($expires_utc));
        // Cold: the arguments store in the clear, directly. Hot: the row is
        // INSERTed with the sealed column empty, then sealColumns() writes the
        // ciphertext (the AD binds to the row id, so the id must exist first).
        $encoded = json_encode($input, JSON_UNESCAPED_SLASHES);
        if (!$hot) {
            $row->set('aqa_arguments', $encoded);
        }
        $row->save();
        $row->load();

        if ($hot) {
            AiQueuedAction::sealColumns((int)$row->key, $vault, ['aqa_arguments' => $encoded]);
            $row->load();
        }
        return $row;
    }

    /**
     * A RECIPE's proposal — the schedule job drafting a calendar entry it read
     * in a stranger's mail (specs/security_inventory.md S17). Keyed on a
     * provenance field of the arguments so a re-judged item updates its
     * pending proposal instead of adding a second: a log-row reset and re-run
     * would otherwise line the queue with copies of one entry.
     *
     * A pending row whose arguments are sealed cannot be compared without the
     * owner's window, so it is left alone and a new proposal is queued beside
     * it; the owner sees two cards for one message in that rare case, never
     * a silently dropped one.
     *
     * @param string  $dedup_field the argument that carries the provenance
     * @param ?string $expires_utc when the proposal stops being answerable
     *   (Y-m-d H:i:s UTC), if sooner than the default expiry — a calendar
     *   entry's card is worthless once the event has ended
     */
    public static function propose(int $owner_id, int $recipe_id, string $area, string $tool_name,
            array $input, string $dedup_field, ?string $expires_utc = null): AiQueuedAction {
        $key = (string)($input[$dedup_field] ?? '');
        if ($key !== '') {
            $pending = new MultiAiQueuedAction([
                'owner_user_id' => $owner_id,
                'status'        => AiQueuedAction::STATUS_PENDING,
                'aqa_rcp_recipe_id' => $recipe_id,
                'aqa_tool'      => $tool_name,
            ]);
            foreach ($pending as $row) {
                if ($row->get('aqa_content_sealed')) continue;
                $stored = json_decode((string)$row->get('aqa_arguments'), true);
                if (!is_array($stored) || (string)($stored[$dedup_field] ?? '') !== $key) continue;
                if (SealedEgressGuard::isHot()) {
                    // The replacement may quote sealed content; a cold row cannot
                    // hold it. Let enqueue() seal a fresh one beside it.
                    break;
                }
                $row->set('aqa_arguments', json_encode($input, JSON_UNESCAPED_SLASHES));
                $row->set('aqa_create_time', gmdate('Y-m-d H:i:s'));
                $row->set('aqa_expires_time', self::expiryFor($expires_utc));
                $row->save();
                $row->load();
                return $row;
            }
        }
        return self::enqueue($owner_id, $tool_name, $input, null, $area,
            AiQueuedAction::SOURCE_RECIPE, $recipe_id, $expires_utc);
    }

    /** The default expiry, or the caller's if it comes first. */
    private static function expiryFor(?string $expires_utc): string {
        $default = gmdate('Y-m-d H:i:s', time() + AiQueuedAction::DEFAULT_EXPIRY_DAYS * 86400);
        if ($expires_utc === null || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $expires_utc)) {
            return $default;
        }
        return min($default, $expires_utc);
    }

    /**
     * The platform-rendered facts for a card: the queued tool's own renderer
     * over the literal stored arguments, a long line wrapped and never cut. Null when the row
     * is sealed and the owner's window is not open (the card then renders as
     * locked). The renderer's output is the card's substance — model prose
     * never reaches it.
     */
    public static function factsFor(AiQueuedAction $row): ?array {
        $arguments = self::openArguments($row);
        return $arguments === null ? null : self::factsFrom($row, $arguments);
    }

    private static function factsFrom(AiQueuedAction $row, array $arguments): array {
        $tool = RecipeToolRegistry::get((string)$row->get('aqa_tool'));
        if ($tool === null || !($tool instanceof QueueableToolInterface)) {
            // The tool vanished since the proposal (plugin removed) — the card
            // still has to say what it would have done.
            return ['Run ' . (string)$row->get('aqa_tool') . ' (this tool is no longer installed)'];
        }
        // The owner rides along for a tool whose facts depend on who is
        // looking (a time in their zone, a source they may or may not read).
        $lines = [];
        foreach ($tool->renderProposedAction($arguments, (int)$row->get('aqa_owner_user_id')) as $line) {
            // Kept as the tool wrote it: a space where a long value was
            // wrapped is part of the value.
            $line = (string)$line;
            if (trim($line) === '') continue;
            foreach (mb_strlen($line) > self::FACT_LINE_MAX ? ProposedActionFacts::wrapped($line) : [$line] as $part) {
                $lines[] = $part;
            }
        }
        return $lines !== [] ? $lines : ['Run ' . (string)$row->get('aqa_tool')];
    }

    /**
     * The card as labelled fields, for a tool that can state them
     * (ProposalFieldsInterface); null for every other tool, whose card is its
     * lines.
     */
    private static function fieldsFrom(AiQueuedAction $row, array $arguments): ?array {
        $tool = RecipeToolRegistry::get((string)$row->get('aqa_tool'));
        if (!($tool instanceof ProposalFieldsInterface)) return null;
        $card = $tool->proposalFields($arguments, (int)$row->get('aqa_owner_user_id'));
        $fields = [];
        foreach ((array)($card['fields'] ?? []) as $f) {
            if (!is_array($f) || trim((string)($f['label'] ?? '')) === '') continue;
            $fields[] = [
                'label'   => (string)$f['label'],
                'value'   => (string)($f['value'] ?? ''),
                'display' => in_array($f['display'] ?? '', [ProposedActionFacts::DISPLAY_LINE,
                    ProposedActionFacts::DISPLAY_CLAMP], true) ? $f['display'] : ProposedActionFacts::DISPLAY_TEXT,
            ];
        }
        return [
            'kicker'   => (string)($card['kicker'] ?? ''),
            'headline' => (string)($card['headline'] ?? ''),
            'fields'   => $fields,
        ];
    }

    /**
     * Resolve one action as its owner. 'approve' executes the call in
     * THIS request, re-validating against live state exactly as the tool
     * always does (allowlists, opt-ins, authenticate_write, the logic file's
     * own gauntlet); a validation miss or execution error resolves the row
     * `failed` with the reason — an approved action never silently
     * half-happens. 'decline' resolves the row and runs nothing. Either way
     * the resolution is appended to the source conversation as an event, so
     * the model knows on its next turn.
     *
     * A declined or failed action may still be approved until it expires —
     * a decline the owner regrets, or a failure whose cause has since been
     * fixed. It runs exactly as a pending one would; nothing else reopens.
     *
     * One request at a time: an approval runs for as long as its tool does,
     * and a second click, or the same card in another tab, that arrives
     * meanwhile is refused rather than running it again. The lock is the
     * database connection's, so a request that dies lets go of it.
     *
     * @return AiQueuedAction the resolved row (fresh)
     * @throws ActionQueueException on every refusal (not the owner's, not
     *         pending, expired, being resolved) — idempotent-safe: the card
     *         refreshes to its true state.
     */
    public static function resolve(int $action_id, int $user_id, string $resolution): AiQueuedAction {
        if (!in_array($resolution, ['approve', 'decline'], true)) {
            throw new ActionQueueException('Invalid resolution.');
        }
        $db = DbConnector::get_instance()->get_db_link();
        $lock = [self::LOCK_CLASS, $action_id & 0x7FFFFFFF];
        $q = $db->prepare('SELECT pg_try_advisory_lock(?, ?)');
        $q->execute($lock);
        if (!$q->fetchColumn()) {
            throw new ActionQueueException('This action is being run right now. Look again in a moment.');
        }
        try {
            return self::resolveHeld($action_id, $user_id, $resolution);
        } finally {
            try {
                $db->prepare('SELECT pg_advisory_unlock(?, ?)')->execute($lock);
            } catch (\Throwable $e) {
                // The connection is gone or its transaction failed; what
                // resolveHeld() threw is the error to report.
                error_log('ActionQueue: lock of action ' . $action_id . ' not released: ' . $e->getMessage());
            }
        }
    }

    /** resolve(), with the action's lock held: the row is read here, after it is ours. */
    private static function resolveHeld(int $action_id, int $user_id, string $resolution): AiQueuedAction {
        $row = new AiQueuedAction($action_id, TRUE);
        if (!$row->key || $row->get('aqa_delete_time')
                || (int)$row->get('aqa_owner_user_id') !== $user_id) {
            throw new ActionQueueException('No such pending action of yours.');
        }
        $status = (string)$row->get('aqa_status');
        if ($status !== AiQueuedAction::STATUS_PENDING
                && !($resolution === 'approve' && in_array($status, self::REAPPROVABLE, true))) {
            throw new ActionQueueException('This action is already ' . $status . '.');
        }
        if (self::isOverdue($row)) {
            if ($status !== AiQueuedAction::STATUS_PENDING) {
                throw new ActionQueueException('This proposal has expired, so it can no longer run.');
            }
            self::markResolved($row, AiQueuedAction::STATUS_EXPIRED, null);
            throw new ActionQueueException('This proposal expired before it was resolved, so it can no longer run.');
        }

        if ($resolution === 'decline') {
            self::markResolved($row, AiQueuedAction::STATUS_DECLINED, null);
            $row->load();
            self::appendResolutionEvent($row, 'declined', null);
            return $row;
        }

        // Approve — execute now, in-request, as the owner.
        $arguments = self::openArguments($row);
        if ($arguments === null) {
            throw new ActionQueueException(
                'This proposal is sealed to your vault — unlock it to approve.');
        }

        // Execution scope (model/action allowlists) lives on the source: the
        // conversation for a chat proposal, the recipe for a recipe's. Without
        // either there is nothing safe to execute under.
        $ctx = null;
        $conv_id = (int)$row->get('aqa_aic_conversation_id');
        $recipe_id = (int)$row->get('aqa_rcp_recipe_id');
        if ($conv_id > 0) {
            $conversation = new AiConversation($conv_id, TRUE);
            if ($conversation->key && !$conversation->get('aic_delete_time')) {
                require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatTurnContext.php'));
                $ctx = new ChatTurnContext($conversation, $user_id);
            }
        } elseif ($recipe_id > 0) {
            require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipes_class.php'));
            $recipe = new Recipe($recipe_id, TRUE);
            if ($recipe->key && !$recipe->get('rcp_delete_time')
                    && (int)$recipe->get('rcp_owner_user_id') === $user_id) {
                require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ApprovedActionContext.php'));
                $ctx = new ApprovedActionContext($recipe, $user_id);
            }
        }
        if ($ctx === null) {
            self::markResolved($row, AiQueuedAction::STATUS_FAILED,
                ['error' => $conv_id > 0
                    ? 'The conversation this action came from no longer exists.'
                    : 'The recipe this action came from no longer exists.']);
            $row->load();
            return $row;
        }

        // Opening sealed arguments made this request hot. The owner was shown
        // these literal values and approved them, so the action may write them
        // where it writes — a calendar entry, a record — in the clear.
        if (!empty($row->get('aqa_content_sealed'))) {
            SealedEgressGuard::consentToValues($arguments, $user_id, 'aqa:' . (int)$row->key);
        }

        require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/AgentLoop.php'));
        $tool_use = [
            'type'  => 'tool_use',
            'id'    => 'toolu_queued_' . (int)$row->key,
            'name'  => (string)$row->get('aqa_tool'),
            'input' => $arguments,
        ];
        $block = AgentLoop::executeApproved($tool_use, $ctx);

        $is_error = !empty($block['is_error']);
        $content = $block['content'] ?? '';
        $summary = is_array($content) ? '[content blocks]' : (string)$content;
        $result = $is_error ? ['error' => $summary] : ['status' => 'success', 'summary' => $summary];

        self::markResolved($row,
            $is_error ? AiQueuedAction::STATUS_FAILED : AiQueuedAction::STATUS_APPROVED,
            $result);
        $row->load();
        // A queued egress call's result IS the content the model asked for —
        // carry it back verbatim, not as a one-line summary.
        require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RiskHeuristic.php'));
        $verbatim = !$is_error && in_array((string)$row->get('aqa_tool'),
            RiskHeuristic::WEB_EGRESS_TOOLS, true);
        self::appendResolutionEvent($row, $is_error ? 'failed' : 'approved',
            self::resultLine($result), $verbatim);
        return $row;
    }

    /** A pending row past its expiry can never execute; sweep it on sight. */
    public static function expireOverdueFor(int $user_id): void {
        $db = DbConnector::get_instance()->get_db_link();
        $q = $db->prepare(
            "UPDATE aqa_ai_queued_actions
                SET aqa_status = ?, aqa_resolved_time = ?
              WHERE aqa_owner_user_id = ? AND aqa_status = ?
                AND aqa_expires_time IS NOT NULL AND aqa_expires_time < ?
                AND aqa_delete_time IS NULL");
        $now = gmdate('Y-m-d H:i:s');
        $q->execute([AiQueuedAction::STATUS_EXPIRED, $now, $user_id,
            AiQueuedAction::STATUS_PENDING, $now]);
    }

    /** Pending count for the AI button's badge — one indexed count. */
    public static function pendingCount(int $user_id): int {
        $db = DbConnector::get_instance()->get_db_link();
        $q = $db->prepare(
            "SELECT count(*) FROM aqa_ai_queued_actions
              WHERE aqa_owner_user_id = ? AND aqa_status = ?
                AND (aqa_expires_time IS NULL OR aqa_expires_time >= ?)
                AND aqa_delete_time IS NULL");
        $q->execute([$user_id, AiQueuedAction::STATUS_PENDING, gmdate('Y-m-d H:i:s')]);
        return (int)$q->fetchColumn();
    }

    /** Whether the owner has any action no longer pending — the Past list has something to show. */
    public static function hasResolved(int $user_id): bool {
        $db = DbConnector::get_instance()->get_db_link();
        $q = $db->prepare(
            "SELECT 1 FROM aqa_ai_queued_actions
              WHERE aqa_owner_user_id = ? AND aqa_status <> ? AND aqa_delete_time IS NULL
              LIMIT 1");
        $q->execute([$user_id, AiQueuedAction::STATUS_PENDING]);
        return $q->fetchColumn() !== false;
    }

    /** One action as the card shape every surface renders. */
    public static function card(AiQueuedAction $row): array {
        $arguments = self::openArguments($row);
        $facts = $arguments === null ? null : self::factsFrom($row, $arguments);
        $fields = $arguments === null ? null : self::fieldsFrom($row, $arguments);
        $result = null;
        $model_note = null;
        if ($facts !== null) {
            // The window can close between the arguments and these reads (the
            // idle cap ends it on the read itself); that is a locked card.
            try {
                $raw = (string)$row->get('aqa_result');
                $model_note = (string)$row->get('aqa_model_note');
            } catch (VaultLockedException $e) {
                $facts = $fields = $raw = $model_note = null;
            }
            $decoded = ($raw !== null && $raw !== '') ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $result = isset($decoded['error']) ? self::failureLine((string)$decoded['error'])
                    : self::resultLine($decoded);
                if (mb_strlen($result) > 500) $result = mb_substr($result, 0, 499) . '…';
            }
        }
        $status = (string)$row->get('aqa_status');
        $web = in_array((string)$row->get('aqa_tool'), RiskHeuristic::WEB_EGRESS_TOOLS, true);
        return [
            'action_id'       => (int)$row->key,
            'tool'            => (string)$row->get('aqa_tool'),
            'area'            => (string)$row->get('aqa_area'),
            'status'          => $status,
            'locked'          => $facts === null,
            'facts'           => $facts,
            // Labelled fields when the tool states them; the lines otherwise.
            'kicker'          => $fields['kicker'] ?? null,
            'headline'        => $fields['headline'] ?? null,
            'fields'          => $fields['fields'] ?? null,
            'can_approve'     => $facts !== null && !self::isOverdue($row)
                && ($status === AiQueuedAction::STATUS_PENDING || in_array($status, self::REAPPROVABLE, true)),
            'model_note'      => $model_note,
            // A web call: why it asks, and that the chat goes on once it ran.
            'why'             => $web && $status === AiQueuedAction::STATUS_PENDING ? self::WHY_WEB_ASKS : null,
            'continues'       => $web && (int)$row->get('aqa_aic_conversation_id') > 0,
            'result'          => $result,
            'source_type'     => (string)$row->get('aqa_source_type'),
            'recipe_name'     => self::recipeName((int)$row->get('aqa_rcp_recipe_id')),
            'conversation_id' => (int)$row->get('aqa_aic_conversation_id') ?: null,
            'created_time'    => (string)$row->get('aqa_create_time'),
            'expires_time'    => (string)$row->get('aqa_expires_time'),
            'resolved_time'   => (string)$row->get('aqa_resolved_time'),
        ];
    }

    /**
     * A failure as the owner reads it on the card. A tool's own refusal
     * ("create_calendar_entry error: end_local must be after start_local.")
     * loses its tool-name prefix; an exception the tool did not expect
     * ("SomeException: …") is internal detail, so the card says only that
     * it broke. The stored result keeps the full text for the conversation
     * and the trace.
     */
    private static function failureLine(string $error): string {
        if (preg_match('/^[A-Za-z_\\\\]*(?:Exception|Error): /', $error)) {
            return 'It hit an internal error before it could finish.';
        }
        return preg_replace('/^[a-z_]+ error: /', '', $error);
    }

    /** The proposing recipe's name for the card, or null for a chat proposal. */
    private static function recipeName(int $recipe_id): ?string {
        if ($recipe_id <= 0) return null;
        require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipes_class.php'));
        $recipe = new Recipe($recipe_id, TRUE);
        return $recipe->key ? (string)$recipe->get('rcp_name') : null;
    }

    /**
     * One plain sentence from a stored execution result. The stored value is
     * {error} or {status, summary}, where summary is the raw tool result —
     * often itself a JSON envelope. The card gets the envelope's own summary
     * line when it has one, never the raw JSON.
     */
    private static function resultLine(array $decoded): string {
        if (isset($decoded['error'])) return (string)$decoded['error'];
        $summary = (string)($decoded['summary'] ?? '');
        $inner = json_decode($summary, true);
        if (is_array($inner)) {
            if (!empty($inner['summary'])) return (string)$inner['summary'];
            if (!empty($inner['message'])) return (string)$inner['message'];
            if (($inner['status'] ?? '') === 'success') {
                $what = (string)($inner['model'] ?? $inner['action'] ?? '');
                $key = isset($inner['key']) ? ' #' . $inner['key'] : '';
                return trim('Completed' . ($what !== '' ? " — $what$key" : '') . '.');
            }
        }
        return $summary;
    }

    // ---- internals ----

    /** The literal arguments, opened if sealed — or null while locked. */
    private static function openArguments(AiQueuedAction $row): ?array {
        if (!empty($row->get('aqa_content_sealed'))) {
            $owner_id = (int)$row->get('aqa_owner_user_id');
            if (!VaultUnlock::isOpen($owner_id, UserEncryptionVault::SCOPE_USER)) {
                return null;
            }
        }
        // isOpen() can say yes while the read itself is refused (the idle cap
        // ends the window on the content read), so the read decides.
        try {
            $raw = (string)$row->get('aqa_arguments');
        } catch (VaultLockedException $e) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Terminal-state write. The result seals whenever the row itself is
     * sealed (re-using the row DEK, openable only in-window — which approval
     * has by construction) or the resolving process is hot.
     */
    private static function markResolved(AiQueuedAction $row, string $status, ?array $result): void {
        $cols = [
            'aqa_status'        => $status,
            'aqa_resolved_time' => gmdate('Y-m-d H:i:s'),
        ];
        $encoded = $result !== null ? json_encode($result, JSON_UNESCAPED_SLASHES) : null;

        $row_sealed = !empty($row->get('aqa_content_sealed'));
        $hot = SealedEgressGuard::isHot();
        if ($encoded !== null && ($row_sealed || $hot)) {
            $owner_id = (int)$row->get('aqa_owner_user_id');
            AiQueuedAction::updateColumns((int)$row->key, $cols);
            $vault = UserEncryptionVault::loadForUser($owner_id);
            if ($vault === null || !$vault->key) {
                error_log('ActionQueue: result for action ' . (int)$row->key
                    . ' not retained — no vault to seal it to.');
                return;
            }
            $reuse_dek = null;
            if ($row_sealed) {
                // Same-DEK reseal so the already-sealed arguments still open.
                $key = VaultUnlock::secretKey($owner_id);
                if ($key === null) {
                    error_log('ActionQueue: result for action ' . (int)$row->key
                        . ' not retained — row is sealed and the window closed mid-resolve.');
                    return;
                }
                require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
                $reuse_dek = (new VaultCrypto())->openItemDek(
                    (string)$row->get('aqa_sealed_key'), $key);
            }
            AiQueuedAction::sealColumns((int)$row->key, $vault,
                ['aqa_result' => $encoded], $reuse_dek);
            return;
        }

        if ($encoded !== null) $cols['aqa_result'] = $encoded;
        AiQueuedAction::updateColumns((int)$row->key, $cols);
    }

    private static function isOverdue(AiQueuedAction $row): bool {
        $expires = (string)$row->get('aqa_expires_time');
        return $expires !== '' && substr($expires, 0, 19) < gmdate('Y-m-d H:i:s');
    }

    /**
     * Tell the source conversation how its proposal resolved — an EVENT row
     * the transcript shows as a neutral chip and the model reads on its next
     * turn. Sealed like any other content on a protected conversation; a
     * failure to append never un-resolves the action.
     *
     * $verbatim carries the result at full length (bounded by
     * EVENT_RESULT_MAX) instead of the one-line 400-char summary — the
     * approved-egress path, where the result is the content itself.
     */
    private static function appendResolutionEvent(AiQueuedAction $row, string $outcome,
            ?string $summary, bool $verbatim = false): void {
        $conv_id = (int)$row->get('aqa_aic_conversation_id');
        if ($conv_id <= 0) return;
        try {
            $conversation = new AiConversation($conv_id, TRUE);
            if (!$conversation->key || $conversation->get('aic_delete_time')) return;

            $facts = self::factsFor($row);
            $headline = $facts !== null && $facts !== [] ? $facts[0] : ('Action ' . (string)$row->get('aqa_tool'));
            $outcome_phrase = $outcome === 'approved' ? 'the owner approved it and it ran'
                : ($outcome === 'failed' ? 'the owner approved it but it failed'
                : 'the owner declined it; do not retry it');
            $open = '[Queued action #' . (int)$row->key . ' — ' . $headline . ' — ' . $outcome_phrase;
            $has_result = $summary !== null && trim($summary) !== '';
            if (!$has_result) {
                $text = $open . '.]';
            } elseif ($verbatim) {
                // Egress: the fetched content is the value. Carry it AFTER the
                // narration, past a separator, so the history builder frames it as
                // untrusted and windows it while the narration stays trusted. On a
                // protected conversation the whole row seals.
                $text = $open . '.]' . AiConversationMessage::EVENT_RESULT_SEP
                      . self::boundResult($summary, true);
            } else {
                $text = $open . '. Result: ' . self::boundResult($summary, false) . ']';
            }

            // save() seals the text on a protected conversation (public key only,
            // so this works with the owner's window closed).
            $msg = new AiConversationMessage(NULL);
            $msg->set('aim_aic_conversation_id', $conv_id);
            $msg->set('aim_role', AiConversationMessage::ROLE_EVENT);
            $msg->set('aim_status', AiConversationMessage::STATUS_COMPLETE);
            $msg->set('aim_create_time', gmdate('Y-m-d H:i:s'));
            $msg->set('aim_content', $text);
            $msg->save();
            AiConversation::updateColumns($conv_id, [
                'aic_update_time' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            error_log('ActionQueue: could not append resolution event for action '
                . (int)$row->key . ': ' . $e->getMessage());
        }
    }

    /** The event row's result text: a one-line summary for writes, the full
     *  content (up to EVENT_RESULT_MAX) for approved egress. */
    private static function boundResult(string $summary, bool $verbatim): string {
        $max = $verbatim ? self::EVENT_RESULT_MAX : 400;
        return mb_strlen($summary) > $max
            ? mb_substr($summary, 0, $max - 1) . '…' : $summary;
    }

}
