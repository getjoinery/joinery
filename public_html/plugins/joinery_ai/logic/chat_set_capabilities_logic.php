<?php
/**
 * Joinery AI — set one per-chat control (API action).
 * POST /api/v1/action/joinery_ai/chat_set_capabilities
 *   { conversation_id, field, value }
 *   or the legacy toggle form { conversation_id, capability, enabled }
 *
 * Validates and persists one control (model, temperature, top_p, max_tokens,
 * instructions, thinking_level, or a data_access / web_search toggle), the
 * privacy level, or the Local models only add-on on an existing conversation through the same ChatControls validator the web status
 * strip uses. New chats seed their controls on the first chat_send instead.
 */
function chat_set_capabilities_logic(array $input): LogicResult {
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversations_class.php'));
    require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatControls.php'));
    require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatLevel.php'));

    $session = SessionControl::get_instance();
    $uid = (int)$session->get_user_id();
    if (!$uid) return LogicResult::error('Sign in required.');

    $conversation_id = (int)($input['conversation_id'] ?? 0);
    $conversation = new AiConversation($conversation_id, true);
    if (!$conversation->key
            || (int)$conversation->get('aic_owner_user_id') !== $uid
            || $conversation->get('aic_delete_time')) {
        return LogicResult::error('Conversation not found.');
    }

    // Generic field/value form, or the legacy capability/enabled toggle form.
    if (array_key_exists('field', $input)) {
        $field = (string)$input['field'];
        $value = $input['value'] ?? '';
    } elseif (array_key_exists('capability', $input)) {
        $field = (string)$input['capability'];
        $value = !empty($input['enabled']) ? '1' : '0';
    } else {
        return LogicResult::error('Missing field.');
    }

    // Changing the encryption level is its own operation (it reseals/reveals stored
    // content and enforces prerequisites) — not a plain column write. A refusal
    // carrying requires_stepup asks the page to confirm and retry; `remaining`
    // is what chat_level_batch still has to converge.
    if ($field === 'security_level') {
        // An app that reads protected chats may protect one, never open one for good.
        if (!ApiAuth::isBrowserSessionPrincipal() && !ChatSeal::isProtectedLevel((string)$value)) {
            return LogicResult::error('Make this chat Standard on the website.');
        }
        $result = ChatLevel::changeLevel($conversation, (string)$value, $uid);
        if (!$result['ok']) {
            return LogicResult::error($result['error'], !empty($result['requires_stepup']) ? ['requires_stepup' => true] : []);
        }
        return LogicResult::render(['field' => $field, 'security_level' => $result['level'],
            'remaining' => (int)$result['remaining']]);
    }
    // The Local models only add-on — one-way, and turning it on pins the model.
    if ($field === 'local_models_only') {
        $on = in_array(strtolower(trim((string)$value)), ['1', 'true', 'on', 'yes'], true);
        $result = ChatLevel::setLocalModelsOnly($conversation, $on, $uid);
        if (!$result['ok']) return LogicResult::error($result['error']);
        return LogicResult::render(['field' => $field, 'local_models_only' => $result['local_models_only']]);
    }

    try {
        [$column, $stored] = ChatControls::validate($field, $value);
    } catch (InvalidArgumentException $e) {
        return LogicResult::error($e->getMessage());
    }

    // A local-only chat pins inference to a local model — refuse a cloud model.
    if ($field === 'model' && $conversation->localModelsOnly()
            && $stored !== '' && !ChatLevel::isLocalModel((string)$stored)) {
        return LogicResult::error('This chat is set to Local models only — it can only use a model '
            . 'running on your own hardware. Choose a local model.');
    }

    // aic_instructions is content (sealed on a protected chat, which needs the
    // window to reseal). Every other control is cleartext and a targeted UPDATE.
    if ($column === 'aic_instructions') {
        if (ChatSeal::lockedForContentEdit($conversation)) {
            return LogicResult::render(['locked' => true, 'conversation_id' => (int)$conversation->key,
                'message' => 'Unlock your vault to edit this protected chat’s instructions.']);
        }
        ChatSeal::setConversationContent($conversation, 'aic_instructions', $stored);
    } else {
        AiConversation::updateColumns((int)$conversation->key, [$column => $stored]);
    }

    return LogicResult::render(['field' => $field]);
}

function chat_set_capabilities_logic_descriptor() {
    return ['requires_session' => true,
            // The conversation's owner sets their own chat's controls (the
            // logic's rule): signed in is enough, admin or member.
            'auth' => ['min_user_permission' => 0],
            'description' => 'Set one AI chat control (model, temperature, thinking level, or a capability toggle) on an existing conversation.',
            'input' => [
                'conversation_id' => ['type' => 'int', 'required' => true, 'label' => 'Conversation ID'],
                'field' => ['type' => 'string', 'required' => false, 'label' => 'Control to set (model, temperature, top_p, max_tokens, instructions, thinking_level, attachment_mode, security_level, local_models_only, or a capability)'],
                'value' => ['type' => 'string', 'required' => false, 'label' => 'New value'],
                'capability' => ['type' => 'string', 'required' => false, 'label' => 'Capability toggle (legacy form)'],
                'enabled' => ['type' => 'bool', 'required' => false, 'label' => 'Capability on/off (legacy form)'],
            ]];
}
