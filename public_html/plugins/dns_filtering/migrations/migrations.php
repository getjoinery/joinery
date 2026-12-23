<?php
/**
 * ScrollDaddy Plugin Migrations
 *
 * Tables are created automatically from data class field specifications.
 * Default settings are managed declaratively via plugin.json settings.
 *
 * Historical migrations 001, 002, 003 that seeded settings have been removed;
 * installations that already ran them have the tracking rows in
 * plm_plugin_migrations, which is harmless (prevents re-run of anything that
 * was previously there).
 */

return [
	[
		// A custom rule's hostname is the bare host in lower case, which is what
		// the resolver compares. A rule stored as it was pasted (a scheme, a path,
		// a port, capitals, a trailing dot) never matched a lookup. Each is put
		// right, unless its block already has a rule for that host: that one is in
		// effect and stays, and the one that never matched goes. Of several that
		// come to one host, the newest is kept. What holds no usable hostname is
		// left as it is. Idempotent.
		'id' => 'sbr_001_clean_hostnames',
		'version' => '0.9.2',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			if (!$dblink->query("SELECT to_regclass('sbr_scheduled_block_rules') IS NOT NULL")->fetchColumn()) {
				return true;   // no table yet: nothing to put right
			}
			$rows = $dblink->query('SELECT sbr_scheduled_block_rule_id AS id, sbr_sdb_scheduled_block_id AS block, sbr_hostname AS hostname
				FROM sbr_scheduled_block_rules ORDER BY sbr_scheduled_block_rule_id DESC')->fetchAll(PDO::FETCH_ASSOC);
			$held = array();   // block => hostnames it has a rule for
			foreach ($rows as $row) {
				$held[(int)$row['block']][(string)$row['hostname']] = true;
			}
			$update = $dblink->prepare('UPDATE sbr_scheduled_block_rules SET sbr_hostname = ? WHERE sbr_scheduled_block_rule_id = ?');
			$delete = $dblink->prepare('DELETE FROM sbr_scheduled_block_rules WHERE sbr_scheduled_block_rule_id = ?');
			foreach ($rows as $row) {
				$clean = SdScheduledBlockRule::clean_hostname($row['hostname']);
				if ($clean === '' || $clean === $row['hostname']) {
					continue;
				}
				if (isset($held[(int)$row['block']][$clean])) {
					$delete->execute(array($row['id']));
				} else {
					$update->execute(array($clean, $row['id']));
					$held[(int)$row['block']][$clean] = true;
				}
			}
			return true;
		},
	],
];
