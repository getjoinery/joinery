<?php
    /**
     * Second-factor step-up page. The visitor is always signed in, so it uses
     * the member page layout (site header and menu), not the bare sign-in card.
     *
     * @version 1.6 - a recovery's review says that only a passkey answers it
     * @version 1.5 - a vault recovery code confirms too; says what a key that "doesn't look familiar" means
     * @version 1.4 - names the passkeys that can answer, and says what to do when they are lost
     * @version 1.3 - an account whose keys can only be touched is led to an authenticator app
     * @version 1.2 - the passkey button's script is assets/js/passkey-pages.js (no inline script)
     * @version 1.1
     */
    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
    require_once(PathHelper::getThemeFilePath('verify_stepup_logic.php', 'logic'));

    $page_vars = process_logic(verify_stepup_logic(array_merge($_GET, $_POST, $params ?? [])));
    extract($page_vars);

    $page = new PublicPage();
    if (!empty($recovery_codes)) {
        $page->needs_vault_client(); // the code's key is derived in the browser
    }
    $page->public_header([
        'is_valid_page' => $is_valid_page ?? false,
        'title'         => 'Confirm it\'s you',
    ]);

    $return_qs = '?return=' . rawurlencode($return);
?>

<div class="jy-ui">
<section class="jy-content-section">
    <div class="jy-container">
        <div class="jy-narrow-sm">

        <div class="jy-page-header">
            <div class="jy-page-header-bar">
                <h1>Confirm it's you</h1>
            </div>
        </div>

        <div class="jy-panel">
        <?php if (!empty($touch_only)) { ?>
        <p><?php echo htmlspecialchars(Passkey::TOUCH_ONLY_WORDS . ' '
            . (!empty($touch_only_app) ? Passkey::TOUCH_ONLY_APP : (empty($recovery_codes) ? Passkey::TOUCH_ONLY_ADMIN : ''))); ?></p>
        <?php } elseif (!empty($for_review)) { ?>
        <p>Only a passkey this account had before the recovery can confirm this. An authenticator code or a newer passkey can't.</p>
        <?php } else { ?>
        <p>This is a sensitive change, so please re-confirm your identity with your second factor.</p>
        <?php } ?>

        <?php if (!empty($error)) { echo PublicPage::alert('Verification failed', htmlspecialchars($error), 'danger'); } ?>

        <?php if (!empty($touch_only_app)) { ?>
        <div class="jy-form-actions">
            <a href="/profile/security#authenticator-app" class="btn btn-primary">Add an authenticator app</a>
        </div>
        <?php } ?>

        <?php if (!empty($has_passkey)) { ?>
        <?php if (!empty($passkey_names)) { ?>
        <p id="stepup-passkey-names">Use a passkey this account already has: <?php echo htmlspecialchars(implode(', ', $passkey_names)); ?>. A new one you are about to add can't confirm this.</p>
        <p class="jy-auth-hint" id="stepup-unfamiliar"><?php echo htmlspecialchars(Passkey::UNFAMILIAR_WORDS); ?></p>
        <?php } ?>
        <div class="jy-form-actions">
            <button type="button" id="stepup-passkey-btn" class="btn <?php echo !empty($touch_only) ? 'btn-secondary' : 'btn-primary'; ?>" data-jy-next="<?php echo htmlspecialchars($return); ?>"><?php echo !empty($touch_only) ? 'I have set a PIN on this key' : 'Confirm with a passkey'; ?></button>
        </div>
        <div id="stepup-passkey-error" class="jy-auth-hint" role="alert"></div>
        <?php } ?>

        <?php if (!empty($has_totp)) { ?>
        <?php if (!empty($has_passkey)) { echo '<div class="auth-divider">or</div>'; } ?>
        <?php
        $formwriter = $page->getFormWriter('form1', ['action' => '/profile/verify-stepup' . $return_qs, 'method' => 'POST']);
        $formwriter->begin_form();
        $formwriter->hiddeninput('return', '', ['value' => $return]);
        $formwriter->textinput('totp_code', 'Authenticator code', [
            'required'     => true,
            'autocomplete' => 'one-time-code',
            'inputmode'    => 'text',
            'autofocus'    => empty($has_passkey),
            'helptext'     => 'A 6-digit code from your authenticator app, or an 8-character backup code.',
        ]);
        ?>
        <div class="jy-form-actions">
            <?php $formwriter->submitbutton('stepup-form-submit', 'Confirm', ['class' => 'btn btn-primary']); ?>
        </div>
        <?php $formwriter->end_form(); ?>
        <?php } ?>

        <?php if (!empty($recovery_codes)) { ?>
        <?php if (!empty($has_passkey) || !empty($has_totp)) { echo '<div class="auth-divider">or</div>'; } ?>
        <p id="stepup-code-words">Use one of your vault recovery codes. The code is used up by this: you have <?php echo (int)$recovery_codes; ?> left.</p>
        <div class="jy-form-actions">
            <button type="button" id="stepup-code-btn" class="btn btn-secondary" data-jy-next="<?php echo htmlspecialchars($return); ?>">Use a recovery code</button>
        </div>
        <div id="stepup-code-error" class="jy-auth-hint" role="alert"></div>
        <?php } elseif (!empty($last_code_words)) { ?>
        <p class="jy-auth-hint jy-mt-2" id="stepup-last-code"><?php echo htmlspecialchars($last_code_words); ?></p>
        <?php } ?>

        <div class="auth-links">
            <a href="<?php echo htmlspecialchars($return); ?>">Cancel</a>
        </div>
        <?php if (!empty($lost_passkey) && empty($touch_only)) { ?>
        <p class="jy-auth-hint jy-mt-2" id="stepup-lost-passkey"><?php echo htmlspecialchars($lost_passkey); ?></p>
        <?php } ?>

        </div><!-- /.jy-panel -->

        </div>
    </div>
</section>
</div>

<?php if (!empty($has_passkey) || !empty($recovery_codes)) { ?>
<?php echo PageScript::src('assets/js/passkeys.js'), PageScript::src('assets/js/passkey-pages.js'); ?>
<?php } ?>

<?php
    $page->public_footer();
?>
