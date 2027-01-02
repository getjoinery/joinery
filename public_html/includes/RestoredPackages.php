<?php
/**
 * RestoredPackages - the plugins and themes a restore takes out of a backup
 * and keeps for the owner to decide about (docs/backups.md, "What a restore
 * brings back").
 *
 * A restore brings back data and leaves the server's own code where it is. A
 * plugin or theme the owner changed (a local fork) or had made is in no
 * release, so the restore keeps the backup's copy at
 *
 *   uploads/restored_packages/plugin/<name>
 *   uploads/restored_packages/theme/<name>
 *
 * the web user's folder, where nothing runs it. The Plugins and Themes pages
 * list what waits there (PackageInstallPage::restored_html()). The folder is
 * the whole record: an entry is there or it is not, its time is when it was
 * kept, and a file <name>.shipped beside it says that the owner chose
 * Joinery's version.
 *
 * One as Joinery shipped it is kept too where this server has no such package:
 * Joinery may publish it no longer. Once the upgrade source has brought one,
 * the backup's goes (dropSpares()).
 *
 * judge() and stepOut() are root's, run by the restore through
 * utils/restored_packages.php; they read the unpacked backup as data and run
 * nothing of it. Everything else is the web user's.
 *
 * judge() goes by the fork mark and the files, never by who signed a
 * package: a list signed with a key since retired would make every plugin of
 * an old backup look home-made.
 *
 * @version 1.0
 */
class RestoredPackages {

	/** Under the site root. Not uploads/staging, which is swept after a day. */
	const DIR = 'uploads/restored_packages';

	/** Kind => its folder in the code tree. */
	const PARENTS = array('plugin' => 'plugins', 'theme' => 'theme');

	/** The backup's copy is kept for the owner, and the server's copy goes on running. */
	const KEEP = 'keep';

	/** The same, and the server's copy steps out: the backup's is a fork of it. */
	const STEP_OUT = 'out';

	/** @var string|null a test's own site root */
	public static $root_for_tests = null;

	private static function root(): string {
		return self::$root_for_tests ?? PathHelper::getSiteRoot();
	}

	/** Where the backup's copy of a package is, or would be. */
	public static function path(string $type, string $name): string {
		return self::root() . '/' . self::DIR . '/' . $type . '/' . $name;
	}

	private static function live(string $type, string $name): string {
		return self::root() . '/public_html/' . self::PARENTS[$type] . '/' . $name;
	}

	private static function isPackage(string $type, string $name): bool {
		return isset(self::PARENTS[$type]) && preg_match(ForkOriginal::NAME, $name) === 1;
	}

	// ============================================
	// ROOT'S, IN A RESTORE
	// ============================================

	/**
	 * Which packages of an unpacked backup are the owner's own, and which
	 * of the server's copies step out for one. Reads only.
	 *
	 * @param string        $from The backup's public_html, unpacked
	 * @param string        $live The server's public_html
	 * @param callable|null $may  fn(type, name): bool, whether the backup's copy could be put back here; yes when null
	 * @return array{packages: array<int, array{type:string, name:string, do:string}>, notes: string[]}
	 */
	public static function judge(string $from, string $live, ?callable $may = null): array {
		$out = array('packages' => array(), 'notes' => array());
		foreach (self::PARENTS as $type => $parent) {
			$there = rtrim($from, '/') . '/' . $parent;
			foreach (is_link($there) || !is_dir($there) ? array() : (scandir($there) ?: array()) as $name) {
				$dir = $there . '/' . $name;
				if ($name[0] === '.' || is_link($dir) || !is_dir($dir) || strpos($name, '.replaced.') !== false) {
					continue;
				}
				$theirs = self::manifest($dir, $type);
				if (!self::isPackage($type, $name) || $theirs === null) {
					$out['notes'][] = "$parent/" . self::word($name) . " in the backup is no $type: it is not kept";
					continue;
				}
				$here = rtrim($live, '/') . '/' . $parent . '/' . $name;
				$ours = is_link($here) || !is_dir($here) ? null : (self::manifest($here, $type) ?? array());
				$forked = self::forked($theirs);
				if (!$forked && $ours !== null && ForkRecord::matchesOwnList($dir)) {
					continue;
				}
				$same = $ours !== null && self::sameFiles($dir, $here, $type);
				if ($same && $forked === self::forked($ours)) {
					continue;
				}
				// This server's word alone: what the backup's copy says of itself
				// would be a reason to drop it.
				if (!empty($ours['is_system'])) {
					$out['notes'][] = "$type $name is part of the system: the server's own copy is used, and the backup's, which is not as shipped, is not kept";
					continue;
				}
				$steps_out = $forked && !$same && $ours !== null && self::mayStepOut($ours) && ($may === null || $may($type, $name));
				$out['packages'][] = array('type' => $type, 'name' => $name, 'do' => $steps_out ? self::STEP_OUT : self::KEEP);
			}
		}
		return $out;
	}

	/**
	 * Whether the server's copy of a package can make way for a fork of it.
	 * Not one that is a fork itself, nor a part of the system, nor a plugin
	 * with a part that runs on the server outside the site (host_installer):
	 * that part goes on running with the plugin's files gone, and mail that
	 * arrives then is refused.
	 */
	private static function mayStepOut(array $ours): bool {
		return !self::forked($ours) && empty($ours['is_system']) && empty($ours['host_installer']);
	}

	/**
	 * Move the server's copy of a package to where a site keeps Joinery's
	 * copy of a fork (ForkOriginal::NEXT). From there on it is a package whose
	 * files are missing: the next sync switches a plugin off, its records
	 * stay, and it comes back on with its files, whichever they are. Only
	 * for a fork that is kept and waits: once the owner has answered, the
	 * copy here is the answer.
	 *
	 * @return bool Whether it is out of the way
	 */
	public static function stepOut(string $type, string $name): bool {
		if (!self::isPackage($type, $name)) {
			return false;
		}
		$live = self::live($type, $name);
		if (!is_link($live) && !is_dir($live)) {
			return true;
		}
		$w = self::find($type, $name);
		$ours = is_link($live) || $w === null || !$w['fork'] || $w['chosen'] ? null : self::manifest($live, $type);
		return $ours !== null && self::mayStepOut($ours) && ForkOriginal::place(dirname($live), $name, ForkOriginal::NEXT, $live);
	}

	/** A package's manifest, or null when the folder has none that can be read. */
	private static function manifest(string $dir, string $type): ?array {
		foreach ($type === 'theme' ? array('theme.json') : array('plugin.json', SandboxManifest::FILE) as $file) {
			$path = $dir . '/' . $file;
			if (!is_link($path) && is_file($path) && filesize($path) <= ForkOriginal::MAX_MANIFEST_BYTES) {
				$manifest = json_decode((string)file_get_contents($path), true);
				return is_array($manifest) ? $manifest : null;
			}
		}
		return null;
	}

	/** AbstractExtensionManager::isLocalFork()'s rule. */
	private static function forked(array $manifest): bool {
		return ($manifest['receives_upgrades'] ?? null) === false;
	}

	/** A name out of a backup, for a line a person reads. */
	private static function word(string $name): string {
		return preg_replace('/[^A-Za-z0-9._-]/', '?', substr($name, 0, 60));
	}

	/**
	 * Whether two copies of a package hold the same files, but for the fork
	 * mark in the manifest and the site's own record of a fork. What no list
	 * of files covers (a cache) is passed over.
	 */
	private static function sameFiles(string $a, string $b, string $type): bool {
		$files = self::files($a, $type);
		return $files !== null && $files === self::files($b, $type);
	}

	/** @return array<string,string>|null path => sha256, or null when something could not be read */
	private static function files(string $dir, string $type): ?array {
		$out = array();
		$prefix = 'public_html/' . self::PARENTS[$type] . '/' . basename($dir) . '/';
		try {
			$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
			foreach ($walk as $file) {
				$sub = substr($file->getPathname(), strlen($dir) + 1);
				if ($sub === ForkRecord::FILE_NAME || PackageSignature::excluded($prefix . $sub)) {
					continue;
				}
				if (in_array($sub, array('plugin.json', 'theme.json'), true) && ($manifest = self::manifest($dir, $type)) !== null) {
					unset($manifest['receives_upgrades']);
					$out[$sub] = hash('sha256', json_encode($manifest));
					continue;
				}
				$is = $file->isLink() ? 'link ' . readlink($file->getPathname()) : ($file->isFile() ? @hash_file('sha256', $file->getPathname()) : 'other');
				if ($is === false) {
					return null;
				}
				$out[$sub] = $is;
			}
		} catch (UnexpectedValueException $e) {
			return null;   // a folder that cannot be read
		}
		ksort($out);
		return $out;
	}

	// ============================================
	// THE WEB USER'S
	// ============================================

	/**
	 * After the database is loaded: no upgrade and no container start fetches
	 * Joinery's copy of a fork that waits and has no files here, before the
	 * owner has answered. Any other package is fetched, and the backup's copy
	 * of it waits beside that one.
	 */
	public static function holdUpdates(): void {
		foreach (self::waiting() as $w) {
			if ($w['fork'] && !$w['here'] && !$w['chosen']) {
				self::setUpdates($w['type'], $w['name'], false);
			}
		}
	}

	private static function setUpdates(string $type, string $name, bool $on): void {
		$row = self::row($type, $name);
		$column = $type === 'theme' ? 'thm_receives_upgrades' : 'plg_receives_upgrades';
		if ($row && (bool)$row->get($column) !== $on) {
			$row->set($column, $on);
			$row->save();
		}
	}

	/**
	 * After the fetch: a copy as Joinery shipped it was kept only for want of
	 * one here, and there is one now.
	 */
	public static function dropSpares(): void {
		foreach (self::waiting() as $w) {
			if ($w['here'] && self::isShipped($w['type'], $w['name'])) {
				self::discard($w['type'], $w['name']);
			}
		}
	}

	private static function row(string $type, string $name) {
		return $type === 'theme' ? Theme::get_by_theme_name($name) : Plugin::get_by_plugin_name($name);
	}

	/**
	 * What waits for an answer, by kind and name.
	 *
	 * @return array<int, array{type:string, name:string, version:string, since:int, fork:bool, here:bool, chosen:bool}>
	 *         here: a copy is installed; chosen: the owner asked for Joinery's version and it is not in place yet
	 */
	public static function waiting(?string $only = null): array {
		$out = array();
		foreach (self::PARENTS as $type => $parent) {
			$at = self::root() . '/' . self::DIR . '/' . $type;
			if (($only !== null && $only !== $type) || is_link($at) || !is_dir($at)) {
				continue;
			}
			foreach (scandir($at) ?: array() as $name) {
				$dir = $at . '/' . $name;
				if (!self::isPackage($type, $name) || is_link($dir) || !is_dir($dir)) {
					continue;
				}
				$manifest = self::manifest($dir, $type) ?? array();
				$out[] = array('type' => $type, 'name' => $name,
					'version' => is_scalar($manifest['version'] ?? null) ? (string)$manifest['version'] : '',
					'since' => (int)filemtime($dir), 'fork' => self::forked($manifest),
					'here' => is_dir(self::live($type, $name)), 'chosen' => is_file($dir . '.shipped'));
			}
		}
		return $out;
	}

	/** Whether what waits is as the list of files it came with says, and no fork. Reads every file of it. */
	public static function isShipped(string $type, string $name): bool {
		$w = self::find($type, $name);
		return $w !== null && !$w['fork'] && ForkRecord::matchesOwnList(self::path($type, $name));
	}

	/** One of waiting(), or null. */
	public static function find(string $type, string $name): ?array {
		foreach (self::waiting($type) as $w) {
			if ($w['name'] === $name) {
				return $w;
			}
		}
		return null;
	}

	/** The owner chose Joinery's version: the backup's copy goes once that is in place (settle()). */
	public static function choose(string $type, string $name): void {
		if (self::find($type, $name) === null || file_put_contents(self::path($type, $name) . '.shipped', '') === false) {
			throw new Exception("There is no $type '$name' from a backup here. Nothing was changed.");
		}
	}

	/**
	 * Delete the backup's copy. One whose package has no files here is waited
	 * for no longer: the next upgrade fetches Joinery's, where there is one.
	 */
	public static function discard(string $type, string $name): void {
		$w = self::find($type, $name);
		if ($w === null) {
			throw new Exception("There is no $type '$name' from a backup here. Nothing was changed.");
		}
		if (!PathHelper::deleteTree(self::path($type, $name))) {
			throw new Exception("The copy of '$name' from your backup could not be deleted.");
		}
		@unlink(self::path($type, $name) . '.shipped');
		if (!$w['here']) {
			self::setUpdates($type, $name, true);
		}
	}

	/**
	 * A package was installed: the backup's copy of it is answered when it is
	 * what was installed, or when the owner had chosen Joinery's.
	 */
	public static function settle(string $type, string $name): void {
		$w = self::find($type, $name);
		if ($w !== null && $w['here'] && ($w['chosen'] || self::sameFiles(self::path($type, $name), self::live($type, $name), $type))) {
			self::discard($type, $name);
		}
	}
}
