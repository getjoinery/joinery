<?php
/**
 * SesProvider - Amazon SES (Simple Email Service) email service provider
 *
 * Talks to the SESv2 REST JSON API directly (https://email.{region}.amazonaws.com),
 * through ProviderHttp, each attempt signed by AwsSigV4.
 * Batch sending is per-recipient since SES has no native non-templated bulk API.
 * Also implements ApiSubmissionRelay via SESv2 SendEmail with Content.Raw so
 * inbound forwarding and the hidden-origin compose path can relay raw MIME
 * through the same AWS credential — over an HTTP API, so the submitting box's
 * IP never enters the delivered Received: chain.
 *
 * Implements DkimRecordSource: GetEmailIdentity reports the Easy DKIM CNAME
 * tokens a sending domain must publish, which drives the mailbox Setup tab's
 * DKIM row. (SES selects the verified identity — and its DKIM keys — from the
 * message's From domain automatically, so raw relays need no path selection.)
 *
 * CREDENTIALS ARE TYPED-IN KEYS ONLY. Both ses_access_key_id and
 * ses_secret_access_key must be set; blank keys mean SES is not configured.
 *
 * @version 1.14 - relayRawMessage() says between destinations that the run is at work
 * @version 1.13 - inbound: a notification's certificate is fetched from Amazon's SNS address of an AWS region and nowhere
 *                else: a bucket's address (sns.s3.amazonaws.com) has the same ending
 * @version 1.12 - RefusedAddressSource: the addresses it will not deliver to, and trying one again
 * @version 1.11 - a recipient's display name is quoted as the sender's is (EmailMessage::addressText()), so a comma in
 *   it no longer has the whole send refused
 * @version 1.10 - inbound: a message goes to every recipient Amazon took it for, not the first one only; the To line's
 *   addresses stand in only where this site hosts their domain
 * @version 1.9 - the two SNS fetches use curl, so web PHP can run with allow_url_fopen off
 * @version 1.8 - inbound: a notification is accepted only from the operator's own SNS topic
 *   (ses_inbound_topic_arn), and only that topic's subscription is confirmed; an Amazon signature alone
 *   proves nothing about whose topic sent it
 * @version 1.7 - Simple Body is always a JSON object, {} when there is neither HTML nor text (review B20);
 *   a send counts only when the answer parses with a MessageId; a From display name is quoted per RFC
 *   5322, so a comma in it no longer splits the address
 * @version 1.6 - SESv2 over ProviderHttp + AwsSigV4, no AWS SDK (specs/email_provider_sdk_removal.md WP5):
 *   typed-in keys only (hasCredentials() gone, both keys required); the region is checked before it
 *   becomes a host name; Raw.Data is sent base64; error codes read from x-amzn-ErrorType or __type, and
 *   both credential naming sets read as Credentials Rejected (B8); a DKIM identity path is URL-encoded
 * @version 1.5
 */

require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/InboundEmailProvider.php'));

class SesProvider implements EmailServiceProvider, InboundEmailProvider, ApiSubmissionRelay, DkimRecordSource, RefusedAddressSource {

    /** Error codes that mean the key pair itself was refused, in both AWS naming sets. */
    const CREDENTIAL_ERRORS = ['UnrecognizedClientException', 'InvalidSignatureException',
        'InvalidClientTokenId', 'SignatureDoesNotMatch'];

    /** @var callable|null a test process's clock, returning unix seconds */
    private static $test_clock = null;

    /** @var callable|null a test process's stand-in for fetching the SNS signing certificate */
    private static $test_cert_fetcher = null;

    /** The shape of an SNS topic's ARN, in any AWS partition. */
    const TOPIC_ARN_PATTERN = '/^arn:aws[a-z-]*:sns:[a-z0-9-]+:[0-9]{12}:[A-Za-z0-9_.-]{1,256}$/';

    public static function getKey(): string {
        return 'ses';
    }

    public static function getLabel(): string {
        return 'Amazon SES';
    }

    public static function getSpfMechanism(string $domain): string
    {
        return 'include:amazonses.com';
    }

    public static function validateConfiguration(): array {
        $settings = Globalvars::get_instance();
        $errors = [];

        $access_key = $settings->get_setting('ses_access_key_id');
        $secret_key = $settings->get_setting('ses_secret_access_key');

        if (empty($access_key) && empty($secret_key)) {
            $errors[] = 'SES needs an access key ID and a secret access key';
        } elseif (empty($secret_key)) {
            $errors[] = 'SES access key ID set but secret access key missing';
        } elseif (empty($access_key)) {
            $errors[] = 'SES secret access key set but access key ID missing';
        }
        $region = (string)$settings->get_setting('ses_region');
        if ($region === '') {
            $errors[] = 'SES region not configured';
        } else {
            $region_error = self::regionError($region);
            if ($region_error !== null) {
                $errors[] = $region_error;
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Why a region cannot be used, or null when it can. Checked before the
     * region goes into a host name. China and the isolated regions use other
     * host names than amazonaws.com and are refused by name; everything else
     * must look like a region (GovCloud's us-gov-west-1 does, and so will a
     * prefix AWS adds later).
     */
    public static function regionError(string $region): ?string {
        if (str_starts_with($region, 'cn-') || strpos($region, '-iso') !== false) {
            return 'SES region ' . $region . ' is not supported: China and isolated AWS regions use other host names.';
        }
        if (!preg_match('/^[a-z]{2}(-[a-z]+)+-\d+$/', $region)) {
            return 'SES region "' . $region . '" is not an AWS region name (for example us-east-1).';
        }
        return null;
    }

    /**
     * Live API validation: GetAccount returns sending enablement and quota.
     */
    public static function validateApiConnection(): array {
        $settings = Globalvars::get_instance();
        $region = $settings->get_setting('ses_region') ?: 'us-east-1';
        $configured_domain = $settings->get_setting('ses_verified_domain');
        $details = ['Region' => $region];

        try {
            $resp = self::call('GET', '/v2/email/account');
        } catch (ProviderHttpException $e) {
            return [
                'success' => false,
                'label' => 'Endpoint Unreachable',
                'details' => $details,
                'error' => 'Region not reachable — check ses_region. (' . $e->getMessage() . ')',
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'label' => 'API Connection Failed',
                'details' => $details,
                'error' => $e->getMessage(),
            ];
        }

        if (!$resp->ok()) {
            list($code, $message) = self::errorOf($resp);
            if (in_array($code, self::CREDENTIAL_ERRORS, true)) {
                $error = 'Invalid AWS credentials. Check Access Key ID and Secret Access Key.';
                $label = 'Credentials Rejected';
            } elseif (str_starts_with($code, 'AccessDenied')) {
                $error = 'IAM permissions insufficient — need ses:GetAccount and ses:SendEmail.';
                $label = 'Access Denied';
            } else {
                $error = 'SES answered ' . $resp->status . ': ' . ($message !== '' ? $message : ($code !== '' ? $code : 'no message'));
                $label = 'API Connection Failed';
            }
            return [
                'success' => false,
                'label' => $label,
                'details' => $details,
                'error' => $error,
            ];
        }

        $result = $resp->json() ?? [];
        $details['Production Access'] = !empty($result['ProductionAccessEnabled']) ? 'Yes' : 'No (Sandbox)';
        $details['Sending Enabled'] = !empty($result['SendingEnabled']) ? 'Yes' : 'No';

        $quota = $result['SendQuota'] ?? null;
        if (is_array($quota)) {
            if (isset($quota['Max24HourSend'], $quota['SentLast24Hours'])) {
                $details['24h Quota'] = intval($quota['SentLast24Hours']) . ' / ' . intval($quota['Max24HourSend']);
            }
            if (isset($quota['MaxSendRate'])) {
                $details['Max Send Rate'] = $quota['MaxSendRate'] . '/sec';
            }
        }

        if (!empty($configured_domain)) {
            $details['Verified Domain'] = $configured_domain;
        }

        return [
            'success' => true,
            'label' => 'API Connection Valid',
            'details' => $details,
            'error' => null,
        ];
    }

    public function send(EmailMessage $message): bool {
        $settings = Globalvars::get_instance();

        try {
            $params = $this->buildSendParams($message, $settings);
            $params['Destination'] = $this->buildDestination(
                $message->getRecipients(),
                $message->getCc(),
                $message->getBcc()
            );
            $error = self::sendEmail($params);
        } catch (\Exception $e) {
            $error = $e->getMessage();
        }
        if ($error !== null) {
            error_log('[SesProvider] Send failed: ' . $error);
            return false;
        }
        return true;
    }

    public function sendBatch(EmailMessage $message, array $recipients): array {
        $settings = Globalvars::get_instance();
        $failed = [];

        try {
            $base_params = $this->buildSendParams($message, $settings);
        } catch (\Exception $e) {
            error_log('[SesProvider] Batch setup failed: ' . $e->getMessage());
            return ['success' => false, 'failed_recipients' => array_values($recipients)];
        }

        foreach ($recipients as $email) {
            $params = $base_params;
            $params['Destination'] = ['ToAddresses' => [$email]];
            try {
                $error = self::sendEmail($params);
            } catch (\Exception $e) {
                $error = $e->getMessage();
            }
            if ($error !== null) {
                error_log('[SesProvider] Batch send failed for ' . $email . ': ' . $error);
                $failed[] = $email;
            }
        }

        return [
            'success' => empty($failed),
            'failed_recipients' => $failed,
        ];
    }

    /**
     * Build the SES SendEmail params shared between send() and sendBatch().
     * Caller fills in 'Destination'.
     */
    private function buildSendParams(EmailMessage $message, Globalvars $settings): array {
        // The Simple content shape cannot carry attachments or custom headers
        // (In-Reply-To/References/Message-Id). When the message needs them, send
        // raw MIME instead — built by the same SmtpMailer mapping every other
        // structured send uses, so attachments (incl. attachData bytes) and
        // threading headers ride along.
        if (!empty($message->getAttachments()) || !empty($message->getHeaders()) || $message->getMessageId()) {
            return $this->buildRawSendParams($message, $settings);
        }

        $from = EmailMessage::addressText((string)$message->getFrom(), (string)$message->getFromName());

        $body = [];
        if ($message->getHtmlBody()) {
            $body['Html'] = ['Data' => $message->getHtmlBody(), 'Charset' => 'UTF-8'];
        }
        if ($message->getTextBody()) {
            $body['Text'] = ['Data' => $message->getTextBody(), 'Charset' => 'UTF-8'];
        }

        $params = [
            'FromEmailAddress' => $from,
            'Content' => [
                'Simple' => [
                    'Subject' => ['Data' => $message->getSubject(), 'Charset' => 'UTF-8'],
                    // An object always: with neither part, [] would encode as a list.
                    'Body' => (object)$body,
                ],
            ],
        ];

        if ($replyTo = $message->getReplyTo()) {
            $params['ReplyToAddresses'] = [$replyTo];
        }

        $config_set = $settings->get_setting('ses_configuration_set');
        if (!empty($config_set)) {
            $params['ConfigurationSetName'] = $config_set;
        }

        return $params;
    }

    /**
     * Build SES params with raw MIME (Content.Raw) for messages that carry
     * attachments or custom headers. The MIME is assembled by SmtpMailer's
     * EmailMessage->PHPMailer mapping — the one place that mapping lives — then
     * handed to SES. FromEmailAddress is omitted so SES uses the MIME From header
     * (matching relayRawMessage()); the caller still fills Destination.
     * Raw.Data is a blob, which the JSON API carries base64-encoded.
     */
    private function buildRawSendParams(EmailMessage $message, Globalvars $settings): array {
        require_once(PathHelper::getIncludePath('includes/SmtpMailer.php'));

        $mailer = new SmtpMailer();
        $mailer->applyMessage($message);
        $mailer->preSend();
        $raw = $mailer->getSentMIMEMessage();

        $params = [
            'Content' => ['Raw' => ['Data' => base64_encode($raw)]],
        ];

        $config_set = $settings->get_setting('ses_configuration_set');
        if (!empty($config_set)) {
            $params['ConfigurationSetName'] = $config_set;
        }

        return $params;
    }

    /**
     * Convert EmailMessage recipient arrays into SES Destination shape.
     */
    private function buildDestination(array $recipients, array $cc, array $bcc): array {
        $destination = [];
        foreach (['ToAddresses' => $recipients, 'CcAddresses' => $cc, 'BccAddresses' => $bcc] as $field => $list) {
            if (!empty($list)) {
                $destination[$field] = array_map(
                    fn($r) => EmailMessage::addressText((string)$r['email'], $r['name'] ?? null), $list);
            }
        }

        return $destination;
    }

    // ── Transport ───────────────────────────────────────────────────────

    /**
     * POST /v2/email/outbound-emails. Null when SES accepted the message,
     * otherwise why not (SES's code and message).
     */
    private static function sendEmail(array $params): ?string {
        $resp = self::call('POST', '/v2/email/outbound-emails', $params);
        if ($resp->ok()) {
            $id = ($resp->json() ?? [])['MessageId'] ?? null;
            return (is_string($id) && $id !== '') ? null : 'SES answered ' . $resp->status . ' without a MessageId';
        }
        list($code, $message) = self::errorOf($resp);
        return 'SES answered ' . $resp->status . ($code !== '' ? ' ' . $code : '')
            . ($message !== '' ? ': ' . $message : '');
    }

    /**
     * One signed SESv2 request. $path is the path as sent (already encoded).
     * Retried twice on a 429, a pre-send failure, a 5xx (the AWS SDK's default
     * retried these, and SES sends keep that) and a Throttling* code.
     *
     * @throws RuntimeException when the keys are missing
     * @throws InvalidArgumentException when the region is unusable
     * @throws ProviderHttpException when no response came back
     */
    private static function call(string $method, string $path, ?array $json = null, array $query = []): ProviderHttpResponse {
        $settings = Globalvars::get_instance();
        $access_key = (string)$settings->get_setting('ses_access_key_id');
        $secret_key = (string)$settings->get_setting('ses_secret_access_key');
        if ($access_key === '' || $secret_key === '') {
            throw new RuntimeException('SES needs an access key ID and a secret access key.');
        }
        $region = (string)($settings->get_setting('ses_region') ?: 'us-east-1');
        $region_error = self::regionError($region);
        if ($region_error !== null) {
            throw new InvalidArgumentException($region_error);
        }
        $host = 'email.' . $region . '.amazonaws.com';

        $options = [
            'retries'   => 2,
            'retry_5xx' => true,
            'retry_if'  => function (ProviderHttpResponse $resp) {
                return str_starts_with(self::errorOf($resp)[0], 'Throttling');
            },
            'sign' => function (array $headers, string $body) use ($method, $host, $path, $query, $region, $access_key, $secret_key) {
                $signed = [];
                foreach ($headers as $name => $value) {
                    if (strcasecmp((string)$name, 'content-type') === 0) {
                        $signed['content-type'] = $value;
                    }
                }
                return AwsSigV4::signHeaders([
                    'method' => $method, 'host' => $host, 'path' => $path, 'query' => $query,
                    'headers' => $signed, 'payload_hash' => hash('sha256', $body),
                    'service' => 'ses', 'region' => $region,
                    'access_key' => $access_key, 'secret_key' => $secret_key,
                    'time' => self::now(), 'double_encode_path' => true,
                ]);
            },
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }
        return ProviderHttp::request($method, 'https://' . $host . $path . ($query ? '?' . ProviderHttp::buildQuery($query) : ''), $options);
    }

    /**
     * [code, message] of an SES error answer. The code comes from the
     * x-amzn-ErrorType header or the body's __type, trimmed at any ':' (and
     * any namespace before a '#'); the message from message or Message.
     */
    private static function errorOf(ProviderHttpResponse $resp): array {
        $body = $resp->json() ?? [];
        $code = (string)($resp->header('x-amzn-ErrorType') ?? '');
        if ($code === '') {
            $code = (string)($body['__type'] ?? '');
        }
        $code = explode(':', $code, 2)[0];
        if (($hash = strrpos($code, '#')) !== false) {
            $code = substr($code, $hash + 1);
        }
        $message = (string)($body['message'] ?? $body['Message'] ?? '');
        return [trim($code), $message];
    }

    private static function now(): int {
        return self::$test_clock !== null ? (int)(self::$test_clock)() : time();
    }

    /**
     * Sign with $clock (fn(): int) instead of time(), for the rest of this
     * process; null restores the real clock.
     *
     * @throws LogicException outside the CLI
     */
    public static function useTestClock(?callable $clock): void {
        if (php_sapi_name() !== 'cli') {
            throw new LogicException('SesProvider::useTestClock is for test processes only.');
        }
        self::$test_clock = $clock;
    }

    /**
     * Answer the SNS signing-certificate fetch with $fetcher (fn(string $url):
     * string|false) instead of the network, for the rest of this process; null
     * restores the real fetch.
     *
     * @throws LogicException outside the CLI
     */
    public static function useTestCertFetcher(?callable $fetcher): void {
        if (php_sapi_name() !== 'cli') {
            throw new LogicException('SesProvider::useTestCertFetcher is for test processes only.');
        }
        self::$test_cert_fetcher = $fetcher;
    }

    // ── DkimRecordSource ────────────────────────────────────────────────

    /**
     * The Easy DKIM CNAME records SES requires for a sending domain identity.
     * A domain verified with BYODKIM has no tokens — that returns 'ok' with no
     * records, meaning nothing is left to publish. NotFoundException means the
     * domain is not an identity in this account/region.
     */
    public static function getDkimStatus(string $domain): array {
        try {
            $resp = self::call('GET', '/v2/email/identities/' . rawurlencode($domain));
        } catch (\Throwable $e) {
            error_log('[SesProvider] getDkimStatus(' . $domain . ') failed: ' . $e->getMessage());
            return ['status' => 'unreachable', 'records' => []];
        }
        if (!$resp->ok()) {
            list($code, $message) = self::errorOf($resp);
            if ($code === 'NotFoundException') {
                return ['status' => 'not_registered', 'records' => []];
            }
            error_log('[SesProvider] getDkimStatus(' . $domain . ') failed: SES answered '
                . $resp->status . ' ' . $code . ($message !== '' ? ': ' . $message : ''));
            return ['status' => 'unreachable', 'records' => []];
        }

        $identity = $resp->json() ?? [];
        $records = [];
        foreach (($identity['DkimAttributes']['Tokens'] ?? []) as $token) {
            $records[] = [
                'type'  => 'CNAME',
                'name'  => $token . '._domainkey.' . $domain,
                'value' => $token . '.dkim.amazonses.com',
            ];
        }
        return ['status' => 'ok', 'records' => $records];
    }

    // ── RawMessageRelay ─────────────────────────────────────────────────

    /**
     * Relay raw MIME via SESv2 SendEmail with Content.Raw.Data, reusing the
     * same AWS credential the send() path uses. FromEmailAddress is omitted so
     * SES uses the From header already in the raw message (the router rewrote
     * it to the verified address). SES owns bounce handling and uses its own
     * verified MAIL FROM domain, so the SRS envelope sender is not honored on
     * this path — that is the documented per-path behavior. Each destination
     * is sent separately for a per-destination result, matching forwardEmail().
     */
    public function relayRawMessage(string $raw_mime, string $envelope_sender, array $destinations): array {
        $settings = Globalvars::get_instance();
        $results = [];
        $config_set = $settings->get_setting('ses_configuration_set');

        foreach ($destinations as $destination) {
            HangingTaskRun::atWork();
            $params = [
                'Content' => ['Raw' => ['Data' => base64_encode($raw_mime)]],
                'Destination' => ['ToAddresses' => [$destination]],
            ];
            if (!empty($config_set)) {
                $params['ConfigurationSetName'] = $config_set;
            }

            try {
                $error = self::sendEmail($params);
            } catch (\Exception $e) {
                $error = $e->getMessage();
            }
            if ($error !== null) {
                error_log('[SesProvider] relayRawMessage failed to ' . $destination . ': ' . $error);
            }
            $results[$destination] = ($error === null);
        }

        return $results;
    }

    // ── InboundEmailProvider ────────────────────────────────────────────

    public static function getInboundSettingsFields(): array {
        // An SNS signature says Amazon sent the notification, and Amazon signs
        // every customer's topics with one certificate per region. Which topic
        // it came from is what makes it this site's mail.
        return [
            [
                'key' => 'ses_inbound_topic_arn',
                'label' => 'SNS topic ARN',
                'type' => 'text',
                'helptext' => 'The ARN of the SNS topic your SES receipt rule publishes to. Inbound is rejected while this is blank.',
            ],
        ];
    }

    /**
     * The SNS topic this site takes inbound mail from, or '' when none is set
     * or the value is not a topic ARN.
     */
    public static function inboundTopicArn(): string {
        $arn = trim((string)Globalvars::get_instance()->get_setting('ses_inbound_topic_arn'));
        return preg_match(self::TOPIC_ARN_PATTERN, $arn) ? $arn : '';
    }

    public static function isWebhook(): bool {
        return true;
    }

    public static function getSetupChecks(?string $domain = null): array {
        $settings = Globalvars::get_instance();
        $results = [];

        $how = 'Create an SES receipt rule that publishes to an SNS topic, save that topic\'s ARN as the '
            . 'SNS topic ARN setting, and subscribe the topic to the inbound webhook URL (?provider=ses). '
            . 'The first POST is a SubscriptionConfirmation, which is confirmed automatically for that topic.';
        if (self::inboundTopicArn() !== '') {
            $results[] = self::makeResult('ses.inbound_sns', '', 'plugin', 'SES inbound (SNS)', 'required', 'pass',
                'SES delivers inbound mail as SNS notifications; each POST must come from the configured topic '
                . 'and carry its AWS signature.', $how);
        } else {
            $raw = trim((string)$settings->get_setting('ses_inbound_topic_arn'));
            $results[] = self::makeResult('ses.inbound_sns', '', 'plugin', 'SES inbound (SNS)', 'required', 'fail',
                $raw === ''
                    ? 'No SNS topic is set, so every inbound notification is rejected.'
                    : 'The SNS topic ARN setting is not a topic ARN, so every inbound notification is rejected.',
                $how,
                ['text' => 'Set the SNS topic ARN in the inbound provider settings: '
                    . 'arn:aws:sns:<region>:<account id>:<topic name>.']);
        }

        if ($domain) {
            $records = self::getDnsRecords($domain);
            foreach ($records as $rec) {
                $results[] = self::makeResult(
                    'ses.dns.' . strtolower($rec['type']),
                    $domain,
                    'domain',
                    'SES ' . $rec['type'] . ' record',
                    'recommended',
                    'unknown',
                    'Publish: ' . $rec['name'] . ' ' . $rec['type'] . ' ' . $rec['value'],
                    $rec['note'] ?? '',
                    ['text' => 'Publish this record at your DNS provider.',
                     'dns_record' => ['type' => $rec['type'], 'name' => $rec['name'], 'value' => $rec['value']]]
                );
            }
        }

        return $results;
    }

    public static function getDnsRecords(string $domain): array {
        $settings = Globalvars::get_instance();
        $region = $settings->get_setting('ses_region') ?: 'us-east-1';
        return [
            ['type' => 'MX', 'name' => $domain, 'value' => '10 inbound-smtp.' . $region . '.amazonaws.com',
             'note' => 'Routes inbound mail for ' . $domain . ' to SES in ' . $region . '. '
                . 'A matching verified domain identity and an active receipt rule set are also required.'],
        ];
    }

    /**
     * Handle an inbound SES message delivered over SNS.
     *
     * A notification is taken only from the topic named in ses_inbound_topic_arn.
     * Amazon signs every customer's topics with the same regional certificate,
     * so the signature says "Amazon sent this" and the topic says whose it is;
     * TopicArn is among the signed fields, so one that matches cannot have been
     * altered. The topic is compared first: a stranger's notification is turned
     * away without a certificate fetch.
     *
     * SES delivers inbound via SNS, not a multipart webhook — so the payload is
     * the JSON SNS envelope in $raw_body ($post is empty). The envelope is
     * authenticated by its cryptographic signature (verified against AWS's
     * published certificate); a SubscriptionConfirmation is auto-confirmed.
     *
     * The SES "Received" notification carries the verdicts under receipt.*Verdict
     * and the full raw message under 'content'. SES is the only webhook provider
     * that reports a real DMARC verdict.
     *
     * Verdict statuses map: PASS→pass, FAIL→fail, GRAY→none (no policy /
     * insufficient info), PROCESSING_FAILED→null (recorded 'none').
     */
    public function handleInbound(array $post, string $raw_body): ?array {
        if (trim($raw_body) === '') {
            error_log('[SesProvider] inbound rejected — empty SNS body');
            return null;
        }

        $message = json_decode($raw_body, true);
        if (!is_array($message)) {
            error_log('[SesProvider] inbound rejected — body is not a JSON SNS envelope');
            return null;
        }

        $expected_topic = self::inboundTopicArn();
        if ($expected_topic === '') {
            error_log('[SesProvider] inbound rejected — no SNS topic ARN is set (ses_inbound_topic_arn)');
            return null;
        }
        $topic = $message['TopicArn'] ?? null;
        if (!is_string($topic) || !hash_equals($expected_topic, $topic)) {
            error_log('[SesProvider] inbound rejected — notification is not from the configured SNS topic');
            return null;
        }

        if (!self::verifySnsSignature($message)) {
            error_log('[SesProvider] inbound rejected — SNS signature verification failed');
            return null;
        }

        $type = (string)($message['Type'] ?? '');

        // First-contact handshake: confirm the subscription by fetching the URL.
        if ($type === 'SubscriptionConfirmation') {
            $url = (string)($message['SubscribeURL'] ?? '');
            if ($url !== '' && self::isAwsSnsUrl($url)) {
                self::fetchNoRedirect($url);
                error_log('[SesProvider] confirmed SNS subscription');
            }
            // Nothing to route — the dispatcher will answer 406; SNS treats the
            // confirmation as complete via the URL fetch above.
            return null;
        }

        if ($type !== 'Notification') {
            error_log('[SesProvider] inbound ignored — unexpected SNS type: ' . $type);
            return null;
        }

        $ses = json_decode((string)($message['Message'] ?? ''), true);
        if (!is_array($ses)) {
            error_log('[SesProvider] inbound rejected — SNS Message is not JSON');
            return null;
        }

        $raw_mime = self::extractRawMime($ses);
        $recipients = self::extractRecipients($ses);

        if ($raw_mime === '' || !$recipients) {
            error_log('[SesProvider] inbound rejected — missing message content or recipient '
                . '(SNS-published content is required; S3-only delivery is not supported here)');
            return null;
        }

        $out = [
            'raw_mime' => $raw_mime,
            'recipient' => $recipients[0],
            'recipients' => $recipients,
            // The same on every retry of one notification.
            'delivery_id' => !empty($message['MessageId']) ? 'sns:' . $message['MessageId'] : '',
        ];

        $auth = self::extractAuth($ses);
        if ($auth !== null) {
            $out['auth'] = $auth;
        }

        $spam = self::extractSpam($ses);
        if ($spam !== null) {
            $out['spam'] = $spam;
        }

        return $out;
    }

    /**
     * SES's own content-spam signal (specs/inbound_email_content_spam_filtering.md):
     * receipt.spamVerdict.status — PASS → ham, FAIL → spam. SES reports no score, so
     * only the binary verdict is surfaced. Anything else (GRAY / PROCESSING_FAILED /
     * absent) yields no signal (null), so the router falls back to the auth rule.
     * Returns ['result'=>spam|ham, 'source'=>'ses'] or null.
     */
    private static function extractSpam(array $ses): ?array {
        $status = $ses['receipt']['spamVerdict']['status'] ?? null;
        if ($status === null) {
            return null;
        }
        switch (strtoupper(trim((string)$status))) {
            case 'PASS': return ['result' => 'ham',  'source' => 'ses'];
            case 'FAIL': return ['result' => 'spam', 'source' => 'ses'];
            default:     return null;
        }
    }

    /**
     * Verify an SNS message's cryptographic signature with OpenSSL — the SDK's
     * Aws\Sns\MessageValidator is not present in this build, and the algorithm
     * is self-contained: build the canonical string-to-sign from the documented
     * fields, fetch the signing certificate from Amazon's own SNS address
     * (isAwsSnsUrl(): the message names it, so that address is the whole of the
     * trust), and verify. SignatureVersion 1 = SHA1, 2 = SHA256.
     */
    private static function verifySnsSignature(array $msg): bool {
        $signature_b64 = (string)($msg['Signature'] ?? '');
        $cert_url      = (string)($msg['SigningCertURL'] ?? '');
        if ($signature_b64 === '' || $cert_url === '' || !self::isAwsSnsUrl($cert_url, true)) {
            return false;
        }

        $string_to_sign = self::buildSnsStringToSign($msg);
        if ($string_to_sign === null) {
            return false;
        }

        $cert = self::$test_cert_fetcher !== null
            ? (self::$test_cert_fetcher)($cert_url)
            : self::fetchNoRedirect($cert_url);
        if (!is_string($cert) || $cert === '') {
            error_log('[SesProvider] could not fetch SNS signing certificate');
            return false;
        }
        $pubkey = @openssl_pkey_get_public($cert);
        if ($pubkey === false) {
            return false;
        }

        $version = (string)($msg['SignatureVersion'] ?? '1');
        $algo = ($version === '2') ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

        $ok = openssl_verify($string_to_sign, base64_decode($signature_b64), $pubkey, $algo);
        return $ok === 1;
    }

    /**
     * Build the SNS canonical string-to-sign: each signed field as "key\nvalue\n"
     * in the documented order for the message Type. Returns null on an
     * unrecognized type.
     */
    private static function buildSnsStringToSign(array $msg): ?string {
        $type = (string)($msg['Type'] ?? '');
        if ($type === 'Notification') {
            $fields = ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'];
        } elseif ($type === 'SubscriptionConfirmation' || $type === 'UnsubscribeConfirmation') {
            $fields = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        } else {
            return null;
        }

        $out = '';
        foreach ($fields as $f) {
            // Subject is optional; skip it (and any absent field) entirely.
            if (!array_key_exists($f, $msg)) {
                continue;
            }
            $out .= $f . "\n" . $msg[$f] . "\n";
        }
        return $out;
    }

    /**
     * Whether $url is on Amazon's own SNS service: https://sns.<region>.amazonaws.com/,
     * or .com.cn for a region in China, with no port, user or password. The
     * middle has to be a region: anyone can own the name a bucket's address
     * starts with (sns.s3.amazonaws.com, sns.s3-us-west-2.amazonaws.com). A
     * signing certificate ($certificate) is a .pem file there.
     */
    private static function isAwsSnsUrl(string $url, bool $certificate = false): bool {
        $region = '[a-z]{2}(?:-[a-z]+)+-[0-9]+';
        if (preg_match('~^https://sns\.(?:(?!cn-)' . $region . '\.amazonaws\.com|cn-[a-z]+-[0-9]+\.amazonaws\.com\.cn)/([^\x00-\x20\x7f\\\\#]*)$~Di', $url, $m)
                && (!$certificate || preg_match('~^[^?]+\.pem$~D', $m[1]))) {
            return true;
        }
        $shown = (string)preg_replace(array('~[?#].*~s', '~[\x00-\x1f\x7f]+~'), array('', ' '), $url);
        error_log('[SesProvider] refused an address that is not Amazon\'s SNS service: '
            . LogRedactor::errorMessage(mb_strcut($shown, 0, 200, 'UTF-8')));
        return false;
    }

    /**
     * GET $url over https without following a redirect; the body, or false.
     * Both SNS fetches go to an address isAwsSnsUrl() took, and a redirect
     * would leave it. The certificate is fetched before the signature can be
     * checked; the confirmation after. curl, not a file function given an
     * address: web PHP runs with allow_url_fopen off.
     */
    private static function fetchNoRedirect(string $url)
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ($body === false || $status < 200 || $status >= 300) ? false : $body;
    }

    /**
     * The full raw message lives in the notification's 'content' field. SES
     * encodes it as UTF-8 (raw) by default, or Base64 if configured — detect
     * base64 by the absence of a header colon in the first chunk.
     */
    private static function extractRawMime(array $ses): string {
        $content = (string)($ses['content'] ?? '');
        if ($content === '') {
            return '';
        }
        $head = substr($content, 0, 200);
        if (strpos($head, ':') === false) {
            $decoded = base64_decode($content, true);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }
        return $content;
    }

    /**
     * Every envelope recipient. SES sends one notification for a message, however
     * many of the site's addresses it is for: receipt.recipients lists them.
     *
     * mail.destination stands in when that list is missing. It is read from the
     * message's own To line, so it also names people elsewhere: only addresses on
     * a domain this site hosts are kept.
     *
     * @return string[] lowercase, each once
     */
    private static function extractRecipients(array $ses): array {
        $recipients = self::addressList($ses['receipt']['recipients'] ?? null);
        if ($recipients) {
            return $recipients;
        }
        return array_values(array_filter(self::addressList($ses['mail']['destination'] ?? null), function ($address) {
            return class_exists('InboundEmailDomain') && InboundEmailDomain::isHostedEmailAddress($address);
        }));
    }

    /** The addresses in a list from a notification: lowercase, trimmed, each once. */
    private static function addressList($list): array {
        $out = [];
        foreach (is_array($list) ? $list : [] as $address) {
            $address = is_string($address) ? strtolower(trim($address)) : '';
            if ($address !== '' && !in_array($address, $out, true)) {
                $out[] = $address;
            }
        }
        return $out;
    }

    /**
     * Map receipt.{spf,dkim,dmarc}Verdict.status to the normalized verdict array.
     * Returns null when no receipt verdicts are present (router falls back to
     * 'unverified').
     */
    private static function extractAuth(array $ses): ?array {
        $receipt = $ses['receipt'] ?? null;
        if (!is_array($receipt)) {
            return null;
        }

        $map = function ($status) {
            switch (strtoupper(trim((string)$status))) {
                case 'PASS': return 'pass';
                case 'FAIL': return 'fail';
                case 'GRAY': return 'none';
                default:     return null; // PROCESSING_FAILED / unknown → recorded 'none'
            }
        };

        $spf   = isset($receipt['spfVerdict']['status'])   ? $map($receipt['spfVerdict']['status'])   : null;
        $dkim  = isset($receipt['dkimVerdict']['status'])  ? $map($receipt['dkimVerdict']['status'])  : null;
        $dmarc = isset($receipt['dmarcVerdict']['status']) ? $map($receipt['dmarcVerdict']['status']) : null;

        if (!isset($receipt['spfVerdict']) && !isset($receipt['dkimVerdict']) && !isset($receipt['dmarcVerdict'])) {
            return null;
        }

        return [
            'spf'    => $spf,
            'dkim'   => $dkim,
            'dmarc'  => $dmarc,
            'source' => 'ses',
        ];
    }

    private static function makeResult($id, $scope, $layer, $label, $severity, $status, $summary, $detail = '', $fix = null, $recheckable = true): array {
        return [
            'id' => $id, 'scope' => $scope, 'layer' => $layer, 'label' => $label,
            'severity' => $severity, 'status' => $status, 'summary' => $summary,
            'detail' => $detail, 'fix' => $fix, 'recheckable' => $recheckable,
        ];
    }

    // ── RefusedAddressSource ────────────────────────────────────────────

    /** The account-level suppression list of the configured region. */
    public static function refusedAddresses(int $since): iterable {
        $query = ['PageSize' => 1000];
        do {
            try {
                $resp = self::call('GET', '/v2/email/suppression/addresses', null, $query);
            } catch (ProviderHttpException $e) {
                throw new RefusedListException('Amazon SES could not be asked which addresses bounce: ' . $e->getMessage(), 0, $e);
            }
            $body = $resp->json();
            $rows = $body['SuppressedDestinationSummaries'] ?? ($body === [] ? [] : null);
            if (!$resp->ok() || !is_array($rows)) {
                [$code, $message] = self::errorOf($resp);
                throw new RefusedListException(str_starts_with($code, 'AccessDenied')
                    ? 'This Amazon SES key may not read which addresses bounce. Allow it ses:ListSuppressedDestinations (and ses:DeleteSuppressedDestination, to try one again) in IAM.'
                    : 'Amazon SES would not say which addresses bounce: ' . ($message !== '' ? $message : 'HTTP ' . $resp->status));
            }
            foreach ($rows as $row) {
                yield ['address' => (string)($row['EmailAddress'] ?? ''), 'reason' => RefusedAddress::reason_from((string)($row['Reason'] ?? '')),
                    'time' => RefusedAddress::utc($row['LastUpdateTime'] ?? null), 'detail' => ''];
            }
            $query['NextToken'] = (string)($body['NextToken'] ?? '');
        } while ($query['NextToken'] !== '');
    }

    public static function refusedListIsWhole(): bool {
        return true;
    }

    /** Amazon matches the address's capitals here, so one it lists otherwise is not found, and not taken off. */
    public static function allowAddress(string $address): bool {
        return self::call('DELETE', '/v2/email/suppression/addresses/' . rawurlencode($address))->ok();
    }
}
