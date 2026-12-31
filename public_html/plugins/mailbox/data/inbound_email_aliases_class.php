<?php
/**
 * InboundEmailAlias - Virtual mailbox aliases that forward to real addresses
 * or store the message locally.
 *
 * iea_security_level is this ONE mailbox's protection posture, and NULL — the
 * value every hosted mailbox carries — means "inherit the domain's"
 * (specs/mailbox_connect_flow.md § D). Protection attaches to the identity that
 * owns the mail: for hosted mail that identity is the domain (MX, SPF, DMARC and
 * DKIM are domain-level facts, and every mailbox under it inherits); for mail
 * pulled in over IMAP the identity is the mailbox, because gmail.com is not an
 * identity this deployment holds. Two people pulling their own Gmail into one
 * site would otherwise share a single setting, and sealed mail encrypts to one
 * person.
 *
 * security_level()/seals_content() are THE resolver — nothing else reads the
 * column, and nothing else reimplements the inherit rule. Every content-sealing
 * decision asks the alias; domain identity (DKIM, protected identity, DNS shape,
 * relay export) keeps asking the domain.
 *
 * @version 2.6 - in the 30 days after a DNS recovery a mailbox in use gets no new forwarding address and does not give
 *   up its own: not renamed, moved, switched off or deleted (MailboxAccessChanges::recoveryRefusal()); deleting one for
 *   good is written down
 * @version 2.5 - handoff_target(), handoff_end(), keeps_mail_as_safe_as(), here_mailbox(): a mailbox that may not
 *   forward may hand its mail to one mailbox here that keeps it at least as safe
 * @version 2.4 - is_here() and outside_destinations(): a destination that is a mailbox on this site is delivered here
 * @version 2.3 - save() writes down each address the mailbox's mail is newly forwarded to, and its own
 *   address once mail to it no longer reaches the mailbox (MailboxAccessChanges)
 * @version 2.2.1 - an address is judged among live mailboxes only, and what is refused is said to the person
 * @version 2.2 - iea_ai_processing_enabled + ai_switch_is_own() + ai_processing_allowed(): a mailbox
 *   sealed at a level of its own answers the AI question with its own switch (off until turned on),
 *   one inheriting its domain's level with the domain's
 * @version 2.1 - $anchor_fact = 'mailbox': every row carries a Fortress anchor seal
 *   (iea_anchor_seal, iea_anchor_counter; specs/fortress_new_material_anchors.md); record_forward()
 *   writes its two counters alone, so a forward never re-seals the row; security_level() checks the seal
 * @version 2.0 - iea_handler: a store-mode alias that also hands each new message to a plugin's
 *   InboundAddressHandler; such an alias accepts `+tag` sub-addresses (resolveRecipient())
 * @version 1.9 - forwarding_offered(): a Fortress mailbox, or one on a domain sealed at the
 *   relay, is store-only
 * @version 1.8 - effectiveLevelSql() reads a legacy unconverted Fortress domain as
 *   Private, as InboundEmailDomain::security_level() does
 * @version 1.7 - Fortress: an own 'fortress' reads as Fortress, seals_content() covers
 *   Private and Fortress, is_fortress(), iea_relay_identity_pin
 * @version 1.6 - two settable levels, Standard and Private; the reserved
 *   end-to-end value reads as Private, like the domain's resolver
 * @version 1.5 - the SQL level helpers normalise case exactly as the PHP
 *   resolver does, so the two can never disagree on a stored value
 * @version 1.4
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class InboundEmailAliasException extends SystemBaseException implements DisplayableErrorMessage {}

require_once(PathHelper::getIncludePath('plugins/mailbox/includes/NotifiesRelayMapOnChange.php'));

class InboundEmailAlias extends SystemBase {
	use NotifiesRelayMapOnChange {
		save as private saveNotifyingRelay;
		permanent_delete as private permanentDeleteNotifyingRelay;
	}
	public static $anchor_fact = 'mailbox';
	public static $prefix = 'iea';
	public static $tablename = 'iea_inbound_email_aliases';
	public static $access_class = 'config';
	public static $pkey_column = 'iea_inbound_email_alias_id';

	// Delivery mode values
	const MODE_FORWARD = 'forward';
	const MODE_STORE = 'store';
	const MODE_FORWARD_AND_STORE = 'forward_and_store';

	protected static $foreign_key_actions = [
		// permanent_delete, not cascade: an alias owns filters, grants and IMAP
		// feeds, and a flat SQL delete here would strand all of them.
		'iea_ied_inbound_email_domain_id' => ['action' => 'permanent_delete'],
	];

	// A forwarding alias needs somewhere to forward; a handler alias only stores.
	public static $test_fixture = array(
		'values' => array('iea_delivery_mode' => 'forward', 'iea_destinations' => 'mt-dest@example.com', 'iea_handler' => null),
		'formats' => array('iea_alias' => 'slug'),
	);

	public static $field_specifications = array(
		'iea_inbound_email_alias_id'      => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'iea_ied_inbound_email_domain_id' => array('type'=>'int4', 'is_nullable'=>false),
		'iea_alias'              => array('type'=>'varchar(255)', 'required'=>true, 'is_nullable'=>false),
		'iea_destinations'       => array('type'=>'text'),
		'iea_delivery_mode'      => array('type'=>'varchar(20)', 'default'=>'forward', 'is_nullable'=>false),
		'iea_description'        => array('type'=>'varchar(500)'),
		'iea_is_enabled'         => array('type'=>'bool', 'default'=>true, 'is_nullable'=>false),
		// This mailbox's own protection posture, or NULL to inherit the domain's
		// (specs/mailbox_connect_flow.md § D). NULL is what every existing row
		// means, so there is nothing to migrate. Read through security_level().
		'iea_security_level'     => array('type'=>'varchar(16)', 'is_nullable'=>true),
		// May Joinery AI read this mailbox's sealed mail while its reader's vault
		// is unlocked? Asked only when the mailbox seals at a level of its own
		// (ai_switch_is_own()); a mailbox inheriting its domain's level answers
		// with the domain's switch. Off until someone turns it on.
		'iea_ai_processing_enabled' => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// The relay identity the owner's browser pinned for this Fortress
		// mailbox under Seal at the relay (specs/client_custody_mail.md § R10):
		// JSON {relay_identity_public_key, mac}, the MAC made with a key only
		// the owner's `mail` vault derives, so the server cannot forge or alter
		// a pin the browser will accept. NULL until first use.
		'iea_relay_identity_pin' => array('type'=>'text', 'is_nullable'=>true),
		// The plugin handler key this alias hands each new message to
		// (InboundHandlerRegistry), or NULL for an ordinary mailbox. Only meaningful
		// on a store-mode alias; a handler alias also accepts `+tag` sub-addresses.
		'iea_handler'            => array('type'=>'varchar(64)', 'is_nullable'=>true),
		'iea_forward_count'      => array('type'=>'int4', 'default'=>'0'),
		'iea_last_forward_time'  => array('type'=>'timestamp(6)'),
		'iea_create_time'        => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'iea_update_time'        => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'iea_delete_time'        => array('type'=>'timestamp(6)'),
		// The Fortress anchor's own columns (FortressAnchor): written only by the anchor.
		'iea_anchor_seal'        => array('type'=>'varchar(64)', 'is_nullable'=>true),
		'iea_anchor_counter'     => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0),
	);

	function prepare() {
		// Normalize alias to lowercase
		$alias = strtolower(trim($this->get('iea_alias')));
		$this->set('iea_alias', $alias);

		// Validate alias format (alphanumeric, dots, hyphens, underscores)
		if (!preg_match('/^[a-z0-9][a-z0-9._-]*$/', $alias)) {
			throw new InboundEmailAliasException('Alias must be alphanumeric (dots, hyphens, underscores allowed).');
		}

		// Validate delivery mode
		$mode = $this->get('iea_delivery_mode');
		if (!$mode) {
			$mode = self::MODE_FORWARD;
			$this->set('iea_delivery_mode', $mode);
		}
		if (!in_array($mode, [self::MODE_FORWARD, self::MODE_STORE, self::MODE_FORWARD_AND_STORE], true)) {
			throw new InboundEmailAliasException('Invalid delivery mode: ' . htmlspecialchars($mode));
		}

		$forwards = ($mode === self::MODE_FORWARD || $mode === self::MODE_FORWARD_AND_STORE);

		// A handler alias hands each stored message to a plugin, so it is a store-mode
		// alias: nothing forwards from it, and a sealing level would leave the plugin
		// nothing it may read (the hand-over refuses one anyway).
		$handler = trim((string)$this->get('iea_handler'));
		if ($handler !== '') {
			if (!preg_match('/^[a-z0-9][a-z0-9_]{0,63}$/', $handler)) {
				throw new InboundEmailAliasException('A handler key is lowercase letters, digits and underscores.');
			}
			if ($mode !== self::MODE_STORE) {
				throw new InboundEmailAliasException('A handler alias stores its mail; it cannot forward.');
			}
			$this->set('iea_handler', $handler);
		} else {
			$this->set('iea_handler', null);
		}

		// Destinations rules depend on delivery mode.
		$destinations = $this->get('iea_destinations');
		$dest_list = $this->parse_destinations($destinations);

		if ($forwards) {
			if (empty($dest_list)) {
				throw new InboundEmailAliasException('At least one destination email address is required when forwarding.');
			}

			$settings = Globalvars::get_instance();
			$max_destinations = intval($settings->get_setting('mailbox_forwarding_max_destinations')) ?: 10;
			if (count($dest_list) > $max_destinations) {
				throw new InboundEmailAliasException('Maximum ' . $max_destinations . ' destinations allowed.');
			}

			foreach ($dest_list as $dest) {
				if (!filter_var($dest, FILTER_VALIDATE_EMAIL)) {
					throw new InboundEmailAliasException('Invalid destination email address: ' . htmlspecialchars($dest));
				}
			}

			$this->set('iea_destinations', implode(',', $dest_list));
		} else {
			// Pure store: destinations are ignored / cleared.
			$this->set('iea_destinations', '');
		}

		// Two live mailboxes of a domain never share an address; one in the trash keeps its own.
		if (!$this->get('iea_delete_time')) {
			$existing = new MultiInboundEmailAlias(array(
				'domain_id' => $this->get('iea_ied_inbound_email_domain_id'),
				'alias' => $alias,
				'deleted' => false
			));
			foreach ($existing as $ex) {
				if ($ex->key != $this->key) {
					throw new InboundEmailAliasException('This alias already exists for this domain.');
				}
			}
		}

	}

	/**
	 * The addresses this save would start forwarding the mailbox's mail to:
	 * those it forwards to as set now, less those it forwards to as stored. A
	 * mailbox that is switched off, in the trash or store-only forwards nowhere.
	 *
	 * @return string[]
	 */
	function new_forwards(): array {
		$now = $this->forwards_to(array(
			'iea_is_enabled'    => $this->get('iea_is_enabled') ?? true,
			'iea_delete_time'   => $this->get('iea_delete_time'),
			'iea_delivery_mode' => $this->get('iea_delivery_mode') ?? self::MODE_FORWARD,
			'iea_destinations'  => $this->get('iea_destinations'),
		));
		if ($this->key === NULL) {
			return $now;
		}
		$stored = array();
		foreach (array('iea_is_enabled', 'iea_delete_time', 'iea_delivery_mode', 'iea_destinations') as $column) {
			$stored[$column] = $this->access_stored($column);
		}
		return array_values(array_diff($now, $this->forwards_to($stored)));
	}

	private function forwards_to(array $row): array {
		if (!$row['iea_is_enabled'] || $row['iea_delete_time']
				|| !in_array($row['iea_delivery_mode'], array(self::MODE_FORWARD, self::MODE_FORWARD_AND_STORE), true)) {
			return array();
		}
		return array_values(array_unique($this->parse_destinations($row['iea_destinations'])));
	}

	/**
	 * Does this save give up the mailbox's address: renamed, moved to another
	 * domain, put in the trash (each leaves the address free for another) or
	 * switched off?
	 */
	private function gives_up_address(): bool {
		if ($this->key === NULL || $this->access_stored('iea_delete_time')) {
			return false;
		}
		return $this->get('iea_delete_time')
			|| ($this->access_stored('iea_is_enabled') && !$this->get('iea_is_enabled'))
			|| strcasecmp((string)$this->access_stored('iea_alias'), (string)$this->get('iea_alias')) !== 0
			|| $this->value_changes('iea_ied_inbound_email_domain_id');
	}

	/** The address whose mail reaches this mailbox as stored; null when it is switched off or in the trash. */
	private function stored_live_address(): ?string {
		if ($this->key === NULL || !$this->access_stored('iea_is_enabled') || $this->access_stored('iea_delete_time')) {
			return null;
		}
		$domain = new InboundEmailDomain($this->access_stored('iea_ied_inbound_email_domain_id'), TRUE);
		return $this->access_stored('iea_alias') . '@' . $domain->get('ied_domain');
	}

	/** Refuse, in the 30 days after a recovery, what would take the mail of a mailbox in use. */
	private function refuse_after_recovery(): void {
		$refusal = $this->key ? MailboxAccessChanges::recoveryRefusal(intval($this->key), 0) : null;
		if ($refusal !== null) {
			throw new InboundEmailAliasException($refusal);
		}
	}

	/**
	 * Deleting a mailbox for good leaves its address free for another: written
	 * down with it when its mail still reached it, or not made.
	 */
	public function permanent_delete($debug = false) {
		if ($debug) {
			return $this->permanentDeleteNotifyingRelay($debug);
		}
		$this->refuse_after_recovery();
		$lost = $this->stored_live_address();
		if ($lost === null) {
			return $this->permanentDeleteNotifyingRelay($debug);
		}
		$alias_id = intval($this->key);
		$domain_id = intval($this->access_stored('iea_ied_inbound_email_domain_id'));
		return MailboxAccessChanges::together(function () use ($debug, $lost, $alias_id, $domain_id) {
			$result = $this->permanentDeleteNotifyingRelay($debug);
			MailboxAccessChanges::stopped($alias_id, $domain_id, $lost);
			return $result;
		});
	}

	/**
	 * A save that starts forwarding somewhere new, or stops the mailbox's own
	 * mail from reaching it, is written down with it, or not made.
	 */
	public function save($debug = false) {
		$new_forwards = $debug ? array() : $this->new_forwards();
		$gives_up = !$debug && $this->gives_up_address();
		if ($new_forwards || $gives_up) {
			$this->refuse_after_recovery();
		}
		$lost = $gives_up ? $this->stored_live_address() : null;
		if (!$new_forwards && $lost === null) {
			return $this->saveNotifyingRelay($debug);
		}
		return MailboxAccessChanges::together(function () use ($debug, $new_forwards, $lost) {
			$result = $this->saveNotifyingRelay($debug);
			if ($lost !== null) {
				MailboxAccessChanges::stopped(intval($this->key), intval($this->get('iea_ied_inbound_email_domain_id')), $lost);
			}
			foreach ($new_forwards as $address) {
				MailboxAccessChanges::forwarding(intval($this->key), intval($this->get('iea_ied_inbound_email_domain_id')), $address);
			}
			return $result;
		});
	}

	/**
	 * Parse destinations string into array (handles comma or newline separated).
	 */
	function parse_destinations($destinations) {
		// An alias with no destinations stores NULL, and every caller passes the
		// column straight in, so the empty case reaches here as NULL rather than
		// ''. trim(NULL) is deprecated and becomes a TypeError in PHP 9; the
		// empty-array result is unchanged.
		$raw = preg_split('/[\s,]+/', trim((string)$destinations));
		$clean = array();
		foreach ($raw as $d) {
			$d = trim($d);
			if (!empty($d)) {
				$clean[] = strtolower($d);
			}
		}
		return $clean;
	}

	/**
	 * Get destinations as an array.
	 */
	function get_destinations_array() {
		return $this->parse_destinations($this->get('iea_destinations'));
	}

	/**
	 * Get the full email address for this alias.
	 */
	function get_full_address() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		$domain = new InboundEmailDomain($this->get('iea_ied_inbound_email_domain_id'), TRUE);
		return $this->get('iea_alias') . '@' . $domain->get('ied_domain');
	}

	/**
	 * Count a forwarded message. Only the two counters are written: a save of
	 * the whole row on every message would re-seal it each time (and, run by
	 * the router where no one watches, would be the save that seals over a
	 * hand edit), and the counters are not part of what the mailbox's seal
	 * covers.
	 */
	function record_forward() {
		$now = gmdate('Y-m-d H:i:s');
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE iea_inbound_email_aliases SET iea_forward_count = COALESCE(iea_forward_count, 0) + 1,
				iea_last_forward_time = ? WHERE iea_inbound_email_alias_id = ? RETURNING iea_forward_count');
		$q->execute(array($now, (int)$this->key));
		$count = $q->fetchColumn();
		if ($count !== false && is_object($this->data)) {
			$this->data->iea_forward_count = (int)$count;
			$this->data->iea_last_forward_time = $now;
		}
	}

	/**
	 * This mailbox's protection level (specs/mailbox_connect_flow.md § D) — the
	 * one answer every content-sealing decision asks for. Its own value when it
	 * has one, otherwise the domain's, and Standard for a stored value that is
	 * not a level at all (the same rule the domain applies; the column is only
	 * ever written through validated pickers).
	 *
	 * An own 'fortress' is Fortress. The old level model's mailbox-level value
	 * of that name was converted to 'private' by mailbox migration
	 * ied_003_private_with_addons, which runs in the same upgrade that ships
	 * this reading; a row it has not reached yet seals to a `mail` vault its
	 * owner does not hold, which holds the mail rather than storing it open.
	 */
	function security_level() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		// The row must be what the server sealed (log-only until FortressAnchor::ENFORCE).
		FortressAnchorRows::verifyModel('mailbox', $this);
		$own = strtolower(trim((string)$this->get('iea_security_level')));
		if ($own !== '') {
			return in_array($own, InboundEmailDomain::SETTABLE_LEVELS, true)
				? $own : InboundEmailDomain::LEVEL_STANDARD;
		}
		return self::domainLevel(intval($this->get('iea_ied_inbound_email_domain_id')));
	}

	/** True when this mailbox seals stored content at rest (Private or Fortress). */
	function seals_content() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		return in_array($this->security_level(),
			array(InboundEmailDomain::LEVEL_PRIVATE, InboundEmailDomain::LEVEL_FORTRESS), true);
	}

	/**
	 * Does this mailbox answer the AI question with its own switch? True when
	 * it seals at a level of its own (a pulled-in mailbox set to Private, say,
	 * on a domain that is not): the domain's switch was set for the domain's
	 * mail, never for a mailbox protected separately from it.
	 */
	function ai_switch_is_own() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		$own = strtolower(trim((string)$this->get('iea_security_level')));
		return in_array($own, array(InboundEmailDomain::LEVEL_PRIVATE, InboundEmailDomain::LEVEL_FORTRESS), true)
			&& $this->seals_content();
	}

	/**
	 * May Joinery AI read this mailbox's mail? Mail stored ready to read needs
	 * no consent: the server reads it anyway. Sealed mail needs a yes from the
	 * switch that belongs to it: the mailbox's own (ai_switch_is_own()), or else
	 * the domain's.
	 */
	function ai_processing_allowed() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		if (!$this->seals_content()) {
			return true;
		}
		if ($this->ai_switch_is_own()) {
			return (bool)$this->get('iea_ai_processing_enabled');
		}
		$domain = new InboundEmailDomain(intval($this->get('iea_ied_inbound_email_domain_id')), TRUE);
		return $domain->key ? (bool)$domain->get('ied_ai_processing_enabled') : false;
	}

	/** True when this mailbox's mail seals end-to-end, to its owner's `mail` vault. */
	function is_fortress() {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		return $this->security_level() === InboundEmailDomain::LEVEL_FORTRESS;
	}

	/**
	 * May this mailbox forward? Not at Fortress, and not on a domain with Seal
	 * at the relay: its mail is sealed to a key the server does not hold, and a
	 * forward hands the recipient's provider a readable copy, which is what
	 * those levels exist to prevent. Such a mailbox is store-only; one saved
	 * with a forwarding mode before the level was raised stores instead.
	 */
	function forwarding_offered(): bool {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		if ($this->is_fortress()) {
			return false;
		}
		$domain_id = intval($this->get('iea_ied_inbound_email_domain_id'));
		if ($domain_id <= 0) {
			return true;
		}
		$domain = new InboundEmailDomain($domain_id, TRUE);
		return !$domain->key || !$domain->relay_seals_to_owner();
	}

	/** True when this mailbox's delivery mode forwards (forward or forward_and_store). */
	function mode_forwards(): bool {
		$mode = (string)$this->get('iea_delivery_mode') ?: self::MODE_FORWARD;
		return $mode === self::MODE_FORWARD || $mode === self::MODE_FORWARD_AND_STORE;
	}

	/** True when this mailbox carries a level of its own rather than inheriting. */
	function has_own_security_level(): bool {
		return trim((string)$this->get('iea_security_level')) !== '';
	}

	/** The plugin handler key this alias hands mail to, or '' for an ordinary mailbox. */
	function handler_key(): string {
		return trim((string)$this->get('iea_handler'));
	}

	/** True when this alias hands each new message to a plugin handler. */
	function has_handler(): bool {
		return $this->handler_key() !== '';
	}

	/**
	 * Find the enabled alias a recipient local part belongs to, with its sub-address tag.
	 *
	 * An exact match wins. Failing that, `base+tag` resolves to `base` — but only
	 * when `base` is a handler alias; an ordinary alias is never sub-addressed, so
	 * its behaviour does not change. The `+` cannot appear in an alias (prepare()
	 * refuses it), so an exact match and a sub-address never collide.
	 *
	 * This is the one place the rule lives: the router, GetByAddress() and (as the
	 * same SQL) the recipient check at the site's mail server all agree with it.
	 *
	 * @return array{0:?InboundEmailAlias,1:?string} [alias, tag]; tag is null for an exact match
	 */
	static function resolveRecipient(int $domain_id, string $local_part): array {
		$local_part = strtolower(trim($local_part));
		$exact = self::enabledAliasNamed($domain_id, $local_part);
		if ($exact) {
			return array($exact, null);
		}
		$plus = strpos($local_part, '+');
		if ($plus === false || $plus === 0) {
			return array(null, null);
		}
		$base = self::enabledAliasNamed($domain_id, substr($local_part, 0, $plus));
		if ($base && $base->has_handler()) {
			return array($base, substr($local_part, $plus + 1));
		}
		return array(null, null);
	}

	private static function enabledAliasNamed(int $domain_id, string $name): ?InboundEmailAlias {
		if ($name === '') {
			return null;
		}
		$results = new MultiInboundEmailAlias(array(
			'domain_id' => $domain_id,
			'alias' => $name,
			'deleted' => false
		));
		foreach ($results as $alias) {
			return $alias->get('iea_is_enabled') ? $alias : null;
		}
		return null;
	}

	/**
	 * The domain's level, read fresh every time.
	 *
	 * NOT memoized, deliberately. A level is mutable — a raise or a lowering
	 * changes it mid-request, and the code that acts on the change is running in
	 * that same request. A cache here answered "private" to everything after a
	 * lowering, so a mailbox that had just converged still claimed to be sealed.
	 * A stale posture is the one kind of wrong answer this resolver must never
	 * give, and one extra row read is not a price worth paying to risk it.
	 */
	private static function domainLevel(int $domain_id): string {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		if ($domain_id <= 0) {
			return InboundEmailDomain::LEVEL_STANDARD;
		}
		$domain = new InboundEmailDomain($domain_id, TRUE);
		return $domain->key ? $domain->security_level() : InboundEmailDomain::LEVEL_STANDARD;
	}

	/**
	 * True when any live mailbox on this domain carries a sealing level of its
	 * own — the question a domain-wide surface has to ask before deciding that
	 * "the domain is Standard" settles anything.
	 */
	static function domainHasSealingMailbox(int $domain_id): bool {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		if ($domain_id <= 0) {
			return false;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare(
			'SELECT 1 FROM iea_inbound_email_aliases
			 WHERE iea_ied_inbound_email_domain_id = ? AND iea_delete_time IS NULL
			   AND LOWER(TRIM(iea_security_level)) IN (?, ?) LIMIT 1');
		$stmt->execute(array($domain_id, InboundEmailDomain::LEVEL_PRIVATE, InboundEmailDomain::LEVEL_FORTRESS));
		return (bool)$stmt->fetchColumn();
	}

	/**
	 * The effective-level SQL expression for a query that has joined a message
	 * to its alias and its domain: the alias's own value when it has one, the
	 * domain's otherwise. The one place the inherit rule is expressed in SQL, so
	 * a set-based query and the PHP resolver can never disagree.
	 *
	 * $alias_tbl / $domain_tbl are the query's table aliases. A message with no
	 * mailbox (the catch-all) has no alias row, so the LEFT JOIN's NULL falls
	 * through to the domain — which is exactly whose mail it is. A domain's
	 * legacy unconverted 'fortress' (InboundEmailDomain::is_unconverted()) reads
	 * as Private, as its PHP resolver reads it.
	 */
	static function effectiveLevelSql(string $alias_tbl, string $domain_tbl): string {
		// LOWER/TRIM mirror the PHP resolver's normalisation, so a value that
		// only a hand edit could have miscased still reads as the same level
		// here as it does there.
		return "COALESCE(NULLIF(LOWER(TRIM($alias_tbl.iea_security_level)), ''),"
			. " CASE WHEN LOWER(TRIM($domain_tbl.ied_security_level)) = '" . InboundEmailDomain::LEVEL_FORTRESS . "'"
			. " AND $domain_tbl.ied_level_set_time IS NULL THEN '" . InboundEmailDomain::LEVEL_PRIVATE . "'"
			. " ELSE LOWER(TRIM($domain_tbl.ied_security_level)) END)";
	}

	/**
	 * Look up an alias by full email address.
	 * Returns InboundEmailAlias or false.
	 */
	static function GetByAddress($email_address) {
		$email_address = strtolower(trim($email_address));
		$parts = explode('@', $email_address, 2);
		if (count($parts) !== 2) {
			return false;
		}

		$local_part = $parts[0];
		$domain_name = $parts[1];

		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		$domain = InboundEmailDomain::GetByDomain($domain_name);
		if (!$domain || !$domain->get('ied_is_enabled')) {
			return false;
		}

		list($alias) = self::resolveRecipient(intval($domain->key), $local_part);
		return $alias ?: false;
	}

	/**
	 * True when an address is a live mailbox on this site: its domain is one
	 * this site receives mail for (is_authoritative(), so never a connected
	 * Gmail or Outlook mailbox's anchor) and resolveRecipient() finds an enabled
	 * mailbox for it. A forward to such an address is delivered here, as mail
	 * sent to it, with no confirmation and no relay
	 * (specs/mailbox_forward_here.md). Anything else, a typo or an address on
	 * one of this site's domains that no mailbox answers, is forwarded as any
	 * outside address is.
	 */
	static function is_here(string $address): bool {
		return self::here_mailbox($address) !== null;
	}

	/** The live mailbox on this site an address is (is_here()), or null. */
	static function here_mailbox(string $address): ?InboundEmailAlias {
		$parts = explode('@', strtolower(trim($address)), 2);
		if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
			return null;
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		$domain = InboundEmailDomain::GetByDomain($parts[1]);
		if (!$domain || !$domain->is_authoritative()) {
			return null;
		}
		list($alias) = self::resolveRecipient(intval($domain->key), $parts[0]);
		return $alias;
	}

	/**
	 * The mailbox here a mailbox that may not forward (forwarding_offered() is
	 * false: Fortress, or Seal at the relay) hands its mail to, or null.
	 *
	 * Such a mailbox's mail never leaves this site, but it may go to one other
	 * mailbox on it, as mail sent to that mailbox: the mode is Forward, the one
	 * destination is a live mailbox here other than this one, and that mailbox
	 * keeps mail at least as safe (keeps_mail_as_safe_as()). The relay then
	 * seals this address's mail to that mailbox's key, and the pull files it
	 * there (RelayMapExporter, RelaySpoolConsumer); mail this site opens on
	 * arrival is delivered there (InboundEmailRouter::deliverHere()).
	 * Anything else stores instead, as before.
	 */
	function handoff_target(): ?InboundEmailAlias {
		if ($this->forwarding_offered() || (string)$this->get('iea_delivery_mode') !== self::MODE_FORWARD) {
			return null;
		}
		$destinations = $this->get_destinations_array();
		if (count($destinations) !== 1) {
			return null;
		}
		$target = self::here_mailbox((string)reset($destinations));
		if ($target === null || ($this->key && intval($target->key) === intval($this->key)) || $target->has_handler()) {
			return null;
		}
		return $target->keeps_mail_as_safe_as($this) ? $target : null;
	}

	/**
	 * The mailbox this one's mail ends in when it hands off (handoff_target(),
	 * followed while each hands off again), or null when it does not. A chain
	 * that comes back on itself hands off to nothing, so each mailbox on the
	 * loop keeps its own mail. Every caller asks this, never handoff_target()
	 * alone: a mailbox on a loop passes that one.
	 */
	function handoff_end(): ?InboundEmailAlias {
		$seen = array(intval($this->key));
		$end = null;
		$next = $this->handoff_target();
		while ($next !== null) {
			if (in_array(intval($next->key), $seen, true)) {
				return null;
			}
			$seen[] = intval($next->key);
			$end = $next;
			$next = $next->handoff_target();
		}
		return $end;
	}

	/**
	 * Does this mailbox keep mail at least as safe as $source? Its level is
	 * the same or higher (Standard, Private, Fortress), and where $source's
	 * domain seals at the relay, so does this one's: mail handed to it is then
	 * sealed as $source's own would be, or more strongly.
	 */
	function keeps_mail_as_safe_as(InboundEmailAlias $source): bool {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
		$rank = array(InboundEmailDomain::LEVEL_STANDARD => 0, InboundEmailDomain::LEVEL_PRIVATE => 1,
			InboundEmailDomain::LEVEL_FORTRESS => 2);
		if (($rank[$this->security_level()] ?? 0) < ($rank[$source->security_level()] ?? 0)) {
			return false;
		}
		$source_domain = new InboundEmailDomain(intval($source->get('iea_ied_inbound_email_domain_id')), TRUE);
		if (!$source_domain->key || !$source_domain->relay_seals_to_owner()) {
			return true;
		}
		$domain = new InboundEmailDomain(intval($this->get('iea_ied_inbound_email_domain_id')), TRUE);
		return $domain->key && $domain->relay_seals_to_owner();
	}

	/**
	 * This mailbox's destinations that are not a mailbox here (is_here()): the
	 * ones that are really forwarded, and so the ones that make the mailbox
	 * count as forwarding.
	 *
	 * @return string[]
	 */
	function outside_destinations(): array {
		$outside = array();
		foreach ($this->get_destinations_array() as $dest) {
			if (!self::is_here($dest)) {
				$outside[] = $dest;
			}
		}
		return $outside;
	}
}

class MultiInboundEmailAlias extends SystemMultiBase {
	protected static $model_class = 'InboundEmailAlias';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['domain_id'])) {
			$filters['iea_ied_inbound_email_domain_id'] = [$this->options['domain_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['alias'])) {
			$filters['iea_alias'] = [$this->options['alias'], PDO::PARAM_STR];
		}

		if (isset($this->options['delivery_mode'])) {
			$filters['iea_delivery_mode'] = [$this->options['delivery_mode'], PDO::PARAM_STR];
		}

		if (isset($this->options['enabled'])) {
			$filters['iea_is_enabled'] = $this->options['enabled'] ? "= true" : "= false";
		}


		return $this->_get_resultsv2('iea_inbound_email_aliases', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
