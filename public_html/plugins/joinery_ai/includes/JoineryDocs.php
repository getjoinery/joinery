<?php
/**
 * JoineryDocs — the Joinery documentation this site runs, searchable by the
 * assistant (search_joinery_docs, joinery_site read_doc).
 *
 * What it reads: every Markdown file under the release's docs/ and under each
 * plugin's docs/ on this disk, the documentation that ships with the release
 * this site runs. Nothing is fetched and nothing leaves the server. A plugin's
 * documents say whether that plugin is active here, so an answer about a
 * feature this site has not switched on can say so.
 *
 * How: each document is split at its headings (a heading inside fenced code
 * is text), and a search ranks the sections by how many of the query's words
 * they hold, a word in the heading counting more than one in the body. Read
 * from disk, parsed once a request: a few megabytes, and no stored copy to go
 * stale after an upgrade.
 *
 * Paths a caller names are looked up among the files found, never opened as
 * given.
 *
 * @version 1.1 - read by joinery_site read_doc
 * @version 1.0
 */
class JoineryDocs {

	/** Longest section returned whole, in characters. */
	const SECTION_CAP = 8000;

	/** Characters of a further hit's excerpt. */
	const EXCERPT = 400;

	/** Words too common to rank on. */
	const STOPWORDS = array('the', 'and', 'for', 'how', 'what', 'where', 'when', 'which', 'who', 'why', 'can', 'does',
		'with', 'this', 'that', 'from', 'are', 'was', 'its', 'into', 'about', 'there', 'their', 'your', 'you', 'not',
		'any', 'all', 'but', 'has', 'have', 'will', 'would', 'should', 'could', 'joinery', 'site', 'page');

	/** @var string|null a tree to read instead of this install's, for tests */
	public static $root = null;

	/** @var array path => [mtime, sections], for the life of the request */
	private static $parsed = array();

	/** A document's sections, parsed once a request (and again when the file changes). */
	private static function sectionsFor(string $path, string $file): array {
		$mtime = (int)@filemtime($file);
		if (!isset(self::$parsed[$path]) || self::$parsed[$path][0] !== $mtime) {
			$markdown = @file_get_contents($file);
			self::$parsed[$path] = array($mtime, is_string($markdown) ? self::sectionsOf($path, $markdown) : array());
		}
		return self::$parsed[$path][1];
	}

	/**
	 * Every document: relative path => ['file' => absolute path, 'plugin' => name or '', 'active' => bool].
	 */
	public static function documents(): array {
		$root = rtrim(self::$root ?? PathHelper::getRootDir(), '/');
		$out = array();
		foreach (self::markdownUnder($root . '/docs') as $rel => $abs) {
			$out['docs/' . $rel] = array('file' => $abs, 'plugin' => '', 'active' => true);
		}
		foreach (glob($root . '/plugins/*', GLOB_ONLYDIR) ?: array() as $dir) {
			$name = basename($dir);
			if (!preg_match('/^[a-z0-9_]+$/', $name) || is_link($dir)) {
				continue;
			}
			$manifest = json_decode((string)@file_get_contents($dir . '/plugin.json'), true);
			if (!is_array($manifest) || ($manifest['included_in_publish'] ?? true) === false) {
				continue;
			}
			$active = self::$root !== null ? true : PluginHelper::isPluginActive($name);
			foreach (self::markdownUnder($dir . '/docs') as $rel => $abs) {
				$out['plugins/' . $name . '/docs/' . $rel] = array('file' => $abs, 'plugin' => $name, 'active' => (bool)$active);
			}
		}
		ksort($out);
		return $out;
	}

	/**
	 * The sections that best match $query, best first: each
	 * ['path', 'heading', 'body', 'plugin', 'active', 'matched'].
	 */
	public static function search(string $query, int $limit = 5): array {
		$terms = self::terms($query);
		if (!$terms) {
			return array();
		}
		$hits = array();
		foreach (self::documents() as $path => $doc) {
			foreach (self::sectionsFor($path, $doc['file']) as $s) {
				$heading = mb_strtolower($s['heading']);
				$body = mb_strtolower($s['body']);
				$matched = 0;
				$score = 0;
				foreach ($terms as $t) {
					$in_heading = substr_count($heading, $t);
					$in_body = substr_count($body, $t);
					if ($in_heading + $in_body > 0) {
						$matched++;
						$score += 6 * $in_heading + min($in_body, 8);
					}
				}
				if ($matched === 0) {
					continue;
				}
				$hits[] = array('path' => $path, 'heading' => $s['heading'], 'body' => $s['body'],
					'plugin' => $doc['plugin'], 'active' => $doc['active'], 'matched' => $matched, 'score' => $score,
					// The FAQ answers a question outright: ahead of a document on a tie.
					'faq' => strpos($path, '/faq/') !== false ? 1 : 0);
			}
		}
		usort($hits, function ($a, $b) {
			return array($b['matched'], $b['faq'], $b['score']) <=> array($a['matched'], $a['faq'], $a['score']);
		});
		return array_slice($hits, 0, max(1, min($limit, 10)));
	}

	/**
	 * One document: its whole outline when $heading is '', else the section
	 * whose heading chain ends with (or equals) $heading. Null when the path is
	 * not a document here; ['found' => false, 'headings' => [...]] when the
	 * heading is not in it.
	 */
	public static function read(string $path, string $heading = ''): ?array {
		$docs = self::documents();
		$path = ltrim(trim($path), '/');
		if (!isset($docs[$path])) {
			return null;
		}
		$sections = self::sectionsFor($path, $docs[$path]['file']);
		$headings = array_values(array_unique(array_column($sections, 'heading')));
		$heading = trim($heading);
		if ($heading === '') {
			return array('found' => true, 'headings' => $headings, 'plugin' => $docs[$path]['plugin'],
				'active' => $docs[$path]['active'], 'text' => null);
		}
		$want = mb_strtolower($heading);
		$parts = array();
		foreach ($sections as $s) {
			$chain = mb_strtolower($s['heading']);
			$last = mb_strtolower((string)substr(strrchr(' > ' . $s['heading'], '>'), 1));
			if ($chain === $want || trim($last) === $want || substr($chain, -strlen(' > ' . $want)) === ' > ' . $want) {
				$parts[] = $s;
			}
		}
		if (!$parts) {
			return array('found' => false, 'headings' => $headings, 'plugin' => $docs[$path]['plugin'],
				'active' => $docs[$path]['active'], 'text' => null);
		}
		$text = '';
		foreach ($parts as $s) {
			$text .= ($text === '' ? '' : "\n\n") . $s['body'];
		}
		return array('found' => true, 'headings' => $headings, 'heading' => $parts[0]['heading'],
			'plugin' => $docs[$path]['plugin'], 'active' => $docs[$path]['active'], 'text' => self::cap($text, self::SECTION_CAP));
	}

	/**
	 * A Markdown document as sections: [heading, body] each, the heading the
	 * chain of headings above it joined with " > ". Headings inside fenced code
	 * are text; text before the first heading belongs to the title; a section
	 * with no body of its own is left out.
	 */
	public static function sectionsOf(string $path, string $markdown): array {
		$lines = preg_split('/\r?\n/', $markdown);
		$title = '';
		foreach ($lines as $line) {
			if (preg_match('/^#\s+(.+)$/', $line, $m)) { $title = trim($m[1]); break; }
		}
		if ($title === '') {
			$title = ucfirst(str_replace('_', ' ', basename($path, '.md')));
		}
		$chain = array(1 => $title);
		$sections = array();
		$buffer = array();
		$current = $title;
		$fence = false;
		$flush = function () use (&$buffer, &$current, &$sections) {
			$body = trim(implode("\n", $buffer));
			if ($body !== '') {
				$sections[] = array('heading' => $current, 'body' => $body);
			}
			$buffer = array();
		};
		foreach ($lines as $line) {
			if (preg_match('/^\s*(```|~~~)/', $line)) {
				$fence = !$fence;
				$buffer[] = $line;
				continue;
			}
			if (!$fence && preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
				$flush();
				$level = strlen($m[1]);
				if ($level === 1) {
					$chain = array(1 => trim($m[2]));
				} else {
					foreach (array_keys($chain) as $l) {
						if ($l >= $level) unset($chain[$l]);
					}
					$chain[$level] = trim($m[2]);
				}
				ksort($chain);
				$current = implode(' > ', $chain);
				continue;
			}
			$buffer[] = $line;
		}
		$flush();
		return $sections;
	}

	/** The words of a query worth ranking on: lower case, three letters or more, no stopwords. */
	public static function terms(string $query): array {
		preg_match_all('/[\p{L}\p{N}_\-\.]{3,}/u', mb_strtolower($query), $m);
		$out = array();
		foreach ($m[0] as $w) {
			$w = trim($w, '.-');
			if (strlen($w) >= 3 && !in_array($w, self::STOPWORDS, true)) {
				$out[$w] = true;
			}
		}
		return array_slice(array_keys($out), 0, 12);
	}

	public static function cap(string $text, int $cap): string {
		return mb_strlen($text) > $cap ? rtrim(mb_substr($text, 0, $cap)) . "\n…(cut; read the section for the rest)" : $text;
	}

	/** Every .md file under $dir, keyed by its path relative to $dir. Symlinks are not followed. */
	private static function markdownUnder(string $dir): array {
		$out = array();
		if (!is_dir($dir) || is_link($dir)) {
			return $out;
		}
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file) {
			if ($file->isLink() || !$file->isFile() || strtolower($file->getExtension()) !== 'md') {
				continue;
			}
			$out[ltrim(substr($file->getPathname(), strlen($dir)), '/')] = $file->getPathname();
		}
		ksort($out);
		return $out;
	}
}
