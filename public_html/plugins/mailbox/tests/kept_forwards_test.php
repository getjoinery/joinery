<?php
/** @joinery-test
 * name: kept_forwards
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * A message that cannot be forwarded is in the mailbox it came for
 * (specs/security_inventory.md S769).
 *
 *   - whatever stops the forward of a mailbox that only forwards, or of a
 *     domain's catch-all (the limits, no From, a loop, a destination that has
 *     not confirmed, a refusal by the mail service), the message is stored,
 *     whole, and its line says `kept` and why;
 *   - what went on, and what is spam, is not stored;
 *   - when it can be neither sent nor stored the sender is asked to come again,
 *     unless somebody already has it;
 *   - the people of the mailbox are told, at most once a day for one address,
 *     and the superadmins where nobody has it, and never because of the
 *     notice's own mail;
 *   - a limit of 0 is no limit, and the domain's holds the catch-all too.
 *
 * Run: php tests/run.php --only=plugins/mailbox/tests/kept_forwards_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/mailbox/tests/lib/mailbox_test_fixture.php'));
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
require_once(PathHelper::getIncludePath('includes/EmailServiceProvider.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/forward_confirmation_panel.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/admin_mailbox_accounts_logic.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/profile_mailbox_logic.php'));

/** A mail service that refuses the addresses it is told to. */
class KfRelay implements RawMessageRelay {
	public $calls = array();
	public $refuse = array();
	public function relayRawMessage(string $raw_mime, string $envelope_sender, array $destinations): array {
		$this->calls[] = $destinations;
		$out = array();
		foreach ($destinations as $d) { $out[$d] = !in_array($d, $this->refuse, true); }
		return $out;
	}
	/** resolveRelayProvider()'s answer is asked its key, to know whether SMTP would differ: it would not. */
	public static function getKey(): string { return 'smtp'; }
}
class KfRouter extends InboundEmailRouter {
	public $relay;
	public $fail_store = false;
	public function __construct(array $refuse = array()) { parent::__construct(); $this->relay = new KfRelay(); $this->relay->refuse = $refuse; }
	public function resolveRelayProvider() { return $this->relay; }
	public function storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth = null, $content_spam = null, array $options = array()) {
		if ($this->fail_store) { throw new RuntimeException('forced store failure'); }
		return parent::storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam, $options);
	}
}
class KfEar {
	public static $heard = array();
	public static function handle($signal, array $payload) { self::$heard[] = $payload; }
}
(new ReflectionProperty('SignalBus', 'subscribers_cache'))->setValue(null, array('ear' => array('class' => 'KfEar', 'method' => 'handle', 'signals' => array('mailbox.forward_kept'))));

$db = DbConnector::get_instance()->get_db_link();
$suffix = getmypid() . '-' . random_int(1000, 9999);
$like = 'kf-%-' . $suffix . '.example';
$domain_ids = array();
harness_defer(function () use ($db, &$domain_ids, $like, $suffix) {
	foreach ($domain_ids as $id) {
		$db->exec('DELETE FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ' . (int)$id);
	}
	$db->exec("DELETE FROM rql_request_logs WHERE rql_feature = 'mailbox_inbound_once'");
	mailbox_purge_domains($like, 'kf-%-' . $suffix . '@example.com');
	// The confirmation requests the mail path queued (never sent from a test database).
	$db->prepare('DELETE FROM equ_queued_emails WHERE equ_subject LIKE ?')->execute(array('%-' . $suffix . '.example%'));
});

$domain_of = function (string $kind, array $fields = array()) use ($suffix, &$domain_ids): InboundEmailDomain {
	$d = new InboundEmailDomain(NULL);
	foreach (array('ied_domain' => 'kf-' . $kind . '-' . $suffix . '.example', 'ied_is_enabled' => true,
			'ied_catch_all_mode' => 'forward', 'ied_reject_unmatched' => true) + $fields as $k => $v) {
		$d->set($k, $fields[$k] ?? $v);
	}
	$d->save();
	$domain_ids[] = (int)$d->key;
	return new InboundEmailDomain((int)$d->key, TRUE);
};
$alias_of = function (InboundEmailDomain $d, string $local, string $dests, string $mode = 'forward', bool $confirm = true): InboundEmailAlias {
	$a = new InboundEmailAlias(NULL);
	foreach (array('iea_ied_inbound_email_domain_id' => (int)$d->key, 'iea_alias' => $local, 'iea_delivery_mode' => $mode,
			'iea_destinations' => $dests, 'iea_is_enabled' => true) as $k => $v) {
		$a->set($k, $v);
	}
	$a->prepare();
	$a->save();
	if ($confirm) { mailbox_confirm_alias_destinations($a); }
	return new InboundEmailAlias((int)$a->key, TRUE);
};
$raw_of = function (string $to, string $token, array $extra = array(), bool $from = true): string {
	return implode("\r\n", array_merge($from ? array('From: Sender <sender@example.com>') : array(),
		array('To: ' . $to, 'Subject: kf ' . $token, 'Message-ID: <' . $token . '@example.com>'), $extra,
		array('MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="kf"', '',
			'--kf', 'Content-Type: text/plain; charset=UTF-8', '', 'Body ' . $token . '.',
			'--kf', 'Content-Type: application/octet-stream; name="a.bin"', 'Content-Disposition: attachment; filename="a.bin"', '',
			'bytes of ' . $token, '--kf--', '')));
};
/** The live rows of one message, whoever has it, and the lines of one address since a line id. */
$rows_of = function (string $token) use ($db): array {
	$q = $db->prepare('SELECT iem_inbound_email_message_id AS id, iem_iea_inbound_email_alias_id AS alias_id, iem_body_plain AS body,
			iem_content_sealed AS sealed, (SELECT string_agg(ima_filename, \',\') FROM ima_inbound_message_attachments
				WHERE ima_iem_inbound_email_message_id = iem_inbound_email_message_id) AS files
		FROM iem_inbound_email_messages WHERE iem_message_id_header = ? AND iem_delete_time IS NULL');
	$q->execute(array('<' . $token . '@example.com>'));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};
$lines_of = function (string $to) use ($db): array {
	$q = $db->prepare('SELECT iel_status AS status, iel_error_message AS why, iel_destinations AS dests, iel_iem_inbound_email_message_id AS message_id
		FROM iel_inbound_email_logs WHERE iel_to_address = ? ORDER BY iel_inbound_email_log_id');
	$q->execute(array($to));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};
$n = 0;
/** One message to $to through a router: its answer, its rows and the last line of its address. */
$send = function (string $to, KfRouter $router, array $extra = array(), bool $from = true, ?string $token = null) use (&$n, $suffix, $raw_of, $rows_of, $lines_of): array {
	$token = $token ?? 'kf-' . (++$n) . '-' . $suffix;
	$code = $router->processEmail($raw_of($to, $token, $extra, $from), $to);
	$lines = $lines_of($to);
	return array('code' => $code, 'token' => $token, 'rows' => $rows_of($token), 'line' => $lines ? end($lines) : array(),
		'lines' => $lines, 'sent' => $router->relay->calls);
};
/** The message is in the mailbox once, whole, and its line says kept and why. */
$is_kept = function (array $r, ?int $alias_id, string $why, string $what): void {
	$row = $r['rows'][0] ?? array();
	check($r['code'] === 0 && count($r['rows']) === 1 && ($row['alias_id'] === null ? null : (int)$row['alias_id']) === $alias_id
		&& strpos((string)$row['body'], 'Body ' . $r['token'] . '.') !== false && strpos((string)$row['files'], 'a.bin') !== false,
		$what . ': it is in the mailbox, whole', json_encode($r));
	check(($r['line']['status'] ?? '') === InboundEmailLog::STATUS_KEPT && strpos((string)$r['line']['why'], $why) !== false
		&& (int)$r['line']['message_id'] === (int)($row['id'] ?? -1),
		$what . ': its line says kept, why, and which message', json_encode($r['line']));
};

$main = $domain_of('main');
$at = '@' . $main->get('ied_domain');
$catcher = 'catcher-' . $suffix . '@example.test'; // its own, so that no other test's confirmation counts here
$catch = $domain_of('catch', array('ied_catch_all_address' => $catcher));
$catch_at = '@' . $catch->get('ied_domain');
$loop = array('X-Forwarded-By: Joinery Inbound Email');

// ---------------------------------------------------------------------
section('A mailbox that only forwards keeps what it cannot send on');

$fwd = $alias_of($main, 'fwd', 'friend@example.test');
$r = $send('fwd' . $at, new KfRouter());
check($r['code'] === 0 && $r['rows'] === array() && $r['line']['status'] === InboundEmailLog::STATUS_FORWARDED && count($r['sent']) === 1,
	'what goes on is not stored', json_encode($r));
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_alias', '1');
$r = $send('fwd' . $at, new KfRouter());
$is_kept($r, (int)$fwd->key, 'the limit of forwards for this address was reached', 'over the address\'s limit');
check($r['sent'] === array(), 'and it was sent to nobody');
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_alias', '0');
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_domain', '0');
$db->exec('INSERT INTO iel_inbound_email_logs (iel_iea_inbound_email_alias_id, iel_ied_inbound_email_domain_id, iel_status, iel_to_address)
	SELECT ' . (int)$fwd->key . ', ' . (int)$main->key . ", 'forwarded', 'many' FROM generate_series(1, 201)");
$r = $send('fwd' . $at, new KfRouter());
check($r['line']['status'] === InboundEmailLog::STATUS_FORWARDED, 'a limit of 0 is no limit, also after 200 forwards', json_encode($r['line']));
$db->exec("DELETE FROM iel_inbound_email_logs WHERE iel_to_address = 'many' AND iel_ied_inbound_email_domain_id = " . (int)$main->key);
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_domain', '1');
$is_kept($send('fwd' . $at, new KfRouter()), (int)$fwd->key, 'the limit of forwards for ' . $main->get('ied_domain') . ' was reached', 'over the domain\'s limit');
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_domain', '0');

$is_kept($send('fwd' . $at, new KfRouter(), array(), false), (int)$fwd->key, 'no From header', 'no From');
$is_kept($send('fwd' . $at, new KfRouter(), $loop), (int)$fwd->key, 'Forward loop guard: already forwarded', 'an automatic forward');
$is_kept($send('fwd' . $at, new KfRouter(array('friend@example.test'))), (int)$fwd->key,
	'the mail service refused it for friend@example.test', 'refused by the mail service');

$two = $alias_of($main, 'two', 'yes@example.test, no@example.test');
$is_kept($send('two' . $at, new KfRouter(array('no@example.test'))), (int)$two->key,
	'the mail service refused it for no@example.test; yes@example.test got it', 'refused for one of two');

$new = $alias_of($main, 'new', 'late@example.test', 'forward', false);
$is_kept($send('new' . $at, new KfRouter()), (int)$new->key, 'not confirmed yet: late@example.test', 'a destination that has not confirmed');
$half = $alias_of($main, 'half', 'yes@example.test, late@example.test', 'forward', false);
mailbox_confirm_forward_destination((int)$main->key, (int)$half->key, 'yes@example.test');
$r = $send('half' . $at, new KfRouter());
check($r['sent'] === array(array('yes@example.test')) && $r['rows'] === array()
	&& array_column($r['lines'], 'status') === array(InboundEmailLog::STATUS_UNCONFIRMED, InboundEmailLog::STATUS_FORWARDED),
	'one of two has not confirmed: the other gets it, and nothing is kept', json_encode($r));

$inbox = $alias_of($main, 'inbox', '', 'store');
$mix = $alias_of($main, 'mix', 'inbox' . $at . ', late@example.test', 'forward', false);
foreach (array('' => array(), ', and it is an automatic forward' => $loop) as $what => $extra) {
	$had = count($lines_of('mix' . $at));
	$r = $send('mix' . $at, new KfRouter(), $extra);
	check($r['code'] === 0 && array_column($r['rows'], 'alias_id') === array((int)$inbox->key)
		&& array_column(array_slice($r['lines'], $had), 'status') === array(InboundEmailLog::STATUS_UNCONFIRMED),
		"a mailbox here has it and the other has not confirmed$what: nothing is kept beside it", json_encode($r));
}
$mixed = $alias_of($main, 'mixed', 'inbox' . $at . ', no@example.test');
foreach (array('the mail service refused it for no@example.test; ' => array(), 'already forwarded by a Joinery mailbox (X-Forwarded-By); ' => $loop) as $why => $extra) {
	$r = $send('mixed' . $at, new KfRouter(array('no@example.test')), $extra);
	check(count($r['rows']) === 2 && $r['line']['status'] === InboundEmailLog::STATUS_KEPT && strpos((string)$r['line']['why'], $why . 'inbox' . $at . ' got it') !== false,
		'a mailbox here has it and the other could not get it: a copy is kept, and the line says who has it', json_encode($r));
}

$pair = $alias_of($main, 'pair', 'yes@example.test, no@example.test');
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_alias', '1');
$r = $send('pair' . $at, new KfRouter(array('no@example.test')));
check(array_column($r['lines'], 'status') === array(InboundEmailLog::STATUS_FORWARDED, InboundEmailLog::STATUS_KEPT) && $r['lines'][0]['dests'] === 'yes@example.test',
	'refused for one of two: a line says who got it', json_encode($r['lines']));
$r = $send('pair' . $at, new KfRouter(array('no@example.test')));
check($r['sent'] === array() && strpos((string)$r['line']['why'], 'the limit of forwards for this address was reached') === 0, 'and it counts under the limit', json_encode($r));
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_alias', '0');

$ring_a = $alias_of($main, 'ringa', 'ringb' . $at, 'forward', false);
$ring_b = $alias_of($main, 'ringb', 'ringa' . $at, 'forward', false);
$r = $send('ringa' . $at, new KfRouter());
$r['line'] = $lines_of('ringb' . $at)[0] ?? array();
$is_kept($r, (int)$ring_b->key, 'Forward loop guard: already delivered on this route', 'two mailboxes here that only forward to each other');

// ---------------------------------------------------------------------
section('The same for a domain\'s catch-all address');

$is_kept($send('a' . $catch_at, new KfRouter()), null, 'not confirmed yet: ' . $catcher, 'an address that has not confirmed');
mailbox_confirm_forward_destination((int)$catch->key, null, $catcher);
$r = $send('b' . $catch_at, new KfRouter());
check($r['rows'] === array() && $r['line']['status'] === InboundEmailLog::STATUS_FORWARDED, 'what goes on is not stored', json_encode($r));
$is_kept($send('c' . $catch_at, new KfRouter(array($catcher))), null,
	'the mail service refused it for ' . $catcher, 'refused by the mail service');
$is_kept($send('d' . $catch_at, new KfRouter(), $loop), null, 'Forward loop guard', 'an automatic forward');
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_domain', '1');
$is_kept($send('e' . $catch_at, new KfRouter()), null, 'the limit of forwards for ' . $catch->get('ied_domain') . ' was reached', 'over the domain\'s limit');
harness_set_setting_mem('mailbox_forwarding_rate_limit_per_domain', '0');

// ---------------------------------------------------------------------
section('Spam is kept nowhere, and a mailbox that keeps a copy has one');

$spam = array('X-Spam: Yes', 'X-Spam-Status: Yes, score=30.00');
foreach (array('fwd' . $at => 'the mailbox', 'f' . $catch_at => 'the catch-all') as $to => $whose) {
	$r = $send($to, new KfRouter(), $spam);
	check($r['code'] === 0 && $r['rows'] === array() && $r['sent'] === array() && $r['line']['status'] === InboundEmailLog::STATUS_SPAM_HELD,
		$whose . ': spam is neither sent nor stored', json_encode($r));
}
$both = $alias_of($main, 'both', 'friend@example.test', 'forward_and_store');
foreach (array(array($loop, array(), InboundEmailLog::STATUS_REJECTED), array(array(), array('friend@example.test'), InboundEmailLog::STATUS_ERROR)) as $case) {
	$r = $send('both' . $at, new KfRouter($case[1]), $case[0]);
	check(count($r['rows']) === 1 && $r['line']['status'] === $case[2] && (int)$r['line']['message_id'] === (int)$r['rows'][0]['id'],
		'forward and store, ' . $case[2] . ': one copy, and the line names it', json_encode($r));
}

// ---------------------------------------------------------------------
section('Neither sent nor stored: the sender is asked to come again');

$router = new KfRouter(array('friend@example.test'));
$router->fail_store = true;
$before = count($lines_of('fwd' . $at));
$r = $send('fwd' . $at, $router);
check($r['code'] === 75 && $r['rows'] === array() && count($r['lines']) === $before, 'nobody has it: 75, and no line says it was kept', json_encode($r['line']));
$again = $send('fwd' . $at, new KfRouter(), array(), true, $r['token']);
check($again['code'] === 0 && count($again['sent']) === 1 && $again['line']['status'] === InboundEmailLog::STATUS_FORWARDED, 'and the next try forwards it', json_encode($again['line']));
$router = new KfRouter(array('no@example.test'));
$router->fail_store = true;
$r = $send('two' . $at, $router);
check($r['code'] === 0 && $r['line']['status'] === InboundEmailLog::STATUS_ERROR
	&& strpos($r['line']['why'], 'refused it for no@example.test; yes@example.test got it. It could not be kept here: forced store failure') !== false,
	'one of two has it: no second copy for them, and the line says so', json_encode($r));

$r = $send('fwd' . $at, new KfRouter(), $loop);
$again = $send('fwd' . $at, new KfRouter(), $loop, true, $r['token']);
check($again['code'] === 0 && count($again['rows']) === 1 && $again['line']['status'] === InboundEmailLog::STATUS_STORED
	&& $again['line']['dests'] === 'duplicate (Message-ID already stored)' && $again['line']['why'] === null,
	'a message that comes twice is kept once, and counted once', json_encode($again));

// ---------------------------------------------------------------------
section('The sender\'s record counts each message once');

$counted = $alias_of($main, 'counted', 'friend@example.test');
$arrivals = function () use ($db, $counted): int {
	return (int)$db->query('SELECT COALESCE(SUM(isr_message_count), 0) FROM isr_inbound_sender_records WHERE isr_iea_inbound_email_alias_id = ' . (int)$counted->key)->fetchColumn();
};
foreach (array('forwarded' => array(array(), array()), 'kept after a refusal' => array(array('friend@example.test'), array()),
		'kept for a loop' => array(array(), $loop), 'held as spam' => array(array(), $spam)) as $what => $case) {
	$had = $arrivals();
	$send('counted' . $at, new KfRouter($case[0]), $case[1]);
	check($arrivals() === $had + 1, $what . ': once', $had . ' -> ' . $arrivals());
}

$here = $alias_of($main, 'here', 'inbox' . $at . ', late@example.test', 'forward', false);
$send('here' . $at, new KfRouter());
check((int)$db->query('SELECT COALESCE(SUM(isr_message_count), 0) FROM isr_inbound_sender_records WHERE isr_iea_inbound_email_alias_id = ' . (int)$here->key)->fetchColumn() === 1,
	'a mailbox here has it, and the other destination has not confirmed: once');

// ---------------------------------------------------------------------
section('The people of the mailbox are told, once a day');

$holder = mailbox_make_user('kf-holder-' . $suffix . '@example.com', 1);
$gone = mailbox_make_user('kf-gone-' . $suffix . '@example.com', 1);
$admin = mailbox_make_user('kf-admin-' . $suffix . '@example.com', 10);
$off = new User($gone, TRUE);
$off->set('usr_is_disabled', true);
$off->save();
$grant = function (InboundEmailAlias $a, int $user): void {
	$g = new InboundEmailMailboxGrant(NULL);
	$g->set('ieg_iea_inbound_email_alias_id', (int)$a->key);
	$g->set('ieg_usr_user_id', $user);
	$g->save();
};
$grant($fwd, $holder);
$grant($two, $gone);
/** Everything heard about one address in one run. */
$told = function (string $to): array {
	KfEar::$heard = array();
	KeptForwards::announce();
	return array_values(array_filter(KfEar::$heard, function ($p) use ($to) { return strpos($p['what'], ' ' . $to . ' ') !== false; }));
};
KfEar::$heard = array();
KeptForwards::announce();
$first = KfEar::$heard;
$about = function (string $to) use ($first): array {
	return array_values(array_filter($first, function ($p) use ($to) { return strpos($p['what'], ' ' . $to . ' ') !== false; }));
};
$p = $about('fwd' . $at);
check(count($p) === 1 && $p[0]['what'] === '6 messages to fwd' . $at . ' were' && $p[0]['recipients'] === array($holder)
	&& $p[0]['link'] === '/profile/mailbox/mailbox?mailbox=' . (int)$fwd->key,
	'one notice, to the person who has the mailbox, with how many', json_encode($p));
check($p && strpos($p[0]['why'], 'sending it on again could start a loop: already forwarded') === 0 && substr_count($p[0]['why'], '; ') === 3 && substr($p[0]['why'], -10) === '; and more',
	'the most frequent reason first, three of them named', $p[0]['why'] ?? '');
$p = $about('two' . $at);
check(count($p) === 1 && $p[0]['what'] === '1 message to two' . $at . ' was' && in_array($admin, $p[0]['recipients'], true) && !in_array($gone, $p[0]['recipients'], true)
	&& $p[0]['link'] === '/plugins/mailbox/admin/admin_mailbox_alias?iea_inbound_email_alias_id=' . (int)$two->key,
	'a mailbox nobody has, but a switched-off account: the superadmins', json_encode($p));
$p = $about('addresses nobody created at ' . $catch->get('ied_domain'));
check(count($p) === 1 && strpos($p[0]['what'], '4 messages') === 0 && in_array($admin, $p[0]['recipients'], true)
	&& $p[0]['link'] === '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . (int)$catch->key,
	'the catch-all: the superadmins, once for the domain', json_encode($p));

check($told('fwd' . $at) === array(), 'nothing new: nothing is said');

$other = $domain_of('other', array('ied_catch_all_address' => 'late@example.test'));
$thrown = $domain_of('thrown', array('ied_catch_all_address' => 'late@example.test'));
foreach (array($other, $thrown) as $d) { $send('x@' . $d->get('ied_domain'), new KfRouter()); }
$thrown->soft_delete();
$told('');
check(count(array_filter(KfEar::$heard, function ($p) use ($other) { return strpos($p['what'], $other->get('ied_domain')) !== false; })) === 1,
	'another domain\'s catch-all is told of the same day', json_encode(KfEar::$heard));
check(!array_filter(KfEar::$heard, function ($p) use ($thrown) { return strpos($p['what'], $thrown->get('ied_domain')) !== false; }),
	'of a domain in the trash nothing is said');

// The notice's own mail, as it is queued, at an address that cannot be forwarded either.
Notify::handle_signal('mailbox.forward_kept', array('what' => '1 message to self' . $at . ' was', 'why' => 'x', 'link' => '/x', 'recipients' => array($holder)));
$q = $db->prepare('SELECT equ_message_extras FROM equ_queued_emails WHERE equ_subject LIKE ?');
$q->execute(array('%self' . $at . '%'));
$mail = json_decode((string)$q->fetchColumn(), true)['headers'] ?? array();
check(($mail[Notify::SIGNAL_HEADER] ?? '') === KeptForwards::SIGNAL, 'the notice\'s mail names its signal', json_encode($mail));
$self = $alias_of($main, 'self', 'late@example.test', 'forward', false);
$header = array(Notify::SIGNAL_HEADER . ': ' . ($mail[Notify::SIGNAL_HEADER] ?? ''));
$notice = $send('self' . $at, new KfRouter(), $header);
check(count($notice['rows']) === 1 && $notice['line']['status'] === InboundEmailLog::STATUS_STORED && $notice['line']['dests'] === 'not forwarded: not confirmed yet: late@example.test',
	'it is in the mailbox, whole, and its line says why', json_encode($notice));
check($told('self' . $at) === array(), 'and it is not the reason for the next notice');
$send('self' . $at, new KfRouter(), array(Notify::SIGNAL_HEADER . ': blog.posted'));
$p = $told('self' . $at);
check(count($p) === 1 && $p[0]['what'] === '1 message to self' . $at . ' was', 'another notice kept there is', json_encode($p));
$send('fwd' . $at, new KfRouter(), $loop);
check($told('fwd' . $at) === array(), 'one more the same day: nothing yet');
$db->exec("UPDATE iel_inbound_email_logs SET iel_told_time = iel_told_time - INTERVAL '25 hours' WHERE iel_ied_inbound_email_domain_id = " . (int)$main->key);
$p = $told('fwd' . $at);
check(count($p) === 1 && $p[0]['what'] === '1 message to fwd' . $at . ' was', 'a day later it is told of, alone', json_encode($p));

$send('new' . $at, new KfRouter());
$db->exec("UPDATE iel_inbound_email_logs SET iel_told_time = iel_told_time - INTERVAL '25 hours' WHERE iel_ied_inbound_email_domain_id = " . (int)$main->key);
$new->soft_delete();
check($told('new' . $at) === array(), 'a mailbox in the trash: nothing is said');

$declared = json_decode(file_get_contents(PathHelper::getIncludePath('plugins/mailbox/plugin.json')), true)['signals']['mailbox.forward_kept'] ?? array();
check(!array_diff(array('what', 'why', 'link', 'recipients'), array_keys($declared['payload'] ?? array())) && ($declared['notify']['default_email'] ?? false) === true
	&& ($declared['notify']['link_template'] ?? '') === '{link}', 'the signal is declared with what it carries, and is mailed', json_encode($declared));

// ---------------------------------------------------------------------
section('Where it is seen');

$note = mailbox_kept_forwards_note((int)$main->key, (int)$fwd->key);
check(strpos($note, '7 messages in the last 30 days could not be forwarded and are in the mailbox here') !== false
	&& strpos($note, 'sending it on again could start a loop') !== false && strpos($note, '?mailbox=' . (int)$fwd->key) !== false, 'the mailbox\'s page says how many, and why the last', $note);
$note = mailbox_kept_forwards_note((int)$catch->key, null);
check(strpos($note, '4 messages') !== false && strpos($note, '/profile/mailbox/mailbox?mailbox=unmatched:' . (int)$catch->key . '"') !== false,
	'and the domain\'s page for its catch-all, with a link to that mail', $note);
$session = SessionControl::get_instance();
$session->set_api_user($admin);
$holds = admin_mailbox_accounts_logic(array())->data['holds_mail'];
$opened = array();
foreach (array('7', 'unmatched:7', '0', '07', '-7', '7 ', "7\n", 'unmatched:', 'unmatched:0', 'all', 'unmatched:7"', array('7')) as $named) {
	$opened[] = profile_mailbox_logic(array('mailbox' => $named))->data['open_mailbox'];
}
$session->clear_api_user();
check($opened === array_merge(array('7', 'unmatched:7'), array_fill(0, 10, null)),
	'the reader takes a mailbox or a domain\'s unmatched mail from a link, and nothing else', json_encode($opened));
check(isset($holds[(int)$fwd->key]) && !isset($holds[(int)$ring_a->key]) && !isset($holds[(int)$both->key]),
	'the Accounts page is told which mailboxes that only forward hold mail', json_encode(array_keys($holds)));
check(strpos((string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/admin/admin_mailbox_accounts.php')), '|| isset($holds_mail[intval($alias->key)])): ?>') !== false,
	'and offers Read on them');
check(mailbox_kept_forwards_note((int)$main->key, (int)$both->key) === '' && mailbox_kept_forwards_note((int)$main->key, null) === '',
	'nothing for a mailbox that kept none, nor for a catch-all where only mailboxes did');
$row = $rows_of($r['token'])[0];
$events = (new MailboxMessageTimeline(new InboundEmailMessage((int)$row['id'], TRUE)))->build();
check(strpos(json_encode($events, JSON_UNESCAPED_UNICODE), 'Kept in fwd' . $at . ' — not forwarded') !== false, 'the message\'s own history says it too', json_encode($events));

// ---------------------------------------------------------------------
section('A Private mailbox keeps it sealed, or asks for it again');

$private = $domain_of('priv', array('ied_security_level' => InboundEmailDomain::LEVEL_PRIVATE));
$sealed = $alias_of($private, 'sealed', 'friend@example.test');
$to = 'sealed@' . $private->get('ied_domain');
$r = $send($to, new KfRouter(), $loop);
check($r['code'] === 75 && $r['rows'] === array(), 'with nobody to seal to: 75, and nothing readable is stored', json_encode($r));
vault_fixture_server_vault($holder);
$grant($sealed, $holder);
$r = $send($to, new KfRouter(), $loop);
check($r['code'] === 0 && count($r['rows']) === 1 && $r['rows'][0]['sealed'] && strpos((string)$r['rows'][0]['body'], $r['token']) === false
	&& $r['line']['status'] === InboundEmailLog::STATUS_KEPT, 'with its one holder: sealed to them', json_encode(array($r['code'], count($r['rows']), $r['line'])));

// ---------------------------------------------------------------------
section('Every answer of delivered says where the message is');

// An answer of 0 tells the sender it arrived. One added to these two functions
// fails here until this list says where the message then is.
$answers = function (string $method): array {
	$m = new ReflectionMethod('InboundEmailRouter', $method);
	$lines = array_slice(file($m->getFileName()), $m->getStartLine(), $m->getEndLine() - $m->getStartLine());
	$last = '';
	$out = array();
	foreach ($lines as $line) {
		if (preg_match('/^\s*(\/\/|\*)/', $line)) { continue; }
		if (preg_match('/InboundEmailLog::(STATUS_\w+)|(DeliverabilityReportIngest::intercept)|(\$blocked\[.status.\])/', $line, $x)) { $last = end($x); }
		if (preg_match('/\breturn 0;/', $line)) { $out[] = $last; }
	}
	return $out;
};
check($answers('processEmail') === array(
	'STATUS_DISCARDED',                       // a bounce to an address of ours that nothing can decode
	'STATUS_REJECTED',                        // larger than the mail server and the relay let in
	'DeliverabilityReportIngest::intercept',  // filed as a report
	'STATUS_STORED',                          // the catch-all's mailbox here has it
	'STATUS_DISCARDED',                       // the domain's rule for addresses nobody created
	'STATUS_STORED',                          // the mailboxes here have it
	'STATUS_SPAM_HELD',                       // spam; its copy is stored where the mailbox keeps one
	"\$blocked['status']",                    // forward and store: the copy is stored
	'STATUS_UNCONFIRMED',                     // a mailbox here has it, or the copy is stored
	'STATUS_ERROR',                           // somebody has it, and it could not be kept
	'STATUS_ERROR',                           // forwarded, or the copy is stored
), 'processEmail()', json_encode($answers('processEmail')));
check($answers('forwardToCatchAll') === array('STATUS_SPAM_HELD', 'STATUS_FORWARDED'), 'forwardToCatchAll()', json_encode($answers('forwardToCatchAll')));

harness_finish();
