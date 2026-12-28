<?php
/**
 * RelayMapExporter - build this deployment's MAP FRAGMENT for the relay.
 *
 * The relay holds no database connection, so everything it needs to validate
 * recipients at SMTP time and seal to the right key is compiled here
 * from the enabled InboundEmailDomain + InboundEmailAlias rows and pushed over
 * the tunnel as ONE JSON fragment (specs/mailbox_relay_shared_fleet.md § Map
 * sync: fragment push and shard-side merge). The fragment carries ONLY this
 * tenant's routing data — its domains, recipients, forwarding domains, and its
 * transport key. The
 * relay's merge unit validates it against the tenant's root-owned domain
 * allowlist and derives all Postfix map lines shard-side; nothing this side
 * emits can bypass that validation.
 *
 * The seal target per recipient: a recipient on a domain with the Seal at the
 * relay add-on whose single grantee holds a Sealed Vault → seal to that vault's
 * public key (key_kind=user); everyone else seals
 * to the relay's ambient transport key (key_kind=transport), which Joinery opens
 * at pull. Catch-all recipients have no single owner, so they are always
 * transport-sealed. A Fortress mailbox under the add-on seals to its owner's
 * browser-held mail key (key_kind=client, key_scope=mail) when the relay can
 * write the browser's format; otherwise it takes the transport key. A mailbox
 * that hands its mail to another mailbox here (InboundEmailAlias::
 * handoff_end()) takes that mailbox's seal target.
 *
 * The relay only receives (specs/relay_receive_only_forwarding.md): every
 * recipient it is told about is spooled, a forwarding mailbox included, and
 * this site forwards it at pull through its own email service. So the fragment
 * carries no forward instructions — no destinations, no forward From identity,
 * no SRS secret. The forwarding domains stay: bounces of the forwards this site
 * sends return to them, and the relay spools those too.
 *
 * @version 2.12 - a mailbox that hands its mail to another here is sealed to that mailbox's key (recipientSealTarget())
 * @version 2.11 - SRS bounce addresses are taken only while SRS has its secret (SRSRewriter::ready())
 * @version 2.10 - mail_apps' settings are read silently: they are absent wherever that plugin is not installed
 * @version 2.9 - relayTakes() asks only the relay's version: every key is X-Wing
 * @version 2.8 - a key the relay cannot take (an X-Wing key, to a relay older than 3.16) is never put
 *                in the map: that mailbox takes the transport key until the relay reports 3.16
 *                (relayTakes(); specs/post_quantum_sealing.md Q8)
 * @version 2.7 - mail_apps_origins: this server's addresses while mail apps reach it through the relay (relay 3.11)
 * @version 2.6 - a handler alias (iea_handler) is marked accepts_tag, so the relay takes its +tag sub-addresses
 * @version 2.5 - no forward instructions: every recipient and a forwarding catch-all are
 *                spooled, and the site forwards at pull (specs/relay_receive_only_forwarding.md)
 * @version 2.4 - a Fortress mailbox under the Seal at the relay add-on seals to the owner's
 *                mail key (key_kind=client) on a relay that reports it can (RelayVersion::sealsForBrowsers,
 *                specs/client_custody_mail.md WP7, B35)
 * @version 2.3 - a Fortress mailbox takes the transport key until the relay seals to the mail key
 * @version 2.2 - the owner-key seal target follows the Seal at the relay add-on
 *                (ied_relay_seals_to_owner), not a level
 * @version 2.1 - the fragment carries Joinery Direct's served kinds, decoy secret,
 *                limits and caps, so the relay serves the channel as DATA
 * @version 2.0 - emits the tenancy-native fragment (fragment_format 1); the
 *                Postfix artifacts are derived by the relay-side merge unit
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

class RelayMapExporter {

	/** @var MailboxRelay */
	private $relay;
	/** @var string */
	private $transport_public_key;
	/** @var Globalvars */
	private $settings;
	/** Per-request owner→vault-public-key cache so a busy domain resolves once. */
	private $vault_cache = array();

	public function __construct(MailboxRelay $relay) {
		$this->relay = $relay;
		$this->transport_public_key = $relay->ensureTransportKeypair();
		$this->settings = Globalvars::get_instance();
	}

	/**
	 * Build the fragment. The output is DETERMINISTIC for a given routing state
	 * (no timestamps, no counters — the fragment's 'version' is 0 here and
	 * stamped by RelayMapSync just before a real push) so the sync can hash it
	 * and skip an unchanged push. Returns:
	 *   [ 'fragment' => string ]   // the fragment JSON (pretty)
	 */
	public function build(): array {
		$domains = new MultiInboundEmailDomain(array('enabled' => true, 'deleted' => false));
		$domains->load();

		$fragment = array(
			'fragment_format'      => 1,
			'tenant'               => $this->relay->tenantSlug(),
			'version'              => 0,
			'transport_public_key' => $this->transport_public_key,
			'forwarding_domains'   => array(),
			'recipients'           => array(),
			'domains'              => array(),
		);

		// Joinery Direct (docs/joinery_direct.md § The relay as the endpoint).
		// On a relay-fronted deployment the relay IS the endpoint, so everything it needs to answer a
		// preflight travels here AS DATA: the served-kind list it compares as
		// opaque strings, the domain secret behind decoy keys, and the limits and
		// caps it enforces at the edge. That is what keeps a new payload kind a
		// map update rather than a relay release — RELAY_VERSION moves only when
		// the shared layer itself changes.
		$fragment = array_merge($fragment, $this->directFragment());

		// The mail apps pass-through (relay 3.11; specs/mail_apps_plugin.md §
		// Where programs connect): while this site has mail apps on through the
		// relay, the relay passes mail programs to these addresses on 993 and
		// 465. Always present, so turning mail apps off empties it at the edge.
		$fragment['mail_apps_origins'] = $this->mailAppsOrigins();

		// SRS-bounce accept (specs/mailbox_relay_fix_pack.md § Fix 6): bounces to
		// mail this site forwarded return to SRS0=...@forwardingdomain, whose MX is
		// the relay, and which is not in the alias list. The relay must accept these (the merge derives a regexp
		// check_recipient_access entry per forwarding domain) and the sealer must
		// store them (transport key) so the pull consumer can decode the NDR.
		// Only while SRS is ready: with SRS off no forward generates an SRS
		// sender, so accepting the addresses would only spool bounces the
		// consumer must then discard (§ R2-4).
		$srs_on = SRSRewriter::ready();
		$forwarding_domains = array();

		foreach ($domains as $domain) {
			$domain_name = strtolower(trim((string)$domain->get('ied_domain')));
			if ($domain_name === '') {
				continue;
			}
			// IMAP-source domains (mail pulled by IMAP poll, no MX at the relay) are
			// not fronted by the relay. Including them makes the relay wrongly
			// authoritative for e.g. gmail.com, so a forward to any address there
			// loops back into the sealer instead of leaving over SMTP.
			if ((bool)$domain->get('ied_is_imap_source')) {
				continue;
			}

			$catch_all_mode = (string)$domain->get('ied_catch_all_mode');
			$catch_all_address = trim((string)$domain->get('ied_catch_all_address'));
			$reject_unmatched = (bool)$domain->get('ied_reject_unmatched');
			$forwarding_domain = strtolower((string)$domain->forwarding_subdomain());
			if ($srs_on && $forwarding_domain !== '') {
				$forwarding_domains[$forwarding_domain] = true;
			}

			// The catch-all as the relay sees it: anything it must accept is
			// spooled (a forwarding catch-all too; this site forwards it), else
			// none, where reject_unmatched decides.
			$map_catch_mode = 'none';
			if ($catch_all_mode === InboundEmailDomain::CATCHALL_STORE
					|| ($catch_all_mode === InboundEmailDomain::CATCHALL_FORWARD && $catch_all_address !== '')) {
				$map_catch_mode = 'store';
			}

			$fragment['domains'][$domain_name] = array(
				'catch_all_mode'    => $map_catch_mode,
				'reject_unmatched'  => $reject_unmatched,
				'public_key'        => $this->transport_public_key,
				'key_kind'          => 'transport',
				'forwarding_domain' => $forwarding_domain,
			);

			$aliases = new MultiInboundEmailAlias(array(
				'domain_id' => $domain->key, 'enabled' => true, 'deleted' => false,
			));
			$aliases->load();

			foreach ($aliases as $alias) {
				$local = strtolower(trim((string)$alias->get('iea_alias')));
				if ($local === '') {
					continue;
				}
				$address = $local . '@' . $domain_name;

				list($public_key, $key_kind, $generation) = $this->recipientSealTarget($alias, $domain);

				$fragment['recipients'][$address] = array(
					'public_key'        => $public_key,
					'key_kind'          => $key_kind,
					// The generation the relay reports in a Direct accept, so a
					// sealed part can be tagged with the key it was sealed to and
					// an unopenable message told apart from a corrupt one.
					'key_generation'    => $generation,
					// Spooled whatever the mailbox's mode: a forward is sent
					// from here at pull, never by the relay.
					'mode'              => 'store',
					'forwarding_domain' => $forwarding_domain,
				);
				// A handler alias also takes `local+tag@domain` (RelayVersion::
				// ACCEPTS_SUBADDRESSES). Present only when true, so an older relay
				// and an unchanged routing state see the same fragment as before.
				if (trim((string)$alias->get('iea_handler')) !== '') {
					$fragment['recipients'][$address]['accepts_tag'] = true;
				}
				if ($key_kind === 'client') {
					$fragment['recipients'][$address]['key_scope'] = InboundEmailMessage::SEAL_SCOPE_FORTRESS;
				}
			}
		}

		$fragment['forwarding_domains'] = array_keys($forwarding_domains);
		sort($fragment['forwarding_domains']);

		// Deterministic ordering so an unchanged routing state hashes identically.
		ksort($fragment['recipients']);
		ksort($fragment['domains']);

		return array(
			'fragment' => json_encode($fragment, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
		);
	}

	/**
	 * This server's public addresses while the mail_apps plugin serves mail
	 * programs through this relay: its switch is on and the name it serves is
	 * the relay's mail host name. Read from mail_apps' own settings, which do
	 * not exist where that plugin is not installed, so mailbox depends on
	 * nothing of it, and read silently, since their absence is expected.
	 * Never a private or reserved address: the relay refuses those, and would
	 * refuse the whole fragment with them.
	 */
	private function mailAppsOrigins(): array {
		$name = strtolower(trim((string)$this->settings->get_setting('mail_apps_served_name', true, true)));
		if (!$this->settings->get_setting('mail_apps_enabled', true, true) || $name === ''
				|| $name !== strtolower(trim((string)$this->relay->get('mrl_mx_hostname')))) {
			return array();
		}
		// IPv4 only: the relay dials this server from the address this
		// deployment records for it (mrl_public_ip, IPv4), which is the one the
		// server's firewall and gateway can trust. A program's own IPv6 address
		// still reaches the gateway, in the PROXY line.
		$ip = InboundEmailHealth::originAddresses()['ipv4'];
		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && IpAddress::isPublic($ip)
			? array($ip) : array();
	}

	/**
	 * The Joinery Direct half of the fragment.
	 *
	 * With Direct off this still ships `direct_enabled: false` rather than
	 * omitting the keys, so a relay merging an older fragment and a newer one
	 * reads the same shape from both and a tenant turning Direct OFF actually
	 * turns it off at the edge.
	 */
	private function directFragment(): array {
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectSettings.php'));
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectKinds.php'));

		if (!DirectSettings::enabled()) {
			return array('direct_enabled' => false, 'direct_kinds' => array());
		}
		return array(
			'direct_enabled'      => true,
			'direct_kinds'        => array_values(DirectKinds::servedNames()),
			// The relay answers preflights on this tenant's behalf, so it needs
			// the same secret the box would derive a decoy from — a decoy that
			// differed between the two would be a distinguisher in itself.
			'direct_decoy_secret' => DirectSettings::decoySecret(),

			'direct_preflight_limit'          => DirectSettings::preflightLimit(),
			'direct_preflight_window'         => DirectSettings::preflightWindowSeconds(),
			'direct_max_parts'                => DirectSettings::maxParts(),
			'direct_max_part_bytes'           => DirectSettings::maxBytesPerPart(),
			'direct_max_total_bytes'          => DirectSettings::maxTotalBytes(),
			'direct_spool_domain_cap_bytes'   => DirectSettings::spoolDomainCapBytes(),
			'direct_spool_address_cap_bytes'  => DirectSettings::spoolAddressCapBytes(),
			'direct_session_ttl'              => DirectSettings::sessionTtlSeconds(),
		);
	}

	/**
	 * What the relay seals one mailbox's mail to: [public key, key kind,
	 * generation]. A mailbox that hands its mail to another here
	 * (InboundEmailAlias::handoff_end()) takes that mailbox's target, so its
	 * mail is sealed exactly as mail sent to that mailbox is, and the pull
	 * files it there (RelaySpoolConsumer::ingestOne()).
	 */
	private function recipientSealTarget($alias, $domain): array {
		$end = $alias->handoff_end();
		if ($end !== null) {
			$alias = $end;
			$domain = new InboundEmailDomain(intval($end->get('iea_ied_inbound_email_domain_id')), TRUE);
		}
		$client = $this->clientSealTarget($alias, $domain);
		if ($client !== null) {
			return array($client[0], 'client', $client[1]);
		}
		list($public_key, $key_kind) = $this->sealTargetForAlias($alias, $domain);
		return array($public_key, $key_kind, $this->keyGenerationFor($alias, $domain, $key_kind));
	}

	/**
	 * A Fortress mailbox's browser-held seal target: [public key, generation],
	 * or null when it takes the transport key instead.
	 *
	 * Only under the Seal at the relay add-on (specs/client_custody_mail.md
	 * § R9): with it off, a Fortress message is sealed on arrival here, so
	 * the server runs mail rules on it; with it on, this server never sees it
	 * and the device that opens it runs them (MailboxDeviceRules).
	 *
	 * The key is the owner's mail vault's SEALING key — the pending one while a
	 * rotation is under way, so mail arriving mid-rotation lands on the new
	 * generation the walk is moving rows to. Null when the relay runs a program
	 * that cannot write the browser's format (an older one would seal in the
	 * server format and label it client: mail nobody opens, B35), or when the
	 * mailbox has no single owner holding a mail vault; the transport key then
	 * carries the message and the pull seals it to the mail key.
	 */
	private function clientSealTarget($alias, $domain): ?array {
		if (!$alias->is_fortress() || !$domain->relay_seals_to_owner() || !RelayVersion::sealsForBrowsers($this->relay)) {
			return null;
		}
		$owner_id = InboundEmailMessage::singleOwnerUserId(intval($alias->key));
		if ($owner_id === null) {
			return null;
		}
		try {
			$vault = UserEncryptionVault::loadForUser($owner_id, InboundEmailMessage::SEAL_SCOPE_FORTRESS);
		} catch (\Throwable $e) {
			return null;
		}
		if ($vault === null || !$vault->key) {
			return null;
		}
		$public_key = $vault->sealingPublicKey();
		if ($public_key === '' || !$this->relayTakes($public_key)) {
			return null;
		}
		return array($public_key, max(1, $vault->sealingKeyGeneration()));
	}

	/**
	 * Will this relay accept $public_key as a seal target? Only a relay at 3.16
	 * or later (RelayVersion::sealsPostQuantum) takes an X-Wing key: an older
	 * one refuses the WHOLE fragment with it, and one rotated vault would freeze
	 * every mailbox's routing on the last accepted map. Until then that mailbox
	 * takes the transport key and the pull seals the message to the owner's
	 * key, as for a relay that cannot write the browser's format.
	 */
	private function relayTakes(string $public_key): bool {
		return RelayVersion::sealsPostQuantum($this->relay->provisionedVersion());
	}

	/**
	 * The (public_key, key_kind) an alias's mail is sealed to. Only a Private
	 * domain with the Seal at the relay add-on seals to the owner's vault key
	 * (key_kind=user → sealed-to-owner, pending-parse at unlock); every other
	 * domain — including a plain Private domain whose owner holds a vault — seals
	 * to the ambient transport key, which Joinery opens at pull and re-seals at
	 * ingest per its own level (specs/mailbox_security_levels.md § Level →
	 * mechanism-branch switch, point 2). A key_kind=user blob therefore exists
	 * only under the add-on, so the pending-parse path needs no check of its own.
	 */
	private function sealTargetForAlias($alias, $domain): array {
		// A Fortress mailbox never takes the owner's SERVER key: a relay blob
		// sealed to it would be parsed in the server window and stored as a
		// Private row. When clientSealTarget() has no browser-held key for it,
		// it takes the transport key, and the pull seals the message to the
		// mail key like any Fortress arrival.
		if ($alias->is_fortress()) {
			return array($this->transport_public_key, 'transport');
		}
		if ($domain->relay_seals_to_owner()) {
			$owner_id = InboundEmailMessage::singleOwnerUserId(intval($alias->key));
			if ($owner_id !== null) {
				$vault_pk = $this->vaultPublicKey($owner_id);
				if ($vault_pk !== null && $this->relayTakes($vault_pk)) {
					return array($vault_pk, 'user');
				}
			}
		}
		return array($this->transport_public_key, 'transport');
	}

	/**
	 * The key generation to report for one alias. A transport-key recipient has
	 * no vault generation of its own, so it reports 1 — the same value a
	 * never-rotated vault carries, which is also what a decoy reports, so the
	 * three are indistinguishable on the wire.
	 */
	private function keyGenerationFor($alias, $domain, string $key_kind): int {
		if ($key_kind !== 'user') {
			return 1;
		}
		$owner_id = InboundEmailMessage::singleOwnerUserId(intval($alias->key));
		if ($owner_id === null) {
			return 1;
		}
		try {
			$vault = UserEncryptionVault::loadForUser($owner_id);
		} catch (\Throwable $e) {
			return 1;
		}
		return ($vault !== null) ? max(1, intval($vault->get('uev_key_generation'))) : 1;
	}

	private function vaultPublicKey(int $owner_id): ?string {
		if (array_key_exists($owner_id, $this->vault_cache)) {
			return $this->vault_cache[$owner_id];
		}
		$vault = UserEncryptionVault::loadForUser($owner_id);
		$pk = $vault !== null ? (string)$vault->get('uev_public_key') : null;
		$this->vault_cache[$owner_id] = $pk;
		return $pk;
	}
}
