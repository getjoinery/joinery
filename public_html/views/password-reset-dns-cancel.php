<?php
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('password_reset_dns_cancel_logic.php', 'logic'));

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Cache-Control: no-store');
    }
    $page_vars = process_logic(password_reset_dns_cancel_logic(array_merge($_GET, $_POST, $params ?? [])));
    $page = new PublicPage();
    $page->public_header([
        'is_valid_page' => $is_valid_page,
        'title'         => 'Stop an Account Recovery',
        'credential_in_address' => true,
        'header_only'   => true,
    ]);
    $h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
    $signed_in = SessionControl::get_instance()->is_logged_in();
    $onward = $signed_in
        ? '<a href="/profile" class="btn btn-primary">Continue</a>'
        : '<a href="/login" class="btn btn-primary">Continue to Login</a>';
?>

<div class="jy-ui">
<div class="auth-page">
    <div class="auth-card">

        <div class="auth-logo">
            <a href="/"><?php $page->get_logo(); ?></a>
        </div>

        <h3>Stop an Account Recovery</h3>

        <?php if ($page_vars['done'] === true): ?>

            <p class="jy-auth-lead"><strong>The recovery was stopped.</strong> Nothing on the account was changed.</p>
            <p class="text-muted">Someone was able to publish a DNS record on the account's email domain. If that was not you, check who can change that domain's DNS.</p>
            <?php echo $onward; ?>

        <?php elseif ($page_vars['done'] === false): ?>

            <p class="jy-auth-lead">Nothing was stopped: this recovery is no longer waiting. It was already stopped, or it has finished.</p>
            <?php echo $onward; ?>

        <?php elseif ($page_vars['code'] === ''): ?>

            <p class="jy-auth-lead">Open the Cancel link from the warning email to stop a recovery.</p>

        <?php else: ?>

            <p class="jy-auth-lead">An account recovery through DNS is waiting. If you did not ask for it, stop it here.</p>
            <form method="POST" action="/password-reset-dns-cancel">
                <input type="hidden" name="code" value="<?php echo $h($page_vars['code']); ?>">
                <button type="submit" class="btn btn-primary">Stop this recovery</button>
            </form>

        <?php endif; ?>

    </div>
</div>
</div>

<?php
    $page->public_footer(['track' => false, 'header_only' => true]);
?>
