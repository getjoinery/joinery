<?php
/**
 * MessengerVaultHooks - what the Sealed Vault asks the Messenger plugin, each
 * as a named method plugin.json points at (contracts: file_decrypt_stream,
 * vault_reseal). See docs/sealed_vault.md § The consumer contract.
 *
 * WHAT THIS CONSUMER COVERS. `Message` is a core model — conversations are core
 * because several consumers share their rows — but its sealed body is this
 * plugin's to protect: nothing else on the platform ever seals a message. So
 * the reseal obligation is declared by this plugin, and a deployment that never
 * activated the messenger has no sealed message to lose. The sealed-field model
 * hook itself needs no declaration: Message declares $sealed_fields and its own
 * decrypt path on the class, which loads wherever a message is read.
 *
 * @version 1.1 - the opener is told which size is read
 * @version 1.0
 */
class MessengerVaultHooks {

	/**
	 * A photo sent in a Private conversation is a SealedFileContainer on
	 * disk. File::serve_from_path() asks this opener for the plaintext size and
	 * then for the span the client wanted; a closed unlock window becomes a 423,
	 * never ciphertext with a 200 on it. A Standard conversation's attachment is
	 * plaintext and streams unchanged.
	 */
	public static function openAttachmentStream(File $file, $size_key = null) {
		return $file->is_sealed() ? new ConversationAttachmentStream($file, $size_key ?? 'original') : null;
	}

	/**
	 * A conversation key never changes when a member rotates their vault — only the
	 * envelope around it does. So this re-wraps exactly the grants sitting on the
	 * generation being drained and rewrites no message and no attachment. Every
	 * grant is attempted and any failure throws, so the ceremony cannot retire the
	 * old wrappings while a conversation still depends on them.
	 */
	public static function reseal(int $user_id, VaultKey $old_key, int $old_key_generation,
			string $new_public_key, int $new_key_generation): void {
		$result = ConversationKeyGrant::resealForUser(
			$user_id, $old_key, $old_key_generation, $new_public_key, $new_key_generation);

		if ($result['failed'] > 0) {
			throw new RuntimeException(
				'Messenger vault reseal: ' . $result['failed'] . ' of ' . $result['attempted']
				. ' conversation key grants could not be re-wrapped; the old key generation '
				. 'must not be retired.');
		}
	}
}
?>
