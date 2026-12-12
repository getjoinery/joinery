<?php
/**
 * MailboxAliasConfig - shared mailbox-alias config machinery for the joinery_ai
 * email pipeline jobs, which bind a recipe to a list of stored mailbox aliases
 * (`mailbox_aliases` in rcp_source_config).
 *
 * Lives in the mailbox plugin (not joinery_ai) because it is mailbox-domain
 * knowledge, exactly like EmailSecurityDigest — the dependency points
 * mailbox <- joinery_ai, never the reverse, so this class takes plain values
 * (address strings, user ids, config arrays) and never references Recipe or
 * anything else from joinery_ai.
 *
 * See specs/implemented/joinery_ai_email_triage.md § 1a and
 * specs/implemented/ai_recipes_multi_mailbox_and_ai_panel.md § Phase 1.
 *
 * It also answers the two security-posture questions a job needs before it can
 * read a mailbox at all (specs/in_window_deferred_work.md): whether the mail is
 * sealed at rest, and whether its mailbox or domain has consented to AI reading it.
 *
 * @version 1.7 - the level, sealed-at-rest and AI answers are the MAILBOX's (InboundEmailAlias::security_level(),
 *   ai_processing_allowed()), never the domain's alone: a mailbox sealed at a level of its own was read as its
 *   domain's; aiOffSwitch() names the switch keeping AI off (the mailbox's own or the domain's)
 * @version 1.6 - aiOffDomain(): the domain keeping AI off an address, for the AI panel to name
 * @version 1.5 - Fortress: securityLevelForAddress() answers 'fortress' for a domain
 *   set there, and a legacy unconverted value still reads as Private
 * @version 1.4 - sealed at rest means Private (two levels)
 * @changelog 1.3 - aiProcessingConsent() answers from the domain's stored
 *   consent at every security level (specs/security_inventory.md S19); a
 *   Standard domain is no longer read as having consented to the cloud
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));

class MailboxAliasConfig {

	/** address (local@domain) -> alias id, for an enabled, store-capable,
	 *  non-deleted alias. Null when no such alias exists. */
	public static function resolveAliasId(string $address): ?int {
		$address = strtolower(trim($address));
		if ($address === '') return null;

		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT a.iea_inbound_email_alias_id
			   FROM iea_inbound_email_aliases a
			   JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
			  WHERE a.iea_delete_time IS NULL
			    AND lower(a.iea_alias || '@' || d.ied_domain) = ?
			  LIMIT 1");
		$q->execute([$address]);
		$id = $q->fetchColumn();
		return $id !== false ? (int)$id : null;
	}

	/** address -> "address — description" for every enabled, store-capable
	 *  mailbox — the Job dropdown's option list. */
	public static function aliasOptions(): array {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->query(
			"SELECT a.iea_alias, d.ied_domain, a.iea_description
			   FROM iea_inbound_email_aliases a
			   JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
			  WHERE a.iea_delete_time IS NULL AND a.iea_is_enabled = true
			    AND a.iea_delivery_mode IN ('store', 'forward_and_store')
			    AND d.ied_is_enabled = true
			  ORDER BY d.ied_domain, a.iea_alias");

		$options = [];
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$address = strtolower($row['iea_alias'] . '@' . $row['ied_domain']);
			$desc = trim((string)$row['iea_description']);
			$options[$address] = $address . ($desc !== '' ? " — $desc" : '');
		}
		return $options;
	}

	/**
	 * The `mailbox_aliases` checkbox-list field array a job's
	 * configDescriptor() returns, with the caller's own label/help text.
	 *
	 * Checkboxes carry no silent-default hazard — nothing is pre-checked, an
	 * untouched form posts an empty list — so shipped templates naturally stay
	 * unbound. An empty list is legal: the recipe covers nothing and finds no
	 * candidates. The items deliberately carry no enum of current addresses:
	 * membership is enforced by validateOwnerGrant() at save time, and the
	 * run-time re-coercion must let a since-disabled address pass so it can be
	 * DROPPED at resolve time with a coverage note instead of failing the run.
	 */
	public static function descriptorListField(string $label, string $help): array {
		return [
			'type'    => 'array',
			'label'   => $label,
			'help'    => $help,
			'options' => self::aliasOptions(),
			'items'   => ['type' => 'string', 'max_length' => 320],
		];
	}

	/**
	 * The addresses a config's `mailbox_aliases` list names — normalized
	 * (lowercased, trimmed), de-duplicated, order preserved. Purely the stored
	 * list: no liveness check, no grant check (resolveBoundAliases() is that).
	 */
	public static function listedAddresses(array $config): array {
		$raw = $config['mailbox_aliases'] ?? [];
		if (!is_array($raw)) return [];
		$out = [];
		foreach ($raw as $address) {
			if (!is_string($address) && !is_numeric($address)) continue;
			$address = strtolower(trim((string)$address));
			if ($address !== '' && !in_array($address, $out, true)) {
				$out[] = $address;
			}
		}
		return $out;
	}

	/**
	 * What the recipe covers RIGHT NOW: [alias_id => address] for every listed
	 * address that still resolves to an enabled, store-capable alias on an
	 * enabled domain AND on which $owner_user_id still holds a grant.
	 *
	 * Live on purpose — a grant revoked or a mailbox disabled after the recipe
	 * was saved drops that address out here, at every read, rather than the
	 * recipe continuing on stale authority. The gap is reported by the jobs'
	 * coverageNotes(), never silently.
	 */
	public static function resolveBoundAliases(array $config, int $owner_user_id): array {
		$addresses = self::listedAddresses($config);
		if (empty($addresses) || $owner_user_id <= 0) return [];

		$granted = InboundEmailMailboxGrant::alias_ids_for_user($owner_user_id);
		if (empty($granted)) return [];

		$out = [];
		foreach ($addresses as $address) {
			$alias_id = self::resolveActiveAliasId($address);
			if ($alias_id !== null && in_array($alias_id, $granted, true)) {
				$out[$alias_id] = $address;
			}
		}
		return $out;
	}

	/** address -> alias id like resolveAliasId(), but only for an alias that
	 *  is enabled and store-capable on an enabled domain — the same liveness
	 *  bar aliasOptions() applies when offering the address in the first place. */
	public static function resolveActiveAliasId(string $address): ?int {
		$address = strtolower(trim($address));
		if ($address === '') return null;

		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT a.iea_inbound_email_alias_id
			   FROM iea_inbound_email_aliases a
			   JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
			  WHERE a.iea_delete_time IS NULL
			    AND a.iea_is_enabled = true
			    AND a.iea_delivery_mode IN ('store', 'forward_and_store')
			    AND d.ied_is_enabled = true
			    AND lower(a.iea_alias || '@' || d.ied_domain) = ?
			  LIMIT 1");
		$q->execute([$address]);
		$id = $q->fetchColumn();
		return $id !== false ? (int)$id : null;
	}

	/**
	 * The protection level of the mailbox at $address ('standard', 'private'
	 * or 'fortress'), or null when the address resolves to nothing. Asked of
	 * the mailbox (InboundEmailAlias::security_level(), the one resolver): its
	 * own level when it has one, else its domain's.
	 */
	public static function securityLevelForAddress(string $address): ?string {
		$alias = self::aliasForAddress($address);
		return $alias === null ? null : (string)$alias->security_level();
	}

	/**
	 * Is this address's mail sealed at rest? True for 'private' and 'fortress'.
	 *
	 * Callers use this to decide whether reading the mail needs the owner's
	 * unlock window — on a sealed mailbox a cron job can never read it at all
	 * (specs/in_window_deferred_work.md).
	 */
	public static function isSealedAtRest(string $address): bool {
		$level = self::securityLevelForAddress($address);
		return $level === 'private' || $level === 'fortress';
	}

	/**
	 * May AI features read this address's mail?
	 *
	 * Mail stored ready to read needs no separate consent: the server reads it
	 * anyway. Sealed mail needs the switch that belongs to it: the mailbox's own
	 * when it is sealed at a level of its own (off until turned on), otherwise
	 * its domain's (InboundEmailAlias::ai_processing_allowed()). An address that
	 * resolves to nothing is a no.
	 */
	public static function aiProcessingAllowed(string $address): bool {
		$alias = self::aliasForAddress($address);
		return $alias !== null && (bool)$alias->ai_processing_allowed();
	}

	/**
	 * The switch keeping AI off this address's mail, or null when AI may read
	 * it (aiProcessingAllowed()) or the address is unknown — what the AI panel
	 * names, and links an operator to, in place of features that cannot be
	 * turned on. 'mailbox' when it is the mailbox's own switch (url null where
	 * the mailbox has no editor of its own), 'domain' for the domain's.
	 *
	 * @return ?array{switch:string, domain_id:int, domain:string, address:string, url:?string}
	 */
	public static function aiOffSwitch(string $address): ?array {
		$alias = self::aliasForAddress($address);
		if ($alias === null || $alias->ai_processing_allowed()) {
			return null;
		}
		$row = self::domainPostureForAddress($address);
		$domain_id = (int)$row['ied_inbound_email_domain_id'];
		if ($alias->ai_switch_is_own()) {
			return array('switch' => 'mailbox', 'domain_id' => $domain_id, 'domain' => (string)$row['ied_domain'],
				'address' => strtolower(trim($address)),
				'url' => !empty($row['ied_is_imap_source'])
					? '/plugins/mailbox/admin/admin_mailbox_imap_edit?domain_id=' . $domain_id . '&alias_id=' . (int)$alias->key
					: null);
		}
		return array('switch' => 'domain', 'domain_id' => $domain_id, 'domain' => (string)$row['ied_domain'],
			'address' => strtolower(trim($address)),
			'url' => '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . $domain_id);
	}

	/** @var array<string, ?InboundEmailAlias> Per-request memo, beside the posture memo. */
	private static $alias_cache = array();

	/** The live mailbox at $address, or null. */
	private static function aliasForAddress(string $address): ?InboundEmailAlias {
		$key = strtolower(trim($address));
		if (array_key_exists($key, self::$alias_cache)) {
			return self::$alias_cache[$key];
		}
		$row = self::domainPostureForAddress($key);
		$alias = null;
		if ($row !== null) {
			$alias = new InboundEmailAlias((int)$row['iea_inbound_email_alias_id'], TRUE);
			if (!$alias->key) {
				$alias = null;
			}
		}
		self::$alias_cache[$key] = $alias;
		return $alias;
	}

	/**
	 * How far this address's mail may travel to be read by a model: the most
	 * permissive endpoint trust class it may reach.
	 *
	 * The domain's stored consent, at every security level. Sealing is about
	 * who can read the mail at rest; this is about where it may be sent to be
	 * read, and a stranger's message leaving the box for a hosted API is what
	 * the setting exists to refuse whether or not the mail was sealed on disk.
	 * It starts at 'local' everywhere, so a domain that has not said otherwise
	 * keeps its mail on hardware the operator controls.
	 *
	 * Deliberately separate from aiProcessingAllowed(): letting the AI read
	 * sealed mail on hardware you control and letting that plaintext leave the
	 * box are different decisions, and an operator may reasonably want the first
	 * without the second — or want it to reach a vendor they have accepted terms
	 * with without reaching a general cloud, which is the distinction a boolean
	 * could not express.
	 *
	 * An address that resolves to nothing gets the strictest answer: an
	 * unanswerable question is not a permission.
	 */
	public static function aiProcessingConsent(string $address): string {
		$row = self::domainPostureForAddress($address);
		if ($row === null) {
			return InboundEmailDomain::CONSENT_LOCAL;
		}
		$v = strtolower(trim((string)$row['ied_ai_processing_consent']));
		return in_array($v, InboundEmailDomain::CONSENTS, true) ? $v : InboundEmailDomain::CONSENT_LOCAL;
	}

	/**
	 * @var array<string, ?array> Per-request memo. The vault heartbeat asks this
	 * for every one of a user's recipes on every beat, and most of them point at
	 * the same handful of mailboxes — without the memo that is one query per
	 * recipe, every 25 seconds, on every page.
	 */
	private static $posture_cache = array();

	/** The domain posture columns behind an address, or null. */
	private static function domainPostureForAddress(string $address): ?array {
		$address = strtolower(trim($address));
		if ($address === '') return null;
		if (array_key_exists($address, self::$posture_cache)) {
			return self::$posture_cache[$address];
		}

		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT a.iea_inbound_email_alias_id, d.ied_inbound_email_domain_id, d.ied_domain, d.ied_is_imap_source,
			        d.ied_ai_processing_consent
			   FROM iea_inbound_email_aliases a
			   JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
			  WHERE a.iea_delete_time IS NULL
			    AND lower(a.iea_alias || '@' || d.ied_domain) = ?
			  LIMIT 1");
		$q->execute([$address]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		self::$posture_cache[$address] = ($row === false ? null : $row);
		return self::$posture_cache[$address];
	}

	/** Drop the per-request posture memo — for tests and for code that changes a
	 *  domain's level or AI consent and then re-reads it in the same request. */
	public static function clearPostureCache(): void {
		self::$posture_cache = array();
		self::$alias_cache = array();
	}

	/**
	 * Confirms $address resolves to a real, enabled, store-capable mailbox
	 * AND that $owner_user_id holds an explicit grant on it
	 * (ieg_inbound_email_mailbox_grants) — the same access check the Mailbox
	 * Reader itself enforces, so a recipe can never read mail its owner
	 * couldn't already see in their inbox. Returns the resolved alias id.
	 */
	public static function validateOwnerGrant(string $address, int $owner_user_id): int {
		$alias_id = self::resolveAliasId($address);
		if ($alias_id === null) {
			throw new InvalidArgumentException(
				"Mailbox to scan ($address) does not match a stored, enabled mailbox alias.");
		}

		$granted_ids = InboundEmailMailboxGrant::alias_ids_for_user($owner_user_id);
		if (!in_array($alias_id, $granted_ids, true)) {
			throw new InvalidArgumentException(
				"The recipe owner does not hold a mailbox grant for $address.");
		}

		return $alias_id;
	}

}
