<?php
/**
 * VaultConsumers - which packages consume the Sealed Vault, and what each one
 * owes it (docs/sealed_vault.md § Registering a consumer).
 *
 * Core consumers are declared in `vault_consumers.json`, each entry carrying
 * its own `bootstrap` path: a core file that registers the consumer's hooks
 * in code (the string shorthand `"name": "includes/File.php"` declares a
 * bootstrap and no obligations). A plugin lists its hooks under `contracts`
 * in plugin.json (VaultDeclaredHooks) and says what it owes in `vaultConsumer`:
 *
 *   "vaultConsumer": {
 *     "order": 20,
 *     "reseals": true,
 *     "caches": true,
 *     "client_reseals": ["mail"]
 *   }
 *
 * No plugin file is run to register anything. A plugin whose manifest still
 * carries the retired top-level `bootstrap` key is refused when it is switched
 * on; where one is active anyway its file is not run and it counts as not
 * loaded (PluginBootstraps::notLoaded()), so the unlock window takes the
 * hardened caps and a key rotation is refused until the key is gone.
 *
 * The registry is INSTANCE CONFIGURATION, readable without loading any consumer
 * code, which is what lets the rotation ceremony ask "does anything on this box
 * hold sealed content it has not re-sealed?" before it mints anything. A
 * consumer whose plugin is deactivated is simply absent from the merged set —
 * its hooks are not read and its window caps do not apply.
 *
 * § Obligations. Three flags say what a consumer owes the vault, and they are
 * enforced differently on purpose:
 *
 *   - `reseals` — this consumer stores sealed content and must re-seal it at a
 *     key rotation. Declared-and-missing REFUSES a key rotation, because
 *     rotating past it destroys member content.
 *   - `client_reseals` — a list of client-custody scopes this consumer holds
 *     keys under, e.g. ["passwords"]. Declared-and-missing REFUSES that
 *     scope's rotation, as `reseals` does for the server scope.
 *   - `caches` — this consumer keeps disposable in-window plaintext outside the
 *     sealed columns (a search index, a streaming scratch) and must clear it
 *     at a lock. Declared-and-missing LOGS. It can never refuse, because
 *     the only moment it is observable is window close, and refusing to close a
 *     window would leave the vault open — strictly worse than the stale file it
 *     is guarding against.
 *
 * § What meets an obligation. For a PLUGIN: its manifest entries
 * (VaultDeclaredHooks::meets()) — the plugin is active, lists at least one
 * entry, and every entry it lists was read and can be called. A plugin whose
 * manifest lists a re-seal entry owes `reseals` whether or not it set the
 * flag, and a plugin whose plugin.json does not parse owes everything: what
 * it holds is unknown, and unknown reads as "holds sealed rows". For a CORE
 * consumer: the callbacks its bootstrap registered. onReseal()/onWipe() take
 * a bare callable, so the loader publishes the consumer it is about to
 * require (beginLoading/endLoading) and each registration stamps whoever is
 * loading. This is correct ONLY while consumer bootstraps load exclusively
 * through loadConsumerBootstraps() — a stated invariant, checked against
 * get_included_files() so a violation logs its real cause rather than surfacing
 * later as a rotation refused for the wrong reason.
 *
 * @version 1.7 - the plugin `bootstrap` key is retired: the file is never run, and an active plugin that carries the key counts as not loaded
 * @version 1.6 - when the plugins' declarations cannot be read the answer is not kept and both rotation guards refuse
 * @version 1.5 - a plugin's obligations are met by its manifest entries (VaultDeclaredHooks); a plugin needs no bootstrap;
 *                a switched-off plugin owes what its entries imply, and one whose manifest does not parse owes everything
 * @version 1.4 - forgetActiveSet(): a plugin activated in this process joins registered()
 * @version 1.3
 * @changelog 1.3 - `client_reseals`: the client-custody scopes a consumer holds keys
 *   under, and unmetClientReseals() for a client-custody rotation's guard.
 * @changelog 1.2 - a plugin's load point is the top-level plugin.json
 *   `bootstrap` key (see PluginBootstraps); vaultConsumer carries only the
 *   obligations, and a bootstrap-only plugin registers as a load point with
 *   none.
 * @changelog 1.1 - a missing/corrupt vault_consumers.json refuses loudly instead
 *   of silently registering no consumers (which would disarm the rotation guard
 *   and skip every core onReseal hook).
 */

class VaultConsumers {

	/** Where a consumer with no opinion about ordering lands. */
	const DEFAULT_ORDER = 100;

	/** Declaration key => the callback registration that satisfies it. */
	const OBLIGATION_RESEAL = 'reseals';
	const OBLIGATION_CACHES = 'caches';

	/** Named as the unmet consumer when the plugins' declarations could not be read. */
	const PLUGINS_UNREAD = 'plugins';

	/** @var bool the last read of the plugins' declarations failed */
	private static $plugins_unread = false;

	/** @var array<string,array>|null request-scoped merged registry (active only) */
	private static $registry = null;

	/** @var array<string,array>|null every declaration on disk, active or not */
	private static $all_declarations = null;

	/** @var array<string,array>|null test seam standing in for the plugin scan */
	private static $plugin_declarations_for_tests = null;

	/** @var string|null the consumer whose bootstrap is being required right now */
	private static $loading = null;

	/** @var array<string,array<string,int>> consumer => obligation => registrations */
	private static $registrations = array();

	/**
	 * The merged, ordered registry of consumers whose hooks should load on this
	 * request: core entries plus every ACTIVE plugin's, sorted by `order`
	 * ascending with the consumer name breaking ties.
	 *
	 * Sorting is not cosmetic. Mail parsing must precede AI judging (an unparsed
	 * message has no fields to read), and plugin iteration order is not a
	 * contract, so the order a consumer declares is the order it loads and the
	 * order VaultDeferredWork drains in.
	 *
	 * @return array<string,array{name:string,bootstrap:string,path:string,order:int,reseals:bool,caches:bool,plugin:string}>
	 */
	public static function registered(): array {
		if (self::$registry !== null) {
			return self::$registry;
		}
		$merged = array();
		$all = self::allDeclarations();
		foreach ($all as $name => $declaration) {
			if ($declaration['plugin'] !== '' && !$declaration['active']) {
				continue;
			}
			$merged[$name] = $declaration;
		}
		uasort($merged, function ($a, $b) {
			if ($a['order'] === $b['order']) {
				return strcmp($a['name'], $b['name']);
			}
			return $a['order'] < $b['order'] ? -1 : 1;
		});
		if (self::$plugins_unread) {
			return $merged;   // not kept: read again at the next ask
		}
		return self::$registry = $merged;
	}

	/**
	 * Every declaration on disk, INCLUDING installed-but-inactive plugins.
	 *
	 * Only one caller wants this: the rotation guard. Deactivating a plugin
	 * removes its callbacks but not its sealed rows, so rotating past a
	 * deactivated consumer is the same silent data loss the declared-and-missing
	 * guard exists to prevent. A deactivated plugin's plugin.json is still on
	 * disk, so the obligation is still readable. Everywhere else the runtime
	 * registry excludes inactive plugins, per the DirectKinds idiom.
	 */
	public static function allDeclarations(): array {
		if (self::$all_declarations !== null) {
			return self::$all_declarations;
		}
		$merged = array();

		// The core file ships with the tree, so its absence or corruption is a
		// broken deploy — and tolerating it silently would be the quiet version of
		// the exact loss this registry exists to prevent: the core consumers'
		// onReseal hooks would never load AND the rotation guard would see no
		// declaration to refuse on, so a rotation would retire the generation
		// Drive's file keys sit on. Refuse loudly instead; a single unusable
		// ENTRY is still skipped per-entry by normalize().
		$core_file = PathHelper::getIncludePath('vault_consumers.json');
		$decoded = is_file($core_file)
			? json_decode((string)file_get_contents($core_file), true)
			: null;
		if (!is_array($decoded)) {
			$problem = is_file($core_file) ? 'is not valid JSON' : 'is missing';
			error_log('[VaultConsumers] vault_consumers.json ' . $problem
				. ' — the deploy is incomplete. Restore the file from the release archive.');
			throw new RuntimeException('The vault consumer registry (vault_consumers.json) ' . $problem . '.');
		}
		foreach (array_merge($decoded, self::$core_extra_for_tests) as $name => $declaration) {
			$normalized = self::normalize($name, $declaration, '', true);
			if ($normalized !== null) {
				$merged[$normalized['name']] = $normalized;
			}
		}

		try {
			foreach (self::pluginDeclarations() as $plugin_name => $entry) {
				$bootstrap = isset($entry['bootstrap']) && is_string($entry['bootstrap'])
					? trim($entry['bootstrap']) : '';
				$normalized = null;
				if ($entry['declaration'] !== null) {
					$normalized = self::normalize((string)$plugin_name, $entry['declaration'],
						(string)$plugin_name, !empty($entry['active']), $bootstrap);
				}
				$lists = isset($entry['lists']) && is_array($entry['lists']) ? $entry['lists'] : null;
				$owes = $lists !== null && ($lists['unreadable'] || $lists['reseals'] || $lists['caches'] || $lists['client_reseals']);
				if ($normalized === null && ($bootstrap !== '' || $owes)) {
					// A plugin whose entries imply obligations it did not flag, or
					// one that carries the retired `bootstrap` key (or whose
					// vaultConsumer block was unusable).
					$normalized = self::bootstrapOnlyEntry((string)$plugin_name, $bootstrap,
						!empty($entry['active']));
				}
				if ($normalized === null) {
					continue;
				}
				if ($lists !== null) {
					// What the manifest lists is owed, flag or no flag. A manifest
					// that does not parse owes a re-seal: unknown reads as "holds
					// sealed rows" (and every client scope, see unmetClientReseals()).
					$normalized['unreadable'] = !empty($lists['unreadable']);
					$normalized['reseals'] = $normalized['reseals'] || $lists['reseals'] || $normalized['unreadable'];
					$normalized['caches'] = $normalized['caches'] || $lists['caches'];
					$normalized['client_reseals'] = array_values(array_unique(array_merge(
						$normalized['client_reseals'], self::scopeList($lists['client_reseals']))));
				}
				if (!empty($normalized['retired_bootstrap']) && $normalized['active']) {
					// What its file registered is not known and does not run: it
					// may have re-sealed rows, so it owes a re-seal until the key
					// is gone and its manifest says what it holds.
					$normalized['reseals'] = true;
				}
				if (isset($merged[$normalized['name']])) {
					// A plugin cannot take over a core consumer's name: the two
					// would fight over one bootstrap slot and one obligation set.
					error_log('[VaultConsumers] plugin "' . $plugin_name . '" declares a consumer name core '
						. 'already ships; the plugin declaration is skipped.');
					continue;
				}
				$merged[$normalized['name']] = $normalized;
			}
		} catch (\Throwable $e) {
			// Which plugins hold sealed rows is not known. Not kept, and the
			// rotation guards refuse until it can be read (unmetObligations()).
			error_log('[VaultConsumers] plugin consumer registry read failed: ' . $e->getMessage());
			self::$plugins_unread = true;
			return $merged;
		}

		self::$plugins_unread = false;
		return self::$all_declarations = $merged;
	}

	/** One consumer's declaration, or null when nothing declares that name. */
	public static function declaration(string $name): ?array {
		$all = self::allDeclarations();
		return $all[$name] ?? null;
	}

	/**
	 * Publish the consumer whose bootstrap is about to be required, so the
	 * onReseal()/onWipe() calls inside it attribute to it. Always paired with
	 * endLoading() in a finally block — a bootstrap that throws must not leave
	 * the next one's registrations credited to it.
	 */
	public static function beginLoading(string $name): void {
		self::$loading = $name;
	}

	public static function endLoading(): void {
		self::$loading = null;
	}

	/**
	 * Where a hook registered in code right now sorts among all hooks: the
	 * loading consumer's order and name. A registration made outside the
	 * loader (a test wiring a callback directly) sorts last.
	 *
	 * @return array{0:int,1:string}
	 */
	public static function loadingPosition(): array {
		if (self::$loading === null) {
			return array(PHP_INT_MAX, '');
		}
		$declaration = self::declaration(self::$loading);
		return array($declaration !== null ? (int)$declaration['order'] : self::DEFAULT_ORDER, self::$loading);
	}

	/** Record that the consumer loading now registered a client-custody resealer for $scope. */
	public static function noteClientReseal(string $scope): void {
		self::noteRegistration('client_reseals:' . $scope);
	}

	/**
	 * Consumers that owe `client_reseals` for $scope and do not meet it (a core
	 * consumer registered no VaultUnlock::clientReseal(); a plugin's entries
	 * for the scope are missing or not all usable; a plugin whose manifest
	 * does not parse), with whether each is an installed-but-inactive plugin. A plugin never activated here holds nothing
	 * under the scope and is left out, as the server rotation guard does.
	 * Callers load the bootstraps first.
	 *
	 * @return array<string,bool> consumer => is an inactive plugin
	 */
	public static function unmetClientReseals(string $scope): array {
		$unmet = array();
		$all = self::allDeclarations();
		if (self::$plugins_unread) {
			$unmet[self::PLUGINS_UNREAD] = false;
		}
		foreach ($all as $name => $declaration) {
			if (empty($declaration['unreadable']) && !in_array($scope, $declaration['client_reseals'] ?? array(), true)) {
				continue;
			}
			if (self::meets($name, $declaration, 'client_reseals', $scope)) {
				continue;
			}
			$inactive = ($declaration['plugin'] !== '' && !$declaration['active']);
			if ($inactive && !self::pluginEverActivated($declaration['plugin'])) {
				continue;
			}
			$unmet[$name] = $inactive;
		}
		return $unmet;
	}

	/**
	 * Record that the consumer currently loading registered a callback covering
	 * $obligation. A registration made outside any loading context (a test
	 * wiring a callback directly) attributes to nobody and satisfies nothing,
	 * which is the honest answer rather than crediting it to whoever happened to
	 * load last.
	 */
	public static function noteRegistration(string $obligation): void {
		if (self::$loading === null) {
			return;
		}
		$name = self::$loading;
		if (!isset(self::$registrations[$name])) {
			self::$registrations[$name] = array();
		}
		self::$registrations[$name][$obligation] = (self::$registrations[$name][$obligation] ?? 0) + 1;
	}

	/**
	 * How many callbacks each consumer registered, per obligation. A consumer
	 * that registered two (mailbox composes the generic model reseal alongside
	 * its bespoke DKIM pass) reads as 2, not as "registered".
	 *
	 * @return array<string,array<string,int>>
	 */
	public static function registrationCounts(): array {
		return self::$registrations;
	}

	/**
	 * Which declared obligations nobody registered for, per consumer. Callers
	 * must have loaded the bootstraps first — VaultUnlock::loadConsumerBootstraps().
	 *
	 * $include_inactive adds installed-but-inactive plugin declarations, which
	 * by construction registered nothing. Only the rotation guard passes true.
	 *
	 * @return array<string,string[]> consumer => obligations with no callback
	 */
	public static function unmetObligations(bool $include_inactive = false): array {
		$unmet = array();
		$source = $include_inactive ? self::allDeclarations() : self::registered();
		if (self::$plugins_unread) {
			// A switched-off plugin with sealed rows may be among the unread.
			$unmet[self::PLUGINS_UNREAD] = array(self::OBLIGATION_RESEAL);
		}
		foreach ($source as $name => $declaration) {
			$missing = array();
			foreach (array(self::OBLIGATION_RESEAL, self::OBLIGATION_CACHES) as $obligation) {
				if (!$declaration[$obligation]) {
					continue;
				}
				if (!self::meets($name, $declaration, $obligation)) {
					$missing[] = $obligation;
				}
			}
			if ($missing) {
				$unmet[$name] = $missing;
			}
		}
		return $unmet;
	}

	/**
	 * Is one consumer's obligation met? A core consumer by the callbacks its
	 * bootstrap registered; a plugin by its manifest entries, and only while
	 * it is active (a switched-off plugin's hooks do not run).
	 */
	private static function meets(string $name, array $declaration, string $obligation, ?string $scope = null): bool {
		if ($declaration['plugin'] === '') {
			$key = $scope === null ? $obligation : $obligation . ':' . $scope;
			return (self::$registrations[$name][$key] ?? 0) > 0;
		}
		if (!$declaration['active'] || !empty($declaration['unreadable'])) {
			return false;
		}
		return VaultDeclaredHooks::meets($declaration['plugin'], $obligation, $scope);
	}

	/**
	 * Has this plugin EVER been activated on this instance?
	 *
	 * The rotation guard's refusal for an inactive resealer exists because
	 * "deactivated" removes callbacks but not sealed rows. A plugin that was
	 * never switched on here has no rows — often not even tables — so refusing
	 * for it would make rotation permanently unavailable on every deployment
	 * that ships the plugin's code without using the feature. Activation history
	 * is the cheap, table-agnostic way to tell the two apart: plg_activated_time
	 * is nulled on deactivation, but plg_last_activated_time/-deactivated_time
	 * survive it.
	 *
	 * When the answer is unknowable (mid-install, the plugins table absent) this
	 * says YES — the refusing direction, because the guard errs toward
	 * protecting content.
	 */
	public static function pluginEverActivated(string $plugin_name): bool {
		if (self::$ever_activated_for_tests !== null) {
			return !empty(self::$ever_activated_for_tests[$plugin_name]);
		}
		// A test that fakes the plugin scan means its declarations to be taken at
		// face value; an inactive fake is the deactivated-after-use scenario
		// unless the test says otherwise through the seam above.
		if (self::$plugin_declarations_for_tests !== null) {
			return true;
		}
		try {
			$stmt = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT 1 FROM plg_plugins WHERE plg_name = ?
				  AND (plg_activated_time IS NOT NULL
				   OR plg_last_activated_time IS NOT NULL
				   OR plg_last_deactivated_time IS NOT NULL) LIMIT 1');
			$stmt->execute(array($plugin_name));
			return (bool)$stmt->fetchColumn();
		} catch (\Throwable $e) {
			return true;
		}
	}

	/** @var array<string,bool>|null test seam standing in for the activation-history lookup */
	private static $ever_activated_for_tests = null;

	/** Fake activation history for tests. Pass null to read plg_plugins again. */
	public static function setPluginEverActivatedForTests(?array $by_plugin): void {
		self::$ever_activated_for_tests = $by_plugin;
	}

	/**
	 * plugin name => ['declaration' => the vaultConsumer block or null,
	 * 'active' => bool, 'bootstrap' => the top-level plugin.json bootstrap key
	 * or null, 'lists' => what its manifest's entries imply
	 * (VaultDeclaredHooks::manifestLists())], for every plugin on disk that
	 * declares any of them or whose manifest does not parse. Inactive ones
	 * are carried because the rotation guard needs them; everything else
	 * filters them out.
	 */
	private static function pluginDeclarations(): array {
		if (self::$plugin_declarations_for_tests !== null) {
			return self::$plugin_declarations_for_tests;
		}
		$declarations = array();
		foreach (PluginHelper::getAvailablePlugins() as $plugin_name => $plugin) {
			$declaration = $plugin->get('vaultConsumer', null);
			// The retired key, whatever its value: PluginContracts::errorsFor()
			// refuses the key itself, and this agrees with it.
			$manifest = PluginContracts::manifestFor((string)$plugin_name);
			$bootstrap = (is_array($manifest) && array_key_exists('bootstrap', $manifest)) ? 'bootstrap' : null;
			$lists = VaultDeclaredHooks::manifestLists((string)$plugin_name);
			if ($declaration === null && $bootstrap === null
					&& !$lists['unreadable'] && !$lists['reseals'] && !$lists['caches'] && !$lists['client_reseals']) {
				continue;
			}
			$declarations[(string)$plugin_name] = array(
				'declaration' => $declaration,
				'active'      => PluginHelper::isPluginActive((string)$plugin_name),
				'bootstrap'   => $bootstrap,
				'lists'       => $lists,
			);
		}
		// A plugin folder whose plugin.json does not parse is not among the
		// available plugins, and what it holds is unknown.
		foreach ((array)glob(PathHelper::getIncludePath('plugins') . '/*/plugin.json') as $path) {
			$plugin_name = basename(dirname((string)$path));
			if (isset($declarations[$plugin_name])) {
				continue;
			}
			$lists = VaultDeclaredHooks::manifestLists($plugin_name);
			if (!$lists['unreadable']) {
				continue;
			}
			// From the rows: isPluginActive() cannot load this manifest and says no.
			$active = in_array($plugin_name, PluginHelper::activePluginNames(), true);
			$declarations[$plugin_name] = array('declaration' => null, 'active' => $active, 'bootstrap' => null, 'lists' => $lists);
		}
		return $declarations;
	}

	/** @var array<string,mixed> core consumers a test adds to vault_consumers.json's */
	private static $core_extra_for_tests = array();

	/**
	 * Add core consumers to the ones vault_consumers.json declares, as name =>
	 * declaration in that file's form, so a test can load a fixture bootstrap
	 * through the loader. An empty array removes them.
	 *
	 * @throws LogicException outside the CLI
	 */
	public static function addCoreConsumersForTests(array $by_name): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('VaultConsumers::addCoreConsumersForTests is for test processes only.');
		}
		self::$core_extra_for_tests = $by_name;
		self::$registry = null;
		self::$all_declarations = null;
	}

	/**
	 * Stand in for the plugin scan so a test can exercise the merge, the ordering
	 * and the obligation checks without installing plugins. Pass null to go back
	 * to reading real plugin.json files.
	 */
	public static function setPluginDeclarationsForTests(?array $by_plugin): void {
		self::$plugin_declarations_for_tests = $by_plugin;
		self::$registry = null;
		self::$all_declarations = null;
	}

	/**
	 * Normalize one declaration; null when it is unusable (logged and skipped,
	 * never fatal — a broken consumer declaration must not take the site down).
	 *
	 * A CORE entry carries its own bootstrap (string shorthand allowed). A
	 * PLUGIN entry carries its obligations and its order and has no file to
	 * load: its path is empty. $plugin_bootstrap is its retired top-level
	 * `bootstrap` key, kept only so the loader can say it was not run.
	 */
	private static function normalize($name, $declaration, string $plugin, bool $active,
			string $plugin_bootstrap = ''): ?array {
		$name = self::normalizeName((string)$name);
		if ($name === '') {
			error_log('[VaultConsumers] a consumer declares an unusable name; skipped.');
			return null;
		}
		if ($plugin === '') {
			if (is_string($declaration)) {
				$declaration = array('bootstrap' => $declaration);
			}
			if (!is_array($declaration) || empty($declaration['bootstrap'])) {
				error_log('[VaultConsumers] consumer "' . $name . '" declares no bootstrap; skipped.');
				return null;
			}
			$bootstrap = ltrim((string)$declaration['bootstrap'], '/');
			$path = PathHelper::getIncludePath($bootstrap);
		} else {
			if (is_string($declaration)) {
				error_log('[VaultConsumers] plugin "' . $plugin . '" declares vaultConsumer as a string; '
					. 'vaultConsumer carries only order/reseals/caches/client_reseals. The block is ignored.');
				return null;
			}
			if (!is_array($declaration)) {
				error_log('[VaultConsumers] consumer "' . $name . '" has an unusable declaration; skipped.');
				return null;
			}
			$bootstrap = ltrim($plugin_bootstrap, '/');
			$path = '';
		}

		$order = isset($declaration['order']) && is_numeric($declaration['order'])
			? (int)$declaration['order'] : self::DEFAULT_ORDER;

		return array(
			'name'      => $name,
			'bootstrap' => $bootstrap,
			'path'      => $path,
			'retired_bootstrap' => ($plugin !== '' && $bootstrap !== ''),
			'order'     => $order,
			'reseals'   => !empty($declaration[self::OBLIGATION_RESEAL]),
			'caches'    => !empty($declaration[self::OBLIGATION_CACHES]),
			'client_reseals' => self::scopeList($declaration['client_reseals'] ?? array()),
			'plugin'    => $plugin,
			'active'    => $active,
		);
	}

	/** A declared list of client-custody scope names, cleaned; anything else is dropped. */
	private static function scopeList($raw): array {
		$out = array();
		foreach (is_array($raw) ? $raw : array() as $scope) {
			if (is_string($scope) && preg_match('/^[a-z0-9_]{1,32}$/', $scope)) {
				$out[] = $scope;
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * The registry entry for a plugin with no usable vaultConsumer block: one
	 * whose manifest entries imply what it owes, or one that carries the
	 * retired `bootstrap` key. Default order.
	 */
	private static function bootstrapOnlyEntry(string $plugin, string $bootstrap, bool $active): ?array {
		$name = self::normalizeName($plugin);
		if ($name === '') {
			error_log('[VaultConsumers] a plugin bootstrap declares an unusable name; skipped.');
			return null;
		}
		$bootstrap = ltrim($bootstrap, '/');
		return array(
			'name'      => $name,
			'bootstrap' => $bootstrap,
			'path'      => '',
			'retired_bootstrap' => ($bootstrap !== ''),
			'order'     => self::DEFAULT_ORDER,
			'reseals'   => false,
			'caches'    => false,
			'client_reseals' => array(),
			'plugin'    => $plugin,
			'active'    => $active,
		);
	}

	private static function normalizeName(string $name): string {
		$name = strtolower(trim($name));
		return preg_match('/^[a-z0-9_]{1,64}$/', $name) ? $name : '';
	}

	/**
	 * Read the active set again: a plugin activated in this process is then
	 * one of registered(). Registrations already made stand.
	 */
	public static function forgetActiveSet(): void {
		self::$registry = null;
		self::$all_declarations = null;
	}

	/** Drop every cache and attribution. Tests only. */
	public static function resetForTests(): void {
		self::$registry = null;
		self::$all_declarations = null;
		self::$loading = null;
		self::$registrations = array();
		self::$plugin_declarations_for_tests = null;
		self::$ever_activated_for_tests = null;
		self::$core_extra_for_tests = array();
	}
}
?>
