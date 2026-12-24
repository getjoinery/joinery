<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class SeoPageMetadataException extends SystemBaseException {}

class SeoPageMetadata extends SystemBase {
	public static $prefix = 'spm';
	public static $tablename = 'spm_seo_page_metadata';
	public static $access_class = 'content';
	public static $pkey_column = 'spm_seo_page_metadata_id';

	public static $ai_readable    = true;
	public static $ai_owner_field = false; // no owner, and no public-row rule: not open to a member
	public static $ai_description = 'SEO and social-card overrides keyed by canonical request path.';

	public static $field_specifications = array(
		'spm_seo_page_metadata_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'spm_path'                 => array('type'=>'varchar(255)', 'is_nullable'=>false, 'unique'=>true),
		'spm_entity_type'          => array('type'=>'varchar(50)', 'is_nullable'=>true),
		'spm_entity_id'            => array('type'=>'int4', 'is_nullable'=>true),
		'spm_title'                => array('type'=>'varchar(255)', 'is_nullable'=>true),
		'spm_meta_description'     => array('type'=>'text', 'is_nullable'=>true),
		'spm_og_title'             => array('type'=>'varchar(255)', 'is_nullable'=>true),
		'spm_og_description'       => array('type'=>'text', 'is_nullable'=>true),
		'spm_preview_image_url'    => array('type'=>'varchar(500)', 'is_nullable'=>true),
		'spm_og_type'              => array('type'=>'varchar(50)', 'is_nullable'=>true),
		'spm_noindex'              => array('type'=>'bool', 'default'=>false),
		'spm_create_time'          => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'spm_update_time'          => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'spm_delete_time'          => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	const TITLE_FORMAT = '{title} | {site_name}';

	// Which entity types have public, indexable pages (used by the sitemap,
	// public-path enumeration, and the admin SEO pages): core's own, registered
	// below, and those each active plugin declares in its plugin.json under
	// contracts.seo_entity (PluginContracts). A type carries the model class +
	// Multi class, the URL namespace, the admin edit-URL prefix (id appended),
	// and the Open Graph type.
	private static $entity_classes = array();

	/**
	 * Register a public entity type in code: core's own types, and a test's
	 * stand-in. A plugin declares its types in plugin.json and never calls
	 * this. Idempotent (last-wins by type).
	 *
	 * @param string $namespace      the first segment the pages sit under ('video' for /video/{link}), or for a
	 *                               plugin area {area:PLUGIN.LABEL} (optionally /sub after it), which follows the
	 *                               word the site gave the area
	 * @param string $admin_edit_url id-append prefix, e.g. '/admin/admin_video_edit?vid_video_id='
	 * @param string $og_type        Open Graph type for the entity's pages
	 */
	public static function register_entity_class(string $type, string $class, string $multi, string $namespace, string $admin_edit_url, string $og_type = 'website'): void {
		// A caller written for the seven-argument form (a file path after the
		// Multi class) would be accepted with every later fact shifted by one.
		if (func_num_args() > 6 || substr($namespace, -4) === '.php') {
			throw new LogicException("SeoPageMetadata::register_entity_class('{$type}'): a plugin declares its SEO types in plugin.json "
				. "under contracts.seo_entity and does not call this; remove the call and add the entry (docs/seo_metadata.md).");
		}
		self::$entity_classes[$type] = array(
			'class'         => $class,
			'multi'         => $multi,
			'namespace'     => $namespace,
			'admin_edit_url'=> $admin_edit_url,
			'og_type'       => $og_type,
		);
	}

	/**
	 * The address an entity type's pages sit under: '/' . namespace, or for a
	 * plugin area token ({area:PLUGIN.LABEL}, optionally followed by /sub) the
	 * area's current address, so the pages follow the word the site gave the
	 * area. Null while the token's plugin is off.
	 */
	private static function namespace_path(array $info): ?string {
		$namespace = (string)$info['namespace'];
		if (strpos($namespace, '{area:') === 0) {
			$path = PluginAreas::resolveLink($namespace);
			return $path === null ? null : rtrim($path, '/');
		}
		return '/' . trim($namespace, '/');
	}

	/**
	 * All entity types, keyed by type: those registered in code, then those
	 * the active plugins declare (plugin.json contracts.seo_entity). Read from
	 * manifests, so the answer is the same in a web request, a scheduled task
	 * and on the command line. A type registered in code keeps its name.
	 */
	public static function entity_classes(): array {
		$types = self::$entity_classes;
		foreach (PluginContracts::entries('seo_entity') as $entry) {
			if (isset($types[$entry['type']])) {
				continue;
			}
			$types[$entry['type']] = array(
				'class'          => $entry['class'],
				'multi'          => $entry['multi'],
				'namespace'      => $entry['namespace'],
				'admin_edit_url' => $entry['admin_edit_url'],
				'og_type'        => $entry['og_type'] ?? 'website',
			);
		}
		return $types;
	}

	/** Register the core-owned public entity types. */
	public static function register_core_entity_classes(): void {
		self::register_entity_class('video', 'Video', 'MultiVideo', 'video', '/admin/admin_video_edit?vid_video_id=', 'article');
	}

	private static $per_request_lookup_cache = array();

	function save($debug = false) {
		if ($this->key) {
			$this->set('spm_update_time', 'now()');
		}
		if ($this->get('spm_path') !== null) {
			$this->set('spm_path', self::canonicalize_path($this->get('spm_path')));
		}
		parent::save($debug);
	}

	/** The page at spm_path shows these fields in its head, so no kept copy of it stays. */
	public function drop_kept_pages(): void {
		$path = (string)$this->get('spm_path');
		if ($path !== '') {
			StaticPageCache::invalidatePath($path);
		}
	}

	public static function canonicalize_path($path) {
		if ($path === null || $path === '') {
			return '/';
		}
		$decoded = rawurldecode($path);
		if ($decoded === '/') {
			return '/';
		}
		$decoded = rtrim($decoded, '/');
		if ($decoded === '') {
			return '/';
		}
		return strtolower($decoded);
	}

	public static function absolutize_url($url, $site_url = null) {
		if (!$url) {
			return $url;
		}
		if (preg_match('#^https?://#i', $url) || strpos($url, '//') === 0 || strpos($url, 'data:') === 0) {
			return $url;
		}
		if ($site_url === null) {
			$settings = Globalvars::get_instance();
			$webDir = $settings->get_setting('webDir');
			$site_url = 'https://' . $webDir;
		}
		if (strpos($url, '/') !== 0) {
			$url = '/' . $url;
		}
		return rtrim($site_url, '/') . $url;
	}

	public static function find_for_path($path) {
		$canonical = self::canonicalize_path($path);
		if (array_key_exists($canonical, self::$per_request_lookup_cache)) {
			return self::$per_request_lookup_cache[$canonical];
		}

		try {
			$multi = new MultiSeoPageMetadata(array('path' => $canonical, 'deleted' => false), array(), 1);
			$multi->load();
			$row = null;
			foreach ($multi as $r) {
				$row = $r;
				break;
			}
			self::$per_request_lookup_cache[$canonical] = $row;
			return $row;
		} catch (\Throwable $e) {
			self::$per_request_lookup_cache[$canonical] = null;
			return null;
		}
	}

	public static function lazy_auto_create($path, $options = array()) {
		$canonical = self::canonicalize_path($path);

		if (!self::is_eligible_for_lazy_create($canonical, $options)) {
			return false;
		}

		try {
			$dblink = DbConnector::get_instance()->get_db_link();
			$sql = "INSERT INTO spm_seo_page_metadata (spm_path, spm_create_time)
			        VALUES (?, now())
			        ON CONFLICT (spm_path) WHERE spm_delete_time IS NULL DO NOTHING";
			$q = $dblink->prepare($sql);
			// Observation: a page that exists is recorded on the view that
			// found it, so the SEO pages list knows it. The server's own write.
			SystemBase::server_initiated_write(function () use ($q, $canonical) { $q->execute(array($canonical)); });
			self::$per_request_lookup_cache[$canonical] = null;
			return true;
		} catch (\Throwable $e) {
			return false;
		}
	}

	private static function is_eligible_for_lazy_create($canonical, $options) {
		if (!isset($options['is_valid_page']) || $options['is_valid_page'] === false) {
			return false;
		}
		if (strpos($canonical, '/admin') === 0 || strpos($canonical, '/ajax') === 0
			|| strpos($canonical, '/utils') === 0 || strpos($canonical, '/api') === 0) {
			return false;
		}
		if (self::is_entity_path($canonical)) {
			return false;
		}
		return true;
	}

	public static function is_entity_path($canonical) {
		foreach (self::entity_classes() as $info) {
			$base = self::namespace_path($info);
			if ($base === null) continue;
			$ns = $base . '/';
			if (strpos($canonical, $ns) === 0) {
				return true;
			}
		}
		return false;
	}

	// --- Inference (Layer 2e) ---

	public static function infer_for_request($path, $options = array()) {
		return array(
			'title'            => self::infer_title($path, $options),
			'meta_description' => self::infer_description($path, $options),
			'preview_image'    => self::infer_preview_image($path, $options),
			'og_type'          => self::infer_og_type($path, $options),
		);
	}

	public static function infer_title($path, $options = array()) {
		if (!empty($options['title'])) {
			return null;
		}
		$canonical = self::canonicalize_path($path);
		if ($canonical === '/') {
			return null;
		}

		$segments = array_values(array_filter(explode('/', $canonical), 'strlen'));
		if (empty($segments)) {
			return null;
		}

		$last = end($segments);
		$humanized = self::humanize_segment($last);

		if (count($segments) > 1) {
			$plugin_segment = $segments[0];
			$plugin_display = self::get_plugin_display_name($plugin_segment);
			if ($plugin_display !== null && strtolower($plugin_display) !== strtolower($humanized)) {
				return $humanized . ' — ' . $plugin_display;
			}
		}

		return $humanized;
	}

	public static function humanize_segment($segment) {
		$replaced = str_replace(array('-', '_'), ' ', $segment);
		$words = preg_split('/\s+/', trim($replaced));
		$acronyms = array('api'=>'API', 'faq'=>'FAQ', 'seo'=>'SEO', 'url'=>'URL',
			'rss'=>'RSS', 'json'=>'JSON', 'sql'=>'SQL', 'css'=>'CSS', 'html'=>'HTML',
			'js'=>'JS', 'ui'=>'UI', 'ux'=>'UX', 'pdf'=>'PDF', 'dns'=>'DNS');
		$out = array();
		foreach ($words as $w) {
			$lower = strtolower($w);
			if (isset($acronyms[$lower])) {
				$out[] = $acronyms[$lower];
			} else {
				$out[] = ucfirst($lower);
			}
		}
		return implode(' ', $out);
	}

	private static function get_plugin_display_name($segment) {
		static $cache = null;
		if ($cache === null) {
			$cache = array();
			$plugins_dir = PathHelper::getIncludePath('plugins');
			if (is_dir($plugins_dir)) {
				foreach (scandir($plugins_dir) as $entry) {
					if ($entry === '.' || $entry === '..') continue;
					$manifest = $plugins_dir . '/' . $entry . '/plugin.json';
					if (file_exists($manifest)) {
						$raw = file_get_contents($manifest);
						$data = json_decode($raw, true);
						if (is_array($data) && !empty($data['display_name'])) {
							$cache[strtolower($entry)] = $data['display_name'];
						}
					}
				}
			}
		}
		$key = strtolower($segment);
		return $cache[$key] ?? null;
	}

	public static function apply_title_format($title, $site_name) {
		if (!$title) {
			return $site_name;
		}
		if (!$site_name) {
			return $title;
		}
		if (strcasecmp(trim($title), trim($site_name)) === 0) {
			return $title;
		}
		return str_replace(array('{title}', '{site_name}'), array($title, $site_name), self::TITLE_FORMAT);
	}

	public static function infer_description($path, $options = array()) {
		if (!empty($options['meta_description'])) {
			return null;
		}
		if (!empty($options['entity_body_html'])) {
			return self::summarize_html($options['entity_body_html'], 160);
		}
		if (!empty($options['entity_body_untrusted_html'])) {
			return self::summarize_untrusted_html($options['entity_body_untrusted_html'], 160);
		}
		return null;
	}

	/** Elements a reader never sees as text, or that are not what the page is about. */
	const HIDDEN_ELEMENTS = array('style', 'script', 'noscript', 'template', 'form', 'head', 'title');

	/** Elements whose edges separate words ("Valencia, Spain" / "Phone" is not "SpainPhone"). */
	const BLOCK_ELEMENTS = array('br', 'p', 'div', 'li', 'ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'tr', 'td', 'th',
		'section', 'article', 'blockquote', 'header', 'footer', 'table', 'figure', 'figcaption', 'dd', 'dt', 'hr', 'pre', 'main', 'aside', 'nav');

	/**
	 * Content HTML parsed the way a browser reads it, with what a reader never
	 * sees as text removed: style and script blocks (a pasted embed carries
	 * both), templates, comments, and forms (a pasted sign-up form's labels and
	 * vendor badge are not what the page is about). A parser, not tag
	 * stripping: an editor can leave a broken attribute (stray quotes in a
	 * pasted style) that a browser shrugs off and strip_tags() reads as the
	 * rest of the page being inside one tag. Null when there is nothing.
	 */
	public static function visible_dom($html): ?DOMElement {
		$html = (string)$html;
		if (trim($html) === '') return null;
		$doc = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		$body = $doc->getElementsByTagName('body')->item(0);
		if (!$body) return null;
		$xpath = new DOMXPath($doc);
		$drop = array();
		foreach ($xpath->query('.//comment()', $body) as $node) $drop[] = $node;
		foreach (self::HIDDEN_ELEMENTS as $tag) {
			foreach ($body->getElementsByTagName($tag) as $node) $drop[] = $node;
		}
		foreach ($drop as $node) {
			if ($node->parentNode) $node->parentNode->removeChild($node);
		}
		return $body;
	}

	/** The visible text under $node, with a space at each block edge. */
	private static function visible_text(DOMNode $node): string {
		if ($node instanceof DOMText) return $node->nodeValue;
		$text = '';
		foreach ($node->childNodes as $child) $text .= self::visible_text($child);
		if ($node instanceof DOMElement && in_array(strtolower($node->tagName), self::BLOCK_ELEMENTS, true)) {
			$text = ' ' . $text . ' ';
		}
		return $text;
	}

	public static function summarize_html($html, $max_length = 160) {
		if (!$html) return null;
		$body = self::visible_dom($html);
		if (!$body) return null;
		return self::clip_summary(self::visible_text($body), $max_length);
	}

	/**
	 * The same summary for HTML someone other than the site's own staff wrote
	 * (a member's forum post): tags stripped as text, never handed to the HTML
	 * parser, which is a C library kept away from strangers' bytes
	 * (tests/security/parser_surfaces_test.php). No image is inferred from it.
	 */
	public static function summarize_untrusted_html($html, $max_length = 160) {
		$html = (string)$html;
		if (trim($html) === '') return null;
		$html = preg_replace('#<(style|script|noscript|template)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? $html;
		$html = preg_replace('#<(?:' . implode('|', self::BLOCK_ELEMENTS) . ')\b#i', ' $0', $html) ?? $html;
		return self::clip_summary(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $max_length);
	}

	/** $text as one line of at most $max_length characters, cut at a word; null when empty. */
	private static function clip_summary($text, $max_length) {
		$text = preg_replace('/\s+/u', ' ', (string)$text) ?? '';
		$text = trim($text);
		if ($text === '') return null;
		if (mb_strlen($text, 'UTF-8') <= $max_length) {
			return $text;
		}
		$truncated = mb_substr($text, 0, $max_length, 'UTF-8');
		$last_space = mb_strrpos($truncated, ' ', 0, 'UTF-8');
		if ($last_space !== false && $last_space > ($max_length / 2)) {
			$truncated = mb_substr($truncated, 0, $last_space, 'UTF-8');
		}
		return rtrim($truncated, " \t\n\r\0\x0B.,;:-") . '…';
	}

	public static function infer_preview_image($path, $options = array()) {
		if (!empty($options['preview_image_url'])) {
			return null;
		}
		if (!empty($options['entity_body_html'])) {
			$body = self::visible_dom($options['entity_body_html']);
			$img = $body ? $body->getElementsByTagName('img')->item(0) : null;
			$src = $img ? trim($img->getAttribute('src')) : '';
			if ($src !== '') {
				if (strpos($src, 'data:') === 0) return null;
				$lower = strtolower($src);
				if (strpos($lower, 'pixel') !== false || strpos($lower, 'tracking') !== false
					|| strpos($lower, '1x1') !== false || strpos($lower, '=1&') !== false
					|| substr($lower, -3) === '=1') {
					return null;
				}
				return $src;
			}
		}
		return null;
	}

	public static function infer_og_type($path, $options = array()) {
		if (!empty($options['og_type'])) {
			return null;
		}
		$type = $options['entity_type'] ?? null;
		if (!$type) return 'website';
		$info = self::entity_classes()[$type] ?? null;
		return $info['og_type'] ?? 'website';
	}

	// --- Enumeration (Layer 2c + sitemap shared source) ---

	public static function enumerate_public_paths() {
		$records = array();

		foreach (self::enumerate_static_paths() as $rec) {
			$records[] = $rec;
		}

		foreach (self::entity_classes() as $type_key => $info) {
			foreach (self::enumerate_entity_records($type_key, $info) as $rec) {
				$records[] = $rec;
			}
		}

		return $records;
	}

	/**
	 * Whether a path is the page '/' shows a visitor (alternate_homepage set to
	 * a plugin's page, such as /page/home). That page's address is '/': its own
	 * path names '/' as the original, and the sitemap leaves it out. A homepage
	 * that is the welcome page, or that forwards, has no such second address.
	 */
	public static function is_homepage_copy(string $path): bool {
		$address = (string)Globalvars::get_instance()->get_setting('alternate_homepage');
		$homepage = self::canonicalize_path((string)parse_url($address, PHP_URL_PATH));
		if ($homepage === '/' || self::canonicalize_path($path) !== $homepage) {
			return false;
		}
		return RouteHelper::homepageAnswer($address)['route'] !== null;
	}

	/**
	 * The records whose address this site answers with a page. An address on
	 * the URL redirects list (Url) sends the visitor elsewhere before any page
	 * is looked for (RouteHelper::checkUrlRedirects()), and '/' does while the
	 * homepage setting names an address it forwards to, such as /login
	 * (RouteHelper::homepageAnswer()). A sitemap naming either lists a page the
	 * site does not have.
	 *
	 * @param array $records rows of enumerate_public_paths()
	 * @return array the rows left, renumbered
	 */
	public static function without_redirected(array $records): array {
		$settings = Globalvars::get_instance();
		$redirected = array();
		if (RouteHelper::homepageAnswer((string)$settings->get_setting('alternate_homepage'))['forward'] !== null) {
			$redirected['/'] = true;
		}
		if ($settings->get_setting('urls_active')) {
			foreach (new MultiUrl(array('deleted' => false)) as $url) {
				$redirected['/' . $url->get('url_incoming')] = true;
			}
		}
		return array_values(array_filter($records, function ($rec) use ($redirected) {
			return !isset($redirected[$rec['path']]);
		}));
	}

	/**
	 * What /robots.txt answers: the operator's text, then the sitemap's address,
	 * which is how a search engine finds a sitemap nobody submitted. Nothing is
	 * added to a text that names a sitemap itself, or that keeps every crawler
	 * out of the whole site.
	 */
	public static function robots_txt(string $text, string $sitemap_url): string {
		$agents = array();
		$in_rules = false;
		foreach (preg_split('/\R/', $text) as $line) {
			if (!preg_match('/^\s*([a-z-]+)\s*:\s*([^#]*)/i', $line, $m)) continue;
			$field = strtolower($m[1]);
			$value = trim($m[2]);
			if ($field === 'sitemap') {
				return $text;
			}
			if ($field === 'user-agent') {
				// Agents named one after another share the rules that follow.
				if ($in_rules) $agents = array();
				$in_rules = false;
				$agents[] = $value;
			} elseif ($field === 'allow' || $field === 'disallow') {
				$in_rules = true;
				if ($field === 'disallow' && in_array($value, array('/', '/*'), true) && in_array('*', $agents, true)) {
					return $text;
				}
			}
		}
		return ltrim(rtrim($text) . "\n\nSitemap: " . $sitemap_url . "\n");
	}

	/**
	 * Core's public, indexable pages. A view file is not a public page: most
	 * of core's are sign-in steps, callbacks, endpoints or member pages, which
	 * are wrong, private or broken as a bare URL, so only these are listed.
	 * A theme's view of one of them (its own index or blog) is the same page.
	 */
	const CORE_PUBLIC_PATHS = array('/', '/site-directory', '/documentation', '/license');

	private static function enumerate_static_paths() {
		$records = array();
		$seen = array();
		$declared = array_merge(self::CORE_PUBLIC_PATHS, self::theme_public_paths(), self::plugin_public_paths());
		foreach ($declared as $path) {
			$canonical = self::canonicalize_path($path);
			if (isset($seen[$canonical])) continue;
			$seen[$canonical] = true;
			$records[] = array(
				'path'        => $canonical,
				'entity_type' => null,
				'entity_id'   => null,
				'modify_time' => null,
			);
		}
		return $records;
	}

	/**
	 * One publicPaths entry: a path, or {"path": "/x", "setting": "name"} for a
	 * page that exists only while that setting is on ("1"). "lists": "event"
	 * names the entity type a list page shows: with none a visitor may see, the
	 * page is empty and is left out. Returns the path, false for a page left out,
	 * or the entry itself when it is neither shape (is_declarable_path() then
	 * refuses it with a log line).
	 *
	 * @return mixed
	 */
	private static function public_path_entry($entry) {
		if (!is_array($entry)) {
			return $entry;
		}
		$path = $entry['path'] ?? null;
		$setting = $entry['setting'] ?? null;
		if (is_string($setting) && $setting !== ''
			&& (string)Globalvars::get_instance()->get_setting($setting, true, true) !== '1') {
			return false;
		}
		$lists = $entry['lists'] ?? null;
		if (is_string($lists) && $lists !== '') {
			$info = self::entity_classes()[$lists] ?? null;
			if ($info === null || !self::enumerate_entity_records($lists, $info)) {
				return false;
			}
		}
		return $path;
	}

	/** Whether a declared public path is a same-site path. */
	private static function is_declarable_path($path): bool {
		return is_string($path) && preg_match('#^/[A-Za-z0-9/_\-.]*$#', $path) && strpos($path, '//') === false;
	}

	/**
	 * The public pages of its own the active theme declares in theme.json
	 * ("publicPaths": ["/pricing"]), as a plugin does in plugin.json.
	 *
	 * @return string[]
	 */
	public static function theme_public_paths(): array {
		$paths = array();
		$theme = (string)Globalvars::get_instance()->get_setting('theme_template', false, true);
		if ($theme === '' || !class_exists('ThemeHelper')) {
			return $paths;
		}
		foreach ((array)ThemeHelper::config('publicPaths', array(), $theme) as $entry) {
			$path = self::public_path_entry($entry);
			if ($path === false) continue;
			if (!self::is_declarable_path($path)) {
				error_log("SeoPageMetadata: theme '{$theme}' declares publicPaths entry that is not a same-site path; ignored.");
				continue;
			}
			$paths[] = $path;
		}
		return $paths;
	}

	/**
	 * The public, indexable paths active plugins declare in plugin.json:
	 *
	 *     "publicPaths": ["/forum"]
	 *
	 * Each must be a same-site path; anything else is ignored with a log line.
	 *
	 * @return string[]
	 */
	public static function plugin_public_paths(): array {
		$paths = array();
		if (!class_exists('PluginHelper')) {
			return $paths;
		}
		try {
			$plugins = PluginHelper::getActivePlugins();
		} catch (\Throwable $e) {
			error_log('SeoPageMetadata: active plugins unavailable: ' . $e->getMessage());
			return $paths;
		}
		foreach ($plugins as $name => $plugin) {
			foreach ((array)$plugin->get('publicPaths', array()) as $entry) {
				$path = self::public_path_entry($entry);
				if ($path === false) continue;
				// "{area:LABEL}/rest": the area's current word (specs/plugin_page_addresses.md §2.7).
				if (is_string($path)) {
					$path = PluginAreas::resolveLink(PluginAreas::expandToken((string)$name, $path));
					if ($path === null) continue;
				}
				if (!self::is_declarable_path($path)) {
					error_log("SeoPageMetadata: plugin '{$name}' declares publicPaths entry that is not a same-site path; ignored.");
					continue;
				}
				$paths[] = $path;
			}
		}
		return $paths;
	}

	private static function enumerate_entity_records($type_key, $info) {
		$records = array();
		$class = $info['class'];
		$multi_class = $info['multi'];
		if (!class_exists($class) || !class_exists($multi_class)) {
			return $records;
		}
		$base = self::namespace_path($info);
		if ($base === null) {
			return $records;
		}

		// Each entity lists the rows a visitor may see, by the same rule its
		// page applies before showing one: a model with that rule supplies
		// seo_public_records() (usually one call to public_link_records()).
		// One without lists every live row with a link.
		try {
			$rows = method_exists($class, 'seo_public_records')
				? $class::seo_public_records()
				: self::public_link_records($class);
			foreach ($rows as $row) {
				$link = trim((string)($row['link'] ?? ''), '/');
				if ($link === '') continue;
				$records[] = array(
					'path'        => self::canonicalize_path($base . '/' . $link),
					'entity_type' => $type_key,
					'entity_id'   => (int)$row['id'],
					'modify_time' => $row['modify_time'] ?? null,
				);
			}
		} catch (\Throwable $e) {
			error_log('SeoPageMetadata public records failed for ' . $type_key . ': ' . $e->getMessage());
		}
		return $records;
	}

	/**
	 * A model's live rows with a link that a visitor may see, in the shape
	 * seo_public_records() returns: [['id' =>, 'link' =>, 'modify_time' =>], …].
	 *
	 * @param string   $class        the model class
	 * @param string   $public_where a condition on the row's own columns, written
	 *                               in the model (never from input); '' for every live row
	 * @param string[] $settings     feature switches that must all be on, as the
	 *                               page's route and logic check them
	 */
	public static function public_link_records(string $class, string $public_where = '', array $settings = array()): array {
		$globals = Globalvars::get_instance();
		foreach ($settings as $setting) {
			if (!$globals->get_setting($setting, true, true)) {
				return array();
			}
		}

		$prefix = $class::$prefix;
		$pkey = $class::$pkey_column;
		$specs = $class::$field_specifications;
		$link_col = $prefix . '_link';
		if (!isset($specs[$link_col])) {
			return array();
		}
		$modify_col = null;
		foreach (array($prefix . '_modify_time', $prefix . '_published_time', $prefix . '_create_time') as $candidate) {
			if (isset($specs[$candidate])) {
				$modify_col = $candidate;
				break;
			}
		}

		$sql = 'SELECT ' . $pkey . ' AS id, ' . $link_col . ' AS link'
			. ($modify_col ? ', ' . $modify_col . ' AS modify_time' : '')
			. ' FROM ' . $class::$tablename
			. ' WHERE ' . $prefix . "_delete_time IS NULL AND COALESCE(TRIM(" . $link_col . "), '') <> ''"
			. ($public_where !== '' ? ' AND (' . $public_where . ')' : '');
		$q = DbConnector::GetPreparedStatement($sql);
		$q->execute();
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$out[] = array(
				'id'          => (int)$row['id'],
				'link'        => trim((string)$row['link']),
				'modify_time' => $row['modify_time'] ?? null,
			);
		}
		return $out;
	}

	public static function sync_inventory() {
		$result = array(
			'inserted_static'  => 0,
			'inserted_entity'  => 0,
			'adopted_entity'   => 0,
			'restored_entity'  => 0,
			'updated_path'     => 0,
			'soft_deleted'     => 0,
			'errors'           => array(),
		);

		$dblink = DbConnector::get_instance()->get_db_link();
		$records = self::enumerate_public_paths();

		$entity_ids_seen = array();
		foreach (self::entity_classes() as $type_key => $_info) {
			$entity_ids_seen[$type_key] = array();
		}

		foreach ($records as $rec) {
			try {
				if ($rec['entity_type'] !== null) {
					$entity_ids_seen[$rec['entity_type']][] = (int)$rec['entity_id'];

					$sql = "SELECT spm_seo_page_metadata_id, spm_path
					        FROM spm_seo_page_metadata
					        WHERE spm_entity_type = ? AND spm_entity_id = ? AND spm_delete_time IS NULL";
					$q = $dblink->prepare($sql);
					$q->execute(array($rec['entity_type'], $rec['entity_id']));
					$existing = $q->fetch(PDO::FETCH_ASSOC);

					if ($existing) {
						if ($existing['spm_path'] !== $rec['path']) {
							// An untyped row made lazily at the new path would block the
							// move for good (one live row per path); the entity's row,
							// which carries its SEO copy, takes the path.
							$clear = $dblink->prepare("UPDATE spm_seo_page_metadata SET spm_delete_time = now()
								WHERE spm_path = ? AND spm_delete_time IS NULL AND spm_entity_type IS NULL");
							$clear->execute(array($rec['path']));
							$upd = $dblink->prepare("UPDATE spm_seo_page_metadata
								SET spm_path = ?, spm_update_time = now()
								WHERE spm_seo_page_metadata_id = ?");
							$upd->execute(array($rec['path'], $existing['spm_seo_page_metadata_id']));
							$result['updated_path']++;
						}
					} elseif (self::restore_entity_row($dblink, $rec)) {
						// The entity dropped off the public list once (a page
						// unpublished, a feature switched off) and is back: its
						// own row, with the SEO copy the operator wrote, returns.
						$result['restored_entity']++;
					} else {
						$ins = $dblink->prepare("INSERT INTO spm_seo_page_metadata
							(spm_path, spm_entity_type, spm_entity_id, spm_create_time)
							VALUES (?, ?, ?, now())
							ON CONFLICT (spm_path) WHERE spm_delete_time IS NULL DO NOTHING");
						$ins->execute(array($rec['path'], $rec['entity_type'], $rec['entity_id']));
						if ($ins->rowCount() > 0) {
							$result['inserted_entity']++;
						} else {
							// The path already has a row with no entity: one made lazily by a
							// pageview before this entity type was registered. Adopt it, so
							// its SEO copy follows the entity and retirement can reach it.
							$adopt = $dblink->prepare("UPDATE spm_seo_page_metadata
								SET spm_entity_type = ?, spm_entity_id = ?, spm_update_time = now()
								WHERE spm_path = ? AND spm_delete_time IS NULL AND spm_entity_type IS NULL");
							$adopt->execute(array($rec['entity_type'], $rec['entity_id'], $rec['path']));
							if ($adopt->rowCount() > 0) {
								$result['adopted_entity']++;
							}
						}
					}
				} else {
					$ins = $dblink->prepare("INSERT INTO spm_seo_page_metadata
						(spm_path, spm_create_time)
						VALUES (?, now())
						ON CONFLICT (spm_path) WHERE spm_delete_time IS NULL DO NOTHING");
					$ins->execute(array($rec['path']));
					if ($ins->rowCount() > 0) {
						$result['inserted_static']++;
					}
				}
			} catch (\Throwable $e) {
				$result['errors'][] = $e->getMessage();
			}
		}

		foreach ($entity_ids_seen as $type_key => $ids) {
			if (empty($ids)) continue;
			try {
				$placeholders = implode(',', array_fill(0, count($ids), '?'));
				$sql = "UPDATE spm_seo_page_metadata
				        SET spm_delete_time = now()
				        WHERE spm_entity_type = ?
				          AND spm_delete_time IS NULL
				          AND spm_entity_id NOT IN ($placeholders)";
				$q = $dblink->prepare($sql);
				$q->execute(array_merge(array($type_key), array_map('intval', $ids)));
				$result['soft_deleted'] += $q->rowCount();
			} catch (\Throwable $e) {
				$result['errors'][] = $e->getMessage();
			}
		}

		return $result;
	}

	/**
	 * Bring back an entity's soft-deleted row at its current path. Returns
	 * false when it has none, or when another entity's live row holds the
	 * path (the caller then inserts, which leaves that row alone).
	 */
	private static function restore_entity_row($dblink, array $rec): bool {
		$q = $dblink->prepare("SELECT spm_seo_page_metadata_id FROM spm_seo_page_metadata
			WHERE spm_entity_type = ? AND spm_entity_id = ? AND spm_delete_time IS NOT NULL
			ORDER BY spm_delete_time DESC LIMIT 1");
		$q->execute(array($rec['entity_type'], $rec['entity_id']));
		$row_id = $q->fetchColumn();
		if ($row_id === false) {
			return false;
		}
		$taken = $dblink->prepare("SELECT 1 FROM spm_seo_page_metadata
			WHERE spm_path = ? AND spm_delete_time IS NULL AND spm_entity_type IS NOT NULL");
		$taken->execute(array($rec['path']));
		if ($taken->fetchColumn()) {
			return false;
		}
		// An untyped row made lazily at this path by a pageview while the
		// entity was off the list gives way, as it does when an entity moves.
		$clear = $dblink->prepare("UPDATE spm_seo_page_metadata SET spm_delete_time = now()
			WHERE spm_path = ? AND spm_delete_time IS NULL AND spm_entity_type IS NULL");
		$clear->execute(array($rec['path']));
		$upd = $dblink->prepare("UPDATE spm_seo_page_metadata
			SET spm_delete_time = NULL, spm_path = ?, spm_update_time = now()
			WHERE spm_seo_page_metadata_id = ?");
		$upd->execute(array($rec['path'], (int)$row_id));
		return true;
	}

	public static function find_orphans() {
		$orphans = array();
		$dblink = DbConnector::get_instance()->get_db_link();

		$current_records = self::enumerate_public_paths();
		$current_static_paths = array();
		foreach ($current_records as $rec) {
			if ($rec['entity_type'] === null) {
				$current_static_paths[$rec['path']] = true;
			}
		}

		$sql = "SELECT spm_seo_page_metadata_id, spm_path, spm_entity_type, spm_entity_id
		        FROM spm_seo_page_metadata
		        WHERE spm_delete_time IS NULL
		          AND spm_entity_type IS NULL";
		$q = $dblink->query($sql);
		while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
			if (!isset($current_static_paths[$row['spm_path']])) {
				$orphans[] = array(
					'id'          => (int)$row['spm_seo_page_metadata_id'],
					'path'        => $row['spm_path'],
					'entity_type' => null,
					'reason'      => 'Static path no longer resolves to a view',
				);
			}
		}

		$known_types = array_keys(self::entity_classes());
		$placeholders = implode(',', array_fill(0, count($known_types), '?'));
		$sql = "SELECT spm_seo_page_metadata_id, spm_path, spm_entity_type, spm_entity_id
		        FROM spm_seo_page_metadata
		        WHERE spm_delete_time IS NULL
		          AND spm_entity_type IS NOT NULL
		          AND spm_entity_type NOT IN ($placeholders)";
		$q = $dblink->prepare($sql);
		$q->execute($known_types);
		while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
			$orphans[] = array(
				'id'          => (int)$row['spm_seo_page_metadata_id'],
				'path'        => $row['spm_path'],
				'entity_type' => $row['spm_entity_type'],
				'reason'      => 'Tagged with entity type "' . $row['spm_entity_type'] . '" — outside core enumeration loop',
			);
		}

		return $orphans;
	}
}

class MultiSeoPageMetadata extends SystemMultiBase {
	protected static $model_class = 'SeoPageMetadata';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['path'])) {
			$filters['spm_path'] = array($this->options['path'], PDO::PARAM_STR);
		}

		if (isset($this->options['entity_type'])) {
			if ($this->options['entity_type'] === null) {
				$filters['spm_entity_type'] = 'IS NULL';
			} else {
				$filters['spm_entity_type'] = array($this->options['entity_type'], PDO::PARAM_STR);
			}
		}

		if (isset($this->options['entity_id'])) {
			$filters['spm_entity_id'] = array((int)$this->options['entity_id'], PDO::PARAM_INT);
		}

		if (isset($this->options['noindex'])) {
			$filters['spm_noindex'] = $this->options['noindex'] ? '= TRUE' : '= FALSE';
		}

		if (isset($this->options['deleted'])) {
			$filters['spm_delete_time'] = $this->options['deleted'] ? 'IS NOT NULL' : 'IS NULL';
		} else {
			$filters['spm_delete_time'] = 'IS NULL';
		}

		if (isset($this->options['has_overrides']) && $this->options['has_overrides']) {
			$filters['(spm_title'] = "IS NOT NULL
				OR spm_meta_description IS NOT NULL
				OR spm_og_title IS NOT NULL
				OR spm_og_description IS NOT NULL
				OR spm_preview_image_url IS NOT NULL
				OR spm_og_type IS NOT NULL
				OR spm_noindex = TRUE)";
		}

		if (isset($this->options['searchterm']) && $this->options['searchterm']) {
			$term = '%' . str_replace(array('%', '_'), array('\\%', '\\_'), $this->options['searchterm']) . '%';
			$filters['spm_path'] = SqlCondition::bind('ILIKE ?', $term);
		}

		return $this->_get_resultsv2('spm_seo_page_metadata', $filters, $this->order_by, $only_count, $debug);
	}
}

// Register the core-owned public entity types when this file is loaded.
// Store and event_manager add their own from their serve.php.
SeoPageMetadata::register_core_entity_classes();

?>
