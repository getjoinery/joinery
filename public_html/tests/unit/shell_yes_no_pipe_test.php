<?php
/** @joinery-test
 * name: shell_yes_no_pipe
 * tier: safe
 * env: any
 * needs: []
 * covers: [maintenance_scripts/**.sh, public_html/**.sh]
 */
/**
 * A script under `set -o pipefail` never asks a yes or no with a pipe into grep -q.
 *
 * grep -q (and grep -m) stops reading at its match. Whatever feeds it may still be
 * writing: it is killed by SIGPIPE, pipefail makes that the pipe's result, and a line
 * that was found reads as not found. It happens now and then, and more on a busy machine.
 * A restore once deleted folders it had just restored that way.
 *
 * Read directly, only grep answers:
 *     grep -q X <<< "$list"          grep -q X < <(command)
 *
 * The setting reaches a file that such a script loads (source, .), so those are read too.
 *
 * Run: php tests/unit/shell_yes_no_pipe_test.php
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

/** The lines of $source, by number, that pipe into a grep that stops at its match. */
function syn_piped_questions(string $source): array {
	$found = array();
	foreach (explode("\n", $source) as $i => $line) {
		if (preg_match('/^\s*#/', $line)) continue;
		if (preg_match('/(?<!\|)\|&?\s*(?:(?:sudo|command|env|\$\{?SUDO\}?|\w+=\S*)\s+(?:-n\s+)?)*[ef]?grep\s+(?:-{1,2}[A-Za-z][\w=-]*\s+)*(?:-[A-Za-z]*q|--quiet|--silent|-[A-Za-z]*m\s*\d|--max-count)/', $line)) {
			$found[$i + 1] = trim($line);
		}
	}
	return $found;
}

/** Does this script turn pipefail on for itself, not only inside a ( ... ) of its own? */
function syn_sets_pipefail(string $source): bool {
	return preg_match('/^set\s+(?:[-+]\w+\s+)*-\w*o\s+pipefail\b/m', $source) === 1;
}

/** The scripts of $sources (path => text) that run under pipefail: those that set it, and what they load. */
function syn_under_pipefail(array $sources): array {
	$by_name = array();
	foreach ($sources as $path => $text) $by_name[basename($path)][] = $path;
	$todo = array_keys(array_filter($sources, 'syn_sets_pipefail'));
	$under = array();
	while ($todo) {
		$path = array_pop($todo);
		if (isset($under[$path])) continue;
		$under[$path] = true;
		preg_match_all('/^(?!\s*#).*?(?:^|[\s;&|({])(?:source|\.)\s+["\']?[^\s"\';]*?([\w.-]+\.sh)\b/m', $sources[$path], $m);
		foreach ($m[1] as $name) foreach ($by_name[$name] ?? array() as $loaded) $todo[] = $loaded;
	}
	return array_keys($under);
}

section('Why: under pipefail a found line can read as not found');
// More than a pipe holds (64 KB), with the match first: what feeds grep is always still writing.
$ask = function (string $question): string {
	return trim((string)shell_exec('bash -c ' . escapeshellarg('set -o pipefail; list="first"$\'\n\'"$(seq 1 30000)"; if ' . $question . '; then echo found; else echo missed; fi') . ' 2>/dev/null'));
};
check($ask('printf "%s\n" "$list" | grep -qx first') === 'missed', 'piped into grep -q, the first line of a long list is missed');
check($ask('grep -qx first <<< "$list"') === 'found' && $ask('grep -qx first < <(printf "%s\n" "$list")') === 'found', 'read directly, either way, it is found');
check($ask('grep -qx nowhere <<< "$list"') === 'missed' && $ask('grep -qx nowhere < <(printf "%s\n" "$list")') === 'missed', 'and what is not in the list is not');

section('What this test catches');
foreach (array('printf \'%s\n\' "$x" | grep -qxF -- "$y" && continue', 'a | b | grep -Eq "x"', '    | grep -v -q x; then', 'a | sudo grep --quiet x', 'v="$(a | grep -m1 x)"', 'a | LC_ALL=C grep -q x') as $line) {
	check(count(syn_piped_questions($line)) === 1, 'caught: ' . $line);
}
foreach (array('grep -q x <<< "$y"', 'grep -q x < <(a | b)', 'a || grep -q x file', '# a | grep -q x', 'a | grep -c x', 'a | grep "-q x"', 'a | grep -v x') as $line) {
	check(!syn_piped_questions($line), 'fine: ' . $line);
}
$under = syn_under_pipefail(array('t/a.sh' => "set -euo pipefail\n. \"\$DIR/_b.sh\"\n", 't/_b.sh' => "source \"\${HERE}/_c.sh\"\n", 't/_c.sh' => "x\n",
	't/plain.sh' => "set -e\n( set -o pipefail; a | b )\n", 't/_d.sh' => "x\n", 't/said.sh' => "set -u\n# . _d.sh\n"));
sort($under);
check($under === array('t/_b.sh', 't/_c.sh', 't/a.sh'), 'a script that sets it, what it loads and what that loads; not one that sets it in a ( ... )', implode(', ', $under));

section('No script does it');
$site = PathHelper::getSiteRoot();
$sources = array();
foreach (array('maintenance_scripts', 'public_html') as $tree) {
	$into = function (SplFileInfo $f): bool {
		return $f->isDir() ? !$f->isLink() && !in_array($f->getFilename(), array('vendor', 'node_modules', '.git', 'uploads', 'static_files', 'specs'), true)
			: $f->getExtension() === 'sh';
	};
	foreach (is_dir("$site/$tree") ? tree_walk("$site/$tree", RecursiveIteratorIterator::LEAVES_ONLY, $into) : array() as $path => $file) {
		if (is_file((string)$path)) $sources[substr((string)$path, strlen($site) + 1)] = (string)@file_get_contents((string)$path);
	}
}
$under = syn_under_pipefail($sources);
check(count($sources) > 50 && count($under) > 20, 'the scripts are found', count($sources) . ' scripts, ' . count($under) . ' under pipefail');
$wrong = array();
foreach ($under as $path) foreach (syn_piped_questions($sources[$path]) as $n => $line) $wrong[] = "$path:$n: " . substr($line, 0, 120);
check(!$wrong, 'none pipes into a grep that stops at its match: read it directly, <<< "$list" or < <(command)', implode("\n", $wrong));

harness_finish();
