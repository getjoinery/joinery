<?php
/**
 * ForkRecord — what a local fork started from (spec fork_record).
 *
 * A local fork is a plugin or theme whose live manifest says
 * receives_upgrades: false: the same folder, under the same name, that
 * deploys leave alone. It still carries the three files it was shipped with:
 * RELEASE_MANIFEST (the sha256 of every file), its signature, and
 * RELEASE_STATEMENT (the release it was built for). This class reads them to
 * say which release the fork started from and which files differ since.
 *
 * The signed list stops verifying once the key that signed it is retired, and
 * a fork outlives keys. So when a fork is made, root writes FORK_RECORD into
 * the fork's own folder: the hash of the list the site trusted that day. From
 * then on the record stands for as long as that list is on disk, whatever has
 * happened to the keys.
 *
 * of() reads and never writes. keep(), carry() and forget() write, and are for
 * root-run code: the fork mark's writer and the installer.
 *
 * PackageSignature::carriesTrustedListing() is never asked here: it keeps one
 * answer per folder for the whole process, and the installer asks about the
 * copy it replaces and then the new copy at the same path.
 *
 * @version 1.4 - hasList(), matchesOwnList(): whether a folder carries a list of its files, and whether a folder is, file for file, what the list in it names
 * @version 1.3 - lacks(), lacksFromSource(), lacksSummary(): the security fixes a fork's source lists that the fork's own
 *                manifest does not (package_security_fixes.md D4)
 * @version 1.2 - transcript(): the line after a mark, which says when the record could not be written; a folder
 *                the signed list leaves out whole (cache/, .git/) is not entered
 * @version 1.1 - counts(): how many files differ, in words, for a page
 * @version 1.0
 */
class ForkRecord {

	/** The file root writes into a fork's folder. */
	const FILE_NAME = 'FORK_RECORD';

	/** The record's format. A reader takes only the format it knows. */
	const FORMAT = 1;

	/** A record is a few hundred bytes; a file this large is not one. */
	const MAX_BYTES = 65536;

	/** The manifest of each kind of package, by PackageSignature::TREE_PACKAGE_DIRS's keys. */
	const MANIFESTS = array('plugin' => 'plugin.json', 'theme' => 'theme.json');

	/** What a record carries beside format, name and listing, in the order written. */
	const FIELDS = array('signed_by', 'package_version', 'release', 'core_commit', 'published_at', 'recorded_at');

	/**
	 * What the package in $dir started from.
	 *
	 * 'known' says whether a starting point was found; 'reason' says why not.
	 * 'kept' is true when it comes from a FORK_RECORD that stands, false when
	 * the signed list was asked about with today's keys. With differences
	 * asked for and a starting point known, 'changed', 'added', 'removed' and
	 * 'not_read' hold paths relative to $dir, and 'differences' is true.
	 *
	 * Reads only. Throws nothing: a folder that cannot be read is not known.
	 *
	 * @param string      $dir              A live plugin or theme folder
	 * @param bool        $with_differences Whether to compare every file with the list
	 * @param string|null $keys_file        The key file; the node's own when null
	 * @return array{known:bool, kept:bool, reason:string, name:string, type:?string, listing:?string,
	 *               signed_by:?string, package_version:?string, release:?string, core_commit:?string,
	 *               published_at:?string, recorded_at:?string, differences:bool,
	 *               changed:string[], added:string[], removed:string[], not_read:string[]}
	 */
	public static function of(string $dir, bool $with_differences = true, ?string $keys_file = null): array {
		$dir = rtrim($dir, '/');
		$record = self::blank($dir);
		try {
			$list = self::listOnDisk($dir);
			if ($list === null) {
				$record['reason'] = self::whyNot($dir, $keys_file);
				return $record;
			}
			$record['type'] = $list['type'];
			$kept = self::kept($dir, $list);
			if ($kept !== null) {
				$record = array_merge($record, $kept, array('known' => true, 'kept' => true, 'listing' => $list['hash']));
			} else {
				$why = self::trustedToday($dir, $keys_file, $list);
				if ($why !== '') {
					$record['reason'] = $why;
					return $record;
				}
				$record = array_merge($record, self::worked($dir, $list), array('known' => true, 'listing' => $list['hash']));
			}
			if ($with_differences) {
				$record = array_merge($record, self::differences($dir, $list), array('differences' => true));
			}
		} catch (Throwable $e) {
			$record = self::blank($dir);
			$record['reason'] = 'the folder could not be read: ' . $e->getMessage();
		}
		return $record;
	}

	/**
	 * Keep a record in the fork at $dir, for the moment its mark is written.
	 *
	 * A record that stands is left as it is. Otherwise the signed list is
	 * asked about with today's keys: trusted, the record is written; not
	 * trusted, any FORK_RECORD there is removed, so what is on disk is never
	 * one this site did not write. A folder that is not a fork gets nothing.
	 *
	 * Returns what of() would, without the differences, plus 'written'.
	 *
	 * @param string      $dir       A live plugin or theme folder whose manifest says false
	 * @param string|null $keys_file The key file; the node's own when null
	 */
	public static function keep(string $dir, ?string $keys_file = null): array {
		$dir = rtrim($dir, '/');
		$record = self::of($dir, false, $keys_file);
		$record['written'] = false;
		if ($record['kept']) {
			return $record;
		}
		if (!$record['known']) {
			self::forget($dir);
			return $record;
		}
		if (!self::marked($dir, self::MANIFESTS[$record['type']])) {
			$record['reason'] = 'the folder is not a fork: its manifest does not say receives_upgrades: false';
			return $record;
		}
		// One walk, once, by root: the key that verified the list is in the verdict.
		$record['signed_by'] = self::signer($dir, $keys_file);
		$record['recorded_at'] = gmdate('Y-m-d\TH:i:s\Z');
		$record['written'] = self::write($dir, $record);
		$record['kept'] = $record['written'];
		return $record;
	}

	/**
	 * Carry the record of the copy an upload replaced into the new copy.
	 *
	 * $old is of()'s answer for the old copy, read before it was moved aside.
	 * It is used only when its starting point is known and its list is, byte
	 * for byte, the new copy's: then it is this site's own word about the
	 * same list. Where keep() wrote nothing (the key has been retired since)
	 * the old record is written whole. Where keep() wrote a record, that
	 * record stands and only the fields it left null are filled.
	 *
	 * @param string $dir The new copy, its mark already written
	 * @param array  $old of()'s answer for the copy it replaced
	 * @return bool Whether anything was written
	 */
	public static function carry(string $dir, array $old): bool {
		$dir = rtrim($dir, '/');
		if (empty($old['known']) || !is_string($old['listing'] ?? null)) {
			return false;
		}
		try {
			$list = self::listOnDisk($dir);
			if ($list === null || !hash_equals($list['hash'], $old['listing']) || !self::marked($dir, $list['manifest'])) {
				return false;
			}
			$kept = self::kept($dir, $list);
			if ($kept === null) {
				$record = array('listing' => $list['hash']);
				foreach (self::FIELDS as $field) {
					$record[$field] = self::field($old[$field] ?? null);
				}
				// Read today and not kept: the signature was checked a moment ago.
				$record['recorded_at'] = $record['recorded_at'] ?? gmdate('Y-m-d\TH:i:s\Z');
				return self::write($dir, $record);
			}
			$filled = false;
			foreach (self::FIELDS as $field) {
				$value = self::field($old[$field] ?? null);
				if ($kept[$field] === null && $value !== null) {
					$kept[$field] = $value;
					$filled = true;
				}
			}
			return $filled && self::write($dir, array_merge($kept, array('listing' => $list['hash'])));
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * Remove the record from $dir. A link of that name is removed, never
	 * followed. A directory of that name is left, and the answer is false.
	 *
	 * @return bool Whether no record is there now
	 */
	public static function forget(string $dir): bool {
		$path = rtrim($dir, '/') . '/' . self::FILE_NAME;
		if (is_link($path) || is_file($path)) {
			return @unlink($path);
		}
		clearstatcache(true, $path);
		return !file_exists($path);
	}

	/** The words for a page or a transcript. */
	public static function sentence(array $record): string {
		$version = self::field($record['package_version'] ?? null);
		$release = self::field($record['release'] ?? null);
		if (empty($record['known']) || ($version === null && $release === null)) {
			return 'starting version not known';
		}
		if ($version !== null && $release !== null) {
			return 'started from ' . $version . ', release ' . $release;
		}
		return $version !== null ? 'started from ' . $version : 'started from release ' . $release;
	}

	/**
	 * The words for a transcript line written just after the mark was written
	 * false. There, and only there, a starting point that is known and not
	 * kept means the record could not be written: today's keys read the list,
	 * and nothing will once the key that signed it is retired.
	 */
	public static function transcript(array $record): string {
		if (empty($record['known'])) {
			return self::sentence($record) . ': ' . (string)($record['reason'] ?? '');
		}
		return self::sentence($record) . (empty($record['kept']) ? ' (not kept: ' . self::FILE_NAME . ' could not be written)' : '');
	}

	/**
	 * The security fixes a fork lacks: the ones its source lists whose version
	 * is not a key in the fork's own manifest (package_security_fixes.md D4).
	 * No number is compared with another: entries are never removed from a
	 * manifest, so a copy that does not list a fix was made before it. An
	 * owner who makes the fix by hand adds its entry, and it is no longer
	 * lacking.
	 *
	 * @param string     $dir       The fork's folder
	 * @param string     $type      'plugin' or 'theme'
	 * @param array|null $published What the source lists for this package, version => line; null when not known
	 * @param string     $why       Why it is not known, in words for a page
	 * @return array{known:bool, missing:array, reason:string}
	 */
	public static function lacks(string $dir, string $type, ?array $published, string $why = ''): array {
		if ($published === null) {
			return array('known' => false, 'missing' => array(), 'reason' => $why !== '' ? $why : 'the upgrade source did not say');
		}
		$manifest_name = $type === 'theme' ? 'theme.json' : 'plugin.json';
		$own = json_decode((string)@file_get_contents(rtrim($dir, '/') . '/' . $manifest_name), true);
		if (!is_array($own)) {
			return array('known' => false, 'missing' => array(), 'reason' => "this copy's " . $manifest_name . ' could not be read');
		}
		return array('known' => true, 'reason' => '',
			'missing' => ComponentBase::security_fixes_missing($published, ComponentBase::security_fixes_of($own)));
	}

	/**
	 * lacks(), with the source's list looked up: from the catalog this site
	 * remembers, so a page asks nothing of the source. The site releases come
	 * from has no source to ask: its catalog is its own tree.
	 *
	 * @param string $dir  The fork's folder
	 * @param string $type 'plugin' or 'theme'
	 * @param string $name The package's folder name
	 */
	public static function lacksFromSource(string $dir, string $type, string $name): array {
		$list = $type === 'theme' ? 'themes' : 'plugins';
		try {
			if (MarketplaceClient::is_root()) {
				return self::lacks($dir, $type, null, 'this is the site releases come from: it has no upgrade source to ask');
			}
			$published = MarketplaceClient::published_security_fixes($list);
			$why = MarketplaceClient::security_fixes_not_known($list, $name);
			if (is_array($published) && isset($published[$name])) {
				$lacks = self::lacks($dir, $type, $published[$name]);
				// The source sent an entry this site could not read. The
				// ones it could read are still listed; with none of those
				// lacking, whether the copy lacks one is not known.
				if ($why !== '' && $lacks['known'] && $lacks['missing'] === array()) {
					return self::lacks($dir, $type, null, $why);
				}
				return $lacks;
			}
			return self::lacks($dir, $type, null, $why);
		} catch (Throwable $e) {
			error_log('ForkRecord: security fixes lookup failed for ' . $type . ' ' . $name . ': ' . $e->getMessage());
			return self::lacks($dir, $type, null, 'the list from the upgrade source could not be read');
		}
	}

	/** lacks() in a few words, for a table cell: the versions, "none", or "not known". */
	public static function lacksSummary(array $lacks): string {
		if (empty($lacks['known'])) {
			return 'not known';
		}
		$versions = array_keys((array)($lacks['missing'] ?? array()));
		return $versions === array() ? 'none' : implode(', ', array_map('strval', $versions));
	}

	/**
	 * How many files differ, in words: "2 files changed, 1 added, 1 removed",
	 * "no files changed", and "1 not read" when something could not be read.
	 * '' when the differences were not asked for or no starting point is known.
	 */
	public static function counts(array $record): string {
		if (empty($record['known']) || empty($record['differences'])) {
			return '';
		}
		$parts = array();
		foreach (array('changed' => 'changed', 'added' => 'added', 'removed' => 'removed', 'not_read' => 'not read') as $key => $word) {
			$n = count((array)($record[$key] ?? array()));
			if ($n > 0) {
				$parts[] = $n . ($parts === array() ? ($n === 1 ? ' file ' : ' files ') : ' ') . $word;
			}
		}
		return $parts === array() ? 'no files changed' : implode(', ', $parts);
	}

	/** Whether a package's folder carries a list of its files, whoever signed it: one shipped by a release does. */
	public static function hasList(string $dir): bool {
		return self::listOnDisk(rtrim($dir, '/')) !== null;
	}

	/**
	 * Whether a package's folder is, file for file, what the list in it names
	 * (but for the fork mark). Says nothing about who signed the list: it
	 * answers "did anybody change this copy", not "is it ours".
	 */
	public static function matchesOwnList(string $dir): bool {
		$list = self::listOnDisk(rtrim($dir, '/'));
		return $list !== null && !array_filter(self::differences(rtrim($dir, '/'), $list));
	}

	/** of()'s answer before anything is known. */
	private static function blank(string $dir): array {
		return array(
			'known' => false, 'kept' => false, 'reason' => '',
			'name' => basename($dir), 'type' => null, 'listing' => null,
			'signed_by' => null, 'package_version' => null, 'release' => null,
			'core_commit' => null, 'published_at' => null, 'recorded_at' => null,
			'differences' => false,
			'changed' => array(), 'added' => array(), 'removed' => array(), 'not_read' => array(),
		);
	}

	/** The verdicts that mean a key this site trusts signed the list: PackageSignature::carriesTrustedListing()'s set. */
	private static function accepted(): array {
		return array_merge(array(PackageSignature::SIGNED, PackageSignature::UNLOGGED), PackageSignature::EDIT_VERDICTS);
	}

	/** A record's field as a short string, or null. */
	private static function field($value): ?string {
		return is_string($value) && $value !== '' && strlen($value) <= 100 ? $value : null;
	}

	/**
	 * The RELEASE_MANIFEST in $dir when it is a list of a plugin or a theme of
	 * this folder's name: its bytes, their hash, the paths, the root they
	 * share, the kind and the manifest file's name. Null otherwise. Says
	 * nothing about who signed it.
	 */
	private static function listOnDisk(string $dir): ?array {
		$path = $dir . '/' . PackageSignature::MANIFEST_NAME;
		if (is_link($path) || !is_file($path)) {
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
		foreach (PackageSignature::TREE_PACKAGE_DIRS as $type => $parent) {
			if ($root === $parent . '/' . basename($dir) && isset(self::MANIFESTS[$type])) {
				return array('body' => $body, 'hash' => hash('sha256', $body), 'listed' => $listed,
					'root' => $root, 'type' => $type, 'manifest' => self::MANIFESTS[$type]);
			}
		}
		return null;
	}

	/** Why a folder with no usable list has no starting point, in the verifier's own sentence. */
	private static function whyNot(string $dir, ?string $keys_file): string {
		try {
			$verdict = PackageSignature::verify($dir, $keys_file);
		} catch (Throwable $e) {
			return 'the folder could not be read: ' . $e->getMessage();
		}
		return in_array($verdict->verdict, self::accepted(), true)
			? 'the signed list in this folder is not that of a plugin or a theme of its name'
			: $verdict->detail;
	}

	/**
	 * The fields of a FORK_RECORD that stands, or null: a regular file, not a
	 * link, of this format, naming this folder and the list on disk, in a
	 * folder whose manifest says false. A record in a folder that is not a
	 * fork is a stray and is not read.
	 */
	private static function kept(string $dir, array $list): ?array {
		$path = $dir . '/' . self::FILE_NAME;
		if (is_link($path) || !is_file($path) || (int)@filesize($path) >= self::MAX_BYTES) {
			return null;
		}
		$doc = json_decode((string)@file_get_contents($path), true);
		if (!is_array($doc) || ($doc['format'] ?? null) !== self::FORMAT || ($doc['name'] ?? null) !== basename($dir)
				|| !is_string($doc['listing'] ?? null) || !hash_equals($list['hash'], $doc['listing'])) {
			return null;
		}
		if (!self::marked($dir, $list['manifest'])) {
			return null;
		}
		$fields = array();
		foreach (self::FIELDS as $field) {
			$fields[$field] = self::field($doc[$field] ?? null);
		}
		return $fields;
	}

	/** Whether the folder's manifest says receives_upgrades: false (AbstractExtensionManager::isLocalFork()'s rule). */
	private static function marked(string $dir, string $manifest_name): bool {
		$contents = self::readPlain($dir, $manifest_name);
		$manifest = $contents === null ? null : json_decode($contents, true);
		return is_array($manifest) && array_key_exists('receives_upgrades', $manifest) && $manifest['receives_upgrades'] === false;
	}

	/**
	 * '' when the list is trusted today, else why not.
	 *
	 * First, did a key this site holds sign it (trustedListing(): no file of
	 * the package is hashed). Only when not: verify(), which also walks the
	 * statement's key chain and so sees a key the site does not hold yet and
	 * the package's own statement proves.
	 */
	private static function trustedToday(string $dir, ?string $keys_file, array $list): string {
		$trusted = PackageSignature::trustedListing($dir, $keys_file);
		if ($trusted !== null && $trusted === $list['listed']) {
			return '';
		}
		$verdict = PackageSignature::verify($dir, $keys_file);
		return in_array($verdict->verdict, self::accepted(), true) ? '' : $verdict->detail;
	}

	/** The id of the key that verified the list, from verify()'s verdict; null when it names none. */
	private static function signer(string $dir, ?string $keys_file): ?string {
		try {
			$verdict = PackageSignature::verify($dir, $keys_file);
		} catch (Throwable $e) {
			return null;
		}
		$raw = $verdict->key !== null ? base64_decode($verdict->key, true) : false;
		return is_string($raw) && $raw !== '' ? PackageSignature::keyId($raw) : null;
	}

	/**
	 * What the list and the files beside it say of the starting point: the
	 * package's own version, when the manifest is the signed file as it is or
	 * with the mark's value flipped; the release, commit and date, when the
	 * statement on disk is the one the list names by hash.
	 */
	private static function worked(string $dir, array $list): array {
		$out = array('package_version' => null, 'release' => null, 'core_commit' => null, 'published_at' => null);
		$prefix = $list['root'] . '/';

		$signed = $list['listed'][$prefix . $list['manifest']] ?? null;
		$contents = self::readPlain($dir, $list['manifest']);
		if ($signed !== null && $contents !== null) {
			foreach (self::withEitherMark($contents) as $candidate) {
				if ($candidate === null || !hash_equals($signed, hash('sha256', $candidate))) {
					continue;
				}
				$manifest = json_decode($candidate, true);
				$version = is_array($manifest) && is_scalar($manifest['version'] ?? null) ? trim((string)$manifest['version']) : '';
				$out['package_version'] = self::field($version);
				break;
			}
		}

		$lines = PackageSignature::statementLines($list['body']);
		if ($lines !== array() && count(array_unique($lines)) === 1) {
			$first = (string)array_key_first($lines);
			$bytes = strpos($first, $prefix) === 0 ? self::readPlain($dir, substr($first, strlen($prefix))) : null;
			if ($bytes !== null && hash_equals((string)reset($lines), hash('sha256', $bytes))) {
				$statement = ReleaseProvenance::read($bytes);
				if (is_array($statement)) {
					$out['release'] = self::field($statement['version']);
					$out['core_commit'] = self::field($statement['core_commit']);
					$out['published_at'] = self::field($statement['published_at']);
				}
			}
		}
		return $out;
	}

	/**
	 * The manifest's text as it is, and with the fork mark set each way
	 * (AbstractExtensionManager::manifestWithMark(), the mark's one writer):
	 * the signed manifest is among them when the mark is its only change.
	 */
	private static function withEitherMark(string $contents): array {
		return array($contents,
			AbstractExtensionManager::manifestWithMark($contents, true),
			AbstractExtensionManager::manifestWithMark($contents, false));
	}

	/** Whether a link is anywhere along $sub, below $dir. $seen remembers folders already looked at. */
	private static function linkAlong(string $dir, string $sub, array &$seen = array()): bool {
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
		if ($sub === '' || self::linkAlong($dir, $sub) || !is_file($dir . '/' . $sub)) {
			return null;
		}
		$bytes = @file_get_contents($dir . '/' . $sub);
		return $bytes === false ? null : $bytes;
	}

	/** Whether this process can enter a folder: lstat() of a name inside it answers only then. */
	private static function canEnter(string $folder): bool {
		return file_exists($folder . '/.');
	}

	/**
	 * For a listed path that is not found: can the nearest folder above it
	 * that exists be entered? If it can, the file is not there. If it cannot,
	 * "not there" and "cannot be seen" look the same, and it is not read.
	 */
	private static function looked(string $dir, string $sub): bool {
		$parts = explode('/', $sub);
		array_pop($parts);
		while (true) {
			$folder = $parts === array() ? $dir : $dir . '/' . implode('/', $parts);
			if (is_dir($folder)) {
				return self::canEnter($folder);
			}
			if ($parts === array() || file_exists($folder)) {
				return true;   // something that is not a folder is in the way: the path cannot be there
			}
			array_pop($parts);
		}
	}

	/**
	 * The files that differ from the list: changed, added, removed, and those
	 * that could not be read. Paths are relative to $dir.
	 *
	 * Each listed path is looked up by name, and not by what a walk saw:
	 * PackageSignature::verify() passes over a path excluded() names before it
	 * marks it seen, so a listed file a later exclusion rule names reads as
	 * missing there, and a fork's list can be older than today's rule.
	 */
	private static function differences(string $dir, array $list): array {
		$out = array('changed' => array(), 'added' => array(), 'removed' => array(), 'not_read' => array());
		$prefix = $list['root'] . '/';
		$seen = array();
		foreach ($list['listed'] as $rel => $hash) {
			$sub = (string)substr($rel, strlen($prefix));
			if ($sub === '' || $sub === self::FILE_NAME) {
				continue;
			}
			// A link anywhere along the path: not the file that was signed,
			// and nothing is read through it.
			if (self::linkAlong($dir, $sub, $seen)) {
				$out['changed'][] = $sub;
				continue;
			}
			$full = $dir . '/' . $sub;
			if (is_file($full)) {
				$found = @hash_file('sha256', $full);
				if ($found === false) {
					$out['not_read'][] = $sub;
				} elseif (!hash_equals($hash, $found) && !($sub === $list['manifest'] && self::onlyTheMarkDiffers($full, $hash))) {
					$out['changed'][] = $sub;
				}
				continue;
			}
			if (file_exists($full)) {
				$out['changed'][] = $sub;   // a folder, or anything else that is not the file
				continue;
			}
			$out[self::looked($dir, $sub) ? 'removed' : 'not_read'][] = $sub;
		}
		self::walk($dir, '', $prefix, $list['listed'], $out);
		foreach ($out as $key => $paths) {
			$paths = array_values(array_unique($paths));
			sort($paths);
			$out[$key] = $paths;
		}
		return $out;
	}

	/** Whether the manifest at $full is the signed one but for the mark's value. */
	private static function onlyTheMarkDiffers(string $full, string $signed): bool {
		$contents = @file_get_contents($full);
		foreach ($contents === false ? array() : self::withEitherMark($contents) as $candidate) {
			if ($candidate !== null && hash_equals($signed, hash('sha256', $candidate))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One folder of the walk for what the list does not name. A link is added
	 * and never followed. A folder that cannot be listed or entered is not
	 * read: what was added there cannot be seen.
	 */
	private static function walk(string $dir, string $under, string $prefix, array $listed, array &$out): void {
		$folder = $under === '' ? $dir : $dir . '/' . $under;
		$names = @scandir($folder);
		if ($names === false || !self::canEnter($folder)) {
			$out['not_read'][] = ($under === '' ? '.' : $under) . '/';
			return;
		}
		foreach ($names as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			$sub = $under === '' ? $name : $under . '/' . $name;
			$full = $dir . '/' . $sub;
			if (is_link($full)) {
				if (!isset($listed[$prefix . $sub])) {
					$out['added'][] = $sub;
				}
				continue;
			}
			if (is_dir($full)) {
				// A folder the signed list leaves out whole (cache/, .git/):
				// nothing under it could count as added, so it is not entered,
				// and one that cannot be entered is no gap in what was read.
				// Asked of a file under it, since a name alone can be left out
				// (.gitignore) without that covering a folder of that name.
				if (PackageSignature::excluded($prefix . $sub . '/x')) {
					continue;
				}
				self::walk($dir, $sub, $prefix, $listed, $out);
				continue;
			}
			if (isset($listed[$prefix . $sub]) || self::own($sub) || PackageSignature::excluded($prefix . $sub)) {
				continue;
			}
			$out['added'][] = $sub;
		}
	}

	/** The record itself, or the name it is written under before the rename: never a difference. */
	private static function own(string $sub): bool {
		return $sub === self::FILE_NAME || (bool)preg_match('/^' . self::FILE_NAME . '\.[0-9a-f]{16}\.tmp$/', $sub);
	}

	/**
	 * Write the record. A new file under a random name in the same folder,
	 * opened so that an existing name is refused, written through that handle
	 * and renamed onto FORK_RECORD: a rename replaces a link and does not
	 * follow one. The random name is the protection, since opening an
	 * existing dangling link this way would make the link's target.
	 */
	private static function write(string $dir, array $record): bool {
		$doc = array('format' => self::FORMAT, 'name' => basename($dir), 'listing' => $record['listing']);
		foreach (self::FIELDS as $field) {
			$doc[$field] = self::field($record[$field] ?? null);
		}
		$bytes = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
		$final = $dir . '/' . self::FILE_NAME;
		if (!is_link($final) && is_dir($final)) {
			return false;
		}
		$tmp = $final . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = @fopen($tmp, 'x');
		if ($handle === false) {
			return false;
		}
		$ok = fwrite($handle, $bytes) === strlen($bytes);
		$ok = fclose($handle) && $ok;
		$ok = $ok && @chmod($tmp, 0644) && @rename($tmp, $final);
		if (!$ok) {
			@unlink($tmp);
		}
		clearstatcache(true, $final);
		return $ok;
	}
}
