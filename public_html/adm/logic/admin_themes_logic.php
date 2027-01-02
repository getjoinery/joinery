<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

/**
 * admin_themes_logic — the Themes page.
 *
 * @version 1.13 - restored: the themes a restore kept from its backup, and the three answers about one
 * @version 1.12 - a site that serves releases makes no local fork of a package its release holds: mark_preserved is
 *                 refused there (AbstractExtensionManager::forkRefusal), and fork_refusals tells the page not to offer it
 * @version 1.11 - fork_security: the security fixes each local fork lacks (ForkRecord::lacksFromSource)
 * @version 1.10 - fork_records: what each local fork started from and which files differ (ForkRecord)
 * @version 1.9 - missing_look: the chosen look while its files are missing
 * @version 1.8 - Permanently Delete is a root request, whose panel ?removal_request= shows again; the row of a
 *                deleted theme goes as the page loads once its files are gone
 * @version 1.7 - Sync names the page blocks it could not register (warning)
 * @version 1.6 - ?download=NAME sends the installed copy as a ZIP; an upload from a theme's own row must hold that theme
 * @version 1.5 - Activate registers a theme that is on disk and not yet registered, where it answered
 *                'not found in database' (home.demona.org, 2026-12-02)
 * @version 1.4 - `edited`: shipped themes whose files changed here since
 *                install, for Edited since install and Keep my changes
 *                (specs/local_edits_detected.md)
 * @version 1.3 - an upload of an installed name shows the replace panel
 *                (Replace / Discard) instead of queueing; the Local fork badge
 *                with the shipped version beside it (specs/package_replace_on_upload.md WP2, WP3)
 * @version 1.2 - Apply and Remove for a style theme: the look slot beside the
 *                page theme (specs/style_themes.md WP4)
 * @version 1.1 - an upload is a root request that root verifies; a refused
 *                one shows the warning and Install anyway (specs/package_signing.md WP6)
 */
function admin_themes_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('data/themes_class.php'));
	require_once(PathHelper::getIncludePath('includes/ThemeManager.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$theme_manager = ThemeManager::getInstance();
	$message = '';
	$warning = '';
	$error = '';
	// Set when an action was queued for the root actor rather than done here.
	$root_request_id = '';
	// Set when root refused an uploaded package as not ours and the operator
	// is looking at the warning (specs/package_signing.md WP6).
	$unsigned_warning = null;
	// Set when an upload names an installed theme and the operator is asked
	// to replace it or discard the upload (specs/package_replace_on_upload.md).
	$replace_panel = null;

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	$action = LibraryFunctions::isFormSubmission() ? ($input['action'] ?? null) : null;
	if (!$action && isset($input['download'])) {
		// Download is a read, so it is a link: the installed copy as a ZIP.
		Access::demand(10, $session);
		try {
			$theme_manager->sendZip((string)$input['download']);
		} catch (Exception $e) {
			$error = 'Download failed: ' . $e->getMessage();
		}
	} elseif (isset($input['unsigned'])) {
		// Root refused an upload as not ours: show the warning for it.
		Access::demand(10, $session);
		$why = '';
		$unsigned_warning = PackageInstallPage::refused('theme', (string)$input['unsigned'], $session, $why);
		if ($unsigned_warning === null) {
			$error = $why;
		}
	} elseif ($action || $input) {
		try {
			if ($action) {
				// Every action but a look installs, activates or removes code.
				if (!in_array($action, array('apply_look', 'remove_look'), true)) {
					Access::demand(10, $session);
				}
				switch ($action) {
					case 'activate':
						$theme_name = $input['theme_name'];

						// Gate activation on theme's requires.joinery (if any). Fail closed with
						// a clear error that matches the badge format on the themes list page.
						$req_path = PathHelper::getAbsolutePath("theme/{$theme_name}/theme.json");
						if (file_exists($req_path)) {
							$req_manifest = json_decode(file_get_contents($req_path), true);
							if (!empty($req_manifest['requires']['joinery'])) {
								require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
								$jv = LibraryFunctions::get_joinery_version();
								$required = $req_manifest['requires']['joinery'];
								$op = '>=';
								$ver = $required;
								if (preg_match('/^([><=]+)(.+)$/', $required, $m)) { $op = $m[1]; $ver = $m[2]; }
								if ($jv === '') {
									throw new Exception("Cannot activate theme '$theme_name': requires Joinery $required, but installed Joinery version could not be determined.");
								}
								if (!version_compare($jv, $ver, $op)) {
									throw new Exception("Cannot activate theme '$theme_name': requires Joinery $required, this site is $jv.");
								}
							}
						}

						// setActiveTheme(), not activate(): the list shows a theme that is
						// on disk and not yet registered, and this registers it first.
						$theme_manager->setActiveTheme($theme_name);
						$message = "Theme '$theme_name' activated successfully.";

						// Warn if activating a deprecated theme
						$manifest_path = PathHelper::getAbsolutePath("theme/{$theme_name}/theme.json");
						if (file_exists($manifest_path)) {
							$manifest = json_decode(file_get_contents($manifest_path), true);
							if (!empty($manifest['deprecated'])) {
								$replacement = $manifest['superseded_by'] ?? null;
								$message .= $replacement
									? " Warning: this theme is deprecated. Use '$replacement' instead."
									: " Warning: this theme is deprecated.";
							}
						}
						break;

					// The flag lives in two places because two readers need it:
					// the database row, which the admin list shows, and
					// theme.json, which is what the upgrade actually consults
					// on the target site. The manifest is in the code tree, so
					// writing it is a root request (specs/read_only_tree.md);
					// the row is written here and now so the page tells the
					// truth immediately.
					case 'mark_upgradable':
					case 'mark_preserved':
						$theme_name = $input['theme_name'];
						$upgradable = ($action === 'mark_upgradable');
						$theme = Theme::get_by_theme_name($theme_name);
						// The site releases come from, and a site that passes
						// releases on, make no fork of a package their release
						// holds. Turning updates on is never refused: it is the
						// way out of a fork that is already there.
						if (!$upgradable && ($why = $theme_manager->forkRefusal($theme_name)) !== '') {
							throw new Exception($why);
						}
						if ($theme) {
							$theme->set('thm_receives_upgrades', $upgradable);
							$theme->save();
							$root_request_id = RootRequest::submit('set_receives_upgrades',
								array('type' => 'theme', 'name' => $theme_name, 'value' => $upgradable),
								(int)$session->get_user_id());
							$message = $upgradable
								? "The next deploy will replace your copy of '$theme_name' with the version Joinery ships."
								: "Theme '$theme_name' is a local fork: deploys leave it alone until Updates from Joinery is turned on.";
						}
						break;

					case 'upload':
						// Unpacked and checked here, under uploads/staging,
						// outside the tree. Root is then asked to install it,
						// and root verifies it against the release key before
						// it moves a byte (RootRequest::PACKAGE_KIND): ours
						// installs, anything else comes back as the warning.
						// An installed name is not queued: the replace panel
						// asks first.
						if (isset($_FILES['theme_zip']) && $_FILES['theme_zip']['error'] === UPLOAD_ERR_OK) {
							$outcome = PackageInstallPage::upload('theme', $_FILES['theme_zip']['tmp_name'], (int)$session->get_user_id(), (string)($input['expect_name'] ?? ''));
							if ($outcome['outcome'] === 'pending_replace') {
								$why = '';
								$replace_panel = PackageInstallPage::pending('theme', $outcome['staged_dir'], $why);
								if ($replace_panel === null) {
									throw new Exception($why);
								}
							} else {
								$root_request_id = $outcome['request_id'];
								$message = "Theme '" . $outcome['name'] . "' was unpacked and checked, and root is asked to verify and install it.";
							}
						} else {
							$error = "Upload failed. Please check the file and try again.";
						}
						break;

					case 'replace_staged':
					case 'discard_staged':
						// The replace panel's two answers. Replace queues the
						// request with replace: true; Discard removes the
						// staged upload. Both carry the panel's token and the
						// staged directory, checked against staging.
						$formwriter = new FormWriterV2HTML5(PackageInstallPage::REPLACE_FORM_ID);
						$staged_dir = (string)($input['staged_dir'] ?? '');
						if (!$formwriter->validateCSRF($input)) {
							throw new Exception('Invalid or expired request token. Please try again.');
						}
						if ($action === 'replace_staged') {
							$root_request_id = PackageInstallPage::confirmReplace('theme', $staged_dir, (int)$session->get_user_id());
							$message = 'Root is asked to verify the uploaded theme and replace the installed copy with it; the previous copy is kept.';
						} else {
							$name = PackageInstallPage::discard('theme', $staged_dir);
							$message = "The uploaded copy of '$name' is discarded. Nothing was changed.";
						}
						break;

					case 'restored_put_back':
					case 'restored_use_shipped':
					case 'restored_discard':
						// The answers about a theme a restore kept from its backup.
						$answer = PackageInstallPage::answerRestored('theme', $input, (int)$session->get_user_id());
						$replace_panel = $answer['replace_panel'];
						$root_request_id = $answer['request_id'];
						$message = $answer['message'];
						break;

					case 'install_anyway':
						// The owner has read the warning. Behind the
						// second-factor step-up; then the acknowledgement is
						// minted and root is asked again, this time with it.
						$formwriter = new FormWriterV2HTML5(PackageInstallPage::FORM_ID);
						$request_id = (string)($input['request'] ?? '');
						if (!$formwriter->validateCSRF($input)) {
							throw new Exception('Invalid or expired request token. Please try again.');
						}
						$outcome = PackageInstallPage::acknowledge('theme', $request_id, $session,
							'/admin/admin_themes?unsigned=' . rawurlencode($request_id));
						if ($outcome instanceof LogicResult) {
							return $outcome;            // confirm the second factor, then press again
						}
						$root_request_id = $outcome;
						$message = 'Acknowledged. Root is asked to install the unsigned theme under the unsigned restrictions.';
						break;

					// The look slot: a style theme layers over the active page
					// theme instead of replacing it. Both writes go through the
					// vault gate the theme_look setting declares.
					case 'apply_look':
						$theme_name = (string)($input['theme_name'] ?? '');
						$theme_manager->applyLook($theme_name);
						$message = "'$theme_name' is applied as the look. Your page theme stays active.";
						break;

					case 'remove_look':
						$theme_manager->removeLook();
						$message = 'The look is removed. Pages use the active theme\'s styling alone.';
						break;

					case 'delete':
						$theme_name = $input['theme_name'];
						// deleteTheme() refuses a system theme, the active theme and the
						// applied look; the files are root's to remove, by request.
						$root_request_id = $theme_manager->deleteTheme($theme_name, (int)$session->get_user_id());
						$message = $root_request_id === ''
							? "Theme '$theme_name' is deleted. Its files were already gone."
							: "Theme '$theme_name' is being deleted. The host removes its files within a few minutes.";
						break;

					case 'sync_filesystem':
						$result = $theme_manager->sync(array('judge_found' => true));

						$parts = [];
						if (!empty($result['added'])) {
							$parts[] = count($result['added']) . ' new theme(s) discovered';
						}
						if (!empty($result['updated'])) {
							$parts[] = count($result['updated']) . ' theme(s) updated';
						}
						if (!empty($result['look_cleared'])) {
							$parts[] = 'look cleared (' . $result['look_cleared'] . ')';
						}
						if (!empty($result['components'])) {
							$c = $result['components'];
							$component_parts = [];
							if (!empty($c['created']) && $c['created'] > 0) $component_parts[] = $c['created'] . ' created';
							if (!empty($c['updated']) && $c['updated'] > 0) $component_parts[] = $c['updated'] . ' updated';
							if (!empty($c['deactivated']) && $c['deactivated'] > 0) $component_parts[] = $c['deactivated'] . ' deactivated';
							if (!empty($component_parts)) {
								$parts[] = 'components: ' . implode(', ', $component_parts);
							}
						}

						$refused = $result['components']['failed'] ?? array();
						if ($refused) {
							$warning = 'Not registered: ' . implode('; ', array_map(function ($key) use ($refused) {
								return $key . ' (' . $refused[$key] . ')';
							}, array_keys($refused)));
						}

						if (empty($parts) && $refused) {
							$message = 'Sync finished.';
						} elseif (empty($parts)) {
							$message = 'Sync complete. Everything is up to date.';
						} else {
							$message = 'Sync complete: ' . implode(', ', $parts) . '.';
						}
						break;
				}
			}
		} catch (Exception $e) {
			$error = $e->getMessage();
		}
	}

	// The transcript link of a theme being deleted comes back here with its
	// request's id. Only that kind is shown from the URL.
	if ($root_request_id === '' && !empty($input['removal_request'])) {
		$status = RootRequest::status((string)$input['removal_request']);
		if ($status['kind'] === 'remove_theme') {
			$root_request_id = $status['id'];
		}
	}

	// The row of a deleted theme whose files root has removed since.
	try {
		SystemBase::server_initiated_write(function () use ($theme_manager) {
			$theme_manager->dropRemoved();
		});
	} catch (Throwable $e) {
		error_log('admin_themes_logic: a deleted theme\'s row could not be removed: ' . $e->getMessage());
	}

	// Load current themes (filesystem + database merge)
	$themes = Theme::get_all_themes_with_status();

	// The version the source ships for each forked theme, so the Local fork
	// badge can say how far behind the fork is. From the day-old copy, looked
	// up only when a fork exists; null means nothing is known. The root node's
	// catalog is its own tree, so there it would compare a fork with itself.
	$fork_versions = null;
	foreach ($themes as $entry) {
		if (MarketplaceClient::is_root()) {
			break;
		}
		if (!empty($entry['theme']) && $entry['directory_exists'] && !$entry['theme']->receives_upgrades()) {
			try {
				$fork_versions = MarketplaceClient::published_versions('themes');
			} catch (Throwable $e) {
				error_log('admin_themes_logic: catalog version lookup failed: ' . $e->getMessage());
			}
			break;
		}
	}

	// What each local fork started from and which files differ since: name =>
	// ForkRecord::of()'s answer. Reads the fork's own folder and the node's
	// keys; a page with no fork reads nothing.
	$fork_records = array();
	foreach ($themes as $entry) {
		if (!empty($entry['theme']) && $entry['directory_exists'] && !$entry['theme']->receives_upgrades()) {
			$fork_records[$entry['name']] = ForkRecord::of(PathHelper::getAbsolutePath('theme/' . $entry['name']));
		}
	}

	// The security fixes each local fork lacks: the ones its source lists
	// that its own manifest does not. From the catalog this site remembers,
	// so a page load asks nothing of the source; "not known" has a reason.
	$fork_security = array();
	foreach (array_keys($fork_records) as $fork_name) {
		$fork_security[$fork_name] = ForkRecord::lacksFromSource(PathHelper::getAbsolutePath('theme/' . $fork_name), 'theme', (string)$fork_name);
	}

	// Where a local fork may not be made, per theme: name => the sentence
	// (AbstractExtensionManager::forkRefusal). Only the site releases come
	// from and a site that passes releases on have any; every other site
	// asks nothing here. The page then offers no way to make one.
	$fork_refusals = array();
	if (DeploymentHelper::isOriginNode() || DeploymentHelper::republishes()) {
		foreach ($themes as $entry) {
			if (!empty($entry['theme']) && $entry['directory_exists']) {
				$why = $theme_manager->forkRefusal($entry['name']);
				if ($why !== '') {
					$fork_refusals[$entry['name']] = $why;
				}
			}
		}
	}

	// Shipped themes whose files were changed on this site since install:
	// name => the first differing file. A fork is left out (deploys already
	// keep it). Reads only the files and the node's own key, so a page load
	// asks nothing of the upgrade source or of root.
	$edited = array();
	foreach ($themes as $entry) {
		if (empty($entry['theme']) || !$entry['directory_exists'] || !$entry['theme']->receives_upgrades()) {
			continue;
		}
		$verdict = PackageSignature::editedSinceInstall(PathHelper::getAbsolutePath('theme/' . $entry['name']));
		if ($verdict !== null) {
			$edited[$entry['name']] = (string)$verdict->file;
		}
	}

	return LogicResult::render(array(
		'message' => $message,
		'warning' => $warning,
		'error' => $error,
		'themes' => $themes,
		'replace_panel' => $replace_panel,
		'restored' => PackageInstallPage::restored('theme'),
		'fork_versions' => $fork_versions,
		'fork_records' => $fork_records,
		'fork_security' => $fork_security,
		'fork_refusals' => $fork_refusals,
		'edited' => $edited,
		// The two slots: the page theme and the look (specs/style_themes.md).
		'page_theme' => (string)Globalvars::get_instance()->get_setting('theme_template', true, true),
		'look' => $theme_manager->activeLook(),
		'missing_look' => $theme_manager->missingLook(),
		'root_request_id' => $root_request_id,
		'unsigned_warning' => $unsigned_warning,
		'root_actor_notice' => AdminPage::root_actor_notice()
	));
}
?>
