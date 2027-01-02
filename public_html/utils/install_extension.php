<?php
/**
 * install_extension.php — put a plugin or theme into the tree, as root.
 *
 * The tree belongs to root and the PHP pool cannot write it
 * (specs/read_only_tree.md), so installing an extension — which is nothing but
 * writing code into the tree — stopped being something a web request can do.
 * It is a root request, and this is what carries it out.
 *
 *   php utils/install_extension.php plugin|theme <name>
 *   php utils/install_extension.php plugin|theme --staged=<dir>
 *
 * The first form fetches from the upgrade source, which is what the marketplace
 * install does. The second takes a directory the web side already unpacked and
 * checked under uploads/staging — root never opens a stranger's archive. A zip
 * bomb, a path escape or a symlink fails as the web user, in staging, where it
 * can do nothing.
 *
 * NOTHING GOES INTO THE TREE UNVERIFIED. Both forms hand the package to
 * PackageSignature::verify() — the by-name form after the download, the staged
 * form after the copy into a root-owned working directory and before anything
 * in it is read — and only `signed` installs (specs/package_signing.md WP2).
 * Any other verdict is printed as one line, `verdict: <name>: <why>`, and the
 * run exits EXIT_UNVERIFIED with the staged bytes left where they are, so the
 * page that asked can show the warning and the operator can look.
 *
 * NOR DOES A PACKAGE FROM A NEWER RELEASE THAN THE SITE'S. A verified package
 * names the release it was published with; a newer one is printed as one line,
 * `refused: <why>`, and the run exits EXIT_TOO_NEW with everything as it was.
 *
 * THE ONE WAY PAST AN UNVERIFIED PACKAGE is --acknowledged: the owner has read the warning and
 * said install anyway. The root request dispatcher passes it only after
 * PackageAcknowledgement::check() stood; an operator at a shell passes it by
 * hand. An acknowledged unsigned package installs under the UNSIGNED
 * RESTRICTIONS (specs/package_signing.md WP3): its
 * row records plg_trust/thm_trust = 'unsigned', set by root afterwards; every
 * superadmin is emailed; and the event log has a row. The marketplace form
 * has no acknowledgement path: an unverified archive from a first-party
 * source is a publishing defect, not a choice.
 *
 * THE DATABASE HALF IS NEVER ROOT'S. Table creation and migrations are the
 * package's own code, whoever built it, and root resolves core's classes
 * alone (RootEntry). A root run places the verified files, then re-executes
 * itself with --register as the web user, and refuses rather
 * than run that half as root when the switch cannot be made. The email that
 * tells the superadmins of an unsigned install is sent the same way
 * (--tell-admins, the message on standard input): sending mail reaches the
 * mail plugins. The row's trust value and the event log row stay root's.
 *
 * ON A HOST THAT REFUSES UNSIGNED PACKAGES (HostRestrictions,
 * `unsigned_packages=refuse`: a multi-tenant host) there is no way past it:
 * an unverified plugin or page theme is refused with or without
 * --acknowledged, and a row already saying 'unsigned' is no acknowledgement
 * either. A style theme still installs; nothing in it runs.
 *
 * ON THE PUBLISHING BOX (PackageSignature::publisherBox()) the staged form
 * refuses the same way. That box trusts its own tree, so its host installer
 * runner runs a plugin's host_installer as root without verifying it, and the
 * acknowledgement is a database row the web tier can write: an unsigned
 * upload there would be web-tier code made root. Its plugins are its source,
 * written into the tree, and the from-disk form still trusts them.
 *
 *   php utils/install_extension.php plugin|theme --staged=<dir> [--replace] [--acknowledged]
 *   php utils/install_extension.php plugin|theme <name> --register   (the database half alone)
 *   php utils/install_extension.php plugin|theme <name> --files-only (the verified files alone, by name)
 *   php utils/install_extension.php plugin|theme <name> --tell-admins (root's child: email the superadmins what is on stdin)
 *
 * --replace sets an installed copy of the same name aside (kept at
 * .replaced/<name>.<UTC time> in plugins/ or theme/, the newest one only:
 * DeploymentHelper::setAsidePackage()) and puts the verified
 * package in its place. The root request dispatcher passes it when the
 * operator confirmed the replace panel; it is never implied. The copy is set
 * aside only after the verdict and the acknowledgement, so a refused package
 * leaves the live directory exactly as it was.
 *
 * AN UPLOADED PACKAGE IS A LOCAL FORK (specs/package_replace_on_upload.md):
 * the staged form writes receives_upgrades: false into the live manifest the
 * moment the files are in place, before the database half runs. That is the
 * mark the deploy reads (DeploymentHelper::copyPreservedToStaging) and the
 * sync copies onto the row, so an uploaded plugin or theme — a stranger's, or
 * the operator's own edit of one Joinery ships — survives every deploy until
 * Updates from Joinery is turned on. The by-name form writes no mark: the catalog's
 * copy is ours and keeps receiving upgrades.
 *
 * @version 1.30 - by name, a package whose copy of this release is kept on the site for a fork (ForkOriginal::NEXT) is put back
 *                 from there; the database half switches a plugin on again whose files were missing, and ends the
 *                 question about a copy a restore kept (RestoredPackages::settle())
 * @version 1.29 - says when a plugin's server part will not run: it is another copy than the one this site's release holds
 * @version 1.28 - an upload keeps the original its fork starts from, and Joinery's copy it replaced, beside the
 *                 packages (ForkOriginal::uploaded(), fork_combine_on_deploy.md D10): after the files are placed
 *                 and before the mark
 * @version 1.27 - a replaced copy is kept in .replaced/, out of the list of plugins: beside them it was read as
 *                 another plugin with the same classes and tables, and the database half refused the new copy
 * @version 1.26 - a staged upload is refused where a local fork may not be made: the site releases come from, and a
 *                 site that passes releases on, for a package their release holds (AbstractExtensionManager::forkRefusal)
 * @version 1.25 - an upload never brings its own fork record (removed from root's copy before it is placed, and
 *                 again before the mark), and a replace carries the record of the copy it replaces when both have
 *                 one signed list (ForkRecord, fork_record.md D5)
 * @version 1.24 - a verified package from a newer release than the site's is refused, exit 4, by name and uploaded
 * @version 1.23 - the unsigned-package alert is plain text whatever the package calls itself (sendText())
 * @version 1.22 - root runs no package's database half, signed or not: a root run starts it as the web user
 *                 (root resolves core's classes alone, specs/root_loads_no_plugin_class.md WP9 part 3), and
 *                 --register run as root does the same; the email to the superadmins is sent by a web-user
 *                 child too (--tell-admins: sending reaches the mail plugins), and counts only mail that was
 *                 sent; both children are started through DeploymentHelper::asWebUser(), with its clean environment
 * @version 1.21 - an unsigned package replacing an installed one is marked on its row before its files are placed
 * @version 1.20 - folder deletes go through PathHelper::deleteTree(), which removes a link and never what it points to;
 *   a root run neither reads nor deletes under uploads/staging: the web user packs the staged package into a
 *   stream root unpacks (install_extension_copy_out) and removes it afterwards; a staged device, pipe or socket is refused
 * @version 1.19 - --files-only: the by-name form stops once the verified files are in place (the start-time reconcile)
 * @version 1.18 - a plugin is refused while an earlier one of its name waits for its files to be removed, and a
 *                 sandboxed package whose manifest id differs from the installed one's (PluginInstallIdentity)
 * @version 1.17 - on the publishing box a sandboxed plugin from disk is refused while they are off and recorded
 *                 plg_trust = 'sandboxed' (no email: the box's tree is its source), not 'signed'
 * @version 1.16 - a refused sandboxed plugin is told why: switched off, or a shared host (SandboxPlugins::offMessage())
 * @version 1.15 - a sandboxed plugin (manifest.json and src/) is code like any other: unsigned, it is refused
 *                 on a host that refuses unsigned packages and needs the owner's acknowledgement elsewhere,
 *                 and every superadmin is told; it is still recorded plg_trust = 'sandboxed'. From disk, a row
 *                 saying 'sandboxed' is no acknowledgement (earlier ones were written with no warning answered)
 * @version 1.14 - a sandboxed plugin is refused while sandboxed plugins are switched off (SandboxPlugins::enabled())
 * @version 1.13 - the publishing box refuses an unverified staged plugin or page theme, acknowledged or not:
 *                 it runs host installers without asking who built them (specs/shell_command_audit_wp2_results.md D6)
 * @version 1.12 - the private copy of a staged package must itself be a real directory, and the staging
 *                 directory is deleted only after its path is re-read as a chain of real directories
 *                 (specs/shell_command_audit.md A8, A9)
 * @version 1.11 - the trusted set a package's release leaves is written once the package is in place, the log
 *                keys before (specs/release_key_rotation.md R1)
 * @version 1.10 - a sandboxed plugin (SandboxPlugins) is its own kind:
 *                like a style theme it installs without the warning, on any host; its manifest is
 *                validated on root's copy; it is recorded plg_trust = 'sandboxed' with a
 *                sandboxed_package_installed event and no email; it carries no fork mark; a
 *                replacement may not change a plugin's kind
 * @version 1.9 - on a host that refuses unsigned packages (specs/host_restrictions.md D3) an unverified
 *                plugin or page theme is refused acknowledged or not, staged or from disk
 * @version 1.8 - keys a package proves that cannot be recorded stop the install
 * @version 1.7 - the release log (spec release_transparency, D6, WP4): a staged package is verified
 *                as a fresh archive; a package signed by us but not shown to be logged is
 *                `unlogged`, handled like unsigned and recorded plg_trust/thm_trust = 'unlogged';
 *                keys a verified package's chain proves are persisted, by root
 * @version 1.6 - --replace from the dispatcher; the transcript says what was
 *                replaced and the event log has a package_replaced row; an
 *                uploaded plugin or theme is marked a local fork in its live
 *                manifest (the row follows), and --uploaded is retired; the
 *                class map is flushed after a plugin's files change
 *                (specs/package_replace_on_upload.md WP1, WP3).
 * @version 1.5 - A style theme (stylesheets, fonts and images, nothing that
 *                runs: ThemeHelper::styleThemeRefusal) installs without the
 *                warning when unsigned. Its row still records 'unsigned' and
 *                the event log has a row naming the kind; nobody is emailed
 *                (specs/style_themes.md WP4).
 * @version 1.4 - A theme keeps receiving upgrades unless it was uploaded:
 *                only the staged form is a local fork (review round 2, R2).
 * @version 1.3 - The acknowledged path and the unsigned restrictions
 *                (specs/package_signing.md WP3): --acknowledged, --register,
 *                plg_trust/thm_trust, the superadmin email and the event log.
 * @version 1.2 - Verifies the package before it moves it (specs/package_signing.md
 *                WP2): the by-name download and the staged copy both go through
 *                PackageSignature, and anything but `signed` exits 3. The
 *                by-name form no longer downloads twice.
 * @version 1.1 - A staged directory is copied into a root-owned working
 *                directory before anything in it is read. uploads/staging is
 *                www-data's, so checking it and then installing from it leaves
 *                a window in which a symlink can appear between the two.
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	echo "CLI only\n";
	exit(2);
}

require_once(__DIR__ . '/../includes/PathHelper.php');

$type = isset($argv[1]) ? (string)$argv[1] : '';
$name = '';
$staged = '';
$replace = false;
$acknowledged = false;
$register_only = false;
$files_only = false;
$tell_admins_only = false;
$approved_by = 0;
$approved_ip = '';
$approved_at = 0;
foreach (array_slice($argv, 2) as $arg) {
	if (strpos($arg, '--staged=') === 0) {
		$staged = substr($arg, strlen('--staged='));
	} elseif ($arg === '--replace') {
		$replace = true;
	} elseif ($arg === '--acknowledged') {
		$acknowledged = true;
	} elseif ($arg === '--register') {
		$register_only = true;
	} elseif ($arg === '--files-only') {
		$files_only = true;
	} elseif ($arg === '--tell-admins') {
		$tell_admins_only = true;
	} elseif (strpos($arg, '--approved-by=') === 0) {
		$approved_by = (int)substr($arg, strlen('--approved-by='));
	} elseif (strpos($arg, '--approved-ip=') === 0) {
		$approved_ip = substr($arg, strlen('--approved-ip='));
	} elseif (strpos($arg, '--approved-at=') === 0) {
		$approved_at = (int)substr($arg, strlen('--approved-at='));
	} elseif ($arg !== '' && $arg[0] !== '-') {
		$name = $arg;
	}
}

if (!in_array($type, array('plugin', 'theme'), true) || ($name === '' && $staged === '')
		|| ($files_only && ($staged !== '' || $register_only))) {
	fwrite(STDERR, "Usage: install_extension.php plugin|theme <name> [--register|--files-only]\n"
		. "       install_extension.php plugin|theme --staged=<dir> [--replace] [--acknowledged]\n");
	exit(2);
}

/**
 * Whether this run is root, answered the way DeploymentHelper::asWebUser()
 * answers it (posix, else `id -u`). The two must agree: a run that called
 * itself root where asWebUser() did not would be handed its own command
 * back unchanged and start itself without end.
 */
function install_extension_is_root(): bool {
	return function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');
}

/**
 * The exit code for a package that did not verify. Distinct from 1 (something
 * failed) and 2 (bad usage) because the page that queued the request reads
 * it: this is the one outcome that has a next step for the operator.
 */
const EXIT_UNVERIFIED = 3;

/**
 * The exit code for a verified package from a newer release than this site
 * (ReleaseProvenance::newerThanSite()). Its own code because the page shows
 * the `refused: ` line and not the number (RootRequest::EXIT_TOO_NEW).
 */
const EXIT_TOO_NEW = 4;

$manager = ($type === 'theme') ? new ThemeManager() : new PluginManager();
$dest_parent = PathHelper::getAbsolutePath($type === 'theme' ? 'theme' : 'plugins');
$tree_rel = ($type === 'theme' ? 'public_html/theme/' : 'public_html/plugins/');

/**
 * Verify a package that is about to go into the tree, and say so either way.
 *
 * The verdict line is the transcript's record and what the admin page reads
 * back. A signed package must also describe the directory it is about to
 * become: a theme archive verified as a plugin is still not a plugin.
 */
function install_extension_verify(string $dir, string $expected_rel, bool $fresh = false): PackageVerdict {
	// A package about to go into the tree is an archive, not a live tree:
	// nothing on a path no manifest lists may ride along (B6).
	$verdict = PackageSignature::verify($dir, null, array('fresh' => $fresh));
	if ($verdict->signed() && $verdict->root !== $expected_rel) {
		$verdict = new PackageVerdict(PackageSignature::UNREADABLE,
			'the manifest describes ' . $verdict->root . ', not ' . $expected_rel, $verdict->root, $verdict->key);
	}
	echo 'verdict: ' . $verdict->line() . "\n";
	return $verdict;
}

/**
 * The trust value a package that did not verify is installed under: 'unlogged'
 * for one signed by a key we trust but not shown to be in the public log,
 * 'unsigned' for everything else. Both carry the same restrictions (D6).
 */
function install_extension_restricted_trust(PackageVerdict $verdict): string {
	return $verdict->verdict === PackageSignature::UNLOGGED ? 'unlogged' : 'unsigned';
}

/**
 * Keys a verified package's key chain proved, written to the node's key files
 * by root (B9: the verifier only reads). Not root, nothing written. The log
 * keys before the install; the trusted set after it, by
 * install_extension_persist_trust() (PackageSignature::persistProvenKeys()).
 */
function install_extension_persist_keys(PackageVerdict $verdict): void {
	if (!$verdict->keys_proven || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
		return;
	}
	try {
		foreach (PackageSignature::persistProvenKeys(PackageSignature::withoutTrust($verdict->keys_proven)) as $line) {
			echo "key proven by the release log chain: $line\n";
		}
	} catch (Throwable $e) {
		// The keys first, or nothing (the agent's self-update and upgrade.php
		// refuse the same way): an install whose keys were not kept lowers the
		// bar the next release is checked against.
		fwrite(STDERR, 'not installed: the release-log keys this package proved could not be recorded: ' . $e->getMessage() . "\n");
		exit(1);
	}
}

/**
 * The trusted set a verified package's release leaves, written once the
 * package is in place. Not written, the package stays, and root's next
 * verify of the live tree records the same set (the code check on a host
 * that refuses unsigned code, else the plugin installers' run, at least
 * daily).
 */
function install_extension_persist_trust(?PackageVerdict $verdict): void {
	if ($verdict === null || !$verdict->signed() || !$verdict->keys_proven || !PackageSignature::trustOf($verdict->keys_proven)
			|| !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
		return;
	}
	try {
		foreach (PackageSignature::persistProvenKeys(PackageSignature::trustOf($verdict->keys_proven)) as $line) {
			echo "release keys this package's release sets: $line\n";
		}
	} catch (Throwable $e) {
		fwrite(STDERR, 'the release keys this package\'s release sets could not be recorded: ' . $e->getMessage() . "\n");
	}
}

/**
 * Copy a directory tree. rename() cannot be used: uploads/ and the code tree are
 * separate Docker volumes on every containerised site, and rename() across a
 * mount point fails with EXDEV — which is every container, not an edge case.
 */
function install_extension_copy_tree(string $from, string $to): bool {
	if (!is_dir($from)) {
		return false;
	}
	if (!is_dir($to) && !@mkdir($to, 0755, true)) {
		return false;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::SELF_FIRST);
	foreach ($it as $item) {
		$dest = $to . '/' . $it->getSubPathName();
		if ($item->isLink()) {
			// Checked in staging already; refused again here because this is
			// the step that would put it in the tree.
			return false;
		}
		if ($item->isDir()) {
			if (!is_dir($dest) && !@mkdir($dest, 0755, true)) {
				return false;
			}
		} elseif (!@copy($item->getPathname(), $dest)) {
			return false;
		}
	}
	return true;
}

/**
 * The database half of an install: the plugin's tables, migrations and row,
 * or the theme's registration. Plugin migrations are the plugin's own code,
 * so this runs as the web user (see install_extension_register_as_web_user),
 * never as root.
 */
function install_extension_register(string $type, string $name, $manager): void {
	// Nothing here decides whether the package is a local fork: that is in
	// the live manifest already (install_extension_mark_fork), and both the
	// plugin install and the theme sync copy the manifest's receives_upgrades
	// onto the row. Writing the row here instead was undone by the next sync.
	if ($type === 'plugin') {
		// $refresh_files is always false here: the by-name form fetched and
		// verified the files already, and a staged install's files are the ones
		// the operator uploaded. install() would otherwise re-run
		// refreshFromUpstream, which refuses a fork — and before it did, it
		// downloaded upstream over the fork seconds after putting it there.
		$result = $manager->install($name, false);
		if (is_array($result) && !empty($result['warnings'])) {
			foreach ($result['warnings'] as $w) {
				fwrite(STDERR, 'warning: ' . $w . "\n");
			}
		}
	} else {
		// A theme is registered by the sync that reads theme.json off disk.
		$manager->sync();
	}
	// A plugin that was switched off over its missing folder has one again: the
	// sync switches it on, and what waited for it (PluginManager::filesCameBack()).
	$row = $type === 'plugin' ? Plugin::get_by_plugin_name($name) : null;
	if ($row && $row->files_missing_since() !== '') {
		$manager->sync();
		echo "plugin $name " . (Plugin::get_by_plugin_name($name)->is_active() ? 'is on again' : 'could not be switched on again; the next sync tries again') . "\n";
	}
	RestoredPackages::settle($type, $name);
}

/**
 * What the site keeps of the original an uploaded fork starts from
 * (ForkOriginal::uploaded(), fork_combine_on_deploy.md D10): the starting
 * copy, by the new copy's own list and gathered from the copy just set aside,
 * and Joinery's copy where that is what the upload replaced. After the new
 * files are in place and before the mark is written. Nothing here stops an
 * install: a fork with no kept original is a fork all the same.
 *
 * @param string      $parent       The plugins/ or theme/ folder
 * @param string|null $aside        The copy the upload replaced, where it is kept; null when it replaced none
 * @param bool        $aside_as_shipped Whether that copy verified as signed before it was set aside
 */
function install_extension_keep_original(string $name, string $parent, ?string $aside, bool $aside_as_shipped): void {
	$shown = basename($parent) . '/' . PackageSignature::ORIGINAL_DIR . '/' . $name;
	try {
		$kept = ForkOriginal::uploaded($parent, $name, $aside, $aside_as_shipped);
	} catch (Throwable $e) {
		echo "local fork: the original it started from could not be kept: " . $e->getMessage() . "\n";
		return;
	}
	if ($kept['start'] !== 'none') {
		echo "local fork: the original it started from is kept at $shown." . ForkOriginal::START
			. " ({$kept['held']} of {$kept['listed']} files)\n";
	}
	if ($kept['next'] === 'made') {
		echo "local fork: Joinery's copy that was installed is kept at $shown." . ForkOriginal::NEXT . "\n";
	} elseif ($kept['next'] === 'failed') {
		echo "local fork: Joinery's copy that was installed could not be kept at $shown." . ForkOriginal::NEXT . "\n";
	}
}

/**
 * The fork mark: receives_upgrades: false in the live manifest of a package
 * the operator uploaded. From here on the deploy preserves the directory
 * whatever the incoming archive says, until the Updates from Joinery switch writes true again.
 * Written by root, before the database half, so the register step's read of
 * the manifest already sees it and the row never disagrees with the file.
 */
function install_extension_mark_fork(string $type, string $name, $manager, string $target, ?array $old_record = null): void {
	// An upload never brings its own record of what it started from: one in
	// the package would say whatever its author liked. The mark's writer
	// forgets one where the uploaded manifest did not already say false;
	// this covers the manifest that did.
	ForkRecord::forget($target);
	if ($manager->writeManifestReceivesUpgrades($name, false) === false) {
		fwrite(STDERR, "install_extension: could not write receives_upgrades into the $type's manifest\n");
		exit(1);
	}
	// The copy this one replaced had the same signed list: what the site
	// knew of it is still true of this one (fork_record.md D5).
	$carried = $old_record !== null && ForkRecord::carry($target, $old_record);
	install_extension_own($target);
	echo "local fork: receives_upgrades=false written to the $type's manifest; deploys leave $name alone until Updates from Joinery is turned on\n";
	$record = ForkRecord::of($target, false);
	echo 'local fork: ' . ForkRecord::transcript($record) . ($carried ? ' (carried from the copy it replaced)' : '') . "\n";
}

/**
 * The record of a replacement: one event-log row saying what was replaced
 * with what, so a replacement is as visible afterwards as an unsigned
 * install is.
 */
function install_extension_record_replaced(string $type, string $name, string $old_version, string $new_version,
		string $kept, string $trust, array $approver): void {
	$note = "type=$type name=$name from=" . ($old_version !== '' ? $old_version : 'unknown')
		. ' to=' . ($new_version !== '' ? $new_version : 'unknown')
		. " kept=$kept trust=$trust by=" . $approver['who'];
	try {
		$log = new EventLog(NULL);
		$log->set('evl_event', 'package_replaced');
		$log->set('evl_usr_user_id', $approver['user_id'] > 0 ? $approver['user_id'] : null);
		$log->set('evl_was_success', true);
		$log->set('evl_note', $note);
		$log->save();
		echo "event log: package_replaced\n";
	} catch (Throwable $e) {
		fwrite(STDERR, 'warning: could not write the event log row: ' . $e->getMessage() . "\n");
	}
}

/**
 * Bring a staged package out of uploads/staging into root's own working
 * directory, as $dest. Returns array(done, last lines of output).
 *
 * uploads/staging is the web user's, and that account can put a link in the
 * way of anything opened there. So a root run opens nothing there: the web
 * user packs the directory into a stream and root unpacks the stream. A link
 * in the path then leads the web user's tar, which reads only what the web
 * user could read anyway. A run that is not root is already not root and
 * copies it directly.
 *
 * Root unpacks what a lesser account sent, so the unpack keeps nobody's
 * ownership or special mode bits, takes no more bytes than a package may
 * hold, and tar itself refuses a member named outside the directory. Whatever arrives is then checked member by member
 * by the caller (links and anything that is not a plain file or directory
 * are refused) before it is read for anything.
 */
function install_extension_copy_out(string $staging_dir, string $dest): array {
	$out = array();
	$rc = 0;
	if (!install_extension_is_root()) {
		exec('cp -a --no-dereference ' . escapeshellarg($staging_dir) . ' '
			. escapeshellarg($dest) . ' 2>&1', $out, $rc);
		return array($rc === 0 && is_dir($dest), array_slice($out, -5));
	}
	$pack = DeploymentHelper::asWebUser('/usr/bin/tar -C ' . escapeshellarg($staging_dir) . ' -cf - .', '/');
	if ($pack['refused'] !== '') {
		return array(false, array('root does not read uploads/staging, and this run cannot switch to the web user'));
	}
	if (!@mkdir($dest, 0700)) {
		return array(false, array('could not make ' . $dest));
	}
	$unpack = '/usr/bin/tar -C ' . escapeshellarg($dest) . ' -xf - --no-same-owner --no-same-permissions';
	// No more than a package may hold, plus tar's own headers: the staged
	// tree can change after it was measured, and a file full of holes costs
	// the web user nothing and root every byte. A stream cut short fails
	// the unpack, and pipefail reports it.
	$cap = '/usr/bin/head -c ' . (AbstractExtensionManager::MAX_UNPACKED_BYTES + 16777216);
	exec('/bin/bash -c ' . escapeshellarg('umask 077; set -o pipefail; ' . $pack['command'] . ' | ' . $cap . ' | ' . $unpack)
		. ' 2>&1', $out, $rc);
	return array($rc === 0 && is_dir($dest), array_slice($out, -5));
}

/**
 * Remove a staged package and the <staging id> wrapper stage() made for it,
 * as the web user. Both are under uploads/staging, which that account owns
 * and can rearrange at any moment: a root process deleting there can be sent
 * elsewhere by a link put in its way (specs/shell_command_audit.md A9), so
 * root does not delete there at all. A run that is not root is already not
 * root and deletes inline. Where root cannot switch accounts the staged copy
 * is left in place and said so: the install itself is done.
 */
function install_extension_clear_staging(string $staging_dir): void {
	$wrapper = dirname($staging_dir);
	if (!install_extension_is_root()) {
		PathHelper::deleteTree($staging_dir);
		@rmdir($wrapper);
		return;
	}
	$remove = DeploymentHelper::asWebUser('/bin/rm -rf -- ' . escapeshellarg($staging_dir), '/');
	if ($remove['refused'] !== '') {
		fwrite(STDERR, "install_extension: staging left in place: root does not delete there, and this run cannot switch to the web user\n");
		return;
	}
	exec($remove['command'] . ' 2>&1', $out, $rc);
	if ((int)$rc !== 0) {
		fwrite(STDERR, "install_extension: staging left in place: the web user could not remove it\n");
		return;
	}
	// Empty by now, or it stays: rmdir removes nothing else.
	$tidy = DeploymentHelper::asWebUser('/bin/rmdir -- ' . escapeshellarg($wrapper), '/');
	if ($tidy['refused'] === '') {
		exec($tidy['command'] . ' 2>/dev/null');
	}
}

/**
 * Run the database half as the web user. A plugin's migrations are the
 * plugin's code; root runs none of it, signed or not. Only root can switch
 * accounts, and a run that is not root is already not root, so it registers
 * inline. Refuses rather than falling back to root when the switch cannot be
 * made: that would be the restriction quietly not applying.
 */
function install_extension_register_as_web_user(string $type, string $name): void {
	if (!install_extension_is_root()) {
		return;                     // not root: the caller registers inline
	}
	echo "running the database half of $type $name as " . DeploymentHelper::WEB_USER . "\n";
	$rc = install_extension_child($type, $name, '--register', null);
	if ($rc === null) {
		fwrite(STDERR, "install_extension: the $type's database half was not run; refusing to run it as root\n");
		exit(1);
	}
	if ($rc !== 0) {
		fwrite(STDERR, "install_extension: the $type's database half failed as " . DeploymentHelper::WEB_USER . " (exit $rc)\n");
		exit($rc);
	}
}

/**
 * Start this script again as the web user for one step that runs a plugin's
 * code (DeploymentHelper::asWebUser(): the web user's clean environment,
 * none of root's), with $stdin on its standard input, or none. Returns the
 * child's exit code, or null when the switch could not be made (said on
 * stderr); the caller never falls back to doing the step as root.
 */
function install_extension_child(string $type, string $name, string $mode, ?string $stdin): ?int {
	$as = DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($type)
		. ' ' . escapeshellarg($name) . ' ' . escapeshellarg($mode), '/');
	if ($as['refused'] !== '') {
		fwrite(STDERR, 'install_extension: ' . $as['refused'] . "\n");
		return null;
	}
	$proc = proc_open(array('/bin/sh', '-c', $as['command']),
		array(0 => $stdin === null ? array('file', '/dev/null', 'r') : array('pipe', 'r'), 1 => STDOUT, 2 => STDERR), $pipes);
	if (!is_resource($proc)) {
		fwrite(STDERR, "install_extension: could not start the step as " . DeploymentHelper::WEB_USER . "\n");
		return null;
	}
	if ($stdin !== null) {
		fwrite($pipes[0], $stdin);
		fclose($pipes[0]);
	}
	return (int)proc_close($proc);
}

/**
 * Email every superadmin. Sending mail reaches the mail plugins (a connected
 * mailbox, the direct attempt), so a root run hands it to a web-user child
 * with the message on its standard input; any other run sends here. Only
 * mail the sender says it sent is counted.
 */
function install_extension_tell_admins(string $type, string $name, string $subject, string $body): void {
	if (install_extension_is_root()) {
		$rc = install_extension_child($type, $name, '--tell-admins', (string)json_encode(array('subject' => $subject, 'body' => $body)));
		if ($rc !== 0) {
			fwrite(STDERR, "warning: the superadmins were not emailed (the step run as " . DeploymentHelper::WEB_USER
				. ($rc === null ? ' could not be started' : " stopped with exit $rc") . ")\n");
		}
		return;
	}
	$sent = 0;
	$failed = 0;
	foreach (new MultiUser(array('permission_range' => array(10, 10), 'deleted' => FALSE)) as $admin) {
		$to = trim((string)$admin->get('usr_email'));
		if ($to === '' || $admin->get('usr_is_disabled')) {
			continue;
		}
		try {
			if (EmailSender::sendText($to, $subject, $body)) {
				$sent++;
				continue;
			}
			fwrite(STDERR, "warning: could not email $to: the site's mail service did not take it\n");
		} catch (Throwable $e) {
			fwrite(STDERR, "warning: could not email $to: " . $e->getMessage() . "\n");
		}
		$failed++;
	}
	echo "email: $sent superadmin(s) told" . ($failed > 0 ? ", $failed not reached" : '') . "\n";
}

/**
 * Who approved an unsigned install, for the email and the event log: the
 * superadmin whose acknowledgement the dispatcher checked, or the operator at
 * the shell that ran this by hand.
 */
function install_extension_approver(int $approved_by, string $approved_ip, int $approved_at): array {
	if ($approved_by > 0) {
		$user = new User($approved_by, TRUE);
		$who = $user->key
			? trim((string)$user->get('usr_first_name') . ' ' . (string)$user->get('usr_last_name'))
				. ' (' . (string)$user->get('usr_email') . ', user ' . $approved_by . ')'
			: 'user ' . $approved_by;
		return array('user_id' => $approved_by, 'who' => $who,
			'ip' => $approved_ip !== '' ? $approved_ip : 'unknown',
			'at' => $approved_at > 0 ? gmdate('Y-m-d H:i:s', $approved_at) . ' UTC' : 'unknown',
			'how' => 'the warning page, after a second-factor confirmation');
	}
	$account = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
	return array('user_id' => 0, 'who' => 'an operator at a shell' . ($account !== '' ? " (account $account)" : ''),
		'ip' => 'local shell', 'at' => gmdate('Y-m-d H:i:s') . ' UTC',
		'how' => 'php utils/install_extension.php --acknowledged');
}

/**
 * What kind of theme a directory holds, said on the transcript: 'style' when
 * ThemeHelper::styleThemeRefusal() finds nothing to refuse, 'page' otherwise,
 * with the reason. A plugin is always 'page': it is code.
 */
function install_extension_kind(string $type, string $dir): string {
	if ($type === 'plugin' && SandboxPlugins::isSandboxedDir($dir)) {
		// Exactly a manifest and a src folder. It is code, so unsigned it is
		// warned about like any plugin; the kind only says how it is recorded.
		if (!SandboxPlugins::enabled()) {
			fwrite(STDERR, 'install_extension: refusing to install a sandboxed plugin. ' . SandboxPlugins::offMessage() . "\n");
			exit(1);
		}
		echo "kind: sandboxed (a manifest and its src folder; it reaches the site only through what the manifest declares)\n";
		return 'sandboxed';
	}
	if ($type !== 'theme') {
		return 'page';
	}
	$why = ThemeHelper::styleThemeRefusal($dir);
	if ($why === null) {
		echo "kind: style (stylesheets, fonts and images; nothing in it runs)\n";
		return 'style';
	}
	echo "kind: page ($why)\n";
	return 'page';
}

/**
 * The unsigned restrictions that are a record rather than a limit: the row
 * says 'unsigned' until a copy Joinery signed is on disk again, every
 * superadmin is told, and the event log has it. Root does this after the web user's half, so the trust value is root's
 * word and not the migration's.
 *
 * A style theme is the one unsigned package nobody is warned about: the
 * event log names the kind and the row records the verdict, and that is the
 * whole record. There is nothing in it to deactivate.
 */
function install_extension_record_unsigned(string $type, string $name, string $version, string $verdict_line,
		array $approver, string $trust, string $kind = 'page', bool $tell_admins = true): void {
	if ($type === 'plugin') {
		$row = Plugin::get_by_plugin_name($name);
		$column = 'plg_trust';
	} else {
		$row = Theme::get_by_theme_name($name);
		$column = 'thm_trust';
	}
	if ($row) {
		$row->set($column, $trust);
		$row->save();
		echo "$type $name: $column = $trust\n";
	} else {
		fwrite(STDERR, "warning: no database row for $type '$name' to record $column on\n");
	}
	if ($trust === 'signed') {
		return;
	}

	$site = (string)Globalvars::get_instance()->get_setting('webDir');
	$quiet = $kind === 'style';
	$note = "type=$type kind=$kind name=$name version=$version trust=$trust"
		. ($quiet ? ' installed_without_warning=yes' : ' approved_by=' . $approver['who']
			. ' ip=' . $approver['ip'] . ' at=' . $approver['at'])
		. ' verdict=' . $verdict_line;
	try {
		$log = new EventLog(NULL);
		$log->set('evl_event', $kind === 'sandboxed' ? 'sandboxed_package_installed' : 'unsigned_package_installed');
		$log->set('evl_usr_user_id', $approver['user_id'] > 0 ? $approver['user_id'] : null);
		$log->set('evl_was_success', true);
		$log->set('evl_note', $note);
		$log->save();
		echo 'event log: ' . ($kind === 'sandboxed' ? 'sandboxed' : 'unsigned') . "_package_installed (kind=$kind)\n";
	} catch (Throwable $e) {
		fwrite(STDERR, 'warning: could not write the event log row: ' . $e->getMessage() . "\n");
	}
	if ($quiet || !$tell_admins) {
		return;
	}

	$what = $trust === 'unlogged' ? "$type signed by Joinery but not in the public release log" : "unsigned $type";
	$subject = "An $what was installed on $site: $name $version";
	$body = "An $what was installed on $site.\n\n"
		. "$type: $name\nversion: $version\napproved by: " . $approver['who']
		. "\nhow: " . $approver['how'] . "\nwhen: " . $approver['at'] . "\nfrom: " . $approver['ip']
		. "\nverdict: $verdict_line\n\n"
		. PackageAcknowledgement::warning($trust === 'unlogged' ? PackageSignature::UNLOGGED : '') . "\n\n"
		. "It is listed with " . ($trust === 'unlogged' ? 'an Unlogged' : ($trust === 'sandboxed' ? 'a Sandboxed' : 'an Unsigned')) . " badge on the admin " . ($type === 'plugin' ? 'Plugins' : 'Themes')
		. " page. If nobody you know approved this, deactivate it and change every superadmin's password.\n";
	install_extension_tell_admins($type, $name, $subject, $body);
}

/** Give a path the tree's owner: root on a node, the developer's account on dev. */
function install_extension_own(string $path): void {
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

try {

	if ($tell_admins_only) {
		// Root's child for the email of an unsigned install: the message is
		// one JSON object on standard input. Run by hand as root it starts
		// its own child the same way.
		$message = json_decode((string)stream_get_contents(STDIN), true);
		if (!is_array($message) || !is_string($message['subject'] ?? null) || !is_string($message['body'] ?? null)
				|| $message['subject'] === '' || $message['body'] === '') {
			fwrite(STDERR, "install_extension: --tell-admins takes {\"subject\": ..., \"body\": ...} on standard input\n");
			exit(2);
		}
		install_extension_tell_admins($type, $name, $message['subject'], $message['body']);
		exit(0);
	}

	if ($register_only) {
		// The database half alone, for files already in place. This is what
		// root re-executes as the web user; it can be run by hand too, and by
		// hand as root it starts itself again as the web user. It records
		// nothing about trust — that is root's word, written by the caller
		// afterwards.
		if (!$manager->validateName($name)) {
			fwrite(STDERR, "install_extension: invalid $type name '$name'\n");
			exit(2);
		}
		if (!is_dir($dest_parent . '/' . $name)) {
			fwrite(STDERR, "install_extension: $type '$name' is not on disk\n");
			exit(1);
		}
		install_extension_register_as_web_user($type, $name);
		if (!install_extension_is_root()) {
			install_extension_register($type, $name, $manager);
			echo "registered $type: $name\n";
		}
		exit(0);
	}

	// What root records on the row when the files are in place: 'signed' from
	// the verifier, 'unsigned' from the owner's acknowledgement — or from
	// nothing at all, for a style theme, which has nothing to warn about.
	$trust = 'signed';
	$verdict_line = '';
	$kind = 'page';
	// Whether every superadmin is emailed about a package that is not signed.
	$tell_admins = true;
	// Set when --replace set an installed copy aside: what it was, where it is.
	$replaced = null;
	// What that copy started from (ForkRecord::of()), read before it moved.
	$old_fork_record = null;
	$old_as_shipped = false;

	if ($staged !== '') {
		// ---- from a directory the web side unpacked and checked ------------
		$dir = realpath($staged);
		$staging_root = realpath(PathHelper::getSiteRoot() . '/uploads/staging');
		// stage() hands over <staging id>/<name>: two levels down, so the
		// wrapper cleared afterwards is never uploads/staging itself.
		if ($dir === false || $staging_root === false
			|| strpos($dir, $staging_root . '/') !== 0 || !is_dir($dir)
			|| dirname(dirname($dir)) !== $staging_root) {
			fwrite(STDERR, "install_extension: staged path is not a package under uploads/staging\n");
			exit(2);
		}

		// Themes and plugins are addressed on disk by directory name, which is
		// what the web side's stage() resolved the manifest against; the
		// manifest's display name is a label, not an address.
		$staged_name = basename($dir);
		if (!$manager->validateName($staged_name)) {
			fwrite(STDERR, "install_extension: invalid $type name '$staged_name'\n");
			exit(2);
		}

		// Take a private copy BEFORE looking at anything in it.
		//
		// uploads/staging is www-data's, and www-data is the account this whole
		// spec assumes can be made to write a file. Checking the staged directory
		// and then installing from it leaves a window between the two in which a
		// symlink can appear — the check passes, the install follows the link, and
		// root writes wherever it points. Copy first, into a root-owned directory
		// nothing else can write, then check the copy and install the copy.
		//
		// The copy (install_extension_copy_out) brings a symlink across AS a
		// symlink rather than following it, so the check below sees what the
		// archive actually carried.
		// mktemp -d, not a name this script picks: it creates the directory
		// 0700 in one step, so there is no moment at which the path exists and
		// is not yet ours.
		$work = trim((string)shell_exec('mktemp -d 2>/dev/null'));
		if ($work === '' || !is_dir($work)) {
			fwrite(STDERR, "install_extension: could not make a working directory\n");
			exit(1);
		}
		$staging_dir = $dir;
		$dir = $work . '/' . $staged_name;

		list($copied, $copy_out) = install_extension_copy_out($staging_dir, $dir);
		if (!$copied) {
			fwrite(STDERR, "install_extension: could not copy the staged $type out of staging\n"
				. implode("\n", $copy_out) . "\n");
			PathHelper::deleteTree($work);
			exit(1);
		}
		// The copy is what is checked from here on, so the copy itself has to be
		// a real directory under the working directory: a staged leaf swapped for
		// a link between the realpath check and the cp arrives as a link, and
		// is_dir() would follow it to wherever it points
		// (specs/shell_command_audit.md A8).
		if (is_link($dir) || realpath($dir) !== $dir) {
			fwrite(STDERR, "install_extension: the staged $type is a link, not a directory - refused\n");
			PathHelper::deleteTree($work);
			exit(2);
		}

		// A symlink anywhere in what is about to be moved into the tree is a
		// symlink the archive's author chose the target of. The web side checks
		// this too; root checks it again, on its own copy, because root is the one
		// moving it. It runs before the manifest is opened: a manifest that is
		// a link would be read through, and one that is a pipe would never end.
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::SELF_FIRST);
		foreach ($it as $p) {
			if ($p->isLink()) {
				fwrite(STDERR, "install_extension: staged tree contains a symlink: " . $p->getPathname() . "\n");
				PathHelper::deleteTree($work);
				exit(2);
			}
			// A device, pipe or socket is nothing a package holds, and root is
			// about to hand this tree to the web user.
			if (!$p->isFile() && !$p->isDir()) {
				fwrite(STDERR, "install_extension: staged tree contains something that is not a file or a directory: " . $p->getPathname() . "\n");
				PathHelper::deleteTree($work);
				exit(2);
			}
		}

		// The manifest is read again here rather than trusted from the request:
		// what names the extension is what is in the directory root is about to
		// move, not what a web request said about it.
		$manifest_file = $dir . '/' . ($type === 'theme' ? 'theme.json' : 'plugin.json');
		if ($type === 'plugin' && SandboxPlugins::isSandboxedDir($dir)) {
			// A sandboxed plugin's manifest is checked here, on root's own
			// copy, before anything moves: the name it gives must be the
			// directory's, and a manifest the tier would refuse is refused now.
			$manifest_file = $dir . '/' . SandboxManifest::FILE;
			try {
				SandboxManifest::fromFile($manifest_file, $staged_name);
			} catch (SandboxManifestException $e) {
				fwrite(STDERR, "install_extension: " . $e->getMessage() . "\n");
				PathHelper::deleteTree($work);
				exit(2);
			}
		}
		if (!is_file($manifest_file)) {
			fwrite(STDERR, "install_extension: no " . basename($manifest_file) . " in the staged directory\n");
			PathHelper::deleteTree($work);
			exit(2);
		}

		// Root's own copy, checked and not yet read for anything but its
		// manifest name: this is the moment to ask who built it.
		$verdict = install_extension_verify($dir, $tree_rel . $staged_name, true);
		$verdict_line = $verdict->line();
		// The kind is decided after the verdict and before anything moves: a
		// style theme holds nothing that runs, so the unsigned warning has
		// nothing to warn about and it installs; a page theme that is not
		// ours is refused unless the owner acknowledged the warning.
		$kind = install_extension_kind($type, $dir);
		if (!$verdict->signed()) {
			// Signed by us but not shown to be logged is no better than
			// unsigned: handled the same, recorded as what it is (D6).
			$restricted = install_extension_restricted_trust($verdict);
			if ($kind === 'style') {
				$trust = $restricted;
				echo "$restricted style theme: nothing in it runs, so it installs without the warning\n";
			} elseif (HostRestrictions::has('unsigned_packages')) {
				// The host's rule, ahead of any acknowledgement: on a box we host
				// for other people the owner's yes is not ours to take
				// (specs/host_restrictions.md D3).
				fwrite(STDERR, "install_extension: refusing to install an unverified $type ($verdict->verdict). "
					. HostRestrictions::unsignedRefusal() . "\n");
				PathHelper::deleteTree($work);
				exit(EXIT_UNVERIFIED);
			} elseif (PackageSignature::publisherBox()) {
				// This box runs host installers out of its tree unverified, and
				// the acknowledgement is a row the web tier writes (D6).
				fwrite(STDERR, "install_extension: refusing to install an unverified $type ($verdict->verdict). "
					. PackageAcknowledgement::PUBLISHER_SENTENCE . "\n");
				PathHelper::deleteTree($work);
				exit(EXIT_UNVERIFIED);
			} elseif (!$acknowledged) {
				fwrite(STDERR, "install_extension: refusing to install an unverified $type ($verdict->verdict).\n"
					. ($restricted === 'unlogged' ? '' : "This package was not built by Joinery. ")
					. PackageAcknowledgement::warning($verdict->verdict) . "\n"
					. "To install it anyway, answer the warning on the admin page, or re-run this command with --acknowledged.\n");
				PathHelper::deleteTree($work);
				exit(EXIT_UNVERIFIED);
			} else {
				// A sandboxed plugin's row says so, whichever of the two it was.
				$trust = $kind === 'sandboxed' ? 'sandboxed' : $restricted;
				echo "$restricted $type: installing on the owner's acknowledgement, under the unsigned restrictions\n";
			}
		} else {
			// Ours, and which release of ours: read from the directory just
			// verified, before a key is recorded or anything moves.
			$too_new = ReleaseProvenance::newerThanSite($dir, $type);
			if ($too_new !== null) {
				fwrite(STDERR, "refused: $too_new\n");
				PathHelper::deleteTree($work);
				exit(EXIT_TOO_NEW);
			}
			install_extension_persist_keys($verdict);
		}
		if ($type === 'plugin' && ($server_part = PackageInstallPage::serverPart($dir, json_decode((string)@file_get_contents($dir . '/plugin.json'), true) ?: array())) !== '') {
			echo "note: $server_part\n";
		}

		$target = $dest_parent . '/' . $staged_name;
		// An earlier plugin of this name still waiting for its files to be
		// removed, or a sandboxed package that is a different plugin from the
		// one installed (another manifest id): refused before anything moves.
		if ($type === 'plugin') {
			$why = PluginInstallIdentity::installRefusal($staged_name, $target, $dir);
			if ($why !== '') {
				fwrite(STDERR, "install_extension: $why\n");
				PathHelper::deleteTree($work);
				exit(2);
			}
		}
		// An upload is marked a local fork below, and the site releases come
		// from, and a site that passes releases on, make none of a package
		// their release holds (AbstractExtensionManager::forkRefusal()).
		// Refused before anything moves, whether or not the folder is there.
		// A sandboxed plugin carries no mark and no release ships one.
		if ($kind !== 'sandboxed' && ($fork_refusal = $manager->forkRefusal($staged_name)) !== '') {
			fwrite(STDERR, "install_extension: $fork_refusal\n");
			PathHelper::deleteTree($work);
			exit(2);
		}
		if (is_dir($target)) {
			// Refused rather than replaced unless the operator said so:
			// replacing an installed extension in place is a different act
			// from installing one, and doing it by accident is how a local
			// fork disappears. The page offers Replace and Discard for this
			// case, and only Replace reaches here with the flag.
			if (!$replace) {
				fwrite(STDERR, "install_extension: $type '$staged_name' is already installed at $target.\n"
					. "Pass --replace to overwrite it (the current copy is kept), "
					. "or uninstall it first.\n");
				PathHelper::deleteTree($work);
				exit(2);
			}
			// A plugin keeps its kind: a native plugin's tables, hooks and
			// row are not a sandboxed one's, nor the other way round.
			if ($type === 'plugin' && SandboxPlugins::isSandboxedDir($target) !== SandboxPlugins::isSandboxedDir($dir)) {
				fwrite(STDERR, "install_extension: plugin '$staged_name' is installed as a "
					. (SandboxPlugins::isSandboxedDir($target) ? 'sandboxed' : 'native') . " plugin and the upload is not; "
					. "a plugin cannot change kind in place. Uninstall it first.\n");
				PathHelper::deleteTree($work);
				exit(2);
			}
			// A system extension is pulled fresh by every deploy whatever its
			// manifest says, so replacing it would last until the next one.
			if ($manager->isSystemExtension($staged_name)) {
				fwrite(STDERR, "install_extension: $type '$staged_name' is a system $type; every deploy replaces it with the shipped version, so it cannot be replaced or forked here.\n");
				PathHelper::deleteTree($work);
				exit(2);
			}
			$old_manifest = $manager->liveManifest($staged_name);
			$old_version = is_array($old_manifest) ? (string)($old_manifest['version'] ?? '') : '';
			// Read before the copy moves aside: an upload with the same signed
			// list carries this on (install_extension_mark_fork()).
			$old_fork_record = ForkRecord::of($target, false);
			// Whether the copy about to be set aside is Joinery's as shipped,
			// asked while it is still under its own name: then it is what
			// the site keeps as the copy this fork has not taken
			// (ForkOriginal::uploaded()). A sandboxed plugin is no fork.
			if ($kind !== 'sandboxed') {
				try {
					$old_as_shipped = PackageSignature::verify($target)->signed();
				} catch (Throwable $e) {
					$old_as_shipped = false;
				}
			}
			$kept = DeploymentHelper::setAsidePackage($dest_parent, $staged_name);
			if ($kept === '') {
				fwrite(STDERR, "install_extension: could not move the existing $type aside\n");
				PathHelper::deleteTree($work);
				exit(1);
			}
			echo "existing $type kept at $kept\n";
			foreach (DeploymentHelper::pruneReplacedCopies($dest_parent, $staged_name) as $old) {
				echo "removed an older replaced copy: $old\n";
			}
			$replaced = array('old_version' => $old_version, 'kept' => $kept);
		}

		// Copy, not rename: the working directory and the code tree may be
		// separate volumes in a container, and rename() across a mount point is
		// EXDEV. A failure part way leaves the bytes in staging, where they can
		// be looked at — and puts the set-aside copy back, so a failed
		// replacement is not a missing extension.
		// A package that is not ours replacing one already on this site: its
		// row says so before its files can be read. The row's old mark would
		// otherwise stand for the new files until the end of this run, and a
		// plugin that is switched on is read by every request in between
		// (PluginContracts leaves a not-ours plugin's internal entries out).
		$early_mark = null;
		if (in_array($trust, PluginContracts::NOT_OURS, true)) {
			$early_row = $type === 'plugin' ? Plugin::get_by_plugin_name($staged_name) : Theme::get_by_theme_name($staged_name);
			$early_column = $type === 'plugin' ? 'plg_trust' : 'thm_trust';
			if ($early_row && (string)$early_row->get($early_column) !== $trust) {
				$early_mark = array($early_row, $early_column, $early_row->get($early_column));
				$early_row->set($early_column, $trust);
				$early_row->save();
				echo "$type $staged_name: $early_column = $trust (before its files are placed)\n";
			}
		}
		// A record the upload brought is its author's word, not the site's. It
		// goes from root's own copy before that copy is placed, so a run that
		// ends between here and the mark leaves none standing, and a sandboxed
		// package, which is never marked, places none either.
		ForkRecord::forget($dir);
		$copied = install_extension_copy_tree($dir, $target);
		// What this process read of the old copy (liveManifest()) is not what
		// is on disk now.
		SandboxPlugins::reset();
		if (!$copied) {
			fwrite(STDERR, "install_extension: could not copy the staged $type into place\n");
			PathHelper::deleteTree($target);
			if ($replaced !== null && @rename($dest_parent . '/' . $replaced['kept'], $target)) {
				echo "the previous $type is back in place\n";
			}
			if ($early_mark !== null) {
				// The new files did not land, so the row says what it said
				// before, whether or not the old files came back: a row left
				// 'unsigned' over nothing would read as an acknowledgement to
				// the next install from disk.
				$early_mark[0]->set($early_mark[1], $early_mark[2]);
				$early_mark[0]->save();
				echo "$type $staged_name: {$early_mark[1]} put back\n";
			}
			PathHelper::deleteTree($work);
			exit(1);
		}
		PathHelper::deleteTree($work);
		// uploads/staging is the web user's, so the web user removes it. Root
		// deleting there would follow a directory swapped for a link between
		// the look and the delete, to wherever the link points; the web user
		// following one reaches nothing it could not already delete.
		install_extension_clear_staging($staging_dir);
		install_extension_own($target);
		echo "installed $type files: $staged_name\n";
		install_extension_persist_trust($verdict);
		$name = $staged_name;

		// Uploaded, so a local fork: the mark goes into the live manifest
		// before anything reads it for the row. A sandboxed plugin carries no
		// mark (its manifest admits no such key): no release ships one, so a
		// deploy always keeps it (DeploymentHelper::preserveReason).
		if ($kind !== 'sandboxed') {
			install_extension_keep_original($name, $dest_parent,
				$replaced !== null ? $dest_parent . '/' . $replaced['kept'] : null, $old_as_shipped);
			install_extension_mark_fork($type, $name, $manager, $target, $old_fork_record);
		}

		if ($type === 'plugin') {
			// The pool's class map named files in the directory that just
			// changed; a request holding the old map must not fail to find a
			// class that moved. The cache file is removed here; each pool
			// process drops its own copy on the next request.
			ClassAutoloader::flush();
		}

		if ($replaced !== null) {
			$new_manifest = json_decode((string)@file_get_contents($target . '/' . basename($manifest_file)), true);
			// (manifest.json for a sandboxed plugin, set above)
			$new_version = is_array($new_manifest) ? (string)($new_manifest['version'] ?? '') : '';
			$replaced['new_version'] = $new_version;
			echo "replaced $type $name " . ($replaced['old_version'] !== '' ? $replaced['old_version'] : '(version not stated)')
				. ' with ' . ($new_version !== '' ? $new_version : '(version not stated)')
				. '; previous copy kept at ' . $replaced['kept'] . "\n";
		}

	} else {
		// ---- by name, from the upgrade source ------------------------------
		if (!$manager->validateName($name)) {
			fwrite(STDERR, "install_extension: invalid $type name '$name'\n");
			exit(2);
		}
		{
			// The marketplace is first-party only, so an archive from it that
			// does not verify is a publishing defect, and is refused outright:
			// there is no acknowledgement path by name.
			// refreshFromUpstream() downloads into a root-owned working
			// directory, verifies there, and only then replaces the live
			// directory. It throws on anything but `signed`; the on-disk copy
			// is untouched. Themes and plugins alike.
			// Joinery's copy of the release this site runs may be here already,
			// moved out of the way for a fork (RestoredPackages::stepOut()).
			$here_already = is_dir($dest_parent . '/' . $name) ? null : ForkOriginal::standing($dest_parent, $name, ForkOriginal::NEXT);
			if ($here_already !== null
					&& PackageSignature::verify($here_already, null, array('fresh' => true, 'name' => $name))->signed()
					&& @rename($here_already, $dest_parent . '/' . $name)) {
				echo "Joinery's copy that was kept on this site is put back\n";
				ClassAutoloader::flush();
			} else {
				$here_already = null;
			}
			try {
				$refreshed = $here_already === null && $manager->refreshFromUpstream($name);
			} catch (PackageUnverifiedException $e) {
				echo 'verdict: ' . $e->verdict->line() . "\n";
				fwrite(STDERR, "install_extension: refusing to install an unverified $type (" . $e->getMessage() . ")\n");
				exit(EXIT_UNVERIFIED);
			} catch (PackageTooNewException $e) {
				// Not on to the files on disk: the package was asked for by
				// name, and this is the answer to that.
				fwrite(STDERR, 'refused: ' . $e->getMessage() . "\n");
				exit(EXIT_TOO_NEW);
			}
			if ($refreshed) {
				echo "verdict: signed: fetched from the upgrade source and verified\n";
				$verdict_line = 'signed: fetched from the upgrade source and verified';
				install_extension_own($dest_parent . '/' . $name);
			} else {
				// Not in the catalog: the files already on disk are what will be
				// installed, and they are held to the same question. The
				// publishing box trusts its own tree — every plugin here is the
				// source the archives are built from, and its live manifests
				// are stale the moment a file is edited.
				if (!is_dir($dest_parent . '/' . $name)) {
					fwrite(STDERR, "install_extension: $type '$name' is not in the upgrade source's catalog and is not on disk\n");
					exit(1);
				}
				if (!PackageSignature::publisherBox()) {
					$verdict = install_extension_verify($dest_parent . '/' . $name, $tree_rel . $name);
					$verdict_line = $verdict->line();
					$kind = install_extension_kind($type, $dest_parent . '/' . $name);
					if (!$verdict->signed()) {
						// A row that already says 'unsigned' is a package the
						// owner acknowledged once, still on disk as root left
						// it (a repair, a reinstall after an uninstall that kept
						// the files). It stays under the unsigned restrictions.
						// A style theme never needed acknowledging.
						$existing = $type === 'plugin' ? Plugin::get_by_plugin_name($name) : Theme::get_by_theme_name($name);
						$trust_column = $type === 'plugin' ? 'plg_trust' : 'thm_trust';
						$restricted = install_extension_restricted_trust($verdict);
						if ($kind === 'style') {
							$trust = $restricted;
							echo "$restricted style theme: nothing in it runs, so it installs without the warning\n";
						} elseif (HostRestrictions::has('unsigned_packages')) {
							// A row saying 'unsigned' is no acknowledgement here: it
							// may have arrived in a restored database (D3).
							fwrite(STDERR, "install_extension: refusing to install an unverified $type from disk ($verdict->verdict). "
								. HostRestrictions::unsignedRefusal() . "\n");
							exit(EXIT_UNVERIFIED);
						} elseif ($existing && in_array((string)$existing->get($trust_column), array('unsigned', 'unlogged'), true)) {
							$trust = (string)$existing->get($trust_column);
							echo "$trust $type: previously acknowledged; installing under the unsigned restrictions\n";
						} else {
							fwrite(STDERR, "install_extension: refusing to install an unverified $type from disk ($verdict->verdict). "
								. "A package that is not ours is installed by uploading it, where the warning can be answered.\n");
							exit(EXIT_UNVERIFIED);
						}
					}
				} else {
					echo "verdict: signed: this is the publishing box, which trusts its own tree\n";
					$verdict_line = 'signed: this is the publishing box, which trusts its own tree';
					// Trusting the tree says who wrote the files, not what they
					// are: a sandboxed plugin is still refused while sandboxed
					// plugins are off, and still recorded as sandboxed, so it is
					// listed and counted as one. Nobody is emailed: the box's own
					// tree is its source.
					$kind = install_extension_kind($type, $dest_parent . '/' . $name);
					if ($kind === 'sandboxed') {
						$trust = 'sandboxed';
						$tell_admins = false;
					}
				}
			}
		}
	}

	// ---- files only ---------------------------------------------------------
	// The verified files are in place and that is all that was asked: a
	// package whose row came with a copied database and whose folder did not
	// (_reconcile_upgradable_assets.sh). Its database half is the next
	// update_database's, which runs as the web user.
	if ($files_only) {
		echo "files in place for $type: $name\n";
		exit(0);
	}

	// ---- the database half -------------------------------------------------
	// Files are in place, verified and owned. What is left is the package's
	// own code (table creation, migrations), and root runs none of it,
	// whoever built the package: a root run starts it as the web user.
	install_extension_register_as_web_user($type, $name);
	if (!install_extension_is_root()) {
		install_extension_register($type, $name, $manager);
	}

	// Root's word on who built it, and the record of an unsigned install.
	$manifest_path = $dest_parent . '/' . $name . '/' . ($type === 'theme' ? 'theme.json'
		: ($kind === 'sandboxed' ? SandboxManifest::FILE : 'plugin.json'));
	$manifest = json_decode((string)@file_get_contents($manifest_path), true);
	$version = is_array($manifest) ? (string)($manifest['version'] ?? '') : '';
	$approver = install_extension_approver($approved_by, $approved_ip, $approved_at);
	install_extension_record_unsigned($type, $name, $version, $verdict_line, $approver, $trust, $kind, $tell_admins);
	if ($replaced !== null) {
		install_extension_record_replaced($type, $name, $replaced['old_version'], $version, $replaced['kept'], $trust, $approver);
	}

	echo "installed $type: $name\n";
	exit(0);

} catch (Exception $e) {
	fwrite(STDERR, 'install_extension: ' . $e->getMessage() . "\n");
	exit(1);
}
