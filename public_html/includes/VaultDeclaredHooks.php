<?php
/**
 * VaultDeclaredHooks - what the active plugins plug into the Sealed Vault,
 * read from their manifests (docs/sealed_vault.md § Registering a consumer).
 *
 * A plugin lists its vault hooks under `contracts` in plugin.json and runs no
 * code to say so. Ten contracts, all internal (contracts.json):
 *
 *   vault_reseal                  a re-seal the plugin wrote: class, method
 *   vault_reseal_model            a model re-sealed the ordinary way: class
 *   vault_wipe                    clears in-window plaintext at a lock: class, method
 *   vault_window_caps             a say in the window's length: class, method
 *   vault_client_reseal           what a browser-held key's rotation re-seals:
 *                                 scope, and a model class or a script
 *   vault_client_rotation         told when that key is made or rotates: scope, class, method
 *   vault_client_rotation_commit  may refuse that rotation's commit: scope, class, method
 *   vault_deferred_work           work for an open window: id, class, has_work, drain,
 *                                 lane, foreground
 *   file_decrypt                  opens its sealed files whole: source, class, method
 *   file_decrypt_stream           opens them a span at a time: source, class, method
 *
 * This is the one reader of those ten. VaultUnlock, VaultDeferredWork, File
 * and VaultConsumers ask it; core's own consumers (vault_consumers.json)
 * register in code and are not read here.
 *
 * § Order. A plugin's hooks carry its `vaultConsumer.order` (default 100),
 * then its name, then the order written in the manifest. Within one plugin
 * the re-seals it wrote come first, in manifest order, then its models as
 * one model re-seal. The caller merges core's registrations in by the same
 * order, so the list is the same list on every request: VaultChainSweep
 * stores a position in it.
 *
 * § Failing closed. Nothing here throws. get() says what could not be read:
 * 'unreadable' when the active plugins (or who built them) cannot be read at
 * all, and 'unusable' naming each plugin that lists a contract without every
 * entry being read and callable, or whose manifest does not parse. Each read
 * site decides what that means, always in the closed direction: a rotation
 * refuses, the window takes the hardened caps, a rotation commit is refused,
 * a file is answered 503 (sourceBlocked()), which covers every tag of a
 * plugin with an unusable file hook, sealed or not. A wipe and a rotation
 * listener cannot refuse and log.
 *
 * A manifest that does not parse counts against every contract here. The
 * reader's sole() takes such a plugin for nobody, because what it guards is
 * a send that falls back to what the site did before; what this guards is
 * content that a rotation makes unreadable for good.
 *
 * An obligation (vaultConsumer: reseals, caches, client_reseals) is met by
 * entries: meets(). No read site relies on the activation check (errorsFor())
 * having run, because a release replaces a manifest after activation.
 *
 * @version 1.2 - deployFaults(): what an upgrade's check asks, a plugin Joinery did not build named and not judged
 * @version 1.1 - an active plugin carrying the retired bootstrap key is unusable for every vault contract
 * @version 1.0
 */
class VaultDeclaredHooks {

	/** Why a plugin is unusable: its manifest carries the retired top-level `bootstrap` key. */
	const UNUSABLE_BOOTSTRAP = 'bootstrap';

	const CONTRACTS = array(
		'vault_reseal', 'vault_reseal_model', 'vault_wipe', 'vault_window_caps',
		'vault_client_reseal', 'vault_client_rotation', 'vault_client_rotation_commit',
		'vault_deferred_work', 'file_decrypt', 'file_decrypt_stream',
	);

	/** Obligation => the contracts whose entries meet it. */
	const OBLIGATION_CONTRACTS = array(
		'reseals' => array('vault_reseal', 'vault_reseal_model'),
		'caches'  => array('vault_wipe'),
	);

	/** @var array|null what get() built */
	private static $built = null;

	/** @var int|null the reader's generation $built was read at */
	private static $built_generation = null;

	/**
	 * Everything the active plugins declare, built once per reader generation.
	 *
	 * @return array{
	 *   unreadable: ?string,
	 *   unusable: array<string,array<string,string>>,
	 *   reseals: array<int,array{plugin:string,order:int,callback:callable}>,
	 *   wipes: array<int,array{plugin:string,order:int,callback:callable}>,
	 *   caps: array<int,array{plugin:string,order:int,callback:callable}>,
	 *   client_reseals: array<string,array{classes:string[],scripts:string[],plugins:array<string,true>}>,
	 *   rotation: array<string,callable[]>,
	 *   rotation_commit: array<string,callable[]>,
	 *   work: array<int,array>,
	 *   decrypt: array<string,callable>,
	 *   stream: array<string,callable>
	 * }
	 */
	public static function get(): array {
		$generation = PluginContracts::generation();
		if (self::$built !== null && self::$built_generation === $generation) {
			return self::$built;
		}
		$built = self::emptySet();
		$kept = true;
		try {
			$read = array();
			foreach (self::CONTRACTS as $contract) {
				$read[$contract] = PluginContracts::entriesOrFail($contract);
				$built['unusable'][$contract] = PluginContracts::unusableIn($contract);
			}
			// An active plugin that carries the retired `bootstrap` key expected
			// that file to register its hooks. It is not run, so what the plugin
			// holds is not known: unusable for every contract here.
			foreach (VaultConsumers::registered() as $entry) {
				if (!empty($entry['retired_bootstrap'])) {
					foreach (self::CONTRACTS as $contract) {
						$built['unusable'][$contract][$entry['plugin']] = self::UNUSABLE_BOOTSTRAP;
					}
				}
			}
			self::build($built, $read);
		} catch (Throwable $e) {
			// Nothing is known. Not kept: the next ask reads again.
			$built = self::emptySet();
			$built['unreadable'] = $e->getMessage();
			$kept = false;
			error_log('[VaultDeclaredHooks] the declared vault hooks could not be read: ' . $e->getMessage());
		}
		if ($kept) {
			self::$built = $built;
			self::$built_generation = $generation;
		}
		return $built;
	}

	/**
	 * The plugins that list any of $contracts without every entry usable, each
	 * with the reader's reason. Empty when all was read. A caller checks
	 * get()['unreadable'] first: this is empty then too.
	 *
	 * @param string[] $contracts
	 * @return array<string,string>
	 */
	public static function unusable(array $contracts): array {
		$hooks = self::get();
		$out = array();
		foreach ($contracts as $contract) {
			$out += $hooks['unusable'][$contract] ?? array();
		}
		return $out;
	}

	/**
	 * Is one active plugin's obligation met by what it declares: at least one
	 * entry, and every entry it lists read and callable? $scope names the
	 * client-custody scope for 'client_reseals'. False when anything could not
	 * be read.
	 */
	public static function meets(string $plugin, string $obligation, ?string $scope = null): bool {
		$hooks = self::get();
		if ($hooks['unreadable'] !== null) {
			return false;
		}
		if ($obligation === 'client_reseals') {
			return !isset($hooks['unusable']['vault_client_reseal'][$plugin])
				&& $scope !== null && isset($hooks['client_reseals'][$scope]['plugins'][$plugin]);
		}
		$contracts = self::OBLIGATION_CONTRACTS[$obligation] ?? null;
		if ($contracts === null) {
			return false;
		}
		foreach ($contracts as $contract) {
			if (isset($hooks['unusable'][$contract][$plugin])) {
				return false;
			}
		}
		$list = $obligation === 'reseals' ? $hooks['reseals'] : $hooks['wipes'];
		foreach ($list as $hook) {
			if ($hook['plugin'] === $plugin) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What is wrong with the vault hooks of the active plugins Joinery built,
	 * for the check an upgrade makes on the code it has just put in place
	 * (tests/deploy/bootstrap_test.php): 'unusable', one line for each contract
	 * a plugin lists without every entry read and callable, and 'unmet', what
	 * VaultConsumers::unmetObligations() says.
	 *
	 * A plugin Joinery did not build is in neither, and is named in 'not_ours'
	 * when it would have been: nothing reads its entries on any release, and
	 * no release replaces its files, so the site was like that before the
	 * upgrade and stays like that when the upgrade is taken back. Every read
	 * site still takes the closed answer for it.
	 *
	 * Empty lists when get() says 'unreadable'; the caller looks there first.
	 *
	 * @return array{unusable:string[],unmet:array<string,string[]>,not_ours:string[]}
	 * @throws RuntimeException when who built the plugins cannot be read
	 */
	public static function deployFaults(): array {
		$out = array('unusable' => array(), 'unmet' => array(), 'not_ours' => array());
		foreach (self::get()['unusable'] as $contract => $plugins) {
			foreach ($plugins as $plugin => $why) {
				if (PluginContracts::isOurs((string)$plugin)) {
					$out['unusable'][] = $plugin . ' (' . $contract . ': ' . $why . ')';
				} else {
					$out['not_ours'][(string)$plugin] = (string)$plugin;
				}
			}
		}
		foreach (VaultConsumers::unmetObligations() as $name => $missing) {
			$plugin = (string)(VaultConsumers::declaration((string)$name)['plugin'] ?? '');
			if ($plugin === '' || PluginContracts::isOurs($plugin)) {
				$out['unmet'][$name] = $missing;
			} else {
				$out['not_ours'][$plugin] = $plugin;
			}
		}
		$out['not_ours'] = array_values($out['not_ours']);
		return $out;
	}

	/**
	 * What a plugin's manifest on disk lists, without asking whether the plugin
	 * is active or its entries usable: the obligations its entries imply. For
	 * the rotation guard, which must count a switched-off plugin's sealed rows.
	 * 'unreadable' is true when there is a plugin.json and it does not parse,
	 * or its `contracts` block is not an object: what it holds is unknown.
	 *
	 * @return array{unreadable:bool,reseals:bool,caches:bool,client_reseals:string[]}
	 */
	public static function manifestLists(string $plugin): array {
		$out = array('unreadable' => false, 'reseals' => false, 'caches' => false, 'client_reseals' => array());
		$manifest = PluginContracts::manifestFor($plugin);
		if ($manifest === null) {
			return $out;
		}
		if ($manifest === false) {
			$out['unreadable'] = true;
			return $out;
		}
		if (!array_key_exists('contracts', $manifest)) {
			return $out;
		}
		$block = $manifest['contracts'];
		if (!is_array($block) || ($block !== array() && array_is_list($block))) {
			$out['unreadable'] = true;
			return $out;
		}
		foreach (self::OBLIGATION_CONTRACTS as $obligation => $contracts) {
			foreach ($contracts as $contract) {
				if (!empty($block[$contract])) {
					$out[$obligation] = true;
				}
			}
		}
		$listed = $block['vault_client_reseal'] ?? array();
		foreach (is_array($listed) ? $listed : array() as $entry) {
			$scope = is_array($entry) ? ($entry['scope'] ?? null) : null;
			if (is_string($scope) && preg_match('/^[a-z0-9_]{1,32}$/', $scope) && !in_array($scope, $out['client_reseals'], true)) {
				$out['client_reseals'][] = $scope;
			}
		}
		return $out;
	}

	/**
	 * What is wrong with one plugin's vault declarations, for the check that
	 * runs when a plugin is validated, switched on or synced: an obligation
	 * flag with no entry, an entry with no flag (the guard for a switched-off
	 * plugin reads the flag), and an entry this reader would leave out. Empty
	 * when nothing is.
	 *
	 * @return string[]
	 */
	public static function errorsFor(string $plugin): array {
		$manifest = PluginContracts::manifestFor($plugin);
		if (!is_array($manifest)) {
			return array();   // the manifest check says so
		}
		$block = $manifest['contracts'] ?? array();
		if (!is_array($block) || ($block !== array() && array_is_list($block))) {
			$block = array();   // PluginContracts::errorsFor() says so
		}
		$flags = is_array($manifest['vaultConsumer'] ?? null) ? $manifest['vaultConsumer'] : array();
		$lists = self::manifestLists($plugin);
		$errors = array();

		foreach (array('reseals' => 'vault_reseal or vault_reseal_model', 'caches' => 'vault_wipe') as $obligation => $names) {
			if (!empty($flags[$obligation]) && !$lists[$obligation]) {
				$errors[] = "vaultConsumer '{$obligation}' is true and contracts lists no {$names} entry";
			}
			if (empty($flags[$obligation]) && $lists[$obligation]) {
				$errors[] = "contracts lists a {$names} entry and vaultConsumer '{$obligation}' is not true";
			}
		}
		$flag_scopes = array();
		foreach (is_array($flags['client_reseals'] ?? null) ? $flags['client_reseals'] : array() as $scope) {
			if (is_string($scope)) $flag_scopes[] = $scope;
		}
		foreach (array_diff($flag_scopes, $lists['client_reseals']) as $scope) {
			$errors[] = "vaultConsumer 'client_reseals' names '{$scope}' and contracts lists no vault_client_reseal entry for it";
		}
		foreach (array_diff($lists['client_reseals'], $flag_scopes) as $scope) {
			$errors[] = "contracts lists a vault_client_reseal entry for '{$scope}' and vaultConsumer 'client_reseals' does not name it";
		}

		foreach (self::CONTRACTS as $contract) {
			$listed = $block[$contract] ?? array();
			foreach (is_array($listed) ? $listed : array() as $entry) {
				if (!is_array($entry)) continue;
				$problem = self::shapeProblem($contract, $entry, $plugin);
				if ($problem !== null) {
					$errors[] = "contracts '{$contract}': {$problem}";
				}
			}
		}
		return $errors;
	}

	/**
	 * Must a file with this origin tag be refused because who opens it is not
	 * known? True when the tag is not core's and: the declared hooks could not
	 * be read at all; or the plugin whose manifest declares the tag lists a
	 * file hook that was not read; or the tag is in no catalog while an active
	 * plugin's manifest does not parse (it may be that plugin's). Its stored
	 * bytes may be ciphertext, and are never served as they are.
	 */
	public static function sourceBlocked($source): bool {
		// (A plugin carrying the retired bootstrap key is unusable for the file
		// contracts too, so its own tags are refused by the rule below.)
		if (!is_string($source) || $source === '' || isset(File::core_source_catalog()[$source])) {
			return false;
		}
		$hooks = self::get();
		if ($hooks['unreadable'] !== null) {
			return true;
		}
		$unusable = self::unusable(array('file_decrypt', 'file_decrypt_stream'));
		if ($unusable === array()) {
			return false;
		}
		$orphan = !isset(FileSourceDeclarations::catalog()[$source]);
		foreach ($unusable as $plugin => $why) {
			// The plugin's own tags, whichever way it is unusable: a manifest
			// whose vault entries are unusable still lists its file tags.
			if (in_array($source, FileSourceDeclarations::tagsOf($plugin), true)) {
				return true;
			}
			// One whose manifest cannot be read declares nothing readable.
			if ($why === PluginContracts::UNUSABLE_MANIFEST && $orphan) {
				return true;
			}
		}
		return false;
	}

	/** Read everything again on the next ask. Tests only. */
	public static function resetForTests(): void {
		self::$built = null;
		self::$built_generation = null;
	}

	// ── internals ───────────────────────────────────────────────────────────

	private static function emptySet(): array {
		return array(
			'unreadable' => null,
			'unusable' => array_fill_keys(self::CONTRACTS, array()),
			'reseals' => array(), 'wipes' => array(), 'caps' => array(),
			'client_reseals' => array(), 'rotation' => array(), 'rotation_commit' => array(),
			'work' => array(), 'decrypt' => array(), 'stream' => array(),
		);
	}

	/** Turn the entries the reader returned into callables, in order. */
	private static function build(array &$built, array $read): void {
		$orders = array();
		$order_of = function (string $plugin) use (&$orders): int {
			if (!isset($orders[$plugin])) {
				$declaration = VaultConsumers::declaration(strtolower($plugin));
				$orders[$plugin] = $declaration !== null ? (int)$declaration['order'] : VaultConsumers::DEFAULT_ORDER;
			}
			return $orders[$plugin];
		};
		// An entry this reader will not use leaves its plugin unusable for the contract.
		$usable = function (string $contract, array $entry) use (&$built): bool {
			$problem = self::shapeProblem($contract, $entry, (string)$entry['_plugin']);
			if ($problem === null) {
				foreach (array('method', 'has_work', 'drain') as $field) {
					if (isset($entry[$field]) && PluginContracts::callableOf($entry, $field) === null) {
						$problem = (string)$entry['class'] . '::' . (string)$entry[$field] . ' cannot be called';
					}
				}
			}
			if ($problem === null) {
				return true;
			}
			$built['unusable'][$contract][$entry['_plugin']] = PluginContracts::UNUSABLE_ENTRIES;
			error_log("[VaultDeclaredHooks] plugin '{$entry['_plugin']}' contracts '{$contract}': {$problem}; the entry is not used.");
			return false;
		};

		// Re-seals: a plugin's own first, then its models as one model re-seal.
		$own = array();
		$models = array();
		foreach ($read['vault_reseal'] as $entry) {
			if ($usable('vault_reseal', $entry)) {
				$own[$entry['_plugin']][] = array($entry['class'], $entry['method']);
			}
		}
		foreach ($read['vault_reseal_model'] as $entry) {
			if ($usable('vault_reseal_model', $entry)) {
				$models[$entry['_plugin']][] = $entry['class'];
			}
		}
		foreach (array_unique(array_merge(array_keys($own), array_keys($models))) as $plugin) {
			foreach ($own[$plugin] ?? array() as $callback) {
				$built['reseals'][] = array('plugin' => $plugin, 'order' => $order_of($plugin), 'callback' => $callback);
			}
			if (!empty($models[$plugin])) {
				$built['reseals'][] = array('plugin' => $plugin, 'order' => $order_of($plugin),
					'callback' => VaultUnlock::modelReseal($models[$plugin]));
			}
		}
		self::sort($built['reseals']);

		foreach (array('vault_wipe' => 'wipes', 'vault_window_caps' => 'caps') as $contract => $key) {
			foreach ($read[$contract] as $entry) {
				if ($usable($contract, $entry)) {
					$built[$key][] = array('plugin' => $entry['_plugin'], 'order' => $order_of($entry['_plugin']),
						'callback' => array($entry['class'], $entry['method']));
				}
			}
			self::sort($built[$key]);
		}

		foreach ($read['vault_client_reseal'] as $entry) {
			if (!$usable('vault_client_reseal', $entry)) continue;
			$scope = $entry['scope'];
			if (!isset($built['client_reseals'][$scope])) {
				$built['client_reseals'][$scope] = array('classes' => array(), 'scripts' => array(), 'plugins' => array());
			}
			if (isset($entry['class']) && !in_array($entry['class'], $built['client_reseals'][$scope]['classes'], true)) {
				$built['client_reseals'][$scope]['classes'][] = $entry['class'];
			}
			if (isset($entry['script']) && !in_array($entry['script'], $built['client_reseals'][$scope]['scripts'], true)) {
				$built['client_reseals'][$scope]['scripts'][] = $entry['script'];
			}
			$built['client_reseals'][$scope]['plugins'][$entry['_plugin']] = true;
		}

		foreach (array('vault_client_rotation' => 'rotation', 'vault_client_rotation_commit' => 'rotation_commit') as $contract => $key) {
			foreach ($read[$contract] as $entry) {
				if ($usable($contract, $entry)) {
					$built[$key][$entry['scope']][] = array($entry['class'], $entry['method']);
				}
			}
		}

		foreach ($read['vault_deferred_work'] as $entry) {
			if (!$usable('vault_deferred_work', $entry)) continue;
			$built['work'][] = array(
				'id' => $entry['id'], 'plugin' => $entry['_plugin'], 'order' => $order_of($entry['_plugin']),
				'has_work' => array($entry['class'], $entry['has_work']),
				'drain' => array($entry['class'], $entry['drain']),
				'foreground' => !empty($entry['foreground']),
				'lane' => $entry['lane'] ?? VaultDeferredWork::LANE_SLICE,
			);
		}
		self::sort($built['work']);

		foreach (array('file_decrypt' => 'decrypt', 'file_decrypt_stream' => 'stream') as $contract => $key) {
			foreach ($read[$contract] as $entry) {
				if ($usable($contract, $entry)) {
					$built[$key][$entry['source']] = array($entry['class'], $entry['method']);
				}
			}
		}
	}

	/** By order, then plugin name; entries of one plugin keep the order they were added in. */
	private static function sort(array &$list): void {
		foreach ($list as $i => $item) {
			$list[$i]['_seq'] = $i;
		}
		usort($list, function ($a, $b) {
			return array($a['order'], $a['plugin'], $a['_seq']) <=> array($b['order'], $b['plugin'], $b['_seq']);
		});
		foreach ($list as $i => $item) {
			unset($list[$i]['_seq']);
		}
	}

	/**
	 * What this reader refuses in one entry beyond the field kinds the contract
	 * reader checks, or null. Read from the manifest alone, so the activation
	 * check and the read sites give one answer.
	 */
	private static function shapeProblem(string $contract, array $entry, string $plugin): ?string {
		switch ($contract) {
			case 'vault_reseal_model':
				return self::modelProblem($entry['class'] ?? null, $plugin);
			case 'vault_client_reseal':
				$has_class = isset($entry['class']);
				$has_script = isset($entry['script']);
				if (!$has_class && !$has_script) {
					return "an entry names a 'class' or a 'script'";
				}
				if ($has_script && (!is_string($entry['script']) || strpos($entry['script'], '..') !== false
						|| !preg_match('#^plugins/' . preg_quote($plugin, '#') . '/assets/[A-Za-z0-9_./\-]+\.js$#', $entry['script']))) {
					return "'script' must be a .js file under plugins/{$plugin}/assets/";
				}
				return $has_class ? self::modelProblem($entry['class'], $plugin) : null;
			case 'vault_deferred_work':
				$lane = $entry['lane'] ?? VaultDeferredWork::LANE_SLICE;
				if ($lane !== VaultDeferredWork::LANE_SLICE && $lane !== VaultDeferredWork::LANE_LONG) {
					return "'lane' is '" . VaultDeferredWork::LANE_SLICE . "' or '" . VaultDeferredWork::LANE_LONG . "'";
				}
				if (!empty($entry['foreground']) && $lane === VaultDeferredWork::LANE_LONG) {
					return "an entry cannot be both foreground and on the long lane";
				}
				return null;
			case 'file_decrypt':
			case 'file_decrypt_stream':
				$source = $entry['source'] ?? null;
				if (!is_string($source) || !in_array($source, FileSourceDeclarations::tagsOf($plugin), true)) {
					return "'source' must be a tag this plugin lists under contracts 'file_source'";
				}
				return null;
		}
		return null;
	}

	/** A re-sealed model is a SystemBase model the plugin's own data/ or includes/ declares. */
	private static function modelProblem($class, string $plugin): ?string {
		if (!is_string($class) || $class === '') {
			return "'class' must be a model class";
		}
		// Only an active plugin's classes resolve; the activation check runs
		// before that, and the contract reader has already found the class file.
		if (class_exists($class) && !is_subclass_of($class, 'SystemBase')) {
			return "'{$class}' is not a model (it does not extend SystemBase)";
		}
		return null;
	}
}
?>
