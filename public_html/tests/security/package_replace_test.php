<?php
/** @joinery-test
 * name: package_replace
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/utils/install_extension.php]
 */
/**
 * Replacing an installed package from an upload, and the fork model
 * (specs/package_replace_on_upload.md WP1, WP3).
 *
 * The dispatcher and the installer run as root, from a request file the web
 * user wrote, so what they will and will not do on the strength of that file
 * is pinned here by reading their source — the same way root_request_test
 * pins the acknowledgement. The fork mark and the refusals are exercised on
 * the managers against the tree this box runs.
 *
 * Run: php tests/run.php --only=tests/security/package_replace_test.php
 *
 * @version 1.4 - the warning says what an unsigned copy of a Joinery plugin cannot do
 * @version 1.3 - the copy is set aside by DeploymentHelper::setAsidePackage(), run in deploy_preserve_fork_test
 * @version 1.2 - the fork's record: read before the old copy moves, never brought by an upload, carried
 *                after the mark (fork_record.md D5)
 * @version 1.1 - declares the installer it reads as covered, so a change to it reruns this
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$dispatcher = (string)file_get_contents(PathHelper::getIncludePath('utils/root_request.php'));
$installer  = (string)file_get_contents(PathHelper::getIncludePath('utils/install_extension.php'));
$managers   = (string)file_get_contents(PathHelper::getIncludePath('includes/AbstractExtensionManager.php'));
$page       = (string)file_get_contents(PathHelper::getIncludePath('includes/PackageInstallPage.php'));

section('The dispatcher passes --replace only for a literal true');

$package_case = substr($dispatcher, strpos($dispatcher, "case 'install_package'"));
$package_case = substr($package_case, 0, strpos($package_case, "\tcase '"));
check(strpos($package_case, "(\$args['replace'] ?? false) === true") !== false,
	'the request\'s replace argument counts only when it is the boolean true');
check(strpos($package_case, "\$cmd .= ' --replace'") !== false,
	'and then the installer is handed --replace and nothing else from it');
check(substr_count($package_case, "' --replace'") === 1, 'there is one place --replace is added');

section('The installer sets a live copy aside only after the verdict and the acknowledgement');

$verify_at   = strpos($installer, 'install_extension_verify($dir, $tree_rel . $staged_name, true)');
$refuse_at   = strpos($installer, 'exit(EXIT_UNVERIFIED);');
$aside_at    = strpos($installer, '$kept = DeploymentHelper::setAsidePackage($dest_parent, $staged_name);');
$copy_at     = strpos($installer, 'install_extension_copy_tree($dir, $target)');
check($verify_at !== false && $refuse_at !== false && $aside_at !== false && $verify_at < $refuse_at && $refuse_at < $aside_at,
	'the verdict is reached and an unacknowledged refusal exits before any live directory is moved');
check($aside_at !== false && $copy_at !== false && $aside_at < $copy_at,
	'the live copy is set aside, then the verified copy is placed');
check(strpos($installer, "if (!\$replace) {") !== false && strpos($installer, 'exit(2);') !== false,
	'without --replace an installed name is refused with exit 2');
check(strpos($installer, '$manager->isSystemExtension($staged_name)') !== false,
	'a system extension is refused rather than replaced');
check(strpos($installer, "@rename(\$dest_parent . '/' . \$replaced['kept'], \$target)") !== false,
	'a copy that fails part way puts the set-aside copy back');

section('A package that is not ours is marked on its row before its files are placed');

$mark_at    = strpos($installer, '$early_row->set($early_column, $trust);');
$restore_at = strpos($installer, '$early_mark[0]->set($early_mark[1], $early_mark[2]);');
$back_at    = strpos($installer, "@rename(\$dest_parent . '/' . \$replaced['kept'], \$target)");
$failed_at  = strpos($installer, 'if (!$copied) {');
check(strpos($installer, 'if (in_array($trust, PluginContracts::NOT_OURS, true)) {') !== false && $mark_at !== false && $mark_at < $copy_at,
	'an unsigned upload over an installed package writes the row\'s mark before the copy, so the old mark never stands for the new files');
check(strpos($installer, '(string)$early_row->get($early_column) !== $trust') !== false,
	'and only when the row said something else');
check($restore_at !== false && $failed_at !== false && $failed_at < $restore_at && substr_count($installer, '$early_mark[0]->set(') === 1,
	'a copy that fails puts the old mark back');
$between = substr($installer, $back_at, $restore_at - $back_at);
check($back_at !== false && $back_at < $restore_at && strpos($between, "if (\$early_mark !== null) {") !== false
	&& preg_match('/back in place\\\\n";\s*\}\s*if \(\$early_mark !== null\) \{/', $between) === 1,
	'whether or not the old files came back: the mark is restored outside the put-back, so a row never says unsigned over files that did not land');

section('An uploaded package is a local fork, in the manifest, before the database half');

$mark_at     = strpos($installer, 'install_extension_mark_fork($type, $name, $manager, $target, $old_fork_record);');
$register_at = strpos($installer, '// ---- the database half');
check($mark_at !== false && $copy_at < $mark_at && $register_at !== false && $mark_at < $register_at,
	'the fork mark is written after the files are in place and before anything registers them');
check(strpos($installer, '$manager->writeManifestReceivesUpgrades($name, false)') !== false,
	'the mark is receives_upgrades: false in the live manifest');

// What a fork started from (fork_record.md D5). The record is the
// site's own word, so an upload never brings one, and a replace carries the
// one the site already held for the same signed list.
$read_old_at = strpos($installer, '$old_fork_record = ForkRecord::of($target, false);');
check($read_old_at !== false && $aside_at !== false && $read_old_at < $aside_at,
	'the record of the copy being replaced is read before that copy is moved aside');
$mark_fn    = (string)substr($installer, (int)strpos($installer, 'function install_extension_mark_fork('), 1800);
$forget_at  = strpos($mark_fn, 'ForkRecord::forget($target);');
$writer_at  = strpos($mark_fn, '$manager->writeManifestReceivesUpgrades($name, false)');
$carry_at   = strpos($mark_fn, 'ForkRecord::carry($target, $old_record)');
$own_at     = strpos($mark_fn, 'install_extension_own($target);');
check($forget_at !== false && $writer_at !== false && $forget_at < $writer_at,
	'a record the upload brought is removed before the mark is written');
check($carry_at !== false && $writer_at < $carry_at && $own_at !== false && $carry_at < $own_at,
	'the old copy\'s record is carried after the mark, and before the folder is handed back to the tree\'s owner');
$strip_at = strpos($installer, 'ForkRecord::forget($dir);');
check($strip_at !== false && $verify_at !== false && $verify_at < $strip_at && $strip_at < $copy_at,
	'and from root\'s own copy before it is placed, after the verdict: a run that ends early leaves none standing');
check(strpos($mark_fn, 'ForkRecord::transcript($record)') !== false && strpos($dispatcher, 'ForkRecord::transcript($record)') !== false,
	'both transcripts say what the fork started from, and say when the record could not be written');
check(substr_count($installer, 'ForkRecord::keep(') === 0,
	'the installer never writes a record itself: the mark\'s one writer does');
check(strpos($installer, "\$arg === '--uploaded'") === false && strpos($installer, "thm_receives_upgrades") === false,
	'the row is never written directly: the sync carries the manifest\'s value onto it (B6)');
check(strpos($installer, "'package_replaced'") !== false && strpos($installer, 'replaced $type $name') !== false,
	'a replacement is said on the transcript and recorded in the event log');
check(strpos($installer, 'ClassAutoloader::flush()') !== false,
	'the class map is flushed after a plugin\'s files change');

section('The marketplace refuses to put the catalog copy over a fork');

$refresh = substr($managers, strpos($managers, 'public function refreshFromUpstream'));
$refresh = substr($refresh, 0, strpos($refresh, 'protected static function refuse_from_web'));
$fork_check_at = strpos($refresh, '$this->isLocalFork($name)');
$fetch_at      = strpos($refresh, 'curl_init()');
check($fork_check_at !== false && $fetch_at !== false && $fork_check_at < $fetch_at,
	'refreshFromUpstream() asks whether the name is a fork before it fetches anything');

$plugins = new PluginManager();
$themes = new ThemeManager();
$sentence = $plugins->localForkRefusal('x');
check(strpos($sentence, 'Updates from Joinery') !== false && strpos($sentence, 'Plugins page') !== false,
	'the refusal names the Updates from Joinery switch and the page it is on', $sentence);
check(strpos($themes->localForkRefusal('x'), 'Themes page') !== false, 'for a theme, the Themes page');

section('The managers read the mark from the live manifest');

// Against this box's own tree: every shipped manifest says true, and the
// three system themes say is_system.
$shipped_plugin = is_dir(PathHelper::getAbsolutePath('plugins/vault')) ? 'vault' : null;
if ($shipped_plugin !== null) {
	check($plugins->isLocalFork($shipped_plugin) === false, "a shipped plugin ($shipped_plugin) is not a fork");
	check(is_array($plugins->liveManifest($shipped_plugin)), 'and its live manifest is read');
}
check($plugins->isLocalFork('no_such_plugin_zz') === false, 'an absent plugin is not a fork');
check($plugins->isSystemExtension('no_such_plugin_zz') === false, 'nor a system extension');
if (is_dir(PathHelper::getAbsolutePath('theme/default'))) {
	check($themes->isSystemExtension('default') === true, 'the default theme is a system extension');
}
if (is_dir(PathHelper::getAbsolutePath('theme/getjoinery'))) {
	check($themes->isSystemExtension('getjoinery') === false, 'a page theme that is not system is not');
}

section('The page carries replace through the acknowledgement and never decides the verdict');

check(strpos($page, "'replace'    => (((\$args['replace'] ?? false) === true)") !== false
	|| strpos($page, "'replace'    => ((\$args['replace'] ?? false) === true)") !== false,
	'a refused request remembers whether it was a replacement');
check(strpos($page, "if (\$refused['replace']) {") !== false && strpos($page, "\$args['replace'] = true;") !== false,
	'and Install anyway re-submits it as one, so an acknowledged replacement is not refused as already installed');
$args = PackageInstallPage::replaceArgs('theme', 'theme_abc/oceanlook');
check($args === array('type' => 'theme', 'staged_dir' => 'theme_abc/oceanlook', 'replace' => true),
	'Replace queues type, staged_dir and replace: true, and nothing about trust');
check(strpos($page, '$manager->isSystemExtension($name)') !== false,
	'an upload naming a system extension is refused on the page');

// ---------------------------------------------------------------------------
section('The warning says what an unsigned copy of a plugin cannot do');

check(PackageInstallPage::whatStops(array()) === '' && PackageInstallPage::whatStops(array('contracts' => 'x')) === ''
	&& PackageInstallPage::whatStops(array('contracts' => array('no_such_contract' => array(array())))) === '',
	'a plugin that lists nothing only ours may use: nothing to say');
$stops = function (string ...$contracts): string {
	return PackageInstallPage::whatStops(array('contracts' => array_fill_keys($contracts, array(array('class' => 'X', 'method' => 'y')))));
};
$general = 'It connects to parts of the site that only Joinery\'s own copy of a plugin may use. Those connections stop while this copy is installed';
check($stops('site_link') === $general . '.' && $stops('vault_client_reseal') === $general . '.', 'one that lists any other: the general sentence alone', $stops('site_link'));
check($stops('file_decrypt_stream') === $general . ': encrypted files it keeps cannot be opened.', 'its encrypted files', $stops('file_decrypt_stream'));
$vault = $stops('file_decrypt', 'vault_reseal_model', 'vault_wipe');
check($vault === $general . ': encrypted files it keeps cannot be opened, nobody on this site can change their encryption keys, '
	. 'and what it has opened is not cleared when a person locks their vault.', 'files, keys and locking, each where it is listed', $vault);
$refused = array('type' => 'plugin', 'name' => 'x', 'version' => '1', 'author' => 'a', 'file_count' => 1, 'verdict' => 'unsigned: x', 'request_id' => 'r',
	'warning' => 'w', 'replace' => true);
$page_stub = new class { public function getFormWriter($id) { return new FormWriterV2HTML5($id); } };
check(strpos(PackageInstallPage::warning_html($refused + array('stops' => $vault), '/x', $page_stub), htmlspecialchars($vault, ENT_QUOTES, 'UTF-8')) !== false
	&& strpos(PackageInstallPage::warning_html($refused + array('stops' => ''), '/x', $page_stub), 'connects to parts') === false,
	'and the warning page carries it');

harness_finish();
