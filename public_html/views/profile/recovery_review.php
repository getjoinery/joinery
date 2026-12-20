<?php
    /**
     * The review of a DNS account recovery, for the person who held the
     * account before it (recovery_review_logic).
     *
     * @version 1.1 - any authenticator app, since the account may have had none
     * @version 1.0
     */
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('recovery_review_logic.php', 'logic'));

    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Cache-Control: no-store');
    }
    $page_vars = process_logic(recovery_review_logic(array_merge($_GET, $_POST, $params ?? [])));

    $page = new PublicPage();
    $page->public_header([
        'is_valid_page' => $is_valid_page ?? false,
        'title'         => 'Review an Account Recovery',
    ]);
    $h = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
    $day = function ($time) { return gmdate('j F Y, H:i', (int)$time) . ' UTC'; };
    $facts = $page_vars['facts'];
?>

<div class="jy-ui">
<section class="jy-content-section">
    <div class="jy-container">
        <div class="jy-narrow-sm">

        <div class="jy-page-header">
            <div class="jy-page-header-bar">
                <h1>Review an Account Recovery</h1>
            </div>
        </div>

        <div class="jy-panel">

        <?php if ($page_vars['done'] === 'mine'): ?>

            <p><strong>Thank you.</strong> The limits that followed the recovery are lifted.</p>
            <div class="jy-form-actions"><a href="/profile/security" class="btn btn-primary">Continue</a></div>

        <?php elseif ($page_vars['done'] === 'not_mine'): ?>

            <p><strong>What the recovery let in is removed.</strong> The password it set no longer works. The authenticator app and any passkey added since are gone, and every other session and app sign-in of this account is ended. The site's administrators have been told.</p>
            <?php if (!empty($page_vars['kept'])): ?>
                <?php echo PublicPage::alert('Not removed', 'These passkeys were added since the recovery and could not be removed: ' . $h(implode(', ', $page_vars['kept'])) . '. The limits on the account stay until they are gone. Ask an administrator of the site for help.', 'danger'); ?>
            <?php endif; ?>
            <p>The account has no password you know. Set one now.</p>
            <div class="jy-form-actions"><a href="<?php echo $h($page_vars['reset_url']); ?>" class="btn btn-primary">Set a new password</a></div>
            <p class="text-muted">Someone else was able to publish a DNS record on the domain of your email address. Check who can change that domain's DNS.</p>

        <?php elseif (!$page_vars['recovered']): ?>

            <p>This account has no recovery to review.</p>
            <div class="jy-form-actions"><a href="/profile/security" class="btn btn-primary">Continue</a></div>

        <?php else: ?>

            <p><strong>This account was recovered through DNS on <?php echo $h($day($facts['recovered_at'])); ?>.</strong> Someone published a DNS record on the domain of its email address and waited three days. Since then:</p>
            <ul>
                <li>A new password was set, and any authenticator app the account had was removed.</li>
                <?php if ($facts['app_since'] !== null): ?>
                    <li>A new authenticator app was set up on <?php echo $h($day($facts['app_since'])); ?>.</li>
                <?php else: ?>
                    <li>No new authenticator app has been set up.</li>
                <?php endif; ?>
                <?php foreach ($facts['passkeys_since'] as $row): ?>
                    <li>A passkey was added on <?php echo $h($day($row['time'])); ?><?php echo $row['name'] !== '' ? ': ' . $h($row['name']) : ''; ?>.</li>
                <?php endforeach; ?>
            </ul>

            <?php if ($page_vars['holder']): ?>

                <p>You confirmed with a passkey this account held before then, so the answer is yours to give. Until you answer, the account cannot remove a passkey, change its email or recovery address, or change what unlocks its encrypted content.</p>

                <form method="POST" action="/profile/recovery_review">
                    <input type="hidden" name="action" value="mine">
                    <div class="jy-form-actions"><button type="submit" class="btn btn-primary">That was me</button></div>
                </form>
                <p class="text-muted">Lifts those limits. Nothing else changes.</p>

                <form method="POST" action="/profile/recovery_review">
                    <input type="hidden" name="action" value="not_mine">
                    <div class="jy-form-actions"><button type="submit" class="btn btn-danger">That was not me</button></div>
                </form>
                <p class="text-muted">Ends the password set in the recovery, removes the authenticator app and any passkey added since, ends every other session and app sign-in of this account, tells the site's administrators, and takes you to set a new password. Your earlier passkeys and your encrypted content are not touched.</p>

            <?php else: ?>

                <p>Only the person who held the account before the recovery can answer this. Confirm with a passkey the account held before that day, then come back to this page.</p>
                <div class="jy-form-actions"><a href="/profile/verify-stepup?return=<?php echo rawurlencode('/profile/recovery_review'); ?>" class="btn btn-primary">Confirm with a passkey</a></div>

            <?php endif; ?>

        <?php endif; ?>

        </div>

        </div>
    </div>
</section>
</div>

<?php
    $page->public_footer(['track' => false]);
?>
