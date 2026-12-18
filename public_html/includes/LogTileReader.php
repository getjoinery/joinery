<?php
/**
 * LogTileReader - reads a Rekor v2 log as it is served: its signed
 * checkpoint, and its entries in bundles of 256 (C2SP tlog-tiles).
 *
 * Rekor v2 has no search. What a log serves is its latest checkpoint
 * (/api/v2/checkpoint, a signed note naming the tree size and root) and its
 * entries, 256 to a file, at /api/v2/tile/entries/<N> - N being the entry
 * index divided by 256, written in groups of three digits with every group
 * but the last prefixed by x (index 142718338 is bundle 557493, path
 * x557/493). The newest bundle of a tree whose size is not a multiple of 256
 * is partial and is served as <path>.p/<count>; once the tree fills it, the
 * full bundle is served and the partial one may not be. An entry bundle is each
 * entry's bytes behind a two-byte big-endian length.
 *
 * Used by utils/verify_release.php to compare a release's stored entry with
 * what the log serves at its index, and by server_manager's ReleaseLogTail to
 * read every new entry for ones under our statement keys. A node never reads
 * the log.
 *
 * @version 1.2 - readAhead(): the full bundles a reader in order asks for next are fetched several at a time.
 *                One request after another read the log slower than it grew.
 * @version 1.1 - bundle() and bundleRaw(): a whole entry bundle, for reading the log in order
 * @version 1.0
 */
class LogTileReader {

	const ENTRIES_PER_TILE = 256;

	/** Full bundles fetched at a time by readAhead(). */
	const AHEAD = 16;

	/** @var callable (string $url): array{status:int, body:string} */
	private $transport;

	/** @var callable|null (string[] $urls): array url => {status:int, body:string}, a URL that failed left out */
	private $many;

	/** @var array url => body, fetched by readAhead() and not yet asked for */
	private $ahead = array();

	/** @var array|null {base, first tile, tile after the last} of the batch readAhead() last asked for */
	private $ahead_span = null;

	/**
	 * @param callable|null $transport HTTP GET, injected by tests; curl by default
	 * @param callable|null $many      several GETs at once, injected by tests; curl by default. A reader
	 *                                 given a transport and no $many fetches nothing ahead.
	 */
	public function __construct($transport = null, $many = null) {
		$this->transport = $transport ?: array(__CLASS__, 'curlGet');
		$this->many = $many ?: ($transport ? null : array(__CLASS__, 'curlGetMany'));
	}

	/**
	 * The log's current checkpoint, verified against the key held for its
	 * origin: {origin, tree_size, root_hash}.
	 *
	 * @param array $log_keys origin => Ed25519 DER
	 */
	public function checkpoint($origin, array $log_keys) {
		$note = $this->get(self::base($origin) . '/api/v2/checkpoint');
		$checkpoint = TransparencyProof::verifyCheckpoint($note, $log_keys);
		if ($checkpoint['origin'] !== $origin) {
			throw new TransparencyProofException("the checkpoint served by {$origin} is for {$checkpoint['origin']}");
		}
		return $checkpoint;
	}

	/** The bytes of entry $index, from the log's entry bundle holding it. */
	public function entry($origin, $index, $tree_size) {
		if ($index < 0 || $index >= $tree_size) {
			throw new TransparencyProofException("entry {$index} is past the end of {$origin}'s tree ({$tree_size} entries)");
		}
		$tile = intdiv($index, self::ENTRIES_PER_TILE);
		$entries = $this->bundle($origin, $tile, $tree_size);
		$at = $index % self::ENTRIES_PER_TILE;
		if (!isset($entries[$at])) {
			throw new TransparencyProofException("{$origin}'s entry bundle {$tile} holds " . count($entries) . " entries, not entry {$index}");
		}
		return $entries[$at];
	}

	/**
	 * The entries of bundle $tile in a tree of $tree_size entries, in order:
	 * all 256, or as many as the tree holds when it is the newest bundle.
	 * The raw bytes are returned beside them, for a caller that searches the
	 * whole bundle before splitting it: {bytes, entries}.
	 */
	public function bundleRaw($origin, $tile, $tree_size) {
		$in_tile = min(self::ENTRIES_PER_TILE, $tree_size - $tile * self::ENTRIES_PER_TILE);
		if ($tile < 0 || $in_tile <= 0) {
			throw new TransparencyProofException("entry bundle {$tile} is past the end of {$origin}'s tree ({$tree_size} entries)");
		}
		$full = self::base($origin) . '/api/v2/tile/entries/' . self::tilePath($tile);
		if ($in_tile < self::ENTRIES_PER_TILE) {
			// The newest bundle is partial. The tree may have filled it since
			// the checkpoint was read, and a log may stop serving a partial
			// bundle once the full one exists, so a miss asks for the full one.
			$res = call_user_func($this->transport, $full . '.p/' . $in_tile);
			$bytes = (int)$res['status'] === 200 ? (string)$res['body'] : $this->get($full);
		} else {
			$bytes = $this->get($full);
		}
		return array('bytes' => $bytes, 'entries' => self::bundleEntries($bytes));
	}

	/**
	 * Fetch bundle $tile and the full bundles after it, AHEAD at a time, so
	 * the bundleRaw() calls that follow in order are answered without a
	 * request each. Called before every bundleRaw() of a reader going through
	 * the log; it does nothing while $tile is within the batch last asked for,
	 * so a bundle that batch failed on is not a reason to ask for the batch again. Only full bundles
	 * are fetched (the newest, partial one is bundleRaw()'s to ask for), and
	 * only an HTTP 200 that arrived whole is kept: anything else is left for
	 * bundleRaw() to ask for and report. The bytes are the log's, held to
	 * nothing here, exactly as bundleRaw() returns them.
	 */
	public function readAhead($origin, $tile, $tree_size) {
		if ($this->many === null || $tile < 0) {
			return;
		}
		$base = self::base($origin) . '/api/v2/tile/entries/';
		if ($this->ahead_span !== null && $this->ahead_span[0] === $base && $tile >= $this->ahead_span[1] && $tile < $this->ahead_span[2]) {
			return;
		}
		$this->ahead = array();
		$this->ahead_span = null;
		$full = intdiv($tree_size, self::ENTRIES_PER_TILE);
		$urls = array();
		for ($t = $tile; $t < $full && count($urls) < self::AHEAD; $t++) {
			$urls[] = $base . self::tilePath($t);
		}
		if (count($urls) < 2) {
			return;
		}
		$this->ahead_span = array($base, $tile, $tile + count($urls));
		try {
			$got = call_user_func($this->many, $urls);
		} catch (\Throwable $e) {
			return;
		}
		foreach ($urls as $url) {
			if (isset($got[$url]) && (int)$got[$url]['status'] === 200) {
				$this->ahead[$url] = (string)$got[$url]['body'];
			}
		}
	}

	/** The entries of bundle $tile, as bundleRaw() reads them. */
	public function bundle($origin, $tile, $tree_size) {
		return $this->bundleRaw($origin, $tile, $tree_size)['entries'];
	}

	/** A tile number as C2SP writes it in a path: 557493 is x557/493, 5 is 005. */
	public static function tilePath($n) {
		$groups = array();
		do {
			array_unshift($groups, sprintf('%03d', $n % 1000));
			$n = intdiv($n, 1000);
		} while ($n > 0);
		$last = array_pop($groups);
		return implode('', array_map(function ($g) { return 'x' . $g . '/'; }, $groups)) . $last;
	}

	/** The entries of an entry bundle, in order. */
	public static function bundleEntries($bytes) {
		$entries = array();
		$at = 0;
		$len = strlen($bytes);
		while ($at < $len) {
			if ($at + 2 > $len) {
				throw new TransparencyProofException('an entry bundle ends inside an entry length');
			}
			$size = unpack('n', substr($bytes, $at, 2))[1];
			if ($at + 2 + $size > $len) {
				throw new TransparencyProofException('an entry bundle ends inside an entry');
			}
			$entries[] = substr($bytes, $at + 2, $size);
			$at += 2 + $size;
		}
		return $entries;
	}

	private static function base($origin) {
		if (!preg_match('/^[a-z0-9.-]+$/', (string)$origin)) {
			throw new TransparencyProofException("{$origin} is not a log origin");
		}
		return 'https://' . $origin;
	}

	private function get($url) {
		if (isset($this->ahead[$url])) {
			$body = $this->ahead[$url];
			unset($this->ahead[$url]);
			return $body;
		}
		$res = call_user_func($this->transport, $url);
		if ((int)$res['status'] !== 200) {
			throw new TransparencyProofException("{$url} answered HTTP {$res['status']}");
		}
		return (string)$res['body'];
	}

	/** Default transport: curl, TLS verified. */
	public static function curlGet($url) {
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_SSL_VERIFYPEER => true,
		));
		$body = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$error = curl_error($ch);
		if ($body === false) {
			throw new TransparencyProofException("could not fetch {$url}: {$error}");
		}
		return array('status' => $status, 'body' => (string)$body);
	}

	/**
	 * Default for several GETs at once: curl, TLS verified, over connections
	 * kept from one call to the next. Returns url => {status, body} for each
	 * transfer curl finished without an error; one cut short or timed out is
	 * left out, never returned as a short body.
	 */
	public static function curlGetMany(array $urls) {
		static $multi = null;
		if ($multi === null) {
			$multi = curl_multi_init();
			curl_multi_setopt($multi, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
			curl_multi_setopt($multi, CURLMOPT_MAX_HOST_CONNECTIONS, 8);
		}
		$handles = array();
		foreach ($urls as $url) {
			$ch = curl_init($url);
			curl_setopt_array($ch, array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_SSL_VERIFYPEER => true,
			));
			curl_multi_add_handle($multi, $ch);
			$handles[spl_object_id($ch)] = array($url, $ch);
		}
		do {
			$status = curl_multi_exec($multi, $running);
			if ($running && $status === CURLM_OK) {
				curl_multi_select($multi, 1.0);
			}
		} while ($running && $status === CURLM_OK);
		$ok = array();
		while (($info = curl_multi_info_read($multi)) !== false) {
			if ($info['msg'] === CURLMSG_DONE && $info['result'] === CURLE_OK) {
				$ok[spl_object_id($info['handle'])] = true;
			}
		}
		$out = array();
		foreach ($handles as $id => $pair) {
			list($url, $ch) = $pair;
			if (isset($ok[$id])) {
				$out[$url] = array('status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => (string)curl_multi_getcontent($ch));
			}
			curl_multi_remove_handle($multi, $ch);
		}
		return $out;
	}
}
