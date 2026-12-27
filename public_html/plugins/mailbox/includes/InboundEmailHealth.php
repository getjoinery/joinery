<?php
/**
 * InboundEmailHealth - provisioning check methods for the Inbound Email
 * plugin's runtime dependencies.
 *
 * Each public static method here is a `code` provisioning check (see the
 * "Declaring host provisioners" section of docs/plugin_developer_guide.md).
 * A check method verifies one of the plugin's real runtime dependencies and
 * rethrows any failure as ProvisioningCheckFailed with a clean message. It
 * must be side-effect-free, time-bounded, and cheap to run.
 *
 * The inbound_mail_server and domain DNS checks are provider-aware: they
 * consult InboundProviderRegistry::active() and dispatch accordingly. The
 * spam-scanner check goes one step further and asks MailboxSpamPolicy, which
 * folds provider and topology into a single expected/present question.
 *
 * The relay outbound checks are MODE-aware (specs/mailbox_relay_inbound_only.md):
 * compose rides the provider's API or an SMTP path the origin-leak probe has
 * cleared, so checkOutboundTransportClass + checkOutboundOriginLeak apply and
 * checkRelayReachable is a pinned ping; the two provider
 * checks are no-ops. The check list always matches the chosen path.
 *
 * @version 1.36 - forwardingCounts(): a forward to a mailbox on this site is not forwarding, so it takes no sending route
 * @version 1.35 - local mail that came back after an uninstall: the check names the two buttons for it
 * @version 1.34 - with no relay enabled, whether the mail still goes to one follows the DNS (mailStillGoesToGoneRelay())
 * @version 1.33 - a failed relay read fails the check instead of reading as no relay
 * @version 1.32 - checkRelayMapFresh() compares RelayMapSync::pushedHash(), the map as pushed to this relay
 * @version 1.31 - comments: the window lives in RamStore, not APCu (strategy/object_free_window_store.md WP4)
 * @version 1.30 - forwardingInUse(): the sending route is checked only while something forwards
 * @version 1.29 - relay fixes point at the Relay section on the Server tab
 * @version 1.28 - the spam scanner checks point at Run setup again on the Plugins page, not a command to
 *                 type on the host (plugin_installer_from_the_browser.md D3)
 * @version 1.27 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.26 - a site container has no mail server: checkInboundMailServer asks for an enabled
 *   relay when its mail arrives by SMTP and a domain receives here; checkOriginHidden does not apply
 * @version 1.25 - checkContentSpamScanner checks the milter (wired, answering on 11332) on a
 *   deployment with no relay or webhook provider; the controller probe is gone
 * @version 1.24 - IPv4 and IPv6: the origin is this server's IPv4 and its public IPv6
 *                (originAddresses); the leak scan, the MX check (AAAA) and SPF look for both,
 *                compared as addresses (IpAddress)
 * @version 1.23 - the origin-leak probe is found by its stored header block (iem_raw_headers), not
 *                only the raw message, which most rows do not keep; the scan skips a loopback
 *                hostname (localhost), which identifies no machine
 * @version 1.22 - checkSealingMailboxHolders() asks for the vault of the mailbox's seal
 *   scope, so a Fortress holder without a mail vault is named
 * @version 1.21 - the origin probe skips relay-sealed domains (the Seal at the
 *   relay add-on); the sealing-holders check counts Private only
 * @version 1.20 - checkSearchIndexStorage() also counts the File era's index bytes no File
 *                 holds any more (a leaked blob, or a file no row names), and the check is
 *                 reported to a management node (fleet_report in plugin.json)
 * @version 1.20 - hiddenOriginSendAllowed() reads the origin-leak probe only for a provider that
 *                 needs it; an API provider or none answers without the raw-mail search
 * @version 1.19 - checkSearchIndexStorage(): the search index is one file per owner,
 *                 and a count that says otherwise is named before a disk fills
 *                 (specs/implemented/mailbox_search_index_blob_leak.md)
 * @version 1.17 - checkSearchIndexEngine() probes the index's real table shape
 * @version 1.18 - the relay is inbound only: hiddenOriginSendAllowed() and originProbeVerdict()
 *                 are the sending gate (an API provider passes by construction, an SMTP path
 *                 passes on a fresh clean probe); the smarthost mode and the tunnel SMTP
 *                 check are gone (specs/relay_without_a_shell.md Q1)
 * @version 1.17 - checkRelayReachable() (a pinned ping on a relay without a shell); with
 *                 no relay after a recorded cutover, checkInboundMailServer says the MX
 *                 points at a relay this deployment no longer has (specs/relay_without_a_shell.md)
 * @version 1.16 - checkSealingMailboxHolders(): a protected mailbox with nobody
 *                 to seal to is held mail, so it is named loudly and early
 * @version 1.15 - checkRelayMapFresh() grades a differing map: pending
 *                 (ProvisioningCheckPending) while the reconcile task is
 *                 alive and succeeding, failed only when it will not converge
 * @version 1.14
 */

require_once(PathHelper::getIncludePath('includes/ProvisioningCheckFailed.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/DnsResolver.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundProviderRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));

class InboundEmailHealth {

    /**
     * Verify the inbound mail server / receiving infrastructure.
     *
     * For Postfix: same as before — port 25 must be listening locally.
     * For webhook providers (Mailgun): not applicable; passes silently
     * because the provider's own infrastructure handles MX.
     */
    public static function checkInboundMailServer() {
        // Relay-fronted deployment (specs/…hardened_ingest_relay § Phase 8/9): the
        // MTA runs on the relay, not here — the main box's local port 25 is not a
        // health requirement. The relay's own port 25 / milters / tunnel are covered
        // by checkRelayReachable. Setting-aware inversion
        // (specs/mailbox_listener_decommission.md): once the listener is recorded as
        // decommissioned, an ANSWERING port 25 is the failure — the attack surface
        // the decommission removed has come back.
        $settings = Globalvars::get_instance();
        // A site container has no mail server of its own: mail that arrives by
        // SMTP reaches it only through a relay (specs/multi_tenant_docker_hosts.md
        // WP9). A webhook provider needs none, and goes on below.
        require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
        if (mailbox_needs_relay()) {
            if (self::activeRelay() === null && mailbox_receiving_domain_exists()) {
                throw new ProvisioningCheckFailed(
                    'No relay is enabled, so no mail reaches this site: it has no '
                    . 'mail server of its own. Set up or enable a relay on the Server tab.');
            }
            return;
        }
        if (self::activeRelay() === null && InboundEmailSetupCheck::mailStillGoesToGoneRelay()) {
            // The world still sends this deployment's mail to a relay it no longer
            // has: every domain's MX points at it, and no enabled relay row
            // remains (Deleted, Disabled, or the machine is gone).
            // Nothing is changed automatically - both ways out change where the
            // world sends mail - but the check says so in one sentence.
            throw new ProvisioningCheckFailed(
                'Mail is addressed to a relay this deployment no longer has: the cutover is recorded '
                . 'complete, but no relay is enabled. Create a relay on the Server tab, or repoint every '
                . 'hosted domain\'s MX at this server and turn its mail listener on.');
        }
        if (self::activeRelay() !== null) {
            $recorded = strtolower(trim((string)$settings->get_setting('mailbox_local_listener')));
            if ($recorded === 'decommissioned') {
                $sock = @stream_socket_client('tcp://127.0.0.1:25', $errno, $errstr, 2);
                if ($sock) {
                    @fclose($sock);
                    throw new ProvisioningCheckFailed(
                        'Local mail is recorded as uninstalled, but port 25 answers on this server. In the Relay '
                        . 'section on the Server tab, press Uninstall local mail, or Reinstall local mail to keep it.'
                    );
                }
            }
            return;
        }

        $provider = InboundProviderRegistry::active();
        if ($provider::isWebhook()) {
            // Webhook-based providers don't run a local mail server. The provider's
            // own DNS / signing key are checked by checkDomainDns + the Setup tab.
            return;
        }

        // Postfix-style: local SMTP port 25 must be accepting connections.
        $sock = @stream_socket_client('tcp://127.0.0.1:25', $errno, $errstr, 2);
        if (!$sock) {
            throw new ProvisioningCheckFailed(
                'Local SMTP (port 25) is not accepting connections: ' . ($errstr ?: 'connection refused')
            );
        }
        @fclose($sock);
    }

    /**
     * Every protected mailbox has exactly one member, and that member holds a
     * vault (specs/mailbox_connect_flow.md § E).
     *
     * This is the visible half of the store-time refusal. A protected mailbox
     * with nobody to seal to does not store its mail in the clear — it declines
     * it, and the sender keeps retrying — so the mail is safe but WAITING, and
     * the senders' queues expire in hours to days. This check is what turns that
     * deadline into a non-event: it fails loudly, naming the mailbox, well
     * inside the shortest retry window.
     *
     * @throws ProvisioningCheckFailed when any protected mailbox cannot be sealed to.
     */
    public static function checkSealingMailboxHolders() {
        require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
        require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

        $db = DbConnector::get_instance()->get_db_link();
        $sql = "SELECT a.iea_inbound_email_alias_id AS alias_id, a.iea_alias AS local_part,
                       d.ied_domain AS domain_name,
                       (SELECT COUNT(*) FROM ieg_inbound_email_mailbox_grants g
                         WHERE g.ieg_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id) AS holders
                  FROM iea_inbound_email_aliases a
                  JOIN ied_inbound_email_domains d
                    ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
                 WHERE a.iea_delete_time IS NULL AND d.ied_delete_time IS NULL
                   AND coalesce(a.iea_handler, '') = ''
                   AND " . InboundEmailAlias::effectiveLevelSql('a', 'd') . " IN ('"
                       . InboundEmailDomain::LEVEL_PRIVATE . "','"
                       . InboundEmailDomain::LEVEL_FORTRESS . "')";
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $broken = array();
        foreach ($rows as $row) {
            $address = $row['local_part'] . '@' . $row['domain_name'];
            $holders = intval($row['holders']);
            if ($holders === 0) {
                $broken[] = $address . ' has no member';
                continue;
            }
            if ($holders > 1) {
                $broken[] = $address . ' has ' . $holders . ' members';
                continue;
            }
            $holder_id = InboundEmailMessage::singleOwnerUserId(intval($row['alias_id']));
            $scope = InboundEmailMessage::sealScopeFor(intval($row['alias_id']), null);
            if ($holder_id === null || InboundEmailMessage::loadSealVault($holder_id, $scope) === null) {
                $broken[] = $address . '\'s member has no '
                    . ($scope === UserEncryptionVault::SCOPE_USER ? 'vault' : strtolower(VaultScopes::labelFor($scope)));
            }
        }

        if (count($broken)) {
            throw new ProvisioningCheckFailed(
                'Protected mail is being held rather than stored, because it has no key to seal to: '
                . implode('; ', array_slice($broken, 0, 5))
                . (count($broken) > 5 ? ' (and ' . (count($broken) - 5) . ' more)' : '')
                . '. Give each one exactly one member who holds a vault, or set it to Standard. '
                . 'Senders are retrying meanwhile; their queues expire in hours to days.'
            );
        }
    }

    /**
     * A handler alias (a plugin's address, such as Boards') sits on a domain that does
     * not seal its mail. An alias takes its level from its domain, so a domain raised to
     * Private later leaves the alias still storing but no longer handing anything to its
     * plugin: the router withholds a sealing alias's mail (InboundEmailRouter::handOver).
     * This fails naming each such address so the feature that relies on it is not
     * silently off.
     *
     * @throws ProvisioningCheckFailed when any enabled handler alias seals its content.
     */
    public static function checkHandlerAliasLevels() {
        require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));

        $db = DbConnector::get_instance()->get_db_link();
        $rows = $db->query("SELECT a.iea_alias AS local_part, a.iea_handler AS handler, d.ied_domain AS domain_name
                  FROM iea_inbound_email_aliases a
                  JOIN ied_inbound_email_domains d
                    ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
                 WHERE a.iea_delete_time IS NULL AND d.ied_delete_time IS NULL AND a.iea_is_enabled = true
                   AND coalesce(a.iea_handler, '') <> ''
                   AND " . InboundEmailAlias::effectiveLevelSql('a', 'd') . " IN ('"
                       . InboundEmailDomain::LEVEL_PRIVATE . "','"
                       . InboundEmailDomain::LEVEL_FORTRESS . "')")->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows)) {
            $broken = array();
            foreach ($rows as $row) {
                $broken[] = $row['local_part'] . '@' . $row['domain_name'] . ' (' . $row['handler'] . ')';
            }
            throw new ProvisioningCheckFailed(
                'Email to a feature is switched off because its address is on a protected domain: '
                . implode('; ', array_slice($broken, 0, 5))
                . (count($broken) > 5 ? ' (and ' . (count($broken) - 5) . ' more)' : '')
                . '. The mail is still stored in the mailbox; it is not handed to the feature. '
                . 'Set the domain back to Standard, or move the feature to another domain.'
            );
        }
    }

    /** The active hardened ingest relay, or null on a colocated deployment. */
    private static function activeRelay() {
        require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
        return MailboxRelay::active();
    }

    /** The custom header a compose origin-leak probe stamps so the check can find its round-tripped copy. */
    const ORIGIN_PROBE_HEADER = 'X-Joinery-Origin-Probe';

    /** Connection timeout, in seconds, applied to the relay check. */
    const RELAY_TIMEOUT = 5;

    /**
     * What forwards mail off this site, by kind: enabled mailboxes on enabled
     * domains with a destination that is not a mailbox here
     * (InboundEmailAlias::outside_destinations()), enabled domains whose
     * catch-all forwards to an address that is not one, and enabled filters
     * with a Forward to action, which relay even to a mailbox here. A forward
     * to a mailbox on this site is delivered here and takes no sending route
     * (specs/mailbox_forward_here.md). The Setup tab's SRS row and its
     * Sending route row both read this.
     *
     * @return array{mailbox:int, catch-all:int, filter:int}
     */
    public static function forwardingCounts(): array {
        $db = DbConnector::get_instance()->get_db_link();
        $counts = array('mailbox' => 0, 'catch-all' => 0, 'filter' => 0);
        $alias_ids = $db->query("SELECT a.iea_inbound_email_alias_id FROM iea_inbound_email_aliases a
                JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
                WHERE a.iea_delete_time IS NULL AND a.iea_is_enabled
                  AND d.ied_delete_time IS NULL AND d.ied_is_enabled
                  AND a.iea_delivery_mode IN ('forward', 'forward_and_store')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($alias_ids as $alias_id) {
            if ((new InboundEmailAlias((int)$alias_id, TRUE))->outside_destinations()) {
                $counts['mailbox']++;
            }
        }
        $catch_alls = $db->query("SELECT d.ied_catch_all_address FROM ied_inbound_email_domains d
                WHERE d.ied_delete_time IS NULL AND d.ied_is_enabled
                  AND d.ied_catch_all_mode = 'forward' AND COALESCE(TRIM(d.ied_catch_all_address), '') <> ''")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($catch_alls as $address) {
            if (!InboundEmailAlias::is_here((string)$address)) {
                $counts['catch-all']++;
            }
        }
        $counts['filter'] = (int)$db->query("SELECT count(*) FROM ief_inbound_email_filters f
                WHERE f.ief_delete_time IS NULL AND f.ief_is_enabled
                  AND COALESCE(TRIM(f.ief_action_forward_to), '') <> ''")->fetchColumn();
        return $counts;
    }

    /**
     * Whether anything on this server forwards mail off this site, and so
     * takes the sending route (forwardingCounts()). Mail the site writes itself
     * (receipts, notifications) leaves through EmailSender and never takes
     * this route.
     */
    public static function forwardingInUse(): bool {
        return array_sum(self::forwardingCounts()) > 0;
    }

    /**
     * Verify the relay used to forward mail. The router resolves one of two
     * paths (resolveRelayProvider):
     *
     *   - Provider raw-MIME relay (Mailgun/SMTP/SES) — verify the provider's
     *     own configuration is complete. A healthy provider credential passes
     *     even when the legacy smtp_* settings are empty.
     *   - SMTP fallback — acquire the relay via createMailer(), connect, and
     *     immediately close. It sends nothing: it verifies acquisition, not
     *     delivery.
     *
     * @throws ProvisioningCheckFailed if the resolved relay cannot be verified.
     */
    public static function checkForwardingRelay() {
        // Nothing forwards, so nothing takes this route: an unreachable SMTP
        // host is not a fault until a mailbox, catch-all or filter would use it.
        if (!self::forwardingInUse()) {
            return;
        }
        $router = new InboundEmailRouter();

        // Provider raw-MIME relay active: verify the provider credential.
        $relay = $router->resolveRelayProvider();
        if ($relay !== null) {
            $class = get_class($relay);
            $validation = $class::validateConfiguration();
            if (empty($validation['valid'])) {
                throw new ProvisioningCheckFailed(
                    'Outgoing mail leaves through ' . $class::getLabel()
                    . ', but its configuration is incomplete: '
                    . implode('; ', $validation['errors'] ?? array()));
            }
            return;
        }

        // SMTP fallback relay.
        $mailer = $router->createMailer();

        // Bound the connection so a dead relay cannot hang the check — the
        // provisioning system cannot forcibly interrupt blocked PHP I/O.
        $mailer->Timeout = self::RELAY_TIMEOUT;

        try {
            $connected = $mailer->smtpConnect();
        } catch (\Throwable $e) {
            // An unexpected error from the SMTP library: rethrow it as the
            // expected dependency-failure signal so it reports as `unmet`.
            throw new ProvisioningCheckFailed('Sending route error: ' . $e->getMessage());
        }

        if (!$connected) {
            $detail = $mailer->ErrorInfo !== '' ? $mailer->ErrorInfo : 'connection failed';
            $mailer->smtpClose();
            throw new ProvisioningCheckFailed('Could not connect to the forwarding SMTP relay: ' . $detail);
        }

        $mailer->smtpClose();
    }

    /**
     * Every enabled IMAP feed can open its mailbox.
     *
     * Reads the feed's announced health state (InboundImapAccount::observeFetchOutcome
     * keeps it current on every fetch path) rather than connecting: a broken
     * feed is one the poller has already found broken, and this check puts that
     * finding on the plugin's standard health surfaces instead of only inside
     * the mailbox pages. Passes silently when there are no feeds.
     *
     * @throws ProvisioningCheckFailed naming each broken feed, its reason and the fix.
     */
    public static function checkImapFeeds() {
        require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
        $broken = array();
        $feeds = new MultiInboundImapAccount(array('enabled' => true, 'deleted' => false));
        foreach ($feeds as $feed) {
            if ((string)$feed->get('iia_health_state') !== InboundImapAccount::HEALTH_BROKEN) {
                continue;
            }
            $payload = $feed->feedHealthPayload('broken', $feed->needsReauth());
            $broken[] = $payload['address'] . ' (' . $payload['provider'] . '): ' . $payload['reason'];
        }
        if (!empty($broken)) {
            throw new ProvisioningCheckFailed(
                count($broken) . ' connected mailbox' . (count($broken) === 1 ? ' has' : 'es have')
                . ' stopped receiving mail — ' . implode(' | ', $broken)
                . '. Press Reconnect on the Accounts tab.');
        }
    }

    /**
     * Verify DNS and host setup for every enabled inbound domain.
     *
     * Delegates to InboundEmailSetupCheck — the single verification engine the
     * Setup tab also uses — and fails the provisioner if any required
     * per-domain check (MX exists / not a CNAME / resolves / points here, SPF
     * exists / authorizes, no mydestination conflict) is failing. Recommended
     * items (DKIM, DMARC) surface on the Setup tab but never fail this check.
     *
     * Scoped to the per-domain layer only, so it does not pay for the host or
     * outbound-relay checks — those are separate provisioners.
     *
     * @throws ProvisioningCheckFailed if any enabled domain has a required failure.
     */
    public static function checkDomainDns() {
        require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));

        $provider = InboundProviderRegistry::active();

        $multi = new MultiInboundEmailDomain(array('deleted' => false, 'enabled' => true), array('ied_domain' => 'ASC'));
        $multi->load();

        $problems = [];
        foreach ($multi as $d) {
            foreach ($provider::getSetupChecks($d->get('ied_domain')) as $r) {
                // Only per-domain layers count toward this provisioner; the
                // host / mailhost layers belong to checkInboundMailServer().
                if ($r['layer'] !== 'domain') {
                    continue;
                }
                if ($r['severity'] === InboundEmailSetupCheck::REQUIRED
                    && $r['status'] === InboundEmailSetupCheck::FAIL) {
                    $problems[] = $r['scope'] . ' — ' . $r['summary'];
                }
            }
        }

        if ($problems) {
            throw new ProvisioningCheckFailed(
                count($problems) . ' inbound-domain setup problem(s): ' . implode('; ', $problems)
            );
        }
    }

    /**
     * Verify this server's own spam scanner (spam_learning_in_core.md).
     *
     * The scanner is a header-stamping milter that ships with the mail stack:
     * install_email.sh installs it unconditionally. Only a deployment with no
     * relay and no webhook provider has one in its mail path, so only that one
     * is checked: the milter must be in Postfix's chain and answering on 11332.
     * A relay-fronted or webhook deployment has no local scanner to check — its
     * mail is scanned before it arrives — and passes silently.
     *
     * A missing scanner is never a delivery problem: mail flows without the
     * scanner's headers and the rest of the verdict order still runs.
     *
     * @throws ProvisioningCheckFailed when the milter is unwired or not answering.
     */
    public static function checkContentSpamScanner() {
        require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxSpamPolicy.php'));

        if (!MailboxSpamPolicy::mailStackPresent() || MailboxSpamPolicy::upstreamScanner() !== 'none') {
            return;
        }

        if (!MailboxSpamPolicy::milterWired()) {
            throw new ProvisioningCheckFailed(
                'Postfix is not handing mail to the spam scanner (' . MailboxSpamPolicy::MILTER_ENTRY
                . ' is missing from smtpd_milters), so inbound mail carries no scanner verdict. '
                . 'The mail setup repairs the wiring: Run setup again on the Plugins page.'
            );
        }

        if (!MailboxSpamPolicy::milterAnswering()) {
            throw new ProvisioningCheckFailed(
                'The spam scanner that ships with the mail stack is not answering on port '
                . MailboxSpamPolicy::MILTER_PORT . '. Mail is unaffected (Postfix accepts it unscanned), '
                . 'but it carries no scanner verdict. The mail setup installs or repairs it: Run setup again on the Plugins page.'
            );
        }
    }

    /**
     * Verify ext-sqlite3 is loaded WITH FTS5 compiled in — MailboxIndex's
     * sealed search index (specs/implemented/inbound_email_encryption_at_rest.md
     * § 6) has no fallback: without it, search on a sealed mailbox is simply
     * unavailable (the reader surfaces this, not a 500). The RAM-store/swap host
     * hardening this feature also depends on is the vault's own VaultHealth
     * check (includes/VaultHealth.php), not repeated here.
     *
     * @throws ProvisioningCheckFailed if ext-sqlite3 is missing, or FTS5 is
     *         not compiled into the linked sqlite3 library.
     */
    public static function checkSearchIndexEngine() {
        if (!class_exists('SQLite3')) {
            throw new ProvisioningCheckFailed(
                'ext-sqlite3 is not loaded — the sealed mailbox search index (MailboxIndex) requires it.'
            );
        }
        try {
            // The index's own shape (MailboxIndex::FTS_DDL): contentless_delete
            // needs SQLite 3.43+, so an older library fails here at provisioning
            // rather than at the first unlock.
            $db = new SQLite3(':memory:');
            $ok = @$db->exec(str_replace('mailfts', 't', MailboxIndex::FTS_DDL));
            $err = $ok ? '' : $db->lastErrorMsg();
            $db->close();
            if (!$ok) {
                throw new \RuntimeException($err);
            }
        } catch (\Throwable $e) {
            throw new ProvisioningCheckFailed(
                'ext-sqlite3 is loaded but FTS5 with contentless_delete (SQLite 3.43+) is unavailable: '
                . $e->getMessage()
            );
        }
    }

    /**
     * The search index is not accumulating copies of itself.
     *
     * Each mailbox owner's persisted index is one file at one path, so the
     * healthy answer is one file per owner and nothing else. Two things say
     * otherwise, and both did happen: a File row carrying the index's source
     * (the shape this replaced, where every persist wrote a new one and relied
     * on deleting the last — on one node that delete failed for ten weeks and
     * filled the disk), and a file in the index directory that the sweep would
     * take. A third is what the File era can leave even after its rows are
     * gone: index bytes in the private upload directory that no File holds (a
     * blob whose reference leaked, or a file no row names at all). Nothing
     * anywhere asserted a count before, which is why ten weeks passed; this is
     * that assertion.
     *
     * The same answer reaches a management node: plugin.json marks this check
     * fleet_report, so the hourly plugin health report carries it to the
     * node's status.
     *
     * @throws ProvisioningCheckFailed naming what is there to be reclaimed.
     */
    public static function checkSearchIndexStorage() {
        require_once(PathHelper::getIncludePath('data/files_class.php'));
        require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_mailbox_search_index_class.php'));

        $db = DbConnector::get_instance()->get_db_link();
        $stmt = $db->prepare('SELECT COUNT(*) FROM fil_files WHERE fil_source = ?');
        $stmt->execute(array(MailboxIndex::FILE_SOURCE));
        $file_rows = (int)$stmt->fetchColumn();

        $sweep = InboundMailboxSearchIndex::sweepPersistedIndexes(true);
        $legacy = InboundMailboxSearchIndex::sweepLegacyBlobs(true);
        $bytes = (int)$sweep['bytes'];
        $size = $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB'
            : ($bytes >= 1024 ? round($bytes / 1024) . ' KB' : $bytes . ' bytes');

        $problems = array();
        if ($file_rows > 0) {
            $problems[] = $file_rows . ' search-index file record' . ($file_rows === 1 ? '' : 's')
                . ' left from before the index moved to one path per owner — every one is a copy '
                . 'nothing reads (specs/implemented/mailbox_search_index_blob_leak.md)';
        }
        if ($sweep['removed'] > 0) {
            $problems[] = $sweep['removed'] . ' stray file' . ($sweep['removed'] === 1 ? '' : 's')
                . ' in ' . MailboxIndex::blobDir() . ': ' . implode(', ', array_map('basename', $sweep['paths']));
        }
        if ($legacy['removed'] > 0) {
            $problems[] = $legacy['removed'] . ' search-index cop' . ($legacy['removed'] === 1 ? 'y' : 'ies')
                . ' from before the move that no file record holds any more ('
                . round($legacy['bytes'] / 1048576, 1) . ' MiB in the upload directory): '
                . implode(', ', $legacy['names']);
        }
        if (count($problems)) {
            throw new ProvisioningCheckFailed(implode('; ', $problems)
                . '. The persisted indexes hold ' . $size . '. The mailbox index sweep '
                . '(Retention) removes the stray files and the unheld copies; the file records '
                . 'are reclaimed with File::permanent_delete().');
        }
    }

    // ---------------------------------------------------- hardened ingest relay

    /**
     * Is the relay reachable? One pinned, signed GET /relay/ping
     * (specs/relay_without_a_shell.md): the ping is the only window into a relay,
     * so this check is also what refreshes the stored answer the Setup tab
     * renders. No-op on colocated deployments.
     */
    public static function checkRelayReachable() {
        $relay = self::activeRelay();
        if ($relay === null) {
            return;
        }
        if (!$relay->usesRelayApi()) {
            throw new ProvisioningCheckFailed('This relay row carries no identity pin, so this server has no way to '
                . 'reach it: it predates the relay API. Create a new relay and delete this row.');
        }
        // One pinned, signed GET /relay/ping. The failure class is the
        // diagnosis - a dead machine, an updated one whose pin has not landed
        // here, or a clock or key problem - and the ping's stored answer is what
        // the Setup tab renders.
        $health = $relay->pollHealth();
        if ($health['state'] === MailboxRelay::HEALTH_UNREACHABLE) {
            throw new ProvisioningCheckFailed('The relay at ' . $relay->get('mrl_public_ip')
                . ' did not answer its API (' . (string)($health['failure'] ?? 'unreachable') . '): '
                . (string)$health['detail']);
        }
    }

    /**
     * The relay spool is draining: a pull ran recently. A stalled pull means mail
     * is accumulating (sealed) on the relay and not reaching the inbox. No-op on
     * colocated deployments.
     */
    public static function checkRelaySpoolDraining() {
        $relay = self::activeRelay();
        if ($relay === null) {
            return;
        }
        $last = trim((string)$relay->get('mrl_last_pull_time'));
        if ($last === '') {
            throw new ProvisioningCheckFailed('The relay spool has never been pulled — is the relay reconcile task enabled?');
        }
        // The pull runs every cron pass; the threshold allows several missed
        // 5-minute passes before calling it stalled.
        if (strtotime($last . ' UTC') < time() - 1800) {
            throw new ProvisioningCheckFailed(
                'The relay spool has not been pulled since ' . $last . ' UTC (over 30 minutes) — the pull task may be stalled.'
            );
        }
    }

    /**
     * No recoverable mail is stranded on the relay. The pull HOLDS (does not
     * delete) blobs whose domain is disabled/unconfigured or whose relay-sealed
     * owner is not yet resolvable, so an operator needs to see when mail is
     * waiting — re-enabling the domain (or restoring the grant/vault) drains it
     * on the next pull; left alone it ages out past the grace window. No-op on
     * colocated deployments (specs/mailbox_data_loss_fixes.md, Fixes 6/7).
     */
    public static function checkRelaySpoolHeld() {
        $relay = self::activeRelay();
        if ($relay === null) {
            return;
        }
        $held = intval($relay->get('mrl_last_pull_held'));
        if ($held > 0) {
            throw new ProvisioningCheckFailed(
                $held . ' message(s) are held on the relay — their domain is disabled/unconfigured '
                . 'or their mailbox owner is not yet resolvable. Re-enable the domain (or restore the '
                . 'grant/vault) and they store on the next pull; otherwise they age out after the grace window.'
            );
        }
    }

    /**
     * The relay's alias map is fresh: the map the relay is running matches what the
     * current domains/aliases would produce. A stale map risks bouncing newly
     * created aliases (reject_unmatched). No-op on colocated deployments.
     *
     * A differing map is TWO different situations, graded apart: every change
     * to domains, aliases, or the system sender passes through a stale window
     * of up to one reconcile tick, and that is the system working — pending
     * (ProvisioningCheckPending), not failed. It is a failure only when the
     * reconcile task cannot be counted on to converge it: never ran, errored
     * on its last run, or has not run inside the pending window.
     */
    public static function checkRelayMapFresh() {
        $relay = self::activeRelay();
        if ($relay === null) {
            return;
        }
        require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayMapSync.php'));
        try {
            $artifacts = (new RelayMapExporter($relay))->build();
        } catch (\Throwable $e) {
            throw new ProvisioningCheckFailed('Could not build the relay alias map to check freshness: ' . $e->getMessage());
        }
        if (RelayMapSync::pushedHash($relay, $artifacts) === (string)$relay->get('mrl_map_content_hash')) {
            return;
        }

        $reconcile = self::relayReconcileTaskState();
        if (self::relayMapConverging($reconcile['last_run_time'], $reconcile['last_run_status'])) {
            throw new ProvisioningCheckPending(
                'Address changes are queued — the relay reconcile task pushes them within a few minutes.'
            );
        }
        throw new ProvisioningCheckFailed(
            'The relay alias map is out of date and the relay reconcile task will not converge it: '
            . $reconcile['problem'] . ' A stale map can bounce newly created addresses.'
        );
    }

    /**
     * Is a differing relay map merely waiting on the next reconcile tick?
     * True when the task's last run succeeded within the pending window — the
     * task reports a failed push as an error run, so recent success means the
     * push machinery works and convergence is one tick away. Pure, so the
     * grading rule is testable without a relay.
     *
     * @param string|null $last_run_time  UTC 'Y-m-d H:i:s' (or null = never ran)
     * @param string|null $last_run_status
     * @param string|null $now_utc        Injectable clock for tests.
     */
    public static function relayMapConverging(?string $last_run_time, ?string $last_run_status,
            ?string $now_utc = null): bool {
        if ($last_run_time === null || $last_run_time === '' || $last_run_status !== 'success') {
            return false;
        }
        $now = $now_utc ?: gmdate('Y-m-d H:i:s');
        $window_start = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') - self::RELAY_MAP_PENDING_SECONDS);
        return substr($last_run_time, 0, 19) >= $window_start;
    }

    /** How long a differing map may ride on "the task will get it" before it
     *  is a fault. Three reconcile ticks at the usual 5-minute cron cadence. */
    const RELAY_MAP_PENDING_SECONDS = 900;

    /**
     * The reconcile task's standing, plus a human phrase for the failure case.
     * @return array{last_run_time:?string,last_run_status:?string,problem:string}
     */
    private static function relayReconcileTaskState(): array {
        $last_time = null;
        $last_status = null;
        try {
            require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));
            $tasks = new MultiScheduledTask(array('task_class' => 'MailboxRelayReconcile', 'deleted' => false));
            $tasks->load();
            foreach ($tasks as $task) {
                $last_time = $task->get('sct_last_run_time') ?: null;
                $last_status = $task->get('sct_last_run_status') ?: null;
                break;
            }
        } catch (\Throwable $e) {
            return array('last_run_time' => null, 'last_run_status' => null,
                'problem' => 'the task\'s state could not be read (' . $e->getMessage() . ').');
        }
        if ($last_time === null) {
            $problem = 'the task has never run — check that cron is running scheduled tasks.';
        } elseif ($last_status !== 'success') {
            $problem = 'its last run (' . substr((string)$last_time, 0, 16) . ' UTC) did not succeed — '
                . 'see the scheduled task log.';
        } else {
            $problem = 'it last ran ' . substr((string)$last_time, 0, 16) . ' UTC and has not run since — '
                . 'check that cron is running scheduled tasks.';
        }
        return array('last_run_time' => $last_time, 'last_run_status' => $last_status, 'problem' => $problem);
    }

    /**
     * This server's own public addresses, the ones a hidden origin must not
     * show: the configured IPv4 (mailbox_public_ip), and its public IPv6 as
     * the machine would use it to reach the internet ('' when it has none).
     *
     * @return array{ipv4:string, ipv6:string}
     */
    public static function originAddresses(): array {
        static $ipv6 = null;
        if ($ipv6 === null) {
            $ipv6 = IpAddress::detectPublicIpv6();
        }
        return array(
            'ipv4' => trim((string)Globalvars::get_instance()->get_setting('mailbox_public_ip')),
            'ipv6' => $ipv6,
        );
    }

    /**
     * Deployment-wide origin-hiding check: once a relay exists, the main box's
     * public IP must not appear in ANY hosted domain's mail DNS (MX or the mail
     * hostname A record) — a single leak defeats the hidden origin. Not
     * limited to relay-sealed domains. No-op on colocated deployments.
     */
    public static function checkOriginHidden() {
        $relay = self::activeRelay();
        if ($relay === null) {
            return;
        }
        // A site container's relay hides nothing: the box's address is shared
        // with its neighbours and published in their DNS.
        require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
        if (!mailbox_site_has_mail_server()) {
            return;
        }
        // Before the DNS cutover completes, the box's address is expected in
        // mail DNS — the Setup tab rows walk the move. Assert only once the
        // recorded cutover verdict says the relay fronts everything.
        if ((string)Globalvars::get_instance()->get_setting('mailbox_relay_cutover_complete') !== '1') {
            return;
        }
        $origin = self::originAddresses();
        $origin_ip = $origin['ipv4'];
        $origin_ipv6 = $origin['ipv6'];
        if ($origin_ip === '' && $origin_ipv6 === '') {
            return; // unknown origin address — nothing to assert against
        }

        $domains = new MultiInboundEmailDomain(array('enabled' => true, 'deleted' => false));
        $domains->load();
        $leaks = array();
        foreach ($domains as $domain) {
            $name = trim((string)$domain->get('ied_domain'));
            if ($name === '') {
                continue;
            }
            try {
                foreach (DnsResolver::getMx($name) as $mx) {
                    $target = (string)($mx['host'] ?? '');
                    if ($target === '') {
                        continue;
                    }
                    if ($origin_ip !== '' && IpAddress::in($origin_ip, DnsResolver::getA($target))) {
                        $leaks[] = $name . ' (MX ' . $target . ' → ' . $origin_ip . ')';
                    }
                    if ($origin_ipv6 !== '' && IpAddress::in($origin_ipv6, DnsResolver::getAaaa($target))) {
                        $leaks[] = $name . ' (MX ' . $target . ' → ' . $origin_ipv6 . ')';
                    }
                }
                // SPF TXT can also expose the origin: a v=spf1 record still listing
                // the main box IP (ip4:<origin>) leaks it even with the MX moved
                // (specs/mailbox_relay_fix_pack.md § additional gap).
                foreach (DnsResolver::getTxt($name) as $txt) {
                    if (stripos($txt, 'v=spf1') === false) {
                        continue;
                    }
                    foreach (array($origin_ip, $origin_ipv6) as $ip) {
                        if ($ip !== '' && self::spfNamesIp($txt, $ip)) {
                            $leaks[] = $name . ' (SPF lists ' . $ip . ')';
                        }
                    }
                }
            } catch (\Throwable $e) {
                // A transient resolver failure is not an origin leak; skip this domain.
                continue;
            }
        }
        if (!empty($leaks)) {
            throw new ProvisioningCheckFailed(
                'The main box\'s address is present in mail DNS for: ' . implode(', ', array_unique($leaks))
                . ' — point every hosted domain\'s MX at the relay and drop the origin from SPF to keep it hidden.'
            );
        }
    }

    /** True if an SPF record names $ip via an ip4:/ip6: mechanism (network part match). */
    private static function spfNamesIp(string $spf, string $ip): bool {
        foreach (preg_split('/\s+/', trim($spf)) as $token) {
            $t = ltrim($token, '+-~?');
            if (stripos($t, 'ip4:') === 0 || stripos($t, 'ip6:') === 0) {
                if (IpAddress::same(substr($t, 4), $ip)) {
                    return true;
                }
            }
        }
        return false;
    }

    // ------------------------------------------- relay outbound (the relay is inbound only)

    /** How long a passed origin-leak probe stays good evidence. */
    const ORIGIN_PROBE_FRESH_DAYS = 7;

    /**
     * May hidden-origin compose mail leave through the active provider?
     *
     * The relay is inbound only, so every sent message leaves through the
     * configured provider. SMTP submission stamps the submitting client's IP
     * into the first Received: header, which is the address the relay exists to
     * conceal - so on a hidden-origin deployment sending is allowed when the
     * provider submits over an API (ApiSubmissionRelay: it passes by
     * construction) OR when the most recent origin-leak probe round-tripped
     * clean within its freshness window. Refused otherwise, with the probe named
     * as the remedy: an operator who runs their own Postfix strips the
     * submission Received line, runs the probe, and sends; if they got it wrong
     * the probe catches it before any real mail leaks.
     *
     * The probe is read only when the answer turns on it (an SMTP provider):
     * finding it searches the raw text of recent mail, and the reader asks this
     * once per mailbox on every page load.
     *
     * @return array{allowed:bool, reason:string, probe:?array} probe is null when not consulted
     */
    public static function hiddenOriginSendAllowed(): array {
        require_once(PathHelper::getIncludePath('includes/EmailServiceProvider.php'));
        require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
        $provider = EmailSender::getActiveProvider();
        if ($provider === null) {
            return array('allowed' => false, 'probe' => null,
                'reason' => 'No outbound email provider is configured - hidden-origin compose mail has nothing to leave through.');
        }
        if ($provider instanceof ApiSubmissionRelay) {
            return array('allowed' => true, 'probe' => null, 'reason' => '');
        }
        $probe = self::originProbeVerdict();
        $label = method_exists($provider, 'getLabel') ? $provider::getLabel() : get_class($provider);
        if ($probe['state'] === 'passed') {
            return array('allowed' => true, 'probe' => $probe, 'reason' => '');
        }
        $why = ($probe['state'] === 'failed')
            ? 'the last origin-leak probe found this server exposed in the delivered headers (' . $probe['message'] . ')'
            : 'no origin-leak probe has round-tripped clean in the last ' . self::ORIGIN_PROBE_FRESH_DAYS . ' days';
        return array('allowed' => false, 'probe' => $probe,
            'reason' => 'Sent mail cannot leave through ' . $label . ' without proof it hides this server\'s address: '
                . $why . '. Run the origin-leak probe from the Relay section on the Server tab, or use a provider that '
                . 'submits over an API (Mailgun or Amazon SES).');
    }

    /**
     * The most recent origin-leak probe's verdict: 'passed' (round-tripped
     * clean within the freshness window), 'failed' (round-tripped with this
     * server exposed), or 'none' (no readable probe in the window).
     *
     * @return array{state:string, message:string, checked_time:string}
     */
    public static function originProbeVerdict(): array {
        $found = self::latestOriginProbe();
        if ($found === null) {
            return array('state' => 'none', 'message' => 'no origin-leak probe has been delivered in the last '
                . self::ORIGIN_PROBE_FRESH_DAYS . ' days', 'checked_time' => '');
        }
        $origin = self::originAddresses();
        $leaks = self::scanHeadersForOrigin($found['raw'], $origin['ipv4'], (string)gethostname(), $origin['ipv6']);
        if (!empty($leaks)) {
            return array('state' => 'failed', 'message' => implode('; ', $leaks), 'checked_time' => $found['time']);
        }
        return array('state' => 'passed', 'message' => 'the delivered probe carried no trace of this server',
            'checked_time' => $found['time']);
    }

    /**
     * Sending is allowed only along a route the origin cannot leak through: an
     * API provider by construction, or an SMTP path the origin-leak probe has
     * cleared within its window. No-op on colocated deployments.
     */
    public static function checkOutboundTransportClass() {
        $relay = self::activeRelay();
        if ($relay === null) {
            return;
        }
        $verdict = self::hiddenOriginSendAllowed();
        if (!$verdict['allowed']) {
            throw new ProvisioningCheckFailed($verdict['reason']);
        }
    }

    /**
     * Out-and-back origin-leak probe. When a compose origin-leak probe has been
     * round-tripped (sent from a hosted alias out through the real outbound path
     * and back in via the relay MX — see sendOriginProbe), scan its delivered
     * headers for this box's public IP or its internal hostname (gethostname()).
     * Pass = absent. This checks the FACT (no leak) rather than the MECHANISM
     * (API vs SMTP), so it also catches a provider that starts stamping the
     * submitter's IP. No-op with no probe yet delivered.
     */
    public static function checkOutboundOriginLeak() {
        $relay = self::activeRelay();
        if ($relay === null) {
            return;
        }
        $verdict = self::originProbeVerdict();
        if ($verdict['state'] === 'none') {
            // No probe delivered yet (or its raw is sealed and unreadable) - nothing
            // to assert. The relay tab offers a "Run origin-leak probe" button.
            return;
        }
        if ($verdict['state'] === 'failed') {
            throw new ProvisioningCheckFailed(
                'The last outbound origin-leak probe found this server exposed in the delivered headers: '
                . $verdict['message'] . ' - sent mail must not carry the main box IP or hostname.');
        }
    }

    /**
     * The most recently delivered origin-leak probe (carries the
     * ORIGIN_PROBE_HEADER marker) as ['raw' => MIME, 'time' => received], or
     * null when none is readable inside the freshness window. Side-effect-free.
     */
    private static function latestOriginProbe(): ?array {
        try {
            $db = DbConnector::get_instance()->get_db_link();
            // The time window keeps the ILIKE scan bounded as the table grows -
            // and it IS the freshness window: a probe older than this is stale
            // evidence, not proof.
            //
            // The header block is all the scan reads, and it is kept in
            // iem_raw_headers: the full raw message is offloaded or not kept at
            // all on most rows, so a probe searched for only there was never
            // found. The raw column stays as the fallback for a row that has no
            // header block of its own.
            $marker = '%' . self::ORIGIN_PROBE_HEADER . '%';
            $stmt = $db->prepare(
                "SELECT COALESCE(NULLIF(iem_raw_headers, ''), iem_raw_message) AS headers, iem_received_time
                   FROM iem_inbound_email_messages
                 WHERE iem_received_time >= ? AND (iem_raw_headers ILIKE ? OR iem_raw_message ILIKE ?)
                 ORDER BY iem_received_time DESC LIMIT 1");
            $stmt->execute(array(
                LibraryFunctions::time_shift(gmdate('Y-m-d H:i:s'), '-' . self::ORIGIN_PROBE_FRESH_DAYS . ' days', 'Y-m-d H:i:s'),
                $marker, $marker,
            ));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || (string)$row['headers'] === '') {
                return null;
            }
            return array('raw' => (string)$row['headers'], 'time' => (string)$row['iem_received_time']);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Scan a raw message's HEADER BLOCK (up to the first blank line) for the
     * origin IP or internal hostname, returning a human-readable leak description
     * per needle found (empty array = clean). Pure and side-effect-free so it is
     * unit-testable in isolation — the security-critical core of the probe. The
     * mail hostname is deliberately NOT a needle: on a relay-fronted deployment it
     * names the relay and is expected in the chain.
     */
    public static function scanHeadersForOrigin(string $raw, string $origin_ip, string $internal_hostname, string $origin_ipv6 = ''): array {
        $normalized = str_replace("\r\n", "\n", $raw);
        $split = strpos($normalized, "\n\n");
        $block = ($split !== false) ? substr($normalized, 0, $split) : $normalized;

        // Each needle is matched on token boundaries so a needle never matches
        // inside a LONGER token: 203.0.113.7 must not flag 203.0.113.78, and a
        // hostname must not flag a distinct FQDN that merely contains it.
        $needles = array();
        $origin_ip = trim($origin_ip);
        if ($origin_ip !== '') {
            $needles['this server\'s IP (' . $origin_ip . ')'] =
                '/(?<![0-9.])' . preg_quote($origin_ip, '/') . '(?![0-9.])/';
        }
        // A very short hostname would false-positive against unrelated tokens; a
        // real host FQDN is well over this floor. A loopback name identifies no
        // machine: every host calls itself localhost, and a relay's scanner
        // signs its own header with it (X-Rspamd-Server: localhost), which read
        // as this server leaking when it had not.
        $internal_hostname = trim($internal_hostname);
        $generic = in_array(strtolower($internal_hostname),
            array('localhost', 'localhost.localdomain', 'localhost6', 'localhost6.localdomain6', 'ip6-localhost', 'ip6-loopback'), true);
        if (strlen($internal_hostname) >= 4 && !$generic) {
            $needles['this server\'s hostname (' . $internal_hostname . ')'] =
                '/(?<![A-Za-z0-9._-])' . preg_quote($internal_hostname, '/') . '(?![A-Za-z0-9-])/i';
        }

        $leaks = array();
        // The server's IPv6, matched as an address: an IPv6 is written many ways.
        $origin_ipv6 = trim($origin_ipv6);
        if ($origin_ipv6 !== '') {
            foreach (explode("\n", $block) as $line) {
                foreach (IpAddress::ipv6Tokens($line) as $token) {
                    if (IpAddress::same($token, $origin_ipv6)) {
                        $colon = strpos($line, ':');
                        $hdr = ($colon !== false && ($line === '' || !($line[0] === ' ' || $line[0] === "\t")))
                            ? trim(substr($line, 0, $colon)) : 'a folded header';
                        $leaks[] = 'this server\'s IPv6 (' . $origin_ipv6 . ') in the ' . $hdr . ' header';
                        break 2;
                    }
                }
            }
        }
        foreach ($needles as $desc => $needle) {
            foreach (explode("\n", $block) as $line) {
                if (preg_match($needle, $line)) {
                    $colon = strpos($line, ':');
                    $hdr = ($colon !== false && ($line === '' || !($line[0] === ' ' || $line[0] === "\t")))
                        ? trim(substr($line, 0, $colon)) : 'a folded header';
                    $leaks[] = $desc . ' in the ' . $hdr . ' header';
                    break;
                }
            }
        }
        return $leaks;
    }

    /**
     * Send an out-and-back origin-leak probe: a message from a hosted alias to
     * itself, marked with ORIGIN_PROBE_HEADER, through the REAL outbound path
     * (resolveOutboundTransport → the provider's API in the default mode). It
     * leaves via the provider and returns via the relay MX; checkOutboundOriginLeak
     * then scans the delivered copy. Relay-fronted deployments only.
     *
     * @return array{ok:bool,message:string}
     */
    public static function sendOriginProbe(): array {
        $relay = self::activeRelay();
        if ($relay === null) {
            return array('ok' => false, 'message' => 'No active relay — the origin-leak probe only applies to a relay-fronted deployment.');
        }

        // The probe target must be a REAL enabled store-mode alias: the relay's
        // SMTP-time recipient validation only accepts listed aliases (an invented
        // address would bounce under reject_unmatched and the round trip would
        // silently never complete), and only a stored delivery lands in
        // iem_inbound_email_messages where checkOutboundOriginLeak can find it.
        // Relay-sealed domains are skipped — their delivered raw is sealed to
        // the owner's key, so the server could never scan it.
        $address = self::originProbeTarget();
        if ($address === '') {
            return array('ok' => false, 'message' => 'No enabled store-mode alias on a Standard or Private domain to '
                . 'receive the probe — create one (delivery mode "Store") and run the probe again.');
        }

        require_once(PathHelper::getIncludePath('includes/OutboundTransport.php'));
        require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
        require_once(PathHelper::getIncludePath('includes/EmailMessage.php'));

        $token = bin2hex(random_bytes(8));

        $result = resolveOutboundTransport($address);
        if ($result->transport === null && $result->error) {
            return array('ok' => false, 'message' => $result->error);
        }

        $msg = new EmailMessage();
        $msg->from($address, 'Origin Probe')
            ->to($address)
            ->subject('Joinery origin-leak probe ' . $token)
            ->text('Automated origin-leak probe (' . $token . '). Safe to ignore.')
            ->header(self::ORIGIN_PROBE_HEADER, $token);

        try {
            $ok = (new EmailSender())->send($msg, false, $result->transport);
        } catch (\Throwable $e) {
            return array('ok' => false, 'message' => 'Probe send failed: ' . $e->getMessage());
        }
        if (!$ok) {
            return array('ok' => false, 'message' => 'Probe send failed — the provider rejected the message.');
        }
        return array('ok' => true, 'message' => 'Probe sent from ' . $address
            . ' to itself. It leaves via the provider and returns via the relay MX; re-check in a minute.');
    }

    /**
     * The full address of the alias an origin-leak probe is sent to (and from):
     * the first enabled store-capable alias (store or forward_and_store) on an
     * enabled domain without the Seal at the relay add-on, or '' when none
     * exists. Without it because the delivered copy must be server-readable for the header scan; a listed
     * alias because the relay's recipient validation rejects anything else.
     */
    private static function originProbeTarget(): string {
        $domains = new MultiInboundEmailDomain(array('enabled' => true, 'deleted' => false), array('ied_domain' => 'ASC'));
        $domains->load();
        require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
        foreach ($domains as $domain) {
            if ($domain->relay_seals_to_owner()) {
                continue;
            }
            $aliases = new MultiInboundEmailAlias(
                array('domain_id' => intval($domain->key), 'enabled' => true, 'deleted' => false),
                array('iea_alias' => 'ASC'));
            $aliases->load();
            foreach ($aliases as $alias) {
                $mode = (string)$alias->get('iea_delivery_mode');
                if ($mode === InboundEmailAlias::MODE_STORE || $mode === InboundEmailAlias::MODE_FORWARD_AND_STORE) {
                    return strtolower(trim((string)$alias->get('iea_alias'))) . '@'
                        . strtolower(trim((string)$domain->get('ied_domain')));
                }
            }
        }
        return '';
    }
}
