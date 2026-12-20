<?php
/** @joinery-test
 * name: site_validations_gate
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/SiteValidations.php, includes/CoreValidations.php, plugins/store/includes/StoreValidations.php, plugins/server_manager/includes/ServerManagerValidations.php, public_html/plugins/**includes/*Validations.php]
 */
/**
 * Only words the release wrote leave a node in a site_validations answer
 * (specs/site_validations_report.md R1, R2, R16). Read from the source, so it
 * holds whether or not a plugin is on here:
 *   - every checking class named in SiteValidations::CLASSES declares CHECKS
 *     as literal strings in arrays, or as a reference to one of the constants
 *     listed below, each itself literal strings;
 *   - no class named *Validations exists that SiteValidations does not name,
 *     no such name is in two files, and each named class loads from the file
 *     read here.
 *
 * Run: php tests/run.php --only=tests/core/site_validations_gate_test.php
 *
 * @version 1.1 - a name in two files fails, and each class loads from the file read (reviewer2 R22)
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = rtrim(PathHelper::getIncludePath(''), '/') . '/';

/** Where each named checking class lives. */
$files = array(
	'CoreValidations'          => 'includes/CoreValidations.php',
	'StoreValidations'         => 'plugins/store/includes/StoreValidations.php',
	'ServerManagerValidations' => 'plugins/server_manager/includes/ServerManagerValidations.php',
);
/** The other constants a CHECKS may name, and where each is declared. */
$references = array(
	'StripeHelper::WEBHOOK_EVENTS'        => 'plugins/store/includes/StripeHelper.php',
	'ProvisioningSetup::TASK_CLASSES'     => 'plugins/server_manager/includes/ProvisioningSetup.php',
);

/**
 * The tokens of `const NAME = ...;` in a file, or null when it has none.
 * Comments and whitespace dropped.
 */
function sv_const_tokens(string $src, string $name): ?array {
	$tokens = token_get_all($src);
	$n = count($tokens);
	for ($i = 0; $i < $n; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CONST) {
			continue;
		}
		$j = $i + 1;
		while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
		if (!is_array($tokens[$j]) || $tokens[$j][1] !== $name) {
			continue;
		}
		$out = array();
		for ($k = $j + 1; $k < $n && $tokens[$k] !== ';'; $k++) {
			$t = $tokens[$k];
			if (is_array($t) && in_array($t[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
				continue;
			}
			$out[] = $t;
		}
		return $out;
	}
	return null;
}

/**
 * What in a constant's tokens is not literal: '' when everything is. $allowed
 * names the Class::CONSTANT references it may hold.
 */
function sv_not_literal(array $tokens, array $allowed): string {
	$n = count($tokens);
	for ($i = 0; $i < $n; $i++) {
		$t = $tokens[$i];
		if (is_string($t)) {
			if (in_array($t, array('=', '(', ')', '[', ']', ','), true)) {
				continue;
			}
			return 'the operator ' . $t;
		}
		if ($t[0] === T_ARRAY || $t[0] === T_DOUBLE_ARROW) {
			continue;
		}
		if ($t[0] === T_CONSTANT_ENCAPSED_STRING) {
			continue;
		}
		if ($t[0] === T_STRING && isset($tokens[$i + 1], $tokens[$i + 2]) && is_array($tokens[$i + 1])
				&& $tokens[$i + 1][0] === T_DOUBLE_COLON && is_array($tokens[$i + 2])) {
			$ref = $t[1] . '::' . $tokens[$i + 2][1];
			if (in_array($ref, $allowed, true)) {
				$i += 2;
				continue;
			}
			return 'the reference ' . $ref;
		}
		return token_name($t[0]) . ' ' . $t[1];
	}
	return '';
}

section('SiteValidations names exactly the classes this test reads');
check(SiteValidations::CLASSES === array_keys($files), 'CLASSES', json_encode(SiteValidations::CLASSES));

section('Each CHECKS is literal strings, or a listed constant');
foreach ($files as $class => $rel) {
	$src = @file_get_contents($root . $rel);
	check($src !== false, $class . ' is at ' . $rel);
	if ($src === false) { continue; }
	$tokens = sv_const_tokens($src, 'CHECKS');
	check($tokens !== null, $class . ' declares CHECKS');
	if ($tokens === null) { continue; }
	$bad = sv_not_literal($tokens, array_keys($references));
	check($bad === '', $class . '::CHECKS holds only literal strings and listed constants', $bad);
	check(strpos($src, 'public static function run_check(string $id): array') !== false, $class . ' answers run_check()');
}
foreach ($references as $ref => $rel) {
	list(, $const) = explode('::', $ref);
	$tokens = sv_const_tokens((string)@file_get_contents($root . $rel), $const);
	check($tokens !== null && sv_not_literal($tokens, array()) === '', $ref . ' is itself literal strings', $tokens === null ? 'not found' : sv_not_literal($tokens, array()));
}

section('The gate test catches what it is for');
check(sv_not_literal(sv_const_tokens("<?php class A { const CHECKS = array('a' => array('reasons' => array('x' . \$y))); }", 'CHECKS'), array()) !== '',
	'concatenation');
check(sv_not_literal(sv_const_tokens("<?php class A { const CHECKS = array('a' => array('detail' => Other::SECRETS)); }", 'CHECKS'), array()) === 'the reference Other::SECRETS',
	'a constant not on the list');
check(sv_not_literal(sv_const_tokens("<?php class A { const CHECKS = array('a' => array('detail' => PHP_OS)); }", 'CHECKS'), array()) !== '',
	'a global constant');
check(sv_not_literal(sv_const_tokens("<?php class A { const CHECKS = array('a' => array('detail' => array('x', 'y'))); }", 'CHECKS'), array()) === '',
	'literal strings pass');

section('No checking class the list does not name');
$found = array();
$dirs = array_merge(array($root . 'includes'), glob($root . 'plugins/*/includes') ?: array());
foreach ($dirs as $dir) {
	foreach (glob($dir . '/*Validations.php') ?: array() as $file) {
		$found[] = basename($file, '.php');
	}
}
$unnamed = array_diff($found, SiteValidations::CLASSES, array('SiteValidations'));
check(!$unnamed, 'every *Validations class is named in SiteValidations::CLASSES', implode(', ', $unnamed));
$twice = array_keys(array_filter(array_count_values($found), function ($n) { return $n > 1; }));
check(!$twice, 'no checking class name is in two files', implode(', ', $twice));
foreach ($files as $class => $rel) {
	if (class_exists($class)) {
		$loaded = realpath((new ReflectionClass($class))->getFileName());
		check($loaded === realpath($root . $rel), $class . ' loads from the file this test reads', (string)$loaded);
	}
}

harness_finish();
