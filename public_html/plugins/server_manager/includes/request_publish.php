#!/usr/bin/php
<?php
/**
 * request_publish.php: republish the release this site runs, and roll it out
 * to this site's own nodes, at the asking of the node that manages this one
 * (the agent's request_publish word; specs/release_from_one_page.md WP4).
 *
 *   php plugins/server_manager/includes/request_publish.php none|first|all
 *
 * One argument, one of three words: how far this site rolls the release out
 * to its own nodes once it is published here. Nothing else arrives: not a
 * version (it is the one this site runs), not notes (they are the release's
 * own, read from this site's upgrade source). The publish itself is the root
 * request this site's own Upgrades page files, a republish or nothing.
 *
 * Prints one JSON line: {"ok":true,"version":"…","published":"requested|already","deploy":"…"}
 * or {"ok":false,"published":"","reason":"writes_own_releases|nothing_to_publish|not_managed|no_notes|other","error":"…"}
 * (the reason word is what its manager keeps; the sentence stays on this node). Exits 0 on success, 2 on an unusable argument,
 * 1 on a refusal.
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	echo 'CLI access only.';
	exit(1);
}

require_once(__DIR__ . '/../../../includes/PathHelper.php');

$deploy = (string)($argv[1] ?? '');
if ($argc !== 2 || !in_array($deploy, array('none', 'first', 'all'), true)) {
	echo json_encode(array('ok' => false, 'error' => 'usage: request_publish.php none|first|all')) . "\n";
	exit(2);
}
try {
	$done = RolloutReport::request($deploy);
	echo json_encode(array('ok' => true) + $done + array('deploy' => $deploy), JSON_UNESCAPED_SLASHES) . "\n";
	exit(0);
} catch (Throwable $e) {
	echo json_encode(array('ok' => false, 'published' => '', 'reason' => RolloutReport::refusal_word($e),
		'error' => mb_substr($e->getMessage(), 0, 500)), JSON_UNESCAPED_SLASHES) . "\n";
	exit(1);
}
