<?php
/**
 * SandboxHost — how core asks a sandboxed plugin's code to run.
 *
 * Core never runs a sandboxed plugin's code itself. It builds one envelope
 * per call, carrying everything the call may use, and hands it to the runner
 * (SandboxHost::$runner), then records the answer:
 *
 *   {
 *     "call_id":  "c_…",
 *     "plugin":   "notifier",
 *     "export":   "on_ui" | "on_page" | "action" | "on_signal" | "on_schedule",
 *     "input":    { … what this call is about … },
 *     "limits":   {"memory_mb": 16, "timeout_ms": 5000},
 *     "settings": {"webhook_url": "…"},          secrets opened
 *     "outbound_hosts": ["hooks.slack.com"],      the approved ones
 *     "site":     {"site_name": "…", "webDir": "…", "default_timezone": "…", "default_email_template": "…", "upload_web_dir": "…"},
 *     "models":   {"Note": "Sbx_notes_Note", …}       its model classes, by the site's names
 *   }
 *
 * The envelope carries no credential: it is written to the fenced process,
 * and the plugin's API key never travels that way. Core's relay
 * (SandboxRelay) loads the key by plugin name when it carries out an ask.
 *
 * The runner answers
 *
 *   {"ok": true|false, "output": <what the plugin returned, JSON>,
 *    "error": "…", "timed_out": false, "duration_ms": 12,
 *    "calls": [{"door": "api"|"http"|"log", "target": "…", "status": "ok"|"refused"|"error", "detail": "…"}]}
 *
 * `input` per export: on_ui {handler, values, user: {id, permission, timezone}};
 * on_ui also carries source ('form', or 'frame' with kind and page);
 * on_page {page, kind: admin|member|public, method, query, fields, user};
 * a webhook is the same export with user null, headers (the request's, credentials left out) and body_b64;
 * action {action, values, user} (one of its own API actions, src/logic/{action}_logic.php; user carries the level the
 * request acts at); on_signal {signal, message_id, timestamp, data}; on_schedule {schedule, time}.
 *
 * The runner is SandboxRunner: one fenced process per call
 * (specs/sandboxed_php_plugins.md). Where it cannot run the plugin (no fence,
 * no plugin user yet, a shared host) it answers {"unavailable": "why"} and
 * the call is logged as unavailable, saying why.
 *
 * Each call is recorded in SandboxLog. UI calls (door 4, Q14) are the one
 * place a page waits on a plugin: at most UI_SLOTS of them run at once per
 * site, one per person, each given at most UI_TIMEOUT_MS; past any of those,
 * the caller is told the plugin did not respond. Signal and schedule calls
 * share BACKGROUND_SLOTS of their own: each ask of a call holds a second web
 * worker, and a plugin that loops asks must not hold the worker pool.
 *
 * @version 1.19 - the site's and the user's time zone go in by their current names, the only ones the plugin's PHP knows
 * @version 1.18 - $lock_dir: a test run's own folder for the call locks
 * @version 1.17 - a webhook's changed-file refusal comes after the counts; its refusals speak of an address, not a page
 *                (reviewer2 R2, R3)
 * @version 1.16 - webhook(): a sandboxed plugin's webhook, anyone's POST, in the anonymous pool, at most
 *                WEBHOOK_CALLS_PER_MINUTE a plugin site-wide; the envelope marks it {webhook: true}, which the relay
 *                holds to its own caps (spec sandboxed_plugin_api_actions phase 2)
 * @version 1.15 - an action call is refused, unavailable, while its logic file differs from what the site read; an
 *                action call that cannot be made at all is unavailable, not an error: its code never ran (reviewer2 R2, R4)
 * @version 1.14 - action(): one of the plugin's own API actions, with the UI call's bounds (spec sandboxed_plugin_api_actions)
 * @version 1.13 - the envelope's models map each model class to the site's name; a call is refused while the model
 *                files differ from what the site read (spec sandboxed_plugin_model_files)
 * @version 1.12 - a ui() or page() call with no user is always a visitor's (reviewer2 R5); the network's count is read
 *                under its lock
 * @version 1.11 - a call for a visitor not signed in, from a public page (spec sandboxed_plugin_public_pages design 4):
 *                ANON_SLOTS of its own, one at a time per network, PUBLIC_CALLS_PER_MINUTE per network; a refusal
 *                writes no log row; the envelope says it is anonymous and whether it answers a checked form POST
 *                (anonymous), which the relay reads; its log row carries the visitor's network
 * @version 1.10 - a call's log row carries the plugin's install id (spec plugin_install_identity A5)
 * @version 1.9 - a page call's input carries files (the request's uploads, SandboxPages::requestFiles()); the public
 *                facts include upload_web_dir, which File::get_url() reads (spec sandboxed_plugin_uploads)
 * @version 1.8 - the site's public facts include default_email_template, which EmailSender::quickSend() names
 * @version 1.7 - a UI call says where it came from (source, kind, page)
 * @version 1.6 - page(): a page drawn by the plugin's own view (on_page), with the UI call's bounds
 * @version 1.5 - the envelope carries the plugin's model declarations (models)
 * @version 1.4 - the envelope carries the site's public facts (site) and the viewer's time zone
 * @version 1.3 - the envelope carries no credential; the runner is SandboxRunner unless a test sets one;
 *                an {unavailable} answer is logged as unavailable; signal and schedule calls take a background slot
 * @version 1.2 - calls go to SandboxHost::$runner; with none set a call is unavailable
 * @version 1.1 - 5 s UI ceiling, one UI call per person, answers capped at 1 MB, logged calls' fields capped
 * @version 1.0
 */

class SandboxHost {

	/** UI calls a site runs at once (Q14). */
	const UI_SLOTS = 2;

	/** The longest a page waits on a plugin, whatever its manifest asks (Q14). */
	const UI_TIMEOUT_MS = 5000;

	/** Signal and schedule calls a site runs at once. */
	const BACKGROUND_SLOTS = 2;

	/**
	 * Calls for visitors not signed in (public pages) a site runs at once,
	 * apart from UI_SLOTS: no number of visitors can make a member's or an
	 * admin's page busy (design 4).
	 */
	const ANON_SLOTS = 2;

	/** The fixed number of lock files an anonymous call's network is hashed into: one call per network at a time. */
	const NETWORK_LOCKS = 64;

	/** Anonymous calls one network may make in a minute (an IPv4 address, an IPv6 /64). */
	const PUBLIC_CALLS_PER_MINUTE = 60;

	/** The attempt-limit feature an anonymous call is counted under (RequestLogger). */
	const PUBLIC_LIMIT_FEATURE = 'sandbox_public_page';

	/** Webhook calls one plugin may take a minute, from every network together (phase 2). */
	const WEBHOOK_CALLS_PER_MINUTE = 300;

	/** The count those calls are logged and counted under, keyed on the plugin's install. */
	const WEBHOOK_LIMIT_FEATURE = 'sandbox_webhook';

	/** What a call is answered with when its runner gives no reason. */
	const NO_RUNNER_MESSAGE = 'Nothing on this server can run the plugin.';

	/**
	 * What runs a call: a callable taking the envelope (see the top of this
	 * file) and returning the answer array. Null means the platform's own,
	 * SandboxRunner::run(); tests set a stand-in.
	 *
	 * @var callable|null
	 */
	public static $runner = null;

	/**
	 * Ask the plugin a UI handler's question (a form on its page was
	 * submitted). Waits, bounded.
	 *
	 * @return array the result: status (SandboxLog::STATUS_*), output, message, calls, duration_ms
	 */
	public static function ui(string $plugin, string $handler, array $values, ?User $user, array $from = array()): array {
		$user_id = $user ? (int)$user->key : null;
		$anonymous = self::anonymousAccess($user, $from['access'] ?? null);
		$slot = $anonymous !== null ? self::takeAnonSlot() : self::takeUiSlot($user_id);
		if ($anonymous !== null && !is_array($slot)) {
			return self::anonRefusal($slot);
		}
		if (!is_array($slot)) {
			$refusals = array(
				'busy'      => array(SandboxLog::STATUS_BUSY, 'The plugin is busy with other requests. Try again in a moment.'),
				'user_busy' => array(SandboxLog::STATUS_BUSY, 'The plugin is still answering your last request. Try again in a moment.'),
				'error'     => array(SandboxLog::STATUS_UNAVAILABLE, 'The plugin cannot be called on this site right now.'),
			);
			list($status, $message) = $refusals[$slot];
			return self::record($plugin, SandboxLog::KIND_UI, $handler, array('status' => $status, 'message' => $message), $user_id);
		}
		try {
			return self::call($plugin, SandboxLog::KIND_UI, $handler, 'on_ui', array(
				'handler' => $handler,
				// Where the call came from: a page's form, or a framed page's script.
				'source'  => (string)($from['source'] ?? 'form'),
				'kind'    => isset($from['kind']) ? (string)$from['kind'] : null,
				'page'    => isset($from['page']) ? (string)$from['page'] : null,
				'values'  => $values,
				'user'    => $user ? array('id' => (int)$user->key, 'permission' => (int)$user->get('usr_permission'),
					'timezone' => LibraryFunctions::time_zone_name($user->get('usr_timezone'))) : null,
			), array('max_timeout_ms' => self::UI_TIMEOUT_MS, 'user_id' => $user ? (int)$user->key : null, 'anonymous' => $anonymous));
		} finally {
			foreach ($slot as $fh) {
				flock($fh, LOCK_UN);
				fclose($fh);
			}
		}
	}

	/**
	 * Ask the plugin's own view to draw one of its pages (a page with no
	 * sections in its manifest; design 6). The same bounds as a UI call: one
	 * per person, UI_SLOTS a site, UI_TIMEOUT_MS. The output is
	 * {body, title, redirect}; SandboxPages cleans the body.
	 *
	 * @param string $kind 'admin', 'member' or 'public'
	 * @param array|null $access for a public page's visitor not signed in: {checked_post: bool} (design 3)
	 */
	public static function page(string $plugin, string $kind, string $slug, string $method, array $query, array $fields, ?User $user, array $files = array(), ?array $access = null): array {
		$user_id = $user ? (int)$user->key : null;
		$anonymous = self::anonymousAccess($user, $access);
		$slot = $anonymous !== null ? self::takeAnonSlot() : self::takeUiSlot($user_id);
		if ($anonymous !== null && !is_array($slot)) {
			return self::anonRefusal($slot);
		}
		if (!is_array($slot)) {
			$status = $slot === 'error' ? SandboxLog::STATUS_UNAVAILABLE : SandboxLog::STATUS_BUSY;
			return self::record($plugin, SandboxLog::KIND_PAGE, $slug, array('status' => $status,
				'message' => $slot === 'error' ? 'The plugin cannot be called on this site right now.' : 'The plugin is busy. Try again in a moment.'), $user_id);
		}
		try {
			return self::call($plugin, SandboxLog::KIND_PAGE, $slug, 'on_page', array(
				'page'   => $slug,
				'kind'   => in_array($kind, array('admin', 'public'), true) ? $kind : 'member',
				'method' => $method === 'POST' ? 'POST' : 'GET',
				'query'  => $query ?: new stdClass(),
				'fields' => $fields ?: new stdClass(),
				// The request's uploads, in $_FILES' shape, only for a plugin approved for them (SandboxPages).
				'files'  => $files ?: new stdClass(),
				'user'   => $user ? array('id' => (int)$user->key, 'permission' => (int)$user->get('usr_permission'),
					'timezone' => LibraryFunctions::time_zone_name($user->get('usr_timezone'))) : null,
			), array('max_timeout_ms' => self::UI_TIMEOUT_MS, 'user_id' => $user_id, 'anonymous' => $anonymous));
		} finally {
			foreach ($slot as $fh) {
				flock($fh, LOCK_UN);
				fclose($fh);
			}
		}
	}

	/**
	 * Run one of the plugin's own API actions for $user (SandboxActions).
	 * The same bounds as a UI call: one per person, UI_SLOTS a site,
	 * UI_TIMEOUT_MS. The output is the LogicResult's parts {data, error,
	 * validation_errors, redirect}; SandboxActions holds each to a size.
	 *
	 * @param int $permission the level the request acts at (a browser session's, or the key's user's)
	 */
	public static function action(string $plugin, string $action, array $values, User $user, int $permission): array {
		$user_id = (int)$user->key;
		// The descriptor the site checked the caller against is the file's.
		if (SandboxActions::fileChanged($plugin, $action)) {
			return self::record($plugin, SandboxLog::KIND_ACTION, $action, array('status' => SandboxLog::STATUS_UNAVAILABLE,
				'message' => 'The plugin cannot be called: ' . SandboxActions::FILE_CHANGED . '.'), $user_id);
		}
		$slot = self::takeUiSlot($user_id);
		if (!is_array($slot)) {
			$refusals = array(
				'busy'      => array(SandboxLog::STATUS_BUSY, 'The plugin is busy with other requests. Try again in a moment.'),
				'user_busy' => array(SandboxLog::STATUS_BUSY, 'The plugin is still answering your last request. Try again in a moment.'),
				'error'     => array(SandboxLog::STATUS_UNAVAILABLE, 'The plugin cannot be called on this site right now.'),
			);
			list($status, $message) = $refusals[$slot];
			return self::record($plugin, SandboxLog::KIND_ACTION, $action, array('status' => $status, 'message' => $message), $user_id);
		}
		try {
			return self::call($plugin, SandboxLog::KIND_ACTION, $action, 'action', array(
				'action' => $action,
				'values' => $values ?: new stdClass(),
				'user'   => array('id' => $user_id, 'permission' => $permission,
					'timezone' => LibraryFunctions::time_zone_name($user->get('usr_timezone'))),
			), array('max_timeout_ms' => self::UI_TIMEOUT_MS, 'user_id' => $user_id));
		} finally {
			foreach ($slot as $fh) {
				flock($fh, LOCK_UN);
				fclose($fh);
			}
		}
	}

	/**
	 * Run one of the plugin's webhooks for anyone's POST (SandboxActions::
	 * webhook()). A call from someone unknown, whoever it claims to be: the
	 * anonymous pool (one call per network at a time, PUBLIC_CALLS_PER_MINUTE
	 * a network, ANON_SLOTS a site), then WEBHOOK_CALLS_PER_MINUTE for the
	 * plugin from every network together. A refusal before the call writes no
	 * call-log row, as a public page's does not.
	 *
	 * @param array<string,string> $headers the request's, as $_SERVER names them, credentials left out
	 */
	public static function webhook(string $plugin, string $action, array $values, array $headers, string $body): array {
		$slot = self::takeAnonSlot();
		if (!is_array($slot)) {
			return self::anonRefusal($slot, true);
		}
		try {
			// Counted while the slot is held: at most ANON_SLOTS calls can
			// pass the last place at once.
			$key = self::webhookKey($plugin);
			$state = RequestLogger::rate_limit_state(self::WEBHOOK_LIMIT_FEATURE, self::WEBHOOK_CALLS_PER_MINUTE, 60, null, null, $key);
			if (!$state['allowed']) {
				return array('status' => SandboxLog::STATUS_BUSY, 'output' => null, 'calls' => array(), 'duration_ms' => null,
					'refused' => 'site_limited', 'message' => 'This address has been called too often in the last minute. Try again in a minute.');
			}
			RequestLogger::log(self::WEBHOOK_LIMIT_FEATURE, 'call', true, array('key' => $key));
			// After the counts, so the row this refusal writes is held to
			// them like any call's (reviewer2 R2).
			if (SandboxActions::fileChanged($plugin, $action)) {
				return self::record($plugin, SandboxLog::KIND_ACTION, $action, array('status' => SandboxLog::STATUS_UNAVAILABLE,
					'message' => 'The plugin cannot be called: ' . SandboxActions::FILE_CHANGED . '.'), null, IpAddress::network((string)($_SERVER['REMOTE_ADDR'] ?? '')));
			}
			return self::call($plugin, SandboxLog::KIND_ACTION, $action, 'action', array(
				'action'   => $action,
				'values'   => $values ?: new stdClass(),
				'user'     => null,
				'headers'  => $headers ?: new stdClass(),
				// Bytes, whatever they are: JSON carries text only.
				'body_b64' => base64_encode($body),
			), array('max_timeout_ms' => self::UI_TIMEOUT_MS, 'anonymous' => array('checked_post' => false, 'webhook' => true)));
		} finally {
			foreach ($slot as $fh) {
				flock($fh, LOCK_UN);
				fclose($fh);
			}
		}
	}

	/** The key a plugin's webhook counts are kept under: its install, never its name. */
	public static function webhookKey(string $plugin): string {
		return 'webhook:' . (PluginInstallIdentity::idOf($plugin) ?? $plugin);
	}

	/** Deliver one signal to the plugin. */
	public static function signal(string $plugin, string $signal, array $payload, string $message_id, string $timestamp): array {
		return self::background($plugin, SandboxLog::KIND_SIGNAL, $signal, 'on_signal', array(
			'signal'     => $signal,
			'message_id' => $message_id,
			'timestamp'  => $timestamp,
			'data'       => $payload ?: new stdClass(),
		));
	}

	/** Run one of the plugin's declared schedules. */
	public static function schedule(string $plugin, string $schedule): array {
		return self::background($plugin, SandboxLog::KIND_SCHEDULE, $schedule, 'on_schedule', array(
			'schedule' => $schedule,
			'time'     => gmdate('Y-m-d\TH:i:s\Z'),
		));
	}

	/** A signal or schedule call, in one of the BACKGROUND_SLOTS; busy when every one is taken. */
	private static function background(string $plugin, string $kind, string $name, string $export, array $input): array {
		$slot = self::takeSlot('bg_slot_', self::BACKGROUND_SLOTS);
		if (!is_array($slot)) {
			$status = $slot === 'busy' ? SandboxLog::STATUS_BUSY : SandboxLog::STATUS_UNAVAILABLE;
			$message = $slot === 'busy' ? 'Other calls to sandboxed plugins are running. It will be tried again.'
				: 'The plugin cannot be called on this site right now.';
			return self::record($plugin, $kind, $name, array('status' => $status, 'message' => $message), null);
		}
		try {
			return self::call($plugin, $kind, $name, $export, $input);
		} finally {
			foreach ($slot as $fh) {
				flock($fh, LOCK_UN);
				fclose($fh);
			}
		}
	}

	/**
	 * Make one call and record it.
	 *
	 * @param array $opts max_timeout_ms (a ceiling under the manifest's), user_id (who asked),
	 *                    anonymous (a visitor not signed in: {checked_post}, carried in the envelope for the relay)
	 */
	public static function call(string $plugin, string $kind, string $name, string $export, array $input, array $opts = array()): array {
		$anonymous = isset($opts['anonymous']) && is_array($opts['anonymous']) ? $opts['anonymous'] : null;
		$network = $anonymous !== null ? IpAddress::network((string)($_SERVER['REMOTE_ADDR'] ?? '')) : null;
		try {
			$envelope = self::envelope($plugin, $export, $input);
		} catch (Throwable $e) {
			// An action call refused here never ran: unavailable, so the
			// API releases its Idempotency-Key (reviewer2 R4).
			return self::record($plugin, $kind, $name, array(
				'status' => $kind === SandboxLog::KIND_ACTION ? SandboxLog::STATUS_UNAVAILABLE : SandboxLog::STATUS_ERROR,
				'message' => 'The plugin cannot be called: ' . $e->getMessage(),
			), $opts['user_id'] ?? null, $network);
		}
		if (isset($opts['max_timeout_ms'])) {
			$envelope['limits']['timeout_ms'] = min($envelope['limits']['timeout_ms'], (int)$opts['max_timeout_ms']);
		}
		if ($anonymous !== null) {
			// Core's word to the relay, which reads the envelope core built,
			// never the plugin: this call is for a visitor not signed in, and
			// only a checked form POST may write or send (design 3).
			$envelope['anonymous'] = array('checked_post' => !empty($anonymous['checked_post']));
			// A webhook has passed none of a form's checks: the relay holds it
			// to caps of its own (spec sandboxed_plugin_api_actions phase 2).
			if (!empty($anonymous['webhook'])) {
				$envelope['anonymous']['webhook'] = true;
			}
		}
		$result = self::run($envelope);
		return self::record($plugin, $kind, $name, $result, $opts['user_id'] ?? null, $network);
	}

	/**
	 * The access of a call for a visitor not signed in ({checked_post}), or
	 * null for a person's call. ui() and page() are for people only
	 * (signals and schedules go through call()), so a call with no user is
	 * a visitor's whatever the caller passed: read only unless it says the
	 * call answers a checked POST (reviewer2 R5). A signed-in visitor on a
	 * public page is that page's viewer, with full access.
	 */
	private static function anonymousAccess(?User $user, $access): ?array {
		if ($user !== null) {
			return null;
		}
		return array('checked_post' => is_array($access) && !empty($access['checked_post']));
	}

	/** An anonymous call refused before it ran: nothing is written for it (design 4, P7). */
	private static function anonRefusal(string $why, bool $webhook = false): array {
		$messages = array(
			// A service reading its delivery log sees an address, not a page (reviewer2 R3).
			'limited' => $webhook ? 'This address has been called too often from your network. Try again in a minute.'
				: 'This page has been opened too often from your network. Try again in a minute.',
			'network_busy' => 'The plugin is still answering your last request. Try again in a moment.',
			'busy'    => 'The plugin is busy with other requests. Try again in a moment.',
			'error'   => 'The plugin cannot be called on this site right now.',
		);
		return array('status' => $why === 'error' ? SandboxLog::STATUS_UNAVAILABLE : SandboxLog::STATUS_BUSY,
			'message' => $messages[$why] ?? $messages['busy'], 'output' => null, 'calls' => array(), 'duration_ms' => null,
			'refused' => $why);
	}

	/**
	 * Everything the runner needs for one call.
	 *
	 * @throws SandboxManifestException when the plugin is not an active, valid sandboxed plugin
	 */
	public static function envelope(string $plugin, string $export, array $input): array {
		if (!SandboxPlugins::isActive($plugin)) {
			throw new SandboxManifestException("'$plugin' is not an active sandboxed plugin.");
		}
		$manifest = SandboxPlugins::manifest($plugin);
		// The fence would run new model files against the tables made for the old.
		if (SandboxModels::filesChanged($plugin)) {
			throw new SandboxManifestException(SandboxModels::FILES_CHANGED . '.');
		}
		$models = array();
		foreach (array_keys(SandboxModels::declarations($plugin)) as $name) {
			$models[(string)$name] = SandboxManifest::classFor($plugin, (string)$name);
		}
		return array(
			'call_id'        => 'c_' . bin2hex(random_bytes(8)),
			'plugin'         => $plugin,
			'export'         => $export,
			'input'          => $input,
			'limits'         => $manifest->limits(),
			'settings'       => SandboxSettings::values($plugin) ?: new stdClass(),
			// What it may reach is what it asks for AND was approved.
			'outbound_hosts' => SandboxConsent::effective($plugin)['outbound_hosts'],
			// Public facts of the site, the only settings of the site's it sees.
			'site'           => self::siteFacts(),
			// Its own model classes, each with the name the site knows it by.
			'models'         => $models ?: new stdClass(),
		);
	}

	/** The site's public facts for the envelope: site_name, webDir, default_timezone, default_email_template, upload_web_dir. */
	private static function siteFacts(): array {
		$settings = Globalvars::get_instance();
		return array(
			'site_name'        => (string)$settings->get_setting('site_name'),
			'webDir'           => (string)$settings->get_setting('webDir'),
			// By its current name: the plugin's own PHP knows no other.
			'default_timezone' => LibraryFunctions::time_zone_name($settings->get_setting('default_timezone')) ?: 'UTC',
			// The outer template's name, which EmailSender::quickSend() asks for.
			'default_email_template' => (string)$settings->get_setting('default_email_template'),
			// Where File::get_url() puts a file's address (/uploads/...).
			'upload_web_dir' => (string)$settings->get_setting('upload_web_dir'),
		);
	}

	/**
	 * Hand one envelope to the runner and read its answer.
	 *
	 * @return array status, output, message, calls, duration_ms
	 */
	private static function run(array $envelope): array {
		$runner = self::$runner ?? array('SandboxRunner', 'run');
		$started = microtime(true);
		try {
			$answer = call_user_func($runner, $envelope);
		} catch (Throwable $e) {
			// The class and where, never the message: it may quote what the call carried.
			error_log('[SandboxHost] the runner failed on a call to ' . $envelope['plugin'] . ': ' . get_class($e)
				. ' at ' . basename($e->getFile()) . ':' . $e->getLine());
			$answer = null;
		}
		$elapsed = (int)round((microtime(true) - $started) * 1000);
		if (is_array($answer) && array_key_exists('unavailable', $answer)) {
			return array('status' => SandboxLog::STATUS_UNAVAILABLE, 'duration_ms' => $elapsed,
				'message' => is_string($answer['unavailable']) && $answer['unavailable'] !== '' ? $answer['unavailable'] : self::NO_RUNNER_MESSAGE);
		}
		if (!is_array($answer)) {
			return array('status' => SandboxLog::STATUS_ERROR, 'duration_ms' => $elapsed,
				'message' => 'The plugin could not be run.');
		}
		$status = !empty($answer['timed_out']) ? SandboxLog::STATUS_TIMEOUT
			: (!empty($answer['ok']) ? SandboxLog::STATUS_OK : SandboxLog::STATUS_ERROR);
		$failed = array(
			SandboxLog::STATUS_TIMEOUT => 'The plugin did not respond in time.',
			SandboxLog::STATUS_ERROR   => 'The plugin failed.',
		);
		return array(
			'status'      => $status,
			'output'      => $answer['output'] ?? null,
			'message'     => $status === SandboxLog::STATUS_OK ? '' : (string)($answer['error'] ?? $failed[$status]),
			'calls'       => is_array($answer['calls'] ?? null) ? $answer['calls'] : array(),
			'duration_ms' => isset($answer['duration_ms']) ? (int)$answer['duration_ms'] : $elapsed,
		);
	}

	/** Write the call's log row and return the result with every key present. */
	private static function record(string $plugin, string $kind, string $name, array $result, ?int $user_id, ?string $network = null): array {
		$result += array('output' => null, 'message' => '', 'calls' => array(), 'duration_ms' => null);
		try {
			$log = new SandboxLog(NULL);
			$log->set('sbl_plugin', substr($plugin, 0, 20));
			$log->set('sbl_install_id', PluginInstallIdentity::idOf($plugin));
			$log->set('sbl_kind', $kind);
			$log->set('sbl_name', mb_substr($name, 0, 100));
			$log->set('sbl_status', $result['status']);
			$log->set('sbl_duration_ms', $result['duration_ms']);
			$log->set('sbl_message', mb_substr((string)$result['message'], 0, 500));
			$calls = array();
			foreach (array_slice($result['calls'], 0, 200) as $call) {
				if (!is_array($call)) {
					continue;
				}
				$calls[] = array(
					'door'   => mb_substr((string)($call['door'] ?? ''), 0, 20),
					'target' => mb_substr((string)($call['target'] ?? ''), 0, 300),
					'status' => mb_substr((string)($call['status'] ?? ''), 0, 20),
					'detail' => mb_substr((string)($call['detail'] ?? ''), 0, 500),
				);
			}
			$log->set('sbl_calls', $calls);
			$log->set('sbl_usr_user_id', $user_id);
			// A visitor not signed in has no user; their network says who asked.
			$log->set('sbl_ip_network', $network);
			// The call's own record, which a page view (a page the plugin draws)
			// makes too: the platform's bookkeeping, not the viewer's change.
			SystemBase::server_initiated_write(function () use ($log) {
				$log->save();
			});
		} catch (Throwable $e) {
			error_log('[SandboxHost] could not record a call to ' . $plugin . ': ' . $e->getMessage());
		}
		return $result;
	}

	/**
	 * The locks a UI call holds: the asking person's own (one call each) and
	 * one of the UI_SLOTS site-wide. 'user_busy' when that person has a call
	 * running, 'busy' when every slot is taken, 'error' when the locks cannot
	 * be made (logged).
	 *
	 * @return resource[]|string
	 */
	private static function takeUiSlot(?int $user_id) {
		$dir = self::lockDir();
		if ($dir === null) {
			return 'error';
		}
		$mine = null;
		if ($user_id !== null) {
			$mine = @fopen($dir . '/ui_user_' . $user_id . '.lock', 'c');
			if ($mine === false) {
				error_log('[SandboxHost] cannot open a call lock in ' . $dir);
				return 'error';
			}
			if (!flock($mine, LOCK_EX | LOCK_NB)) {
				fclose($mine);
				return 'user_busy';
			}
		}
		$site = self::takeSlot('ui_slot_', self::UI_SLOTS);
		if (is_array($site)) {
			return $mine ? array_merge(array($mine), $site) : $site;
		}
		if ($mine) {
			flock($mine, LOCK_UN);
			fclose($mine);
		}
		return $site;
	}

	/**
	 * The locks an anonymous call holds, after its network's count: its
	 * network's (one call per network at a time, hashed into NETWORK_LOCKS
	 * files so the lock folder never grows) and one of ANON_SLOTS. 'limited'
	 * when the network made PUBLIC_CALLS_PER_MINUTE calls in the last
	 * minute, 'network_busy', 'busy' or 'error' as takeUiSlot(). A call that
	 * takes its slot is counted (one rql_ row); a refused one is not.
	 *
	 * @return resource[]|string
	 */
	private static function takeAnonSlot() {
		$dir = self::lockDir();
		if ($dir === null) {
			return 'error';
		}
		$network = IpAddress::network((string)($_SERVER['REMOTE_ADDR'] ?? ''));
		$n = hexdec(substr(hash('sha256', $network), 0, 8)) % self::NETWORK_LOCKS;
		$mine = @fopen($dir . '/anon_net_' . $n . '.lock', 'c');
		if ($mine === false) {
			error_log('[SandboxHost] cannot open a call lock in ' . $dir);
			return 'error';
		}
		if (!flock($mine, LOCK_EX | LOCK_NB)) {
			fclose($mine);
			return 'network_busy';
		}
		// Counted while the network's lock is held, so two calls from one
		// network cannot both pass at the last place.
		if (!RequestLogger::check_attempt_limit(self::PUBLIC_LIMIT_FEATURE, self::PUBLIC_CALLS_PER_MINUTE, 60)) {
			flock($mine, LOCK_UN);
			fclose($mine);
			return 'limited';
		}
		$site = self::takeSlot('anon_slot_', self::ANON_SLOTS);
		if (!is_array($site)) {
			flock($mine, LOCK_UN);
			fclose($mine);
			return $site;
		}
		RequestLogger::log(self::PUBLIC_LIMIT_FEATURE, 'call', true);
		return array_merge(array($mine), $site);
	}

	/**
	 * One of $slots site-wide locks named $prefix{n}: the held lock, 'busy'
	 * when every one is taken, 'error' when they cannot be made (logged).
	 *
	 * @return resource[]|string
	 */
	private static function takeSlot(string $prefix, int $slots) {
		$dir = self::lockDir();
		if ($dir === null) {
			return 'error';
		}
		for ($i = 0; $i < $slots; $i++) {
			$fh = @fopen($dir . '/' . $prefix . $i . '.lock', 'c');
			if ($fh === false) {
				error_log('[SandboxHost] cannot open a call lock in ' . $dir);
				return 'error';
			}
			if (flock($fh, LOCK_EX | LOCK_NB)) {
				return array($fh);
			}
			fclose($fh);
		}
		return 'busy';
	}

	/** Where the call locks live, made if missing; null when it cannot be (logged). */
	/**
	 * The folder the call locks live in, or null for the site's own
	 * (cache/sandbox). Tests give each run a folder of its own
	 * (tests/lib/sandbox.php), so suites running side by side never take each
	 * other's slots.
	 */
	public static $lock_dir = null;

	private static function lockDir(): ?string {
		$dir = self::$lock_dir ?? (rtrim(PathHelper::getSiteRoot(), '/') . '/cache/sandbox');
		if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
			error_log('[SandboxHost] cannot make ' . $dir . ' for the call locks');
			return null;
		}
		return $dir;
	}
}
