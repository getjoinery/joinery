<?php
/**
 * PluginInstallIdentity — one id per install of a plugin, and the ledger of
 * what that install made (spec plugin_install_identity).
 *
 * A plugin's plg_plugins row outlives its uninstall and is taken back by the
 * next install of that name, so neither the name nor the row id tells one
 * install from the next. Every install gets an install id
 * (plg_plugins.plg_install_id): made when install finds no row or an
 * uninstalled one, kept while the plugin stays installed (upgrades,
 * activation, deactivation), never reused. What outlives an uninstall on
 * purpose (a sandboxed plugin's kept files, its call log) carries the id, so
 * a later install of the same name never reaches it.
 *
 * What should go at uninstall but is a name by nature (a setting, a table, a
 * credential purpose) is written in the ledger (PluginInstallLedgerEntry)
 * under the install id: snapshot() records what the install holds after each
 * step that can make something (install, activation, sync), and migrations'
 * new tables and sequences as they appear (recordNewRelations()). Uninstall
 * finishes the ledger (finish()): each thing is removed and its row struck
 * only once it is confirmed gone. Rows left over are what uninstall could not
 * remove; the next install of that name finishes them before it makes its own
 * id, or refuses (begin()).
 *
 * One owner per thing: a thing another install's ledger holds is refused
 * (record()), so finishing one ledger never removes what another uses. What a
 * plugin's files name is not proof that it is the plugin's: a copy of a plugin
 * names the original's tables. Uninstall asks holderOf() first.
 *
 * A record number is never given twice. Core's shared tables name a plugin's
 * record by kind and number, and they outlive its tables, so the highest
 * number each sequence gave is noted on the row before anything removes it
 * (noteNumbers(), plg_last_ids), and the next install of the name goes on from
 * there (raiseNumbers(), clearNote()).
 *
 * @version 1.3 - holderOf() and notItsOwn(): whose a thing is, asked of core, of every ledger and of the plugins
 *               that were installed, before an uninstall removes anything
 * @version 1.2 - noteNumbers(), raiseNumbers(), clearNote(): a new install goes on above the numbers the earlier one gave
 * @version 1.1 - reviewer2 R1-R10: a sequence is its longest-named table's; nothing core or another installed
 *               plugin holds is removed; keys and approvals are scrubbed whatever their state
 * @version 1.0
 */
class PluginInstallIdentity {

	/** Kinds, in the order finish() removes them: credentials and grants first, the records last. */
	const KINDS = array(
		'sandbox_install', // the sbi_ row: approval, key, sealed secret
		'app_purpose',     // app credentials (apk_purpose) of a purpose its manifest declared
		'model_class',     // scope entries Class:verb on hand-made scoped keys
		'action',          // scope entries {plugin}/action on hand-made scoped keys (name: '{plugin}/')
		'signal_receiver',
		'task',
		'menu',            // amu_slug
		'setting',         // stg_name
		'deletion_rule',
		'table',
		'sequence',
		'migration',
		'version',
		'dependency',
	);

	/** Row kinds: the ledger names the row's id in the model's table. */
	const ROW_MODELS = array(
		'signal_receiver' => 'SignalReceiver',
		'task'            => 'ScheduledTask',
		'deletion_rule'   => 'DeletionRule',
		'migration'       => 'PluginMigration',
		'version'         => 'PluginVersion',
		'dependency'      => 'PluginDependency',
		'sandbox_install' => 'SandboxInstall',
	);

	const ID_PATTERN = '/^[0-9a-f]{32}$/';

	const SQL_NAME = '/^[A-Za-z_][A-Za-z0-9_]*$/';

	public static function newId(): string {
		return bin2hex(random_bytes(16));
	}

	/** The install id on the plugin's row, or null (no row, or none yet). */
	public static function idOf(string $name): ?string {
		$row = Plugin::get_by_plugin_name($name);
		$id = $row ? (string)$row->get('plg_install_id') : '';
		return preg_match(self::ID_PATTERN, $id) ? $id : null;
	}

	/**
	 * The id an install of $name runs under, for install() to set on $row.
	 * A row that is new or uninstalled is a fresh install: the earlier
	 * install's ledger is finished first (refused, naming what is left, when
	 * it cannot be), a sandboxed plugin's leftovers under its own prefix are
	 * removed (D6), and a new id is made. An installed row keeps its id; one
	 * from before ids existed gets one.
	 *
	 * @throws Exception when the earlier install left things that cannot be removed
	 */
	public static function begin(Plugin $row, string $name): string {
		$old = (string)$row->get('plg_install_id');
		$old = preg_match(self::ID_PATTERN, $old) ? $old : null;
		$fresh = !$row->key || $row->is_uninstalled();
		if (!$fresh) {
			return $old ?? self::newId();
		}
		// The row's earlier install, and any other ledger under this name (a
		// row removed by hand leaves its ledger behind): all earlier installs.
		$earlier = $old !== null ? array($old) : array();
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT DISTINCT pil_install_id FROM pil_plugin_install_ledger WHERE pil_plugin = ?');
		$stmt->execute(array($name));
		$earlier = array_unique(array_merge($earlier, $stmt->fetchAll(PDO::FETCH_COLUMN)));
		$left = array();
		foreach ($earlier as $earlier_id) {
			$left = array_merge($left, self::finish((string)$earlier_id));
		}
		if (!empty($left)) {
			throw new Exception("The earlier install of '$name' left things that could not be removed: "
				. implode(', ', $left) . '. Remove them, then install again.');
		}
		if (SandboxPlugins::isSandboxed($name)) {
			self::removeSandboxLeftovers($name);
		}
		return self::newId();
	}

	/**
	 * Existing installs (design 4): every installed plugin without an id gets
	 * one, its ledger is filled from what it holds now, and what it kept
	 * before ids existed is stamped with it: a sandboxed plugin's files
	 * (fil_source sbx_{name}), its call log, and its content-pack apply
	 * records since it was installed. Rows of plugins already uninstalled are
	 * left alone (D5). Idempotent.
	 *
	 * @return string[] one line per plugin
	 */
	public static function backfill(): array {
		$dblink = DbConnector::get_instance()->get_db_link();
		$rows = $dblink->query("SELECT plg_plugin_id, plg_name, plg_install_id, plg_installed_time FROM plg_plugins
			WHERE plg_status IS DISTINCT FROM 'uninstalled' ORDER BY plg_plugin_id")->fetchAll(PDO::FETCH_ASSOC);
		$lines = array();
		foreach ($rows as $r) {
			$name = (string)$r['plg_name'];
			$id = (string)$r['plg_install_id'];
			if (!preg_match(self::ID_PATTERN, $id)) {
				$id = self::newId();
				$dblink->prepare('UPDATE plg_plugins SET plg_install_id = ? WHERE plg_plugin_id = ?')->execute(array($id, (int)$r['plg_plugin_id']));
			}
			try {
				self::snapshot($name, $id);
			} catch (Throwable $e) {
				$lines[] = "$name: ledger not filled: " . $e->getMessage();
			}
			$dblink->prepare('UPDATE fil_files SET fil_install_id = ? WHERE fil_source = ? AND fil_install_id IS NULL')
				->execute(array($id, 'sbx_' . $name));
			$dblink->prepare('UPDATE sbl_sandbox_logs SET sbl_install_id = ? WHERE sbl_plugin = ? AND sbl_install_id IS NULL')
				->execute(array($id, $name));
			$dblink->prepare("UPDATE cpa_content_pack_applies SET cpa_source = cpa_source || '@' || ?
				WHERE cpa_source LIKE ? AND position('@' in cpa_source) = 0 AND cpa_applied_time >= COALESCE(?::timestamp, '1970-01-01')")
				->execute(array($id, 'plugin:' . str_replace('_', '\\_', $name) . '/%', $r['plg_installed_time']));
			$lines[] = "$name: install id $id";
		}
		return $lines;
	}

	/**
	 * Why a package must not go into plugins/$name now, or ''. Asked by the
	 * web side when a package is staged and by root before it moves one into
	 * the tree:
	 *
	 *   - the earlier plugin of that name is still waiting for root to remove
	 *     its files: until install makes the new id, that request still names
	 *     the row's id and would remove the new files (A10, I9);
	 *   - a sandboxed package over an installed sandboxed plugin whose
	 *     manifest id differs: a different plugin, not an upgrade (D4). An
	 *     installed copy from before ids existed takes the package's.
	 */
	public static function installRefusal(string $name, string $installed_dir, string $new_dir): string {
		if (self::removalPending($name)) {
			return "The earlier plugin named '$name' is still being removed. Install this one once that has finished (a minute or two).";
		}
		// Only over an installed plugin: an uninstalled one whose files root has
		// not removed is no plugin to tell this package apart from.
		$row = Plugin::get_by_plugin_name($name);
		if ($row && !$row->is_uninstalled() && is_dir($installed_dir)
				&& SandboxPlugins::isSandboxedDir($installed_dir) && SandboxPlugins::isSandboxedDir($new_dir)) {
			$old = self::manifestId($installed_dir);
			if ($old !== null && self::manifestId($new_dir) !== $old) {
				return "A different plugin named '$name' is installed (its id is not this package's). Uninstall it first.";
			}
		}
		return '';
	}

	/** Whether plugins/$name's removal (its uninstall's root request) has not run yet. */
	public static function removalPending(string $name): bool {
		$row = Plugin::get_by_plugin_name($name);
		if (!$row || !$row->is_uninstalled()) {
			return false;
		}
		$request = $row->get_remove_request_id();
		if ($request === '') {
			return false;
		}
		// The runner moves a request between its folders with mv, a rename on one
		// filesystem and copy-then-delete across two, so it is never in none of
		// them: 'unknown' is a request that is gone (pruned), not one in flight.
		return in_array(RootRequest::status($request)['state'], array('queued', 'running'), true);
	}

	/** A sandboxed folder's manifest id, or null when it has none. */
	private static function manifestId(string $dir): ?string {
		$data = json_decode((string)@file_get_contents($dir . '/' . SandboxManifest::FILE), true);
		$id = is_array($data) ? ($data['id'] ?? null) : null;
		return is_string($id) && preg_match(SandboxManifest::ID_PATTERN, $id) ? $id : null;
	}

	/**
	 * Record in $id's ledger what the plugin $name holds now. Called inside
	 * the transaction of each step that can make something, so a step that
	 * rolls back records nothing.
	 *
	 * @throws Exception when another install's ledger holds one of them
	 */
	public static function snapshot(string $name, ?string $id = null): void {
		$id = $id ?? self::idOf($name);
		if ($id === null) {
			return;
		}
		foreach (self::holdings($name) as $kind => $names) {
			self::record($id, $name, $kind, $names);
		}
	}

	/**
	 * Add things to $id's ledger. A thing in another install's ledger is
	 * refused, naming that plugin: two ledgers never cover one thing.
	 *
	 * @param string[] $names
	 * @throws Exception
	 */
	public static function record(string $id, string $name, string $kind, array $names): void {
		if (!in_array($kind, self::KINDS, true)) {
			throw new InvalidArgumentException("Unknown ledger kind '$kind'");
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$holder = $dblink->prepare('SELECT pil_plugin FROM pil_plugin_install_ledger
			WHERE pil_kind = ? AND pil_name = ? AND pil_install_id <> ? LIMIT 1');
		$insert = $dblink->prepare('INSERT INTO pil_plugin_install_ledger (pil_install_id, pil_plugin, pil_kind, pil_name)
			VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING');
		foreach (array_unique(array_map('strval', $names)) as $thing) {
			if ($thing === '') {
				continue;
			}
			$holder->execute(array($kind, $thing, $id));
			$other = $holder->fetchColumn();
			if ($other !== false) {
				throw new Exception("Plugin '$name' would own the $kind '$thing', which belongs to plugin '$other'.");
			}
			$insert->execute(array($id, $name, $kind, $thing));
		}
	}

	/**
	 * Every table and sequence in the schema, for recordNewRelations().
	 *
	 * @return array<string,string> name => 'table' or 'sequence'
	 */
	public static function relations(): array {
		$rows = DbConnector::get_instance()->get_db_link()->query(
			"SELECT c.relname, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
			 WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'S')")->fetchAll(PDO::FETCH_ASSOC);
		$out = array();
		foreach ($rows as $r) {
			$out[(string)$r['relname']] = $r['relkind'] === 'S' ? 'sequence' : 'table';
		}
		return $out;
	}

	/**
	 * The tables and sequences made since $before (relations()), into $id's
	 * ledger: what a migration made, which no class file names.
	 */
	public static function recordNewRelations(string $name, string $id, array $before): void {
		self::$elsewhere = null;
		$made = array('table' => array(), 'sequence' => array());
		foreach (array_diff_key(self::relations(), $before) as $rel => $kind) {
			// A relation another process made meanwhile (update_database making a
			// core table) is not the migration's.
			if (self::holderOf($kind, $rel, $name) !== null) {
				continue;
			}
			$made[$kind][] = $rel;
		}
		foreach ($made as $kind => $names) {
			if (!empty($names)) {
				self::record($id, $name, $kind, $names);
			}
		}
	}

	/** @return array<int,array{kind:string,name:string,plugin:string}> $id's ledger rows, in removal order */
	public static function entries(string $id): array {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT pil_kind, pil_name, pil_plugin FROM pil_plugin_install_ledger WHERE pil_install_id = ? ORDER BY pil_plugin_install_ledger_id');
		$stmt->execute(array($id));
		$rows = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$rows[] = array('kind' => (string)$r['pil_kind'], 'name' => (string)$r['pil_name'], 'plugin' => (string)$r['pil_plugin']);
		}
		$order = array_flip(self::KINDS);
		usort($rows, function ($a, $b) use ($order) {
			return ($order[$a['kind']] ?? 99) <=> ($order[$b['kind']] ?? 99);
		});
		return $rows;
	}

	/**
	 * Remove everything in $id's ledger, striking each row once its thing is
	 * confirmed gone.
	 *
	 * @return string[] what is left, as 'kind name', empty when all of it went
	 */
	public static function finish(string $id): array {
		self::$elsewhere = null;
		$dblink = DbConnector::get_instance()->get_db_link();
		$strike = $dblink->prepare('DELETE FROM pil_plugin_install_ledger WHERE pil_install_id = ? AND pil_kind = ? AND pil_name = ?');
		$left = array();
		$entries = self::entries($id);
		// Their numbers first. Tables and sequences whose numbers could not be
		// noted stay, in the ledger, for the next install to finish.
		$noted = true;
		try {
			$names = array('table' => array(), 'sequence' => array());
			foreach ($entries as $e) {
				$names[$e['kind']][] = $e['name'];
			}
			if ($entries) {
				self::noteNumbers($entries[0]['plugin'], $names['table'], $names['sequence']);
			}
		} catch (Throwable $t) {
			error_log("[PluginInstallIdentity] could not note the last numbers of '{$entries[0]['plugin']}': " . $t->getMessage());
			$noted = false;
		}
		foreach ($entries as $e) {
			if (!$noted && in_array($e['kind'], array('table', 'sequence'), true)) {
				$left[] = $e['kind'] . ' ' . $e['name'];
				continue;
			}
			try {
				$gone = self::remove($e['kind'], $e['name'], $e['plugin']);
			} catch (Throwable $t) {
				error_log("[PluginInstallIdentity] could not remove {$e['kind']} '{$e['name']}' of '{$e['plugin']}': " . $t->getMessage());
				$gone = false;
			}
			if ($gone) {
				$strike->execute(array($id, $e['kind'], $e['name']));
			} else {
				$left[] = $e['kind'] . ' ' . $e['name'];
			}
		}
		return $left;
	}

	/**
	 * Note the numbers of everything install $id of $name holds, before an
	 * uninstall removes any of it: what its classes name and what its ledger
	 * does.
	 */
	public static function noteNumbersOf(string $name, string $id): void {
		$held = self::tablesAndSequences($name, $id);
		self::noteNumbers($name, $held['table'], $held['sequence']);
	}

	/**
	 * Note on $name's row (plg_last_ids) the highest number that each of these
	 * sequences, and each sequence feeding one of these tables, has given. A
	 * note is raised, never lowered. A sequence that gave none is not noted.
	 *
	 * @param string[] $tables
	 * @param string[] $sequences
	 */
	public static function noteNumbers(string $name, array $tables, array $sequences): void {
		$given = array_filter(self::givenNumbers($tables, $sequences));
		$row = $given ? Plugin::get_by_plugin_name($name) : null;
		if (!$row) {
			return;
		}
		$before = self::notedNumbers($name);
		$note = $before;
		foreach ($given as $sequence => $number) {
			$note[$sequence] = max($number, $note[$sequence] ?? 0);
		}
		if ($note !== $before) {
			Plugin::updateColumns((int)$row->key, array('plg_last_ids' => json_encode($note)));
		}
	}

	/** @return array<string,int> what $name's row notes: sequence => the highest number it gave */
	public static function notedNumbers(string $name): array {
		$row = Plugin::get_by_plugin_name($name);
		$note = $row ? json_decode((string)$row->get('plg_last_ids'), true) : null;
		$out = array();
		foreach (is_array($note) ? $note : array() as $sequence => $number) {
			if (preg_match(self::SQL_NAME, (string)$sequence) && is_int($number) && $number > 0) {
				$out[(string)$sequence] = $number;
			}
		}
		return $out;
	}

	/**
	 * Set the sequences of an install going on now above every number an
	 * earlier install of $name gave. Install calls it when the tables are
	 * made, before a migration can add a row, and again after the migrations,
	 * for a table one of them made. A sequence only ever moves forward.
	 *
	 * A noted sequence goes on from its note. One this install made that no
	 * note names goes on from the highest number a shared table still holds
	 * for the plugin's kinds (PluginSharedRows::highestNumber()).
	 *
	 * @param array<string,string> $before relations(), as it was before the install made anything
	 * @param int|null $above what the first call answered: the second sets the
	 *                        same number, not one the migrations' own rows raised
	 * @return int|null the number the sequences without a note went above, null when there were none
	 */
	public static function raiseNumbers(string $name, string $id, array $before, ?int $above = null): ?int {
		$dblink = DbConnector::get_instance()->get_db_link();
		$relations = self::relations();
		$noted = self::notedNumbers($name);
		foreach ($noted as $sequence => $number) {
			if (($relations[$sequence] ?? '') === 'sequence') {
				DatabaseUpdater::advanceSequence($sequence, $number, $dblink);
			}
		}
		$made = array_keys(array_diff_key($relations, $before, $noted), 'sequence', true);
		if (!$made) {
			return $above;
		}
		$held = self::tablesAndSequences($name, $id);
		$made = array_intersect($made, $held['sequence']);
		if (!$made) {
			return $above;
		}
		if ($above === null) {
			$manifest = PluginManager::getInstance()->liveManifest($name);
			$above = PluginSharedRows::highestNumber(is_array($manifest) ? $manifest : array(), $held['table']);
		}
		foreach ($made as $sequence) {
			DatabaseUpdater::advanceSequence($sequence, $above, $dblink);
		}
		return $above;
	}

	/**
	 * The note has been gone on from. Written on its own, inside the install's
	 * transaction: an install that rolls back keeps its note.
	 */
	public static function clearNote(string $name): void {
		$row = Plugin::get_by_plugin_name($name);
		if ($row && $row->get('plg_last_ids') !== null) {
			Plugin::updateColumns((int)$row->key, array('plg_last_ids' => null));
		}
	}

	/** @return array{table: string[], sequence: string[]} what $name's classes name and install $id's ledger does */
	private static function tablesAndSequences(string $name, string $id): array {
		$held = self::holdings($name);
		$out = array('table' => $held['table'] ?? array(), 'sequence' => $held['sequence'] ?? array());
		foreach (self::entries($id) as $e) {
			if (isset($out[$e['kind']])) {
				$out[$e['kind']][] = $e['name'];
			}
		}
		return array_map(function ($names) { return array_values(array_unique($names)); }, $out);
	}

	/**
	 * The highest number each of these sequences, and each sequence feeding
	 * one of these tables, may have given: the higher of its own last number
	 * and the highest in the column it fills, since rows can be brought in
	 * with numbers of their own. The column is the one whose default the
	 * sequence is, whatever the sequence is called.
	 *
	 * @return array<string,int> 0 for one that gave none
	 */
	private static function givenNumbers(array $tables, array $sequences): array {
		if (!$tables && !$sequences) {
			return array();
		}
		$names = function (array $list) {
			// Never an empty IN (): '' names no relation.
			return array_values(preg_grep(self::SQL_NAME, array_map('strval', $list))) ?: array('');
		};
		$tables = $names($tables);
		$sequences = $names($sequences);
		$marks = function (array $list) { return implode(',', array_fill(0, count($list), '?')); };
		$dblink = DbConnector::get_instance()->get_db_link();
		$stmt = $dblink->prepare("SELECT s.relname AS sequence, t.relname AS filled, a.attname AS filled_column
			FROM pg_class s
			JOIN pg_namespace n ON n.oid = s.relnamespace
			LEFT JOIN (
				SELECT d.refobjid AS sequence_id, f.adrelid AS table_id, f.adnum AS column_number
				FROM pg_depend d JOIN pg_attrdef f ON f.oid = d.objid
				WHERE d.classid = 'pg_attrdef'::regclass AND d.refclassid = 'pg_class'::regclass
				UNION
				SELECT d.objid, d.refobjid, d.refobjsubid
				FROM pg_depend d
				WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass
				  AND d.refobjsubid > 0 AND d.deptype IN ('a', 'i')
			) fills ON fills.sequence_id = s.oid
			LEFT JOIN pg_class t ON t.oid = fills.table_id AND t.relkind = 'r'
			LEFT JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = fills.column_number
				AND a.atttypid IN ('int2'::regtype, 'int4'::regtype, 'int8'::regtype)
			WHERE n.nspname = current_schema() AND s.relkind = 'S'
			  AND (s.relname IN (" . $marks($sequences) . ') OR t.relname IN (' . $marks($tables) . '))');
		$stmt->execute(array_merge($sequences, $tables));
		$out = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$sequence = (string)$r['sequence'];
			if (!preg_match(self::SQL_NAME, $sequence)) {
				continue;
			}
			if (!isset($out[$sequence])) {
				$out[$sequence] = (int)$dblink->query('SELECT CASE WHEN is_called THEN last_value ELSE last_value - 1 END FROM ' . $sequence)->fetchColumn();
			}
			if ($r['filled_column'] !== null && preg_match(self::SQL_NAME, (string)$r['filled'])
					&& preg_match(self::SQL_NAME, (string)$r['filled_column'])) {
				$out[$sequence] = max($out[$sequence], (int)$dblink->query('SELECT COALESCE(MAX(' . $r['filled_column'] . '), 0) FROM ' . $r['filled'])->fetchColumn());
			}
		}
		return $out;
	}

	/**
	 * What plugin $name holds now, by kind. Read by name, which is right
	 * while it is installed: everything under its name is this install's,
	 * and a leftover of an earlier one was finished or removed by begin().
	 *
	 * @return array<string,string[]>
	 */
	public static function holdings(string $name): array {
		$out = array_fill_keys(self::KINDS, array());
		$sandboxed = SandboxPlugins::isSandboxed($name);
		$manager = PluginManager::getInstance();
		$manifest = null;
		try {
			$manifest = $manager->liveManifest($name);
		} catch (Throwable $e) {
			$manifest = null;
		}

		// Settings and credential purposes it declares.
		try {
			$declared = $sandboxed
				? SandboxSettings::declarationsFor(SandboxPlugins::manifest($name))
				: PluginHelper::getInstance($name)->getDeclaredSettings();
			foreach ((array)$declared as $d) {
				if (is_array($d) && is_string($d['name'] ?? null)) {
					$out['setting'][] = $d['name'];
				}
			}
		} catch (Throwable $e) {
			// No readable manifest: nothing declared to record.
		}
		if (is_array($manifest) && is_array($manifest['appAccess'] ?? null)) {
			foreach (array_keys($manifest['appAccess']) as $purpose) {
				if (preg_match(AppAccess::NAME_PATTERN, (string)$purpose)) {
					$out['app_purpose'][] = (string)$purpose;
				}
			}
		}

		// Tables and model classes.
		$tables = array();
		if ($sandboxed) {
			foreach (SandboxModels::classesFor($name) as $class) {
				$out['model_class'][] = $class;
				$tables[] = $class::$tablename;
			}
			$tables = array_merge($tables, array_keys(SandboxPluginManager::recordedTables($name)));
		} else {
			$tables = self::declaredTables($name);
			foreach (self::classFiles($name) as $file) {
				$content = (string)file_get_contents($file);
				if (preg_match_all('/^\s*(?:final\s+|abstract\s+)?class\s+([A-Za-z_][A-Za-z0-9_]*)\s+extends\s+SystemBase\b/m', $content, $mm)) {
					$out['model_class'] = array_merge($out['model_class'], $mm[1]);
				}
			}
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$exists = $dblink->prepare('SELECT to_regclass(?) IS NOT NULL');
		$seqs = $dblink->prepare("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
			WHERE n.nspname = current_schema() AND c.relkind = 'S' AND c.relname LIKE ?");
		foreach (array_unique($tables) as $table) {
			if (!preg_match(self::SQL_NAME, $table)) {
				continue;
			}
			$exists->execute(array($table));
			if (!$exists->fetchColumn()) {
				continue;
			}
			$out['table'][] = $table;
			$seqs->execute(array(str_replace('_', '\\_', $table) . '\\_%'));
			foreach ($seqs->fetchAll(PDO::FETCH_COLUMN) as $seq) {
				// abc_things_archive_id_seq is abc_things_archive's, not abc_things'.
				if (self::tableOfSequence((string)$seq) === $table) {
					$out['sequence'][] = $seq;
				}
			}
		}
		$out['action'][] = $name . '/';

		// Menu slugs it was given.
		$row = Plugin::get_by_plugin_name($name);
		$meta = $row ? json_decode((string)$row->get('plg_metadata'), true) : null;
		if (is_array($meta) && is_array($meta['_menu_slugs'] ?? null)) {
			$out['menu'] = array_values(array_filter($meta['_menu_slugs'], 'is_string'));
		}

		// Records under its name.
		foreach (array(
			'task'            => array('SELECT sct_scheduled_task_id FROM sct_scheduled_tasks WHERE sct_plugin_name = ?'),
			'version'         => array('SELECT plv_plugin_version_id FROM plv_plugin_versions WHERE plv_plugin_name = ?'),
			'dependency'      => array('SELECT pld_plugin_dependency_id FROM pld_plugin_dependencies WHERE pld_plugin_name = ?'),
			'migration'       => array('SELECT plm_plugin_migration_id FROM plm_plugin_migrations WHERE plm_plugin_name = ?'),
			'deletion_rule'   => array('SELECT del_deletion_rule_id FROM del_deletion_rules WHERE del_plugin = ?'),
			'signal_receiver' => array('SELECT sgr_signal_receiver_id FROM sgr_signal_receivers WHERE sgr_plugin = ?'),
			'sandbox_install' => array('SELECT sbi_sandbox_install_id FROM sbi_sandbox_installs WHERE sbi_plugin = ?'),
		) as $kind => $q) {
			$stmt = $dblink->prepare($q[0]);
			$stmt->execute(array($name));
			$out[$kind] = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		}
		return array_filter($out);
	}

	/**
	 * Remove one thing, and say whether it is gone. Gone already is gone.
	 */
	private static function remove(string $kind, string $thing, string $plugin): bool {
		$dblink = DbConnector::get_instance()->get_db_link();
		// A thing a later version handed to core or to another plugin is no
		// longer this install's to remove: struck, left in place.
		if (in_array($kind, array('setting', 'table', 'sequence', 'menu', 'app_purpose'), true) && self::holderOf($kind, $thing, $plugin) !== null) {
			return true;
		}
		if (isset(self::ROW_MODELS[$kind])) {
			$class = self::ROW_MODELS[$kind];
			if (!ctype_digit($thing)) {
				return true;
			}
			$count = $dblink->prepare('SELECT COUNT(*) FROM ' . $class::$tablename . ' WHERE ' . $class::$pkey_column . ' = ?');
			$count->execute(array((int)$thing));
			if ((int)$count->fetchColumn() === 0) {
				return true;
			}
			if ($kind === 'sandbox_install') {
				$row = new SandboxInstall((int)$thing, TRUE);
				if ($row->key && (string)$row->get('sbi_plugin') === $plugin) {
					SandboxCredentials::forget($plugin);
				} elseif ($row->key) {
					$row->permanent_delete();
				}
			} else {
				$row = new $class((int)$thing, TRUE);
				if ($row->key) {
					$row->permanent_delete();
				}
			}
			$count->execute(array((int)$thing));
			return (int)$count->fetchColumn() === 0;
		}
		switch ($kind) {
			case 'setting':
				$dblink->prepare('DELETE FROM stg_settings WHERE stg_name = ?')->execute(array($thing));
				$stmt = $dblink->prepare('SELECT COUNT(*) FROM stg_settings WHERE stg_name = ?');
				$stmt->execute(array($thing));
				return (int)$stmt->fetchColumn() === 0;
			case 'app_purpose':
				// A purpose an active plugin declares is that plugin's to keep.
				if (AppAccess::isDeclared($thing)) {
					return true;
				}
				foreach (new MultiApiKey(array('purpose' => $thing)) as $key) {
					$key->permanent_delete();
				}
				return count(new MultiApiKey(array('purpose' => $thing))) === 0;
			case 'model_class':
			case 'action':
				return self::scrubScopes($kind, $thing);
			case 'menu':
				$dblink->prepare('DELETE FROM amu_admin_menus WHERE amu_slug = ?')->execute(array($thing));
				$stmt = $dblink->prepare('SELECT COUNT(*) FROM amu_admin_menus WHERE amu_slug = ?');
				$stmt->execute(array($thing));
				return (int)$stmt->fetchColumn() === 0;
			case 'table':
			case 'sequence':
				if (!preg_match(self::SQL_NAME, $thing)) {
					return true;
				}
				$dblink->exec(($kind === 'table' ? 'DROP TABLE IF EXISTS ' : 'DROP SEQUENCE IF EXISTS ') . $thing . ' CASCADE');
				$stmt = $dblink->prepare('SELECT to_regclass(?) IS NULL');
				$stmt->execute(array($thing));
				return (bool)$stmt->fetchColumn();
		}
		return false;
	}

	/**
	 * Take a gone plugin's model class or actions out of every sandboxed
	 * plugin's approval (R9): a key's scope is rebuilt from the approval at
	 * each mint, so a later model of the same class name would otherwise be
	 * reached on the old approval. A plugin that still asks for it shows it as
	 * waiting for approval.
	 */
	private static function scrubConsents(string $kind, string $thing): void {
		foreach (new MultiSandboxInstall(array()) as $install) {
			$consent = $install->consent();
			$changed = false;
			if ($kind === 'model_class') {
				foreach (array('records', 'own_records') as $part) {
					if (isset($consent[$part][$thing])) {
						unset($consent[$part][$thing]);
						$changed = true;
					}
				}
			} elseif (isset($consent['actions']) && is_array($consent['actions'])) {
				$kept = array_values(array_filter($consent['actions'], function ($a) use ($thing) {
					return strpos((string)$a, $thing) !== 0;
				}));
				if ($kept !== $consent['actions']) {
					$consent['actions'] = $kept;
					$changed = true;
				}
			}
			if ($changed) {
				SandboxInstall::updateColumns((int)$install->key, array('sbi_consent' => json_encode($consent)));
				error_log("[PluginInstallIdentity] approval of sandboxed plugin '" . $install->get('sbi_plugin') . "': removed $kind '$thing'");
			}
		}
	}

	/** @return string[] the model files of a plugin with PHP of its own */
	private static function classFiles(string $name): array {
		return glob(PathHelper::getAbsolutePath("plugins/{$name}/data") . '/*_class.php') ?: array();
	}

	/**
	 * The tables the plugin's model files name, whether they exist or not, read
	 * as text: a file is never loaded to learn it, for a copy of another plugin
	 * declares that plugin's classes a second time, which ends the program.
	 *
	 * @return array<string,string> model file => table
	 */
	public static function declaredTables(string $name): array {
		$tables = array();
		foreach (self::classFiles($name) as $file) {
			if (preg_match('/\$tablename\s*=\s*[\'"]([^\'"]+)[\'"]/', (string)file_get_contents($file), $m) && preg_match(self::SQL_NAME, $m[1])) {
				$tables[$file] = $m[1];
			}
		}
		return array_unique($tables);
	}

	/**
	 * What the plugin's files name and its uninstall leaves: the settings and
	 * credential purposes of its manifest, and the tables of its models, that
	 * core or another plugin holds. Of a plugin that was never installed it is
	 * all of them, for it made none.
	 *
	 * @return array<string,array<string,string>> kind => thing => its holder, '' when nobody else holds it
	 * @throws Throwable when whose one is could not be told
	 */
	public static function notItsOwn(Plugin $plugin, array $manifest): array {
		self::$elsewhere = null;
		$name = (string)$plugin->get('plg_name');
		$named = array(
			'setting'     => array_filter(array_column(array_filter((array)($manifest['settings'] ?? array()), 'is_array'), 'name'), 'is_string'),
			'app_purpose' => array_map('strval', array_keys((array)($manifest['appAccess'] ?? array()))),
			'table'       => self::declaredTables($name),
		);
		$out = array();
		foreach ($named as $kind => $things) {
			$out[$kind] = array();
			foreach ($things as $thing) {
				$holder = self::holderOf($kind, $thing, $name);
				if ($holder !== null || !$plugin->was_installed()) {
					$out[$kind][$thing] = (string)$holder;
				}
			}
		}
		return $out;
	}

	/** @var array<string,array<string,mixed>>|null kind => what core holds, and 'others' => plugin => what it holds, for one finish() */
	private static $elsewhere = null;

	/**
	 * Who holds $thing when it is not $plugin's to remove: 'core', another
	 * plugin's name, or null when nobody else does. Asked in this order:
	 *
	 *   - core: its settings (settings.json), tables (core data classes) and
	 *     menu slugs (admin_menus.json);
	 *   - another plugin's ledger, whatever became of that plugin: off, in
	 *     error, its folder gone;
	 *   - what another plugin that was installed holds now (holdings()).
	 *
	 * A plugin that was only found in the tree, or refused at install, holds
	 * nothing (Plugin::was_installed()). A sequence is held with its table.
	 *
	 * @throws Throwable when it could not be told; nothing may be removed on that.
	 *                   A DomainException names the plugin that stands in the way
	 */
	public static function holderOf(string $kind, string $thing, string $plugin): ?string {
		if ($kind === 'sequence') {
			$table = self::tableOfSequence($thing);
			return $table === null ? null : self::holderOf('table', $table, $plugin);
		}
		if ($kind === 'setting' && (SettingsDeclarations::get($thing)['_source'] ?? '') === 'core') {
			return 'core';
		}
		if (self::$elsewhere === null) {
			self::$elsewhere = array('table' => array(), 'menu' => array(), 'setting' => array());
			foreach (LibraryFunctions::discover_model_classes(array('require_tablename' => true, 'include_plugins' => false)) as $class) {
				self::$elsewhere['table'][$class::$tablename] = true;
			}
			$menus = json_decode((string)@file_get_contents(PathHelper::getIncludePath('admin_menus.json')), true);
			array_walk_recursive($menus, function ($value, $key) {
				if ($key === 'slug' && is_string($value)) {
					self::$elsewhere['menu'][$value] = true;
				}
			});
			self::$elsewhere['others'] = array();
		}
		if (isset(self::$elsewhere[$kind][$thing])) {
			return 'core';
		}
		$ledger = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT pil_plugin FROM pil_plugin_install_ledger WHERE pil_kind = ? AND pil_name = ? AND pil_plugin <> ? LIMIT 1');
		$ledger->execute(array($kind, $thing, $plugin));
		$holder = $ledger->fetchColumn();
		if ($holder !== false) {
			return (string)$holder;
		}
		// What another plugin's files name, read once per plugin per finish().
		foreach (new MultiPlugin(array()) as $plugin_row) {
			$other = (string)$plugin_row->get('plg_name');
			if ($other === $plugin || !$plugin_row->was_installed()) {
				continue;
			}
			try {
				self::$elsewhere['others'][$other] = self::$elsewhere['others'][$other] ?? self::holdings($other);
			} catch (Throwable $e) {
				throw new DomainException("the files of plugin '$other' cannot be read", 0, $e);
			}
			if (in_array($thing, self::$elsewhere['others'][$other][$kind] ?? array(), true)) {
				return $other;
			}
		}
		return null;
	}

	/**
	 * The table a sequence belongs to: the longest existing table name it
	 * starts with plus '_'. Once its own table is dropped, a shorter-named one
	 * can answer instead; a sequence then taken for core's is left in place, an
	 * orphan, never another table's dropped.
	 */
	public static function tableOfSequence(string $seq): ?string {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
			 WHERE n.nspname = current_schema() AND c.relkind = 'r' AND ? LIKE replace(c.relname, '_', '\\_') || '\\_%'
			 ORDER BY length(c.relname) DESC LIMIT 1");
		$stmt->execute(array($seq));
		$table = $stmt->fetchColumn();
		return $table === false ? null : (string)$table;
	}

	/**
	 * Take a gone plugin's model class or actions out of every scoped API key
	 * (A11): a hand-made key naming them would otherwise reach a later
	 * plugin's model of that class name. Each key changed is logged.
	 */
	private static function scrubScopes(string $kind, string $thing): bool {
		self::scrubConsents($kind, $thing);
		$dblink = DbConnector::get_instance()->get_db_link();
		$like = $kind === 'action' ? '%' . $thing . '%' : '%' . $thing . ':%';
		// Every key, on or off: one switched back on must not reach a later
		// plugin's model of the same name.
		$stmt = $dblink->prepare("SELECT apk_api_key_id FROM apk_api_keys WHERE apk_scope LIKE ?");
		$stmt->execute(array($like));
		foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $key_id) {
			$key = new ApiKey((int)$key_id, TRUE);
			if (!$key->key) {
				continue;
			}
			$scope = $key->scope();
			$kept = array_values(array_filter($scope, function ($entry) use ($kind, $thing) {
				return $kind === 'action' ? strpos($entry, $thing) !== 0 : strpos($entry, $thing . ':') !== 0;
			}));
			if ($kept === $scope) {
				continue;
			}
			// An emptied scope would read as unscoped (ApiKey::scope()), which
			// reaches everything: a key with nothing else in its scope is
			// switched off, and its scope is the one entry '-', an action no
			// code can have, so switched back on it reaches nothing.
			if (empty($kept)) {
				ApiKey::updateColumns((int)$key->key, array('apk_scope' => '-', 'apk_is_active' => false));
				error_log("[PluginInstallIdentity] API key {$key->key}: switched off; its scope named only $kind '$thing' of a plugin that is gone");
			} else {
				ApiKey::updateColumns((int)$key->key, array('apk_scope' => implode(',', $kept)));
				error_log("[PluginInstallIdentity] API key {$key->key}: removed the scope entries for $kind '$thing'");
			}
		}
		return true;
	}

	/**
	 * D6: a fresh sandboxed install's own prefixed settings and tables
	 * (sbx_{name}__...) that no ledger holds can only be an earlier same-name
	 * install's; they are removed, so they are remade, not inherited.
	 */
	private static function removeSandboxLeftovers(string $name): void {
		if (!preg_match(SandboxManifest::NAME_PATTERN, $name)) {
			return;
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$prefix = str_replace('_', '\\_', 'sbx_' . $name . '__') . '%';
		$held = $dblink->prepare('SELECT 1 FROM pil_plugin_install_ledger WHERE pil_kind = ? AND pil_name = ? LIMIT 1');
		$stmt = $dblink->prepare('SELECT stg_name FROM stg_settings WHERE stg_name LIKE ?');
		$stmt->execute(array($prefix));
		foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $setting) {
			$held->execute(array('setting', $setting));
			if (!$held->fetchColumn()) {
				self::remove('setting', (string)$setting, $name);
			}
		}
		$stmt = $dblink->prepare("SELECT c.relname, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
			WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'S') AND c.relname LIKE ? ORDER BY c.relkind DESC");
		$stmt->execute(array($prefix));
		$relations = $stmt->fetchAll(PDO::FETCH_ASSOC);
		self::noteNumbers($name, array(), array_column(array_filter($relations, function ($rel) { return $rel['relkind'] === 'S'; }), 'relname'));
		foreach ($relations as $rel) {
			$kind = $rel['relkind'] === 'S' ? 'sequence' : 'table';
			$held->execute(array($kind, $rel['relname']));
			if (!$held->fetchColumn()) {
				self::remove($kind, (string)$rel['relname'], $name);
			}
		}
	}
}
