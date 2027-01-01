<?php

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('devices_link_logic.php', 'logic'));

	$page_vars = process_logic(devices_link_logic(array_merge($_GET, $_POST, $params ?? [])));

	$page = new PublicPage();
	$page->needs_vault_client();
	$page->public_header([
		'title' => 'Link a device',
		'credential_in_address' => !empty($_GET['code']),
	]);
?>
<div class="jy-ui">
<section class="jy-content-section">
    <div class="jy-container">
        <div class="jy-settings-shell">

            <div class="jy-page-header">
                <div class="jy-page-header-bar">
                    <h1>Link a device</h1>
                    <nav class="jy-breadcrumbs" aria-label="breadcrumb">
                        <ol>
                            <li><a href="/">Home</a></li>
                            <li><a href="/profile">Dashboard</a></li>
                            <li><a href="/profile/security">Devices</a></li>
                            <li class="active">Link</li>
                        </ol>
                    </nav>
                </div>
            </div>

            <?php echo PublicPage::settings_layout_start(); ?>

            <div class="jy-panel jy-form-actions">
                <div id="dlkAlert" hidden></div>

                <!-- What is asking, filled in once the code resolves. -->
                <dl id="dlkDetails" class="jy-mt-2" hidden>
                    <dt>Device</dt><dd id="dlkName"></dd>
                    <dt>Type</dt><dd id="dlkPlatform"></dd>
                    <dt>Requested from</dt><dd id="dlkIp"></dd>
                </dl>

                <p><strong>Go on only if you have just started this yourself, on a device in front of you that shows this code.</strong>
                    If an email, a message or a call brought you here, press <em>Not me — refuse</em>.</p>
                <!-- What saying yes means, one of the two, by what is asking. -->
                <p id="dlkMeansComputer" hidden>Once linked, that computer can open, change and delete every file in your Drive, until you
                    unlink it on your <a href="/profile/security">Security page</a>. It cannot open the rest of your account.</p>
                <p id="dlkMeansApp" hidden>The app on that device is already signed in to your account. Linking gives it the keys of the vaults you tick below.</p>

                <?php
                $formwriter = $page->getFormWriter('form1', [
                    'action' => '/profile/devices/link',
                ]);
                $formwriter->begin_form();
                devices_link_logic_form($formwriter, new User((int)SessionControl::get_instance()->get_user_id(), TRUE), array_merge($_GET, $_POST, $params ?? []));
                echo '<button type="button" id="dlkDeny" class="btn btn-secondary">Not me — refuse</button>';
                $formwriter->end_form();
                ?>
            </div>

            <?php echo PublicPage::settings_layout_end(); ?>
        </div>
    </div>
</section>
</div>
<?php echo PageScript::json('device-link-config', [
    'code'            => $page_vars['code'] ?? '',
    'hasVault'        => (bool)($page_vars['has_vault'] ?? false),
    'driveOn'         => (bool)($page_vars['drive_on'] ?? false),
]), PageScript::src('assets/js/device-link.js'); ?>
<?php
$page->public_footer(['track' => TRUE]);
?>
