<?php
/**
 * joinery_ai plugin bootstrap — the plugin's declared load point (the top-level
 * `bootstrap` key in plugin.json), loaded once per request by the plugin
 * bootstrap loader (PluginBootstraps) whenever the plugin is active. Wires AI
 * chat into the Sealed Vault's generic consumer hooks (docs/sealed_vault.md
 * § The consumer contract), mirroring the mailbox bootstrap: the File decrypt
 * hook for sealed chat-upload bytes, and the rotation re-seal / window-wipe
 * callbacks.
 *
 * The sealed-field model hooks ($sealed_fields on AiConversation /
 * AiConversationMessage / AiMessageAttachment) need no registration here — they
 * are declared on the classes, which are required wherever a row is read.
 *
 * It also registers the AI pipeline as a deferred-work consumer
 * (specs/in_window_deferred_work.md): recipes whose job reads sealed mail run
 * in the owner's unlock window rather than on a schedule.
 *
 * @version 1.9 - the wizard may save the Venice API key
 * @version 1.8 - on a site with hosted AI credit, the Finish later list says the privacy level is not chosen,
 *   not that no AI assistant is configured: the assistant already works there
 * @version 1.7 - the AI assistant step stays drawn once done (render_when_done), so its Test button and Saved
 *   line show after a save and a hosted site can change its privacy level there
 * @version 1.6 - ai_pipeline runs in the long lane (VaultDeferredWork § Two lanes)
 * @version 1.5 - the reseal callback covers RecipeRun and AiQueuedAction: a rotation left
 *   every run and queued action on the old key
 * @version 1.5 - the AI assistant step asks a site with hosted AI credit its privacy level (joinery_ai_hosted_privacy)
 * @version 1.4 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.3
 * @changelog 1.3 - registers the ai_provider setup wizard step
 *   (specs/setup_wizard.md § Step 7) into the SetupSteps registry.
 * @changelog 1.2 - the reseal callback covers soft-deleted conversations and
 *   messages: a deleted row is restorable, and one left on a retired generation
 *   would come back permanently unreadable.
 */

require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversations_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/conversation_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/message_attachments_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatSeal.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatAsync.php'));

// --- Deferred work consumer (specs/in_window_deferred_work.md) ---
// A pipeline job that reads sealed content cannot run from cron, because a
// command-line worker never holds an unlock window. Those recipes run here
// instead: in slices, inside the owner's own request, while their vault is open.
// The long lane gives them a request of their own: a model call can take
// minutes, and nothing a page waits on should queue behind it. Parsing still
// leads: a long consumer reports no work while mail is waiting to be parsed,
// because the email jobs skip unparsed mail.
require_once(PathHelper::getIncludePath('includes/VaultDeferredWork.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeVaultScope.php'));
VaultDeferredWork::register(
    'ai_pipeline',
    function (int $user_id): bool {
        return RecipeVaultScope::hasWork($user_id);
    },
    function (int $user_id, VaultKey $key, float $deadline): int {
        return RecipeVaultScope::drain($user_id, $key, $deadline);
    },
    array('lane' => 'long')
);

// A chat whose privacy level changed converges in bounded passes; the page drives
// them while it is open, and this finishes whatever it did not, in the owner's
// window (ChatConversationLevel).
VaultDeferredWork::register(
    'ai_chat_level',
    function (int $user_id): bool {
        return ChatConversationLevel::hasWork($user_id);
    },
    function (int $user_id, VaultKey $key, float $deadline): int {
        return ChatConversationLevel::drain($user_id, $deadline);
    }
);

// --- Sealed-File decrypt hook (docs/sealed_vault.md § The two generic consumer hooks) ---
// A chat upload on a protected conversation stores ciphertext bytes on disk; the
// bytes are sealed under the OWNING message's DEK. Resolve the attachment link
// (and its message) from the file id, then open in-window. A plaintext file (a
// Standard-chat upload, aia_sealed = false) streams as-is.
File::registerDecryptHook(AiAttachment::FILE_SOURCE, function (string $ciphertext, File $file): string {
    $links = new MultiAiMessageAttachment(array('file_id' => intval($file->key), 'deleted' => false), array());
    $links->load();
    if ($links->count() === 0) {
        throw new VaultLockedException(); // no link row — nothing this hook can resolve
    }
    $link = $links->get(0);
    if (!$link->get('aia_sealed')) {
        return $ciphertext; // stored plaintext
    }
    $msg = new AiConversationMessage(intval($link->get('aia_aim_conversation_message_id')), TRUE);
    if (!$msg->key) {
        throw new VaultLockedException();
    }
    return ChatSeal::openAttachmentBytes($msg, intval($link->key), $ciphertext);
});

// --- Rotation re-seal callback (docs/sealed_vault.md § Key rotation) ---
// Re-seal each protected conversation's DEK (aic_sealed_key — title/instructions)
// and each protected message's DEK (aim_sealed_key — content/trace/error) that is
// sealed to the generation being drained, to the new keypair. Attachments seal
// under the message DEK (the DEK bytes are unchanged — only their sealing to the
// vault key moves), so re-sealing the message DEK covers them; no attachment row
// is touched. A recipe run and a queued action each seal under a DEK of their
// own, sealed to the vault like a message's.
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/recipe_runs_class.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/data/ai_queued_actions_class.php'));
VaultUnlock::onReseal(VaultUnlock::modelReseal(array(AiConversation::class, AiConversationMessage::class,
	RecipeRun::class, AiQueuedAction::class)));

// --- Window-wipe callback (docs/sealed_vault.md § consumer contract) ---
// The only disposable in-window plaintext chat keeps is the streaming scratch for
// a turn in flight (RAM/tmpfs, keyed by message id). On a window close, purge the
// scratch of any of this user's still-running protected turns so no partial
// plaintext lingers past the lock. Finalized turns already cleared their own.
VaultUnlock::onWipe(function (int $user_id, ?string $scope) {
    if ($scope !== null && $scope !== UserEncryptionVault::SCOPE_USER) {
        return;
    }
    $db = DbConnector::get_instance()->get_db_link();
    // 'fortress' = rows not yet converted by migration aic_001, which retires it.
    $q = $db->prepare(
        "SELECT m.aim_conversation_message_id FROM aim_conversation_messages m
         JOIN aic_conversations c ON c.aic_conversation_id = m.aim_aic_conversation_id
         WHERE c.aic_owner_user_id = ? AND m.aim_status = 'running'
         AND c.aic_security_level IN ('private','fortress') AND m.aim_delete_time IS NULL");
    $q->execute(array($user_id));
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $mid) {
        ChatAsync::clearScratch(intval($mid));
    }
});

// ---- Setup wizard step (specs/setup_wizard.md § Step 7) ----
require_once(PathHelper::getIncludePath('includes/SetupSteps.php'));

SetupSteps::register('ai_provider', array(
    'title' => 'AI assistant',
    'scope' => 'site',
    'order' => 70,
    'copy'  => 'Joinery can use an AI assistant to triage mail, draft replies, and manage your calendar — running on your own machine if you have one, so nothing leaves your network. This is optional; everything works without it.',
    'render_file' => 'plugins/joinery_ai/includes/setup_steps/ai_provider.php',
    'home_url' => '/admin/admin_settings_plugins?plugin=joinery_ai',
    // Drawn when done too: its Test button is most use once something is set
    // up, and a hosted site's privacy level stays changeable here.
    'render_when_done' => true,
    // A site with hosted AI credit has a working assistant from its first day;
    // what is left there is only the privacy choice.
    'dismiss_line' => function (?User $viewer): string {
        return (string)Globalvars::get_instance()->get_setting('joinery_ai_hosted_api_key') !== ''
            ? 'The AI assistant works, using the AI credit your hosting includes; its privacy level is not chosen yet, so zero retention applies.'
            : 'No AI assistant is configured (optional).';
    },
    'decision' => 'site',
    // The wizard writes these through the generic step_settings_save handler;
    // declaring them here keeps the allow-list with the plugin that owns them.
    'settings_source' => 'joinery_ai',
    'settings_names' => array(
        'joinery_ai_local_base_url',
        'joinery_ai_local_model',
        'joinery_ai_anthropic_api_key',
        'joinery_ai_fireworks_api_key',
        'joinery_ai_venice_api_key',
        'joinery_ai_hosted_privacy',
    ),
    'status' => function (?User $viewer): string {
        require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/LlmProviderFactory.php'));
        // A site whose hosting includes AI credit has AI from its first day,
        // so the step's one question there is the privacy level: it is open
        // until the owner has picked one, or said not now (zero retention
        // applies either way until they choose).
        $settings = Globalvars::get_instance();
        if ((string)$settings->get_setting('joinery_ai_hosted_api_key') !== ''
                && trim((string)$settings->get_setting('joinery_ai_hosted_privacy')) === '') {
            return SetupSteps::hasDecision('ai_provider', NULL) ? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
        }
        try {
            if (count(LlmProviderFactory::allModels()) > 0) {
                return SetupSteps::STATUS_GREEN;
            }
        } catch (Throwable $e) {
            // fall through — unconfigured is not an error state here
        }
        return SetupSteps::hasDecision('ai_provider', NULL)
            ? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
    },
));
?>
