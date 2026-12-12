<?php

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('contact_preferences_logic.php', 'logic'));

	$page_vars = process_logic(contact_preferences_logic(array_merge($_GET, $_POST, $params ?? [])));
	$messages = $page_vars['messages'] ?? array();

	$page = new PublicPage();
	$page->public_header([
		'title' => 'Contact Preferences',
		'credential_in_address' => !empty($_GET['hash']),
	]);
?>
<div class="jy-ui">
<section class="jy-content-section">
    <div class="jy-container">
        <div class="jy-settings-shell">

            <div class="jy-page-header">
                <div class="jy-page-header-bar">
                    <h1>Contact Preferences</h1>
                    <nav class="jy-breadcrumbs" aria-label="breadcrumb">
                        <ol>
                            <li><a href="/">Home</a></li>
                            <li><a href="/profile">Dashboard</a></li>
                            <li class="active">Contact Preferences</li>
                        </ol>
                    </nav>
                </div>
            </div>

            <?php echo PublicPage::settings_layout_start(); ?>

            <div class="jy-panel jy-form-actions">

                <p>If you want to stop receiving event or course emails, <a href="/profile">withdraw from the event</a>.</p>

                <?php
                foreach ($messages as $message){
                    echo PublicPage::alert($message['message_title'], $message['message'], $message['message_type']);
                }

                $formwriter = $page->getFormWriter('form1', [
                    'action' => '/profile/contact_preferences'
                ]);
                $formwriter->begin_form();

                if(empty($page_vars['has_sections'])){
                    echo '<p>There is nothing to change here. To choose which notifications you get, see <a href="/profile/notification_preferences">notification preferences</a>.</p>';
                }
                else{
                    // Shared form definition — also serves GET /api/v1/form/contact_preferences
                    contact_preferences_logic_form($formwriter, $page_vars['user'],
                        $page_vars['via_link'] ? array('hash' => $page_vars['link_hash']) : array());
                    echo '<a class="btn btn-ghost" href="/profile/account_edit">Cancel</a>';
                }
                $formwriter->end_form();
                ?>

            </div>

            <?php echo PublicPage::settings_layout_end(); ?>
        </div>
    </div>
</section>
</div>
<?php
$page->public_footer();
?>
