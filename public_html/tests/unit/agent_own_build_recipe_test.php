<?php
/** @joinery-test
 * name: agent_own_build_recipe
 * tier: safe
 * env: any
 * needs: []
 * covers: [includes/GoBinaryPublisher.php, plugins/server_manager/includes/AgentDistPublisher.php]
 */
/**
 * The agent that builds itself (its own_build.go, the word build_own_agent)
 * compiles with the publisher's recipe, word for word.
 *
 * On the site that writes new releases, the agent builds itself from its
 * source ahead of a publish, and the publish then compiles the same source
 * for the release. The two are the same bytes only while both use the same
 * compiler, the same environment and the same flags. Where they differ, the
 * site's own agent is a build no release holds: it gives way to the release's
 * build at the next update, a restart nobody asked for, and a release whose
 * agent was never run before it shipped.
 *
 * The recipe is written twice on purpose (the agent cannot call PHP and the
 * publisher cannot call the agent), so this holds the two copies together:
 * each list in own_build.go against the command GoBinaryPublisher and
 * AgentDistPublisher write.
 *
 * It reads the agent source, which lives outside the repository
 * (AgentDistPublisher::sourcePath()). covers cannot name it; the runner sees
 * that this test reads it (coverage_reads_agent()).
 *
 * Run: php tests/unit/agent_own_build_recipe_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$src = rtrim((string)AgentDistPublisher::sourcePath(), '/');
if (!is_file($src . '/own_build.go')) {
	harness_skip('the agent\'s own build recipe', 'no agent source with own_build.go on this box');
	harness_finish();
	return;
}
$go = (string)file_get_contents($src . '/own_build.go');

/** A Go list of strings, by its name: `name = []string{ "a", "b" }`. */
$go_list = function ($name) use ($go) {
	if (!preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*\[\]string\{(.*?)\}/s', $go, $m)) { return null; }
	preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $m[1], $mm);
	return $mm[1];
};
/** A Go string constant, by its name: `name = "value"`. */
$go_string = function ($name) use ($go) {
	return preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/', $go, $m) ? $m[1] : null;
};
/** A Go pattern, by its name: name = regexp.MustCompile(`...`). */
$go_pattern = function ($name) use ($go) {
	return preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*regexp\.MustCompile\(`([^`]*)`\)/', $go, $m) ? $m[1] : null;
};
/** PHP source with its string concatenations joined, so a command reads as one string. */
$joined = function ($path) {
	return preg_replace("/'\\s*\\.\\s*'/", '', (string)file_get_contents(PathHelper::getIncludePath($path)));
};
$publisher = $joined('includes/GoBinaryPublisher.php');
$publisher_as_written = (string)file_get_contents(PathHelper::getIncludePath('includes/GoBinaryPublisher.php'));
$agent_publisher = $joined('plugins/server_manager/includes/AgentDistPublisher.php');

section('The lists are there to read');

$base = $go_list('ownBuildBaseEnv');
$fetch_env = $go_list('ownBuildFetchEnv');
$fetch_args = $go_list('ownBuildFetchArgs');
$compile_env = $go_list('ownBuildCompileEnv');
$compile_args = $go_list('ownBuildCompileArgs');
$ldflags = $go_string('ownBuildLdflags');
check($base && $fetch_env && $fetch_args && $compile_env && $compile_args && $ldflags,
	'own_build.go names its environment, its arguments and its flags as lists this test can read',
	json_encode(array($base, $fetch_env, $fetch_args, $compile_env, $compile_args, $ldflags)));
$base = (array)$base; $fetch_env = (array)$fetch_env; $fetch_args = (array)$fetch_args;
$compile_env = (array)$compile_env; $compile_args = (array)$compile_args; $ldflags = (string)$ldflags;

section('What a command run as the build account starts with');

check('/usr/bin/env -i ' . implode(' ', $base) === GoBinaryPublisher::ACCOUNT_ENV,
	'the agent starts its commands with the publisher\'s environment and nothing of root\'s',
	implode(' ', $base) . ' against ' . GoBinaryPublisher::ACCOUNT_ENV);

section('Fetching the official Go');

$fetch = 'env HOME=%s GOMODCACHE=%s ' . implode(' ', $fetch_env) . ' GOTOOLCHAIN=%s %s ' . implode(' ', $fetch_args) . ' 2>&1';
check(strpos($publisher, $fetch) !== false,
	'the fetch names the same checksum database, proxy and settings as GoBinaryPublisher::officialGo(), in its order', $fetch);
check(strpos($go, '"/golang.org/toolchain@v0.0.1-" + pinned + "."') !== false
	&& strpos($publisher_as_written, "'/golang.org/toolchain@v0.0.1-' . \$pinned . '.'") !== false,
	'both take only a Go that sits where a fetched official toolchain is unpacked');
check($go_pattern('ownBuildToolchainLine') === '(?m)^toolchain\s+(go\d+\.\d+(?:\.\d+)?)\s*$'
	&& strpos($publisher, "'/^toolchain\\s+(go\\d+\\.\\d+(?:\\.\\d+)?)\\s*\$/m'") !== false,
	'both read the pinned version from go.mod\'s toolchain line by the same pattern', (string)$go_pattern('ownBuildToolchainLine'));
check(array($go_string('ownBuildGoA'), $go_string('ownBuildGoB')) === array('/usr/bin/go', '/usr/local/go/bin/go')
	&& strpos($publisher, "array('/usr/bin/go', '/usr/local/go/bin/go')") !== false
	&& preg_match('/ownBuildDownloaders\s*=\s*\[\]string\{ownBuildGoA, ownBuildGoB\}/', $go) === 1,
	'both look for a Go to fetch with in the same two places, in the same order');

section('Compiling');

$build = 'cd %s && env HOME=%s GOCACHE=%s GOMODCACHE=%s ' . implode(' ', $compile_env) . ' GOARCH=%s %s '
	. implode(' ', $compile_args) . ' -ldflags %s -o %s . 2>&1';
check(strpos($publisher, $build) !== false,
	'the compile has the same environment and the same arguments as GoBinaryPublisher::goBuild(), in its order', $build);
check(strpos($go, 'filepath.Join(cache, "gocache")') !== false && strpos($go, 'filepath.Join(cache, "gomodcache")') !== false
	&& strpos($publisher, "\$cache_root . '/gocache'") !== false && strpos($publisher, "\$cache_root . '/gomodcache'") !== false,
	'both keep the build cache and the module cache in the same two folders of the cache');
check(strpos($agent_publisher, "sprintf('" . $ldflags . "',") !== false,
	'the version and the three key lists go into the binary under the names AgentDistPublisher::buildBinary() gives them', $ldflags);
preg_match_all('/-X main\.(\w+)=%s/', $ldflags, $baked);
$missing = array();
foreach ($baked[1] as $var) {
	$found = false;
	foreach (glob($src . '/*.go') as $file) {
		if (substr($file, -8) === '_test.go') { continue; }
		if (preg_match('/^(?:var\s+|\t)' . preg_quote($var, '/') . '\b(?:\s+string)?(?:\s*=\s*"[^"]*")?\s*(?:\/\/.*)?$/m', (string)file_get_contents($file))) {
			$found = true;
			break;
		}
	}
	if (!$found) { $missing[] = $var; }
}
check(count($baked[1]) === 4 && $missing === array(),
	'each name the flags set is a variable of the agent: a flag naming none is dropped by the compiler without a word',
	implode(', ', $missing));

section('Where it is built, and what counts as an agent');

check($go_string('ownBuildCacheName') === AgentDistPublisher::BUILD_CACHE,
	'the agent builds in the cache the publisher builds the release in, so each finds what the other fetched',
	(string)$go_string('ownBuildCacheName'));
check(strpos($go, 'filepath.Join(filepath.Clean(account.home), ".cache", "joinery", ownBuildCacheName)') !== false
	&& strpos($publisher, "\$home . '/.cache/joinery/' . \$name") !== false,
	'which is the same folder of the account\'s home');
check($go_pattern('ownBuildVersionLine') === 'var\s+version\s*=\s*"([^"]+)"'
	&& strpos($agent_publisher, "'/var\\s+version\\s*=\\s*\"([^\"]+)\"/'") !== false,
	'both read the agent\'s version from main.go by the same pattern', (string)$go_pattern('ownBuildVersionLine'));
check('/' . $go_pattern('ownBuildVersionForm') . '/' === AgentDistPublisher::VERSION_PATTERN,
	'and both take only a version of three numbers', (string)$go_pattern('ownBuildVersionForm'));

harness_finish();
