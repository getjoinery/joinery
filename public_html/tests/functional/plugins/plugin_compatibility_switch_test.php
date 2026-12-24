<?php
/** @joinery-test
 * name: plugin_compatibility_switch
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * timeout: 300
 * covers: [public_html/includes/PluginManager.php, public_html/includes/PluginCompatibility.php, public_html/includes/PluginCompatibilityState.php, public_html/includes/PluginCompatibilityRefusal.php]
 */
/**
 * What PluginManager does with the compatibility check's findings
 * (docs/plugin_developer_guide.md, "Reaching core and other plugins").
 *
 * Five fixture plugins are written under plugins/ for the run and removed
 * after it: a target; a plugin built on it (it "uses" it and calls one of its
 * static methods); a plugin that requires that one; one that requires that; and a plugin that calls a
 * method the target never had. The target's method is taken away and put back
 * by rewriting its file.
 *
 * Pinned:
 *  - a target re-installed without the method switches the plugin off, the
 *    plugin that requires it first, and the rows say why;
 *  - a switch-on is refused while the method is missing, and the row holds
 *    what it lost AFTER the refusal;
 *  - it comes back on by itself once the method is back, and the plugin that
 *    went down with it follows;
 *  - nothing comes back after "Keep it off";
 *  - an upgrade's switch-off that did not land is put back without judging,
 *    and is not judged by a sync before that;
 *  - a superadmin's switch-on over the items stands: they switch nothing off;
 *  - a plugin the theme needs, or that a plugin the theme needs requires,
 *    stays on, and nothing of its group is switched off;
 *  - a deactivate.php that throws still ends with the plugin off;
 *  - one try at coming back: a failure leaves it off with a note;
 *  - an install is never refused for a conflict; the items are stored;
 *  - what the upgrade's tool does with findings (applyUpgradeFindings()): off
 *    with marks, a second run, a put-back, an unknown format.
 *
 * Run: php tests/run.php db --filter=plugin_compatibility_switch
 *
 * @version 1.1 - PluginManager::applyUpgradeFindings(), the body of the upgrade's tool
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/test_plugins.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

/** The manager with the theme question answered by the test. */
class CompatibilityTestPluginManager extends PluginManager {
	public $held = array();
	public $cannot_go = array();
	public function deactivate($name) {
		if (in_array($name, $this->cannot_go, true)) { throw new Exception("$name cannot be switched off (test)"); }
		parent::deactivate($name);
	}
	public function themeHold($name): string {
		return in_array($name, $this->held, true) ? "Cannot deactivate plugin '$name': the active theme requires it (test)." : parent::themeHold($name);
	}
}

$pm = new CompatibilityTestPluginManager();
$db = DbConnector::get_instance()->get_db_link();
$T = 'zzcompattarget';
$P = 'zzcompatbuilt';
$D = 'zzcompatneeds';
$Q = 'zzcompatnever';
$E = 'zzcompatdeeper';
$ALL = array($Q, $E, $D, $P, $T);

$write = function (string $path, string $content) {
	@mkdir(dirname($path), 0755, true);
	@chmod(dirname($path), 0755);
	file_put_contents($path, $content);
	@chmod($path, 0644);
	if (function_exists('opcache_invalidate')) { @opcache_invalidate($path, true); }
	clearstatcache();
};
$dir = function (string $name): string { return PathHelper::getIncludePath('plugins/' . $name); };
$clean = function () use ($ALL, $dir, $db) {
	foreach ($ALL as $name) {
		harness_remove_tree($dir($name));
		$db->prepare('DELETE FROM plg_plugins WHERE plg_name = ?')->execute(array($name));
	}
};
$manifest = function (string $name, array $more) use ($write, $dir) {
	$write($dir($name) . '/plugin.json', json_encode(array(
		'name' => 'Compatibility fixture ' . $name, 'version' => '1.0.0', 'description' => 'Harness fixture; safe to delete',
	) + $more, JSON_PRETTY_PRINT));
};
$target = function (bool $with_method) use ($write, $dir, $T) {
	$write($dir($T) . '/includes/ZzCompatBox.php', "<?php\nclass ZzCompatBox {\n\tconst KEPT = 1;\n"
		. ($with_method ? "\tpublic static function open_box(\$a) { return \$a; }\n" : '') . "}\n");
	PluginCompatibilityState::reset();
};
$state = function (string $name): array { return PluginCompatibilityState::read(Plugin::get_by_plugin_name($name)); };
$is_on = function (string $name): bool { $row = Plugin::get_by_plugin_name($name); return $row && $row->is_active(); };
$names = function (array $items): array { return array_map(function ($i) { return $i['kind'] . ' ' . $i['name']; }, $items); };
// Everything on and fitting, every row clean.
$fresh = function () use ($pm, $target, $manifest, $ALL, $T, $P, $D, $E, $db, $is_on) {
	$pm->held = array();
	$pm->cannot_go = array();
	$GLOBALS['zzcompat_hook_throws'] = false;
	$target(true);
	$manifest($P, array('uses' => array($T)));
	$db->prepare("UPDATE plg_plugins SET plg_compatibility = NULL WHERE plg_name LIKE 'zzcompat%'")->execute();
	foreach (array($T, $P, $D, $E) as $name) {
		if (!$is_on($name)) { $pm->activate($name); }
	}
};
$lost_item = array('target' => $T, 'kind' => 'method', 'name' => 'ZzCompatBox::open_box', 'where' => 'includes/ZzCompatUser.php:4');

$clean();
harness_defer($clean);

$manifest($T, array());
$target(true);
$manifest($P, array('uses' => array($T)));
$write($dir($P) . '/includes/ZzCompatUser.php', "<?php\nclass ZzCompatUser {\n\tpublic static function go() {\n\t\treturn ZzCompatBox::open_box(ZzCompatBox::KEPT);\n\t}\n}\n");
$write($dir($P) . '/deactivate.php', "<?php\nfunction {$P}_deactivate(\$by_check = null) {\n\t\$GLOBALS['zzcompat_by_check'] = \$by_check;\n\tif (!empty(\$GLOBALS['zzcompat_hook_throws'])) { throw new Exception('the hook failed'); }\n}\n");
$manifest($D, array('depends' => array($P => '*')));
$manifest($E, array('depends' => array($D => '*')));
foreach (array($T, $P, $D, $E) as $name) {
	$pm->install($name, false);
	$pm->activate($name);
}
check($is_on($T) && $is_on($P) && $is_on($D) && $is_on($E), 'the four fixtures are installed and on');
check($state($P) === array(), 'a plugin that fits has nothing stored', json_encode($state($P)));

section('A target re-installed without the method switches the plugin off');
$target(false);
$pm->install($T, false);
check(!$is_on($P), 'the plugin built on it is off');
check(($GLOBALS['zzcompat_by_check'] ?? null) === true, 'its deactivate.php was told the check does it', var_export($GLOBALS['zzcompat_by_check'] ?? null, true));
check(!$is_on($D) && !$is_on($E), 'and so are the plugin that requires that one, and the one that requires that');
check($is_on($T), 'the target itself stays on');
$sp = $state($P);
check(!empty($sp['off_by_check']) && $names((array)($sp['items'] ?? array())) === array('method ZzCompatBox::open_box'), 'its row says the check switched it off, and what it lost', json_encode($sp));
check(($state($D)['because_of'] ?? null) === $P && !empty($state($D)['off_by_check']), 'the other row names the plugin it went down with', json_encode($state($D)));

section('A switch-on is refused while the method is missing');
$refusal = null;
try { $pm->activate($P); } catch (Throwable $e) { $refusal = $e; }
check($refusal instanceof PluginCompatibilityRefusal, 'it is refused by the check', $refusal ? get_class($refusal) . ': ' . $refusal->getMessage() : 'no refusal');
check($refusal && strpos($refusal->getMessage(), 'ZzCompatBox::open_box') !== false && strpos($refusal->getMessage(), 'ZzCompatUser.php:4') !== false, 'the refusal names the method and where it is called', $refusal ? $refusal->getMessage() : '');
check(!$is_on($P), 'it stays off');
check($names((array)($state($P)['items'] ?? array())) === array('method ZzCompatBox::open_box'), 'the row holds what it lost after the refusal', json_encode($state($P)));
check(!empty($state($P)['off_by_check']), 'a refused switch-on does not stop it coming back by itself');
$lines = $pm->compatibilityComeBack();
check(!$is_on($P) && !$is_on($D) && !$is_on($E) && $lines === array(), 'a sync leaves all three off while the method is missing', implode(' | ', $lines));

section('It comes back on by itself once it fits');
$target(true);
$lines = $pm->compatibilityComeBack();
check($is_on($P), 'the plugin is back on', implode(' | ', $lines));
check($is_on($D) && $is_on($E), 'and the chain that went down with it follows in the same sync, whatever order the rows are in', implode(' | ', $lines));
$sp = $state($P);
check(empty($sp['off_by_check']) && empty($sp['items']) && ($sp['note_kind'] ?? '') === 'back', 'its row keeps one line saying it came back', json_encode($sp));
$pm->dismissCompatibilityNote($P);
$pm->dismissCompatibilityNote($D);
$pm->dismissCompatibilityNote($E);
check($state($P) === array() && $state($D) === array() && $state($E) === array(), 'dismissing the line leaves nothing', json_encode(array($state($P), $state($D))));

section('Keep it off');
$fresh();
$target(false);
$pm->install($T, false);
$pm->keepOffByChoice($P);
check(empty($state($P)['off_by_check']) && !empty($state($P)['items']), 'the mark goes and what it lost stays', json_encode($state($P)));
$target(true);
$lines = $pm->compatibilityComeBack();
check(!$is_on($P), 'it does not come back on by itself');
check(!$is_on($D) && ($state($D)['note_kind'] ?? '') === 'failed' && empty($state($D)['off_by_check']), 'the plugin that went down with it is told it will not come back by itself', json_encode($state($D)));
check(!$is_on($E) && ($state($E)['note_kind'] ?? '') === 'failed' && empty($state($E)['off_by_check']), 'and so is the one that requires that, in the same sync', json_encode($state($E)));
$pm->activate($P);
check($is_on($P) && empty($state($P)['items']), 'an admin can switch it on, and the row is clean', json_encode($state($P)));

section('A switch-off by an admin clears the mark');
$fresh();
$target(false);
$pm->install($T, false);
$target(true);
$pm->activate($P);
$pm->deactivate($P);
check($GLOBALS['zzcompat_by_check'] === false, 'its deactivate.php was told a person does it', var_export($GLOBALS['zzcompat_by_check'], true));
$lines = $pm->compatibilityComeBack();
check(!$is_on($P), 'a plugin an admin switched off afterwards stays off', implode(' | ', $lines));

section('An upgrade that did not land is put back without judging');
$fresh();
$release = PluginCompatibilityState::runningRelease();
check($release !== '', 'the running release is known', $release);
$result = $pm->switchOffByCheck($P, array($lost_item), $release);
check($result['outcome'] === 'off' && !$is_on($P) && !$is_on($D) && !$is_on($E), 'the upgrade\'s switch-off takes the chain down', json_encode($result));
check(($state($P)['from_release'] ?? '') === $release && isset($state($P)['before_run']), 'the row is marked for the running release', json_encode($state($P)));
$lines = $pm->compatibilityComeBack();
check(!$is_on($P), 'a sync before the swap does not switch it back on', implode(' | ', $lines));
$target(false); // even if the files would now refuse it
$lines = $pm->backOnAfterFailedUpgrade();
check($is_on($P) && $is_on($D) && $is_on($E), 'the whole chain is switched back on, without the check', implode(' | ', $lines));
check($state($P) === array() && $state($D) === array() && $state($E) === array(), 'and the rows are as they were', json_encode(array($state($P), $state($D), $state($E))));

section('A put-back does not undo a person\'s later choice, nor a plugin in the next run\'s findings');
$fresh();
$pm->switchOffByCheck($P, array($lost_item), $release);
$pm->keepOffByChoice($P);
check(!isset($state($P)['from_release']) && !isset($state($P)['before_run']), '"Keep it off" clears the upgrade\'s marks', json_encode($state($P)));
$pm->backOnAfterFailedUpgrade();
check(!$is_on($P), 'the put-back leaves it off');
$fresh();
$pm->switchOffByCheck($P, array($lost_item), $release);
$pm->backOnAfterFailedUpgrade(array($P));
check(!$is_on($P) && !empty($state($P)['off_by_check']), 'a plugin in the new run\'s findings is not switched on and off again', json_encode($state($P)));
$again = $pm->switchOffByCheck($P, array($lost_item), $release);
check($again['outcome'] === 'stored' && !empty($state($P)['off_by_check']) && isset($state($P)['before_run']), 'the new run refreshes its items and keeps its marks', json_encode($state($P)));

section('Switch on anyway');
$fresh();
$target(false);
$pm->install($T, false);
$pm->activateOverridingCheck($P);
check($is_on($P), 'the plugin is on over the missing method');
check($names((array)($state($P)['overridden'] ?? array())) === array('method ZzCompatBox::open_box') && empty($state($P)['items']), 'what was overridden is recorded', json_encode($state($P)));
$pm->install($T, false);
check($is_on($P), 'the target installed again does not switch it off');
check($pm->switchOffByCheck($P, array($lost_item), $release)['outcome'] === 'nothing' && $is_on($P), 'nor does an upgrade\'s switch-off for the same item');
$pm->deactivate($P);
$pm->activate($P);
check($is_on($P) && !empty($state($P)['overridden']), 'and it can be switched off and on again');
$other_item = array('target' => $T, 'kind' => 'constant', 'name' => 'ZzCompatBox::KEPT', 'where' => 'x.php:1');
check($pm->switchOffByCheck($P, array($lost_item, $other_item))['outcome'] === 'off', 'a different item still switches it off');

section('A plugin the theme needs stays on');
$fresh();
$pm->held = array($D);
$result = $pm->switchOffByCheck($P, array($lost_item), $release);
check($result['outcome'] === 'left_on', 'the outcome says it was left on', json_encode($result));
check($is_on($P) && $is_on($D) && $is_on($E), 'nothing of the group was switched off');
check(!empty($state($P)['left_on']) && !empty($state($P)['items']) && $state($D) === array(), 'the plugin\'s row says so, with what it lost', json_encode($state($P)));
check(strpos(implode(' ', $result['lines']), 'STAYS ON') !== false && strpos(implode(' ', $result['lines']), $D) !== false, 'the line for the transcript names the plugin that holds it', implode(' | ', $result['lines']));
$pm->backOnAfterFailedUpgrade();
check($state($P) === array(), 'a failed upgrade puts that row back too', json_encode($state($P)));
$pm->switchOffByCheck($P, array($lost_item));
$target(false);
$pm->compatibilityComeBack();
check(!empty($state($P)['left_on']), 'it keeps its items while the method is missing', json_encode($state($P)));
$target(true);
$lines = $pm->compatibilityComeBack();
check($state($P) === array() && $is_on($P), 'and the row is cleared once it fits', json_encode($state($P)));

section('A plugin left on is asked again');
$fresh();
$pm->held = array($D);
$target(false);
$pm->install($T, false);
check($is_on($P) && !empty($state($P)['left_on']), 'left on while the theme needs a plugin that requires it', json_encode($state($P)));
$pm->activateOverridingCheck($P);
check($is_on($P) && empty($state($P)['left_on']) && !empty($state($P)['overridden']), 'a superadmin can accept it as it is: the row keeps only what was overridden', json_encode($state($P)));
$fresh();
$pm->held = array($D);
$target(false);
$pm->install($T, false);
$pm->held = array();
$lines = $pm->compatibilityComeBack();
check(!$is_on($P) && !$is_on($D) && !$is_on($E) && !empty($state($P)['off_by_check']) && empty($state($P)['left_on']),
	'once the theme no longer needs it, the next sync switches it off', implode(' | ', $lines) . ' ' . json_encode($state($P)));

section('A run that marked a row keeps its mark');
$fresh();
$pm->held = array($D);
$pm->switchOffByCheck($P, array($lost_item), $release);
check(!empty($state($P)['left_on']) && ($state($P)['from_release'] ?? '') === $release, 'left on by a run, marked for the release', json_encode($state($P)));
$pm->held = array();
$pm->switchOffByCheck($P, array($lost_item), $release);
check(!$is_on($P) && ($state($P)['from_release'] ?? '') === $release && ($state($P)['before_run'] ?? null) === array('none' => true),
	'switched off by the next run of the same upgrade: the mark and what the row held before the first run are kept', json_encode($state($P)));
$pm->backOnAfterFailedUpgrade();
check($is_on($P) && $is_on($D) && $is_on($E) && $state($P) === array(), 'so a failed upgrade still puts it back', json_encode($state($P)));

section('A plugin that requires one in the next run\'s findings keeps its mark');
$fresh();
$pm->switchOffByCheck($P, array($lost_item), $release);
$lines = $pm->backOnAfterFailedUpgrade(array($P));
check(!$is_on($D) && !$is_on($E) && !empty($state($D)['off_by_check']) && !empty($state($E)['off_by_check']) && ($state($E)['from_release'] ?? '') === $release,
	'the plugins that went off with it are left as they are', implode(' | ', $lines) . ' ' . json_encode(array($state($D), $state($E))));
check(empty($state($D)['note']) && empty($state($E)['note']) && $lines === array(), 'with no note of a failure that never was', implode(' | ', $lines));
$pm->backOnAfterFailedUpgrade();
check($is_on($P) && $is_on($D) && $is_on($E), 'and a put-back that holds nothing off brings the whole chain back');

section('A mark from an earlier upgrade does not stand for this one');
$fresh();
$pm->switchOffByCheck($P, array($lost_item), 'an-earlier-release');
check(($state($P)['from_release'] ?? '') === 'an-earlier-release', 'marked for the earlier release', json_encode($state($P)));
$pm->switchOffByCheck($P, array($lost_item), $release);
check(($state($P)['from_release'] ?? '') === $release && !isset($state($P)['before_run']['from_release']) && !isset($state($P)['before_run']['before_run'])
	&& !empty($state($P)['before_run']['off_by_check']),
	'the next upgrade marks the row for itself, and what it held is the earlier state without its marks', json_encode($state($P)));
$pm->backOnAfterFailedUpgrade();
check(!$is_on($P) && !isset($state($P)['from_release']) && !empty($state($P)['off_by_check']), 'when it fails, the row goes back to what the earlier upgrade left', json_encode($state($P)));

section('A group of which one cannot be switched off');
$fresh();
$pm->cannot_go = array($D);
$result = $pm->switchOffByCheck($P, array($lost_item));
check($result['outcome'] === 'left_on' && $result['off'] === array(), 'the outcome says the plugin was left on', json_encode($result));
check($is_on($P) && $is_on($D) && $is_on($E), 'the one already switched off is switched back on: none of the group is off');
check(!empty($state($P)['left_on']) && $state($E) === array(), 'and its row is as it was', json_encode(array($state($P), $state($E))));
$pm->cannot_go = array();

section('A deactivate.php that throws');
$fresh();
$GLOBALS['zzcompat_hook_throws'] = true;
$result = $pm->switchOffByCheck($P, array($lost_item));
check($result['outcome'] === 'off' && !$is_on($P), 'the plugin still ends off', json_encode($result));
check(!empty($state($P)['off_by_check']), 'marked as switched off by the check', json_encode($state($P)));
check(($state($P)['note_kind'] ?? '') === 'failed' && strpos((string)($state($P)['note'] ?? ''), 'the hook failed') !== false, 'and its row says the hook failed', json_encode($state($P)));
$GLOBALS['zzcompat_hook_throws'] = false;

section('One try at coming back');
$fresh();
$pm->switchOffByCheck($P, array($lost_item));
$manifest($P, array('uses' => array($T), 'depends' => array('zzcompatnotthere' => '*')));
$lines = $pm->compatibilityComeBack();
check(!$is_on($P), 'a switch-on that fails for another reason leaves it off', implode(' | ', $lines));
$sp = $state($P);
check(empty($sp['off_by_check']) && ($sp['note_kind'] ?? '') === 'failed', 'the mark is cleared and a note says why', json_encode($sp));
$manifest($P, array('uses' => array($T)));
$pm->compatibilityComeBack();
check(!$is_on($P), 'the next sync does not try again');

section('An install is never refused for a conflict');
$fresh();
$manifest($Q, array('uses' => array($T)));
$write($dir($Q) . '/includes/ZzCompatNever.php', "<?php\nclass ZzCompatNever {\n\tpublic static function go() { return ZzCompatBox::never_was(1, 2); }\n}\n");
$error = '';
try { $pm->install($Q, false); } catch (Throwable $e) { $error = $e->getMessage(); }
check($error === '', 'the install succeeds', $error);
check($names((array)($state($Q)['items'] ?? array())) === array('method ZzCompatBox::never_was') && empty($state($Q)['off_by_check']), 'what is missing is stored, and it is not marked as switched off by the check', json_encode($state($Q)));
$refusal = null;
try { $pm->activate($Q); } catch (Throwable $e) { $refusal = $e; }
check($refusal instanceof PluginCompatibilityRefusal && !$is_on($Q), 'its switch-on is refused');
$write($dir($Q) . '/includes/ZzCompatNever.php', "<?php\nclass ZzCompatNever {\n\tpublic static function go() { return ZzCompatBox::open_box(1); }\n}\n");
$pm->install($Q, false);
check(empty($state($Q)['items']), 'installing files that fit clears what was stored', json_encode($state($Q)));
$pm->activate($Q);
check($is_on($Q), 'and it switches on');

section('What the upgrade\'s tool does with the findings');
$run = function ($payload) use ($pm) {
	$out = array('lines' => array(), 'done' => array());
	$pm->applyUpgradeFindings($payload, function ($line) use (&$out) { $out['lines'][] = $line; }, function ($name, $outcome) use (&$out) { $out['done'][$name] = $outcome; });
	return $out;
};
$fresh();
$payload = array('format' => 1, 'release' => 'the-incoming-release', 'findings' => array($P => array($lost_item)));
$off = $run($payload);
check(($off['done'][$P] ?? '') === 'off', 'the plugin is said to be off', json_encode($off));
check(!$is_on($P) && !$is_on($D) && !$is_on($E) && ($state($P)['from_release'] ?? '') === $release && ($state($E)['because_of'] ?? '') === $P,
	'the chain is off, marked for the running release', json_encode(array($state($P), $state($E))));
check(count($off['lines']) === 3, 'with a line for each plugin it switched off', json_encode($off['lines']));
$off2 = $run($payload);
check(($off2['done'][$P] ?? '') === 'stored' && !$is_on($P) && !$is_on($E) && !empty($state($E)['off_by_check']),
	'a second run after a killed one, same findings: nothing is switched on and off again', json_encode($off2));
$off3 = $run(array('format' => 1, 'release' => 'the-incoming-release', 'findings' => array()));
check($is_on($P) && $is_on($D) && $is_on($E) && $state($P) === array(), 'a run with no findings puts back what the killed run left off', json_encode($off3));
$run($payload);
$pm->keepOffByChoice($P);
$pm->backOnAfterFailedUpgrade();
check(!$is_on($P) && !isset($state($P)['from_release']), 'a plugin an admin chose to keep off after the switch-off stays off', json_encode($state($P)));
$fresh();
$same = $run(array('format' => 1, 'release' => $release, 'findings' => array($P => array($lost_item))));
check(($same['done'][$P] ?? '') === 'off' && !$is_on($P) && !isset($state($P)['from_release']), 'a run applying the release already running marks nothing', json_encode($state($P)));
$fresh();
$unknown = $run(array('format' => 2, 'findings' => array($P => array($lost_item))));
check($unknown['done'] === array() && count($unknown['lines']) === 1 && $is_on($P), 'a format this release does not know switches nothing off, and says so', json_encode($unknown));
$junk = $run(array('format' => 1, 'release' => 'x', 'findings' => array('Not A Name' => array($lost_item), $P => array('not an item', array('kind' => 'method')))));
check($junk['done'] === array() && $is_on($P), 'findings that are not in the item shape are dropped', json_encode($junk));

harness_finish();
