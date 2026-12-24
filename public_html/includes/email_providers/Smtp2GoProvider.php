<?php
/**
 * Smtp2GoProvider — SMTP2GO over its v3 HTTP API.
 *
 * One credential does everything: the API key sends mail AND registers the
 * sending domain, so a site is configured by pasting a key rather than by
 * copying an SMTP username and password out of a dashboard. That is why this
 * is an API provider and not a preset pointed at mail.smtp2go.com — the
 * registrar half is what lets guided setup register the domain and read back
 * the records it needs, instead of sending the operator away to do it by hand.
 *
 * SMTP2GO REFUSES TO SEND FROM AN UNVERIFIED SENDER, so registration is not a
 * nicety here: until the domain is added and its records resolve, every send
 * fails. The wizard's DNS stage exists for exactly that gap.
 *
 * THE RECORDS ARE THREE CNAMEs, NOT A TXT KEY. SMTP2GO issues a DKIM record
 * as a CNAME at its own selector, a return-path (VERP) CNAME at a subdomain of
 * the sender's domain, and — only when link tracking is on — a tracking CNAME.
 * Prescribing a TXT record for the DKIM row, or omitting the return-path row,
 * leaves a domain that never verifies while every dashboard says it was added.
 *
 * NO SPF MECHANISM. Because the return path lives on the customer's own
 * subdomain, SPF is evaluated against a record SMTP2GO maintains behind that
 * CNAME and the From domain needs no include: — see getSpfMechanism().
 *
 * Not a RawMessageRelay: /email/mime takes only the encoded message, with no
 * envelope sender and no chosen envelope recipients, so it cannot express what
 * inbound forwarding needs. Forwarding keeps using the SMTP relay.
 *
 * @version 1.10 - RefusedAddressSource: the addresses it will not deliver to, and trying one again
 * @version 1.9 - a display name with a comma or other special character is quoted, the sender's and the recipients'
 *   (EmailMessage::addressText())
 * @version 1.8 - requests go through ProviderHttp; an attachment that yields no bytes fails the send
 *   (specs/email_provider_sdk_removal.md WP1, B6)
 * @version 1.7 - RefusesUnregisteredSenderDomains: it refuses a From domain the account does not hold
 * @version 1.6 - dkimSigningDomain(): the domain a send from a given From domain is signed as
 * @version 1.5 - records are read from dkim_expected / rpath_expected / cname_expected, what the provider
 *   asks for; the _value fields are what DNS shows now and are empty until published (B159)
 * @version 1.4 - with no API key, getSendingDomainState answers '' and says why without asking the
 *                API or logging a failure for every domain a Setup run checks
 * @version 1.3 - a domain the account does not hold is 'not_registered', not '':
 *                SMTP2GO answers that filter with a 400 "…or it doesn't exist",
 *                which the reader took for an outage, so a fresh domain was
 *                never registered (isUnknownDomainAnswer)
 * @version 1.2 - getSendingDomainError(): why the last domain lookup failed, in the
 *                operator's terms — a key too narrow for the Sender Domains
 *                endpoints is named as such, with the checkbox that fixes it
 * @version 1.1 - SingleKeyProvider: declares the shape of its API keys
 * @version 1.0
 */

require_once(PathHelper::getComposerAutoloadPath());


class Smtp2GoProvider implements EmailServiceProvider, DkimRecordSource, SendingDomainRegistrar, RefusesUnregisteredSenderDomains, SingleKeyProvider, RefusedAddressSource {

    /** The regionless endpoint, which serves accounts in every region. */
    const API_BASE = 'https://api.smtp2go.com/v3/';

    /**
     * The endpoints this provider calls, as [path => [what it does, the
     * permission group it sits under in SMTP2GO]].
     *
     * The group names are what the operator actually sees: SMTP2GO's key
     * permissions are listed by group (its own endpoint index at
     * /v3/api/index is the authority), so a report that named only paths
     * would send someone hunting for a checkbox that is not labelled that way.
     */
    const ENDPOINTS_USED = array(
        '/email/send'    => array('send mail', 'Emails'),
        '/email/batch'   => array('send bulk mail in one call', 'Emails'),
        '/domain/add'    => array('register the sending domain', 'Sender Domains'),
        '/domain/view'   => array('read the domain\'s DNS records', 'Sender Domains'),
        '/domain/verify' => array('ask SMTP2GO to re-check DNS', 'Sender Domains'),
        '/suppression/view'   => array('see which addresses bounce', 'Suppressions'),
        '/suppression/remove' => array('try an address that bounced again', 'Suppressions'),
    );

    /** @var array<string,string> Per-request cache of domain => state. */
    private static $domain_state = array();
    /** @var array<string,array|null> Per-request cache of domain => response entry. */
    private static $domain_entry = array();
    /** @var array<string,string> Per-request cache of domain => why the lookup failed ('' = it did not). */
    private static $domain_error = array();

    public static function getKey(): string {
        return 'smtp2go';
    }

    public static function getLabel(): string {
        return 'SMTP2GO';
    }

    /** SMTP2GO keys are api- and 32 characters. */
    public static function apiKeyPattern(): string {
        return '/^api-[A-Za-z0-9]{32}$/';
    }

    /**
     * None — and deliberately, not for want of looking it up.
     *
     * SMTP2GO sends with a return path on a subdomain of the sending domain
     * (the em###### CNAME below), so the SPF check runs against a record
     * SMTP2GO maintains at the far end of that CNAME. Adding include: terms to
     * the From domain's own policy authorizes nothing extra and spends one of
     * the ten DNS lookups an SPF evaluation is allowed. Callers read '' as
     * "nothing to prescribe", which is exactly right here.
     */
    public static function getSpfMechanism(string $domain): string {
        return '';
    }

    public static function validateConfiguration(): array {
        $errors = array();
        if (trim((string)Globalvars::get_instance()->get_setting('smtp2go_api_key')) === '') {
            $errors[] = 'SMTP2GO API key not configured';
        }
        return array('valid' => empty($errors), 'errors' => $errors);
    }

    /**
     * Live validation for the settings panel.
     *
     * /api_keys/permissions is answerable by EVERY key whatever its scope, so
     * it separates the two failures an operator confuses: a key that is wrong
     * (401) from a key that is real but too narrow for part of what this
     * provider does. The second is reported as a working key with a note
     * naming what it cannot do, because sending still works — only guided
     * domain setup is lost.
     */
    public static function validateApiConnection(): array {
        $key = trim((string)Globalvars::get_instance()->get_setting('smtp2go_api_key'));
        if ($key === '') {
            return array('success' => false, 'label' => 'Not Configured', 'details' => array(),
                'error' => 'Enter an API key to validate the connection');
        }

        try {
            $data = self::post('api_keys/permissions', array());
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (stripos($message, '401') !== false || stripos($message, 'unauthor') !== false) {
                return array('success' => false, 'label' => 'API Key Rejected', 'details' => array(),
                    'error' => 'SMTP2GO rejected this API key. Check it was copied whole, and that it is not disabled.');
            }
            return array('success' => false, 'label' => 'API Connection Failed', 'details' => array(),
                'error' => $message);
        }

        // The permission list sits either at the top level or one level in,
        // depending on how the key was issued; read whichever answers.
        $allowed = array();
        foreach (self::asList($data) as $entry) {
            if (is_string($entry)) {
                $allowed[] = $entry;
            } elseif (is_array($entry)) {
                foreach (self::asList($entry['data'] ?? array()) as $inner) {
                    if (is_string($inner)) { $allowed[] = $inner; }
                }
            }
        }

        $missing = array();
        $groups = array();
        // An empty list is a key whose permissions this endpoint did not
        // enumerate, not a key that can do nothing — say nothing rather than
        // accuse a working key.
        if (!empty($allowed)) {
            foreach (self::ENDPOINTS_USED as $path => $spec) {
                if (!in_array($path, $allowed, true)) {
                    $missing[$path] = $spec[0];
                    $groups[$spec[1]] = $spec[1];
                }
            }
        }

        $details = array('Endpoints this key may use' => empty($allowed) ? '(not reported)' : count($allowed));
        if (!empty($missing)) {
            $details['Cannot'] = implode('; ', $missing);
            $details['To fix'] = 'In SMTP2GO under Sending, then API Keys, give this key the '
                . implode(' and ', $groups) . ' permission'
                . (count($groups) > 1 ? 's.' : '.');
        }
        return array(
            'success' => true,
            'label'   => empty($missing) ? 'API Key Valid' : 'API Key Valid (Limited Permissions)',
            'details' => $details,
            'error'   => null,
        );
    }

    // ── Sending ─────────────────────────────────────────────────────────

    public function send(EmailMessage $message): bool {
        try {
            $payload = $this->buildPayload($message);
        } catch (RuntimeException $e) {
            error_log('[Smtp2GoProvider] Send failed: ' . $e->getMessage());
            return false;
        }
        $payload['to'] = self::formatAddresses($message->getRecipients());
        $cc = self::formatAddresses($message->getCc());
        if (!empty($cc)) { $payload['cc'] = $cc; }
        $bcc = self::formatAddresses($message->getBcc());
        if (!empty($bcc)) { $payload['bcc'] = $bcc; }

        try {
            $data = self::post('email/send', $payload);
        } catch (Throwable $e) {
            error_log('[Smtp2GoProvider] Send failed: ' . $e->getMessage());
            return false;
        }
        return self::sendSucceeded($data);
    }

    /**
     * One call per chunk through /email/batch, which takes up to 1,000
     * complete email objects and answers positionally — so a chunk that
     * partially fails still reports exactly which addresses were not accepted.
     *
     * Each recipient gets their own message rather than sharing a To: line:
     * a bulk send must never show its recipients to each other.
     *
     * A chunk that fails outright falls back to sending its members one at a
     * time. The common cause is a key permitted for /email/send and nothing
     * else, and a narrow key should cost speed, not delivery.
     */
    public function sendBatch(EmailMessage $message, array $recipients): array {
        try {
            $base = $this->buildPayload($message);
        } catch (RuntimeException $e) {
            error_log('[Smtp2GoProvider] Batch send failed: ' . $e->getMessage());
            return array('success' => false, 'failed_recipients' => array_values($recipients));
        }
        $failed = array();

        foreach (array_chunk(array_values($recipients), 500) as $chunk) {
            $emails = array();
            foreach ($chunk as $address) {
                $entry = $base;
                $entry['to'] = array($address);
                $emails[] = $entry;
            }

            try {
                $data = self::post('email/batch', array('emails' => $emails));
            } catch (Throwable $e) {
                error_log('[Smtp2GoProvider] Batch chunk failed, sending individually: ' . $e->getMessage());
                $failed = array_merge($failed, $this->sendIndividually($base, $chunk));
                continue;
            }

            // Positional: entry i answers for recipient i. An entry carrying
            // neither an id nor a schedule is a refusal for that address.
            $results = self::asList($data);
            foreach ($chunk as $i => $address) {
                $result = $results[$i] ?? null;
                $accepted = is_array($result)
                    && (!empty($result['email_id']) || !empty($result['schedule_id']));
                if (!$accepted) {
                    $failed[] = $address;
                }
            }
        }

        return array('success' => empty($failed), 'failed_recipients' => $failed);
    }

    /** One /email/send per address; the addresses that were not accepted. */
    private function sendIndividually(array $base, array $addresses): array {
        $failed = array();
        foreach ($addresses as $address) {
            $payload = $base;
            $payload['to'] = array($address);
            try {
                if (!self::sendSucceeded(self::post('email/send', $payload))) {
                    $failed[] = $address;
                }
            } catch (Throwable $e) {
                error_log('[Smtp2GoProvider] Send to ' . $address . ' failed: ' . $e->getMessage());
                $failed[] = $address;
            }
        }
        return $failed;
    }

    /** Did a send response accept everything it was given? */
    private static function sendSucceeded(array $data): bool {
        $succeeded = (int)($data['succeeded'] ?? 0);
        $failures = (int)($data['failed'] ?? 0);
        if ($failures > 0) {
            error_log('[Smtp2GoProvider] SMTP2GO refused ' . $failures . ' recipient(s): '
                . json_encode($data['failures'] ?? array()));
        }
        return $succeeded > 0 && $failures === 0;
    }

    /**
     * The message body, sender, subject, headers and files — everything but
     * the recipients, which send() and sendBatch() fill in differently.
     */
    private function buildPayload(EmailMessage $message): array {
        $payload = array(
            'sender'  => EmailMessage::addressText((string)$message->getFrom(), $message->getFromName()),
            'subject' => (string)$message->getSubject(),
        );
        if ($message->getHtmlBody()) {
            $payload['html_body'] = $message->getHtmlBody();
        }
        if ($message->getTextBody()) {
            $payload['text_body'] = $message->getTextBody();
        }

        // Reply-To, the pinned Message-Id and anything a threaded reply set
        // all travel as custom headers — SMTP2GO has no dedicated field for
        // them, and dropping them would break mail threading.
        $headers = array();
        if ($message->getReplyTo()) {
            $headers[] = array('header' => 'Reply-To', 'value' => (string)$message->getReplyTo());
        }
        if ($message->getMessageId()) {
            $headers[] = array('header' => 'Message-Id', 'value' => (string)$message->getMessageId());
        }
        foreach ($message->getHeaders() as $name => $value) {
            $headers[] = array('header' => (string)$name, 'value' => (string)$value);
        }
        if (!empty($headers)) {
            $payload['custom_headers'] = $headers;
        }

        $attachments = array();
        $inlines = array();
        foreach ($message->getAttachments() as $attachment) {
            $type = (string)($attachment['type'] ?? 'application/octet-stream');
            // A file that yields no bytes throws: the send fails rather than
            // going out without it.
            $content = EmailMessage::attachmentContent($attachment);
            $blob = $content['bytes'];
            $name = $content['name'];
            if (!empty($attachment['cid'])) {
                // SMTP2GO references an inline part by its filename, so the
                // on-wire filename IS the cid the body points at (cid:<cid>).
                $inlines[] = array('filename' => (string)$attachment['cid'],
                    'fileblob' => base64_encode($blob), 'mimetype' => $type);
            } else {
                $attachments[] = array('filename' => $name,
                    'fileblob' => base64_encode($blob), 'mimetype' => $type);
            }
        }
        if (!empty($attachments)) { $payload['attachments'] = $attachments; }
        if (!empty($inlines)) { $payload['inlines'] = $inlines; }

        return $payload;
    }

    /** EmailMessage recipient arrays as SMTP2GO's "Name <email>" strings. */
    private static function formatAddresses(array $list): array {
        $out = array();
        foreach ($list as $entry) {
            if (empty($entry['email'])) { continue; }
            $out[] = EmailMessage::addressText((string)$entry['email'], $entry['name'] ?? null);
        }
        return $out;
    }

    // ── SendingDomainRegistrar ──────────────────────────────────────────

    /**
     * Add $domain as a sender domain. Idempotent: a domain already on the
     * account is reported ok without being re-added, because /domain/add on an
     * existing domain is an error and a re-registration failure would read to
     * the operator as though setup had gone wrong.
     */
    public static function createSendingDomain(string $domain): array {
        $domain = self::normalizeDomain($domain);
        if ($domain === '') {
            return array('status' => 'error', 'error' => 'No sending domain to register.');
        }

        $state = self::getSendingDomainState($domain);
        if ($state === 'active' || $state === 'unverified') {
            return array('status' => 'ok');
        }
        if ($state === '') {
            return array('status' => 'unreachable', 'error' => self::getSendingDomainError($domain) ?: 'SMTP2GO did not answer.');
        }

        try {
            $data = self::post('domain/add', array('domain' => $domain));
        } catch (Throwable $e) {
            error_log('[Smtp2GoProvider] createSendingDomain(' . $domain . ') failed: ' . $e->getMessage());
            return array('status' => 'error', 'error' => self::explainFailure($e));
        }
        self::forget($domain);
        // The add response already carries the domain's records, so a caller
        // that asks for them next reads a fresh answer rather than a cached
        // "not registered" from the check above.
        if (self::entryFor($data, $domain) !== null) {
            self::$domain_entry[$domain] = self::entryFor($data, $domain);
            self::$domain_state[$domain] = self::stateOf(self::$domain_entry[$domain]);
        }
        return array('status' => 'ok');
    }

    /**
     * Ask SMTP2GO to check the domain's DNS now and report the fresh state.
     * Without this a just-published record waits for the periodic check.
     */
    public static function verifySendingDomain(string $domain): string {
        $domain = self::normalizeDomain($domain);
        if ($domain === '') { return ''; }
        try {
            $data = self::post('domain/verify', array('domain' => $domain));
        } catch (Throwable $e) {
            if (!self::isUnknownDomainAnswer($e)) {
                error_log('[Smtp2GoProvider] verifySendingDomain(' . $domain . ') failed: ' . $e->getMessage());
            }
            self::forget($domain);
            return self::getSendingDomainState($domain);
        }
        $entry = self::entryFor($data, $domain);
        self::$domain_entry[$domain] = $entry;
        self::$domain_state[$domain] = self::stateOf($entry);
        return self::$domain_state[$domain];
    }

    /**
     * 'active' once SMTP2GO reports both the DKIM and the return-path record
     * resolving, 'unverified' while either is outstanding, 'not_registered'
     * when the account does not have the domain, and '' when the API did not
     * answer — which callers must render as unknown, never as a failure.
     */
    /**
     * The domain SMTP2GO signs a send from $from_domain as. It sends only from
     * a sender domain the account holds and signs as that domain, so a From
     * domain that is active there is the signing domain; anything else is not
     * known here.
     */
    public static function dkimSigningDomain(string $from_domain): ?string {
        $from_domain = self::normalizeDomain($from_domain);
        return ($from_domain !== '' && self::getSendingDomainState($from_domain) === 'active') ? $from_domain : null;
    }

    public static function getSendingDomainState(string $domain): string {
        $domain = self::normalizeDomain($domain);
        if ($domain === '') { return ''; }
        if (!array_key_exists($domain, self::$domain_state)) {
            $entry = null;
            $state = '';
            $error = '';
            if (trim((string)Globalvars::get_instance()->get_setting('smtp2go_api_key')) === '') {
                // Not a failure to log: nothing has been set up to ask.
                self::$domain_entry[$domain] = null;
                self::$domain_state[$domain] = '';
                self::$domain_error[$domain] = 'No SMTP2GO API key is configured.';
                return '';
            }
            try {
                $entry = self::entryFor(self::post('domain/view', array('domain' => $domain)), $domain);
                $state = self::stateOf($entry);
            } catch (Throwable $e) {
                if (self::isUnknownDomainAnswer($e)) {
                    // The API answered; the account does not hold the domain.
                    $state = 'not_registered';
                } else {
                    error_log('[Smtp2GoProvider] getSendingDomainState(' . $domain . ') failed: ' . $e->getMessage());
                    $error = self::explainFailure($e);
                }
            }
            self::$domain_entry[$domain] = $entry;
            self::$domain_state[$domain] = $state;
            self::$domain_error[$domain] = $error;
        }
        return self::$domain_state[$domain];
    }

    /**
     * Why getSendingDomainState($domain) answered '' — one sentence an
     * operator can act on — or '' when the last lookup succeeded. Runs the
     * lookup if nothing has asked yet this request.
     */
    public static function getSendingDomainError(string $domain): string {
        $domain = self::normalizeDomain($domain);
        if ($domain === '') { return ''; }
        self::getSendingDomainState($domain);
        return self::$domain_error[$domain] ?? '';
    }

    /**
     * SMTP2GO's answer for a domain the account does not hold. Filtering
     * domain/view (and domain/verify) by a domain that is not in the account
     * is not an empty list there but a 400 reading "An error occurred fetching
     * the sender domain X or it doesn't exist". That is an answer, not an
     * outage: reading it as '' made a fresh domain look unreachable, so it was
     * never registered — the install skipped domain/add and the wizard never
     * offered the Register button.
     */
    public static function isUnknownDomainAnswer(Throwable $e): bool {
        return (int)$e->getCode() === 400
            && preg_match('/doesn\'?t exist|does not exist|not found/i', $e->getMessage()) === 1;
    }

    /**
     * A failed API call in the operator's terms. The one failure worth its
     * own sentence is a real key that is too narrow: SMTP2GO answers 403 to a
     * key issued without the Sender Domains permission, and sending still
     * works with such a key, so nothing else on the site says what is wrong.
     */
    private static function explainFailure(Throwable $e): string {
        $message = $e->getMessage();
        if ((int)$e->getCode() === 403 || stripos($message, 'permission') !== false || stripos($message, 'forbidden') !== false) {
            return 'This API key is not allowed to manage sender domains. In SMTP2GO, under Sending and then API Keys, '
                . 'give it the Sender Domains permission, then press Refresh.';
        }
        if ((int)$e->getCode() === 401 || stripos($message, 'unauthor') !== false) {
            return 'SMTP2GO rejected the API key. Check it was copied whole and is not disabled.';
        }
        return 'SMTP2GO did not answer: ' . $message;
    }

    // ── DkimRecordSource ────────────────────────────────────────────────

    /**
     * The records $domain must publish, read from SMTP2GO's own answer. All
     * three are CNAMEs and all are required for the domain to verify, so all
     * three are reported — a caller that published only the one with
     * _domainkey in its name would wait forever for a domain that never
     * verifies.
     */
    public static function getDkimStatus(string $domain): array {
        $domain = self::normalizeDomain($domain);
        $state = self::getSendingDomainState($domain);
        if ($state === '') {
            return array('status' => 'unreachable', 'records' => array());
        }
        if ($state === 'not_registered') {
            return array('status' => 'not_registered', 'records' => array());
        }
        return array('status' => 'ok',
            'records' => self::recordsOf(self::$domain_entry[$domain] ?? null));
    }

    // ── Reading SMTP2GO's domain answers ────────────────────────────────
    //
    // /domain/add, /domain/view and /domain/verify all answer in one shape,
    // and these three readers are the only place that shape is known. The
    // hosted-provisioning client (Smtp2GoClient) reads its own responses
    // through them, so the platform describes an SMTP2GO domain exactly once.

    /**
     * The entry for $domain in a domain response's data, or null when it is
     * not there. $data is the response's `data` object. An empty $domain takes
     * the first entry, which is what a single-domain answer holds.
     *
     * @return array{domain:array,trackers:array}|null
     */
    public static function entryFor(array $data, string $domain = ''): ?array {
        $domain = self::normalizeDomain($domain);
        $domains = $data['domains'] ?? null;
        if (!is_array($domains)) {
            return null;
        }
        // A single-entry answer is sometimes the object rather than a list.
        if (isset($domains['domain'])) {
            $domains = array($domains);
        }
        foreach ($domains as $entry) {
            if (!is_array($entry)) { continue; }
            $full = self::normalizeDomain((string)($entry['domain']['fulldomain'] ?? ''));
            if ($domain === '' || $full === $domain) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * The state a domain entry describes: 'active', 'unverified', or
     * 'not_registered' for a null entry (the account does not have it).
     *
     * Tracking is not part of the verdict. A tracking CNAME is optional and
     * off by default, and gating verification on it would hold a perfectly
     * good sending domain at 'unverified' for ever.
     */
    public static function stateOf(?array $entry): string {
        if ($entry === null) {
            return 'not_registered';
        }
        $domain = is_array($entry['domain'] ?? null) ? $entry['domain'] : array();
        return (!empty($domain['dkim_verified']) && !empty($domain['rpath_verified']))
            ? 'active' : 'unverified';
    }

    /**
     * The DNS records a domain entry calls for, each as
     * [type, name, value, priority, purpose, note] — the union of what the
     * DkimRecordSource contract reads (type/name/value/purpose) and what
     * DnsRecordPlan takes (priority/note), so one reader serves both.
     *
     * Every record is a CNAME:
     *   {dkim_selector}._domainkey.{domain} → dkim.smtp2go.net    signs the mail
     *   {rpath_selector}.{domain}           → return.smtp2go.net  return path, and
     *                                                             what SPF is checked against
     *   {tracker fulldomain}                → track.smtp2go.net   only when tracking is on
     *
     * The target is the *_expected field: what the provider wants the CNAME to
     * point at. The *_value field beside it is what DNS answers today, empty
     * until the record is published (observed live 2026-10-26), so it never
     * names what to publish.
     *
     * A record missing either half is dropped rather than half-published: a
     * malformed record is worse than an absent one, because it looks done.
     */
    public static function recordsOf(?array $entry): array {
        if ($entry === null) {
            return array();
        }
        $domain = is_array($entry['domain'] ?? null) ? $entry['domain'] : array();
        $full = self::normalizeDomain((string)($domain['fulldomain'] ?? ''));
        $records = array();

        $selector = trim((string)($domain['dkim_selector'] ?? ''));
        $dkim = trim((string)($domain['dkim_expected'] ?? ''));
        if ($full !== '' && $selector !== '' && $dkim !== '') {
            $records[] = self::record('CNAME', $selector . '._domainkey.' . $full, $dkim, 'DKIM',
                'DKIM — lets SMTP2GO sign mail as ' . $full . '.');
        }

        $rpath_selector = trim((string)($domain['rpath_selector'] ?? ''));
        $rpath = trim((string)($domain['rpath_expected'] ?? ''));
        if ($full !== '' && $rpath_selector !== '' && $rpath !== '') {
            $records[] = self::record('CNAME', $rpath_selector . '.' . $full, $rpath, 'Return-Path',
                'Return path — where bounces go, and what SPF is checked against.');
        }

        foreach (self::asList($entry['trackers'] ?? array()) as $tracker) {
            if (!is_array($tracker) || empty($tracker['enabled'])) { continue; }
            $host = self::normalizeDomain((string)($tracker['fulldomain'] ?? ''));
            $target = trim((string)($tracker['cname_expected'] ?? ''));
            if ($host !== '' && $target !== '') {
                $records[] = self::record('CNAME', $host, $target, 'Link tracking',
                    'Link tracking — rewrites clicked links through ' . $host . '.');
            }
        }

        return $records;
    }

    /** One record in the shape both consumers read. */
    private static function record(string $type, string $name, string $value,
            string $purpose, string $note): array {
        return array(
            'type'     => $type,
            'name'     => rtrim($name, '.'),
            'value'    => $value,
            'priority' => null,
            'purpose'  => $purpose,
            'note'     => $note,
        );
    }

    // ── Transport ───────────────────────────────────────────────────────

    /**
     * One API call, returning the envelope's `data`. The key travels in a
     * header rather than in the body, so it never lands in a log that records
     * payloads. A non-2xx, or a `data.error`, throws with SMTP2GO's own words.
     */
    private static function post(string $path, array $body): array {
        $key = trim((string)Globalvars::get_instance()->get_setting('smtp2go_api_key'));
        if ($key === '') {
            throw new RuntimeException('No SMTP2GO API key is configured.');
        }
        try {
            $resp = ProviderHttp::request('POST', self::API_BASE . $path, array(
                'headers' => array('X-Smtp2go-Api-Key' => $key),
                'json'    => $body,
            ));
        } catch (ProviderHttpException $e) {
            throw new RuntimeException('SMTP2GO ' . $path . ' failed (0): ' . $e->getMessage(), 0);
        }
        $decoded = $resp->json();
        if (!$resp->ok()) {
            throw new RuntimeException('SMTP2GO ' . $path . ' failed (' . $resp->status . '): '
                . self::extractError($decoded, 'HTTP ' . $resp->status), $resp->status);
        }
        $data = (is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']))
            ? $decoded['data'] : (is_array($decoded) ? $decoded : array());
        if (!empty($data['error'])) {
            throw new RuntimeException('SMTP2GO ' . $path . ': ' . (string)$data['error']);
        }
        return $data;
    }

    /** SMTP2GO's own words for a failed request, or $fallback. */
    private static function extractError(?array $decoded, string $fallback): string {
        foreach (array(array('data', 'error'), array('error')) as $path) {
            $node = $decoded;
            foreach ($path as $key) {
                if (!is_array($node) || !isset($node[$key])) { $node = null; break; }
                $node = $node[$key];
            }
            if (is_string($node) && $node !== '') {
                return $node;
            }
        }
        return $fallback;
    }

    /** A value as a plain list, so a scalar or an object never fans out wrongly. */
    private static function asList($value): array {
        return is_array($value) ? array_values($value) : array();
    }

    private static function normalizeDomain(string $domain): string {
        return strtolower(rtrim(trim($domain), '.'));
    }

    /** Drop a domain's cached answer, so the next read asks SMTP2GO again. */
    private static function forget(string $domain): void {
        unset(self::$domain_state[$domain], self::$domain_entry[$domain]);
    }

    // ── RefusedAddressSource ────────────────────────────────────────────

    /** Its suppressions. Both dates are sent: left out, they cover the last weeks only. */
    public static function refusedAddresses(int $since): iterable {
        $body = array('start_date' => '2000-01-01T00:00:00Z', 'end_date' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400));
        do {
            try {
                $data = self::post('suppression/view', $body);
            } catch (RuntimeException $e) {
                throw new RefusedListException(stripos($e->getMessage(), 'permission') !== false
                    ? 'This SMTP2GO key may not read which addresses bounce. In SMTP2GO under Sending, then API Keys, give it the Suppressions permission.'
                    : $e->getMessage(), 0, $e);
            }
            if (!is_array($data['results'] ?? null)) {
                throw new RefusedListException('SMTP2GO did not answer with a list of addresses.');
            }
            foreach ($data['results'] as $row) {
                yield array('address' => (string)($row['email_address'] ?? ''), 'reason' => RefusedAddress::reason_from((string)($row['reason'] ?? '')),
                    'time' => RefusedAddress::utc($row['timestamp'] ?? null), 'detail' => (string)($row['block_description'] ?? ''));
            }
            $next = $data['continue_token'] ?? null;
            if ($next && $next === ($body['continue_token'] ?? null)) {
                throw new RefusedListException('SMTP2GO gave the same page of refused addresses twice.');
            }
            $body['continue_token'] = $next;
        } while ($body['continue_token']);
    }

    public static function refusedListIsWhole(): bool {
        return true;
    }

    /** It answers for each reason asked about; those the address was not listed for read 'removed: false'. */
    public static function allowAddress(string $address): bool {
        $data = self::post('suppression/remove', array('email_address' => $address, 'reasons' => array('bounce', 'spam', 'unsubscribe', 'manual')));
        return in_array(true, array_column(self::asList($data['suppressions'] ?? null), 'removed'), true);
    }
}
