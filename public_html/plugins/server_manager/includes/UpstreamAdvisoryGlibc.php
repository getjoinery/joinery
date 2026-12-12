<?php
/**
 * UpstreamAdvisoryGlibc - glibc's own security advisories, from the
 * advisories/ folder of its git (specs/package_fixes_automatic.md WP2).
 *
 * glibc's fix commits name a bug number and seldom the CVE, so a search of
 * commit messages finds nothing. Its advisories do name them: one small text
 * file per CVE, advisories/GLIBC-SA-<year>-<number> on the master branch,
 * with these lines after the description:
 *
 *   CVE-Id: CVE-2026-146838
 *   Fix-Commit: 622b721b2376ca512bcc4e671c26f1de9555d9a8 (2.45)
 *   CVSS: CVSS:3.1/AV:N/AC:H/PR:N/UI:N/S:U/C:N/I:H/A:H - 7.4
 *
 * There is one Fix-Commit line per commit and per branch the fix was put on:
 * "(2.45)" is the release the main branch becomes, "(2.43-25)" a commit on
 * the 2.43 release branch. An advisory is published when the hole is, which
 * can be before any fix is committed: it then has no Fix-Commit line, and
 * gains them as the fix lands. So "fixed" here is that the advisory names a
 * fix commit; a CVE with none is not built for and not raised, because
 * upstream has nothing to carry yet.
 *
 * The rating is the advisory's CVSS base score in the usual bands (9.0
 * critical, 7.0 high, 4.0 medium, above 0 low).
 *
 * Read once an hour from sourceware's web view of the repository, with no
 * archive to unpack: one page lists the folder, and each advisory of this
 * year and last is read as plain text, the newest MAX_ADVISORIES of them.
 * Any of them that cannot be read makes the whole answer unread, so the watch
 * keeps its last good one.
 *
 * @version 1.0
 */
class UpstreamAdvisoryGlibc implements UpstreamAdvisoryDriver {

	/** The advisories folder on the master branch, as a page listing its files. */
	const URL = 'https://sourceware.org/git/?p=glibc.git;a=tree;f=advisories;hb=refs/heads/master';

	/** One advisory as plain text; its name follows. */
	const RAW = 'https://sourceware.org/git/?p=glibc.git;a=blob_plain;hb=refs/heads/master;f=advisories/';

	/** One advisory as a page a person reads; its name follows. */
	const PAGE = 'https://sourceware.org/git/?p=glibc.git;a=blob;hb=refs/heads/master;f=advisories/';

	/** The most advisories read in one look, newest first. */
	const MAX_ADVISORIES = 30;

	/** @var callable(string $url): ?string */
	protected $fetcher;

	/** @var int|null */
	protected $now;

	/** @var array|null the last advisories read, which commits() answers from */
	protected $read = null;

	/**
	 * @param callable|null $fetcher tests only: fn(string $url): ?string
	 * @param int|null      $now     tests only
	 */
	public function __construct($fetcher = null, ?int $now = null) {
		$this->fetcher = $fetcher ?? array('UbuntuCveTracker', 'httpGet');
		$this->now = $now;
	}

	public function covers(string $source): bool {
		return $source === 'glibc';
	}

	public function label(): string {
		return 'glibc';
	}

	public function advisories(): ?array {
		$page = call_user_func($this->fetcher, self::URL);
		if (!is_string($page) || !preg_match_all('/\bGLIBC-SA-(\d{4})-(\d{4,6})\b/', $page, $m, PREG_SET_ORDER)) {
			return null;
		}
		$year = (int)gmdate('Y', $this->now ?? time());
		$names = array();
		foreach ($m as $f) {
			if ((int)$f[1] === $year || (int)$f[1] === $year - 1) {
				$names[sprintf('%04d-%08d', (int)$f[1], (int)$f[2])] = $f[0];
			}
		}
		// Newest first, so the cap leaves out the oldest.
		krsort($names);
		$out = array();
		foreach (array_slice(array_values($names), 0, self::MAX_ADVISORIES) as $name) {
			$text = call_user_func($this->fetcher, self::RAW . $name);
			if (!is_string($text)) {
				return null;
			}
			$a = self::advisory($text, self::PAGE . $name);
			if ($a !== null) {
				$out[$a['cve']] = $a['advisory'];
			}
		}
		ksort($out);
		return $this->read = $out;
	}

	public function ids(string $cve): array {
		return array();
	}

	public function commits(string $cve): array {
		$a = $this->read ?? $this->advisories();
		return is_array($a) && isset($a[$cve]) ? $a[$cve]['commits'] : array();
	}

	/**
	 * One advisory file as ['cve' => id, 'advisory' => the driver's row]; null
	 * when it names no CVE (or more than one: a file is one CVE's).
	 */
	public static function advisory(string $text, string $url = ''): ?array {
		if (!preg_match_all('/^CVE-Id:[ \t]*(CVE-\d{4}-\d{4,})[ \t]*$/m', $text, $ids) || count(array_unique($ids[1])) !== 1) {
			return null;
		}
		$commits = array();
		$fixed_in = array();
		if (preg_match_all('/^Fix-Commit:[ \t]*([0-9a-f]{40})\b[ \t]*(?:\(([^)\n]*)\))?/m', $text, $fc, PREG_SET_ORDER)) {
			foreach ($fc as $f) {
				$commits[$f[1]] = true;
				// A plain release ("2.45") is one the fix ships in; "2.43-25" is a
				// commit on a release branch, which is no release.
				if (isset($f[2]) && preg_match('/^\d+\.\d+$/', trim($f[2]))) { $fixed_in[trim($f[2])] = true; }
			}
		}
		$rating = '';
		if (preg_match('/^CVSS:.*-[ \t]*(\d{1,2}(?:\.\d)?)[ \t]*$/m', $text, $s)) {
			$score = (float)$s[1];
			$rating = $score >= 9.0 ? 'critical' : ($score >= 7.0 ? 'high' : ($score >= 4.0 ? 'medium' : ($score > 0 ? 'low' : '')));
		}
		$fixed_in = array_keys($fixed_in);
		usort($fixed_in, 'version_compare');
		return array('cve' => $ids[1][0], 'advisory' => array(
			'rating'   => $rating,
			'fixed'    => count($commits) > 0,
			'fixed_in' => implode(', ', $fixed_in),
			'url'      => $url,
			'ids'      => array(),
			'commits'  => array_keys($commits),
		));
	}
}
?>
