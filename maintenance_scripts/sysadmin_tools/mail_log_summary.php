<?php
/**
 * mail_log_summary.php — what the mail_log_summary agent word carries.
 *
 * Usage: php mail_log_summary.php [HOURS]     (1 to 168, default 24)
 *
 * What this machine's own Postfix did with mail sent to the site, over the
 * last HOURS, read from the system journal and compiled into counts: how many
 * connections came, how many messages were delivered, deferred, refused by
 * the delivery handler or refused by Postfix and why, and the newest 20
 * outcomes with their time and the sender's and recipient's domains.
 *
 * And what became of mail handed to Postfix on the machine itself (own_mail).
 * Mail a system account submitted (a scheduled job, a system notice) is
 * counted by outcome, with the newest 10. Mail the site's web user or a
 * person's account submitted is a number only: no outcome, no row.
 *
 * Nothing in the answer is text Postfix or another server wrote: every value
 * is a compiled word, a count, a time to the minute, or a domain read from a
 * fixed field and checked against the domain pattern (a recipient domain only
 * when it is one of the site's own mail domains). No IP address, hostname,
 * greeting name, Message-ID, queue id or size ever leaves. Of a local part,
 * one thing only: on a row about a system account's own mail, which of
 * MLS_ROLES it is, when the address is at one of the site's own mail domains
 * (or is the bare account name the submission carried). Mail from outside,
 * mail the site sent and mail a person sent never carry one.
 *
 * Run by the agent as root (the journal), behind the site owner's log-access
 * switch. Prints one JSON object; exit 0 on an answer (a refusal is an
 * answer), 1 on an error, 2 on bad usage.
 *
 * Root runs core's code only here (the class loader is cut to core), so it
 * never loads the mailbox plugin. The one thing it needs from the site, the
 * list of its mail domains, it asks of a second run of this file as the site's
 * web user (--site-domains), which loads the site and prints the list as JSON.
 * Root reads that answer as data: a list of names, each checked against the
 * domain pattern. No journal line ever reaches the web user's run.
 *
 * Counting rules (specs/mailbox_diagnosis_words.md WP3):
 *   - inbound: a message whose smtpd client= line names a non-loopback client;
 *   - one outcome per recipient, its last status inside the window;
 *   - delivered = status=sent through the joinery pipe (a deferral the handler
 *     later dropped also logs as sent, and counts as delivered here),
 *     handler_refused = status=bounced through it, expired = Postfix gave up
 *     at the queue lifetime (status=expired, or bounced with relay=none),
 *     deferred = waiting for a retry at the end of the window;
 *   - a refusal before a queue id is one outcome per rejected recipient line.
 *
 * Own mail (specs/mailbox_unclaimed_and_own_mail_words.md WP2):
 *   - a pickup line's uid decides: a system account (under
 *     MLS_PERSON_UID_FROM) that is neither the web user nor the relay's
 *     sealer is the machine; those two carry the site's and members' mail and
 *     are the site (counted, with outcomes as totals, as loopback mail is
 *     below); the rest, and every line when the web user's uid is
 *     unknown, is other;
 *   - a notice Postfix writes about a machine message (or about its notice)
 *     is counted with it; a notice about any other message is not tracked.
 *     A notice has the null sender: deliveries seen before Postfix named it
 *     are its own only when the message they belong to had that sender;
 *   - a message a program on the machine hands over by SMTP on loopback
 *     (the site's mailer, any other program) is the site's and members'
 *     mail: counted, with its outcomes as totals, never a row and never
 *     an address or a domain. Asked hour by hour the totals say roughly
 *     when the site or a member sent something and whether it stayed, left
 *     or failed; never who or to whom;
 *   - every start of a message (client=, pickup, cleanup's message-id line
 *     for a queue id not just started) replaces what was tracked under that
 *     queue id, so no message inherits another's entry.
 *
 * What the mail server complained of (problems,
 * specs/agent_words_settings_journal_mail_update.md WP3):
 *   - a line of one of Postfix's own programs that starts warning:, error:,
 *     fatal: or panic:, inside the window, is counted under the program, the
 *     level and one of MLS_PROBLEM_REASONS; the line itself never leaves;
 *   - on four reasons a row may name what failed (subject): a service, a
 *     setting or a table file. The name is read from the line and kept only
 *     when this machine's own configuration holds it (postconf -n, postconf
 *     -M), so nothing a sender caused is ever a subject. A lookup key and a
 *     setting's value are never read;
 *   - only a line root or the postfix account wrote counts (the journal's
 *     own record of the writer), and the two patterns that carry a name are
 *     anchored to how Postfix words them, so text a sender or another local
 *     account got into a line cannot choose a subject;
 *   - the delivery handler's own complaint about the site's shared store is
 *     found in the pipe's status line and counted as handler_refused_store.
 *
 * What is waiting (queue): postqueue -j, as numbers. How many messages in each
 * queue, the oldest one's age as one of four bands, and for deferred mail one
 * of MLS_QUEUE_REASONS per recipient, counted. No row per message: the queue
 * holds the site's and members' mail.
 *
 * @version 1.6.0 - problems: the mail server's own warning, error, fatal and panic lines counted per program, level and compiled reason, with the name of the server's own setting, table or service only when its configuration holds it; queue: how many messages wait in each queue, the oldest one's age as a band, and why deferred mail waits, as totals
 * @version 1.5.1 - both journal reads take the system journal only: covers_from is not a person's older journal file, and a line a person's account wrote under Postfix's name is not read
 * @version 1.5.0 - own_mail.loopback_submitted and loopback_counts: mail handed over by SMTP on loopback, as numbers; site_counts: the same totals for the web user's and relay sealer's submissions; mail_log_from: the oldest mail line read
 * @version 1.4.0 - own_mail: mail a system account handed to Postfix, by outcome, with a role word from MLS_ROLES; the site's and other accounts' submissions as counts
 * @version 1.3.1 - the domain pattern ends at the end of the string (a trailing newline passed it); the web user's run is read with a limit on size and time
 * @version 1.3.0 - root is core-only: the site's mail domains come from a web-user run of this file (--site-domains), read as checked data; a run that cannot get them is an error, never 'no postfix'
 * @version 1.2.0 - a blocklist refusal says which check fired (matched) and the verified sender server's registrable domain (client_domain); a line with a second '; from=<' tail has no fields
 * @version 1.1.1 - a mailbox pulled over IMAP is not one of the site's domains
 * @version 1.1.0 - covers_from from the journal's own first entry (covers_window); expired; forwarding subdomains are the site's
 * @version 1.0.0 - the mail_log_summary word (specs/mailbox_diagnosis_words.md WP3)
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}

/** The identifiers this Postfix logs under, asked of the journal as fixed matches. */
const MLS_IDENTIFIERS = array('postfix/smtpd', 'postfix/pickup', 'postfix/cleanup', 'postfix/qmgr', 'postfix/pipe',
	'postfix/smtp', 'postfix/error', 'postfix/bounce', 'postfix/local');

/** What becomes of a message a system account handed to Postfix. */
const MLS_OWN_OUTCOMES = array('delivered', 'handler_refused', 'deferred', 'expired', 'sent_out', 'refused_out', 'machine_mailbox');

/**
 * The names this machine's own software mails as or to. A local part is sent
 * only as one of these words, and only on a row about a system account's own
 * mail. JobResultProcessor::MAIL_LOG_ROLES is the same list.
 */
const MLS_ROLES = array('root', 'www-data', 'postgres', 'postfix', 'nobody', 'daemon', 'mailer-daemon', 'postmaster');

/**
 * The relay's sealer: a system account that hands members' forwarded mail to
 * Postfix (provision_relay.sh, relay-sealer/forward.go). Its submissions are
 * the site's kind wherever it exists: a number, never a row.
 */
const MLS_RELAY_USER = 'joinery-relay';

/** A submitting uid from here up is a person's account, never a system one. */
const MLS_PERSON_UID_FROM = 1000;

/** At most this many rows about the machine's own mail. */
const MLS_OWN_RECENT = 10;

/** At most this many journal entries are read. */
const MLS_MAX_ENTRIES = 50000;

/** Read this much further back than asked, so a delivery's client= line is known. */
const MLS_LOOKBACK_HOURS = 6;

const MLS_REFUSAL_REASONS = array('blocklist', 'relay_denied', 'unknown_recipient', 'lookup_failure', 'tls', 'other');

const MLS_DOMAIN_PATTERN = '/^[a-z0-9.-]+\.[a-z]{2,}\z/';

/** The argument that makes this file print the site's mail domains and nothing else. */
const MLS_SITE_DOMAINS_ARG = '--site-domains';

/** More domains than this in the web user's answer is not an answer. */
const MLS_MAX_SITE_DOMAINS = 5000;

/** The web user's run may print this much and take this long; past either it is not an answer. */
const MLS_SITE_DOMAINS_MAX_BYTES = 2097152;
const MLS_SITE_DOMAINS_MAX_SECONDS = 60;

/** A blocklist reply's class words (Postfix's rbl_class) and the word each answers as. */
const MLS_BLOCKLIST_CLASSES = array('Client host' => 'client', 'Helo command' => 'helo', 'Sender address' => 'sender');

const MLS_BLOCKLIST_MATCHED = array('client', 'helo', 'sender', 'other');

/** Two-label public suffixes a registrable domain sits under with three labels. */
const MLS_TWO_LABEL_SUFFIXES = array('co.uk', 'org.uk', 'me.uk', 'net.uk', 'ltd.uk', 'plc.uk', 'ac.uk', 'gov.uk',
	'com.au', 'net.au', 'org.au', 'edu.au', 'co.nz', 'net.nz', 'org.nz', 'co.jp', 'or.jp', 'ne.jp', 'ac.jp',
	'com.br', 'net.br', 'org.br', 'co.za', 'org.za', 'com.mx', 'com.ar', 'com.tr', 'com.cn', 'net.cn', 'org.cn',
	'co.in', 'net.in', 'org.in', 'co.kr', 'or.kr', 'com.sg', 'com.hk', 'com.tw', 'co.il', 'com.my', 'co.id');

/** Postfix's own programs a problem row may name; any other is 'other'. */
const MLS_PROBLEM_PROGRAMS = array('smtpd', 'smtp', 'qmgr', 'cleanup', 'pickup', 'local', 'pipe', 'bounce', 'trivial-rewrite',
	'master', 'postfix-script', 'tlsmgr', 'anvil');

/** More of Postfix's programs, read for their complaints only and reported as 'other'. */
const MLS_PROBLEM_OTHER_PROGRAMS = array('error', 'postscreen', 'dnsblog', 'tlsproxy', 'proxymap', 'verify', 'scache', 'lmtp',
	'virtual', 'showq', 'postsuper', 'postqueue', 'sendmail', 'postdrop', 'postmap', 'postalias', 'discard', 'flush');

/** The levels a problem row carries. delivery: the handler's complaint, read from a delivery's status line. */
const MLS_PROBLEM_LEVELS = array('warning', 'error', 'fatal', 'panic', 'delivery');

/** What a complaint was about, as far as its compiled patterns can tell. */
const MLS_PROBLEM_REASONS = array('transport_unavailable', 'table_lookup', 'table_stale', 'parameter_unknown', 'permission_denied',
	'no_space', 'tls_library', 'process_exited', 'client_name_mismatch', 'handler_refused_store', 'other');

/** At most this many problem rows; the rest is one count. */
const MLS_PROBLEM_MAX_ROWS = 40;

const MLS_SERVICE_NAME_PATTERN = '/^[a-z0-9_-]{1,40}\z/';
const MLS_TABLE_NAME_PATTERN = '/^[A-Za-z0-9._-]{1,60}\z/';

/** The queues counted; a message in any other is 'other'. */
const MLS_QUEUES = array('active', 'deferred', 'hold', 'incoming', 'other');

/** The oldest waiting message's age, as a band: minutes would be one message's send time. */
const MLS_QUEUE_AGE_BANDS = array('under_1h', 'under_4h', 'under_1d', 'over_1d');

/** Why a deferred recipient waits, as far as its compiled patterns can tell. */
const MLS_QUEUE_REASONS = array('configuration_error', 'connection_refused', 'connection_timed_out', 'host_not_found', 'tls_failed',
	'refused_by_receiver', 'greylisted', 'mailbox_full', 'handler_failed', 'other');

/** A read of postconf or postqueue stops at this size and this long. */
const MLS_CHILD_MAX_BYTES = 33554432;
const MLS_CHILD_MAX_SECONDS = 15;

/** At most this many queued messages are read; past it the queue says truncated. */
const MLS_QUEUE_MAX_MESSAGES = 50000;

// A test loads the functions without running the word.
if (defined('MLS_FUNCTIONS_ONLY')) {
	return;
}

if (count($argv) > 2) {
	fwrite(STDERR, "Usage: php mail_log_summary.php [HOURS]\n");
	exit(2);
}
$site_domains_run = isset($argv[1]) && $argv[1] === MLS_SITE_DOMAINS_ARG;
$is_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
if ($site_domains_run && $is_root) {
	// This run loads the site, and with it the mailbox plugin: never as root.
	fwrite(STDERR, "mail_log_summary: " . MLS_SITE_DOMAINS_ARG . " runs as the site's web user, not root\n");
	exit(2);
}
$hours_arg = isset($argv[1]) && !$site_domains_run ? trim($argv[1]) : '';
if ($hours_arg === '') {
	$hours = 24;
} elseif (preg_match('/^[0-9]{1,3}$/', $hours_arg) && (int)$hours_arg >= 1 && (int)$hours_arg <= 168) {
	$hours = (int)$hours_arg;
} else {
	fwrite(STDERR, "mail_log_summary: hours must be 1 to 168\n");
	exit(2);
}

require_once(__DIR__ . '/../../public_html/includes/PathHelper.php');
if (!$site_domains_run) {
	// The run that reads the journal names core's classes only. As root that
	// is the rule; as anyone else it keeps the two runs the same.
	ClassAutoloader::restrictToCore();
}

/**
 * The web-user run: is the mailbox here, and which domains are the site's.
 * One JSON object on stdout.
 */
function mls_print_site_domains(): void {
	if (!class_exists('MultiInboundEmailDomain')) {
		echo json_encode(array('mailbox' => false, 'domains' => array())) . "\n";
		return;
	}
	echo json_encode(array('mailbox' => true,
		'domains' => mls_hosted_domains(new MultiInboundEmailDomain(array('deleted' => false))))) . "\n";
}

/**
 * Read the web-user run's answer as data. It comes from an account root does
 * not trust, so anything that is not exactly the expected shape is no answer:
 * an object with a yes/no and a list of at most MLS_MAX_SITE_DOMAINS plain
 * domain names. Null when it is not that.
 *
 * @return array{mailbox:bool, domains:string[]}|null
 */
function mls_parse_site_domains(string $output): ?array {
	$lines = preg_split('/\R/', trim($output));
	$j = json_decode((string)end($lines), true);
	if (!is_array($j) || !isset($j['mailbox'], $j['domains']) || !is_bool($j['mailbox']) || !is_array($j['domains'])
			|| !array_is_list($j['domains']) || count($j['domains']) > MLS_MAX_SITE_DOMAINS) {
		return null;
	}
	$domains = array();
	foreach ($j['domains'] as $d) {
		if (!is_string($d) || strlen($d) > 253 || !preg_match(MLS_DOMAIN_PATTERN, $d) || strpos($d, '..') !== false) {
			return null;
		}
		$domains[$d] = true;
	}
	return array('mailbox' => $j['mailbox'], 'domains' => array_keys($domains));
}

/**
 * Ask a run of this file as the site's web user for the site's mail domains.
 * Null when it could not be asked or did not answer in the expected shape.
 *
 * @return array{mailbox:bool, domains:string[]}|null
 */
function mls_site_domains(): ?array {
	$as_web = DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg(__FILE__) . ' ' . MLS_SITE_DOMAINS_ARG, '/');
	if ($as_web['refused'] !== '') {
		return null;
	}
	// Read with a limit on size and time: the other run is an account root
	// does not trust, and one that printed without end would grow this process.
	$proc = @proc_open($as_web['command'], array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($proc)) {
		return null;
	}
	stream_set_blocking($pipes[1], false);
	$out = '';
	$deadline = time() + MLS_SITE_DOMAINS_MAX_SECONDS;
	$over = false;
	while (!feof($pipes[1])) {
		$read = array($pipes[1]); $write = null; $except = null;
		if (time() >= $deadline || strlen($out) > MLS_SITE_DOMAINS_MAX_BYTES) {
			$over = true;
			break;
		}
		if (@stream_select($read, $write, $except, 1) > 0) {
			$out .= (string)fread($pipes[1], 65536);
		}
	}
	fclose($pipes[1]);
	// A run that closed its output and went on running is held to the same
	// deadline: proc_close() would wait for it without end.
	$status = proc_get_status($proc);
	while (!$over && $status['running']) {
		if (time() >= $deadline) {
			$over = true;
			break;
		}
		usleep(100000);
		$status = proc_get_status($proc);
	}
	if ($over) {
		// This ends the shell the run was started under. The run itself is the
		// web user's process and may outlive it; it holds nothing of root's.
		proc_terminate($proc, 9);
		proc_close($proc);
		return null;
	}
	$code = $status['running'] ? proc_close($proc) : (int)$status['exitcode'];
	if ($status['running'] === false) { proc_close($proc); }
	return $code === 0 ? mls_parse_site_domains($out) : null;
}

/** The domain part of an address, lowercased, or null when it is not a plain ASCII domain. */
function mls_domain(?string $address): ?string {
	if ($address === null || $address === '') {
		return null;   // the null sender
	}
	$at = strrpos($address, '@');
	if ($at === false) {
		return null;
	}
	$d = strtolower(substr($address, $at + 1));
	if ($d === '' || strlen($d) > 253 || !preg_match(MLS_DOMAIN_PATTERN, $d) || strpos($d, '..') !== false) {
		return null;
	}
	return $d;
}

/**
 * Which of MLS_ROLES an address's local part is, or null. The local part is
 * lowercased and cut at the first '+'. An address with a domain counts only
 * when that domain is one of the site's own mail domains; one with no domain
 * (the account name a pickup line carries) only when $bare_ok. What is
 * returned is the compiled word, never the field.
 *
 * @param array $hosted the site's own mail domains as keys, lowercased
 */
function mls_role(?string $address, array $hosted, bool $bare_ok = false): ?string {
	if ($address === null || $address === '') {
		return null;
	}
	$at = strrpos($address, '@');
	if ($at === false) {
		if (!$bare_ok) {
			return null;
		}
		$local = $address;
	} else {
		$d = mls_domain($address);
		if ($d === null || !isset($hosted[$d])) {
			return null;
		}
		$local = substr($address, 0, $at);
	}
	$local = strtolower($local);
	$plus = strpos($local, '+');
	if ($plus !== false) {
		$local = substr($local, 0, $plus);
	}
	$i = array_search($local, MLS_ROLES, true);
	return $i === false ? null : MLS_ROLES[$i];
}

/**
 * The registrable domain of a name Postfix verified for the connecting server
 * (forward-confirmed reverse DNS): its last two labels, or three under a
 * two-label public suffix. A host part can carry the server's address
 * (203-0-113-9.dsl.example.net), so only the registrable domain is kept. A
 * name Postfix could not verify ('unknown') or one that is not a plain ASCII
 * domain is null. A cut that goes wrong only ever says less.
 */
function mls_registrable(?string $name): ?string {
	if ($name === null) {
		return null;
	}
	$name = strtolower(rtrim($name, '.'));
	if ($name === '' || $name === 'unknown' || strlen($name) > 253 || !preg_match(MLS_DOMAIN_PATTERN, $name) || strpos($name, '..') !== false) {
		return null;
	}
	$labels = explode('.', $name);
	$n = count($labels);
	$keep = (in_array($labels[$n - 2] . '.' . $labels[$n - 1], MLS_TWO_LABEL_SUFFIXES, true) && $n >= 3) ? 3 : 2;
	$d = implode('.', array_slice($labels, -$keep));
	return ($d === '' || $d[0] === '-' || $d[0] === '.') ? null : $d;
}

/**
 * The site's own mail domains: each domain row and its forwarding subdomain
 * (where forwarded mail's bounces return). A row that is a mailbox the site
 * pulls over IMAP (a Gmail account, say) names someone else's domain, not one
 * this Postfix receives for, so it is left out, as mailbox_status leaves it out.
 *
 * @param iterable $domains InboundEmailDomain rows
 * @return string[] lowercased, unique
 */
function mls_hosted_domains(iterable $domains): array {
	$hosted = array();
	foreach ($domains as $d) {
		if ($d->get('ied_is_imap_source')) {
			continue;
		}
		foreach (array((string)$d->get('ied_domain'), (string)$d->forwarding_subdomain()) as $name) {
			$name = strtolower(trim($name));
			if ($name !== '' && strlen($name) <= 253 && preg_match(MLS_DOMAIN_PATTERN, $name)) {
				$hosted[$name] = true;
			}
		}
	}
	return array_keys($hosted);
}

/** Is a client/connect line's "host[ip]" loopback? Anything that does not read as an address is not. */
function mls_loopback(string $bracketed): bool {
	$ip = $bracketed;
	if (stripos($ip, 'ipv6:') === 0) {
		$ip = substr($ip, 5);
	}
	$bin = @inet_pton($ip);
	if ($bin === false) {
		return false;
	}
	if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
		$bin = substr($bin, 12);
	}
	if (strlen($bin) === 4) {
		return ord($bin[0]) === 127;
	}
	return $bin === str_repeat("\0", 15) . "\x01";
}

/** The address inside the last [...] of "host[ip]" before $marker, or null. */
function mls_client_ip(string $msg, string $marker): ?string {
	$pos = strpos($msg, $marker);
	if ($pos === false) {
		return null;
	}
	$rest = substr($msg, $pos + strlen($marker));
	return preg_match('/^[^\s\[\]]*\[([0-9A-Fa-f:.Iv]+)\]/', $rest, $m) ? $m[1] : null;
}

/**
 * A reject line's reason word, from Postfix's own text after the reply code,
 * never the remote reply quoted inside it. $addresses are the line's own
 * from/to/helo values: a reject text that starts with one of them in <...>
 * has it removed before the phrase is read.
 *
 * @return array [reason, code, matched]: matched is which blocklist check
 *               fired (MLS_BLOCKLIST_CLASSES' words, else 'other') for a
 *               blocklist refusal, null for every other reason
 */
function mls_reject_reason(string $text, array $addresses): array {
	if (!preg_match('/^([45])\d\d [45]\.\d{1,3}\.\d{1,3} (.*)$/s', $text, $m)) {
		return array('other', null, null);
	}
	$code = $m[1] . 'xx';
	$rest = $m[2];
	if ($rest !== '' && $rest[0] === '<') {
		$stripped = null;
		foreach ($addresses as $a) {
			if ($a !== null && strpos($rest, '<' . $a . '>: ') === 0) {
				$stripped = substr($rest, strlen($a) + 4);
				break;
			}
		}
		if ($stripped === null) {
			return array('other', $code, null);
		}
		$rest = $stripped;
	}
	foreach (array('Service unavailable; ', 'Helo command rejected: Service unavailable; ', 'Sender address rejected: Service unavailable; ',
			'Client host rejected: Service unavailable; ') as $prefix) {
		if (strpos($rest, $prefix) === 0 && strpos($rest, ' blocked using ') !== false) {
			// Which check fired is the class word Postfix writes before the
			// bracketed name it looked up; the name itself is never read.
			$after = substr($rest, strlen($prefix));
			$matched = 'other';
			foreach (MLS_BLOCKLIST_CLASSES as $class => $word) {
				if (strpos($after, $class . ' [') === 0) {
					$matched = $word;
					break;
				}
			}
			return array('blocklist', $code, $matched);
		}
	}
	if (strpos($rest, 'Relay access denied') === 0) {
		return array('relay_denied', $code, null);
	}
	if (strpos($rest, 'Temporary lookup failure') === 0) {
		return array($code === '4xx' ? 'lookup_failure' : 'other', $code, null);
	}
	if (strpos($rest, 'Recipient address rejected: ') === 0) {
		return array($code === '5xx' ? 'unknown_recipient' : 'lookup_failure', $code, null);
	}
	return array('other', $code, null);
}

/**
 * A reject line's from=, to= and helo= fields: [from, to, helo], each null
 * when absent. Read at the first "; from=<" only, the fixed tail Postfix
 * writes after its reject text, and nowhere else: the greeting name comes last
 * and is the remote's own text, so a fake tail inside it is never reached.
 * The greeting name is also written first on a greeting refusal, so a line
 * holding a second tail has no fields at all. A sender holding < or > does
 * not read, and the line then has no fields.
 */
function mls_reject_fields(string $msg): array {
	$pos = strpos($msg, '; from=<');
	// A greeting name is also written at the start of a greeting refusal
	// ("<name>: Helo command rejected"), so a fake tail in it can come first:
	// a line with more than one tail has no fields.
	if ($pos === false || substr_count($msg, '; from=<') !== 1) {
		return array(null, null, null);
	}
	$tail = substr($msg, $pos);
	if (preg_match('/^; from=<([^<>]*)> to=<([^<>]*)> proto=[A-Z]+(?: helo=<([^<>]*)>)?/', $tail, $m)) {
		return array($m[1], $m[2], $m[3] ?? null);
	}
	return array(null, null, null);
}

/** A journal entry's MESSAGE as a string (journald gives a byte array for one that is not UTF-8). */
function mls_message($entry): string {
	$m = $entry['MESSAGE'] ?? '';
	if (is_array($m)) {
		$s = '';
		foreach ($m as $b) {
			if (is_int($b) && $b >= 0 && $b < 256) { $s .= chr($b); }
		}
		return $s;
	}
	return is_string($m) ? $m : '';
}

/**
 * The summary, from journal entries in time order (journald JSON objects).
 *
 * @param iterable $entries   journal entries, oldest first
 * @param int      $hours     the window asked for
 * @param int      $now       the time the window ends, unix seconds
 * @param string[] $hosted    the site's own mail domains, lowercased
 * @param bool     $truncated whether the read stopped at MLS_MAX_ENTRIES
 * @param int|null $journal_first the journal's own oldest entry (any unit), unix seconds; null when unknown
 * @param int|null $web_uid   the site's web user's uid; null when unknown (then no submission is a system account's)
 * @param int|null $relay_uid the relay sealer's uid; null where that account does not exist
 */
function mls_summarize(iterable $entries, int $hours, int $now, array $hosted, bool $truncated = false, ?int $journal_first = null, ?int $web_uid = null, ?int $relay_uid = null): array {
	$window_start = $now - $hours * 3600;
	$hosted = array_fill_keys(array_map('strtolower', $hosted), true);
	$to_domain = function (?string $address) use ($hosted) {
		$d = mls_domain($address);
		return ($d !== null && isset($hosted[$d])) ? $d : null;
	};

	$counts = array('delivered' => 0, 'deferred' => 0, 'handler_refused' => 0, 'expired' => 0,
		'refused' => array_fill_keys(MLS_REFUSAL_REASONS, 0), 'blocklist_matched' => array_fill_keys(MLS_BLOCKLIST_MATCHED, 0));
	$connections = 0;
	$dropped = 0;
	$outcomes = array();     // each: [ts, outcome, reason, code, from_domain, to_domain, matched, client_domain]
	// qid => {kind, inbound, cleaned, from_domain, from_role, rcpts: [to => [status, ts]]}
	// kind: smtp (a client= line), machine (a system account's pickup line),
	// notice (Postfix's own, about a machine message), unknown (anything else:
	// tracked only so a later line can name it a notice, and never reported).
	$messages = array();
	$conns = array();        // smtpd pid => {counted, queued, tls}
	$own = array();          // each: [ts, outcome, notice, from_role, to_role, to_domain]
	$own_submitted = array('submitted' => 0, 'site_submitted' => 0, 'other_submitted' => 0, 'loopback_submitted' => 0);
	$loop_counts = array_fill_keys(MLS_OWN_OUTCOMES, 0);   // outcomes of mail handed over by SMTP on loopback: numbers only
	$site_counts = array_fill_keys(MLS_OWN_OUTCOMES, 0);   // outcomes of the web user's and relay sealer's submissions: numbers only
	$first_line = null;      // the oldest mail line read, unix seconds
	$entry_of = function (string $kind, bool $inbound = false, ?string $from_role = null, bool $cleaned = false) {
		return array('kind' => $kind, 'inbound' => $inbound, 'cleaned' => $cleaned, 'from_domain' => null,
			'from_role' => $from_role, 'null_sender' => false, 'loopback' => false, 'rcpts' => array());
	};

	$finish = function (string $qid) use (&$messages, &$outcomes, &$own, &$loop_counts, &$site_counts, $window_start, $to_domain, $hosted) {
		$msg = $messages[$qid] ?? null;
		unset($messages[$qid]);
		if ($msg === null) {
			return;
		}
		if ($msg['kind'] === 'machine' || $msg['kind'] === 'notice') {
			foreach ($msg['rcpts'] as $to => $last) {
				list($status, $ts) = $last;
				if ($ts < $window_start) {
					continue;
				}
				$own[] = array($ts, $status, $msg['kind'] === 'notice', $msg['from_role'], mls_role((string)$to, $hosted), $to_domain((string)$to));
			}
			return;
		}
		if ($msg['kind'] === 'site' || ($msg['kind'] === 'smtp' && $msg['loopback'])) {
			// The site's and members' mail: a number per outcome, nothing else.
			foreach ($msg['rcpts'] as $last) {
				if ($last[1] >= $window_start) {
					if ($msg['kind'] === 'site') { $site_counts[$last[0]]++; } else { $loop_counts[$last[0]]++; }
				}
			}
			return;
		}
		if ($msg['kind'] !== 'smtp' || !$msg['inbound']) {
			return;
		}
		foreach ($msg['rcpts'] as $to => $last) {
			list($status, $ts) = $last;
			if ($ts < $window_start) {
				continue;
			}
			$outcomes[] = array($ts, $status, null, null, $msg['from_domain'], $to_domain($to), null, null);
		}
	};

	foreach ($entries as $entry) {
		if (!is_array($entry)) {
			continue;
		}
		$ident = (string)($entry['SYSLOG_IDENTIFIER'] ?? '');
		if (!in_array($ident, MLS_IDENTIFIERS, true)) {
			continue;
		}
		$ts = (int)floor(((int)($entry['__REALTIME_TIMESTAMP'] ?? 0)) / 1000000);
		$in_window = $ts >= $window_start;
		if ($ts > 0 && ($first_line === null || $ts < $first_line)) {
			$first_line = $ts;
		}
		$msg = mls_message($entry);
		$pid = (string)($entry['_PID'] ?? ($entry['SYSLOG_PID'] ?? ''));

		if ($ident === 'postfix/smtpd') {
			if (strpos($msg, 'connect from ') === 0) {
				$ip = mls_client_ip($msg, 'connect from ');
				$outside = $ip !== null && !mls_loopback($ip);
				$conns[$pid] = array('counted' => $outside && $in_window, 'queued' => false, 'tls' => false);
				if ($outside && $in_window) {
					$connections++;
				}
				continue;
			}
			if (preg_match('/^(lost connection|timeout) after \S+ from /', $msg)) {
				$c = $conns[$pid] ?? null;
				if ($c !== null && $c['counted'] && !$c['queued'] && !$c['tls']) {
					$dropped++;
				}
				continue;
			}
			if (strpos($msg, 'disconnect from ') === 0) {
				unset($conns[$pid]);
				continue;
			}
			if (strpos($msg, 'SSL_accept error from ') === 0 || strpos($msg, 'warning: TLS library problem') === 0) {
				$c = $conns[$pid] ?? null;
				if ($c !== null && $c['counted'] && !$c['tls']) {
					$conns[$pid]['tls'] = true;
					$outcomes[] = array($ts, 'refused', 'tls', null, null, null, null, null);
				}
				continue;
			}
			if (preg_match('/^([0-9A-Za-z]+): client=/', $msg, $m)) {
				$ip = mls_client_ip($msg, ': client=');
				// A short queue id is reused once removed: a new client= starts a new message.
				$messages[$m[1]] = $entry_of('smtp', $ip !== null && !mls_loopback($ip));
				if ($ip !== null && mls_loopback($ip)) {
					$messages[$m[1]]['loopback'] = true;
					if ($in_window) {
						$own_submitted['loopback_submitted']++;
					}
				}
				if (isset($conns[$pid])) {
					$conns[$pid]['queued'] = true;
				}
				continue;
			}
			if (preg_match('/^(NOQUEUE|[0-9A-Za-z]+): reject: (\S+) from ([^\s\[\]]*)\[([0-9A-Fa-f:.Iv]+)\](?::\d+)?: (.*)$/s', $msg, $m)) {
				if (!$in_window || mls_loopback($m[4])) {
					continue;
				}
				list($from, $to, $helo) = mls_reject_fields($msg);
				$text = $m[5];
				$semi = strpos($text, '; from=<');
				$text = $semi === false ? $text : substr($text, 0, $semi);
				$matched = null;
				if ($m[2] === 'RCPT') {
					list($reason, $code, $matched) = mls_reject_reason($text, array($to, $from, $helo));
				} else {
					$reason = 'other';
					$code = preg_match('/^([45])\d\d /', $text, $c) ? $c[1] . 'xx' : null;
				}
				// The connecting server's verified name sits before the [address]
				// Postfix wrote; it is kept only for a blocklist refusal.
				$client = $reason === 'blocklist' ? mls_registrable($m[3]) : null;
				$outcomes[] = array($ts, 'refused', $reason, $code, mls_domain($from), $to_domain($to), $matched, $client);
				continue;
			}
			continue;
		}

		if (!preg_match('/^([0-9A-Za-z]+): (.*)$/s', $msg, $m)) {
			continue;
		}
		$qid = $m[1];
		$rest = $m[2];

		if ($ident === 'postfix/pickup') {
			// Mail handed to Postfix on the machine. Whose it is is the uid:
			// only a system account's is followed. The site's and a person's
			// are counted and nothing more, and each start clears whatever
			// was tracked under its queue id.
			if (strpos($rest, 'uid=') !== 0) {
				continue;
			}
			$uid = null;
			$from = null;
			if (preg_match('/^uid=(\d{1,10}) from=<([^<>]*)>$/', $rest, $u)) {
				$uid = (int)$u[1];
				$from = $u[2];
			}
			if ($uid !== null && $web_uid !== null && ($uid === $web_uid || ($relay_uid !== null && $uid === $relay_uid))) {
				$kind = 'site_submitted';
			} elseif ($uid !== null && $web_uid !== null && $uid < MLS_PERSON_UID_FROM) {
				$kind = 'submitted';
			} else {
				$kind = 'other_submitted';
			}
			if ($in_window) {
				$own_submitted[$kind]++;
			}
			if ($kind === 'submitted') {
				$messages[$qid] = $entry_of('machine', false, mls_role($from, $hosted, true));
			} elseif ($kind === 'site_submitted') {
				// Followed for its outcome totals only; never a row, and a
				// notice about it is not followed (its parent is not machine).
				$messages[$qid] = $entry_of('site');
			} else {
				unset($messages[$qid]);
			}
			continue;
		}

		if ($ident === 'postfix/cleanup') {
			// Every message passes cleanup once, after its client= or pickup
			// line when it has one. A message-id line for a queue id that is
			// not tracked, or whose entry already passed cleanup (an entry left
			// by a missed "removed" line), starts a message of unknown origin.
			if (strpos($rest, 'message-id=') === 0) {
				if (isset($messages[$qid]) && !$messages[$qid]['cleaned']) {
					$messages[$qid]['cleaned'] = true;
				} else {
					$messages[$qid] = $entry_of('unknown', false, null, true);
				}
			}
			continue;
		}

		if ($ident === 'postfix/bounce') {
			// Postfix names the notice it wrote about a message. The notice is
			// followed only when it is about a system account's message, or
			// about such a notice; any other notice is about a member's or a
			// stranger's mail and is not tracked.
			if (preg_match('/^(?:sender|postmaster) non-delivery notification: ([0-9A-Za-z]+)$/', $rest, $n)) {
				$parent = $messages[$qid]['kind'] ?? null;
				if ($parent === 'machine' || $parent === 'notice') {
					// Deliveries collected before this line are the notice's own
					// only when the message they belong to had the null sender,
					// as a notice does. An entry left under this queue id by a
					// message with a sender (a member's, the site's) hands over
					// nothing, even when the lines between went missing.
					$was = $messages[$n[1]] ?? null;
					$rcpts = ($was !== null && $was['kind'] === 'unknown' && $was['null_sender']) ? $was['rcpts'] : array();
					$messages[$n[1]] = $entry_of('notice', false, null, true);
					$messages[$n[1]]['rcpts'] = $rcpts;
				} else {
					unset($messages[$n[1]]);
				}
			}
			continue;
		}

		if ($ident === 'postfix/qmgr') {
			if ($rest === 'removed') {
				$finish($qid);
				continue;
			}
			if (isset($messages[$qid]) && preg_match('/^from=<([^<>]*)>, size=\d+, nrcpt=\d+ \(queue active\)$/', $rest, $f)) {
				$messages[$qid]['from_domain'] = mls_domain($f[1]);
				$messages[$qid]['null_sender'] = $f[1] === '';
			}
			// The queue lifetime ran out: every recipient still deferred is given up on.
			if (isset($messages[$qid]) && preg_match('/^from=<[^<>]*>, status=expired, returned to sender$/', $rest)) {
				foreach ($messages[$qid]['rcpts'] as $to => $last) {
					if ($last[0] === 'deferred') {
						$messages[$qid]['rcpts'][$to] = array('expired', $ts);
					}
				}
				continue;
			}
			// A deferral before any transport ran (relay=none) comes from qmgr or error.
		}

		if (!isset($messages[$qid])) {
			continue;
		}
		if (preg_match('/^to=<([^<>]*)>,(?: orig_to=<[^<>]*>,)? relay=([^,\s]+), (?:conn_use=\d+, )?delay=[0-9.]+, delays=[0-9.\/]+, dsn=\d\.\d{1,3}\.\d{1,3}, status=(sent|deferred|bounced) /', $rest, $d)) {
			$to = strtolower($d[1]);
			$relay = $d[2];
			$status = $d[3];
			$joinery = $relay === 'joinery';
			if ($messages[$qid]['kind'] !== 'smtp' || $messages[$qid]['loopback']) {
				// A system account's message, a notice, one not yet known to be
				// either, or one handed over on loopback: it may leave the
				// machine or land in a local mailbox.
				if ($status === 'deferred') {
					$outcome = 'deferred';
				} elseif ($status === 'sent') {
					$outcome = $joinery ? 'delivered' : ($relay === 'local' ? 'machine_mailbox' : 'sent_out');
				} else {
					$outcome = $joinery ? 'handler_refused' : ($relay === 'none' ? 'expired' : 'refused_out');
				}
				$messages[$qid]['rcpts'][$to] = array($outcome, $ts);
				continue;
			}
			if ($status === 'sent' && $joinery) {
				$messages[$qid]['rcpts'][$to] = array('delivered', $ts);
			} elseif ($status === 'bounced' && $joinery) {
				$messages[$qid]['rcpts'][$to] = array('handler_refused', $ts);
			} elseif ($status === 'bounced' && $relay === 'none') {
				$messages[$qid]['rcpts'][$to] = array('expired', $ts);
			} elseif ($status === 'deferred' && ($joinery || $relay === 'none')) {
				$messages[$qid]['rcpts'][$to] = array('deferred', $ts);
			}
		}
	}
	foreach (array_keys($messages) as $qid) {
		$finish((string)$qid);   // still queued at the end of the read
	}

	foreach ($outcomes as $o) {
		if ($o[1] === 'refused') {
			$counts['refused'][$o[2]]++;
			if ($o[2] === 'blocklist') {
				$counts['blocklist_matched'][$o[6]]++;
			}
		} else {
			$counts[$o[1]]++;
		}
	}
	usort($outcomes, function ($a, $b) { return $b[0] <=> $a[0]; });
	$recent = array();
	foreach (array_slice($outcomes, 0, 20) as $o) {
		$row = array('time' => gmdate('Y-m-d\TH:i\Z', $o[0]), 'outcome' => $o[1]);
		if ($o[1] === 'refused') {
			$row['reason'] = $o[2];
			$row['code'] = $o[3];
			if ($o[2] === 'blocklist') {
				$row['matched'] = $o[6];
				$row['client_domain'] = $o[7];
			}
		}
		$row['from_domain'] = $o[4];
		$row['to_domain'] = $o[5];
		$recent[] = $row;
	}

	$own_counts = array_fill_keys(MLS_OWN_OUTCOMES, 0);
	foreach ($own as $o) {
		$own_counts[$o[1]]++;
	}
	usort($own, function ($a, $b) { return $b[0] <=> $a[0]; });
	$own_recent = array();
	foreach (array_slice($own, 0, MLS_OWN_RECENT) as $o) {
		$own_recent[] = array('time' => gmdate('Y-m-d\TH:i\Z', $o[0]), 'outcome' => $o[1], 'notice' => $o[2],
			'from_role' => $o[3], 'to_role' => $o[4], 'to_domain' => $o[5]);
	}

	// How far back the answer can see: the journal's own first entry, or the
	// window's start when the journal reaches further. The lookback hours are
	// read only to join lines; they are not coverage.
	$covers = $journal_first === null ? null : max($journal_first, $window_start);
	return array(
		'hours'               => $hours,
		'covers_from'         => $covers === null ? null : gmdate('Y-m-d\TH:i\Z', $covers),
		'covers_window'       => $journal_first !== null && $journal_first <= $window_start,
		'connections'         => $connections,
		'dropped_connections' => $dropped,
		'counts'              => $counts,
		'recent'              => $recent,
		'own_mail'            => $own_submitted + array('counts' => $own_counts, 'site_counts' => $site_counts, 'loopback_counts' => $loop_counts, 'recent' => $own_recent),
		// The oldest mail line read. Lines are read from the window's start less
		// the lookback, so a time well after that on a machine that gets mail
		// says the mail log is missing a stretch the journal's first entry hides.
		'mail_log_from'       => $first_line === null ? null : gmdate('Y-m-d\TH:i\Z', $first_line),
		'truncated'           => $truncated,
	);
}

/**
 * What this machine's own Postfix configuration names: its settings, the
 * table files directly under /etc/postfix those settings point at, and its
 * services. From the text of postconf -n and postconf -M. A problem's subject
 * is sent only when it is one of these.
 *
 * @return array{parameters: array<string,true>, tables: array<string,true>, services: array<string,true>}
 */
function mls_parse_postfix_config(?string $postconf_n, ?string $postconf_m): array {
	$config = array('parameters' => array(), 'tables' => array(), 'services' => array());
	foreach (preg_split('/\r?\n/', (string)$postconf_n) as $line) {
		if (!preg_match('/^([A-Za-z0-9_]{1,80}) =(.*)$/', $line, $m)) {
			continue;
		}
		if (preg_match(MLS_SERVICE_NAME_PATTERN, $m[1])) {
			$config['parameters'][$m[1]] = true;
		}
		// type:/etc/postfix/name, the file directly there and nothing below it.
		if (preg_match_all('#(?<![A-Za-z0-9_])[a-z0-9_]+:/etc/postfix/([A-Za-z0-9._-]+)(?![A-Za-z0-9._/-])#', $m[2], $t)) {
			foreach ($t[1] as $name) {
				if (preg_match(MLS_TABLE_NAME_PATTERN, $name)) {
					$config['tables'][$name] = true;
				}
			}
		}
	}
	foreach (preg_split('/\r?\n/', (string)$postconf_m) as $line) {
		if (preg_match('/^(\S+)\s+(?:inet|unix|unix-dgram|fifo|pass)\s/', $line, $m) && preg_match(MLS_SERVICE_NAME_PATTERN, $m[1])) {
			$config['services'][$m[1]] = true;
		}
	}
	return $config;
}

/**
 * One complaint's reason and, where the configuration holds it, what failed.
 * $text is the line after its level. The subject is a name from the line that
 * $config also holds, or null: never a lookup key, never a setting's value.
 *
 * @return array{0:string, 1:?string} reason, subject
 */
function mls_problem_reason(string $text, array $config): array {
	$table = function (string $path) use ($config): ?string {
		// Directly under /etc/postfix; the compiled file's suffix is not part of the name.
		if (!preg_match('#^/etc/postfix/([A-Za-z0-9._-]+)\z#', $path, $m)) {
			return null;
		}
		foreach (array($m[1], preg_replace('/\.(?:db|lmdb|cdb|dir|pag)\z/', '', $m[1])) as $name) {
			if (preg_match(MLS_TABLE_NAME_PATTERN, (string)$name) && isset($config['tables'][$name])) {
				return $name;
			}
		}
		return null;
	};
	if (strpos($text, '[RamStore] refused') !== false) {
		return array('handler_refused_store', null);
	}
	if (preg_match('#^database (\S+) is older than source file #', $text, $m)) {
		return array('table_stale', $table($m[1]));
	}
	if (preg_match('#^[a-z0-9_]+:(/\S+?)(?:\(\S*\))? (?:lookup error|is unavailable)#', $text, $m)
			|| preg_match('#^open (?:database|lock file) (/\S+?):#', $text, $m)
			|| preg_match('#^[a-z0-9_]+:(/\S+?):? (?:table )?lookup (?:problem|error|failure)#', $text, $m)) {
		return array('table_lookup', $table($m[1]));
	}
	if (preg_match('/\b(?:table|alias database|map) (?:lookup )?(?:problem|error|failure|unavailable)\b|\blookup (?:error|failure) for\b/i', $text)) {
		return array('table_lookup', null);
	}
	if (preg_match('#^\S+: (?:unused|undefined) parameter: ([A-Za-z0-9_]+)#', $text, $m)) {
		// Postfix prints name=value: the name is read, the value is not.
		return array('parameter_unknown', (preg_match(MLS_SERVICE_NAME_PATTERN, $m[1]) && isset($config['parameters'][$m[1]])) ? $m[1] : null);
	}
	if (preg_match('#^connect to transport (?:private|public)/(.+?): #', $text, $m)
			|| preg_match('#^transport (\S+) failure\b#', $text, $m)
			|| preg_match('#^problem talking to service (?:private|public)/(.+?): #', $text, $m)
			|| preg_match('#^(?:private|public)/(\S+?) socket: #', $text, $m)) {
		return array('transport_unavailable', (preg_match(MLS_SERVICE_NAME_PATTERN, $m[1]) && isset($config['services'][$m[1]])) ? $m[1] : null);
	}
	if (preg_match('/\b(?:mail transport unavailable|unknown mail transport|transport is unavailable)\b/i', $text)) {
		return array('transport_unavailable', null);
	}
	if (preg_match('/^hostname \S+ does not resolve to address |^numeric hostname: |^\S+: hostname \S+ verification failed|^\S+: address not listed for hostname /', $text)) {
		return array('client_name_mismatch', null);
	}
	if (preg_match('#^process \S+ pid \d+ (?:exit status \d+|killed by signal \d+)|: bad command startup -- throttling|^master exit time has arrived#', $text)) {
		return array('process_exited', null);
	}
	if (preg_match('/\bTLS library problem\b|\bSSL_(?:accept|connect) error\b|\bcannot (?:load|get) \S* ?(?:certificate|private key|RSA)|\bTLS (?:handshake|library)\b|\bunable to (?:get|load) (?:local issuer )?certificate/i', $text)) {
		return array('tls_library', null);
	}
	if (stripos($text, 'No space left on device') !== false || stripos($text, 'file system full') !== false
			|| stripos($text, 'Insufficient system storage') !== false || stripos($text, 'File too large') !== false) {
		return array('no_space', null);
	}
	if (stripos($text, 'Permission denied') !== false || stripos($text, 'Operation not permitted') !== false) {
		return array('permission_denied', null);
	}
	return array('other', null);
}

/**
 * The mail server's own complaints inside the window, counted per program,
 * level, reason and subject. No line, and no word of one that the machine's
 * configuration does not also hold, is in the answer.
 *
 * @param iterable $entries      journal entries (journald JSON objects)
 * @param int      $window_start unix seconds
 * @param array    $config       mls_parse_postfix_config()'s answer
 * @param int[]    $writers      the uids whose lines count: root's and Postfix's own
 * @return array{rows: array<int,array>, more: int}
 */
function mls_problems(iterable $entries, int $window_start, array $config, array $writers): array {
	$rows = array();
	foreach ($entries as $entry) {
		if (!is_array($entry)) {
			continue;
		}
		$ident = (string)($entry['SYSLOG_IDENTIFIER'] ?? '');
		if (strpos($ident, 'postfix/') !== 0) {
			continue;
		}
		// The journal records which account wrote a line; the name it logged
		// under is the writer's own choice. Only Postfix's and root's count.
		$writer = (string)($entry['_UID'] ?? '');
		if (!ctype_digit($writer) || !in_array((int)$writer, $writers, true)) {
			continue;
		}
		$program = substr($ident, 8);
		$ts = (int)floor(((int)($entry['__REALTIME_TIMESTAMP'] ?? 0)) / 1000000);
		if ($ts < $window_start) {
			continue;
		}
		$msg = mls_message($entry);
		if (preg_match('/^(warning|error|fatal|panic): (.*)$/s', $msg, $m)) {
			$level = $m[1];
			list($reason, $subject) = mls_problem_reason(strtok($m[2], "\n") ?: '', $config);
		} elseif ($program === 'pipe' && preg_match('/ status=[a-z]+ \(.*\[RamStore\] refused/', $msg)) {
			// The handler's stderr reaches only the status text of a delivery
			// it failed. A count: the status line is never read further.
			$level = 'delivery';
			$reason = 'handler_refused_store';
			$subject = null;
		} else {
			continue;
		}
		if (!in_array($program, MLS_PROBLEM_PROGRAMS, true)) {
			$program = 'other';
		}
		$key = $program . '|' . $level . '|' . $reason . '|' . (string)$subject;
		if (!isset($rows[$key])) {
			$rows[$key] = array('program' => $program, 'level' => $level, 'reason' => $reason, 'subject' => $subject,
				'count' => 0, 'first' => $ts, 'last' => $ts);
		}
		$rows[$key]['count']++;
		$rows[$key]['first'] = min($rows[$key]['first'], $ts);
		$rows[$key]['last'] = max($rows[$key]['last'], $ts);
	}
	$rows = array_values($rows);
	usort($rows, function ($a, $b) { return ($b['count'] <=> $a['count']) ?: ($b['last'] <=> $a['last']); });
	$more = 0;
	foreach (array_slice($rows, MLS_PROBLEM_MAX_ROWS) as $row) {
		$more += $row['count'];
	}
	$out = array();
	foreach (array_slice($rows, 0, MLS_PROBLEM_MAX_ROWS) as $row) {
		$row['first'] = gmdate('Y-m-d\TH:i\Z', $row['first']);
		$row['last'] = gmdate('Y-m-d\TH:i\Z', $row['last']);
		$out[] = $row;
	}
	return array('rows' => $out, 'more' => $more);
}

/** Why one deferred recipient waits, as one of MLS_QUEUE_REASONS. The text is matched and never kept. */
function mls_queue_reason(string $text): string {
	if (preg_match('/\bCommand (?:died|output|time limit exceeded)\b|\btemporary failure\. Command\b|\bpipe\b.*\bfail/i', $text)) {
		return 'handler_failed';
	}
	if (preg_match('/\bmail transport unavailable\b|\bunknown mail transport\b|\bconfiguration error\b|\blookup failure\b|\bloops back to myself\b|\btable lookup\b/i', $text)) {
		return 'configuration_error';
	}
	if (preg_match('/\bHost or domain name not found\b|\bName service error\b|\bHost not found\b|\bunable to look up host\b/i', $text)) {
		return 'host_not_found';
	}
	if (stripos($text, 'Connection refused') !== false) {
		return 'connection_refused';
	}
	if (preg_match('/\btimed out\b|\bNo route to host\b|\bNetwork is unreachable\b/i', $text)) {
		return 'connection_timed_out';
	}
	if (preg_match('/\bTLS\b|\bSTARTTLS\b|\bcertificate\b/i', $text)) {
		return 'tls_failed';
	}
	if (preg_match('/gr[ae]ylist/i', $text)) {
		return 'greylisted';
	}
	if (preg_match('/\bmailbox (?:is )?full\b|\bover ?quota\b|\bquota exceeded\b|\binsufficient (?:system )?storage\b|\b4\.2\.2\b|\b5\.2\.2\b/i', $text)) {
		return 'mailbox_full';
	}
	if (preg_match('/\bhost \S+ (?:said|refused to talk to me):|\bsaid: [45]\d\d[ -]/', $text)) {
		return 'refused_by_receiver';
	}
	return 'other';
}

/**
 * What is waiting, from the lines postqueue -j printed (one JSON object per
 * message). Numbers and compiled words only: no queue id, sender, recipient,
 * size or host is read into the answer.
 *
 * @param iterable $lines     postqueue -j's lines
 * @param int      $now       unix seconds
 * @param bool     $truncated whether the read stopped early
 */
function mls_queue(iterable $lines, int $now, bool $truncated = false): array {
	$counts = array_fill_keys(MLS_QUEUES, 0);
	$reasons = array_fill_keys(MLS_QUEUE_REASONS, 0);
	$oldest = null;
	foreach ($lines as $line) {
		$m = is_string($line) ? json_decode($line, true) : null;
		if (!is_array($m)) {
			continue;
		}
		$queue = is_string($m['queue_name'] ?? null) && in_array($m['queue_name'], MLS_QUEUES, true) ? $m['queue_name'] : 'other';
		$counts[$queue]++;
		$arrived = $m['arrival_time'] ?? null;
		if (is_int($arrived) && $arrived > 0 && ($oldest === null || $arrived < $oldest)) {
			$oldest = $arrived;
		}
		if ($queue !== 'deferred' || !is_array($m['recipients'] ?? null)) {
			continue;
		}
		foreach ($m['recipients'] as $rcpt) {
			if (is_array($rcpt) && is_string($rcpt['delay_reason'] ?? null) && $rcpt['delay_reason'] !== '') {
				$reasons[mls_queue_reason($rcpt['delay_reason'])]++;
			}
		}
	}
	$band = null;
	if ($oldest !== null) {
		$age = max(0, $now - $oldest);
		$band = $age < 3600 ? 'under_1h' : ($age < 14400 ? 'under_4h' : ($age < 86400 ? 'under_1d' : 'over_1d'));
	}
	return array('counts' => $counts, 'oldest' => $band, 'deferred_reasons' => $reasons, 'truncated' => $truncated);
}

/**
 * What a command printed, read with a limit on size and time. Null when it
 * could not run, ran over either limit, or ended in an error.
 *
 * @param string[] $cmd
 */
function mls_capture(array $cmd, ?int $max_lines = null, ?bool &$truncated = null): ?string {
	$proc = @proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($proc)) {
		return null;
	}
	stream_set_blocking($pipes[1], false);
	$out = '';
	$deadline = time() + MLS_CHILD_MAX_SECONDS;
	$over = false;
	$truncated = false;
	while (!feof($pipes[1])) {
		if (time() >= $deadline || strlen($out) > MLS_CHILD_MAX_BYTES) {
			$over = true;
			break;
		}
		if ($max_lines !== null && substr_count($out, "\n") >= $max_lines) {
			$truncated = true;
			break;
		}
		$read = array($pipes[1]); $write = null; $except = null;
		if (@stream_select($read, $write, $except, 1) > 0) {
			$out .= (string)fread($pipes[1], 65536);
		}
	}
	fclose($pipes[1]);
	if ($over || $truncated) {
		proc_terminate($proc, 9);
		proc_close($proc);
		return $over ? null : $out;
	}
	return proc_close($proc) === 0 ? $out : null;
}

/** An account's uid, or null when there is no such account or it cannot be read. */
function mls_uid_of(string $account): ?int {
	if (!function_exists('posix_getpwnam')) {
		return null;
	}
	$pw = posix_getpwnam($account);
	return (is_array($pw) && isset($pw['uid']) && is_int($pw['uid'])) ? $pw['uid'] : null;
}

/**
 * The system journal's own oldest entry, any unit, in unix seconds: how far
 * back it reaches, whether or not any mail came. --system, because the mail
 * server writes there and a person's own journal (user-UID files, rotated
 * apart and rarely written) can hold entries far older than anything the
 * system journal still has. One line read, then journalctl is stopped. Null
 * when it could not run or holds nothing.
 */
function mls_journal_first(): ?int {
	$cmd = array('journalctl', '--system', '--no-pager', '-q', '-o', 'json', '--output-fields=__REALTIME_TIMESTAMP');
	$proc = @proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($proc)) {
		return null;
	}
	$line = fgets($pipes[1]);
	fclose($pipes[1]);
	proc_terminate($proc);
	proc_close($proc);
	$e = is_string($line) ? json_decode($line, true) : null;
	$us = is_array($e) ? (string)($e['__REALTIME_TIMESTAMP'] ?? '') : '';
	return ctype_digit($us) ? (int)floor((int)$us / 1000000) : null;
}

/**
 * The journal's Postfix entries since $hours + the lookback, newest
 * MLS_MAX_ENTRIES of them, oldest first. Null when journalctl could not run.
 */
function mls_read_journal(int $hours, ?bool &$truncated): ?array {
	// --system: the same files covers_from describes, and never a person's own
	// journal, where a line that person wrote under Postfix's name would sit.
	$cmd = array('journalctl', '--system', '--no-pager', '-q', '-o', 'json', '--since=-' . ($hours + MLS_LOOKBACK_HOURS) . 'h', '-n', (string)MLS_MAX_ENTRIES);
	// The mail lines, and every Postfix program whose complaints are counted.
	$programs = array_merge(MLS_PROBLEM_PROGRAMS, MLS_PROBLEM_OTHER_PROGRAMS);
	$ids = array_unique(array_merge(MLS_IDENTIFIERS, array_map(function ($p) { return 'postfix/' . $p; }, $programs)));
	foreach ($ids as $id) {
		$cmd[] = 'SYSLOG_IDENTIFIER=' . $id;
	}
	$proc = @proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($proc)) {
		return null;
	}
	$entries = array();
	while (($line = fgets($pipes[1])) !== false) {
		$e = json_decode($line, true);
		if (is_array($e)) {
			$entries[] = array_intersect_key($e, array('MESSAGE' => 1, 'SYSLOG_IDENTIFIER' => 1, '_PID' => 1, 'SYSLOG_PID' => 1, '_UID' => 1, '__REALTIME_TIMESTAMP' => 1));
		}
	}
	fclose($pipes[1]);
	$code = proc_close($proc);
	if ($code !== 0 && !$entries) {
		return null;
	}
	$truncated = count($entries) >= MLS_MAX_ENTRIES;
	return $entries;
}

if ($site_domains_run) {
	try {
		mls_print_site_domains();
	} catch (\Throwable $e) {
		echo 'ERROR: the site\'s mail domains could not be read: ' . get_class($e) . "\n";
		exit(1);
	}
	exit(0);
}

try {
	// This machine's Postfix receives the site's mail only when it carries the
	// joinery pipe (install_email.sh); a site whose mail comes through the relay has none.
	$master = @file_get_contents('/etc/postfix/master.cf');
	if (!is_string($master) || !preg_match('/^joinery\s+unix\s/m', $master)) {
		echo json_encode(array('hours' => $hours, 'refused' => 'no_postfix')) . "\n";
		exit(0);
	}

	// Not having the answer is an error, said so: 'no postfix' is only what
	// the site itself reports when its mailbox is off.
	$site = mls_site_domains();
	if ($site === null) {
		echo "ERROR: the mail log could not be summarised: the site's mail domains could not be read\n";
		exit(1);
	}
	if (!$site['mailbox']) {
		echo json_encode(array('hours' => $hours, 'refused' => 'no_postfix')) . "\n";
		exit(0);
	}
	$hosted = $site['domains'];

	$truncated = false;
	$entries = mls_read_journal($hours, $truncated);
	if ($entries === null) {
		echo json_encode(array('hours' => $hours, 'refused' => 'journal_unreadable')) . "\n";
		exit(0);
	}
	$now = time();
	$summary = mls_summarize($entries, $hours, $now, $hosted, (bool)$truncated, mls_journal_first(), mls_uid_of(DeploymentHelper::WEB_USER), mls_uid_of(MLS_RELAY_USER));
	$summary['problems'] = mls_problems($entries, $now - $hours * 3600,
		mls_parse_postfix_config(mls_capture(array('postconf', '-n')), mls_capture(array('postconf', '-M'))),
		array_values(array_filter(array(0, mls_uid_of('postfix')), 'is_int')));
	// What is waiting now. Null when the queue could not be listed.
	$queue_cut = false;
	$queued = mls_capture(array('postqueue', '-j'), MLS_QUEUE_MAX_MESSAGES, $queue_cut);
	if ($queued !== null && $queue_cut) {
		// The last line of a cut read is half a message.
		$queued = substr($queued, 0, (int)strrpos($queued, "\n"));
	}
	$summary['queue'] = $queued === null ? null : mls_queue(explode("\n", $queued), $now, (bool)$queue_cut);
	echo json_encode($summary) . "\n";
} catch (\Throwable $e) {
	echo 'ERROR: the mail log could not be summarised: ' . get_class($e) . "\n";
	exit(1);
}
exit(0);
