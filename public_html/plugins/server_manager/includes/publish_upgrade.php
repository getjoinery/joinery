<?php
/** @joinery-admin level=8 */
	$is_cli = php_sapi_name() === 'cli';

	if ($is_cli) {
		// CLI bootstrap: load core dependencies manually (session/AdminPage not available)
		require_once(__DIR__ . '/../../../includes/PathHelper.php');
		require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
		require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
		require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
		require_once(PathHelper::getIncludePath('data/upgrades_class.php'));
		// The Server Manager plugin is off on this site: its classes do not
		// resolve, and a publish would stop part-way on the first one it names.
		if (!class_exists('PublishTestGate')) {
			fwrite(STDERR, "publish_upgrade: the Server Manager plugin is not active on this site, so nothing can be published from it\n");
			exit(1);
		}
	} else {
		// Web: PathHelper, Globalvars, SessionControl are pre-loaded
		require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
		require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
		require_once(PathHelper::getIncludePath('data/upgrades_class.php'));
	}

	$settings = Globalvars::get_instance();
	$baseDir = $settings->get_setting('baseDir');
	$site_template = $settings->get_setting('site_template');
	$full_site_dir = $baseDir.$site_template;

	// Resolved here, in the scope that owns $full_site_dir, so the log helpers
	// below never have to assume this file was included at global scope.
	$GLOBALS['publish_log_dir'] = $full_site_dir . '/logs/publish';
	// When this run began, so a root run can tell the files it created from
	// the ones it found. See publish_adopt_created_files().
	$GLOBALS['publish_started_at'] = time();

	// =====================================================
	// CLI MODE: parse arguments and populate $_REQUEST
	// Usage: php publish_upgrade.php [major.minor] ["release notes"]
	// If version omitted, auto-detects next minor version.
	// =====================================================
	if ($is_cli) {
		$cli_args = array_slice($argv, 1);

		// Parse version argument (e.g. "3.27" or "3" "27")
		$cli_major = null;
		$cli_minor = null;
		$cli_patch = null;
		$cli_notes = '';

		if (!empty($cli_args[0]) && preg_match('/^\d+\.\d+(\.\d+)?$/', $cli_args[0])) {
			// Strictly numeric dotted version — anything else with a dot
			// ("install.sh fixed...") is release notes, not a version.
			$parts = explode('.', $cli_args[0], 3);
			$cli_major = $parts[0];
			$cli_minor = $parts[1] ?? null;
			$cli_patch = $parts[2] ?? null;
			$cli_notes = $cli_args[1] ?? 'CLI publish';
		} elseif (!empty($cli_args[0]) && is_numeric($cli_args[0])) {
			$cli_major = $cli_args[0];
			$cli_minor = $cli_args[1] ?? null;
			$cli_patch = $cli_args[2] ?? null;
			$cli_notes = $cli_args[3] ?? 'CLI publish';
		} else {
			$cli_notes = $cli_args[0] ?? 'CLI publish';
		}

		// A site running exactly what upstream delivered has authored nothing,
		// so it does not choose its release number: it serves what it runs,
		// under the number that arrived with it. Handled BEFORE the
		// auto-detect block below, because an explicitly supplied version
		// skips that block entirely — and the documented relay workflow used
		// to ask the operator to supply one by hand, which is a number
		// nothing then checked against the code being published.
		if (($nothing = DeploymentHelper::nothingToPublishText()) !== '') {
			echo $nothing . " Nothing has been written.\n";
			exit(1);
		}
		if (!DeploymentHelper::mayMintReleaseVersion()) {
			require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
			$running = LibraryFunctions::get_joinery_version();
			if (!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', (string)$running, $rm)) {
				echo "This deployment republishes the version it is running -- but that version could not be read.\n";
				exit(1);
			}
			$asked = ($cli_major !== null && $cli_minor !== null && $cli_patch !== null)
				? $cli_major . '.' . $cli_minor . '.' . $cli_patch : null;
			if ($asked !== null && $asked !== $running) {
				echo "Refusing to publish {$asked} from a deployment that is running {$running}.\n";
				echo "This site is running exactly what upstream delivered ({$running}), so it serves what it\n";
				echo "received rather than authoring new work. Publishing {$asked} here would mint a number for\n";
				echo "a tree this site did not write, and the authoring site would later mint that same number\n";
				echo "from a different tree.\n";
				echo "Upgrade this site first if you meant to serve newer code. Nothing has been written.\n";
				exit(1);
			}
			if ($asked === null) {
				echo "Republishing {$running} -- this deployment is running exactly what it received, not new work.\n";
			}
			$cli_major = $rm[1];
			$cli_minor = $rm[2];
			$cli_patch = $rm[3];
		}

		// Auto-detect next version if not specified. Prefer the VERSION file as source of
		// truth (it's authoritative for "what's currently published"); fall back to the
		// last upg_upgrades row if VERSION doesn't exist yet.
		if ($cli_major === null || $cli_minor === null || $cli_patch === null) {
			require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
			$current = LibraryFunctions::get_joinery_version();

			if ($current !== '' && preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $current, $m)) {
				// A VERSION with no release row names a release that was prepared
				// and not yet published: the previous publish wrote it, refused
				// because the tree was not committed, and the owner has since
				// committed it (specs/release_transparency.md D1). Publish THAT
				// version; bumping again would mint a number for every retry.
				$prepared = new MultiUpgrade(
					array('major_version' => $m[1], 'minor_version' => $m[2], 'patch_version' => $m[3]), array(), 1);
				$prepared->load();
				// A number upstream delivered is spent, whatever the rows here
				// say: a box that becomes the origin was installed from the one
				// before it and may hold no row for the release it runs.
				$next_patch = DeploymentHelper::nextReleasePatch((int)$m[3], $prepared->count() > 0,
					(string)Globalvars::get_instance()->get_setting('upgrade_received_version'), $current);
				$spent = $next_patch !== (int)$m[3];
				$cli_major = $cli_major ?? $m[1];
				$cli_minor = $cli_minor ?? $m[2];
				$cli_patch = $cli_patch ?? $next_patch;
				// A number whose statement reached the public log is spent even
				// when its publish failed after logging: one number, one
				// statement (ReleaseLogEntry).
				while (class_exists('ReleaseLogEntry') && ReleaseLogEntry::versionLogged("{$cli_major}.{$cli_minor}.{$cli_patch}")) {
					echo "{$cli_major}.{$cli_minor}.{$cli_patch} was logged publicly by a publish that did not finish, so it is not used again.\n";
					$cli_patch++;
				}
				if (!$spent && "{$cli_major}.{$cli_minor}.{$cli_patch}" === $current) {
					echo "VERSION names {$current}, which has no release yet: publishing it rather than the next number.\n";
				}
			} else {
				$latest = new MultiUpgrade(array(), array('upgrade_id' => 'DESC'), 1);
				$latest->load();
				if ($latest->count() > 0) {
					$last = $latest->get(0);
					$cli_major = $cli_major ?? $last->get('upg_major_version');
					$cli_minor = $cli_minor ?? $last->get('upg_minor_version');
					$cli_patch = $cli_patch ?? ($last->get('upg_patch_version') + 1);
					while (class_exists('ReleaseLogEntry') && ReleaseLogEntry::versionLogged("{$cli_major}.{$cli_minor}.{$cli_patch}")) {
						$cli_patch++;
					}
				} else {
					$cli_major = $cli_major ?? 0;
					$cli_minor = $cli_minor ?? 8;
					$cli_patch = $cli_patch ?? 1;
				}
			}
		}

		$_REQUEST['version_major'] = $cli_major;
		$_REQUEST['version_minor'] = $cli_minor;
		$_REQUEST['version_patch'] = $cli_patch;
		$_REQUEST['release_notes'] = $cli_notes;
	}

	if ($is_cli) {
		$session = null;
	} else {
		// Its header is the gate: the router checks it on /admin/server_manager/publish.
		$session = SessionControl::get_instance();
	}

	// Increase execution time for large zip file creation (5 minutes)
	set_time_limit(300);

	// Keep a durable record of this run. Registered before any work so that an
	// early exit or a fatal is logged as faithfully as a clean finish — those
	// are the runs whose explanation is otherwise lost with the terminal.
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/PublishLog.php'));
	PublishLog::start($GLOBALS['publish_log_dir']);
	register_shutdown_function(function () use ($full_site_dir) {
		// Adopt before the log is written so the count is in the log, then
		// once more for the log file itself, which a root run has just created.
		publish_adopt_created_files($full_site_dir, $GLOBALS['publish_started_at']);
		PublishLog::write(error_get_last());
		publish_adopt_created_files($full_site_dir, $GLOBALS['publish_started_at'], false);
	});

	/**
	 * A root run leaves nothing root-owned behind.
	 *
	 * A publish runs as root when it is a job of this management node's own
	 * agent, and root is the one reader of the signing key. Every file it
	 * creates in the tree — release archives, the agent bundle, publish logs,
	 * the re-signed manifests, the install SQL — would otherwise belong to
	 * root, and the web tier and the deploy user could read but never replace
	 * or remove them: retention could not reclaim an archive, the next
	 * hand publish as user1 could not overwrite the manifest. So before it
	 * exits, a root run gives every file and directory it CREATED the owner
	 * and group of that file's parent directory. Files it rewrote keep their
	 * owner (a rewrite keeps the inode). No configuration: the parent already
	 * says who owns the tree. config/ is left alone, because the one root-only
	 * file in the tree lives there on purpose.
	 *
	 * "Created by this run" is: owned by root, and newer than the run's start.
	 * Parents are adopted before their children so a new directory's files
	 * take the owner the directory has just been given.
	 */
	function publish_adopt_created_files($site_root, $started_at, $record = true) {
		if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
			return 0;
		}
		$cmd = sprintf(
			'find %s -xdev \( -type f -o -type d \) -user root -newermt %s -not -path %s -not -path %s 2>/dev/null',
			escapeshellarg($site_root),
			escapeshellarg('@' . (int)($started_at - 1)),
			escapeshellarg($site_root . '/config'),
			escapeshellarg($site_root . '/config/*')
		);
		$paths = [];
		exec($cmd, $paths);
		$paths = array_filter(array_map('trim', $paths));
		usort($paths, function ($a, $b) { return strlen($a) - strlen($b); });
		$adopted = 0;
		foreach ($paths as $path) {
			if ($path === $site_root) {
				continue;
			}
			$parent = dirname($path);
			$uid = fileowner($parent);
			$gid = filegroup($parent);
			if ($uid === false || $gid === false || $uid === 0) {
				continue;
			}
			if (@chown($path, $uid) && @chgrp($path, $gid)) {
				$adopted++;
			}
		}
		if ($adopted > 0 && $record) {
			PublishLog::record("Root run: {$adopted} created path(s) given their parent directory's owner.");
		}
		return $adopted;
	}

	// Output helper: strips HTML for CLI, flushes for web
	function publish_output($text) {
		global $is_cli;
		$plain = strip_tags(str_replace(['<br>', '<br />', '<br/>'], "\n", $text));
		PublishLog::record($plain);
		if ($is_cli) {
			echo $plain . "\n";
		} else {
			echo nl2br(htmlspecialchars($text)) . "<br>\n";
			flush();
		}
	}

	// Handle delete request - process before rendering page. A button (POST):
	// a link is a GET any other site can make the browser follow.
	if(($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['delete']) && is_numeric($_POST['delete'])){
		$delete_id = intval($_POST['delete']);
		$upgrade_to_delete = new Upgrade($delete_id, TRUE);

		if($upgrade_to_delete->key){
			// Get the archive filename before deleting
			$archive_filename = $upgrade_to_delete->get('upg_name');
			$archive_path = $full_site_dir.'/static_files/'.$archive_filename;

			// Delete the archive file if it exists
			if(file_exists($archive_path)){
				unlink($archive_path);
			}

			// Delete the database record using permanent_delete
			$version_string = $upgrade_to_delete->get('upg_major_version').'.'.$upgrade_to_delete->get('upg_minor_version').'.'.$upgrade_to_delete->get('upg_patch_version');
			$upgrade_to_delete->permanent_delete();

			// Store success message in session and redirect to clean URL
			$page_regex = '/\/utils\/publish_upgrade/';
			$session->save_message(new DisplayMessage(
				'Upgrade version ' . $version_string . ' has been deleted.',
				'Success',
				$page_regex,
				DisplayMessage::MESSAGE_ANNOUNCEMENT,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
			header('Location: /admin/server_manager/publish');
			exit;
		}
	}

	if(isset($_REQUEST['version_major']) && isset($_REQUEST['version_minor']) && isset($_REQUEST['version_patch'])){

		$version_major = $_REQUEST['version_major'];
		$version_minor = $_REQUEST['version_minor'];
		$version_patch = $_REQUEST['version_patch'];
		$verbose = isset($_GET['verbose']) ? true : false;

		// The three parts become archive and directory names below, so each is
		// a plain number or nothing is written: a part carrying a slash or ".."
		// would name a path outside the release directories.
		foreach (array($version_major, $version_minor, $version_patch) as $part) {
			if (!ctype_digit((string)$part) || strlen((string)$part) > 6) {
				publish_output('A version is three whole numbers, such as 0.8.537. Nothing has been written.');
				exit(1);
			}
		}

		// Same rule as the CLI path: a site running exactly what upstream
		// delivered serves what it runs. The form below offers only the
		// running version, so reaching here with a different one means the
		// field was edited or the POST was hand-made.
		if (($nothing = DeploymentHelper::nothingToPublishText()) !== '') {
			publish_output($nothing . ' Nothing has been written.');
			exit(1);
		}
		if (!DeploymentHelper::mayMintReleaseVersion()) {
			require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
			$running = LibraryFunctions::get_joinery_version();
			$asked = $version_major . '.' . $version_minor . '.' . $version_patch;
			if ($asked !== $running) {
				publish_output("Refusing to publish {$asked} from a deployment that is running {$running}. "
					. 'This site is running exactly what upstream delivered, so it republishes what it '
					. 'received rather than minting a number for a tree it did not write. Upgrade this site '
					. 'first if you meant to serve newer code. Nothing has been written.');
				exit(1);
			}
		}

		// Check if this version already exists in the database
		$existing = new MultiUpgrade(
			array('major_version' => $version_major, 'minor_version' => $version_minor, 'patch_version' => $version_patch),
			array(),
			1
		);
		$existing->load();

		if ($existing->count() > 0) {
			publish_output("Version {$version_major}.{$version_minor}.{$version_patch} already exists. Please use a different version number.");
			exit(1);
		}
		// Every number up to the one upstream delivered here is spent too,
		// though this site may hold no row for it: a box that becomes the
		// origin was installed from the one before it, which minted them all.
		// A site that republishes is asked for exactly the delivered number,
		// above, and is not stopped here.
		if (DeploymentHelper::mayMintReleaseVersion() && DeploymentHelper::atOrBelowDelivered(
				Globalvars::get_instance()->get_setting('upgrade_received_version'),
				"{$version_major}.{$version_minor}.{$version_patch}")) {
			publish_output("Version {$version_major}.{$version_minor}.{$version_patch} already exists. Please use a different version number.");
			exit(1);
		}
		// One number, one public statement: a version whose statement was logged
		// by a publish that then failed is spent (ReleaseLogEntry).
		if (class_exists('ReleaseLogEntry') && ReleaseLogEntry::versionLogged("{$version_major}.{$version_minor}.{$version_patch}")) {
			publish_output("Version {$version_major}.{$version_minor}.{$version_patch} was already written to the public log by a publish that did not finish. "
				. 'A number is logged once; publish the next one.');
			exit(1);
		}

		// Use form-provided version consistently for both archive and SQL filenames
		$version = $version_major . '.' . $version_minor . '.' . $version_patch;
		PublishLog::setVersion($version);

		// Downgrade guard: refuse if the new version is less than what's in VERSION. Cheap
		// safeguard against accidentally re-publishing a lower number than the file already
		// has (e.g. someone bumped it manually out-of-band).
		require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
		$current_version = LibraryFunctions::get_joinery_version();
		if ($current_version !== '' && version_compare($version, $current_version, '<')) {
			publish_output("Refusing to publish {$version} — VERSION file is already at {$current_version}. Publish a higher version or update the VERSION file first.");
			exit(1);
		}

		// =====================================================
		// License preflight
		// =====================================================
		// Every install performed by the published one-liner gets its license
		// text from the archive and nowhere else, so a release without one ships
		// code nobody has been told the terms for. Checked here, alongside the
		// agent guard, because nothing has been written to the tree yet.
		// Two legitimate homes, because a publisher is not always a checkout.
		// A development tree keeps LICENSE.md at the site root, beside
		// public_html. A deployed site — and getjoinery, the release-serving
		// site, is one — has it INSIDE public_html, because that is where the
		// archive puts it and `upgrade.php` swaps public_html alone. Checking
		// only the site root meant a deployed publisher could never satisfy this
		// guard, however correctly it had been upgraded.
		$license_candidates = array(
			$full_site_dir . '/LICENSE.md',
			$full_site_dir . '/public_html/LICENSE.md',
		);
		$license_source = '';
		foreach ($license_candidates as $candidate) {
			if (is_file($candidate) && trim((string)file_get_contents($candidate)) !== '') {
				$license_source = $candidate;
				break;
			}
		}
		if ($license_source === '') {
			publish_output("\nRefusing to publish {$version} — LICENSE.md is missing or empty.");
			publish_output("Looked in: " . implode(', ', $license_candidates));
			publish_output("Every archive carries the license text. Nothing has been written.");
			exit(1);
		}
		publish_output("License present at {$license_source}");

		// The business license travels the same way, from beside whichever
		// LICENSE.md was found. Not a publish blocker — a site serves fine
		// without it — but when the tree has it, every install carries the terms
		// a business buyer is asked to agree to.
		$business_source = '';
		$business_candidate = dirname($license_source) . '/LICENSE-BUSINESS.md';
		if (is_file($business_candidate) && trim((string)file_get_contents($business_candidate)) !== '') {
			$business_source = $business_candidate;
		}

		// =====================================================
		// Guard: the tree must pass the deploy tier
		// =====================================================
		// Before anything is written, the code runs the `deploy` tier: every
		// deployable file compiles, the core
		// classes load, the database answers, the manifests parse, the site
		// answers over HTTP. Seconds, all reads, runs on any machine; it is the
		// same tier a node runs after the swap. The development tiers are not
		// a publish precondition: they are the developer's working loop and
		// pre-checkin gate (docs/testing.md), and this publisher is root on the
		// local job queue, where their sandboxes do not hold.
		//
		// A failure refuses the release. There is no flag to skip this: a
		// release that cannot pass its own tests is exactly the one the gate is
		// for, and the fix is the failing test or the failing code, not the gate.
		//
		// Where this site has a release staging site
		// (maintenance_scripts/dev_tools/setup_release_staging.sh), the tier runs
		// there instead, once the commit has been copied out below: on the code
		// that ships, through Apache, not on a working tree another session may
		// have left half-edited. Without one, it runs on this tree, here.
		$staging_dir = DeploymentHelper::mayMintReleaseVersion() ? publish_release_staging($full_site_dir) : null;
		if ($staging_dir === null) {
			publish_deploy_gate($full_site_dir . '/public_html/tests/run.php', $version, 'this tree');
		}

		// A site running exactly what upstream delivered republishes that
		// release rather than its own tree: every archive is built from the
		// files its received, signed manifest lists, each checked as it is
		// copied (TreeManifestPublisher::republish_artifact()), and nothing is
		// rebuilt or regenerated first. A rebuild would only write bytes the
		// manifest does not list, and the check would refuse them.
		$republish = !DeploymentHelper::mayMintReleaseVersion();
		if ($republish) {
			publish_output("\nThis site republishes the release it received: every archive is built from its signed manifest, file for file.");
		}

		// =====================================================
		// The owner's work is committed and public (D1)
		// =====================================================
		// Checked before anything is written. What the owner changed has to be
		// committed and pushed by the owner; what this publish writes (VERSION,
		// the install SQL, version bumps, rebuilt binaries) it commits and
		// pushes itself, below, once it has written it. Leftovers of an earlier
		// run that stopped are publish's own files and are written again.
		// Taken before the commits are fixed: every commit public by now is in
		// this release (publish_require_committed() refuses a checkout the
		// public remote is ahead of, and refuses again below if one lands
		// while the publish runs). The statement carries it as published_at,
		// and a site reads it to know what the release shipped (ReleasedCards).
		$commits_fixed_at = time();
		$base_commits = array('core' => null, 'agent' => null);
		if (!$republish) {
			$base_commits = publish_require_committed(publish_release_repos($full_site_dir), $version, false);
		}

		// =====================================================
		// The release is built from the commit, not the working tree
		// =====================================================
		// Everything that ships is read from a build directory holding the
		// commit's shipping paths plus what publish builds itself
		// (ReleaseCommit::exportTree()), never from this working tree, so an
		// edit another session has not committed is simply not in the release.
		// This first copy is of the commit just checked; it decides the
		// version bumps and feeds the support bundle. Once publish has
		// committed its own files, a second copy, of that release commit, is
		// what the archives are cut from. A republishing site builds from the
		// files its received manifest lists instead, and needs neither.
		$build_root = $full_site_dir;
		$build_ships = null;
		if (!$republish) {
			list($build_root, $build_ships) = publish_build_tree($full_site_dir, $base_commits['core'], $version);
		}
		if ($staging_dir !== null) {
			publish_fill_staging($build_root, $staging_dir, $version);
			publish_deploy_gate($staging_dir . '/public_html/tests/run.php', $version,
				'the release staging site ' . $staging_dir . ', holding commit ' . substr((string)$base_commits['core'], 0, 12));
		}

		// =====================================================
		// Guard: a release must be able to deliver its default bundles
		// =====================================================
		// install_bundles.json names the plugins a fresh install turns on, and a
		// fresh install downloads them from this site's published archives. The
		// promise and the delivery lived in two files that never checked each
		// other, so a bundle could name a plugin this site had never heard of and
		// every install from the release would come up without it, silently.
		//
		// Checked before anything is written, like the license check: a publish
		// that cannot keep its promise should stop while stopping is still free.
		// The condition tested is the one that decides whether an archive gets
		// built at all -- present in the release, not excluded, not deprecated --
		// read from the build directory, which is what ships: a plugin directory
		// sitting uncommitted in the working tree is not in the release.
		// specs/publish_delivers_what_it_promises.md
		$bundles_file = $build_root . '/public_html/install_bundles.json';
		if (is_readable($bundles_file)) {
			$bundle_data = json_decode((string)file_get_contents($bundles_file), true);
			$undeliverable = [];

			if (is_array($bundle_data)) {
				foreach ($bundle_data as $bundle_name => $definition) {
					// Underscore keys are notes to whoever edits the file.
					if (strpos((string)$bundle_name, '_') === 0 || !is_array($definition)) {
						continue;
					}
					foreach (($definition['plugins'] ?? []) as $wanted_plugin) {
						$manifest_path = $build_root . '/public_html/plugins/' . $wanted_plugin . '/plugin.json';
						if (!is_readable($manifest_path)) {
							$undeliverable[] = "{$bundle_name} needs {$wanted_plugin}, which is not on this site";
							continue;
						}
						$manifest = json_decode((string)file_get_contents($manifest_path), true);
						if (!is_array($manifest)) {
							$undeliverable[] = "{$bundle_name} needs {$wanted_plugin}, whose plugin.json is unreadable";
						} elseif (($manifest['included_in_publish'] ?? true) === false) {
							$undeliverable[] = "{$bundle_name} needs {$wanted_plugin}, which sets included_in_publish=false";
						} elseif (!empty($manifest['deprecated'])) {
							$undeliverable[] = "{$bundle_name} needs {$wanted_plugin}, which is marked deprecated";
						}
					}
				}
			}

			if (!empty($undeliverable)) {
				publish_output("\nRefusing to publish {$version} — a default bundle names a plugin this release cannot carry:");
				foreach ($undeliverable as $gap) {
					publish_output("  - {$gap}");
				}
				publish_output("\nEvery install from this release would come up without it.");
				publish_output("Commit the plugin directory under public_html/plugins/ and publish again; it does");
				publish_output("not need to be installed or activated on this site, only committed.");
				publish_output("Nothing has been written.");
				exit(1);
			}
		}

		// A published plugin's own libraries (specs/plugin_own_vendor.md):
		// built as the platform requires, fresh against the plugin's own
		// lock, and never one library at two builds, against core's lock or
		// another published plugin. Asked before anything is written.
		$vendor_refusals = publish_plugin_vendor_refusals($build_root, $full_site_dir);
		if (!empty($vendor_refusals)) {
			publish_output("\nRefusing to publish {$version} — a plugin's own vendor/ is not ready:");
			foreach ($vendor_refusals as $line) {
				publish_output("  - {$line}");
			}
			publish_output("\nFix it in the plugin folder, commit, and publish again. Nothing has been written.");
			exit(1);
		}


		// =====================================================
		// The public log this release will be written to
		// =====================================================
		// Every release this site authors is logged on Sigstore's public Rekor
		// log before it ships, as one signed release statement (spec
		// release_transparency, D4). Asked here, before anything is written: a
		// log that cannot be reached, or a log whose key nodes do not hold, is a
		// reason to publish nothing, and its refusal says which key file to add
		// so that it can go into the same commit as the release.
		//
		// A republishing site writes no statement: the one it received is a
		// listed file in every archive, carried like any other. Nor does a site
		// that cannot sign its own manifests, since the statement goes into them.
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/AgentDistPublisher.php'));
		//
		// A fork that does not use the public log lists no statement key and
		// no log key in its repository (release_keys/README.md): its agent is
		// built holding neither, so its nodes never require the log, and its
		// releases are signed and not logged.
		$signs_own_tree = !$republish && TreeManifestPublisher::signsItsOwnTree($full_site_dir);
		$lists_log_keys = ReleaseLogClient::repoLogKeys($full_site_dir) !== array()
			|| ReleaseLogClient::repoStatementKeys($full_site_dir) !== array();
		$logs_release = $signs_own_tree && $lists_log_keys;
		// Once a release from here is logged, every node requires the log, so
		// a release that would not be logged is one every node refuses. Say so
		// now rather than ship it (release_key_rotation rehearsal B3).
		if (!$republish && !$logs_release && ReleaseStatementPublisher::previous() !== null) {
			if ($signs_own_tree) {
				publish_output("\nRefusing to publish {$version} — this repository lists no statement key and no log key "
					. '(' . ReleaseLogClient::KEYS_DIR . '/statement, ' . ReleaseLogClient::KEYS_DIR . '/log), so the release would not be logged, '
					. 'and every node requires the log since this site logged its first release. Put the key files back and publish again. '
					. 'Nothing has been written.');
				exit(1);
			}
			publish_output("\nRefusing to publish {$version} — this site cannot sign its own manifests now: its key "
				. '(config/agent_signing_key) neither built the agent bundle it ships nor is trusted by it. The release would carry '
				. 'no release statement, and every node requires one since this site logged its first release. Nothing has been written.');
			exit(1);
		}
		$previous_statement = null;
		$statement_key = null;
		$log_client = null;
		$log_shard = null;
		if ($logs_release) {
			publish_output("\nAsking Sigstore which public log this release goes to...");
			$unfinished = ReleaseStatementPublisher::unfinished();
			if ($unfinished) {
				publish_output("\nRefusing to publish {$version} — release " . implode(', ', $unfinished) . ' carries no release statement, though an earlier release was logged.');
				publish_output('That is a publish that stopped between logging its statement and recording it. Its archives may be installable, so the');
				publish_output('keys nodes hold cannot be known from here. Delete that release on the Publish page (its log entry stays on record in');
				publish_output('rle_release_log_entries, and its number is not used again), then publish. Nothing has been written.');
				exit(1);
			}
			try {
				$previous_statement = ReleaseStatementPublisher::previous();
				$held_keys = ReleaseStatementPublisher::held($previous_statement);
				$log_client = new ReleaseLogClient(ReleaseLogClient::repoLogKeys($full_site_dir), $held_keys['log']);
				$log_shard = $log_client->discover();
				$statement_key = ReleaseStatementPublisher::statementKey($full_site_dir, $previous_statement);
			} catch (Exception $e) {
				publish_output("\nRefusing to publish {$version} — this release cannot be logged: " . $e->getMessage() . '.');
				publish_output('A release missing from the public log is one nodes are built to refuse, so none is published without it. Nothing has been written.');
				exit(1);
			}
			publish_output("Public log: {$log_shard['origin']}" . ($log_shard['ahead'] ? ' (next, pinned: ' . implode(', ', $log_shard['ahead']) . ')' : ''));
			foreach ($log_shard['waiting'] as $waiting) {
				publish_output("Sigstore lists a future log, {$waiting['origin']}, from " . gmdate('Y-m-d', $waiting['start'])
					. ', but has not published its key yet. Its key must ship in a release before then; the Watch Release Log incident tracks it.');
			}
			if ($log_shard['genesis']) {
				publish_output('This is the first logged release (genesis): nodes take its keys on first install, as they take the release key.');
			}
			publish_output('Release statement key: ' . substr(TransparencyProof::keyId($statement_key['der']), 0, 12)
				. ($statement_key['listed'] !== null ? ' — its public half was written to ' . $statement_key['listed'] . ' to be committed with this release' : ''));
		} elseif ($signs_own_tree) {
			publish_output("\nRelease statement: not written — this repository lists no statement key and no log key, so its releases are signed and not logged.");
		} elseif (!$republish) {
			publish_output("\nRelease statement: not written — this site cannot sign its own manifests, so it carries the ones it received.");
		}

		// =====================================================
		// Bundle the management agent artifact (release channel)
		// =====================================================
		// Runs here — before the VERSION file, the core archive, the release
		// row or any plugin archive — because a bundle this box owed and could
		// not build is a reason to publish nothing at all. Refusing at this
		// point leaves the tree exactly as it was found.
		//
		// agent_dist is CORE now, so it rides the core archive (the core rsync
		// excludes only theme/* and plugins/*) and no longer touches any plugin's
		// tree hash — which also ends the churn where every agent rebuild
		// auto-bumped server_manager's version.
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/AgentDistPublisher.php'));
		if ($republish) {
			$received_agent = AgentDistPublisher::readManifest($full_site_dir . '/public_html/agent_dist');
			$agent_bundle = array(
				'status'          => AgentDistPublisher::STATUS_CARRIED,
				'message'         => 'Agent artifact: carried as received',
				'source_version'  => null,
				'bundled_version' => is_array($received_agent) ? ($received_agent['version'] ?? null) : null,
			);
			publish_output("Agent artifact: carried as received (v" . ($agent_bundle['bundled_version'] ?: 'none') . ")");
		} else {
			publish_output("Bundling management agent artifact...");
			// Built from a copy of the agent source's commit, like the core:
			// an uncommitted edit in the agent source is not compiled in.
			$agent_bundle = AgentDistPublisher::publish($full_site_dir, 'publish_output',
				array('dir' => publish_agent_build_tree($base_commits['agent'], $version), 'commit' => $base_commits['agent']));
		}

		if ($agent_bundle['status'] === AgentDistPublisher::STATUS_FAILED) {
			publish_output("\nRefusing to publish {$version} — the agent bundle is at v"
				. ($agent_bundle['bundled_version'] ?: 'none')
				. " but this box has agent source at v" . ($agent_bundle['source_version'] ?: '?')
				. ", and the rebuild failed. Publishing now would ship an agent known to be stale.");
			publish_output("Fix the agent build and publish again. Nothing has been written.");
			exit(1);
		}

		// The keys the release statement will name are the keys the bundle
		// manifest gives nodes: one source (release_keys/), checked here while
		// nothing else has been written.
		$keys_installed = null;
		$keys_authority = null;
		if ($logs_release) {
			$keys_installed = AgentDistPublisher::repoKeyLists($full_site_dir);
			// The keys allowed to change the trusted set next, and whether this
			// release may change it (specs/release_key_rotation.md R1): refused
			// here, before the log, since every node would refuse it after.
			try {
				$keys_authority = AgentDistPublisher::repoAuthority($full_site_dir);
				ReleaseStatementPublisher::assertMayChangeSet($previous_statement, $keys_installed, $keys_authority,
					AgentDistPublisher::ensureKeys($full_site_dir . '/config')['public_b64'], $statement_key['der']);
			} catch (Exception $e) {
				publish_output("\nRefusing to publish {$version} — " . $e->getMessage() . '. Nothing has been written.');
				exit(1);
			}
			$bundle_manifest = AgentDistPublisher::readManifest($full_site_dir . '/public_html/agent_dist');
			foreach ($keys_installed as $list => $keys) {
				if (($bundle_manifest[$list] ?? null) !== $keys) {
					publish_output("\nRefusing to publish {$version} — agent_dist/manifest.json's {$list} is not release_keys/ in this tree"
						. " ({$agent_bundle['message']}), so the keys nodes would be given are not the keys the release statement names.");
					publish_output('Fix the agent bundle and publish again. Nothing else has been written.');
					exit(1);
				}
			}
		}

		// =====================================================
		// Cross-compile the Go programs plugins ship prebuilt
		// =====================================================
		// The machines that run them have no compiler: a relay installs the
		// mailbox plugin's relay sealer from provisioning/bin/relay-sealer-<uname -m>,
		// a server installs the mail_apps gateway from
		// provisioning/bin/mail-gateway-<uname -m>. The publish is the only place
		// that has the source and knows a release is being cut, so it builds them
		// (GoBinaryPublisher::PLUGIN_PUBLISHERS lists them).
		//
		// Runs HERE, before the plugin loop, because each bin/ lives inside its
		// plugin's tree: the binaries must be on disk in time to be hashed by
		// component_tree_hash, covered by the plugin's signed RELEASE_MANIFEST,
		// and tarred with the plugin.
		//
		// A failure REFUSES the release, like a stale agent and unlike a stale
		// support bundle. There is no degraded mode to fall back to: a plugin
		// shipped without its binaries is one whose installer stops on the first
		// machine that runs it, and that failure would surface on a customer's
		// machine rather than here.
		if (!$republish) {
			foreach (GoBinaryPublisher::pluginPublishers() as $go_publisher) {
				publish_output('Building ' . $go_publisher::LABEL . ' binaries...');
				$go_built = $go_publisher::publish($full_site_dir, 'publish_output');
				if ($go_built['status'] === GoBinaryPublisher::STATUS_FAILED) {
					publish_output("\nRefusing to publish {$version} — " . $go_publisher::BIN_SUBDIR . '/'
						. $go_publisher::BINARY . '-<arch> ships with its plugin, and the build failed. Publishing now '
						. 'would ship an installer with nothing for it to install.');
					publish_output('Fix the ' . $go_publisher::LABEL . ' build and publish again. Nothing has been written.');
					exit(1);
				}
			}
		}

		// =====================================================
		// Cross-compile the parser jail's launcher into install_tools
		// =====================================================
		// Every node consumes a prebuilt launcher: install_parser_jail.sh copies
		// bin/joinery-jail-<uname -m> to /usr/local/sbin setuid root at the
		// platform's root moments (specs/parser_jail.md). The source ships in
		// maintenance_scripts/install_tools/joinery_jail, so the publish is the
		// place that builds it, before the core archive is rsynced. A stale
		// launcher must not ship: a build owed and not done refuses the release.
		if (!$republish) {
			publish_output("Building parser jail launcher binaries...");
			$parser_jail = ParserJailPublisher::publish($full_site_dir, 'publish_output');
			if ($parser_jail['status'] === ParserJailPublisher::STATUS_FAILED) {
				publish_output("\nRefusing to publish {$version} — the parser jail launcher "
					. "(maintenance_scripts/install_tools/joinery_jail/bin) is stale and the build failed. "
					. "Publishing now would ship an installer with nothing current to install.");
				publish_output("Fix the launcher build and publish again. Nothing has been written.");
				exit(1);
			}

			// The unseal daemon (specs/unseal_daemon.md): the same shape, run
			// on every node by its installer. A stale daemon must not ship.
			publish_output("Building unseal daemon binaries...");
			$unseal_daemon = UnsealDaemonPublisher::publish($full_site_dir, 'publish_output');
			if ($unseal_daemon['status'] === UnsealDaemonPublisher::STATUS_FAILED) {
				publish_output("\nRefusing to publish {$version} — the unseal daemon "
					. "(maintenance_scripts/install_tools/joinery_unseal/bin) is stale and the build failed.");
				publish_output("Fix the daemon build and publish again. Nothing has been written.");
				exit(1);
			}
		}

		// The site container engine, our own build of Podman (specs/
		// site_container_engine.md D1, D2): built in the owner-made 26.04 build
		// root when site_engine/versions.env or build.sh changed, published under
		// static_files/site_engine/, and recorded in site_engine/ENGINE, which
		// this publish commits and the signed manifest covers. A republishing
		// site serves the archive its received ENGINE names, fetched from
		// upstream and checked against that hash. Either way, a tree naming an
		// engine that is not served would leave every host unable to install it.
		publish_output($republish ? "Serving the site container engine the received release names..." : "Building the site container engine if its pins changed...");
		$site_engine = SiteEnginePublisher::publish($full_site_dir, 'publish_output', array('republish' => $republish));
		if ($site_engine['status'] === SiteEnginePublisher::STATUS_FAILED) {
			publish_output("\nRefusing to publish {$version} — the site container engine "
				. ($republish ? 'its received release names could not be served.' : 'is owed a build that did not complete.'));
			publish_output($republish
				? "Check that upstream serves it under static_files/site_engine/, then publish again. No release was published."
				: "Make the build root once (sudo bash maintenance_scripts/install_tools/site_engine/build_root.sh create) or fix the build, then publish again. No release was published.");
			exit(1);
		}

		// The Joinery Local AI installers (LocalAiAppPublisher): built on a Mac
		// and on Windows, named by plugins/joinery_ai/local_ai_app.json and
		// local_ai_app_windows.json, served from static_files/local_ai/. A tree
		// naming an installer that is not served
		// would give every site a download button that leads nowhere.
		$local_ai = LocalAiAppPublisher::publish($full_site_dir, 'publish_output', array('republish' => $republish));
		if ($local_ai['status'] === LocalAiAppPublisher::STATUS_FAILED) {
			publish_output("\nRefusing to publish {$version} — the Joinery Local AI installer the tree names is not served.");
			publish_output($republish
				? "Check that upstream serves it under static_files/local_ai/, then publish again. No release was published."
				: "Copy the installer the Mac or Windows build made into {$full_site_dir}/" . LocalAiAppPublisher::STATIC_SUBDIR . "/, then publish again. No release was published.");
			exit(1);
		}

		// Package fixes ahead of Ubuntu (specs/package_fixes_ahead_of_ubuntu.md
		// WP2): each active recipe under fixes/ whose files changed is built in
		// the owner-made 26.04 build root, published under static_files/fixes/,
		// and recorded in fixes/ACTIVE, which this publish commits and the
		// signed manifest covers. A recipe Ubuntu has already covered is left
		// out. A republishing site serves the archives its received ACTIVE
		// names. Either way, a tree naming a fix that is not served would leave
		// every machine unable to take it.
		publish_output($republish ? "Serving the package fixes the received release names..." : "Building package fixes whose recipes changed...");
		$package_fixes = PackageFixPublisher::publish($full_site_dir, 'publish_output', array('republish' => $republish));
		if ($package_fixes['status'] === PackageFixPublisher::STATUS_FAILED) {
			publish_output("\nRefusing to publish {$version} — "
				. ($republish ? 'a package fix its received release names could not be served.' : 'a package fix is owed a build that did not complete.'));
			publish_output($republish
				? "Check that upstream serves it under static_files/fixes/, then publish again. No release was published."
				: "Make the build root once (sudo bash maintenance_scripts/install_tools/fixes/build_root.sh create), or fix the recipe, then publish again. No release was published.");
			exit(1);
		}

		// The support bundle rides beside the agent artifact: the signed script
		// tree a machine with NO SITE resolves its primitives against. Built
		// here, while the tree is the tree that is about to ship and before the
		// core manifest is written, so the tarball is itself covered by the core
		// manifest.
		//
		// The switch is SupportBundlePublisher::hasConsumer(), documented there.
		//
		// Runs AFTER the relay sealer build above: the bundle carries the
		// prebuilt sealer binaries (the relay is born from this bundle), so
		// they must be current before they are tarred.
		//
		// A bundle problem is a warning rather than a refusal, unlike a stale
		// agent. A stale agent runs on every node in the
		// fleet; a stale bundle affects only machines with no site, and carrying
		// the previous one forward leaves those machines exactly where they were
		// rather than blocking a release the rest of the fleet needs. No bundle
		// at all is another matter, and refuses below: a relay is born from
		// it, and a machine with no site would be left with nothing (B70).
		//
		// Its scripts come from the build directory, the commit. The binaries
		// just built are copied into it first, so the bundle and the version
		// decisions below both see the ones this release ships.
		if (!$republish) {
			$overlay = ReleaseCommit::overlayGenerated($full_site_dir, $build_root);
			if (!$overlay['ok']) {
				publish_output("\nRefusing to publish {$version} — {$overlay['reason']}. Nothing has been written.");
				exit(1);
			}
		}
		if (!$republish && SupportBundlePublisher::hasConsumer()) {
			publish_output("Bundling agent support bundle...");
			$support_bundle = SupportBundlePublisher::publish($full_site_dir, 'publish_output', $build_root);
		}
		$bundle_dir = $full_site_dir . '/public_html/agent_dist';
		if (SupportBundlePublisher::hasConsumer()
				&& (SupportBundlePublisher::info($bundle_dir) === null || !is_file($bundle_dir . '/' . SupportBundlePublisher::BUNDLE_NAME))) {
			publish_output("\nRefusing to publish {$version} — it would ship no support bundle (agent_dist/"
				. SupportBundlePublisher::BUNDLE_NAME . ' and ' . SupportBundlePublisher::INFO_NAME . ' are not both there): '
				. ($republish ? 'the release this site received carries none.' : 'none was built here, and there was none to carry forward; the support bundle line above says why.'));
			publish_output('No release was published.');
			exit(1);
		}

		// Write the new version to public_html/VERSION so it ships in the tarball and
		// becomes the authoritative version for sites upgrading to it.
		// A republished release already carries both: its VERSION reads the
		// version it is running (checked above), and its install SQL is the
		// one it received, which its manifest lists. Regenerating the SQL here
		// dumped this site's own database under the received release's hash.
		$sql_source = null;
		if ($republish) {
			publish_output("VERSION and the install SQL are carried as received");
		} else {
			$version_file = PathHelper::getIncludePath('VERSION');
			if (file_put_contents($version_file, $version . "\n") === false) {
				publish_output("ERROR: Could not write version to $version_file (permissions?).");
				exit(1);
			}
			publish_output("Wrote version $version to $version_file");

			publish_output("Generating install SQL file (version $version)...");

			$create_sql_cmd = sprintf(
				'php %s %s',
				escapeshellarg($full_site_dir . '/public_html/utils/create_install_sql.php'),
				escapeshellarg($version)
			);

			$output = [];
			$exit_code = 0;
			exec($create_sql_cmd, $output, $exit_code);

			if ($exit_code !== 0) {
				publish_output("ERROR: Failed to generate install SQL file:\n" . implode("\n", $output));
				exit(1);
			}

			// The generated file is in uploads with version number
			$sql_source = $full_site_dir . '/uploads/joinery-install-' . $version . '.sql.gz';

			if (!file_exists($sql_source)) {
				publish_output("ERROR: Generated SQL file not found at $sql_source\n" . implode("\n", $output));
				exit(1);
			}

			publish_output("Generated install SQL file version $version (compressed)");
		}

		$file_output_folder = $full_site_dir.'/static_files';

		// Check if directory is writable by current process
		if(!is_writable($file_output_folder)){
			publish_output($file_output_folder . ' must be writable.  Aborting upgrade.');
			publish_output('It is owned by '.posix_getpwuid(fileowner($file_output_folder))['name'].' and has permissions '.substr(sprintf('%o', fileperms($file_output_folder)), -3));
			exit(1);
		}

		// Check that required directories and files exist
		$maintenance_dir = $full_site_dir . '/maintenance_scripts/';
		$required_dirs = [
			$maintenance_dir . 'install_tools',
			$maintenance_dir . 'sysadmin_tools',
		];

		foreach ($required_dirs as $dir) {
			if (!is_dir($dir)) {
				publish_output("ERROR: Required directory $dir not found. Cannot create archive.");
				exit(1);
			}
		}

		if (!$republish && !file_exists($sql_source)) {
			publish_output("ERROR: Required file $sql_source not found. Cannot create archive.");
			exit(1);
		}

		publish_output("All required directories and files present");

		// Also update the on-disk copy for Docker builds that copy directly from disk
		if (!$republish) {
			$ondisk_sql_path = $full_site_dir . '/maintenance_scripts/install_tools/joinery-install.sql.gz';
			if (copy($sql_source, $ondisk_sql_path)) {
				publish_output("Updated on-disk install SQL at $ondisk_sql_path");
			} else {
				publish_output("Warning: Could not update on-disk SQL at $ondisk_sql_path");
			}
		}

		// =====================================================
		// A release is a commit (specs/release_transparency.md D1, D-E)
		// =====================================================
		// Everything this publish writes INTO the tree has now been written:
		// VERSION, the install SQL, the rebuilt launcher binaries, and - decided
		// here, before the check, so they ship committed rather than dirtying
		// the tree after the fact - the plugin and theme version bumps.
		//
		// Publish commits and pushes exactly what it wrote, as 'Release
		// <version>', and builds from that commit. Other uncommitted work is
		// left out of the release, except a held path (ReleaseCommit::heldPath()),
		// which refuses; held paths were checked before anything was written, so
		// one can only appear here if something changed the tree while this
		// publish ran. There is no --allow-dirty.
		//
		// What ships is what the commit holds plus what publish builds
		// (ReleaseCommit::joineryFileShips(), over ReleaseCommit::commitFiles()):
		// the manifests, the component tree hashes and the archives are all cut
		// by that one rule, so a file git ignores - a screenshot, a stray build
		// output, a local corpus - never reaches a node however it got into the
		// tree. A republishing site ships its received listings instead and
		// needs no rule.
		//
		// The tree hashes are read from the build directory (the commit), and
		// a bump is written into the working tree's manifest, which is held
		// clean (ReleaseCommit::heldPath()), for publish to commit. The commit
		// is made only if HEAD is still the commit those hashes were read from.
		$ships = $build_ships;
		$component_plan = publish_plan_components($full_site_dir, $republish, 'publish_output', $ships, $build_root);
		$release_commits = array('core' => null, 'agent' => null);
		if (!$republish) {
			$release_commits = publish_require_committed(publish_release_repos($full_site_dir), $version, true, $base_commits);
			// The archives are cut from the release commit itself.
			exec('rm -rf ' . escapeshellarg($build_root));
			list($build_root, $ships) = publish_build_tree($full_site_dir, $release_commits['core'], $version);
		}

		// =====================================================
		// Create CORE archive (no themes or plugins)
		// =====================================================
		publish_output("Creating core archive...");

		$core_filename = 'joinery-core-' . $version . '.tar.gz';
		$core_output_location = $file_output_folder . '/' . $core_filename;

		// Create temporary directory for core archive staging
		$core_temp_dir = sys_get_temp_dir() . '/joinery_core_' . uniqid();
		if (!mkdir($core_temp_dir, 0755, true)) {
			publish_output("ERROR: Failed to create core temp directory");
			exit(1);
		}
		// Every staged tree is tarred only once the release statement is in it,
		// after the plugin and theme loops, so a refusal anywhere in between
		// must not leave them behind. Removed on any exit.
		$publish_stages = array($core_temp_dir);
		register_shutdown_function(function () use (&$publish_stages) {
			foreach ($publish_stages as $stage) {
				if (is_dir($stage)) { exec('rm -rf ' . escapeshellarg($stage)); }
			}
		});

		// Create directory structure
		mkdir($core_temp_dir . '/public_html', 0755, true);
		mkdir($core_temp_dir . '/config', 0755, true);
		mkdir($core_temp_dir . '/maintenance_scripts', 0755, true);

		if ($republish) {
			// The received release, file for file: the site-root manifest lists
			// the core (public_html/ and maintenance_scripts/, the install SQL
			// among them), and each file is checked on its copy. Stray files in
			// this tree are not listed, so they do not ship.
			try {
				$manifest_authority = TreeManifestPublisher::authority($full_site_dir);
				publish_output($manifest_authority['reason']);
				$staged_manifest = TreeManifestPublisher::republish_artifact(
					$full_site_dir, $full_site_dir, $core_temp_dir, '', $manifest_authority);
			} catch (Exception $e) {
				exec('rm -rf ' . escapeshellarg($core_temp_dir));
				publish_output("\nRefusing to republish {$version} — " . $e->getMessage() . '.');
				publish_output("This site must serve the release it received exactly. Upgrade it again to restore the received files, then publish. Nothing has been written.");
				exit(1);
			}
			publish_output("Core staged from the received manifest ({$staged_manifest['files']} files, each checked)");
			foreach (array('theme', 'plugins') as $empty_dir) {
				if (!is_dir($core_temp_dir . '/public_html/' . $empty_dir)) {
					mkdir($core_temp_dir . '/public_html/' . $empty_dir, 0755, true);
				}
			}
			// config/ is outside every manifest; the template it ships is the
			// install_tools copy, which the manifest does cover.
			$staged_template = $core_temp_dir . '/maintenance_scripts/install_tools/default_Globalvars_site.php';
			if (is_file($staged_template)) {
				copy($staged_template, $core_temp_dir . '/config/default_Globalvars_site.php');
			}
		} else {
			// Build agent file exclusion list — covers any filename managed by the agent files admin.
			// Hardcoded fallback set keeps the common names excluded even if the DB query fails.
			$agent_file_excludes = array('CLAUDE.md', 'GEMINI.md', 'AGENTS.md');
			try {
				$_agf_db = DbConnector::get_instance()->get_db_link();
				$_agf_q  = $_agf_db->prepare("SELECT agf_target_filenames FROM agf_agent_files WHERE agf_delete_time IS NULL");
				$_agf_q->execute();
				while ($_agf_row = $_agf_q->fetch(PDO::FETCH_ASSOC)) {
					$_agf_raw = $_agf_row['agf_target_filenames'];
					if (!$_agf_raw) continue;
					$_agf_targets = is_array($_agf_raw) ? $_agf_raw : json_decode($_agf_raw, true);
					if (is_array($_agf_targets)) {
						foreach ($_agf_targets as $_agf_name) {
							if (is_string($_agf_name) && $_agf_name !== '' && strpos($_agf_name, '/') === false && strpos($_agf_name, '\\') === false) {
								$agent_file_excludes[] = $_agf_name;
							}
						}
					}
				}
			} catch (\Throwable $e) {
				// agf_agent_files table not yet present or DB unavailable — fallback set still applies.
			}
			$agent_file_excludes = array_unique($agent_file_excludes);
			$agent_excludes_str = '';
			foreach ($agent_file_excludes as $_agf_name) {
				$agent_excludes_str .= ' --exclude=' . escapeshellarg($_agf_name);
			}

			// Copy public_html excluding themes and plugins content
			// Note: Use anchored patterns (/theme/*, /plugins/*) to only exclude top-level directories,
			// not subdirectories such as assets/vendor/*/plugins/
			$rsync_core_cmd = sprintf(
				// agent_dist.* excludes the SWAP LEAVINGS, never agent_dist itself:
				// the publisher moves the previous bundle to agent_dist.old before
				// putting the new one in place, and a .old that cannot be removed
				// (one left root-owned by a publish that ran as root) otherwise ships
				// to every node — 10MB of superseded, still-signed agent binaries,
				// which is dead weight at best and a stale artifact to explain at
				// worst. Verified the hard way: 0.8.355 carried one.
				'rsync -av --exclude=.git --exclude=.gitignore --exclude=.claude --exclude=specs%s --exclude=uploads --exclude=cache --exclude=logs --exclude=backups --exclude=.playwright-mcp --exclude=theme-sources --exclude="/agent_dist.*" --exclude="/theme/*" --exclude="/plugins/*" %s %s 2>&1',
				$agent_excludes_str,
				escapeshellarg($build_root . '/public_html/'),
				escapeshellarg($core_temp_dir . '/public_html/')
			);
			exec($rsync_core_cmd, $output, $exit_code);

			// Ensure empty theme/ and plugins/ directories exist in the core archive.
			// rsync leaves the parent dirs in place even when their contents are excluded,
			// so check before creating to avoid "File exists" warnings.
			if (!is_dir($core_temp_dir . '/public_html/theme')) {
				mkdir($core_temp_dir . '/public_html/theme', 0755, true);
			}
			if (!is_dir($core_temp_dir . '/public_html/plugins')) {
				mkdir($core_temp_dir . '/public_html/plugins', 0755, true);
			}

			// Carry the license into public_html rather than the archive root.
			// upgrade.php deploys only two things from a staged archive — it swaps
			// public_html and rsyncs maintenance_scripts. A root-level file would be
			// laid down once by install.sh and never refreshed, so every upgraded site
			// would keep whatever license it was born with. The canonical copy stays at
			// the repo root, where GitHub and license scanners look for it.
			// Copied from the build directory, so the text that ships is the
			// committed text.
			if (!copy($build_root . substr($license_source, strlen($full_site_dir)), $core_temp_dir . '/public_html/LICENSE.md')) {
				publish_output("ERROR: Failed to copy LICENSE.md into the core archive (is it committed?).");
				exit(1);
			}

			if ($business_source !== '') {
				if (!copy($build_root . substr($business_source, strlen($full_site_dir)), $core_temp_dir . '/public_html/LICENSE-BUSINESS.md')) {
					publish_output("ERROR: Failed to copy LICENSE-BUSINESS.md into the core archive.");
					exit(1);
				}
				publish_output("Business license present at {$business_source}");
			}

			// Copy config template
			$build_maintenance_dir = $build_root . '/maintenance_scripts/';
			if (file_exists($build_maintenance_dir . 'install_tools/default_Globalvars_site.php')) {
				copy($build_maintenance_dir . 'install_tools/default_Globalvars_site.php', $core_temp_dir . '/config/default_Globalvars_site.php');
			}

			// Copy maintenance_scripts. .git and .gitignore stay behind, as they do
			// for public_html: the signed manifest never lists them, so shipping one
			// is shipping a file nothing verifies.
			foreach (['install_tools', 'sysadmin_tools'] as $dir) {
				$source_dir = $build_maintenance_dir . $dir . '/';
				$dest_dir = $core_temp_dir . '/maintenance_scripts/' . $dir . '/';
				if (is_dir($source_dir)) {
					mkdir($dest_dir, 0755, true);
					exec(sprintf('rsync -av --exclude=.git --exclude=.gitignore %s %s 2>&1', escapeshellarg($source_dir), escapeshellarg($dest_dir)));
				}
			}

			// Copy install SQL file
			if (file_exists($sql_source)) {
				copy($sql_source, $core_temp_dir . '/maintenance_scripts/install_tools/joinery-install.sql.gz');
			}

			// Signed tree manifest (component G). Whether this site signs at all is
			// the agent bundle's call — TreeManifestPublisher::authority() — because
			// the agent verifies against the key that built it, not the key in this
			// site's config. A site that may sign writes twice, each with a root
			// matching what it describes: the staging tree that ships and is deleted
			// after the tar, and its own live tree, so the publishing plane is not
			// the one machine in the fleet whose own script primitives never verify.
			// The live tree's manifest is built from the build directory and
			// written into the live tree: it lists what was released, so a file
			// edited here and not committed does not verify, and this site's own
			// agent will not run it as root.
			// A site that may NOT sign carries the manifest it received forward into
			// the archive and leaves its live tree exactly as upstream delivered it;
			// re-signing that tree with a key its own agent does not hold is how a
			// republishing site stops being able to back itself up. A manifest that
			// cannot be written, signed or carried aborts the publish — an archive
			// without one silently disables script primitives on every node that
			// takes it.
			try {
				$manifest_authority = TreeManifestPublisher::authority($full_site_dir);
				publish_output($manifest_authority['reason']);
				$staged_manifest = TreeManifestPublisher::publish_artifact(
					$core_temp_dir, $core_temp_dir, $manifest_authority, $full_site_dir, $ships);
				publish_output($staged_manifest['carried']
					? "Core tree manifest carried forward as received ({$staged_manifest['files']} files)"
					: "Core tree manifest signed ({$staged_manifest['files']} files)");
				if ($manifest_authority['may_sign']) {
					TreeManifestPublisher::write($build_root, $build_root, $manifest_authority['keys'], null, $full_site_dir);
				}
			} catch (Exception $e) {
				publish_output("ERROR: core tree manifest failed: " . $e->getMessage());
				exit(1);
			}
		}

		// What the release statement records for each artifact: its manifest
		// as signed here, without any RELEASE_STATEMENT line
		// (PackageSignature::statementSubject). A stale statement copied in
		// from the live tree is replaced, and its line restamped, below.
		$statement_subjects = array();
		if ($logs_release) {
			if (!$manifest_authority['may_sign']) {
				publish_output("ERROR: this site was found able to sign its manifests and now is not ({$manifest_authority['reason']}). Nothing has been published.");
				exit(1);
			}
			$statement_subjects['core'] = PackageSignature::statementSubject((string)file_get_contents($core_temp_dir . '/' . PackageSignature::MANIFEST_NAME));
		}

		// Archives are built last, from trees that hold the release statement.
		$pending_archives = array(array('label' => 'core', 'archive' => $core_output_location,
			'base' => $core_temp_dir, 'member' => '.', 'root' => '', 'stage' => $core_temp_dir));

		// Store the version info in the database (using core filename)
		$upgrade = new Upgrade(NULL);
		$upgrade->set('upg_major_version', $version_major);
		$upgrade->set('upg_minor_version', $version_minor);
		$upgrade->set('upg_patch_version', $version_patch);
		$upgrade->set('upg_name', $core_filename);
		$upgrade->set('upg_release_notes', $_REQUEST['release_notes']);
		$upgrade->set('upg_core_commit', $release_commits['core']);
		$upgrade->set('upg_agent_commit', $release_commits['agent']);
		$upgrade->prepare();
		$upgrade->save();

		// Write system_version on the publish server so its own version is current immediately
		// (rather than waiting for the next update_database self-heal). Both writers always
		// write get_joinery_version() → can't disagree.
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$q = $db->prepare("UPDATE stg_settings SET stg_value = ? WHERE stg_name = 'system_version'");
			$q->execute([$version]);
			if ($q->rowCount() === 0) {
				$q = $db->prepare("INSERT INTO stg_settings (stg_name, stg_value, stg_group_name, stg_create_time) VALUES ('system_version', ?, 'general', now())");
				$q->execute([$version]);
			}
			publish_output("Updated stg_settings.system_version to $version");
		} catch (Exception $e) {
			publish_output("Warning: could not update system_version: " . $e->getMessage());
		}

		// =====================================================
		// Component version integrity bookkeeping
		// =====================================================
		// Baseline = the most recent prior release row that carries a parseable,
		// non-empty component-state snapshot. Rows without one (every pre-existing
		// row when this ships, or an aborted publish) are skipped, so we never
		// compare against a half-written or absent snapshot. If none is found, the
		// run re-baselines: every component hits "no last entry" (rule 1) and is
		// recorded as-is with no bump.
		// The baseline and every version decision were made by
		// publish_plan_components() before the commit check; the loops below
		// read the plan and never decide again.
		$baseline_state = $component_plan['baseline'];
		$new_state = array('themes' => array(), 'plugins' => array());
		$bumped_components = $component_plan['bumped'];
		$publish_warnings = $component_plan['warnings'];

		// =====================================================
		// Create individual THEME archives
		// =====================================================
		publish_output("\nCreating individual theme archives...");

		$themes_dir = $file_output_folder . '/themes';
		if (!is_dir($themes_dir)) {
			mkdir($themes_dir, 0755, true);
		}

		// Wipe existing theme archives so static_files/themes/ mirrors current
		// source after regeneration. Cleans up old versions, renamed themes,
		// and themes removed from public_html/theme/.
		$wiped = 0;
		foreach (glob($themes_dir . '/*.tar.gz') ?: [] as $stale) {
			if (@unlink($stale)) $wiped++;
		}
		if ($wiped > 0) {
			publish_output("Wiped {$wiped} existing theme archive(s) before regeneration");
		}

		$theme_base_dir = $build_root . '/public_html/theme';
		foreach (glob($theme_base_dir . '/*/theme.json') as $theme_json) {
			$theme_dir = dirname($theme_json);
			$theme_name = basename($theme_dir);

			// Read theme.json for version, included_in_publish, and deprecated
			$theme_data = json_decode(file_get_contents($theme_json), true);
			$published = $theme_data['included_in_publish'] ?? true;

			if (!$published) {
				publish_output("- Skipping {$theme_name} (included_in_publish=false)");
				if (isset($baseline_state['themes'][$theme_name])) {
					$new_state['themes'][$theme_name] = $baseline_state['themes'][$theme_name];
				}
				continue;
			}

			if (!empty($theme_data['deprecated'])) {
				publish_output("- Skipping {$theme_name} (deprecated)");
				if (isset($baseline_state['themes'][$theme_name])) {
					$new_state['themes'][$theme_name] = $baseline_state['themes'][$theme_name];
				}
				continue;
			}

			$theme_version = $component_plan['themes'][$theme_name]['version'];
			$current_hash = $component_plan['themes'][$theme_name]['tree_hash'];
			$new_state['themes'][$theme_name] = array('version' => $theme_version, 'tree_hash' => $current_hash);

			// Per-artifact signed manifest (component G): written into the
			// theme's directory in the build after the version decision, so it
			// records the theme.json bytes that actually ship; the tar below
			// archives that directory, and the live directory is given the same
			// manifest once the archives exist, so this box keeps its copy.
			// A site that may not sign ships the manifest already in the live
			// directory, the one that arrived with the theme.
			// A republishing site tars a staged copy holding exactly what the
			// theme's received manifest lists, each file checked.
			$theme_tar_base = $theme_base_dir;
			$theme_stage = null;
			try {
				if ($republish) {
					$theme_stage = sys_get_temp_dir() . '/joinery_theme_' . uniqid();
					TreeManifestPublisher::republish_artifact($theme_dir, $full_site_dir,
						$theme_stage . '/' . $theme_name, 'public_html/theme/' . $theme_name, $manifest_authority);
					$theme_tar_base = $theme_stage;
				} else {
					$unlisted = publish_unlisted_members($theme_dir, $build_root, $ships);
					if ($unlisted) {
						throw new Exception('it holds ' . implode(', ', $unlisted) . ', on a path no manifest lists, so it would ship unverified; '
							. 'move or remove it');
					}
					TreeManifestPublisher::publish_artifact($theme_dir, $build_root, $manifest_authority,
						$full_site_dir . '/public_html/theme/' . $theme_name, $ships);
					if ($logs_release) {
						$statement_subjects['theme/' . $theme_name] = PackageSignature::statementSubject(
							(string)file_get_contents($theme_dir . '/' . PackageSignature::MANIFEST_NAME));
					}
				}
			} catch (Exception $e) {
				if ($theme_stage !== null) { exec('rm -rf ' . escapeshellarg($theme_stage)); }
				publish_output("ERROR: tree manifest failed for theme {$theme_name}: " . $e->getMessage());
				publish_output("A release must carry every manifest it promises. Removing the release row for {$version} so this version can be republished once the cause is fixed.");
				$upgrade->permanent_delete();
				exit(1);
			}

			if ($theme_stage !== null) { $publish_stages[] = $theme_stage; }
			$pending_archives[] = array('label' => $theme_name, 'archive' => $themes_dir . '/' . $theme_name . '-' . $theme_version . '.tar.gz',
				'base' => $theme_tar_base, 'member' => $theme_name, 'root' => 'public_html/theme/' . $theme_name, 'stage' => $theme_stage,
				'statement_dir' => $republish ? null : $theme_dir, 'statement_rel' => 'public_html/theme/' . $theme_name . '/' . PackageSignature::STATEMENT_NAME,
				'live_dir' => $republish ? null : $full_site_dir . '/public_html/theme/' . $theme_name,
				'subject' => 'theme/' . $theme_name);
			publish_output("- {$theme_name}-{$theme_version}: manifest signed");
		}

		// =====================================================
		// Create individual PLUGIN archives
		// =====================================================
		publish_output("\nCreating individual plugin archives...");

		$plugins_dir = $file_output_folder . '/plugins';
		if (!is_dir($plugins_dir)) {
			mkdir($plugins_dir, 0755, true);
		}

		$wiped = 0;
		foreach (glob($plugins_dir . '/*.tar.gz') ?: [] as $stale) {
			if (@unlink($stale)) $wiped++;
		}
		if ($wiped > 0) {
			publish_output("Wiped {$wiped} existing plugin archive(s) before regeneration");
		}

		$plugin_base_dir = $build_root . '/public_html/plugins';
		foreach (glob($plugin_base_dir . '/*/plugin.json') as $plugin_json) {
			$plugin_dir = dirname($plugin_json);
			$plugin_name = basename($plugin_dir);

			// Read plugin.json for version, included_in_publish, and deprecated
			$plugin_data = json_decode(file_get_contents($plugin_json), true);
			$published = $plugin_data['included_in_publish'] ?? true;

			if (!$published) {
				publish_output("- Skipping {$plugin_name} (included_in_publish=false)");
				if (isset($baseline_state['plugins'][$plugin_name])) {
					$new_state['plugins'][$plugin_name] = $baseline_state['plugins'][$plugin_name];
				}
				continue;
			}

			if (!empty($plugin_data['deprecated'])) {
				publish_output("- Skipping {$plugin_name} (deprecated)");
				if (isset($baseline_state['plugins'][$plugin_name])) {
					$new_state['plugins'][$plugin_name] = $baseline_state['plugins'][$plugin_name];
				}
				continue;
			}

			$plugin_version = $component_plan['plugins'][$plugin_name]['version'];
			$current_hash = $component_plan['plugins'][$plugin_name]['tree_hash'];
			$new_state['plugins'][$plugin_name] = array('version' => $plugin_version, 'tree_hash' => $current_hash);

			// Per-artifact signed manifest (component G) — same shape and same
			// failure posture as the theme write above.
			// Same shape as the theme above.
			$plugin_tar_base = $plugin_base_dir;
			$plugin_stage = null;
			try {
				if ($republish) {
					$plugin_stage = sys_get_temp_dir() . '/joinery_plugin_' . uniqid();
					TreeManifestPublisher::republish_artifact($plugin_dir, $full_site_dir,
						$plugin_stage . '/' . $plugin_name, 'public_html/plugins/' . $plugin_name, $manifest_authority);
					$plugin_tar_base = $plugin_stage;
				} else {
					$unlisted = publish_unlisted_members($plugin_dir, $build_root, $ships);
					if ($unlisted) {
						throw new Exception('it holds ' . implode(', ', $unlisted) . ', on a path no manifest lists, so it would ship unverified; '
							. 'move or remove it');
					}
					TreeManifestPublisher::publish_artifact($plugin_dir, $build_root, $manifest_authority,
						$full_site_dir . '/public_html/plugins/' . $plugin_name, $ships);
					if ($logs_release) {
						$statement_subjects['plugin/' . $plugin_name] = PackageSignature::statementSubject(
							(string)file_get_contents($plugin_dir . '/' . PackageSignature::MANIFEST_NAME));
					}
				}
			} catch (Exception $e) {
				if ($plugin_stage !== null) { exec('rm -rf ' . escapeshellarg($plugin_stage)); }
				publish_output("ERROR: tree manifest failed for plugin {$plugin_name}: " . $e->getMessage());
				publish_output("A release must carry every manifest it promises. Removing the release row for {$version} so this version can be republished once the cause is fixed.");
				$upgrade->permanent_delete();
				exit(1);
			}

			if ($plugin_stage !== null) { $publish_stages[] = $plugin_stage; }
			$pending_archives[] = array('label' => $plugin_name, 'archive' => $plugins_dir . '/' . $plugin_name . '-' . $plugin_version . '.tar.gz',
				'base' => $plugin_tar_base, 'member' => $plugin_name, 'root' => 'public_html/plugins/' . $plugin_name, 'stage' => $plugin_stage,
				'statement_dir' => $republish ? null : $plugin_dir, 'statement_rel' => 'public_html/plugins/' . $plugin_name . '/' . PackageSignature::STATEMENT_NAME,
				'live_dir' => $republish ? null : $full_site_dir . '/public_html/plugins/' . $plugin_name,
				'subject' => 'plugin/' . $plugin_name);
			publish_output("- {$plugin_name}-{$plugin_version}: manifest signed");
		}

		// =====================================================
		// The release statement (spec release_transparency, D4, D-F)
		// =====================================================
		// Every manifest is signed. The statement records each one, every
		// binary's hash and every key this release installs; it is signed with
		// the statement key and written to the public log, whose answer is
		// checked before it is kept. Then it goes into every artifact as
		// RELEASE_STATEMENT, each manifest is signed again listing it, and only
		// then is anything tarred. Logging comes this late so nothing that can
		// still fail runs after a log entry exists.
		$statement_bytes = null;
		$logged = null;   // the log's entry for the statement, once it is logged
		if ($logs_release) {
			$agent_dist_dir = $full_site_dir . '/public_html/agent_dist';
			try {
				// A RELEASE_STATEMENT anywhere but where this publish writes one
				// would be left out of what the statement records and ship
				// unlogged. Refused here, before the log: after it, the
				// number would be spent.
				$expected_statements = array(array($core_temp_dir, array('public_html/' . PackageSignature::STATEMENT_NAME,
					'public_html/agent_dist/' . PackageSignature::STATEMENT_NAME)));
				foreach ($pending_archives as $pending) {
					if (!empty($pending['statement_dir'])) {
						$expected_statements[] = array($pending['statement_dir'], array($pending['statement_rel']));
					}
				}
				foreach ($expected_statements as list($dir, $allowed)) {
					$stray = array_diff(array_keys(PackageSignature::statementLines(
						(string)file_get_contents($dir . '/' . PackageSignature::MANIFEST_NAME))), $allowed);
					if ($stray) {
						throw new Exception('the manifest lists ' . implode(', ', $stray) . ', a file named like the release statement where none belongs; remove it from the tree');
					}
				}
				$bundle_manifest = AgentDistPublisher::readManifest($agent_dist_dir);
				$payload = ReleaseStatementPublisher::payload(array(
					'version'        => $version,
					'core_commit'    => $release_commits['core'],
					'agent_commit'   => $release_commits['agent'],
					'go_toolchain'   => $bundle_manifest['go_toolchain'] ?? null,
					'compressors'    => ReleaseStatementPublisher::compressors(),
					'artifacts'      => $statement_subjects + ReleaseStatementPublisher::binaryArtifacts($full_site_dir),
					'keys_installed' => $keys_installed,
					'authority'      => $keys_authority,
				), $commits_fixed_at);
				publish_output("\nLogging the release statement on {$log_shard['origin']}...");
				$statement_bytes = ReleaseStatementPublisher::log($log_client, $log_shard, $payload, $statement_key['pem'], $previous_statement);
			} catch (Exception $e) {
				publish_output("\nRefusing to publish {$version} — the release statement could not be logged: " . $e->getMessage() . '.');
				publish_output("Removing the release row for {$version}; nothing has been archived.");
				$upgrade->permanent_delete();
				exit(1);
			}
			$logged = json_decode($statement_bytes, true)['entry'];
			// On record before anything else can fail: the log keeps the entry
			// whatever happens next, and this row is what accounts for it.
			try {
				ReleaseLogEntry::record($version, $statement_bytes);
			} catch (\Throwable $e) {
				publish_output("\nERROR: {$logged['log_origin']} index {$logged['log_index']} holds the statement for {$version}, and recording it failed: " . $e->getMessage());
				publish_output("This line is its only record; keep it. Removing the release row for {$version}.");
				$upgrade->permanent_delete();
				exit(1);
			}
			publish_output("Logged publicly: {$logged['log_origin']} index {$logged['log_index']} (proof and checkpoint verified; recorded in rle_release_log_entries)");

			// Into every artifact, each manifest signed again listing it.
			$statement_name = PackageSignature::STATEMENT_NAME;
			$placements = array(
				array('dir' => $core_temp_dir, 'subject' => 'core', 'files' => array(
					"public_html/{$statement_name}" => "{$core_temp_dir}/public_html/{$statement_name}",
					"public_html/agent_dist/{$statement_name}" => "{$core_temp_dir}/public_html/agent_dist/{$statement_name}")),
			);
			// This site's own live tree, last, so its manifest lists every
			// statement this publish wrote into it with the bytes now on disk.
			// A plugin or theme is built in the build directory, so its live
			// directory is given its own copy of the statement; one with no live
			// directory (removed here and not committed) has nowhere to take one.
			$live_files = array(
				"public_html/{$statement_name}" => "{$full_site_dir}/public_html/{$statement_name}",
				"public_html/agent_dist/{$statement_name}" => "{$agent_dist_dir}/{$statement_name}");
			foreach ($pending_archives as $pending) {
				if (!empty($pending['statement_dir'])) {
					$placements[] = array('dir' => $pending['statement_dir'], 'subject' => $pending['subject'],
						'files' => array($pending['statement_rel'] => $pending['statement_dir'] . '/' . $statement_name));
					if (!empty($pending['live_dir']) && is_dir($pending['live_dir'])) {
						$live_files[$pending['statement_rel']] = $pending['live_dir'] . '/' . $statement_name;
					}
				}
			}
			$placements[] = array('dir' => $full_site_dir, 'subject' => null, 'files' => $live_files);
			$statement_sha = hash('sha256', $statement_bytes);
			try {
				foreach ($placements as $place) {
					foreach ($place['files'] as $abs) {
						if (file_put_contents($abs, $statement_bytes) === false) {
							throw new Exception('could not write ' . $abs);
						}
					}
					$body = TreeManifestPublisher::restamp($place['dir'], $manifest_authority['keys'], $place['files']);
					if ($place['subject'] === null) {
						continue;
					}
					if (PackageSignature::statementSubject($body) !== $statement_subjects[$place['subject']]) {
						throw new Exception("{$place['subject']} changed on disk while the release was being logged");
					}
					// Every line the subject leaves out must be this statement:
					// any other file under the name would ship unlogged.
					foreach (PackageSignature::statementLines($body) as $rel => $sha) {
						if ($sha !== $statement_sha) {
							throw new Exception("{$place['subject']} lists {$rel}, which is not this release's statement; remove it from the tree");
						}
					}
				}
				ReleaseStatementPublisher::verifyDocument($statement_bytes, $keys_installed, $statement_subjects, $keys_authority);
			} catch (Exception $e) {
				publish_output("\nERROR: the logged statement could not be placed in the release: " . $e->getMessage());
				publish_output("{$logged['log_origin']} index {$logged['log_index']} holds a statement for {$version} that was never shipped; this line is its record.");
				publish_output("Removing the release row for {$version}. The number is spent now that it is logged: once the cause is fixed, the next publish takes the one after it.");
				$upgrade->permanent_delete();
				exit(1);
			}
			publish_output('Release statement placed in ' . count($placements) . ' trees, each manifest signed again listing it');
		}

		// =====================================================
		// Build the archives
		// =====================================================
		publish_output("\nCreating archives...");
		// An archive carries exactly what its manifest lists, plus the manifest
		// and its signature (and, in the core, the config template no manifest
		// covers): TreeManifestPublisher::archiveMembers(). A plugin or theme is tarred from
		// its live directory, which may hold files git ignores; they are not
		// listed, so they do not ship. A node checks a fresh archive for any
		// member on a path no manifest lists and refuses it (B6).
		foreach ($pending_archives as $pending) {
			$output = [];
			$exit_code = 1;
			$members = TreeManifestPublisher::archiveMembers($pending['base'], $pending['member'], $pending['root']);
			$member_list = $members === null ? false : tempnam(sys_get_temp_dir(), 'joinery_members_');
			if ($member_list !== false && file_put_contents($member_list, implode("\0", $members) . "\0") !== false) {
				exec(sprintf('tar -czf %s --null --no-recursion -C %s -T %s 2>&1', escapeshellarg($pending['archive']),
					escapeshellarg($pending['base']), escapeshellarg($member_list)), $output, $exit_code);
			} elseif ($members === null) {
				$output[] = 'its manifest could not be read';
			}
			if ($member_list !== false) { @unlink($member_list); }
			if ($pending['stage'] !== null) { exec('rm -rf ' . escapeshellarg($pending['stage'])); }

			if ($exit_code !== 0 || !file_exists($pending['archive']) || filesize($pending['archive']) == 0) {
				// A partial file must not sit in static_files under the current
				// version's name — a node would download it as genuine.
				@unlink($pending['archive']);
				publish_output("ERROR: Failed to create archive for {$pending['label']}: " . implode(' | ', array_slice($output, -3)));
				if ($statement_bytes !== null) {
					publish_output("{$logged['log_origin']} index {$logged['log_index']} holds a statement for {$version} that was never shipped; this line is its record.");
				}
				publish_output("A release must carry every archive it promises. Removing the release row for {$version}; "
					. ($statement_bytes !== null
						? 'the number is spent now that it is logged, so once the cause is fixed the next publish takes the one after it.'
						: 'this version can be republished once the cause is fixed.'));
				$upgrade->permanent_delete();
				exit(1);
			}
			$size = filesize($pending['archive']);
			publish_output('- ' . basename($pending['archive']) . ' (' . ($size >= 1048576 ? round($size / 1048576, 2) . ' MB' : round($size / 1024, 1) . ' KB') . ')');
		}
		// Each plugin and theme was signed in the build directory; its live
		// directory gets the same manifest, so this site's own agent verifies
		// a plugin's files (its host installer among them) against what was
		// released. A file edited here and not committed then does not verify.
		foreach ($pending_archives as $pending) {
			if (empty($pending['live_dir']) || !is_dir($pending['live_dir'])) {
				continue;
			}
			foreach (array(PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME) as $name) {
				if (!copy($pending['statement_dir'] . '/' . $name, $pending['live_dir'] . '/' . $name)) {
					publish_output("WARNING: could not copy {$pending['label']}'s {$name} into {$pending['live_dir']}; "
						. "this site's own agent will not verify that {$pending['subject']} until the next publish.");
				}
			}
		}
		if ($statement_bytes !== null) {
			$upgrade->set('upg_release_statement', $statement_bytes);
		}

		// Persist the accumulated component snapshot onto this release row. Done
		// in one update after both loops so an aborted publish leaves the row
		// snapshot-less and the baseline rule skips it on the next run.
		$upgrade->set('upg_component_state', json_encode($new_state));
		$upgrade->save();

		if (!empty($bumped_components)) {
			publish_output("\nAuto-bumped component versions (commit these manifest edits):");
			foreach ($bumped_components as $b) {
				publish_output("  - $b");
			}
		}
		if (!empty($publish_warnings)) {
			publish_output("\nWarnings:");
			foreach ($publish_warnings as $w) {
				publish_output("  - $w");
			}
		}

		// Name the agent version this release actually carries. Without this the
		// only way to know is to unpack the server_manager archive.
		$agent_shipped = $agent_bundle['source_version'] ?: $agent_bundle['bundled_version'];
		publish_output("\nManagement agent shipped in this release: v"
			. ($agent_shipped ?: 'none')
			. " ({$agent_bundle['status']})");

		publish_output("\nAll archives created successfully!");

		// A site that has published says so (SmPublishing::say_so()). Here,
		// after the last point that removes a failed release's row: a publish
		// that failed leaves the site as it was.
		$said = SmPublishing::say_so();
		if ($said !== '') {
			publish_output($said);
		}

		// This site's own trusted set is the one its logged release installs.
		// Nothing upgrades the origin, so no verdict of an install ever writes
		// its record, and without this its key files keep the keys of its own
		// install, retired ones included, and its node row says its keys
		// differ for good after a rotation (release_key_rotation rehearsal
		// B2). The statement was verified against exactly these keys and this
		// authority above. Root only, as every writer of the set is (F3).
		if ($logs_release && is_array($keys_installed)) {
			if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
				try {
					$own_set = PackageSignature::persistProvenKeys(array('trust' => array(
						'release_keys'   => $keys_installed['release_keys'],
						'statement_keys' => $keys_installed['statement_keys'],
						'authority'      => $keys_authority,
						'set_by'         => $version,
					)), $full_site_dir);
					foreach ($own_set as $line) {
						publish_output("Release keys this site holds: {$line}");
					}
				} catch (Exception $e) {
					publish_output("Warning: this site's own trusted set was not recorded: " . $e->getMessage());
				}
			} else {
				publish_output("This site's own trusted set was not recorded: only root writes it. Publish as root to record it.");
			}
		}

		// =====================================================
		// The management node is a node too: converge its host installers
		// =====================================================
		// Whatever this release's host installers put on a machine (the
		// parser jail launcher, the agent artifact, a plugin's services) must
		// land on this machine as well, and nothing upgrades this tree - it IS
		// the source. So a publish queues the same run_plugin_installers job
		// every other node gets from its upgrade, on this site's own paired
		// agent, which runs the installers as root against the manifest this
		// publish has just signed. Queued, not run inline: the agent verifies
		// what it runs, and a job row is how work reaches root here.
		try {
			$self_node = class_exists('ManagedNode') ? ManagedNode::self_node() : null;
			if ($self_node !== null && JobCommandBuilder::has_primitive($self_node, 'run_plugin_installers')) {
				$converge = ManagementJob::createFromBuild($self_node->key, 'run_plugin_installers',
					JobCommandBuilder::build_run_plugin_installers($self_node), [], 0);
				publish_output("\nHost installers queued on this node as job #" . ($converge ? $converge->key : '?')
					. " - the launcher and artifacts this release ships converge here without a shell.");
			} else {
				publish_output("\nThis site has no paired agent of its own, so its host installers do not run by themselves. Run once as root:"
					. "\n  sudo bash " . rtrim($full_site_dir, '/') . "/maintenance_scripts/install_tools/_plugin_installers_start.sh");
			}
		} catch (\Throwable $e) {
			publish_output("\nWARNING: could not queue the host installers on this node: " . $e->getMessage());
		}

		// =====================================================
		// Retention: reclaim old core archives
		// =====================================================
		// Deletes archive files only — every release row survives as history.
		// Never touches the newest N, anything flagged Keep, or a version a
		// managed node is running (that archive is its rollback target).
		try {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/UpgradeRetention.php'));
			$retention = UpgradeRetention::prune();
			if ($retention['keep_count'] === 0) {
				publish_output("\nRetention: keeping all archives (retention count set to 0).");
			} elseif (empty($retention['removed']) && empty($retention['failed'])) {
				publish_output("\nRetention: nothing to reclaim (keeping newest {$retention['keep_count']}).");
			} else {
				$freed = UpgradeRetention::formatBytes($retention['bytes']);
				$count = count($retention['removed']);
				publish_output("\nRetention: removed {$count} old archive(s), reclaimed {$freed}. Release history kept.");
				foreach ($retention['removed'] as $v) {
					publish_output("  - archive for $v removed");
				}
				foreach ($retention['failed'] as $v) {
					publish_output("  - WARNING: could not remove archive for $v");
				}
			}
		} catch (Exception $e) {
			publish_output("\nRetention skipped: " . $e->getMessage());
		}

		publish_output("\nPublish log: " . PublishLog::path());

	}
	else{
		$page = new AdminPage();
		$page->admin_header(
		array(
			'menu-id'=> 'server-manager',
			'page_title' => 'Publish Upgrade',
			'readable_title' => 'Publish Upgrade',
			'breadcrumbs' => array(
				'Server Manager' => '/admin/server_manager',
				'Publish Upgrade' => '',
			),
			'session' => $session,
		)
		);
		
		// Display session messages
		$display_messages = $session->get_messages('/admin/server_manager/publish');
		if (!empty($display_messages)) {
			foreach ($display_messages as $msg) {
				$alert_class = 'alert-info';
				if ($msg->display_type == DisplayMessage::MESSAGE_ERROR) {
					$alert_class = 'alert-danger';
				} elseif ($msg->display_type == DisplayMessage::MESSAGE_WARNING) {
					$alert_class = 'alert-warning';
				} elseif ($msg->display_type == DisplayMessage::MESSAGE_ANNOUNCEMENT) {
					$alert_class = 'alert-success';
				}
				echo '<div class="alert ' . $alert_class . '" role="alert">';
				if ($msg->message_title) {
					echo '<strong>' . htmlspecialchars($msg->message_title) . ':</strong> ';
				}
				echo htmlspecialchars($msg->message);
				echo ' ' . $msg->report_link_html();
				echo '<button type="button" class="alert-close" aria-label="Close">&times;</button>';
				echo '</div>';
			}
			// Rendered above, so these are spent; the footer drops them.
			$session->mark_shown($display_messages);
		}

		$pageoptions['title'] = "Publish Upgrade";
		$page->begin_box($pageoptions);

		echo '<h4>Upgrade History</h4>';
		
		$upgrades = new MultiUpgrade(array(), array('upgrade_id' => 'DESC'), 10, 0);
		$upgrades->load();
		foreach ($upgrades as $upgrade){
			$version_string = 'Version '.$upgrade->get('upg_major_version'). '.'. $upgrade->get('upg_minor_version'). '.'. $upgrade->get('upg_patch_version'). ' - '. $upgrade->get_local('upg_create_time') . ' - '. substr($upgrade->get('upg_release_notes'), 0, 500);

			// Check if archive file exists (supports both old .zip and new .tar.gz)
			$archive_filename = $upgrade->get('upg_name');
			$archive_path = $full_site_dir.'/static_files/'.$archive_filename;
			if (!file_exists($archive_path)) {
				$version_string .= ' <span class="svm-tag-missing">[ARCHIVE FILE MISSING]</span>';
			} else {
				// Show file format
				if (strpos($archive_filename, '.tar.gz') !== false) {
					$version_string .= ' <span class="svm-tag-targz">[tar.gz]</span>';
				} else if (strpos($archive_filename, '.zip') !== false) {
					$version_string .= ' <span class="svm-tag-zip">[zip - legacy]</span>';
				}
			}

			// Add delete button
			$version_label = $upgrade->get('upg_major_version') . '.' . $upgrade->get('upg_minor_version') . '.' . $upgrade->get('upg_patch_version');
			$version_string .= ' ' . AdminPage::action_button('Delete', '/admin/server_manager/publish', array(
				'hidden'  => array('delete' => $upgrade->key),
				'confirm' => 'Delete version ' . $version_label . '? This will delete both the archive file and database record.',
				'class'   => 'btn btn-link btn-sm svm-delete-link',
			));

			echo $version_string.'<br />';
		}
		echo '<br><br>';


		// Get FormWriter using theme-aware pattern
		$formwriter = $page->getFormWriter('form1', ['action' => '/admin/server_manager/publish', 'method' => 'POST']);
		$formwriter->begin_form();

		
		// The number offered follows VERSION, as the dashboard's form does: the
		// release rows are read only when VERSION cannot be.
		require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
		$latest = new MultiUpgrade(array(), array('upgrade_id' => 'DESC'), 1);
		$latest->load();
		if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', (string)LibraryFunctions::get_joinery_version(), $vm)) {
			$major_version = (int)$vm[1];
			$minor_version = (int)$vm[2];
			$patch_version = (int)$vm[3] + 1;
		} elseif ($latest->count() > 0) {
			$last_upgrade = $latest->get(0);
			$major_version = $last_upgrade->get('upg_major_version');
			$minor_version = $last_upgrade->get('upg_minor_version');
			$patch_version = $last_upgrade->get('upg_patch_version') + 1;
		} else {
			$major_version = 0;
			$minor_version = 8;
			$patch_version = 1;
		}

		// On a site running exactly what upstream delivered, the number is not
		// the operator's to pick: it republishes the version it is running.
		// Offering the next patch here is what made a bumped number one
		// unremarkable click.
		$may_mint = DeploymentHelper::mayMintReleaseVersion();
		if (!$may_mint) {
			require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
			$running = LibraryFunctions::get_joinery_version();
			if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', (string)$running, $rm)) {
				list(, $major_version, $minor_version, $patch_version) = $rm;
			}
			echo '<div class="jy-callout jy-callout-info">This deployment is running exactly the version '
				. 'upstream delivered (' . htmlspecialchars((string)$running) . '), so it republishes that '
				. 'version rather than minting a new number. Upgrade it first to serve newer code.</div>';
		}

		echo $formwriter->textinput('version_major', 'Major Version', [
			'value' => $major_version,
			'readonly' => !$may_mint,
			'validation' => ['required' => true]
		]);
		echo $formwriter->textinput('version_minor', 'Minor Version', [
			'value' => $minor_version,
			'readonly' => !$may_mint,
			'validation' => ['required' => true]
		]);
		echo $formwriter->textinput('version_patch', 'Patch Version', [
			'value' => $patch_version,
			'readonly' => !$may_mint,
			'validation' => ['required' => true]
		]);
		echo $formwriter->textbox('release_notes', 'Release notes', [
			'validation' => ['required' => true]
		]);

		echo '<p class="text-muted">Publishing creates: core archive + individual theme/plugin archives for every theme/plugin with included_in_publish=true.</p>';

		// Disabled once pressed, so a second click cannot start a second publish.
		echo $formwriter->submitbutton('submit_button', 'Publish Upgrade', array('busy' => 'Publishing…'));

		echo $formwriter->end_form();


		$page->end_box();

		$page->admin_footer();		
		
		
	}
	
	/**
	 * Content hash of a component working tree, git-independent and deterministic
	 * across boxes. Walks every regular file except the archive-exclusion set
	 * (.git/ anywhere, any .gitignore — the same set the P1.8 tar excludes use),
	 * and sha256s the sorted concatenation of "relative_path \0 sha256(contents)".
	 * Ignores permissions, mtimes, and directory ordering.
	 *
	 * The manifest (theme.json / plugin.json) is hashed with its `version` member
	 * removed, so the hash measures content-minus-version: a patch auto-bump never
	 * changes the hash and the decision rule never has to reason about it.
	 *
	 * @param string $dir Absolute path to the component directory
	 * @param string|null $manifest_filename Top-level manifest name to version-strip
	 * @return string Lowercase hex sha256
	 */
	/** The two repositories a release names: this site's tree, and the agent source. */
	function publish_release_repos($full_site_dir) {
		return array('core' => $full_site_dir, 'agent' => AgentDistPublisher::sourcePath());
	}

	/**
	 * Refuse unless both repositories are committed and on the public remote
	 * (spec release_transparency D1), and return the commit of each.
	 *
	 * A release is built from the commits, so only a HELD path in the core
	 * (ReleaseCommit::heldPath()) refuses while uncommitted; every other
	 * uncommitted change, in the core or the agent source, is left out of the
	 * release and named.
	 *
	 * Before anything is written ($commit_own_writes false), publish's own
	 * leftovers are written again and the rest is sorted as above. After the
	 * writes ($commit_own_writes true), publish's own files in the core are
	 * committed and pushed as 'Release <version>' (ReleaseCommit::commitRelease())
	 * - but only while each repository's HEAD is still the one in $base_commits,
	 * which the version bumps were decided from and the agent was built from -
	 * and the HEAD is then checked.
	 *
	 * @return array{core:?string, agent:?string}
	 */
	function publish_require_committed(array $repos, $version, $commit_own_writes, array $base_commits = array()) {
		$commits = array('core' => null, 'agent' => null);
		$refused = false;
		$written = array();   // repository root => the files this publish wrote there, not yet committed
		$moved = array();     // name => root of each repository a commit landed in while this publish ran
		foreach ($repos as $name => $root) {
			if ($name === 'agent' && !is_dir($root . '/.git')) {
				$blockers = null;
			} else {
				$blockers = $name === 'core' ? ReleaseCommit::joineryBlockers($root) : ReleaseCommit::agentBlockers($root);
			}
			if ($blockers === null) {
				publish_output("\nRefusing to publish {$version} — the {$name} repository at {$root} could not be read by git"
					. ($name === 'agent' ? ' (a release names the agent commit it was built from, so the agent source must be a checkout on the publishing box)' : '') . '.');
				$refused = true;
				continue;
			}
			// What git could not read it does not answer for. A tracked file it
			// could not compare, or a closed folder that may hide a held change,
			// is in $blockers and refuses below; the rest is said and passed.
			$git_said = ReleaseCommit::statusSaid($root);
			$unreadable = $name === 'core' ? ReleaseCommit::unreadableBlockers($root) : array();
			if (!$commit_own_writes && $git_said !== array()) {
				publish_output("\ngit could not read all of the {$name} repository, so it does not answer for what is there:");
				foreach ($git_said as $said_line) {
					publish_output("  {$said_line}");
				}
			}
			$own = array();
			$owners = array();
			$left_out = array();
			foreach ($blockers as $path) {
				if (in_array($path, $unreadable, true)) {
					$owners[] = $path;
				} elseif ($name === 'core' && ReleaseCommit::publishWrite($root, $path)) {
					$own[] = $path;
				} elseif ($name === 'agent' || !ReleaseCommit::heldPath($path)) {
					$left_out[] = $path;
				} else {
					$owners[] = $path;
				}
			}
			if ($commit_own_writes) {
				$written[$root] = $own;
			}
			if ($owners !== array()) {
				publish_output("\nRefusing to publish {$version} — the {$name} repository has changes that are not committed"
					. ($commit_own_writes ? ' (made while this publish was running)' : '')
					. ($name === 'core' ? ', on paths a release reads from this box rather than from the commit' : '') . ':');
				$notes = $name === 'core' ? ReleaseCommit::blockerNotes($root, array_values(array_diff($owners, $unreadable))) : array();
				foreach ($unreadable as $closed) {
					$notes[$closed] = array('git could not read it as the account that owns the checkout, so nothing says it is unchanged: open it to that account, or have git ignore it');
				}
				foreach ($owners as $path) {
					publish_output("  - {$path}");
					foreach ($notes[$path] ?? array() as $note) {
						publish_output("      {$note}");
					}
				}
				publish_output('Commit and push them, then publish again. Publish commits only the files it writes itself.');
				if ($name === 'core') {
					publish_output('Which session changed them: work --owners ' . implode(' ', array_map('escapeshellarg', $owners))
						. '  (a file no session claims was changed outside Claude; read git diff before committing it).');
				}
				$refused = true;
				continue;
			}
			if (!$commit_own_writes && $left_out !== array()) {
				publish_output("\nLeft out of this release — uncommitted in the {$name} repository, so in no commit (" . count($left_out) . '):');
				foreach ($left_out as $path) {
					publish_output("  - {$path}");
				}
			}
			$base_head = $base_commits[$name] ?? null;
			if ($commit_own_writes && $base_head !== null) {
				$now = ReleaseCommit::head($root);
				if ($now !== $base_head) {
					publish_output("\nRefusing to publish {$version} — a commit landed in the {$name} repository while this publish ran ("
						. substr((string)$base_head, 0, 12) . ' -> ' . substr((string)$now, 0, 12) . '), after this release was built from '
						. substr((string)$base_head, 0, 12) . '.');
					$moved[$name] = $root;
					$refused = true;
					continue;
				}
			}
			if ($commit_own_writes && $own !== array()) {
				$result = ReleaseCommit::commitRelease($root, $own, 'Release ' . $version);
				if (!$result['ok']) {
					publish_output("\nRefusing to publish {$version} — the release files could not be committed and pushed: {$result['reason']}");
					if (!empty($result['moved'])) {
						$moved[$name] = $root;
					}
					$refused = true;
					continue;
				}
				unset($written[$root]);
				publish_output("Committed and pushed the release files as {$result['commit']}: " . implode(', ', $own));
			}
			$head = ReleaseCommit::head($root);
			$remote = $head === null ? array('on_remote' => false, 'reason' => 'no HEAD commit') : ReleaseCommit::onRemote($root, $head);
			if (!$remote['on_remote']) {
				publish_output("\nRefusing to publish {$version} — the {$name} repository's commit is not on the public remote: {$remote['reason']}.");
				publish_output("  cd " . escapeshellarg($root) . ' && git push origin main');
				$refused = true;
				continue;
			}
			// A newer commit is public but this box has not pulled it yet (dev
			// follows main once a minute): building now would release the older
			// commit, and refuse it as stale if the newer one raised a version
			// (2026-11-29, agent 1.139.1). Refused as a commit that landed.
			if (!$commit_own_writes && isset($remote['remote_head']) && $remote['remote_head'] !== $head) {
				publish_output("\nRefusing to publish {$version} — the {$name} repository's public remote has a newer commit ("
					. substr($remote['remote_head'], 0, 12) . ') than this box holds (' . substr($head, 0, 12)
					. '). This box takes it within a minute.');
				$moved[$name] = $root;
				$refused = true;
				continue;
			}
			$commits[$name] = $head;
			publish_output("{$name} commit {$head} is committed and public");
		}
		if ($refused) {
			// Leave the checkout as this publish found it. Its own files left
			// behind (VERSION, the install SQL) are local changes, and dev's
			// follow_main.sh will not pull over local changes, so every later
			// publish would refuse too (2026-10-27).
			$put_back = true;
			foreach ($written as $root => $paths) {
				if ($paths === array()) {
					continue;
				}
				$undo = ReleaseCommit::restoreWrites($root, $paths);
				if ($undo['exit'] === 0) {
					publish_output('Put back the files this publish wrote: ' . implode(', ', $paths));
				} else {
					$put_back = false;
					publish_output('Could not put back the files this publish wrote (' . trim(implode(' | ', array_slice($undo['out'], -2)))
						. '); restore them before publishing again: cd ' . escapeshellarg($root) . ' && git restore -- '
						. implode(' ', array_map('escapeshellarg', $paths)));
				}
			}
			if ($moved !== array() && $put_back) {
				publish_catch_up_and_rerun($moved, $version);
			}
			publish_output("\nNothing has been built" . ($commit_own_writes ? '.' : ', and nothing has been written.'));
			exit(1);
		}
		return $commits;
	}

	/**
	 * A commit landed while this publish ran, which is ordinary: the owner
	 * commits from another machine at any time. Rather than ask for another
	 * click, a command-line publish brings each repository up to its remote by
	 * fast-forward and runs again from the top, tests and all, at most twice.
	 * From the admin page, it says to publish again. Returns only when it
	 * does not run again.
	 */
	function publish_catch_up_and_rerun(array $moved, $version) {
		$runs = (int)getenv('JOINERY_PUBLISH_CATCH_UP');
		if (php_sapi_name() !== 'cli' || $runs >= 2) {
			publish_output("\nPublish again; it builds from the new commit.");
			return;
		}
		foreach ($moved as $name => $root) {
			$ff = ReleaseCommit::fastForward($root);
			if (!$ff['ok']) {
				publish_output("\nCould not catch the {$name} repository up ({$ff['reason']}). Publish again once it has the new commit.");
				return;
			}
			publish_output("Caught the {$name} repository up to " . substr((string)$ff['head'], 0, 12) . '.');
		}
		publish_output("\nPublishing again from the new commit (catch-up " . ($runs + 1) . " of 2)...\n");
		$cmd = 'JOINERY_PUBLISH_CATCH_UP=' . ($runs + 1) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);
		foreach (array_slice($GLOBALS['argv'] ?? array(), 1) as $arg) {
			$cmd .= ' ' . escapeshellarg($arg);
		}
		$exit = 0;
		passthru($cmd, $exit);
		exit($exit);
	}

	/**
	 * The build directory for one commit: its shipping paths plus the
	 * directories publish builds (ReleaseCommit::exportTree()), in a fresh
	 * temporary directory removed when the run ends, and the rule for what in
	 * it ships (ReleaseCommit::joineryFileShips() over the commit's files).
	 * Refuses the publish when either cannot be had.
	 *
	 * @return array{0:string, 1:callable} the directory, and fn(string $rel): bool
	 */
	function publish_build_tree($full_site_dir, $commit, $version) {
		static $cleanup_registered = false;
		if (!$cleanup_registered) {
			register_shutdown_function(function () {
				foreach (glob(sys_get_temp_dir() . '/joinery_build_' . getmypid() . '_*') ?: array() as $leftover) {
					exec('rm -rf ' . escapeshellarg($leftover));
				}
			});
			$cleanup_registered = true;
		}
		$dir = sys_get_temp_dir() . '/joinery_build_' . getmypid() . '_' . uniqid();
		if (!mkdir($dir, 0755, true)) {
			publish_output("\nRefusing to publish {$version} — could not create the build directory {$dir}. Nothing has been built.");
			exit(1);
		}
		$export = ReleaseCommit::exportTree($full_site_dir, (string)$commit, $dir);
		$files = $export['ok'] ? ReleaseCommit::commitFiles($full_site_dir, (string)$commit) : null;
		if (!$export['ok'] || $files === null) {
			exec('rm -rf ' . escapeshellarg($dir));
			publish_output("\nRefusing to publish {$version} — the release could not be built from commit {$commit}: "
				. ($export['ok'] ? 'its file list could not be read by git' : $export['reason']) . '. Nothing has been built.');
			exit(1);
		}
		publish_output('Building from commit ' . substr((string)$commit, 0, 12) . ' (' . count($files) . ' files in the commit)');
		$ships = function ($rel) use ($files) {
			return ReleaseCommit::joineryFileShips($rel, $files);
		};
		return array($dir, $ships);
	}

	/**
	 * A copy of the agent source at $commit, in a temporary directory removed
	 * when the run ends (publish_build_tree()'s cleanup), for the agent to be
	 * built from. Refuses the publish when it cannot be had.
	 */
	function publish_agent_build_tree($commit, $version) {
		$dir = sys_get_temp_dir() . '/joinery_build_' . getmypid() . '_agent_' . uniqid();
		if (!mkdir($dir, 0755, true)) {
			publish_output("\nRefusing to publish {$version} — could not create the agent build directory {$dir}. Nothing has been written.");
			exit(1);
		}
		$export = ReleaseCommit::exportCommit(AgentDistPublisher::sourcePath(), (string)$commit, $dir);
		if (!$export['ok']) {
			exec('rm -rf ' . escapeshellarg($dir));
			publish_output("\nRefusing to publish {$version} — the agent could not be built from commit {$commit}: {$export['reason']}. Nothing has been written.");
			exit(1);
		}
		publish_output('Building the agent from commit ' . substr((string)$commit, 0, 12));
		return $dir;
	}

	/**
	 * Run the deploy test tier and refuse the publish unless it passes.
	 * Called before anything is written, so every refusal says so.
	 */
	function publish_deploy_gate($runner, $version, $where) {
		publish_output("\nRunning the deploy test tier on {$where} before anything is written...");
		$gate = PublishTestGate::run($runner, 'deploy', 'publish_output');
		if (!$gate['started']) {
			publish_output("Refusing to publish {$version} — the test runner at {$runner} could not be started, so the release cannot be tested before it ships.");
			publish_output("Nothing has been written.");
			exit(1);
		}
		if (!$gate['ok']) {
			publish_output("\nRefusing to publish {$version} — the deploy test tier failed on {$where} (exit {$gate['exit_code']}).");
			publish_output("Fix the failing test or the code it caught and publish again.");
			publish_output("Nothing has been written.");
			exit(1);
		}
		publish_output("The deploy tier passed.");
	}

	/**
	 * This site's release staging site, or null: <site root>_test, when
	 * setup_release_staging.sh made it (its config/release_staging marker).
	 * A directory there without the marker is a site of its own and is never
	 * written to.
	 */
	function publish_release_staging($full_site_dir) {
		$dir = rtrim($full_site_dir, '/') . '_test';
		return (is_file($dir . '/config/release_staging') && is_file($dir . '/config/Globalvars_site.php')
			&& is_dir($dir . '/public_html')) ? $dir : null;
	}

	/**
	 * Put a build directory's code into the release staging site: public_html,
	 * the shipping maintenance_scripts directories and the root license files,
	 * each replacing what the last publish left. Owned as the staging site is,
	 * so a hand publish by its owner can replace it next time.
	 */
	function publish_fill_staging($build_root, $staging_dir, $version) {
		$owner = function_exists('posix_getpwuid') ? (posix_getpwuid(fileowner($staging_dir . '/public_html'))['name'] ?? '') : '';
		$chown = (function_exists('posix_geteuid') && posix_geteuid() === 0 && $owner !== '')
			? ' --chown=' . escapeshellarg($owner . ':' . $owner) : '';
		$pairs = array('public_html' => 'public_html');
		foreach (array('install_tools', 'sysadmin_tools') as $dir) {
			if (is_dir($build_root . '/maintenance_scripts/' . $dir)) {
				$pairs['maintenance_scripts/' . $dir] = 'maintenance_scripts/' . $dir;
			}
		}
		foreach ($pairs as $from => $to) {
			if (!is_dir($staging_dir . '/' . $to) && !mkdir($staging_dir . '/' . $to, 0755, true)) {
				publish_output("\nRefusing to publish {$version} — could not create {$staging_dir}/{$to}. Nothing has been written.");
				exit(1);
			}
			$out = array();
			$exit = 0;
			exec('rsync -a --delete' . $chown . ' ' . escapeshellarg($build_root . '/' . $from . '/') . ' '
				. escapeshellarg($staging_dir . '/' . $to . '/') . ' 2>&1', $out, $exit);
			if ($exit !== 0) {
				publish_output("\nRefusing to publish {$version} — the release could not be copied into the staging site ({$to}): "
					. trim(implode(' | ', array_slice($out, -3))) . '. Nothing has been written.');
				exit(1);
			}
		}
		foreach (ReleaseCommit::JOINERY_SHIP_FILES as $file) {
			if (is_file($build_root . '/' . $file)) {
				copy($build_root . '/' . $file, $staging_dir . '/' . $file);
			} elseif (is_file($staging_dir . '/' . $file)) {
				unlink($staging_dir . '/' . $file);
			}
		}
		publish_output("Release staging: {$staging_dir} now holds the commit being released.");
	}

	/**
	 * Every theme's and plugin's version decision for this release, made once,
	 * BEFORE the commit check, so an auto-bump is committed with the release
	 * (specs/release_transparency.md D1). The rules are the ones the archive
	 * loops applied in place until this function took them over:
	 *
	 *   1. no baseline entry (first publish, or a new component): record as-is
	 *   2. version above the baseline: the author bumped; respect it
	 *   3. version below the baseline: warn, record as-is
	 *   4. version equal, tree hash changed: auto patch-bump the manifest
	 *      (never on a republishing site, whose manifests arrived signed)
	 *
	 * Components skipped by the archive loops (included_in_publish=false,
	 * deprecated) are decided too, as "carry the baseline entry", so the
	 * loops read one map and decide nothing.
	 *
	 * @return array{baseline:array, themes:array, plugins:array, bumped:string[], warnings:string[]}
	 */
	function publish_plan_components($full_site_dir, $republish, $out, $ships = null, $build_root = null) {
		// Hashes are read from the build directory; a bump goes into the
		// working tree's manifest, which publish then commits.
		$build_root = rtrim($build_root ?: $full_site_dir, '/');
		// Baseline = the most recent prior release row carrying a parseable,
		// non-empty component snapshot. Rows without one (an aborted publish,
		// every row from before snapshots existed) are skipped, so the baseline
		// is never half-written. None found: every component is rule 1.
		$baseline = array('themes' => array(), 'plugins' => array());
		$prior_releases = new MultiUpgrade(array(), array('upgrade_id' => 'DESC'), 1000, 0);
		$prior_releases->load();
		foreach ($prior_releases as $prior) {
			$raw = $prior->get('upg_component_state');
			if (empty($raw)) continue;
			$decoded = json_decode($raw, true);
			if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) continue;
			$baseline = array('themes' => $decoded['themes'] ?? array(), 'plugins' => $decoded['plugins'] ?? array());
			break;
		}

		$plan = array('baseline' => $baseline, 'themes' => array(), 'plugins' => array(), 'bumped' => array(), 'warnings' => array());
		$kinds = array(
			'themes'  => array('dir' => $build_root . '/public_html/theme',   'manifest' => 'theme.json',  'label' => 'theme'),
			'plugins' => array('dir' => $build_root . '/public_html/plugins', 'manifest' => 'plugin.json', 'label' => 'plugin'),
		);
		foreach ($kinds as $kind => $k) {
			foreach (glob($k['dir'] . '/*/' . $k['manifest']) ?: array() as $manifest_path) {
				$dir = dirname($manifest_path);
				$name = basename($dir);
				$data = json_decode((string)file_get_contents($manifest_path), true);
				$skipped = (($data['included_in_publish'] ?? true) === false) || !empty($data['deprecated']);
				$current_version = $data['version'] ?? '1.0.0';
				$last = $baseline[$kind][$name] ?? null;
				if ($skipped) {
					$plan[$kind][$name] = array('version' => $current_version, 'tree_hash' => $last['tree_hash'] ?? null, 'skipped' => true);
					continue;
				}
				$tree_hash = component_tree_hash($dir, $k['manifest'], $ships, $build_root);
				if ($last === null) {
					// Rule 1.
				} elseif (version_compare($current_version, $last['version'], '>')) {
					// Rule 2.
				} elseif (version_compare($current_version, $last['version'], '<')) {
					$plan['warnings'][] = "{$k['label']} {$name}: version went backward ({$last['version']} -> {$current_version}); recorded and archived as-is";
					call_user_func($out, "- WARNING: {$name} version went backward: {$last['version']} -> {$current_version}");
				} elseif (!$republish && (!isset($last['tree_hash']) || $last['tree_hash'] !== $tree_hash)) {
					$new_version = component_bump_manifest_version($full_site_dir . substr($manifest_path, strlen($build_root)), $current_version);
					call_user_func($out, "- {$name}: content changed since {$current_version}, auto-bumped to {$new_version}");
					$plan['bumped'][] = "{$name} ({$current_version} -> {$new_version})";
					$current_version = $new_version;
				}
				$plan[$kind][$name] = array('version' => $current_version, 'tree_hash' => $tree_hash, 'skipped' => false);
			}
		}
		return $plan;
	}

	/**
	 * Files in a live plugin or theme directory on a path no manifest lists
	 * (PackageSignature::excluded): a cache, logs or node_modules directory and
	 * the like. Such a file would ship unverified, or, with the archive
	 * excludes, not ship at all; neither is right, so the publish refuses and
	 * names it. Git's own files (.git, .gitignore) are development debris and
	 * are left out of the archive quietly. With $ships, only a file it accepts
	 * counts: one git ignores (a runtime cache) was never going to ship. Paths
	 * relative to $dir.
	 */
	/**
	 * Why the published plugins' own vendor/ trees cannot ship, as lines
	 * (specs/plugin_own_vendor.md): ComposerValidator::pluginVendorProblems()
	 * for each (its platform needs are the node's business, not this box's),
	 * then clashes against core's composer.lock and each other published
	 * plugin, and library files git ignores in the working repository
	 * $repo (the site directory, a git checkout; never the build root, an
	 * export that holds no ignored files). Empty when every one can.
	 */
	function publish_plugin_vendor_refusals($build_root, $repo = null) {
		$lines = array();
		$base = rtrim($build_root, '/') . '/public_html';
		$core = ComposerValidator::lockPackages($base . '/composer.lock');
		$seen = array();
		foreach (glob($base . '/plugins/*/plugin.json') ?: array() as $plugin_json) {
			$dir = dirname($plugin_json);
			$name = basename($dir);
			$data = json_decode((string)file_get_contents($plugin_json), true);
			if (!is_array($data) || ($data['included_in_publish'] ?? true) === false || !empty($data['deprecated'])) {
				continue;
			}
			if (!is_dir($dir . '/vendor')) {
				continue;
			}
			foreach (ComposerValidator::pluginVendorProblems($dir, false) as $problem) {
				$lines[] = $name . ': ' . $problem;
			}
			$ignored = $repo !== null ? ComposerValidator::ignoredVendorFiles($repo, $name) : null;
			if (!empty($ignored)) {
				$lines[] = $name . ': git ignores these library files, so they would not ship: '
					. implode(', ', array_slice($ignored, 0, 10)) . (count($ignored) > 10 ? ' and ' . (count($ignored) - 10) . ' more' : '')
					. '; remove the library\'s .gitignore or force-add them';
			}
			$others = $core !== null ? array('core' => $core) : array();
			foreach ($seen as $other => $packages) {
				$others['plugin ' . $other] = $packages;
			}
			foreach (ComposerValidator::vendorOverlaps($dir, $others) as $clash) {
				$lines[] = $clash;
			}
			$packages = ComposerValidator::vendorPackages($dir . '/vendor');
			if ($packages !== null) {
				$seen[$name] = $packages;
			}
		}
		return $lines;
	}

	function publish_unlisted_members($dir, $site_root, $ships = null) {
		$found = array();
		$dir = rtrim($dir, '/');
		$rii = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::SELF_FIRST);
		foreach ($rii as $file) {
			if ($file->isDir()) continue;
			$sub = ltrim(substr($file->getPathname(), strlen($dir)), '/');
			$rel = ltrim(substr($file->getPathname(), strlen(rtrim($site_root, '/'))), '/');
			if (!PackageSignature::excluded($rel)) continue;
			if (in_array('.git', explode('/', $sub), true) || basename($sub) === '.gitignore') continue;
			if ($sub === PackageSignature::MANIFEST_NAME || $sub === PackageSignature::SIGNATURE_NAME) continue;
			if ($ships !== null && !$ships($rel)) continue;
			$found[] = $sub;
		}
		sort($found);
		return $found;
	}

	/**
	 * @param callable|null $ships     fn(string $rel): bool (ReleaseCommit::joineryFileShips()), asked
	 *                                 with the path relative to $site_root; a file it refuses is not hashed
	 * @param string|null   $site_root what $ships's paths are relative to
	 */
	function component_tree_hash($dir, $manifest_filename = null, $ships = null, $site_root = null) {
		$entries = array();
		$rii = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ($rii as $file) {
			if ($file->isDir()) continue;

			$abs = $file->getPathname();
			$rel = ltrim(str_replace('\\', '/', substr($abs, strlen($dir))), '/');

			// Mirror the tar excludes: drop anything under a .git directory and
			// any .gitignore, at any depth.
			if (in_array('.git', explode('/', $rel), true)) continue;
			if (basename($rel) === '.gitignore') continue;
			// What does not ship cannot change the component.
			if ($ships !== null && !$ships(ltrim(substr($abs, strlen(rtrim((string)$site_root, '/'))), '/'))) continue;

			// The signed release manifest is excluded from the hash but still
			// SHIPS — every archive carries its manifest beside what it lists,
			// so exclusion here costs nothing at delivery.
			//
			// Excluding it is not tidiness, it is the only correct option, and
			// the reason cannot be seen from the code: this hash decides whether
			// a component's version auto-bumps, and it deliberately strips
			// `version` from the manifest json so a bump never causes another
			// bump. The release manifest hashes plugin.json's REAL bytes, version
			// included — it must, since the agent verifies actual bytes on disk.
			// So a manifest inside the hashed set would reintroduce exactly the
			// loop the version-stripping exists to prevent: bump the version,
			// which changes plugin.json, which changes the manifest, which
			// changes the tree hash, which bumps the version at the next publish,
			// forever.
			//
			// The release statement is excluded for the same reason, more so:
			// it is new in every release, so hashing it would bump every
			// component every time.
			if (in_array(basename($rel), array('RELEASE_MANIFEST', 'RELEASE_MANIFEST.sig', 'RELEASE_STATEMENT'), true)) continue;

			if ($manifest_filename !== null && $rel === $manifest_filename) {
				$decoded = json_decode(file_get_contents($abs), true);
				if (is_array($decoded)) {
					unset($decoded['version']);
					$content_hash = hash('sha256', json_encode($decoded));
				} else {
					$content_hash = hash_file('sha256', $abs);
				}
			} else {
				$content_hash = hash_file('sha256', $abs);
			}
			$entries[$rel] = $content_hash;
		}

		ksort($entries);
		$blob = '';
		foreach ($entries as $rel => $h) {
			$blob .= $rel . "\0" . $h . "\n";
		}
		return hash('sha256', $blob);
	}

	/**
	 * Auto-bump a component manifest's patch version via targeted string
	 * replacement of the existing "version" member — never a json_decode/encode
	 * round-trip, which would churn the whole file's formatting in the
	 * component's own repo. Tolerant of whitespace around the colon.
	 *
	 * @param string $manifest_path Absolute path to theme.json / plugin.json
	 * @param string $current_version The version currently in the manifest
	 * @return string The new (patch-incremented) version
	 * @throws Exception if the version can't be parsed, found, or written
	 */
	function component_bump_manifest_version($manifest_path, $current_version) {
		if (!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', trim($current_version), $vm)) {
			throw new Exception("Cannot auto-bump non-semver version '$current_version' in $manifest_path");
		}
		$next = $vm[1] . '.' . $vm[2] . '.' . ($vm[3] + 1);

		$contents = file_get_contents($manifest_path);
		if ($contents === false) {
			throw new Exception("Could not read manifest for auto-bump: $manifest_path");
		}

		$pattern = '/("version"\s*:\s*")' . preg_quote($current_version, '/') . '(")/';
		$new_contents = preg_replace($pattern, '${1}' . $next . '${2}', $contents, 1, $count);
		if ($count < 1) {
			throw new Exception("Could not find version member to auto-bump in $manifest_path (expected \"version\": \"$current_version\")");
		}
		if (file_put_contents($manifest_path, $new_contents) === false) {
			throw new Exception("Could not write auto-bumped manifest: $manifest_path");
		}
		return $next;
	}

	function getDirContents($dir, $exclude_folder_names = array(), &$results = array()) {
		$files = scandir($dir);

		foreach ($files as $key => $value) {
			$path = realpath($dir . DIRECTORY_SEPARATOR . $value);
			if (!is_dir($path)) {
				$results[] = $path;
			} 
			else if ($value != "." && $value != "..") {
				if(!in_array(basename($path), $exclude_folder_names)){
					getDirContents($path, $exclude_folder_names, $results);
					//$results[] = $path;
				}
			}
		}

		return $results;
	}
	
	function create_zip($files = array(),$destination = '', $exclude_filenames = array(), $remove_relative_path = '', $overwrite = false, $verbose = false) {
		//if the zip file already exists and overwrite is false, return false
		if(file_exists($destination) && !$overwrite) {
			echo 'File already exists: '.$destination;
			return false;
		}

		$numfiles = 0;

		//if we have good files...
		if(count($files)) {
			//create the archive
			$zip = new ZipArchive();
			if($zip->open($destination,$overwrite ? ZIPARCHIVE::OVERWRITE : ZIPARCHIVE::CREATE) !== true) {
				echo 'Failed to create zip file: '.$destination;
				return false;
			}
			//add the files
			foreach($files as $file) {
				$numfiles++;
				if($numfiles % 500 == 0){
					if($verbose) {
						echo 'Writing to zip file...<br>';
					}
					//HANDLE THE MAX LIMIT OF FILES FOR ZIPARCHIVE
					if(!$zip->close()){
						echo 'Zip file failed to close.';
						return false;
					}

					if($zip->open($destination, ZIPARCHIVE::CREATE) !== true) {
						echo 'Failed to create zip file: '.$destination;
						return false;
					}
				}
				//SKIP EXCLUDED FILES
				if(in_array(basename($file), $exclude_filenames)){
					if($verbose) {
						echo 'Excluded file: '.$file.'<br>';
					}
					continue;
				}
				else if (is_dir($file)){
					if($verbose) {
						echo 'Excluded directory: '.$file.'<br>';
					}
					continue;
				}
				else if(!file_exists($file) || !is_readable($file)){
					if($verbose) {
						echo 'Excluded nonexistent or unreadable file: '.$file.'<br>';
					}
					continue;
				}
				else{
					if($verbose) {
						echo $numfiles.' Adding file: '.$file.'<br>';
					} else {
						echo '.';
						// Add line break and flush every 100 files
						if($numfiles % 100 == 0) {
							echo '<br>';
							flush();
						}
					}
					$zip->addFile(realpath($file),ltrim(str_replace($remove_relative_path, '', $file), '/'));

				}
			}

			//debug
			if($verbose) {
				echo 'The zip archive contains ',$zip->numFiles,' files with a status of ',$zip->getStatusString().'<br>';
			} else {
				echo '<br>The zip archive contains ',$zip->numFiles,' files with a status of ',$zip->getStatusString().'<br>';
			}

			//close the zip -- done!

			if($zip->close()){
				return true;
			}
			else{
				echo 'Zip file failed to close.';
				return false;
			}

			//check to make sure the file exists
			if(file_exists($destination)){
				return true;
			}
			else{
				echo 'Zip file failed to save.';
				return false;
			}
		}
		else
		{
				echo 'There are no valid files for the zip file.';
				return false;
		}
	}

?>