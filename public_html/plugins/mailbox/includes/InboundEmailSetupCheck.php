<?php
/**
 * InboundEmailSetupCheck - the single verification engine for the Inbound
 * Email plugin's guided setup.
 *
 * run() produces an ordered list of structured check results spanning the
 * host software, this server's mail-host identity, per-domain DNS, plugin
 * configuration, and an end-to-end test. The Setup tab, the Domains page and
 * InboundEmailHealth's provisioning checks all consume this — there is no
 * second copy of detection logic.
 *
 * Time-bounded: DNS goes through DnsResolver, host state through bounded
 * exec()/socket probes. A full run has three deliberate side effects: on a
 * fleet-relay deployment it asks the fleet service for claim state, re-verifies
 * pending claims and files a missing one (fleetState, fleetClaimFor); it asks
 * each mail provider's API for its DKIM and domain state; and it records the
 * relay cutover verdict as a setting. readOnly() builds an engine that does
 * none of them: those rows come back UNKNOWN, and notAsked() names what was
 * not asked. The mailbox_status agent word runs that engine.
 *
 * Each result is an associative array:
 *   id, scope, layer, label, severity, status, summary, detail, fix, recheckable
 * where fix is null or ['text'=>, 'command'=>?, 'dns_record'=>['type','name','value']?,
 * 'dns_records'=>[...same shape, several]?]. A record may carry 'priority',
 * 'weight' and 'port' as separate fields (SRV/MX) — the value is then the target.
 *
 * TOPOLOGY-AWARE (specs/mailbox_setup_topology_aware.md): every prescription
 * derives from the deployment's receive topology — colocated (the box is the
 * MX), self-hosted relay, or hosted fleet slot. A MailboxRelay row flips
 * prescriptions to relay targets, one not switched on yet included: the
 * checklist walks the user TO the relay end state, so mid-cutover guidance
 * already names the relay. A relay the owner disabled, to receive directly, is
 * not in front, and the checklist walks the mail back here. Topology is
 * deployment-level; security level is per-domain.
 *
 * @version 2.00 - SMTP2GO is among the providers an SPF record of a protected domain may not name
 * @version 1.99 - the sealed-at-rest row passes with the messages their owner keeps at an older level, and says how many; one
 *                that stayed at Private after a failed move is named as sealed there, not as unencrypted
 * @version 1.98 - the parent's DMARC record is DnsAuthChecker::parentDmarc()'s, found under .me.uk and its like too (B605)
 * @version 1.97 - every address check compares addresses, IPv4 and IPv6 alike, and an IPv6 address is prescribed as one
 *                (addressesOf(), addressFix(), spfTerm()); an IPv6-only server is asked whether a relay's name points at it (B552);
 *                the sealed-at-rest row says what a pass does with an original copy that may be cut short (B545), and what a
 *                message on its way to Fortress waits for (B560)
 * @version 1.96 - a forwarding SPF record naming only the relay is no warning where the service sends with its own return
 *                address and no SMTP retry is set up: no mail leaves with that name (B616)
 * @version 1.95 - and those with an attachment a pass could not seal (B585)
 * @version 1.94 - a gone relay's old name that points at this server's IPv6 address is mail that comes here too (B528)
 * @version 1.93 - and the messages a raise to Fortress could not move, which wait for no sealing pass (B519)
 * @version 1.92 - the sealed-at-rest row names the sealed messages whose original copy a pass left in place, and why (B499)
 * @version 1.91 - local mail that came back after an uninstall: both rows name the buttons the Relay section has for it
 * @version 1.90 - the cutover verdict of a deleted relay follows the DNS (goneRelayMxHostname(), mailStillGoesToGoneRelay()),
 *                and none is recorded from a lookup that did not answer; the sealed-at-rest row counts trashed messages;
 *                a closed port 25 with no relay enabled fails instead of naming the relay as the way in
 * @version 1.89 - a relay disabled to receive directly is not in front (topology()): the checks and the DNS plan
 *                name this server, and one row says when every domain's mail still goes to that relay
 * @version 1.88 - the sealed-at-rest row says when send attempts recorded before the raise are still unsealed
 * @version 1.87 - the sealed-at-rest row counts what the seal pass still owes (mailbox_protection_unsealed_sql())
 * @version 1.86 - behind a relay the forwarding subdomain's SPF names the service that sends, never the relay, which sends
 *                nothing; no record is asked for where the service uses its own return address (forwardingSpfPlan())
 * @version 1.85 - a new relay is not judged before its first mail or its first look for security fixes: only mail that
 *                came through a relay counts towards its verdicts row, and the fixes row reads when it was built
 * @version 1.84 - the send-protection row also shows when protection is off and leftover strict records reject the domain's own
 *                mail (ownMailRejected), and only when no ordinary signature works; foreignDkimSigner() reads the service's own records
 * @version 1.83 - whether Postfix and rspamd run is asked of systemd where it runs the machine, and by process name only in a container
 * @version 1.82 - the PTR-differs fix says first that reverse DNS is set at the server's host, not the DNS provider, and names Linode's screen when the PTR is Linode's default
 * @version 1.81 - domain.own_mail: whether the machine's own mail to root (scheduled jobs, system notices) has anywhere to go
 * @version 1.80 - the Deliverability reports row shows whenever reports have arrived, even when the DMARC lookup fails
 * @version 1.79 - the relay's security fixes row (relaySecurityFixesResult): its hourly check, critical fixes waiting,
 *                 and a newer early-fix list it refused (specs/security_fixes_on_relay_and_dns.md RQ1)
 * @version 1.78 - the SRS row shows only when something forwards mail (or SRS is on), and names what forwards
 * @version 1.77 - the hostname and verification rows' fix is Run mail setup again (a root request) where the
 *                 root actor runs, instead of a root command (B11)
 * @version 1.76 - a subdomain with no DMARC record of its own plans one from its parent domain's, and keeps a strict shape the parent asks for
 * @version 1.75 - a read-only check says it did not ask the provider for DKIM records, not that its API failed
 * @version 1.74 - the Finish send protection link is InboundEmailDomain::send_protection_setup_url()
 * @version 1.73 - two SPF records at a name fail its SPF row (apex, forwarding subdomain, machine identity):
 *   receivers treat them as an error
 * @version 1.72 - a read-only check lists the Sending domain verified row as not asked
 * @version 1.71 -a refusing provider's sending domain must also be verified there: a row says so, with Ask it to re-check
 * @version 1.70 - the DKIM row offers Make a signing key where joinery-dkim-add is installed
 * @version 1.69 - a provider that refuses unregistered sender domains makes the domain's provider DKIM row a
 *   required failure (its mail does not leave), with the Register button when the provider can register
 * @version 1.68 - behind a relay the on-disk key's record is prescribed and checked: the app signs with it
 * @version 1.67 - domain.test_message: a Send test message button on every enabled hosted domain (MailTestProbe)
 * @version 1.66 - readOnly(): an engine that calls no fleet service or provider API and writes nothing
 * @version 1.65 - strictStagePlan() and protectPressPlan() for the one-press ceremony
 * @version 1.64 - a planned DMARC record keeps the owner's own settings, changing only what its stage is about
 * @version 1.63 - every hosted domain is read from its own nameservers, so checks see a publish at once
 * @version 1.62 - the send-protection fix links straight to the task (the owner question or the ceremony)
 * @version 1.61 - the Sending route row is INFO while nothing forwards: only forwarded mail takes it
 * @version 1.60 - relay and send-protection fixes name the Server tab and the Sending identity box;
 *                 a missing relay MX hostname says where it is recorded
 * @version 1.59 - a box with its own Postfix says whether its mail leaves over IPv4 (host.outbound_ipv4)
 * @version 1.58 - a site container has no mail server (specs/multi_tenant_docker_hosts.md WP9): one
 *   whose mail arrives by SMTP and has no relay is 'relay_needed' (no MX, no box records); its host
 *   layer is one row (host.mail_server); a container's SPF is its providers' and never the box's, and
 *   its relay hides nothing (originHidden)
 * @version 1.57 - behind a relay, the relay's own Spamhaus answer is a row (host.relay_spamhaus)
 * @version 1.56 - rspamd is the one program that checks and signs mail: the host.checker row
 *   reports it, and inbound verification is judged from rspamd and Postfix's
 *   milter list; an ordinary signing key lives where MailboxDkimSigner::localKeyFile() says
 * @version 1.55 - a server that takes its own mail says whether Spamhaus answers it (host.spamhaus)
 * @version 1.54 - relayScannerResult reports a relay not delivering verdicts on its own (no ingest re-scan covers it)
 * @version 1.53 - run() tags every per-domain row with the domain it ran for (for_domain)
 * @version 1.52 - a Fortress mailbox with a device AI recipe shows an INFO row (address.device_ai)
 * @version 1.51 - a Fortress mailbox shows its mail-vault step (address.mail_vault); the
 *   sealed-backlog row asks for the vault of the mailbox's seal scope
 * @version 1.50 - the signing-stage records are prescribed only while the
 *   sending lock is asked for or on
 * @version 1.49 - the send-protection row follows the sending-lock add-on (asked
 *   for or on), not a level
 * @version 1.48 - the "Deliverability reports" row sits beside the DMARC row
 *   (specs/deliverability_report_ingest.md § Surfaces): reports actually
 *   arriving are the only proof the published rua address is right
 * @version 1.47 - sendingDnsPlan() carries the Joinery Direct pair too (self-
 *                 gating), so the wizard's one credential pass publishes them
 * @version 1.46 - sendingDnsPlan(): the outbound-only record slice (SPF, DKIM,
 *                 DMARC — no MX) for the setup wizard's sending step, sharing
 *                 sendingRecords() with dnsPlan() so the two surfaces cannot
 *                 prescribe different SPF values for one domain
 * @version 1.45 - checkDomain() answers nothing for an IMAP-source domain: no
 *   DNS grading, no Direct identity mint, no machine-sender card for a domain
 *   this deployment merely mirrors (specs/imap_source_domain_boundaries.md)
 * @version 1.44 - the sealing-holders row: a protected mailbox nothing can seal
 *                 to is failing loudly on the Setup tab, inside the senders'
 *                 retry window
 * @version 1.43 - the sealed-backlog and sealed-leftover rows ask each MAILBOX's
 *   posture, so a pulled-in Private mailbox on a Standard domain is neither
 *   missed nor nagged about
 * @version 1.42 - the Direct PASS row names Cloudflare's _dc-srv SRV-target rewrite when the zone shows it, so the odd-looking record reads as normal
 * @version 1.41 - colocated SRV targets the WEB host (the endpoint is a web route and the cert covers the web host, not the mail hostname); the card probes the published endpoint over verified HTTPS, so a wrong target reads as broken instead of PASS
 * @version 1.40 - a Joinery Direct check row per domain: OPTIONAL, absent is INFO (never needs-attention), fresh lookup so the tab shows the truth right after publishing
 * @version 1.39 - the Joinery Direct capability record joins the plan
 * @version 1.38 - the automated mail identity (machine sender) card family
 *                 (specs/mailbox_machine_sender_card.md): derived on/off, the
 *                 incident red state, readiness rows for the ceremony, machine
 *                 records in dnsPlan(), the protect ceremony's system-mail
 *                 readiness row, and the Advanced homeless-blocker row
 * @version 1.37 - the nullable model parameter is declared nullable, so PHP 8.5
 *                 stops deprecating it
 * @version 1.36 - the protected plan carries the foreign signing key as a record
 *                 that must be absent, so the publish box removes it instead of
 *                 reporting nothing to change beside a check that says otherwise
 * @version 1.35 - the no-provider-authorized row measures the signing capability
 *                 itself: a published provider DKIM key passes DMARC under a
 *                 protected domain's -all SPF, so the include was the wrong half
 * @version 1.34 - signingReadinessPlan(): the records that let the sealed key
 *                 start signing, so the ceremony publishes what it verifies and
 *                 never offers the rejection instruction before anything signs
 * @version 1.33 - the protected shape follows the enforcement flag, not the
 *                 security level (specs/mailbox_relay_surface_simplification.md)
 */

require_once(PathHelper::getIncludePath('includes/DnsResolver.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundProviderRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));

class InboundEmailSetupCheck {

	// status values
	const PASS = 'pass';
	const FAIL = 'fail';
	const WARN = 'warn';
	const UNKNOWN = 'unknown';
	// INFO is a neutral status: "we legitimately can't tell yet" — rendered
	// without the pass/warn/fail traffic-light alarm. Introduced for the
	// inbound-verification capability check (configured but not yet confirmed).
	const INFO = 'info';
	// OPTIONAL is a capability nobody has turned on: correct as it stands, and
	// nothing to do unless the operator wants it. Grey, so it never reads as an
	// unfinished task the way a warning does. The relay's Setup cards use it.
	const OPTIONAL = 'optional';

	// severity values
	const REQUIRED = 'required';
	const RECOMMENDED = 'recommended';

	/** Label for the relay scanner row, shared with the Relay section's button copy. */
	const RELAY_SCANNER_LABEL = 'Relay spam scanning';

	/**
	 * Does this domain get the protected (inverted) DNS shape?
	 *
	 * THE ENFORCEMENT FLAG IS THE BRANCHING KEY, NOT THE SECURITY LEVEL
	 * (specs/mailbox_relay_surface_simplification.md). The protected shape tells
	 * the world to reject anything the sealed key did not sign — but
	 * MailboxDkimSigner only signs with that key once ied_is_protected_identity
	 * is set. Prescribing the shape when the sending lock is merely asked for
	 * would hand the domain a DNS record set that rejects its own outgoing mail
	 * before anything signs with that key.
	 *
	 * So the inverted SPF, the strict DMARC, the sealed-key DKIM record and the
	 * forwarding subdomain are prescribed together with enforcement or not at
	 * all. The ceremony's own pre-flight (protectedDomainChecks()) renders the
	 * shape ahead of the flag; that is the one place it belongs before opt-in.
	 */
	private function protectedShapeApplies($model) {
		// Truthy, not !== null: GetByDomain() returns FALSE for an unregistered
		// domain, so a null-only guard would call a method on a boolean.
		return ($model ? (bool)$model->is_protected_identity() : false);
	}

	/** How long mail may sit waiting to seal before it stops being routine.
	 *  Nothing drains the backlog on a timer, so past this someone has simply
	 *  not run the pass and the domain is holding plaintext it should not. */
	const SEALING_BACKLOG_STALE_SECONDS = 86400;   // 24 hours

	private $settings;
	private $publicIp = '';
	private $publicIpIsPrivate = false;
	/** @var string|null This server's public IPv6 address, '' when it has none; null until asked (publicIpv6()). */
	private $publicIpv6 = null;
	private $mailHostname = '';
	private $relay_info = null;
	private $router = null;
	private $spf_mechanisms = array();
	private $dkim_statuses = array();
	/** @var bool|null Whether the app signs ordinary mail with the on-disk key (signsStandardInApp()). */
	private $signs_standard_in_app = null;
	private $topology = null;
	private $fleet_state = null;
	private $read_only = false;
	private $not_asked = array();

	function __construct() {
		$this->settings = Globalvars::get_instance();
		self::preferAuthoritativeForHostedDomains();
		$this->mailHostname = strtolower(trim((string)$this->settings->get_setting('mailbox_mail_hostname')));
		list($this->publicIp, $this->publicIpIsPrivate) = $this->detectPublicIp();
	}

	/**
	 * Every domain this deployment hosts is read from its own nameservers, once
	 * per request: a check right after a publish must see the publish, not this
	 * box's cached answer from before it (specs/send_protection_one_press.md
	 * WP0). An IMAP-source anchor (gmail.com) is someone else's zone.
	 */
	private static function preferAuthoritativeForHostedDomains(): void {
		static $registered = false;
		if ($registered) {
			return;
		}
		$registered = true;
		try {
			foreach (new MultiInboundEmailDomain(array('deleted' => false)) as $hosted) {
				if (!$hosted->get('ied_is_imap_source')) {
					DnsResolver::preferAuthoritative((string)$hosted->get('ied_domain'));
				}
			}
		} catch (\Throwable $e) {
			error_log('InboundEmailSetupCheck: could not list hosted domains for authoritative DNS: ' . $e->getMessage());
		}
	}

	/**
	 * An engine that changes nothing and calls nothing outside this box but
	 * DNS: no fleet claim state, verification or filing, no provider API, no
	 * cutover setting written. Rows that needed those come back UNKNOWN.
	 */
	public static function readOnly(): self {
		$engine = new self();
		$engine->read_only = true;
		return $engine;
	}

	/** What a read-only run did not ask, by kind ('fleet', 'provider_api'), each once. */
	public function notAsked(): array {
		return array_values(array_unique($this->not_asked));
	}

	/** The public IP the engine is verifying against (may be ''). */
	public function getPublicIp() { return $this->publicIp; }

	/** Whether the detected public IP is actually an RFC1918/reserved address. */
	public function publicIpIsPrivate() { return $this->publicIpIsPrivate; }

	/** The canonical mail-server hostname in use (configured setting, may be ''). */
	public function getMailHostname() { return $this->mailHostname; }

	/**
	 * The deployment's receive topology, resolved once per run from the
	 * MailboxRelay row — no new state. A relay row created disabled during
	 * cutover already switches every prescription to relay targets. Colocated
	 * guidance comes back when the relay is deleted or released, and when its
	 * owner disables it to receive directly: Disable stores receive mode
	 * 'direct' beside the flag (relay_admin.php), which a relay not switched on
	 * yet never has. The disabled relay's row and names stay in the answer, for
	 * the one question still asked about it: whether mail still goes there
	 * (relayCutoverState).
	 *
	 * A site container has no mail server of its own (receive_mode.php,
	 * mailbox_site_has_mail_server). When its mail arrives by SMTP and no relay
	 * row exists it is 'relay_needed': fronted, since a relay is the only way
	 * that mail can arrive, but with nothing yet to point the MX at. A webhook
	 * provider's container stays 'colocated' for routing, as on bare metal, and
	 * boxIsMailServer() keeps the box out of its records.
	 *
	 * @return array{mode:string,relay:?MailboxRelay,mx_hostname:string,public_ip:string,enabled:bool}
	 *         mode is 'colocated' | 'self_hosted' | 'fleet' | 'relay_needed'.
	 */
	public function topology(): array {
		if ($this->topology !== null) {
			return $this->topology;
		}
		$this->topology = array('mode' => 'colocated', 'relay' => null,
			'mx_hostname' => '', 'public_ip' => '', 'enabled' => false);
		try {
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
			$multi = new MultiMailboxRelay(array('deleted' => false));
			$multi->load();
			foreach ($multi as $relay) {
				$enabled = (bool)$relay->get('mrl_is_enabled');
				require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
				$set_aside = !$enabled && mailbox_receive_mode() === 'direct';
				$this->topology = array(
					'mode'        => $set_aside ? 'colocated'
						: (((bool)$relay->get('mrl_is_hosted')) ? 'fleet' : 'self_hosted'),
					'relay'       => $relay,
					'mx_hostname' => strtolower(trim((string)$relay->get('mrl_mx_hostname'))),
					'public_ip'   => trim((string)$relay->get('mrl_public_ip')),
					'enabled'     => $enabled,
				);
				break; // at most one relay per deployment
			}
		} catch (\Throwable $e) {
			// Relay table absent (before update_database) — colocated.
		}
		if ($this->topology['mode'] === 'colocated') {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
			if (mailbox_needs_relay()) {
				$this->topology['mode'] = 'relay_needed';
			}
		}
		return $this->topology;
	}

	/** A site container whose mail arrives by SMTP, with no relay yet: no such mail can reach it. */
	private function relayNeeded(): bool {
		return $this->topology()['mode'] === 'relay_needed';
	}

	/** Whether this site has a mail server of its own (a site container has none). */
	private function hasMailServer(): bool {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
		return mailbox_site_has_mail_server();
	}

	/**
	 * Whether this box is itself the mail server the world talks to: it takes
	 * the domain's mail and its address belongs in SPF. Never a site container.
	 */
	private function boxIsMailServer(): bool {
		return !$this->fronted() && $this->hasMailServer();
	}

	/**
	 * Whether a relay is hiding this box's address. A site container's relay
	 * hides nothing: the box's address is shared with its neighbours and
	 * published in their DNS, so for a container the relay is only how mail
	 * arrives.
	 */
	private function originHidden(): bool {
		return $this->fronted() && $this->hasMailServer();
	}

	/** Whether a relay or fleet slot fronts this deployment. */
	private function fronted(): bool {
		return $this->topology()['mode'] !== 'colocated';
	}

	/**
	 * One conversation with the fleet service per check run (live, never
	 * cached across runs): slot state plus this deployment's ownership
	 * proofs, keyed by domain. The buttonless ownership contract
	 * (specs/mailbox_setup_topology_aware.md Decision 4) is served here:
	 * a registered domain with no challenge gets one filed (idempotent),
	 * and every pending challenge is re-verified — an idempotent
	 * operator-side DNS lookup — so publishing the record is all the user
	 * ever does. On API failure 'ok' is false and 'error' carries the
	 * user-facing message; the caller renders one UNKNOWN row and the rest
	 * of the page is unaffected.
	 *
	 * @return array{ok:bool,error:string,enrolled:bool,claims:array<string,array>}
	 */
	private function fleetState(): array {
		if ($this->fleet_state !== null) {
			return $this->fleet_state;
		}
		$state = array('ok' => false, 'error' => '', 'enrolled' => false, 'claims' => array());
		if ($this->read_only) {
			$this->not_asked[] = 'fleet';
			$state['error'] = 'Not asked: a read-only check does not call the fleet service.';
			$this->fleet_state = $state;
			return $state;
		}
		try {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/FleetClient.php'));
			$client = new FleetClient();
			// status() folds fresh slot coordinates into the relay row —
			// server-side reconciliation, deliberate on a GET view.
			$status = SystemBase::server_initiated_write(function () use ($client) {
				return $client->status();
			});
			$state['ok'] = true;
			$state['enrolled'] = !empty($status['enrolled']);
			foreach ((array)($status['claims'] ?? array()) as $claim) {
				$domain = strtolower(trim((string)($claim['domain'] ?? '')));
				if ($domain !== '') {
					$state['claims'][$domain] = $claim;
				}
			}
			// Re-run verification for every pending challenge; a claim the
			// operator has since verified flips to proven on this same pass.
			foreach ($state['claims'] as $domain => $claim) {
				if ((string)($claim['status'] ?? '') !== 'pending') {
					continue;
				}
				try {
					$verdict = $client->verifyDomain(intval($claim['claim_id'] ?? 0));
					if (!empty($verdict['verified'])) {
						$state['claims'][$domain]['status'] = 'verified';
					}
				} catch (\Throwable $e) {
					// Verification refusals (e.g. claimed elsewhere meanwhile)
					// surface on the row via the still-pending claim.
					error_log('InboundEmailSetupCheck: fleet verify for ' . $domain . ' failed: ' . $e->getMessage());
				}
			}
		} catch (\Throwable $e) {
			$state['error'] = $e->getMessage();
		}
		$this->fleet_state = $state;
		return $state;
	}

	/**
	 * The fleet's ownership proof for one domain, filing the challenge if none
	 * exists yet (idempotent — registration/enrollment normally files it, this
	 * self-heals the gap so the row always carries a publishable record).
	 */
	private function fleetClaimFor(string $domain): ?array {
		$state = $this->fleetState();
		if (!$state['ok']) {
			return null;
		}
		if (isset($state['claims'][$domain])) {
			return $state['claims'][$domain];
		}
		try {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/FleetClient.php'));
			$claim = (new FleetClient())->claimDomain($domain);
			$this->fleet_state['claims'][$domain] = $claim;
			return $claim;
		} catch (\Throwable $e) {
			error_log('InboundEmailSetupCheck: fleet challenge filing for ' . $domain . ' failed: ' . $e->getMessage());
			return array('status' => 'error', 'error' => $e->getMessage());
		}
	}

	/**
	 * Run the full check suite.
	 *
	 * @param string|null $domain  Focus a single domain (the wizard). Null = every registered domain.
	 * @param string|null $address Focus a single address for the alias/e2e checks.
	 * @return array[] Ordered list of result rows.
	 */
	public function run($domain = null, $address = null) {
		$results = array();

		// Provider-supplied checks: Host / Mail-host / per-domain DNS.
		// PostfixProvider returns the same Host + Mail-host + per-domain layers
		// that used to live here; MailgunProvider returns its own catalogue.
		$provider = InboundProviderRegistry::active();

		// Every per-domain row is tagged with the domain it was run for, so a
		// reader listing several domains can group them. The row's own scope is
		// not enough: the machine-sender rows are scoped to mail.<domain>.
		$domain = $domain ? strtolower(trim($domain)) : null;
		if ($domain) {
			foreach ($provider::getSetupChecks($domain) as $r) {
				if ($r['layer'] !== 'host' && $r['layer'] !== 'mailhost') {
					$r['for_domain'] = $domain;
				}
				$results[] = $r;
			}
		} else {
			// Provider-wide checks (host/mailhost) — pass once with null domain.
			foreach ($provider::getSetupChecks(null) as $r) { $results[] = $r; }
			$multi = new MultiInboundEmailDomain(array('deleted' => false), array('ied_domain' => 'ASC'));
			$multi->load();
			foreach ($multi as $d) {
				foreach ($provider::getSetupChecks($d->get('ied_domain')) as $r) {
					// Drop duplicate host/mailhost layers when iterating multiple domains.
					if ($r['layer'] === 'host' || $r['layer'] === 'mailhost') {
						continue;
					}
					$r['for_domain'] = strtolower($d->get('ied_domain'));
					$results[] = $r;
				}
			}
		}

		foreach ($this->checkPlugin() as $r) { $results[] = $r; }

		// Inbound-verification capability: provider-agnostic, so it runs for
		// every provider (not delegated to the provider's host layer).
		$results[] = $this->checkInboundVerification();

		// Relay content scanning — the one capability no amount of stored mail can
		// confirm. Nothing to report on a colocated deployment.
		$scanner = $this->checkRelayScannerHealth();
		if ($scanner !== null) {
			$results[] = $scanner;
		}
		// Behind a relay, the relay is the one asking Spamhaus.
		$relay_spamhaus = $this->checkRelaySpamhaus();
		if ($relay_spamhaus !== null) {
			$results[] = $relay_spamhaus;
		}
		// The relay's own security fixes: its hourly check and our early fixes.
		$relay_fixes = $this->checkRelaySecurityFixes();
		if ($relay_fixes !== null) {
			$results[] = $relay_fixes;
		}

		if ($address) {
			foreach ($this->checkAddress($address) as $r) { $results[] = $r; }
		}

		return $results;
	}

	/**
	 * Run only the per-domain DNS checks — for the InboundEmailHealth
	 * provisioner, which must not pay for the host/relay checks.
	 *
	 * @param string|null $domain One domain, or null for every enabled domain.
	 * @return array[]
	 */
	public function runDomainChecks($domain = null) {
		if ($domain) {
			return $this->checkDomain(strtolower(trim($domain)), true);
		}
		$results = array();
		$multi = new MultiInboundEmailDomain(array('deleted' => false, 'enabled' => true), array('ied_domain' => 'ASC'));
		$multi->load();
		foreach ($multi as $d) {
			foreach ($this->checkDomain($d->get('ied_domain'), false) as $r) { $results[] = $r; }
		}
		return $results;
	}

	// Public access to the legacy host/mailhost layers so the PostfixProvider's
	// getSetupChecks() can delegate without resorting to reflection at runtime.
	// These remain provider-specific implementations of the layer; the active
	// provider chooses whether to expose them.
	public function checkHostLayer() {
		return $this->checkHost();
	}
	public function checkMailHostLayer() {
		return $this->checkMailHost();
	}

	/**
	 * Every DNS record this deployment wants for one domain, as a plan the core
	 * DNS reconciler can publish (specs/dns_record_management.md).
	 *
	 * The prescriptions are not restated here — they are harvested from the very
	 * checks the Setup tab renders, so the plan and the copy-paste instructions
	 * can never disagree, and every topology and security-level branch above
	 * (relay vs colocated, protected vs ambient, fleet ownership proofs) reaches
	 * the plan for free.
	 *
	 * Only records inside the domain's own zone are included: a fleet relay's
	 * A record lives in the operator's zone, not the tenant's, and a plan that
	 * reached across zones would ask a credential to write somewhere it has no
	 * business.
	 *
	 * $force_protected asks for the protected shape on a domain that has not
	 * turned send protection on yet. NOTHING SHOULD PUBLISH THAT SHAPE BEFORE
	 * THE SEALED KEY IS SIGNING — it tells the world to reject mail no key is
	 * signing yet. The ceremony's own publish step wants signingReadinessPlan()
	 * instead; this flag exists for surfaces that need to SHOW the finished shape
	 * (what it will become), not to write it.
	 */
	/**
	 * The outbound-only slice of the mail DNS shape for a domain: SPF, DKIM
	 * (local key or the provider's own issued records), the DMARC reporting
	 * policy, and the Joinery Direct pair (SRV + signing key — self-gating,
	 * published only when Direct is on and something signs for the domain).
	 * No MX, no A — nothing that would move where the domain's mail ARRIVES.
	 * This is the slice for a domain that has only sending consent: the setup
	 * wizard's Email step publishes the full dnsPlan() for a domain that
	 * receives here, and falls back to this one when it cannot (no enabled
	 * receiving row, or an IMAP source whose mail arrives by pull).
	 *
	 * A domain under the protected identity shape gets an empty plan: its
	 * records are prescribed by the protect ceremony, and the unprotected
	 * SPF/DKIM rows below would contradict them.
	 */
	public function sendingDnsPlan($domain) {
		require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));
		$domain = strtolower(trim((string)$domain));
		$plan = new DnsRecordPlan($domain, 'mailbox');
		if ($domain === '') {
			return $plan;
		}
		$model = InboundEmailDomain::GetByDomain($domain);
		if ($this->protectedShapeApplies($model)) {
			return $plan;
		}
		$this->sendingRecords($plan, $domain);
		$fronted = $this->fronted();
		$mx_target = $fronted ? (string)($this->topology()['mx_hostname'] ?? '') : $this->mailHostname;
		$this->directRecords($plan, $domain, $fronted, $mx_target);
		return $plan;
	}

	/**
	 * The unprotected sending rows, shared by dnsPlan() and sendingDnsPlan()
	 * so the wizard and the Setup tab can never prescribe two different SPF
	 * values for one domain.
	 */
	private function sendingRecords(DnsRecordPlan $plan, string $domain): void {
		$spf = $this->spfPlan($domain);
		if ($spf['prescribe'] === 'record') {
			$this->planAdd($plan, 'TXT', $domain, $spf['value'], null,
				'SPF — authorizes ' . $spf['label'] . ' to send for ' . $domain . '.');
		}

		$dkim = $this->dkimPlan();
		if (!empty($dkim['local'])) {
			$local = $this->readDkimKey(self::localSigningKeyPath($domain));
			if ($local !== '') {
				$this->planAdd($plan, 'TXT', 'mail._domainkey.' . $domain, $local, null,
					'DKIM — matches the signing key on this server.');
			}
		}
		if (!empty($dkim['provider']) && $dkim['class'] !== null) {
			$status = $this->providerDkimStatus($dkim['class'], $domain);
			foreach ((array)($status['records'] ?? array()) as $record) {
				$this->planAdd($plan, (string)($record['type'] ?? 'TXT'),
					(string)($record['name'] ?? ''), (string)($record['value'] ?? ''), null,
					$this->recordPurpose($record) . ' — required by ' . $dkim['label'] . '.');
			}
		}

		$this->planAdd($plan, 'TXT', '_dmarc.' . $domain, $this->dmarcPlanValue($domain, false), null,
			'DMARC — reporting policy, recommended once SPF and DKIM pass.');
	}

	public function dnsPlan($domain, bool $force_protected = false, bool $machine_stage = false) {
		require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));
		$domain = strtolower(trim((string)$domain));
		$plan = new DnsRecordPlan($domain, 'mailbox');
		if ($domain === '') {
			return $plan;
		}

		$model = InboundEmailDomain::GetByDomain($domain);
		$fronted = $this->fronted();
		$topology = $this->topology();

		// MX — the relay when one fronts the deployment, this server otherwise.
		$mx_target = $fronted ? $topology['mx_hostname'] : $this->mailHostname;
		$this->planAdd($plan, 'MX', $domain, $mx_target, 10,
			$fronted ? 'Routes inbound mail for ' . $domain . ' to the relay.'
			         : 'Routes inbound mail for ' . $domain . ' to this server.');

		// The mail host's own address record, but only when that host lives
		// inside this domain's zone — a relay's A record belongs to whoever runs
		// the relay, and a plan that reached across zones would ask a credential
		// to write somewhere it has no business.
		if ($this->boxIsMailServer() && $this->mailHostname !== '' && $this->inZone($this->mailHostname, $domain)) {
			$this->planAdd($plan, $this->addressType($this->publicIp), $this->mailHostname, $this->publicIp, null,
				'Points the mail hostname at this server.');
		}

		$protected = ($force_protected && $model) || $this->protectedShapeApplies($model);

		if ($protected) {
			// The protected shape is INVERTED: SPF must not authorize the box,
			// DMARC must be strict, DKIM comes from the in-app sealed key, and
			// forwarding moves to its own subdomain.
			//
			// THESE TWO ARE THE REJECTION INSTRUCTION, and they are the reason
			// this shape is prescribed only once the sealed key is actually
			// signing (protectedShapeApplies()). Published while it is not, they
			// reject the domain's own mail. Everything else in this branch is
			// safe at any time, so it lives in signingStageRecords() and the
			// ceremony publishes it first.
			$this->strictStageRecords($plan, $domain);

			$this->signingStageRecords($plan, $domain, $model, $fronted, $topology, $mx_target);

			// A DKIM key that is not ours is a live send capability, not a leftover:
			// under this shape SPF authorizes nobody and DMARC passes on alignment
			// alone, so whoever holds that key can be this domain. Naming it here
			// puts it in the same diff as everything else — a page that publishes
			// three records, reports nothing left to change, and leaves a second
			// signing key in place has told the operator the domain is protected
			// when it is not.
			$signer = $this->foreignDkimSigner($domain, $model);
			if ($signer !== null) {
				$this->planRemove($plan, $signer['type'], $signer['name'],
					'A signing key that is not yours' . ($signer['label'] !== ''
						? ' (' . $signer['label'] . ')' : '')
					. ' — it can send as ' . $domain . ' and pass DMARC.');
			}
		} else {
			$this->sendingRecords($plan, $domain);
		}

		// Joinery Direct's capability record (docs/joinery_direct.md § Discovery).
		// It is added LAST in spirit as well as in code: publishing it is what
		// tells other instances this domain speaks Direct, so it goes out only
		// once the channel is actually on and a signing identity exists. A
		// tenant whose relay or deployment is not ready simply publishes nothing
		// and keeps receiving over SMTP exactly as before.
		$this->directRecords($plan, $domain, $fronted, $mx_target);

		// A hosted fleet slot accepts no mail for a domain until its owner proves
		// control, so the ownership challenge is part of the record set.
		if ($topology['mode'] === 'fleet') {
			$claim = $this->fleetClaimFor($domain);
			if (is_array($claim) && !empty($claim['txt_host']) && !empty($claim['txt_value'])) {
				$this->planAdd($plan, 'TXT', (string)$claim['txt_host'], (string)$claim['txt_value'], null,
					'Proves you own ' . $domain . ' to the hosted relay.');
			}
		}

		// Machine sender records (specs/mailbox_machine_sender_card.md): the
		// machine subdomain's SPF and provider DKIM live in this parent zone,
		// so they join the same plan — computed from desired state, never
		// harvested from failing check rows. Added when the machine sender is
		// ON for this domain, or while its ceremony is open ($machine_stage);
		// never otherwise, so an untouched domain pays no provider API call.
		$machine = $this->machineSenderDomainFor($domain);
		if ($machine === '' && $machine_stage) {
			$machine = 'mail.' . $domain;
		}
		if ($machine !== '') {
			$m_class = $this->activeProviderClass();
			$m_label = ($m_class !== null) ? $m_class::getLabel() : 'the outbound provider';
			$m_mech = $this->providerMechanism($m_class, $machine);
			if ($m_mech !== '') {
				$this->planAdd($plan, 'TXT', $machine, 'v=spf1 ' . $m_mech . ' -all', null,
					'SPF for the machine sending identity — strict, so only ' . $m_label . ' may send as it.');
			}
			if ($m_class !== null && in_array('DkimRecordSource', class_implements($m_class) ?: array(), true)) {
				$m_status = $this->providerDkimStatus($m_class, $machine);
				if ($m_status['status'] === 'ok') {
					foreach ((array)($m_status['records'] ?? array()) as $record) {
						$this->planAdd($plan, (string)($record['type'] ?? 'TXT'),
							(string)($record['name'] ?? ''), (string)($record['value'] ?? ''), null,
							$this->recordPurpose($record) . ' for the machine sending identity — issued by '
								. $m_label . '.');
					}
				}
			}
		}

		return $plan;
	}

	/**
	 * The records that let the sealed key START SIGNING — and nothing else.
	 *
	 * THE PLAN THAT MATCHES THE GATE. signingReadinessChecks() verifies exactly
	 * three things before the switch is allowed, so the ceremony's publish step
	 * offers exactly those three: the sealed key's own DKIM record, and the
	 * forwarding subdomain's SPF and MX so bounces have somewhere to land.
	 *
	 * NONE OF THEM ASKS ANYONE TO REJECT ANYTHING, which is what makes them safe
	 * to publish while nothing is signing yet. The strict SPF and DMARC — the
	 * rejection instruction — are deliberately absent: published here they would
	 * reject the domain's own mail for as long as DNS propagation takes, which
	 * is the outage this ordering exists to prevent
	 * (specs/mailbox_fortress_send_protection_completion.md § The ordering
	 * defect). They come from dnsPlan() afterwards, once the flag is on and the
	 * signature they demand is already on every message.
	 *
	 * @return DnsRecordPlan
	 */
	public function signingReadinessPlan($domain) {
		require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));
		$domain = strtolower(trim((string)$domain));
		$plan = new DnsRecordPlan($domain, 'mailbox');
		if ($domain === '') {
			return $plan;
		}
		$model = InboundEmailDomain::GetByDomain($domain);
		if (!$model) {
			return $plan;
		}
		$fronted   = $this->fronted();
		$topology  = $this->topology();
		$mx_target = $fronted ? $topology['mx_hostname'] : $this->mailHostname;
		$this->signingStageRecords($plan, $domain, $model, $fronted, $topology, $mx_target);
		return $plan;
	}

	/**
	 * The records that make other servers reject forgeries — and nothing else.
	 *
	 * The mirror of signingReadinessPlan(): the apex SPF and _dmarc that the
	 * one-press ceremony publishes once the sealed key is signing. The whole
	 * protected dnsPlan() also carries MX, the mail host, Direct, the fleet proof
	 * and the removal of a foreign key; one consent to the press must not reach
	 * any of those.
	 */
	public function strictStagePlan($domain): DnsRecordPlan {
		require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));
		$domain = strtolower(trim((string)$domain));
		$plan = new DnsRecordPlan($domain, 'mailbox');
		if ($domain !== '' && InboundEmailDomain::GetByDomain($domain)) {
			$this->strictStageRecords($plan, $domain);
		}
		return $plan;
	}

	/**
	 * Everything the one-press ceremony writes: the signing stage, then the
	 * strict stage. What its confirmation shows; the press applies the two in
	 * order, never together.
	 */
	public function protectPressPlan($domain): DnsRecordPlan {
		return $this->signingReadinessPlan($domain)->merge($this->strictStagePlan($domain));
	}

	/**
	 * THE REJECTION INSTRUCTION. Shared by dnsPlan()'s protected branch and
	 * strictStagePlan(), so the press and the finished shape cannot drift.
	 */
	private function strictStageRecords(DnsRecordPlan $plan, string $domain): void {
		$this->planAdd($plan, 'TXT', $domain, 'v=spf1 -all', null,
			'SPF — a protected identity authorizes no ambient sender.');
		$this->planAdd($plan, 'TXT', '_dmarc.' . $domain, $this->dmarcPlanValue($domain, true), null,
			'DMARC — strict alignment, so only the sealed key can send as this domain.');
	}

	/**
	 * The half of the protected shape that is safe to publish at any time.
	 *
	 * Shared by dnsPlan()'s protected branch and signingReadinessPlan() so the
	 * two can never drift: a record the ceremony publishes and the finished shape
	 * omits would be reverted by the next reconcile, and one the finished shape
	 * demands but the ceremony never offered would leave the operator stuck.
	 */
	/**
	 * The two records that advertise Joinery Direct for a domain.
	 *
	 * The SRV target must be a host that reaches the receiving instance without
	 * an intermediary that would otherwise see the traffic, and must not expose
	 * an address the deployment is deliberately hiding. That is exactly the
	 * choice the MX record already makes, so it is made the same way: the mail
	 * host on a colocated deployment (a DNS-only name for the box, never a CDN-
	 * or proxy-fronted web host), and the RELAY on a relay-fronted one —
	 * publishing an SRV record pointing at a relay-fronted box would advertise in
	 * public DNS precisely the address the relay exists to conceal.
	 *
	 * Every publishable signing key gets a TXT record, not just the active one:
	 * during a rotation a sender that cached the record may still be quoting the
	 * old key id, and both answering is what makes rotation a non-event.
	 */
	/**
	 * The Joinery Direct check row for one domain — or null when the channel
	 * is off, in which case the mail tab says nothing about it.
	 *
	 * Optional by doctrine: unpublished means "not turned on for this domain",
	 * never a fault, so the absent state is INFO and can never raise the
	 * needs-attention banner. The lookup is FRESH on purpose — visiting the
	 * tab right after publishing must show the truth, not the negative cache,
	 * and the fresh answer refreshes that cache for the send path too.
	 */
	/**
	 * The host the Direct SRV must name: whoever serves the HTTPS endpoint
	 * with a certificate that matches. Fronted, that is the relay. Colocated,
	 * it is the SITE's web hostname — the endpoint is a web route
	 * (/.well-known/joinery-direct on serve.php), and the web host is what
	 * the TLS certificate actually covers; the mail hostname generally is
	 * not, and a sender verifying TLS would refuse it.
	 */
	private function directTarget(bool $fronted, string $mx_target): string {
		// A site container's relay hides nothing, so its own web host serves Direct.
		if ($fronted && $this->originHidden()) {
			return $mx_target;
		}
		return strtolower(trim((string)$this->settings->get_setting('webDir')));
	}

	private function directResult(string $domain) {
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectSettings.php'));
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectCapability.php'));
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectIdentity.php'));
		require_once(PathHelper::getIncludePath('data/direct_identities_class.php'));

		if (!DirectSettings::enabled()) {
			return null;
		}

		// The same records the plan publishes, in cut-and-paste form — the fix
		// must show the actual rows like every other check here, not point at
		// them. Same target rule and same idempotent identity mint as
		// directRecords(): asking what to publish IS the moment a key is needed.
		$fronted = $this->fronted();
		$target = $this->directTarget($fronted, (string)($this->topology()['mx_hostname'] ?? ''));
		$records = array();
		if (trim($target) !== '') {
			try {
				DirectSigningIdentity::ensureFor($domain);
			} catch (\Throwable $e) {
				error_log('InboundEmailSetupCheck: could not mint a Direct signing identity for '
					. $domain . ': ' . $e->getMessage());
			}
			// SRV fields ride separately — provider forms have an input per
			// field, and a crammed value string cannot be pasted into them.
			$srv = DirectCapability::srvRecordFields($target, 443);
			$records[] = array('type' => 'SRV', 'name' => '_joinery._tcp.' . $domain,
				'priority' => $srv['priority'], 'weight' => $srv['weight'],
				'port' => $srv['port'], 'value' => $srv['target']);
			foreach (DirectIdentity::publishableFor($domain) as $identity) {
				$records[] = array('type' => 'TXT', 'name' => '_joinery-key.' . $domain,
					'value' => DirectCapability::keyRecordValue(
						(string)$identity->get('jdi_key_id'), (string)$identity->get('jdi_public_key')));
			}
		}

		$capability = null;
		try {
			$capability = DirectCapability::lookup($domain, false, true);
		} catch (\Throwable $e) {
			// A resolver hiccup on an optional row is not worth a status.
		}

		if ($capability === null) {
			return $this->r('domain.direct', $domain, 'domain', 'Joinery Direct (optional)',
				self::OPTIONAL, self::INFO,
				$domain . ' does not publish Joinery Direct records yet — mail keeps arriving over SMTP, and cross-site chat is off for this domain.',
				'Two records advertise Direct: an SRV naming the endpoint and a TXT carrying the signing key other instances verify this site against.',
				array(
					'text' => 'Publish these at your DNS provider, or from this domain\'s record plan below.',
					'dns_records' => $records,
				));
		}

		$key_id = DirectSigningIdentity::keyIdFor($domain);
		if ($key_id !== '' && !isset($capability['keys'][$key_id])) {
			return $this->r('domain.direct', $domain, 'domain', 'Joinery Direct (optional)',
				self::OPTIONAL, self::INFO,
				$domain . ' publishes Direct records, but not this site\'s current signing key — other instances cannot verify a send until the key record is updated.',
				'The key record in DNS does not include key id ' . $key_id . '.',
				array(
					'text' => 'Publish the current records at your DNS provider, or from this domain\'s record plan below.',
					'dns_records' => $records,
				));
		}

		// A record can be present and still name a host that cannot answer —
		// a target outside the TLS certificate fails every real sender, while
		// the DNS half looks perfect. Ask the published endpoint the way a
		// sender would (verified HTTPS); it is POST-only, so 405 IS healthy.
		$endpoint_host = (string)$capability['host'];
		$endpoint_ok = false;
		try {
			require_once(PathHelper::getIncludePath('includes/SafeHttpClient.php'));
			require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectProtocol.php'));
			$probe = new SafeHttpClient(array(
				'allowed_ports'      => SafeHttpClient::directPortPolicy(),
				'allow_redirects'    => false,
				'connect_timeout'    => 5,
				'timeout'            => 8,
				'max_response_bytes' => 8192,
				'user_agent'         => 'Joinery/SetupCheck',
			));
			$answer = $probe->get('https://' . $endpoint_host . ':' . intval($capability['port'])
				. DirectProtocol::ENDPOINT_PATH);
			$endpoint_ok = in_array($answer->status, array(200, 405), true);
		} catch (\Throwable $e) {
			// Unreachable, refused, or a certificate that does not cover the
			// target — all the same answer a sender would get.
		}
		if (!$endpoint_ok) {
			return $this->r('domain.direct', $domain, 'domain', 'Joinery Direct (optional)',
				self::OPTIONAL, self::INFO,
				$domain . ' publishes Direct records, but the endpoint they point at (' . $endpoint_host
				. ') does not answer over verified HTTPS — other instances cannot deliver until the SRV names the right host.',
				'The SRV target must be a host that serves this site over HTTPS with a matching certificate. The current correct records:',
				array(
					'text' => 'Update the records at your DNS provider, or from this domain\'s record plan below.',
					'dns_records' => $records,
				));
		}

		// A proxied target rewritten by Cloudflare looks alarming in the zone
		// (_dc-srv.<hash>...) while working fine — senders decode it back to
		// the domain. Saying so here keeps the operator from "fixing" it.
		$srv_target = (string)($capability['srv_target'] ?? '');
		$detail = '';
		if (strpos($srv_target, '_dc-srv.') === 0) {
			$detail = 'The zone shows the SRV target as ' . $srv_target
				. ' — Cloudflare rewrites a proxied target this way, and senders decode it back to '
				. $domain . '. No change needed.';
		}
		return $this->r('domain.direct', $domain, 'domain', 'Joinery Direct (optional)',
			self::OPTIONAL, self::PASS,
			'Published — other Joinery instances can deliver mail and chat to ' . $domain . ' directly.',
			$detail);
	}

	private function directRecords(DnsRecordPlan $plan, string $domain, bool $fronted, string $mx_target): void {
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectSettings.php'));
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectCapability.php'));
		require_once(PathHelper::getIncludePath('data/direct_identities_class.php'));

		if (!DirectSettings::enabled()) {
			return;
		}
		$target = $this->directTarget($fronted, $mx_target);
		if (trim($target) === '') {
			return;
		}
		// Minting the keypair here is deliberate and idempotent: asking what this
		// domain should publish IS the moment it needs a published key, and a
		// domain that already has one keeps it — rotation is its own explicit
		// act, never a side effect of rendering a plan. Same shape as the decoy
		// secret, which mints itself the first time anything needs it.
		require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectIdentity.php'));
		try {
			DirectSigningIdentity::ensureFor($domain);
		} catch (\Throwable $e) {
			error_log('InboundEmailSetupCheck: could not mint a Direct signing identity for '
				. $domain . ': ' . $e->getMessage());
		}

		$identities = DirectIdentity::publishableFor($domain);
		if (empty($identities)) {
			// Nothing signs for this domain, so advertising an endpoint would
			// invite deliveries nothing could authenticate.
			return;
		}

		$this->planAdd($plan, 'SRV', '_joinery._tcp.' . $domain,
			DirectCapability::srvRecordValue($target, 443), null,
			'Joinery Direct — where other Joinery instances deliver to ' . $domain . '.');

		foreach ($identities as $identity) {
			$this->planAdd($plan, 'TXT', '_joinery-key.' . $domain,
				DirectCapability::keyRecordValue((string)$identity->get('jdi_key_id'),
					(string)$identity->get('jdi_public_key')), null,
				'Joinery Direct — the signing key other instances verify this domain against.');
		}
	}

	private function signingStageRecords(DnsRecordPlan $plan, string $domain, $model,
			bool $fronted, array $topology, string $mx_target): void {
		// These records exist for the sending lock alone. A request that was
		// cancelled leaves its sealed key and selector stored (a later request
		// may reuse them), and nothing signs with that key — so publishing its
		// record, or the forwarding subdomain beside it, would be prescribing
		// DNS for a lock nobody has asked for.
		if (!$model->send_lock_requested() && !$model->is_protected_identity()) {
			return;
		}
		$selector = trim((string)$model->get('ied_dkim_selector'));
		$public   = trim((string)$model->get('ied_dkim_public_dns'));
		if ($selector !== '' && $public !== '') {
			$this->planAdd($plan, 'TXT', $selector . '._domainkey.' . $domain, $public, null,
				'DKIM — the in-app sealed key\'s public half.');
		}
		$pending_selector = trim((string)$model->get('ied_dkim_pending_selector'));
		$pending_public   = trim((string)$model->get('ied_dkim_pending_public_dns'));
		if ($pending_selector !== '' && $pending_public !== '') {
			$this->planAdd($plan, 'TXT', $pending_selector . '._domainkey.' . $domain, $pending_public, null,
				'DKIM — the staged rotation key, published before it takes over.');
		}

		$sub = $model->forwarding_subdomain();
		if ($sub !== '' && strcasecmp($sub, $domain) !== 0) {
			$fwd = $this->forwardingSpfPlan($domain);
			if ($fwd['prescribe'] === 'record' && $this->forwardingSpfPublishable($sub, $fwd['value'])) {
				$this->planAdd($plan, 'TXT', $sub, $fwd['value'], null,
					'SPF for the forwarding subdomain — forwarded mail still has to pass.');
			}
			$this->planAdd($plan, 'MX', $sub, $mx_target, 10,
				'MX for the forwarding subdomain — bounce notices have to come back.');
		}
	}

	/**
	 * The DMARC record a plan publishes for $domain: the live record with only
	 * this stage's own settings changed. See foldDmarc().
	 */
	private function dmarcPlanValue(string $domain, bool $strict): string {
		list($txt, $ok) = $this->dns(function () use ($domain) {
			return DnsResolver::getTxt('_dmarc.' . $domain);
		});
		// Not knowing the live record is no reason to overwrite it: '' leaves
		// _dmarc out of this plan (planAdd skips it), and the check row already
		// says the lookup failed.
		if (!$ok) {
			return '';
		}
		return $this->dmarcFolded($domain, $strict, self::firstDmarc((array)$txt))[0];
	}

	/**
	 * foldDmarc() for $domain from its seed (dmarcSeed()), given its own live
	 * record $own ('' for none). A subdomain whose parent domain publishes the
	 * strict shape keeps that shape in the ordinary fold: it is the policy the
	 * subdomain is under with no record at all, so relaxing it would publish
	 * less than the parent asks.
	 *
	 * @return array [string $value, bool $ok]; $ok is false, and $value '',
	 *               when the parent's record could not be read
	 */
	private function dmarcFolded(string $domain, bool $strict, string $own): array {
		list($seed, $ok) = $this->dmarcSeed($domain, $own);
		if (!$ok) {
			return array('', false);
		}
		$keep_strict = false;
		if (!$strict && self::isStrictDmarc($seed)) {
			if ($own === '') {
				$keep_strict = true;   // the seed is the parent's record
			} else {
				list($parent, $parent_ok) = $this->dmarcSeed($domain, '');
				if (!$parent_ok) {
					return array('', false);
				}
				$keep_strict = self::isStrictDmarc($parent);
			}
		}
		return array(self::foldDmarc($domain, $strict, $seed, $keep_strict), true);
	}

	/** Whether DMARC record $record has the strict shape: p=reject with aspf=s and adkim=s. */
	public static function isStrictDmarc(string $record): bool {
		$tags = array();
		foreach (explode(';', $record) as $pair) {
			if (strpos($pair, '=') === false) { continue; }
			list($k, $v) = explode('=', $pair, 2);
			$k = strtolower(trim($k));
			if (!isset($tags[$k])) { $tags[$k] = strtolower(trim($v)); }
		}
		return ($tags['p'] ?? '') === 'reject' && ($tags['aspf'] ?? '') === 's' && ($tags['adkim'] ?? '') === 's';
	}

	/**
	 * The record a DMARC fold for $domain starts from: its own ($own), or, for a
	 * subdomain with none, its parent domain's as it applies to the subdomain
	 * (DnsAuthChecker::parentDmarc(), dmarcForSubdomain()), so the record
	 * published here keeps the policy and report addresses the subdomain is
	 * already under.
	 *
	 * @return array [string $seed, bool $ok, string $at]; $ok is false when the
	 *               parent's record could not be read; $at is the domain it is on
	 */
	private function dmarcSeed(string $domain, string $own): array {
		if ($own !== '') {
			return array($own, true, strtolower(trim($domain)));
		}
		list($parent, $ok) = $this->dns(function () use ($domain) { return DnsAuthChecker::parentDmarc($domain); });
		if (!$ok) {
			return array('', false, '');
		}
		return array(DnsAuthChecker::dmarcForSubdomain($parent['record']), true, $parent['at']);
	}

	/**
	 * The settings in DMARC record $live that $new leaves out, as written
	 * ("sp=none"), so a confirmation can say what a replacement drops.
	 */
	public static function dmarcDroppedTags(string $live, string $new): array {
		$parse = function (string $record) {
			$tags = array();
			foreach (explode(';', $record) as $pair) {
				if (strpos($pair, '=') === false) { continue; }
				list($k, $v) = explode('=', $pair, 2);
				$k = strtolower(trim($k));
				if ($k !== '' && !isset($tags[$k])) { $tags[$k] = trim($v); }
			}
			return $tags;
		};
		$kept = $parse($new);
		$out = array();
		foreach ($parse($live) as $k => $v) {
			if (!isset($kept[$k])) { $out[] = $k . '=' . $v; }
		}
		return $out;
	}

	/** The first v=DMARC1 record in a TXT record set, or ''. */
	public static function firstDmarc(array $txt): string {
		return DnsAuthChecker::firstDmarc($txt);
	}

	/**
	 * A DMARC record built from the live one ($live, '' for none), changing only
	 * what this stage is about.
	 *
	 * Strict sets p=reject; aspf=s; adkim=s, and drops whatever would let a
	 * forgery through: pct other than 100 and t other than n (they apply the
	 * policy to only part of the mail, or one step down), and sp or np other than
	 * reject (either would hand the domain's subdomains, real or not, a weaker
	 * policy than the domain). The strict check fails exactly these.
	 *
	 * Ordinary keeps the owner's policy and alignment as written, using p=none
	 * when there is no p or one receivers would not recognize. The one exception is the strict shape send
	 * protection wrote (p=reject with aspf=s and adkim=s): switching protection
	 * off puts p=none and relaxed alignment back, or legitimate mail would go on
	 * failing alignment with nothing protected in exchange. $keep_strict turns
	 * the exception off, for a subdomain whose parent domain asks for that
	 * shape (dmarcFolded()).
	 *
	 * The report address postmaster@ comes first in rua, because report ingest
	 * reads it; every other report address and tag (ruf, fo, ri, ...) is kept as
	 * written, in its order. Plan matching is exact text
	 * (DnsRecord::isSatisfiedBy), so folding a record this built gives the same
	 * record back.
	 */
	public static function foldDmarc(string $domain, bool $strict, string $live, bool $keep_strict = false): string {
		$domain = strtolower(trim($domain));
		$kept = array();
		foreach (explode(';', $live) as $pair) {
			$pair = trim($pair);
			if ($pair === '' || strpos($pair, '=') === false) { continue; }
			list($k, $v) = explode('=', $pair, 2);
			$k = strtolower(trim($k));
			$v = trim($v);
			if ($k === '' || $v === '' || isset($kept[$k])) { continue; }
			$kept[$k] = $v;
		}

		$is = function ($k, $v) use (&$kept) { return strtolower((string)($kept[$k] ?? '')) === $v; };
		if ($strict) {
			$set = array('p' => 'reject', 'aspf' => 's', 'adkim' => 's');
			$drop = array();
			foreach (array('pct' => '100', 't' => 'n', 'sp' => 'reject', 'np' => 'reject') as $k => $safe) {
				if (isset($kept[$k]) && !$is($k, $safe)) { $drop[$k] = true; }
			}
		} elseif (!$keep_strict && $is('p', 'reject') && $is('aspf', 's') && $is('adkim', 's')) {
			$set = array('p' => 'none');
			$drop = array('aspf' => true, 'adkim' => true);
		} else {
			// A p receivers do not know makes them ignore the whole record.
			$p = in_array(strtolower((string)($kept['p'] ?? '')), array('none', 'quarantine', 'reject'), true);
			$set = array('p' => $p ? (string)$kept['p'] : 'none');
			$drop = array();
		}

		$rua = array('mailto:postmaster@' . $domain);
		$seen = array(strtolower($rua[0]) => true);
		foreach (explode(',', (string)($kept['rua'] ?? '')) as $addr) {
			$addr = trim($addr);
			if ($addr === '' || isset($seen[strtolower($addr)])) { continue; }
			$seen[strtolower($addr)] = true;
			$rua[] = $addr;
		}

		$out = array('v=DMARC1');
		foreach ($set as $k => $v) { $out[] = $k . '=' . $v; }
		$out[] = 'rua=' . implode(',', $rua);
		foreach ($kept as $k => $v) {
			if ($k === 'v' || $k === 'rua' || isset($set[$k]) || isset($drop[$k])) { continue; }
			$out[] = $k . '=' . $v;
		}
		return implode('; ', $out);
	}

	/**
	 * Add one record to a plan, refusing anything the platform cannot honestly
	 * publish: an empty value, a name outside the domain's own zone, or a
	 * placeholder from a prescription the check could not complete (no public IP
	 * yet, no relay hostname) — publishing one of those would write a literal
	 * "YOUR_SERVER_IP" into someone's DNS.
	 */
	private function planAdd(DnsRecordPlan $plan, $type, $name, $value, $priority, $note) {
		$name  = strtolower(rtrim(trim((string)$name), '.'));
		$value = trim((string)$value);
		if ($name === '' || $value === '' || strpos($value, 'YOUR_') !== false) {
			return;
		}
		if (!$this->inZone($name, $plan->getDomain())) {
			return;
		}
		try {
			$plan->addRecord((string)$type, $name, $value, null,
				$priority !== null ? (int)$priority : null, (string)$note);
		} catch (\Throwable $e) {
			// A type outside the platform's vocabulary is never published; the
			// check row still renders it as copy-paste instructions.
			error_log('InboundEmailSetupCheck::dnsPlan skipped a record for '
				. $plan->getDomain() . ': ' . $e->getMessage());
		}
	}

	/**
	 * Require that a record does NOT exist.
	 *
	 * The zone check matters more here than anywhere else in this class: a
	 * removal aimed outside the domain's own zone would be asking a credential to
	 * delete somebody else's record. The plan refuses rather than trims.
	 */
	private function planRemove(DnsRecordPlan $plan, $type, $name, $note) {
		$name = strtolower(rtrim(trim((string)$name), '.'));
		if ($name === '' || !$this->inZone($name, $plan->getDomain())) {
			return;
		}
		try {
			$plan->addAbsent((string)$type, $name, DnsRecord::ANY_VALUE, (string)$note);
		} catch (\Throwable $e) {
			error_log('InboundEmailSetupCheck::dnsPlan skipped a removal for '
				. $plan->getDomain() . ': ' . $e->getMessage());
		}
	}

	/** Is $name the domain itself or a name beneath it? */
	private function inZone($name, $domain) {
		$name = strtolower(rtrim(trim((string)$name), '.'));
		$domain = strtolower(rtrim(trim((string)$domain), '.'));
		return $name === $domain || substr($name, -(strlen($domain) + 1)) === '.' . $domain;
	}

	/** Roll a result list up into a one-line summary: counts per status (required only for fail). */
	public static function summarize(array $results) {
		$counts = array(self::PASS => 0, self::FAIL => 0, self::WARN => 0, self::UNKNOWN => 0, self::INFO => 0);
		foreach ($results as $r) {
			if (!isset($counts[$r['status']])) { $counts[$r['status']] = 0; }
			$counts[$r['status']]++;
		}
		return $counts;
	}

	// ===================================================================
	// Host layer
	// ===================================================================

	private function checkHost() {
		$out = array();

		// A site container has no mail server to check: one row says where its
		// mail comes from instead.
		if (!$this->hasMailServer()) {
			$label = 'How mail reaches this site';
			$why = 'This site has no mail server of its own. It receives mail only '
				. 'through a relay, which takes the mail in and checks it before this site collects it.';
			$t = $this->topology();
			if ($this->fronted() && !$this->relayNeeded() && !$t['enabled']) {
				$out[] = $this->r('host.mail_server', '', 'host', $label, self::REQUIRED, self::FAIL,
					'The relay is disabled, so no new mail reaches this site.', $why,
					array('text' => 'Enable the relay in the Relay section below.'));
			} elseif (!$this->relayNeeded()) {
				$out[] = $this->r('host.mail_server', '', 'host', $label, self::REQUIRED, self::PASS,
					'Mail reaches this site through its relay.', $why);
			} elseif (mailbox_receiving_domain_exists()) {
				$out[] = $this->r('host.mail_server', '', 'host', $label, self::REQUIRED, self::FAIL,
					'No relay is set up, so no mail can reach this site.', $why,
					array('text' => 'Set up a relay in the Relay section below.'));
			} else {
				$out[] = $this->r('host.mail_server', '', 'host', $label, self::RECOMMENDED, self::INFO,
					'No domain receives mail here yet. One that does will need a relay.', $why);
			}

			// Nor can it send through a mail server of its own.
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
			$local = mailbox_outbound_local_label();
			if ($local !== '') {
				$out[] = $this->r('host.outbound_local', '', 'host', 'Where sent mail goes', self::REQUIRED, self::FAIL,
					'Sent mail is set to go through ' . $local . ', and this site has none.',
					'This site has no mail server of its own, so mail sent that way '
					. 'never leaves.',
					array('text' => 'Choose an email provider, or an outside SMTP server, in the email settings.'));
			}
			return $out;
		}

		// The recorded listener state (specs/mailbox_listener_decommission.md):
		// once decommissioned, the expectation for the local Postfix stack and
		// port 25 inverts — gone is healthy, present is a mismatch.
		$decommissioned = (strtolower(trim((string)$this->settings->get_setting('mailbox_local_listener'))) === 'decommissioned');

		exec('which postfix 2>/dev/null', $o1, $e1);
		$installed = ($e1 === 0);
		$running = self::serviceRunning('postfix', 'master');
		if ($decommissioned) {
			$out[] = $running
				? $this->r('host.postfix', '', 'host', 'Postfix installed and running', self::REQUIRED, self::FAIL,
					'Local mail is recorded as uninstalled, but Postfix is running.', '', $this->listenerBackFix())
				: $this->r('host.postfix', '', 'host', 'Postfix installed and running', self::RECOMMENDED, self::PASS,
					'Postfix is stopped — the local listener is decommissioned'
					. ($this->topology()['enabled'] ? '; the relay receives all mail.' : '.'));
		} elseif ($installed && $running) {
			$out[] = $this->r('host.postfix', '', 'host', 'Postfix installed and running', self::REQUIRED, self::PASS,
				'Postfix is installed and running.');
		} else {
			$out[] = $this->r('host.postfix', '', 'host', 'Postfix installed and running', self::REQUIRED, self::FAIL,
				$installed ? 'Postfix is installed but not running.' : 'Postfix is not installed.',
				'', $this->installerFix());
		}

		// The transport must not only exist — its argv must run an existing
		// inbound_email handler with a usable php binary. A stale path (e.g.
		// left by a plugin rename) bounces every inbound message, so verify
		// where it actually points, not just that the line is present.
		$t = array();
		exec('postconf -M joinery/unix 2>/dev/null', $t);
		$out[] = $this->transportResult(trim(implode(' ', $t)));

		$vmd = array();
		exec('postconf -h virtual_mailbox_domains 2>/dev/null', $vmd);
		$vmdLine = trim(implode('', $vmd));
		$vmdOk = (strpos($vmdLine, 'pgsql:') !== false && strpos($vmdLine, 'joinery-domains.cf') !== false);
		$out[] = $vmdOk
			? $this->r('host.domain_map', '', 'host', 'Live domain map', self::REQUIRED, self::PASS,
				'Postfix reads inbound domains live from the database.')
			: $this->r('host.domain_map', '', 'host', 'Live domain map', self::REQUIRED, self::FAIL,
				'virtual_mailbox_domains is not wired to the database map.',
				'Found: ' . ($vmdLine !== '' ? $vmdLine : '(empty)'), $this->installerFix());

		$out[] = $this->checkerResult($decommissioned);

		// Mail this box sends (a bounce, a forward) leaves over IPv4: its IPv6
		// address has no reverse DNS and no SPF entry, and receivers refuse
		// mail from such an address. The installer sets the preference. Asked
		// only of a Postfix that is installed and in use: the row above
		// already says when it is missing or decommissioned.
		if ($installed && !$decommissioned) {
			$pref = array();
			exec('postconf -h smtp_address_preference 2>/dev/null', $pref);
			$pref = strtolower(trim(implode('', $pref)));
			$out[] = $pref === 'ipv4'
				? $this->r('host.outbound_ipv4', '', 'host', 'Mail leaves over IPv4', self::RECOMMENDED, self::PASS,
					'Postfix sends over IPv4, the address with reverse DNS and an SPF entry.')
				: $this->r('host.outbound_ipv4', '', 'host', 'Mail leaves over IPv4', self::RECOMMENDED, self::WARN,
					'Postfix may send over IPv6 (smtp_address_preference is ' . ($pref !== '' ? $pref : 'unset') . ').',
					'This box\'s IPv6 address has no reverse DNS and no SPF entry, so receivers such as Gmail refuse '
					. 'mail sent from it. Run the installer, which sets smtp_address_preference = ipv4.',
					$this->installerFix());
		}

		// Only a box whose own Postfix takes mail from the internet asks Spamhaus.
		if (!$decommissioned && !$this->fronted()) {
			list($listed, $asked) = $this->dns(function () { return DnsResolver::getA(self::SPAMHAUS_TEST_NAME); });
			$out[] = self::spamhausResult($asked ? $listed : null);
		}

		$p = @stream_socket_client('tcp://127.0.0.1:25', $en, $es, 2);
		$listening = (bool)$p;
		if ($p) { @fclose($p); }
		$out[] = $this->port25Result($decommissioned, $listening);

		return $out;
	}

	/** The way out when local mail came back after an uninstall: the buttons mailbox_listener_box_render() shows then. */
	private function listenerBackFix(): array {
		return array('text' => $this->topology()['enabled']
			? 'In the Relay section on the Server tab, press Uninstall local mail, or Reinstall local mail to keep it.'
			: 'No relay is enabled to take your mail in. In the Relay section on the Server tab, press Reinstall local '
				. 'mail to keep it: otherwise an update of this site stops it again.');
	}

	/** Port 25 on this server: what it should be depends on the recorded listener and on a relay. */
	private function port25Result(bool $decommissioned, bool $listening): array {
		$label = 'SMTP port 25 listening';
		if ($decommissioned && $listening) {
			// Expectation inverted: the listener is recorded as gone, so an
			// answering port 25 is a real mismatch, and silence is the healthy state.
			return $this->r('host.port25', '', 'host', $label, self::REQUIRED, self::FAIL,
				'Local mail is recorded as uninstalled, but port 25 answers on this server.', '', $this->listenerBackFix());
		}
		if ($decommissioned && !$this->topology()['enabled']) {
			// The listener went because a relay takes the mail in. With none
			// enabled, silence means there is no way in at all.
			return $this->r('host.port25', '', 'host', $label, self::REQUIRED, self::FAIL,
				'Port 25 is closed and no relay is enabled, so mail for your domains cannot arrive.',
				'Local mail was uninstalled when a relay took the mail in.',
				array('text' => 'Set up or enable a relay in the Relay section, or press Reinstall local mail there.'));
		}
		if ($decommissioned) {
			return $this->r('host.port25', '', 'host', $label, self::RECOMMENDED, self::PASS,
				'Port 25 is closed — the local listener is decommissioned; the relay is the only mail door.');
		}
		if ($this->fronted()) {
			// The relay is the public MX; the box's own listener is dead weight
			// awaiting decommission (specs/mailbox_listener_decommission.md) —
			// its state is informational, never a required condition.
			return $this->r('host.port25', '', 'host', $label, self::RECOMMENDED, self::INFO,
				'The relay is this deployment\'s public MX; this box\'s own mail listener is pending decommission.',
				'Port 25 ' . ($listening ? 'is' : 'is not') . ' listening locally. Once every domain\'s MX points '
				. 'at the relay, decommission the listener from the Relay section on the Server tab.');
		}
		if ($listening) {
			return $this->r('host.port25', '', 'host', $label, self::REQUIRED, self::PASS,
				'Port 25 is listening locally.',
				'Reachability from the internet is confirmed only by the end-to-end test below — some ISPs block inbound port 25.');
		}
		return $this->r('host.port25', '', 'host', $label, self::REQUIRED, self::FAIL,
			'Nothing is listening on port 25 locally.', '', $this->installerFix());
	}

	/** Postfix's name for rspamd's milter, on both of its milter lists. */
	const CHECKER_MILTER = 'inet:localhost:11332';

	/**
	 * rspamd, the one program that checks arriving mail (SPF, DKIM, DMARC, spam
	 * score) and signs what this server sends for a domain that has a key.
	 *
	 * RECOMMENDED: a stopped rspamd never blocks mail. What it costs is named in
	 * the row, because both halves are silent otherwise — arriving mail reads
	 * "unverified" and outgoing mail leaves unsigned.
	 */
	/**
	 * Is a host service running? Asked of systemd where it runs the machine,
	 * since this process may not be able to see another account's processes;
	 * by process name where there is no systemd (a container).
	 */
	public static function serviceRunning(string $unit, string $process): bool {
		$out = array();
		$code = 1;
		if (is_dir('/run/systemd/system')) {
			exec('systemctl is-active --quiet ' . escapeshellarg($unit) . ' 2>/dev/null', $out, $code);
			return $code === 0;
		}
		exec('pgrep -x ' . escapeshellarg($process) . ' 2>/dev/null', $out, $code);
		return $code === 0;
	}

	private function checkerResult(bool $decommissioned): array {
		$label = 'rspamd (mail checking and signing)';
		exec('which rspamd 2>/dev/null', $o1, $e1);
		$installed = ($e1 === 0);
		$running = self::serviceRunning('rspamd', 'rspamd');
		if (!$installed || !$running) {
			return $this->r('host.checker', '', 'host', $label, self::RECOMMENDED, self::WARN,
				$installed ? 'rspamd is installed but not running.' : 'rspamd is not installed.',
				'Mail still arrives and is still sent. Until rspamd runs, arriving mail is recorded as '
				. '"unverified" with no spam score, and mail this server sends itself leaves without a DKIM signature.',
				$this->installerFix());
		}
		if ($decommissioned) {
			return $this->r('host.checker', '', 'host', $label, self::RECOMMENDED, self::PASS,
				'rspamd is running. The local listener is decommissioned, so no mail passes through it; '
				. 'sent mail is signed on its own outbound path.');
		}
		$unwired = array();
		foreach (array('smtpd_milters' => 'arriving mail', 'non_smtpd_milters' => 'mail this server sends') as $list => $what) {
			$line = array();
			exec('postconf -h ' . $list . ' 2>/dev/null', $line);
			if (trim(implode(' ', $line)) !== self::CHECKER_MILTER) {
				$unwired[] = $what . ' (' . $list . ' is "' . trim(implode(' ', $line)) . '")';
			}
		}
		if (!empty($unwired)) {
			return $this->r('host.checker', '', 'host', $label, self::RECOMMENDED, self::WARN,
				'rspamd is running, but Postfix does not hand it everything it should.',
				'Not wired to rspamd alone: ' . implode('; ', $unwired) . '. Arriving mail that skips it is '
				. 'recorded as "unverified"; sent mail that skips it leaves without a DKIM signature.',
				$this->installerFix());
		}
		return $this->r('host.checker', '', 'host', $label, self::RECOMMENDED, self::PASS,
			'rspamd is running and Postfix hands it all mail, arriving and outgoing.');
	}

	/** Spamhaus's permanent test entry: always listed, so it always answers 127.0.0.2. */
	const SPAMHAUS_TEST_NAME = '2.0.0.127.zen.spamhaus.org';

	/**
	 * Does Spamhaus answer this server?
	 *
	 * Postfix refuses a sender only on a real "listed" answer, so a server
	 * Spamhaus will not answer refuses nobody and nothing in the mail path says
	 * so. Spamhaus declines a resolver it considers public, or over its quota,
	 * by answering every question 127.255.255.x. A warning, never a failure:
	 * mail still arrives and is still scored.
	 *
	 * Public and static so the three answers can be tested without DNS.
	 *
	 * @param string[]|null $ips the test entry's A records, or null when the lookup itself failed
	 */
	public static function spamhausResult(?array $ips): array {
		$row = function ($status, $summary, $detail = '') {
			return array(
				'id' => 'host.spamhaus', 'scope' => '', 'layer' => 'host',
				'label' => 'Spamhaus blocklist answering', 'severity' => self::RECOMMENDED,
				'status' => $status, 'summary' => $summary, 'detail' => $detail,
				'fix' => null, 'recheckable' => true,
			);
		};
		if ($ips !== null && in_array('127.0.0.2', $ips, true)) {
			return $row(self::PASS, 'Spamhaus answers this server, so senders on its blocklist are refused.');
		}
		$refused = false;
		foreach ((array)$ips as $ip) {
			if (strpos((string)$ip, '127.255.255.') === 0) { $refused = true; }
		}
		if ($refused) {
			return $row(self::WARN, 'Spamhaus is not answering this box.',
				'It declined the DNS resolver this server asks through (answer ' . implode(', ', $ips) . '), which it does '
				. 'for a public resolver or one over its free quota. Mail still arrives and is still scored for spam, '
				. 'but senders on the blocklist are no longer refused. Point this server at its own resolver, or '
				. 'register for a Spamhaus data query key.');
		}
		return $row(self::WARN, 'Spamhaus is not answering this box.',
			'The lookup of its test entry ' . ($ips === null ? 'failed' : 'came back empty') . '. Mail still arrives and is '
			. 'still scored for spam, but senders on the blocklist are not refused while this lasts. '
			. 'Check that this server can make DNS lookups.');
	}

	// ===================================================================
	// Inbound-verification capability (host layer)
	// ===================================================================

	/**
	 * Is inbound mail actually being authentication-verified?
	 *
	 * This is the visible warning an operator sees whenever inbound SPF/DKIM/
	 * DMARC are recorded as 'unverified' — so a missing or broken verifier
	 * surfaces as an explained warning, not a silent gap. It stays useful after
	 * the milters are first provisioned: if they break again (package upgrade,
	 * socket drift), this check catches it.
	 *
	 * Two dimensions decide the status:
	 *   (a) does the SELECTED inbound provider have a verification path we
	 *       support; and
	 *   (b) for a supported provider, is verification actually happening.
	 * Package/config presence alone is not sufficient for (b) — a milter can be
	 * wired but unreachable — so the authoritative signal is BEHAVIORAL: have we
	 * seen any iem_auth_source = 'milter' mail recently? That probe is a DB query,
	 * always available to the web user even when /etc host config is not readable.
	 */
	private function checkInboundVerification() {
		$label = 'Inbound authentication verified';
		$provider = strtolower(trim((string)$this->settings->get_setting('mailbox_provider'))) ?: 'postfix';
		$fix = $this->installerFix();

		// (a0) Fronted topology: the RELAY is the verifying MTA. Inbound mail never
		// reaches this box's milters — it is pulled off the relay spool — so their
		// state here says nothing, and probing them would prescribe an installer run
		// that cannot change the answer.
		if ($this->relayNeeded()) {
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::INFO,
				'Nothing to verify yet: no relay is set up, so no mail reaches this site.',
				'The relay checks SPF, DKIM and DMARC on every message and passes its verdicts on.',
				null, true);
		}
		if ($this->fronted()) {
			return $this->checkRelayInboundVerification($label);
		}

		// (a) Provider-support probe. Postfix verifies via milters; the webhook
		// providers (Mailgun/SendGrid/SES) read verdicts from their own upstream
		// verification — see specs/inbound_mailgun_verification.md. Anything else
		// has no inbound verification path.
		if ($provider !== 'postfix') {
			$webhook_verifiers = array('mailgun', 'sendgrid', 'ses');
			if (in_array($provider, $webhook_verifiers, true)) {
				return $this->checkWebhookInboundVerification($provider, $label);
			}
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::WARN,
				'Inbound authentication isn\'t being verified for the selected mail provider (' . $provider . '); '
				. 'messages are recorded as "unverified".',
				'This provider has no inbound authentication-verification path in the plugin.',
				null);
		}

		// (b) Behavioral probe — the source of truth. Any milter-stamped mail in
		// the recent window proves verification is live.
		$milterSeen = false;
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$milterSeen = (bool)$db->query(
				"SELECT 1 FROM iem_inbound_email_messages
				 WHERE iem_auth_source = 'milter'
				 AND iem_received_time > NOW() - INTERVAL '30 days' LIMIT 1"
			)->fetchColumn();
		} catch (\Throwable $e) {
			// Table absent on a brand-new install, etc. — treat as "none seen".
			$milterSeen = false;
		}

		if ($milterSeen) {
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::PASS,
				'Inbound mail is being authentication-verified — recent messages carry milter-stamped '
				. 'SPF/DKIM/DMARC results.', '', null, true);
		}

		// No stamped mail seen — say what on this server would explain it. Any
		// of these unmet means verification is broken.
		$issues = array();

		exec('which rspamd 2>/dev/null', $o1, $e1);
		if ($e1 !== 0) { $issues[] = 'rspamd is not installed'; }
		else {
			if (!self::serviceRunning('rspamd', 'rspamd')) { $issues[] = 'rspamd is not running'; }
		}

		$milters = array();
		exec('postconf -h smtpd_milters 2>/dev/null', $milters);
		if (strpos(trim(implode(' ', $milters)), '11332') === false) {
			$issues[] = 'rspamd\'s milter (port 11332) is not in smtpd_milters';
		}

		// rspamd must actually be reachable on the port Postfix dials: a milter
		// can be wired and still unreachable.
		$sock = @stream_socket_client('tcp://127.0.0.1:11332', $en, $es, 1);
		if ($sock) { @fclose($sock); } else { $issues[] = 'nothing is listening on rspamd\'s milter port 11332'; }

		// rspamd stamps its verdicts under Postfix's myhostname, and only lines
		// under the configured mail hostname are trusted.
		$myhostname = array();
		exec('postconf -h myhostname 2>/dev/null', $myhostname);
		$myhostname = strtolower(trim(implode('', $myhostname)));
		$mail_hostname = strtolower(trim((string)$this->mailHostname));
		if ($myhostname !== '' && $mail_hostname !== '' && $myhostname !== $mail_hostname) {
			$issues[] = 'Postfix calls itself ' . $myhostname . ' but the mail hostname is ' . $mail_hostname
				. ', so the verdicts it stamps are not trusted';
		}

		if (!empty($issues)) {
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::WARN,
				'Inbound mail is not being authentication-verified — SPF/DKIM/DMARC are recorded as "unverified".',
				'Detected: ' . implode('; ', $issues) . '. Run the installer, then send a test message to confirm '
				. 'an Authentication-Results header appears.',
				$fix, true);
		}

		// Config looks correct but no milter mail has arrived yet to prove it.
		return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::INFO,
			'Verification is configured; no recently-received mail yet to confirm it.',
			'rspamd looks correctly wired, but no message in the last 30 days carries '
			. 'a milter verdict. Send a test message and re-check to confirm end-to-end.',
			null, true);
	}

	/**
	 * Inbound-verification status for a webhook provider that reads upstream
	 * verdicts (Mailgun/SendGrid/SES). These providers verify SPF/DKIM/DMARC on
	 * their own infrastructure and hand the verdicts in over their authenticated
	 * delivery path, so there is no host milter to inspect. The authoritative
	 * signal is the same behavioral one used for Postfix: has any message stamped
	 * with this provider's iem_auth_source arrived recently?
	 */
	private function checkWebhookInboundVerification($provider, $label) {
		$names = array('mailgun' => 'Mailgun', 'sendgrid' => 'SendGrid', 'ses' => 'Amazon SES');
		$name = $names[$provider] ?? ucfirst($provider);

		$seen = false;
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$stmt = $db->prepare(
				"SELECT 1 FROM iem_inbound_email_messages
				 WHERE iem_auth_source = ?
				 AND iem_received_time > NOW() - INTERVAL '30 days' LIMIT 1"
			);
			$stmt->execute(array($provider));
			$seen = (bool)$stmt->fetchColumn();
		} catch (\Throwable $e) {
			$seen = false;
		}

		if ($seen) {
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::PASS,
				'Inbound mail is being authentication-verified — recent messages carry SPF/DKIM/DMARC '
				. 'verdicts from ' . $name . '.', '', null, true);
		}

		return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::INFO,
			$name . ' supplies SPF/DKIM/DMARC verdicts on each inbound message; none received yet to confirm it.',
			'When ' . $name . ' delivers a message through the inbound webhook, its verdicts are recorded '
			. '(iem_auth_source = "' . $provider . '"). Send a test message and re-check to confirm end-to-end.',
			null, true);
	}

	/**
	 * Inbound-verification status under a fronted topology, where the relay runs
	 * the verifying milters and hands the stamped Authentication-Results to this
	 * box in the sealed .meta sidecar (InboundEmailRouter::authFromRelayMeta).
	 *
	 * The signal is behavioral, as everywhere else: recent mail carrying
	 * iem_auth_source = 'relay'. Only mail that came through a relay counts
	 * (iem_relay_spool_id): sent mail, and mail from before there was a relay, say
	 * nothing about it. What makes this check worth its own branch is the
	 * middle case — mail arriving with NO relay verdict. That means the relay is
	 * delivering but its stamps are being refused, and the reason is almost always
	 * an authserv-id that is not the relay's mail hostname. Reporting that as
	 * 'send a test message' would hide a live defect behind a to-do.
	 */
	private function checkRelayInboundVerification($label) {
		$topo = $this->topology();
		// The stamping name, not the MX name — on a fleet slot the MX hostname is a
		// per-tenant record the shard never stamps under, so naming it here would
		// send an operator looking at the wrong host.
		$relay_host = ($topo['relay'] !== null) ? $topo['relay']->authservId() : '';
		if ($relay_host === '') {
			$relay_host = $topo['mx_hostname'] !== '' ? $topo['mx_hostname'] : 'the relay';
		}
		$where = ($topo['mode'] === 'fleet') ? 'hosted relay' : 'relay';

		$relay_seen = 0;
		$any_seen = 0;
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$row = $db->query(
				"SELECT COUNT(*) FILTER (WHERE iem_relay_spool_id IS NOT NULL) AS total,
				        COUNT(*) FILTER (WHERE iem_auth_source = 'relay') AS relayed
				   FROM iem_inbound_email_messages
				  WHERE iem_received_time > NOW() - INTERVAL '30 days'"
			)->fetch(PDO::FETCH_ASSOC);
			$any_seen = intval($row['total'] ?? 0);
			$relay_seen = intval($row['relayed'] ?? 0);
		} catch (\Throwable $e) {
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::UNKNOWN,
				'Could not read stored messages to confirm inbound verification.', $e->getMessage(), null, true);
		}

		if ($relay_seen > 0) {
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::PASS,
				'Inbound mail is being authentication-verified — recent messages carry SPF/DKIM/DMARC '
				. 'verdicts stamped by ' . $relay_host . '.', '', null, true);
		}

		if ($any_seen > 0) {
			return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::WARN,
				'Mail is arriving from the ' . $where . ', but none of it carries a verdict — SPF/DKIM/DMARC '
				. 'are recorded as "unverified".',
				$any_seen . ' message(s) came through the relay in the last 30 days, none stamped by it. The relay only '
				. 'signs Authentication-Results under its own mail hostname (' . $relay_host . '), and this box '
				. 'accepts a stamp only under that name. A relay provisioned with a different hostname, or with '
				. 'its rspamd stopped, produces exactly this. Re-run the relay provisioner '
				. 'on the relay host and send a test message.',
				null, true);
		}

		return $this->r('host.inbound_verification', '', 'host', $label, self::REQUIRED, self::INFO,
			'The ' . $where . ' verifies SPF/DKIM/DMARC and passes the verdicts through; no mail has come '
			. 'through it yet to confirm it.',
			'Send a test message to an address on a hosted domain and re-check.',
			null, true);
	}

	/**
	 * Is the relay's spam scanner actually working?
	 *
	 * The companion to checkRelayInboundVerification(), and deliberately shaped the
	 * opposite way. Authentication verdicts land in the database on every message,
	 * so a broken verifier is visible in stored mail. A content verdict is recorded
	 * only when something is FLAGGED — and the relay accepts unscanned mail rather
	 * than deferring it — so a relay that scans and finds nothing and a relay whose
	 * scanner is dead leave identical traces here: none. Inferring from stored mail
	 * would report the quiet mailbox behind a healthy relay as a fault, which is
	 * exactly the false positive that motivated this check
	 * (specs/mailbox_relay_scanner_health.md).
	 *
	 * So this reads the relay's own answer, cached on the relay row by the
	 * reconcile pass. Returns null when nothing fronts this deployment.
	 */
	private function checkRelayScannerHealth() {
		if (!$this->fronted()) {
			return null;
		}
		$topo = $this->topology();
		$relay = $topo['relay'];
		if ($relay === null) {
			return null;
		}
		$name = trim((string)$relay->get('mrl_name')) ?: ($topo['mx_hostname'] !== '' ? $topo['mx_hostname'] : 'the relay');

		$health = $relay->lastHealth();
		if ($health === null) {
			return $this->r('host.relay_scanner', '', 'host', self::RELAY_SCANNER_LABEL,
				self::RECOMMENDED, self::INFO,
				'Haven\'t asked ' . $name . ' about its spam scanner yet.',
				'The relay is asked once per reconcile pass. Use Check scanner now in the Relay section '
				. 'on the Server tab to ask immediately.', null, true);
		}

		return self::relayScannerResult($health, $name, self::healthAge($health));
	}

	/**
	 * Does Spamhaus answer the relay? Read from the relay's last status answer.
	 * No row when nothing fronts this deployment, when the relay has not been
	 * asked yet, or when it is too old to say.
	 */
	private function checkRelaySpamhaus() {
		if (!$this->fronted()) {
			return null;
		}
		$topo = $this->topology();
		$relay = $topo['relay'];
		$health = ($relay === null) ? null : $relay->lastHealth();
		if ($health === null) {
			return null;
		}
		$name = trim((string)$relay->get('mrl_name')) ?: ($topo['mx_hostname'] !== '' ? $topo['mx_hostname'] : 'the relay');
		return self::relaySpamhausResult((string)($health['ping']['spamhaus'] ?? ''), $name, self::healthAge($health));
	}

	/**
	 * Does the relay take its security fixes? Read from the relay's last status
	 * answer. No row when nothing fronts this deployment, when the relay has not
	 * been asked yet, or when it is a relay born before it ran the hourly check.
	 */
	private function checkRelaySecurityFixes() {
		if (!$this->fronted()) {
			return null;
		}
		$topo = $this->topology();
		$relay = $topo['relay'];
		$health = ($relay === null) ? null : $relay->lastHealth();
		if ($health === null) {
			return null;
		}
		$name = trim((string)$relay->get('mrl_name')) ?: ($topo['mx_hostname'] !== '' ? $topo['mx_hostname'] : 'the relay');
		$fixes = $health['ping']['security_fixes'] ?? null;
		return self::relaySecurityFixesResult(is_array($fixes) ? $fixes : null, $name, self::healthAge($health),
			null, (string)($health['ping']['build']['built_at'] ?? ''));
	}

	/**
	 * The relay's security fixes as a check row; null for a relay that does not
	 * report them. The relay's code changes only with a relay update
	 * (specs/security_fixes_on_relay_and_dns.md RQ1), so a newer list of our
	 * early fixes it refused is renewed by one. Public and static so the
	 * answers can be tested without a relay. $built_at: when the relay's server
	 * was built, so one too new to have looked yet is not reported as stopped.
	 */
	public static function relaySecurityFixesResult(?array $fixes, string $name, string $age_note = '', ?int $now = null, string $built_at = ''): ?array {
		if ($fixes === null) {
			return null;
		}
		$row = function ($status, $summary, $detail) {
			return array(
				'id' => 'host.relay_security_fixes', 'scope' => '', 'layer' => 'host',
				'label' => 'Relay security fixes', 'severity' => self::RECOMMENDED,
				'status' => $status, 'summary' => $summary, 'detail' => $detail,
				'fix' => null, 'recheckable' => true,
			);
		};
		if ((int)($fixes['channel_refused'] ?? 0) > 0) {
			return $row(self::WARN, $name . ' refused the newest list of early security fixes.',
				'Its software is older than the keys that list is signed with, so it takes no new early fix until it is '
				. 'replaced. Update the relay from the Relay section on the Server tab; Ubuntu\'s own fixes still install '
				. 'every night.' . $age_note);
		}
		$checked = strtotime((string)($fixes['checked_at'] ?? '')) ?: 0;
		$now = $now ?? time();
		$built = strtotime($built_at) ?: 0;
		if ($checked === 0 && $built > 0 && $now - $built <= 3 * 3600) {
			return $row(self::INFO, $name . ' is new and has not looked for security fixes yet.',
				'It looks every hour, the first time within an hour of being built.' . $age_note);
		}
		if ($checked === 0 || $now - $checked > 3 * 3600) {
			return $row(self::WARN, $name . ' has not looked for security fixes in the last three hours.',
				'It looks every hour; a gap this long means its hourly check is not running.' . $age_note);
		}
		if ((int)($fixes['critical'] ?? 0) > 0) {
			return $row(self::WARN, $name . ' is waiting to install ' . (int)$fixes['critical'] . ' critical security fix(es).',
				'Critical fixes install within the hour; one still waiting at the next look did not install.' . $age_note);
		}
		$installed = (int)($fixes['fixes_installed'] ?? 0);
		return $row(self::PASS, $name . ' looks for security fixes every hour and takes them.',
			($installed > 0 ? $installed . ' early fix(es) built ahead of Ubuntu installed. ' : '') . trim($age_note));
	}

	/**
	 * The relay's own word on Spamhaus ('answering', 'refused', 'no_answer'),
	 * as a check row; null for a relay that does not report it. Public and
	 * static so the answers can be tested without a relay.
	 */
	public static function relaySpamhausResult(string $answer, string $name, string $age_note = ''): ?array {
		if ($answer === '') {
			return null;
		}
		$row = function ($status, $summary, $detail) {
			return array(
				'id' => 'host.relay_spamhaus', 'scope' => '', 'layer' => 'host',
				'label' => 'Spamhaus blocklist answering', 'severity' => self::RECOMMENDED,
				'status' => $status, 'summary' => $summary, 'detail' => $detail,
				'fix' => null, 'recheckable' => true,
			);
		};
		if ($answer === 'answering') {
			return $row(self::PASS, 'Spamhaus answers ' . $name . ', so senders on its blocklist are refused.', trim($age_note));
		}
		return $row(self::WARN, 'Spamhaus is not answering ' . $name . '.',
			($answer === 'refused'
				? 'It declined the DNS resolver the relay asks through, which it does for a public resolver or one over its free quota.'
				: 'The relay\'s lookup of its test entry got no answer.')
			. ' Mail still arrives and is still scored for spam, but senders on the blocklist are not refused '
			. 'while this lasts.' . $age_note);
	}

	/** ' Last checked 3 minutes ago.' — or '' when the answer carries no timestamp. */
	private static function healthAge(array $health): string {
		$when = trim((string)($health['checked_time'] ?? ''));
		if ($when === '') {
			return '';
		}
		$age = time() - strtotime($when . ' UTC');
		if ($age < 0) {
			return '';
		}
		if ($age < 120)   { $said = 'moments ago'; }
		elseif ($age < 7200)  { $said = intval($age / 60) . ' minutes ago'; }
		elseif ($age < 172800) { $said = intval($age / 3600) . ' hours ago'; }
		else { $said = intval($age / 86400) . ' days ago'; }
		return ' Last checked ' . $said . '.';
	}

	/**
	 * One relay health answer, as a check row.
	 *
	 * A relay that is not delivering verdicts is a failure on its own: this
	 * server reads the scanner's headers and never scans mail itself, so while
	 * the relay is broken the scanner's rules run nowhere.
	 *
	 * A dead scanner and a drifted header contract share a severity on purpose.
	 * They are different faults but one finding — the relay's verdict is not
	 * reaching this server — and one remedy. Which of the two it was survives in
	 * the detail.
	 *
	 * Public and static so the severity matrix can be tested against synthetic
	 * answers.
	 */
	public static function relayScannerResult(array $health, string $name, string $age_note = '') {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
		$row = function ($status, $summary, $detail = '', $fix = null) {
			return array(
				'id' => 'host.relay_scanner', 'scope' => '', 'layer' => 'host',
				'label' => self::RELAY_SCANNER_LABEL, 'severity' => self::RECOMMENDED,
				'status' => $status, 'summary' => $summary, 'detail' => $detail,
				'fix' => $fix, 'recheckable' => true,
			);
		};
		$state  = (string)($health['state'] ?? '');
		$detail = trim((string)($health['detail'] ?? ''));
		$rebuild = array('text' => 'Rebuild the relay from the Relay section on the Server tab — provisioning '
			. 'rewrites the scanner configuration and puts it back in the mail path.');

		if ($state === MailboxRelay::HEALTH_OK) {
			return $row(self::PASS, $name . ' is scanning incoming mail for spam.', $detail . $age_note);
		}

		if ($state === MailboxRelay::HEALTH_LEGACY) {
			// Every relay deployed before this check answers here. Reading that as a
			// fault would light up red on every existing deployment on the day this
			// ships, about relays that are very likely scanning perfectly well.
			//
			// ONE FACT, ONE REMEDY. A relay this old also reports its version as
			// unknown, so it produced a second row saying the same thing in other
			// words. Both are the one finding — this relay predates the current
			// provisioner — and both are answered by the same Upgrade button, so
			// this row names that button rather than inventing a parallel fix.
			return $row(self::INFO,
				$name . ' predates the current relay software, so it cannot say whether it is scanning for spam.',
				$detail . ' Nothing is known to be wrong. Upgrading it from the Relay section on the Server tab '
				. 'replaces the relay with current software and enables the check.' . $age_note,
				array('text' => 'Use Upgrade relay in the Relay section on the Server tab. This is the same '
					. 'finding as the relay version reading unknown, and the same fix.'));
		}

		if ($state !== MailboxRelay::HEALTH_NOT_DELIVERING) {
			// Unreachable, or an answer in a shape we do not recognise: honestly
			// unknown, never reported as a scanner fault.
			return $row(self::UNKNOWN,
				'Couldn\'t get an answer from ' . $name . ' about its spam scanner.',
				$detail . $age_note);
		}

		// The relay's scanner is reported on its own. This server never re-scans:
		// its own filter (the user's corrections, contacts and replies) runs on
		// every message either way, but the scanner's rules — phishing, malformed
		// MIME, URL lists — run nowhere while the relay is broken.
		return $row(self::FAIL,
			$name . ' is not delivering spam verdicts.',
			$detail . ' Incoming mail reaches this server without the scanner\'s verdict, so its rules '
			. '(phishing, malformed mail, known spam links) are not being applied. This server\'s own filter '
			. 'still runs on every message.' . $age_note,
			$rebuild);
	}

	// ===================================================================
	// Mail-host identity layer
	// ===================================================================

	private function checkMailHost() {
		$out = array();

		// A site container has no Postfix and so no HELO name. Its public mail
		// host is the relay's, once it has one.
		if (!$this->hasMailServer()) {
			return $this->fronted() && !$this->relayNeeded() ? $this->frontedMailHostResults() : $out;
		}

		$hn = array();
		exec('postconf -h myhostname 2>/dev/null', $hn);
		$myhostname = strtolower(trim(implode('', $hn)));
		$isFqdn = ($myhostname !== '' && strpos($myhostname, '.') !== false
			&& $myhostname !== 'localhost' && $myhostname !== 'localhost.localdomain');

		$out[] = $isFqdn
			? $this->r('mailhost.hostname_set', '', 'mailhost', 'Mail server hostname', self::REQUIRED, self::PASS,
				'Postfix myhostname is a fully-qualified name (' . $myhostname . ').')
			: $this->r('mailhost.hostname_set', '', 'mailhost', 'Mail server hostname', self::REQUIRED, self::FAIL,
				'Postfix myhostname is not a fully-qualified name.',
				'Found: ' . ($myhostname !== '' ? $myhostname : '(empty)'), $this->hostnameFix());

		// Canonical mail host: the configured setting, else myhostname if usable.
		$canonical = $this->mailHostname !== '' ? $this->mailHostname : ($isFqdn ? $myhostname : '');

		if ($this->mailHostname === '') {
			$out[] = $this->r('mailhost.hostname_matches', '', 'mailhost', 'Mail hostname configured', self::RECOMMENDED, self::WARN,
				'No mail hostname is configured for the plugin yet.',
				'Set it at the top of this page so every DNS check has a canonical name to verify against.',
				array('text' => 'Enter your mail server hostname in the Setup form above.'));
		} elseif ($isFqdn && strcasecmp($myhostname, $this->mailHostname) === 0) {
			$out[] = $this->r('mailhost.hostname_matches', '', 'mailhost', 'Mail hostname configured', self::REQUIRED, self::PASS,
				'Postfix myhostname matches the configured mail hostname.');
		} else {
			$out[] = $this->r('mailhost.hostname_matches', '', 'mailhost', 'Mail hostname configured', self::REQUIRED, self::FAIL,
				'Postfix myhostname (' . ($myhostname !== '' ? $myhostname : 'unset')
				. ') does not match the configured mail hostname (' . $this->mailHostname . ').',
				'', $this->hostnameFix());
		}

		// Under a fronted topology the public mail-host identity is the RELAY's:
		// its MX hostname must resolve to its IP and its PTR must name it. The
		// box's own A/PTR rows drop — nothing receives or sends directly from
		// the box, so prescribing its records would re-publish the address the
		// relay exists to hide.
		if ($this->fronted()) {
			foreach ($this->frontedMailHostResults() as $r) { $out[] = $r; }
			return $out;
		}

		// A record for the mail host. The SCOPE carries the hostname these rows
		// are about, so a caller can tell whether the record falls inside a
		// given domain's own zone — the Setup tab uses it to show the row
		// alongside that domain's other DNS instead of leaving it on the Server tab.
		if ($canonical === '') {
			$out[] = $this->r('mailhost.a_record', '', 'mailhost', 'Mail host A record', self::REQUIRED, self::UNKNOWN,
				'Cannot check — no mail hostname is configured yet.');
			$out[] = $this->r('mailhost.a_matches_ip', '', 'mailhost', 'Mail host A record points here', self::REQUIRED, self::UNKNOWN,
				'Cannot check — no mail hostname is configured yet.');
		} else {
			list($aRecords, $aOk) = $this->dns(function () use ($canonical) { return $this->addressesOf($canonical, $this->publicIp); });
			if (!$aOk) {
				$out[] = $this->r('mailhost.a_record', $canonical, 'mailhost', 'Mail host A record', self::REQUIRED, self::UNKNOWN,
					'DNS lookup for ' . $canonical . ' failed — try again.');
				$out[] = $this->r('mailhost.a_matches_ip', $canonical, 'mailhost', 'Mail host A record points here', self::REQUIRED, self::UNKNOWN,
					'DNS lookup for ' . $canonical . ' failed — try again.');
			} elseif (empty($aRecords)) {
				$out[] = $this->r('mailhost.a_record', $canonical, 'mailhost', 'Mail host A record', self::REQUIRED, self::FAIL,
					$canonical . ' has no ' . $this->addressType($this->publicIp) . ' record.', '',
					$this->addressFix($canonical, $this->publicIp));
				$out[] = $this->r('mailhost.a_matches_ip', $canonical, 'mailhost', 'Mail host A record points here', self::REQUIRED, self::FAIL,
					'No ' . $this->addressType($this->publicIp) . ' record to compare against this server.', '',
					$this->addressFix($canonical, $this->publicIp));
			} else {
				$out[] = $this->r('mailhost.a_record', $canonical, 'mailhost', 'Mail host A record', self::REQUIRED, self::PASS,
					$canonical . ' resolves to ' . implode(', ', $aRecords) . '.');
				$out[] = $this->ipMatchResult('mailhost.a_matches_ip', $canonical, 'mailhost', 'Mail host A record points here',
					$aRecords, $canonical . "'s A record");
			}
		}

		// Reverse DNS for the public IP.
		if ($this->publicIp === '') {
			$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Reverse DNS (PTR)', self::REQUIRED, self::UNKNOWN,
				'Cannot check — the server public IP could not be determined.');
		} else {
			list($ptr, $ptrOk) = $this->dns(function () { return DnsResolver::getPtr($this->publicIp); });
			if (!$ptrOk) {
				$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Reverse DNS (PTR)', self::REQUIRED, self::UNKNOWN,
					'Reverse-DNS lookup for ' . $this->publicIp . ' failed — try again.');
			} elseif (empty($ptr)) {
				$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Reverse DNS (PTR)', self::REQUIRED, self::FAIL,
					$this->publicIp . ' has no PTR record.',
					'Reverse DNS is set by whoever owns the IP — for Linode nodes, in the Cloud Manager, not your DNS provider.',
					array('text' => 'In the Linode Cloud Manager, open the Linode for this server, go to the Network tab, '
						. 'and set Reverse DNS (RDNS) for ' . $this->publicIp . ' to '
						. ($canonical !== '' ? $canonical : 'your mail hostname') . '. '
						. 'Linode only accepts a name that already has an ' . $this->addressType($this->publicIp) . ' record pointing back to ' . $this->publicIp . '.'));
			} else {
				$ptrName = strtolower($ptr[0]);
				// FCrDNS: the PTR name should forward-resolve back to the same IP.
				list($fwd, $fwdOk) = $this->dns(function () use ($ptrName) { return $this->addressesOf($ptrName, $this->publicIp); });
				if ($fwdOk && IpAddress::in($this->publicIp, $fwd)) {
					$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Reverse DNS (PTR)', self::REQUIRED, self::PASS,
						$this->publicIp . ' → ' . $ptrName . ', forward-confirmed.');
				} elseif ($fwdOk) {
					$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Reverse DNS (PTR)', self::REQUIRED, self::FAIL,
						'PTR ' . $ptrName . ' does not forward-resolve back to ' . $this->publicIp . ' (broken FCrDNS).',
						'Forward ' . $this->addressType($this->publicIp) . ' record of ' . $ptrName . ': ' . (empty($fwd) ? '(none)' : implode(', ', $fwd)),
						array('text' => 'Make ' . $ptrName . ' resolve (' . $this->addressType($this->publicIp) . ' record) to ' . $this->publicIp . ', or change the PTR.'));
				} else {
					$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Reverse DNS (PTR)', self::REQUIRED, self::UNKNOWN,
						'PTR is ' . $ptrName . ' but the forward lookup failed — try again.');
				}
				// PTR / mail-hostname alignment (recommended).
				if ($canonical !== '') {
					$out[] = (strcasecmp($ptrName, $canonical) === 0)
						? $this->r('mailhost.ptr_matches', '', 'mailhost', 'PTR matches mail hostname', self::RECOMMENDED, self::PASS,
							'Reverse DNS matches the mail hostname.')
						: $this->r('mailhost.ptr_matches', '', 'mailhost', 'PTR matches mail hostname', self::RECOMMENDED, self::WARN,
							'PTR (' . $ptrName . ') differs from the mail hostname (' . $canonical . ').',
							'Aligning HELO name and PTR improves deliverability of forwarded mail.',
							$this->ptrAlignFix($ptrName, $canonical));
				}
			}
		}

		return $out;
	}

	/**
	 * The mail-host identity rows for a fronted deployment: the relay MX
	 * hostname's A record and the relay IP's PTR. Who can act decides the
	 * severity — a fleet slot's records are OPERATOR-published (INFO, no
	 * tenant fix); a self-hosted relay's zone is the tenant's own (REQUIRED,
	 * with the fix).
	 */
	private function frontedMailHostResults() {
		$out = array();
		$t = $this->topology();
		$is_fleet = ($t['mode'] === 'fleet');
		$host = $t['mx_hostname'];
		$relay_ip = $t['public_ip'];

		if ($host === '') {
			$out[] = $this->r('mailhost.a_record', '', 'mailhost', 'Relay MX hostname A record', self::REQUIRED, self::UNKNOWN,
				'The relay\'s MX hostname is not recorded yet.',
				'The hostname is recorded when the relay is provisioned or enrolled. Update the relay from the Relay section on the Server tab, then re-check.');
			return $out;
		}

		list($aRecords, $aOk) = $this->dns(function () use ($host, $relay_ip) { return $this->addressesOf($host, $relay_ip); });
		if (!$aOk) {
			$out[] = $this->r('mailhost.a_record', $host, 'mailhost', 'Relay MX hostname A record', self::REQUIRED, self::UNKNOWN,
				'DNS lookup for ' . $host . ' failed — try again.');
		} elseif (empty($aRecords) || ($relay_ip !== '' && !IpAddress::in($relay_ip, $aRecords))) {
			$resolved = empty($aRecords) ? 'does not resolve' : 'resolves to ' . implode(', ', $aRecords);
			if ($is_fleet) {
				$out[] = $this->r('mailhost.a_record', $host, 'mailhost', 'Relay MX hostname A record', self::RECOMMENDED, self::INFO,
					$host . ' ' . $resolved . ' — the fleet operator\'s DNS is not in place yet.',
					'This record is published by the fleet operator (' . $host . ' → '
					. ($relay_ip !== '' ? $relay_ip : 'the relay IP') . '); no action needed on your side.');
			} else {
				$out[] = $this->r('mailhost.a_record', $host, 'mailhost', 'Relay MX hostname A record', self::REQUIRED, self::FAIL,
					$host . ' ' . $resolved . ', not the relay (' . ($relay_ip !== '' ? $relay_ip : 'IP unknown') . ').', '',
					$this->addressFix($host, $relay_ip, 'YOUR_RELAY_IP'));
			}
		} else {
			$out[] = $this->r('mailhost.a_record', $host, 'mailhost', 'Relay MX hostname A record', self::REQUIRED, self::PASS,
				$host . ' resolves to the relay (' . implode(', ', $aRecords) . ').');
		}

		// Reverse DNS for the relay IP — receiving MTAs judge the relay, not the box.
		if ($relay_ip === '') {
			$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Relay reverse DNS (PTR)', self::REQUIRED, self::UNKNOWN,
				'Cannot check — the relay\'s public IP is not recorded.');
			return $out;
		}
		list($ptr, $ptrOk) = $this->dns(function () use ($relay_ip) { return DnsResolver::getPtr($relay_ip); });
		$ptrName = (!empty($ptr)) ? strtolower(rtrim((string)$ptr[0], '.')) : '';
		if (!$ptrOk) {
			$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Relay reverse DNS (PTR)', self::REQUIRED, self::UNKNOWN,
				'Reverse-DNS lookup for ' . $relay_ip . ' failed — try again.');
		} elseif ($ptrName === $host) {
			$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Relay reverse DNS (PTR)', self::REQUIRED, self::PASS,
				$relay_ip . ' → ' . $ptrName . ' — the relay names itself.');
		} elseif ($is_fleet) {
			$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Relay reverse DNS (PTR)', self::RECOMMENDED, self::INFO,
				$relay_ip . ($ptrName !== '' ? ' → ' . $ptrName : ' has no PTR record')
				. ' — expected ' . $host . '.',
				'The relay\'s reverse DNS is set by the fleet operator; no action needed on your side.');
		} else {
			$out[] = $this->r('mailhost.ptr', '', 'mailhost', 'Relay reverse DNS (PTR)', self::REQUIRED, self::FAIL,
				$relay_ip . ($ptrName !== '' ? ' → ' . $ptrName : ' has no PTR record')
				. ' — receiving servers expect ' . $host . '.',
				'Reverse DNS is set by whoever owns the relay\'s IP — the relay host\'s provider panel, not your DNS zone.',
				array('text' => 'Set Reverse DNS (RDNS) for ' . $relay_ip . ' to ' . $host
					. ' at the relay\'s hosting provider. The provider only accepts it once ' . $host
					. ' has an ' . $this->addressType($relay_ip) . ' record pointing to ' . $relay_ip . '.'));
		}
		return $out;
	}

	// ===================================================================
	// Per-domain DNS layer
	// ===================================================================

	private function checkDomain($domain, $isFocus) {
		$out = array();
		$domain = strtolower(trim($domain));
		$canonical = $this->mailHostname !== '' ? $this->mailHostname : 'your mail hostname';

		// Is the domain registered in the plugin?
		$model = InboundEmailDomain::GetByDomain($domain);

		// An IMAP-source anchor (gmail.com behind a connected account) has no DNS
		// of its own to be wrong: this deployment prescribes nothing for it — no
		// MX/SPF grading, no Direct plan, no machine-sender offer
		// (specs/imap_source_domain_boundaries.md § 3). Every enumerating caller
		// (the Server tab's health run, InboundEmailHealth::checkDomainDns) funnels
		// through here, so this one gate is the skip for all of them — the same
		// verdict CheckDomainSetup reaches in its own loop.
		if ($model && $model->is_imap_source()) {
			return array();
		}
		if ($model && $model->get('ied_is_enabled')) {
			$out[] = $this->r('domain.row', $domain, 'domain', 'Domain registered in the plugin', self::REQUIRED, self::PASS,
				$domain . ' is registered and enabled.');
		} elseif ($model) {
			$out[] = $this->r('domain.row', $domain, 'domain', 'Domain registered in the plugin', self::REQUIRED, self::FAIL,
				$domain . ' is registered but disabled.', '',
				array('text' => 'Enable ' . $domain . ' on the Domains tab.'));
		} else {
			$out[] = $this->r('domain.row', $domain, 'domain', 'Domain registered in the plugin', self::REQUIRED, self::FAIL,
				$domain . ' is not registered as an inbound domain yet.', '',
				array('text' => 'Add ' . $domain . ' with the "Add this domain" button below, or on the Domains tab.',
				      'action' => array('action' => 'add_domain', 'domain' => $domain)));
		}

		// MX — one check covering all four conditions: an MX record exists,
		// its target is not a CNAME, the target resolves, and the target's A
		// record points to the topology's MX host (the relay when fronted,
		// this server when colocated). The first unmet condition wins.
		$fronted = $this->fronted();
		$mx_prescribed = $fronted ? $this->topology()['mx_hostname'] : $canonical;
		list($mx, $mxOk) = $this->dns(function () use ($domain) { return DnsResolver::getMx($domain); });
		if ($this->relayNeeded()) {
			$out[] = $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::FAIL,
				'No relay is set up, so there is nothing for ' . $domain . '\'s MX record to point at.',
				'This site has no mail server of its own and receives mail only through a relay.',
				array('text' => 'Set up a relay in the Relay section. The MX record to publish then shows here.'));
		} elseif ($fronted && $mx_prescribed === '') {
			$out[] = $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::UNKNOWN,
				'The relay\'s MX hostname is not recorded yet, so there is no target to verify against.',
				'The hostname is recorded when the relay is provisioned or enrolled. Update the relay from the Relay section on the Server tab, then re-check.');
		} elseif (!$mxOk) {
			$out[] = $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::UNKNOWN,
				'DNS lookup for ' . $domain . ' MX failed — try again.');
		} elseif (empty($mx)) {
			$out[] = $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::FAIL,
				$domain . ' has no MX record.', '',
				$this->dnsFix('MX', $domain, $mx_prescribed, 10));
		} elseif ($fronted) {
			$out[] = $this->frontedMxResult($domain, strtolower(rtrim($mx[0]['host'], '.')), $mx[0]['pri']);
		} else {
			$out[] = $this->mxResult($domain, strtolower(rtrim($mx[0]['host'], '.')), $mx[0]['pri'], $canonical);
		}

		// Ownership proof (hosted fleet only): the fleet accepts no mail for a
		// domain until its owner proves control by publishing a TXT code. The
		// row behaves like every other DNS row — publish the record, the check
		// goes green (challenges are filed and re-verified automatically).
		if ($this->topology()['mode'] === 'fleet') {
			$out[] = $this->ownershipResult($domain);
		}

		// A protected sending identity (specs/mailbox_outbound_send_protection.md)
		// inverts the correct DNS shape: SPF must NOT authorize the box, DMARC
		// must be strict (p=reject; aspf=s; adkim=s), the DKIM record must match
		// the in-app sealed key's public half (not the on-disk key rspamd signs with), the
		// forwarding subdomain's SPF must authorize whatever sends its mail, and the domain must
		// not be relay-provider-verified. Domains without send protection keep
		// the ambient shape below — see protectedShapeApplies() for why the
		// enforcement flag branches this and the security level does not.
		$protected = $this->protectedShapeApplies($model);

		// SPF — fetch the domain's TXT once; both branches read it.
		list($txt, $txtOk) = $this->dns(function () use ($domain) { return DnsResolver::getTxt($domain); });
		$spf = $txtOk ? $this->extractSpf($txt) : '';
		$spf_count = $txtOk ? $this->spfCount($txt) : 0;

		if ($protected) {
			foreach ($this->protectedShapeResults($model, $domain, $txtOk, $spf, $spf_count) as $r) {
				$out[] = $r;
			}
			// The last step of the ceremony, and the only one that used to leave no
			// trace: send protection means only the sealed key can send as this
			// domain, but an ordinary signing key left on the box can still sign
			// for it. Nothing destroys that key on its own, so nothing but this row
			// ever says it is there.
			$out[] = $this->localSigningKeyResult($domain);
		} else {
			// A domain that asked for the sending lock and reaches the ambient
			// branch is one that has not started signing. Its DNS is prescribed the ordinary way — its mail
			// must keep working while it finishes — but it is NOT finished, and
			// sendProtectionResult() below is where that is said.
			$plan = $this->spfPlan($domain);
			if (!$txtOk) {
				$out[] = $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::UNKNOWN,
					'DNS TXT lookup for ' . $domain . ' failed — try again.');
			} elseif ($spf_count > 1) {
				$out[] = $this->spfDuplicateResult($domain, 'SPF record', $spf_count,
					$plan['prescribe'] === 'none' ? '' : (string)($plan['value'] ?? ''));
			} elseif ($plan['prescribe'] === 'switch_provider') {
				// No record can both authorize this outbound path and keep the
				// box's address out of DNS — the fix is the outbound path itself.
				$out[] = $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::FAIL,
					'Sent mail leaves from this server itself (' . $plan['label'] . ') — no SPF record can '
					. 'authorize that without publishing the address the relay hides.',
					'Under a relay, outbound mail must ride a provider with its own sending range.',
					array('text' => 'Switch the outbound email provider on the Settings page to an API provider '
						. 'with its own sending range (e.g. Mailgun or SES), then re-check.'));
			} elseif ($plan['prescribe'] === 'none' && $spf === '') {
				$out[] = $this->r('domain.spf', $domain, 'domain', 'SPF record', self::RECOMMENDED, self::INFO,
					'Nothing is needed in ' . $domain . '\'s SPF for this site: ' . $plan['note']);
			} elseif ($plan['prescribe'] === 'unknown') {
				$out[] = $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::UNKNOWN,
					'Could not determine ' . $plan['label'] . '\'s SPF mechanism for ' . $domain
					. ' — its API did not answer. Try again.');
			} elseif ($spf === '') {
				$out[] = $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::FAIL,
					$domain . ' has no SPF (v=spf1) record.', '', $this->dnsFix('TXT', $domain, $plan['value']));
			} else {
				$out[] = $this->spfResult($domain, $spf, $plan);
			}

			// DKIM — rows per signing path this domain's mail actually rides
			// (specs/mailbox_provider_dkim.md): this server's rspamd when mail leaves
			// through local Postfix, the outbound provider's own records when
			// composed mail rides its API. A locally generated key is never
			// prescribed for a path it doesn't sign.
			$dkim_plan = $this->dkimPlan();
			if ($dkim_plan['local']) {
				// This server's rspamd signs what this box submits itself. One check
				// covering both that a signing key exists on this server and
				// that the matching record is published in DNS; the first unmet
				// condition wins.
				$localKey = $this->readDkimKey(self::localSigningKeyPath($domain));
				if ($localKey === '') {
					$out[] = $this->r('domain.dkim', $domain, 'domain', 'DKIM record', self::RECOMMENDED, self::WARN,
						'No DKIM key has been generated for ' . $domain . ' on this server.',
						'Forwarding works without DKIM; generating a key improves outbound deliverability. '
						. 'The command below generates the key, has this server sign with it, and prints the DNS record to publish.',
						$this->dkimFix($domain));
				} else {
					$out[] = $this->dkimResult($domain, $localKey);
				}
			}
			if ($dkim_plan['provider']) {
				$id_base = $dkim_plan['local'] ? 'domain.dkim_provider' : 'domain.dkim';
				foreach ($this->providerDkimRows($dkim_plan['class'], $dkim_plan['label'], $domain, $id_base) as $r) {
					$out[] = $r;
				}
			}

			// DMARC
			$hasDmarc = false;
			list($dmarcTxt, $dmarcOk) = $this->dns(function () use ($domain) {
				return DnsResolver::getTxt('_dmarc.' . $domain);
			});
			if (!$dmarcOk) {
				$out[] = $this->r('domain.dmarc', $domain, 'domain', 'DMARC record', self::RECOMMENDED, self::UNKNOWN,
					'DNS lookup for _dmarc.' . $domain . ' failed — try again.');
			} else {
				foreach ($dmarcTxt as $t) { if (stripos($t, 'v=DMARC1') === 0) { $hasDmarc = true; break; } }
				if ($hasDmarc) {
					$out[] = $this->r('domain.dmarc', $domain, 'domain', 'DMARC record', self::RECOMMENDED, self::PASS,
						'A DMARC record is published.');
				} else {
					list($dmarcSeed, , $dmarcAt) = $this->dmarcSeed($domain, '');
					list($dmarcFix, ) = $this->dmarcFolded($domain, false, '');
					$out[] = $dmarcSeed !== ''
						? $this->r('domain.dmarc', $domain, 'domain', 'DMARC record', self::RECOMMENDED, self::WARN,
							$domain . ' has no DMARC record of its own; it follows the one on ' . $dmarcAt . '.',
							'A record of its own, carrying the same policy, brings this domain\'s delivery reports here.',
							$this->dnsFix('TXT', '_dmarc.' . $domain, $dmarcFix))
						: $this->r('domain.dmarc', $domain, 'domain', 'DMARC record', self::RECOMMENDED, self::WARN,
							$domain . ' has no DMARC record.',
							'DMARC is optional but recommended once SPF and DKIM pass.',
							$this->dnsFix('TXT', '_dmarc.' . $domain, self::foldDmarc($domain, false, '')));
				}
			}

			// Aggregate reports arriving (specs/deliverability_report_ingest.md
			// § Surfaces). A DMARC record whose rua address is wrong looks
			// identical to a correct one in DNS; reports actually showing up
			// is the only proof it works, so the proof sits beside the record.
			// Reports already here are shown whatever DNS answers today: a
			// lookup that timed out must not hide the way to the reports page.
			if ($model && $model->key) {
				$reportsRow = $this->deliverabilityReportsResult($domain, $model, $dmarcOk && $hasDmarc);
				if ($reportsRow !== null) {
					$out[] = $reportsRow;
				}
			}
		}

		// Joinery Direct — the domain's cross-site records (SRV endpoint and
		// signing key), peers of DKIM in kind. Deliberately OPTIONAL and never
		// worse than INFO: a domain that publishes nothing keeps receiving
		// over SMTP unchanged, and the messenger says so at pick time — so
		// absence is a feature not yet finished, not a fault, and must not put
		// a "needs attention" banner on a working mailbox.
		if ($model && $model->get('ied_is_enabled')) {
			$direct_row = $this->directResult($domain);
			if ($direct_row !== null) {
				$out[] = $direct_row;
			}
		}

		// Is the sending lock actually finished? Emitted for every domain that
		// asked for it (or has it on) in both branches above, because the
		// question is the same either way and the answer is what makes the
		// add-on mean what it says. A domain that never asked is not judged,
		// unless a lock that was switched off left records that reject its mail.
		if ($model) {
			$rejecting = $this->ownMailRejected($domain, $model, $out);
			if ($rejecting || $model->send_lock_requested() || $model->is_protected_identity()) {
				$out[] = $this->sendProtectionResult($domain, $model, $rejecting);
			}
		}

		// The one check DNS cannot answer: does real mail from this domain pass
		// at a receiver? A button sends one fixed message to the probe mailbox
		// (MailTestProbe); a protected domain's goes through this session's
		// compose path, as all its mail must.
		if ($model && $model->get('ied_is_enabled')) {
			$out[] = $this->r('domain.test_message', $domain, 'domain', 'Test message to a receiver', self::RECOMMENDED, self::INFO,
				'Send one test message from ' . $domain . ' to the probe mailbox, whose receiver records its SPF, DKIM and DMARC verdicts.',
				'The message is fixed; its subject carries a code that finds it at the receiver. At most one every ten minutes per domain.',
				array('action' => array('action' => 'send_test_message', 'domain' => $domain, 'label' => 'Send test message')), false);
		}

		// Unsealed mail on a protected domain (specs/mailbox_protection_ceremony.md
		// § 3). Two states wear the same "not sealed yet" flag and mean opposite
		// things, so they are counted and reported separately:
		//
		//   converging — the holder has a vault, so the next sealing pass will
		//                seal it. Normal, temporary, and not a failure: every
		//                message is briefly unsealed between arriving and being
		//                sealed, and a red card in that window cries wolf.
		//   blocked    — no holder with a vault, so no pass can ever seal it.
		//                THAT is the silent degradation this row exists to catch.
		//
		// The old row asserted the blocked cause for every unsealed message
		// without testing it, which made the common case both loud and wrong.
		//
		// The row covers a domain that seals AND a Standard domain carrying a
		// mailbox that seals on its own (specs/mailbox_connect_flow.md § D) —
		// otherwise a pulled-in Private mailbox's stuck backlog would go
		// unreported on the tab operators actually look at.
		if ($model && ($model->seals_content()
				|| InboundEmailAlias::domainHasSealingMailbox(intval($model->key)))) {
			$pending    = 0;
			$converging = 0;
			$blocked    = 0;
			$blocked_addresses = array();
			$blocked_causes    = array();   // one human phrase per distinct cause
			$blocked_catchall  = false;     // at least one ownerless catch-all message
			$blocked_novault   = false;     // at least one owner without a vault
			$converging_oldest = null;      // earliest arrival still waiting to seal
			$copies     = 0;                // sealed, but a pass had to leave the raw copy
			$copy_ids   = array();
			$files      = 0;                // sealed, but not every attachment could be
			$file_ids   = array();
			$moves      = 0;                // in the clear still: the move to Fortress failed
			$move_ids   = array();
			$stays      = 0;                // at Private still, sealed: the same
			$stay_ids   = array();
			$kept_plain = 0;                // the same, and their owner keeps them as they are
			$kept_sealed = 0;
			$moved      = 0;                // at Fortress, but the raw copy would not go
			$moved_ids  = array();
			$moving     = 0;                // at Fortress, waiting for its owner's window
			$attempts   = 0;                // send attempts recorded before the raise
			$counted    = false;
			try {
				$db = DbConnector::get_instance()->get_db_link();
				// A pending-parse row is sealed, in the other form: the relay
				// sealed the whole raw message to the owner's vault public key
				// before this deployment saw it, and the per-field seal happens
				// when DeferredIngest parses it at the next unlock. Counting it
				// as unsealed reports the safest arrival path as a failure.
				// Only rows whose MAILBOX seals: a Standard mailbox's plaintext is
				// correct, not backlog, and counting it would report a stuck seal
				// that nothing is trying to perform. A message in Trash is owed the
				// seal like any other; it is parsed only once it is restored.
				$failed = MailboxFortressLevel::notMovedSql('m', 'a', 'd', false);
				$kept = MailboxFortressLevel::notMovedSql('m', 'a', 'd', true);
				$copy_left = 'NOT ' . $failed . ' AND ' . mailbox_protection_plain_raw_sql('m')
					. ' AND m.iem_pending_parse = false AND m.iem_seal_attempt_time IS NOT NULL';
				$file_left = 'NOT ' . $failed . ' AND ' . mailbox_protection_plain_files_sql('m') . ' AND NOT ' . mailbox_protection_plain_raw_sql('m')
					. ' AND m.iem_pending_parse = false AND m.iem_seal_attempt_time IS NOT NULL';
				$copy_stays = mailbox_protection_plain_raw_sql('m') . ' AND ' . InboundEmailMessage::mailKeySql('m.iem_sealed_key');
				$not_moved = $failed . ' AND ' . mailbox_protection_unsealed_sql('m');
				$stayed = $failed . ' AND NOT ' . mailbox_protection_unsealed_sql('m');
				$few_ids = function (string $where): string {
					return "ARRAY_TO_STRING((ARRAY_AGG(m.iem_inbound_email_message_id ORDER BY m.iem_inbound_email_message_id)
					            FILTER (WHERE " . $where . "))[1:5], ',')";
				};
				$stmt = $db->prepare(
					"SELECT m.iem_iea_inbound_email_alias_id AS alias_id,
					        COUNT(*) FILTER (WHERE " . mailbox_protection_unsealed_sql('m') . ") AS unsealed,
					        COUNT(*) FILTER (WHERE m.iem_pending_parse = true AND m.iem_delete_time IS NULL) AS pending,
					        MIN(m.iem_received_time) FILTER (WHERE " . mailbox_protection_unsealed_sql('m') . ") AS oldest_unsealed,
					        COUNT(*) FILTER (WHERE " . $copy_left . ' AND NOT ' . InboundEmailMessage::mailKeySql('m.iem_sealed_key') . ") AS copies,
					        " . $few_ids($copy_left . ' AND NOT ' . InboundEmailMessage::mailKeySql('m.iem_sealed_key')) . " AS copy_ids,
					        COUNT(*) FILTER (WHERE " . $file_left . ") AS files,
					        " . $few_ids($file_left) . " AS file_ids,
					        COUNT(*) FILTER (WHERE " . $copy_stays . ") AS moved,
					        " . $few_ids($copy_stays) . " AS moved_ids,
					        COUNT(*) FILTER (WHERE " . $not_moved . ") AS moves,
					        " . $few_ids($not_moved) . " AS move_ids,
					        COUNT(*) FILTER (WHERE " . $stayed . ") AS stays,
					        " . $few_ids($stayed) . " AS stay_ids
					   FROM iem_inbound_email_messages m
					   " . mailbox_protection_posture_join() . "
					  WHERE m.iem_ied_inbound_email_domain_id = ?
					    AND " . mailbox_protection_seals_sql() . "
					    AND NOT " . $kept . "
					  GROUP BY m.iem_iea_inbound_email_alias_id");
				$stmt->execute(array(intval($model->key)));
				$q = $db->prepare('SELECT COUNT(*) FILTER (WHERE ' . mailbox_protection_unsealed_sql('m') . ') AS plain, COUNT(*) AS n
					FROM iem_inbound_email_messages m ' . mailbox_protection_posture_join() . '
					WHERE m.iem_ied_inbound_email_domain_id = ? AND ' . $kept);
				$q->execute(array(intval($model->key)));
				$as_it_is = $q->fetch(PDO::FETCH_ASSOC);
				$kept_plain = intval($as_it_is['plain']);
				$kept_sealed = intval($as_it_is['n']) - $kept_plain;

				require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
				require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
				require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
				require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
				foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $group) {
					$pending += intval($group['pending']);
					$stays += intval($group['stays']);
					$stay_ids = array_merge($stay_ids, array_filter(explode(',', (string)$group['stay_ids'])));
					$n = intval($group['unsealed']);
					if ($n === 0) {
						continue;
					}
					// Sealing needs only the holder's PUBLIC key, so a mailbox
					// with one holder who has a vault is always sealable.
					// Same resolution the sealing pass uses, so this row can never
					// claim a message is stuck that the pass would actually seal:
					// a mailbox's single owner, or the DOMAIN owner for mail that
					// belongs to no mailbox (specs/mailbox_unmatched_sealing.md).
					$alias_id = intval($group['alias_id']);
					$owner_id = InboundEmailMessage::sealOwnerUserId($alias_id ?: null, intval($model->key));
					// The vault this mailbox seals to: the mail vault at Fortress,
					// the server vault at Private (InboundEmailMessage::sealScopeFor).
					$seal_scope = InboundEmailMessage::sealScopeFor($alias_id ?: null, intval($model->key));
					if ($owner_id !== null && InboundEmailMessage::loadSealVault($owner_id, $seal_scope) !== null) {
						$converging += $n;
						$copies += intval($group['copies']);
						$copy_ids = array_merge($copy_ids, array_filter(explode(',', (string)$group['copy_ids'])));
						$files += intval($group['files']);
						$file_ids = array_merge($file_ids, array_filter(explode(',', (string)$group['file_ids'])));
						$moves += intval($group['moves']);
						$move_ids = array_merge($move_ids, array_filter(explode(',', (string)$group['move_ids'])));
						$moved += intval($group['moved']);
						$moved_ids = array_merge($moved_ids, array_filter(explode(',', (string)$group['moved_ids'])));
						if ($seal_scope === InboundEmailMessage::SEAL_SCOPE_FORTRESS) {
							$moving += $n - intval($group['copies']) - intval($group['files']) - intval($group['moves']) - intval($group['moved']);
						}
						$oldest = (string)($group['oldest_unsealed'] ?? '');
						if ($oldest !== '' && ($converging_oldest === null || $oldest < $converging_oldest)) {
							$converging_oldest = $oldest;
						}
						continue;
					}
					$blocked += $n;

					// Name the cause, not just the count. The three ways a message
					// ends up unsealable need three different fixes, and the row is
					// useless if it cannot say which one applies.
					if ($alias_id === 0) {
						// No mailbox: the catch-all accepted mail for an address
						// nobody created. That mail seals to the DOMAIN owner, so
						// reaching here means the domain has no owner, or theirs
						// has no vault. "Create a mailbox for that address" was
						// never the fix — you cannot create one per stranger.
						$to = $this->unaliasedRecipients(intval($model->key));
						$domain_owner = InboundEmailMessage::domainOwnerUserId(intval($model->key));
						$why = ($domain_owner === null)
							? 'belongs to no mailbox, and this domain has no owner to seal it to'
							: 'belongs to no mailbox, and this domain\'s owner has no vault';
						$blocked_causes[] = array('n' => $n,
							'text' => 'addressed to ' . ($to !== '' ? $to : 'an address with no mailbox')
								. ' (' . $why . ')');
						$blocked_catchall = true;
						continue;
					}

					$address = '';
					try {
						$alias = new InboundEmailAlias($alias_id, TRUE);
						if ($alias->key) {
							$address = (string)$alias->get_full_address();
							$blocked_addresses[] = $address;
						}
					} catch (\Throwable $e) {
						// Name unavailable — the count and cause still tell the story.
					}
					// Every cause phrase starts the same way so they read alike
					// whether shown alone or in a list.
					$where = $address !== '' ? 'addressed to ' . $address : 'addressed to mailbox #' . $alias_id;

					$holders = InboundEmailMailboxGrant::user_ids_for_alias($alias_id);
					if (count($holders) === 0) {
						$blocked_causes[] = array('n' => $n, 'text' => $where . ' (that mailbox has no owner)');
					} elseif (count($holders) > 1) {
						$blocked_causes[] = array('n' => $n, 'text' => $where . ' (that mailbox has '
							. count($holders) . ' owners, so there is no single key to seal to)');
					} else {
						$blocked_causes[] = array('n' => $n,
							'text' => $where . ($seal_scope === UserEncryptionVault::SCOPE_USER
								? ' (its owner has not set up a vault)'
								: ' (its owner has not unlocked their vault in the mailbox yet)'));
						$blocked_novault = true;
					}
				}
				$attempts = mailbox_protection_attempt_backlog_count(intval($model->key));
				$counted = true;
			} catch (\Throwable $e) {
				// Count unavailable — say nothing rather than fabricate a verdict.
			}

			if ($blocked > 0) {
				$noun = $blocked === 1 ? 'message is' : 'messages are';
				// One cause covering everything already has its count in the lead
				// sentence, so repeating it reads like two different numbers.
				if (count($blocked_causes) === 1) {
					$detail = ': ' . ($blocked === 1 ? '' : 'all ') . $blocked_causes[0]['text'] . '.';
				} elseif ($blocked_causes) {
					$parts = array();
					foreach ($blocked_causes as $cause) {
						$parts[] = $cause['n'] . ' ' . $cause['text'];
					}
					$detail = ': ' . implode('; ', $parts) . '.';
				} else {
					$detail = '.';
				}

				// The fix depends on the cause, so name the one that applies
				// rather than offering all three every time.
				if ($blocked_catchall && !$blocked_novault && count($blocked_causes) === 1) {
					$action = 'Give this domain an owner who has a vault. Mail that arrives for an '
						. 'address you have not created belongs to no mailbox, so it seals to the '
						. 'domain\'s owner instead — one key covers every such address, and you never '
						. 'have to create a mailbox per address. Set the owner in the domain editor, '
						. 'then run the sealing pass to converge what is already stored.';
				} elseif ($blocked_catchall) {
					$action = 'Each line above needs its own fix: give this domain an owner with a '
						. 'vault (that is who mail with no mailbox seals to), give a mailbox exactly '
						. 'one owner, or have that owner set up a vault on their security page. The '
						. 'sealing pass converges what it can from the domain editor afterwards.';
				} else {
					$action = 'Give the mailbox exactly one owner and have them set up a vault '
						. 'on their security page. The sealing pass converges the backlog from the '
						. 'domain editor once it can.';
				}

				$out[] = $this->r('domain.sealed_backlog', $domain, 'domain', 'Mail sealed at rest',
					self::REQUIRED, self::FAIL,
					$blocked . ' ' . $noun . ' stored unencrypted on this domain and cannot be sealed'
					. $detail,
					'Sealing needs one owner\'s vault public key. Mail in a mailbox seals to that '
					. 'mailbox\'s single owner; mail that belongs to no mailbox seals to the domain\'s '
					. 'owner. A message has no key to seal to when its mailbox has no owner or more '
					. 'than one, when that owner has no vault, or when the domain itself has no owner. '
					. 'Those messages stay readable on the server, which is the one thing this '
					. 'security level exists to prevent.',
					array('text' => $action));
			} elseif ($copies + $files + $moves + $stays + $moved > 0) {
				// Tried, and left: another pass alone may not change that, so it is
				// not reported as mail that waits for one.
				$which = function (int $n, array $ids): string {
					$ids = array_slice($ids, 0, 5);
					return ($n === 1 ? 'The message is number ' : 'The messages are numbers ') . implode(', ', $ids)
						. ($n > count($ids) ? ' and ' . ($n - count($ids)) . ' more' : '') . '. The error log has the reason for each.';
				};
				$rest = $converging - $copies - $files - $moves - $moved - $moving;
				$summary = $detail = $action = array();
				if ($copies > 0) {
					$summary[] = $copies . ($copies === 1 ? ' sealed message still has its' : ' sealed messages still have their')
						. ' original copy stored unencrypted, because the sealing pass had to leave it.';
					$detail[] = 'The pass takes the attachments out of that copy, then deletes it; one that may be cut short, or '
						. 'cannot be taken apart, it seals as it is. It leaves a copy that it cannot read or delete. It also leaves '
						. 'one it would seal as it is when the message was sealed earlier, because that takes the vault of the '
						. 'mailbox\'s owner, unlocked. ' . $which($copies, $copy_ids);
					$action[] = 'Unlock your vault if this is your mailbox, then open the domain editor to run the pass again. A copy '
						. 'that is still left goes when its message is deleted for good.';
				}
				if ($files > 0) {
					$summary[] = $files . ($files === 1 ? ' sealed message still has' : ' sealed messages still have')
						. ' an attachment stored unencrypted, because the sealing pass could not read or replace its file.';
					$detail[] = 'The text of such a message is sealed, and so are its other attachments. '
						. $which($files, $file_ids);
					$action[] = 'Put right what the error log says, then open the domain editor to run the pass again.';
				}
				if ($moves > 0) {
					$summary[] = $moves . ($moves === 1 ? ' message is' : ' messages are')
						. ' still stored unencrypted, because the move to Fortress did not work for ' . ($moves === 1 ? 'it.' : 'them.');
				}
				if ($stays > 0) {
					$summary[] = $stays . ($stays === 1 ? ' message is' : ' messages are')
						. ' still sealed at Private, because the move to Fortress did not work for ' . ($stays === 1 ? 'it.' : 'them.');
				}
				if ($moves + $stays > 0) {
					$ids = array_merge($move_ids, $stay_ids);
					sort($ids, SORT_NUMERIC);
					$detail[] = 'A message moves whole or stays as it was. It stays when an attachment or its original copy cannot be '
						. 'read, or when that copy may be cut short. ' . $which($moves + $stays, $ids);
					$action[] = 'The move is tried again, an hour or more later, while the owner has the mailbox open and the vault '
						. 'unlocked. A message whose original copy is cut short cannot move: its owner can keep it as it is, on this '
						. 'domain\'s page, or delete it for good.';
				}
				if ($moved > 0) {
					$summary[] = $moved . ($moved === 1 ? ' message that moved to Fortress still has its' : ' messages that moved to Fortress still have their')
						. ' original copy stored unencrypted, because it could not be deleted.';
					$detail[] = 'The move deletes that copy last, once everything in it is sealed. ' . $which($moved, $moved_ids);
					$action[] = 'Deleting the copy is tried again while the owner has the mailbox open and the vault unlocked.';
				}
				if ($rest > 0) {
					$summary[] = $rest . ' more ' . ($rest === 1 ? 'message is' : 'messages are') . ' waiting for the sealing pass.';
				}
				if ($moving > 0) {
					$summary[] = $moving . ' more ' . ($moving === 1 ? 'message is' : 'messages are') . ' waiting to move to Fortress.';
				}
				$out[] = $this->r('domain.sealed_backlog', $domain, 'domain', 'Mail sealed at rest',
					self::RECOMMENDED, self::WARN, implode(' ', $summary), implode(' ', $detail), array('text' => implode(' ', $action)));
			} elseif ($converging > 0) {
				// Waiting to seal is the NORMAL in-between state, not a problem:
				// mail seals as it arrives, and a backlog appears only after a
				// raise or a change that made previously-unsealable mail sealable.
				// Reporting it as a warning puts a "needs attention" banner in
				// front of someone whose mailbox is working exactly as designed.
				//
				// It does become a real issue if nobody ever drains it: there is
				// no scheduled sealing task, so a backlog only moves when an
				// operator opens the domain editor. Mail still sitting in plaintext
				// a day later means that has not happened, and on a sealing domain
				// that is worth interrupting someone for.
				$stale = ($converging_oldest !== null
					&& strtotime($converging_oldest . ' UTC') < time() - self::SEALING_BACKLOG_STALE_SECONDS);
				$noun = $converging === 1 ? 'message is' : 'messages are';
				// Fortress mail waits for no pass: it moves in its owner's window.
				$for = $moving === 0 ? 'for the sealing pass'
					: ($moving === $converging ? 'to move to Fortress' : 'for the sealing pass, or to move to Fortress');
				$detail = $action = array();
				if ($moving < $converging) {
					$detail[] = 'Every message is briefly unsealed between arriving and being sealed. The owner '
						. 'has a vault, so these will seal — they are stored as plaintext until they do. '
						. 'Nothing seals them on a timer, so the pass runs when the editor is opened.';
					$action[] = 'Open the domain editor, or the mailbox\'s own when only that mailbox is '
						. 'Private, to run the pass.';
				}
				if ($moving > 0) {
					$detail[] = 'Mail stored before its mailbox was raised to Fortress is stored as plaintext until it moves '
						. 'to its owner\'s key.';
					$action[] = 'It moves while the owner has the mailbox open and the vault unlocked.';
				}
				$out[] = $this->r('domain.sealed_backlog', $domain, 'domain', 'Mail sealed at rest',
					$stale ? self::RECOMMENDED : self::OPTIONAL,
					$stale ? self::WARN : self::INFO,
					$stale
						? $converging . ' ' . $noun . ' still stored unencrypted, waiting ' . $for
							. ' since ' . substr((string)$converging_oldest, 0, 16) . ' UTC.'
						: $converging . ' ' . $noun . ' waiting ' . $for . '.',
					implode(' ', $detail), array('text' => implode(' ', $action)));
			} elseif ($attempts > 0) {
				// None is ever briefly unsealed, as a message is: a mailbox that
				// seals records its attempts sealed. These are from before.
				$out[] = $this->r('domain.sealed_backlog', $domain, 'domain', 'Mail sealed at rest',
					self::RECOMMENDED, self::WARN,
					($attempts === 1 ? '1 record of a sent message is' : $attempts . ' records of sent messages are')
						. ' still stored unencrypted, waiting for the sealing pass.',
					'The platform keeps a record of every message sent or forwarded from a mailbox, with whom '
					. 'it went to. These were made while the mailbox was Standard. Nothing seals them on a '
					. 'timer, so the pass runs when the editor is opened.',
					array('text' => 'Open the domain editor, or the mailbox\'s own when only that mailbox is '
						. 'Private, to run the pass.'));
			} elseif ($counted) {
				$kept_now = $kept_plain + $kept_sealed;
				$how = array_filter(array($kept_plain > 0 ? $kept_plain . ' stored unencrypted' : '',
					$kept_sealed > 0 ? $kept_sealed . ' sealed at Private' : ''));
				$out[] = $this->r('domain.sealed_backlog', $domain, 'domain', 'Mail sealed at rest',
					self::REQUIRED, self::PASS,
					($kept_now === 0 ? 'Every stored message on this protected domain is sealed.'
						: $kept_now . ($kept_now === 1 ? ' message is' : ' messages are') . ' kept at an older level, as '
							. ($kept_now === 1 ? 'its' : 'their') . ' owner chose: ' . implode(' and ', $how) . '. Every other stored '
							. 'message on this protected domain is sealed.')
					. ($pending > 0
						? ' ' . $pending . ' arrived through the relay and open at your next vault unlock.'
						: ''));
			}
		}

		// Sealed leftovers on a domain that no longer seals
		// (specs/mailbox_lowering_unseal.md § 7): safe but not yet converged —
		// each row unseals from its own reader's next unlocked session, so this
		// stays INFO, never a failure.
		// "No longer seals" is asked per MAILBOX (specs/mailbox_connect_flow.md
		// § D): a mailbox that still seals is doing exactly what it should, and
		// counting its rows here would nag about protection nobody lowered.
		if ($model) {
			$leftover = 0;
			try {
				$db = DbConnector::get_instance()->get_db_link();
				$stmt = $db->prepare(
					"SELECT COUNT(*) FROM iem_inbound_email_messages m
					 " . mailbox_protection_posture_join() . "
					 WHERE m.iem_ied_inbound_email_domain_id = ?
					   AND NOT (" . mailbox_protection_seals_sql() . ")
					   AND (m.iem_content_sealed = true OR m.iem_pending_parse = true)
					   AND m.iem_delete_time IS NULL");
				$stmt->execute(array(intval($model->key)));
				$leftover = intval($stmt->fetchColumn());
			} catch (\Throwable $e) {
				$leftover = 0; // count unavailable — say nothing rather than fabricate
			}
			if ($leftover > 0) {
				$out[] = $this->r('domain.unseal_leftovers', $domain, 'domain', 'Sealed leftovers',
					self::INFO, self::INFO,
					$leftover . ' message(s) remain sealed from an earlier protection level.',
					'They unseal automatically the next time their readers open the mailbox with '
					. 'an unlocked vault; until then reading them takes an unlock.');
			}
		}

		// mydestination conflict
		$md = array();
		exec('postconf -h mydestination 2>/dev/null', $md);
		$mdLine = implode(' ', $md);
		$inMyDest = false;
		foreach (preg_split('/[\s,]+/', $mdLine) as $tok) {
			if (strcasecmp(trim($tok), $domain) === 0) { $inMyDest = true; break; }
		}
		$out[] = $inMyDest
			? $this->r('domain.mydestination', $domain, 'domain', 'No mydestination conflict', self::REQUIRED, self::FAIL,
				$domain . ' is in Postfix mydestination — this outranks virtual delivery and breaks inbound mail.',
				'', $this->installerFix())
			: $this->r('domain.mydestination', $domain, 'domain', 'No mydestination conflict', self::REQUIRED, self::PASS,
				$domain . ' is not in Postfix mydestination.');

		// The machine's own mail to root, on the one domain it is addressed to.
		foreach ($this->ownMailRows($domain, $model) as $r) { $out[] = $r; }

		// Automated mail identity — the machine sender
		// (specs/mailbox_machine_sender_card.md). Rows appear only where the
		// site's system mail actually lives, so nine hosted domains never get
		// nine nag cards.
		foreach ($this->machineSenderRows($domain, $model) as $r) { $out[] = $r; }

		return $out;
	}

	// ===================================================================
	// Automated mail identity (machine sender)
	// ===================================================================

	/**
	 * The machine sending domain for $parent when the machine sender is ON —
	 * defaultemail's domain is a proper subdomain of $parent — or '' when it
	 * is not. On/off is DERIVED from defaultemail, never a stored toggle: the
	 * setting that controls where system mail sends from IS the switch, so
	 * this answer can never disagree with what actually happens at send time.
	 */
	public function machineSenderDomainFor(string $parent): string {
		require_once(PathHelper::getIncludePath('includes/MailIdentityGuard.php'));
		$from_domain = MailIdentityGuard::domainOf(trim((string)$this->settings->get_setting('defaultemail')));
		$from_domain = rtrim($from_domain, '.');
		$parent = strtolower(rtrim(trim($parent), '.'));
		if ($from_domain === '' || $parent === '' || $from_domain === $parent) {
			return '';
		}
		return (substr($from_domain, -(strlen($parent) + 1)) === '.' . $parent) ? $from_domain : '';
	}

	/**
	 * The readiness rows for the machine sender ceremony: provider
	 * registration, DKIM, and SPF for mail.$parent — checked before
	 * defaultemail has flipped, so the ceremony can gate its final step on
	 * them. The ceremony holds no state of its own; these rows ARE the
	 * resume-after-reload story (the subdomain is fixed to mail.$parent, so
	 * mid-flight progress is re-derived by probing, never stored).
	 */
	public function machineSenderReadiness(string $parent): array {
		$parent = strtolower(rtrim(trim($parent), '.'));
		return $this->machineSenderCheckRows($parent, 'mail.' . $parent, false, '');
	}

	/**
	 * The card rows for one domain. Three states:
	 *   - ON (defaultemail on a proper subdomain of $domain): the sub-checks,
	 *     REQUIRED — on-but-misconfigured is red.
	 *   - system mail sends as this bare domain: the incident row (red) when
	 *     transactionalSendBlocker() reports it can never send, else the
	 *     grey off-state offer. Suppressed when $domain is itself a subdomain
	 *     of another registered domain — the parent's card owns the question.
	 *   - unrelated domain: no rows.
	 */
	/**
	 * For a test: the domain this machine's own mail is addressed to, in place
	 * of asking Postfix. Null asks Postfix.
	 */
	public static $own_mail_domain_for_test = null;

	/**
	 * The domain Postfix puts after a bare account name: where mail a scheduled
	 * job or a system notice sends to "root" is addressed. Its myorigin, read
	 * expanded; Debian's default is a file holding the name. '' when unknown.
	 */
	private function ownMailDomain(): string {
		if (self::$own_mail_domain_for_test !== null) {
			return strtolower(trim((string)self::$own_mail_domain_for_test));
		}
		$o = array();
		exec('postconf -x -h myorigin 2>/dev/null', $o);
		$v = trim(implode('', $o));
		if ($v !== '' && $v[0] === '/') {
			$v = is_readable($v) ? trim((string)file_get_contents($v)) : '';
		}
		return strtolower($v);
	}

	/**
	 * The "This server's own mail" row: whether mail the machine itself sends to
	 * root (scheduled jobs, system notices) has anywhere to go. Shown only for
	 * the domain that mail is addressed to, on a site with its own mail server.
	 *
	 * It passes when a root mailbox keeps the mail or forwards to an address
	 * that has confirmed, or, with no root mailbox, when the domain keeps or
	 * forwards mail for addresses nobody created
	 * (InboundEmailDomain::unmatched_policy()). Otherwise the mail is refused,
	 * thrown away or accepted and sent nowhere, and the row says which. Reads
	 * only: nothing is asked to confirm from here.
	 *
	 * @return array zero or one check row
	 */
	private function ownMailRows($domain, $model): array {
		if (!$model || !$model->get('ied_is_enabled')) {
			return array();
		}
		if (self::$own_mail_domain_for_test === null && !$this->hasMailServer()) {
			return array();
		}
		if ($this->ownMailDomain() !== $domain) {
			return array();
		}
		$label = 'This server\'s own mail';
		$what = 'Mail this server sends to root (scheduled jobs, system notices) ';
		$row = function ($status, $summary, $fix = null) use ($domain, $label, $what) {
			return array($this->r('domain.own_mail', $domain, 'domain', $label, self::RECOMMENDED, $status, $what . $summary, '', $fix));
		};
		$unconfirmed = 'is accepted and sent nowhere until the forwarding address confirms.';

		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_forward_destinations_class.php'));
		list($root) = InboundEmailAlias::resolveRecipient(intval($model->key), 'root');
		if ($root) {
			if ((string)$root->get('iea_delivery_mode') !== InboundEmailAlias::MODE_FORWARD || !$root->forwarding_offered()) {
				return $row(self::PASS, 'is kept in the root mailbox.');
			}
			foreach ($root->get_destinations_array() as $dest) {
				$dest = strtolower(trim((string)$dest));
				$known = $dest === '' ? null : InboundForwardDestination::find(intval($model->key), intval($root->key), $dest);
				if ($known && $known->is_confirmed()) {
					return $row(self::PASS, 'is forwarded by the root mailbox.');
				}
			}
			return $row(self::WARN, $unconfirmed, array(
				'text' => 'Open the root mailbox and send its forwarding address the confirmation again, or have it keep a copy.',
				'link' => array('url' => '/plugins/mailbox/admin/admin_mailbox_alias?iea_inbound_email_alias_id=' . intval($root->key), 'label' => 'Open the root mailbox')));
		}

		$add_root = array(
			'text' => 'Add a mailbox named root on ' . $domain . ' and give yourself access, or have the domain keep mail for addresses nobody created (Catch-All Mode: Store).',
			'link' => array('url' => '/plugins/mailbox/admin/admin_mailbox_alias?domain_id=' . intval($model->key), 'label' => 'Add a root mailbox'));
		switch ($model->unmatched_policy()) {
			case InboundEmailDomain::UNMATCHED_STORE:
				return $row(self::PASS, 'is kept with the domain\'s other mail for addresses nobody created.');
			case InboundEmailDomain::UNMATCHED_FORWARD:
				return $row(self::PASS, 'is forwarded to the domain\'s catch-all address.');
			case InboundEmailDomain::UNMATCHED_FORWARD_UNCONFIRMED:
				return $row(self::WARN, $unconfirmed, array(
					'text' => 'Open the domain and send its catch-all address the confirmation again.',
					'link' => array('url' => '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . intval($model->key), 'label' => 'Open the domain')));
			case InboundEmailDomain::UNMATCHED_REFUSE:
				return $row(self::WARN, 'is refused: there is no root mailbox on ' . $domain . ' and the domain refuses addresses it does not have.', $add_root);
			default:
				return $row(self::WARN, 'is accepted and thrown away: there is no root mailbox on ' . $domain . '.', $add_root);
		}
	}

	private function machineSenderRows($domain, $model): array {
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		$default_from = trim((string)$this->settings->get_setting('defaultemail'));
		$from_domain  = MailIdentityGuard::domainOf($default_from);

		$machine = $this->machineSenderDomainFor($domain);
		if ($machine !== '') {
			return $this->machineSenderCheckRows($domain, $machine, true, $default_from);
		}

		if ($from_domain !== $domain) {
			return array();   // system mail does not live on this domain
		}
		if ($this->isSubdomainOfRegisteredDomain($domain)) {
			return array();   // the parent's card owns the machine-sender question
		}

		$ceremony_fix = null;
		if ($model && $model->key) {
			$ceremony_fix = array(
				'text' => 'Set up a machine sender: automated mail moves to its own identity under mail.' . $domain
					. ' while people keep sending as ' . $domain . '.',
				'link' => array(
					'url'   => '/plugins/mailbox/admin/admin_mailbox_setup?domain_id=' . (int)$model->key
						. '&machine_setup=1',
					'label' => 'Set up the machine sender',
				),
			);
		}

		$blocker = EmailSender::transactionalSendBlocker($default_from);
		if ($blocker !== null) {
			// The incident state. The machine sender is "off", but this is not an
			// unstarted option — it is a send path actively dropping mail, and
			// nobody chose that (owner decision 2026-08-08: red, not grey).
			return array($this->r('domain.machine_sender', $domain, 'domain', 'Automated mail identity',
				self::REQUIRED, self::FAIL,
				'Automated mail from this site cannot send. ' . $blocker,
				'Scheduled and transactional mail (reminders, receipts, notifications) sends with nobody signed '
				. 'in, and every such send is refused and logged (email_send_refused in the event log). At '
				. 'runtime the refusal reads: "Refusing to send from a protected identity domain outside the '
				. 'session-gated mailbox compose path."',
				$ceremony_fix));
		}

		return array($this->r('domain.machine_sender', $domain, 'domain', 'Automated mail identity',
			self::RECOMMENDED, self::OPTIONAL,
			'System mail sends directly as ' . $default_from . '. That works — a separate machine identity '
			. '(mail.' . $domain . ') is an optional refinement that keeps automated mail off the bare domain.',
			'With automated mail on its own subdomain, the bare domain stays reserved for people — and can '
			. 'later be protected (send protection) without breaking reminders and receipts.',
			$ceremony_fix));
	}

	/**
	 * The sub-checks for a machine identity $machine under $parent. $on says
	 * whether defaultemail has actually flipped (the readiness variant runs
	 * the same checks before it has). While on, rows are REQUIRED and a
	 * missing record is a failure, not advice.
	 */
	private function machineSenderCheckRows(string $parent, string $machine, bool $on, string $default_from): array {
		require_once(PathHelper::getIncludePath('includes/MailIdentityGuard.php'));
		$out = array();
		$class = $this->activeProviderClass();
		$label = ($class !== null) ? $class::getLabel() : 'the configured provider';
		$source = ($class !== null) && in_array('DkimRecordSource', class_implements($class) ?: array(), true);
		$severity = $on ? self::REQUIRED : self::RECOMMENDED;

		$headline = $on
			? 'System mail sends as ' . $default_from . ' — a machine identity under ' . $parent . '.'
			: 'The machine identity ' . $machine . ' for automated mail.';

		if (!$source) {
			// v1 verifies providers that report their sending domains and DKIM
			// records (DkimRecordSource). Anything else gets guidance, never a
			// fabricated verdict — and severity does not escalate on rows that
			// cannot be checked from here.
			$out[] = $this->r('domain.machine_sender', $machine, 'domain', 'Automated mail identity',
				self::RECOMMENDED, self::INFO,
				$headline . ' ' . $label . ' cannot be verified from here — it does not report its sending '
				. 'domains or DKIM records.',
				'Confirm in the ' . $label . ' dashboard that ' . $machine . ' is registered as a sending '
				. 'domain and its DNS records are published.');
		} else {
			$state = $this->machineSenderProviderState($class, $machine);
			$registrar = in_array('SendingDomainRegistrar', class_implements($class) ?: array(), true);
			if ($state === 'active') {
				$fix = $on ? array('action' => array('action' => 'machine_test_send', 'domain' => $machine,
					'label' => 'Send a test email')) : null;
				$out[] = $this->r('domain.machine_sender', $machine, 'domain', 'Automated mail identity',
					$severity, self::PASS,
					$headline . ' ' . $machine . ' is registered and active at ' . $label . '.',
					'Ambient sends (cron, hooks, receipts) sign d=' . $machine . ', which aligns under any '
					. 'DMARC policy ' . $parent . ' publishes.',
					$fix);
			} elseif ($state === 'not_registered') {
				$fix = $registrar
					? array('text' => 'Register ' . $machine . ' at ' . $label . ' — DKIM authority is kept on '
						. 'the subdomain itself so its keys align strictly.',
						'action' => array('action' => 'machine_register', 'domain' => $machine,
							'label' => 'Register ' . $machine . ' at ' . $label))
					: array('text' => 'Add ' . $machine . ' as a sending domain in the ' . $label
						. ' dashboard, then re-check.');
				$out[] = $this->r('domain.machine_sender', $machine, 'domain', 'Automated mail identity',
					$severity, $on ? self::FAIL : self::WARN,
					$headline . ' But ' . $machine . ' is not registered as a sending domain at ' . $label
					. (in_array('RefusesUnregisteredSenderDomains', class_implements($class) ?: array(), true)
						? ', which refuses mail from a domain it does not hold — its mail does not leave.'
						: ' — its mail is signed as another domain and fails DMARC alignment.'),
					'', $fix);
			} elseif ($state === '') {
				$out[] = $this->r('domain.machine_sender', $machine, 'domain', 'Automated mail identity',
					$severity, self::UNKNOWN,
					'Could not reach ' . $label . ' to confirm the state of ' . $machine . ' — try again.');
			} else {
				// Registered but not usable — unverified, disabled. Registration
				// existing is not registration working.
				$out[] = $this->r('domain.machine_sender', $machine, 'domain', 'Automated mail identity',
					$severity, $on ? self::FAIL : self::WARN,
					$headline . ' ' . $machine . ' is registered at ' . $label . ' but its state there is "'
					. $state . '" — mail will not send until it is active.',
					'Usually this means the DNS records below are not published or have not been verified '
					. 'at ' . $label . ' yet.');
			}

			if ($state !== 'not_registered' && $state !== '') {
				foreach ($this->providerDkimRows($class, $label, $machine, 'domain.machine_sender.dkim') as $r) {
					$r['severity'] = $severity;
					if ($on && $r['status'] === self::WARN) { $r['status'] = self::FAIL; }
					$out[] = $r;
				}
			}
		}

		$out[] = $this->machineSenderSpfRow($machine, $class, $label, $on, $severity);

		// The machine domain must not ITSELF be a protected identity, or
		// ambient sends are refused exactly as on the bare domain. Protection
		// is exact-match on a registered domain, so this only fires when
		// someone registered and protected the subdomain itself.
		if (MailIdentityGuard::isProtectedDomain($machine)) {
			$out[] = $this->r('domain.machine_sender.protected', $machine, 'domain', 'Machine identity can send',
				self::REQUIRED, self::FAIL,
				$machine . ' is itself a protected identity, so automated mail from it is refused exactly as '
				. 'on the bare domain.',
				'A machine sender exists to carry the mail a protected identity cannot. Turn send protection '
				. 'off for ' . $machine . ', or use a different subdomain.');
		}

		if ($on) {
			$replyto = trim((string)$this->settings->get_setting('defaultreplyto'));
			$out[] = $replyto !== ''
				? $this->r('domain.machine_sender.replyto', $machine, 'domain', 'Replies to automated mail',
					self::RECOMMENDED, self::PASS,
					'Replies land at ' . $replyto . ' (the defaultreplyto setting).')
				: $this->r('domain.machine_sender.replyto', $machine, 'domain', 'Replies to automated mail',
					self::RECOMMENDED, self::INFO,
					'No Reply-To is set, so replies to automated mail dead-end at ' . $default_from . '.',
					'Set the defaultreplyto setting to a mailbox somebody reads and replies land there instead.');
		}

		return $out;
	}

	/**
	 * The provider's usable-state answer for a machine sending domain:
	 * 'active', 'not_registered', a provider-reported non-usable state
	 * ('unverified', 'disabled', ...), or '' when the API did not answer.
	 * Providers that report a domain state (Mailgun) are asked directly;
	 * otherwise DkimRecordSource registration knowledge stands in — 'ok'
	 * counts as active, because that provider reports no finer state.
	 */
	private function machineSenderProviderState(string $class, string $machine): string {
		if ($this->read_only) {
			$this->not_asked[] = 'provider_api';
			return '';
		}
		if (is_callable(array($class, 'getSendingDomainState'))) {
			try {
				return (string)$class::getSendingDomainState($machine);
			} catch (\Throwable $e) {
				return '';
			}
		}
		$st = $this->providerDkimStatus($class, $machine);
		if ($st['status'] === 'ok') { return 'active'; }
		if ($st['status'] === 'not_registered') { return 'not_registered'; }
		return '';
	}

	/** SPF on the machine domain: the provider's mechanism plus a strict -all
	 *  terminal. Extra mechanisms the owner added alongside pass; a missing
	 *  provider mechanism or a softer terminal fails (while on). */
	private function machineSenderSpfRow(string $machine, ?string $class, string $label, bool $on, string $severity) {
		$row_label = 'SPF record (machine identity)';
		$bad = $on ? self::FAIL : self::WARN;
		$mech = $this->providerMechanism($class, $machine);
		$want = 'v=spf1 ' . ($mech !== '' ? $mech . ' ' : '') . '-all';
		list($txt, $ok) = $this->dns(function () use ($machine) { return DnsResolver::getTxt($machine); });
		if (!$ok) {
			return $this->r('domain.machine_sender.spf', $machine, 'domain', $row_label, $severity, self::UNKNOWN,
				'DNS TXT lookup for ' . $machine . ' failed — try again.');
		}
		$spf = $this->extractSpf($txt);
		if ($spf === '') {
			return $this->r('domain.machine_sender.spf', $machine, 'domain', $row_label, $severity, $bad,
				$machine . ' has no SPF (v=spf1) record.', '', $this->dnsFix('TXT', $machine, $want));
		}
		if ($this->spfCount($txt) > 1) {
			return $this->spfDuplicateResult($machine, $row_label, $this->spfCount($txt), $want,
				'domain.machine_sender.spf', $machine, $severity, $bad);
		}
		if ($mech !== '' && !$this->spfCoversMechanism($spf, $mech)) {
			return $this->r('domain.machine_sender.spf', $machine, 'domain', $row_label, $severity, $bad,
				'The SPF record on ' . $machine . ' does not authorize ' . $label . ' (' . $mech . ').',
				'Record: ' . $spf, $this->dnsFix('TXT', $machine, $want));
		}
		if (!preg_match('/-all\s*$/', trim($spf))) {
			return $this->r('domain.machine_sender.spf', $machine, 'domain', $row_label, $severity, $bad,
				'The SPF record on ' . $machine . ' does not end with a strict -all.',
				'Record: ' . $spf . ' — a softer terminal (~all, ?all) lets an unauthorized sender soft-pass.',
				$this->dnsFix('TXT', $machine, $want));
		}
		return $this->r('domain.machine_sender.spf', $machine, 'domain', $row_label, $severity, self::PASS,
			'SPF on ' . $machine . ' authorizes ' . $label . ' and ends with a strict -all.');
	}

	/** Is $domain itself a proper subdomain of another registered domain? */
	private function isSubdomainOfRegisteredDomain(string $domain): bool {
		try {
			$all = new MultiInboundEmailDomain(array('deleted' => false));
			$all->load();
			foreach ($all as $d) {
				$name = strtolower(trim((string)$d->get('ied_domain')));
				if ($name !== '' && $name !== $domain
						&& substr($domain, -(strlen($name) + 1)) === '.' . $name) {
					return true;
				}
			}
		} catch (\Throwable $e) {
			// Lookup failure must not invent a card; treat as not a subdomain.
		}
		return false;
	}

	// ===================================================================
	// Plugin-config layer
	// ===================================================================

	private function checkPlugin() {
		$out = array();

		// Blockers with no domain to appear on (specs/mailbox_machine_sender_card.md):
		// an empty or invalid defaultemail matches no focused domain, so its red
		// card would render nowhere. It surfaces here — the Server tab's health
		// run — so a blocked site always has at least one red surface. The
		// protected-domain blocker is NOT emitted here: it has a domain home.
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		$sys_from = trim((string)$this->settings->get_setting('defaultemail'));
		if ($sys_from === '' || !filter_var($sys_from, FILTER_VALIDATE_EMAIL)) {
			$out[] = $this->r('plugin.system_mail', '', 'plugin', 'System mail can send', self::REQUIRED, self::FAIL,
				'Automated mail from this site cannot send. '
				. (string)EmailSender::transactionalSendBlocker($sys_from),
				'Every transactional send (reminders, receipts, notifications) needs a valid From address — '
				. 'the defaultemail setting.',
				array('link' => array('url' => '/admin/admin_settings', 'label' => 'Set the system sender address')));
		}

		$enabled = (string)$this->settings->get_setting('mailbox_enabled');
		$out[] = ($enabled === '1')
			? $this->r('plugin.enabled', '', 'plugin', 'Inbound email enabled', self::REQUIRED, self::PASS,
				'The mailbox_enabled master switch is on.')
			: $this->r('plugin.enabled', '', 'plugin', 'Inbound email enabled', self::REQUIRED, self::FAIL,
				'The mailbox_enabled master switch is off — inbound mail is accepted but not processed.',
				'', array('text' => 'Turn it on with the "Enable inbound email" button below, or in Settings.',
				          'action' => array('action' => 'enable_plugin')));

		// SRS only touches mail this site forwards on to another address. With
		// nothing forwarding it has no work, so an SRS that is off is not worth a
		// row at all; one that is on still shows, since a half-set one (no
		// secret) breaks the bounces of mail forwarded earlier.
		$srsOn = ((string)$this->settings->get_setting('mailbox_srs_enabled') === '1');
		$srsSecret = trim((string)$this->settings->get_setting('mailbox_srs_secret'));
		$srsLabel = 'SRS (Sender Rewriting Scheme)';
		$forwarding = $this->forwardingInUse();
		$srsWhat = 'Only needed when this site forwards mail on to another address. SRS rewrites the envelope '
			. 'sender of forwarded mail so it still passes SPF at the final destination; without it, forwarded '
			. 'mail is often rejected or marked as spam.';
		if (!$srsOn) {
			if ($forwarding) {
				$out[] = $this->r('plugin.srs_secret', '', 'plugin', $srsLabel, self::RECOMMENDED, self::WARN,
					'Mail is forwarded (' . implode('; ', $forwarding) . '), and SRS is off.',
					$srsWhat,
					array('text' => 'Press the button below. It turns SRS on and makes its signing secret in one step.',
					      'action' => array('action' => 'enable_srs', 'label' => 'Enable SRS')));
			}
		} elseif ($srsSecret === '') {
			$out[] = $this->r('plugin.srs_secret', '', 'plugin', $srsLabel, self::REQUIRED, self::FAIL,
				'SRS is switched on but has no signing secret this site can read, so it does nothing.',
				$srsWhat,
				array('text' => 'Press the button below to generate the SRS signing secret.',
				      'action' => array('action' => 'enable_srs', 'label' => 'Generate SRS secret')));
		} else {
			$out[] = $this->r('plugin.srs_secret', '', 'plugin', $srsLabel, self::REQUIRED, self::PASS,
				'SRS is on and a signing secret is set.');
		}

		// THE SENDING ROUTE, NOT "THE RELAY". This row is about the path outgoing
		// mail takes — the active provider's credential, or an SMTP host — and it
		// has nothing whatever to do with the ingest relay the Relay section is
		// about. Both were called "relay", one row apart, and no reader could tell
		// which was which (specs/mailbox_relay_surface_simplification.md).
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
		if (!InboundEmailHealth::forwardingInUse()) {
			// Only forwarded mail takes this route; the site's own mail leaves
			// through EmailSender. Nothing to verify until something forwards.
			$out[] = $this->r('plugin.relay', '', 'plugin', 'Sending route', self::REQUIRED, self::INFO,
				'Nothing on this server forwards mail, so the route forwarded mail takes is not checked. '
				. 'It is checked as soon as a mailbox, catch-all or filter forwards.');
		} else {
			try {
				InboundEmailHealth::checkForwardingRelay();
				$relay = (new InboundEmailRouter())->describeRelay();
				$summary = ($relay['mode'] === 'provider')
					? 'Outgoing mail leaves through ' . $relay['label'] . ', reusing its credential.'
					: 'Outgoing mail leaves through an SMTP host, and it is reachable.';
				$out[] = $this->r('plugin.relay', '', 'plugin', 'Sending route', self::REQUIRED, self::PASS,
					$summary);
			} catch (\Throwable $e) {
				$out[] = $this->r('plugin.relay', '', 'plugin', 'Sending route', self::REQUIRED, self::FAIL,
					'The route forwarded mail takes could not be verified.', $e->getMessage(),
					array('text' => 'Check the active email provider credential, or the outgoing SMTP settings, on the Settings page.'));
			}
		}

		// A protected mailbox that cannot be sealed to is HELD mail: store time
		// refuses rather than writing plaintext, the senders retry, and their
		// queues expire in hours to days (specs/mailbox_connect_flow.md § E).
		// This row is what turns that deadline into a non-event — it fails
		// loudly, naming the mailbox, well inside the shortest retry window.
		try {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
			InboundEmailHealth::checkSealingMailboxHolders();
			$out[] = $this->r('plugin.sealing_holders', '', 'plugin', 'Protected mail can be sealed',
				self::REQUIRED, self::PASS,
				'Every protected mailbox has one member with a vault to seal its mail to.');
		} catch (\Throwable $e) {
			$out[] = $this->r('plugin.sealing_holders', '', 'plugin', 'Protected mail can be sealed',
				self::REQUIRED, self::FAIL,
				'A protected mailbox cannot seal its mail. New mail for it is being declined, and the '
					. 'senders\' retry queues give up after hours to days.',
				$e->getMessage(),
				array('text' => 'Give the mailbox exactly one member, with a vault — or set it to '
					. 'Standard from its editor. The held mail then flows in on its own.'));
		}

		// Cutover progress: relays are born enabled, so this row reports how
		// far the DNS move has come (and flags the one bad state — cutover
		// complete while the relay sits disabled). Asked of a relay disabled to
		// receive directly too: the verdict it records has to change once the
		// mail comes here (checkInboundMailServer() fails while it says cut over).
		if ($this->topology()['relay'] !== null) {
			$cutover = $this->relayEnableResult();
			if ($cutover !== null) {
				$out[] = $cutover;
			}
		}

		return $out;
	}

	/**
	 * Whether DNS has fully cut over to the relay: every enabled, non-IMAP
	 * hosted domain's MX names the relay MX hostname and, on a fleet slot,
	 * every ownership proof is verified. THE shared evaluation — the
	 * cutover-completion row, the listener-decommission guardrails
	 * (specs/mailbox_listener_decommission.md) and, for a relay that is gone,
	 * mailStillGoesToGoneRelay() all read it; there is no second copy.
	 *
	 * With no relay row left the question is asked of the relay deleted last.
	 * For that one and one set aside (topology()), a name moved to this server
	 * is mail that comes here, though the MX still says the relay's name.
	 *
	 * The verdict is recorded, except where a lookup or a read did not answer:
	 * then nothing was learned, and the recorded one stands.
	 *
	 * @return array{complete:bool,reason:string} reason names the first
	 *         blocker ('' when complete).
	 */
	public function relayCutoverState(): array {
		$t = $this->topology();
		$is_fleet = ($t['mode'] === 'fleet');
		$not_answered = function (string $reason): array {
			return array('complete' => false, 'reason' => $reason);
		};
		try {
			$expected = $t['relay'] !== null ? $t['mx_hostname'] : self::goneRelayMxHostname();
		} catch (\Throwable $e) {
			return $not_answered('The relay could not be read.');
		}
		if ($expected === '') {
			return $this->recordCutover(array('complete' => false, 'reason' => $t['relay'] !== null
				? 'The relay has no MX hostname recorded yet.' : 'This site has no relay.'));
		}

		$domains = array();
		try {
			$multi = new MultiInboundEmailDomain(array('deleted' => false, 'enabled' => true), array('ied_domain' => 'ASC'));
			$multi->load();
			foreach ($multi as $d) {
				if (!(bool)$d->get('ied_is_imap_source')) {
					$domains[] = strtolower(trim((string)$d->get('ied_domain')));
				}
			}
		} catch (\Throwable $e) {
			return $not_answered('The hosted domains could not be read.');
		}
		if (empty($domains)) {
			return $this->recordCutover(array('complete' => false, 'reason' => 'No enabled hosted domain is registered yet.'));
		}

		foreach ($domains as $domain) {
			list($mx, $ok) = $this->dns(function () use ($domain) { return DnsResolver::getMx($domain); });
			if (!$ok) {
				return $not_answered('The MX lookup for ' . $domain . ' failed.');
			}
			if (empty($mx) || strtolower(rtrim($mx[0]['host'], '.')) !== $expected) {
				return $this->recordCutover(array('complete' => false, 'reason'
					=> $domain . '\'s MX does not point at the relay (' . $expected . ') yet.'));
			}
			if ($is_fleet) {
				$claim = $this->fleetClaimFor($domain);
				if (!$this->fleetState()['ok']) {
					return $not_answered($domain . '\'s ownership proof could not be checked.');
				}
				if ($claim === null || (string)($claim['status'] ?? '') !== 'verified') {
					return $this->recordCutover(array('complete' => false, 'reason'
						=> $domain . '\'s ownership proof is not published yet.'));
				}
			}
		}
		if ($this->boxIsMailServer()) {
			$own = $this->ownAddresses();
			if (empty($own)) {
				return $not_answered('This server\'s own address could not be determined.');
			}
			list($points_at, $ok) = $this->dns(function () use ($expected) { return DnsResolver::resolveHostIps($expected); });
			if (!$ok) {
				return $not_answered('The lookup for ' . $expected . ' failed.');
			}
			foreach ($own as $address) {
				if (IpAddress::in($address, $points_at)) {
					return $this->recordCutover(array('complete' => false, 'reason' => $expected . ' points at this server.'));
				}
			}
		}
		return $this->recordCutover(array('complete' => true, 'reason' => ''));
	}

	/** The MX hostname of the relay deleted last (of those that had one), '' when there was none. */
	private static function goneRelayMxHostname(): string {
		foreach (new MultiMailboxRelay(array('deleted' => true), array('mrl_delete_time' => 'DESC')) as $relay) {
			$host = strtolower(trim((string)$relay->get('mrl_mx_hostname')));
			if ($host !== '') {
				return $host;
			}
		}
		return '';
	}

	/**
	 * Whether the world still sends this site's mail to a relay while none is
	 * enabled: the relay was deleted, or disabled, and the domains' MX records
	 * still name it. Free while the recorded verdict says no. While it says
	 * yes, the DNS is asked again and the verdict follows it: with the relay
	 * gone nothing else asks.
	 */
	public static function mailStillGoesToGoneRelay(): bool {
		$settings = Globalvars::get_instance();
		if ((string)$settings->get_setting('mailbox_relay_cutover_complete') !== '1' || MailboxRelay::active() !== null) {
			return false;
		}
		(new self())->relayCutoverState();
		return (string)$settings->get_setting('mailbox_relay_cutover_complete') === '1';
	}

	/**
	 * Persist the computed cutover verdict (mailbox_relay_cutover_complete) so
	 * per-send and per-check consumers — outbound doctrine enforcement, the
	 * origin-hidden health check — can read it without DNS lookups. Recorded
	 * on every evaluation that got its answers; check passes and Setup page
	 * loads keep it fresh.
	 */
	private function recordCutover(array $state): array {
		if ($this->read_only) {
			return $state;
		}
		try {
			require_once(PathHelper::getIncludePath('data/settings_class.php'));
			$value = $state['complete'] ? '1' : '0';
			$existing = new MultiSetting(array('setting_name' => 'mailbox_relay_cutover_complete'));
			$existing->load();
			$setting = count($existing) ? $existing->get(0) : null;
			if ($setting === null || (string)$setting->get('stg_value') !== $value) {
				SystemBase::server_initiated_write(function () use ($value) {
					Setting::put('mailbox_relay_cutover_complete', $value);
				});
			}
		} catch (\Throwable $e) {
			error_log('InboundEmailSetupCheck::recordCutover failed: ' . $e->getMessage());
		}
		return $state;
	}

	/**
	 * The 'plugin.relay_enable' row — cutover progress. Relays are born
	 * enabled, so the normal life is: INFO with the first incomplete reason
	 * while DNS moves, PASS once every enabled hosted domain's MX points at
	 * the relay (and, on a fleet slot, every ownership proof is published).
	 * The one bad state: cutover complete while the relay sits disabled (the
	 * emergency stop was left on) — mail arrives with no consumer, REQUIRED
	 * FAIL. A relay disabled to receive directly (topology()) has a row in that
	 * state only; once a domain's mail has moved here, the domain rows say
	 * what is left, and this is null.
	 */
	private function relayEnableResult(): ?array {
		$t = $this->topology();
		$expected = $t['mx_hostname'];
		$is_fleet = ($t['mode'] === 'fleet');
		$state = $this->relayCutoverState();

		if ($t['mode'] === 'colocated') {
			return !$state['complete'] ? null
				: $this->r('plugin.relay_enable', '', 'plugin', 'Relay cutover', self::REQUIRED, self::FAIL,
					'Mail still goes to the relay, which is disabled, so none of it reaches this server.',
					'Every hosted domain\'s MX points at ' . $expected . '. New mail waits there.',
					array('text' => 'Point each domain\'s MX at this server (the domain checks show the record), '
						. 'or enable the relay again in the Relay section above.'));
		}
		if ($state['complete'] && !$t['enabled']) {
			return $this->r('plugin.relay_enable', '', 'plugin', 'Relay cutover', self::REQUIRED, self::FAIL,
				'DNS is cut over but the relay is disabled — mail is arriving at the relay with no consumer.',
				'Every hosted domain\'s MX points at ' . $expected
				. ($is_fleet ? ' and every ownership proof is published.' : '.'),
				array('text' => 'Re-enable the relay in the Relay section above.'));
		}
		if ($state['complete']) {
			return $this->r('plugin.relay_enable', '', 'plugin', 'Relay cutover', self::REQUIRED, self::PASS,
				'DNS is cut over — the relay fronts every hosted domain.');
		}
		if (!$t['enabled']) {
			return $this->r('plugin.relay_enable', '', 'plugin', 'Relay cutover', self::RECOMMENDED, self::INFO,
				'The relay is disabled, and the DNS cutover is not finished: ' . $state['reason'],
				'Re-enable the relay in the Relay section above; it should stay enabled through the cutover.');
		}
		return $this->r('plugin.relay_enable', '', 'plugin', 'Relay cutover', self::RECOMMENDED, self::INFO,
			'The DNS cutover is not finished yet: ' . $state['reason'],
			'The relay is running and ready — mail moves to it as each domain\'s MX'
			. ($is_fleet ? ' and ownership rows' : ' rows') . ' go green.');
	}

	// ===================================================================
	// Address-scoped checks (alias + end-to-end)
	// ===================================================================

	private function checkAddress($address) {
		$out = array();
		$address = strtolower(trim($address));

		$alias = InboundEmailAlias::GetByAddress($address);
		$catchAll = false;
		$catchAllMode = 'forward';
		$parts = explode('@', $address, 2);
		if (count($parts) === 2) {
			$domain = InboundEmailDomain::GetByDomain($parts[1]);
			if ($domain) {
				$catchAllMode = $domain->get('ied_catch_all_mode') ?: 'forward';
				if ($catchAllMode === 'store') {
					// Store catch-all captures every recipient on the domain.
					$catchAll = true;
				} elseif ($domain->get('ied_catch_all_address')) {
					$catchAll = true;
				}
			}
		}
		if ($alias) {
			$mode = $alias->get('iea_delivery_mode') ?: 'forward';
			$label = ($mode === 'store') ? ' (store-only)'
				: (($mode === 'forward_and_store') ? ' (forward + store)' : '');
			$out[] = $this->r('address.alias', $address, 'address', 'Delivery target exists', self::REQUIRED, self::PASS,
				$address . ' resolves to an enabled alias' . $label . '.');
		} elseif ($catchAll) {
			$label = ($catchAllMode === 'store') ? ' (store catch-all)' : '';
			$out[] = $this->r('address.alias', $address, 'address', 'Delivery target exists', self::REQUIRED, self::PASS,
				$address . ' is covered by the domain catch-all' . $label . '.');
		} else {
			$out[] = $this->r('address.alias', $address, 'address', 'Delivery target exists', self::REQUIRED, self::FAIL,
				$address . ' has no alias and the domain has no catch-all — mail to it would be rejected.',
				'', array('text' => 'Create an alias for ' . $address . ' on the Forwarding Aliases tab.'));
		}

		// Fortress: mail is sealed to the owner's mail vault, which only their
		// devices hold. Until they have one, mail to this mailbox is HELD (the
		// sender is told to retry), so it is a setup step like any other
		// (specs/client_custody_mail.md § R1).
		if ($alias && $alias->is_fortress()) {
			$out[] = $this->fortressVaultRow($alias, $address);
			$ai_row = $this->fortressDeviceAiRow($alias, $address);
			if ($ai_row !== null) {
				$out[] = $ai_row;
			}
		}

		// End-to-end: has a real inbound message for this address arrived?
		//
		// Two places record an arrival, because two ingest paths exist. The
		// colocated path writes a transaction row per message (iel_*). The relay
		// path stores the message and writes no transaction row — the relay already
		// made the forwarding decisions, so there is no local transaction to log.
		// Asking only the log would leave a relay deployment permanently warning
		// that nothing has ever arrived while its mailbox fills up.
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$stmt = $db->prepare(
				'SELECT iel_create_time, iel_status FROM iel_inbound_email_logs '
				. 'WHERE lower(iel_to_address) = ? ORDER BY iel_create_time DESC LIMIT 1');
			$stmt->execute(array($address));
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				$stmt = $db->prepare(
					'SELECT iem_received_time FROM iem_inbound_email_messages '
					. 'WHERE lower(iem_recipient) = ? ORDER BY iem_received_time DESC LIMIT 1');
				$stmt->execute(array($address));
				$stored = $stmt->fetch(PDO::FETCH_ASSOC);
			} else {
				$stored = null;
			}

			if ($row) {
				$out[] = $this->r('e2e.test_message', $address, 'e2e', 'End-to-end delivery', self::REQUIRED, self::PASS,
					'Inbound mail for ' . $address . ' has been received and logged (last: '
					. $row['iel_create_time'] . ', status ' . $row['iel_status'] . ').', '', null, true);
			} elseif (!empty($stored)) {
				$out[] = $this->r('e2e.test_message', $address, 'e2e', 'End-to-end delivery', self::REQUIRED, self::PASS,
					'Inbound mail for ' . $address . ' has been received and stored (last: '
					. $stored['iem_received_time'] . ').', '', null, true);
			} else {
				$out[] = $this->r('e2e.test_message', $address, 'e2e', 'End-to-end delivery', self::REQUIRED, self::WARN,
					'No inbound message for ' . $address . ' has arrived yet.',
					$this->fronted()
						? 'This is the only real proof that the relay is reachable from the internet and its '
							. 'spool is being pulled.'
						: 'This is the only real proof that inbound port 25 is reachable from the internet.',
					array('text' => 'Send a test email to ' . $address
						. ' from any external account, then reload this page.'), true);
			}
		} catch (\Throwable $e) {
			$out[] = $this->r('e2e.test_message', $address, 'e2e', 'End-to-end delivery', self::REQUIRED, self::UNKNOWN,
				'Could not read the inbound email records.', $e->getMessage());
		}

		return $out;
	}

	/**
	 * The vault step of a Fortress mailbox: its one owner holds the `mail` key,
	 * or its mail is held until they do. The key is made in the owner's own
	 * browser the first time they unlock their vault in their mailbox
	 * (specs/one_vault_experience.md § R4), so the fix says so rather than
	 * offering a button an admin could press for them. Person-facing text says
	 * "vault" (§ R5).
	 */
	/**
	 * AI on a Fortress mailbox runs in its owner's browser against a model they
	 * name (specs/fortress_mail_device_ai.md § R7). This check runs on the
	 * server and cannot see a browser's settings, so the row only says where
	 * it is set up: INFO, never pass or fail. Null when no AI recipe the owner
	 * runs covers the mailbox.
	 */
	private function fortressDeviceAiRow(InboundEmailAlias $alias, string $address): ?array {
		if (!PluginHelper::isPluginActive('joinery_ai')) {
			return null;
		}
		$owner_id = InboundEmailMessage::singleOwnerUserId(intval($alias->key));
		if ($owner_id === null) {
			return null;
		}
		$covered = false;
		foreach (new MultiRecipe(array('rcp_owner_user_id' => $owner_id, 'rcp_enabled' => true, 'deleted' => false)) as $recipe) {
			$job = PipelineJobRegistry::get((string)$recipe->get('rcp_pipeline_job'));
			if ($job && $job->deviceCapable()
					&& in_array(strtolower($address), MailboxAliasConfig::listedAddresses(Recipe::decodeSourceConfig($recipe)), true)) {
				$covered = true;
				break;
			}
		}
		if (!$covered) {
			return null;
		}
		return $this->r('address.device_ai', $address, 'address', 'AI on your device', self::OPTIONAL, self::INFO,
			'AI for this mailbox runs in the owner\'s browser against a model they name; it is set up in the mailbox\'s AI panel.',
			'The server never reads end-to-end encrypted mail, so it cannot check that model from here.');
	}

	private function fortressVaultRow(InboundEmailAlias $alias, string $address): array {
		$label = 'Vault (end-to-end)';
		$owner_id = InboundEmailMessage::singleOwnerUserId(intval($alias->key));
		if ($owner_id === null) {
			return $this->r('address.mail_vault', $address, 'address', $label, self::REQUIRED, self::FAIL,
				'Mail to ' . $address . ' is being held: an end-to-end mailbox is sealed to one person\'s '
				. 'devices, and this one does not have exactly one owner.',
				'', array('text' => 'Give ' . $address . ' exactly one owner in its mailbox editor.'));
		}
		if (InboundEmailMessage::loadSealVault($owner_id, InboundEmailMessage::SEAL_SCOPE_FORTRESS) !== null) {
			return $this->r('address.mail_vault', $address, 'address', $label, self::REQUIRED, self::PASS,
				'Mail to ' . $address . ' is sealed to its owner\'s vault, which only their devices can open.');
		}
		$owner = new User($owner_id, TRUE);
		$who = trim((string)$owner->get('usr_first_name') . ' ' . (string)$owner->get('usr_last_name'));
		if ($who === '') {
			$who = $owner->login_label();
		}
		$is_owner = intval(SessionControl::get_instance()->get_user_id()) === $owner_id;
		$has_vault = UserEncryptionVault::loadForUser($owner_id) !== null;
		if (!$has_vault) {
			return $this->r('address.mail_vault', $address, 'address', $label, self::REQUIRED, self::FAIL,
				'Mail to ' . $address . ' is being held, not stored, until ' . ($is_owner ? 'you set up your' : $who
					. ' sets up their') . ' vault. Senders keep retrying meanwhile.',
				'End-to-end mail is sealed to a key made in the owner\'s own browser with their passkey, so no one '
				. 'else can create it for them.',
				$is_owner
					? array('text' => 'Set up your vault on your security page, then open your mailbox and unlock it.',
						'link' => array('url' => '/profile/security', 'label' => 'Open my security page'))
					: array('text' => 'Ask ' . $who . ' to set up their vault on their security page, then open their '
						. 'mailbox and unlock it.'));
		}
		return $this->r('address.mail_vault', $address, 'address', $label, self::REQUIRED, self::FAIL,
			'Mail to ' . $address . ' is being held, not stored, until ' . ($is_owner ? 'you unlock your' : $who
				. ' unlocks their') . ' vault in the mailbox once. Senders keep retrying meanwhile.',
			'The first unlock in the mailbox makes the key end-to-end mail is sealed to, in the owner\'s own '
			. 'browser, so no one else can create it for them.',
			$is_owner
				? array('text' => 'Open your mailbox and choose "Unlock your vault" above the message list.',
					'link' => array('url' => '/profile/mailbox/mailbox', 'label' => 'Open my mailbox'))
				: array('text' => 'Ask ' . $who . ' to open their mailbox and choose "Unlock your vault" above '
					. 'the message list.'));
	}

	// ===================================================================
	// Helpers
	// ===================================================================

	/**
	 * The addresses that ownerless catch-all mail on this domain was sent to,
	 * as a short human list.
	 *
	 * A message stored by the catch-all carries no alias, so the row cannot name
	 * a mailbox — the recipient header is the only thing that tells the operator
	 * WHICH address is unowned, which is exactly what they need to fix it.
	 * Capped: naming three is enough to act on, and a domain under a dictionary
	 * attack would otherwise render a wall of text.
	 */
	private function unaliasedRecipients(int $domain_id, int $limit = 3): string {
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$stmt = $db->prepare(
				"SELECT DISTINCT iem_recipient
				   FROM iem_inbound_email_messages
				  WHERE iem_ied_inbound_email_domain_id = ?
				    AND iem_iea_inbound_email_alias_id IS NULL
				    AND iem_content_sealed = false
				    AND iem_pending_parse = false
				  ORDER BY iem_recipient
				  LIMIT " . (max(1, $limit) + 1));
			$stmt->execute(array($domain_id));
			$rows = $stmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: array();
		} catch (\Throwable $e) {
			return '';   // a naming failure must never cost the verdict itself
		}
		if (!$rows) {
			return '';
		}
		$more = count($rows) > $limit;
		if ($more) {
			array_pop($rows);
		}
		return implode(', ', $rows) . ($more ? ' and others' : '');
	}

	private function r($id, $scope, $layer, $label, $severity, $status, $summary, $detail = '', $fix = null, $recheckable = true) {
		return array(
			'id' => $id, 'scope' => $scope, 'layer' => $layer, 'label' => $label,
			'severity' => $severity, 'status' => $status, 'summary' => $summary,
			'detail' => $detail, 'fix' => $fix, 'recheckable' => $recheckable,
		);
	}

	/** Run a DnsResolver call; returns [value, true] or [null, false] on resolver failure. */
	private function dns(callable $fn) {
		try {
			return array($fn(), true);
		} catch (DnsLookupException $e) {
			return array(null, false);
		}
	}

	/**
	 * The addresses of $host that $expected can be compared with: its IPv4
	 * addresses, and its IPv6 ones too when the address looked for is IPv6.
	 * Compare with IpAddress::in(): one IPv6 address has many spellings.
	 *
	 * @throws DnsLookupException on resolver failure
	 */
	private function addressesOf(string $host, string $expected): array {
		return IpAddress::family($expected) === 6 ? DnsResolver::resolveHostIps($host) : DnsResolver::getA($host);
	}

	/** The type of record that holds $ip: AAAA for an IPv6 address, A for an IPv4 one and for one not known. */
	private function addressType(string $ip): string {
		return IpAddress::family($ip) === 6 ? 'AAAA' : 'A';
	}

	/** The record that points $host at $ip, or at $placeholder while the address is not known. */
	private function addressFix(string $host, string $ip, string $placeholder = 'YOUR_SERVER_IP') {
		return $this->dnsFix($this->addressType($ip), $host, $ip !== '' ? $ip : $placeholder);
	}

	/** The SPF term that names this server. */
	private function spfTerm(): string {
		return (IpAddress::family($this->publicIp) === 6 ? 'ip6:' : 'ip4:')
			. ($this->publicIp !== '' ? $this->publicIp : 'YOUR_SERVER_IP');
	}

	private function publicIpv6(): string {
		if ($this->publicIpv6 === null) {
			$this->publicIpv6 = InboundEmailHealth::originAddresses()['ipv6'];
		}
		return $this->publicIpv6;
	}

	/** Every address this server is known to have on the internet: the one the checks compare with, and its IPv6 one. */
	private function ownAddresses(): array {
		$addresses = array_filter(array($this->publicIp), 'strlen');
		$ipv6 = $this->publicIpv6();
		if ($ipv6 !== '' && !IpAddress::in($ipv6, $addresses)) {
			$addresses[] = $ipv6;
		}
		return $addresses;
	}

	/**
	 * Which of this server's addresses an SPF record authorizes, for the rows
	 * that want none of them named: mail leaves over either family.
	 *
	 * @return array{0:string,1:string} the verdict of spfAuthorizes(), and the address it is about
	 */
	private function spfNamesThisServer($spf, $domain): array {
		$found = array('fail', $this->publicIp);
		foreach ($this->ownAddresses() as $address) {
			$verdict = $this->spfAuthorizes($spf, $domain, $address);
			if ($verdict === 'pass') {
				return array($verdict, $address);
			}
			if ($verdict === 'unverified') {
				$found = array($verdict, $address);
			}
		}
		return $found;
	}

	/** Build a pass/fail/unknown result comparing a set of resolved IPs to the server's public IP. */
	private function ipMatchResult($id, $scope, $layer, $label, array $ips, $what) {
		if ($this->publicIp === '') {
			return $this->r($id, $scope, $layer, $label, self::REQUIRED, self::UNKNOWN,
				'Cannot check — the server public IP could not be determined.');
		}
		if (IpAddress::in($this->publicIp, $ips)) {
			$note = $this->publicIpIsPrivate
				? 'Note: ' . $this->publicIp . ' is a private address — set mailbox_public_ip to the real public IP if this server is behind NAT.'
				: '';
			return $this->r($id, $scope, $layer, $label, self::REQUIRED,
				$this->publicIpIsPrivate ? self::WARN : self::PASS,
				ucfirst($what) . ' points to this server (' . $this->publicIp . ').', $note);
		}
		return $this->r($id, $scope, $layer, $label, self::REQUIRED, self::FAIL,
			ucfirst($what) . ' resolves to ' . implode(', ', $ips) . ', not this server (' . $this->publicIp . ').',
			'', array('text' => 'Point it at ' . $this->publicIp . '.'));
	}

	/**
	 * Evaluate an MX target through the CNAME / resolves / points-here chain
	 * and return a single 'domain.mx' result. Called when the domain has an MX;
	 * the first unmet condition determines the status.
	 *
	 * The suggested fix depends on who owns the MX target: a target the
	 * operator controls (this deployment's mail host, or any name under the
	 * domain itself) is fixed by correcting its A record; a third-party target
	 * (a previous mail provider) is fixed by changing the domain's MX to this
	 * deployment's mail host — its A record is not ours to point.
	 */
	private function mxResult($domain, $mxTarget, $mxPri, $canonical) {
		$lead = $domain . ' MX → ' . $mxTarget . ' (priority ' . $mxPri . ')';
		$owned_target = ($mxTarget === $canonical)
			|| ($mxTarget === $domain)
			|| (substr($mxTarget, -strlen('.' . $domain)) === '.' . $domain);
		$mx_swap_fix = $this->dnsFix('MX', $domain, $canonical, 10);
		$mx_swap_fix['text'] = 'Replace the MX record at your DNS provider (and remove the old one).';

		// MX target must not be a CNAME (RFC 2181).
		list($cname, $cnameOk) = $this->dns(function () use ($mxTarget) { return DnsResolver::getCname($mxTarget); });
		if (!$cnameOk) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::UNKNOWN,
				$lead . '. DNS lookup for ' . $mxTarget . ' failed — try again.');
		}
		if ($cname !== null) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::FAIL,
				$lead . ', but ' . $mxTarget . ' is a CNAME (' . $cname . ') — RFC 2181 forbids an MX target that is a CNAME.',
				'', $owned_target
					? array('text' => 'Point the MX at a hostname that has its own A record, not a CNAME.')
					: $mx_swap_fix);
		}

		// MX target must resolve, and resolve to this server.
		list($mxA, $mxAOk) = $this->dns(function () use ($mxTarget) { return $this->addressesOf($mxTarget, $this->publicIp); });
		if (!$mxAOk) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::UNKNOWN,
				$lead . '. DNS lookup for ' . $mxTarget . ' failed — try again.');
		}
		if (empty($mxA)) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::FAIL,
				$lead . ', but ' . $mxTarget . ' has no ' . $this->addressType($this->publicIp) . ' record.', '',
				$owned_target
					? $this->addressFix($mxTarget, $this->publicIp)
					: $mx_swap_fix);
		}
		if ($this->publicIp === '') {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::UNKNOWN,
				$lead . ' → ' . implode(', ', $mxA) . '. Cannot confirm it points here — the server public IP could not be determined.');
		}
		if (!IpAddress::in($this->publicIp, $mxA)) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::FAIL,
				$lead . ' → ' . implode(', ', $mxA) . ', not this server (' . $this->publicIp . ')'
				. ($owned_target ? '.' : ' — mail is still being delivered to the old provider.'), '',
				$owned_target ? $this->addressFix($mxTarget, $this->publicIp) : $mx_swap_fix);
		}
		if ($this->publicIpIsPrivate) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::WARN,
				$lead . ' → ' . $this->publicIp . ', this server.',
				'Note: ' . $this->publicIp . ' is a private address — set mailbox_public_ip to the real public IP if this server is behind NAT.');
		}
		return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::PASS,
			$lead . ' → ' . $this->publicIp . ' — a plain hostname resolving to this server.');
	}

	/**
	 * MX evaluation under a fronted topology: the target must string-equal the
	 * relay MX hostname AND that name must resolve to the relay's public IP.
	 * The owned-target heuristic does not apply — for a fleet slot the hostname
	 * lives in the operator's zone, so exact match is the only correct target.
	 */
	private function frontedMxResult($domain, $mxTarget, $mxPri) {
		$t = $this->topology();
		$expected = $t['mx_hostname'];
		$relay_ip = $t['public_ip'];
		$lead = $domain . ' MX → ' . $mxTarget . ' (priority ' . $mxPri . ')';
		$fix = $this->dnsFix('MX', $domain, $expected, 10);
		$fix['text'] = 'Replace the MX record at your DNS provider (and remove the old one).';

		if ($mxTarget !== $expected) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::FAIL,
				$lead . ', not the relay (' . $expected . ') — mail is still being delivered to the old target.',
				'', $fix);
		}
		list($mxA, $mxAOk) = $this->dns(function () use ($mxTarget, $relay_ip) { return $this->addressesOf($mxTarget, $relay_ip); });
		if (!$mxAOk) {
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::UNKNOWN,
				$lead . '. DNS lookup for ' . $mxTarget . ' failed — try again.');
		}
		$resolves = !empty($mxA) && ($relay_ip === '' || IpAddress::in($relay_ip, $mxA));
		if (!$resolves) {
			$resolved = empty($mxA) ? 'does not resolve' : 'resolves to ' . implode(', ', $mxA);
			if ($t['mode'] === 'fleet') {
				// The A record behind the MX target is operator-published; the
				// tenant's half (the MX record itself) is already correct.
				return $this->r('domain.mx', $domain, 'domain', 'MX record', self::RECOMMENDED, self::INFO,
					$lead . ' — correct target, but it ' . $resolved
					. '. The fleet operator\'s A record is not in place yet; no action needed on your side.');
			}
			return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::FAIL,
				$lead . ' — correct target, but it ' . $resolved
				. ', not the relay (' . ($relay_ip !== '' ? $relay_ip : 'IP unknown') . ').', '',
				$this->addressFix($mxTarget, $relay_ip, 'YOUR_RELAY_IP'));
		}
		return $this->r('domain.mx', $domain, 'domain', 'MX record', self::REQUIRED, self::PASS,
			$lead . ' → ' . ($relay_ip !== '' ? $relay_ip : implode(', ', $mxA)) . ' — the relay.');
	}

	/**
	 * The 'domain.ownership' row (hosted fleet only): publish-the-record proof
	 * of domain control, with no user-facing claim/verify vocabulary — the
	 * challenge is filed automatically and re-verified on every check pass
	 * (specs/mailbox_setup_topology_aware.md Decision 4).
	 */
	private function ownershipResult($domain) {
		$label = 'Domain ownership';
		$state = $this->fleetState();
		if (!$state['ok']) {
			return $this->r('domain.ownership', $domain, 'domain', $label, self::REQUIRED, self::UNKNOWN,
				'Could not reach the fleet service to check the ownership proof.',
				$state['error']);
		}
		if (!$state['enrolled']) {
			return $this->r('domain.ownership', $domain, 'domain', $label, self::REQUIRED, self::FAIL,
				'This deployment no longer holds a fleet slot, so the relay accepts no mail for ' . $domain . '.',
				'', array('text' => 'Re-enroll in the Relay section on the Server tab.'));
		}
		$claim = $this->fleetClaimFor($domain);
		if ($claim === null || (string)($claim['status'] ?? '') === 'error') {
			return $this->r('domain.ownership', $domain, 'domain', $label, self::REQUIRED, self::UNKNOWN,
				'Could not obtain the ownership record for ' . $domain . ' from the fleet service.',
				(string)($claim['error'] ?? ''));
		}
		if ((string)$claim['status'] === 'verified') {
			return $this->r('domain.ownership', $domain, 'domain', $label, self::REQUIRED, self::PASS,
				'Ownership proven.');
		}
		return $this->r('domain.ownership', $domain, 'domain', $label, self::REQUIRED, self::FAIL,
			'Prove you own ' . $domain . ': publish this record at your DNS provider.',
			'The relay accepts no mail for this domain until this record is published. '
			. 'It is re-checked automatically on every pass — publish it and re-check.',
			$this->dnsFix('TXT', (string)$claim['txt_host'], (string)$claim['txt_value']));
	}

	/**
	 * Evaluate an existing SPF record against the topology's plan and return a
	 * single 'domain.spf' result. Colocated: the record must authorize this
	 * server and carry the outbound mechanism. Fronted: the record must carry
	 * the plan's mechanism and must NOT authorize this server — a record still
	 * naming the box republishes the address the relay hides.
	 */
	private function spfResult($domain, $spf, array $plan) {
		$fix = $this->dnsFix('TXT', $domain, $plan['value']);

		// A site container sends nothing itself: SPF needs its providers, and
		// naming the box only lets the sites that share its address pass as this
		// domain.
		if (!$this->hasMailServer()) {
			if ($plan['value'] === '') {
				$fix = array('text' => 'Remove this server\'s address from ' . $domain . '\'s SPF record.');
			}
			list($named, $address) = $this->spfNamesThisServer($spf, $domain);
			if ($named === 'pass') {
				return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::WARN,
					'SPF authorizes this server (' . $address . '), which sends no mail itself.',
					'Its mail goes out through a provider, so naming this address only lets whatever else is at it pass as this domain. Record: ' . $spf, $fix);
			}
			if ($plan['mechanism'] !== '' && !$this->spfCoversMechanism($spf, $plan['mechanism'])) {
				return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::WARN,
					'SPF does not authorize the outbound path (' . $plan['label'] . ') — sent mail will fail SPF.',
					'Record: ' . $spf, $fix);
			}
			return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::PASS,
				$plan['mechanism'] !== ''
					? 'SPF authorizes the outbound path (' . $plan['label'] . ').'
					: 'SPF does not name this server; ' . ($plan['note'] ?? ''));
		}

		if ($this->fronted()) {
			list($named, $address) = $this->spfNamesThisServer($spf, $domain);
			if ($named === 'pass') {
				return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::FAIL,
					'SPF authorizes this server (' . $address . ') — it publishes the address the relay hides.',
					'Record: ' . $spf, $fix);
			}
			if ($plan['mechanism'] !== '' && !$this->spfCoversMechanism($spf, $plan['mechanism'])) {
				return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::WARN,
					'SPF does not authorize the outbound path (' . $plan['label'] . ') — sent mail will fail SPF.',
					'Record: ' . $spf, $fix);
			}
			return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::PASS,
				'SPF authorizes the outbound path (' . $plan['label'] . ') and does not name this server.');
		}

		if ($this->publicIp === '') {
			return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::UNKNOWN,
				'SPF record present, but cannot confirm it authorizes this server — the public IP could not be determined.');
		}
		$spfEval = $this->spfAuthorizes($spf, $domain);
		if ($spfEval === 'pass') {
			// The server is authorized — but mail also leaves through the
			// outbound provider, so a record that omits its mechanism still
			// produces SPF failures at recipients.
			if ($plan['mechanism'] !== '' && !$this->spfCoversMechanism($spf, $plan['mechanism'])) {
				return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::WARN,
					'SPF authorizes this server (' . $this->publicIp . '), but not the outbound provider ('
					. $plan['label'] . ') — mail sent through it will fail SPF.',
					'Record: ' . $spf, $fix);
			}
			return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::PASS,
				'SPF record present; authorizes ' . $this->publicIp
				. ($plan['mechanism'] !== '' ? ' and the ' . $plan['label'] . ' path.' : '.'));
		}
		if ($spfEval === 'unverified') {
			return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::WARN,
				'SPF record present, but its policy could not be fully verified (a DNS lookup failed or the 10-lookup limit was hit).',
				'Record: ' . $spf,
				array('text' => 'Confirm the policy covers ' . $this->publicIp . ', or add ' . $this->spfTerm() . ' directly.'));
		}
		return $this->r('domain.spf', $domain, 'domain', 'SPF record', self::REQUIRED, self::FAIL,
			'SPF record present, but it does not authorize ' . $this->publicIp . ' (include: policies expanded).',
			'Record: ' . $spf, $fix);
	}

	/**
	 * Evaluate DKIM for a domain that already has a local signing key: is the
	 * matching record published in DNS and does it match. Returns a single
	 * 'domain.dkim' result.
	 */
	private function dkimResult($domain, $localKey) {
		$rrName = 'mail._domainkey.' . $domain;
		list($dkimTxt, $dkimOk) = $this->dns(function () use ($rrName) {
			return DnsResolver::getTxt($rrName);
		});
		if (!$dkimOk) {
			return $this->r('domain.dkim', $domain, 'domain', 'DKIM record', self::RECOMMENDED, self::UNKNOWN,
				'A DKIM key exists on this server, but the DNS lookup for ' . $rrName . ' failed — try again.');
		}
		$published = '';
		foreach ($dkimTxt as $t) {
			if (stripos($t, 'v=DKIM1') !== false || strpos($t, 'p=') !== false) { $published .= $t; }
		}
		$pubP = $this->extractDkimP($published);
		if ($pubP === '') {
			return $this->r('domain.dkim', $domain, 'domain', 'DKIM record', self::RECOMMENDED, self::WARN,
				'A DKIM key exists on this server, but no record is published at ' . $rrName . '.', '',
				$this->dnsFix('TXT', $rrName, $localKey));
		}
		if ($pubP === $this->extractDkimP($localKey)) {
			return $this->r('domain.dkim', $domain, 'domain', 'DKIM record', self::RECOMMENDED, self::PASS,
				'A DKIM key exists on this server and the published record matches it.');
		}
		return $this->r('domain.dkim', $domain, 'domain', 'DKIM record', self::RECOMMENDED, self::WARN,
			'A DKIM key exists on this server, but the published record does not match the local key.', '',
			$this->dnsFix('TXT', $rrName, $localKey));
	}

	// ===================================================================
	// Protected sending identity (specs/mailbox_outbound_send_protection.md)
	// ===================================================================

	/**
	 * Is this domain's sending lock finished?
	 *
	 * "Only send while I'm signed in" promises nobody can send as you. Asking
	 * for it seals a key; send protection delivers the promise, and until it
	 * does the domain is one anybody can still impersonate. The receipt card
	 * says so ("one step left"); this row is the same fact on the Setup tab
	 * (specs/mailbox_fortress_send_protection_completion.md).
	 *
	 * Four states, because they have four different fixes — and one of them is
	 * not merely unfinished but actively breaking mail.
	 */
	/**
	 * The "aggregate reports arriving" row (specs/deliverability_report_ingest.md
	 * § Surfaces). A DMARC record is a request for reports; the only proof the
	 * request works — that the rua address is right and the mail is landing —
	 * is reports showing up. Reports arriving is a PASS with the count and the
	 * most recent; a published record with none yet is INFO, because providers
	 * take a day or more to start and a wrong rua looks exactly the same.
	 * With no record seen ($dmarc_seen false: none published, or the lookup
	 * failed) the row shows only when reports have arrived; null otherwise.
	 */
	private function deliverabilityReportsResult($domain, $model, bool $dmarc_seen = true) {
		$count = 0;
		$latest = null;
		try {
			$reports = new MultiDeliverabilityReport(array('domain_id' => intval($model->key)),
				array('dvr_create_time' => 'DESC'));
			foreach ($reports as $r) {
				$count++;
				if ($latest === null) { $latest = $r; }
			}
		} catch (\Throwable $e) {
			return $this->r('domain.deliverability_reports', $domain, 'domain', 'Deliverability reports',
				self::OPTIONAL, self::UNKNOWN, 'Could not read the report inventory: ' . $e->getMessage());
		}

		if ($count > 0) {
			$last_seen = $latest->get_local('dvr_create_time', 'M j, Y') ?: 'unknown';
			return $this->r('domain.deliverability_reports', $domain, 'domain', 'Deliverability reports',
				self::OPTIONAL, self::PASS,
				$count . ' report' . ($count == 1 ? '' : 's') . ' received; most recent '
				. ($latest->get('dvr_org_name') ?: 'unknown reporter') . ' on ' . $last_seen . '.',
				'Mail providers are reporting on mail sent as ' . $domain . '. The full sender inventory '
				. '— every source sending as this domain and whether it aligned — is in the reports view.',
				array('text' => 'Review the sender inventory.',
					'link' => array('url' => '/plugins/mailbox/admin/admin_mailbox_reports?domain_id=' . intval($model->key),
						'label' => 'Open Reports')));
		}

		if (!$dmarc_seen) {
			return null;
		}
		return $this->r('domain.deliverability_reports', $domain, 'domain', 'Deliverability reports',
			self::OPTIONAL, self::INFO,
			'No provider reports have arrived for ' . $domain . ' yet.',
			'The DMARC record asks providers to mail daily reports about everything sending as this domain. '
			. 'They usually begin within a day or two of publishing the record. If this stays empty for a '
			. 'week, the likely cause is the rua address in the DMARC record pointing somewhere that does '
			. 'not reach this platform — reports arriving is the only proof it is right.');
	}

	/**
	 * Do the published records reject this domain's own mail? True when the
	 * sealed key it holds is not signing, the records reject anything unsigned,
	 * and no ordinary signature is known to work.
	 *
	 * The sealed key alone proves nothing: it stays stored after protection goes
	 * off. Strict records alone prove nothing either: they are what a domain that
	 * sends no mail should publish. $rows are the domain's rows so far.
	 */
	private function ownMailRejected(string $domain, InboundEmailDomain $model, array $rows): bool {
		if ($model->is_protected_identity() || (string)$model->get('ied_dkim_sealed_key') === ''
				|| !$this->strictRecordsPublished($model)) {
			return false;
		}
		foreach ($rows as $row) {
			if (self::isSigningKeyRow($row) && in_array($row['status'], array(self::PASS, self::UNKNOWN), true)) {
				return false;   // it signs, or nobody could look: neither is a reason to alarm
			}
		}
		// A service that cannot report its records gets a row that never read DNS.
		return !($this->dkimPlan()['class'] === null && $this->foreignDkimSigner($domain, $model) !== null);
	}

	/** Is this row about a key that signs the domain's ordinary mail? A service's other records are named for their own purpose. */
	private static function isSigningKeyRow(array $row): bool {
		return preg_match('/^domain\.dkim(_provider)?(\.\d+)?$/', (string)$row['id']) === 1
			&& strpos((string)$row['label'], 'DKIM') === 0;
	}

	/** @param bool $rejecting ownMailRejected()'s answer */
	private function sendProtectionResult($domain, $model, bool $rejecting = false) {
		$label = 'Send protection';
		$signing = (bool)$model->is_protected_identity();

		// THE DANGEROUS ONE. The records say reject anything the sealed key did
		// not sign, and the sealed key is signing nothing — so the domain's own
		// mail is being rejected, accepted by the provider and discarded
		// downstream where nobody sees a bounce. Every other state here is a gap;
		// this one is an outage.
		// The fix opens the task itself: the ceremony when the key exists, or
		// the owner question that comes before it (the Sending identity box
		// leads the Setup page while that is unanswered).
		$finish = array('url' => $model->send_protection_setup_url(), 'label' => 'Finish send protection');

		if ($rejecting) {
			$restore = array('text' => 'Publish the ordinary records, so mail flows the normal way. '
				. 'Do it now; until then receivers throw this domain\'s mail away. '
				. 'Turning send protection on again also makes the published records correct.',
				'link' => array('url' => '/plugins/mailbox/admin/admin_mailbox_setup?domain_id=' . (int)$model->key
					. '&dns_show=1', 'label' => 'Show the records to change'));
			return $this->r('domain.send_protection', $domain, 'domain', $label, self::REQUIRED, self::FAIL,
				'Your DNS is rejecting your own mail from ' . $domain . '.',
				'The published records tell every mail server to reject anything ' . $domain . ' sends that its '
				. 'sealed key did not sign — but send protection is off, so nothing is signing with that key. '
				. 'Mail leaving this domain is being accepted by your provider and then discarded by the '
				. 'recipient, usually with no bounce you would see.',
				$model->send_lock_requested()
					? array('text' => 'Two ways out, and either is fine: finish turning send protection on, which makes '
						. 'the published records correct — or restore the ordinary records so mail flows the normal way. '
						. 'Do one of them now; this state sends nothing.', 'link' => $finish)
					: $restore);
		}

		if (!$signing) {
			return $this->r('domain.send_protection', $domain, 'domain', $label, self::REQUIRED, self::FAIL,
				'Only send while I\'m signed in is not finished for ' . $domain
					. ' — anyone can still send as this domain.',
				'You asked for nobody to be able to send mail claiming to be you — including someone who has '
				. 'broken into this server. That is send protection, and it is not on yet.',
				array('text' => 'Nothing changes for your mail until the last step, and you can stop at any point.',
					'link' => $finish));
		}

		if (!$this->strictRecordsPublished($model)) {
			return $this->r('domain.send_protection', $domain, 'domain', $label, self::REQUIRED, self::WARN,
				'Mail from ' . $domain . ' is signed with your sealed key, but forgeries are not rejected yet.',
				'Only you can sign as this domain now. What is missing is the other side: the DNS records that '
				. 'tell every other mail server to reject anything carrying this domain\'s name without that '
				. 'signature. Until they are published, someone else can still send mail as ' . $domain . '.',
				array('text' => 'Publish the SPF and DMARC records shown on this page. They are safe to publish '
					. 'now — the signature they demand is already on every message you send.'));
		}

		return $this->r('domain.send_protection', $domain, 'domain', $label, self::REQUIRED, self::PASS,
			'Only your sealed key can send as ' . $domain . ', and every other mail server is told to reject '
			. 'anything else.');
	}

	/** The DNS record file of a domain's ordinary on-disk signing key. */
	public static function localSigningKeyPath(string $domain): string {
		return MailboxDkimSigner::localKeyFile($domain, MailboxDkimSigner::STANDARD_SELECTOR . '.txt');
	}

	/** The root helper that destroys one, when this box has been provisioned with it. */
	public static function localSigningKeyHelper(): string {
		return '/usr/local/sbin/joinery-dkim-remove';
	}

	/** The root helper that makes one where a domain has none (provision_relay_main.sh; the mail installer puts it on every box with a mail server). */
	public static function localSigningKeyAddHelper(): string {
		return '/usr/local/sbin/joinery-dkim-add';
	}

	/**
	 * Does an ordinary domain's mail get signed on this box with its on-disk key
	 * (rspamd on a mail server, or the app behind a relay)? Where it does, a
	 * domain with no key there has nothing of its own signing it.
	 */
	public function signsWithLocalKey(): bool {
		return !empty($this->dkimPlan()['local']);
	}

	/** MailboxDkimSigner's answer, asked once per run; the topology tests set it. */
	private function signsStandardInApp(): bool {
		if ($this->signs_standard_in_app === null) {
			$this->signs_standard_in_app = MailboxDkimSigner::signsStandardInApp();
		}
		return $this->signs_standard_in_app;
	}

	/**
	 * Is an ordinary signing key still sitting on this box for a domain whose
	 * sending is supposed to be locked to a sealed key?
	 *
	 * Emitted only for a domain with send protection ON, because that is the
	 * only state in which the file is a problem: before the ceremony the key is
	 * what signs the mail. RECOMMENDED rather than REQUIRED — mail is correct
	 * either way, and the risk is a second usable signing path, not a broken one.
	 */
	private function localSigningKeyResult($domain) {
		$path = self::localSigningKeyPath($domain);
		if ($this->readDkimKey($path) === '') {
			return $this->r('domain.local_signing_key', $domain, 'domain', 'Old signing key destroyed',
				self::RECOMMENDED, self::PASS,
				'No ordinary signing key for ' . $domain . ' remains on this server.');
		}
		$fix = array(
			'text' => 'Destroying it leaves the sealed key as the only way to sign as ' . $domain . '. '
				. 'Nothing else changes: the sealed key already signs everything this domain sends.',
		);
		if (is_file(self::localSigningKeyHelper())) {
			$fix['action'] = array('action' => 'destroy_local_key', 'domain' => $domain,
				'label' => 'Destroy the old signing key');
		} else {
			$fix['command'] = 'sudo bash '
				. PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_dkim.sh')
				. ' --remove ' . $domain;
		}
		return $this->r('domain.local_signing_key', $domain, 'domain', 'Old signing key destroyed',
			self::RECOMMENDED, self::WARN,
			'An ordinary signing key for ' . $domain . ' is still on this server.',
			'Send protection means only ' . $domain . '\'s sealed key should be able to sign as this domain. '
			. 'While this key exists, anything that can post mail through this server\'s local signer can sign '
			. 'as ' . $domain . ' too — without the vault, and without anyone unlocking anything.',
			$fix);
	}

	/**
	 * Run just the protected-identity DNS checks for a domain model, regardless
	 * of whether its ied_is_protected_identity flag is set yet. The enable
	 * ceremony calls this to verify the published DNS shape BEFORE flipping the
	 * flag (publish → verify → activate), so the flag never turns on against an
	 * unpublished record. Returns the same result rows checkDomain emits.
	 *
	 * @return array result rows
	 */
	public function protectedDomainChecks(InboundEmailDomain $model): array {
		$domain = strtolower(trim((string)$model->get('ied_domain')));
		list($txt, $txtOk) = $this->dns(function () use ($domain) { return DnsResolver::getTxt($domain); });
		$spf = $txtOk ? $this->extractSpf($txt) : '';
		return $this->protectedShapeResults($model, $domain, $txtOk, $spf, $txtOk ? $this->spfCount($txt) : 0);
	}

	/**
	 * The rows that gate STARTING TO SIGN, which is a strictly smaller set than
	 * the finished shape (specs/mailbox_fortress_send_protection_completion.md).
	 *
	 * ORDERING IS THE WHOLE POINT. Publishing the strict records first tells the
	 * world to reject anything the sealed key did not sign, while the sealed key
	 * is still signing nothing — so every ceremony run had a window, as long as
	 * DNS propagation, in which the domain's own mail was accepted by the
	 * provider and silently discarded downstream. That window was the design,
	 * not an operator error.
	 *
	 * So signing starts first, needing only:
	 *   - the sealed key's own DKIM record, which asks nobody to reject anything,
	 *   - the forwarding subdomain, so bounces have somewhere to land.
	 * DNS is still ambient at that moment, so mail passes on either signature.
	 * The strict SPF and DMARC come afterwards, by which time the signature they
	 * demand is already on every message.
	 *
	 * The cost of protection lands here as a visible refusal — a locked vault
	 * stops the send with a message — rather than as mail that leaves and dies
	 * somewhere the operator never sees.
	 */
	public function signingReadinessChecks(InboundEmailDomain $model): array {
		$domain = strtolower(trim((string)$model->get('ied_domain')));
		$rows = array(
			$this->protectedDkimResult($domain, $model),
			$this->forwardingSubdomainSpfResult($model),
			$this->forwardingSubdomainMxResult($model),
		);

		// System mail readiness (specs/mailbox_machine_sender_card.md § Prevention):
		// the incident this prevents happened in exactly this order — defaultemail
		// lived on the domain, then the domain was protected, and nothing said a
		// word until cron mail started dropping. RECOMMENDED, so it warns rather
		// than hard-blocks: an owner heading for a deferred posture, or accepting
		// the gap knowingly, may proceed — but past an explicit warning, with the
		// red card waiting on the other side.
		require_once(PathHelper::getIncludePath('includes/MailIdentityGuard.php'));
		$from = trim((string)$this->settings->get_setting('defaultemail'));
		if (MailIdentityGuard::domainOf($from) === $domain) {
			$fix = ($model->key) ? array(
				'link' => array(
					'url'   => '/plugins/mailbox/admin/admin_mailbox_setup?domain_id=' . (int)$model->key
						. '&machine_setup=1',
					'label' => 'Set up the machine sender first',
				),
			) : null;
			$rows[] = $this->r('domain.system_mail_readiness', $domain, 'domain', 'System mail has somewhere to go',
				self::RECOMMENDED, self::WARN,
				'System mail still sends as ' . $from . ' — once send protection is on, every automated email '
				. '(reminders, receipts, notifications) from this site will be refused.',
				'Automated mail sends with nobody signed in, and a protected identity refuses exactly those '
				. 'sends. Move system mail to a machine identity (mail.' . $domain . ') before turning '
				. 'protection on, or accept that automated mail stops.',
				$fix);
		}
		return $rows;
	}

	/**
	 * Does the domain's published DNS already demand the sealed key's signature?
	 *
	 * True when SPF authorizes nothing and DMARC is strict-and-rejecting. This is
	 * what makes "not signing" dangerous rather than merely unfinished: those
	 * records reject the domain's own mail whenever nothing is signing it.
	 */
	public function strictRecordsPublished(InboundEmailDomain $model): bool {
		$domain = strtolower(trim((string)$model->get('ied_domain')));
		list($txt, $txtOk) = $this->dns(function () use ($domain) { return DnsResolver::getTxt($domain); });
		if (!$txtOk) {
			return false;   // an absence of information is never a reason to alarm
		}
		$spf = $this->extractSpf($txt);
		$spf_rejects = ($spf !== '' && $this->spfAuthorizesNothing($spf));

		list($dmarcTxt, $dmarcOk) = $this->dns(function () use ($domain) {
			return DnsResolver::getTxt('_dmarc.' . $domain);
		});
		$dmarc_rejects = false;
		if ($dmarcOk) {
			// A subdomain with no record of its own is under its parent's.
			list($governing, ) = $this->dmarcSeed($domain, self::firstDmarc((array)$dmarcTxt));
			$dmarc_rejects = (bool)preg_match('/(?:^|;)\s*p\s*=\s*reject\b/i', $governing);
		}
		return $spf_rejects && $dmarc_rejects;
	}

	/**
	 * True when an SPF record authorizes no sender at all — a bare `-all`.
	 *
	 * Named for what it answers, not for what it inspects: an earlier
	 * `spfResultOf()` invited its one caller to compare against the wrong
	 * polarity, which silently reported every stranded domain as healthy.
	 *
	 * Only the unambiguous case counts. Anything carrying an include, ip4, a, mx
	 * or a soft `~all` may authorize somebody, and guessing wrong here would
	 * raise a false alarm about a domain that is sending perfectly well.
	 */
	private function spfAuthorizesNothing(string $spf): bool {
		$body = trim(preg_replace('/^v=spf1\s*/i', '', $spf));
		return (strcasecmp($body, '-all') === 0);
	}

	/** How many v=spf1 records a TXT record set holds. */
	private function spfCount(array $txt): int {
		$n = 0;
		foreach ($txt as $t) {
			if (stripos($t, 'v=spf1') === 0) { $n++; }
		}
		return $n;
	}

	/**
	 * More than one SPF record at a name is an error to every receiver
	 * (RFC 7208 4.5, permerror), so SPF fails for all of the domain's mail
	 * whatever either record says. Reading the first one alone would grade a
	 * record the world ignores. $want is the one record to keep, or ''.
	 */
	private function spfDuplicateResult(string $domain, string $label, int $count, string $want,
			string $id = 'domain.spf', string $scope = '', string $severity = self::REQUIRED, string $status = self::FAIL) {
		return $this->r($id, $scope !== '' ? $scope : $domain, 'domain', $label, $severity, $status,
			$domain . ' has ' . $count . ' SPF records — receivers treat that as an error, so SPF fails for all '
			. 'of its mail. Keep one.',
			'Remove every TXT record at ' . $domain . ' that starts v=spf1 except one'
			. ($want !== '' ? ', and make that one ' . $want : '') . '.',
			$want !== '' ? $this->dnsFix('TXT', $domain, $want) : null);
	}

	/** The first v=spf1 record in a TXT record set, or ''. */
	private function extractSpf(array $txt) {
		foreach ($txt as $t) {
			if (stripos($t, 'v=spf1') === 0) { return $t; }
		}
		return '';
	}

	/**
	 * The one assembly of the protected-identity shape — checkDomain (for an
	 * already-enforced domain) and protectedDomainChecks (the ceremony's
	 * pre-activation verify) both emit exactly this list, so the ceremony can
	 * never pass a shape the Setup tab would fail, or vice versa.
	 */
	private function protectedShapeResults(InboundEmailDomain $model, $domain, $txtOk, $spf, int $spf_count = 1) {
		list($dmarcTxt, $dmarcOk) = $this->dns(function () use ($domain) {
			return DnsResolver::getTxt('_dmarc.' . $domain);
		});
		return array(
			$this->protectedSpfResult($domain, $txtOk, $spf, $spf_count),
			$this->providerVerificationResult($domain, $txtOk, $spf, $model),
			$this->forwardingSubdomainSpfResult($model),
			$this->forwardingSubdomainMxResult($model),
			$this->protectedDkimResult($domain, $model),
			$this->protectedDmarcResult($domain, $dmarcOk, $dmarcOk ? $dmarcTxt : array()),
		);
	}

	/**
	 * SPF for a protected domain — INVERTED: the correct shape is one that does
	 * NOT authorize the box. PASS when SPF excludes the box (or there is no SPF),
	 * FAIL when it authorizes the box. REQUIRED: a box-authorizing SPF hands an
	 * attacker an aligned ambient send path with no key at all.
	 */
	private function protectedSpfResult($domain, $txtOk, $spf, int $spf_count = 1) {
		$suggested = 'v=spf1 -all';
		if (!$txtOk) {
			return $this->r('domain.spf', $domain, 'domain', 'SPF excludes this server', self::REQUIRED, self::UNKNOWN,
				'DNS TXT lookup for ' . $domain . ' failed — try again.');
		}
		if ($spf_count > 1) {
			return $this->spfDuplicateResult($domain, 'SPF excludes this server', $spf_count, $suggested);
		}
		if ($spf === '') {
			return $this->r('domain.spf', $domain, 'domain', 'SPF excludes this server', self::REQUIRED, self::PASS,
				'No SPF record authorizes this server for ' . $domain . '.',
				'Publishing an explicit ' . $suggested . ' makes the exclusion unambiguous.',
				$this->dnsFix('TXT', $domain, $suggested));
		}
		list($eval, $address) = $this->spfNamesThisServer($spf, $domain);
		if ($eval === 'pass') {
			return $this->r('domain.spf', $domain, 'domain', 'SPF excludes this server', self::REQUIRED, self::FAIL,
				'SPF authorizes this server (' . $address . ') — a protected identity must exclude it, so a locked box cannot send SPF-aligned mail.',
				'Record: ' . $spf,
				$this->dnsFix('TXT', $domain, $suggested));
		}
		if ($eval === 'unverified') {
			return $this->r('domain.spf', $domain, 'domain', 'SPF excludes this server', self::REQUIRED, self::WARN,
				'SPF policy could not be fully verified — could not confirm the box (' . $address . ') is excluded.',
				'Record: ' . $spf,
				array('text' => 'Confirm no included policy authorizes ' . $address . '; the tightest shape is ' . $suggested . '.'));
		}
		return $this->r('domain.spf', $domain, 'domain', 'SPF excludes this server', self::REQUIRED, self::PASS,
			'SPF does not authorize this server — correct for a protected identity.');
	}

	/**
	 * Closure 4: the protected domain must not be a relay-provider-verified
	 * sending domain — a resting provider API key that can send for the domain
	 * is a resting send capability, exactly like a resting DKIM key.
	 *
	 * TWO CAPABILITIES, NOT ONE, AND THE SECOND IS THE DANGEROUS ONE. This check
	 * used to inspect only the SPF include, treating it as the DNS-visible proxy
	 * for "verified at a provider". Under the shape this domain now publishes
	 * that proxy is worthless: SPF is `-all`, so SPF authorizes nobody and fails
	 * for everyone, and DMARC passes on DKIM ALIGNMENT ALONE. A provider holding
	 * a live DKIM key for the domain therefore still sends mail that aligns
	 * strictly and passes DMARC, no matter what SPF says — so removing the
	 * include closed nothing and turned this row green while the hole it names
	 * stayed open.
	 *
	 * The DKIM half is asked of the provider itself rather than guessed: it
	 * reports the records it issues for the domain, and a record that resolves
	 * is a key that can sign. A short probe of well-known selectors backs that
	 * up for a provider this deployment no longer talks to but which still holds
	 * the domain — the most likely version of this, since switching providers
	 * leaves the old key published.
	 */
	private function providerVerificationResult($domain, $txtOk, $spf, ?InboundEmailDomain $model = null) {
		if (!$txtOk) {
			return $this->r('domain.provider', $domain, 'domain', 'No relay provider authorized', self::REQUIRED, self::UNKNOWN,
				'DNS TXT lookup for ' . $domain . ' failed — try again.');
		}

		// The DKIM half first: it is the one that still passes DMARC.
		$signer = $this->foreignDkimSigner($domain, $model);
		if ($signer !== null) {
			return $this->r('domain.provider', $domain, 'domain', 'No relay provider authorized', self::REQUIRED, self::FAIL,
				'A DKIM key that is not yours is still published for ' . $domain . ' at selector '
				. $signer['selector'] . ($signer['label'] !== '' ? ' (' . $signer['label'] . ')' : '')
				. ' — whoever holds it can send mail as this domain that passes DMARC.',
				'Your DMARC is strict on DKIM alignment, so a message signed with this key and carrying your '
				. 'domain in From is accepted exactly as if your sealed key had signed it. SPF does not enter '
				. 'into it: a protected domain authorizes no sender in SPF, so DMARC rests on the signature '
				. 'alone. This key is a second way to be you.',
				array('text' => 'Delete the ' . $signer['type'] . ' record at ' . $signer['name']
					. ' — the publish box above offers it as a Remove, or do it by hand at your DNS host — '
					. 'and remove ' . $domain . ' as a sending domain at that provider so it cannot be '
					. 'republished. Automated mail belongs on a separate sending subdomain.',
					'dns_record' => array('type' => $signer['type'], 'name' => $signer['name'],
						'value' => '(delete this record)')));
		}
		$provider_hosts = array('mailgun.org', 'sendgrid.net', 'amazonses.com', 'spf.protection.outlook.com',
			'_spf.google.com', 'sparkpostmail.com', 'mailchimp.com', 'servers.mcsv.net', 'sendinblue.com', 'postmarkapp.com', 'smtp2go.com');
		$found = '';
		if ($spf !== '') {
			foreach (preg_split('/\s+/', trim($spf)) as $term) {
				$term = ltrim($term, '+');
				if (stripos($term, 'include:') !== 0 && stripos($term, 'redirect=') !== 0) {
					continue;
				}
				$host = strtolower(substr($term, strpos($term, ':') !== false ? strpos($term, ':') + 1 : strpos($term, '=') + 1));
				foreach ($provider_hosts as $ph) {
					if (strpos($host, $ph) !== false) { $found = $host; break 2; }
				}
			}
		}
		if ($found !== '') {
			return $this->r('domain.provider', $domain, 'domain', 'No relay provider authorized', self::REQUIRED, self::FAIL,
				'SPF authorizes a relay provider (' . $found . ') — a protected identity must not be provider-verified, or a resting API key can send as the domain.',
				'Record: ' . $spf,
				array('text' => 'Remove the provider include from ' . $domain . '\'s SPF and de-verify the domain at the provider. Automated mail belongs on a separate sending subdomain.'));
		}
		return $this->r('domain.provider', $domain, 'domain', 'No relay provider authorized', self::REQUIRED, self::PASS,
			'No provider can send as ' . $domain . ': nothing is authorized in its SPF, and no signing key '
			. 'but yours is published.');
	}

	/**
	 * A published DKIM key for this domain that is NOT the sealed key.
	 *
	 * Selectors cannot be enumerated from DNS — there is no way to ask a zone
	 * which `_domainkey` names exist — so this asks the two sources that can
	 * answer, in order of authority:
	 *
	 *   1. The configured outbound provider, which reports the records it issues
	 *      for this domain. Exact, and covers the live case.
	 *   2. A short probe of selectors well-known providers use, for a provider
	 *      this deployment no longer talks to. NOT EXHAUSTIVE, and never claimed
	 *      to be: a clean result here means nothing was found, not that nothing
	 *      exists. It is a backstop, and the row it produces says what was found
	 *      rather than what is absent.
	 *
	 * The sealed key and its staged rotation are excluded — those are the keys
	 * that are supposed to be there.
	 *
	 * Memoized per domain: the check row and the DNS plan both ask, in the same
	 * request, and the probe is up to sixteen selectors of two lookups each.
	 *
	 * @return array|null ['selector' => .., 'name' => .., 'type' => .., 'label' => ..]
	 */
	private function foreignDkimSigner(string $domain, ?InboundEmailDomain $model): ?array {
		if (array_key_exists($domain, $this->foreign_dkim_cache)) {
			return $this->foreign_dkim_cache[$domain];
		}
		$found = $this->findForeignDkimSigner($domain, $model);
		$this->foreign_dkim_cache[$domain] = $found;
		return $found;
	}

	/** @var array<string,array|null> */
	private $foreign_dkim_cache = array();

	private function findForeignDkimSigner(string $domain, ?InboundEmailDomain $model): ?array {
		$ours = array();
		if ($model !== null) {
			foreach (array('ied_dkim_selector', 'ied_dkim_pending_selector') as $field) {
				$sel = strtolower(trim((string)$model->get($field)));
				if ($sel !== '') { $ours[$sel] = true; }
			}
		}

		// 1. The provider's own answer.
		$class = $this->activeProviderClass();
		if ($class !== null && in_array('DkimRecordSource', class_implements($class) ?: array(), true)) {
			$status = $this->providerDkimStatus($class, $domain);
			if ($status['status'] === 'ok') {
				foreach ((array)($status['records'] ?? array()) as $rec) {
					$name = strtolower(rtrim(trim((string)($rec['name'] ?? '')), '.'));
					// This domain's own key names only: a key for another domain, or for a
					// sending subdomain, does not sign as this one.
					if (!str_ends_with($name, '._domainkey.' . $domain)) { continue; }
					$selector = substr($name, 0, strpos($name, '.'));
					if (isset($ours[$selector])) { continue; }
					$type = $this->dkimSelectorType($name);
					if ($type !== '') {
						return array('selector' => $selector, 'name' => $name, 'type' => $type,
							'label' => (string)$class::getLabel());
					}
				}
			}
		}

		// 2. The backstop probe. Selectors, not providers: several are shared, and
		// naming the wrong vendor in a security row is worse than naming none.
		$known = array('mailo', 'smtp', 'k1', 'k2', 'pic', 's1', 's2', 'google',
			'selector1', 'selector2', 'pm', 'mte1', 'mte2', 'sig1', 'dkim', 'mandrill');
		foreach ($known as $selector) {
			if (isset($ours[$selector])) { continue; }
			$name = $selector . '._domainkey.' . $domain;
			$type = $this->dkimSelectorType($name);
			if ($type !== '') {
				return array('selector' => $selector, 'name' => $name, 'type' => $type, 'label' => '');
			}
		}

		return null;
	}

	/**
	 * Does a `_domainkey` name answer with something that looks like a signing key,
	 * and as what?
	 *
	 * The record type is part of the answer because a plan that removes the key has
	 * to name it: asking for both a TXT and a CNAME removal at one name would leave
	 * a permanently-satisfied row on the page for whichever one is not there.
	 *
	 * @return string '' when no key answers, otherwise 'CNAME' or 'TXT'.
	 */
	private function dkimSelectorType(string $name): string {
		// A CNAME'd selector (SES, and Mailgun's newer setup) delegates the key
		// rather than holding it, and delegating it is just as much a capability.
		list($cname, $cnameOk) = $this->dns(function () use ($name) { return DnsResolver::getCname($name); });
		if ($cnameOk && trim((string)$cname) !== '') {
			return 'CNAME';
		}
		list($txt, $txtOk) = $this->dns(function () use ($name) { return DnsResolver::getTxt($name); });
		if (!$txtOk) {
			return '';   // an absence of information is not evidence of a key
		}
		foreach ((array)$txt as $t) {
			// `v=DKIM1` is optional in the wild — Mailgun omits it — so the public
			// key term is what identifies a key, and an empty p= is a REVOKED key
			// and therefore no capability at all.
			if (preg_match('/(^|;)\s*p\s*=\s*[A-Za-z0-9+\/]/', (string)$t)) {
				return 'TXT';
			}
		}
		return '';
	}

	/**
	 * The SPF the forwarding subdomain needs, by who sends a forwarded message:
	 *   'record' — it leaves with this subdomain in its envelope from a sender
	 *              SPF can name. 'value' is copy-ready, 'mechanism' the
	 *              provider's part of it.
	 *   'none'   — the provider sends with a return address of its own (an API
	 *              provider takes no envelope), so nothing looks here.
	 *   'unnamed' — it leaves with this subdomain in its envelope through a mail
	 *              service whose addresses are not known here.
	 * 'label' is the sender, for row text.
	 *
	 * A relay sends nothing, so its address is in none of them; and where this
	 * box is not the mail server, neither is the box's.
	 */
	private function forwardingSpfPlan(string $domain): array {
		$relay = $this->relayInfo();
		$class = (string)$relay['provider_class'];
		$mech = $this->providerMechanism($class, $domain);
		if ($this->boxIsMailServer()) {
			return array('prescribe' => 'record', 'mechanism' => $mech, 'label' => 'this server',
				'value' => 'v=spf1 ' . $this->spfTerm()
					. ($mech !== '' ? ' ' . $mech : '') . ' -all');
		}
		$label = $relay['label'] !== '' ? $relay['label'] : 'the mail service';
		if ($class !== '' && in_array('ApiSubmissionRelay', class_implements($class) ?: array(), true)) {
			return array('prescribe' => 'none', 'value' => '', 'mechanism' => '', 'label' => $label);
		}
		if ($mech === '') {
			return array('prescribe' => 'unnamed', 'value' => '', 'mechanism' => '', 'label' => $label);
		}
		return array('prescribe' => 'record', 'value' => 'v=spf1 ' . $mech . ' -all',
			'mechanism' => $mech, 'label' => $label);
	}

	/**
	 * The forwarding subdomain's SPF must authorize whatever forwards the mail
	 * (forwardingSpfPlan()). Alias forwarding runs while locked and needs an
	 * SPF-passing envelope for bounce routing. Under the bare domain's aspf=s
	 * this subdomain can never align the identity, so it adds no spoofing
	 * capability.
	 */
	private function forwardingSubdomainSpfResult($model) {
		$domain = (string)$model->get('ied_domain');
		$sub = $model->forwarding_subdomain();
		if ($sub === '' || strcasecmp($sub, $domain) === 0) {
			// REQUIRED: without a dedicated subdomain the SRS envelope falls
			// back to the bare domain, whose protected SPF is v=spf1 -all —
			// every alias-forwarded message would hard-fail SPF at the
			// destination. Activation must block on this.
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::FAIL,
				'No dedicated forwarding subdomain is configured for ' . $domain . '.',
				'A protected domain routes its SRS forwarding envelope through a subdomain (e.g. fwd.' . $domain . ') so forwarding and bounces keep working while locked.',
				array('text' => 'Set the forwarding subdomain on the Protect page.'));
		}

		$plan = $this->forwardingSpfPlan($domain);
		$spfValue = $plan['value'];
		$fwd_mech = $plan['mechanism'];
		list($txt, $ok) = $this->dns(function () use ($sub) { return DnsResolver::getTxt($sub); });
		if ($plan['prescribe'] !== 'record') {
			return $this->forwardingSpfUnneeded($domain, $sub, $plan, $ok ? $this->extractSpf($txt) : '');
		}
		if (!$ok) {
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::UNKNOWN,
				'DNS TXT lookup for ' . $sub . ' failed — try again.');
		}
		$spf = $this->extractSpf($txt);
		if ($spf === '') {
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::FAIL,
				$sub . ' has no SPF record — forwarded mail will fail SPF at the destination.', '',
				$this->dnsFix('TXT', $sub, $spfValue));
		}
		if ($this->spfCount($txt) > 1) {
			return $this->spfDuplicateResult($sub, 'Forwarding subdomain SPF', $this->spfCount($txt),
				strpos($spfValue, 'YOUR_') === false ? $spfValue : '', 'domain.fwd_spf', $domain);
		}
		if (!$this->boxIsMailServer()) {
			// The sender is a service, named by its own terms, not by an address.
			if ($this->spfCoversMechanism($spf, $fwd_mech)) {
				return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::PASS,
					$sub . ' SPF authorizes ' . $plan['label'] . ', which sends forwarded mail.');
			}
			if ($this->spfNamesOnlyTheRelay($spf)) {
				return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::FAIL,
					$sub . ' SPF authorizes only the relay, which sends nothing. ' . $plan['label']
						. ' sends forwarded mail, and it is refused.',
					'Record: ' . $spf, $this->dnsFix('TXT', $sub, $spfValue));
			}
			// Known here is the host mail is handed to, not the addresses the
			// service sends from, so a record it does not cover may still be the
			// right one: said, never replaced.
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::RECOMMENDED, self::WARN,
				$sub . ' SPF does not name ' . preg_replace('/^a:/', '', $fwd_mech) . ', where this site hands over forwarded mail. '
					. 'If your mail service gave you this record, leave it.',
				'Record: ' . $spf);
		}
		$sender_ip = $this->publicIp;
		$sender_label = 'this server';
		if ($sender_ip === '') {
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::UNKNOWN,
				$sub . ' has an SPF record, but the forwarding sender\'s IP could not be determined.');
		}
		$eval = $this->spfAuthorizes($spf, $sub, $sender_ip);
		if ($eval === 'pass') {
			// Colocated forwards also leave through the outbound relay
			// provider, so its mechanism is part of the subdomain's shape too.
			if ($fwd_mech !== '' && !$this->spfCoversMechanism($spf, $fwd_mech)) {
				return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::WARN,
					$sub . ' SPF authorizes ' . $sender_label . ', but not the sending route ('
					. $this->relayInfo()['label'] . ') — forwarded mail sent through it will fail SPF.',
					'Record: ' . $spf,
					$this->dnsFix('TXT', $sub, $spfValue));
			}
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::PASS,
				$sub . ' SPF authorizes ' . $sender_label . ' (' . $sender_ip . ').');
		}
		if ($eval === 'unverified') {
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::WARN,
				$sub . ' SPF policy could not be fully verified — could not confirm it authorizes ' . $sender_label
				. ' (' . $sender_ip . ').', 'Record: ' . $spf,
				array('text' => 'Confirm the policy covers ' . $sender_ip . ', or add ' . $this->spfTerm() . ' directly.'));
		}
		return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::FAIL,
			$sub . ' SPF does not authorize ' . $sender_label . ' (' . $sender_ip . ').', 'Record: ' . $spf,
			$this->dnsFix('TXT', $sub, $spfValue));
	}

	/** Whether an SPF record authorizes the relay in front of this site and nothing else. */
	private function spfNamesOnlyTheRelay(string $spf): bool {
		$relay_ip = $this->fronted() ? (string)$this->topology()['public_ip'] : '';
		return preg_match('/^\s*v=spf1\s+ip[46]:([^\s\/]+)\s+-all\s*$/i', $spf, $named) === 1
			&& IpAddress::same($named[1], $relay_ip);
	}

	/**
	 * Whether a DNS plan may publish $value at the forwarding subdomain.
	 * Publishing replaces the SPF record there. Where a mail service sends, a
	 * record already published may be the one that service gave the owner, so it
	 * is kept; only the relay's, which is wrong, gives way. Two records are an
	 * error either way.
	 */
	private function forwardingSpfPublishable(string $sub, string $value): bool {
		if ($this->boxIsMailServer()) {
			return true;
		}
		list($txt, $ok) = $this->dns(function () use ($sub) { return DnsResolver::getTxt($sub); });
		if (!$ok) {
			return false;
		}
		$spf = $this->extractSpf($txt);
		return $spf === '' || $spf === $value || $this->spfCount($txt) > 1 || $this->spfNamesOnlyTheRelay($spf);
	}

	/**
	 * The forwarding subdomain's SPF row where no record is prescribed. A record
	 * that names the relay alone refuses whatever leaves with this name, since
	 * the relay sends nothing. Where the provider uses its own return address,
	 * that is only a retry over SMTP; with none set up the record touches no mail.
	 */
	private function forwardingSpfUnneeded(string $domain, string $sub, array $plan, string $spf) {
		$only_relay = $this->spfNamesOnlyTheRelay($spf);
		$remove = array('text' => 'Remove the TXT record at ' . $sub . '.');
		if ($plan['prescribe'] === 'none') {
			if ($only_relay && !empty($this->relayInfo()['smtp_fallback'])) {
				return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::RECOMMENDED, self::WARN,
					'When ' . $plan['label'] . ' fails, forwarded mail is sent again over SMTP with this name, and ' . $sub
						. ' SPF authorizes only the relay, which sends nothing: that mail is refused.',
					'Record: ' . $spf, $remove);
			}
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::REQUIRED, self::PASS,
				$plan['label'] . ' sends with its own return address, so ' . $sub . ' needs no SPF record.');
		}
		if ($only_relay) {
			return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::RECOMMENDED, self::WARN,
				$sub . ' SPF authorizes only the relay, which sends nothing: mail forwarded with this name is refused.',
				'Record: ' . $spf, $remove);
		}
		return $this->r('domain.fwd_spf', $domain, 'domain', 'Forwarding subdomain SPF', self::RECOMMENDED, self::INFO,
			'Forwarded mail leaves through a mail service whose addresses are not known here, so no SPF record is prescribed for '
				. $sub . '.',
			$spf !== '' ? 'Record: ' . $spf : 'If your mail service gives you an SPF record, publish it at ' . $sub . '.');
	}

	/**
	 * The forwarding subdomain must RECEIVE mail, not just send it: remote DSNs
	 * are addressed to the SRS envelope (SRS0=...@<subdomain>), so without an MX
	 * pointing back at this deployment's MX host — the relay when fronted, this
	 * box when colocated — bounce handling silently dies and original senders
	 * never learn their mail failed. REQUIRED for the protected shape.
	 */
	private function forwardingSubdomainMxResult($model) {
		$domain = (string)$model->get('ied_domain');
		$sub = $model->forwarding_subdomain();
		$fronted = $this->fronted();
		$t = $this->topology();
		$mxTarget = $fronted
			? ($t['mx_hostname'] !== '' ? $t['mx_hostname'] : 'YOUR_RELAY_MX_HOST')
			: ($this->mailHostname !== '' ? $this->mailHostname : 'YOUR_MAIL_HOST');
		$expect_ip = $fronted ? $t['public_ip'] : $this->publicIp;
		$expect_label = $fronted ? 'the relay' : 'this server';
		if ($sub === '' || strcasecmp($sub, $domain) === 0) {
			return $this->r('domain.fwd_mx', $domain, 'domain', 'Forwarding subdomain MX', self::REQUIRED, self::FAIL,
				'No dedicated forwarding subdomain is configured for ' . $domain . '.', '',
				array('text' => 'Set the forwarding subdomain on the Protect page.'));
		}
		list($mx, $mxOk) = $this->dns(function () use ($sub) { return DnsResolver::getMx($sub); });
		if (!$mxOk) {
			return $this->r('domain.fwd_mx', $domain, 'domain', 'Forwarding subdomain MX', self::REQUIRED, self::UNKNOWN,
				'DNS MX lookup for ' . $sub . ' failed — try again.');
		}
		if (empty($mx)) {
			return $this->r('domain.fwd_mx', $domain, 'domain', 'Forwarding subdomain MX', self::REQUIRED, self::FAIL,
				$sub . ' has no MX record — delivery-failure notices sent to the SRS envelope cannot reach ' . $expect_label . '.', '',
				$this->dnsFix('MX', $sub, $mxTarget, 10));
		}
		$host = strtolower(rtrim($mx[0]['host'], '.'));
		list($mxA, $mxAOk) = $this->dns(function () use ($host, $expect_ip) { return $this->addressesOf($host, $expect_ip); });
		if (!$mxAOk) {
			return $this->r('domain.fwd_mx', $domain, 'domain', 'Forwarding subdomain MX', self::REQUIRED, self::UNKNOWN,
				$sub . ' MX → ' . $host . '. DNS lookup for ' . $host . ' failed — try again.');
		}
		if ($expect_ip === '') {
			return $this->r('domain.fwd_mx', $domain, 'domain', 'Forwarding subdomain MX', self::REQUIRED, self::UNKNOWN,
				$sub . ' MX → ' . $host . '. Cannot confirm it points at ' . $expect_label . ' — its IP could not be determined.');
		}
		if (!IpAddress::in($expect_ip, $mxA)) {
			return $this->r('domain.fwd_mx', $domain, 'domain', 'Forwarding subdomain MX', self::REQUIRED, self::FAIL,
				$sub . ' MX → ' . $host . ' → ' . implode(', ', $mxA) . ', not ' . $expect_label . ' (' . $expect_ip . ').', '',
				$this->dnsFix('MX', $sub, $mxTarget, 10));
		}
		return $this->r('domain.fwd_mx', $domain, 'domain', 'Forwarding subdomain MX', self::REQUIRED, self::PASS,
			$sub . ' MX → ' . $host . ' → ' . $expect_label . '; SRS bounces route back to the router.');
	}

	/**
	 * DKIM for a protected domain: the published selector record must match the
	 * in-app sealed key's public half (ied_dkim_public_dns), NOT rspamd's
	 * on-disk key (which is removed at cutover). REQUIRED — the signature is the
	 * only path to DMARC acceptance for a protected identity.
	 */
	private function protectedDkimResult($domain, $model) {
		$selector = trim((string)$model->get('ied_dkim_selector'));
		$expected = trim((string)$model->get('ied_dkim_public_dns'));
		if ($selector === '' || $expected === '') {
			return $this->r('domain.dkim', $domain, 'domain', 'DKIM record (in-app key)', self::REQUIRED, self::FAIL,
				'Send protection is on but no sealed signing key is provisioned for ' . $domain . '.',
				'Run the Enable protection ceremony from the Domains tab to generate and seal the key.');
		}
		return $this->dkimRecordResult($domain, $selector, $expected, 'domain.dkim', 'DKIM record (in-app key)');
	}

	/**
	 * The staged-rotation gate: PASS only when the PENDING selector's published
	 * DNS record matches the pending sealed key's public half. The rotation
	 * ceremony refuses to cut over (pending → live) until this passes, so the
	 * live, DNS-proven key keeps signing throughout.
	 */
	public function pendingDkimResult(InboundEmailDomain $model): array {
		$domain = strtolower(trim((string)$model->get('ied_domain')));
		$selector = trim((string)$model->get('ied_dkim_pending_selector'));
		$expected = trim((string)$model->get('ied_dkim_pending_public_dns'));
		if ($selector === '' || $expected === '') {
			return $this->r('domain.dkim_pending', $domain, 'domain', 'DKIM record (pending rotation key)', self::REQUIRED, self::FAIL,
				'No rotation is staged for ' . $domain . '.');
		}
		return $this->dkimRecordResult($domain, $selector, $expected, 'domain.dkim_pending', 'DKIM record (pending rotation key)');
	}

	/** Match one published DKIM selector record against an expected value. */
	private function dkimRecordResult($domain, $selector, $expected, $checkId, $label) {
		$rrName = $selector . '._domainkey.' . $domain;
		list($dkimTxt, $ok) = $this->dns(function () use ($rrName) { return DnsResolver::getTxt($rrName); });
		if (!$ok) {
			return $this->r($checkId, $domain, 'domain', $label, self::REQUIRED, self::UNKNOWN,
				'DNS lookup for ' . $rrName . ' failed — try again.');
		}
		$published = '';
		foreach ($dkimTxt as $t) {
			if (stripos($t, 'v=DKIM1') !== false || strpos($t, 'p=') !== false) { $published .= $t; }
		}
		$pubP = $this->extractDkimP($published);
		if ($pubP === '') {
			return $this->r($checkId, $domain, 'domain', $label, self::REQUIRED, self::FAIL,
				'No DKIM record is published at ' . $rrName . '.', '',
				$this->dnsFix('TXT', $rrName, $expected));
		}
		if ($pubP === $this->extractDkimP($expected)) {
			return $this->r($checkId, $domain, 'domain', $label, self::REQUIRED, self::PASS,
				'The published DKIM record matches the sealed key at selector ' . $selector . '.');
		}
		return $this->r($checkId, $domain, 'domain', $label, self::REQUIRED, self::FAIL,
			'The published DKIM record at ' . $rrName . ' does not match the sealed key.', '',
			$this->dnsFix('TXT', $rrName, $expected));
	}

	/**
	 * DMARC for a protected domain: parse and REQUIRE p=reject; aspf=s; adkim=s.
	 * Strict alignment is load-bearing — with relaxed alignment the forwarding
	 * subdomain's box-authorizing SPF would align the bare domain and hand the
	 * ambient capability right back.
	 */
	private function protectedDmarcResult($domain, $ok, $dmarcTxt) {
		if (!$ok) {
			return $this->r('domain.dmarc', $domain, 'domain', 'Strict DMARC (p=reject; aspf=s; adkim=s)', self::REQUIRED, self::UNKNOWN,
				'DNS lookup for _dmarc.' . $domain . ' failed — try again.');
		}
		$record = self::firstDmarc((array)$dmarcTxt);
		list($seed, ) = $this->dmarcSeed((string)$domain, $record);
		$strict = self::foldDmarc($domain, true, $seed);
		$all = array_values(array_filter((array)$dmarcTxt, function ($t) { return stripos(ltrim((string)$t), 'v=DMARC1') === 0; }));
		if (count($all) > 1) {
			return $this->r('domain.dmarc', $domain, 'domain', 'Strict DMARC (p=reject; aspf=s; adkim=s)', self::REQUIRED, self::FAIL,
				'_dmarc.' . $domain . ' has ' . count($all) . ' DMARC records — receivers treat that as no policy at all. Keep one.',
				'Records: ' . implode('  |  ', $all),
				$this->dnsFix('TXT', '_dmarc.' . $domain, $strict));
		}
		if ($record === '') {
			return $this->r('domain.dmarc', $domain, 'domain', 'Strict DMARC (p=reject; aspf=s; adkim=s)', self::REQUIRED, self::FAIL,
				$domain . ' has no DMARC record — a protected identity requires a strict policy.', '',
				$this->dnsFix('TXT', '_dmarc.' . $domain, $strict));
		}
		$tags = array();
		foreach (explode(';', $record) as $pair) {
			$pair = trim($pair);
			if ($pair === '' || strpos($pair, '=') === false) { continue; }
			list($k, $v) = explode('=', $pair, 2);
			$tags[strtolower(trim($k))] = strtolower(trim($v));
		}
		$problems = array();
		if (($tags['p'] ?? '') !== 'reject') { $problems[] = 'p must be reject (is "' . ($tags['p'] ?? '(absent)') . '")'; }
		if (($tags['aspf'] ?? '') !== 's')   { $problems[] = 'aspf must be s (is "' . ($tags['aspf'] ?? '(absent)') . '")'; }
		if (($tags['adkim'] ?? '') !== 's')  { $problems[] = 'adkim must be s (is "' . ($tags['adkim'] ?? '(absent)') . '")'; }
		if (isset($tags['pct']) && $tags['pct'] !== '100') { $problems[] = 'pct must be 100 or absent (is "' . $tags['pct'] . '"), or the rest of the forged mail is only quarantined'; }
		if (isset($tags['t']) && $tags['t'] !== 'n') { $problems[] = 't must be absent (is "' . $tags['t'] . '"), or receivers apply the policy one step down'; }
		foreach (array('sp' => 'subdomains', 'np' => 'names that do not exist') as $k => $what) {
			if (isset($tags[$k]) && $tags[$k] !== 'reject') { $problems[] = $k . ' must be reject or absent (is "' . $tags[$k] . '"), or mail forged from ' . $what . ' under the domain is let through'; }
		}
		if (empty($problems)) {
			return $this->r('domain.dmarc', $domain, 'domain', 'Strict DMARC (p=reject; aspf=s; adkim=s)', self::REQUIRED, self::PASS,
				$domain . ' publishes a strict DMARC policy (p=reject; aspf=s; adkim=s).');
		}
		return $this->r('domain.dmarc', $domain, 'domain', 'Strict DMARC (p=reject; aspf=s; adkim=s)', self::REQUIRED, self::FAIL,
			$domain . ' DMARC is not strict enough: ' . implode('; ', $problems) . '.',
			'Record: ' . $record,
			$this->dnsFix('TXT', '_dmarc.' . $domain, $strict));
	}

	/**
	 * Evaluate the joinery pipe transport: it must exist, run an existing
	 * inbound_email handler script, and use an executable php binary. Returns
	 * a single 'host.transport' result; the first unmet condition wins.
	 */
	private function transportResult($transportLine) {
		$label = 'Joinery pipe transport';
		if ($transportLine === '') {
			return $this->r('host.transport', '', 'host', $label, self::REQUIRED, self::FAIL,
				'The joinery pipe transport is missing from master.cf.', '', $this->installerFix());
		}
		$argvPhp = '';
		$argvScript = '';
		if (preg_match('/argv=(\S+)\s+(\S+)/', $transportLine, $m)) {
			$argvPhp = $m[1];
			$argvScript = $m[2];
		}
		$suffix = 'plugins/mailbox/utils/inbound_email_handler.php';
		if ($argvScript === '') {
			return $this->r('host.transport', '', 'host', $label, self::REQUIRED, self::FAIL,
				'The joinery pipe transport has no runnable command (argv) in master.cf.',
				'Found: ' . $transportLine, $this->installerFix());
		}
		if (substr($argvScript, -strlen($suffix)) !== $suffix) {
			return $this->r('host.transport', '', 'host', $label, self::REQUIRED, self::FAIL,
				'The joinery pipe transport runs the wrong handler — inbound mail is piped to a path '
				. 'that is not this plugin (often a stale path left by a plugin rename).',
				'Runs: ' . $argvScript, $this->installerFix());
		}
		if (!is_file($argvScript)) {
			return $this->r('host.transport', '', 'host', $label, self::REQUIRED, self::FAIL,
				'The joinery pipe transport points at a handler script that does not exist — '
				. 'every inbound message bounces.',
				'Missing: ' . $argvScript, $this->installerFix());
		}
		if ($argvPhp !== '' && !is_executable($argvPhp)) {
			return $this->r('host.transport', '', 'host', $label, self::REQUIRED, self::FAIL,
				'The joinery pipe transport runs a php binary that is not executable here.',
				'php: ' . $argvPhp, $this->installerFix());
		}
		return $this->r('host.transport', '', 'host', $label, self::REQUIRED, self::PASS,
			'The joinery pipe transport runs the inbound email handler.');
	}

	/**
	 * What forwards mail on to another address: mailboxes set to forward, a
	 * domain's catch-all set to forward, and filters with a Forward to action.
	 * Each entry is a short phrase ('2 mailboxes'); empty when nothing does.
	 * Counted only where it is switched on and not deleted.
	 */
	private function forwardingInUse(): array {
		$found = array();
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$counts = array(
				'mailbox' => "SELECT count(*) FROM iea_inbound_email_aliases
					WHERE iea_delete_time IS NULL AND iea_is_enabled = true
					AND iea_delivery_mode IN ('forward', 'forward_and_store')
					AND coalesce(trim(iea_destinations), '') <> ''",
				'catch-all' => "SELECT count(*) FROM ied_inbound_email_domains
					WHERE ied_delete_time IS NULL AND ied_is_enabled = true
					AND ied_catch_all_mode = 'forward' AND coalesce(trim(ied_catch_all_address), '') <> ''",
				'filter' => "SELECT count(*) FROM ief_inbound_email_filters
					WHERE ief_delete_time IS NULL AND ief_is_enabled = true
					AND coalesce(trim(ief_action_forward_to), '') <> ''",
			);
			foreach ($counts as $noun => $sql) {
				$n = (int)$db->query($sql)->fetchColumn();
				if ($n > 0) {
					$found[] = $n . ' ' . $noun . ($n === 1 ? '' : ($noun === 'mailbox' ? 'es' : 's'));
				}
			}
		} catch (\Throwable $e) {
			// A table not there yet (before update_database): nothing forwards.
		}
		return $found;
	}

	/**
	 * How to make the address's reverse DNS name the mail hostname. Reverse DNS
	 * belongs to whoever owns the IP address (the hosting company), never to
	 * the DNS provider that holds the domain, and the fix says so first: a
	 * reader whose domain is elsewhere otherwise looks for it there. A PTR
	 * still at Linode's default names Linode's own screen.
	 */
	private function ptrAlignFix($ptrName, $canonical) {
		$isLinode = (bool)preg_match('/\\.ip\\.linodeusercontent\\.com$|\\.members\\.linode\\.com$/i', $ptrName);
		$where = $isLinode
			? 'In the Linode Cloud Manager, open the Linode for this server, go to the Network tab, and set Reverse DNS '
				. '(RDNS) for ' . $this->publicIp . ' to ' . $canonical . '.'
			: 'In the panel of the company that hosts this server, set Reverse DNS for ' . $this->publicIp
				. ' to ' . $canonical . '.';
		return array('text' => 'Reverse DNS is set where the server is hosted, not where the domain\'s DNS records are kept. '
			. $where . ' The host only accepts ' . $canonical . ' because it already has an A record pointing to '
			. $this->publicIp . '; nothing changes at your DNS provider. This is optional: mail arrives and sends without it. '
			. 'A server created through Server Manager has a Reverse DNS panel on its node page (Overview tab) that does this in one step.');
	}

	/**
	 * The mail setup (install_email.sh) puts Postfix and rspamd right, Postfix's
	 * name from the Mail hostname setting included. Where this machine's root
	 * actor runs, that is one press (a root request, the Plugins page's Run
	 * setup again); with none, it is the root command.
	 */
	private function installerFix() {
		if (RootRequest::actorState() !== 'absent') {
			return array(
				'text' => 'Run this server\'s mail setup again. It takes about a minute.',
				'action' => array('action' => 'run_mail_setup', 'label' => 'Run mail setup again'),
			);
		}
		return array(
			'text' => 'Run the base mail installer on the server as root.',
			'command' => 'sudo bash ' . PathHelper::getIncludePath('plugins/mailbox/provisioning/install_email.sh'),
		);
	}

	private function hostnameFix() {
		if ($this->mailHostname !== '' && RootRequest::actorState() !== 'absent') {
			return array(
				'text' => 'Run this server\'s mail setup again: it gives the mail server the name ' . $this->mailHostname
					. '. It takes about a minute.',
				'action' => array('action' => 'run_mail_setup', 'label' => 'Run mail setup again'),
			);
		}
		$target = $this->mailHostname !== '' ? $this->mailHostname : 'mail.example.com';
		return array(
			'text' => 'Set the Postfix HELO hostname on the server as root.',
			'command' => 'sudo postconf -e "myhostname=' . $target . '" && sudo postfix reload',
		);
	}

	private function dkimFix($domain) {
		// Where the box carries the key-making helper, the key is one press away;
		// otherwise it is made as root.
		if (is_file(self::localSigningKeyAddHelper())) {
			return array(
				'text' => 'Make a DKIM signing key for ' . $domain . ' on this server, then publish the record '
					. 'this row shows.',
				'action' => array('action' => 'make_local_key', 'domain' => $domain, 'label' => 'Make a signing key'),
			);
		}
		return array(
			'text' => 'Generate a DKIM signing key for ' . $domain . ' on the server as root.',
			'command' => 'sudo bash '
				. PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_dkim.sh')
				. ' ' . $domain,
		);
	}

	/**
	 * Describe the resolved outbound relay once per run:
	 * ['mode', 'label', 'provider_class', 'smtp_fallback'] from InboundEmailRouter::describeRelay(),
	 * or all-empty values when the router cannot be built.
	 */
	private function relayInfo() {
		if ($this->relay_info === null) {
			$this->relay_info = array('mode' => '', 'label' => '', 'provider_class' => '', 'smtp_fallback' => false);
			try {
				require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));
				$this->router = new InboundEmailRouter();
				$this->relay_info = $this->router->describeRelay();
			} catch (\Throwable $e) {
				// Relay unresolvable — the plugin.relay check reports that; SPF
				// prescriptions just omit the mechanism.
			}
		}
		return $this->relay_info;
	}

	/** The active outbound provider's class (email_service setting), or null. */
	private function activeProviderClass(): ?string {
		try {
			require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
			$service = EmailSender::activeServiceKey();
			if ($service === '') {
				return null;
			}
			return EmailSender::getDiscoveredProviders()[$service] ?? null;
		} catch (\Throwable $e) {
			return null;
		}
	}

	/**
	 * A provider class's SPF mechanism for a domain, cached per (class, domain)
	 * for the run — per-account providers answer from their API, so each pair
	 * is fetched once.
	 */
	private function providerMechanism(?string $class, string $domain): string {
		if ($class === null || $class === '') {
			return '';
		}
		$key = $class . '|' . $domain;
		if (!array_key_exists($key, $this->spf_mechanisms)) {
			$mech = '';
			try {
				$mech = trim((string)$class::getSpfMechanism($domain));
			} catch (\Throwable $e) {
				error_log('InboundEmailSetupCheck: getSpfMechanism(' . $class . ', ' . $domain . ') failed: '
					. $e->getMessage());
			}
			$this->spf_mechanisms[$key] = $mech;
		}
		return $this->spf_mechanisms[$key];
	}

	/**
	 * The SPF this deployment prescribes for a sending domain, by topology
	 * (specs/mailbox_setup_topology_aware.md Decision 5). Returns:
	 *   'prescribe' — 'record' (value is copy-ready), 'switch_provider' (no
	 *                 record can both work and hide the origin), 'none' (a site
	 *                 container whose providers need nothing in SPF), or
	 *                 'unknown' (the provider's API did not answer).
	 *   'value'     — the copy-ready record ('' unless prescribe = record).
	 *   'mechanism' — the outbound mechanism(s) a published record must cover.
	 *   'label'     — what carries the mail, for row text.
	 *
	 * Colocated: the box's own IP plus every outbound mechanism (forwarding
	 * relay + compose provider). Fronted: the provider's mechanism alone — the
	 * box IP is exactly what the relay hides, and the relay itself sends nothing.
	 */
	private function spfPlan(string $domain): array {
		// The colocated shape, and a site container's: the box's own address
		// only when the box is the mail server; a container's relay hides
		// nothing, so the hidden-origin rule below is not its rule.
		if (!$this->originHidden()) {
			$terms = array('v=spf1');
			if ($this->boxIsMailServer()) {
				$terms[] = $this->spfTerm();
			}
			$mechanisms = array();
			$relay = $this->relayInfo();
			$label = $relay['label'];
			foreach (array($relay['provider_class'], $this->activeProviderClass()) as $class) {
				$mech = $this->providerMechanism($class, $domain);
				foreach ($mech === '' ? array() : preg_split('/\s+/', $mech) as $term) {
					if (!in_array($term, $mechanisms, true)) { $mechanisms[] = $term; }
				}
			}
			if (count($terms) === 1 && empty($mechanisms)) {
				// A site container whose providers send with their own
				// return-path domain (SMTP2GO, Joinery services): the domain's
				// SPF needs nothing from it.
				$class = $this->activeProviderClass();
				$label = ($class !== null) ? $class::getLabel() : $label;
				require_once(PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
				return array('prescribe' => 'none', 'value' => '', 'mechanism' => '', 'label' => $label,
					'note' => (mailbox_outbound_local_label() !== '')
						? 'this site has no working way to send mail yet (see "Where sent mail goes").'
						: $label . ' sends with its own return-path domain.');
			}
			$value = implode(' ', array_merge($terms, $mechanisms, array('-all')));
			return array('prescribe' => 'record', 'value' => $value,
				'mechanism' => implode(' ', $mechanisms), 'label' => $label);
		}

		$class = $this->activeProviderClass();
		$label = ($class !== null) ? $class::getLabel() : 'the configured provider';
		$is_api = ($class !== null)
			&& in_array('ApiSubmissionRelay', class_implements($class) ?: array(), true);
		if (!$is_api) {
			// Compose under a fronted topology refuses non-API providers (the
			// origin would leak) — the SPF fix IS switching providers.
			return array('prescribe' => 'switch_provider', 'value' => '', 'mechanism' => '', 'label' => $label);
		}
		$mech = $this->providerMechanism($class, $domain);
		if ($mech === '') {
			return array('prescribe' => 'unknown', 'value' => '', 'mechanism' => '', 'label' => $label);
		}
		return array('prescribe' => 'record', 'value' => 'v=spf1 ' . $mech . ' -all',
			'mechanism' => $mech, 'label' => $label);
	}

	/**
	 * Which DKIM signing paths carry a domain's mail, by topology
	 * (specs/mailbox_provider_dkim.md). Returns:
	 *   'local'     — this server's rspamd signs what this box submits itself
	 *                 (colocated only; a fronted deployment's compose never
	 *                 rides local Postfix).
	 *   'provider'  — composed mail rides the outbound provider's API, so the
	 *                 correct record is the one the PROVIDER issues.
	 *   'class'     — the provider class when it can report its records
	 *                 (DkimRecordSource), else null (generic guidance).
	 *   'label'     — the provider's display label.
	 */
	private function dkimPlan(): array {
		$class = $this->activeProviderClass();
		$label = ($class !== null) ? $class::getLabel() : 'the configured provider';
		$source = ($class !== null)
			&& in_array('DkimRecordSource', class_implements($class) ?: array(), true);

		if ($this->boxIsMailServer()) {
			return array('local' => true,
				'provider' => $source, 'class' => $source ? $class : null, 'label' => $label);
		}
		// Behind a relay the app signs an ordinary domain's mail itself with the
		// same on-disk key (MailboxDkimSigner), beside the provider's signature.
		// That key's record is prescribed too, or the signature names a record
		// nothing ever asked to have published.
		if ($this->originHidden() && $this->signsStandardInApp()) {
			return array('local' => true,
				'provider' => true, 'class' => $source ? $class : null, 'label' => $label);
		}
		return array('local' => false,
			'provider' => true, 'class' => $source ? $class : null, 'label' => $label);
	}

	/**
	 * The DKIM rows for a domain whose mail is provider-signed: one row per
	 * record the provider requires, each verified against live DNS. A provider
	 * without the DkimRecordSource capability ($class null) gets one generic
	 * row naming it — never a prescription for a local signing key.
	 */
	private function providerDkimRows(?string $class, string $label, string $domain, string $id_base): array {
		if ($class === null) {
			return array($this->r($id_base, $domain, 'domain', 'DKIM record', self::RECOMMENDED, self::WARN,
				'Sent mail is DKIM-signed by ' . $label . ' — publish the DKIM record it issues for ' . $domain . '.',
				$label . ' does not report its required records to this deployment; find them in its dashboard.',
				array('text' => 'Publish the DKIM record ' . $label . ' provides for ' . $domain
					. ' at your DNS provider, then re-check.')));
		}

		$status = $this->providerDkimStatus($class, $domain);
		if ($status['status'] === 'unreachable') {
			$rows = array($this->r($id_base, $domain, 'domain', 'DKIM record (' . $label . ')', self::RECOMMENDED, self::UNKNOWN,
				$this->read_only
					? 'Not asked: a read-only check does not ask ' . $label . ' which DKIM records ' . $domain . ' needs.'
					: 'Could not determine ' . $label . '\'s DKIM records for ' . $domain . ' — its API did not answer. Try again.'));
			// A read-only check still lists the verification step it did not
			// ask about, so a reader knows the step exists.
			if ($this->read_only) {
				$verified = $this->providerSendingDomainRow($class, $label, $domain, $id_base);
				if ($verified !== null) {
					$rows[] = $verified;
				}
			}
			return $rows;
		}
		if ($status['status'] === 'not_registered') {
			$implements = class_implements($class) ?: array();
			$fix = array('text' => 'Add ' . $domain . ' as a sending domain in the ' . $label
				. ' dashboard, publish the records it provides, then re-check.');
			if (in_array('SendingDomainRegistrar', $implements, true)) {
				$fix = array('text' => 'Register ' . $domain . ' at ' . $label . ', then publish the records it provides and re-check.',
					'action' => array('action' => 'register_sending_domain', 'domain' => $domain,
						'label' => 'Register ' . $domain . ' at ' . $label));
			}
			// A provider that refuses an unregistered From domain sends none of
			// this domain's mail: members' own mail included, not only a
			// signature that fails to align.
			if (in_array('RefusesUnregisteredSenderDomains', $implements, true)) {
				return array($this->r($id_base, $domain, 'domain', 'DKIM record (' . $label . ')', self::REQUIRED, self::FAIL,
					$domain . ' is not registered as a sending domain at ' . $label . ', and ' . $label
					. ' refuses mail from addresses at a domain it does not hold — mail from ' . $domain . ' does not leave.',
					'This includes mail members send from their mailboxes at ' . $domain . '.',
					$fix));
			}
			return array($this->r($id_base, $domain, 'domain', 'DKIM record (' . $label . ')', self::RECOMMENDED, self::WARN,
				$domain . ' is not registered as a sending domain at ' . $label
				. ' — mail sent from ' . $domain . ' addresses is signed as another domain and fails DMARC alignment.',
				'', $fix));
		}
		if (empty($status['records'])) {
			$rows = array($this->r($id_base, $domain, 'domain', 'DKIM record (' . $label . ')', self::RECOMMENDED, self::PASS,
				$label . ' reports DKIM configured for ' . $domain . ' with no records left to publish.'));
			$verified = $this->providerSendingDomainRow($class, $label, $domain, $id_base);
			if ($verified !== null) {
				$rows[] = $verified;
			}
			return $rows;
		}

		$rows = array();
		$i = 0;
		foreach ($status['records'] as $rec) {
			$rows[] = $this->providerDkimRecordRow($id_base . ($i > 0 ? '.' . $i : ''), $label, $domain, $rec);
			$i++;
		}
		$verified = $this->providerSendingDomainRow($class, $label, $domain, $id_base);
		if ($verified !== null) {
			$rows[] = $verified;
		}
		return $rows;
	}

	/**
	 * For a provider that refuses a From domain it does not hold, published
	 * records are not enough: the provider must also have verified the domain,
	 * or it still refuses every send. Null for a provider this does not apply to.
	 */
	private function providerSendingDomainRow(string $class, string $label, string $domain, string $id_base): ?array {
		$implements = class_implements($class) ?: array();
		if (!in_array('RefusesUnregisteredSenderDomains', $implements, true) || !is_callable(array($class, 'getSendingDomainState'))) {
			return null;
		}
		$id = $id_base . '.verified';
		$row_label = 'Sending domain verified (' . $label . ')';
		if ($this->read_only) {
			$this->not_asked[] = 'provider_api';
			return $this->r($id, $domain, 'domain', $row_label, self::REQUIRED, self::UNKNOWN,
				'Not asked: a read-only check does not call ' . $label . '.');
		}
		try {
			$state = (string)$class::getSendingDomainState($domain);
		} catch (\Throwable $e) {
			$state = '';
		}
		if ($state === 'active') {
			return $this->r($id, $domain, 'domain', $row_label, self::REQUIRED, self::PASS,
				$label . ' has verified ' . $domain . ' and sends its mail.');
		}
		if ($state === '') {
			return $this->r($id, $domain, 'domain', $row_label, self::REQUIRED, self::UNKNOWN,
				'Could not reach ' . $label . ' to read whether it has verified ' . $domain . ' — try again.');
		}
		$fix = array('text' => 'Once the records above are published, ask ' . $label . ' to check them again.');
		if (is_callable(array($class, 'verifySendingDomain'))) {
			$fix['action'] = array('action' => 'verify_sending_domain', 'domain' => $domain,
				'label' => 'Ask ' . $label . ' to check ' . $domain . ' again');
		}
		return $this->r($id, $domain, 'domain', $row_label, self::REQUIRED, self::FAIL,
			$label . ' has not verified ' . $domain . ' yet (' . $state . '), and refuses its mail until it does.',
			'Publishing the records is not enough on its own: ' . $label . ' checks them on its side.', $fix);
	}

	/**
	 * What a provider record is FOR, in the operator's words — 'DKIM' unless
	 * the provider says otherwise. A provider whose sending domain needs more
	 * than a signing key (SMTP2GO asks for a return-path CNAME too) labels each
	 * record with its own purpose, so the row and the plan name what they are
	 * instead of calling every record DKIM.
	 */
	private function recordPurpose(array $rec): string {
		$purpose = trim((string)($rec['purpose'] ?? ''));
		return $purpose !== '' ? $purpose : 'DKIM';
	}

	/** Verify one provider-required record (TXT by p= body, CNAME by target) against live DNS. */
	private function providerDkimRecordRow(string $id, string $label, string $domain, array $rec): array {
		$type = strtoupper(trim((string)($rec['type'] ?? 'TXT')));
		$name = rtrim(trim((string)($rec['name'] ?? '')), '.');
		$value = trim((string)($rec['value'] ?? ''));
		$purpose = $this->recordPurpose($rec);
		$row_label = $purpose . ' record (' . $label . ')';

		if ($type === 'CNAME') {
			list($target, $ok) = $this->dns(function () use ($name) { return DnsResolver::getCname($name); });
			if (!$ok) {
				return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::UNKNOWN,
					'The DNS lookup for ' . $name . ' failed — try again.');
			}
			if ($target === null || $target === '') {
				return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::WARN,
					$label . ' requires a ' . $purpose . ' record at ' . $name . ' that is not published yet.', '',
					$this->dnsFix('CNAME', $name, $value));
			}
			if (strcasecmp(rtrim((string)$target, '.'), rtrim($value, '.')) === 0) {
				return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::PASS,
					'The ' . $label . ' ' . $purpose . ' record at ' . $name . ' is published.');
			}
			return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::WARN,
				'The record at ' . $name . ' does not match what ' . $label . ' requires.',
				'Published: ' . $target, $this->dnsFix('CNAME', $name, $value));
		}

		list($txt, $ok) = $this->dns(function () use ($name) { return DnsResolver::getTxt($name); });
		if (!$ok) {
			return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::UNKNOWN,
				'The DNS lookup for ' . $name . ' failed — try again.');
		}
		$published = '';
		foreach ($txt as $t) {
			if (stripos($t, 'v=DKIM1') !== false || strpos($t, 'p=') !== false) { $published .= $t; }
		}
		if ($published === '') {
			return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::WARN,
				$label . ' requires a ' . $purpose . ' record at ' . $name . ' that is not published yet.', '',
				$this->dnsFix('TXT', $name, $value));
		}
		$pubP = $this->extractDkimP($published);
		$wantP = $this->extractDkimP($value);
		$match = ($wantP !== '') ? ($pubP === $wantP)
			: (preg_replace('/\s+/', '', $published) === preg_replace('/\s+/', '', $value));
		if ($match) {
			return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::PASS,
				'The ' . $label . ' ' . $purpose . ' record at ' . $name . ' is published and matches.');
		}
		return $this->r($id, $domain, 'domain', $row_label, self::RECOMMENDED, self::WARN,
			'The record at ' . $name . ' does not match what ' . $label . ' requires.',
			'Published: ' . $published, $this->dnsFix('TXT', $name, $value));
	}

	/**
	 * A provider class's DKIM status for a domain, cached per (class, domain)
	 * for the run — the answer comes from the provider's API.
	 */
	private function providerDkimStatus(string $class, string $domain): array {
		$key = $class . '|' . $domain;
		if (!array_key_exists($key, $this->dkim_statuses)) {
			$status = array('status' => 'unreachable', 'records' => array());
			if ($this->read_only) {
				$this->not_asked[] = 'provider_api';
				$this->dkim_statuses[$key] = $status;
				return $status;
			}
			try {
				$status = $class::getDkimStatus($domain);
			} catch (\Throwable $e) {
				error_log('InboundEmailSetupCheck: getDkimStatus(' . $class . ', ' . $domain . ') failed: '
					. $e->getMessage());
			}
			$this->dkim_statuses[$key] = $status;
		}
		return $this->dkim_statuses[$key];
	}

	/**
	 * Whether a published SPF policy covers every term of a prescribed
	 * mechanism ('include:x', 'a:host', 'ip4:...', possibly several
	 * space-separated), expanding the include:/redirect= chain within the
	 * shared 10-lookup budget.
	 */
	private function spfCoversMechanism($spf, $mechanism) {
		foreach (preg_split('/\s+/', trim($mechanism)) as $needed) {
			if ($needed === '') { continue; }
			$lookups = 0;
			if (!$this->spfChainHasTerm($spf, $needed, $lookups)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether an SPF policy (or anything its include:/redirect= chain reaches,
	 * within the shared 10-lookup budget) carries $needed as a term. An
	 * include:/redirect= term also matches a needed include: by target, so
	 * 'include:mailgun.org' is found whether it appears directly or as the
	 * redirect target of an intermediate policy.
	 */
	private function spfChainHasTerm($spf, $needed, &$lookups) {
		$needed_norm = strtolower(ltrim(rtrim($needed, '.'), '+'));
		$needed_target = '';
		if (stripos($needed_norm, 'include:') === 0) { $needed_target = substr($needed_norm, 8); }
		foreach (preg_split('/\s+/', trim($spf)) as $term) {
			$term = ltrim($term, '+');
			if ($term === '' || $term[0] === '-' || $term[0] === '~' || $term[0] === '?') { continue; }
			$term_norm = strtolower(rtrim($term, '.'));
			if ($term_norm === $needed_norm) { return true; }
			$target = '';
			if (stripos($term, 'include:') === 0) { $target = substr($term, 8); }
			elseif (stripos($term, 'redirect=') === 0) { $target = substr($term, 9); }
			if ($target === '') { continue; }
			if ($needed_target !== '' && strcasecmp(rtrim($target, '.'), $needed_target) === 0) { return true; }
			if (++$lookups > 10) { continue; }
			list($txt, $ok) = $this->dns(function () use ($target) { return DnsResolver::getTxt($target); });
			if (!$ok) { continue; }
			$sub_spf = $this->extractSpf($txt);
			if ($sub_spf !== '' && $this->spfChainHasTerm($sub_spf, $needed, $lookups)) { return true; }
		}
		return false;
	}

	private function dnsFix($type, $name, $value, $priority = null) {
		$record = array('type' => $type, 'name' => $name, 'value' => $value);
		if ($priority !== null) {
			// MX priority is its own field in every DNS panel — never baked
			// into the pasteable value.
			$record['priority'] = $priority;
		}
		return array(
			'text' => 'Publish this record at your DNS provider.',
			'dns_record' => $record,
		);
	}

	/** Read a signing key's mail.txt record file and return the assembled record value, or '' . */
	private function readDkimKey($file) {
		if (!is_readable($file)) { return ''; }
		$raw = @file_get_contents($file);
		if ($raw === false) { return ''; }
		// mail.txt is a BIND TXT fragment: "v=DKIM1; k=rsa; p=..." possibly split across quoted strings.
		if (preg_match_all('/"([^"]*)"/', $raw, $m) && !empty($m[1])) {
			return trim(implode('', $m[1]));
		}
		return trim($raw);
	}

	/** Extract the base64 public-key body (p=) from a DKIM record, whitespace-stripped. */
	private function extractDkimP($record) {
		if (preg_match('/p=([A-Za-z0-9+\/=\s]+)/', $record, $m)) {
			return preg_replace('/\s+/', '', $m[1]);
		}
		return '';
	}

	/**
	 * Evaluate whether an SPF record authorizes an IP (the server's public IP
	 * by default; callers pass the relay's IP to test the fronted shape),
	 * expanding include:/redirect= policies recursively within RFC 7208's
	 * 10-DNS-mechanism budget so the verdict is definitive whenever DNS
	 * cooperates. Returns 'pass', 'fail', or 'unverified' (the budget ran out
	 * or a lookup failed before a definitive answer was possible).
	 */
	private function spfAuthorizes($spf, $domain, $ip = null) {
		$ip = ($ip === null) ? $this->publicIp : $ip;
		if ($ip === '') { return 'fail'; }
		$lookups = 0;
		return $this->spfPolicyAuthorizes($spf, $domain, $ip, $lookups);
	}

	/** Recursive worker for spfAuthorizes; $lookups is the shared DNS budget. */
	private function spfPolicyAuthorizes($spf, $domain, $ip, &$lookups) {
		$unverified = false;
		foreach (preg_split('/\s+/', trim($spf)) as $term) {
			$term = ltrim($term, '+');
			if ($term === '' || stripos($term, 'v=spf1') === 0) { continue; }
			// Fail/softfail/neutral-qualified mechanisms never authorize.
			if ($term[0] === '-' || $term[0] === '~' || $term[0] === '?') { continue; }
			$sub_target = '';
			if (stripos($term, 'include:') === 0) { $sub_target = substr($term, 8); }
			elseif (stripos($term, 'redirect=') === 0) { $sub_target = substr($term, 9); }
			if ($sub_target !== '') {
				if (++$lookups > 10) { $unverified = true; continue; }
				list($txt, $ok) = $this->dns(function () use ($sub_target) { return DnsResolver::getTxt($sub_target); });
				if (!$ok) { $unverified = true; continue; }
				$sub_spf = $this->extractSpf($txt);
				if ($sub_spf === '') { continue; } // no policy there — authorizes nothing
				$sub = $this->spfPolicyAuthorizes($sub_spf, $sub_target, $ip, $lookups);
				if ($sub === 'pass') { return 'pass'; }
				if ($sub === 'unverified') { $unverified = true; }
				continue;
			}
			if (stripos($term, 'ip4:') === 0 || stripos($term, 'ip6:') === 0) {
				if (IpAddress::inPrefix($ip, substr($term, 4))) { return 'pass'; }
			} elseif ($term === 'a' || stripos($term, 'a:') === 0) {
				if (++$lookups > 10) { $unverified = true; continue; }
				$host = ($term === 'a') ? $domain : substr($term, 2);
				list($ips, $ok) = $this->dns(function () use ($host, $ip) { return $this->addressesOf($host, $ip); });
				if (!$ok) { $unverified = true; continue; }
				if (IpAddress::in($ip, $ips)) { return 'pass'; }
			} elseif ($term === 'mx' || stripos($term, 'mx:') === 0) {
				if (++$lookups > 10) { $unverified = true; continue; }
				$host = ($term === 'mx') ? $domain : substr($term, 3);
				list($mx, $ok) = $this->dns(function () use ($host) { return DnsResolver::getMx($host); });
				if (!$ok) { $unverified = true; continue; }
				foreach ($mx as $rec) {
					list($mxips, $ok2) = $this->dns(function () use ($rec, $ip) {
						return $this->addressesOf(rtrim($rec['host'], '.'), $ip);
					});
					if (!$ok2) { $unverified = true; continue; }
					if (IpAddress::in($ip, $mxips)) { return 'pass'; }
				}
			}
		}
		return $unverified ? 'unverified' : 'fail';
	}

	/** Detect the server's public IP, its IPv6 one where it has no IPv4. Returns [ip, isPrivate]. */
	private function detectPublicIp() {
		$configured = trim((string)$this->settings->get_setting('mailbox_public_ip'));
		if ($configured !== '') {
			return array($configured, $this->isPrivateIp($configured));
		}
		$ip = '';
		$sock = @stream_socket_client('udp://8.8.8.8:53', $errno, $errstr, 1);
		if ($sock) {
			$name = @stream_socket_get_name($sock, false);
			@fclose($sock);
			if ($name && strrpos($name, ':') !== false) {
				$ip = substr($name, 0, strrpos($name, ':'));
			}
		}
		if ($ip === '') {
			$ip = $this->publicIpv6();
		}
		return array($ip, $ip !== '' && $this->isPrivateIp($ip));
	}

	private function isPrivateIp($ip) {
		return $ip !== ''
			&& filter_var($ip, FILTER_VALIDATE_IP) !== false
			&& !IpAddress::isPublic($ip);
	}
}
