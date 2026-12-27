<?php
/**
 * RelayMapSync - push this tenant's map fragment to the relay.
 *
 * (specs/relay_without_a_shell.md, specs/mailbox_relay_shared_fleet.md § Map
 * sync). Builds the fragment with RelayMapExporter and sends it as one signed
 * PUT /relay/fragment; the relay's root path unit validates it against the
 * tenant's root-owned domain allowlist, derives the Postfix maps, reloads, and
 * the VALIDATION VERDICT comes back in the response. That relay-side step is
 * where the domain-claim boundary is enforced, so a rejected fragment surfaces
 * here as an error (the relay keeps serving the last accepted fragment).
 *
 * On success it records the synced version + push time so the health checks
 * can report map freshness.
 *
 * Called both push-on-change (whenever a domain/alias changes) and on the
 * periodic reconcile (the relay reconcile scheduled task), so freshness beats the
 * reject_unmatched gate.
 *
 * @version 2.9 - once(): one push after a piece of work, outside its transaction
 * @version 2.8 - what a push came to is kept on a page view too
 * @version 2.7 - pushedHash(): the stored map hash includes the relay's identity pin, so a map pushed to one
 *                machine is owed again to another (a moved slot's new shard never went without its addresses)
 * @version 2.6 - every push attempt records its outcome on the relay row (mrl_last_push_attempt_time,
 *                mrl_last_push_result, mrl_last_push_reason: a fixed code, never the relay's own words), so the
 *                relay_status agent word can say why a map is not moving (jeremytunnell, 2026-11-01)
 * @version 2.5 - rotationRefusal(): a mail key rotation does not commit while the relay
 *                may still seal to the old key, or may still hold mail sealed to it
 *                (specs/client_custody_mail.md B33, B41)
 * @version 2.4 - a relay row without an identity pin is an ERROR, not a skip
 * @version 2.3 - the ssh era is over: the API is the only push path
 * @version 2.2 - a relay with an identity pin takes the fragment as a signed
 *                PUT /relay/fragment and answers the merge verdict in the response;
 *                a tunnel relay keeps the rsync + joinery-merge flow
 *                (specs/relay_without_a_shell.md)
 * @version 2.1 - fragment push + merge-verdict flow
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayMapExporter.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayClient.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));

class RelayMapSync {

	/**
	 * Best-effort immediate push after a routing change (a new alias must not
	 * bounce during the reconcile gap). No-op when there is no relay; swallows
	 * failures (the periodic reconcile retries).
	 */
	public static function onChange(): void {
		if (self::$holding > 0) {
			self::$waiting = true;
			return;
		}
		try {
			$relay = MailboxRelay::active();
			if ($relay !== null) {
				self::push($relay);
			}
		} catch (\Throwable $e) {
			error_log('RelayMapSync::onChange push failed: ' . $e->getMessage());
		}
	}

	/** How many once() calls are open, and whether a change made in one waits for its push. */
	private static $holding = 0;
	private static $waiting = false;

	/**
	 * Run $work, and tell the relay once after it of whatever it changed. Goes
	 * AROUND a transaction: the relay is called with no row locked, and is
	 * never told of a change that was taken back.
	 */
	public static function once(callable $work) {
		self::$holding++;
		try {
			return $work();
		} finally {
			self::$holding--;
			if (self::$holding === 0 && self::$waiting) {
				self::$waiting = false;
				self::onChange();
			}
		}
	}

	/**
	 * Why a rotation of the `mail` key may not commit yet, or null
	 * (specs/client_custody_mail.md B33).
	 *
	 * The commit retires the old key. A relay that seals Fortress mail to the
	 * mail key names the NEW one once the begin push has landed; until then it
	 * still seals to the old one, and mail sealed to a retired key is lost. So
	 * the commit waits for two things: the relay has accepted the map as it
	 * stands now (its recorded hash is this map's; commit does not push, the
	 * begin listener and the reconcile do), and a pull has DRAINED the relay's
	 * listing since that push (mrl_last_pull_drained_time: read to its end, not
	 * stopped at its cap), so everything it sealed to the old key before the
	 * switch is stored and on the rotation's walk (B41). Nothing to wait for without a relay, or with one that
	 * seals Fortress mail to the transport key (RelayVersion::sealsForBrowsers).
	 */
	public static function rotationRefusal(): ?string {
		$relay = MailboxRelay::active();
		if ($relay === null || !RelayVersion::sealsForBrowsers($relay)) {
			return null;
		}
		$wait = 'Your mail relay has not switched to your new key yet. Try again in a minute: '
			. 'finishing now would leave mail it is still sealing to the old key unreadable.';
		try {
			$hash = self::pushedHash($relay, (new RelayMapExporter($relay))->build());
		} catch (\Throwable $e) {
			error_log('RelayMapSync::rotationRefusal: map build failed: ' . $e->getMessage());
			return $wait;
		}
		if ($hash !== (string)$relay->get('mrl_map_content_hash')) {
			return $wait;
		}
		$when = function (string $col) use ($relay) {
			$v = trim((string)$relay->get($col));
			return ($v === '') ? false : strtotime($v . ' UTC');
		};
		$pushed = $when('mrl_last_push_time');
		$drained = $when('mrl_last_pull_drained_time');
		if ($pushed !== false && ($drained === false || $drained <= $pushed)) {
			return $wait;
		}
		return null;
	}

	/**
	 * The ONE hash formula for a built artifact set. push() records it and
	 * checkRelayMapFresh() compares against it — both must call this, never an
	 * inline hash, or freshness becomes a permanent false alarm. Hashes the
	 * DETERMINISTIC fragment (version 0, before push() stamps the real one).
	 */
	public static function contentHash(array $artifacts): string {
		return hash('sha256', (string)($artifacts['fragment'] ?? ''));
	}

	/**
	 * What mrl_map_content_hash holds: this map AS PUSHED TO THIS MACHINE. The
	 * relay's identity pin is part of it, so a map the row remembers pushing
	 * never counts as pushed to a different machine (a slot moved to another
	 * shard, a relay replaced): that machine holds none of this site's
	 * addresses until the map is pushed to it. Every reader of the stored hash
	 * compares against this, never against contentHash() alone.
	 */
	public static function pushedHash(MailboxRelay $relay, array $artifacts): string {
		return hash('sha256', self::contentHash($artifacts) . "\n" . trim((string)$relay->get('mrl_identity_fingerprint')));
	}

	/**
	 * Build and push the fragment to the given relay. The push is skipped (no
	 * SSH) when the freshly-built fragment is byte-identical to the last one
	 * pushed, so this is cheap to call every reconcile pass and on every routing
	 * change. Pass $force=true to re-push regardless (e.g. after a rebuild wipes
	 * the relay). Returns ['status'=>'success'|'error'|'skipped', 'message'=>...,
	 * 'version'=>int]. Never throws — a sync failure is reported, not fatal (the
	 * relay keeps running the last accepted fragment).
	 */
	public static function push(MailboxRelay $relay, bool $force = false): array {
		$result = self::attemptPush($relay, $force);
		self::recordAttempt($relay, $result);
		return $result;
	}

	/**
	 * The outcome of a push, as a fixed code: what relay_status reports. Read
	 * from the result's message, whose openings push writes itself; the
	 * relay's own wording after them is never kept.
	 */
	public static function outcomeCode(array $result): string {
		$message = (string)($result['message'] ?? '');
		$codes = array(
			'map unchanged'                          => 'unchanged',
			'relay has no public address'            => 'no_address',
			'relay has no identity pin'              => 'no_identity',
			'map build failed'                       => 'build_failed',
			'built fragment is not valid JSON'       => 'bad_fragment',
			'fragment push failed'                   => 'unreachable',
			'the relay did not apply the fragment'   => 'timeout',
			'the relay could not apply the fragment' => 'apply_error',
			'the relay answered the fragment push'   => 'no_verdict',
			'merge rejected the fragment'            => 'rejected',
			'merge validated the fragment but'       => 'not_installed',
			'merge served fragment'                  => 'stale_version',
		);
		foreach ($codes as $opening => $code) {
			if (strncmp($message, $opening, strlen($opening)) === 0) {
				return $code;
			}
		}
		return (($result['status'] ?? '') === 'success') ? 'pushed' : 'other';
	}

	/** Write a push's outcome onto the relay row. Never throws: the push's own result stands. */
	private static function recordAttempt(MailboxRelay $relay, array $result): void {
		if (!$relay->key) {
			return;
		}
		try {
			SystemBase::server_initiated_write(function () use ($relay, $result) {
				MailboxRelay::updateColumns(intval($relay->key), array(
					'mrl_last_push_attempt_time' => gmdate('Y-m-d H:i:s'),
					'mrl_last_push_result'       => in_array($result['status'] ?? '', array('success', 'skipped', 'error'), true) ? $result['status'] : 'error',
					'mrl_last_push_reason'       => self::outcomeCode($result),
				));
			});
		} catch (\Throwable $e) {
			error_log('RelayMapSync: could not record the push outcome: ' . $e->getMessage());
		}
	}

	private static function attemptPush(MailboxRelay $relay, bool $force): array {
		if (!$relay->usesRelayApi()) {
			// An error, not a skip: the relay is routing this deployment's mail on
			// a map this server can no longer update.
			return array('status' => 'error', 'message' => 'relay has no identity pin (it predates the relay API) and cannot be reached — create a new relay and delete this row');
		}
		if (trim((string)$relay->get('mrl_public_ip')) === '') {
			return array('status' => 'skipped', 'message' => 'relay has no public address yet');
		}

		try {
			$exporter = new RelayMapExporter($relay);
			$artifacts = $exporter->build();
		} catch (\Throwable $e) {
			return array('status' => 'error', 'message' => 'map build failed: ' . $e->getMessage());
		}

		$hash = self::pushedHash($relay, $artifacts);
		if (!$force && $hash === (string)$relay->get('mrl_map_content_hash')) {
			return array('status' => 'skipped', 'message' => 'map unchanged',
				'version' => intval($relay->get('mrl_map_version')));
		}

		// Stamp the real version into the pushed copy (the built fragment is
		// deterministic at version 0 so the hash-skip works). The merge verdict
		// echoes fragment_version, which proves the merge saw THIS push and not
		// a stale drop.
		$version = intval($relay->get('mrl_map_version')) + 1;
		$fragment = json_decode($artifacts['fragment'], true);
		if (!is_array($fragment)) {
			return array('status' => 'error', 'message' => 'built fragment is not valid JSON');
		}
		$fragment['version'] = $version;
		$fragment_body = self::encodeFragmentBody($fragment);

		// One signed PUT; root's path unit on the relay performs the merge and
		// the response IS the verdict. A transport failure returns without
		// touching the bookkeeping, so the next reconcile retries.
		try {
			$answer = $relay->withApi(function (RelayClient $c) use ($fragment_body) { return $c->putFragment($fragment_body); });
		} catch (RelayClientException $e) {
			return array('status' => 'error', 'message' => 'fragment push failed (' . $e->failure_class . '): ' . $e->getMessage());
		} catch (\Throwable $e) {
			return array('status' => 'error', 'message' => $e->getMessage());
		}
		if (($answer['status'] ?? '') === 'timeout') {
			return array('status' => 'error', 'message' => 'the relay did not apply the fragment in time — will retry');
		}
		if (($answer['status'] ?? '') === 'error') {
			return array('status' => 'error', 'message' => 'the relay could not apply the fragment: '
				. (string)($answer['reason'] ?? 'unknown reason'));
		}
		$verdict = isset($answer['merge']) && is_array($answer['merge']) ? $answer['merge'] : array();
		if (($answer['status'] ?? '') === 'rejected' && !isset($verdict['status'])) {
			$verdict = array('status' => 'rejected', 'reason' => (string)($answer['reason'] ?? 'rejected'));
		}
		if (!isset($verdict['status'])) {
			return array('status' => 'error', 'message' => 'the relay answered the fragment push with no merge verdict');
		}
		if (($verdict['status'] ?? '') !== 'ok') {
			return array('status' => 'error', 'message' => 'merge rejected the fragment: '
				. (string)($verdict['reason'] ?? 'unknown reason'));
		}
		if (empty($verdict['installed'])) {
			return array('status' => 'error', 'message' => 'merge validated the fragment but could not install the maps');
		}
		if (intval($verdict['fragment_version'] ?? -1) !== $version) {
			return array('status' => 'error', 'message' => 'merge served fragment v'
				. intval($verdict['fragment_version'] ?? -1) . ', expected v' . $version . ' — will retry');
		}

		$relay->set('mrl_map_version', $version);
		$relay->set('mrl_map_content_hash', $hash);
		$relay->set('mrl_last_push_time', gmdate('Y-m-d H:i:s'));
		// The relay has the map now, whatever request sent it, a page view too
		// (the Mail Apps page settles its switch as it opens).
		SystemBase::server_initiated_write(function () use ($relay) { $relay->save(); });

		return array('status' => 'success', 'message' => 'map v' . $version . ' pushed', 'version' => $version);
	}

	/**
	 * Encode the fragment for the shard-side merge. The merge's typed
	 * unmarshal requires 'recipients' and 'domains' to be JSON OBJECTS even
	 * when empty — PHP's empty array would encode as [] and reject the whole
	 * fragment (a domainless deployment's first push hits exactly this).
	 */
	public static function encodeFragmentBody(array $fragment): string {
		foreach (array('recipients', 'domains') as $map_field) {
			if (array_key_exists($map_field, $fragment) && $fragment[$map_field] === array()) {
				$fragment[$map_field] = (object)array();
			}
		}
		return json_encode($fragment, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
	}

}
