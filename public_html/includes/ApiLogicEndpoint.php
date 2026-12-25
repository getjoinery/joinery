<?php
/**
 * API Logic Endpoint
 *
 * Dispatches the two HTTP faces of an action's logic function, both opted in by
 * the same metadata companion, {action}_logic_descriptor() (rich metadata
 * including a typed `input` schema):
 *
 *   - Action  — POST /api/v1/action/{name}: runs {action}_logic() and returns
 *               the translated LogicResult. When the metadata declares an
 *               `input` schema, the request body is coerced and validated
 *               against it (DescriptorValidator) before the logic runs —
 *               a hard failure is a 422 ValidationError and the logic never
 *               executes. The logic file's own validation remains the backstop.
 *   - Form    — GET  /api/v1/form/{name}:  builds {action}_logic_form() through
 *               FormWriterV2JSON and returns the JSON form definition. Exposed
 *               iff a metadata companion and _logic_form() both exist.
 *
 * Both faces share one dispatch skeleton: a sessionless request (register,
 * password_reset_1/2) is handled before key authentication — a first-launch
 * client has no credentials yet — while a sessioned request requires key auth
 * and runs under session simulation as the acting user. The two differ only in
 * how a path resolves (POST _logic vs GET _logic_form), the default capability
 * (write vs read), and the terminal step (run logic vs build form).
 *
 * Dispatched from api/apiv1.php in two phases per face: dispatch*PreAuth() before
 * the key-header requirement, dispatch*Authenticated() after $api_user resolves.
 * Uses the api_error()/api_success()/api_translate_logic_result() helpers and
 * api_resolve_logic_path() defined in apiv1.php (single-segment names are core
 * actions via the theme chain; {plugin}/{action} names resolve to a plugin's
 * logic directory).
 *
 * A sandboxed plugin's action (spec sandboxed_plugin_api_actions) runs
 * through the same steps. Its descriptor is the stored one (SandboxActions,
 * read from its file and never run) and its "logic function" is a callable
 * that makes one fenced call. A call the plugin's code never ran (busy,
 * unavailable) releases its Idempotency-Key claim, so the retry the key
 * exists for runs it.
 *
 * @version 1.11.0
 * @changelog 1.11.0 - a guest_rate_limit may name a 'per' method: a caller it recognises is counted on its own
 *   ('action:{plugin}:each', keyed rows), not by address
 * @changelog 1.10.0 - a guest's action request is metered here, once its descriptor is known; an action's
 *   'guest_rate_limit' gives guests a budget of their own, counted and written under 'action:{plugin}'
 * @changelog 1.9.0 - sandboxed plugins' actions: resolved from their stored descriptors, listed in the
 *   catalog, run in the fence; a call that never ran releases its Idempotency-Key (spec sandboxed_plugin_api_actions)
 * @changelog 1.8.7 - a 429 refusal that names retry_after_seconds sends it as Retry-After (mail_access_hardening WP2)
 * @changelog 1.8.6 - the idempotency claim and outcome are written as the server's own (server_initiated_write)
 * @changelog 1.8.5 - executeAction() takes the acting level: the action face simulated its session with an
 *                undefined variable (null), so a browser session ran at its stored level
 * @changelog 1.8.4 - The level floor and the simulated session use the acting level (actingPermission()):
 *   the session's for the browser credential, the stored one for a key.
 * @changelog 1.8.3 - A declared body that is missing is told apart by size (RequestBody): over
 *   post_max_size stays RequestTooLarge 413, a body that never arrived is RequestBodyIncomplete 400.
 *   Action rows carry RequestLogger::elapsed_ms(); the $GLOBALS start time never reached here.
 * @changelog 1.8.2 - A sessionless action presented with a key is metered by address here:
 *   apiv1.php defers a keyed action request's metering until its key authenticates,
 *   which a sessionless action never waits for.
 * @changelog 1.8.1 - actionCatalog() swallows what a logic file prints on include, so a page or a
 *   JSON answer that reads the catalog does not start with it.
 * @changelog 1.8.0 - actionCatalog() (moved here from apiv1.php's GET actions
 *   listing), machineKeyCanCall() and actionCapability(), for the admin page
 *   that scopes keys.
 * @changelog 1.7.0 - A sessionless action refuses a request carrying the app-access
 *   headers. Action and form dispatch hand the descriptor's top-level
 *   `app_purpose` to ApiAuth::authorize(), which admits that purpose's app
 *   credentials there and nothing else.
 * @changelog 1.6.0 - An exception escaping a logic file or a form builder is
 *   recorded in err_general_errors (and the file log) like any uncaught error,
 *   and the caller gets a user-safe message plus `error_ref` instead of the raw
 *   exception text. Displayable* exceptions keep their message, as on the web.
 * @changelog 1.5.2 - Action dispatch passes the action's name to
 *   ApiAuth::authorize(), so a scoped machine key reaches only its actions.
 * @changelog 1.5.1 - Header and boundary-validation comments describe the
 *   descriptor as the only metadata companion (specs/logic_api_descriptor_migration.md).
 * @changelog 1.5.0 - Feature gating (specs/api_action_feature_gate.md): a
 *   descriptor's requires_setting names a setting that must be on for the
 *   action to exist. Enforced in resolveAction()/resolveForm() — before auth
 *   and before the logic runs — as a 403. Closes the gap where serve.php's
 *   check_setting gated a feature's pages while its API actions stayed live.
 * @changelog 1.4.0 - Sealed idempotency cache (specs/implemented/sealed_content_egress.md
 *   § resolved decision 6): a response produced while the process held sealed
 *   content is stored encrypted to that owner — or not at all when more than
 *   one owner was involved. Replay outside the owner's unlock window answers
 *   409 "response not retained" while the key row still suppresses duplicates.
 * @changelog 1.3.0 - Idempotency resolves before boundary validation: a key
 *   reused with a different body is a 409 even when the new body would not
 *   validate (the retry mismatch outranks the validation detail). Claiming
 *   still happens only after validation passes — an invalid request never
 *   claims a key.
 * @changelog 1.2.0 - Descriptor consumption (specs/implemented/descriptor_rest_api_core.md):
 *   metadata resolves from _logic_descriptor() first, _logic_api()
 *   as fallback; a descriptor-declared input schema is validated at the
 *   boundary via DescriptorValidator before the logic runs (422 on failure).
 * @changelog 1.1.0 - Idempotent writes (specs/implemented/api_contract_and_idempotency.md
 *   § Change 2): an authenticated action request carrying an Idempotency-Key
 *   header executes once — a retry with the same key and body replays the
 *   stored response; the same key with a different body or action is a 409.
 *   Sessionless actions and requests without the header are unchanged.
 * @changelog 1.0.0 - Merge of the former ApiActionEndpoint and ApiFormEndpoint:
 *   one class for an action's POST (execute) and GET (form definition) faces,
 *   sharing the dispatch skeleton, requires_session resolution, and ApiAuth.
 */

class ApiLogicEndpoint {

	/** Per-request cache of actionCatalog(). */
	private static $catalog_cache = null;

	/**
	 * The feature this request's action rows are written under: 'api', or
	 * the guest budget's own bucket (meterGuest()). A budget is a count of
	 * rows by feature, so every row an action writes uses this.
	 */
	private static $log_feature = 'api';

	/**
	 * Every action this site exposes: core logic files and each active
	 * plugin's, those carrying a descriptor, minus any whose feature setting
	 * is off. Keyed by the name a request uses ('{action}' or
	 * '{plugin}/{action}'), sorted. The GET actions listing and the admin
	 * page that scopes keys both read this.
	 *
	 * @return array<string,array{meta:array,has_form:bool}>
	 */
	public static function actionCatalog(): array {
		if (self::$catalog_cache !== null) {
			return self::$catalog_cache;
		}
		$settings = Globalvars::get_instance();
		$discover = function ($logic_dir, $name_prefix) use ($settings) {
			$found = array();
			foreach (glob($logic_dir . '/*_logic.php') ?: array() as $file) {
				$basename = basename($file, '.php');           // e.g., "register_logic"
				$action_name = substr($basename, 0, -6);       // e.g., "register" (strip "_logic")
				$descriptor_function = $basename . '_descriptor';

				// Look for the descriptor before including: some legacy files
				// have top-level code that would execute on include.
				$contents = file_get_contents($file);
				if (!preg_match('/function\s+' . preg_quote($descriptor_function, '/') . '\s*\(/', $contents)) {
					continue;
				}
				// Anything a file prints on include (a blank line after a
				// closing tag) is not this caller's output: a JSON answer or
				// a page would start with it.
				ob_start();
				try {
					require_once($file);
				} finally {
					ob_end_clean();
				}
				if (!function_exists($descriptor_function)) {
					continue;
				}
				$meta = call_user_func($descriptor_function);
				// A feature that is switched off has no actions to offer
				// (specs/api_action_feature_gate.md).
				$required_setting = $meta['requires_setting'] ?? null;
				if ($required_setting && !$settings->get_setting($required_setting)) {
					continue;
				}
				$found[$name_prefix . $action_name] = array(
					'meta'     => is_array($meta) ? $meta : array(),
					'has_form' => function_exists($basename . '_form'),
				);
			}
			return $found;
		};

		$actions = $discover(PathHelper::getIncludePath('logic'), '');
		// Plugin actions are named {plugin}/{action}; only active plugins count.
		foreach (array_keys(PluginHelper::getActivePlugins()) as $plugin_name) {
			$actions += $discover(PathHelper::getIncludePath('plugins/' . $plugin_name . '/logic'), $plugin_name . '/');
		}
		// An active sandboxed plugin's, from its stored descriptors (its files are never included).
		foreach (SandboxActions::catalog() as $name => $entry) {
			$required_setting = $entry['meta']['requires_setting'] ?? null;
			if ($required_setting && !$settings->get_setting($required_setting)) {
				continue;
			}
			$actions += array($name => $entry);
		}
		ksort($actions);
		self::$catalog_cache = $actions;
		return $actions;
	}

	/**
	 * Whether a machine key can ever call this action, from its descriptor:
	 * not one that runs before authentication (anyone may call it, so a
	 * scope adds nothing), one for a browser session or a person's own
	 * credential, or one for an app purpose.
	 */
	public static function machineKeyCanCall(array $meta): bool {
		if (!self::requiresSession($meta)) {
			return false;
		}
		if (isset($meta['app_purpose']) && $meta['app_purpose'] !== '') {
			return false;
		}
		$auth = $meta['auth'] ?? array();
		return empty($auth['requires_browser_session']) && empty($auth['requires_person_credential']);
	}

	/**
	 * The capability an action's contract gates on: its declared one, or the
	 * action surface's default, write. Null means it gates on none.
	 */
	public static function actionCapability(array $meta): ?string {
		$auth = $meta['auth'] ?? array();
		return array_key_exists('capability', $auth) ? $auth['capability'] : ApiAuth::CAP_WRITE;
	}

	/**
	 * Whether a request runs under a simulated session. Declared at the top
	 * level of the descriptor; sessioned unless the descriptor says otherwise.
	 * Shared by both the action and form faces.
	 */
	protected static function requiresSession($meta) {
		return $meta['requires_session'] ?? true;
	}

	/**
	 * Refuse an action whose feature is switched off.
	 *
	 * serve.php gates a feature's pages with check_setting; the API face never
	 * passes through serve.php, so without this an action of a disabled feature
	 * stays callable — which is what a descriptor's requires_setting declares
	 * away (specs/api_action_feature_gate.md).
	 *
	 * Called from resolveAction() and resolveForm(), the two points every API
	 * request resolves a descriptor, so it cannot be reached around. Exits via
	 * api_error() when the setting is off.
	 *
	 * 403, not 404: the action exists, and calling it unknown sends a developer
	 * hunting a typo that is not there.
	 */
	protected static function assertSettingEnabled($meta, $action_label) {
		$setting = $meta['requires_setting'] ?? null;
		if ($setting === null || $setting === '') {
			return;
		}

		if (!Globalvars::get_instance()->get_setting($setting)) {
			api_error($action_label . ' is unavailable: the ' . $setting
				. ' setting is off on this instance.', 'ActionError', 403);
		}
	}

	/**
	 * Resolve an action's metadata array from its companion function,
	 * {action}_logic_descriptor(). Returns null when the action has none — that
	 * is what "not exposed to the API" means. Shared by both faces.
	 */
	protected static function resolveMeta($action_name, $sandboxed_plugin = null) {
		// A sandboxed plugin's: its stored descriptor, read from its file and never run.
		if ($sandboxed_plugin !== null) {
			return SandboxActions::lookup((string)$sandboxed_plugin, (string)$action_name);
		}
		if (function_exists($action_name . '_logic_descriptor')) {
			return call_user_func($action_name . '_logic_descriptor');
		}
		return null;
	}

	// ====================================================================
	// Action face — POST /api/v1/action/{name}
	// ====================================================================

	/**
	 * Resolve an action path to its metadata and logic function, or exit with
	 * an API error.
	 *
	 * @param array $url_segments ['api','v1','action','{name}'] or
	 *                            ['api','v1','action','{plugin}','{action}']
	 * @return array [$action_label, $meta, $logic_function, $sandboxed_plugin (null for any other)]
	 */
	protected static function resolveAction($url_segments) {
		if (strtolower($_SERVER['REQUEST_METHOD']) !== 'post') {
			api_error('Actions must use POST method', 'ActionError', 405);
		}

		list($action_label, $action_name, $sandboxed_plugin) = api_resolve_logic_path($url_segments, 'action') + array(2 => null);

		// A sandboxed plugin's action: its stored descriptor, and a callable
		// that runs it in the fence in place of a function core included.
		if ($sandboxed_plugin !== null) {
			$meta = self::resolveMeta($action_name, $sandboxed_plugin);
			if ($meta === null) {
				api_error('Unknown action: ' . $action_label, 'ActionError', 404);
			}
			self::assertSettingEnabled($meta, $action_label);
			return array($action_label, $meta, SandboxActions::callable($sandboxed_plugin, $action_name), $sandboxed_plugin);
		}

		// Check for opt-in: the logic file must define a metadata companion,
		// {action_name}_logic_descriptor().
		$logic_function = $action_name . '_logic';
		$meta = self::resolveMeta($action_name);

		if ($meta === null) {
			// The file resolved, so the action exists on this deployment — it
			// just is not exposed. Saying "unknown" here sends the caller
			// looking for a typo that is not there.
			if (function_exists($logic_function)) {
				api_error($action_label . ' exists but is not exposed to the API — add '
					. $action_name . '_logic_descriptor() to its logic file.',
					'ActionError', 404);
			}
			api_error('Unknown action: ' . $action_label, 'ActionError', 404);
		}

		if (!function_exists($logic_function)) {
			api_error('Action is misconfigured: ' . $action_label, 'ActionError', 500);
		}

		self::assertSettingEnabled($meta, $action_label);

		return array($action_label, $meta, $logic_function, null);
	}

	/**
	 * Pre-authentication dispatch. Executes sessionless actions and exits;
	 * returns for sessioned actions so key authentication continues, after
	 * which dispatchActionAuthenticated() handles the request.
	 */
	public static function dispatchActionPreAuth($url_segments) {
		list($action_label, $meta, $logic_function) = self::resolveAction($url_segments);

		if (self::requiresSession($meta)) {
			return;
		}

		// An app credential reaches only its purpose's actions, which are all
		// sessioned. Presented to a sessionless one it would run unauthenticated
		// with the pre-auth rate limits switched off (apiv1.php meters
		// app-shaped requests after authentication), so it is refused here.
		if (self::presentsAppCredential()) {
			require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));
			api_error($action_label . ' is not available to an app credential', 'AuthenticationError', 403);
		}

		// apiv1.php meters a keyed action request after its key authenticates,
		// which a sessionless action never waits for. A key header must not
		// switch the address limit off for one, so it is metered here instead.
		if (self::presentsKey()) {
			$settings = Globalvars::get_instance();
			$limit  = (int)($settings->get_setting('api_rate_limit_requests') ?: 1000);
			$window = (int)($settings->get_setting('api_rate_limit_window') ?: 3600);
			$state = RequestLogger::address_rate_limit_state('api', $limit, $window);
			if (!$state['allowed']) {
				api_rate_limited($state, 'This address', $limit, $window);
			}
		}

		self::executeAction($action_label, $meta, $logic_function, NULL);
	}

	/**
	 * Whether the request carries both key headers: apiv1.php's key-shaped
	 * request, and ApiAuth's own test for a key request.
	 */
	protected static function presentsKey(): bool {
		$found = array();
		foreach (getallheaders() as $name => $value) {
			$found[str_replace('-', '_', strtolower($name))] = $value;
		}
		return !empty($found['public_key']) && !empty($found['secret_key']);
	}

	/** Whether the request carries the app-access headers (ApiAuth § App credentials). */
	protected static function presentsAppCredential(): bool {
		foreach (getallheaders() as $name => $value) {
			if (str_replace('-', '_', strtolower($name)) === 'x_joinery_app_secret') {
				return true;
			}
		}
		return false;
	}

	/**
	 * The level a request acts at. A key acts at its user's stored level; the
	 * browser credential acts at the session's, which is what pages enforce:
	 * a login-as session is the target's level, and the IP-change guard zeroes
	 * a session used from another network. Null for the anonymous principal.
	 */
	private static function actingPermission($api_entry, $api_user): ?int {
		if (!$api_user) {
			return null;
		}
		if ($api_entry === null) {
			return (int)SessionControl::get_instance()->get_permission();
		}
		return (int)$api_user->get('usr_permission');
	}

	/**
	 * The budget a guest's requests to this action are counted against:
	 * the action's own when its descriptor declares one, else the general
	 * address budget. Returns [feature, limit, window, key]: key null counts
	 * by address, a string counts the rows logged with that rql_key.
	 *
	 * A plugin action may declare
	 *   'guest_rate_limit' => ['requests_setting' => '…', 'window_setting' => '…']
	 * naming two settings its own plugin.json declares. Core names the bucket,
	 * 'action:{plugin}': a descriptor that could name it could name another
	 * feature's (api_auth counts failed sign-ins). Ignored for a core action,
	 * a sandboxed plugin's, and a setting the plugin does not declare.
	 *
	 * It may also declare 'per' => 'Class::method', a public static method of
	 * the plugin's given the request's input and returning a name for the
	 * caller it recognises (a live call token's person), or null. A named
	 * caller is counted on its own, in the bucket 'action:{plugin}:each', so
	 * guests sharing one address do not share one count; an unrecognised one
	 * stays on the address count, so inventing callers buys nothing.
	 */
	public static function guestBudget(string $action_label, array $meta, bool $sandboxed, ?array $input = null): array {
		$settings = Globalvars::get_instance();
		$general = array('api',
			(int)($settings->get_setting('api_rate_limit_requests') ?: 1000),
			(int)($settings->get_setting('api_rate_limit_window') ?: 3600),
			null);

		$declared = $meta['guest_rate_limit'] ?? null;
		$slash = strpos($action_label, '/');
		if ($sandboxed || !is_array($declared) || $slash === false) {
			return $general;
		}
		$plugin = substr($action_label, 0, $slash);
		$names = array();
		foreach (PluginHelper::getInstance($plugin)->getDeclaredSettings() as $entry) {
			if (isset($entry['name'])) {
				$names[(string)$entry['name']] = true;
			}
		}
		$requests_setting = (string)($declared['requests_setting'] ?? '');
		$window_setting = (string)($declared['window_setting'] ?? '');
		if (!isset($names[$requests_setting]) || !isset($names[$window_setting])) {
			return $general;
		}
		$limit = (int)$settings->get_setting($requests_setting);
		$window = (int)$settings->get_setting($window_setting);
		if ($limit <= 0 || $window <= 0) {
			return $general;
		}
		$per = $declared['per'] ?? null;
		if ($input !== null && is_string($per) && strlen('action:' . $plugin . ':each') <= 50 && preg_match('/^([A-Za-z_][A-Za-z0-9_]*)::([A-Za-z_][A-Za-z0-9_]*)$/', $per, $m)
				&& method_exists($m[1], $m[2])) {
			$method = new ReflectionMethod($m[1], $m[2]);
			if ($method->isPublic() && $method->isStatic()) {
				$caller = $method->invoke(null, $input);
				if (is_string($caller) && $caller !== '') {
					return array('action:' . $plugin . ':each', $limit, $window,
						'caller:' . substr(hash('sha256', $plugin . "\0" . $caller), 0, 40));
				}
			}
		}
		return array('action:' . $plugin, $limit, $window, null);
	}

	/** The request's input as the logic function will see it (executeAction()). */
	private static function requestInput(): array {
		$json = json_decode((string)file_get_contents('php://input'), true);
		return array_merge($_GET, is_array($json) ? $json : $_POST);
	}

	/**
	 * Count a guest's action request against its budget (guestBudget()), and
	 * write the request's rows under that budget's feature, the action's
	 * refusals included, so the count sees them. Exits 429 when the budget
	 * is spent; that answer writes no row, as with the general limit.
	 */
	protected static function meterGuest(string $action_label, array $meta, bool $sandboxed): void {
		list($feature, $limit, $window, $key) = self::guestBudget($action_label, $meta, $sandboxed, self::requestInput());
		self::$log_feature = $feature;
		if ($key !== null) {
			RequestLogger::set_request_key($key);
			$state = RequestLogger::rate_limit_state($feature, $limit, $window, null, null, $key);
			if (!$state['allowed']) {
				api_rate_limited($state, 'This browser', $limit, $window);
			}
			return;
		}
		$state = RequestLogger::address_rate_limit_state($feature, $limit, $window);
		if (!$state['allowed']) {
			api_rate_limited($state, 'This address', $limit, $window);
		}
	}

	/**
	 * Post-authentication dispatch for sessioned actions. Always exits.
	 */
	public static function dispatchActionAuthenticated($url_segments, $api_entry, $api_user) {
		list($action_label, $meta, $logic_function, $sandboxed_plugin) = self::resolveAction($url_segments);

		// A guest (no user, no key) is metered by address here, where the
		// action is known; apiv1.php leaves it to this.
		if ($api_user === null && $api_entry === null) {
			self::meterGuest($action_label, $meta, $sandboxed_plugin !== null);
		}

		// Authorization: actions are POST (mutating), so they require the write
		// capability by default — equivalent to the historical apk_permission < 2
		// gate. A descriptor may override via its ['auth'] block. A null user
		// permission signals the anonymous browser-session principal —
		// authorize() denies it 401 unless the contract declares allow_guest.
		require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));
		$auth = ($meta['auth'] ?? []) + ['capability' => ApiAuth::CAP_WRITE];
		// An action for one app purpose declares it at the top of its descriptor
		// (`'app_purpose' => 'mail'`); authorize() admits that purpose's
		// credentials there and nothing else, and refuses them everywhere else.
		$auth['app_purpose'] = $meta['app_purpose'] ?? null;
		$acting_permission = self::actingPermission($api_entry, $api_user);
		ApiAuth::authorize($auth, $api_entry, $acting_permission, 'Action', $action_label);

		// Sessionless actions were executed pre-auth; anything reaching here
		// with requires_session=false would be a dispatch-order bug, so run it
		// the same way regardless. An anonymous principal reaches here with
		// $api_user null: the action runs without session simulation and the
		// logic sees the visitor's natural (not-logged-in) session — which is
		// where the state guest actions operate on (e.g. the cart) lives.
		$acting_user = self::requiresSession($meta) ? $api_user : NULL;

		self::executeAction($action_label, $meta, $logic_function, $acting_user, $api_entry, $acting_permission);
	}

	/**
	 * Run the logic function and send the translated result. Always exits.
	 *
	 * @param string $action_label Full action name for logs ('{plugin}/{action}' or '{action}')
	 * @param array $meta Metadata from the action's companion function
	 * @param string $logic_function
	 * @param User|null $api_user Acting user for session simulation (null = sessionless)
	 * @param ApiKey|null $api_entry Presented key, when one was (browser sessions: null)
	 * @param int|null $acting_permission The level the request was authorized at (actingPermission())
	 */
	protected static function executeAction($action_label, $meta, $logic_function, $api_user, $api_entry = NULL, $acting_permission = NULL) {
		$user_id = $api_user ? $api_user->key : NULL;
		$raw_input = file_get_contents('php://input');

		// Build parameters from JSON request body or form data
		$get_params = $_GET;
		$json_params = json_decode($raw_input, true);
		$post_params = is_array($json_params) ? $json_params : $_POST;

		// A declared body that is not there: either over post_max_size (PHP
		// DISCARDS it before any code runs) or never received in full (Apache
		// gave up waiting for it). Left alone, the request then fails schema
		// validation on whichever field happens to be checked first, and the
		// caller is told a field is missing that they did in fact supply —
		// which sends them looking in exactly the wrong place. Caught once, here;
		// RequestBody says which of the two it was.
		$content_length = intval($_SERVER['CONTENT_LENGTH'] ?? 0);
		if ($content_length > 0 && empty($_POST) && empty($_FILES) && $raw_input === '') {
			$refusal = RequestBody::missing_body_refusal($content_length);
			RequestLogger::log(self::$log_feature, 'action ' . $action_label, false, [
				'user_id' => $user_id,
				'status_code' => $refusal['status'],
				'error_type' => $refusal['error_type'],
				'note' => $refusal['note']
			]);
			api_error($refusal['message'], $refusal['error_type'], $refusal['status']);
		}

		// Idempotency, phase 1 (docs/api.md § Contract): resolve the key against
		// stored outcomes FIRST — a replay or conflict exits here, before
		// validation, session simulation, and any side effect. A key reused with
		// a different body is a 409 even when the new body would not validate:
		// the retry mismatch is the more important thing to tell the caller.
		// Returns the resolution context, or null when the request carries no
		// Idempotency-Key (or no credential to scope it to).
		$idem_ctx = self::idempotencyResolve($action_label, $api_user, $api_entry, $raw_input);

		// Boundary validation: when the descriptor declares an input schema,
		// coerce and validate
		// the request against it — an invalid request exits 422 without
		// claiming an Idempotency-Key or simulating a session. Coerced values
		// (typed, defaults applied) overlay the raw ones; fields the schema
		// doesn't declare pass through untouched, so a partial schema never
		// strips input the logic reads. The logic file's own validation
		// remains the backstop.
		if (!empty($meta['input']) && is_array($meta['input'])) {
			require_once(PathHelper::getIncludePath('includes/DescriptorValidator.php'));
			try {
				$coerced = DescriptorValidator::coerce(['input' => $meta['input']],
					array_merge($get_params, $post_params));
			} catch (InvalidArgumentException $e) {
				RequestLogger::log(self::$log_feature, 'action ' . $action_label, false, [
					'user_id' => $user_id,
					'status_code' => 422,
					'error_type' => 'ValidationError',
					'note' => $e->getMessage()
				]);
				api_error($e->getMessage(), 'ValidationError', 422);
			}
			$post_params = array_merge($post_params, $coerced);
		}

		// Idempotency, phase 2: the request is valid, so claim the key now
		// (insert the in-flight row). Returns the row to finalize after the
		// action runs, or null when no key is in play.
		// The idempotency rows are the API layer's own bookkeeping, not the
		// caller's data (spec declared_permissions 3.2).
		$idem_record = $idem_ctx ? SystemBase::server_initiated_write(function () use ($idem_ctx, $action_label, $user_id) {
			return self::idempotencyClaim($idem_ctx, $action_label, $user_id);
		}) : null;

		// auth.session_write: this action mutates $_SESSION state (e.g. the
		// cart) and runs on the browser credential, which released the session
		// lock right after reading identity (ApiAuth::authenticateBrowserSession)
		// — re-open so logic-layer writes persist to the store at shutdown.
		// Per-action opt-in, so ordinary actions keep the early lock release.
		// Key-authenticated requests are session-free and unaffected. Re-open
		// BEFORE session simulation: reopening re-reads the store and would
		// otherwise clobber the simulated values.
		$session = SessionControl::get_instance();
		if (!empty($meta['auth']['session_write']) && $api_entry === NULL
			&& !empty($_COOKIE[session_name()])) {
			$session->reopen();
		}

		// Set up session simulation if needed
		if ($api_user) {
			$session->set_api_user($api_user->key, $api_entry ? $api_entry->key : null, $acting_permission);
		}

		// Populate $_POST from JSON body so logic files can use !empty($_POST)
		// to detect submission consistently across browser POSTs and JSON API calls.
		$_POST = $post_params;

		// Call the logic function
		require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
		try {
			$result = call_user_func($logic_function, array_merge($get_params, $post_params));
		} catch (Exception $e) {
			RequestLogger::log(self::$log_feature, 'action ' . $action_label, false, [
				'user_id' => $user_id,
				'status_code' => 422,
				'error_type' => 'ActionError',
				'note' => $e->getMessage()
			]);
			self::recordException($e);
			// `action_failed`: the action broke, not the request, so a client
			// that acts on reasons tries again rather than giving up on it.
			$result = LogicResult::error(self::userSafeMessage($e, 'Something went wrong while doing that.'), array('reason' => 'action_failed'));
		} finally {
			// Clean up session simulation. Must be finally, not post-try: with
			// auth.session_write the session is open through logic execution,
			// so an uncaught PHP Error escaping here would otherwise persist
			// the simulated values (permission, api_key_id) into the caller's
			// real web session at shutdown. The Error still propagates (500);
			// finally only guarantees the restore happens first.
			if ($api_user) {
				$session->clear_api_user();
			}
		}

		// Translate LogicResult to API response
		$translated = api_translate_logic_result($result, $action_label);
		$response_ms = RequestLogger::elapsed_ms();

		if ($translated['status_code'] >= 400) {
			RequestLogger::log(self::$log_feature, 'action ' . $action_label, false, [
				'user_id' => $user_id,
				'status_code' => $translated['status_code'],
				'error_type' => $translated['response']['errortype'] ?? 'ActionError',
				'response_ms' => $response_ms,
				'note' => $translated['response']['error'] ?? ''
			]);
		} else {
			RequestLogger::log(self::$log_feature, 'action ' . $action_label, true, [
				'user_id' => $user_id,
				'status_code' => $translated['status_code'],
				'response_ms' => $response_ms
			]);
		}

		$response_json = json_encode($translated['response']);

		// A sandboxed action's call the plugin's code never ran (busy,
		// unavailable): the claim is released, so the retry the key exists
		// for runs it instead of replaying the refusal for ever.
		if ($idem_record !== null && SandboxActions::neverRan($result)) {
			try {
				ApiIdempotencyKey::release((int)$idem_record->key);
			} catch (Exception $e) {
				error_log('ApiLogicEndpoint: failed to release an idempotency claim: ' . $e->getMessage());
			}
			$idem_record = null;
		}

		// Store the outcome (success or 422 alike) so a retry with the same
		// Idempotency-Key replays instead of re-executing.
		if ($idem_record !== null) {
			SystemBase::server_initiated_write(function () use ($idem_record, $translated, $response_json) {
				self::idempotencyFinalize($idem_record, $translated['status_code'], $response_json);
			});
		}

		header("Content-Type: application/json");
		http_response_code($translated['status_code']);
		// A refusal that says when to try again carries it as the header a
		// client's transport reads (api_rate_limited() sets the same one).
		// (The data is an array on a refusal and an object on an empty success.)
		$data = $translated['response']['data'] ?? null;
		$retry_after = is_array($data) ? intval($data['retry_after_seconds'] ?? 0) : 0;
		if ($translated['status_code'] === 429 && $retry_after > 0) {
			header('Retry-After: ' . $retry_after);
		}
		echo $response_json . PHP_EOL;
		exit;
	}

	// ====================================================================
	// Idempotent writes (specs/implemented/api_contract_and_idempotency.md § Change 2)
	// ====================================================================

	/**
	 * The Idempotency-Key header value, or '' when absent. Read directly from
	 * getallheaders() with the same normalization apiv1.php applies (HTTP
	 * header names are case-insensitive; CGI transports collapse - and _).
	 */
	protected static function idempotencyKeyHeader() {
		foreach (getallheaders() as $name => $value) {
			if (str_replace('-', '_', strtolower($name)) === 'idempotency_key') {
				return trim((string) $value);
			}
		}
		return '';
	}

	/**
	 * Resolve an Idempotency-Key request against the stored outcomes — the
	 * read-only phase, run BEFORE boundary validation. Four possible results:
	 *
	 *   - no header, or no credential to scope to (sessionless) → null; the
	 *     action runs exactly as it always has.
	 *   - first sighting of the key → return the context for
	 *     idempotencyClaim() (nothing persisted yet — an invalid request must
	 *     never claim a key).
	 *   - key already finalized with the same action + body → replay the
	 *     stored response verbatim and EXIT.
	 *   - key seen with a different action or body, or the original is still
	 *     in flight → 409 ActionError and EXIT. An in-flight row older than
	 *     5 minutes is treated as an abandoned original (the request died
	 *     before storing its outcome) and is taken over instead of blocking
	 *     the client until the purge.
	 */
	protected static function idempotencyResolve($action_label, $api_user, $api_entry, $raw_input) {
		$raw_key = self::idempotencyKeyHeader();
		if ($raw_key === '') {
			return null;
		}

		require_once(PathHelper::getIncludePath('data/api_idempotency_keys_class.php'));
		$scope = ApiIdempotencyKey::credential_scope($api_entry, $api_user);
		if ($scope === null) {
			return null;
		}

		$user_id = $api_user ? $api_user->key : NULL;
		$key_hash = hash('sha256', $raw_key);
		$body_hash = hash('sha256', (string) $raw_input);
		$ctx = array('key_hash' => $key_hash, 'scope' => $scope, 'body_hash' => $body_hash, 'row' => null);

		$row = ApiIdempotencyKey::find($key_hash, $scope);
		if ($row === null) {
			return $ctx; // fresh key: claim after validation
		}
		$ctx['row'] = self::idempotencyResolveExisting($row, $action_label, $user_id, $body_hash);
		return $ctx;
	}

	/**
	 * Claim the key — the write phase, run after boundary validation passes.
	 * Claiming is insert-first against the (key_hash, credential_scope)
	 * unique pair, so two concurrent originals cannot both execute — the
	 * loser of the race re-reads the winner's row and resolves against it
	 * (which replays or 409s exactly as if the row had existed at resolve
	 * time). Returns the row for idempotencyFinalize().
	 */
	protected static function idempotencyClaim($ctx, $action_label, $user_id) {
		if ($ctx['row'] !== null) {
			return $ctx['row']; // abandoned original taken over at resolve time
		}
		$row = new ApiIdempotencyKey(NULL);
		$row->set('aik_key_hash', $ctx['key_hash']);
		$row->set('aik_credential_scope', $ctx['scope']);
		$row->set('aik_action', $action_label);
		$row->set('aik_body_hash', $ctx['body_hash']);
		try {
			$row->save();
			return $row;
		} catch (Exception $e) {
			// Lost the unique race — a concurrent original claimed the key.
			$row = ApiIdempotencyKey::find($ctx['key_hash'], $ctx['scope']);
			if ($row === null) {
				throw $e; // not the race: a genuine storage failure
			}
		}
		return self::idempotencyResolveExisting($row, $action_label, $user_id, $ctx['body_hash']);
	}

	/**
	 * Resolve against an existing row: conflict → 409 EXIT, finalized same
	 * request → replay EXIT, fresh in-flight original → 409 EXIT, abandoned
	 * in-flight original → returned for takeover.
	 */
	protected static function idempotencyResolveExisting($row, $action_label, $user_id, $body_hash) {
		if ($row->get('aik_action') !== $action_label || $row->get('aik_body_hash') !== $body_hash) {
			RequestLogger::log(self::$log_feature, 'action ' . $action_label, false, [
				'user_id' => $user_id,
				'status_code' => 409,
				'error_type' => 'ActionError',
				'note' => 'Idempotency-Key reused with a different request'
			]);
			// The marker matters as much as the message. A client that retried a
			// request whose body it cannot reproduce byte for byte is refused
			// identically on every attempt, and without something to read it
			// keeps trying for as long as it is running.
			api_error(
				'This Idempotency-Key was already used with a different request',
				'ActionError',
				409,
				array('reason' => 'idempotency_key_reused')
			);
		}

		$stored_status = $row->get('aik_response_status');
		if ($stored_status === null || $stored_status === '') {
			$stale_cutoff = LibraryFunctions::time_shift(gmdate('Y-m-d H:i:s'), '-5 minutes', 'Y-m-d H:i:s');
			if ($row->get('aik_create_time') > $stale_cutoff) {
				RequestLogger::log(self::$log_feature, 'action ' . $action_label, false, [
					'user_id' => $user_id,
					'status_code' => 409,
					'error_type' => 'ActionError',
					'note' => 'Idempotency-Key original still in progress'
				]);
				api_error('The original request with this Idempotency-Key is still in progress', 'ActionError', 409);
			}
			return $row; // abandoned original: take over and execute
		}

		// Replay the stored outcome verbatim — unless the body was sealed to a
		// vault that is not open right now, or was never retained because the
		// original request read more than one person's protected content. Either
		// way the key has still done its real job: the action does not run twice.
		// The client is told to re-issue with a new key rather than handed an
		// empty success it might read as the original response.
		$stored_status = (int) $stored_status;
		$stored_body = self::idempotencyReplayBody($row);
		if ($stored_body === null) {
			RequestLogger::log(self::$log_feature, 'action ' . $action_label, false, [
				'user_id' => $user_id,
				'status_code' => 409,
				'error_type' => 'ActionError',
				'note' => 'idempotent replay: response not retained'
			]);
			api_error('The original response for this Idempotency-Key is not retained: it was '
				. 'sealed to a vault that is not open right now, or was never stored. '
				. 'The action was NOT repeated. Query the resource for the outcome, retry while '
				. 'the protecting vault is unlocked, or re-issue the request with a new '
				. 'Idempotency-Key to run it again.', 'ActionError', 409);
		}

		RequestLogger::log(self::$log_feature, 'action ' . $action_label, $stored_status < 400, [
			'user_id' => $user_id,
			'status_code' => $stored_status,
			'note' => 'idempotent replay'
		]);
		header("Content-Type: application/json");
		http_response_code($stored_status);
		echo $stored_body . PHP_EOL;
		exit;
	}

	/**
	 * The stored response body a replay may return, or null when there is
	 * nothing to hand back: the body was sealed to a vault that is not open
	 * right now, or was never stored (a hot original that involved more than
	 * one owner). Null means the replay answers "not retained" — the key row
	 * itself still suppresses the duplicate either way.
	 */
	protected static function idempotencyReplayBody($row): ?string {
		require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // declares VaultLockedException
		try {
			$body = $row->get('aik_response_body');
		} catch (VaultLockedException $e) {
			return null;
		}
		return ($body === null || $body === '') ? null : (string) $body;
	}

	/**
	 * Store the outcome on the claimed row. A storage failure must not cost
	 * the client its response (the action has already run), so it is logged
	 * and swallowed — the key simply loses replay protection.
	 */
	protected static function idempotencyFinalize($idem_record, $status_code, $response_json) {
		try {
			require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
			$owner_id = SealedEgressGuard::isHot() ? SealedEgressGuard::ownerUserId() : 0;

			// Cold request: the body holds nothing the vault protects, so cache it
			// as it always was.
			if ($owner_id === 0) {
				$idem_record->set('aik_response_status', (int) $status_code);
				$idem_record->set('aik_response_body', $response_json);
				$idem_record->save();
				return;
			}

			// Hot request: the status is stored either way, because that is what
			// makes a retry safe. The body is stored only if it can be sealed —
			// and it cannot when the request read more than one owner's content,
			// since there is then no single person it belongs to.
			$idem_record->set('aik_response_status', (int) $status_code);
			$idem_record->save();
			$vault = null;
			if ($owner_id !== null) {
				require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
				$vault = UserEncryptionVault::loadForUser((int) $owner_id);
			}
			if ($vault === null || !$vault->key) {
				// The outcome is recorded, the body is not. Say so: a retry that
				// gets "not retained" is otherwise hard to account for.
				error_log('ApiLogicEndpoint: idempotency body not retained for key '
					. (int) $idem_record->key . ' — request opened sealed content ('
					. implode(', ', SealedEgressGuard::sources()) . ') and '
					. ($owner_id === null ? 'more than one owner was involved'
					                      : 'user ' . (int) $owner_id . ' has no vault to seal it to') . '.');
				return;
			}
			ApiIdempotencyKey::sealColumns((int) $idem_record->key, $vault,
				array('aik_response_body' => (string) $response_json));
		} catch (Exception $e) {
			error_log('ApiLogicEndpoint: failed to store idempotency outcome: ' . $e->getMessage());
		}
	}

	/**
	 * Record an exception that escaped a logic file, the way an uncaught one
	 * is recorded, so it has an error reference the caller can report. An
	 * exception marked NoLog is an expected refusal and is not recorded.
	 */
	protected static function recordException(\Throwable $e) {
		if ($e instanceof \DisplayableErrorMessageNoLog
				|| $e instanceof \DisplayablePermanentErrorMessageNoLog) {
			return;
		}
		ErrorReference::log($e);
	}

	/**
	 * What the caller may be told about an exception: the message itself when
	 * the thrower marked it as user-safe, the user message of a displayable
	 * BaseException, the raw text on a site that shows errors (show_errors),
	 * and $generic otherwise. Raw exception text can carry query fragments,
	 * paths and values that are not the caller's to see.
	 */
	protected static function userSafeMessage(\Throwable $e, $generic) {
		if ($e instanceof \DisplayableErrorMessage
				|| $e instanceof \DisplayableErrorMessageNoLog
				|| $e instanceof \DisplayablePermanentErrorMessage
				|| $e instanceof \DisplayablePermanentErrorMessageNoLog) {
			return $e->getMessage();
		}
		if ($e instanceof \BaseException && $e->shouldDisplay()) {
			return $e->getUserMessage();
		}
		try {
			if (Globalvars::get_instance()->get_setting('show_errors')) {
				return ErrorStatus::shownText($e);
			}
		} catch (\Throwable $ignored) {
			// No settings: fall through to the generic message.
		}
		return $generic;
	}

	// ====================================================================
	// Form face — GET /api/v1/form/{name}
	// ====================================================================

	/**
	 * Resolve a form path to its metadata and builder, or exit with an API
	 * error. Both companion functions must exist for the form to be exposed.
	 *
	 * @param array $url_segments ['api','v1','form','{name}'] or
	 *                            ['api','v1','form','{plugin}','{action}']
	 * @return array [$action_label, $action_name, $meta, $form_function]
	 */
	protected static function resolveForm($url_segments) {
		if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
			api_error('Form definitions must use GET method', 'ActionError', 405);
		}

		list($action_label, $action_name, $sandboxed_plugin) = api_resolve_logic_path($url_segments, 'form') + array(2 => null);
		// A sandboxed plugin serves no form definitions.
		if ($sandboxed_plugin !== null) {
			api_error('Unknown form: ' . $action_label, 'ActionError', 404);
		}

		$form_function = $action_name . '_logic_form';
		$meta = self::resolveMeta($action_name);

		// Same distinction the action face draws: a form builder that is present
		// but undeclared is a missing descriptor, not a wrong URL.
		if ($meta === null && function_exists($form_function)) {
			api_error($action_label . ' has a form builder but is not exposed to the API — add '
				. $action_name . '_logic_descriptor() to its logic file.',
				'ActionError', 404);
		}

		if ($meta === null || !function_exists($form_function)) {
			api_error('Unknown form: ' . $action_label, 'ActionError', 404);
		}

		self::assertSettingEnabled($meta, $action_label);

		return array($action_label, $action_name, $meta, $form_function);
	}

	/**
	 * Pre-authentication dispatch. Serves sessionless forms and exits; returns
	 * for sessioned forms so key authentication continues, after which
	 * dispatchFormAuthenticated() handles the request.
	 */
	public static function dispatchFormPreAuth($url_segments) {
		list($action_label, $action_name, $meta, $form_function) = self::resolveForm($url_segments);

		if (self::requiresSession($meta)) {
			return;
		}

		self::serveForm($action_label, $action_name, $form_function, null, null);
	}

	/**
	 * Post-authentication dispatch for sessioned forms. Always exits.
	 */
	public static function dispatchFormAuthenticated($url_segments, $api_entry, $api_user) {
		list($action_label, $action_name, $meta, $form_function) = self::resolveForm($url_segments);

		// Fetching a definition is a read — permission 2 is write-only. Default
		// to the read capability (equivalent to the prior apk_permission == 2
		// gate); a descriptor may override via its ['auth'] block.
		require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));
		$auth = ($meta['auth'] ?? []) + ['capability' => ApiAuth::CAP_READ];
		$auth['app_purpose'] = $meta['app_purpose'] ?? null;
		$acting_permission = self::actingPermission($api_entry, $api_user);
		ApiAuth::authorize($auth, $api_entry, $acting_permission, 'Form');

		// Session simulation so the builder sees the acting user's timezone
		// and session context, exactly as the action face provides
		$session = SessionControl::get_instance();
		$session->set_api_user($api_user->key, $api_entry ? $api_entry->key : null, $acting_permission);

		self::serveForm($action_label, $action_name, $form_function, $api_user, $api_user->key);
	}

	/**
	 * Build the definition and send it. Always exits.
	 *
	 * @param string $action_label Full name for logs ('{plugin}/{action}' or '{action}')
	 * @param string $action_name Bare action name; used as the form id
	 * @param string $form_function Builder function name
	 * @param User|null $user Acting user for prefill (null for sessionless)
	 * @param int|null $user_id For request logging
	 */
	protected static function serveForm($action_label, $action_name, $form_function, $user, $user_id) {
		require_once(PathHelper::getIncludePath('includes/FormWriterV2JSON.php'));

		$formwriter = new FormWriterV2JSON($action_name);

		try {
			call_user_func($form_function, $formwriter, $user, $_GET);
			$definition = $formwriter->getDefinition();
		} catch (Exception $e) {
			if ($user_id) {
				SessionControl::get_instance()->clear_api_user();
			}
			RequestLogger::log('api', 'form ' . $action_label, false, [
				'user_id' => $user_id,
				'status_code' => 500,
				'error_type' => 'ActionError',
				'note' => $e->getMessage()
			]);
			self::recordException($e);
			api_error(self::userSafeMessage($e, 'Unable to build the form definition.'), 'ActionError', 500);
		}

		if ($user_id) {
			SessionControl::get_instance()->clear_api_user();
		}

		RequestLogger::log('api', 'form ' . $action_label, true, [
			'user_id' => $user_id,
			'status_code' => 200
		]);

		api_success($definition, 'Form definition for \'' . $action_label . '\'');
	}
}

?>
