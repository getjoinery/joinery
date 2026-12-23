<?php
/**
 * PageOutline - the words of a rendered page that its own code wrote: its
 * headings, buttons, links, field labels, tabs and column headers, for the
 * page_probe word (utils/page_probe.php).
 *
 * A page shows two kinds of text: what the site's code writes ("Save",
 * "Mail hostname", "Sync with Filesystem") and what people wrote (names,
 * posts, subjects, addresses). Only the first may leave the site. The rule
 * that keeps them apart: a piece of the page's text is shown only when the
 * site's own code holds that exact text — a string in a PHP file of core, a
 * plugin or a theme on this site, text in a view's HTML, or a value in
 * settings.json, admin_menus.json, a plugin.json or a theme.json. Text built
 * from data ("Edit Bob") equals nothing the code holds and is held back; a
 * value that happens to equal a code string is a string anyone with the code
 * can read. A link keeps its address only when the address is a page the
 * site's code serves (PageProbe::node_pages, or a core admin page file), and
 * never its query string.
 *
 * What the code holds is collected on each call: about a second for the
 * whole tree, once per probe, so nothing is stored between probes.
 *
 * The HTML is read with patterns, never a C parser: a rendered page carries
 * what members wrote, and the probe runs as root (specs/parser_jail.md).
 *
 * @version 1.1 - a folder that goes while the code is read is passed over
 * @version 1.0
 */
class PageOutline {

	/** The most items one outline carries; the rest are counted. */
	const MAX_ITEMS = 300;

	/** The longest text an item carries; longer is not a label. */
	const MAX_TEXT = 120;

	/** The folders of public_html whose code writes pages. */
	const CODE_DIRS = array('adm', 'includes', 'data', 'logic', 'views', 'plugins', 'theme');

	/** The manifests at public_html's root whose values are labels. */
	const ROOT_MANIFESTS = array('settings.json', 'admin_menus.json');

	/** Elements whose text an outline reports, by the name it reports them as. */
	const KINDS = array(
		'h1' => 'heading', 'h2' => 'heading', 'h3' => 'heading', 'h4' => 'heading', 'h5' => 'heading', 'h6' => 'heading',
		'button' => 'button', 'a' => 'link', 'label' => 'label', 'legend' => 'label', 'th' => 'column',
		'summary' => 'section', 'caption' => 'heading', 'option' => 'choice', 'td' => 'text', 'dt' => 'text',
		'li' => 'text', 'p' => 'text', 'span' => 'text', 'div' => 'text', 'strong' => 'text', 'small' => 'text',
	);

	/** A text the way both sides are compared: entities decoded, spaces collapsed, a trailing colon or required mark dropped. */
	public static function normalize(string $text): string {
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
		$text = preg_replace('/\s*[:*]+$/u', '', $text) ?? '';
		return trim($text);
	}

	/**
	 * Every text the site's code holds, normalized, as keys. $root is
	 * public_html.
	 */
	public static function codeTexts(string $root): array {
		$set = array();
		foreach (self::CODE_DIRS as $dir) {
			$path = $root . '/' . $dir;
			if (!is_dir($path)) { continue; }
			$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
				function ($f) { return !($f->isDir() && in_array($f->getFilename(), array('vendor', 'tests', 'node_modules', 'docs'), true)); }),
				// A folder gone since the walk saw it (a plugin's, while an upgrade swaps it) is passed over.
				RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
			foreach ($it as $f) {
				$name = $f->getFilename();
				if (substr($name, -4) === '.php') {
					self::addPhp((string)@file_get_contents($f->getPathname()), $set);
				} elseif ($name === 'plugin.json' || $name === 'theme.json') {
					self::addJson((string)@file_get_contents($f->getPathname()), $set);
				}
			}
		}
		foreach (self::ROOT_MANIFESTS as $m) {
			if (is_file($root . '/' . $m)) {
				self::addJson((string)@file_get_contents($root . '/' . $m), $set);
			}
		}
		return $set;
	}

	/** The strings and the HTML text of one PHP file. */
	public static function addPhp(string $src, array &$set): void {
		if ($src === '') { return; }
		foreach (@token_get_all($src) as $tk) {
			if (!is_array($tk)) { continue; }
			if ($tk[0] === T_CONSTANT_ENCAPSED_STRING) {
				$q = $tk[1][0];
				$body = substr($tk[1], 1, -1);
				self::addText($q === "'" ? str_replace(array("\\'", '\\\\'), array("'", '\\'), $body) : stripcslashes($body), $set);
			} elseif ($tk[0] === T_ENCAPSED_AND_WHITESPACE || $tk[0] === T_INLINE_HTML) {
				self::addText($tk[0] === T_INLINE_HTML ? $tk[1] : stripcslashes($tk[1]), $set);
			}
		}
	}

	/** Every string value (and key) of a JSON document. */
	public static function addJson(string $json, array &$set): void {
		$data = json_decode($json, true);
		if (!is_array($data)) { return; }
		array_walk_recursive($data, function ($v, $k) use (&$set) {
			if (is_string($v)) { self::addText($v, $set); }
			if (is_string($k)) { self::addText($k, $set); }
		});
	}

	/** One piece of code text: itself, and each run of text between its tags. */
	private static function addText(string $text, array &$set): void {
		if ($text === '') { return; }
		$pieces = strpos($text, '<') === false ? array($text) : (preg_split('/<[^>]*>/', $text) ?: array());
		if (strpos($text, '<') !== false) { $pieces[] = strip_tags($text); }
		foreach ($pieces as $p) {
			$n = self::normalize((string)$p);
			if ($n !== '' && mb_strlen($n) <= self::MAX_TEXT) {
				$set[$n] = true;
			}
		}
	}

	/**
	 * The outline of one rendered page: ['items' => the page's own content
	 * ("kind: text", "link: text -> /path", ...), 'menus' => what sits outside
	 * its <main> (sidebar, top bar, footer; empty when the page has no <main>),
	 * 'held_back' => how many texts were not the code's, 'more' => items past
	 * MAX_ITEMS].
	 * $markup has comments removed and scripts and styles emptied. $pages is
	 * the set of addresses a link may name, as keys.
	 */
	public static function fromMarkup(string $markup, array $code, array $pages): array {
		$items = array('items' => array(), 'menus' => array());
		$seen = array();
		$held = 0;
		$more = 0;
		$stack = array();
		$href = null;
		$has_main = (bool)preg_match('#<main\b#i', $markup);
		$add = function (string $kind, string $raw, ?string $path) use (&$items, &$seen, &$held, &$more, &$stack, $code, $has_main) {
			$text = self::normalize($raw);
			if ($text === '' || !preg_match('/\pL/u', $text)) { return; }
			if (mb_strlen($text) > self::MAX_TEXT || !isset($code[$text])) { $held++; return; }
			$line = $kind . ': ' . $text . ($path !== null ? ' -> ' . $path : '');
			if (isset($seen[$line])) { return; }
			$seen[$line] = true;
			if (count($items['items']) + count($items['menus']) >= self::MAX_ITEMS) { $more++; return; }
			$items[!$has_main || in_array('main', $stack, true) ? 'items' : 'menus'][] = $line;
		};
		$parts = preg_split('#(<[^>]*>)#', $markup, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: array();
		$in_body = stripos($markup, '<body') === false;
		foreach ($parts as $part) {
			if ($part[0] === '<' && preg_match('#^<(/?)([a-zA-Z][a-zA-Z0-9-]{0,30})\b([^>]*)>$#s', $part, $t)) {
				$name = strtolower($t[2]);
				if ($name === 'body') { $in_body = $t[1] === ''; continue; }
				if (!$in_body) { continue; }
				if ($t[1] === '/') {
					// Close back to the nearest open element of this name.
					for ($i = count($stack) - 1; $i >= 0; $i--) {
						if ($stack[$i] === $name) { $stack = array_slice($stack, 0, $i); break; }
					}
					if ($name === 'a') { $href = null; }
					continue;
				}
				$attrs = $t[3];
				if ($name === 'a') {
					$href = self::pagePath(self::attr($attrs, 'href'), $pages);
				}
				if ($name === 'input') {
					$type = strtolower((string)self::attr($attrs, 'type'));
					if (in_array($type, array('submit', 'button'), true)) {
						$add('button', (string)self::attr($attrs, 'value'), null);
					}
				}
				foreach (array('aria-label', 'title') as $a) {
					$v = self::attr($attrs, $a);
					if ($v !== null && in_array($name, array('a', 'button', 'input', 'select'), true)) {
						$add($name === 'a' ? 'link' : 'button', $v, $name === 'a' ? $href : null);
					}
				}
				$void = in_array($name, array('input', 'br', 'img', 'hr', 'meta', 'link', 'source', 'wbr', 'col'), true)
					|| substr(rtrim($attrs), -1) === '/';
				if (!$void) { $stack[] = $name; }
				continue;
			}
			if (!$in_body || trim($part) === '') { continue; }
			$kind = 'text';
			foreach (array_reverse($stack) as $el) {
				if ($el === 'a') { $kind = 'link'; break; }
				if (isset(self::KINDS[$el]) && self::KINDS[$el] !== 'text') { $kind = self::KINDS[$el]; break; }
			}
			if (in_array('select', $stack, true) && $kind !== 'choice') { continue; }
			$add($kind, $part, $kind === 'link' ? $href : null);
		}
		return array('items' => $items['items'], 'menus' => $items['menus'], 'held_back' => $held, 'more' => $more);
	}

	/** An attribute's value, or null. */
	private static function attr(string $attrs, string $name): ?string {
		return preg_match('#(?:^|\s)' . preg_quote($name, '#') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $attrs, $m)
			? html_entity_decode($m[1] !== '' ? $m[1] : ($m[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
	}

	/** A link's address when it is one of the site's own pages, without its query; else null. */
	private static function pagePath(?string $href, array $pages): ?string {
		if ($href === null || $href === '' || $href[0] !== '/' || strpos($href, '//') === 0) { return null; }
		$path = (string)parse_url($href, PHP_URL_PATH);
		$path = $path !== '/' ? rtrim($path, '/') : $path;
		return isset($pages[$path]) ? $path : null;
	}

	/**
	 * The addresses a link may name: the probe's own page list, and every
	 * core admin page file.
	 */
	public static function sitePages(string $root): array {
		$pages = array_fill_keys(PageProbe::node_pages(), true);
		foreach (glob($root . '/adm/*.php') ?: array() as $f) {
			$name = basename($f, '.php');
			if (preg_match('/^[a-z0-9_-]+$/', $name)) {
				$pages['/admin/' . $name] = true;
			}
		}
		return $pages;
	}
}
