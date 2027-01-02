<?php
/**
 * API v1 Endpoint
 *
 * @version 2.60 - a person added with a staff key may sign in on a site that takes no sign-ups (User::let_in())
 * @version 2.59 - a write to a model the API may not read answers with the row's number alone (api_written_row)
 * @version 2.58 - a linked computer's key is refused outside Drive (ApiAuth::refuseOutsideReach)
 * @version 2.57 - a model with no owner column is listed at its read level only, whatever read rule its rows have
 * @version 2.56 - the borrowed session is given back by SessionControl::set_api_user() itself
 * @version 2.55 - a collection's page must be a whole number from 0, or the answer is a 400
 * @version 2.54 - a caller below a model's write level writes it only for the verbs the model gives its owner ($api_owner_writes)
 * @version 2.53 - the failed-auth limit holds on the sign-in endpoints whatever key headers the request carries
 * @version 2.52 - a person who owes a second factor is held too, less what the security page calls (AccountHold 1.1)
 * @version 2.51 - a public model is read below its read level as the site shows it: its own public rows and listing, less what its page holds back (PublicRows)
 * @version 2.50 - a person who owes a password change or terms is refused 403 AccountHold on their own credential (AccountHold)
 * @version 2.49 - a list's num_results never counts a row the caller was not shown (a model with its own read rule and no owner column)
 * @version 2.48 - a guest action request is metered after its action resolves (ApiLogicEndpoint::meterGuest), so an action may give guests their own budget
 * @version 2.47 - /api/v1/rollout/*: the calls a server being rolled out makes, authenticated by its run token
 *                (ServerRolloutEndpoint, specs/server_rollouts.md D2); a relay is born through it, so the
 *                /api/v1/relay/* birth channel is gone
 * @version 2.46 - {plugin}/{action} of an active sandboxed plugin resolves to its stored descriptor, with no file
 *                included (api_resolve_logic_path()'s third value names the plugin; spec sandboxed_plugin_api_actions)
 * @version 2.45 - a sandboxed plugin's own key on its own models (SandboxRecord::isOwnRequest()) reads and writes them
 *                whatever their API flags and levels, and may set their owner column; for anyone else such a model
 *                is readable only when its file says so and is never written, and DELETE is a soft delete at the
 *                delete level alone (the record check is authenticate_delete(), for every model) (spec
 *                sandboxed_plugin_model_files)
 * @version 2.44 - a collection filter on a column takes a list of values (any of them), at most API_MAX_PAGE
 * @version 2.43 - a sandboxed plugin's key has no budget of its own; its rows are stamped sandbox:{install id}
 *   and stay out of the loopback address's count (spec sandboxed_plugin_public_pages D3)
 * @version 2.42 - a collection filter value the database refuses for its column (a bad date, text for a
 *   number) answers 400, not a server error
 * @version 2.41 - a record or collection URL looks up the one model it names (LibraryFunctions::api_model_class())
 *   instead of reading every model file on each request
 * @version 2.40 - as the viewer, a row by id only when its owner column is the viewer's (reviewer2 J2)
 * @version 2.39 - a sandboxed plugin's own-rows request: the relay's viewer header makes it act as that member
 *   at level 0, admitted by the plugin's own-rows grants only (design 8)
 * @version 2.38 - a sandboxed plugin's key is metered by plugin (its own api_rate_limit_* budget), its rows
 *   left out of the loopback address's count (reviewer2 E4)
 * @version 2.37 - a collection read refuses a filter or sort on a column no API answer shows
 * @version 2.36 - api_error() is declared never
 * @version 2.35 - /api/v1/csp-report: the strict script policy's report channel, its own bucket
 * @version 2.34
 * @changelog 2.34 - A logic action's refusal may name its HTTP status (data.http_status, 400-599) in place
 *   of 422; the read budget's pause on a program's credential is 429 (mail_access_hardening WP2)
 * @changelog 2.33 - A session key is not held to the failed-auth limit: it guessed nothing
 * @changelog 2.32 - the HTTPS requirement believes X-Forwarded-Proto only from a proxy we know
 *   (LibraryFunctions::isSecure()).
 * @changelog 2.31 - Every route family past the action dispatch runs as its caller
 *   (set_api_user), so the model write-path check sees them; a list's owner scope and its
 *   staff-only refusal read the model's read level (spec declared_permissions 3.2), and the
 *   owner column is the model's own (access_owner_column()). Acting as the caller makes those families
 *   an API context (SessionControl::is_api_context()), as actions already were: the account-standing
 *   check is ApiAuth's, and a password change through PUT /User ends the caller's other sessions as
 *   one made through an action does.
 * @changelog 2.30 - A person's budget is kept per kind of credential: their browser
 *   (api_session_rate_limit_*), their devices together (api_device_rate_limit_requests) and their
 *   app credentials together (ApiAuth::APP_REQUEST_LIMIT at least). A desktop's first sync of a
 *   large folder slows that sync and no longer locks its person out of the site.
 * @changelog 2.29 - A keyed action request is metered after authentication: a session key
 *   (a person's own device: a linked desktop, a phone app) on that person's own budget,
 *   like their browser, any other key on the address as before. Several people's
 *   devices behind one address are several callers. A session key is metered per person on every
 *   route, not only on actions. A key request is a public AND a secret key
 *   header, as ApiAuth reads it; a request with no user (the anonymous principal) is metered by
 *   address whatever its headers. The address count leaves out per-person traffic
 *   (RequestLogger::address_rate_limit_state), so a person's devices never fill it.
 * @changelog 2.28 - A collection read answers with at most API_MAX_PAGE (200) rows; numperpage above it
 *   reads as 200.
 * @changelog 2.27 - A record create or update takes its fields from a JSON object body (Content-Type
 *   application/json) as the actions do; form fields and the query string still work.
 * @changelog 2.26 - A member's list request on a model only staff can read (not public, no owner
 *   column, SystemBase's own read rule) is refused before it is counted: num_results answered for
 *   rows the member could not see.
 * @changelog 2.25 - A scoped key may name models ('Event:read'): the record endpoints pass their
 *   model and verb to ApiAuth::authorize(), and ApiAuth::refuseScopedKeyOutsideItsScope() lets
 *   such a key reach the models it names. The GET actions listing reads
 *   ApiLogicEndpoint::actionCatalog().
 * @changelog 2.24 - An app-shaped request (the app-access headers on an action) is metered per
 *   person after authentication and its failed sign-ins counted in app_access_auth; the
 *   headers switch no limiter off on any other route family. An app credential (one purpose, AppAccess) is refused on every route
 *   family but action dispatch (ApiAuth::refuseAppCredentialOutsideActions()).
 * @changelog 2.23 - Backup broker (/api/v1/broker/*): a Managed node's backup run asks for signed links with its
 *   run token, dispatched before key authentication (BrokerEndpoint).
 * @changelog 2.22 - The agent channel's limit is checked by the endpoint, per node for what a
 *   node's signature proves and per address for the rest, not here per address for everything.
 * @changelog 2.21 - api_error() and a logic action's error envelope carry
 *   `error_ref` ({id, hash, report_url}) when an error was recorded on this
 *   request (ErrorReference).
 * @changelog 2.20 - A scoped machine key is refused on every route family but
 *   action dispatch (ApiAuth::refuseScopedKeyOutsideActions()).
 * @changelog 2.19 - Sessioned actions dispatch before the CRUD model list is
 *   assembled. Assembling it loads every model class on the platform, ~180 ms
 *   a call that no action ever used; a page mounting with five calls in
 *   flight paid it five times over on one CPU.
 * @changelog 2.18 - Rate limits: a signed-in browser session is metered per USER
 *   (api_session_rate_limit_*), after authentication, instead of sharing the
 *   per-address bucket with keyless and key traffic — a person's own reader,
 *   the vault beacon and its background drains no longer spend the budget that
 *   guards against strangers, and several people behind one address are not
 *   one caller. Every 429 now says what was counted, the limit, and how long
 *   until the next request is accepted (Retry-After + data.retry_after_seconds).
 * @changelog 2.17 - Agent channel (/api/v1/agent/*): the server manager's node
 *   agent claims primitive jobs and posts results over an outbound HTTPS poll,
 *   authenticated by an Ed25519 keypair the node generated and kept. Its own
 *   rate-limit bucket; dispatched before key authentication because its
 *   credential is not an API key. See AgentChannelEndpoint.
 * @version 2.16
 * @changelog 2.16 - a collection GET includes a locked sealed row with its
 *   sealed fields masked and content_locked set (export_for_api_locked),
 *   instead of silently omitting it from a list presented as complete.
 * @changelog 2.15 - a sealed record nobody present can open answers 423
 *   VaultLocked on the single-object CRUD read, not a generic 400: the record
 *   exists and the caller may read it, so "unlock and retry" is actionable
 *   where "something went wrong" is not.
 * @changelog 2.13 - Drive chunk transport logs its OUTCOME: the api_upload
 *   request-log row is written by DriveUploadTransport's response helpers
 *   (success on 2xx, failure with status code otherwise) instead of a
 *   pre-dispatch success stamp here. Rate-limit counting is unchanged.
 * @changelog 2.12 - Descriptor consumption: action discovery and the action/
 *   form endpoints resolve metadata from _logic_descriptor() first with
 *   _logic_api() as the legacy fallback; discovery exposes each action's
 *   typed input schema; descriptor-declared input is validated at the action
 *   boundary (DescriptorValidator, 422 ValidationError on hard failure).
 * @changelog 2.11 - App platform endpoints (/api/v1/app/*, ApiAppEndpoint) and
 *   auth/web_session (ApiAuthEndpoint): the navigation routing table and the
 *   web-session bridge consumed by native apps. See docs/mobile_apps.md.
 * @changelog 2.10 - Idempotent writes (specs/implemented/api_contract_and_idempotency.md
 *   § Change 2): authenticated action requests may carry an Idempotency-Key
 *   header — dedup/replay/conflict handled in ApiLogicEndpoint against the
 *   aik_api_idempotency_keys table; header added to the CORS allow-list.
 *   Requests without the header are unchanged.
 * @changelog 2.9 - Contract freeze (specs/implemented/api_contract_and_idempotency.md § Change 1):
 *   error envelope always carries an object `data` (was '' from api_error), the
 *   `error` string is the message itself (dropped the 'Error: ' prefix), and
 *   collection pagination fields (num_results, page, numperpage) are integers.
 *   The pinned contract lives in docs/api.md § Contract.
 * @changelog 2.8 - Browser-session credential: keyless requests carrying a
 *   logged-in web session cookie + X-Joinery-Csrf header authenticate as that
 *   user (ApiAuth::authenticateBrowserSession). Key headers take precedence;
 *   anonymous keyless requests fail exactly as before.
 * @changelog 2.7 - Authentication chain extracted to ApiAuth::authenticate();
 *   the front controller now resolves the principal in one call. Authorization
 *   (former ApiAuthGate) folded into ApiAuth::authorize(); CRUD verbs call it
 *   with a capability. Behavior unchanged (see ApiAuth).
 * @changelog 2.6 - Authorization unified through a single gate: the five CRUD
 *   verb gates declare a capability (read/write/delete) instead of inlining the
 *   apk_permission comparison; behavior is unchanged.
 * @changelog 2.5 - Plugin-aware actions: {plugin}/{action} names resolve via
 *   api_resolve_logic_path(); discovery lists active plugins' actions under
 *   their namespaced names
 * @changelog 2.4 - User session keys: /auth/* endpoints, pre-auth dispatch of
 *   sessionless actions, client version handshake (426 UpgradeRequired),
 *   last-used tracking, key type stamped onto request logs
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

$settings = Globalvars::get_instance();
require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));

// Track request start time for response_ms logging
$api_start_time = microtime(true);

/**
 * Send a JSON error response and exit.
 */
/** The most rows one collection read answers with. */
const API_MAX_PAGE = 200;

function api_error($message, $error_type = 'TransactionError', $status_code = 400, $data = array()): never {
	header("Content-Type: application/json");
	http_response_code($status_code);
	$envelope = array(
		'api_version' => '1.0',
		'errortype' => $error_type,
		'error' => $message,
		'data' => $data ? $data : new stdClass()
	);
	// An error recorded on this request is what the caller can report.
	$ref = ErrorReference::forEnvelope();
	if ($ref !== null) {
		$envelope['error_ref'] = $ref;
	}
	echo json_encode($envelope) . PHP_EOL;
	exit;
}

/**
 * Refuse a request that is over a rate limit, and say so usefully: who was
 * counted, how many in what window, the limit, and when the next request will
 * be accepted. Sets Retry-After and carries the same numbers in data so a
 * client can wait the right amount instead of guessing.
 *
 * @param array  $state  RequestLogger::rate_limit_state() result
 * @param string $who    'This address', 'Your account', 'This agent', ...
 * @param int    $limit  requests allowed per window
 * @param int    $window window length in seconds
 * @param string $what   what was counted, e.g. 'API requests', 'failed sign-in attempts'
 */
function api_rate_limited(array $state, $who, $limit, $window, $what = 'API requests') {
	$span = function ($seconds) {
		$seconds = max(1, intval($seconds));
		if ($seconds < 90) { return $seconds . ' second' . ($seconds === 1 ? '' : 's'); }
		if ($seconds < 5400) { $m = (int)ceil($seconds / 60); return $m . ' minute' . ($m === 1 ? '' : 's'); }
		$h = round($seconds / 3600, 1); return ($h == (int)$h ? (int)$h : $h) . ' hour' . ($h == 1 ? '' : 's');
	};
	$retry = intval($state['retry_after'] ?? 60);
	header('Retry-After: ' . $retry);
	api_error($who . ' has made ' . number_format(intval($state['count'] ?? $limit)) . ' ' . $what
		. ' in the last ' . $span($window) . '; the limit is ' . number_format($limit)
		. '. Nothing is wrong — try again in ' . $span($retry) . '.',
		'RateLimitError', 429, array(
			'limit' => intval($limit),
			'window_seconds' => intval($window),
			'count' => intval($state['count'] ?? 0),
			'retry_after_seconds' => $retry,
		));
}

/**
 * Things the caller's account should know whatever it asked, carried as
 * 'notices' on every answer to that person's own credential: name => details.
 * Today one: recovery_pending, while a DNS account recovery of the account is
 * waiting (DnsRecoveryNotice::pendingFor()), so an app can show it and offer
 * Cancel (action dns_recovery_status). Called with an array to add; returns
 * what has been added.
 */
function api_notices(?array $add = null): array {
	static $notices = array();
	if ($add !== null) {
		$notices = array_merge($notices, $add);
	}
	return $notices;
}

/**
 * Send a JSON success response and exit.
 */
function api_success($data, $message = '', $status_code = 200, $extra = array()) {
	$response = array(
		'api_version' => '1.0',
		'success_message' => $message,
		'data' => $data
	);
	if ($extra) {
		$response = array_merge($response, $extra);
	}
	if (api_notices()) {
		$response['notices'] = api_notices();
	}
	header("Content-Type: application/json");
	http_response_code($status_code);
	echo json_encode($response) . PHP_EOL;
	exit;
}

/**
 * Convert a LogicResult to an API JSON response.
 *
 * @param LogicResult $result
 * @param string $action_name
 * @return array ['response' => array, 'status_code' => int]
 */
function api_translate_logic_result($result, $action_name) {
	if ($result->error) {
		$response = array(
			'api_version' => '1.0',
			'errortype' => !empty($result->validation_errors) ? 'ValidationError' : 'ActionError',
			'error' => $result->error,
			'data' => $result->data ?: new stdClass()
		);

		if (!empty($result->validation_errors)) {
			$response['validation_errors'] = $result->validation_errors;
		}

		// An error recorded on this request (an exception the action threw)
		// is what the caller can report.
		$ref = ErrorReference::forEnvelope();
		if ($ref !== null) {
			$response['error_ref'] = $ref;
		}

		// An action may name the status its refusal carries: a read budget's
		// pause on a program's credential is 429 with Retry-After (the transport
		// limit's contract, MailReadBudget::refusal()), so the mail gateway
		// backs the program off instead of reporting a failed request.
		$status = 422;
		if (is_array($result->data) && isset($result->data['http_status'])) {
			$named = intval($result->data['http_status']);
			if ($named >= 400 && $named <= 599) {
				$status = $named;
			}
		}
		return array('response' => $response, 'status_code' => $status);
	}

	$response = array(
		'api_version' => '1.0',
		'success_message' => 'Action \'' . $action_name . '\' completed successfully.',
		'data' => $result->data ?: new stdClass()
	);

	if ($result->redirect) {
		$response['redirect'] = $result->redirect;
	}
	if (api_notices()) {
		$response['notices'] = api_notices();
	}

	return array('response' => $response, 'status_code' => 200);
}

/**
 * Resolve the path segments after /api/v1/{action|form}/ to a logic file,
 * require it, and return naming metadata. Used by ApiLogicEndpoint (both the
 * action and form faces). Exits via api_error() on any failure.
 *
 * Two name forms:
 *   - {action}            core action; resolves through the theme chain
 *                         (theme -> base logic/), exactly as views do
 *   - {plugin}/{action}   plugin action; resolves directly to
 *                         plugins/{plugin}/logic/{action}_logic.php for
 *                         active plugins only. No theme chain - themes do
 *                         not override plugin logic.
 *
 * An inactive or unknown plugin produces the same 404 as a missing action,
 * so responses do not reveal which plugins are installed.
 *
 * @param array $url_segments ['api', 'v1', '{action|form}', '{name}'] or
 *                            ['api', 'v1', '{action|form}', '{plugin}', '{action}']
 * @param string $noun 'action' or 'form' - used in error messages
 * A sandboxed plugin's action ({plugin}/{action} of an active sandboxed
 * plugin with that stored descriptor, SandboxActions::lookup()) resolves
 * with no file: the site never includes a sandboxed plugin's code. The
 * third value names the plugin, and the caller takes the descriptor and the
 * call from SandboxActions.
 *
 * @return array [$action_label, $action_name, $sandboxed_plugin]
 *   $action_label - full name for logs/messages ('{plugin}/{action}' or '{action}')
 *   $action_name  - bare action name; logic functions are named from it
 *   $sandboxed_plugin - the sandboxed plugin whose action it is, else null
 */
function api_resolve_logic_path($url_segments, $noun) {
	if (empty($url_segments[3])) {
		api_error(ucfirst($noun) . ' name required', 'ActionError', 400);
	}

	$plugin_name = NULL;
	if (!empty($url_segments[4])) {
		$plugin_name = strtolower($url_segments[3]);
		$action_name = strtolower($url_segments[4]);
	} else {
		$action_name = strtolower($url_segments[3]);
	}

	// Validate each segment (security: prevent path traversal)
	if (!preg_match('/^[a-z0-9_]+$/', $action_name)
		|| ($plugin_name !== NULL && !preg_match('/^[a-z0-9_]+$/', $plugin_name))) {
		api_error('Invalid ' . $noun . ' name', 'ActionError', 400);
	}

	$action_label = ($plugin_name !== NULL) ? $plugin_name . '/' . $action_name : $action_name;

	if ($plugin_name !== NULL) {
		if (!PluginHelper::isPluginActive($plugin_name)) {
			// Never a native plugin's (isPluginActive() knows no sandboxed one),
			// and the same 404 for a sandboxed plugin or action not here.
			if (SandboxActions::lookup($plugin_name, $action_name) !== null) {
				return array($action_label, $action_name, $plugin_name);
			}
			api_error('Unknown ' . $noun . ': ' . $action_label, 'ActionError', 404);
		}
		$logic_filepath = PathHelper::getIncludePath(
			'plugins/' . $plugin_name . '/logic/' . $action_name . '_logic.php');
	} else {
		try {
			$logic_filepath = PathHelper::getThemeFilePath($action_name . '_logic.php', 'logic');
		} catch (Exception $e) {
			api_error('Unknown ' . $noun . ': ' . $action_label, 'ActionError', 404);
		}
	}

	if (!file_exists($logic_filepath)) {
		api_error('Unknown ' . $noun . ': ' . $action_label, 'ActionError', 404);
	}

	require_once($logic_filepath);

	return array($action_label, $action_name, NULL);
}

/**
 * Layer 1 helper — read a model's API exposure flag safely. Every model inherits
 * the SystemBase `false` default, so a class predating the property is simply not
 * exposed. $prop is 'api_readable' or 'api_writable'.
 */
function api_flag($class_name, $prop, $method = null) {
	// A sandboxed plugin's model (spec sandboxed_plugin_model_files D3): its
	// own key reaches it whatever its flags; for anyone else it is read when
	// its file says so, never created or changed, and deleted by staff (a
	// soft delete, so only a model that keeps deleted rows).
	if (is_subclass_of($class_name, 'SandboxRecord')) {
		if ($class_name::isOwnRequest()) {
			return true;
		}
		if ($prop === 'api_writable') {
			return $method === 'delete' && $class_name::hasSoftDelete();
		}
	}
	return (bool) $class_name::${$prop};
}

/** Whether the request is a sandboxed plugin's own, on one of its own models. */
function api_sandbox_own($class_name) {
	return is_subclass_of($class_name, 'SandboxRecord') && $class_name::isOwnRequest();
}

/**
 * Whether the API reads this model as the site shows it to a visitor: it is
 * marked public AND says which of its rows are (PublicRows). A model marked
 * public that does not say is read as any other model is, at its read level.
 */
function api_public_rows($class_name) {
	return (bool)$class_name::$api_public_read && PublicRows::declared($class_name);
}

/** Whether the caller is below the level that reads every row of the model. */
function api_below_read_level($class_name, $auth_data) {
	return !Access::allows($class_name::access_level('read'), (int)$auth_data['current_user_permission']);
}

/**
 * A row as the API sends it to this caller: what its page holds back from
 * them (PublicRows::heldBack()) is replaced, and tier_locked is set where a
 * subscription tier is the reason, as the page shows an offer in place of the
 * body.
 */
function api_export_row($object) {
	return api_hold_back($object, $object->export_for_api());
}

/**
 * What a write answers with: the row as a read gives it where the API may read
 * the model, and its number alone where it may not.
 */
function api_written_row($object, $class_name) {
	return api_flag($class_name, 'api_readable') ? api_export_row($object) : array($class_name::$pkey_column => (int)$object->key);
}

/** api_export_row() over a row already exported (the sealed-content form too). */
function api_hold_back($object, array $data) {
	$held = PublicRows::heldBack($object, SessionControl::get_instance());
	foreach ($held['fields'] as $field => $value) {
		if (array_key_exists($field, $data)) {
			$data[$field] = $value;
		}
	}
	if ($held['tier_locked']) {
		$data['tier_locked'] = true;
	}
	return $data;
}

/**
 * The conventional owner column for a model ({prefix}_usr_user_id), or null if the
 * model has no such column. Used for owner-stamping (POST), owner-column dropping
 * (writes), and owner-scoping the collection query.
 */
function api_owner_column($class_name) {
	return $class_name::access_owner_column();
}

/**
 * A record write's fields: a JSON object body when the request sends one
 * (Content-Type application/json, as the actions take theirs and as a
 * sandboxed plugin's API door sends), otherwise $fallback: the form fields of
 * a create, the query string of an update.
 */
function api_record_write_fields(array $fallback) {
	$type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
	if (strpos($type, 'application/json') === 0) {
		$body = json_decode((string)file_get_contents('php://input'), true);
		if (is_array($body) && ($body === array() || array_keys($body) !== range(0, count($body) - 1))) {
			return $body;
		}
	}
	return $fallback;
}

/**
 * Layer 3 (write) boundary sanitize — runs on the input map BEFORE it reaches any
 * create/update path (CreateNew() or the raw set-loop), so the write floor cannot be
 * bypassed by a model defining its own factory. Drops unwritable fields (credential
 * pattern + $api_unwritable_fields) and the owner column (never reassignable via CRUD).
 */
function api_sanitize_write_input(array $input, $class_name, $is_update, $auth_data) {
	// An owner below the model's write level sets only the columns the model
	// calls theirs, where it names any ($api_owner_writable_fields).
	$owner_fields = null;
	if ($class_name::$api_owner_writable_fields !== null && !api_sandbox_own($class_name)
			&& !Access::allows($class_name::access_level('write'), (int)($auth_data['current_user_permission'] ?? 0))) {
		$owner_fields = $class_name::$api_owner_writable_fields;
	}
	$owner_col = api_owner_column($class_name);
	// A sandboxed plugin saves its own rows for the member in front of it,
	// as first-party code does in process: its own request may set the owner.
	if (api_sandbox_own($class_name)) {
		$owner_col = null;
	}
	$clean = array();
	foreach ($input as $key => $value) {
		if ($class_name::is_unwritable_field($key)) continue;
		if ($is_update && in_array($key, $class_name::$api_create_only_fields, true)) continue;
		if ($owner_col !== null && $key === $owner_col) continue;
		if ($owner_fields !== null && !in_array($key, $owner_fields, true)) continue;
		$clean[$key] = $value;
	}
	return $clean;
}

/**
 * Who may write a model through the record endpoints at all, asked before any
 * row is read or made: a caller at the model's write level, or the row's owner
 * for a verb the model names ($api_owner_writes). Owning a row is not by
 * itself standing to make or change it here: a membership, an order or a
 * registration belongs to its person and is still not theirs to write.
 */
function api_require_write_standing($class_name, $verb, $auth_data) {
	if (api_sandbox_own($class_name)
			|| Access::allows($class_name::access_level('write'), (int)$auth_data['current_user_permission'])
			|| in_array($verb, $class_name::$api_owner_writes, true)) {
		return;
	}
	api_error(ucfirst($verb) . ' ' . $class_name . ' needs level ' . $class_name::access_level('write'), 'AuthenticationError', 403);
}

/**
 * Layer 2 row-scope gate. The per-record hooks are throw-to-deny; this also treats an
 * explicit `false` return as denial (§4.3 safety net) without tripping on the void/null
 * return of the normal hooks. $method is 'authenticate_read' or 'authenticate_write'.
 */
function api_authorize_row($object, $method, $auth_data) {
	if ($object->$method($auth_data) === false) {
		throw new SystemAuthenticationError('Authorization denied.');
	}
}

/**
 * Set a field a caller named, when the model declares it. Any other name is
 * passed over, as it is stored nowhere: SystemBase::set() logs one, and what a
 * caller names must not fill the log.
 */
function api_set_declared($object, string $key, $value): void {
	if (array_key_exists($key, $object::$field_specifications)) {
		$object->set($key, $value);
	}
}

/**
 * Answer a record request that failed. The model's own refusal keeps its words
 * and a value the database refused gets one fixed sentence, both 400
 * (ErrorStatus::callerMessage()); a fault is thrown on, so ApiErrorHandler
 * records it and answers 500 with an error_ref. The request log's note takes
 * the sentence that was answered, since the agent can send that note off the
 * machine.
 */
function api_record_failed(Throwable $e, string $doing, string $request, $api_user): never {
	if ($e instanceof VaultLockedException) {
		// The record exists and the caller may read it — its content is
		// sealed and nobody who can open it is present. That is a different
		// answer from "broken", and a client can act on it: prompt to
		// unlock, then retry. Never the ciphertext, and never a 200.
		RequestLogger::log('api', $request, false, [
			'user_id' => $api_user->key,
			'status_code' => 423,
			'error_type' => 'VaultLocked',
		]);
		api_error('That content is sealed. Unlock your vault to read it.', 'VaultLocked', 423);
	}
	$told = ErrorStatus::callerMessage($e);
	RequestLogger::log('api', $request, false, [
		'user_id' => $api_user->key,
		'status_code' => $told === null ? 500 : 400,
		'error_type' => $told === null ? 'ServerError' : 'TransactionError',
		'note' => $told ?? get_class($e),
	]);
	if ($told === null) {
		throw $e;
	}
	api_error('Unable to ' . $doing . ' object (' . $told . ')', 'TransactionError', 400);
}

// Security headers
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: no-referrer");

// CORS headers
$allowed_origins = $settings->get_setting('api_allowed_origins');
if ($allowed_origins && isset($_SERVER['HTTP_ORIGIN'])) {
	$origin = $_SERVER['HTTP_ORIGIN'];
	$allowed_list = array_map('trim', explode(',', $allowed_origins));
	if (in_array($origin, $allowed_list)) {
		header("Access-Control-Allow-Origin: " . $origin);
		header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE");
		header("Access-Control-Allow-Headers: public_key, secret_key, public-key, secret-key, client-app, client-version, Idempotency-Key, Content-Type");
		header("Access-Control-Max-Age: 86400");
	}
}

// Handle preflight OPTIONS requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
	http_response_code(204);
	exit;
}

// Enforce HTTPS (check both direct HTTPS and reverse proxy headers).
// Read as a yes/no setting, the way every other toggle is read — an unset
// value therefore still requires HTTPS.
if ((string)$settings->get_setting('api_require_https', false, true) !== '0') {
	// A proxy's X-Forwarded-Proto counts only from a proxy we know (isSecure()).
	$is_https = LibraryFunctions::isSecure();
	if (!$is_https) {
		api_error('API requires HTTPS. Please use https:// instead of http://', 'SecurityError', 426);
	}
}

// Agent channel (/api/v1/agent/*): the node-posture job source of the server
// manager's agent (specs/agent_on_node_architecture.md §3.1). Dispatched here —
// before the general API rate limiter — because it is machine traffic with its
// own profile: a fleet of nodes polling from one NAT'd address, or a
// multi-tenant host's sites on one box, would otherwise exhaust a per-IP
// budget sized for human clients and go silent, which is exactly the failure
// the channel exists to make visible. The endpoint meters itself instead, per
// node for what a node's signature proves and per address for the rest
// (AgentChannelEndpoint::dispatchPreAuth), so abnormal agent volume is still
// bounded and still legible (§3.5.6, reads are loud).
//
// Its credential is not an API key: the node signs with a keypair it generated
// and kept, and this plane holds only the public half. So it authenticates
// itself, before the key-header requirement below.
if (strtolower(explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[2] ?? '') === 'agent') {
	if (!class_exists('AgentChannelEndpoint')) {
		// The server_manager plugin is absent or inactive, so this route does
		// not exist here. Indistinguishable from any other unknown path.
		api_error('Not found', 'ActionError', 404);
	}
	AgentChannelEndpoint::dispatchPreAuth(explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/')));
	// dispatchPreAuth() always exits.
}

// Server rollout channel (/api/v1/rollout/*): a server a rollout creates
// fetches what its first-boot script needs and posts its report here
// (specs/server_rollouts.md D2). Its credential is the run's one-time token,
// never an API key, so it authenticates itself before the key-header
// requirement below. Core: a relay rolls out on a site with no Server
// Manager. Metered in its own bucket by the endpoint.
if (strtolower(explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[2] ?? '') === 'rollout') {
	ServerRolloutEndpoint::dispatchPreAuth(explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/')));
	// dispatchPreAuth() always exits.
}

// Backup broker (/api/v1/broker/*): a Managed node's backup run asks the
// management node for signed links (specs/storage_targets.md WP5). Its
// credential is the run's own token, minted when the node's agent claimed the
// job, never an API key, so like the relay channel it authenticates itself
// before the key-header requirement below. Present only where the
// server_manager plugin is active; metered in its own bucket by the endpoint.
if (strtolower(explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[2] ?? '') === 'broker') {
	if (!class_exists('BrokerEndpoint')) {
		api_error('Not found', 'ActionError', 404);
	}
	BrokerEndpoint::dispatchPreAuth(explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/')));
	// dispatchPreAuth() always exits.
}

// Strict script policy reports (/api/v1/csp-report): a browser posts what the
// strict policy refused, with no sign-in and no CSRF header
// (specs/strict_script_policy.md WP2). One report per refused item, so they go
// to their own bucket here, before the general limiter: an operator browsing
// in report mode would otherwise spend the address's budget that sign-up and
// password reset share. CspReport keeps little from each.
if (strtolower(explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[2] ?? '') === 'csp-report') {
	CspReport::dispatchPreAuth();
	// dispatchPreAuth() always exits.
}

// HTTP header names are case-insensitive (RFC 7230). Clients such as Go's
// net/http canonicalize `public_key` → `Public_key` on HTTP/1.1, where case is
// preserved on the wire. Additionally, CGI/FastCGI transports collapse `-`
// and `_` into one namespace (HTTP_PUBLIC_KEY) — and Apache→FPM silently
// DROPS header names containing underscores, so clients behind such stacks
// must send `public-key`/`secret-key`. Normalize to lowercase with
// underscores so both spellings authenticate identically.
$headers = array();
foreach (getallheaders() as $header_name => $header_value) {
	$headers[str_replace('-', '_', strtolower($header_name))] = $header_value;
}

// Rate limiting: general API requests (configurable, default 1000/hour per IP).
//
// A request shaped like the browser-session credential — no key headers, a
// session cookie, an X-Joinery-Csrf header — is NOT metered here. It is
// metered per user once it has authenticated (below), because the address
// bucket exists to bound strangers and machines, and a person reading their
// own mail is neither: the reader, the vault beacon and its background drains
// all come from one browser, and several people behind one address are
// several callers. A browser-shaped request that fails to authenticate is
// bounded by the failed-auth limiter like any other bad credential.
$api_rate_limit = (int)($settings->get_setting('api_rate_limit_requests') ?: 1000);
$api_rate_window = (int)($settings->get_setting('api_rate_limit_window') ?: 3600);
$browser_shaped = empty($headers['public_key']) && empty($headers['secret_key'])
	&& !empty($_COOKIE[session_name()]) && isset($headers['x_joinery_csrf']);
// An app credential (a mail app through the mail gateway) is metered per
// person after authentication, like a browser session: one person's mail
// program syncing a large mailbox must not spend the budget that guards the
// address against strangers, and is not a stranger's flood. Its failed
// sign-ins have their own bucket (ApiAuth, app_access_auth).
// Only an ACTION request can be app-shaped: every other route family is
// dispatched before authentication (auth/login, forms) or refused to an app
// credential after it, so the header must never switch a limiter off there.
// A sessionless action is refused an app credential before it runs
// (ApiLogicEndpoint::dispatchActionPreAuth()), so every request exempted here
// reaches ApiAuth::authenticate() and its own app_access_auth bucket. (A
// request with the header for an action that does not exist, or one switched
// off, is answered before that, unmetered: a stateless refusal, cheap to give.)
$action_route = strtolower(explode('/', trim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[2] ?? '') === 'action';
$app_shaped = isset($headers['x_joinery_app_secret']) && $action_route;
// A keyed ACTION request is metered once its key has authenticated (below):
// a person's own device -- a linked desktop, a phone app -- signs in with a
// session key and is metered per person, like their browser, so several
// people's devices behind one address are several callers; any other key
// stays on the address. Action only, for the reason above. A bad key never
// gets that far: it fails authentication, which the failed-auth limiter
// counts by address. A key request is both key headers, the test ApiAuth
// itself makes: a public key alone authenticates as a browser or a guest,
// which the branch below meters by address. A keyed request refused before
// authentication (an unknown action, a wrong method, an action switched off)
// is answered unmetered, like an app-shaped one: a stateless refusal, cheap
// to give.
$key_shaped = $action_route && !empty($headers['public_key']) && !empty($headers['secret_key']);
if (!$browser_shaped && !$app_shaped && !$key_shaped) {
	$api_state = RequestLogger::address_rate_limit_state('api', $api_rate_limit, $api_rate_window);
	if (!$api_state['allowed']) {
		api_rate_limited($api_state, 'This address', $api_rate_limit, $api_rate_window);
	}
}

// Rate limiting: failed auth attempts (configurable, default 10 failures per 15 min per IP)
$api_auth_rate_limit = (int)($settings->get_setting('api_auth_rate_limit_requests') ?: 10);
$api_auth_rate_window = (int)($settings->get_setting('api_auth_rate_limit_window') ?: 900);
// An app credential's failed sign-ins have their own bucket (ApiAuth,
// app_access_auth), counted per the program's network and per username; its
// requests all arrive from the gateway's loopback address, which this
// per-address bucket would share with every other loopback caller.
// A session key cannot be guessed, and one device's revoked key must not lock
// out the working devices at its address (ApiAuth::isSessionKeyShaped).
// The sign-in endpoints answer before any key is read, so a key in the
// headers there proves nothing and switches nothing off: a guesser would only
// have to send one.
$path_parts = explode('/', trim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
$signing_in = strtolower($path_parts[2] ?? '') === 'auth'
	&& in_array(strtolower($path_parts[3] ?? ''), ApiAuthEndpoint::PRE_AUTH_ENDPOINTS, true);
$api_auth_state = (!$signing_in && ($app_shaped || ApiAuth::isSessionKeyShaped($headers))) ? array('allowed' => true)
	: RequestLogger::rate_limit_state('api_auth', $api_auth_rate_limit, $api_auth_rate_window, false);
if (!$api_auth_state['allowed']) {
	api_rate_limited($api_auth_state, 'This address', $api_auth_rate_limit, $api_auth_rate_window,
		'failed sign-in attempts');
}

// Client version handshake: apps send client_app + client_version on every
// request. If the named app has a configured minimum and the request's version
// is below it (or missing), respond 426 — the client renders this as a
// blocking upgrade screen. Requests without client headers are unaffected.
$min_client_versions_json = $settings->get_setting('api_min_client_versions');
$client_app = isset($headers['client_app']) ? trim($headers['client_app']) : '';
if ($client_app !== '' && $min_client_versions_json) {
	$min_client_versions = json_decode($min_client_versions_json, true);
	if (is_array($min_client_versions) && isset($min_client_versions[$client_app])) {
		$client_version = isset($headers['client_version']) ? trim($headers['client_version']) : '';
		if ($client_version === ''
			|| version_compare($client_version, $min_client_versions[$client_app], '<')) {
			api_error('A newer version of this app is required. Please update it from the app store.',
				'UpgradeRequired', 426);
		}
	}
}

$request_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$url_segments = explode('/', trim($request_path, '/'));
// URL: /api/v1/{Entity}/{Id} → segments: ['api', 'v1', 'Entity', 'Id']

// Form definition endpoint: GET /api/v1/form/{action_name}
// Sessionless forms (requires_session => false) are served here, before the
// key-header requirement — a first-launch client has no credentials yet.
// Sessioned forms fall through to authentication and are dispatched again
// after $api_user resolves.
if (strtolower($url_segments[2] ?? '') === 'form') {
	require_once(PathHelper::getIncludePath('includes/ApiLogicEndpoint.php'));
	ApiLogicEndpoint::dispatchFormPreAuth($url_segments);
	// Returns only when the form requires a session.
}

// Auth endpoints: /api/v1/auth/*. login is the unauthenticated entry point and
// is handled (exits) here; session/logout fall through to key authentication.
if (strtolower($url_segments[2] ?? '') === 'auth') {
	require_once(PathHelper::getIncludePath('includes/ApiAuthEndpoint.php'));
	ApiAuthEndpoint::dispatchPreAuth($url_segments);
	// Returns only for endpoints that require key authentication.
}

// Action endpoint: POST /api/v1/action/{action_name}
// Sessionless actions (requires_session => false: register, password resets)
// execute here, before the key-header requirement. Sessioned actions fall
// through to authentication and are dispatched again after $api_user resolves.
require_once(PathHelper::getIncludePath('includes/ApiLogicEndpoint.php'));
if (strtolower($url_segments[2] ?? '') === 'action') {
	ApiLogicEndpoint::dispatchActionPreAuth($url_segments);
	// Returns only when the action requires a session.
}

// Auth-grade client IP: behind Cloudflare the TCP peer is an edge address, so
// key IP restrictions must check the verified CF-Connecting-IP instead — but
// only when the peer really is a Cloudflare edge (a spoofed header from a
// direct-to-origin request must not defeat the restriction).
$source_ip = SessionControl::get_client_ip(true);
// Authentication: resolve + validate the credential and load its user, or exit
// 4xx. Key headers are the primary credential (full chain: key lookup,
// status/expiry/IP checks, secret verify, user load, failure logging that feeds
// the api_auth rate limiter, key-type stamping, usage tracking). Keyless
// requests may instead authenticate as a logged-in browser session (web session
// cookie + X-Joinery-Csrf header); those principals have api_entry === null.
// Both live in ApiAuth::authenticate().
$principal = ApiAuth::authenticate($headers, $source_ip);
$api_entry = $principal['api_entry'];
$api_user  = $principal['api_user'];
$auth_data = $principal['auth_data'];

// A sandboxed plugin's key: core's relay calls from this machine's loopback
// for every plugin on the site. The key is accepted only from here, and a
// plugin's load is bounded by its run slots, time caps and asks per call
// (SandboxHost, SandboxRunner), so it has no request budget. Its rows are
// stamped with its install's id so the loopback address's count leaves them
// out (RequestLogger::address_rate_limit_state): one plugin's calls cannot
// shut out the rest. The pre-authentication address check above saw none of
// its rows.
$sandbox_plugin = ($api_entry !== null && $api_entry->get('apk_type') === ApiKey::TYPE_MACHINE) ? $api_entry->sandbox_plugin() : null;
// A request a sandboxed plugin makes as the member viewing its page (an
// own-rows grant, design 8): core's relay names the member in a header, the
// key must be the plugin's and the request from this machine, and the
// request then acts as that member at member level, whatever their own
// level, so row checks, list narrowing and the owner stamped on a create are
// theirs. The plugin's own-rows grants alone admit it (ApiAuth::scopeAdmits).
$viewer_header = $_SERVER['HTTP_X_JOINERY_SANDBOX_VIEWER'] ?? null;
if ($viewer_header !== null) {
	$loopback = in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), array('127.0.0.1', '::1'), true);
	if ($sandbox_plugin === null || !$loopback || !ctype_digit((string)$viewer_header)) {
		api_error('A viewer is named only by core, for a sandboxed plugin.', 'AuthenticationError', 403);
	}
	$viewer = new User((int)$viewer_header, TRUE);
	if (!$viewer->key || $viewer->get('usr_delete_time') || $viewer->get('usr_is_disabled')) {
		api_error('The member viewing the page is not an active account.', 'AuthenticationError', 403);
	}
	ApiAuth::$sandbox_viewer = (int)$viewer->key;
	$api_user = $viewer;
	$auth_data = array('current_user_id' => (int)$viewer->key, 'current_user_permission' => 0) + $auth_data;
}
// The plugin a sandboxed key belongs to, for its own models' rules
// (SandboxRecord::isOwnRequest(), which also needs no member named).
SandboxRecord::setRequestingPlugin($sandbox_plugin);
if ($sandbox_plugin !== null) {
	RequestLogger::set_request_key(RequestLogger::SANDBOX_KEY_PREFIX . (PluginInstallIdentity::idOf($sandbox_plugin) ?? ''));
}

// Rate limiting by person, now that the caller has a name. A signed-in person
// has one budget per kind of credential, counted on the rows logged under that
// kind (RequestLogger::person_rate_limit_state), whoever else shares their
// address: their browser (api_session_rate_limit_*, default 5000/hour), their
// devices together (session keys: a linked desktop, a phone app;
// api_device_rate_limit_requests, default 20000/hour) and their app
// credentials together (a mail program; at least ApiAuth::APP_REQUEST_LIMIT).
// Kept apart so a desktop's first sync of a large folder, or a mail program's
// first download of a mailbox, slows itself and never locks its person out of
// the site. Per kind, never per key: another linked device buys no more
// requests. A principal with no user (the anonymous browser principal, a
// guest) is metered by address like any other keyless caller, whatever headers
// it came with; any other key on an action request is metered here by
// address; every other key request was metered by address before
// authentication.
$person_window = (int)($settings->get_setting('api_session_rate_limit_window') ?: 3600);
if ($api_user !== null && ($api_entry === null || $api_entry->is_app_credential() || $api_entry->is_session())) {
	$person_limit = (int)($settings->get_setting('api_session_rate_limit_requests') ?: 5000);
	$person_who = 'Your account';
	if ($api_entry !== null && $api_entry->is_session()) {
		$person_limit = (int)($settings->get_setting('api_device_rate_limit_requests') ?: 20000);
		$person_who = 'Your linked devices';
	} elseif ($api_entry !== null) {
		// A mail program's first sync of a large mailbox downloads it whole,
		// a few dozen messages a request: give it room.
		$person_limit = max($person_limit, ApiAuth::APP_REQUEST_LIMIT);
		$person_who = 'Your mail and app connections';
	}
	$person_state = RequestLogger::person_rate_limit_state('api', $person_limit, $person_window,
		intval($api_user->key), (string)RequestLogger::api_key_type());
	if (!$person_state['allowed']) {
		api_rate_limited($person_state, $person_who, $person_limit, $person_window);
	}
} elseif ($sandbox_plugin === null && $api_user === null && $api_entry === null && $action_route) {
	// A guest's action request is metered once its action is known
	// (ApiLogicEndpoint::meterGuest()): an action may declare a guest budget
	// of its own, which its requests are counted and written under instead.
} elseif ($sandbox_plugin === null && ($api_entry === null || $api_entry->is_app_credential() || $key_shaped)) {
	// No user, or any other key on an action request (which skipped the
	// address check above).
	$api_state = RequestLogger::address_rate_limit_state('api', $api_rate_limit, $api_rate_window);
	if (!$api_state['allowed']) {
		api_rate_limited($api_state, 'This address', $api_rate_limit, $api_rate_window);
	}
}

// The anonymous browser-session principal (valid CSRF proof, no logged-in
// user — api_user === null) may only reach action dispatch, where
// ApiAuth::authorize() enforces the per-action allow_guest contract. Every
// other route family (CRUD verbs, forms, auth, app, management, backups)
// reads $api_user unconditionally and has no guest vocabulary.
if ($api_user === null && strtolower($url_segments[2] ?? '') !== 'action') {
	api_error('Authentication required', 'AuthenticationError', 401);
}

// A linked computer's key reaches Drive and nothing else, whatever the family.
ApiAuth::refuseOutsideReach($api_entry, $url_segments);

// A scoped machine key reaches only what its scope names. Action dispatch
// and the record endpoints check the name in ApiAuth::authorize(); every
// other route family refuses the key here, including the ones that never
// call authorize().
if (strtolower($url_segments[2] ?? '') !== 'action') {
	ApiAuth::refuseScopedKeyOutsideItsScope($api_entry, $url_segments[2] ?? '');
	ApiAuth::refuseAppCredentialOutsideActions($api_entry, strtolower($url_segments[2] ?? ''));
}

// A DNS account recovery waiting on the caller's account rides on every answer
// to their own credential, so an app can show it and offer Cancel.
if ($api_user !== null && $sandbox_plugin === null && ($api_entry === null || $api_entry->is_session())) {
	try {
		$recovery_pending = DnsRecoveryNotice::pendingFor((int)$api_user->key);
		if ($recovery_pending !== null) {
			api_notices(array('recovery_pending' => $recovery_pending));
		}
	} catch (Throwable $e) {
		error_log('apiv1: recovery_pending notice: ' . $e->getMessage());
	}
}

// A person who owes a password change or terms is held on the website to the
// page that settles it; their own credential is held here too (AccountHold),
// so the hold is the same whichever door they use. A machine key, an app
// credential and a sandboxed plugin's request are not a person at a screen.
if ($api_user !== null && $sandbox_plugin === null && ($api_entry === null || $api_entry->is_session())
		&& strtolower((string)($url_segments[2] ?? '')) !== 'auth') {
	$hold = AccountHold::owed($api_user, (int)$auth_data['current_user_permission']);
	if ($hold !== null && !AccountHold::admits($url_segments, $hold['owed'], (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'))) {
		api_error($hold['message'], 'AccountHold', 403, array('owed' => $hold['owed'], 'settle' => $hold['settle']));
	}
}

// Sessioned action endpoint — sessionless actions executed pre-auth above.
// Dispatched before the CRUD surface is assembled: an action never touches
// it, and assembling it means loading every model class on the platform
// (~180 ms per call, paid by each of the several calls a page fires as it
// mounts).
if (strtolower($url_segments[2] ?? '') === 'action' && isset($url_segments[3])) {
	ApiLogicEndpoint::dispatchActionAuthenticated($url_segments, $api_entry, $api_user);
	// dispatchActionAuthenticated() always exits.
}

// Every route family below acts as the caller, as an action's logic does: the
// model write-path check (spec declared_permissions 3.2) then sees who it is
// and the level the request was authorized at.
if ($api_user !== null) {
	SessionControl::get_instance()->set_api_user($api_user->key, $api_entry ? $api_entry->key : null,
		(int)$auth_data['current_user_permission']);
}

// URL segments were parsed above the pre-auth dispatches
$operation = isset($url_segments[2]) ? ucwords($url_segments[2]) : '';
$entity_id = isset($url_segments[3]) ? $url_segments[3] : null;
$request_method = strtolower($_SERVER['REQUEST_METHOD']);

$response = NULL;

// Management API — intercepted before class matching.
// Operation matches "management" (case-insensitive via ucwords above).
if (strtolower($url_segments[2] ?? '') === 'management') {
	require_once(PathHelper::getIncludePath('includes/ManagementApiRouter.php'));
	ManagementApiRouter::dispatch($url_segments, $auth_data, $request_method, $api_entry);
	// dispatch() always exits.
}

// Sessioned form definitions — sessionless ones were served pre-auth above.
if (strtolower($url_segments[2] ?? '') === 'form') {
	ApiLogicEndpoint::dispatchFormAuthenticated($url_segments, $api_entry, $api_user);
	// dispatchFormAuthenticated() always exits.
}

// Key-authenticated auth endpoints (session/logout/web_session) — login exited pre-auth.
if (strtolower($url_segments[2] ?? '') === 'auth') {
	ApiAuthEndpoint::dispatchAuthenticated($url_segments, $api_entry, $api_user);
	// dispatchAuthenticated() always exits.
}

// App platform endpoints (/api/v1/app/*): the navigation routing table native
// apps render as their tab bar and More list. Session-key clients only.
if (strtolower($url_segments[2] ?? '') === 'app') {
	require_once(PathHelper::getIncludePath('includes/ApiAppEndpoint.php'));
	ApiAppEndpoint::dispatchAuthenticated($url_segments, $api_entry, $api_user, $headers);
	// dispatchAuthenticated() always exits.
}

// Drive chunk transport (PUT/GET /api/v1/drive_upload/{token}) — raw-body upload
// that reads its own body and writes its own response. Its own rate-limit bucket keeps a
// multi-GB upload from exhausting the general 1000/hr API budget for other calls.
if (strtolower($url_segments[2] ?? '') === 'drive_upload') {
	$up_limit  = (int)($settings->get_setting('api_upload_rate_limit_requests') ?: 10000);
	$up_window = (int)($settings->get_setting('api_upload_rate_limit_window') ?: 3600);
	$up_state = RequestLogger::rate_limit_state('api_upload', $up_limit, $up_window);
	if (!$up_state['allowed']) {
		api_rate_limited($up_state, 'This address', $up_limit, $up_window, 'upload requests');
	}
	require_once(PathHelper::getIncludePath('includes/DriveUploadTransport.php'));
	DriveUploadTransport::dispatch($url_segments, $auth_data, $request_method, $api_entry);
	// dispatch() always exits, logging the api_upload outcome as it goes.
}

/**
 * As the member viewing a sandboxed plugin's page (ApiAuth::$sandbox_viewer),
 * a row by id is answered only when it is that member's by its owner column,
 * whatever wider rule the model's own read check has (a board's viewers, a
 * forum's readers): an own-rows grant means rows the member owns.
 */
function api_refuse_unless_viewer_owns($object, $class_name) {
	if (ApiAuth::$sandbox_viewer === null) {
		return;
	}
	$owner = api_owner_column($class_name);
	if ($owner === null || !$object->key || (int)$object->get($owner) !== (int)ApiAuth::$sandbox_viewer) {
		api_error('Not found', 'NotFound', 404);
	}
}

// The one model the URL names, then the Layer 1 exposure opt-in. api_model_class() answers
// exactly as discover_model_classes() over core and the active plugins would, for that one
// name, without reading every model file. An unexposed class is indistinguishable from a
// nonexistent one (404).
$record_class = LibraryFunctions::api_model_class($operation);
$collection_class = $record_class === null ? LibraryFunctions::api_model_class(substr($operation, 0, -1)) : null;

if ($record_class !== null) {
	$class_name = $operation;

	if ($request_method == 'get') {

		if (!api_flag($class_name, 'api_readable')) {
			api_error('Not found', 'NotFound', 404);
		}

		ApiAuth::authorize(['capability' => ApiAuth::CAP_READ], $api_entry,
			$auth_data['current_user_permission'], 'Fetch object',
			null, ['model' => $class_name, 'verb' => 'read']);

		// Single object GET
		try {
			$object = new $class_name($entity_id, TRUE);
			api_refuse_unless_viewer_owns($object, $class_name);
			if (!api_public_rows($class_name)) {
				api_authorize_row($object, 'authenticate_read', $auth_data);
			} elseif (!PublicRows::mayView($object, SessionControl::get_instance())) {
				// A row its page would not show this caller (unpublished,
				// deleted, private) is not there for them, as on the site.
				api_error('Not found', 'NotFound', 404);
			}
			$response = array(
				'api_version' => '1.0',
				'success_message' => $class_name . ' found.',
				'data' => api_export_row($object)
			);
		} catch (Exception $e) {
			api_record_failed($e, 'fetch', $request_method . ' ' . $operation, $api_user);
		}

	} else if ($request_method == 'put') {

		if (!api_flag($class_name, 'api_writable')) {
			api_error('Not found', 'NotFound', 404);
		}

		ApiAuth::authorize(['capability' => ApiAuth::CAP_WRITE], $api_entry,
			$auth_data['current_user_permission'], 'Update object',
			null, ['model' => $class_name, 'verb' => 'update']);
		api_require_write_standing($class_name, 'update', $auth_data);

		parse_str($_SERVER['QUERY_STRING'], $url_parts);
		// Re-parsing the raw query string resurrects the rewrite's __route; it is not a field.
		unset($url_parts['__route']);

		try {
			$object = new $class_name($entity_id, TRUE);
			api_refuse_unless_viewer_owns($object, $class_name);
			// Authorize the row as it exists in the DB, BEFORE applying input — you may
			// only update a row you already own (the owner column is unwritable below, so
			// it cannot be flipped to forge ownership mid-update).
			api_authorize_row($object, 'authenticate_write', $auth_data);
			foreach (api_sanitize_write_input(api_record_write_fields($url_parts), $class_name, true, $auth_data) as $key => $value) {
				api_set_declared($object, $key, $value);
			}
			$object->prepare();
			$object->save();

			$response = array(
				'api_version' => '1.0',
				'success_message' => $class_name . ' update successful.',
				'data' => api_written_row($object, $class_name)
			);
		} catch (Exception $e) {
			api_record_failed($e, 'update', $request_method . ' ' . $operation, $api_user);
		}

	} else if ($request_method == 'post') {

		if (!api_flag($class_name, 'api_writable')) {
			api_error('Not found', 'NotFound', 404);
		}

		ApiAuth::authorize(['capability' => ApiAuth::CAP_WRITE], $api_entry,
			$auth_data['current_user_permission'], 'Create object',
			null, ['model' => $class_name, 'verb' => 'create']);
		api_require_write_standing($class_name, 'create', $auth_data);

		try {
			// Boundary sanitize BEFORE dispatch so the floor wraps both CreateNew() and the
			// raw set-loop; then stamp the owner server-side so created rows belong to the
			// caller by construction (and a supplied owner cannot spoof).
			$write_input = api_sanitize_write_input(api_record_write_fields($_POST), $class_name, false, $auth_data);
			$owner_col = api_owner_column($class_name);
			if ($owner_col !== null && !api_sandbox_own($class_name)) {
				$write_input[$owner_col] = $auth_data['current_user_id'];
			}

			if (!$object = $class_name::CreateNew($write_input)) {
				$object = new $class_name(NULL);
				foreach ($write_input as $key => $value) {
					api_set_declared($object, $key, $value);
				}
				$object->prepare();
				api_authorize_row($object, 'authenticate_write', $auth_data);
				$object->save();
			} else {
				// A model's own factory may hand back a row that was already
				// there (a user by their email): it is shown only to a caller
				// who could have written it.
				api_authorize_row($object, 'authenticate_write', $auth_data);
			}
			// A person added with a staff key was added on purpose, as on the admin
			// page. A plugin's own key may be carrying a visitor's form.
			if ($object instanceof User && $sandbox_plugin === null) {
				$object->let_in();
			}

			$response = array(
				'api_version' => '1.0',
				'success_message' => 'New ' . $class_name . ' successful.',
				'data' => api_written_row($object, $class_name)
			);
		} catch (Exception $e) {
			api_record_failed($e, 'create', $request_method . ' ' . $operation, $api_user);
		}

	} else if ($request_method == 'delete') {

		if (!api_flag($class_name, 'api_writable', 'delete')) {
			api_error('Not found', 'NotFound', 404);
		}

		ApiAuth::authorize(['capability' => ApiAuth::CAP_DELETE], $api_entry,
			$auth_data['current_user_permission'], 'Delete object',
			null, ['model' => $class_name, 'verb' => 'delete']);
		api_require_write_standing($class_name, 'delete', $auth_data);

		try {
			$object = new $class_name($entity_id, TRUE);
			api_refuse_unless_viewer_owns($object, $class_name);
			// The check soft_delete() makes, asked first: natively the write
			// rule, then the delete level.
			api_authorize_row($object, 'authenticate_delete', $auth_data);
			$object->soft_delete();
			$object = new $class_name($entity_id, TRUE);

			$response = array(
				'api_version' => '1.0',
				'success_message' => 'Deletion successful.',
				'data' => api_written_row($object, $class_name)
			);
		} catch (Exception $e) {
			api_record_failed($e, 'delete', $request_method . ' ' . $operation, $api_user);
		}
	}

} else if ($collection_class !== null) {

	// Collection GET
	$class_name = substr($operation, 0, -1);

	if (!api_flag($class_name, 'api_readable')) {
		api_error('Not found', 'NotFound', 404);
	}

	ApiAuth::authorize(['capability' => ApiAuth::CAP_READ], $api_entry,
		$auth_data['current_user_permission'], 'Fetch objects',
		null, ['model' => $class_name, 'verb' => 'read']);

	// A model with no owner column, not public, is listed at its read level
	// only: nothing in the query itself could hold the list to the caller's own
	// rows, so it is refused before it is run. One row by its number keeps the
	// model's own read rule.
	if (!api_public_rows($class_name) && api_owner_column($class_name) === null && !api_sandbox_own($class_name)
			&& !Access::allows($class_name::access_level('read'), (int)$auth_data['current_user_permission'])) {
		api_error('Fetch objects: ' . $class_name . ' needs level ' . $class_name::access_level('read'), 'AuthenticationError', 403);
	}

	$multiclassname = 'Multi' . $class_name;

	parse_str($_SERVER['QUERY_STRING'], $url_parts);

	// __route is routing metadata injected by the Apache rewrite; RouteHelper
	// strips it from the superglobals, but re-parsing the raw query string
	// resurrects it here. It is not a filter.
	unset($url_parts['__route']);

	// A page is a whole number from 0; anything else is refused, not
	// multiplied into the offset.
	$page = 0;
	if (isset($url_parts['page'])) {
		// At most nine digits: a longer one overflows the offset it is multiplied into.
		if (!is_string($url_parts['page']) || !preg_match('/^[0-9]{1,9}$/', $url_parts['page'])) {
			api_error('page must be a whole number from 0.', 'ValidationError', 400);
		}
		$page = (int)$url_parts['page'];
	}
	unset($url_parts['page']);

	// At most API_MAX_PAGE rows in one answer: a whole large model is read
	// page by page, never in one response.
	$numperpage = isset($url_parts['numperpage']) ? max(1, min((int)$url_parts['numperpage'], API_MAX_PAGE)) : 3;
	unset($url_parts['numperpage']);

	$sort = isset($url_parts['sort']) ? $url_parts['sort'] : NULL;
	unset($url_parts['sort']);

	$sdirection = isset($url_parts['sdirection']) ? $url_parts['sdirection'] : 'ASC';
	unset($url_parts['sdirection']);

	$sortarray = ($sort && $sdirection) ? array($sort => $sdirection) : NULL;

	$offset = $numperpage * $page;

	// A column no API answer shows (a password, secret, key, token or hash)
	// is not a filter or a sort either: matching on one tests a guess of its
	// value, and sorting by one tells the order of rows by it.
	$model_prefix = isset($class_name::$prefix) ? (string)$class_name::$prefix : '';
	$asked_columns = array_keys($url_parts);
	if (is_string($sort) && $sort !== '') {
		$asked_columns[] = $sort;
	}
	foreach ($asked_columns as $asked) {
		$asked = (string)$asked;
		foreach (array($asked, $model_prefix . '_' . $asked) as $column) {
			if (isset($class_name::$field_specifications[$column]) && $class_name::is_unreadable_field($column)) {
				api_error('Fetch objects: ' . $class_name . ' cannot be filtered or sorted by ' . $asked, 'TransactionError', 400);
			}
		}
	}

	// A list of values (?pro_product_id[]=4&pro_product_id[]=9) means any of
	// them, on a column filter (SystemBase::column_option_filters()). At most
	// API_MAX_PAGE values: a list asks for a page of rows, not the table.
	// 'any' (a collection's group of search terms) is not a filter a request
	// sends: its terms are not held to the checks above.
	if (array_key_exists('any', $url_parts)) {
		api_error('Fetch objects: any is not a filter', 'TransactionError', 400);
	}
	foreach ($url_parts as $key => $value) {
		if (!is_array($value)) {
			continue;
		}
		if (!array_is_list($value) || array_filter($value, 'is_array') !== array()) {
			api_error('Fetch objects: the filter on ' . mb_substr((string)$key, 0, 60) . ' is a list of values (' . $key . '[]=a&' . $key . '[]=b)', 'TransactionError', 400);
		}
		if (count($value) > API_MAX_PAGE) {
			api_error('Fetch objects: a filter takes at most ' . API_MAX_PAGE . ' values', 'TransactionError', 400);
		}
	}

	// A public model lists for a caller below its read level what its
	// listing on the site lists: the model's own options, over the caller's.
	$is_public_read = api_public_rows($class_name);
	$public_rows_only = $is_public_read && api_below_read_level($class_name, $auth_data);
	if ($public_rows_only) {
		// The area switched off: its pages are gone, and so is its list.
		if (!PublicRows::areaOn($class_name)) {
			api_error('Not found', 'NotFound', 404);
		}
		// A field the model may hold back is not filtered or sorted by: the
		// answer would say what it holds.
		foreach (PublicRows::holdableFields($class_name) as $held_field) {
			$bare = substr($held_field, strlen($class_name::$prefix) + 1);
			foreach (array($held_field, $bare) as $asked) {
				if (array_key_exists($asked, $url_parts) || array_key_exists($asked, (array)$sortarray)) {
					api_error('Fetch objects: ' . $class_name . ' cannot be filtered or sorted by ' . $bare, 'TransactionError', 400);
				}
			}
		}
		$url_parts = $class_name::public_list_options() + $url_parts;
	}

	$objects = new $multiclassname($url_parts, $sortarray, $numperpage, $offset);

	// §4.5 owner-scope: for a non-public owner-column model read by a caller below its read
	// level, AND the owner filter into the query itself, so count_all() is correct and there
	// is no count disclosure. Public-read models (catalog content) and callers at the model's
	// read level get the unfiltered query.
	$owner_col = api_owner_column($class_name);
	if (!$is_public_read && $owner_col !== null && !api_sandbox_own($class_name)
			&& !Access::allows($class_name::access_level('read'), (int)$auth_data['current_user_permission'])) {
		$objects->api_owner_scope = [$owner_col, $auth_data['current_user_id']];
	}
	// An unknown filter key is a caller error, not a server fault: without the
	// refusal the key would be silently dropped and the collection would
	// return every row, presented as a filtered result.
	try {
		$numobjects = $objects->count_all();
		$objects->load();
	} catch (UnknownMultiOptionException $e) {
		api_error('Unknown filter parameter (' . $e->getMessage() . ')', 'TransactionError', 400);
	} catch (UnsortableColumnException $e) {
		// A bad sort is a caller error too. The model layer refuses it — a sort
		// column is interpolated, not bound, so it is validated there rather
		// than trusted from here.
		api_error($e->getMessage(), 'TransactionError', 400);
	} catch (InvalidArgumentException $e) {
		// A filter value of a shape no condition takes (a list inside a list).
		api_error('Fetch objects: a filter value is not one the ' . $class_name . ' list can use', 'TransactionError', 400);
	} catch (PDOException $e) {
		// SQLSTATE class 22 is the database refusing a VALUE: text where a
		// number or a date belongs, a number out of range. Every filter value
		// is a bound parameter, so that is the caller's value and the caller's
		// to fix. Anything else is a fault here and stays a server error.
		if (substr((string)$e->getCode(), 0, 2) !== '22') {
			throw $e;
		}
		api_error('Fetch objects: a filter value is not valid for the ' . $class_name . ' column it filters (a date, a number or true/false was expected)', 'TransactionError', 400);
	}

	$response_array = array();
	$rows_refused = 0;
	foreach ($objects as $object) {
		try {
			// Public-read models skip the per-record scope; owned models enforce it (backstop).
			if (!$is_public_read) {
				api_authorize_row($object, 'authenticate_read', $auth_data);
			} elseif ($public_rows_only && !$object->is_public_row()) {
				// The listing options name the public rows; the row's own
				// rule is the backstop, so a list never shows what a page
				// would not.
				$rows_refused++;
				continue;
			}
			$response_array[] = api_export_row($object);
		} catch (VaultLockedException $e) {
			// Authorized, but the row's sealed content is not openable right
			// now. The single-object GET answers 423; a collection includes the
			// row with sealed fields masked and content_locked set — dropping it
			// would present the list as complete while quietly omitting rows.
			$response_array[] = api_hold_back($object, $object->export_for_api_locked());
		} catch (Exception $e) {
			// Skip unauthorized objects
			$rows_refused++;
			continue;
		}
	}

	// num_results never counts a row the caller was not shown: where a row on
	// this page was refused, it is the number of rows in this answer.
	if ($rows_refused > 0) {
		$numobjects = count($response_array);
	}

	$response = array(
		'api_version' => '1.0',
		'success_message' => '',
		'num_results' => (int) $numobjects,
		'page' => (int) $page,
		'numperpage' => (int) $numperpage,
		'data' => $response_array
	);

} else if (strtolower($url_segments[2] ?? '') === 'actions' && $request_method === 'get') {
	// Action discovery endpoint: GET /api/v1/actions
	$actions = array();
	foreach (ApiLogicEndpoint::actionCatalog() as $name => $entry) {
		$meta = $entry['meta'];
		$actions[$name] = [
			'description' => $meta['description'] ?? '',
			'requires_session' => $meta['requires_session'] ?? true,
			// Typed input schema, when the descriptor declares one
			'input' => (isset($meta['input']) && is_array($meta['input'])) ? $meta['input'] : null,
			// Form builder companion → GET /api/v1/form/{action} works
			'has_form' => $entry['has_form'],
		];
	}

	$response = array(
		'api_version' => '1.0',
		'success_message' => 'Available actions',
		'data' => $actions
	);

}

if ($response !== NULL) {
	// Log successful request
	$response_ms = round((microtime(true) - $api_start_time) * 1000);
	RequestLogger::log('api', $request_method . ' ' . $operation, true, [
		'user_id' => $api_user->key,
		'status_code' => 200,
		'response_ms' => $response_ms
	]);
	api_success($response['data'], $response['success_message'], 200,
		array_diff_key($response, array_flip(['api_version', 'success_message', 'data']))
	);
} else {
	RequestLogger::log('api', $operation, false, [
		'user_id' => $api_user->key,
		'status_code' => 400,
		'error_type' => 'TransactionError',
		'note' => 'Invalid object or list: ' . $operation
	]);
	api_error('Invalid object or list (' . $operation . ')', 'TransactionError', 400);
}

?>
