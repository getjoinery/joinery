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
 * @version 1.4 - the originals kept for local forks: a fork's incoming copy is kept as .next, .original/ is carried
 *                for forks and dropped for the rest (fork_combine_on_deploy.md D10)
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

// The same run: each fork's incoming copy went to .original/<name>.next, not away.
check($marker($stage, 'theme', '.original/forked.next') === 'incoming' && $marker($stage, 'plugins', '.original/forkplug.next') === 'incoming',
	'the copy the release brought of each fork is kept beside the packages as .next');
check(!file_exists("$stage/theme/.original/upgraded.next") && !file_exists("$stage/theme/.original/preserved_by_publisher.next")
	&& !file_exists("$stage/theme/.original/uploaded_only.next") && !file_exists("$stage/plugins/.original/plainplug.next"),
	'and of nothing else: not of a package that is upgraded, published as preserved, or not in the release');

section('copyPreservedToStaging(): the originals kept for local forks');

$o_live = "$work/orig/live";
$o_stage = "$work/orig/stage";
// A fork the release carries, holding a starting copy and an older .next.
$put($o_live, 'plugins', 'forkplug', array('receives_upgrades' => false), 'live-fork');
$put($o_stage, 'plugins', 'forkplug', array('receives_upgrades' => true, 'version' => '2.0.0'), 'incoming');
$put($o_live, 'plugins', '.original/forkplug.start', array('receives_upgrades' => true, 'version' => '1.0.0'), 'fork start');
$put($o_live, 'plugins', '.original/forkplug.next', array('receives_upgrades' => true, 'version' => '1.5.0'), 'older next');
// A fork no release carries: nothing new arrives for it.
$put($o_live, 'plugins', 'ownfork', array('receives_upgrades' => false), 'live-own');
$put($o_live, 'plugins', '.original/ownfork.start', array('receives_upgrades' => true), 'own start');
$put($o_live, 'plugins', '.original/ownfork.next', array('receives_upgrades' => true), 'own next');
// A package that takes updates, one published as preserved, one only uploaded and unmarked, and one that is gone: none is a fork.
$put($o_live, 'plugins', 'plainplug', array('receives_upgrades' => true), 'live');
$put($o_stage, 'plugins', 'plainplug', array('receives_upgrades' => true), 'incoming');
$put($o_live, 'plugins', 'preserved', array('receives_upgrades' => true), 'live');
$put($o_stage, 'plugins', 'preserved', array('receives_upgrades' => false), 'incoming');
$put($o_live, 'plugins', 'unmarked', array('receives_upgrades' => true), 'live');
foreach (array('plainplug', 'preserved', 'unmarked', 'gone') as $name) {
	$put($o_live, 'plugins', ".original/$name.start", array('receives_upgrades' => true), "$name start");
	$put($o_live, 'plugins', ".original/$name.next", array('receives_upgrades' => true), "$name next");
}
// What lies in the folder and is no kept copy.
file_put_contents("$o_live/plugins/.original/README", 'x');
$put($o_live, 'plugins', '.original/forkplug.old', array('receives_upgrades' => true), 'not a kept copy');
$put($o_live, 'plugins', '.original/fork.plug.start', array('receives_upgrades' => true), 'not a package name');
@mkdir("$work/orig/private/keys", 0770, true);
file_put_contents("$work/orig/private/keys/key", 'private');
symlink("$work/orig/private", "$o_live/plugins/.original/ownfork.link");
// A fork whose kept copy is a link under the right name.
$put($o_live, 'plugins', 'linkfork', array('receives_upgrades' => false), 'live-link');
symlink("$work/orig/private", "$o_live/plugins/.original/linkfork.start");
// The theme half.
$put($o_live, 'theme', 'forked', array('receives_upgrades' => false), 'live-fork');
$put($o_stage, 'theme', 'forked', array('receives_upgrades' => true, 'version' => '3.0.0'), 'incoming');
$put($o_live, 'theme', '.original/forked.start', array('receives_upgrades' => true), 'theme start');
$put($o_live, 'theme', 'plain', array('receives_upgrades' => true), 'live');
$put($o_stage, 'theme', 'plain', array('receives_upgrades' => true), 'incoming');
$put($o_live, 'theme', '.original/plain.start', array('receives_upgrades' => true), 'plain theme start');

$result = DeploymentHelper::copyPreservedToStaging($o_live, $o_stage, false);
check($result['success'] === true && $result['errors'] === array(), 'the copy reports success', json_encode($result));
check($marker($o_stage, 'plugins', 'forkplug') === 'live-fork' && $marker($o_stage, 'theme', 'forked') === 'live-fork',
	'a fork is kept whole, as before');
$kept_next = json_decode((string)@file_get_contents("$o_stage/plugins/.original/forkplug.next/plugin.json"), true);
check($marker($o_stage, 'plugins', '.original/forkplug.next') === 'incoming' && ($kept_next['version'] ?? null) === '2.0.0'
	&& ($kept_next['receives_upgrades'] ?? null) === true,
	'Joinery\'s staged copy of it becomes .next, every byte as the release brought it', json_encode($kept_next));
check($marker($o_stage, 'plugins', '.original/forkplug.start') === 'fork start', 'its starting copy is carried');
check(glob("$o_stage/plugins/.original/forkplug.*") === array("$o_stage/plugins/.original/forkplug.next", "$o_stage/plugins/.original/forkplug.start"),
	'the older .next gives way to the new one, and nothing else is kept under its name', json_encode(glob("$o_stage/plugins/.original/forkplug.*")));
check($marker($o_stage, 'plugins', '.original/ownfork.start') === 'own start' && $marker($o_stage, 'plugins', '.original/ownfork.next') === 'own next',
	'a fork no release carries keeps both its copies');
check($marker($o_stage, 'theme', '.original/forked.next') === 'incoming' && $marker($o_stage, 'theme', '.original/forked.start') === 'theme start',
	'a forked theme is held to the same: .next made, .start carried');
$dropped = array();
foreach (array('plainplug', 'preserved', 'unmarked', 'gone') as $name) {
	foreach (array('start', 'next') as $which) {
		if (file_exists("$o_stage/plugins/.original/$name.$which")) {
			$dropped[] = "$name.$which";
		}
	}
}
check($dropped === array() && !file_exists("$o_stage/theme/.original/plain.start"),
	'the kept copies of a package that is not a fork in staging are dropped: one that takes updates, one published as preserved, one never marked, one that is gone',
	json_encode($dropped));
check($marker($o_stage, 'plugins', 'plainplug') === 'incoming' && $marker($o_stage, 'plugins', 'preserved') === 'live' && $marker($o_stage, 'plugins', 'unmarked') === 'live',
	'and those packages are decided as before');
check(!file_exists("$o_stage/plugins/.original/README") && !file_exists("$o_stage/plugins/.original/forkplug.old")
	&& !file_exists("$o_stage/plugins/.original/fork.plug.start") && !file_exists("$o_stage/plugins/.original/ownfork.link")
	&& !is_link("$o_stage/plugins/.original/ownfork.link") && is_file("$work/orig/private/keys/key"),
	'what is not a kept copy is not carried: a loose file, another suffix, a name no package has, a link');
check(!file_exists("$o_stage/plugins/.original/linkfork.start") && !is_link("$o_stage/plugins/.original/linkfork.start")
	&& $marker($o_stage, 'plugins', 'linkfork') === 'live-link',
	'a link under a fork\'s kept name is not carried either: nothing behind it is copied into the site');
sort($result['plugins_kept']);
check($result['plugins_kept'] === array('forkplug', 'linkfork', 'ownfork', 'preserved', 'unmarked') && $result['plugins_copied'] === 5 && $result['plugins_skipped'] === 1
	&& $result['themes_copied'] === 1 && $result['themes_skipped'] === 1 && !file_exists("$o_stage/plugins/.original/.original"),
	'the folder is passed over by both loops: it is neither kept nor counted as a package', json_encode($result));
check((fileperms("$o_stage/plugins/.original") & 0777) === 0755 && !is_link("$o_stage/plugins/.original"), 'it is a real folder, 755');

// The next deploy: the fork is still a fork, so what it holds is carried again, and the newer release's copy is the .next.
$stage2 = "$work/orig/stage2";
$put($stage2, 'plugins', 'forkplug', array('receives_upgrades' => true, 'version' => '2.1.0'), 'incoming again');
$result = DeploymentHelper::copyPreservedToStaging($o_stage, $stage2, false);
check($result['success'] === true && $marker($stage2, 'plugins', '.original/forkplug.next') === 'incoming again'
	&& $marker($stage2, 'plugins', '.original/forkplug.start') === 'fork start' && $marker($stage2, 'plugins', '.original/ownfork.next') === 'own next',
	'a later deploy carries the starting copy on and keeps the newer release\'s copy as .next', json_encode($result));
// A release that no longer carries the fork leaves its .next as it is.
$stage3 = "$work/orig/stage3";
@mkdir("$stage3/plugins", 0770, true);
@mkdir("$stage3/theme", 0770, true);
$result = DeploymentHelper::copyPreservedToStaging($stage2, $stage3, false);
check($result['success'] === true && $marker($stage3, 'plugins', '.original/forkplug.next') === 'incoming again'
	&& $marker($stage3, 'plugins', '.original/forkplug.start') === 'fork start',
	'and where a release does not carry the fork, both its kept copies are carried as they are', json_encode($result));

// A link where the live tree keeps them is not followed.
$linked_live = "$work/orig/linked_live";
$linked_stage = "$work/orig/linked_stage";
foreach (array("$linked_live/plugins", "$linked_live/theme", "$linked_stage/plugins", "$linked_stage/theme") as $dir) { @mkdir($dir, 0770, true); }
$put($linked_live, 'plugins', 'ownfork', array('receives_upgrades' => false), 'live-own');
$put("$work/orig", 'private', 'ownfork.start', array('receives_upgrades' => true), 'behind the link');
symlink("$work/orig/private", "$linked_live/plugins/.original");
$result = DeploymentHelper::copyPreservedToStaging($linked_live, $linked_stage, false);
check($result['success'] === true && !file_exists("$linked_stage/plugins/.original") && $marker($linked_stage, 'plugins', 'ownfork') === 'live-own',
	'a link where the live tree keeps its originals is not followed: nothing beyond it is copied into the site', json_encode($result));

// A link where staging would keep them: nothing is written through it, and the step fails by name.
$blocked = "$work/orig/blocked";
@mkdir("$blocked/plugins", 0770, true);
@mkdir("$blocked/theme", 0770, true);
@mkdir("$work/orig/elsewhere", 0770, true);
$put($blocked, 'plugins', 'forkplug', array('receives_upgrades' => true, 'version' => '2.0.0'), 'incoming');
symlink("$work/orig/elsewhere", "$blocked/plugins/.original");
$result = DeploymentHelper::copyPreservedToStaging($o_live, $blocked, false);
check($result['success'] === false && in_array("Failed to keep Joinery's copy of plugin: forkplug", $result['errors'], true)
	&& in_array('Failed to copy kept original: plugins/.original/forkplug.start', $result['errors'], true),
	'an incoming copy or a kept original that cannot be kept fails the step and is named', json_encode($result['errors']));
check(glob("$work/orig/elsewhere/*") === array() && $marker($blocked, 'plugins', 'forkplug') === 'live-fork',
	'nothing is written through the link, and the fork itself is still kept whole');

// The incoming copy alone, with no kept original that fails beside it, of a plugin and of a theme.
foreach (array('plugins' => 'plugin', 'theme' => 'theme') as $type_dir => $type) {
	$put("$work/orig/alone_live_$type", $type_dir, 'forked', array('receives_upgrades' => false), 'live-fork');
	$put("$work/orig/alone_stage_$type", $type_dir, 'forked', array('receives_upgrades' => true), 'incoming');
	symlink("$work/orig/elsewhere", "$work/orig/alone_stage_$type/$type_dir/.original");
	$result = DeploymentHelper::copyPreservedToStaging("$work/orig/alone_live_$type", "$work/orig/alone_stage_$type", false);
	check($result['success'] === false && $result['errors'] === array("Failed to keep Joinery's copy of $type: forked"),
		"the incoming copy of a $type that cannot be kept is enough to fail the step", json_encode($result));
}

// The two reasons that mean a local fork, and no other, keep the incoming copy.
$is_fork_reason = new ReflectionMethod('DeploymentHelper', 'isForkReason');
$by_reason = array();
foreach (array('not in staging', 'sandboxed plugin (never shipped by a release)', 'local fork (Updates from Joinery was just turned off)',
		'local fork (live manifest says receives_upgrades=false)', 'published as preserved (incoming manifest says receives_upgrades=false)', '') as $reason) {
	$by_reason[$reason] = $is_fork_reason->invoke(null, $reason);
}
check(array_keys(array_filter($by_reason)) === array('local fork (Updates from Joinery was just turned off)', 'local fork (live manifest says receives_upgrades=false)'),
	'a switch-off still queued for root counts as a fork here too; a sandboxed plugin, a preserved package and one not in the release do not',
	json_encode($by_reason));
$q_live = "$work/orig/q_live";
$q_stage = "$work/orig/q_stage";
$put($q_live, 'plugins', 'kept', array('receives_upgrades' => true), 'edited');
$put($q_stage, 'plugins', 'kept', array('receives_upgrades' => true), 'incoming');
$reason = DeploymentHelper::preserveReason("$q_live/plugins/kept", "$q_stage/plugins/kept", 'plugin.json', array('plugin/kept' => false));
check($is_fork_reason->invoke(null, $reason) === true, 'and that is the reason preserveReason() gives for a queued switch-off', $reason);

// The self-update puts DeploymentHelper and PackageSignature in place and runs
// the upgrade again on the old core: the step may ask nothing else of core. Here
// PathHelper is one that knows none of today's methods.
$old_core = "$work/orig/old_core.php";
file_put_contents($old_core, '<?php
class PathHelper { public static function getIncludePath($p) { return ' . var_export(dirname(__DIR__, 2), true) . ' . "/" . $p; } }
require PathHelper::getIncludePath("includes/PackageSignature.php");
require PathHelper::getIncludePath("includes/DeploymentHelper.php");
echo json_encode(DeploymentHelper::copyPreservedToStaging($argv[1], $argv[2], false));
');
$put("$work/orig/old_live", 'plugins', 'forkplug', array('receives_upgrades' => false), 'live-fork');
$put("$work/orig/old_stage", 'plugins', 'forkplug', array('receives_upgrades' => true), 'incoming');
$put("$work/orig/old_stage", 'plugins', '.original/forkplug.next', array('receives_upgrades' => true), 'in the way');
$said = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($old_core) . ' ' . escapeshellarg("$work/orig/old_live") . ' '
	. escapeshellarg("$work/orig/old_stage") . ' 2>&1');
$answer = json_decode($said, true);
check(is_array($answer) && $answer['success'] === true && $marker("$work/orig/old_stage", 'plugins', '.original/forkplug.next') === 'incoming'
	&& $marker("$work/orig/old_stage", 'plugins', 'forkplug') === 'live-fork',
	'a fork is kept, and its incoming copy with it, on a core that is older than this file', substr($said, 0, 400));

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
