<?php
/** @joinery-test
 * name: fork_refusal
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/AbstractExtensionManager.php, public_html/includes/DeploymentHelper.php, public_html/includes/PackageInstallPage.php, public_html/utils/root_request.php, public_html/utils/install_extension.php, public_html/adm/logic/admin_plugins_logic.php, public_html/adm/logic/admin_themes_logic.php, public_html/adm/admin_plugins.php, public_html/adm/admin_themes.php]
 */
/**
 * Where a local fork may not be made
 * (specs/republish_checks_packages_first.md D5, D6).
 *
 * Two kinds of site hold every package exactly as their release has it: the
 * site releases come from, and a site that passes on the release it received
 * (dev, getjoinery, anyone's management node). A fork on the second kind is
 * not what the site received, and its publish cannot pass it on.
 * AbstractExtensionManager::forkRefusal() is the one rule, asked at each of
 * the places a fork is made.
 *
 * Pinned here:
 *   - the decision, on facts passed in: every branch;
 *   - what the running release holds: its statement's names when the
 *     statement is the running release's, a trusted signed list otherwise;
 *   - each place asks before it writes: the two page handlers, the root
 *     request, the upload page, the installer; turning updates on is not
 *     asked;
 *   - the pages offer neither the switch-off nor Keep my changes where it
 *     would be refused.
 * The handlers and root scripts are read as source, the way
 * package_replace_test pins them: they run from a request, as root.
 *
 * Run: php tests/run.php --only=tests/security/fork_refusal_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$fr_dirs = array();
function fr_dir() {
	global $fr_dirs;
	$dir = sys_get_temp_dir() . '/fork_refusal_' . bin2hex(random_bytes(6));
	mkdir($dir, 0755, true);
	$fr_dirs[] = $dir;
	return $dir;
}
/** The code of a file with its comments removed: a comment may name anything. */
function fr_code($rel) {
	$code = '';
	foreach (token_get_all((string)file_get_contents(PathHelper::getIncludePath($rel))) as $token) {
		if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) {
			continue;
		}
		$code .= is_array($token) ? $token[1] : $token;
	}
	return $code;
}
/** $first comes before $second in $code, and both are there. */
function fr_before($code, $first, $second) {
	$a = strpos($code, $first);
	$b = strpos($code, $second);
	return $a !== false && $b !== false && $a < $b;
}

section('The decision');

$answer = function ($type, $origin, $republishes, $on_disk, $held) {
	return AbstractExtensionManager::forkRefusalAnswer($type, 'forum', $origin, $republishes, $on_disk, $held);
};
check($answer('plugin', false, false, true, true) === '', 'a site that is neither kind may fork anything, whatever its release holds');
check($answer('plugin', false, false, false, false) === '', 'on disk or not');
$passes_on = $answer('plugin', false, true, true, true);
check(strpos($passes_on, 'This site passes each release on to the sites that upgrade from it, exactly as it received it.') === 0
	&& strpos($passes_on, "A local fork of plugin 'forum' here would stop that.") !== false
	&& strpos($passes_on, 'Make the fork on a site no other site upgrades from.') !== false
	&& substr($passes_on, -20) === 'Nothing was changed.',
	'a site that passes releases on refuses a package its release holds, and says where a fork can be made', $passes_on);
check($answer('plugin', false, true, false, true) === $passes_on, 'whether or not its folder is there: it is still the release\'s');
check($answer('plugin', false, true, true, false) === '', 'the same site may fork its own package, which its release does not hold');
check(strpos($answer('theme', false, true, true, true), "A local fork of theme 'forum' here") !== false, 'a theme is called a theme');
$origin_says = $answer('plugin', true, false, true, false);
check(strpos($origin_says, 'This is the site releases come from.') === 0
	&& strpos($origin_says, "Its copy of plugin 'forum' is the one every site receives, so it cannot be a local fork.") !== false
	&& substr($origin_says, -20) === 'Nothing was changed.',
	'the site releases come from refuses a package in its tree', $origin_says);
check($answer('plugin', true, true, true, true) === $origin_says, 'and answers as that site whatever else is said of it');
check($answer('plugin', true, false, false, false) === '', 'a package that is not in its tree is not its release\'s');

section('What the running release holds');

$statement = array('version' => '0.8.900', 'packages' => array('plugin' => array('forum' => 'aa', 'store' => 'bb'), 'theme' => array('canvas' => 'cc')));
$empty_dir = fr_dir();
$holds = function ($type, $name, $running, $version, $dir, $keys = null) {
	return AbstractExtensionManager::releaseHolds($type, $name, $running, $version, $dir, $keys);
};
check($holds('plugin', 'forum', $statement, '0.8.900', $empty_dir) === true, 'a plugin the statement names is held');
check($holds('theme', 'canvas', $statement, '0.8.900', $empty_dir) === true, 'a theme it names is held');
check($holds('plugin', 'acme_crm', $statement, '0.8.900', $empty_dir) === false, 'a plugin it does not name is not');
check($holds('theme', 'forum', $statement, '0.8.900', $empty_dir) === false, 'a plugin\'s name is not a theme\'s');
check($holds('plugin', 'forum', $statement, '0.8.900', $empty_dir . '/gone') === true, 'the statement answers for a folder that is not there');

// With no statement of the running release, the folder's own signed list answers.
$pair = sodium_crypto_sign_keypair();
$keys_dir = fr_dir();
$keys_file = $keys_dir . '/release_verify_keys';
file_put_contents($keys_file, base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
$tree = fr_dir();
$signed = $tree . '/public_html/plugins/forum';
mkdir($signed . '/includes', 0755, true);
file_put_contents($signed . '/plugin.json', "{\n    \"name\": \"forum\",\n    \"version\": \"0.9.1\"\n}\n");
file_put_contents($signed . '/includes/Forum.php', "<?php class Forum {}\n");
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/TreeManifestPublisher.php'));
TreeManifestPublisher::write($signed, $tree, array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair)));
$unsigned = $tree . '/public_html/plugins/acme_crm';
mkdir($unsigned, 0755, true);
file_put_contents($unsigned . '/plugin.json', "{\n    \"name\": \"acme_crm\"\n}\n");

check($holds('plugin', 'forum', $statement, '0.8.901', $signed, $keys_file) === true
	&& $holds('plugin', 'acme_crm', $statement, '0.8.901', $unsigned, $keys_file) === false,
	'a statement of another release is no list: a folder a trusted key signed is held, an unsigned one is not');
check($holds('plugin', 'store', $statement, '0.8.901', $empty_dir . '/gone', $keys_file) === false,
	'and a name that statement holds proves nothing: it is not this release\'s');
check($holds('plugin', 'forum', null, '0.8.900', $signed, $keys_file) === true
	&& $holds('plugin', 'acme_crm', null, '0.8.900', $unsigned, $keys_file) === false,
	'the same with no statement at all');
check($holds('plugin', 'forum', array('version' => '0.8.900', 'packages' => null), '0.8.900', $signed, $keys_file) === true,
	'and with a statement that carries no list of packages');
check($holds('plugin', 'forum', array('version' => '', 'packages' => $statement['packages']), '', $empty_dir, $keys_file) === false,
	'two empty versions are not a match');
file_put_contents($signed . '/includes/Forum.php', "<?php class Forum { /* changed here */ }\n");
check($holds('plugin', 'forum', null, '0.8.900', $signed, $keys_file) === true, 'a package changed here since is still one the release holds');
$other = fr_dir() . '/release_verify_keys';
file_put_contents($other, base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())) . "\n");
check($holds('plugin', 'forum', null, '0.8.900', $signed, $other) === false, 'one a stranger signed is not');

section('Which site asks');

$helper = fr_code('includes/DeploymentHelper.php');
check(strpos($helper, 'return self::isUpgradeServer() && self::publishes() !== self::PUBLISHES_NEW;') !== false,
	'a site passes releases on when other sites upgrade from it and its publish is not a new release');
check(DeploymentHelper::republishes() === (DeploymentHelper::isUpgradeServer() && DeploymentHelper::publishes() !== DeploymentHelper::PUBLISHES_NEW),
	'and this site answers by that rule');
$managers = fr_code('includes/AbstractExtensionManager.php');
$rule = substr($managers, (int)strpos($managers, 'public function forkRefusal('));
$rule = substr($rule, 0, (int)strpos($rule, 'public static function releaseHolds('));
check(strpos($rule, '$origin = DeploymentHelper::isOriginNode();') !== false
	&& strpos($rule, '$republishes = !$origin && DeploymentHelper::republishes();') !== false
	&& fr_before($rule, "if (!\$origin && !\$republishes) {\n            return '';", '$this->getExtensionPath($name)'),
	'every other site is answered before anything is read');
check(strpos($rule, 'SandboxPlugins::isSandboxedDir($dir)') !== false, 'a sandboxed plugin is never refused: no release ships one');
check(strpos($rule, 'ReleaseProvenance::running()') !== false && strpos($rule, 'DeploymentHelper::runningVersion()') !== false
	&& strpos($rule, 'MarketplaceClient') === false && strpos($rule, 'isShipped') === false,
	'what the release holds is read from files on this machine, never asked of the upgrade source');
if (!DeploymentHelper::isOriginNode() && !DeploymentHelper::republishes()) {
	$plugins = new PluginManager();
	check($plugins->forkRefusal('server_manager') === '' && ThemeManager::getInstance()->forkRefusal('default') === '',
		'this site is neither kind, and refuses no fork');
} else {
	harness_skip('this site refuses no fork', 'it serves releases, so it does refuse some; the decision above covers both kinds of site');
}

section('The Updates from Joinery switch, on the page');

$plugins_logic = fr_code('adm/logic/admin_plugins_logic.php');
$branch = substr($plugins_logic, (int)strpos($plugins_logic, "\$action === 'mark_preserved' || \$action === 'mark_upgradable'"));
$branch = substr($branch, 0, (int)strpos($branch, "\$action === 'repair_plugin'"));
check(strpos($branch, "\$fork_refusal = \$upgradable ? '' : \$plugin_manager->forkRefusal(\$plugin_name);") !== false,
	'plugins: turning updates off asks the rule; turning them on does not');
check(fr_before($branch, "} elseif (\$fork_refusal !== '') {", "\$plugin->set('plg_receives_upgrades', \$upgradable);")
	&& fr_before($branch, "} elseif (\$fork_refusal !== '') {", "RootRequest::submit('set_receives_upgrades'"),
	'and a refusal comes before the row is written or root is asked');
check(strpos($branch, '$message = htmlspecialchars($fork_refusal);') !== false, 'the sentence is the page\'s message, escaped');

$themes_logic = fr_code('adm/logic/admin_themes_logic.php');
$branch = substr($themes_logic, (int)strpos($themes_logic, "case 'mark_preserved':"));
$branch = substr($branch, 0, (int)strpos($branch, "case 'upload':"));
check(strpos($branch, "if (!\$upgradable && (\$why = \$theme_manager->forkRefusal(\$theme_name)) !== '') {") !== false
	&& fr_before($branch, 'throw new Exception($why);', "\$theme->set('thm_receives_upgrades', \$upgradable);")
	&& fr_before($branch, 'throw new Exception($why);', "RootRequest::submit('set_receives_upgrades'"),
	'themes: the same, before the row is written or root is asked');

foreach (array('adm/logic/admin_plugins_logic.php' => $plugins_logic, 'adm/logic/admin_themes_logic.php' => $themes_logic) as $rel => $code) {
	check(strpos($code, 'if (DeploymentHelper::isOriginNode() || DeploymentHelper::republishes()) {') !== false
		&& strpos($code, "'fork_refusals' => \$fork_refusals,") !== false,
		basename($rel) . ' hands the page each refusal, and asks only on a site that has any');
}

section('The pages do not offer what would be refused');

$plugins_page = fr_code('adm/admin_plugins.php');
check(strpos($plugins_page, "if (\$updates_on && \$fork_refused !== '') {") !== false
	&& fr_before($plugins_page, "if (\$updates_on && \$fork_refused !== '') {", "AdminPage::action_button('Updates from Joinery', '/admin/admin_plugins', \$switch_opts)")
	&& strpos($plugins_page, 'Updates from Joinery: always on here') !== false,
	'plugins: a package that may not be forked has no switch to turn off, and says updates are always on');
check(strpos($plugins_page, "if (isset(\$edited[\$plugin['name']]) && !isset(\$fork_refusals[\$plugin['name']])) {") !== false,
	'plugins: Keep my changes is not offered for it');
check(strpos($plugins_page, "if (!\$updates_on && \$fork_refused !== '') {") !== false
	&& strpos($plugins_page, 'This site should hold no local fork: turn Updates from Joinery on%s</div>\', $fork_refused, $fork_undo_tail)') !== false,
	'plugins: a fork that is already there keeps its switch and is told the way out');
$themes_page = fr_code('adm/admin_themes.php');
check(strpos($themes_page, "if (\$is_shipped && \$receives_upgrades && \$fork_refused !== '') {") !== false
	&& strpos($themes_page, 'Updates from Joinery: always on here') !== false
	&& strpos($themes_page, "if (isset(\$edited[\$theme_name]) && !isset(\$fork_refusals[\$theme_name])) {") !== false
	&& strpos($themes_page, 'This site should hold no local fork: turn Updates from Joinery on\' . htmlspecialchars($fork_undo_tail) . \'</div>') !== false,
	'themes: the same three');
foreach (array('plugins' => $plugins_page, 'themes' => $themes_page) as $which => $page_code) {
	check(strpos($page_code, "\$fork_undo_tail = DeploymentHelper::isOriginNode() ? '.' : ', then upgrade this site again.';") !== false,
		$which . ': the way out ends at the switch on the site releases come from, which has nothing to upgrade from');
}
check(strpos($themes_page, 'title="\' . htmlspecialchars($fork_refused) . \'"') !== false, 'themes: the sentence in the hover text is escaped');
check(strpos($plugins_page, "(isset(\$fork_refusals[\$plugin['name']]) ? '.' : ' unless Keep my changes is pressed.')") !== false
	&& strpos($themes_page, "(\$is_system || isset(\$fork_refusals[\$theme_name]) ? '.' : ' unless Keep my changes is pressed.')") !== false,
	'the Edited since install badge names Keep my changes only where that button is offered');

section('Root decides for itself');

$dispatcher = fr_code('utils/root_request.php');
$case = substr($dispatcher, (int)strpos($dispatcher, "case 'set_receives_upgrades':"));
$case = substr($case, 0, (int)strpos($case, "case 'remove_plugin':"));
check(strpos($case, "if (!\$value && (\$fork_refusal = \$manager->forkRefusal(\$name)) !== '') {") !== false,
	'the root request asks the rule when it is asked to write false, and not when it is asked to write true');
check(fr_before($case, '$manager->forkRefusal($name)', '$manager->writeManifestReceivesUpgrades($name, $value)')
	&& fr_before($case, "fwrite(STDERR, \"root_request: \$fork_refusal\\n\");\n\t\t\texit(1);", '$manager->writeManifestReceivesUpgrades($name, $value)'),
	'and refuses, exit 1, before the manifest is written');

$installer = fr_code('utils/install_extension.php');
check(strpos($installer, "if (\$kind !== 'sandboxed' && (\$fork_refusal = \$manager->forkRefusal(\$staged_name)) !== '') {") !== false,
	'the installer asks the rule for an upload that would carry the mark');
check(fr_before($installer, '$manager->forkRefusal($staged_name)', 'if (is_dir($target)) {')
	&& fr_before($installer, '$manager->forkRefusal($staged_name)', '$kept = DeploymentHelper::setAsidePackage(')
	&& fr_before($installer, '$manager->forkRefusal($staged_name)', 'install_extension_mark_fork($type, $name, $manager, $target, $old_fork_record);'),
	'before the installed copy is set aside, before anything is placed, whether or not the folder is there');
$refused = substr($installer, (int)strpos($installer, '$manager->forkRefusal($staged_name)'));
check(fr_before($refused, 'PathHelper::deleteTree($work);', 'exit(2);') && strpos($refused, 'exit(2);') < strpos($refused, 'if (is_dir($target)) {'),
	'and removes its working copy and exits 2');

section('The upload page');

$page = fr_code('includes/PackageInstallPage.php');
$upload = substr($page, (int)strpos($page, 'public static function upload('));
$upload = substr($upload, 0, (int)strpos($upload, "'pending_replace'"));
check(strpos($upload, '$fork_refusal = $manager->forkRefusal($name);') !== false
	&& fr_before($upload, "if (\$fork_refusal !== '') {\n\t\t\tself::discard(\$type, \$staged_dir);\n\t\t\tthrow new Exception(\$fork_refusal);", 'if (is_dir(self::livePath($type, $name))) {'),
	'the upload is refused, and discarded, before Replace is offered and whether or not the folder is there');

foreach ($fr_dirs as $d) {
	exec('rm -rf ' . escapeshellarg($d));
}

harness_finish();
