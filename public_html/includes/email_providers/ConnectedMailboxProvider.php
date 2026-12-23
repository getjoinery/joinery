<?php
/**
 * ConnectedMailboxProvider - "send all site email through my connected account".
 *
 * A thin, auto-discovered EmailServiceProvider so a connected mailbox (any IMAP
 * account: Gmail/Microsoft OAuth, or Yahoo/iCloud/Fastmail app password) is a
 * first-class, selectable choice in the active-provider dropdown, matching the
 * unified onboarding (§6). It has no SMTP mechanics of its own: it reads which
 * account from the connected_account_id setting and sends through an SmtpProvider
 * transport configured with SmtpConfig::fromConnectedAccount() — the same single
 * SMTP path the global provider uses.
 *
 * Its only distinct responsibilities are UX (pick the account) and forcing From
 * to that account's address: consumer/provider SMTP rewrites the envelope sender
 * and From to the authenticated identity, so every message ships AS the connected
 * address (the accepted single-identity trade-off, §5). Account health is shared
 * with inbound — a sign-in the server refuses flags iia_needs_reauth so one
 * Reconnect fixes both directions.
 *
 * @version 1.2 - a send that fails hands the message back with the From it came with, so a fallback service sends it as
 *   the site; only an answer that refuses the sign-in asks for a reconnect, never one that refuses the message
 * @version 1.1 - send() notes the connected path to MailSendOutcome (handed on to the account's own server)
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SmtpMailer.php'));
require_once(PathHelper::getIncludePath('includes/SmtpConfig.php'));

class ConnectedMailboxProvider implements EmailServiceProvider {

    const SETTING_ACCOUNT = 'connected_account_id';

    /**
     * Load the InboundImapAccount model lazily — it lives in the inbound_email
     * plugin. Loading it at file scope would fatal provider auto-discovery (and
     * thus all email) if the plugin files were absent. Returns false when the
     * connected-account model is unavailable, so this provider degrades to "no
     * accounts" instead of breaking the rest of the email system.
     */
    private static function accountModelAvailable(): bool {
        if (class_exists('InboundImapAccount')) {
            return true;
        }
        $file = PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php');
        if (is_file($file)) {
            require_once($file);
        }
        return class_exists('InboundImapAccount');
    }

    public static function getKey(): string {
        return 'connected_account';
    }

    public static function getLabel(): string {
        return 'Connected Email Account';
    }

    public static function getSpfMechanism(string $domain): string
    {
        // No SPF mechanism: mail leaves through the connected account's own
        // infrastructure, whose SPF the account's provider publishes.
        return '';
    }

    /**
     * Valid when an account is selected and authorized to send. Surfaces the
     * proactive "Reconnect to allow sending" case (§4.1): an account connected for
     * IMAP only (e.g. Microsoft without SMTP.Send) is reported as needing a
     * reconnect before it is usable as the outbound provider.
     */
    public static function validateConfiguration(): array {
        $account = self::selectedAccount();
        if (!$account) {
            return array('valid' => false, 'errors' => array('No connected account selected'));
        }

        if (!$account->canSendViaSmtp()) {
            return array('valid' => false, 'errors' => array(
                'The selected account has no SMTP host (generic IMAP) — use a relay-class provider to send for it.'));
        }

        if (!$account->isSendAuthorized()) {
            if ($account->isOAuth()) {
                return array('valid' => false, 'errors' => array(
                    'Reconnect the account to allow sending — its current authorization does not include send permission.'));
            }
            return array('valid' => false, 'errors' => array('The selected account is not fully credentialed to send.'));
        }

        return array('valid' => true, 'errors' => array());
    }

    public function send(EmailMessage $message): bool {
        $account = self::selectedAccount();
        if (!$account) {
            error_log('[ConnectedMailboxProvider] No connected account selected for outbound.');
            return false;
        }

        // Force From to the authenticated identity. Consumer/provider SMTP rewrites
        // it anyway; setting it explicitly keeps headers honest and avoids rejects.
        // It stays after a send, which is counted under the domain it went out as;
        // a message that was not sent goes back as it came, for the fallback service.
        $from = $message->getFrom();
        $from_name = $message->getFromName();
        $settings = Globalvars::get_instance();
        $message->from($account->get('iia_username'), $from_name ?: $settings->get_setting('defaultemailname'));
        $sent = false;
        try {
            $sent = self::sendAs($account, $message);
        } finally {
            if (!$sent) {
                $message->from($from, $from_name);
            }
        }
        return $sent;
    }

    /** Send a message that already carries the account's From. */
    private static function sendAs(InboundImapAccount $account, EmailMessage $message): bool {
        // Proactive guard: never attempt a send we know is unauthorized.
        if (!$account->isSendAuthorized()) {
            error_log('[ConnectedMailboxProvider] Account #' . $account->key
                . ' is not authorized to send — reconnect to allow sending.');
            if ($account->isOAuth() && !$account->needsReauth()) {
                $account->markNeedsReauth();
            }
            return false;
        }

        try {
            $config = SmtpConfig::fromConnectedAccount($account);
        } catch (SmtpConfigException $e) {
            error_log('[ConnectedMailboxProvider] ' . $e->getMessage());
            return false;
        }

        $mailer = new SmtpMailer($config);
        $mailer->applyMessage($message);
        // Sent as the external account through its own server, which signs it.
        MailSendOutcome::notePath(MailSendOutcome::PATH_CONNECTED,
            self::getKey() . ':' . strtolower(trim((string)$config->host)));

        if ($mailer->send()) {
            return true;
        }

        self::classifyFailure($account, (string)$mailer->ErrorInfo, $mailer->signInRefusal());
        return false;
    }

    public function sendBatch(EmailMessage $message, array $recipients): array {
        $failed = array();
        foreach ($recipients as $email) {
            $individual = new EmailMessage();
            $individual->to($email)
                       ->subject($message->getSubject());
            if ($message->getHtmlBody()) {
                $individual->html($message->getHtmlBody());
            } else {
                $individual->text($message->getTextBody());
            }
            foreach ($message->getHeaders() as $name => $value) {
                $individual->header($name, $value);
            }
            if ($message->getReplyTo()) {
                $individual->replyTo($message->getReplyTo());
            }
            try {
                if (!$this->send($individual)) {
                    $failed[] = $email;
                }
            } catch (\Exception $e) {
                error_log('[ConnectedMailboxProvider] Batch send failed for ' . $email . ': ' . $e->getMessage());
                $failed[] = $email;
            }
        }
        return array('success' => empty($failed), 'failed_recipients' => $failed);
    }

    // ── Internal ────────────────────────────────────────────────────────────

    /** Load the InboundImapAccount chosen in the connected_account_id setting, or null. */
    public static function selectedAccount(): ?InboundImapAccount {
        if (!self::accountModelAvailable()) {
            return null;
        }
        $id = intval(Globalvars::get_instance()->get_setting(self::SETTING_ACCOUNT));
        if ($id <= 0) {
            return null;
        }
        $account = new InboundImapAccount($id, TRUE);
        return $account->key ? $account : null;
    }

    /**
     * Whether a failed send says the account's sign-in was refused: the one failure
     * a reconnect mends, and the one that stops every later message.
     *
     * The server's answer to the sign-in decides when there is one: 535, 534, or
     * the 334 that carries a token's refusal. A 4xx there is "try again later".
     *
     * Past the sign-in, only an answer that says the session is not signed in
     * counts: 5.7.8, 5.7.9, 5.7.14, and Microsoft's 5.7.139 and 5.7.57 ("Client
     * was not authenticated"). Every other 5.7 answer is about this message or
     * its sender: 5.7.1 (refused as spam or by policy), 5.7.26, and Microsoft's
     * 5.7.60 (may not send as this address), which an account that IS signed in
     * gets, and gets again after a reconnect.
     *
     * @param string      $error           PHPMailer's ErrorInfo
     * @param string|null $sign_in_refusal SmtpMailer::signInRefusal()
     */
    public static function isSignInRefusal(string $error, ?string $sign_in_refusal): bool {
        if ($sign_in_refusal !== null && preg_match('/^4/', $sign_in_refusal)) {
            return false;
        }
        return ($sign_in_refusal !== null && preg_match('/^(?:334|53[45])/', $sign_in_refusal))
            || stripos($error, 'could not authenticate') !== false
            || preg_match('/(?<![0-9.])5\.7\.(?:8|9|14|57|139)(?![0-9])/', $sign_in_refusal . ' ' . $error);
    }

    /**
     * Classify a send failure into the two actionable buckets the spec calls for
     * (§4.1, §9). A refused sign-in flags the shared account for Reconnect; rate-
     * limit/quota failures record a visible status and a migration nudge. The
     * strings come from PHPMailer/the SMTP server — never a credential.
     */
    private static function classifyFailure(InboundImapAccount $account, string $error, ?string $sign_in_refusal = null): void {
        if (self::isSignInRefusal($error, $sign_in_refusal)) {
            if ($account->isOAuth()) {
                $account->markNeedsReauth();
            }
            error_log('[ConnectedMailboxProvider] Send authentication failed for account #' . $account->key
                . '. If this is a Microsoft 365 account, your tenant may block SMTP AUTH org-wide — '
                . 'use Mailgun/SES, or have your admin enable SMTP AUTH. Otherwise reconnect the account.');
            return;
        }

        if ($sign_in_refusal !== null) {
            $error .= ' ' . $sign_in_refusal;
        }
        $rate_markers = array('/\brate\b/i', '/quota/i', '/too many/i', '/throttl/i', '/(?<![0-9.])4\.7\./', '/try again later/i',
            '/limit exceeded/i');
        foreach ($rate_markers as $marker) {
            if (preg_match($marker, $error)) {
                $provider_label = $account->getPreset()['label'] ?? 'The connected account';
                $account->recordStatus($provider_label . ' is rate-limiting send — consider a dedicated provider (Mailgun/SES).');
                error_log('[ConnectedMailboxProvider] ' . $provider_label
                    . ' is rate-limiting send for account #' . $account->key
                    . ' — consider switching the active provider to Mailgun/SES.');
                return;
            }
        }

        error_log('[ConnectedMailboxProvider] Send failed for account #' . $account->key . ': ' . $error);
    }
}
