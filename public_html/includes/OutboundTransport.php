<?php
/**
 * OutboundTransport - resolve "how do I send AS this mailbox?" into a configured
 * transport for the one EmailSender pipeline (§7).
 *
 * The system provider (§4) and the per-mailbox send (reader reply/forward) are
 * two ways to OBTAIN a transport, not two send implementations. This class is the
 * per-mailbox resolver: given a mailbox it returns a configured
 * EmailServiceProvider plus the identity to send as and whether the provider's
 * SMTP auto-files the Sent copy. The caller hands the transport to
 * EmailSender::send($msg, true, $transport) — the same path as the system
 * provider, never around it.
 *
 *   - IMAP-source mailbox (a connected account): SmtpProvider configured with
 *     SmtpConfig::fromConnectedAccount() — XOAUTH2 for Gmail/M365, app password
 *     for Yahoo/iCloud/Fastmail. From is the feed address.
 *   - Hosted alias (alias@our-domain): no source mailbox — `transport` is null,
 *     meaning "use the platform's active provider" (our domain's DKIM + SRS). A
 *     connected account cannot send AS a hosted alias (its SMTP forces its own
 *     From), so a relay-class provider is required; that is the global default.
 *
 * `filesSent` is the PRESETS smtp_files_sent capability: true when the provider's
 * SMTP saves the sent copy itself; false when two-way sync must APPEND it.
 *
 * @version 1.9 - a relay-fronted site with no provider is not refused whole: Joinery Direct recipients are reached,
 *                and EmailSender refuses the rest
 * @version 1.8 - a relay that cannot be read refuses the send instead of sending as though there were none
 * @version 1.7 - a site container's relay hides nothing (its address is shared and public), so its
 *                compose sends take the ordinary path (specs/multi_tenant_docker_hosts.md WP9)
 * @version 1.6 - the relay is inbound only: a hidden-origin send is allowed through an API
 *                provider by construction or through SMTP once the origin-leak probe has
 *                cleared it (InboundEmailHealth::hiddenOriginSendAllowed); the smarthost
 *                branch is gone (specs/relay_without_a_shell.md Q1)
 * @version 1.5 - forHostedAlias() refuses an address on an IMAP-source
 *   domain: mail from a connected account leaves only through that account's
 *   own SMTP, never platform egress (specs/imap_source_domain_boundaries.md §5)
 * @version 1.4
 */

require_once(PathHelper::getIncludePath('includes/EmailServiceProvider.php'));
require_once(PathHelper::getIncludePath('includes/SmtpConfig.php'));
require_once(PathHelper::getIncludePath('includes/email_providers/SmtpProvider.php'));
require_once(PathHelper::getIncludePath('includes/MailIdentityGuard.php'));

class OutboundTransport {

    /** @var EmailServiceProvider|null Configured transport; null = use the platform's active provider. */
    public $transport = null;

    /** @var string|null The address to send AS (forced From), or null to leave the caller's From. */
    public $fromAddress = null;

    /** @var bool Whether the provider's SMTP auto-files the sent copy (else two-way sync APPENDs it). */
    public $filesSent = false;

    /** @var string|null Why a usable transport could not be resolved (caller surfaces it). */
    public $error = null;

    /**
     * Resolve a transport for an IMAP-source mailbox (a connected account). The
     * From identity is the feed address; the transport authenticates as it.
     * Returns an OutboundTransport with `error` set (and `transport` null) when
     * the account cannot send (generic with no SMTP host, or not authorized).
     */
    public static function forConnectedAccount(InboundImapAccount $account): self {
        $t = new self();
        $t->fromAddress = $account->get('iia_username');
        $t->filesSent = $account->smtpFilesSent();

        if (!$account->isSendAuthorized()) {
            $t->error = $account->canSendViaSmtp()
                ? 'The connected account is not authorized to send — reconnect to allow sending.'
                : 'The connected account (generic IMAP) has no SMTP host — use a relay-class provider.';
            return $t;
        }

        try {
            $t->transport = new SmtpProvider(SmtpConfig::fromConnectedAccount($account));
        } catch (SmtpConfigException $e) {
            $t->error = $e->getMessage();
        }
        return $t;
    }

    /**
     * Resolve a transport for a hosted alias (alias@our-domain). There is no
     * source mailbox, so the platform's active provider sends it (transport null),
     * with the alias as the From identity and our domain's DKIM/SRS alignment.
     */
    public static function forHostedAlias(string $aliasAddress): self {
        $t = new self();
        $t->fromAddress = $aliasAddress;
        $t->filesSent = false; // no source mailbox to file a copy into

        // A connected account's address (user@gmail.com) is never a hosted
        // identity: the platform has no standing to put that From on the wire
        // through its own provider, the relay, or a DKIM signer. The send
        // reaches here only when the account's feed is disabled or paused —
        // the state every feed is born in — so the error names the fix rather
        // than falling through to a spoofed or nonsensical platform send.
        if (class_exists('InboundEmailDomain')) {
            $imap_row = InboundEmailDomain::GetByDomain(MailIdentityGuard::domainOf($aliasAddress));
            if ($imap_row !== false && $imap_row->is_imap_source()) {
                $t->error = 'This mailbox sends through its connected account, which is currently '
                    . 'disabled. Re-enable it under Mailbox → Accounts to send from this address.';
                return $t;
            }
        }

        // Relay-fronted deployment. The relay is INBOUND ONLY
        // (specs/relay_without_a_shell.md, Q1): compose sends leave through the
        // deployment's configured provider over an API raw-message path, so the
        // sent message's Received: chain begins inside the provider and the main
        // box IP appears nowhere. An SMTP provider may carry them too - but only
        // once the origin-leak probe has round-tripped clean, which is the
        // measurement that says this path hides the address.
        // Doctrine enforcement keys off the RECORDED cutover state, not the
        // relay row's mere existence: relays are born enabled and run through
        // the DNS move, during which sends must keep working the legacy way
        // (the origin is still public until the MX flips, so nothing leaks).
        // A site container has no mail server and its relay hides nothing: the
        // box's address is shared with its neighbours and published in their
        // DNS. Its compose sends take the ordinary path below.
        try {
            $relay = self::activeRelay();
        } catch (\Throwable $e) {
            // Unread is not "no relay": that answer sends from the box itself.
            error_log('[OutboundTransport] ' . $e->getMessage());
            $t->error = 'This message cannot be sent right now: the mail relay settings could not be read. Try again in a moment.';
            return $t;
        }
        $cutover_complete = ((string)Globalvars::get_instance()
            ->get_setting('mailbox_relay_cutover_complete') === '1');
        require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
        if ($relay !== null && $cutover_complete && mailbox_site_has_mail_server()) {
            require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
            if (EmailSender::getActiveProvider() === null
                    && trim((string)Globalvars::get_instance()->get_setting('email_fallback_service')) === '') {
                // Nothing for the rule below to hold back: no provider, and no
                // fallback the ordinary path would turn to. That path
                // reaches Joinery Direct recipients, which need no provider,
                // and says plainly that it cannot reach the others.
                $t->transport = null;
                return $t;
            }
            require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
            $verdict = InboundEmailHealth::hiddenOriginSendAllowed();
            if (!$verdict['allowed']) {
                $t->error = $verdict['reason'];
                return $t;
            }
            $provider = EmailSender::getActiveProvider();
            if ($provider instanceof ApiSubmissionRelay) {
                // Hand a fully formed, app-signed message to the provider's API
                // raw-message relay.
                require_once(PathHelper::getIncludePath('includes/RawRelayComposeTransport.php'));
                $t->transport = new RawRelayComposeTransport(self::hostedEnvelopeSender($aliasAddress), $provider);
                return $t;
            }
            // An SMTP provider the probe has cleared: the platform's ordinary
            // send path, which the probe measured.
            $t->transport = null;
            return $t;
        }

        if (MailIdentityGuard::isProtectedDomain(MailIdentityGuard::domainOf($aliasAddress))) {
            // A protected identity never rides the ambient provider: the box
            // submits it itself through SmtpProvider, whose send() runs the
            // in-app DKIM signer (sealed key, unwrapped in-window). DMARC passes
            // on the strict-aligned DKIM signature alone — the domain's SPF is
            // v=spf1 -all by design. This injected transport is also what marks
            // the send as the session-gated compose path for EmailSender's
            // ambient-send guard.
            $t->transport = new SmtpProvider(SmtpConfig::fromForwardingSettings());
            return $t;
        }

        $t->transport = null;  // platform active provider via the default EmailSender path
        return $t;
    }

    /**
     * The envelope sender (MAIL FROM) for a hosted-alias raw-relay send. For a
     * protected identity the envelope routes through the forwarding subdomain so
     * the protected domain's own v=spf1 -all never touches the envelope (its
     * aspf=s means the subdomain's SPF can never align the identity anyway). For a
     * non-protected domain the envelope is just the From address. Defensive: any
     * lookup failure falls back to the From address.
     */
    private static function hostedEnvelopeSender(string $aliasAddress): string {
        $domain = MailIdentityGuard::domainOf($aliasAddress);
        if ($domain === '' || !MailIdentityGuard::isProtectedDomain($domain)) {
            return $aliasAddress;
        }
        $sub = self::forwardingSubdomainOf($domain);
        $at = strpos($aliasAddress, '@');
        if ($sub === '' || strcasecmp($sub, $domain) === 0 || $at === false) {
            return $aliasAddress;
        }
        return substr($aliasAddress, 0, $at) . '@' . $sub;
    }

    /**
     * The forwarding subdomain configured for a hosted domain, or '' when the
     * mailbox plugin/domain is unavailable. Loaded defensively — a core send path
     * must not fatal if the plugin class or table is absent.
     */
    private static function forwardingSubdomainOf(string $domain): string {
        $path = PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php');
        if (!is_file($path)) {
            return '';
        }
        require_once($path);
        try {
            $model = InboundEmailDomain::GetByDomain($domain);
            return $model ? (string)$model->forwarding_subdomain() : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The active hardened ingest relay, or null on a colocated deployment (the
     * mailbox plugin absent, its table not built, or no enabled relay).
     *
     * @throws RuntimeException when the relay cannot be read
     */
    private static function activeRelay() {
        $path = PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php');
        if (!is_file($path)) {
            return null;
        }
        require_once($path);
        return MailboxRelay::active();
    }
}

/**
 * Resolve the outbound transport for a mailbox (§7). The mailbox is either a
 * connected InboundImapAccount (IMAP-source) or a hosted alias address string.
 * Reply/forward calls this, then sends via EmailSender::send($msg, true,
 * $result->transport) — through the single pipeline.
 *
 * @param InboundImapAccount|string $mailbox
 */
function resolveOutboundTransport($mailbox): OutboundTransport {
    if ($mailbox instanceof InboundImapAccount) {
        return OutboundTransport::forConnectedAccount($mailbox);
    }
    return OutboundTransport::forHostedAlias((string)$mailbox);
}
