<?php
/**
 * Joinery AI — chat control metadata (API action).
 * POST /api/v1/action/joinery_ai/chat_controls
 *
 * The model catalog and the resolved default control values, so a native
 * settings sheet can populate its model picker and show inherited defaults as
 * placeholders. Global (not per-conversation); the per-chat stored values ride
 * back on chat_thread's `conversation.controls`.
 */
function chat_controls_logic(array $input): LogicResult {
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/LlmProviderFactory.php'));
    require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatRunner.php'));

    $session = SessionControl::get_instance();
    if (!(int)$session->get_user_id()) return LogicResult::error('Sign in required.');

    $settings = Globalvars::get_instance();

    // The composer warns before sending sensitive-looking text somewhere it
    // would leave the box. That is the same trust class the sealed-egress gate
    // reads, so a warning and a gate can no longer disagree about a model —
    // which they could when one asked the provider about its training policy
    // and the other asked whether the bytes left the hardware.
    $models = [];
    foreach (LlmProviderFactory::chatModels() as $id => $label) {
        $trust = 'cloud';
        try {
            $trust = (string)(AiEndpointRegistry::trustForModel((string)$id) ?: 'cloud');
        } catch (Throwable $e) {
            // No usable catalog — warn, which is the safe side.
        }
        $models[] = [
            'id'      => (string)$id,
            'label'   => (string)$label,
            'trust'   => $trust,
            // Kept for the existing composer: "no warning needed" is true for
            // anything that does not reach a general cloud vendor.
            'private' => $trust !== 'cloud',
        ];
    }

    $brave_key_set = (string)$settings->get_setting('joinery_ai_brave_search_api_key') !== '';

    $thinking_levels = [];
    foreach (AiModelRequirement::THINKING_LEVELS as $id => $label) {
        $thinking_levels[] = ['id' => $id, 'label' => $label];
    }

    return LogicResult::render([
        'models'               => $models,
        'thinking_levels'      => $thinking_levels,
        'web_search_available' => $brave_key_set,
        'defaults'             => [
            'model'          => ChatRunner::defaultModel(),
            'thinking_level' => (string)$settings->get_setting('joinery_ai_default_thinking_level') ?: 'off',
            'temperature'    => (string)$settings->get_setting('joinery_ai_default_temperature'),
            'top_p'          => (string)$settings->get_setting('joinery_ai_default_top_p'),
            'max_tokens'     => (string)$settings->get_setting('joinery_ai_chat_max_tokens'),
            'web_search'     => $brave_key_set
                && (string)$settings->get_setting('joinery_ai_default_web_search') === '1',
            'memory_access'  => (string)$settings->get_setting('joinery_ai_memory_default_on') === '1',
        ],
    ]);
}

function chat_controls_logic_descriptor() {
    return ['requires_session' => true,
            'auth' => ['min_user_permission' => 0],
            'description' => 'AI chat control metadata: the model catalog and the default control values.'];
}
