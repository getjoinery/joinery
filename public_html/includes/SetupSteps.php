<?php
/**
 * SetupSteps — the setup step registry (specs/setup_wizard.md).
 *
 * Core and plugins register steps here at load time; the /setup wizard is a
 * sequential presentation of this registry and the admin dashboard's setup
 * band (specs/admin_dashboard.md) reads the same one. Completion is never
 * stored: every status() is derived live from real state, with a
 * SetupDecision row as the tie-breaker for optional steps only.
 *
 * A step is an array:
 *   'title'       page heading
 *   'scope'       'site' | 'user' — site steps render only for permission 10
 *   'chapter'     optional — the part of setup the step belongs to (Updates,
 *                 Security, Connect, Backups): the wizard draws its progress
 *                 as chapters (chapters()). Left out, the step sits in
 *                 Connect; '' keeps a step out of every chapter (Welcome)
 *   'order'       position in the flow — an int, or callable(): int for a
 *                 step whose place depends on the site (read once per steps())
 *   'copy'        the two-sentence intro (shared with the dashboard card) —
 *                 a string, or callable(?User $viewer): string for a step
 *                 whose framing depends on live state (read via copyFor())
 *   'status'      callable(?User $viewer): 'green'|'amber'|'none'
 *   'dismiss_line' optional — the line the Finish later dialog lists while the
 *                 step is not done: a string, or callable(?User $viewer): string
 *                 (read via dismissLineFor()); default '{title} is not set up.'
 *   'render_file' include-path of the step's form partial (non-routable dir)
 *   'active'      optional callable(?User $viewer): bool — hidden when false
 *   'decision'    optional 'user'|'site' — the step accepts a "not now" answer,
 *                 which counts as green (the wizard measures decided, not
 *                 enabled). Real state always wins over the decision row.
 *   'can_decline' optional callable(?User $viewer): bool — asked server-side
 *                 before a decline is recorded; false refuses it. A step that
 *                 offers "not now" only to accounts that cannot comply
 *                 declares the rule here — hiding the button is not a gate.
 *   'real_status' optional callable(?User $viewer): string — the same question
 *                 as status() ignoring any decision, so the wizard can tell a
 *                 step that is truly done from one that was declined
 *   'render_when_done' optional bool — keep showing the partial once the
 *                 step is green, for a step that has optional extras a
 *                 finished user may still want (default: the done row alone)
 *   'report_from_request' optional bool — the status judges the request it is
 *                 shown on; SetupProgressReport keeps its last state when built
 *                 outside a web request
 *
 * Plugins register from their serve.php (loaded every request while active),
 * so registration must stay cheap: closures only, no queries at register time.
 *
 * @version 1.42 - 'chapter': each step names the part of setup it belongs to, and chapters() gives the wizard's
 *                 progress as chapters, in the order the viewer meets them
 * @version 1.41 - a plugin's steps are declared in plugin.json (contract setup_step); no bootstrap is loaded
 * @version 1.40 - the pages a plugin keeps the login interrupt off are declared in plugin.json (contract
 *                 setup_quiet_page): a path, or one of the plugin's own area pages
 * @version 1.39 - rememberDestination() keeps only a page the browser opens as a document (destinationFrom: its
 *   Sec-Fetch-Dest, or over plain http an Accept naming text/html): the favicon fetched beside the interrupted page
 *   sent Finish later to /favicon.ico
 * @version 1.38 - the beta_permissions step is titled Help from getjoinery, renders when done, and its page carries its own
 *   intro (empty copy); 'report_from_request' marks the Secure connection step for SetupProgressReport; the Welcome step
 *   asks its viewer's level, not the session's (specs/wizard_help_from_getjoinery.md)
 * @version 1.37 - the Email step's Finish later line says what is missing (being set up, no test sent, a mailbox
 *   that cannot receive yet), not 'not set up' on a site whose mail works
 * @version 1.36 - 'dismiss_line' may be a callable, read through dismissLineFor(), for a step whose unfinished
 *   state reads differently on different sites; get() loads plugin steps first, as steps() does
 * @version 1.35 - the Sign-in security step copy no longer offers an authenticator app: the wizard is passkey only
 * @version 1.34 - /admin/admin_management_node, where a management node sends the admin to connect this site, is left alone too
 * @version 1.33 - /services_connected, the return from the wizard's Connect button, is left alone by the login interrupt
 * @version 1.32 - the email links (/verify-email, /login?act_code=, /recovery-verify) are left alone by the login
 *                interrupt: a signed-in buyer who opened their confirmation link landed in the wizard, unconfirmed
 * @version 1.31 - Backups is done once the recovery key exists on a site its management node backs up (walkthrough 43, 52, 57)
 * @version 1.30
 * @changelog 1.30 - the Backups step treats a site as backed up by its management node only when that node keeps
 *   backups for it (ManagementNodeStatus::backs_up_this_site)
 * @version 1.29
 * @changelog 1.29 - the Email step on a hosted site whose included email is still being set up asks for no
 *   provider (HostedPlanNotice::includedMailPending; finding 46)
 * @version 1.28
 * @changelog 1.28 - the interrupt takes only a page view (GET or HEAD): a form being sent goes through, so a
 *   buyer's "Continue to payment" is never swallowed with nothing in the cart; a quiet path ending in /* names
 *   every page under it (specs/hosting_purchase_walkthrough_test.md, finding 20)
 * @version 1.27
 * @changelog 1.27 - interruptExempt() loads plugin bootstraps before reading quiet pages: on a real request
 *                  nothing had loaded them yet, so a purchase page was still interrupted
 * @version 1.26
 * @changelog 1.26 - the Secure connection step renders when done (render_when_done), for its IPv6 offer;
 *                  quietOn(): a plugin names pages the login interrupt leaves alone (a purchase under way);
 *                  the login interrupt remembers the page it took someone from (rememberDestination), and leaving
 *                  the wizard goes back there (takeDestination)
 * @version 1.25
 * @changelog 1.25 - the step-up page lives at /profile/verify-stepup
 * @version 1.24
 * @changelog 1.24 - shouldInterrupt() never interrupts an app session's web pages
 * @version 1.23
 * @changelog 1.23 - New core step: 'post_quantum' (site scope, order 84), present only while this server
 *   cannot seal with post-quantum keys (specs/post_quantum_sealing.md R4)
 * @version 1.22
 * @changelog 1.22 - Beta permissions step retitled Privacy settings, with the owner's copy
 * @version 1.21
 * @changelog 1.21 - unseenSteps(), recordSeen(), markPastOnboarding(): someone who left the wizard is brought back once
 *   for a step never shown to them (usr_setup_seen_steps); shouldInterrupt() asks it
 * @version 1.20
 * @changelog 1.20 - The Email step recommends SMTP2GO, as its provider list and the quick start do
 *   (specs/easy_signup_completion.md WP6).
 * @changelog 1.19 - The Backups step's intro offers getjoinery backup storage beside a bucket of the
 *   owner's own (specs/easy_signup_completion.md WP4).
 * @changelog 1.18 - 'order' may be a callable. Backups comes straight after
 *   the secure connection on a site a management node backs up, because none of its backups
 *   can run until the owner's recovery key exists; its copy says so instead
 *   of asking for a bucket, and names the key as the owner's own.
 * @changelog 1.17 - New core step: 'beta_permissions' (site scope, order 3) — what
 *   the owner lets a management node keep while Joinery is in beta: emergency
 *   root access when the install offered it, and log access
 *   (specs/implemented/beta_break_glass_root_access.md 4.2). Green once answered.
 * @changelog 1.16 - shouldInterrupt() also stops for usr_setup_reviewed_time —
 *   set when the owner leaves from the final checklist — while pillCounts()
 *   keeps the header pill up until every step is green.
 * @changelog 1.15 - 'render_when_done': the Sign-in security partial stays up once a
 *   passkey exists, so the optional authenticator app can still be added.
 * @changelog 1.14 - The Backups step treats the nightly backup and its verification as one item:
 *   BackupNightly switches both on, so the backup task being on is the whole answer.
 * @version 1.13
 * @changelog 1.13 - interruptExempt(): the login interrupt's exemption list in one place,
 *   now including /profile/security and /profile/verify-stepup so the encryption step's
 *   "add a passkey elsewhere" route is reachable while the wizard is pending.
 * @version 1.12
 * @changelog 1.12 - The Email step counts a connected account as receiving:
 *   green needs every enabled store mailbox either on a domain whose DNS
 *   verdict is ok or on a connected account whose feed is enabled, and the
 *   copy says which arrangement is in place. The header pill honors a
 *   dismissed wizard (specs/imap_source_domain_boundaries.md §6).
 * @version 1.11
 * @changelog 1.11 - Backups step copy says the key turns on nightly backups —
 *   activation is automatic, so the copy names the payoff rather than the key
 *   handling.
 * @version 1.10
 * @changelog 1.10 - The mail_send step is "Email", the whole of it: its copy
 *   says the chosen address is also a mailbox here (mailbox plugin present),
 *   and green additionally requires a receiving domain's DNS verdict once a
 *   store mailbox exists — the separate receiving step is gone.
 * @changelog 1.9 - mail_send's configured-but-unproven copy is empty: the
 *   step's panel leads with a stage-accurate intro of its own.
 * @changelog 1.8 - mail_send's configured-but-unproven intro covers the DNS
 *   stage as well as the test send.
 * @changelog 1.7 - mail_send's unconfigured intro recommends Mailgun and its
 *   free daily allowance instead of a neutral pick-a-provider line.
 * @changelog 1.6 - The https step speaks plainly: "Secure connection", no
 *   protocol names in the title or copy.
 * @changelog 1.5 - New core step: 'https' (site scope, order 5) — the secure
 *   connection gate, since passkeys and the personal encryption key only
 *   exist in secure contexts. Green when the request arrives over HTTPS;
 *   declinable for deliberately HTTP-only deployments.
 */

class SetupSteps {

	const STATUS_GREEN = 'green';
	const STATUS_AMBER = 'amber';
	const STATUS_NONE  = 'none';

	/** The chapter of a step that names none. */
	const DEFAULT_CHAPTER = 'Connect';

	/** Session keys: sticky all-clear for the login gate, and the pill cache. */
	const SESSION_CLEAR = 'setup_wizard_clear';
	const SESSION_PILL  = 'setup_wizard_pill';
	const SESSION_RESUME = 'setup_wizard_resume';

	/** @var array<string, true> paths the login interrupt leaves alone (quietOn) */
	private static $quiet_paths = array();
	/** Quiet path prefixes, each ending in a slash: named with a trailing /* (quietOn). */
	private static $quiet_prefixes = array();
	const PILL_TTL = 300;

	/** @var array<string,array> keyed by step key */
	private static $steps = [];

	/** @var User|null per-request viewer memo */
	private static $viewer_user = null;
	private static $viewer_loaded = false;

	/**
	 * Register a step in code: core's own (registerCoreDefaults) and a test's
	 * stand-in. Idempotent (last-wins by key); it holds its key over a
	 * declared step.
	 *
	 * A plugin declares its steps in its plugin.json:
	 *
	 *   "contracts": { "setup_step": [
	 *       { "key": "mail_import", "title": "Bring your old mail", "scope": "user", "order": 50,
	 *         "copy": "...", "render_file": "plugins/mailbox/includes/setup_steps/mail_import.php",
	 *         "home_url": "/profile/mailbox/import", "decision": "user",
	 *         "dismiss_line": "Your old mail is not imported (optional).",
	 *         "class": "MailImportSetupStep", "status": "status", "active": "active" } ] }
	 *
	 * status, active and dismiss_line_from name public static methods of the
	 * class, each taking the viewer (?User): status returns one of the
	 * STATUS_ values, active a bool, dismiss_line_from the line to show in
	 * place of dismiss_line. render_file is a file under the plugin's own
	 * includes/; a step naming any other file is logged and left out.
	 */
	public static function register(string $key, array $step): void {
		$step['key'] = $key;
		self::$steps[$key] = $step;
	}

	/** @var array{0:int,1:array}|null the declared steps by key, with the reader's generation they were read at */
	private static $declared_steps = null;

	/** The steps the active plugins declare, by key. Unreadable, none, and the answer is not kept. */
	private static function declaredSteps(): array {
		if (self::$declared_steps !== null && self::$declared_steps[0] === PluginContracts::generation()) {
			return self::$declared_steps[1];
		}
		try {
			$entries = PluginContracts::entries('setup_step');
		} catch (Throwable $e) {
			error_log('SetupSteps: declared steps could not be read: ' . $e->getMessage());
			return array();
		}
		$steps = array();
		foreach ($entries as $entry) {
			$plugin = $entry['_plugin'];
			$status = PluginContracts::callableOf($entry, 'status');
			$active = isset($entry['active']) ? PluginContracts::callableOf($entry, 'active') : null;
			$line = isset($entry['dismiss_line_from']) ? PluginContracts::callableOf($entry, 'dismiss_line_from') : null;
			$own_file = (bool)preg_match('#^plugins/' . preg_quote($plugin, '#') . '/includes/[A-Za-z0-9_/]+\.php$#', $entry['render_file']);
			if ($status === null || (isset($entry['active']) && $active === null) || (isset($entry['dismiss_line_from']) && $line === null)
				|| !$own_file || !in_array($entry['scope'], array('user', 'site'), true)
				|| (isset($entry['decision']) && !in_array($entry['decision'], array('user', 'site'), true))) {
				error_log("SetupSteps: step '{$entry['key']}' of plugin '{$plugin}' is left out: a method it names cannot be called, "
					. "its render_file is not under the plugin's includes/, or its scope or decision is not user or site.");
				continue;
			}
			$step = array('key' => $entry['key'], 'status' => $status);
			foreach (array('title', 'chapter', 'scope', 'order', 'copy', 'render_file', 'home_url', 'decision', 'render_when_done',
				'settings_source', 'settings_names', 'dismiss_line') as $field) {
				if (isset($entry[$field])) {
					$step[$field] = $entry[$field];
				}
			}
			if ($active !== null) {
				$step['active'] = $active;
			}
			if ($line !== null) {
				$step['dismiss_line'] = $line;
			}
			$steps[$entry['key']] = $step;
		}
		self::$declared_steps = array(PluginContracts::generation(), $steps);
		return $steps;
	}

	/** All steps, flow order: those registered in code, then the declared ones. */
	public static function steps(): array {
		$steps = array();
		foreach (self::$steps + self::declaredSteps() as $step) {
			if (isset($step['order']) && is_callable($step['order'])) {
				$step['order'] = (int)call_user_func($step['order']);
			}
			$steps[] = $step;
		}
		usort($steps, function ($a, $b) {
			return ($a['order'] ?? 0) <=> ($b['order'] ?? 0);
		});
		return $steps;
	}

	/**
	 * The wizard's progress as chapters, for the steps one viewer has
	 * (stepsForViewer()) and the step they are on. Chapters come in the order
	 * the viewer first meets them, so a site whose steps run in another order,
	 * and a viewer who has only some of the steps, each get a true bar; a
	 * chapter none of their steps is in is not listed.
	 *
	 * @param array  $steps       the viewer's steps, in order
	 * @param string $current_key the step being shown, or 'done'
	 * @return array [['name' => string, 'total' => int, 'reached' => int, 'current' => bool], ...]
	 *               reached: how many of the chapter's steps are the current one or come before it
	 */
	public static function chapters(array $steps, string $current_key): array {
		$at = ($current_key === 'done') ? count($steps) : -1;
		foreach ($steps as $i => $step) {
			if ($step['key'] === $current_key) {
				$at = $i;
				break;
			}
		}
		$chapters = array();
		foreach ($steps as $i => $step) {
			$name = (string)($step['chapter'] ?? self::DEFAULT_CHAPTER);
			if ($name === '') {
				continue;
			}
			if (!isset($chapters[$name])) {
				$chapters[$name] = array('name' => $name, 'total' => 0, 'reached' => 0, 'current' => false);
			}
			$chapters[$name]['total']++;
			if ($i <= $at) {
				$chapters[$name]['reached']++;
			}
			if ($i === $at) {
				$chapters[$name]['current'] = true;
			}
		}
		return array_values($chapters);
	}

	/**
	 * The steps in one viewer's scope: user-scope steps for everyone,
	 * site-scope steps for the owner (permission 10), active() gates applied.
	 */
	public static function stepsForViewer(int $permission, ?User $viewer): array {
		$out = array();
		foreach (self::steps() as $step) {
			if (($step['scope'] ?? 'site') === 'site' && !Access::allows(10, $permission)) {
				continue;
			}
			if (isset($step['active']) && !call_user_func($step['active'], $viewer)) {
				continue;
			}
			$out[] = $step;
		}
		return $out;
	}

	/** A single registered step, or null. */
	public static function get(string $key): ?array {
		return self::$steps[$key] ?? self::declaredSteps()[$key] ?? null;
	}

	/**
	 * Whether a step is green only because its question was answered "not now"
	 * — the underlying thing is still not set up. Steps that want this
	 * distinction declare 'real_status', a predicate that ignores decisions;
	 * the wizard renders their controls with a "you chose not to" note rather
	 * than the "already done" row, so declining stays reversible in place.
	 */
	public static function isDeclinedOnly(array $step, ?User $viewer): bool {
		if (empty($step['decision']) || empty($step['real_status'])) {
			return false;
		}
		try {
			$real = call_user_func($step['real_status'], $viewer);
		} catch (Throwable $e) {
			error_log('SetupSteps: real_status predicate for "' . ($step['key'] ?? '?') . '" threw: ' . $e->getMessage());
			return false;
		}
		if ($real === self::STATUS_GREEN) {
			return false;
		}
		$user_id = ($step['decision'] === 'user' && $viewer) ? (int)$viewer->key : NULL;
		return self::hasDecision((string)($step['key'] ?? ''), $user_id);
	}

	/** A step's intro copy, evaluated if it depends on live state. Throws read as ''. */
	public static function copyFor(array $step, ?User $viewer): string {
		$copy = $step['copy'] ?? '';
		if (!is_callable($copy)) {
			return (string)$copy;
		}
		try {
			return (string)call_user_func($copy, $viewer);
		} catch (Throwable $e) {
			error_log('SetupSteps: copy callable for "' . ($step['key'] ?? '?') . '" threw: ' . $e->getMessage());
			return '';
		}
	}

	/**
	 * The line the Finish later dialog lists for a step not yet done. A
	 * callable that throws falls back to the generic line, never a fatal.
	 */
	public static function dismissLineFor(array $step, ?User $viewer): string {
		$generic = ($step['title'] ?? 'This step') . ' is not set up.';
		$line = $step['dismiss_line'] ?? $generic;
		if (!is_callable($line)) {
			return (string)$line;
		}
		try {
			$text = (string)call_user_func($line, $viewer);
			return $text !== '' ? $text : $generic;
		} catch (Throwable $e) {
			error_log('SetupSteps: dismiss_line callable for "' . ($step['key'] ?? '?') . '" threw: ' . $e->getMessage());
			return $generic;
		}
	}

	/** A step's live status. A predicate that throws reads as 'none', never a fatal. */
	public static function statusFor(array $step, ?User $viewer): string {
		try {
			$status = call_user_func($step['status'], $viewer);
		} catch (Throwable $e) {
			error_log('SetupSteps: status predicate for "' . ($step['key'] ?? '?') . '" threw: ' . $e->getMessage());
			return self::STATUS_NONE;
		}
		return in_array($status, array(self::STATUS_GREEN, self::STATUS_AMBER), true) ? $status : self::STATUS_NONE;
	}

	/**
	 * Whether a decline may be recorded for this step right now. Without a
	 * 'can_decline' predicate, a decision-scoped step is always declinable.
	 * A predicate that throws refuses — the gate fails closed.
	 */
	public static function canDecline(array $step, ?User $viewer): bool {
		if (empty($step['decision'])) {
			return false;
		}
		if (!isset($step['can_decline'])) {
			return true;
		}
		try {
			return (bool)call_user_func($step['can_decline'], $viewer);
		} catch (Throwable $e) {
			error_log('SetupSteps: can_decline predicate for "' . ($step['key'] ?? '?') . '" threw: ' . $e->getMessage());
			return false;
		}
	}

	// ---- Decisions ("not now" answers for optional steps) ----

	/** Record that an optional step's question was answered. $user_id NULL = site scope. */
	public static function recordDecision(string $step_key, ?int $user_id): void {
		if (self::hasDecision($step_key, $user_id)) {
			return;
		}
		require_once(PathHelper::getIncludePath('data/setup_decisions_class.php'));
		$decision = new SetupDecision(NULL);
		$decision->set('sud_step_key', $step_key);
		$decision->set('sud_usr_user_id', $user_id);
		$decision->set('sud_decision', 'declined');
		$decision->save();
	}

	public static function hasDecision(string $step_key, ?int $user_id): bool {
		require_once(PathHelper::getIncludePath('data/setup_decisions_class.php'));
		$multi = new MultiSetupDecision(array('step_key' => $step_key, 'user_id' => $user_id));
		return $multi->count_all() > 0;
	}

	// ---- The login gate and the header pill ----

	/** The signed-in viewer's User row, loaded once per request. */
	public static function viewerUser(): ?User {
		if (self::$viewer_loaded) {
			return self::$viewer_user;
		}
		self::$viewer_loaded = true;
		$session = SessionControl::get_instance();
		$user_id = (int)$session->get_user_id();
		if ($user_id > 0) {
			require_once(PathHelper::getIncludePath('data/users_class.php'));
			try {
				self::$viewer_user = new User($user_id, TRUE);
			} catch (Throwable $e) {
				self::$viewer_user = null;
			}
		}
		return self::$viewer_user;
	}

	/**
	 * Whether the login redirect to /setup should fire for this request:
	 * the viewer has neither dismissed the wizard nor reviewed it to the end,
	 * and a step in their scope is not green. Once either mark or all-green
	 * is seen, an all-clear sticks in the session and this costs nothing
	 * further.
	 */
	/**
	 * Paths the login interrupt leaves alone. The wizard itself and logout;
	 * the API, which the wizard's own enrollment fetches use; the security
	 * page, because the wizard's encryption step sends a user whose passkey
	 * cannot derive a key there to add one that can (the 2FA gates exempt it
	 * for the same reason); and the step-up ceremony, which the security page
	 * and the wizard both run mid-flow and return from.
	 */
	/**
	 * A plugin names a page the login interrupt leaves alone: a purchase under
	 * way (the cart, the checkout, the hosting configure page). Someone who
	 * signed up to buy something pays first; the wizard waits for the next page
	 * that is not one of these. Declared in the plugin's plugin.json:
	 *
	 *   "contracts": { "setup_quiet_page": [
	 *       { "path": "/services/authorize" },
	 *       { "path": "/profile/server_manager/*" },
	 *       { "area": "cart", "page": "checkout" } ] }
	 *
	 * A path is exact; one ending in /* names every page under it (and not the
	 * page above it). "area" and "page" name a page one of the plugin's own
	 * areas lists, at the word the site gave the area. An entry gives a path,
	 * or an area and a page; any other is logged and left out.
	 *
	 * quietOn() names one in code (a test's stand-in).
	 */
	public static function quietOn(string $path): void {
		if (substr($path, -2) === '/*') {
			self::$quiet_prefixes[substr($path, 0, -1)] = true;
			return;
		}
		self::$quiet_paths[$path] = true;
	}

	/** @var array{0:int,1:array,2:array}|null the declared quiet pages, with the reader's generation they were read at */
	private static $declared_quiet = null;

	/**
	 * The quiet pages the active plugins declare: [exact paths, prefixes],
	 * each as path => true. Unreadable, none, and the answer is not kept.
	 */
	private static function declaredQuiet(): array {
		if (self::$declared_quiet !== null && self::$declared_quiet[0] === PluginContracts::generation()) {
			return array(self::$declared_quiet[1], self::$declared_quiet[2]);
		}
		$paths = array();
		$prefixes = array();
		try {
			$entries = PluginContracts::entries('setup_quiet_page');
		} catch (Throwable $e) {
			error_log('SetupSteps: declared quiet pages could not be read: ' . $e->getMessage());
			return array(array(), array());
		}
		foreach ($entries as $entry) {
			$has_path = isset($entry['path']);
			$has_page = isset($entry['area']) || isset($entry['page']);
			try {
				if ($has_path === $has_page || ($has_page && !isset($entry['area'], $entry['page']))) {
					throw new InvalidArgumentException('an entry gives a path, or an area and a page');
				}
				$path = $has_path ? $entry['path'] : PluginAreas::pagePath($entry['_plugin'], $entry['area'], $entry['page']);
			} catch (Throwable $e) {
				error_log("SetupSteps: a quiet page of plugin '{$entry['_plugin']}' is left out: " . $e->getMessage());
				continue;
			}
			if (substr($path, -2) === '/*') {
				$prefixes[substr($path, 0, -1)] = true;
			} else {
				$paths[$path] = true;
			}
		}
		self::$declared_quiet = array(PluginContracts::generation(), $paths, $prefixes);
		return array($paths, $prefixes);
	}

	public static function interruptExempt(string $path): bool {
		if ($path === '/setup' || $path === '/logout') {
			return true;
		}
		// A link from an email, opened while signed in: confirming the account's
		// address (/login?act_code= hands on to /verify-email) or its recovery
		// address. Sent to the wizard instead, the press never happens and the
		// address stays unconfirmed.
		if ($path === '/verify-email' || $path === '/login' || $path === '/recovery-verify') {
			return true;
		}
		// The way back from the wizard's own Connect button (email and backups
		// from the store): it carries the site's new credential, once. Sent to
		// the wizard instead, the link is made at the store and lost here.
		if ($path === '/services_connected') {
			return true;
		}
		// Where a management node sends this site's admin to connect the site
		// to it (Add a server I already run). Sent to the wizard instead, the
		// address they came with is lost and nothing is connected.
		if ($path === '/admin/admin_management_node') {
			return true;
		}
		list($declared_paths, $declared_prefixes) = self::declaredQuiet();
		if (isset(self::$quiet_paths[$path]) || isset($declared_paths[$path])) {
			return true;
		}
		foreach (self::$quiet_prefixes + $declared_prefixes as $prefix => $on) {
			if (strpos($path, $prefix) === 0) {
				return true;
			}
		}
		if ($path === '/setup' || $path === '/logout' || $path === '/profile/security' || $path === '/profile/verify-stepup') {
			return true;
		}
		return strpos($path, '/api/v1/') === 0;
	}

	/**
	 * Either way out of the wizard ends the login interrupt: "Finish later",
	 * or walking through to the final checklist and leaving from there. Only
	 * the first also hides the header pill (pillCounts).
	 */
	public static function leftWizard(User $viewer): bool {
		return (bool)$viewer->get('usr_setup_dismissed_time') || (bool)$viewer->get('usr_setup_reviewed_time');
	}

	/**
	 * The steps a person who left the wizard has never had in front of it:
	 * in their scope now, not done, and not among the steps recorded when they
	 * last left. A step added by a release, a step whose feature was switched
	 * on, or a site step for someone since promoted. Leaving again records
	 * them, so each is shown once. An account with no record (one that left
	 * before the record existed) has seen nothing.
	 *
	 * The record holds step keys: renaming a step's key makes it new again.
	 */
	public static function unseenSteps(User $viewer, int $permission): array {
		$seen = $viewer->get('usr_setup_seen_steps');
		if (is_string($seen)) { $seen = json_decode($seen, true); }
		$seen = is_array($seen) ? $seen : array();
		$out = array();
		foreach (self::stepsForViewer($permission, $viewer) as $step) {
			if (!in_array($step['key'], $seen, true) && self::statusFor($step, $viewer) !== self::STATUS_GREEN) {
				$out[] = $step;
			}
		}
		return $out;
	}

	/**
	 * Record that $viewer has had every step in their scope in front of them
	 * (they are leaving the wizard). Kept with what was recorded before, so a
	 * step out of scope today (a site step after a demotion) stays seen.
	 * Saves nothing: the caller saves the row it is already writing.
	 */
	public static function recordSeen(User $viewer, int $permission): void {
		$seen = $viewer->get('usr_setup_seen_steps');
		if (is_string($seen)) { $seen = json_decode($seen, true); }
		$seen = is_array($seen) ? $seen : array();
		foreach (self::stepsForViewer($permission, $viewer) as $step) {
			$seen[] = $step['key'];
		}
		$viewer->set('usr_setup_seen_steps', json_encode(array_values(array_unique($seen))));
	}

	/**
	 * An account that is past onboarding and has seen every step there is: a
	 * test fixture or a probe's throwaway viewer. Saves nothing.
	 */
	public static function markPastOnboarding(User $user): void {
		$user->set('usr_setup_dismissed_time', gmdate('Y-m-d H:i:s'));
		$user->set('usr_setup_seen_steps', json_encode(array_map(function ($s) { return $s['key']; }, self::steps())));
	}

	/** Whether this request is a page being opened (GET or HEAD), not a form being sent. */
	public static function isPageView(?string $method = null): bool {
		$method = strtoupper((string)($method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET')));
		return $method === 'GET' || $method === 'HEAD';
	}

	public static function shouldInterrupt(): bool {
		if (PHP_SAPI === 'cli') {
			return false;
		}
		// Only a page view is taken to the wizard. A form being sent goes
		// through: redirecting it would throw away what the person just did
		// (a site put in the cart, a setting saved), and the wizard still
		// meets them on the next page they open.
		if (!self::isPageView()) {
			return false;
		}
		if (!empty($_SESSION[self::SESSION_CLEAR])) {
			return false;
		}
		$session = SessionControl::get_instance();
		if (!$session->is_logged_in()) {
			return false;
		}
		// The apps' web pages show the page asked for: the wizard is the
		// website's (docs/mobile_apps.md, App display mode).
		if ($session->is_app_session()) {
			return false;
		}
		$viewer = self::viewerUser();
		if (!$viewer || !$viewer->key) {
			return false;
		}
		if (self::leftWizard($viewer)) {
			// Left it: back only for a step never shown to them.
			if (self::unseenSteps($viewer, (int)$session->get_permission())) {
				return true;
			}
			$_SESSION[self::SESSION_CLEAR] = 1;
			return false;
		}
		foreach (self::stepsForViewer((int)$session->get_permission(), $viewer) as $step) {
			if (self::statusFor($step, $viewer) !== self::STATUS_GREEN) {
				return true;
			}
		}
		$_SESSION[self::SESSION_CLEAR] = 1;
		return false;
	}

	/**
	 * "Finish setup — n of m" counts for the header pill, or null when there
	 * is nothing left to show — every step green, or the wizard dismissed.
	 * Cached in the session for PILL_TTL seconds so the header never runs the
	 * predicates on every page view.
	 */
	public static function pillCounts(): ?array {
		if (PHP_SAPI === 'cli') {
			return null;
		}
		$session = SessionControl::get_instance();
		if (!$session->is_logged_in()) {
			return null;
		}
		$cached = $_SESSION[self::SESSION_PILL] ?? null;
		if (is_array($cached) && (time() - (int)($cached['time'] ?? 0)) < self::PILL_TTL) {
			return $cached['complete'] ? null : array('done' => $cached['done'], 'total' => $cached['total']);
		}
		$viewer = self::viewerUser();
		if (!$viewer || !$viewer->key) {
			return null;
		}
		// A dismissed wizard is a decision: nothing is counted against the
		// header from then on, exactly as the login interrupt already honors.
		if ($viewer->get('usr_setup_dismissed_time')) {
			$_SESSION[self::SESSION_PILL] = array('time' => time(), 'done' => 0, 'total' => 0, 'complete' => true);
			return null;
		}
		$total = 0;
		$done = 0;
		foreach (self::stepsForViewer((int)$session->get_permission(), $viewer) as $step) {
			$total++;
			if (self::statusFor($step, $viewer) === self::STATUS_GREEN) {
				$done++;
			}
		}
		$complete = ($total === 0 || $done === $total);
		$_SESSION[self::SESSION_PILL] = array('time' => time(), 'done' => $done, 'total' => $total, 'complete' => $complete);
		return $complete ? null : array('done' => $done, 'total' => $total);
	}

	/** Drop the session caches after a step-affecting write (wizard POSTs call this). */
	/**
	 * The login interrupt is about to send this request to /setup: remember the
	 * page that was asked for, so leaving the wizard goes back to it. A buyer
	 * who signed up on the way to the hosting configure page lands there, not
	 * on the profile page with the purchase lost. Only a page view (a GET) is
	 * remembered, and only a local path.
	 */
	public static function rememberDestination(): void {
		if (PHP_SAPI === 'cli') {
			return;
		}
		$uri = self::destinationFrom((string)($_SERVER['REQUEST_METHOD'] ?? ''), (string)($_SERVER['REQUEST_URI'] ?? ''),
			(string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''), (string)($_SERVER['HTTP_ACCEPT'] ?? ''));
		if ($uri !== null) {
			$_SESSION[self::SESSION_RESUME] = $uri;
		}
	}

	/**
	 * The page worth going back to, or null: a GET for a local path other than
	 * /setup that the browser is opening as a page. Anything else - the favicon
	 * it asks for beside the page, an image, a script - is not a page, and
	 * remembering it sent Finish later to /favicon.ico. Over https a browser
	 * names what it fetches (Sec-Fetch-Dest: document for a page). Over plain
	 * http (a site whose certificate is still to come) it does not, and what it
	 * accepts tells instead: a page asks for text/html, the favicon for images.
	 * A client that says neither is taken at its word that it wants the page.
	 */
	public static function destinationFrom(string $method, string $uri, string $fetch_dest, string $accept = ''): ?string {
		if (strtoupper($method) !== 'GET') {
			return null;
		}
		$fetch_dest = strtolower(trim($fetch_dest));
		if ($fetch_dest !== '' && $fetch_dest !== 'document') {
			return null;
		}
		$accept = strtolower(trim($accept));
		if ($fetch_dest === '' && $accept !== '' && strpos($accept, 'text/html') === false) {
			return null;
		}
		if (!SessionControl::is_safe_return($uri) || parse_url($uri, PHP_URL_PATH) === '/setup') {
			return null;
		}
		return $uri;
	}

	/** Where leaving the wizard goes: the remembered page, once, else $fallback. */
	public static function takeDestination(string $fallback): string {
		$to = (string)($_SESSION[self::SESSION_RESUME] ?? '');
		unset($_SESSION[self::SESSION_RESUME]);
		return SessionControl::is_safe_return($to) ? $to : $fallback;
	}

	public static function invalidateSessionCache(): void {
		unset($_SESSION[self::SESSION_CLEAR]);
		unset($_SESSION[self::SESSION_PILL]);
	}

	/** Forget the per-request viewer so the next call reloads it (tests only). */
	public static function resetViewer(): void {
		self::$viewer_user = null;
		self::$viewer_loaded = false;
	}

	/** Clear the registry (tests only). */
	public static function resetCache(): void {
		self::$steps = [];
		self::$viewer_user = null;
		self::$viewer_loaded = false;
	}

	/**
	 * Every enabled store mailbox with whether it can receive, and why. A
	 * hosted domain receives once its DNS verdict is ok; a connected account
	 * (IMAP-source domain) receives while its feed is enabled — the account is
	 * the arrangement, there is no DNS to wait for. The Email step's status,
	 * copy and checklist all read this one list. Empty without the mailbox
	 * plugin.
	 *
	 * @return array<int, array{address: string, ok: bool, connected: bool, note: string}>
	 */
	public static function receivingMailboxes(): array {
		if (!class_exists('InboundEmailAlias')) {
			return array();
		}
		$out = array();
		$domains = array();
		$feeds = array();
		$aliases = new MultiInboundEmailAlias(array(
			'delivery_mode' => InboundEmailAlias::MODE_STORE,
			'enabled' => true,
			'deleted' => false,
		), array('iea_alias' => 'ASC'));
		foreach ($aliases as $alias) {
			$domain_id = (int)$alias->get('iea_ied_inbound_email_domain_id');
			if (!isset($domains[$domain_id])) {
				$domains[$domain_id] = new InboundEmailDomain($domain_id, TRUE);
			}
			$domain = $domains[$domain_id];
			if (!$domain->key || $domain->get('ied_delete_time') || !$domain->get('ied_is_enabled')) {
				continue;
			}
			$address = $alias->get('iea_alias') . '@' . $domain->get('ied_domain');
			if ($domain->is_imap_source()) {
				$alias_id = (int)$alias->key;
				if (!isset($feeds[$alias_id])) {
					$bound = new MultiInboundImapAccount(array('alias_id' => $alias_id, 'deleted' => false));
					$feeds[$alias_id] = false;
					foreach ($bound as $feed) {
						if ($feed->get('iia_is_enabled')) {
							$feeds[$alias_id] = true;
							break;
						}
					}
				}
				$out[] = array('address' => $address, 'ok' => $feeds[$alias_id], 'connected' => true,
					'note' => $feeds[$alias_id] ? 'connected account' : 'connection paused');
				continue;
			}
			$ok = ((string)$domain->get('ied_setup_status') === 'ok');
			$out[] = array('address' => $address, 'ok' => $ok, 'connected' => false,
				'note' => $ok ? 'receiving mail at this site' : 'waiting for DNS');
		}
		return $out;
	}

	/** Addresses of enabled store mailboxes on a connected account whose feed is on. */
	public static function connectedAccountAddresses(): array {
		$out = array();
		foreach (self::receivingMailboxes() as $row) {
			if ($row['connected'] && $row['ok']) {
				$out[] = $row['address'];
			}
		}
		return $out;
	}

	/** Register the core steps. Runs once when this file loads. */
	public static function registerCoreDefaults(): void {

		self::register('welcome', array(
			'title' => 'Welcome',
			'chapter' => '',
			'scope' => 'user',
			'order' => 0,
			'copy'  => "Let's get your Joinery set up. We'll secure your account, connect email and your calendar, and make sure everything is backed up — you can leave at any point and finish later.",
			'render_file' => 'includes/setup_steps/welcome.php',
			'home_url' => '/profile/account',
			'dismiss_line' => 'Your name and timezone are not confirmed.',
			'status' => function (?User $viewer): string {
				if (!$viewer) {
					return SetupSteps::STATUS_NONE;
				}
				$ok = trim((string)$viewer->get('usr_first_name')) !== ''
					&& trim((string)$viewer->get('usr_timezone')) !== '';
				// The viewer's own level, not the session's: the setup progress
				// report reads this step for the owner from a scheduled task.
				if (Access::allows(10, (int)$viewer->get('usr_permission'))) {
					$ok = $ok && trim((string)Globalvars::get_instance()->get_setting('site_name')) !== '';
				}
				return $ok ? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
			},
		));

		// Help from getjoinery: connecting the site to getjoinery for
		// management, with log access under it, then what the owner lets a
		// management node keep while Joinery is in beta. The step is itself the
		// question, so it declares no decision (that would add a "Not now");
		// answering it is what makes it green. Until then the emergency root
		// password the install kept stays kept, so ticking its box has
		// something to keep.
		self::register('beta_permissions', array(
			'title' => 'Help from getjoinery',
			'chapter' => 'Updates',
			'scope' => 'site',
			'order' => 3,
			'copy'  => '',
			'render_file' => 'includes/setup_steps/beta_permissions.php',
			'home_url' => '/admin/admin_management_node',
			'dismiss_line' => 'Help from getjoinery is not answered.',
			// Stays up once answered: its Connect block follows the site's
			// connection, which can change after the step is green.
			'render_when_done' => true,
			'status' => function (?User $viewer): string {
				return SetupSteps::hasDecision('beta_permissions', NULL)
					? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
			},
		));

		// The site's canonical hostname, cheap enough for register-time
		// closures: webDir when configured, else the request host.
		$https_domain = function (): string {
			$web = trim((string)Globalvars::get_instance()->get_setting('webDir'));
			$host = $web !== ''
				? preg_replace('#^https?://#', '', rtrim($web, '/'))
				: (string)($_SERVER['HTTP_HOST'] ?? '');
			$host = preg_replace('/:\d+$/', '', (string)$host);
			return strtolower(trim($host));
		};
		// Green means "this very request arrived encrypted" — the one check
		// that is true on every topology (direct TLS and terminated-in-front
		// alike) and costs nothing. The expensive diagnosis (DNS, probe) runs
		// only when the step's panel renders (setup_logic → setup_https_diagnose).
		$https_secure = function (?User $viewer): string {
			return LibraryFunctions::isSecure() ? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
		};

		self::register('https', array(
			'title' => 'Secure connection',
			'chapter' => 'Security',
			'scope' => 'site',
			'order' => 5,
			// Green means this request arrived encrypted: the setup progress
			// report keeps its last state when it has no request to judge.
			'report_from_request' => true,
			'copy'  => function (?User $viewer): string {
				if (LibraryFunctions::isSecure()) {
					return 'Your connection to this site is secure — the padlock is on in your browser, and everything you type here is protected.';
				}
				return "Your connection to this site isn't secure yet: anything typed here — passwords included — could be read along the way, and browsers keep some sign-in features switched off until this is fixed. It's usually automatic once your web address points at this server.";
			},
			'render_file' => 'includes/setup_steps/https.php',
			// Done, the step still renders: it offers the IPv6 record a
			// connected site may lack.
			'render_when_done' => true,
			'dismiss_line' => "The site's connection is not secure.",
			'decision' => 'site',
			// A host that can never hold a certificate has nothing to set up here.
			'active' => function (?User $viewer) use ($https_domain): bool {
				$domain = $https_domain();
				return $domain !== '' && $domain !== 'localhost' && !filter_var($domain, FILTER_VALIDATE_IP);
			},
			'real_status' => $https_secure,
			'status' => function (?User $viewer) use ($https_secure): string {
				if (call_user_func($https_secure, $viewer) === SetupSteps::STATUS_GREEN) {
					return SetupSteps::STATUS_GREEN;
				}
				return SetupSteps::hasDecision('https', NULL)
					? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
			},
		));

		// A fault that appears long after setup finished, not an onboarding step:
		// it is absent until a secret goes dead, then amber until it is dealt
		// with. No decision — you cannot say "not now" to a broken credential.
		// Reads the reconciler's cached verdict, never a live decrypt walk.
		$sealed_attention = function (): array {
			require_once(PathHelper::getIncludePath('includes/SecretReconciler.php'));
			$v = SecretReconciler::attention_verdict();
			return $v;
		};
		self::register('sealed_secrets', array(
			'title' => 'Stored secrets',
			'chapter' => 'Security',
			'scope' => 'site',
			'order' => 85,
			'copy'  => function (?User $viewer): string {
				return 'A stored secret here — a credential, token, or signing key — cannot be read with this '
					. "site's key. This usually means the database was copied from another environment, or the "
					. 'key was rotated. Re-enter the affected credential, or acknowledge a re-mint, to clear it.';
			},
			'render_file' => 'includes/setup_steps/sealed_secrets.php',
			'home_url' => '/admin/admin_sealed_secrets',
			'dismiss_line' => 'A stored secret cannot be read here.',
			// Present ONLY when something needs a human: off until there is
			// something to see, on a convention operators already know.
			'active' => function (?User $viewer) use ($sealed_attention): bool {
				$v = call_user_func($sealed_attention);
				return ($v['operator'] + $v['needs_ack']) > 0;
			},
			'status' => function (?User $viewer) use ($sealed_attention): string {
				$v = call_user_func($sealed_attention);
				return ($v['operator'] + $v['needs_ack']) > 0
					? SetupSteps::STATUS_AMBER : SetupSteps::STATUS_NONE;
			},
		));

		// Like Stored secrets: a fault, not an onboarding step. Absent on every
		// server that meets the floor (Ubuntu 26.04, ffi.enable = On for
		// PHP-FPM); amber on one that does not, because it cannot reach the
		// ML-KEM post-quantum key protection needs (specs/post_quantum_sealing.md R4).
		self::register('post_quantum', array(
			'title' => 'Post-quantum sealing',
			'chapter' => 'Security',
			'scope' => 'site',
			'order' => 84,
			'copy'  => function (?User $viewer): string {
				return 'This server is not ready for post-quantum key protection, which keeps the keys to '
					. 'private mail, files, passwords and backups safe from future quantum computers. It needs '
					. 'Ubuntu 26.04 or later with PHP allowed to reach OpenSSL; the server\'s maintenance task sets the second.';
			},
			'render_file' => 'includes/setup_steps/post_quantum.php',
			'dismiss_line' => 'This server is not ready for post-quantum key protection.',
			'active' => function (?User $viewer): bool {
				return !SealedBox::pqReady();
			},
			'status' => function (?User $viewer): string {
				return SealedBox::pqReady() ? SetupSteps::STATUS_NONE : SetupSteps::STATUS_AMBER;
			},
		));

		self::register('signin_security', array(
			'title' => 'Sign-in security',
			'chapter' => 'Security',
			'scope' => 'user',
			'order' => 10,
			'copy'  => 'A passkey lets you sign in with your fingerprint or security key, and protects your account even if your password leaks. Add one now.',
			'render_file' => 'includes/setup_steps/signin_security.php',
			'render_when_done' => true,
			'home_url' => '/profile/security',
			'dismiss_line' => 'Your account has no second factor.',
			'status' => function (?User $viewer): string {
				if (!$viewer) {
					return SetupSteps::STATUS_NONE;
				}
				return SessionControl::get_instance()->user_has_second_factor($viewer)
					? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
			},
		));

		// Shared by this step's two predicates: 'real_status' is the vault
		// itself, 'status' additionally accepts an answered "not now".
		$vault_present = function (?User $viewer): string {
			if (!$viewer) {
				return SetupSteps::STATUS_NONE;
			}
			require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
			$vaults = new MultiUserEncryptionVault(array(
				'user_id' => (int)$viewer->key,
				'scope' => UserEncryptionVault::SCOPE_USER,
			));
			return $vaults->count_all() > 0 ? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
		};

		self::register('encryption_key', array(
			'title' => 'Your personal encryption key',
			'chapter' => 'Security',
			'scope' => 'user',
			'order' => 20,
			'copy'  => "Every account gets one: a key held only by you, which locks anything you choose to keep private (it is not the site's backup key). Creating it now changes nothing about how you use the site — it simply sits there until you want one of the things below.",
			'render_file' => 'includes/setup_steps/encryption_key.php',
			'home_url' => '/profile/security',
			'dismiss_line' => 'You have no personal encryption key — private mail, files, passwords and encrypted chats are unavailable.',
			'decision' => 'user',
			// Mandatory for any account that can comply: declinable only with
			// no password to build on, or when every credential is provably
			// incapable of deriving a key — the same questions the ceremony asks.
			'can_decline' => function (?User $viewer): bool {
				if (!$viewer || !$viewer->key) {
					return false;
				}
				if (!$viewer->get('usr_password')) {
					return true;
				}
				require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
				return Passkey::userNeedsPassphraseFallback((int)$viewer->key);
			},
			'active' => function (?User $viewer): bool {
				return (string)Globalvars::get_instance()->get_setting('passkeys_enabled') === '1';
			},
			'real_status' => $vault_present,
			// Real state wins: creating the key later makes the decision row
			// irrelevant, exactly as it does for the other optional steps.
			'status' => function (?User $viewer) use ($vault_present): string {
				if (!$viewer) {
					return SetupSteps::STATUS_NONE;
				}
				if (call_user_func($vault_present, $viewer) === SetupSteps::STATUS_GREEN) {
					return SetupSteps::STATUS_GREEN;
				}
				return SetupSteps::hasDecision('encryption_key', (int)$viewer->key)
					? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
			},
		));

		self::register('mail_send', array(
			'title' => 'Email',
			'chapter' => 'Connect',
			'scope' => 'site',
			'order' => 30,
			// One step for the whole of email — the address the owner picks is
			// the sending identity AND (with the mailbox plugin) their mailbox
			// here. Two different situations wear the intro: a site with no
			// working provider needs to pick one, a site that already sends
			// only owes the delivery proof — it must not ask for keys it has.
			'copy'  => function (?User $viewer): string {
				require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
				// A hosted site's email comes with the hosting: while it is
				// still being set up the panel says so, and asks for nothing.
				if (HostedPlanNotice::includedMailPending()) {
					return '';
				}
				if (EmailSender::transactionalSendBlocker() !== null || EmailSender::detectServiceType() === 'none') {
					$line = "Your site needs a way to send mail. We recommend SMTP2GO, because the free plan sends 1,000 messages a month.";
					if (class_exists('InboundEmailAlias')) {
						$line .= " The address you choose also becomes a mailbox here — mail sent to it arrives at this site.";
					}
					return $line;
				}
				if ((string)Globalvars::get_instance()->get_setting('email_test_send_last_success') === '') {
					// The panel leads with its own stage-specific intro (DNS
					// records vs test send), so a generic line here would just
					// sit above the accurate one.
					return '';
				}
				$line = "Your site sends mail — receipts, reminders and sign-in codes all have a way out, and a test delivery has been confirmed.";
				$connected = SetupSteps::connectedAccountAddresses();
				if ($connected) {
					$line .= ' ' . implode(', ', $connected) . (count($connected) === 1 ? ' is' : ' are')
						. ' connected, so mail arrives here from that account — no DNS to wait for.';
				}
				return $line;
			},
			'render_file' => 'includes/setup_steps/mail_send.php',
			'home_url' => '/admin/admin_settings_email',
			// What is actually missing, in the order status() decides it: a site
			// whose mail works was told it had none.
			'dismiss_line' => function (?User $viewer): string {
				require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
				if (HostedPlanNotice::includedMailPending()) {
					return 'Email is included with your hosting and is still being set up.';
				}
				if (EmailSender::transactionalSendBlocker() !== null) {
					return 'Email is not set up for this site yet.';
				}
				if ((string)Globalvars::get_instance()->get_setting('email_test_send_last_success') === '') {
					return 'Email is set up; no test message has been sent yet.';
				}
				if (class_exists('InboundEmailAlias')) {
					foreach (SetupSteps::receivingMailboxes() as $row) {
						if (!$row['ok']) {
							return 'Email sends, but mail to ' . $row['address'] . ' cannot arrive yet (' . $row['note'] . ').';
						}
					}
				}
				return 'Email is not set up for this site yet.';
			},
			'status' => function (?User $viewer): string {
				require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
				if (EmailSender::transactionalSendBlocker() !== null) {
					return SetupSteps::STATUS_NONE;
				}
				$last = (string)Globalvars::get_instance()->get_setting('email_test_send_last_success');
				if ($last === '') {
					return SetupSteps::STATUS_AMBER;
				}
				// Receiving rides the same step: once mailboxes exist, green
				// additionally means every one of them can receive — a hosted
				// domain by its DNS verdict, a connected account by its feed
				// being enabled (a syncing account IS the receiving
				// arrangement; there is no MX to wait for). Until then the step
				// stays amber, exactly as arriving mail does. Without the
				// mailbox plugin there is nothing to wait on.
				if (class_exists('InboundEmailAlias')) {
					foreach (SetupSteps::receivingMailboxes() as $row) {
						if (!$row['ok']) {
							return SetupSteps::STATUS_AMBER;
						}
					}
				}
				return SetupSteps::STATUS_GREEN;
			},
		));

		self::register('calendar', array(
			'title' => 'Calendar',
			'chapter' => 'Connect',
			'scope' => 'user',
			'order' => 60,
			'copy'  => 'Your calendar is ready now. If you have an existing one, export it as an .ics file and drop it here; we can also email you reminders and a daily or weekly summary.',
			'render_file' => 'includes/setup_steps/calendar.php',
			'home_url' => '/profile/calendar_settings',
			'dismiss_line' => 'Calendar reminders are not decided.',
			'status' => function (?User $viewer): string {
				if (!$viewer) {
					return SetupSteps::STATUS_NONE;
				}
				require_once(PathHelper::getIncludePath('data/calendar_preferences_class.php'));
				$prefs = new MultiCalendarPreference(array('user_id' => (int)$viewer->key));
				if ($prefs->count_all() > 0) {
					return SetupSteps::STATUS_GREEN;
				}
				require_once(PathHelper::getIncludePath('data/entries_class.php'));
				$entries = new MultiCalendarEntry(array('subject_type' => 'user', 'subject_id' => (int)$viewer->key));
				return $entries->count_all() > 0 ? SetupSteps::STATUS_GREEN : SetupSteps::STATUS_NONE;
			},
		));

		self::register('backups', array(
			'title' => 'Backups',
			'chapter' => 'Backups',
			'scope' => 'site',
			// A site its management node backs up takes no backup at all until
			// the owner's recovery key exists (BackupRunner::plan_manager), so
			// there the key comes early rather than near the end: right after the
			// secure connection (5), which the in-browser key generation needs.
			'order' => function (): int {
				return ManagementNodeStatus::backs_up_this_site() ? 6 : 80;
			},
			// A site backed up by its management node owes nothing here — the
			// proof is the manager-profile history rows every fleet run writes
			// locally, so the intro must not ask for a bucket it already has.
			'copy'  => function (?User $viewer): string {
				require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
				if (BackupHistory::manager_coverage() !== null) {
					return 'This site is already backed up: the management node that manages this server takes regular archives, sealed to the recovery key you hold. Nothing here needs your attention unless you also want backups this site runs itself.';
				}
				if (ManagementNodeStatus::backs_up_this_site()) {
					return 'The management node that manages this server stores this site\'s backups, and none can run until you create the recovery key that encrypts them. Only you hold it: not even the management node can open them without it.';
				}
				return 'Everything here should survive this server dying. Store backups with getjoinery, or in a storage bucket of your own, and create the recovery key that encrypts them to turn on nightly backups.';
			},
			'render_file' => 'includes/setup_steps/backups.php',
			'home_url' => '/admin/admin_backups',
			'dismiss_line' => 'No backups are running.',
			'status' => function (?User $viewer): string {
				$target_ok = (int)Globalvars::get_instance()->get_setting('backup_target_id') > 0;
				require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
				$key_ok = BackupRecoveryKey::is_ready();
				require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));
				// Backup and its verification are one item: BackupNightly switches
				// them on together, so the nightly backup being on is the answer.
				$tasks = new MultiScheduledTask(array('task_class' => 'BackupRun', 'active' => true, 'deleted' => false));
				$task_ok = $tasks->count_all() > 0;
				if ($target_ok && $key_ok && $task_ok) {
					return SetupSteps::STATUS_GREEN;
				}
				// A management node's recent proven run is the other way this
				// site survives this server dying — read from the local
				// history rows the fleet run writes, not from any message.
				require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
				if (BackupHistory::manager_coverage() !== null) {
					return SetupSteps::STATUS_GREEN;
				}
				// Where the management node stores the backups, the recovery
				// key is the owner's whole part: the step is done when it
				// exists, not when the first nightly run has landed. A run
				// that then fails is the backups page's and an incident's to say.
				if ($key_ok && ManagementNodeStatus::backs_up_this_site()) {
					return SetupSteps::STATUS_GREEN;
				}
				return ($target_ok || $key_ok || $task_ok) ? SetupSteps::STATUS_AMBER : SetupSteps::STATUS_NONE;
			},
		));
	}
}

// Register core steps when this file is loaded.
SetupSteps::registerCoreDefaults();
