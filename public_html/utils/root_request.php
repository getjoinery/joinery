<?php
/**
 * root_request.php — the root half of a root request.
 *
 * The PHP pool cannot write the code tree (specs/read_only_tree.md), so the
 * operator actions that used to do so from inside a web request are queued as
 * requests and carried out here, by the host converger, as root.
 *
 * Called by _plugin_installers_start.sh, never by hand and never by the web
 * side:
 *
 *   php utils/root_request.php <kind> --request=<id>
 *
 * The request file holds the kind's arguments. They are read from the file
 * rather than the command line so nothing a web request wrote is ever a shell
 * word, and they are validated HERE — the queue carries a name, and the thing
 * that knows what a valid argument for that name looks like is the code that
 * acts on it.
 *
 * Every kind is idempotent enough to be retried: the runner may be killed
 * between starting a request and recording its outcome, and the honest
 * response to that is to run it again.
 *
 * Exit 0 = done. Anything else is recorded against the request and shown to
 * whoever submitted it.
 *
 * @version 1.21 - publish_upgrade starts the publisher only from the copy of the server manager this site's release holds
 * @version 1.20 - set_receives_upgrades refuses to write a fork mark where a fork may not be made
 *                 (AbstractExtensionManager::forkRefusal, specs/republish_checks_packages_first.md D5)
 * @version 1.19 - set_receives_upgrades says what a fork started from (ForkRecord, fork_record.md D7)
 * @version 1.18 - remove_theme: delete theme/<name> after ThemeRemoval's checks pass
 * @version 1.17 - host_helper is refused here: the host converger carries it out itself (specs/php_service_sandbox.md D3)
 * @version 1.16 - publish_upgrade asks core whether this site publishes (DeploymentHelper::isUpgradeServer), so root
 *                names no plugin class to decide
 * @version 1.15 - every request runs with JOINERY_ROOT_REQUEST set to its id, so what it starts knows root's
 *                 request runner is busy with it (a publish's deploy tier waited on a request of its own)
 * @version 1.14 - publish_upgrade: republish the release this site runs, with the request's notes; refused on a
 *                 site that may mint a version, which publishes as its own agent
 * @version 1.13 - reconcile_composer is gone (specs/plugin_own_vendor.md)
 * @version 1.12 - remove_plugin and run_plugin_remover pass the request's install id to PluginRemoval::refusal()
 * @version 1.11 - run_plugin_remover: the runner asks the checks remove_plugin asks (--check) before it runs an
 *                 uninstalled plugin's host_remover, and removes the files through the same function afterwards
 *                 (--remover-ran); the kind handed here whole is refused as run_plugin_installer is
 *                 (specs/plugin_host_removal.md D6)
 * @version 1.10 - the request and its transcript are read and written where RootState says
 *                 (specs/shell_command_audit.md D1)
 * @version 1.9 - install_plugin and install_theme validate the name before it is a shell word: a name beginning
 *                with - was read by install_extension.php as an option (specs/shell_command_audit.md U1)
 * @version 1.8 - run_plugin_installer is refused here: the host converger carries it out itself, and a
 *                runner older than the tree would otherwise report it done with nothing run
 * @version 1.7 - remove_plugin: a directory already gone is done, not refused, as a retried request is (B22)
 * @version 1.6 - data_root_encrypt passes --no-tpm2 when the request says tpm2 'off', and data_root_tpm2_off takes
 *                the TPM2 chip's slot away (B43). Only the stricter way is read from a request: the queue is the
 *                web user's to write, so letting the chip open the data root again is root's own command.
 * @version 1.5 - data_root_encrypt lets go of its transcript for the start (it is on the data root, and the start
 *                stops what keeps a file there) and writes what the start said after.
 * @version 1.4 - data_root_encrypt, data_root_reseal, data_root_rekey: this server's data root encrypted, and its
 *                break-glass copy sealed, to this site's own proven recovery key (WP4)
 * @version 1.3 - install_package: --replace from the request's `replace`
 *                argument; set_receives_upgrades for plugins as well as
 *                themes (specs/package_replace_on_upload.md WP1, WP3).
 * @version 1.2 - remove_plugin: delete plugins/<name> after PluginRemoval's
 *                checks pass (specs/post_release_fleet_defects.md B1).
 * @version 1.1 - install_package: verify a staged upload, or install it under
 *                the unsigned restrictions on the owner's acknowledgement
 *                (specs/package_signing.md WP3). install_plugin's refusal of
 *                an unverified download is install_extension.php's.
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	echo "CLI only\n";
	exit(2);
}

require_once(__DIR__ . '/../includes/PathHelper.php');

$kind = isset($argv[1]) ? (string)$argv[1] : '';
$request_id = '';
foreach (array_slice($argv, 2) as $arg) {
	if (strpos($arg, '--request=') === 0) {
		$request_id = substr($arg, strlen('--request='));
	}
}

if ($kind === '' || $request_id === '') {
	fwrite(STDERR, "Usage: root_request.php <kind> --request=<id>\n");
	exit(2);
}

// Root's request runner carries out one request at a time, so anything this
// request starts (a publish runs the deploy test tier) can know that a request
// it queues will not be carried out until this one ends.
putenv('JOINERY_ROOT_REQUEST=' . $request_id);

if (!in_array($kind, RootRequest::KINDS, true)) {
	fwrite(STDERR, "root_request: unknown kind '$kind'\n");
	exit(2);
}

// The runner has already moved the file into running/ by the time this starts.
$site_root = PathHelper::getSiteRoot();
$request_path = RootState::outcomeDir($site_root) . '/running/' . $request_id . '.json';
if (!is_file($request_path)) {
	fwrite(STDERR, "root_request: no request at $request_path\n");
	exit(2);
}

$request = json_decode((string)file_get_contents($request_path), true);
if (!is_array($request) || ($request['kind'] ?? '') !== $kind) {
	fwrite(STDERR, "root_request: $request_id is not a $kind request\n");
	exit(2);
}
$args = isset($request['args']) && is_array($request['args']) ? $request['args'] : array();

/** Everything a kind writes into the tree takes the tree's owner. */
function root_request_own(string $path): void {
	$tree = PathHelper::getRootDir();
	$uid = @fileowner($tree);
	$gid = @filegroup($tree);
	if ($uid === false || $gid === false || !file_exists($path)) {
		return;
	}
	$apply = function ($p, $is_dir) use ($uid, $gid) {
		@chown($p, $uid);
		@chgrp($p, $gid);
		@chmod($p, $is_dir ? 0755 : 0644);
	};
	$apply($path, is_dir($path));
	if (!is_dir($path)) {
		return;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::SELF_FIRST);
	foreach ($it as $p) {
		$apply($p->getPathname(), $p->isDir());
	}
}

/**
 * The file half of a plugin uninstall, one function for remove_plugin and
 * run_plugin_remover so the two kinds cannot drift: PluginRemoval's checks (a
 * plugin name, a real directory directly under plugins/, a manifest that does
 * not say is_system, a row that says uninstalled and not active), then, unless
 * $check_only, the removal. A directory already gone is done. Exits: 0 removed
 * (or may be removed, with $check_only), 3 already gone with $check_only (0
 * without), 1 refused with the reason on stderr.
 */
function root_request_plugin_files(string $name, string $kind, bool $check_only, ?string $install_id = null): never {
	$plugins_dir = PathHelper::getAbsolutePath('plugins');
	if (PluginRemoval::already_gone($name, $plugins_dir)) {
		echo "plugins/$name is already gone\n";
		exit($check_only ? 3 : 0);
	}
	$row = null;
	if ($name !== '' && Plugin::is_valid_plugin_name($name)) {
		$row = Plugin::get_by_plugin_name($name);
	}
	$why = PluginRemoval::refusal($name, $plugins_dir, $row, $install_id);
	if ($why !== '') {
		fwrite(STDERR, "root_request: $kind refused: $why\n");
		exit(1);
	}
	if ($check_only) {
		echo "plugins/$name may be removed: its row says uninstalled\n";
		exit(0);
	}
	$count = PluginRemoval::remove($name, $plugins_dir);
	echo "removed plugins/$name ($count files and directories)\n";
	exit(0);
}

// The install a plugin removal was asked for (its uninstall's id): root
// removes the files only while the row still holds it (PluginRemoval::refusal()).
$request_install_id = isset($args['install_id']) && is_string($args['install_id']) ? $args['install_id'] : null;

echo "root request $request_id: $kind\n";

switch ($kind) {

	case 'upgrade':
		// Exactly the command the agent runs on a managed node.
		$cmd = escapeshellarg(PHP_BINARY) . ' '
			. escapeshellarg(PathHelper::getIncludePath('utils/upgrade.php')) . ' --verbose';
		passthru($cmd, $code);
		exit((int)$code);

	case 'publish_upgrade':
		// Only a republish: the signed release this site runs, file for file
		// (see RootRequest::KINDS). A site that writes its own releases signs
		// new code, which is its own agent's job.
		if (DeploymentHelper::mayMintReleaseVersion()) {
			fwrite(STDERR, "root_request: publish_upgrade refused: this site writes its own releases, so it publishes as its own agent\n");
			exit(2);
		}
		if (($nothing = DeploymentHelper::nothingToPublishText()) !== '') {
			fwrite(STDERR, "root_request: publish_upgrade refused: " . $nothing . "\n");
			exit(2);
		}
		$publisher = PathHelper::getIncludePath('plugins/server_manager/includes/publish_upgrade.php');
		if (!DeploymentHelper::isUpgradeServer() || !is_file($publisher)) {
			fwrite(STDERR, "root_request: publish_upgrade refused: this site does not publish releases\n");
			exit(2);
		}
		// The publisher is a plugin's file, run here as root: only out of the
		// copy this site's release holds, as a plugin's host installer is
		// (_plugin_installers_start.sh, plugin_package_verified).
		if (!PackageSignature::publisherBox()) {
			$folder = dirname($publisher, 2);
			$verdict = PackageSignature::verify($folder, null, array('fresh' => true));
			$why = $verdict->signed() ? ReleaseProvenance::notInRelease($folder, 'plugin', PathHelper::getRootDir()) : $verdict->line();
			if ($why !== '') {
				fwrite(STDERR, "root_request: publish_upgrade refused: the Server Manager plugin is not the copy this site's release holds, so this server does not run its publisher (" . $why . ")\n");
				exit(2);
			}
		}
		$notes = isset($args['notes']) && is_string($args['notes']) ? trim($args['notes']) : '';
		if ($notes === '' || strlen($notes) > 4000 || !mb_check_encoding($notes, 'UTF-8')) {
			fwrite(STDERR, "root_request: publish_upgrade needs release notes of 1 to 4000 characters\n");
			exit(2);
		}
		$version = trim((string)LibraryFunctions::get_joinery_version());
		if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
			fwrite(STDERR, "root_request: publish_upgrade refused: the version this site runs could not be read\n");
			exit(2);
		}
		// An argv list, never a shell: the notes are one word whatever they hold.
		$proc = proc_open(array(PHP_BINARY, $publisher, $version, $notes), array(0 => array('file', '/dev/null', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
		if (!is_resource($proc)) {
			fwrite(STDERR, "root_request: publish_upgrade could not start the publisher\n");
			exit(1);
		}
		exit((int)proc_close($proc));

	case 'install_plugin':
	case 'install_theme':
		// By name only, from the configured upgrade source. The download is
		// verified in a root-owned working directory before it replaces
		// anything; the marketplace is first-party, so an unverified archive
		// there is refused outright (exit 3, verdict in the transcript).
		// The name is validated HERE, before it is a shell word. install_extension.php
		// reads any argument that starts with "-" as one of its own options, so an
		// unvalidated name of "--staged=<dir>" would turn this by-name install into a
		// staged install of a directory the web user chose, past the checks the
		// install_package kind puts on staged_dir (specs/shell_command_audit.md U1).
		$name = (string)($args['name'] ?? '');
		$manager = $kind === 'install_theme' ? new ThemeManager() : new PluginManager();
		if (!$manager->validateName($name)) {
			fwrite(STDERR, "root_request: '" . substr($name, 0, 80) . "' is not a plain extension name\n");
			exit(2);
		}
		$cmd = escapeshellarg(PHP_BINARY) . ' '
			. escapeshellarg(PathHelper::getIncludePath('utils/install_extension.php'))
			. ($kind === 'install_theme' ? ' theme ' : ' plugin ') . escapeshellarg($name);
		passthru($cmd, $code);
		exit((int)$code);

	case 'install_package':
		// A staged upload. Root verifies it before it moves it (the reasoning
		// is on RootRequest::PACKAGE_KIND); install_extension.php does the
		// verifying and the moving. What is decided HERE is whether the
		// request carries the owner's acknowledgement of an unsigned package,
		// because that is read from the database and the request, and the
		// installer should never have to trust a flag on its command line
		// from anything but this dispatcher or an operator at a shell.
		$type = (string)($args['type'] ?? '');
		$staged = (string)($args['staged_dir'] ?? '');
		if (!in_array($type, array('plugin', 'theme'), true) || $staged === '') {
			fwrite(STDERR, "root_request: install_package needs type (plugin|theme) and staged_dir\n");
			exit(2);
		}
		// The directory is named relative to uploads/staging and may not
		// leave it. install_extension.php checks the resolved path again.
		if (preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]*/[A-Za-z0-9_][A-Za-z0-9_-]*$~', $staged) !== 1) {
			fwrite(STDERR, "root_request: staged_dir is not <staging id>/<name>\n");
			exit(2);
		}
		$staged_path = $site_root . '/uploads/staging/' . $staged;

		$cmd = escapeshellarg(PHP_BINARY) . ' '
			. escapeshellarg(PathHelper::getIncludePath('utils/install_extension.php'))
			. ' ' . $type . ' --staged=' . escapeshellarg($staged_path);

		// The operator confirmed replacing the installed copy on the replace
		// panel. Only a literal true counts: the installer's --replace sets a
		// live directory aside, and a string that happens to be truthy is not
		// an answer anyone gave.
		if (($args['replace'] ?? false) === true) {
			echo "replace: the operator confirmed replacing the installed $type\n";
			$cmd .= ' --replace';
		}

		if (isset($args['unsigned_ack'])) {
			$ack = is_array($args['unsigned_ack']) ? $args['unsigned_ack'] : array();
			$requested_by = (int)($request['requested_by'] ?? 0);
			$refusal = PackageAcknowledgement::check($ack, $requested_by);
			if ($refusal !== '') {
				fwrite(STDERR, "root_request: the acknowledgement does not stand: $refusal\n");
				exit(2);
			}
			echo "acknowledgement: stands (user $requested_by, marker " . (int)$ack['marker'] . ")\n";
			$cmd .= ' --acknowledged'
				. ' --approved-by=' . escapeshellarg((string)$requested_by)
				. ' --approved-ip=' . escapeshellarg((string)($ack['ip'] ?? ''))
				. ' --approved-at=' . escapeshellarg((string)(int)($ack['at'] ?? 0));
		}
		passthru($cmd, $code);
		exit((int)$code);

	case 'write_agent_files':
		// Every DB-managed file, each to each of its declared targets. The
		// drift guard stays where it is, inside write_to_disk(): a target
		// edited out of band is refused here exactly as it was refused on the
		// admin page, and is reported rather than overwritten.
		// One file when the page named one, every written file otherwise (the
		// update_database pass). `force` carries the operator's answer to the
		// drift prompt: without it a target edited on disk is refused, which is
		// the same answer the admin page gave before this became a request.
		$project_root = rtrim(AgentFile::get_project_root(), '/');
		$force = !empty($args['force']);
		$one = isset($args['agent_file_id']) ? (int)$args['agent_file_id'] : 0;
		$files = $one > 0
			? array(new AgentFile($one, TRUE))
			: new MultiAgentFile(array('deleted' => FALSE, 'written' => TRUE));

		$written = 0;
		$refused = 0;
		foreach ($files as $file) {
			try {
				$file->write_to_disk($force);
			} catch (AgentFileDriftException $e) {
				fwrite(STDERR, 'refused: ' . $e->getMessage() . "\n");
				$refused++;
				continue;
			}
			foreach ($file->get_target_filenames_array() as $target) {
				$path = $project_root . '/' . ltrim((string)$target, '/');
				root_request_own($path);
				echo "wrote $target\n";
				$written++;
			}
		}
		echo "$written file(s) written" . ($refused ? ", $refused refused for on-disk edits" : '') . "\n";
		exit($refused > 0 ? 1 : 0);

	case 'save_doc':
		// The starting hash travels with the request: an edit that landed in
		// the checkout while this waited in the queue is not clobbered by a
		// draft written against the older text. save_doc() returns '' on
		// success and the reason otherwise.
		$key = (string)($args['key'] ?? '');
		$content = (string)($args['content'] ?? '');
		$expected = (string)($args['expected_hash'] ?? '');

		// The docs directory is derived from the key, never taken from the
		// request. A key of the form plugin/<name>/... is that plugin's docs/;
		// anything else is core's docs/. A request that names a directory is a
		// request that gets to choose where root writes, and the queue is
		// www-data-writable - so the request names the document and nothing else.
		$docs_dir = PathHelper::getIncludePath('docs');
		if (strpos($key, 'plugin/') === 0) {
			$segments = explode('/', $key);
			$docs_dir = PathHelper::getIncludePath('plugins/' . ($segments[1] ?? '') . '/docs');
		}

		$error = DocsScanner::save_doc($key, $docs_dir, $content, $expected);
		if ((string)$error !== '') {
			fwrite(STDERR, 'root_request: ' . (string)$error . "\n");
			exit(1);
		}
		root_request_own($docs_dir);
		echo "saved $key\n";
		exit(0);

	case 'set_receives_upgrades':
		// The Themes and Plugins pages' Updates from Joinery switch.
		// The flag lives in the on-disk manifest because that is where the
		// upgrade reads it (DeploymentHelper::copyPreservedToStaging), which
		// makes setting it a tree write. false is the fork mark: the deploy
		// leaves the directory alone until this is written true again.
		$type = (string)($args['type'] ?? 'theme');
		$name = (string)($args['name'] ?? '');
		$value = !empty($args['value']);
		if (!in_array($type, array('plugin', 'theme'), true)) {
			fwrite(STDERR, "root_request: set_receives_upgrades needs type (plugin|theme)\n");
			exit(2);
		}
		$manager = $type === 'theme' ? new ThemeManager() : new PluginManager();
		if (!$manager->validateName($name)) {
			fwrite(STDERR, "root_request: invalid $type name\n");
			exit(2);
		}
		$dir = PathHelper::getAbsolutePath(($type === 'theme' ? 'theme/' : 'plugins/') . $name);
		if (!is_dir($dir)) {
			fwrite(STDERR, "root_request: $type '$name' is not on disk\n");
			exit(1);
		}
		// The site releases come from, and a site that passes releases on,
		// make no fork of a package their release holds
		// (AbstractExtensionManager::forkRefusal()). The page refuses first;
		// root decides for itself, because the queue is the web user's to
		// write and a request may have been queued before the rule was here.
		// Writing true is never refused: it is the way out of a fork.
		if (!$value && ($fork_refusal = $manager->forkRefusal($name)) !== '') {
			fwrite(STDERR, "root_request: $fork_refusal\n");
			exit(1);
		}
		if ($manager->writeManifestReceivesUpgrades($name, $value) === false) {
			fwrite(STDERR, "root_request: could not write the manifest for $name\n");
			exit(1);
		}
		root_request_own($dir);
		echo "$type $name receives_upgrades=" . ($value ? 'true' : 'false')
			. ($value ? ' (the next deploy replaces it with the shipped version)' : ' (a local fork: deploys leave it alone)') . "\n";
		if (!$value) {
			// The mark's writer kept the fork's record; this says what it holds.
			$record = ForkRecord::of($dir, false);
			echo "$type $name " . ForkRecord::transcript($record) . "\n";
		}
		exit(0);
	case 'remove_plugin':
		// The file half of a plugin uninstall. The request carries a name; the
		// queue is www-data-writable, so root believes none of it until the
		// checks in PluginRemoval::refusal() pass: a plugin name, a real
		// directory directly under plugins/, a manifest that does not say
		// is_system, and a row that says uninstalled and not active. Any of
		// them failing leaves the directory and says why (exit 1). A directory
		// already gone is done: a retried request, or files removed first by
		// whoever made them (a test's scratch plugin).
		root_request_plugin_files((string)($args['name'] ?? ''), $kind, false, $request_install_id);

	case 'remove_theme':
		// The file half of a theme's deletion, held to what remove_plugin is
		// held to: root believes nothing in the request but the name it goes to
		// look up. A theme name, a real directory directly under theme/, a
		// manifest that does not say is_system, a row that says uninstalled,
		// and neither the active theme nor the applied look, by the settings as
		// they are now. The row is left for the web side to remove
		// (ThemeManager::dropRemoved() says why).
		$name = isset($args['name']) && is_string($args['name']) ? $args['name'] : '';
		$themes_dir = PathHelper::getAbsolutePath('theme');
		if (PluginRemoval::already_gone($name, $themes_dir)) {
			echo "theme/$name is already gone\n";
			exit(0);
		}
		$row = PluginRemoval::is_name($name) ? Theme::get_by_theme_name($name) : null;
		$refusal = ThemeRemoval::refusal($name, $themes_dir, $row, ThemeRemoval::in_use());
		if ($refusal !== '') {
			fwrite(STDERR, "root_request: remove_theme refused: $refusal\n");
			exit(1);
		}
		$count = PluginRemoval::remove($name, $themes_dir);
		echo "removed theme/$name ($count files and directories)\n";
		exit(0);

	case 'run_plugin_remover':
		// The uninstall moment of a plugin with a host_remover
		// (specs/plugin_host_removal.md D6): the runner carries the kind out
		// in its own request loop, and comes here twice, for the two halves
		// that must be the same checks remove_plugin asks:
		//   --check        before the remover runs: exit 0 when the plugin may
		//                  be removed (the row says uninstalled and not active,
		//                  the manifest not is_system, a real directory under
		//                  plugins/), 3 when the directory is already gone, 1
		//                  refused with the reason;
		//   --remover-ran  after the remover exited 0: the checks again, then
		//                  the directory goes.
		// Neither word is sent by a runner older than the tree, which hands
		// the kind here whole; that is refused, as run_plugin_installer is,
		// because removing the files without the remover is the very thing
		// one request exists to prevent.
		if (in_array('--check', $argv, true)) {
			root_request_plugin_files((string)($args['plugin'] ?? ''), $kind, true, $request_install_id);
		}
		if (in_array('--remover-ran', $argv, true)) {
			root_request_plugin_files((string)($args['plugin'] ?? ''), $kind, false, $request_install_id);
		}
		fwrite(STDERR, "root_request: this kind is carried out by the host converger itself; this runner is older than the tree\n");
		exit(2);

	case 'host_helper':
		// The runner carries this kind out itself: the table of helpers and
		// the words each may be given are its own (specs/php_service_sandbox.md
		// D3). Reaching this case means the runner is older than the tree.
		fwrite(STDERR, "root_request: this kind is carried out by the host converger itself; this runner is older than the tree\n");
		exit(2);

	case 'run_plugin_installer':
		// The runner carries this kind out in its own request loop
		// (plugin_installer_from_the_browser.md D1). A second runner
		// started from here would wait on the first one's lock and exit 0
		// with nothing run, so reaching this case means the runner is older
		// than the tree, and it says so instead of claiming success.
		fwrite(STDERR, "root_request: this kind is carried out by the host converger itself; this runner is older than the tree\n");
		exit(2);

	case 'data_root_tpm2_off': {
		// The TPM2 chip no longer opens the data root (B43): each boot asks
		// for the recovery key. The request carries nothing. Its opposite is
		// not a kind: the queue is the web user's to write, so a chip let
		// back in is root's own command (joinery_data_root.sh tpm2 on).
		if (!DataRootStatus::encrypted(DataRootStatus::read())) {
			fwrite(STDERR, "root_request: data_root_tpm2_off refused: this server's data root is not encrypted\n");
			exit(1);
		}
		passthru('bash ' . escapeshellarg(PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/joinery_data_root.sh') . ' tpm2 off', $code);
		exit((int)$code);
	}

	case 'data_root_rekey': {
		// A recovery key that may have been seen (D8): the volume key changes.
		// Only where the break-glass copy is sealed to this site's own key.
		$st = DataRootStatus::read();
		$fpr = BackupRecoveryKey::is_ready() ? (string)BackupRecoveryKey::key_report()['fingerprint'] : '';
		if (DataRootStatus::sealed_to($st, $fpr) !== 'this_site' || ($st['reencrypt'] ?? '') !== '') {
			fwrite(STDERR, "root_request: data_root_rekey refused: this server's data root is not encrypted and sealed to this site's recovery key, or a run is going already\n");
			exit(1);
		}
		passthru('bash ' . escapeshellarg(PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/joinery_data_root.sh') . ' rekey', $code);
		exit((int)$code);
	}

	case 'data_root_encrypt':
	case 'data_root_reseal': {
		// This server's data root, sealed to this site's own proven recovery
		// key (specs/hosted_data_promise_disk_encryption.md WP4, D2). Nothing
		// in the request is used: the status is root's own file, the key is
		// the site's, and every condition is checked again here.
		$st = DataRootStatus::read();
		if (!BackupRecoveryKey::is_ready()) {
			fwrite(STDERR, "root_request: $kind refused: this site's recovery key is not set up and proven\n");
			exit(1);
		}
		if ($kind === 'data_root_encrypt') {
			$offer = DataRootStatus::encrypt_offer($st);
			if (!$offer['ready']) {
				fwrite(STDERR, "root_request: data_root_encrypt refused: " . ($offer['offered'] ? implode(' ', $offer['reasons'])
					: 'encrypting the data root is not offered on this site, or it has none, or it is encrypted already') . "\n");
				exit(1);
			}
		} elseif (!DataRootStatus::encrypted($st)) {
			fwrite(STDERR, "root_request: data_root_reseal refused: this server's data root is not encrypted\n");
			exit(1);
		}
		$tool = escapeshellarg(PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/joinery_data_root.sh');
		passthru('bash ' . $tool . ' recipient --set-by=site ' . escapeshellarg(base64_encode(BackupRecoveryKey::public_key())), $code);
		if ((int)$code !== 0 || $kind === 'data_root_reseal') {
			if ((int)$code === 0) {
				echo "the data root's next tick seals the break-glass copy to this site's recovery key, within a minute\n";
			}
			exit((int)$code);
		}
		// The start stops everything that keeps a file on the data root, and
		// this request's transcript is one: logs/ is a bind on it. Held open
		// here, it keeps the filesystem mounted and the start refuses. So
		// this process lets go of it for the start and adds what the start
		// said once it is over.
		$transcript = RootState::requestLogDir($site_root) . '/' . $request_id . '.log';
		ini_set('display_errors', '0');
		fflush(STDOUT);
		fclose(STDOUT);
		fclose(STDERR);
		$said = array();
		// The one argument read from the request, and only the stricter way:
		// with 'off' the TPM2 chip never opens the data root (B43). Anything
		// else leaves the script's default, as a request with no arguments did.
		$no_tpm2 = (($args['tpm2'] ?? null) === 'off') ? ' --no-tpm2' : '';
		exec('bash ' . $tool . ' encrypt' . $no_tpm2 . ' 2>&1 </dev/null', $said, $code);
		file_put_contents($transcript, implode("\n", $said) . "\n", FILE_APPEND);
		exit((int)$code);
	}
}

fwrite(STDERR, "root_request: kind '$kind' has no handler\n");
exit(2);
