<?php
/**
 * DriveSealed — Drive's Sealed Vault consumer: everything about a Private file's
 * key, in one place.
 *
 * A Private Drive file is server custody. Its bytes on disk are a
 * SealedFileContainer sealed under a per-file key; that key is wrapped to the
 * owner's vault public key and stored on the file row (fil_sealed_key). Sealing
 * therefore needs nothing but the owner's PUBLIC key — an upload into a Private
 * folder succeeds with the vault locked, from any session with write access, the
 * same rule mail ingest lives by. Opening needs the owner's unlock window.
 *
 * This file is a CORE consumer (declared in vault_consumers.json): it registers
 * the streaming decrypt hook and the rotation callback the same way a plugin
 * bootstrap does, because Drive has no plugin to carry them.
 *
 * The vault it seals to is the server-custody one — scope 'user', the same vault
 * mail and chat use. The 'drive' scope is CLIENT custody and belongs to Fortress
 * folders, whose keys the server must never hold.
 *
 * @version 1.6.0 - a raise or lower makes a new blob of the converted bytes and points the file at it with its
 *   level and key in one short write under the file's row hold (File::commit_head()), refused when a save moved
 *   the head or the level since the bytes were read: the save keeps its content and the next pass converts it (B668);
 *   the file's old versions are converted with it, under the same key and in the same write, and a lower drops the
 *   key only with no sealed version left (B671)
 * @changelog 1.5.3 - a resumed raise or lower records the length of the bytes it finds (B660)
 * @version 1.5.2 - a raise or lower reads a file whose bytes only the file store holds, fetched to disk, not memory,
 *   and only at the size and hash the blob records (B589, B597); a lower refuses a container shorter than the row
 *   says (B593)
 * @version 1.5.1 - the temporary folder is one per account, mode 0700, and refused when it is anyone else's
 * @version 1.5.0
 * @changelog 1.5.0 - finishLower()'s raw write goes through FortressAnchorRows::write()
 * @changelog 1.4.0 - createSealedFile() split into sealForCreate() and
 *   createFromSealed(), so an upload seals outside the owner's trash lock
 * @changelog 1.3.0 - registers the drive scope's client-custody resealer
 *   (VaultUnlock::clientReseal, assets/js/drive-reseal.js)
 * @changelog 1.2.0 - DriveSealedStream::prepare() honors a redeemed serve
 *   grant (includes/FileServeGrant.php), so a cookie-less signed fetch can
 *   stream a sealed file (specs/bugfix_sealed_inline_images.md). No grant →
 *   the vault window, exactly as before.
 */

require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('includes/SealedFileContainer.php'));
require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

class DriveSealedException extends RuntimeException {}

class DriveSealed {

	/** fil_source tag whose files this consumer owns the decryption of. */
	const SOURCE = 'drive';

	// ------------------------------------------------------------------
	// Keys
	// ------------------------------------------------------------------

	/** The owner's server-custody vault, or null when they have none yet. */
	public static function vaultFor($user_id) {
		return UserEncryptionVault::loadForUser((int)$user_id, UserEncryptionVault::SCOPE_USER);
	}

	/** The owner's vault, or a refusal naming what is missing. */
	public static function requireVault($user_id) {
		$vault = self::vaultFor($user_id);
		if ($vault === null) {
			throw new DriveSealedException('That owner has no vault, so nothing can be sealed to them.');
		}
		return $vault;
	}

	/**
	 * Unwrap a sealed file's key for reading. Needs the owner's window open.
	 *
	 * Unwrapping ARMS THE HOT-TURN RULE (SealedEgressGuard::markHot): from here
	 * on, this request has touched protected content, so anything it derives must
	 * land sealed or be refused. That single call is why Drive needs no
	 * egress-specific code of its own.
	 *
	 * @throws VaultLockedException when the owner's window is closed
	 */
	public static function fileKey(File $file) {
		$sealed_key = (string)$file->get('fil_sealed_key');
		if ($sealed_key === '') {
			throw new DriveSealedException('File ' . (int)$file->key . ' is marked sealed but carries no key.');
		}
		$owner_id = (int)($file->get('fil_sealed_owner_user_id') ?: $file->get('fil_usr_user_id'));
		if ($owner_id <= 0) {
			throw new VaultLockedException();
		}
		$key = VaultUnlock::secretKey($owner_id);
		if ($key === null) {
			throw new VaultLockedException();
		}

		require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
		SealedEgressGuard::markHot('fil:' . (int)$file->key . ':content');

		$crypto = new VaultCrypto();
		return $crypto->openItemDek($sealed_key, $key);
	}

	/**
	 * The key a NEW VERSION of a sealed file must be sealed under: the file's
	 * existing one.
	 *
	 * A version cannot carry a fresh key — the row holds a single wrapping, and
	 * every earlier version's bytes were sealed under the key that wrapping
	 * opens. Minting a new one would strand them. Fortress versions follow the
	 * same rule for the same reason.
	 *
	 * This is the one write that needs the owner's window open, because reading
	 * the existing key is a read.
	 *
	 * @throws VaultLockedException when the owner's window is closed
	 */
	public static function versionKeyFor(File $file) {
		if (!$file->is_sealed()) {
			throw new DriveSealedException('That file is not sealed.');
		}
		return self::fileKey($file);
	}

	// ------------------------------------------------------------------
	// Write
	// ------------------------------------------------------------------

	/**
	 * Turn plaintext bytes on disk into a sealed Drive file.
	 *
	 * The order here is the whole design, and each step is where it is for a
	 * reason:
	 *
	 *  1. Sniff the MIME from the plaintext. Sniffing a container would report
	 *     application/octet-stream forever (the mistake InboundEmailRouter made
	 *     with createFromBytes on ciphertext).
	 *  2. Mint the file key and seal the bytes into a container in a temp file.
	 *     The container's AAD binds a content id and a chunk index, not a row id,
	 *     so this can happen before the row exists — which means the plaintext
	 *     never lands in the blob store at all, not even briefly.
	 *  3. Create the File from the CONTAINER. The blob measures ciphertext, which
	 *     is what storage and quota are charged for; the plaintext size is
	 *     recorded on the row for display and for Range arithmetic.
	 *  4. Record the key wrapping on the row.
	 *  5. Render the thumbnail from the still-present plaintext, seal it under
	 *     the same key, and store it in the encrypted variant slot.
	 *
	 * @param string $part_path    plaintext bytes (NOT consumed — the caller owns them)
	 * @param string $display_name original name, kept plaintext in fil_title
	 * @param string $mime_hint    client-supplied type; the sniff wins
	 * @param int    $owner_id     whose vault this seals to
	 * @param array  $restrictions extra columns for the new row
	 * @return File
	 */
	public static function createSealedFile($part_path, $display_name, $mime_hint, $owner_id, array $restrictions = array()) {
		$sealed = self::sealForCreate($part_path, $mime_hint, $owner_id);
		try {
			return self::createFromSealed($sealed, $part_path, $display_name, $owner_id, $restrictions);
		} finally {
			self::discardSealed($sealed);
		}
	}

	/**
	 * The byte work of createSealedFile(), on its own: sniff the plaintext,
	 * mint the file key and seal the upload into a container beside it. A
	 * caller that holds a lock while the row lands (drive_upload_complete holds
	 * the owner's trash lock) does this first, outside the lock, so the lock is
	 * held for the insert and not for the seal. Pair with createFromSealed(),
	 * and with discardSealed() in a finally.
	 */
	public static function sealForCreate($part_path, $mime_hint, $owner_id) {
		$vault = self::requireVault($owner_id);
		$sniffed = File::detect_mime_file($part_path);
		if ($sniffed === null || $sniffed === '') {
			$sniffed = $mime_hint ?: 'application/octet-stream';
		}
		$crypto = new VaultCrypto();
		$fk = $crypto->newItemDek();
		$tmp = self::tempPath('seal');
		try {
			$info = SealedFileContainer::sealStream($part_path, $tmp, $fk);
		} catch (Exception $e) {
			if (is_file($tmp)) { @unlink($tmp); }
			throw $e;
		}
		return array('vault' => $vault, 'fk' => $fk, 'tmp' => $tmp, 'sniffed' => $sniffed, 'plain_size' => (int)$info['plain_size']);
	}

	/**
	 * The row of createSealedFile(): the file made from a container
	 * sealForCreate() wrote, its key recorded, and its thumbnail rendered from
	 * the plaintext still at $part_path.
	 */
	public static function createFromSealed(array $sealed, $part_path, $display_name, $owner_id, array $restrictions = array()) {
		$restrictions = array_merge($restrictions, array(
			'fil_protection_level'  => ProtectionLevel::PRIVATE_,
			'fil_plain_size_bytes'  => $sealed['plain_size'],
			// createFromUpload sets fil_type from the blob's magic bytes — which
			// for a container is meaningless. Restrictions are applied after
			// that, so this is what sticks.
			'fil_type'              => $sealed['sniffed'],
		));

		// createFromUpload consumes its source; hand it the container.
		$file = File::createFromUpload($sealed['tmp'], $display_name, $sealed['sniffed'], $owner_id, $restrictions);

		File::recordSealedKey($file->key, $sealed['vault'], $sealed['fk']);
		$file->load(); // pick up the wrapping columns the targeted UPDATE wrote

		self::storeSealedThumbnail($file, $part_path, $sealed['fk'], $sealed['sniffed']);
		return $file;
	}

	/**
	 * Remove a container sealForCreate() wrote that never became a file.
	 */
	public static function discardSealed(array $sealed) {
		if (is_file($sealed['tmp'])) { @unlink($sealed['tmp']); }
	}

	/**
	 * Seal an EXISTING plaintext file — the Standard -> Private raise. Public
	 * key only, so it runs from any owner session, window open or not.
	 *
	 * The sealed bytes become a NEW blob; the plaintext one is never written
	 * over. The file is pointed at it, with its level, its key wrapping and its
	 * plaintext size, in one short write under the file's row hold
	 * (File::commit_head()), so the key and the bytes it opens commit together:
	 * a pass killed anywhere leaves the file wholly plaintext or wholly sealed.
	 * A plaintext twin elsewhere that shared the old blob through dedup keeps it
	 * untouched.
	 *
	 * The bytes are read and sealed before that hold, so a save of the file
	 * never waits for a large file's seal. A save that lands in between moved
	 * the head: the write is refused (FileHeadMovedException), the save keeps
	 * what it wrote, the new blob goes back, and the next pass seals the head as
	 * it stands.
	 *
	 * Every old version is sealed too, under the same key (a version reuses the
	 * file's key), and repointed in the same write, so a version restored later
	 * opens as the file does. A version, a prune or a restore that lands in
	 * between changes the versions the pass read, and refuses it the same way.
	 *
	 * @return int plaintext bytes sealed, the old versions' included
	 */
	public static function sealExistingFile(File $file) {
		if ($file->is_sealed()) {
			return 0; // already there; a re-run of an interrupted batch
		}
		if ($file->is_encrypted()) {
			throw new DriveSealedException('A Fortress file cannot be sealed server-side.');
		}
		$owner_id = (int)$file->get('fil_usr_user_id');
		$vault = self::requireVault($owner_id);

		$head = (int)$file->get('fil_fbb_file_blob_id');
		$src = null;
		try {
			$src = self::localPathFor($file, 'original');
			return self::sealFrom($file, $vault, $src);
		} catch (Throwable $e) {
			throw self::movedOr($e, $file, $head);
		} finally {
			if ($src !== null) { self::releaseTempCopy($file, $src, 'original'); }
		}
	}

	/**
	 * sealExistingFile() once the plaintext is readable at $src: where the blob
	 * keeps it, or a copy fetched from the file store (localPathFor()).
	 */
	private static function sealFrom(File $file, $vault, $src) {
		// Resume before anything else: what is ON DISK decides, not the row. A
		// row that says Standard over bytes that are already a container is an
		// interrupted pass, and sealing those bytes again would bury them under a
		// second key.
		if (SealedFileContainer::looksSealed($src)) {
			return self::finishInterruptedRaise($file, $src);
		}

		$read = self::asRead($file);
		$versions = self::versionsAsRead($file);
		$plain_size = (int)filesize($src);
		self::assertRoomFor($file, $versions, $plain_size);
		$mime = (string)$file->get('fil_type');

		// The thumbnail has to be rendered while the plaintext is still in place.
		$crypto = new VaultCrypto();
		$fk = $crypto->newItemDek();

		$tmp = self::tempPath('raise');
		try {
			SealedFileContainer::sealStream($src, $tmp, $fk);
			$thumb_plain = self::renderThumbnail($file, $src, $mime);
			// A copy fetched from the file store has served its turn; drop it
			// before the sealed bytes are placed, so a big file is not held three times.
			self::releaseTempCopy($file, $src, 'original');
			// Sealed bytes never go to the fast-serve directory.
			$blob = FileBlob::createFromPath($tmp, 'application/octet-stream', true);
		} finally {
			if (is_file($tmp)) { @unlink($tmp); }
		}

		try {
			$made = self::convertVersions($file, $versions, ProtectionLevel::PRIVATE_, $fk);
		} catch (Throwable $e) {
			self::giveBack(array(array('blob' => $blob)), (int)$file->key);
			throw $e;
		}

		$id = (int)$file->key;
		self::commitConversion($file, $read, $blob, $versions, $made, function () use ($id, $vault, $fk, $plain_size) {
			// A sealed row is checked before this raw write and re-sealed after
			// (FortressAnchorRows; a Private file carries no seal, so today both do nothing).
			FortressAnchorRows::write('file', $id, function () use ($id, $vault, $fk, $plain_size) {
				File::recordSealedKey($id, $vault, $fk);
				DbConnector::get_instance()->get_db_link()->prepare(
					'UPDATE fil_files SET fil_protection_level = ?, fil_plain_size_bytes = ? WHERE fil_file_id = ?')
					->execute(array(ProtectionLevel::PRIVATE_, $plain_size, $id));
			});
		});
		$file->load();

		// The plaintext variants went with the old blob; the sealed thumb replaces them.
		if ($thumb_plain !== null) {
			self::storeSealedThumbnailBytes($file, $thumb_plain, $fk);
			unset($thumb_plain);
		}
		return $plain_size + self::bytesOf($made);
	}

	/**
	 * Converge a row whose bytes were sealed by a pass that died before it could
	 * finish — the resumable half of the raise.
	 *
	 * The plaintext size comes from the container's LENGTH, which is arithmetic
	 * and needs no key, so this stays a locked-safe operation exactly like the
	 * raise it is finishing.
	 *
	 * No thumbnail: the plaintext it would be rendered from is gone. The file
	 * shows a type icon, which is a better answer than reading the content back
	 * in-window during a ceremony designed to run locked.
	 *
	 * Nor its old versions: they would have to be sealed under the key the
	 * killed pass minted, and only its wrapping is left, which the window opens.
	 * They stay plaintext, and lose nothing: a lower leaves them as they are.
	 */
	private static function finishInterruptedRaise(File $file, $src) {
		if ((string)$file->get('fil_sealed_key') === '') {
			// The bytes are ciphertext and no wrapping ever reached the row, so the
			// key is gone. Re-sealing would add a second layer over an inner one
			// that can never be opened. Refuse: the batch logs this file and leaves
			// it in the backlog, which is what "needs a human" should look like.
			throw new DriveSealedException('File ' . (int)$file->key
				. ' holds sealed bytes with no key wrapping — an interrupted raise lost its key. '
				. 'Sealing it again would bury the bytes under a second key, so it is left untouched.');
		}
		$plain_size = SealedFileContainer::plainSize($src);
		$read = self::asRead($file);
		// The record first, as the lower's resume does: stopped between the
		// two, the row still says Standard and the next pass comes back to it.
		self::recordBlobLength($file, @filesize($src));
		$id = (int)$file->key;
		// The level is written only while the head is still the blob these bytes
		// were read from: a save since then holds other bytes.
		$done = $file->commit_head($read['blob'], null, $read['expect'], function () use ($id, $plain_size) {
			FortressAnchorRows::write('file', $id, function () use ($id, $plain_size) {
				DbConnector::get_instance()->get_db_link()->prepare(
					'UPDATE fil_files SET fil_protection_level = ?, fil_plain_size_bytes = ? WHERE fil_file_id = ?')
					->execute(array(ProtectionLevel::PRIVATE_, $plain_size, $id));
			});
		});
		if (!$done) {
			throw new FileHeadMovedException('head_moved', $id);
		}
		self::markBlobSealed($file);
		$file->load();
		error_log('Drive level change: file ' . (int)$file->key
			. ' resumed from an interrupted raise (bytes were already sealed).');
		return $plain_size;
	}

	/**
	 * Tell the blob what its bytes now are: a container, which sniffs as
	 * application/octet-stream and is not a decodable image whatever the file
	 * says it holds.
	 *
	 * The file's own fil_type keeps the REAL type — that is what the member, the
	 * UI and the serve path read. This is about the blob layer, whose resize,
	 * variant-cleanup and offload paths all branch on fbb_mime_type and would
	 * otherwise try to decode ciphertext as a JPEG.
	 *
	 * Only for a resumed raise, whose bytes an earlier pass sealed in place (a
	 * raise since makes a new blob, already typed so). That pass split a shared
	 * blob first, so this only ever re-types bytes this file owns.
	 */
	private static function markBlobSealed(File $file) {
		$blob = $file->_blob();
		if (!$blob || !$blob->key) {
			return;
		}
		if ((string)$blob->get('fbb_mime_type') !== 'application/octet-stream') {
			$blob->set('fbb_mime_type', 'application/octet-stream');
			// The bytes are this file's alone (split above); its level change was the decision.
			SystemBase::rule_checked_write(function () use ($blob) { $blob->save(); });
		}
	}

	/**
	 * Leave the blob as a whole rewrite leaves it (B660): the length of the
	 * bytes the resume found, and no content hash.
	 *
	 * A rewrite records its new length last (FileBlob::rewrite()), so a pass
	 * that died between the bytes and that write left the old length on the
	 * blob; before 12-23 it wrote the hash with the length, so the old hash
	 * stayed too. Read against either once the bytes are in the file store,
	 * the fetched copy is refused (localPathFor()) and the file no longer
	 * opens, and served whole it is refused as cut (File::serve_from_path()).
	 */
	private static function recordBlobLength(File $file, $size) {
		$blob = $file->_blob();
		if ($size === false || !$blob || !$blob->key) {
			return;
		}
		if ((int)$blob->get('fbb_size_bytes') === (int)$size && (string)$blob->get('fbb_sha256') === '') {
			return;
		}
		$blob->set('fbb_size_bytes', (int)$size);
		$blob->set('fbb_sha256', null);
		// The bytes are this file's alone (a rewrite splits a shared blob first);
		// its level change was the decision.
		SystemBase::rule_checked_write(function () use ($blob) { $blob->save(); });
	}

	/**
	 * Open a sealed file back to plaintext in place — the Private -> Standard
	 * lower. Needs the owner's window: decrypting needs the secret half.
	 *
	 * Streams through a temp file rather than accumulating plaintext in memory.
	 *
	 * @return int plaintext bytes restored
	 */
	public static function unsealExistingFile(File $file) {
		if (!$file->is_sealed()) {
			return 0; // already plaintext; a re-run of an interrupted batch
		}
		// The window before the bytes: a locked vault is said at once, not after a
		// whole file has come down from the file store.
		$fk = self::fileKey($file); // throws VaultLockedException when locked
		$head = (int)$file->get('fil_fbb_file_blob_id');
		$src = null;
		try {
			$src = self::localPathFor($file, 'original');
			return self::unsealFrom($file, $src, $fk);
		} catch (Throwable $e) {
			throw self::movedOr($e, $file, $head);
		} finally {
			if ($src !== null) { self::releaseTempCopy($file, $src, 'original'); }
		}
	}

	/**
	 * unsealExistingFile() once the container is readable at $src: where the
	 * blob keeps it, or a copy fetched from the file store (localPathFor()).
	 *
	 * Both branches check the bytes against the plaintext size the raise put on
	 * the row before the key is dropped: past finishLower() nothing can open a
	 * container, so a short one would be lost for good.
	 *
	 * Both open every sealed old version too, in the same write, because the
	 * key they are sealed under is the one finishLower() drops. A version that
	 * does not open refuses the whole lower and the key stays: the owner can
	 * delete that version, and the next pass lowers the file.
	 */
	private static function unsealFrom(File $file, $src, $fk) {
		$recorded = $file->get('fil_plain_size_bytes');
		// Resume, the mirror of the raise's: a row that still says Private over
		// bytes that are no longer a container is a pass that swapped and then
		// died. Finish the row rather than trying to decrypt plaintext, which
		// would fail on every pass and strand the file in the backlog forever.
		if (!SealedFileContainer::looksSealed($src)) {
			$restored = (int)filesize($src);
			if ($recorded !== null && $recorded !== '' && (int)$recorded !== $restored) {
				throw new DriveSealedException('File ' . (int)$file->key . ' holds ' . $restored
					. ' bytes that are not a container, where ' . (int)$recorded
					. ' were sealed; the key is kept rather than taken as an interrupted lower.');
			}
			$read = self::asRead($file);
			$versions = self::versionsAsRead($file);
			self::assertRoomFor($file, $versions, 0);
			self::recordBlobLength($file, $restored);
			$made = self::convertVersions($file, $versions, ProtectionLevel::STANDARD, $fk);
			self::finishLower($file, $read, null, $versions, $made);
			error_log('Drive level change: file ' . (int)$file->key
				. ' resumed from an interrupted lower (bytes were already plaintext).');
			return $restored + self::bytesOf($made);
		}
		self::assertContainerIsWhole($file, $src, 'original');
		$read = self::asRead($file);
		$versions = self::versionsAsRead($file);
		self::assertRoomFor($file, $versions, (int)filesize($src));

		$tmp = self::tempPath('lower');
		$out = @fopen($tmp, 'wb');
		if ($out === false) {
			throw new DriveSealedException('Could not stage the opened bytes for file ' . (int)$file->key . '.');
		}
		try {
			SealedFileContainer::openStream($src, $fk, $out);
			fclose($out);
			$out = null;
			$plain_size = (int)filesize($tmp);
			self::releaseTempCopy($file, $src, 'original'); // a fetched copy has served its turn
			// A new blob in the old one's visibility class. Plaintext may match a
			// twin stored elsewhere, and dedup then hands that blob back: it is
			// shared from here on, so nothing below re-types it or drops its sizes.
			$old = $file->_blob();
			$blob = FileBlob::createFromPath($tmp, (string)$file->get('fil_type'),
				($old && $old->key) ? $old->is_private_bool() : true);
		} finally {
			if ($out !== null) { fclose($out); }
			if (is_file($tmp)) { @unlink($tmp); }
		}

		try {
			$made = self::convertVersions($file, $versions, ProtectionLevel::STANDARD, $fk);
		} catch (Throwable $e) {
			self::giveBack(array(array('blob' => $blob)), (int)$file->key);
			throw $e;
		}
		self::finishLower($file, $read, $blob, $versions, $made);
		return $plain_size + self::bytesOf($made);
	}

	/**
	 * The row-and-variant half of a lower: point the file at $new_blob, the
	 * opened bytes, and say Standard, in one short write under the row hold
	 * (File::commit_head()), refused when a save moved the head or the level
	 * since $read. Shared by the ordinary path and by the resume (no $new_blob:
	 * an earlier pass opened the bytes in place), so an interrupted lower
	 * converges to the state a clean one produces. The old versions $made
	 * opened are repointed in the same write (commitConversion()).
	 */
	private static function finishLower(File $file, array $read, ?FileBlob $new_blob, array $versions, array $made) {
		$id = (int)$file->key;
		self::commitConversion($file, $read, $new_blob, $versions, $made, function () use ($id) {
			// Drop the wrapping with the seal: a row that is no longer sealed must not
			// keep a key that opens nothing, and the rotation sweep selects on these.
			// A sealed row is checked before this raw write and re-sealed after
			// (FortressAnchorRows; a Private file carries no seal, so today both do nothing).
			FortressAnchorRows::write('file', $id, function () use ($id) {
				DbConnector::get_instance()->get_db_link()->prepare(
					"UPDATE fil_files SET fil_protection_level = ?, fil_content_sealed = false,
					 fil_sealed_key = NULL, fil_sealed_owner_user_id = NULL, fil_key_generation = 0,
					 fil_plain_size_bytes = NULL WHERE fil_file_id = ?")
					->execute(array(ProtectionLevel::STANDARD, $id));
			});
		});
		$file->load();

		if ($new_blob === null) {
			// Opened in place by an earlier pass: the blob still says what it held
			// before, so it is told what it holds now, in this order:
			//
			//  1. Drop the sealed thumbnail EXPLICITLY. delete_resized() does
			//     nothing on a blob typed application/octet-stream, so without this
			//     the container in the thumb slot survives, and once
			//     fbb_encrypted_variant_key is cleared no lifecycle path knows it is
			//     there. It would then be served, as an image, to anyone who asked
			//     for the thumbnail.
			//  2. Restore the real type, so the blob is a decodable image again.
			// A new blob needs neither: it was typed from the plaintext, and the
			// sealed one took its thumbnail with it when it was released.
			$blob = $file->_blob();
			if ($blob && $blob->key) {
				$blob->delete_encrypted_variant();
				$real_mime = (string)$file->get('fil_type');
				if ($real_mime !== '' && (string)$blob->get('fbb_mime_type') !== $real_mime) {
					$blob->set('fbb_mime_type', substr($real_mime, 0, 128));
					$blob->save();
				}
			}
		}
		// Regenerate, which is a no-op unless the bytes are a decodable image.
		if ($file->is_image()) {
			$file->resize('all');
		}
	}

	/**
	 * What a conversion read the file as, from the one load its bytes were read
	 * through: the head blob, and the level and key wrapping those bytes were
	 * converted from. File::commit_head() writes only while all three still hold.
	 */
	private static function asRead(File $file) {
		return array(
			'blob'   => (int)$file->get('fil_fbb_file_blob_id'),
			'expect' => array(
				'fil_protection_level' => (string)$file->get('fil_protection_level'),
				'fil_sealed_key'       => (string)$file->get('fil_sealed_key'),
			),
		);
	}

	/** The file's old versions as a conversion reads them: version id => [blob id, stored size, recorded plaintext size]. */
	private static function versionsAsRead(File $file) {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT fvr_file_version_id, fvr_fbb_file_blob_id, fvr_size_bytes, fvr_plain_size_bytes FROM fvr_file_versions
			  WHERE fvr_fil_file_id = ? ORDER BY fvr_file_version_id');
		$q->execute(array((int)$file->key));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$out[(int)$row['fvr_file_version_id']] = array(
				'blob'  => (int)$row['fvr_fbb_file_blob_id'],
				'size'  => (int)$row['fvr_size_bytes'],
				'plain' => ($row['fvr_plain_size_bytes'] === null) ? null : (int)$row['fvr_plain_size_bytes'],
			);
		}
		return $out;
	}

	/**
	 * Seal ($to Private) or open ($to Standard) each old version under $fk into
	 * a new blob, with no hold, as the head's are. A version whose bytes are
	 * already what $to says is left as it is: on a raise, a container no key of
	 * this file opens (sealing it again would bury it deeper); on a lower,
	 * plaintext. A sealed version that does not open, or is shorter than the
	 * size it was sealed at, refuses the conversion: past a lower nothing
	 * could open it. A version whose stored bytes have no record any more has
	 * nothing to convert or to lose, and never keeps the file at its level.
	 *
	 * @return array version id => [from blob id, new FileBlob, plaintext size it records, plaintext bytes]
	 */
	private static function convertVersions(File $file, array $versions, $to, $fk) {
		$made = array();
		$reading = 0; // the blob being read when something fails
		try {
			foreach ($versions as $vid => $v) {
				$reading = (int)$v['blob'];
				$old = new FileBlob($v['blob'], true);
				if (!$old->key) {
					// Deleted or pruned since it was read: the versions moved, and
					// the next pass converts what is left. Still there, its bytes
					// are gone for good.
					if (!self::stillHolds($file, $v['blob'])) {
						throw new FileHeadMovedException('head_moved', (int)$file->key);
					}
					error_log('Drive level change: version ' . $vid . ' of file ' . (int)$file->key
						. ' has no stored bytes; the file is converted without it.');
					continue;
				}
				$src = self::localPathFor($file, 'original', $old);
				$tmp = self::tempPath($to === ProtectionLevel::PRIVATE_ ? 'raise' : 'lower');
				try {
					$sealed = SealedFileContainer::looksSealed($src);
					if ($to === ProtectionLevel::PRIVATE_) {
						if ($sealed) {
							error_log('Drive level change: version ' . $vid . ' of file ' . (int)$file->key
								. ' is already a container under a key this file no longer has; it is left as it is.');
							continue;
						}
						$plain = (int)filesize($src);
						SealedFileContainer::sealStream($src, $tmp, $fk);
						self::releaseTempCopy($file, $src, 'original');
						$made[$vid] = array('from' => $v['blob'], 'plain' => $plain, 'bytes' => $plain,
							'blob' => FileBlob::createFromPath($tmp, 'application/octet-stream', true));
						continue;
					}
					if (!$sealed) {
						continue;
					}
					if ($v['plain'] !== null && (int)SealedFileContainer::plainSize($src) !== $v['plain']) {
						throw new DriveSealedException('Version ' . $vid . ' of file ' . (int)$file->key
							. ' is shorter than it was sealed at, so the file keeps its key.');
					}
					$out = @fopen($tmp, 'wb');
					if ($out === false) {
						throw new DriveSealedException('Could not stage the opened bytes of version ' . $vid . ' of file ' . (int)$file->key . '.');
					}
					try {
						SealedFileContainer::openStream($src, $fk, $out);
					} catch (Throwable $e) {
						throw new DriveSealedException('Version ' . $vid . ' of file ' . (int)$file->key
							. ' could not be opened, so the file keeps its key; deleting that version lets it be lowered.', 0, $e);
					} finally {
						fclose($out);
					}
					$plain = (int)filesize($tmp);
					self::releaseTempCopy($file, $src, 'original');
					$made[$vid] = array('from' => $v['blob'], 'plain' => null, 'bytes' => $plain,
						'blob' => FileBlob::createFromPath($tmp, (string)$file->get('fil_type'), $old->is_private_bool()));
				} finally {
					self::releaseTempCopy($file, $src, 'original');
					if (is_file($tmp)) { @unlink($tmp); }
				}
			}
		} catch (Throwable $e) {
			self::giveBack($made, (int)$file->key);
			throw self::movedOr($e, $file, $reading);
		}
		return $made;
	}

	/** Is $blob_id still the head of $file, or the bytes of one of its old versions? */
	private static function stillHolds(File $file, int $blob_id): bool {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT 1 FROM fil_files WHERE fil_file_id = ? AND fil_fbb_file_blob_id = ?
			 UNION ALL SELECT 1 FROM fvr_file_versions WHERE fvr_fil_file_id = ? AND fvr_fbb_file_blob_id = ? LIMIT 1');
		$q->execute(array((int)$file->key, $blob_id, (int)$file->key, $blob_id));
		return (bool)$q->fetchColumn();
	}

	/**
	 * What a conversion that failed on the bytes of $blob_id says. When the file
	 * let go of them since it was read (a save, a deleted version, another pass
	 * that finished first), they went from under the reader: that is no
	 * failure, and the next pass takes the file as it is.
	 */
	private static function movedOr(Throwable $e, File $file, int $blob_id): Throwable {
		if ($e instanceof FileHeadMovedException || $e instanceof VaultLockedException || $blob_id <= 0) {
			return $e;
		}
		try {
			if (self::stillHolds($file, $blob_id)) {
				return $e;
			}
		} catch (Throwable $unasked) {
			return $e; // a broken transaction or a lost link: what failed first stands
		}
		error_log('Drive level change: file ' . (int)$file->key . ' changed while it was converted: ' . $e->getMessage());
		return new FileHeadMovedException('head_moved', (int)$file->key);
	}

	/**
	 * Refuse a conversion the disk has no room for, by the rule an upload is
	 * held to. The head and every old version are stored a second time before
	 * the one write lets the first go, so a file with a long history needs many
	 * times its own size.
	 */
	private static function assertRoomFor(File $file, array $versions, int $head_bytes) {
		if (!$versions) {
			return; // the file alone: as much as one save of it
		}
		$bytes = $head_bytes;
		foreach ($versions as $v) {
			$bytes += $v['size'];
		}
		$no_room = FileUpload::space_refusal($bytes);
		if ($no_room !== '') {
			throw new DriveSealedException('File ' . (int)$file->key . ' and its old versions were not converted. ' . $no_room);
		}
	}

	/**
	 * The one write of a conversion (File::commit_head()): the head moves to
	 * $new_blob, $write sets the level and key, and each old version $made
	 * converted takes its new blob, while the head, the level, the key and the
	 * versions are all as the pass read them. Otherwise nothing is written,
	 * every new blob goes back, and FileHeadMovedException says so.
	 */
	private static function commitConversion(File $file, array $read, ?FileBlob $new_blob, array $versions, array $made, callable $write) {
		$id = (int)$file->key;
		try {
			$done = $file->commit_head($read['blob'], $new_blob, $read['expect'], function () use ($id, $versions, $made, $write) {
				$write();
				return self::repointVersions($id, $versions, $made);
			});
		} catch (Throwable $e) {
			self::giveBack($made, $id);
			throw $e;
		}
		if (!$done) {
			self::giveBack($made, $id);
			throw new FileHeadMovedException('head_moved', $id);
		}
	}

	/**
	 * Inside the conversion's hold: the file's versions are still the ones the
	 * pass read (every version write takes the same hold), and each converted one
	 * takes its new blob, size and plaintext size. Returns the blobs whose
	 * references went, for commit_head() to release.
	 */
	private static function repointVersions(int $file_id, array $versions, array $made) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT fvr_file_version_id, fvr_fbb_file_blob_id FROM fvr_file_versions
		                    WHERE fvr_fil_file_id = ? ORDER BY fvr_file_version_id');
		$q->execute(array($file_id));
		$now = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$now[(int)$row['fvr_file_version_id']] = (int)$row['fvr_fbb_file_blob_id'];
		}
		$was = array();
		foreach ($versions as $vid => $v) {
			$was[(int)$vid] = (int)$v['blob'];
		}
		if ($now !== $was) {
			throw new FileHeadMovedException('head_moved', $file_id);
		}
		$released = array();
		$u = $db->prepare('UPDATE fvr_file_versions SET fvr_fbb_file_blob_id = ?, fvr_size_bytes = ?, fvr_plain_size_bytes = ?
		                    WHERE fvr_file_version_id = ?');
		foreach ($made as $vid => $m) {
			$u->execute(array((int)$m['blob']->key, (int)$m['blob']->get('fbb_size_bytes'), $m['plain'], (int)$vid));
			$released[] = (int)$m['from'];
		}
		return $released;
	}

	/**
	 * New blobs a conversion made and did not use: their references go back.
	 * Called on the way out of a failure, so a failure here (a caller's own
	 * transaction that broke, a lost link) is logged and the caller hears what
	 * failed first.
	 */
	private static function giveBack(array $made, int $file_id) {
		try {
			foreach ($made as $m) {
				FileBlob::release($m['blob']->key);
			}
			FileBlob::flushDeferredReclaims();
		} catch (Throwable $kept) {
			$ids = array_map(function ($m) { return (int)$m['blob']->key; }, $made);
			error_log('DriveSealed: blobs ' . implode(',', $ids) . ', made converting file ' . $file_id
				. ', could not be given back: ' . $kept->getMessage());
		}
	}

	private static function bytesOf(array $made) {
		$n = 0;
		foreach ($made as $m) {
			$n += (int)$m['bytes'];
		}
		return $n;
	}

	// ------------------------------------------------------------------
	// Level transitions
	// ------------------------------------------------------------------

	/**
	 * Files in a subtree that are not yet at $target_level — the backlog a level
	 * change has to converge.
	 *
	 * A folder's level is a promise about the folder; each file's own level is
	 * the truth about its bytes. Right after a level change those disagree for
	 * everything already inside, and this is the count of the disagreement. New
	 * uploads land at the folder's level immediately, so the backlog only
	 * shrinks. A Fortress file is never the server's to convert, so it never
	 * counts. The bytes are the work left: each file's and its old versions'.
	 */
	public static function transitionBacklog($folder_id, $target_level) {
		require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
		$ids = self::subtreeFolderIds($folder_id);
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			"SELECT COUNT(*), COALESCE(SUM(COALESCE(fil_plain_size_bytes, fbb_size_bytes)
			        + COALESCE((SELECT SUM(COALESCE(fvr_plain_size_bytes, fvr_size_bytes)) FROM fvr_file_versions
			                     WHERE fvr_fil_file_id = fil_file_id), 0)), 0)
			 FROM fil_files LEFT JOIN fbb_file_blobs ON fbb_file_blob_id = fil_fbb_file_blob_id
			 WHERE fil_fol_folder_id IN (" . DriveHelper::int_in_list($ids) . ")
			   AND fil_protection_level <> ? AND fil_protection_level <> '" . ProtectionLevel::FORTRESS . "'
			   AND fil_delete_time IS NULL");
		$stmt->execute(array($target_level));
		$row = $stmt->fetch(PDO::FETCH_NUM);
		return array('files' => (int)$row[0], 'bytes' => (int)$row[1]);
	}

	/** A folder and every folder beneath it. */
	public static function subtreeFolderIds($folder_id) {
		require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
		$ids = DriveHelper::descendant_folder_ids((int)$folder_id);
		$ids[] = (int)$folder_id;
		return array_values(array_unique(array_map('intval', $ids)));
	}

	// ------------------------------------------------------------------
	// Read
	// ------------------------------------------------------------------

	/**
	 * Stream a byte range of a sealed file's PLAINTEXT to $sink.
	 *
	 * @throws VaultLockedException when the owner's window is closed
	 */
	public static function openTo(File $file, callable $sink, $offset = 0, $length = null, $size_key = 'original') {
		$fk = self::fileKey($file);
		$path = self::localPathFor($file, $size_key);
		try {
			self::assertContainerIsWhole($file, $path, $size_key);
			return SealedFileContainer::openRange($path, $fk, $sink, $offset, $length);
		} finally {
			self::releaseTempCopy($file, $path, $size_key);
		}
	}

	/**
	 * Refuse a container that has lost whole blocks off its end.
	 *
	 * Per-chunk AEAD binds a chunk to its file and to its position, so a chunk
	 * cannot be reordered or transplanted — but nothing in the format states how
	 * many chunks there should be. Truncate a container on a block boundary and
	 * every surviving chunk still authenticates, while plainSize() derives a
	 * smaller and entirely plausible length from the file's size. The read would
	 * be a clean 200 over a silently shortened file.
	 *
	 * The row is the second witness. fil_plain_size_bytes was recorded at seal
	 * time from the plaintext itself, so a disagreement with what the bytes on
	 * disk now claim means the bytes changed underneath it.
	 *
	 * Only for the ORIGINAL: a variant's plaintext size is known to nothing but
	 * its own container, and an unknown size key is treated as a variant — a
	 * check that cannot be made must not be guessed at.
	 *
	 * @throws DriveSealedException when the container is short
	 */
	public static function assertContainerIsWhole(File $file, $path, $size_key) {
		// No recorded length: nothing to check against (a row sealed before the size was kept).
		if ($size_key === 'original' && (string)$file->get('fil_plain_size_bytes') !== '') {
			self::assertLengthIsWhole($file, SealedFileContainer::plainSize($path));
		}
	}

	/**
	 * The same for a reader that opened the stored bytes itself: $actual is the
	 * length of the plaintext it got.
	 *
	 * @throws DriveSealedException when it is not the length recorded at sealing
	 */
	public static function assertLengthIsWhole(File $file, int $actual) {
		$recorded = (string)$file->get('fil_plain_size_bytes');
		if ($recorded !== '' && (int)$recorded !== $actual) {
			throw new DriveSealedException('Sealed file ' . (int)$file->key . ' is ' . $actual
				. ' plaintext bytes on disk but was sealed at ' . (int)$recorded
				. ' — the container has been truncated or replaced.');
		}
	}

	/** The whole plaintext of a small sealed variant (a thumbnail). */
	public static function openVariant(File $file, $size_key) {
		$out = '';
		self::openTo($file, function ($b) use (&$out) { $out .= $b; }, 0, null, $size_key);
		return $out;
	}

	// ------------------------------------------------------------------
	// Thumbnails
	// ------------------------------------------------------------------

	/**
	 * Render a thumbnail from plaintext bytes on disk, seal it under the file's
	 * key, and store it in the blob's encrypted variant slot — the same slot a
	 * Fortress file's browser-made thumbnail uses.
	 */
	public static function storeSealedThumbnail(File $file, $plain_path, $fk, $mime = null) {
		$bytes = self::renderThumbnail($file, $plain_path, $mime);
		if ($bytes === null) {
			return false;
		}
		return self::storeSealedThumbnailBytes($file, $bytes, $fk);
	}

	private static function storeSealedThumbnailBytes(File $file, $bytes, $fk) {
		require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
		$thumb_key = DriveHelper::thumb_size_key();
		if ($thumb_key === null) {
			return false;
		}
		$blob = $file->_blob();
		if (!$blob || !$blob->key) {
			return false;
		}
		// A thumbnail is small, so the in-memory form of the container is fine
		// here — file content never takes this path.
		return $blob->store_encrypted_variant($thumb_key, SealedFileContainer::sealBytes($bytes, $fk));
	}

	/** Rendered thumbnail bytes, or null when this file has no thumbnail to make. */
	private static function renderThumbnail(File $file, $plain_path, $mime = null) {
		require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
		$mime = ($mime === null) ? (string)$file->get('fil_type') : (string)$mime;
		if (!File::is_inline_safe_type($mime)) {
			return null; // not a raster image the platform decodes
		}
		$thumb_key = DriveHelper::thumb_size_key();
		if ($thumb_key === null) {
			return null; // no variants configured — clients fall back to a type icon
		}
		$blob = $file->_blob();
		if (!$blob || !$blob->key) {
			return null;
		}
		$tmp = self::tempPath('thumb');
		try {
			if (!$blob->render_variant_to($plain_path, $tmp, $thumb_key)) {
				return null;
			}
			$bytes = @file_get_contents($tmp);
			return ($bytes === false || $bytes === '') ? null : $bytes;
		} finally {
			if (is_file($tmp)) { @unlink($tmp); }
		}
	}

	// ------------------------------------------------------------------
	// Paths
	// ------------------------------------------------------------------

	/**
	 * A local path holding $file's bytes for $size_key: where the blob keeps
	 * them, or, when only the file store has them (an offloaded private blob,
	 * whose bytes leave this server once every backup holds them), a copy
	 * fetched into this account's temporary folder. releaseTempCopy() drops the
	 * copy afterwards.
	 *
	 * The copy is written straight to disk, so a 2 GB video costs disk, not
	 * memory. It is checked twice over, since a store that answers other bytes
	 * and no error would otherwise have them sealed or opened as the file:
	 * CloudOffloadEngine::fetch() holds it to what the store says it holds, and
	 * an original must also come back at the size the blob records and with its
	 * content hash where it records one, which catches an object that is itself
	 * wrong. Only a read: a raise or
	 * lower then makes a new blob of the converted bytes, and the old one, once
	 * released, takes its objects in the store with it.
	 *
	 * Ranges still cost only what they read for LOCAL blobs; a cloud range read
	 * is a separate optimization the storage driver has to answer for.
	 */
	private static function localPathFor(File $file, $size_key, ?FileBlob $of = null) {
		$path = ($of !== null) ? $of->filesystem_path($size_key) : $file->get_filesystem_path($size_key);
		if ($path !== '' && $path !== null && is_file($path)) {
			return $path;
		}
		// Where the bytes are now, not where they were when the file was loaded:
		// an offload tick may have moved them since. $of: an old version's blob.
		$blob_id = ($of !== null) ? (int)$of->key : (int)$file->get('fil_fbb_file_blob_id');
		$blob = $blob_id ? new FileBlob($blob_id, true) : null;
		$driver = ($blob && $blob->key && $blob->get('fbb_storage_driver') === 'cloud') ? $blob->cloud_driver() : null;
		if ($driver === null) {
			throw new DriveSealedException('The bytes of file ' . (int)$file->key . ' are missing.');
		}
		$tmp = self::tempPath('fetch');
		self::$temp_copies[$tmp] = true;
		try {
			CloudOffloadEngine::fetch($driver, $blob->remote_key_for($size_key), $tmp);
			clearstatcache(true, $tmp);
			if (!is_file($tmp)) {
				throw new RuntimeException('the store returned nothing');
			}
			$got = (int)filesize($tmp);
			if ($size_key === 'original' && $got !== (int)$blob->get('fbb_size_bytes')) {
				throw new RuntimeException('the store answered ' . $got . ' bytes where the blob holds '
					. (int)$blob->get('fbb_size_bytes'));
			}
			// Other bytes of the same length: the blob's content hash, where it
			// keeps one (a rewrite clears it), is the witness the length cannot be.
			$sha = strtolower((string)$blob->get('fbb_sha256'));
			if ($size_key === 'original' && $sha !== '' && hash_file('sha256', $tmp) !== $sha) {
				throw new RuntimeException('the store answered bytes that are not the ones the blob records');
			}
		} catch (Exception $e) {
			self::releaseTempCopy($file, $tmp, $size_key);
			throw new DriveSealedException('The bytes of file ' . (int)$file->key
				. ' could not be fetched from the file store: ' . $e->getMessage(), 0, $e);
		}
		return $tmp;
	}

	private static $temp_copies = array();

	private static function releaseTempCopy(File $file, $path, $size_key) {
		if (isset(self::$temp_copies[$path])) {
			@unlink($path);
			unset(self::$temp_copies[$path]);
		}
	}

	private static function tempPath($tag) {
		// A folder of this account's own, closed to every other: a shared
		// one that anyone may write lets another local account pre-place or
		// swap a file that sealed content is then written through.
		$uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
		$dir = sys_get_temp_dir() . '/drive_sealed_' . $uid;
		if (!is_dir($dir) && !is_link($dir)) {
			@mkdir($dir, 0700, true);
		}
		clearstatcache(true, $dir);
		$stat = @lstat($dir);
		if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== $uid
				|| ($stat['mode'] & 0077) !== 0) {
			throw new RuntimeException('DriveSealed: the temporary folder ' . $dir
				. ' is not a private folder of this account.');
		}
		return $dir . '/' . $tag . '_' . bin2hex(random_bytes(8));
	}
}

// ---------------------------------------------------------------------------
// Consumer registration (docs/sealed_vault.md § consumer contract)
// ---------------------------------------------------------------------------

// --- Streaming decrypt hook -------------------------------------------------
// Drive's sealed files answer ranges, so they register the STREAMING hook shape
// rather than the whole-bytes one: File::serve_from_path() asks this opener for
// the plaintext size and then for the span the client wanted, and only the
// chunks covering that span are ever read or decrypted.
File::registerStreamingDecryptHook(DriveSealed::SOURCE, function (File $file, $size_key = null) {
	if (!$file->is_sealed()) {
		return null; // a plaintext or Fortress Drive file streams unchanged
	}
	return new DriveSealedStream($file, $size_key);
});

/**
 * The streaming decryptor for one sealed Drive file.
 *
 * The plaintext size is read from the CONTAINER, not from the row: the row knows
 * the original's size, and the same serve path also streams the sealed thumbnail
 * variant, whose size only its own container knows. One rule covers both — and
 * for the original the two are then cross-checked, which is what catches a
 * container that has lost whole blocks off its end (see
 * DriveSealed::assertContainerIsWhole).
 */
class DriveSealedStream implements FileStreamingDecryptor {
	private $file;
	private $size_key;
	private $fk = null;

	public function __construct(File $file, $size_key = null) {
		$this->file = $file;
		$this->size_key = $size_key;
	}

	public function prepare(string $path): void {
		// A redeemed serve grant (includes/FileServeGrant.php) carries this
		// file's key from an in-window mint, which is what lets a cookie-less
		// signed fetch stream a sealed file. No grant → the vault window, as
		// always.
		$granted = FileServeGrant::activeKey((int)$this->file->key, FileServeGrant::SHAPE_FILE_KEY);
		if ($granted !== null) {
			$this->fk = $granted;
			return;
		}
		// Resolving the key here — before serve_from_path() writes a header — is
		// what turns a closed vault into a clean 423 instead of a truncated body.
		$this->fk = DriveSealed::fileKey($this->file);
	}

	public function plainSize(string $path): int {
		// Runs inside serve_from_path()'s pre-header try, so a truncated container
		// becomes a 404 rather than a short, confident 200.
		DriveSealed::assertContainerIsWhole($this->file, $path, $this->size_key);
		return SealedFileContainer::plainSize($path);
	}

	public function stream(string $path, callable $sink, int $offset = 0, ?int $length = null): int {
		if ($this->fk === null) {
			$this->prepare($path);
		}
		return SealedFileContainer::openRange($path, $this->fk, $sink, $offset, $length);
	}
}

// --- Rotation re-seal callback (docs/sealed_vault.md § Key rotation) --------
// Re-wraps the per-file keys of EXACTLY the generation being drained — the only
// one $old_key can open. The container bytes are untouched: rotation
// changes who can unwrap the key, never the key itself. Every file is attempted
// and any failure throws, so the ceremony cannot retire the old wrappings while
// a file still depends on them.
VaultUnlock::onReseal(function (int $user_id, VaultKey $old_key, int $old_key_generation,
		string $new_public_key, int $new_key_generation) {
	$db = DbConnector::get_instance()->get_db_link();
	$crypto = new VaultCrypto();

	$stmt = $db->prepare(
		"SELECT fil_file_id, fil_sealed_key FROM fil_files
		 WHERE fil_content_sealed = true AND fil_key_generation = ?
		   AND fil_sealed_owner_user_id = ?");
	$stmt->execute(array($old_key_generation, $user_id));
	$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

	$failed = 0;
	foreach ($rows as $row) {
		$id = (int)$row['fil_file_id'];
		try {
			$sealed = (string)$row['fil_sealed_key'];
			if ($sealed === '') {
				continue;
			}
			$fk = $crypto->openItemDek($sealed, $old_key);
			$upd = $db->prepare(
				'UPDATE fil_files SET fil_sealed_key = ?, fil_key_generation = ? WHERE fil_file_id = ?');
			$upd->execute(array($crypto->sealItemDek($fk, $new_public_key), $new_key_generation, $id));
		} catch (Throwable $e) {
			$failed++;
			error_log('Drive vault reseal: failed for file ' . $id . ': ' . $e->getMessage());
		}
	}

	if ($failed > 0) {
		throw new RuntimeException(
			'Drive reseal: ' . $failed . ' of ' . count($rows) . ' sealed files could not be re-sealed; '
			. 'the old key generation must not be retired.');
	}
});

// A Fortress file's key is a FileKeyGrant sealed to the reader's drive vault
// key — the client-custody scope — so rotating that key re-seals the grants in
// the browser (assets/js/drive-reseal.js, through drive_key_grants_reseal).
VaultUnlock::clientReseal('drive', array(), array('assets/js/drive-reseal.js'));

// A folder whose level changed converges in bounded batches; the dialog drives
// them while it is open, and this finishes whatever it did not, in the owner's
// window (DriveFolderLevel).
require_once(PathHelper::getIncludePath('includes/VaultDeferredWork.php'));
VaultDeferredWork::register(
	'drive_level',
	function (int $user_id): bool {
		return DriveFolderLevel::hasWork($user_id);
	},
	function (int $user_id, VaultKey $key, float $deadline): int {
		return DriveFolderLevel::drain($user_id, $deadline);
	}
);

// No onWipe callback: a Private file keeps no in-window plaintext working copy —
// every read streams from the container and nothing is cached. When content
// search lands (specs/drive_content_search.md) its sealed FTS working copy WILL
// need one; that is the moment to add it here.
?>
