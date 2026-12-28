<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversations_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversation_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatRunner.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatControls.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatLevel.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatSeal.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatTurn.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));

/**
 * The security-critical send sequence shared by BOTH chat_send surfaces — the
 * /api/v1 action (logic/chat_send_logic.php) and the web AJAX endpoint
 * (views/admin/chat_send.php) — and the unlock-first gate that surface
 * shares too.
 *
 * These steps decide the security level, hold protected content out of the first
 * insert, gate on the vault window, and seal-after-insert. They are identical
 * across surfaces and must stay that way: a fix applied to one copy but not the
 * other would silently write plaintext or skip the unlock gate on the other
 * surface. Each method does the work and returns plain data / mutates the model;
 * the caller owns its own response shape (LogicResult vs echo) and execution
 * dispatch (CLI worker vs fastcgi detach), which legitimately differ.
 */
class ChatSend {

    /**
     * Build a NEW (unsaved) conversation from composer input: owner, model,
     * seeded controls, the resolved security level and Local models only add-on
     * (which pins the model to a local one), and the held-out title/instructions — kept out
     * of the first insert so no plaintext content lands at rest on a protected
     * chat. Returns ['conversation','level','title','instructions']; the caller
     * persists it with persistNewConversation() after uploads validate. A
     * requested level chat doesn't offer returns ['error' => message] instead.
     */
    public static function buildNewConversation(int $uid, array $input, string $message): array {
        // Security level: the composer's choice or the plugin default, downgraded
        // when its prerequisites (vault / local model) are missing (Phase 1). A
        // level asked for that chat doesn't offer is refused before anything is built.
        $requested_level = $input['security_level'] ?? null;
        $level = ChatLevel::resolveForNew($requested_level, $uid);
        if ($level === null) {
            return ['error' => 'Unknown privacy level — choose Standard or Private.'];
        }
        $c = new AiConversation(NULL);
        $c->set('aic_owner_user_id', $uid);
        ChatControls::seedNewConversation($c, $input);
        $c->set('aic_security_level', $level);
        // The Local models only add-on: the composer's choice or the plugin
        // default, kept only on a Private chat with a local model to pin to.
        $local_only = ChatLevel::resolveLocalOnlyForNew($input['local_models_only'] ?? null, $level, $requested_level);
        $c->set('aic_local_models_only', $local_only);
        // The starting model follows the add-on: a local-only chat's content
        // never leaves the box, so it starts on something local. Asked once, of
        // the add-on, rather than setting a default and then correcting it.
        if ((string)$c->get('aic_model') === '') {
            $c->set('aic_model', ChatRunner::defaultModelFor($local_only));
        } elseif ($local_only
                && !ChatLevel::isLocalModel((string)$c->get('aic_model'))) {
            $c->set('aic_model', ChatLevel::localDefaultModel());
        }
        // Title (and any seeded instructions) are content: on a protected chat
        // hold them out of the first insert and seal them once the id exists, so
        // no plaintext title/instructions ever land at rest.
        $title = ChatTurn::deriveTitle($message !== '' ? $message : 'New chat');
        $instructions = (string)$c->get('aic_instructions');
        if (ChatSeal::isProtectedLevel($level)) {
            $c->set('aic_instructions', '');
        } else {
            $c->set('aic_title', $title);
        }
        return ['conversation' => $c, 'level' => $level, 'title' => $title, 'instructions' => $instructions];
    }

    /**
     * The unlock-first gate. A protected conversation seals with the public key
     * alone, but the turn must decrypt its history to build the model payload —
     * so starting/continuing one needs an open vault window. True => the caller
     * returns its own 'locked' response before persisting anything; the client
     * unlocks then resubmits.
     */
    public static function lockedForWrite(int $uid, bool $protected): bool {
        return $protected && !VaultUnlock::isOpen($uid);
    }

    /**
     * May this chat go on without a new message? An approved web call puts the
     * page it fetched on the transcript for the next turn to read, so that turn
     * has what it needs: the newest row says how a proposed action came out, and
     * no turn is running.
     */
    public static function canContinue(AiConversation $c): bool {
        if (!$c->key) return false;
        $rows = new MultiAiConversationMessage(['conversation_id' => (int)$c->key, 'deleted' => false],
            ['aim_conversation_message_id' => 'DESC'], 1);
        $last = $rows->first();
        return $last !== null && $last->get('aim_role') === AiConversationMessage::ROLE_EVENT
            && !count(new MultiAiConversationMessage(['conversation_id' => (int)$c->key, 'deleted' => false,
                'aim_role' => AiConversationMessage::ROLE_ASSISTANT, 'aim_status' => AiConversationMessage::STATUS_RUNNING]));
    }

    const NOTHING_TO_CONTINUE = 'There is no new result for the chat to go on with.';

    /**
     * Persist a freshly built conversation. On a Private chat save() seals the
     * title/instructions under a fresh DEK once the id (which the AD binds to)
     * exists; a Standard chat's title was already set in memory by
     * buildNewConversation().
     */
    public static function persistNewConversation(AiConversation $c, bool $protected,
            string $title, string $instructions): void {
        if ($protected) {
            $c->set('aic_title', $title);
            $c->set('aic_instructions', $instructions);
        }
        $c->prepare();
        $c->save();
        $c->load();   // refresh so get('aic_title') decrypts in-window
    }

    /**
     * Persist the user's message (complete on insert; content may be empty when
     * the turn is attachments-only). On a protected chat save() inserts the row
     * with its content column empty and seals the content under a fresh
     * per-message DEK in the same transaction — the AD needs the row id, and no
     * plaintext prompt ever lands at rest. The row gets its DEK even when the
     * content is empty, since its attachments seal under it. Returns the loaded
     * row (sealed columns decrypt in-window on read).
     */
    public static function persistUserMessage(AiConversation $c, bool $protected, string $message): AiConversationMessage {
        $m = new AiConversationMessage(NULL);
        $m->set('aim_aic_conversation_id', (int)$c->key);
        $m->set('aim_role', AiConversationMessage::ROLE_USER);
        $m->set('aim_content', $message);
        $m->prepare();
        $m->save();
        $m->load();
        return $m;
    }
}
