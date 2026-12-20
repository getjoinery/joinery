<?php
/**
 * MessengerUploads — photos and files on their way into a conversation.
 *
 * Sending an attachment is two steps, because the picture should be visible in
 * the composer before the member decides to press send: the browser uploads the
 * bytes first (store()), gets an id back, and the send action claims those ids
 * onto the message (claim()).
 *
 * Between the two steps a file belongs to nobody but its uploader — it is a
 * private File, readable by them alone. Claiming re-points it at the
 * conversation, and from then on the people in that conversation can open it
 * and nobody else can (MessengerAttachmentGate).
 *
 * The bytes are sealed with the message that carries them, so an upload is
 * plain until it is sent. One for a protected conversation that could not be
 * sent is refused (assertCanSend()), one the member takes out of the composer
 * is deleted (discard()), and one nobody sent is swept a day later
 * (sweepUnsent()).
 *
 * @version 1.3.1 - claim() refuses a file a group already shows, as it does one a message carries
 * @version 1.3.0 - assertCanSend(), discard() and sweepUnsent(): an unsent photo does not stay on the server in plain
 * @version 1.2.0 - a conversation takes only the site's member file types (File::member_upload_allowed())
 * @version 1.1.0 - FILE_SOURCE: the messenger_attachment origin tag lives here, declared
 *   in the plugin's manifest (plugin.json contracts "file_source", specs/community_shared_components.md C6a).
 * @version 1.0.0
 */

require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/message_attachments_class.php'));
require_once(PathHelper::getIncludePath('plugins/messenger/includes/MessengerAttachmentGate.php'));

class MessengerUploads {

	/** Origin tag (fil_source) on a photo or file sent in a conversation,
	 *  declared under contracts "file_source" in plugin.json. */
	const FILE_SOURCE = 'messenger_attachment';

	/**
	 * Store one uploaded file for later attaching.
	 *
	 * @param array $upload one entry of $_FILES
	 * @param int   $user_id the uploader
	 * @return File
	 * @throws MessengerRefusal with something the member can act on
	 */
	public static function store(array $upload, int $user_id): File {
		if (!isset($upload['error']) || is_array($upload['error'])) {
			throw new MessengerRefusal('That upload did not arrive properly.');
		}
		switch ($upload['error']) {
			case UPLOAD_ERR_OK:
				break;
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				throw new MessengerRefusal('That file is too large for this server to accept.');
			case UPLOAD_ERR_NO_FILE:
				throw new MessengerRefusal('No file was chosen.');
			default:
				throw new MessengerRefusal('That upload did not finish.');
		}

		if (!is_uploaded_file($upload['tmp_name'])) {
			throw new MessengerRefusal('That upload did not arrive properly.');
		}

		$max_mb = max(1, (int)Globalvars::get_instance()
			->get_setting('messenger_max_attachment_mb', 25, true));
		if ((int)$upload['size'] > $max_mb * 1024 * 1024) {
			throw new MessengerRefusal('Files can be up to ' . $max_mb . ' MB. That one is larger.');
		}

		$name = (string)($upload['name'] ?? 'attachment');
		$name = trim(str_replace(array("\r", "\n", "\0"), '', basename($name)));
		if ($name === '') {
			$name = 'attachment';
		}
		// Only the site's listed member file types travel in a conversation.
		if (!File::member_upload_allowed($name)) {
			throw new MessengerRefusal('That kind of file cannot be sent in a message.');
		}

		// The blob's own magic-byte detection wins over the browser's claim; the
		// browser type is only a hint of last resort.
		$mime = File::detect_mime_file($upload['tmp_name']);
		if (!$mime) {
			$mime = (string)($upload['type'] ?? 'application/octet-stream');
		}

		return File::createFromUpload($upload['tmp_name'], $name, $mime, $user_id, array(
			// Nobody's but the uploader's until a message claims it.
			'fil_private' => true,
			'fil_source'  => MessengerUploads::FILE_SOURCE,
		));
	}

	/** An upload no message carries is deleted once it is this old. */
	const UNSENT_HOURS = 24;

	/** Refuse an upload for a protected conversation nobody here can seal it into. */
	public static function assertCanSend(Conversation $conversation): void {
		if ($conversation->is_sealed() && $conversation->conversation_key() === null) {
			throw new MessengerRefusal('This conversation is protected — unlock your vault to send in it.');
		}
	}

	/** Is this file carried by a message, or a picture something shows? */
	private static function inUse(int $file_id): bool {
		return (new MultiMessageAttachment(array('file_id' => $file_id)))->count() > 0
			|| (new MultiEntityPhoto(array('eph_fil_file_id' => $file_id)))->count() > 0;
	}

	/** Delete the caller's own upload, taken out of the composer before it was sent. */
	public static function discard(int $file_id, int $user_id): void {
		$file = ($file_id > 0 && File::check_if_exists($file_id)) ? new File($file_id, TRUE) : null;
		if ($file === null || (int)$file->get('fil_usr_user_id') !== $user_id
				|| $file->get('fil_source') !== self::FILE_SOURCE || self::inUse($file_id)) {
			throw new MessengerRefusal('That attachment is no longer available.');
		}
		// The caller's own unsent upload, checked above.
		SystemBase::rule_checked_write(function () use ($file) { $file->permanent_delete(); });
	}

	/**
	 * Delete the uploads no message carries and no group shows, older than
	 * UNSENT_HOURS. Returns how many went.
	 */
	public static function sweepUnsent(int $limit = 500): int {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT fil_file_id FROM fil_files
			  WHERE fil_source = ? AND fil_create_time < ?
			    AND NOT EXISTS (SELECT 1 FROM msa_message_attachments WHERE msa_fil_file_id = fil_file_id)
			    AND NOT EXISTS (SELECT 1 FROM eph_entity_photos WHERE eph_fil_file_id = fil_file_id)
			  ORDER BY fil_file_id LIMIT ' . max(1, $limit));
		$q->execute(array(self::FILE_SOURCE, gmdate('Y-m-d H:i:s', time() - self::UNSENT_HOURS * 3600)));
		$gone = 0;
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $file_id) {
			try {
				(new File((int)$file_id, TRUE))->permanent_delete();
				$gone++;
			} catch (\Throwable $e) {
				error_log('MessengerUploads::sweepUnsent: file ' . (int)$file_id . ' was not deleted: ' . $e->getMessage());
			}
		}
		return $gone;
	}

	/**
	 * Hand a set of uploads to a conversation.
	 *
	 * Refuses anything that is not the caller's own unclaimed messenger upload —
	 * an id belonging to someone else, or one a message or a group already uses, is
	 * how a stray attachment would end up in a room it was never sent to.
	 *
	 * @param int[] $file_ids
	 * @return File[] in the order given
	 * @throws MessengerRefusal
	 */
	public static function claim(array $file_ids, int $user_id, Conversation $conversation): array {
		$out = array();
		foreach ($file_ids as $file_id) {
			$file_id = (int)$file_id;
			if ($file_id <= 0 || !File::check_if_exists($file_id)) {
				throw new MessengerRefusal('One of those attachments is no longer available.');
			}
			$file = new File($file_id, TRUE);

			if ((int)$file->get('fil_usr_user_id') !== $user_id
				|| $file->get('fil_source') !== MessengerUploads::FILE_SOURCE
				|| $file->get('fil_delete_time')) {
				throw new MessengerRefusal('One of those attachments is no longer available.');
			}

			if (self::inUse($file_id)) {
				throw new MessengerRefusal('That attachment has already been sent.');
			}

			// From loose upload to conversation attachment: the gate replaces
			// private ownership, so everyone in the room can open it and the
			// bytes stay out of the public store either way.
			$file->set('fil_private', false);
			$file->set('fil_access_provider', MessengerAttachmentGate::KEY);
			$file->set('fil_access_ref', (int)$conversation->key);
			$file->save();
			$file->load();

			$out[] = $file;
		}
		return $out;
	}
}
