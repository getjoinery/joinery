<?php
/**
 * ForkOriginal — the original a local fork started from, kept on the site
 * (spec fork_combine_on_deploy, D2 and D10).
 *
 * A local fork carries the list of the files it was shipped with, each by its
 * sha256 (RELEASE_MANIFEST). Combining Joinery's changes into a fork needs the
 * bytes of a file as it was when the fork started, for a file both sides have
 * changed since. Those bytes are nowhere else once the site has changed the
 * file, so they are kept here, beside the packages and one level below them,
 * as the replaced copies are (PackageSignature::REPLACED_DIR):
 *
 *   plugins/.original/<name>.start   the original as it was when the fork
 *                                    started. It may hold only part of the list.
 *   plugins/.original/<name>.next    Joinery's copy of the release the site
 *                                    runs, whole, while the fork has not taken it.
 *
 * and the same under theme/.
 *
 * NOTHING HERE IS TRUSTED FOR BEING HERE. file() returns a kept file's bytes
 * only when their sha256 is the one the fork's own list names, so a kept copy
 * somebody changed is the same as one that is missing. Whether that list is
 * one this site trusts is ForkRecord's question, asked by the caller.
 *
 * Every function that takes $parent takes the plugins/ or theme/ folder, as
 * DeploymentHelper::setAsidePackage() does, so each is run against a scratch
 * tree in tests/security/fork_original_test.php. Nothing is read or written
 * through a link: a link where a kept folder belongs holds nothing, and a file
 * with a link anywhere along its path is not there.
 *
 * The functions that write are for root-run code: the fork mark's writer, the
 * installer, a removal and the deploy. One row of D10 is not here: a deploy
 * that keeps a fork whole puts Joinery's staged copy at <name>.next itself
 * (DeploymentHelper::copyPreservedToStaging()), because that file reaches a
 * site one upgrade ahead of this class.
 *
 * @version 1.0
 */
class ForkOriginal {

	/** The original as it was when the fork started. */
	const START = 'start';

	/** Joinery's copy of the release the site runs, while the fork has not taken it. */
	const NEXT = 'next';

	/** A package's folder name: PluginRemoval::is_name()'s rule. No dot, so <name>.<which> reads back one way. */
	const NAME = '/^[a-zA-Z][a-zA-Z0-9_-]*\z/';

	/** A fork's manifest is read whole to try its mark each way; one larger than this is not a manifest. */
	const MAX_MANIFEST_BYTES = 1048576;

	// ============================================
	// READING
	// ============================================

	/**
	 * The bytes of one file of the original as it was when the fork started,
	 * or null. The hash is the one the fork's own RELEASE_MANIFEST names for
	 * the path; the bytes are read from <name>.start and returned only when
	 * they have that hash.
	 *
	 * A kept file is hashed where it lies before any of it is read into
	 * memory, so one that is not the listed file costs no memory whatever its
	 * size; $max_bytes refuses a listed file larger than the caller can use.
	 *
	 * @param string $type      'plugin' or 'theme'
	 * @param string $name      The package's folder name
	 * @param string $rel       The file's path inside the package
	 * @param int    $max_bytes The largest file to return; 0 for any size
	 */
	public static function file(string $type, string $name, string $rel, int $max_bytes = 0): ?string {
		$parent = self::parentOf($type);
		return $parent === null ? null : self::fileIn($parent, $name, $rel, $type, $max_bytes);
	}

	/**
	 * file(), for the plugins/ or theme/ folder given.
	 *
	 * @param string      $parent The plugins/ or theme/ folder holding the fork
	 * @param string|null $type   When given, the fork's list must be that kind's
	 */
	public static function fileIn(string $parent, string $name, string $rel, ?string $type = null, int $max_bytes = 0): ?string {
		$parent = rtrim($parent, '/');
		if (!self::isName($name) || !self::isSub($rel)) {
			return null;
		}
		$list = self::listIn($parent . '/' . $name, $name);
		$start = self::standing($parent, $name, self::START);
		if ($list === null || $start === null || ($type !== null && $list['type'] !== $type)) {
			return null;
		}
		$hash = $list['listed'][$list['root'] . '/' . $rel] ?? null;
		if (!is_string($hash)) {
			return null;
		}
		$seen = array();
		if (!self::holds($start, $rel, $hash, $seen)
				|| ($max_bytes > 0 && (int)@filesize($start . '/' . $rel) > $max_bytes)) {
			return null;
		}
		$bytes = self::readPlain($start, $rel);
		return $bytes !== null && hash_equals($hash, hash('sha256', $bytes)) ? $bytes : null;
	}

	/** Where a kept copy is, or would be: <parent>/.original/<name>.<which>. */
	public static function folder(string $parent, string $name, string $which): string {
		return rtrim($parent, '/') . '/' . PackageSignature::ORIGINAL_DIR . '/' . $name . '.' . $which;
	}

	/**
	 * The kept copy's folder when it stands: a real folder, in a real
	 * .original, for a name that is one. Null otherwise.
	 */
	public static function standing(string $parent, string $name, string $which): ?string {
		$parent = rtrim($parent, '/');
		if (!self::isName($name) || !in_array($which, array(self::START, self::NEXT), true) || !self::keptDirStands($parent)) {
			return null;
		}
		$dir = self::folder($parent, $name, $which);
		return !is_link($dir) && is_dir($dir) ? $dir : null;
	}

	/**
	 * Whatever lies where a package's kept copies belong, folder or not, as
	 * full paths: what a removal takes with the package. A link where
	 * .original belongs holds nothing.
	 *
	 * @return string[]
	 */
	public static function copies(string $parent, string $name): array {
		$parent = rtrim($parent, '/');
		$found = array();
		if (!self::isName($name) || !self::keptDirStands($parent)) {
			return $found;
		}
		foreach (array(self::START, self::NEXT) as $which) {
			$dir = self::folder($parent, $name, $which);
			if (is_link($dir) || file_exists($dir)) {
				$found[] = $dir;
			}
		}
		return $found;
	}

	/**
	 * How much of its own list a kept copy holds: 'listed' files in the list,
	 * 'held' of them there with the listed bytes. Both 0 when the copy does
	 * not stand or carries no list of the package's name.
	 *
	 * @return array{listed:int, held:int}
	 */
	public static function counts(string $parent, string $name, string $which): array {
		$out = array('listed' => 0, 'held' => 0);
		$dir = self::standing($parent, $name, $which);
		$list = $dir === null ? null : self::listIn($dir, $name);
		if ($list === null) {
			return $out;
		}
		$seen = array();
		foreach (self::subs($list) as $sub => $hash) {
			$out['listed']++;
			if (self::holds($dir, $sub, $hash, $seen)) {
				$out['held']++;
			}
		}
		return $out;
	}

	/** Whether a kept copy holds every file of its own list, with the listed bytes. */
	public static function whole(string $parent, string $name, string $which): bool {
		$counts = self::counts($parent, $name, $which);
		return $counts['listed'] > 0 && $counts['held'] === $counts['listed'];
	}

	/**
	 * The kept copy that is the one the running release holds of this package:
	 * <name>.next, else <name>.start, whichever carries the list the release's
	 * statement names (ReleaseProvenance::running(), by PackageSignature::
	 * statementSubject()). Null when neither does, or the release names no
	 * such package. Says nothing of whether the copy is whole.
	 *
	 * @param string      $type    'plugin' or 'theme'
	 * @param array|null  $running ReleaseProvenance::running()'s answer; read here when null
	 * @param string|null $parent  The plugins/ or theme/ folder; this site's when null
	 */
	public static function received(string $type, string $name, ?array $running = null, ?string $parent = null): ?string {
		$parent = $parent ?? self::parentOf($type);
		$running = $running ?? ReleaseProvenance::running();
		$packages = is_array($running) ? ($running['packages'] ?? null) : null;
		$subject = is_array($packages) && is_array($packages[$type] ?? null) ? ($packages[$type][$name] ?? null) : null;
		if ($parent === null || !is_string($subject) || $subject === '') {
			return null;
		}
		foreach (array(self::NEXT, self::START) as $which) {
			$dir = self::standing($parent, $name, $which);
			$list = $dir === null ? null : self::listIn($dir, $name);
			if ($list !== null && $list['type'] === $type && hash_equals($subject, PackageSignature::statementSubject($list['body']))) {
				return $dir;
			}
		}
		return null;
	}

	// ============================================
	// WRITING (root-run code)
	// ============================================

	/**
	 * A fork is being made of the package in <parent>/<name>, with the switch
	 * or Keep my changes: <name>.start is begun with the three shipped files
	 * and gathered from the live folder. Called before the mark is written, so
	 * the manifest is kept as shipped even where the mark cannot be set in place.
	 *
	 * A <name>.start that already stands with the live folder's list is left
	 * as it is: an upload arranged it a moment ago (uploaded()). A package
	 * with no list of its name has no starting point, and one kept under its
	 * name goes.
	 *
	 * @return array{start:bool, listed:int, held:int, copied:int}
	 */
	public static function started(string $parent, string $name): array {
		$parent = rtrim($parent, '/');
		$out = array('start' => false, 'listed' => 0, 'held' => 0, 'copied' => 0);
		if (!self::isName($name)) {
			return $out;
		}
		$live = $parent . '/' . $name;
		$list = self::listIn($live, $name);
		$have = self::listOf($parent, $name, self::START);
		if ($list !== null && $have !== null && hash_equals($list['hash'], $have['hash'])) {
			return array_merge($out, array('start' => true), self::counts($parent, $name, self::START));
		}
		if (!self::begin($parent, $name, self::START, $live)) {
			return $out;
		}
		return array_merge($out, array('start' => true), self::gather($parent, $name, $live));
	}

	/**
	 * Copy into <name>.start each file of its list that it lacks and that
	 * $from holds with the listed bytes. The manifest is stored as the signed
	 * file when $from's is that file but for the fork mark.
	 *
	 * @param string $from A copy of the package: the live folder, or one set aside
	 * @return array{listed:int, held:int, copied:int}
	 */
	public static function gather(string $parent, string $name, string $from): array {
		return self::gatherInto(rtrim($parent, '/'), $name, self::START, $from);
	}

	/**
	 * An upload has put a new copy at <parent>/<name>. By the new copy's list
	 * (D10):
	 *
	 *   1. <name>.start is kept when its list is the new copy's.
	 *   2. Otherwise <name>.next becomes <name>.start when its list is.
	 *   3. Otherwise <name>.start goes, and is begun again with the new copy's
	 *      three shipped files. A new copy with no list gets none.
	 *   4. Where there is a <name>.start, it is gathered from the copy just
	 *      set aside, then from the new copy.
	 *   5. Where the copy set aside was Joinery's as shipped and its list is
	 *      not the new copy's (or the new copy has none), a copy of it becomes
	 *      <name>.next. Otherwise nothing does, and a <name>.next that 2 did
	 *      not use stays as it is.
	 *
	 * Called after the new copy is in place and before its mark is written.
	 *
	 * @param string      $parent          The plugins/ or theme/ folder
	 * @param string      $name            The package's folder name
	 * @param string|null $aside           The copy the upload replaced, where it is now; null when it replaced none
	 * @param bool        $aside_as_shipped Whether that copy verified as signed before it was set aside
	 * @return array{start:string, next:string, listed:int, held:int, copied:int}
	 *         start: 'kept', 'from_next', 'begun' or 'none'; next: 'made', 'failed' or 'left'
	 */
	public static function uploaded(string $parent, string $name, ?string $aside, bool $aside_as_shipped): array {
		$parent = rtrim($parent, '/');
		$out = array('start' => 'none', 'next' => 'left', 'listed' => 0, 'held' => 0, 'copied' => 0);
		if (!self::isName($name)) {
			return $out;
		}
		$new = self::listIn($parent . '/' . $name, $name);
		$same = function (?array $list) use ($new): bool {
			return $new !== null && $list !== null && hash_equals($new['hash'], $list['hash']);
		};

		if ($same(self::listOf($parent, $name, self::START))) {
			$out['start'] = 'kept';
		} elseif ($same(self::listOf($parent, $name, self::NEXT))
				&& self::drop($parent, $name, self::START)
				&& @rename(self::folder($parent, $name, self::NEXT), self::folder($parent, $name, self::START))) {
			$out['start'] = 'from_next';
		} elseif (self::begin($parent, $name, self::START, $parent . '/' . $name)) {
			$out['start'] = 'begun';
		}

		$aside = $aside === null ? null : rtrim($aside, '/');
		$aside_is_folder = $aside !== null && !is_link($aside) && is_dir($aside);
		if ($out['start'] !== 'none') {
			// From the copy set aside first, then from the new copy: a file the
			// upload left as shipped is the original's too, and is kept before
			// a later edit on disk can lose it.
			$copied = $aside_is_folder ? self::gather($parent, $name, $aside)['copied'] : 0;
			$out = array_merge($out, self::gather($parent, $name, $parent . '/' . $name));
			$out['copied'] += $copied;
		}

		if ($aside_is_folder && $aside_as_shipped && !$same(self::listIn($aside, $name))) {
			$made = self::begin($parent, $name, self::NEXT, $aside);
			if ($made) {
				self::gatherInto($parent, $name, self::NEXT, $aside);
				$made = self::whole($parent, $name, self::NEXT);
			}
			if (!$made) {
				// Not Joinery's whole copy: nothing of it stands under that name.
				self::drop($parent, $name, self::NEXT);
			}
			$out['next'] = $made ? 'made' : 'failed';
		}
		return $out;
	}

	/**
	 * Move a whole copy of the package in as a kept copy, replacing what was
	 * there: one rename, so $copy is on the same disk. As <name>.start it is
	 * the new starting point, and <name>.next goes (after a combine, the
	 * staged copy Joinery shipped). As <name>.next it is the copy the fork
	 * has not taken (after a hold).
	 *
	 * @param string $which START or NEXT
	 * @param string $copy  A folder holding the package; it is gone from there afterwards
	 * @return bool Whether it stands under the kept name
	 */
	public static function place(string $parent, string $name, string $which, string $copy): bool {
		$parent = rtrim($parent, '/');
		$copy = rtrim($copy, '/');
		if (!self::isName($name) || !in_array($which, array(self::START, self::NEXT), true)
				|| is_link($copy) || !is_dir($copy) || !self::makeKeptDir($parent)) {
			return false;
		}
		if (!self::drop($parent, $name, $which) || !@rename($copy, self::folder($parent, $name, $which))) {
			return false;
		}
		clearstatcache();
		if ($which === self::START) {
			self::drop($parent, $name, self::NEXT);
		}
		return true;
	}

	/**
	 * Remove both kept copies of a package: updates came back on, or the mark
	 * that would have made it a fork was not written. A link under either
	 * name is removed, never followed. An .original left empty goes too.
	 *
	 * @return bool Whether nothing is left under either name
	 */
	public static function forget(string $parent, string $name): bool {
		$parent = rtrim($parent, '/');
		if (!self::isName($name)) {
			return false;
		}
		$gone = true;
		foreach (array(self::START, self::NEXT) as $which) {
			$gone = self::drop($parent, $name, $which) && $gone;
		}
		if (self::keptDirStands($parent)) {
			// Goes only when it is empty.
			@rmdir($parent . '/' . PackageSignature::ORIGINAL_DIR);
		}
		clearstatcache();
		return $gone;
	}

	// ============================================
	// INSIDE
	// ============================================

	/** The plugins/ or theme/ folder of this site, or null for another word. */
	private static function parentOf(string $type): ?string {
		$rel = PackageSignature::TREE_PACKAGE_DIRS[$type] ?? null;
		return $rel === null ? null : PathHelper::getAbsolutePath(basename($rel));
	}

	private static function isName(string $name): bool {
		return preg_match(self::NAME, $name) === 1;
	}

	/** A path inside a package: no empty part, no '.', no '..', no NUL, not absolute. */
	private static function isSub(string $sub): bool {
		if ($sub === '' || $sub[0] === '/' || strpos($sub, "\0") !== false) {
			return false;
		}
		foreach (explode('/', $sub) as $part) {
			if ($part === '' || $part === '.' || $part === '..') {
				return false;
			}
		}
		return true;
	}

	/** Whether .original is a real folder in $parent. */
	private static function keptDirStands(string $parent): bool {
		$kept_dir = $parent . '/' . PackageSignature::ORIGINAL_DIR;
		return !is_link($kept_dir) && is_dir($kept_dir);
	}

	/**
	 * Remove whatever lies under a kept copy's name. Nothing is deleted
	 * through a link: where .original is not a real folder nothing of this
	 * class's is under it, and that is the answer.
	 *
	 * @return bool Whether nothing is left under the name
	 */
	private static function drop(string $parent, string $name, string $which): bool {
		if (!self::keptDirStands($parent)) {
			return true;
		}
		$gone = PathHelper::deleteTree(self::folder($parent, $name, $which));
		clearstatcache();
		return $gone;
	}

	/** Make .original where it is not: a real folder, the parent's owner's, 755 whatever the umask. */
	private static function makeKeptDir(string $parent): bool {
		$kept_dir = $parent . '/' . PackageSignature::ORIGINAL_DIR;
		if (is_link($kept_dir)) {
			return false;
		}
		if (is_dir($kept_dir)) {
			return true;
		}
		return self::makeDir($kept_dir, $parent);
	}

	/** One new folder, 755, owned as $like is. */
	private static function makeDir(string $dir, string $like): bool {
		if (!@mkdir($dir, 0755)) {
			return false;
		}
		self::own($dir, $like, 0755);
		return true;
	}

	/** Give a path the mode, and the owner and group $like has (root's to give; anyone else keeps their own). */
	private static function own(string $path, string $like, int $mode): void {
		@chmod($path, $mode);
		$uid = @fileowner($like);
		$gid = @filegroup($like);
		if ($uid !== false && $gid !== false) {
			@chown($path, $uid);
			@chgrp($path, $gid);
		}
	}

	/**
	 * The RELEASE_MANIFEST in $dir when it is a list of a plugin or a theme
	 * named $name: its bytes, their hash, the paths, the root they share, the
	 * kind and the manifest file's name. Null otherwise. Says nothing about
	 * who signed it (ForkRecord::listOnDisk()'s rule, for a folder that does
	 * not carry the package's name).
	 */
	private static function listIn(string $dir, string $name): ?array {
		$dir = rtrim($dir, '/');
		$path = $dir . '/' . PackageSignature::MANIFEST_NAME;
		if (is_link($dir) || !is_dir($dir) || is_link($path) || !is_file($path)) {
			return null;
		}
		$body = @file_get_contents($path);
		if ($body === false || $body === '') {
			return null;
		}
		$listed = PackageSignature::parse($body);
		if ($listed === null || $listed === array()) {
			return null;
		}
		$root = PackageSignature::commonRoot(array_keys($listed));
		foreach (PackageSignature::TREE_PACKAGE_DIRS as $type => $type_dir) {
			if ($root === $type_dir . '/' . $name && isset(ForkRecord::MANIFESTS[$type])) {
				return array('body' => $body, 'hash' => hash('sha256', $body), 'listed' => $listed,
					'root' => $root, 'type' => $type, 'manifest' => ForkRecord::MANIFESTS[$type]);
			}
		}
		return null;
	}

	/** The list a kept copy carries, or null when the copy does not stand or carries none. */
	private static function listOf(string $parent, string $name, string $which): ?array {
		$dir = self::standing($parent, $name, $which);
		return $dir === null ? null : self::listIn($dir, $name);
	}

	/** A list's files by their path inside the package => sha256. */
	private static function subs(array $list): array {
		$out = array();
		$prefix = $list['root'] . '/';
		foreach ($list['listed'] as $rel => $hash) {
			$sub = (string)substr((string)$rel, strlen($prefix));
			if (self::isSub($sub)) {
				$out[$sub] = (string)$hash;
			}
		}
		return $out;
	}

	/** Whether a link is anywhere along $sub, below $dir. $seen remembers folders already looked at. */
	private static function linkAlong(string $dir, string $sub, array &$seen): bool {
		$at = '';
		foreach (explode('/', $sub) as $part) {
			$at = $at === '' ? $part : $at . '/' . $part;
			if (!isset($seen[$at])) {
				$seen[$at] = is_link($dir . '/' . $at);
			}
			if ($seen[$at]) {
				return true;
			}
		}
		return false;
	}

	/** The bytes of a regular file below $dir, read through no link; null when it is not one or cannot be read. */
	private static function readPlain(string $dir, string $sub): ?string {
		$seen = array();
		if (!self::isSub($sub) || self::linkAlong($dir, $sub, $seen) || !is_file($dir . '/' . $sub)) {
			return null;
		}
		$bytes = @file_get_contents($dir . '/' . $sub);
		return $bytes === false ? null : $bytes;
	}

	/** Whether $dir holds $sub as a regular file with this sha256, through no link. */
	private static function holds(string $dir, string $sub, string $hash, array &$seen): bool {
		if (self::linkAlong($dir, $sub, $seen) || !is_file($dir . '/' . $sub)) {
			return false;
		}
		$found = @hash_file('sha256', $dir . '/' . $sub);
		return is_string($found) && hash_equals($hash, $found);
	}

	/**
	 * Begin a kept copy with the three files the package in $from was shipped
	 * with: its list as it is, the list's signature as it is, and its release
	 * statement when that has the bytes the list names. Whatever stood under
	 * the kept name goes first. False, with nothing standing there, when $from
	 * carries no list of the package's name.
	 */
	private static function begin(string $parent, string $name, string $which, string $from): bool {
		$from = rtrim($from, '/');
		$to = self::folder($parent, $name, $which);
		if (is_link($parent . '/' . PackageSignature::ORIGINAL_DIR) || !self::drop($parent, $name, $which)) {
			return false;
		}
		$list = self::listIn($from, $name);
		if ($list === null || !self::makeKeptDir($parent) || !self::makeDir($to, $parent)) {
			return false;
		}
		if (!self::put($to, PackageSignature::MANIFEST_NAME, $list['body'], $parent)) {
			PathHelper::deleteTree($to);
			return false;
		}
		$signature = self::readPlain($from, PackageSignature::SIGNATURE_NAME);
		if ($signature !== null && strlen($signature) <= 4096) {
			self::put($to, PackageSignature::SIGNATURE_NAME, $signature, $parent);
		}
		$statement = $list['listed'][$list['root'] . '/' . PackageSignature::STATEMENT_NAME] ?? null;
		if (is_string($statement)) {
			$seen = array();
			self::take($to, PackageSignature::STATEMENT_NAME, $statement, $from, false, $parent, $seen);
		}
		clearstatcache();
		return true;
	}

	/** gather(), into either kept copy. */
	private static function gatherInto(string $parent, string $name, string $which, string $from): array {
		$out = array('listed' => 0, 'held' => 0, 'copied' => 0);
		$dir = self::standing($parent, $name, $which);
		$list = $dir === null ? null : self::listIn($dir, $name);
		if ($list === null) {
			return $out;
		}
		$from = rtrim($from, '/');
		$usable = !is_link($from) && is_dir($from);
		$seen_kept = array();
		$seen_from = array();
		foreach (self::subs($list) as $sub => $hash) {
			$out['listed']++;
			if (self::holds($dir, $sub, $hash, $seen_kept)) {
				$out['held']++;
				continue;
			}
			if ($usable && self::take($dir, $sub, $hash, $from, $sub === $list['manifest'], $parent, $seen_from)) {
				$out['held']++;
				$out['copied']++;
			}
		}
		clearstatcache();
		return $out;
	}

	/**
	 * Copy one file from $from into the kept copy at $to, when $from holds it
	 * with this sha256. For the manifest, also when it is the signed file but
	 * for the fork mark (AbstractExtensionManager::manifestWithMark()): the
	 * signed bytes are what is stored. Read through no link, written through
	 * none, and what was written is hashed again before it is believed.
	 */
	private static function take(string $to, string $sub, string $hash, string $from, bool $is_manifest, string $like, array &$seen_from): bool {
		if (self::linkAlong($from, $sub, $seen_from) || !is_file($from . '/' . $sub)) {
			return false;
		}
		$source = $from . '/' . $sub;
		$found = @hash_file('sha256', $source);
		if (is_string($found) && hash_equals($hash, $found)) {
			return self::putFile($to, $sub, $source, $hash, $like);
		}
		if (!$is_manifest || (int)@filesize($source) > self::MAX_MANIFEST_BYTES) {
			return false;
		}
		$contents = @file_get_contents($source);
		if ($contents === false) {
			return false;
		}
		foreach (array(AbstractExtensionManager::manifestWithMark($contents, true), AbstractExtensionManager::manifestWithMark($contents, false)) as $candidate) {
			if (is_string($candidate) && hash_equals($hash, hash('sha256', $candidate))) {
				return self::put($to, $sub, $candidate, $like);
			}
		}
		return false;
	}

	/**
	 * The folder a file of a kept copy goes in, made where it is not. False
	 * when a link, or anything that is not a folder, is in the way: nothing is
	 * written through it and nothing is removed for it.
	 */
	private static function folderFor(string $to, string $sub, string $like): bool {
		$parts = explode('/', $sub);
		array_pop($parts);
		$at = $to;
		foreach ($parts as $part) {
			$at .= '/' . $part;
			if (is_link($at)) {
				return false;
			}
			if (is_dir($at)) {
				continue;
			}
			if (file_exists($at) || !self::makeDir($at, $like)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A new file for $to/$sub, opened under a random name in the folder it
	 * goes in, as ForkRecord writes its record (fork_record.md D6). The random
	 * name is the protection: mode x refuses a name that exists, but on a
	 * dangling link it makes the link's target. settle() renames it onto its
	 * own name.
	 *
	 * @return array{0:resource, 1:string, 2:string}|null The handle, the random name's path, the file's own path
	 */
	private static function fresh(string $to, string $sub, string $like): ?array {
		if (!self::isSub($sub) || is_link($to) || !is_dir($to) || !self::folderFor($to, $sub, $like)) {
			return null;
		}
		$path = $to . '/' . $sub;
		$tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = @fopen($tmp, 'xb');
		return $handle === false ? null : array($handle, $tmp, $path);
	}

	/** Write $bytes as $to/$sub. */
	private static function put(string $to, string $sub, string $bytes, string $like): bool {
		$fresh = self::fresh($to, $sub, $like);
		if ($fresh === null) {
			return false;
		}
		list($handle, $tmp, $path) = $fresh;
		$ok = fwrite($handle, $bytes) === strlen($bytes);
		$ok = fclose($handle) && $ok;
		return self::settle($tmp, $path, $ok, hash('sha256', $bytes), $like);
	}

	/** Copy the file at $source to $to/$sub; it stands only with the sha256 expected. */
	private static function putFile(string $to, string $sub, string $source, string $hash, string $like): bool {
		$in = @fopen($source, 'rb');
		if ($in === false) {
			return false;
		}
		$fresh = self::fresh($to, $sub, $like);
		if ($fresh === null) {
			fclose($in);
			return false;
		}
		list($handle, $tmp, $path) = $fresh;
		$ok = stream_copy_to_stream($in, $handle) !== false;
		fclose($in);
		$ok = fclose($handle) && $ok;
		return self::settle($tmp, $path, $ok, $hash, $like);
	}

	/**
	 * A file just written under its random name takes its own name only when
	 * the write succeeded and its bytes have the hash meant. The rename
	 * replaces a file or a link under that name and follows neither; a folder
	 * there stays, and the file is not written.
	 */
	private static function settle(string $tmp, string $path, bool $ok, string $hash, string $like): bool {
		clearstatcache(true, $tmp);
		$found = $ok ? @hash_file('sha256', $tmp) : false;
		if (is_string($found) && hash_equals($hash, $found)) {
			self::own($tmp, $like, 0644);
			if ((is_link($path) || !is_dir($path)) && @rename($tmp, $path)) {
				clearstatcache(true, $path);
				return true;
			}
		}
		@unlink($tmp);
		return false;
	}
}
