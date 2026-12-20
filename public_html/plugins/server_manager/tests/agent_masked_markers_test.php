<?php
/** @joinery-test
 * name: agent_masked_markers
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/server_manager/includes/JobResultProcessor.php, public_html/includes/BackupVerifyLauncher.php, public_html/plugins/server_manager/includes/*.php, public_html/includes/Backup*.php]
 */
/**
 * The agent masks every script word's output before it leaves a node, and the
 * management node reads some jobs by a marker line in that output
 * (BACKUP_RESULT=ok, STAGE_SEQ=3). A marker the masking changed would read
 * here as "the job said nothing". The agent's tests hold a fixture for each
 * marker (primitives/mask_test.go: the masked line equals the printed one);
 * this suite holds the other half: every marker the management node reads by
 * name is one the agent has a fixture for, so a marker cannot be added on this
 * side alone.
 *
 * Reads the Go source from the agent checkout the management node publishes
 * from, as agent_redactor_parity_test does, and skips where there is none.
 *
 * Run: php plugins/server_manager/tests/agent_masked_markers_test.php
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
$fixtures_go = rtrim($source, '/') . '/primitives/mask_test.go';

section('Every marker read here has a masking fixture in the agent');

if (!is_file($fixtures_go)) {
	check(true, 'skipped: no agent checkout at ' . $fixtures_go . ' (nothing to compare on this box)');
	harness_finish();
	return;
}
$go = (string)file_get_contents($fixtures_go);

// Read by name here, and not from a script word's output: no fixture is owed.
$not_script_output = array(
	'CRON_LAST_RUN'  => 'the status check a management node runs over SSH',
	'CURRENT_DB'     => 'the status check a management node runs over SSH',
	'AGENT_DIST_DIR' => 'a line of a settings file a live proof writes',
	'SHA256'         => 'a file of this release, read on this server',
	'RUN_SPEC_CAPS'  => 'a file of this release, read on this server',
	'INSTALL_SUCCESS' => 'a live proof\'s own command, run over SSH on a test server',
	'PGDMP'          => 'the first bytes of a dump, read on the server that made it',
	'LOCAL_DELETE_OK' => 'looked for in a transcript no script word prints (delete_backup answers in fields)',
	'CLOUD_DELETE_OK' => 'looked for in a transcript no script word prints (delete_backup answers in fields)',
);
// Read as a sentence to show, not a value to act on: masked or not, it reads.
$shown_as_text = array('ERROR', 'RETRY', 'UPLOAD_FAIL');

$root = PathHelper::getAbsolutePath('/');
$files = array_merge(
	glob($root . 'plugins/server_manager/includes/*.php'),
	glob($root . 'includes/Backup*.php'),
	array($root . 'includes/SiteCensus.php')
);
$read = array();
foreach ($files as $file) {
	if (preg_match_all('/\^\(?([A-Z][A-Z0-9_]{3,})(?:=|: )/', (string)file_get_contents($file), $m)) {
		foreach ($m[1] as $name) { $read[$name][] = basename($file); }
	}
}
// And the markers looked for as plain text: strpos($output, 'FLEET_ENROLL=ok'),
// str_contains(...), and a pattern that is one whole upper-case line.
$read_plain = array();
foreach ($files as $file) {
	$src = (string)file_get_contents($file);
	if (preg_match_all('/\b(?:strpos|stripos|str_contains|str_starts_with)\(\s*[^,()]*(?:\([^()]*\))?[^,()]*,\s*\'([A-Z][A-Z0-9_]{3,}(?: [A-Z]{3,})?(?:=[a-z]+|:)?) ?\'/', $src, $m)) {
		foreach ($m[1] as $marker) { $read_plain[$marker][] = basename($file); }
	}
	if (preg_match_all('#\'/\^([A-Z][A-Z0-9_]{3,})\$/m?\'#', $src, $m)) {
		foreach ($m[1] as $marker) { $read_plain[$marker][] = basename($file); }
	}
}
ksort($read_plain);
check(count($read_plain) >= 8, 'the markers looked for as plain text were found (' . count($read_plain) . ')', implode(', ', array_keys($read_plain)));
foreach ($read_plain as $marker => $where) {
	if (isset($not_script_output[$marker])) { continue; }
	check(strpos($go, '"' . $marker) !== false || strpos($go, '`' . $marker) !== false,
		$marker . ' (looked for in ' . implode(', ', array_unique($where)) . ') has a fixture in the agent\'s mask_test.go',
		'add the line to TestMaskedTranscriptsKeepThePlanesMarkers');
}

ksort($read);
check(count($read) > 10, 'the markers read on this side were found (' . count($read) . ')', implode(', ', array_keys($read)));

foreach ($read as $name => $where) {
	if (isset($not_script_output[$name]) || in_array($name, $shown_as_text, true)) { continue; }
	$has = preg_match('/"' . preg_quote($name, '/') . '(?:=|: )/', $go) === 1;
	check($has, $name . ' (read in ' . implode(', ', array_unique($where)) . ') has a fixture in the agent\'s mask_test.go',
		'add the line to TestMaskedTranscriptsKeepThePlanesMarkers, or declare it kept and add it to TestKeptLinesAndTheirNearMisses');
}

foreach (array_keys($not_script_output) as $name) {
	check(isset($read[$name]) || isset($read_plain[$name]), $name . ' is still read here (drop it from this suite\'s list when it is not)');
}

harness_finish();
