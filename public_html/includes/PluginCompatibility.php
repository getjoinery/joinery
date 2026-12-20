<?php
/**
 * Reads a plugin's files against the files of a plugin it is built on (its
 * "target": one it names under "uses" in plugin.json, or the one it
 * "extends"), and says which things the plugin names that the target does not
 * have. See docs/plugin_developer_guide.md, "Reaching core and other plugins".
 *
 * It reads; it never loads. Every answer comes from PHP's own tokenizer over
 * the files, so it is safe where the reader is root and the files are a
 * plugin's (the upgrade). No database, no settings, no other class.
 *
 * Read: regular .php files of a plugin folder. Not read: a link (file or
 * folder), anything under vendor/, node_modules/ or tests/, a file over
 * MAX_FILE_BYTES.
 *
 * Two forms of the comparison (conflicts()):
 *   - with a before (the target as it was): an item for each thing the plugin
 *     names that the target had and no longer has: a class, a static method,
 *     a constant, a method called on an object, a table, a column, a file;
 *     and a static call or constructor that gave enough arguments for the
 *     before and gives too few now;
 *   - without a before: only what can be pinned on a class the target still
 *     has: a static method or constant that class lacks, and a static call or
 *     constructor given fewer arguments than it requires.
 *
 * More arguments than a method takes is never an item: PHP accepts them. A
 * class that answers any static call (__callStatic) is never said to lack one.
 *
 * It does not say a plugin works: a method that keeps its name and arguments
 * and does something else is not seen.
 *
 * An item is array('target' =>, 'kind' =>, 'name' =>, 'where' =>). kind is
 * one of class, method, arguments, constant, object_method, table, column,
 * file. Two items are the same when target, kind and name match (sameItem());
 * where is the first file:line in the plugin and is for a person's eye.
 *
 * The item shape and the four public reading methods are used by
 * PluginManager and by utils/plugin_compatibility.php, which receives items
 * from an upgrade run by the next release: keep the shape.
 *
 * @version 1.0
 */
class PluginCompatibility {

	const MAX_FILE_BYTES = 2097152;

	/** @var array<string,int>|null method names of PHP's built-in classes, lower case */
	private static $builtin_methods = null;

	// ------------------------------------------------------------------
	// Reading
	// ------------------------------------------------------------------

	/**
	 * What a plugin folder offers.
	 *
	 * @return array{name:string,classes:array,methodnames:array,tables:array,columns:array,files:array}
	 *   classes: name => array('methods' => lname => array(required, most, is_static),
	 *            'consts' => name => 1, 'parents' => list of short names,
	 *            'enum' => true on an enum)
	 */
	public static function surface(string $dir): array {
		$dir = rtrim($dir, '/');
		$out = array(
			'name' => basename($dir), 'classes' => array(), 'methodnames' => array(),
			'tables' => array(), 'columns' => array(), 'files' => array(),
		);
		foreach (self::phpFiles($dir) as $rel => $path) {
			$out['files'][$rel] = 1;
			$src = (string)@file_get_contents($path);
			if ($src === '') {
				continue;
			}
			$t = self::tokens($src);
			self::readTablesAndColumns($t, $out);
			self::readClasses($t, $out);
		}
		return $out;
	}

	/**
	 * What a plugin folder names.
	 *
	 * @return array{static:array,new:array,const:array,object:array,words:array,paths:array}
	 *   static and new: list of array(class, lmethod, arguments given or -1, where)
	 *   const:  list of array(class, name or null for ::class, where)
	 *   object: lmethod => where (first place)
	 *   words:  table-shaped word found in a string => where (first place)
	 *   paths:  list of array(plugin, path inside it, where)
	 */
	public static function uses(string $dir): array {
		$dir = rtrim($dir, '/');
		$u = array('static' => array(), 'new' => array(), 'const' => array(), 'object' => array(), 'words' => array(), 'paths' => array());
		foreach (self::phpFiles($dir) as $rel => $path) {
			$src = (string)@file_get_contents($path);
			if ($src === '') {
				continue;
			}
			$t = self::tokens($src);
			$n = count($t);
			for ($i = 0; $i < $n; $i++) {
				$k = $t[$i];
				$where = $rel . ':' . $k->line;
				if ($k->id === T_CONSTANT_ENCAPSED_STRING || $k->id === T_ENCAPSED_AND_WHITESPACE || $k->id === T_INLINE_HTML) {
					if (preg_match_all('~\b([a-z]{2,5}_[a-z0-9_]+)\b~', $k->text, $m)) {
						foreach ($m[1] as $w) {
							if (!isset($u['words'][$w])) {
								$u['words'][$w] = $where;
							}
						}
					}
					if (preg_match_all('~plugins/([a-z0-9_]+)/([A-Za-z0-9_./-]+\.php)~', $k->text, $m, PREG_SET_ORDER)) {
						foreach ($m as $hit) {
							$u['paths'][] = array($hit[1], $hit[2], $where);
						}
					}
					continue;
				}
				if ($k->id === T_DOUBLE_COLON && $i > 0 && isset($t[$i + 1])) {
					$c = $t[$i - 1];
					if (!self::isName($c)) {
						continue;
					}
					$cn = self::shortName($c->text);
					if (in_array(strtolower($cn), array('self', 'static', 'parent'), true)) {
						continue;
					}
					$nx = $t[$i + 1];
					if ($nx->id === T_CLASS) {
						$u['const'][] = array($cn, null, $where);
					} elseif ($nx->id === T_STRING) {
						if (isset($t[$i + 2]) && $t[$i + 2]->text === '(') {
							$u['static'][] = array($cn, strtolower($nx->text), self::countArguments($t, $i + 2), $where);
						} else {
							$u['const'][] = array($cn, $nx->text, $where);
						}
					}
					continue;
				}
				if ($k->id === T_NEW && isset($t[$i + 1]) && self::isName($t[$i + 1])) {
					$cn = self::shortName($t[$i + 1]->text);
					$given = (isset($t[$i + 2]) && $t[$i + 2]->text === '(') ? self::countArguments($t, $i + 2) : 0;
					$u['new'][] = array($cn, '__construct', $given, $where);
					continue;
				}
				if (($k->id === T_OBJECT_OPERATOR || $k->id === T_NULLSAFE_OBJECT_OPERATOR)
						&& isset($t[$i + 2]) && $t[$i + 1]->id === T_STRING && $t[$i + 2]->text === '(') {
					$name = strtolower($t[$i + 1]->text);
					if (!isset($u['object'][$name])) {
						$u['object'][$name] = $where;
					}
				}
			}
		}
		return $u;
	}

	// ------------------------------------------------------------------
	// Comparing
	// ------------------------------------------------------------------

	/**
	 * The items: what the plugin names that the target does not have.
	 *
	 * @param array      $uses   uses() of the plugin
	 * @param array|null $before surface() of the target as it was, or null where there is none
	 * @param array      $after  surface() of the target as it is (or will be)
	 * @param array      $others surface() of core and of every other plugin on the site.
	 *                           Used to follow a class's parents out of the target, and
	 *                           so that a call on an object counts as lost only when no
	 *                           class anywhere still has a method of that name.
	 * @return array list of items, one per distinct thing
	 */
	public static function conflicts(array $uses, ?array $before, array $after, array $others): array {
		$target = (string)($after['name'] ?? '');
		$other_classes = array();
		$other_methods = array();
		foreach ($others as $o) {
			$other_classes += (array)($o['classes'] ?? array());
			$other_methods += (array)($o['methodnames'] ?? array());
		}
		$after_all = (array)$after['classes'] + $other_classes;
		$items = array();
		$add = function (string $kind, string $name, string $where) use (&$items, $target) {
			$key = $kind . '|' . $name;
			if (!isset($items[$key])) {
				$items[$key] = array('target' => $target, 'kind' => $kind, 'name' => $name, 'where' => $where);
			}
		};

		if ($before === null) {
			// Only what can be pinned on a class the target still has.
			foreach (array('static', 'new') as $list) {
				foreach ($uses[$list] as $s) {
					list($cn, $m, $given, $where) = $s;
					if (!isset($after['classes'][$cn])) {
						continue;
					}
					$now = self::findMethod($after_all, $cn, $m);
					if ($now === null) {
						continue;
					}
					if ($now === false) {
						if ($m !== '__construct') {
							$add('method', "$cn::$m", $where);
						}
						continue;
					}
					if ($given >= 0 && $given < $now[0]) {
						$add('arguments', $m === '__construct' ? "new $cn" : "$cn::$m", $where);
					}
				}
			}
			foreach ($uses['const'] as $c) {
				list($cn, $name, $where) = $c;
				if ($name === null || !isset($after['classes'][$cn])) {
					continue;
				}
				if (self::findConstant($after_all, $cn, $name) === false) {
					$add('constant', "$cn::$name", $where);
				}
			}
			return array_values($items);
		}

		$before_all = (array)$before['classes'] + $other_classes;
		foreach (array('static', 'new') as $list) {
			foreach ($uses[$list] as $s) {
				list($cn, $m, $given, $where) = $s;
				if (!isset($before['classes'][$cn])) {
					continue; // not the target's
				}
				if (!isset($after_all[$cn])) {
					$add('class', $cn, $where);
					continue;
				}
				$was = self::findMethod($before_all, $cn, $m);
				if (!is_array($was)) {
					if ($m !== '__construct') {
						continue; // it did not hold before either, or cannot be told
					}
					$was = array(0, PHP_INT_MAX, false); // no constructor declared: any call fitted
				}
				$now = self::findMethod($after_all, $cn, $m);
				if ($now === null) {
					continue;
				}
				if ($now === false) {
					if ($m !== '__construct') {
						$add('method', "$cn::$m", $where);
					}
					continue;
				}
				if ($given < 0) {
					continue;
				}
				if ($given >= $was[0] && $given < $now[0]) {
					$add('arguments', $m === '__construct' ? "new $cn" : "$cn::$m", $where);
				}
			}
		}
		foreach ($uses['const'] as $c) {
			list($cn, $name, $where) = $c;
			if (!isset($before['classes'][$cn])) {
				continue;
			}
			if (!isset($after_all[$cn])) {
				$add('class', $cn, $where);
				continue;
			}
			if ($name === null) {
				continue;
			}
			if (self::findConstant($before_all, $cn, $name) === true && self::findConstant($after_all, $cn, $name) === false) {
				$add('constant', "$cn::$name", $where);
			}
		}
		$builtin = self::builtinMethods();
		foreach ($uses['object'] as $m => $where) {
			if (isset($before['methodnames'][$m]) && !isset($after['methodnames'][$m])
					&& !isset($other_methods[$m]) && !isset($builtin[$m])) {
				$add('object_method', $m, $where);
			}
		}
		foreach ($uses['words'] as $w => $where) {
			if (isset($before['tables'][$w]) && !isset($after['tables'][$w])) {
				$add('table', $w, $where);
			} elseif (isset($before['columns'][$w]) && !isset($after['columns'][$w])) {
				$add('column', $w, $where);
			}
		}
		foreach ($uses['paths'] as $p) {
			list($plugin, $path, $where) = $p;
			if ($plugin === $target && isset($before['files'][$path]) && !isset($after['files'][$path])) {
				$add('file', $path, $where);
			}
		}
		return array_values($items);
	}

	/**
	 * Of items stored earlier, those that still hold: the plugin still names
	 * the thing and the target still lacks it. Judged against the target and
	 * the parents of its classes alone: an item was pinned on the target when
	 * it was found, so a method of the same name in some other plugin does not
	 * end it.
	 *
	 * @param array $items stored items about ONE target
	 * @param array $uses  uses() of the plugin as it is now
	 * @param array $after surface() of that target as it is now
	 * @param array $others surface() of core and the other plugins, used for one
	 *                      thing: following a target class's parents out of the target
	 * @return array the items that still hold
	 */
	public static function stillLost(array $items, array $uses, array $after, array $others = array()): array {
		$named = array('class' => array(), 'method' => array(), 'arguments' => array(), 'constant' => array(), 'paths' => array());
		foreach (array('static', 'new') as $list) {
			foreach ($uses[$list] as $s) {
				$named['class'][$s[0]] = 1;
				$call = $s[1] === '__construct' ? 'new ' . $s[0] : $s[0] . '::' . $s[1];
				$named['method'][$call] = 1;
				$named['arguments'][$call][] = $s[2];
			}
		}
		foreach ($uses['const'] as $c) {
			$named['class'][$c[0]] = 1;
			if ($c[1] !== null) {
				$named['constant'][$c[0] . '::' . $c[1]] = 1;
			}
		}
		foreach ($uses['paths'] as $p) {
			$named['paths'][$p[0] . '/' . $p[1]] = 1;
		}
		$target = (string)($after['name'] ?? '');
		$own = (array)$after['classes'];
		$classes = $own;
		foreach ($others as $o) {
			$classes += (array)($o['classes'] ?? array());
		}
		$still = array();
		foreach ($items as $item) {
			$kind = (string)($item['kind'] ?? '');
			$name = (string)($item['name'] ?? '');
			$holds = false;
			switch ($kind) {
				case 'class':
					$holds = isset($named['class'][$name]) && !isset($own[$name]);
					break;
				case 'method':
					if (isset($named['method'][$name])) {
						list($cn, $m) = explode('::', $name, 2) + array('', '');
						$holds = !isset($own[$cn]) || self::findMethod($classes, $cn, $m) === false;
					}
					break;
				case 'constant':
					if (isset($named['constant'][$name])) {
						list($cn, $c) = explode('::', $name, 2) + array('', '');
						$holds = !isset($own[$cn]) || self::findConstant($classes, $cn, $c) === false;
					}
					break;
				case 'arguments':
					if (isset($named['arguments'][$name])) {
						if (strpos($name, 'new ') === 0) {
							$cn = substr($name, 4);
							$m = '__construct';
						} else {
							list($cn, $m) = explode('::', $name, 2) + array('', '');
						}
						if (!isset($own[$cn])) {
							$holds = true;
							break;
						}
						$now = self::findMethod($classes, $cn, $m);
						if ($now === false && $m !== '__construct') {
							$holds = true; // the method itself is gone now
						}
						if (is_array($now)) {
							foreach ($named['arguments'][$name] as $given) {
								if ($given >= 0 && $given < $now[0]) {
									$holds = true;
								}
							}
						}
					}
					break;
				case 'object_method':
					$holds = isset($uses['object'][$name]) && !isset($after['methodnames'][$name]);
					break;
				case 'table':
					$holds = isset($uses['words'][$name]) && !isset($after['tables'][$name]);
					break;
				case 'column':
					$holds = isset($uses['words'][$name]) && !isset($after['columns'][$name]);
					break;
				case 'file':
					$holds = isset($named['paths'][$target . '/' . $name]) && !isset($after['files'][$name]);
					break;
			}
			if ($holds) {
				$still[] = $item;
			}
		}
		return $still;
	}

	/** Two items are the same thing when target, kind and name match. */
	public static function sameItem(array $a, array $b): bool {
		return (string)($a['target'] ?? '') === (string)($b['target'] ?? '')
			&& (string)($a['kind'] ?? '') === (string)($b['kind'] ?? '')
			&& (string)($a['name'] ?? '') === (string)($b['name'] ?? '');
	}

	/** $items without those that are in $overridden. */
	public static function withoutOverridden(array $items, array $overridden): array {
		$out = array();
		foreach ($items as $item) {
			$skip = false;
			foreach ($overridden as $o) {
				if (is_array($o) && self::sameItem($item, $o)) {
					$skip = true;
					break;
				}
			}
			if (!$skip) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/** One item in words, for a transcript, a refusal or the Plugins page. */
	public static function describe(array $item): string {
		$target = (string)($item['target'] ?? '');
		$name = (string)($item['name'] ?? '');
		$where = (string)($item['where'] ?? '');
		switch ((string)($item['kind'] ?? '')) {
			case 'class':         $what = "it names the class $name, which $target does not have"; break;
			case 'method':        $what = "it calls $name(), which $target does not have"; break;
			case 'arguments':     $what = "it calls $name with fewer arguments than $target requires"; break;
			case 'constant':      $what = "it reads the constant $name, which $target does not have"; break;
			case 'object_method': $what = "it calls ->$name() on an object, and no class has that method any more"; break;
			case 'table':         $what = "it names the table $name, which $target does not have"; break;
			case 'column':        $what = "it names the column $name, which $target does not have"; break;
			case 'file':          $what = "it names the file plugins/$target/$name, which is not there"; break;
			default:              $what = "it uses $name, which $target does not have";
		}
		return $where !== '' ? "$what ($where)" : $what;
	}

	// ------------------------------------------------------------------
	// Inside
	// ------------------------------------------------------------------

	/** rel path => absolute path of every file read, sorted. */
	private static function phpFiles(string $dir): array {
		$out = array();
		if (is_link($dir) || !is_dir($dir)) {
			return $out;
		}
		$stack = array('');
		while ($stack) {
			$rel_dir = array_pop($stack);
			$abs_dir = $rel_dir === '' ? $dir : $dir . '/' . $rel_dir;
			$names = @scandir($abs_dir);
			if ($names === false) {
				continue;
			}
			foreach ($names as $name) {
				if ($name === '.' || $name === '..') {
					continue;
				}
				$abs = $abs_dir . '/' . $name;
				$rel = $rel_dir === '' ? $name : $rel_dir . '/' . $name;
				if (is_link($abs)) {
					continue;
				}
				if (is_dir($abs)) {
					if ($name !== 'vendor' && $name !== 'node_modules' && $name !== 'tests') {
						$stack[] = $rel;
					}
					continue;
				}
				if (substr($name, -4) === '.php' && is_file($abs)) {
					$size = @filesize($abs);
					if ($size !== false && $size <= self::MAX_FILE_BYTES) {
						$out[$rel] = $abs;
					}
				}
			}
		}
		ksort($out);
		return $out;
	}

	/** The file's tokens without whitespace and comments. */
	private static function tokens(string $src): array {
		$out = array();
		try {
			$all = @PhpToken::tokenize($src);
		} catch (Throwable $e) {
			return $out;
		}
		foreach ($all as $k) {
			if ($k->id === T_WHITESPACE || $k->id === T_COMMENT || $k->id === T_DOC_COMMENT || $k->id === T_OPEN_TAG) {
				continue;
			}
			$out[] = $k;
		}
		return $out;
	}

	private static function isName(PhpToken $k): bool {
		return $k->id === T_STRING || $k->id === T_NAME_QUALIFIED || $k->id === T_NAME_FULLY_QUALIFIED;
	}

	private static function shortName(string $name): string {
		$p = strrpos($name, '\\');
		return $p === false ? $name : substr($name, $p + 1);
	}

	/** A quoted string token's text without its quotes, or null when it is not a plain quoted string. */
	private static function quoted(PhpToken $k): ?string {
		if ($k->id !== T_CONSTANT_ENCAPSED_STRING || strlen($k->text) < 2) {
			return null;
		}
		return substr($k->text, 1, -1);
	}

	/**
	 * A model class's table ($tablename = '...') and its columns (the keys of
	 * its field list that begin with its $prefix).
	 */
	private static function readTablesAndColumns(array $t, array &$out): void {
		$n = count($t);
		$prefix = null;
		$keys = array();
		for ($i = 0; $i < $n; $i++) {
			$k = $t[$i];
			if ($k->id === T_VARIABLE && isset($t[$i + 2]) && $t[$i + 1]->text === '=') {
				$value = self::quoted($t[$i + 2]);
				if ($value !== null && $k->text === '$tablename' && preg_match('~^[a-z0-9_]+$~', $value)) {
					$out['tables'][$value] = 1;
				} elseif ($value !== null && $k->text === '$prefix' && $prefix === null && preg_match('~^[a-z0-9]+$~', $value)) {
					$prefix = $value;
				}
				continue;
			}
			if ($k->id === T_CONSTANT_ENCAPSED_STRING && isset($t[$i + 1]) && $t[$i + 1]->id === T_DOUBLE_ARROW) {
				$key = self::quoted($k);
				if ($key !== null) {
					$keys[$key] = 1;
				}
			}
		}
		if ($prefix !== null) {
			foreach ($keys as $key => $_) {
				if (strpos($key, $prefix . '_') === 0 && preg_match('~^[a-z0-9_]+$~', $key)) {
					$out['columns'][$key] = 1;
				}
			}
		}
	}

	/** Every class, interface, trait and enum of one file, into $out. */
	private static function readClasses(array $t, array &$out): void {
		$n = count($t);
		$depth = 0;
		$cls = null;
		$cls_depth = -1;
		$is_static = false;
		for ($i = 0; $i < $n; $i++) {
			$k = $t[$i];
			if ($k->text === '{' || $k->id === T_CURLY_OPEN || $k->id === T_DOLLAR_OPEN_CURLY_BRACES) {
				$depth++;
				continue;
			}
			if ($k->text === '}') {
				$depth--;
				if ($cls !== null && $depth === $cls_depth) {
					$cls = null;
				}
				// The end of a method's body: a return type of static before
				// it says nothing about the next method.
				$is_static = false;
				continue;
			}
			if ($cls === null && in_array($k->id, array(T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM), true)
					&& isset($t[$i + 1]) && $t[$i + 1]->id === T_STRING
					&& ($i === 0 || ($t[$i - 1]->id !== T_DOUBLE_COLON && $t[$i - 1]->id !== T_NEW))) {
				$cls = $t[$i + 1]->text;
				$cls_depth = $depth;
				$out['classes'][$cls] = array('methods' => array(), 'consts' => array(), 'parents' => array());
				$is_enum = $k->id === T_ENUM;
				if ($is_enum) {
					$out['classes'][$cls]['enum'] = true;
				}
				// An enum's backing type (enum X: string) is no parent: what
				// it is built on begins at implements.
				$in_parents = !$is_enum;
				for ($j = $i + 2; $j < $n && $t[$j]->text !== '{'; $j++) {
					if ($t[$j]->id === T_IMPLEMENTS) {
						$in_parents = true;
						continue;
					}
					if ($in_parents && self::isName($t[$j])) {
						$out['classes'][$cls]['parents'][] = self::shortName($t[$j]->text);
					}
				}
				$is_static = false;
				continue;
			}
			if ($cls === null || $depth !== $cls_depth + 1) {
				continue;
			}
			if ($k->id === T_USE) {
				for ($j = $i + 1; $j < $n && $t[$j]->text !== ';' && $t[$j]->text !== '{'; $j++) {
					if (self::isName($t[$j])) {
						$out['classes'][$cls]['parents'][] = self::shortName($t[$j]->text);
					}
				}
				continue;
			}
			if ($k->id === T_CONST) {
				for ($j = $i + 1; $j < $n && $t[$j]->text !== ';'; $j++) {
					if ($t[$j]->id === T_STRING && isset($t[$j + 1]) && $t[$j + 1]->text === '=') {
						$out['classes'][$cls]['consts'][$t[$j]->text] = 1;
					}
				}
				continue;
			}
			if ($k->id === T_CASE && isset($t[$i + 1]) && $t[$i + 1]->id === T_STRING) {
				$out['classes'][$cls]['consts'][$t[$i + 1]->text] = 1;
				continue;
			}
			if ($k->id === T_STATIC) {
				$is_static = true;
				continue;
			}
			if ($k->text === ';') {
				$is_static = false;
				continue;
			}
			if ($k->id === T_FUNCTION) {
				$j = $i + 1;
				if (isset($t[$j]) && $t[$j]->text === '&') {
					$j++;
				}
				if (!isset($t[$j])) {
					break;
				}
				$name = strtolower($t[$j]->text);
				$j++;
				$required = 0;
				$most = 0;
				$level = 0;
				$variadic = false;
				$has_default = false;
				$in_param = false;
				for (; $j < $n; $j++) {
					$x = $t[$j];
					if ($x->text === '(' || $x->text === '[' || $x->id === T_ATTRIBUTE) {
						$level++;
						continue;
					}
					if ($x->text === ')' || $x->text === ']') {
						$level--;
						if ($level === 0) {
							if ($in_param) {
								$most++;
								if (!$has_default && !$variadic) {
									$required++;
								}
							}
							break;
						}
						continue;
					}
					if ($level !== 1) {
						continue;
					}
					if ($x->id === T_VARIABLE) {
						$in_param = true;
					} elseif ($x->id === T_ELLIPSIS) {
						$variadic = true;
					} elseif ($x->text === '=') {
						$has_default = true;
					} elseif ($x->text === ',') {
						if ($in_param) {
							$most++;
							if (!$has_default && !$variadic) {
								$required++;
							}
						}
						$in_param = false;
						$has_default = false;
					}
				}
				$out['classes'][$cls]['methods'][$name] = array($required, $variadic ? PHP_INT_MAX : $most, $is_static);
				$out['methodnames'][$name] = 1;
				$is_static = false;
			}
		}
	}

	/**
	 * A method of a class, looked for on the class and then up its parents.
	 *
	 * @return array|false|null array(required, most, is_static); false when
	 *   the class and every parent were read and none has it; null when it
	 *   cannot be told (the class, or a parent, is outside what was read)
	 */
	private static function findMethod(array $classes, string $cls, string $method, array $seen = array()) {
		$found = self::findDeclared($classes, $cls, $method, $seen);
		// PHP gives every enum these without a declaration.
		if ($found === false && !empty($classes[$cls]['enum']) && in_array($method, array('cases', 'from', 'tryfrom'), true)) {
			return null;
		}
		// A class that answers any static call (__callStatic, its own or a
		// parent's) cannot be said to lack one.
		if ($found === false && $method !== '__construct' && self::findDeclared($classes, $cls, '__callstatic') !== false) {
			return null;
		}
		return $found;
	}

	private static function findDeclared(array $classes, string $cls, string $method, array $seen = array()) {
		if (!isset($classes[$cls])) {
			return null;
		}
		if (isset($classes[$cls]['methods'][$method])) {
			return $classes[$cls]['methods'][$method];
		}
		if (isset($seen[$cls])) {
			return false;
		}
		$seen[$cls] = 1;
		$left = false;
		foreach ($classes[$cls]['parents'] as $parent) {
			$r = self::findDeclared($classes, $parent, $method, $seen);
			if (is_array($r)) {
				return $r;
			}
			if ($r === null) {
				$left = true;
			}
		}
		return $left ? null : false;
	}

	/** As findMethod(), for a constant: true, false, or null for cannot tell. */
	private static function findConstant(array $classes, string $cls, string $name, array $seen = array()) {
		if (!isset($classes[$cls])) {
			return null;
		}
		if (isset($classes[$cls]['consts'][$name])) {
			return true;
		}
		if (isset($seen[$cls])) {
			return false;
		}
		$seen[$cls] = 1;
		$left = false;
		foreach ($classes[$cls]['parents'] as $parent) {
			$r = self::findConstant($classes, $parent, $name, $seen);
			if ($r === true) {
				return true;
			}
			if ($r === null) {
				$left = true;
			}
		}
		return $left ? null : false;
	}

	/**
	 * The number of arguments of a call, $t[$i] being its '('. -1 when it
	 * cannot be counted: a spread (...$args) or a first-class callable (...).
	 */
	private static function countArguments(array $t, int $i): int {
		$n = count($t);
		$level = 0;
		$commas = 0;
		$any = false;
		$last_comma = false;
		for ($j = $i; $j < $n; $j++) {
			$x = $t[$j]->text;
			if ($x === '(' || $x === '[' || $x === '{' || $t[$j]->id === T_ATTRIBUTE || $t[$j]->id === T_CURLY_OPEN || $t[$j]->id === T_DOLLAR_OPEN_CURLY_BRACES) {
				$level++;
				if ($level > 1) {
					$any = true;
					$last_comma = false;
				}
				continue;
			}
			if ($x === ')' || $x === ']' || $x === '}') {
				$level--;
				if ($level === 0) {
					break;
				}
				continue;
			}
			if ($level === 1 && $t[$j]->id === T_ELLIPSIS) {
				return -1;
			}
			if ($level === 1 && $x === ',') {
				$commas++;
				$last_comma = true;
				continue;
			}
			$any = true;
			$last_comma = false;
		}
		if (!$any) {
			return 0;
		}
		return $commas + ($last_comma ? 0 : 1);
	}

	/** Method names of PHP's own classes: a call to one is never the target's. */
	private static function builtinMethods(): array {
		if (self::$builtin_methods === null) {
			$names = array();
			foreach (array_merge(get_declared_classes(), get_declared_interfaces()) as $class) {
				$r = new ReflectionClass($class);
				if (!$r->isInternal()) {
					continue;
				}
				foreach ($r->getMethods() as $m) {
					$names[strtolower($m->getName())] = 1;
				}
			}
			self::$builtin_methods = $names;
		}
		return self::$builtin_methods;
	}
}
