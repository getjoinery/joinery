<?php
/**
 * AiVaultHooks - what the Sealed Vault asks the Joinery AI plugin, each as a
 * named method plugin.json points at (contracts: file_decrypt, vault_wipe,
 * vault_deferred_work). See docs/sealed_vault.md § The consumer contract.
 *
 * The models a key rotation re-seals (conversations, messages, recipe runs,
 * queued actions) are written in plugin.json alone
 * (contracts.vault_reseal_model). Attachments seal under the message DEK, so
 * re-sealing the message DEK covers them.
 *
 * @version 1.0
 */
class AiVaultHooks {

	/**
	 * A chat upload on a protected conversation stores ciphertext bytes on disk; the
	 * bytes are sealed under the OWNING message's DEK. Resolve the attachment link
	 * (and its message) from the file id, then open in-window. A plaintext file (a
	 * Standard-chat upload, aia_sealed = false) streams as-is.
	 */
	public static function openAttachment(string $ciphertext, File $file): string {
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
	}

	/**
	 * The only disposable in-window plaintext chat keeps is the streaming scratch for
	 * a turn in flight (RAM/tmpfs, keyed by message id). On a window close, purge the
	 * scratch of any of this user's still-running protected turns so no partial
	 * plaintext lingers past the lock. Finalized turns already cleared their own.
	 */
	public static function wipe(int $user_id, ?string $scope): void {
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
	}

	/**
	 * A pipeline job that reads sealed content cannot run from cron, because a
	 * command-line worker never holds an unlock window. Those recipes run here
	 * instead: in slices, inside the owner's own request, while their vault is open.
	 * The long lane gives them a request of their own: a model call can take
	 * minutes, and nothing a page waits on should queue behind it. Parsing still
	 * leads: a long consumer reports no work while mail is waiting to be parsed,
	 * because the email jobs skip unparsed mail.
	 */
	public static function pipelineHasWork(int $user_id): bool {
		return RecipeVaultScope::hasWork($user_id);
	}

	public static function pipelineDrain(int $user_id, VaultKey $key, float $deadline): int {
		return RecipeVaultScope::drain($user_id, $key, $deadline);
	}

	/**
	 * A chat whose privacy level changed converges in bounded passes; the page drives
	 * them while it is open, and this finishes whatever it did not, in the owner's
	 * window (ChatConversationLevel).
	 */
	public static function chatLevelHasWork(int $user_id): bool {
		return ChatConversationLevel::hasWork($user_id);
	}

	public static function chatLevelDrain(int $user_id, VaultKey $key, float $deadline): int {
		return ChatConversationLevel::drain($user_id, $deadline);
	}
}
?>
