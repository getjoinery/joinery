<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
$settings = Globalvars::get_instance();
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

class FileException extends SystemBaseException {}

/**
 * What a streaming decrypt hook hands back (File::registerStreamingDecryptHook).
 *
 * Sealed content that can be opened a span at a time implements this, and gets
 * honest Range support in return: the server reads and decrypts only the chunks
 * covering what was asked for.
 */
interface FileStreamingDecryptor {
	/**
	 * Acquire whatever reading needs — typically the in-window key. Called
	 * BEFORE any header is written, so a closed vault becomes a clean 423
	 * instead of a truncated 200.
	 *
	 * @throws VaultLockedException when the owner's unlock window is closed
	 */
	public function prepare(string $path): void;

	/** The plaintext length of the container at $path. */
	public function plainSize(string $path): int;

	/**
	 * Decrypt [$offset, $offset+$length) of the plaintext, passing each piece to
	 * $sink as it is produced. A null $length means "to the end".
	 *
	 * @return int bytes emitted
	 */
	public function stream(string $path, callable $sink, int $offset = 0, ?int $length = null): int;
}

/**
 * Where File's byte and store work goes when File runs in a sandboxed
 * plugin's fence (File::remote(), spec sandboxed_plugin_uploads). The site
 * carries each one out with this same class; each answer is the file's row as
 * the API shows it. Never set on the site.
 */
interface FileRemote {
	/** File::createFromUpload(). @return array the saved file's row */
	public function createFromUpload(string $src_path, string $display_name, string $content_type, int $owner_id, array $restrictions): array;

	/** File::createFromBytes(). @return array the saved file's row */
	public function createFromBytes(string $bytes, string $filename, string $content_type, int $owner_id, array $restrictions): array;

	/** File::read_bytes() of the original. */
	public function readBytes(int $file_id): ?string;
}

/**
 * File — uploaded file records: storage (local/cloud), visibility, resizing,
 * serving gates, and signed URLs (docs/file_signed_urls.md).
 *
 * @version 1.31.1 - level 0 (any signed-in user) is a restriction: is_public() and is_viewable() ask AccessFields
 * @version 1.31 - read_plain_bytes(): a file's opened bytes in memory, for reading its words
 * @version 1.30.2 - level_moved(): whether a check of a copy handed it another level or key wrapping than it
 *                   was loaded with (card 439)
 * @version 1.30.1 - a file's type is marked for the AI as its sender's word
 * @version 1.30.0 - commit_head(): a file takes new bytes by pointing at a new blob, under its row hold and only
 *                   while its head (and the columns the caller read) are as the caller read them (B668); a split
 *                   for replace_bytes() or move_to_correct_directory() is repointed the same way and made again when
 *                   the head moved; replace_bytes_from_path() is gone (a level change makes a new blob); the
 *                   caller's write may return other blobs it took references from (a level change's old versions),
 *                   released with the old head in ascending id order (B671)
 * @changelog 1.29.9 - a source that is owner_only (mail attachments and archives, files in chats and messages) opens at no
 *                   staff level, and no AI read names it (ai_travel_filter()); files_to_pick(); settle_bytes()
 * @version 1.29.8 - served_type(): stored bytes are never sent as a script (an uploaded file named in a script tag ran)
 * @version 1.29.7 - pictures_to_pick() and picker_options(): what a list of site pictures offers; its labels escape a name
 * @version 1.29.6 - bytes on their way into the store are held where no other account can open them
 * @version 1.29.5 - a whole original whose stored length is not its recorded one is refused, not sent (S101)
 * @version 1.29.4 - an upload shares stored bytes only while they are still the ones it matched (B577)
 * @version 1.29.3 - text cut to a length is cut between characters, never inside one
 * @version 1.29.2 - a file stored as .bin under its own extension's name (vault_kdbx_ab12cd34.bin) downloads as
 *                  its uploader named it (vault.kdbx), not vault.kdbx.bin
 * @version 1.29.1 - parse_range_header() is ByteRange::parse(), shared with the static file path
 * @version 1.29.0 - a plugin's decrypt hooks are entries in its manifest (contracts.file_decrypt, file_decrypt_stream);
 *                    a file whose hook could not be read is answered 503, never sent as stored
 * @version 1.28.0 - prime_blobs(): a list of files reads its stored-bytes rows in one query, not one per file
 * @version 1.27.0 - resize_for_upload(): make an upload's sizes and say, in words for its sender, why none were made,
 *                a transient failure (the decoder could not start) included
 * @version 1.26.0 - $anchor_fact = 'file': a Fortress file carries a Fortress anchor seal and its own
 *   reader list (fil_fortress_readers); protection_level() checks it (specs/fortress_new_material_anchors.md)
 * @version 1.25.0 - detect_mime_file() and detect_mime_bytes() never run libmagic in this process: the commonest types
 *                   are told from their leading bytes, the rest are asked outside the worker (MimeSniffer)
 * @version 1.24.1 - xml leaves INERT_EXTENSIONS: an XHTML document in an .xml file runs as a page where a web
 *                   server serves it by extension
 * @version 1.24.0 - a stored name's extension comes from INERT_EXTENSIONS alone; the allowed_upload_extensions setting
 *                   no longer decides it, so no setting value can put an executable name on disk.
 *                   member_upload_allowed(): that setting is what a member may attach with a member tool
 * @version 1.23.2 - fil_install_id: the install of the sandboxed plugin that kept the file (spec plugin_install_identity A1)
 * @version 1.23.1 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.23.0 - File::$remote (FileRemote): in a sandboxed plugin's fence, createFromUpload(),
 *                   createFromBytes() and read_bytes() are carried to the site; the blob is the site's to move
 *                   (spec sandboxed_plugin_uploads). Null on the site, which nothing here changes
 * @version 1.22.3 - the filename_like filter's value is quoted, never joined into the condition
 * @version 1.22.2 - provisionSigningKey() forgets the remembered key first, so a re-mint makes a new one
 * @version 1.22.1 - get_by_name() answers FALSE for a name that is not UTF-8 (was a database error and a 500)
 * @version 1.22.0 - a served file is named by get_name() (a renamed file's title), inline types too
 * @version 1.21.0 - a served body leaves the router's output buffers first, so a download larger than half
 *                   of memory_limit is streamed instead of dying with the request
 * @version 1.20.0 - a stored name has one extension, and only an allowed one (allowed_upload_extensions or INERT_EXTENSIONS),
 *                   checked after sanitizing; any other ends .bin (run.php -> run_php_<rand>.bin): an inbound attachment never meets the upload allowlist
 * @changelog 1.19.0 - the head blob and the encrypted metadata blob are insert_only: a save through a copy
 *                   loaded before a new version leaves the version in place (FileVersion moves them)
 * @changelog 1.18.0 - bytes_present(): whether this file's bytes are anywhere to serve; a thumbnail of a
 *                   file without them is its type icon, never a broken image
 * @changelog 1.17.0 - plugins declare their own origin tags (plugin.json "fileSources", FileSourceDeclarations);
 *                   source_catalog() merges them over core_source_catalog(). The mailbox, messenger,
 *                   joinery_ai, bug_reports and boards tags moved to their plugins
 *                   (specs/community_shared_components.md C6a)
 * @version 1.16.0 - remote_key_for() and cloud_driver() are the blob's: an offloaded file is read from the store
 *                   and key its blob records (specs/storage_targets.md WP6)
 * @version 1.15.0 - variant_refusal(): why the blob's last resize was refused (specs/image_decode_memory.md)
 * @version 1.14.0
 * @changelog 1.14.0 - fil_level_attempt_time: a folder's level change passes a file that failed
 *   to convert by for a while
 * @changelog 1.13.0 - SOURCE_PROBLEM_REPORT and SOURCE_BUG_REPORT_IMAGE: images
 *   attached to problem reports, sent and received (specs/implemented/bug_reports.md).
 * @changelog 1.12.0 - get_url() always mints a local /uploads/* URL: a public
 *   file is a local file, and nothing on a page is served from the bucket
 *   (specs/implemented/cloud_storage_private_only.md).
 * @changelog 1.11.0 - source_opens_through_hook(): a listing can ask whether a
 *   source's bytes are opened server-side, so it never mints a thumbnail URL
 *   for ciphertext. fil_usr_user_id indexed: DriveUsage sums a member's files
 *   by it.
 * @changelog 1.10.3 - permanent_delete flushes the at-zero blob reclaim it
 *   deferred against its own transaction, so bytes are freed at the call
 *   rather than at process shutdown.
 * @changelog 1.10.0 - SOURCE_MESSENGER_ATTACHMENT: photos and files sent in a
 *   conversation, gated on that conversation rather than owned privately.
 * @changelog 1.13.0 - SOURCE_BOARDS_ATTACHMENT: files attached to a board's cards,
 *   gated on that board (boards plugin).
 */
class File extends SystemBase {	public static $prefix = 'fil';
	public static $tablename = 'fil_files';
	public static $access_class = 'personal';
	public static $pkey_column = 'fil_file_id';
	// A Fortress file carries a Fortress anchor seal (FortressAnchorRows::applies()).
	public static $anchor_fact = 'file';

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Files the user has uploaded.';
	public static $ai_excluded_fields = [];
	public static $ai_untrusted_fields = ['fil_title', 'fil_description', 'fil_name', 'fil_type'];

	protected static $foreign_key_actions = [
		'fil_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		// A permanently deleted folder orphans its files to the drive root rather
		// than destroying them. Normal folder deletion goes through the trash logic
		// (soft-delete cascade), not raw permanent_delete.
		'fil_fol_folder_id' => ['action' => 'null'],
		'fil_fbb_file_blob_id' => ['action' => 'prevent', 'message' => 'files still reference this blob'],
		'fil_grp_group_id' => ['action' => 'prevent', 'message' => 'files still use this group for access control - reassign them first']
	];

	// Retention: Drive trash. Declared here rather than on Folder because files
	// must be purged first (that is what releases blob refcounts) and the same
	// pass then takes the folders — one rule, one owner. 0 means never purge.
	public static $retention_policy = array(
		'label'          => 'Drive trash',
		'purge_method'   => 'purgeExpiredTrash',
		'window_setting' => 'drive_trash_retention_days',
	);

	// Origin tags for fil_source: a short, self-describing key saying where a file
	// came from, stamped by whatever code created it. NULL means "unspecified /
	// legacy." These are core's own tags; a core creation site adds its constant
	// here AND a row in core_source_catalog() below. A plugin declares its tags in
	// its plugin.json under contracts "file_source" and keeps the constant on one of its own
	// classes (FileSourceDeclarations, docs/plugin_developer_guide.md).
	const SOURCE_USER_UPLOAD      = 'user_upload';       // deliberate admin/user file upload
	const SOURCE_ENTITY_PHOTO     = 'entity_photo';      // avatar / event / location / gallery photo
	const SOURCE_DRIVE            = 'drive';             // member Drive item — the whole Drive surface (listings, trash, purge, quota) scopes to this tag
	const SOURCE_PROBLEM_REPORT   = 'problem_report';    // image a member attached to a problem report this site sent (prr_problem_reports)
	const SOURCE_DIRECT_PART      = 'direct_part';       // a large part of a Joinery Direct delivery on its way in (jda_direct_spool_parts)

	/** The catalog key standing in for "no origin tag" (legacy rows). */
	const SOURCE_UNCLASSIFIED = '_none';

	/**
	 * In a sandboxed plugin's fence, where the byte and store work goes
	 * (FileRemote); null on the site. Read it through remote().
	 *
	 * @var FileRemote|null
	 */
	public static $remote = null;

	/**
	 * The fence's FileRemote, or null on the site. The fence's runtime
	 * (utils/sandbox_runtime.php, never loaded by the site) defines
	 * joinery_fence_file_remote(); it is asked here, at the moment of use, so
	 * no load order can leave the work to run in the fence itself.
	 */
	public static function remote(): ?FileRemote {
		if (self::$remote === null && function_exists('joinery_fence_file_remote')) {
			self::$remote = joinery_fence_file_remote();
		}
		return self::$remote;
	}

	/** A File holding a row the site answered with (the fence only). */
	private static function fromRemoteRow(array $row): File {
		$file = new File(NULL);
		$id = $row[static::$pkey_column] ?? null;
		if (is_int($id) || (is_string($id) && ctype_digit($id))) {
			$file->key = (int)$id;
			$file->data = (object)$row;
		}
		return $file;
	}

	/**
	 * What each origin tag IS — one declaration, read by every surface that lists
	 * files. Keyed by the tag; SOURCE_UNCLASSIFIED covers NULL/legacy rows. Core's
	 * own tags (core_source_catalog()) merged with every plugin's contracts "file_source"
	 * declaration (FileSourceDeclarations).
	 *
	 *   label        Human name. Listing filters and pickers show this.
	 *   internal     A file the system made for its own use. Browse surfaces must
	 *                not list it at all.
	 *   default_view Included when a listing opens with no filter chosen.
	 *   owner_only   No staff level opens or changes it (is_owner_or_admin()).
	 *
	 * INTERNAL IS NOT A PERMISSION. It means "don't list this", never "this is
	 * secret" — is_viewable() alone decides who may read any file's bytes. A
	 * caller reaching for this to answer an access question is asking the wrong
	 * method.
	 *
	 * Classification belongs to the SOURCE, not the row: whether a file should be
	 * listed is a property of what created it, not of the file itself. Every sealed
	 * search index is internal — there is no user-visible one — so the tag already
	 * stamped at creation carries the answer, with no per-row column for a writer to
	 * get wrong and no backfill for rows that already exist.
	 *
	 * @return array<string,array{label:string,internal:bool,default_view:bool,owner_only?:bool}>
	 */
	public static function source_catalog() {
		return FileSourceDeclarations::catalog();
	}

	/**
	 * Core's own origin tags. A plugin's tags are declared in its plugin.json and
	 * merged in by source_catalog(); a plugin may not declare one of these.
	 *
	 * @return array<string,array{label:string,internal:bool,default_view:bool}>
	 */
	public static function core_source_catalog() {
		return array(
			// Legacy rows predate the origin tags. They are the site's actual
			// history, so they stay visible and stay in the default view —
			// excluding them would empty the listing on any deployment older
			// than the tags themselves.
			self::SOURCE_UNCLASSIFIED       => array('label' => 'Unclassified',         'internal' => false, 'default_view' => true),
			self::SOURCE_USER_UPLOAD        => array('label' => 'Uploads',              'internal' => false, 'default_view' => true),
			self::SOURCE_ENTITY_PHOTO       => array('label' => 'Photos',               'internal' => false, 'default_view' => true),
			// Someone attached these deliberately, and they take space until the
			// report's retention window removes them, so they stay listable.
			self::SOURCE_PROBLEM_REPORT     => array('label' => 'Problem report images', 'internal' => false, 'default_view' => false),
			self::SOURCE_DRIVE              => array('label' => 'Drive',                'internal' => false, 'default_view' => false),
			// Goes with its delivery (DirectSpoolPart); removed by hand from a
			// listing, the delivery would arrive without it.
			self::SOURCE_DIRECT_PART        => array('label' => 'Waiting deliveries',   'internal' => true,  'default_view' => false, 'owner_only' => true),
		);
	}

	/**
	 * Tags whose files no browse surface should list. Feed to MultiFile's
	 * 'sources_not', which preserves NULL-source rows.
	 *
	 * @return string[]
	 */
	public static function internal_sources() {
		$out = array();
		foreach (self::source_catalog() as $key => $spec) {
			if (!empty($spec['internal']) && $key !== self::SOURCE_UNCLASSIFIED) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Tags whose files are their owner's alone. A listing of other people's files
	 * leaves them out: their names are as private as what is in them.
	 *
	 * @return string[]
	 */
	public static function owner_only_sources() {
		return array_keys(array_filter(self::source_catalog(), function ($spec) { return !empty($spec['owner_only']); }));
	}

	/**
	 * What an AI read of files leaves out (ModelQueryExecutor): those that are
	 * their owner's alone, whoever is reading. A mail attachment's name says as
	 * much as its message, which goes only as far as its mail domain's AI
	 * consent lets it, and that consent is not asked here.
	 */
	public static function ai_travel_filter(string $endpoint_trust): ?string {
		$tags = self::owner_only_sources();
		return $tags ? "(fil_source IS NULL OR fil_source NOT IN ('" . implode("', '", array_map(function ($tag) {
			return str_replace("'", "''", $tag); }, $tags)) . "'))" : null;
	}

	/**
	 * Tags a listing shows when nothing has been picked. SOURCE_UNCLASSIFIED may be
	 * in here, and it means NULL — a caller filtering on these has to handle that
	 * (see MultiFile's 'sources', which maps it to an IS NULL branch).
	 *
	 * @return string[]
	 */
	public static function default_view_sources() {
		$out = array();
		foreach (self::source_catalog() as $key => $spec) {
			if (!empty($spec['default_view'])) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Human name for an origin tag. An unregistered tag gets its own key back, so a
	 * source someone forgot to declare reads as itself rather than as nothing.
	 *
	 * @param string|null $source NULL/'' means the unclassified bucket
	 * @return string
	 */
	public static function source_label($source) {
		$key = ($source === null || $source === '') ? self::SOURCE_UNCLASSIFIED : (string)$source;
		$catalog = self::source_catalog();
		return isset($catalog[$key]) ? $catalog[$key]['label'] : $key;
	}

	/**
	 * Is this tag one a browse surface may list? An unregistered tag answers TRUE:
	 * a subsystem that forgets to declare itself surfaces in an admin listing where
	 * someone notices and classifies it, rather than having its files silently
	 * vanish.
	 *
	 * @param string|null $source
	 * @return bool
	 */
	public static function source_is_listable($source) {
		$key = ($source === null || $source === '') ? self::SOURCE_UNCLASSIFIED : (string)$source;
		$catalog = self::source_catalog();
		return isset($catalog[$key]) ? empty($catalog[$key]['internal']) : true;
	}

	// MIME types safe to render inline in the browser. Only raster image
	// formats that cannot carry executable script belong here. SVG is
	// deliberately excluded: it is XML and can embed a script tag, so an inline
	// SVG served from our origin is stored XSS. Everything not on this list is
	// served as a download (Content-Disposition: attachment). See is_inline_safe_type().
	const INLINE_SAFE_TYPES = array(
		'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif',
	);

		/**
	 * Field specifications define database column properties and validation rules
	 * 
	 * Database schema properties (used by update_database):
	 *   'type' => 'varchar(255)' | 'int4' | 'int8' | 'text' | 'timestamp' | 'bool' | etc.
	 *   'is_nullable' => true/false - Whether NULL values are allowed
	 *   'serial' => true/false - Auto-incrementing field
	 * 
	 * Validation and behavior properties (used by SystemBase):
	 *   'required' => true/false - Field must have non-empty value on save
	 *   'default' => mixed - Default value for new records (applied on INSERT only)
	 *   'zero_on_create' => true/false - Set to 0 when creating if NULL (INSERT only)
	 * 
	 * Note: Timestamp fields are auto-detected based on type for smart_get() and export_as_array()
	 */
	public static $field_specifications = array(
	    'fil_file_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'fil_name' => array('type'=>'varchar(255)'),
	    'fil_title' => array('type'=>'varchar(255)'),
	    'fil_description' => array('type'=>'text'),
	    'fil_type' => array('type'=>'varchar(128)'),
	    'fil_usr_user_id' => array('type'=>'int4', 'index'=>true),
	    'fil_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'fil_delete_time' => array('type'=>'timestamp(6)'),
	    'fil_min_permission' => array('type'=>'int2'),
	    'fil_grp_group_id' => array('type'=>'int4'),
	    'fil_access_provider' => array('type'=>'varchar(32)', 'is_nullable'=>true),
	    'fil_access_ref' => array('type'=>'int4', 'is_nullable'=>true),
	    'fil_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	    'fil_private' => array('type'=>'bool', 'is_nullable'=>false, 'default'=>'false'),
	    // Physical bytes live in a FileBlob (fbb_file_blobs), referenced here.
	    // Nullable at the schema layer, but always set by the single ingestion
	    // path (File::createFromUpload → FileBlob::createFromPath): a File without
	    // a blob is never created. The storage driver + offload counters that used
	    // to sit on fil_files now live on the blob and are shared by every file
	    // that references it. After the insert it moves only by a targeted
	    // UPDATE (FileVersion, a copy-on-write split), never by save().
	    'fil_fbb_file_blob_id' => array('type'=>'int8', 'is_nullable'=>true, 'index'=>true, 'insert_only'=>true),
	    'fil_source' => array('type'=>'varchar(64)', 'is_nullable'=>true),
	    // A file a sandboxed plugin kept: that plugin install's id
	    // (plg_plugins.plg_install_id). Its reach to its own files is by this,
	    // so a later plugin of the same name never reaches them.
	    'fil_install_id' => array('type'=>'varchar(32)', 'is_nullable'=>true),
	    // When the file.uploaded signal went out for it (announce_upload()):
	    // a file is announced once, when it is public.
	    'fil_announced_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    // Drive folder placement. NULL = the drive root (implicit, no root row).
	    // A file only carries this when it lives in a user's Drive; every other
	    // creation site leaves it NULL.
	    'fil_fol_folder_id' => array('type'=>'int8', 'is_nullable'=>true, 'index'=>true),
	    // How this file is protected — the destination folder's level at the
	    // time it was stored (docs/drive.md). One of:
	    //   standard  plaintext bytes; every content feature applies.
	    //   private   server custody: the stored bytes are a SealedFileContainer
	    //             sealed under a per-file key, itself wrapped to the owner's
	    //             vault public key in fil_sealed_key below. The server opens
	    //             them only inside the owner's unlock window. Names, sizes
	    //             and types stay plaintext (see fil_plain_size_bytes).
	    //   fortress  client custody (docs/drive_encryption.md): ciphertext the
	    //             server never interprets — no thumbnails/previews/search/
	    //             AI/office. fil_name/fil_title hold an opaque identifier;
	    //             the real name, MIME type and thumbnail live in the
	    //             FK-encrypted metadata blob below.
	    'fil_protection_level' => array('type'=>'varchar(16)', 'is_nullable'=>false, 'default'=>'standard'),
	    // A Fortress file's own readers beyond its folder's sealed list, as a
	    // JSON list of user ids, covered by its seal; and the Fortress anchor's
	    // own columns, written only by the anchor (specs/fortress_new_material_anchors.md).
	    'fil_fortress_readers' => array('type'=>'text', 'is_nullable'=>true),
	    'fil_anchor_seal'      => array('type'=>'varchar(64)', 'is_nullable'=>true),
	    'fil_anchor_counter'   => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0),
	    // When converting this file to its folder's new level last failed
	    // (DriveFolderLevel): passes take the files behind it for a while, and
	    // the vault's deferred work does not wake for it until then.
	    'fil_level_attempt_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    // Layer 0 sealed-columns wrapping (docs/sealed_vault.md), used at the
	    // private level only. $sealed_fields is deliberately empty: no DB column
	    // here holds ciphertext — the per-file key exists to seal the BLOB and
	    // its thumbnail variant, the same shape mail uses where a message DEK
	    // seals related Files. fil_key_generation is 0 on an unsealed row and
	    // matches the vault generation the key is wrapped to on a sealed one, so
	    // the rotation sweep can select exactly the old generation.
	    'fil_content_sealed' => array('type'=>'bool', 'is_nullable'=>false, 'default'=>'false'),
	    'fil_sealed_key' => array('access_class' => 'keys', 'type'=>'text', 'is_nullable'=>true),
	    'fil_sealed_owner_user_id' => array('type'=>'int8', 'is_nullable'=>true),
	    'fil_key_generation' => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
	    // Plaintext byte count for a sealed file, recorded at seal time. The blob
	    // carries the CIPHERTEXT size (what storage and quota are charged for —
	    // the ima_size_bytes precedent); this is what the member is shown and
	    // what the read path answers Content-Length and Range against.
	    'fil_plain_size_bytes' => array('type'=>'int8', 'is_nullable'=>true),
	    // Per-file metadata (name, mime, size, chunk size, content id, thumb flag)
	    // JSON-encoded then encrypted under the file key, produced in the browser.
	    // Opaque here. Rewritten by a new version and by a rename, both in
	    // FileVersion under the file's row lock, never by save().
	    'fil_encrypted_metadata' => array('type'=>'text', 'is_nullable'=>true, 'insert_only'=>true),
	    // The content's own modification time on the client that uploaded it, as
	    // distinct from fil_create_time (when the server first saw it). Sync
	    // clients set it so a file copied back down keeps its original timestamp
	    // and so a local mtime change is comparable to the server's. Plaintext
	    // files only: an encrypted file's true mtime lives inside its encrypted
	    // metadata blob, because a plaintext timestamp on ciphertext would leak
	    // when the file was last worked on.
	    'fil_content_modified_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	// Sibling-name uniqueness inside a Drive folder, among live rows — the same
	// rule fol_folders has, and for the same reason: two items a user cannot
	// tell apart cannot both live at one path.
	//
	// Scoped to fil_source = 'drive' because fil_files is platform-wide. An
	// avatar, a store image and a mail attachment all sit at folder NULL, and
	// duplicate titles among them are ordinary — a rule written for Drive must
	// not reach into subsystems that never asked for it.
	//
	// NULL folder is the drive root, so it coalesces to 0 the way the folder
	// index does; without that, root files would be exempt from the very rule
	// this exists to enforce.
	//
	// What it cannot catch, honestly: a fortress file's fil_title is an opaque
	// enc-… identifier and its real name lives inside encrypted metadata the
	// server cannot read. Two client-encrypted files can therefore share a real
	// name and differ here. That is the price of the server not being able to
	// see the name, and it is the client's job to notice.
	public static $index_specifications = array(
		array(
			'columns' => array('fil_usr_user_id', 'COALESCE(fil_fol_folder_id, 0)', 'fil_title'),
			'unique'  => true,
			'where'   => "fil_delete_time IS NULL AND fil_source = 'drive'",
		),
	);

public static function get_by_name($name, $search_deleted = false) {
		// Names are stored as UTF-8, so bytes that are not UTF-8 (a probe's
		// URL) name no file; asking the database would fail the query instead.
		if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
			return FALSE;
		}
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$sql = "SELECT fil_file_id FROM fil_files WHERE fil_name = :fil_name";
		if (!$search_deleted) {
			$sql .= " AND fil_delete_time IS NULL";
		}
		$sql .= " ORDER BY fil_file_id DESC LIMIT 1";

		try{
			$q = $dblink->prepare($sql);
			$q->bindValue(':fil_name', $name, PDO::PARAM_STR);
			$q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		}
		catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}

		$r = $q->fetch();
		if (!$r) {
			return FALSE;
		}

		return new File($r->fil_file_id, TRUE);
	}
	
	/**
	 * Mint a File from bytes staged at a path — the one byte-ingestion path every
	 * caller routes through ($_FILES uploads, generated/received content). The
	 * physical bytes become (or dedup onto) a FileBlob; this File is the logical
	 * record pointing at it.
	 *
	 * A collision-free name is minted from $display_name and used both as the
	 * URL identity (fil_name) and — for a freshly-stored blob — the blob's
	 * physical stored name, so the two are equal for a fresh upload and diverge
	 * only under dedup. The blob detects the honest MIME type from the bytes;
	 * that becomes fil_type. No image variants are generated — a caller that
	 * wants them calls resize() itself.
	 *
	 * @param string $src_path     bytes to ingest (consumed: moved into place or
	 *                             discarded on a dedup hit)
	 * @param string $display_name original/display name, e.g. "invoice.pdf" (kept as fil_title)
	 * @param string $content_type MIME hint (fallback; the blob's magic-byte detection wins)
	 * @param int    $owner_id     fil_usr_user_id — the honest owner
	 * @param array  $restrictions extra columns to set at creation, e.g. ['fil_private' => true]
	 * @param bool   $announce     raise file.uploaded for a public file (announce_upload());
	 *                             false for bytes the site made rather than a person uploaded
	 * @return File the saved, reloaded File
	 * @throws FileException when the bytes cannot be placed
	 */
	public static function createFromUpload($src_path, $display_name, $content_type, $owner_id, array $restrictions = array(), bool $announce = true) {
		if (self::remote() !== null) {
			return self::fromRemoteRow(self::$remote->createFromUpload((string)$src_path, (string)$display_name,
				(string)$content_type, (int)$owner_id, $restrictions));
		}
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));

		if (!is_file($src_path)) {
			throw new FileException('createFromUpload: source not found: ' . $src_path);
		}

		// Desired visibility class from the restriction columns, before any bytes
		// are placed (the blob must land in the matching store).
		$probe = new File(NULL);
		$probe->set('fil_usr_user_id', $owner_id);
		foreach ($restrictions as $col => $val) {
			$probe->set($col, $val);
		}
		$is_private = !$probe->is_public();

		// Mint the URL-and-physical name, unique among active files and stored
		// blob names, then stage the bytes under it so a fresh blob adopts it.
		$name = self::_mint_unique_name($display_name);
		$stage_dir = sys_get_temp_dir() . '/fil_stage_' . bin2hex(random_bytes(4));
		@mkdir($stage_dir, 0700, true);
		$staged = $stage_dir . '/' . $name;
		if (!@rename($src_path, $staged)) {
			if (!@copy($src_path, $staged)) {
				@rmdir($stage_dir);
				throw new FileException('createFromUpload: unable to stage bytes at ' . $staged);
			}
			@unlink($src_path);
		}

		try {
			$blob = FileBlob::createFromPath($staged, $content_type, $is_private);
		} finally {
			if (is_file($staged)) {
				@unlink($staged);
			}
			@rmdir($stage_dir);
		}

		// The blob arrives already counting one reference, on the promise that
		// the row below will hold it. Every way out from here has to keep or
		// return that reference: the insert can fail for an ordinary reason --
		// two uploads racing for one name, where the partial unique index
		// refuses the loser -- and a caller that reads it as a polite name
		// clash would otherwise leave bytes nothing points at, which are never
		// reclaimed, keep counting against the owner's quota, and cannot be
		// reached again by anyone.
		try {
			$file = new File(NULL);
			$file->set('fil_name', $name);
			$file->set('fil_title', mb_substr((string)$display_name, 0, 255));
			$file->set('fil_type', $blob->get('fbb_mime_type'));
			$file->set('fil_usr_user_id', $owner_id);
			$file->set('fil_fbb_file_blob_id', $blob->key);
			foreach ($restrictions as $col => $val) {
				$file->set($col, $val);
			}
			// The caller's Drive access decided the upload and its owner (the
			// folder's, when it is shared); the row is the owner's.
			SystemBase::rule_checked_write(function () use ($file) { $file->save(); });
			$file->load();
		} catch (Throwable $e) {
			FileBlob::release($blob->key);
			throw $e;
		}
		if (!$file->key) {
			// A save that reported nothing rather than throwing still leaves no
			// row to hold the reference. Give it back, and hand the caller the
			// same keyless File it has always got here.
			FileBlob::release($blob->key);
		} elseif ($announce) {
			$file->announce_upload();
		}
		return $file;
	}

	/**
	 * The file.uploaded signal, for a file a person uploaded that anyone may
	 * see (is_public()), once (fil_announced_time). A private or restricted
	 * file is nobody else's news, and a file the site made itself
	 * (createFromBytes) is no upload. A file uploaded in Files, whose
	 * restrictions are set after it lands, is announced when its details are
	 * saved and it is public then (admin_file_edit).
	 */
	public function announce_upload(): void {
		if (!$this->key || !$this->is_public() || $this->get('fil_announced_time')) {
			return;
		}
		$now = gmdate('Y-m-d H:i:s');
		self::updateColumns((int)$this->key, array('fil_announced_time' => $now));
		$this->set_as_stored('fil_announced_time', $now);
		SignalBus::dispatch('file.uploaded', array(
			'file_id'        => (int)$this->key,
			'file_title'     => (string)$this->get('fil_title'),
			'mime_type'      => (string)$this->get('fil_type'),
			'file_url'       => LibraryFunctions::get_absolute_url((string)$this->get_url()),
			'source'         => $this->get('fil_source') !== null ? (string)$this->get('fil_source') : null,
			'owner_user_id'  => $this->get('fil_usr_user_id') !== null ? (int)$this->get('fil_usr_user_id') : null,
			'source_user_id' => $this->get('fil_usr_user_id') !== null ? (int)$this->get('fil_usr_user_id') : null,
		));
	}

	/**
	 * Mint a File from in-memory bytes — a generated, received, or fetched blob
	 * that never passed through a $_FILES upload (inbound email attachments are a
	 * consumer). Writes the bytes to a temp file and routes through
	 * createFromUpload(), so it shares the one blob-backed ingestion path.
	 *
	 * @param string $bytes        the file content
	 * @param string $filename     original/display name, e.g. "invoice.pdf"
	 * @param string $content_type MIME hint (fallback; magic-byte detection wins)
	 * @param int    $owner_id     fil_usr_user_id — the honest owner
	 * @param array  $restrictions extra columns to set at creation, e.g. ['fil_private' => true]
	 * @return File the saved, reloaded File
	 * @throws FileException when the bytes cannot be written to disk
	 */
	public static function createFromBytes($bytes, $filename, $content_type, $owner_id, array $restrictions = array()) {
		if (self::remote() !== null) {
			return self::fromRemoteRow(self::$remote->createFromBytes((string)$bytes, (string)$filename,
				(string)$content_type, (int)$owner_id, $restrictions));
		}
		$tmp = tempnam(sys_get_temp_dir(), 'fil_bytes_');
		if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
			if ($tmp !== false) { @unlink($tmp); }
			throw new FileException('createFromBytes: unable to write bytes to temp file');
		}
		try {
			return self::createFromUpload($tmp, ($filename !== null && $filename !== '') ? $filename : 'attachment', $content_type, $owner_id, $restrictions, false);
		} finally {
			if (is_file($tmp)) {
				@unlink($tmp);
			}
		}
	}

	/**
	 * A collision-free file name (URL identity): a random token inserted before
	 * the extension, sanitized, and checked unique among active fil_name rows and
	 * stored blob names. Used for both fil_name and — via staging — a fresh
	 * blob's fbb_stored_name.
	 */
	/**
	 * Create a logical File that references an already-stored blob, without
	 * ingesting any bytes — the dedup short-circuit (Drive upload_init matches a
	 * file's sha256 to an existing blob). The blob is retained (+1 refcount) and
	 * the new file gets its own unique fil_name while sharing the physical bytes.
	 * Returns the saved File, or FALSE if the blob was reclaimed out from under us
	 * (the caller then falls back to a real ingest).
	 *
	 * @param FileBlob $blob          the existing blob to reference
	 * @param string   $display_name  user-facing name (fil_title + fil_name seed)
	 * @param string   $mime          fallback MIME (the blob's own type wins)
	 * @param int      $owner_id
	 * @param array    $restrictions  visibility columns (e.g. ['fil_private'=>true])
	 * @return File|false
	 */
	public static function createFromExistingBlob(FileBlob $blob, $display_name, $mime, $owner_id, array $restrictions = array()) {
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		if (!$blob->key || !FileBlob::retain($blob->key, $blob)) {
			return false;
		}
		// The reference is taken before the row that will hold it exists, so every
		// way out of here from this point has to give it back. The insert can fail
		// for an ordinary reason -- two uploads racing for one name, where the
		// partial unique index refuses the loser -- and a caller that turns that
		// into a polite 'name taken' would otherwise leave the count one too high
		// forever. Bytes with a reference nothing holds are never reclaimed, keep
		// counting against the owner's quota, and cannot be reached by anyone.
		try {
			$name = self::_mint_unique_name($display_name);
			$file = new File(NULL);
			$file->set('fil_name', $name);
			$file->set('fil_title', mb_substr((string)($display_name !== '' ? $display_name : 'file'), 0, 255));
			$file->set('fil_type', $blob->get('fbb_mime_type') ?: $mime);
			$file->set('fil_usr_user_id', (int)$owner_id);
			$file->set('fil_fbb_file_blob_id', (int)$blob->key);
			foreach ($restrictions as $col => $val) {
				$file->set($col, $val);
			}
			$file->save();
			$file->load();
		} catch (Throwable $e) {
			FileBlob::release($blob->key);
			throw $e;
		}
		if (!$file->key) {
			// A save that reported nothing rather than throwing still leaves no row
			// to hold the reference.
			FileBlob::release($blob->key);
			return false;
		}
		$file->announce_upload();
		return $file;
	}

	/**
	 * The extensions a stored name may end in: data no server executes. Every
	 * other extension (php, php1, phtml, inc, cgi, exe, js, html and whatever
	 * comes next) is kept as a word and the name ends in .bin. An allowlist in
	 * code, so a new executable shape is inert by default rather than by
	 * someone remembering to list it, and no setting can widen it: the
	 * allowed_upload_extensions setting says what a member may attach
	 * (member_upload_allowed()), never what a file is called on disk.
	 *
	 * xml is not here: a browser opens an XML file that declares the XHTML
	 * namespace as a page, script and all, so a web server that hands the file
	 * over by its extension would run it. svg is, because a page's <img> draws
	 * one only when it is served as image/svg+xml; every path that serves one
	 * sends it as a download (RouteHelper::uploadedFileHeaders(), is_inline_safe_type()).
	 */
	const INERT_EXTENSIONS = array('gif', 'jpeg', 'jpg', 'png', 'avif', 'webp', 'pdf', 'xls', 'doc', 'xlsx', 'docx',
		'mp3', 'mp4', 'm4a',
		'txt', 'csv', 'tsv', 'md', 'json', 'ics', 'vcf', 'eml', 'msg', 'rtf', 'odt', 'ods',
		'odp', 'ppt', 'pptx', 'pages', 'numbers', 'key', 'epub', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'tar',
		'heic', 'heif', 'tif', 'tiff', 'bmp', 'ico', 'svg', 'mov', 'm4v', 'webm', 'mkv', 'avi', 'wav', 'ogg', 'flac',
		'aac', 'opus', 'jpe', 'bin');

	/** Whether a stored name may end in this (already sanitized, lowercase) extension. */
	public static function stored_extension_allowed(string $ext): bool {
		return $ext !== '' && preg_match('/^[a-z0-9]{1,10}$/', $ext) === 1
			&& in_array($ext, self::INERT_EXTENSIONS, true);
	}

	/** The extensions a member may attach with a member tool (the allowed_upload_extensions setting). */
	public static function member_upload_extensions(): array {
		$listed = explode(',', strtolower((string)Globalvars::get_instance()->get_setting('allowed_upload_extensions')));
		return array_values(array_filter(array_map('trim', $listed), 'strlen'));
	}

	/**
	 * May a member attach a file of this name with a member tool (a message, a
	 * forum post, a board card)? Only a name whose extension the site lists.
	 * A policy for those tools, not a safety rule: Drive, mail and an admin's
	 * upload take any file, and every stored file is inert whatever it is.
	 */
	public static function member_upload_allowed(string $name): bool {
		$ext = strtolower((string)pathinfo(trim($name), PATHINFO_EXTENSION));
		return $ext !== '' && in_array($ext, self::member_upload_extensions(), true);
	}

	private static function _mint_unique_name($display_name) {
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		$base = ($display_name !== null && $display_name !== '') ? (string)$display_name : 'attachment';
		// Sanitize FIRST, then split: a character stripped after the check
		// (run.php!, run.ph\0p, a zero-width space) would otherwise turn an
		// extension the check never saw into .php.
		$base = str_replace(' ', '_', $base);
		$base = preg_replace('/[^A-Za-z0-9\.\-\_]/', '', $base);
		$base = preg_replace('/_+/', '_', $base);
		$dotpos = strrpos($base, '.');
		$stem = $dotpos === false ? $base : substr($base, 0, $dotpos);
		$ext = $dotpos === false ? '' : strtolower(substr($base, $dotpos + 1));
		// One extension only: an inner dot becomes an underscore, so a name
		// like a.php.jpg cannot meet a handler that matches any of a file's
		// extensions.
		$stem = str_replace('.', '_', $stem);
		if (!self::stored_extension_allowed($ext)) {
			$stem .= ($ext === '' ? '' : '_' . $ext);
			$ext = 'bin';
		}
		$stem = trim(preg_replace('/_+/', '_', $stem));
		$base = ($stem === '' || $stem === '_' ? 'file' : $stem) . '.' . $ext;
		for ($i = 0; $i < 12; $i++) {
			$rand = '_' . LibraryFunctions::random_string(8) . '.';
			$dotpos = strrpos($base, '.');
			$name = substr($base, 0, $dotpos) . $rand . substr($base, $dotpos + 1);
			$name = str_replace(' ', '_', $name);
			$name = preg_replace('/[^A-Za-z0-9\.\-\_]/', '', $name);
			$name = preg_replace('/_+/', '_', $name);
			if (!self::get_by_name($name) && !FileBlob::stored_name_exists($name)) {
				return $name;
			}
		}
		return preg_replace('/[^A-Za-z0-9\.\-\_]/', '', LibraryFunctions::random_string(24)) . '.bin';
	}

	/**
	 * Return this file's raw bytes, resolving local disk or cloud storage. For
	 * server-side consumers that need the content directly (attachment
	 * download/forward, AI triage) rather than a URL. Returns null when the bytes
	 * cannot be read (missing on disk, cloud outage, unconfigured driver). This
	 * does NOT authorize — a caller serving to a user gates with is_viewable()
	 * first.
	 *
	 * @param string $size_key 'original' or an ImageSizeRegistry variant key
	 * @return string|null
	 */
	function read_bytes($size_key = 'original') {
		if (self::remote() !== null) {
			if ($size_key !== 'original') {
				throw new FileException('A sandboxed plugin reads a file\'s original only; its sizes are made and served by the site.');
			}
			return $this->key ? self::$remote->readBytes((int)$this->key) : null;
		}
		$blob = $this->_blob();
		return $blob ? $blob->read_bytes($size_key) : null;
	}

	/**
	 * This file's original as whoever may read it sees it: a sealed file's bytes
	 * opened by what opens its source (the hooks serve_from_path() serves
	 * through), inside its owner's unlock window; any other file's as stored.
	 * The whole file is held in memory, so the caller bounds the size first
	 * (plain_size_bytes()).
	 *
	 * Null when the bytes cannot be read, when what is stored is not the length
	 * recorded for it, when who opens the source is not known right now, and
	 * for a Fortress file, which only its owner's browser opens.
	 *
	 * This does NOT authorize — the caller gates with is_viewable() first.
	 *
	 * @throws VaultLockedException when it is sealed and the window is closed
	 */
	function read_plain_bytes(): ?string {
		VaultUnlock::loadConsumerBootstraps(); // core's decrypt hooks (Drive) register lazily, at first use
		$source = $this->get('fil_source');
		if ($this->is_encrypted() || self::source_hook_unknown($source)) {
			return null;
		}
		$stored = $this->read_bytes();
		$blob = $this->_blob();
		if ($stored === null || !$blob) {
			return null;
		}
		if ((string)$blob->get('fbb_sha256') !== '' && strlen($stored) !== (int)$blob->get('fbb_size_bytes')) {
			error_log('File::read_plain_bytes: file ' . intval($this->key) . ' refused: its stored original is '
				. strlen($stored) . ' bytes where ' . (int)$blob->get('fbb_size_bytes') . ' are recorded.');
			return null;
		}
		$streamer = $this->resolve_streaming_decryptor('original');
		if ($streamer === null) {
			$decryptor = self::resolve_decrypt_hook($source);
			return $decryptor ? call_user_func($decryptor, $stored, $this) : $stored;
		}
		// A streaming opener reads from a path. What is written there is the
		// stored ciphertext; the plaintext stays in memory.
		$path = tempnam(sys_get_temp_dir(), 'fil_sealed_');
		if ($path === false) {
			return null;
		}
		try {
			if (file_put_contents($path, $stored) !== strlen($stored)) {
				return null;
			}
			unset($stored);
			$streamer->prepare($path);
			$streamer->plainSize($path); // refuses a container cut short
			$plain = '';
			$streamer->stream($path, function ($piece) use (&$plain) { $plain .= $piece; });
			return $plain;
		} finally {
			@unlink($path);
		}
	}

	/**
	 * Replace this file's stored bytes in place — for a consumer that rewrites one
	 * file's content (sealing/unsealing a protected attachment's ciphertext). The
	 * new bytes become private to THIS file: if dedup gave the underlying blob more
	 * than one reference, it is first copy-on-write split into a fresh
	 * single-reference blob and this file repointed, so siblings — and any future
	 * identical upload that deduped onto the shared original — are never touched.
	 * The write itself (hash-clear, size update, stale-variant drop) is delegated
	 * to the now-exclusive blob.
	 *
	 * @param string $new_bytes replacement content
	 * @return bool whether the bytes were written
	 */
	function replace_bytes($new_bytes) {
		return $this->_replace_bytes_with(function ($blob) use ($new_bytes) {
			return $blob->overwriteBytes($new_bytes);
		}, function ($path) use ($new_bytes) {
			return @file_put_contents($path, $new_bytes) !== false;
		});
	}

	/**
	 * Finish a rewrite that stopped after its bytes and before their length:
	 * $bytes, which the caller has just read and knows for the new ones, give the
	 * record their length. Bytes of another length than the recorded one are read
	 * as a file cut short, and refused.
	 *
	 * @return bool false when the record could not be brought in line
	 */
	function settle_bytes($bytes) {
		return $this->size_bytes() === strlen($bytes) || $this->replace_bytes($bytes);
	}

	/**
	 * The body of replace_bytes(): split a shared blob before mutating it, then
	 * let the caller write. $write receives the now-exclusive blob; $write_direct
	 * handles the legacy blob-less row that owns its bytes 1:1.
	 *
	 * The head is read from the row, never from this copy. A split is repointed
	 * through commit_head(), so a head that moved since it was read keeps what it
	 * holds: the copy goes back and the split is made again from the head as it
	 * stands. The write itself runs outside any hold. The files these callers
	 * rewrite (mail and chat attachments) take no saves of their own.
	 */
	private function _replace_bytes_with(callable $write, callable $write_direct) {
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		for ($attempt = 0; $attempt < 3; $attempt++) {
			$blob_id = $this->_stored_head_blob_id();
			if (!$blob_id) {
				// Legacy blob-less row owns its bytes 1:1 — write straight through.
				$path = $this->get_filesystem_path('original');
				return ($path !== '' && $path !== null && $write_direct($path));
			}
			// Load fresh (not the memoized copy) so the reference count is current.
			$blob = new FileBlob($blob_id, true);
			if (!$blob->key) {
				return false;
			}
			if ((int)$blob->get('fbb_reference_count') > 1) {
				// Shared bytes: split off a private copy before mutating, so no sibling
				// or future dedup candidate sees this file's rewritten content.
				$copy = $blob->splitCopy($blob->is_private_bool());
				if (!$this->commit_head($blob_id, $copy)) {
					continue; // the head moved: commit_head gave the copy back
				}
				$blob = $copy;
			}
			$this->set_as_stored('fil_fbb_file_blob_id', (int)$blob->key);
			$this->_blob_cache = $blob;
			$this->_blob_cache_id = (int)$blob->key;
			return $write($blob);
		}
		throw new FileException('File ' . (int)$this->key . ' kept changing while its bytes were being replaced.');
	}

	/** The file's head blob as the row holds it now, not as this copy was loaded. */
	private function _stored_head_blob_id() {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT fil_fbb_file_blob_id FROM fil_files WHERE fil_file_id = ?');
		$q->execute(array((int)$this->key));
		$id = $q->fetchColumn();
		return ($id === false) ? (int)$this->get('fil_fbb_file_blob_id') : (int)$id;
	}

	/**
	 * Point this file at $new_blob in place of $from_blob_id, the head the caller
	 * read before it made the new bytes. Under the file's row hold, in one
	 * transaction: the head, and each column named in $expect, are read again;
	 * when any is not what the caller read, nothing is written and false comes
	 * back. Otherwise the head moves to $new_blob, $write runs (the columns that
	 * describe the new bytes, so they and the head commit together), and the
	 * old head's reference is released. $write may return the ids of other
	 * blobs whose references it took away (a level change repointing old
	 * versions): they are released with the old head, all in ascending id
	 * order, so two writers releasing blobs they share never deadlock.
	 *
	 * $new_blob already counts the reference the head is about to hold. Whatever
	 * the answer, it is taken care of here: held by the head, or given back on
	 * false and on a throw. With no $new_blob only the check and $write run,
	 * under the hold (a resumed level change finishing its row).
	 *
	 * The bytes are made before this and outside it, so a save of the file never
	 * waits for them, and a process killed at any point leaves the file wholly as
	 * it was or wholly as it is now.
	 *
	 * @param array $expect column => value as the caller read it (compared as text)
	 * @return bool whether the head moved to $new_blob (or, with none, $write ran)
	 */
	function commit_head(int $from_blob_id, ?FileBlob $new_blob, array $expect = array(), ?callable $write = null) {
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		foreach (array_keys($expect) as $col) {
			if (!array_key_exists($col, static::$field_specifications)) {
				throw new FileException('commit_head(): ' . $col . ' is not a column of fil_files.');
			}
		}
		$file_id = (int)$this->key;
		// A row with no blob record keeps its bytes under its own name, and nothing
		// counts them: once the head is a blob they go, or a raise would leave them
		// readable beside the sealed ones.
		$unrecorded = ($new_blob !== null && $from_blob_id === 0) ? $this->get_filesystem_path('original') : '';
		try {
			$done = DbConnector::transaction(function ($dblink) use ($file_id, $from_blob_id, $new_blob, $expect, $write) {
				$cols = array_merge(array('fil_fbb_file_blob_id'), array_keys($expect));
				$q = $dblink->prepare('SELECT ' . implode(', ', $cols) . ' FROM fil_files WHERE fil_file_id = ? FOR UPDATE');
				$q->execute(array($file_id));
				$row = $q->fetch(PDO::FETCH_ASSOC);
				if (!$row || (int)$row['fil_fbb_file_blob_id'] !== $from_blob_id) {
					return false;
				}
				foreach ($expect as $col => $value) {
					if ((string)$row[$col] !== (string)$value) {
						return false;
					}
				}
				if ($new_blob !== null) {
					$dblink->prepare('UPDATE fil_files SET fil_fbb_file_blob_id = ? WHERE fil_file_id = ?')
						->execute(array((int)$new_blob->key, $file_id));
				}
				$released = ($write !== null) ? $write() : null;
				$released = is_array($released) ? array_map('intval', $released) : array();
				if ($new_blob !== null && $from_blob_id > 0) {
					$released[] = $from_blob_id;
				}
				sort($released);
				foreach ($released as $blob_id) {
					FileBlob::release($blob_id);
				}
				return true;
			});
		} catch (Throwable $e) {
			try {
				if ($new_blob !== null) {
					FileBlob::release($new_blob->key);
				}
				FileBlob::flushDeferredReclaims();
			} catch (Throwable $kept) {
				// A caller's own transaction that broke here, or a lost link, takes no
				// more writes: the caller hears what failed first.
				error_log('File: blob ' . (int)$new_blob->key . ', made for file ' . $file_id . ', could not be given back: ' . $kept->getMessage());
			}
			throw $e;
		}
		if (!$done && $new_blob !== null) {
			FileBlob::release($new_blob->key);
		}
		FileBlob::flushDeferredReclaims();
		FortressAnchorRows::afterCommit();
		if ($done && $new_blob !== null) {
			$this->set_as_stored('fil_fbb_file_blob_id', (int)$new_blob->key);
			$this->_blob_cache = $new_blob;
			$this->_blob_cache_id = (int)$new_blob->key;
			if ($unrecorded !== '' && is_file($unrecorded) && !FileBlob::stored_name_exists(basename($unrecorded))) {
				@unlink($unrecorded);
			}
		}
		return $done;
	}

	/** @var FileBlob|null Memoized blob for this file's physical bytes. */
	private $_blob_cache = null;
	private $_blob_cache_id = null;

	/**
	 * The FileBlob holding this file's physical bytes, or null when the file has
	 * no blob (a not-yet-backfilled legacy row). Memoized. Physical operations
	 * (paths, reads, resize, offload, deletion) delegate here — File owns only
	 * identity, ownership and visibility.
	 */
	function _blob() {
		$id = $this->get('fil_fbb_file_blob_id');
		if (!$id) {
			return null;
		}
		if ($this->_blob_cache !== null && $this->_blob_cache_id === (int)$id) {
			return $this->_blob_cache;
		}
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		$blob = new FileBlob((int)$id, true);
		$this->_blob_cache = $blob;
		$this->_blob_cache_id = (int)$id;
		return $blob;
	}

	/**
	 * Read the stored-bytes rows of a whole list of files in one query, so a
	 * listing that asks each file for its size or path does not read one row
	 * per file. Files with no blob are left as they are.
	 *
	 * @param iterable $files File objects (a MultiFile or an array of them)
	 */
	public static function prime_blobs($files): void {
		$wanted = array();
		foreach ($files as $file) {
			$id = (int)$file->get('fil_fbb_file_blob_id');
			if ($id && !($file->_blob_cache !== null && $file->_blob_cache_id === $id)) {
				$wanted[$id][] = $file;
			}
		}
		if (!$wanted) {
			return;
		}
		foreach (new MultiFileBlob(array('fbb_file_blob_id' => array_keys($wanted))) as $blob) {
			foreach ($wanted[(int)$blob->key] ?? array() as $file) {
				$file->_blob_cache = $blob;
				$file->_blob_cache_id = (int)$blob->key;
			}
		}
	}

	/**
	 * Size of this file's bytes, in bytes.
	 *
	 * There is no fil_size column — the byte count belongs to the BLOB, because
	 * several files can share one set of bytes through dedup and only the blob
	 * knows how big they are. Reading `fil_size` off a File silently yields
	 * nothing, so anything showing a size to a user should come through here.
	 *
	 * Returns 0 for a blob-less row rather than guessing from the filesystem.
	 */
	function size_bytes(): int {
		$blob = $this->_blob();
		return $blob ? (int)$blob->get('fbb_size_bytes') : 0;
	}

	/**
	 * Are this file's bytes anywhere to serve? A record can outlive its bytes —
	 * a site copied with its database but not its files, a legacy row never
	 * given a blob — and then every link to it is a 404. A cloud blob counts as
	 * present (its store holds it; asking the bucket per call would cost a round
	 * trip); a local one, or a blob-less row, is present when its original is on
	 * disk. One stat, cheap enough for a listing.
	 */
	function bytes_present(): bool {
		if ($this->storage_driver() === 'cloud') {
			return true;
		}
		$path = $this->get_filesystem_path('original');
		return $path !== '' && $path !== null && is_file($path);
	}

	/**
	 * This file's storage driver ('local' | 'cloud'), read from its blob. Null
	 * when the file has no blob. The serving path and cloud-aware consumers
	 * branch on this instead of a former fil_files column.
	 */
	function storage_driver() {
		$blob = $this->_blob();
		return $blob ? $blob->get('fbb_storage_driver') : null;
	}

	function get_name() {
		if($this->get('fil_title')){
			return $this->get('fil_title');
		}
		else{
			return $this->get('fil_name');
		}
	}
	
	/**
	 * Is this a raster image the platform decodes and resizes (GD)? Keyed to
	 * the same allowlist as inline serving — never "starts with image/",
	 * because image/svg+xml is an image type GD cannot decode and the browser
	 * must not render inline. SVG and other exotic image/* types are plain
	 * files here: no size variants, no thumbnail. If resizable-set and
	 * inline-safe-set ever need to diverge, split the constant then.
	 */
	function is_image(){
		if ($this->is_encrypted() || $this->is_sealed()) {
			// Ciphertext on disk is never a server-decodable image. A sealed file
			// answers false for the same reason its bytes are sealed, even though
			// fil_type names a real image type — the resize pipeline reads the
			// stored bytes, and those are a container. Its thumbnail is made once
			// at upload, from the plaintext, and stored sealed.
			return false;
		}
		return self::is_inline_safe_type($this->get('fil_type'));
	}

	/** @var bool whether this copy was handed another level or key wrapping since it was loaded (level_moved()) */
	private $_level_moved = false;

	function load() {
		$this->_level_moved = false;
		return parent::load();
	}

	function set_as_stored($key, $value) {
		if (($key === 'fil_protection_level' || $key === 'fil_sealed_key')
				&& (string)$value !== (string)($this->data->$key ?? '')) {
			$this->_level_moved = true;
		}
		parent::set_as_stored($key, $value);
	}

	/**
	 * Whether this copy holds another level or key wrapping than it was loaded
	 * with. Asking a copy its level can hand it the row's current values
	 * (FortressAnchorRows::verifyModel() refreshes a copy that no longer
	 * checks). Bytes a caller made from it may be for the values before that or
	 * for those after, and nothing says which, so none are saved from it
	 * (FileVersion's level_changing refusal, card 439). load() starts it again.
	 */
	function level_moved(): bool {
		return $this->_level_moved;
	}

	/** This file's protection level, normalized (see ProtectionLevel). */
	function protection_level(){
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		// A Fortress file's row must be what the server sealed (log-only until FortressAnchor::ENFORCE).
		FortressAnchorRows::verifyModel('file', $this);
		return ProtectionLevel::normalize($this->get('fil_protection_level'));
	}

	/**
	 * Is this file client-side end-to-end encrypted — the Fortress level
	 * (docs/drive_encryption.md)? The stored bytes are ciphertext the server
	 * never interprets, so this stays the skip-list gate for every
	 * content-understanding feature (thumbnails, previews, search, AI, photo
	 * eligibility, office editing).
	 *
	 * A Private file is NOT encrypted in this sense: the server holds its key
	 * wrapping and can open the bytes inside the owner's window, which is what
	 * lets those same features work there. Ask is_sealed() for that one.
	 */
	function is_encrypted(){
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		return $this->protection_level() === ProtectionLevel::FORTRESS;
	}

	/**
	 * Is this file sealed under server custody — the Private level? The bytes on
	 * disk are a SealedFileContainer; every read goes through the streaming
	 * decrypt path and needs the owner's unlock window open.
	 */
	function is_sealed(){
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		return $this->protection_level() === ProtectionLevel::PRIVATE_;
	}

	/**
	 * The size the member is shown: plaintext bytes. Sealed files record it at
	 * seal time because the blob measures ciphertext; everything else is its
	 * blob size unchanged.
	 */
	function plain_size_bytes(): int {
		if ($this->is_sealed()) {
			$recorded = $this->get('fil_plain_size_bytes');
			if ($recorded !== null && $recorded !== '') {
				return (int)$recorded;
			}
		}
		return $this->size_bytes();
	}

	/**
	 * Is this MIME type safe to render inline in a browser? True only for the
	 * raster image allowlist (INLINE_SAFE_TYPES). Any other type — SVG, HTML,
	 * PDF, office docs, unknown — must be served as a download. The decision is
	 * an allowlist, not "starts with image/", because image/svg+xml is a
	 * script-bearing image. Tolerates a trailing ";charset=" parameter.
	 *
	 * @param string $mime
	 * @return bool
	 */
	/**
	 * The icon that stands in for this file when its own bytes can't be shown —
	 * no thumbnail was ever made, the variant can't be produced (a cloud blob),
	 * or the file isn't an image at all.
	 *
	 * One place decides what a file type looks like, so a listing, a picker and
	 * a detail page can't drift into three different answers. Keyed on the MIME
	 * type first (set from the bytes at ingestion, so it's trustworthy) and only
	 * then on the filename, which is the caller's word for it.
	 *
	 * @return string URL of an 80px icon asset
	 */
	public function type_icon_url() {
		$mime = strtolower(trim((string)$this->get('fil_type')));
		$semi = strpos($mime, ';');
		if ($semi !== false) {
			$mime = trim(substr($mime, 0, $semi));
		}
		$name = strtolower((string)$this->get('fil_name'));

		if ($mime === 'application/pdf' || substr($name, -4) === '.pdf') {
			return '/assets/images/pdf_icon_80px.png';
		}
		if ($mime === 'application/msword'
			|| strpos($mime, 'wordprocessingml.document') !== false
			|| substr($name, -4) === '.doc' || substr($name, -5) === '.docx') {
			return '/assets/images/microsoft_word_icon_80px.png';
		}
		if ($mime === 'application/vnd.ms-excel'
			|| strpos($mime, 'spreadsheetml.sheet') !== false
			|| substr($name, -4) === '.xls' || substr($name, -5) === '.xlsx') {
			return '/assets/images/excel_icon_80px.png';
		}
		if (strpos($mime, 'image/') === 0) {
			// An image we can't show a thumbnail of — say "image", not "file".
			return '/assets/images/image_icon_80px.svg';
		}
		return '/assets/images/file_icon_80px.svg';
	}

	/**
	 * Thumbnail markup for a listing: the real thumbnail when there is one to
	 * ask for, otherwise this file's type icon — and the icon again if the
	 * thumbnail turns out not to load.
	 *
	 * The fallback has to be client-side because "is there a variant" is not a
	 * question the server can answer cheaply for every row: on a cloud blob it
	 * would be a HEAD per image per page. assets/js/file-thumb.js swaps in
	 * data-thumb-fallback on error, so a missing size degrades to an icon
	 * instead of a broken-image glyph, whatever the reason for the miss.
	 *
	 * @param string $size_key Registered ImageSizeRegistry size
	 * @param string $css_class Optional class for the <img>
	 * @return string HTML
	 */
	public function thumbnail_html($size_key = 'avatar', $css_class = '') {
		$icon  = htmlspecialchars($this->type_icon_url());
		$class = $css_class !== '' ? ' class="' . htmlspecialchars($css_class) . '"' : '';

		if (!$this->is_image() || !$this->bytes_present()) {
			// Carries jy-thumb-icon from the start: it is already the icon, and
			// an icon should look the same however it got on the page.
			$icon_class = trim($css_class . ' jy-thumb-icon');
			return '<img loading="lazy" src="' . $icon . '" alt=""'
				. ' class="' . htmlspecialchars($icon_class) . '">';
		}
		return '<img loading="lazy" src="' . htmlspecialchars($this->get_url($size_key)) . '"'
			. ' data-thumb-fallback="' . $icon . '" alt=""' . $class . '>';
	}

	public static function is_inline_safe_type($mime) {
		$mime = strtolower(trim((string)$mime));
		$semi = strpos($mime, ';');
		if ($semi !== false) {
			$mime = trim(substr($mime, 0, $semi));
		}
		return in_array($mime, self::INLINE_SAFE_TYPES, true);
	}

	/**
	 * The Content-Type stored bytes go out with. A page's script policy lets
	 * anything on this site's own address run, and neither nosniff nor a
	 * download disposition stops a script tag, so a file whose type is a
	 * script's (the browsers' own closed list) goes out as unnamed bytes, and
	 * so does a type that is not one plain word/word: a browser reads the last
	 * of "text/plain,text/javascript". Every other type goes as stored.
	 */
	public static function served_type($stored): string {
		$type = strtolower(trim(explode(';', (string)$stored, 2)[0]));
		if (!preg_match('#^[a-z0-9.+_-]+/[a-z0-9.+_-]+$#D', $type) || preg_match('#^(application|text)/(x-)?(java|ecma|live|j)script#', $type)) {
			return 'application/octet-stream';
		}
		return $type;
	}

	/**
	 * Stream this file's bytes to the browser with the headers every
	 * uploaded-file response must carry: the stored (magic-byte-detected)
	 * Content-Type (served_type(): never a script's), X-Content-Type-Options:
	 * nosniff, and inline rendering only for INLINE_SAFE_TYPES — everything else (SVG, HTML, PDF, office,
	 * unknown) is forced to download. Owning the whole header set here means
	 * a serving branch cannot half-apply the policy. The one uploaded-bytes
	 * path that doesn't come through here is RouteHelper's pre-boot fast
	 * serve for public files, which cannot load this model and carries its
	 * own conservative backstop (see RouteHelper::serveStaticFile).
	 *
	 * This does NOT authorize — the caller gates (is_viewable(), signed URL)
	 * before serving.
	 *
	 * @param string $path          on-disk bytes to stream: a local file, or a
	 *                              downloaded tmp copy of a cloud object (the
	 *                              caller still unlinks its tmp file)
	 * @param string $cache_control Cache-Control header value — the caller's
	 *                              only serving decision ('private, no-store'
	 *                              for gated/signed streams; 'public,
	 *                              max-age=...' for public bytes)
	 */
	/** @var array<string,callable> fil_source => decryptor(string $ciphertext, File $file): string
	 *  Sealed Vault decrypt hooks registered in code (docs/sealed_vault.md). A
	 *  plugin lists its own in plugin.json (contracts.file_decrypt). */
	private static $decrypt_hooks = array();

	/**
	 * Register the decryptor for a fil_source tag in code (core, or a test; one
	 * registered here stands in for a declared one). A plugin lists its
	 * decryptor in plugin.json: contracts.file_decrypt, a `source` it declares
	 * under contracts file_source and a public static method of this signature. The
	 * decryptor reads the in-window vault secret key itself
	 * (VaultUnlock::secretKey()) and throws VaultLockedException when the
	 * vault is locked - serve_from_path() turns that into a generic 423
	 * response, never a raw error.
	 */
	public static function registerDecryptHook(string $source, callable $decryptor): void {
		self::$decrypt_hooks[$source] = $decryptor;
	}

	private static function resolve_decrypt_hook($source) {
		if ($source === null || $source === '') {
			return null;
		}
		return self::$decrypt_hooks[$source] ?? (VaultDeclaredHooks::get()['decrypt'][$source] ?? null);
	}

	/** The streaming opener for a tag: one registered in code, else the declared one. */
	private static function resolve_streaming_hook($source) {
		if ($source === null || $source === '') {
			return null;
		}
		return self::$streaming_decrypt_hooks[$source] ?? (VaultDeclaredHooks::get()['stream'][$source] ?? null);
	}

	/**
	 * Is who opens this tag's files unknown right now (the declared hooks could
	 * not be read, or the plugin that owns the tag lists a hook that was not
	 * read)? Its stored bytes may be ciphertext: they are never served as they
	 * are, and a listing treats the tag as one a hook opens. A tag with a hook
	 * registered in code is known.
	 */
	private static function source_hook_unknown($source): bool {
		if ($source === null || $source === '' || isset(self::$decrypt_hooks[$source]) || isset(self::$streaming_decrypt_hooks[$source])) {
			return false;
		}
		return VaultDeclaredHooks::sourceBlocked($source);
	}

	/** @var array<string,callable> fil_source => opener(File): ?FileStreamingDecryptor */
	private static $streaming_decrypt_hooks = array();

	/**
	 * Register a STREAMING decryptor for a fil_source tag in code — the shape for
	 * sealed content that can be opened a piece at a time. A plugin lists its
	 * opener in plugin.json (contracts.file_decrypt_stream), same signature.
	 *
	 * The whole-bytes hook (registerDecryptHook) reads the entire ciphertext into
	 * memory, so a file served through it can answer no range honestly and
	 * advertises none. A streaming consumer hands back an object that can open an
	 * arbitrary span, which is what lets a sealed video seek and a sealed download
	 * resume. A source may register either shape; the streaming one wins when both
	 * are present.
	 *
	 * The opener runs per request and may return null, meaning "this particular
	 * file is not sealed — stream it unchanged". It must NOT need the vault: the
	 * decryptor's prepare() is where the unlock window is required, so that a
	 * locked vault becomes a 423 before any header is sent.
	 *
	 * The opener is handed the size key being served ('original' or an image
	 * variant), because a consumer's integrity checks differ between the two: a
	 * file's row records the plaintext size of its ORIGINAL and knows nothing
	 * about a variant's. A caller that cannot say passes null, and a consumer
	 * must treat that as "unknown", never as "original".
	 */
	public static function registerStreamingDecryptHook(string $source, callable $opener): void {
		self::$streaming_decrypt_hooks[$source] = $opener;
	}

	/**
	 * Are this source's bytes opened by the SERVER at serve time — does a
	 * consumer hold a decrypt hook (either shape) for the tag? A listing that
	 * shows such a file must not promise a thumbnail (a variant made from the
	 * stored bytes would be resized ciphertext) and should expect a 423 when the
	 * owner's window is shut. A tag whose hook could not be read answers yes:
	 * its bytes may be ciphertext.
	 */
	public static function source_opens_through_hook($source): bool {
		if ($source === null || $source === '') {
			return false;
		}
		VaultUnlock::loadConsumerBootstraps();   // core's hooks (Drive) register on the lazy load
		return self::resolve_decrypt_hook($source) !== null || self::resolve_streaming_hook($source) !== null
			|| self::source_hook_unknown($source);
	}

	private function resolve_streaming_decryptor($size_key = null) {
		$opener = self::resolve_streaming_hook($this->get('fil_source'));
		if ($opener === null) {
			return null;
		}
		$decryptor = call_user_func($opener, $this, $size_key);
		return ($decryptor instanceof FileStreamingDecryptor) ? $decryptor : null;
	}

	/**
	 * Parse a Range request header against a known object size.
	 *
	 * Single ranges only. A multi-range request, an unparseable header, or a
	 * unit we do not speak all come back as "no range": RFC 7233 lets a server
	 * ignore a Range it cannot honor, and serving the whole thing is always a
	 * correct answer. Only a syntactically valid range that falls outside the
	 * object is a refusal, because that one is the client being wrong about the
	 * file rather than asking for something we chose not to do.
	 *
	 * @param string|null $header the raw Range header value
	 * @param int         $total  the full object size in bytes
	 * @return array{start:int,end:int}|null|false range, null to ignore, false = unsatisfiable (416)
	 */
	public static function parse_range_header($header, $total) {
		return ByteRange::parse($header, $total);
	}

	/**
	 * Stream a file's bytes with the serve-back headers this File owns.
	 *
	 * @param string     $path          bytes to serve
	 * @param string     $cache_control Cache-Control header value
	 * @param array|null $range_info    when the caller has ALREADY resolved a
	 *        range and $path holds only that slice (the cloud path asks the
	 *        storage driver for the byte span rather than pulling the whole
	 *        object): ['start' => int, 'end' => int, 'total' => int]. Null means
	 *        $path is the complete object and any Range header is resolved here.
	 */
	function serve_from_path($path, $cache_control, $range_info = null, $size_key = null) {
		VaultUnlock::loadConsumerBootstraps(); // core's decrypt hooks (Drive) register lazily, at first use

		// Who opens this file is not known (a plugin's hook could not be read):
		// the stored bytes may be ciphertext, and are not sent as they are.
		if (self::source_hook_unknown($this->get('fil_source'))) {
			error_log('File::serve_from_path: file ' . intval($this->key) . ' (' . $this->get('fil_source')
				. ') refused: the hook that opens its tag could not be read.');
			http_response_code(503);
			header('Content-Type: text/plain; charset=utf-8');
			header('Retry-After: 60');
			echo 'This file cannot be opened right now. Try again in a minute.';
			return;
		}

		// A whole original whose length is not the recorded one is not this
		// file (S101): cut or emptied in the store, or on a failing disk. An
		// end-to-end reader cannot tell a copy cut after a whole piece from the
		// file, and a plain one would be served short; the sealed reader checks
		// its own (assertContainerIsWhole). Only a blob with a hash is held to
		// its length: a rewrite clears the hash before it writes, so a level
		// change stopped between the new bytes and their length is not refused.
		// A fetched span is only the part asked for. Answered as a server fault
		// (a client waits and asks again, a 404 would read as gone) and without
		// ending the script, so the caller still removes a fetched copy.
		if (($size_key === null || $size_key === 'original') && !is_array($range_info)) {
			$blob = $this->_blob();
			$recorded = ($blob && (string)$blob->get('fbb_sha256') !== '') ? (int)$blob->get('fbb_size_bytes') : 0;
			$actual = @filesize($path);
			if ($recorded > 0 && $actual !== false && (int)$actual !== $recorded) {
				error_log('File::serve_from_path: file ' . intval($this->key) . ' refused: its stored original is '
					. (int)$actual . ' bytes where ' . $recorded . ' are recorded.');
				http_response_code(500);
				header('Content-Type: text/plain; charset=utf-8');
				header('Cache-Control: no-store');
				echo 'What is stored for this file is not the file that was saved, so it is not sent.';
				return;
			}
		}

		// Sealed content that streams gets the whole serve path to itself: it can
		// answer ranges, so it must own Content-Length, 206 and Accept-Ranges
		// rather than have them decided for plaintext bytes it isn't. The size key
		// travels with it so a consumer can tell the original from a variant.
		$streamer = $this->resolve_streaming_decryptor($size_key);
		if ($streamer !== null) {
			$this->_serve_streaming_decrypt($streamer, $path, $cache_control);
			return;
		}

		$bytes = null;
		$decryptor = self::resolve_decrypt_hook($this->get('fil_source'));
		if ($decryptor) {
			$ciphertext = @file_get_contents($path);
			if ($ciphertext === false) {
				require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
				LibraryFunctions::display_404_page();
				return;
			}
			try {
				$bytes = call_user_func($decryptor, $ciphertext, $this);
			} catch (VaultLockedException $e) {
				http_response_code(423);
				header('Content-Type: text/plain; charset=utf-8');
				echo 'This file is locked. Unlock your vault to view it.';
				return;
			}
		}

		$content_type = self::served_type($this->get('fil_type'));
		header('Content-Type: ' . $content_type);
		header('X-Content-Type-Options: nosniff');
		header('Cache-Control: ' . $cache_control);
		header($this->content_disposition($content_type));
		self::leave_output_buffers();
		if ($bytes !== null) {
			// Served through a decrypt hook: the plaintext is produced in memory
			// from the whole ciphertext, so there is nothing to seek into and no
			// honest way to answer a range. No Accept-Ranges is advertised, and a
			// Range header is ignored rather than half-honored.
			header('Content-Length: ' . strlen($bytes));
			echo $bytes;
			return;
		}

		header('Accept-Ranges: bytes');

		// The caller already fetched exactly the requested span.
		if (is_array($range_info)) {
			$start = (int)$range_info['start'];
			$end   = (int)$range_info['end'];
			$total = (int)$range_info['total'];
			http_response_code(206);
			header('Content-Range: bytes ' . $start . '-' . $end . '/' . $total);
			header('Content-Length: ' . ($end - $start + 1));
			readfile($path);
			return;
		}

		$total = @filesize($path);
		$total = ($total === false) ? 0 : (int)$total;
		$range = self::parse_range_header($_SERVER['HTTP_RANGE'] ?? null, $total);

		if ($range === false) {
			http_response_code(416);
			header('Content-Range: bytes */' . $total);
			header('Content-Length: 0');
			return;
		}

		if ($range === null) {
			header('Content-Length: ' . $total);
			readfile($path);
			return;
		}

		$length = $range['end'] - $range['start'] + 1;
		http_response_code(206);
		header('Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $total);
		header('Content-Length: ' . $length);

		$fh = @fopen($path, 'rb');
		if ($fh === false) {
			return;
		}
		fseek($fh, $range['start']);
		$remaining = $length;
		while ($remaining > 0 && !feof($fh)) {
			$chunk = fread($fh, min(262144, $remaining));
			if ($chunk === false || $chunk === '') {
				break;
			}
			echo $chunk;
			$remaining -= strlen($chunk);
		}
		fclose($fh);
	}

	/**
	 * Write the body straight to the response from here on.
	 *
	 * The router buffers what a route handler writes (to catch one that writes
	 * nothing, and for a signed-out GET to keep a copy for the page cache), and
	 * a buffer keeps everything it is given in memory: a file read into it
	 * counts against memory_limit, twice when both buffers are open, so a
	 * download larger than about half the limit died with the request. A file
	 * response is the whole body, so nothing buffered before it belongs in it.
	 */
	private static function leave_output_buffers() {
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
	}

	/**
	 * Serve sealed bytes through a streaming decryptor, with real Range support.
	 *
	 * The order matters: everything that can fail — the unlock window, a corrupt
	 * container, an unsatisfiable range — is resolved BEFORE the first header, so
	 * a failure is a clean 423/416/404 rather than a half-written 200. Once
	 * headers are out, the only remaining work is decrypt-and-echo.
	 */
	/**
	 * The Content-Disposition header a served file carries: saved under the
	 * name the owner sees (a renamed file's title, keeping the stored file's
	 * extension), never the stored name with its uniqueness suffix; inline for
	 * a type safe to show, otherwise a download.
	 */
	private function content_disposition($content_type) {
		$shown = basename(str_replace('\\', '/', (string)$this->get_name()));
		$stored = (string)$this->get('fil_name');
		$stored_ext = pathinfo($stored, PATHINFO_EXTENSION);
		$shown_ext = pathinfo($shown, PATHINFO_EXTENSION);
		// A name minted for an extension not stored as itself keeps it inside
		// the stored name (vault.kdbx is stored vault_kdbx_ab12cd34.bin): the
		// file is still the kind its uploader named, so it saves under that
		// name. A title renamed to another extension gets the stored one.
		$kept_inside = $stored_ext === 'bin' && $shown_ext !== ''
			&& preg_match('/_' . preg_quote(strtolower($shown_ext), '/') . '_[a-z0-9]{1,8}\.bin$/', strtolower($stored)) === 1;
		if ($stored_ext !== '' && strcasecmp($shown_ext, $stored_ext) !== 0 && !$kept_inside) {
			$shown .= '.' . $stored_ext;
		}
		$ascii = preg_replace('/[^A-Za-z0-9 ._()-]/', '_', $shown);
		return 'Content-Disposition: ' . (self::is_inline_safe_type($content_type) ? 'inline' : 'attachment')
			. '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($shown);
	}

	private function _serve_streaming_decrypt(FileStreamingDecryptor $streamer, $path, $cache_control) {
		try {
			$streamer->prepare($path);
			$total = $streamer->plainSize($path);
		} catch (VaultLockedException $e) {
			http_response_code(423);
			header('Content-Type: text/plain; charset=utf-8');
			echo 'This file is locked. Unlock your vault to view it.';
			return;
		} catch (Exception $e) {
			error_log('Sealed serve failed for fil=' . (int)$this->key . ': ' . $e->getMessage());
			require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
			LibraryFunctions::display_404_page();
			return;
		}

		$range = self::parse_range_header($_SERVER['HTTP_RANGE'] ?? null, $total);
		if ($range === false) {
			http_response_code(416);
			header('Accept-Ranges: bytes');
			header('Content-Range: bytes */' . $total);
			header('Content-Length: 0');
			return;
		}

		$content_type = self::served_type($this->get('fil_type'));
		header('Content-Type: ' . $content_type);
		header('X-Content-Type-Options: nosniff');
		header('Cache-Control: ' . $cache_control);
		if (!self::is_inline_safe_type($content_type)) {
			header($this->content_disposition($content_type));
		}
		header('Accept-Ranges: bytes');

		$offset = 0;
		$length = $total;
		if (is_array($range)) {
			$offset = $range['start'];
			$length = $range['end'] - $range['start'] + 1;
			http_response_code(206);
			header('Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $total);
		}
		header('Content-Length: ' . $length);
		self::leave_output_buffers();

		try {
			$streamer->stream($path, function ($piece) { echo $piece; }, $offset, $length);
		} catch (Exception $e) {
			// Headers and probably bytes are already out; there is no status left
			// to send. Log it and stop rather than append an error into the file.
			error_log('Sealed stream aborted for fil=' . (int)$this->key . ': ' . $e->getMessage());
		}
	}

	/**
	 * Detect a file's real MIME type from its bytes, never from the
	 * client-supplied extension or Content-Type (both spoofable).
	 *
	 * Nothing here hands a stranger's bytes to a C library in this process.
	 * The commonest types are told from their leading bytes in plain PHP
	 * (leading_signature()); everything else is asked of libmagic outside the
	 * worker, fenced where the parser jail is installed (MimeSniffer).
	 *
	 * Return contract:
	 *   - A concrete type string when a signature or libmagic recognizes it.
	 *   - `application/octet-stream` when the bytes are recognized by NEITHER,
	 *     or the question could not be asked: the fail-closed "unrecognized
	 *     binary" answer callers should reject on. A real return value, not a
	 *     stand-in for null.
	 *   - `null` ONLY when the path is unreadable (a broken-server condition,
	 *     not a property of the file), so callers may fall back to a
	 *     client-supplied value as a last resort.
	 *
	 * libmagic only matches a signature within a limited window from the start of
	 * the file, so a valid PDF whose header sits past that window comes back as
	 * `application/octet-stream`. When it yields that sentinel, the looser
	 * signature sniff covers the gap before the fail-closed answer is returned.
	 *
	 * @param string $path filesystem path to the stored bytes
	 * @return string|null detected MIME type, or null if the file cannot be read
	 */
	public static function detect_mime_file($path) {
		if (!is_file($path) || !is_readable($path)) {
			return null;
		}
		$head = @file_get_contents($path, false, null, 0, 4096);
		if ($head === false) {
			return null;
		}
		self::$mime_was_unasked = false;
		$known = self::leading_signature($head);
		if ($known !== null) {
			return $known;
		}
		$bytes = @file_get_contents($path, false, null, 0, MimeSniffer::READ_BYTES);
		if ($bytes === false) {
			return null;
		}
		return self::_asked_mime($bytes, $head);
	}

	/**
	 * MIME detection from an in-memory byte string. Same contract as
	 * detect_mime_file(), and never null.
	 *
	 * @param string $bytes
	 * @return string detected MIME type
	 */
	public static function detect_mime_bytes($bytes) {
		$bytes = (string)$bytes;
		$head = substr($bytes, 0, 4096);
		self::$mime_was_unasked = false;
		$known = self::leading_signature($head);
		if ($known !== null) {
			return $known;
		}
		return self::_asked_mime($bytes, $head);
	}

	/**
	 * True when the last detect_mime_file() or detect_mime_bytes() could not
	 * ask anybody (MimeSniffer answered null) and said "unknown bytes" for
	 * want of an answer. A caller that keeps the type reads this to know the
	 * type was never established (FileBlob::createFromPath()).
	 */
	public static $mime_was_unasked = false;

	/** libmagic's answer, asked outside this process, with the looser sniff behind its "unknown". */
	private static function _asked_mime($bytes, $head) {
		$mime = MimeSniffer::sniff($bytes);
		self::$mime_was_unasked = ($mime === null);
		if ($mime === null || $mime === 'application/octet-stream') {
			$sniff = self::sniff_signature($head);
			return $sniff !== null ? $sniff : 'application/octet-stream';
		}
		return $mime;
	}

	/**
	 * The type of a file that begins, at its first byte, with one of the
	 * signatures libmagic itself answers these types for: the five image types
	 * the site shows in place, and PDF. Plain string compares, so the commonest
	 * uploads cost nothing and reach no parser. Stricter than
	 * sniff_signature(): a PDF marker further in is libmagic's to judge.
	 * tests/unit/mime_sniffer_test.php holds the two to the same answers.
	 *
	 * @return string|null the MIME type, or null when no signature leads the file
	 */
	public static function leading_signature($head) {
		$head = (string)$head;
		if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0)        return 'image/png';
		if (strncmp($head, "\xFF\xD8\xFF", 3) === 0)             return 'image/jpeg';
		if (strncmp($head, 'GIF87a', 6) === 0
				|| strncmp($head, 'GIF89a', 6) === 0)            return 'image/gif';
		if (strncmp($head, 'RIFF', 4) === 0
				&& substr($head, 8, 4) === 'WEBP')               return 'image/webp';
		if (substr($head, 4, 4) === 'ftyp') {
			$brand = substr($head, 8, 4);
			if ($brand === 'avif' || $brand === 'avis')          return 'image/avif';
		}
		if (strncmp($head, '%PDF-', 5) === 0)                    return 'application/pdf';
		return null;
	}

	/**
	 * Recognize an accepted binary type from its leading magic bytes, or null when
	 * no signature matches. This is finfo's safety net for its scan-window blind
	 * spot: a signature is read from the same bytes finfo reads, so it never trusts
	 * the client extension/Content-Type. Only types the platform actually accepts
	 * as binary are listed; anything else (SVG, HTML, office) is deliberately NOT
	 * sniffed and stays unrecognized.
	 *
	 * @param string $head the file's leading bytes (a 4 KB prefix is sufficient)
	 * @return string|null the detected MIME, or null if no signature matches
	 */
	private static function sniff_signature($head) {
		$head = (string)$head;
		if ($head === '') return null;
		if (strpos(substr($head, 0, 4096), '%PDF-') !== false) return 'application/pdf';
		if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0)        return 'image/png';
		if (strncmp($head, "\xFF\xD8\xFF", 3) === 0)             return 'image/jpeg';
		if (strncmp($head, 'GIF87a', 6) === 0
				|| strncmp($head, 'GIF89a', 6) === 0)            return 'image/gif';
		if (strncmp($head, 'RIFF', 4) === 0
				&& substr($head, 8, 4) === 'WEBP')               return 'image/webp';
		if (substr($head, 4, 4) === 'ftyp') {
			$brand = substr($head, 8, 4);
			if ($brand === 'avif' || $brand === 'avis')          return 'image/avif';
		}
		return null;
	}

	/**
	 * Determine whether this file should be in the public (fast-serve) directory.
	 * A file is public when it has no permission restrictions and is not deleted.
	 *
	 * @return bool
	 */
	/**
	 * Is this file owner-or-admin private? Interprets the fil_private column
	 * robustly across representations: PDO may hand back a native bool, a pg
	 * 't'/'f' string, and a not-yet-reloaded new row carries the declared string
	 * default 'false' (which is truthy in PHP) — so test membership of the "true"
	 * set rather than raw truthiness. Only genuine true values count as private.
	 */
	private function _is_private() {
		$v = $this->get('fil_private');
		return ($v === true || $v === 't' || $v === 'true' || $v === '1' || $v === 1);
	}

	function is_public() {
		if ($this->get('fil_delete_time')) return false;
		if ($this->_is_private()) return false;
		if (!AccessFields::levelIsOpen($this->get('fil_min_permission'))) return false;
		if ($this->get('fil_grp_group_id')) return false;
		if ($this->get('fil_access_provider')) return false;
		if ($this->get('fil_tier_min_level')) return false;
		return true;
	}

	/**
	 * The full key a size variant of this offloaded file is at, in the store
	 * its blob records — files sharing a blob share its keys. Throws when the
	 * file has no blob or the blob is not offloaded.
	 */
	function remote_key_for($size_key = 'original') {
		$blob = $this->_blob();
		if (!$blob) {
			throw new FileBlobException('File ' . $this->key . ' has no blob, so nothing of it is offloaded.');
		}
		return $blob->remote_key_for($size_key);
	}

	/** The driver for the file store this file's blob is in, or null. */
	function cloud_driver() {
		$blob = $this->_blob();
		return $blob ? $blob->cloud_driver() : null;
	}

	/**
	 * On-disk path for a size variant, resolved through the blob (keyed on
	 * fbb_stored_name). Falls back to fil_name-based lookup for a blob-less row.
	 *
	 * @param string $size_key Size key from ImageSizeRegistry, or 'original'
	 * @return string Filesystem path (may not exist if the bytes are cloud-resident or missing)
	 */
	function get_filesystem_path($size_key = 'original') {
		$blob = $this->_blob();
		if ($blob) {
			return $blob->filesystem_path($size_key);
		}
		// Blob-less (not-yet-backfilled) row: the bytes still live under fil_name.
		// A public legacy file sits in the fast-serve dir, a restricted one in the
		// upload dir — search both (as the pre-blob code did), falling back to the
		// upload dir's expected path.
		$settings = Globalvars::get_instance();
		$filename  = $this->get('fil_name');
		$upload_dir = $settings->get_setting('upload_dir');
		$fast_dir   = dirname($upload_dir) . '/static_files/uploads';
		foreach (array($fast_dir, $upload_dir) as $dir) {
			$path = ($size_key === 'original') ? $dir . '/' . $filename : $dir . '/' . $size_key . '/' . $filename;
			if (file_exists($path)) {
				return $path;
			}
		}
		return ($size_key === 'original') ? $upload_dir . '/' . $filename : $upload_dir . '/' . $size_key . '/' . $filename;
	}

	/**
	 * Maintain the visibility invariant: every file referencing a blob must be in
	 * the same visibility class. Called after save / soft_delete / undelete, i.e.
	 * whenever this file's placement class may have changed.
	 *
	 * When the file's desired class already matches its blob's, nothing to do.
	 * Otherwise, at refcount 1 the blob itself flips (bytes move between the
	 * fast-serve and restricted dirs, or pull home from the wrong bucket); at
	 * refcount > 1 the bytes copy-on-write into a fresh blob in the target class
	 * and this file repoints, decrementing the old blob.
	 *
	 * Soft-delete exception: deleting one of several references does NOT drag the
	 * shared blob private — the deleted file's own URLs are already gated by
	 * is_viewable(), and the siblings keep serving the public bytes.
	 */
	function move_to_correct_directory($depth = 0) {
		if (self::remote() !== null) {
			// The site moves the blob when it carries out the save or the trash.
			return;
		}
		$blob_id = $this->get('fil_fbb_file_blob_id');
		if (!$blob_id) {
			return;
		}
		// Load the blob FRESH (not the memoized copy): a concurrent dedup may have
		// bumped its reference count since this file last read it, and the
		// flip-vs-split decision below hinges on the current count.
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		$blob = new FileBlob((int)$blob_id, true);
		if (!$blob->key) {
			return;
		}
		$this->_blob_cache = $blob;
		$this->_blob_cache_id = (int)$blob_id;

		$desired_private = !$this->is_public();
		$current_private = $blob->is_private_bool();
		if ($desired_private === $current_private) {
			return; // invariant already holds
		}

		$refcount = (int)$blob->get('fbb_reference_count');
		if ($refcount <= 1) {
			if (!$blob->flipVisibility($desired_private)) {
				$this->move_to_correct_directory(); // another file took a reference meanwhile
			}
			return;
		}

		// refcount > 1 and this file is being soft-deleted: the deleted file's own
		// URLs are already gated, and a live public sibling still needs the bytes
		// public — so leave the shared blob alone UNLESS this was the last public
		// referrer. When no live file still needs these bytes world-served, flip the
		// (now all-deleted / none-public) blob private so its bytes leave the
		// Apache-served fast-serve dir instead of staying fetchable by stored name.
		if ($this->get('fil_delete_time')) {
			if ($desired_private && !$current_private
					&& !self::blob_has_public_referrer((int)$blob->key, (int)$this->key)
					&& !$blob->flipVisibility(true)) {
				$this->move_to_correct_directory(); // a reference came or went meanwhile
			}
			return;
		}

		// A live restriction change on a shared blob: copy-on-write split. The
		// copy takes the head's place only while the head is still the blob it
		// was made from (commit_head()); a save that moved the head since keeps
		// its bytes, the copy goes back, and the new head is placed instead.
		$new = $blob->splitCopy($desired_private);
		if (!$this->commit_head((int)$blob->key, $new)) {
			$this->set_as_stored('fil_fbb_file_blob_id', $this->_stored_head_blob_id());
			if ($depth < 3) {
				$this->move_to_correct_directory($depth + 1);
			}
		}
	}

	/**
	 * Does any live (non-deleted) file OTHER than $exclude_file_id reference this
	 * blob and require it public? Used when soft-deleting one of several references
	 * to decide whether the shared public bytes may leave the world-served dir.
	 */
	private static function blob_has_public_referrer($blob_id, $exclude_file_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT fil_file_id FROM fil_files
			 WHERE fil_fbb_file_blob_id = ? AND fil_file_id <> ? AND fil_delete_time IS NULL");
		$q->execute([(int)$blob_id, (int)$exclude_file_id]);
		$ids = $q->fetchAll(PDO::FETCH_COLUMN);
		foreach ($ids as $id) {
			$other = new File((int)$id, true);
			if ($other->key && $other->is_public()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Save the file record, then maintain the blob visibility invariant.
	 *
	 * On first insert of a blob-backed file, fil_type is forced to the blob's
	 * magic-byte-detected type (fbb_mime_type). The sanctioned ingestion path
	 * already sets it, but this closes the defense-in-depth gap for any caller that
	 * builds a File directly and save()s with a spoofable client-supplied fil_type:
	 * the served Content-Type is always the honest detected one, never trusted
	 * caller input. Later saves (e.g. an attachment re-asserting its type after
	 * sealing) are left untouched.
	 */
	function save($debug = false) {
		if (self::remote() !== null && !$this->key) {
			throw new FileException('A file is made with File::createFromUpload() or File::createFromBytes().');
		}
		// On a new row the blob's magic-byte detection wins over any
		// client-supplied type — it describes the bytes actually stored.
		//
		// That reasoning inverts for a protected file: the stored bytes are a
		// container, so sniffing them reports application/octet-stream no matter
		// what is inside. The real type was detected from the plaintext before it
		// was sealed and is already on the row, so leave it alone.
		if (!$this->key && $this->protection_level() === ProtectionLevel::STANDARD) {
			$blob = $this->_blob();
			if ($blob && $blob->get('fbb_mime_type')) {
				$this->set('fil_type', $blob->get('fbb_mime_type'));
			}
		}
		$result = parent::save($debug);
		$this->move_to_correct_directory();
		return $result;
	}

	/**
	 * Soft delete, then re-evaluate the blob's placement (a refcount-1 blob flips
	 * private; a shared blob is left public — see move_to_correct_directory()).
	 */
	function soft_delete() {
		$result = parent::soft_delete();
		$this->move_to_correct_directory();
		return $result;
	}

	/**
	 * Undelete and re-evaluate the blob's placement.
	 */
	function undelete() {
		$result = parent::undelete();
		$this->move_to_correct_directory();
		return $result;
	}

	/**
	 * Get URL for a specific image size
	 *
	 * @param string $size_key Size key from ImageSizeRegistry, or 'original' for full size
	 * @param string $format 'short' for relative URL, 'full' for absolute URL
	 * @return string
	 */
	function get_url($size_key='original', $format='short') {

		// Every file's URL is a local /uploads/* URL. A public file is a local
		// file, served by the fast path. A private file's URL routes through
		// serve.php, which gate-streams the bytes — from the bucket when the
		// blob is offloaded — after is_viewable(); a bucket URL is never
		// exposed.

		$settings = Globalvars::get_instance();
		$upload_web_dir = $settings->get_setting('upload_web_dir');

		// A public file's bytes are fetched straight from the fast-serve dir, where
		// they live under the blob's stored name. Point the URL there so a dedup
		// secondary (whose fil_name has no file of its own) is served directly by
		// Apache with no serve.php round trip. Private files keep fil_name: their
		// URLs route through serve.php's gate, which must resolve and authorize THIS
		// file, not the blob's primary.
		$url_name = $this->get('fil_name');
		if ($this->is_public()) {
			$blob = $this->_blob();
			if ($blob && $blob->get('fbb_stored_name')) {
				$url_name = $blob->get('fbb_stored_name');
			}
		}

		if ($size_key === 'original') {
			$file_path = $upload_web_dir . '/' . $url_name;
		} else {
			$file_path = $upload_web_dir . '/' . $size_key . '/' . $url_name;
		}

		// Ensure leading slash
		if ($file_path[0] !== '/') {
			$file_path = '/' . $file_path;
		}

		if ($format == 'full') {
			return LibraryFunctions::get_absolute_url($file_path);
		} else {
			return $file_path;
		}
	}

	// ------------------------------------------------------------------
	// Signed URLs — short-lived, self-authorizing links to private files
	// (docs/file_signed_urls.md).
	//
	// Minting IS the authorization statement: only code that has already
	// verified the viewer may access this file calls mintSignedUrl(). The
	// /uploads route in serve.php checks the signature before the normal
	// is_viewable() gate; an invalid or expired signature simply falls
	// through to that gate — a signed miss is never its own error.
	// ------------------------------------------------------------------

	const SIGNING_KEY_SETTING = 'file_signed_url_key';

	/** @var string|null|false Per-request signing key cache (false = checked, absent). */
	private static $signing_key = null;

	/**
	 * Mint a short-lived signed URL for this file.
	 *
	 * The signature covers (file id, size key, expiry), so a thumbnail URL
	 * cannot fetch the original and the expiry cannot be extended. The URL
	 * is always the local /uploads pattern so it routes through serve.php's
	 * gate — never a bucket URL.
	 *
	 * @param string $size_key 'original' or an ImageSizeRegistry variant key
	 * @param int    $ttl_seconds Lifetime — keep short (default 5 minutes)
	 * @param string $format 'short' for relative URL, 'full' for absolute
	 * @return string /uploads/... URL with expires and sig query parameters
	 */
	function mintSignedUrl($size_key = 'original', $ttl_seconds = 300, $format = 'short') {
		$expires = time() + max(1, (int)$ttl_seconds);
		$sig = hash_hmac('sha256', $this->_signed_url_payload($size_key, $expires), self::_get_signing_key(true));

		$settings = Globalvars::get_instance();
		$upload_web_dir = $settings->get_setting('upload_web_dir');
		if ($size_key === 'original') {
			$path = $upload_web_dir . '/' . $this->get('fil_name');
		} else {
			$path = $upload_web_dir . '/' . $size_key . '/' . $this->get('fil_name');
		}
		if ($path[0] !== '/') {
			$path = '/' . $path;
		}
		$url = $path . '?expires=' . $expires . '&sig=' . $sig;
		return ($format == 'full') ? LibraryFunctions::get_absolute_url($url) : $url;
	}

	/**
	 * Verify a signed /uploads request: true only for a well-formed,
	 * unexpired signature over this exact file + size key (constant-time
	 * compare). False for everything else — the caller then applies the
	 * normal is_viewable() gate.
	 *
	 * @param string $size_key Size key derived from the URL path
	 * @param mixed  $expires 'expires' query parameter
	 * @param mixed  $sig 'sig' query parameter
	 * @return bool
	 */
	function verify_signed_request($size_key, $expires, $sig) {
		if (!$this->key || !is_string($sig) || $sig === '' || !ctype_digit((string)$expires)) {
			return false;
		}
		if ((int)$expires < time()) {
			return false;
		}
		$key = self::_get_signing_key(false);
		if ($key === null) {
			return false; // No key provisioned — nothing was ever minted.
		}
		$expected = hash_hmac('sha256', $this->_signed_url_payload($size_key, (int)$expires), $key);
		return hash_equals($expected, $sig);
	}

	private function _signed_url_payload($size_key, $expires) {
		return $this->key . ':' . $size_key . ':' . $expires;
	}

	/**
	 * Mint the signing key now if the deployment has none, so that no later
	 * request has to.
	 *
	 * Called from update_database, which runs on every install and upgrade.
	 * The point is the moment, not the act: minting writes a long encrypted
	 * blob to stg_settings, and stg_settings cannot seal anything to a user,
	 * so the write is refused outright (SealedEgressGuard) if it happens in a
	 * request that has already opened sealed content. Opening a protected mail
	 * thread with an attachment is exactly such a request — it decrypts the
	 * bodies, then mints signed URLs for the attachments. Provisioning here,
	 * cold, keeps that first mint out of a hot request.
	 *
	 * @return bool True once a key exists.
	 */
	public static function provisionSigningKey() {
		// The hook runs because the stored key is gone or being replaced: a key
		// this request remembered is not the answer, so read the row again.
		self::$signing_key = null;
		return self::_get_signing_key(true) !== null;
	}

	/**
	 * The dedicated file-URL signing key: 32 random bytes, generated on
	 * first mint, stored SecretBox-encrypted in stg_settings. Deliberately
	 * separate from secret_box_key (key separation): deleting the row
	 * rotates the key, invalidating all outstanding signed URLs and
	 * nothing else.
	 *
	 * @param bool $create Generate and persist the key if absent
	 * @return string|null Raw 32-byte key, or null when absent and !$create
	 */
	private static function _get_signing_key($create = false) {
		if (is_string(self::$signing_key)) {
			return self::$signing_key;
		}
		if (self::$signing_key === false && !$create) {
			return null;
		}

		require_once(PathHelper::getIncludePath('includes/SecretBox.php'));
		$dblink = DbConnector::get_instance()->get_db_link();

		$read = function() use ($dblink) {
			$q = $dblink->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
			$q->execute(array(self::SIGNING_KEY_SETTING));
			$blob = $q->fetchColumn();
			return ($blob === false || $blob === '') ? null : (string)$blob;
		};

		$blob = $read();
		if ($blob === null) {
			if (!$create) {
				self::$signing_key = false;
				return null;
			}
			// Race-safe first-mint provisioning, then re-read so a concurrent
			// winner's key is the one we use.
			//
			// The row usually already exists and is empty: file_signed_url_key is
			// declared in settings.json, so every install seeds it with its ''
			// default long before anything mints. First-mint therefore has to fill
			// an existing row, not merely insert one — a plain DO NOTHING leaves
			// the row empty forever and every signed URL on the deployment fails.
			// Filling only when empty is still race-safe: ON CONFLICT locks the
			// conflicting row and evaluates this WHERE against its latest version,
			// so a concurrent loser sees the winner's key and leaves it alone, and
			// a key already in use is never overwritten.
			// Raw rather than Setting::put(): the WHERE clause below is the race
			// guard — two requests provisioning at once must not overwrite each
			// other's key, and put() has no conditional form.
			$box = new SecretBox();
			$new_blob = $box->seal(self::SIGNING_KEY_SETTING, base64_encode(random_bytes(32)));
			$ins = $dblink->prepare(
				"INSERT INTO stg_settings
					(stg_name, stg_value, stg_usr_user_id, stg_create_time, stg_update_time, stg_group_name)
				 VALUES (?, ?, 1, NOW(), NOW(), 'files')
				 ON CONFLICT (stg_name) DO UPDATE
					SET stg_value = EXCLUDED.stg_value, stg_update_time = NOW()
					WHERE stg_settings.stg_value IS NULL OR stg_settings.stg_value = ''"
			);
			$ins->execute(array(self::SIGNING_KEY_SETTING, $new_blob));
			$blob = $read();
			if ($blob === null) {
				throw new FileException('Signed URL key could not be provisioned.');
			}
		}

		$box = isset($box) ? $box : new SecretBox();
		$opened = $box->open($blob);
		if ($opened['value'] === null) {
			// Dead (wrong key / moved database): behave as if no key is
			// provisioned. A hot request treats it as absent; the reconciler
			// re-mints it on its next cold pass (this is a `regenerable` secret).
			self::$signing_key = false;
			return null;
		}
		$key = base64_decode((string)$opened['value'], true);
		if ($key === false || strlen($key) !== 32) {
			throw new FileException('Signed URL key is malformed.');
		}
		self::$signing_key = $key;
		return $key;
	}

	function permanent_delete($debug=false){
		// Asked before the photo links go, which the parent's delete would ask too late.
		$this->guard_raw_write('permanent_delete');
		// Clean up all entity_photos rows referencing this file
		$dbconnector = DbConnector::get_instance();
		$dblink = $dbconnector->get_db_link();
		$sql = "DELETE FROM eph_entity_photos WHERE eph_fil_file_id = ?";
		try {
			$q = $dblink->prepare($sql);
			$q->execute([$this->key]);
		} catch (PDOException $e) {
			// Table may not exist yet during initial setup
			error_log('EntityPhoto cleanup on file delete: ' . $e->getMessage());
		}

		// Let go of the physical bytes: the blob decrements its reference count
		// and, at zero, deletes the original + every variant (local or cloud) and
		// its own row. A blob still referenced by another file is untouched.
		//
		// The head is read from the ROW, under the same lock version work takes,
		// and never from this copy of the file. A File object can be minutes old
		// by the time somebody deletes it, and a version saved in the meantime
		// moves the head: the blob this copy remembers is then the one a VERSION
		// row holds. Releasing that reference lets go of something this delete is
		// not deleting -- and the cascade below releases it again when it removes
		// that version row, so the bytes can be reclaimed out from under any other
		// file that deduped onto them -- while the head the file actually has is
		// never released at all, leaving bytes pinned for good, still counted
		// against the owner's quota and reachable by nobody. Both drifts, from one
		// stale read.
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		$own_tx = !$dblink->inTransaction();
		DbConnector::transaction(function ($dblink) use ($debug) {
			$hq = $dblink->prepare('SELECT fil_fbb_file_blob_id FROM fil_files WHERE fil_file_id = ? FOR UPDATE');
			$hq->execute([$this->key]);
			$blob_id = (int)$hq->fetchColumn();
			if ($blob_id) {
				FileBlob::release($blob_id);
			}
			parent::permanent_delete($debug);
		});
		// release() saw this method's transaction open and deferred any at-zero
		// reclaim to shutdown, mistaking our transaction for the caller's. When we
		// own it, it is committed by now — reclaim immediately, so the bytes never
		// depend on a shutdown hook a killed process would not reach. When the
		// caller owns the transaction the deferral stands, which is the point.
		if ($own_tx) { FileBlob::flushDeferredReclaims(); }
		return true;
	}

	/**
	 * Generate resized variants — delegated to the blob, which owns the physical
	 * bytes and the <size>/<stored_name> variant layout shared by every file
	 * that references it.
	 */
	function resize($size_key='all'){
		if ($this->is_encrypted() || $this->is_sealed()) {
			// Skip-list: the stored bytes are a container either way, and resizing
			// them would produce garbage variants. A sealed file's thumbnail is
			// made from the plaintext at upload and stored sealed instead.
			return false;
		}
		$blob = $this->_blob();
		return $blob ? $blob->resize($size_key) : false;
	}

	/**
	 * Why the last resize() was refused — the decode would have cost more than
	 * image_decode_max_mb — or null. The original is stored either way; an
	 * upload path hands this back so the person knows their photo has no sizes.
	 */
	function variant_refusal(){
		$blob = $this->_blob();
		return ($blob && $blob->key) ? $blob->variant_refusal() : null;
	}

	/**
	 * Make every size of a file just uploaded, and say what the person who sent
	 * it needs to hear when none were made: null when the sizes were made (or
	 * there are none to make: not a picture, an encrypted file), else one
	 * sentence or two. A refusal that will stand (too large to decode) is
	 * recorded on the blob and its own words say the photo was kept as
	 * uploaded. A transient one (the site was out of memory just then, or the
	 * image decoder could not be started) is not recorded, so the size a page
	 * asks for is made when it is next shown (ensure_variant()): the words say
	 * the photo was saved and that the site tries again.
	 *
	 * @return string|null
	 */
	function resize_for_upload(){
		if ($this->resize()) {
			return null;
		}
		$blob = $this->_blob();
		$last = $blob ? $blob->last_resize_refusal() : null;
		if ($last !== null && $last['transient']) {
			$why = trim((string)$last['why']);
			$words = 'The photo was saved, but its sizes could not be made just now. ' . $why;
			if (stripos($why, 'tried again') === false) {
				$words .= ' The site tries again each time the photo is shown.';
			}
			return $words;
		}
		return $this->variant_refusal();
	}

	/**
	 * Make sure one variant exists, generating just that size on demand —
	 * delegated to the blob. Returns the path, or false if it cannot be made.
	 *
	 * This is what lets get_url('avatar') stay truthful for a file whose
	 * ingestion path never called resize(): the thumbnail is produced the first
	 * time someone actually looks at it, and no other size is written.
	 */
	function ensure_variant($size_key){
		if ($this->is_encrypted() || $this->is_sealed()) {
			// Same skip-list as resize(): the stored bytes are a container, so
			// resizing them would produce a garbage variant.
			return false;
		}
		$blob = $this->_blob();
		return $blob ? $blob->ensure_variant($size_key) : false;
	}

	/**
	 * Delete resized variants — delegated to the blob.
	 */
	function delete_resized($size_key = 'all'){
		$blob = $this->_blob();
		return $blob ? $blob->delete_resized($size_key) : false;
	}

	// The shared owner-or-admin rule (is_owner_or_admin) decides who reads the
	// record, and is_viewable() asks it for a private file's bytes. A file whose
	// source is owner_only is narrower: a mail attachment is as private as its
	// message, and the mailbox's own pages open it for whoever reads that.

	/** Whether this file is its owner's alone, by the source it is stored with. */
	private function is_owners_alone(): bool {
		return in_array((string)$this->access_stored('fil_source'), self::owner_only_sources(), true);
	}

	protected function is_owner_or_admin($user_id, $permission, string $verb = 'read') {
		if ($verb === 'read' && $this->is_owners_alone()) {
			return $this->access_owner_is($user_id);
		}
		return parent::is_owner_or_admin($user_id, $permission, $verb);
	}

	/** Whoever could change its owner, its source or its restrictions could open it. */
	function authenticate_write($data) {
		if ($this->is_owners_alone() && !$this->access_owner_is($data['current_user_id'] ?? 0)) {
			throw new SystemAuthenticationError('This file is its owner\'s alone: it is changed where they keep it.');
		}
		parent::authenticate_write($data);
	}

	/** Deleting one opens nothing: the level that deletes files still may. */
	function authenticate_delete($data, string $verb = 'soft_delete') {
		if ($this->is_owners_alone()
				&& $this->is_owner_or_admin($data['current_user_id'] ?? 0, $data['current_user_permission'] ?? 0, $verb)) {
			return;
		}
		parent::authenticate_delete($data, $verb);
	}

	/**
	 * Strict ownership: does exactly this user own this file, and is it not
	 * deleted? This is the check for "the user is handing the system their OWN
	 * file" (attaching to an AI chat/recipe, consuming in a detached worker).
	 * It is deliberately narrower than is_viewable(): no admin bypass, no
	 * group/event/tier sharing — those mean "may view", not "owns" — and it
	 * needs no session, so it works in detached CLI workers and re-derives
	 * cleanly at send time (TOCTOU: a file reassigned, deleted, or swapped
	 * after attach fails here).
	 *
	 * @param int $user_id the owner to require (e.g. a run's owner id)
	 * @return bool
	 */
	function is_owned_by($user_id) {
		$user_id = (int)$user_id;
		if ($user_id <= 0 || !$this->key) {
			return false;
		}
		if ($this->get('fil_delete_time')) {
			return false;
		}
		return (int)$this->get('fil_usr_user_id') === $user_id;
	}

	/**
	 * Content-visibility gate for the file-serving path (serve.php) — NOT API row
	 * authorization. Returns bool: may this session view the file? For a private
	 * file (fil_private) the rule is owner-or-admin — the identical rule
	 * authenticate_read uses for the record, via the shared is_owner_or_admin()
	 * helper. Otherwise the four restriction columns apply (min-permission, group
	 * membership, event registration, tier gating). fil_private is an alternative
	 * to those columns, not combined with them. For "does the user OWN this
	 * file" — attachment/consumption checks — use is_owned_by() instead;
	 * "viewable" is strictly broader than "owned".
	 */
	/**
	 * Does $user_id hold a Drive access grant that reaches this file — directly,
	 * or via a grant on any ancestor folder? Delegates to the one grant-reach
	 * implementation in DriveHelper.
	 */
	private function _has_drive_grant($user_id) {
		$user_id = (int)$user_id;
		if ($user_id <= 0) {
			return false;
		}
		require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
		return DriveHelper::grant_reaches(DriveHelper::ENTITY_FILE, $this, $user_id, array('viewer', 'editor'));
	}

	function is_viewable($session){
		if(!$session){
			throw new SystemDisplayablePermanentError("Session is not present to authenticate.");
		}

		if($this->get('fil_delete_time')){
			return false;
		}

		if ($this->_is_private()) {
			if ($this->is_owner_or_admin($session->get_user_id(), $session->get_permission())) {
				return true;
			}
			// Drive sharing: a viewer/editor grant on this file, or on any ancestor
			// folder, also grants view of a private Drive file.
			return $this->_has_drive_grant($session->get_user_id());
		}

		if (!AccessFields::levelAllows($this->get('fil_min_permission'), $session)) {
			return false;
		}
	
		if ($group_id = $this->get('fil_grp_group_id')){
			require_once(PathHelper::getIncludePath('data/groups_class.php'));
			//CHECK TO SEE IF USER IS IN AUTHORIZED GROUP
			$group = new Group($group_id, TRUE);
			if(!$group->is_member_in_group($session->get_user_id())){
				return false;
			}
		}
		
		// Provider-based access gate (event registration, or any future gate kind).
		// Ungated → allowed; a gate whose provider is absent → denied (fail-closed).
		require_once(PathHelper::getIncludePath('includes/AccessGateRegistry.php'));
		if (!AccessGateRegistry::userMayAccess($this->get('fil_access_provider'), $this->get('fil_access_ref'), $session->get_user_id())){
			return false;
		}

		// Tier gating check
		if ($this->get('fil_tier_min_level')) {
			$tier_access = $this->authenticate_tier($session);
			if (!$tier_access['allowed']) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Permanently delete Drive items that have sat in the trash past the window.
	 *
	 * Files first: permanent_delete() releases the blob refcount, so the bytes
	 * only free once the last reference lets go. Folders follow.
	 *
	 * ONLY Drive files (fil_source = 'drive'). fil_files is platform-wide, and a
	 * soft-deleted avatar, store image or mail attachment belongs to its own
	 * subsystem's lifecycle — Drive trash retention must never destroy it.
	 *
	 * @param int $days  Retention window from the setting
	 * @return array     removed, message
	 */
	public static function purgeExpiredTrash($days) {
		require_once(PathHelper::getIncludePath('data/folders_class.php'));
		require_once(PathHelper::getIncludePath('data/drive_usage_class.php'));

		$dblink = DbConnector::get_instance()->get_db_link();
		$cutoff = "now() - (INTERVAL '1 day' * :days)";

		$qf = $dblink->prepare(
			"SELECT fil_file_id, fil_usr_user_id FROM fil_files
			  WHERE fil_delete_time IS NOT NULL AND fil_delete_time < $cutoff
			    AND fil_source = 'drive'");
		$qf->execute(array(':days' => (int)$days));
		$owners = array();
		$files_deleted = 0;
		foreach ($qf->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$file = new self((int)$row['fil_file_id'], true);
			if ($file->key) {
				$file->permanent_delete();
				$files_deleted++;
				$owners[(int)$row['fil_usr_user_id']] = true;
			}
		}

		// Then folders. Any file still under one is orphaned to root by the FK
		// 'null' rule, but every trashed descendant was already caught above.
		$qfo = $dblink->prepare(
			"SELECT fol_folder_id FROM fol_folders
			  WHERE fol_delete_time IS NOT NULL AND fol_delete_time < $cutoff");
		$qfo->execute(array(':days' => (int)$days));
		$folders_deleted = 0;
		foreach ($qfo->fetchAll(PDO::FETCH_COLUMN) as $fid) {
			$folder = new Folder((int)$fid, true);
			if ($folder->key) {
				$folder->permanent_delete();
				$folders_deleted++;
			}
		}

		foreach (array_keys($owners) as $uid) {
			DriveUsage::recompute($uid);
		}

		if ($files_deleted === 0 && $folders_deleted === 0) {
			return array('removed' => 0, 'message' => 'no trashed Drive items past the window');
		}
		return array(
			'removed' => $files_deleted + $folders_deleted,
			'message' => $files_deleted . ' file(s), ' . $folders_deleted . ' folder(s)',
		);
	}

}

class MultiFile extends SystemMultiBase {
	protected static $model_class = 'File';

	function get_file_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $file) {
			$items[$file->key] = '('.$file->key.') '.$file->get('fil_title');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;
	}

	/**
	 * The options of a list a picture for the site is picked from: uploads and
	 * photos for the site itself, not a member's Drive, a mail attachment or a
	 * problem report, and never a private file.
	 */
	static function picker_options(): array {
		return array('picture' => true) + self::site_file_options();
	}

	/** The site's own files, pictures and others. */
	private static function site_file_options(): array {
		return array(
			'deleted'     => false,
			'sources'     => File::default_view_sources(),
			'fil_private' => false,
		);
	}

	/**
	 * The pictures an edit page offers, newest first. $current is the one the
	 * record holds: it is offered whatever it is, so that saving the page keeps it.
	 */
	static function pictures_to_pick($current = null): MultiFile {
		return self::offered(self::picker_options(), $current);
	}

	/** The same for a list any file for the site is picked from. */
	static function files_to_pick($current = null): MultiFile {
		return self::offered(self::site_file_options(), $current);
	}

	private static function offered(array $options, $current): MultiFile {
		$files = new MultiFile($options, array('file_id' => 'DESC'));
		$files->load();
		if ($current) {
			foreach ($files as $file) {
				if ((int)$file->key === (int)$current) {
					return $files;
				}
			}
			$held = (new MultiFile(array('fil_file_id' => (int)$current)))->first();
			if ($held) {
				$files->add($held);
			}
		}
		return $files;
	}

	/** Picture => its label, as HTML: imageinput() prints a label as it is given. */
	function get_image_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $file) {
			$items[$file->key] = '<span class="dropimagewidth"><img loading="lazy" src="'.htmlspecialchars((string)$file->get_url('avatar'), ENT_QUOTES, 'UTF-8').'"></span>('.$file->key.') '.htmlspecialchars((string)$file->get('fil_title'), ENT_QUOTES, 'UTF-8');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;
	}
	
	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['user_id'])) {
			$filters['fil_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['group_id'])) {
			$filters['fil_grp_group_id'] = [$this->options['group_id'], PDO::PARAM_INT];
		}

		// Drive folder placement. An explicit NULL / 0 means the drive root
		// (IS NULL); a positive id means that folder's direct files.
		if (array_key_exists('folder_id', $this->options)) {
			$fid = $this->options['folder_id'];
			if ($fid === null || $fid === '' || (int)$fid === 0) {
				$filters['fil_fol_folder_id'] = 'IS NULL';
			} else {
				$filters['fil_fol_folder_id'] = [(int)$fid, PDO::PARAM_INT];
			}
		}

		// id-set restriction for "Shared with me" / grant listings.
		if (isset($this->options['file_ids']) && is_array($this->options['file_ids'])) {
			$ids = array_values(array_filter(array_map('intval', $this->options['file_ids'])));
			$filters['fil_file_id'] = SqlCondition::bind('IN (?)', $ids);
		}

		// folder-set restriction: files directly inside any of these folders
		// (shared-folder search expands granted folders to their subtrees).
		if (isset($this->options['folder_ids']) && is_array($this->options['folder_ids'])) {
			$fids = array_values(array_filter(array_map('intval', $this->options['folder_ids'])));
			$filters['fil_fol_folder_id'] = SqlCondition::bind('IN (?)', $fids);
		}

		// Drive filename search (v1): match the display title, case-insensitive.
		if (isset($this->options['title_like'])) {
			$filters['fil_title'] = SqlCondition::bind('ILIKE ?', '%' . $this->options['title_like'] . '%');
		}


		// 'picture' mirrors File::is_image(): the raster allowlist, not
		// LIKE 'image/%' (which would sweep in image/svg+xml — a file with no
		// size variants). Constant values only; nothing user-supplied.
		if (isset($this->options['picture'])) {
			if ($this->options['picture']) {
				$filters['fil_type'] = SqlCondition::bind('IN (?)', File::INLINE_SAFE_TYPES);
			} else {
				$filters['(fil_type'] = SqlCondition::bind('NOT IN (?) OR fil_type IS NULL)', File::INLINE_SAFE_TYPES);
			}
		}

		if (isset($this->options['filename_like'])) {
			$filters['fil_name'] = SqlCondition::bind('ILIKE ?', '%' . (string)$this->options['filename_like'] . '%');
		}

		// Origin filter: match exactly one source.
		if (isset($this->options['source'])) {
			$filters['fil_source'] = [$this->options['source'], PDO::PARAM_STR];
		}

		// ------------------------------------------------------------------
		// Origin filters across SEVERAL sources, emitted as exactly ONE condition.
		//
		//   'sources'      allowlist — only these origins
		//   'sources_not'  blocklist — everything but these (e.g. a browse surface
		//                  passing File::internal_sources())
		//   'source_not'   the single-value form of the blocklist
		//
		// They MUST resolve to one filter entry. A grouped condition is written under
		// the split-parenthesis key '(fil_source', and $filters is an array — so two
		// of them would collide on that key and the later one would silently replace
		// the earlier, quietly widening a listing that asked to be narrowed.
		//
		// Combining them is a set operation, not a second SQL clause: an allowlist
		// with a blocklist is just the allowlist minus the blocked entries. NULL
		// (legacy/untagged) rows are never what a blocklist is naming, so they
		// survive an exclude — and they can only ENTER a result through an explicit
		// File::SOURCE_UNCLASSIFIED in the allowlist, because `fil_source IN (...)`
		// never matches NULL.
		// ------------------------------------------------------------------
		$exclude_sources = array();
		if (isset($this->options['source_not'])) {
			$exclude_sources[] = (string)$this->options['source_not'];
		}
		if (isset($this->options['sources_not'])) {
			foreach ((array)$this->options['sources_not'] as $source) {
				$exclude_sources[] = (string)$source;
			}
		}
		$exclude_sources = array_unique($exclude_sources);

		$has_include = isset($this->options['sources']);
		if ($has_include || !empty($exclude_sources)) {

			if ($has_include) {
				// Allowlist, with any blocked entries subtracted from it.
				$want_null = false;
				$names = array();
				foreach ((array)$this->options['sources'] as $source) {
					$source = (string)$source;
					if ($source === File::SOURCE_UNCLASSIFIED) {
						$want_null = true;
						continue;
					}
					if (!in_array($source, $exclude_sources, true)) {
						$names[] = $source;
					}
				}
				$wanted = array_values(array_map('strval', array_unique($names)));
				if (empty($wanted)) {
					// An empty allowlist matches nothing rather than everything, so a
					// caller that computed no sources gets no rows.
					$filters['fil_source'] = $want_null ? 'IS NULL' : 'IN (NULL)';
				} elseif ($want_null) {
					$filters['(fil_source'] = SqlCondition::bind('IN (?) OR fil_source IS NULL)', $wanted);
				} else {
					$filters['fil_source'] = SqlCondition::bind('IN (?)', $wanted);
				}
			} else {
				// Blocklist only.
				$wanted = array_values(array_map('strval', $exclude_sources));
				$filters['(fil_source'] = SqlCondition::bind('NOT IN (?) OR fil_source IS NULL)', $wanted);
			}
		}

		return $this->_get_resultsv2('fil_files', $filters, $this->order_by, $only_count, $debug);
	}

}

?>
