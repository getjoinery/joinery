<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class FileBlobException extends SystemBaseException {}

/**
 * FileBlob — the physical unit of stored bytes, refcounted and shared.
 *
 * A File (fil_files) is the logical file users see: identity, ownership,
 * visibility. A FileBlob is the bytes underneath it — the stored name on disk /
 * in the bucket, size, content hash, storage driver, and offload counters. Many
 * files can point at one blob (dedup, and — once Drive lands — versions), so the
 * blob carries a reference count and is deleted only when the last file lets go.
 *
 * Everything physical lives here: where the bytes sit (fast-serve dir vs
 * restricted dir; the verified-private bucket for private bytes only), how they are read back,
 * resized, moved between visibility classes, offloaded, and reclaimed. File
 * delegates every byte operation to its blob; nothing here knows about
 * permissions, which are a File concern.
 *
 * Visibility is a physical placement, so it is a blob property (fbb_is_private),
 * but it is DERIVED from the referencing files: the invariant is that every file
 * pointing at a blob is in the same visibility class. Dedup scoping and the
 * flip / copy-on-write split in File::move_to_correct_directory() maintain it.
 *
 * @version 1.6.11 - find_dedup() can ask for the files of one source alone
 * @version 1.6.10 - a type not asked because the limit of questions was reached is no failure to log
 * @version 1.6.9 - whether a made file was taken back is asked of the database: its name may be another file's by then (B599)
 * @version 1.6.8 - a file made in a transaction that is taken back takes its bytes with it (B588)
 * @version 1.6.7 - refused deletes are asked for again (B575); what a stopped delete or write left is found by the
 *                  daily pass (purge_left_over(), B587, B562): the record of a deleted blob goes in one step with its
 *                  bytes here and the notes of its objects, so until all of that is done it is there, at zero;
 *                  a reclaim keeps a page's time limits, since the pass finishes one that could not wait
 * @version 1.6.6 - whatever moves, rewrites or removes a blob's bytes holds its row's lock and reads the row again first
 *                  (held()): a push in between left the record naming the old bytes (B565). A size cut from a picture
 *                  that was sealed or moved meanwhile is not kept (B576). An upload of the same bytes shares a blob only
 *                  while its record still says what they are (B577)
 * @version 1.6.5 - a cloud blob comes home through the offload engine: its own way deleted the store's copy before the
 *                  row, or the file, was in place (B572)
 * @version 1.6.4 - a rewrite puts the new bytes in place whole, so a stop part way costs no file (B538)
 * @version 1.6.3 - a size the file store does not hold (404) is left out of a pull-back and a split; any other
 *                error fails the file
 * @version 1.6.2 - no .htaccess is written into the uploads folder: Apache reads none there, the site's vhost
 *   holds its rule, and render_vhost.sh removed the file on every run
 * @version 1.6.1 - a reclaim waits for a push of the same blob with no database time limit
 * @version 1.6.0 - last_resize_refusal(): why this request's resize() made no sizes, a transient refusal too, so an
 *                upload can tell the person who sent it (docker-prod, 2026-12-02: the jail could not start and the
 *                photo card said nothing)
 * @version 1.5.1 - a blob kept as unknown bytes is asked its type again when the same bytes next arrive: a type
 *                  question that could not be asked no longer stands for good (reviewer2 B9)
 * @version 1.5.2 - a decode stopped for time is refused until fbb_variant_retry_time, not for good
 * @version 1.5.0 - sizes are cut in the parser jail (ImageCutter): this class writes finished bytes and
 *                  never decodes an image
 * @version 1.4.1 - a deferred reclaim runs only on the database that queued it: one queued in
 *                  test mode and flushed at shutdown, after test mode closed, ran against the
 *                  live database with the test database's blob ids
 * @version 1.4.0 - an offloaded blob records its file store target and the full key of its original
 *                  (fbb_bkt_backup_target_id, fbb_remote_key); every cloud read, write and delete follows
 *                  the row, and a variant's key sits beside the original's (specs/storage_targets.md WP6)
 * @version 1.3.1 - a transient decode refusal (the site out of memory just then) is not recorded
 * @version 1.3.0 - one decode per resize: ImageDecoder opens the original once, shrunk and upright,
 *                  every size is cut from it under one ImageWorkLock hold, and a decode the
 *                  ceiling refuses is recorded in fbb_variant_refused (specs/image_decode_memory.md)
 * @version 1.2.4 - every resize decodes under ImageWorkLock, one image at a time on the site
 *                  (specs/multi_tenant_docker_hosts.md WP2)
 * @version 1.2.3 - fbb_sync_last_error: why the last offload attempt did not move the blob
 * @version 1.2.2 - one private store: the driver is resolved with no visibility; a cloud blob is always
 *                  a private blob, and flipping one public pulls its bytes home before the record flips
 * @version 1.2.1 - a cloud row can hold local bytes while it waits for a backup storage, so
 *                  reclaiming one deletes its bucket bytes AND unlinks its local paths; a blob
 *                  permanently deleted while waiting leaves nothing behind
 * @version 1.2.0
 */
class FileBlob extends SystemBase {
	public static $prefix = 'fbb';
	public static $tablename = 'fbb_file_blobs';

	public static $retention_policy = array(
		'label'          => 'Deleted files that were not finished',
		'purge_method'   => 'purge_left_over',
		'window_setting' => null,
	);
	public static $access_class = 'personal';
	public static $pkey_column = 'fbb_file_blob_id';

	// Physical storage: not user-facing, not API-exposed, not AI-readable. A
	// blob never soft-deletes — release() reclaims it directly at refcount 0.

	// A file store holding a blob's objects is refused deletion
	// (BackupTarget::delete_refusal()); a target removed for good under a
	// blob would leave the row naming nothing, so that is refused too.
	protected static $foreign_key_actions = array(
		'fbb_bkt_backup_target_id' => array('action' => 'prevent',
			'message' => 'offloaded files are still stored in this file store; move them or pull them back first'),
	);

	public static $field_specifications = array(
		'fbb_file_blob_id'      => array('type'=>'int8','is_nullable'=>false,'serial'=>true),
		'fbb_stored_name'       => array('type'=>'varchar(255)','is_nullable'=>false,'required'=>true,'unique'=>true),
		'fbb_size_bytes'        => array('type'=>'int8','is_nullable'=>false,'required'=>true),
		'fbb_sha256'            => array('type'=>'varchar(64)','is_nullable'=>true,'index'=>true),
		'fbb_mime_type'         => array('type'=>'varchar(128)','is_nullable'=>true),
		'fbb_is_private'        => array('type'=>'bool','is_nullable'=>false,'default'=>'false'),
		'fbb_reference_count'   => array('type'=>'int4','is_nullable'=>false,'default'=>1),
		'fbb_storage_driver'    => array('type'=>'varchar(32)','is_nullable'=>false,'default'=>'local'),
		// Where an offloaded blob's objects are: the file store target, and the
		// full key its original was written under. Its variants sit beside it
		// (remote_key_for()). Null while the blob is local.
		'fbb_bkt_backup_target_id' => array('type'=>'int8','is_nullable'=>true,'index'=>true),
		'fbb_remote_key'        => array('type'=>'varchar(1024)','is_nullable'=>true),
		// Size key written by store_encrypted_variant (a ciphertext blob's
		// client-produced thumbnail). Durable variant inventory: cloud-side
		// lifecycle ops can't scan a disk, and the value must survive later
		// image-size-registry changes. Null for every other blob.
		'fbb_encrypted_variant_key' => array('access_class' => 'keys', 'type'=>'varchar(32)','is_nullable'=>true),
		'fbb_sync_failed_count' => array('type'=>'int4','is_nullable'=>false,'default'=>0,'zero_on_create'=>true),
		'fbb_sync_last_attempt' => array('type'=>'timestamp(6)','is_nullable'=>true),
		'fbb_sync_last_error'   => array('type'=>'varchar(255)','is_nullable'=>true),
		// Why the last resize was refused (the decode would cost more than
		// image_decode_max_mb), so a thumbnail request does not try again on
		// every view. Null once a resize succeeds or regenerate clears it.
		'fbb_variant_refused'   => array('type'=>'varchar(255)','is_nullable'=>true),
		// When that refusal lapses and the next request tries again (a decode
		// stopped for time, on a machine that may just have been busy). Null:
		// it stands.
		'fbb_variant_retry_time' => array('type'=>'timestamp(6)','is_nullable'=>true),
		'fbb_create_time'       => array('type'=>'timestamp(6)','is_nullable'=>false,'default'=>'now()'),
	);

	// ------------------------------------------------------------------
	// Placement — which directory a blob's bytes live in, by visibility.
	// Public bytes go to the fast-serve dir (served directly by Apache);
	// private bytes stay in the restricted upload dir (served only via
	// serve.php's gate). Mirrors File's original get_fast_serve_dir().
	// ------------------------------------------------------------------

	private static function fast_serve_dir() {
		$settings = Globalvars::get_instance();
		return dirname($settings->get_setting('upload_dir')) . '/static_files/uploads';
	}

	private static function restricted_dir() {
		return Globalvars::get_instance()->get_setting('upload_dir');
	}

	/** The local dir this blob's bytes belong in given its visibility. */
	private function local_dir() {
		return $this->is_private_bool() ? self::restricted_dir() : self::fast_serve_dir();
	}

	/**
	 * Interpret fbb_is_private robustly across PDO representations (native bool,
	 * pg 't'/'f', the declared string default on a not-yet-reloaded row).
	 */
	public function is_private_bool() {
		$v = $this->get('fbb_is_private');
		return ($v === true || $v === 't' || $v === 'true' || $v === '1' || $v === 1);
	}

	/**
	 * Is this a raster image the platform decodes and resizes? Keyed to the same
	 * allowlist File uses for inline serving (INLINE_SAFE_TYPES) — never "starts
	 * with image/", so SVG is a plain file with no variants.
	 */
	public function is_image() {
		require_once(PathHelper::getIncludePath('data/files_class.php'));
		return File::is_inline_safe_type($this->get('fbb_mime_type'));
	}

	/**
	 * Size keys that may hold a variant for this blob (original excluded) — the
	 * single source of truth every lifecycle path enumerates variants from
	 * (offload, cloud delete, splitCopy, visibility move, pull-back). Images may
	 * carry every registered size; a ciphertext blob carries the one slot
	 * store_encrypted_variant recorded (its MIME is octet-stream, so is_image()
	 * alone would hide it).
	 */
	public function variant_size_keys() {
		$keys = array();
		if ($this->is_image()) {
			require_once(PathHelper::getIncludePath('includes/ImageSizeRegistry.php'));
			foreach (ImageSizeRegistry::get_sizes() as $size_key => $cfg) {
				$keys[] = $size_key;
			}
		}
		$enc = (string)$this->get('fbb_encrypted_variant_key');
		if ($enc !== '' && !in_array($enc, $keys, true)) {
			$keys[] = $enc;
		}
		return $keys;
	}

	/**
	 * The relative name a size variant is offloaded under, inside the file
	 * store's folder: 'original' → "<stored_name>"; otherwise
	 * "<size>/<stored_name>". Variants are shared by every file referencing
	 * this blob.
	 */
	public function remote_name_for($size_key = 'original') {
		$name = $this->get('fbb_stored_name');
		return $size_key === 'original' ? $name : $size_key . '/' . $name;
	}

	/**
	 * The full key a size variant of this offloaded blob is at, in the store
	 * the row names: the recorded key for the original, and beside it for a
	 * variant. Read from the row, never from the store chosen now.
	 *
	 * @throws FileBlobException when the blob records no key (it is not offloaded)
	 */
	public function remote_key_for($size_key = 'original') {
		$recorded = (string)$this->get('fbb_remote_key');
		if ($recorded === '') {
			throw new FileBlobException('Blob ' . $this->key . ' records no file store key.');
		}
		return self::key_beside($recorded, (string)$this->get('fbb_stored_name'), (string)$size_key);
	}

	/**
	 * A variant's key beside its original's: "{folder}/{name}" →
	 * "{folder}/{size}/{name}". Pure.
	 */
	public static function key_beside(string $original_key, string $name, string $size_key): string {
		if ($size_key === 'original') {
			return $original_key;
		}
		if ($name === '' || substr($original_key, -strlen($name)) !== $name) {
			throw new FileBlobException('The recorded key ' . $original_key . ' does not end in the stored name ' . $name . '.');
		}
		return substr($original_key, 0, strlen($original_key) - strlen($name)) . $size_key . '/' . $name;
	}

	/**
	 * On-disk path for a size variant. Checks the fast-serve dir then the
	 * restricted dir (a blob's bytes may sit in either during a visibility flip
	 * window), falling back to the expected path in the blob's own class dir.
	 */
	public function filesystem_path($size_key = 'original') {
		$name = $this->get('fbb_stored_name');
		foreach (array(self::fast_serve_dir(), self::restricted_dir()) as $dir) {
			$path = ($size_key === 'original') ? $dir . '/' . $name : $dir . '/' . $size_key . '/' . $name;
			if (file_exists($path)) {
				return $path;
			}
		}
		$dir = $this->local_dir();
		return ($size_key === 'original') ? $dir . '/' . $name : $dir . '/' . $size_key . '/' . $name;
	}

	/**
	 * Raw bytes for a size variant, resolving local disk or cloud. Returns null
	 * when unreadable. Does NOT authorize — File's gate runs first.
	 */
	public function read_bytes($size_key = 'original') {
		if ($this->get('fbb_storage_driver') === 'cloud') {
			$driver = $this->_cloud_driver();
			if (!$driver) {
				return null;
			}
			$tmp = tempnam(sys_get_temp_dir(), 'fbb_read_');
			if ($tmp === false) {
				return null;
			}
			try {
				$driver->get($this->remote_key_for($size_key), $tmp);
				$bytes = file_get_contents($tmp);
				@unlink($tmp);
				return $bytes === false ? null : $bytes;
			} catch (Exception $e) {
				@unlink($tmp);
				error_log('FileBlob::read_bytes cloud GET failed fbb=' . $this->key . ': ' . $e->getMessage());
				return null;
			}
		}

		$path = $this->filesystem_path($size_key);
		if (!file_exists($path)) {
			return null;
		}
		$bytes = file_get_contents($path);
		return $bytes === false ? null : $bytes;
	}

	// ------------------------------------------------------------------
	// Cloud driver resolution — the one private store. Only a private blob
	// ever reaches it; a cloud blob's bytes are read back through the driver
	// whether the store is enabled, paused or draining.
	// ------------------------------------------------------------------

	/** The driver for the file store this blob's record names, or null. */
	public function cloud_driver() {
		return CloudStorageDriverFactory::forTarget((int)$this->get('fbb_bkt_backup_target_id'));
	}

	private function _cloud_driver() {
		return $this->cloud_driver();
	}

	// ------------------------------------------------------------------
	// One at a time: the offload tick, a backup's release and every change here.
	// ------------------------------------------------------------------

	/** What the record says of where the bytes are and which they are; read again wherever that may have changed. */
	const PLACEMENT = array('fbb_storage_driver', 'fbb_bkt_backup_target_id', 'fbb_remote_key', 'fbb_is_private',
		'fbb_reference_count', 'fbb_sha256', 'fbb_size_bytes');

	/** Read the placement again into this object, and return it. */
	private function read_placement(): array {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT ' . implode(', ', self::PLACEMENT) . ' FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
		$q->execute(array((int)$this->key));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row) {
			throw new FileBlobException('Blob ' . $this->key . ' is gone.');
		}
		foreach ($row as $column => $value) {
			$this->set_as_stored($column, $value);
		}
		return $row;
	}

	/**
	 * Do $do while nobody else moves, rewrites or removes this blob's bytes
	 * (CloudOffloadEngine::holdingRow()), with the placement read again, and
	 * handed to it: a tick may have offloaded the blob since it was loaded.
	 */
	private function held(callable $do) {
		return CloudOffloadEngine::holdingRow(self::$tablename, (int)$this->key, function () use ($do) {
			return $do($this->read_placement());
		});
	}

	/**
	 * held() for sizes cut from the bytes that were here at $was
	 * (read_placement()): $keep is done only while they still are, in the same
	 * place. Cutting takes seconds and holds no lock, and a picture sealed in
	 * between must not get a readable size beside it. Returns whether it was done.
	 */
	private function held_as_it_was(array $was, callable $keep): bool {
		return $this->held(function ($is) use ($was, $keep) {
			unset($is['fbb_reference_count'], $was['fbb_reference_count']);
			if ($is !== $was) {
				return false;
			}
			$keep();
			return true;
		});
	}

	// ==================================================================
	// Ingestion — the one byte-write path.
	// ==================================================================

	/**
	 * Create (or dedup onto) a blob from bytes already staged at $src_path.
	 *
	 * Hashes the bytes and looks for a live blob with the same
	 * (sha256, size, is_private): a hit retains that blob and discards the new
	 * bytes; a miss moves the bytes into the correct visibility dir under a
	 * collision-free stored name, detects the honest MIME type, and inserts.
	 *
	 * The caller owns choosing $is_private (from the file's restriction columns).
	 * On a miss the source file is consumed (moved into place); on a hit it is
	 * unlinked. Callers routed through File::createFromUpload() stage the source
	 * under the file's minted name, so a fresh blob's stored_name equals the
	 * file's fil_name.
	 *
	 * @param string $src_path   staged bytes to ingest (consumed)
	 * @param string $mime        caller's MIME hint (fallback if detection fails)
	 * @param bool   $is_private  target visibility class
	 * @return FileBlob the retained-or-created, loaded blob
	 * @throws FileBlobException when the bytes cannot be placed
	 */
	public static function createFromPath($src_path, $mime, $is_private) {
		if (!is_file($src_path)) {
			throw new FileBlobException('createFromPath: source not found: ' . $src_path);
		}
		$is_private = $is_private ? true : false;
		$size = filesize($src_path);
		$sha  = @hash_file('sha256', $src_path);

		// Dedup: identical bytes already stored in the same visibility class. The
		// retain is conditional — if the candidate blob was reclaimed to zero, or
		// sealed or moved, between the lookup and here, retain() returns false and we fall through
		// to mint a fresh blob from the still-staged source (never link an empty
		// blob and discard the bytes).
		$existing = self::_find_dedup($sha, $size, $is_private);
		if ($existing && self::retain($existing->key, $existing)) {
			self::_ask_type_again($existing, $src_path);
			@unlink($src_path);
			return new self($existing->key, true); // reload for the fresh refcount
		}

		// Miss — detect the honest type from the bytes (the caller's $mime is a
		// spoofable fallback), then move the bytes into the correct dir.
		require_once(PathHelper::getIncludePath('data/files_class.php'));
		$detected    = File::detect_mime_file($src_path);
		$stored_mime = ($detected !== null) ? $detected : (string)$mime;
		if (File::$mime_was_unasked && MimeSniffer::$may_ask === null) { // a limit that was reached is no failure
			error_log('FileBlob: the type of ' . basename($src_path) . ' could not be asked; stored as unknown bytes and asked again when the same bytes next arrive');
		}

		$candidate = self::_sanitize_name(basename($src_path));
		$stored_name = (!self::stored_name_exists($candidate) && !self::_on_disk($candidate))
			? $candidate
			: self::_unique_stored_name($candidate);

		$dir = $is_private ? self::restricted_dir() : self::fast_serve_dir();
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		$target = $dir . '/' . $stored_name;
		if (!@rename($src_path, $target)) {
			// Cross-device staging → copy then drop the source.
			if (!@copy($src_path, $target)) {
				throw new FileBlobException('createFromPath: cannot place bytes at ' . $target);
			}
			@unlink($src_path);
		}
		@chmod($target, 0666);

		$blob = new self(NULL);
		$blob->set('fbb_stored_name', $stored_name);
		$blob->set('fbb_size_bytes', ($size === false ? 0 : $size));
		$blob->set('fbb_sha256', ($sha === false) ? null : $sha);
		$blob->set('fbb_mime_type', substr($stored_mime, 0, 128));
		$blob->set('fbb_is_private', $is_private);
		$blob->set('fbb_reference_count', 1);
		$blob->set('fbb_storage_driver', 'local');
		$blob->_save_new();
		$blob->load();
		return $blob;
	}

	/**
	 * Record a blob whose bytes are in place. Bytes do not go with a transaction
	 * that is taken back, and nothing would look for them again: they go here
	 * when the record cannot be written, and with the queue when the caller's
	 * transaction took it back.
	 */
	private function _save_new() {
		try {
			// A blob is the store's own bookkeeping, shared by whoever's files hold
			// these bytes; the caller's Drive access decided the upload.
			SystemBase::rule_checked_write(function () { $this->save(); });
		} catch (Throwable $e) {
			$this->_unlink_local_paths();
			throw $e;
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		if ($dblink->inTransaction()) {
			// The id its record was written under: a savepoint has one of its own,
			// and can be taken back while the transaction around it is not.
			$q = $dblink->prepare('SELECT ((txid_current() >> 32) << 32) + xmin::text::bigint FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
			$q->execute(array($this->key));
			self::_defer_reclaim($this->key, array('blob' => $this, 'xid' => (string)$q->fetchColumn()));
		}
	}

	/**
	 * Public dedup lookup for callers that already hold a content hash (Drive's
	 * upload_init short-circuit): a live blob with matching (sha256, size,
	 * visibility), or null. Does NOT retain — the caller retains on use.
	 *
	 * A client-claimed hash is not proof of possession, so when
	 * $possessed_by_user_id is given the match is restricted to blobs that user
	 * already references through their own files or file versions — a foreign
	 * hash+size matches nothing (no content disclosure, no existence oracle).
	 * Only a caller that hashed the bytes itself may pass 0. With $source as
	 * well, only that user's files of this source (fil_source) count.
	 */
	public static function find_dedup($sha, $size, $is_private, $possessed_by_user_id = 0, ?string $source = null) {
		return self::_find_dedup($sha, $size, $is_private ? true : false, (int)$possessed_by_user_id, $source);
	}

	/**
	 * Dedup lookup: a live blob (refcount > 0) with matching hash, size and
	 * visibility. Only non-null hashes ever match — a cloud-backfilled row with
	 * a null hash simply never dedups, the safe default.
	 */
	private static function _find_dedup($sha, $size, $is_private, $possessed_by_user_id = 0, ?string $source = null) {
		if ($sha === null || $sha === false || $sha === '' || $size === false) {
			return null;
		}
		$possession = '';
		if ($possessed_by_user_id > 0) {
			$of_source = $source !== null ? ' AND %s.fil_source = :source' : '';
			$possession =
				" AND (EXISTS (SELECT 1 FROM fil_files pf
			                    WHERE pf.fil_fbb_file_blob_id = fbb_file_blob_id
			                      AND pf.fil_usr_user_id = :possessor" . sprintf($of_source, 'pf') . ")
			       OR EXISTS (SELECT 1 FROM fvr_file_versions pv
			                    JOIN fil_files pvf ON pvf.fil_file_id = pv.fvr_fil_file_id
			                   WHERE pv.fvr_fbb_file_blob_id = fbb_file_blob_id
			                     AND pvf.fil_usr_user_id = :possessor" . sprintf($of_source, 'pvf') . "))";
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT fbb_file_blob_id FROM fbb_file_blobs
			 WHERE fbb_sha256 = :sha AND fbb_size_bytes = :size AND fbb_is_private = :priv
			   AND fbb_reference_count > 0" . $possession . "
			 ORDER BY fbb_file_blob_id ASC LIMIT 1");
		$q->bindValue(':sha', $sha, PDO::PARAM_STR);
		$q->bindValue(':size', $size, PDO::PARAM_INT);
		$q->bindValue(':priv', $is_private, PDO::PARAM_BOOL);
		if ($possessed_by_user_id > 0) {
			$q->bindValue(':possessor', $possessed_by_user_id, PDO::PARAM_INT);
			if ($source !== null) {
				$q->bindValue(':source', $source, PDO::PARAM_STR);
			}
		}
		$q->execute();
		$id = $q->fetchColumn();
		return ($id === false) ? null : new self((int)$id, true);
	}

	// ==================================================================
	// Reference counting — the lifecycle owner (File delegates here).
	// ==================================================================

	/**
	 * Increment the reference count (a new file pointing at this blob). The
	 * increment is conditional on the blob still being live (refcount > 0): a
	 * blob that dropped to zero is being reclaimed and must never be revived, so
	 * a caller that lost that race gets FALSE and treats it as a dedup miss.
	 *
	 * A caller that chose the blob for the bytes it holds hands it over as
	 * $found: the reference is taken only while the record still says the same
	 * hash and visibility. A rewrite clears the one, and a flip changes the
	 * other, before it touches the bytes.
	 *
	 * @return bool TRUE if the reference was taken; FALSE if the blob is gone or
	 *              already at refcount 0 (dying), or no longer what $found says.
	 */
	public static function retain($blob_id, ?FileBlob $found = null) {
		$blob_id = (int)$blob_id;
		if ($blob_id <= 0) {
			return false;
		}
		return DbConnector::transaction(function ($dblink) use ($blob_id, $found) {
			$q = $dblink->prepare(
				"UPDATE fbb_file_blobs SET fbb_reference_count = fbb_reference_count + 1
				 WHERE fbb_file_blob_id = ? AND fbb_reference_count > 0"
				 . ($found ? " AND fbb_sha256 IS NOT DISTINCT FROM ? AND fbb_is_private = ?" : ''));
			$q->bindValue(1, $blob_id, PDO::PARAM_INT);
			if ($found) {
				$q->bindValue(2, $found->get('fbb_sha256'), PDO::PARAM_STR);
				$q->bindValue(3, $found->is_private_bool(), PDO::PARAM_BOOL);
			}
			$q->execute();
			return ($q->rowCount() === 1);
		});
	}

	/**
	 * Blobs whose at-zero physical reclaim waits for a foreign transaction to
	 * commit, each with the database that queued it: [blob id, test mode?]; and
	 * the blobs that transaction made: [..., the blob and the transaction id its
	 * record was written under].
	 * @var array<int,array{0:int,1:bool,2:?array{blob:FileBlob,xid:string}}>
	 */
	private static $deferred_reclaims = array();
	private static $deferred_hook_registered = false;

	/**
	 * Decrement the reference count; at zero, reclaim the physical bytes (+ every
	 * image variant) and the row. The at-zero byte deletion takes the offload
	 * engine's per-row advisory lock first so it never unlinks bytes the engine
	 * is mid-push/read.
	 *
	 * The physical reclaim is irreversible (an unlink cannot be rolled back), so
	 * it must run only AFTER the decrement is durable. When release() owns its
	 * transaction it commits and reclaims inline. When it runs inside a caller's
	 * open transaction, the decrement is not yet durable — a caller rollback would
	 * restore the reference — so the reclaim is deferred to a post-commit flush
	 * (register_shutdown, which runs after any request-scope transaction resolves)
	 * and each deferred reclaim re-checks the committed refcount under the lock, so
	 * a rolled-back decrement simply leaves the bytes intact.
	 */
	public static function release($blob_id) {
		$blob_id = (int)$blob_id;
		if ($blob_id <= 0) {
			return;
		}
		$own_tx = !DbConnector::get_instance()->get_db_link()->inTransaction();
		$new = DbConnector::transaction(function ($dblink) use ($blob_id) {
			$q = $dblink->prepare(
				"UPDATE fbb_file_blobs SET fbb_reference_count = GREATEST(fbb_reference_count - 1, 0)
				 WHERE fbb_file_blob_id = ? RETURNING fbb_reference_count");
			$q->execute([$blob_id]);
			return $q->fetchColumn();
		});
		if ($new !== false && (int)$new === 0) {
			if ($own_tx) {
				self::_reclaim($blob_id);
			} else {
				self::_defer_reclaim($blob_id);
			}
		}
	}

	/** Queue an at-zero reclaim to run once the caller's transaction has ended; $made, when that transaction made the blob ($deferred_reclaims). */
	private static function _defer_reclaim($blob_id, ?array $made = null) {
		self::$deferred_reclaims[] = array((int)$blob_id, DbConnector::get_instance()->in_test_mode(), $made);
		if (!self::$deferred_hook_registered) {
			self::$deferred_hook_registered = true;
			register_shutdown_function(array(__CLASS__, 'flushDeferredReclaimsAtShutdown'));
		}
	}

	/**
	 * Reclaim every blob queued while a foreign transaction was open. Safe to call
	 * at any time (and it runs at request shutdown): _reclaim re-reads the
	 * committed refcount under the advisory lock, so a blob whose decrement was
	 * rolled back (refcount back above zero) is left untouched. Inside an open
	 * transaction nothing is settled yet, and all of it waits.
	 *
	 * A blob is reclaimed only on the database that queued it. One queued in test
	 * mode and still queued when test mode has closed would otherwise run at
	 * shutdown against the live database with the test database's id, guarded
	 * only by that id's refcount there; it is held for a flush back in test mode
	 * (the harness flushes before it closes test mode), and at shutdown it is
	 * dropped with a log line instead.
	 *
	 * @return array{reclaimed:int,held:int} what this flush did, for the tests
	 */
	public static function flushDeferredReclaims() {
		if (empty(self::$deferred_reclaims)) {
			return array('reclaimed' => 0, 'held' => 0);
		}
		if (DbConnector::get_instance()->get_db_link()->inTransaction()) {
			return array('reclaimed' => 0, 'held' => count(self::$deferred_reclaims));
		}
		$test_mode = DbConnector::get_instance()->in_test_mode();
		$now = array();
		$held = array();
		foreach (self::$deferred_reclaims as $entry) {
			if ($entry[1] === $test_mode) {
				$now[$entry[0]] = $entry[2] ?? $now[$entry[0]] ?? null;
			} else {
				$held[] = $entry;
			}
		}
		self::$deferred_reclaims = $held;
		foreach ($now as $id => $made) {
			try {
				self::_reclaim($id, $made);
			} catch (Throwable $e) {
				error_log('FileBlob deferred reclaim failed for fbb=' . $id . ': ' . $e->getMessage());
			}
		}
		return array('reclaimed' => count($now), 'held' => count($held));
	}

	/**
	 * At request shutdown: reclaim what the open database queued, and say what
	 * waited for another one rather than run it on the wrong database.
	 */
	public static function flushDeferredReclaimsAtShutdown() {
		DbConnector::end_abandoned_transaction('shutdown');
		$done = self::flushDeferredReclaims();
		foreach (self::$deferred_reclaims as $entry) {
			error_log('FileBlob deferred reclaim not run for fbb=' . $entry[0] . ': it was queued on the '
				. ($entry[1] ? 'test' : 'live') . ' database, and that is not the one open at shutdown');
		}
		self::$deferred_reclaims = array();
		return $done;
	}

	/**
	 * Delete the bytes, the sizes and the record of a blob at zero references,
	 * under its row's lock, or a push at this moment could read a half-removed
	 * original; one that a new upload took a reference to meanwhile is left as it
	 * is. What will not go keeps the record, at zero, and is logged:
	 * purge_left_over() tries again, as it does after a stop. Of a blob whose
	 * record was taken back with the transaction that made it ($made), the
	 * bytes are all there is. A record that was written and is gone was deleted,
	 * and took its bytes along: what has the name now is another file.
	 */
	private static function _reclaim($blob_id, ?array $made = null) {
		CloudOffloadEngine::holdingRow(self::$tablename, (int)$blob_id, function () use ($blob_id, $made) {
			$blob = new self($blob_id, true);
			if (!$blob->key) {
				if ($made !== null && FortressAnchor::xidStatus($made['xid']) === 'aborted') {
					$made['blob']->_unlink_local_paths();
				}
				return;
			}
			if ((int)$blob->get('fbb_reference_count') > 0) {
				return;
			}
			$target_id = (int)$blob->get('fbb_bkt_backup_target_id');
			$keys = array();
			try {
				$keys = $blob->get('fbb_storage_driver') === 'cloud' ? $blob->_cloud_keys() : array();
			} catch (FileBlobException $e) {
				error_log('CLOUD_STORAGE_ORPHAN: target=' . $target_id . ' name=' . $blob->get('fbb_stored_name') . ' (' . $e->getMessage() . ')');
			}
			try {
				// An upload that takes a reference at this moment either keeps it, and
				// the bytes, or waits for the end of this and finds no record to share.
				$gone = DbConnector::transaction(function ($dblink) use ($blob, $blob_id, $target_id, $keys) {
					$del = $dblink->prepare("DELETE FROM fbb_file_blobs WHERE fbb_file_blob_id = ? AND fbb_reference_count = 0");
					$del->execute([$blob_id]);
					if ($del->rowCount() !== 1) {
						return false;
					}
					if ($keys) {
						CloudStorageOrphan::note($target_id, $keys, self::$tablename, (int)$blob_id);
					}
					$left = $blob->_unlink_local_paths();
					if ($left) {
						throw new FileBlobException('could not delete ' . implode(', ', $left));
					}
					return true;
				});
			} catch (\Throwable $e) {
				error_log('FileBlob: deleted blob ' . $blob_id . ' is still here, and is tried again daily: ' . $e->getMessage());
				return;
			}
			if ($gone && $keys) {
				CloudOffloadEngine::dropObjects($blob->_cloud_driver(), $target_id, $keys, self::$tablename, (int)$blob_id);
			}
		});
	}

	/**
	 * The daily pass (RetentionSweep): finish the deletes that were stopped, and
	 * remove what a stopped write left beside the stored files. No window: what
	 * is at zero references belongs to nobody.
	 */
	public static function purge_left_over(): array {
		$dblink = DbConnector::get_instance()->get_db_link();
		$finished = 0;
		foreach ($dblink->query('SELECT fbb_file_blob_id FROM fbb_file_blobs WHERE fbb_reference_count = 0 ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN) as $id) {
			try {
				self::_reclaim((int)$id);
				$finished += (new self((int)$id, true))->key ? 0 : 1;
			} catch (Throwable $e) {
				error_log('FileBlob: deleted blob ' . $id . ' is not finished: ' . $e->getMessage());
			}
		}
		$parts = 0;
		foreach (array_unique(array(self::fast_serve_dir(), self::restricted_dir())) as $dir) {
			$parts += LibraryFunctions::purge_stopped_writes($dir, function ($name) {
				return self::GetByColumn('fbb_stored_name', $name, true) !== null;
			});
		}
		$left = (int)$dblink->query('SELECT COUNT(*) FROM fbb_file_blobs WHERE fbb_reference_count = 0')->fetchColumn();
		return array('removed' => $finished + $parts, 'message' => $finished + $parts + $left === 0 ? '' : $finished . ' deleted file(s) finished, '
			. $parts . ' part-file(s) removed' . ($left ? ', ' . $left . ' deleted file(s) still here (the error log says why)' : ''));
	}

	/**
	 * Unlink whatever local files this blob's name occupies, the original and
	 * every size, in either folder, without touching the file store: an offloaded
	 * blob keeps its bytes here until every enabled backup has them. Returns the
	 * paths of those that would not go.
	 */
	private function _unlink_local_paths(): array {
		$name = $this->get('fbb_stored_name');
		$left = array();
		foreach (array(self::fast_serve_dir(), self::restricted_dir()) as $dir) {
			foreach (array_merge(array(''), $this->variant_size_keys()) as $size_key) {
				$path = $dir . '/' . ($size_key === '' ? '' : $size_key . '/') . $name;
				if (is_file($path) && !@unlink($path)) {
					$left[] = $path;
				}
			}
		}
		return $left;
	}

	/** The keys of the original and every size in the file store the record names. */
	private function _cloud_keys(): array {
		$keys = array($this->remote_key_for('original'));
		foreach ($this->variant_size_keys() as $size_key) {
			$keys[] = $this->remote_key_for($size_key);
		}
		return $keys;
	}

	// ==================================================================
	// Visibility maintenance — flip (refcount 1) and copy-on-write split
	// (refcount > 1). Called by File::move_to_correct_directory().
	// ==================================================================

	/**
	 * Move THIS blob (the only reference) into the target visibility class. A
	 * local blob's bytes are renamed between the fast-serve and restricted dirs;
	 * a cloud blob is pulled home into the target dir before its record flips,
	 * so a blob made public is local by the time it reads public — nothing on a
	 * page is ever served from the bucket. A blob made private stays local until
	 * the next offload tick moves it. fbb_is_private is updated to match.
	 *
	 * @return bool false, with nothing moved, when another file took a reference
	 *              since this blob was loaded: the caller decides anew
	 */
	public function flipVisibility($to_private) {
		$to_private = $to_private ? true : false;
		$references = (int)$this->get('fbb_reference_count');
		return $this->held(function () use ($to_private, $references) {
			if ((int)$this->get('fbb_reference_count') !== $references) {
				return false;
			}
			if ($this->get('fbb_storage_driver') === 'cloud') {
				$this->_bring_home();
			}
			return $this->_relocate_local($to_private);
		});
	}

	/**
	 * Copy-on-write split: materialize this blob's bytes as a brand-new blob in
	 * the target visibility class (refcount 1) and return it. The caller repoints
	 * its file at the new blob and release()s this one. Hash and size carry over
	 * (identical bytes), so the copy remains a dedup candidate in its class.
	 */
	public function splitCopy($to_private) {
		return $this->held(function () use ($to_private) {
			return $this->_split_copy($to_private ? true : false);
		});
	}

	private function _split_copy(bool $to_private) {
		$new_name    = self::_unique_stored_name($this->get('fbb_stored_name'));
		$target_dir  = $to_private ? self::restricted_dir() : self::fast_serve_dir();
		if (!is_dir($target_dir)) {
			@mkdir($target_dir, 0777, true);
		}

		$size_keys = array_merge(array('original'), $this->variant_size_keys());

		$is_cloud = ($this->get('fbb_storage_driver') === 'cloud');
		$driver   = $is_cloud ? $this->_cloud_driver() : null;
		if ($is_cloud && !$driver) {
			throw new FileBlobException('splitCopy: cloud driver not configured for blob ' . $this->key);
		}

		$written = array();
		try {
			foreach ($size_keys as $sk) {
				$dest = ($sk === 'original') ? $target_dir . '/' . $new_name : $target_dir . '/' . $sk . '/' . $new_name;
				$dest_parent = dirname($dest);
				if (!is_dir($dest_parent)) {
					@mkdir($dest_parent, 0777, true);
				}
				if ($is_cloud) {
					try {
						$written[] = $dest;
						CloudOffloadEngine::fetch($driver, $this->remote_key_for($sk), $dest);
					} catch (Exception $e) {
						if ($sk === 'original' || !($e instanceof CloudStorageObjectMissing)) {
							throw new FileBlobException('splitCopy: cannot pull ' . $sk . ': ' . $e->getMessage(), 0, $e);
						}
						// A size the store does not hold was never made.
					}
				} else {
					$src = $this->filesystem_path($sk);
					if (file_exists($src)) {
						if (!copy($src, $dest)) {
							throw new FileBlobException('splitCopy: copy failed for ' . $sk);
						}
						$written[] = $dest;
					} elseif ($sk === 'original') {
						throw new FileBlobException('splitCopy: original bytes missing for blob ' . $this->key);
					}
				}
				if (is_file($dest)) {
					@chmod($dest, 0666);
				}
			}
		} catch (Throwable $e) {
			foreach ($written as $p) {
				if (is_file($p)) {
					@unlink($p);
				}
			}
			throw $e;
		}

		$new = new self(NULL);
		$new->set('fbb_stored_name', $new_name);
		$new->set('fbb_size_bytes', $this->get('fbb_size_bytes'));
		$new->set('fbb_sha256', $this->get('fbb_sha256'));
		$new->set('fbb_mime_type', $this->get('fbb_mime_type'));
		$new->set('fbb_is_private', $to_private);
		$new->set('fbb_reference_count', 1);
		$new->set('fbb_storage_driver', 'local');
		$new->_save_new();
		$new->load();
		return $new;
	}

	/**
	 * Put $new_bytes in the place of this blob's original bytes, whole or not at
	 * all: a stop part way must not cost the only copy. For a
	 * consumer that stores a transformed version of one file's content (sealing
	 * an attachment as ciphertext, or unsealing it back). MUST be called only on a
	 * blob this file exclusively owns (refcount 1); File::replace_bytes() splits a
	 * shared blob off first. The bytes no longer describe a shareable original, so
	 * the content hash is cleared (the blob stops being a dedup target), the
	 * recorded size is updated, and every derived image variant is dropped. A
	 * cloud-resident blob is pulled home first so the write lands on a real path.
	 *
	 * @return bool whether the bytes were written
	 */
	public function overwriteBytes($new_bytes) {
		return $this->rewrite(strlen($new_bytes), function ($path) use ($new_bytes) {
			return LibraryFunctions::write_whole($path, (string)$new_bytes, 0666);
		});
	}

	/**
	 * Replace this blob's bytes with the contents of a file on disk, by moving
	 * that file into place — the streaming twin of overwriteBytes().
	 *
	 * A protection-level change rewrites whole files (a 2 GB video sealed on the
	 * way up, opened on the way down). overwriteBytes() takes the replacement as
	 * a string, which is fine for a mail attachment and impossible here, so the
	 * caller writes its replacement to a temp file and hands over the path.
	 *
	 * @param string $src_path replacement bytes; MOVED (gone afterwards on success)
	 * @return bool
	 */
	public function overwriteBytesFromPath($src_path) {
		clearstatcache(true, $src_path);
		if (!is_file($src_path)) {
			return false;
		}
		return $this->rewrite((int)filesize($src_path), function ($path) use ($src_path) {
			return LibraryFunctions::move_whole($src_path, $path, 0666);
		});
	}

	/**
	 * Have $write put other bytes, $size of them, at the path it is given. A cloud
	 * blob comes home first, in the class it has. The dedup hash goes before the
	 * bytes do, so that no upload of the old ones is given these; and every
	 * variant made of the old ones goes after. False when another file shares the
	 * blob meanwhile, or the write failed.
	 */
	private function rewrite(int $size, callable $write): bool {
		return $this->held(function () use ($size, $write) {
			$dblink = DbConnector::get_instance()->get_db_link();
			$own = $dblink->prepare(
				"UPDATE fbb_file_blobs SET fbb_sha256 = NULL WHERE fbb_file_blob_id = ? AND fbb_reference_count <= 1");
			$own->execute([$this->key]);
			if ($own->rowCount() === 0) {
				return false;
			}
			$this->set_as_stored('fbb_sha256', null);
			if ($this->get('fbb_storage_driver') === 'cloud') {
				$this->_bring_home();
			}
			$path = (string)$this->filesystem_path('original');
			if (!is_dir(dirname($path))) {
				@mkdir(dirname($path), 0777, true);
			}
			if (!$write($path)) {
				return false;
			}
			$this->_delete_sizes('all');
			$dblink->prepare("UPDATE fbb_file_blobs SET fbb_size_bytes = ? WHERE fbb_file_blob_id = ?")->execute([$size, $this->key]);
			$this->set_as_stored('fbb_size_bytes', $size);
			return true;
		});
	}

	/**
	 * Rename a local blob's original + variants into the target-visibility dir,
	 * then persist fbb_is_private. Detects where the bytes actually sit (fast or
	 * restricted) and refuses to move when the same name exists in both (the
	 * duplicate-filename guard File carried).
	 *
	 * The record changes first, and is settled with the move: an upload of the
	 * same bytes waits for it, and is not given a blob of the other class
	 * (retain()).
	 *
	 * @return bool false, with nothing moved, when the references changed
	 */
	private function _relocate_local(bool $to_private): bool {
		return DbConnector::transaction(function ($dblink) use ($to_private) {
			$q = $dblink->prepare("UPDATE fbb_file_blobs SET fbb_is_private = :priv
				WHERE fbb_file_blob_id = :id AND fbb_reference_count = :refs");
			$q->bindValue(':priv', $to_private, PDO::PARAM_BOOL);
			$q->bindValue(':id', $this->key, PDO::PARAM_INT);
			$q->bindValue(':refs', (int)$this->get('fbb_reference_count'), PDO::PARAM_INT);
			$q->execute();
			if ($q->rowCount() === 0) {
				return false;
			}
			$this->_move_files($to_private);
			$this->set_as_stored('fbb_is_private', $to_private);
			return true;
		});
	}

	/** The original and every variant into the directory of the class $to_private names. */
	private function _move_files(bool $to_private): void {
		$name        = $this->get('fbb_stored_name');
		$fast_dir    = self::fast_serve_dir();
		$restricted  = self::restricted_dir();
		$target_dir  = $to_private ? $restricted : $fast_dir;

		$in_fast   = file_exists($fast_dir . '/' . $name);
		$in_normal = file_exists($restricted . '/' . $name);
		if ($in_fast && $in_normal) {
			throw new FileBlobException("Cannot move blob '$name': stored name exists in both upload directories.");
		}
		$source_dir = $in_fast ? $fast_dir : ($in_normal ? $restricted : null);

		if (!is_dir($target_dir)) {
			mkdir($target_dir, 0777, true);
		}

		if ($source_dir && $source_dir !== $target_dir) {
			if ($this->_move_single($source_dir, $target_dir, $name)) {
				foreach ($this->variant_size_keys() as $size_key) {
					$this->_move_single($source_dir . '/' . $size_key, $target_dir . '/' . $size_key, $name);
				}
			}
		}
	}

	private function _move_single($source_dir, $target_dir, $name) {
		$source = $source_dir . '/' . $name;
		$target = $target_dir . '/' . $name;
		if (!file_exists($source)) {
			return true; // nothing to move — not an error
		}
		if (file_exists($target)) {
			throw new FileBlobException("Cannot move blob '$name': a file already exists at '$target'.");
		}
		if (!is_dir($target_dir)) {
			@mkdir($target_dir, 0777, true);
		}
		if (!rename($source, $target)) {
			throw new FileBlobException("Failed to move blob '$name' from '$source' to '$target'.");
		}
		return true;
	}

	/**
	 * Bring a cloud blob's bytes back to this server, in the class it has. The
	 * offload engine does it (CloudOffloadEngine::pullHome(): placed and committed
	 * before the store's copies go); from there it is a local blob like any other.
	 */
	private function _bring_home(): void {
		$driver = $this->_cloud_driver();
		if (!$driver) {
			throw new FileBlobException('Cannot pull blob back from cloud: the store is not configured.');
		}
		try {
			CloudOffloadEngine::pullHome(new BlobStorageProfile(), (int)$this->key, $driver);
		} catch (RuntimeException $e) {
			throw new FileBlobException('Cannot bring blob ' . $this->key . ' home from its file store: ' . $e->getMessage(), 0, $e);
		}
		$this->set_as_stored('fbb_storage_driver', 'local');
		$this->set_as_stored('fbb_bkt_backup_target_id', null);
		$this->set_as_stored('fbb_remote_key', null);
	}

	// ==================================================================
	// Image variants — resize / delete, keyed on fbb_stored_name.
	// ==================================================================

	/**
	 * Write already-encrypted variant bytes into a size slot (docs/drive_encryption.md).
	 * An encrypted Drive file's thumbnail is generated and encrypted in the
	 * browser, then dropped into the blob's <size_key>/<stored_name> slot verbatim
	 * — the server resize pipeline skips ciphertext, so the slot is otherwise
	 * empty. Only ever called on a fresh, local blob at upload_complete. The size
	 * key is recorded on the row (fbb_encrypted_variant_key) so
	 * variant_size_keys() surfaces the slot to every lifecycle path — offload,
	 * cloud delete, splitCopy, visibility move, pull-back — which all skip
	 * non-image blobs otherwise.
	 *
	 * @return bool true on write
	 */
	public function store_encrypted_variant($size_key, $bytes) {
		if ($size_key === '' || $size_key === 'original' || $bytes === null || $bytes === '') {
			return false;
		}
		return $this->held(function () use ($size_key, $bytes) {
			if ($this->get('fbb_storage_driver') === 'cloud') {
				$this->_bring_home();
			}
			return $this->_store_encrypted_variant($size_key, $bytes);
		});
	}

	private function _store_encrypted_variant($size_key, $bytes): bool {
		$dir = $this->local_dir() . '/' . $size_key;
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		$path = $dir . '/' . $this->get('fbb_stored_name');
		if (@file_put_contents($path, $bytes) === false) {
			return false;
		}
		@chmod($path, 0666);
		if ((string)$this->get('fbb_encrypted_variant_key') !== (string)$size_key) {
			$this->set('fbb_encrypted_variant_key', $size_key);
			SystemBase::rule_checked_write(function () { $this->save(); });
		}
		return true;
	}

	/**
	 * Drop the encrypted variant slot — the exact inverse of
	 * store_encrypted_variant(), and the only variant remover that does NOT
	 * consult is_image().
	 *
	 * It cannot: a blob holding a container stores `application/octet-stream`,
	 * because that is what its bytes sniff as, so delete_resized() skips it
	 * entirely. Anything that stops a blob being sealed — opening a Private file
	 * back to Standard, deleting a Fortress file — has to remove the slot through
	 * this door or leave ciphertext behind in a size key that nothing tracks
	 * afterwards (fbb_encrypted_variant_key is what every lifecycle path
	 * enumerates from, and it is cleared here).
	 *
	 * @return bool whether a slot was recorded to remove
	 */
	public function delete_encrypted_variant() {
		if ((string)$this->get('fbb_encrypted_variant_key') === '') {
			return false;
		}
		return $this->held(function () {
			return $this->_delete_encrypted_variant((string)$this->get('fbb_encrypted_variant_key'));
		});
	}

	private function _delete_encrypted_variant(string $size_key): bool {
		if ($this->get('fbb_storage_driver') === 'cloud') {
			$driver = $this->_cloud_driver();
			if ($driver) {
				try {
					$driver->delete($this->remote_key_for($size_key));
				} catch (Exception $e) {
					error_log('delete_encrypted_variant cloud: ' . $e->getMessage());
				}
			}
		} else {
			$path = $this->filesystem_path($size_key);
			if (file_exists($path)) {
				@unlink($path);
			}
		}
		$this->set('fbb_encrypted_variant_key', null);
		$this->save();
		return true;
	}

	/**
	 * Cut every registered size (or one, $size_key) from this blob's original.
	 *
	 * One decode, in the parser jail (ImageCutter): the original is opened
	 * once, no larger than the largest registered size needs, upright, and
	 * every size is resampled from that one image under one ImageWorkLock hold. A decode the
	 * ceiling refuses (setting image_decode_max_mb) is recorded in
	 * fbb_variant_refused, so a later ensure_variant() does not try again on
	 * every view; regenerate_image_sizes.php clears it to retry.
	 *
	 * @return bool true when the sizes were written
	 */
	public function resize($size_key = 'all') {
		$this->last_resize_refusal = null;
		if (!$this->is_image()) {
			return false;
		}
		if ($this->is_variant_refused()) {
			return false;
		}
		$sizes = ImageSizeRegistry::get_sizes();
		$wanted = array();
		foreach ($sizes as $key => $config) {
			if ($size_key === 'all' || $size_key === $key) {
				$wanted[$key] = $config;
			}
		}
		if (!$wanted) {
			return false;
		}

		$was = $this->read_placement();
		if ($this->get('fbb_storage_driver') === 'cloud') {
			return $this->_resize_cloud($wanted, $was);
		}

		$old_path = $this->filesystem_path('original');
		if (!file_exists($old_path)) {
			return false;
		}
		$base_dir = dirname($old_path);
		$name = $this->get('fbb_stored_name');
		$dests = array();
		foreach ($wanted as $key => $config) {
			$dir_path = $base_dir . '/' . $key;
			if (!is_dir($dir_path)) {
				if (mkdir($dir_path, 0777, true)) {
					chmod($dir_path, 0777);
				} else {
					error_log('Failed to create resize directory: ' . $dir_path);
				}
			}
			$dests[$key] = $dir_path . '/' . $name;
		}
		return $this->_render_sizes($old_path, $wanted, true, function ($cut) use ($was, $dests) {
			return $this->held_as_it_was($was, function () use ($cut, $dests) {
				foreach ($cut as $key => $encoded) { $this->_place_variant($encoded, $dests[$key]); }
			});
		});
	}

	/**
	 * A blob kept as "unknown bytes" is asked its type again when the same
	 * bytes arrive again. The type is asked outside this process
	 * (MimeSniffer), and a question that could not be asked (a launcher that
	 * refused, a loaded node's timeout) is stored as unknown for want of an
	 * answer; without this the first failure would stand for good, since a
	 * later upload of the same bytes reuses the blob and its type. A blob
	 * whose bytes really are unknown (a sealed container) answers unknown
	 * again and nothing changes.
	 */
	private static function _ask_type_again($blob, $src_path) {
		if ((string)$blob->get('fbb_mime_type') !== 'application/octet-stream') {
			return;
		}
		require_once(PathHelper::getIncludePath('data/files_class.php'));
		$again = File::detect_mime_file($src_path);
		if ($again === null || $again === 'application/octet-stream' || File::$mime_was_unasked) {
			return;
		}
		$again = substr($again, 0, 128);
		self::updateColumns((int)$blob->key, array('fbb_mime_type' => $again));
		// The files that took their type from this blob while it was unknown.
		// A correction of a fact about the bytes, whoever owns each file: one
		// column, and a file that cannot be corrected is left as it was.
		try {
			foreach (new MultiFile(array('fil_fbb_file_blob_id' => (int)$blob->key, 'fil_type' => 'application/octet-stream')) as $file) {
				File::updateColumns((int)$file->key, array('fil_type' => $again));
			}
		} catch (Throwable $e) {
			error_log('FileBlob: could not correct the type of the files on blob ' . (int)$blob->key . ': ' . $e->getMessage());
		}
	}

	/** @var array|null why this request's last resize() made no sizes: {why, transient} */
	private $last_resize_refusal = null;

	/**
	 * Why this request's last resize() made no sizes, in words for a person, and
	 * whether a later try may succeed (transient: the site was out of memory
	 * just then, or the decoder could not be started). A transient refusal is
	 * never recorded on the blob (variant_refusal()), so this is the only place
	 * the request that met it can read it. Null when the last resize() made its
	 * sizes, or made none for another reason (not a picture, a refusal recorded
	 * earlier).
	 *
	 * @return array|null {why: string, transient: bool}
	 */
	public function last_resize_refusal() {
		return $this->last_resize_refusal;
	}

	/** The reason this blob's last resize was refused, or null. A refusal whose retry time has come is none. */
	public function variant_refusal() {
		$why = $this->get('fbb_variant_refused');
		if ($why === null || $why === '') {
			return null;
		}
		$retry = $this->get('fbb_variant_retry_time');
		return ($retry && (string)$retry <= gmdate('Y-m-d H:i:s')) ? null : (string)$why;
	}

	public function is_variant_refused() {
		return $this->variant_refusal() !== null;
	}

	/** Forget a refusal so the next resize() tries again (a raised ceiling, a regenerate). */
	public function clear_variant_refusal() {
		if ($this->key && (string)$this->get('fbb_variant_refused') !== '') {
			// A lapsed refusal is cleared by the view that made the size.
			SystemBase::server_initiated_write(function () {
				self::updateColumns((int)$this->key, array('fbb_variant_refused' => null, 'fbb_variant_retry_time' => null));
			});
			$this->set_as_stored('fbb_variant_refused', null);
			$this->set_as_stored('fbb_variant_retry_time', null);
		}
	}

	/**
	 * Make sure one variant exists on disk, generating just that size if it does
	 * not, and return its path (false if it cannot be produced).
	 *
	 * Variants are opt-in at ingestion — only a caller that knows it wants them
	 * calls resize() — so a subsystem that stores an image without asking (an
	 * inbound mail attachment, a chat upload) has bytes but no variants, while
	 * File::get_url() will still mint variant URLs for it. This is what makes
	 * those URLs honest, and it writes the ONE size that was asked for rather
	 * than every registered size, so a mailbox full of attachments does not grow
	 * four unwanted copies of every image.
	 *
	 * Local blobs only: producing a cloud variant means download, resize and
	 * re-upload, which does not belong inside a page request.
	 *
	 * @param string $size_key A registered ImageSizeRegistry key ('original' is not a variant)
	 * @return string|false Path to the variant, or false
	 */
	public function ensure_variant($size_key) {
		if ($size_key === 'original' || !$this->is_image()) {
			return false;
		}
		if ($this->get('fbb_storage_driver') !== 'local') {
			return false;
		}
		require_once(PathHelper::getIncludePath('includes/ImageSizeRegistry.php'));
		$sizes = ImageSizeRegistry::get_sizes();
		if (!isset($sizes[$size_key])) {
			return false;
		}

		$path = $this->filesystem_path($size_key);
		if (file_exists($path)) {
			return $path;
		}
		if ($this->is_variant_refused() || !file_exists($this->filesystem_path('original'))) {
			return false;
		}

		$this->resize($size_key);

		$path = $this->filesystem_path($size_key);
		return file_exists($path) ? $path : false;
	}

	private function _resize_cloud($wanted, array $was) {
		$driver = $this->_cloud_driver();
		if (!$driver) {
			throw new FileBlobException('Cannot re-resize cloud blob: cloud storage driver not configured.');
		}

		$name = $this->get('fbb_stored_name');
		$tmp_dir = sys_get_temp_dir() . '/cloud_resize_' . $this->key . '_' . uniqid();
		if (!mkdir($tmp_dir, 0700, true)) {
			throw new FileBlobException('Failed to create temp dir for cloud resize: ' . $tmp_dir);
		}
		$cleanup = function() use ($tmp_dir) {
			if (!is_dir($tmp_dir)) return;
			foreach (glob($tmp_dir . '/{,*/}{,.}*', GLOB_BRACE) as $f) {
				if (is_file($f)) @unlink($f);
			}
			foreach (glob($tmp_dir . '/*', GLOB_ONLYDIR) as $d) @rmdir($d);
			@rmdir($tmp_dir);
		};

		try {
			$tmp_original = $tmp_dir . '/' . $name;
			$driver->get($this->remote_key_for('original'), $tmp_original);
			$content_type = $this->get('fbb_mime_type') ?: 'image/jpeg';

			$dests = array();
			foreach ($wanted as $key => $config) {
				$variant_dir = $tmp_dir . '/' . $key;
				if (!is_dir($variant_dir)) {
					mkdir($variant_dir, 0777, true);
				}
				$dests[$key] = $variant_dir . '/' . $name;
			}
			return $this->_render_sizes($tmp_original, $wanted, true, function ($cut) use ($was, $dests, $driver, $content_type) {
				return $this->held_as_it_was($was, function () use ($cut, $dests, $driver, $content_type) {
					foreach ($cut as $key => $encoded) {
						$this->_place_variant($encoded, $dests[$key]);
						if (file_exists($dests[$key])) {
							$driver->put($dests[$key], $this->remote_key_for($key), $content_type);
						}
					}
				});
			});
		} finally {
			$cleanup();
		}
	}

	public function delete_resized($size_key = 'all') {
		return $this->held(function () use ($size_key) {
			return $this->_delete_sizes($size_key);
		});
	}

	private function _delete_sizes($size_key) {
		if (!$this->is_image()) {
			return false;
		}
		require_once(PathHelper::getIncludePath('includes/ImageSizeRegistry.php'));
		$sizes = ImageSizeRegistry::get_sizes();

		if ($this->get('fbb_storage_driver') === 'cloud') {
			$driver = $this->_cloud_driver();
			if (!$driver) {
				return false;
			}
			foreach ($sizes as $key => $config) {
				if ($size_key !== 'all' && $size_key !== $key) {
					continue;
				}
				try {
					$driver->delete($this->remote_key_for($key));
				} catch (Exception $e) {
					error_log('delete_resized cloud: ' . $e->getMessage());
				}
			}
			return;
		}

		foreach ($sizes as $key => $config) {
			if ($size_key !== 'all' && $size_key !== $key) {
				continue;
			}
			$file_path = $this->filesystem_path($key);
			if (file_exists($file_path)) {
				@unlink($file_path);
			}
		}
	}

	/**
	 * Render one configured size variant from an arbitrary plaintext image on
	 * disk into an arbitrary destination, without touching this blob's stored
	 * bytes or its variant layout.
	 *
	 * The sealed levels need exactly this: a Private file's thumbnail is made
	 * once, from the plaintext, at the moment it is still in hand — and then
	 * sealed and stored through store_encrypted_variant() rather than left in the
	 * plaintext variant tree the resize pipeline owns. A refused decode is not
	 * recorded on the blob here: the plaintext is the caller's, not the blob's.
	 *
	 * @param string $src_path  a readable plaintext image
	 * @param string $dest_path where to write the rendered variant
	 * @param string $size_key  a key from ImageSizeRegistry::get_sizes()
	 * @return bool true when a file was produced
	 */
	public function render_variant_to($src_path, $dest_path, $size_key) {
		$sizes = ImageSizeRegistry::get_sizes();
		if (!isset($sizes[$size_key])) {
			return false;
		}
		$this->_render_sizes($src_path, array($size_key => $sizes[$size_key]), false, function ($cut) use ($size_key, $dest_path) {
			if (isset($cut[$size_key])) { $this->_place_variant($cut[$size_key], $dest_path); }
			return true;
		});
		return is_file($dest_path);
	}

	/**
	 * Cut every size in $wanted from $src_path and hand them to $keep, under
	 * one ImageWorkLock hold. The image is decoded once, in the parser jail
	 * (ImageCutter): this process never opens its bytes, it writes the finished
	 * sizes it is handed.
	 *
	 * @param bool     $record  note a refused decode on this blob (fbb_variant_refused)
	 * @param callable $keep    given size key => encoded bytes, writes them; false when the picture is not that one any more
	 * @return bool true when the sizes were written
	 */
	private function _render_sizes($src_path, $wanted, $record, callable $keep) {
		return ImageWorkLock::run(function () use ($src_path, $wanted, $record, $keep) {
			$max = ImageSizeRegistry::max_dimensions();
			try {
				$cut = ImageCutter::cut($src_path, $wanted, $max['width'], $max['height']);
			} catch (ImageDecodeRefused $e) {
				error_log('FileBlob resize refused for ' . basename($src_path) . ': ' . $e->getMessage());
				$this->last_resize_refusal = array('why' => $e->getMessage(), 'transient' => (bool)$e->transient);
				// A transient refusal (the site was out of memory just then) is
				// not recorded: the next ensure_variant() or regenerate tries again.
				if ($record && !$e->transient) {
					$this->_record_variant_refusal($e->getMessage(), $e->retry_after);
				}
				return false;
			}
			if (!$keep(array_filter(array_intersect_key($cut['variants'], $wanted), 'is_string'))) {
				$this->last_resize_refusal = array('why' => 'The picture changed while its sizes were being made.', 'transient' => true);
				return false;
			}
			unset($cut);
			if ($record) {
				$this->clear_variant_refusal();
			}
			return true;
		});
	}

	/**
	 * A refusal is written during the request that found it, which for an
	 * on-demand variant (ensure_variant() from serve.php) is a page view: the
	 * one row write that stops the next view decoding the same photo again.
	 */
	private function _record_variant_refusal($why, $retry_after = 0) {
		if (!$this->key) {
			return;
		}
		$why = substr((string)$why, 0, 255);
		$retry = $retry_after > 0 ? gmdate('Y-m-d H:i:s', time() + (int)$retry_after) : null;
		SystemBase::server_initiated_write(function () use ($why, $retry) {
			self::updateColumns((int)$this->key, array('fbb_variant_refused' => $why, 'fbb_variant_retry_time' => $retry));
		});
		$this->set_as_stored('fbb_variant_refused', $why);
		$this->set_as_stored('fbb_variant_retry_time', $retry);
	}

	/**
	 * Write one finished size atomically: to a private temp name in the same
	 * directory, then renamed into place. Rename is atomic within a
	 * filesystem, so a reader never sees a half-written variant. On-demand
	 * generation makes that concurrency real: one listing page fires a thumb
	 * request per row, and dedup siblings share a stored name, so several
	 * requests can race to produce the very same variant file.
	 */
	private function _place_variant($encoded, $new_path) {
		$tmp_path = $new_path . '.tmp' . getmypid() . '_' . LibraryFunctions::random_string(6);
		if (@file_put_contents($tmp_path, $encoded) === false) {
			@unlink($tmp_path);
			error_log('FileBlob resize: could not write variant ' . $new_path);
			return;
		}
		@chmod($tmp_path, 0666);
		if (!@rename($tmp_path, $new_path)) {
			@unlink($tmp_path);
			error_log('FileBlob resize: could not place variant ' . $new_path);
		}
	}

	// ==================================================================
	// Stored-name helpers
	// ==================================================================

	private static function _sanitize_name($name) {
		$name = str_replace(' ', '_', basename((string)$name));
		$name = preg_replace('/[^A-Za-z0-9\.\-\_]/', '', $name);
		$name = preg_replace('/_+/', '_', $name);
		if ($name === '' || $name === null) {
			$name = 'object.bin';
		}
		if (strpos($name, '.') === false) {
			$name .= '.bin';
		}
		return $name;
	}

	/**
	 * A collision-free stored name derived from $basename: a random token
	 * inserted before the extension, sanitized, checked against both the DB and
	 * on-disk placement. The random-token scheme File::createFromBytes used.
	 */
	private static function _unique_stored_name($basename) {
		$base = self::_sanitize_name($basename);
		for ($i = 0; $i < 12; $i++) {
			$rand = '_' . LibraryFunctions::random_string(8) . '.';
			$dot = strrpos($base, '.');
			$name = substr($base, 0, $dot) . $rand . substr($base, $dot + 1);
			$name = str_replace(' ', '_', $name);
			$name = preg_replace('/[^A-Za-z0-9\.\-\_]/', '', $name);
			$name = preg_replace('/_+/', '_', $name);
			if (!self::stored_name_exists($name) && !self::_on_disk($name)) {
				return $name;
			}
		}
		return preg_replace('/[^A-Za-z0-9\.\-\_]/', '', LibraryFunctions::random_string(24)) . '.bin';
	}

	/** Is this name taken: by a blob, or by an object of a deleted one that its file store still has? */
	public static function stored_name_exists($name) {
		$dblink = DbConnector::get_instance()->get_db_link();
		try {
			$q = $dblink->prepare("SELECT 1 FROM fbb_file_blobs WHERE fbb_stored_name = ? LIMIT 1");
			$q->execute([$name]);
			return (bool)$q->fetchColumn() || CloudStorageOrphan::holds_name((string)$name);
		} catch (PDOException $e) {
			return false; // table may not exist yet during initial setup
		}
	}

	private static function _on_disk($name) {
		return file_exists(self::fast_serve_dir() . '/' . $name)
			|| file_exists(self::restricted_dir() . '/' . $name);
	}
}

class MultiFileBlob extends SystemMultiBase {
	protected static $model_class = 'FileBlob';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['storage_driver'])) {
			$filters['fbb_storage_driver'] = array($this->options['storage_driver'], PDO::PARAM_STR);
		}
		if (isset($this->options['is_private'])) {
			$filters['fbb_is_private'] = array($this->options['is_private'] ? true : false, PDO::PARAM_BOOL);
		}
		if (isset($this->options['sha256'])) {
			$filters['fbb_sha256'] = array($this->options['sha256'], PDO::PARAM_STR);
		}

		return $this->_get_resultsv2('fbb_file_blobs', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
