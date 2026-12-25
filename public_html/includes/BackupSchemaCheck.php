<?php
/**
 * What this database holds that a backup cannot bring back.
 *
 * A restore puts back data: tables and their rows, sequences, indexes and
 * constraints. It refuses a backup that holds anything else (a function, a
 * trigger, a view, an extension, a type; _dump_check.php reads for it), so a
 * file somebody wrote cannot carry code into the server. A site that has made
 * such an object therefore has backups no restore takes, and should hear of it
 * the day it is made: a plugin's install and activation refuse it, and every
 * database update names what is there.
 *
 * The rule for plugin authors is in docs/plugin_developer_guide.md (What a
 * plugin may make in the database).
 *
 * @version 1.0
 */
class BackupSchemaCheck {

	/**
	 * Every such object, as PostgreSQL describes it: "view recent", "trigger
	 * guard on table t". What an extension brought is the extension's, and
	 * temporary objects are in no backup. PostgreSQL's own objects are numbered
	 * below 16384.
	 *
	 * @return string[] sorted; empty when a backup brings everything back
	 */
	public static function refused(?PDO $db = null): array {
		$in_schema = "IN (SELECT oid FROM pg_catalog.pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema')";
		$on_table = "IN (SELECT oid FROM pg_catalog.pg_class WHERE relnamespace $in_schema)";
		$kinds = array(
			'pg_namespace'            => "nspname !~ '^pg_' AND nspname <> 'public'",
			'pg_extension'            => "extname <> 'plpgsql'",
			'pg_proc'                 => "pronamespace $in_schema",
			'pg_class'                => "relnamespace $in_schema AND relkind IN ('v', 'm', 'f', 'c', 'p')",
			'pg_type'                 => "typnamespace $in_schema AND typtype IN ('d', 'e', 'r')",
			'pg_trigger'              => "NOT tgisinternal AND tgrelid $on_table",
			'pg_rewrite'              => "rulename <> '_RETURN' AND ev_class $on_table",
			'pg_policy'               => "polrelid $on_table",
			'pg_statistic_ext'        => "stxnamespace $in_schema",
			'pg_operator'             => "oprnamespace $in_schema",
			'pg_opclass'              => "opcnamespace $in_schema",
			'pg_opfamily'             => "opfnamespace $in_schema",
			'pg_collation'            => "collnamespace $in_schema",
			'pg_conversion'           => "connamespace $in_schema",
			'pg_ts_config'            => "cfgnamespace $in_schema",
			'pg_ts_dict'              => "dictnamespace $in_schema",
			'pg_cast'                 => 'TRUE',
			'pg_language'             => 'TRUE',
			'pg_default_acl'          => 'TRUE',
			'pg_event_trigger'        => 'TRUE',
			'pg_publication'          => 'TRUE',
			'pg_foreign_data_wrapper' => 'TRUE',
			'pg_foreign_server'       => 'TRUE',
		);
		$asks = array();
		foreach ($kinds as $catalog => $which) {
			$asks[] = "SELECT pg_catalog.pg_describe_object('pg_catalog.$catalog'::pg_catalog.regclass, o.oid, 0) FROM pg_catalog.$catalog o
				WHERE o.oid >= 16384 AND $which AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_depend d
					WHERE d.classid = 'pg_catalog.$catalog'::pg_catalog.regclass AND d.objid = o.oid AND d.deptype = 'e')";
		}
		$asks[] = "SELECT 'row security on ' || pg_catalog.pg_describe_object('pg_catalog.pg_class'::pg_catalog.regclass, oid, 0)
			FROM pg_catalog.pg_class WHERE relrowsecurity AND relnamespace $in_schema";
		$asks[] = "SELECT 'large objects' WHERE EXISTS (SELECT 1 FROM pg_catalog.pg_largeobject_metadata)";
		$db = $db ?? DbConnector::get_instance()->get_db_link();
		$found = $db->query(implode(' UNION ', $asks))->fetchAll(PDO::FETCH_COLUMN);
		sort($found);
		return $found;
	}

	/** Refuse what $made just made, when a backup could not bring it back. $before is refused() from before it ran. */
	public static function demandNothingNew(string $made, array $before): void {
		$new = array_diff(self::refused(), $before);
		if ($new) {
			throw new Exception($made . ' makes what a backup cannot bring back, so every backup of this site would be refused: '
				. self::listed($new) . '. A plugin may make tables, sequences, indexes and constraints.');
		}
	}

	/** One line for whoever runs a database update, or '' when there is nothing to say. */
	public static function warning(): string {
		$found = self::refused();
		return $found ? 'this database holds what a backup cannot bring back, and a restore refuses its backups until it is gone: '
			. self::listed($found) : '';
	}

	private static function listed(array $objects): string {
		return implode(', ', array_slice($objects, 0, 10)) . (count($objects) > 10 ? ' and ' . (count($objects) - 10) . ' more' : '');
	}
}
