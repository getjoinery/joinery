<?php
/** @joinery-test
 * name: product_scripts_gate
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Purchase scripts — which code a purchase may run.
 *
 * A product stores the names of the scripts to run when it is bought, and the
 * purchase calls each name as a function. So the name must be one of the hook
 * functions and nothing else: a _product_script function defined in core's
 * hook file or an ACTIVE plugin's. A plugin that is on disk but switched off
 * contributes no file, and any other function name is skipped.
 *
 * Run: php plugins/store/tests/product_scripts_gate_test.php
 *
 * @version 1.0.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$GLOBALS['product_scripts_gate_calls'] = array();
function product_scripts_gate_plain() { $GLOBALS['product_scripts_gate_calls'][] = 'plain'; }
function product_scripts_gate_outside_product_script() { $GLOBALS['product_scripts_gate_calls'][] = 'outside'; }

// ---------------------------------------------------------------------------
section('Hook files');
// ---------------------------------------------------------------------------

$files = Product::product_script_files();
$active = PluginHelper::activePluginNames();
$root = rtrim(PathHelper::getIncludePath(''), '/');
$strangers = array();
foreach ($files as $file) {
	$rel = ltrim(substr($file, strlen($root)), '/');
	if ($rel === 'hooks/product_purchase.php') {
		continue;
	}
	if (!preg_match('#^plugins/([a-z0-9_]+)/hooks/product_purchase\.php$#', $rel, $m) || !in_array($m[1], $active, true)) {
		$strangers[] = $rel;
	}
}
check($strangers === array(), 'every hook file is core\'s or an active plugin\'s' . ($strangers ? ': ' . implode(', ', $strangers) : ''));
check(in_array($root . '/plugins/store/hooks/product_purchase.php', $files, true), 'the store\'s own hook file is among them');

// ---------------------------------------------------------------------------
section('Available scripts');
// ---------------------------------------------------------------------------

$available = Product::available_product_scripts();
check(in_array('mint_license_key_product_script', $available, true), 'a hook function is available');
$not_hooks = array_filter($available, function ($n) { return substr($n, -15) !== '_product_script'; });
check($not_hooks === array(), 'only _product_script functions are available');
check(!in_array('product_scripts_gate_outside_product_script', $available, true), 'a _product_script function defined outside a hook file is not available');

// ---------------------------------------------------------------------------
section('A purchase runs only hook functions');
// ---------------------------------------------------------------------------

$product = new Product(NULL);
$product->set('pro_product_scripts', 'product_scripts_gate_plain,product_scripts_gate_outside_product_script, ,no_such_function_anywhere');
$old_log = ini_set('error_log', '/dev/null');
$ran = $product->run_product_scripts(null, null, null);
ini_set('error_log', (string)$old_log);
check($ran === true, 'the run completes');
check($GLOBALS['product_scripts_gate_calls'] === array(), 'no stored name outside the hook files was called');

harness_finish();
