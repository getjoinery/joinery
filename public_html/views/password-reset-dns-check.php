<?php
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('password_reset_dns_check_logic.php', 'logic'));

    // The page's body can hold the recovery's secret (handed back for the next
    // button): never stored by a browser or a proxy.
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Cache-Control: no-store');
    }
    // Only a POST body is read: the address and secret never ride in a URL.
    $page_vars = process_logic(password_reset_dns_check_logic(array_merge($_POST, $params ?? [])));
    $page = new PublicPage();
    $page->public_header([
        'is_valid_page' => $is_valid_page,
        'title'         => 'Recover Your Account Through DNS',
        'credential_in_address' => true,
        'header_only'   => true,
    ]);
    $status = $page_vars['status'];
    $state = $status['state'] ?? '';
    $h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
    // One button: hidden inputs and a submit, filled from the link by the page's script.
    $button = function ($action, $label) use ($page_vars, $h) {
        return '<form method="POST" action="/password-reset-dns-check" class="js-dns-recovery-form">'
            . '<input type="hidden" name="action" value="' . $h($action) . '">'
            . '<input type="hidden" name="address" value="' . $h($page_vars['address']) . '">'
            . '<input type="hidden" name="secret" value="' . $h($page_vars['secret']) . '">'
            . '<button type="submit" class="btn btn-primary">' . $h($label) . '</button></form>';
    };
?>

<div class="jy-ui">
<div class="auth-page">
    <div class="auth-card">

        <div class="auth-logo">
            <a href="/"><?php $page->get_logo(); ?></a>
        </div>

        <h3>Recover Through DNS</h3>

        <?php if (empty($page_vars['enabled'])): ?>

            <p class="text-muted jy-auth-lead">This site does not offer account recovery through DNS. Ask an administrator of the site to help you back in.</p>

        <?php elseif ($status === null): ?>

            <p class="text-muted jy-auth-lead js-dns-recovery-ready" hidden>When the record is published, check it. Every nameserver of the domain has to show it, which can take a few minutes after you save it.</p>
            <p class="text-muted jy-auth-lead js-dns-recovery-missing">Open the private link you were given when you asked for the recovery. This page needs the part of it after the <code>#</code>.</p>
            <div class="js-dns-recovery-ready" hidden><?php echo $button('check', 'Check my record'); ?></div>

        <?php elseif ($state === 'not_proved'): ?>

            <p class="jy-auth-lead"><strong>The record is not on every nameserver yet.</strong>
                <?php if (!empty($status['hosts'])): ?>
                    <?php echo (int)$status['hosts_seen']; ?> of <?php echo (int)$status['hosts']; ?> nameservers show it.
                <?php else: ?>
                    The domain's nameservers could not be reached.
                <?php endif; ?>
            </p>
                <div class="jy-help-guide-copy"><span class="jy-help-guide-copy-label">Type</span><code>TXT</code></div>
                <div class="jy-help-guide-copy"><span class="jy-help-guide-copy-label">Name</span><code><?php echo $h($page_vars['record_name']); ?></code><button type="button" class="btn btn-sm btn-secondary" data-jy-copy="<?php echo $h($page_vars['record_name']); ?>">Copy</button></div>
                <div class="jy-help-guide-copy"><span class="jy-help-guide-copy-label">Value</span><code><?php echo $h($page_vars['record_value']); ?></code><button type="button" class="btn btn-sm btn-secondary" data-jy-copy="<?php echo $h($page_vars['record_value']); ?>">Copy</button></div>
            <p class="text-muted">The name must hold the record itself: an alias (CNAME) there does not count.</p>
            <?php echo !empty($status['ready']) ? $button('finish', 'Try again') : $button('check', 'Check again'); ?>

        <?php elseif ($state === 'waiting'): ?>

            <p class="jy-auth-lead"><strong>The record was seen. The wait has started.</strong></p>
            <p>You can set a new password after <strong><?php echo $h(gmdate('j F Y, H:i', (int)$status['until'])); ?> UTC</strong>. Come back to this link then.</p>
            <ul class="text-muted">
                <li>Leave the record in place until you have finished. It is checked every hour, and the recovery stops if it is gone.</li>
                <li>The account's addresses were told<?php echo !empty($status['waives']) ? ', and so were the site\'s administrators' : ''; ?>. Any of them can stop it.</li>
                <li>Signing in to the account stops it<?php echo !empty($status['waives']) ? ', and so does an administrator of the site signing in: they can help you back in by hand' : ''; ?>.</li>
                <?php if (!empty($status['waives'])): ?>
                <li>When you finish, the account's authenticator app is removed and you set up a new one. Its passkeys are not changed.</li>
                <?php endif; ?>
            </ul>
            <p class="text-muted"><?php echo $h($page_vars['vault_sentence']); ?></p>
            <?php echo $button('check', 'Refresh'); ?>

        <?php elseif ($state === 'ready'): ?>

            <p class="jy-auth-lead"><strong>The wait is over.</strong> The record is checked once more, then you set a new password.</p>
            <p class="text-muted"><?php echo $h($page_vars['vault_sentence']); ?></p>
            <?php echo $button('finish', 'Finish'); ?>

        <?php elseif ($state === 'cancelled'): ?>

            <p class="jy-auth-lead"><strong>This recovery was stopped:</strong> <?php echo $h($status['reason_words'] ?? 'it was stopped'); ?>.</p>
            <p class="text-muted">The recovery changed nothing on the account. Take the DNS record down.</p>
            <a href="/password-reset-dns" class="btn btn-secondary">Start again</a>

        <?php elseif ($state === 'completed'): ?>

            <p class="jy-auth-lead"><strong>This recovery is finished.</strong> Take the DNS record down.</p>
            <a href="/login" class="btn btn-primary">Continue to Login</a>

        <?php elseif ($state === 'busy'): ?>

            <p class="jy-auth-lead">A recovery of this account is already waiting. Use the link you were given for that one.</p>

        <?php elseif ($state === 'limit'): ?>

            <p class="jy-auth-lead">This account has started as many recoveries as it may in one day. Try again tomorrow.</p>

        <?php elseif ($state === 'refused'): ?>

            <p class="jy-auth-lead">This account can only be reached from the addresses it allows, and this is not one of them.</p>

        <?php else: ?>

            <p class="jy-auth-lead">This recovery link opens nothing: it has expired, or the account cannot be recovered this way.</p>
            <a href="/password-reset-dns" class="btn btn-secondary">Start again</a>

        <?php endif; ?>

        <div class="auth-footer-text">
            <a href="/login">Login to your Account</a>
        </div>

    </div>
</div>
</div>

<?php echo PageScript::src('assets/js/password-reset-dns.js'); ?>

<?php
    $page->public_footer(['track' => false, 'header_only' => true]);
?>
