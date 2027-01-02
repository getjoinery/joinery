<?php
/** @joinery-test
 * name: relay_spool_hold
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Relay spool hold/age-out outcomes (specs/mailbox_data_loss_fixes.md, Fixes 6/7).
 *
 * The pull consumer must not delete recoverable mail. ingestOne classifies each
 * blob into an outcome; the pull loop acks everything EXCEPT 'hold'. This test
 * drives ingestOne directly (via reflection — it is a private step of the pull)
 * against staged .seal/.meta pairs and asserts the classification:
 *
 *  - empty/malformed recipient      → 'unroutable' (genuinely undeliverable, ack-drop)
 *  - disabled/missing domain, recent → 'hold'       (leave on relay for recovery)
 *  - disabled/missing domain, old    → 'aged_out'   (past grace window, ack-drop)
 *  - relay-sealed blob, no owner, recent → 'hold'       (Fix 7 — never an invisible row)
 *
 * Plus the half-acked-entry outcomes (consumer 1.9): an entry whose .meta an
 * older joinery-ack deleted (it removed only .seal + .meta, so acked .direct
 * artifacts stayed behind) must RESOLVE — dedup for an already-stored .seal,
 * normal classification for a .direct (its container is self-describing) —
 * instead of throwing "missing .meta" on every pull forever.
 *
 * And the pull around it, against a relay played by a stub: held entries stay at
 * the head of the relay's listing, so they must not use up the run's limit (mail
 * behind them would never be collected), and a run must still end: at its limit
 * of taken entries, at its deadline, and on a listing that does not move on.
 * Entries that are held, that fail, or that the relay does not hand over step
 * aside, and are not fetched again until their wait is over (B435).
 *
 * Run: php plugins/mailbox/tests/relay_spool_hold_test.php  (schema synced).
 *
 * @version 1.5 - what waits stands in RelayWaiting; new mail comes before what waits (the rest of that: relay_steps_aside_test)
 * @version 1.4 - failing entries do not hide the mail behind them
 * @version 1.3 - the pull reads past held entries, and ends
 * @version 1.2 - the stage is harness_scratch_dir(), removed however the run ends
 * @version 1.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelaySpoolConsumer.php'));

/** A relay that is not one: its spool is an array, and nothing is saved. */
class HoldStubRelay extends MailboxRelay {
	public $client;
	public function usesRelayApi(): bool { return true; }
	public function withApi(callable $fn) { return $fn($this->client); }
	public function save($debug = false) { return true; }
}
class HoldStubClient extends RelayClient {
	public $spool = array();      // id => meta
	public $stuck = false;        // the listing ignores `after`
	public $fail_on = null;       // the id whose fetch fails
	public $fail_class = self::FAIL_REFUSED;
	public $fetched = array();    // every id whose artifact was asked for
	public $staged_most = 0;      // the most files ever staged at once
	public function spoolList(string $after = '', int $limit = 200): array {
		ksort($this->spool, SORT_STRING);
		$ids = array();
		foreach (array_map('strval', array_keys($this->spool)) as $id) {
			if ($this->stuck || $after === '' || strcmp($id, $after) > 0) { $ids[] = $id; }
		}
		return array('entries' => array_map(function ($id) { return array('id' => $id, 'kind' => is_array($this->spool[$id]) ? ($this->spool[$id]['listed_as'] ?? 'seal') : 'seal', 'size' => strlen(is_array($this->spool[$id]) ? ($this->spool[$id]['container'] ?? 'BLOB') : 'BLOB')); }, array_slice($ids, 0, $limit)),
			'more' => $this->stuck || count($ids) > $limit);
	}
	public function spoolFetch(string $id, string $kind, string $dest_path): int {
		if ($kind !== 'meta') { $this->fetched[] = $id; }
		if ($kind === 'meta' && is_array($this->spool[$id]) && !empty($this->spool[$id]['torn'])) { throw new RelayClientException(self::FAIL_HTTP, 'harnesstest: no such file', 404); }
		if ($id === $this->fail_on) { throw new RelayClientException($this->fail_class, 'harnesstest: gone'); }
		$bytes = $kind === 'meta' ? json_encode($this->spool[$id]) : (is_array($this->spool[$id]) ? ($this->spool[$id]['container'] ?? 'BLOB') : 'BLOB');
		file_put_contents($dest_path, $bytes);
		$this->staged_most = max($this->staged_most, count(glob(dirname($dest_path) . '/*')));
		return strlen($bytes);
	}
	public function spoolAck(array $ids): int {
		foreach ($ids as $id) { unset($this->spool[$id]); }
		return count($ids);
	}
}

class RelaySpoolHoldTest {
	private $db;
	private $suffix;
	private $disabled_domain_id;
	private $stage;
	private $consumer;
	private $ingest; // ReflectionMethod

	function __construct() { $this->db = DbConnector::get_instance()->get_db_link(); }

	function run() {
		section('Relay spool hold / age-out outcomes');
		try {
			$this->setUp();
			$this->testUnroutable();
			$this->testDisabledDomainHolds();
			$this->testDisabledDomainAgesOut();
			$this->testRelaySealedOwnerlessHolds();
			$this->testStoredSealDedupsWithoutMeta();
			$this->testDirectNeedsNoMeta();
			$this->testPullReadsPastHeld();
			$this->testPullEnds();
			$this->testFailingStepAside();
			$this->testWaitingDirectIsNotFetchedAgain();
		} catch (\Throwable $e) {
			check(false, 'EXCEPTION', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
		} finally {
			$this->tearDown();
		}
	}

	private function setUp() {
		$this->suffix = substr(md5(uniqid('rsh', true)), 0, 8);

		// A domain that exists but is DISABLED — the "temporarily/accidentally
		// disabled" case whose still-sealed mail must be held, not deleted.
		$d = new InboundEmailDomain(NULL);
		$d->set('ied_domain', 'rsh-off-' . $this->suffix . '.example');
		$d->set('ied_is_enabled', false);
		$d->save();
		$this->disabled_domain_id = intval($d->key);

		// The run's own scratch, removed whole when the run ends (however it ends).
		$this->stage = harness_scratch_dir('relay_spool_hold');

		// ingestOne never touches $this->relay on the hold/unroutable branches, so
		// an unsaved relay is enough to construct the consumer.
		$this->consumer = new RelaySpoolConsumer(new MailboxRelay(NULL));
		$ref = new ReflectionMethod(RelaySpoolConsumer::class, 'ingestOne');
		$this->ingest = $ref;
		echo (php_sapi_name() === 'cli' ? '' : '<br>') . '  fixtures ready (suffix ' . $this->suffix . ")\n";
	}

	/** Stage a .seal/.meta pair and return [seal_path, meta_path, spool_id]. */
	private function stagePair(array $meta, string $seal_body = 'SEALEDBLOB'): array {
		$spool_id = '1700000000-' . bin2hex(random_bytes(4));
		$seal = $this->stage . '/' . $spool_id . '.seal';
		$metap = $this->stage . '/' . $spool_id . '.meta';
		file_put_contents($seal, $seal_body);
		file_put_contents($metap, json_encode($meta));
		return array($seal, $metap, $spool_id);
	}

	private function outcome(array $meta): string {
		list($seal, $metap, $spool_id) = $this->stagePair($meta);
		return (string)$this->ingest->invoke($this->consumer, $seal, $metap, $spool_id);
	}

	/** A relay holding $held entries that must stay there, then $taken that go (no recipient: dropped). */
	private function stubRelay(int $held, int $taken): HoldStubRelay {
		$client = (new ReflectionClass('HoldStubClient'))->newInstanceWithoutConstructor();
		for ($i = 0; $i < $held + $taken; $i++) {
			$client->spool[sprintf('17000000%04d-ab', $i)] = array('key_kind' => 'transport', 'received_utc' => gmdate('Y-m-d\TH:i:s\Z'),
				'recipient' => $i < $held ? 'anyone@rsh-off-' . $this->suffix . '.example' : '');
		}
		$relay = new HoldStubRelay(NULL);
		$relay->key = --$this->relay_key; // no relay row has such a number
		$relay->client = $client;
		$relay->set('mrl_public_ip', '192.0.2.1');
		return $relay;
	}

	private function testPullReadsPastHeld() {
		section('Held entries do not use up the run');
		$relay = $this->stubRelay(5, 3);
		$r = (new RelaySpoolConsumer($relay))->pull(2);
		check($r['status'] === 'success' && $r['held'] === 5 && $r['acked'] === 2, 'a run of two reads past five held entries and takes two',
			json_encode($r));
		check(count($relay->client->spool) === 6, 'the held ones and the one past the limit stay on the relay', count($relay->client->spool) . ' left');
		check((string)$relay->get('mrl_last_pull_drained_time') === '', 'a run that stopped at its limit does not say it saw everything');
		check($relay->client->staged_most <= 2, 'one entry is staged at a time', $relay->client->staged_most . ' files');
		$r = (new RelaySpoolConsumer($relay))->pull(2);
		check($r['held'] === 5 && $r['acked'] === 1 && count($relay->client->spool) === 5, 'the next run takes the rest', json_encode($r));
		check((string)$relay->get('mrl_last_pull_drained_time') !== '' && intval($relay->get('mrl_last_pull_held')) === 5,
			'and saw everything: five held, nothing unread');

		// More than one page of them.
		$relay = $this->stubRelay(RelaySpoolConsumer::LIST_PAGE + 5, 1);
		$r = (new RelaySpoolConsumer($relay))->pull(1);
		check($r['held'] === RelaySpoolConsumer::LIST_PAGE + 5 && $r['acked'] === 1, 'an entry behind a whole page of held ones is taken', json_encode($r));
	}

	private function testPullEnds() {
		section('A run ends');
		$relay = $this->stubRelay(5, 1);
		$r = (new RelaySpoolConsumer($relay))->pull(500, microtime(true) - 1);
		check($r['seals'] === 1 && $r['status'] === 'success', 'past its deadline it stops after the entry in hand', json_encode($r));
		check((string)$relay->get('mrl_last_pull_drained_time') === '', 'and does not say it saw everything');

		$relay = $this->stubRelay(3, 0);
		$relay->client->stuck = true;
		$r = (new RelaySpoolConsumer($relay))->pull(500, microtime(true) + 5);
		check($r['seals'] === 6 && (string)$relay->get('mrl_last_pull_drained_time') === '',
			'a listing that starts over is not followed round again', json_encode($r));

		$relay = $this->stubRelay(0, 4);
		$relay->client->fail_on = '170000000002-ab';
		$r = (new RelaySpoolConsumer($relay))->pull();
		check($r['status'] === 'error' && $r['acked'] === 2 && count($relay->client->spool) === 2 && strpos($r['message'], 'relay API pull failed') === 0,
			'when the relay goes away half way, what came before is kept and acked', json_encode($r));
		check((string)$relay->get('mrl_last_pull_time') === '', 'and the pull does not count as one that worked');
	}

	/** Every wait over: the clock moved past it. */
	private function endWaits(HoldStubRelay $relay): void {
		foreach (RelayWaiting::ofRelay($relay->key) as $row) {
			$row->set('mrw_until', RelayWaiting::stamp(time() - 1));
			$row->save();
		}
	}

	private function testFailingStepAside() {
		section('Failing entries step aside (B435)');

		// Three that throw every time (a sidecar nothing can read), then two that go.
		$relay = $this->stubRelay(0, 5);
		$ids = array_map('strval', array_keys($relay->client->spool));
		foreach (array_slice($ids, 0, 3) as $id) { $relay->client->spool[$id] = 'not a sidecar'; }
		$r = (new RelaySpoolConsumer($relay))->pull(2);
		check($r['errors'] === 3 && $r['acked'] === 2 && count($relay->client->spool) === 3,
			'a run of two reads past three failing entries and takes the two behind them', json_encode($r));
		check((string)$relay->get('mrl_last_pull_drained_time') === '', 'and does not say it saw everything');

		$relay->client->fetched = array();
		$relay->client->spool['170000000009-ab'] = array('key_kind' => 'transport', 'recipient' => '', 'received_utc' => gmdate('Y-m-d\TH:i:s\Z'));
		$r = (new RelaySpoolConsumer($relay))->pull(2);
		check($relay->client->fetched === array('170000000009-ab') && $r['acked'] === 1,
			'the next run leaves them alone and takes the new one', json_encode($relay->client->fetched));
		check($r['seals'] === 4 && $r['errors'] === 3 && (string)$relay->get('mrl_last_pull_drained_time') === ''
			&& strpos($r['message'], '3 of them left for a later try') !== false,
			'and still counts them: they are on the relay', json_encode($r));

		// Their wait over, they are tried again; one is readable by then.
		$this->endWaits($relay);
		$relay->client->spool[$ids[0]] = array('key_kind' => 'transport', 'recipient' => '', 'received_utc' => gmdate('Y-m-d\TH:i:s\Z'));
		$relay->client->fetched = array();
		$r = (new RelaySpoolConsumer($relay))->pull();
		$rows = RelayWaiting::ofRelay($relay->key);
		check(count($relay->client->fetched) === 3 && $r['acked'] === 1 && $r['errors'] === 2, 'after their wait they are tried again', json_encode($r));
		check(array_map('strval', array_keys($rows)) === array($ids[1], $ids[2]) && (int)$rows[$ids[1]]->get('mrw_tries') === 2
			&& $rows[$ids[1]]->at('mrw_until') >= time() + 200,
			'one that was read is forgotten, the others wait longer', json_encode(array_keys($rows)));

		// An entry the relay does not hand over ends that pull, and not the next one.
		$relay = $this->stubRelay(0, 3);
		$relay->client->fail_on = '170000000001-ab';
		$relay->client->fail_class = RelayClient::FAIL_HTTP;
		$r = (new RelaySpoolConsumer($relay))->pull();
		check($r['status'] === 'error' && $r['acked'] === 1, 'an entry the relay does not hand over ends the pull', json_encode($r));
		$r = (new RelaySpoolConsumer($relay))->pull();
		check($r['acked'] === 1 && $r['held'] + $r['errors'] === 1 && count($relay->client->spool) === 1, 'the next pull reads past it', json_encode($r));
	}

	/** A Direct delivery that waits says what for in its small file: the delivery itself is fetched once. */
	private function testWaitingDirectIsNotFetchedAgain() {
		section('A Direct delivery that waits is fetched once');
		$says = array('kind' => 'mail', 'recipient' => 'nobody@rsh-none-' . $this->suffix . '.example', 'received_utc' => gmdate('c'));
		$entry = array('listed_as' => 'direct', 'envelope_sender' => 'peer@remote.example', 'size' => 4,
			'container' => json_encode($says + array('sender' => 'peer@remote.example', 'nonce' => bin2hex(random_bytes(16)), 'key_id' => 'k1'))) + $says;
		$relay = $this->stubRelay(0, 0);
		$relay->client->spool = array('1700000401-aa' => $entry, '1700000402-bb' => array('torn' => true) + $entry);
		$reasons = function () use ($relay): array {
			return array_map(function ($row) { return $row->get('mrw_why') . ': ' . $row->get('mrw_reason'); }, RelayWaiting::ofRelay($relay->key));
		};
		$r = (new RelaySpoolConsumer($relay))->pull();
		$before = $reasons();
		check(count($relay->client->fetched) === 2 && $r['held'] === 2 && $r['errors'] === 0, 'two for an address not known here are fetched and wait', json_encode($r));

		$this->endWaits($relay);
		$relay->client->fetched = array();
		$r = (new RelaySpoolConsumer($relay))->pull();
		check($relay->client->fetched === array('1700000402-bb'), 'due again, only the one whose small file is gone is fetched', json_encode($relay->client->fetched));
		check($r['held'] === 2 && $r['errors'] === 0 && count($relay->client->spool) === 2 && $reasons() === $before && strpos(reset($before), 'nobody@') !== false,
			'both wait on, for the same', json_encode($reasons()));

		$this->endWaits($relay);
		$relay->client->spool['1700000401-aa']['received_utc'] = gmdate('c', time() - 40 * 86400);
		$relay->client->fetched = array();
		(new RelaySpoolConsumer($relay))->pull();
		check(!isset($relay->client->spool['1700000401-aa']) && !in_array('1700000401-aa', $relay->client->fetched, true),
			'its days of grace over, it ends without being fetched');
	}

	private function testUnroutable() {
		$o = $this->outcome(array('recipient' => '', 'key_kind' => 'transport',
			'received_utc' => gmdate('Y-m-d\TH:i:s\Z')));
		check($o === 'unroutable', "empty recipient → 'unroutable' (got '$o')");

		$o2 = $this->outcome(array('recipient' => 'no-at-sign', 'key_kind' => 'transport',
			'received_utc' => gmdate('Y-m-d\TH:i:s\Z')));
		check($o2 === 'unroutable', "malformed recipient (no @) → 'unroutable' (got '$o2')");
	}

	private function testDisabledDomainHolds() {
		$o = $this->outcome(array(
			'recipient'    => 'anyone@rsh-off-' . $this->suffix . '.example',
			'key_kind'     => 'transport',
			'received_utc' => gmdate('Y-m-d\TH:i:s\Z'), // just now → within grace
		));
		check($o === 'hold', "recent blob for a disabled domain → 'hold' (got '$o')");
	}

	private function testDisabledDomainAgesOut() {
		$o = $this->outcome(array(
			'recipient'    => 'anyone@rsh-off-' . $this->suffix . '.example',
			'key_kind'     => 'transport',
			'received_utc' => gmdate('Y-m-d\TH:i:s\Z', time() - 40 * 86400), // 40d > 30d grace
		));
		check($o === 'aged_out', "old blob past the grace window → 'aged_out' (got '$o')");
	}

	private function testRelaySealedOwnerlessHolds() {
		// Relay-sealed blob (key_kind=user) at a domain with no matching alias and an
		// empty seal public_key → no resolvable owner → hold (never a stored,
		// invisible ownerless row). Use an ENABLED domain so the domain gate
		// passes and we reach the owner-resolution branch.
		$d = new InboundEmailDomain(NULL);
		$d->set('ied_domain', 'rsh-on-' . $this->suffix . '.example');
		$d->set('ied_is_enabled', true);
		$d->save();
		$this->enabled_domain_id = intval($d->key);

		$o = $this->outcome(array(
			'recipient'    => 'ghost@rsh-on-' . $this->suffix . '.example',
			'key_kind'     => 'user',
			'public_key'   => '', // matches no vault
			'received_utc' => gmdate('Y-m-d\TH:i:s\Z'),
		));
		check($o === 'hold', "ownerless relay-sealed blob, recent → 'hold' not stored (got '$o')");

		// And it must NOT have created an (invisible) pending row.
		$stmt = $this->db->prepare(
			"SELECT COUNT(*) FROM iem_inbound_email_messages WHERE iem_recipient = ?");
		$stmt->execute(array('ghost@rsh-on-' . $this->suffix . '.example'));
		check(intval($stmt->fetchColumn()) === 0, 'ownerless relay-sealed hold stored NO row');
	}

	// ── half-acked entries (an older joinery-ack deleted only the .meta) ─────

	private function testStoredSealDedupsWithoutMeta() {
		// The stored-but-half-acked shape: a message row already carries this
		// spool id, and the sidecar is gone. Must dedup (→ re-ack), not throw.
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
		$a = new InboundEmailAlias(NULL);
		$a->set('iea_ied_inbound_email_domain_id', $this->disabled_domain_id);
		$a->set('iea_alias', 'rsh' . $this->suffix);
		$a->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
		$a->set('iea_is_enabled', true);
		$a->prepare(); $a->save();
		$this->alias_id = intval($a->key);

		$spool_id = '1700000001-' . bin2hex(random_bytes(4));
		$m = new InboundEmailMessage(NULL);
		$m->set('iem_ied_inbound_email_domain_id', $this->disabled_domain_id);
		$m->set('iem_iea_inbound_email_alias_id', $this->alias_id);
		$m->set('iem_sender', 'from@x.test');
		$m->set('iem_recipient', 'rsh' . $this->suffix . '@rsh-off-' . $this->suffix . '.example');
		$m->set('iem_subject', 'stored earlier');
		$m->set('iem_message_id_header', '<' . uniqid('rsh') . '@x>');
		$m->set('iem_direction', 'inbound');
		$m->set('iem_received_time', gmdate('Y-m-d H:i:s'));
		$m->set('iem_relay_spool_id', $spool_id);
		$m->save();

		$seal = $this->stage . '/' . $spool_id . '.seal';
		file_put_contents($seal, 'SEALEDBLOB');
		$missing_meta = $this->stage . '/' . $spool_id . '.meta'; // never written
		try {
			$o = (string)$this->ingest->invoke($this->consumer, $seal, $missing_meta, $spool_id);
			check($o === 'dedup', "already-stored .seal with no .meta → 'dedup', re-ackable (got '$o')");
		} catch (\Throwable $e) {
			check(false, 'already-stored .seal with no .meta must not throw (got: ' . $e->getMessage() . ')');
		}
	}

	private function testDirectNeedsNoMeta() {
		$direct = new ReflectionMethod(RelaySpoolConsumer::class, 'ingestDirect');

		// A .direct is self-describing: with the sidecar gone (older ack deleted
		// it), classification still runs off the container.
		$spool_id = '1700000002-' . bin2hex(random_bytes(4));
		$data = $this->stage . '/' . $spool_id . '.direct';
		file_put_contents($data, json_encode(array('recipient' => ''))); // malformed → unroutable
		try {
			$o = (string)$direct->invoke($this->consumer, $data, $this->stage . '/' . $spool_id . '.meta', $spool_id);
			check($o === 'unroutable', ".direct with no .meta is classified from its container (got '$o')");
		} catch (\Throwable $e) {
			check(false, '.direct with no .meta must not throw (got: ' . $e->getMessage() . ')');
		}

		// The live orphan shape: delivery already stored (nonce dedup), sidecar
		// gone. Must answer 'dedup' so the pull re-acks it off the relay.
		$nonce = bin2hex(random_bytes(16));
		$row = new DirectSpool(NULL);
		$row->set('jdp_kind', 'mail');
		$row->set('jdp_nonce', $nonce);
		$row->set('jdp_sender_address', 'peer@remote.example');
		$row->set('jdp_sender_domain', 'remote.example');
		$row->set('jdp_recipient', 'rsh' . $this->suffix . '@rsh-off-' . $this->suffix . '.example');
		$row->set('jdp_domain', 'rsh-off-' . $this->suffix . '.example');
		$row->set('jdp_manifest', '[]');
		$row->save();
		$this->direct_spool_id = intval($row->key);

		$spool_id2 = '1700000003-' . bin2hex(random_bytes(4));
		$data2 = $this->stage . '/' . $spool_id2 . '.direct';
		file_put_contents($data2, json_encode(array(
			'recipient' => 'rsh' . $this->suffix . '@rsh-off-' . $this->suffix . '.example',
			'nonce'     => $nonce,
		)));
		try {
			$o2 = (string)$direct->invoke($this->consumer, $data2, $this->stage . '/' . $spool_id2 . '.meta', $spool_id2);
			check($o2 === 'dedup', "already-stored .direct with no .meta → 'dedup', re-ackable (got '$o2')");
		} catch (\Throwable $e) {
			check(false, 'already-stored .direct with no .meta must not throw (got: ' . $e->getMessage() . ')');
		}
	}

	private $enabled_domain_id = 0;
	private $relay_key = -1000000000;
	private $alias_id = 0;
	private $direct_spool_id = 0;

	private function tearDown() {
		try {
			for ($key = $this->relay_key; $key < -1000000000; $key++) {
				RelayWaiting::forget(array_map(function ($row) { return $row->key; }, RelayWaiting::ofRelay($key)));
			}
			foreach (array($this->disabled_domain_id, $this->enabled_domain_id) as $did) {
				if ($did) {
					$this->db->exec("DELETE FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = " . intval($did));
					$this->db->exec("DELETE FROM iea_inbound_email_aliases WHERE iea_ied_inbound_email_domain_id = " . intval($did));
					$this->db->exec("DELETE FROM ied_inbound_email_domains WHERE ied_inbound_email_domain_id = " . intval($did));
				}
			}
			if ($this->direct_spool_id) {
				$this->db->exec("DELETE FROM jdp_direct_spool WHERE jdp_direct_spool_id = " . intval($this->direct_spool_id));
			}
		} catch (\Throwable $e) {}
	}
}

$test = new RelaySpoolHoldTest();
$test->run();
harness_finish();
