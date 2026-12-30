<?php
/** @joinery-test
 * name: known_holes
 * tier: safe
 * env: dev-only
 * needs: []
 * covers: [maintenance_scripts/**go.mod, plugins/**go.mod, sync/Cargo.lock, android/**build.gradle, plugins/**package.json, assets/vendor/**README.md, maintenance_scripts/install_tools/site_engine/versions.env]
 * timeout: 60
 * parallel: true
 */
/**
 * No outside code we ship, PHP aside, has a security hole on the public list,
 * and none of it has been given up by its makers. (PHP packages:
 * composer_audit_test.php.)
 *
 * What is looked up, each at the version this tree pins:
 *  - the Go modules and the Go release of every go.mod here, of the agent's, and of
 *    ScrollDaddy's DNS server and the Caddy built for it (~/scrolldaddy-dns, a
 *    repository of its own);
 *  - every crate in sync/Cargo.lock (Drive and the Local AI app);
 *  - the libraries the Android apps' build.gradle files name. Those a library
 *    brings along are not pinned in the tree, so they are not looked up;
 *  - the npm packages of a plugin's package.json;
 *  - the browser scripts copied into assets/vendor: each folder's README names
 *    what it holds on its Source: line, and what is built into that on Bundles:;
 *  - the Go release and the parts of the site container engine (versions.env),
 *    each by the name its own go.mod or Cargo.toml gives: the list answers
 *    "nothing known" for a name it does not have.
 *
 * Not looked up: what the Local AI app installs (Ollama and Splash,
 * local_ai_app.json; the list has entries for Ollama that name no version that
 * closes them) and persona_browser's Node release.
 *
 * The list is osv.dev, which gathers GitHub's, Go's and Rust's own. It is sent
 * the names and versions of public packages, nothing else. A new entry appears
 * without any file here changing, so the night run is where it shows. When the
 * list cannot be reached the check is a reported skip.
 *
 * A failure names the package, the hole and the version that closes it. The fix
 * is that version. A library its makers no longer maintain is replaced, not
 * kept: docs/testing.md, Outside code. ACCEPTED holds what waits, until a date;
 * after it the entry counts for nothing.
 *
 * Run: php tests/run.php --filter=known_holes
 *
 * @version 1.2 - the DNS server's repository is read
 * @version 1.1
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
require_once(__DIR__ . '/../lib/private_copy.php');
harness_boot();

/** What waits: where, until which day, why, and the entries' ids. An id no longer reported there comes out. */
const ACCEPTED = array(
	array('where' => 'sync/Cargo.lock', 'until' => '2027-01-31', 'why' => 'Drive and the Local AI app update their crates with their next build (card 417)', 'ids' => array(
		'RUSTSEC-2026-0620', // curve25519-dalek
		'GHSA-wrw7-89jp-8q8g', 'RUSTSEC-2024-0429', // glib
		'RUSTSEC-2026-0459', // libsqlite3-sys
		'RUSTSEC-2026-0543', // chrono
		'RUSTSEC-2024-0370', // proc-macro-error
		'RUSTSEC-2026-0371', // zbus_names
		'RUSTSEC-2026-0370', // zvariant
		'RUSTSEC-2026-0372', // zvariant_derive
	)),
);

$site = realpath(__DIR__ . '/../../..');

/** @var array<string,array{0:string,1:string,2:string,3:string}> ecosystem, name, version, where it is pinned */
$packages = array();
$add = function (string $ecosystem, string $name, string $version, string $where) use (&$packages) {
	$packages[$ecosystem . ' ' . $name . ' ' . $version . ' ' . $where] = array($ecosystem, $name, $version, $where);
};
$count = function (string $ecosystem, string $where) use (&$packages): int {
	return count(array_filter($packages, fn($p) => $p[0] === $ecosystem && $p[3] === $where));
};
$into = fn($f) => !in_array($f->getFilename(), array('vendor', 'node_modules', 'target', 'build', '.gradle'), true);
$find = function (string $dir, string $name) use ($site, $into): array {
	$found = array();
	if (is_dir($site . '/' . $dir)) {
		foreach (tree_walk($site . '/' . $dir, RecursiveIteratorIterator::LEAVES_ONLY, $into) as $f) {
			if ($f->getFilename() === $name) { $found[] = $f->getPathname(); }
		}
	}
	sort($found);
	return $found;
};

section('What we ship and did not write');

$go_mods = array();
foreach (array_merge($find('maintenance_scripts', 'go.mod'), $find('public_html/plugins', 'go.mod')) as $file) {
	$go_mods[substr($file, strlen($site) + 1)] = $file;
}
$agent = private_copy_agent_source() . '/go.mod';
if (is_file($agent)) {
	$go_mods['joinery-agent/go.mod'] = $agent;
} else {
	harness_skip('the agent\'s go.mod', 'no agent source at ' . $agent);
}
$dns = '/home/user1/scrolldaddy-dns';
if (is_file($dns . '/go.mod')) {
	$go_mods['scrolldaddy-dns/go.mod'] = $dns . '/go.mod';
	$go_mods['scrolldaddy-dns/caddy/go.mod'] = $dns . '/caddy/go.mod';
} else {
	harness_skip('the DNS server\'s go.mod', 'no source at ' . $dns);
}
check(count($go_mods) >= 5, 'the Go programs are found', implode(', ', array_keys($go_mods)));
foreach ($go_mods as $where => $file) {
	$mod = (string)file_get_contents($file);
	$pinned = preg_match('/^toolchain go(\d+\.\d+\.\d+)\s*$/m', $mod, $m) === 1;
	check($pinned, $where . ' pins its Go release');
	if ($pinned) { $add('Go', 'stdlib', $m[1], $where); }
	preg_match_all('#^\s*(?:require\s+)?([a-z0-9.-]+\.[a-z]+/\S+)\s+v(\d\S*)#m', $mod, $requires, PREG_SET_ORDER);
	foreach ($requires as $r) { $add('Go', $r[1], $r[2], $where); }
}

$lock = (string)@file_get_contents($site . '/sync/Cargo.lock');
foreach (array_slice(explode('[[package]]', $lock), 1) as $block) {
	if (strpos($block, "\nsource = ") !== false && preg_match('/^name = "([^"]+)"\s+version = "([^"]+)"/m', $block, $m)) {
		$add('crates.io', $m[1], $m[2], 'sync/Cargo.lock');
	}
}
check($count('crates.io', 'sync/Cargo.lock') > 100, 'the crates of sync/Cargo.lock are read', (string)$count('crates.io', 'sync/Cargo.lock'));

foreach ($find('android', 'build.gradle') as $file) {
	$gradle = (string)file_get_contents($file);
	preg_match_all('/["\']([\w.-]+:[\w.-]+):(\d[\w.-]*)["\']/', $gradle, $libs, PREG_SET_ORDER);
	foreach ($libs as $l) { $add('Maven', $l[1], $l[2], 'android'); }
	// Kotlin's own library goes into the apps at the version of its Gradle plugin.
	if (preg_match('/["\']org\.jetbrains\.kotlin\.android["\']\s+version\s+["\'](\d[\w.-]*)["\']/', $gradle, $m)) {
		$add('Maven', 'org.jetbrains.kotlin:kotlin-stdlib', $m[1], 'android');
	}
}
check($count('Maven', 'android') > 10, 'the Android libraries are read', (string)$count('Maven', 'android'));

foreach ($find('public_html/plugins', 'package.json') as $file) {
	$where = substr($file, strlen($site) + 1);
	$named = json_decode((string)file_get_contents($file), true)['dependencies'] ?? array();
	foreach ($named as $name => $range) {
		$exact = preg_match('/^[\^~]?(\d+\.\d+\.\d+)$/', (string)$range, $m) === 1;
		check($exact, $where . ' names a version of ' . $name, (string)$range);
		if ($exact) { $add('npm', $name, $m[1], $where); }
	}
}

foreach (glob($site . '/public_html/assets/vendor/*', GLOB_ONLYDIR) ?: array() as $dir) {
	$where = 'assets/vendor/' . basename($dir);
	$readme = (string)@file_get_contents($dir . '/README.md');
	preg_match_all('/^(?:Source|Bundles): .*$/m', $readme, $lines);
	preg_match_all('/((?:@[\w.-]+\/)?[\w.-]+)@(\d+\.\d+\.\d+)/', implode("\n", $lines[0]), $named, PREG_SET_ORDER);
	check($named !== array(), $where . ' says what it holds', 'its README.md needs a line "Source: package@1.2.3"');
	foreach ($named as $n) { $add('npm', $n[1], $n[2], $where); }
}

$where = 'site_engine/versions.env';
$env = (string)@file_get_contents($site . '/maintenance_scripts/install_tools/site_engine/versions.env');
foreach (array('GO_TOOLCHAIN="go' => array('Go', 'stdlib'), 'PODMAN_TAG="v' => array('Go', 'go.podman.io/podman/v6'),
		'NETAVARK_TAG="v' => array('crates.io', 'netavark'), 'AARDVARK_TAG="v' => array('crates.io', 'aardvark-dns')) as $line => $what) {
	$read = preg_match('/^' . preg_quote($line, '/') . '(\d+\.\d+\.\d+)"$/m', $env, $m) === 1;
	check($read, $where . ' names ' . $what[1], $line);
	if ($read) { $add($what[0], $what[1], $m[1], $where); }
}

section('The public list');

/** One JSON answer, or null when the list cannot be reached or gives none. $refused is what it said to a question it would not take. */
$refused = '';
$ask = function (string $path, ?array $body = null) use (&$refused): ?array {
	$ch = curl_init('https://api.osv.dev/v1/' . $path);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25));
	if ($body !== null) {
		curl_setopt_array($ch, array(CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => array('Content-Type: application/json')));
	}
	$said = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$refused = $code >= 400 && $code < 500 && !in_array($code, array(408, 429), true) ? $code . ' ' . substr((string)$said, 0, 200) : '';
	$answer = $code === 200 ? json_decode((string)$said, true) : null;
	return is_array($answer) ? $answer : null;
};

// The last one asked about is a version whose hole is known: an answer without
// it is no answer.
$asked = array_values($packages);
$asked[] = array('npm', 'chart.js', '2.8.0', 'known');
$reported = array();
$known = false;
foreach (array_chunk($asked, 500) as $chunk) {
	$answer = $ask('querybatch', array('queries' => array_map(
		fn($p) => array('package' => array('ecosystem' => $p[0], 'name' => $p[1]), 'version' => $p[2]), $chunk)));
	if ($answer === null) {
		// A refused question is ours to mend. As a skip it would go unseen for good.
		if ($refused !== '') {
			check(false, 'the list takes the question', $refused);
		} else {
			harness_skip('the public list of holes', 'api.osv.dev could not be reached');
		}
		harness_finish();
	}
	check(count($answer['results'] ?? array()) === count($chunk), 'the list answers for each package asked about',
		count($answer['results'] ?? array()) . ' of ' . count($chunk));
	$cut = array_keys(array_filter($answer['results'] ?? array(), fn($r) => !empty($r['next_page_token'])));
	check($cut === array(), 'and answers in full', 'cut short: ' . implode(', ', array_map(fn($i) => $chunk[$i][1] ?? $i, $cut)));
	foreach ($chunk as $i => $p) {
		foreach ($answer['results'][$i]['vulns'] ?? array() as $v) {
			if ($p[3] === 'known') { $known = true; continue; }
			$reported[$v['id']][] = $p;
		}
	}
}
check($known, 'and knows the hole in a version that has one');

$gone = array();
$past = array();
foreach (ACCEPTED as $group) {
	// Days are compared as text, so any other way to write one could mean a later day.
	check(preg_match('/^20\d\d-[01]\d-[0-3]\d$/', $group['until']) === 1, 'what is accepted in ' . $group['where'] . ' ends on a day', $group['until']);
	foreach ($group['ids'] as $id) {
		$here = array_filter($reported[$id] ?? array(), fn($p) => $p[3] === $group['where']);
		if (!$here) {
			$gone[] = $id . ' (' . $group['where'] . ')';
		} elseif (gmdate('Y-m-d') > $group['until']) {
			$past[$id] = true;
		} else {
			$reported[$id] = array_diff_key($reported[$id], $here);
		}
	}
}
check($gone === array(), 'every accepted entry is still reported', 'take out: ' . implode(', ', $gone));
$reported = array_filter($reported);

/**
 * GitHub's entry for a package that was left behind has no closing version, so
 * the list reports it for every later one. Such an entry says up to where it
 * holds ("< 1.3.0"): a version past that is not in it. "<= 1.3.0" is no such
 * end: it names the newest version there was, of a hole nobody has closed.
 */
$past_its_range = function (array $entry, array $p): bool {
	$for = array_filter($entry['affected'] ?? array(), fn($a) => ($a['package']['name'] ?? '') === $p[1]);
	foreach ($for as $a) {
		if (!preg_match('/^< ?(\d[\w.-]*)$/', (string)($a['database_specific']['last_known_affected_version_range'] ?? ''), $m)
				|| version_compare($p[2], $m[1], '<')) {
			return false;
		}
	}
	return $for !== array();
};
$entry_for = fn(string $range) => array('affected' => array(array('package' => array('name' => 'x'), 'database_specific' => array('last_known_affected_version_range' => $range))));
$left = $entry_for('< 1.3.0');
check($past_its_range($left, array('Go', 'x', '1.48.0')) && !$past_its_range($entry_for('<= 1.3.0'), array('Go', 'x', '1.48.0')) && !$past_its_range($left, array('Go', 'x', '1.2.9')) && !$past_its_range($left, array('Go', 'y', '1.48.0'))
	&& !$past_its_range(array('affected' => array(array('package' => array('name' => 'x')))), array('Go', 'x', '1.48.0')),
	'an entry counts for the versions it holds for, and for all when it does not say or nobody closed the hole');

$holes = array();
$given_up = array();
foreach ($reported as $id => $where) {
	$entry = $ask('vulns/' . rawurlencode($id)) ?? array();
	$where = array_filter($where, fn($p) => !$past_its_range($entry, $p));
	if (!$where) { continue; }
	$closed = array();
	$informational = '';
	foreach ($entry['affected'] ?? array() as $a) {
		$informational = $a['database_specific']['informational'] ?? $informational;
		foreach ($a['ranges'] ?? array() as $range) {
			foreach ($range['events'] ?? array() as $e) {
				if (isset($e['fixed'])) { $closed[$e['fixed']] = true; }
			}
		}
	}
	$line = $id . ' ' . implode(', ', array_unique(array_map(fn($p) => $p[1] . ' ' . $p[2] . ' (' . $p[3] . ')', $where))) . ': '
		. substr(trim((string)strtok((string)($entry['summary'] ?? $entry['details'] ?? ''), "\n")), 0, 140)
		. ($closed ? '; closed in ' . implode(', ', array_keys($closed)) : '')
		. (isset($past[$id]) ? '; accepted until a day now past' : '');
	if ($informational === 'unmaintained') { $given_up[] = $line; } else { $holes[] = $line; }
}
check($holes === array(), 'no outside code we ship has a known hole', count($holes) . ":\n  " . implode("\n  ", $holes));
check($given_up === array(), 'none of it is given up by its makers', count($given_up) . " to replace:\n  " . implode("\n  ", $given_up));

harness_finish();
