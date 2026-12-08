<?php
/**
 * S3Signer — AWS SigV4 signing for S3-compatible providers.
 *
 * Supports any S3-compatible endpoint: Amazon S3, Backblaze B2 (via S3-compat
 * endpoint), Linode Object Storage, DigitalOcean Spaces, Wasabi, Cloudflare R2,
 * MinIO, etc.
 *
 * Expected credential shape: ['access_key' => ..., 'secret_key' => ...,
 *                             'region' => ..., 'endpoint' => ...]
 *
 * Or, on a machine that holds no key, an S3LinkSource: every request is then
 * made on a link the source signed (a Managed node writing through the
 * management node's backup broker), and every finished write is reported to
 * it with its bytes and sha256. The request paths are the same either way.
 *
 * @version 1.19 - list_versions() asks no provider that keeps no versions (R2), and reads an answer that is
 *                 not a version list as "none" rather than as an empty list, so delete() never skips a real object
 * @version 1.18 - $retry_pause_scale scales every retry pause and its jitter, not only a transfer's,
 *                 so a test pointed at a dead endpoint does not wait the real schedule
 * @version 1.17 - signing is AwsSigV4's, the platform's one SigV4 signer (headers and presigned links alike);
 *                 useTestClock() / useTestTransport() pin signatures without a network
 *                 (specs/email_provider_sdk_removal.md WP6)
 * @version 1.16 - a request that carries bytes is tried 4 times, pausing 5 s, 20 s, 80 s (was 3, pausing 2 s, 4 s);
 *                 failure_text(): the provider's answer and how many tries it took, for an error message
 * @version 1.15 - an S3LinkReader lists for list() and signs the GET presign() is asked for: a target whose owner
 *                 is getjoinery is read like any other (specs/easy_signup_completion.md WP4)
 * @version 1.14 - object lock (specs/storage_targets.md F8): with_lock() makes a write credential that holds
 *                 every object it puts in COMPLIANCE mode for its days, with the body's MD5 a locked PUT needs;
 *                 presign() signs headers the request must carry; a link source's answer may name headers;
 *                 delete() answers LOCKED (423, with locked_until) for a version the lock still holds
 * @version 1.13 - delete() removes every version of the key and its delete markers: on a versioned bucket
 *                 (every Backblaze one) a plain DELETE only hid the object, so nothing deleted was ever gone
 *                 (specs/storage_targets.md S28); versions_of(), list_versions()
 * @version 1.12 - an S3LinkSource in place of a credential: each request asks it for a signed link and is
 *                 made on that link, retries included; finished writes are reported to it with their bytes
 *                 and sha256; S3ObjectExistsException when the source says a key is written already
 *                 (specs/storage_targets.md WP5)
 * @version 1.11 - head() and get_range_to_file(): the file store's presence check and ranged read
 *                 (specs/storage_targets.md WP6, the file store's driver on this signer)
 * @version 1.10 - abort_upload(): one multipart abort that answers the provider's response, so a caller
 *                 can tell an abort that landed from one that did not
 * @version 1.9 - the one presigner and lister (specs/storage_targets.md WP1): presign() signs any verb but
 *                DELETE (ShelfPresigner folded in), list() takes a cap and says when it stopped short
 *                (TargetLister folded in); a provider whose catalogue entry addresses buckets as host
 *                labels (Amazon) is spoken to that way, by every request and every presigned URL
 * @version 1.8 - endpoint(): one reading of an endpoint for every signer; a bare host is https,
 *                so a Linode cluster host entered as the form asks for signs instead of failing
 * @version 1.7 - MULTIPART_PART_BYTES is 32 MiB, and put_stream() builds each part in one string
 *                (read_up_to() takes the carried byte as its prefix) and drops the sent part before reading
 *                the next: an upload held two parts at once and peaked at 248 MB at 100 MiB parts, which
 *                with the mail filter running froze a 1 GB box on its first backup. About 110 MB, measured
 * @version 1.6 - put_stream(): a stream of unknown length (an engine's stdout) goes up through the
 *                multipart path, hashed and counted as it goes, with completion deferrable so a
 *                caller can refuse an archive whose producer failed after the bytes
 * @version 1.5 - presign_get(): a URL that reads one object for a bounded time, so a node can
 *                fetch a backup back without ever being handed a bucket credential
 * @version 1.4 - multipart upload: put_file() switches to the S3 multipart API above
 *                MULTIPART_THRESHOLD_BYTES, lifting the 5 GB single-PUT ceiling; parts
 *                are hashed and signed individually, retried on the existing budget,
 *                and an incomplete upload is aborted rather than left claimable
 * @version 1.3 - transient provider failures (5xx, 429, transport errors) are retried with
 *                backoff inside request(), bounded by a wall-clock budget
 * @version 1.2 - list() (ListObjectsV2, continuation-token paged) so the management node
 *                can enumerate a bucket prefix without a live node
 * @version 1.1
 */

class S3SignerException extends Exception {}

/**
 * The link source refused a write because the key is already in backup
 * storage, and nothing there is written twice. Carries what is there.
 */
class S3ObjectExistsException extends S3SignerException {
	public $key;
	public $bytes;
	public $sha256;
	public function __construct(string $key, int $bytes, string $sha256) {
		parent::__construct($key . ' is already in backup storage, and nothing there is written twice.');
		$this->key = $key;
		$this->bytes = $bytes;
		$this->sha256 = $sha256;
	}
}

class S3Signer {

	const TIMEOUT_SECONDS = 15;
	// Object transfers (streamed upload/download of a backup archive) are not a
	// 15-second operation — a multi-GB restore download would otherwise time out.
	const TRANSFER_TIMEOUT_SECONDS = 3600;
	const SERVICE = 's3';

	// Retry policy. Every request this class makes is idempotent — a PUT overwrites
	// its key, an UploadPart overwrites its part number within its uploadId, and
	// GET/DELETE/list have no cumulative effect — so a repeat is a no-op rather than
	// a duplicate. That is what makes retrying safe here. The one repeat that could
	// leave residue is a CreateMultipartUpload whose response was lost: the retry
	// mints a second uploadId and the first is orphaned, which is why the bucket
	// carries a cancel-unfinished-multipart lifecycle rule as backstop.
	const MAX_ATTEMPTS = 3;
	const RETRY_BASE_DELAY_SECONDS = 2;

	// A request that carries bytes (an upload, a part, a download to a file)
	// waits longer between tries than a small control call: 5 s, 20 s, 80 s.
	// A provider's "Service unavailable, please try again later" (Backblaze's
	// busy answer) outlasts a few seconds now and then, and giving up there
	// failed a whole night's backup (getjoinery-developers, 2026-11-11). The
	// same schedule BackupFetch uses for downloads. Control calls keep the
	// short one: a page that lists or deletes waits on them.
	const TRANSFER_MAX_ATTEMPTS = 4;
	const TRANSFER_RETRY_FIRST_PAUSE_SECONDS = 5;

	/** Set below 1 by a test so no retry (transfer, control call or multipart completion) waits its full pause. */
	public static $retry_pause_scale = 1;

	/** Wait $seconds between tries, scaled by $retry_pause_scale (1 outside tests). */
	private static function retry_pause($seconds) {
		$pause = $seconds * self::$retry_pause_scale;
		if ($pause > 0) { usleep((int)($pause * 1000000)); }
	}

	/** @var int|null a test process's fixed clock (useTestClock) */
	private static $test_clock = null;

	/** @var callable|null a test process's stand-in for curl (useTestTransport) */
	private static $test_transport = null;
	// Extra wall clock, on top of one attempt's timeout, that retries may consume.
	// This is what bounds the total: an attempt that burns the entire transfer
	// timeout leaves no room for another, which is the right answer — a transfer
	// that cannot finish in an hour will not finish on the second try either.
	const RETRY_WINDOW_SECONDS = 1200;

	// Objects above the threshold upload via the S3 multipart API; the single PUT
	// every provider caps at 5 GB stays the path for everything smaller. The
	// threshold is deliberately well under the cap so the multipart path runs
	// routinely (a nightly database dump crosses it) instead of only in the
	// emergency it exists for — a path exercised only in emergencies is broken
	// when the emergency comes. Parts are read into memory one at a time to be
	// hashed and signed, so an upload holds one part plus the process — about
	// 110 MB at 32 MiB, measured. A backup runs beside PostgreSQL, the web server and the mail
	// filter on a 1 GB box, so the part size is a memory budget first: 32 MiB
	// leaves that box its headroom, and × the API's 10,000-part cap still allows
	// about 320 GB per object, far beyond any plausible artifact. Smaller parts
	// buy little more memory for many more requests; larger ones buy object size
	// nothing needs.
	const MULTIPART_THRESHOLD_BYTES = 1073741824;   // 1 GiB
	const MULTIPART_PART_BYTES = 33554432;          // 32 MiB
	const MULTIPART_MAX_PARTS = 10000;

	/**
	 * Execute a signed GET against a bucket path with querystring params.
	 * Returns ['status' => int, 'body' => string, 'headers' => array].
	 *
	 * @param array  $creds   ['access_key','secret_key','region','endpoint']
	 * @param string $bucket  Bucket name.
	 * @param string $path    Path after the bucket (e.g., '/' or '/some/key'). Leading slash required.
	 * @param array  $params  Query-string params.
	 */
	public static function get($creds, $bucket, $path, $params = []) {
		return self::request('GET', $creds, $bucket, $path, $params);
	}

	/**
	 * Execute a signed GET that streams the object body directly to a local file
	 * instead of buffering it in memory. Used for downloading backup archives,
	 * which can be many gigabytes and must never be held whole in RAM on a node.
	 * On success returns ['status' => 200, 'body' => '']; on an error status the
	 * (small XML) body is read back for the caller and the sink file removed.
	 */
	public static function get_to_file($creds, $bucket, $path, $local_path) {
		return self::request('GET', $creds, $bucket, $path, [], null, 0, null, $local_path);
	}

	/**
	 * Delete an object for good: every version of the key, and every delete
	 * marker. A plain DELETE on a versioned bucket (every Backblaze bucket, and
	 * any bucket with versioning on) only hides the object behind a delete
	 * marker; its bytes stay, billed, and readable by version. So the key's
	 * versions are listed and each is deleted by its id. A provider that keeps
	 * no versions (StorageProvider::keeps_versions(), or a versions call
	 * answered NotImplemented or with no version list) takes the plain DELETE,
	 * which there is a real one.
	 *
	 * Returns ['status' => int, 'body' => string, 'headers' => array]: 204 when
	 * every version is gone, 404 when the key had none, else the first
	 * refusal (a version still locked, say), whose caller reports it.
	 */
	public static function delete($creds, $bucket, $path) {
		$key = ltrim((string)$path, '/');
		$versions = self::versions_of($creds, $bucket, $key);
		if ($versions === null) {
			return self::request('DELETE', $creds, $bucket, $path, []);
		}
		if (!$versions) {
			return ['status' => 404, 'body' => '', 'headers' => [], 'attempts' => 1, 'retry_log' => []];
		}
		$last = null;
		foreach ($versions as $version_id) {
			$resp = self::request_delete_version($creds, $bucket, $key, $version_id);
			$status = (int)($resp['status'] ?? 0);
			if (($status < 200 || $status >= 300) && $status !== 404) {
				return self::locked_answer($creds, $bucket, $key, $version_id) ?? $resp;
			}
			$last = $resp;
		}
		$last['status'] = 204;
		return $last;
	}

	/**
	 * Status of a delete refused because object lock still holds the version
	 * (HTTP's own "Locked"). The answer carries 'locked_until' (a timestamp)
	 * and a body whose message says so; a pruner leaves the object for a pass
	 * after that date rather than counting it a failure (F8).
	 */
	const LOCKED = 423;

	/**
	 * The LOCKED answer for a version whose retain-until date has not passed,
	 * or null when the version is not held by a lock (the refusal was
	 * something else, or the key may not read retention).
	 */
	private static function locked_answer($creds, $bucket, $key, $version_id) {
		try {
			$h = self::request('HEAD', $creds, $bucket, '/' . ltrim((string)$key, '/'), ['versionId' => (string)$version_id]);
		} catch (\Throwable $e) {
			return null;
		}
		$until = strtotime((string)($h['headers']['x-amz-object-lock-retain-until-date'] ?? ''));
		if (!$until || $until <= time()) {
			return null;
		}
		$when = gmdate('Y-m-d H:i', $until) . ' UTC';
		return ['status' => self::LOCKED, 'locked_until' => $until, 'headers' => [], 'attempts' => 1, 'retry_log' => [],
			'body' => '<Error><Code>ObjectLocked</Code><Message>Locked until ' . $when
				. ': object lock keeps it until then, and it can be deleted after.</Message></Error>'];
	}

	/** Delete one version (or one delete marker) of a key, for good. */
	public static function request_delete_version($creds, $bucket, $key, $version_id) {
		return self::request('DELETE', $creds, $bucket, '/' . ltrim((string)$key, '/'), ['versionId' => (string)$version_id]);
	}

	/**
	 * Every version id of exactly this key — versions and delete markers alike
	 * — or null when the provider keeps no versions and says so.
	 */
	public static function versions_of($creds, $bucket, $key) {
		$list = self::list_versions($creds, $bucket, $key);
		if ($list === null) {
			return null;
		}
		$ids = [];
		foreach ($list as $v) {
			// The listing is by prefix: only this exact key is ours.
			if ($v['key'] === $key) {
				$ids[] = $v['version_id'];
			}
		}
		return $ids;
	}

	/**
	 * Every version and delete marker under a prefix (ListObjectVersions,
	 * paged): [['key', 'version_id', 'latest' => bool, 'marker' => bool,
	 * 'size' => int], ...] in the provider's order (by key, newest first).
	 * Null when the provider keeps no versions: the catalogue says so, or it
	 * answers NotImplemented, or its answer is not a version list.
	 */
	public static function list_versions($creds, $bucket, $prefix = '') {
		// A provider the catalogue knows keeps no versions (R2) is not asked.
		if (is_array($creds) && !StorageProvider::keeps_versions($creds['endpoint'] ?? '')) {
			return null;
		}
		$out = [];
		$key_marker = null;
		$version_marker = null;
		for ($page = 0; $page < 10000; $page++) {
			$params = ['versions' => '', 'prefix' => (string)$prefix];
			if ($key_marker !== null) {
				$params['key-marker'] = $key_marker;
				$params['version-id-marker'] = (string)$version_marker;
			}
			$resp = self::request('GET', $creds, $bucket, '/', $params);
			$status = (int)$resp['status'];
			if ($status === 501 || ($status >= 400 && preg_match('#<Code>\s*NotImplemented\s*</Code>#i', (string)$resp['body']))) {
				return null;
			}
			if ($status !== 200) {
				$msg = self::extract_error($resp['body']) ?: ('HTTP ' . $status);
				throw new S3SignerException('Listing the versions under ' . $prefix . ' failed: ' . $msg);
			}
			// Only a version list is one. A provider that ignores ?versions and
			// answers with a plain object list would otherwise read as "no
			// versions of this key", and delete() would remove nothing.
			if (!preg_match('#<ListVersionsResult[\s>]#', (string)$resp['body'])) {
				if ($page === 0) {
					return null;
				}
				throw new S3SignerException('Listing the versions under ' . $prefix . ' failed: page ' . ($page + 1)
					. ' was not a version list.');
			}
			if (preg_match_all('#<(Version|DeleteMarker)>(.*?)</\1>#s', (string)$resp['body'], $blocks, PREG_SET_ORDER)) {
				foreach ($blocks as $b) {
					if (!preg_match('#<Key>(.*?)</Key>#s', $b[2], $km) || !preg_match('#<VersionId>(.*?)</VersionId>#s', $b[2], $vm)) {
						continue;
					}
					$out[] = [
						'key'        => html_entity_decode($km[1], ENT_XML1 | ENT_QUOTES, 'UTF-8'),
						'version_id' => html_entity_decode(trim($vm[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8'),
						'latest'     => (bool)preg_match('#<IsLatest>\s*true\s*</IsLatest>#i', $b[2]),
						'marker'     => $b[1] === 'DeleteMarker',
						'size'       => preg_match('#<Size>(\d+)</Size>#', $b[2], $sm) ? (int)$sm[1] : 0,
					];
				}
			}
			if (!preg_match('#<IsTruncated>\s*true\s*</IsTruncated>#i', (string)$resp['body'])) {
				break;
			}
			$key_marker = preg_match('#<NextKeyMarker>(.*?)</NextKeyMarker>#s', $resp['body'], $a) ? html_entity_decode($a[1], ENT_XML1 | ENT_QUOTES, 'UTF-8') : null;
			$version_marker = preg_match('#<NextVersionIdMarker>(.*?)</NextVersionIdMarker>#s', $resp['body'], $c) ? html_entity_decode($c[1], ENT_XML1 | ENT_QUOTES, 'UTF-8') : '';
			if ($key_marker === null) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Execute a signed HEAD against a bucket object (or '/' for the bucket):
	 * whether it is there, and its size and ETag, without its bytes.
	 * Returns ['status' => int, 'body' => '', 'headers' => array].
	 */
	public static function head($creds, $bucket, $path) {
		return self::request('HEAD', $creds, $bucket, $path, []);
	}

	/**
	 * Execute a signed ranged GET that streams one byte span of an object to a
	 * local file. A resuming download asks for the tail of a file it already
	 * half has; the provider answers the span itself (206). Success returns
	 * ['status' => 206, 'body' => ''] (or 200 from a provider that sends the
	 * whole object for a span covering it).
	 *
	 * @param int $start First byte offset, inclusive.
	 * @param int $end   Last byte offset, inclusive.
	 */
	public static function get_range_to_file($creds, $bucket, $path, $local_path, $start, $end) {
		return self::request('GET', $creds, $bucket, $path, [], null, 0, null, $local_path,
			['range' => 'bytes=' . (int)$start . '-' . (int)$end]);
	}

	/**
	 * List every object under a prefix (ListObjectsV2), following the continuation
	 * token so a large bucket pages fully. Runs from anywhere the target credentials
	 * are available — the management node included — so a decommissioned node's backups
	 * stay enumerable with no live host to proxy through.
	 *
	 * Returns a flat array of ['key' => string, 'size' => int, 'last_modified' => string].
	 * Throws S3SignerException on a non-200 status (with the provider's error message).
	 *
	 * @param string $prefix    Key prefix to scope the listing (e.g. 'joinery-backups/slug/').
	 * @param int    $max       Stop after this many objects; 0 lists everything. A page view
	 *                          passes a cap so a huge bucket cannot stall it.
	 * @param bool   $truncated Set to true when $max stopped the listing short.
	 */
	public static function list($creds, $bucket, $prefix = '', $max = 0, &$truncated = null) {
		if ($creds instanceof S3LinkReader) {
			$truncated = false;
			return $creds->list_objects((string)$prefix, (int)$max, $truncated);
		}
		$objects = [];
		$token = null;
		$truncated = false;
		$max = (int)$max;
		// Hard page cap: a runaway loop guard, far above any real backup count.
		for ($page = 0; $page < 10000; $page++) {
			$params = ['list-type' => '2', 'prefix' => $prefix];
			if ($max > 0) {
				$params['max-keys'] = (string)min(1000, $max - count($objects));
			}
			if ($token !== null && $token !== '') {
				$params['continuation-token'] = $token;
			}
			$resp = self::get($creds, $bucket, '/', $params);
			if ((int)$resp['status'] !== 200) {
				$msg = self::extract_error($resp['body']) ?: ('HTTP ' . $resp['status']);
				throw new S3SignerException('List failed for bucket ' . $bucket . ': ' . $msg);
			}
			foreach (self::parse_list_contents($resp['body']) as $obj) {
				$objects[] = $obj;
			}
			$token = self::parse_next_token($resp['body']);
			if ($token === null) {
				break;
			}
			if ($max > 0 && count($objects) >= $max) {
				$truncated = true;
				break;
			}
		}
		return $objects;
	}

	/** Parse <Contents> entries out of a ListObjectsV2 XML body. Regex-based to
	 *  avoid a hard dependency on ext-simplexml and to tolerate namespace noise. */
	private static function parse_list_contents($xml) {
		$out = [];
		if (!is_string($xml) || $xml === '') return $out;
		if (preg_match_all('#<Contents>(.*?)</Contents>#s', $xml, $blocks)) {
			foreach ($blocks[1] as $block) {
				if (!preg_match('#<Key>(.*?)</Key>#s', $block, $km)) continue;
				$key = html_entity_decode($km[1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
				$size = preg_match('#<Size>(\d+)</Size>#', $block, $sm) ? (int)$sm[1] : 0;
				$lm = preg_match('#<LastModified>(.*?)</LastModified>#s', $block, $lmm) ? trim($lmm[1]) : '';
				$out[] = ['key' => $key, 'size' => $size, 'last_modified' => $lm];
			}
		}
		return $out;
	}

	/** Return the NextContinuationToken when the listing is truncated, else null. */
	private static function parse_next_token($xml) {
		if (is_string($xml) && preg_match('#<IsTruncated>\s*true\s*</IsTruncated>#i', $xml)
			&& preg_match('#<NextContinuationToken>(.*?)</NextContinuationToken>#s', $xml, $m)) {
			return html_entity_decode(trim($m[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8');
		}
		return null;
	}

	/**
	 * Upload a local file to a bucket key. At or below MULTIPART_THRESHOLD_BYTES
	 * this is one signed streamed PUT (x-amz-content-sha256: UNSIGNED-PAYLOAD so
	 * the file is never pre-hashed); above it the multipart API takes over
	 * transparently — same arguments, same return shape, no caller involvement.
	 */
	public static function put_file($creds, $bucket, $path, $local_path, $content_type = 'application/octet-stream') {
		$size = filesize($local_path);
		if ($size === false) {
			throw new S3SignerException('Cannot stat local file: ' . $local_path);
		}
		if ($size > self::MULTIPART_THRESHOLD_BYTES) {
			return self::put_file_multipart($creds, $bucket, $path, $local_path, $content_type);
		}
		$sha256 = ($creds instanceof S3LinkSource) ? (string)hash_file('sha256', $local_path) : '';
		// A locked write carries the body's MD5: Backblaze refuses one without.
		// A link source may be signing a lock, which only its answer says.
		$extra = (self::locks($creds) || $creds instanceof S3LinkSource)
			? ['content-md5' => base64_encode((string)hash_file('md5', $local_path, true))] : [];
		$fh = fopen($local_path, 'rb');
		if (!$fh) {
			throw new S3SignerException('Cannot open local file: ' . $local_path);
		}
		try {
			$resp = self::request('PUT', $creds, $bucket, $path, [], $fh, $size, $content_type, null, $extra);
		} finally {
			fclose($fh);
		}
		self::report_write($creds, $path, $resp, $size, $sha256);
		return $resp;
	}

	/**
	 * A write credential that locks what it writes: every object put through
	 * it is held under object lock in COMPLIANCE mode until $days from the
	 * moment it is written, and nobody can delete or overwrite it before then,
	 * the key's owner included (specs/storage_targets.md F8). Reads, lists and
	 * deletes through it are unchanged. $days 0 is no lock.
	 */
	public static function with_lock(array $creds, $days) {
		$days = (int)$days;
		if ($days > 0) {
			$creds['object_lock'] = ['mode' => 'COMPLIANCE', 'days' => $days];
		} else {
			unset($creds['object_lock']);
		}
		return $creds;
	}

	/** Whether a credential locks what it writes. */
	public static function locks($creds) {
		return is_array($creds) && !empty($creds['object_lock']['days']);
	}

	/** The date a lock of $days taken now holds until, in the form the lock header takes. */
	public static function lock_until($days, $now = null) {
		return gmdate('Y-m-d\TH:i:s\Z', (int)($now ?? time()) + (int)$days * 86400);
	}

	/**
	 * The headers a write through a locking credential carries: the lock on a
	 * whole-object PUT and on CreateMultipartUpload (a part takes its upload's
	 * lock), and, on a PUT whose body is a string, its MD5 — Backblaze refuses
	 * a locked PUT without one. Empty for anything else.
	 */
	private static function lock_headers($creds, $method, array $params, $body) {
		if (!self::locks($creds)) {
			return [];
		}
		$whole_put = ($method === 'PUT' && !isset($params['partNumber']) && !isset($params['uploadId']));
		$create = ($method === 'POST' && array_key_exists('uploads', $params));
		if (!$whole_put && !$create) {
			return [];
		}
		$headers = [
			'x-amz-object-lock-mode'              => (string)$creds['object_lock']['mode'],
			'x-amz-object-lock-retain-until-date' => self::lock_until($creds['object_lock']['days'], self::now()),
		];
		if ($whole_put && is_string($body)) {
			$headers['content-md5'] = base64_encode(md5($body, true));
		}
		return $headers;
	}

	/** A write that finished is told to the link source it was made through. */
	private static function report_write($creds, $path, array $resp, $bytes, $sha256) {
		if ($creds instanceof S3LinkSource && (int)($resp['status'] ?? 0) >= 200 && (int)($resp['status'] ?? 0) < 300) {
			$creds->completed((string)$path, (int)$bytes, (string)$sha256);
		}
	}

	/**
	 * Multipart upload: CreateMultipartUpload, one signed UploadPart per planned
	 * part, CompleteMultipartUpload. Each part is read into memory, hashed, and
	 * signed with its real payload hash — the source is a seekable file, so a
	 * failed part is simply re-read and retried on the ordinary request budget.
	 * Any failure aborts the upload (best-effort) so no partial object survives
	 * to be mistaken for a backup.
	 *
	 * Returns the same ['status','body','headers',...] shape as a single PUT: a
	 * failed sub-request hands back that sub-request's response so the caller's
	 * status check and error extraction work unchanged.
	 *
	 * Public, with an overridable part size, so the flow is testable against a
	 * local fixture without a gigabyte file; production callers go through
	 * put_file() and never pass $part_size.
	 */
	public static function put_file_multipart($creds, $bucket, $path, $local_path, $content_type = 'application/octet-stream', $part_size = self::MULTIPART_PART_BYTES) {
		$size = filesize($local_path);
		if ($size === false) {
			throw new S3SignerException('Cannot stat local file: ' . $local_path);
		}
		$parts = self::plan_parts($size, $part_size);

		$create = self::request('POST', $creds, $bucket, $path, ['uploads' => ''], null, 0, $content_type);
		if ((int)$create['status'] < 200 || (int)$create['status'] >= 300) {
			return $create;
		}
		$upload_id = null;
		if (preg_match('#<UploadId>(.*?)</UploadId>#s', (string)$create['body'], $m)) {
			$upload_id = html_entity_decode(trim($m[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8');
		}
		if ($upload_id === null || $upload_id === '') {
			throw new S3SignerException('CreateMultipartUpload returned no uploadId.');
		}

		$fh = fopen($local_path, 'rb');
		if (!$fh) {
			self::abort_multipart($creds, $bucket, $path, $upload_id);
			throw new S3SignerException('Cannot open local file: ' . $local_path);
		}

		$done = false;
		$hash = hash_init('sha256');
		try {
			$etags = [];
			foreach ($parts as $p) {
				$chunk = self::read_exactly($fh, $p['bytes'], $local_path);
				hash_update($hash, $chunk);
				$resp = self::request('PUT', $creds, $bucket, $path,
					['partNumber' => (string)$p['number'], 'uploadId' => $upload_id],
					$chunk, strlen($chunk));
				if ((int)$resp['status'] < 200 || (int)$resp['status'] >= 300) {
					$resp['retry_log'][] = 'multipart: part ' . $p['number'] . ' of ' . count($parts) . ' failed; upload aborted';
					return $resp;
				}
				$etag = trim((string)($resp['headers']['etag'] ?? ''));
				if ($etag === '') {
					throw new S3SignerException('UploadPart returned no ETag for part ' . $p['number'] . '.');
				}
				$etags[$p['number']] = $etag;
			}

			$xml = self::build_complete_xml($etags);
			// CompleteMultipartUpload has its own trap: a provider can answer
			// HTTP 200 with an <Error> document in the body (the assembly failed
			// server-side after the response line was committed). Providers
			// document that as retryable, so it gets a bounded retry of its own;
			// what must never happen is a 200-with-Error read as success.
			$resp = null;
			for ($try = 1; $try <= self::MAX_ATTEMPTS; $try++) {
				$resp = self::request('POST', $creds, $bucket, $path, ['uploadId' => $upload_id],
					$xml, strlen($xml), 'application/xml');
				if ((int)$resp['status'] < 200 || (int)$resp['status'] >= 300) {
					$resp['retry_log'][] = 'multipart: CompleteMultipartUpload failed; upload aborted';
					return $resp;
				}
				if (self::complete_body_ok($resp['body'])) {
					$done = true;
					self::report_write($creds, $path, $resp, $size, hash_final($hash));
					return $resp;
				}
				if ($try < self::MAX_ATTEMPTS) {
					self::retry_pause(self::RETRY_BASE_DELAY_SECONDS * (1 << ($try - 1)));
				}
			}
			// Semantically a server failure, whatever the status line said: hand
			// back a 5xx so no caller's success check can be fooled by the 200.
			$resp['retry_log'][] = 'multipart: CompleteMultipartUpload answered HTTP ' . $resp['status']
				. ' with an error body after ' . self::MAX_ATTEMPTS . ' attempts; upload aborted';
			$resp['status'] = 500;
			return $resp;
		} finally {
			fclose($fh);
			if (!$done) {
				self::abort_multipart($creds, $bucket, $path, $upload_id);
			}
		}
	}

	/**
	 * Upload a stream of unknown length that cannot be re-read — an engine's
	 * stdout — without ever landing it on disk.
	 *
	 * The stream is read one part at a time (MULTIPART_PART_BYTES: one part in
	 * memory, the same as put_file()'s multipart path), hashed and counted as it
	 * goes. A stream that ends inside the first part is sent as one signed PUT
	 * of the buffered bytes, length known, exactly as a small file is. Anything
	 * longer opens a multipart upload once the first full part is in hand; each
	 * part is a string signed with its real payload hash, so a retry re-sends
	 * the bytes it holds and needs no seekable source.
	 *
	 * Returns the ordinary ['status','body','headers','attempts','retry_log']
	 * shape plus 'bytes' and 'sha256' of everything read from the stream. A
	 * failed part hands back that part's response and aborts the upload, as
	 * put_file_multipart() does.
	 *
	 * $complete = false is for a caller whose producer reports success only
	 * AFTER its output closes (tar's exit status arrives after the bytes).
	 * Nothing then reaches backup storage inside this call: the parts go up but
	 * CompleteMultipartUpload is not issued, and a stream short enough for a
	 * single PUT is held in memory unsent. The result carries 'pending', an
	 * opaque handle for complete_stream() or abort_stream(); 'status' is 0
	 * until one of them is called. That is what lets a caller refuse an archive
	 * whose producer failed after the stream closed, with no object to delete
	 * — which matters to a machine that cannot delete (a Managed node writing
	 * through the management node's broker).
	 *
	 * $part_size is overridable for tests against a local fixture; production
	 * callers never pass it.
	 */
	public static function put_stream($creds, $bucket, $path, $fh, $content_type = 'application/octet-stream', $complete = true, $part_size = self::MULTIPART_PART_BYTES) {
		$part_size = (int)$part_size;
		if ($part_size <= 0) {
			throw new S3SignerException('Invalid multipart part size: ' . $part_size . '.');
		}
		if (!is_resource($fh)) {
			throw new S3SignerException('put_stream() needs an open stream.');
		}

		$hash = hash_init('sha256');
		$bytes = 0;

		// The first part decides the shape. Short of a part, or exactly one
		// part with nothing behind it, is a single PUT; otherwise multipart.
		// The peek is one byte, so memory stays at one part.
		$first = self::read_up_to($fh, $part_size);
		hash_update($hash, $first);
		$bytes += strlen($first);
		$carry = '';
		if (strlen($first) === $part_size) {
			$carry = self::read_up_to($fh, 1);
		}

		$pending = array(
			'creds' => $creds, 'bucket' => $bucket, 'path' => $path, 'content_type' => $content_type,
			'upload_id' => null, 'etags' => array(), 'buffer' => null, 'bytes' => 0, 'sha256' => '',
		);

		if ($carry === '') {
			// Everything fits in one request. Sent now, or held for the caller.
			$pending['buffer'] = $first;
			$pending['bytes']  = $bytes;
			$pending['sha256'] = hash_final($hash);
			$first = null;
			if (!$complete) {
				return self::stream_pending_result($pending, 0);
			}
			return self::complete_stream($pending);
		}

		$create = self::request('POST', $creds, $bucket, $path, array('uploads' => ''), null, 0, $content_type);
		if ((int)$create['status'] < 200 || (int)$create['status'] >= 300) {
			return self::with_stream_totals($create, $bytes, hash_final($hash));
		}
		$upload_id = null;
		if (preg_match('#<UploadId>(.*?)</UploadId>#s', (string)$create['body'], $m)) {
			$upload_id = html_entity_decode(trim($m[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8');
		}
		if ($upload_id === null || $upload_id === '') {
			throw new S3SignerException('CreateMultipartUpload returned no uploadId.');
		}
		$pending['upload_id'] = $upload_id;

		$attempts = (int)$create['attempts'];
		$done = false;
		try {
			$number = 0;
			$chunk = $first;
			$first = null;
			while ($chunk !== '') {
				$number++;
				if ($number > self::MULTIPART_MAX_PARTS) {
					throw new S3SignerException('The stream needs more than ' . self::MULTIPART_MAX_PARTS
						. ' parts of ' . $part_size . ' bytes, over the API cap.');
				}
				$resp = self::request('PUT', $creds, $bucket, $path,
					array('partNumber' => (string)$number, 'uploadId' => $upload_id),
					$chunk, strlen($chunk));
				$attempts += (int)$resp['attempts'];
				if ((int)$resp['status'] < 200 || (int)$resp['status'] >= 300) {
					$resp['retry_log'][] = 'multipart: streamed part ' . $number . ' failed; upload aborted';
					return self::with_stream_totals($resp, $bytes, hash_final($hash));
				}
				$etag = trim((string)($resp['headers']['etag'] ?? ''));
				if ($etag === '') {
					throw new S3SignerException('UploadPart returned no ETag for part ' . $number . '.');
				}
				$pending['etags'][$number] = $etag;

				// The next part starts with the byte peeked to decide the shape
				// (or with whatever the previous read left over), then fills to
				// the part size or to the end of the stream.
				$chunk = null;
				$chunk = self::read_up_to($fh, $part_size, $carry);
				$carry = '';
				hash_update($hash, $chunk);
				$bytes += strlen($chunk);
			}

			$pending['bytes']  = $bytes;
			$pending['sha256'] = hash_final($hash);
			$done = true;
			if (!$complete) {
				return self::stream_pending_result($pending, $attempts);
			}
			$final = self::complete_stream($pending);
			$final['attempts'] += $attempts;
			return $final;
		} finally {
			if (!$done) {
				self::abort_multipart($creds, $bucket, $path, $upload_id);
			}
		}
	}

	/**
	 * Finish a put_stream() that was asked not to complete: the single PUT of
	 * the held buffer, or CompleteMultipartUpload over the parts already up,
	 * with the same 200-with-<Error> guard as put_file_multipart(). Returns the
	 * ordinary response shape plus 'bytes' and 'sha256'. Any failure aborts the
	 * multipart upload, so nothing partial is left claimable.
	 */
	public static function complete_stream(array $pending) {
		$creds = $pending['creds']; $bucket = $pending['bucket']; $path = $pending['path'];
		$bytes = (int)$pending['bytes']; $sha256 = (string)$pending['sha256'];

		if ($pending['upload_id'] === null) {
			$buffer = (string)$pending['buffer'];
			$resp = self::request('PUT', $creds, $bucket, $path, array(), $buffer, strlen($buffer), $pending['content_type']);
			self::report_write($creds, $path, $resp, $bytes, $sha256);
			return self::with_stream_totals($resp, $bytes, $sha256);
		}

		$upload_id = $pending['upload_id'];
		$xml = self::build_complete_xml($pending['etags']);
		$done = false;
		try {
			$resp = null;
			for ($try = 1; $try <= self::MAX_ATTEMPTS; $try++) {
				$resp = self::request('POST', $creds, $bucket, $path, array('uploadId' => $upload_id),
					$xml, strlen($xml), 'application/xml');
				if ((int)$resp['status'] < 200 || (int)$resp['status'] >= 300) {
					$resp['retry_log'][] = 'multipart: CompleteMultipartUpload failed; upload aborted';
					return self::with_stream_totals($resp, $bytes, $sha256);
				}
				if (self::complete_body_ok($resp['body'])) {
					$done = true;
					self::report_write($creds, $path, $resp, $bytes, $sha256);
					return self::with_stream_totals($resp, $bytes, $sha256);
				}
				if ($try < self::MAX_ATTEMPTS) {
					self::retry_pause(self::RETRY_BASE_DELAY_SECONDS * (1 << ($try - 1)));
				}
			}
			$resp['retry_log'][] = 'multipart: CompleteMultipartUpload answered HTTP ' . $resp['status']
				. ' with an error body after ' . self::MAX_ATTEMPTS . ' attempts; upload aborted';
			$resp['status'] = 500;
			return self::with_stream_totals($resp, $bytes, $sha256);
		} finally {
			if (!$done) {
				self::abort_multipart($creds, $bucket, $path, $upload_id);
			}
		}
	}

	/**
	 * Decline a put_stream() that was asked not to complete. A multipart upload
	 * is aborted (best effort, as every abort is); a held buffer is simply
	 * dropped. Either way nothing of the stream is in backup storage afterwards.
	 */
	public static function abort_stream(array $pending) {
		if (!empty($pending['upload_id'])) {
			self::abort_multipart($pending['creds'], $pending['bucket'], $pending['path'], $pending['upload_id']);
		}
	}

	private static function stream_pending_result(array $pending, $attempts) {
		return array(
			'status' => 0, 'body' => '', 'headers' => array(), 'attempts' => (int)$attempts, 'retry_log' => array(),
			'bytes' => (int)$pending['bytes'], 'sha256' => (string)$pending['sha256'], 'pending' => $pending,
		);
	}

	private static function with_stream_totals(array $resp, $bytes, $sha256) {
		$resp['bytes'] = (int)$bytes;
		$resp['sha256'] = (string)$sha256;
		return $resp;
	}

	/**
	 * Read up to $bytes from a stream, stopping early only at end of stream.
	 * A pipe hands back whatever is ready on each fread(), so one call is not
	 * one part; this loops until the part is full or the producer has closed.
	 */
	private static function read_up_to($fh, $bytes, $prefix = '') {
		// Built in one string from the start: the caller's leftover bytes, then
		// what the stream gives. Joining a returned part to a prefix afterwards
		// made a second copy of the whole part, doubling an upload's peak.
		$chunk = (string)$prefix;
		$remaining = (int)$bytes - strlen($chunk);
		while ($remaining > 0) {
			$piece = fread($fh, min($remaining, 8388608));
			if ($piece === false || $piece === '') {
				if (feof($fh)) { break; }
				// Not EOF and nothing ready: a blocking stream does not do this,
				// but a non-blocking one can. Wait for data rather than spin.
				$r = array($fh); $w = null; $e = null;
				if (@stream_select($r, $w, $e, 1) === false) { break; }
				continue;
			}
			$chunk .= $piece;
			$remaining -= strlen($piece);
		}
		return $chunk;
	}

	/**
	 * Slice an object into upload parts: every part is $part_size except the
	 * last, which takes the remainder. Pure and public so the arithmetic —
	 * boundaries, the last part, the part-count cap — is testable without a
	 * network.
	 *
	 * Returns [['number' => 1-based part number, 'offset' => byte offset,
	 * 'bytes' => part length], ...].
	 */
	public static function plan_parts($size, $part_size = self::MULTIPART_PART_BYTES) {
		$size = (int)$size;
		$part_size = (int)$part_size;
		if ($size <= 0) {
			throw new S3SignerException('Cannot plan a multipart upload of ' . $size . ' bytes.');
		}
		if ($part_size <= 0) {
			throw new S3SignerException('Invalid multipart part size: ' . $part_size . '.');
		}
		$count = (int)ceil($size / $part_size);
		if ($count > self::MULTIPART_MAX_PARTS) {
			throw new S3SignerException('An object of ' . $size . ' bytes needs ' . $count
				. ' parts of ' . $part_size . ' bytes, over the ' . self::MULTIPART_MAX_PARTS . '-part API cap.');
		}
		$parts = [];
		for ($i = 0; $i < $count; $i++) {
			$offset = $i * $part_size;
			$parts[] = [
				'number' => $i + 1,
				'offset' => $offset,
				'bytes'  => min($part_size, $size - $offset),
			];
		}
		return $parts;
	}

	/**
	 * The CompleteMultipartUpload request body: every part number with the ETag
	 * the provider returned for it. Pure and public for the same testability
	 * reason as plan_parts().
	 *
	 * @param array $etags [part number => ETag as returned, quotes and all]
	 */
	public static function build_complete_xml(array $etags) {
		ksort($etags);
		$xml = '<CompleteMultipartUpload>';
		foreach ($etags as $number => $etag) {
			$xml .= '<Part><PartNumber>' . (int)$number . '</PartNumber><ETag>'
				. htmlspecialchars((string)$etag, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</ETag></Part>';
		}
		return $xml . '</CompleteMultipartUpload>';
	}

	/**
	 * Did a CompleteMultipartUpload body actually report completion? A 2xx status
	 * alone does not answer that — see the trap note at the call site. Pure and
	 * public so the trap has a test.
	 */
	public static function complete_body_ok($body) {
		return is_string($body) && $body !== ''
			&& !preg_match('#<Error\b#i', $body)
			&& stripos($body, 'CompleteMultipartUploadResult') !== false;
	}

	/**
	 * Best-effort AbortMultipartUpload. Called on every failure path; a failure
	 * here is logged and swallowed, because the caller is already reporting the
	 * real error and the bucket's cancel-unfinished-multipart lifecycle rule is
	 * the backstop for an abort that never lands.
	 */
	/**
	 * Abort one multipart upload and answer the provider's response: 2xx, or
	 * 404 for an upload already gone, is done. Throws on a transport failure.
	 */
	public static function abort_upload($creds, $bucket, $path, $upload_id) {
		return self::request('DELETE', $creds, $bucket, $path, ['uploadId' => $upload_id]);
	}

	private static function abort_multipart($creds, $bucket, $path, $upload_id) {
		if ($creds instanceof S3LinkSource) {
			// No link removes anything: the bucket's owner cancels every upload
			// a run opened and did not finish, when the run finishes or is
			// aborted.
			return;
		}
		try {
			self::abort_upload($creds, $bucket, $path, $upload_id);
		} catch (\Throwable $e) {
			error_log('S3Signer: could not abort multipart upload ' . $upload_id . ': ' . $e->getMessage());
		}
	}

	/** Read exactly $bytes from an open handle, or throw — a short read silently
	 *  truncating an upload part is the kind of corruption a signed per-part hash
	 *  exists to prevent, so it must not get as far as the wire. */
	private static function read_exactly($fh, $bytes, $local_path) {
		$chunk = '';
		$remaining = (int)$bytes;
		while ($remaining > 0) {
			$piece = fread($fh, min($remaining, 8388608));
			if ($piece === false || $piece === '') {
				throw new S3SignerException('Short read from ' . $local_path . ' ('
					. $remaining . ' of ' . $bytes . ' part bytes missing).');
			}
			$chunk .= $piece;
			$remaining -= strlen($piece);
		}
		return $chunk;
	}

	/**
	 * Low-level signed request. $body can be null (GET/DELETE), a stream resource
	 * (streamed PUT, signed UNSIGNED-PAYLOAD), or a string (a multipart part or a
	 * small XML control body, signed with its real payload hash).
	 *
	 * Transient provider failures are retried with backoff. A single HTTP 500 from
	 * the storage provider used to strand a backup on the node with no offsite copy
	 * and no way to retry short of running the whole backup again; see is_retryable()
	 * for what counts as transient and MAX_ATTEMPTS/RETRY_WINDOW_SECONDS for the
	 * bound. Returns ['status','body','headers','attempts','retry_log'].
	 *
	 * $extra_headers (lowercase names) are signed and sent: a Range on a ranged
	 * download. A HEAD asks for no body.
	 */
	private static function request($method, $creds, $bucket, $path, $params, $body = null, $body_size = 0, $content_type = null, $sink_file = null, array $extra_headers = []) {
		// A link source signs; this machine only sends. One link per request,
		// reused by its retries: it is good for longer than they take. The
		// link may require headers signed into it (an object lock): sent as
		// given, and a locked string body also carries its MD5.
		$link = null;
		if ($creds instanceof S3LinkSource) {
			$answer = $creds->link((string)$method, (string)$path, (array)$params, (int)$body_size);
			$link = is_array($answer) ? (string)$answer['url'] : (string)$answer;
			foreach ((array)(is_array($answer) ? ($answer['headers'] ?? []) : []) as $k => $v) {
				$extra_headers[strtolower((string)$k)] = (string)$v;
			}
			if (isset($extra_headers['x-amz-object-lock-mode']) && is_string($body) && !isset($extra_headers['content-md5'])) {
				$extra_headers['content-md5'] = base64_encode(md5($body, true));
			}
			$region = $scheme = $host = $canonical_uri = '';
		} else {
			$extra_headers = self::lock_headers($creds, (string)$method, (array)$params, $body) + $extra_headers;
			self::validate_creds($creds);
			$region = $creds['region'];
			list($scheme, $host, $canonical_uri) = self::locate($creds['endpoint'], $bucket, $path);
		}

		// The query as sent is the query as signed: sorted and encoded once.
		$query = [];
		foreach ((array)$params as $k => $v) {
			$query[(string)$k] = (string)$v;
		}
		$canonical_qs = AwsSigV4::canonicalQuery($query);

		// A streamed upload or a download-to-file gets the long per-attempt window;
		// everything else is a small control call.
		$is_transfer = ($body !== null || $sink_file !== null);
		$attempt_timeout = $is_transfer ? self::TRANSFER_TIMEOUT_SECONDS : self::TIMEOUT_SECONDS;
		$deadline = microtime(true) + $attempt_timeout + self::RETRY_WINDOW_SECONDS;

		$retry_log = [];
		$attempts_used = 0;
		$last = null;            // last real HTTP response, if any attempt got one
		$last_transport_error = '';

		while (true) {
			$attempts_used++;

			// A retry must replay the body from byte zero. curl consumed the stream
			// on the previous attempt while CURLOPT_INFILESIZE still claims the full
			// length, so without this rewind curl sends nothing and then blocks
			// waiting for data that never arrives until the timeout expires — a
			// silent hang, not an error. A stream that cannot seek cannot be
			// replayed at all, so stop rather than PUT a truncated object. String
			// bodies replay themselves and need none of this.
			if ($attempts_used > 1 && $body !== null && !is_string($body) && !@rewind($body)) {
				$retry_log[] = 'not retried: upload stream could not be rewound';
				$attempts_used--;
				break;
			}

			$result = ($link !== null)
				? self::attempt_link($method, $link, $body, $body_size, $content_type, $sink_file, $attempt_timeout, $extra_headers)
				: self::attempt(
					$method, $creds, $region, $scheme, $host, $canonical_uri, $query, $canonical_qs,
					$body, $body_size, $content_type, $sink_file, $attempt_timeout, $extra_headers
				);

			if (!$result['retryable']) {
				if ($result['transport_failed']) {
					throw new S3SignerException('curl failed: ' . $result['curl_error']
						. ($attempts_used > 1 ? ' (after ' . $attempts_used . ' attempts)' : ''));
				}
				return [
					'status'    => $result['status'],
					'body'      => $result['body'],
					'headers'   => $result['headers'],
					'attempts'  => $attempts_used,
					'retry_log' => $retry_log,
				];
			}

			if ($result['transport_failed']) {
				$last_transport_error = $result['curl_error'];
				$why = 'transport error ' . $result['curl_errno'] . ' (' . $result['curl_error'] . ')';
			} else {
				$last = $result;
				$msg = self::extract_error($result['body']);
				$why = 'HTTP ' . $result['status'] . ($msg ? ' ' . $msg : '');
			}

			if ($attempts_used >= ($is_transfer ? self::TRANSFER_MAX_ATTEMPTS : self::MAX_ATTEMPTS)) {
				$retry_log[] = "attempt {$attempts_used} failed ({$why}); no attempts left";
				break;
			}
			$delay = $is_transfer
				? self::TRANSFER_RETRY_FIRST_PAUSE_SECONDS * (4 ** ($attempts_used - 1))
				: self::RETRY_BASE_DELAY_SECONDS * (1 << ($attempts_used - 1));
			if (microtime(true) + $delay >= $deadline) {
				$retry_log[] = "attempt {$attempts_used} failed ({$why}); out of time budget";
				break;
			}
			$retry_log[] = "attempt {$attempts_used} failed ({$why}); retrying in {$delay}s";
			self::retry_pause($delay);
			// Jitter, so a fleet-wide provider blip does not resynchronise every
			// node's retry into the same instant.
			usleep((int)(mt_rand(0, 500000) * self::$retry_pause_scale));
		}

		if ($last === null) {
			throw new S3SignerException('curl failed after ' . $attempts_used . ' attempt(s): ' . $last_transport_error);
		}
		return [
			'status'    => $last['status'],
			'body'      => $last['body'],
			'headers'   => $last['headers'],
			'attempts'  => $attempts_used,
			'retry_log' => $retry_log,
		];
	}

	/**
	 * One signed HTTP attempt. Signing lives here, not in the caller, because
	 * x-amz-date is part of the signature: SigV4 rejects a stale timestamp, so a
	 * replayed request would start failing with 403 the moment a backoff pushed it
	 * past the provider's clock-skew window. Every attempt signs afresh.
	 *
	 * Returns the raw outcome plus a 'retryable' verdict; the caller owns the loop.
	 */
	private static function attempt($method, $creds, $region, $scheme, $host, $canonical_uri, array $query, $canonical_qs,
	                                $body, $body_size, $content_type, $sink_file, $attempt_timeout, array $extra_headers = []) {

		// No body: SHA256(""). String body (a multipart part, a control XML): its
		// real hash, so the provider verifies the bytes it received are the bytes
		// that were signed. Stream body: UNSIGNED-PAYLOAD, because the payload
		// hash must be known before the first byte is sent and a stream is not
		// read twice.
		if ($body === null) {
			$payload_hash = hash('sha256', '');
		} elseif (is_string($body)) {
			$payload_hash = hash('sha256', $body);
		} else {
			$payload_hash = 'UNSIGNED-PAYLOAD';
		}

		// Every header sent is signed: curl sends exactly these, nothing
		// changes them afterwards.
		$headers = [];
		if ($content_type !== null) {
			$headers['content-type'] = $content_type;
		}
		if ($body !== null && $body_size > 0) {
			$headers['content-length'] = (string)$body_size;
		}
		foreach ($extra_headers as $k => $v) {
			$headers[strtolower((string)$k)] = (string)$v;
		}

		$signed = AwsSigV4::signHeaders([
			'method'              => (string)$method,
			'host'                => $host,
			'path'                => $canonical_uri,
			'query'               => $query,
			'headers'             => $headers,
			'payload_hash'        => $payload_hash,
			'service'             => self::SERVICE,
			'region'              => $region,
			'access_key'          => $creds['access_key'],
			'secret_key'          => $creds['secret_key'],
			'time'                => self::now(),
			'double_encode_path'  => false,
			'sign_content_sha256' => true,
		]);
		$authorization = $signed['Authorization'];
		unset($signed['Authorization']);
		$headers = $signed + $headers;
		ksort($headers);

		$url = $scheme . '://' . $host . $canonical_uri . ($canonical_qs !== '' ? '?' . $canonical_qs : '');

		// curl sets Host itself.
		$curl_headers = ['Authorization: ' . $authorization];
		foreach ($headers as $k => $v) {
			$curl_headers[] = $k . ': ' . $v;
		}

		return self::execute($method, $url, $curl_headers, $body, $body_size, $sink_file, $attempt_timeout, $extra_headers);
	}

	/**
	 * One attempt on a link a source signed. The signature is in the URL, so
	 * nothing is signed here and no x-amz header is sent: a link signs the
	 * host alone, and an unsigned x-amz header would void it.
	 */
	private static function attempt_link($method, $url, $body, $body_size, $content_type, $sink_file, $attempt_timeout, array $extra_headers = []) {
		$curl_headers = [];
		if ($content_type !== null) {
			$curl_headers[] = 'content-type: ' . $content_type;
		}
		if ($body !== null && $body_size > 0) {
			$curl_headers[] = 'content-length: ' . (string)$body_size;
		}
		foreach ($extra_headers as $k => $v) {
			$curl_headers[] = strtolower((string)$k) . ': ' . (string)$v;
		}
		return self::execute($method, $url, $curl_headers, $body, $body_size, $sink_file, $attempt_timeout, $extra_headers);
	}

	/** The HTTP half of an attempt: send, read the answer, and say whether a retry could help. */
	private static function execute($method, $url, array $curl_headers, $body, $body_size, $sink_file, $attempt_timeout, array $extra_headers) {
		if (self::$test_transport !== null) {
			$answer = (array)(self::$test_transport)($method, $url, $curl_headers);
			return [
				'transport_failed' => false, 'curl_errno' => 0, 'curl_error' => '',
				'status' => (int)($answer['status'] ?? 200), 'body' => (string)($answer['body'] ?? ''),
				'headers' => (array)($answer['headers'] ?? []), 'retryable' => false,
			];
		}
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $curl_headers);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::TIMEOUT_SECONDS);
		curl_setopt($ch, CURLOPT_TIMEOUT, $attempt_timeout);
		if ($method === 'HEAD') {
			curl_setopt($ch, CURLOPT_NOBODY, true);
		}

		$sink = null;
		if ($sink_file !== null) {
			// Streaming download to disk: write the body straight to the sink file
			// so a multi-GB archive never lands whole in RAM. Opened fresh on every
			// attempt — 'wb' truncates, so a partial body from a failed attempt can
			// never be prepended to the next one's.
			$sink = fopen($sink_file, 'wb');
			if (!$sink) {
				throw new S3SignerException('Cannot open sink file: ' . $sink_file);
			}
			curl_setopt($ch, CURLOPT_FILE, $sink);
		} else {
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_HEADER, true); // include response headers in body
			if (is_string($body)) {
				curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
			} elseif ($body !== null) {
				curl_setopt($ch, CURLOPT_UPLOAD, true);
				curl_setopt($ch, CURLOPT_INFILE, $body);
				curl_setopt($ch, CURLOPT_INFILESIZE, $body_size);
			}
		}

		$raw = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$header_size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		$curl_errno = curl_errno($ch);
		$curl_err = curl_error($ch);
		if ($sink !== null) {
			fclose($sink);
		}

		$transport_failed = ($raw === false);
		$resp_body = '';
		$resp_headers = [];

		if ($sink_file !== null) {
			// A ranged download is answered 206; a provider that sends the
			// whole object for a span covering it answers 200.
			$sink_ok = $status === 200 || ($status === 206 && isset($extra_headers['range']));
			if ($transport_failed || !$sink_ok) {
				// Error responses are small XML — hand them back, then drop the
				// file so a failed download never leaves a bogus archive behind.
				if (!$transport_failed) {
					$resp_body = (string) @file_get_contents($sink_file);
				}
				@unlink($sink_file);
			}
		} elseif (!$transport_failed) {
			$resp_headers = self::parse_headers(substr($raw, 0, $header_size));
			$resp_body = substr($raw, $header_size);
		}

		return [
			'transport_failed' => $transport_failed,
			'curl_errno'       => $curl_errno,
			'curl_error'       => $curl_err,
			'status'           => $status,
			'body'             => $resp_body,
			'headers'          => $resp_headers,
			'retryable'        => $transport_failed
				? self::is_retryable(0, $curl_errno)
				: self::is_retryable($status, 0),
		];
	}

	/**
	 * Is this failure worth trying again?
	 *
	 * Transient: the provider's own 5xx (Backblaze B2 answers a blip with
	 * `500 internal incident`), throttling, request timeout, and the transport
	 * errors that mean the connection died rather than the request being wrong.
	 * Everything else — 403 signature, 404, 400 — is deterministic, so a retry
	 * only burns the time budget and buries the real message.
	 *
	 * Pure and public so the policy can be tested without a network.
	 */
	public static function is_retryable($status, $curl_errno = 0) {
		if ($curl_errno) {
			return in_array((int)$curl_errno, [
				CURLE_COULDNT_RESOLVE_HOST,
				CURLE_COULDNT_CONNECT,
				CURLE_OPERATION_TIMEDOUT,
				CURLE_SSL_CONNECT_ERROR,
				CURLE_PARTIAL_FILE,
				CURLE_GOT_NOTHING,
				CURLE_SEND_ERROR,
				CURLE_RECV_ERROR,
			], true);
		}
		$status = (int)$status;
		if ($status === 408 || $status === 429) return true;
		return $status >= 500 && $status <= 599;
	}

	/**
	 * Wall-clock ceiling one transfer can occupy, retries and backoff included.
	 * Job steps that shell out to the node uploader size their own timeout from
	 * this so the two cannot drift apart — a step budget smaller than the retry
	 * budget would have the agent kill the upload mid-retry.
	 */
	public static function transfer_budget_seconds() {
		return self::TRANSFER_TIMEOUT_SECONDS + self::RETRY_WINDOW_SECONDS;
	}

	public static function extract_error($xml_body) {
		if (empty($xml_body)) return null;
		if (preg_match('#<Message>(.*?)</Message>#s', $xml_body, $m)) return trim($m[1]);
		if (preg_match('#<Code>(.*?)</Code>#s', $xml_body, $m)) return trim($m[1]);
		return null;
	}

	/**
	 * A failed response in words for an error message: the provider's own
	 * message (or the status), and how many tries it took when more than one,
	 * so a reader can tell a refusal from a provider that stayed busy.
	 */
	public static function failure_text(array $resp): string {
		$msg = self::extract_error((string)($resp['body'] ?? '')) ?: ('HTTP ' . (int)($resp['status'] ?? 0));
		$n = (int)($resp['attempts'] ?? 1);
		return $msg . ($n > 1 ? ' (after ' . $n . ' attempts)' : '');
	}

	/**
	 * A URL that reads ONE object, for a bounded number of seconds, and can do
	 * nothing else.
	 *
	 * This exists so that a node fetching a backup back out of the bucket never
	 * receives a bucket credential. What the node gets is not a narrower
	 * credential; it is not a credential. It names one object key, it expires,
	 * and it cannot be re-pointed: the object key is inside the signature.
	 *
	 * @param string $path    Object path after the bucket, leading slash required.
	 * @param int    $expires Seconds the URL stays valid; see presign().
	 */
	public static function presign_get($creds, $bucket, $path, $expires = 3600) {
		return self::presign($creds, $bucket, $path, 'GET', [], $expires);
	}

	/**
	 * Presign one request: SigV4 query-string form, valid for minutes, signed
	 * with a credential the requester never sees. This is the platform's one
	 * presigner. A node fetching a backup back and the backup storage broker
	 * handing a site a link for every object it writes or reads both use it, so
	 * no machine but the target's owner ever holds a storage credential. The
	 * standard is honoured the same way by every provider in StorageProvider.
	 *
	 * The verb and the query vary: GET for a read, PUT for a single upload,
	 * POST ?uploads to open a multipart upload, PUT ?partNumber&uploadId for
	 * each part, POST ?uploadId to complete. The payload is UNSIGNED-PAYLOAD
	 * (the URL is signed before the bytes exist) and only the host header is
	 * signed, so the fetching side sets nothing but the URL. A URL signs one key
	 * and one verb. DELETE is refused by construction: nothing hands out a link
	 * that removes an object.
	 *
	 * @param array  $creds   ['access_key','secret_key','region','endpoint']
	 * @param string $bucket  Bucket name.
	 * @param string $path    The object key, with or without a leading slash.
	 * @param string $method  GET | PUT | POST | HEAD
	 * @param array  $query   Extra query parameters, signed with the URL
	 *                        (['uploads' => ''], ['partNumber' => '3', 'uploadId' => '…']).
	 * @param int    $expires Seconds the URL stays valid, clamped to 60 and to the
	 *                        SigV4 ceiling of seven days; callers pass the
	 *                        smallest window the transfer can finish in.
	 * @param array  $headers Headers signed into the URL, which the request must
	 *                        then carry exactly ([name => value]): an object lock,
	 *                        which the holder of the link cannot leave out.
	 */
	public static function presign($creds, $bucket, $path, $method = 'GET', array $query = [], $expires = 3600, array $headers = []) {
		if ($creds instanceof S3LinkSource) {
			// A source signs what it signs; a read is the one link a holder of
			// no key is handed to pass on (a verify's download).
			if (strtoupper(trim((string)$method)) !== 'GET' || $query || $headers) {
				throw new S3SignerException('Only a read is presigned on a machine that holds no storage key.');
			}
			if ($creds instanceof S3LinkReader) {
				return $creds->read_link('/' . ltrim((string)$path, '/'), (int)$expires);
			}
			$answer = $creds->link('GET', '/' . ltrim((string)$path, '/'), [], 0);
			return is_array($answer) ? (string)$answer['url'] : (string)$answer;
		}
		self::validate_creds($creds);

		$method = strtoupper(trim((string)$method));
		if (!in_array($method, ['GET', 'PUT', 'POST', 'HEAD'], true)) {
			throw new S3SignerException('Refusing to presign a ' . $method . ' request.');
		}
		$expires = (int)$expires;
		if ($expires < 60) { $expires = 60; }
		if ($expires > 604800) { $expires = 604800; }   // SigV4 ceiling: 7 days

		list($scheme, $host, $canonical_uri) = self::locate($creds['endpoint'], $bucket, '/' . ltrim((string)$path, '/'));

		$signed = [];
		foreach ($headers as $k => $v) {
			$signed[strtolower(trim((string)$k))] = trim((string)$v);
		}
		$params = [];
		foreach ($query as $k => $v) {
			$params[(string)$k] = (string)$v;
		}

		return $scheme . '://' . $host . $canonical_uri . '?' . AwsSigV4::presignQuery([
			'method'             => $method,
			'host'               => $host,
			'path'               => $canonical_uri,
			'query'              => $params,
			'headers'            => $signed,
			'payload_hash'       => 'UNSIGNED-PAYLOAD',
			'service'            => self::SERVICE,
			'region'             => $creds['region'],
			'access_key'         => $creds['access_key'],
			'secret_key'         => $creds['secret_key'],
			'time'               => self::now(),
			'expires'            => $expires,
			'double_encode_path' => false,
		]);
	}

	/**
	 * The unsigned address of one object, the form every request uses. The
	 * bucket-privacy check fetches it anonymously.
	 */
	public static function object_url($endpoint, $bucket, $key) {
		list($scheme, $host, $uri) = self::locate($endpoint, $bucket, '/' . ltrim((string)$key, '/'));
		return $scheme . '://' . $host . $uri;
	}

	/**
	 * Where a request for one object goes: [scheme, host, canonical URI]. Path
	 * style puts the bucket first in the path (host/bucket/key); a provider
	 * whose catalogue entry addresses buckets as host labels gets
	 * bucket.host/key (StorageProvider::virtual_host()). The bucket is
	 * encoded, the slashes in the key are kept.
	 */
	private static function locate($endpoint, $bucket, $path) {
		list($scheme, $host) = self::endpoint($endpoint);
		if (StorageProvider::virtual_host($endpoint, $bucket)) {
			return [$scheme, $bucket . '.' . $host, self::encode_path($path)];
		}
		return [$scheme, $host, '/' . rawurlencode($bucket) . self::encode_path($path)];
	}

	/**
	 * An endpoint as [scheme, host], where host carries a non-default port. A bare
	 * host (us-east-1.linodeobjects.com) is read as https, the scheme every provider
	 * serves; a stored endpoint may be either shape, so every signer reads it here.
	 */
	public static function endpoint($endpoint) {
		$endpoint = trim((string)$endpoint);
		$parsed = parse_url(strpos($endpoint, '://') === false ? 'https://' . $endpoint : $endpoint);
		if (empty($parsed['host'])) {
			throw new S3SignerException('Invalid endpoint: ' . $endpoint);
		}
		// The port belongs in the host for the URL and for the signature alike:
		// curl sends `Host: host:port`, and SigV4 signs the host header. Matters for
		// self-hosted endpoints (MinIO and friends), which are usually host:port.
		return [strtolower($parsed['scheme'] ?? 'https'),
			$parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '')];
	}

	/** The signing clock: the real one, or a test's fixed one. */
	private static function now() {
		return self::$test_clock ?? time();
	}

	/**
	 * Sign at a fixed time for the rest of this process; null restores the
	 * real clock. Test processes only.
	 */
	public static function useTestClock(?int $time) {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('S3Signer::useTestClock is for test processes only.');
		}
		self::$test_clock = $time;
	}

	/**
	 * Hand every signed request to $fn($method, $url, $curl_headers) instead
	 * of curl, which answers ['status', 'body', 'headers']; null restores the
	 * network. Test processes only.
	 */
	public static function useTestTransport(?callable $fn) {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('S3Signer::useTestTransport is for test processes only.');
		}
		self::$test_transport = $fn;
	}

	private static function validate_creds($creds) {
		foreach (['access_key', 'secret_key', 'region', 'endpoint'] as $f) {
			if (empty($creds[$f])) {
				throw new S3SignerException("Missing required credential field: {$f}");
			}
		}
	}

	private static function encode_path($path) {
		if ($path === '' || $path === '/') return '/';
		// Keep slashes, encode everything else per segment.
		$parts = explode('/', $path);
		return implode('/', array_map('rawurlencode', $parts));
	}

	private static function parse_headers($raw) {
		$headers = [];
		foreach (preg_split("/\r?\n/", $raw) as $line) {
			if (strpos($line, ':') === false) continue;
			list($k, $v) = explode(':', $line, 2);
			$headers[strtolower(trim($k))] = trim($v);
		}
		return $headers;
	}
}
?>
