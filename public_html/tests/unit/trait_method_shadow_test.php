<?php
/** @joinery-test
 * name: trait_method_shadow
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/*.php, public_html/data/*.php, public_html/plugins/**includes/*.php, public_html/plugins/**data/*.php]
 */
/**
 * A class that uses a trait and also declares one of the trait's methods
 * itself silently loses the trait's: PHP runs the class's own, and the trait's
 * never runs. That is how a domain save stopped telling the relay about the
 * change (NotifiesRelayMapOnChange under InboundEmailDomain::save()).
 *
 * So a class that declares a method its trait also has must keep the trait's
 * under another name (`use T { m as private mFromT; }`) and call it. This test
 * loads every class in core and active plugins' includes/ and data/, and fails
 * any that declares a trait's method without that alias, and any that has the
 * alias but never calls it.
 *
 * Run: php tests/run.php safe --filter=trait_method_shadow
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getIncludePath('');
$files = array_merge(
	glob($root . 'includes/*.php'), glob($root . 'data/*.php'),
	glob($root . 'plugins/*/includes/*.php'), glob($root . 'plugins/*/data/*.php'));

// Name every class the files declare, then load each by name.
$names = array();
foreach ($files as $file) {
	if (preg_match_all('/^\s*(?:abstract\s+|final\s+)?class\s+(\w+)/m', (string)file_get_contents($file), $m)) {
		foreach ($m[1] as $name) {
			$names[$name] = $file;
		}
	}
}

$checked = 0;
$problems = array();
foreach ($names as $name => $file) {
	try {
		if (!class_exists($name)) {
			continue;   // an inactive plugin's class
		}
	} catch (\Throwable $e) {
		continue;
	}
	$class = new ReflectionClass($name);
	$traits = $class->getTraits();
	if (!$traits) {
		continue;
	}
	$aliases = $class->getTraitAliases();   // alias => 'Trait::method'
	$source = null;
	foreach ($traits as $trait) {
		foreach ($trait->getMethods() as $trait_method) {
			$m = $trait_method->getName();
			$own = $class->getMethod($m);
			// The class's method is the trait's own copy when it comes from the trait's file and line.
			if ($own->getFileName() === $trait_method->getFileName()
					&& $own->getStartLine() === $trait_method->getStartLine()) {
				continue;
			}
			if ($own->getDeclaringClass()->getName() !== $name) {
				continue;   // inherited from a parent, which this class does not redeclare
			}
			$checked++;
			$alias = array_search($trait->getName() . '::' . $m, $aliases, true);
			if ($alias === false) {
				$problems[] = $name . '::' . $m . '() hides ' . $trait->getName() . '::' . $m . '() (no alias keeps it)';
				continue;
			}
			if ($source === null) {
				$source = (string)file_get_contents((string)$class->getFileName());
			}
			if (!preg_match('/(?:\$this->|self::|static::)' . preg_quote($alias, '/') . '\s*\(/', $source)) {
				$problems[] = $name . ' keeps ' . $trait->getName() . '::' . $m . '() as ' . $alias . '() but never calls it';
			}
		}
	}
}

section('No class hides a method of a trait it uses');
check(count($names) > 500, '(setup) the class files were read', count($names) . ' classes named');
check($checked > 0, '(setup) at least one class declares a trait method of its own', (string)$checked);
check(!$problems, 'every such class keeps the trait\'s method and calls it', implode('; ', $problems));

harness_finish();
