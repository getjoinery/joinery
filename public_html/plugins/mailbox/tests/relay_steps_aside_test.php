<?php
/** @joinery-test
 * name: relay_steps_aside
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/mailbox/includes/RelaySpoolConsumer.php, plugins/mailbox/includes/RelaySetAside.php, plugins/mailbox/data/relay_waiting_class.php, plugins/mailbox/includes/RelayRolloutPayload.php, plugins/mailbox/includes/InboundEmailRouter.php, includes/joinery_direct/DirectRelayIngest.php, includes/joinery_direct/DirectCapability.php]
 */
/**
 * No message from the relay stands before the ones behind it.
 *
 * A relay played by files: what a run that died left behind is what the next
 * one finds. The pull, the router, the store, the sealing and the tables are the
 * real ones. Covered: a message on which the program dies, or hangs; one that
 * fails for a day; what is set aside and how it comes back; what waits for this
 * site and what for its sender; the order of the work; a confirmation that got
 * lost; a full disk; a relay update while something waits; an address that
 * reaches two mailboxes here.
 *
 * Run: php plugins/mailbox/tests/relay_steps_aside_test.php
 *
 * @version 1.1 - an error's first line is whole in any alphabet
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/tests/lib/mailbox_test_fixture.php'));

/** A relay whose spool is a folder: {id}.seal|direct and {id}.meta. */
class AsideRelay extends MailboxRelay {
	public $client;
	public $pair;
	public function usesRelayApi(): bool { return true; }
	public function withApi(callable $fn) { return $fn($this->client); }
	public function save($debug = false) { return true; }
	public function transportSecretKey(): string { return $this->pair['secret']; }
}
class AsideClient extends RelayClient {
	public $dir;
	public $log = array();        // what was asked, in order
	public $refuse_ack = false;
	public $die_on = null;        // the program is killed while this one is fetched
	public $fail = array();       // id => [class, status]
	public $sizes = array();      // id => a size the listing names instead of the real one
	public function spoolList(string $after = '', int $limit = 200): array {
		$out = array();
		foreach (glob($this->dir . '/*.{seal,direct}', GLOB_BRACE) as $file) {
			$id = pathinfo($file, PATHINFO_FILENAME);
			if (strcmp($id, $after) > 0) {
				$out[$id] = array('id' => $id, 'kind' => pathinfo($file, PATHINFO_EXTENSION), 'size' => $this->sizes[$id] ?? filesize($file));
			}
		}
		ksort($out, SORT_STRING);
		return array('entries' => array_slice(array_values($out), 0, $limit), 'more' => count($out) > $limit);
	}
	public function spoolFetch(string $id, string $kind, string $dest_path): int {
		if ($kind !== 'meta') { $this->log[] = $id; }
		if ($id === $this->die_on) { posix_kill(posix_getpid(), SIGKILL); sleep(5); }
		if (isset($this->fail[$id])) { throw new RelayClientException($this->fail[$id][0], 'made up', $this->fail[$id][1]); }
		if (!is_file($this->dir . '/' . $id . '.' . $kind)) { throw new RelayClientException(self::FAIL_HTTP, 'no such entry', 404); }
		copy($this->dir . '/' . $id . '.' . $kind, $dest_path);
		return filesize($dest_path);
	}
	public function spoolAck(array $ids): int {
		if ($this->refuse_ack) { throw new RelayClientException(self::FAIL_UNREACHABLE, 'made up: away'); }
		$this->log[] = 'ack';
		foreach ($ids as $id) { array_map('unlink', glob($this->dir . '/' . $id . '.*')); }
		return count($ids);
	}
}

function aside_relay(int $key, string $dir, array $pair): AsideRelay {
	@mkdir($dir, 0700, true);
	$relay = new AsideRelay(NULL);
	$relay->key = $key;
	$relay->set('mrl_name', 'made-up relay');
	$relay->set('mrl_public_ip', '192.0.2.1');
	$relay->set('mrl_identity_fingerprint', 'pin-' . $key);
	$relay->client = (new ReflectionClass('AsideClient'))->newInstanceWithoutConstructor();
	$relay->client->dir = $dir;
	$relay->pair = $pair;
	return $relay;
}

/** Hears the signals of this test, so that no admin of this site does. */
class AsideEar {
	public static $heard = array();
	public static function handle($signal, array $payload) { self::$heard[$signal][] = $payload; }
}
(new ReflectionProperty('SignalBus', 'subscribers_cache'))->setValue(null, array('ear' => array('class' => 'AsideEar', 'method' => 'handle', 'signals' => array('*'))));

// The child of this test: one pull that ends before it is done.
if (($argv[1] ?? '') === 'child') {
	$relay = aside_relay((int)$argv[2], $argv[3], json_decode(base64_decode($argv[4]), true));
	$relay->client->die_on = $argv[5];
	if ($argv[5] === 'hang') {
		(new ReflectionMethod(RelaySpoolConsumer::class, 'workLimit'))->invoke(null, 1);
		for ($end = microtime(true) + 20; microtime(true) < $end;) { } // not for ever, should the limit fail
	}
	(new RelaySpoolConsumer($relay))->pull();
	exit(0);
}

$db = DbConnector::get_instance()->get_db_link();
$tag = getmypid() . '-' . random_int(1000, 9999);
$work = harness_scratch_dir('relay_steps_aside');
$pair = (new SealedBox())->generateKeypair();
$domain_name = 'rsa-' . $tag . '.example';
$first_key = -random_int(1000000, 900000000); // no relay row has such a number
$used = array();
RelaySetAside::useFolderForTest($work . '/aside');

$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', $domain_name);
$domain->set('ied_is_enabled', true);
$domain->save();
$alias = new InboundEmailAlias(NULL);
$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
$alias->set('iea_alias', 'kept');
$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
$alias->set('iea_is_enabled', true);
$alias->prepare();
$alias->save();
harness_defer(function () use (&$used, $db, $domain, $domain_name) {
	RelaySetAside::useFolderForTest(null);
	foreach ($used as $key) { RelayWaiting::forget(array_map(function ($r) { return $r->key; }, RelayWaiting::ofRelay($key))); }
	$db->exec('DELETE FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ' . (int)$domain->key);
	mailbox_purge_domains($domain_name);
});

/** A new relay with nothing on it. */
$new_relay = function () use (&$used, &$first_key, $work, $pair): AsideRelay {
	$used[] = --$first_key;
	return aside_relay($first_key, $work . '/spool' . $first_key, $pair);
};
/** One message on a relay. $raw null: a sidecar nothing can read, so it fails every time. */
$put = function (AsideRelay $relay, string $id, ?string $raw, array $meta = array()) use ($domain_name, $pair): string {
	file_put_contents($relay->client->dir . '/' . $id . '.seal', (new SealedBox())->sealDek($raw ?? 'x', $pair['public']));
	file_put_contents($relay->client->dir . '/' . $id . '.meta', $raw === null ? 'not a sidecar' : json_encode($meta
		+ array('key_kind' => 'transport', 'recipient' => 'kept@' . $domain_name, 'received_utc' => gmdate('Y-m-d\TH:i:s\Z'))));
	return $id;
};
$mail = function (string $word, string $body = '', string $extra = '') use ($domain_name, $tag): string {
	return "From: Sender <sender@example.com>\r\nTo: kept@$domain_name\r\nSubject: $word\r\nMessage-ID: <$word-$tag@example.com>\r\n$extra"
		. "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . ($body ?: "Body $word.") . "\r\n";
};
$direct = function (AsideRelay $relay, string $id, array $container = array()) use ($domain_name): string {
	file_put_contents($relay->client->dir . '/' . $id . '.direct', json_encode($container + array('recipient' => 'kept@' . $domain_name,
		'kind' => 'mail', 'nonce' => bin2hex(random_bytes(16)), 'sender' => 'peer@no-key.example', 'key_id' => 'k1', 'parts' => array())));
	file_put_contents($relay->client->dir . '/' . $id . '.meta', '{}');
	return $id;
};
$pull = function (AsideRelay $relay, ?array $drain = null): array { $relay->client->log = array(); return (new RelaySpoolConsumer($relay, $drain))->pull(); };
$row = function (AsideRelay $relay, string $id): ?RelayWaiting { return RelayWaiting::ofRelay($relay->key)[$id] ?? null; };
/** Move the clock of one row back. */
$age = function (AsideRelay $relay, string $id, array $seconds) use ($row): void {
	$r = $row($relay, $id);
	foreach ($seconds as $column => $ago) { $r->set($column, RelayWaiting::stamp(time() - $ago)); }
	$r->save();
};
$stored = function (string $word) use ($db, $domain): array {
	$q = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = ? AND iem_subject = ? ORDER BY 1');
	$q->execute(array($domain->key, $word));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};
$logged = function (string $words) use ($db, $domain): int {
	$q = $db->prepare('SELECT COUNT(*) FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ? AND iel_error_message LIKE ?');
	$q->execute(array($domain->key, '%' . $words . '%'));
	return (int)$q->fetchColumn();
};
$on_relay = function (AsideRelay $relay, string $id): bool { return (bool)glob($relay->client->dir . '/' . $id . '.{seal,direct}', GLOB_BRACE); };
/** A pull in a program of its own, which ends on $how. */
$child = function (AsideRelay $relay, string $how) use ($pair, $db): array {
	$started = microtime(true);
	$p = proc_open(array(PHP_BINARY, __FILE__, 'child', (string)$relay->key, $relay->client->dir, base64_encode(json_encode($pair)), $how),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	$result = array('exit' => proc_close($p), 'said' => $said, 'seconds' => microtime(true) - $started);
	// The database lets go of a killed program's lock a moment after it is gone.
	$held = $db->prepare("SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND classid = ? AND objid = ?");
	for ($i = 0; $i < 200; $i++, usleep(25000)) {
		$held->execute(array(RelaySpoolConsumer::PULL_LOCK_CLASS, $relay->key & 0xFFFFFFFF));
		if (!$held->fetchColumn()) { break; }
	}
	return $result;
};

// ---------------------------------------------------------------------------
section('A message on which the program dies');
$r = $new_relay();
$put($r, "100-a$tag", $mail('deadly'));
$put($r, "200-a$tag", $mail('behind'));
$child($r, "100-a$tag");
check($row($r, "100-a$tag") !== null && $row($r, "100-a$tag")->get('mrw_open') === 'cli', 'the run that died had written down which one it was on');
check(count(glob(sys_get_temp_dir() . '/joinery-relay-pull-*-' . $r->key . '-*')) === 1, 'and left its folder');
$a = $pull($r);
check(count($stored('behind')) === 1 && !$on_relay($r, "200-a$tag"), 'the next pull brings in the one behind it', json_encode($a));
check(!in_array("100-a$tag", $r->client->log, true) && (int)$row($r, "100-a$tag")->get('mrw_deaths') === 1, 'and leaves the deadly one alone for now');
check($row($r, "100-a$tag")->at('mrw_until') > time() + 60, 'it has a time for its next try');
check(!glob(sys_get_temp_dir() . '/joinery-relay-pull-*-' . $r->key . '-*'), 'the folder the dead run left is gone');
$age($r, "100-a$tag", array('mrw_until' => 1));
$child($r, "100-a$tag");
$pull($r);
check((int)$row($r, "100-a$tag")->get('mrw_deaths') === 2 && $on_relay($r, "100-a$tag"), 'twice is not yet enough');
$age($r, "100-a$tag", array('mrw_until' => 1));
$child($r, "100-a$tag");
$put($r, "300-a$tag", $mail('third'));
$a = $pull($r);
$w = $row($r, "100-a$tag");
check((int)$w->get('mrw_deaths') === 3 && $w->isAside(), 'after three deaths it is set aside', json_encode($a));
check(!$on_relay($r, "100-a$tag") && count($stored('deadly')) === 0, 'off the relay, and not opened');
check($r->client->log[0] === "300-a$tag" && count($stored('third')) === 1, 'new mail came first');
list($file, $meta) = RelaySetAside::files($w);
check(is_file($file) && (new SealedBox())->openDek(trim(file_get_contents($file)), $pair['secret']) === $mail('deadly') && is_file($meta),
	'it is kept here whole, sealed as the relay had it');
check($logged('kept sealed on this server') === 1, 'the mail log says so');
$heard = AsideEar::$heard['mailbox.relay_mail_set_aside'] ?? array();
check(count($heard) === 1 && $heard[0]['count'] === '1' && strpos($heard[0]['detail'], "100-a$tag") !== false && strpos($heard[0]['detail'], RelaySetAside::dir()) !== false,
	'the operator is told which one, and where its file is', json_encode($heard));
check((SignalBus::signals()['mailbox.relay_mail_set_aside']['notify']['audience'] ?? '') === 'superadmins', 'each of them, not only who follows the topic');
check($a['status'] === 'success' && $a['errors'] === 0 && $a['held'] === 0 && (string)$r->get('mrl_last_pull_drained_time') !== '',
	'and the pull counts the relay as emptied', json_encode($a));
check($pull($r)['seals'] === 0 && $row($r, "100-a$tag") !== null, 'nothing is left there, and the row stays');

section('It comes back from there');
check(count($stored('deadly')) === 0, 'not on the next pull');
$w->set('mrw_aside_version', '0.0.1'); $w->set('mrw_died_time', RelayWaiting::stamp(time() - 7200)); $w->save();
$pull($r);
check(count($stored('deadly')) === 1 && $row($r, "100-a$tag") === null && !is_file($file) && !is_file($meta), 'after a new release it is tried again, stored, and its files go');

$r = $new_relay();
foreach (array('100', '200') as $n) { $put($r, "$n-w$tag", null); }
$pull($r);
foreach (array('100', '200') as $n) { $w = $row($r, "$n-w$tag"); $w->set('mrw_deaths', 3); $w->set('mrw_until', RelayWaiting::stamp(time() - 1)); $w->save(); }
$pull($r);
foreach (array('100', '200') as $n) { $age($r, "$n-w$tag", array('mrw_until' => 1, 'mrw_aside_time' => 7200)); }
$age($r, "200-w$tag", array('mrw_died_time' => 1800));
$pull($r);
$tries = (int)$row($r, "100-w$tag")->get('mrw_tries');
$age($r, "200-w$tag", array('mrw_died_time' => 3700));
$pull($r);
check((int)$row($r, "100-w$tag")->get('mrw_tries') === $tries + 1 && $tries === 1, 'none is tried again within an hour of one that ended the program', $tries . ' tries');

section('A program killed by its time limit');
$c = $child($r, 'hang');
check($c['exit'] !== 0 && $c['seconds'] < 8 && strpos($c['said'], 'Maximum execution time') !== false, 'work without an end is stopped', json_encode($c));
$limit = new ReflectionMethod(RelaySpoolConsumer::class, 'workLimit');
$before = ini_get('max_execution_time');
$limit->invoke(null, 60);
$limit->invoke(null, null);
check(ini_get('max_execution_time') === $before, 'and the limit there was comes back after each message');

section('The memory of a run on the command line');
$had = ini_get('memory_limit');
$alone = new ReflectionMethod(RelaySpoolConsumer::class, 'alone');
$asked = function (): string { return (string)ini_get('memory_limit'); };
ini_set('memory_limit', '-1');
$in = $alone->invoke(new RelaySpoolConsumer($r), $asked);
$after = ini_get('memory_limit');
ini_set('memory_limit', '700M');
$own = $alone->invoke(new RelaySpoolConsumer($r), $asked);
ini_set('memory_limit', (string)$had);
check($in === RelaySpoolConsumer::RUN_MEMORY && $after === '-1', 'without a limit it gets one for the pull, and only for that', json_encode(array($in, $after)));
check($own === '700M', 'a limit that is set stays', $own);

section('A page on which Check mail died');
$r = $new_relay();
$put($r, "100-b$tag", $mail('bigpage'));
$child($r, "100-b$tag");
$w = $row($r, "100-b$tag"); $w->set('mrw_open', 'web'); $w->save();
$pull($r);
check(count($stored('bigpage')) === 1 && $row($r, "100-b$tag") === null, 'is no strike: the timed pull stores it at once');

section('Two relays');
$one = $new_relay(); $two = $new_relay();
foreach (array($one, $two) as $x) { $put($x, "100-c$tag", null); }
$pull($one);
check($row($one, "100-c$tag") !== null && $row($two, "100-c$tag") === null, 'the same number on another relay is another message');
check(RelayWaiting::counts($one->key)['mail'] === 1 && RelayWaiting::counts($two->key)['mail'] === 0, 'and is counted there');

// ---------------------------------------------------------------------------
section('A message that fails every time');
$r = $new_relay();
$put($r, "100-d$tag", 'x');
file_put_contents($r->client->dir . '/100-d' . $tag . '.seal', (new SealedBox())->sealDek('x', (new SealedBox())->generateKeypair()['public'])); // no key here opens it
$a = $pull($r);
check($a['errors'] === 1 && $on_relay($r, "100-d$tag"), 'stays on the relay at first', json_encode($a));
$age($r, "100-d$tag", array('mrw_until' => 1, 'mrw_failed_time' => 90000));
$w = $row($r, "100-d$tag"); $w->set('mrw_tries', 8); $w->save();
$db->prepare('UPDATE iel_inbound_email_logs SET iel_relay_spool_id = NULL WHERE iel_ied_inbound_email_domain_id = ?')->execute(array($domain->key));
// This session's own mail log, empty: this site may have had other relay mail today.
$db->exec('CREATE TEMP TABLE iel_inbound_email_logs (LIKE public.iel_inbound_email_logs INCLUDING DEFAULTS)');
$pull($r);
check($on_relay($r, "100-d$tag") && !$row($r, "100-d$tag")->isAside(), 'after a day it still waits when no other mail came in: the fault may be here');
for ($i = 1; $i <= 3; $i++) {
	$put($r, "15$i-d$tag", 'x');
	copy($r->client->dir . '/100-d' . $tag . '.seal', $r->client->dir . "/15$i-d$tag.seal");
	$pull($r);
	$age($r, "15$i-d$tag", array('mrw_until' => 1, 'mrw_failed_time' => 86400 * ($i + 1) - 3600));
	$w = $row($r, "15$i-d$tag"); $w->set('mrw_tries', 8); $w->save();
}
$a = $pull($r);
check($row($r, "151-d$tag")->isAside() === false && $row($r, "152-d$tag")->isAside() === false && $row($r, "153-d$tag")->isAside() && !$on_relay($r, "153-d$tag"),
	'after three days it is set aside all the same: failing mail that fills the relay lets no other in', json_encode($a));
$db->exec('DROP TABLE pg_temp.iel_inbound_email_logs');
foreach (array("151-d$tag", "152-d$tag") as $id) { array_map('unlink', glob($r->client->dir . '/' . $id . '.*')); }
$age($r, "100-d$tag", array('mrw_until' => 1));
$put($r, "200-d$tag", $mail('well'));
$a = $pull($r);
check(count($stored('well')) === 1 && $row($r, "100-d$tag")->isAside() && !$on_relay($r, "100-d$tag"), 'when other mail does, it is set aside', json_encode($a));
list($file) = RelaySetAside::files($row($r, "100-d$tag"));
$age($r, "100-d$tag", array('mrw_aside_time' => 31 * 86400));
$pull($r);
check(!is_file($file) && $row($r, "100-d$tag") === null, 'and deleted after thirty days');

section('No room to keep it here');
$r = $new_relay();
$put($r, "100-e$tag", null);
$pull($r);
$w = $row($r, "100-e$tag"); $w->set('mrw_deaths', 3); $w->set('mrw_until', RelayWaiting::stamp(time() - 1)); $w->save();
DiskSpace::readWith(function () { return 1000; });
$pull($r);
DiskSpace::readWith(null);
check($on_relay($r, "100-e$tag") && !$row($r, "100-e$tag")->isAside() && !glob($work . '/aside/' . $r->key . '-*'), 'it stays on the relay, and no half file is left');

section('What is kept in the clear');
$r = $new_relay();
file_put_contents($work . '/x.seal', 'sealed'); file_put_contents($work . '/x.meta', json_encode(array('key_kind' => 'user', 'envelope_sender' => 'who@example.com', 'recipient' => 'a@b.example')));
$w = new RelayWaiting(NULL);
$w->set('mrw_mrl_mailbox_relay_id', $r->key); $w->set('mrw_spool_id', "100-f$tag"); $w->set('mrw_kind', 'seal'); $w->save();
RelaySetAside::keep($w, $work . '/x.seal', $work . '/x.meta');
list($file, $meta) = RelaySetAside::files($w);
check(strpos(file_get_contents($meta), 'who@example.com') === false && strpos(file_get_contents($meta), 'a@b.example') !== false,
	'of mail sealed to its owner, not who sent it');
check((fileperms($file) & 0777) === 0600, 'the files are for the site alone');
RelaySetAside::drop($w);

// ---------------------------------------------------------------------------
section('Mail that waits for this site');
$r = $new_relay();
$put($r, "100-g$tag", $mail('capped'));
harness_set_setting_mem('mailbox_max_per_window', '1');
$a = $pull($r);
check($a['held'] === 1 && $a['errors'] === 0 && $row($r, "100-g$tag")->get('mrw_why') === RelayWaiting::WHY_SITE, 'an hourly limit holds it', json_encode($a));
check(strpos((string)$row($r, "100-g$tag")->get('mrw_reason'), 'cap') !== false && (int)$row($r, "100-g$tag")->get('mrw_tries') === 0, 'with the reason, and no strike', json_encode($row($r, "100-g$tag")->export_as_array()));
$age($r, "100-g$tag", array('mrw_create_time' => 40 * 86400, 'mrw_until' => 1));
$pull($r);
$until = $row($r, "100-g$tag")->at('mrw_until') - time();
check($on_relay($r, "100-g$tag") && $until > 500 && $until <= 600, 'however long it waits, it is asked for again within ten minutes', $until . ' s');
harness_set_setting_mem('mailbox_max_per_window', '100000');
$age($r, "100-g$tag", array('mrw_until' => 1));
$pull($r);
check(count($stored('capped')) === 1 && !$on_relay($r, "100-g$tag"), 'and comes in when the limit is over');

section('Whose fault a refused message is');
class AsideRouter extends InboundEmailRouter {
	public $state;
	public $only = null;    // the one address it refuses for; null for all
	public $whole = false;  // the database's own words, not the store's
	public function storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth = null, $content_spam = null, array $options = array()) {
		if ($this->only !== null && strtolower($envelope_recipient) !== $this->only) {
			return parent::storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam, $options);
		}
		$e = new PDOException('made up: ' . $this->state);
		$e->errorInfo = array(substr($this->state, 0, 5), 7, 'made up');
		throw $this->whole ? $e : new RuntimeException('could not store', 0, $e);
	}
}
foreach (array('53100' => RelayWaiting::WHY_SITE, '22021' => RelayWaiting::WHY_MAIL) as $state => $why) {
	$r = $new_relay();
	$put($r, "100-q$tag", $mail('refused'));
	$consumer = new RelaySpoolConsumer($r);
	$router = new AsideRouter();
	$router->state = (string)$state;
	(new ReflectionProperty(RelaySpoolConsumer::class, 'router'))->setValue($consumer, $router);
	$consumer->pull();
	$w = $row($r, "100-q$tag");
	check($w->get('mrw_why') === $why && (int)$w->get('mrw_tries') === ($why === RelayWaiting::WHY_MAIL ? 1 : 0) && strpos((string)$w->get('mrw_reason'), 'could not store') !== false,
		$why === RelayWaiting::WHY_SITE ? 'a database out of room is this site\'s' : 'a text it does not take is the message\'s', json_encode($w->export_as_array()));
}

section('What is written down of an error');
$r = $new_relay();
$put($r, "100-r$tag", $mail('quoted'));
$consumer = new RelaySpoolConsumer($r);
$router = new AsideRouter();
$router->state = "23502 null value in \u{425}\u{43e}\u{440}\u{43e}\u{448}\u{43e}, \u{445}\u{43e}\u{440}\u{43e}\u{448}\u{43e}\nDETAIL:  Failing row contains (7, private words).";
$router->whole = true;
(new ReflectionProperty(RelaySpoolConsumer::class, 'router'))->setValue($consumer, $router);
$consumer->pull();
$said = (string)$row($r, "100-r$tag")->get('mrw_reason');
check(substr($said, -12) === "\u{445}\u{43e}\u{440}\u{43e}\u{448}\u{43e}" && strpos($said, 'private words') === false, 'its first line, not the row the database quotes', $said);

section('An address that reaches two mailboxes here');
foreach (array('first', 'second') as $name) {
	$a = new InboundEmailAlias(NULL);
	$a->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
	$a->set('iea_alias', $name);
	$a->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$a->set('iea_is_enabled', true);
	$a->prepare();
	$a->save();
}
$a = new InboundEmailAlias(NULL);
$a->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
$a->set('iea_alias', 'both');
$a->set('iea_delivery_mode', 'forward');
$a->set('iea_destinations', "first@$domain_name, second@$domain_name");
$a->set('iea_is_enabled', true);
$a->prepare();
$a->save();
$r = $new_relay();
$put($r, "100-s$tag", $mail('twoboxes'), array('recipient' => 'both@' . $domain_name));
$consumer = new RelaySpoolConsumer($r);
$router = new AsideRouter();
$router->state = '53100';
$router->only = 'second@' . $domain_name;
(new ReflectionProperty(RelaySpoolConsumer::class, 'router'))->setValue($consumer, $router);
$consumer->pull();
check(count($stored('twoboxes')) === 1 && $on_relay($r, "100-s$tag"), 'when one of them cannot store it, the message stays on the relay', json_encode($row($r, "100-s$tag")?->export_as_array()));
$age($r, "100-s$tag", array('mrw_until' => 1));
$pull($r);
check(count($stored('twoboxes')) === 2 && !$on_relay($r, "100-s$tag"), 'and the next pull brings it to the other, once to each', count($stored('twoboxes')) . ' stored');

section('Text the database does not take');
$r = $new_relay();
$raw = "From: s@example.com\r\nTo: kept@$domain_name\r\nSubject: odd\r\nMessage-ID: <odd-$tag@example.com>\r\nContent-Type: multipart/mixed\r\n\r\nno border \xff\xfe\x80 here\r\n";
$put($r, "100-h$tag", $raw);
$words = ''; // each an address the index keeps three times: whole, its host, its path
for ($i = 100000; strlen($words) < 499000; $i++) { $words .= 'q' . $i . '.zz/w' . $i . ' '; }
$two_parts = "From: s@example.com\r\nTo: kept@$domain_name\r\nSubject: words\r\nMessage-ID: <words-$tag@example.com>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"bb\"\r\n\r\n"
	. "--bb\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . wordwrap(substr($words, 0, 249000), 900, "\r\n") . "\r\n--bb\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n<p>"
	. wordwrap(substr($words, 249000), 900, "\r\n") . "</p>\r\n--bb--\r\n";
$put($r, "200-h$tag", $two_parts);
$a = $pull($r);
check(count($stored('odd')) === 1 && $a['held'] + $a['errors'] === 0, 'letters of no alphabet are stored as text', json_encode($a));
$m = $stored('words');
check(count($m) === 1, 'so is a message with more different words than the search index holds');
$m = $m[0] ?? array('iem_body_plain' => '', 'iem_body_html' => '', 'iem_inbound_email_message_id' => 0);
if (strpos($m['iem_body_plain'], 'could not be stored whole') === false) {
	check(false, 'the message was too small to be refused: the case tests nothing');
} else {
	check(mb_strlen($m['iem_body_plain']) < 60300 && strpos($m['iem_body_html'], 'could not be stored whole') !== false, 'its text is cut and says so');
	check((new InboundEmailMessage((int)$m['iem_inbound_email_message_id'], TRUE))->getRawMessage() === $two_parts, 'and the original is kept, byte for byte');
}

section('A message without a Message-ID');
$r = $new_relay();
$put($r, "100-i$tag", str_replace("Message-ID: <noid-$tag@example.com>\r\n", '', $mail('noid')));
$router = new InboundEmailRouter();
$router->nowRouting("100-i$tag");
$router->processEmail(str_replace("Message-ID: <noid-$tag@example.com>\r\n", '', $mail('noid')), 'kept@' . $domain_name, null);
check(($stored('noid')[0]['iem_relay_spool_id'] ?? '') === "100-i$tag", 'carries the relay\'s number from its first moment');
$pull($r);
check(count($stored('noid')) === 1 && !$on_relay($r, "100-i$tag"), 'so a run that died after storing it does not store it twice');

// ---------------------------------------------------------------------------
section('A confirmation that got lost');
$r = $new_relay();
$put($r, "100-j$tag", $mail('lostack'));
$direct($r, "050-j$tag");
$r->client->refuse_ack = true;
$a = $pull($r);
check($a['status'] === 'error' && $a['reached'] === false && $row($r, "100-j$tag")->get('mrw_why') === RelayWaiting::WHY_STORED, 'is written down', json_encode($a));
check(!in_array("050-j$tag", $r->client->log, true), 'and no Direct delivery is begun behind it');
$r->client->refuse_ack = false;
$pull($r);
check($r->client->log[0] === 'ack' && !in_array("100-j$tag", $r->client->log, true) && !$on_relay($r, "100-j$tag") && count($stored('lostack')) === 1,
	'the next pull confirms first, and fetches nothing twice', json_encode($r->client->log));

$r = $new_relay();
$put($r, "100-t$tag", null);
$pull($r);
$w = $row($r, "100-t$tag"); $w->set('mrw_deaths', 3); $w->set('mrw_until', RelayWaiting::stamp(time() - 1)); $w->save();
$r->client->refuse_ack = true;
$pull($r);
list($file) = RelaySetAside::files($row($r, "100-t$tag"));
check($row($r, "100-t$tag")->isAside() && $on_relay($r, "100-t$tag") && is_file($file), 'so is that of one set aside: it is here and still on the relay');
$r->client->refuse_ack = false;
$pull($r);
check(!$on_relay($r, "100-t$tag") && $r->client->log === array('ack') && is_file($file) && $row($r, "100-t$tag") !== null,
	'the next pull only confirms it, and its file stays', json_encode($r->client->log));

$r = $new_relay();
for ($i = 100; $i < 152; $i++) { $put($r, "$i-x$tag", 'x', array('recipient' => 'nobody')); }
$pull($r);
check(array_search('ack', $r->client->log, true) === 50 && array_count_values($r->client->log)['ack'] === 2, 'fifty-two are confirmed in two groups, the first after fifty');

section('What the relay does not hand over');
$r = $new_relay();
foreach (array("100-k$tag", "200-k$tag") as $id) { $put($r, $id, $mail('k' . $id)); }
$r->client->fail["100-k$tag"] = array(RelayClient::FAIL_HTTP, 429);
$a = $pull($r);
check($a['status'] === 'error' && $row($r, "100-k$tag") === null, 'asked to go slower, the pull ends and holds nothing against the message', json_encode($a));
$r->client->fail = array();
$r->client->sizes["100-k$tag"] = 999999;
$a = $pull($r);
check($a['status'] === 'error' && $row($r, "100-k$tag")->get('mrw_why') === RelayWaiting::WHY_SITE && (int)$row($r, "100-k$tag")->get('mrw_tries') === 0,
	'a file that is not whole here is never opened', json_encode($a));
$pull($r);
check(count($stored("k200-k$tag")) === 1 && $on_relay($r, "100-k$tag"), 'and the next pull goes past it');
unlink($r->client->dir . '/100-k' . $tag . '.seal'); unlink($r->client->dir . '/100-k' . $tag . '.meta');
$pull($r);
check($row($r, "100-k$tag") === null, 'one that is gone from the relay is forgotten');

// ---------------------------------------------------------------------------
section('Joinery Direct deliveries');
DirectCapability::resetForTests();
$dns = new class {
	public $asked = 0;
	public $answers = true;
	public function getRecords($name, $type) {
		$this->asked++;
		if (!$this->answers) { throw new DnsLookupException('made up: down'); }
		// A sender that does use Direct, and whose key of these deliveries is not there any more.
		return $type === DNS_SRV ? array(array('target' => 'direct.' . $name, 'port' => 443, 'pri' => 0, 'weight' => 5))
			: array(array('txt' => 'v=joinery1; k=other; p=' . base64_encode(str_repeat('k', 32))));
	}
};
DnsResolver::setBackend($dns);
$r = $new_relay();
for ($i = 0; $i < 30; $i++) { $direct($r, sprintf('1%02d-l', $i) . $tag, array('sender' => 'peer@nokey-' . $tag . '.example')); }
$put($r, "900-l$tag", $mail('ordinary'));
$a = $pull($r);
check($r->client->log[0] === "900-l$tag" && count($stored('ordinary')) === 1, 'come after the mail', json_encode(array_slice($r->client->log, 0, 3)));
check($a['held'] === 30 && $a['held_direct'] === 30 && $a['errors'] === 0, 'without their sender\'s key they wait', json_encode($a));
check($dns->asked > 0 && $dns->asked <= 4, 'thirty of one sender ask DNS once', $dns->asked . ' questions');
check($pull($r)['seals'] === 30 && $r->client->log === array(), 'and are not fetched again before their time');
$turn = function (string $id, int $days) use ($r, $age, $pull): void {
	DirectCapability::resetForTests();
	$age($r, $id, array('mrw_create_time' => $days * 86400, 'mrw_until' => 1));
	$pull($r);
};
$turn("100-l$tag", 2);
check($on_relay($r, "100-l$tag"), 'two days later still');
$dns->answers = false;
$turn("100-l$tag", 4);
check($on_relay($r, "100-l$tag"), 'nor does one end then while DNS does not answer');
foreach (array("300-l$tag" => 29, "400-l$tag" => 31) as $id => $days) {
	$direct($r, $id, array('sender' => 'peer@silent-' . $tag . '.example', 'received_utc' => gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400)));
}
$pull($r);
$turn("300-l$tag", 29);
$turn("400-l$tag", 31);
check($on_relay($r, "300-l$tag") && !$on_relay($r, "400-l$tag") && $logged('The DNS of silent-' . $tag) === 1,
	'DNS that never answers ends one after thirty days, with a line in the mail log');
array_map('unlink', glob($r->client->dir . '/300-l' . $tag . '.*'));
$dns->answers = true;
$turn("100-l$tag", 4);
check(!$on_relay($r, "100-l$tag") && $row($r, "100-l$tag") === null && $logged('nokey-' . $tag) === 1, 'after three days without the key it ends, with a line in the mail log');
foreach (array("500-l$tag" => 29, "600-l$tag" => 31) as $id => $days) {
	$direct($r, $id, array('kind' => 'no_such_kind', 'received_utc' => gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400)));
}
$pull($r);
check($on_relay($r, "500-l$tag") && $row($r, "500-l$tag")->get('mrw_why') === RelayWaiting::WHY_NAME, 'a kind not served here waits');
check(!$on_relay($r, "600-l$tag") && $logged('held for 30 days ended unread: This kind') === 1, 'and ends after thirty days like mail for a domain switched off, with a line in the mail log');
$r = $new_relay();
foreach (array('100', '200', '300') as $n) { $direct($r, "$n-u$tag", array('sender' => "peer@slow$n-$tag.example")); }
$pull($r);
foreach (array('100' => 10, '200' => 30, '300' => 20) as $n => $ago) { $age($r, "$n-u$tag", array('mrw_until' => $ago)); }
$direct($r, "400-u$tag");
$pull($r);
check($r->client->log === array("400-u$tag", "200-u$tag", "300-u$tag", "100-u$tag"), 'a new one comes before those that waited, and of these the one due longest', json_encode($r->client->log));
$r = $new_relay();
foreach (array('100', '200') as $n) { $put($r, "$n-v$tag", null); }
$pull($r);
foreach (array('100' => 10, '200' => 20) as $n => $ago) { $age($r, "$n-v$tag", array('mrw_until' => $ago)); }
$pull($r);
check($r->client->log === array("200-v$tag", "100-v$tag"), 'and so it is with mail', json_encode($r->client->log));
DnsResolver::clearBackend();
DirectCapability::resetForTests();

// ---------------------------------------------------------------------------
section('A relay update');
$drain = new ReflectionMethod('RelayRolloutPayload', 'drainOnce');
$payload = (new ReflectionClass('RelayRolloutPayload'))->newInstanceWithoutConstructor();
$r = $new_relay();
$put($r, "100-m$tag", null);
$direct($r, "200-m$tag", array('kind' => 'no_such_kind'));
$a = $drain->invoke($payload, new RelaySpoolConsumer($r));
check($a['held'] === 0 && $a['stuck'] === 0 && $a['failed'] === '' && !$on_relay($r, "100-m$tag") && !$on_relay($r, "200-m$tag"),
	'is not stopped by what fails or by Direct deliveries: they are kept here', json_encode($a));
check($drain->invoke($payload, new RelaySpoolConsumer($r))['empty'] === true, 'and the relay is empty then');
$other = new PDO('pgsql:host=localhost dbname=' . $db->query('SELECT current_database()')->fetchColumn(),
	Globalvars::get_instance()->get_setting('dbusername'), Globalvars::get_instance()->get_setting('dbpassword'));
$other->query('SELECT pg_advisory_lock(' . RelaySpoolConsumer::PULL_LOCK_CLASS . ', ' . (int)$r->key . ')');
$a = $drain->invoke($payload, new RelaySpoolConsumer($r));
$threw = false;
try { (new RelaySpoolConsumer($r))->setRestAside(); } catch (RelayClientException $e) { $threw = true; }
check(strpos($a['failed'], 'another pull') !== false && $threw, 'while another pull runs it tries again later', json_encode($a));
$other = null;
usleep(200000);
$put($r, "300-m$tag", $mail('off'), array('recipient' => 'kept@gone-' . $tag . '.example'));
$a = $drain->invoke($payload, new RelaySpoolConsumer($r));
check($a['held'] === 1 && $on_relay($r, "300-m$tag"), 'mail for a domain that is switched off stops it', json_encode($a));
check(strpos(RelayWaiting::sentences(RelayWaiting::counts($r->key)), 'domain that is disabled') !== false
	&& strpos(RelayWaiting::sentences(RelayWaiting::counts($r->key)), 'kept sealed on this server') !== false, 'and the page says why each waits');

section('A slot that moved');
$r = $new_relay();
$put($r, "100-n$tag", null);
$pull($r);
$r->set('mrl_identity_fingerprint', 'pin-new');
$r->set('mrl_drain_public_ip', '192.0.2.9');
$r->set('mrl_drain_identity_fingerprint', 'pin-' . $r->key);
$there = $r->client->dir;
$r->client->dir = $work . '/empty'; @mkdir($r->client->dir);
$pull($r);
check($row($r, "100-n$tag") !== null, 'the new machine\'s empty listing does not make it forget what waits on the old one');
$r->client->dir = $there;
$pull($r);
check($row($r, "100-n$tag")->get('mrw_shard') === 'pin-new' && (int)$row($r, "100-n$tag")->get('mrw_tries') === 1, 'and a message met on another machine keeps its record');

harness_finish();
