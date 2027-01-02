<?php
/** @joinery-admin class=config */
// @version 1.34 - the plugins a restore kept from its backup, each with its three answers; a plugin switched off because one it requires has no files says so
// @version 1.33 - the question before an uninstall says when a plugin was never installed, so nothing but its files goes
// @version 1.32 - where a local fork may not be made (the site releases come from, a site that passes releases on) the Updates switch and Keep my changes are not offered
// @version 1.31 - a local fork lists the security fixes its source lists and its own manifest does not, or says that is not known
// @version 1.30 - a local fork says what it started from and which files differ; its hover no longer says it was uploaded
// @version 1.29 - a plugin whose files are missing says what becomes of it, and one that is off offers Uninstall
// @version 1.28 - the question before an uninstall says when photos, earlier versions and search texts go too
// @version 1.27 - Deactivate asks first, saying what stops and what stays
// @version 1.26 - a plugin whose files were put back after its removal offers Install however long ago the removal was
// @version 1.25 - an uninstalled plugin whose files root did not remove says so and offers Run removal again, host remover or not
// @version 1.24 - a plugin the compatibility check found something missing for says what, where and in which plugin, with Keep it off, Switch on anyway and Dismiss
// @version 1.23 - table cells that are HTML are built with Markup and handed to disprow as they are
// @version 1.23 - an extension is listed directly under the plugin it extends and says so; a plugin says which plugins it uses
// @version 1.22 - an In development badge for a plugin whose status is development
// @version 1.21 - a plugin the upgrade source does not publish has no Updates switch and no Local fork badge
// @version 1.20 - Download and Replace with upload in each row's Actions; updates from Joinery are an on/off switch in the row
// @version 1.19 - areas show why one is not at its word; no Addresses link
// @version 1.18 - a plugin with areas shows where each answers, and links to Addresses (admin_plugin_addresses); a word core now answers too is warned of at the top
// @version 1.17 - a sandboxed plugin whose rows can block a delete links to them (Rows that block deletes)
// @version 1.16 - a sandboxed plugin's public pages count among the pages its view draws
// @version 1.15 - an uninstalled plugin whose files are back on disk after its removal finished offers Install; a
//                not-yet-installed sandboxed plugin shows its manifest's name, description and version
// @version 1.14 - a sandboxed plugin whose view draws pages says they are not shown without the strict script policy
// @version 1.13 - on a shared host the upload box says sandboxed plugins are not installed here
// @version 1.12 - a full-width bar above the list leads to the Marketplace (AdminPage::marketplace_bar)
// @version 1.11 - the upload box offers a sandboxed plugin only while they are switched on (SandboxPlugins::enabled())
// @version 1.10 - each action is a single-button POST form or a link; the page's script is assets/js/admin-plugins.js (no inline script)
// @version 1.9 - the host setup line says whether the plugin declares a host remover; an uninstalled plugin's row
//               names the removal request's kind, links its transcript and offers Run removal again when it
//               failed (specs/plugin_host_removal.md D7)
// @version 1.8 - Host setup: each active plugin with a host installer shows its last install run and Run setup
//               again, which also replaces the sudo command on an unmet setup check
//               (plugin_installer_from_the_browser.md)
// @version 1.7 - Waiting for approval says why: a lapsed approval (access off) or a newer version asking for more
// @version 1.6 - a sandboxed plugin: the Sandboxed badge, Waiting for approval, Review and activate / What it may do
//               (admin_sandbox_approve) in place of Activate while it waits on an approval; never a fork
// @version 1.5 - the Edited since install badge naming the first changed file, and Keep my changes in place of Disable upgrade for an edited plugin (specs/local_edits_detected.md)
// @version 1.4 - Deactivate / Activate and the active count read plg_active (is_active()), never
//                plg_status: a running plugin whose status says 'stale' was offered Activate and Uninstall
// @version 1.3 - the replace panel for an upload of an installed name; the Local fork badge with the shipped version; Disable upgrade / Allow upgrade (specs/package_replace_on_upload.md WP2, WP3)
// @version 1.2 - the Uninstalled row: data removed, files being removed by the host, then Install (specs/post_release_fleet_defects.md B1)
// @version 1.1 - the Unsigned badge, the warning block and the request panel's hand-off (specs/package_signing.md WP6)

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/plugins_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('includes/PluginManager.php'));

require_once(PathHelper::getIncludePath('adm/logic/admin_plugins_logic.php'));

$page_vars = process_logic(admin_plugins_logic(array_merge($_GET, $_POST)));

$session = SessionControl::get_instance();

$page = new AdminPage();
$message = $page_vars['message'];
$message_type = $page_vars['message_type'];
$system_health = $page_vars['system_health'];
$plugins = $page_vars['plugins'];

// An extension is listed directly under the plugin it extends, in the order
// the list came in otherwise. One with no such plugin on this site keeps its place.
$plugin_display_names = array();
$extensions_of = array();
foreach ($plugins as $listed) {
    $plugin_display_names[$listed['name']] = $listed['display_name'];
}
foreach ($plugins as $listed) {
    $parent = $listed['extends'] ?? null;
    if ($parent !== null && isset($plugin_display_names[$parent])) {
        $extensions_of[$parent][] = $listed;
    }
}
$ordered_plugins = array();
foreach ($plugins as $listed) {
    $parent = $listed['extends'] ?? null;
    if ($parent !== null && isset($plugin_display_names[$parent])) {
        continue;
    }
    $ordered_plugins[] = $listed;
    foreach ($extensions_of[$listed['name']] ?? array() as $extension) {
        $ordered_plugins[] = $extension;
    }
}
$plugins = $ordered_plugins;
$provisioning_plugins = $page_vars['provisioning_plugins'] ?? array();
// name => the last host installer run (null: not run yet), for every active
// plugin with a host installer (PluginInstallerStatus).
$installer_status = $page_vars['installer_status'] ?? array();
// name => whether the plugin on disk declares a host_remover (the host setup
// line says so).
$remover_declared = $page_vars['remover_declared'] ?? array();
// Run setup again and Run removal again queue a root request, which the API
// takes from a superadmin.
$can_run_installer = Access::permits(10, $session);
// What a plugin whose setup has not run yet is waiting for; read once.
$installer_next = RootRequest::actorState() === 'present'
    ? 'the server runs it shortly'
    : RootRequest::actorWarning();
// Names the upgrade source publishes; null when it was not asked or did not answer.
$published_plugins = $page_vars['published_plugins'] ?? null;
// Installing a plugin writes the code tree, which only root does here, so the
// page shows the queued request's progress rather than claiming it is finished
// (specs/read_only_tree.md).
$root_request_id = $page_vars['root_request_id'] ?? '';
$root_actor_notice = $page_vars['root_actor_notice'] ?? '';
// Root refused an uploaded package as not ours: the warning, and Install
// anyway (specs/package_signing.md WP6).
$unsigned_warning = $page_vars['unsigned_warning'] ?? null;
// An upload names an installed plugin: both copies side by side, Replace and
// Discard (specs/package_replace_on_upload.md).
$replace_panel = $page_vars['replace_panel'] ?? null;
// name => version the source ships, for the Local fork badge; null when unknown.
$fork_versions = $page_vars['fork_versions'] ?? null;
// name => the first file that differs from the signed listing, for a shipped
// plugin changed here since install (specs/local_edits_detected.md).
$edited = $page_vars['edited'] ?? array();
$edited_help = 'Changed on this site since Joinery shipped it (first difference: %s). The next deploy replaces it with the shipped version';
$fork_help = 'Deploys leave it alone, so it gets no updates from Joinery, including security fixes, until Updates from Joinery is turned on.';
// name => what a local fork started from and which files differ (ForkRecord::of()).
$fork_records = $page_vars['fork_records'] ?? array();
// name => the security fixes a local fork lacks (ForkRecord::lacks()).
$fork_security = $page_vars['fork_security'] ?? array();
// name => why a local fork may not be made here (AbstractExtensionManager::forkRefusal()).
$fork_refusals = $page_vars['fork_refusals'] ?? array();
// The way out of a fork that should not be here. The site releases come from
// has nothing to upgrade from: turning updates on is all of it there.
$fork_undo_tail = DeploymentHelper::isOriginNode() ? '.' : ', then upgrade this site again.';

// Build Options dropdown links
$altlinks = array();
$altlinks['Sync with Filesystem'] = array('post' => '/admin/admin_plugins', 'hidden' => array('action' => 'sync_filesystem'));
$altlinks['Add New'] = '/admin/admin_marketplace';
$altlinks['Upload ZIP'] = '/admin/admin_plugins?show_upload=1';

$page->admin_header(array(
    'menu-id' => 'system-plugins',
    'page_title' => 'Plugin Management',
    'readable_title' => 'Plugin Management',
    'breadcrumbs' => array(
        'Settings' => '/admin/admin_settings',
        'Plugins' => '',
    ),
    'session' => $session,
));

$page->begin_box(array('altlinks' => $altlinks));
?>

<div class="row">
    <div class="col-12">

        <?php
        // A word a plugin area holds that core now answers too: the area
        // keeps it, and core's page is not reachable there (§2.8).
        $word_clashes = PluginAreas::coreClashes();
        if (!empty($word_clashes)): ?>
            <div class="alert alert-warning" role="alert">
                <?php foreach ($word_clashes as $clash): ?>
                    <div><?php echo htmlspecialchars($clash); ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($system_health && ($system_health['overall_status'] === 'needs_repair' || $system_health['overall_status'] === 'error')): ?>
            <div class="alert alert-danger" role="alert">
                <h6 class="alert-heading mb-2"><i class="fas fa-exclamation-triangle"></i> System Configuration Issue</h6>
                <p><strong>The plugin system is not properly configured.</strong> Please address the following issues:</p>
                <ul class="mb-3">
                    <?php foreach ($system_health['issues'] as $issue): ?>
                        <li><?php echo htmlspecialchars($issue); ?></li>
                    <?php endforeach; ?>
                </ul>
                <p class="mb-0"><strong>Recommended action:</strong></p>
                <ul class="mb-0">
                    <?php foreach ($system_health['recommendations'] as $recommendation): ?>
                        <li><?php echo htmlspecialchars($recommendation); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($message): ?>
            <div class="alert alert-<?php echo $message_type; ?>" role="alert">
                <?php echo $message; ?>
                <button type="button" class="alert-close" aria-label="Close">&times;</button>
            </div>
        <?php endif; ?>

        <?php echo $root_actor_notice; ?>
        <?php if ($unsigned_warning): ?>
            <?= PackageInstallPage::warning_html($unsigned_warning, '/admin/admin_plugins', $page) ?>
        <?php endif; ?>
        <?php if ($replace_panel): ?>
            <?= PackageInstallPage::replace_html($replace_panel, '/admin/admin_plugins', $page) ?>
        <?php endif; ?>
        <?= PackageInstallPage::restored_html($page_vars['restored'] ?? array(), '/admin/admin_plugins', $page) ?>
        <?php if ($root_request_id): ?>
            <?php echo AdminPage::root_request_panel($root_request_id,
                '/admin/admin_plugins?unsigned=' . rawurlencode($root_request_id)); ?>
        <?php endif; ?>

        <?php if (isset($_GET['show_upload'])): ?>
        <?php
        // Opened from a plugin's own row: the upload is for that plugin only.
        $replace_name = (string)($_GET['replace'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/', $replace_name) || !is_dir(PathHelper::getAbsolutePath('plugins/' . $replace_name))) {
            $replace_name = '';
        }
        ?>
        <!-- Upload Plugin Form -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><?php echo $replace_name !== '' ? 'Replace ' . htmlspecialchars($replace_name) : 'Upload New Plugin'; ?></h5>
            </div>
            <div class="card-body">
                <form method="post" action="/admin/admin_plugins" enctype="multipart/form-data" class="row g-3">
                    <?php if ($replace_name !== ''): ?>
                    <input type="hidden" name="expect_name" value="<?php echo htmlspecialchars($replace_name); ?>">
                    <?php endif; ?>
                    <div class="col-md-8">
                        <input type="file" name="plugin_zip" class="form-control" accept=".zip" required>
                        <div class="form-text">
                            <?php echo SandboxPlugins::enabled()
                                ? 'Upload a ZIP of a plugin: a native one (with plugin.json), or an experimental sandboxed one (manifest.json and a src folder).'
                                : 'Upload a ZIP of a plugin (with plugin.json).'
                                    . (SandboxPlugins::hostRefuses() ? ' ' . htmlspecialchars(SandboxPlugins::SHARED_HOST_MESSAGE) : ''); ?>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <button type="submit" name="action" value="upload" class="btn btn-primary">
                            <i class="fas fa-upload"></i> <?php echo $replace_name !== '' ? 'Upload replacement' : 'Upload Plugin'; ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php echo AdminPage::marketplace_bar('plugins'); ?>

        <?php if (empty($plugins)): ?>
            <div class="alert alert-warning">
                <strong>No plugins found.</strong> Create plugin directories in <code>/plugins/</code> to manage them here.
            </div>
        <?php else: ?>

            <?php
            // Set up table headers
            $headers = array('Plugin', 'Description', 'Version', 'Status', 'Actions');

            // Set up table options
            $table_options = array(
                'title' => 'Plugin Status Overview'
            );

            // Start the table
            $page->tableheader($headers, $table_options);

            // Display each plugin row
            foreach ($plugins as $plugin) {
                $rowvalues = array();

                // Plugin name column
                $plugin_cell = Markup::format('<strong>%s</strong>', $plugin['display_name']);
                if ($plugin['display_name'] !== $plugin['name']) {
                    $plugin_cell = Markup::format('%s<br><small class="text-muted">%s</small>', $plugin_cell, $plugin['name']);
                }
                if ($plugin['author']) {
                    $plugin_cell = Markup::format('%s<br><small class="text-muted">by %s</small>', $plugin_cell, $plugin['author']);
                }
                // What it says of other plugins (plugin.json extends and uses).
                if (!empty($plugin['extends'])) {
                    $plugin_cell = Markup::format('%s<br><small class="text-muted">Extension of %s</small>', $plugin_cell,
                        $plugin_display_names[$plugin['extends']] ?? $plugin['extends']);
                }
                if (!empty($plugin['uses'])) {
                    $used_names = array();
                    foreach ($plugin['uses'] as $used) {
                        $used_names[] = $plugin_display_names[$used] ?? $used;
                    }
                    $plugin_cell = Markup::format('%s<br><small class="text-muted" title="It reaches into these plugins directly, where they are on.">Uses: %s</small>',
                        $plugin_cell, implode(', ', $used_names));
                }
                // What the compatibility check stored for it: what it names that
                // a plugin it is built on does not have, and the check's one line.
                $compat = $plugin['compatibility'] ?? array();
                $compat_items = PluginCompatibilityState::openItems($compat);
                $compat_button = function ($label, $action, $confirm = '') use ($plugin) {
                    $opts = array('hidden' => array('action' => $action, 'plugin_name' => (string)$plugin['name']), 'class' => 'btn btn-sm btn-outline-secondary');
                    if ($confirm !== '') {
                        $opts['confirm'] = $confirm;
                    }
                    return Markup::of(AdminPage::action_button($label, '/admin/admin_plugins', $opts));
                };
                if (!empty($compat_items)) {
                    if (!empty($compat['left_on'])) {
                        $compat_lead = 'It no longer fits a plugin it is built on, and was left on because the active theme needs it:';
                    } elseif (!empty($compat['off_by_check'])) {
                        $compat_lead = 'Switched off because it no longer fits a plugin it is built on. It comes back on by itself when they fit:';
                    } else {
                        $compat_lead = 'It cannot be switched on until it fits the plugin it is built on:';
                    }
                    $compat_lines = array();
                    foreach ($compat_items as $compat_item) {
                        $compat_lines[] = Markup::format('<li><small>%s</small></li>', PluginCompatibility::describe($compat_item));
                    }
                    $plugin_cell = Markup::format('%s<div class="text-danger" style="margin-top:.4rem"><small>%s</small><ul style="margin:.2rem 0 .3rem 1.1rem;padding:0">%s</ul></div>',
                        $plugin_cell, $compat_lead, Markup::join($compat_lines));
                    $compat_buttons = array();
                    if (!empty($compat['off_by_check'])) {
                        $compat_buttons[] = $compat_button('Keep it off', 'compat_keep_off');
                    }
                    if (!empty($compat['left_on']) && !empty($plugin['is_active']) && Access::permits(10, $session)) {
                        $compat_buttons[] = $compat_button('Keep it on anyway', 'compat_switch_on_anyway',
                            'Keep this plugin on and stop warning about what it is missing? Pages that reach those things will fail.');
                    }
                    if (empty($plugin['is_active']) && Access::permits(10, $session)) {
                        $compat_buttons[] = $compat_button('Switch on anyway', 'compat_switch_on_anyway',
                            'Switch this plugin on although the plugin it is built on is missing things it uses? Pages that reach them will fail.');
                    }
                    if ($compat_buttons) {
                        $plugin_cell = Markup::format('%s<div>%s</div>', $plugin_cell, Markup::join($compat_buttons, ' '));
                    }
                } elseif (!empty($compat['off_by_check']) && !empty($compat['because_of'])) {
                    $plugin_cell = Markup::format('%s<div class="text-danger" style="margin-top:.4rem"><small>Switched off with %s, which it requires. It comes back on by itself when that plugin does.</small></div><div>%s</div>',
                        $plugin_cell, $plugin_display_names[$compat['because_of']] ?? $compat['because_of'], $compat_button('Keep it off', 'compat_keep_off'));
                }
                if (!empty($compat['note'])) {
                    $plugin_cell = Markup::format('%s<div style="margin-top:.4rem"><small class="%s">%s</small> %s</div>', $plugin_cell,
                        (($compat['note_kind'] ?? '') === 'failed') ? 'text-danger' : 'text-muted', $compat['note'], $compat_button('Dismiss', 'compat_dismiss_note'));
                }
                array_push($rowvalues, $plugin_cell);

                // Description column
                if ($plugin['description']) {
                    array_push($rowvalues, $plugin['description']);
                } else {
                    array_push($rowvalues, Markup::of('<em class="text-muted">No description available</em>'));
                }

                // Version column
                $version_cell = '';
                if ($plugin['version']) {
                    $version_cell = Markup::format('<code>%s</code>', $plugin['version']);
                } else {
                    $version_cell = Markup::of('<em class="text-muted">Unknown</em>');
                }
                array_push($rowvalues, $version_cell);

                // Status column
                // The badge MultiPlugin::get_all_plugins_with_status() puts in status_badge.
                $status_parts = array($plugin['plugin']
                    ? Markup::of($plugin['plugin']->get_status_badge())
                    : Markup::of('<span class="badge bg-info">Not Installed</span>'));

                // Maturity badge from the manifest status field. Labels only —
                // an experimental plugin installs and updates like a stable one.
                $maturity_badges = array(
                    'development' => Markup::of('<span class="badge bg-warning">In development</span>'),
                    'experimental' => Markup::of('<span class="badge bg-warning">Experimental</span>'),
                    'beta' => Markup::of('<span class="badge bg-info">Beta</span>'),
                    'deprecated' => Markup::of('<span class="badge bg-dark">Deprecated</span>'),
                );
                $maturity = $plugin['maturity'] ?? null;
                if ($maturity && isset($maturity_badges[$maturity])
                    && !($maturity === 'deprecated' && !empty($plugin['deprecated']))) {
                    $status_parts[] = Markup::format(' %s', $maturity_badges[$maturity]);
                }

                // Audience-scoped plugins are absent from other sites' marketplaces,
                // so the operator is told here instead.
                if (!empty($plugin['audience'])) {
                    $status_parts[] = Markup::format(' <span class="badge bg-info" title="Listed only for: %s">Unlisted</span>',
                        implode(', ', $plugin['audience']));
                }

                // A sandboxed plugin: never shipped by a release, so never a
                // fork, and never warned about (it can do only what an admin
                // approved). It says whether it waits on that approval.
                // With its files gone, the row's stored metadata still says.
                $is_sandboxed = $plugin['directory_exists']
                    ? SandboxPlugins::isSandboxed($plugin['name'])
                    : ($plugin['plugin'] && !empty(json_decode((string)$plugin['plugin']->get('plg_metadata'), true)['sandboxed']));
                $waits_on_approval = false;
                if ($is_sandboxed) {
                    $status_parts[] = Markup::of(' <span class="badge bg-info" title="A plugin that reaches the site only in the ways an admin approved.">Sandboxed</span>');
                    if ($plugin['directory_exists'] && $plugin['plugin'] && !$plugin['plugin']->is_uninstalled()) {
                        try {
                            $waits_on_approval = SandboxConsent::needsApproval($plugin['name']);
                        } catch (SandboxManifestException $e) {
                            $waits_on_approval = false;
                        }
                        if ($waits_on_approval && $plugin['plugin']->is_active()) {
                            // Two reasons it waits, and they leave it in different states.
                            $install = SandboxInstall::forPlugin($plugin['name']);
                            $wait_reason = ($install !== null && $install->get('sbi_consent_time') && SandboxConsent::approver($install) === null)
                                ? 'The admin who approved it can no longer give approval (demoted, disabled or deleted), so its access is off until an admin approves it again.'
                                : 'A newer version asks for more than was approved; until it is approved it keeps only what was.';
                            $status_parts[] = Markup::format(' <span class="badge bg-warning" title="%s">Waiting for approval</span>', $wait_reason);
                        }
                        // Pages its own view draws are shown only under the
                        // strict script policy (SandboxPages::NO_STRICT_POLICY).
                        try {
                            $sbx_manifest = SandboxPlugins::manifest($plugin['name']);
                            $draws_pages = false;
                            foreach (array_merge($sbx_manifest->adminPages(), $sbx_manifest->profilePages(), $sbx_manifest->publicPages()) as $sbx_page) {
                                $draws_pages = $draws_pages || SandboxPages::isPluginDrawn($sbx_page);
                            }
                            if ($draws_pages && !SandboxPages::strictScriptsEnforced()) {
                                $status_parts[] = Markup::format(' <span class="badge bg-warning" title="%s">Its pages are not shown</span>', SandboxPages::NO_STRICT_POLICY
                                    . ' Turn on the strict script policy (enforce) under Settings to show them.');
                            }
                        } catch (SandboxManifestException $e) {
                        }
                    }
                }

                // A local fork: the live manifest says receives_upgrades=false,
                // so deploys leave it alone. The badge says the cost, and how
                // far behind the shipped version it is when that is known.
                // Only a package the upgrade source publishes has a version a
                // deploy would put in place; anything else is nobody's fork and
                // has no updates to switch.
                $is_shipped = $plugin['plugin'] && !$is_sandboxed && $plugin['directory_exists']
                    && PluginManager::getInstance()->isShipped($plugin['name']);
                if ($plugin['plugin'] && !$is_sandboxed) {
                    if (!$plugin['plugin']->receives_upgrades() && ($is_shipped || !$plugin['directory_exists'])) {
                        $status_parts[] = Markup::format(' <span class="badge bg-warning" title="%s">Local fork</span>', $fork_help);
                        if (isset($fork_records[$plugin['name']])) {
                            $status_parts[] = Markup::of(PackageInstallPage::fork_record_html($fork_records[$plugin['name']]));
                        }
                        if (isset($fork_security[$plugin['name']])) {
                            $status_parts[] = Markup::of(PackageInstallPage::fork_security_html($fork_security[$plugin['name']], 'plugin'));
                        }
                        $shipped = is_array($fork_versions) ? (string)($fork_versions[$plugin['name']] ?? '') : '';
                        if ($shipped !== '' && $shipped !== (string)$plugin['version']) {
                            $status_parts[] = Markup::format('<br><small class="text-muted">shipped version is %s</small>', $shipped);
                        }
                    }
                    // Shipped by Joinery and changed here since: the next deploy
                    // replaces it unless the operator keeps the changes.
                    if (isset($edited[$plugin['name']])) {
                        $status_parts[] = Markup::format(' <span class="badge bg-warning" title="%s">Edited since install</span>', sprintf($edited_help, $edited[$plugin['name']]) . (isset($fork_refusals[$plugin['name']]) ? '.' : ' unless Keep my changes is pressed.'));
                    }
                    // Whether deploys replace it, as a switch: on is the shipped
                    // copy kept current, off is a local fork. Turning it on ends
                    // a fork and the next deploy replaces the files, so it asks.
                    if ($is_shipped && $plugin['plugin']->get('plg_status') !== Plugin::STATUS_UNINSTALLED) {
                        $updates_on = (bool)$plugin['plugin']->receives_upgrades();
                        $fork_refused = (string)($fork_refusals[$plugin['name']] ?? '');
                        if ($updates_on && $fork_refused !== '') {
                            // A site that serves releases keeps this plugin as its
                            // release has it: there is no fork to make, so no switch.
                            $status_parts[] = Markup::format('<div><span title="%s">Updates from Joinery: always on here</span></div>', $fork_refused);
                        } else {
                            $switch_opts = array(
                                'hidden' => array('action' => $updates_on ? 'mark_preserved' : 'mark_upgradable', 'plugin_name' => (string)$plugin['name']),
                                'switch' => $updates_on,
                            );
                            if (!$updates_on) {
                                $switch_opts['confirm'] = 'The next deploy will replace your copy of ' . $plugin['name'] . ' with the version Joinery ships. Your copy is not kept.';
                                $switch_opts['confirm_label'] = 'Turn on updates';
                            }
                            $status_parts[] = Markup::format('<div>%s</div>', Markup::of(AdminPage::action_button('Updates from Joinery', '/admin/admin_plugins', $switch_opts)));
                            if (!$updates_on && $fork_refused !== '') {
                                // A fork made before this site refused them: the switch is the way out.
                                $status_parts[] = Markup::format('<div class="text-danger" title="%s">This site should hold no local fork: turn Updates from Joinery on%s</div>', $fork_refused, $fork_undo_tail);
                            }
                        }
                    }
                    // Installed on the owner's acknowledgement of the warning:
                    // not built by Joinery, its host installer never runs, and
                    // the badge stays for as long as the row does.
                    if ((string)$plugin['plugin']->get('plg_trust') === 'unsigned') {
                        $status_parts[] = Markup::of(' <span class="badge bg-danger" title="Not built by Joinery; installed on a superadmin\'s acknowledgement of the warning. Its host installer is never run as root.">Unsigned</span>');
                    } elseif ((string)$plugin['plugin']->get('plg_trust') === AbstractExtensionManager::TRUST_FOUND) {
                        $status_parts[] = Markup::of(' <span class="badge bg-danger" title="Not built by Joinery; found in the site\'s files, not installed through this page. Nobody answered the warning for it, and its host installer is never run as root.">Unsigned</span>');
                    } elseif ((string)$plugin['plugin']->get('plg_trust') === 'unlogged') {
                        $status_parts[] = Markup::of(' <span class="badge bg-danger" title="Signed by Joinery but not in the public release log; installed on a superadmin\'s acknowledgement of the warning. Its host installer is never run as root.">Unlogged</span>');
                    }

                    // Check if this is the active theme provider
                    try {

                        $plugin_helper = PluginHelper::getInstance($plugin['name']);
                        if ($plugin_helper->isActiveThemeProvider()) {
                            $status_parts[] = Markup::of(' <span class="badge bg-primary">Active Theme Provider</span>');
                        }
                    } catch (Exception $e) {
                        // Plugin helper not available - skip theme provider check
                    }
                }

                if (!empty($plugin['deprecated'])) {
                    $status_parts[] = Markup::of(' <span class="badge bg-dark">Deprecated</span>');
                    if (!empty($plugin['superseded_by'])) {
                        $status_parts[] = Markup::format('<br><small class="text-muted">Replaced by %s</small>', $plugin['superseded_by']);
                    }
                }

                // Joinery version requirement check — show error badge if this plugin's
                // requires.joinery is not satisfied by the current Joinery version.
                if (!empty($plugin['requires_joinery'])) {
                    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
                    $jv = LibraryFunctions::get_joinery_version();
                    $req = $plugin['requires_joinery'];
                    $op = '>='; $ver = $req;
                    if (preg_match('/^([><=]+)(.+)$/', $req, $rm)) { $op = $rm[1]; $ver = $rm[2]; }
                    $req_ok = ($jv !== '' && version_compare($jv, $ver, $op));
                    if (!$req_ok) {
                        $status_parts[] = Markup::format('<br><span class="badge bg-danger">Requires Joinery %s — this site is %s</span>', $req, $jv ?: 'unknown');
                    }
                }

                // An uninstalled plugin whose removal finished and whose files
                // are on disk again: they were put back (the publishing box's
                // own tree), and the one thing to do is install it.
                $files_back = false;
                // One whose removal did not finish and is not queued or running: it
                // failed, or its request is gone (root keeps an outcome for 30 days).
                $removal_open = false;
                $remove_id = '';
                $remove_state = null;
                $removal_kind = '';
                if ($plugin['plugin'] && $plugin['plugin']->is_uninstalled()) {
                    // The record uninstall leaves. Data is gone; the files are
                    // removed by the host on its next tick, and the request
                    // that asked for it is named so its transcript can be read.
                    if ($plugin['directory_exists']) {
                        // A run_plugin_remover request takes the plugin's
                        // machine state off first (plugin_host_removal.md D6);
                        // a remove_plugin request removes the files alone.
                        $remove_id = $plugin['plugin']->get_remove_request_id();
                        $remove_state = $remove_id !== '' ? RootRequest::status($remove_id) : null;
                        $removal_kind = $remove_state !== null ? (string)$remove_state['kind'] : '';
                        $files_back = $plugin['plugin']->removal_finished();
                        $removal_open = !$files_back && !in_array($remove_state['state'] ?? '', array('queued', 'running'), true);
                    }
                    if ($files_back) {
                        $status_parts[] = Markup::of('<br><small class="text-muted">Data removed; its files were put back after the removal</small>');
                    } elseif ($plugin['directory_exists']) {
                        if ($removal_open) {
                            $removal_says = 'its files are still here';
                        } elseif ($removal_kind === 'run_plugin_remover') {
                            $removal_says = 'its machine state and files being removed by the host';
                        } else {
                            $removal_says = 'files being removed by the host';
                        }
                        $status_parts[] = Markup::format('<br><small class="text-muted">Data removed; %s', $removal_says);
                        if ($remove_state !== null) {
                            $status_parts[] = ' (request ' . $remove_state['state'];
                            if ($remove_state['state'] === 'failed') {
                                $status_parts[] = ', exit ' . (int)$remove_state['exit_code'];
                            }
                            if ($remove_state['state'] !== 'unknown') {
                                $status_parts[] = Markup::format('; <a href="/admin/admin_plugins?installer_request=%s">transcript</a>', rawurlencode($remove_id));
                            }
                            $status_parts[] = Markup::of(')');
                        }
                        $status_parts[] = Markup::of('</small>');
                        // A removal is idempotent: once the cause is fixed, a
                        // fresh request finishes the job.
                        if ($can_run_installer && $removal_open) {
                            $status_parts[] = Markup::format(' <button type="button" class="btn btn-sm btn-outline-secondary plugin-run-remover"'
                                . ' data-run-remover="%s">Run removal again</button>', $plugin['name']);
                        }
                    } else {
                        $status_parts[] = Markup::of('<br><small class="text-muted">Data and files removed</small>');
                    }
                } elseif (!$plugin['directory_exists']) {
                    $status_parts[] = Markup::format('<br><small class="text-warning"><i class="fas fa-exclamation-triangle"></i> %s</small>',
                        $plugin['plugin'] && $plugin['plugin']->files_missing_since() !== ''
                            ? 'Its files are missing, so it was switched off. Its records are kept, and it comes back on once its files are back.'
                            : 'Its files are missing. Its records are kept.');
                    $status_parts[] = Markup::format('<br><small class="text-muted">%s</small>', in_array($plugin['name'], array_column($page_vars['restored'] ?? array(), 'name'), true)
                        ? 'The copy from your backup waits for your answer above.'
                        : ($plugin['plugin'] && $plugin['plugin']->receives_upgrades()
                        ? 'The next upgrade fetches them, if the upgrade source has this plugin.'
                        : 'Deploys leave this plugin alone, so put them back by hand.'));
                } elseif ($plugin['plugin'] && !$plugin['plugin']->is_active() && $plugin['plugin']->files_missing_since() !== '') {
                    $waits_for = $plugin['plugin']->files_missing_of();
                    $status_parts[] = Markup::format('<br><small class="text-muted">%s</small>', $waits_for !== '' && !is_dir(PathHelper::getAbsolutePath('plugins/' . $waits_for))
                        ? "It requires $waits_for, whose files are missing, so it was switched off. It comes back on with it."
                        : 'It was switched off while its files were missing. They are back, and the next sync switches it on again.');
                }

                // Show install error if any
                if ($plugin['plugin'] && $plugin['plugin']->get('plg_install_error')) {
                    $error_msg = $plugin['plugin']->get('plg_install_error');
                    $status_parts[] = Markup::of('<br><div class="alert alert-danger alert-sm p-1 mt-1 mb-0" style="font-size: 0.8em;">');
                    $status_parts[] = Markup::of('<i class="fas fa-exclamation-circle"></i> <strong>Error:</strong><br>');
                    $status_parts[] = Markup::format('<span class="text-wrap" style="word-break: break-word;">%s</span>', $error_msg);
                    $status_parts[] = Markup::of('</div>');
                }

                // Host setup: what the plugin's installer did last time on this
                // server, and Run setup again.
                if (array_key_exists($plugin['name'], $installer_status)) {
                    $record = $installer_status[$plugin['name']];
                    $failed = $record !== null && PluginInstallerStatus::isFailure($record['outcome']);
                    $status_parts[] = Markup::format('<div class="plugin-host-setup%s">', $failed ? ' plugin-host-setup-failed' : '');
                    $status_parts[] = PluginInstallerStatus::statusLine($record);
                    if ($record === null) {
                        $status_parts[] = Markup::format(' &mdash; %s', $installer_next);
                    }
                    // Whether a site removal or an uninstall has a script to
                    // take the plugin's machine state off again.
                    $status_parts[] = Markup::format(' &middot; %s', !empty($remover_declared[$plugin['name']])
                        ? 'declares a host remover' : 'declares no host remover');
                    if ($can_run_installer) {
                        $status_parts[] = Markup::format(' <button type="button" class="btn btn-sm btn-outline-secondary plugin-run-installer"'
                            . ' data-run-installer="%s">Run setup again</button>', $plugin['name']);
                    }
                    if ($failed && $record['tail'] !== '') {
                        $status_parts[] = Markup::format('<pre class="plugin-host-setup-log">%s</pre>', $record['tail']);
                    }
                    $status_parts[] = Markup::of('</div>');
                }

                // Addresses: where each of the plugin's areas answers, and why
                // when it is not at its manifest word (specs/plugin_page_addresses.md §2).
                if ($plugin['plugin'] && !$plugin['plugin']->is_uninstalled() && $plugin['directory_exists']) {
                    $area_status = PluginAreas::status((string)$plugin['name']);
                    if (!empty($area_status)) {
                        $parts = array();
                        foreach ($area_status as $label => $area) {
                            $parts[] = Markup::format('%s <code>%s</code>%s', $label, $area['address'],
                                $area['reason'] !== null ? Markup::format(' <span class="text-muted">(%s)</span>', $area['reason']) : '');
                        }
                        $status_parts[] = Markup::format('<div class="plugin-addresses"><small>Addresses: %s</small></div>', Markup::join($parts, ', '));
                    }
                }

                // Provisioning setup indicator — resolved asynchronously by
                // the script at the bottom of the page.
                if (in_array($plugin['name'], $provisioning_plugins, true)) {
                    $status_parts[] = Markup::format('<div class="plugin-provisioning" data-provisioning-plugin="%s">',
                        $plugin['name']);
                    $status_parts[] = Markup::of('<span class="prov-badge prov-unknown">Checking setup&hellip;</span>');
                    $status_parts[] = Markup::of('</div>');
                }

                array_push($rowvalues, Markup::join($status_parts));

                // Actions column
                if ($plugin['directory_exists']) {
                    $plugin_name = htmlspecialchars($plugin['name']);
                    $plugin_status = $plugin['plugin'] ? $plugin['plugin']->get('plg_status') : null;
                    // Each action is a single-button POST form (action_button), asking
                    // first where it needs to; a page to visit is a link. No javascript:.
                    $raw_name = (string)$plugin['name'];
                    $act = function ($label, $action, $confirm = '') use ($raw_name) {
                        $opts = array('hidden' => array('action' => $action, 'plugin_name' => $raw_name), 'class' => 'dropdown-item');
                        if ($confirm !== '') {
                            $opts['confirm'] = $confirm;
                        }
                        return Markup::of(AdminPage::action_button($label, '/admin/admin_plugins', $opts));
                    };
                    $go = function ($label, $url) {
                        return Markup::format('<a href="%s" class="dropdown-item">%s</a>', $url, $label);
                    };

                    // Check if this plugin is the active theme provider
                    $is_active_theme_provider = false;
                    try {

                        $plugin_helper = PluginHelper::getInstance($plugin['name']);
                        $is_active_theme_provider = $plugin_helper->isActiveThemeProvider();
                    } catch (Exception $e) {
                        // Plugin helper not available
                    }

                    // Build actions array
                    $actions = array();

                    $uninstall_warning = "This will drop all of this plugin's tables and delete its data now.%s The host removes the plugin files within a few minutes. This cannot be undone.";
                    $deactivate_warning = 'Its pages and background work stop. Its data stays.';

                    if ($plugin_status === Plugin::STATUS_UNINSTALLED && $files_back) {
                        $actions['Install'] = $act('Install', 'install');
                    } elseif ($plugin_status === Plugin::STATUS_UNINSTALLED) {
                        // Files still on disk: root is about to remove them, and
                        // an install racing that removal helps nobody. No action
                        // until the directory is gone.
                    } elseif (!$plugin['plugin'] || !$plugin_status) {
                        // Not installed (no database record) — files on disk, awaiting install.
                        // Post-uninstall lands here too, since uninstall removes the row.
                        $actions['Install'] = $act('Install', 'install');
                    } else {
                        // On or off is plg_active (is_active()). plg_status is a
                        // lifecycle note: 'stale' or 'error' can sit on a plugin
                        // that is switched on and running.
                        if ($plugin_status === 'error') {
                            $actions['Repair'] = $act('Repair', 'repair_plugin');
                        }
                        if ($plugin['plugin']->is_active()) {
                            $actions['Deactivate'] = $act('Deactivate', 'deactivate', $deactivate_warning);
                            if ($is_sandboxed) {
                                $review_label = $waits_on_approval ? 'Review new permissions' : 'What it may do';
                                $actions[$review_label] = $go($review_label, SandboxPluginManager::approvalUrl($plugin['name']));
                                $actions['Call log'] = $go('Call log', '/admin/admin_sandbox_log?plugin=' . rawurlencode($plugin['name']));
                            }
                        } else {
                            if ($is_sandboxed && $waits_on_approval) {
                                // Activation is refused until approved: the
                                // review page approves and activates in one.
                                $actions['Review and activate'] = $go('Review and activate', SandboxPluginManager::approvalUrl($plugin['name']));
                            } elseif ($plugin_status !== 'error') {
                                $actions['Activate'] = $act('Activate', 'activate');
                            }
                            if (!$is_active_theme_provider) {
                                // Said only when uninstall has something of the kind to clear.
                                $shared_rows = '';
                                try {
                                    if (!$is_sandboxed && PluginSharedRows::count($raw_name, $plugin['plugin']->get_plugin_metadata() ?? array())) {
                                        $shared_rows = ' Photos, earlier versions and search texts of its records are deleted too.';
                                    }
                                } catch (Throwable $e) {
                                    // Whose they are could not be told, and uninstall clears none then either.
                                    error_log("Plugins page: shared rows of '$raw_name' could not be counted: " . $e->getMessage());
                                }
                                $actions['Uninstall'] = $act('Uninstall', 'uninstall', $is_sandboxed || $plugin['plugin']->was_installed()
                                    ? sprintf($uninstall_warning, $shared_rows)
                                    : 'Nothing of this plugin was installed, so no data is deleted. The host removes the plugin files within a few minutes.');
                            }
                        }
                    }

                    // An edited plugin is offered the fork mark as what it means
                    // for it; the row's Updates switch is the same mark.
                    if ($plugin['plugin'] && $plugin_status !== Plugin::STATUS_UNINSTALLED && !$is_sandboxed) {
                        if (isset($edited[$plugin['name']]) && !isset($fork_refusals[$plugin['name']])) {
                            // The same mark as turning the Updates switch off, offered as what
                            // it means for an edited plugin, with its cost.
                            $keep_warning = "Deploys will leave $raw_name alone, so it gets no updates from Joinery, including security fixes, until Updates from Joinery is turned on.";
                            $actions['Keep my changes'] = $act('Keep my changes', 'mark_preserved', $keep_warning);
                        }
                    }

                    // A sandboxed plugin's rows that can stop a site record
                    // being deleted: always reachable, even with its folder gone.
                    if ($is_sandboxed && $plugin['plugin'] && $plugin_status !== Plugin::STATUS_UNINSTALLED
                            && SandboxBlockingRows::links($plugin['name'])) {
                        $actions['Rows that block deletes'] = $go('Rows that block deletes', SandboxBlockingRows::url($plugin['name']));
                    }

                    // The installed copy as a ZIP, for any plugin whose files are staying.
                    if (!($plugin_status === Plugin::STATUS_UNINSTALLED && !$files_back)) {
                        $actions['Download'] = $go('Download', '/admin/admin_plugins?download=' . rawurlencode($raw_name));
                        // The way back in, beside the way out. A system plugin is
                        // replaced by every deploy, so it has none.
                        if (!PluginManager::getInstance()->isSystemExtension($raw_name)) {
                            $actions['Replace with upload'] = $go('Replace with upload…', '/admin/admin_plugins?show_upload=1&replace=' . rawurlencode($raw_name));
                        }
                    }

                    if ($plugin_status === Plugin::STATUS_UNINSTALLED && !$files_back) {
                        $action_cell = Markup::of($removal_open
                            ? '<span class="text-muted">Files not removed</span>'
                            : '<span class="text-muted">Files being removed</span>');
                    } elseif (!empty($actions)) {
                        $action_parts = array(Markup::of('<div class="dropdown">'));
                        $action_parts[] = Markup::of('<button class="btn btn-soft-default dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">Actions</button>');
                        $action_parts[] = Markup::of('<div class="dropdown-menu dropdown-menu-end py-0">');
                        foreach ($actions as $action) {
                            $action_parts[] = $action;
                        }
                        // Add disabled uninstall option with explanation for active theme providers
                        if ($is_active_theme_provider && $plugin['plugin'] && !$plugin['plugin']->is_active()) {
                            $action_parts[] = Markup::of('<span class="dropdown-item disabled" aria-disabled="true" title="Cannot uninstall active theme provider">');
                            $action_parts[] = Markup::of('<span class="text-muted">Uninstall (Active Theme)</span>');
                            $action_parts[] = Markup::of('</span>');
                        }
                        $action_parts[] = Markup::of('</div>');
                        $action_parts[] = Markup::of('</div>');
                        $action_cell = Markup::join($action_parts);
                    } else {
                        $action_cell = Markup::of('<span class="text-muted">No actions</span>');
                    }

                    array_push($rowvalues, $action_cell);
                } elseif ($plugin['plugin'] && $plugin['plugin']->is_uninstalled()) {
                    // Files gone: the one action is Install, the same root
                    // request that installs from the upgrade source - offered
                    // only while the source publishes the plugin.
                    $plugin_name = htmlspecialchars($plugin['name']);
                    if ($published_plugins === null || in_array($plugin['name'], $published_plugins, true)) {
                        $action_parts = array(Markup::of('<div class="dropdown">'));
                        $action_parts[] = Markup::of('<button class="btn btn-soft-default dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">Actions</button>');
                        $action_parts[] = Markup::of('<div class="dropdown-menu dropdown-menu-end py-0">');
                        $action_parts[] = Markup::of(AdminPage::action_button('Install', '/admin/admin_plugins', array(
                            'hidden' => array('action' => 'install', 'plugin_name' => (string)$plugin['name']),
                            'class'  => 'dropdown-item',
                        )));
                        $action_parts[] = Markup::of('</div></div>');
                        $action_cell = Markup::join($action_parts);
                    } else {
                        $action_cell = Markup::of('<span class="text-muted">Not published by the upgrade source</span>');
                    }
                    array_push($rowvalues, $action_cell);
                } elseif ($plugin['plugin'] && !$plugin['plugin']->is_active()) {
                    // Files gone and not uninstalled: whether its records go is
                    // for a person to say.
                    array_push($rowvalues, Markup::format('<div class="dropdown">'
                        . '<button class="btn btn-soft-default dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">Actions</button>'
                        . '<div class="dropdown-menu dropdown-menu-end py-0">%s</div></div>',
                        Markup::of(AdminPage::action_button('Uninstall', '/admin/admin_plugins', array(
                            'hidden'  => array('action' => 'uninstall', 'plugin_name' => (string)$plugin['name']),
                            'class'   => 'dropdown-item',
                            'confirm' => "This will drop all of this plugin's tables and delete its data now, with the photos, earlier versions and search texts of its records. This cannot be undone.",
                        )))));
                } else {
                    array_push($rowvalues, Markup::of('<em class="text-muted">N/A</em>'));
                }

                // Display the row
                $page->disprow($rowvalues);
            }

            // End the table
            $page->endtable();
            ?>

            <?php
            // Count plugin statistics
            $active_count = 0;
            $inactive_count = 0;
            $missing_count = 0;
            $installed_count = 0;
            $not_installed_count = 0;
            $error_count = 0;

            foreach ($plugins as $plugin) {
                if ($plugin['plugin'] && $plugin['plugin']->is_uninstalled()) {
                    // A record, not an installed plugin and not a missing one.
                    continue;
                }
                if (!$plugin['directory_exists']) {
                    $missing_count++;
                } else {
                    if ($plugin['plugin']) {
                        $installed_count++;
                        // Check for install errors regardless of status
                        if ($plugin['plugin']->get('plg_install_error')) {
                            $error_count++;
                        } elseif ($plugin['plugin']->is_active()) {
                            $active_count++;
                        } else {
                            $inactive_count++;
                        }
                    } else {
                        $not_installed_count++;
                    }
                }
            }
            ?>

            <h5 class="mb-3 mt-4">Plugin Statistics</h5>

            <div class="row g-3">
                <div class="col-md-2">
                    <div class="text-center p-3 bg-light rounded">
                        <h5 class="text-success mb-1"><?php echo $active_count; ?></h5>
                        <p class="mb-0">Active</p>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="text-center p-3 bg-light rounded">
                        <h5 class="text-secondary mb-1"><?php echo $inactive_count; ?></h5>
                        <p class="mb-0">Inactive</p>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="text-center p-3 bg-light rounded">
                        <h5 class="text-info mb-1"><?php echo $not_installed_count; ?></h5>
                        <p class="mb-0">Not Installed</p>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="text-center p-3 bg-light rounded">
                        <h5 class="text-danger mb-1"><?php echo $error_count; ?></h5>
                        <p class="mb-0">Errors</p>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="text-center p-3 bg-light rounded">
                        <h5 class="text-warning mb-1"><?php echo $missing_count; ?></h5>
                        <p class="mb-0">Missing</p>
                    </div>
                </div>
                <div class="col-md-2">
                    <div class="text-center p-3 bg-light rounded">
                        <h5 class="text-primary mb-1"><?php echo count($plugins); ?></h5>
                        <p class="mb-0">Total</p>
                    </div>
                </div>
            </div>

        <?php endif; ?>

    </div>
</div>

<style>
.plugin-host-setup { margin-top: 4px; font-size: 0.8em; color: #495057; }
.plugin-host-setup-failed { color: #c82333; }
.plugin-host-setup .plugin-run-installer { font-size: 0.95em; padding: 1px 8px; margin-left: 4px; }
.plugin-host-setup-log { background: #212529; color: #f8f9fa; padding: 6px 8px; border-radius: 4px;
    margin: 4px 0 0; max-height: 14em; overflow: auto; white-space: pre-wrap; word-break: break-word; }
</style>

<?php if (!empty($provisioning_plugins)): ?>
<style>
.plugin-provisioning { margin-top: 4px; }
.prov-badge { display: inline-block; padding: 2px 8px; border-radius: 10px;
    font-size: 0.78em; font-weight: 600; cursor: pointer; }
.prov-verified  { background: #1e7e34; color: #fff; }
.prov-reachable { background: #0f8b8d; color: #fff; }
.prov-unmet     { background: #e0a800; color: #212529; }
.prov-error     { background: #c82333; color: #fff; }
.prov-unknown   { background: #6c757d; color: #fff; }
.prov-panel { margin-top: 6px; padding: 6px 8px; border: 1px solid #dee2e6;
    border-radius: 4px; background: #f8f9fa; font-size: 0.8em; }
.prov-item { padding: 4px 0; border-bottom: 1px solid #e9ecef; }
.prov-item:last-child { border-bottom: none; }
.prov-item-label { font-weight: 600; }
.prov-item-details { color: #6c757d; }
.prov-item-status { margin-top: 2px; }
.prov-item-unmet .prov-item-status { color: #9a7400; }
.prov-item-error .prov-item-status { color: #c82333; }
</style>
<?php echo PageScript::json('admin-plugins-config', array('can_run_installer' => (bool)$can_run_installer)), PageScript::src('assets/js/admin-plugins.js'); ?>
<?php endif; ?>

<?php
$page->end_box();
$page->admin_footer();
?>