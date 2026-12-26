<?php
/** @joinery-test
 * name: last_publisher
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/plugins/server_manager/includes/publish_upgrade.php, public_html/plugins/server_manager/includes/*Publisher.php, public_html/plugins/server_manager/includes/UpgradeRetention.php, public_html/includes/*Publisher.php, public_html/includes/Release*.php, public_html/includes/DeploymentHelper.php, public_html/utils/create_install_sql.php]
 */
/**
 * The publisher the LAST RELEASE signed still runs on this tree.
 *
 * The agent runs publish_upgrade.php only as a release signed it, so the next
 * release is built by the last one's publisher with this tree's classes and
 * scripts (joinery-agent primitives/signed_copy.go). A change to the publisher
 * and to something it calls, made together, therefore breaks the next publish:
 * 0.8.811's first one stopped at create_install_sql.php (build, 2026-12-26).
 *
 * This reads the last release commit's publisher and asks this tree for every
 * class method it calls, with the number of arguments it passes, and for every
 * script it starts. That create_install_sql.php takes its call is run in
 * tests/core/install_sql_deterministic_test.php.
 *
 * Run: php plugins/server_manager/tests/last_publisher_test.php
 */

require_once(dirname(__DIR__, 3) . '/tests/lib/harness.php');
harness_boot();

const LP_PUBLISHER = 'public_html/plugins/server_manager/includes/publish_upgrade.php';

/** Each Class::method( in the source: array(class, method, number of arguments, line); null arguments when one is unpacked. */
function lp_calls(string $source): array {
	$tokens = array_values(array_filter(token_get_all($source), function ($t) {
		return !is_array($t) || !in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true);
	}));
	$calls = array();
	foreach ($tokens as $i => $t) {
		if (!is_array($t) || $t[0] !== T_DOUBLE_COLON || !is_array($tokens[$i - 1]) || $tokens[$i - 1][0] !== T_STRING
			|| !is_array($tokens[$i + 1]) || $tokens[$i + 1][0] !== T_STRING || $tokens[$i + 2] !== '(') {
			continue;
		}
		$depth = 0;
		$commas = 0;
		$unpacked = false;
		$last = '(';
		for ($j = $i + 2; isset($tokens[$j]); $j++) {
			$text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
			if (in_array($text, array('(', '[', '{', '${', '{$'), true)) {
				$depth++;
			} elseif (in_array($text, array(')', ']', '}'), true)) {
				if (--$depth === 0) { break; }
			} elseif ($depth === 1 && $text === ',') {
				$commas++;
			} elseif ($depth === 1 && $text === '...') {
				$unpacked = true;
			}
			$last = $text;
		}
		$count = $last === '(' ? 0 : $commas + ($last === ',' ? 0 : 1);
		$calls[] = array($tokens[$i - 1][1], $tokens[$i + 1][1], $unpacked ? null : $count, $t[2]);
	}
	return $calls;
}

/** Why this tree cannot answer that call, or '' when it can. */
function lp_refusal(string $class, string $method, ?int $count): string {
	if (!class_exists($class)) {
		return 'no such class';
	}
	if (!method_exists($class, $method)) {
		return 'no such method';
	}
	$m = new ReflectionMethod($class, $method);
	if (!$m->isPublic() || !$m->isStatic()) {
		return 'not public and static';
	}
	if ($count !== null && ($count < $m->getNumberOfRequiredParameters() || (!$m->isVariadic() && $count > $m->getNumberOfParameters()))) {
		return "takes {$m->getNumberOfRequiredParameters()} to {$m->getNumberOfParameters()} arguments, is given {$count}";
	}
	return '';
}

section('The reader itself');

$sample = lp_calls('<?php ReleaseCommit::head($r); A::b(); C::d(1, array(2, 3), f(4, 5),); E::g(...$x); $o->h(1); K::CONST_ONLY;');
check($sample === array(array('ReleaseCommit', 'head', 1, 1), array('A', 'b', 0, 1), array('C', 'd', 3, 1), array('E', 'g', null, 1)),
	'it reads each call and counts its arguments', json_encode($sample));
check(lp_refusal('ReleaseCommit', 'head', 1) === '' && lp_refusal('ReleaseCommit', 'head', 0) !== '' && lp_refusal('ReleaseCommit', 'head', 2) !== ''
	&& lp_refusal('ReleaseCommit', 'noSuchMethod', 1) !== '' && lp_refusal('NoSuchClassAnywhere', 'x', 0) !== '',
	'too few, too many, a missing method and a missing class are each refused');

section('The last release\'s publisher on this tree');

$root = dirname(PathHelper::getRootDir());
$log = ReleaseCommit::git($root, array('log', '-1', '--extended-regexp', '--grep=^Release [0-9]+\\.[0-9]+\\.[0-9]+$', '--format=%H %s'));
if ($log['exit'] !== 0 || !preg_match('/^([0-9a-f]{40}) (Release \S+)$/', trim($log['out'][0] ?? ''), $m)) {
	harness_skip('the last release\'s publisher', 'this tree has no git history with a release in it');
	harness_finish();
}
$shown = ReleaseCommit::git($root, array('show', $m[1] . ':' . LP_PUBLISHER));
$source = implode("\n", $shown['out']);
$calls = $shown['exit'] === 0 ? lp_calls($source) : array();
check(count($calls) > 40, "{$m[2]}'s publisher is read", count($calls) . ' calls');

$refused = array();
foreach ($calls as list($class, $method, $count, $line)) {
	$why = lp_refusal($class, $method, $count);
	if ($why !== '') {
		$refused[] = "{$class}::{$method}() at line {$line}: {$why}";
	}
}
check($refused === array(), 'every class method it calls is here and takes the arguments it gives (keep the old form until a release has carried the new publisher)',
	implode(' | ', $refused));

// A constant that is gone stops the publisher as a missing method does.
preg_match_all('/\b([A-Z][A-Za-z0-9]+)::([A-Z][A-Z0-9_]*)\b(?!\s*\()/', $source, $constants);
$gone = array_filter(array_unique($constants[0]), function ($name) { return !defined($name); });
check($constants[0] !== array() && $gone === array(), 'every class constant it reads is here', implode(', ', $gone));

preg_match_all('~\'/((?:public_html|maintenance_scripts)/[A-Za-z0-9_/.-]+\.(?:php|sh))\'~', $source, $scripts);
$missing = array_filter(array_unique($scripts[1]), function ($rel) use ($root) { return !is_file($root . '/' . $rel); });
check($scripts[1] !== array() && $missing === array(), 'every script it starts is here', implode(', ', $missing));

harness_finish();
