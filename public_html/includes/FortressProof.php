<?php
/**
 * FortressProof - proof that the owner's vault is open, for a change that makes
 * a Fortress fact weaker (specs/fortress_new_material_anchors.md § 2, WP2).
 *
 * The seal (FortressAnchor) stops a row edited by hand. It does not stop
 * someone signed in as the owner through a planted passkey or API key, because
 * the app would seal their change honestly. So such a change also carries a
 * proof that only the holder of the vault's secret can make:
 *
 *   1. The client asks for a challenge (vault_proof_challenge), naming the
 *      change: the action, the rows and the new values.
 *   2. challenge() makes 32 random bytes and seals them under the proof's own
 *      scope (SCOPE), never the item-key scope, to the key the fact's seal
 *      names (G2). It keeps the hash of the change and the hash of the
 *      answer the bytes give, for one use and TTL seconds: in the PHP session for a browser
 *      (a file, not a row), in the anchor store keyed by the credential for a
 *      client with no session (H3).
 *   3. The client opens the bytes with an opener that takes only SCOPE
 *      (VaultCrypto.answerProof) and answers HMAC-SHA256(key = the bytes,
 *      message = the change as the server wrote it). The bytes never leave it.
 *   4. The action that makes the change builds the change from what it was
 *      really asked and spends the proof (required()): the change must be the
 *      one recorded and the answer must match.
 *
 * The separate scope matters (F6): a challenge planted as a file's wrapped key
 * is a box the item-key opener cannot open, so a share re-wrap never hands the
 * bytes on. Binding the answer to the change (F7) means a proof given for one
 * change is refused for another. A record keeps hashes only: the change's and
 * the answer's, so reading the session file or the store gives no proof.
 *
 * A browser's record lives in its PHP session, so every action that makes or
 * spends one declares auth.session_write: the API lets the session go before
 * an action runs unless the action keeps it.
 *
 * LOG-ONLY. While FortressAnchor::ENFORCE is false a missing or wrong proof is
 * recorded as a security event (FortressAnchor::failed(), outcomes
 * proof_missing / proof_failed) and the change goes ahead.
 *
 * @version 1.2 - the proof table's changes: '<fact>.change' for a folder, file, mailbox or domain, proven
 *   by the owner the row's seal names (FortressGate); offer() and offeredFor(): a proof sent with a write
 * @version 1.1 - the record keeps the answer's hash, never the answer; a proof the request has no
 *   session to look up reads as proof_unread, not proof_failed (reviewer2 WP2 B1, B2)
 * @version 1.0
 */

class FortressProofException extends Exception {}

class FortressProof {

	/** The seal scope a challenge is made under (SealedBox::V2_INFO || SCOPE). */
	const SCOPE = 'joinery.vault-proof.v1';
	/** The change's encoding: its first field, so a new encoding never reads as this one. */
	const ENCODING = 'joinery.vault-proof|v1';
	/** How long a challenge can be answered. */
	const TTL = 300;
	/** The PHP session key a browser's records are kept under. */
	const SESSION_KEY = 'fortress_proofs';
	/** At most this many records open per session; the oldest goes first. */
	const MAX_OPEN = 16;

	/**
	 * Action => how its proving key is found. Every action names exactly the
	 * rows a proof covers; the key is never the caller's choice.
	 *   vault_key:  the vault the one row names, by its own current key
	 *   root_key:   the user's root vault (content vaults open through it)
	 *   fact_owner: the owner of the one row, by the vault its seal names
	 *               (FortressAnchorRows::provingOwner()); the values are the
	 *               weakened fields' new values (FortressGate::weakened())
	 */
	const ACTIONS = array(
		'vault.begin'    => 'vault_key',    // a rotation stores a new pending key
		'vault.commit'   => 'vault_key',    // a rotation makes the pending key the key
		'vault.create'   => 'root_key',     // a new content vault (VaultClientCustody.php createVault)
		'folder.change'  => 'fact_owner',   // a Fortress folder's owner, level, readers, trash or name
		'file.change'    => 'fact_owner',   // a Fortress file's level, or who can read it
		'mailbox.change' => 'fact_owner',   // a Fortress mailbox's owner, address or level
		'domain.change'  => 'fact_owner',   // a Fortress domain's owner, level or catch-all
	);

	/** @var array<int, array> proofs a client sent with this request's write (offer()) */
	private static $offered = array();

	/** @var string|null|false a credential tests name; false = work it out from the request */
	private static $credential_for_test = false;

	// ── The change ───────────────────────────────────────────────────

	/**
	 * The one encoding of a change both sides agree on: what the challenge
	 * records and what the client's answer covers. Rows are [fact, id] pairs in
	 * the order given; values are sorted by name.
	 *
	 * @param array $rows list of [fact, id]
	 * @param array $values name => scalar or null
	 */
	public static function change(int $user_id, string $action, array $rows, array $values): string {
		if (!isset(self::ACTIONS[$action])) {
			throw new FortressProofException('That is not a change a vault proof covers.');
		}
		$norm_rows = array();
		foreach ($rows as $r) {
			if (!is_array($r) || count($r) !== 2 || !isset(FortressAnchor::FACTS[(string)$r[0]])
					|| !is_numeric($r[1]) || (int)$r[1] <= 0) {
				throw new FortressProofException('A proof names each row as a fact and an id.');
			}
			$norm_rows[] = array((string)$r[0], (int)$r[1]);
		}
		$norm_values = array();
		foreach ($values as $k => $v) {
			if (!is_string($k) || (!is_scalar($v) && $v !== null)) {
				throw new FortressProofException('A proof names each value by name, as text.');
			}
			$norm_values[$k] = $v === null ? null : (string)$v;
		}
		ksort($norm_values, SORT_STRING);
		return json_encode(array(
			'v'      => self::ENCODING,
			'user'   => $user_id,
			'action' => $action,
			'rows'   => $norm_rows,
			'values' => (object)$norm_values,
		), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	/** The answer a client that opened $bytes gives for $change. */
	public static function answerFor(string $bytes, string $change): string {
		return hash_hmac('sha256', $change, $bytes, true);
	}

	// ── Making a challenge ───────────────────────────────────────────

	/**
	 * A challenge for $change, sealed to the key that proves it.
	 *
	 * @return array{id:string, challenge:string, change:string, public_key:string, scope:string, expires:int}
	 * @throws FortressProofException when the change names rows the user does not hold, or no key can prove it
	 * @throws FortressAnchorRefused when the proving key fails its seal (only once ENFORCE is on)
	 */
	public static function challenge(int $user_id, string $action, array $rows, array $values): array {
		$change = self::change($user_id, $action, $rows, $values);
		list($vault, $public_key) = self::provingKey($user_id, $action, $rows, $values);
		$raw = base64_decode($public_key, true);
		if ($raw === false) {
			throw new FortressProofException('Your vault\'s key cannot take a proof.');
		}

		$bytes = random_bytes(32);
		try {
			$sealed = SealedBox::sealV2($bytes, $raw, self::SCOPE);
			$id = bin2hex(random_bytes(16));
			$expires = time() + self::TTL;
			self::keep($id, hash('sha256', $change), hash('sha256', self::answerFor($bytes, $change)), $expires);
		} finally {
			sodium_memzero($bytes);
		}
		return array(
			'id'         => $id,
			'challenge'  => base64_encode($sealed),
			'change'     => $change,
			'public_key' => $public_key,
			'scope'      => (string)$vault->get('uev_scope'),
			'expires'    => $expires,
		);
	}

	/**
	 * The vault whose key proves $action and that key (standard base64, as a
	 * client-custody vault stores it). The vault's own seal is checked first:
	 * a key planted by a database write never takes a challenge (G2).
	 *
	 * @return array{0:UserEncryptionVault, 1:string}
	 */
	private static function provingKey(int $user_id, string $action, array $rows, array $values): array {
		switch (self::ACTIONS[$action]) {
			case 'vault_key':
				if (count($rows) !== 1 || (string)$rows[0][0] !== 'vault') {
					throw new FortressProofException('A change to a vault\'s key names that vault alone.');
				}
				$vault = new UserEncryptionVault((int)$rows[0][1], TRUE);
				if (!$vault->key || (int)$vault->get('uev_usr_user_id') !== $user_id) {
					throw new FortressProofException('That is not your vault.');
				}
				break;
			case 'root_key':
				if ($rows) {
					throw new FortressProofException('A new vault names no rows.');
				}
				$scope = (string)($values['scope'] ?? '');
				if ($scope === '' || $scope === VaultScopes::ROOT_SCOPE) {
					throw new FortressProofException('Your vault proves only the vaults that open through it.');
				}
				$vault = VaultClientCustody::loadVault($user_id, VaultScopes::ROOT_SCOPE);
				if (!$vault) {
					throw new FortressProofException('Set up your vault first.');
				}
				break;
			case 'fact_owner':
				$fact = substr($action, 0, (int)strpos($action, '.'));
				if (count($rows) !== 1 || (string)$rows[0][0] !== $fact) {
					throw new FortressProofException('A change to a ' . $fact . ' names that ' . $fact . ' alone.');
				}
				$owner = FortressAnchorRows::provingOwner($fact, (int)$rows[0][1]);
				// Only the owner proves: staff and a co-reader cannot (Q1).
				if ($owner === null || $owner[0] !== $user_id) {
					throw new FortressProofException('Only this ' . $fact . '\'s owner can approve that change.');
				}
				if (!$owner[2]) {
					throw new FortressProofException('This ' . $fact . '\'s settings failed a security check, so no change to it can be approved. The site admin has been told.');
				}
				$vault = VaultClientCustody::loadVault($user_id, $owner[1]);
				if (!$vault) {
					throw new FortressProofException('Set up your vault first.');
				}
				break;
			default:
				throw new FortressProofException('That is not a change a vault proof covers.');
		}
		if ((string)$vault->get('uev_custody') !== UserEncryptionVault::CUSTODY_CLIENT) {
			throw new FortressProofException('Only a vault your browser holds can prove a change.');
		}
		// The key as stored must be the key the server sealed. Checked as the
		// database holds it, reported, and refused once ENFORCE is on.
		FortressAnchorRows::verifyStored('vault', (int)$vault->key);
		$key = (string)$vault->get('uev_public_key');
		if ($key === '') {
			throw new FortressProofException('Your vault has no key yet.');
		}
		return array($vault, $key);
	}

	// ── Spending a proof ─────────────────────────────────────────────

	/**
	 * Spend $proof on $change: OK when it answers a live challenge recorded
	 * for exactly this change, else proof_missing / proof_failed, or
	 * proof_unread when this request has no session to look a browser's record
	 * up in (a site fault, not an attack). A record is used up by any attempt,
	 * right or wrong.
	 *
	 * @param mixed $proof the client's {id, mac}, as the request carried it
	 */
	public static function spend(string $change, $proof): string {
		if (!is_array($proof) || empty($proof['id']) || empty($proof['mac'])
				|| !is_string($proof['id']) || !is_string($proof['mac'])) {
			return FortressAnchor::PROOF_MISSING;
		}
		if (self::credential() === null && session_status() !== PHP_SESSION_ACTIVE) {
			return FortressAnchor::PROOF_UNREAD;
		}
		$record = self::take($proof['id']);
		if ($record === null) {
			return FortressAnchor::PROOF_FAILED;
		}
		$mac = base64_decode($proof['mac'], true);
		if ($mac === false || strlen($mac) !== 32
				|| !hash_equals((string)$record['change_h'], hash('sha256', $change))
				|| !hash_equals((string)$record['answer_h'], hash('sha256', $mac))) {
			return FortressAnchor::PROOF_FAILED;
		}
		return FortressAnchor::OK;
	}

	/**
	 * Require a proof for $change before the caller makes it. A missing or
	 * wrong one is a security event on $fact/$row_id (the row the change is
	 * about, or the proving vault for a row not made yet) and, once ENFORCE is
	 * on, refused.
	 *
	 * @throws FortressAnchorRefused only once ENFORCE is on
	 */
	public static function required(int $user_id, string $change, $proof, string $fact, int $row_id): string {
		$outcome = self::spend($change, $proof);
		if ($outcome !== FortressAnchor::OK && FortressAnchor::failed($fact, $row_id, $outcome, $user_id)) {
			throw new FortressAnchorRefused('This change needs your vault open on this device. Open it and try again.');
		}
		return $outcome;
	}

	// ── A proof sent with a write ────────────────────────────────────

	/**
	 * The proofs a client sent with the write this request makes, each
	 * {id, mac, change} with the change as the challenge returned it. The
	 * write's re-seal finds the one for its change (offeredFor()).
	 *
	 * @param mixed $proofs a list of proofs, as the request carried them
	 */
	public static function offer($proofs): void {
		foreach (is_array($proofs) ? $proofs : array() as $p) {
			if (is_array($p) && isset($p['change']) && is_string($p['change'])) {
				self::$offered[] = $p;
			}
		}
	}

	/** The offered proof for exactly $change, taken for its one use; null when none was sent. */
	public static function offeredFor(string $change): ?array {
		foreach (self::$offered as $i => $p) {
			if (hash_equals($p['change'], $change)) {
				unset(self::$offered[$i]);
				return $p;
			}
		}
		return null;
	}

	/** Tests: drop the offered proofs. */
	public static function forgetOffered(): void {
		self::$offered = array();
	}

	// ── Where a record is kept ───────────────────────────────────────

	/**
	 * The credential a record is kept under when there is no session: the API
	 * key this request signed in with. Null for a browser session (its record
	 * lives in the PHP session).
	 */
	private static function credential(): ?string {
		if (self::$credential_for_test !== false) {
			return self::$credential_for_test;
		}
		$key = ApiAuth::currentApiKey();
		if ($key) {
			return 'apk:' . (int)$key->key;
		}
		return null;
	}

	private static function keep(string $id, string $change_h, string $answer_h, int $expires): void {
		$credential = self::credential();
		if ($credential !== null) {
			// The column is named bytes_h; it holds the hash of the answer the bytes give.
			FortressAnchor::store()->putProof($id, $credential, $change_h, $answer_h, $expires, self::MAX_OPEN);
			return;
		}
		if (session_status() !== PHP_SESSION_ACTIVE) {
			throw new FortressProofException('There is no session to keep the challenge in.');
		}
		$kept = $_SESSION[self::SESSION_KEY] ?? array();
		$now = time();
		foreach ($kept as $k => $r) {
			if ((int)($r['expires'] ?? 0) < $now) {
				unset($kept[$k]);
			}
		}
		$kept[$id] = array('change_h' => $change_h, 'answer_h' => $answer_h, 'expires' => $expires);
		while (count($kept) > self::MAX_OPEN) {
			array_shift($kept);
		}
		$_SESSION[self::SESSION_KEY] = $kept;
	}

	/** The record for $id, taken for one use; null when unknown, used, expired or another credential's. */
	private static function take(string $id): ?array {
		$credential = self::credential();
		if ($credential !== null) {
			$row = FortressAnchor::store()->takeProof($id, $credential);
			return $row === null ? null : array('change_h' => $row['change_h'], 'answer_h' => $row['bytes_h']);
		}
		if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION[self::SESSION_KEY][$id])) {
			return null;
		}
		$r = $_SESSION[self::SESSION_KEY][$id];
		unset($_SESSION[self::SESSION_KEY][$id]);
		if ((int)($r['expires'] ?? 0) < time()) {
			return null;
		}
		return $r;
	}

	/** Tests: keep records under $credential (null = the PHP session); false goes back to the request's own. */
	public static function useCredentialForTest($credential): void {
		self::$credential_for_test = $credential;
	}
}
?>
