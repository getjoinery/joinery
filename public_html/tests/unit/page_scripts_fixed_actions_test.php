<?php
/** @joinery-test
 * name: page_scripts_fixed_actions
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [public_html/tests/unit/page_scripts_fixed_actions.mjs, public_html/tests/lib/mini_dom.mjs]
 * timeout: 60
 */
/**
 * What a page's script may call stands in the script. A script that serves
 * several API actions has a fixed list of them, each with the fields it sends;
 * the page only says which one, and a name that is not on the list is not asked.
 * docs/api.md § Calling the API from page JavaScript states the rule.
 *
 * Two halves:
 *   - the scripts themselves, run under node in a stand-in page
 *     (page_scripts_fixed_actions.mjs): each asks what is on its list and
 *     nothing else, and a plugin's own script can add a line to it;
 *   - every script and page source of the tree is read: none takes the action or
 *     address it calls from a data- attribute, directly or through a variable.
 *
 * Runs offline, no DB: it reads files and never includes them.
 * Run: php tests/unit/page_scripts_fixed_actions_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getIncludePath('');

section('Each script asks what is on its list');
exec('node ' . escapeshellarg(__DIR__ . '/page_scripts_fixed_actions.mjs') . ' ' . escapeshellarg($root) . ' 2>&1', $lines, $code);
$read = 0;
foreach ($lines as $line) {
	if (preg_match('/^(PASS|FAIL): (.*)$/', $line, $m)) {
		$read++;
		check($m[1] === 'PASS', $m[2]);
	}
}
check($read > 40 && in_array($code, array(0, 1), true) && preg_match('/^(all passed|\d+ failed)$/', (string)end($lines)),
	'the run came to its end (' . $read . ' checks)', implode("\n", array_slice($lines, -12)));

/**
 * Calls in one source whose action or address comes from a data- attribute,
 * line => argument. A value looked up with listed() is the script's own.
 */
function actions_from_the_page(string $text): array {
	$attribute = '/\.dataset\b|getAttribute\(\s*["\']data-/';
	$word = function (string $name) { return '/(?<![\w$])' . preg_quote($name, '/') . '(?![\w$(])/'; };
	// Strings out, and what is encoded into a query string: neither names a variable that picks the address.
	$words = function (string $code) { return preg_replace(array('/\'[^\'\n]*\'|"[^"\n]*"/', '/encodeURIComponent\([^()]*\)/'), "''", $code); };

	// The names of variables and properties an attribute's value ends up in, read downwards.
	preg_match_all('/([\w$]+)\s*=(?![=>])\s*([^;]{1,400}?);/', $text, $set, PREG_SET_ORDER);
	$from = array();
	foreach ($set as list(, $name, $value)) {
		if (strpos($value, 'listed(') !== false) {
			continue;
		}
		$named = $words($value);
		if (preg_match($attribute, $value) || array_filter(array_keys($from), function ($f) use ($word, $named) { return preg_match($word($f), $named); })) {
			$from[$name] = true;
		}
	}

	$found = array();
	preg_match_all('/\b(?:(?:joineryApi|api)\.(?:post|postForm)|fetch)\(\s*([^,()]*(?:\([^()]*\))?[^,()]*)/', $text, $calls, PREG_OFFSET_CAPTURE);
	foreach ($calls[1] as list($argument, $at)) {
		// A parameter of the function the call stands in is that function's own.
		$params = preg_match_all('/function\s*\w*\s*\(([^)]*)\)/', substr($text, 0, $at), $f) ? preg_split('/[\s,]+/', end($f[1])) : array();
		$named = $words($argument);
		$hit = preg_match($attribute, $argument) || array_filter(array_diff(array_keys($from), $params), function ($n) use ($word, $named) { return preg_match($word($n), $named); });
		if ($hit) {
			$found[substr_count($text, "\n", 0, $at) + 1] = trim($argument);
		}
	}
	return $found;
}

section('The reading of a source');
check(count(actions_from_the_page("joineryApi.post(el.dataset.feed, {});")) === 1, 'an attribute given straight to a call is found');
check(count(actions_from_the_page("this.feed = root.dataset.feed || '';\nvar base = cut(this.feed);\njoineryApi.post(base, {});")) === 1, 'and one that goes through variables');
check(actions_from_the_page("this.feed = listed(ACTIONS, root.dataset.feed);\njoineryApi.post(this.feed, {});") === array(), 'a name looked up on the list is not');
check(actions_from_the_page("function go(action) { return api.post(action, {}); }\nvar action = b.dataset.action;") === array(), 'nor is the parameter of a function that happens to have the same name');
check(actions_from_the_page("var id = row.dataset.id;\nfetch('/files/list?id=' + encodeURIComponent(id));") === array(), 'nor is a value sent along in the query string');

/** file => the arguments that may stand there. */
$allowed = array(
	// The page names the plugin that offers calls; the action is that plugin's call_start, always.
	'plugins/messenger/assets/js/messenger.js' => array("callPlugin + '/call_start'"),
);

section('No script takes what it calls from the page');
$sources = 0;
$bad = array();
foreach (array('assets', 'views', 'adm', 'theme', 'plugins', 'includes') as $top) {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $top, FilesystemIterator::SKIP_DOTS)) as $file) {
		$path = substr($file->getPathname(), strlen($root));
		if (!preg_match('/(?<!\.min)\.js$|\.php$/', $path) || preg_match('#/(tests|vendor|node_modules)/#', $path)) {
			continue;
		}
		$text = (string)file_get_contents($root . $path);
		if (!preg_match('/\.(?:post|postForm)\(|\bfetch\(/', $text)) {
			continue;
		}
		$sources++;
		foreach (array_diff(actions_from_the_page($text), $allowed[$path] ?? array()) as $line => $argument) {
			$bad[] = $path . ':' . $line . ': ' . $argument;
		}
	}
}
check($sources > 60, 'the scan read the sources that call something (' . $sources . ')');
check($bad === array(), 'every action and address is the script\'s own', implode("\n", $bad));

harness_finish();
