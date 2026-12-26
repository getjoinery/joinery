<?php
/** @joinery-test
 * name: agent_publish_only_files
 * tier: safe
 * env: any
 * needs: []
 * covers: [includes/ReleaseCommit.php, includes/ParserJailPublisher.php, includes/UnsealDaemonPublisher.php, includes/SiteEnginePublisher.php, includes/PackageFixPublisher.php]
 */
/**
 * The files only a publish writes are listed twice: ReleaseCommit::publishWrite()
 * here, and publishOnlyFiles / publishOnlyFolders in the agent's
 * publish_leftovers.go, which puts them back before it runs a publish when a
 * publish that stopped part way left them changed.
 *
 * A file a publish starts to write that the agent does not list is a stopped
 * publish the agent leaves alone; a file the agent lists that a person can
 * edit is somebody's work put back unasked. So the two lists are read here and
 * must name the same files.
 *
 * The plugin and theme manifests are the one difference, on purpose: a publish
 * raises a manifest's version and so does a person, and the agent runs on a
 * box where people work, so it never puts one back.
 *
 * Runs offline, no DB. Run: php tests/unit/agent_publish_only_files_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('The agent lists the files publishWrite() calls a publish\'s own');

// Read the source where it is on this box; a box without it is not one where
// the two lists can drift.
$agent_dir = getenv('JOINERY_AGENT_SOURCE') ?: '/home/user1/joinery-agent';
$go = @file_get_contents($agent_dir . '/publish_leftovers.go');
if ($go === false) {
	harness_skip('agent parity not applicable', "no publish_leftovers.go in the agent source at {$agent_dir}");
	harness_finish();
	return;
}

/** The string literals of one Go list in the source, or null when the list is not there. */
$go_list = function ($name) use ($go) {
	if (!preg_match('/^var ' . preg_quote($name, '/') . ' = \[\]string\{(.*?)^\}/ms', $go, $m)) {
		return null;
	}
	preg_match_all('/^\s*"([^"]+)",/m', $m[1], $items);
	return $items[1];
};
$agent_files = $go_list('publishOnlyFiles');
$agent_folders = $go_list('publishOnlyFolders');
check(is_array($agent_files) && $agent_files !== array(), 'publishOnlyFiles is read from the agent source');
check(is_array($agent_folders) && $agent_folders !== array(), 'publishOnlyFolders is read from the agent source');
$agent_files = (array)$agent_files;
$agent_folders = (array)$agent_folders;

// What publishWrite() names without asking git: the release files, the two
// records, and everything under the two folders of built programs.
$core_files = array_merge(ReleaseCommit::JOINERY_RELEASE_FILES, array(
	SiteEnginePublisher::SOURCE_SUBDIR . '/' . SiteEnginePublisher::STAMP_FILE,
	PackageFixPublisher::SOURCE_SUBDIR . '/' . PackageFixPublisher::STAMP_FILE,
));
$core_folders = array(ParserJailPublisher::BIN_SUBDIR . '/', UnsealDaemonPublisher::BIN_SUBDIR . '/');

$sorted = function (array $list) { sort($list); return $list; };
check($sorted($agent_files) === $sorted($core_files), 'the agent lists the same files',
	'agent: ' . implode(', ', $sorted($agent_files)) . ' | core: ' . implode(', ', $sorted($core_files)));
check($sorted($agent_folders) === $sorted($core_folders), 'the agent lists the same folders of built programs',
	'agent: ' . implode(', ', $sorted($agent_folders)) . ' | core: ' . implode(', ', $sorted($core_folders)));

section('publishWrite() agrees, path by path');

// A folder that is no repository: every path below is answered before git is asked.
$nowhere = sys_get_temp_dir() . '/agent_publish_only_files_' . getmypid();
foreach ($agent_files as $rel) {
	check(ReleaseCommit::publishWrite($nowhere, $rel) === true, "publishWrite() calls {$rel} a publish's own");
}
foreach ($agent_folders as $dir) {
	check(substr($dir, -1) === '/', "{$dir} ends in a slash, so a file beside the folder is not in it");
	check(ReleaseCommit::publishWrite($nowhere, $dir . 'a-built-program') === true, "publishWrite() calls a file under {$dir} a publish's own");
}

section('The agent never lists a manifest');

foreach (array_merge($agent_files, $agent_folders) as $rel) {
	check(!preg_match('~(plugin|theme)\.json$~', $rel) && strpos($rel, 'public_html/plugins/') !== 0 && strpos($rel, 'public_html/theme/') !== 0,
		"{$rel} is not a plugin's or theme's file");
}

harness_finish();
