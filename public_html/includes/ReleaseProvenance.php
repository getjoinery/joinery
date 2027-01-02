<?php
/**
 * ReleaseProvenance — what release this site is running, in the release's own
 * words (spec release_transparency, D7).
 *
 * A logged release ships its RELEASE_STATEMENT at the top of the code tree.
 * The statement names the version, the public commits the release was built
 * from, and the public log entry it was written to. This class reads that file
 * for the Updates page and for the upgrade's install record.
 *
 * It reads; it does not verify. The upgrade verified the statement before it
 * deployed the release, and a page served by the machine it describes cannot
 * prove anything about that machine anyway. The proof is utils/verify_release.php,
 * run somewhere else.
 *
 * It also asks the site's upgrade source which release it offers now
 * (offered()), for the pages that say whether this site is current.
 *
 * And it compares a verified package's release with this site's
 * (newerThanSite()): a plugin or theme from a newer release is refused before
 * anything is replaced, for it may need what this site's core does not have.
 *
 * And it says whether a verified package is the very copy a release holds
 * (notInRelease()): root starts a file of a plugin only when it is the copy
 * the site's own release holds, and an upgrade takes no other.
 *
 * @version 1.5 - standing() and notInRelease(): a package held against the release's own list
 * @version 1.4 - read() returns the plugins and themes the release holds, each with the hash the statement records
 *                for its manifest (specs/republish_checks_packages_first.md D2)
 * @version 1.3 - newerThan() and newerThanSite(): the release a verified package was published with, against the site's
 * @version 1.2 - commit_url() links a core commit the public history rewrote to the commit that stands for it
 *                (ReleaseHistoryMap, specs_private_repo D5)
 * @version 1.1 - offered(): the version the upgrade source offers, asked live
 * @version 1.0
 */
class ReleaseProvenance {

	/** The public repositories every logged release is built from (D1). */
	const CORE_REPO  = 'https://github.com/getjoinery/joinery';
	const AGENT_REPO = 'https://github.com/getjoinery/joinery-agent';

	/**
	 * The running release as its statement records it, or null when the tree
	 * carries no statement (a release from before logging, or the origin's own
	 * working tree) or the file is not one a publish writes.
	 *
	 * @return array{version:string, core_commit:string, agent_commit:string,
	 *               published_at:string, log_origin:string, log_index:?int,
	 *               packages:?array{plugin:array<string,string>, theme:array<string,string>}}|null
	 */
	public static function running(?string $live_directory = null): ?array {
		$dir = rtrim($live_directory ?? PathHelper::getRootDir(), '/');
		$path = $dir . '/' . PackageSignature::STATEMENT_NAME;
		if (!is_file($path)) {
			return null;
		}
		return self::read((string)@file_get_contents($path));
	}

	/** The fields running() returns, from a statement file's bytes; null when they are not a statement. */
	public static function read(string $body): ?array {
		$file = json_decode($body, true);
		if (!is_array($file) || !is_array($file['envelope'] ?? null)) {
			return null;
		}
		$payload = json_decode((string)base64_decode((string)($file['envelope']['payload'] ?? ''), true), true);
		if (!is_array($payload) || trim((string)($payload['version'] ?? '')) === '') {
			return null;
		}
		$entry = is_array($file['entry'] ?? null) ? $file['entry'] : array();
		return array(
			'version'      => (string)$payload['version'],
			'core_commit'  => self::commit($payload['core_commit'] ?? ''),
			'agent_commit' => self::commit($payload['agent_commit'] ?? ''),
			'published_at' => (string)($payload['published_at'] ?? ''),
			'log_origin'   => (string)($entry['log_origin'] ?? ''),
			'log_index'    => isset($entry['log_index']) && is_numeric($entry['log_index']) ? (int)$entry['log_index'] : null,
			'packages'     => self::packages($payload['artifacts'] ?? null),
		);
	}

	/**
	 * The plugins and themes a statement's artifact list holds, each with the
	 * hash the statement records for its manifest (PackageSignature::
	 * statementSubject()): array('plugin' => [name => hash], 'theme' => [name => hash]).
	 *
	 * Null when the list is not one a publish writes. Every one has a `core`
	 * entry, and a list without it is no ground for saying that a release holds
	 * no packages. Names are as written: a caller that makes a path of one
	 * checks it first (TreeManifestPublisher::republish_packages()).
	 */
	private static function packages($artifacts): ?array {
		if (!is_array($artifacts) || !isset($artifacts['core'])) {
			return null;
		}
		$packages = array('plugin' => array(), 'theme' => array());
		foreach ($artifacts as $key => $subject) {
			$parts = explode('/', (string)$key, 2);
			if (count($parts) === 2 && isset($packages[$parts[0]])) {
				$packages[$parts[0]][$parts[1]] = is_string($subject) ? $subject : '';
			}
		}
		return $packages;
	}

	/**
	 * The version $source offers now, asked live: ['version' => '', 'error' => ''].
	 * It is the question utils/upgrade.php asks before it downloads. A source
	 * that cannot be reached comes back as an error to show, not a throw: the
	 * page asking still has the rest of itself to render.
	 */
	public static function offered(string $source): array {
		$source = trim($source);
		if ($source === '') {
			return array('version' => '', 'error' => 'No upgrade source is set for this site.');
		}
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => rtrim($source, '/') . '/utils/upgrade?serve-upgrade=1',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_CONNECTTIMEOUT => 8,
			CURLOPT_MAXFILESIZE_LARGE => SameSiteFetch::MAX_BYTES,
		));
		$body = SameSiteFetch::exec($curl, 5);
		$err  = curl_error($curl);
		if ($body === false || $err !== '') {
			return array('version' => '', 'error' => 'Could not reach ' . $source . ': ' . $err);
		}
		$status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		if ($status >= 300 && $status < 400) {
			$to = (string)parse_url((string)curl_getinfo($curl, CURLINFO_REDIRECT_URL), PHP_URL_HOST);
			return array('version' => '', 'error' => 'The upgrade source redirects to another site'
				. ($to !== '' ? ' (' . $to . ')' : '') . '; set the upgrade source to that address.');
		}
		$decoded = json_decode((string)$body, true);
		$version = is_array($decoded) ? trim((string)($decoded['system_version'] ?? '')) : '';
		return $version === ''
			? array('version' => '', 'error' => 'The upgrade source answered, but named no version.')
			: array('version' => $version, 'error' => '');
	}

	/**
	 * The release the package in $package_dir was published with, when that is
	 * newer than $version; null when it is the same or an older one.
	 *
	 * Ask only of a directory PackageSignature::verify() has just called
	 * `signed`: the statement read here is one of the files that verdict
	 * covers, and on any other package it is whatever somebody wrote. A
	 * package with no statement, or one that names no version of three
	 * numbers, answers null: nothing in it says which release it is from.
	 * Where $version is not a version of three numbers the package counts as
	 * newer, for nothing shows that it fits.
	 */
	public static function newerThan(string $package_dir, string $version): ?string {
		$theirs = trim((string)(self::running($package_dir)['version'] ?? ''));
		if (!self::isVersion($theirs)) {
			return null;
		}
		$version = trim($version);
		// Digits and dots alone, so version_compare() compares the numbers.
		return (!self::isVersion($version) || version_compare($theirs, $version, '>')) ? $theirs : null;
	}

	/**
	 * Why a verified package cannot go onto this site, or null when it can:
	 * it is from a newer release than the site's own (newerThan()).
	 *
	 * @param string $type 'plugin' or 'theme', the word the sentence uses
	 */
	public static function newerThanSite(string $package_dir, string $type): ?string {
		$site = trim((string)LibraryFunctions::get_joinery_version());
		$theirs = self::newerThan($package_dir, $site);
		if ($theirs === null) {
			return null;
		}
		$type = $type === 'theme' ? 'theme' : 'plugin';
		if (!self::isVersion($site)) {
			return "This $type is from release $theirs, and the release this site runs could not be read. Update the site first, then install it.";
		}
		return "This $type is from release $theirs and this site runs $site. Update the site first, then install it.";
	}

	/**
	 * Is the package in $package_dir the copy the release in $core_dir holds?
	 * 'same', 'other' (the release holds another copy under this name),
	 * 'unnamed' (it holds none), 'no list' (the core carries no statement to
	 * ask: a release from before logging, or a developer's own tree), or
	 * 'unreadable' (it carries one that cannot be read, which is no yes).
	 *
	 * By the hash the statement records for the package's listing, which
	 * stays the same from one release to the next while the package does.
	 * Never by the package's version number, which its maker may lower.
	 * It compares the listing and not the files: ask only of a directory
	 * PackageSignature::verify() has just called `signed`. Before root starts
	 * a file of it, that is verify() with `fresh`: without it a file on a path
	 * no listing names (a folder called cache) is passed over, and the class
	 * loader takes classes from there. $core_dir is a public_html whose files
	 * came in verified.
	 *
	 * @param string $type 'plugin' or 'theme'
	 */
	public static function standing(string $package_dir, string $type, string $core_dir): string {
		$release = self::running($core_dir);
		if (!is_array($release['packages'] ?? null)) {
			$statement = rtrim($core_dir, '/') . '/' . PackageSignature::STATEMENT_NAME;
			return file_exists($statement) || is_link($statement) ? 'unreadable' : 'no list';
		}
		$named = $release['packages'][$type][basename($package_dir)] ?? null;
		if ($named === null) {
			return 'unnamed';
		}
		$body = @file_get_contents(rtrim($package_dir, '/') . '/' . PackageSignature::MANIFEST_NAME);
		return is_string($body) && $named !== '' && hash_equals($named, PackageSignature::statementSubject($body)) ? 'same' : 'other';
	}

	/** standing() as the sentence a person reads, or '' where the package is the release's own copy or there is no list. */
	public static function notInRelease(string $package_dir, string $type, string $core_dir): string {
		$standing = self::standing($package_dir, $type, $core_dir);
		if ($standing === 'same' || $standing === 'no list') {
			return '';
		}
		if ($standing === 'unreadable') {
			return 'the list of what the release holds (' . PackageSignature::STATEMENT_NAME . ') could not be read';
		}
		$version = (string)(self::running($core_dir)['version'] ?? '');
		return $standing === 'other'
			? "this $type is another copy than the one release $version holds"
			: "release $version holds no $type of this name";
	}

	private static function isVersion(string $version): bool {
		return preg_match('/^\d+\.\d+\.\d+$/D', $version) === 1;
	}

	/**
	 * A commit's page in its public repository; '' for anything that is not a
	 * full commit hash. A core commit the public history rewrote links to the
	 * commit this site's commit map names for it, which GitHub still serves.
	 *
	 * @param ReleaseHistoryMap|null $map  the map to follow; this site's own by default
	 */
	public static function commit_url(string $repo, string $commit, ?ReleaseHistoryMap $map = null): string {
		$commit = self::commit($commit);
		if ($commit === '') {
			return '';
		}
		if ($repo === self::CORE_REPO) {
			try {
				$commit = ($map ?? ReleaseHistoryMap::installed())->current($commit);
			} catch (ReleaseHistoryMapException $e) {
				// A link is not worth a broken page; the old hash still names the release.
			}
		}
		return $repo . '/commit/' . $commit;
	}

	private static function commit($value): string {
		$value = strtolower(trim((string)$value));
		return preg_match('/^[0-9a-f]{40}$/', $value) ? $value : '';
	}
}
