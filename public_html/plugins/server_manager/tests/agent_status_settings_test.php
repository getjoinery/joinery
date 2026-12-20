<?php
/** @joinery-test
 * name: agent_status_settings
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 * covers: [public_html/settings.json, public_html/plugins/server_manager/includes/JobResultProcessor.php, public_html/plugins/**plugin.json]
 */
/**
 * The settings a node reports in check_status are a closed list compiled into
 * the agent (primitives/observe_check_status_settings.go), each reduced to a
 * shape before it leaves. This suite holds what the agent's own tests cannot
 * see from there:
 *
 *   - every listed name is a setting this release declares, and none is
 *     declared secret;
 *   - the list here (JobResultProcessor::STATUS_SETTINGS) is the agent's list,
 *     name for name and shape for shape, and a choice's words are the
 *     declared options;
 *   - a default_or_custom setting's compiled default is the declared one.
 *
 * Reads the Go source from the agent checkout the management node publishes
 * from, as agent_redactor_parity_test does, and skips where there is none.
 *
 * Run: php plugins/server_manager/tests/agent_status_settings_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$settings = Globalvars::get_instance();
$source = trim((string)$settings->get_setting('server_manager_agent_source_path'));
if ($source === '') {
	$source = '/home/user1/joinery-agent';
}
$go_file = rtrim($source, '/') . '/primitives/observe_check_status_settings.go';

section('The settings a node reports are declared, not secret, and the same list on both sides');

if (!is_file($go_file)) {
	check(true, 'skipped: no agent checkout at ' . $go_file . ' (nothing to compare on this box)');
	harness_finish();
	return;
}
$go = (string)file_get_contents($go_file);
check(preg_match('/var statusSettings = \[\]statusSetting\{(.*?)\n\}/s', $go, $m) === 1, 'the agent declares statusSettings as one literal');
$agent = array();
if (!empty($m[1]) && preg_match_all('/\{name: "([^"]+)", shape: shape([A-Za-z]+)(?:, choices: \[\]string\{([^}]*)\})?(?:, def: "([^"]*)")?\}/', $m[1], $rows, PREG_SET_ORDER)) {
	foreach ($rows as $row) {
		$choices = array();
		if (!empty($row[3])) {
			preg_match_all('/"([^"]+)"/', $row[3], $cm);
			$choices = $cm[1];
		}
		$agent[$row[1]] = array('shape' => $row[2], 'choices' => $choices, 'def' => $row[4] ?? '');
	}
}
check(count($agent) === substr_count((string)($m[1] ?? ''), '{name:'), 'every row of the agent\'s list was read (' . count($agent) . ')');

// Every declared setting, core and plugins, by name.
$declared = array();
$collect = function ($node) use (&$collect, &$declared) {
	if (!is_array($node)) { return; }
	if (isset($node['name']) && is_string($node['name']) && (array_key_exists('default', $node) || array_key_exists('helptext', $node))) {
		$declared[$node['name']] = $node;
	}
	foreach ($node as $key => $child) {
		if (is_array($child)) {
			if (is_string($key) && !isset($child['name']) && (array_key_exists('default', $child) || array_key_exists('helptext', $child))) {
				$declared[$key] = $child;
			}
			$collect($child);
		}
	}
};
$root = PathHelper::getAbsolutePath('/');
$collect(json_decode((string)file_get_contents($root . 'settings.json'), true));
foreach (array_keys(harness_plugin_manifests($root . 'plugins')) as $manifest) {
	$decoded = json_decode((string)file_get_contents($manifest), true);
	$collect(is_array($decoded) ? ($decoded['settings'] ?? null) : null);
}
check(count($declared) > 100, 'the declared settings were read (' . count($declared) . ')');

$shape_words = array('Flag' => 'flag', 'Choice' => 'choice', 'Number' => 'number', 'Host' => 'host',
	'DefaultOrCustom' => 'default_or_custom', 'Zone' => 'zone', 'Theme' => 'theme');
foreach ($agent as $name => $row) {
	$d = $declared[$name] ?? null;
	check($d !== null, $name . ' is a setting this release declares');
	if ($d === null) { continue; }
	check(empty($d['secret']) && ($d['type'] ?? '') !== 'password', $name . ' is not declared secret');
	$here = JobResultProcessor::STATUS_SETTINGS[$name] ?? null;
	check($here !== null && $here[0] === ($shape_words[$row['shape']] ?? ''), $name . ' has the same shape on the management side',
		'agent ' . $row['shape'] . ', here ' . json_encode($here[0] ?? null));
	if ($row['shape'] === 'Choice') {
		$options = array_map('strval', array_keys((array)($d['options'] ?? array())));
		check($row['choices'] === $options && ($here[2] ?? null) === $options, $name . '\'s words are its declared options, on both sides',
			'declared ' . implode(',', $options) . '; agent ' . implode(',', $row['choices']));
	}
	if ($row['shape'] === 'DefaultOrCustom') {
		check($row['def'] === (string)($d['default'] ?? ''), $name . '\'s compiled default is the declared one', $row['def'] . ' vs ' . ($d['default'] ?? ''));
	}
}
check(array_keys($agent) === array_keys(JobResultProcessor::STATUS_SETTINGS), 'the two lists hold the same names in the same order',
	implode(',', array_diff(array_keys($agent), array_keys(JobResultProcessor::STATUS_SETTINGS))) . ' / '
	. implode(',', array_diff(array_keys(JobResultProcessor::STATUS_SETTINGS), array_keys($agent))));

harness_finish();
