<?php

require_once(__DIR__ . '/PathHelper.php');

require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/SmtpConfig.php'));

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/**
 * SmtpMailer - PHPMailer configured for SMTP from an SmtpConfig.
 *
 * One construction model: the constructor takes an optional SmtpConfig and
 * defaults to SmtpConfig::fromSettings(), so the historical no-arg
 * `new SmtpMailer()` keeps reading global smtp_* with password auth unchanged.
 * Pass a config to authenticate as a connected account (XOAUTH2 or app password)
 * or through the inbound-forwarding relay — the only thing that varies is the
 * SmtpConfig.
 *
 * applyMessage() is the single EmailMessage→PHPMailer mapping; every structured
 * SMTP send (global, connected-account, per-mailbox) is "new SmtpMailer($config),
 * applyMessage($m), send()".
 *
 * @version 2.8 - the server's refusal of a sign-in is kept (signInRefusal()): PHPMailer reports it as
 *   "SMTP connect() failed", the same as a server that is not there
 * @version 2.7 - a mail server named by a bare IPv6 address is connected to (IpAddress::inUrl())
 * @version 2.6 - this server's own address in numbers is spoken to in the clear, as the name localhost is
 * @version 2.5 - a server that does not answer is given up on after TIMEOUT seconds, not
 *   PHPMailer's 300: a send inside a page request held the page until the proxy gave up (B164)
 * @version 2.4 - the SMTP session keeps the server's reply to DATA, so a send can
 *   report its receipt (specs/mailbox_message_timeline.md A3)
 * @version 2.3 - UTF-8 charset; no X-Mailer fingerprint
 */

/**
 * PHPMailer's SMTP session, remembering the two replies that matter afterwards.
 * PHPMailer keeps only the LAST reply, and after a send that is QUIT's "221 Bye".
 * The server's answer to DATA — "250 2.0.0 Ok: queued as 4cXYZ" — is the
 * receipt, and PHPMailer reads it exactly once, in recordLastTransactionID();
 * its answer to a sign-in it refuses — "535 5.7.8 Username and Password not
 * accepted" — is gone once authenticate() returns. This hooks both moments and
 * keeps the lines.
 */
class SmtpReceiptSession extends SMTP {
    /** @var string|null the server's reply to DATA on the last message, verbatim */
    private $data_reply = null;

    /** @var string|null the server's reply that refused the last sign-in, verbatim */
    private $sign_in_refusal = null;

    public function authenticate($username, $password, $authtype = null, $OAuth = null) {
        $this->sign_in_refusal = null;
        $ok = parent::authenticate($username, $password, $authtype, $OAuth);
        // A code means the server answered; without one the sign-in was never asked for.
        if (!$ok && !empty($this->getError()['smtp_code'])) {
            $this->sign_in_refusal = trim((string)$this->getLastReply()) ?: null;
        }
        return $ok;
    }

    public function getSignInRefusal(): ?string {
        return $this->sign_in_refusal;
    }

    protected function recordLastTransactionID() {
        $this->data_reply = trim((string)$this->getLastReply()) ?: null;
        return parent::recordLastTransactionID();
    }

    public function getDataReply(): ?string {
        return $this->data_reply;
    }
}

class SmtpMailer extends PHPMailer {
    // Only encoding is truly universal
    const SMTP_ENCODING = 'quoted-printable';

    /**
     * Seconds to wait for the server to accept the connection or answer a
     * command. PHPMailer's own default is 300, and most sends happen inside a
     * page request (a password reset, a signup confirmation): with the server
     * unreachable that page hung for five minutes and ended as the proxy's 502.
     * A failed send is queued for retry, so giving up early loses nothing.
     */
    const TIMEOUT = 30;

    function __construct(?SmtpConfig $config = null) {
        $config = $config ?: SmtpConfig::fromSettings();

        // Configure SMTP
        $this->isSMTP();

        // Set encoding (only truly universal value)
        $this->Encoding = self::SMTP_ENCODING;

        $this->Timeout = self::TIMEOUT;

        // UTF-8, because the platform's text is UTF-8 everywhere else. PHPMailer
        // defaults to iso-8859-1 and does NOT transcode — it only labels — so the
        // default puts a UTF-8 curly quote, an accented name or an emoji on the
        // wire under a label that cannot describe it, and the recipient reads
        // mojibake. It also drags the same wrong label into the encoded-word
        // headers (Subject, display names).
        $this->CharSet = PHPMailer::CHARSET_UTF8;

        // No X-Mailer. PHPMailer stamps its own name and version when the field is
        // the empty default, which fingerprints ordinary person-to-person mail as
        // library output for every filter that reads it, and tells a recipient
        // nothing they wanted to know. A single space is how PHPMailer is asked to
        // omit the header entirely (it trims, then emits only a non-empty result).
        $this->XMailer = ' ';

        // PHPMailer takes an IPv6 address only in brackets.
        $this->Host = IpAddress::inUrl((string)$config->host);
        $this->Port = intval($config->port ?: 25);

        // Domain-specific settings (global path supplies these; the per-account
        // and forwarding paths leave them empty, which is correct).
        $this->Helo = $config->helo ?: '';
        $this->Hostname = $config->hostname ?: '';
        $this->Sender = $config->sender ?: '';

        // Encryption: an explicit value wins; null means auto-detect from port
        // (the historical SmtpMailer behavior).
        if ($config->encryption === null) {
            $this->SMTPSecure = self::encryptionForPort($this->Port);
        } else {
            $this->SMTPSecure = self::mapEncryption($config->encryption);
        }

        // Explicit 'none' means send in the clear — disable PHPMailer's opportunistic
        // auto-STARTTLS. Otherwise, when the server advertises STARTTLS with a
        // certificate this box will not trust (a private Postfix with a self-signed
        // cert), PHPMailer would upgrade and fail the handshake. The null
        // (auto-detect) path keeps opportunistic TLS.
        //
        // PHPMailer leaves a server named localhost out of that upgrade. The same
        // server by its loopback address is the same connection, and no
        // certificate is ever issued for that address.
        if ($config->encryption === 'none'
            || ($config->encryption === null && in_array(trim($this->Host), array('127.0.0.1', '::1', '[::1]'), true))) {
            $this->SMTPAutoTLS = false;
        }

        // Authentication
        switch ($config->authMode) {
            case SmtpConfig::AUTH_PASSWORD:
                $this->SMTPAuth = true;
                $this->Username = $config->username ?: '';
                $this->Password = $config->password ?: '';
                break;

            case SmtpConfig::AUTH_XOAUTH2:
                $this->SMTPAuth = true;
                $this->AuthType = 'XOAUTH2';
                $this->Username = $config->username ?: '';
                if ($config->oauthProvider) {
                    $this->setOAuth($config->oauthProvider);
                }
                break;

            case SmtpConfig::AUTH_NONE:
            default:
                // Unauthenticated relay (e.g. local Postfix on port 25).
                break;
        }
    }

    /** The session class is ours so the DATA reply survives the QUIT that follows it. */
    public function getSMTPInstance() {
        if (!is_object($this->smtp)) {
            $this->smtp = new SmtpReceiptSession();
            // Timeout covers each read; Timelimit is the separate cap on one
            // whole reply, also 300 by default.
            $this->smtp->Timelimit = self::TIMEOUT;
        }
        return $this->smtp;
    }

    /**
     * What the server said when it accepted the last message, as a receipt:
     * the queue/transaction id PHPMailer recognised (Postfix, Exim, Exchange,
     * SES, SendGrid, Mailjet… patterns) and the DATA reply line itself. Null
     * when no message has been accepted on this mailer.
     *
     * @return ?array{id: ?string, response: ?string}
     */
    public function lastReceipt(): ?array {
        if (!is_object($this->smtp) || !($this->smtp instanceof SmtpReceiptSession)) {
            return null;
        }
        $response = $this->smtp->getDataReply();
        if ($response === null) {
            return null;
        }
        $id = $this->smtp->getLastTransactionID();
        return array(
            'id'       => (is_string($id) && $id !== '') ? $id : null,
            'response' => $response,
        );
    }

    /**
     * What the server said when it refused the last sign-in ("535 5.7.8 Username
     * and Password not accepted"), or null when it refused none. ErrorInfo does
     * not say: it reads "SMTP connect() failed" for a refusal too.
     */
    public function signInRefusal(): ?string {
        return ($this->smtp instanceof SmtpReceiptSession) ? $this->smtp->getSignInRefusal() : null;
    }

    /** Map an SmtpConfig encryption keyword to the PHPMailer SMTPSecure constant. */
    private static function mapEncryption(string $encryption): string {
        switch ($encryption) {
            case 'ssl':
                return PHPMailer::ENCRYPTION_SMTPS;   // implicit TLS / SMTPS
            case 'tls':
                return PHPMailer::ENCRYPTION_STARTTLS; // STARTTLS
            case 'none':
            default:
                return '';
        }
    }

    /** Historical port→encryption auto-detection used when encryption is null. */
    private static function encryptionForPort(int $port): string {
        switch ($port) {
            case 465:
                return PHPMailer::ENCRYPTION_SMTPS; // SSL
            case 587:
            case 2525:
                return PHPMailer::ENCRYPTION_STARTTLS; // TLS
            case 25:
            default:
                // Port 25 typically no encryption (but can support STARTTLS)
                return '';
        }
    }

    /**
     * The single EmailMessage→PHPMailer mapping. Stamps From, recipients, cc/bcc,
     * reply-to, custom headers, and attachments onto this mailer. Shared by the
     * global, connected-account, and per-mailbox SMTP send paths so the mapping
     * lives in exactly one place.
     */
    function applyMessage(EmailMessage $message): void {
        $this->setFrom($message->getFrom(), (string)$message->getFromName()); // a message may carry no display name
        $this->Subject = $message->getSubject();

        // A caller-pinned Message-ID wins over PHPMailer's auto-generated one so a
        // later-observed copy reconciles by Message-ID (reply/forward threading).
        if ($message->getMessageId()) {
            $this->MessageID = $message->getMessageId();
        }

        // HTML message: HTML body + plain-text alternative. Text-only message:
        // send as plain text (an empty Body under isHTML(true) is rejected by
        // PHPMailer as "Message body empty"), so plain-text mail — e.g. SMS-gateway
        // codes — sends correctly over the SMTP/connected-account path too.
        $html = $message->getHtmlBody();
        $text = $message->getTextBody();
        if ($html !== null && $html !== '') {
            $this->isHTML(true);
            $this->Body = $html;
            if ($text !== null && $text !== '') {
                $this->AltBody = $text;
            }
        } else {
            $this->isHTML(false);
            $this->Body = (string)$text;
        }

        foreach ($message->getRecipients() as $recipient) {
            $this->addAddress($recipient['email'], $recipient['name']);
        }
        foreach ($message->getCc() as $cc) {
            $this->addCC($cc['email'], $cc['name']);
        }
        foreach ($message->getBcc() as $bcc) {
            $this->addBCC($bcc['email'], $bcc['name']);
        }
        if ($replyTo = $message->getReplyTo()) {
            $this->addReplyTo($replyTo);
        }
        foreach ($message->getHeaders() as $name => $value) {
            $this->addCustomHeader($name, $value);
        }
        foreach ($message->getAttachments() as $attachment) {
            if (!empty($attachment['cid'])) {
                // Inline (embedded) image: render in the body via its cid: reference.
                // PHPMailer takes an arbitrary Content-ID, so the bare token maps exactly.
                $this->addStringEmbeddedImage(
                    $attachment['data'],
                    $attachment['cid'],
                    $attachment['name'],
                    PHPMailer::ENCODING_BASE64,
                    $attachment['type'] ?? 'application/octet-stream'
                );
            } elseif (isset($attachment['data'])) {
                $this->addStringAttachment(
                    $attachment['data'],
                    $attachment['name'],
                    PHPMailer::ENCODING_BASE64,
                    $attachment['type'] ?? 'application/octet-stream'
                );
            } else {
                $this->addAttachment($attachment['path'], $attachment['name']);
            }
        }
    }
}

// Maintain backward compatibility with old class name
class_alias('SmtpMailer', 'systemmailer');

?>
