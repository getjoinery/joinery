<?php
/**
 * Numbers 2 and 3 are the platform's own: what nobody in particular did is
 * User::USER_SYSTEM's, and what a deleted member leaves behind goes to
 * User::USER_DELETED. A site installed before those two rows were seeded gave
 * the numbers to its first members, so a later member's deletion would hand
 * that member's rows to a real person.
 *
 * Such a member gets a new number, with everything that names them, and the
 * reserved row takes the old one. Only where it is certain whose rows are
 * whose, else the account is left as it is and said:
 *
 *   - they have never signed in, so no key of theirs is sealed to the number
 *     (reserved_accounts_blocked());
 *   - for number 2, no file is stored under it. The platform's files are (an
 *     attachment to a shared mailbox), and a member's can be without a sign-in:
 *     an attachment to a mailbox of their own, a file sent in the session a
 *     checkout opened. The event logs under it are the platform's and stay;
 *   - for number 3, no member was ever deleted: every number given out is
 *     still there, so all that is under it is this member's and goes with them.
 *
 * Idempotent: a number the reserved row already holds is skipped, and one no
 * row holds is given its reserved row.
 */
function reserved_accounts_in_place() {
	require_once(PathHelper::getIncludePath('migrations/seeded_accounts_usernames.php'));
	$db = DbConnector::get_instance()->get_db_link();
	foreach (array(array(User::USER_SYSTEM, 'system', 'System'), array(User::USER_DELETED, 'deleted-user', 'Deleted')) as list($id, $username, $first)) {
		$q = $db->prepare('SELECT * FROM usr_users WHERE usr_user_id = ?');
		$q->execute(array($id));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if ($row && (strcasecmp((string)$row['usr_username'], $username) === 0 || seeded_accounts_is_placeholder($row, $first, $username))) {
			continue;
		}
		$q = $db->prepare('SELECT usr_user_id FROM usr_users WHERE LOWER(usr_username) = ? AND usr_user_id <> ? AND usr_delete_time IS NULL');
		$q->execute(array($username, $id));
		$why = $q->fetchColumn() ? "the username $username is another account's" : ($row ? reserved_accounts_blocked($db, $row, $id === User::USER_DELETED) : '');
		if ($why !== '') {
			echo "  user $id is a person's account and keeps the number: $why\n";
			continue;
		}
		$own = !$db->inTransaction();
		if ($own) {
			$db->beginTransaction();
		}
		try {
			$new = $row ? reserved_accounts_move($db, $id) : null;
			reserved_accounts_seed($db, $id, $first, $username, (int)($row['usr_session_generation'] ?? 0) + 1);
			if ($own) { $db->commit(); }
		} catch (Throwable $e) {
			if ($own) { $db->rollBack(); }
			throw $e;
		}
		echo $new ? "  user $id, a member, is now user $new; $id is the $username account\n" : "  user $id is now the $username account\n";
	}
	return true;
}

/** Why this member's rows cannot be told from the platform's, or ''. */
function reserved_accounts_blocked(PDO $db, array $row, bool $holds_the_deleted): string {
	$asks = array(
		'they have signed in' => 'SELECT 1 FROM log_logins WHERE log_usr_user_id = ? LIMIT 1',
		'they have a passkey' => 'SELECT 1 FROM pkc_passkey_credentials WHERE pkc_usr_user_id = ? LIMIT 1',
		'they have encrypted content' => 'SELECT 1 FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ? LIMIT 1',
	);
	if ((string)$row['usr_lastlogin_time'] !== '') {
		return 'they have signed in';
	}
	foreach ($asks as $why => $sql) {
		$q = $db->prepare($sql);
		$q->execute(array((int)$row['usr_user_id']));
		if ($q->fetchColumn()) {
			return $why;
		}
	}
	if (!$holds_the_deleted && $db->query('SELECT EXISTS (SELECT 1 FROM fil_files WHERE fil_usr_user_id = ' . (int)$row['usr_user_id'] . ')')->fetchColumn()) {
		return 'files are stored under the number, and the platform\'s cannot be told from theirs';
	}
	if ($holds_the_deleted && $db->query('SELECT EXISTS (SELECT 1 FROM generate_series(1, (SELECT last_value FROM usr_users_usr_user_id_seq)) AS given(id)
		WHERE NOT EXISTS (SELECT 1 FROM usr_users WHERE usr_user_id = given.id))')->fetchColumn()) {
		return 'members have been deleted here, and what they left cannot be told from this member\'s own';
	}
	return '';
}

/** Give the member at $id the next number, and point at it whatever named them. Returns it. */
function reserved_accounts_move(PDO $db, int $id): int {
	$new = (int)$db->query("SELECT nextval('usr_users_usr_user_id_seq')")->fetchColumn();
	$db->exec("CREATE TEMP TABLE reserved_accounts_moved ON COMMIT DROP AS SELECT * FROM usr_users WHERE usr_user_id = $id");
	$db->exec("UPDATE reserved_accounts_moved SET usr_user_id = $new");
	// The address and the username are free for the copy to take.
	$db->exec("UPDATE usr_users SET usr_email = NULL, usr_username = NULL WHERE usr_user_id = $id");
	$db->exec('INSERT INTO usr_users SELECT * FROM reserved_accounts_moved');
	$db->exec('DROP TABLE reserved_accounts_moved');

	// What nobody in particular did stays with the system user.
	$stays = $id === User::USER_SYSTEM ? array('usr_users', 'evl_event_logs') : array('usr_users');
	$columns = $db->query("SELECT c.table_name, c.column_name FROM information_schema.columns c
		JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
		LEFT JOIN del_deletion_rules d ON d.del_source_table = 'usr_users' AND d.del_target_table = c.table_name AND d.del_target_column = c.column_name
		WHERE c.table_schema = 'public' AND c.data_type IN ('integer', 'bigint')
		  AND (d.del_target_column IS NOT NULL OR c.column_name ~ '_user_id(_|$)|_(created|read)_by$')
		GROUP BY 1, 2 ORDER BY 1, 2")->fetchAll(PDO::FETCH_NUM);
	foreach ($columns as list($table, $column)) {
		if (!in_array($table, $stays, true)) {
			$db->exec("UPDATE \"$table\" SET \"$column\" = $new WHERE \"$column\" = $id");
		}
	}
	// Rows that name a member by kind and number.
	$db->exec("UPDATE grm_group_members SET grm_foreign_key_id = $new WHERE grm_foreign_key_id = $id
		AND grm_grp_group_id IN (SELECT grp_group_id FROM grp_groups WHERE grp_category = 'user')");
	foreach (array('eph_entity_photos' => 'eph_entity', 'sch_schedules' => 'sch_subject', 'cal_entries' => 'cal_subject',
		'equ_queued_emails' => 'equ_entity', 'vse_visitor_events' => 'vse_ref') as $table => $p) {
		$db->exec("UPDATE $table SET {$p}_id = $new WHERE {$p}_type IN ('user', 'usr_users') AND {$p}_id = $id");
	}
	return $new;
}

/**
 * The reserved row at $id, as an install seeds it (utils/create_install_sql.php):
 * every column its default but these. $generation ends any session that was
 * signed in under the number.
 */
function reserved_accounts_seed(PDO $db, int $id, string $first, string $username, int $generation): void {
	$set = array('usr_first_name' => $first, 'usr_last_name' => 'User', 'usr_username' => $username, 'usr_permission' => 0,
		'usr_is_activated' => 'false', 'usr_email_is_verified' => 'false', 'usr_password' => '', 'usr_force_password_change' => 'false',
		'usr_timezone' => 'America/New_York', 'usr_session_generation' => $generation);
	$db->exec("INSERT INTO usr_users (usr_user_id) VALUES ($id) ON CONFLICT (usr_user_id) DO NOTHING");
	$db->exec("SELECT setval('usr_users_usr_user_id_seq', $id) FROM usr_users_usr_user_id_seq WHERE last_value < $id");
	$parts = $values = array();
	foreach ($db->query("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'usr_users'")->fetchAll(PDO::FETCH_COLUMN) as $column) {
		if ($column !== 'usr_user_id') {
			$parts[] = "\"$column\" = " . (array_key_exists($column, $set) ? '?' : 'DEFAULT');
			if (array_key_exists($column, $set)) { $values[] = $set[$column]; }
		}
	}
	$db->prepare('UPDATE usr_users SET ' . implode(', ', $parts) . " WHERE usr_user_id = $id")->execute($values);
}
?>
