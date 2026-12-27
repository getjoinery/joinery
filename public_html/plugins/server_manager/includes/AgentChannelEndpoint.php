<?php
/**
 * AgentChannelEndpoint — the plane's side of the agent channel.
 *
 * A node's agent polls this plane outbound over HTTPS, claims one primitive
 * job at a time, and posts the result back (specs/agent_on_node_architecture.md
 * §3.1, component D).
 *
 * Nine endpoints, all POST, all under /api/v1/agent/:
 *   join         node-initiated enrollment (Phase 1.5, decision A6): the node
 *                hands over the PUBLIC half of a keypair it generated and
 *                kept, plus a claimed name. NO secret exists in this exchange
 *                — a human approves the request after comparing the key
 *                fingerprint shown here against the node's own panel.
 *   join_status  the node asking where its request stands (keyed by its own
 *                public key — unauthenticated, because until approval there
 *                is no identity to authenticate)
 *   claim        signed; returns at most one job addressed to the signing node
 *   result       signed; the terminal report for one job
 *   leave        signed; the node ending the pairing from its own side — the
 *                same forgetting the plane-side Disconnect performs
 *   quiet        signed; the node saying its agent is being switched off
 *   job_status   signed; whether a job the node is holding is still wanted.
 *                Asked while the node waits for its own operator's approval,
 *                so a job withdrawn here takes its approval request off the
 *                node's page. It can only stop a job, never approve one
 *   artifact     signed; the bytes of the agent's next binary, and of the
 *                signed support bundle. A DELIVERY ROUTE, NOT A TRUST CHANGE —
 *                see handle_artifact()
 *
 * These deliberately do NOT live under /api/v1/management/*. That family runs
 * the other way — this plane calling in to a node's web tier — and §3.5.4 pins
 * it status-only with a test that fails on a new endpoint. Hanging claim/result
 * there would break that pin on the first day.
 *
 * WHO IS HOSTILE HERE: the node. A compromised node is the likeliest breach
 * anywhere in this system and it holds a pairing credential (§3.5.8), so
 * everything arriving here is attacker-controllable input: schema-validated,
 * size-capped, and never interpolated anywhere. In particular the result
 * endpoint NEVER accepts a pre-built envelope — it re-encodes the validated
 * data object itself, so a node cannot hand the plane a payload the plane will
 * store verbatim and later parse as its own.
 *
 * @version 1.77 - a claim's update_state sets or clears mgn_agent_update_since
 * @version 1.76 - how many joins may wait is counted by where they came from (WaitingRequests), for a new request and
 *                for one that is asked again after it ran out, which is then recorded as asked from where it was
 * @version 1.75 - a result moves the staged rollout its job belongs to on now, as it does a site copy
 * @version 1.74 - forgetAgent()'s own note says what a disconnect means: no job runs until the agent pairs again
 * @version 1.73 - the claim takes the release the node's site runs (site_release, agent 1.156.0) and keeps it as the
 *   node's version: a site does not say it in public
 * @version 1.72 - isThisMachine() reads IpAddress::ofThisMachine(), which answers inside PHP's fence
 * @version 1.71 - a joining node's address is judged by IpAddress::isPublic(); refuse_unsigned() declares that it
 *   never returns
 * @version 1.70 - recordLeave marks a goodbye that follows no move asked from here (mgn_agent_left_unasked);
 *                 approveJoin clears the mark. The goodbye says where the agent is going (moved_to, agent
 *                 1.154.0): a move counts only when the goodbye names the address this plane asked for
 * @version 1.69 - root_access is accepted from an older agent and not stored (specs/remove_emergency_root_access.md)
 * @version 1.68 - a join may carry site_domain, the site's own domain, kept on the request (ajr_site_domain)
 * @version 1.67 - approveJoin opens no backup folder: a node is given one where it is made, or when its
 *                Joinery checks are switched on (1.66 opened one for every joining node without one)
 * @version 1.65 - a reported job's broker run, left open by the node, is aborted as the result arrives
 * @version 1.64 - setup_progress on the claim (agent 1.138.0, capped at 8 KiB here, 4 KiB sent), stored in mgn_setup_progress
 *                through setup_progress_of(), whose patterns end at \z (specs/wizard_help_from_getjoinery.md)
 * @version 1.63 - the claim accepts every unseal daemon word the incident source reads (swap_refused was refused,
 *                 and the whole claim with it): the pattern is built from IncidentSourceUnsealDaemon::STATES
 * @version 1.62 - approveContainerSiteJoin(): a Starter site's join, approved for its own node after the host check (hosting_launch S4)
 * @version 1.61 - a site_create job's admin password slot (__SM_ADMIN_PASSWORD_<provision>__) is opened from the
 *                 provision's sealed column at hand-out, never stored in the job (specs/starter_tier.md)
 * @version 1.60 - the claim takes the site's unseal daemon in one word (agent 1.112.0) and keeps it (specs/unseal_daemon.md WP3)
 * @version 1.59 - the quiet endpoint is gone: no agent is switched off, so none says it is going quiet
 * @version 1.58 - the claim takes the node's X-Wing key and its agent key's signature (agent 1.99.0) and keeps it when verified
 *                (a new signature over the same key too); forgetAgent and approveJoin clear it
 * @version 1.57 - the channel's writes run as the server's own (server_initiated_write): no person is behind them
 * @version 1.56 - root_access: the node reports its owner's emergency root access answer (on|off), stored in
 *                 mgn_agent_root_access only when it is one and differs; absent for an agent before 1.94.0
 *                 (specs/implemented/beta_break_glass_root_access.md 5.1)
 * @version 1.55 - an approved join keeps the machine's reported addresses on its node (mgn_addresses);
 *                 a declared body that is missing is RequestBodyIncomplete (400) unless it was over post_max_size
 *                 (RequestBody), so a stalled agent connection is not reported as an oversized request
 * @version 1.54 - a node running a live-proof test build (mgn_agent_test_build) is offered none of this plane's agents
 *                 or bundles: it trusts only its run's throwaway key (fleet_security_patching WP7, Q8)
 * @version 1.53 - leave records the goodbye on the node (mgn_agent_left_time) and, after a move this plane asked
 *                 for, the management node it went to (mgn_agent_left_to); approveJoin clears both
 * @version 1.52 - a job is addressed to the node id its claim was signed as, which a moved machine still holds
 *                 as its own; the agent refuses any other (found in the site copy final test's C3)
 * @version 1.51 - a machine of a live switch-over that signs as the node with the key of the copy's row (the
 *                 old machine after the take-over, the copy's after going back) is that row's (moved_machine(),
 *                 B14); a body's node_id is compared with the id signed as
 * @version 1.50 - release_archive: a release's whole core archive, streamed, for a host installing a site
 *                 from it (site_install, specs/site_container_engine.md D9); metered as a body
 * @version 1.49 - escrow: /api/v1/agent/escrow/* goes to EscrowEndpoint, signed by an encrypted data
 *                root's unlock identity (specs/hosted_data_promise_disk_encryption.md D3)
 * @version 1.48 - a claim can say idle (agent 1.72.0): the agent runs nothing and holds no undelivered result,
 *                 so any job this plane still has as running for the node was lost, and is failed as lost at
 *                 once (ManagementJob::markLost) instead of holding the node's queue for its whole budget. A
 *                 result may land on a job failed as lost (load_reportable_job): what the node did replaces
 *                 'lost'. The poll's sweep fails a claim past its budget (failStaleClaims), never requeues it.
 *                 A late take_node_id result never swaps rows (the copy dropped its staged identity), and a
 *                 late result is not folded over a newer job of its type that finished since (reviewer2 F1, F6).
 * @version 1.48 - a release_file request may name the sha256 its manifest lists; the file is then found by hash
 *                across the published core archives (ReleaseManifestSource::read_file_by_hash) and the version
 *                is only a hint, so a node rolled back under a newer manifest gets the bytes it will accept
 * @version 1.47 - release_file artifact kind (one of five deployment files from a core archive) and the claim's
 *                script_trust_files list, for restore_release_file and the poll's file report
 * @version 1.46 - a join and a claim can say container: the node is named and placed as a container site (ManagedNode::adopt_reported_container)
 * @version 1.45 - node_address_for_join() skips the shared range 100.64.0.0/10: a Tailscale address
 *                 reported first was recorded as a joined node's host (jeremytunnell-vps, 2026-10-10)
 * @version 1.44 - the plane joining itself takes its slug from the claimed name (the site's name, or the slug a
 *                 move_to_plane carries) and only its display name from this site's host
 * @version 1.43 - a backup or re-upload job's slot is a broker run opened at hand-out (__SM_BROKER_<space>_<kind>__,
 *                 NodeBroker); per-run key minting and the node and main credential slots are gone, and a job
 *                 still naming one is refused (specs/storage_targets.md WP5)
 * @version 1.42 - adoptJoin() makes the node and approves the join in one transaction: a step that fails
 *                 leaves no node without its key behind, and the request stays pending for a retry
 * @version 1.40 - approveProvisionSiteJoin(): a provisioned machine's site-agent join approved against the provision's site node (dashboard, JoinAutoApproval)
 * @version 1.39 - a joined node is given its storage space on the target Where new backups go names, once saved
 * @version 1.39 - a claim carries bundle_state, a siteless machine's verdict on the support bundle, stored as
 *                mgn_agent_bundle_state and raised as plane:agent_bundle_refused (release_transparency, WP7 review)
 * @version 1.38 - a provision's host agent is recognised by CustomerCloudProvision::host_agent_name() (the site
 *                name and -host, as install.sh names it), not the slug, which the install form sets apart
 * @version 1.37 - a node made by a join is given the target Where new backups go names
 * @version 1.36 - a credential slot naming a target switched off or deleted is refused at pickup:
 *                every slot is a write credential, and such a target takes no more writes
 * @version 1.35 - a claim carries update_state and update_offered, where the agent's own self-update
 *                stands; a refusal is raised as an incident (release_transparency O7)
 * @version 1.34 - the artifact endpoint serves agent_statement, the release statement beside the agent
 *                manifest, so a machine with no site tree can check its next binary against the
 *                public log (release_transparency WP5)
 * @version 1.33 - the channel's limit is counted per agent: a request a node's signature proves goes
 *                 in that node's own bucket (api_agent_node), and only one that proves no node goes
 *                 in its address's (api_agent). A multi-tenant host's sites share an address, so
 *                 one site's misbehaving agent no longer silences the rest: an address over its
 *                 limit still lets in a request whose signature verifies (multi_tenant_docker_hosts S23).
 *                 Artifact body fetches are counted per node too.
 * @version 1.32 - a take_node_id result's swap is made before the site copy it belongs to moves on, so the
 *                 switch-over judges the step by the swap (site_copy.md WP7a)
 * @version 1.31 - job_status: a node waiting for its operator's approval asks whether the job is still
 *                 wanted, and stops waiting when it was cancelled here (site_copy.md B42)
 * @version 1.30 - a site copy's step result advances its copy at once (SiteCopyRunner::job_finished; site_copy.md B40)
 * @version 1.29 - a case is an incident (incident_triage.md WP1): stored with its plain title and
 *                severity, and its opening and its close recorded as timeline events
 * @version 1.28 - a take_node_id result is answered with node_id_taken when the row swap was made (site copy WP8)
 * @version 1.27 - a claim reports claim_bytes, the largest claim its agent reads (1.45.0); the job handed out
 *                 is held to it, up to MAX_CLAIM_BODY, and a claim without it to MAX_JOB_BODY. A chain job
 *                 an agent without it cannot take (over 64 links) fails at dispatch naming the update
 * @version 1.26 - a join carries the site's web root (agent 1.44.0): kept on the request when it is one
 *                (ManagedNode::valid_web_root), and approveJoin() fills an empty mgn_web_root from it, so a
 *                node made from a join hosts a site and is backed up
 * @version 1.25 - known_claim_fields(): a claim field this plane does not know is set aside unread, not a
 *                 refusal of the whole claim, so an agent newer than its management node keeps reporting
 *                 its vocabulary (specs/agent_recipes_and_vocabulary.md, Different agent versions).
 * @version 1.24 - record_result(): a result is recorded and folded outside the HTTP handler; a failed
 *                 (or refused) result is folded as it arrives, through JobResultProcessor::process_if_due,
 *                 like a completed one; terminal control codes are stripped from the data, log and
 *                 refusal reason before anything is stored (strip_terminal_codes)
 * @version 1.23 - the join spec declares the addresses list the join has carried since 1.17, so the
 *                 strict validator stops refusing every join from an agent that sends one; the
 *                 validator gains the 'list' type; the spec is public so a test holds the agent's
 *                 real payload against it
 * @version 1.22 - server_manager: the node reports at poll whether the Server Manager plugin is
 *                 active there (active|inactive), the fact that makes it a management node; absent
 *                 for an agent before 1.37.0
 * @version 1.21 - adoptJoin places the node (ManagedHost::place_node): a join links an existing
 *                 placement record at its address and mints none — a bare machine has no host row
 * @version 1.20 - log_access: the node reports whether its owner lets this plane read its logs (on|off),
 *                stored in mgn_agent_log_access so the Logs action is disabled with the owner's reason
 *                before a job is queued (specs/agent_log_access.md §1, reported at poll)
 * @version 1.19 - a recipe entry may carry the check's last verdict after the mode (fail2ban:armed:fail),
 *                 a closed set (RECIPE_VERDICTS) dropped from an entry that cannot have been checked
 *                 (not-applicable); recipe_verdicts_of() reads it for the Host card and the fleet notice
 * @version 1.18 - a case that changed nothing is not saved on every poll: an open case is re-stamped as
 *                 seen at most every CASE_SEEN_INTERVAL and a closed summary is never written; a note is
 *                 taken when its time is newer even if the node's count restarted lower (the count never
 *                 goes down)
 * @version 1.17 - a join carries the machine's addresses (ajr_addresses, validated as addresses, at most
 *                 AgentJoinRequest::MAX_ADDRESSES); approval matches the placement record by any of them
 *                 and keys the node by the placement's host, so a dual-stack host joining over IPv6 links
 *                 the record its containers already point at instead of minting a second one
 * @version 1.16 - a recipe's mode may be not-applicable: a host-scoped recipe reported by an agent
 *                 inside a container, whose subject (the host's units) it cannot see; the Host
 *                 card says so instead of the recipe answering unknown every ten minutes
 * @version 1.15 - a claim carries the node's cases: for each source, the most recent escalation a recipe
 *                 opened, open or closed, with its body until one claim carrying it succeeds. Intake
 *                 (intake_cases) caps and re-validates every field, stores a new id, appends to a known
 *                 one, records the close the node reports, holds at most one open case per source per
 *                 node and refuses the rest. The plane never closes a case itself and never answers
 * @version 1.14 - a claim carries the node's recipe list with each recipe's mode (report-only or armed),
 *                 validated and normalised like the vocabulary and stored in mgn_agent_recipes, so the
 *                 node page shows which recipes a node runs on its own clock and whether they act
 * @version 1.13 - adoptJoin adopts a provision's HOST join (claim <slug>-host, provider check passed) as a machine-posture node at the
 *                instance's IPv4, so the placement links; a provision's site join is still sent to the node page
 * @version 1.12 - adoptJoin(): a join for a machine with no node record is approved by making the
 *                 record from the request, then approveJoin() as ever; a join from this machine's
 *                 own address is the plane joining itself, named for the site and carrying its URL
 * @version 1.11 - a join records the client address the plane can vouch for (SessionControl::get_client_ip
 *                 for auth: the Cloudflare header only from a verified edge), so a join from a
 *                 provisioned machine can be matched to its instance and checked with the provider
 * @version 1.10 - the channel fills the api_agent bucket it is checked against: one request-log
 *                 row per request at shutdown, carrying the outcome, for everything except a
 *                 successful claim (the steady-state poll). The bucket had no writer, so the
 *                 limit in apiv1.php could never fire
 * @version 1.9 - a claim carries the node's own vocabulary and bundle version, and the plane
 *                records both. A version number is a GUESS about what a node can do; the node's
 *                own list is not (the first apply_update rollout guessed, and nine agents refused)
 * @version 1.8 - artifact endpoint: a machine with no site tree fetches its agent binary and its
 *                signed support bundle over the channel it already polls. The plane serves bytes
 *                it cannot sign — verification stays in the agent, against its baked-in key
 * @version 1.7 - a claim carries the agent's version and the plane records it, so the column
 *                tracks what is running instead of what first paired; and a completed result is
 *                folded into the node's columns on arrival rather than at the next page view
 * @version 1.6 - credential slots resolve at claim time: the job row keeps the placeholder, the
 *                credential exists only inside the signed hand-out response
 * @version 1.5 - quiet endpoint: a node says it is going quiet when its agent is switched off,
 *                so deliberate silence stops reading as breakage. Not a leave — the pairing stands
 * @version 1.4 - leave endpoint: the node ends the pairing from its own side (either side can
 *                disconnect); forgetAgent() is the one place both endings converge
 * @version 1.3 - a connected agent claims jobs unconditionally: the per-node routing flag is gone
 *                (hard cutover, owner-set) — approving the join is the routing decision
 * @version 1.2 - enrollment is a node-initiated join with no shared secret (Phase 1.5, A6):
 *                join + join_status replace pair, and the pairing-token machinery is deleted
 * @version 1.4 - a node reports script_trust on every poll, so one that is refusing with no job
 *                dispatched to it is still visible; absent stays absent and never reads as healthy
 * @version 1.3 - release_manifest artifact kind: a node whose signed tree manifest has become
 *                unusable fetches a good one over the channel and verifies it against its own
 *                compiled-in key, instead of needing a human on the box (spec: manifest trust recovery)
 * @version 1.2 - a refusal that means the node can no longer verify its own scripts is recorded
 *                on the node as it arrives, not left to be read off individual job failures
 * @version 1.1 - the node's outcome is recorded verbatim in mjb_agent_outcome, so a refusal is
 *                countable without matching error-message text
 * @version 1.0
 */

class AgentChannelEndpoint {

	/**
	 * The raw request body, read exactly once.
	 *
	 * It is needed twice — decoded into a body, and hashed for the signature —
	 * and php://input being re-readable is a property of the request's content
	 * type rather than a guarantee. Reading it once removes the question.
	 */
	private static $raw_body = null;

	// ── Size caps ──
	//
	// Two limits, for opposite reasons, and merging them is the bug the pattern
	// exists to prevent. MAX_REQUEST_BODY defends THIS PLANE from a node that
	// will not stop typing. MAX_JOB_BODY bounds what the plane hands back, and
	// is deliberately smaller: a job is a name and a few validated parameters,
	// while a result carries collected output. The agent enforces the same two
	// numbers from its own side.
	const MAX_REQUEST_BODY = 262144;  // 256 KiB — node → plane
	const MAX_JOB_BODY     = 65536;   // 64 KiB — plane → node
	const MAX_STATEMENT_BYTES = 1048576; // 1 MiB — the release statement, as the agent caps it (releaselog.go)

	// The most a claim may carry, to an agent that reports reading that much
	// (claim_bytes; agentMaxClaimBody). A long backup chain's signed links do
	// not fit under MAX_JOB_BODY. Every other answer keeps MAX_JOB_BODY, and so
	// does a claim from an agent that reports nothing.
	const MAX_CLAIM_BODY = 1048576; // 1 MiB — plane → node, claim only

	/** The largest claim this agent reads: what its claim reports, bounded; MAX_JOB_BODY when it reports none. */
	public static function claim_body_limit(array $claim) {
		$reported = (int)($claim['claim_bytes'] ?? 0);
		return ($reported > self::MAX_JOB_BODY) ? min($reported, self::MAX_CLAIM_BODY) : self::MAX_JOB_BODY;
	}

	/**
	 * Why this job cannot go to an agent whose claim reports $claim, or '' when
	 * it can. A chain job's link count is the one bound that is not bytes: an
	 * agent that reports no claim_bytes predates 1.45.0 and takes 64 links.
	 */
	public static function dispatch_refusal(array $claim, $primitive, $params, int $encoded_bytes, $node) {
		$limit = self::claim_body_limit($claim);
		$older = !isset($claim['claim_bytes']);
		$update = $older ? ' ' . AgentVocabulary::needs_newer_agent_text($node, []) : '';
		if ($encoded_bytes > $limit) {
			return 'This job is larger than the ' . $limit . '-byte limit this node\'s agent will read, '
				. 'so it was never dispatched.' . $update;
		}
		$links = is_array($params) ? count((array)($params['artifact_urls'] ?? [])) : 0;
		if ($older && in_array((string)$primitive, ManagementJob::CHAIN_WORDS, true)
				&& $links > ManagementJob::CHAIN_LINKS_BEFORE_CLAIM_BYTES) {
			return "This chain has {$links} objects; this node's agent takes "
				. ManagementJob::CHAIN_LINKS_BEFORE_CLAIM_BYTES . ', so it was never dispatched.' . $update;
		}
		return '';
	}

	/** Log text kept from one result. Bounded by construction, like the params. */
	const MAX_LOG_BYTES = 131072;

	/**
	 * The vocabulary a node may report on a claim. Generous against the real
	 * number (a few dozen names of a few dozen characters) and bounded anyway:
	 * everything a node sends is attacker-controllable, including a list whose
	 * only job is to be informative.
	 */
	const MAX_VOCABULARY_BYTES = 4096;
	const MAX_VOCABULARY_NAMES = 200;

	/**
	 * The cases a node may report on a claim (specs/agent_tier1_recipes.md,
	 * "The case"; "A case is untrusted input to the plane"). The whole field
	 * is bounded as JSON, then per entry: how many a claim may carry, how
	 * many a node may hold open, and how long any text it contains may be.
	 * The agent caps the same fields from its own side before they leave;
	 * these are the plane's own numbers and do not trust that.
	 */
	const MAX_CASES_BYTES          = 65536;
	const MAX_CASES_PER_CLAIM      = 4;
	const MAX_OPEN_CASES_PER_NODE  = 8;
	const MAX_CASE_TEXT            = 512;
	const MAX_CASE_ATTEMPTS        = 10;
	/** An open case that changed nothing is re-stamped as still seen no more often than this (seconds). */
	const CASE_SEEN_INTERVAL       = 600;
	const MAX_CASE_ATTEMPT_DETAIL  = 1024;
	/** Sources a case may name that are not a recipe the node reports. */
	const CASE_SOURCES = ['classifier:unexplained_root'];
	/** The outcomes an attempt in a case body may carry. Anything else reads as unknown. */
	const CASE_ATTEMPT_OUTCOMES = ['repaired', 'failed', 'report-only', 'interrupted'];

	/**
	 * What the artifact endpoint may be asked for. A flat, closed set — a node
	 * names one of these and nothing else, so nothing it sends is ever resolved
	 * as a path on this plane.
	 */
	/** The plane's own agent and bundle, which a node running a live-proof test build is not offered. */
	const OWN_BUILD_KINDS = ['agent_manifest', 'agent_statement', 'agent_binary', 'bundle_manifest', 'bundle_body'];

	const ARTIFACT_KINDS = ['agent_manifest', 'agent_binary', 'agent_statement', 'bundle_manifest', 'bundle_body',
		'release_manifest', 'release_file', 'release_archive'];

	/** Chunk size for streaming an artifact out. Bounds this plane's memory, not the transfer. */
	const ARTIFACT_CHUNK_BYTES = 262144;

	/** How far a signed request's clock may be from ours. */
	const MAX_CLOCK_SKEW_SECONDS = 300;

	/** Suggested poll cadence. The agent clamps it to its own compiled range. */
	const SUGGESTED_POLL_INTERVAL = 15;

	/** The endpoints a node's signature authenticates. join and join_status prove no node. */
	const SIGNED_ENDPOINTS = ['claim', 'result', 'leave', 'artifact', 'job_status'];

	/** The node this request's signature proved, once it has; 0 before. */
	private static $signed_node = 0;
	/**
	 * The node id a request was signed as (its X-Joinery-Agent-Node). The node
	 * the signature proves is the same row, except for a machine whose row
	 * moved under it (moved_machine()); a body's node_id is compared with this,
	 * and a job handed out is addressed to it.
	 */
	private static $stated_node = 0;
	/** The address's bucket: false until asked, then its state when over its limit, else null. */
	private static $address_over = false;
	/** True when the proved node's own bucket refused this request. */
	private static $node_over = false;

	/**
	 * Dispatch a /api/v1/agent/* request. Always exits.
	 *
	 * The channel is metered in two buckets, each sized by
	 * api_agent_rate_limit_requests over api_agent_rate_limit_window. A request
	 * a node's signature proves counts toward that node's own bucket
	 * (api_agent_node, keyed node:ID); one that proves no node (a join, a
	 * missing or wrong signature, an unknown path) counts toward its
	 * address's (api_agent). A multi-tenant host's sites, and a fleet behind
	 * one NAT, share an address, so an address over its limit refuses only
	 * what proves no node: a neighbour whose signature verifies still gets in.
	 * A refused request is not recorded, so a bucket drains while it is over.
	 */
	public static function dispatchPreAuth($url_segments) {
		$endpoint = strtolower($url_segments[3] ?? '');
		self::$signed_node = 0;
		self::$stated_node = 0;
		self::$node_over = false;
		// The address's bucket is asked only where it decides something: a
		// request that proves no node. A signed request's own bucket is its
		// node's, so the healthy poll costs one count, not two.
		self::$address_over = false;

		// Meter the channel: recorded at shutdown so the one row per request
		// carries the outcome, whichever api_error()/api_success() exit ended
		// it. The healthy poll is the one request left out: see meterOutcome().
		register_shutdown_function(function () use ($endpoint) {
			$code = http_response_code();
			$code = is_int($code) ? $code : 200;
			if (!self::meterOutcome($endpoint, $code)) {
				return;
			}
			$action = preg_replace('/[^a-z0-9_]/', '', $endpoint);
			$action = substr($action !== '' ? $action : '(none)', 0, 40);
			if (self::$signed_node > 0) {
				if (!self::$node_over) {
					RequestLogger::log('api_agent_node', $action, $code < 400,
						['status_code' => $code, 'key' => 'node:' . self::$signed_node]);
				}
				return;
			}
			if (self::addressOver() === null) {
				RequestLogger::log('api_agent', $action, $code < 400, ['status_code' => $code]);
			}
		});

		// Over the address's limit, only a signed endpoint is let as far as
		// its signature check; anything else proves no node and stops here.
		if (!in_array($endpoint, self::SIGNED_ENDPOINTS, true) && self::addressOver() !== null) {
			self::refuse_address();
		}

		if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			api_error('The agent channel accepts POST only.', 'ActionError', 405);
		}

		// An encrypted data root's escrow (specs/hosted_data_promise_disk_encryption.md
		// D3): signed by the machine's unlock identity, not a node key, and
		// answered whether or not the machine is this plane's node.
		if ($endpoint === 'escrow') {
			EscrowEndpoint::dispatch(strtolower((string)($url_segments[4] ?? '')));
		}

		// Resolve the endpoint BEFORE reading a body. An unknown path is a 404
		// about the path, not a complaint about whatever was sent to it.
		if (!in_array($endpoint, array_merge(['join', 'join_status'], self::SIGNED_ENDPOINTS), true)) {
			api_error('Unknown agent endpoint.', 'ActionError', 404);
		}

		$body = self::read_body();

		// No person is behind the channel: a node's signature (or, for join,
		// the request it files for an admin to approve) is the authority, so
		// its writes are the server's own (spec declared_permissions 3.2).
		SystemBase::server_initiated_write(function () use ($endpoint, $body) {
			switch ($endpoint) {
				case 'join':
					self::handle_join($body);
					break;
				case 'join_status':
					self::handle_join_status($body);
					break;
				case 'claim':
					self::handle_claim($body);
					break;
				case 'result':
					self::handle_result($body);
					break;
				case 'leave':
					self::handle_leave($body);
					break;
				case 'artifact':
					self::handle_artifact($body);
					break;
				case 'job_status':
					self::handle_job_status($body);
					break;
			}
		});
		exit;
	}

	/**
	 * Does this request count toward the api_agent bucket?
	 *
	 * Everything on the channel counts — joins, results, artifact fetches,
	 * unknown paths, refused signatures — except a claim that succeeded. A
	 * fleet polls on a seconds cadence (SUGGESTED_POLL_INTERVAL), which on a
	 * modest fleet is tens of thousands of requests a day against a few
	 * hundred of everything else, and check_rate_limit() counts rows with a
	 * query. Writing the steady-state poll would swamp the table that every
	 * other rate limit on the platform reads. A claim that FAILED is not
	 * steady state — an unsigned or mis-signed flood looks exactly like that —
	 * so it counts. A job_status that succeeded is the same steady state: a
	 * node waiting on an approval asks every half minute for up to an hour.
	 */
	public static function meterOutcome($endpoint, $status_code) {
		return !(in_array($endpoint, array('claim', 'job_status'), true) && (int)$status_code < 400);
	}

	/** The channel's limit, per node and per address, over rate_window() seconds. */
	public static function rate_limit(): int {
		return (int)(Globalvars::get_instance()->get_setting('api_agent_rate_limit_requests') ?: 6000);
	}

	public static function rate_window(): int {
		return (int)(Globalvars::get_instance()->get_setting('api_agent_rate_limit_window') ?: 3600);
	}

	/** The address's bucket state when it is over its limit, else null; read once. */
	private static function addressOver() {
		if (self::$address_over === false) {
			$state = RequestLogger::rate_limit_state('api_agent', self::rate_limit(), self::rate_window());
			self::$address_over = $state['allowed'] ? null : $state;
		}
		return self::$address_over;
	}

	/** Refuse a request that proves no node, from an address over its limit. Exits. */
	private static function refuse_address() {
		api_rate_limited(self::addressOver(), 'This address', self::rate_limit(), self::rate_window(),
			'agent channel requests that no node signed');
	}

	/**
	 * Refuse a request whose signature proves no node: 401, or 429 when its
	 * address is over its limit. Exits.
	 */
	private static function refuse_unsigned($message): never {
		if (self::addressOver() !== null) {
			self::refuse_address();
		}
		api_error($message, 'AuthenticationError', 401);
	}

	// ==================================================================
	// Request reading and schema validation
	// ==================================================================

	/**
	 * Read and decode the request body under the inbound cap.
	 *
	 * Content-Length is checked BEFORE php://input is touched, so a node
	 * claiming to send a gigabyte is refused without the plane reading one.
	 */
	private static function read_body() {
		$declared = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
		if ($declared > self::MAX_REQUEST_BODY) {
			api_error('That request is larger than this plane accepts from an agent (limit '
				. self::MAX_REQUEST_BODY . ' bytes). Nothing was read.', 'RequestTooLarge', 413);
		}

		$raw = file_get_contents('php://input');
		self::$raw_body = (string)$raw;

		// A declared body that is not there: over PHP's own post_max_size (it
		// is DISCARDED before any code runs) or never received in full. Left
		// alone, the request fails schema validation on whichever field is
		// checked first and the sender is told a field is missing that they did
		// supply. RequestBody says which of the two it was.
		if ($declared > 0 && ($raw === '' || $raw === false)) {
			$refusal = RequestBody::missing_body_refusal($declared);
			api_error($refusal['message'], $refusal['error_type'], $refusal['status']);
		}

		if (strlen((string)$raw) > self::MAX_REQUEST_BODY) {
			api_error('That request is larger than this plane accepts from an agent.',
				'RequestTooLarge', 413);
		}

		$decoded = json_decode((string)$raw, true);
		// PHP decodes both {} and [] to the same empty array, so an empty
		// object cannot be told from an empty list and must be accepted as the
		// object it almost certainly is. A NON-empty list is unambiguous, and
		// is refused.
		if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
			api_error('The request body must be a JSON object.', 'ValidationError', 400);
		}
		return $decoded;
	}

	/**
	 * Validate a body against a field spec, strictly.
	 *
	 * Unknown keys are refused rather than ignored — the same rule the node
	 * applies to job parameters, for the same reason: a key one side believes
	 * is in effect and the other silently drops is how "it looked like it
	 * worked" happens.
	 *
	 * @param array $spec field => ['type'=>'string|int|object|bool', 'required'=>bool, 'max'=>int]
	 */
	private static function validate(array $body, array $spec) {
		$refusal = self::validation_error($body, $spec);
		if ($refusal !== null) {
			api_error($refusal, 'ValidationError', 400);
		}
		return self::coerced($body, $spec);
	}

	/**
	 * The validation itself, as a pure function: the refusal message, or null
	 * when the body is acceptable.
	 *
	 * Separate from validate() so the boundary can be exercised directly by a
	 * test. api_error() exits the process, and a rule that can only be checked
	 * by making a real HTTP request is a rule most of whose cases never get
	 * checked at all.
	 */
	public static function validation_error(array $body, array $spec) {
		foreach (array_keys($body) as $key) {
			if (!isset($spec[$key])) {
				return 'The request carries an undeclared field: ' . self::safe_label($key);
			}
		}

		foreach ($spec as $field => $rules) {
			$present = array_key_exists($field, $body) && $body[$field] !== null;
			if (!$present) {
				if (!empty($rules['required'])) {
					return 'The request is missing a required field: ' . $field;
				}
				continue;
			}
			$value = $body[$field];

			switch ($rules['type']) {
				case 'string':
					if (!is_string($value)) {
						return "Field '{$field}' must be a string.";
					}
					$max = $rules['max'] ?? 255;
					if (strlen($value) > $max) {
						return "Field '{$field}' is longer than the {$max}-byte limit.";
					}
					if (!empty($rules['pattern']) && !preg_match($rules['pattern'], $value)) {
						return "Field '{$field}' is not in the accepted form.";
					}
					break;
				case 'int':
					if (!is_int($value)) {
						return "Field '{$field}' must be a whole number.";
					}
					break;
				case 'bool':
					if (!is_bool($value)) {
						return "Field '{$field}' must be true or false.";
					}
					break;
				case 'list':
					// A JSON array. The empty one is indistinguishable from {}
					// in PHP and is accepted as the empty list it almost
					// certainly is. 'max' bounds the item count.
					if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
						return "Field '{$field}' must be a JSON list.";
					}
					if (isset($rules['max']) && count($value) > (int)$rules['max']) {
						return "Field '{$field}' has more than {$rules['max']} items.";
					}
					break;
				case 'object':
					// An empty array is PHP's rendering of {} as well as of [],
					// so it passes as the empty object it almost certainly is.
					if (!is_array($value) || ($value !== [] && array_is_list($value))) {
						return "Field '{$field}' must be a JSON object.";
					}
					// A cap on an object is a cap on its JSON: the whole body is
					// already bounded, and this bounds one field of it.
					if (isset($rules['max']) && strlen((string)json_encode($value)) > (int)$rules['max']) {
						return "Field '{$field}' is larger than the {$rules['max']}-byte limit.";
					}
					break;
			}
		}
		return null;
	}

	/** The declared fields the body actually supplied. Only ever called after validation_error(). */
	private static function coerced(array $body, array $spec) {
		$clean = [];
		foreach ($spec as $field => $rules) {
			if (array_key_exists($field, $body) && $body[$field] !== null) {
				$clean[$field] = $body[$field];
			}
		}
		return $clean;
	}

	/** Render an attacker-supplied key safely into an error message. */
	private static function safe_label($key) {
		$key = substr((string)$key, 0, 64);
		return preg_replace('/[^A-Za-z0-9_.\-]/', '?', $key);
	}

	// ==================================================================
	// Enrollment: node-initiated join (Phase 1.5, decision A6)
	// ==================================================================

	/**
	 * Take in a join request. Unauthenticated by nature — the whole point is
	 * that no credential exists yet — so everything here is attacker-supplied
	 * and nothing here grants anything: a pending row only becomes an identity
	 * when a superadmin approves it after comparing fingerprints across the
	 * two panels. The endpoint is bounded three ways: the agent-channel rate
	 * bucket, the request TTL, and how many may wait at once, counted by where
	 * they came from (WaitingRequests).
	 *
	 * Repeating a request with the same public key is idempotent — the agent
	 * retries while it waits, and each retry finds its own row.
	 */
	/**
	 * The fields a join may carry — the closed set the strict validator holds
	 * every join to. Public so the test can hold the agent's real payload
	 * against it: a field read from the body but missing here refuses every
	 * join that carries it, which is how no new machine could pair for four
	 * days after the join learned to report its addresses.
	 */
	public static function join_spec(): array {
		return [
			'claimed_name'     => ['type' => 'string', 'required' => true, 'max' => 255],
			'agent_public_key' => ['type' => 'string', 'required' => true, 'max' => 64],
			'agent_version'    => ['type' => 'string', 'max' => 20],
			// Every address the machine answers on; reported_addresses() keeps
			// the valid, distinct ones up to AgentJoinRequest::MAX_ADDRESSES.
			'addresses'        => ['type' => 'list', 'max' => 64],
			// The site's public_html directory; a machine with no site sends none.
			'web_root'         => ['type' => 'string', 'max' => 500],
			// True when the agent runs inside a container: the node is then a
			// container site and is placed on its Docker host's record.
			'container'        => ['type' => 'bool'],
			// The site's own domain, shown to the person approving. The agent
			// sends a join again without it when a plane refuses the field.
			'site_domain'      => ['type' => 'string', 'max' => 253],
		];
	}

	private static function handle_join($body) {
		$in = self::validate($body, self::join_spec());

		$public_key = base64_decode($in['agent_public_key'], true);
		if ($public_key === false || strlen($public_key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
			api_error('The agent public key is not a valid Ed25519 public key.', 'ValidationError', 400);
		}

		$request = AgentJoinRequest::find_by_public_key($in['agent_public_key']);
		if ($request && !($request->get('ajr_status') === AgentJoinRequest::STATUS_PENDING && $request->is_expired())) {
			api_success(self::join_status_payload($request), '', 200);
		}

		// From here it waits as a new one does, and says all it says anew. A
		// retry of a request that ran out keeps its row, with a fresh clock:
		// the human never sees two rows for one node.
		//
		// The address approval compares against the provider's record of the
		// machine, so it has to be one this plane can vouch for: behind
		// Cloudflare REMOTE_ADDR is an edge, and the client header is trusted
		// only when the TCP peer is a verified edge (the for-auth mode).
		$source = substr((string)SessionControl::get_client_ip(true), 0, 64);
		$waiting = array_map(function ($r) { return (string)$r->get('ajr_source_ip'); }, AgentJoinRequest::pending());
		if (!WaitingRequests::has_room($source, $waiting)) {
			api_error(WaitingRequests::REFUSAL, 'ActionError', 429);
		}

		if (!$request) {
			$request = new AgentJoinRequest();
			$request->set('ajr_public_key', $in['agent_public_key']);
			$request->set('ajr_fingerprint', AgentJoinRequest::fingerprint($public_key));
		}
		$request->set('ajr_create_time', gmdate('Y-m-d H:i:s'));
		$request->set('ajr_claimed_name', $in['claimed_name']);
		$request->set('ajr_source_ip', $source);
		$request->set('ajr_addresses', self::reported_addresses($body));
		$request->set('ajr_agent_version', (string)($in['agent_version'] ?? ''));
		// Not a web root is no web root: the join still stands, and the node
		// it makes simply has none, as one from an older agent does.
		$request->set('ajr_web_root', ManagedNode::valid_web_root($in['web_root'] ?? null));
		$request->set('ajr_container', !empty($in['container']));
		// Not a domain is no domain; where it points is looked up by the
		// AutoApproveJoins task, never here.
		$request->set('ajr_site_domain', AgentJoinRequest::valid_site_domain($in['site_domain'] ?? null));
		$request->set('ajr_domain_check', null);
		$request->set('ajr_status', AgentJoinRequest::STATUS_PENDING);
		$request->save();

		api_success(self::join_status_payload($request), '', 200);
	}

	/**
	 * Where does my request stand? Keyed by the requesting agent's own public
	 * key — the one thing only it plausibly knows in full, and a value that
	 * grants nothing. The answer is deliberately small: a status, and on
	 * approval the node identity the agent needs to start polling.
	 */
	private static function handle_join_status($body) {
		$in = self::validate($body, [
			'agent_public_key' => ['type' => 'string', 'required' => true, 'max' => 64],
		]);

		$request = AgentJoinRequest::find_by_public_key($in['agent_public_key']);
		if (!$request) {
			api_success(['status' => 'unknown'], '', 200);
		}
		api_success(self::join_status_payload($request), '', 200);
	}

	/** The join/join_status response body for one request row. */
	private static function join_status_payload($request) {
		$status = (string)$request->get('ajr_status');
		if ($status === AgentJoinRequest::STATUS_PENDING && $request->is_expired()) {
			$status = 'expired';
		}
		$payload = [
			'status'      => $status,
			'fingerprint' => (string)$request->get('ajr_fingerprint'),
		];
		if ($status === AgentJoinRequest::STATUS_APPROVED) {
			$node_id = (int)$request->get('ajr_mgn_managed_node_id');
			$payload['node_id']       = $node_id;
			$payload['node_slug']     = '';
			$payload['poll_interval'] = self::SUGGESTED_POLL_INTERVAL;
			if ($node_id > 0) {
				try {
					$node = new ManagedNode($node_id, TRUE);
					$payload['node_slug'] = (string)$node->get('mgn_slug');
				} catch (Exception $e) {
					// The node row went away after approval; the id still stands.
				}
			}
		}
		return $payload;
	}

	/**
	 * Approve a join for a machine that has no node record, by making the
	 * record from the request. A join already carries everything the record
	 * needs: the name the machine calls itself, the address it asked from, its
	 * agent version and its key — so the dashboard banner can approve it without
	 * a hand-typed Connect Site first. Then approveJoin(), exactly as for a
	 * hand-made node.
	 *
	 * A request from one of this machine's own addresses is this management
	 * node's own agent asking to be managed like any other node — the posture
	 * item 7 of the agent programme needs (specs/agent_local_queue_retirement.md
	 * "G1 — decided"). It is named for the site, carries the site URL the plane
	 * uses to find itself, and needs no per-deployment exception.
	 *
	 * Refused, and left to a node page: a join from an address this plane
	 * provisioned a machine at — that approval is checked with the provider
	 * against the provision's own node.
	 *
	 * Returns ['node' => ManagedNode, 'self' => bool, 'host' => ManagedHost|null].
	 */
	/** Tests hand in a provisioner whose provider is a fake; null means the real one. */
	public static $provisioner = null;

	public static function adoptJoin($request): array {
		if ($request->get('ajr_status') !== AgentJoinRequest::STATUS_PENDING) {
			throw new Exception('That join request is no longer pending.');
		}
		if ($request->is_expired()) {
			throw new Exception('That join request has expired. Run the join again on the machine.');
		}
		$ip = (string)$request->get('ajr_source_ip');
		$provision = self::provisionForAddress($ip);
		$host_of_provision = null;
		if ($provision) {
			// A provision's machine runs two agents: the site's, which binds to
			// the node the provisioner made, and the host's own, which has no
			// record until it is adopted here. The claim says which; the
			// provider check ties the machine to the provision before anything
			// is made; the fingerprint the human compared is the identity.
			$claimed = trim((string)$request->get('ajr_claimed_name'));
			$is_host_claim = ($claimed !== '' && $claimed === $provision->host_agent_name());
			if (!$is_host_claim) {
				throw new Exception('This join comes from provision #' . (int)$provision->key . '\'s machine ('
					. $provision->get('cvp_domain') . '). Approve it from that provision\'s node, where the claim is checked with the provider first.');
			}
			$checker = (self::$provisioner instanceof ProvisionCustomerCloud) ? self::$provisioner : new ProvisionCustomerCloud();
			$check = $checker->join_approval_check($ip, null);
			if (!$check['ok']) {
				throw new Exception('Join not approved. ' . $check['reason']);
			}
			$host_of_provision = $provision;
		}

		$self = self::isThisMachine($ip);
		$own_url = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
		$own_host = (string)(parse_url($own_url, PHP_URL_HOST) ?: '');

		$claimed = trim((string)$request->get('ajr_claimed_name'));
		$name = $self && $own_host !== '' ? $own_host : $claimed;
		if ($name === '') { $name = 'node-' . substr((string)$request->get('ajr_fingerprint'), 0, 8); }
		// The plane joining itself shows as this site's host, but its slug (the
		// folder its backups are named by) is the name the machine claimed: the
		// site's name, or the slug a move_to_plane carries from the plane it
		// left. Only a bare machine hostname, which names nothing, gives way.
		$slug_basis = ($self && $claimed !== '' && strcasecmp($claimed, (string)gethostname()) !== 0) ? $claimed : $name;

		// The node, its storage space, its placement and the approval are one
		// step: a failure partway rolls the node back with the rest, so a retry
		// of the still-pending request starts clean instead of beside a keyless
		// node nothing points at.
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$db->inTransaction();
		if ($own) {
			$db->beginTransaction();
		}
		try {
			$result = self::adoptJoinNode($request, $name, $slug_basis, $self, $own_url, $own_host, $host_of_provision, $ip);
			if ($own) {
				$db->commit();
			}
		} catch (Throwable $e) {
			if ($own && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
		return $result;
	}

	/** adoptJoin()'s writes, inside its transaction. */
	private static function adoptJoinNode($request, string $name, string $slug_basis, bool $self, string $own_url, string $own_host, $host_of_provision, string $ip): array {
		$node = new ManagedNode(NULL);
		$node->set('mgn_name', mb_substr($name, 0, 100));
		$node->set('mgn_slug', self::freeSlug($slug_basis));
		// A provision's host node lives at the address its placement record
		// carries (the instance's IPv4), whichever family the join arrived on —
		// that is what lets link_host_node() find the placement.
		$host_addr = $host_of_provision ? trim((string)$host_of_provision->get('cvp_instance_ip')) : '';
		$node->set('mgn_host', $self && $own_host !== '' ? $own_host : ($host_addr !== '' ? $host_addr : self::node_address_for_join($request, $ip)));
		$node->set('mgn_site_url', $self ? $own_url : null);
		// Whose it is comes before where it stands: a server a member added is
		// placed only with that member's own (ManagedHost::account()).
		if ((int)$request->get('ajr_usr_user_id') > 0) {
			$node->set('mgn_owner_usr_user_id', (int)$request->get('ajr_usr_user_id'));
		}
		$node->set('mgn_enabled', true);
		$node->set('mgn_skip_joinery_checks', false);
		$node->set('mgn_uptime_enabled', false);
		if ($self) {
			$node->set('mgn_web_root', PathHelper::getRootDir());
			$node->set('mgn_notes', 'This management node itself. Its agent runs the plane-side jobs the local queue used to.');
		}
		$node->prepare();
		$node->save();
		$node->load();
		$node->open_default_backup_space();
		// A join names no container here (approveJoin does, when the agent says it
		// runs in one), so this mints nothing: it links the
		// node to a placement record that already exists at its address (a
		// host's own agent landing on the record its containers point at) and
		// leaves a bare machine as what it is — a node with no host row.
		ManagedHost::place_node($node);

		$host = self::approveJoin($request, $node);
		return ['node' => $node, 'self' => $self, 'host' => $host];
	}

	/**
	 * The addresses a join claims, as a comma-joined string for the row: a
	 * list of strings, each a valid IP, at most MAX_ADDRESSES, anything else
	 * dropped. A claim, not a proof — approval matches these only against
	 * placement records the plane already holds.
	 */
	public static function reported_addresses($body): string {
		$list = is_array($body) ? ($body['addresses'] ?? null) : null;
		if (!is_array($list) || !array_is_list($list)) {
			return '';
		}
		$out = [];
		foreach ($list as $a) {
			if (!is_string($a)) {
				continue;
			}
			$a = trim($a);
			if ($a === '' || strlen($a) > 45 || filter_var($a, FILTER_VALIDATE_IP) === false || in_array($a, $out, true)) {
				continue;
			}
			$out[] = $a;
			if (count($out) >= AgentJoinRequest::MAX_ADDRESSES) {
				break;
			}
		}
		return implode(',', $out);
	}

	/**
	 * The address a node made from a join is keyed by. A placement record the
	 * plane already holds for any address the machine has wins, so the node
	 * lands on the record its containers point at; otherwise the first public
	 * IPv4 the machine reported, not a private, reserved or shared-range one
	 * (the convention placement records are keyed
	 * by); otherwise the address the join came from.
	 *
	 * A request claimed from an account is approved with nobody looking, and
	 * the addresses in it are the machine's own word: they find that account's
	 * own record and nothing else, and the node is keyed by where the join came
	 * from.
	 */
	public static function node_address_for_join($request, string $source): string {
		$addresses = $request->addresses();
		$account = (int)$request->get('ajr_usr_user_id');
		$placement = ManagedHost::placement_for_addresses($addresses, $account);
		if ($placement) {
			return trim((string)$placement->get('mgh_host'));
		}
		if ($account > 0) {
			return $source;
		}
		foreach ($addresses as $a) {
			if (filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && IpAddress::isPublic($a)) {
				return $a;
			}
		}
		return $source;
	}

	/** True when the address a join came from is one of this machine's own. */
	public static function isThisMachine(string $ip): bool {
		return IpAddress::in($ip, IpAddress::ofThisMachine());
	}

	/** The provision whose machine a join's address belongs to, or null. */
	public static function provisionForAddress(string $ip) {
		return class_exists('CustomerCloudProvision') ? CustomerCloudProvision::for_machine_address($ip) : null;
	}

	/**
	 * Approve a Starter site's join for its own node: a site in a container,
	 * found by the key its install recorded (JoinAutoApproval::container_verdict).
	 * Its host is checked as the manual approval checks it: a host this plane
	 * made must be running at the join's address at the provider.
	 */
	public static function approveContainerSiteJoin($request, int $node_id): array {
		if ($request->get('ajr_status') !== AgentJoinRequest::STATUS_PENDING) {
			throw new Exception('That join request is no longer pending.');
		}
		if ($request->is_expired()) {
			throw new Exception('That join request has expired. Run the join again on the machine.');
		}
		$node = $node_id ? new ManagedNode($node_id, TRUE) : null;
		if (!$node || !$node->key || $node->get('mgn_delete_time')) {
			throw new Exception('That site has no node to connect its agent to.');
		}
		if ($node->get('mgn_agent_public_key')) {
			throw new Exception($node->get('mgn_name') . ' already has a connected agent. Disconnect it first if you mean to replace it.');
		}
		$checker = (self::$provisioner instanceof ProvisionCustomerCloud) ? self::$provisioner : new ProvisionCustomerCloud();
		$check = $checker->join_approval_check((string)$request->get('ajr_source_ip'), $node);
		if (!$check['ok']) {
			throw new Exception($check['reason']);
		}
		return ['node' => $node, 'host' => self::approveJoin($request, $node)];
	}

	/**
	 * Approve a join from a provisioned machine's SITE agent against the node the
	 * provisioner made for it — the dashboard's way of doing what the node's API
	 * Keys tab does. The same checks stand: that node must not already have an
	 * agent (first join wins), and the provider must confirm the instance is
	 * running at the join's address (ProvisionCustomerCloud::join_approval_check).
	 * Returns ['node' => ManagedNode, 'host' => ManagedHost|null]; throws with a
	 * sentence for the operator when the approval is refused.
	 */
	public static function approveProvisionSiteJoin($request): array {
		if ($request->get('ajr_status') !== AgentJoinRequest::STATUS_PENDING) {
			throw new Exception('That join request is no longer pending.');
		}
		if ($request->is_expired()) {
			throw new Exception('That join request has expired. Run the join again on the machine.');
		}
		$ip = (string)$request->get('ajr_source_ip');
		$provision = self::provisionForAddress($ip);
		if (!$provision) {
			throw new Exception('That address is not a machine this plane provisioned.');
		}
		$node_id = (int)$provision->get('cvp_mgn_managed_node_id');
		$node = $node_id ? new ManagedNode($node_id, TRUE) : null;
		if (!$node || !$node->key || $node->get('mgn_delete_time')) {
			throw new Exception('Provision #' . (int)$provision->key . ' (' . $provision->get('cvp_domain')
				. ') has no site node yet. Approve once the provision has made one.');
		}
		if ($node->get('mgn_agent_public_key')) {
			error_log('ALARM agent join: a second join request from provisioned address ' . $ip . ' for node #' . $node->key
				. ' (' . $node->get('mgn_name') . '), which already has a connected agent. Request #' . $request->key . ' refused.');
			throw new Exception($node->get('mgn_name') . ' already has a connected agent. Disconnect it first if you mean to replace it.');
		}
		$checker = (self::$provisioner instanceof ProvisionCustomerCloud) ? self::$provisioner : new ProvisionCustomerCloud();
		$check = $checker->join_approval_check($ip, $node);
		if (!$check['ok']) {
			throw new Exception($check['reason']);
		}
		return ['node' => $node, 'host' => self::approveJoin($request, $node)];
	}

	/** A slug no live node holds, derived from a name. */
	public static function freeSlug(string $name): string {
		$base = trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9-]/', '-', strtolower($name))), '-');
		if ($base === '') { $base = 'node'; }
		$base = substr($base, 0, 40);
		$slug = $base;
		for ($n = 2; $n < 100; $n++) {
			$taken = false;
			foreach (new MultiManagedNode(['slug' => $slug, 'deleted' => false]) as $ex) { $taken = true; }
			if (!$taken) { return $slug; }
			$slug = $base . '-' . $n;
		}
		throw new Exception('Could not find a free slug for ' . $name . '.');
	}

	/**
	 * Bind an approved request's public key to a node. Called by the node
	 * detail action after the human has compared fingerprints — this is the
	 * moment enrollment actually happens.
	 */
	public static function approveJoin($request, $node) {
		$node->set('mgn_agent_public_key', (string)$request->get('ajr_public_key'));
		// A KEM key is signed by the agent key it came with: a new agent key
		// reports its own at its first poll.
		$node->set('mgn_agent_kem_public_key', null);
		$node->set('mgn_agent_kem_signature', null);
		$node->record_reported_addresses($request->addresses());
		$node->set('mgn_agent_paired_time', gmdate('Y-m-d H:i:s'));
		$node->set('mgn_agent_last_poll', null);
		$node->set('mgn_agent_left_time', null);
		$node->set('mgn_agent_left_to', null);
		$node->set('mgn_agent_left_unasked', false);
		// A request its owner claimed from the machine's own admin console
		// makes a node listed under that account (JoinedServers).
		if ((int)$request->get('ajr_usr_user_id') > 0 && !(int)$node->get('mgn_owner_usr_user_id')) {
			$node->set('mgn_owner_usr_user_id', (int)$request->get('ajr_usr_user_id'));
		}
		if ($request->get('ajr_agent_version')) {
			$node->set('mgn_agent_version', (string)$request->get('ajr_agent_version'));
		}
		// The site's web root, as the joining agent named it. Without one the
		// node hosts no site: no backup, no recovery-key report, and Run
		// backup refuses. A web root already on the record stays.
		ManagedNode::adopt_reported_web_root($node, $request->get('ajr_web_root'), 'join');
		$node->save();
		// An agent inside a container makes its node a container site, placed on
		// its Docker host's record (a join names the container only this way).
		ManagedNode::adopt_reported_container($node, $request->get('ajr_container'));

		$request->set('ajr_status', AgentJoinRequest::STATUS_APPROVED);
		$request->set('ajr_mgn_managed_node_id', (int)$node->key);
		$request->save();

		// If the joining machine is a host waiting for its own agent, name it
		// as that host's node now — host-scope routing (decommission_site,
		// certificates, container install) has nothing to address until this
		// link is set, and doing it at approval means no separate manual step.
		// The caller surfaces the returned host so the operator sees it happened.
		return ManagedHost::link_host_node($node);
	}

	// ==================================================================
	// Signed-request authentication
	// ==================================================================

	/**
	 * Resolve and verify the signing node, or exit 401.
	 *
	 * What comes back is the node the SIGNATURE proves, and that is the only
	 * identity anything downstream uses. A node_id in the body exists solely to
	 * be compared against the id the request was signed as; job selection never
	 * reads it, so a claim is structurally unable to return another node's work.
	 * The two differ only for a switch-over's old machine (moved_machine()).
	 */
	private static function authenticate_node($path, $raw_body_hash) {
		$headers = [];
		foreach (getallheaders() as $name => $value) {
			$headers[str_replace('-', '_', strtolower($name))] = $value;
		}

		$node_id   = (int)($headers['x_joinery_agent_node'] ?? 0);
		$timestamp = (string)($headers['x_joinery_agent_timestamp'] ?? '');
		$nonce     = (string)($headers['x_joinery_agent_nonce'] ?? '');
		$signature = base64_decode((string)($headers['x_joinery_agent_signature'] ?? ''), true);

		if ($node_id <= 0 || $timestamp === '' || $nonce === '' || $signature === false) {
			self::refuse_unsigned('This endpoint requires a signed agent request.');
		}
		if (strlen($nonce) > 64 || strlen($timestamp) > 20) {
			self::refuse_unsigned('Malformed signature headers.');
		}
		if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
			self::refuse_unsigned('Malformed request signature.');
		}

		// A clock bound is what stands in for a nonce store: a captured request
		// is replayable only inside this window, and both endpoints are no-ops
		// on replay — a re-claim takes this node's own next job, and a repeated
		// result lands on a job that is no longer running and is refused below.
		if (!ctype_digit($timestamp)
			|| abs(time() - (int)$timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
			self::refuse_unsigned('That request is too far from this plane\'s clock. Check the node\'s time.');
		}

		try {
			$node = new ManagedNode($node_id, TRUE);
		} catch (Exception $e) {
			self::refuse_unsigned('Unknown node.');
		}
		if ($node->get('mgn_delete_time')) {
			self::refuse_unsigned('Unknown node.');
		}

		$stored_key = (string)$node->get('mgn_agent_public_key');
		if ($stored_key === '') {
			self::refuse_unsigned('This node has not paired an agent with this plane.');
		}
		$public_key = base64_decode($stored_key, true);
		if ($public_key === false || strlen($public_key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
			self::refuse_unsigned('This node\'s stored agent key is unusable. Re-pair the agent.');
		}

		$message = "joinery-agent-v1\nPOST\n{$path}\n{$node_id}\n{$timestamp}\n{$nonce}\n{$raw_body_hash}";
		if (!sodium_crypto_sign_verify_detached($signature, $message, $public_key)) {
			$moved = self::moved_machine($node, $signature, $message);
			if (!$moved) {
				self::refuse_unsigned('That request did not verify against this node\'s agent key.');
			}
			$node = $moved;
		}
		self::$stated_node = $node_id;

		// The signature proves the node: its requests count toward its own
		// bucket, never its address's.
		self::$signed_node = (int)$node->key;
		$own = RequestLogger::rate_limit_state('api_agent_node', self::rate_limit(), self::rate_window(),
			null, null, 'node:' . (int)$node->key);
		if (!$own['allowed']) {
			self::$node_over = true;
			api_rate_limited($own, 'This node\'s agent', self::rate_limit(), self::rate_window(), 'agent channel requests');
		}

		return $node;
	}

	/**
	 * The machine whose row moved under it. At a switch-over's take-over the
	 * copy's machine takes the node's id, and the old machine's key moves to
	 * the copy's row, now retired (SiteCopySwap); going back after it swaps
	 * them again, and the copy's machine, which took the node's id, holds the
	 * copy's row's key. Neither machine is told, and each goes on signing as
	 * the node while the switch-over still has work for it (a DNS move's
	 * forward and its quiet once settled; the copy's untrust on the way
	 * back). So a request that fails against the node it names is tried once
	 * more against the key of that node's live copy's row, and is that row's
	 * when it verifies: the key proves the machine, and the row whose key it
	 * is is the identity everything downstream uses. No other row and no other
	 * key is tried; once the switch-over is kept or discarded, nothing is.
	 */
	private static function moved_machine(ManagedNode $named, string $signature, string $message): ?ManagedNode {
		$copy = SiteCopy::live_for_source((int)$named->key);
		$id = $copy ? (int)$copy->get('scp_copy_node_id') : 0;
		if ($id <= 0 || $id === (int)$named->key) {
			return null;
		}
		try {
			$row = new ManagedNode($id, TRUE);
		} catch (Exception $e) {
			return null;
		}
		if ($row->get('mgn_delete_time')) {
			return null;
		}
		$key = base64_decode((string)$row->get('mgn_agent_public_key'), true);
		if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
			return null;
		}
		return sodium_crypto_sign_verify_detached($signature, $message, $key) ? $row : null;
	}

	/** The body hash the node signed. Recomputed from exactly what arrived. */
	private static function body_hash() {
		return hash('sha256', (string)self::$raw_body);
	}

	// ==================================================================
	// Claim
	// ==================================================================

	/**
	 * A node's setup progress as stored: the poll's setup_progress rebuilt
	 * from its closed sets (specs/wizard_help_from_getjoinery.md, section 3).
	 * Keys are safe words of up to 48 characters; a state or outcome outside
	 * its list drops the row; at most 40 steps and 20 install lines. Returns
	 * the JSON to store.
	 */
	public static function setup_progress_of(array $in): string {
		$word = function ($v) {
			$v = is_string($v) ? $v : '';
			return preg_match('/^[A-Za-z0-9._+-]{1,48}\z/', $v) ? $v : '';
		};
		$steps = array();
		foreach (array_slice(is_array($in['steps'] ?? null) ? $in['steps'] : array(), 0, 40) as $row) {
			$key = is_array($row) ? $word($row['key'] ?? '') : '';
			$state = is_array($row) ? (string)($row['state'] ?? '') : '';
			if ($key !== '' && in_array($state, array('done', 'partly', 'skipped', 'open'), true)) {
				$steps[] = array('key' => $key, 'state' => $state);
			}
		}
		$install = array();
		foreach (array_slice(is_array($in['install'] ?? null) ? $in['install'] : array(), 0, 20) as $row) {
			$key = is_array($row) ? $word($row['key'] ?? '') : '';
			$outcome = is_array($row) ? (string)($row['outcome'] ?? '') : '';
			if ($key !== '' && in_array($outcome, array('done', 'partial', 'failed', 'skipped'), true)) {
				$install[] = array('key' => $key, 'outcome' => $outcome);
			}
		}
		$checked = is_string($in['checked'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $in['checked'])
			? $in['checked'] : '';
		return (string)json_encode(array('checked' => $checked, 'steps' => $steps, 'install' => $install), JSON_UNESCAPED_SLASHES);
	}

	/**
	 * Every field a claim accepts, and nothing else.
	 *
	 * Public and in one place for the reason artifact_request_spec() is: the
	 * test that pins what a node may say on a poll has to check the SAME spec
	 * the endpoint enforces. An undeclared field is refused, and the agent's
	 * answer to that refusal is to drop every extra it sends — so a field
	 * added here lands in the same release as the agent that sends it, and
	 * the publish upgrades this plane before any agent self-updates.
	 */
	public static function claim_request_spec(): array {
		return [
			'node_id'        => ['type' => 'int', 'required' => true],
			'agent_version'  => ['type' => 'string', 'max' => 20],
			// The largest claim this agent reads (1.45.0). Bounded again where
			// it is used (claim_body_limit): believed only up to MAX_CLAIM_BODY.
			'claim_bytes'    => ['type' => 'int'],
			// The node's X-Wing key and its agent key's signature over it
			// (agent 1.99.0): what a copy export to it is sealed to.
			'kem_public_key' => ['type' => 'string', 'max' => 2048, 'pattern' => '#^[A-Za-z0-9+/]*={0,2}$#'],
			'kem_signature'  => ['type' => 'string', 'max' => 128, 'pattern' => '#^[A-Za-z0-9+/]*={0,2}$#'],
			// The node's own account of what it can do. A comma-separated list
			// rather than a JSON array on purpose: it validates under the
			// rules this endpoint already applies to every string — a pattern
			// and a length — and it stores in the same shape it is compared
			// against, so nothing here needs a second encoding to be read back.
			'primitives'     => ['type' => 'string', 'max' => self::MAX_VOCABULARY_BYTES,
			                     'pattern' => '/^[a-z0-9_,]*$/'],
			// The recipes the node runs on its own clock, each with its mode:
			// name:report-only or name:armed, comma-separated. Same cap, same
			// discipline as the vocabulary; normalised_recipes() keeps only
			// entries whose name could be a recipe and whose mode is one of
			// the two. The plane cannot set, start, stop or arm one — it is
			// told, and it shows a person.
			'recipes'        => ['type' => 'string', 'max' => self::MAX_VOCABULARY_BYTES,
			                     'pattern' => '/^[a-z0-9_,:-]*$/'],
			// The node's cases, keyed by source: for each, the most recent
			// escalation a recipe opened, open or closed, with its body until
			// a claim carrying it succeeds. A JSON object bounded as a whole
			// here and field by field in intake_cases(). The one thing a node
			// pushes at the plane on its own initiative, so every field of it
			// is attacker-controllable and none is believed as it arrives.
			'cases'          => ['type' => 'object', 'max' => self::MAX_CASES_BYTES],
			'bundle_version' => ['type' => 'string', 'max' => 32, 'pattern' => '/^[a-z0-9]*$/'],
			// Whether the node's owner lets this plane read its logs: the
			// agent_log_access switch on the node's own admin, read by the
			// agent with the same rule its log words apply, and reported so
			// the Logs action can be disabled with the reason instead of
			// refused after the click. A closed set; absent for an agent
			// before 1.35.0, which has no log words to gate.
			'log_access'     => ['type' => 'string', 'max' => 3, 'pattern' => '/^(on|off)?$/'],
			// The node's own answer to whether it can verify the scripts it
			// would run as root. A closed set, matched not interpolated.
			'script_trust'   => ['type' => 'string', 'max' => 24,
				'pattern' => '/^(ok|untrusted_manifest|untrusted_file)?$/'],
			// Which deployment files differ from the node's signed release, by
			// name, when it looked (agent 1.71.0). An empty list is the node
			// saying every one matches. Each item is checked against the five
			// names in the handler; anything else is dropped.
			'script_trust_files' => ['type' => 'list', 'max' => 8],
			// Whether the Server Manager plugin is active on the node — what
			// makes it a management node, the only kind offered a publish.
			// Read by the agent from the node's own plugin registry with
			// Plugin::is_active()'s rule. A closed set; absent for an agent
			// before 1.37.0, or one whose database did not answer.
			'server_manager' => ['type' => 'string', 'max' => 8, 'pattern' => '/^(active|inactive)?$/'],
			// The release the node's site runs, read by the agent from the
			// site's own VERSION file (agent 1.156.0), so the node's row knows
			// it from one poll to the next, however the site was upgraded.
			// Absent for an older agent and on a machine with no site.
			'site_release'   => ['type' => 'string', 'max' => 20, 'pattern' => '/^[0-9]+\.[0-9]+\.[0-9]+\z/'],
			// Sent by agents 1.94.0 to 1.150.9; accepted so their poll is not
			// refused, and not used.
			'root_access'    => ['type' => 'string', 'max' => 3, 'pattern' => '/^(on|off)?$/'],
			// How far the site's setup wizard has got (agent 1.138.0): step keys
			// and closed-set words the site recorded, no text. Re-checked field
			// by field in setup_progress_of() before anything is stored. The
			// agent sends at most 4 KiB; twice that here, because a field past
			// its cap refuses the whole poll and the node would go silent.
			'setup_progress' => ['type' => 'object', 'max' => 8192],
			// The site's unseal daemon in one word, read by the agent from what
			// root left and the process table. A closed set; absent for an agent
			// before 1.112.0 and on a machine with no site.
			'unseal_daemon'  => ['type' => 'string', 'max' => 16,
				'pattern' => '/^(' . implode('|', IncidentSourceUnsealDaemon::STATES) . ')$/'],
			// Where the agent's own self-update stands: its verdict on the
			// version on offer, and that version. A closed set of verdicts;
			// absent for an agent before 1.65.0 and before its first check.
			'update_state'   => ['type' => 'string', 'max' => 24,
				'pattern' => '/^(none|current|update_pending|verify_failed|fetch_failed|unsigned_build|no_binary|version_rejected|unlogged)$/'],
			'update_offered' => ['type' => 'string', 'max' => 20, 'pattern' => '/^([0-9]+\.[0-9]+\.[0-9]+)?$/'],
			// A siteless machine's verdict on the support bundle on offer,
			// held to the public log as the binary is. Absent on a machine with
			// a site, and before the first check.
			'bundle_state'   => ['type' => 'string', 'max' => 24, 'pattern' => '/^(current|unlogged|verify_failed)$/'],
			// True when the agent runs inside a container. Placed like a join
			// that said so, which is how a site that joined before agents
			// reported it gets grouped under its Docker host.
			'container'      => ['type' => 'bool'],
			// True when the agent is running no job and holds no result it has
			// not delivered (agent 1.72.0). It claims only then — the job lock
			// is tried, not waited for, and its outbox is emptied first — so a
			// job this plane still has as running for the node was lost: the
			// agent or its machine restarted, or the hand-out never reached it.
			// Absent for an older agent, whose lost jobs wait out their budget.
			'idle'           => ['type' => 'bool'],
		];
	}

	/**
	 * A claim with the fields this plane does not know set aside, before the
	 * strict validation every declared field still gets.
	 *
	 * A claim is a REPORT: the node saying what it runs and what it can do.
	 * A newer agent reporting something this plane has no column for yet
	 * (specs/agent_recipes_and_vocabulary.md, Different agent versions) must
	 * not cost the plane the rest of the report — refusing the whole claim
	 * made the agent drop every capability field and poll bare, so a node
	 * newer than its management node reported no vocabulary at all. A field
	 * set aside here is never read or stored; the body is already bounded by
	 * read_body(). Every other endpoint stays strict: a join, a result or an
	 * artifact request carries nothing a newer agent could add unasked.
	 */
	public static function known_claim_fields(array $body): array {
		return array_intersect_key($body, self::claim_request_spec());
	}

	private static function handle_claim($body) {
		$node = self::authenticate_node('/api/v1/agent/claim', self::body_hash());

		$in = self::validate(self::known_claim_fields($body), self::claim_request_spec());
		if ((int)$in['node_id'] !== self::$stated_node) {
			api_error('The signed identity and the stated node do not match.', 'AuthenticationError', 401);
		}

		// A poll IS the heartbeat: it is the only liveness signal this plane can
		// see for itself, and it costs nothing to record here (§3.1).
		$node->set('mgn_agent_last_poll', gmdate('Y-m-d H:i:s'));

		// And the version, because this is the only moment the node speaks for
		// itself about what it is running. It used to be recorded once, at
		// approval, and never again — so an agent that had self-updated several
		// times still read as the version it first paired with. The column was
		// confidently wrong during exactly the operation that consults it: a
		// rollout. Optional on the wire so an older agent still polls fine; it
		// simply keeps reporting nothing and the stale value stands until it
		// updates itself.
		$reported = trim((string)($in['agent_version'] ?? ''));
		if ($reported !== '' && $reported !== (string)$node->get('mgn_agent_version')) {
			$node->set('mgn_agent_version', $reported);
		}

		// Its X-Wing key, kept only when its own agent key signed it: a copy
		// export is sealed to this (the source checks the signature again).
		$kem = self::verified_kem_key($node, (string)($in['kem_public_key'] ?? ''), (string)($in['kem_signature'] ?? ''));
		if ($kem !== null && ($kem[0] !== (string)$node->get('mgn_agent_kem_public_key')
				|| $kem[1] !== (string)$node->get('mgn_agent_kem_signature'))) {
			$node->set('mgn_agent_kem_public_key', $kem[0]);
			$node->set('mgn_agent_kem_signature', $kem[1]);
		}

		// And what it can DO, which is a different fact from what it is
		// running. The plane used to derive one from the other, and derivation
		// is a guess: the first apply_update rollout read nine version numbers,
		// inferred a vocabulary that did not exist on any of those agents, and
		// collected nine refusals. Only the node knows what its binary compiled
		// in, so only the node says it.
		//
		// Absent is meaningful and is left alone: an agent at 1.10.0 or earlier
		// never reports, and an empty column is read as below the floor
		// (AgentVocabulary), where apply_update is the only job offered.
		if (array_key_exists('primitives', $in)) {
			$vocabulary = self::normalised_vocabulary($in['primitives']);
			if ($vocabulary !== (string)$node->get('mgn_agent_primitives')) {
				$node->set('mgn_agent_primitives', $vocabulary);
			}
		}
		// The recipe list, stored the same way and for the same reason. Absent
		// stays absent: an agent before 1.27.0 runs no recipes and says
		// nothing, and the column's emptiness is that fact.
		if (array_key_exists('recipes', $in)) {
			$recipes = self::normalised_recipes($in['recipes']);
			if ($recipes !== (string)$node->get('mgn_agent_recipes')) {
				$node->set('mgn_agent_recipes', $recipes);
			}
		}
		if (array_key_exists('bundle_version', $in)
			&& (string)$in['bundle_version'] !== (string)$node->get('mgn_agent_bundle_version')) {
			$node->set('mgn_agent_bundle_version', (string)$in['bundle_version']);
		}
		// The owner's log-access switch as the node last reported it. Absent
		// stays absent (an agent with no log words says nothing); empty is
		// treated the same, so only 'on' or 'off' is ever stored.
		if (array_key_exists('log_access', $in) && in_array((string)$in['log_access'], ['on', 'off'], true)
			&& (string)$in['log_access'] !== (string)$node->get('mgn_agent_log_access')) {
			$node->set('mgn_agent_log_access', (string)$in['log_access']);
		}
		// Whether Server Manager is active on the node, the same way: absent or
		// empty leaves the last answer standing, so a poll the node's database
		// could not answer does not turn a management node into a plain site.
		if (array_key_exists('server_manager', $in) && in_array((string)$in['server_manager'], ['active', 'inactive'], true)
			&& (string)$in['server_manager'] !== (string)$node->get('mgn_agent_server_manager')) {
			$node->set('mgn_agent_server_manager', (string)$in['server_manager']);
		}
		// The release its site runs, the same way: absent leaves the last
		// answer standing. The pattern above admits a release number only.
		if (array_key_exists('site_release', $in) && (string)$in['site_release'] !== ''
			&& (string)$in['site_release'] !== (string)$node->get('mgn_joinery_version')) {
			$node->set('mgn_joinery_version', (string)$in['site_release']);
		}
		// The site's setup progress, the same way: absent leaves the last
		// answer standing. Rebuilt from its closed sets as if from an attacker.
		if (array_key_exists('setup_progress', $in) && is_array($in['setup_progress'])) {
			$progress = self::setup_progress_of($in['setup_progress']);
			if ($progress !== (string)$node->get('mgn_setup_progress')) {
				$node->set('mgn_setup_progress', $progress);
			}
		}

		// The site's unseal daemon, the same way: absent leaves the last answer
		// standing. A degraded daemon is an incident (IncidentSourceUnsealDaemon).
		if (array_key_exists('unseal_daemon', $in)
			&& in_array((string)$in['unseal_daemon'], IncidentSourceUnsealDaemon::STATES, true)
			&& (string)$in['unseal_daemon'] !== (string)$node->get('mgn_agent_unseal_daemon')) {
			$node->set('mgn_agent_unseal_daemon', (string)$in['unseal_daemon']);
		}

		// Where its own self-update stands. A refused update is otherwise seen
		// only on the machine, as an agent version that never moves; stored
		// here, it is raised as an incident (IncidentSourceAgentUpdateRefused).
		// Absent leaves the last answer standing: an older agent, or one that
		// has not finished its first check since it started.
		if (array_key_exists('update_state', $in)) {
			foreach (array('mgn_agent_update_state' => 'update_state', 'mgn_agent_update_offered' => 'update_offered') as $column => $field) {
				$value = (string)($in[$field] ?? '');
				if ($value !== (string)$node->get($column)) {
					$node->set($column, $value);
				}
			}
			if (!in_array((string)$in['update_state'], ManagedNode::AGENT_UPDATE_WAITING, true)) {
				$node->set('mgn_agent_update_since', null);
			} elseif (!$node->get('mgn_agent_update_since')) {
				$node->set('mgn_agent_update_since', gmdate('Y-m-d H:i:s'));
			}
		}

		if (array_key_exists('bundle_state', $in) && (string)$in['bundle_state'] !== (string)$node->get('mgn_agent_bundle_state')) {
			$node->set('mgn_agent_bundle_state', (string)$in['bundle_state']);
		}

		if (!empty($in['container'])) {
			ManagedNode::adopt_reported_container($node, true);
		}

		// The node saying, unprompted, whether it can verify its own scripts.
		//
		// This is the case a refusal cannot cover: a node that is refusing but
		// has no job dispatched to it never gets to say so, and the poll is the
		// one moment it speaks for itself. An ABSENT field is an older agent or
		// a machine with no site tree, and must never be read as good news —
		// only an explicit answer moves the column, in either direction.
		if (array_key_exists('script_trust', $in) && (string)$in['script_trust'] !== '') {
			$trust_files = null;
			if (array_key_exists('script_trust_files', $in) && is_array($in['script_trust_files'])) {
				$trust_files = array_values(array_intersect(
					array_map('strval', $in['script_trust_files']), ReleaseManifestSource::SELF_UPDATE_FILES));
			}
			NodeMonitorHealth::note_reported_script_trust($node, (string)$in['script_trust'], $trust_files);
		}

		$node->save();

		// The node's cases, after the node row is saved so the recipe list a
		// case's source is checked against is the one this claim reported.
		// Everything a case says is re-validated and capped here; a refusal
		// is logged and costs the node nothing else, because a claim must
		// still hand out the job.
		if (array_key_exists('cases', $in) && is_array($in['cases'])) {
			try {
				self::intake_cases($node, $in['cases']);
			} catch (\Throwable $e) {
				error_log('[AgentChannel] case intake failed for node #' . (int)$node->key . ': ' . $e->getMessage());
			}
		}

		// A claim that never came back would otherwise hold this node's
		// concurrency lock. An agent that says it is idle runs nothing and holds
		// no undelivered result, so whatever this plane still has as running
		// for it was lost, and fails now (a hand-out younger than
		// IDLE_CLAIM_GRACE_SECONDS waits: this claim may be older than it): getjoinery's move (job 536) held the
		// node's queue for four hours after the machine rebooted. An older
		// agent cannot say so, and its lost job waits out its budget. Neither
		// is ever handed out again: what it did may well have happened.
		if (!empty($in['idle'])) {
			ManagementJob::markLost((int)$node->key,
				'The node\'s agent checked in with no job running and no result to deliver: the agent or '
				. 'its machine restarted before it reported, or the job never reached it. What it did on the '
				. 'node is unknown: check the node before running it again.',
				null, ManagementJob::IDLE_CLAIM_GRACE_SECONDS);
		}
		ManagementJob::failStaleClaims((int)$node->key);

		$job = self::claim_next_job_for((int)$node->key);
		if (!$job) {
			api_success(['job' => null], '', 200);
		}

		$commands = $job->get('mjb_commands');
		if (is_string($commands)) {
			$commands = json_decode($commands, true);
		}

		// The broker slot resolves HERE, at hand-out — not at build. The job
		// row at rest carries only the placeholder (__SM_BROKER_<space>_<kind>__);
		// the run's token exists only inside this signed HTTPS response. A slot
		// that cannot be resolved fails the job visibly — a placeholder must
		// never reach a node, where it would be refused as a malformed
		// credential and read as a node-side fault.
		$params = $commands['params'] ?? null;
		try {
			$params = self::resolve_credential_slots($params, $job);
		} catch (\Throwable $e) {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message',
				'A credential slot could not be resolved at dispatch: ' . $e->getMessage());
			$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
			$job->save();
			api_success(['job' => null], '', 200);
		}

		// Addressed to the id the claim was signed as: the machine refuses a
		// job for any other, and a moved machine still holds the node's id.
		$payload = [
			'job_id'    => (int)$job->key,
			'node_id'   => self::$stated_node,
			'primitive' => (string)($commands['primitive'] ?? ''),
			'params'    => self::params_as_object($params),
			'issued_at' => gmdate('c'),
		];

		// The plane must not hand a node something the node will refuse for
		// size — that would be a job that dies quietly on arrival.
		$encoded = json_encode(['api_version' => '1.0', 'data' => ['job' => $payload]]);
		$refusal = self::dispatch_refusal($in, $payload['primitive'], $params, strlen($encoded), $node);
		if ($refusal !== '') {
			$job->set('mjb_status', 'failed');
			$job->set('mjb_error_message', $refusal);
			$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
			$job->save();
			api_success(['job' => null], '', 200);
		}

		api_success(['job' => $payload], '', 200);
	}

	/**
	 * Resolve the broker slot in a primitive job's params: a backup or a
	 * re-upload names __SM_BROKER_<space id>_<kind>__ in its credential slot,
	 * and at hand-out — here, when the node's agent is actually
	 * holding the job — the management node opens a broker run in that space
	 * and puts the broker's address, the run and its token there
	 * (NodeBroker::slot_value()). The job row at rest carries only the
	 * placeholder; the token exists only inside this signed HTTPS response, and
	 * is good for the job's claim budget plus a margin.
	 *
	 * No node is handed a bucket key (specs/storage_targets.md R4): a job that
	 * names a credential slot is refused here with the reason rather than sent.
	 */
	/**
	 * A new Starter site's admin password, resolved at hand-out (site_create,
	 * specs/starter_tier.md). The job row carries only __SM_ADMIN_PASSWORD_<provision>__;
	 * the password is opened from the provision's sealed column into this
	 * signed response and nowhere else, so no job row, page or backup of the
	 * job table ever holds it. Only that provision's own install job, on its
	 * own host's agent, while the buyer has not yet been shown the password.
	 */
	private static function resolve_admin_password_slot(int $provision_id, $job): string {
		if (!$job || (string)$job->get('mjb_job_type') !== 'site_create') {
			throw new Exception('an admin password is handed only to a site_create job');
		}
		$provision = new CustomerCloudProvision($provision_id, TRUE);
		if (!$provision->key || $provision->get('cvp_delete_time') || !$provision->is_container()
				|| (int)$provision->get('cvp_install_job_id') !== (int)$job->key) {
			throw new Exception('provision ' . $provision_id . ' is not the starter site this job installs');
		}
		$host = new ManagedHost((int)$provision->get('cvp_mgh_managed_host_id'), TRUE);
		if (!$host->key || (int)$host->get('mgh_mgn_managed_node_id') !== (int)$job->get('mjb_mgn_managed_node_id')) {
			throw new Exception('the job is not addressed to the agent of the host the site is placed on');
		}
		if ($provision->admin_password_state() !== 'sealed') {
			throw new Exception('the site\'s first password has already been shown, or was never sealed');
		}
		$opened = (new SecretBox())->open((string)$provision->get('cvp_admin_pass_sealed'));
		if (($opened['state'] ?? '') !== SecretBox::OPEN_OK || (string)$opened['value'] === '') {
			throw new Exception('the site\'s sealed first password cannot be opened');
		}
		return (string)$opened['value'];
	}

	private static function resolve_credential_slots($params, $job = null) {
		if (!is_array($params)) {
			return $params;
		}
		foreach ($params as $key => $value) {
			if (!is_string($value)) {
				continue;
			}
			if (preg_match('/^__SM_(RUN_|NODE_)?CREDS_\d+__$/', $value)) {
				throw new Exception('this job was built to hand the node a bucket key, which no node is given any more; '
					. 'start it again and it goes through the backup broker');
			}
			if (preg_match('/^__SM_ADMIN_PASSWORD_(\d+)__$/', $value, $pm)) {
				$params[$key] = self::resolve_admin_password_slot((int)$pm[1], $job);
				continue;
			}
			if (!preg_match('/^__SM_BROKER_(\d+)_(backup|upload)__$/', $value, $m)) {
				continue;
			}
			$node = $job ? new ManagedNode((int)$job->get('mjb_mgn_managed_node_id'), TRUE) : null;
			if (!$node || !$node->key) {
				throw new Exception('a broker run is opened for the job\'s own node, and this job names none');
			}
			$space = new StorageSpace((int)$m[1], TRUE);
			if (!$space->key) {
				throw new Exception('storage space ' . (int)$m[1] . ' does not exist');
			}
			// A job handed out again (its claim was lost) replaces the run it
			// opened before: one open run per job, so two never sign one name.
			if ((int)$job->get('mjb_svr_shelf_run_id') > 0) {
				$earlier = new ShelfRun((int)$job->get('mjb_svr_shelf_run_id'), TRUE);
				if ($earlier->key) {
					NodeBroker::abort($earlier, 'The job was handed out again; this run was replaced by a new one.');
				}
			}
			list($run, $token) = NodeBroker::open($node, $space, $m[2], self::broker_token_lifetime($job));
			$job->set('mjb_svr_shelf_run_id', (int)$run->key);
			$job->save();
			$params[$key] = NodeBroker::slot_value($run, $token);
		}
		return $params;
	}

	/**
	 * How long a broker run's token is accepted: the job's own budget plus a
	 * margin. Derived from the claim budget rather than fixed, because the
	 * thing the token has to outlast is the upload — and one that expires
	 * mid-upload reads at the node as a refusal half way through an archive.
	 */
	private static function broker_token_lifetime($job): int {
		$budget = 0;
		if ($job) {
			$budget = (int)ManagementJob::claimBudgetSeconds($job);
		}
		if ($budget <= 0) {
			$budget = 3 * 3600;
		}
		return min(86400 * 7, $budget + NodeBroker::TOKEN_MARGIN_SECONDS);
	}

	/**
	 * Render a job's params as a JSON OBJECT, always.
	 *
	 * PHP decodes {} into an empty array and re-encodes an empty array as [],
	 * so a parameterless job would arrive at the node as a JSON list where its
	 * validator expects an object — and be refused for being the wrong shape
	 * rather than run. The asymmetry is PHP's, so it is corrected on PHP's side
	 * of the wire rather than by teaching the node to accept two shapes.
	 */
	private static function params_as_object($params) {
		if (!is_array($params) || $params === []) {
			return new stdClass();
		}
		if (array_is_list($params)) {
			// A list is not a parameter object at all; a job carrying one is
			// malformed, and sending {} is the honest rendering of "no usable
			// parameters" — the node then refuses anything the primitive
			// actually required.
			return new stdClass();
		}
		return (object)$params;
	}

	/**
	 * Claim the oldest pending primitive job for THIS node.
	 *
	 * The node id is the one the signature proved. Selection honours the same
	 * per-node concurrency rule the local job source uses: one job at a time.
	 */
	private static function claim_next_job_for($node_id) {
		$db = DbConnector::get_instance()->get_db_link();

		$running = $db->prepare(
			"SELECT count(*) FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_status = 'running' AND mjb_delete_time IS NULL"
		);
		$running->execute([$node_id]);
		if ((int)$running->fetchColumn() > 0) {
			return null;
		}

		$q = $db->prepare(
			"SELECT mjb_management_job_id FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ?
			   AND mjb_status = 'pending'
			   AND mjb_delete_time IS NULL
			   AND jsonb_exists(mjb_commands, 'primitive')
			 ORDER BY mjb_management_job_id ASC LIMIT 1"
		);
		$q->execute([$node_id]);
		$job_id = $q->fetchColumn();
		if (!$job_id) {
			return null;
		}

		// Atomic claim: the WHERE clause is the lock. A second poller loses the
		// race and is told there is nothing, which is true for it.
		$claim = $db->prepare(
			"UPDATE mjb_management_jobs
			 SET mjb_status = 'running',
			     mjb_started_time = now(),
			     mjb_claim_attempts = COALESCE(mjb_claim_attempts, 0) + 1,
			     mjb_update_time = now()
			 WHERE mjb_management_job_id = ? AND mjb_status = 'pending' AND mjb_mgn_managed_node_id = ?"
		);
		$claim->execute([$job_id, $node_id]);
		if ($claim->rowCount() === 0) {
			return null;
		}

		return new ManagementJob($job_id, TRUE);
	}

	// ==================================================================
	// Result
	// ==================================================================

	private static function handle_result($body) {
		$node = self::authenticate_node('/api/v1/agent/result', self::body_hash());

		$in = self::validate($body, [
			'node_id'         => ['type' => 'int',    'required' => true],
			'job_id'          => ['type' => 'int',    'required' => true],
			'status'          => ['type' => 'string', 'required' => true, 'max' => 16],
			'data'            => ['type' => 'object'],
			'log'             => ['type' => 'string', 'max' => self::MAX_LOG_BYTES],
			'log_truncated'   => ['type' => 'bool'],
			'log_total_bytes' => ['type' => 'int'],
			'refusal_reason'  => ['type' => 'string', 'max' => 2048],
		]);

		if ((int)$in['node_id'] !== self::$stated_node) {
			api_error('The signed identity and the stated node do not match.', 'AuthenticationError', 401);
		}
		if (!in_array($in['status'], ManagementJob::AGENT_OUTCOMES, true)) {
			api_error('Result status must be completed, failed or refused.', 'ValidationError', 400);
		}

		$was_lost = false;
		$job = self::load_reportable_job((int)$in['job_id'], (int)$node->key, $was_lost);
		self::record_result($node, $job, $in);

		// A copy's take_node_id result is answered with the swap, or without
		// it: the copy takes its source's node id only when this answer says
		// node_id_taken (specs/site_copy.md D4). The swap is made here and
		// nowhere else, because only here does the copy hear about it.
		$taken = self::settle_take($job, (string)$in['status'], $was_lost);

		// A site copy's step: its run moves on now, not at the next task tick.
		// After the swap, so a switch-over judges take_node_id by what it did.
		$job->load();
		SiteCopyRunner::job_finished($job);
		// A rollout's step, the same: the next check, apply or node starts now.
		StagedRolloutRunner::job_finished($job);

		api_success($taken > 0 ? ['recorded' => true, 'node_id_taken' => $taken] : ['recorded' => true], '', 200);
	}

	/**
	 * Record a node's validated result on its running job, and fold it into the
	 * node's own columns.
	 *
	 * The one point a node's result is written on this plane, so it is also the
	 * one point terminal control codes are taken out: a script that colours its
	 * log lines (`\e[0;34m[INFO]\e[0m`) would otherwise carry the escapes into
	 * mjb_output, into every field a processor reads out of it (mjb_result, the
	 * node's backup and verify messages) and so onto the card. Stripped from
	 * every string in the data object, the log and the refusal reason.
	 *
	 * $in is the validated result body (status, data, log, log_truncated,
	 * log_total_bytes, refusal_reason); $job is the node's running job.
	 */
	public static function record_result($node, $job, array $in) {
		$in['data']           = self::strip_terminal_codes($in['data'] ?? null);
		$in['log']            = self::strip_terminal_codes($in['log'] ?? null);
		$in['refusal_reason'] = self::strip_terminal_codes($in['refusal_reason'] ?? null);

		// The envelope is CONSTRUCTED here, by re-encoding the object that just
		// passed validation. The node never supplies a string this plane stores
		// verbatim and later parses as its own — the only shape that reaches
		// mjb_output is one this file built.
		$output = '';
		if (!empty($in['data'])) {
			$output .= json_encode(['api_version' => '1.0', 'data' => $in['data']]) . "\n";
		}
		if (!empty($in['log'])) {
			$output .= "\n=== Agent log ===\n" . SmSecretRedactor::redact(substr($in['log'], 0, self::MAX_LOG_BYTES)) . "\n";
		}
		if (!empty($in['log_truncated'])) {
			$output .= '[Log truncated by the agent — ' . (int)($in['log_total_bytes'] ?? 0)
				. " bytes were produced.]\n";
		}

		$job->set('mjb_output', $output);
		$job->set('mjb_current_step', 1);
		$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
		// What the node actually said, kept verbatim and separately from
		// mjb_status. A refusal is a terminal failure to every dashboard, and
		// also a distinct fact worth counting on its own.
		$job->set('mjb_agent_outcome', $in['status']);

		if ($in['status'] === 'completed') {
			$job->set('mjb_status', 'completed');
		} else {
			// A refusal is a decision the node made, not a fault, and it is
			// recorded as such in the message. It shares the 'failed' status
			// because every consumer of a terminal job already understands that
			// one, and inventing a fourth status would quietly change the
			// meaning of every status filter on the dashboard.
			$job->set('mjb_status', 'failed');
			$reason = trim((string)($in['refusal_reason'] ?? ''));
			$job->set('mjb_error_message', $in['status'] === 'refused'
				? 'Refused by the node: ' . ($reason !== '' ? $reason : 'no reason given')
				: ($reason !== '' ? $reason : 'The primitive failed on the node.'));
		}
		$job->save();

		// The node has reported, so it writes nothing more for this job: a broker
		// run it left open (a backup it skipped or refused before beginning) is
		// closed now, not left for the fleet pass to find expired hours later.
		try {
			NodeBroker::closeForJob($job);
		} catch (Throwable $e) {
			error_log('AgentChannelEndpoint: could not close the broker run of job '
				. $job->key . ': ' . $e->getMessage());
		}

		// A refusal on trust grounds is a fact about the NODE, not about this job.
		// Recorded here, as it arrives, because the alternative is what actually
		// happened to getjoinery: the reason sat in mjb_error_message on four
		// nightly backup failures and two upgrades over four days, and no surface
		// ever said the node had stopped being manageable.
		try {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeMonitorHealth.php'));
			NodeMonitorHealth::note_script_trust($node, $job);
		} catch (Throwable $e) {
			error_log('AgentChannelEndpoint: could not record script trust for job '
				. $job->key . ': ' . $e->getMessage());
		}

		// Fold the result into the node's own columns NOW, rather than leaving it
		// for whoever next opens a page — a failed one as much as a completed
		// one. A verify or a backup that failed is exactly what the card must
		// say, and left for the dashboard sweep it read as the last pass to
		// every health check that ran first.
		//
		// Every other caller of the processor is a page view or a scheduled pass,
		// so a finished job sat unprocessed until someone looked — and the node
		// columns it feeds (mgn_joinery_version, mgn_last_status_data, the SSL
		// state, the backup and verify outcomes) went on reporting the previous
		// answer. Eighteen check_status jobs completed over one night's rollout
		// while the dashboard still showed the version from three releases
		// earlier, which is the worst possible moment for it to be wrong.
		// JobResultProcessor::process_if_due is the same rule the sweep applies.
		//
		// Never fatal: the node has done its part and been told so. A plane-side
		// folding error is this plane's problem to log, not a reason to make the
		// node believe its result was rejected and send it again.
		try {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
			JobResultProcessor::process_if_due($job);
		} catch (Throwable $e) {
			error_log('AgentChannelEndpoint: could not process result for job '
				. $job->key . ': ' . $e->getMessage());
		}
	}

	/**
	 * Terminal control sequences taken out of a node's words: CSI (colours,
	 * cursor moves — `ESC [ … final`), OSC (`ESC ] … BEL` or `ESC ] … ESC \`),
	 * character-set selections (`ESC ( B`), the remaining two-byte escapes,
	 * and any ESC left over. Strings anywhere
	 * in an array are cleaned, keys and non-strings are left as they are.
	 */
	public static function strip_terminal_codes($value) {
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$value[$k] = self::strip_terminal_codes($v);
			}
			return $value;
		}
		if (!is_string($value) || (strpos($value, "\x1b") === false && strpos($value, "\xc2\x9b") === false)) {
			return $value;
		}
		$clean = preg_replace([
			'/\x1b\[[0-?]*[ -\/]*[@-~]/',            // CSI
			'/\xc2\x9b[0-?]*[ -\/]*[@-~]/',          // 8-bit CSI, UTF-8 encoded
			'/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)?/', // OSC
			'/\x1b[!-\/]+[0-~]/',                     // character-set and other nF escapes (ESC ( B)
			'/\x1b[@-Z\\\\-_]/',                     // other two-byte escapes
			'/\x1b/',                                // a lone ESC
		], '', $value);
		return ($clean === null) ? str_replace("\x1b", '', $value) : $clean;
	}

	/**
	 * Reduce a reported vocabulary to names this plane will store.
	 *
	 * Every name is re-validated against the same shape the agent's own
	 * registry enforces, duplicates are dropped and the list is sorted, so what
	 * lands in the column is a canonical set rather than whatever arrived. That
	 * matters twice: it is compared against the stored value on every poll (a
	 * re-ordered list must not read as a change), and it is what has_primitive()
	 * consults, so a name that could not be a primitive must never get in.
	 */
	public static function normalised_vocabulary($reported) {
		$names = [];
		foreach (explode(',', (string)$reported) as $name) {
			$name = trim($name);
			if ($name === '' || !preg_match('/^[a-z][a-z0-9_]{2,39}$/', $name)) {
				continue;
			}
			$names[$name] = true;
			if (count($names) >= self::MAX_VOCABULARY_NAMES) {
				break;
			}
		}
		ksort($names);
		return implode(',', array_keys($names));
	}

	/** The three modes a recipe may report. Anything else is dropped. */
	const RECIPE_MODES = ['report-only', 'armed', 'not-applicable'];

	/** The three answers a recipe's check may give, as the agent's own Kind names them. */
	const RECIPE_VERDICTS = ['pass', 'fail', 'unknown'];

	/**
	 * Reduce a reported recipe list to entries this plane will store.
	 *
	 * Each entry is name:mode or, once the check has run, name:mode:verdict.
	 * The name is re-validated against the shape the agent's own registry
	 * enforces, the mode and the verdict against the closed sets above (an
	 * entry with a verdict outside the set is dropped whole; a verdict on a
	 * not-applicable recipe, which is never checked, is dropped from the
	 * entry), duplicates collapse to one (the last reported wins, which on a
	 * single claim is the only one), and the list is sorted — the same
	 * canonical form normalised_vocabulary() gives, so a re-ordered report
	 * never reads as a change and nothing that could not be a recipe gets in.
	 *
	 * The verdict is there because a mode says whether a recipe acts and
	 * nothing about whether its subject is right: without it a node whose
	 * check fails every ten minutes reads as healthy here (the case proof of
	 * 2026-09-16, three hours of fail behind 'fail2ban:report-only').
	 */
	public static function normalised_recipes($reported) {
		$entries = [];
		foreach (explode(',', (string)$reported) as $entry) {
			$entry = trim($entry);
			if ($entry === '' || strpos($entry, ':') === false) {
				continue;
			}
			$parts = explode(':', $entry);
			if (count($parts) > 3) {
				continue;
			}
			$name = $parts[0];
			$mode = $parts[1];
			$verdict = $parts[2] ?? '';
			if (!preg_match('/^[a-z][a-z0-9_]{2,39}$/', $name) || !in_array($mode, self::RECIPE_MODES, true)) {
				continue;
			}
			// A third segment, when present, is one of the three answers;
			// an empty one (a trailing colon) is malformed and drops the entry.
			if (count($parts) === 3 && !in_array($verdict, self::RECIPE_VERDICTS, true)) {
				continue;
			}
			if ($mode === 'not-applicable') {
				$verdict = '';
			}
			$entries[$name] = $verdict === '' ? $mode : $mode . ':' . $verdict;
			if (count($entries) >= self::MAX_VOCABULARY_NAMES) {
				break;
			}
		}
		ksort($entries);
		$out = [];
		foreach ($entries as $name => $rest) {
			$out[] = $name . ':' . $rest;
		}
		return implode(',', $out);
	}

	/**
	 * A stored recipe list as name => mode, for the node page and the case
	 * intake's source check.
	 */
	public static function recipes_of($node) {
		$out = [];
		foreach (self::recipe_entries_of($node) as $name => $entry) {
			$out[$name] = $entry['mode'];
		}
		return $out;
	}

	/**
	 * What each recipe's check last said, as name => pass|fail|unknown, from
	 * the stored list; a recipe that has not reported a verdict (an agent
	 * before 1.33.0, a not-applicable recipe, a process that has not ticked
	 * yet) is absent.
	 */
	public static function recipe_verdicts_of($node) {
		$out = [];
		foreach (self::recipe_entries_of($node) as $name => $entry) {
			if ($entry['verdict'] !== '') {
				$out[$name] = $entry['verdict'];
			}
		}
		return $out;
	}

	/** The stored list as name => ['mode' => ..., 'verdict' => ...] (verdict '' when none). */
	private static function recipe_entries_of($node) {
		$out = [];
		$stored = (string)$node->get('mgn_agent_recipes');
		if ($stored === '') {
			return $out;
		}
		foreach (explode(',', self::normalised_recipes($stored)) as $entry) {
			if ($entry === '') {
				continue;
			}
			$parts = explode(':', $entry);
			$out[$parts[0]] = ['mode' => $parts[1], 'verdict' => $parts[2] ?? ''];
		}
		return $out;
	}

	// ==================================================================
	// Cases
	// ==================================================================

	/**
	 * Take in the cases one claim carries and return what became of each,
	 * keyed by the source the node used: 'stored', 'appended', 'closed',
	 * 'unchanged', or 'refused: <why>'. Refusals are logged with the node.
	 *
	 * The rules (specs/agent_tier1_recipes.md, settled Q3):
	 *   - a new id is stored, open or closed as the node says it is;
	 *   - a known id is appended to: the note count, the newest note, and a
	 *     body when one rides (the node sends its body again after a restart,
	 *     and the plane takes the newer);
	 *   - a close the node reports is recorded; the plane never closes a case
	 *     on its own judgement and a closed case never reopens;
	 *   - at most one open case per source per node. A node mints ids in
	 *     order, and a new escalation cannot open on the node until the old
	 *     one closed, so a HIGHER id arriving open while an older one is open
	 *     here means the older one's close went unheard: it is closed with a
	 *     note saying so. A LOWER id is a replay or a forgery and is refused.
	 *   - at most MAX_OPEN_CASES_PER_NODE open per node and
	 *     MAX_CASES_PER_CLAIM per claim, whatever the node says.
	 */
	public static function intake_cases($node, array $cases): array {
		$outcomes = [];
		$node_id = (int)$node->key;
		$recipes = self::recipes_of($node);
		$now = gmdate('Y-m-d H:i:s');
		$seen = 0;
		foreach ($cases as $source => $entry) {
			$label = self::safe_label($source);
			if (++$seen > self::MAX_CASES_PER_CLAIM) {
				$outcomes[$label] = 'refused: more than ' . self::MAX_CASES_PER_CLAIM . ' cases in one claim';
				self::log_case_refusal($node_id, $label, $outcomes[$label]);
				continue;
			}
			$clean = self::normalised_case((string)$source, $entry, $recipes);
			if (is_string($clean)) {
				$outcomes[$label] = 'refused: ' . $clean;
				self::log_case_refusal($node_id, $label, $clean);
				continue;
			}
			$outcomes[$clean['source']] = self::record_case($node_id, $clean, $now);
			if (strpos($outcomes[$clean['source']], 'refused') === 0) {
				self::log_case_refusal($node_id, $clean['source'], $outcomes[$clean['source']]);
			}
		}
		return $outcomes;
	}

	private static function log_case_refusal(int $node_id, string $source, string $why): void {
		error_log('[AgentChannel] case from node #' . $node_id . ' (' . $source . ') ' . $why);
	}

	/**
	 * Store, append to or close one normalised case. Returns the outcome word.
	 *
	 * A case rides every claim, so most calls change nothing: an open case is
	 * re-stamped as still seen at most once per CASE_SEEN_INTERVAL and a
	 * closed summary, which rides until the next escalation replaces it, is
	 * never written at all. A note is taken when the node's count is higher
	 * OR its note time is newer: after a ledger trim and a restart the node's
	 * count starts again from a lower number, and the newest note is still
	 * the newest. The stored count never goes down.
	 */
	private static function record_case(int $node_id, array $c, string $now): string {
		$existing = IncidentRecord::find($node_id, $c['source'], $c['id']);
		if ($existing !== null) {
			if (!$existing->is_open() && $c['status'] === IncidentRecord::STATUS_OPEN) {
				return 'refused: case #' . $c['id'] . ' is closed here and a closed case does not reopen';
			}
			$outcome = 'unchanged';
			$stored_count = (int)$existing->get('inc_note_count');
			if ($c['notes'] > $stored_count
				|| self::is_newer($c['last_note_time'], $existing->get('inc_last_note_time'))) {
				$existing->set('inc_note_count', max($c['notes'], $stored_count));
				$existing->set('inc_last_note', $c['last_note']);
				$existing->set('inc_last_note_time', $c['last_note_time']);
				$outcome = 'appended';
			}
			if ($c['body'] !== null) {
				$existing->set('inc_body', $c['body']);
				$outcome = 'appended';
			}
			$cleared = false;
			if ($existing->is_open() && $c['status'] === IncidentRecord::STATUS_CLOSED) {
				$existing->set('inc_status', IncidentRecord::STATUS_CLOSED);
				$existing->set('inc_closed_time', $c['closed'] ?? $now);
				$existing->set('inc_close_reason', $c['close_reason']);
				$outcome = 'closed';
				$cleared = true;
			}
			if ($outcome === 'unchanged') {
				if (!$existing->is_open()) {
					return $outcome;
				}
				$seen = trim((string)$existing->get('inc_last_seen_time'));
				if ($seen !== '' && strtotime($seen . ' UTC') > strtotime($now . ' UTC') - self::CASE_SEEN_INTERVAL) {
					return $outcome;
				}
			}
			$existing->set('inc_last_seen_time', $now);
			$existing->save();
			if ($cleared) {
				IncidentEvent::record((int)$existing->key, IncidentEvent::KIND_CLEARED, $c['closed'] ?? $now, null,
					(string)$c['close_reason']);
			}
			return $outcome;
		}

		$open = IncidentRecord::open_for($node_id, $c['source']);
		if ($open !== null) {
			if ($c['id'] <= (int)$open->get('inc_node_case_id')) {
				return 'refused: case #' . $c['id'] . ' is not newer than the open case #' . (int)$open->get('inc_node_case_id');
			}
			// The node moved on to a newer case, which it can only do after
			// closing this one; the close was not heard. Record that, in the
			// plane's own words, so the row is never mistaken for a fault the
			// node still reports.
			$open->set('inc_status', IncidentRecord::STATUS_CLOSED);
			$open->set('inc_closed_time', $now);
			$open->set('inc_close_reason', 'closed on the node before its case #' . $c['id']
				. ' opened; the node\'s own close was not heard by this management node');
			$open->save();
			IncidentEvent::record((int)$open->key, IncidentEvent::KIND_CLEARED, $now, null, (string)$open->get('inc_close_reason'));
		}
		if ($c['status'] === IncidentRecord::STATUS_OPEN
			&& IncidentRecord::open_count($node_id) >= self::MAX_OPEN_CASES_PER_NODE) {
			return 'refused: this node already has ' . self::MAX_OPEN_CASES_PER_NODE . ' open cases';
		}

		$row = new IncidentRecord();
		$row->set('inc_mgn_managed_node_id', $node_id);
		$row->set('inc_source', $c['source']);
		$row->set('inc_recipe', $c['recipe']);
		$row->set('inc_node_case_id', $c['id']);
		$row->set('inc_status', $c['status']);
		$row->set('inc_opened_time', $c['opened']);
		$row->set('inc_reason', $c['reason']);
		$row->set('inc_note_count', $c['notes']);
		$row->set('inc_last_note', $c['last_note']);
		$row->set('inc_last_note_time', $c['last_note_time']);
		$row->set('inc_closed_time', $c['closed']);
		$row->set('inc_close_reason', $c['close_reason']);
		$row->set('inc_body', $c['body']);
		$row->set('inc_first_seen_time', $now);
		$row->set('inc_last_seen_time', $now);
		$row->set('inc_title', IncidentTitles::for_source($c['source']));
		$row->set('inc_severity', IncidentRecord::SEVERITY_WARNING);
		$row->save();
		// The timeline, in the node's own times. A case first heard already
		// closed (the node fixed it between polls) still opened and still
		// needs a look: it is new, shown as cleared.
		IncidentEvent::record((int)$row->key, IncidentEvent::KIND_OPENED, $c['opened'] ?? $now, null, (string)$c['reason']);
		if ($c['status'] === IncidentRecord::STATUS_CLOSED) {
			IncidentEvent::record((int)$row->key, IncidentEvent::KIND_CLEARED, $c['closed'] ?? $now, null, (string)$c['close_reason']);
		}
		return 'stored';
	}

	/**
	 * Reduce one reported case to what this plane will store, or say why it
	 * will not. Pure, so a test can hand it anything a hostile node might.
	 *
	 * @param string $source   the key the node filed it under
	 * @param mixed  $entry    the case as decoded from the claim
	 * @param array  $recipes  the node's recipe list, name => mode
	 * @return array|string    the clean case, or the refusal reason
	 */
	public static function normalised_case(string $source, $entry, array $recipes) {
		if (!is_array($entry) || array_is_list($entry)) {
			return 'a case must be a JSON object';
		}
		if (!preg_match('/^[a-z][a-z0-9_]{0,15}:[a-z][a-z0-9_]{2,39}$/', $source)) {
			return 'the source is not in kind:name form';
		}
		if (($entry['source'] ?? null) !== $source) {
			return 'the case names a source other than the one it is filed under';
		}
		$recipe = '';
		if (strpos($source, 'recipe:') === 0) {
			$recipe = substr($source, strlen('recipe:'));
			if (!isset($recipes[$recipe])) {
				return 'the node does not report a recipe named ' . self::safe_label($recipe);
			}
			if (($entry['recipe'] ?? '') !== $recipe) {
				return 'the recipe field does not match the source';
			}
		} elseif (!in_array($source, self::CASE_SOURCES, true)) {
			return 'the source is not one this plane knows';
		}
		$id = $entry['id'] ?? null;
		if (!is_int($id) || $id < 1 || $id > 2147483647) {
			return 'the id must be a positive whole number';
		}
		$status = $entry['status'] ?? null;
		if ($status !== IncidentRecord::STATUS_OPEN && $status !== IncidentRecord::STATUS_CLOSED) {
			return 'the status must be open or closed';
		}
		$notes = $entry['notes'] ?? 0;
		if (!is_int($notes) || $notes < 0) {
			return 'the note count must be a whole number';
		}
		$clean = [
			'source'         => $source,
			'recipe'         => $recipe,
			'id'             => $id,
			'status'         => $status,
			'opened'         => self::case_time($entry['opened'] ?? null),
			'reason'         => self::case_text($entry['reason'] ?? '', self::MAX_CASE_TEXT),
			'notes'          => min($notes, 2147483647),
			'last_note'      => self::case_text($entry['last_note'] ?? '', self::MAX_CASE_TEXT),
			'last_note_time' => self::case_time($entry['last_note_time'] ?? null),
			'closed'         => $status === IncidentRecord::STATUS_CLOSED ? self::case_time($entry['closed'] ?? null) : null,
			'close_reason'   => $status === IncidentRecord::STATUS_CLOSED ? self::case_text($entry['close_reason'] ?? '', self::MAX_CASE_TEXT) : '',
			'body'           => null,
		];
		if (isset($entry['body'])) {
			if (!is_array($entry['body']) || array_is_list($entry['body'])) {
				return 'the body must be a JSON object';
			}
			$clean['body'] = self::normalised_case_body($entry['body']);
		}
		return $clean;
	}

	/** The body of a case, rebuilt from a closed set of keys, every value bounded. */
	private static function normalised_case_body(array $body): array {
		$mode = $body['mode'] ?? '';
		$attempts = [];
		if (isset($body['attempts']) && is_array($body['attempts'])) {
			foreach (array_slice(array_values($body['attempts']), 0, self::MAX_CASE_ATTEMPTS) as $a) {
				if (!is_array($a)) {
					continue;
				}
				$word = $a['word'] ?? '';
				if (!is_string($word) || !preg_match('/^[a-z][a-z0-9_]{2,39}$/', $word)) {
					continue;
				}
				$id = $a['id'] ?? 0;
				$outcome = $a['outcome'] ?? '';
				$amode = $a['mode'] ?? '';
				$attempts[] = [
					'id'      => (is_int($id) && $id >= 0) ? $id : 0,
					'started' => self::case_time($a['started'] ?? null),
					'word'    => $word,
					'mode'    => in_array($amode, self::RECIPE_MODES, true) ? $amode : '',
					'outcome' => in_array($outcome, self::CASE_ATTEMPT_OUTCOMES, true) ? $outcome : 'unknown',
					'ended'   => self::case_time($a['ended'] ?? null),
					'detail'  => self::case_text($a['detail'] ?? '', self::MAX_CASE_ATTEMPT_DETAIL),
				];
			}
		}
		$hr = $body['host_report'] ?? null;
		if (is_array($hr) && !array_is_list($hr)) {
			$host_report = JobResultProcessor::sanitise_host_report($hr);
		} elseif (is_string($hr)) {
			$host_report = self::case_text($hr, self::MAX_CASE_TEXT);
		} else {
			$host_report = 'unknown';
		}
		return [
			'mode'        => in_array($mode, self::RECIPE_MODES, true) ? $mode : 'unknown',
			'attempts'    => $attempts,
			'host_report' => $host_report,
			'vocabulary'  => self::normalised_vocabulary($body['vocabulary'] ?? ''),
			'recipes'     => self::normalised_recipes($body['recipes'] ?? ''),
		];
	}

	/**
	 * Free text off the wire: a string, valid UTF-8, no control characters,
	 * at most $max characters. Stored as text and escaped wherever shown; this
	 * is the cap, not the escape.
	 */
	public static function case_text($value, int $max): string {
		if (!is_string($value)) {
			return '';
		}
		if (!mb_check_encoding($value, 'UTF-8')) {
			$value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
		}
		$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
		$value = trim((string)$value);
		if (mb_strlen($value, 'UTF-8') > $max) {
			$value = mb_substr($value, 0, $max, 'UTF-8') . '…';
		}
		return $value;
	}

	/** An RFC 3339 UTC time off the wire as a stored timestamp, or null. */
	/** Whether a reported note time (case_time form, or null) is later than a stored one. */
	private static function is_newer(?string $reported, $stored): bool {
		if ($reported === null) {
			return false;
		}
		$stored = trim((string)$stored);
		if ($stored === '') {
			return true;
		}
		return strtotime($reported . ' UTC') > strtotime($stored . ' UTC');
	}

	public static function case_time($value): ?string {
		if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?Z$/', $value, $m)) {
			return null;
		}
		if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 60) {
			return null;
		}
		return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
	}

	// ==================================================================
	// Artifact
	// ==================================================================

	/**
	 * Hand a machine the bytes of its next agent binary, or of the signed
	 * support bundle.
	 *
	 * WHY THIS IS NOT A TRUST CHANGE, and it is worth saying plainly because
	 * "the agent downloads its own binary from the management node" reads
	 * alarming until you notice what this plane cannot do: IT CANNOT SIGN ONE.
	 * The release key is not here. The agent verifies every artifact against an
	 * Ed25519 public key compiled into its own binary at build time, and the
	 * support bundle against the signature the bundle itself carries — neither
	 * check makes a network call, and neither can be satisfied by anything this
	 * plane produces. So a compromised plane serving a hostile binary gets a
	 * refusal and a recorded rejection, exactly as it would from a hostile file
	 * dropped in a node's own agent_dist. This endpoint is a DELIVERY ROUTE for
	 * bytes that were always verified on arrival.
	 *
	 * What it exists for: a machine with no Joinery site — a mail relay, a
	 * Docker host — never receives a platform release, so nothing ever delivers
	 * an artifact to it. Before this it held whatever version it was installed
	 * with, for ever, and could run no script primitive at all.
	 *
	 * WHO IS HOSTILE: still the node (§3.5.8). It names a KIND from a closed set
	 * and, for a binary, an ARCHITECTURE matched against a pattern — never a
	 * file, never a path, never a version. This plane resolves what to send from
	 * its own manifest, so there is no shape in which a node's request selects a
	 * file of its choosing. Body fetches are metered on their own bucket
	 * because they are the expensive ones, and each is recorded: a read is
	 * loud (§3.5.6).
	 */
	/**
	 * Every field the artifact endpoint accepts, and nothing else.
	 *
	 * Public and in one place because the test that pins this endpoint's path
	 * safety has to check the SAME spec the endpoint enforces. A second copy in
	 * a test file is a copy that can agree with itself while disagreeing with
	 * the code — which is the one failure a path-safety test must not have.
	 */
	public static function artifact_request_spec(): array {
		return [
			'node_id'  => ['type' => 'int', 'required' => true],
			'kind'     => ['type' => 'string', 'required' => true, 'max' => 32],
			// The architecture this build runs on. Matched, not interpolated —
			// it selects a manifest entry and never reaches the filesystem.
			'platform' => ['type' => 'string', 'max' => 32, 'pattern' => '/^linux-[a-z0-9]{3,12}$/'],
			// Which artifact's manifest, and at which version ('' is core).
			// Both are re-checked by ReleaseManifestSource before either is
			// resolved to anything; neither is ever joined onto a path here.
			'owner'    => ['type' => 'string', 'max' => 128],
			'version'  => ['type' => 'string', 'max' => 24],
			// For a release_file: which of the five deployment files. A closed
			// set re-checked by ReleaseManifestSource; never joined onto a path.
			'file'     => ['type' => 'string', 'max' => 64, 'pattern' => '/^public_html\/(utils|includes)\/[A-Za-z_]+\.php$/'],
			// For a release_file: the sha256 the node's signed manifest lists for
			// it. Lower-case hex only; compared against archive members, never
			// joined onto a path. With it, the version is a hint of where to look.
			'sha256'   => ['type' => 'string', 'max' => 64, 'pattern' => '/^[0-9a-f]{64}$/'],
		];
	}

	private static function handle_artifact($body) {
		$node = self::authenticate_node('/api/v1/agent/artifact', self::body_hash());

		$in = self::validate($body, self::artifact_request_spec());
		if ((int)$in['node_id'] !== self::$stated_node) {
			api_error('The signed identity and the stated node do not match.', 'AuthenticationError', 401);
		}

		$kind = (string)$in['kind'];
		if (!in_array($kind, self::ARTIFACT_KINDS, true)) {
			api_error('Unknown artifact kind.', 'ValidationError', 400);
		}

		$dist_dir = PathHelper::getIncludePath('agent_dist');

		// A live-proof test build trusts only its run's throwaway key: this
		// plane's agent and bundle would each be refused, and each refusal
		// raised as an incident. It is offered none, as a plane with none
		// answers (WP7, Q8).
		if ($node->get('mgn_agent_test_build') && in_array($kind, self::OWN_BUILD_KINDS, true)) {
			switch ($kind) {
				case 'agent_manifest':  api_success(['manifest' => ''], '', 200);
				case 'agent_statement': api_success(['statement' => ''], '', 200);
				case 'bundle_manifest': api_success(['available' => false], '', 200);
				default: api_error('This node runs a live-proof test build; this plane offers it no agent or bundle.', 'ActionError', 404);
			}
		}

		switch ($kind) {
			case 'release_manifest':
				self::serve_release_manifest((string)($in['owner'] ?? ''), (string)($in['version'] ?? ''));
				break;
			case 'release_file':
				self::serve_release_file((string)($in['version'] ?? ''), (string)($in['file'] ?? ''), (string)($in['sha256'] ?? ''));
				break;
			case 'release_archive':
				self::serve_release_archive($node, (string)($in['version'] ?? ''));
				break;
			case 'agent_manifest':
				self::serve_agent_manifest($dist_dir);
				break;
			case 'agent_statement':
				self::serve_agent_statement($dist_dir);
				break;
			case 'agent_binary':
				self::meter_artifact_body($node, $kind);
				self::serve_agent_binary($dist_dir, (string)($in['platform'] ?? ''));
				break;
			case 'bundle_manifest':
				self::serve_bundle_manifest($dist_dir);
				break;
			case 'bundle_body':
				self::meter_artifact_body($node, $kind);
				self::serve_bundle_body($dist_dir);
				break;
		}
	}

	/**
	 * The signed release manifest for an artifact at a version, so a node whose
	 * own copy has become unusable can get a good one without a human on the box.
	 *
	 * This is the whole of the plane's part in manifest recovery, and it is
	 * deliberately small. It serves bytes that were signed by a key this plane
	 * does not hold; the node refuses them unless they verify against the key
	 * compiled into its own binary. A hostile plane here costs a node one wasted
	 * fetch — exactly the position the agent-binary path already puts it in.
	 *
	 * The node names an OWNER and a VERSION. It never names a path, and nothing
	 * it sends reaches the filesystem: ReleaseManifestSource resolves both
	 * against this plane's own layout, or answers that it has nothing.
	 *
	 * Not metered as a body. A manifest is a few hundred kilobytes at most and
	 * is fetched by a node that is, by definition, unable to do anything else —
	 * rate-limiting the one call that could un-wedge it would be the wrong
	 * bucket to put it in. It is still logged.
	 */
	private static function serve_release_manifest($owner, $version) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ReleaseManifestSource.php'));

		$owner   = trim((string)$owner);
		$version = trim((string)$version);
		if (!ReleaseManifestSource::valid_owner($owner) || !ReleaseManifestSource::valid_version($version)) {
			api_error('A release manifest request must name a known artifact and a version.',
				'ValidationError', 400);
		}

		RequestLogger::log('api_agent_artifact', 'release_manifest ' . ($owner !== '' ? $owner : 'core')
			. ' ' . $version, true);

		$pair = ReleaseManifestSource::read($owner, $version);
		if ($pair === null) {
			// Nothing to offer. An ordinary answer: the archive may have been
			// pruned by retention, or predate signed manifests. The node needs
			// to tell that apart from a transport failure, so it is a success
			// with nothing in it rather than a 404.
			api_success(['available' => false], '', 200);
		}

		api_success([
			'available' => true,
			'owner'     => $owner,
			'version'   => $version,
			'manifest'  => $pair['manifest'],
			'signature' => $pair['signature'],
		], '', 200);
	}

	/**
	 * One of the five deployment files an upgrade replaces first, out of the
	 * published core archive of a version, so a node that has put one wrong can
	 * get the signed bytes back (restore_release_file, specs/release_file_repair.md).
	 *
	 * The same position as serve_release_manifest(): bytes the publisher signed,
	 * checked by the node against the signed manifest it already holds before a
	 * byte is written, so a plane that sends anything else restores nothing. The
	 * node names one of five files and either the sha256 its signed manifest
	 * lists for it (found across every published core archive, the version a
	 * hint of where to look first: ReleaseManifestSource::read_file_by_hash) or,
	 * from an agent below 1.79.0, a version alone. By hash is what gets a node
	 * out whose VERSION and manifest disagree, as a rollback under the new
	 * release's manifest leaves it. Logged, not metered as a body: it is fetched
	 * by a node that cannot upgrade, about 150 KB at a time.
	 */
	private static function serve_release_file($version, $file, $sha256 = '') {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ReleaseManifestSource.php'));

		$version = trim((string)$version);
		$file    = trim((string)$file);
		$sha256  = trim((string)$sha256);
		if (!in_array($file, ReleaseManifestSource::SELF_UPDATE_FILES, true)
			|| ($sha256 === '' && !ReleaseManifestSource::valid_version($version))
			|| ($sha256 !== '' && !preg_match('/^[0-9a-f]{64}$/', $sha256))
			|| ($version !== '' && !ReleaseManifestSource::valid_version($version))) {
			api_error('A release file request must name one of the deployment files and the sha256 its manifest lists, or a version.',
				'ValidationError', 400);
		}

		RequestLogger::log('api_agent_artifact', 'release_file ' . $file . ' ' . ($sha256 !== '' ? 'sha256 ' . substr($sha256, 0, 12) . ' hint ' : '') . $version, true);

		if ($sha256 !== '') {
			$found = ReleaseManifestSource::read_file_by_hash($file, $sha256, $version);
			$body = $found['body'] ?? null;
			$version = (string)($found['version'] ?? $version);
		} else {
			$body = ReleaseManifestSource::read_file($version, $file);
		}
		if ($body === null) {
			api_success(['available' => false], '', 200);
		}
		api_success([
			'available' => true,
			'version'   => $version,
			'file'      => $file,
			'content'   => base64_encode($body),
		], '', 200);
	}

	/**
	 * A release's whole core archive, for a host that installs a site from it
	 * (site_install, specs/site_container_engine.md D9).
	 *
	 * The same position as the agent binary: bytes signed by a key this plane
	 * does not hold, which the host unpacks and verifies, both ways and
	 * against the public log where it holds the log's keys, before anything in
	 * them runs. The node names a version; ReleaseManifestSource resolves it
	 * against this plane's own layout. Metered as a body: tens of megabytes.
	 */
	private static function serve_release_archive($node, $version) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ReleaseManifestSource.php'));

		$version = trim((string)$version);
		if (!ReleaseManifestSource::valid_version($version)) {
			api_error('A release archive request must name a version.', 'ValidationError', 400);
		}
		$path = ReleaseManifestSource::core_archive($version);
		if ($path === null) {
			api_error('This plane has no published archive of release ' . $version . '.', 'ActionError', 404);
		}
		self::meter_artifact_body($node, 'release_archive');
		self::stream_artifact($path, basename($path));
	}

	/**
	 * Meter and record one body fetch.
	 *
	 * The manifest fetches are cheap and happen on a minutes clock; the bodies
	 * are megabytes and should happen about once per release. So the bucket is
	 * on the bodies, and counted per node (rql_key node:ID): a NAT'd fleet and a
	 * multi-tenant host's sites share an address.
	 *
	 * The row is written whether or not the fetch is allowed, which is what
	 * makes the bucket fill at all and what makes abnormal volume visible after
	 * the fact rather than only in the moment.
	 */
	private static function meter_artifact_body($node, $kind) {
		// Per node, like the channel: a multi-tenant host's sites share one
		// address, and a hundred of them fetching one release is a hundred bodies.
		RequestLogger::log('api_agent_artifact', $kind . ' node ' . (int)$node->key, true, ['key' => 'node:' . (int)$node->key]);

		$settings = Globalvars::get_instance();
		$limit  = (int)($settings->get_setting('api_agent_artifact_rate_limit_requests') ?: 240);
		$window = (int)($settings->get_setting('api_agent_artifact_rate_limit_window') ?: 3600);
		if (!RequestLogger::rate_limit_state('api_agent_artifact', $limit, $window, null, null, 'node:' . (int)$node->key)['allowed']) {
			api_error('Artifact fetches by this node are over their limit. The agent will retry.',
				'RateLimitError', 429);
		}
	}

	/**
	 * The agent's dist manifest, served as the publisher's own bytes.
	 *
	 * As a STRING rather than a decoded object, so what the agent hashes is
	 * exactly what was published. The agent will not retry a manifest that
	 * failed verification until it changes, and "changed" has to mean the
	 * publisher's bytes changed rather than a re-encoding of them did.
	 */
	private static function serve_agent_manifest($dist_dir) {
		$raw = @file_get_contents($dist_dir . '/manifest.json');
		if ($raw === false) {
			// This plane has published no agent. Not an error: it is what a
			// plane that has never run a publish looks like, and the agent
			// treats it the same way it treats an absent directory.
			api_success(['manifest' => ''], '', 200);
		}
		if (strlen($raw) > self::MAX_JOB_BODY) {
			api_error('This plane\'s agent manifest is larger than an agent will read.', 'ActionError', 500);
		}
		api_success(['manifest' => $raw], '', 200);
	}

	/**
	 * The release statement beside the agent manifest: the public log's record
	 * of what this release shipped, which a machine that holds the log's keys
	 * checks before it installs a binary. Served as the publisher's own bytes,
	 * for the reason the manifest is. This plane cannot make one: it is signed
	 * with a key the plane does not hold and must be in a log the plane does
	 * not run, so serving it vouches for nothing.
	 *
	 * Its own kind, not a field of the manifest's answer, because a statement
	 * grows with every key ever rotated and the manifest's answer is read
	 * under a job's 64 KiB cap. A plane with none answers with an empty one.
	 */
	private static function serve_agent_statement($dist_dir) {
		$raw = @file_get_contents($dist_dir . '/' . PackageSignature::STATEMENT_NAME);
		if ($raw === false) {
			api_success(['statement' => ''], '', 200);
		}
		if (strlen($raw) > self::MAX_STATEMENT_BYTES) {
			api_error('This plane\'s release statement is larger than an agent will read.', 'ActionError', 500);
		}
		api_success(['statement' => $raw], '', 200);
	}

	/**
	 * The binary for one architecture.
	 *
	 * The node named an architecture; THIS PLANE names the file, out of its own
	 * manifest. That ordering is the whole of the path safety here — a node
	 * that could name a file could name any file, and no amount of validating
	 * the name it sent would be as good as never accepting one.
	 */
	private static function serve_agent_binary($dist_dir, $platform) {
		if ($platform === '') {
			api_error('An agent binary request must name the architecture it is for.', 'ValidationError', 400);
		}
		$manifest = AgentDistPublisher::readManifest($dist_dir);
		if (!$manifest || empty($manifest['binaries'][$platform]['file'])) {
			api_error('This plane has no agent artifact for ' . htmlspecialchars($platform, ENT_QUOTES) . '.',
				'ActionError', 404);
		}
		$file = (string)$manifest['binaries'][$platform]['file'];
		// Our own data, checked anyway: a manifest is written by a publish, and
		// a publish is code. A file name that is not a plain file name here
		// would be a bug that this endpoint turned into an arbitrary read.
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $file)) {
			api_error('This plane\'s agent manifest names an unusable artifact file.', 'ActionError', 500);
		}
		self::stream_artifact($dist_dir . '/' . $file, $file);
	}

	/**
	 * What support bundle this plane has, if any. Small, so it travels in the
	 * ordinary envelope.
	 *
	 * The sha256 here is for SKIPPING A DOWNLOAD, and nothing else. It is not
	 * what makes the bundle trustworthy — the signature inside it is, verified
	 * against a key this plane does not hold. A plane that lies about this hash
	 * costs a machine one wasted transfer; a plane that tampers with the bundle
	 * gets a refusal.
	 */
	private static function serve_bundle_manifest($dist_dir) {
		$info = SupportBundlePublisher::info($dist_dir);
		if (!$info || empty($info['sha256'])
			|| !file_exists($dist_dir . '/' . SupportBundlePublisher::BUNDLE_NAME)) {
			api_success(['available' => false], '', 200);
		}
		api_success([
			'available' => true,
			'version'   => (string)($info['version'] ?? ''),
			'sha256'    => (string)$info['sha256'],
			'bytes'     => (int)($info['bytes'] ?? 0),
		], '', 200);
	}

	private static function serve_bundle_body($dist_dir) {
		$path = $dist_dir . '/' . SupportBundlePublisher::BUNDLE_NAME;
		if (!file_exists($path)) {
			api_error('This plane ships no support bundle.', 'ActionError', 404);
		}
		self::stream_artifact($path, SupportBundlePublisher::BUNDLE_NAME);
	}

	/**
	 * Send a file as bytes, in chunks, and stop.
	 *
	 * In CHUNKS because the alternative is holding a whole agent binary in this
	 * process's memory to hand it to one node — a plane serving a fleet through
	 * a rollout would be doing that several times over, for no reason. Output
	 * buffers are torn down first so the bytes actually leave rather than
	 * accumulating in one.
	 *
	 * This is the one response on the channel that is not a JSON envelope, and
	 * the agent reads it with a different reader for that reason. Errors still
	 * are envelopes, so a refusal reaches the agent in the shape it expects.
	 */
	private static function stream_artifact($path, $download_name) {
		$size = @filesize($path);
		$handle = @fopen($path, 'rb');
		if ($handle === false || $size === false) {
			api_error('That artifact could not be read on this plane.', 'ActionError', 500);
		}

		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		header('Content-Type: application/octet-stream');
		header('Content-Length: ' . $size);
		header('Content-Disposition: attachment; filename="' . $download_name . '"');
		header('X-Content-Type-Options: nosniff');
		header('Cache-Control: no-store');

		while (!feof($handle)) {
			$chunk = fread($handle, self::ARTIFACT_CHUNK_BYTES);
			if ($chunk === false) {
				break;
			}
			echo $chunk;
			flush();
		}
		fclose($handle);
		exit;
	}

	// ==================================================================
	// Leave
	// ==================================================================

	/**
	 * The node ending the pairing from its own side. Signed — only the key
	 * holder can say goodbye, or anyone could disconnect anyone — and the
	 * effect is exactly what the plane-side Disconnect does. Leaving is
	 * unilateral: an agent that cannot reach this endpoint deletes its
	 * identity anyway, and this plane just sees it go silent until someone
	 * disconnects the node here too.
	 */
	private static function handle_leave($body) {
		$node = self::authenticate_node('/api/v1/agent/leave', self::body_hash());

		$in = self::validate($body, [
			'node_id'  => ['type' => 'int', 'required' => true],
			'moved_to' => ['type' => 'string', 'max' => 255],
		]);
		if ((int)$in['node_id'] !== self::$stated_node) {
			api_error('The signed identity and the stated node do not match.', 'AuthenticationError', 401);
		}

		// An agent from 1.154.0 says where it is going, '' for a plain leave.
		// An older one says nothing, which is null here.
		self::recordLeave($node, isset($body['moved_to']) && is_string($body['moved_to']) ? $body['moved_to'] : null);
		api_success(['left' => true], '', 200);
	}

	/**
	 * The node's goodbye: the pairing is forgotten, and the node records that
	 * its agent left, and where to when this plane asked it to move.
	 */
	public static function recordLeave($node, ?string $said = null) {
		// Read before the pairing is forgotten: only a move asked for since
		// this pairing began counts.
		$moved_to = self::moveDestination($node);
		// The move job completes when the join is filed, and the agent stays
		// here while the other side decides: a goodbye that names nowhere, or
		// somewhere else, is not that move finishing. $said is null from an
		// agent too old to say, and from a caller who knows where it went.
		if ($said !== null && !self::sameAddress($moved_to, $said)) {
			$moved_to = '';
		}
		self::forgetAgent($node);
		$node->set('mgn_agent_left_time', gmdate('Y-m-d H:i:s'));
		$node->set('mgn_agent_left_to', $moved_to !== '' ? $moved_to : null);
		// Nothing here asked for it: plane:agent_left_unasked holds until a person says it was theirs.
		$node->set('mgn_agent_left_unasked', $moved_to === '');
		$node->save();
	}

	/** Are two management node addresses the same one, case and a trailing slash aside? Never true of ''. */
	public static function sameAddress(string $a, string $b): bool {
		$a = strtolower(rtrim(trim($a), '/'));
		return $a !== '' && $a === strtolower(rtrim(trim($b), '/'));
	}

	/**
	 * The management node this plane last asked the node's agent to move to
	 * (a completed move_to_plane job since the node was paired), or ''. A
	 * goodbye that follows one is that move finishing; a plain
	 * 'joinery-agent leave' has none.
	 */
	public static function moveDestination($node): string {
		$paired = trim((string)$node->get('mgn_agent_paired_time'));
		$jobs = new MultiManagementJob(array('node_id' => (int)$node->key, 'job_type' => 'move_to_plane', 'status' => 'completed'),
			array('mjb_management_job_id' => 'DESC'), 1);
		foreach ($jobs as $job) {
			if ($paired !== '' && strtotime((string)$job->get('mjb_create_time') . ' UTC') < strtotime($paired . ' UTC')) {
				return '';
			}
			$params = $job->get('mjb_parameters');
			if (is_string($params)) {
				$params = json_decode($params, true);
			}
			$to = trim((string)(is_array($params) ? ($params['management_node'] ?? '') : ''));
			return preg_match('#^https://#', $to) ? mb_substr($to, 0, 255) : '';
		}
		return '';
	}

	/**
	 * Is a job this node holds still wanted? Answered for the node's own jobs
	 * only. withdrawn is true when the job was cancelled or removed here (a site copy's
	 * Discard cancels the step it was waiting on); the node then stops waiting
	 * for its operator and clears the approval request from its own page.
	 *
	 * The answer can only end a job. Approval is the node operator's alone, and
	 * nothing here or in the job carries one.
	 */
	private static function handle_job_status($body) {
		$node = self::authenticate_node('/api/v1/agent/job_status', self::body_hash());
		$in = self::validate($body, [
			'node_id' => ['type' => 'int', 'required' => true],
			'job_id'  => ['type' => 'int', 'required' => true],
		]);
		if ((int)$in['node_id'] !== self::$stated_node) {
			api_error('The signed identity and the stated node do not match.', 'AuthenticationError', 401);
		}
		$answer = self::job_status_answer((int)$node->key, (int)$in['job_id']);
		if ($answer === null) {
			api_error('No such job.', 'ActionError', 404);
		}
		api_success($answer, '', 200);
	}

	/** job_status's answer for one of this node's jobs; null when the job is not this node's. */
	public static function job_status_answer(int $node_id, int $job_id): ?array {
		try {
			$job = new ManagementJob($job_id, TRUE);
		} catch (Exception $e) {
			return null;
		}
		if (!$job->key || (int)$job->get('mjb_mgn_managed_node_id') !== $node_id) {
			return null;
		}
		$withdrawn = (string)$job->get('mjb_status') === 'cancelled' || (bool)$job->get('mjb_delete_time');
		return array('job_id' => (int)$job->key, 'withdrawn' => $withdrawn);
	}

	/**
	 * [kem_public_key, signature] when the signature is the node's agent key's
	 * over 'joinery-agent-kem-v1' \n the key (the agent's AgentKEMMessage) and
	 * the key is a 1216-byte X-Wing key; null otherwise.
	 */
	public static function verified_kem_key($node, string $kem_b64, string $sig_b64) {
		$kem = base64_decode($kem_b64, true);
		$sig = base64_decode($sig_b64, true);
		$agent = base64_decode((string)$node->get('mgn_agent_public_key'), true);
		if ($kem === false || strlen($kem) !== XWing::PUBLIC_KEY_BYTES || $sig === false
				|| strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || $agent === false || strlen($agent) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
			return null;
		}
		$canonical = base64_encode($kem);
		if (!sodium_crypto_sign_verify_detached($sig, "joinery-agent-kem-v1\n" . $canonical, $agent)) {
			return null;
		}
		return array($canonical, base64_encode($sig));
	}

	/**
	 * Forget a node's agent: the pairing ends, and no job runs on the node
	 * until it pairs again. The one place both endings converge — the
	 * plane-side Disconnect action and the node-initiated leave do exactly
	 * this, so they cannot drift apart.
	 */
	public static function forgetAgent($node) {
		$node->set('mgn_agent_public_key', null);
		$node->set('mgn_agent_kem_public_key', null);
		$node->set('mgn_agent_kem_signature', null);
		$node->set('mgn_agent_paired_time', null);
		$node->save();
	}

	/** Load a job that is genuinely this node's, genuinely a primitive job, and genuinely running. */
	/**
	 * The job a node's result is for: its own, a primitive job, and either
	 * still running or failed as lost.
	 *
	 * A lost job is one this plane gave up on without hearing from the node
	 * (its agent came back idle, its budget ran out, an operator marked it
	 * failed). The node's account of what it did is the truth, so a result that
	 * arrives afterwards — from an agent's outbox after a restart, or after the
	 * plane itself was down — replaces 'lost'. mjb_result is cleared so the
	 * result is folded into the node again.
	 */
	private static function load_reportable_job($job_id, $node_id, &$was_lost = null) {
		$was_lost = false;
		try {
			$job = new ManagementJob($job_id, TRUE);
		} catch (Exception $e) {
			api_error('No such job.', 'ActionError', 404);
		}
		if ((int)$job->get('mjb_mgn_managed_node_id') !== $node_id || $job->get('mjb_delete_time')) {
			api_error('No such job.', 'ActionError', 404);
		}
		if (!$job->isPrimitiveJob()) {
			api_error('That job is not an agent primitive job.', 'ActionError', 409);
		}
		$status = (string)$job->get('mjb_status');
		if ($status === 'failed' && (string)$job->get('mjb_agent_outcome') === ManagementJob::OUTCOME_LOST) {
			$was_lost = true;
			$job->set('mjb_error_message', null);
			// Folded into the node again — unless a newer job of the same type
			// on this node has finished since this one started: its facts are
			// newer than these, and a late fold would put the older ones back
			// over them. mjb_result set keeps process_if_due from folding.
			$newer = self::newer_finished_job_of_type($job);
			$job->set('mjb_result', $newer ? json_encode(['superseded_by' => $newer]) : null);
			return $job;
		}
		if ($status !== 'running') {
			// A replayed result lands here: the job is already terminal, so
			// there is nothing to write and nothing to corrupt.
			api_error('That job is not currently claimed by this node.', 'ActionError', 409);
		}
		return $job;
	}


	/**
	 * The id of a job of the same type on the same node that finished after
	 * $job started, or 0. A result arriving late for a lost job must not fold
	 * its older facts over that one's.
	 */
	private static function newer_finished_job_of_type($job): int {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT mjb_management_job_id FROM mjb_management_jobs
			 WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ? AND mjb_management_job_id <> ?
			   AND mjb_status IN ('completed', 'failed') AND mjb_delete_time IS NULL
			   AND COALESCE(mjb_agent_outcome, '') <> 'lost'
			   AND mjb_completed_time > COALESCE(?, mjb_completed_time)
			 ORDER BY mjb_completed_time DESC LIMIT 1"
		);
		$q->execute([(int)$job->get('mjb_mgn_managed_node_id'), (string)$job->get('mjb_job_type'),
			(int)$job->key, $job->get('mjb_started_time') ?: $job->get('mjb_create_time')]);
		return (int)$q->fetchColumn();
	}

	/**
	 * The swap a take_node_id result asks for, or none; the node id the copy
	 * may now take, or 0.
	 *
	 * Never for a job this plane had already given up on: by then the copy
	 * has discarded its staged identity (the agent drops a take's result when
	 * its post fails), and a swap it will never take leaves both rows naming
	 * the wrong machine (reviewer2 F1).
	 */
	private static function settle_take($job, string $status, bool $was_lost): int {
		if ((string)$job->get('mjb_job_type') !== 'take_node_id' || $status !== 'completed') {
			return 0;
		}
		$job->load();
		if (!$was_lost) {
			return JobResultProcessor::complete_take_node_id($job);
		}
		$result = json_decode((string)$job->get('mjb_result'), true);
		$result = is_array($result) ? $result : [];
		$result['taken'] = false;
		$result['reason'] = 'The result arrived after the job was given up on; the copy discarded its '
			. 'staged identity by then, so nothing was swapped. Run the step again.';
		$job->set('mjb_result', json_encode($result));
		$job->save();
		return 0;
	}
}
