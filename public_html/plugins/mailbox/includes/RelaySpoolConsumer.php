<?php
/**
 * RelaySpoolConsumer - pull sealed blobs off the relay and store them durably.
 *
 * (specs/relay_without_a_shell.md). The relay runs no bespoke daemon for this:
 * it spools <spoolid>.seal + <spoolid>.meta pairs (and .direct containers) and
 * serves them over its own signed API. This consumer:
 *
 *   1. lists complete entries (GET /relay/spool) and fetches each artifact and
 *      its sidecar into a staging directory (GET /relay/spool/{id}.{kind}).
 *   2. Stores each durably with an idempotent store keyed on the spool id (a
 *      re-pull of an un-acked-but-stored item is a no-op = dedup):
 *        - key_kind=transport (Standard/Private): open the blob with the ambient
 *          transport secret and route it exactly as a colocated box routes an
 *          arrival (InboundEmailRouter::processEmail): store, forward through
 *          this site's email service, or both. The relay forwards nothing
 *          (specs/relay_receive_only_forwarding.md).
 *        - key_kind=user (Seal at the relay): store a pending-parse row with the sealed
 *          blob; DeferredIngest parses it at the next unlock.
 *   3. Acks the entries it durably stored (POST /relay/spool/ack) — the
 *      delete-after-store IS the ack. A crash between store and ack just
 *      re-pulls, and the idempotent store makes that a no-op.
 *
 * Degradation is safe by construction: relay down → senders' MTAs retry; the
 * plane unable to reach the relay → the relay keeps spooling until the next
 * successful pull.
 *
 * NO ENTRY STANDS IN THE WAY OF THE OTHERS. Each one is written down
 * (RelayWaiting) before it is asked for, so that one on which the program dies
 * is known to the next pull. New mail comes first, then what failed or waits
 * and is due again, each after a pause that grows, then Joinery Direct
 * deliveries. Mail that only waits for something here (a limit, a key, a
 * domain switched back on) stays on the relay. A message that itself fails for
 * a day, or ends the program three times, is kept sealed on this server
 * instead (RelaySetAside), the operator is told, and it is tried again from
 * there.
 *
 * Every request is signed with this deployment's relay client identity and
 * pinned to the relay's identity, and the relay scopes every path to this
 * tenant's own spool: ids only, no paths, no root.
 *
 * @version 2.2 - a Direct delivery whose recipient has no room left here waits on the relay (HELD_ROOM). One that
 *                waits is fetched once; then its .meta is asked (stillWaits())
 * @version 2.1 - a run on the command line takes at most RUN_MEMORY; an error's first line is cut at a line's end only
 * @version 2.0 - a message that ends the program, or fails for a day, steps aside and is kept on this server; each
 *   entry is written down before it is fetched and confirmed in small groups; Joinery Direct comes last, and one
 *   whose sender's key is not in its DNS ends after three days
 * @version 1.24 - a sealed entry for a mailbox that hands its mail to another here is filed in that mailbox,
 *   or in its own when it was sealed to its own owner before the handoff was set (holdsKey())
 * @version 1.23 - an entry that fails steps aside for a while (rememberFailed) and does not use up a pull's cap, so
 *   entries that fail every time do not hide the mail behind them
 * @version 1.22 - held mail does not use up a pull's cap, so mail behind it is still collected; a pull ends at its
 *   deadline, and keeps one entry staged at a time (entries())
 * @version 1.21 - transportOpener(): the one open with a relay's transport key, read from the relay itself
 * @version 1.20 - a second constructor argument collects from the shard a moved hosted slot left
 * @version 1.19 - a transport blob opens with the one (X-Wing) transport secret; nothing tracks a retired one
 * @version 1.18 - a transport blob is opened with the secret its seal version names; a drained pull that met
 *                 no v1 blob forgets the replaced transport secret (specs/post_quantum_sealing.md R7)
 * @version 1.17 - transport-sealed mail is routed by processEmail, forwards included: the relay
 *                only receives (specs/relay_receive_only_forwarding.md). An entry whose routing
 *                logged lines is marked on them (iel_relay_spool_id), so a lost ack never routes
 *                it twice; a deferral (75) leaves it on the relay for the next pull
 * @version 1.16 - postmaster mail the relay carried in for a domain with no postmaster alias is
 *                filed if it is a report and dropped (logged) otherwise, as the colocated router does
 * @version 1.15 - a pull that drains the listing stamps mrl_last_pull_drained_time (B41); an
 *                unopenable client entry is stored marked, not held (B40); the key's
 *                own vault is used only while its owner still holds the mailbox (B42)
 * @version 1.14 - a key_kind=client entry (a Fortress mailbox, sealed at the relay in the
 *                browser's format) is stored pending with the relay's DEK as its key;
 *                one that is not in that format is held, never stored
 *                (specs/client_custody_mail.md WP7, B35)
 * @version 1.13.1 - comment wording: Private plus the relay-sealing and sending-lock add-ons
 * @version 1.13 - a relay row without an identity pin is an ERROR, not a skip: its mail
 *                 is accumulating on a machine this server cannot reach
 * @version 1.12 - the ssh era is over: the API is the only pull path
 * @version 1.11 - a relay with an identity pin is pulled over its own API
 *   (RelayClient: list, fetch to the staging directory, ack); a tunnel relay
 *   keeps the rsync path. The ingest between the two is untouched
 *   (specs/relay_without_a_shell.md)
 * @version 1.10 - the transport-key store path runs the deliverability report
 *   detector before storeMessage (specs/deliverability_report_ingest.md): the
 *   relay pull reaches storeMessage without passing processEmail, so this is
 *   its plaintext moment — a recognised report is filed and the spool entry
 *   acked, never stored as mail
 * @version 1.9 - a .direct needs no .meta sidecar (the container is
 *   self-describing and the sidecar's fields are never read), and a .seal is
 *   dedup-checked before its sidecar is required — both so an entry whose
 *   sidecar an older joinery-ack deleted (it removed only .seal + .meta,
 *   leaving acked .direct artifacts orphaned) resolves instead of throwing
 *   "missing .meta" on every pull forever
 * @version 1.8 - one pull at a time: pull() takes a per-relay advisory
 *   try-lock at the chokepoint both the scheduled reconcile and the reader's
 *   check-mail action pass through; a second pull reports 'skipped' instead of
 *   racing the first on the same staged blobs
 * @version 1.7 - the seal-target hold never ages out: the relay said 250, so
 *   dropping the blob later would be silent loss of accepted mail
 * @version 1.6 - a protected mailbox with no key to seal to holds the blob on
 *   the relay instead of storing it in plaintext
 * @version 1.5 - pull() reports 'seals' and 'errors' so a caller can tell an empty
 *                spool from an unproductive pass (the drain-before-wipe gate)
 * @version 1.4
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayClient.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/SRSRewriter.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectRelayIngest.php'));

class RelaySpoolConsumer {

	/** Safety cap on entries taken in per pull pass. Held and failed ones, which stay on the relay, do not count. */
	const DEFAULT_MAX = 500;

	/** How long one pull pass goes on when its caller names no deadline. */
	const MAX_SECONDS = 300;

	/** Entries asked for per page of the relay's listing: the most a relay gives. */
	const LIST_PAGE = 500;

	/** Advisory-lock class for the per-relay pull lock (74211/74212 are taken). */
	const PULL_LOCK_CLASS = 74213;

	/** The outcomes that take an entry off the relay. Every other word leaves it there. */
	const DONE = array('stored', 'pending', 'dedup', 'routed', 'unroutable', 'aged_out');

	/** Work on one entry in the timed pull, in seconds of the program's own time. */
	const ENTRY_SECONDS = 120;

	/** The memory a run may take on the command line, which has no limit of its own. */
	const RUN_MEMORY = '512M';

	/** The longest an entry that keeps failing is left alone before it is tried again. */
	const RETRY_MAX_SECONDS = 3600;

	/** Mail that only waits for something here is asked for again after this, or later the longer it has waited. */
	const HELD_MIN_SECONDS = 120;
	const HELD_MAX_SECONDS = 600;

	/** A message that ended the program this often is not opened again in the pull; it is set aside. */
	const MAX_DEATHS = 3;

	/** One that fails is set aside after this long and this many tries. */
	const ASIDE_AFTER_SECONDS = 86400;
	const ASIDE_AFTER_TRIES = 6;

	/** After this long also when nothing shows that the fault is the message's. */
	const ASIDE_ALWAYS_SECONDS = 259200;

	/** Stored entries are confirmed to the relay after so many, or so many seconds. */
	const CONFIRM_EVERY = 50;
	const CONFIRM_SECONDS = 10;

	/** What one pull gives to Joinery Direct deliveries, which come after the mail. */
	const DIRECT_MAX = 200;
	const DIRECT_SECONDS = 30;

	/** How long a Direct delivery waits for its sender's key to come back to its DNS. */
	const DIRECT_KEY_SECONDS = 259200;

	/** @var MailboxRelay */
	private $relay;
	/** @var InboundEmailRouter */
	private $router;

	/**
	 * The shard a moved hosted slot left (MailboxRelay::drainSource()), when
	 * this consumer collects from it and not from the relay row's own shard:
	 * same tenant, same keys, another address, pin and stamp name. A pull
	 * from it leaves the relay row's pickup times alone.
	 * @var array|null
	 */
	private $drain;

	/** @var RelayWaiting[] every row of this relay, by spool id */
	private $waiting = array();

	/** @var RelayWaiting|null the entry being fetched */
	private $fetching = null;

	/** @var RelayWaiting[] stored or set aside here, and the relay not told yet */
	private $unconfirmed = array();

	/** @var float when the relay was last told */
	private $confirmed_at = 0.0;

	/** @var int entries the relay removed in this run */
	private $acked = 0;

	/** @var RelayWaiting[] set aside in this run */
	private $set_aside = array();

	/** @var string why the entry in hand is not done with (RelayWaiting::WHY_*), and in words */
	private $hold_why = '';
	private $hold_reason = '';

	public function __construct(MailboxRelay $relay, ?array $drain = null) {
		$this->relay = $relay;
		$this->drain = $drain;
		$this->router = new InboundEmailRouter();
	}

	/**
	 * Pull, store, and confirm one batch: at most $max entries taken in, until
	 * $deadline (a microtime(true) value; MAX_SECONDS from now when null), and
	 * always at least one looked at. An entry that waits for its next try is
	 * counted (in 'seals' and 'held' or 'errors': it is still on the relay) but
	 * not fetched. Returns
	 * ['status'=>'success'|'error'|'skipped', 'message'=>..., 'stored'=>int, 'pending'=>int, 'acked'=>int,
	 * 'held'=>int, 'held_direct'=>int (of those, Joinery Direct), 'errors'=>int, 'reached'=>bool (the relay answered throughout)].
	 */
	public function pull(int $max = self::DEFAULT_MAX, ?float $deadline = null): array {
		if (!$this->relay->usesRelayApi()) {
			// Not "does not apply": this relay is the MX for every hosted domain
			// and nothing here can reach it, so mail addressed to this deployment
			// is accumulating on a machine nobody pulls from. That is an outage.
			return array('status' => 'error', 'message' => 'relay has no identity pin (it predates the relay API) and cannot be reached — create a new relay and delete this row');
		}
		if ($this->drain === null && trim((string)$this->relay->get('mrl_public_ip')) === '') {
			return array('status' => 'skipped', 'message' => 'relay has no public address yet');
		}
		return $this->alone(function () use ($max, $deadline) {
			return $this->pullLocked($max, $deadline ?? microtime(true) + self::MAX_SECONDS);
		}) ?? array('status' => 'skipped', 'message' => 'another pull is already running');
	}

	/**
	 * Take the rest off the relay before it is replaced: what failed here, and
	 * the Joinery Direct deliveries that wait, kept sealed on this server
	 * (RelaySetAside) and tried again from there. Ordinary mail that only waits
	 * for a domain, an owner or room stays where it is. Returns how many were
	 * set aside. Throws RelayClientException when the relay does not answer, or
	 * another pull is at it.
	 */
	public function setRestAside(): int {
		$count = $this->alone(function () {
			$stage = $this->stageDir();
			if ($stage === null) {
				return 0;
			}
			try {
				$this->begin();
				foreach ($this->waiting as $id => $row) {
					if ($row->isAside() || $row->get('mrw_shard') !== $this->shard() || $row->get('mrw_why') === RelayWaiting::WHY_STORED
							|| ($row->get('mrw_kind') !== 'direct' && $row->get('mrw_why') !== RelayWaiting::WHY_MAIL)) {
						continue;
					}
					$kind = (string)$row->get('mrw_kind');
					if ($this->api(function (RelayClient $c) use ($id, $kind, $stage) { return $this->fetch($c, (string)$id, $kind, null, $stage); })) {
						$this->setAside($row, $stage . '/' . $id . '.' . $kind, $stage . '/' . $id . '.meta');
					}
				}
				$this->confirm();
				return count($this->set_aside);
			} catch (RelayClientException $e) {
				$this->fetchFailed($e);
				throw $e;
			} finally {
				$this->cleanup($stage);
				$this->announceSetAside();
			}
		});
		if ($count === null) {
			throw new RelayClientException(RelayClient::FAIL_UNREACHABLE, 'another pull is already running');
		}
		return $count;
	}

	/**
	 * One pull per relay at a time, enforced here at the chokepoint every pull
	 * path passes through (the scheduled reconcile AND the reader's check-mail
	 * action). Null when another one is at it: that one is already bringing in
	 * the same entries, so there is nothing for a second to add.
	 */
	private function alone(callable $work) {
		$db = DbConnector::get_instance()->get_db_link();
		$lock = $db->prepare('SELECT pg_try_advisory_lock(?, ?)');
		$lock->execute(array(self::PULL_LOCK_CLASS, intval($this->relay->key)));
		if (!$lock->fetchColumn()) {
			return null;
		}
		$memory = PHP_SAPI === 'cli' && ini_get('memory_limit') === '-1' ? @ini_set('memory_limit', self::RUN_MEMORY) : false;
		try {
			return $work();
		} finally {
			if ($memory !== false) {
				@ini_set('memory_limit', $memory);
			}
			// Session advisory locks are reentrant per connection, so this unlock
			// pairs exactly with the acquire above whatever the body did.
			$unlock = $db->prepare('SELECT pg_advisory_unlock(?, ?)');
			$unlock->execute(array(self::PULL_LOCK_CLASS, intval($this->relay->key)));
		}
	}

	/** What one run knows, read anew under the lock: another run may have ended since this object was made. */
	private function begin(): void {
		$this->waiting = RelayWaiting::ofRelay(intval($this->relay->key));
		$this->unconfirmed = array();
		$this->confirmed_at = microtime(true);
		$this->acked = 0;
		$this->set_aside = array();
		$this->fetching = null;
	}

	private function pullLocked(int $max, float $deadline): array {
		$stage = $this->stageDir();
		if ($stage === null) {
			return array('status' => 'error', 'message' => 'could not create local staging dir');
		}

		try {
			$seals = 0; $stored = 0; $pending = 0; $errors = 0; $held = 0; $held_direct = 0; $waiting = 0; $held_now = 0;
			$failure = null;
			$exhausted = false;
			$this->begin();
			$this->settleOpen();
			$entries = $this->entries($stage, $deadline);
			try {
				foreach ($entries as $spool_id => $what) {
					$seals++;
					$row = $this->waiting[$spool_id];
					$outcome = 'hold';
					if ($what === 'waiting') {
						$waiting++;
					} else {
						$outcome = $this->take($row, $stage . '/' . $spool_id . '.' . $row->get('mrw_kind'), $stage . '/' . $spool_id . '.meta');
						if ($outcome === 'stored' || $outcome === 'routed') { $stored++; }
						if ($outcome === 'pending') { $pending++; }
					}
					// What stays on the relay: 'held' is mail that only waits for something here
					// or for its sender's DNS, 'errors' mail that itself failed. A message set
					// aside is off it, like a stored one.
					if ($outcome === 'hold' && !$row->isAside()) {
						if ($row->get('mrw_why') === RelayWaiting::WHY_MAIL) {
							$errors++;
						} else {
							$held++;
							$held_direct += $row->get('mrw_kind') === 'direct' ? 1 : 0;
							$held_now += $what === 'waiting' ? 0 : 1;
						}
					}
					// In small groups, so that a run that dies late fetches little twice.
					if (count($this->unconfirmed) >= self::CONFIRM_EVERY
							|| ($this->unconfirmed && microtime(true) - $this->confirmed_at >= self::CONFIRM_SECONDS)) {
						$this->confirm();
					}
					// Held and failed entries are read past without counting: only the deadline bounds how many.
					if ($seals - $held - $errors >= $max || microtime(true) >= $deadline) {
						break;
					}
				}
				// Read to its end, with nothing torn or left unread: the generator says so
				// by returning, which a loop left early never lets it do.
				$exhausted = !$entries->valid() && $entries->getReturn();
				$this->confirm();
			} catch (RelayClientException $e) {
				$failure = 'relay API pull failed (' . $e->failure_class . '): ' . $e->getMessage();
				$this->fetchFailed($e);
				try {
					$this->confirm();
				} catch (RelayClientException $again) {
					// Stored and written down as such: confirmed first by the next pull.
				}
			}
			$this->retryAside($deadline);

			if ($held_now > 0) {
				// One aggregate line per pass that met a held entry — never per entry.
				error_log('RelaySpoolConsumer: ' . $held . ' entr(y/ies) HELD on the relay. '
					. RelayWaiting::sentences(RelayWaiting::counts(intval($this->relay->key))));
			}

			$msg = sprintf('pulled %d entr(y/ies): %d stored, %d pending-parse, %d held, %d acked, %d error(s)',
				$seals, $stored, $pending, $held, $this->acked, $errors)
				. ($waiting > 0 ? ', ' . $waiting . ' of them left for a later try' : '')
				. ($this->set_aside ? ', ' . count($this->set_aside) . ' set aside on this server' : '');
			// 'seals' is what this pass met, and it is the only way a caller can
			// tell "the spool is empty" from "this pass moved nothing". A
			// drain-before-wipe depends on that distinction.
			$counts = array('seals' => $seals, 'stored' => $stored, 'pending' => $pending, 'held' => $held,
				'held_direct' => $held_direct, 'acked' => $this->acked, 'errors' => $errors, 'reached' => $failure === null);
			if ($failure !== null) {
				// What came before the failure is stored; the rest waits.
				return array('status' => 'error', 'message' => $failure . ($seals > 0 ? '; before that, ' . $msg : '')) + $counts;
			}

			// The pickup times are the relay row's own shard's: a pull from the
			// shard a moved slot left says nothing about it.
			if ($this->drain === null) {
				$this->relay->set('mrl_last_pull_time', gmdate('Y-m-d H:i:s'));
				// Drained: the listing was read to its end and every entry on it was
				// stored, acked or held — none left unread behind a cap or an error.
				if ($exhausted && $errors === 0) {
					$this->relay->set('mrl_last_pull_drained_time', gmdate('Y-m-d H:i:s'));
				}
				$this->relay->set('mrl_last_pull_held', $held);
				$this->relay->save();
			}

			$status = $errors > 0 && ($stored + $pending) === 0 ? 'error' : 'success';
			return array('status' => $status, 'message' => $msg) + $counts;
		} finally {
			$this->cleanup($stage);
			$this->announceSetAside();
		}
	}

	// --- One entry ---------------------------------------------------------------

	/**
	 * Store one fetched entry and write down what became of it. Answers the
	 * outcome, or 'hold' for everything that is not done with, whatever the
	 * reason: only the words in DONE may take an entry off the relay.
	 */
	private function take(RelayWaiting $row, string $artifact, string $meta_path): string {
		$spool_id = (string)$row->get('mrw_spool_id');
		if (!$row->isAside() && intval($row->get('mrw_deaths')) >= self::MAX_DEATHS) {
			// Not opened again: it is taken home as it is.
			$this->setAside($row, $artifact, $meta_path);
			return 'hold';
		}
		$this->hold(RelayWaiting::WHY_SITE, '');
		$outcome = 'hold';
		try {
			self::workLimit(self::ENTRY_SECONDS);
			$outcome = $row->get('mrw_kind') === 'direct'
				? $this->ingestDirect($artifact, $meta_path, $spool_id)
				: $this->ingestOne($artifact, $meta_path, $spool_id);
		} catch (\Throwable $e) {
			error_log('RelaySpoolConsumer: failed on ' . $spool_id . ': ' . self::firstLine($e->getMessage()));
			$this->hold(RelayWaiting::WHY_MAIL, $e->getMessage());
		} finally {
			self::workLimit(null);
		}

		if (in_array($outcome, self::DONE, true)) {
			if ($row->isAside()) {
				RelaySetAside::drop($row);
				$this->forget($row);
			} else {
				$this->put($row, array('mrw_why' => RelayWaiting::WHY_STORED, 'mrw_open' => ''));
				$this->unconfirmed[] = $row;
			}
			return $outcome;
		}
		if ($this->hold_why === RelayWaiting::WHY_MAIL) {
			$this->strike($row, $this->hold_reason, false);
			if ($this->isWornOut($row, $meta_path)) {
				$this->setAside($row, $artifact, $meta_path);
			}
			return 'hold';
		}
		// Waits as long as it has waited already, within bounds: what it waits for (the
		// hour's limit, a key, a domain switched back on) is over at once when it is over.
		$age = time() - ($row->at('mrw_create_time') ?? time());
		$longest = $row->isAside() || $row->get('mrw_kind') === 'direct' ? self::RETRY_MAX_SECONDS : self::HELD_MAX_SECONDS;
		$this->put($row, array('mrw_why' => $this->hold_why, 'mrw_reason' => $this->hold_reason, 'mrw_open' => '',
			'mrw_until' => RelayWaiting::stamp(time() + max(self::HELD_MIN_SECONDS, min($longest, $age)))));
		return 'hold';
	}

	/** Say why the entry in hand is not done with; take() writes it down. Answers 'hold'. */
	private function hold(string $why, string $reason): string {
		$this->hold_why = $why;
		$this->hold_reason = $reason;
		return 'hold';
	}

	/**
	 * The message itself failed once more: left alone twice as long as the time
	 * before (2 minutes, 4, 8, ...) up to RETRY_MAX_SECONDS.
	 */
	private function strike(RelayWaiting $row, string $reason, bool $died): void {
		$tries = intval($row->get('mrw_tries')) + 1;
		$deaths = intval($row->get('mrw_deaths')) + ($died ? 1 : 0);
		$wait = (int)min(self::RETRY_MAX_SECONDS, 60 * 2 ** min($tries, 10));
		if ($row->isAside()) {
			$wait = 86400;
		} elseif ($deaths >= self::MAX_DEATHS) {
			$wait = 0; // its turn to be set aside
		}
		$this->put($row, array('mrw_why' => RelayWaiting::WHY_MAIL, 'mrw_reason' => $reason, 'mrw_open' => '',
			'mrw_tries' => $tries, 'mrw_deaths' => $deaths,
			'mrw_failed_time' => $row->get('mrw_failed_time') ?: RelayWaiting::stamp(time()),
			'mrw_died_time' => $died ? RelayWaiting::stamp(time()) : $row->get('mrw_died_time'),
			'mrw_cli_only' => $died || $row->get('mrw_cli_only'), // no page is to die on it as well
			'mrw_until' => RelayWaiting::stamp(time() + $wait)));
	}

	/**
	 * Has a message failed often and long enough to be taken off the relay? When
	 * other mail of its kind came in meanwhile: otherwise the fault may be this
	 * site's. That proof cannot come when failing mail fills the relay, which
	 * then takes no other, so after ASIDE_ALWAYS_SECONDS it is not asked for.
	 */
	private function isWornOut(RelayWaiting $row, string $meta_path): bool {
		$since = $row->at('mrw_failed_time');
		if ($row->isAside() || $since === null || $since > time() - self::ASIDE_AFTER_SECONDS
				|| intval($row->get('mrw_tries')) < self::ASIDE_AFTER_TRIES) {
			return false;
		}
		if ($since <= time() - self::ASIDE_ALWAYS_SECONDS) {
			return true;
		}
		$meta = is_file($meta_path) ? json_decode((string)file_get_contents($meta_path), true) : null;
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT 1 FROM iel_inbound_email_logs WHERE iel_relay_spool_id IS NOT NULL AND iel_create_time > ? LIMIT 1');
		$q->execute(array(RelayWaiting::stamp($since)));
		if ($q->fetchColumn()) {
			return true;
		}
		if (is_array($meta) && ($meta['key_kind'] ?? 'transport') === 'transport') {
			return false; // mail sealed to its owner's own key says nothing about this relay's key
		}
		$q = $db->prepare('SELECT 1 FROM iem_inbound_email_messages WHERE iem_relay_spool_id IS NOT NULL AND iem_create_time > ? LIMIT 1');
		$q->execute(array(RelayWaiting::stamp($since)));
		return (bool)$q->fetchColumn();
	}

	/**
	 * Keep the sealed file here and let the relay delete its own. When it
	 * cannot be kept whole (no room), it stays on the relay and waits.
	 */
	private function setAside(RelayWaiting $row, string $artifact, string $meta_path): void {
		$spool_id = (string)$row->get('mrw_spool_id');
		try {
			RelaySetAside::keep($row, $artifact, $meta_path);
		} catch (\Throwable $e) {
			error_log('RelaySpoolConsumer: ' . $spool_id . ' could not be set aside: ' . $e->getMessage());
			$this->put($row, array('mrw_open' => '', 'mrw_until' => RelayWaiting::stamp(time() + self::RETRY_MAX_SECONDS)));
			return;
		}
		$this->put($row, array('mrw_open' => '', 'mrw_cli_only' => true, 'mrw_aside_time' => RelayWaiting::stamp(time()),
			'mrw_aside_version' => mb_substr(LibraryFunctions::get_joinery_version(), 0, 30),
			'mrw_until' => RelayWaiting::stamp(time() + ($row->get('mrw_why') === RelayWaiting::WHY_MAIL ? 86400 : self::RETRY_MAX_SECONDS))));
		$this->unconfirmed[] = $row;
		$this->set_aside[] = $row;
		$meta = is_file($meta_path) ? json_decode((string)file_get_contents($meta_path), true) : null;
		$to = is_array($meta) ? (string)($meta['recipient'] ?? '') : '';
		$this->logEnd('', $to, 'This message could not be stored. It is kept sealed on this server for ' . RelaySetAside::KEEP_DAYS
			. ' days and tried again (relay entry ' . $spool_id . '): ' . (string)$row->get('mrw_reason'));
	}

	/**
	 * Try the messages set aside again: after every new release, and once a
	 * day. Only in the timed pull, last of all, and not within an hour of one
	 * that ended the program, so they never stand in the way of other work.
	 */
	private function retryAside(float $deadline): void {
		if (PHP_SAPI !== 'cli' || $this->drain !== null) {
			return;
		}
		RelaySetAside::sweep();
		$version = mb_substr(LibraryFunctions::get_joinery_version(), 0, 30);
		$aside = array_filter($this->waiting, function ($row) { return $row->isAside(); });
		foreach ($aside as $row) {
			if (($row->at('mrw_died_time') ?? 0) > time() - 3600 && ($row->at('mrw_died_time') ?? 0) > ($row->at('mrw_aside_time') ?? 0)) {
				return;
			}
		}
		foreach ($aside as $spool_id => $row) {
			list($file, $meta) = RelaySetAside::files($row);
			if (($row->at('mrw_aside_time') ?? 0) < time() - RelaySetAside::KEEP_DAYS * 86400 || !is_file($file)) {
				error_log('RelaySpoolConsumer: ' . $spool_id . ' was kept for ' . RelaySetAside::KEEP_DAYS . ' days and never stored; deleted.');
				RelaySetAside::drop($row);
				$this->forget($row);
				continue;
			}
			if (microtime(true) >= $deadline) {
				return;
			}
			if (($row->at('mrw_until') ?? 0) > time() && $row->get('mrw_aside_version') === $version) {
				continue;
			}
			$this->put($row, array('mrw_open' => 'cli', 'mrw_aside_version' => $version));
			if ($this->take($row, $file, $meta) !== 'hold') {
				error_log('RelaySpoolConsumer: ' . $spool_id . ', set aside before, is stored.');
			}
		}
	}

	/**
	 * Entries still marked open: the last run ended on them. One that was
	 * stored before the end only lacks its confirmation. A page's run counts as
	 * no failure of the message (a page has less memory): the timed pull reads it.
	 */
	private function settleOpen(): void {
		foreach ($this->waiting as $spool_id => $row) {
			$open = (string)$row->get('mrw_open');
			if ($open === '') {
				continue;
			}
			if (!$row->isAside() && ($this->alreadyStored((string)$spool_id) || $this->alreadyRouted((string)$spool_id))) {
				$this->put($row, array('mrw_why' => RelayWaiting::WHY_STORED, 'mrw_open' => ''));
			} elseif ($open === 'web') {
				$this->put($row, array('mrw_open' => '', 'mrw_cli_only' => true, 'mrw_until' => RelayWaiting::stamp(time()),
					'mrw_why' => $row->get('mrw_why') === RelayWaiting::WHY_NEW ? RelayWaiting::WHY_MAIL : $row->get('mrw_why'),
					'mrw_reason' => 'Check mail ended while it read this message.'));
			} else {
				error_log('RelaySpoolConsumer: the last pull ended on ' . $spool_id . '; it steps aside.');
				$this->strike($row, 'The program that stores mail ended while it read this message.', true);
			}
		}
	}

	/** One line in the mail log for a message that ends, or is kept, unread. */
	private function logEnd(string $from, string $to, string $words): void {
		try {
			$at = strrpos($to, '@');
			$domain = $at === false ? null : InboundEmailDomain::GetByDomain(strtolower(substr($to, $at + 1)));
			InboundEmailLog::CreateEntry($from, $to, '', null, InboundEmailLog::STATUS_ERROR, null, $words, $domain ? intval($domain->key) : null);
		} catch (\Throwable $e) {
			error_log('RelaySpoolConsumer: no mail log line (' . $e->getMessage() . ') for: ' . $words);
		}
	}

	/** Tell the operator, once a run, which messages were set aside. */
	private function announceSetAside(): void {
		$rows = $this->set_aside;
		$this->set_aside = array();
		if (!$rows) {
			return;
		}
		$ids = array_map(function ($row) { return (string)$row->get('mrw_spool_id'); }, $rows);
		error_log('RelaySpoolConsumer: set aside in ' . RelaySetAside::dir() . ': ' . implode(', ', $ids));
		try {
			SignalBus::dispatch('mailbox.relay_mail_set_aside', array(
				'relay_name' => trim((string)$this->relay->get('mrl_name')) ?: 'the relay',
				'count'      => (string)count($rows),
				'detail'     => 'Why: ' . mb_substr((string)$rows[0]->get('mrw_reason'), 0, 200)
					. ' Entries: ' . implode(', ', array_slice($ids, 0, 5)) . (count($ids) > 5 ? ', and more' : '')
					. '. Files: ' . RelaySetAside::dir(),
			));
		} catch (\Throwable $e) {
			error_log('RelaySpoolConsumer: could not announce it: ' . $e->getMessage());
		}
	}

	/** Write columns of a row. */
	private function put(RelayWaiting $row, array $values): void {
		if (isset($values['mrw_reason'])) {
			$values['mrw_reason'] = DocumentText::clip(self::firstLine((string)$values['mrw_reason']), 500);
		}
		foreach ($values as $column => $value) {
			$row->set($column, $value);
		}
		$row->save();
	}

	/** An error's first line. The database quotes the row it refused, which is the message, on the next ones. */
	private static function firstLine(string $words): string {
		return trim((string)preg_split('/[\r\n]+/', trim($words), 2)[0]);
	}

	private function forget(RelayWaiting $row): void {
		RelayWaiting::forget(array($row->key));
		unset($this->waiting[(string)$row->get('mrw_spool_id')]);
	}

	/**
	 * Bound the work on one entry, so a message that keeps the program busy
	 * without an end stops it, as one that uses up its memory does, and the
	 * next pull counts it. Time spent waiting for the relay, the database or
	 * another program is not counted. Only from the command line; null puts
	 * back what was set there.
	 */
	private static function workLimit(?int $seconds): void {
		static $was = null;
		if (PHP_SAPI !== 'cli') {
			return;
		}
		if ($seconds !== null) {
			$was = (int)ini_get('max_execution_time');
		}
		set_time_limit($seconds ?? (int)$was);
	}

	/**
	 * Store one Joinery Direct delivery the relay accepted on this box's behalf.
	 *
	 * The relay already did the half that needs no vault — verified the instance
	 * signature against the sender domain's published key, and verified every
	 * sealed-byte hash — so what arrives here is authenticated. What it is NOT is
	 * authorized: the contact gate needs the sealed contact list, which only an
	 * unlock window can read. So the delivery goes into the Direct spool exactly
	 * as one accepted locally at a sealed tier does, and the framework gates and
	 * ingests it at the next unlock. One deferred path, not two.
	 *
	 * The box does NOT re-verify the hashes here. It cannot: the parts are
	 * sealed to the recipient's vault key, and the signature that binds them was
	 * checked against the sender's published key at the edge — the same check
	 * the box would make, against the same key, from the same DNS. What the box
	 * does re-check is at unlock, where the sealed bytes are opened and their
	 * recorded hash is what the Direct framework verified them under.
	 */
	private function ingestDirect(string $data_path, string $meta_path, string $spool_id): string {
		// No .meta requirement: the container is self-describing (recipient, kind,
		// nonce, key kind all travel inside it) and nothing below reads the sidecar.
		// The writer commits .meta first and the artifact is temp-name + rename, so
		// a visible .direct is complete — a missing sidecar means it was deleted
		// afterwards (an older joinery-ack removed only .seal + .meta), and the
		// nonce dedup inside DirectRelayIngest::store makes re-processing safe.
		if (!is_file($data_path)) {
			// fetch() asked its .meta, and what it waits for has not come.
			$meta = (array)json_decode((string)file_get_contents($meta_path), true);
			return $this->directWaits(array('sender' => $meta['envelope_sender'] ?? '') + $meta, $spool_id);
		}
		$container = json_decode((string)file_get_contents($data_path), true);
		if (!is_array($container) || empty($container['recipient'])) {
			error_log('RelaySpoolConsumer: malformed .direct container ' . $spool_id . ' — dropping');
			return 'unroutable';
		}

		// Read first: a key that cannot be read leaves the entry on the relay. Inside
		// the opener it would pass for parts sealed to the recipient's own key.
		$outcome = DirectRelayIngest::store($container,
			!empty($container['sealed']) ? self::transportOpener($this->relay) : null);
		return in_array($outcome, self::DONE, true) ? $outcome : $this->directWaits($container, $spool_id);
	}

	/**
	 * A Direct delivery that cannot be taken in now. Its sender's key missing
	 * from DNS may come back, so it waits; after DIRECT_KEY_SECONDS, and when the
	 * sender's DNS answers and still has no such key, it ends with a line in the
	 * mail log. When that DNS does not answer, it waits on, and ends like mail for
	 * a domain that is switched off (holdOrAgeOut()). So does one of a kind, or for
	 * an address, not known here.
	 */
	private function directWaits(array $container, string $spool_id): string {
		$sender = strtolower(trim((string)($container['sender'] ?? '')));
		$recipient = strtolower(trim((string)$container['recipient']));
		if (DirectRelayIngest::heldFor() === DirectRelayIngest::HELD_ROOM) {
			return $this->holdOrAgeOut($container, $spool_id, 'Too many Joinery Direct messages wait here already: for ' . $recipient . ', for the whole domain, or from the same sender. This one is taken in once those are read.');
		}
		if (DirectRelayIngest::heldFor() !== DirectRelayIngest::HELD_KEY) {
			return $this->holdOrAgeOut($container, $spool_id, DirectRelayIngest::heldFor() === DirectRelayIngest::HELD_KIND
				? 'This kind of Joinery Direct delivery is not served here: ' . (string)($container['kind'] ?? '')
				: 'No mailbox here has the address of this Joinery Direct delivery: ' . $recipient);
		}
		$domain = DirectProtocol::domainOf($sender);
		$since = $this->waiting[$spool_id]->at('mrw_create_time') ?? time();
		if ($since > time() - self::DIRECT_KEY_SECONDS) {
			return $this->hold(RelayWaiting::WHY_NAME, 'The key that signed this Joinery Direct message is not in the DNS of ' . $domain . '.');
		}
		if (DirectCapability::isWithoutKey($domain, (string)($container['key_id'] ?? ''))) {
			$this->logEnd($sender, $recipient, 'A Joinery Direct message was dropped. The key that signed it has not been in the DNS of '
				. $domain . ' for three days, so nothing shows who sent it (relay entry ' . $spool_id . ').');
			return 'unroutable';
		}
		return $this->holdOrAgeOut($container, $spool_id, 'The DNS of ' . $domain . ' does not answer, so nothing shows who sent this Joinery Direct message.');
	}

	/**
	 * What opens a Direct part sealed to this relay's transport key. The key is
	 * read here, from the relay, so no other key can be opened with it
	 * (tests/vault/sealed_read_paths_test.php allows the call in this class).
	 * Throws at once when the key cannot be read.
	 */
	public static function transportOpener(MailboxRelay $relay): callable {
		$secret = $relay->transportSecretKey();
		return function (string $sealed) use ($secret): string {
			return (new SealedBox())->openBinary($sealed, $secret);
		};
	}

	/**
	 * Store one spool entry. Returns one of:
	 *   'stored' | 'pending' | 'dedup'  — durable (or handled) → ack;
	 *   'routed'     — transport-sealed mail the router stored, forwarded, filed or
	 *                  dropped with a log line, as it would on a colocated box → ack;
	 *   'unroutable' — genuinely undeliverable (no/malformed recipient) → ack-drop
	 *                  with a loud log;
	 *   'hold'       — recoverable mail whose domain is disabled/unconfigured, whose
	 *                  relay-sealed mail's owner is not yet resolvable, or that the
	 *                  router answers 75 for → do NOT ack; hold() says why;
	 *   'aged_out'   — a held blob past the grace window → ack-drop with a loud log.
	 * Throws only on a real failure (so the caller leaves it un-acked to retry).
	 */
	private function ingestOne(string $seal_path, string $meta_path, string $spool_id): string {
		// Idempotency FIRST, before the sidecar is required: if this spool id is
		// already stored, the prior pull just failed to ack — nothing to do but ack
		// it now. Checking after the .meta gate left a stored entry whose sidecar a
		// half-completed ack had already deleted throwing "missing .meta" forever.
		if ($this->alreadyStored($spool_id) || $this->alreadyRouted($spool_id)) {
			return 'dedup';
		}

		if (!is_file($meta_path)) {
			// A .seal with no committed .meta is a torn pair; skip without acking so
			// the next pull (after the relay finishes writing) sees the complete pair.
			throw new \RuntimeException('missing .meta for ' . $spool_id);
		}
		$meta = json_decode((string)file_get_contents($meta_path), true);
		if (!is_array($meta)) {
			throw new \RuntimeException('unparseable .meta for ' . $spool_id);
		}
		$sealed_raw = trim((string)file_get_contents($seal_path));
		if ($sealed_raw === '') {
			throw new \RuntimeException('empty .seal for ' . $spool_id);
		}

		// The raw recipient keeps its local-part case — SRS bounce addresses encode
		// a case-sensitive hash (the pipe uses flags=DRh so the sealer never folds
		// it). Lowercase only for domain/alias lookups, which are case-insensitive.
		$recipient_raw = trim((string)($meta['recipient'] ?? ''));
		$recipient = strtolower($recipient_raw);
		if ($recipient === '' || strpos($recipient, '@') === false) {
			// Genuinely undeliverable — no recovery is possible, so ack-drop, but
			// never silently (specs/mailbox_data_loss_fixes.md, Fix 6).
			error_log('RelaySpoolConsumer: UNROUTABLE blob ' . $spool_id
				. ' — empty or malformed recipient (' . var_export($recipient_raw, true) . '); dropping.');
			return 'unroutable';
		}

		$key_kind = (string)($meta['key_kind'] ?? 'transport');

		// SRS bounce: a delivery-failure notice returning to a forwarded message's
		// SRS-rewritten sender, on a forwarding subdomain that is not a mail domain
		// here. Always transport-sealed; the router decodes it and notifies the
		// original sender, exactly as a colocated box does
		// (specs/mailbox_relay_fix_pack.md § Fix 6).
		if ($key_kind !== 'user' && $key_kind !== 'client' && SRSRewriter::isSRSAddress($recipient_raw)) {
			return $this->routeTransport($sealed_raw, $recipient_raw, $meta, $spool_id);
		}

		list($local, $domain_name) = explode('@', $recipient, 2);

		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		$domain = InboundEmailDomain::GetByDomain($domain_name);
		if (!$domain || !$domain->get('ied_is_enabled')) {
			// The domain was removed/disabled (temporarily or accidentally) since
			// the relay sealed this blob. HOLD it — don't ack — so re-enabling the
			// domain lets a later pull store the still-sealed mail. Age it out only
			// past the grace window (Fix 6).
			return $this->holdOrAgeOut($meta, $spool_id,
				"domain '" . $domain_name . "' is missing or disabled");
		}
		$alias = $this->router->lookupAlias($local, $domain);

		// Mail for a mailbox that hands its mail to another here is sealed to that
		// mailbox's key (RelayMapExporter::recipientSealTarget()), so it is filed
		// there, unopened, as mail sent to it; the row keeps the address it came to.
		if (($key_kind === 'client' || $key_kind === 'user') && $alias !== null) {
			$end = $alias->handoff_end();
			// Sealed before the handoff was set, it is under the recipient's own key.
			if ($end !== null && !$this->holdsKey($end, $meta, $key_kind) && $this->holdsKey($alias, $meta, $key_kind)) {
				$end = null;
			}
			if ($end !== null) {
				$end_domain = new InboundEmailDomain(intval($end->get('iea_ied_inbound_email_domain_id')), TRUE);
				if ($end_domain->key) {
					$alias = $end;
					$domain = $end_domain;
				}
			}
		}

		if ($key_kind === 'client') {
			return $this->ingestClient($meta, $sealed_raw, $spool_id, $domain, $alias, $recipient);
		}

		if ($key_kind === 'user') {
			$owner_id = ($alias !== null) ? InboundEmailMessage::singleOwnerUserId(intval($alias->key)) : null;
			if ($owner_id === null) {
				// The alias's grants changed (or it was deleted) between seal and
				// pull. The blob is still sealed to exactly one vault key — the
				// sealer recorded it in .meta — so resolve the owner from that key;
				// an ownerless pending row could never be drained.
				$owner_id = $this->ownerByPublicKey((string)($meta['public_key'] ?? ''));
			}
			if ($owner_id === null) {
				// No single owner AND no vault matches the seal key: an ownerless
				// pending row would be durable but permanently INVISIBLE (deferred
				// ingest selects by a specific owner), and since the blob is sealed
				// to one vault's key, assigning a fallback owner could not decrypt
				// it anyway. HOLD instead (Fix 7): a restored grant or re-enrolled
				// vault lets a later pull resolve the owner and store it correctly;
				// otherwise it ages out loudly rather than sitting invisibly stuck.
				return $this->holdOrAgeOut($meta, $spool_id,
					'relay-sealed blob for ' . $recipient . ' has no resolvable owner (no single grantee and no vault matches the seal key)');
			}
			$result = $this->router->storeRelayPending($meta, $sealed_raw, $domain, $alias,
				intval($owner_id), $this->relayAuthservId());
			return $result['dedup'] ? 'dedup' : 'pending';
		}

		// Transport: open now with the ambient secret and route it.
		return $this->routeTransport($sealed_raw, $recipient_raw, $meta, $spool_id);
	}

	/**
	 * Route one transport-sealed arrival exactly as a colocated box routes it
	 * (InboundEmailRouter::processEmail): deliverability reports filed, the
	 * mailbox's mode applied (store, forward through this site's email service,
	 * or both), spam never forwarded, unconfirmed destinations skipped, a
	 * postmaster message with nowhere to go dropped. The relay receives and
	 * seals; every decision about the mail is made here.
	 *
	 * The router's 75 means "try again later" (a sealing mailbox with no key, a
	 * store cap, a database blip, a message that cannot be stored): the entry
	 * stays on the relay, unacked, because the relay told the sender 250, and
	 * the router says which it is (whyLater()). Anything else is final, and the
	 * log lines it wrote are marked with the spool id so a re-pull after a lost
	 * ack finds them and routes nothing twice. A message row carries the spool
	 * id from its first moment (nowRouting()), so that one stored by a run that
	 * then died is known.
	 */
	private function routeTransport(string $sealed_raw, string $recipient_raw, array $meta, string $spool_id): string {
		$raw = (new SealedBox())->openDek($sealed_raw, $this->relay->transportSecretKey());
		$auth = $this->router->authFromRelayMeta($meta, $this->relayAuthservId());

		$this->router->takeLoggedIds();
		$this->router->nowRouting($spool_id);
		try {
			$code = $this->router->processEmail($raw, $recipient_raw, $auth);
		} finally {
			$this->router->nowRouting(null);
		}
		$log_ids = $this->router->takeLoggedIds();

		if ($code === 75) {
			$why = $this->router->whyLater();
			return $this->hold($why['site'] ? RelayWaiting::WHY_SITE : RelayWaiting::WHY_MAIL, $why['reason']);
		}
		$this->markRouted($spool_id, $log_ids);
		if ($code === 67) {
			// Nothing here receives for it, though the relay accepted it: the
			// relay's map and this site disagree. Dropped, never bounced.
			error_log('RelaySpoolConsumer: UNROUTABLE blob ' . $spool_id . ' — the router has no mailbox or domain for '
				. $recipient_raw . ' (the relay map and this site disagree); dropping.');
			return 'unroutable';
		}
		return 'routed';
	}

	/**
	 * Mark what routing an entry produced with its spool id: the log lines (the
	 * dedup key for an entry that stored nothing, such as a pure forward) and the
	 * message row it stored, if any.
	 */
	private function markRouted(string $spool_id, array $log_ids): void {
		$log_ids = array_values(array_filter(array_map('intval', $log_ids)));
		if (!$log_ids) {
			return;
		}
		$spool_id = substr($spool_id, 0, 255);
		$db = DbConnector::get_instance()->get_db_link();
		$in = implode(',', array_fill(0, count($log_ids), '?'));
		$db->prepare('UPDATE iel_inbound_email_logs SET iel_relay_spool_id = ? WHERE iel_inbound_email_log_id IN (' . $in . ')')
			->execute(array_merge(array($spool_id), $log_ids));

		$q = $db->prepare('SELECT DISTINCT iel_iem_inbound_email_message_id FROM iel_inbound_email_logs
			WHERE iel_inbound_email_log_id IN (' . $in . ') AND iel_iem_inbound_email_message_id IS NOT NULL');
		$q->execute($log_ids);
		$message_id = intval($q->fetchColumn());
		if ($message_id > 0 && !$this->alreadyStored($spool_id)) {
			// TARGETED UPDATE — storeMessage seals the content columns behind the
			// model's back, so a full save() here would blank them.
			InboundEmailMessage::updateColumns($message_id, array('iem_relay_spool_id' => $spool_id));
		}
	}

	/**
	 * A Fortress arrival the relay sealed to the owner's browser-held mail key
	 * (specs/client_custody_mail.md § R9). Nothing here can open it: the row is
	 * stored pending, the relay's sealed DEK becomes its key, and the first of
	 * the owner's browsers to unlock parses it (mailbox/fortress_parse_store).
	 *
	 * The key normally belongs to the mailbox owner's mail vault, current or
	 * pending generation. When the grants changed since the relay sealed it, the
	 * key may be another person's who still holds the mailbox (a shared one):
	 * the row is theirs to parse (B42). When nobody who holds the mailbox has
	 * that key — a retired generation, a vault since set up again, an owner who
	 * no longer has the mailbox — the message is stored anyway, under the
	 * owner's name at generation 0, which marks it as arrived sealed to a key
	 * their vault does not hold (B40). It shows as such and can be deleted, and
	 * the ciphertext is kept. Holding it on the relay instead would put it in
	 * front of every later arrival for good: the listing is oldest first.
	 *
	 * Two cases still HOLD, with no age-out: an entry not in the browser's
	 * format (only an older relay program writes one, and the exporter never
	 * names a client key to one, B35), and a mailbox with no owner holding a
	 * mail vault, which Fortress mail waits for like any Fortress arrival.
	 */
	private function ingestClient(array $meta, string $sealed_raw, string $spool_id, $domain, $alias, string $recipient): string {
		$scope = (string)($meta['key_scope'] ?? '');
		$sealed_dek = (string)($meta['sealed_dek'] ?? '');
		if ($scope !== InboundEmailMessage::SEAL_SCOPE_FORTRESS
				|| VaultCrypto::parseEdgeScope($sealed_dek) !== $scope
				|| !VaultCrypto::isEdgeField($sealed_raw)) {
			return $this->hold(RelayWaiting::WHY_SITE, 'It is sealed in a form no browser here opens: the relay program is too old.');
		}

		$public_key = (string)($meta['public_key'] ?? '');
		$owner_id = ($alias !== null) ? InboundEmailMessage::singleOwnerUserId(intval($alias->key)) : null;
		$vault = ($owner_id !== null) ? UserEncryptionVault::loadForUser($owner_id, $scope) : null;
		$generation = ($vault !== null) ? $this->generationOf($vault, $public_key) : null;
		$holder = ($generation === null && $alias !== null) ? $this->clientVaultByPublicKey($public_key, $scope) : null;
		if ($holder !== null && in_array(intval($holder->get('uev_usr_user_id')),
				InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key)), true)) {
			$vault = $holder;
			$generation = $this->generationOf($holder, $public_key);
		}
		if ($vault === null) {
			return $this->hold(RelayWaiting::WHY_SITE, 'The mailbox of ' . $recipient . ' has no owner with a mail vault.');
		}
		if ($generation === null) {
			error_log('RelaySpoolConsumer: relay-sealed Fortress message ' . $spool_id
				. ' is sealed to a key no vault holding its mailbox has; stored marked unopenable.');
			$generation = 0;
		}

		$result = $this->router->storeRelayPending($meta, $sealed_raw, $domain, $alias,
			intval($vault->get('uev_usr_user_id')), $this->relayAuthservId(),
			array('sealed_dek' => $sealed_dek, 'vault' => $vault, 'generation' => $generation));
		return $result['dedup'] ? 'dedup' : 'pending';
	}

	/** Does the one owner of $alias hold the key this entry is sealed to? */
	private function holdsKey(InboundEmailAlias $alias, array $meta, string $key_kind): bool {
		$owner_id = InboundEmailMessage::singleOwnerUserId(intval($alias->key));
		$vault = ($owner_id === null) ? null : UserEncryptionVault::loadForUser($owner_id,
			$key_kind === 'client' ? InboundEmailMessage::SEAL_SCOPE_FORTRESS : UserEncryptionVault::SCOPE_USER);
		return $vault !== null && $this->generationOf($vault, (string)($meta['public_key'] ?? '')) !== null;
	}

	/** The generation of $vault whose public key is $public_key (current or pending), or null. */
	private function generationOf(UserEncryptionVault $vault, string $public_key): ?int {
		if ($public_key === '') {
			return null;
		}
		if (hash_equals((string)$vault->get('uev_public_key'), $public_key)) {
			return intval($vault->get('uev_key_generation'));
		}
		if ($vault->get('uev_pending_key_generation') !== null
				&& hash_equals((string)$vault->get('uev_pending_public_key'), $public_key)) {
			return intval($vault->get('uev_pending_key_generation'));
		}
		return null;
	}

	/** The live $scope vault whose current or pending public key is $public_key, or null. */
	private function clientVaultByPublicKey(string $public_key, string $scope): ?UserEncryptionVault {
		if ($public_key === '') {
			return null;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare("SELECT uev_usr_user_id FROM uev_user_encryption_vaults
			WHERE uev_scope = ? AND (uev_public_key = ? OR uev_pending_public_key = ?) LIMIT 2");
		$stmt->execute(array($scope, $public_key, $public_key));
		$owners = $stmt->fetchAll(PDO::FETCH_COLUMN);
		return (count($owners) === 1) ? UserEncryptionVault::loadForUser(intval($owners[0]), $scope) : null;
	}


	/**
	 * The authserv-id whose Authentication-Results stamps we trust on a pulled
	 * message: the relay's own mail hostname (MailboxRelay::authservId). The
	 * relay's rspamd did the verification and stamps under this name, and
	 * strips every Authentication-Results line a message arrives with
	 * (rspamd_stateless.sh), so it is the one name on the message a sender
	 * cannot have written.
	 *
	 * Empty when the relay row records no hostname at all, which lets the router
	 * fall back to this deployment's own mail hostname — right for a colocated
	 * relay, where they are the same host.
	 */
	private function relayAuthservId(): string {
		if ($this->drain !== null && (string)($this->drain['authserv_id'] ?? '') !== '') {
			return (string)$this->drain['authserv_id'];
		}
		return $this->relay->authservId();
	}

	/**
	 * The user whose vault public key the blob was sealed to (from .meta), or
	 * null. Fallback owner resolution for relay-sealed blobs whose alias grants
	 * changed between seal and pull.
	 */
	private function ownerByPublicKey(string $public_key): ?int {
		if ($public_key === '') {
			return null;
		}
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
		$multi = new MultiUserEncryptionVault(array(
			'public_key' => $public_key,
			'scope'      => UserEncryptionVault::SCOPE_USER,
		));
		$multi->load();
		if ($multi->count() > 0) {
			return intval($multi->get(0)->get('uev_usr_user_id'));
		}
		return null;
	}

	/**
	 * Decide the outcome for recoverable-but-not-yet-storable mail (Fixes 6/7):
	 * HOLD it on the relay while there's a realistic chance of recovery (the
	 * domain is re-enabled, or the owner's grant/vault is restored), and age it
	 * out only once it is older than the grace window — so a permanently
	 * disabled domain or a deleted vault can't accumulate blobs forever.
	 *
	 * Age is measured from received_utc in the .meta, or in a Direct container
	 * (RFC3339, stamped by the relay and immutable), so the decision is stable
	 * across pulls. A missing or unparseable timestamp is treated as "keep
	 * holding" (never age out on doubt). 'hold' is logged only in aggregate by
	 * the caller, never per pass.
	 */
	private function holdOrAgeOut(array $meta, string $spool_id, string $reason): string {
		$grace_days = intval(Globalvars::get_instance()->get_setting('mailbox_relay_orphan_grace_days'));
		if ($grace_days <= 0) {
			$grace_days = 30;
		}
		$received = trim((string)($meta['received_utc'] ?? ''));
		$received_ts = ($received !== '') ? strtotime($received) : false;
		if ($received_ts !== false && $received_ts < (time() - $grace_days * 86400)) {
			error_log('RelaySpoolConsumer: AGED-OUT blob ' . $spool_id . ' (' . $reason
				. ') — held past the ' . $grace_days . '-day grace window (received ' . $received
				. '); dropping.');
			$this->logEnd((string)($meta['sender'] ?? ''), (string)($meta['recipient'] ?? ''), 'A message held for ' . $grace_days . ' days ended unread: '
				. $reason . ' (relay entry ' . $spool_id . ').');
			return 'aged_out';
		}
		return $this->hold(RelayWaiting::WHY_NAME, $reason);
	}

	/** True if routing this spool id already wrote its log lines (a forward stores no row). */
	private function alreadyRouted(string $spool_id): bool {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare("SELECT 1 FROM iel_inbound_email_logs WHERE iel_relay_spool_id = ? LIMIT 1");
		$stmt->execute(array(substr($spool_id, 0, 255)));
		return (bool)$stmt->fetchColumn();
	}

	/** True if a message row already carries this spool id (durable). */
	private function alreadyStored(string $spool_id): bool {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare("SELECT 1 FROM iem_inbound_email_messages WHERE iem_relay_spool_id = ? LIMIT 1");
		$stmt->execute(array($spool_id));
		return (bool)$stmt->fetchColumn();
	}

	/**
	 * The relay's entries as spool id => 'fetched' (its file and .meta are in the
	 * staging directory until the next one is asked for) or 'waiting' (it is not
	 * due; nothing was fetched). Each is written down before it is fetched.
	 *
	 * In this order: what is stored here and only lacks its confirmation; new
	 * mail, oldest first, as the listing is read; mail that is due again; new
	 * Joinery Direct deliveries, then those due again, at most DIRECT_MAX of them
	 * or DIRECT_SECONDS. Of those due again, the one due longest comes first. So
	 * what failed or waits never stands before what is new, all of it gets its
	 * turn, and no delivery is begun while stored mail is not confirmed.
	 *
	 * The listing ends: each page starts after the last id of the one before,
	 * and ids sort by arrival. Returns whether it was read to its end with
	 * nothing torn and nothing left over (B41).
	 */
	private function entries(string $stage, float $deadline): \Generator {
		foreach ($this->waiting as $row) {
			if ($row->get('mrw_why') === RelayWaiting::WHY_STORED && $row->get('mrw_shard') === $this->shard()) {
				$this->unconfirmed[] = $row;
			}
		}
		$this->confirm();

		// The listing is where a pin mismatch surfaces; withApi re-fetches a
		// hosted slot's coordinates once and retries. The fetches below reuse the
		// client the retry settled on.
		$client = null;
		$page = $this->api(function (RelayClient $c) use (&$client) {
			$client = $c;
			return $c->spoolList('', self::LIST_PAGE);
		});
		$after = '';
		$whole = true;
		$listed = array();
		$due = array('seal' => array(), 'direct' => array()); // spool id => size
		$new_direct = array();
		while (!empty($page['entries'])) {
			$from = $after;
			foreach ($page['entries'] as $entry) {
				$id = (string)($entry['id'] ?? '');
				$kind = (string)($entry['kind'] ?? '');
				$after = $id !== '' ? $id : $after;
				if (!preg_match('/^[A-Za-z0-9._-]{1,200}$/', $id) || !isset($due[$kind])) {
					continue;
				}
				$listed[$id] = true;
				$size = isset($entry['size']) ? (int)$entry['size'] : null;
				$row = $this->waiting[$id] ?? null;
				if ($row !== null && $row->get('mrw_shard') !== $this->shard()) {
					$this->put($row, array('mrw_shard' => $this->shard())); // the slot moved, or the relay got a new identity
				}
				if ($row !== null && ($row->isAside() || $row->get('mrw_why') === RelayWaiting::WHY_STORED)) {
					$this->unconfirmed[] = $row; // here, and its confirmation got lost
				} elseif ($row !== null && !$this->isDue($row)) {
					yield $id => 'waiting';
				} elseif ($row !== null) {
					$due[$kind][$id] = $size;
				} elseif ($kind === 'direct') {
					$new_direct[$id] = $size;
				} elseif ($this->fetch($client, $id, $kind, $size, $stage)) {
					yield $id => 'fetched';
				} else {
					$whole = false;
				}
			}
			if (empty($page['more'])) {
				break;
			}
			if (strcmp($after, $from) <= 0) {
				return false; // a listing that does not move on is not read again
			}
			$page = $client->spoolList($after, self::LIST_PAGE);
		}
		$this->forgetGone($listed);
		foreach ($due as &$of_kind) {
			uksort($of_kind, function ($a, $b) {
				return $this->waiting[$a]->at('mrw_until') <=> $this->waiting[$b]->at('mrw_until');
			});
		}
		unset($of_kind);

		foreach ($due['seal'] as $id => $size) {
			if ($this->fetch($client, (string)$id, 'seal', $size, $stage)) {
				yield $id => 'fetched';
			} else {
				$whole = false;
			}
		}
		$this->confirm();

		$ends = min($deadline, microtime(true) + self::DIRECT_SECONDS);
		$asked = 0;
		foreach ($new_direct + $due['direct'] as $id => $size) {
			if ($asked++ >= self::DIRECT_MAX || microtime(true) >= $ends) {
				return false;
			}
			if ($this->fetch($client, (string)$id, 'direct', $size, $stage)) {
				yield $id => 'fetched';
			}
		}
		return $whole;
	}

	/** Is it an entry's turn? Check mail leaves alone what a page's run died on. */
	private function isDue(RelayWaiting $row): bool {
		return ($row->at('mrw_until') ?? 0) <= time() && (PHP_SAPI === 'cli' || !$row->get('mrw_cli_only'));
	}

	/**
	 * Write an entry down and bring its file and .meta into the staging
	 * directory, which then holds no other. False for one that is no longer on
	 * the relay, or whose .meta is not there yet: it is not written down then.
	 */
	private function fetch(RelayClient $client, string $id, string $kind, ?int $size, string $stage): bool {
		foreach (glob($stage . '/*') ?: array() as $file) {
			@unlink($file);
		}
		$row = $this->waiting[$id] ?? null;
		$new = $row === null;
		if ($new) {
			$row = new RelayWaiting(NULL);
			$row->set('mrw_mrl_mailbox_relay_id', intval($this->relay->key));
			$row->set('mrw_spool_id', $id);
			$row->set('mrw_shard', $this->shard());
			$row->set('mrw_kind', $kind);
			$row->set('mrw_why', RelayWaiting::WHY_NEW);
			$row->set('mrw_create_time', RelayWaiting::stamp(time()));
		}
		$this->put($row, array('mrw_open' => PHP_SAPI === 'cli' ? 'cli' : 'web'));
		$this->waiting[$id] = $row;
		$this->fetching = $row;
		$there = true;
		try {
			if ($kind === 'direct' && !$new && $this->stillWaits($client, $row, $size, $stage . '/' . $id . '.meta')) {
				$this->fetching = null;
				return true;
			}
			$got = $client->spoolFetch($id, $kind, $stage . '/' . $id . '.' . $kind);
			if ($size !== null && $got !== $size) {
				throw new RelayClientException(RelayClient::FAIL_LOCAL, $got . ' of its ' . $size . ' bytes are in ' . $stage);
			}
			// A .direct needs no sidecar (its container is self-describing).
			if ($kind === 'seal') {
				$client->spoolFetch($id, 'meta', $stage . '/' . $id . '.meta');
			}
		} catch (RelayClientException $e) {
			if ($e->http_status !== 404) {
				throw $e;
			}
			// Gone since the listing was made, or a torn pair: the relay has not
			// finished writing it, or an old one left half of it behind. A stored
			// one among these only lacks its confirmation (ingestOne asks first).
			$there = is_file($stage . '/' . $id . '.' . $kind) && ($this->alreadyStored($id) || $this->alreadyRouted($id));
			if (!$there && $new) {
				$this->forget($row);
			} elseif (!$there) {
				$this->put($row, array('mrw_open' => '', 'mrw_until' => RelayWaiting::stamp(time() + self::HELD_MIN_SECONDS)));
			}
		}
		$this->fetching = null;
		return $there;
	}

	/**
	 * Does a Direct delivery that waited at its last try still wait? Its .meta is
	 * asked, and the delivery itself is then not fetched (ingestDirect() goes by
	 * the .meta). One that ended the program so often that it is taken home as it
	 * is, is fetched.
	 */
	private function stillWaits(RelayClient $client, RelayWaiting $row, ?int $size, string $meta_path): bool {
		if ($row->get('mrw_why') !== RelayWaiting::WHY_NAME || intval($row->get('mrw_deaths')) >= self::MAX_DEATHS) {
			return false;
		}
		try {
			$client->spoolFetch((string)$row->get('mrw_spool_id'), 'meta', $meta_path);
		} catch (RelayClientException $e) {
			if ($e->http_status !== 404) {
				throw $e;
			}
			return false; // an older relay deleted it: the delivery says everything itself
		}
		$meta = json_decode((string)file_get_contents($meta_path), true);
		return is_array($meta) && DirectRelayIngest::stillWaits($meta, (int)$size);
	}

	/**
	 * A fetch ended the run. When the relay answered and this one entry did not
	 * come, the entry steps aside, or it would end every run at the same place.
	 * So does one this server had no room for, without a strike against it. A
	 * relay that is away, or asks for fewer requests, says nothing about the
	 * entry.
	 */
	private function fetchFailed(RelayClientException $e): void {
		$row = $this->fetching;
		$this->fetching = null;
		if ($row === null) {
			return;
		}
		if ($e->http_status !== 429 && in_array($e->failure_class, array(RelayClient::FAIL_HTTP, RelayClient::FAIL_TIMEOUT), true)) {
			$this->strike($row, 'The relay did not hand it over: ' . $e->getMessage(), false);
		} elseif ($e->failure_class === RelayClient::FAIL_LOCAL) {
			$this->put($row, array('mrw_why' => RelayWaiting::WHY_SITE, 'mrw_reason' => $e->getMessage(), 'mrw_open' => '',
				'mrw_until' => RelayWaiting::stamp(time() + self::HELD_MAX_SECONDS)));
		} elseif ($row->get('mrw_why') === RelayWaiting::WHY_NEW) {
			$this->forget($row);
		} else {
			$this->put($row, array('mrw_open' => ''));
		}
	}

	/** Forget the rows of entries that are on no listing any more and of which nothing is kept here. */
	private function forgetGone(array $listed): void {
		$drain = $this->relay->drainSource();
		$other = $this->drain !== null ? $this->mainShard() : ($drain['pin'] ?? null);
		$keys = array();
		foreach ($this->waiting as $id => $row) {
			if (!isset($listed[$id]) && !$row->isAside() && $row->get('mrw_shard') !== $other) {
				$keys[] = $row->key;
				unset($this->waiting[$id]);
			}
		}
		RelayWaiting::forget($keys);
	}

	/**
	 * Tell the relay what is stored here (POST /relay/spool/ack, ids only), and
	 * forget those rows; the relay deletes its copies. Throws when it does not
	 * answer: the rows then say so, and the next run tells it first.
	 */
	private function confirm(): void {
		$this->confirmed_at = microtime(true);
		foreach (array_chunk($this->unconfirmed, 400) as $rows) {
			$ids = array_map(function ($row) { return (string)$row->get('mrw_spool_id'); }, $rows);
			$this->acked += $this->api(function (RelayClient $c) use ($ids) { return $c->spoolAck($ids); });
			$keys = array();
			foreach ($rows as $row) {
				if (!$row->isAside()) {
					$keys[] = $row->key;
					unset($this->waiting[(string)$row->get('mrw_spool_id')]);
				}
			}
			RelayWaiting::forget($keys);
			array_splice($this->unconfirmed, 0, count($rows));
		}
	}

	/** The identity of the machine this run collects from. */
	private function shard(): string {
		return $this->drain !== null ? (string)$this->drain['pin'] : $this->mainShard();
	}

	private function mainShard(): string {
		return trim((string)$this->relay->get('mrl_identity_fingerprint'));
	}

	/**
	 * One relay call: through the relay row (which follows a moved slot), or
	 * straight to the shard a moved slot left, which has nowhere to follow to.
	 */
	private function api(callable $fn) {
		if ($this->drain === null) {
			return $this->relay->withApi($fn);
		}
		return $fn(RelayClient::forTenant((string)$this->drain['ip'], (string)$this->drain['pin'], $this->relay->tenantSlug()));
	}

	/**
	 * A folder for the entry in hand. The name says the site and the relay, so
	 * that what a run left behind when it died is deleted by the next one: it
	 * runs under the same lock, so no other is using it. What another site or an
	 * earlier version left is deleted when it is a day old.
	 */
	private function stageDir(): ?string {
		$all = sys_get_temp_dir() . '/joinery-relay-pull-';
		$mine = $all . substr(hash('sha256', PathHelper::getSiteRoot()), 0, 10) . '-' . intval($this->relay->key) . '-';
		foreach (glob($all . '*', GLOB_ONLYDIR) ?: array() as $dir) {
			if (@fileowner($dir) === posix_geteuid()
					&& (strpos($dir, $mine) === 0 || (int)@filemtime($dir) < time() - 86400)) {
				$this->cleanup($dir);
			}
		}
		$dir = $mine . bin2hex(random_bytes(6));
		return @mkdir($dir, 0700, true) ? $dir : null;
	}

	private function cleanup(string $dir): void {
		foreach (glob($dir . '/*') ?: array() as $f) {
			@unlink($f);
		}
		@rmdir($dir);
	}
}
