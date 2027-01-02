<?php
/** @joinery-test
 * name: logic_access_agreement
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/logic/*_logic.php, public_html/plugins/**logic/*_logic.php, public_html/theme/**logic/*_logic.php]
 */
/**
 * A logic file states who may call it in two places, and they agree.
 *
 * Its descriptor declares a level ('auth' => ['min_user_permission' => N]),
 * which the API reads and enforces before the function runs. A page calls the
 * function directly, so there the only check is the one typed inside it:
 * $session->check_permission(N). Raise one and forget the other, and the API
 * refuses a person the page lets in, or the reverse.
 *
 * The rule: the lowest level a function asks for by check_permission() is the
 * level its descriptor declares. A function may ask for more further down, for
 * one branch; it may not ask for less than it declares, or declare less than
 * the least it asks for. A level that is not a plain number on either side
 * (a constant, a call) is not read. A file with no descriptor, or whose
 * function never calls check_permission(), has one statement and nothing to
 * disagree with.
 *
 * And a descriptor that asks no right of an API key ('capability' => null) says
 * who calls it without one: a signed-in browser page (requires_browser_session)
 * or anybody at all (allow_guest).
 *
 * Runs offline, no DB: it reads files and never includes them.
 * Run: php tests/unit/logic_access_agreement_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getIncludePath('');

/** Every logic file in core, the plugins and the themes, by path under the web root. */
function agreement_logic_files(string $root): array {
	$out = array_merge(
		glob($root . 'logic/*_logic.php') ?: array(),
		glob($root . 'plugins/*/logic/*_logic.php') ?: array(),
		glob($root . 'theme/*/logic/*_logic.php') ?: array()
	);
	sort($out);
	return $out;
}

/**
 * What one logic file says, or null when it has no descriptor:
 *   'declared' the descriptor's level, or null when it is not a plain number
 *   'asked'    every plain-number level its function passes check_permission()
 *   'keyless'  whether it asks no right of an API key and does not say who calls without one
 */
function agreement_read(string $path): ?array {
	$name = basename($path, '.php');
	$text = (string)file_get_contents($path);
	if (!preg_match('/function\s+' . preg_quote($name, '/') . '_descriptor\s*\(/', $text, $m, PREG_OFFSET_CAPTURE)) {
		return null;
	}
	$body = substr($text, 0, $m[0][1]);
	$descriptor = substr($text, $m[0][1]);
	// The descriptor ends where the next top-level function starts.
	if (preg_match('/\n(?:function|class)\s/', $descriptor, $next, PREG_OFFSET_CAPTURE, 1)) {
		$descriptor = substr($descriptor, 0, $next[0][1]);
	}
	$declared = null;
	if (preg_match('/[\'"]min_user_permission[\'"]\s*=>\s*(\d+)\s*[,\])]/', $descriptor, $d)) {
		$declared = (int)$d[1];
	}
	$asked = array();
	if (preg_match_all('/->check_permission\(\s*(\d+)\s*[,)]/', $body, $all)) {
		$asked = array_map('intval', $all[1]);
	}
	$keyless = preg_match('/[\'"]capability[\'"]\s*=>\s*null\b/i', $descriptor)
		&& !preg_match('/[\'"](?:requires_browser_session|allow_guest)[\'"]\s*=>\s*true\b/i', $descriptor);
	return array('declared' => $declared, 'asked' => $asked, 'keyless' => $keyless);
}

section('Each logic file\'s typed level is its declared level');

$files = agreement_logic_files($root);
check(count($files) > 100, 'logic files were found', count($files) . ' files');

$compared = 0;
$disagree = array();
foreach ($files as $path) {
	$read = agreement_read($path);
	if ($read === null || $read['declared'] === null || !$read['asked']) {
		continue;
	}
	$compared++;
	$least = min($read['asked']);
	if ($least !== $read['declared']) {
		$disagree[] = substr($path, strlen($root)) . ': declares ' . $read['declared']
			. ', check_permission(' . $least . ')';
	}
}

check($compared > 20, 'files with both statements were compared', $compared . ' compared');
check(!$disagree, 'no file asks for a different level than it declares', implode('; ', $disagree));

section('An action that asks no right of an API key says who calls it');

$keyless = array();
foreach (array_merge($files, glob($root . '{adm,plugins/*/admin}/logic/*_logic.php', GLOB_BRACE) ?: array()) as $path) {
	if (agreement_read($path)['keyless'] ?? false) {
		$keyless[] = substr($path, strlen($root));
	}
}
check(!$keyless, 'each is for a signed-in browser page, or for anybody', implode(', ', $keyless));

section('The reader sees a disagreement');

$scratch = harness_scratch_dir();
$sample = $scratch . '/sample_logic.php';
file_put_contents($sample, "<?php\nfunction sample_logic(array \$input) {\n\t\$session->check_permission(0);\n"
	. "\tif (\$x) { \$session->check_permission(8); }\n}\n"
	. "function sample_logic_descriptor(): array {\n\treturn ['auth' => ['min_user_permission' => 5]];\n}\n");
$read = agreement_read($sample);
check($read !== null && $read['declared'] === 5, 'declared level is read');
check($read !== null && $read['asked'] === array(0, 8), 'every typed level is read');

foreach (array('' => true, "'requires_browser_session' => true, " => false, "'allow_guest' => true, " => false, "'allow_guest' => false, " => true) as $who => $seen) {
	file_put_contents($sample, "<?php\nfunction sample_logic_descriptor(): array {\n\treturn ['auth' => ['capability' => null, " . $who . "'min_user_permission' => 5]];\n}\n");
	check(agreement_read($sample)['keyless'] === $seen, 'no right asked, ' . ($who === '' ? 'nobody named' : trim($who, ', ')) . ($seen ? ': seen' : ': fine'));
}

$plain = $scratch . '/plain_logic.php';
file_put_contents($plain, "<?php\nfunction plain_logic(array \$input) {\n\t\$session->check_permission(0);\n}\n");
check(agreement_read($plain) === null, 'a file with no descriptor is not compared');

harness_finish();
