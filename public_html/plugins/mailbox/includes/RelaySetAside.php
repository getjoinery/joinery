<?php
/**
 * RelaySetAside - the sealed files of relay mail this site could not store.
 *
 * A message that fails again and again, or on which the program died three
 * times, is taken off the relay and kept here as the relay sealed it, in
 * {site root}/storage/relay_set_aside/, for KEEP_DAYS. RelaySpoolConsumer
 * tries each again after every new release and once a day; the row in
 * RelayWaiting says which files there are and when the next try is due.
 *
 * It is written in full, checked against the relay's copy and flushed to the
 * disk before keep() returns, because the relay is told to delete its own
 * right after.
 *
 * @version 1.0
 */
class RelaySetAside {

	/** How long a file is kept. */
	const KEEP_DAYS = 30;

	/** The most the folder may hold. What no longer fits stays on the relay, which has a limit of its own. */
	const MAX_BYTES = 1073741824;

	/** @var string|null another folder, for a test */
	private static $dir = null;

	public static function useFolderForTest(?string $dir): void {
		self::$dir = $dir;
	}

	public static function dir(): string {
		return self::$dir ?? rtrim(PathHelper::getSiteRoot(), '/') . '/storage/relay_set_aside';
	}

	/** The two files of one entry: [the sealed artifact, its sidecar]. The second need not exist. */
	public static function files(RelayWaiting $row): array {
		$name = self::dir() . '/' . intval($row->get('mrw_mrl_mailbox_relay_id')) . '-'
			. preg_replace('/[^A-Za-z0-9._-]/', '', (string)$row->get('mrw_spool_id'));
		return array($name . '.' . ($row->get('mrw_kind') === 'direct' ? 'direct' : 'seal'), $name . '.meta');
	}

	/**
	 * Keep a fetched entry. Throws when it cannot be kept whole, and then
	 * leaves nothing behind.
	 *
	 * The sidecar of mail sealed to its owner's own key goes without the
	 * envelope sender: nothing about such a message is kept in the clear that
	 * storing it does not need.
	 */
	public static function keep(RelayWaiting $row, string $artifact, string $meta_path): void {
		$dir = self::dir();
		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new \RuntimeException('the folder ' . $dir . ' cannot be made');
		}
		$bytes = (int)@filesize($artifact);
		if ($bytes <= 0) {
			throw new \RuntimeException('there is no file to keep');
		}
		if (DiskAllowance::isFull() || !DiskSpace::roomFor($bytes, array($dir)) || self::held() + $bytes > self::MAX_BYTES) {
			throw new \RuntimeException('there is no room for it in ' . $dir);
		}
		list($to, $to_meta) = self::files($row);
		try {
			if (is_file($meta_path)) {
				$meta = json_decode((string)file_get_contents($meta_path), true);
				if (is_array($meta) && ($meta['key_kind'] ?? 'transport') !== 'transport') {
					unset($meta['envelope_sender']);
				}
				self::write($to_meta, is_array($meta) ? (string)json_encode($meta) : (string)file_get_contents($meta_path));
			}
			$in = fopen($artifact, 'rb');
			if ($in === false) {
				throw new \RuntimeException('the fetched file cannot be read');
			}
			self::write($to, $in);
			fclose($in);
			clearstatcache(true, $to);
			if ((int)@filesize($to) !== $bytes) {
				throw new \RuntimeException('the disk took only part of it');
			}
		} catch (\Throwable $e) {
			self::drop($row);
			throw $e;
		}
	}

	/** Delete the files of one entry. */
	public static function drop(RelayWaiting $row): void {
		foreach (self::files($row) as $file) {
			@unlink($file);
		}
	}

	/** Delete what no row speaks for any more (its relay was deleted), well after its time. */
	public static function sweep(): void {
		foreach (glob(self::dir() . '/*') ?: array() as $file) {
			if ((int)@filemtime($file) < time() - (self::KEEP_DAYS + 2) * 86400) {
				@unlink($file);
			}
		}
	}

	/** Bytes in the folder. */
	private static function held(): int {
		$bytes = 0;
		foreach (glob(self::dir() . '/*') ?: array() as $file) {
			$bytes += (int)@filesize($file);
		}
		return $bytes;
	}

	/** Write $from (bytes or an open file) to $path, whole and on the disk, or throw. */
	private static function write(string $path, $from): void {
		$tmp = $path . '.part';
		$out = @fopen($tmp, 'wb');
		if ($out === false) {
			throw new \RuntimeException($path . ' cannot be written');
		}
		@chmod($tmp, 0600);
		$done = is_resource($from) ? stream_copy_to_stream($from, $out) !== false : fwrite($out, $from) === strlen($from);
		$done = $done && fflush($out) && fsync($out);
		$done = fclose($out) && $done;
		if (!$done || !@rename($tmp, $path)) {
			@unlink($tmp);
			throw new \RuntimeException($path . ' could not be written whole');
		}
	}
}
?>
