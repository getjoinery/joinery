<?php
/** @joinery-test
 * name: printed_text
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/adm/**, public_html/views/**, public_html/plugins/**, public_html/theme/**, public_html/includes/**, public_html/data/**, public_html/logic/**, public_html/utils/**]
 */
/**
 * A stored text is escaped where a page prints it.
 *
 * Names and titles are what a person typed, a member or a stranger who sent a
 * mail with an attachment. Printed as they are stored they become part of the
 * page: a name can close the form it stands in and open another, which needs
 * no script. The walk reads every statement that builds or prints HTML and
 * reports a text column, or a name, joined into it with no call around it.
 *
 * A column that holds HTML on purpose is named below, and is the one way a
 * stored text is printed as it is.
 *
 * @version 1.1 - a name kept in a variable and printed later
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Columns whose value is HTML, written in the site's editors. */
const PT_HTML_COLUMNS = array(
	'pro_description', 'evt_description', 'evt_private_info', 'evs_content', 'loc_description',
	'pst_body', 'sbt_description', 'vid_description', 'pag_body', 'emt_body', 'eml_message_html',
);

/** Methods that answer with a stored text as it was typed. */
const PT_NAME_METHODS = array('display_name', 'get_name', 'get_readable_name');

$root = rtrim(PathHelper::getIncludePath(''), '/') . '/';
$files = array();
$text_columns = array();
foreach (array('adm', 'data', 'includes', 'logic', 'plugins', 'theme', 'utils', 'views') as $dir) {
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $dir, FilesystemIterator::SKIP_DOTS));
	foreach ($walk as $file) {
		$rel = substr($file->getPathname(), strlen($root));
		if (substr($rel, -4) !== '.php' || preg_match('#/(tests|vendor|node_modules)/#', $rel)) {
			continue;
		}
		$src = (string)file_get_contents($file->getPathname());
		if (strpos($src, '$field_specifications') !== false
				&& preg_match_all('/[\'"]([a-z]{2,5}_\w+)[\'"]\s*=>\s*(?:array\(|\[)\s*[\'"]type[\'"]\s*=>\s*[\'"](?:varchar|text|char)/', $src, $m)) {
			$text_columns += array_fill_keys($m[1], true);
		}
		if (preg_match('/->(get\(|' . implode('\(|', PT_NAME_METHODS) . '\()/', $src)) {
			$files[$rel] = $src;
		}
	}
}
$text_columns = array_diff_key($text_columns, array_flip(PT_HTML_COLUMNS));
check(count($text_columns) > 500 && isset($text_columns['fil_title']) && !isset($text_columns['evt_description']),
	'the text columns were read from the models', (string)count($text_columns));

/**
 * The places in $src where a text is printed as it is stored, as 'line: call'.
 * Only a place inside no function call counts: what a call does with it is the
 * call's business.
 */
$bare = function (string $src, bool $is_page) use ($text_columns): array {
	$tokens = array();
	foreach (token_get_all($src) as $t) {
		if (is_array($t) && in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
			continue;
		}
		$tokens[] = is_array($t) ? $t : array(0, $t, end($tokens)[2] ?? 1);
	}
	$found = array();
	$kept = array();   // variables a stored text was put into as it is
	$count = count($tokens);
	$start = 0;
	for ($i = 0; $i <= $count; $i++) {
		$text = $i < $count ? $tokens[$i][1] : ';';
		$type = $i < $count ? $tokens[$i][0] : 0;
		if (!in_array($text, array(';', '{', '}'), true) && !in_array($type, array(T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_INLINE_HTML), true)) {
			continue;
		}
		// One statement: tokens $start to $i - 1.
		$printed = $start > 0 && $tokens[$start - 1][0] === T_OPEN_TAG_WITH_ECHO;
		$markup = $printed;
		$places = array();
		$calls = array();   // one per open bracket: is it a call's
		if ($i > $start) {
			for ($j = $start; $j < $i; $j++) {
				$t = $tokens[$j][1];
				if (!in_array(true, $calls, true) && (($tokens[$j][0] === T_ECHO && $is_page)
						|| (in_array($tokens[$j][0], array(T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE), true) && preg_match('#</?[a-z]|&(lt|gt|nbsp|mdash|middot);#i', $t)))) {
					$markup = true;
				}
				if ($t === '(' || $t === '[') {
					$before = $j > $start ? $tokens[$j - 1] : array(0, '', 0);
					$grouping = $t === '(' && ($before[0] === 0 ? $before[1] !== ']' && $before[1] !== ')' : in_array($before[0], array(T_ECHO, T_PRINT, T_RETURN, T_STRING_CAST, T_COALESCE, T_CONCAT_EQUAL), true));
					$calls[] = !$grouping;
				} elseif ($t === ')' || $t === ']') {
					array_pop($calls);
				} elseif ($tokens[$j][0] === T_VARIABLE && isset($kept[$t]) && !in_array(true, $calls, true)
						&& in_array(trim($tokens[$j + 1][1] ?? ';'), array('.', ';', ',', ')', ':', '?>', '??'), true)) {
					$places[] = $tokens[$j][2] . ': ' . $t;
				} elseif ($tokens[$j][0] === T_OBJECT_OPERATOR && !in_array(true, $calls, true) && ($tokens[$j + 2][1] ?? '') === '(') {
					$name = $tokens[$j + 1][1];
					$column = '';
					if ($name === 'get' && $tokens[$j + 3][0] === T_CONSTANT_ENCAPSED_STRING && ($tokens[$j + 4][1] ?? '') === ')') {
						$column = trim($tokens[$j + 3][1], '\'"');
						$after = $tokens[$j + 5][1] ?? ';';
					} elseif (in_array($name, PT_NAME_METHODS, true) && ($tokens[$j + 3][1] ?? '') === ')') {
						$after = $tokens[$j + 4][1] ?? ';';
					} else {
						continue;
					}
					if ($column !== '' && !isset($text_columns[$column])) {
						continue;
					}
					if (trim($after) === '' || in_array(trim($after), array('.', ';', ',', ')', ':', '?>', '??'), true) || $j + ($column !== '' ? 5 : 4) >= $i) {
						$places[] = $tokens[$j][2] . ': ' . $name . '(' . $column . ')';
					}
				}
			}
		}
		if ($markup) {
			$found = array_merge($found, $places);
		} elseif ($i > $start + 2 && $tokens[$start][0] === T_VARIABLE && $tokens[$start + 1][1] === '=') {
			$into = $tokens[$start][1];
			if ($places) {
				$kept[$into] = true;
			} elseif (in_array($into, array_column(array_slice($tokens, $start + 2, $i - $start - 2), 1), true)) {
				unset($kept[$into]);   // made from itself by a call: $name = htmlspecialchars($name)
			}
		}
		$start = $i + 1;
	}
	return $found;
};

section('What the walk sees');
$seen = function (string $code) use ($bare): int { return count($bare("<?php\n" . $code, true)); };
check($seen('echo "<p>" . $u->display_name() . "</p>";') === 1, 'a name joined into markup');
check($seen('$items[] = "<b>x</b>" . $file->get("fil_title");') === 1, 'a column joined into markup that is kept');
check($seen('echo ($u ? $u->display_name() : "") . "<br>";') === 1, 'a name inside a choice');
check(count($bare('<h1><?php echo $p->get("pro_name"); ?></h1>', true)) === 1 && count($bare('<h1><?= $p->get("pro_name") ?></h1>', false)) === 1, 'a column printed between HTML');
check($seen('$n = $u->display_name(); if ($n) { echo "<p>" . $n . "</p>"; }') === 1, 'a name kept in a variable first');
check($seen('$n = $u->display_name(); $n = htmlspecialchars($n); echo "<p>" . $n . "</p>";') === 0 && $seen('$n = $u->display_name(); echo "<p>" . htmlspecialchars($n) . "</p>";') === 0, 'one escaped on the way, or where it is printed, is left alone');
check($seen('echo "<p>" . htmlspecialchars((string)$u->display_name(), ENT_QUOTES) . "</p>";') === 0, 'an escaped one is left alone');
check($seen('echo "<p>" . ($p->get("pro_name") === "x" ? "a" : "b") . "</p>";') === 0, 'so is one that is only compared');
check($seen('$row[] = $u->key ? $u->display_name() : Markup::of("<em>unknown</em>");') === 0, 'a table cell is escaped by the table');
check($seen('echo "<div>" . $e->get("evt_description") . "</div>";') === 0, 'and a column that holds HTML');

section('The choice of addresses at the checkout');
$typed = new Address(NULL);
foreach (array('usa_address1' => '1 A</option></select><b>x', 'usa_city' => '<i>Town', 'usa_state' => 'PA') as $column => $value) { $typed->set($column, $value); }
$book = new MultiAddress(array('user_id' => 0));
$book->add($typed);
foreach (array('the whole address' => false, 'the street alone' => true) as $which => $short) {
	$choices = implode('', $book->get_address_dropdown_options(null, false, false, '', $short));
	check(substr_count($choices, '<') === 2 && stripos($choices, '1 a&lt;/option&gt;') !== false, 'a typed tag in ' . $which . ' stays text', $choices);
}

section('No page prints a stored text as it is');
$places = array();
foreach ($files as $rel => $src) {
	$is_page = preg_match('#(^|/)(adm|admin|views|theme)/#', $rel) === 1;
	foreach ($bare($src, $is_page) as $place) {
		$places[] = $rel . ':' . $place;
	}
}
check(count($files) > 300, 'the walk read the pages', (string)count($files));
check($places === array(), 'every text column and name is escaped where it is printed', implode("\n", $places));

harness_finish();
