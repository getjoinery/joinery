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
	 *               published_at:string, log_origin:string, log_index:?int}|null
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
		);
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
