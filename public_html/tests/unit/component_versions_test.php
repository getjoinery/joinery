<?php
/** @joinery-test
 * name: component_versions
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/**plugin.json, public_html/theme/**theme.json]
 */
/**
 * The version policy for core, plugins and themes (docs/plugin_developer_guide.md,
 * "Component Versioning").
 *
 * A version is three numbers. The first two say how finished the thing is and
 * belong to the owner; the third counts changes.
 *
 *   1.0 and up   stable
 *   0.9          beta
 *   0.8          experimental (alpha)
 *   below 0.8    development
 *
 * $OWNER_SET below is the first two numbers of every component, as the owner
 * set them. A manifest whose first two numbers differ from its line here fails
 * this suite. NEVER edit a line in $OWNER_SET, or add one, without the owner's
 * explicit instruction to move that component to that number: raising the
 * third number is the only version change a piece of work makes on its own.
 *
 * A rule about the source tree, so it runs on the development box only: a
 * site holds only the plugins it uses, and may hold ones we did not write.
 *
 * The suite also holds the stage label (`status`) to the number, and every
 * `depends` floor to the version its dependency really has.
 *
 * Run: php tests/unit/component_versions_test.php
 *
 * @version 1.0.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// The first two numbers of each component, set by the owner (2026-12-10).
$OWNER_SET = array(
	'core' => '0.8',
	'plugins' => array(
		'mailbox'         => '1.0',
		'server_manager'  => '1.0',
		'store'           => '1.0',
		'joinery_blog'    => '1.0',
		'joinery_pages'   => '1.0',
		'boards'          => '0.9',
		'dns_filtering'   => '0.9',
		'email_lists'     => '0.9',
		'event_manager'   => '0.9',
		'forum'           => '0.9',
		'joinery_ai'      => '0.9',
		'joinery_calls'   => '0.9',
		'mail_apps'       => '0.9',
		'messenger'       => '0.9',
		'bookings'        => '0.8',
		'bug_reports'     => '0.8',
		'joinery_markets' => '0.8',
		'office_editor'   => '0.8',
		'persona_browser' => '0.8',
		'sign'            => '0.8',
		'support_desk'    => '0.8',
		'vault'           => '0.8',
		'joinery_sso'     => '0.7',
		'items'           => '0.5',
	),
	'themes' => array(
		'default'               => '1.0',
		'galactictribune-html5' => '1.0',
		'getjoinery'            => '1.0',
		'jeremytunnell-html5'   => '1.0',
		'joinery-system'        => '1.0',
		'phillyzouk-html5'      => '1.0',
		'plugin'                => '1.0',
		'scrolldaddy'           => '1.0',
		'xandyliberato-html5'   => '1.0',
	),
);

/** The stage label the first two numbers of a version stand for. */
function component_stage_of(string $major_minor): string {
	if (version_compare($major_minor, '1.0', '>=')) { return 'stable'; }
	if ($major_minor === '0.9') { return 'beta'; }
	if ($major_minor === '0.8') { return 'experimental'; }
	return 'development';
}

// ---------------------------------------------------------------------------
section('Core');
// ---------------------------------------------------------------------------

$core_version = trim((string)@file_get_contents(PathHelper::getAbsolutePath('VERSION')));
check(preg_match('/^(\d+\.\d+)\.\d+$/', $core_version, $cm) === 1, 'core VERSION is three numbers', $core_version);
check(($cm[1] ?? '') === $OWNER_SET['core'],
	'core keeps the first two numbers the owner set (' . $OWNER_SET['core'] . ')', $core_version);

// ---------------------------------------------------------------------------
section('Plugins and themes');
// ---------------------------------------------------------------------------

$kinds = array(
	'plugins' => array('dir' => 'plugins', 'manifest' => 'plugin.json'),
	'themes'  => array('dir' => 'theme',   'manifest' => 'theme.json'),
);
$versions = array('plugins' => array(), 'themes' => array());
$depends = array();

foreach ($kinds as $kind => $k) {
	$found = glob(PathHelper::getAbsolutePath($k['dir']) . '/*/' . $k['manifest']) ?: array();
	check(count($found) > 0, "$kind: manifests found");
	foreach ($found as $path) {
		$name = basename(dirname($path));
		$manifest = json_decode((string)file_get_contents($path), true);
		if (!is_array($manifest)) {
			check(false, "$name: {$k['manifest']} parses");
			continue;
		}
		$version = (string)($manifest['version'] ?? '');
		$versions[$kind][$name] = $version;
		if ($kind === 'plugins' && isset($manifest['depends']) && is_array($manifest['depends'])) {
			$depends[$name] = $manifest['depends'];
		}

		$three = preg_match('/^(\d+\.\d+)\.\d+$/', $version, $m) === 1;
		check($three, "$name: version is three numbers", $version);
		if (!$three) { continue; }

		$set = $OWNER_SET[$kind][$name] ?? null;
		check($set !== null, "$name: the owner has set its first two numbers (a new one starts where the owner says)", $version);
		if ($set === null) { continue; }
		check($m[1] === $set,
			"$name: keeps the first two numbers the owner set ($set); only the third number rises without the owner's instruction", $version);

		// A deprecated component keeps the number it retired at.
		$status = (string)($manifest['status'] ?? 'stable');
		if ($status !== 'deprecated') {
			check($status === component_stage_of($m[1]),
				"$name: status agrees with its version ($version is " . component_stage_of($m[1]) . ')', $status);
		}
	}
	foreach (array_diff(array_keys($OWNER_SET[$kind]), array_keys($versions[$kind])) as $gone) {
		check(false, "$gone: listed in \$OWNER_SET but has no {$k['manifest']}; remove its line");
	}
}

// ---------------------------------------------------------------------------
section('Floors between plugins');
// ---------------------------------------------------------------------------

foreach ($depends as $name => $floors) {
	foreach ($floors as $dep => $constraint) {
		$have = $versions['plugins'][$dep] ?? '';
		$ok = false;
		if ($have !== '' && preg_match('/^\s*(>=|<=|>|<|=)?\s*(\d+(?:\.\d+)*)\s*$/', (string)$constraint, $cm2) === 1) {
			$ok = version_compare($have, $cm2[2], $cm2[1] === '' ? '=' : $cm2[1]);
		}
		check($ok, "$name: its floor for $dep ($constraint) is met by $dep's version", $have === '' ? 'not present' : $have);
	}
}
check(true, 'floors read');

harness_finish();
