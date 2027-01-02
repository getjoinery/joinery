<?php
	/**
	 * EXTENSION FLAG MODEL (themes and plugins)
	 *
	 *   receives_upgrades   — operator on the *target* site says: replace this on
	 *                         upgrade. Default true. Set false to keep a local fork.
	 *                         Lives in the on-disk manifest (theme.json/plugin.json)
	 *                         and is mirrored to the DB column (thm_/plg_receives_upgrades).
	 *                         The admin "Mark Preserved/Upgradable" buttons write both.
	 *
	 *   included_in_publish — operator on the *source* site says: include this in the
	 *                         published archives. Default true. Set false for dev-only
	 *                         or deprecated extensions.
	 *
	 *   is_system           — flagged in theme.json/plugin.json as "must always be
	 *                         present on every site" (e.g. the admin theme). Always
	 *                         pulled fresh on upgrade regardless of receives_upgrades.
	 *
	 *   audience            — operator on the *source* site says: this was built for
	 *                         these sites. A list of domains in the manifest; absent
	 *                         means every site. It decides catalog LISTING only — the
	 *                         extension is still published, still upgraded on the sites
	 *                         running it, and still downloadable by name.
	 *
	 * WHAT ROOT VERIFIES BEFORE A DEPLOY (specs/package_signing.md WP2). The
	 * core archive and every theme and plugin archive carry a signed
	 * RELEASE_MANIFEST. After each is extracted into staging and before any
	 * of it is copied anywhere — the self-update's deployment files
	 * included — PackageSignature::verify() checks the signature against
	 * config/release_verify_keys and every file against the listing. Anything
	 * but `signed` aborts the upgrade with the verdict, so `upgrade_source`
	 * chooses where a verified archive is fetched from and nothing more. Every
	 * run, the re-run after a self-update too, makes its staging new, unpacks
	 * there itself and removes it whole when it ends. A release older than the
	 * live VERSION is refused unless a person confirmed the downgrade, and the
	 * staged tree is checked once more as a whole before it goes live. The origin
	 * (root_node) upgrades from nothing and aborts before any of this.
	 *
	 * @version 1.64 - a theme or plugin is taken only as the copy the staged core's statement holds
	 *                 (upgrade_refuse_other_copy()): an earlier one is signed too, with the holes closed since
	 * @version 1.63 - staging belongs to the run alone: made new, unpacked with DeploymentHelper::unpackArchive(), removed
	 *                 whole at every end; the re-run after a self-update unpacks the archive again instead of taking over
	 *                 its parent's staging. A theme or plugin archive gives the one folder asked for or nothing
	 *                 (downloadPackage()). A release older than the live VERSION is refused (upgrade_refuse_older_core()),
	 *                 and the whole staged tree is checked before the swap (upgrade_verify_whole_stage())
	 * @version 1.62 - the library step's warnings are printed without --verbose too
	 * @version 1.61 - run as root, it first asks root's copy of the host converger whether root may run this site's code
	 *                 (--check-tree), before a file of the site is loaded: an upgrade ends by giving the whole tree to
	 *                 root, vendor/ and kept forks included, which no release replaces
	 * @version 1.60 - root's upgrade lock is in root's own folder, /var/lib/joinery/sites/SITE/upgrade.lock, with the mark
	 *                 of a completed re-run beside it; a lock that cannot be opened is said apart from one that is held.
	 *                 The kept release manifest is written by _kept_manifest.sh, into a folder root has just made
	 * @version 1.59 - a theme or plugin the source publishes with a newer release than the staged core ends the upgrade before
	 *                 the deploy (upgrade_refuse_newer_than_core()): the source published while this run was downloading
	 * @version 1.58 - a plugin or theme this site has and whose files are missing is downloaded with the rest (extensions_to_download()),
	 *                 and a missing active theme says whether the upgrade source has it
	 * @version 1.57 - the install history row is written over a fresh database connection when the run lost its own
	 * @version 1.56 - a database update killed partway (exit 137) runs once more before the upgrade rolls back
	 * @version 1.55 - ?serve-upgrade and ?serve-release-notes on a site that serves no releases answer 404, not a redirect
	 * @version 1.55 - a run that stops because baseDir or site_template is empty exits 1: it ends before APPLY_RESULT can be printed
	 * @version 1.54 - the compatibility check: before the swap each kept plugin is read against the replaced plugins it is
	 *                 built on (and each replaced one against the kept), and the running release's
	 *                 utils/plugin_compatibility.php switches off what no longer fits; a swap that fails puts it back
	 * @version 1.53 - the install history's classes load before the deploy: loaded after it, the new
	 *                release's class met the old base classes in memory and the run died at its end;
	 *                the APPLY_RESULT line is printed before the run is recorded, so no recording failure hides it
	 * @version 1.52 - APPLY_RESULT says why a run stopped: stop {kind: refused|stopped, reason}, what upgrade_abort() recorded,
	 *               cut to 500 characters
	 * @version 1.51 - the upgrade lock is opened close-on-exec: no step the run starts inherits it
	 *                (specs/root_loads_no_plugin_class.md WP9)
	 * @version 1.50 - a run that downloads starts with a newly made, empty archive directory, and creates the core
	 *                archive with an exclusive open: nothing left under an archive's name is written through
	 * @version 1.49 - the kept release archive is written by server_manager's own tool as the web user, the archive
	 *                on its standard input: this process no longer loads UpgradeRetention (root runs core only)
	 * @version 1.48 - the running tree's ADOPT list is read only where the class exists (a pre-swap file names only classes every site has)
	 * @version 1.47 - a plugin a site uses but lacks (PluginAddressMoves::ADOPT, read from the staged release) is downloaded with the rest, as root
	 * @version 1.46 - the database update and the theme and plugin sync run as the web user when this run is root
	 *                (DeploymentHelper::asWebUser): both load plugin code. A run that cannot switch accounts
	 *                fails that step and says why, never runs it as root (specs/no_plugin_root.md G8)
	 * @version 1.45 - plugin area word clash comment: the area keeps its word
	 * @version 1.44 - before the swap, names each plugin area word the new release's core also answers (PluginAreas::coreClashes)
	 * @version 1.43 - every step heading carries the step clock (t+N.Ns since the run began), and a self-update
	 *                re-run carries its parent's start (JOINERY_UPGRADE_STARTED), so duration_seconds counts the
	 *                whole upgrade rather than the time since the restart; a carried start more than a day old
	 *                is not adopted (reviewer2 B4)
	 * @version 1.42 - after the last rollback point, an upgrade run as root removes installed composer packages
	 *               the shipped code no longer needs (utils/composer_prune.php), then reloads web PHP again;
	 *               the reload is one function, upgrade_reload_web_php() (specs/email_provider_sdk_removal.md WP8)
	 * @version 1.41 - a site other sites upgrade from serves its release's package fix archives before the swap
	 *                (PackageFixPublisher::serveReceived): its new support bundle sent container hosts for them first (B21)
	 * @version 1.40 - a declared package name may not end in a dash (NAME- is a remove), and only a name
	 *                 apt-cache knows exactly reaches apt-get, which otherwise reads an unmatched name as a
	 *                 regular expression over every package (reviewer1 B2)
	 * @version 1.39 - a declared package name is held to apt's own alphabet before dpkg-query or apt-get sees it,
	 *                 and both are called with -- : a plugin.json extension named to start with - was an apt
	 *                 option, run as root (specs/shell_command_audit.md U3)
	 * @version 1.38 - site_db_role.sh runs as root after the last schema-touching step of every upgrade: a site
	 *   still connecting as postgres gets its own database role, and the objects this process (connected as the
	 *   old role) created are handed to the site's role (mail_access_hardening WP4, reviewer2 B3)
	 * @version 1.37 - the files a release stopped shipping are read from its listing under the key its archive
	 *                verified with: a node that walked the key chain to this release does not hold that key on disk
	 *                until the end of the upgrade, so the listing read as none and nothing was removed; a file under
	 *                install_tools/release_keys/ the release does not list is removed too (0.8.580 left retired keys)
	 * @version 1.36 - serve-verify-key: only the origin serves its repository's list; a republisher serves the set it
	 *                holds, and no site serves its own key file (release_key_rotation B10, B11)
	 * @version 1.35 - only the core archive sets the trusted set it records (a theme or plugin built by an earlier
	 *                release verified under its set); published archive URLs carry a query naming their bytes, so a
	 *                cache never serves an earlier release's copy (release_key_rotation B7, B8)
	 * @version 1.34 - no relay refusal: a relay is rebuilt from the bundle its site's release carries, so the site
	 *                upgrades first and the map holds X-Wing keys back from a relay older than 3.16
	 *                (RelayMapExporter::relayTakes); a same-version run reports a reinstall, not an upgrade
	 * @version 1.33 - a site whose mail relay is older than 3.16 refuses the upgrade before anything is staged
	 *                (upgrade_relay_ready; specs/post_quantum_sealing.md Q8)
	 * @version 1.32 - the static page cache flush keeps the cache's index, which holds whether the cache is on:
	 *                deleting it turned a cache its operator had turned off back on at every upgrade
	 * @version 1.31 - the re-run after a self-update knows where its parent downloaded the core archive, so a
	 *                management node keeps it on that run too (B55 live: every release that self-updates kept none)
	 * @version 1.30 - a management node keeps the core archive it applied (UpgradeRetention::keep_applied_archive), so
	 *                a copy of one of its sites onto a host can install that release (B55)
	 * @version 1.29 - the swap is DeploymentHelper::swapLiveTree(): a holding serve.php answers 503 while the code
	 *                moves, where public_html used to be without serve.php for a moment (a 500 to whoever landed then)
	 * @version 1.28 - the staged release's missing tables and columns are added before its code goes live
	 *                (DeploymentHelper::schemaAhead), and the staged tree is given the modes fix_permissions.sh
	 *                gives the executable set (not 770) before the swap, so it is readable the moment it serves
	 * @version 1.27 - the plugin migrations the post-swap sync ran enter the structured apply result with
	 *                their own outcome (sync_extensions 1.3.0 migrations_run); a deferred one is left out
	 * @version 1.26 - a declared extension a package run is upgrading (dpkg reads it "unpacked" for a moment),
	 *                or one held, is present, not missing (fleet_security_patching WP3, the lost .deb)
	 * @version 1.25 - serve-release-notes: the notes of every release in a version range, for a republishing
	 *                site's auto-notes
	 * @version 1.24 - update_database runs without --verbose: its debug output overran the transcript the
	 *                agent keeps, and its no-change notes were counted as schema changes
	 * @version 1.23 - serve-verify-key on the publishing box serves release_keys/release/, the current set, never a
	 *                key a rotation retired (specs/release_key_rotation.md R8, F11)
	 * @version 1.22 - the previous release's maintenance_scripts and RELEASE_MANIFEST(.sig) are kept under
	 *                public_html_last/.release_last before the deploy replaces them, and every rollback puts them back
	 *                with the code (DeploymentHelper 1.10); fix_permissions.sh runs again after the composer step, so
	 *                what composer installs is owned and moded like the rest of the tree before the deploy tier reads it
	 * @version 1.21 - a site container engine site (/run/.containerenv) keeps its held release manifest as a Docker
	 *                one does (specs/site_container_engine.md WP3): a rebuild puts the image's older one back
	 * @version 1.20 - no 'Plugin loading' step before the swap (it matched no plugin file); the deploy tier
	 *                loads every active plugin's bootstrap after the swap and rolls back if one throws
	 * @version 1.19 - a site other sites upgrade from (DeploymentHelper::servesReleases()) takes every theme and
	 *                plugin its source publishes, installed here or not, so the releases it republishes carry them
	 * @version 1.18 - the extension table says "Edited here, will be replaced" for a package the deploy
	 *                replaces whose files changed since install, naming the first one (specs/local_edits_detected.md)
	 * @version 1.17 - only the run a self-update re-execs (JOINERY_UPGRADE_RERUN=1) resumes from staging; any
	 *                other run downloads into an empty staging. A continuation killed after merging the theme
	 *                and plugin archives left staging the core archive's check refused, on every later run
	 *                (gvisor_site_sandbox_trial.md B3). And the staged VERSION waits beside staging from
	 *                the self-update check to the deploy, so staging that carries it is the core archive
	 *                alone, for an older upgrade.php the agent puts back after such a run too. The re-exec'd
	 *                run marks a completed upgrade for its parent (JOINERY_UPGRADE_DEPLOYED_MARK), so a
	 *                release reinstalled at its own version keeps the files it deployed: VERSION unchanged
	 *                had the parent put the replaced ones back and say the upgrade stopped.
	 * @version 1.16 - ?serve-upgrade on a site that has published no release answers 404 with why, not a fatal
	 * @version 1.15 - the self-update check also runs when a run resumes from staging (only the download is
	 *                skipped), and the unreachable browser Continue page is gone; a self-update that does
	 *                not end in a deploy puts the deployment files back (and empties staging): a run that aborts after copying them left a new upgrade.php under the old release's
	 *                signed manifest, and the agent then refused every apply on that node as a modified file
	 * @version 1.14 - the active-theme check asks DeploymentHelper::preserveReason, the rule the deploy itself
	 *                applies: a live theme the release does not carry is kept, so it no longer blocks (a customer
	 *                theme the origin does not publish stopped a rollout at galactictribune, 0.8.477)
	 * @version 1.13 - staging and the downloaded archives live beside the code (SITE/upgrades and
 *                SITE/upgrade_archives, or the deploy volume's), never in uploads/, which is data and
 *                may be another filesystem (specs/one_data_root.md D6); the disk-space check asks
 *                the deploy root for all of it; what older releases left in uploads/ goes after a deploy
	 * @version 1.12 - keys a release proves that cannot be recorded stop the upgrade before anything is deployed
	 * @version 1.11 - the disk-space check before download asks for room measured from the live code tree
 *                (a staged copy and the archives where it stages, a failed copy in the deploy root,
 *                added up when they share a disk), never less than 500MB per disk
	 * @version 1.10 - every command-line run that takes the upgrade lock is recorded in the site's install
 *                history (ReleaseInstall), with the commits and log entry of a release it installed, or why
 *                it stopped; a browser is sent to the Updates page (/admin/admin_updates), which asks for
 *                and watches an upgrade, and the web-only pages here are gone
 * @version 1.9 - the release log (spec release_transparency, WP4): every archive is verified as a
	 *                fresh archive, and on a node that requires the log, `signed` needs a public log
	 *                entry too (`unlogged` refuses); keys the release's chain proves are persisted;
	 *                TransparencyProof is loaded from staging when the live tree lacks it
	 * @version 1.8 - the declared-packages step waits up to five minutes for apt's lock, and a failed
	 *               apt-get update no longer skips the install (an upgrade lost the race to the
	 *               host converger's own apt-get on two nodes, 0.8.460)
	 * @version 1.7 - the declared-packages step installs system packages (extra.joinery-system-packages,
	 *               plugin requires.packages) beside PHP extensions, through the same resolver
	 * @version 1.6 - a local fork (live manifest receives_upgrades=false) is downloaded and then preserved
	 *               (DeploymentHelper::preserveReason), so the extension table says it will not upgrade
	 *               (specs/package_replace_on_upload.md WP3)
	 * @version 1.5 - in a container, a release that passes its deploy tier keeps a copy of its manifest in
	 *               config/release_manifest/ (site_housekeeping.sh puts it back after a rebuild); the
	 *               one-time list of two scripts retired before signed manifests existed is gone:
	 *               every managed node has taken it, and the files are removed
	 * @version 1.4 - maintenance_scripts/ files the previous signed release shipped and this one does not
	 *               are removed once the new release has passed its deploy tier; a file no release listed stays
	 * @version 1.3 - the structured apply result: an APPLY_RESULT line at the end of every CLI run
	 *               (versions, migrations with rows, schema changes, plugins, deploy tier, rollback)
	 * @version 1.2 - the browser-upgrade note says a minute, which is the host
	 *                timer's tick, and that a runner transcript showing it
	 *                waited out the runner lock is converged by that tick too
	 *                (agent tier 1 slice 1, review R2).
	 * @version 1.1 - verifies every archive before it deploys it; serves
	 *                ?serve-verify-key=1 so a fresh install can fetch the
	 *                release key from its upgrade source. The early
	 *                self-update block is gone: it asked tar for
	 *                utils/upgrade.php while the members are
	 *                ./public_html/utils/upgrade.php, so it never copied
	 *                anything; the post-extraction self-update is the one
	 *                that works (review round 1, R1).
	 */

	// Detect CLI mode early to avoid loading unnecessary UI components
	$is_cli = (php_sapi_name() === 'cli');

	/**
	 * Open a file of this process's own for reading, in a folder another
	 * account may write, and return the handle only when what was opened is
	 * that file: a regular file, not a link, the same file the path names
	 * (device and inode of the open handle against the path's own), with one
	 * name, and, when this process is root, owned by root. Everything after
	 * uses the handle, never the path again. Null when it is anything else.
	 *
	 * @return resource|null
	 */
	function upgrade_open_own_file($path) {
		if (!is_string($path) || $path === '') {
			return null;
		}
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			return null;
		}
		clearstatcache(true, $path);
		$open = fstat($handle);
		$named = @lstat($path);
		$is_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
		if ($open === false || $named === false
				|| ($named['mode'] & 0170000) !== 0100000 || ($open['mode'] & 0170000) !== 0100000
				|| $open['dev'] !== $named['dev'] || $open['ino'] !== $named['ino']
				|| $open['nlink'] !== 1
				|| ($is_root && $open['uid'] !== 0)) {
			fclose($handle);
			return null;
		}
		return $handle;
	}

	// Make $dir new and empty, this account's own: whatever stood there is gone
	// first (a link is removed, not followed). Nobody else can write in it.
	// Everybody can read it, because the checks that load staged code do so as
	// the web user (DeploymentHelper::testBootstrap()). '' when it is there,
	// else why not.
	function upgrade_make_own_dir($dir) {
		$dir = rtrim($dir, '/');
		$out = array();
		exec('rm -rf -- ' . escapeshellarg($dir) . ' 2>&1', $out);
		clearstatcache();
		if (file_exists($dir) || is_link($dir)) {
			return 'What is at ' . $dir . ' could not be removed' . ($out ? ': ' . implode(' | ', array_slice($out, 0, 3)) : '');
		}
		if (!@mkdir($dir, 0755) || !@chmod($dir, 0755)) {
			return 'The folder ' . $dir . ' could not be made';
		}
		return '';
	}

	// The staging folder this run made is its own to remove, whole, however the
	// run ends: a refusal, a failed unpack, an exit, a fatal error. A run that
	// stopped before it made one (another run holds the lock) has none and
	// removes nothing. What a killed run leaves, the next run removes first.
	function upgrade_claim_staging($stage_location) {
		static $registered = false;
		$GLOBALS['UPGRADE_STAGING'] = rtrim($stage_location, '/');
		if (!$registered) {
			$registered = true;
			register_shutdown_function('upgrade_clear_staging');
		}
	}

	// Remove this run's staging folder, if it has one. False when it is still there.
	function upgrade_clear_staging() {
		$dir = (string)($GLOBALS['UPGRADE_STAGING'] ?? '');
		$GLOBALS['UPGRADE_STAGING'] = '';
		if ($dir === '') {
			return true;
		}
		exec('rm -rf -- ' . escapeshellarg($dir) . ' 2>&1');
		clearstatcache();
		return !file_exists($dir);
	}

	// Turn the run's HTML into the plain text a terminal or a log file wants.
	// Only tags this pipeline actually emits are removed: an unexpected <...> in
	// a tar or php -l error message is content, and passes through untouched.
	function upgrade_plain_text($html) {
		$tags = 'h[1-6]|p|div|span|strong|b|em|i|small|code|pre|a|table|td|th|hr'
			. '|fieldset|form|input|button|label|select|option|textarea';
		$text = preg_replace('~<script\b[^>]*>.*?</script>~is', '', $html); // jy-allow-script: a pattern or a held-back tag, not a script the page runs
		$text = preg_replace('~<br\s*/?>~i', "\n", $text);
		$text = preg_replace('~<li\b[^>]*>~i', '  - ', $text);
		$text = preg_replace('~</(li|h[1-6]|p|div|ul|ol|tr|table)>~i', "\n", $text);
		$text = preg_replace('~<(h[1-6]|p|ul|ol|table|tr)\b[^>]*>~i', "\n", $text);
		$text = preg_replace('~</?(' . $tags . ')\b[^>]*>~i', '', $text);
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return preg_replace("~\n{3,}~", "\n\n", $text);
	}

	// The upgrade narrates itself once, in HTML. A CLI run - an agent job, cron,
	// a scripted deploy - has no browser, and its transcript is read afterwards
	// on the job detail page inside a <pre>, where markup written for a browser
	// arrives as the literal characters <br>. Rather than ask each of the ~130
	// output sites to know which mode it is in, the whole run is buffered and
	// converted at the one point that knows the answer. Everything upgrade.php
	// calls is covered too.
	if ($is_cli) {
		ob_start('upgrade_plain_text');
	}

	// Why root may not run the code this file is part of, or null when it may.
	// Null as well where this machine has no converger, or one from before it
	// could be asked.
	function upgrade_tree_refusal($site_root, $converger = '/usr/local/sbin/joinery-host-converger') {
		if (!is_file($converger) || strpos((string)@file_get_contents($converger), '--check-tree)') === false) {
			return null;
		}
		exec('/bin/bash ' . escapeshellarg($converger) . ' --check-tree ' . escapeshellarg(basename($site_root)) . ' '
			. escapeshellarg($site_root) . ' 2>&1', $said, $exit);
		return $exit === 0 ? null : (trim(implode(' ', $said)) ?: 'the host converger did not answer (exit ' . $exit . ')');
	}

	// Before the first file of the site is loaded: what follows runs all of it.
	if ($is_cli && function_exists('posix_geteuid') && posix_geteuid() === 0) {
		$refusal = upgrade_tree_refusal(dirname(__DIR__, 2));
		if ($refusal !== null) {
			echo 'Upgrade refused, nothing was changed: ' . htmlspecialchars($refusal)
				. '. Root runs nothing of this site until a person has settled it (docs/deploy_and_upgrade.md, "A site whose code the web server could write").<br>';
			exit(1);
		}
	}

	require_once( __DIR__ . '/../includes/PathHelper.php');

	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
	require_once(PathHelper::getIncludePath('includes/DeploymentHelper.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	$settings = Globalvars::get_instance();
	$baseDir = $settings->get_setting('baseDir');
	$site_template = $settings->get_setting('site_template');
	$full_site_dir = $baseDir.$site_template;

	if($baseDir == '' || !$baseDir){
		echo '$baseDir is empty.  Aborting upgrade.<br>';
		exit(1);
	}

	if($site_template == '' || !$site_template){
		echo '$site_template is empty.  Aborting upgrade.<br>';
		exit(1);
	}
	$verbose = false;
	$force_upgrade = false;
	$confirm_downgrade_cli = false;

	if ($is_cli) {
		// Parse command line arguments
		$options = getopt("", ["verbose", "force-upgrade", "confirm-downgrade"]);
		$verbose = isset($options['verbose']);
		$force_upgrade = isset($options['force-upgrade']);
		$confirm_downgrade_cli = isset($options['confirm-downgrade']);
	} else {
		// Use existing $_GET/$_POST parsing
		$verbose = isset($_REQUEST['verbose']);
		$force_upgrade = isset($_REQUEST['force-upgrade']);
	}

	// ------------------------------------------------------------------
	// THE STRUCTURED APPLY RESULT (specs/agent_recipes_and_vocabulary.md,
	// "The structured apply result"). One bounded JSON object, printed as the
	// last line of a CLI run — APPLY_RESULT: {...} — beside the transcript,
	// which stays for forensics. It is what a person, the management node's
	// job page and staged_rollout read instead of grepping the transcript:
	// the versions, each migration and schema change, the plugins synced, the
	// deploy tier's verdict, and whether and where it rolled back. Counts and
	// names only, never row data.
	// ------------------------------------------------------------------
	function upgrade_read_version($path) {
		$v = is_readable($path) ? trim((string)@file_get_contents($path)) : '';
		return preg_match('/^\d+\.\d+\.\d+$/', $v) ? $v : null;
	}

	/** Record where a rollback happened and whether the schema was already migrated. */
	function apply_result_rolled_back($step, $schema_ahead) {
		// Tables or columns added before the swap are ahead of the code a
		// rollback puts back, whichever step it rolled back from.
		$schema_ahead = $schema_ahead || !empty($GLOBALS['APPLY_RESULT']['schema_changes']);
		$GLOBALS['APPLY_RESULT']['rolled_back'] = array(
			'rolled_back' => true, 'step' => $step, 'schema_ahead_of_code' => (bool)$schema_ahead);
	}

	/**
	 * Why a run that did not finish stopped, for its APPLY_RESULT: what
	 * upgrade_abort() recorded, as refused (a verification said no) or
	 * stopped, and its title and detail as one line of plain text cut to 500
	 * characters. Null when nothing was recorded.
	 */
	function apply_result_stop($stop) {
		if (!is_array($stop) || !is_string($stop['detail'] ?? null)) {
			return null;
		}
		$reason = mb_substr(trim(preg_replace('/\s+/', ' ', upgrade_plain_text($stop['detail']))), 0, 500);
		return $reason === '' ? null : array('kind' => ($stop['outcome'] ?? '') === 'refused' ? 'refused' : 'stopped', 'reason' => $reason);
	}

	function apply_result_emit() {
		if (!empty($GLOBALS['APPLY_RESULT_SUPPRESS'])) {
			return; // a self-update re-ran the pipeline; the child printed the result
		}
		$r = $GLOBALS['APPLY_RESULT'];
		$r['version_after'] = upgrade_read_version(__DIR__ . '/../VERSION');
		$r['duration_seconds'] = max(0, (int)round(microtime(true) - (float)$GLOBALS['APPLY_RESULT_STARTED']));
		// Under 24 KiB, so the line survives the agent's 48 KiB output tail
		// whatever the transcript around it (review B19): the long lists are
		// cut from the end, their full counts kept, and the cut is said.
		$r['migrations_total'] = count($r['migrations']);
		$r['schema_changes_total'] = count($r['schema_changes']);
		$r['plugins_total'] = count($r['plugins']);
		if ($r['outcome'] !== 'completed' && ($stop = apply_result_stop($GLOBALS['UPGRADE_STOP'] ?? null)) !== null) {
			$r['stop'] = $stop;
		}
		$r['truncated'] = false;
		while (strlen(json_encode($r)) > 24000) {
			$r['truncated'] = true;
			if (count($r['schema_changes']) > 0) { array_pop($r['schema_changes']); continue; }
			if (count($r['migrations']) > 0)     { array_pop($r['migrations']); continue; }
			if (count($r['plugins']) > 0)        { array_pop($r['plugins']); continue; }
			break;
		}
		// The result line first: recording the run can fail, and a failure
		// there must never take the run's result with it.
		echo "\nAPPLY_RESULT: " . json_encode($r) . "\n";
		upgrade_record_install($r);
	}

	// The site's own install history (ReleaseInstall, shown on the Updates
	// page): one row per run that got as far as holding the upgrade lock. The
	// class and its table arrive with the release that introduces them, so a
	// run on a site without them yet records nothing, and a failure to record
	// is said in the transcript, never allowed to change the run's outcome.
	// Both classes were loaded when the lock was taken, before the deploy;
	// nothing here may load a class, which by now would come from the new
	// tree (see where UPGRADE_RECORD is set).
	function upgrade_record_install(array $r) {
		if (empty($GLOBALS['UPGRADE_RECORD']) || !class_exists('ReleaseInstall', false)) {
			return;
		}
		try {
			$running = ($r['outcome'] === 'completed' && class_exists('ReleaseProvenance', false)) ? ReleaseProvenance::running() : null;
			$row = new ReleaseInstall(NULL);
			foreach (upgrade_install_fields($r, $GLOBALS['UPGRADE_STOP'] ?? null,
					$GLOBALS['decode_response']['system_version'] ?? null, $running) as $field => $value) {
				$row->set($field, $value);
			}
			// Host housekeeping restarts PostgreSQL when it puts it in its
			// fence, which closes the connection this run has held since it began.
			$db = DbConnector::get_instance();
			try {
				$db->get_db_link()->query('SELECT 1');
			} catch (PDOException $e) {
				$db->reconnect();
			}
			$row->save();
		} catch (Throwable $e) {
			echo "Warning: this run could not be added to the install history: " . $e->getMessage() . "\n";
		}
	}

	/**
	 * The install history row for a run: its APPLY_RESULT, why it stopped (what
	 * upgrade_abort() recorded, or null), the version it was installing, and the
	 * running release's statement fields when it installed one. The outcomes
	 * are ReleaseInstall's constants, spelled out because this file runs
	 * against a core that may not have the class yet.
	 */
	function upgrade_install_fields(array $r, $stop, $to_version, $running) {
		$why = is_array($stop) ? mb_substr(trim(upgrade_plain_text($stop['detail'])), 0, 4000) : '';
		// A run that stopped before the source named a version leaves it
		// empty, rather than reading as an update to the version it ran.
		$row = array(
			'rin_from_version' => $r['version_before'],
			'rin_to_version'   => $to_version ?: ($r['outcome'] === 'completed' ? $r['version_after'] : null),
		);
		if ($r['outcome'] === 'completed') {
			$row['rin_outcome'] = 'installed';
			if (is_array($running)) {
				$row['rin_core_commit']  = $running['core_commit'] ?: null;
				$row['rin_agent_commit'] = $running['agent_commit'] ?: null;
				$row['rin_log_origin']   = $running['log_origin'] ?: null;
				$row['rin_log_index']    = $running['log_index'];
			}
		} elseif (!empty($r['rolled_back']['rolled_back'])) {
			$row['rin_outcome'] = 'rolled_back';
			$row['rin_detail']  = 'Rolled back at the ' . $r['rolled_back']['step'] . ' step' . ($why !== '' ? '. ' . $why : '.');
		} elseif (is_array($stop)) {
			$row['rin_outcome'] = $stop['outcome'] === 'refused' ? 'refused' : 'stopped';
			$row['rin_detail']  = $why;
		} else {
			$row['rin_outcome'] = 'stopped';
			$row['rin_detail']  = 'The run ended before finishing; its transcript says why.';
		}
		return $row;
	}

	$GLOBALS['APPLY_RESULT'] = array(
		'version_before'   => upgrade_read_version(__DIR__ . '/../VERSION'),
		'version_after'    => null,
		'self_updated'     => getenv('JOINERY_UPGRADE_RERUN') === '1',
		'outcome'          => 'failed',
		'migrations'       => array(),
		'schema_changes'   => array(),
		// Steps that did not stop the upgrade but left something for a person
		// (a site still connecting as postgres because site_db_role.sh failed).
		'warnings'         => array(),
		'plugins'          => array(),
		'deploy_tier'      => array('verdict' => 'not_run', 'failed_tests' => array()),
		'rolled_back'      => array('rolled_back' => false, 'step' => null, 'schema_ahead_of_code' => false),
		'duration_seconds' => 0,
	);
	// A self-update re-run is the same upgrade: it carries the parent's start
	// (JOINERY_UPGRADE_STARTED), so the step clock and duration_seconds count
	// from when the run began, not from the restart. Only a start in the last
	// day is adopted: no real upgrade runs longer.
	$carried_start = getenv('JOINERY_UPGRADE_STARTED');
	$GLOBALS['APPLY_RESULT_STARTED'] = (getenv('JOINERY_UPGRADE_RERUN') === '1' && is_numeric($carried_start)
		&& (float)$carried_start <= microtime(true) && (float)$carried_start > microtime(true) - 86400)
		? (float)$carried_start : microtime(true);
	$GLOBALS['APPLY_RESULT_SUPPRESS'] = false;

	if ($is_cli) {
		register_shutdown_function('apply_result_emit');
	}

	// Helper function to output and flush immediately
	function upgrade_echo($message) {
		echo $message;
		if (ob_get_level() > 0) {
			ob_flush();
		}
		flush();
	}

	// After a self-update the refreshed pipeline must run from the start. On
	// the web a human is present to click Continue; on CLI (agent jobs, cron,
	// scripted deploys) nobody is, so re-exec the same command automatically.
	// One-shot: if the re-run lands in a self-update state again (a copy that
	// silently didn't take), stop and ask rather than loop.
	function self_update_cli_rerun() {
		global $argv, $upgrade_lock_handles;
		if (getenv('JOINERY_UPGRADE_RERUN') === '1') {
			echo "  Automatic re-run already attempted once and deployment files still differ.\n";
			echo "  Investigate before re-running manually.\n";
			exit(1);
		}
		echo "  Deployment tools updated — continuing automatically with the refreshed pipeline.\n\n";
		if (ob_get_level() > 0) {
			ob_flush();
		}
		flush();
		// The child marks here that its upgrade completed. A release reinstalled
		// at its own version (--force-upgrade, to repair a node's files) leaves
		// VERSION as it was, so VERSION alone told the restore below that
		// nothing deployed, and it put the files the run had replaced back.
		$deployed_mark = self_update_deployed_mark();
		if ($deployed_mark !== '') {
			@unlink($deployed_mark);
		}
		$cmd = 'JOINERY_UPGRADE_RERUN=1 JOINERY_UPGRADE_DEPLOYED_MARK=' . escapeshellarg($deployed_mark)
			. ' JOINERY_UPGRADE_STARTED=' . escapeshellarg(sprintf('%.3F', (float)$GLOBALS['APPLY_RESULT_STARTED']))
			. ' ' . escapeshellarg(PHP_BINARY);
		foreach ($argv as $arg) {
			$cmd .= ' ' . escapeshellarg($arg);
		}
		// The child unpacks the archive again into a staging of its own, so this
		// one goes now, under the lock: one staged release on the disk at a time.
		upgrade_clear_staging();
		// The re-exec'd child acquires the upgrade lock from scratch; holding it
		// here through passthru() would deadlock the child against its parent.
		if (!empty($upgrade_lock_handles)) {
			release_upgrade_lock($upgrade_lock_handles);
			$upgrade_lock_handles = null;
		}
		$GLOBALS['APPLY_RESULT_SUPPRESS'] = true;
		passthru($cmd, $exit_code);
		self_update_restore(false, $deployed_mark);
		exit($exit_code);
	}

	// Where the re-exec'd child marks a completed upgrade for its parent:
	// beside the lock the self-update kept its originals under, or '' when
	// nothing was kept.
	function self_update_deployed_mark() {
		$kept = $GLOBALS['SELF_UPDATE_ORIGINALS'] ?? null;
		return (is_array($kept) && !empty($kept['lock'])) ? $kept['lock'] . '.deployed' : '';
	}

	// The self-update copies the release's deployment files over the live ones
	// before anything else is checked, so a run that then stops short of a
	// deploy has to put them back (DeploymentHelper::restoreSelfUpdateFiles
	// says why and how). $in_process: the run that made the copy is still
	// running, holding the lock, with its staging in use. $deployed_mark: the
	// file the re-exec'd child writes once its upgrade completed; then the
	// files it deployed stay, whatever VERSION says.
	function self_update_restore($in_process = false, $deployed_mark = '') {
		global $stage_location, $full_site_dir;
		$kept = $GLOBALS['SELF_UPDATE_ORIGINALS'] ?? null;
		if (!$kept || !method_exists('DeploymentHelper', 'restoreSelfUpdateFiles')) return;
		if ($deployed_mark !== '' && is_file($deployed_mark)) {
			@unlink($deployed_mark);
			unset($GLOBALS['SELF_UPDATE_ORIGINALS']);
			return;
		}
		// It takes the lock at $kept['lock'] again. For a root run that is root's;
		// the one in uploads/ is held here meanwhile, as acquire_upgrade_lock() does.
		$in_uploads_path = upgrade_lock_path((string)$full_site_dir, false);
		$in_uploads = ($in_process || $kept['lock'] === $in_uploads_path) ? null : upgrade_lock_open_found($in_uploads_path);
		if ($in_uploads && !upgrade_lock_try($in_uploads)) {
			$r = array('status' => 'locked', 'failed' => array());
		} else {
			$r = DeploymentHelper::restoreSelfUpdateFiles($kept, $in_process, (string)($stage_location ?? ''));
		}
		if ($in_uploads) {
			fclose($in_uploads);
		}
		if ($r['status'] === 'unknown_version' || $r['status'] === 'version_unreadable') {
			echo "  Deployment files were not put back: this site's VERSION could not be read, so the tree was left as it is.\n";
		} elseif ($r['status'] === 'locked') {
			echo "  Deployment files were not put back: another upgrade holds the lock.\n";
		} elseif ($r['status'] === 'restored') {
			unset($GLOBALS['SELF_UPDATE_ORIGINALS']);
			if ($r['failed']) {
				echo "  This release is not in place, and these deployment files could not be put back: "
					. implode(', ', $r['failed']) . ".\n";
			} else {
				echo "  This release is not in place; the deployment files are back as they were.\n";
			}
		}
	}

	// Seconds since the upgrade began, as the step clock prints it ("t+42.1s").
	// The gap between two headings is how long the step between them took.
	function upgrade_elapsed() {
		return sprintf('t+%.1fs', max(0, microtime(true) - (float)($GLOBALS['APPLY_RESULT_STARTED'] ?? microtime(true))));
	}

	// Section header: emits as plain heading on CLI, as <h3> for web, with the
	// step clock beside it.
	function out_step($title) {
		global $is_cli;
		if ($is_cli) {
			echo "\n=== " . strtoupper($title) . " === [" . upgrade_elapsed() . "]\n";
		} else {
			echo '<br><h3>' . htmlspecialchars($title) . ' <small>[' . upgrade_elapsed() . ']</small></h3>';
		}
	}

	// Non-fatal styled message: warning, info, or success. Emits as plain prefix on CLI.
	// $body may contain raw HTML (caller is responsible for any escaping it needs).
	function out_alert($level, $title, $body = '') {
		global $is_cli;
		$prefix = ['warning' => '[WARN] ', 'info' => '[INFO] ', 'success' => '[OK] '];
		if ($is_cli) {
			echo ($prefix[$level] ?? '') . $title . "\n";
			if ($body !== '') echo "  " . strip_tags(str_replace('<br>', "\n  ", $body)) . "\n";
			return;
		}
		$styles = [
			'warning' => 'border:2px solid #856404;background:#fff3cd;color:#856404',
			'info'    => 'border:2px solid #0c5460;background:#d1ecf1;color:#0c5460',
			'success' => 'border:2px solid #155724;background:#d4edda;color:#155724',
		];
		$style = $styles[$level] ?? $styles['info'];
		echo '<div style="padding:10px;margin:10px 0;' . $style . '">';
		echo '<strong>' . htmlspecialchars($title) . '</strong>';
		if ($body !== '') echo '<br>' . $body;
		echo '</div>';
	}

	// Name of the PHP-FPM service on this host, or '' if there is none.
	// Prefers the version running this script, because that is the PHP the web
	// tier loads; falls back to whatever FPM service is installed so a host whose
	// CLI and web PHP differ still gets reloaded. Never guesses a name that has
	// no init script or unit behind it - reloading a service that does not exist
	// is the silent no-op this exists to prevent.
	function upgrade_find_fpm_service() {
		$has_service = function ($name) {
			return file_exists('/etc/init.d/' . $name)
				|| file_exists('/lib/systemd/system/' . $name . '.service')
				|| file_exists('/usr/lib/systemd/system/' . $name . '.service')
				|| file_exists('/etc/systemd/system/' . $name . '.service');
		};

		$preferred = 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-fpm';
		if ($has_service($preferred)) {
			return $preferred;
		}

		$found = array();
		foreach (glob('/etc/init.d/php*-fpm') ?: array() as $path) {
			$found[] = basename($path);
		}
		foreach (glob('/lib/systemd/system/php*-fpm.service') ?: array() as $path) {
			$found[] = basename($path, '.service');
		}
		foreach (glob('/usr/lib/systemd/system/php*-fpm.service') ?: array() as $path) {
			$found[] = basename($path, '.service');
		}
		$found = array_unique($found);
		if (empty($found)) {
			return '';
		}
		// Highest version wins when a host carries more than one.
		usort($found, 'version_compare');
		return (string) end($found);
	}

	// Reload web PHP, so the next request loads what is on disk now: Apache
	// graceful, then the PHP-FPM service. Graceful reload only, never a
	// stop/start from inside the box. Derives the FPM service from the PHP
	// running this script, the same PHP the web tier loads: a hardcoded name
	// matches nothing on a host running any other version, and because the
	// failure is silent the upgrade would report success while opcache kept
	// serving the old code. $prefix is the upgrade's root prefix where the
	// caller is not root.
	function upgrade_reload_web_php($prefix, $verbose, $not_picked_up) {
		exec($prefix . 'apache2ctl graceful 2>/dev/null');
		$fpm_service = upgrade_find_fpm_service();
		if ($fpm_service === '') {
			// No FPM on this host (mod_php, or PHP served some other way).
			// apache2ctl graceful above already reloaded it.
			if ($verbose) upgrade_echo('No PHP-FPM service present; Apache reloaded<br>');
			return;
		}
		$fpm_out = array();
		$fpm_return = 0;
		exec($prefix . 'service ' . escapeshellarg($fpm_service) . ' reload 2>&1', $fpm_out, $fpm_return);
		if ($fpm_return !== 0) {
			out_alert('warning', 'Could not reload ' . htmlspecialchars($fpm_service),
				$not_picked_up . ' Reload it by hand: service ' . htmlspecialchars($fpm_service) . ' reload<br>'
				. htmlspecialchars(implode(' ', array_slice($fpm_out, -3))));
		} else if ($verbose) {
			upgrade_echo('Reloaded web PHP (' . htmlspecialchars($fpm_service) . ')<br>');
		}
	}

	// Abort the upgrade with a styled error message. The staging folder this run
	// made, if it has made one, goes as the process ends (upgrade_claim_staging()).
	// Use for pre-deployment failures (validation, missing prerequisites, bad downloads).
	// Post-deployment failures should use DeploymentHelper::performRollback() instead.
	function upgrade_abort($title, $detail = '') {
		global $is_cli;
		// For the install record: a verification refusal says so in its title.
		$GLOBALS['UPGRADE_STOP'] = array(
			'outcome' => strpos($title, 'Upgrade refused') === 0 ? 'refused' : 'stopped',
			'detail'  => $title . ($detail !== '' ? ': ' . $detail : ''),
		);
		if ($is_cli) {
			echo "ERROR: $title\n";
			if ($detail !== '') echo "  $detail\n";
		} else {
			echo '<div style="border: 2px solid #dc3545; padding: 15px; margin: 10px 0; background-color: #f8d7da; color: #721c24;">';
			echo '<strong>' . htmlspecialchars($title) . '</strong>';
			if ($detail !== '') echo '<br>' . $detail;
			echo '</div>';
		}
		exit(1);
	}

	// The verifier, or the transition to it. Every release since the manifest
	// gate carries includes/PackageSignature.php, and it travels with the
	// self-update set below so a newer verifier lands before it is needed. On
	// the one upgrade that first brings it, the re-run after the self-update
	// is a new upgrade.php against a live includes/ that has no verifier yet;
	// staging has it, and it is loaded from there for that run, said out loud.
	// That is the same trust the old upgrade.php just placed in the archive
	// when it copied the deployment files out of it and re-ran.
	//
	function upgrade_verifier_ready($stage_directory) {
		if (class_exists('PackageSignature')) {
			return true;
		}
		$staged = rtrim($stage_directory, '/') . '/includes/PackageSignature.php';
		if (is_file($staged)) {
			upgrade_echo('The verifier is not on this node yet; using the one in the staged release for this run.<br>');
			require_once($staged);
			return class_exists('PackageSignature', false);
		}
		return false;
	}

	// TransparencyProof, the release-log checks the verifier calls, is NOT in
	// the self-update set: adding a file to that set makes the re-run find one
	// more file to copy, and the re-run is one-shot. So a node that has the new
	// verifier but not yet its helper loads the helper from staging, for this
	// run only. Staging may have changed since it was extracted, and
	// this runs as root - so, unlike the verifier itself (which a node without
	// one has nothing to check with), the helper is checked first: its bytes
	// must be the ones the release's signed listing names, under a key this
	// node holds. Called after the key file is ensured.
	function upgrade_proof_ready($stage_location, $stage_directory) {
		if (class_exists('TransparencyProof')) {
			return;
		}
		$staged = rtrim($stage_directory, '/') . '/includes/TransparencyProof.php';
		if (!is_file($staged)) {
			return;   // a release from before the log; the verifier never reaches for it
		}
		$listing = PackageSignature::trustedListing(rtrim($stage_location, '/'));
		$listed = is_array($listing) ? ($listing['public_html/includes/TransparencyProof.php'] ?? null) : null;
		$hash = @hash_file('sha256', $staged);
		if ($listed === null || $hash === false || !hash_equals($listed, $hash)) {
			upgrade_abort('Upgrade refused: the staged release-log checker does not match the release',
				'includes/TransparencyProof.php in staging is not the file the release\'s signed listing names, '
				. 'so it is not loaded. Nothing has been deployed.');
		}
		require_once($staged);
	}

	// The release verification key file, when this node has none yet: the same
	// answer the host converger writes on every tick, from the same source —
	// the agent bundle's manifest in the live tree, which root installed. An
	// upgrade that ran before the converger's first tick with the new runner
	// would otherwise refuse every archive for want of a key.
	function upgrade_ensure_verify_keys($full_site_dir, $live_directory) {
		$keys_file = $full_site_dir . '/config/release_verify_keys';
		if (is_file($keys_file) && PackageSignature::readKeys($keys_file) !== array()) {
			return;
		}
		$manifest = json_decode((string)@file_get_contents($live_directory . '/agent_dist/manifest.json'), true);
		$key = is_array($manifest) ? trim((string)($manifest['signing_public_key'] ?? '')) : '';
		$raw = $key !== '' ? base64_decode($key, true) : false;
		if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
			return;
		}
		$existing = is_file($keys_file) ? (string)@file_get_contents($keys_file) : '';
		if (@file_put_contents($keys_file, rtrim($existing, "\n") . ($existing !== '' ? "\n" : '') . base64_encode($raw) . "\n") !== false) {
			@chmod($keys_file, 0644);
			upgrade_echo('Release verification key written to config/release_verify_keys from the agent bundle in the live tree.<br>');
		}
	}

	// Refuse to deploy anything that did not verify. The verdict is the
	// transcript's record of why: a stranger's archive, a byte changed, a file
	// beside the signed set, a node with no key. Nothing in staging is copied
	// anywhere before this has said `signed`.
	//
	// Staging holds archives as unpacked, never a live tree, so the check is
	// the fresh-archive one: a member on a path no manifest lists is refused.
	// On a node that requires the release log, `signed` also means the
	// release's statement is in the public log (`unlogged` otherwise).
	function upgrade_verify_staged($dir, $expected_root, $label) {
		$verdict = PackageSignature::verify($dir, null, array('fresh' => true));
		if ($verdict->signed() && $verdict->root !== $expected_root) {
			$verdict = new PackageVerdict(PackageSignature::UNREADABLE,
				'the manifest describes ' . $verdict->root . ', not ' . ($expected_root === '' ? 'a site root' : $expected_root),
				$verdict->root, $verdict->key);
		}
		if (!$verdict->signed()) {
			upgrade_abort('Upgrade refused: the ' . $label . ' did not verify',
				'verdict: ' . htmlspecialchars($verdict->line()) . '<br>'
				. 'Nothing has been deployed. The archive came from the configured upgrade source; '
				. ($verdict->verdict === PackageSignature::UNLOGGED
					? 'it is signed with our release key, but this machine installs only releases written to the public log, and this one is not shown to be.'
					: 'if that is the right place, the archive there is not one our release key signed.'));
		}
		// Keys the release's chain proved, written by root (the verifier only reads).
		// The log keys now; the trusted set once the deployed code has passed its
		// deploy tier (upgrade_persist_trust()), so a deploy that rolls back is
		// not left under a set that retired the key its code is signed by
		// (specs/release_key_rotation.md R1). method_exists: on a self-update's
		// re-run this file runs against the site's old includes/.
		// The key the core archive verified with: its listing is read under it
		// below, where a node that walked the chain to this release does not
		// hold it on disk yet (upgrade_persist_trust() writes it last).
		if ($expected_root === '' && $verdict->key) {
			$GLOBALS['UPGRADE_STAGED_KEY'] = $verdict->key;
		}
		if ($verdict->keys_proven && function_exists('posix_geteuid') && posix_geteuid() === 0) {
			$log_keys = $verdict->keys_proven;
			if (method_exists('PackageSignature', 'withoutTrust')) {
				$log_keys = PackageSignature::withoutTrust($verdict->keys_proven);
				// The core's statement sets the site's keys. A theme or plugin
				// verifies against the release that last built it, which can
				// be an earlier one, and its set must not stand in for the
				// core's.
				if ($expected_root === '' && PackageSignature::trustOf($verdict->keys_proven)) {
					$GLOBALS['UPGRADE_PENDING_TRUST'] = PackageSignature::trustOf($verdict->keys_proven);
				}
			}
			try {
				foreach (PackageSignature::persistProvenKeys($log_keys) as $line) {
					upgrade_echo('Key proven by the release log chain: ' . htmlspecialchars($line) . '<br>');
				}
			} catch (Throwable $e) {
				// The keys first, or nothing: they hold the next release to the
				// log, and a deploy whose keys were not kept lowers the bar it was
				// checked against. The agent refuses its own update the same way.
				upgrade_abort('Upgrade stopped: the release-log keys this release proved could not be recorded',
					htmlspecialchars($e->getMessage()) . '<br>Nothing has been deployed. Fix the key files and run the upgrade again.');
			}
		}
		upgrade_echo(htmlspecialchars($label) . ' verified: ' . (int)$verdict->files . ' files signed'
			. ($verdict->log ? ', logged at ' . htmlspecialchars($verdict->log['origin']) . ' index ' . (int)$verdict->log['index'] : '') . '<br>');
	}

	// Is the verified release older than the one this site runs? However new its
	// source said it was, it is refused then, unless $allowed: a person ran this
	// with --force-upgrade --confirm-downgrade. Both versions are read from
	// VERSION files, the signed one in staging and the live tree's. An equal one
	// is a reinstall; after a rollback the live VERSION is the earlier release's
	// again, so the same release can be taken again.
	function upgrade_refuse_older_core($stage_directory, $live_directory, $allowed) {
		$staged = upgrade_read_version($stage_directory . '/VERSION');
		$live = upgrade_read_version($live_directory . '/VERSION');
		if ($staged === null) {
			upgrade_abort('Upgrade refused: the release names no version', 'Its VERSION could not be read. Nothing has been deployed.');
		}
		if ($live === null) {
			upgrade_echo('⚠ The VERSION of this site could not be read, so the release was not compared with it<br>');
			return;
		}
		if (version_compare($staged, $live, '<') && !$allowed) {
			upgrade_abort('Upgrade refused: the release is older than the one running',
				'The upgrade source gave release ' . $staged . ' and this site runs ' . $live . '. Nothing has been deployed. '
				. 'To go back on purpose, run utils/upgrade.php --force-upgrade --confirm-downgrade as root.');
		}
	}

	// The whole staged tree, as the last thing before it goes live: the core
	// exactly as its signed listing says, and in theme/ and plugins/ only what
	// this run put there. $taken: the packages it downloaded, 'theme'|'plugin'
	// => names, each verified again here. $kept: what it copied from the live
	// site (copyPreservedToStaging()'s 'kept'), which need not be ours.
	function upgrade_verify_whole_stage($stage_location, array $taken, array $kept) {
		$root = rtrim($stage_location, '/');
		$wrong = array();
		$core = PackageSignature::verify($root, null, array('fresh' => true, 'name' => '',
			'skip' => array_values(PackageSignature::TREE_PACKAGE_DIRS)));
		if (!$core->signed() || $core->root !== '') {
			$wrong[] = 'the core: ' . $core->line();
		}
		$own = 0;
		foreach (PackageSignature::TREE_PACKAGE_DIRS as $type => $rel) {
			foreach (PackageSignature::packageEntries($root . '/' . $rel) as $entry => $name) {
				$path = $rel . '/' . $entry;
				if (in_array(substr($path, strlen('public_html/')), $kept, true)) {
					$own++;
					continue;
				}
				if ((string)$entry !== $name || !in_array($name, $taken[$type], true) || is_link($root . '/' . $path)) {
					$wrong[] = $path . ' was not put there by this upgrade';
					continue;
				}
				$verdict = PackageSignature::verify($root . '/' . $path, null, array('fresh' => true));
				if (!$verdict->signed() || $verdict->root !== $path) {
					$wrong[] = $path . ': ' . $verdict->line();
				}
			}
		}
		if ($wrong) {
			upgrade_abort('Upgrade refused: the staged release is not what this upgrade put together',
				htmlspecialchars(implode('; ', array_slice($wrong, 0, 10))) . '. Nothing has been deployed.');
		}
		upgrade_echo('✓ The staged release is as it was signed' . ($own ? ', with ' . $own . ' folder(s) of this site\'s own' : '') . '<br>');
	}

	// The release of the core that waits in staging, while the themes and plugins
	// download. Its VERSION file is aside then ($staged_version_aside), so it is
	// read there: staging has none, and a core of no known release fits nothing.
	function upgrade_staged_core_version($staged_version_aside) {
		$version = is_file($staged_version_aside) ? trim((string)@file_get_contents($staged_version_aside)) : '';
		if ($version === '') {
			upgrade_abort('Upgrade stopped: the release of the downloaded core could not be read',
				'There is no version in ' . htmlspecialchars($staged_version_aside)
				. ', so the themes and plugins cannot be checked against it. Nothing has been deployed. Start the upgrade again.');
		}
		return $version;
	}

	// A theme or plugin of a newer release than the staged core: the source
	// published while this run was downloading, and the two were not built to
	// run together. Ask after upgrade_verify_staged(), which proves the
	// statement this reads. An older one goes on. On a self-update's re-run
	// this file runs against the site's old includes/, which may not have the
	// method.
	function upgrade_refuse_newer_than_core($dir, $core_version, $label) {
		if (!method_exists('ReleaseProvenance', 'newerThan')) {
			return;
		}
		$newer = ReleaseProvenance::newerThan($dir, $core_version);
		if ($newer === null) {
			return;
		}
		upgrade_abort('Upgrade stopped: a newer release was published',
			'The upgrade source published release ' . htmlspecialchars($newer) . ' while this upgrade was downloading (the '
			. htmlspecialchars($label) . ' is from it, the downloaded core is ' . htmlspecialchars($core_version)
			. '). Nothing has been deployed. Start the upgrade again.');
	}

	// The one copy of a theme or plugin that the staged core's own statement
	// holds, by its hash. Another copy under the name ends the upgrade: the
	// source is part way through a publish, or serves an earlier copy, signed
	// and with whatever was closed in it since. One the release does not hold
	// is left out, with the reason returned. Ask after upgrade_verify_staged().
	// On a self-update's re-run the site's old includes/ may not have the method.
	function upgrade_refuse_other_copy($dir, $type, $stage_directory, $label) {
		if (!method_exists('ReleaseProvenance', 'standing')) {
			return '';
		}
		$standing = ReleaseProvenance::standing($dir, $type, $stage_directory);
		if ($standing === 'other') {
			upgrade_abort('Upgrade stopped: a package of another release',
				'The ' . htmlspecialchars($label) . ' the upgrade source gave is not the copy that the downloaded release holds. '
				. 'The source may be part way through publishing. Nothing has been deployed. Start the upgrade again in a few minutes.');
		}
		if ($standing === 'unreadable') {
			upgrade_abort('Upgrade stopped: the release could not be read',
				'The downloaded release does not say which themes and plugins it holds. Nothing has been deployed.');
		}
		return $standing === 'unnamed' ? ReleaseProvenance::notInRelease($dir, $type, $stage_directory) : '';
	}

	// The staged core archive's signed listing, read under the key it verified
	// with (upgrade_verify_staged()). The node's key file is not enough: a
	// node that walked the key chain to this release holds the key that signs
	// it only once upgrade_persist_trust() has run, after the deploy, and read
	// that way the listing is none and no file the release dropped is removed.
	function upgrade_staged_listing($stage_location) {
		$key = $GLOBALS['UPGRADE_STAGED_KEY'] ?? null;
		if (!$key) {
			return PackageSignature::trustedListing($stage_location);
		}
		$keys_file = tempnam(sys_get_temp_dir(), 'upgrade-staged-key-');
		if ($keys_file === false || file_put_contents($keys_file, $key . "\n") === false) {
			return PackageSignature::trustedListing($stage_location);
		}
		$listing = PackageSignature::trustedListing($stage_location, $keys_file);
		@unlink($keys_file);
		return $listing;
	}

	// The files under maintenance_scripts/install_tools/release_keys/ that
	// $listing (the new release's) does not name, site-root-relative.
	function upgrade_unlisted_release_keys($full_site_dir, array $listing) {
		$rel_dir = 'maintenance_scripts/install_tools/release_keys';
		$dir = rtrim($full_site_dir, '/') . '/' . $rel_dir;
		if (!is_dir($dir) || is_link($dir)) {
			return array();
		}
		$unlisted = array();
		$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
		foreach ($walk as $file) {
			if ($file->isLink() || !$file->isFile()) {
				continue;
			}
			$rel = $rel_dir . '/' . substr($file->getPathname(), strlen($dir) + 1);
			if (!isset($listing[$rel])) {
				$unlisted[] = $rel;
			}
		}
		sort($unlisted);
		return $unlisted;
	}

	// The trusted set the verified release leaves (upgrade_verify_staged()),
	// written once its code is deployed and has passed its deploy tier. A
	// failure here leaves the code in place, and root's next verify of the
	// live tree writes the same set: the code check each housekeeping tick on
	// a host that refuses unsigned code, else the plugin installers' run, at
	// least daily (utils/verify_package.php).
	function upgrade_persist_trust() {
		$trust = $GLOBALS['UPGRADE_PENDING_TRUST'] ?? null;
		if (!$trust || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
			return;
		}
		try {
			foreach (PackageSignature::persistProvenKeys($trust) as $line) {
				upgrade_echo('Release keys this release sets: ' . htmlspecialchars($line) . '<br>');
			}
		} catch (Throwable $e) {
			upgrade_echo('⚠ The release keys this release sets could not be recorded (' . htmlspecialchars($e->getMessage())
				. '); the next verify of the live tree records them<br>');
		}
	}

	// Permissions for the deployed tree come from fix_permissions.sh and from
	// nowhere else. It is the one place that knows the two sets apart — the
	// code the PHP pool executes, which belongs to the tree owner and is
	// read-only to the pool, and the data the pool writes
	// (specs/read_only_tree.md). There is no chmod fallback: a blanket 770
	// over the live tree would hand the pool write access to every file it
	// runs, which is the state this release exists to end. If the script is
	// missing or fails, the deploy says so and rolls back. It changes only
	// entries whose owner or mode is wrong, so a second pass costs a walk.
	function upgrade_fix_permissions($full_site_dir, $site_template, $root_prefix, $verbose) {
		$fix_permissions_script = $full_site_dir . '/maintenance_scripts/install_tools/fix_permissions.sh';
		if (!file_exists($fix_permissions_script)) {
			upgrade_permissions_failed($site_template, $verbose,
				'fix_permissions.sh is not present at ' . htmlspecialchars($fix_permissions_script));
		}
		if ($verbose) echo 'Setting permissions using fix_permissions.sh --production<br>';
		$perm_output = array(); $perm_exit = 0;
		exec($root_prefix . escapeshellarg($fix_permissions_script) . " " . escapeshellarg($site_template) . " --production 2>&1", $perm_output, $perm_exit);
		if ($perm_exit !== 0) {
			upgrade_permissions_failed($site_template, $verbose,
				'fix_permissions.sh did not complete: '
				. htmlspecialchars(implode(' ', array_slice($perm_output, -2))));
		}
	}

	// A tree that cannot be given its ownership and modes does not get to run.
	// The old fallback here was `chmod -R 770` over the live directory, which
	// made every file the PHP pool executes writable by the PHP pool — the exact
	// state specs/read_only_tree.md exists to end, reached by the one path
	// nobody watches, a failure. So the deploy rolls back to the tree that was
	// serving a moment ago, which is at least a tree whose permissions are known.
	function upgrade_permissions_failed($site_template, $verbose, $detail) {
		apply_result_rolled_back('permissions', false);
		echo '<strong>Permissions could not be set on the deployed tree.</strong><br>';
		echo $detail . '<br>';
		echo 'Rolling back — a tree whose ownership is unknown is not left serving.<br>';
		$rollback = DeploymentHelper::performRollback($site_template, true, $verbose);
		if ($rollback['success']) {
			echo "✓ Rollback completed successfully<br>";
			if ($rollback['failed_dir']) {
				echo "  Failed deployment preserved at: " . $rollback['failed_dir'] . "<br>";
			}
		} else {
			echo "✗ Rollback FAILED: " . htmlspecialchars($rollback['error']) . "<br>";
		}
		exit(1);
	}

	// One upgrade at a time. Staging (SITE/upgrades/) is shared state: a second
	// run's staging-clear wipes the first run's extraction mid-flight, and whichever
	// run swaps first deploys a broken tree. flock is kernel-held, so a killed run
	// can never wedge the next one.
	//
	// Root's lock is in root's own folder for the site, /var/lib/joinery/sites/SITE,
	// which the converger makes (RootState; a root run makes it where it is missing).
	// uploads/ is the web user's: whoever owns a folder can put a link under a name
	// in it, and root would open, or make, whatever the link names. A run that is
	// not root keeps its lock in uploads/.
	function upgrade_lock_path($site_dir, $as_root, $states = '/var/lib/joinery/sites') {
		$site_dir = rtrim($site_dir, '/');
		return $as_root ? $states . '/' . basename($site_dir) . '/upgrade.lock' : $site_dir . '/uploads/.upgrade.lock';
	}

	// Take the lock: the handles to keep for the life of the process, or a string
	// saying why not; 'held:' and the lock's path when another run has it.
	//
	// Each kind of run minds the other's lock. Root also holds the one in uploads/
	// where that is a plain file, which is also what a converger and an agent of an
	// earlier release look at; it is only opened for reading, never made and never
	// changed. A run that is not root cannot open root's, and asks the kernel's
	// list of locks whether it is held. Each looks for the other's once it holds
	// its own: whichever began first, one of the two then finds the other.
	//
	// Opened close-on-exec (mode e): the lock is this process's alone. A root
	// run's steps that go on as the web user would otherwise inherit the
	// descriptor, and with it the power to let go of root's hold.
	function acquire_upgrade_lock($site_dir, $as_root, $states = '/var/lib/joinery/sites') {
		$lock_path = upgrade_lock_path($site_dir, $as_root, $states);
		$in_uploads = upgrade_lock_path($site_dir, false);
		clearstatcache();
		if ($as_root) {
			$umask = umask(022);
			if (!is_dir(dirname($lock_path))) {
				@mkdir(dirname($lock_path), 0755, true);
			}
			umask(077);
			$handle = @fopen($lock_path, 'ce');
			umask($umask);
		} else {
			if ((file_exists($lock_path) || is_link($lock_path)) && (is_link($lock_path) || !is_file($lock_path))) {
				return $lock_path . ' is not a plain file';
			}
			$handle = @fopen($lock_path, 'ce');
		}
		if ($handle === false) {
			return $lock_path . ' could not be opened: ' . (error_get_last()['message'] ?? 'no reason given');
		}
		$handles = array($handle);
		if (!upgrade_lock_try($handle)) {
			release_upgrade_lock($handles);
			return 'held:' . $lock_path;
		}
		$other = $as_root ? $in_uploads : upgrade_lock_path($site_dir, true, $states);
		if ($as_root && ($handle = upgrade_lock_open_found($other)) !== null) {
			$handles[] = $handle;
		}
		if ($as_root ? ($handle !== null && !upgrade_lock_try($handle)) : upgrade_lock_listed($other)) {
			release_upgrade_lock($handles);
			return 'held:' . $other;
		}
		return $handles;
	}

	// Five tries within a second: a converger's tick asks whether an upgrade is
	// running by taking the lock for an instant.
	function upgrade_lock_try($handle) {
		for ($try = 1; !flock($handle, LOCK_EX | LOCK_NB); $try++) {
			if ($try >= 5) {
				return false;
			}
			usleep(200000);
		}
		return true;
	}

	function release_upgrade_lock($handles) {
		foreach ((array)$handles as $handle) {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	// The lock file at $path, opened as it is found: only a plain file, and the
	// same one that was looked at (mode n: a pipe put there meanwhile does not
	// hold the run up). Null for anything else.
	function upgrade_lock_open_found($path) {
		$seen = @lstat($path);
		if (!$seen || ($seen['mode'] & 0170000) !== 0100000 || !($handle = @fopen($path, 'rne'))) {
			return null;
		}
		$opened = fstat($handle);
		if ($opened && $opened['dev'] === $seen['dev'] && $opened['ino'] === $seen['ino']) {
			return $handle;
		}
		fclose($handle);
		return null;
	}

	// Does the kernel list a lock held on the file at $path? For a file this
	// process may not open. A list that cannot be read is no answer: false.
	function upgrade_lock_listed($path) {
		$file = @stat($path);
		$locks = $file ? (string)@file_get_contents('/proc/locks') : '';
		if ($locks === '') {
			return false;
		}
		// Linux packs a device's two numbers into st_dev this way (makedev(3)).
		$dev = $file['dev'];
		$major = (($dev >> 8) & 0xfff) | (($dev >> 32) & ~0xfff);
		$minor = ($dev & 0xff) | (($dev >> 12) & 0xffffff00);
		// "1: FLOCK  ADVISORY  WRITE 4242 fd:01:1234567 0 EOF"; a "->" line waits for one.
		return preg_match('/^\d+: (?!->).* ' . sprintf('%02x:%02x:%d', $major, $minor, $file['ino']) . ' /m', $locks) === 1;
	}

	// The deploy root holds the staging, the downloaded archives, the previous
	// code and a failed deployment's code. A container's deploy volume
	// (SITE/deploy) where there is one: it is outside the site's disk allowance,
	// so a site at its limit can still be upgraded, and none of it lands on the
	// container's capped writable layer (specs/multi_tenant_docker_hosts.md WP4
	// S11, S12). The site directory otherwise. Never uploads/: that is data, and
	// may be another filesystem than the code, where swapping the staged tree in
	// would copy every file instead of renaming it (specs/one_data_root.md D6).
	// The same rule as DeploymentHelper::deployRoot(), inline because this file
	// updates itself ahead of that class.
	$deploy_root = (is_dir($full_site_dir.'/deploy') && is_writable($full_site_dir.'/deploy'))
		? $full_site_dir.'/deploy' : $full_site_dir;
	$stage_location = $deploy_root.'/upgrades/';
	$archive_location = $deploy_root.'/upgrade_archives/';
	$live_directory = $full_site_dir. '/public_html';
	$backup_directory = $deploy_root. '/public_html_last';
	$stage_directory = $stage_location. 'public_html';

	//IF WE ARE ACTING AS A SERVER, AND SOMEONE REQUESTS THE INFO FOR UPGRADING
	//
	// method_exists, not a bare call: this file self-updates AHEAD of the rest
	// of the release (see SELF-UPDATE CHECK below), so on the re-run it is a new
	// upgrade.php executing against the site's OLD includes/. Any helper method
	// added in the same release as a call to it is therefore absent on that pass.
	// An unguarded call fatals here — before the block that would deliver the new
	// helper — and every retry fatals the same way, leaving hand-copying the file
	// as the only recovery. Defaulting to "not a server" is the safe read: the
	// worst case is one pass declining to serve upgrade metadata.
	$is_upgrade_server = method_exists('DeploymentHelper', 'isUpgradeServer')
		? DeploymentHelper::isUpgradeServer()
		: false;

	// The public key(s) a node verifies our releases against, one base64 line
	// each (specs/package_signing.md WP1). A publishing box answers with its
	// own key; any site also answers with the keys it verifies against, so a
	// site that republishes what it received serves the key that signed it.
	// Public keys, so no session is asked for; a fresh install fetches this
	// once over TLS when its tree ships no agent bundle to read the key from.
	if (!$is_cli && isset($_GET['serve-verify-key']) && $_GET['serve-verify-key'] && class_exists('PackageSignature')) {
		$verify_key_lines = array();
		// The origin (the site whose publishes sign its own tree) serves the
		// release keys its repository lists now (release_keys/release/),
		// never its own key file, which no verdict replaces there and so
		// still holds a retired key after a rotation (specs/
		// release_key_rotation.md R8, F11). Every other site serves the set
		// it holds, which a verdict replaces (R1): a site that republishes
		// what it received keeps a signing key and a copy of release_keys/
		// too, but neither says what nodes trust (2026-11-05: getjoinery
		// served its own key and the retired one beside the current).
		$is_origin = is_file($full_site_dir . '/config/agent_signing_key') && class_exists('TreeManifestPublisher')
			&& TreeManifestPublisher::signsItsOwnTree($full_site_dir);
		if ($is_origin) {
			foreach (glob($full_site_dir . '/maintenance_scripts/install_tools/release_keys/release/*.pub') ?: array() as $listed_key) {
				$listed_raw = base64_decode(trim((string)@file_get_contents($listed_key)), true);
				if ($listed_raw !== false && strlen($listed_raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
					$verify_key_lines[] = base64_encode($listed_raw);
				}
			}
		} else {
			foreach (PackageSignature::readKeys($full_site_dir . '/config/release_verify_keys') as $verify_key) {
				$verify_key_lines[] = base64_encode($verify_key);
			}
		}
		$verify_key_lines = array_values(array_unique($verify_key_lines));
		header('Content-Type: text/plain; charset=utf-8');
		if ($verify_key_lines === array()) {
			http_response_code(404);
			echo "no release verification key on this site\n";
			exit;
		}
		http_response_code(200);
		echo implode("\n", $verify_key_lines) . "\n";
		exit;
	}

	if(isset($_GET['serve-upgrade']) && $_GET['serve-upgrade'] && $is_upgrade_server){
		require_once(PathHelper::getIncludePath('/data/upgrades_class.php'));
		$response = array();
		$response['system_version'] = $settings->get_setting('system_version');
		$major = new MultiUpgrade(array(), array('upgrade_id' => 'DESC'));
		$major->load();
		$upgrade =  $major->get(0);
		if (!$upgrade) {
			// A management node built from a release and never published from:
			// it has nothing to serve, and says so rather than failing.
			header("Content-Type: application/json");
			http_response_code(404);
			echo json_encode(array('error' => 'This site serves no releases; it takes its own from ' . (string)$settings->get_setting('upgrade_source'))) . PHP_EOL;
			exit;
		}
		$version = $upgrade->get('upg_major_version'). '.'. $upgrade->get('upg_minor_version'). '.'. $upgrade->get('upg_patch_version');
		$response['system_version'] = $version;
		$response['upgrade_name'] = $upgrade->get('upg_name');
		$response['release_date'] = $upgrade->get('upg_create_time');
		$response['release_notes'] = $upgrade->get('upg_release_notes');

		// Core archive location (upg_name now stores core filename)
		$response['core_location'] = LibraryFunctions::get_absolute_url('/static_files/' . $upgrade->get('upg_name'));

		// Required system themes/plugins — these must be downloaded even if
		// the target site doesn't have them installed yet
		$response['required_themes']  = get_system_required_extensions($live_directory . '/theme',   'theme');
		$response['required_plugins'] = get_system_required_extensions($live_directory . '/plugins', 'plugin');

		// Published archives manifest: every plugin/theme this source has published
		// as a tar.gz (i.e., manifest had included_in_publish=true at publish time).
		// Prod uses this list as the source of truth for which archives to download
		// — independent of prod's current state — so renames and additions flow
		// through cleanly. See specs/upgrade_pipeline_rename_gap.md.
		// publish_upgrade.php writes archives to {site_dir}/static_files/
		// (sibling of public_html, not under it).
		$static_files_dir = $full_site_dir . '/static_files';
		$response['published_plugins'] = get_published_archives($static_files_dir . '/plugins', 'plugins');
		$response['published_themes']  = get_published_archives($static_files_dir . '/themes',  'themes');

		header("Content-Type: application/json");
		http_response_code(200);

		$response = json_encode($response);
		echo $response . PHP_EOL;
		exit;
	}

	// The release notes of every release after one version, through another,
	// oldest first: what a site that republishes the release it received
	// summarizes into its own notes. Notes are already public (serve-upgrade
	// carries the newest), so no session is asked for. Without `after`, only
	// the `through` release's own notes.
	if (!$is_cli && isset($_GET['serve-release-notes']) && $_GET['serve-release-notes'] && $is_upgrade_server) {
		$parse_version = function ($v) {
			return preg_match('/^(\d+)\.(\d+)\.(\d+)$/', trim((string)$v), $m) ? array((int)$m[1], (int)$m[2], (int)$m[3]) : null;
		};
		$through = $parse_version($_GET['through'] ?? '');
		$after = isset($_GET['after']) && $_GET['after'] !== '' ? $parse_version($_GET['after']) : null;
		header('Content-Type: application/json');
		if ($through === null || (isset($_GET['after']) && $_GET['after'] !== '' && $after === null)) {
			http_response_code(400);
			echo json_encode(array('error' => 'through (and after, when given) must be versions like 1.2.3')) . PHP_EOL;
			exit;
		}
		$sql = 'SELECT upg_major_version, upg_minor_version, upg_patch_version, upg_release_notes, upg_create_time
			FROM upg_upgrades WHERE (upg_major_version, upg_minor_version, upg_patch_version) <= (?, ?, ?)';
		$args = $through;
		if ($after !== null) {
			$sql .= ' AND (upg_major_version, upg_minor_version, upg_patch_version) > (?, ?, ?)';
			$args = array_merge($args, $after);
		} else {
			$sql .= ' AND (upg_major_version, upg_minor_version, upg_patch_version) = (?, ?, ?)';
			$args = array_merge($args, $through);
		}
		$sql .= ' ORDER BY upg_major_version, upg_minor_version, upg_patch_version, upg_upgrade_id LIMIT 200';
		$q = DbConnector::get_instance()->get_db_link()->prepare($sql);
		$q->execute($args);
		$releases = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$releases[] = array(
				'version'       => $row['upg_major_version'] . '.' . $row['upg_minor_version'] . '.' . $row['upg_patch_version'],
				'release_date'  => $row['upg_create_time'],
				'release_notes' => (string)$row['upg_release_notes'],
			);
		}
		http_response_code(200);
		echo json_encode(array('releases' => $releases)) . PHP_EOL;
		exit;
	}

	// A site that serves no releases says so to the programs that ask, where a
	// browser is sent on to the Updates page.
	if (!$is_cli && !$is_upgrade_server && (!empty($_GET['serve-upgrade']) || !empty($_GET['serve-release-notes']))) {
		header('Content-Type: application/json');
		http_response_code(404);
		echo json_encode(array('error' => 'This site serves no releases.')) . PHP_EOL;
		exit;
	}

	//CHECK FOR EXISTENCE OF ALL NEEDED DIRECTORIES
	if(!file_exists($live_directory)){
		echo $live_directory. ' (live_directory) does not exist or is not readable by the current process.';
		exit;
	}

	$session = SessionControl::get_instance();
	if (!$is_cli) {
		// A browser upgrade is asked for, and watched, on the Updates page; the
		// code tree belongs to root, so the work is this script run by root
		// (specs/read_only_tree.md).
		$upgrade_request = (string)($_GET['request'] ?? '');
		header('Location: /admin/admin_updates' . ($upgrade_request !== '' ? '?request=' . urlencode($upgrade_request) : ''));
		exit;
	}

	if (!is_writable($live_directory)) {
		echo $live_directory . ' (live_directory) is not writable by the current process. Aborting upgrade.<br>';
		echo 'Owner: ' . posix_getpwuid(fileowner($live_directory))['name'] . '; permissions: ' . substr(sprintf('%o', fileperms($live_directory)), -3) . '<br>';
		exit;
	}

	$dbhelper = DbConnector::get_instance();
	$dblink = $dbhelper->get_db_link();

	// The root node authors the code it serves. Its `upgrade_source` records
	// where it was installed from, which is a site running an older copy of
	// this very tree — so an upgrade here would overwrite new work with the
	// last release made from it. Serving upgrades to others is untouched;
	// that branch ran far above, before this one.
	// DeploymentHelper, not MarketplaceClient: this file self-updates ahead of
	// the release, so on that pass it runs against the OLD core and a method
	// added to a core class in the same release does not exist yet. Only the
	// four deployment files travel together.
	if (DeploymentHelper::isOriginNode()) {
		upgrade_abort(
			'This deployment is the origin, so it has nothing to upgrade from',
			'It is named by the root_node setting as the site where this code is written. '
			. 'Its upgrade source (' . htmlspecialchars((string)$settings->get_setting('upgrade_source'))
			. ') runs an older copy of this tree, and applying it would replace new work with '
			. 'the last release published from here. Nothing has been changed.'
		);
	}

	//GET THE UPGRADE INFO
	$upgrade_source = $settings->get_setting('upgrade_source').'/utils/upgrade?serve-upgrade=1';
	$access_token = '';
	$curl = curl_init();
	curl_setopt_array($curl, array(
	  CURLOPT_URL => $upgrade_source,
	  CURLOPT_RETURNTRANSFER => true,
	  CURLOPT_ENCODING => '',
	  CURLOPT_MAXREDIRS => 10,
	  CURLOPT_TIMEOUT => 30, // 30 second timeout for info request
	  CURLOPT_CONNECTTIMEOUT => 10, // 10 second connection timeout
	  CURLOPT_FOLLOWLOCATION => true,
	  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
	  CURLOPT_CUSTOMREQUEST => 'GET',
	));
	$response = curl_exec($curl);
	$curl_error = curl_error($curl);
	$curl_errno = curl_errno($curl);

	// Validate cURL request succeeded
	$upgrade_server_error = null;
	$decode_response = null;

	if ($curl_errno !== 0) {
		if ($is_cli) {
			echo "ERROR: Unable to reach upgrade server: $curl_error\n";
			exit(1);
		}
		$upgrade_server_error = 'Unable to reach upgrade server. Error: ' . htmlspecialchars($curl_error) . ' — Server: ' . htmlspecialchars($upgrade_source);
	} else {
		// Validate JSON response
		$decode_response = json_decode($response, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			if ($is_cli) {
				echo "ERROR: Invalid JSON response from upgrade server: " . json_last_error_msg() . "\n";
				exit(1);
			}
			$upgrade_server_error = 'Upgrade server returned invalid data. JSON Error: ' . htmlspecialchars(json_last_error_msg());
			$decode_response = null;
		}
	}

	// Validate required fields in response
	$sourceFile = $decode_response['upgrade_location'] ?? null;

	// Only the command line gets here: a browser was sent to the Updates page above.
	if ($is_cli) {

		// This run has made no staging yet, so a refusal here leaves the other run's alone.
		$runs_as_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
		$upgrade_lock_path = upgrade_lock_path($full_site_dir, $runs_as_root);
		$upgrade_lock_handles = acquire_upgrade_lock($full_site_dir, $runs_as_root);
		if (is_string($upgrade_lock_handles) && strncmp($upgrade_lock_handles, 'held:', 5) === 0) {
			upgrade_abort('Another upgrade is already running',
				'A concurrent run holds the upgrade lock ' . htmlspecialchars(substr($upgrade_lock_handles, 5)) . '. Wait for it to finish, then retry.');
		}
		if (is_string($upgrade_lock_handles)) {
			upgrade_abort('The upgrade lock could not be taken', htmlspecialchars($upgrade_lock_handles));
		}
		// The install history's classes are loaded here, from the release
		// this run starts on. The deploy below swaps the tree under this
		// process, and a class first loaded after it is the new release's,
		// declared against the base classes this process already holds from
		// the old one: a fatal error no catch can stop (0.8.535 to 0.8.781).
		$GLOBALS['UPGRADE_RECORD'] = class_exists('ReleaseInstall');
		class_exists('ReleaseProvenance');

		// Abort if upgrade server connection failed
		if ($upgrade_server_error) {
			upgrade_abort('Could not reach the upgrade source', $upgrade_server_error);
		}

		if($decode_response['system_version']){
			// Parse versions for proper semantic comparison
			$current_version = $settings->get_setting('system_version');
			$server_version = $decode_response['system_version'];

			// Compare versions properly (handles semantic versioning)
			$version_compare = version_compare($current_version, $server_version);
			// A run that installs the version already running is a reinstall,
			// and its last line says so rather than reporting an upgrade.
			$GLOBALS['UPGRADE_SAME_VERSION'] = ($version_compare == 0);

			if($version_compare > 0 && !$force_upgrade){
				// Current version is HIGHER than server version - this is a downgrade attempt
				echo '<div style="border: 2px solid #dc3545; padding: 20px; margin: 20px 0; background-color: #f8d7da; color: #721c24;">';
				echo '<h3 style="margin-top: 0; color: #721c24;">⚠️ DOWNGRADE DETECTED</h3>';
				echo '<p><strong>You are attempting to downgrade your system:</strong></p>';
				echo '<ul>';
				echo '<li>Current version: <strong>' . htmlspecialchars($current_version) . '</strong></li>';
				echo '<li>Target version: <strong>' . htmlspecialchars($server_version) . '</strong></li>';
				echo '</ul>';
				echo '<p><strong>Downgrades can cause data loss, compatibility issues, and unexpected behavior.</strong></p>';
				echo '<p>If you need to downgrade, add <code>--force-upgrade</code> (CLI) or <code>?force-upgrade=1</code> (web) to your request.</p>';
				echo '</div>';
				exit;
			}
			else if($version_compare > 0 && $force_upgrade){
				// Downgrade with force flag - show warning and require confirmation
				$downgrade_confirmed = false;

				if($is_cli){
					// CLI: Check for --confirm-downgrade flag
					if(!$confirm_downgrade_cli){
						echo "⚠️  FORCED DOWNGRADE - CONFIRMATION REQUIRED\n\n";
						echo "You are forcing a downgrade:\n";
						echo "  Current version: " . $current_version . "\n";
						echo "  Target version:  " . $server_version . "\n\n";
						echo "WARNING: Downgrades can cause:\n";
						echo "  • Data loss or corruption\n";
						echo "  • Database schema conflicts\n";
						echo "  • Plugin/theme incompatibilities\n";
						echo "  • Loss of recent features and bug fixes\n\n";
						echo "To proceed with this downgrade, add --confirm-downgrade to your command:\n";
						echo "  php upgrade.php --force-upgrade --confirm-downgrade\n";
						exit(1);
					}
					else{
						$downgrade_confirmed = true;
					}
				}
				else{
					// Web: Check for confirm_downgrade POST field
					if(!isset($_POST['confirm_downgrade']) || $_POST['confirm_downgrade'] !== 'DOWNGRADE'){
						echo '<div style="border: 2px solid #dc3545; padding: 20px; margin: 20px 0; background-color: #f8d7da; color: #721c24;">';
						echo '<h3 style="margin-top: 0; color: #721c24;">⚠️ FORCED DOWNGRADE - CONFIRMATION REQUIRED</h3>';
						echo '<p><strong>You are forcing a downgrade:</strong></p>';
						echo '<ul>';
						echo '<li>Current version: <strong>' . htmlspecialchars($current_version) . '</strong></li>';
						echo '<li>Target version: <strong>' . htmlspecialchars($server_version) . '</strong></li>';
						echo '</ul>';
						echo '<p><strong style="color: #721c24;">WARNING: Downgrades can cause:</strong></p>';
						echo '<ul>';
						echo '<li>Data loss or corruption</li>';
						echo '<li>Database schema conflicts</li>';
						echo '<li>Plugin/theme incompatibilities</li>';
						echo '<li>Loss of recent features and bug fixes</li>';
						echo '</ul>';
						echo '<form method="POST" action="/utils/upgrade">';
						echo '<input type="hidden" name="confirm" value="1">';
						echo '<input type="hidden" name="force-upgrade" value="1">';
						echo '<p><strong>To proceed with this downgrade, type <code>DOWNGRADE</code> below:</strong></p>';
						echo '<input type="text" name="confirm_downgrade" style="padding: 10px; font-size: 16px; width: 300px;" placeholder="Type DOWNGRADE" required>';
						echo '<br><br>';
						echo '<button type="submit" style="background-color: #dc3545; color: white; padding: 10px 20px; font-size: 16px; border: none; cursor: pointer;">Proceed with Downgrade</button>';
						echo ' ';
						echo '<a href="/utils/upgrade" style="padding: 10px 20px; font-size: 16px; background-color: #6c757d; color: white; text-decoration: none; display: inline-block;">Cancel</a>';
						echo '</form>';
						echo '</div>';
						exit;
					}
					else{
						$downgrade_confirmed = true;
					}
				}

				if($downgrade_confirmed){
					// Confirmed downgrade
					if($is_cli){
						echo "⚠️  DOWNGRADE IN PROGRESS: " . $current_version . " → " . $server_version . "\n";
					}
					else{
						out_alert('warning', 'DOWNGRADE IN PROGRESS', htmlspecialchars($current_version) . ' → ' . htmlspecialchars($server_version));
					}
				}
			}
			else if($version_compare == 0){
				out_alert('info', 'SAME VERSION', 'Current version (' . htmlspecialchars($current_version) . ') is the same as server version.');
			}
			else{
				out_alert('success', 'UPGRADE', htmlspecialchars($current_version) . ' → ' . htmlspecialchars($server_version));
			}
		}
		else{
			if(!$settings->get_setting('upgrade_source')){
				echo 'Upgrade server not set.  Go to the settings and enter one.<br>';
				exit;
			}
			else{
				echo 'Unable to reach upgrade server: '.$upgrade_source.'<br>';
				exit;
			}
		}

		// Check disk space before download. The deploy root takes the
		// downloaded archives, a staged copy of the code and, on a rollback, a
		// copy of the failed code. Each is about the size of the live code tree,
		// so the need is measured from it, never less than 500MB (migrations and
		// logs need room too).
		$du_out = array();
		exec('du -sk ' . escapeshellarg($live_directory) . ' 2>/dev/null', $du_out);
		$live_bytes = (int)($du_out[0] ?? 0) * 1024;
		$space_bytes = 3 * $live_bytes;
		$min_required = max(500 * 1024 * 1024, $space_bytes);
		$free_space = disk_free_space($deploy_root);
		if ($free_space !== false && $free_space < $min_required) {
			$free_mb = round($free_space / 1024 / 1024);
			$need_mb = round($min_required / 1024 / 1024);
			echo '<div style="border: 2px solid #dc3545; padding: 15px; margin: 20px 0; background-color: #f8d7da; color: #721c24;">';
			echo "<strong>❌ Insufficient Disk Space:</strong> Only {$free_mb}MB available at " . htmlspecialchars($deploy_root) . ", need at least {$need_mb}MB.<br>";
			echo 'Free up disk space before upgrading.<br>';
			echo '</div>';
			exit(1);
		}

		// Download core + individual themes/plugins
		$sourceFile = $decode_response['core_location'] ?? null;

		if (!$sourceFile) {
			echo '<div style="border: 2px solid #dc3545; padding: 15px; margin: 20px 0; background-color: #f8d7da; color: #721c24;">';
			echo '<strong>❌ Invalid Response:</strong> Upgrade server did not provide a core_location.<br>';
			echo '</div>';
			exit(1);
		}

		// =====================================================
		// SELF-UPDATE RESUME DETECTION
		// =====================================================
		// The run a self-update re-execs (self_update_cli_rerun sets
		// JOINERY_UPGRADE_RERUN=1) takes the core archive its parent has just
		// downloaded and skips the download. Only that run, and only the
		// archive: like every run it makes its staging new, unpacks there and
		// checks what came out. Where the archive is gone, or the source now
		// names another, it downloads.
		$file_download_location = $archive_location . basename((string)$sourceFile);
		$resuming_after_self_update = getenv('JOINERY_UPGRADE_RERUN') === '1'
			&& is_file($file_download_location) && !is_link($file_download_location);
		if ($resuming_after_self_update) {
			out_alert('info', 'Resuming upgrade after self-update', 'Unpacking ' . htmlspecialchars(basename($file_download_location)) . ' again.');
		}

		// Determine which themes/plugins to download.
		//
		// Source-of-truth is the source's published-archives manifest
		// (published_themes / published_plugins in the ?serve-upgrade response)
		// — see specs/upgrade_pipeline_rename_gap.md. Each entry has its own URL,
		// so a rename or addition on the source side flows through cleanly.
		$source_published_themes  = $decode_response['published_themes']  ?? [];
		$source_published_plugins = $decode_response['published_plugins'] ?? [];

		// Download all locally-installed extensions that the source has published.
		// The receives_upgrades flag is NOT consulted here: preservation is
		// decided in copyPreservedToStaging() (DeploymentHelper::preserveReason),
		// where a live false — a local fork — keeps the live copy and the
		// downloaded one is discarded. Downloading it anyway is what lets Allow
		// upgrade take effect on the very next deploy.
		$source_published_theme_names  = array_column($source_published_themes,  'name');
		$source_published_plugin_names = array_column($source_published_plugins, 'name');
		// What this site has, and whose files are missing, comes with the rest.
		$theme_choice  = extensions_to_download($live_directory . '/theme',   'theme',  $source_published_theme_names);
		$plugin_choice = extensions_to_download($live_directory . '/plugins', 'plugin', $source_published_plugin_names);
		$themes_to_download  = $theme_choice['names'];
		$plugins_to_download = $plugin_choice['names'];
		// A site other sites upgrade from republishes only what is on its own
		// disk, so it takes every package its source publishes, installed here
		// or not. One it lacked would be missing from every release it serves,
		// and each site running it would keep its old copy against the new core.
		$taken_to_serve = array('theme' => array(), 'plugin' => array());
		if (method_exists('DeploymentHelper', 'servesReleases') && DeploymentHelper::servesReleases()) {
			$taken_to_serve['theme']  = array_values(array_diff($source_published_theme_names, $themes_to_download));
			$taken_to_serve['plugin'] = array_values(array_diff($source_published_plugin_names, $plugins_to_download));
			$themes_to_download  = array_merge($themes_to_download, $taken_to_serve['theme']);
			$plugins_to_download = array_merge($plugins_to_download, $taken_to_serve['plugin']);
		}
		// Map name → archive URL for the download loop.
		$theme_url_by_name  = array_column($source_published_themes,  'url', 'name');
		$plugin_url_by_name = array_column($source_published_plugins, 'url', 'name');

		// Get detailed info for status display.
		// Pass published names so will_upgrade reflects the package, not the live flag.
		$all_themes_info  = get_installed_extension_info($live_directory . '/theme',   'theme', $source_published_theme_names);
		$all_plugins_info = get_installed_extension_info($live_directory . '/plugins', 'plugin', $source_published_plugin_names);

		if (!$resuming_after_self_update) {

		out_step('Downloading Upgrade Components');

		// Display theme status
		if ($is_cli) {
			echo "\n=== INSTALLED THEMES ===\n";
		} else {
			upgrade_echo('<h4>Installed Themes</h4>');
		}
		output_component_status($all_themes_info, 'theme', $is_cli);

		// Display plugin status
		if ($is_cli) {
			echo "=== INSTALLED PLUGINS ===\n";
		} else {
			upgrade_echo('<h4>Installed Plugins</h4>');
		}
		output_component_status($all_plugins_info, 'plugin', $is_cli);

		// Summary
		$total_themes = count($all_themes_info);
		$themes_to_upgrade_count = count($themes_to_download) - count($taken_to_serve['theme']) - count($theme_choice['missing']);
		$total_plugins = count($all_plugins_info);
		$plugins_to_upgrade_count = count($plugins_to_download) - count($taken_to_serve['plugin']) - count($plugin_choice['missing']);

		if ($is_cli) {
			echo "Summary: {$themes_to_upgrade_count}/{$total_themes} themes and {$plugins_to_upgrade_count}/{$total_plugins} plugins will be upgraded\n\n";
		} else {
			upgrade_echo("<p><strong>Summary:</strong> {$themes_to_upgrade_count}/{$total_themes} themes and {$plugins_to_upgrade_count}/{$total_plugins} plugins will be upgraded</p>");
		}
		foreach (array('theme' => $theme_choice['missing'], 'plugin' => $plugin_choice['missing']) as $missing_type => $missing_names) {
			foreach ($missing_names as $missing_name) {
				upgrade_echo("Fetching $missing_type " . htmlspecialchars($missing_name) . ' again: this site has it and its files are missing<br>');
			}
		}

		upgrade_echo('Downloading core archive: ' . htmlspecialchars($sourceFile) . '<br>');
		flush();

		// The archive directory starts empty and newly made on every run that
		// downloads, as staging does below: nothing an earlier run, an earlier
		// release or an earlier owner of the directory left in it is there when
		// the download is opened. The purge after a deploy steps over links, so
		// one left under an archive's name would otherwise wait for that
		// release. A link in the directory's own place is removed, not followed.
		$archive_dir_why = upgrade_make_own_dir($archive_location);
		if ($archive_dir_why !== '') {
			upgrade_abort('File Error', htmlspecialchars($archive_dir_why));
		}

		// Download core archive. Mode x: a file already there fails the open. PHP
		// looks a link up before it opens, so x would make a missing file a link
		// names; the directory was made a moment ago, so there is none.
		$new_file = @fopen($file_download_location, 'x');
		if (!$new_file) {
			upgrade_abort('File Error', 'Cannot create download file at ' . htmlspecialchars($file_download_location)
				. (file_exists($file_download_location) || is_link($file_download_location)
					? ': a file of that name appeared in the archive directory this run had just made. Nothing of this upgrade puts one there; find out what did.' : ''));
		}

		$cd = curl_init();
		curl_setopt($cd, CURLOPT_URL, $sourceFile);
		curl_setopt($cd, CURLOPT_FILE, $new_file);
		curl_setopt($cd, CURLOPT_TIMEOUT, 300);
		curl_setopt($cd, CURLOPT_CONNECTTIMEOUT, 30);
		curl_setopt($cd, CURLOPT_FOLLOWLOCATION, true);
		$curl_success = curl_exec($cd);
		$curl_error = curl_error($cd);
		$curl_errno = curl_errno($cd);
		$status = curl_getinfo($cd);
		fclose($new_file);

		if ($curl_errno !== 0 || $status["http_code"] != 200) {
			@unlink($file_download_location);
			upgrade_abort('Core Download Failed', htmlspecialchars($curl_error ?: 'HTTP ' . $status['http_code']));
		}

		$core_size_mb = round(filesize($file_download_location) / 1024 / 1024, 2);
		upgrade_echo("✓ Core archive downloaded ({$core_size_mb} MB)<br>");

		} // end if (!$resuming_after_self_update)

		// STAGING, NEW FOR THIS RUN: nothing another run left is in it, and
		// nobody but this account can put anything there.
		if($verbose) upgrade_echo('Clearing staging area: '.$stage_location.'<br>');
		$stage_dir_why = upgrade_make_own_dir($stage_location);
		if ($stage_dir_why !== '') {
			upgrade_abort('Staging could not be prepared', htmlspecialchars($stage_dir_why) . '. Nothing has been deployed.');
		}
		upgrade_claim_staging($stage_location);
		if($verbose) upgrade_echo('Staging area cleared<br>');

		$unpack_why = DeploymentHelper::unpackArchive($file_download_location, $stage_location);
		if ($unpack_why !== '') {
			upgrade_abort('The release could not be unpacked',
				htmlspecialchars($file_download_location) . ': ' . htmlspecialchars($unpack_why) . '. Nothing has been deployed.');
		}
		if($verbose) upgrade_echo('Upgrade at '.$file_download_location. ' extracted to '.$stage_location.'<br>');

		// =====================================================
		// VERIFY THE CORE ARCHIVE
		// =====================================================
		// Before the self-update below copies a byte of it into live, and
		// before anything else reads it. Every file in staging is checked
		// against the signed listing; the theme and plugin archives are
		// verified one by one as they are extracted, further down.
		if (upgrade_verifier_ready($stage_directory)) {
			upgrade_ensure_verify_keys($full_site_dir, $live_directory);
			upgrade_proof_ready($stage_location, $stage_directory);
			upgrade_verify_staged($stage_location, '', 'core archive');
		} else {
			upgrade_abort('Upgrade refused: no verifier',
				'This node has no includes/PackageSignature.php and the staged release carries none, '
				. 'so the archive cannot be verified. Nothing has been deployed.');
		}

		// Prefer the VERSION file baked into the tarball over the server's JSON response.
		// If it exists, it's authoritative. The JSON response stays as back-compat for
		// tarballs published before VERSION was introduced.
		$staged_version_file = $stage_directory . '/VERSION';
		if (file_exists($staged_version_file)) {
			$staged_version = trim(file_get_contents($staged_version_file));
			if ($staged_version !== '' && preg_match('/^\d+\.\d+\.\d+$/', $staged_version)) {
				if (!empty($decode_response['system_version']) && $decode_response['system_version'] !== $staged_version) {
					if ($verbose) upgrade_echo("Version mismatch: server said " . htmlspecialchars($decode_response['system_version']) . ", tarball VERSION says " . htmlspecialchars($staged_version) . ". Trusting tarball.<br>");
				}
				$decode_response['system_version'] = $staged_version;
			}
		}

		// After the signature, before a byte of it is copied into live.
		upgrade_refuse_older_core($stage_directory, $live_directory, $force_upgrade && $confirm_downgrade_cli);

		// =====================================================
		// SELF-UPDATE CHECK
		// =====================================================
		// Compare key deployment files between staged and live versions.
		// If any differ, copy the new versions to live and request a re-run
		// so the new code executes from the start. It runs on the re-run too
		// (only the download is skipped there), where the files match and it
		// does nothing.
		$self_update_files = [
			'utils/upgrade.php',
			'utils/update_database.php',
			'includes/DatabaseUpdater.php',
			'includes/DeploymentHelper.php',
			'includes/PackageSignature.php',
		];

		$files_needing_update = [];
		foreach ($self_update_files as $rel_path) {
			$staged_file = $stage_directory . '/' . $rel_path;
			$live_file = $live_directory . '/' . $rel_path;

			if (file_exists($staged_file)) {
				if (!file_exists($live_file) || md5_file($staged_file) !== md5_file($live_file)) {
					$files_needing_update[] = $rel_path;
				}
			}
		}

		if (!empty($files_needing_update)) {
			out_step('Self-Update Required');
			echo 'The following deployment files have changed in the new version:<br>';
			foreach ($files_needing_update as $f) {
				echo '  &bull; ' . htmlspecialchars($f) . '<br>';
			}

			// Copy new versions over live files
			$copy_errors = [];
			// (A DeploymentHelper from before this undo existed has nothing to keep with.)
			if (method_exists('DeploymentHelper', 'keepSelfUpdateOriginals')) {
				$GLOBALS['SELF_UPDATE_ORIGINALS'] = DeploymentHelper::keepSelfUpdateOriginals(
					$live_directory, $upgrade_lock_path, $files_needing_update);
			}
			foreach ($files_needing_update as $rel_path) {
				$staged_file = $stage_directory . '/' . $rel_path;
				$live_file = $live_directory . '/' . $rel_path;

				$target_dir = dirname($live_file);
				if (!is_dir($target_dir)) {
					mkdir($target_dir, 0770, true);
				}

				if (copy($staged_file, $live_file)) {
					// Invalidate opcache for the updated file so the re-run loads fresh bytecode
					if (function_exists('opcache_invalidate')) {
						opcache_invalidate($live_file, true);
					}
				} else {
					$copy_errors[] = $rel_path;
				}
			}

			if (!empty($copy_errors)) {
				out_alert('warning', 'Failed to copy some files: ' . implode(', ', $copy_errors),
					'Continuing with current versions.');
				// Half-updated files under an unchanged release are the wedge itself.
				self_update_restore(true);
				// Don't abort — proceed with old code, which is better than failing entirely
			} else {
				// The re-run carries JOINERY_UPGRADE_RERUN=1, and with it unpacks
				// the archive this run downloaded.

				// Only the command line gets here (a browser was sent to the Updates
				// page above), and nobody is present to click Continue, so the run
				// re-execs itself.
				echo "\n";
				echo "════════════════════════════════════════════════════════════\n";
				echo "  SELF-UPDATE COMPLETE\n";
				echo "════════════════════════════════════════════════════════════\n";
				echo "\n";
				self_update_cli_rerun();

				exit(0);
			}
		} else {
			if ($verbose) {
				upgrade_echo('Self-update check: all deployment files are current.<br>');
			}
		}

		// From here staging stops being the core archive alone: the theme and
		// plugin archives go into it, then the live ones this deploy keeps. A
		// run killed before the deploy leaves it that way, and an upgrade.php
		// before 1.17 (the one the agent puts back after such a run) resumes
		// from any staging whose VERSION is the target, and refuses it on every
		// run, because the core archive's listing names none of those files. So
		// the staged VERSION waits beside staging until the deploy: a staging
		// that carries it is the verified core archive and nothing else,
		// whichever upgrade.php reads it next.
		$staged_version_path  = $stage_directory . '/VERSION';
		$staged_version_aside = rtrim($stage_location, '/') . '/VERSION.until-deploy';
		@unlink($staged_version_aside);
		if (file_exists($staged_version_path) && !rename($staged_version_path, $staged_version_aside)) {
			upgrade_abort('Staging could not be prepared',
				'The staged VERSION could not be set aside before the themes and plugins were added. Nothing has been deployed.');
		}

		// =====================================================
		// CHECK FOR REQUIRED THEMES/PLUGINS NOT YET INSTALLED
		// =====================================================
		// The upgrade server response may include required_themes — system themes
		// that must be present for core code to function (e.g., joinery-system).
		// Download these even if they aren't currently installed on this site.
		$required_themes = $decode_response['required_themes'] ?? [];
		foreach ($required_themes as $req_theme) {
			if (!in_array($req_theme, $themes_to_download)) {
				$theme_dir_check = $live_directory . '/theme/' . $req_theme;
				if (!is_dir($theme_dir_check)) {
					upgrade_echo("Adding required system theme: {$req_theme} (not currently installed)<br>");
				} else {
					if ($verbose) {
						upgrade_echo("Adding required system theme: {$req_theme} (ensuring latest version)<br>");
					}
				}
				$themes_to_download[] = $req_theme;
			}
		}

		$required_plugins = $decode_response['required_plugins'] ?? [];
		foreach ($required_plugins as $req_plugin) {
			if (!in_array($req_plugin, $plugins_to_download)) {
				$plugin_dir_check = $live_directory . '/plugins/' . $req_plugin;
				if (!is_dir($plugin_dir_check)) {
					upgrade_echo("Adding required system plugin: {$req_plugin} (not currently installed)<br>");
				} else {
					if ($verbose) {
						upgrade_echo("Adding required system plugin: {$req_plugin} (ensuring latest version)<br>");
					}
				}
				$plugins_to_download[] = $req_plugin;
			}
		}

		// A feature that moved out of core into a plugin (PluginAddressMoves::ADOPT)
		// needs the plugin's files on a site that uses it: the post-swap sync
		// switches the plugin on, and it runs as the site's user, who cannot
		// write the plugins directory. Fetch it here, as root, with the rest.
		// The map is read from the release being installed: a site on a
		// release older than the map's has a live copy without it (review B1).
		// The staged file is verified; it is read in a process of its own,
		// since the live class of that name may already be loaded.
		$adopt_map = array();
		$adopt_file = $stage_directory . '/includes/PluginAddressMoves.php';
		if (is_file($adopt_file)) {
			$adopt_json = shell_exec('/usr/bin/php -r '
				. escapeshellarg('require $argv[1]; echo json_encode(defined("PluginAddressMoves::ADOPT") ? PluginAddressMoves::ADOPT : array());')
				. ' ' . escapeshellarg($adopt_file) . ' 2>/dev/null');
			$adopt_map = is_string($adopt_json) ? (json_decode($adopt_json, true) ?: array()) : array();
		}
		if (!$adopt_map && class_exists('PluginAddressMoves') && defined('PluginAddressMoves::ADOPT')) {
			$adopt_map = PluginAddressMoves::ADOPT;
		}
		if ($adopt_map) {
			foreach ($adopt_map as $adopt_plugin => $adopt_rule) {
				if (in_array($adopt_plugin, $plugins_to_download, true)
					|| !in_array($adopt_plugin, $source_published_plugin_names, true)
					|| is_dir($live_directory . '/plugins/' . $adopt_plugin)) {
					continue;
				}
				$adopt_table = (string)$adopt_rule[0];
				try {
					$adopt_db = DbConnector::get_instance()->get_db_link();
					$adopt_has = $adopt_db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?');
					$adopt_has->execute(array($adopt_table));
					$adopt_used = $adopt_has->fetchColumn()
						&& $adopt_db->query('SELECT 1 FROM ' . $adopt_table . ' LIMIT 1')->fetchColumn()
						&& $settings->get_setting((string)$adopt_rule[1], true, true);
				} catch (Throwable $e) {
					$adopt_used = false;
				}
				if ($adopt_used) {
					upgrade_echo("Adding plugin {$adopt_plugin}: this site uses it (" . htmlspecialchars($adopt_table) . " has rows) and does not have it<br>");
					$plugins_to_download[] = $adopt_plugin;
				}
			}
		}

		// =====================================================
		// DOWNLOAD INDIVIDUAL THEMES AND PLUGINS (new method only)
		// =====================================================
		$taken = array('theme' => array(), 'plugin' => array());
		if (!empty($themes_to_download) || !empty($plugins_to_download)) {
			out_step('Downloading Individual Themes and Plugins');

			foreach ($taken_to_serve as $kind => $names) {
				if ($names) {
					upgrade_echo('This site serves releases, so it also takes the ' . count($names) . ' published ' . $kind
						. '(s) it does not have: ' . htmlspecialchars(implode(', ', $names)) . '<br>');
				}
			}

			$skipped_items = [];
			$core_version = upgrade_staged_core_version($staged_version_aside);
			$taken['theme']  = download_extension_set($themes_to_download,  $theme_url_by_name,  'theme',  'theme',   $stage_directory, $core_version, $skipped_items);
			$taken['plugin'] = download_extension_set($plugins_to_download, $plugin_url_by_name, 'plugin', 'plugins', $stage_directory, $core_version, $skipped_items);
			$downloaded_count = count($taken['theme']) + count($taken['plugin']);

			upgrade_echo("✓ Downloaded {$downloaded_count} theme/plugin archives<br>");

			if (!empty($skipped_items)) {
				$body = '(not available from upgrade server)<br><ul style="margin-bottom: 0;">';
				foreach ($skipped_items as $item) {
					$body .= '<li>' . htmlspecialchars($item) . '</li>';
				}
				$body .= '</ul><br><small>These items were not updated. If they are deprecated, consider removing them.</small>';
				out_alert('warning', count($skipped_items) . ' item(s) skipped', $body);
			}
		}

		// ============================================
		// PRE-DEPLOYMENT VALIDATION
		// ============================================
		out_step('Pre-deployment Validation');

		// Each check below announces itself before it runs and reports on the same
		// line when it finishes. The validators themselves say nothing - that way a
		// run that dies part way still names the stage it died in, and no result is
		// printed twice by both the check and its caller.
		upgrade_echo('Tarball structure... ');
		$result = DeploymentHelper::validateTarballStructure($stage_directory);
		if (!$result['success']) {
			$detail = 'The upgrade package does not have the expected structure (likely corrupted download or wrong file):<br>'
				. '<ul>' . implode('', array_map(function($e){ return '<li>' . htmlspecialchars($e) . '</li>'; }, $result['errors'])) . '</ul>';
			upgrade_abort('Tarball Validation Failed', $detail);
		}
		upgrade_echo("✓<br>");
		if (!empty($result['warnings'])) {
			$body = implode('<br>', array_map(function($w){ return '• ' . htmlspecialchars($w); }, $result['warnings']));
			out_alert('warning', 'Warnings', $body);
		}

		// Check that active theme is available
		$active_theme = $settings->get_setting('theme_template');
		if ($active_theme) {
			$staged_theme_path = $stage_directory . '/theme/' . $active_theme;
			$live_theme_path = $live_directory . '/theme/' . $active_theme;

			if (!is_dir($staged_theme_path)) {
				// Theme not in staging: the deploy keeps a live theme the release
				// does not carry (DeploymentHelper::copyPreservedToStaging), and
				// this check asks the same rule, so the two cannot disagree.
				$theme_will_be_preserved = false;
				$preservation_reason = '';

				if (is_dir($live_theme_path)) {
					$preservation_reason = DeploymentHelper::preserveReason($live_theme_path, $staged_theme_path, 'theme.json');
					$theme_will_be_preserved = ($preservation_reason !== '');
				}

				if ($theme_will_be_preserved) {
					out_alert('warning', "Active theme '$active_theme' is not in the upgrade package",
						'However, it will be preserved: ' . $preservation_reason . '.');
				} else {
					$detail = "The currently active theme '<strong>" . htmlspecialchars($active_theme) . "</strong>' is not included in this upgrade package. "
						. "If the upgrade proceeds, your site would lose its theme.<br><br>"
						. "It is not in the upgrade package and not on this site either. "
						. (in_array($active_theme, $source_published_theme_names, true)
							? (in_array($active_theme, $themes_to_download, true)
								? "The upgrade source has it, and downloading it failed. To fix: run the upgrade again, or switch to a theme this site has."
								: "The upgrade source has it, but upgrades leave this theme alone on this site. To fix: put its files back by hand, or switch to a theme this site has.")
							: "The upgrade source does not have it. To fix: publish it there, or switch to a theme this site has.");
					upgrade_abort('UPGRADE BLOCKED: Active Theme Missing', $detail);
				}
			} else {
				upgrade_echo("Active theme '" . htmlspecialchars($active_theme) . "'... ✓<br>");
			}
		}

		// Validate PHP syntax
		upgrade_echo('PHP syntax... ');
		$result = DeploymentHelper::validatePHPSyntax($stage_directory);
		if (!$result['success']) {
			$lines = [];
			foreach ($result['errors'] as $error) {
				$lines[] = '• ' . htmlspecialchars($error['file']) . ' (line ' . $error['line'] . '): ' . htmlspecialchars($error['message']);
			}
			upgrade_abort('PHP Syntax Validation FAILED (' . $result['files_checked'] . ' files checked, ' . count($result['errors']) . ' errors)', implode('<br>', $lines));
		} else {
			upgrade_echo("✓ {$result['files_checked']} files<br>");
		}

		// Test bootstrap
		upgrade_echo('Application bootstrap... ');
		$result = DeploymentHelper::testBootstrap($stage_directory);
		if (!$result['success']) {
			upgrade_abort('Bootstrap Test FAILED', htmlspecialchars($result['error']));
		} else {
			upgrade_echo("✓ " . implode(', ', $result['components_loaded']) . "<br>");
		}

		out_step('Preserving Themes/Plugins');

		// Copy preserved-on-deploy themes/plugins from live into staging BEFORE the mv
		// This ensures preserved extensions are carried into staging before the swap
		// - Themes/plugins not in staging (uploaded directly) are copied
		// - Local forks (LIVE manifest receives_upgrades=false) are copied, whatever the archive says
		// - Themes/plugins the archive publishes as preserved (incoming receives_upgrades=false) are copied
		// - Everything else is left alone (will be updated from staging)
		// See DeploymentHelper::preserveReason().
		$kept_in_staging = array();
		$result = DeploymentHelper::copyPreservedToStaging($live_directory, $stage_directory, $verbose);
		if ($result['success']) {
			echo "✓ Themes: {$result['themes_copied']} preserved, {$result['themes_skipped']} will update from staging<br>";
			echo "✓ Plugins: {$result['plugins_copied']} preserved, {$result['plugins_skipped']} will update from staging<br>";
			$compat_kept = (array)($result['plugins_kept'] ?? array());
			$kept_in_staging = (array)($result['kept'] ?? array());
			// A plugin kept as it was from before releases were logged carries no
			// release statement, so on a node that installs only logged releases
			// the converger will not run its host installer (release_transparency
			// D6). Said here, where a person reads it, not only in the
			// converger's log.
			foreach (glob(rtrim($stage_directory, '/') . '/plugins/*/plugin.json') ?: array() as $staged_json) {
				$staged_plugin = dirname($staged_json);
				$staged_manifest = json_decode((string)@file_get_contents($staged_json), true);
				if (!is_array($staged_manifest) || empty($staged_manifest['host_installer'])) {
					continue;
				}
				$listing = (string)@file_get_contents($staged_plugin . '/' . PackageSignature::MANIFEST_NAME);
				if (PackageSignature::statementLines($listing) === array()) {
					upgrade_echo('⚠ ' . htmlspecialchars(basename($staged_plugin)) . ' carries no release statement; on a machine that installs '
						. 'only logged releases its host installer will not run until it takes an upgrade.<br>');
				}
			}
		} else {
			$lines = [];
			foreach ($result['errors'] as $error) {
				$lines[] = '• ' . htmlspecialchars($error);
			}
			$lines[] = '';
			$lines[] = 'Preserved themes/plugins could not be carried over. Deploying without them would cause data loss.';
			upgrade_abort('Theme/Plugin Preservation Failed', implode('<br>', $lines));
		}

		// The staged VERSION goes back for the deploy (set aside after the
		// self-update check).
		if (file_exists($staged_version_aside) && !rename($staged_version_aside, $staged_version_path)) {
			upgrade_abort('Deployment stopped',
				'The staged VERSION could not be put back, so the release would deploy without one. Nothing has been deployed.');
		}

		// ============================================
		// SCHEMA AHEAD OF THE CODE
		// ============================================
		// The new release's missing tables and columns, added while the old code
		// still serves (additive only: the old code never asks for what it does
		// not know about). Without this the new code served for the seconds
		// between the swap and the full update below with what it writes not yet
		// there. A failure costs only that head start: the full update adds the
		// same, as it always has.
		out_step('Adding the new tables and columns');
		$schema_ahead = DeploymentHelper::schemaAhead($stage_location, $full_site_dir);
		if (!$schema_ahead['ran'] || !$schema_ahead['ok']) {
			out_alert('warning', 'The new tables and columns were not all added ahead of the code',
				htmlspecialchars($schema_ahead['reason']) . '. The update after the swap adds them.<br>'
				. nl2br(htmlspecialchars(implode("\n", array_slice($schema_ahead['output'], -10)))));
		} else {
			upgrade_echo(empty($schema_ahead['changes'])
				? 'Nothing to add<br>'
				: nl2br(htmlspecialchars(implode("\n", $schema_ahead['changes']))) . '<br>');
		}
		$GLOBALS['APPLY_RESULT']['schema_changes'] = array_slice($schema_ahead['changes'], 0, 300);

		// ============================================
		// WORDS THE NEW CORE ALSO ANSWERS
		// ============================================
		// A word a plugin area holds that the incoming release's core also
		// answers stays the area's (specs/plugin_page_addresses.md §2.8): the
		// upgrade goes ahead and names each one.
		if (class_exists('PluginAreas') && method_exists('PluginAreas', 'coreClashes')) {
			$word_clashes = PluginAreas::coreClashes($stage_directory);
			if (!empty($word_clashes)) {
				out_alert('warning', 'Plugin area words the new release also answers',
					nl2br(htmlspecialchars(implode("\n", $word_clashes))));
			}
		}

		// ============================================
		// PLUGINS THAT NO LONGER FIT A PLUGIN THEY ARE BUILT ON
		// ============================================
		// Staging holds every plugin as it will be and the live tree as it was
		// (spec plugin_compatibility_check §3.1). Read here, by the staged
		// release's reader; switched off as the last thing before the swap.
		// Nothing in this step stops the upgrade.
		$compat_findings = array();
		$compat = array('findings' => array(), 'lines' => array(), 'error' => '');
		$compat_warn = function ($line) {
			upgrade_echo('⚠ ' . htmlspecialchars((string)$line) . '<br>');
			$GLOBALS['APPLY_RESULT']['warnings'][] = mb_substr((string)$line, 0, 300);
		};
		if (method_exists('DeploymentHelper', 'readCompatibility')) {
			out_step('Checking plugins against the plugins they are built on');
			$compat = DeploymentHelper::readCompatibility($live_directory, $stage_directory, isset($compat_kept) ? $compat_kept : array());
			$compat_findings = $compat['findings'];
			if ($compat['error'] !== '') {
				out_alert('warning', 'The plugins were not checked', htmlspecialchars($compat['error']) . '. The upgrade goes on.');
			} elseif (empty($compat_findings)) {
				upgrade_echo('Every plugin fits<br>');
			} else {
				out_alert('warning', 'Plugins that no longer fit a plugin they are built on',
					nl2br(htmlspecialchars(implode("\n", $compat['lines']))));
			}
		}

		// ============================================
		// PACKAGE FIXES THIS SITE SERVES
		// ============================================
		// A site other sites upgrade from serves the package fix archives its
		// release names before the release goes live here: the support bundle
		// in the new tree sends container hosts to fetch them at once, and they
		// must already be here (B21). Fetched from upstream and kept only when
		// each matches the received ACTIVE's hash; one that cannot be served
		// stops the upgrade before anything changed.
		if (method_exists('DeploymentHelper', 'servesReleases') && DeploymentHelper::servesReleases()
				&& class_exists('PackageFixPublisher') && method_exists('PackageFixPublisher', 'serveReceived')) {
			out_step('Serving Package Fixes');
			$pf = PackageFixPublisher::serveReceived(rtrim($stage_location, '/') . '/' . PackageFixPublisher::SOURCE_SUBDIR,
				$full_site_dir . '/' . PackageFixPublisher::STATIC_SUBDIR, function ($m) use ($verbose) { if ($verbose) { echo htmlspecialchars($m) . '<br>'; } });
			if ($pf['status'] === PackageFixPublisher::STATUS_FAILED) {
				upgrade_abort('Package fixes could not be served', htmlspecialchars($pf['message']) . '. Nothing was deployed; upgrade again once upstream serves them.');
			}
		}

		// The last look before the site's code changes.
		upgrade_verify_whole_stage($stage_location, $taken, $kept_in_staging);

		// ============================================
		// DEPLOYMENT
		// ============================================
		out_step('Deploying Upgrade');

		//CLEAR OR CREATE BACKUP AREA
		if($verbose) echo 'Clearing backup area: '.$backup_directory.'<br>';
			if (!is_dir($backup_directory)) {
				if (!mkdir($backup_directory, 0770, true)) {
					upgrade_abort('Could not create backup directory', htmlspecialchars($backup_directory));
				}
				if($verbose) echo 'Backup area created<br>';
			} else {
				// Clear EVERYTHING including dotfiles (.htaccess, .gitattributes, …) —
				// the live→backup move below carries dotfiles, so a glob-based clear
				// would leave them behind and the is_dir_empty() check would abort.
				exec('find ' . escapeshellarg($backup_directory) . ' -mindepth 1 -delete');
			}
			if(is_dir_empty($backup_directory)){
				if($verbose) echo 'Backup area cleared<br>';
			}
			else{
				echo "Failed to remove old backup files...aborting.<br>";
				echo 'Permissions of '.$backup_directory.': '.substr(sprintf('%o', fileperms($backup_directory)), -4).'<br>';
				$x=1;
				$files = scandir($backup_directory);
				foreach($files as $file){
					echo $file.'<br>';
					$x++;
					if($x == 10){
						break;
					}
				}
				exit;
			}

			// The staged tree takes the modes fix_permissions.sh gives the
			// executable set (directories and shell scripts 755, every other file
			// 644) before it is moved in: it serves from that moment, and the PHP
			// pool has to be able to read it. At 770, every request between the
			// swap and fix_permissions.sh below failed opening serve.php
			// (Permission denied). Only the owner is left to fix_permissions.sh.
			if($verbose) echo 'Setting the modes of '.$stage_location.' for serving<br>';
			$stage_q = escapeshellarg($stage_location);
			exec('find ' . $stage_q . ' -mindepth 1 -type d -exec chmod 755 {} + 2>&1; '
				. 'find ' . $stage_q . " -type f -name '*.sh' -exec chmod 755 {} + 2>&1; "
				. 'find ' . $stage_q . " -type f ! -name '*.sh' -exec chmod 644 {} + 2>&1");

			// The last thing before the swap: the running release's own tool
			// switches off each plugin the reading found, with the plugins that
			// require it. It runs on every upgrade, findings or none: it begins
			// by putting back what a run that was killed left switched off.
			if (method_exists('DeploymentHelper', 'runCompatibilityTool')) {
				$compat_off = DeploymentHelper::runCompatibilityTool($live_directory, '--off', array(
					'format' => 1,
					'release' => trim((string)@file_get_contents($staged_version_path)),
					'findings' => (object)$compat_findings,
				));
				foreach ($compat_off['lines'] as $compat_line) {
					$compat_warn($compat_line);
				}
				$compat_unhandled = array_diff(array_keys($compat_findings), array_keys($compat_off['done']));
				foreach ($compat_off['done'] as $compat_name => $compat_outcome) {
					if ($compat_outcome === 'left_on') {
						$compat_warn($compat_name . ' is still on over a plugin it no longer fits. The upgrade may roll back because of it; '
							. 'changing the theme, or fixing the plugin, ends that.');
					}
				}
				if (!$compat_off['tool']) {
					// The release now running came before the check: nothing can
					// be switched off, and after this upgrade the plugin's earlier
					// copy is gone, so these lines are the only word of it.
					foreach ($compat['lines'] as $compat_line) {
						$compat_warn('Not switched off (the release now running has no tool for it), and no longer fits: ' . $compat_line);
					}
				} else {
					if (!$compat_off['ran']) {
						$compat_warn('The compatibility check did not finish: ' . $compat_off['reason'] . '. The upgrade goes on.');
					}
					// Finished or not: a finding the tool did not say it handled.
					foreach ($compat_unhandled as $compat_name) {
						$compat_warn($compat_name . ' no longer fits a plugin it is built on and may still be on. The upgrade may roll back because of it; '
							. 'switching it off, or fixing it, ends that.');
					}
				}
			}

			if($verbose) echo 'Moving '.$live_directory. ' to '. $backup_directory.'<br>';
			if($verbose) echo 'Moving '.$stage_directory. ' to '. $live_directory.'<br>';

			// The contents move (dotfiles too), never the bind-mounted directory,
			// behind a holding serve.php that answers 503 while they do, so no
			// request finds public_html without its entry script.
			$swap = DeploymentHelper::swapLiveTree($live_directory, $stage_directory, $backup_directory);
			if (!$swap['swapped']) {
				$swap_error = htmlspecialchars((string)$swap['error']);
				// Nothing landed: what the check switched off is put back.
				if (method_exists('DeploymentHelper', 'runCompatibilityTool')) {
					$compat_back = DeploymentHelper::runCompatibilityTool($live_directory, '--back-on');
					foreach ($compat_back['lines'] as $compat_line) {
						$compat_warn($compat_line);
					}
					if ($compat_back['tool'] && !$compat_back['ran']) {
						$compat_warn('Plugins the compatibility check switched off were not all put back: ' . $compat_back['reason']);
					}
				}
				if ($swap['step'] === 'deploy') {
					upgrade_abort('Deployment Failed', 'Could not move staged files to live. Error: ' . $swap_error . '. '
						. ($swap['restored'] ? 'The previous release is back in place.' : 'Putting the previous release back FAILED: check the site.'));
				}
				upgrade_abort('Backup Failed', 'Could not move live files to backup. Error: ' . $swap_error);
			}

			// Both the site-root sync below and fix_permissions.sh after it write
			// outside the agent user's ownership and therefore require root. In a
			// docker container this process IS root; on bare metal it runs as
			// the agent user, so prefix sudo -n (passwordless, non-interactive).
			$is_root = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');
			$root_prefix = $is_root ? '' : 'sudo -n ';

			// Keep the rest of the previous release beside its code, before
			// either step below replaces it: a rollback puts public_html,
			// maintenance_scripts and the manifest pair back together, so the
			// site root never holds one release's manifest over another's code
			// (which the agent reads as modified deployment files and refuses).
			$kept_release = DeploymentHelper::keepPreviousRelease($full_site_dir, $backup_directory);
			if (!empty($kept_release['failed'])) {
				echo '<strong>The previous release could not be kept for a rollback.</strong><br>';
				echo 'Not kept: ' . htmlspecialchars(implode(', ', $kept_release['failed'])) . '<br>';
				echo 'Rolling back — a deploy that could not be undone is not carried on with.<br>';
				apply_result_rolled_back('keep_previous_release', false);
				$rollback = DeploymentHelper::performRollback($site_template, true, $verbose);
				echo $rollback['success'] ? "✓ Rollback completed successfully<br>" : '✗ Rollback FAILED: ' . htmlspecialchars($rollback['error']) . '<br>';
				exit(1);
			}
			if ($verbose && !empty($kept_release['kept'])) {
				echo 'Kept the previous release\'s ' . htmlspecialchars(implode(', ', $kept_release['kept'])) . ' for a rollback<br>';
			}

			// Deploy maintenance_scripts/ from the staging area.
			//
			// The core archive ships install_tools/ and sysadmin_tools/ alongside
			// public_html, and install.sh lays them down at install time. The
			// deploy swap above moves public_html alone, so without this step the
			// staged copies are unpacked and then discarded with the staging
			// directory, and every node's backup, restore and permission tooling
			// stays frozen at its install date while the release reports success.
			//
			// Runs before fix_permissions.sh below, so a release is applied as one
			// piece rather than with its own tooling a version behind.
			//
			// No --delete: a node can legitimately carry scripts this archive does
			// not ship — install.sh seeds an additional site's maintenance_scripts
			// from the main site on the same host — and removing those is worse
			// than leaving a stale file behind.
			// Which maintenance_scripts/ files this release stopped shipping,
			// worked out now: the previous release's manifest is still at the
			// site root, and the step below replaces it with this release's.
			// Only files a signed release listed qualify, so a script a node
			// carries of its own (an additional site's seeded copy) is never
			// one of them. They are removed once this release has passed its
			// deploy tier, so a rolled-back upgrade removes nothing.
			$stale_release_files = array();
			$new_listing = class_exists('PackageSignature') ? upgrade_staged_listing($stage_location) : null;
			if ($new_listing !== null) {
				$previous_listing = PackageSignature::trustedListing($full_site_dir);
				if ($previous_listing !== null) {
					$stale_release_files = PackageSignature::droppedPaths($previous_listing, $new_listing, 'maintenance_scripts');
				}
				// release_keys/ is the release's alone (no node keeps a key of
				// its own there), and publishing reads it as the set nodes
				// trust: a file in it this release does not list goes too, so
				// a key a missed removal left behind does not outlive it.
				$stale_release_files = array_values(array_unique(array_merge($stale_release_files,
					upgrade_unlisted_release_keys($full_site_dir, $new_listing))));
			}

			$staged_maintenance = rtrim($stage_location, '/') . '/maintenance_scripts';
			$site_maintenance = $full_site_dir . '/maintenance_scripts';
			if(is_dir($staged_maintenance)){
				if($verbose) echo 'Deploying maintenance_scripts/<br>';
				$ms_output = [];
				$ms_exit = 0;
				// --checksum, not rsync's default size+mtime quick check: the
				// staged files carry the publishing box's timestamps and the node
				// keeps its own, so a same-size edit can look unchanged and be
				// skipped. Comparing content is exact and costs nothing across a
				// directory this small.
				exec(sprintf(
					'%srsync -a --checksum %s/ %s/ 2>&1',
					$root_prefix,
					escapeshellarg($staged_maintenance),
					escapeshellarg($site_maintenance)
				), $ms_output, $ms_exit);
				if($ms_exit === 0){
					// Archive modes are whatever the publishing box had; a shell
					// script that arrives non-executable fails only later, when
					// something tries to run it. Same treatment restore applies.
					exec($root_prefix . 'find ' . escapeshellarg($site_maintenance)
						. ' -type f -name "*.sh" -exec chmod 755 {} + 2>&1');
				} else {
					// Not fatal — public_html is already live and serving. But the
					// node now runs tooling older than the release it reports,
					// which is the exact silent drift this step exists to end, so
					// it is stated plainly rather than mentioned in passing.
					out_alert('warning', 'Could not deploy maintenance_scripts (rsync exit ' . (int)$ms_exit . ')',
						'The site is upgraded and serving, but its backup, restore and permission scripts are still the previous version.<br>'
						. htmlspecialchars(implode(' ', array_slice($ms_output, -2))));
				}
			}

			// Deploy the signed release manifest from staging to the site root.
			// The archive carries RELEASE_MANIFEST(.sig) at its top level, and
			// the deploy swap above moves public_html alone — without this step
			// the manifest is unpacked and then discarded with the staging
			// directory, and script-invoking agent primitives refuse on every
			// node while the release reports success.
			foreach (array('RELEASE_MANIFEST', 'RELEASE_MANIFEST.sig') as $mf) {
				$staged_mf = rtrim($stage_location, '/') . '/' . $mf;
				if (is_file($staged_mf)) {
					$mf_out = []; $mf_exit = 0;
					exec($root_prefix . 'cp ' . escapeshellarg($staged_mf) . ' '
						. escapeshellarg($full_site_dir . '/' . $mf) . ' 2>&1', $mf_out, $mf_exit);
					if ($mf_exit !== 0) {
						out_alert('warning', 'Could not deploy ' . $mf,
							'The signed tree manifest did not reach the site root; script-invoking '
							. 'agent primitives will refuse on this node until it does.');
					}
				}
			}

			// Permissions for the deployed tree come from fix_permissions.sh and
			// from nowhere else (upgrade_fix_permissions). It runs here, as
			// soon as the tree is swapped, and again after the composer step
			// below has added whatever packages this release declares.
			upgrade_fix_permissions($full_site_dir, $site_template, $root_prefix, $verbose);

			// Check if deployment succeeded
			$deployment_failed = false;
			if(file_exists($live_directory) && file_exists($backup_directory)){
				echo 'Copied upgrade files.<br>';
			}
			else if(!file_exists($live_directory)){
				//FAILED, LETS LOAD FROM BACKUP
				echo '<strong>Upgrade failed, loading from backup.</strong><br>';
				$deployment_failed = true;
				apply_result_rolled_back('deploy', false);
				$rollback = DeploymentHelper::performRollback($site_template, true, $verbose);
				if ($rollback['success']) {
					echo "✓ Rollback completed successfully<br>";
					if ($rollback['failed_dir']) {
						echo "  Failed deployment preserved at: " . $rollback['failed_dir'] . "<br>";
					}
				} else {
					echo "✗ Rollback FAILED: " . htmlspecialchars($rollback['error']) . "<br>";
				}
				exit(1);
			}

			// The release is live: staging goes now, before the steps below need
			// the room. Not fatal here, since the deploy has succeeded.
			if($verbose) echo 'Clearing staging area: '.$stage_location.'...<br>';
			if (!upgrade_clear_staging()) {
				out_alert('warning', 'The staging folder is still there: ' . htmlspecialchars($stage_location),
					'The upgrade goes on, and the next one removes it first.');
			}

			// A management node keeps the core archive it just applied, signed as
			// received, for copies of its sites onto a host. Which archives stay
			// is server_manager's to decide, and this process (root) runs core's
			// code only: the plugin's own tool does it as the web user, with the
			// archive on its standard input. The tool reads nothing where the
			// plugin is not active. Never fatal.
			//
			// The download folder is the web user's to write, so the path is not
			// trusted twice: the file is opened once, the open handle is checked
			// (upgrade_open_own_file), and that handle is what the tool is given.
			// A link swapped in at the path cannot make root open another file
			// for it.
			$keep_tool = $live_directory . '/plugins/server_manager/utils/keep_applied_archive.php';
			$applied_version = (string)upgrade_read_version(__DIR__ . '/../VERSION');
			$keep_handle = (isset($file_download_location) && is_file($keep_tool) && preg_match('/^\d+\.\d+\.\d+$/', $applied_version))
				? upgrade_open_own_file($file_download_location) : null;
			if ($keep_handle !== null) {
				// What the tool must have received before it keeps anything.
				$keep_hash_ctx = hash_init('sha256');
				hash_update_stream($keep_hash_ctx, $keep_handle);
				$keep_sha256 = hash_final($keep_hash_ctx);
				rewind($keep_handle);
				$keep_cmd = DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg($keep_tool) . ' ' . escapeshellarg($applied_version)
					. ' ' . escapeshellarg($keep_sha256), $live_directory);
				if ($keep_cmd['refused'] !== '') {
					if ($verbose) upgrade_echo('Could not keep the release archive: ' . htmlspecialchars($keep_cmd['refused']) . '<br>');
				} else {
					$keep_output = array();
					$keep_return = 1;
					$keep_proc = @proc_open($keep_cmd['command'] . ' 2>&1', array(0 => $keep_handle, 1 => array('pipe', 'w')), $keep_pipes);
					if (is_resource($keep_proc)) {
						$keep_output = preg_split('/\R/', trim((string)stream_get_contents($keep_pipes[1], 65536)));
						fclose($keep_pipes[1]);
						$keep_return = proc_close($keep_proc);
					}
					$kept_name = '';
					foreach ($keep_output as $keep_line) {
						if (preg_match('/^KEPT=(joinery-core-\d+\.\d+\.\d+\.tar\.gz)$/', $keep_line, $keep_m)) {
							$kept_name = $keep_m[1];
						}
					}
					if ($kept_name !== '') {
						if ($verbose) upgrade_echo('Kept the release archive ' . htmlspecialchars($kept_name)
							. ' for copies of its sites onto a host<br>');
					} elseif ($keep_return !== 0 && $verbose) {
						upgrade_echo('Could not keep the release archive: ' . htmlspecialchars(implode(' ', array_slice($keep_output, -2))) . '<br>');
					}
				}
				fclose($keep_handle);
			}

			// Empty the archive directory. The deploy has succeeded and staging is
			// cleared, so nothing needs the downloaded archives; a fresh upgrade
			// always downloads again. What releases before upgrade.php 1.13 left in
			// uploads/ (their archives and their staging directory) goes too.
			// Consumer-side only: served archives on a publisher live in
			// static_files/, so this can never touch what a management node hands
			// out. Non-fatal: the deploy already succeeded.
			$upload_cache_dir = $full_site_dir . '/uploads';
			$cached_pkgs = array_merge(
				glob($archive_location . '*')                         ?: array(),
				glob($upload_cache_dir . '/joinery-core-*.tar.gz')   ?: array(),
				glob($upload_cache_dir . '/joinery-plugin-*.tar.gz') ?: array(),
				glob($upload_cache_dir . '/joinery-theme-*.tar.gz')  ?: array(),
				glob($upload_cache_dir . '/*.upg.zip')               ?: array()
			);
			$purged_count = 0;
			$purged_bytes = 0;
			foreach ($cached_pkgs as $pkg) {
				if (!is_file($pkg) || is_link($pkg)) continue;
				$pkg_size = @filesize($pkg);
				if (@unlink($pkg)) {
					$purged_count++;
					$purged_bytes += (int) $pkg_size;
				}
			}
			if ($verbose && $purged_count > 0) {
				upgrade_echo('Purged ' . $purged_count . ' downloaded upgrade archive(s) ('
					. round($purged_bytes / 1024 / 1024, 1) . ' MB freed)<br>');
			}
			$old_stage_location = $upload_cache_dir . '/upgrades';
			if (is_dir($old_stage_location) && !is_link($old_stage_location)) {
				exec('rm -rf ' . escapeshellarg($old_stage_location) . ' 2>&1');
			}

		// ============================================
		// DECLARED PACKAGES
		// ============================================
		// The new code may declare packages the host doesn't have yet: PHP
		// extensions (root composer.json ext-* / plugin requires.extensions) and
		// system packages beyond them (extra.joinery-system-packages / plugin
		// requires.packages). This is the root moment that converges existing
		// nodes (spec plugin_dependency_installation).
		// Runs before composer validation so ComposerValidator's ext-* checks
		// see the newly installed extensions. Failure never rolls back — the
		// plugin activation gate is the runtime backstop.
		out_step('Installing Declared Packages');

		$resolver_script = $live_directory . '/utils/list_dependencies.php';
		if (!file_exists($resolver_script)) {
			echo "⚠ Dependency resolver not found (skipping)<br>";
		} else {
			$resolver_output = [];
			exec('/usr/bin/php ' . escapeshellarg($resolver_script) . ' --apt 2>/dev/null', $resolver_output);
			$resolver_output = array_filter(array_map('trim', $resolver_output));
			$is_root = (function_exists('posix_getuid') ? posix_getuid() === 0 : trim(shell_exec('id -u') ?? '') === '0');
			$installed_any = false;
			foreach ($resolver_output as $apt_spec) {
				[$apt_primary, $apt_fallback] = array_pad(explode('|', $apt_spec, 2), 2, '');
				// Both halves are handed to dpkg-query and apt-get as root. The resolver
				// drops a name that is not a plain apt package name, and this is the same
				// test at the point of use: anything else is reported and skipped, never
				// run, since a name starting with - is an apt option (specs/shell_command_audit.md U3).
				// A trailing dash is apt's remove (NAME- removes NAME), so a name ends
				// in a letter, digit or + (reviewer1 B2).
				$apt_name_ok = function ($n) { return $n === '' || preg_match('/^[a-z0-9][a-z0-9+._-]*[a-z0-9+]$/', $n); };
				if ($apt_primary === '' || !$apt_name_ok($apt_primary) || !$apt_name_ok($apt_fallback)) {
					out_alert('warning', 'A declared package name was skipped',
						'"' . htmlspecialchars(substr($apt_spec, 0, 80)) . '" is not a plain apt package name, so it was not installed.');
					continue;
				}
				// Status, not mere presence in the dpkg database. `dpkg -s` exits 0
				// for a package apt removed without purging — it lingers as
				// "deinstall ok config-files" with its files deleted. Reading that
				// as installed strands the node: the extension is never reinstalled,
				// ComposerValidator then fails on the missing ext-*, and the
				// deployment rolls back on every subsequent attempt. A package
				// dpkg wants installed (or held) and that a package run is
				// changing (unpacked, half-configured) is present: reading it as
				// missing ran apt-get mid-upgrade (the lost .deb).
				$status_test = function ($pkg) {
					return 'dpkg-query -W -f=\'${Status}\' -- ' . escapeshellarg($pkg)
						. ' 2>/dev/null | grep -Eq \'^(install|hold) [a-z]+ (installed|unpacked|half-configured|half-installed|triggers-awaited|triggers-pending)$\'';
				};
				$check_cmd = $status_test($apt_primary)
					. ($apt_fallback ? ' || ' . $status_test($apt_fallback) : '');
				exec($check_cmd, $unused_out, $pkg_missing);
				if ($pkg_missing === 0) {
					continue; // already installed under either name
				}
				if (!$is_root) {
					out_alert('warning', 'Package ' . htmlspecialchars($apt_primary) . ' is declared but not installed',
						'This process lacks root, so it cannot install packages. Install manually: '
						. 'apt-get install ' . htmlspecialchars($apt_primary) . ' (or ' . htmlspecialchars($apt_fallback) . ')');
					continue;
				}
				// apt waits up to five minutes for the package lock instead of failing at
				// once: the host converger installs the same declared packages every
				// minute, and unattended-upgrades holds the lock too. apt honours the wait
				// for install but not for update's list lock, so an update that fails is
				// not allowed to skip the install.
				$apt_out = [];
				exec('apt-get -o DPkg::Lock::Timeout=300 update -qq 2>&1', $apt_out, $unused_rc);
				// apt-get install treats a name that matches no package exactly as a
				// regular expression over every package name ("zlib1." selects zlib1g
				// and zlib1g-dev; "lib." hundreds). Only a name apt knows EXACTLY
				// reaches it: apt-cache show matches patterns too, so the answer has
				// to carry a Package line that is the name itself (reviewer1 B2).
				$known = function ($n) {
					if ($n === '') { return false; }
					exec('apt-cache show -- ' . escapeshellarg($n) . ' 2>/dev/null | grep -qxF -- ' . escapeshellarg('Package: ' . $n), $unused, $rc);
					return $rc === 0;
				};
				$candidates = array_values(array_filter([$apt_primary, $apt_fallback], $known));
				if (!$candidates) {
					out_alert('warning', 'Package ' . htmlspecialchars($apt_primary) . ' is not a package apt knows',
						'Neither ' . htmlspecialchars($apt_primary) . ' nor ' . htmlspecialchars($apt_fallback)
						. ' is an exact package name in this machine\'s apt sources, so nothing was installed.');
					continue;
				}
				$install_cmd = implode(' || ', array_map(function ($n) {
					return 'apt-get -o DPkg::Lock::Timeout=300 install -y -- ' . escapeshellarg($n) . ' 2>&1';
				}, $candidates));
				exec('(' . $install_cmd . ')', $apt_out, $apt_return);
				if ($apt_return === 0) {
					echo '✓ Installed ' . htmlspecialchars($apt_primary) . "<br>";
					$installed_any = true;
				} else {
					out_alert('warning', 'Could not install declared package ' . htmlspecialchars($apt_primary),
						'What needs it says so when it runs; the host converger tries again every minute. apt output tail: '
						. htmlspecialchars(implode(' ', array_slice($apt_out, -3))));
				}
			}
			if ($installed_any) {
				// Web PHP won't see a new extension until its process reloads.
				upgrade_reload_web_php('', $verbose, 'The extension is installed but the running PHP has not picked it up.');
			} else if ($verbose) {
				upgrade_echo('All declared extensions already present<br>');
			}
		}

		// ============================================
		// COMPOSER VALIDATION
		// ============================================
		out_step('Validating Composer Dependencies');

		$composer_script = $live_directory . '/utils/composer_install_if_needed.php';
		if (file_exists($composer_script)) {
			$composer_output = [];
			$composer_return = 0;
			exec("php " . escapeshellarg($composer_script) . " 2>&1", $composer_output, $composer_return);

			// Note: composer_install_if_needed.php uses CORRECT exit codes (0 = success, 1 = failure)
			if ($composer_return !== 0) {
				echo "<strong>ERROR: Composer dependency setup failed.</strong><br>";
				echo implode('<br>', $composer_output) . "<br>";
				echo '<br><strong>Rolling back deployment...</strong><br>';
				apply_result_rolled_back('composer', false);
				$rollback = DeploymentHelper::performRollback($site_template, true, $verbose);
				if ($rollback['success']) {
					echo "✓ Rollback completed successfully<br>";
				}
				exit(1);
			} else {
				echo "✓ Composer dependencies validated<br>";
				// A warning says what could not be brought, and why: never left out.
				if ($verbose || strpos(implode("\n", $composer_output), 'COMPOSER WARNINGS') !== false) {
					echo implode('<br>', $composer_output) . "<br>";
				}
			}
		} else {
			echo "⚠ Composer validation script not found (skipping)<br>";
		}

		// What composer just installed carries the ownership and mode of the
		// process that ran it, not the tree's: a package added by this release
		// is written after the permission pass above, and the deploy tier's
		// read-only-tree gate then found vendor/ files the pool owned or could
		// write, and reverted a good release. The pass is the same one as
		// before the composer step, and changes only what is wrong.
		upgrade_fix_permissions($full_site_dir, $site_template, $root_prefix, $verbose);

		// ============================================
		// OPCACHE RESET
		// ============================================
		// After file swap, clear opcache so the subprocess (update_database.php) loads
		// fresh bytecode from the new files. Also needed for any subsequent page loads.
		if (function_exists('opcache_reset')) {
			opcache_reset();
		}
		clearstatcache(true);
		// The class map describes the tree that was just replaced.
		if (class_exists('ClassAutoloader')) {
			ClassAutoloader::flush();
		}
		if($verbose) upgrade_echo('Cleared PHP opcache and stat cache after file deployment<br>');

		// ============================================
		// DATABASE MIGRATION
		// ============================================
		out_step('Running Database Migrations');

		// Run update_database.php as a SUBPROCESS to ensure a clean PHP process.
			// This is critical because upgrade.php pre-loads data model classes (via
			// AdminPage → SessionControl → ShoppingCart → products_class.php → etc.)
			// BEFORE the file swap. Those stale class definitions are locked in memory
			// by require_once and cannot be refreshed. Running in a subprocess guarantees
			// the schema updater reads the NEW class files from disk.
			$update_db_script = $live_directory . '/utils/update_database.php';
			// Never --verbose, whatever this run's own mode: the schema updater's verbose
			// mode is class-loading debug output (about 250 KB a run), which pushed the
			// rest of this transcript past the agent's output cap. Its changes, warnings
			// and errors print either way.
			// As the web user: it loads every plugin's data classes, migrations
			// and sync hook, which root never runs.
			$update_cmd = DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg($update_db_script) . ' --upgrade', $live_directory);

			$update_output = [];
			$update_return = 0;
			if ($update_cmd['refused'] !== '') {
				$update_output[] = 'The database update could not run: ' . $update_cmd['refused'] . '.';
				$update_return = 1;
			} else {
				exec($update_cmd['command'] . ' 2>&1', $update_output, $update_return);
				// Killed (137: SIGKILL, the kernel's answer to a machine out
				// of memory) is not a failed migration: it stopped partway,
				// and each migration that committed is recorded. The updater
				// runs again once, from where it stopped, before the new code
				// is given up for the old over a schema already moved on.
				if ($update_return === 137) {
					echo "The database update was killed partway (out of memory?); running it once more.<br>\n";
					$update_output[] = 'The database update was killed partway (exit 137); run once more.';
					// The killed run's database session holds update_database's
					// lock (advisory 99999) until PostgreSQL notices it is gone,
					// which for a long statement is when the statement ends. A
					// retry started at once would find the lock taken and give
					// up; it waits for the lock to come free, up to two minutes,
					// which also gives the machine its memory back.
					$lock_free = false;
					try {
						$lock_db = DbConnector::get_instance()->get_db_link();
						$try_lock = $lock_db->prepare('SELECT pg_try_advisory_lock(99999)');
						for ($waited = 0; $waited < 120; $waited++) {
							$try_lock->execute();
							if ($try_lock->fetchColumn()) {
								$lock_db->query('SELECT pg_advisory_unlock(99999)');
								$lock_free = true;
								break;
							}
							sleep(1);
						}
					} catch (\Throwable $e) {
						$update_output[] = 'Could not ask whether the database update lock is free: ' . $e->getMessage();
					}
					if ($lock_free) {
						$retry_output = array();
						exec($update_cmd['command'] . ' 2>&1', $retry_output, $update_return);
						$update_output = array_merge($update_output, $retry_output);
					} else {
						echo "The killed database update's lock did not come free in two minutes; not run again.<br>\n";
						$update_output[] = 'The killed run\'s lock did not come free in two minutes; not run again.';
					}
				}
			}

			// Display the subprocess output
			$update_output_str = implode("\n", $update_output);
			echo nl2br(htmlspecialchars($update_output_str)) . "<br>\n";

			// update_database.php uses standard exit codes: 0 = success, 1 = failure
			$migration_result = ($update_return === 0);

			// Its UPDATE_DATABASE_RESULT line: each migration and schema change.
			foreach ($update_output as $line) {
				if (strpos($line, 'UPDATE_DATABASE_RESULT: ') === 0) {
					$facts = json_decode(substr($line, strlen('UPDATE_DATABASE_RESULT: ')), true);
					if (is_array($facts)) {
						$GLOBALS['APPLY_RESULT']['migrations'] = array_slice((array)($facts['migrations'] ?? array()), 0, 200);
						$GLOBALS['APPLY_RESULT']['schema_changes'] = array_slice(array_merge(
							$GLOBALS['APPLY_RESULT']['schema_changes'], (array)($facts['schema_changes'] ?? array())), 0, 300);
					}
				}
			}

			if(!$migration_result){
				echo '<strong>Migration failed...reverting upgrade.</strong><br>';
				// Table changes ran before the migrations, and each migration
				// that committed stays committed: the schema is ahead.
				apply_result_rolled_back('migrations', true);
				$rollback = DeploymentHelper::performRollback($site_template, true, $verbose);
				if ($rollback['success']) {
					echo "✓ Rollback completed successfully<br>";
				}
				exit(1);
			}
			else{
				echo '✓ Database migration completed successfully<br>';
			}

			//UPDATE THE SYSTEM VERSION (upsert — fresh installs have no existing row)
			// Requires the unique constraint on stg_name — ensured by update_database running first.
			try{
				$sql = "INSERT INTO stg_settings (stg_name, stg_value) VALUES ('system_version', :version)
				        ON CONFLICT (stg_name) DO UPDATE SET stg_value = EXCLUDED.stg_value";
				$q = $dblink->prepare($sql);
				$q->execute([':version' => $decode_response['system_version']]);

				// Remember that this version arrived from somewhere else rather than
				// being authored here. A site that republishes what it received --
				// getjoinery serves releases by upgrading itself and publishing --
				// must reuse this number instead of minting a new one, or two sites
				// mint the same number from different trees. Which is what happened:
				// see specs/publish_delivers_what_it_promises.md.
				$sql = "INSERT INTO stg_settings (stg_name, stg_value) VALUES ('upgrade_received_version', :version)
				        ON CONFLICT (stg_name) DO UPDATE SET stg_value = EXCLUDED.stg_value";
				$q = $dblink->prepare($sql);
				$q->execute([':version' => $decode_response['system_version']]);
				if($verbose){
					echo 'System version now ' . htmlspecialchars($decode_response['system_version']) . "<br>\n";
				}
			}
			catch(PDOException $e){
				// Log the error but don't roll back — deployment and DB updates already succeeded.
				// system_version was already set correctly by update_database above.
				out_alert('warning', 'Could not re-confirm system version after upgrade (non-fatal — update_database already set it)',
					'Error: ' . htmlspecialchars($e->getMessage()));
			}

		// ============================================
		// THEME AND PLUGIN SYNC
		// ============================================
		out_step('Syncing Themes and Plugins');

			// Run the sync as a SUBPROCESS for the same reason update_database
			// runs as one: this process pre-loaded model classes from the
			// PRE-swap tree, and when a class file moves between core and a
			// plugin across versions, an in-process sync would load the same
			// class from its new path and fatal with "Cannot declare class".
			// source_manifest names are passed for stale reconciliation
			// (see specs/upgrade_pipeline_rename_gap.md).
			$sync_script = $live_directory . '/utils/sync_extensions.php';
			if (file_exists($sync_script)) {
				$sync_cmd = '/usr/bin/php ' . escapeshellarg($sync_script)
					. ' --themes=' . escapeshellarg(implode(',', array_column($source_published_themes, 'name')))
					. ' --plugins=' . escapeshellarg(implode(',', array_column($source_published_plugins, 'name')));
				// As the web user, for the same reason as the database update.
				$sync_cmd = DeploymentHelper::asWebUser($sync_cmd, $live_directory);
				$sync_output = [];
				$sync_return = 0;
				if ($sync_cmd['refused'] !== '') {
					$sync_output[] = 'The sync could not run: ' . $sync_cmd['refused'] . '.';
					$sync_return = 1;
				} else {
					exec($sync_cmd['command'] . ' 2>&1', $sync_output, $sync_return);
				}

				$sync_result = null;
				foreach ($sync_output as $line) {
					if (strpos($line, 'SYNC_RESULT: ') === 0) {
						$sync_result = json_decode(substr($line, strlen('SYNC_RESULT: ')), true);
					}
				}

				if (is_array($sync_result)) {
					$GLOBALS['APPLY_RESULT']['plugins'] = array_slice((array)($sync_result['plugins']['versions'] ?? array()), 0, 100);
					foreach ((array)($sync_result['plugins']['table_messages'] ?? array()) as $tm) {
						if (count($GLOBALS['APPLY_RESULT']['schema_changes']) >= 300) { break; }
						$GLOBALS['APPLY_RESULT']['schema_changes'][] = 'plugin: ' . mb_substr(strip_tags((string)$tm), 0, 200);
					}
					foreach ((array)($sync_result['plugins']['migrations_run'] ?? array()) as $pm) {
						if (count($GLOBALS['APPLY_RESULT']['migrations']) >= 200) { break; }
						if (!is_array($pm) || ($pm['outcome'] ?? '') === 'deferred') { continue; }
						$GLOBALS['APPLY_RESULT']['migrations'][] = array(
							'version' => mb_substr(strip_tags((string)($pm['plugin'] ?? '') . '/' . (string)($pm['id'] ?? '')), 0, 120),
							'outcome' => ($pm['outcome'] ?? '') === 'applied' ? 'applied' : 'failed', 'rows' => null);
					}
				}
				if ($sync_return === 0 && is_array($sync_result)) {
					$theme_parts = array();
					if (!empty($sync_result['themes']['added'])) {
						$theme_parts[] = $sync_result['themes']['added'] . " added";
					}
					if (!empty($sync_result['themes']['updated'])) {
						$theme_parts[] = $sync_result['themes']['updated'] . " updated";
					}
					upgrade_echo(empty($theme_parts)
						? "✓ Themes synced (no changes)<br>"
						: "✓ Themes synced: " . implode(", ", $theme_parts) . "<br>");

					$plugin_parts = array();
					if (!empty($sync_result['plugins']['added'])) {
						$plugin_parts[] = $sync_result['plugins']['added'] . " added";
					}
					if (!empty($sync_result['plugins']['updated'])) {
						$plugin_parts[] = $sync_result['plugins']['updated'] . " updated";
					}
					if (!empty($sync_result['plugins']['table_messages'])) {
						$plugin_parts[] = count($sync_result['plugins']['table_messages']) . " table change(s)";
					}
					if (!empty($sync_result['plugins']['migration_messages'])) {
						$plugin_parts[] = count($sync_result['plugins']['migration_messages']) . " migration(s)";
					}
					upgrade_echo(empty($plugin_parts)
						? "✓ Plugins synced (no changes)<br>"
						: "✓ Plugins synced: " . implode(", ", $plugin_parts) . "<br>");
					foreach (($sync_result['plugins']['table_messages'] ?? []) as $tm) {
						upgrade_echo("  Table: " . htmlspecialchars($tm) . "<br>");
					}
					foreach (($sync_result['plugins']['migration_messages'] ?? []) as $mm) {
						upgrade_echo("  Migration: " . htmlspecialchars($mm) . "<br>");
					}

					// Stale reconciliation totals — plugins/themes this site is set
					// to receive upgrades for, but that the source's published-archive
					// manifest no longer advertises, were flagged 'stale' by sync().
					$plugin_marked = (int)($sync_result['plugins']['stale_marked'] ?? 0);
					$theme_marked  = (int)($sync_result['themes']['stale_marked'] ?? 0);
					if ($plugin_marked > 0 || $theme_marked > 0) {
						upgrade_echo("⚠ Stale: {$plugin_marked} plugin(s), {$theme_marked} theme(s) no longer in source manifest — preserved and flagged for admin review<br>");
					} else if ($verbose) {
						upgrade_echo("✓ No stale plugins/themes detected<br>");
					}
				} else {
					// Sync is a post-deployment step — deployment and DB migration already succeeded.
					// Do not roll back; just warn. Re-run update_database to retry sync.
					out_alert('warning', 'Theme/Plugin sync failed (non-fatal — deployment and DB updates succeeded)',
						nl2br(htmlspecialchars(implode("\n", array_slice($sync_output, -10)))) . '<br>'
						. 'To retry: run update_database from the admin utilities page.');
				}
			} else {
				// Pre-sync_extensions archive (should not happen — the script ships
				// with the same release as this code). update_database already ran
				// its own sync pass, so this is informational only.
				upgrade_echo("⚠ sync_extensions.php not found — relying on update_database sync pass<br>");
			}

		// ============================================
		// POST-DEPLOY SMOKE TEST
		// ============================================
		// A published archive is built from whatever was on the publisher's disk
		// at that moment, half-finished edits included, and nothing between there
		// and here reads a single line of the code being installed. This is the
		// first thing that does.
		//
		// The `deploy` tier, and only that. It exists for exactly this call: it
		// compiles every deployable PHP file, boots the core classes, checks the
		// database is reachable and the release internally consistent, and asks
		// the site for a page over HTTP. A couple of seconds, all reads.
		//
		// Not `safe`, which was the obvious-looking choice and is wrong. safe is
		// the development gate: its tests are entitled to assert things about a
		// checkout — the full first-party plugin set, the components manifest,
		// the layout of maintenance_scripts. A deployed node has none of those
		// and never should, so pointing safe at one fails eleven suites for
		// reasons that say nothing about the release, and would roll back every
		// upgrade in the fleet. Nothing in `deploy` may assume a repository.
		//
		// A failure restores public_html_last. That returns the code but not the
		// schema: migrations have already run, and this is a recovery rather than
		// a clean undo. Schema changes are additive, so the previous code
		// generally runs against the newer schema — but the operator is told
		// plainly rather than left to discover it.
		//
		// Fresh installs never reach this file, so there is no case where the
		// tests run with nothing to roll back to.
		// ============================================
		// THE SITE'S OWN DATABASE ROLE
		// ============================================
		// After the last step that touches the schema, never before it: this
		// process opened its connection as whatever the config named when it
		// started, so the migrations and the plugin sync above ran as that role,
		// and anything they created is owned by it. site_db_role.sh (idempotent,
		// root: this process in a container, sudo -n on bare metal) creates the
		// site's role on a site still connecting as postgres, hands the database
		// and every object in it to the role, every upgrade, and points the
		// config at it (mail_access_hardening WP4). The deploy tier below runs
		// in child processes, which read the new config. A failure is said and
		// the upgrade goes on.
		$role_script = $full_site_dir . '/maintenance_scripts/install_tools/site_db_role.sh';
		if (file_exists($role_script)) {
			out_step('The Site\'s Own Database Role');
			$role_was_postgres = (string)$settings->get_setting('dbusername', false, true) === 'postgres';
			$role_is_root = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : (trim((string)shell_exec('id -u')) === '0');
			$role_cmd = ($role_is_root ? '' : 'sudo -n ') . 'bash ' . escapeshellarg($role_script) . ' ' . escapeshellarg($site_template);
			$role_output = [];
			$role_return = 0;
			exec($role_cmd . ' 2>&1', $role_output, $role_return);
			echo nl2br(htmlspecialchars(implode("\n", $role_output))) . "<br>\n";
			if ($role_return !== 0) {
				echo "⚠ Run site_db_role.sh as root to finish this step"
					. ($role_was_postgres ? '; the site keeps connecting as postgres for now' : '; objects this upgrade created may still be owned by postgres') . "<br>\n";
				$GLOBALS['APPLY_RESULT']['warnings'][] = 'site_db_role.sh failed (exit ' . $role_return . ')'
					. ($role_was_postgres ? '; the site still connects as postgres' : '; ownership of new objects was not re-asserted');
			} elseif ($role_was_postgres) {
				$GLOBALS['APPLY_RESULT']['schema_changes'][] = 'The site connects as its own database role joinery_' . $site_template;
			}
		}

		$test_runner = $live_directory . '/tests/run.php';
		if (file_exists($test_runner) && is_dir($backup_directory)) {
			out_step('Verifying the Deployed Code');

			$test_output = [];
			$test_return = 0;
			// Subprocess for the same reason update_database runs as one: this
			// process holds model classes loaded from the pre-swap tree.
			//
			// JOINERY_DEPLOY_VERIFY marks the run as the one inside a deploy:
			// permissions are set, the host installers have NOT run yet, and on
			// a browser-upgrade box the host converger may be the process
			// running this. A deploy-tier gate that needs the installers' work
			// (the re-rendered vhost) or the converger's attention (a queued
			// root request) skips those checks under it and runs the rest
			// (tests/security/read_only_tree_gate.sh).
			exec('JOINERY_DEPLOY_VERIFY=1 /usr/bin/php ' . escapeshellarg($test_runner) . ' deploy 2>&1', $test_output, $test_return);

			$GLOBALS['APPLY_RESULT']['deploy_tier']['verdict'] = ($test_return === 0) ? 'passed' : 'failed';
			foreach ($test_output as $line) {
				if (preg_match('/^\s+FAIL\s+([a-z0-9_]+)\b/', $line, $fm)
						&& count($GLOBALS['APPLY_RESULT']['deploy_tier']['failed_tests']) < 50) {
					$GLOBALS['APPLY_RESULT']['deploy_tier']['failed_tests'][] = $fm[1];
				}
			}
			if ($test_return === 0) {
				upgrade_echo('✓ Deploy checks passed against the newly deployed code<br>');
				if ($verbose) {
					echo nl2br(htmlspecialchars(implode("\n", array_slice($test_output, -15)))) . "<br>\n";
				}
			} else {
				echo '<strong>Deployed code failed its own tests — reverting.</strong><br>';
				apply_result_rolled_back('deploy_tier', true);
				echo nl2br(htmlspecialchars(implode("\n", array_slice($test_output, -40)))) . "<br>\n";

				$rollback = DeploymentHelper::performRollback($site_template, true, $verbose);
				if ($rollback['success']) {
					echo '✓ Previous code restored from public_html_last<br>';
					if ($rollback['failed_dir']) {
						echo '  Failed deployment preserved at: ' . htmlspecialchars($rollback['failed_dir']) . '<br>';
					}
					out_alert('warning', 'The database was NOT rolled back',
						'Migrations for this release ran before the tests did, so the schema is the new one while the code is the old one. '
						. 'Schema changes are additive and the previous code normally runs against them, but this is a recovery, not a clean undo. '
						. 'Fix the release and upgrade forward rather than leaving the node here.');
				} else {
					echo '✗ Rollback FAILED: ' . htmlspecialchars($rollback['error']) . '<br>';
				}
				exit(1);
			}
		} else if (!file_exists($test_runner)) {
			upgrade_echo('⚠ tests/run.php not found in the deployed tree — deployed code was not verified<br>');
		}

		upgrade_persist_trust();

		// In a container the site root is the container's own layer, so a
		// container recreated from its image gets back the manifest the image
		// was built with, whatever release the code volumes hold since. This
		// release's copy is kept on the config volume as well, once it has
		// passed its deploy tier; site_housekeeping.sh puts it back at the site
		// root whenever it is the one the code matches.
		if ((file_exists('/.dockerenv') || file_exists('/run/.containerenv')) && is_dir($full_site_dir . '/config')
				&& is_file($full_site_dir . '/RELEASE_MANIFEST') && is_file($full_site_dir . '/RELEASE_MANIFEST.sig')) {
			$hm_out = []; $hm_exit = 0;
			// A new folder of root's in place of the one there (config/release_manifest).
			exec($root_prefix . 'bash ' . escapeshellarg($full_site_dir . '/maintenance_scripts/install_tools/_kept_manifest.sh')
				. ' put ' . escapeshellarg($full_site_dir) . ' 2>&1', $hm_out, $hm_exit);
			if ($hm_exit !== 0) {
				out_alert('warning', 'Could not keep a copy of the release manifest',
					'The next host converge keeps it instead. Until then, a container rebuilt from its image '
					. 'would get an older manifest back. ' . htmlspecialchars(implode(' ', array_slice($hm_out, -2))));
			}
		}

		// The maintenance_scripts/ files this release stopped shipping (worked
		// out before its manifest replaced the previous one). The release has
		// deployed and passed its deploy tier by here; every rollback above
		// exits before this point.
		foreach (($stale_release_files ?? array()) as $stale_rel) {
			$stale_path = $full_site_dir . '/' . $stale_rel;
			if (is_link($stale_path) || !is_file($stale_path)) {
				continue;
			}
			$rm_out = [];
			$rm_exit = 0;
			exec($root_prefix . 'rm -f -- ' . escapeshellarg($stale_path) . ' 2>&1', $rm_out, $rm_exit);
			if ($rm_exit === 0) {
				upgrade_echo('Removed ' . htmlspecialchars($stale_rel) . ', which this release no longer ships<br>');
			} else {
				out_alert('warning', 'Could not remove ' . htmlspecialchars($stale_rel),
					'This release no longer ships it. ' . htmlspecialchars(implode(' ', array_slice($rm_out, -2))));
			}
		}

		// ============================================
		// COMPOSER PRUNE
		// ============================================
		// Installed packages this release no longer needs leave vendor/ here,
		// after the last rollback point, never at the composer step: a
		// rollback restores the old tree but not vendor/, so old code would
		// load a package that was just removed. The prune copies vendor/,
		// installs into the copy and swaps it in, so a prune that fails is a
		// warning and the site keeps loading. It writes vendor/, which only
		// root can, and is level-triggered: every later upgrade finds nothing
		// to remove and returns at once.
		$prune_script = $full_site_dir . '/public_html/utils/composer_prune.php';
		if (file_exists($prune_script)) {
			$can_root = $is_root;
			if (!$can_root) {
				$sudo_rc = 0; $sudo_out = array();
				exec('sudo -n true 2>&1', $sudo_out, $sudo_rc);
				$can_root = ($sudo_rc === 0);
			}
			if (!$can_root) {
				upgrade_echo('ℹ Unneeded composer packages are not removed by an upgrade without root; the next upgrade run as root removes them.<br>');
			} else {
				$prune_out = array(); $prune_rc = 0;
				exec($root_prefix . 'php ' . escapeshellarg($prune_script) . ' 2>&1', $prune_out, $prune_rc);
				// Exit 0 nothing to do, 10 pruned or vendor/ put back, anything else a warning.
				if ($prune_rc === 10) {
					out_step('Unneeded Composer Packages');
					echo nl2br(htmlspecialchars(implode("\n", $prune_out))) . "<br>\n";
					// The reload and opcache_reset() above ran before the swap;
					// a worker could still hold an autoload_files.php naming
					// files that are gone.
					upgrade_reload_web_php($root_prefix, $verbose, 'Packages were removed but the running PHP may still name them.');
				} else if ($prune_rc !== 0) {
					out_alert('warning', 'Unneeded composer packages were not removed',
						'vendor/ is as it was and the site loads as before; the next upgrade tries again. '
						. htmlspecialchars(implode(' ', array_slice($prune_out, -4))));
				}
			}
		}

		// ============================================
		// HOST INSTALLERS (core, then every active plugin's)
		// ============================================
		// Idempotent by contract, so a new host requirement lands with the deploy.
		// Non-fatal: the runner itself always exits 0.
		//
		// RUNS AS ROOT, via the same prefix the site-root sync and
		// fix_permissions use above. Every installer this runs needs root and
		// says so by exiting when it does not have it — which is what happened
		// on the one bare-metal node whose SSH user is not root: the upgrade
		// completed green while "agent installer: not running as root -
		// skipping" scrolled past, and its agent stayed on the old version with
		// nothing reporting a problem. A container is already root and the
		// prefix is empty there, which is why this went unnoticed for so long.
		//
		// Known limit: sudo strips the environment, so the runner's active-plugin
		// lookup can lose PGPASSWORD on bare metal and find none. The CORE
		// installers are unaffected — install_agent.sh reads no database at
		// all — so the agent converges either way. build_run_plugin_installers carries the password across
		// explicitly when the plane dispatches this on its own.
		$installers_runner = $full_site_dir . '/maintenance_scripts/install_tools/_plugin_installers_start.sh';
		if (file_exists($installers_runner)) {
			out_step('Running Host Installers');
			$runner_output = [];
			exec($root_prefix . 'bash ' . escapeshellarg($installers_runner) . ' ' . escapeshellarg($site_template) . ' 2>&1', $runner_output);
			echo nl2br(htmlspecialchars(implode("\n", $runner_output))) . "<br>\n";
			if (!$is_root) {
				// A browser upgrade cannot do the root half. On a box with the
				// host converger (specs/implemented/host_converger.md) root does
				// it within a minute from its own timer; on one without, say
				// so. The same tick covers a runner transcript that says it
				// waited out the runner lock and left the work to the holder:
				// the timer converges on the change the upgrade made.
				$has_converger = file_exists('/etc/systemd/system/joinery-host-converger.timer')
					|| file_exists('/etc/cron.d/joinery-host-converger');
				upgrade_echo($has_converger
					? "ℹ The host installers above ran without root; the host converger applies the root half (PHP extensions, host installers) within a minute. If the transcript above says the runner waited out the lock and left the work to another run, the same tick converges it.<br>"
					: "⚠ The host installers above ran without root and this machine has no host converger. On the host, once: sudo bash " . htmlspecialchars($full_site_dir) . "/maintenance_scripts/install_tools/install_host_converger.sh<br>");
			}
		}

		// Flush static page cache so new code's renders aren't masked by
		// pre-deploy cached pages. See specs/upgrade_pipeline_rename_gap.md.
		// The index stays: it holds whether the cache is on, and an entry
		// whose file is gone drops out on the next request for it.
		$cache_dir = $full_site_dir . '/cache/static_pages';
		if (is_dir($cache_dir)) {
			$cleared = 0;
			exec('find ' . escapeshellarg($cache_dir) . ' -mindepth 1 ! -name index.json ! -name .index.lock -delete 2>&1', $cache_out, $cache_exit);
			if ($cache_exit === 0) {
				if ($verbose) upgrade_echo("✓ Static page cache flushed<br>");
			} else {
				upgrade_echo("⚠ Static page cache flush failed (non-fatal)<br>");
			}
		}

		// Remove the rollback backup — upgrade succeeded, no longer needed.
		if (is_dir($backup_directory)) {
			exec('rm -rf ' . escapeshellarg($backup_directory) . ' 2>&1', $rm_out, $rm_exit);
			if ($rm_exit === 0) {
				if ($verbose) upgrade_echo("✓ Removed rollback backup (public_html_last)<br>");
			} else {
				upgrade_echo("⚠ Could not remove rollback backup (non-fatal): " . htmlspecialchars(implode(' ', $rm_out)) . "<br>");
			}
		}

		// Remove preserved failed-deployment trees (public_html_failed_*). A
		// rollback keeps the broken tree for diagnosis, but a completed newer
		// deploy ends that usefulness — and each tree parks a full site copy
		// on disk forever otherwise. Rollback safety lives in public_html_last.
		foreach (array_unique(array_merge(glob($full_site_dir . '/public_html_failed_*', GLOB_ONLYDIR) ?: array(),
				glob($deploy_root . '/public_html_failed_*', GLOB_ONLYDIR) ?: array())) as $old_failed_dir) {
			exec('rm -rf ' . escapeshellarg($old_failed_dir) . ' 2>&1', $fr_out, $fr_exit);
			if ($fr_exit === 0) {
				if ($verbose) upgrade_echo('✓ Removed preserved failed deployment: ' . htmlspecialchars(basename($old_failed_dir)) . '<br>');
			} else {
				upgrade_echo('⚠ Could not remove ' . htmlspecialchars(basename($old_failed_dir)) . ' (non-fatal)<br>');
			}
		}

		$GLOBALS['APPLY_RESULT']['outcome'] = 'completed';
		// Run by a self-update's re-exec: tell the parent the upgrade completed,
		// so its restore leaves the deployed files (self_update_cli_rerun).
		$deployed_mark = (string)getenv('JOINERY_UPGRADE_DEPLOYED_MARK');
		if ($deployed_mark !== '') {
			// A parent of an earlier release names it in uploads/, the web user's
			// folder: written under a name nobody could know, then moved over that
			// one, so a link under it is replaced and not followed.
			$mark_new = $deployed_mark . '.' . bin2hex(random_bytes(8));
			if (@file_put_contents($mark_new, (string)($decode_response['system_version'] ?? '') . "\n") === false
					|| !@rename($mark_new, $deployed_mark)) {
				@unlink($mark_new);
			}
		}
		if (!empty($GLOBALS['UPGRADE_SAME_VERSION'])) {
			upgrade_echo('<br><h2>✓ Reinstall Complete</h2>');
			upgrade_echo('Reinstalled version ' . $decode_response['system_version'] . ', the version already running: '
				. 'the upgrade source offers nothing newer.<br>');
		} else {
			upgrade_echo('<br><h2>✓ Upgrade Complete! [' . upgrade_elapsed() . ']</h2>');
			upgrade_echo('System upgraded to version: ' . $decode_response['system_version'] . '<br>');
		}
	}

	function is_dir_empty($dir) {
		if (!is_dir($dir)) {
			return true; // Non-existent directory is considered empty
		}
		$files = scandir($dir);
		if ($files === false) {
			return true; // Unable to read directory, treat as empty
		}
		$numfiles = count($files);
		if($numfiles == 0 || $numfiles == 2){
			return true;
		}
		else{
			return false;
		}
	}

	/**
	 * Get all installed extension names of a given type ('theme' or 'plugin'),
	 * regardless of their receives_upgrades flag.
	 *
	 * Used to build the download list: any locally-installed extension that the
	 * source has published will be downloaded. The staged manifest then decides
	 * whether to preserve or upgrade (copyPreservedToStaging). Reading the live
	 * manifest here would create a bootstrapping deadlock where a theme can never
	 * receive a receives_upgrades flag change via an upgrade package.
	 */
	function get_installed_extension_names($extension_dir, $type) {
		$names = [];
		foreach (glob($extension_dir . '/*/' . $type . '.json') as $json_file) {
			$names[] = basename(dirname($json_file));
		}
		return $names;
	}

	/**
	 * The themes or plugins this site has whose folder is not there, by the
	 * queries a container's start fetches by (_reconcile_upgradable_assets.sh).
	 */
	function extensions_with_files_missing($extension_dir, $type) {
		$names = [];
		try {
			$rows = DbConnector::get_instance()->get_db_link()->query($type === 'theme'
				? "SELECT thm_name FROM thm_themes WHERE thm_receives_upgrades = true AND thm_status IS DISTINCT FROM 'uninstalled' ORDER BY thm_name"
				: "SELECT plg_name FROM plg_plugins WHERE plg_receives_upgrades = true AND plg_status IS DISTINCT FROM 'uninstalled' ORDER BY plg_name");
			foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $name) {
				if ((string)$name !== '' && !is_dir($extension_dir . '/' . $name)) {
					$names[] = (string)$name;
				}
			}
		} catch (Throwable $e) {
			upgrade_echo("The {$type}s whose files are missing could not be listed, so none is fetched again: " . htmlspecialchars($e->getMessage()) . '<br>');
		}
		return $names;
	}

	/**
	 * What an upgrade downloads of one type, among what the source publishes:
	 * 'names' is all of it, those on disk and those whose files are missing,
	 * and 'missing' the latter. A plugin's records wait for its files
	 * (PluginManager::sync()), and a site whose active theme is missing cannot
	 * be upgraded without it.
	 */
	function extensions_to_download($extension_dir, $type, array $published_names) {
		$missing = array_values(array_intersect(extensions_with_files_missing($extension_dir, $type), $published_names));
		$here = array_values(array_intersect(get_installed_extension_names($extension_dir, $type), $published_names));
		return array('names' => array_merge($here, $missing), 'missing' => $missing);
	}

	/**
	 * @deprecated Use get_installed_extension_names() for the download list.
	 * Kept for callers that genuinely need to know the live receives_upgrades flag.
	 */
	function get_upgradable_extensions($extension_dir, $type) {
		$names = [];
		foreach (glob($extension_dir . '/*/' . $type . '.json') as $json_file) {
			$data = json_decode(file_get_contents($json_file), true);
			if (($data['receives_upgrades'] ?? false) === true) {
				$names[] = basename(dirname($json_file));
			}
		}
		return $names;
	}

	/**
	 * Get extensions of a given type ('theme' or 'plugin') marked is_system=true
	 * in their manifest. These must be present on every site for core functionality
	 * to work and are downloaded even if not currently installed, regardless of
	 * the local site's receives_upgrades setting.
	 */
	function get_system_required_extensions($extension_dir, $type) {
		$names = [];
		foreach (glob($extension_dir . '/*/' . $type . '.json') as $json_file) {
			$data = json_decode(file_get_contents($json_file), true);
			if (!empty($data['is_system'])) {
				$names[] = basename(dirname($json_file));
			}
		}
		return $names;
	}

	/**
	 * Enumerate published archive tarballs for a kind ('plugins'|'themes').
	 * Reads $archives_dir for files matching {name}-{version}.tar.gz and returns
	 * one entry per archive: ['name' => ..., 'version' => ..., 'url' => ...].
	 *
	 * Used by the ?serve-upgrade response to advertise which plugins/themes the
	 * source has published (had included_in_publish=true at publish time), so prod
	 * can download the full set without first consulting its own state. See
	 * specs/upgrade_pipeline_rename_gap.md.
	 */
	function get_published_archives($archives_dir, $url_subpath) {
		$out = [];
		if (!is_dir($archives_dir)) return $out;

		foreach (glob($archives_dir . '/*.tar.gz') ?: [] as $path) {
			$basename = basename($path, '.tar.gz');
			// Filename pattern is {name}-{version}; version may contain dots.
			// Split on the LAST hyphen so multi-word names (e.g. dns_filtering)
			// keep their underscores and version captures everything after the
			// final hyphen.
			$pos = strrpos($basename, '-');
			if ($pos === false) continue;
			$name    = substr($basename, 0, $pos);
			$version = substr($basename, $pos + 1);
			if ($name === '' || $version === '') continue;

			// The query names these bytes: an archive keeps its file name across
			// every release that leaves its version alone, and a cache in front
			// of this site (Cloudflare) would otherwise serve an earlier
			// release's copy, signed and logged under that release.
			$out[] = [
				'name'    => $name,
				'version' => $version,
				'url'     => LibraryFunctions::get_absolute_url('/static_files/' . $url_subpath . '/' . basename($path))
					. '?r=' . (int)@filemtime($path) . '.' . (int)@filesize($path),
			];
		}
		return $out;
	}

	/**
	 * Get detailed info about all installed extensions of a given type.
	 * $type is 'theme' or 'plugin'. Returns name-keyed metadata.
	 *
	 * `will_upgrade` is true when the source has published the extension AND the
	 * live manifest does not say receives_upgrades: false — a local fork is
	 * downloaded but then preserved (DeploymentHelper::preserveReason), so it
	 * does not upgrade. Pass $published_names as the list from the source's
	 * published-archives manifest. If omitted, falls back to the live flag alone.
	 */
	function get_installed_extension_info($extension_dir, $type, $published_names = null) {
		$published_set = ($published_names !== null) ? array_flip($published_names) : null;
		$info = [];
		foreach (glob($extension_dir . '/*/' . $type . '.json') as $json_file) {
			$data = json_decode(file_get_contents($json_file), true) ?: [];
			$name = basename(dirname($json_file));
			$receives_upgrades = $data['receives_upgrades'] ?? false;
			$will_upgrade = ($published_set !== null)
				? (isset($published_set[$name]) && $receives_upgrades !== false)
				: ($receives_upgrades === true);
			// Changed here since it was installed: the first file that
			// differs from its signed listing, '' when none does. Only a
			// package the deploy will replace needs the warning.
			$edited = '';
			if ($will_upgrade && class_exists('PackageSignature')) {
				$verdict = PackageSignature::editedSinceInstall(dirname($json_file));
				$edited = $verdict !== null ? (string)$verdict->file : '';
			}
			$info[$name] = [
				'name' => $name,
				'display_name' => $data['display_name'] ?? $name,
				'version' => $data['version'] ?? 'unknown',
				'receives_upgrades' => $receives_upgrades,
				'will_upgrade' => $will_upgrade,
				'edited' => $edited,
			];
		}
		ksort($info);
		return $info;
	}

	/**
	 * Download a set of extension archives into the stage directory.
	 * Each archive gives the one folder asked for, verified, or nothing
	 * (DeploymentHelper::downloadPackage()). Returns the names taken; appends
	 * per-item failures to $skipped_items by reference.
	 *
	 * @param string[]    $names           extension names to download
	 * @param array       $url_lookup      name => archive URL (from source's published_* manifest)
	 * @param string      $type            'theme' or 'plugin' (used in user-facing messages)
	 * @param string      $target_subdir   subdir under $stage_directory ('theme' or 'plugins')
	 * @param string      $stage_directory stage root
	 * @param string      $core_version    the staged core's release; an extension of a newer one ends the upgrade
	 * @param string[]   &$skipped_items   ref-appended skip messages
	 */
	function download_extension_set($names, $url_lookup, $type, $target_subdir, $stage_directory, $core_version, &$skipped_items) {
		$type_label = ucfirst($type);
		$taken = array();
		foreach (array_unique($names) as $name) {
			$url = $url_lookup[$name] ?? null;
			if (!$url) {
				$skipped_items[] = "{$type_label}: {$name} — no URL in source manifest";
				continue;
			}
			upgrade_echo("Downloading {$type}: {$name}...");
			flush();
			// Looked at in the folder it was unpacked in, not yet trusted: the
			// archive's own signed listing has to describe exactly this directory.
			$result = DeploymentHelper::downloadPackage($url, $stage_directory . '/' . $target_subdir, $name, dirname($stage_directory),
				function ($dir) use ($target_subdir, $type, $name, $core_version, $stage_directory) {
					upgrade_verify_staged($dir, 'public_html/' . $target_subdir . '/' . $name, $type . ' ' . $name);
					upgrade_refuse_newer_than_core($dir, $core_version, $type . ' ' . $name);
					return upgrade_refuse_other_copy($dir, $type, $stage_directory, $type . ' ' . $name);
				});
			if ($result['success']) {
				upgrade_echo(" ✓<br>");
				$taken[] = $name;
			} else {
				upgrade_echo(" ⚠ skipped (" . htmlspecialchars($result['error']) . ")<br>");
				$skipped_items[] = "{$type_label}: {$name} — " . $result['error'];
			}
		}
		return $taken;
	}

	/**
	 * Output theme/plugin status table (works for both CLI and web)
	 */
	function output_component_status($components, $type, $is_cli) {
		if (empty($components)) {
			if ($is_cli) {
				echo "No {$type}s installed.\n";
			} else {
				echo "No {$type}s installed.<br>";
			}
			return;
		}

		// 'will_upgrade' means: this component will be refreshed during upgrade.
		// For plugins, that's "installed" (has a plg_plugins row). For themes,
		// it tracks the on-disk receives_upgrades flag.
		if ($is_cli) {
			echo str_pad("Name", 25) . str_pad("Version", 12) . str_pad("Upgrades", 10) . "Status\n";
			echo str_repeat("-", 60) . "\n";
			foreach ($components as $info) {
				if ($info['will_upgrade'] && $info['edited'] !== '') {
					$status = '⚠ Edited here, will be replaced (' . $info['edited'] . ')';
				} elseif ($info['will_upgrade']) {
					$status = '✓ Will upgrade';
				} elseif ($info['receives_upgrades'] === false) {
					$status = '⊘ Local fork, preserved';
				} else {
					$status = '⊘ Skipped';
				}
				$upgrades = $info['receives_upgrades'] ? 'Yes' : 'No';
				echo str_pad($info['name'], 25) . str_pad($info['version'], 12) . str_pad($upgrades, 10) . $status . "\n";
			}
			echo "\n";
		} else {
			echo '<table style="border-collapse: collapse; width: 100%; margin: 10px 0; font-family: monospace;">';
			echo '<tr style="background-color: #f8f9fa; border-bottom: 2px solid #dee2e6;">';
			echo '<th style="padding: 8px; text-align: left; border: 1px solid #dee2e6;">Name</th>';
			echo '<th style="padding: 8px; text-align: left; border: 1px solid #dee2e6;">Version</th>';
			echo '<th style="padding: 8px; text-align: center; border: 1px solid #dee2e6;">Upgrades</th>';
			echo '<th style="padding: 8px; text-align: left; border: 1px solid #dee2e6;">Status</th>';
			echo '</tr>';
			foreach ($components as $info) {
				if ($info['will_upgrade'] && $info['edited'] !== '') {
					$row_style = 'background-color: #f8d7da;';
					$status = '<span style="color: #721c24;">⚠ Edited here, will be replaced ('
						. htmlspecialchars($info['edited']) . ')</span>';
				} elseif ($info['will_upgrade']) {
					$row_style = 'background-color: #d4edda;';
					$status = '<span style="color: #155724;">✓ Will upgrade</span>';
				} elseif ($info['receives_upgrades'] === false) {
					$row_style = 'background-color: #fff3cd;';
					$status = '<span style="color: #856404;">⊘ Local fork, preserved</span>';
				} else {
					$row_style = 'background-color: #fff3cd;';
					$status = '<span style="color: #856404;">⊘ Skipped</span>';
				}
				$upgrades = $info['receives_upgrades']
					? '<span style="color: #155724;">Yes</span>'
					: '<span style="color: #6c757d;">No</span>';
				echo '<tr style="' . $row_style . '">';
				echo '<td style="padding: 8px; border: 1px solid #dee2e6;">' . htmlspecialchars($info['name']) . '</td>';
				echo '<td style="padding: 8px; border: 1px solid #dee2e6;">' . htmlspecialchars($info['version']) . '</td>';
				echo '<td style="padding: 8px; text-align: center; border: 1px solid #dee2e6;">' . $upgrades . '</td>';
				echo '<td style="padding: 8px; border: 1px solid #dee2e6;">' . $status . '</td>';
				echo '</tr>';
			}
			echo '</table>';
		}
	}

?>
