<?php
/**
 * What each plugin implements, read from its manifest without running it.
 *
 * A contract is a named way of plugging into core: "describes its pages for
 * search engines". Core declares its contracts in `contracts.json` at the
 * public_html/ root. A plugin implements one by listing entries under
 * `contracts` in its `plugin.json`:
 *
 *   "contracts": {
 *     "seo_entity": [
 *       { "type": "post", "class": "Post", "multi": "MultiPost",
 *         "namespace": "{area:joinery_blog.blog}/post",
 *         "admin_edit_url": "/plugins/joinery_blog/admin/admin_post_edit?pst_post_id=",
 *         "og_type": "article" }
 *     ]
 *   }
 *
 * A contract's declaration names the fields an entry takes, each with a kind:
 *
 *   text    a non-empty string
 *   class   the name of a class declared in the plugin's own includes/ or data/;
 *           with "implements": "SomeInterface" in the declaration, a class
 *           that is not abstract and implements it, which instances() makes
 *           with no arguments
 *   method  the name of a public static method of the class another field of
 *           the entry names (the declaration says which: "of": "class")
 *   path    a same-site address: starts with one '/', no scheme, no host
 *   bool    true or false
 *   list    a list of non-empty strings, at least one
 *   map     an object whose values are strings
 *   int     a whole number
 *   object  an object, not empty; what is inside is the contract's own reader's to check
 *
 * and may name one field as `unique` (one plugin alone may hold a value) with
 * the values core itself holds as `reserved`. A contract declared "single"
 * has one holder: one entry, in one plugin.
 *
 * A plugin may own contracts too: it declares them the same way under
 * `ownContracts` in its `plugin.json`, and another plugin implements one under
 * the owner's name and a dot:
 *
 *   store's plugin.json           "ownContracts": { "fulfillment": { ... } }
 *   event_manager's plugin.json   "contracts": { "store.fulfillment": [ ... ] }
 *
 * Such a contract has entries only while its owner is active. Where the owner
 * is not installed, errorsFor() cannot check the entries and accepts them, and
 * unreadFor() names them for every sync to show.
 * A class field's "implements" may name a parent class in place of an
 * interface; the install check then passes a class that extends it.
 *
 * A contract may be found by folder: its declaration names a "folder" inside
 * a plugin ("includes/incident_sources") and one field, a class that must
 * implement an interface. A plugin then lists nothing: every class its folder
 * declares that is not abstract and implements the interface is an entry. That
 * is decided by reading text (the class's declaration line, its parents' and
 * its interfaces'), so a helper beside them is never loaded on their account,
 * and a class whose name core or an earlier plugin also declares is left out,
 * since theirs is the one that would load. errorsFor() refuses such a name.
 *
 * Two questions are answered here.
 *
 *   entries($contract)   What implements this contract: the entries of every
 *                        active plugin, each tagged with its plugin under
 *                        '_plugin'. Plugins in PluginHelper::getActivePlugins()
 *                        order, each plugin's entries in the order written.
 *   sole($contract)      The one entry of a single contract, for a caller
 *                        that must not mistake "could not read" for "nobody":
 *                        null only when no active plugin lists the contract;
 *                        it throws when that cannot be read or what is listed
 *                        is not usable. requireCallable() is callableOf() that
 *                        throws.
 *   errorsFor($plugin)   What is wrong with one plugin's block. Run when a
 *                        plugin is validated and on every sync, so a mistake is
 *                        refused before the plugin runs.
 *
 * entries() never trusts that errorsFor() was run: an entry that is not usable
 * (a required field missing, a field of the wrong kind) is left out, and of two
 * active plugins holding one unique value the first keeps it. Whether a named
 * class exists is the registry's question at the moment it needs the class;
 * errorsFor() answers it ahead of time by reading the plugin's files as text.
 *
 * entries() does NOT check that a named class is the plugin's own; only
 * errorsFor() does. That is no new power for a native plugin, which runs its
 * own code. Sandboxed plugins are not read here (they have no plugin.json);
 * if a sandboxed manifest is ever given contracts, entries() must make the
 * ownership check itself.
 *
 * The install check is stricter than run time in two places, both by reading
 * text: a class passes 'implements' when it, a parent or an interface one of
 * them names reaches the interface, each read from the plugin's own files
 * (one outside the plugin is asked of core), and a method passes only when the
 * named class's own file declares it (not when a parent or a trait does).
 *
 * An internal contract is ours alone. Who built a plugin is on its row
 * (plg_trust): a plugin recorded as unsigned, unlogged or found in the site's
 * files is not Joinery's, and entries() leaves out what it lists under a
 * contract whose status is internal. The mark is written after an install
 * finishes, so the install check cannot refuse it; unreadFor() names such
 * entries for every sync to show. This says what Joinery supports; it is not
 * a barrier. A native plugin runs its own code in the site's process and can
 * call any registry or core class directly, which is what the warning shown
 * before an unsigned install tells the operator.
 *
 * errorsFor() with no $against compares unique values with every plugin on
 * disk, switched on or off; install, activation and sync name the active ones.
 *
 * @version 1.9.1 - isOurs(), whether Joinery built a plugin; isInternal(), whether only such a plugin may list a contract
 * @version 1.9.0 - the object kind; the seven retired top-level keys are refused by errorsFor(), each naming its contract
 * @version 1.8.1 - errorsFor() refuses the retired top-level bootstrap key
 * @version 1.8.0 - unusableIn(): the active plugins that list a contract and did not have every entry read, for a caller that fails closed; sole() is built on it; manifestFor() (WP6)
 * @version 1.7.0 - the `int` kind; a single contract ("single") and sole(), requireCallable() and entriesOrFail() for a caller that fails closed (WP5)
 * @version 1.6.0 - the `list` and `map` kinds; a contract found by folder ("folder") (WP4)
 * @version 1.5.0 - an internal contract is ours alone: entries from a plugin Joinery did not build are not read; unreadFor() names them and the unchecked ones for a sync
 * @version 1.4.0 - contracts a plugin owns ("ownContracts", implemented as "plugin.contract"); "implements" may name a parent class (WP3)
 * @version 1.3.0 - callableOf(): the method an entry names, as a callable
 * @version 1.2.0 - a class field may have to implement an interface ("implements"); instances() makes the objects (WP2)
 * @version 1.1.0 - the `method` kind: an entry names a public static method of one of its own classes (WP2)
 * @version 1.0.0 (specs/declared_registration.md WP1)
 */
class PluginContracts {

	const NAME_PATTERN  = '/^[a-z][a-z0-9_]{0,63}$/';
	const CLASS_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';
	const STATUSES      = array('alpha', 'beta', 'stable', 'internal');
	const KINDS         = array('text', 'class', 'method', 'path', 'bool', 'list', 'map', 'int', 'object');

	/**
	 * Top-level plugin.json keys that are no longer read, each with the
	 * contract its entries are listed under. errorsFor() refuses them.
	 */
	const RETIRED_KEYS  = array(
		'signalSubscribers'     => 'signal_subscriber',
		'directKinds'           => 'direct_kind',
		'fileSources'           => 'file_source',
		'provisioners'          => 'provisioner',
		'rolloutPayloads'       => 'rollout_payload',
		'inboundHandlers'       => 'mailbox.inbound_handler',
		'mailboxMessageActions' => 'mailbox.message_action',
	);
	const FOLDER_PATTERN = '/^(?:includes|data)(?:\/[a-z][a-z0-9_]{0,63})+$/';

	/** @var array|null contract => declaration */
	private static $declared = null;

	/** @var array plugin => contract => declaration, read from the plugin's "ownContracts" */
	private static $owned = array();

	/** @var int raised whenever what was read is dropped; a reader that keeps its own copy compares it */
	private static $generation = 0;

	/** unusableIn(): the plugin lists the contract and not every entry was read. */
	const UNUSABLE_ENTRIES = 'entries';

	/** unusableIn(): the plugin's manifest or `contracts` block cannot be read. */
	const UNUSABLE_MANIFEST = 'manifest';

	/** @var array contract => entries, for the active plugins */
	private static $entries = array();

	/** @var array plugin => decoded manifest, or false when it has none that parses */
	private static $manifests = array();

	/** @var array<string,?object> class => the object instances() made of it, or null when it could not */
	private static $instances = array();

	/** @var array "plugin/folder" => array{classes: array<string,string>, types: array<string,string>}, each name => path */
	private static $folder_classes = array();

	/** @var array<string,true> what was already reported once: Class::method pairs not callable, folder classes left out */
	private static $uncallable = array();

	/** @var array plugin => class name => path, read from the plugin's files */
	private static $plugin_classes = array();

	/** The plg_trust values of a plugin Joinery did not build. */
	const NOT_OURS = array('unsigned', 'unlogged', 'found');

	/** @var array<string,true>|null the plugins on this site that Joinery did not build */
	private static $not_ours = null;

	/** @var string[]|null a test process's stand-in for the plugins Joinery did not build */
	private static $test_not_ours = null;

	/** @var string|null a test process's stand-in for the plugins directory */
	private static $test_plugin_dir = null;

	/** @var string[]|null a test process's stand-in for the active plugins */
	private static $test_active = null;

	/** @var string[]|null a test's stand-in for the plugins whose row says active */
	private static $test_active_rows = null;

	/** @var bool a test process says the active set cannot be read */
	private static $test_active_unreadable = false;

	/** @var array|null a test process's stand-in for contracts.json */
	private static $test_declared = null;

	/**
	 * Every declared contract, keyed by name.
	 *
	 * @return array<string,array{summary:string,status:string,fields:array,unique:?string,reserved:array,folder:?string,single:bool}>
	 */
	public static function declared(): array {
		if (self::$declared !== null) return self::$declared;

		if (self::$test_declared !== null) {
			$raw = self::$test_declared;
		} else {
			$file = PathHelper::getIncludePath('contracts.json');
			$raw = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
			if (!is_array($raw)) {
				error_log('[PluginContracts] contracts.json is missing or is not valid JSON.');
				$raw = array();
			}
		}

		self::$declared = self::usable($raw, '');
		return self::$declared;
	}

	/**
	 * The contracts one plugin owns, keyed by full name ("store.fulfillment"),
	 * read from "ownContracts" in its manifest. Works for a plugin that is off.
	 *
	 * @return array<string,array{summary:string,status:string,fields:array,unique:?string,reserved:array,folder:?string,single:bool}>
	 */
	public static function ownedBy(string $plugin): array {
		if (!isset(self::$owned[$plugin])) {
			$manifest = self::manifestOf($plugin);
			$raw = is_array($manifest) ? ($manifest['ownContracts'] ?? null) : null;
			self::$owned[$plugin] = (is_array($raw) && !array_is_list($raw)) ? self::usable($raw, $plugin . '.') : array();
		}
		return self::$owned[$plugin];
	}

	/**
	 * One contract's declaration: core's by its bare name, a plugin's by
	 * "plugin.contract". Null when nobody declared it.
	 */
	public static function declarationOf(string $contract): ?array {
		$owner = self::ownerOf($contract);
		if ($owner === null) {
			return self::declared()[$contract] ?? null;
		}
		return self::ownedBy($owner)[$contract] ?? null;
	}

	/** The plugin a contract's name says owns it, or null for one of core's. */
	public static function ownerOf(string $contract): ?string {
		$dot = strpos($contract, '.');
		return $dot === false ? null : substr($contract, 0, $dot);
	}

	/** The usable declarations of a decoded list, each name given $prefix; the others are logged. */
	private static function usable(array $raw, string $prefix): array {
		$out = array();
		foreach ($raw as $name => $declaration) {
			if (!is_string($name) || $name === '' || $name[0] === '_') continue;
			$problems = self::declarationErrors($name, $declaration);
			if ($problems !== array()) {
				error_log("[PluginContracts] contract '{$prefix}{$name}' is not usable: " . implode('; ', $problems));
				continue;
			}
			$out[$prefix . $name] = array(
				'summary'  => (string)$declaration['summary'],
				'status'   => (string)$declaration['status'],
				'fields'   => $declaration['fields'],
				'unique'   => $declaration['unique'] ?? null,
				'reserved' => array_values((array)($declaration['reserved'] ?? array())),
				'folder'   => $declaration['folder'] ?? null,
				'single'   => ($declaration['single'] ?? false) === true,
			);
		}
		return $out;
	}

	/**
	 * What is wrong with one contract's declaration. Empty when nothing is.
	 * Public so a test can hold contracts.json to it.
	 *
	 * @return string[]
	 */
	public static function declarationErrors($name, $declaration): array {
		$errors = array();
		if (!is_string($name) || !preg_match(self::NAME_PATTERN, $name)) {
			$errors[] = 'a contract name is lowercase letters, digits and underscores, starting with a letter';
		}
		if (!is_array($declaration)) {
			$errors[] = 'the declaration must be an object';
			return $errors;
		}
		if (!isset($declaration['summary']) || !is_string($declaration['summary']) || trim($declaration['summary']) === '') {
			$errors[] = "'summary' is required";
		}
		if (!isset($declaration['status']) || !in_array($declaration['status'], self::STATUSES, true)) {
			$errors[] = "'status' must be one of: " . implode(', ', self::STATUSES);
		}
		$fields = $declaration['fields'] ?? null;
		if (!is_array($fields) || $fields === array() || array_is_list($fields)) {
			$errors[] = "'fields' must be an object of field => { kind, required }";
			$fields = array();
		}
		foreach ($fields as $field => $spec) {
			if (!is_string($field) || !preg_match(self::NAME_PATTERN, $field)) {
				$errors[] = "field '{$field}': a field name is lowercase letters, digits and underscores";
			}
			if (!is_array($spec) || !in_array($spec['kind'] ?? null, self::KINDS, true)) {
				$errors[] = "field '{$field}': 'kind' must be one of: " . implode(', ', self::KINDS);
			}
			if (!is_array($spec) || !is_bool($spec['required'] ?? null)) {
				$errors[] = "field '{$field}': 'required' must be true or false";
			}
			if (is_array($spec) && ($spec['kind'] ?? null) === 'method') {
				$of = $spec['of'] ?? null;
				if (!is_string($of) || !is_array($fields[$of] ?? null) || ($fields[$of]['kind'] ?? null) !== 'class'
					|| ($fields[$of]['required'] ?? null) !== true) {
					$errors[] = "field '{$field}': a method field names, under 'of', a required class field of the same entry";
				}
			} elseif (is_array($spec) && array_key_exists('of', $spec)) {
				$errors[] = "field '{$field}': 'of' belongs to a method field";
			}
			if (is_array($spec) && array_key_exists('implements', $spec)
				&& (($spec['kind'] ?? null) !== 'class' || !is_string($spec['implements']) || !preg_match(self::CLASS_PATTERN, $spec['implements']))) {
				$errors[] = "field '{$field}': 'implements' names one interface, on a class field";
			}
		}
		if (array_key_exists('unique', $declaration)) {
			$unique = $declaration['unique'];
			if (!is_string($unique) || !isset($fields[$unique])
				|| ($fields[$unique]['kind'] ?? null) !== 'text' || ($fields[$unique]['required'] ?? null) !== true) {
				$errors[] = "'unique' must name a required text field";
			}
		}
		if (array_key_exists('reserved', $declaration)) {
			if (!isset($declaration['unique']) || !is_array($declaration['reserved'])) {
				$errors[] = "'reserved' is a list of values of the unique field";
			}
		}
		if (array_key_exists('folder', $declaration)) {
			if (!is_string($declaration['folder']) || !preg_match(self::FOLDER_PATTERN, $declaration['folder'])) {
				$errors[] = "'folder' names a folder under includes/ or data/, in lowercase";
			}
			$only = count($fields) === 1 ? reset($fields) : null;
			if (!is_array($only) || ($only['kind'] ?? null) !== 'class' || ($only['required'] ?? null) !== true || !isset($only['implements'])) {
				$errors[] = "a contract found by folder has one field: a required class with 'implements'";
			}
			if (array_key_exists('unique', $declaration) || array_key_exists('reserved', $declaration)) {
				$errors[] = "a contract found by folder has no 'unique' or 'reserved'";
			}
		}
		if (array_key_exists('single', $declaration)
			&& (!is_bool($declaration['single']) || array_key_exists('unique', $declaration) || array_key_exists('folder', $declaration))) {
			$errors[] = "'single' is true or false, on a contract with no 'unique' and no 'folder'";
		}
		foreach (array_keys($declaration) as $key) {
			if (!in_array($key, array('summary', 'status', 'fields', 'unique', 'reserved', 'folder', 'single'), true)) {
				$errors[] = "unknown key '{$key}'";
			}
		}
		return $errors;
	}

	/**
	 * The entries the active plugins list under one contract, each with the
	 * declaring plugin under '_plugin'. Read once per request.
	 *
	 * @return array<int,array>
	 * @throws LogicException for a contract nobody declared
	 */
	public static function entries(string $contract): array {
		try {
			return self::entriesOrFail($contract);
		} catch (RuntimeException $e) {
			// Nothing is implemented, and the answer is not kept.
			error_log('[PluginContracts] ' . $e->getMessage());
			return array();
		}
	}

	/**
	 * entries(), for a caller that must tell "nothing implements this" from
	 * "could not read": it throws where entries() answers with none.
	 *
	 * @return array<int,array>
	 * @throws RuntimeException when the active plugins, or who built them, cannot be read
	 * @throws LogicException for a contract nobody declared
	 */
	public static function entriesOrFail(string $contract): array {
		if (isset(self::$entries[$contract])) return self::$entries[$contract];

		try {
			$active = self::activePlugins();
		} catch (Throwable $e) {
			// The active set cannot be read (no database yet).
			throw new RuntimeException('active plugins could not be read: ' . $e->getMessage(), 0, $e);
		}

		// A contract a plugin owns exists only while that plugin is active.
		$owner = self::ownerOf($contract);
		if ($owner !== null && !in_array($owner, $active, true)) {
			return self::$entries[$contract] = array();
		}
		$declaration = self::declarationOf($contract);
		if ($declaration === null) {
			throw new LogicException("PluginContracts: no contract named '{$contract}' is declared.");
		}

		// An internal contract is ours alone. Who built what cannot be read:
		// nothing is implemented, and the answer is not kept.
		$not_ours = array();
		if ($declaration['status'] === 'internal') {
			try {
				$not_ours = self::notOurs();
			} catch (Throwable $e) {
				throw new RuntimeException('who built the plugins could not be read: ' . $e->getMessage(), 0, $e);
			}
		}

		$out = array();
		$held = array_fill_keys($declaration['reserved'], true);
		foreach ($active as $plugin) {
			if (isset($not_ours[$plugin])) continue;
			if ($declaration['folder'] !== null) {
				$field = (string)array_key_first($declaration['fields']);
				foreach (self::folderEntries($plugin, $declaration['folder'], $declaration['fields'][$field]['implements']) as $class) {
					$out[] = array($field => $class, '_plugin' => $plugin);
				}
				continue;
			}
			$block = self::blockOf($plugin);
			if (!is_array($block) || !isset($block[$contract]) || !is_array($block[$contract])) continue;
			foreach ($block[$contract] as $entry) {
				if (self::entryErrors($declaration, $entry) !== array()) continue;
				if ($declaration['single'] && $out !== array()) continue;
				if ($declaration['unique'] !== null) {
					$value = $entry[$declaration['unique']];
					if (isset($held[$value])) continue;
					$held[$value] = true;
				}
				$entry['_plugin'] = $plugin;
				$out[] = $entry;
			}
		}
		self::$entries[$contract] = $out;
		return $out;
	}

	/**
	 * The one entry of a single contract, or null when no active plugin lists
	 * the contract at all. For a caller whose answer with nobody there is the
	 * permissive one ("not protected", "box custody"): a plugin that lists
	 * the contract and cannot be read, or whose entry is not read because
	 * Joinery did not build it, must never look like nobody.
	 *
	 * @throws RuntimeException when the active plugins cannot be read, or a plugin lists the contract and no entry of it is usable
	 * @throws LogicException for a contract nobody declared, or one that is not single
	 */
	public static function sole(string $contract): ?array {
		$entries = self::entriesOrFail($contract);
		if (!(self::declarationOf($contract)['single'] ?? false)) {
			throw new LogicException("PluginContracts: contract '{$contract}' is not declared single.");
		}
		if ($entries !== array()) {
			return $entries[0];
		}
		// A plugin Joinery did not build is counted here too: its entry of an
		// internal contract is not read, and it is still not nobody. A manifest
		// that cannot be read is nobody here; the answer with nobody there is
		// what the site did before the plugin existed.
		foreach (self::unusableIn($contract) as $plugin => $why) {
			if ($why === self::UNUSABLE_ENTRIES) {
				throw new RuntimeException("PluginContracts: plugin '{$plugin}' lists '{$contract}' and no entry of it is usable.");
			}
		}
		return null;
	}

	/**
	 * The active plugins whose part in one contract is not fully known, each
	 * with why: UNUSABLE_ENTRIES when the plugin lists the contract and not
	 * every entry it lists was read (a malformed entry, a value another holds,
	 * a plugin Joinery did not build listing an internal contract);
	 * UNUSABLE_MANIFEST when its manifest, or its `contracts` block, cannot be
	 * read at all, so whether it lists the contract is unknown. For a caller
	 * that must not take a half-read plugin for one with nothing to say. Empty
	 * for a contract found by folder, and for one whose owner is not active.
	 *
	 * @return array<string,string> plugin => UNUSABLE_ENTRIES or UNUSABLE_MANIFEST
	 * @throws RuntimeException when the active plugins, or who built them, cannot be read
	 * @throws LogicException for a contract nobody declared
	 */
	public static function unusableIn(string $contract): array {
		$entries = self::entriesOrFail($contract);
		$owner = self::ownerOf($contract);
		$active = self::activePlugins();
		if ($owner !== null && !in_array($owner, $active, true)) {
			return array();
		}
		if ((self::declarationOf($contract)['folder'] ?? null) !== null) {
			return array();
		}
		$read = array();
		foreach ($entries as $entry) {
			$read[$entry['_plugin']] = ($read[$entry['_plugin']] ?? 0) + 1;
		}
		$out = array();
		// A plugin whose row is active and whose plugin.json does not parse is
		// not among the plugins entries are read from, and is still active.
		foreach (array_diff(self::activeRowNames(), $active) as $plugin) {
			if (self::manifestFor($plugin) === false) {
				$out[$plugin] = self::UNUSABLE_MANIFEST;
			}
		}
		foreach ($active as $plugin) {
			$manifest = self::manifestFor($plugin);
			if ($manifest === null) {
				continue;   // no plugin.json: a row with no folder says nothing and holds no hook
			}
			if ($manifest === false) {
				$out[$plugin] = self::UNUSABLE_MANIFEST;
				continue;
			}
			if (!array_key_exists('contracts', $manifest)) {
				continue;
			}
			$block = $manifest['contracts'];
			if (!is_array($block) || ($block !== array() && array_is_list($block))) {
				$out[$plugin] = self::UNUSABLE_MANIFEST;
				continue;
			}
			if (!array_key_exists($contract, $block)) {
				continue;
			}
			$listed = $block[$contract];
			if (!is_array($listed) || !array_is_list($listed) || count($listed) !== ($read[$plugin] ?? 0)) {
				$out[$plugin] = self::UNUSABLE_ENTRIES;
			}
		}
		return $out;
	}

	/**
	 * callableOf(), for a caller that fails closed: the method an entry names,
	 * or a throw when it cannot be called.
	 *
	 * @throws RuntimeException
	 */
	public static function requireCallable(array $entry, string $method_field = 'method', string $class_field = 'class'): callable {
		$callable = self::callableOf($entry, $method_field, $class_field);
		if ($callable === null) {
			throw new RuntimeException("PluginContracts: plugin '" . ($entry['_plugin'] ?? '?') . "' declares "
				. (string)($entry[$class_field] ?? '?') . '::' . (string)($entry[$method_field] ?? '?') . ', which cannot be called.');
		}
		return $callable;
	}

	/**
	 * What is wrong with one plugin's `contracts` block: a contract nobody
	 * declared, a missing or mistyped field, a class the plugin does not have,
	 * a unique value core holds, or one another plugin holds — any plugin on
	 * disk, or only those named in $against (activation names the active ones,
	 * so the newcomer is refused, not the plugin that already holds the value).
	 * Empty when nothing is.
	 *
	 * @return string[]
	 */
	public static function errorsFor(string $plugin, ?array $against = null): array {
		$manifest = self::manifestOf($plugin);
		if (!is_array($manifest)) {
			return array();
		}
		$errors = array();
		if (array_key_exists('bootstrap', $manifest)) {
			$errors[] = 'the "bootstrap" key is retired: no plugin file is run to register anything; '
				. 'list what the plugin registers under "contracts" and remove the key';
		}
		foreach (self::RETIRED_KEYS as $key => $contract) {
			if (array_key_exists($key, $manifest)) {
				$errors[] = "the \"{$key}\" key is retired and not read: list its entries under \"contracts\" as '{$contract}'";
			}
		}
		if (array_key_exists('ownContracts', $manifest)) {
			$own = $manifest['ownContracts'];
			if (!is_array($own) || ($own !== array() && array_is_list($own))) {
				$errors[] = 'ownContracts must be an object of contract => declaration';
			} else {
				foreach ($own as $name => $declaration) {
					foreach (self::declarationErrors($name, $declaration) as $error) {
						$errors[] = "ownContracts '{$name}': {$error}";
					}
				}
			}
		}
		foreach (self::folderContracts() as $contract => $declaration) {
			foreach (array_keys(self::classesInFolder($plugin, $declaration['folder'])['classes']) as $class) {
				$problem = self::classProblem($plugin, $class);
				if ($problem !== null) {
					$errors[] = "{$declaration['folder']} (contract '{$contract}'): {$problem}";
				}
			}
		}
		if (!array_key_exists('contracts', $manifest)) {
			return $errors;
		}
		$block = $manifest['contracts'];
		if (!is_array($block) || ($block !== array() && array_is_list($block))) {
			$errors[] = 'contracts must be an object of contract => list of entries';
			return $errors;
		}

		$on_disk = self::pluginsOnDisk();
		foreach ($block as $contract => $entries) {
			$contract = (string)$contract;
			$owner = self::ownerOf($contract);
			if ($owner !== null && !in_array($owner, $on_disk, true)) {
				// Its owner is not installed here: there is no declaration to
				// hold the entries to (unreadFor() says so). The shape that
				// needs none is still held.
				if (!is_array($entries) || !array_is_list($entries)) {
					$errors[] = "contracts '{$contract}': must be a list of entries";
					continue;
				}
				foreach ($entries as $index => $entry) {
					if (!is_array($entry) || ($entry !== array() && array_is_list($entry))) {
						$errors[] = "contracts '{$contract}' entry " . ($index + 1) . ': an entry must be an object';
					}
				}
				continue;
			}
			$declaration = self::declarationOf($contract);
			if ($declaration === null) {
				$errors[] = "contracts '{$contract}': no such contract";
				continue;
			}
			if ($declaration['folder'] !== null) {
				$errors[] = "contracts '{$contract}': is found by folder ({$declaration['folder']}); nothing is listed for it";
				continue;
			}
			if (!is_array($entries) || !array_is_list($entries)) {
				$errors[] = "contracts '{$contract}': must be a list of entries";
				continue;
			}
			if ($declaration['single']) {
				if (count($entries) > 1) {
					$errors[] = "contracts '{$contract}': takes one entry";
				}
				foreach ($entries === array() ? array() : $on_disk as $other) {
					if ($other === $plugin) continue;
					if ($against !== null && !in_array($other, $against, true)) continue;
					$other_block = self::blockOf($other);
					if (is_array($other_block) && isset($other_block[$contract]) && $other_block[$contract] !== array()) {
						$errors[] = "contracts '{$contract}': has one holder, and plugin '{$other}' is it";
					}
				}
			}
			$unique = $declaration['unique'];
			$seen = array();
			foreach ($entries as $index => $entry) {
				$where = "contracts '{$contract}' entry " . ($index + 1);
				$shape = self::entryErrors($declaration, $entry);
				foreach ($shape as $error) {
					$errors[] = "{$where}: {$error}";
				}
				if (!is_array($entry)) continue;

				foreach ($declaration['fields'] as $field => $spec) {
					if ($spec['kind'] !== 'class' || !isset($entry[$field]) || !is_string($entry[$field])
						|| !preg_match(self::CLASS_PATTERN, $entry[$field])) {
						continue;
					}
					$problem = self::classProblem($plugin, $entry[$field]);
					if ($problem === null && isset($spec['implements'])) {
						$problem = self::implementsProblem($plugin, $entry[$field], $spec['implements']);
					}
					if ($problem !== null) {
						$errors[] = "{$where}: '{$field}': {$problem}";
					}
				}
				foreach ($declaration['fields'] as $field => $spec) {
					if ($spec['kind'] !== 'method' || !isset($entry[$field]) || !is_string($entry[$field])
						|| !preg_match(self::CLASS_PATTERN, $entry[$field])) {
						continue;
					}
					$class = $entry[$spec['of']] ?? null;
					if (!is_string($class) || !isset(self::$plugin_classes[$plugin][$class])) {
						continue;   // the class field's own error says why
					}
					if (!self::declaresStaticMethod(self::$plugin_classes[$plugin][$class], $entry[$field])) {
						$errors[] = "{$where}: '{$field}': '{$class}' declares no public static method '{$entry[$field]}'";
					}
				}

				if ($unique === null || !isset($entry[$unique]) || !is_string($entry[$unique])) continue;
				$value = $entry[$unique];
				if (isset($seen[$value])) {
					$errors[] = "{$where}: '{$unique}' '{$value}' is listed twice";
				}
				$seen[$value] = true;
				if (in_array($value, $declaration['reserved'], true)) {
					$errors[] = "{$where}: core already holds '{$unique}' '{$value}'";
				}
				foreach ($on_disk as $other) {
					if ($other === $plugin) continue;
					if ($against !== null && !in_array($other, $against, true)) continue;
					$other_block = self::blockOf($other);
					if (!is_array($other_block) || !isset($other_block[$contract]) || !is_array($other_block[$contract])) continue;
					foreach ($other_block[$contract] as $other_entry) {
						if (is_array($other_entry) && ($other_entry[$unique] ?? null) === $value) {
							$errors[] = "{$where}: '{$unique}' '{$value}' is also declared by plugin '{$other}'";
							break;
						}
					}
				}
			}
		}
		return $errors;
	}

	/**
	 * The contracts in a plugin's block that nothing reads, one line each with
	 * the reason, for a sync to show:
	 *
	 *   - the plugin its name says owns it is not installed, so its entries
	 *     are not checked either (a misspelled owner looks the same as an
	 *     absent one, so the operator is told every time);
	 *   - the contract is internal and Joinery did not build this plugin.
	 *
	 * @return string[]
	 */
	public static function unreadFor(string $plugin): array {
		$block = self::blockOf($plugin);
		if (!is_array($block)) return array();
		$on_disk = self::pluginsOnDisk();
		try {
			$outside = isset(self::notOurs()[$plugin]);
		} catch (Throwable $e) {
			$outside = false;   // entries() reads nothing then, and logs why
		}
		$out = array();
		foreach (array_keys($block) as $contract) {
			$contract = (string)$contract;
			$owner = self::ownerOf($contract);
			if ($owner !== null && !in_array($owner, $on_disk, true)) {
				$out[] = "contracts '{$contract}': plugin '{$owner}' is not installed, so these entries are not checked and nothing reads them";
				continue;
			}
			if ($outside && (self::declarationOf($contract)['status'] ?? null) === 'internal') {
				$out[] = "contracts '{$contract}': this contract is for Joinery's own plugins and this plugin was not built by Joinery, so nothing reads these entries"
					. ((self::declarationOf($contract)['single'] ?? false)
						? '; what the site asks through it is refused until this plugin is replaced by Joinery\'s own or switched off' : '');
			}
		}
		return $out;
	}

	/**
	 * A plugin's decoded plugin.json, whether the plugin is active or not:
	 * false when the file is there and does not parse, null when the plugin
	 * has none. For a caller that must tell "says nothing" from "cannot be read".
	 *
	 * @return array|false|null
	 */
	public static function manifestFor(string $plugin) {
		$manifest = self::manifestOf($plugin);
		if (is_array($manifest)) {
			return $manifest;
		}
		return preg_match('/^[A-Za-z0-9_\-]+$/', $plugin) && is_file(self::pluginDir() . '/' . $plugin . '/plugin.json') ? false : null;
	}

	/** A number that changes whenever what was read here is dropped. */
	public static function generation(): int {
		return self::$generation;
	}

	/**
	 * One object per entry of a contract whose class field must implement an
	 * interface (the declaration's "implements"): each entry with the object
	 * made from its class, no arguments. An entry whose class does not
	 * resolve, does not implement the interface or throws as it is made is
	 * left out and logged once per process; an object is made once per class
	 * and kept.
	 *
	 * @return array<int,array{entry:array,object:object}>
	 * @throws LogicException for a contract nobody declared, or a field that names no interface
	 */
	public static function instances(string $contract, string $field = 'class'): array {
		$entries = self::entries($contract);
		$interface = (self::declarationOf($contract) ?? array())['fields'][$field]['implements'] ?? null;
		if (!is_string($interface)) {
			throw new LogicException("PluginContracts: field '{$field}' of contract '{$contract}' names no interface to implement.");
		}
		$out = array();
		foreach ($entries as $entry) {
			$class = $entry[$field] ?? null;
			if (!is_string($class)) continue;
			if (!array_key_exists($class, self::$instances)) {
				self::$instances[$class] = null;
				try {
					if (!class_exists($class) || !is_subclass_of($class, $interface)) {
						error_log("[PluginContracts] {$contract} of plugin '{$entry['_plugin']}': class '{$class}' does not resolve or does not implement {$interface}; left out.");
					} else {
						self::$instances[$class] = new $class();
					}
				} catch (Throwable $e) {
					error_log("[PluginContracts] {$contract} of plugin '{$entry['_plugin']}': making '{$class}' threw " . get_class($e) . ': ' . $e->getMessage() . '; left out.');
				}
			}
			if (self::$instances[$class] !== null) {
				$out[] = array('entry' => $entry, 'object' => self::$instances[$class]);
			}
		}
		return $out;
	}

	/**
	 * The public static method an entry names, as a callable, or null when it
	 * cannot be called (the class does not resolve, or has no such public
	 * static method); a miss is logged once per process.
	 */
	public static function callableOf(array $entry, string $method_field = 'method', string $class_field = 'class'): ?callable {
		$class = $entry[$class_field] ?? null;
		$method = $entry[$method_field] ?? null;
		if (is_string($class) && is_string($method)) {
			$callable = array($class, $method);
			if (is_callable($callable) && (new ReflectionMethod($class, $method))->isStatic()) {
				return $callable;
			}
		}
		$key = (string)$class . '::' . (string)$method;
		if (!isset(self::$uncallable[$key])) {
			self::$uncallable[$key] = true;
			error_log("[PluginContracts] plugin '" . ($entry['_plugin'] ?? '?') . "': {$key} is not a public static method; left out.");
		}
		return null;
	}

	/**
	 * One line of plain words for what a plugin implements, from its block and
	 * the contracts' summaries: contract => summary, for each declared contract
	 * the plugin lists at least one entry under. Works for a plugin that is off.
	 *
	 * @return array<string,string>
	 */
	public static function summaryFor(string $plugin): array {
		$out = array();
		foreach (self::blockOf($plugin) ?? array() as $contract => $entries) {
			$declaration = self::declarationOf((string)$contract);
			if ($declaration !== null && is_array($entries) && $entries !== array()) {
				$out[$contract] = $declaration['summary'];
			}
		}
		foreach (self::folderContracts() as $contract => $declaration) {
			$interface = $declaration['fields'][(string)array_key_first($declaration['fields'])]['implements'];
			if (self::folderEntries($plugin, $declaration['folder'], $interface) !== array()) {
				$out[$contract] = $declaration['summary'];
			}
		}
		return $out;
	}

	/** Drop everything read (a sync, an activation or a deactivation changed it). */
	public static function reset(): void {
		self::$generation++;
		self::$not_ours = null;
		self::$instances = array();
		self::$declared = null;
		self::$owned = array();
		self::$entries = array();
		self::$manifests = array();
		self::$plugin_classes = array();
		self::$folder_classes = array();
	}

	/** Drop the entries read for the active plugins; the active set changed. */
	public static function forgetActiveSet(): void {
		self::$generation++;
		self::$not_ours = null;
		self::$entries = array();
		self::$instances = array();
	}

	/**
	 * Read plugin manifests from $dir, treat $active as the active plugins and
	 * $declared as contracts.json, for the rest of this process. Any left null
	 * reads the real thing. Tests use it to stand up broken and colliding
	 * manifests without touching the tree.
	 *
	 * @throws LogicException outside the CLI
	 */
	public static function useForTest(?string $dir, ?array $active = null, ?array $declared = null): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('PluginContracts::useForTest is for test processes only.');
		}
		self::$test_plugin_dir = $dir;
		self::$test_active = $active;
		self::$test_declared = $declared;
		self::reset();
	}

	/**
	 * Make the active set unreadable (or readable again) for this process, as
	 * when the database does not answer.
	 *
	 * @throws LogicException outside the CLI
	 */
	public static function useUnreadableActiveSetForTest(bool $unreadable): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('PluginContracts::useUnreadableActiveSetForTest is for test processes only.');
		}
		self::$test_active_unreadable = $unreadable;
		self::$test_active = null;
		self::$entries = array();
		self::$generation++;
	}

	/**
	 * Treat these plugins as not built by Joinery for the rest of this
	 * process; null reads the real marks again.
	 *
	 * @throws LogicException outside the CLI
	 */
	public static function useNotOursForTest(?array $plugins): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('PluginContracts::useNotOursForTest is for test processes only.');
		}
		self::$test_not_ours = $plugins;
		self::forgetActiveSet();
	}

	/**
	 * Treat these as the plugins whose row says active, where useForTest()'s
	 * $active stands for the ones whose manifest loaded; null makes the two
	 * the same again. For a plugin that is active and has a plugin.json that
	 * does not parse.
	 *
	 * @throws LogicException outside the CLI
	 */
	public static function useActiveRowsForTest(?array $names): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('PluginContracts::useActiveRowsForTest is for test processes only.');
		}
		self::$test_active_rows = $names;
		self::forgetActiveSet();
	}

	/** reset(), and drop what a test process pointed at. */
	public static function resetForTests(): void {
		self::$test_active_rows = null;
		self::$test_not_ours = null;
		self::$test_active_unreadable = false;
		self::$test_plugin_dir = null;
		self::$test_active = null;
		self::$test_declared = null;
		self::reset();
	}

	// ── internals ───────────────────────────────────────────────────────────

	/**
	 * What is wrong with one entry's shape under a contract: read from the
	 * entry alone, no file is opened.
	 *
	 * @return string[]
	 */
	private static function entryErrors(array $declaration, $entry): array {
		if (!is_array($entry) || ($entry !== array() && array_is_list($entry))) {
			return array('an entry must be an object');
		}
		$errors = array();
		foreach ($declaration['fields'] as $field => $spec) {
			if (!array_key_exists($field, $entry)) {
				if ($spec['required']) $errors[] = "'{$field}' is required";
				continue;
			}
			$value = $entry[$field];
			switch ($spec['kind']) {
				case 'text':
					if (!is_string($value) || trim($value) === '') $errors[] = "'{$field}' must be a non-empty string";
					break;
				case 'class':
					if (!is_string($value) || !preg_match(self::CLASS_PATTERN, $value)) $errors[] = "'{$field}' must be a class name";
					break;
				case 'method':
					if (!is_string($value) || !preg_match(self::CLASS_PATTERN, $value)) $errors[] = "'{$field}' must be a method name";
					break;
				case 'path':
					if (!is_string($value) || !self::isSameSitePath($value)) {
						$errors[] = "'{$field}' must be a same-site address starting with /";
					}
					break;
				case 'bool':
					if (!is_bool($value)) $errors[] = "'{$field}' must be true or false";
					break;
				case 'int':
					if (!is_int($value)) $errors[] = "'{$field}' must be a whole number";
					break;
				case 'list':
					$ok = is_array($value) && $value !== array() && array_is_list($value);
					foreach ($ok ? $value : array() as $item) {
						if (!is_string($item) || trim($item) === '') $ok = false;
					}
					if (!$ok) $errors[] = "'{$field}' must be a list of non-empty strings";
					break;
				case 'map':
					$ok = is_array($value) && ($value === array() || !array_is_list($value));
					foreach ($ok ? $value : array() as $item) {
						if (!is_string($item)) $ok = false;
					}
					if (!$ok) $errors[] = "'{$field}' must be an object whose values are strings";
					break;
				case 'object':
					if (!is_array($value) || $value === array() || array_is_list($value)) {
						$errors[] = "'{$field}' must be an object";
					}
					break;
			}
		}
		foreach (array_keys($entry) as $key) {
			if (!isset($declaration['fields'][$key])) {
				$errors[] = "unknown field '{$key}'";
			}
		}
		return $errors;
	}

	/** One leading slash, no scheme, no host, no backslash or control character. */
	private static function isSameSitePath(string $value): bool {
		return $value !== '' && $value[0] === '/' && strpos($value, '//') !== 0
			&& strpos($value, '\\') === false && !preg_match('/[\x00-\x20]/', $value);
	}

	/**
	 * Every contract found by folder, core's and those of each plugin on disk:
	 * contract => declaration.
	 */
	private static function folderContracts(): array {
		$all = self::declared();
		foreach (self::pluginsOnDisk() as $owner) {
			$all += self::ownedBy($owner);
		}
		return array_filter($all, function ($declaration) { return $declaration['folder'] !== null; });
	}

	/**
	 * What a plugin's folder declares, by file name order, each file read as
	 * text and none loaded: 'classes' the classes that are not abstract,
	 * 'types' every class and interface, each name => its file.
	 *
	 * @return array{classes: array<string,string>, types: array<string,string>}
	 */
	private static function classesInFolder(string $plugin, string $folder): array {
		$key = $plugin . '/' . $folder;
		if (!isset(self::$folder_classes[$key])) {
			$found = array('classes' => array(), 'types' => array());
			$files = (array)glob(self::pluginDir() . '/' . $plugin . '/' . $folder . '/*.php');
			sort($files, SORT_STRING);
			foreach ($files as $path) {
				$source = (string)@file_get_contents($path);
				if (preg_match_all('/^[ \t]*((?:(?:abstract|final|readonly)\s+)*)(class|interface)\s+([A-Za-z_][A-Za-z0-9_]*)\b/mi', $source, $m, PREG_SET_ORDER)) {
					foreach ($m as $match) {
						$found['types'] += array($match[3] => $path);
						if (strtolower($match[2]) === 'class' && stripos($match[1], 'abstract') === false) {
							$found['classes'] += array($match[3] => $path);
						}
					}
				}
			}
			self::$folder_classes[$key] = $found;
		}
		return self::$folder_classes[$key];
	}

	/**
	 * The entries of a contract found by folder, for one plugin: the classes
	 * in its folder that reach the interface, decided as text, and whose name
	 * resolves to that file (a name core or an earlier plugin also declares
	 * would load theirs). No class of the folder is loaded to decide.
	 *
	 * @return string[]
	 */
	private static function folderEntries(string $plugin, string $folder, string $interface): array {
		$in_folder = self::classesInFolder($plugin, $folder);
		$map = self::$test_plugin_dir === null ? ClassAutoloader::map() : array();
		$path_of = function (string $name) use ($in_folder, $map): ?string {
			return $in_folder['types'][$name] ?? $map[$name] ?? null;
		};
		$out = array();
		foreach ($in_folder['classes'] as $class => $path) {
			if (isset($map[$class]) && $map[$class] !== $path && realpath($map[$class]) !== realpath($path)) {
				$key = $plugin . '/' . $folder . ':' . $class;
				if (!isset(self::$uncallable[$key])) {
					self::$uncallable[$key] = true;
					error_log("[PluginContracts] plugin '{$plugin}': class '{$class}' in {$folder} is left out; the name loads from {$map[$class]}.");
				}
				continue;
			}
			$seen = array();
			if (self::reaches($class, $interface, $path_of, $seen)) {
				$out[] = $class;
			}
		}
		return $out;
	}

	/**
	 * Whether a class or interface is, extends or implements $interface,
	 * followed through declaration lines read as text. $path_of gives the file
	 * of a name that can be read; a name it does not know is asked directly,
	 * which loads it (core's classes load by name).
	 */
	private static function reaches(string $name, string $interface, callable $path_of, array &$seen): bool {
		if ($name === $interface) return true;
		if (isset($seen[$name])) return false;
		$seen[$name] = true;
		$path = $path_of($name);
		if ($path === null) {
			return (class_exists($name) || interface_exists($name)) && is_a($name, $interface, true);
		}
		$header = self::headerAt($path, $name);
		if ($header === null) return false;
		foreach (array_merge($header['extends'] !== null ? array($header['extends']) : array(), $header['implements']) as $named) {
			if (self::reaches($named, $interface, $path_of, $seen)) return true;
		}
		return false;
	}

	/**
	 * Why a plugin may not name this class, or null when it may: the class is
	 * declared in the plugin's own includes/ or data/, and neither core nor
	 * another active plugin holds the name (theirs would be the one that loads).
	 */
	private static function classProblem(string $plugin, string $class): ?string {
		if (!isset(self::$plugin_classes[$plugin])) {
			$root = self::pluginDir() . '/' . $plugin;
			self::$plugin_classes[$plugin] = ClassAutoloader::classesUnder(array($root . '/includes', $root . '/data'));
		}
		if (!isset(self::$plugin_classes[$plugin][$class])) {
			return "class '{$class}' is not declared in this plugin's includes/ or data/";
		}
		$mapped = ClassAutoloader::map()[$class] ?? null;
		$plugins_root = PathHelper::getIncludePath('plugins') . '/';
		if ($mapped !== null && strpos($mapped, $plugins_root) !== 0) {
			return "class '{$class}' is also a core class, and core's is the one that loads";
		}
		if ($mapped !== null && strpos($mapped, $plugins_root . $plugin . '/') !== 0) {
			$owner = explode('/', substr($mapped, strlen($plugins_root)))[0];
			return "class '{$class}' is also declared by active plugin '{$owner}', whose copy is the one that loads";
		}
		return null;
	}

	/**
	 * Why a plugin's class cannot stand for a field that must implement an
	 * interface, or null when it can: read as text, since the plugin may be
	 * off. The class, or a class it extends, names the interface; a parent
	 * inside the plugin is read the same way and a parent in core is asked
	 * directly. An abstract class is refused: the contract's owner makes the
	 * object with no arguments.
	 */
	private static function implementsProblem(string $plugin, string $class, string $interface): ?string {
		$header = self::classHeader($plugin, $class);
		if ($header === null) {
			return "class '{$class}' could not be read";
		}
		if ($header['abstract']) {
			return "class '{$class}' is abstract";
		}
		$own = self::$plugin_classes[$plugin] ?? array();
		$seen = array();
		$reaches = self::reaches($class, $interface, function (string $name) use ($own): ?string { return $own[$name] ?? null; }, $seen);
		return $reaches ? null : "class '{$class}' does not implement {$interface}";
	}

	/**
	 * What one of a plugin's classes says of itself on its declaration line.
	 *
	 * @return array{abstract:bool,extends:?string,implements:string[]}|null
	 */
	private static function classHeader(string $plugin, string $class): ?array {
		$path = self::$plugin_classes[$plugin][$class] ?? null;
		return $path === null ? null : self::headerAt($path, $class);
	}

	/**
	 * What the class or interface $name says of itself on its declaration
	 * line in the file at $path: for a class its parent and the interfaces it
	 * names, for an interface the interfaces it extends (under 'implements').
	 *
	 * @return array{abstract:bool,extends:?string,implements:string[]}|null
	 */
	private static function headerAt(string $path, string $name): ?array {
		$source = (string)@file_get_contents($path);
		$quoted = preg_quote($name, '/');
		$names = function (string $list): array {
			$out = array();
			foreach (explode(',', $list) as $one) {
				$one = ltrim(trim($one), '\\');
				if ($one !== '') $out[] = $one;
			}
			return $out;
		};
		if (preg_match('/^[ \t]*((?:(?:abstract|final|readonly)\s+)*)class\s+' . $quoted
			. '\b(?:\s+extends\s+\\\\?([A-Za-z_][A-Za-z0-9_]*))?(?:\s+implements\s+([^{]+))?\s*\{/mi', $source, $m)) {
			return array(
				'abstract'   => stripos((string)$m[1], 'abstract') !== false,
				'extends'    => ($m[2] ?? '') !== '' ? $m[2] : null,
				'implements' => $names((string)($m[3] ?? '')),
			);
		}
		if (preg_match('/^[ \t]*interface\s+' . $quoted . '\b(?:\s+extends\s+([^{]+))?\s*\{/mi', $source, $m)) {
			return array('abstract' => false, 'extends' => null, 'implements' => $names((string)($m[1] ?? '')));
		}
		return null;
	}

	/**
	 * Whether a class file declares a public static method by this name, read
	 * as text (the plugin may be off, and its file is never run to ask). A
	 * method the class inherits is not found: the entry names a method the
	 * class itself writes. A file holding several classes is read as one, so
	 * this is a check for mistakes, and the caller of the method still asks
	 * is_callable() before it calls.
	 */
	private static function declaresStaticMethod(string $path, string $method): bool {
		$source = (string)@file_get_contents($path);
		$name = preg_quote($method, '/');
		return (bool)preg_match('/\b(?:public\s+static|static\s+public)\s+function\s+&?\s*' . $name . '\s*\(/i', $source);
	}

	/**
	 * @return string[] the active plugins, in the order entries are returned
	 * @throws RuntimeException when the active set cannot be read
	 */
	private static function activePlugins(): array {
		if (self::$test_active !== null) return self::$test_active;
		if (self::$test_active_unreadable) {
			throw new RuntimeException('The active plugins cannot be read (test).');
		}
		// getActivePlugins() answers "none" when the database cannot be read;
		// activePluginNames() throws then, so "cannot tell" is never kept as "none".
		PluginHelper::activePluginNames();
		return array_keys(PluginHelper::getActivePlugins());
	}

	/**
	 * The plugins whose row says active, whether or not their manifest can be
	 * read (activePlugins() leaves out one whose plugin.json does not parse).
	 *
	 * @return string[]
	 * @throws RuntimeException when the rows cannot be read
	 */
	private static function activeRowNames(): array {
		if (self::$test_active_rows !== null) return self::$test_active_rows;
		if (self::$test_active !== null) return self::$test_active;
		if (self::$test_active_unreadable) {
			throw new RuntimeException('The active plugins cannot be read (test).');
		}
		return PluginHelper::activePluginNames();
	}

	/**
	 * The plugins on this site that Joinery did not build, as name => true:
	 * those whose row is marked unsigned, unlogged or found. A plugin with no
	 * row, or no mark, is ours (the tree a site shipped with carries none).
	 *
	 * @throws RuntimeException when the marks cannot be read
	 */
	private static function notOurs(): array {
		if (self::$test_not_ours !== null) return array_fill_keys(self::$test_not_ours, true);
		if (self::$test_plugin_dir !== null) return array();   // a stand-in tree has no rows
		if (self::$not_ours === null) {
			try {
				$marks = implode(',', array_fill(0, count(self::NOT_OURS), '?'));
				$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT plg_name FROM plg_plugins WHERE plg_trust IN ({$marks})");
				$q->execute(self::NOT_OURS);
				self::$not_ours = array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN), true);
			} catch (Throwable $e) {
				throw new RuntimeException('Who built the plugins cannot be read: ' . $e->getMessage(), 0, $e);
			}
		}
		return self::$not_ours;
	}

	/**
	 * Did Joinery build this plugin? False for one whose internal contract
	 * entries nothing reads (notOurs()).
	 *
	 * @throws RuntimeException when the marks cannot be read
	 */
	public static function isOurs(string $plugin): bool {
		return !isset(self::notOurs()[$plugin]);
	}

	/** Is this a declared contract that only a plugin Joinery built may list? */
	public static function isInternal(string $contract): bool {
		return (self::declarationOf($contract)['status'] ?? null) === 'internal';
	}

	/** @return string[] every plugin folder holding a plugin.json */
	private static function pluginsOnDisk(): array {
		$out = array();
		foreach ((array)glob(self::pluginDir() . '/*/plugin.json') as $path) {
			$out[] = basename(dirname($path));
		}
		return $out;
	}

	private static function pluginDir(): string {
		return self::$test_plugin_dir ?? PathHelper::getIncludePath('plugins');
	}

	/** A plugin's decoded manifest, or false when it has none that parses. */
	private static function manifestOf(string $plugin) {
		if (!array_key_exists($plugin, self::$manifests)) {
			$data = false;
			if (preg_match('/^[A-Za-z0-9_\-]+$/', $plugin)) {
				$path = self::pluginDir() . '/' . $plugin . '/plugin.json';
				$decoded = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
				if (is_array($decoded)) $data = $decoded;
			}
			self::$manifests[$plugin] = $data;
		}
		return self::$manifests[$plugin];
	}

	/** A plugin's `contracts` block when it is an object, else null. */
	private static function blockOf(string $plugin): ?array {
		$manifest = self::manifestOf($plugin);
		if (!is_array($manifest) || !isset($manifest['contracts'])) return null;
		$block = $manifest['contracts'];
		if (!is_array($block) || ($block !== array() && array_is_list($block))) return null;
		return $block;
	}
}
