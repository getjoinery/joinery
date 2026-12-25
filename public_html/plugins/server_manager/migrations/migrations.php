<?php
/**
 * Server Manager plugin migrations.
 *
 * Admin menus are now managed declaratively via plugin.json adminMenu.
 * Menu migrations (sm_002 through sm_005) have been removed -- they are
 * already marked as applied in existing installations and are no longer needed.
 *
 * @version 1.15 - sm_048 adds the email that reminds a buyer to make the backup recovery key
 * @version 1.14 - sm_029 marks the provisioning service account as a machine account
 * @version 1.13 - sm_028 moves a send allowance still at the old 1,000 default to 2,000
 * @version 1.12 - sm_027 raises a provisioning service account sm_026 cannot find (no id setting) to 8
 * @version 1.11 - sm_020 drops sm_001's full unique index on mgn_slug: the column's partial index (unique among
 *                live nodes) is the rule, and the full one refused a new node the name of a removed one (B52)
 * @version 1.10 - sm_017 moves the fleet verify interval, and node policies, still at 30 days to the weekly default
 * @version 1.9 - sm_016 marks the boxes a test-account plane made since the token swap as test boxes
 * @version 1.8 - sm_013 moves incidents marked Looking to New (Looking is no longer a triage)
 * @version 1.7 - sm_011 drops the fleet-wide backup cap setting; sm_012 cancels the unfinished jobs of nodes
 *                removed before ManagedNode 1.36
 * @version 1.6 - sm_010 ends the retired Clone's rows (site_copy.md WP9): from_backup provisions, and the
 *                cvp_clone_key_sealed and cvp_backup_source columns
 * @version 1.5 - sm_009 seeds the editable emails of a server handover to the customer's own Linode account
 *                and of the Services rows it leaves behind
 * @version 1.4 - sm_008 removes the provisioning records and hosted trials of nodes removed before
 *                ManagedNode 1.27
 * @version 1.3 - sm_007 drops the customer-cloud SSH key setting (keyless provisioning)
 */
return [
	[
		'id' => 'sm_001_unique_indexes',
		'version' => '1.0.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			// Unique index on node slug
			$dblink->exec("CREATE UNIQUE INDEX IF NOT EXISTS mgn_slug_unique ON mgn_managed_nodes (mgn_slug)");

			// Unique index on agent name (required for ON CONFLICT in heartbeat upsert)
			$dblink->exec("CREATE UNIQUE INDEX IF NOT EXISTS ahb_agent_name_unique ON ahb_agent_heartbeats (ahb_agent_name)");
		},
	],

	[
		'id' => 'sm_002_managed_hosts_backfill',
		'version' => '1.2.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			// Group existing nodes by SSH tuple; create one host per unique combination.
			// Backfilled hosts default to mgh_provisioning_enabled=false so admins
			// explicitly opt each host in for automated provisioning.
			$q = $dblink->query("
				SELECT
					mgn_host,
					COALESCE(mgn_ssh_user, 'root') AS mgn_ssh_user,
					COALESCE(mgn_ssh_key_path, '')  AS mgn_ssh_key_path,
					COALESCE(mgn_ssh_port, 22)       AS mgn_ssh_port
				FROM mgn_managed_nodes
				WHERE mgn_delete_time IS NULL
				  AND mgn_mgh_managed_host_id IS NULL
				GROUP BY
					mgn_host,
					COALESCE(mgn_ssh_user, 'root'),
					COALESCE(mgn_ssh_key_path, ''),
					COALESCE(mgn_ssh_port, 22)
			");

			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) {
				// Build a slug from the host address
				$base_slug = 'host-' . preg_replace('/[^a-z0-9]/', '-', strtolower($t['mgn_host']));
				$slug = $base_slug;
				$i = 1;
				while (true) {
					$exists = $dblink->prepare("SELECT COUNT(*) FROM mgh_managed_hosts WHERE mgh_slug = ?");
					$exists->execute([$slug]);
					if ($exists->fetchColumn() == 0) break;
					$slug = $base_slug . '-' . $i++;
				}

				$ins = $dblink->prepare("
					INSERT INTO mgh_managed_hosts
						(mgh_slug, mgh_name, mgh_host, mgh_ssh_user, mgh_ssh_key_path,
						 mgh_ssh_port, mgh_max_sites, mgh_provisioning_enabled, mgh_create_time)
					VALUES (?, ?, ?, ?, ?, ?, NULL, false, now())
					RETURNING mgh_managed_host_id
				");
				$ins->execute([
					$slug,
					$t['mgn_host'],
					$t['mgn_host'],
					$t['mgn_ssh_user'],
					$t['mgn_ssh_key_path'] !== '' ? $t['mgn_ssh_key_path'] : null,
					(int)$t['mgn_ssh_port'],
				]);
				$host_id = $ins->fetchColumn();

				// Assign all matching nodes to this host
				$upd = $dblink->prepare("
					UPDATE mgn_managed_nodes
					SET mgn_mgh_managed_host_id = ?
					WHERE mgn_host = ?
					  AND COALESCE(mgn_ssh_user, 'root') = ?
					  AND COALESCE(mgn_ssh_key_path, '')  = ?
					  AND COALESCE(mgn_ssh_port, 22)       = ?
					  AND mgn_mgh_managed_host_id IS NULL
				");
				$upd->execute([
					$host_id,
					$t['mgn_host'],
					$t['mgn_ssh_user'],
					$t['mgn_ssh_key_path'],
					(int)$t['mgn_ssh_port'],
				]);
			}

			// Index for provisioning poll dedup
			$dblink->exec("CREATE INDEX IF NOT EXISTS mjb_external_order_item_id_idx ON mjb_management_jobs (mjb_external_order_item_id)");
		},
	],

	[
		// The placement FK (mgn_mgh_managed_host_id) is the only sibling identity —
		// port allocation and host-scope routing read nothing else. sm_002
		// filtered to LIVE rows, so soft-deleted rows kept a NULL FK and their
		// port reservations were invisible to an FK-keyed allocator. Assign
		// every remaining NULL-FK row, deleted included, to the oldest live
		// host row for its address. Rows whose address matches no host row are
		// left alone: they are machines with no placement record, and minting
		// one is a decision made where a node is created, not in a sweep.
		'id' => 'sm_006_host_fk_covers_deleted_rows',
		'version' => '1.3.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("
				UPDATE mgn_managed_nodes n
				SET mgn_mgh_managed_host_id = (
					SELECT h.mgh_managed_host_id FROM mgh_managed_hosts h
					WHERE h.mgh_host = n.mgn_host AND h.mgh_delete_time IS NULL
					ORDER BY h.mgh_managed_host_id ASC LIMIT 1
				)
				WHERE n.mgn_mgh_managed_host_id IS NULL
				  AND EXISTS (
					SELECT 1 FROM mgh_managed_hosts h2
					WHERE h2.mgh_host = n.mgn_host AND h2.mgh_delete_time IS NULL
				  )
			");
		},
	],

	[
		// Keyless provisioning removed the customer-cloud SSH key setting: a
		// machine we create receives no key of ours. The declaration is gone
		// from plugin.json, but the seeded stg_settings row persists (seeding
		// never deletes), so it reads as an undeclared orphan. Remove it.
		'id' => 'sm_007_drop_customer_cloud_ssh_key_setting',
		'version' => '1.4.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$stmt = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$stmt->execute(['server_manager_customer_cloud_ssh_key_path']);
		},
	],

	[
		// Removing a node releases its site's records (ManagedNode 1.27): its
		// provisioning record and hosted trial go with it. A node removed
		// before that left both live, and the provisioning task kept working
		// on them for a site nobody tracks. Remove them the same way. Such a
		// site's domain is parked by the domain stage on its next run.
		'id' => 'sm_008_release_removed_nodes_provisions',
		'version' => '1.26.6',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$tables = $dblink->query("SELECT to_regclass('cvp_customer_cloud_provisions') IS NOT NULL
				AND to_regclass('htr_hosted_trials') IS NOT NULL
				AND to_regclass('mgn_managed_nodes') IS NOT NULL")->fetchColumn();
			if (!$tables) {
				return;   // a fresh install: no provision has ever outlived its node here
			}
			$dblink->exec("
				UPDATE htr_hosted_trials t SET htr_delete_time = now()
				FROM cvp_customer_cloud_provisions p
				JOIN mgn_managed_nodes n ON n.mgn_managed_node_id = p.cvp_mgn_managed_node_id
				WHERE t.htr_cvp_customer_cloud_provision_id = p.cvp_customer_cloud_provision_id
				  AND t.htr_delete_time IS NULL AND p.cvp_delete_time IS NULL
				  AND n.mgn_delete_time IS NOT NULL
			");
			$dblink->exec("
				UPDATE cvp_customer_cloud_provisions p SET cvp_delete_time = now()
				FROM mgn_managed_nodes n
				WHERE n.mgn_managed_node_id = p.cvp_mgn_managed_node_id
				  AND p.cvp_delete_time IS NULL AND n.mgn_delete_time IS NOT NULL
			");
		},
	],
	[
		// The customer emails of handing a Managed site's server to the
		// customer's own Linode account (specs/managed_to_self_hosted_transfer.md
		// §6), and the two the Services rows it leaves behind send. Seeded once
		// and editable on the email templates page: an existing row of the
		// same name is never overwritten. None of them ever carries the
		// transfer code — they link to the signed-in page that shows it.
		'id' => 'sm_009_instance_transfer_email_templates',
		'version' => '1.30.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$templates = array(
				array('instance_transfer_invite', 'Your site can move to your own Linode account',
					'<p>Hi *buyer_name*,</p>
<p>Your site <strong>*domain*</strong> runs on its own server in our Linode account. It can now move into a Linode account of your own: the same server, still running, with the same address. Nothing is copied or rebuilt, and nothing about your domain changes.</p>
<p>From then on Linode bills you for the server{monthly_cost} (*monthly_cost* at list price){end}, and we stop billing you for hosting. Your email and backups keep working through us, already paid for until the date your hosting was paid to.</p>
<p><strong>To get ready:</strong></p>
<ol>
<li>Open a Linode account if you do not have one (<a href="*linode_signup_url*">sign up here</a>) and add a payment card to it.</li>
<li>When it is ready, open <a href="*sites_url*">your sites</a> and press <em>I\'m ready — get my transfer code</em>.</li>
</ol>
<p>The page shows the code and the three steps to accept it in Linode\'s Cloud Manager.</p>'),
				array('instance_transfer_code_ready', 'Your server transfer code is ready',
					'<p>Hi *buyer_name*,</p>
<p>The transfer code for <strong>*domain*</strong> is ready. It works until *code_expiry*.</p>
<p>For your safety the code is not in this email: anyone holding it could take the server. <a href="*sites_url*">Open your sites</a> while signed in to see it, with the steps to accept it in Linode\'s Cloud Manager.</p>'),
				array('instance_transfer_code_expired', 'Your server transfer code expired',
					'<p>Hi *buyer_name*,</p>
<p>The transfer code for <strong>*domain*</strong> ran out before it was accepted. Nothing has changed: your site is still with us, as it was.</p>
<p>Whenever you are ready, <a href="*sites_url*">get a new code</a>.</p>'),
				array('instance_transfer_failed', 'Moving your server: we are looking into it',
					'<p>Hi *buyer_name*,</p>
<p>Linode could not finish moving the server for <strong>*domain*</strong> into your account. Your site is still running, with us, as it was.</p>
<p>We have been told and are looking into it. The most common cause is a server in your Linode account already named <code>*instance_label*</code>; if you have one, renaming it helps. We will email you when a new code is ready.</p>'),
				array('instance_transfer_done', 'Your server is now in your own Linode account',
					'<p>Hi *buyer_name*,</p>
<p>The server for <strong>*domain*</strong> is now in your own Linode account. Linode bills you for it from here{monthly_cost} (*monthly_cost* at list price){end}{linode_backups}, including the Linode Backups that moved with it{end}. We have cancelled your hosting subscription.</p>
{was_shut_down}<p><strong>It moved powered off.</strong> Boot it in Cloud Manager to bring the site back.</p>{end}
<p><strong>What is yours now</strong></p>
<ul>
<li><strong>Root access.</strong> The server takes no password over SSH and holds no key of ours. To get in, reset the root password in Cloud Manager, sign in through the Lish console, and add your own SSH key.</li>
<li><strong>Reverse DNS</strong> for its address is set in your own Cloud Manager now.</li>
<li><strong>Email and backups</strong> carry on through us as a services subscription{paid_until}, paid until *paid_until*{end}. You can see them on <a href="*sites_url*/services">your connected sites</a>.</li>
<li>We still look after the site — updates, backups and alerts — until you tell us to stop, from <a href="*sites_url*">your sites</a>.</li>
</ul>
{dns_records}<p><strong>DNS records we hold for you</strong></p>
<pre>*dns_records*</pre>{end}'),
				array('services_moved_grace', 'Email and backups for your site need paying',
					'<p>Hi *buyer_name*,</p>
<p>The paid-through date for the *services* on <strong>*domain*</strong> has passed. Everything keeps working{grace_ends} until *grace_ends*{end}; after that it stops.</p>
<p>See where it stands on <a href="*manage_url*">your connected sites</a>.</p>'),
				array('services_moved_suspended', 'Email and backups for your site have stopped',
					'<p>Hi *buyer_name*,</p>
<p>The *services* on <strong>*domain*</strong> stopped today: the paid-through date passed and the grace period ran out.</p>
<p>Backups already stored with us are kept *retention_days* days and then deleted. Renew before then and it all carries on in place. See <a href="*manage_url*">your connected sites</a>.</p>'),
			);
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			foreach ($templates as $t) {
				$insert->execute(array($t[0], $t[1], $t[2], $t[0]));
			}
		},
	],
	[
		// Clone is retired (specs/site_copy.md WP9): a site on a new server is
		// a site copy. A from_backup provision still working has no pipeline
		// left to finish it, so it fails, saying so; every from_backup row is
		// then recorded as the install it was nearest to (fresh), since the
		// mode no longer exists for the row to be saved with. The sealed clone
		// key and the backup-source column go: nothing reads them, and a key
		// left at rest is a secret with no purpose.
		'id' => 'sm_010_clone_retired',
		'version' => '1.30.1',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			if (!$dblink->query("SELECT to_regclass('cvp_customer_cloud_provisions') IS NOT NULL")->fetchColumn()) {
				return;   // the table does not exist here: nothing was ever cloned
			}
			$cols = $dblink->query("SELECT column_name FROM information_schema.columns
				WHERE table_name = 'cvp_customer_cloud_provisions'")->fetchAll(PDO::FETCH_COLUMN);
			if (in_array('cvp_install_mode', $cols, true) && in_array('cvp_status', $cols, true)) {
				$fail = $dblink->prepare("UPDATE cvp_customer_cloud_provisions
					SET cvp_status = 'failed', cvp_error = ?
					WHERE cvp_install_mode = 'from_backup'
					  AND cvp_status IN ('pending_connect', 'ready', 'booting', 'installing')");
				$fail->execute(array('Cloning is retired and this clone never finished. Copy the source site from its node\'s Copy tab.'));
				$dblink->exec("UPDATE cvp_customer_cloud_provisions SET cvp_install_mode = 'fresh'
					WHERE cvp_install_mode = 'from_backup'");
			}
			foreach (array('cvp_clone_key_sealed', 'cvp_backup_source') as $col) {
				if (in_array($col, $cols, true)) {
					$dblink->exec("ALTER TABLE cvp_customer_cloud_provisions DROP COLUMN {$col}");
				}
			}
		},
	],

	[
		// One machine takes one backup at a time (FleetBackupPolicy 1.7): the
		// fleet-wide cap is gone from plugin.json, and its seeded row would
		// read as an undeclared orphan. Remove it.
		'id' => 'sm_011_drop_fleet_backup_max_concurrent_setting',
		'version' => '1.30.6',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$stmt = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$stmt->execute(['server_manager_fleet_backup_max_concurrent']);
		},
	],

	[
		// Removing a node cancels its unfinished jobs (ManagedNode 1.36). A
		// node removed before that left them open for good: its agent is
		// refused once the node is gone, so a pending job was never claimed
		// and a running one never reported. Every job is addressed to a node
		// and only that node's agent runs it, so the ones taken are the open
		// jobs whose node is missing, removed, or no longer named (the
		// deletion rule nulls it).
		'id' => 'sm_012_withdraw_jobs_of_removed_nodes',
		'version' => '1.30.6',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$tables = $dblink->query("SELECT to_regclass('mjb_management_jobs') IS NOT NULL
				AND to_regclass('mgn_managed_nodes') IS NOT NULL")->fetchColumn();
			if (!$tables) {
				return;   // a fresh install: no job has ever outlived its node here
			}
			$dblink->exec("
				UPDATE mjb_management_jobs j
				SET mjb_status = 'cancelled',
				    mjb_error_message = 'The node was removed from the dashboard before this job finished.',
				    mjb_completed_time = now(),
				    mjb_update_time = now()
				WHERE j.mjb_status IN ('queued', 'pending', 'running')
				  AND j.mjb_delete_time IS NULL
				  AND NOT EXISTS (SELECT 1 FROM mgn_managed_nodes n
				                  WHERE n.mgn_managed_node_id = j.mjb_mgn_managed_node_id
				                    AND n.mgn_delete_time IS NULL)
			");
		},
	],
	[
		// Looking read the same as New (both need a person) and is no longer
		// offered, so an incident marked Looking becomes New. The triage
		// event that set it stays on its timeline.
		'id' => 'sm_013_looking_incidents_to_new',
		'version' => '1.30.8',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$ready = $dblink->query("SELECT to_regclass('inc_incident_records') IS NOT NULL
				AND EXISTS (SELECT 1 FROM information_schema.columns
				            WHERE table_name = 'inc_incident_records' AND column_name = 'inc_triage')")->fetchColumn();
			if (!$ready) {
				return;   // no incident table, or one from before triage: nothing is marked Looking
			}
			$dblink->exec("UPDATE inc_incident_records SET inc_triage = 'new' WHERE inc_triage = 'looking'");
		},
	],
	[
		// Every choice of backup target is explicit (specs/storage_targets.md
		// R6). Two paths fell back to "the one enabled target": a node that
		// named none, and backup storage for customers with its setting blank.
		// Where new backups go takes over the customers' setting, and each node
		// the fallback was serving is given that target by name, so nothing
		// changes where any backup goes today.
		'id' => 'sm_014_backup_targets_named_not_inferred',
		'version' => '1.30.31',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$ready = $dblink->query("SELECT to_regclass('bkt_backup_targets') IS NOT NULL
				AND to_regclass('mgn_managed_nodes') IS NOT NULL")->fetchColumn();
			if (!$ready) {
				return;   // a fresh install: nothing was ever inferred
			}
			$enabled = $dblink->query("SELECT bkt_backup_target_id FROM bkt_backup_targets
				WHERE bkt_enabled AND bkt_delete_time IS NULL")->fetchAll(PDO::FETCH_COLUMN);
			$sole = count($enabled) === 1 ? (int)$enabled[0] : 0;

			$old = $dblink->query("SELECT stg_value FROM stg_settings
				WHERE stg_name = 'server_manager_services_shelf_target_id' LIMIT 1")->fetchColumn();
			$chosen = ((int)$old > 0 && in_array((string)(int)$old, array_map('strval', $enabled), true)) ? (int)$old : $sole;

			$current = $dblink->query("SELECT stg_value FROM stg_settings
				WHERE stg_name = 'server_manager_backup_target_id' LIMIT 1")->fetchColumn();
			if ($chosen > 0 && (int)$current === 0) {
				if ($current === false) {
					$q = $dblink->prepare("INSERT INTO stg_settings (stg_name, stg_value, stg_create_time, stg_update_time, stg_group_name)
						VALUES ('server_manager_backup_target_id', ?, now(), now(), 'services')");
				} else {
					$q = $dblink->prepare("UPDATE stg_settings SET stg_value = ?, stg_update_time = now()
						WHERE stg_name = 'server_manager_backup_target_id'");
				}
				$q->execute(array((string)$chosen));
			}
			$dblink->exec("DELETE FROM stg_settings WHERE stg_name = 'server_manager_services_shelf_target_id'");

			// The node column is gone from a deployment built after storage
			// spaces (sm_015 reads it once, where it exists).
			$has_column = (bool)$dblink->query("SELECT EXISTS (SELECT 1 FROM information_schema.columns
				WHERE table_name = 'mgn_managed_nodes' AND column_name = 'mgn_bkt_backup_target_id')")->fetchColumn();
			if ($sole > 0 && $has_column) {
				$q = $dblink->prepare("UPDATE mgn_managed_nodes SET mgn_bkt_backup_target_id = ?
					WHERE mgn_bkt_backup_target_id IS NULL AND mgn_delete_time IS NULL");
				$q->execute(array($sole));
			}
		},
	],
	[
		// Storage spaces (specs/storage_targets.md WP4): every stored backup on
		// this management node is in one owner's folder on one target, and every
		// reader reaches it through that record. This writes the records for
		// what exists today; no bytes move. Each working node with a target
		// gets an active space for {folder}/{slug}/ there; each customer of
		// backup storage gets one for {folder}/t{id}/ on the target Where new
		// backups go names; every ledger row and run joins its customer's
		// space. A folder that would overlap another owner's is left unclaimed
		// and said in the log: the target page offers it for adoption.
		'id' => 'sm_015_storage_spaces',
		'version' => '1.30.32',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$ready = $dblink->query("SELECT to_regclass('sps_storage_spaces') IS NOT NULL
				AND to_regclass('bkt_backup_targets') IS NOT NULL
				AND to_regclass('mgn_managed_nodes') IS NOT NULL")->fetchColumn();
			if (!$ready) {
				return;   // a fresh install: nothing stored yet
			}

			// The folder in its one stored form.
			foreach ($dblink->query("SELECT bkt_backup_target_id, bkt_path_prefix FROM bkt_backup_targets")->fetchAll(PDO::FETCH_ASSOC) as $t) {
				$normal = BackupTarget::normalise_prefix((string)$t['bkt_path_prefix']);
				if ($normal !== (string)$t['bkt_path_prefix']) {
					$dblink->prepare("UPDATE bkt_backup_targets SET bkt_path_prefix = ? WHERE bkt_backup_target_id = ?")
						->execute(array($normal, (int)$t['bkt_backup_target_id']));
				}
			}
			$prefix_of = array();
			foreach ($dblink->query("SELECT bkt_backup_target_id, bkt_path_prefix FROM bkt_backup_targets
					WHERE bkt_delete_time IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $t) {
				$prefix_of[(int)$t['bkt_backup_target_id']] = (string)$t['bkt_path_prefix'];
			}

			$open = function (int $target_id, string $folder, string $column, int $owner_id) use ($dblink, $prefix_of) {
				if (!isset($prefix_of[$target_id]) || !preg_match('/^[A-Za-z0-9_-]+$/', $folder)) {
					return;
				}
				$base = $prefix_of[$target_id] . '/' . $folder . '/';
				$q = $dblink->prepare("SELECT sps_base_key, sps_mgn_managed_node_id, sps_svt_service_tenant_id
					FROM sps_storage_spaces WHERE sps_bkt_backup_target_id = ? AND sps_state IN ('active', 'draining')");
				$q->execute(array($target_id));
				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $other) {
					$mine = (int)($other[$column] ?? 0) === $owner_id;
					if ($other['sps_base_key'] === $base && $mine) {
						return;   // already there: run twice, write once
					}
					if (strpos($base, $other['sps_base_key']) === 0 || strpos($other['sps_base_key'], $base) === 0) {
						error_log('sm_015: ' . $base . ' on target ' . $target_id . ' overlaps ' . $other['sps_base_key']
							. '; left unclaimed for adoption.');
						return;
					}
				}
				$dblink->prepare("INSERT INTO sps_storage_spaces (sps_bkt_backup_target_id, sps_base_key, $column, sps_state,
						sps_opened_time, sps_update_time) VALUES (?, ?, ?, 'active', now(), now())")
					->execute(array($target_id, $base, $owner_id));
			};

			$has_column = (bool)$dblink->query("SELECT EXISTS (SELECT 1 FROM information_schema.columns
				WHERE table_name = 'mgn_managed_nodes' AND column_name = 'mgn_bkt_backup_target_id')")->fetchColumn();
			if ($has_column) {
				$nodes = $dblink->query("SELECT mgn_managed_node_id, mgn_slug, mgn_bkt_backup_target_id FROM mgn_managed_nodes
					WHERE mgn_delete_time IS NULL AND mgn_bkt_backup_target_id IS NOT NULL
					  AND COALESCE(mgn_install_state, '') <> 'copy'
					ORDER BY mgn_managed_node_id")->fetchAll(PDO::FETCH_ASSOC);
				foreach ($nodes as $n) {
					$open((int)$n['mgn_bkt_backup_target_id'], trim((string)$n['mgn_slug']), 'sps_mgn_managed_node_id',
						(int)$n['mgn_managed_node_id']);
				}
			} elseif ((int)$dblink->query("SELECT count(*) FROM mgn_managed_nodes WHERE mgn_delete_time IS NULL")->fetchColumn() > 0) {
				// Nothing says where these nodes backed up: none is given a space,
				// so none is backed up from here until it is moved to a target.
				error_log('sm_015: mgn_managed_nodes has no mgn_bkt_backup_target_id column, so no node was given a '
					. 'storage space. Move each node to a backup target on its Backups tab.');
			}

			$tenants_ready = $dblink->query("SELECT to_regclass('svt_service_tenants') IS NOT NULL")->fetchColumn();
			$shelf = (int)$dblink->query("SELECT stg_value FROM stg_settings WHERE stg_name = 'server_manager_backup_target_id' LIMIT 1")->fetchColumn();
			if ($tenants_ready && $shelf > 0) {
				$rows = $dblink->query("SELECT svt_service_tenant_id, svt_slug FROM svt_service_tenants
					WHERE svt_service = 'shelf' AND svt_mgn_managed_node_id IS NULL AND svt_delete_time IS NULL
					  AND svt_state <> 'unpaid' ORDER BY svt_service_tenant_id")->fetchAll(PDO::FETCH_ASSOC);
				foreach ($rows as $r) {
					$open($shelf, trim((string)$r['svt_slug']), 'sps_svt_service_tenant_id', (int)$r['svt_service_tenant_id']);
				}
				foreach (array('svo_shelf_objects' => array('svo', 'svo_key'), 'svr_shelf_runs' => array('svr', 'svr_base_key')) as $table => $c) {
					if (!$dblink->query("SELECT to_regclass('$table') IS NOT NULL")->fetchColumn()) {
						continue;
					}
					list($p, $key) = $c;
					$dblink->exec("UPDATE $table SET {$p}_sps_storage_space_id = s.sps_storage_space_id
						FROM sps_storage_spaces s
						WHERE {$p}_sps_storage_space_id IS NULL AND s.sps_svt_service_tenant_id = {$p}_svt_service_tenant_id
						  AND s.sps_state IN ('active', 'draining')
						  AND left($key, length(s.sps_base_key)) = s.sps_base_key");
				}
			}
		},
	],
	[
		'id' => 'sm_016_cloud_account_backfill',
		'version' => '1.0.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			// The columns come from the data classes; this runs after update_database added them.
			foreach (array('mgh_managed_hosts' => 'mgh_cloud_account', 'mgn_managed_nodes' => 'mgn_cloud_account') as $table => $column) {
				$has = (bool)$dblink->query("SELECT EXISTS (SELECT 1 FROM information_schema.columns
					WHERE table_name = '$table' AND column_name = '$column')")->fetchColumn();
				if (!$has) {
					error_log('sm_016: ' . $table . ' has no ' . $column . ' column yet; no box was marked.');
					return;
				}
			}
			// This plane's own account's company, as the hosted card recorded it
			// before the account list (sm_019 retires the setting; a node that
			// reaches here after that has its account in the list instead).
			$q = $dblink->prepare("SELECT stg_value FROM stg_settings WHERE stg_name = 'server_manager_operator_cloud_company'");
			$q->execute();
			$company = trim((string)$q->fetchColumn());
			if ($company === '') {
				$default = OperatorCloudAccount::default_account();
				$company = $default ? trim((string)$default->get('oca_company')) : '';
			}
			$marked = CloudAccounts::backfill($dblink, $company);
			error_log('sm_016: ' . $marked . ' box(es) marked as test-account boxes.');
		},
	],
	[
		// A node's newest backup is verified weekly (specs/storage_targets.md
		// F1): retention keeps the newest verified chain and everything newer,
		// and a node with nothing verified for eight days is an incident. The
		// fleet setting and each node's saved policy still at the old shipped
		// 30 days move to 7; any other choice stays.
		'id' => 'sm_017_verify_weekly',
		'version' => '1.30.36',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("UPDATE stg_settings SET stg_value = '7'
				WHERE stg_name = 'server_manager_fleet_backup_verify_every_days' AND stg_value = '30'");
			$ready = $dblink->query("SELECT to_regclass('mgn_managed_nodes') IS NOT NULL AND EXISTS (SELECT 1
				FROM information_schema.columns WHERE table_name = 'mgn_managed_nodes' AND column_name = 'mgn_backup_policy')")->fetchColumn();
			if (!$ready) {
				return;
			}
			$moved = 0;
			$update = $dblink->prepare("UPDATE mgn_managed_nodes SET mgn_backup_policy = ? WHERE mgn_managed_node_id = ?");
			foreach ($dblink->query("SELECT mgn_managed_node_id, mgn_backup_policy FROM mgn_managed_nodes
					WHERE mgn_backup_policy IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $n) {
				$policy = json_decode((string)$n['mgn_backup_policy'], true);
				if (!is_array($policy) || !isset($policy['verify_every_days']) || (int)$policy['verify_every_days'] !== 30) {
					continue;
				}
				$policy['verify_every_days'] = 7;
				$update->execute(array(json_encode($policy), (int)$n['mgn_managed_node_id']));
				$moved++;
			}
			error_log('sm_017: ' . $moved . ' node backup polic' . ($moved === 1 ? 'y' : 'ies') . ' moved to weekly verification.');
		},
	],
	[
		// Hide a site, or remove it for good (spec node_hide_and_remove §1, §4, §5).
		// The records the corrected deletion rules would have left, made so:
		//   - a node a provision says is on the customer's account is hosted there;
		//   - a site its host verified gone (a decommission job's result) carries
		//     mgn_site_removed_time, which Remove Permanently waits for;
		//   - the jobs earlier permanent deletes left behind are deleted (a node
		//     removed for good now takes its jobs): those naming no node — all but
		//     Publish Upgrade runs, which before September ran on this machine with
		//     no node — and those naming a node that no longer exists;
		//   - ledger rows of a space that no longer exists go with it; one whose
		//     run no longer exists stops naming it, or goes when its space is gone
		//     too; jobs, runs, copies and copy provisions stop naming what is gone.
		// Safe to run again.
		'id' => 'sm_018_node_records_cleanup',
		'version' => '1.30.39',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$need = array(
				'mgn_managed_nodes'             => array('mgn_cloud_account', 'mgn_site_removed_time', 'mgn_copy_of_node_id'),
				'cvp_customer_cloud_provisions' => array('cvp_hosting_mode', 'cvp_cca_customer_cloud_account_id', 'cvp_mgn_managed_node_id', 'cvp_source_node_id'),
				'mjb_management_jobs'           => array('mjb_mgn_managed_node_id', 'mjb_svr_shelf_run_id'),
				'sps_storage_spaces'            => array('sps_storage_space_id'),
				'svr_shelf_runs'                => array('svr_shelf_run_id', 'svr_sps_storage_space_id'),
				'svo_shelf_objects'             => array('svo_svr_shelf_run_id', 'svo_sps_storage_space_id'),
			);
			$has = $dblink->prepare("SELECT count(*) FROM information_schema.columns WHERE table_name = ? AND column_name = ANY (string_to_array(?, ','))");
			foreach ($need as $table => $columns) {
				$has->execute(array($table, implode(',', $columns)));
				if ((int)$has->fetchColumn() !== count($columns)) {
					// update_database adds the columns after migrations; the next pass runs this.
					return 'defer';
				}
			}

			$customer = $dblink->exec("UPDATE mgn_managed_nodes SET mgn_cloud_account = 'customer'
				WHERE COALESCE(mgn_cloud_account, '') <> 'customer' AND mgn_managed_node_id IN (
					SELECT cvp_mgn_managed_node_id FROM cvp_customer_cloud_provisions
					WHERE cvp_hosting_mode = 'transferred'
					   OR (cvp_hosting_mode = 'customer' AND cvp_cca_customer_cloud_account_id IS NOT NULL))");

			$removed = 0;
			$stamp = $dblink->prepare("UPDATE mgn_managed_nodes SET mgn_site_removed_time = ?
				WHERE mgn_managed_node_id = ? AND mgn_site_removed_time IS NULL");
			foreach ($dblink->query("SELECT mjb_parameters, mjb_result, mjb_completed_time, mjb_create_time FROM mjb_management_jobs
					WHERE mjb_job_type = 'decommission_node' AND mjb_status = 'completed' AND mjb_result IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $j) {
				$params = json_decode((string)$j['mjb_parameters'], true);
				$result = json_decode((string)$j['mjb_result'], true);
				$victim = (int)(is_array($params) ? ($params['victim_node_id'] ?? 0) : 0);
				if (!$victim || !is_array($result) || ($result['decommissioned'] ?? false) !== true) {
					continue;
				}
				$stamp->execute(array($j['mjb_completed_time'] ?: $j['mjb_create_time'], $victim));
				$removed += $stamp->rowCount();
			}

			$jobs = $dblink->exec("DELETE FROM mjb_management_jobs j
				WHERE (j.mjb_mgn_managed_node_id IS NULL AND j.mjb_job_type <> 'publish_upgrade')
				   OR (j.mjb_mgn_managed_node_id IS NOT NULL
				       AND NOT EXISTS (SELECT 1 FROM mgn_managed_nodes n WHERE n.mgn_managed_node_id = j.mjb_mgn_managed_node_id))");

			$ledger = $dblink->exec("DELETE FROM svo_shelf_objects o
				WHERE (o.svo_sps_storage_space_id IS NOT NULL
				       AND NOT EXISTS (SELECT 1 FROM sps_storage_spaces s WHERE s.sps_storage_space_id = o.svo_sps_storage_space_id))
				   OR (o.svo_sps_storage_space_id IS NULL AND o.svo_svr_shelf_run_id IS NOT NULL
				       AND NOT EXISTS (SELECT 1 FROM svr_shelf_runs r WHERE r.svr_shelf_run_id = o.svo_svr_shelf_run_id))");
			$unnamed = 0;
			foreach (array(
				"UPDATE svo_shelf_objects o SET svo_svr_shelf_run_id = NULL WHERE o.svo_svr_shelf_run_id IS NOT NULL
					AND NOT EXISTS (SELECT 1 FROM svr_shelf_runs r WHERE r.svr_shelf_run_id = o.svo_svr_shelf_run_id)",
				"UPDATE mjb_management_jobs j SET mjb_svr_shelf_run_id = NULL WHERE j.mjb_svr_shelf_run_id IS NOT NULL
					AND NOT EXISTS (SELECT 1 FROM svr_shelf_runs r WHERE r.svr_shelf_run_id = j.mjb_svr_shelf_run_id)",
				"UPDATE svr_shelf_runs r SET svr_sps_storage_space_id = NULL WHERE r.svr_sps_storage_space_id IS NOT NULL
					AND NOT EXISTS (SELECT 1 FROM sps_storage_spaces s WHERE s.sps_storage_space_id = r.svr_sps_storage_space_id)",
				"UPDATE mgn_managed_nodes m SET mgn_copy_of_node_id = NULL WHERE m.mgn_copy_of_node_id IS NOT NULL
					AND NOT EXISTS (SELECT 1 FROM mgn_managed_nodes n WHERE n.mgn_managed_node_id = m.mgn_copy_of_node_id)",
				"UPDATE cvp_customer_cloud_provisions c SET cvp_source_node_id = NULL WHERE c.cvp_source_node_id IS NOT NULL
					AND NOT EXISTS (SELECT 1 FROM mgn_managed_nodes n WHERE n.mgn_managed_node_id = c.cvp_source_node_id)",
			) as $sql) {
				$unnamed += (int)$dblink->exec($sql);
			}
			error_log('sm_018: ' . (int)$customer . ' node(s) marked hosted on the customer\'s account, ' . $removed
				. ' marked site removed; deleted ' . (int)$jobs . ' job(s) of no node or a missing one and ' . (int)$ledger
				. ' ledger row(s) of missing spaces or runs; ' . $unnamed . ' reference(s) to missing rows cleared.');
		},
	],
	[
		// Our cloud accounts become a list (the cloud_accounts_list spec, D6):
		// the one operator token is its first entry and the default, every
		// server on it names it, and the four settings that held it go.
		'id' => 'sm_019_operator_token_to_account_list',
		'version' => '1.30.59',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$ready = $dblink->query("SELECT to_regclass('oca_operator_cloud_accounts') IS NOT NULL AND EXISTS (SELECT 1
				FROM information_schema.columns WHERE table_name = 'cvp_customer_cloud_provisions'
				AND column_name = 'cvp_oca_operator_cloud_account_id')")->fetchColumn();
			if (!$ready) {
				// update_database adds the table and column after migrations; the next pass runs this.
				return 'defer';
			}
			error_log('sm_019: ' . OperatorCloudAccount::migrate_operator_token($dblink) . '.');
		},
	],
	[
		// A node's slug is unique among live nodes: the field declares it, and
		// update_database makes that a partial unique index. sm_001 made a full
		// one by hand, which update_database never drops, so a removed node kept
		// its slug from every new node: a copy discarded and made again failed its
		// node row every minute (B52). Dropped once the partial index stands.
		'id' => 'sm_020_slug_unique_among_live_nodes',
		'version' => '1.30.68',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$partial = $dblink->query("SELECT 1 FROM pg_indexes WHERE tablename = 'mgn_managed_nodes'
				AND indexdef LIKE 'CREATE UNIQUE INDEX%(mgn_slug)%WHERE (mgn_delete_time IS NULL)%'")->fetchColumn();
			if (!$partial) {
				// update_database makes the partial index after migrations; the next pass drops this.
				return 'defer';
			}
			$dblink->exec('DROP INDEX IF EXISTS mgn_slug_unique');
		},
	],
	[
		// A Managed order paid since our cloud accounts became a list names no
		// account: its draft was saved before payment made it ours, and only a
		// new row was given the default (customer_cloud_provisions 1.23). Such
		// an order is refused before its server is created, every tick. Each
		// one whose server does not exist yet goes to the default account.
		'id' => 'sm_021_paid_drafts_name_the_default_account',
		'version' => '1.30.83',
		'up' => function($dbconnector) {
			error_log('sm_021: ' . CustomerCloudProvision::stamp_unstamped_default() . ' order(s) with no server yet now name the default cloud account.');
		},
	],
	[
		// Alive or dead is the source's, whatever the target
		// (site_copy_anything_to_anything D5): scp_from says whether the source
		// is alive. A copy onto a host was recorded as from backups, and its
		// source was frozen as a running one; a live one says so now.
		'id' => 'sm_022_copy_onto_a_host_of_a_running_site',
		'version' => '1.30.84',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$n = $dblink->exec("UPDATE scp_site_copies SET scp_from = 'source' WHERE scp_mgh_managed_host_id IS NOT NULL
				AND scp_from = 'backups' AND scp_delete_time IS NULL AND scp_status NOT IN ('discarded', 'finished')");
			error_log('sm_022: ' . (int)$n . ' copy(ies) onto a host now say their source is a running site.');
		},
	],
	[
		// A provision's instance addresses are stored canonical
		// (customer_cloud_provisions 1.25); one saved as the provider spelled it
		// (an IPv6 with leading zeros) is rewritten, so its machine's join is
		// found and approved.
		'id' => 'sm_023_instance_addresses_canonical',
		'version' => '1.30.87',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$rows = $dblink->query("SELECT cvp_customer_cloud_provision_id, cvp_instance_ip, cvp_instance_ipv6 FROM cvp_customer_cloud_provisions
				WHERE coalesce(cvp_instance_ip, '') <> '' OR coalesce(cvp_instance_ipv6, '') <> ''")->fetchAll(PDO::FETCH_ASSOC);
			$set = $dblink->prepare('UPDATE cvp_customer_cloud_provisions SET cvp_instance_ip = ?, cvp_instance_ipv6 = ? WHERE cvp_customer_cloud_provision_id = ?');
			$n = 0;
			foreach ($rows as $r) {
				$ip = $r['cvp_instance_ip'] !== null ? CustomerCloudProvision::normalize_address((string)$r['cvp_instance_ip']) : null;
				$ip6 = $r['cvp_instance_ipv6'] !== null ? CustomerCloudProvision::normalize_address((string)$r['cvp_instance_ipv6']) : null;
				if ($ip !== $r['cvp_instance_ip'] || $ip6 !== $r['cvp_instance_ipv6']) {
					$set->execute(array($ip, $ip6, (int)$r['cvp_customer_cloud_provision_id']));
					$n++;
				}
			}
			error_log('sm_023: ' . $n . ' provision(s) now hold their instance addresses canonical.');
		},
	],
	[
		// A node whose agent moved to another management node before the
		// goodbye was recorded (managed_nodes 1.61) reads as a dead agent. The
		// move this plane asked for, followed by the agent's last check-in and
		// no key since, is that goodbye: it is recorded as one.
		'id' => 'sm_024_record_agents_that_moved_away',
		'version' => '1.30.98',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$n = $dblink->exec("UPDATE mgn_managed_nodes n SET mgn_agent_left_time = n.mgn_agent_last_poll, mgn_agent_left_to = j.management_node
				FROM (SELECT DISTINCT ON (mjb_mgn_managed_node_id) mjb_mgn_managed_node_id AS node_id, mjb_create_time AS asked,
						mjb_parameters->>'management_node' AS management_node
					FROM mjb_management_jobs WHERE mjb_job_type = 'move_to_plane' AND mjb_status = 'completed' AND mjb_delete_time IS NULL
					ORDER BY mjb_mgn_managed_node_id, mjb_management_job_id DESC) j
				WHERE n.mgn_managed_node_id = j.node_id AND n.mgn_agent_public_key IS NULL AND n.mgn_agent_left_time IS NULL
					AND n.mgn_agent_last_poll >= j.asked AND n.mgn_agent_last_poll <= j.asked + interval '7 days'
					AND j.management_node LIKE 'https://%'");
			error_log('sm_024: ' . (int)$n . ' node(s) whose agent moved to another management node now say so.');
		},
	],
	[
		// mgn_uptime_check_type has defaulted to 'http_status' since 2026-07-24
		// ('api' needs API keys on the node). A table made before kept DEFAULT
		// 'api': the updater reports a string default that differs and never
		// rewrites it. Set it; a node's chosen check type is left as it is.
		'id' => 'sm_025_uptime_check_defaults_to_http_status',
		'version' => '1.30.107',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("ALTER TABLE mgn_managed_nodes ALTER COLUMN mgn_uptime_check_type SET DEFAULT 'http_status'");
			error_log('sm_025: mgn_uptime_check_type defaults to http_status.');
		},
	],
	[
		// The provisioning service account reads other buyers' order items and
		// queues their mail over the REST API. Those models are personal: 6 to
		// read, 8 to write (declared_permissions WP2), so an account made at 5
		// is refused. Raise the configured one to 8.
		'id' => 'sm_026_provisioning_service_user_at_8',
		'version' => '1.30.112',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("UPDATE usr_users SET usr_permission = 8
				WHERE usr_permission < 8 AND usr_user_id = (SELECT NULLIF(stg_value, '')::int FROM stg_settings
					WHERE stg_name = 'server_manager_provisioning_service_user_id' AND stg_value ~ '^[0-9]+$' LIMIT 1)");
			$q->execute();
			error_log('sm_026: ' . (int)$q->rowCount() . ' provisioning service account(s) raised to 8.');
		},
	],
	[
		// sm_026 finds the service account by the id setting, which a site whose
		// account predates it never wrote (found on a live 0.8.535 site, 10-25):
		// that account stays at 5 and the pipeline is refused. Raise the account
		// ProvisioningSetup::adoptableServiceUser() trusts too: at the
		// provisioning@ address, owning the active key the pipeline is
		// configured with.
		'id' => 'sm_027_legacy_provisioning_service_user_at_8',
		'version' => '1.30.114',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("UPDATE usr_users SET usr_permission = 8
				WHERE usr_permission < 8 AND usr_delete_time IS NULL AND usr_email ILIKE 'provisioning@%'
				AND usr_user_id IN (SELECT apk_usr_user_id FROM apk_api_keys
					WHERE apk_is_active AND apk_public_key = (SELECT stg_value FROM stg_settings
						WHERE stg_name = 'server_manager_getjoinery_api_public_key' AND stg_value <> '' LIMIT 1))");
			$q->execute();
			error_log('sm_027: ' . (int)$q->rowCount() . ' legacy provisioning service account(s) raised to 8.');
		},
	],
	[
		// The send allowance is 2,000 a month, the smallest subaccount limit the
		// provider accepts. A plane still at the old 1,000 default moves with it;
		// any other value is an operator's own and stays.
		'id' => 'sm_028_send_allowance_2000',
		'version' => '1.30.118',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("UPDATE stg_settings SET stg_value = '2000'
				WHERE stg_name = 'server_manager_hosted_send_allowance' AND trim(stg_value) = '1000'");
			$q->execute();
			error_log('sm_028: ' . (int)$q->rowCount() . ' send allowance(s) moved from 1,000 to 2,000.');
		},
	],
	[
		// The provisioning service account is a machine account
		// (machine_accounts.md): it works through its key and never signs in.
		// The one the id setting names, and a legacy provisioning@ account that owns
		// the configured key (sm_027's rule), are marked.
		'id' => 'sm_029_mark_provisioning_machine_account',
		'version' => '1.30.125',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("UPDATE usr_users SET usr_is_machine = TRUE
				WHERE COALESCE(usr_is_machine, FALSE) = FALSE AND usr_delete_time IS NULL
				AND (usr_user_id = (SELECT CASE WHEN stg_value ~ '^[0-9]+$' THEN stg_value::int END FROM stg_settings
						WHERE stg_name = 'server_manager_provisioning_service_user_id' LIMIT 1)
					OR (usr_email ILIKE 'provisioning@%'
						AND usr_user_id IN (SELECT apk_usr_user_id FROM apk_api_keys
							WHERE apk_is_active AND apk_public_key = (SELECT stg_value FROM stg_settings
								WHERE stg_name = 'server_manager_getjoinery_api_public_key' AND stg_value <> '' LIMIT 1))))");
			$q->execute();
			error_log('sm_029: ' . (int)$q->rowCount() . ' provisioning service account(s) marked as machine accounts.');
		},
	],
	[
		// The reminder email a self-hosted site's owner gets about the
		// getjoinery services it rents (ServicesNudge): one body, the subject
		// and the sentences composed per event.
		'id' => 'sm_030_services_nudge_template',
		'version' => '1.30.164',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			$insert->execute(array('services_nudge', 'About getjoinery email and backups for your site',
				'<p>Hi *name*,</p>
<p>*sentence*</p>
*doors*
<p>*keeps*</p>', 'services_nudge'));
		},
	],
	[
		// A management node that has sold hosting keeps its hosting pages and
		// menus: server_manager_offer_hosting is turned on wherever something
		// sold is on record (SmHosting::in_use()). One that never sold keeps
		// the default, off.
		'id' => 'sm_031_offer_hosting_where_sold',
		'version' => '1.30.165',
		'up' => function($dbconnector) {
			if (!SmHosting::in_use()) {
				return;
			}
			$dblink = $dbconnector->get_db_link();
			$q = $dblink->prepare("INSERT INTO stg_settings (stg_name, stg_value, stg_group_name) VALUES ('server_manager_offer_hosting', '1', 'general')
				ON CONFLICT (stg_name) DO UPDATE SET stg_value = '1', stg_update_time = now()");
			$q->execute();
			error_log('sm_031: this management node has sold hosting; server_manager_offer_hosting turned on.');
		},
	],
	[
		// The emails HostingBuyerNotices sends a hosting buyer, one per state
		// (specs/hosting_after_purchase.md WP2). A template of the same name is
		// never overwritten: its words are the operator's once edited.
		'id' => 'sm_032_hosting_buyer_notice_templates',
		'version' => '1.30.188',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			// Said only when there is an address to write to (B33).
			$ask = '{support_email}<p>Questions? Write to <a href="mailto:*support_email*">*support_email*</a>.</p>{end}';
			$templates = array(
				array('hosting_waiting_connect', 'Connect your Linode account to build *domain*',
					'<p>Hi *buyer_name*,</p>
<p>Thanks for your order. Your site <strong>*domain*</strong> will be built on a server in your own Linode account.</p>
<p>Connect your Linode account from <a href="*sites_url*">your sites</a> and we start building it straight away. It takes about fifteen minutes, and we email you when it is ready.</p>' . $ask),
				array('hosting_held', 'We are checking your order for *domain*',
					'<p>Hi *buyer_name*,</p>
<p>Thanks for your order. Before we build <strong>*domain*</strong>, a person here needs to look at it. This happens now and then, for example when an account already has several sites.</p>
<p>We will email you within one working day.</p>' . $ask),
				array('hosting_setup_failed', 'Setting up *domain* hit a problem',
					'<p>Hi *buyer_name*,</p>
<p>Something went wrong while we were setting up <strong>*domain*</strong>. We have been told and are looking into it, and we will email you when it is sorted out.</p>
<p>You can see where it stands on <a href="*sites_url*">your sites</a>.</p>' . $ask),
				array('hosting_cancel_scheduled', 'Your hosting for *domain* is cancelled',
					'<p>Hi *buyer_name*,</p>
<p>The hosting subscription for <strong>*domain*</strong> is cancelled. You will not be charged again.</p>
<ul>
<li>Your site keeps running until *period_end*, the end of what you have paid for.</li>
<li>After that it stays up for *grace_days* more days, then it is shut down.</li>
<li>Its backups are kept for *shelf_days* days after the end, and can be restored with your recovery key.</li>
</ul>
<p>Changed your mind? Press <em>Undo cancel</em> on <a href="*subscriptions_url*">your subscriptions</a> before *period_end*.</p>' . $ask),
				array('hosting_grace_payment', 'Payment needed for *domain*',
					'<p>Hi *buyer_name*,</p>
<p>We could not take the payment for your hosting of <strong>*domain*</strong>.</p>
<p>Your site keeps running until <strong>*grace_ends*</strong>. <a href="*billing_url*">Update your card</a> and the payment is tried again. If it has not gone through by then, the site is shut down.</p>' . $ask),
				array('hosting_grace_ended', 'Hosting for *domain* has ended',
					'<p>Hi *buyer_name*,</p>
<p>The hosting subscription for <strong>*domain*</strong> has ended.</p>
<p>Your site keeps running until <strong>*grace_ends*</strong>, then it is shut down. Its backups are kept until *shelf_ends*.</p>
<p>To keep the site, let us know before *grace_ends*.</p>' . $ask),
				array('hosting_shutdown_soon', '*domain* shuts down in *days_left* days',
					'<p>Hi *buyer_name*,</p>
<p>Your site <strong>*domain*</strong> is shut down on <strong>*grace_ends*</strong>, in *days_left* days.</p>
<p>If the payment for it failed, <a href="*billing_url*">update your card</a> and it carries on. If you cancelled, nothing more is needed; download a backup from your site before then if you want one.</p>' . $ask),
				array('hosting_shut_down', '*domain* has been shut down',
					'<p>Hi *buyer_name*,</p>
<p>Your site <strong>*domain*</strong> has been shut down.</p>
<p>Its backups are kept until *shelf_ends* and can be restored with your recovery key. To bring the site back, write to us before then.</p>' . $ask),
			);
			foreach ($templates as $t) {
				$insert->execute(array($t[0], $t[1], $t[2], $t[0]));
			}
		},
	],
	[
		// HostingBuyerNotices tells a state once. The sites already past
		// payment when it arrived have lived in their state without it: their
		// current state is marked told, so the first run does not email every
		// buyer about something they already know.
		'id' => 'sm_033_buyer_notices_mark_current',
		'version' => '1.30.188',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/HostingBuyerNotices.php'));
			$rows = new MultiCustomerCloudProvision(array('origin' => 'buyer', 'deleted' => false));
			$marked = 0;
			foreach ($rows as $provision) {
				// One row that will not save never stops update_database (B23).
				try {
					if ($provision->is_pre_payment() || HostingBuyerNotices::told($provision) !== array()) {
						continue;
					}
					$item = $provision->local_order_item();
					if ($item === null) {
						continue;
					}
					$keys = array_keys(HostingBuyerNotices::due($provision, $item));
					if ($keys === array()) {
						continue;
					}
					$provision->set('cvp_buyer_notices', json_encode($keys));
					$provision->save();
					$marked++;
				} catch (Throwable $e) {
					error_log('sm_033: provision #' . $provision->key . ' was not marked: ' . $e->getMessage());
				}
			}
			error_log('sm_033: ' . $marked . ' paid site(s) had their current state marked as told.');
		},
	],
	[
		// The email a buyer gets about a domain we registered for them when no
		// site of theirs is up to show the take-ownership notice
		// (HostingBuyerNotices::tell_domain_expiry; hosting_after_purchase D2).
		'id' => 'sm_034_hosting_domain_expiring_template',
		'version' => '1.30.189',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			$insert->execute(array('hosting_domain_expiring', 'Your domain *domain* expires on *expiry_date*',
				'<p>Hi *buyer_name*,</p>
<p>You own <strong>*domain*</strong>, but it is still kept in our registrar account, and we do not renew it. It expires on <strong>*expiry_date*</strong>, in *days_left* days.</p>
<p>To keep it, move it into a registrar account of your own and turn on auto-renew there. It takes a few minutes: <a href="*domain_url*">see the steps</a>.</p>
{support_email}<p>Questions? Write to <a href="mailto:*support_email*">*support_email*</a>.</p>{end}', 'hosting_domain_expiring'));
		},
	],
	[
		// The email a buyer gets when their own cloud account would not make
		// the server (HostingBuyerNotices 'provider_refused').
		'id' => 'sm_035_hosting_provider_refused_template',
		'version' => '1.30.217',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			$insert->execute(array('hosting_provider_refused', 'Linode would not create the server for *domain*',
				'<p>Hi *buyer_name*,</p>
<p>We tried to create the server for <strong>*domain*</strong> in your Linode account, and Linode refused. Nothing was built.</p>
<p>Linode said: <em>*provider_reason*</em></p>
<p>Once that is put right with Linode, connect your account again from <a href="*sites_url*">your sites</a> and we build the site straight away.</p>
{support_email}<p>Questions? Write to <a href="mailto:*support_email*">*support_email*</a>.</p>{end}', 'hosting_provider_refused'));
		},
	],
	[
		// The email a buyer gets when a held order is refused and refunded
		// (CustomerCloudFulfillment::refuse_held, HostingBuyerNotices 'refused').
		'id' => 'sm_036_hosting_order_refused_template',
		'version' => '1.30.218',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			$insert->execute(array('hosting_order_refused', 'Your order for *domain* was not accepted',
				'<p>Hi *buyer_name*,</p>
<p>We looked at your order for <strong>*domain*</strong> and could not accept it. Nothing was built.</p>
{refund_amount}<p>We have refunded <strong>*refund_amount*</strong> to the card you paid with. It usually shows within a few days.</p>{end}
<p>Any subscription on this order is cancelled, and you will not be charged for it again.</p>
{support_email}<p>If you think this is a mistake, write to <a href="mailto:*support_email*">*support_email*</a>.</p>{end}', 'hosting_order_refused'));
		},
	],
	[
		// A Managed site is built with its own mail server (ManagedSiteDraft
		// 1.21). An order set up before that and not built yet carries the
		// old choice; a built site keeps the way it was built.
		'id' => 'sm_037_unbuilt_managed_gets_mail_server',
		'version' => '1.30.226',
		'up' => function($dbconnector) {
			$dbconnector->get_db_link()->exec("UPDATE cvp_customer_cloud_provisions SET cvp_no_mail_server = false
				WHERE cvp_no_mail_server AND cvp_plan = 'managed'
				AND cvp_status IN ('draft', 'pending_payment', 'ready', 'held')
				AND COALESCE(cvp_instance_id, '') = ''");
		},
	],
	[
		// The reminder to a buyer whose built site still waits for its DNS
		// records (HostingBuyerNotices 'dns_reminder', walkthrough Q41).
		'id' => 'sm_038_hosting_dns_reminder_template',
		'version' => '1.30.246',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			$insert->execute(array('hosting_dns_reminder', '*domain* is built, but it is waiting for its DNS records',
				'<p>Hi *buyer_name*,</p>
<p>Your site at <strong>*domain*</strong> is built and running, but nobody can open it yet: the domain does not point to it. Its DNS records have been waiting since *listed_date*.</p>
<p>Add the records listed on <a href="*sites_url*">your sites page</a> where your domain\'s DNS is kept, usually where you bought the name. If that is a provider we know, the page can add them for you in one step.</p>
<p>Once they are in, the site is ready within minutes. There is nothing else to do.</p>
{support_email}<p>Stuck? Write to <a href="mailto:*support_email*">*support_email*</a> and tell us where your domain is registered.</p>{end}', 'hosting_dns_reminder'));
		},
	],
	[
		// What a buyer was told moves from cvp_buyer_notices to the outbox
		// (specs/email_outbox.md §9.1): each key becomes a Sent row about the
		// site, to its buyer, so the next pass sends nothing new; then the
		// column goes. One transaction: a failure leaves nothing half done.
		'id' => 'sm_039_buyer_notices_to_outbox',
		'version' => '1.30.246',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$has = $db->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'cvp_customer_cloud_provisions'
				AND column_name = 'cvp_buyer_notices'")->fetchColumn();
			if (!$has) {
				return;
			}
			$settings = Globalvars::get_instance();
			$from = (string)$settings->get_setting('defaultemail');
			$from_name = (string)($settings->get_setting('defaultemailname') ?: $from);
			// One transaction (joined, when the runner holds one): a failure
			// leaves nothing half done.
			DbConnector::transaction(function ($db) use ($from, $from_name) {
				$q = $db->prepare("INSERT INTO equ_queued_emails (equ_from, equ_from_name, equ_to, equ_to_name, equ_subject,
						equ_status, equ_retry_count, equ_timestamp, equ_sent_time, equ_service, equ_entity_type, equ_entity_id, equ_once_key, equ_body)
					SELECT ?, ?, trim(c.cvp_buyer_email), trim(c.cvp_buyer_email), '(sent before the outbox)',
						4, 0, now(), now(), 'carried', 'cvp_customer_cloud_provisions', c.cvp_customer_cloud_provision_id, k.key, NULL
					FROM cvp_customer_cloud_provisions c,
						jsonb_array_elements_text(CASE WHEN c.cvp_buyer_notices ~ '^\s*\[' THEN c.cvp_buyer_notices::jsonb ELSE '[]'::jsonb END) AS k(key)
					WHERE coalesce(trim(c.cvp_buyer_email), '') <> '' AND length(k.key) BETWEEN 1 AND 191
					ON CONFLICT (equ_entity_type, equ_entity_id, equ_once_key) DO NOTHING");
				$q->execute(array($from, mb_substr($from_name, 0, 255)));
				$carried = $q->rowCount();
				$db->exec('ALTER TABLE cvp_customer_cloud_provisions DROP COLUMN cvp_buyer_notices');
				error_log('sm_039: ' . $carried . ' told buyer notice(s) carried to the outbox; cvp_buyer_notices dropped.');
			});
		},
	],
	[
		// A transfer's customer emails move from itx_email_times to the outbox
		// (specs/email_outbox.md §9.3): each becomes a Sent row about the
		// transfer, at the time it was marked, keyed 'done' for the one email
		// sent once. The column becomes itx_done_acts, holding only the
		// finish's one-time acts. update_database adds plugin columns before
		// migrations, so the new column is there when the plugin is active
		// (copy, then drop) and absent when it is not (rename in place).
		// One transaction: a failure leaves nothing half done.
		'id' => 'sm_040_transfer_emails_to_outbox',
		'version' => '1.30.246',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$column = function ($name) use ($db) {
				$q = $db->prepare("SELECT 1 FROM information_schema.columns WHERE table_name = 'itx_instance_transfers' AND column_name = ?");
				$q->execute(array($name));
				return (bool)$q->fetchColumn();
			};
			if (!$db->query("SELECT to_regclass('public.itx_instance_transfers')")->fetchColumn() || !$column('itx_email_times')) {
				return;
			}
			$settings = Globalvars::get_instance();
			$from = (string)$settings->get_setting('defaultemail');
			$from_name = (string)($settings->get_setting('defaultemailname') ?: $from);
			$has_new = $column('itx_done_acts');
			DbConnector::transaction(function ($db) use ($from, $from_name, $has_new) {
				$q = $db->prepare("INSERT INTO equ_queued_emails (equ_from, equ_from_name, equ_to, equ_to_name, equ_subject,
						equ_status, equ_retry_count, equ_timestamp, equ_sent_time, equ_service, equ_entity_type, equ_entity_id,
						equ_once_key, equ_template, equ_body)
					SELECT ?, ?, trim(c.cvp_buyer_email), trim(c.cvp_buyer_email), '(sent before the outbox)', 4, 0,
						coalesce(k.sent, now()), k.sent, 'carried', 'itx_instance_transfers', i.itx_instance_transfer_id,
						CASE WHEN k.kind = 'done' THEN 'done' END, tpl.template, NULL
					FROM itx_instance_transfers i
					JOIN cvp_customer_cloud_provisions c ON c.cvp_customer_cloud_provision_id = i.itx_cvp_customer_cloud_provision_id
					CROSS JOIN LATERAL (SELECT e.key AS kind,
							CASE WHEN e.value ~ '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}' THEN e.value::timestamp END AS sent
						FROM jsonb_each_text(CASE WHEN jsonb_typeof(i.itx_email_times) = 'object' THEN i.itx_email_times ELSE '{}'::jsonb END) e) k
					JOIN (VALUES ('invite', 'instance_transfer_invite'), ('code_ready', 'instance_transfer_code_ready'),
						('code_expired', 'instance_transfer_code_expired'), ('failed', 'instance_transfer_failed'),
						('done', 'instance_transfer_done')) AS tpl(kind, template) ON tpl.kind = k.kind
					WHERE coalesce(trim(c.cvp_buyer_email), '') <> ''
					ON CONFLICT (equ_entity_type, equ_entity_id, equ_once_key) DO NOTHING");
				$q->execute(array($from, mb_substr($from_name, 0, 255)));
				$carried = $q->rowCount();
				$strip = "- 'invite' - 'code_ready' - 'code_expired' - 'failed' - 'done'";
				if ($has_new) {
					$db->exec("UPDATE itx_instance_transfers SET itx_done_acts = coalesce(itx_done_acts, '{}'::jsonb) || (itx_email_times $strip)
						WHERE jsonb_typeof(itx_email_times) = 'object'");
					$db->exec('ALTER TABLE itx_instance_transfers DROP COLUMN itx_email_times');
				} else {
					$db->exec('ALTER TABLE itx_instance_transfers RENAME COLUMN itx_email_times TO itx_done_acts');
					$db->exec("UPDATE itx_instance_transfers SET itx_done_acts = itx_done_acts $strip WHERE jsonb_typeof(itx_done_acts) = 'object'");
				}
				error_log('sm_040: ' . $carried . ' transfer email(s) carried to the outbox; itx_email_times is itx_done_acts.');
			});
		},
	],
	[
		// A site's server installs itself from its first boot, and nothing on
		// the management node runs an install or a password-retire job over
		// SSH any more. One such job left waiting would wait for ever on the
		// node's Jobs tab; it is closed as failed, saying why.
		'id' => 'sm_041_close_ssh_install_jobs',
		'version' => '1.30.268',
		'up' => function($dbconnector) {
			$n = $dbconnector->get_db_link()->exec("UPDATE mjb_management_jobs
				SET mjb_status = 'failed', mjb_completed_time = now(),
					mjb_error_message = 'Closed by an upgrade: nothing on the management node runs an install over SSH any more. '
						|| 'A failed install is retried from its node page (Retry Install).'
				WHERE mjb_job_type IN ('install_node', 'retire_install_password')
				AND mjb_status NOT IN ('completed', 'failed', 'cancelled')");
			error_log('sm_041: ' . intval($n) . ' waiting SSH install job(s) closed.');
		},
	],
	[
		// A node only watched from outside (no agent) was given a backup
		// folder that nothing can ever write to. Each such folder stops taking
		// backups, and one that holds none is closed.
		'id' => 'sm_042_close_watched_only_backup_folders',
		'version' => '1.30.287',
		'up' => function($dbconnector) {
			$drained = 0;
			$closed = 0;
			foreach (new MultiManagedNode(array('mgn_skip_joinery_checks' => true, 'deleted' => false)) as $node) {
				if (!$node->is_watched_only()) {
					continue;
				}
				foreach (StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$node->key) as $space) {
					if ($space->is_active()) {
						$space->drain();
						$drained++;
					}
					if ($space->is_draining() && $space->is_empty()) {
						$space->retire();
						$closed++;
					}
				}
			}
			error_log('sm_042: ' . $drained . ' backup folder(s) of watched-only nodes stopped, ' . $closed . ' empty one(s) closed.');
		},
	],
	[
		// An owner given a folder of the same name on a second target kept
		// both active. The newest takes its backups; every older active one
		// starts draining, so it is listed, restored and pruned as one.
		'id' => 'sm_043_drain_second_active_backup_folder',
		'version' => '1.30.291',
		'up' => function($dbconnector) {
			$drained = 0;
			foreach (array(StorageSpace::OWNER_NODE, StorageSpace::OWNER_TENANT) as $kind) {
				$seen = array();
				foreach (new MultiStorageSpace(array('state' => StorageSpace::STATE_ACTIVE),
						array('sps_storage_space_id' => 'DESC')) as $space) {
					if ($space->owner_kind() !== $kind) {
						continue;
					}
					$owner = $space->owner_id();
					if (isset($seen[$owner])) {
						$space->drain();
						$drained++;
					} else {
						$seen[$owner] = true;
					}
				}
			}
			error_log('sm_043: ' . $drained . ' second active backup folder(s) set draining.');
		},
	],
	[
		// A release tells its cards by its version
		// (server_manager_release_told_version). The row that held a release
		// id is no longer declared, so nothing reads it.
		'id' => 'sm_044_drop_release_tracked_upto',
		'version' => '1.0.25',
		'up' => function($dbconnector) {
			$stmt = $dbconnector->get_db_link()->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$stmt->execute(array('server_manager_release_tracked_upto'));
		},
	],
	[
		// No root password is stored and no row is in a password state. The
		// columns that held them are no longer declared, and a plugin's
		// columns are never dropped, so each is emptied here: the SecretBox
		// copy, the copy sealed to a holder's vault with its sealing columns,
		// the state, and the offer. Errors the removed code wrote go with
		// them, as does the owner's answer each node last reported, and an
		// incident of either removed source still open is closed. Every
		// column is checked first: an older table may lack some. The error
		// began "Install password NOT retired" in an earlier release. Idempotent.
		'id' => 'sm_045_empty_stored_root_passwords',
		'version' => '1.0.58',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$has = function (string $table, string $column) use ($db) {
				$q = $db->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?");
				$q->execute(array($table, $column));
				return (bool)$q->fetchColumn();
			};
			$emptied = 0;
			$errors = 0;
			if ($db->query("SELECT to_regclass('cvp_customer_cloud_provisions')")->fetchColumn()) {
				$empty = array(
					'cvp_root_pass_sealed' => 'NULL', 'cvp_install_password' => 'NULL', 'cvp_root_pass_vault_sealed' => 'NULL',
					'cvp_sealed_key' => 'NULL', 'cvp_sealed_owner_user_id' => 'NULL',
					'cvp_content_sealed' => 'false', 'cvp_key_generation' => '0', 'cvp_root_access_offered' => 'false',
				);
				$sets = array();
				$held = array();
				foreach ($empty as $column => $value) {
					if ($has('cvp_customer_cloud_provisions', $column)) {
						$sets[] = $column . ' = ' . $value;
						$held[] = $column . ' IS DISTINCT FROM ' . $value;
					}
				}
				// The errors first: they are told from the state the next statement clears.
				if ($has('cvp_customer_cloud_provisions', 'cvp_error')) {
					$errors = $db->exec("UPDATE cvp_customer_cloud_provisions SET cvp_error = NULL
						WHERE cvp_error LIKE 'Root password NOT retired%' OR cvp_error LIKE 'Install password NOT retired%'
							OR cvp_error LIKE 'Not kept for the beta%'");
				}
				if ($sets) {
					$emptied = $db->exec('UPDATE cvp_customer_cloud_provisions SET ' . implode(', ', $sets)
						. ' WHERE ' . implode(' OR ', $held));
				}
			}
			if ($db->query("SELECT to_regclass('mgn_managed_nodes')")->fetchColumn() && $has('mgn_managed_nodes', 'mgn_agent_root_access')) {
				$db->exec("UPDATE mgn_managed_nodes SET mgn_agent_root_access = NULL WHERE mgn_agent_root_access IS NOT NULL");
			}
			$closed = 0;
			if ($db->query("SELECT to_regclass('inc_incident_records')")->fetchColumn()) {
				foreach (array('plane:break_glass_attention', 'plane:break_glass_no_holder') as $source) {
					foreach (new MultiIncidentRecord(array('source' => $source, 'status' => IncidentRecord::STATUS_OPEN)) as $incident) {
						$incident->set('inc_status', IncidentRecord::STATUS_CLOSED);
						$incident->set('inc_closed_time', gmdate('Y-m-d H:i:s'));
						$incident->save();
						$closed++;
					}
				}
			}
			error_log('sm_045: ' . (int)$emptied . ' provision row(s) emptied of a stored root password or its state, '
				. (int)$errors . ' stale error(s) cleared, ' . $closed . ' incident(s) closed.');
		},
	],
	[
		// The email that confirms a cancel names the end of the paid period and
		// no more, as the cancel question and Your Sites do: the days a site
		// runs past it are ours to give, not a term. A template its operator
		// has reworded no longer holds these two sentences and is left alone.
		// Idempotent.
		'id' => 'sm_046_cancel_email_names_the_period_only',
		'version' => '1.0.93',
		'up' => function($dbconnector) {
			$q = $dbconnector->get_db_link()->prepare("UPDATE emt_email_templates
				SET emt_body = replace(emt_body, ?, ?), emt_update_time = now()
				WHERE emt_name = 'hosting_cancel_scheduled' AND position(? IN emt_body) > 0");
			$new = "<li>Your site keeps running until *period_end*, the end of what you have paid for, then it is shut down.</li>";
			$reworded = 0;
			// A template saved in the admin editor holds CRLF line ends.
			foreach (array("\n", "\r\n") as $eol) {
				$old = '<li>Your site keeps running until *period_end*, the end of what you have paid for.</li>' . $eol
					. '<li>After that it stays up for *grace_days* more days, then it is shut down.</li>';
				$q->execute(array($old, $new, $old));
				$reworded += $q->rowCount();
			}
			error_log('sm_046: ' . $reworded . ' cancel email template(s) reworded.');
		},
	],
	[
		// A hosted site has backups only once its owner has a recovery key.
		// Three buyer emails promised them to every buyer; each now says what
		// is stored ({has_backups}, HostingBuyerNotices::due). A template its
		// operator has reworded no longer holds the sentence and is left alone.
		// Idempotent.
		'id' => 'sm_047_buyer_emails_promise_only_stored_backups',
		'version' => '1.0.95',
		'up' => function($dbconnector) {
			$q = $dbconnector->get_db_link()->prepare("UPDATE emt_email_templates
				SET emt_body = replace(emt_body, ?, ?), emt_update_time = now()
				WHERE emt_name = ? AND position(? IN emt_body) > 0 AND position('{has_backups}' IN emt_body) = 0");
			$reworded = 0;
			foreach (array(
				array('hosting_cancel_scheduled',
					'Its backups are kept for *shelf_days* days after the end, and can be restored with your recovery key.',
					'No backup of it is stored yet, and without one it cannot be restored. Download what you want to keep before then.'),
				array('hosting_grace_ended',
					'Its backups are kept until *shelf_ends*.',
					'No backup of it is stored. Download what you want to keep before *grace_ends*.'),
				array('hosting_shut_down',
					'Its backups are kept until *shelf_ends* and can be restored with your recovery key. To bring the site back, write to us before then.',
					'No backup of it is stored. If you want anything from it, write to us now.'),
			) as list($name, $stored, $none)) {
				$q->execute(array($stored, '{has_backups}' . $stored . '{end}{~has_backups}' . $none . '{end}', $name, $stored));
				$reworded += $q->rowCount();
			}
			error_log('sm_047: ' . $reworded . ' buyer email template(s) say what is stored of a site.');
		},
	],
	[
		// The reminder to a buyer whose site has no backup recovery key, so
		// none of its backups run (HostingBuyerNotices 'recovery_key').
		'id' => 'sm_048_hosting_recovery_key_template',
		'version' => '1.0.100',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$insert = $dblink->prepare("INSERT INTO emt_email_templates (emt_name, emt_type, emt_subject, emt_body, emt_create_time, emt_update_time)
				SELECT ?, 2, ?, ?, now(), now()
				WHERE NOT EXISTS (SELECT 1 FROM emt_email_templates WHERE emt_name = ?)");
			$insert->execute(array('hosting_recovery_key', '*domain* has no backups yet: it needs your recovery key',
				'<p>Hi *buyer_name*,</p>
<p><strong>*domain*</strong> has no recovery key yet, so nothing on it is being backed up. Every backup is locked with that key, so only you can open it and only you can make it.</p>
<p><a href="*backups_url*">Create your recovery key</a> on your site\'s Backups page. Backups start on their own after that.</p>
<p>If you have just created it, there is nothing more to do.</p>
{support_email}<p>Stuck? Write to <a href="mailto:*support_email*">*support_email*</a>.</p>{end}', 'hosting_recovery_key'));
		},
	],
	[
		// The keys of connected sites reached whatever their account may do;
		// they reach the actions a site calls (ServicesConnect::KEY_ACTIONS).
		// Only a key ServicesConnect made: its name, and a tenant row on it.
		'id' => 'sm_049_scope_connected_site_keys',
		'version' => '1.0.108',
		'up' => function($dbconnector) {
			$q = $dbconnector->get_db_link()->prepare("UPDATE apk_api_keys SET apk_scope = ?
				WHERE apk_name = ? AND apk_type = ? AND COALESCE(TRIM(apk_scope), '') = ''
				  AND EXISTS (SELECT 1 FROM svt_service_tenants WHERE svt_apk_api_key_id = apk_api_key_id)");
			$q->execute(array(implode(',', ServicesConnect::KEY_ACTIONS), ServicesConnect::KEY_NAME, ApiKey::TYPE_MACHINE));
			echo 'sm_049: ' . $q->rowCount() . " key(s) of connected sites reach only the actions a site calls.\n";
			return true;
		},
	],
];
