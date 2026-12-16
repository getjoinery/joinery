#!/usr/bin/php
<?php
/**
 * rollout_status.php: where this site's own rollout of a release stands, for
 * the node that manages this one (the agent's rollout_status word;
 * specs/release_from_one_page.md WP4).
 *
 *   php plugins/server_manager/includes/rollout_status.php 0.8.781
 *
 * Prints one JSON line and exits 0:
 *   {"status":"none|pending|running|completed|halted","passed":N,"failed":N,
 *    "skipped":N,"left_out":N,"reason":""|"node_failed"|"stopped"|"refused"|"other"}
 * No node name and no free text is in it (RolloutReport). Exits 2 on an
 * argument that is not a release number.
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	echo 'CLI access only.';
	exit(1);
}

require_once(__DIR__ . '/../../../includes/PathHelper.php');

$version = (string)($argv[1] ?? '');
if ($argc !== 2 || !preg_match('/^\d+\.\d+\.\d+$/', $version)) {
	echo json_encode(array('status' => 'none', 'error' => 'usage: rollout_status.php MAJOR.MINOR.PATCH')) . "\n";
	exit(2);
}
echo json_encode(RolloutReport::current($version)) . "\n";
exit(0);
