<?php
/**
 * DirectRelayIngest - a delivery the relay accepted, landing on the box.
 *
 * On a relay-fronted deployment the wire terminates at the relay, so the box never sees a
 * preflight. What it sees is a container the relay wrote to the tenant's spool
 * and the pull brought across: the signed envelope, the sender's own signatures,
 * and the parts exactly as they arrived — sealed by the sender, so nothing between
 * the two endpoints ever held plaintext.
 *
 * The box does not take the relay's word for who signed. The relay is untrusted
 * with content, so its edge verification is not load-bearing here: the sender's
 * preflight and transfer signatures travel in the container, and this class
 * RE-VERIFIES them against the sender domain's own DNS-published key before it
 * stores anything — the box, not the relay, establishes the verified sender. A
 * compromised relay holds no signing key, so it can neither forge that identity
 * nor swap a part without breaking a signature it cannot reproduce. Authentication
 * runs here (stateless crypto, no vault); authorization still defers to the
 * recipient's unlock, by joining the path that already exists: the delivery is
 * written into the Direct spool exactly as a locally-accepted sealed-tier delivery
 * is, and the ordinary unlock drain gates it and hands it to the kind's ingest, so
 * the no-bounce, held-plugin and decline-is-a-local-disposition rules live in one
 * place.
 *
 * @version 1.5 - a delivery that would wait for an unlock meets the limits on waiting deliveries; over them it stays on
 *                the relay (HELD_ROOM). A file name or type longer than its column is cut. stillWaits() asks of the
 *                small file beside a delivery what it would still wait for
 * @version 1.4 - a sender or recipient that is not written as an address is no delivery
 * @version 1.3 - heldFor() says what a held delivery waits for
 * @version 1.2 - parts the relay had sealed to the site's own transport key are opened here: nothing did, so mail to a
 *                mailbox without a vault key stayed on the relay and a Fortress mailbox's could never be opened
 * @version 1.1.1 - comment wording: the sealed tier is Private; relay-fronted is a topology
 * @version 1.1 - relayed delivery to an unencrypted mailbox is gated at commit and
 *                ingested, not held for an unlock that never comes; recipient
 *                alias/domain identity now rides the row for the gate
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectProtocol.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectKinds.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectRecipients.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectSpoolService.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectReceiver.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectCapability.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectIdentity.php'));
require_once(PathHelper::getIncludePath('data/direct_spool_class.php'));
require_once(PathHelper::getIncludePath('data/direct_spool_parts_class.php'));

class DirectRelayIngest {

	/** What a delivery store() answered 'hold' for waits for. */
	const HELD_KIND      = 'kind';      // a kind this site does not serve now
	const HELD_RECIPIENT = 'recipient'; // an address this site does not know now
	const HELD_KEY       = 'key';       // its sender's key, which DNS does not give now
	const HELD_ROOM      = 'room';      // room among the deliveries its recipient has waiting here

	/** @var string */
	private static $held_for = '';

	/** Why the last store() answered 'hold', or stillWaits() yes: a HELD_* word, '' when it did not. */
	public static function heldFor(): string {
		return self::$held_for;
	}

	private static function held(string $for): string {
		self::$held_for = $for;
		return 'hold';
	}

	/**
	 * Would store() still hold this delivery? Asked of the .meta the relay keeps
	 * beside it, so that one waiting for weeks is not fetched whole at each try.
	 * $file_bytes is the size of the whole file: what is in it beside its parts is
	 * the list of them, charged as well. It counts twice, since store() charges a
	 * letter outside ASCII as JSON escapes it, up to twice its length here. No is
	 * no promise: a relay may say less in the .meta, and store() asks everything
	 * itself.
	 */
	public static function stillWaits(array $meta, int $file_bytes): bool {
		self::$held_for = '';
		$recipient = strtolower(trim((string)($meta['recipient'] ?? '')));
		$sender = strtolower(trim((string)($meta['envelope_sender'] ?? '')));
		if (!LibraryFunctions::IsEmailShaped($recipient) || !LibraryFunctions::IsEmailShaped($sender)) {
			return false;
		}
		if (!DirectKinds::isServed(strtolower(trim((string)($meta['kind'] ?? DirectProtocol::KIND_MAIL))))) {
			self::held(self::HELD_KIND);
			return true;
		}
		$resolved = DirectRecipients::resolve($recipient);
		if ($resolved === null || !$resolved['exists']) {
			self::held(self::HELD_RECIPIENT);
			return true;
		}
		$sender_domain = DirectProtocol::domainOf($sender);
		$key_id = (string)($meta['key_id'] ?? '');
		if ($key_id !== '' && DirectCapability::publicKeyFor($sender_domain, $key_id) === null) {
			self::held(self::HELD_KEY);
			return true;
		}
		$parts = max(0, (int)($meta['size'] ?? 0));
		$charge = max($parts, (int)($meta['charge'] ?? 0)) + 2 * max(0, $file_bytes - 4 * intdiv($parts + 2, 3));
		if ($resolved['vault_public_key'] !== null
				&& DirectSpoolService::capRefusal($resolved, $recipient, $charge, $sender_domain) !== null) {
			self::held(self::HELD_ROOM);
			return true;
		}
		return false;
	}

	/**
	 * Store one relayed delivery.
	 *
	 * Returns the pull consumer's own vocabulary so the caller needs no special
	 * case: 'pending' (held for the recipient's unlock — the normal answer),
	 * 'dedup' (already stored, a re-pull), 'hold' (recoverable: the recipient or
	 * the kind is not resolvable yet, so leave it on the relay), or 'unroutable'
	 * (genuinely undeliverable, ack and drop with a loud log). heldFor() says
	 * what a held one waits for.
	 *
	 * $open_transport opens bytes sealed to the site's transport key for this
	 * relay, or throws: the key the relay names to a sender whose recipient has
	 * no vault key it may name (openTransportParts()).
	 */
	public static function store(array $container, ?callable $open_transport = null): string {
		self::$held_for = '';
		$recipient = strtolower(trim((string)($container['recipient'] ?? '')));
		$kind = strtolower(trim((string)($container['kind'] ?? DirectProtocol::KIND_MAIL)));
		$nonce = (string)($container['nonce'] ?? '');
		// What preflight refuses at the door, whichever relay let it through: a
		// nonce no Joinery sender makes, and below an address not written as one.
		if ($recipient === '' || $nonce === '' || strlen($nonce) > 64 || !ctype_xdigit($nonce)) {
			return 'unroutable';
		}

		// A re-pull of an un-acked-but-stored delivery is a no-op, keyed on the
		// nonce the relay recorded — the same value that made the delivery
		// single-use on the wire.
		$existing = new MultiDirectSpool(array('nonce' => $nonce));
		$existing->load();
		if (count($existing) > 0) {
			return 'dedup';
		}

		$sender = strtolower(trim((string)($container['sender'] ?? '')));
		if (!LibraryFunctions::IsEmailShaped($recipient) || !LibraryFunctions::IsEmailShaped($sender)) {
			error_log('DirectRelayIngest: a relayed delivery whose sender or recipient is not written as an'
				. ' address was dropped (nonce ' . $nonce . ')');
			return 'unroutable';
		}

		// A kind this box no longer serves is HELD, not dropped: the plugin may
		// come back, and nothing is ever returned to the sender either way.
		if (!DirectKinds::isServed($kind)) {
			return self::held(self::HELD_KIND);
		}

		$resolved = DirectRecipients::resolve($recipient);
		if ($resolved === null || !$resolved['exists']) {
			// The domain is not configured here yet, or the mailbox has gone. Both
			// are recoverable — leave it on the relay rather than losing it.
			return self::held(self::HELD_RECIPIENT);
		}

		// Re-authenticate independently of the relay. The sender domain is DERIVED
		// from the signed envelope, never read from the relay's assertion, and both
		// of the sender's signatures are checked against that domain's own key.
		$sender_domain = DirectProtocol::domainOf($sender);
		$key_id = (string)($container['key_id'] ?? '');
		$parts = is_array($container['parts'] ?? null) ? $container['parts'] : array();

		$verified = self::verifySender($container, $sender, $sender_domain, $key_id, $kind, $recipient, $nonce, $parts);
		if ($verified === 'hold') {
			// The sender's key could not be resolved right now — likely transient
			// DNS. Recoverable, so it stays on the relay for the next pull.
			return self::held(self::HELD_KEY);
		}
		if ($verified !== 'ok') {
			// A signature that does not verify is not a delivery this box will store,
			// no matter which relay handed it over. Dropped with a loud log.
			error_log('DirectRelayIngest: relayed delivery failed signature re-verification'
				. ' (nonce ' . $nonce . ', sender ' . $sender_domain . '): ' . $verified);
			return 'unroutable';
		}

		if ($open_transport !== null && !empty($container['sealed'])) {
			$container = self::openTransportParts($container, $resolved, $open_transport);
			$parts = $container['parts'];
		}

		// The manifest as the sender SIGNED it, not as the relay re-described the
		// parts — the size a part declared (plaintext) is what the signature covers.
		// The relay has told the sender it took it, so a text too long to keep is cut.
		$manifest = DirectReceiver::cutManifestTexts(self::signedManifest($container));
		if (empty($manifest)) {
			return 'unroutable';
		}

		// What will wait here for an unlock is charged to its recipient, under the
		// limits a delivery that comes in directly meets at the door. Over them it
		// stays on the relay, which counts what lies there against the same limits
		// and so turns the next ones away, and their senders take ordinary mail.
		$weight = self::weight($manifest, $parts);
		if ($resolved['vault_public_key'] !== null) {
			$no_room = DirectSpoolService::capRefusal($resolved, $recipient, $weight, $sender_domain);
			if ($no_room !== null) {
				return self::held(self::HELD_ROOM);
			}
		}

		$db = DbConnector::get_instance()->get_db_link();
		$owns_tx = !$db->inTransaction();
		if ($owns_tx) {
			$db->beginTransaction();
		}
		try {
			$spool = new DirectSpool(NULL);
			$spool->set('jdp_kind', $kind);
			$spool->set('jdp_nonce', $nonce);
			$spool->set('jdp_protocol_version', (int)($container['protocol_version'] ?? DirectProtocol::PROTOCOL_VERSION));
			$spool->set('jdp_sender_address', $sender);
			// The domain THIS BOX just re-verified the sender's signature against —
			// derived from the signed envelope, not taken from the relay's claim. A
			// gate matches on this, which is what stops a spoofed From — or a
			// compromised relay — borrowing someone's place in a contact list.
			$spool->set('jdp_sender_domain', $sender_domain);
			$spool->set('jdp_recipient', $recipient);
			$spool->set('jdp_domain', DirectProtocol::domainOf($recipient));
			$spool->set('jdp_usr_user_id', $resolved['user_id'] > 0 ? $resolved['user_id'] : null);
			// The recipient identity resolved above must ride the row, or the gate —
			// whether it runs now (unencrypted) or at unlock (encrypted, via the
			// drain) — would resolve against no alias and file to Unmatched. The
			// local path carries this from openStaging; the relay path has to too.
			$spool->set('jdp_recipient_alias_id', ($resolved['alias_id'] ?? 0) > 0 ? (int)$resolved['alias_id'] : null);
			$spool->set('jdp_recipient_domain_id', ($resolved['domain_id'] ?? 0) > 0 ? (int)$resolved['domain_id'] : null);
			$spool->set('jdp_manifest', json_encode($manifest));
			$spool->set('jdp_key_generation', (int)($container['key_generation'] ?? 1));
			$spool->set('jdp_bytes', $weight);
			// HELD, not staging: the transfer is already complete and verified.
			// It is waiting on one thing only — the recipient's unlock.
			$spool->set('jdp_state', DirectSpool::STATE_HELD);
			$spool->set('jdp_received_time', self::receivedTime($container));
			$spool->save();

			$sealed = !empty($container['sealed']);
			foreach (array_values($parts) as $index => $part) {
				$bytes = base64_decode((string)($part['content'] ?? ''), true);
				if ($bytes === false) {
					throw new RuntimeException('part ' . $index . ' is not decodable');
				}
				DirectSpoolService::storeRelayedPart(intval($spool->key), $index, $manifest[$index],
					$bytes, $sealed, (string)($part['hash'] ?? ''),
					$resolved['user_id'] > 0 ? (int)$resolved['user_id'] : 0);
			}

			if ($sealed && $resolved['vault_public_key'] !== null
					&& (int)$resolved['key_generation'] === (int)$spool->get('jdp_key_generation')) {
				DirectSpoolService::sealNames($spool, $resolved['vault_public_key']);
			}

			// Disposition, per-mailbox, mirroring the local sealed-tier path (A2). An
			// ENCRYPTED mailbox stays HELD (set above): its contact book is sealed, so
			// the gate can only run when the owner unlocks, and the ordinary drain
			// does it. An UNENCRYPTED mailbox — a group alias or a vaultless owner —
			// has a plaintext book AND its parts crossed unsealed, so there is nothing
			// to wait for: gate it NOW against that book and ingest, exactly as the
			// local commit path does. Without this a relayed delivery to an
			// unencrypted mailbox would be held for an unlock that never comes.
			if ($resolved['vault_public_key'] === null) {
				$accepted = DirectSpoolService::gateFor($spool);
				DirectSpoolService::ingest($spool, $accepted, null);
				$spool->set('jdp_state', DirectSpool::STATE_DONE);
				$spool->set('jdp_drained_time', gmdate('Y-m-d H:i:s'));
				$spool->save();
				DirectSpoolService::dropParts($spool);
			}

			if ($owns_tx) {
				$db->commit();
			}
		} catch (\Throwable $e) {
			if ($owns_tx && $db->inTransaction()) {
				$db->rollBack();
			}
			// Un-acked, so the next pull retries. Nothing partial survives.
			throw $e;
		}

		return 'pending';
	}

	/**
	 * Parts sealed to the site's transport key, opened. The relay names that key
	 * where the recipient has no vault key, or one only their browser holds. With
	 * no vault the parts go on readable, as they cross without a relay; with one
	 * they are sealed to it, as a sender does that reaches this site directly.
	 * Parts the key does not open are sealed to the recipient's own and unchanged.
	 * Runs after the signatures, which cover the bytes as the sender sealed them.
	 */
	private static function openTransportParts(array $container, array $resolved, callable $open): array {
		$vault_key = $resolved['vault_public_key'];
		$opened = array();
		foreach ((array)($container['parts'] ?? array()) as $index => $part) {
			$bytes = base64_decode((string)($part['content'] ?? ''), true);
			if ($bytes === false) {
				return $container;
			}
			try {
				$bytes = $open($bytes);
			} catch (\Throwable $e) {
				return $container;
			}
			if ($vault_key !== null) {
				$bytes = (new VaultCrypto())->sealBulkDelivery($bytes, $vault_key);
			}
			$opened[$index] = array('content' => base64_encode($bytes), 'hash' => DirectProtocol::hashBytes($bytes)) + $part;
		}
		return array(
			'parts'          => $opened,
			'sealed'         => $vault_key !== null,
			'key_generation' => $vault_key !== null ? (int)$resolved['key_generation'] : 0,
		) + $container;
	}

	/**
	 * Re-verify a relayed container's sender against the sender domain's own
	 * DNS-published key. Returns 'ok', 'hold' (the key could not be resolved —
	 * transient, retry on the next pull), or a reason string (verification failed —
	 * drop with a loud log). The box establishes the sender here; the relay's word
	 * is never trusted.
	 */
	private static function verifySender(array $container, string $sender, string $sender_domain,
			string $key_id, string $kind, string $recipient, string $nonce, array $parts): string {
		if ($sender === '' || $sender_domain === '') {
			return 'missing or malformed sender';
		}
		$public_key = DirectCapability::publicKeyFor($sender_domain, $key_id);
		if ($public_key === null) {
			return 'hold'; // no key for the sender domain right now — recoverable
		}

		$signed_manifest = self::signedManifest($container);
		if (empty($signed_manifest) || count($signed_manifest) !== count($parts)) {
			return 'signed manifest does not match the delivered parts';
		}

		$envelope = array(
			'protocol_version' => (int)($container['protocol_version'] ?? DirectProtocol::PROTOCOL_VERSION),
			'kind'      => $kind,
			'sender'    => $sender,
			'recipient' => $recipient,
			'key_id'    => $key_id,
			'nonce'     => $nonce,
			'timestamp' => (string)($container['timestamp'] ?? ''),
		);
		if (!DirectSigningIdentity::verify(
				DirectProtocol::preflightSigningBytes($envelope, $signed_manifest),
				(string)($container['preflight_signature'] ?? ''), $public_key)) {
			return 'preflight signature did not verify';
		}

		$hashes = self::orderedHashes($parts);
		if (!DirectSigningIdentity::verify(
				DirectProtocol::transferSigningBytes($nonce, $hashes),
				(string)($container['transfer_signature'] ?? ''), $public_key)) {
			return 'transfer signature did not verify';
		}

		// The signed hashes are the sender's; confirm the delivered bytes actually
		// hash to them, so a relay cannot pair authentic hashes with swapped content.
		foreach (array_values($parts) as $i => $part) {
			$bytes = base64_decode((string)($part['content'] ?? ''), true);
			if ($bytes === false || DirectProtocol::hashBytes($bytes) !== (string)($part['hash'] ?? '')) {
				return 'part ' . $i . ' content does not match its signed hash';
			}
		}
		return 'ok';
	}

	/** The manifest as the sender signed it, canonicalized the one way both ends agree on. */
	private static function signedManifest(array $container): array {
		$raw = is_array($container['signed_manifest'] ?? null) ? $container['signed_manifest'] : array();
		return DirectProtocol::canonicalManifest($raw);
	}

	/** The ordered per-part hashes the transfer signature covers. */
	private static function orderedHashes(array $parts): array {
		$hashes = array();
		foreach (array_values($parts) as $part) {
			$hashes[] = (string)($part['hash'] ?? '');
		}
		return $hashes;
	}

	/** What a delivery takes here: its parts as they came or as declared, whichever is more, and its list. */
	private static function weight(array $manifest, array $parts): int {
		$total = 0;
		$parts = array_values($parts);
		foreach (array_values($manifest) as $i => $entry) {
			$total += max(0, (int)($entry['size'] ?? 0), intdiv(strlen((string)($parts[$i]['content'] ?? '')) * 3, 4));
		}
		return DirectSpoolService::charge($total, (string)json_encode($manifest));
	}

	/** The relay's receive time, so a held delivery sorts by when it ARRIVED. */
	private static function receivedTime(array $container): string {
		$stamp = strtotime((string)($container['received_utc'] ?? ''));
		return $stamp !== false ? gmdate('Y-m-d H:i:s', $stamp) : gmdate('Y-m-d H:i:s');
	}
}
