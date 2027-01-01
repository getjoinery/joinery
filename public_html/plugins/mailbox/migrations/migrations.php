<?php
/**
 * Inbound Email Plugin Migrations
 *
 * Tables and columns are created automatically from data class field
 * specifications. Admin menus are managed declaratively via plugin.json
 * adminMenu. Default settings are managed declaratively via plugin.json
 * settings.
 *
 * The only thing the auto-updater does NOT handle is non-unique indexes, so
 * the Mailbox Reader's thread-key index is created here (same pattern as the
 * server_manager plugin's index migration).
 *
 * @version 1.37.0 - iem_020_right_stopped_lowerings: a message a stopped lowering left half open says so, and one
 *                   whose row still names the sealed copy names the opened one
 * @version 1.36.0 - rcl_001, rcl_002 and rcl_003 run on a site whose run table is missing or older: a fresh install
 *                  (no table) and an upgrade from before rcl_001 or rcl_002 (renamed table, columns added empty)
 * @version 1.35.0 - rcl_003_runs_move_to_server_rollouts: the relay's run records move to the server rollout core
 *                  (specs/server_rollouts.md D2)
 * @version 1.34.0 - rcl_002_run_names_its_identity: each relay's newest finished run names the identity the relay
 *                   holds, so an owner's relay-change popup finds the site's account of it
 * @version 1.33.0 - ifd_001_confirm_existing_destinations: every destination that forwards today is
 *                   recorded confirmed, so forwarding confirmation asks only new ones
 * @version 1.32.0 - ied_003_private_with_addons: mail's top level becomes Private plus the
 *                   relay-sealing and sending-lock add-ons
 * @version 1.31.1 - imi_002 logs one line on every node it runs on, including one where it
 *                   found nothing or the table is absent
 * @version 1.31.0 - imi_002_reclaim_search_index_files: delete every File the search index left behind
 * @version 1.30.0 - ief_001_inbound_email_filter_prefix: fil_inbound_email_filters -> ief_inbound_email_filters
 * @version 1.29.0 - rcl_001_relay_cloud_provision_prefix: rcp_relay_cloud_provisions -> rcl_relay_cloud_provisions
 * @version 1.28.0
 */
return [
	[
		'id' => 'iem_001_thread_key_index',
		'version' => '1.9.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			// Threads are grouped by iem_thread_key within a mailbox scope; the
			// reader queries it on every list/thread fetch.
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS iem_thread_key_idx
				 ON iem_inbound_email_messages (iem_thread_key)"
			);
		},
	],

	[
		'id' => 'iem_002_state_columns_not_null',
		'version' => '1.9.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			// The auto-updater adds bool columns but defers DEFAULT/NOT NULL to
			// its --upgrade pass; finalize them here so newly-stored mail and
			// existing rows are never NULL (NULL would break unread counting).
			$dblink->exec("UPDATE iem_inbound_email_messages SET iem_is_read = false WHERE iem_is_read IS NULL");
			$dblink->exec("UPDATE iem_inbound_email_messages SET iem_is_starred = false WHERE iem_is_starred IS NULL");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_is_read SET DEFAULT false");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_is_starred SET DEFAULT false");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_is_read SET NOT NULL");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_is_starred SET NOT NULL");
		},
	],

	[
		// Every pre-existing iem_dkim_result was produced by the now-removed
		// hand-rolled verifier, which false-failed legitimate mail. Reset them
		// to 'unverified' so old rows are honest rather than confidently wrong.
		// The new iem_spf_result/iem_dmarc_result/iem_auth_source columns are
		// backfilled by their ADD COLUMN DEFAULTs (unverified/unverified/none),
		// so only iem_dkim_result needs this flip. Scoped to non-milter rows so
		// it never clobbers a genuine milter-stamped verdict.
		'id' => 'iem_003_reset_handrolled_dkim_verdicts',
		'version' => '1.10.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec(
				"UPDATE iem_inbound_email_messages
				 SET iem_dkim_result = 'unverified'
				 WHERE iem_auth_source IS DISTINCT FROM 'milter'"
			);
		},
	],

	[
		// Plugin-table sync adds new columns WITHOUT their field_specifications
		// DEFAULT (the same gap iem_002 finalizes for the bool columns) and does
		// not widen an existing column's type. So set the verdict-column defaults
		// here, backfill the existing NULL rows to honest 'unverified'/'none',
		// and widen iem_dkim_result to match the data class.
		'id' => 'iem_004_verdict_column_defaults',
		'version' => '1.10.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_spf_result   SET DEFAULT 'unverified'");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_dmarc_result SET DEFAULT 'unverified'");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_auth_source  SET DEFAULT 'none'");
			$dblink->exec("UPDATE iem_inbound_email_messages SET iem_spf_result   = 'unverified' WHERE iem_spf_result   IS NULL");
			$dblink->exec("UPDATE iem_inbound_email_messages SET iem_dmarc_result = 'unverified' WHERE iem_dmarc_result IS NULL");
			$dblink->exec("UPDATE iem_inbound_email_messages SET iem_auth_source  = 'none'       WHERE iem_auth_source  IS NULL");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_dkim_result TYPE varchar(16)");
		},
	],

	[
		// Two-way IMAP sync hot paths (specs/two_way_imap_sync.md). The auto-updater
		// does not create non-unique indexes, so add the per-cycle lookup indexes
		// here: VANISHED correlation by (folder, uid), the folder-membership
		// subquery by folder, and the iem_ locator lookup by (account, folder, uid).
		'id' => 'iem_005_two_way_sync_indexes',
		'version' => '1.11.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			// imf_ is a retired table (converted away by iem_009); on a fresh
			// install it never exists, so its indexes are skipped — they died
			// with the table anyway.
			$hasImf = $dblink->query("SELECT to_regclass('public.imf_inbound_message_folders')")->fetchColumn();
			if ($hasImf) {
				$dblink->exec(
					"CREATE INDEX IF NOT EXISTS imf_folder_uid_idx
					 ON imf_inbound_message_folders (imf_iif_inbound_imap_folder_id, imf_imap_uid)"
				);
				$dblink->exec(
					"CREATE INDEX IF NOT EXISTS imf_message_idx
					 ON imf_inbound_message_folders (imf_iem_inbound_email_message_id)"
				);
			}
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS iem_imap_locator_idx
				 ON iem_inbound_email_messages
				 (iem_iia_inbound_imap_account_id, iem_imap_folder, iem_imap_uid)"
			);
		},
	],

	[
		// Sync is gated on CONDSTORE (QRESYNC implies it, but Gmail has CONDSTORE
		// without QRESYNC). Backfill the new gate from the prior QRESYNC flag so a
		// feed already detected as QRESYNC-capable stays sync-capable without a
		// re-poll; CONDSTORE-only feeds (Gmail) pick it up on the next connect/Test.
		'id' => 'iia_001_backfill_condstore_from_qresync',
		'version' => '1.11.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec(
				"UPDATE iia_inbound_imap_accounts
				 SET iia_supports_condstore = true
				 WHERE iia_supports_qresync = true"
			);
		},
	],

	[
		// The plugin-table sync adds bool columns without finalizing DEFAULT/NOT NULL
		// (same gap iem_002 handles). Finalize iif_pending_remote_create so existing
		// rows (which already exist on the source) read false, not NULL.
		'id' => 'iif_001_pending_create_not_null',
		'version' => '1.11.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("UPDATE iif_inbound_imap_folders SET iif_pending_remote_create = false WHERE iif_pending_remote_create IS NULL");
			$dblink->exec("ALTER TABLE iif_inbound_imap_folders ALTER COLUMN iif_pending_remote_create SET DEFAULT false");
			$dblink->exec("ALTER TABLE iif_inbound_imap_folders ALTER COLUMN iif_pending_remote_create SET NOT NULL");
		},
	],

	[
		// Raw-message storage descriptor (specs/inbound_raw_message_storage.md).
		// Plugin-table sync adds the new iem_raw_* columns WITHOUT their
		// field_specifications DEFAULT (the gap iem_002/iif_001 finalize), so set
		// the defaults and backfill any NULLs here. Then correct the
		// reference-backed IMAP rows: they were written before the descriptor
		// existed and sit on the 'inline' default, but their raw is 'remote'
		// (re-fetched from the mailbox). MUST land before the driver-flag dispatch
		// goes live, or existing IMAP attachments/forwards route to the empty-raw
		// branch. Idempotent. Mirrors the iia_001/iem_003 pattern.
		'id' => 'iem_006_backfill_imap_remote_driver',
		'version' => '1.16.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_raw_storage_driver SET DEFAULT 'inline'");
			$dblink->exec("ALTER TABLE iem_inbound_email_messages ALTER COLUMN iem_raw_sync_failed_count SET DEFAULT 0");
			$dblink->exec("UPDATE iem_inbound_email_messages SET iem_raw_storage_driver = 'inline' WHERE iem_raw_storage_driver IS NULL");
			$dblink->exec("UPDATE iem_inbound_email_messages SET iem_raw_sync_failed_count = 0 WHERE iem_raw_sync_failed_count IS NULL");
			$dblink->exec(
				"UPDATE iem_inbound_email_messages
				 SET iem_raw_storage_driver = 'remote'
				 WHERE iem_iia_inbound_imap_account_id IS NOT NULL
				   AND iem_raw_storage_driver = 'inline'"
			);
		},
	],

	[
		// Full-text search index for the Mailbox Reader (specs/inbound_email_fulltext_search.md).
		// The auto-updater does not create non-unique indexes, so the GIN index over
		// the canonical search expression is created here. The expression MUST stay
		// byte-identical to the one MailboxService::listThreads() filters on, or the
		// planner will not use the index.
		'id' => 'iem_007_fulltext_search_index',
		'version' => '1.19.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS iem_fulltext_idx
				 ON iem_inbound_email_messages
				 USING GIN (to_tsvector('english',
						coalesce(iem_sender, '')      || ' ' ||
						coalesce(iem_subject, '')     || ' ' ||
						coalesce(iem_body_plain, '')  || ' ' ||
						coalesce(iem_body_html, '')))"
			);
		},
	],

	[
		// Labels-on-Groups hot paths (specs/inbound_email_labels.md). The auto-updater
		// does not create non-unique indexes, so add: the projection's VANISHED
		// correlation by (binding, uid) and its by-message lookup (replacing the old
		// imf_ indexes), plus the "labels of a message" lookup on the core membership
		// join. The imf_ indexes are dropped with the imf_ table by the conversion below.
		'id' => 'iem_008_label_group_indexes',
		'version' => '1.20.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			// ifm_ is a retired table (dropped by iem_010); on a fresh install
			// it never exists, so its indexes are skipped — they died with the
			// table anyway.
			$hasIfm = $dblink->query("SELECT to_regclass('public.ifm_imap_folder_membership')")->fetchColumn();
			if ($hasIfm) {
				$dblink->exec(
					"CREATE INDEX IF NOT EXISTS ifm_folder_uid_idx
					 ON ifm_imap_folder_membership (ifm_iif_inbound_imap_folder_id, ifm_imap_uid)"
				);
				$dblink->exec(
					"CREATE INDEX IF NOT EXISTS ifm_message_idx
					 ON ifm_imap_folder_membership (ifm_iem_inbound_email_message_id)"
				);
			}
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS grm_foreign_key_idx
				 ON grm_group_members (grm_foreign_key_id)"
			);
		},
	],

	[
		// One-time conversion of IMAP folders + imf_ membership into the labels-on-
		// Groups model (specs/inbound_email_labels.md). Runs once against the one
		// database (the plugin is not distributed). Idempotent — find-or-create and
		// upserts throughout — so a re-run is a no-op.
		//
		//   1. Bind every folder to its Group: a custom folder to a user-facing
		//      inbound_label group (shared by name = the merge), a special-use folder
		//      to a hidden inbound_imap_role group, the \All coverage folder to none.
		//   2. Convert each imf_ row into a grm_group_members row (membership = the
		//      truth, for present_local) and an ifm_ projection row (the shadow +
		//      UID, for present_base). Then drop the retired imf_ table + its indexes.
		//   3. Repoint each filter's label action from the old iif folder id to the
		//      folder's bound group id.
		'id' => 'iem_009_convert_folders_to_label_groups',
		'version' => '1.20.0',
		'up' => function($dbconnector) {
			// Historical no-op. The conversion this migration performed ran
			// against the imf_-era schema, and its machinery (the
			// ImapFolderMembership class, InboundImapFolder::ensureGroup) no
			// longer exists in the codebase — the Groups-based model it
			// converted INTO was itself retired by iem_010. Every database
			// that held imf_-era state has already applied it (tracked in
			// plm_plugin_migrations); a fresh install has nothing to convert.
			// Recorded as applied so the history stays linear.
		},
	],

	[
		// One-time forward conversion from the Groups-based labels (the prior iteration)
		// to the dedicated ilb_/ilm_ model (specs/inbound_email_labels.md). Runs once
		// against the one database (the plugin is not distributed). Standard labels are
		// columns; only custom labels become rows, so role/standard memberships are
		// discarded — their state already lives in iem_ columns. Guarded on the legacy
		// iif_grp_group_id column so a re-run after the drop is a no-op.
		//
		//   1. Create an ilb_ label per genuine custom inbound_label Group (by name),
		//      skipping the Gmail system folders that leaked in as custom ([Gmail]/Starred
		//      is already iem_is_starred; [Gmail]/Important is dropped).
		//   2. Repoint each folder: a custom folder to its label, special-use/coverage to NULL.
		//   3. Convert each custom-label grm membership into one ilm_ row (present_local),
		//      folding the matching ifm_ shadow (present_base + UID + binding) inline.
		//   4. Repoint each filter's label action to the new label id, drop the old column.
		//   5/6. Drop the ifm_ table, the inbound_label/inbound_imap_role groups + their
		//      memberships, and the legacy iif_grp_group_id column.
		'id' => 'iem_010_convert_groups_to_dedicated_labels',
		'version' => '1.21.0',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));
			$dblink = $dbconnector->get_db_link();
			$pgbool = function($v) { return ($v === true || $v === 't' || $v === '1' || $v === 1); };

			// Guard: only run while the legacy binding column still exists.
			$hasIifGroup = $dblink->query(
				"SELECT 1 FROM information_schema.columns
				 WHERE table_name = 'iif_inbound_imap_folders' AND column_name = 'iif_grp_group_id'")->fetchColumn();
			if (!$hasIifGroup) {
				return;
			}

			// 1. ilb_ label per custom inbound_label group, skipping the Gmail system leftovers.
			$skip = array('[gmail]/starred', '[gmail]/important');
			$groupLabel = array(); // grp id => ilb id
			$groups = $dblink->query(
				"SELECT grp_group_id, grp_name FROM grp_groups
				 WHERE grp_category = 'inbound_label' AND grp_delete_time IS NULL")->fetchAll(PDO::FETCH_ASSOC);
			foreach ($groups as $g) {
				if (in_array(strtolower(trim((string)$g['grp_name'])), $skip, true)) {
					continue;
				}
				// The site-wide label of that name, as labels were then (ilb_name);
				// ilb_001 later gives each label its mailbox.
				$name = substr(trim((string)$g['grp_name']), 0, 255);
				if ($name === '') {
					continue;
				}
				$find = $dblink->prepare("SELECT ilb_inbound_email_label_id FROM ilb_inbound_email_labels
					WHERE ilb_name = ? AND ilb_delete_time IS NULL LIMIT 1");
				$find->execute(array($name));
				$lid = $find->fetchColumn();
				if (!$lid) {
					$ins = $dblink->prepare("INSERT INTO ilb_inbound_email_labels (ilb_name, ilb_create_time)
						VALUES (?, now()) RETURNING ilb_inbound_email_label_id");
					$ins->execute(array($name));
					$lid = $ins->fetchColumn();
				}
				if ($lid) {
					$groupLabel[intval($g['grp_group_id'])] = intval($lid);
				}
			}

			// 2. Repoint folder bindings: custom folder -> its label; special-use/coverage -> NULL.
			$updFolder = $dblink->prepare(
				"UPDATE iif_inbound_imap_folders SET iif_ilb_inbound_email_label_id = ?
				 WHERE iif_inbound_imap_folder_id = ?");
			$folders = $dblink->query(
				"SELECT iif_inbound_imap_folder_id AS id, iif_grp_group_id AS gid
				 FROM iif_inbound_imap_folders")->fetchAll(PDO::FETCH_ASSOC);
			foreach ($folders as $f) {
				$gid = $f['gid'] !== null ? intval($f['gid']) : 0;
				$updFolder->execute(array($groupLabel[$gid] ?? null, intval($f['id'])));
			}

			// 3. Custom-label memberships -> ilm_ rows, folding the ifm_ shadow inline.
			$hasIfm = $dblink->query("SELECT to_regclass('public.ifm_imap_folder_membership')")->fetchColumn();
			$insIlm = $dblink->prepare(
				"INSERT INTO ilm_inbound_label_members
				   (ilm_iem_inbound_email_message_id, ilm_ilb_inbound_email_label_id, ilm_present_local,
				    ilm_present_base, ilm_iif_inbound_imap_folder_id, ilm_imap_uid, ilm_imap_uidvalidity,
				    ilm_create_time, ilm_update_time)
				 VALUES (?, ?, true, ?, ?, ?, ?, now(), now())");
			$bindFolder = $dblink->prepare(
				"SELECT iif_inbound_imap_folder_id FROM iif_inbound_imap_folders
				 WHERE iif_grp_group_id = ? AND iif_iia_inbound_imap_account_id = ? LIMIT 1");
			$shadow = $dblink->prepare(
				"SELECT ifm_present_base AS base, ifm_imap_uid AS uid, ifm_imap_uidvalidity AS uidv
				 FROM ifm_imap_folder_membership
				 WHERE ifm_iem_inbound_email_message_id = ? AND ifm_iif_inbound_imap_folder_id = ? LIMIT 1");
			foreach ($groupLabel as $gid => $lid) {
				$members = $dblink->prepare(
					"SELECT gm.grm_foreign_key_id AS msg, m.iem_iia_inbound_imap_account_id AS feed
					 FROM grm_group_members gm
					 JOIN iem_inbound_email_messages m ON m.iem_inbound_email_message_id = gm.grm_foreign_key_id
					 WHERE gm.grm_grp_group_id = ?");
				$members->execute(array($gid));
				foreach ($members->fetchAll(PDO::FETCH_ASSOC) as $row) {
					$msg = intval($row['msg']);
					$feed = $row['feed'] !== null ? intval($row['feed']) : 0;
					$folderId = null; $base = false; $uid = null; $uidv = null;
					if ($feed) {
						$bindFolder->execute(array($gid, $feed));
						$fid = $bindFolder->fetchColumn();
						if ($fid) {
							$folderId = intval($fid);
							if ($hasIfm) {
								$shadow->execute(array($msg, $folderId));
								$s = $shadow->fetch(PDO::FETCH_ASSOC);
								if ($s) {
									$base = $pgbool($s['base']);
									$uid  = $s['uid']  !== null ? intval($s['uid'])  : null;
									$uidv = $s['uidv'] !== null ? intval($s['uidv']) : null;
								}
							}
						}
					}
					// Unbound (local label, or no bound folder on the feed) stays clean-local.
					if ($folderId === null) {
						$base = true;
					}
					$insIlm->execute(array($msg, $lid, $base ? 'true' : 'false', $folderId, $uid, $uidv));
				}
			}

			// 4. Repoint filter label actions, then drop the legacy column.
			$hasFilGroup = $dblink->query(
				"SELECT 1 FROM information_schema.columns
				 WHERE table_name = 'fil_inbound_email_filters' AND column_name = 'fil_action_grp_group_id'")->fetchColumn();
			if ($hasFilGroup) {
				$updFil = $dblink->prepare(
					"UPDATE fil_inbound_email_filters SET fil_action_ilb_inbound_email_label_id = ?
					 WHERE fil_inbound_email_filter_id = ?");
				$filters = $dblink->query(
					"SELECT fil_inbound_email_filter_id AS id, fil_action_grp_group_id AS gid
					 FROM fil_inbound_email_filters WHERE fil_action_grp_group_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
				foreach ($filters as $f) {
					$lid = $groupLabel[intval($f['gid'])] ?? null;
					if ($lid) {
						$updFil->execute(array($lid, intval($f['id'])));
					}
				}
				$dblink->exec("ALTER TABLE fil_inbound_email_filters DROP COLUMN IF EXISTS fil_action_grp_group_id");
			}

			// 5/6. Drop the retired shadow table, the inbound_label/inbound_imap_role groups
			//      + their memberships (role/standard state lives in columns or is dropped),
			//      and the legacy folder binding column.
			$dblink->exec("DROP TABLE IF EXISTS ifm_imap_folder_membership");
			$dblink->exec(
				"DELETE FROM grm_group_members WHERE grm_grp_group_id IN
				   (SELECT grp_group_id FROM grp_groups WHERE grp_category IN ('inbound_label', 'inbound_imap_role'))");
			$dblink->exec("DELETE FROM grp_groups WHERE grp_category IN ('inbound_label', 'inbound_imap_role')");
			$dblink->exec("ALTER TABLE iif_inbound_imap_folders DROP COLUMN IF EXISTS iif_grp_group_id");
		},
	],

	[
		// Dedicated-label hot paths (specs/inbound_email_labels.md). The auto-updater does
		// not create non-unique/partial indexes, so add: the partial dirty index that makes
		// the sync push O(dirty), the VANISHED correlation by (binding, uid), and the
		// by-message and by-label lookups.
		'id' => 'iem_011_label_member_indexes',
		'version' => '1.21.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS ilm_dirty_idx
				 ON ilm_inbound_label_members (ilm_iif_inbound_imap_folder_id)
				 WHERE ilm_present_local <> ilm_present_base"
			);
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS ilm_folder_uid_idx
				 ON ilm_inbound_label_members (ilm_iif_inbound_imap_folder_id, ilm_imap_uid)"
			);
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS ilm_message_idx
				 ON ilm_inbound_label_members (ilm_iem_inbound_email_message_id)"
			);
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS ilm_label_idx
				 ON ilm_inbound_label_members (ilm_ilb_inbound_email_label_id)"
			);
		},
	],

	[
		// Encryption at rest (specs/implemented/inbound_email_encryption_at_rest.md
		// § 6.1): iem_sender/iem_subject/iem_body_plain/iem_body_html hold
		// ciphertext once a mailbox owner holds a Sealed Vault, so the GIN
		// tsvector index scanning them is both useless (never matches a search
		// term) and a wasted-write cost on every ingest. Search moves to
		// MailboxIndex (a per-owner sealed FTS5 working copy). iem_007 itself is
		// left in place as history — a plain drop, not a rollback, so
		// update_database never recreates it.
		'id' => 'iem_012_drop_fulltext_gin_index',
		'version' => '1.30.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("DROP INDEX IF EXISTS iem_fulltext_idx");
		},
	],

	[
		// Sealing fix pack (specs/mailbox_sealing_fix_pack.md, Fix 2): sealed
		// state became a per-attachment fact (ima_is_sealed) instead of an
		// inference from the message's flags. Every file-backed attachment of an
		// already-sealed message was sealed by ingest under the old inference,
		// so stamp them; plaintext Files left by backfill on rows sealed AFTER
		// this fix land with the flag correctly false at write time.
		'id' => 'ima_001_stamp_sealed_attachment_flags',
		'version' => '1.31.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec(
				"UPDATE ima_inbound_message_attachments SET ima_is_sealed = true
				 WHERE ima_fil_file_id IS NOT NULL
				 AND ima_iem_inbound_email_message_id IN (
					SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
					WHERE iem_content_sealed = true)");
		},
	],

	[
		// Sealing fix pack (specs/mailbox_sealing_fix_pack.md, Fix 7): decryption
		// resolves the vault owner from the row itself (iem_sealed_owner_user_id,
		// written at seal time) so grant/alias changes can never strand sealed
		// mail. Populate existing sealed rows from the alias's current single
		// grantee — the same resolution their sealer used at the time.
		'id' => 'iem_013_populate_sealed_owner',
		'version' => '1.31.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$dblink->exec(
				"UPDATE iem_inbound_email_messages m
				 SET iem_sealed_owner_user_id = g.owner_id
				 FROM (
					SELECT ieg_iea_inbound_email_alias_id AS alias_id,
						   MIN(ieg_usr_user_id) AS owner_id
					FROM ieg_inbound_email_mailbox_grants
					GROUP BY ieg_iea_inbound_email_alias_id
					HAVING COUNT(*) = 1
				 ) g
				 WHERE m.iem_iea_inbound_email_alias_id = g.alias_id
				 AND m.iem_content_sealed = true
				 AND m.iem_sealed_owner_user_id IS NULL");
		},
	],

	[
		// Send-protection fix pack (specs/mailbox_send_protection_fix_pack.md,
		// Fix 8): the forwarding subdomain is strictly per-domain
		// (ied_forwarding_subdomain) — a server-wide value would rewrite one
		// tenant's SRS envelope onto another tenant's subdomain. The setting is
		// no longer declared in plugin.json; drop its seeded row.
		'id' => 'stg_001_drop_forwarding_subdomain_setting',
		'version' => '1.34.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$stmt = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$stmt->execute(array('mailbox_forwarding_subdomain'));
		},
	],

	[
		// Data-loss hardening (specs/mailbox_data_loss_fixes.md, Fix 1): the
		// retention purge is removed outright — it hard-deleted every stored
		// message older than mailbox_retention_days with no exemption, a
		// test-capture-era housekeeping behavior that is wrong for a real
		// archive. Drop its seeded setting and tombstone any scheduled-task
		// registration so the deleted task class can never be re-armed.
		'id' => 'stg_002_remove_retention_purge',
		'version' => '1.35.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$stmt = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			$stmt->execute(array('mailbox_retention_days'));
			$stmt = $dblink->prepare(
				"UPDATE sct_scheduled_tasks SET sct_delete_time = now()
				 WHERE sct_task_class = ? AND sct_delete_time IS NULL");
			$stmt->execute(array('PurgeOldMailboxMessages'));
		},
	],

	[
		// Data-loss hardening (specs/mailbox_data_loss_fixes.md, Fix 3): the
		// per-window store cap now defaults to 0 (disabled) and defers rather
		// than drops when set. Adopt the new default only on deployments still
		// on the old 500 default; a deliberately-customized cap is left alone.
		'id' => 'stg_003_disable_default_store_cap',
		'version' => '1.35.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$stmt = $dblink->prepare(
				"UPDATE stg_settings SET stg_value = '0'
				 WHERE stg_name = ? AND stg_value = '500'");
			$stmt->execute(array('mailbox_max_per_window'));
		},
	],

	[
		// The sealed search index covers every stored message, trashed ones
		// included (specs/mailbox_trash_folder.md § Change 2a). An index built
		// before that skipped trashed rows while its high-water mark advanced past
		// them, so those rows would never be revisited and restoring one could
		// never make it searchable again. Drop each persisted index and reset its
		// mark, so the next unlock rebuilds with full coverage — the index is a
		// disposable cache, entirely reconstructible from the message rows.
		'id' => 'imi_001_reset_index_for_full_coverage',
		'version' => '1.67.0',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxIndex.php'));
			$index = new MailboxIndex();
			$rows = $dbconnector->get_db_link()
				->query('SELECT imi_usr_user_id FROM imi_inbound_mailbox_search_index')
				->fetchAll(PDO::FETCH_COLUMN);
			foreach ($rows as $uid) {
				$index->purgePersisted(intval($uid));
			}
		},
	],

	[
		// Restore the full-text GIN index. iem_012 dropped it when the sealed
		// MailboxIndex arrived, but only a SEALED mailbox searches through that
		// index — every unsealed scope still runs the tsvector expression in
		// MailboxService, which was left doing a sequential scan over every body.
		//
		// Built from MailboxService::FULLTEXT_SQL rather than retyped, because the
		// index is only usable while the two expressions match byte for byte —
		// which is exactly how this one came to be silently unused before.
		'id' => 'iem_013_restore_fulltext_gin_index',
		'version' => '1.60.0',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php'));
			$dbconnector->get_db_link()->exec(
				"CREATE INDEX IF NOT EXISTS iem_fulltext_idx
				 ON iem_inbound_email_messages
				 USING GIN (" . MailboxService::FULLTEXT_SQL . ")");
		},
	],

	[
		// Carry the raised batch size to deployments that already hold a row.
		// Declared settings seed only where the name is MISSING, so a factory
		// default only ever reaches a fresh install — every site installed before
		// this kept importing 200 messages a pass, which is what made a large
		// import crawl.
		//
		// Only rows still sitting at the old factory value are touched. A number an
		// operator actually chose is left exactly as they left it.
		'id' => 'stg_004_raise_import_batch_size',
		'version' => '1.76.0',
		'up' => function($dbconnector) {
			$q = $dbconnector->get_db_link()->prepare(
				"UPDATE stg_settings SET stg_value = '1000'
				 WHERE stg_name = 'mailbox_import_batch_size' AND stg_value = '200'");
			$q->execute();
			echo $q->rowCount() > 0
				? "mailbox_import_batch_size raised from the old factory 200 to 1000.\n"
				: "mailbox_import_batch_size left alone (not at the old factory 200).\n";
		},
	],

	[
		// An IMAP feed's import history boolean becomes a three-way scope, so a
		// feed can reach back a fixed number of days instead of only
		// all-or-nothing. Every feed that was importing history is a 'full' feed.
		//
		// Lives HERE rather than in core migrations because iia_import_scope is a
		// plugin-table column: plugin sync creates it, and plugin migrations run
		// right after that sync — a core migration would run a step earlier and
		// fail on the missing column, halting the core migration loop.
		//
		// Runs before the deferred column-drop step of update_database, so the
		// boolean is still there to read. Idempotent, and a no-op once it is gone.
		'id' => 'iia_001_backfill_import_scope',
		'version' => '1.93.8',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			// Plugin-table sync adds new columns WITHOUT their
			// field_specifications DEFAULT (the same gap iem_002/iem_004 close),
			// so set the defaults, backfill the NULL rows, and finalize NOT NULL
			// on the scope column the data class declares.
			$dblink->exec("ALTER TABLE iia_inbound_imap_accounts ALTER COLUMN iia_import_scope SET DEFAULT 'future'");
			$dblink->exec("ALTER TABLE iia_inbound_imap_accounts ALTER COLUMN iia_import_days SET DEFAULT 30");
			$dblink->exec("UPDATE iia_inbound_imap_accounts SET iia_import_scope = 'future' WHERE iia_import_scope IS NULL");
			$dblink->exec("UPDATE iia_inbound_imap_accounts SET iia_import_days = 30 WHERE iia_import_days IS NULL");

			$has_bool = (int)$dblink->query(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'iia_inbound_imap_accounts'
				   AND column_name = 'iia_import_history'")->fetchColumn();
			if ($has_bool) {
				$q = $dblink->query(
					"UPDATE iia_inbound_imap_accounts SET iia_import_scope = 'full'
					 WHERE iia_import_history = true AND iia_import_scope IS DISTINCT FROM 'full'");
				echo "iia_inbound_imap_accounts: " . $q->rowCount() . " feed(s) recorded as full-history.\n";
			} else {
				echo "iia_import_history already dropped, nothing to carry over.\n";
			}

			$dblink->exec("ALTER TABLE iia_inbound_imap_accounts ALTER COLUMN iia_import_scope SET NOT NULL");
		},
	],

	[
		// Carry the old yes/no cloud consent onto the three-valued one.
		//
		// A boolean could not say "a vendor I have accepted, but not a general
		// cloud", which is a distinction an operator can reasonably want. The
		// new column holds the most permissive endpoint trust class this
		// domain's decrypted mail may reach, using the same three names an
		// endpoint uses for its own trust — so the sealed-egress gate is a
		// comparison rather than a translation.
		//
		// Mapping: false -> 'local' (it never left the box), true -> 'cloud'
		// (it could reach anywhere). Nothing lands on 'trusted', because nobody
		// has been asked that question yet and inventing an answer would be
		// widening a consent on their behalf.
		//
		// Plugin tables sync AFTER the core migration list runs, so on the first
		// pass the new column may not exist yet; a missing column here would
		// throw and halt the loop. The guard DEFERS (stays pending, nothing
		// recorded) rather than returning — a plain return would be recorded as
		// applied and the carry-over would never happen. The next
		// update_database pass runs it for real.
		'id' => 'ied_001_ai_processing_consent',
		'version' => '1.26.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			$has_new = (int)$dblink->query(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'ied_inbound_email_domains'
				   AND column_name = 'ied_ai_processing_consent'")->fetchColumn();
			if (!$has_new) {
				echo "ied_ai_processing_consent not present yet - deferred to the next update_database pass.\n";
				return 'defer';
			}

			// Plugin-table sync adds a new column without its
			// field_specifications DEFAULT, so set it before anything writes.
			$dblink->exec("ALTER TABLE ied_inbound_email_domains
			               ALTER COLUMN ied_ai_processing_consent SET DEFAULT 'local'");
			$dblink->exec("UPDATE ied_inbound_email_domains SET ied_ai_processing_consent = 'local'
			               WHERE ied_ai_processing_consent IS NULL OR ied_ai_processing_consent = ''");

			$has_old = (int)$dblink->query(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'ied_inbound_email_domains'
				   AND column_name = 'ied_ai_cloud_enabled'")->fetchColumn();
			if ($has_old) {
				$q = $dblink->query(
					"UPDATE ied_inbound_email_domains SET ied_ai_processing_consent = 'cloud'
					 WHERE ied_ai_cloud_enabled = true
					   AND ied_ai_processing_consent IS DISTINCT FROM 'cloud'");
				echo "ied_inbound_email_domains: " . $q->rowCount() . " domain(s) carried over as 'cloud'.\n";
			} else {
				echo "ied_ai_cloud_enabled already dropped, nothing to carry over.\n";
			}

			$dblink->exec("ALTER TABLE ied_inbound_email_domains
			               ALTER COLUMN ied_ai_processing_consent SET NOT NULL");
		},
	],

	[
		// Drop the retired yes/no cloud consent column once ied_001 has carried
		// its value onto the three-valued one. It is already out of the data
		// class, so nothing reads or writes it — but while the physical column
		// lingers, a future re-run of the carry-over could re-widen a consent an
		// operator has since tightened. Deferred until the new column is
		// finalized NOT NULL, which is ied_001's last statement — so this can
		// never destroy the old value before it has been carried over.
		'id' => 'ied_002_drop_retired_cloud_consent',
		'version' => '1.26.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();

			$has_old = (int)$dblink->query(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'ied_inbound_email_domains'
				   AND column_name = 'ied_ai_cloud_enabled'")->fetchColumn();
			if (!$has_old) {
				echo "ied_ai_cloud_enabled already gone, nothing to drop.\n";
				return;
			}

			$carried = (int)$dblink->query(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'ied_inbound_email_domains'
				   AND column_name = 'ied_ai_processing_consent' AND is_nullable = 'NO'")->fetchColumn();
			if (!$carried) {
				echo "ied_001 has not completed yet - deferred to the next update_database pass.\n";
				return 'defer';
			}

			$dblink->exec("ALTER TABLE ied_inbound_email_domains DROP COLUMN ied_ai_cloud_enabled");
			echo "ied_ai_cloud_enabled dropped.\n";
		},
	],

	[
		// A Direct signing identity minted for an IMAP-source domain (the Setup
		// tab's advanced run used to do this for gmail.com) claims an authority
		// the deployment does not have, flips the messenger's siteReady, and
		// dead-ends the operator on DNS records nobody can publish
		// (specs/imap_source_domain_boundaries.md § 4). The mint now refuses;
		// this removes any row minted before it did. Hard delete: the row is a
		// keypair nothing may ever verify against, not history worth keeping.
		'id' => 'jdi_001_drop_imap_source_identities',
		'version' => '1.96.0',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$count = $dblink->exec(
				"DELETE FROM jdi_direct_identities
				 WHERE jdi_domain IN (
					SELECT ied_domain FROM ied_inbound_email_domains
					WHERE ied_is_imap_source = true AND ied_delete_time IS NULL)"
			);
			echo ($count > 0)
				? "Removed $count Direct signing identity row(s) on IMAP-source domains.\n"
				: "No Direct signing identities on IMAP-source domains, nothing to remove.\n";
		},
	],

	[
		// Rebuild the full-text index with the capped expression. FULLTEXT_SQL
		// now left()-caps each column because the old uncapped expression made
		// any message whose text exceeded the 1 MiB tsvector limit UNSTORABLE —
		// the GIN index is evaluated on INSERT, so the insert itself failed
		// ("string is too long for tsvector"; three archive-import messages hit
		// this live on 2026-08-23). The index and the search WHERE must stay
		// byte-identical, so the old index has to go the moment the constant
		// changes; built from the constant, not retyped, as before.
		'id' => 'iem_014_cap_fulltext_index_input',
		'version' => '1.97.0',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php'));
			$dblink = $dbconnector->get_db_link();
			$dblink->exec("DROP INDEX IF EXISTS iem_fulltext_idx");
			$dblink->exec(
				"CREATE INDEX iem_fulltext_idx
				 ON iem_inbound_email_messages
				 USING GIN (" . MailboxService::FULLTEXT_SQL . ")");
			echo "Full-text index rebuilt with capped input.\n";
		},
	],

	[
		// Heal the self-addressed sends already stored twice
		// (specs/bugfix_self_addressed_send.md). A message sent to the mailbox
		// that composed it left the Sent copy AND the delivered copy as two rows
		// carrying one Message-ID, so the conversation showed it twice — once
		// tagged Sent, once reading as a reply to itself. Ingest now reconciles
		// the delivery onto the composer's row; this does the same for the pairs
		// that predate the fix.
		//
		// The composer's row is the survivor, matching every other place the
		// platform resolves this collision (ImapIngestor's composed-copy dedup,
		// PromotedRowRepair's duplicate retirement). It gains the delivery's
		// authentication verdicts where it still holds placeholders, and
		// iem_self_delivered so the Inbox keeps listing it.
		//
		// The delivered copy goes through permanent_delete(), not a DELETE: it
		// owns attachment Files and manifest rows that a one-level cascade cannot
		// reach. Read state is carried over first — a member who opened the
		// delivered copy has read this message.
		'id' => 'iem_015_reconcile_self_addressed_sends',
		'version' => '1.104.0',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
			$dblink = $dbconnector->get_db_link();

			// Pairs in ONE mailbox sharing ONE Message-ID: the composer's live row
			// and a live inbound delivery of it. Both halves must be live — a
			// trashed Sent copy means the delivery is the member's only copy.
			$pairs = $dblink->query(
				"SELECT o.iem_inbound_email_message_id AS composed_id,
				        i.iem_inbound_email_message_id AS delivered_id,
				        i.iem_is_read AS delivered_read,
				        i.iem_dkim_result, i.iem_spf_result, i.iem_dmarc_result, i.iem_auth_source
				   FROM iem_inbound_email_messages o
				   JOIN iem_inbound_email_messages i
				     ON i.iem_iea_inbound_email_alias_id = o.iem_iea_inbound_email_alias_id
				    AND i.iem_message_id_header = o.iem_message_id_header
				  WHERE o.iem_direction = 'outbound'
				    AND i.iem_direction = 'inbound'
				    AND o.iem_delete_time IS NULL
				    AND i.iem_delete_time IS NULL
				    AND o.iem_message_id_header IS NOT NULL
				    AND o.iem_iea_inbound_email_alias_id IS NOT NULL
				  ORDER BY o.iem_inbound_email_message_id")->fetchAll(PDO::FETCH_ASSOC);

			$healed = 0;
			$failed = 0;
			foreach ($pairs as $pair) {
				$composed_id = (int)$pair['composed_id'];
				$delivered_id = (int)$pair['delivered_id'];
				try {
					InboundEmailMessage::markSelfDelivered($composed_id, array(
						'dkim'   => $pair['iem_dkim_result'],
						'spf'    => $pair['iem_spf_result'],
						'dmarc'  => $pair['iem_dmarc_result'],
						'source' => $pair['iem_auth_source'],
					));
					if (!empty($pair['delivered_read']) && $pair['delivered_read'] !== 'f') {
						$dblink->prepare('UPDATE iem_inbound_email_messages SET iem_is_read = true
							 WHERE iem_inbound_email_message_id = ?')->execute(array($composed_id));
					}
					$delivered = new InboundEmailMessage($delivered_id, TRUE);
					if ($delivered->key) {
						$delivered->permanent_delete();
					}
					$healed++;
				} catch (Throwable $e) {
					// One unreclaimable pair must not strand the rest.
					$failed++;
					error_log('iem_015: failed to reconcile ' . $delivered_id
						. ' onto ' . $composed_id . ': ' . $e->getMessage());
				}
			}

			echo $healed > 0
				? "Reconciled $healed duplicated self-addressed send(s).\n"
				: "No duplicated self-addressed sends found.\n";
			if ($failed) {
				echo "$failed pair(s) failed - see the error log.\n";
			}
		},
	],
	[
		// The full-text index over the content columns was 3 GB of a 5 GB table
		// on a fully sealed mailbox: a sealed row's columns are ciphertext, which
		// no query ever matches, so indexing them only grew the index and taxed
		// every ingest and import. Partial on unsealed rows; the search adds the
		// same predicate (MailboxService::FULLTEXT_INDEX_PREDICATE) so the planner
		// keeps using it. Create the new index before dropping the old so a
		// search never runs without one in between.
		'id' => 'iem_016_fulltext_index_unsealed_only',
		'version' => '1.105.0',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php'));
			$dblink = $dbconnector->get_db_link();
			$dblink->exec(
				"CREATE INDEX IF NOT EXISTS iem_fulltext_unsealed_idx
				 ON iem_inbound_email_messages
				 USING GIN (" . MailboxService::FULLTEXT_SQL . ")
				 WHERE " . MailboxService::FULLTEXT_INDEX_PREDICATE);
			$dblink->exec("DROP INDEX IF EXISTS iem_fulltext_idx");
			echo "Full-text index rebuilt over unsealed rows only.\n";
		},
	],

	[
		// The relay's ssh era ended (specs/relay_without_a_shell.md): the plane
		// speaks only the pinned relay API, sent mail leaves through the
		// provider rather than a smarthost, and the WireGuard key the plane used
		// to hold for the relay is gone with it. Neither setting is declared
		// any more; drop the rows a deployment seeded before that.
		'id' => 'stg_003_drop_relay_ssh_era_settings',
		'version' => '1.113.2',
		'up' => function($dbconnector) {
			$dblink = $dbconnector->get_db_link();
			$stmt = $dblink->prepare("DELETE FROM stg_settings WHERE stg_name = ?");
			foreach (array('mailbox_relay_outbound_mode', 'mailbox_relay_wg_public_key') as $name) {
				$stmt->execute(array($name));
			}
		},
	],
	[
		// RelayCloudProvision takes a prefix of its own: rcp was shared with
		// joinery_ai's Recipe (specs/implemented/shared_prefix_relay_cloud_provision.md).
		// The plugin's additive pass has created rcl_relay_cloud_provisions
		// from the spec, empty, before this runs; this copies every row across
		// with its id (a run in flight keeps its state and its sealed values —
		// a locator is a declaration, not part of the ciphertext), carries
		// the sequence, drops the old table, and removes the old-locator rows
		// from the sealed-secret registry, which the seed re-creates under the
		// new names. Idempotent: no old table, nothing to do.
		'id' => 'rcl_001_relay_cloud_provision_prefix',
		'version' => '1.117.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$exists = function ($table) use ($db) {
				$q = $db->prepare("SELECT to_regclass(:t)");
				$q->execute(array(':t' => 'public.' . $table));
				return $q->fetchColumn() !== null;
			};
			if (!$exists('rcp_relay_cloud_provisions')) {
				return true;
			}
			if (!$exists('rcl_relay_cloud_provisions')) {
				// The runs' class is gone (they live in sro_server_rollouts, rcl_003),
				// so no schema pass makes the new table: the old one is renamed,
				// column by column, for rcl_003 to move.
				$db->exec("ALTER TABLE rcp_relay_cloud_provisions RENAME TO rcl_relay_cloud_provisions");
				foreach ($db->query("SELECT column_name FROM information_schema.columns
						WHERE table_name = 'rcl_relay_cloud_provisions' AND column_name LIKE 'rcp\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $old) {
					$db->exec('ALTER TABLE rcl_relay_cloud_provisions RENAME COLUMN "' . $old . '" TO "rcl_' . substr($old, 4) . '"');
				}
				$db->exec("DELETE FROM ssr_sealed_secret_registry WHERE ssr_locator LIKE 'rcp_relay_cloud_provisions.%'");
				return true;
			}
			$columns = array();
			foreach ($db->query("SELECT column_name FROM information_schema.columns
					WHERE table_name = 'rcl_relay_cloud_provisions' AND column_name IN (SELECT 'rcl_' || substr(column_name, 5)
						FROM information_schema.columns WHERE table_name = 'rcp_relay_cloud_provisions')")->fetchAll(PDO::FETCH_COLUMN) as $new) {
				$columns['rcp_' . substr($new, 4)] = $new;
			}
			$old_cols = implode(', ', array_keys($columns));
			$new_cols = implode(', ', array_values($columns));
			$copied = $db->exec(
				"INSERT INTO rcl_relay_cloud_provisions ({$new_cols})
				 SELECT {$old_cols} FROM rcp_relay_cloud_provisions
				  WHERE rcp_relay_cloud_provision_id NOT IN (SELECT rcl_relay_cloud_provision_id FROM rcl_relay_cloud_provisions)");
			$q = $db->query(
				"SELECT pg_get_expr(d.adbin, d.adrelid) FROM pg_attrdef d
				   JOIN pg_attribute a ON a.attrelid = d.adrelid AND a.attnum = d.adnum
				  WHERE d.adrelid = 'public.rcl_relay_cloud_provisions'::regclass AND a.attname = 'rcl_relay_cloud_provision_id'");
			if (!preg_match("/nextval\\('([^']+)'/", (string)$q->fetchColumn(), $m)) {
				throw new Exception('rcl_relay_cloud_provisions.rcl_relay_cloud_provision_id has no sequence default');
			}
			$db->exec(
				"SELECT setval('{$m[1]}',
							   GREATEST((SELECT coalesce(max(rcl_relay_cloud_provision_id), 0) FROM rcl_relay_cloud_provisions), 1),
							   (SELECT count(*) > 0 FROM rcl_relay_cloud_provisions))");
			$db->exec("DROP TABLE rcp_relay_cloud_provisions");
			$db->exec("DROP SEQUENCE IF EXISTS rcp_relay_cloud_provisions_rcp_relay_cloud_provision_id_seq");
			$db->exec("DELETE FROM ssr_sealed_secret_registry WHERE ssr_locator LIKE 'rcp_relay_cloud_provisions.%'");
			error_log("mailbox rcl_001_relay_cloud_provision_prefix: {$copied} provisions carried to rcl_relay_cloud_provisions, old table dropped");
			return true;
		},
	],
	[
		// InboundEmailFilter takes a prefix of its own: fil was shared with
		// core File (specs/implemented/shared_prefix_inbound_email_filter.md). The
		// plugin's additive pass has created ief_inbound_email_filters from
		// the spec, empty, before this runs; this copies every filter across
		// with its id, carries the sequence and drops the old table.
		// Idempotent: no old table, nothing to do.
		'id' => 'ief_001_inbound_email_filter_prefix',
		'version' => '1.118.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$exists = function ($table) use ($db) {
				$q = $db->prepare("SELECT to_regclass(:t)");
				$q->execute(array(':t' => 'public.' . $table));
				return $q->fetchColumn() !== null;
			};
			if (!$exists('fil_inbound_email_filters')) {
				return true;
			}
			if (!$exists('ief_inbound_email_filters')) {
				throw new Exception('ief_inbound_email_filters not yet created - run the schema pass first');
			}
			$columns = array();
			foreach (array_keys(InboundEmailFilter::$field_specifications) as $new) {
				$columns['fil_' . substr($new, 4)] = $new;
			}
			$old_cols = implode(', ', array_keys($columns));
			$new_cols = implode(', ', array_values($columns));
			$copied = $db->exec(
				"INSERT INTO ief_inbound_email_filters ({$new_cols})
				 SELECT {$old_cols} FROM fil_inbound_email_filters
				  WHERE fil_inbound_email_filter_id NOT IN (SELECT ief_inbound_email_filter_id FROM ief_inbound_email_filters)");
			$q = $db->query(
				"SELECT pg_get_expr(d.adbin, d.adrelid) FROM pg_attrdef d
				   JOIN pg_attribute a ON a.attrelid = d.adrelid AND a.attnum = d.adnum
				  WHERE d.adrelid = 'public.ief_inbound_email_filters'::regclass AND a.attname = 'ief_inbound_email_filter_id'");
			if (!preg_match("/nextval\\('([^']+)'/", (string)$q->fetchColumn(), $m)) {
				throw new Exception('ief_inbound_email_filters.ief_inbound_email_filter_id has no sequence default');
			}
			// Carry the OLD sequence's value, not max(id): ids above the highest
			// surviving row were issued and deleted, and a sequence is forward-only
			// (reissuing one could re-attach an orphan). The old sequence is read by
			// its name, which is not OWNED BY the column.
			$issued = (int)$db->query(
				"SELECT last_value FROM fil_inbound_email_filters_fil_inbound_email_filter_id_seq")->fetchColumn();
			$db->exec(
				"SELECT setval('{$m[1]}',
							   GREATEST({$issued}, (SELECT coalesce(max(ief_inbound_email_filter_id), 0) FROM ief_inbound_email_filters), 1),
							   (SELECT count(*) > 0 FROM ief_inbound_email_filters))");
			$db->exec("DROP TABLE fil_inbound_email_filters");
			$db->exec("DROP SEQUENCE IF EXISTS fil_inbound_email_filters_fil_inbound_email_filter_id_seq");
			error_log("mailbox ief_001_inbound_email_filter_prefix: {$copied} filters carried to ief_inbound_email_filters, old table dropped");
			return true;
		},
	],
	[
		// The persisted search index is one sealed file per owner under
		// cache/mailfts (specs/implemented/mailbox_search_index_blob_leak.md). Before that it
		// was a private File per persist, and on a node where the delete of the
		// previous one failed silently the copies accumulated until the disk
		// filled. Every File carrying the index source is a copy nothing reads:
		// delete each through File::permanent_delete() so the row, the blob and
		// the bytes go together, and log every outcome. Refused and logged
		// instead: a File a live bookkeeping row still names (an owner who has
		// not folded since the upgrade sheds it on their next fold) and a File
		// whose blob is referenced more than once. A refusal or a failure never
		// stops the upgrade. It always logs exactly one summary line, so every
		// node's upgrade output says what it reclaimed — found nothing and
		// table absent included.
		'id' => 'imi_002_reclaim_search_index_files',
		'version' => '1.119.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$exists = function ($table) use ($db) {
				$q = $db->prepare("SELECT to_regclass(:t)");
				$q->execute(array(':t' => 'public.' . $table));
				return $q->fetchColumn() !== null;
			};
			if (!$exists('imi_inbound_mailbox_search_index')) {
				error_log('mailbox imi_002_reclaim_search_index_files: search index table absent, nothing to reclaim');
				return true;
			}
			require_once(PathHelper::getIncludePath('data/files_class.php'));

			$named = array();
			$q = $db->query('SELECT imi_fil_file_id FROM imi_inbound_mailbox_search_index WHERE imi_fil_file_id IS NOT NULL');
			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
				$named[(int)$id] = true;
			}
			$q = $db->prepare(
				'SELECT f.fil_file_id, b.fbb_size_bytes, b.fbb_reference_count
				   FROM fil_files f
				   LEFT JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id
				  WHERE f.fil_source = ?
				  ORDER BY f.fil_file_id');
			$q->execute(array('mailbox_search_index'));
			$rows = $q->fetchAll(PDO::FETCH_ASSOC);
			if (!count($rows)) {
				error_log('mailbox imi_002_reclaim_search_index_files: 0 search-index File records found, nothing to reclaim');
				return true;
			}

			$deleted = 0; $bytes = 0; $skipped = 0; $failed = 0;
			foreach ($rows as $r) {
				$id = (int)$r['fil_file_id'];
				if (isset($named[$id])) {
					error_log("mailbox imi_002: File {$id} skipped - a live bookkeeping row still names it");
					$skipped++;
					continue;
				}
				if ((int)$r['fbb_reference_count'] > 1) {
					error_log("mailbox imi_002: File {$id} skipped - its blob is referenced more than once");
					$skipped++;
					continue;
				}
				try {
					$file = new File($id, TRUE);
					if ($file->key) {
						$file->permanent_delete();
					}
					$deleted++;
					$bytes += (int)$r['fbb_size_bytes'];
				} catch (Throwable $e) {
					error_log("mailbox imi_002: File {$id} FAILED: " . get_class($e) . ': ' . $e->getMessage());
					$failed++;
				}
			}
			error_log('mailbox imi_002_reclaim_search_index_files: ' . count($rows) . ' search-index File records found, '
				. "{$deleted} deleted (" . round($bytes / 1048576) . " MiB), {$skipped} skipped, {$failed} failed");
			return true;
		},
	],

	[
		// Mail folds to two levels plus add-ons (specs/implemented/protection_levels_fold.md).
		// A domain stored at the old top level is exactly "Private with relay
		// sealing and the sending lock", so it becomes that: the level to
		// 'private' and both add-on flags on. ied_is_protected_identity is left
		// as it is — whether the sending lock FINISHED is a fact, not a
		// translation. A domain already enforcing send protection records the
		// request too, so the two flags never disagree about an enforcing lock.
		// A mailbox-level 'fortress' (nothing writes one; the resolver reads it)
		// becomes 'private'. Until this runs, the model reads an unconverted row
		// as Private with both add-ons (InboundEmailDomain::is_unconverted()).
		//
		// Guards the tables AND every column it names: an inactive plugin keeps
		// a stale table that stops receiving columns. A missing add-on column
		// defers (this same pass may create it), so the conversion is never
		// recorded as done without having run. Idempotent: every UPDATE matches
		// only rows still needing it.
		'id' => 'ied_003_private_with_addons',
		'version' => '1.121.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$table_exists = function ($table) use ($db) {
				$q = $db->prepare("SELECT to_regclass(:t)");
				$q->execute(array(':t' => 'public.' . $table));
				return $q->fetchColumn() !== null;
			};
			$has_columns = function ($table, array $columns) use ($db) {
				$q = $db->prepare(
					"SELECT COUNT(*) FROM information_schema.columns
					 WHERE table_schema = 'public' AND table_name = ? AND column_name = ?");
				foreach ($columns as $column) {
					$q->execute(array($table, $column));
					if ((int)$q->fetchColumn() === 0) {
						return false;
					}
				}
				return true;
			};

			if (!$table_exists('ied_inbound_email_domains')) {
				echo "ied_003: ied_inbound_email_domains absent, nothing to convert.\n";
				return true;
			}
			if (!$has_columns('ied_inbound_email_domains', array('ied_security_level',
					'ied_relay_seals_to_owner', 'ied_send_lock_requested', 'ied_is_protected_identity'))) {
				echo "ied_003: the add-on columns are not on ied_inbound_email_domains yet - deferred to the next update_database pass.\n";
				return 'defer';
			}

			$domains = $db->exec(
				"UPDATE ied_inbound_email_domains
				    SET ied_security_level = 'private',
				        ied_relay_seals_to_owner = true
				  WHERE LOWER(TRIM(ied_security_level)) = 'fortress'");
			// The sending lock counts as asked for only where it is actually
			// enforcing; a domain that never finished it converts without one
			// (owner 2026-09-23) rather than showing it as unfinished.
			$locked = $db->exec(
				"UPDATE ied_inbound_email_domains
				    SET ied_send_lock_requested = true
				  WHERE ied_is_protected_identity = true
				    AND ied_send_lock_requested = false");

			$mailboxes = 0;
			if ($table_exists('iea_inbound_email_aliases')
					&& $has_columns('iea_inbound_email_aliases', array('iea_security_level'))) {
				$mailboxes = $db->exec(
					"UPDATE iea_inbound_email_aliases
					    SET iea_security_level = 'private'
					  WHERE LOWER(TRIM(iea_security_level)) = 'fortress'");
			}

			echo "ied_003: " . (int)$domains . " domain(s) converted to Private with Seal at the relay; " . (int)$locked . " enforcing domain(s) recorded the sending-lock "
				. "request; " . (int)$mailboxes . " mailbox level(s) converted to Private.\n";
			return true;
		},
	],
	[
		// A browser's search index over Fortress mail catches up by when each
		// message's search text was written (specs/client_custody_mail.md § R5,
		// MailboxDeviceSearch::entries()): the owner's rows in (time, id) order.
		// A composite index, which a data class cannot declare. Waits for the
		// column, which the plugin's additive pass creates.
		'id' => 'iem_017_search_written_time_index',
		'version' => '1.123.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$q = $db->prepare(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'iem_inbound_email_messages'
				   AND column_name IN ('iem_search_written_time', 'iem_sealed_owner_user_id')");
			$q->execute();
			if ((int)$q->fetchColumn() < 2) {
				echo "iem_017: iem_search_written_time is not on iem_inbound_email_messages yet - deferred to the next update_database pass.\n";
				return 'defer';
			}
			$db->exec(
				"CREATE INDEX IF NOT EXISTS iem_search_written_idx
				 ON iem_inbound_email_messages (iem_sealed_owner_user_id, iem_search_written_time, iem_inbound_email_message_id)
				 WHERE iem_search_written_time IS NOT NULL");
			echo "iem_017: index on the owner's search-text write times created.\n";
			return true;
		},
	],
	[
		// Fortress rows sealed before iem_search_written_time existed carry
		// search text and no stamp, so no browser's index would ever reach them
		// (specs/client_custody_mail.md § R5). Stamp each with when it arrived:
		// a browser's first build walks back from now and takes them in order.
		'id' => 'iem_018_stamp_existing_search_text',
		'version' => '1.123.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$q = $db->prepare(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'iem_inbound_email_messages'
				   AND column_name IN ('iem_search_written_time', 'iem_search_text', 'iem_create_time')");
			$q->execute();
			if ((int)$q->fetchColumn() < 3) {
				echo "iem_018: the search columns are not on iem_inbound_email_messages yet - deferred to the next update_database pass.\n";
				return 'defer';
			}
			$n = $db->exec(
				"UPDATE iem_inbound_email_messages
				    SET iem_search_written_time = COALESCE(iem_create_time, now() AT TIME ZONE 'UTC')
				  WHERE iem_search_written_time IS NULL
				    AND iem_search_text IS NOT NULL AND iem_search_text <> ''");
			echo "iem_018: " . (int)$n . " message(s) with search text stamped.\n";
			return true;
		},
	],
	[
		// Spam learning moves into core (spam_learning_in_core.md § Moving
		// to the new corpus). The redis corpus goes with redis; the corrections it
		// was taught from are on the rows (iem_spam_corrected_time). Each becomes
		// evidence (iem_train_verdict), and every learned marker is cleared, so
		// the learner re-teaches all of them into ibt_inbound_bayes_tokens: clear
		// rows on the next cron pass, sealed rows in their owner's window.
		// IMAP-polled rows are never taught. The rspamd controller setting has
		// no reader left and goes too.
		'id' => 'iem_019_spam_reteach_into_core',
		'version' => '1.126.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$q = $db->prepare(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'iem_inbound_email_messages'
				   AND column_name IN ('iem_train_verdict', 'iem_learned_tokenizer', 'iem_spam_corrected_time')");
			$q->execute();
			if ((int)$q->fetchColumn() < 3) {
				echo "iem_019: the spam learning columns are not on iem_inbound_email_messages yet - deferred to the next update_database pass.\n";
				return 'defer';
			}
			$evidence = $db->exec(
				"UPDATE iem_inbound_email_messages SET iem_train_verdict = iem_spam_verdict
				  WHERE iem_spam_corrected_time IS NOT NULL AND iem_spam_verdict IN ('spam', 'ham')
				    AND iem_direction = 'inbound' AND iem_iia_inbound_imap_account_id IS NULL
				    AND iem_train_verdict IS NULL");
			$cleared = $db->exec(
				"UPDATE iem_inbound_email_messages SET iem_learned_verdict = NULL, iem_learned_tokenizer = NULL
				  WHERE iem_learned_verdict IS NOT NULL");
			$db->exec("DELETE FROM stg_settings WHERE stg_name = 'mailbox_rspamd_controller_url'");
			echo "iem_019: " . (int)$evidence . " correction(s) recorded as evidence; " . (int)$cleared
				. " learned marker(s) cleared for re-teaching into the in-core corpus.\n";
			return true;
		},
	],
	[
		// Forwarding confirmation (specs/relay_receive_only_forwarding.md, rule 4)
		// asks every NEW destination before anything is forwarded to it.
		// Destinations already forwarding keep working with no message: each is
		// recorded confirmed under the row its forwards ask — the mailbox's own,
		// the catch-all's (no mailbox), and for a filter's "Forward to" the
		// mailbox it belongs to, or every mailbox on the domain plus the
		// catch-all for a domain-wide filter.
		'id' => 'ifd_001_confirm_existing_destinations',
		'version' => '1.129.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$q = $db->prepare(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'ifd_inbound_forward_destinations'
				   AND column_name IN ('ifd_ied_inbound_email_domain_id', 'ifd_iea_inbound_email_alias_id',
				                       'ifd_destination', 'ifd_status', 'ifd_confirmed_time')");
			$q->execute();
			if ((int)$q->fetchColumn() < 5) {
				echo "ifd_001: ifd_inbound_forward_destinations is not created yet - deferred to the next update_database pass.\n";
				return 'defer';
			}
			$tables = $db->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public'
				AND table_name IN ('iea_inbound_email_aliases', 'ied_inbound_email_domains', 'ief_inbound_email_filters')");
			$tables->execute();
			if ((int)$tables->fetchColumn() < 3) {
				echo "ifd_001: the mailbox tables are absent - nothing forwards here.\n";
				return true;
			}

			$split = function ($list) {
				$out = array();
				foreach (preg_split('/[\s,]+/', strtolower(trim((string)$list))) as $d) {
					if ($d !== '' && filter_var($d, FILTER_VALIDATE_EMAIL)) {
						$out[] = $d;
					}
				}
				return array_unique($out);
			};
			$exists = $db->prepare('SELECT 1 FROM ifd_inbound_forward_destinations
				WHERE ifd_ied_inbound_email_domain_id = ? AND ifd_destination = ?
				  AND ifd_iea_inbound_email_alias_id IS NOT DISTINCT FROM ?::int8 AND ifd_delete_time IS NULL');
			$insert = $db->prepare("INSERT INTO ifd_inbound_forward_destinations
				(ifd_ied_inbound_email_domain_id, ifd_iea_inbound_email_alias_id, ifd_destination, ifd_status,
				 ifd_confirmed_time, ifd_request_count, ifd_create_time, ifd_update_time)
				VALUES (?, ?, ?, 'confirmed', now() AT TIME ZONE 'UTC', 0, now() AT TIME ZONE 'UTC', now() AT TIME ZONE 'UTC')");
			$added = 0;
			$confirm = function ($domain_id, $alias_id, $dest) use ($exists, $insert, &$added) {
				$exists->execute(array($domain_id, $dest, $alias_id));
				if ($exists->fetchColumn()) {
					return;
				}
				$insert->execute(array($domain_id, $alias_id, $dest));
				$added++;
			};

			$aliases = $db->query("SELECT iea_inbound_email_alias_id, iea_ied_inbound_email_domain_id, iea_destinations
				FROM iea_inbound_email_aliases WHERE iea_delete_time IS NULL
				  AND iea_delivery_mode IN ('forward', 'forward_and_store')");
			foreach ($aliases->fetchAll(PDO::FETCH_ASSOC) as $a) {
				foreach ($split($a['iea_destinations']) as $d) {
					$confirm((int)$a['iea_ied_inbound_email_domain_id'], (int)$a['iea_inbound_email_alias_id'], $d);
				}
			}

			$domains = $db->query("SELECT ied_inbound_email_domain_id, ied_catch_all_address FROM ied_inbound_email_domains
				WHERE ied_delete_time IS NULL AND COALESCE(ied_catch_all_mode, 'forward') = 'forward'
				  AND COALESCE(ied_catch_all_address, '') <> ''");
			foreach ($domains->fetchAll(PDO::FETCH_ASSOC) as $d) {
				foreach ($split($d['ied_catch_all_address']) as $dest) {
					$confirm((int)$d['ied_inbound_email_domain_id'], null, $dest);
				}
			}

			$mailboxes_of = $db->prepare('SELECT iea_inbound_email_alias_id FROM iea_inbound_email_aliases
				WHERE iea_ied_inbound_email_domain_id = ? AND iea_delete_time IS NULL');
			$filters = $db->query("SELECT ief_ied_inbound_email_domain_id, ief_iea_inbound_email_alias_id, ief_action_forward_to
				FROM ief_inbound_email_filters WHERE ief_delete_time IS NULL AND COALESCE(ief_action_forward_to, '') <> ''");
			foreach ($filters->fetchAll(PDO::FETCH_ASSOC) as $f) {
				$domain_id = (int)$f['ief_ied_inbound_email_domain_id'];
				$targets = array();
				if ($f['ief_iea_inbound_email_alias_id'] !== null) {
					$targets[] = (int)$f['ief_iea_inbound_email_alias_id'];
				} else {
					$targets[] = null;
					$mailboxes_of->execute(array($domain_id));
					foreach ($mailboxes_of->fetchAll(PDO::FETCH_COLUMN) as $aid) {
						$targets[] = (int)$aid;
					}
				}
				foreach ($split($f['ief_action_forward_to']) as $dest) {
					foreach ($targets as $alias_id) {
						$confirm($domain_id, $alias_id, $dest);
					}
				}
			}
			echo "ifd_001: " . $added . " existing forwarding destination(s) recorded confirmed.\n";
			return true;
		},
	],
	[
		// Offloaded mail records its file store and full key
		// (specs/storage_targets.md WP6). A raw offloaded before the file store
		// was a target row went to the first file store — the one the core
		// migration made from the old binding — under its folder, at
		// {folder}/{relative key}. Nothing in the bucket moves. Waits for the
		// columns and for that store; stamps only rows still unstamped.
		'id' => 'iem_019_raw_records_its_file_store',
		'version' => '1.136.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$q = $db->prepare(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'iem_inbound_email_messages'
				   AND column_name IN ('iem_raw_bkt_backup_target_id', 'iem_raw_remote_key')");
			$q->execute();
			if ((int)$q->fetchColumn() < 2) {
				echo "iem_019: the raw store columns are not on iem_inbound_email_messages yet - deferred to the next update_database pass.\n";
				return 'defer';
			}
			$unstamped = (int)$db->query("SELECT COUNT(*) FROM iem_inbound_email_messages
				WHERE iem_raw_storage_driver = 'cloud' AND iem_raw_bkt_backup_target_id IS NULL")->fetchColumn();
			if ($unstamped === 0) {
				echo "iem_019: no offloaded raw message to stamp.\n";
				return true;
			}
			$first = $db->query("SELECT bkt_backup_target_id FROM bkt_backup_targets
				WHERE bkt_purpose = 'files' ORDER BY bkt_backup_target_id ASC LIMIT 1")->fetchColumn();
			if (!$first) {
				echo "iem_019: " . $unstamped . " offloaded raw message(s) wait for the file store's target row - deferred.\n";
				return 'defer';
			}
			$target = new BackupTarget((int)$first, TRUE);
			$u = $db->prepare("UPDATE iem_inbound_email_messages
				SET iem_raw_bkt_backup_target_id = ?, iem_raw_remote_key = ? || '/' || iem_raw_storage_key
				WHERE iem_raw_storage_driver = 'cloud' AND iem_raw_bkt_backup_target_id IS NULL");
			$u->execute(array((int)$target->key, $target->prefix()));
			echo "iem_019: " . $u->rowCount() . " offloaded raw message(s) record their file store and key.\n";
			return true;
		},
	],
	[
		// A label belongs to one mailbox (mailbox_per_mailbox_labels.md).
		// Each label of the site-wide namespace gets its mailbox: the one its
		// messages, folder bindings and per-mailbox filters belong to. A label
		// used by several mailboxes is split — the mailbox with the most messages
		// keeps the row, every other gets its own label of the same name, and its
		// memberships, bindings and filters move to it. A label nothing uses is
		// deleted. Memberships on mail of no mailbox (catch-all) go, as do
		// domain-wide filters' labels, and references to labels that are gone are
		// cleared. Waits for the columns; only labels with no mailbox yet are
		// touched, so a second run changes nothing.
		'id' => 'ilb_001_labels_belong_to_a_mailbox',
		'version' => '1.141.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$cols = $db->query("SELECT column_name FROM information_schema.columns
				WHERE table_schema = 'public' AND table_name = 'ilb_inbound_email_labels'")->fetchAll(PDO::FETCH_COLUMN);
			if (!in_array('ilb_label_name', $cols, true) || !in_array('ilb_iea_inbound_email_alias_id', $cols, true)) {
				echo "ilb_001: the label's mailbox columns are not there yet - deferred to the next update_database pass.\n";
				return 'defer';
			}
			if (!in_array('ilb_name', $cols, true)) {
				echo "ilb_001: no labels of the site-wide namespace on this install.\n";
				return true;
			}

			// The plugin installer already holds a transaction around its migrations;
			// open one only when this run is not inside one, and leave a surrounding
			// one for its owner to commit or roll back.
			$ownTransaction = !$db->inTransaction();
			if ($ownTransaction) {
				$db->beginTransaction();
			}
			try {
				$labels = $db->query("SELECT ilb_inbound_email_label_id AS id, ilb_name AS name FROM ilb_inbound_email_labels
					WHERE ilb_iea_inbound_email_alias_id IS NULL AND ilb_delete_time IS NULL
					ORDER BY ilb_inbound_email_label_id")->fetchAll(PDO::FETCH_ASSOC);

				$members = $db->prepare("SELECT iem_iea_inbound_email_alias_id AS alias, COUNT(*) AS n
					FROM ilm_inbound_label_members JOIN iem_inbound_email_messages ON iem_inbound_email_message_id = ilm_iem_inbound_email_message_id
					WHERE ilm_ilb_inbound_email_label_id = ? AND iem_iea_inbound_email_alias_id IS NOT NULL
					GROUP BY iem_iea_inbound_email_alias_id");
				$bound = $db->prepare("SELECT DISTINCT iia_iea_inbound_email_alias_id FROM iif_inbound_imap_folders
					JOIN iia_inbound_imap_accounts ON iia_inbound_imap_account_id = iif_iia_inbound_imap_account_id
					WHERE iif_ilb_inbound_email_label_id = ? AND iia_iea_inbound_email_alias_id IS NOT NULL");
				$filtered = $db->prepare("SELECT DISTINCT ief_iea_inbound_email_alias_id FROM ief_inbound_email_filters
					WHERE ief_action_ilb_inbound_email_label_id = ? AND ief_iea_inbound_email_alias_id IS NOT NULL");
				$own = $db->prepare("UPDATE ilb_inbound_email_labels SET ilb_iea_inbound_email_alias_id = ?, ilb_label_name = ?
					WHERE ilb_inbound_email_label_id = ?");
				$existing = $db->prepare("SELECT ilb_inbound_email_label_id FROM ilb_inbound_email_labels
					WHERE ilb_iea_inbound_email_alias_id = ? AND ilb_label_name = ? AND ilb_delete_time IS NULL LIMIT 1");
				$copy = $db->prepare("INSERT INTO ilb_inbound_email_labels (ilb_iea_inbound_email_alias_id, ilb_label_name, ilb_create_time)
					VALUES (?, ?, now()) RETURNING ilb_inbound_email_label_id");
				$moveMembers = $db->prepare("UPDATE ilm_inbound_label_members SET ilm_ilb_inbound_email_label_id = ?
					WHERE ilm_ilb_inbound_email_label_id = ? AND ilm_iem_inbound_email_message_id IN
					  (SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_iea_inbound_email_alias_id = ?)");
				$moveBindings = $db->prepare("UPDATE iif_inbound_imap_folders SET iif_ilb_inbound_email_label_id = ?
					WHERE iif_ilb_inbound_email_label_id = ? AND iif_iia_inbound_imap_account_id IN
					  (SELECT iia_inbound_imap_account_id FROM iia_inbound_imap_accounts WHERE iia_iea_inbound_email_alias_id = ?)");
				$moveFilters = $db->prepare("UPDATE ief_inbound_email_filters SET ief_action_ilb_inbound_email_label_id = ?
					WHERE ief_action_ilb_inbound_email_label_id = ? AND ief_iea_inbound_email_alias_id = ?");
				$retire = $db->prepare("UPDATE ilb_inbound_email_labels SET ilb_delete_time = now() WHERE ilb_inbound_email_label_id = ?");

				$owned = 0; $split = 0; $unused = 0;
				foreach ($labels as $l) {
					$id = intval($l['id']);
					$name = substr(trim((string)$l['name']), 0, 255);
					$weight = array(); // alias => messages carrying the label
					$members->execute(array($id));
					foreach ($members->fetchAll(PDO::FETCH_ASSOC) as $r) {
						$weight[intval($r['alias'])] = intval($r['n']);
					}
					foreach (array($bound, $filtered) as $q) {
						$q->execute(array($id));
						foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $a) {
							$weight += array(intval($a) => 0);
						}
					}
					if (!$weight || $name === '') {
						$retire->execute(array($id));
						$unused++;
						continue;
					}
					// The keeper: most messages, then the lowest mailbox id.
					uksort($weight, function ($a, $b) use ($weight) {
						return ($weight[$b] <=> $weight[$a]) ?: ($a <=> $b);
					});
					$aliases = array_keys($weight);
					$keeper = array_shift($aliases);
					$own->execute(array($keeper, $name, $id));
					$owned++;
					foreach ($aliases as $alias) {
						$existing->execute(array($alias, $name));
						$new = $existing->fetchColumn();
						if (!$new) {
							$copy->execute(array($alias, $name));
							$new = $copy->fetchColumn();
						}
						$new = intval($new);
						$moveMembers->execute(array($new, $id, $alias));
						$moveBindings->execute(array($new, $id, $alias));
						$moveFilters->execute(array($new, $id, $alias));
						$split++;
					}
				}

				// What no mailbox can own.
				$catchall = $db->exec("DELETE FROM ilm_inbound_label_members WHERE ilm_iem_inbound_email_message_id IN
					(SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_iea_inbound_email_alias_id IS NULL)");
				$domainWide = $db->exec("UPDATE ief_inbound_email_filters SET ief_action_ilb_inbound_email_label_id = NULL
					WHERE ief_iea_inbound_email_alias_id IS NULL AND ief_action_ilb_inbound_email_label_id IS NOT NULL");
				$staleBindings = $db->exec("UPDATE iif_inbound_imap_folders SET iif_ilb_inbound_email_label_id = NULL
					WHERE iif_ilb_inbound_email_label_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM ilb_inbound_email_labels
					  WHERE ilb_inbound_email_label_id = iif_ilb_inbound_email_label_id AND ilb_delete_time IS NULL)");
				$staleFilters = $db->exec("UPDATE ief_inbound_email_filters SET ief_action_ilb_inbound_email_label_id = NULL
					WHERE ief_action_ilb_inbound_email_label_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM ilb_inbound_email_labels
					  WHERE ilb_inbound_email_label_id = ief_action_ilb_inbound_email_label_id AND ilb_delete_time IS NULL)");
				if ($ownTransaction) {
					$db->commit();
				}
			} catch (\Throwable $e) {
				if ($ownTransaction && $db->inTransaction()) {
					$db->rollBack();
				}
				throw $e;
			}
			echo "ilb_001: " . $owned . " label(s) given their mailbox, " . $split . " copy(ies) for other mailboxes, "
				. $unused . " unused label(s) deleted; cleared " . $catchall . " membership(s) on mail of no mailbox, "
				. $domainWide . " domain-wide filter label(s), " . $staleBindings . " folder binding(s) and "
				. $staleFilters . " filter label(s) to labels that are gone.\n";
			return true;
		},
	],
	[
		// imc_source has defaulted to 'manual' since the mailbox stopped filing
		// contacts by itself (2026-08-03, 'sent' and 'received' retired). A table
		// made before kept DEFAULT 'sent': the updater reports a string default
		// that differs and never rewrites it. Set it, and say how many contacts
		// the mailbox filed by itself before then, each still a contact.
		'id' => 'imc_001_source_defaults_to_manual',
		'version' => '1.144.1',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			if (!$db->query("SELECT to_regclass('imc_mailbox_contacts')")->fetchColumn()) {
				return true;
			}
			$db->exec("ALTER TABLE imc_mailbox_contacts ALTER COLUMN imc_source SET DEFAULT 'manual'");
			$filed = (int)$db->query("SELECT count(*) FROM imc_mailbox_contacts WHERE imc_source IN ('sent', 'received')")->fetchColumn();
			echo "imc_001: imc_source defaults to 'manual'. Contacts the mailbox filed by itself (source sent or received): $filed\n";
			return true;
		},
	],
	[
		// An archive import's counters were added up at the end of each batch, so
		// a batch that died part way left messages stored and uncounted, and the
		// run finished short with nothing failed (B68). The counters are now
		// recounted from the entries; recount every run once, and name each one
		// whose numbers move. 'never decided' on a finished run is a real gap.
		'id' => 'mir_001_recount_import_counters',
		'version' => '1.144.4',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			if (!$db->query("SELECT to_regclass('mir_mail_import_runs')")->fetchColumn()
					|| !$db->query("SELECT to_regclass('mie_mail_import_entries')")->fetchColumn()) {
				return true;
			}
			$runs = $db->query("SELECT mir_mail_import_run_id, mir_state, mir_total_entries, mir_processed
				FROM mir_mail_import_runs WHERE mir_state NOT IN ('queued', 'scanning') ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
			$moved = 0;
			foreach ($runs as $run) {
				$id = intval($run['mir_mail_import_run_id']);
				$c = MailImportRun::recount($id);
				if ($c['total'] - $c['pending'] === intval($run['mir_processed']) && $c['total'] === intval($run['mir_total_entries'])) {
					continue;
				}
				$moved++;
				echo "mir_001: run $id ({$run['mir_state']}): processed {$run['mir_processed']} -> " . ($c['total'] - $c['pending'])
					. " of {$run['mir_total_entries']} -> {$c['total']} (stored {$c['stored']}, already here {$c['dedup']},"
					. " failed {$c['failed']}, excluded {$c['skipped']}, never decided {$c['pending']})\n";
			}
			echo "mir_001: " . count($runs) . " import run(s) recounted from their entries, $moved changed.\n";
			return true;
		},
	],
	[
		// A part was called inline from its Content-Disposition, so a picture the
		// HTML shows but labels 'attachment' rendered broken, and a Content-ID the
		// HTML never shows was hidden from the attachment list (B5). Inline is now
		// what the body shows (InlineParts). Decide every unsealed row stored
		// before that, once; a sealed message's rows are decided in its owner's
		// window by InlineFlagBackfill, and a Fortress message's in the browser.
		'id' => 'inl_001_inline_flag_by_body',
		'version' => '1.144.29',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InlineParts.php'));
			$db = $dbconnector->get_db_link();
			if (!$db->query("SELECT to_regclass('ima_inbound_message_attachments')")->fetchColumn()
					|| !$db->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'ima_inbound_message_attachments'
						AND column_name = 'ima_inline_by_body'")->fetchColumn()) {
				echo "inl_001: the ima_inline_by_body column is not there yet; nothing decided.\n";
				return false;
			}
			$pick = $db->prepare("SELECT DISTINCT a.ima_iem_inbound_email_message_id
				FROM ima_inbound_message_attachments a
				JOIN iem_inbound_email_messages m ON m.iem_inbound_email_message_id = a.ima_iem_inbound_email_message_id
				WHERE a.ima_inline_by_body IS NULL AND m.iem_content_sealed IS NOT TRUE AND m.iem_sealed_owner_user_id IS NULL
				  AND a.ima_iem_inbound_email_message_id > ?
				ORDER BY 1 LIMIT 500");
			$body = $db->prepare('SELECT iem_body_html FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
			$rows = $db->prepare('SELECT ima_inbound_message_attachment_id AS id, ima_content_id AS cid, ima_is_inline AS inline
				FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ? AND ima_inline_by_body IS NULL');
			$set = $db->prepare('UPDATE ima_inbound_message_attachments SET ima_is_inline = ?, ima_inline_by_body = true
				WHERE ima_inbound_message_attachment_id = ?');
			$messages = 0; $decided = 0; $now_inline = 0; $now_listed = 0; $after = 0;
			do {
				$pick->execute(array($after));
				$ids = $pick->fetchAll(PDO::FETCH_COLUMN);
				foreach ($ids as $mid) {
					$after = intval($mid);
					$body->execute(array($after));
					$shown = InlineParts::referencedIds((string)$body->fetchColumn());
					$rows->execute(array($after));
					foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
						$inline = InlineParts::isInline((string)$r['cid'], $shown);
						$set->execute(array($inline ? 't' : 'f', intval($r['id'])));
						$decided++;
						if ($inline && !$r['inline']) { $now_inline++; }
						if (!$inline && $r['inline']) { $now_listed++; }
					}
					$messages++;
				}
			} while (count($ids) === 500);
			$sealed = (int)$db->query("SELECT count(*) FROM ima_inbound_message_attachments a
				JOIN iem_inbound_email_messages m ON m.iem_inbound_email_message_id = a.ima_iem_inbound_email_message_id
				WHERE a.ima_inline_by_body IS NULL AND coalesce(a.ima_content_id, '') <> '' AND m.iem_content_sealed = true")->fetchColumn();
			echo "inl_001: $decided attachment row(s) on $messages unsealed message(s) decided by their body: "
				. "$now_inline now shown inline, $now_listed now listed as attachments. "
				. "$sealed sealed row(s) with a Content-ID wait for their owner's unlock (InlineFlagBackfill).\n";
			return true;
		},
	],
	[
		// inl_001 skipped a message that names a sealed owner but whose body is
		// not sealed: a draft whose sealed key is held but whose From moved to a
		// standard mailbox (bootstrap 1.30). Its body is readable, and
		// InlineFlagBackfill takes only sealed bodies, so decide its rows here.
		'id' => 'inl_002_inline_flag_by_body_plaintext_held_key',
		'version' => '1.144.30',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InlineParts.php'));
			$db = $dbconnector->get_db_link();
			if (!$db->query("SELECT 1 FROM information_schema.columns WHERE table_name = 'ima_inbound_message_attachments'
					AND column_name = 'ima_inline_by_body'")->fetchColumn()) {
				echo "inl_002: the ima_inline_by_body column is not there yet; nothing decided.\n";
				return false;
			}
			$ids = $db->query("SELECT DISTINCT a.ima_iem_inbound_email_message_id
				FROM ima_inbound_message_attachments a
				JOIN iem_inbound_email_messages m ON m.iem_inbound_email_message_id = a.ima_iem_inbound_email_message_id
				WHERE a.ima_inline_by_body IS NULL AND m.iem_content_sealed IS NOT TRUE
				  AND m.iem_sealed_owner_user_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
			$body = $db->prepare('SELECT iem_body_html FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
			$rows = $db->prepare('SELECT ima_inbound_message_attachment_id AS id, ima_content_id AS cid
				FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ? AND ima_inline_by_body IS NULL');
			$set = $db->prepare('UPDATE ima_inbound_message_attachments SET ima_is_inline = ?, ima_inline_by_body = true
				WHERE ima_inbound_message_attachment_id = ?');
			$decided = 0;
			foreach ($ids as $mid) {
				$body->execute(array(intval($mid)));
				$shown = InlineParts::referencedIds((string)$body->fetchColumn());
				$rows->execute(array(intval($mid)));
				foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
					$set->execute(array(InlineParts::isInline((string)$r['cid'], $shown) ? 't' : 'f', intval($r['id'])));
					$decided++;
				}
			}
			echo "inl_002: $decided attachment row(s) on " . count($ids) . " plaintext message(s) with a held sealed key decided by their body.\n";
			return true;
		},
	],
	[
		// A Direct signing key kept the custody it was minted with, so a domain
		// raised to Private after its key was made still has a box-held key, and
		// one lowered from Private a vault-held one. Domain saves keep custody
		// from 1.146.10 on; this moves the keys that were already wrong. A
		// vault-held key waiting to go back to the box moves at its holder's
		// next open window (DirectSigningIdentity::ensureCustody()).
		'id' => 'jdi_002_direct_key_custody_follows_domain',
		'version' => '1.146.10',
		'up' => function($dbconnector) {
			require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectIdentity.php'));
			$db = $dbconnector->get_db_link();
			if (!$db->query("SELECT to_regclass('public.jdi_direct_identities') IS NOT NULL")->fetchColumn()) {
				echo "jdi_002: no Direct identities table; nothing to move.\n";
				return true;
			}
			$domains = $db->query("SELECT DISTINCT jdi_domain FROM jdi_direct_identities WHERE jdi_is_active = true")
				->fetchAll(PDO::FETCH_COLUMN);
			$moved = array();
			$failed = 0;
			foreach ($domains as $domain) {
				try {
					if (DirectSigningIdentity::ensureCustody((string)$domain) !== null) {
						$moved[] = $domain;
					}
				} catch (\Throwable $e) {
					$failed++;
					echo "jdi_002: could not move the key of $domain: " . $e->getMessage() . "\n";
				}
			}
			echo 'jdi_002: ' . count($domains) . ' domain(s) with a Direct key, ' . count($moved)
				. ' moved to the custody their level calls for (or replaced, when sealed to a vault that is gone)' . ($moved ? ' (' . implode(', ', $moved) . ')' : '') . ".\n";
			return $failed === 0;
		},
	],
	[
		// The run that gave each relay its current identity, for runs from before
		// runs recorded it (specs/relay_update_trust_step.md R6): a relay row's
		// newest finished run is the one whose birth wrote that row's identity.
		// Its done time is its last save.
		'id' => 'rcl_002_run_names_its_identity',
		'version' => '1.146.19',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			// A site installed after the runs moved to sro_server_rollouts
			// (rcl_003) never has this table: nothing to name.
			if ($db->query("SELECT to_regclass('public.rcl_relay_cloud_provisions')")->fetchColumn() === null) {
				return true;
			}
			$has = $db->query("SELECT COUNT(*) FROM information_schema.columns
				WHERE table_name = 'rcl_relay_cloud_provisions'
				AND column_name IN ('rcl_identity_public_key', 'rcl_done_time')")->fetchColumn();
			if (intval($has) !== 2) {
				// A table from before these columns: its class is gone, so they
				// never come. rcl_003 moves the runs without the identity.
				echo "rcl_002: the run table has no identity columns; nothing to name.\n";
				return true;
			}
			$n = $db->exec("UPDATE rcl_relay_cloud_provisions r
				SET rcl_identity_public_key = m.mrl_identity_public_key,
					rcl_done_time = COALESCE(r.rcl_done_time, r.rcl_update_time)
				FROM mrl_mailbox_relays m
				WHERE r.rcl_relay_cloud_provision_id = (
						SELECT MAX(x.rcl_relay_cloud_provision_id) FROM rcl_relay_cloud_provisions x
						WHERE x.rcl_mrl_mailbox_relay_id = m.mrl_mailbox_relay_id AND x.rcl_status = 'done')
					AND r.rcl_identity_public_key IS NULL
					AND COALESCE(m.mrl_identity_public_key, '') <> ''");
			echo 'rcl_002: ' . intval($n) . " relay run(s) now name the identity their relay holds.\n";
			return true;
		},
	],
	[
		// The relay's run records move to the server rollout core's table
		// (specs/server_rollouts.md D2, Q5 = a). Every row moves with its id,
		// dismissed ones too: the owner's relay-change popup shows a run's id,
		// who started it and when it finished. A run still in flight moves as
		// failed: its sealed values were sealed under the old table's locators
		// and its server was told the old routes, so it cannot go on; a server
		// it created is named in the reason. Each relay row then names the run
		// that gave it its identity. The sequence is set past the highest id,
		// the old table, its sealed-secret registry rows and its bundle copies
		// go. Idempotent: no old table, nothing to do.
		'id' => 'rcl_003_runs_move_to_server_rollouts',
		'version' => '1.147.0',
		'up' => function($dbconnector) {
			$db = $dbconnector->get_db_link();
			$exists = function ($table) use ($db) {
				$q = $db->prepare("SELECT to_regclass(:t)");
				$q->execute(array(':t' => 'public.' . $table));
				return $q->fetchColumn() !== null;
			};
			if (!$exists('rcl_relay_cloud_provisions')) {
				return true;
			}
			if (!$exists('sro_server_rollouts')) {
				throw new Exception('sro_server_rollouts not yet created - run the core schema pass first');
			}
			$has = $db->query("SELECT COUNT(*) FROM information_schema.columns
				WHERE table_name = 'mrl_mailbox_relays' AND column_name = 'mrl_sro_server_rollout_id'")->fetchColumn();
			if (intval($has) !== 1) {
				echo "rcl_003: mrl_sro_server_rollout_id is not there yet; not applied.\n";
				return false;
			}
			// A table from an older release may lack later columns (its class is
			// gone, so they never sync): each is added empty, so the move reads
			// every run alike.
			$present = $db->query("SELECT column_name FROM information_schema.columns
				WHERE table_name = 'rcl_relay_cloud_provisions'")->fetchAll(PDO::FETCH_COLUMN);
			foreach (array(
					'rcl_mfs_mailbox_fleet_shard_id' => 'int4', 'rcl_kind' => "varchar(10) DEFAULT 'provision'",
					'rcl_status' => 'varchar(20)', 'rcl_update_time' => 'timestamp', 'rcl_create_time' => 'timestamp',
					'rcl_mail_hostname' => 'varchar(255)', 'rcl_mrl_mailbox_relay_id' => 'int4', 'rcl_provider' => 'varchar(20)',
					'rcl_region' => 'varchar(64)', 'rcl_instance_type' => 'varchar(64)', 'rcl_instance_id' => 'varchar(64)',
					'rcl_instance_ip' => 'varchar(64)', 'rcl_instance_ipv6' => 'varchar(64)',
					'rcl_run_token_spent' => 'bool DEFAULT false', 'rcl_bundle_sha256' => 'varchar(64)',
					'rcl_agent_sha256' => 'varchar(64)', 'rcl_error' => 'text', 'rcl_usr_user_id_started' => 'int4',
					'rcl_done_time' => 'timestamp', 'rcl_delete_time' => 'timestamp', 'rcl_identity_public_key' => 'text',
				) as $column => $type) {
				if (!in_array($column, $present, true)) {
					$db->exec("ALTER TABLE rcl_relay_cloud_provisions ADD COLUMN {$column} {$type}");
				}
			}
			// A rollout row already holding a run's id is another run (this table
			// is new, and the old one goes below): refuse rather than drop history.
			$taken = intval($db->query("SELECT COUNT(*) FROM rcl_relay_cloud_provisions r
				JOIN sro_server_rollouts s ON s.sro_server_rollout_id = r.rcl_relay_cloud_provision_id")->fetchColumn());
			if ($taken > 0) {
				throw new Exception('rcl_003: ' . $taken . ' relay run id(s) are already used in sro_server_rollouts by other runs; '
					. 'nothing was moved. Renumber those rollout rows, then run update_database again.');
			}
			$copied = $db->exec("INSERT INTO sro_server_rollouts (
					sro_server_rollout_id, sro_payload, sro_target, sro_kind, sro_status, sro_status_time, sro_subject,
					sro_fields, sro_provider, sro_region, sro_instance_type, sro_instance_id, sro_instance_ip,
					sro_instance_ipv6, sro_run_token_spent, sro_bundle_sha256, sro_agent_sha256, sro_error,
					sro_usr_user_id_started, sro_done_time, sro_create_time, sro_update_time, sro_delete_time)
				SELECT rcl_relay_cloud_provision_id,
					CASE WHEN rcl_mfs_mailbox_fleet_shard_id IS NOT NULL THEN 'relay_shard' ELSE 'relay' END,
					'made', COALESCE(rcl_kind, 'provision'),
					CASE WHEN rcl_status IN ('done', 'failed') THEN rcl_status ELSE 'failed' END,
					COALESCE(rcl_update_time, rcl_create_time),
					rcl_mail_hostname,
					json_strip_nulls(json_build_object('mail_hostname', rcl_mail_hostname,
						'relay_id', rcl_mrl_mailbox_relay_id, 'shard_id', rcl_mfs_mailbox_fleet_shard_id))::text,
					rcl_provider, rcl_region, rcl_instance_type, rcl_instance_id, rcl_instance_ip,
					rcl_instance_ipv6, COALESCE(rcl_run_token_spent, false), rcl_bundle_sha256, rcl_agent_sha256,
					CASE WHEN rcl_status IN ('done', 'failed') THEN rcl_error
						ELSE 'This run was stopped by an upgrade of this site; start it again.'
							|| CASE WHEN COALESCE(rcl_instance_id, '') <> '' AND rcl_kind = 'provision'
								THEN ' The server it created (' || rcl_provider || ' ' || rcl_instance_id
									|| ') may still exist at the provider: delete it there.' ELSE '' END
					END,
					rcl_usr_user_id_started, rcl_done_time, rcl_create_time, rcl_update_time, rcl_delete_time
				FROM rcl_relay_cloud_provisions");
			if ($copied === false) {
				throw new Exception('rcl_003: the runs could not be copied');
			}
			$db->exec("SELECT setval(pg_get_serial_sequence('sro_server_rollouts', 'sro_server_rollout_id'),
				GREATEST((SELECT coalesce(max(sro_server_rollout_id), 0) FROM sro_server_rollouts), 1),
				(SELECT count(*) > 0 FROM sro_server_rollouts))");
			$named = $db->exec("UPDATE mrl_mailbox_relays m
				SET mrl_sro_server_rollout_id = (
					SELECT MAX(r.rcl_relay_cloud_provision_id) FROM rcl_relay_cloud_provisions r
					WHERE r.rcl_identity_public_key = m.mrl_identity_public_key)
				WHERE m.mrl_sro_server_rollout_id IS NULL AND COALESCE(m.mrl_identity_public_key, '') <> ''");
			$db->exec("DROP TABLE rcl_relay_cloud_provisions");
			$db->exec("DROP SEQUENCE IF EXISTS rcl_relay_cloud_provisions_rcl_relay_cloud_provision_id_seq");
			$db->exec("DELETE FROM ssr_sealed_secret_registry WHERE ssr_locator LIKE 'rcl_relay_cloud_provisions.%'");
			$runs_dir = PathHelper::getSiteRoot() . '/cache/relay_runs';
			if (is_dir($runs_dir)) {
				foreach (glob($runs_dir . '/*/*') ?: array() as $file) {
					@unlink($file);
				}
				foreach (glob($runs_dir . '/*', GLOB_ONLYDIR) ?: array() as $dir) {
					@rmdir($dir);
				}
				@rmdir($runs_dir);
			}
			echo 'rcl_003: ' . intval($copied) . ' relay run(s) moved to sro_server_rollouts; ' . intval($named)
				. " relay row(s) name their run; old table dropped.\n";
			return true;
		},
	],
	[
		// Joinery Direct mail a relay took for a mailbox whose key it could not
		// name is sealed to this site's transport key, and waits for an unlock
		// that cannot open it. Moved to its owner's key, once.
		'id' => 'jdp_004_direct_transport_sealed',
		'version' => '1.0.27',
		'up' => function ($dbconnector) {
			if (!DirectRecipients::hasResolver()
					&& (new MultiDirectSpool(array('state' => DirectSpool::STATE_HELD, 'deleted' => false)))->count() > 0) {
				return 'defer'; // nobody can say whose the waiting mail is until mailbox is active
			}
			$moved = 0;
			foreach (new MultiMailboxRelay() as $relay) {
				if ((string)$relay->get('mrl_transport_secret_sealed') === '') {
					continue;
				}
				try {
					$open = RelaySpoolConsumer::transportOpener($relay);
				} catch (\Throwable $e) {
					// A secret that cannot be read opens nothing, now or later.
					error_log('jdp_004: relay ' . intval($relay->key) . ': ' . $e->getMessage());
					continue;
				}
				// A failure in here fails the migration, so it runs again.
				$moved += DirectSpoolDrain::resealFromTransport($open);
			}
			echo 'jdp_004: ' . $moved . " waiting Direct deliveries moved to their owners' keys.\n";
			return true;
		},
	],
	[
		// Whom Joinery Direct reached and what the carrier said about each
		// recipient were stored in the clear beside a sealed recipient list.
		// Both columns are sealed ones; sealing what is there takes each owner's
		// open window, so the names go: the Direct list is emptied, and the
		// delivery events keep when and what happened. The timeline asks the
		// carrier for the rest when the owner next opens it. The same for a
		// sealing mailbox that had nobody to seal to, whose rows hold no
		// recipients at all.
		'id' => 'mst_001_sealed_attempts_name_nobody',
		'version' => '1.0.35',
		'up' => function ($dbconnector) {
			$db = $dbconnector->get_db_link();
			$pick = $db->prepare("SELECT mst_mailbox_send_attempt_id AS id, mst_direct_delivered AS direct, mst_delivery_detail AS detail
				FROM mst_mailbox_send_attempts
				WHERE mst_mailbox_send_attempt_id > ? AND (mst_content_sealed = true OR mst_recipients IS NULL)
				  AND ((mst_direct_delivered IS NOT NULL AND mst_direct_delivered NOT LIKE 'v1.aead.%')
				    OR (mst_delivery_detail IS NOT NULL AND mst_delivery_detail NOT LIKE 'v1.aead.%'))
				ORDER BY 1 LIMIT 500");
			$set = $db->prepare('UPDATE mst_mailbox_send_attempts SET mst_direct_delivered = ?, mst_delivery_detail = ?
				WHERE mst_mailbox_send_attempt_id = ?');
			$is_sealed = function ($value) { return strpos((string)$value, 'v1.aead.') === 0; };
			$after = 0;
			$cleared = 0;
			do {
				$pick->execute(array($after));
				$rows = $pick->fetchAll(PDO::FETCH_ASSOC);
				foreach ($rows as $row) {
					$after = intval($row['id']);
					$detail = $row['detail'];
					if ($detail !== null && !$is_sealed($detail)) {
						$events = json_decode($detail, true);
						$detail = MailboxSendAttempt::bareEvents(is_array($events) ? ($events[MailboxSendAttempt::BARE_EVENTS] ?? $events) : array());
					}
					$set->execute(array($is_sealed($row['direct']) ? $row['direct'] : null, $detail, $after));
					$cleared++;
				}
			} while (count($rows) === 500);
			echo 'mst_001: ' . $cleared . " send attempt(s) on Private mailboxes no longer name anyone in the clear.\n";
			return true;
		},
	],
	[
		// A line of the routing log written while a mailbox was Standard holds
		// the message's subject and its sender's name. The log is not sealed, so
		// on a mailbox that seals now they are taken out, as a raise does.
		'id' => 'iel_001_sealed_mailboxes_leave_no_subject',
		'version' => '1.0.35',
		'up' => function ($dbconnector) {
			echo 'iel_001: ' . InboundEmailLog::clearSealedContent() . " line(s) of the routing log no longer hold a protected mailbox's subject or sender's name.\n";
			return true;
		},
	],
	[
		// A lowering that stopped, or one from before a lowered row named its
		// opened raw copy, left files the rows do not speak of. A read puts such a
		// row right; these are put right without waiting for one. Until then the
		// only opened copy could go when the file store gives the message back or
		// moves, and an opened file on a mailbox raised again was counted nowhere.
		'id' => 'iem_020_right_stopped_lowerings',
		'version' => '1.0.37',
		'up' => function ($dbconnector) {
			$q = $dbconnector->get_db_link()->prepare(
				"SELECT COUNT(*) FROM information_schema.columns
				 WHERE table_schema = 'public' AND table_name = 'iem_inbound_email_messages'
				   AND column_name IN ('iem_unseal_attempt_time', 'iem_raw_sealed', 'iem_raw_remote_key')");
			$q->execute();
			if ((int)$q->fetchColumn() < 3) {
				echo "iem_020: the columns it reads are not on iem_inbound_email_messages yet - deferred to the next update_database pass.\n";
				return 'defer';
			}
			echo 'iem_020: ' . InboundEmailMessage::rightStoppedLowerings() . " message(s) say what a stopped lowering left of them.\n";
			return true;
		},
	],
	[
		// The keys sites use for the relay fleet reached whatever their account
		// may do; they reach the fleet actions (FleetProvisionSeeding::KEY_ACTIONS).
		// Only names the seeding gives: 'Fleet enrollment' and 'Fleet enrollment #<n>'.
		'id' => 'fleet_001_scope_fleet_keys',
		'version' => '1.0.45',
		'up' => function ($dbconnector) {
			$q = $dbconnector->get_db_link()->prepare("UPDATE apk_api_keys SET apk_scope = ?
				WHERE (apk_name = ? OR apk_name ~ ?) AND apk_type = ? AND COALESCE(TRIM(apk_scope), '') = ''");
			$q->execute(array(implode(',', FleetProvisionSeeding::KEY_ACTIONS), FleetProvisionSeeding::KEY_NAME,
				'^' . FleetService::SITE_KEY_NAME_PREFIX . '[0-9]+$', ApiKey::TYPE_MACHINE));
			echo 'fleet_001: ' . $q->rowCount() . " fleet key(s) reach only the fleet actions.\n";
			return true;
		},
	],
	[
		// Which relay entries wait, and why, stands in mrw_relay_waiting (RelayWaiting).
		'id' => 'mrw_001_pull_failures_have_a_table',
		'version' => '1.0.64',
		'up' => function ($dbconnector) {
			$dbconnector->get_db_link()->exec("DELETE FROM stg_settings WHERE stg_name = 'mailbox_relay_pull_failures'");
			return true;
		},
	],
];
