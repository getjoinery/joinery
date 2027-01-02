<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

/**
 * admin_plugins_logic — the Plugins page.
 *
 * @version 1.18 - restored: the plugins a restore kept from its backup, and the three answers about one
 * @version 1.17 - the message after an uninstall names what stayed because it belongs to core or another plugin
 * @version 1.16 - a site that serves releases makes no local fork of a package its release holds: mark_preserved is
 *                 refused there (AbstractExtensionManager::forkRefusal), and fork_refusals tells the page not to offer it
 * @version 1.15 - fork_security: the security fixes each local fork lacks (ForkRecord::lacksFromSource)
 * @version 1.14 - fork_records: what each local fork started from and which files differ (ForkRecord)
 * @version 1.13 - opening the page notes each finished removal on the plugin's row
 * @version 1.12 - ?installer_request= also shows a remove_plugin request's panel, which an uninstalled plugin's
 *                transcript link names
 * @version 1.11 - a sync with a failed migration says so in yellow, not 'Everything is up to date'
 * @version 1.10 - the compatibility check's three actions: Switch on anyway, Keep it off, and dismissing its note
 * @version 1.9 - no composer-packages branch on activate: a plugin ships its libraries in its own vendor/ (specs/plugin_own_vendor.md)
 * @version 1.8 - `remover_declared`: which plugins on disk declare a host_remover, and ?installer_request= also
 *                shows a run_plugin_remover request's panel (specs/plugin_host_removal.md D7)
 * @version 1.7 - `installer_status`: each active plugin's last host installer run, and ?installer_request=
 *                shows a Run setup again request's panel (plugin_installer_from_the_browser.md)
 * @version 1.6 - Sync counts only the plugin migrations that applied; a failed or deferred one is named in the list, not counted
 * @version 1.6 - ?download=NAME sends the installed copy as a ZIP; an upload from a plugin's own row must hold that plugin
 * @version 1.5 - a sandboxed plugin waiting on approval: activate says so, with a link to approve it; never looked up as a fork
 * @version 1.4 - `edited`: shipped plugins whose files changed here since
 *                install, for Edited since install and Keep my changes
 *                (specs/local_edits_detected.md)
 * @version 1.3 - an upload of an installed name shows the replace panel
 *                (Replace / Discard) instead of queueing; Disable upgrade /
 *                Allow upgrade for a plugin, the Local fork badge with the
 *                shipped version beside it (specs/package_replace_on_upload.md WP2, WP3)
 * @version 1.2.1 - "still published" comes from MarketplaceClient::published_names(),
 *                  a copy kept for a day, not a catalog fetch on every page load
 * @version 1.2 - uninstall keeps the row (`uninstalled`) and queues the file
 *                removal for root; the page shows the request and offers
 *                Install only for a plugin the source still publishes
 *                (specs/post_release_fleet_defects.md B1)
 * @version 1.1 - an upload is a root request that root verifies; a refused
 *                one shows the warning and Install anyway (specs/package_signing.md WP6)
 */
function admin_plugins_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('data/plugins_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('includes/PluginManager.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$message = '';
	$message_type = '';
	// Set when an action was queued for the root actor rather than done here;
	// the view renders the live transcript panel for it.
	$root_request_id = '';
	// Set when root refused an uploaded package as not ours and the operator
	// is looking at the warning (specs/package_signing.md WP6).
	$unsigned_warning = null;
	// Set when an upload names an installed plugin and the operator is asked
	// to replace it or discard the upload (specs/package_replace_on_upload.md).
	$replace_panel = null;

	// Check if plugin system is properly set up
	$system_health = null;
	try {
		// Basic health check - just verify plugin directory exists
		$plugin_dir = PathHelper::getAbsolutePath('plugins');
		if (!is_dir($plugin_dir)) {
			$system_health = [
				'overall_status' => 'needs_repair',
				'issues' => ['Plugin directory does not exist'],
				'recommendations' => ['Create /plugins/ directory with proper permissions']
			];
		} else {
			$system_health = ['overall_status' => 'ok'];
		}
	} catch (Exception $e) {
		$system_health = [
			'overall_status' => 'error',
			'issues' => ['Failed to check system health: ' . $e->getMessage()],
			'recommendations' => ['Contact system administrator']
		];
	}

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	$action = LibraryFunctions::isFormSubmission() ? (string)($input['action'] ?? '') : '';
	$plugin_name = isset($input['plugin_name']) ? $input['plugin_name'] : (isset($input['plugin_name']) ? $input['plugin_name'] : '');
	// An action, or the one GET that is not one: the warning for a refused
	// upload. A bare ?show_upload=1 used to fall through to "Invalid plugin
	// name" because any input at all was treated as an action.
	// Download is a read, so it is a link: the installed copy as a ZIP.
	if ($action === '' && isset($input['download'])) {
		Access::demand(10, $session);
		try {
			PluginManager::getInstance()->sendZip((string)$input['download']);
		} catch (Exception $e) {
			$message = 'Download failed: ' . htmlspecialchars($e->getMessage());
			$message_type = 'danger';
		}
	} elseif ($action !== '' || isset($input['unsigned'])) {
		// Every action here installs, activates, repairs or removes code.
		Access::demand(10, $session);

		// Handle upload action separately as it doesn't require plugin_name
		if ($action === 'upload') {
			// The upload is unpacked and checked here, under uploads/staging,
			// outside the tree — a path escape or a symlink fails as www-data,
			// where it can do nothing. Root is then asked to install it, and
			// root verifies it against the release key before it moves a
			// byte (RootRequest::PACKAGE_KIND): ours installs, anything else
			// comes back as the warning below.
			try {
				if (isset($_FILES['plugin_zip']) && $_FILES['plugin_zip']['error'] === UPLOAD_ERR_OK) {
					$outcome = PackageInstallPage::upload('plugin', $_FILES['plugin_zip']['tmp_name'], (int)$session->get_user_id(), (string)($input['expect_name'] ?? ''));
					if ($outcome['outcome'] === 'pending_replace') {
						// Already installed: nothing is queued until the
						// operator says Replace on the panel below.
						$why = '';
						$replace_panel = PackageInstallPage::pending('plugin', $outcome['staged_dir'], $why);
						if ($replace_panel === null) {
							$message = htmlspecialchars($why);
							$message_type = 'danger';
						}
					} else {
						$root_request_id = $outcome['request_id'];
						$message = 'Plugin "' . htmlspecialchars($outcome['name'])
							. '" was unpacked and checked, and root is asked to verify and install it.';
						$message_type = 'success';
					}
				} else {
					$message = "Upload failed. Please check the file and try again.";
					$message_type = 'danger';
				}
			} catch (Exception $e) {
				$message = 'Upload failed: ' . htmlspecialchars($e->getMessage());
				$message_type = 'danger';
			}
		} elseif ($action === 'install_anyway') {
			// The owner has read the warning. Behind the second-factor
			// step-up; then the acknowledgement is minted and root is asked
			// again, this time with it.
			$formwriter = new FormWriterV2HTML5(PackageInstallPage::FORM_ID);
			$request_id = (string)($input['request'] ?? '');
			if (!$formwriter->validateCSRF($input)) {
				$message = 'Invalid or expired request token. Please try again.';
				$message_type = 'danger';
			} else {
				try {
					$outcome = PackageInstallPage::acknowledge('plugin', $request_id, $session,
						'/admin/admin_plugins?unsigned=' . rawurlencode($request_id));
					if ($outcome instanceof LogicResult) {
						return $outcome;                // confirm the second factor, then press again
					}
					$root_request_id = $outcome;
					$message = 'Acknowledged. Root is asked to install the unsigned plugin under the unsigned restrictions.';
					$message_type = 'warning';
				} catch (Exception $e) {
					$message = htmlspecialchars($e->getMessage());
					$message_type = 'danger';
				}
			}
		} elseif ($action === 'replace_staged' || $action === 'discard_staged') {
			// The replace panel's two answers. Replace queues the request with
			// replace: true; Discard removes the staged upload. Both carry the
			// panel's token and the staged directory, checked against staging.
			$formwriter = new FormWriterV2HTML5(PackageInstallPage::REPLACE_FORM_ID);
			$staged_dir = (string)($input['staged_dir'] ?? '');
			if (!$formwriter->validateCSRF($input)) {
				$message = 'Invalid or expired request token. Please try again.';
				$message_type = 'danger';
			} else {
				try {
					if ($action === 'replace_staged') {
						$root_request_id = PackageInstallPage::confirmReplace('plugin', $staged_dir, (int)$session->get_user_id());
						$message = 'Root is asked to verify the uploaded plugin and replace the installed copy with it; the previous copy is kept.';
						$message_type = 'success';
					} else {
						$name = PackageInstallPage::discard('plugin', $staged_dir);
						$message = 'The uploaded copy of "' . htmlspecialchars($name) . '" is discarded. Nothing was changed.';
						$message_type = 'success';
					}
				} catch (Exception $e) {
					$message = htmlspecialchars($e->getMessage());
					$message_type = 'danger';
				}
			}
		} elseif (strpos($action, 'restored_') === 0) {
			// The answers about a plugin a restore kept from its backup.
			try {
				$answer = PackageInstallPage::answerRestored('plugin', $input, (int)$session->get_user_id());
				$replace_panel = $answer['replace_panel'];
				$root_request_id = $answer['request_id'];
				$message = htmlspecialchars($answer['message']);
				$message_type = 'success';
			} catch (Exception $e) {
				$message = htmlspecialchars($e->getMessage());
				$message_type = 'danger';
			}
		} elseif (isset($input['unsigned'])) {
			// Root refused an upload as not ours: show the warning for it.
			$why = '';
			$unsigned_warning = PackageInstallPage::refused('plugin', (string)$input['unsigned'], $session, $why);
			if ($unsigned_warning === null) {
				$message = htmlspecialchars($why);
				$message_type = 'danger';
			}
		} elseif ($action === 'sync_filesystem') {
			try {
				$plugin_manager = new PluginManager();
				$result = $plugin_manager->sync(array('judge_found' => true));

				list($message, $message_type) = admin_plugins_sync_message($result);
			} catch (Exception $e) {
				$message = 'Sync failed: ' . htmlspecialchars($e->getMessage());
				$message_type = 'danger';
			}
		} elseif (!$plugin_name || !Plugin::is_valid_plugin_name($plugin_name)) {
			// Other actions require valid plugin name
			$message = 'Invalid plugin name.';
			$message_type = 'danger';
		} else {
			try {
				$plugin_manager = new PluginManager();

				if ($action === 'install') {
					// Installing by name fetches the plugin's files from the
					// upgrade source and writes them into the tree, which a web
					// request cannot do. Root does it and reports back.
					try {
						$root_request_id = RootRequest::submit('install_plugin',
							array('name' => $plugin_name), (int)$session->get_user_id());
						$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" is queued for installation.';
						$message_type = 'success';
					} catch (Exception $e) {
						$message = 'Installation failed: ' . htmlspecialchars($e->getMessage());
						$message_type = 'danger';
					}

				} elseif ($action === 'activate') {
					try {
						$plugin_manager->activate($plugin_name);
						$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" activated successfully.';
						$message_type = 'success';

						// Warn if activating a deprecated plugin
						$manifest_path = PathHelper::getAbsolutePath("plugins/{$plugin_name}/plugin.json");
						if (file_exists($manifest_path)) {
							$manifest = json_decode(file_get_contents($manifest_path), true);
							if (!empty($manifest['deprecated'])) {
								$replacement = $manifest['superseded_by'] ?? null;
								$message .= $replacement
									? ' Warning: this plugin is deprecated. Use "' . htmlspecialchars($replacement) . '" instead.'
									: ' Warning: this plugin is deprecated.';
								$message_type = 'warning';
							}
						}
					} catch (SandboxApprovalNeededException $e) {
						// Not activated: an admin approves what it asks first,
						// on the page that then activates it.
						$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" asks for things no admin has approved yet. '
							. '<a href="' . htmlspecialchars(SandboxPluginManager::approvalUrl($plugin_name)) . '">Review and approve them</a>.';
						$message_type = 'warning';
					} catch (Exception $e) {
						$message = 'Failed to activate plugin "' . htmlspecialchars($plugin_name) . '": ' . htmlspecialchars($e->getMessage());
						$message_type = 'danger';
					}

				} elseif ($action === 'compat_switch_on_anyway') {
					// A superadmin switches it on over what the compatibility
					// check found missing; those items are recorded and never
					// raised again.
					try {
						$plugin_manager->activateOverridingCheck($plugin_name);
						$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" is on over what it is missing. Those things are recorded and will not switch it off again.';
						$message_type = 'warning';
					} catch (Exception $e) {
						$message = 'Failed to activate plugin "' . htmlspecialchars($plugin_name) . '": ' . htmlspecialchars($e->getMessage());
						$message_type = 'danger';
					}

				} elseif ($action === 'compat_keep_off') {
					$plugin_manager->keepOffByChoice($plugin_name);
					$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" stays off until someone switches it on.';
					$message_type = 'success';

				} elseif ($action === 'compat_dismiss_note') {
					$plugin_manager->dismissCompatibilityNote($plugin_name);
					$message = 'Dismissed.';
					$message_type = 'success';

				} elseif ($action === 'deactivate') {
					try {
						$plugin_manager->deactivate($plugin_name);
						$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" deactivated successfully.';
						$message_type = 'success';
					} catch (Exception $e) {
						$message = 'Failed to deactivate plugin "' . htmlspecialchars($plugin_name) . '": ' . htmlspecialchars($e->getMessage());
						$message_type = 'danger';
					}

				} elseif ($action === 'uninstall') {
					try {
						// Data goes now; the files are root's, so uninstall()
						// queues their removal and the page shows that request.
						$row = Plugin::get_by_plugin_name($plugin_name);
						$had_data = $row && $row->was_installed();
						$root_request_id = $plugin_manager->uninstall($plugin_name, (int)$session->get_user_id());
						$kept = '';
						foreach ($plugin_manager->keptAtUninstall() as $holder => $kinds) {
							$parts = array();
							foreach (array('table' => array('table', 'tables'), 'setting' => array('setting', 'settings'), 'app_purpose' => array('kind of app password', 'kinds of app password')) as $kind => $words) {
								if (!empty($kinds[$kind])) {
									$parts[] = $kinds[$kind] . ' ' . $words[$kinds[$kind] === 1 ? 0 : 1];
								}
							}
							$kept .= ' Kept, because they belong to ' . htmlspecialchars($holder) . ': ' . implode(', ', $parts) . '.';
						}
						$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" uninstalled: '
							. ($had_data ? 'its tables and data are removed.' : 'nothing of it was installed, so no data is removed.') . $kept
							. ($root_request_id !== ''
								? ' The host removes its files within a few minutes.'
								: ' Its files were already gone.');
						$message_type = 'success';
					} catch (Exception $e) {
						$message = 'Uninstall failed: ' . htmlspecialchars($e->getMessage());
						$message_type = 'danger';
					}

				} elseif ($action === 'mark_preserved' || $action === 'mark_upgradable') {
					// The fork mark lives in the live manifest, which is the
					// code tree, so writing it is a root request; the row is
					// written here so the page tells the truth at once (the
					// sync keeps it equal to the manifest from then on).
					$upgradable = ($action === 'mark_upgradable');
					$plugin = Plugin::get_by_plugin_name($plugin_name);
					// The site releases come from, and a site that passes
					// releases on, make no fork of a package their release
					// holds. Turning updates on is never refused: it is the
					// way out of a fork that is already there.
					$fork_refusal = $upgradable ? '' : $plugin_manager->forkRefusal($plugin_name);
					if (!$plugin) {
						$message = 'Plugin record not found.';
						$message_type = 'warning';
					} elseif ($fork_refusal !== '') {
						$message = htmlspecialchars($fork_refusal);
						$message_type = 'warning';
					} else {
						$plugin->set('plg_receives_upgrades', $upgradable);
						$plugin->save();
						$root_request_id = RootRequest::submit('set_receives_upgrades',
							array('type' => 'plugin', 'name' => $plugin_name, 'value' => $upgradable),
							(int)$session->get_user_id());
						$message = $upgradable
							? 'The next deploy will replace your copy of "' . htmlspecialchars($plugin_name) . '" with the version Joinery ships.'
							: 'Plugin "' . htmlspecialchars($plugin_name) . '" is a local fork: deploys leave it alone until Updates from Joinery is turned on.';
						$message_type = 'success';
					}

				} elseif ($action === 'repair_plugin') {
					// Clear the install error and reset status, then re-run install
					$plugin = Plugin::get_by_plugin_name($plugin_name);
					if (!$plugin) {
						$message = 'Plugin record not found.';
						$message_type = 'warning';
					} else {
						$plugin->set('plg_install_error', null);
						$plugin->set('plg_status', 'inactive');
						$plugin->save();

						try {
							$root_request_id = RootRequest::submit('install_plugin',
								array('name' => $plugin_name), (int)$session->get_user_id());
							$message = 'Plugin "' . htmlspecialchars($plugin_name) . '" is queued for repair.';
							$message_type = 'success';
						} catch (Exception $e) {
							$message = 'Plugin repair failed: ' . htmlspecialchars($e->getMessage());
							$message_type = 'danger';
						}
					}

				} else {
					$message = 'Invalid action.';
					$message_type = 'danger';
				}
			} catch (Exception $e) {
				$message = 'Error: ' . htmlspecialchars($e->getMessage());
				$message_type = 'danger';
			}
		}
	}

	// A removal root has finished since: the row remembers it, so files put
	// back later are never offered for removal again.
	try {
		SystemBase::server_initiated_write(function () {
			PluginManager::getInstance()->recordFinishedRemovals();
		});
	} catch (Throwable $e) {
		error_log('admin_plugins_logic: a finished removal could not be noted on its plugin\'s row: ' . $e->getMessage());
	}

	// Get all plugins with their status
	$plugins = MultiPlugin::get_all_plugins_with_status();

	// An uninstalled plugin whose files are gone has one action, Install, and
	// only when the upgrade source still publishes it. The published names
	// are looked up only when such a row exists, from the day-old copy
	// MarketplaceClient keeps (the record is permanent; the page must not
	// ask the source on every load). null means nothing is known, in which
	// case Install is offered and the request's transcript says the truth.
	$published_plugins = null;
	foreach ($plugins as $entry) {
		if ($entry['plugin'] && $entry['plugin']->is_uninstalled() && !$entry['directory_exists']) {
			try {
				$published_plugins = MarketplaceClient::published_names('plugins');
			} catch (Throwable $e) {
				error_log('admin_plugins_logic: catalog lookup failed: ' . $e->getMessage());
			}
			break;
		}
	}

	// The version the source ships for each forked plugin, so the Local fork
	// badge can say how far behind the fork is. From the day-old copy, looked
	// up only when a fork exists; null means nothing is known. The root node's
	// catalog is its own tree, so there it would compare a fork with itself.
	$fork_versions = null;
	foreach ($plugins as $entry) {
		if (MarketplaceClient::is_root()) {
			break;
		}
		if ($entry['plugin'] && $entry['directory_exists'] && !$entry['plugin']->receives_upgrades()
				&& !SandboxPlugins::isSandboxed($entry['name'])) {
			try {
				$fork_versions = MarketplaceClient::published_versions('plugins');
			} catch (Throwable $e) {
				error_log('admin_plugins_logic: catalog version lookup failed: ' . $e->getMessage());
			}
			break;
		}
	}

	// What each local fork started from and which files differ since: name =>
	// ForkRecord::of()'s answer. Reads the fork's own folder and the node's
	// keys; a page with no fork reads nothing.
	$fork_records = array();
	foreach ($plugins as $entry) {
		if ($entry['plugin'] && $entry['directory_exists'] && !$entry['plugin']->receives_upgrades()
				&& !SandboxPlugins::isSandboxed($entry['name'])) {
			$fork_records[$entry['name']] = ForkRecord::of(PathHelper::getAbsolutePath('plugins/' . $entry['name']));
		}
	}

	// The security fixes each local fork lacks: the ones its source lists
	// that its own manifest does not. From the catalog this site remembers,
	// so a page load asks nothing of the source; "not known" has a reason.
	$fork_security = array();
	foreach (array_keys($fork_records) as $fork_name) {
		$fork_security[$fork_name] = ForkRecord::lacksFromSource(PathHelper::getAbsolutePath('plugins/' . $fork_name), 'plugin', (string)$fork_name);
	}

	// Where a local fork may not be made, per plugin: name => the sentence
	// (AbstractExtensionManager::forkRefusal). Only the site releases come
	// from and a site that passes releases on have any; every other site
	// asks nothing here. The page then offers no way to make one.
	$fork_refusals = array();
	if (DeploymentHelper::isOriginNode() || DeploymentHelper::republishes()) {
		$refusal_manager = new PluginManager();
		foreach ($plugins as $entry) {
			if ($entry['plugin'] && $entry['directory_exists']) {
				$why = $refusal_manager->forkRefusal($entry['name']);
				if ($why !== '') {
					$fork_refusals[$entry['name']] = $why;
				}
			}
		}
	}

	// Shipped plugins whose files were changed on this site since install:
	// name => the first differing file. A fork is left out (deploys already
	// keep it), and so is anything with no files to check. Reads only the
	// files and the node's own key, so a page load asks nothing of the
	// upgrade source or of root.
	$edited = array();
	foreach ($plugins as $entry) {
		if (!$entry['plugin'] || !$entry['directory_exists'] || $entry['plugin']->is_uninstalled()
			|| !$entry['plugin']->receives_upgrades()) {
			continue;
		}
		$verdict = PackageSignature::editedSinceInstall(PathHelper::getAbsolutePath('plugins/' . $entry['name']));
		if ($verdict !== null) {
			$edited[$entry['name']] = (string)$verdict->file;
		}
	}

	// Determine which active plugins declare provisioners. This only reads
	// plugin.json manifests — no provisioning checks are run here; those run
	// asynchronously via ajax/check_provisioning.php after the page renders.
	$provisioning_plugins = array();
	try {
		require_once(PathHelper::getIncludePath('includes/PluginProvisioning.php'));
		$provisioning_plugins = array_keys(PluginProvisioning::getProvisioners());
	} catch (Throwable $e) {
		// Non-fatal: the setup indicator simply will not appear.
		error_log('admin_plugins_logic: provisioner discovery failed: ' . $e->getMessage());
	}

	// Each active plugin with a host installer: what its last run did (null
	// when none is recorded). A file read per plugin; nothing is run.
	$installer_status = array();
	try {
		foreach (array_keys(PluginHelper::getActivePlugins()) as $name) {
			if (PluginProvisioning::hasHostInstaller($name)) {
				$installer_status[$name] = PluginInstallerStatus::forPlugin($name);
			}
		}
	} catch (Throwable $e) {
		error_log('admin_plugins_logic: installer status failed: ' . $e->getMessage());
	}

	// Which plugins on disk declare a host_remover (plugin_host_removal.md D7):
	// the host setup line says so. A manifest read per plugin directory;
	// nothing is run.
	$remover_declared = array();
	$plugins_dir = PathHelper::getAbsolutePath('plugins');
	foreach (glob($plugins_dir . '/*/plugin.json') ?: array() as $manifest_path) {
		$dir_name = basename(dirname($manifest_path));
		$remover_declared[$dir_name] = PluginRemoval::declared_remover($dir_name, $plugins_dir) !== '';
	}

	// Run setup again posts to plugin_installer_run, Run removal again to
	// plugin_remover_run, and each comes back here with the request's id, as an
	// uninstalled plugin's transcript link does. Only the kinds those name are
	// shown from the URL.
	if ($root_request_id === '' && !empty($input['installer_request'])) {
		$status = RootRequest::status((string)$input['installer_request']);
		if (in_array($status['kind'], array('run_plugin_installer', 'run_plugin_remover', 'remove_plugin'), true)) {
			$root_request_id = $status['id'];
		}
	}

	return LogicResult::render(array(
		'system_health' => $system_health,
		'installer_status' => $installer_status,
		'remover_declared' => $remover_declared,
		'message' => $message,
		'message_type' => $message_type,
		'plugins' => $plugins,
		'published_plugins' => $published_plugins,
		'provisioning_plugins' => $provisioning_plugins,
		'root_request_id' => $root_request_id,
		'unsigned_warning' => $unsigned_warning,
		'replace_panel' => $replace_panel,
		'restored' => PackageInstallPage::restored('plugin'),
		'fork_versions' => $fork_versions,
		'fork_records' => $fork_records,
		'fork_security' => $fork_security,
		'fork_refusals' => $fork_refusals,
		'edited' => $edited,
		'root_actor_notice' => AdminPage::root_actor_notice()
	));
}

/**
 * What Sync with Filesystem did, for the page: array(html, alert type). Only a
 * sync with nothing to fix is green.
 *
 * @param array $result PluginManager::sync()'s answer
 */
function admin_plugins_sync_message(array $result): array {
	$parts = [];
	if (!empty($result['added'])) {
		$parts[] = count($result['added']) . ' new plugin(s) discovered';
	}
	if (!empty($result['updated'])) {
		$parts[] = count($result['updated']) . ' plugin(s) updated';
	}
	if (!empty($result['table_messages'])) {
		$parts[] = count($result['table_messages']) . ' table change(s)';
	}
	$applied = count(array_filter($result['migrations_run'] ?? [], function ($m) { return $m['outcome'] === 'applied'; }));
	if ($applied) {
		$parts[] = $applied . ' migration(s) applied';
	}
	if (!empty($result['deletion_rule_messages'])) {
		$parts[] = count($result['deletion_rule_messages']) . ' deletion-rule notice(s)';
	}

	// A migration that failed is not 'up to date': it runs again at
	// the next sync, and until then the plugin works on old data.
	$failed = count(array_filter($result['migrations_run'] ?? [], function ($m) { return $m['outcome'] === 'failed'; }));
	if ($failed) {
		$result['warnings'][] = $failed . ' migration(s) failed; each is tried again at the next sync';
	}

	if (empty($parts) && $failed) {
		$message = 'Sync finished.';
	} elseif (empty($parts)) {
		$message = 'Sync complete. Everything is up to date.';
	} else {
		$message = 'Sync complete: ' . implode(', ', $parts) . '.';
	}
	if (!empty($result['table_messages'])) {
		$message .= '<br><small>' . htmlspecialchars(implode('; ', $result['table_messages'])) . '</small>';
	}
	if (!empty($result['migration_messages'])) {
		$message .= '<br><small>Migrations: ' . htmlspecialchars(implode('; ', $result['migration_messages'])) . '</small>';
	}
	if (!empty($result['warnings'])) {
		$message .= '<br><strong>Needs attention:</strong> ' . htmlspecialchars(implode('; ', $result['warnings']));
	}
	if (!empty($result['deletion_rule_messages'])) {
		$message .= '<br><small>Deletion rules: ' . htmlspecialchars(implode('; ', $result['deletion_rule_messages'])) . '</small>';
	}
	// A clash to fix outranks "Sync complete".
	return array($message, empty($result['warnings']) ? 'success' : 'warning');
}

?>
