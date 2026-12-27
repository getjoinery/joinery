<?php
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('login_logic.php', 'logic'));

    $page_vars = process_logic(login_logic(array_merge($_GET, $_POST, $params ?? [])));
    $settings = $page_vars['settings'];
    $email = $page_vars['email'] ?? null;

    // The typed address never goes into a link: the reset page asks for it.
	$forgot_link = '/password-reset-1';

    $page = new PublicPage();
    $page->public_header([
        'is_valid_page' => $is_valid_page ?? false,
        'title'         => 'Log In',
        'header_only'   => true,
    ]);
?>

<div class="jy-ui">
<div class="auth-page">
    <div class="auth-card">

        <div class="auth-logo">
            <a href="/"><?php $page->get_logo(); ?></a>
        </div>

        <h3>Login to your Account</h3>

        <?php
        // On plain http, from anywhere but the server itself: a password typed
        // here crosses the internet unprotected, and the first sign-in over
        // HTTPS asks for a new one (PlainHttpPassword). The reasons a site with
        // a domain has no certificate yet are on /https-status; a site named
        // by an IP never gets one on its own, so it has no such link.
        if (PlainHttpPassword::exposing_request()) {
            require_once(PathHelper::getIncludePath('logic/setup_https_check_logic.php')); ?>
            <div class="jy-auth-note">
                <p><strong>This site is not on a secure connection yet.</strong> A password typed here is sent unprotected, so don't use one you use anywhere else. Once the site has a secure connection, you'll be asked to choose a new one.<?php $https_domain = setup_https_site_domain(); if ($https_domain !== '' && $https_domain !== 'localhost' && !filter_var($https_domain, FILTER_VALIDATE_IP)) { ?> <a href="/https-status">See what is holding it up</a>.<?php } ?></p>
            </div>
        <?php } ?>

        <?php
        echo $page->render_messages('loginbox');

        // Signing in at another site comes before this site's own form: where it
        // is offered, most people hold no password here, and the form drawn first
        // gets the other site's password typed into it.
        $sign_in_options = SiteLinkRegistry::links('sign_in_option');
        foreach ($sign_in_options as $sign_in_option): ?>
        <div class="jy-sign-in-option">
            <a class="btn btn-primary jy-w-full" href="<?php echo htmlspecialchars((string)$sign_in_option['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$sign_in_option['label'], ENT_QUOTES, 'UTF-8'); ?></a>
        </div>
        <?php endforeach;
        if ($sign_in_options): ?>
        <p class="jy-sign-in-or">Or use a password you have on this site</p>
        <?php endif;

        $formwriter = $page->getFormWriter('login_form', ['action' => '/login', 'method' => 'POST']);
        $formwriter->begin_form();

        $formwriter->textinput('email', 'Email or username:', [
            'value'        => $email ?? '',
            'required'     => true,
            'autocomplete' => 'username',
        ]);

        $formwriter->passwordinput('password', 'Password:', [
            'required' => true,
        ]);

        $formwriter->checkboxinput('setcookie', 'Remember Me', [
            'value'         => 'yes',
            'checked_value' => 'yes',
        ]);
        ?>

        <div class="jy-form-actions">
            <?php $formwriter->submitbutton('login-form-submit', 'Login', ['class' => $sign_in_options ? 'btn btn-secondary jy-w-full' : 'btn btn-primary']); ?>
        </div>
        <div class="auth-links">
            <a href="<?php echo $forgot_link; ?>">Forgot Password?</a>
        </div>

        <?php $formwriter->end_form(); ?>

        <?php if ($settings->get_setting('passkeys_enabled')): ?>
        <div class="jy-passkey-signin d-none" id="passkey-signin">
            <button type="button" class="btn btn-secondary jy-w-full" id="passkey-signin-btn">Sign in with a passkey</button>
        </div>
        <?php endif; ?>

        <?php $sign_up_link = $page->sign_up_link(); if ($sign_up_link !== null): ?>
        <div class="auth-footer-text">
            Don't have an account yet?
            <a href="<?php echo htmlspecialchars($sign_up_link, ENT_QUOTES, 'UTF-8'); if ($sign_up_link === '/register' && isset($_GET['m'])) { echo '?m=' . htmlspecialchars($_GET['m']); } ?>">Register for an Account</a>
        </div>
        <?php endif; ?>

    </div>
</div>
</div>

<?php if ($settings->get_setting('passkeys_enabled')): ?>
<?php echo PageScript::src('assets/js/passkeys.js'), PageScript::src('assets/js/passkey-pages.js'); ?>
<?php endif; ?>

<?php
    $page->public_footer(['header_only' => true]);
?>
