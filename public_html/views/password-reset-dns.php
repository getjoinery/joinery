<?php
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('password_reset_dns_logic.php', 'logic'));

    // The answer holds a secret: it is never stored by a browser or a proxy,
    // and the page's address goes nowhere.
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Cache-Control: no-store');
    }
    $page_vars = process_logic(password_reset_dns_logic(array_merge($_GET, $_POST, $params ?? [])));
    $page = new PublicPage();
    $page->public_header([
        'is_valid_page' => $is_valid_page,
        'title'         => 'Recover Your Account Through DNS',
        'credential_in_address' => true,
        'header_only'   => true,
    ]);
    $request = $page_vars['request'];
    $h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
?>

<div class="jy-ui">
<div class="auth-page">
    <div class="auth-card">

        <div class="auth-logo">
            <a href="/"><?php $page->get_logo(); ?></a>
        </div>

        <?php if (empty($page_vars['enabled'])): ?>

            <h3>Recover Through DNS</h3>
            <p class="text-muted jy-auth-lead">This site does not offer account recovery through DNS. Ask an administrator of the site to help you back in.</p>
            <a href="/login" class="btn btn-primary">Return to Login</a>

        <?php elseif ($request): ?>

            <h3>Publish This DNS Record</h3>
            <p class="text-muted jy-auth-lead">At the DNS provider of <strong><?php echo $h($request['domain']); ?></strong>, add this record:</p>
                <div class="jy-help-guide-copy"><span class="jy-help-guide-copy-label">Type</span><code>TXT</code></div>
                <div class="jy-help-guide-copy"><span class="jy-help-guide-copy-label">Name</span><code><?php echo $h($request['name']); ?></code><button type="button" class="btn btn-sm btn-secondary" data-jy-copy="<?php echo $h($request['name']); ?>">Copy</button></div>
                <div class="jy-help-guide-copy"><span class="jy-help-guide-copy-label">Value</span><code><?php echo $h($request['value']); ?></code><button type="button" class="btn btn-sm btn-secondary" data-jy-copy="<?php echo $h($request['value']); ?>">Copy</button></div>
            <p><strong>Keep this private link.</strong> It is the only way back to this recovery, and it is shown once:</p>
                <div class="jy-help-guide-copy"><span class="jy-help-guide-copy-label">Private link</span><code><?php echo $h($request['link']); ?></code><button type="button" class="btn btn-sm btn-secondary" data-jy-copy="<?php echo $h($request['link']); ?>">Copy</button></div>
            <p><a href="<?php echo $h($request['link']); ?>" class="btn btn-primary">I have published the record</a></p>
            <p class="text-muted">What happens next:</p>
            <ul class="text-muted">
                <li>Open the link once the record is published, within <?php echo (int)$request['valid_hours']; ?> hours. Every nameserver of the domain has to show it.</li>
                <li>Then there is a wait: <?php echo (int)$request['hold_minutes']; ?> minutes, or <?php echo (int)$request['wait_days']; ?> days if the account holds a second factor. The account's addresses are told, and anyone they reach can stop it.</li>
                <li>Leave the record in place for the whole wait. Signing in to the account stops the recovery.</li>
                <li>After the wait you set a new password. After a <?php echo (int)$request['wait_days']; ?>-day wait the account's authenticator app is removed; its passkeys are not changed.</li>
                <li>Take the record down when you are done.</li>
            </ul>
            <p class="text-muted"><?php echo $h($page_vars['vault_sentence']); ?></p>
            <p class="text-muted">If the address has no account here, or its recovery is turned off, the record opens nothing.</p>

        <?php else: ?>

            <h3>Recover Through DNS</h3>
            <p class="text-muted jy-auth-lead">A last resort for an account whose password is lost and whose reset email cannot be read. If you control the DNS of the domain in the account's email address, you can publish one record there and set a new password.</p>

            <?php
            $formwriter = $page->getFormWriter('form1', ['action' => '/password-reset-dns', 'method' => 'POST']);
            $formwriter->begin_form();
            password_reset_dns_logic_form($formwriter, null, array_merge($_GET, $_POST));
            $formwriter->end_form(); ?>

            <p class="text-muted jy-mt-2"><?php echo $h($page_vars['vault_sentence']); ?></p>

            <div class="auth-footer-text">
                <a href="/password-reset-1">Reset by email instead</a> &middot; <a href="/login">Login to your Account</a>
            </div>

        <?php endif; ?>

    </div>
</div>
</div>

<?php
    $page->public_footer(['track' => false, 'header_only' => true]);
?>
