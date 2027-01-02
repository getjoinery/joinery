<?php
/**
 * PluginSharedRows — what a plugin's records have in core's shared tables.
 *
 * A photo, a saved version, a search text, an attachment, a reaction or a
 * report names the record it belongs to by kind and number ('event', 12), so
 * dropping the plugin's own tables does not reach it. Uninstall clears those
 * rows here, before the tables go (clear()).
 *
 * The kinds are the ones the plugin's manifest declares under `contracts`:
 * CLEARED names the contracts each table's kinds come from. They are read
 * from the manifest uninstall holds, never from the registries, which answer
 * for active plugins alone. A kind nobody declared is not guessed: its rows
 * stay, and no new record is given their numbers
 * (PluginInstallIdentity::noteNumbers()).
 *
 * One owner per kind: a kind of core's (CORE_KINDS), and one that any other
 * installed plugin declares, on or off, is never cleared.
 *
 * Some shared tables are history of the site rather than the plugin's content
 * and keep their rows (KEPT). They are read only for the highest number they
 * hold (highestNumber()), which an install with no note goes on from.
 *
 * @version 1.0.1 - a plugin that was never installed holds no kind
 * @version 1.0
 */
class PluginSharedRows {

	/**
	 * The tables uninstall clears: the column naming the kind, the one holding
	 * the record's number, and the contracts whose entries name the kinds.
	 */
	const CLEARED = array(
		'eph_entity_photos'      => array('model' => 'EntityPhoto', 'kind' => 'eph_entity_type', 'number' => 'eph_entity_id',
			'contracts' => array('entity_photo')),
		'spm_seo_page_metadata'  => array('model' => 'SeoPageMetadata', 'kind' => 'spm_entity_type', 'number' => 'spm_entity_id',
			'contracts' => array('seo_entity')),
		'cvn_content_versions'   => array('model' => 'ContentVersion', 'kind' => 'cvn_type', 'number' => 'cvn_foreign_key_id',
			'contracts' => array('content_versions')),
		'eat_entity_attachments' => array('model' => 'EntityAttachment', 'kind' => 'eat_entity_type', 'number' => 'eat_entity_id',
			'contracts' => array('record_kinds')),
		'rct_reactions'          => array('model' => 'Reaction', 'kind' => 'rct_entity_type', 'number' => 'rct_entity_id',
			'contracts' => array('reaction_entity_type', 'record_kinds')),
		'rpt_content_reports'    => array('model' => 'ContentReport', 'kind' => 'rpt_entity_type', 'number' => 'rpt_entity_id',
			'contracts' => array('content_report_handler', 'record_kinds')),
	);

	/**
	 * The tables left as they are, each as FROM, kind column, number column:
	 * visits, who changed what, mail sent or waiting, the site's files, groups.
	 */
	const KEPT = array(
		array('sev_session_analytics', 'sev_entity_type', 'sev_entity_id'),
		array('vse_visitor_events', 'vse_ref_type', 'vse_ref_id'),
		array('cht_change_tracking', 'cht_entity_type', 'cht_entity_id'),
		array('cht_change_tracking', 'cht_reference_type', 'cht_reference_id'),
		array('equ_queued_emails', 'equ_entity_type', 'equ_entity_id'),
		array('fil_files', 'fil_access_provider', 'fil_access_ref'),
		array('grm_group_members JOIN grp_groups ON grp_group_id = grm_grp_group_id', 'grp_category', 'grm_foreign_key_id'),
	);

	/**
	 * Every contract whose entries name a kind of record, and the field that
	 * does. An access gate's key is the kind a gated file names.
	 */
	const KIND_CONTRACTS = array(
		'entity_photo'           => 'type',
		'seo_entity'             => 'type',
		'content_versions'       => 'type',
		'reaction_entity_type'   => 'type',
		'content_report_handler' => 'type',
		'record_kinds'           => 'type',
		'access_gate'            => 'key',
	);

	/** Core's own kinds. No manifest makes them a plugin's. */
	const CORE_KINDS = array(
		'user', 'file', 'folder', 'video', 'group', 'conversation', 'message', 'subscription_tier',
		'admin', 'admin_action', 'email', 'email_template', 'agent_file',
	);

	/** Rows read at a time by clear(). */
	const BATCH = 200;

	/**
	 * Delete what $plugin's records left in the shared tables, as each row
	 * goes when one record is deleted for good: an attachment with its file, a
	 * photo's row alone (its file stays in Files), saved versions in one
	 * statement, the rest through their models. A failure is reported and the
	 * next row or table goes on.
	 *
	 * @param array $manifest the plugin's manifest, as uninstall holds it
	 * @return array{removed: array<string,int>, failed: array<string,string>} both by table
	 */
	public static function clear(string $plugin, array $manifest): array {
		$out = array('removed' => array(), 'failed' => array());
		try {
			$tables = self::clearable($plugin, $manifest);
		} catch (Throwable $e) {
			// Whose a kind is could not be told: nothing is cleared.
			foreach (array_keys(self::kindsByTable($manifest)) as $table) {
				$out['failed'][$table] = $e->getMessage();
			}
			return $out;
		}
		foreach ($tables as $table => $kinds) {
			$out['removed'][$table] = 0;
			foreach ($kinds as $kind) {
				try {
					if ($table === 'cvn_content_versions') {
						$out['removed'][$table] += ContentVersion::delete_kind($kind);
					} else {
						self::clearKind($table, $kind, $out);
					}
				} catch (Throwable $e) {
					$out['failed'][$table] = $e->getMessage();
				}
			}
		}
		$out['removed'] = array_filter($out['removed']);
		return $out;
	}

	/**
	 * How many rows clear() would delete, by table. Deletes nothing.
	 *
	 * @return array<string,int> only tables with rows
	 * @throws RuntimeException as clearable()
	 */
	public static function count(string $plugin, array $manifest): array {
		$out = array();
		foreach (self::clearable($plugin, $manifest) as $table => $kinds) {
			$spec = self::CLEARED[$table];
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				"SELECT COUNT(*) FROM $table WHERE {$spec['kind']} IN (" . implode(',', array_fill(0, count($kinds), '?')) . ')');
			$q->execute(self::stored($table, $kinds));
			$out[$table] = (int)$q->fetchColumn();
		}
		return array_filter($out);
	}

	/**
	 * The kinds of $plugin's that uninstall clears, by table: those its
	 * manifest declares for the table, less core's and less every kind another
	 * installed plugin declares.
	 *
	 * @return array<string,string[]> only tables with a kind to clear
	 * @throws RuntimeException when another installed plugin's manifest cannot be read
	 */
	public static function clearable(string $plugin, array $manifest): array {
		$tables = self::kindsByTable($manifest);
		if (!$tables) {
			return array();
		}
		$not_ours = array_merge(self::CORE_KINDS, self::kindsOfOthers($plugin));
		$out = array();
		foreach ($tables as $table => $kinds) {
			$kinds = array_values(array_diff($kinds, $not_ours));
			if ($table === 'cvn_content_versions') {
				$kinds = array_values(array_filter($kinds, function ($kind) { return ContentVersion::type_of($kind) !== null; }));
			}
			if ($kinds) {
				$out[$table] = $kinds;
			}
		}
		return $out;
	}

	/**
	 * The highest record number any shared table, cleared or kept, holds for
	 * the plugin's kinds; 0 when none does. The mail queue names a record by
	 * its table, so $tables are kinds here too.
	 *
	 * One number for the whole plugin: a kind does not say which of its tables
	 * it numbers.
	 *
	 * @param string[] $tables the plugin's own tables
	 */
	public static function highestNumber(array $manifest, array $tables): int {
		$kinds = array_diff(array_unique(array_merge(self::kinds($manifest), array_filter($tables, 'is_string'))), self::CORE_KINDS);
		if (!$kinds) {
			return 0;
		}
		$sources = self::KEPT;
		foreach (self::CLEARED as $table => $spec) {
			$sources[] = array($table, $spec['kind'], $spec['number']);
		}
		$highest = 0;
		foreach ($sources as list($from, $kind_column, $number_column)) {
			$values = self::stored($from, $kinds);
			if (!$values) {
				continue;
			}
			$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT COALESCE(MAX($number_column), 0) FROM $from WHERE $kind_column IN ("
				. implode(',', array_fill(0, count($values), '?')) . ')');
			$q->execute($values);
			$highest = max($highest, (int)$q->fetchColumn());
		}
		return $highest;
	}

	/**
	 * The kinds of record a manifest declares, whatever the table.
	 *
	 * @param string[]|null $contracts only those these contracts name
	 * @return string[]
	 */
	public static function kinds(array $manifest, ?array $contracts = null): array {
		$out = array();
		foreach ($contracts ?? array_keys(self::KIND_CONTRACTS) as $contract) {
			$entries = $manifest['contracts'][$contract] ?? null;
			foreach (is_array($entries) ? $entries : array() as $entry) {
				$kind = is_array($entry) ? ($entry[self::KIND_CONTRACTS[$contract]] ?? null) : null;
				if (is_string($kind) && preg_match('/^[a-z][a-z0-9_]*$/D', $kind)) {
					$out[$kind] = true;
				}
			}
		}
		return array_map('strval', array_keys($out));
	}

	/** @return array<string,string[]> the declared kinds of each table in CLEARED that has any */
	private static function kindsByTable(array $manifest): array {
		$out = array();
		foreach (self::CLEARED as $table => $spec) {
			$out[$table] = self::kinds($manifest, $spec['contracts']);
		}
		return array_filter($out);
	}

	/**
	 * Every kind the other installed plugins declare, on or off. One whose
	 * folder is gone answers from the manifest its row kept; one that was
	 * never installed (a refused copy of this plugin) has no records.
	 *
	 * @return string[]
	 * @throws RuntimeException when one's manifest cannot be read: what it holds is then unknown
	 */
	private static function kindsOfOthers(string $plugin): array {
		$kinds = array();
		foreach (new MultiPlugin(array()) as $other) {
			$name = (string)$other->get('plg_name');
			if ($name === $plugin || !$other->was_installed()) {
				continue;
			}
			$manifest = $other->get_plugin_metadata() ?? json_decode((string)$other->get('plg_metadata'), true);
			if (!is_array($manifest)) {
				throw new RuntimeException("the manifest of plugin '$name' cannot be read, so the kinds of record it holds are not known");
			}
			$kinds = array_merge($kinds, self::kinds($manifest));
		}
		return $kinds;
	}

	/** The values a table's kind column holds for these kinds: saved versions store a number for each. */
	private static function stored(string $table, array $kinds): array {
		if ($table !== 'cvn_content_versions') {
			return array_values($kinds);
		}
		$types = array_filter(array_map(array('ContentVersion', 'type_of'), $kinds), 'is_int');
		return array_values(array_map('strval', $types));
	}

	/** Delete every row of one kind through its model, a batch at a time, adding to clear()'s answer. */
	private static function clearKind(string $table, string $kind, array &$out): void {
		$spec = self::CLEARED[$table];
		$model = $spec['model'];
		$pkey = $model::$pkey_column;
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT $pkey FROM $table WHERE {$spec['kind']} = ? AND $pkey > ? ORDER BY $pkey LIMIT " . self::BATCH);
		$last = 0;
		do {
			$q->execute(array($kind, $last));
			$ids = $q->fetchAll(PDO::FETCH_COLUMN);
			foreach ($ids as $id) {
				$last = (int)$id;
				try {
					$row = new $model($last, TRUE);
					if (!$row->key) {
						continue;   // gone with another row
					}
					if ($row instanceof EntityAttachment) {
						$row->removeWithFile();
					} else {
						$row->permanent_delete();
					}
					$out['removed'][$table]++;
				} catch (Throwable $e) {
					$out['failed'][$table] = "row $last: " . $e->getMessage();
				}
			}
		} while (count($ids) === self::BATCH);
	}
}
