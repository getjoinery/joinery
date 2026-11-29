<?php
/** @joinery-test
 * name: member_mail_send_paths
 * tier: safe
 * env: any
 * needs: []
 * covers: [plugins/mailbox/**, plugins/mail_apps/**, includes/EmailSender.php]
 */
/**
 * Every mail send in the mailbox and mail_apps plugins says what it is
 * (specs/agent_words_outbox_email_window.md WP2, B19).
 *
 * The outbox marks a member's own mail by the send's egress assertion
 * (EmailSender::EGRESS_USER_COMPOSE writes equ_is_member_mail true), and the
 * agent's outbox word leaves those rows out. A compose path that forgot the
 * assertion would be recorded as system mail and travel. So this reads both
 * plugins and fails on a ->send( or ->queue( call that passes neither
 * EGRESS_USER_COMPOSE, nor an injected transport (a third argument: such a
 * send writes no row), nor a message marked unrecorded() (writes no row),
 * unless it is a MailboxSender call (the compose entry, whose own EmailSender
 * calls are checked here) or in one of the named system sends below.
 *
 * Run: php tests/run.php --filter=member_mail_send_paths
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/** The system sends: site mail by construction, never a member's words. */
const MMS_SYSTEM_SENDS = array('ForwardConfirmation.php', 'MailTestProbe.php', 'DeliverabilityReportIngest.php');

/**
 * The ->send( / ->queue( calls in $src that say nothing about whose mail
 * they are: ["line ->send(args)", ...]. $file is the basename, for the system list.
 */
function mms_unmarked_calls(string $src, string $file): array {
	if (in_array($file, MMS_SYSTEM_SENDS, true)) {
		return array();
	}
	$tokens = token_get_all($src);
	$n = count($tokens);
	$out = array();
	for ($i = 0; $i < $n; $i++) {
		$t = $tokens[$i];
		if (!is_array($t) || ($t[0] !== T_OBJECT_OPERATOR && $t[0] !== T_NULLSAFE_OBJECT_OPERATOR)) {
			continue;
		}
		$j = $i + 1;
		if (!isset($tokens[$j]) || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING
				|| !in_array(strtolower($tokens[$j][1]), array('send', 'queue'), true)) {
			continue;
		}
		$k = $j + 1;
		while (isset($tokens[$k]) && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) { $k++; }
		if (($tokens[$k] ?? null) !== '(') {
			continue;
		}
		$line = $tokens[$j][2];
		// The receiver: a variable, or a parenthesised `new X(...)`.
		$receiver = '';
		$b = $i - 1;
		if (isset($tokens[$b]) && is_array($tokens[$b]) && $tokens[$b][0] === T_VARIABLE) {
			$receiver = $tokens[$b][1];
		} elseif (($tokens[$b] ?? null) === ')') {
			$depth = 0;
			$text = '';
			for (; $b >= 0; $b--) {
				$v = is_array($tokens[$b]) ? $tokens[$b][1] : $tokens[$b];
				if ($v === ')') $depth++;
				if ($v === '(') $depth--;
				$text = $v . $text;
				if ($depth === 0) break;
			}
			$receiver = $text;
		}
		if (preg_match('/new\s+MailboxSender\b/', $receiver)
				|| ($receiver !== '' && $receiver[0] === '$'
					&& preg_match('/' . preg_quote($receiver, '/') . '\s*=\s*new\s+MailboxSender\b/', $src))) {
			continue;   // the compose entry: its EmailSender calls are read here too
		}
		// The arguments, split at the top level.
		$args = array('');
		$depth = 0;
		for ($m = $k + 1; $m < $n; $m++) {
			$v = is_array($tokens[$m]) ? $tokens[$m][1] : $tokens[$m];
			if ($v === '(' || $v === '[' || $v === '{') $depth++;
			if ($v === ')' || $v === ']' || $v === '}') {
				if ($depth === 0) break;
				$depth--;
			}
			if ($v === ',' && $depth === 0) { $args[] = ''; continue; }
			$args[count($args) - 1] .= $v;
		}
		$args = array_map('trim', $args);
		$all = implode(',', $args);
		if (strpos($all, 'EGRESS_USER_COMPOSE') !== false) {
			continue;   // the member's own mail, marked so
		}
		if (count($args) >= 3 && strtolower($args[2]) !== 'null') {
			continue;   // an injected transport: no outbox row at all
		}
		$first = $args[0];
		if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $first)
				&& preg_match('/' . preg_quote($first, '/') . '\b[^;]*->\s*unrecorded\s*\(/', $src)) {
			continue;   // unrecorded: no outbox row at all
		}
		$out[] = $line . ' ->' . $tokens[$j][1] . '(' . $all . ')';
	}
	return $out;
}

section('The checker itself');
$bad = '<?php $s = new EmailSender(); $m = new EmailMessage(); $s->send($m); $s->queue($m);';
check(count(mms_unmarked_calls($bad, 'Compose.php')) === 2, 'an unmarked send and an unmarked queue are both found');
$good = '<?php $s->send($m, false, $t->transport, EmailSender::EGRESS_USER_COMPOSE);'
	. ' $s->send($m, true, $transport); $u->to("a")->unrecorded("x"); $s->send($u);'
	. ' $x = new MailboxSender($v); $x->send($p, $f); (new MailboxSender($v))->send(array());';
check(mms_unmarked_calls($good, 'Compose.php') === array(), 'compose, a transport, unrecorded() and MailboxSender pass',
	json_encode(mms_unmarked_calls($good, 'Compose.php')));
check(mms_unmarked_calls($good, 'Compose.php') === array() && mms_unmarked_calls($bad, 'MailTestProbe.php') === array(),
	'a named system send passes');
check(count(mms_unmarked_calls('<?php $s->send($m, true, null);', 'X.php')) === 1, 'a null transport is no transport');

section('Every send in mailbox and mail_apps says whose mail it is');
$base = PathHelper::getBasePath();
$found = array();
$read = 0;
foreach (array('plugins/mailbox', 'plugins/mail_apps') as $dir) {
	if (!is_dir($base . '/' . $dir)) {
		continue;
	}
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/' . $dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if ($f->getExtension() !== 'php') continue;
		$rel = ltrim(str_replace($base, '', $f->getPathname()), '/');
		if (strpos($rel, '/tests/') !== false || strpos($rel, '/vendor/') !== false) continue;
		$read++;
		foreach (mms_unmarked_calls(file_get_contents($f->getPathname()), $f->getBasename()) as $call) {
			$found[] = $rel . ':' . $call;
		}
	}
}
check($read > 50, 'both plugins were read', $read . ' files');
check($found === array(), 'no send or queue call leaves its kind unsaid (assert EGRESS_USER_COMPOSE for a member\'s own mail, '
	. 'or name it a system send here)', implode("\n", $found));

$compose = file_get_contents($base . '/plugins/mailbox/includes/MailboxSender.php');
check(substr_count($compose, 'EmailSender::EGRESS_USER_COMPOSE)') >= 2, 'the compose paths in MailboxSender assert the member\'s own mail');

harness_finish();
