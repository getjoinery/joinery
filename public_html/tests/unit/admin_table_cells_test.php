<?php
/** @joinery-test
 * name: admin_table_cells
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/PublicPageBase.php, public_html/includes/Markup.php, public_html/includes/SessionControl.php, public_html/adm/**, public_html/plugins/**, public_html/includes/**]
 */
/**
 * A table cell is text unless the code that built it says it is HTML.
 *
 * disprow() escapes every cell it is handed and prints a Markup cell as it
 * is, so a stored value (a name, a subject, a requested address) shown in an
 * admin table is never read as markup. The walk below keeps the callers in
 * step: a cell written with a tag in it has to be Markup, and a cell that is
 * only an escaping call would be escaped twice.
 *
 * The last section is the other end of the same report: a visitor event
 * records a page only at an address a browser could have sent.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$row = function (array $cells, array $headers = array('A', 'B', 'C'), array $options = array()) {
	$page = new AdminPage();
	ob_start();
	$page->tableheader($headers, $options);
	ob_end_clean();
	ob_start();
	$page->disprow($cells);
	return (string)ob_get_clean();
};

section('A cell is escaped unless it is Markup');
$html = $row(array('<img src=x onerror=alert(1)>', 'Tom & "Jerry"', "O'Neil"));
check(strpos($html, '<img') === false && strpos($html, '&lt;img src=x onerror=alert(1)&gt;') !== false,
	'a tag in a text cell is shown as text');
check(strpos($html, 'Tom &amp; &quot;Jerry&quot;') !== false, 'an ampersand and quotes are escaped');
check(strpos($html, 'O&#039;Neil') !== false || strpos($html, 'O&apos;Neil') !== false, 'a single quote is escaped');
$html = $row(array(Markup::of('<a href="/x">go</a>'), 12, 3.5));
check(strpos($html, '<a href="/x">go</a>') !== false, 'a Markup cell is printed as built');
check(strpos($html, '>12</td>') !== false && strpos($html, '>3.5</td>') !== false, 'numbers are printed');
$html = $row(array('', NULL, Markup::of('')));
check(substr_count($html, '&nbsp') === 3, 'an empty cell, a NULL cell and an empty Markup cell are blank cells');
$html = $row(array('0', 0, FALSE));
check(strpos($html, '>0</td>') !== false, 'a zero is printed, not blanked', $html);
$html = $row(array("bad \xC3\x28 bytes", 'x', 'y'));
check(strpos($html, 'bad ') !== false && strpos($html, ' bytes') !== false, 'a cell with broken UTF-8 still prints');
check(Markup::of(Markup::of('<b>x</b>')) instanceof Markup && (string)Markup::of(Markup::of('<b>x</b>')) === '<b>x</b>',
	'Markup of a Markup is the same HTML');
$html = $row(array('<i>label</i>', 'v', 'w'), array('Name <b>x</b>', 'B', 'C'));
check(strpos($html, 'data-label="Name x"') !== false, 'the phone label is the header text');

section('Callers: a cell with a tag in it is Markup, and no cell is only an escaping call');
$root = rtrim(PathHelper::getIncludePath(''), '/') . '/';
$files = array();
$markup_files = array();
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($walk as $file) {
	$path = $file->getPathname();
	if (substr($path, -4) !== '.php') {
		continue;
	}
	$rel = substr($path, strlen($root));
	if (preg_match('#^(specs|tests|vendor|cache|uploads|static_files)/|/vendor/|/node_modules/|/tests/#', $rel)
			|| $rel === 'includes/PublicPageBase.php') {
		continue;
	}
	$src = (string)file_get_contents($path);
	if (strpos($src, 'disprow(') !== false) {
		$files[$rel] = $src;
	}
	if (strpos($src, 'Markup::') !== false && $rel !== 'includes/Markup.php') {
		$markup_files[$rel] = $src;
	}
}
check(count($files) > 50, 'the walk found the table pages', count($files) . ' files');

$cell_line = '/array_push\(\s*\$row[a-z_]*\s*,|\$row[a-z_]*\[\]\s*=|disprow\(\s*(array\(|\[)/';
$tag_unmarked = array();
$double = array();
$entity = array();
foreach ($files as $rel => $src) {
	foreach (explode("\n", $src) as $n => $line) {
		if (!preg_match($cell_line, $line)) {
			continue;
		}
		$marked = strpos($line, 'Markup::') !== false;
		if (preg_match('/[\'"]\s*<[a-zA-Z]/', $line) && !$marked) {
			$tag_unmarked[] = $rel . ':' . ($n + 1);
		}
		if (!$marked && preg_match('/[\'"][^\'"]*&(#\d+|[a-zA-Z]+);/', $line)) {
			$entity[] = $rel . ':' . ($n + 1);
		}
		if (preg_match('/(array_push\(\s*\$row[a-z_]*\s*,|\$row[a-z_]*\[\]\s*=)\s*htmlspecialchars\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)\s*\)?;\s*$/', $line)) {
			$double[] = $rel . ':' . ($n + 1);
		}
	}
}
check($tag_unmarked === array(), 'every cell written with a tag is Markup', implode(', ', $tag_unmarked));
check($entity === array(), 'no text cell holds a written entity (it would print as text)', implode(', ', $entity));
check($double === array(), 'no cell is only an htmlspecialchars() call (the table escapes it)', implode(', ', $double));

section('Markup::of() holds finished HTML only, and a Markup::format() pattern is a written string, in every file that uses Markup');
// HTML with a value in it is Markup::format(), which escapes the value. A
// Markup::of() around a concatenation, an interpolated string or a bare
// variable would mark unescaped data as safe.
$bad_of = array();
$bad_format = array();
$of_count = 0;
$format_count = 0;
foreach ($markup_files as $rel => $src) {
	$tokens = token_get_all($src);
	$count = count($tokens);
	for ($i = 0; $i < $count - 3; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || $tokens[$i][1] !== 'Markup'
				|| !is_array($tokens[$i + 1]) || $tokens[$i + 1][0] !== T_DOUBLE_COLON
				|| !is_array($tokens[$i + 2]) || !in_array($tokens[$i + 2][1], array('of', 'format'), true)
				|| $tokens[$i + 3] !== '(') {
			continue;
		}
		$method = $tokens[$i + 2][1];
		$line = $tokens[$i][2];
		// The first argument's tokens at the call's own depth.
		$depth = 1;
		$top = array();
		$why = '';
		for ($j = $i + 4; $j < $count && $depth > 0; $j++) {
			$t = $tokens[$j];
			if ($t === '(' || $t === '[') { $depth++; }
			elseif ($t === ')' || $t === ']') { $depth--; if ($depth === 0) { break; } }
			if ($depth === 1) {
				if ($t === ',') { break; }
				if ($t === '.') { $why = 'a concatenation'; }
				if ($t === '"' || (is_array($t) && in_array($t[0], array(T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC), true))) { $why = 'an interpolated string'; }
				if (!is_array($t) || !in_array($t[0], array(T_WHITESPACE, T_COMMENT), true)) { $top[] = $t; }
			}
		}
		if ($method === 'of') {
			$of_count++;
			if ($why === '' && count($top) === 1 && is_array($top[0]) && $top[0][0] === T_VARIABLE) {
				$why = 'a bare variable';
			}
			if ($why !== '') {
				$bad_of[] = "$rel:$line ($why)";
			}
		} else {
			$format_count++;
			// The pattern is HTML the page wrote: written strings (joined
			// over lines with a dot), and nothing else.
			$written = $top !== array();
			foreach ($top as $t) {
				if ($t !== '.' && !(is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING)) {
					$written = false;
				}
			}
			if (!$written) {
				$bad_format[] = "$rel:$line";
			}
		}
	}
}
check($of_count > 0, 'the walk read the Markup::of() calls', (string)$of_count);
check($bad_of === array(), 'no Markup::of() holds HTML joined to a value', implode(', ', $bad_of));
check($format_count > 0 && $bad_format === array(), 'every Markup::format() pattern is written strings only', implode(', ', $bad_format));

section('Markup::format() escapes what it is handed');
check((string)Markup::format('<a href="/u?id=%d">%s</a>', '7x', '<Tom & "Jerry">') === '<a href="/u?id=7">&lt;Tom &amp; &quot;Jerry&quot;&gt;</a>',
	'a text argument is escaped, and %d takes a number');
check((string)Markup::format('%s %.1f%%', Markup::of('<b>k</b>'), 2.5) === '<b>k</b> 2.5%', 'a Markup argument and a number go in as they are');
check((string)Markup::format("<i title='%s'>x</i>", "a'b") === "<i title='a&#039;b'>x</i>", 'a single quote is escaped for an attribute');
check((string)Markup::join(array('a<b', Markup::of('<i>x</i>')), Markup::of('<br>')) === 'a&lt;b<br><i>x</i>', 'join escapes text pieces and keeps Markup pieces');
check((string)Markup::join(array('a', 'b'), ' & ') === 'a &amp; b', 'join escapes a text separator');

section('A visitor event records only an address a browser could have sent');
foreach (array('/', '/login', '/blog/a-post', '/page/caf%C3%A9', "/it's", '/a/b.c_d~e') as $ok) {
	check(SessionControl::is_recordable_page($ok), "recorded: $ok");
}
foreach (array(
	'/<b>x</b>/login'      => 'a tag',
	'/a"b'                 => 'a double quote',
	'/a`b'                 => 'a backtick',
	'/a b'                 => 'a space',
	"/a\tb"                => 'a tab',
	"/caf\xC3\xA9"         => 'raw non-ASCII',
	'login'                => 'no leading slash',
	'/' . str_repeat('a', 254) => 'too long',
) as $bad => $why) {
	check(!SessionControl::is_recordable_page($bad), "not recorded: $why");
}
check(!SessionControl::is_recordable_page(NULL), 'not recorded: no address value');

harness_finish();
