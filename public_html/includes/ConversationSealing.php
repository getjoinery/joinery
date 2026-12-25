<?php
/**
 * ConversationSealing — the bytes half of a protected conversation.
 *
 * Message bodies are columns and seal through the ordinary sealed-field path.
 * A photo or a file is not a column: its bytes live in the File system, and
 * sealing them means rewriting the stored blob as a SealedFileContainer under
 * the same conversation key the bodies use. This is the one place that knows
 * how to do that, and the one place that knows how to open it again.
 *
 * The key is never wrapped onto the file row. A conversation has many readers,
 * so its key is wrapped once per participant in ckg_conversation_key_grants and
 * resolved from there — which also means a key rotation touches grants only,
 * and no attachment is ever rewritten.
 *
 * The decrypt hook itself is registered by the messenger plugin's bootstrap,
 * because a deployment without the messenger has no conversation attachments to
 * open. The mechanics live here, in core, alongside the rest of the messaging
 * data layer.
 *
 * @version 1.2.0 - a file that has lost its end is refused when read, and its recorded length is kept; a sealing
 *                  taken up again records the length of the bytes it finds
 * @version 1.1.0 - sealAttachment(): what is already sealed is read from the bytes, and the file is
 *                  marked Private only after its bytes are rewritten
 * @version 1.0.0
 */


class ConversationSealingException extends RuntimeException {}

class ConversationSealing {

	/**
	 * Rewrite a stored file's bytes as a sealed container under a conversation
	 * key, and mark the file Private so every read goes through the decrypt
	 * path.
	 *
	 * Idempotent, which is what lets the raise ceremony be re-run after an
	 * interruption: the bytes say what is still to do, not the file's mark. The
	 * mark goes on last, so a file marked Private always holds a container.
	 *
	 * @param File   $file the stored attachment
	 * @param string $dek  raw conversation key bytes
	 */
	public static function sealAttachment(File $file, string $dek): void {
		$bytes = $file->read_bytes();
		if ($bytes === false || $bytes === null) {
			throw new ConversationSealingException(
				'Attachment ' . $file->key . ' has no readable bytes to seal.');
		}

		$plain_size = strlen($bytes);
		$to_seal = true;
		if (strncmp($bytes, SealedFileContainer::MAGIC, strlen(SealedFileContainer::MAGIC)) === 0) {
			try {
				// Sealed under this key by a run that stopped before the mark.
				$plain_size = strlen(SealedFileContainer::openBytes($bytes, $dek));
				$to_seal = false;
			} catch (SealedFileContainerException $e) {
				if ($file->is_sealed()) {
					return; // sealed under a key of its own; its reader knows it
				}
				// Not marked: a file that is itself a container is content like any other.
			}
		}

		if (!$to_seal && $file->is_sealed()
				&& !in_array((string)$file->get('fil_plain_size_bytes'), array('', (string)$plain_size), true)) {
			return; // cut short since it was sealed: the recorded length is what its reader refuses it by
		}

		if (!($to_seal ? $file->replace_bytes(SealedFileContainer::sealBytes($bytes, $dek)) : $file->settle_bytes($bytes))) {
			throw new ConversationSealingException(
				'Attachment ' . $file->key . ' could not be sealed.');
		}

		// The size the member is shown is the plaintext one; the blob now
		// measures the container, which is larger and means nothing to a reader.
		if (!$file->is_sealed() || (int)$file->get('fil_plain_size_bytes') !== $plain_size) {
			$file->set('fil_protection_level', ProtectionLevel::PRIVATE_);
			$file->set('fil_plain_size_bytes', $plain_size);
			$file->save();
		}
	}

	/**
	 * The key that opens one attachment: the key of the conversation it was
	 * sent in, resolved through the grants of whoever is present.
	 *
	 * A messenger attachment is gated on its conversation
	 * (fil_access_provider / fil_access_ref), so the file itself says which
	 * conversation to ask. Null means locked.
	 */
	public static function attachmentKey(File $file): ?string {

		$conversation_id = (int)$file->get('fil_access_ref');
		if ($conversation_id <= 0) {
			return null;
		}
		return ConversationKeyGrant::openConversationKey($conversation_id);
	}
}

/**
 * The streaming decryptor for one sealed conversation attachment.
 *
 * Streaming rather than whole-bytes so a Range request is answered against
 * plaintext offsets — a browser scrubbing a video or an image loader asking for
 * the header alone reads the chunks it needs, not the whole file.
 */
class ConversationAttachmentStream implements FileStreamingDecryptor {

	private $file;
	private $size_key;
	private $key = null;

	public function __construct(File $file, $size_key = 'original') {
		$this->file = $file;
		$this->size_key = $size_key;
	}

	public function prepare(string $path): void {
		// Resolved before any response header is written, so a closed window is
		// a clean 423 rather than a truncated body.
		$this->key = ConversationSealing::attachmentKey($this->file);
		if ($this->key === null) {
			throw new VaultLockedException();
		}
		DriveSealed::assertContainerIsWhole($this->file, $path, $this->size_key);
	}

	public function plainSize(string $path): int {
		return SealedFileContainer::plainSize($path);
	}

	public function stream(string $path, callable $sink, int $offset = 0, ?int $length = null): int {
		if ($this->key === null) {
			$this->prepare($path);
		}
		return SealedFileContainer::openRange($path, $this->key, $sink, $offset, $length);
	}
}
