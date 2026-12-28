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
 * Every request is signed with this deployment's relay client identity and
 * pinned to the relay's identity, and the relay scopes every path to this
 * tenant's own spool: ids only, no paths, no root.
 *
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

class RelaySpoolConsumer {

	/** Safety cap on entries taken in per pull pass. Held and failed ones, which stay on the relay, do not count. */
	const DEFAULT_MAX = 500;

	/** The longest an entry that keeps failing is left alone before it is tried again. */
	const RETRY_MAX_SECONDS = 3600;

	/** The most failed entries remembered: the oldest, which are the ones at the head of the listing. */
	const REMEMBERED_MAX = 1000;

	/** How long one pull pass goes on when its caller names no deadline. */
	const MAX_SECONDS = 300;

	/** Entries asked for per page of the relay's listing. */
	const LIST_PAGE = 200;

	/** Advisory-lock class for the per-relay pull lock (74211/74212 are taken). */
	const PULL_LOCK_CLASS = 74213;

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

	/** @var string|null the entry whose artifact is being fetched */
	private $fetching = null;

	public function __construct(MailboxRelay $relay, ?array $drain = null) {
		$this->relay = $relay;
		$this->drain = $drain;
		$this->router = new InboundEmailRouter();
	}

	/**
	 * Pull, store, and ack one batch: at most $max entries taken in, until
	 * $deadline (a microtime(true) value; MAX_SECONDS from now when null), and
	 * always at least one looked at. An entry that failed before and is waiting
	 * for its next try is counted (in 'seals' and 'errors': it is still on the
	 * relay) but not fetched. Returns
	 * ['status'=>'success'|'error'|'skipped', 'message'=>..., 'stored'=>int, 'pending'=>int, 'acked'=>int].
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

		// One pull per relay at a time, enforced here at the chokepoint every pull
		// path passes through (the scheduled reconcile AND the reader's check-mail
		// action). A second caller reports 'skipped' — the running pull is already
		// bringing in the same blobs, so there is nothing for it to add.
		$db = DbConnector::get_instance()->get_db_link();
		$lock = $db->prepare('SELECT pg_try_advisory_lock(?, ?)');
		$lock->execute(array(self::PULL_LOCK_CLASS, intval($this->relay->key)));
		if (!$lock->fetchColumn()) {
			return array('status' => 'skipped', 'message' => 'another pull is already running');
		}
		try {
			return $this->pullLocked($max, $deadline ?? microtime(true) + self::MAX_SECONDS);
		} finally {
			// Session advisory locks are reentrant per connection, so this unlock
			// pairs exactly with the acquire above whatever the body did.
			$unlock = $db->prepare('SELECT pg_advisory_unlock(?, ?)');
			$unlock->execute(array(self::PULL_LOCK_CLASS, intval($this->relay->key)));
		}
	}

	private function pullLocked(int $max, float $deadline): array {
		$stage = $this->stageDir();
		if ($stage === null) {
			return array('status' => 'error', 'message' => 'could not create local staging dir');
		}

		try {
			$seals = 0; $stored = 0; $pending = 0; $errors = 0; $held = 0;
			$acked_ids = array();
			$failure = null;
			$exhausted = false;
			$waiting = 0;
			$failed_ids = array();
			$read_ids = array();
			$entries = $this->entries($stage, array_filter(self::failedBefore(), function ($f) { return $f['until'] > time(); }));
			try {
				foreach ($entries as $spool_id => $kind) {
					$seals++;
					if ($kind === 'waiting') {
						$waiting++;
						$errors++;
						if (microtime(true) >= $deadline) {
							break;
						}
						continue;
					}
					$meta_path = $stage . '/' . $spool_id . '.meta';
					$artifact = $stage . '/' . $spool_id . '.' . $kind;
					try {
						$outcome = $kind === 'direct'
							? $this->ingestDirect($artifact, $meta_path, (string)$spool_id)
							: $this->ingestOne($artifact, $meta_path, (string)$spool_id);
						$read_ids[] = (string)$spool_id;
						if ($outcome === 'stored' || $outcome === 'routed') { $stored++; }
						if ($outcome === 'pending') { $pending++; }
						// 'hold' is recoverable mail we deliberately leave on the relay
						// (domain disabled/unconfigured, or relay-sealed mail's owner not yet
						// resolvable) — do NOT ack it, so a later pull stores it once the
						// domain returns or the owner resolves. It is NOT an error, so it
						// does not inflate the error count or log per pass; the aggregate
						// held count below is the operator-visible signal. Every other
						// non-throwing outcome (stored/pending/dedup/bounce/unroutable/
						// aged_out) is durable or a deliberate ack-drop → safe to ack.
						if ($outcome === 'hold') {
							$held++;
						} else {
							$acked_ids[] = (string)$spool_id;
						}
					} catch (\Throwable $e) {
						$errors++;
						$failed_ids[] = (string)$spool_id;
						error_log('RelaySpoolConsumer: failed on ' . $spool_id . ': ' . $e->getMessage());
						// Do NOT ack — leave it on the relay for a later pull.
					}
					// Held and failed entries stay at the head of the listing, so they are
					// read past without counting: only the deadline bounds how many.
					if ($seals - $held - $errors >= $max || microtime(true) >= $deadline) {
						break;
					}
				}
				// Read to its end, with nothing torn: the generator says so by
				// returning, which a loop left early never lets it do.
				$exhausted = !$entries->valid() && $entries->getReturn();
			} catch (RelayClientException $e) {
				$failure = 'relay API pull failed (' . $e->failure_class . '): ' . $e->getMessage();
				// The relay is there and this one entry did not come: it steps aside
				// too, or it would end every pull at the same place.
				if ($this->fetching !== null
						&& in_array($e->failure_class, array(RelayClient::FAIL_HTTP, RelayClient::FAIL_TIMEOUT), true)) {
					$failed_ids[] = $this->fetching;
				}
			}

			$acked = $this->ack($acked_ids);
			self::rememberFailed($failed_ids, $read_ids);

			if ($held > 0) {
				// One aggregate line per pass — never per-blob (the pull runs every
				// cron pass and held blobs persist across passes).
				error_log('RelaySpoolConsumer: ' . $held . ' blob(s) HELD on the relay '
					. '(domain disabled/unconfigured, owner of relay-sealed mail unresolved, a protected '
					. 'mailbox with no key to seal to, or end-to-end mail sealed in a form or to a key '
					. 'no vault here holds) — the Setup tab names a sealing mailbox that needs repair.');
			}

			$msg = sprintf('pulled %d entr(y/ies): %d stored, %d pending-parse, %d held, %d acked, %d error(s)',
				$seals, $stored, $pending, $held, $acked, $errors)
				. ($waiting > 0 ? ', ' . $waiting . ' of them left for a later try' : '');
			// 'seals' is what this pass read, and it is the only way a caller can
			// tell "the spool is empty" from "this pass moved nothing". A
			// drain-before-wipe depends on that distinction.
			$counts = array('seals' => $seals, 'stored' => $stored, 'pending' => $pending, 'held' => $held,
				'acked' => $acked, 'errors' => $errors);
			if ($failure !== null) {
				// What came before the failure is stored and acked; the rest waits.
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
		}
	}

	/**
	 * Store one spool entry. Returns one of:
	 *   'stored' | 'pending' | 'dedup'  — durable (or handled) → ack;
	 *   'routed'     — transport-sealed mail the router stored, forwarded, filed or
	 *                  dropped with a log line, as it would on a colocated box → ack;
	 *   'unroutable' — genuinely undeliverable (no/malformed recipient) → ack-drop
	 *                  with a loud log;
	 *   'hold'       — recoverable mail whose domain is disabled/unconfigured or
	 *                  whose relay-sealed mail's owner is not yet resolvable → do NOT ack,
	 *                  leave on the relay for a later pull (Fixes 6/7);
	 *   'aged_out'   — a held blob past the grace window → ack-drop with a loud log.
	 * Throws only on a real failure (so the caller leaves it un-acked to retry).
	 */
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
		$container = json_decode((string)file_get_contents($data_path), true);
		if (!is_array($container) || empty($container['recipient'])) {
			error_log('RelaySpoolConsumer: malformed .direct container ' . $spool_id . ' — dropping');
			return 'unroutable';
		}

		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectRelayIngest.php'));
		// Read first: a key that cannot be read leaves the entry on the relay. Inside
		// the opener it would pass for parts sealed to the recipient's own key.
		return DirectRelayIngest::store($container,
			!empty($container['sealed']) ? self::transportOpener($this->relay) : null);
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
	 * store cap, a database blip): the entry stays on the relay, unacked, with
	 * no age-out, because the relay told the sender 250. Anything else is final,
	 * and the log lines it wrote are marked with the spool id so a re-pull after
	 * a lost ack finds them and routes nothing twice.
	 */
	private function routeTransport(string $sealed_raw, string $recipient_raw, array $meta, string $spool_id): string {
		$raw = (new SealedBox())->openDek($sealed_raw, $this->relay->transportSecretKey());
		$auth = $this->router->authFromRelayMeta($meta, $this->relayAuthservId());

		$this->router->takeLoggedIds();
		$code = $this->router->processEmail($raw, $recipient_raw, $auth);
		$log_ids = $this->router->takeLoggedIds();

		if ($code === 75) {
			return 'hold';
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
			return 'hold';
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
			return 'hold';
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
	 * Age is measured from the .meta received_utc (RFC3339, stamped by the
	 * sealer and immutable), so the decision is stable across pulls. A missing
	 * or unparseable timestamp is treated as "keep holding" (never age out on
	 * doubt). 'hold' is logged only in aggregate by the caller, never per pass.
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
			return 'aged_out';
		}
		return 'hold';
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
	 * The relay's complete entries, oldest first, as spool id => kind ('seal' or
	 * 'direct'): each is fetched into the staging directory (the artifact and
	 * its .meta) when it is asked for and removed when the next one is, on one
	 * keep-alive connection. A fetch that fails mid-entry removes what it wrote,
	 * so a torn pair is never handed out.
	 *
	 * The listing ends: each page starts after the last id of the one before,
	 * and ids sort by arrival. Returns whether nothing on it was torn (B41).
	 *
	 * @param array $waiting spool id => anything: entries not to fetch now, handed out as kind 'waiting'
	 */
	private function entries(string $stage, array $waiting = array()): \Generator {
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
		while (!empty($page['entries'])) {
			$from = $after;
			foreach ($page['entries'] as $entry) {
				$id = (string)($entry['id'] ?? '');
				$kind = (string)($entry['kind'] ?? '');
				$after = $id !== '' ? $id : $after;
				if (!preg_match('/^[A-Za-z0-9._-]+$/', $id) || !in_array($kind, array('seal', 'direct'), true)) {
					continue;
				}
				if (isset($waiting[$id])) {
					yield $id => 'waiting';
					continue;
				}
				$this->fetching = $id;
				$client->spoolFetch($id, $kind, $stage . '/' . $id . '.' . $kind);
				$this->fetching = null;
				$torn = false;
				try {
					$client->spoolFetch($id, 'meta', $stage . '/' . $id . '.meta');
				} catch (RelayClientException $e) {
					// A .direct needs no sidecar (its container is self-describing);
					// a .seal without one is a torn pair and is left for the next pull.
					$torn = $kind === 'seal';
				}
				if ($torn) {
					$whole = false;
				} else {
					yield $id => $kind;
				}
				@unlink($stage . '/' . $id . '.' . $kind);
				@unlink($stage . '/' . $id . '.meta');
			}
			if (empty($page['more'])) {
				break;
			}
			if (strcmp($after, $from) <= 0) {
				return false; // a listing that does not move on is not read again
			}
			$page = $client->spoolList($after, self::LIST_PAGE);
		}
		return $whole;
	}

	/**
	 * The entries that failed, and when each may be tried again: spool id =>
	 * ['failures' => int, 'until' => epoch]. Kept in the managed setting
	 * mailbox_relay_pull_failures, one map for every shard (a spool id is unique).
	 */
	private static function failedBefore(): array {
		$stored = json_decode((string)Globalvars::get_instance()->get_setting('mailbox_relay_pull_failures', true, true), true);
		$out = array();
		foreach (is_array($stored) ? $stored : array() as $id => $f) {
			if (is_array($f) && isset($f['failures'], $f['until'])) {
				$out[(string)$id] = array('failures' => (int)$f['failures'], 'until' => (int)$f['until']);
			}
		}
		return $out;
	}

	/**
	 * Record the entries that failed in this pass, each left alone twice as long
	 * as the time before (2 minutes, 4, 8, ...) up to RETRY_MAX_SECONDS, and
	 * forget the ones that were read. One not met again for a day after its wait
	 * is no longer on the relay and is forgotten too. Not remembering costs only
	 * an earlier try, so it never fails the pull.
	 */
	private static function rememberFailed(array $failed_ids, array $read_ids): void {
		$before = self::failedBefore();
		$after = array_diff_key($before, array_flip($read_ids));
		foreach ($failed_ids as $id) {
			$failures = ($before[$id]['failures'] ?? 0) + 1;
			$after[$id] = array('failures' => $failures,
				'until' => time() + (int)min(self::RETRY_MAX_SECONDS, 60 * 2 ** min($failures, 10)));
		}
		$after = array_filter($after, function ($f) { return $f['until'] > time() - 86400; });
		ksort($after, SORT_STRING);
		$after = array_slice($after, 0, self::REMEMBERED_MAX, true);
		if ($after == $before) {
			return;
		}
		try {
			Setting::put('mailbox_relay_pull_failures', $after ? json_encode($after) : '');
		} catch (\Throwable $e) {
			error_log('RelaySpoolConsumer: could not remember which entries failed: ' . $e->getMessage());
		}
	}

	/**
	 * Delete the durably-stored entries on the relay — the ack: one signed
	 * POST /relay/spool/ack, ids only. The relay resolves them inside this
	 * tenant's spool and rejects anything with a path separator. Returns the
	 * count acked.
	 */
	private function ack(array $spool_ids): int {
		if (empty($spool_ids)) {
			return 0;
		}
		$ids = array();
		foreach ($spool_ids as $id) {
			// spool ids are our own <unixnano>-<hex>; keep only safe chars defensively.
			$safe = preg_replace('/[^A-Za-z0-9._-]/', '', $id);
			if ($safe !== '') { $ids[] = $safe; }
		}
		if (empty($ids)) {
			return 0;
		}
		try {
			$acked = 0;
			foreach (array_chunk($ids, 400) as $chunk) {
				$acked += $this->api(function (RelayClient $c) use ($chunk) { return $c->spoolAck($chunk); });
			}
			return $acked;
		} catch (RelayClientException $e) {
			error_log('RelaySpoolConsumer: ack failed (' . $e->failure_class . '): ' . $e->getMessage());
			return 0;
		}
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

	private function stageDir(): ?string {
		$dir = sys_get_temp_dir() . '/joinery-relay-pull-' . bin2hex(random_bytes(6));
		return @mkdir($dir, 0700, true) ? $dir : null;
	}

	private function cleanup(string $dir): void {
		foreach (glob($dir . '/*') ?: array() as $f) {
			@unlink($f);
		}
		@rmdir($dir);
	}
}
