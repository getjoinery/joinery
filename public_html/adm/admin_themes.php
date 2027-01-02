<?php
/** @joinery-admin class=config */
// @version 1.15 - the themes a restore kept from its backup, each with its three answers
// @version 1.14 - where a local fork may not be made (the site releases come from, a site that passes releases on) the Updates switch and Keep my changes are not offered
// @version 1.13 - a local fork lists the security fixes its source lists and its own manifest does not, or says that is not known
// @version 1.12 - a local fork says what it started from and which files differ; its hover no longer says it was uploaded
// @version 1.11 - the chosen look is named, and can be removed, while its files are missing
// @version 1.10 - a theme being deleted says so, with its request's state and transcript, and offers no action until it is done
// @version 1.9 - Sync names the page blocks it could not register, in yellow
// @version 1.8 - the theme's folder under its name where the two differ
// @version 1.7 - an In development badge for a theme whose status is development; a theme whose status is deprecated shows the Deprecated badge
// @version 1.6 - a full-width bar above the list leads to the Marketplace (AdminPage::marketplace_bar)
// @version 1.5 - each action is a single-button POST form (no javascript: links, no inline script)
// @version 1.4 - the Edited since install badge naming the first changed file, and Keep my changes in place of Disable upgrade for an edited theme (specs/local_edits_detected.md)
// @version 1.5 - a theme the upgrade source does not publish has no Updates switch and no Local fork badge
// @version 1.4 - Download and Replace with upload in each row's Actions; updates from Joinery are an on/off switch in the row
// @version 1.3 - the replace panel for an upload of an installed name; the Local fork badge with the shipped version; Allow upgrade asks first (specs/package_replace_on_upload.md WP2, WP3)
// @version 1.2 - the Kind column, the two slot lines, Apply and Remove for a style theme; the Unsigned badge on page themes only (specs/style_themes.md WP4)
// @version 1.1 - the Unsigned badge, the warning block and the request panel's hand-off (specs/package_signing.md WP6)

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/themes_class.php'));
require_once(PathHelper::getIncludePath('includes/ThemeManager.php'));

require_once(PathHelper::getIncludePath('adm/logic/admin_themes_logic.php'));

$page_vars = process_logic(admin_themes_logic(array_merge($_GET, $_POST)));

$session = SessionControl::get_instance();

$message = $page_vars['message'];
$warning = $page_vars['warning'];
$error = $page_vars['error'];
// Installing a theme, and the preserve/upgradable flag, write the code tree —
// only root does that here, so the page shows the queued request's progress
// rather than claiming it is finished (specs/read_only_tree.md).
$root_request_id = $page_vars['root_request_id'] ?? '';
$root_actor_notice = $page_vars['root_actor_notice'] ?? '';
// Root refused an uploaded package as not ours: the warning, and Install
// anyway (specs/package_signing.md WP6).
$unsigned_warning = $page_vars['unsigned_warning'] ?? null;
$themes = $page_vars['themes'];
// The two slots (specs/style_themes.md): the page theme, and the look
// layered over it, or none.
$page_theme = (string)($page_vars['page_theme'] ?? '');
$look = (string)($page_vars['look'] ?? '');
// The chosen look while its files are missing: on no page, and still removable.
$missing_look = (string)($page_vars['missing_look'] ?? '');
$look_help = 'A styling theme changes colours, fonts and images on the pages you already have. Your page theme stays active.';
// An upload names an installed theme: both copies side by side, Replace and
// Discard (specs/package_replace_on_upload.md).
$replace_panel = $page_vars['replace_panel'] ?? null;
// name => version the source ships, for the Local fork badge; null when unknown.
$fork_versions = $page_vars['fork_versions'] ?? null;
// name => the first file that differs from the signed listing, for a shipped
// theme changed here since install (specs/local_edits_detected.md).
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

$page = new AdminPage();

// Build Options dropdown links
$altlinks = array();
$altlinks['Sync with Filesystem'] = array('post' => '/admin/admin_themes', 'hidden' => array('action' => 'sync_filesystem'));
$altlinks['Add New'] = '/admin/admin_marketplace';
$altlinks['Upload ZIP'] = '/admin/admin_themes?show_upload=1';

$page->admin_header(array(
    'menu-id' => 'system-themes',
    'page_title' => 'Theme Management',
    'readable_title' => 'Theme Management',
    'breadcrumbs' => array(
        'Settings' => '/admin/admin_settings',
        'Themes' => '',
    ),
    'session' => $session,
));

$page->begin_box(array('altlinks' => $altlinks));
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <?php if ($message): ?>
                <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>
            
            <?php if ($warning): ?>
                <div class="alert alert-warning"><?= htmlspecialchars($warning) ?></div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <?= $root_actor_notice ?>
            <?php if ($unsigned_warning): ?>
                <?= PackageInstallPage::warning_html($unsigned_warning, '/admin/admin_themes', $page) ?>
            <?php endif; ?>
            <?php if ($replace_panel): ?>
                <?= PackageInstallPage::replace_html($replace_panel, '/admin/admin_themes', $page) ?>
            <?php endif; ?>
            <?= PackageInstallPage::restored_html($page_vars['restored'] ?? array(), '/admin/admin_themes', $page) ?>
            <?php if ($root_request_id): ?>
                <?= AdminPage::root_request_panel($root_request_id,
                    '/admin/admin_themes?unsigned=' . rawurlencode($root_request_id)) ?>
            <?php endif; ?>
            
            <?php if (isset($_GET['show_upload'])): ?>
            <?php
            // Opened from a theme's own row: the upload is for that theme only.
            $replace_name = (string)($_GET['replace'] ?? '');
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/', $replace_name) || !is_dir(PathHelper::getAbsolutePath('theme/' . $replace_name))) {
                $replace_name = '';
            }
            ?>
            <!-- Upload Theme Form -->
            <div class="card mb-4">
                <div class="card-header">
                    <h3><?php echo $replace_name !== '' ? 'Replace ' . htmlspecialchars($replace_name) : 'Upload New Theme'; ?></h3>
                </div>
                <div class="card-body">
                    <form method="post" action="/admin/admin_themes" enctype="multipart/form-data" class="row g-3">
                        <?php if ($replace_name !== ''): ?>
                        <input type="hidden" name="expect_name" value="<?php echo htmlspecialchars($replace_name); ?>">
                        <?php endif; ?>
                        <div class="col-md-8">
                            <input type="file" name="theme_zip" class="form-control" accept=".zip" required>
                            <div class="form-text">
                                Upload a ZIP file containing theme files with theme.json manifest.
                            </div>
                        </div>
                        <div class="col-md-4">
                            <button type="submit" name="action" value="upload" class="btn btn-primary">
                                <?php echo $replace_name !== '' ? 'Upload replacement' : 'Upload Theme'; ?>
                            </button>
                        </div>
                    </form>
                    <hr>
                    <p class="mb-0">Or browse available themes in the <a href="/admin/admin_marketplace">Marketplace</a>.</p>
                </div>
            </div>
            <?php endif; ?>
            
            <?= AdminPage::marketplace_bar('themes') ?>

            <!-- Themes Table -->
            <h3>Installed Themes (<?= count($themes) ?>)</h3>
            <p class="mb-3">
                Pages: <strong><?= htmlspecialchars($page_theme !== '' ? $page_theme : 'none') ?></strong><br>
                Look: <strong><?= htmlspecialchars($look !== '' ? $look : 'none') ?></strong><?= $missing_look === '' ? ''
                    : ' (' . htmlspecialchars($missing_look) . ' is chosen, and its files are missing. It is on again when they are back.)' ?>

            </p>
            <table class="table table-striped">
                <thead>
                    <tr>
                        <th>Theme</th>
                        <th>Kind</th>
                        <th>Version</th>
                        <th>Author</th>
                        <th>Status</th>
                        <th>Type</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                            <?php
                            foreach ($themes as $theme_data) {
                                $theme_name = $theme_data['name'];
                                $theme = $theme_data['theme']; // Theme model or null
                                $display_name = $theme_data['display_name'] ?: $theme_name;
                                $description = $theme_data['description'] ?? null;
                                $version = $theme_data['version'] ?: '1.0.0';
                                $author = $theme_data['author'] ?: 'Unknown';
                                $is_active = $theme_data['is_active'] ?? false;
                                $receives_upgrades = $theme ? (bool)$theme->get('thm_receives_upgrades') : true;
                                $is_system = $theme ? (bool)$theme->get('thm_is_system') : false;
                                $is_deprecated = !empty($theme_data['deprecated']);
                                $superseded_by = $theme_data['superseded_by'] ?? null;
                                $files_exist = $theme_data['directory_exists'];
                                // A style theme is stylesheets, fonts and images with no
                                // pages: it is applied as the look, never activated.
                                $is_style = (($theme_data['kind'] ?? 'page') === 'style');
                                $is_look = $is_style && in_array($theme_name, array_filter(array($look, $missing_look), 'strlen'), true);

                                // Get status badge
                                if (!$files_exist) {
                                    $status_badge = '<span class="badge bg-danger">Missing Files</span>';
                                } elseif ($is_look) {
                                    $status_badge = '<span class="badge bg-success">Applied</span>';
                                } elseif ($is_active) {
                                    $status_badge = '<span class="badge bg-success">Active</span>';
                                } else {
                                    $status_badge = '<span class="badge bg-secondary">Inactive</span>';
                                }

                                // Deleted, with its files still here: root has yet to remove
                                // them, or could not. The request that asks for it is named so
                                // its transcript can be read, and one that failed can be asked again.
                                $being_deleted = $theme && $theme->removal_pending();
                                $removal = $theme && $theme->is_uninstalled() && $files_exist
                                    ? RootRequest::status($theme->get_remove_request_id()) : null;
                                if ($removal !== null && ($being_deleted || $removal['state'] === 'failed')) {
                                    $status_badge .= '<br><small class="text-muted">'
                                        . ($being_deleted ? 'Files being removed by the host' : 'Its files could not be removed')
                                        . ' (request ' . $removal['state']
                                        . ($being_deleted ? '' : ', exit ' . (int)$removal['exit_code'])
                                        . '; <a href="/admin/admin_themes?removal_request=' . rawurlencode($removal['id']) . '">transcript</a>)</small>';
                                }
                                $kind_cell = $is_style
                                    ? '<span title="' . htmlspecialchars($look_help) . '">Styling</span>'
                                    : '<span title="Pages, logic and styling: the whole site. Activate it to use it.">Pages</span>';

                                // Maturity badge from the manifest status field. Labels only —
                                // an experimental theme installs and activates like a stable one.
                                $maturity_badges = array(
                                    'development' => '<span class="badge bg-warning">In development</span>',
                                    'experimental' => '<span class="badge bg-warning">Experimental</span>',
                                    'beta' => '<span class="badge bg-info">Beta</span>',
                                    'deprecated' => '<span class="badge bg-dark">Deprecated</span>',
                                );
                                $maturity = $theme_data['status'] ?? 'stable';

                                // Get type badge - System and Preserved-on-deploy can co-appear.
                                $badges = array();
                                if (isset($maturity_badges[$maturity])
                                    && !($maturity === 'deprecated' && $is_deprecated)) {
                                    $badges[] = $maturity_badges[$maturity];
                                }
                                // Audience-scoped themes are absent from other sites'
                                // marketplaces, so the operator is told here instead.
                                $audience = $theme_data['audience'] ?? array();
                                if (!empty($audience)) {
                                    $badges[] = '<span class="badge bg-info" title="Listed only for: '
                                        . htmlspecialchars(implode(', ', $audience)) . '">Unlisted</span>';
                                }
                                if ($is_system) {
                                    $badges[] = '<span class="badge bg-primary"><i class="fas fa-lock me-1"></i>System</span>';
                                }
                                // A local fork: the live manifest says receives_upgrades=false,
                                // so deploys leave it alone. The badge says the cost, and how far
                                // behind the shipped version it is when that is known.
                                // Only a theme the upgrade source publishes has a version a
                                // deploy would put in place; anything else is nobody's fork
                                // and has no updates to switch.
                                $is_shipped = $theme && !$is_system && $files_exist && !$being_deleted && ThemeManager::getInstance()->isShipped($theme_name);
                                if (!$receives_upgrades && ($is_shipped || !$files_exist)) {
                                    $badges[] = '<span class="badge bg-warning" title="' . htmlspecialchars($fork_help) . '">Local fork</span>';
                                    if (isset($fork_records[$theme_name])) {
                                        $badges[] = PackageInstallPage::fork_record_html($fork_records[$theme_name]);
                                    }
                                    $lacks_html = isset($fork_security[$theme_name])
                                        ? PackageInstallPage::fork_security_html($fork_security[$theme_name], 'theme') : '';
                                    if ($lacks_html !== '') {
                                        $badges[] = $lacks_html;
                                    }
                                    $shipped = is_array($fork_versions) ? (string)($fork_versions[$theme_name] ?? '') : '';
                                    if ($shipped !== '' && $shipped !== (string)$version) {
                                        $badges[] = '<small class="text-muted">shipped version is ' . htmlspecialchars($shipped) . '</small>';
                                    }
                                }
                                // Shipped by Joinery and changed here since: the next
                                // deploy replaces it unless the operator keeps the
                                // changes, which a system theme has no way to do,
                                // nor a theme that may not be a fork on this site.
                                if (isset($edited[$theme_name])) {
                                    $badges[] = '<span class="badge bg-warning" title="'
                                        . htmlspecialchars(sprintf($edited_help, $edited[$theme_name]) . ($is_system || isset($fork_refusals[$theme_name]) ? '.' : ' unless Keep my changes is pressed.'))
                                        . '">Edited since install</span>';
                                }
                                // Installed on the owner's acknowledgement of
                                // the warning: not built by Joinery. Stays for
                                // as long as the row does. A style theme's row
                                // records the same verdict and shows nothing
                                // red: nothing in it runs.
                                if ($theme && !$is_style && (string)$theme->get('thm_trust') === 'unsigned') {
                                    $badges[] = '<span class="badge bg-danger" title="Not built by Joinery; installed on a superadmin\'s acknowledgement of the warning.">Unsigned</span>';
                                } elseif ($theme && !$is_style && (string)$theme->get('thm_trust') === AbstractExtensionManager::TRUST_FOUND) {
                                    $badges[] = '<span class="badge bg-danger" title="Not built by Joinery; found in the site\'s files, not installed through this page. Nobody answered the warning for it.">Unsigned</span>';
                                } elseif ($theme && !$is_style && (string)$theme->get('thm_trust') === 'unlogged') {
                                    $badges[] = '<span class="badge bg-danger" title="Signed by Joinery but not in the public release log; installed on a superadmin\'s acknowledgement of the warning.">Unlogged</span>';
                                }
                                $type_badge = implode(' ', $badges);

                                if ($is_deprecated) {
                                    $type_badge .= ' <span class="badge bg-dark">Deprecated</span>';
                                    if ($superseded_by) {
                                        $type_badge .= '<br><small class="text-muted">Replaced by ' . htmlspecialchars($superseded_by) . '</small>';
                                    }
                                }

                                // Joinery version requirement check — error badge if unmet.
                                $req_joinery = $theme_data['requires_joinery'] ?? null;
                                if (!empty($req_joinery)) {
                                    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
                                    $jv = LibraryFunctions::get_joinery_version();
                                    $op = '>='; $ver = $req_joinery;
                                    if (preg_match('/^([><=]+)(.+)$/', $req_joinery, $rm)) { $op = $rm[1]; $ver = $rm[2]; }
                                    $req_ok = ($jv !== '' && version_compare($jv, $ver, $op));
                                    if (!$req_ok) {
                                        $type_badge .= '<br><span class="badge bg-danger">Requires Joinery ' . htmlspecialchars($req_joinery) . ' — this site is ' . htmlspecialchars($jv ?: 'unknown') . '</span>';
                                    }
                                }

                                echo '<tr>';
                                echo '<td>';
                                echo '<strong>' . htmlspecialchars($display_name) . '</strong>';
                                if ($display_name !== $theme_name) {
                                    echo '<br><small class="text-muted">' . htmlspecialchars($theme_name) . '</small>';
                                }
                                if ($description) {
                                    echo '<br><small class="text-muted">' . htmlspecialchars($description) . '</small>';
                                }
                                echo '</td>';
                                echo '<td>' . $kind_cell . '</td>';
                                echo '<td>' . htmlspecialchars($version) . '</td>';
                                echo '<td>' . htmlspecialchars($author) . '</td>';
                                echo '<td>' . $status_badge . '</td>';
                                // Whether deploys replace it, as a switch: on is the shipped
                                // copy kept current, off is a local fork. A system theme is
                                // pulled fresh by every deploy, so it has none. Turning it on
                                // ends a fork and the next deploy replaces the files, so it asks.
                                $fork_refused = (string)($fork_refusals[$theme_name] ?? '');
                                if ($is_shipped && $receives_upgrades && $fork_refused !== '') {
                                    // A site that serves releases keeps this theme as its
                                    // release has it: there is no fork to make, so no switch.
                                    $type_badge .= '<div><span title="' . htmlspecialchars($fork_refused) . '">Updates from Joinery: always on here</span></div>';
                                } elseif ($is_shipped) {
                                    $switch_opts = array(
                                        'hidden' => array('action' => $receives_upgrades ? 'mark_preserved' : 'mark_upgradable', 'theme_name' => $theme_name),
                                        'switch' => $receives_upgrades,
                                    );
                                    if (!$receives_upgrades) {
                                        $switch_opts['confirm'] = 'The next deploy will replace your copy of ' . $theme_name . ' with the version Joinery ships. Your copy is not kept.';
                                        $switch_opts['confirm_label'] = 'Turn on updates';
                                    }
                                    $type_badge .= '<div>' . AdminPage::action_button('Updates from Joinery', '/admin/admin_themes', $switch_opts) . '</div>';
                                    if (!$receives_upgrades && $fork_refused !== '') {
                                        // A fork made before this site refused them: the switch is the way out.
                                        $type_badge .= '<div class="text-danger" title="' . htmlspecialchars($fork_refused) . '">This site should hold no local fork: turn Updates from Joinery on' . htmlspecialchars($fork_undo_tail) . '</div>';
                                    }
                                }
                                echo '<td>' . $type_badge . '</td>';
                                echo '<td>';

                                // Build actions array
                                $actions = array();
                                $action_note = '';

                                // Each action is a single-button POST form (action_button), asking
                                // first where the action needs it: no javascript: link.
                                $act = function ($label, $action, $confirm = '', $confirm_label = '') use ($theme_name) {
                                    $opts = array('hidden' => array('action' => $action, 'theme_name' => $theme_name), 'class' => 'dropdown-item');
                                    if ($confirm !== '') {
                                        $opts['confirm'] = $confirm;
                                        $opts['confirm_label'] = $confirm_label;
                                    }
                                    return AdminPage::action_button($label, '/admin/admin_themes', $opts);
                                };
                                if ($is_style) {
                                    if ($is_look) {
                                        $actions['Remove'] = $act('Remove', 'remove_look');
                                    } elseif ($files_exist && $theme) {
                                        $actions['Apply'] = $act('Apply', 'apply_look');
                                        $action_note = $look_help;
                                    }
                                } elseif (!$is_active && $files_exist) {
                                    $actions['Activate'] = $act('Activate', 'activate');
                                }

                                // Actions below require a DB record
                                if ($theme) {
                                    // The fork mark. A system theme is pulled fresh by every
                                    // deploy whatever the flag says, so it has no toggle. Allow
                                    // upgrade ends a fork and the next deploy replaces the
                                    // files, so it asks first.
                                    if (!$is_system) {
                                        if (isset($edited[$theme_name]) && !isset($fork_refusals[$theme_name])) {
                                            // The same mark as turning the Updates switch off, offered as
                                            // what it means for an edited theme, with its cost.
                                            $actions['Keep my changes'] = $act('Keep my changes', 'mark_preserved', 'Deploys will leave ' . $theme_name
                                                . ' alone, so it gets no updates from Joinery, including security fixes, until Updates from Joinery is turned on.', 'Keep my changes');
                                        }
                                    }

                                    // Add delete option for non-system themes with missing files or inactive themes
                                    if (!$is_system && (!$files_exist || (!$is_active && !$is_look))) {
                                        $actions['Permanently Delete'] = $act('Permanently Delete', 'delete', 'Delete theme "' . $display_name . '"?'
                                            . ($files_exist ? ' The host removes its files within a few minutes.' : '') . ' This cannot be undone.', 'Delete');
                                    }
                                }

                                // The installed copy as a ZIP: a read, so a link.
                                if ($files_exist) {
                                    $actions['Download'] = '<a href="/admin/admin_themes?download=' . rawurlencode($theme_name) . '" class="dropdown-item">Download</a>';
                                    // The way back in, beside the way out.
                                    if (!$is_system) {
                                        $actions['Replace with upload'] = '<a href="/admin/admin_themes?show_upload=1&amp;replace=' . rawurlencode($theme_name) . '" class="dropdown-item">Replace with upload…</a>';
                                    }
                                }

                                if ($being_deleted) {
                                    echo '<span class="text-muted">Files being removed</span>';
                                } elseif (!empty($actions)) {
                                    echo '<div class="dropdown">';
                                    echo '<button class="btn btn-soft-default dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">Actions</button>';
                                    echo '<div class="dropdown-menu dropdown-menu-end py-0">';
                                    foreach ($actions as $label => $action) {
                                        echo $action;
                                    }
                                    echo '</div>';
                                    echo '</div>';
                                } else {
                                    echo '<span class="text-muted">No actions</span>';
                                }
                                if ($action_note !== '' && !$being_deleted) {
                                    echo '<br><small class="text-muted">' . htmlspecialchars($action_note) . '</small>';
                                }

                                echo '</td>';
                                echo '</tr>';
                            }

                            if (count($themes) === 0) {
                                echo '<tr><td colspan="7" class="text-center">No themes installed</td></tr>';
                            }
                            ?>
                        </tbody>
                    </table>
        </div>
    </div>
    
</div>


<?php
$page->end_box();
$page->admin_footer();
?>