<?php
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('password_reset_2_logic.php', 'logic'));

    $page_vars = process_logic(password_reset_2_logic(array_merge($_GET, $_POST, $params ?? [])));
    $page = new PublicPage();
    $page->public_header([
        'is_valid_page' => $is_valid_page,
        'title'         => 'Password Reset',
        'credential_in_address' => true,
        'header_only'   => true,
    ]);
?>

<div class="jy-ui">
<div class="auth-page">
    <div class="auth-card">

        <div class="auth-logo">
            <a href="/"><?php $page->get_logo(); ?></a>
        </div>

        <?php if ($page_vars['message']): ?>

            <div class="text-center">
                <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#198754" stroke-width="1.5" class="jy-auth-success-icon" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                <h3>Password Successfully Reset</h3>
                <p class="text-muted">Continue to log in with your new password.</p>
                <a href="/login" class="btn btn-primary">Continue to Login</a>
            </div>

        <?php else: ?>

            <h3>Set New Password</h3>

            <?php
            $formwriter = $page->getFormWriter('form1', [
                'action' => '/password-reset-2',
            ]);
            $formwriter->begin_form();

            // Shared form definition — also serves GET /api/v1/form/password_reset_2
            password_reset_2_logic_form($formwriter, null, array_merge($_GET, $_POST, ['act_code' => $page_vars['act_code']]));

            $formwriter->end_form(); ?>

        <?php endif; ?>

    </div>
</div>
</div>

<?php
    $page->public_footer(['track' => true, 'header_only' => true]);
?>
