<?php
/**
 * WebFolder - how a process that runs as root writes into a folder the web
 * user can change: static_files/, uploads/, and whatever is below them.
 *
 * Whoever owns a folder can rename any entry in it and put a link under its
 * name. Root writing there by path would follow that link, and write, replace
 * or remove a file anywhere on the machine. So root does not write there as
 * root: run() becomes the web user for the length of one function, and a link
 * then reaches only what the web user could change without it. What is written
 * belongs to the web user, as everything else in the folder does.
 *
 *   WebFolder::place($archive, $static_dir . '/themes/x.tar.gz');
 *   WebFolder::run($static_dir, function () use ($old) { unlink($old); });
 *
 * A process that is not root, or a folder no web user can change, is left as
 * it is: the function simply runs.
 *
 * NO COMMAND IS STARTED INSIDE run(), AND NOTHING EXITS THERE. Only the
 * effective user changes, so that the process can change back; a shell started
 * there puts its real user, root, back in effect. An exit skips the change
 * back, and what runs at shutdown would run as the web user.
 * tests/unit/web_folder_test.php reads every caller for both.
 *
 * @version 1.0
 */
final class WebFolder {

	/**
	 * Run $fn as the web user where this process is root and the web user can
	 * change $path or a folder on the way to it; as it is otherwise. Returns
	 * what $fn returns. Throws, with nothing done, when the web user cannot
	 * be become.
	 */
	public static function run(string $path, callable $fn) {
		if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
			return $fn();
		}
		$web = posix_getpwnam(DeploymentHelper::WEB_USER);
		if ($web === false || !self::webUserCanChange($path, (int)$web['uid'], (int)$web['gid'])) {
			return $fn();
		}
		try {
			if (!posix_initgroups($web['name'], $web['gid']) || !posix_setegid($web['gid']) || !posix_seteuid($web['uid'])
				|| posix_geteuid() !== (int)$web['uid']) {
				throw new Exception('cannot become ' . $web['name'] . ' to write in ' . $path);
			}
			clearstatcache();
			return $fn();
		} finally {
			clearstatcache();
			if (!posix_seteuid(0) || !posix_setegid(0) || !posix_initgroups('root', 0)) {
				// Half changed back is a process nobody planned for.
				fwrite(STDERR, "WebFolder: could not become root again after writing in {$path}; stopping\n");
				exit(1);
			}
		}
	}

	/**
	 * Whether the web user can rename or replace something on the way to
	 * $path: it owns one of the folders, or may write one through its group or
	 * as anybody (a sticky folder like /tmp lets nobody rename another's
	 * entries). A part that does not exist yet says nothing of its own. Both
	 * the path as given and the path its links lead to are looked at; before
	 * the first folder found here nobody but root or the tree's owner can have
	 * changed either.
	 */
	public static function webUserCanChange(string $path, int $web_uid, int $web_gid): bool {
		clearstatcache();
		$real = $path;
		while ($real !== '/' && $real !== '.' && $real !== '' && !file_exists($real)) {
			$real = dirname($real);
		}
		foreach (array_unique(array($path, (string)realpath($real))) as $way) {
			for ($p = $way; $p !== '' && $p !== '.'; $p = dirname($p)) {
				$st = @stat($p);
				if ($st !== false && ($st['mode'] & 0170000) === 0040000 && self::changeableBy($st, $web_uid, $web_gid)) {
					return true;
				}
				if ($p === dirname($p)) {
					break;
				}
			}
		}
		return false;
	}

	/** Whether that user can rename the entries of a folder with this stat. */
	private static function changeableBy(array $st, int $uid, int $gid): bool {
		if ($st['uid'] === $uid) {
			return true;
		}
		$writes = ($st['mode'] & 0002) !== 0 || ($st['gid'] === $gid && ($st['mode'] & 0020) !== 0);
		return $writes && ($st['mode'] & 01000) === 0;
	}

	/**
	 * Copy the file $from to $to, whole and in one rename, 0644. $from is
	 * opened first, as this process; only the writing is the web user's. A
	 * missing folder is made. Throws when it could not be done.
	 */
	public static function place(string $from, string $to): void {
		$in = is_file($from) ? @fopen($from, 'rb') : false;
		if ($in === false) {
			throw new Exception('cannot read ' . $from);
		}
		$size = fstat($in)['size'];
		try {
			self::write($to, function ($out) use ($in, $size) { return stream_copy_to_stream($in, $out) === $size; });
		} finally {
			fclose($in);
		}
	}

	/** Write $text to $to, whole and in one rename, 0644. Throws when it could not be done. */
	public static function put(string $to, string $text): void {
		self::write($to, function ($out) use ($text) { return fwrite($out, $text) === strlen($text); });
	}

	/** $fill writes to the open handle it is given and says whether all of it went in. */
	private static function write(string $to, callable $fill): void {
		self::run(dirname($to), function () use ($to, $fill) {
			$dir = dirname($to);
			if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
				throw new Exception('cannot create ' . $dir);
			}
			$tmp = $dir . '/.' . basename($to) . '.' . getmypid() . '.new';
			@unlink($tmp);
			$out = @fopen($tmp, 'xb');
			if ($out === false) {
				throw new Exception('cannot write in ' . $dir);
			}
			$whole = $fill($out);
			$whole = fclose($out) && $whole;
			if (!$whole || !chmod($tmp, 0644) || !rename($tmp, $to)) {
				@unlink($tmp);
				throw new Exception('cannot write ' . $to);
			}
		});
	}

	/**
	 * The text of a file in such a folder, or null when there is none. A plain
	 * file of at most $max bytes only, opened without waiting: a pipe or a
	 * device under its name is not read.
	 */
	public static function read(string $path, int $max): ?string {
		return self::run(dirname($path), function () use ($path, $max) {
			$in = @fopen($path, 'rbn');
			if ($in === false) {
				return null;
			}
			$text = (fstat($in)['mode'] & 0170000) === 0100000 ? stream_get_contents($in, $max + 1) : false;
			fclose($in);
			return $text === false || strlen($text) > $max ? null : $text;
		});
	}

	/** Remove a file, as the web user where the folder is the web user's. False when it is still there. */
	public static function remove(string $path): bool {
		return self::run(dirname($path), function () use ($path) { return @unlink($path) || !file_exists($path); });
	}
}
?>
