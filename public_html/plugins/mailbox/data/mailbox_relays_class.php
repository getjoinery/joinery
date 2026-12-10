<?php
/**
 * MailboxRelay - the hardened ingest relay a deployment is fronted by.
 *
 * (specs/relay_without_a_shell.md). A relay-fronted deployment puts a minimal,
 * disposable VPS at the public MX: Postfix + verify milters + the Go sealing
 * binary, and one HTTPS listener the relay serves itself - no PHP, no DB, no
 * web, no shell. It seals each accepted message to the recipient's public key
 * and spools ciphertext; the plane pulls sealed blobs over the relay's own API,
 * signed with its relay client identity and pinned to the relay's identity
 * (RelayClient).
 *
 * There is at most ONE active relay per deployment - once a relay exists it is
 * the MX for ALL hosted domains (a mixed MX would leak the origin), so this row
 * is effectively a singleton (see active()). It holds the relay's address and
 * identity pin, the alias-map sync bookkeeping the health checks read, the last
 * health answer, and the AMBIENT TRANSPORT KEYPAIR:
 *
 *   - relay-sealed mail is sealed at the relay to the owner's own vault public key -
 *     only a session opens it.
 *   - Standard/Private mail is sealed at the relay to this transport keypair,
 *     whose secret Joinery holds ambiently (sealed at rest under SecretBox). The
 *     pull consumer opens those blobs immediately and runs today's ingest. The
 *     transport wrapping exists so the relay disk never holds plaintext at rest
 *     for ANY level; it is transit protection, not a security-level guarantee.
 *
 * mailbox mustn't hard-depend on server_manager, so the relay's identity lives
 * here, not on a ManagedNode. mrl_mgn_managed_node_id links to the server_manager
 * node when one exists (the dashboard card, in the disposable posture).
 *
 * The relay stack is TENANCY-NATIVE (specs/mailbox_relay_shared_fleet.md): on
 * the relay this deployment is one tenant - identified by mrl_tenant_slug -
 * with its own spool directory and registry entry. A self-hosted relay is a
 * fleet of one (slug 'main'); a hosted fleet slot (mrl_is_hosted) carries the
 * coordinates the fleet service returned at enrollment. Either way this row
 * remains the deployment's ONE relay, so active() stays a singleton.
 *
 * @version 1.20 - active() throws when the relay cannot be read; null is only no table or no enabled row
 * @version 1.19 - testHealth(): Test Relay Health in one place, for the button and for the end of a relay rollout
 * @version 1.18 - pickupSince(), pickupAlarmed(): a relay never pulled is measured from when its row was made, so a new relay
 *                 is not called stopped before it could first be reached
 * @version 1.17 - drainSource() serves a self-hosted relay too: the server an update by name move replaced
 *                 (specs/server_rollouts.md D3a)
 * @version 1.16 - mrl_sro_server_rollout_id: the rollout that gave the relay its identity (specs/server_rollouts.md D2)
 * @version 1.15 - mrl_drain_public_ip, mrl_drain_identity_fingerprint, mrl_drain_authserv_id and drainSource(): the shard
 *                 a moved hosted slot still collects from; mrl_coordinates_check_time
 * @version 1.14 - withApi() re-fetches a hosted slot's coordinates after any failure a moved, replaced or updated
 *                 shard explains (not only a pin mismatch), once per row in a request: recoverCoordinates()
 * @version 1.13 - the cached ping answer and the first transport key save as server-initiated writes: a Setup page view makes both
 * @version 1.12 - the transport key is X-Wing only: mrl_transport_secret_retired_sealed, mrl_transport_replaced_time, transportKeyIsOld(),
 *                 retiredTransportSecretMayGo() and transportSecretFor() are gone
 * @version 1.11 - mrl_last_push_attempt_time, mrl_last_push_result, mrl_last_push_reason: the last map push attempt's outcome
 * @version 1.10 - an old 32-byte transport key is replaced by an X-Wing one once the relay seals to it
 *                 (RelayVersion::sealsPostQuantum); mrl_transport_secret_retired_sealed keeps the old secret for
 *                 mail already in the spool (specs/post_quantum_sealing.md R7); transportSecretFor()
 * @version 1.9 - mrl_last_test_time: when Test Relay Health last ran
 * @version 1.8 - mrl_last_pull_drained_time: the last pull that emptied the relay's listing
 * @version 1.7.1 - comment wording: Private plus the relay-sealing and sending-lock add-ons
 * @version 1.7 - mrl_pickup_alarm_time and pickupTransition(): the reconcile pass announces
 *                once when mail stops being picked up off the relay, and once when it resumes
 * @version 1.6 - the ssh era is over: the tunnel and ssh columns and helpers are gone; a
 *                row without an identity pin is unreachable and says so (no_identity)
 * @version 1.5 - the relay API: RelayClient (pinned HTTPS, signed requests); pollHealth()
 *                records the failure class (specs/relay_without_a_shell.md)
 * @version 1.4 - readHealth() carries the relay's Postfix queue depth (NULL when
 *                unknown, never 0); provisionedVersion() and queuedCount()
 *                (specs/mailbox_relay_upgrade_without_server_manager.md)
 * @version 1.3 - scanner health: readHealth()/pollHealth() and the cached answer
 *                (specs/mailbox_relay_scanner_health.md)
 * @version 1.2 - tenant coordinates (slug, hosted-slot fields) + derived
 *                pull-account/spool/fragment-path helpers; recorded authserv-id
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayClient.php'));

class MailboxRelayException extends SystemBaseException {}

class MailboxRelay extends SystemBase {
	public static $prefix = 'mrl';
	public static $tablename = 'mrl_mailbox_relays';
	public static $access_class = 'config';
	public static $pkey_column = 'mrl_mailbox_relay_id';

	protected static $foreign_key_actions = [
		// server_manager's table, named: a site without that plugin has no
		// model to find it by.
		'mrl_mgn_managed_node_id' => ['action' => 'null', 'source_table' => 'mgn_managed_nodes'],
		'mrl_sro_server_rollout_id' => ['action' => 'null', 'source_table' => 'sro_server_rollouts'],
	];

	// A relay row owns no dependent rows (the message/spool link is by value, not
	// FK), so a permanent delete cascades to nothing.

	public static $field_specifications = array(
		'mrl_mailbox_relay_id'   => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'mrl_name'               => array('type'=>'varchar(100)'),
		// mrl_public_ip is the public MX IP that mail DNS points at.
		'mrl_public_ip'          => array('type'=>'varchar(64)'),
		// This deployment's tenant identity on the relay (the registry entry and
		// spool directory derive from it, and every signed request names it).
		// 'main' on a self-hosted fleet of one; fleet-assigned on a hosted slot.
		'mrl_tenant_slug'        => array('type'=>'varchar(28)', 'default'=>'main'),
		// Hosted fleet slot (specs/mailbox_relay_shared_fleet.md § Enrollment):
		// true when this relay is a slot on the operator's shared fleet. The MX
		// hostname is the operator-controlled per-tenant A record tenants point
		// their domains' MX at; the slot id is the enrollment's remote handle.
		'mrl_is_hosted'          => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'mrl_mx_hostname'        => array('type'=>'varchar(255)'),
		'mrl_fleet_slot_id'      => array('type'=>'int8'),
		// The name the relay's milters stamp Authentication-Results under — its
		// own mail hostname, and the only authserv-id trusted on a pulled message
		// (InboundEmailRouter::authFromRelayMeta). It is NOT the MX hostname on a
		// fleet slot: the MX name is per-tenant, while the stamp carries the
		// shard's. Empty falls back to the MX hostname, which is the same host on
		// a self-hosted relay.
		'mrl_authserv_id'        => array('type'=>'varchar(255)'),
		// A hosted slot its operator moved to another shard: the shard it left,
		// which still holds mail for this site and is collected from too until
		// the coordinates stop naming it (RelaySpoolConsumer's second argument).
		'mrl_drain_public_ip'            => array('type'=>'varchar(64)'),
		'mrl_drain_identity_fingerprint' => array('type'=>'varchar(64)'),
		'mrl_drain_authserv_id'          => array('type'=>'varchar(255)'),
		// When a hosted slot's coordinates were last asked for (FleetClient::refreshCoordinates).
		'mrl_coordinates_check_time'     => array('type'=>'timestamp(6)'),
		// A relay without a shell (specs/relay_without_a_shell.md): the SPKI
		// fingerprint the plane pins on every connection, and the Ed25519 key the
		// birth report was signed with. Every path to the relay goes through
		// RelayClient with this pin; a row without one cannot be reached and says
		// so (it predates the relay API).
		'mrl_identity_fingerprint' => array('type'=>'varchar(64)'),
		'mrl_identity_public_key'  => array('type'=>'varchar(64)'),
		// The class of the last ping failure (RelayClient::FAIL_*), '' after a
		// success: distinguishes a dead machine from an updated one whose pin has
		// not landed from a clock problem.
		'mrl_last_health_failure'  => array('type'=>'varchar(32)'),
		// Ambient transport keypair (Standard/Private sealing). Public key is
		// cleartext; the secret is sealed at rest under SecretBox and only opened
		// in-process by the pull consumer.
		'mrl_transport_public_key'   => array('type'=>'text'),
		'mrl_transport_secret_sealed'=> array('type'=>'text'),
		'mrl_transport_key_generation'=> array('type'=>'int4', 'is_nullable'=>false, 'default'=>1),
		// Relay-fronted mode active. When true, the MTA-stack decommission and the
		// health retargeting apply.
		'mrl_is_enabled'         => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// Alias-map sync bookkeeping. mrl_map_content_hash is the sha256 of the last
		// successfully pushed map; the sync compares a freshly-built map's hash to it
		// and pushes only on a real change (so any routing edit is picked up
		// automatically, and forward-counter churn never triggers a push).
		// mrl_map_version counts successful pushes, for display/health.
		'mrl_map_version'        => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0),
		'mrl_map_content_hash'   => array('type'=>'varchar(64)'),
		'mrl_last_push_time'     => array('type'=>'timestamp(6)'),
		// The LAST push attempt, whatever came of it (RelayMapSync::push):
		// success, skipped or error, and a fixed reason code
		// (RelayMapSync::outcomeCode) — never the relay's own words. What the
		// relay_status agent word reports when a map is not moving.
		'mrl_last_push_attempt_time' => array('type'=>'timestamp(6)'),
		'mrl_last_push_result'       => array('type'=>'varchar(10)'),
		'mrl_last_push_reason'       => array('type'=>'varchar(20)'),
		'mrl_last_pull_time'     => array('type'=>'timestamp(6)'),
		// The last pull that read the relay's listing to its end (not stopped at its
		// cap, no torn or failed entry) and processed all of it: everything the
		// relay had spooled before that pull began is now stored or held. A mail
		// key rotation's commit waits for one after the push that named the new
		// key (RelayMapSync::rotationRefusal, specs/client_custody_mail.md B41).
		'mrl_last_pull_drained_time' => array('type'=>'timestamp(6)'),
		// When the reconcile pass announced that pickup had stopped; NULL while
		// pickup is healthy. The alarm is raised once and cleared on the next pull
		// that reaches the relay, so a relay that stays broken is not re-announced.
		'mrl_pickup_alarm_time'  => array('type'=>'timestamp(6)'),
		// Held blobs from the last pull: recoverable mail left on the relay
		// because its domain is disabled/unconfigured or its relay-sealed mail's owner is
		// not yet resolvable (specs/mailbox_data_loss_fixes.md, Fixes 6/7). A
		// live gauge — held blobs are re-counted each pull until the domain
		// returns / the owner resolves, or they age out past the grace window.
		'mrl_last_pull_held'     => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
		// Last answer to joinery-ping, cached (specs/mailbox_relay_scanner_health.md).
		// Cached rather than probed on demand for two reasons: an SSH round-trip does
		// not belong in a page render, and an unreachable relay is exactly when a
		// last-seen answer is worth most. The stored shape is readHealth()'s output.
		'mrl_last_health_json'   => array('type'=>'text'),
		'mrl_last_health_time'   => array('type'=>'timestamp(6)'),
		// When someone last pressed Test Relay Health: the Relay section reads the
		// leak test's result against it (waiting, passed, failed, never came back).
		'mrl_last_test_time'     => array('type'=>'timestamp(6)'),
		'mrl_mgn_managed_node_id'=> array('type'=>'int8'),
		// Cloud-provisioned relays (specs/mailbox_relay_cloud_provisioning.md):
		// the customer-account instance a destroy/rebuild targets.
		'mrl_cloud_provider'     => array('type'=>'varchar(32)'),
		'mrl_cloud_instance_id'  => array('type'=>'varchar(50)'),
		// The server rollout that gave the relay its current identity
		// (specs/server_rollouts.md D2): the owner's relay-change popup reads
		// who started it and when it finished (MailboxRelayPin::updateFor).
		'mrl_sro_server_rollout_id' => array('type'=>'int8'),
		'mrl_create_time'        => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'mrl_update_time'        => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'mrl_delete_time'        => array('type'=>'timestamp(6)'),
	);


	/**
	 * The single active (enabled, non-deleted) relay, or null on a colocated
	 * deployment. Callers gate every relay behaviour on this being non-null.
	 *
	 * Null means there is no relay: no enabled row, or no table yet (before
	 * update_database). A read that fails is not that answer and throws,
	 * because "no relay" sends from the box's own address, which is what a
	 * relay exists to hide.
	 *
	 * @throws RuntimeException when the relay cannot be read
	 */
	public static function active(): ?MailboxRelay {
		try {
			$db = DbConnector::get_instance()->get_db_link();
			if (!$db->query("SELECT to_regclass('mrl_mailbox_relays') IS NOT NULL")->fetchColumn()) {
				return null;
			}
			$id = $db->query(
				"SELECT mrl_mailbox_relay_id FROM mrl_mailbox_relays
				  WHERE mrl_is_enabled = true AND mrl_delete_time IS NULL
				  ORDER BY mrl_mailbox_relay_id ASC LIMIT 1"
			)->fetchColumn();
			if ($id === false || $id === null) {
				return null;
			}
			return new MailboxRelay(intval($id), TRUE);
		} catch (\Throwable $e) {
			throw new RuntimeException('Whether a relay fronts this deployment cannot be read: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * Generate the ambient transport keypair if this relay has none yet, sealing
	 * the secret under SecretBox. Returns the public key the map should carry.
	 */
	public function ensureTransportKeypair(): string {
		$existing = (string)$this->get('mrl_transport_public_key');
		if ($existing !== '') {
			return $existing;
		}
		require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
		require_once(PathHelper::getIncludePath('includes/SecretBox.php'));
		$kp = (new SealedBox())->generateKeypair();
		$sealed_secret = (new SecretBox())->seal('mrl_mailbox_relays.mrl_transport_secret_sealed', $kp['secret']);
		$this->set('mrl_transport_public_key', $kp['public']);
		$this->set('mrl_transport_secret_sealed', $sealed_secret);
		// Minted the first time the address list needs it, which can be a
		// Setup page view building that list: the platform's key, no person's act.
		SystemBase::server_initiated_write(function () { $this->save(); });
		return $kp['public'];
	}

	/** This deployment's tenant identity on the relay ('main' when unset). */
	public function tenantSlug(): string {
		$slug = strtolower(trim((string)$this->get('mrl_tenant_slug')));
		return preg_match('/^[a-z0-9][a-z0-9-]{0,27}$/', $slug) ? $slug : 'main';
	}

	/**
	 * The name this relay's milters stamp Authentication-Results under, and so
	 * the only authserv-id trusted on a message pulled from it
	 * (InboundEmailRouter::authFromRelayMeta).
	 *
	 * The recorded value wins, because on a hosted fleet slot it is the only
	 * correct answer: the MX hostname there is a per-tenant name the shard never
	 * stamps under. The MX hostname is the fallback for a self-hosted relay, where
	 * the two are the same host. Empty when neither is a hostname — mrl_name is a
	 * label on a fleet slot, never a host.
	 */
	public function authservId(): string {
		foreach (array('mrl_authserv_id', 'mrl_mx_hostname', 'mrl_name') as $field) {
			$host = strtolower(trim((string)$this->get($field)));
			if ($host !== '' && strpos($host, '.') !== false) {
				return $host;
			}
		}
		return '';
	}

	/**
	 * The relay this one replaced while it still holds mail for this site: the
	 * shard a moved hosted slot left, or the server an update by name move
	 * replaced (RelayRolloutPayload::handOver). ['ip', 'pin', 'authserv_id'],
	 * or null.
	 */
	public function drainSource(): ?array {
		$ip = trim((string)$this->get('mrl_drain_public_ip'));
		$pin = trim((string)$this->get('mrl_drain_identity_fingerprint'));
		if ($ip === '' || $pin === '') {
			return null;
		}
		return array('ip' => $ip, 'pin' => $pin,
			'authserv_id' => strtolower(trim((string)$this->get('mrl_drain_authserv_id'))));
	}

	// --- Scanner health (specs/mailbox_relay_scanner_health.md) ----------------
	//
	// The relay's content scanner is the one part of it a tenant cannot verify from
	// stored mail with certainty. A dead rspamd shows up as unverified mail, but
	// so does a sender with nothing to verify, and milter_default_action is
	// accept — so the stored mail of a relay whose rspamd is dead reads much
	// like any other. The relay has to be asked.

	const HEALTH_OK             = 'ok';            // scanning, wired, contract intact
	const HEALTH_NOT_DELIVERING = 'not_delivering';// alive-but-useless or dead — see reason
	const HEALTH_LEGACY         = 'legacy';        // relay predates the health ping
	const HEALTH_UNREADABLE     = 'unreadable';    // answered something we cannot parse
	const HEALTH_UNREACHABLE    = 'unreachable';   // the ping itself did not complete

	/**
	 * Interpret one joinery-ping answer. Pure and static — the whole verdict is a
	 * function of the relay's reply, so it is testable without a relay.
	 *
	 * An old relay answers the plain text `PONG <slug>`, and that is the capability
	 * probe: it is unambiguous, unlike an unknown verb, which answers `denied:
	 * unknown command` — indistinguishable from every other refusal the tenant
	 * shell can issue.
	 *
	 * @return array{state:string,reason:string,detail:string,services:array,
	 *               milters:array,contract:?bool,provisioned:string,slug:string,
	 *               queue:?int,sole:?bool}
	 */
	public static function readHealth(string $raw, int $exit_code = 0): array {
		$out = array('state' => self::HEALTH_UNREADABLE, 'reason' => '', 'detail' => '',
			'services' => array(), 'milters' => array(), 'contract' => null,
			'provisioned' => '', 'slug' => '', 'queue' => null, 'sole' => null);
		$text = trim($raw);
		$snippet = substr($text, 0, 300);

		$decoded = json_decode($text, true);
		if (!is_array($decoded) || !isset($decoded['services']) || !is_array($decoded['services'])
			|| !isset($decoded['milters']) || !is_array($decoded['milters'])) {
			if (stripos($text, 'PONG') === 0) {
				$out['state'] = self::HEALTH_LEGACY;
				$out['detail'] = 'The relay answered ' . $snippet . ' — it was built before the health ping.';
				return $out;
			}
			if ($exit_code !== 0) {
				$out['state'] = self::HEALTH_UNREACHABLE;
				$out['detail'] = 'The ping did not complete (exit ' . $exit_code . ')'
					. ($snippet !== '' ? ': ' . $snippet : '.');
				return $out;
			}
			$out['detail'] = 'The relay answered something this server cannot read'
				. ($snippet !== '' ? ': ' . $snippet : '.');
			return $out;
		}

		$out['services']    = $decoded['services'];
		$out['milters']     = $decoded['milters'];
		$out['contract']    = !empty($decoded['contract']);
		$out['provisioned'] = (string)($decoded['provisioned'] ?? '');
		$out['slug']        = (string)($decoded['slug'] ?? '');

		// Queue depth is absent on a shard (it would read out other tenants' mail
		// volume) and absent when the relay could not measure it. Both stay NULL:
		// an upgrade destroys whatever is queued, so "cannot tell" must never
		// render as "nothing to lose".
		if (isset($decoded['queue']) && is_numeric($decoded['queue'])) {
			$out['queue'] = max(0, intval($decoded['queue']));
		}

		// Is this deployment the only tenant on the relay? Only a relay new enough
		// to answer says; older ones leave it NULL, which means "cannot tell" and
		// NOT "yes". Nothing may wipe a relay on a null.
		if (isset($decoded['sole']) && is_bool($decoded['sole'])) {
			$out['sole'] = $decoded['sole'];
		}

		$rspamd_state = strtolower(trim((string)($decoded['services']['rspamd'] ?? '')));
		$rspamd_wired = !empty($decoded['milters']['rspamd']);

		// Order matters: report the FIRST thing that stops a verdict reaching this
		// server, because that is the thing to fix. A drifted contract on a dead
		// scanner is not news.
		if ($rspamd_state !== 'active') {
			$out['state']  = self::HEALTH_NOT_DELIVERING;
			$out['reason'] = 'dead';
			$out['detail'] = 'The content scanner on the relay is ' . ($rspamd_state !== '' ? $rspamd_state : 'not running') . '.';
			return $out;
		}
		if (!$rspamd_wired) {
			$out['state']  = self::HEALTH_NOT_DELIVERING;
			$out['reason'] = 'unwired';
			$out['detail'] = 'The content scanner is running but is not in the relay\'s mail path, '
				. 'so nothing is scanned.';
			return $out;
		}
		if (!$out['contract']) {
			$out['state']  = self::HEALTH_NOT_DELIVERING;
			$out['reason'] = 'drift';
			$out['detail'] = 'The content scanner is running, but the settings that decide which headers '
				. 'it stamps have been changed on the relay — so its verdicts no longer reach this server.';
			return $out;
		}

		$out['state']  = self::HEALTH_OK;
		$out['detail'] = 'The relay is scanning and its verdicts reach this server.';
		return $out;
	}

	/**
	 * Ask the relay how it is, and cache the answer on this row.
	 *
	 * An UNREACHABLE result is deliberately not stored: it says nothing about the
	 * scanner, and overwriting the last real answer with it would destroy the only
	 * information available during an outage. The cached answer simply ages, and
	 * its age is shown.
	 */
	public function pollHealth(bool $store = true): array {
		$failure = '';
		if (!$this->usesRelayApi()) {
			// No pin: nothing on this server can reach the machine. Reported as
			// its own class so the Setup tab says what the row is rather than
			// where a network fault might be.
			$failure = self::FAILURE_NO_IDENTITY;
			$health = self::readHealth('', 1);
			$health['state'] = self::HEALTH_UNREACHABLE;
			$health['failure'] = $failure;
			$health['detail'] = 'This relay row carries no identity pin; it predates the relay API and cannot be reached. '
				. 'Create a new relay and delete this row.';
		} else {
			try {
				$ping = $this->withApi(function (RelayClient $c) { return $c->ping(); });
				$health = self::readHealth(json_encode($ping), 0);
				// The whole object is kept, so the Setup tab renders every group
				// the relay reported and a person diagnosing it never wishes for a
				// shell.
				$health['ping'] = $ping;
			} catch (RelayClientException $e) {
				$failure = $e->failure_class;
				$health = self::readHealth('', 1);
				$health['state'] = self::HEALTH_UNREACHABLE;
				$health['failure'] = $failure;
				$health['detail'] = RelayClient::describeFailure($failure) . ' (' . $e->getMessage() . ')';
			}
		}
		$health['checked_time'] = gmdate('Y-m-d H:i:s');

		if ($store) {
			if ($health['state'] !== self::HEALTH_UNREACHABLE) {
				$this->set('mrl_last_health_json', json_encode($health));
				$this->set('mrl_last_health_time', $health['checked_time']);
			}
			// The failure class is recorded on every poll, success included, so
			// '' means the last ping worked and anything else names what stopped it.
			if ((string)$this->get('mrl_last_health_failure') !== $failure) {
				$this->set('mrl_last_health_failure', $failure);
			}
			// The Setup page's reachability check pings on every view and keeps
			// the answer: an observation cached, not a change anyone made.
			SystemBase::server_initiated_write(function () { $this->save(); });
		}
		return $health;
	}

	/** The failure class of a row with no identity pin at all. */
	const FAILURE_NO_IDENTITY = 'no_identity';

	/**
	 * Does this row carry an identity pin? A relay born from user-data reported
	 * one and the plane pinned it. A row without one predates the relay API and
	 * cannot be reached from here.
	 */
	public function usesRelayApi(): bool {
		return trim((string)$this->get('mrl_identity_fingerprint')) !== '';
	}

	/**
	 * Failures that can mean a HOSTED slot's shard is no longer the one on
	 * this row: a different identity answering (the shard was updated), nothing
	 * answering at its address (the shard was replaced and taken away), or the
	 * shard not knowing this site's key (the slot was moved to another shard).
	 */
	const STALE_COORDINATE_FAILURES = array(
		RelayClient::FAIL_PIN_MISMATCH, RelayClient::FAIL_SIGNATURE_REFUSED,
		RelayClient::FAIL_UNREACHABLE, RelayClient::FAIL_REFUSED, RelayClient::FAIL_TIMEOUT,
	);

	/** @var array<int,bool> Rows whose coordinates were already re-fetched in this request. */
	private static $coordinates_refetched = array();

	/**
	 * Re-fetch a HOSTED slot's coordinates from the fleet, which rewrites this
	 * row's address and pin, and say whether either changed. Asked at most once
	 * per row in a request, so a shard that is simply down costs one question,
	 * not one per call. A self-hosted relay has nobody to ask - its pin changes
	 * only through its own update run.
	 */
	public function recoverCoordinates(): bool {
		if (!(bool)$this->get('mrl_is_hosted') || !empty(self::$coordinates_refetched[intval($this->key)])) {
			return false;
		}
		self::$coordinates_refetched[intval($this->key)] = true;
		$before = (string)$this->get('mrl_identity_fingerprint') . '|' . (string)$this->get('mrl_public_ip');
		try {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/FleetClient.php'));
			$fleet = new FleetClient();
			if (!$fleet->configured()) {
				return false;
			}
			$fleet->status(); // applies the coordinates to this row
		} catch (\Throwable $e) {
			error_log('MailboxRelay: coordinate re-fetch after a failed relay call did not work: ' . $e->getMessage());
			return false;
		}
		$fresh = new MailboxRelay(intval($this->key), TRUE);
		$pin = (string)$fresh->get('mrl_identity_fingerprint');
		$ip = (string)$fresh->get('mrl_public_ip');
		if ($pin === '' || $pin . '|' . $ip === $before) {
			return false;
		}
		$this->set('mrl_identity_fingerprint', $pin);
		$this->set('mrl_public_ip', $ip);
		$this->set('mrl_authserv_id', (string)$fresh->get('mrl_authserv_id'));
		foreach (array('mrl_drain_public_ip', 'mrl_drain_identity_fingerprint', 'mrl_drain_authserv_id') as $field) {
			$this->set($field, $fresh->get($field));
		}
		return true;
	}

	/** Forget which rows were re-fetched: for a long-running worker between passes, and tests. */
	public static function resetCoordinateRefetch(): void {
		self::$coordinates_refetched = array();
	}

	/**
	 * Run one relay API call, retrying ONCE when it failed in a way a moved or
	 * updated shard explains and a coordinate re-fetch found the slot somewhere
	 * new. Every consumer goes through this, so a slot whose shard was updated,
	 * replaced or changed heals on its next call without a push.
	 */
	public function withApi(callable $fn) {
		try {
			return $fn($this->client());
		} catch (RelayClientException $e) {
			if (!in_array($e->failure_class, self::STALE_COORDINATE_FAILURES, true) || !$this->recoverCoordinates()) {
				throw $e;
			}
			return $fn($this->client());
		}
	}

	/** The pinned, signing client for this relay. Only meaningful when usesRelayApi(). */
	public function client(): RelayClient {
		if (!$this->usesRelayApi()) {
			throw new MailboxRelayException('MailboxRelay: this relay has no identity pin; it is not reached over the relay API.');
		}
		return RelayClient::forRelay($this);
	}

	/** The cached health answer, or null if this relay has never answered one. */
	public function lastHealth(): ?array {
		$json = trim((string)$this->get('mrl_last_health_json'));
		if ($json === '') {
			return null;
		}
		$health = json_decode($json, true);
		if (!is_array($health) || !isset($health['state'])) {
			return null;
		}
		$health['checked_time'] = (string)$this->get('mrl_last_health_time');
		return $health;
	}

	/**
	 * What changed between two health answers: 'down', 'recovered' or 'none'.
	 *
	 * Only a real transition is worth raising — a relay that stays broken is
	 * announced once, not every cron pass. A first-ever answer of "not delivering"
	 * IS a transition (from nothing known), because the operator has never been
	 * told. Legacy, unreadable and unreachable never transition: they are absences
	 * of information, and announcing an absence as a fault would fire on every
	 * relay built before this check existed.
	 */
	public static function healthTransition(string $before, string $after): string {
		if ($after === self::HEALTH_NOT_DELIVERING && $before !== self::HEALTH_NOT_DELIVERING) {
			return 'down';
		}
		if ($after === self::HEALTH_OK && $before === self::HEALTH_NOT_DELIVERING) {
			return 'recovered';
		}
		return 'none';
	}

	/**
	 * A relay whose spool has not been pulled for this long has stopped handing
	 * mail over, whatever the reason: the reconcile pass runs every five
	 * minutes, so this allows several missed passes before calling it stopped.
	 * The Setup tab's "Mail pickup" check uses the same threshold.
	 */
	const PICKUP_STALL_SECONDS = 1800;

	/** Whether the "mail is not arriving" alarm stands on this relay. */
	public function pickupAlarmed(): bool {
		return trim((string)$this->get('mrl_pickup_alarm_time')) !== '';
	}

	/**
	 * The time pickup is measured from, for pickupTransition(): the last pull
	 * that reached the relay, or, for a relay never pulled, when its row was
	 * made. A relay registers as soon as its server calls home, a pass or two
	 * before its API answers; it has not stopped, it has not started yet.
	 * '' when neither is known (read as never).
	 */
	public function pickupSince(string $last_pull_before): string {
		return trim($last_pull_before) !== '' ? $last_pull_before : trim((string)$this->get('mrl_create_time'));
	}

	/**
	 * What one pull result changes about the pickup alarm: 'stopped',
	 * 'recovered' or 'none'.
	 *
	 * Pickup has STOPPED when a pull failed and no pull has reached the relay
	 * for PICKUP_STALL_SECONDS (or ever) — one failed pass is not news, a
	 * relay unreachable for half an hour is. It has RECOVERED when a pull reaches
	 * the relay again while the alarm stands; an empty spool counts, because
	 * reaching the relay is the fact that matters. A pull that was skipped
	 * (another pull running, no address yet) says nothing either way.
	 *
	 * @param string      $pull_status    'success' | 'error' | 'skipped' from RelaySpoolConsumer::pull()
	 * @param string|null $last_pull_time mrl_last_pull_time as read BEFORE the pull (UTC), or null/'' for never
	 * @param bool        $alarmed        whether mrl_pickup_alarm_time is set
	 * @param int         $now            unix time
	 */
	public static function pickupTransition(string $pull_status, ?string $last_pull_time, bool $alarmed, int $now): string {
		if ($pull_status === 'success') {
			return $alarmed ? 'recovered' : 'none';
		}
		if ($pull_status !== 'error' || $alarmed) {
			return 'none';
		}
		$last = trim((string)$last_pull_time);
		if ($last === '') {
			return 'stopped';
		}
		$at = strtotime($last . ' UTC');
		return ($at === false || $now - $at >= self::PICKUP_STALL_SECONDS) ? 'stopped' : 'none';
	}

	/** The cached state alone ('' when never polled) — what a transition compares. */
	/**
	 * Test Relay Health, the whole of it: a fresh answer from the relay (its
	 * spam scanner included) and the out-and-back origin-leak probe, whose
	 * delivered copy the "No leaks in sent mail" check scans when it comes
	 * back. The probe goes through the deployment's active relay, so it runs
	 * only when this row is that relay. mrl_last_test_time is recorded only
	 * when the probe went out, so "has not come back" means just that.
	 *
	 * @return array{health:array, probe:array{ok:bool,message:string}}
	 */
	public function testHealth(): array {
		$health = $this->pollHealth();
		$active = self::active();
		if ($active === null || intval($active->key) !== intval($this->key)) {
			return array('health' => $health, 'probe' => array('ok' => false,
				'message' => 'This relay is not the one in use, so no test message was sent through it.'));
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
		$probe = InboundEmailHealth::sendOriginProbe();
		if ($probe['ok']) {
			self::updateColumns(intval($this->key), array('mrl_last_test_time' => gmdate('Y-m-d H:i:s')));
		}
		return array('health' => $health, 'probe' => $probe);
	}

	public function lastHealthState(): string {
		$health = $this->lastHealth();
		return ($health === null) ? '' : (string)$health['state'];
	}

	/**
	 * The relay's own provisioning version, as it last reported it. '' when the
	 * relay has never answered, or answered a legacy PONG that predates the
	 * marker — both of which read as "unknown" upstream, which offers an upgrade.
	 */
	public function provisionedVersion(): string {
		$health = $this->lastHealth();
		return ($health === null) ? '' : trim((string)($health['provisioned'] ?? ''));
	}

	/**
	 * How many messages sat in the relay's Postfix queue when it last answered,
	 * or NULL for "not known" — a shared shard (where the depth is not this
	 * tenant's to read) or a relay that could not measure it.
	 *
	 * NULL is not zero, and callers must not collapse the two: this number exists
	 * to say what an upgrade would destroy.
	 */
	/**
	 * Is this deployment the ONLY tenant on the relay? TRUE, FALSE, or NULL for
	 * "the relay is too old to say".
	 *
	 * This is the wipe guard. An update replaces every byte on the machine —
	 * every other tenant's registry entry, allowlist and un-pulled mail with it —
	 * and the drain only ever empties THIS tenant's spool directory,
	 * so nothing else is even preserved in passing. A deployment can see only its
	 * own tenancy, so the relay has to answer this, and NULL must never be read as
	 * yes.
	 */
	public function isSoleTenant(): ?bool {
		$health = $this->lastHealth();
		if ($health === null || !isset($health['sole']) || $health['sole'] === null) {
			return null;
		}
		return (bool)$health['sole'];
	}

	public function queuedCount(): ?int {
		$health = $this->lastHealth();
		if ($health === null || !isset($health['queue']) || $health['queue'] === null) {
			return null;
		}
		return intval($health['queue']);
	}

	/**
	 * The ambient transport SECRET key (base64url), opened from its SecretBox
	 * wrapping. Used by the pull consumer to open Standard/Private blobs so they
	 * can run today's ingest immediately. Never logged.
	 */
	public function transportSecretKey(): string {
		return $this->openTransportSecret((string)$this->get('mrl_transport_secret_sealed'));
	}

	private function openTransportSecret(string $sealed): string {
		if ($sealed === '') {
			throw new MailboxRelayException('MailboxRelay: transport keypair not initialised');
		}
		require_once(PathHelper::getIncludePath('includes/SecretBox.php'));
		$opened = (new SecretBox())->open($sealed);
		if ($opened['value'] === null) {
			throw new MailboxRelayException('MailboxRelay: transport secret is unreadable (moved database or rotated key)');
		}
		return $opened['value'];
	}

}

class MultiMailboxRelay extends SystemMultiBase {
	protected static $model_class = 'MailboxRelay';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['enabled'])) {
			$filters['mrl_is_enabled'] = $this->options['enabled'] ? "= true" : "= false";
		}


		return $this->_get_resultsv2('mrl_mailbox_relays', $filters, $this->order_by, $only_count, $debug);
	}
}
