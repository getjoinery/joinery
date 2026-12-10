<?php
/**
 * UploadPurposeRegistry — what a chunked upload is FOR.
 *
 * The platform has one resumable, chunked upload transport
 * (DriveUploadTransport, PUT /api/v1/drive_upload/{token}), and it is the only way
 * to get a file larger than one web request onto the server. It knows nothing
 * about Drive — it appends bytes against a FileUpload row — but the logic at
 * either end of it did, so nothing else could use it.
 *
 * A purpose is the policy that surrounds those bytes: who may open an upload, what
 * kind of File comes out, and what should happen once it exists. Core owns the
 * transport and the assembly; the consumer owns the policy, because only it knows
 * what its own rules are.
 *
 * This is the same shape as File::registerDecryptHook(), keyed the same way — on
 * the origin tag a file carries — so a subsystem that already stamps fil_source has
 * one obvious name to register under.
 *
 * A plugin declares a purpose in its plugin.json:
 *
 *   "contracts": { "upload_purpose": [
 *       { "purpose": "mail_import_archive", "source": "mail_import_archive", "label": "mail archive",
 *         "class": "MailImportService", "authorize": "authorizeUpload",
 *         "restrictions": "uploadRestrictions" } ] }
 *
 * source is the origin tag the File gets (the plugin's own, plugin.json
 * contracts "file_source"). The rest name public static methods of the class:
 *
 *   authorize     (int $user_id, array $input): ?string   null to allow, else why not
 *   max_bytes     (): int                                 optional; 0 or absent is no cap
 *   restrictions  (): array                               optional; File restrictions, e.g. ['fil_private' => true]
 *   on_complete   (File $file, $upload, int $user_id): void   optional
 *
 * register() names one in code with the same keys as callables and values
 * (a test's stand-in; it holds its name over a declared purpose).
 *
 * DRIVE IS NOT REGISTERED HERE, deliberately. Its upload does new versions,
 * client-side encryption, per-reader key grants and encrypted thumbnails — none of
 * it shared, none of it optional. It keeps its own path and this registry serves
 * the simple case, which is what every other purpose is.
 *
 * See specs/chunked_upload_purposes.md.
 *
 * @version 1.2 - purposes are declared in plugin.json (contract upload_purpose); no bootstrap is loaded
 * @version 1.1 - the doc example names the plugin's own origin-tag constant (plugin.json "fileSources")
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('data/files_class.php'));

class UploadPurposeRegistry {

	/** The purpose name Drive uses. Never registered — it has its own path. */
	const PURPOSE_DRIVE = 'drive';

	/** @var array<string,array> purpose name => spec, registered in code */
	private static $purposes = array();

	/** Name a purpose in code; the last registration for a name wins. */
	public static function register(string $purpose, array $spec): void {
		$purpose = trim($purpose);
		if ($purpose === '' || $purpose === self::PURPOSE_DRIVE) {
			// Drive's uploads do not come through here, so accepting the name would
			// only create a registration that never fires.
			throw new InvalidArgumentException('Invalid upload purpose name: ' . $purpose);
		}
		if (empty($spec['source'])) {
			throw new InvalidArgumentException('Upload purpose ' . $purpose . ' must declare a fil_source.');
		}
		self::$purposes[$purpose] = $spec;
	}

	/** True when this name is Drive's, which is handled outside this registry. */
	public static function isDrive(?string $purpose): bool {
		$purpose = trim((string)$purpose);
		return $purpose === '' || $purpose === self::PURPOSE_DRIVE;
	}

	/** The spec for a purpose, or null when nothing registered it. */
	public static function get(string $purpose): ?array {
		return self::all()[trim($purpose)] ?? null;
	}

	/** Every purpose name — for diagnostics and the API's error text. */
	public static function names(): array {
		return array_keys(self::all());
	}

	/**
	 * Every purpose => spec: those registered in code, then those the active
	 * plugins declare. A declared purpose whose authorize method cannot be
	 * called is left out, so its uploads are refused as unknown; with the
	 * declared ones unreadable there are only those registered in code.
	 */
	private static function all(): array {
		return self::$purposes + self::declared();
	}

	/** @var array{0:int,1:array}|null the declared purposes, with the reader's generation they were built at */
	private static $declared = null;

	/** The declared purposes => spec, built once per read of the manifests. Unreadable, none, and the answer is not kept. */
	private static function declared(): array {
		if (self::$declared !== null && self::$declared[0] === PluginContracts::generation()) {
			return self::$declared[1];
		}
		$purposes = array();
		try {
			$entries = PluginContracts::entries('upload_purpose');
		} catch (Throwable $e) {
			error_log('UploadPurposeRegistry: declared purposes could not be read: ' . $e->getMessage());
			return $purposes;
		}
		foreach ($entries as $entry) {
			try {
				$spec = array(
					'source'    => $entry['source'],
					'label'     => $entry['label'],
					'authorize' => PluginContracts::requireCallable($entry, 'authorize'),
				);
				if (isset($entry['max_bytes'])) {
					$spec['max_bytes'] = (int)call_user_func(PluginContracts::requireCallable($entry, 'max_bytes'));
				}
				if (isset($entry['restrictions'])) {
					$spec['restrictions'] = (array)call_user_func(PluginContracts::requireCallable($entry, 'restrictions'));
				}
				if (isset($entry['on_complete'])) {
					$spec['on_complete'] = PluginContracts::requireCallable($entry, 'on_complete');
				}
			} catch (Throwable $e) {
				// A purpose with a cap or a restriction it cannot state is not
				// offered without it.
				error_log("UploadPurposeRegistry: purpose '{$entry['purpose']}' of plugin '{$entry['_plugin']}' is left out: " . $e->getMessage());
				continue;
			}
			$purposes[$entry['purpose']] = $spec;
		}
		self::$declared = array(PluginContracts::generation(), $purposes);
		return $purposes;
	}

	/**
	 * May this user open an upload for this purpose? Returns null when allowed, or
	 * the reason to show them.
	 *
	 * A purpose with no authorize hook is refused rather than allowed: an upload
	 * endpoint that accepts anything from anyone is not a sensible default, and
	 * forgetting the hook should fail loudly at the first attempt.
	 */
	public static function authorize(string $purpose, int $user_id, array $input): ?string {
		$spec = self::get($purpose);
		if ($spec === null) {
			return 'Unknown upload purpose.';
		}
		if (empty($spec['authorize']) || !is_callable($spec['authorize'])) {
			return 'That upload purpose is not accepting uploads.';
		}
		$size = intval($input['size_bytes'] ?? 0);
		$cap  = intval($spec['max_bytes'] ?? 0);
		if ($cap > 0 && $size > $cap) {
			return 'That file is larger than this upload allows.';
		}
		return ($spec['authorize'])($user_id, $input);
	}

	/**
	 * Turn staged bytes into the File this purpose wants, run its completion hook,
	 * and hand the File back.
	 *
	 * The hook runs AFTER the File exists and is best-effort: a consumer's
	 * bookkeeping failing must not lose a file whose bytes are already stored and
	 * whose upload the caller believes finished.
	 */
	public static function finalize(string $purpose, string $staged_path, string $name,
			string $mime, int $user_id, $upload): ?File {
		$spec = self::get($purpose);
		if ($spec === null) {
			return null;
		}

		$restrictions = (array)($spec['restrictions'] ?? array());
		$restrictions['fil_source'] = $spec['source'];

		$file = File::createFromUpload($staged_path, $name, $mime, $user_id, $restrictions);
		if (!$file || !$file->key) {
			return null;
		}

		if (!empty($spec['on_complete']) && is_callable($spec['on_complete'])) {
			try {
				($spec['on_complete'])($file, $upload, $user_id);
			} catch (Throwable $e) {
				error_log('UploadPurposeRegistry: on_complete for ' . $purpose
					. ' failed for file ' . $file->key . ' — ' . $e->getMessage());
			}
		}

		return $file;
	}

	/** Human name for the thing being uploaded, for messages. */
	public static function label(string $purpose): string {
		$spec = self::get($purpose);
		return (string)($spec['label'] ?? 'file');
	}
}
?>
