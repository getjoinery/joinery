<?php
/**
 * DocsScanner - Shared markdown documentation scanner.
 *
 * Used by both the admin help viewer (adm/admin_help.php) and the public
 * documentation page (views/documentation.php). All scanning, title/description
 * extraction, doc loading and saving (with path-traversal protection), and
 * auto-generated landing markup live here so the two viewers stay in lock-step.
 */

class DocsScanner {

	/** The public documentation page; each document has an address under it. */
	const PUBLIC_PATH = '/documentation';

	/**
	 * A document's address in the viewer at $base_url. The public page has one
	 * for each document, the key with hyphens for its underscores
	 * (/documentation/plugin/mailbox/using-your-own-model), which a search engine
	 * reads as words. The admin viewer is one page that takes the key as ?doc=.
	 *
	 * @param string $base_url '/admin/admin_help', or the public page here or on another site
	 * @param string $doc_key  a key scan_all() lists; '' or 'index' for the overview
	 */
	public static function address(string $base_url, string $doc_key): string {
		if ($doc_key === '' || $doc_key === 'index') return $base_url;
		return substr($base_url, -strlen(self::PUBLIC_PATH)) === self::PUBLIC_PATH
			? $base_url . '/' . self::slug($doc_key)
			: $base_url . '?doc=' . $doc_key;
	}

	/** A document key as the public page's address writes it. */
	private static function slug(string $doc_key): string {
		return strtolower(str_replace('_', '-', $doc_key));
	}

	/**
	 * The key of the document a public address names, given what follows
	 * PUBLIC_PATH in it, or null when there is none. The words are only compared
	 * with the documents that exist, never made into a file name.
	 *
	 * @param array $doc_tree what scan_all() returned
	 */
	public static function key_for_slug(string $slug, array $doc_tree): ?string {
		$slug = self::slug($slug);
		if ($slug === 'index') return 'index';
		foreach ($doc_tree as $docs) {
			foreach ($docs as $doc) {
				if (self::slug($doc['key']) === $slug) return $doc['key'];
			}
		}
		return null;
	}

	/**
	 * The one address a document is published at, for search engines. Every site
	 * serves a copy of the platform's documentation, and all of them name
	 * Joinery's own (SupportChatClient::PUBLIC_DOCS_URL), so the copies do not
	 * compete with it. The documentation of a plugin Joinery does not publish, or
	 * of a local fork, is this site's.
	 *
	 * @param string $doc_key a key load_doc() found, or '' for the index
	 */
	public static function published_address($doc_key = ''): string {
		$base = SupportChatClient::PUBLIC_DOCS_URL;
		$segments = explode('/', $doc_key);
		if (count($segments) > 2 && $segments[0] === 'plugin') {
			$manifest = json_decode((string)@file_get_contents(
				PathHelper::getIncludePath('plugins/' . $segments[1] . '/plugin.json')), true);
			if (empty($manifest['included_in_publish']) || empty($manifest['receives_upgrades'])) {
				$base = LibraryFunctions::get_absolute_url(self::PUBLIC_PATH);
			}
		}
		return self::address($base, $doc_key);
	}

	/** Whether this site is the one the documentation is published at. */
	public static function is_published_here(): bool {
		return strcasecmp((string)parse_url(LibraryFunctions::get_absolute_url('/'), PHP_URL_HOST),
			(string)parse_url(SupportChatClient::PUBLIC_DOCS_URL, PHP_URL_HOST)) === 0;
	}

	/**
	 * Resolve a markdown link href to a canonical doc key, or null if it
	 * doesn't point at a known doc file inside an allowed root.
	 *
	 * Accepts any path shape:
	 *   - bare filename ("api.md")                — resolved against $current_doc_dir
	 *   - web-root absolute ("/docs/routing.md")  — resolved against public_html
	 *   - relative with .. ("../foo/bar.md")      — resolved against $current_doc_dir
	 *
	 * Security: realpath() canonicalizes the resolved path, then the result
	 * must live inside public_html/docs/ or public_html/plugins/{name}/docs/
	 * (with plugin name matching ^[a-zA-Z0-9_-]+$). Anything else returns null.
	 *
	 * Returns 'foo', 'subfolder/foo', or 'plugin/{name}/{slug}'.
	 */
	public static function path_to_key($href, $current_doc_dir) {
		if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) return null;

		if (($hash_pos = strpos($href, '#')) !== false) {
			$href = substr($href, 0, $hash_pos);
		}
		if ($href === '') return null;

		if ($href[0] === '/') {
			$candidate = PathHelper::getIncludePath(ltrim($href, '/'));
		} else {
			$candidate = $current_doc_dir . '/' . $href;
		}

		$canonical = realpath($candidate);
		if ($canonical === false) return null;
		if (substr($canonical, -3) !== '.md') return null;

		$docs_root = realpath(PathHelper::getIncludePath('docs'));
		if ($docs_root !== false && strpos($canonical, $docs_root . DIRECTORY_SEPARATOR) === 0) {
			$relative = substr($canonical, strlen($docs_root) + 1);
			$relative = preg_replace('/\.md$/', '', $relative);
			$segments = explode('/', $relative);
			if (count($segments) > 2) return null;
			foreach ($segments as $seg) {
				if (!preg_match('/^[a-zA-Z0-9_-]+$/', $seg)) return null;
			}
			return $relative;
		}

		$plugins_root = realpath(PathHelper::getIncludePath('plugins'));
		if ($plugins_root !== false && strpos($canonical, $plugins_root . DIRECTORY_SEPARATOR) === 0) {
			$relative = substr($canonical, strlen($plugins_root) + 1);
			$parts = explode('/', $relative);
			if (count($parts) < 3) return null;
			$plugin_name = $parts[0];
			if (!preg_match('/^[a-zA-Z0-9_-]+$/', $plugin_name)) return null;
			if ($parts[1] !== 'docs') return null;
			$slug_parts = array_slice($parts, 2);
			if (count($slug_parts) > 2) return null;
			$last_idx = count($slug_parts) - 1;
			$slug_parts[$last_idx] = preg_replace('/\.md$/', '', $slug_parts[$last_idx]);
			foreach ($slug_parts as $seg) {
				if (!preg_match('/^[a-zA-Z0-9_-]+$/', $seg)) return null;
			}
			return 'plugin/' . $plugin_name . '/' . implode('/', $slug_parts);
		}

		return null;
	}

	/**
	 * Discover plugin docs directories. Returns [plugin_name => absolute_docs_path].
	 */
	public static function discover_plugin_docs() {
		$sources = array();
		$plugins_dir = PathHelper::getIncludePath('plugins');
		if (!is_dir($plugins_dir)) return $sources;

		$entries = scandir($plugins_dir);
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') continue;
			$docs_path = $plugins_dir . '/' . $entry . '/docs';
			if (is_dir($docs_path) && is_readable($docs_path)) {
				$sources[$entry] = $docs_path;
			}
		}
		return $sources;
	}

	/**
	 * Scan core docs plus every plugin's docs/ directory. Plugin docs land in
	 * groups keyed 'plugin/{plugin_name}' with their doc keys prefixed by
	 * 'plugin/{plugin_name}/'.
	 */
	public static function scan_all($core_dir) {
		$tree = self::scan($core_dir);

		foreach (self::discover_plugin_docs() as $plugin_name => $plugin_docs_dir) {
			$plugin_tree = self::scan($plugin_docs_dir);
			$new_group = 'plugin/' . $plugin_name;

			foreach ($plugin_tree as $group => $docs) {
				if (!isset($tree[$new_group])) $tree[$new_group] = array();
				foreach ($docs as $doc) {
					$doc['key'] = 'plugin/' . $plugin_name . '/' . $doc['key'];
					$doc['group'] = $new_group;
					$tree[$new_group][] = $doc;
				}
			}

			if (isset($tree[$new_group])) {
				usort($tree[$new_group], function ($a, $b) {
					return strcasecmp($a['title'], $b['title']);
				});
			}
		}
		return $tree;
	}

	/**
	 * Recursively scan a docs directory for .md files (one level of subdirs).
	 * Returns: ['_top' => [...], 'subfolder' => [...]] where each entry has
	 * keys: key, filename, title, description, group.
	 */
	public static function scan($docs_dir) {
		$tree = array('_top' => array());

		if (!is_dir($docs_dir)) {
			return $tree;
		}

		self::scan_directory($docs_dir, '', $tree, $docs_dir);

		$entries = scandir($docs_dir);
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') continue;
			$subpath = $docs_dir . '/' . $entry;
			if (is_dir($subpath)) {
				$tree[$entry] = array();
				self::scan_directory($subpath, $entry, $tree, $docs_dir);
			}
		}

		foreach ($tree as $group => &$docs) {
			usort($docs, function ($a, $b) {
				return strcasecmp($a['title'], $b['title']);
			});
		}
		unset($docs);

		foreach ($tree as $group => $docs) {
			if (empty($docs)) {
				unset($tree[$group]);
			}
		}

		return $tree;
	}

	private static function scan_directory($dir, $group_key, &$tree, $docs_dir) {
		$target_group = $group_key === '' ? '_top' : $group_key;
		$files = scandir($dir);

		foreach ($files as $file) {
			if ($file === '.' || $file === '..' || $file === 'index.md') continue;
			if (pathinfo($file, PATHINFO_EXTENSION) !== 'md') continue;

			$filepath = $dir . '/' . $file;
			if (!is_readable($filepath)) continue;

			$basename = pathinfo($file, PATHINFO_FILENAME);
			$doc_key = $group_key === '' ? $basename : $group_key . '/' . $basename;

			$tree[$target_group][] = array(
				'key' => $doc_key,
				'filename' => $file,
				'title' => self::extract_title($filepath, $basename),
				'description' => self::extract_description($filepath),
				'group' => $target_group,
			);
		}
	}

	/**
	 * Extract the first H1 from a markdown file. Falls back to a humanized filename.
	 */
	public static function extract_title($filepath, $basename) {
		$handle = @fopen($filepath, 'r');
		if (!$handle) {
			return self::title_from_filename($basename);
		}

		$lines_read = 0;
		while (($line = fgets($handle)) !== false && $lines_read < 20) {
			$line = trim($line);
			if (preg_match('/^# (.+)$/', $line, $matches)) {
				fclose($handle);
				return trim($matches[1]);
			}
			$lines_read++;
		}
		fclose($handle);

		return self::title_from_filename($basename);
	}

	public static function title_from_filename($basename) {
		return ucwords(str_replace(array('_', '-'), array(' ', ' '), $basename));
	}

	/**
	 * Pull the first non-heading, non-empty paragraph and trim to ~150 chars.
	 */
	public static function extract_description($filepath) {
		$handle = @fopen($filepath, 'r');
		if (!$handle) return '';

		$lines_read = 0;
		$past_title = false;
		while (($line = fgets($handle)) !== false && $lines_read < 50) {
			$line = trim($line);
			$lines_read++;

			if ($line === '') continue;

			if (preg_match('/^#{1,6} /', $line)) {
				$past_title = true;
				continue;
			}

			if (preg_match('/^[-=*]{3,}$/', $line)) continue;

			if (!$past_title) continue;

			fclose($handle);

			$desc = preg_replace('/\*\*(.+?)\*\*/', '$1', $line);
			$desc = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $desc);
			$desc = preg_replace('/`([^`]+)`/', '$1', $desc);

			if (strlen($desc) > 150) {
				$desc = substr($desc, 0, 147) . '...';
			}

			return $desc;
		}
		fclose($handle);
		return '';
	}

	/**
	 * Resolve a doc key to an absolute .md path inside an allowed docs root.
	 *
	 * The one place a doc key becomes a filesystem path, so a read and a write
	 * are guarded by the same rules rather than by two copies that can drift.
	 * Returns ['path' => string, 'error' => string]; path is empty when error
	 * is set.
	 *
	 * Core keys: each path segment must match ^[a-zA-Z0-9_-]+$, max one
	 * subdirectory deep, realpath must resolve inside $docs_dir.
	 *
	 * Plugin keys ('plugin/{plugin_name}/{slug}[/{subslug}]'): plugin_name and
	 * each slug segment must match ^[a-zA-Z0-9_-]+$; realpath must resolve
	 * inside that plugin's docs/ directory.
	 */
	public static function resolve_path($doc_key, $docs_dir) {
		// ?doc[]=x arrives as an array.
		if (!is_string($doc_key)) {
			return array('path' => '', 'error' => 'Invalid document name.');
		}
		$segments = explode('/', $doc_key);

		if (count($segments) >= 2 && $segments[0] === 'plugin') {
			$plugin_name = $segments[1];
			$slug_segments = array_slice($segments, 2);

			if (empty($slug_segments) || count($slug_segments) > 2) {
				return array('path' => '', 'error' => 'Invalid document path.');
			}

			if (!preg_match('/^[a-zA-Z0-9_-]+$/', $plugin_name)) {
				return array('path' => '', 'error' => 'Invalid plugin name.');
			}

			foreach ($slug_segments as $seg) {
				if (!preg_match('/^[a-zA-Z0-9_-]+$/', $seg)) {
					return array('path' => '', 'error' => 'Invalid document name.');
				}
			}

			$base_dir = PathHelper::getIncludePath('plugins/' . $plugin_name . '/docs');
			$relative_path = implode('/', $slug_segments) . '.md';
		} else {
			if (count($segments) > 2) {
				return array('path' => '', 'error' => 'Invalid document path.');
			}

			foreach ($segments as $seg) {
				if (!preg_match('/^[a-zA-Z0-9_-]+$/', $seg)) {
					return array('path' => '', 'error' => 'Invalid document name.');
				}
			}

			$base_dir = $docs_dir;
			$relative_path = implode('/', $segments) . '.md';
		}

		$filepath = $base_dir . '/' . $relative_path;

		$real_docs = realpath($base_dir);
		$real_file = realpath($filepath);

		if ($real_file === false || $real_docs === false || strpos($real_file, $real_docs . DIRECTORY_SEPARATOR) !== 0) {
			return array('path' => '', 'error' => 'Document not found.');
		}

		if (!is_readable($filepath)) {
			return array('path' => '', 'error' => 'Document is not readable.');
		}

		return array('path' => $filepath, 'error' => '');
	}

	/** The folder a doc's relative links start from; $doc_key is one resolve_path() accepts. */
	public static function link_dir(string $doc_key, string $docs_dir): string {
		$segments = explode('/', $doc_key);
		return $segments[0] === 'plugin' && isset($segments[1])
			? PathHelper::getIncludePath('plugins/' . $segments[1] . '/docs')
			: $docs_dir;
	}

	/**
	 * Validate and load a doc file by its slug. Returns
	 * ['content' => string, 'title' => string, 'description' => string, 'error' => string].
	 */
	public static function load_doc($doc_key, $docs_dir) {
		$resolved = self::resolve_path($doc_key, $docs_dir);
		if ($resolved['error'] !== '') {
			return array('content' => '', 'title' => '', 'description' => '', 'error' => $resolved['error']);
		}

		$filepath = $resolved['path'];
		$basename = pathinfo($filepath, PATHINFO_FILENAME);

		return array(
			'content' => file_get_contents($filepath),
			'title' => self::extract_title($filepath, $basename),
			'description' => self::extract_description($filepath),
			'error' => '',
		);
	}

	/**
	 * Overwrite an existing doc with new content. Returns '' on success, or a
	 * sentence saying why nothing was written.
	 *
	 * Only files that already exist are written: a key naming nothing resolves
	 * to an error, so this never creates a file and never needs write access to
	 * the directory itself.
	 *
	 * $expected_hash is sha1() of the content the editor was opened on. When it
	 * no longer matches what is on disk, the file changed underneath the editor
	 * -- a shell edit, a git checkout, a second tab -- and the save is refused
	 * rather than silently discarding that change. Pass '' to skip the check.
	 */
	public static function save_doc($doc_key, $docs_dir, $content, $expected_hash = '') {
		$resolved = self::resolve_path($doc_key, $docs_dir);
		if ($resolved['error'] !== '') {
			return $resolved['error'];
		}

		$filepath = $resolved['path'];

		if (!is_writable($filepath)) {
			return 'This file is not writable by the web server, so nothing was saved.';
		}

		if (trim((string)$content) === '') {
			return 'Refusing to save an empty document.';
		}

		if ($expected_hash !== '' && sha1((string)file_get_contents($filepath)) !== $expected_hash) {
			return 'This file changed on disk after you opened it, so nothing was saved. Your text is still below; open the file again to see the version that is there now.';
		}

		// A textarea posts CRLF; the docs are LF files under git, and without
		// this every save would rewrite every line of the file.
		$content = str_replace("\r\n", "\n", (string)$content);
		$content = rtrim($content, "\n") . "\n";

		if (file_put_contents($filepath, $content, LOCK_EX) === false) {
			return 'Could not write the file.';
		}

		return '';
	}

	/**
	 * Render the auto-generated landing HTML when no index.md exists.
	 * Emits semantic vanilla markup (no row/col/card Bootstrap classes).
	 * $base_url should be '/admin/admin_help' or '/documentation' etc.
	 */
	public static function render_landing($doc_tree, $base_url) {
		$html = '<h1>Documentation</h1>';
		$html .= '<p>Browse the available documentation below, or pick a topic from the sidebar.</p>';

		if (!empty($doc_tree['_top'])) {
			$html .= self::render_landing_group($doc_tree['_top'], $base_url);
		}

		foreach ($doc_tree as $group => $docs) {
			if ($group === '_top') continue;

			$display_label = preg_replace('/^plugin\//', '', $group);
			$group_title = ucwords(str_replace(array('_', '-'), array(' ', ' '), $display_label));
			$html .= '<h2 class="docs-landing-group">' . htmlspecialchars($group_title) . '</h2>';
			$html .= self::render_landing_group($docs, $base_url);
		}

		return $html;
	}

	private static function render_landing_group($docs, $base_url) {
		$html = '<ul class="docs-landing-grid">';
		foreach ($docs as $doc) {
			$href = htmlspecialchars(self::address($base_url, $doc['key']));
			$html .= '<li class="docs-landing-item">';
			$html .= '<h3 class="docs-landing-title"><a href="' . $href . '">' . htmlspecialchars($doc['title']) . '</a></h3>';
			if (!empty($doc['description'])) {
				$html .= '<p class="docs-landing-desc">' . htmlspecialchars($doc['description']) . '</p>';
			}
			$html .= '</li>';
		}
		$html .= '</ul>';
		return $html;
	}

	/**
	 * Render the full sidebar + content viewer markup. Shared between the
	 * admin help page and the public documentation page; they only differ
	 * in the surrounding page chrome and the $base_url.
	 */
	public static function render_viewer($doc_tree, $selected_doc, $rendered_html, $error, $base_url, $edit_url = '') {
		$base = htmlspecialchars($base_url);
		$out = '<div class="docs-layout">';

		$out .= '<aside class="docs-sidebar"><nav aria-label="Documentation navigation">';
		$out .= '<a class="' . (empty($selected_doc) ? 'active' : '') . '" href="' . $base . '">Overview</a>';

		if (!empty($doc_tree['_top'])) {
			$out .= '<div class="docs-group-label">Documentation</div>';
			foreach ($doc_tree['_top'] as $doc) {
				$out .= self::render_sidebar_link($doc, $selected_doc, $base_url);
			}
		}

		foreach ($doc_tree as $group => $docs) {
			if ($group === '_top') continue;
			$display_label = preg_replace('/^plugin\//', '', $group);
			$group_title = ucwords(str_replace(array('_', '-'), array(' ', ' '), $display_label));
			$out .= '<div class="docs-group-label">' . htmlspecialchars($group_title) . '</div>';
			foreach ($docs as $doc) {
				$out .= self::render_sidebar_link($doc, $selected_doc, $base_url);
			}
		}

		$out .= '</nav></aside>';

		$out .= '<main class="docs-content markdown-content">';
		if (!empty($error)) {
			$out .= '<div class="docs-error">' . htmlspecialchars($error) . '</div>';
		} else {
			if (!empty($edit_url)) {
				$out .= '<div class="docs-edit-bar"><a class="btn btn-sm btn-outline-secondary" href="'
					. htmlspecialchars($edit_url) . '">Edit this page</a></div>';
			}
			$out .= $rendered_html;
		}
		$out .= '</main>';

		$out .= '</div>';
		return $out;
	}

	private static function render_sidebar_link($doc, $selected_doc, $base_url) {
		$active = ($selected_doc === $doc['key']) ? ' class="active"' : '';
		return '<a' . $active . ' href="' . htmlspecialchars(self::address($base_url, $doc['key'])) . '">' . htmlspecialchars($doc['title']) . '</a>';
	}

	/**
	 * CSS for the shared layout (sidebar + content + landing grid). Returned
	 * as a string so both viewers can drop it inside a <style> tag.
	 */
	public static function get_layout_css() {
		return '
			.docs-layout { display: grid; grid-template-columns: 240px 1fr; gap: 1.5rem; align-items: start; }
			.docs-sidebar { position: sticky; top: 1rem; max-height: calc(100vh - 2rem); overflow-y: auto; padding: 0.5rem; border: 1px solid #e5e5e5; border-radius: 6px; background: #fafafa; }
			.docs-sidebar nav { display: flex; flex-direction: column; }
			.docs-sidebar a { display: block; padding: 0.35rem 0.6rem; font-size: 0.9rem; color: #444; text-decoration: none; border-radius: 4px; }
			.docs-sidebar a:hover { background: #eee; color: #000; }
			.docs-sidebar a.active { background: #e8f0fe; color: #1a73e8; font-weight: 600; }
			.docs-sidebar .docs-group-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #888; padding: 0.75rem 0.6rem 0.25rem; }
			.docs-sidebar .docs-group-label:first-child { padding-top: 0.25rem; }
			.docs-content { min-width: 0; padding: 1rem 1.5rem; border: 1px solid #e5e5e5; border-radius: 6px; background: #fff; }
			.docs-landing-grid { list-style: none; padding: 0; margin: 1rem 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 1rem; }
			.docs-landing-item { padding: 1rem; border: 1px solid #e5e5e5; border-radius: 6px; background: #fff; }
			.docs-landing-title { margin: 0 0 0.5rem; font-size: 1.05rem; }
			.docs-landing-title a { color: #1a73e8; text-decoration: none; }
			.docs-landing-title a:hover { text-decoration: underline; }
			.docs-landing-desc { margin: 0; font-size: 0.875rem; color: #555; }
			.docs-landing-group { margin-top: 2rem; padding-bottom: 0.3em; border-bottom: 1px solid #eee; }
			.docs-edit-bar { display: flex; justify-content: flex-end; margin-bottom: 0.5rem; }
			.docs-error { padding: 1rem; border: 1px solid #f5c2c7; background: #f8d7da; color: #842029; border-radius: 4px; }
			@media (max-width: 900px) {
				.docs-layout { grid-template-columns: 1fr; }
				.docs-sidebar { position: static; max-height: none; }
			}
		';
	}
}
?>
