<?php
/** @joinery-test
 * name: stored_root_passwords_emptied
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [plugins/server_manager/migrations/migrations.php, plugins/server_manager/data/customer_cloud_provisions_class.php]
 */
/**
 * sm_045 (specs/remove_emergency_root_access.md 3.6): no row of this
 * management node holds a root password in any form, and no row is in a
 * password state.
 *
 *  - A provision that was held, kept, retiring or retire_failed holds no
 *    password, no state, no vault sealing and no offer afterwards.
 *  - An error the removed code wrote is cleared; any other error stays.
 *  - A done provision that was only listed for its password is off the open
 *    list; one still working stays on it.
 *  - The answer a node last reported is cleared.
 *  - An open incident of either removed source is closed; another source's
 *    is left open.
 *  - A second run changes nothing.
 *
 * The columns it empties are no longer declared, and a plugin's columns are
 * never dropped, so a database from before this release still has them. One
 * made after it does not: there the migration has nothing to empty, and the
 * test says so and checks only that it runs.
 *
 * Everything is written inside a transaction and rolled back.
 *
 * Run: php plugins/server_manager/tests/stored_root_passwords_emptied_test.php
 *
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();
$suffix = getmypid() . '-' . random_int(1000, 9999);

section('The model and the migration');

foreach (array('cvp_root_pass_sealed', 'cvp_install_password', 'cvp_root_pass_vault_sealed', 'cvp_content_sealed', 'cvp_sealed_key',
		'cvp_sealed_owner_user_id', 'cvp_key_generation', 'cvp_root_access_offered') as $column) {
	check(!isset(CustomerCloudProvision::$field_specifications[$column]), 'the provision declares no ' . $column);
}
check(!isset(ManagedNode::$field_specifications['mgn_agent_root_access']), 'the node declares no mgn_agent_root_access');
check(!defined('CustomerCloudProvision::PASSWORD_HELD_STATES') && empty(CustomerCloudProvision::$sealed_fields),
	'no password state list, and nothing on a provision is sealed to a vault');

$migration = null;
foreach (require(PathHelper::getIncludePath('plugins/server_manager/migrations/migrations.php')) as $mg) {
	if ($mg['id'] === 'sm_045_empty_stored_root_passwords') { $migration = $mg; }
}
check($migration !== null, 'the migration is declared');
if ($migration === null) {
	harness_finish();
}

$has_column = function (string $table, string $column) use ($db) {
	$q = $db->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
	$q->execute(array($table, $column));
	return (bool)$q->fetchColumn();
};
$old_columns = $has_column('cvp_customer_cloud_provisions', 'cvp_install_password')
	&& $has_column('cvp_customer_cloud_provisions', 'cvp_root_pass_sealed')
	&& $has_column('cvp_customer_cloud_provisions', 'cvp_root_pass_vault_sealed')
	&& $has_column('cvp_customer_cloud_provisions', 'cvp_sealed_owner_user_id')
	&& $has_column('cvp_customer_cloud_provisions', 'cvp_root_access_offered')
	&& $has_column('mgn_managed_nodes', 'mgn_agent_root_access');

$buyer = make_user('RootPassEmptied');

/** A provision row written past the model, with the columns the model no longer declares. */
$insert = function (string $label, array $values) use ($db, $buyer, $suffix) {
	$values += array('cvp_usr_user_id' => (int)$buyer->key, 'cvp_domain' => 'rpe-' . $label . '-' . $suffix . '.example.com',
		'cvp_slug' => 'rpe-' . $label . '-' . $suffix, 'cvp_origin' => 'admin');
	$columns = array_keys($values);
	$q = $db->prepare('INSERT INTO cvp_customer_cloud_provisions (' . implode(', ', $columns) . ') VALUES ('
		. implode(', ', array_fill(0, count($columns), '?')) . ') RETURNING cvp_customer_cloud_provision_id');
	$q->execute(array_map(function ($v) { return is_bool($v) ? ($v ? 't' : 'f') : $v; }, array_values($values)));
	return (int)$q->fetchColumn();
};
$row = function (int $id) use ($db) {
	$q = $db->prepare('SELECT * FROM cvp_customer_cloud_provisions WHERE cvp_customer_cloud_provision_id = ?');
	$q->execute(array($id));
	return (array)$q->fetch(PDO::FETCH_ASSOC);
};
$open_ids = function () {
	$ids = array();
	foreach (new MultiCustomerCloudProvision(array('open' => true, 'deleted' => false)) as $p) { $ids[] = (int)$p->key; }
	return $ids;
};

$db->beginTransaction();
try {
	if (!$old_columns) {
		section('A database made after the columns were removed');
		harness_skip('the emptied columns', 'this database never had them: nothing to empty');
		check($migration['up'](DbConnector::get_instance()) !== 'defer', 'the migration runs with nothing to do');
	} else {
		section('Every password state ends with no password and no state');

		$ids = array();
		$ids['held'] = $insert('held', array('cvp_status' => 'done', 'cvp_install_password' => 'held', 'cvp_root_pass_sealed' => 'enc-fixture-held'));
		$ids['kept'] = $insert('kept', array('cvp_status' => 'done', 'cvp_install_password' => 'kept', 'cvp_root_pass_vault_sealed' => 'vault-fixture',
			'cvp_content_sealed' => true, 'cvp_sealed_key' => 'key-fixture', 'cvp_sealed_owner_user_id' => (int)$buyer->key,
			'cvp_key_generation' => 3, 'cvp_root_access_offered' => true,
			'cvp_error' => 'Not kept for the beta: the holder has no vault.'));
		$ids['retiring'] = $insert('retiring', array('cvp_status' => 'done', 'cvp_install_password' => 'retiring', 'cvp_root_pass_sealed' => 'enc-fixture-retiring'));
		$ids['retire_failed'] = $insert('failed', array('cvp_status' => 'done', 'cvp_install_password' => 'retire_failed',
			'cvp_root_pass_sealed' => 'enc-fixture-failed',
			'cvp_error' => 'Root password NOT retired — kept so the machine stays reachable. Its agent could not be asked.'));
		// The same error as an earlier release worded it.
		$ids['retired'] = $insert('retired', array('cvp_status' => 'done', 'cvp_install_password' => 'retired',
			'cvp_error' => 'Install password NOT retired — kept so the machine stays reachable. The provision\'s node no longer exists.'));
		$ids['other_error'] = $insert('other', array('cvp_status' => 'failed', 'cvp_install_password' => 'held', 'cvp_root_pass_sealed' => 'enc-fixture-other',
			'cvp_error' => 'The first boot stopped: no release to install.'));
		$ids['working'] = $insert('working', array('cvp_status' => 'installing', 'cvp_install_password' => 'held', 'cvp_root_pass_sealed' => 'enc-fixture-working'));

		$node = new ManagedNode(NULL);
		$node->set('mgn_name', harness_fixture_name('RPE ' . $suffix));
		$node->set('mgn_slug', 'rpe-' . $suffix);
		$node->set('mgn_host', '198.51.100.83');
		$node->set('mgn_uptime_enabled', false);
		$node->prepare();
		$node->save();
		$db->prepare("UPDATE mgn_managed_nodes SET mgn_agent_root_access = 'off' WHERE mgn_managed_node_id = ?")->execute(array((int)$node->key));

		$incident = function (string $source) use ($db, $node) {
			$q = $db->prepare("INSERT INTO inc_incident_records (inc_source, inc_node_case_id, inc_mgn_managed_node_id, inc_status)
				VALUES (?, ?, ?, 'open') RETURNING inc_incident_record_id");
			$q->execute(array($source, random_int(900000, 999999), (int)$node->key));
			return (int)$q->fetchColumn();
		};
		$inc_attention = $incident('plane:break_glass_attention');
		$inc_no_holder = $incident('plane:break_glass_no_holder');
		$inc_other = $incident('plane:harness_other_source');

		check($migration['up'](DbConnector::get_instance()) !== 'defer', 'the migration runs');

		foreach (array('held', 'kept', 'retiring', 'retire_failed', 'retired', 'other_error', 'working') as $was) {
			$r = $row($ids[$was]);
			$clean = $r['cvp_root_pass_sealed'] === null && $r['cvp_install_password'] === null && $r['cvp_root_pass_vault_sealed'] === null
				&& $r['cvp_sealed_key'] === null && $r['cvp_sealed_owner_user_id'] === null && $r['cvp_content_sealed'] === false
				&& (int)$r['cvp_key_generation'] === 0 && $r['cvp_root_access_offered'] === false;
			check($clean, 'a row that was ' . $was . ' holds no password, no state, no vault sealing and no offer',
				json_encode(array_intersect_key($r, array_flip(array('cvp_root_pass_sealed', 'cvp_install_password', 'cvp_root_pass_vault_sealed',
					'cvp_sealed_key', 'cvp_sealed_owner_user_id', 'cvp_content_sealed', 'cvp_key_generation', 'cvp_root_access_offered')))));
		}
		check($row($ids['retire_failed'])['cvp_error'] === null && $row($ids['kept'])['cvp_error'] === null && $row($ids['retired'])['cvp_error'] === null,
			'the errors the removed code wrote ("Root password NOT retired", its earlier "Install password NOT retired", "Not kept for the beta") are cleared');
		check($row($ids['other_error'])['cvp_error'] === 'The first boot stopped: no release to install.', 'any other error stays as it was');

		$open = $open_ids();
		check(!array_intersect(array($ids['held'], $ids['kept'], $ids['retiring'], $ids['retire_failed'], $ids['retired']), $open),
			'a done provision is off the open list, whatever its password state was');
		check(in_array($ids['working'], $open, true) && in_array($ids['other_error'], $open, true),
			'one still installing, and a failed one, stay on it');
		$failed = new CustomerCloudProvision($ids['other_error'], TRUE);
		check(strpos(implode(' ', $failed->dismiss_blockers()), 'password') === false, 'and no password stands in the way of dismissing the failed one',
			implode('; ', $failed->dismiss_blockers()));

		$q = $db->prepare('SELECT mgn_agent_root_access FROM mgn_managed_nodes WHERE mgn_managed_node_id = ?');
		$q->execute(array((int)$node->key));
		check($q->fetchColumn() === null, 'the answer the node last reported is cleared');

		$status = function (int $id) use ($db) {
			$q = $db->prepare('SELECT inc_status, inc_closed_time FROM inc_incident_records WHERE inc_incident_record_id = ?');
			$q->execute(array($id));
			return (array)$q->fetch(PDO::FETCH_ASSOC);
		};
		check($status($inc_attention)['inc_status'] === 'closed' && $status($inc_attention)['inc_closed_time'] !== null
			&& $status($inc_no_holder)['inc_status'] === 'closed', 'an open incident of either removed source is closed, with its time');
		check($status($inc_other)['inc_status'] === 'open', 'another source\'s incident is left open');

		$q = $db->query("SELECT count(*) FROM cvp_customer_cloud_provisions WHERE cvp_root_pass_sealed IS NOT NULL OR cvp_root_pass_vault_sealed IS NOT NULL
			OR cvp_install_password IS NOT NULL OR cvp_sealed_key IS NOT NULL");
		check((int)$q->fetchColumn() === 0, 'no row of the table holds a root password in any form, or a password state');
	}

	// What this transaction itself has written, table by table.
	$written = function () use ($db) {
		return (string)$db->query("SELECT coalesce(string_agg(relname || ' ' || n_tup_ins || '+' || n_tup_upd || '-' || n_tup_del, ', ' ORDER BY relname), '')
			FROM pg_stat_xact_user_tables WHERE n_tup_ins + n_tup_upd + n_tup_del > 0")->fetchColumn();
	};
	$before = $written();
	$migration['up'](DbConnector::get_instance());
	$after = $written();
	check($after === $before, 'a second run changes nothing', $after === $before ? '' : "written before: $before | after: $after");
} finally {
	$db->rollBack();
}

harness_finish();
