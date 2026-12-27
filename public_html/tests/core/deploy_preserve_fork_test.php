<?php
/** @joinery-test
 * name: deploy_preserve_fork
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * What a deploy keeps (specs/package_replace_on_upload.md WP3).
 *
 * DeploymentHelper::copyPreservedToStaging() decides, extension by
 * extension, whether the live directory is carried into staging over the
 * incoming copy. The fork model's whole promise rests on one of its three
 * reasons: a LIVE manifest saying receives_upgrades: false is the operator's
 * copy, and the archive cannot override it. Each case below is a live tree
 * and a staging tree built by hand, and the check is which bytes are in
 * staging afterwards.
 *
 * Run: php tests/run.php --only=tests/core/deploy_preserve_fork_test.php
 *
 * @version 1.3 - a replaced copy: kept out of the list of packages, one per package, and carried by a deploy
 * @version 1.2 - a mark still queued for root counts
 * @version 1.1 - a live sandboxed plugin is kept
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$work = harness_scratch_dir('deploy_preserve_fork') . '/run-' . getmypid();
$rmtree = function ($p) use (&$rmtree) {
	foreach (glob(rtrim($p, '/') . '/{,.}*', GLOB_BRACE) ?: array() as $f) {
		if (basename($f) === '.' || basename($f) === '..') continue;
		is_dir($f) && !is_link($f) ? $rmtree($f) : @unlink($f);
	}
	@rmdir($p);
};
$rmtree($work);
@mkdir($work, 0770, true);
harness_defer(function () use ($work, $rmtree) { $rmtree($work); });

/**
 * One extension in one tree: a manifest (or none, or garbage) and a marker
 * file whose content says which copy this is.
 */
$put = function (string $tree, string $sub, string $name, $manifest, string $marker) {
	$dir = "$tree/$sub/$name";
	@mkdir($dir, 0770, true);
	$file = $sub === 'theme' ? 'theme.json' : 'plugin.json';
	if ($manifest === 'garbage') {
		file_put_contents("$dir/$file", '{not json');
	} elseif ($manifest !== null) {
		file_put_contents("$dir/$file", json_encode($manifest));
	}
	file_put_contents("$dir/MARKER", $marker);
};
$marker = function (string $tree, string $sub, string $name): string {
	return (string)@file_get_contents("$tree/$sub/$name/MARKER");
};

section('preserveReason(): the reasons, in order, and nothing else');

$live = "$work/reason/live";
$stage = "$work/reason/stage";
$put($live, 'plugins', 'absent', array('receives_upgrades' => true), 'live');
check(DeploymentHelper::preserveReason("$live/plugins/absent", "$stage/plugins/absent", 'plugin.json') === 'not in staging',
	'an extension the archive does not carry is preserved: not in staging');

$put($live, 'plugins', 'fork', array('receives_upgrades' => false), 'live');
$put($stage, 'plugins', 'fork', array('receives_upgrades' => true), 'incoming');
$reason = DeploymentHelper::preserveReason("$live/plugins/fork", "$stage/plugins/fork", 'plugin.json');
check(strpos($reason, 'local fork') === 0, 'a LIVE false is a local fork, whatever the incoming manifest says', $reason);

$put($live, 'plugins', 'shipped_preserved', array('receives_upgrades' => true), 'live');
$put($stage, 'plugins', 'shipped_preserved', array('receives_upgrades' => false), 'incoming');
$reason = DeploymentHelper::preserveReason("$live/plugins/shipped_preserved", "$stage/plugins/shipped_preserved", 'plugin.json');
check(strpos($reason, 'published as preserved') === 0, 'an incoming false is a package published as preserved', $reason);

$put($live, 'plugins', 'plain', array('receives_upgrades' => true), 'live');
$put($stage, 'plugins', 'plain', array('receives_upgrades' => true), 'incoming');
check(DeploymentHelper::preserveReason("$live/plugins/plain", "$stage/plugins/plain", 'plugin.json') === '',
	'true on both sides: the incoming copy stands');

// A sandboxed plugin is never shipped: one of its name in a release is
// someone else's, and the live one stays.
@mkdir("$live/plugins/sbxmod", 0770, true);
file_put_contents("$live/plugins/sbxmod/manifest.json", '{"name":"sbxmod"}');
@mkdir("$live/plugins/sbxmod/src", 0770, true);
file_put_contents("$live/plugins/sbxmod/src/main.php", "<?php\n");
$put($stage, 'plugins', 'sbxmod', array('receives_upgrades' => true), 'incoming');
$reason = DeploymentHelper::preserveReason("$live/plugins/sbxmod", "$stage/plugins/sbxmod", 'plugin.json');
check(strpos($reason, 'sandboxed plugin') === 0, 'a live sandboxed plugin is kept, whatever the release carries', $reason);

$put($live, 'plugins', 'silent', array('name' => 'silent'), 'live');
$put($stage, 'plugins', 'silent', array('name' => 'silent'), 'incoming');
check(DeploymentHelper::preserveReason("$live/plugins/silent", "$stage/plugins/silent", 'plugin.json') === '',
	'a manifest that does not mention the flag says nothing, and the incoming copy stands');

$put($live, 'plugins', 'garbled', 'garbage', 'live');
$put($stage, 'plugins', 'garbled', 'garbage', 'incoming');
check(DeploymentHelper::preserveReason("$live/plugins/garbled", "$stage/plugins/garbled", 'plugin.json') === '',
	'a manifest that is not JSON says nothing');

$put($live, 'plugins', 'nomanifest', null, 'live');
$put($stage, 'plugins', 'nomanifest', null, 'incoming');
check(DeploymentHelper::preserveReason("$live/plugins/nomanifest", "$stage/plugins/nomanifest", 'plugin.json') === '',
	'no manifest at all says nothing');

// The string 'false' and 0 are not false: only the JSON boolean is the mark.
$put($live, 'plugins', 'stringy', array('receives_upgrades' => 'false'), 'live');
$put($stage, 'plugins', 'stringy', array('receives_upgrades' => true), 'incoming');
check(DeploymentHelper::preserveReason("$live/plugins/stringy", "$stage/plugins/stringy", 'plugin.json') === '',
	'only the JSON boolean false is the fork mark; a string is not');

section('A replaced copy is kept where nothing that lists the packages meets it');

// One plugin with an admin page and a data class, replaced by the installer's
// own two calls. The kept copy holds the same class and the same page.
$site = "$work/replace";
$parent = "$site/plugins";
$place = function (string $marker) use ($site, $put) {
	$put($site, 'plugins', 'shelf', array('name' => 'shelf'), $marker);
	@mkdir("$site/plugins/shelf/data", 0770, true);
	@mkdir("$site/plugins/shelf/admin", 0770, true);
	file_put_contents("$site/plugins/shelf/data/shelf_items_class.php", "<?php\nclass ShelfItem {}\n");
	file_put_contents("$site/plugins/shelf/admin/admin_shelf.php", "<?php\n/** @joinery-admin class=content */\n");
};
$put($site, 'plugins', 'shelf_two', array('name' => 'shelf_two'), 'another plugin');
$place('first');
$umask = umask(077);
$kept = DeploymentHelper::setAsidePackage($parent, 'shelf');
umask($umask);
check(preg_match('#^\.replaced/shelf\.\d{14}$#', $kept) === 1 && $marker($site, 'plugins', $kept) === 'first' && !file_exists("$parent/shelf"),
	'the installed copy is moved to .replaced/<name>.<UTC time>, whole', $kept);
check((fileperms("$parent/.replaced") & 0777) === 0755, 'in a folder others can read, whatever the umask');
$place('second');
check(glob("$parent/*/data") === array("$parent/shelf/data") && array_keys(harness_plugin_manifests($parent)) === array("$parent/shelf/plugin.json", "$parent/shelf_two/plugin.json"),
	'a list of the plugins\' data folders and manifests holds the live copy alone', json_encode(glob("$parent/*/*")));
$pages = AccessDeclarations::pages($site);
check(count($pages) === 1 && ($pages['/plugins/shelf/admin/admin_shelf']['plugin'] ?? '') === 'shelf',
	'and so does the platform\'s own list of admin pages', json_encode($pages));
check(!file_exists("$parent/.replaced/plugin.json") && !is_dir("$parent/.replaced/data"),
	'a list that also reads dot folders finds no manifest and no class directly in it');
check(DeploymentHelper::setAsidePackage($parent, 'not_there') === '', 'a package that is not there is not moved, and the answer says so');

// The newest only, per package; one an earlier release left beside the plugins goes too.
rename("$parent/$kept", "$parent/.replaced/shelf.20260101000000");
$put($site, 'plugins', '.replaced/shelf_two.20260101000000', null, 'another plugin\'s copy');
$put($site, 'plugins', 'shelf.replaced.20251231000000', array('name' => 'shelf'), 'beside');
$second = DeploymentHelper::setAsidePackage($parent, 'shelf');
$place('third');
$removed = DeploymentHelper::pruneReplacedCopies($parent, 'shelf');
sort($removed);
check($removed === array('.replaced/shelf.20260101000000', 'shelf.replaced.20251231000000') && $marker($site, 'plugins', $second) === 'second',
	'only the newest copy of a package remains', json_encode($removed));
check($marker($site, 'plugins', '.replaced/shelf_two.20260101000000') === 'another plugin\'s copy' && $marker($site, 'plugins', 'shelf') === 'third',
	'another plugin whose name starts the same keeps its copy, and the live plugin is untouched');
check(DeploymentHelper::pruneReplacedCopies($parent, 'shelf') === array(), 'and a second pass removes nothing');

$linked = "$work/linked/plugins";
@mkdir("$linked/shelf", 0770, true);
@mkdir("$work/elsewhere", 0770, true);
symlink("$work/elsewhere", "$linked/.replaced");
check(DeploymentHelper::setAsidePackage($linked, 'shelf') === '' && is_dir("$linked/shelf") && glob("$work/elsewhere/*") === array(),
	'a link where the folder belongs is not followed: nothing is moved');

section('copyPreservedToStaging(): the bytes that end up in staging');

$live = "$work/copy/live";
$stage = "$work/copy/stage";
// themes: one of each reason, and one that is simply upgraded
$put($live, 'theme', 'uploaded_only', array('receives_upgrades' => true), 'live');
$put($live, 'theme', 'forked', array('receives_upgrades' => false, 'version' => '1.0.0'), 'live-fork');
$put($stage, 'theme', 'forked', array('receives_upgrades' => true, 'version' => '1.4.0'), 'incoming');
$put($live, 'theme', 'preserved_by_publisher', array('receives_upgrades' => true), 'live');
$put($stage, 'theme', 'preserved_by_publisher', array('receives_upgrades' => false), 'incoming');
$put($live, 'theme', 'upgraded', array('receives_upgrades' => true), 'live');
$put($stage, 'theme', 'upgraded', array('receives_upgrades' => true), 'incoming');
// plugins: a fork and an upgrade, so the plugin half is held to the same rule
$put($live, 'plugins', 'forkplug', array('receives_upgrades' => false), 'live-fork');
$put($stage, 'plugins', 'forkplug', array('receives_upgrades' => true), 'incoming');
$put($live, 'plugins', 'plainplug', array('receives_upgrades' => true), 'live');
$put($stage, 'plugins', 'plainplug', array('receives_upgrades' => true), 'incoming');
// replaced copies: where they are kept, and one lying beside the packages
$put($live, 'plugins', '.replaced/plainplug.20260101000000', array('receives_upgrades' => true), 'kept plugin');
$put($live, 'plugins', 'forkplug.replaced.20260102000000', array('receives_upgrades' => false), 'beside plugin');
$put($live, 'theme', '.replaced/forked.20260103000000', array('receives_upgrades' => false), 'kept theme');
// a plain file under theme/ is not an extension and is skipped
file_put_contents("$live/theme/README", 'x');

$result = DeploymentHelper::copyPreservedToStaging($live, $stage, false);
check($result['success'] === true && $result['errors'] === array(), 'the copy reports success', json_encode($result));
check($result['themes_copied'] === 3 && $result['themes_skipped'] === 1, 'three themes preserved, one left to upgrade',
	$result['themes_copied'] . '/' . $result['themes_skipped']);
check($result['plugins_copied'] === 1 && $result['plugins_skipped'] === 1, 'one plugin preserved, one left to upgrade',
	$result['plugins_copied'] . '/' . $result['plugins_skipped']);

check($marker($stage, 'theme', 'uploaded_only') === 'live', 'a theme the archive does not carry is now in staging');
check($marker($stage, 'theme', 'forked') === 'live-fork', 'the fork\'s live bytes replaced the incoming copy in staging');
$staged_fork = json_decode((string)file_get_contents("$stage/theme/forked/theme.json"), true);
check(is_array($staged_fork) && $staged_fork['receives_upgrades'] === false && $staged_fork['version'] === '1.0.0',
	'and the fork\'s own manifest travelled with it, so the next deploy sees the mark again');
check($marker($stage, 'theme', 'preserved_by_publisher') === 'live', 'a package published as preserved keeps the live copy');
check($marker($stage, 'theme', 'upgraded') === 'incoming', 'a theme true on both sides is the incoming copy');
check($marker($stage, 'plugins', 'forkplug') === 'live-fork', 'a forked plugin keeps its live bytes');
check($marker($stage, 'plugins', 'plainplug') === 'incoming', 'a plain plugin is the incoming copy');
check($marker($stage, 'plugins', '.replaced/plainplug.20260101000000') === 'kept plugin' && $marker($stage, 'theme', '.replaced/forked.20260103000000') === 'kept theme',
	'a replaced copy, which no release holds, is carried');
check($marker($stage, 'plugins', '.replaced/forkplug.20260102000000') === 'beside plugin' && glob("$stage/plugins/*.replaced.*") === array(),
	'one lying beside the plugins is carried to where they are kept');
check($result['plugins_kept'] === array('forkplug'), 'and none is named as a plugin the deploy kept', json_encode($result['plugins_kept']));
check(!file_exists("$stage/theme/README"), 'a plain file under theme/ is not carried');

$linked_live = "$work/copy/linked_live";
$linked_stage = "$work/copy/linked_stage";
foreach (array("$linked_live/plugins", "$linked_live/theme", "$linked_stage/plugins", "$linked_stage/theme", "$work/private/keys") as $dir) { @mkdir($dir, 0770, true); }
file_put_contents("$work/private/keys/key", 'private');
symlink("$work/private", "$linked_live/plugins/.replaced");
$result = DeploymentHelper::copyPreservedToStaging($linked_live, $linked_stage, false);
check($result['success'] === true && !file_exists("$linked_stage/plugins/.replaced") && is_file("$work/private/keys/key"),
	'a link where the live tree keeps its copies is not followed: nothing beyond it is copied into the site', json_encode($result));

$blocked = "$work/copy/blocked";
@mkdir("$blocked/plugins", 0770, true);
symlink("$work/elsewhere", "$blocked/plugins/.replaced");
$result = DeploymentHelper::copyPreservedToStaging($live, $blocked, false);
check($result['success'] === false && in_array('Failed to copy replaced copy: plugins/.replaced/plainplug.20260101000000', $result['errors'], true),
	'a replaced copy that cannot be carried fails the step and is named: the swap would lose it', json_encode($result['errors']));

section('Updates turned on: a live true lets the next deploy replace the fork');

// The operator turned Updates from Joinery on: set_receives_upgrades wrote true into
// the live manifest. Same trees, next deploy.
$manifest = json_decode((string)file_get_contents("$live/theme/forked/theme.json"), true);
$manifest['receives_upgrades'] = true;
file_put_contents("$live/theme/forked/theme.json", json_encode($manifest));
$put($stage, 'theme', 'forked', array('receives_upgrades' => true, 'version' => '1.4.0'), 'incoming');
$result = DeploymentHelper::copyPreservedToStaging($live, $stage, false);
check($marker($stage, 'theme', 'forked') === 'incoming', 'after updates are turned on the incoming copy stands');

section('queuedUpdateMarks(): a mark root has not written yet counts');

$queue = "$work/queue";
@mkdir("$queue/running", 0770, true);
$ask = function (string $id, string $type, string $name, bool $value, string $sub = '', string $kind = 'set_receives_upgrades') use ($queue) {
	file_put_contents("$queue/$sub$id.json", json_encode(array('kind' => $kind,
		'args' => array('type' => $type, 'name' => $name, 'value' => $value))));
};
check(DeploymentHelper::queuedUpdateMarks("$work/none", "$work/none/running") === array(), 'no queue says nothing');
$ask('1800000001-aaaaaaaa', 'plugin', 'kept', false);
$ask('1800000002-aaaaaaaa', 'theme', 'keptskin', false, 'running/');
$ask('1800000003-aaaaaaaa', 'plugin', 'turned', false);
$ask('1800000004-aaaaaaaa', 'plugin', 'turned', true);
$ask('1800000005-aaaaaaaa', 'plugin', 'other', false, '', 'install_plugin');
file_put_contents("$queue/1800000006-aaaaaaaa.json", '{broken');
$marks = DeploymentHelper::queuedUpdateMarks($queue, "$queue/running");
check($marks == array('plugin/kept' => false, 'theme/keptskin' => false, 'plugin/turned' => true),
	'waiting and running marks are read, the newest wins, other requests and broken files are not marks', json_encode($marks));

$live = "$work/queued/live";
$stage = "$work/queued/stage";
foreach (array('plugins' => 'kept', 'theme' => 'keptskin') as $sub => $name) {
	$file = $sub === 'theme' ? 'theme.json' : 'plugin.json';
	$put($live, $sub, $name, array('receives_upgrades' => true), 'edited');
	$put($stage, $sub, $name, array('receives_upgrades' => true), 'incoming');
	check(DeploymentHelper::preserveReason("$live/$sub/$name", "$stage/$sub/$name", $file, array()) === '',
		"$name: with nothing queued the incoming copy stands");
	check(strpos(DeploymentHelper::preserveReason("$live/$sub/$name", "$stage/$sub/$name", $file, $marks), 'local fork') === 0,
		"$name: Keep my changes protects the edit before root has written the mark");
}
check(DeploymentHelper::preserveReason("$live/theme/keptskin", "$stage/theme/keptskin", 'theme.json', array('plugin/keptskin' => false)) === '',
	'a plugin\'s mark says nothing about a theme of the same name');
$put($live, 'plugins', 'turned', array('receives_upgrades' => false), 'edited');
$put($stage, 'plugins', 'turned', array('receives_upgrades' => true), 'incoming');
check(DeploymentHelper::preserveReason("$live/plugins/turned", "$stage/plugins/turned", 'plugin.json', $marks) === '',
	'a queued true replaces the fork, as the page said the next deploy would');

$rmtree($work);
harness_finish();
