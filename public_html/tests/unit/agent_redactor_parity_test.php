<?php
/** @joinery-test
 * name: agent_redactor_parity
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 */
/**
 * The agent's redact package and the platform's LogRedactor mask the same
 * credential key names (specs/agent_log_access.md §3). LogRedactor is what
 * the plane's SmSecretRedactor and a problem report's bundle both mask with.
 * One list read two ways is how a secret gets masked on one side and not the
 * other, so the two lists are pinned equal here.
 *
 * Reads the Go source from the agent checkout the management node publishes
 * from (server_manager_agent_source_path, or its default), the way
 * installer_contract_test reads the installers. Skips where the checkout is
 * absent: a production node has no agent source and nothing to compare.
 *
 * Run: php tests/unit/agent_redactor_parity_test.php
 *
 * @version 1.2 - and the shared cases, which both are tested on
 * @version 1.1 - compares against core LogRedactor, which holds the list
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$settings = Globalvars::get_instance();
$source = trim((string)$settings->get_setting('server_manager_agent_source_path'));
if ($source === '') {
	$source = '/home/user1/joinery-agent';
}
$keys_go = rtrim($source, '/') . '/redact/keys.go';

section('The agent\'s secret-key list equals LogRedactor\'s');

if (!is_file($keys_go)) {
	check(true, 'skipped: no agent checkout at ' . $keys_go . ' (nothing to compare on this box)');
	harness_finish();
	return;
}

$go = file_get_contents($keys_go);
check(preg_match('/secretKeys\s*=\s*\[\]string\{(.*?)\n\}/s', $go, $m) === 1, 'redact/keys.go declares secretKeys as a []string literal');
$go_keys = array();
if (!empty($m[1])) {
	preg_match_all('/"([^"]+)"/', $m[1], $mm);
	$go_keys = $mm[1];
}

$php_keys = array_values(LogRedactor::secretKeys());

$missing_in_go  = array_values(array_diff($php_keys, $go_keys));
$missing_in_php = array_values(array_diff($go_keys, $php_keys));
check($missing_in_go === array(), 'every key LogRedactor masks is in the agent\'s list', 'missing in Go: ' . implode(', ', $missing_in_go));
check($missing_in_php === array(), 'every key the agent masks is in LogRedactor\'s list', 'missing in PHP: ' . implode(', ', $missing_in_php));
check(count($go_keys) > 5, 'the Go list is not empty (' . count($go_keys) . ' keys)');
check($go_keys === $php_keys, 'the two lists are in the same order (longer names before their prefixes)');
$ours = (string)file_get_contents(__DIR__ . '/fixtures/redaction_cases.json');
$theirs = (string)@file_get_contents(dirname($keys_go) . '/testdata/redaction_cases.json');
check($ours !== '' && $ours === $theirs, 'the agent is tested on the same cases (its redact/testdata/redaction_cases.json is a copy of tests/unit/fixtures/redaction_cases.json)');
check(SmSecretRedactor::redact("'password' => 'x'") === "'password' => '" . LogRedactor::MASK . "'",
	'the plane\'s SmSecretRedactor masks with LogRedactor\'s list');

harness_finish();
