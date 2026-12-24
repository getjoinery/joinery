<?php
/**
 * server_manager/backup_actions — backup browser actions.
 *
 * Input: action ∈ {refresh_list, delete_file, upload_file, download_file,
 * stage_chain, verify_backup, restore_objects, list_status} + node_id (+ target/local_path/cloud_path
 * for delete_file, local_path for upload_file, cloud_path for download_file,
 * chain_id/profile[/seq] for stage_chain, chain_id/profile/level[/seq] or
 * filename/profile/level for verify_backup, chain_id/profile[/seq][/mode] for restore_objects, job_id for
 * list_status). Everything but list_status creates a job; list_status returns
 * the cached backup list. Superadmin only (floor 10).
 *
 * @version 1.10.0 - verify_backup takes a standalone backup by its archive's name (filename); deleting an archive in
 *                  backup storage takes its key file and its index with it (NodeBackupShelf::delete_file()); the answer
 *                  about a finished job carries no list
 * @version 1.9.3 - list_status answers with the job's status after its result is read, which can fail a completed job
 * @version 1.9.2 - a delete the server cannot do is refused before the cloud copy is gone; a scan it cannot do says why
 * @version 1.9.1 - a local backup is named by the path the node's listing gives (its site's own backups folder)
 * @version 1.9.0 - every cloud action names the storage space its backup is in (space_id); delete is
 *                  checked against that space, upload pairs against the space new backups go to
 * @version 1.8.1 - the target is the one the node names, switched off included; nothing is inferred
 * @version 1.8.0 - delete_file resolves the target as the listing does and refuses a key outside this
 *                  node's own folder; upload_file checks the pairing against the target and profile the
 *                  upload goes to, including a node on the sole enabled target
 * @version 1.7.0 - verify_backup records the recovery key it is sent under (FleetBackupPolicy::note_verify_sent)
 * @version 1.6.0 - restore_objects: Bring them back — the node's offloaded files the file store has lost,
 *                  brought home from backup storage by pages of signed links (FleetObjectRestore::start, the
 *                  survey job; the pages follow from its result)
 * @version 1.5.0 - verify_backup: prove a backup restorable on the node without restoring it, at
 *                  level 2 (opened and read) or 3 (rehearsed into scratch), as a job like stage_chain
 * @version 1.4.0 - download_file and stage_chain: bring a cloud-only backup, or a whole
 *                  incremental chain, back onto the node so a restore has something to
 *                  restore from. Neither sends a bucket credential — the object is signed
 *                  here and the node receives the signature, checked against its own
 *                  upload ledger before anything lands.
 * @version 1.3.0 - upload_file refuses to send an encrypted archive offsite without the key
 *                  that opens it: the envelope travels with it, or the upload is blocked
 *                  with an override. The key is minted per artifact and stored nowhere else.
 * @version 1.2.0 - upload_file: push a local-only backup to the node's cloud target, for a
 *                  backup stranded on the node by a transient upload failure.
 * @version 1.1.0 - cloud deletes run management-node-side via TargetBackups (no agent,
 *                  real success/failure); local deletes still run as a node job.
 * @version 1.0.0
 */

require_once(__DIR__ . '/../../../includes/PathHelper.php');

/**
 * Is this a file directly inside a node's backups directory, as its listing
 * names it (/backups/x, or {site root}/backups/x)? No traversal, no subfolder.
 */
function backup_actions_is_local_backup(string $path): bool {
	return preg_match('#^(?:/[A-Za-z0-9._-]+)*/backups/[^/\x00-\x1f]+$#D', $path) === 1
		&& !preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path);
}

/**
 * Does the node's own last scan show the envelope beside this archive?
 *
 * TRUE / FALSE once list_backups reports has_envelope; NULL when the node has
 * not re-scanned since that field existed. NULL routes through PAIR, which is
 * the safe default: attempting costs one 2KB transfer, and if the envelope is
 * not there the attempt says so — which is the fact the operator needs. Reading
 * a stale silence as "absent" would block uploads that are fine.
 */
function backup_actions_envelope_on_node($node, $filename) {
	if (!class_exists('MultiManagementJob')) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
	}
	$latest = new MultiManagementJob(
		['node_id' => $node->key, 'job_type' => 'list_backups', 'status' => 'completed', 'deleted' => false],
		['mjb_management_job_id' => 'DESC'], 1);
	foreach ($latest as $job) {
		$result = $job->get('mjb_result');
		if (is_string($result)) $result = json_decode($result, true);
		if (!is_array($result) || empty($result['files'])) return null;
		foreach ($result['files'] as $f) {
			if (($f['filename'] ?? '') !== $filename) continue;
			// Absent key means this scan predates the field, which is not an answer.
			return array_key_exists('has_envelope', $f) ? (bool)$f['has_envelope'] : null;
		}
	}
	return null;
}

function backup_actions_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));

	$session = SessionControl::get_instance();

	$action  = isset($input['action']) ? (string) $input['action'] : '';
	$node_id = isset($input['node_id']) ? (int) $input['node_id'] : 0;

	if (!$node_id) {
		return LogicResult::render(['success' => false, 'message' => 'Missing node_id']);
	}

	try {
		$node = new ManagedNode($node_id, TRUE);
	} catch (Exception $e) {
		return LogicResult::render(['success' => false, 'message' => 'Node not found']);
	}

	// Deleting a backup and restoring from one are destructive (Q8): 10.
	if (in_array($action, array('delete_file', 'restore_objects'), true) && !Access::decide(10)) {
		return LogicResult::render(['success' => false, 'message' => 'Deleting or restoring a backup needs level 10 (' . Access::levelName(10) . ').']);
	}

	if ($action === 'refresh_list') {
		try {
			$built = JobCommandBuilder::build_list_backups($node);
		} catch (Exception $e) {
			return LogicResult::render(['success' => false, 'message' => $e->getMessage()]);
		}
		$job = ManagementJob::createFromBuild($node->key, 'list_backups', $built, null, $session->get_user_id());
		return LogicResult::render(['success' => true, 'job_id' => $job->key]);
	}

	if ($action === 'delete_file') {
		$target     = isset($input['target']) ? (string) $input['target'] : 'local';
		$local_path = isset($input['local_path']) ? (string) $input['local_path'] : '';
		$cloud_path = isset($input['cloud_path']) ? (string) $input['cloud_path'] : '';

		if (!$local_path && !$cloud_path) {
			return LogicResult::render(['success' => false, 'message' => 'No file path provided']);
		}
		// Only a file directly inside a backups directory; the node gets its name.
		if ($local_path && !backup_actions_is_local_backup($local_path)) {
			return LogicResult::render(['success' => false, 'message' => 'Invalid local path']);
		}

		$want_cloud = ($target === 'cloud' || $target === 'both') && $cloud_path !== '';
		$want_local = ($target === 'local' || $target === 'both') && $local_path !== '';

		// Asked first: a node that cannot delete its copy is refused before the
		// cloud copy is gone.
		$built = $params = null;
		if ($want_local) {
			$params = [
				'target'     => 'local',
				'local_path' => $local_path,
				'cloud_path' => '',
				'filename'   => basename($local_path),
			];
			try {
				$built = JobCommandBuilder::build_delete_backup($node, $params);
			} catch (Exception $e) {
				return LogicResult::render(['success' => false, 'message' => $e->getMessage()]);
			}
		}

		// The cloud copy is deleted straight from the management node via S3Signer. It
		// needs no live node and no agent, and it reports a real success/failure —
		// unlike a node job, whose cloud-delete step can only unseal the target
		// credentials on agent >= 0.4.0 and otherwise no-ops while the job still
		// reports "completed" (the step is continue_on_error).
		if ($want_cloud) {
			// The space is the one the listing named, so a node can delete what it
			// was shown; and the key must be inside that space, THIS node's own
			// folder, so one node's page cannot delete another node's backups
			// from the same bucket.
			$space = JobCommandBuilder::node_space($node, (int)($input['space_id'] ?? 0));
			$tgt = $space ? $space->target() : null;
			if (!$tgt) {
				return LogicResult::render(['success' => false, 'message' => 'This node has no backup storage holding that file.']);
			}
			if (!$space->holds_key($cloud_path) || strlen($cloud_path) === strlen($space->base())) {
				return LogicResult::render(['success' => false, 'message' => 'That file is not one of this node\'s backups.']);
			}
			try {
				NodeBackupShelf::delete_file($space, $cloud_path);
			} catch (Exception $e) {
				return LogicResult::render(['success' => false, 'message' => 'Cloud delete failed: ' . $e->getMessage()]);
			}
		}

		// The local copy lives on the node's disk, so its removal must run there —
		// a plain rm over SSH with no sealed credentials, which any agent can run.
		if ($want_local) {
			$job = ManagementJob::createFromBuild($node->key, 'delete_backup', $built, $params, $session->get_user_id());
			return LogicResult::render(['success' => true, 'job_id' => $job->key]);
		}

		// Cloud-only delete: already done, synchronously.
		return LogicResult::render(['success' => true]);
	}

	if ($action === 'upload_file') {
		$local_path = isset($input['local_path']) ? (string) $input['local_path'] : '';

		// The path is the one the node's own listing named. Only its file name
		// crosses, and the node resolves that inside its own backup directory.
		if (!backup_actions_is_local_backup($local_path)) {
			return LogicResult::render(['success' => false, 'message' => 'Invalid local path']);
		}

		// An encrypted archive is two files: the archive and the .keys.json
		// envelope holding its data key. The key is minted PER ARTIFACT and
		// stored nowhere else — bkh_backup_history records that a run was
		// encrypted and which recovery key it used, never the sealed key itself.
		// So an archive pushed offsite without its envelope is not a weaker
		// backup, it is a cloud copy nobody can ever open, and it reports as a
		// success. Decide that before the upload, not after.
		require_once(PathHelper::getIncludePath('includes/BackupPairing.php'));
		require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));

		// The target is resolved the way build_upload_backup() resolves it, so the
		// pairing is decided against the bucket the archive is actually going to.
		$filename  = basename($local_path);
		$profile   = BackupProfile::MANAGER;
		$space     = JobCommandBuilder::write_space($node);
		$verdict   = ['verdict' => BackupPairing::PROCEED, 'message' => ''];

		if ($space) {
			try {
				// The node's own last scan says whether the envelope is on disk.
				// Read from the cached list, NOT from BackupListHelper: that one
				// also lists the whole of backup storage, which upload_verdict()
				// answers with one small request.
				$verdict = BackupPairing::upload_verdict(
					$space->target(), $space->folder(), $profile, $filename,
					backup_actions_envelope_on_node($node, $filename));
			} catch (Exception $e) {
				// Unreadable target is its own fact and must not read as
				// "no envelope offsite" — verdict() carries checked=false through.
				$verdict = ['verdict' => BackupPairing::PAIR,
				            'message' => 'The cloud target could not be read, so the key file is being sent with the archive.'];
			}
		}

		// Blocked means the key exists nowhere we can find — on the node or in
		// the bucket. The override exists because the operator may know better
		// (a key held elsewhere), but it must be a deliberate second act.
		if ($verdict['verdict'] === BackupPairing::BLOCKED && empty($input['confirm_unrecoverable'])) {
			return LogicResult::render([
				'success' => false, 'blocked' => true, 'message' => $verdict['message'],
			]);
		}

		try {
			// The same profile the pairing was checked under, so the archive lands
			// where the check looked.
			$params = ['filename' => $filename, 'profile' => $profile];
			if ($verdict['verdict'] === BackupPairing::PAIR) {
				$params['include_envelope'] = true;
			}
			$built = JobCommandBuilder::build_upload_backup($node, $params);
		} catch (Exception $e) {
			return LogicResult::render(['success' => false, 'message' => $e->getMessage()]);
		}

		$job = ManagementJob::createFromBuild($node->key, 'upload_backup', $built, $params, $session->get_user_id());
		// The message says, in what it costs them, whether the key went too.
		return LogicResult::render([
			'success' => true, 'job_id' => $job->key, 'message' => $verdict['message'],
		]);
	}

	// ── Bring a cloud-only backup back onto the node ────────────────────────
	//
	// The action that makes a restore possible at all on this fleet. Every node
	// deletes its local archive once it is safely uploaded, so the normal state
	// of a machine is "my backups are all offsite" — and the restore primitives
	// take the NAME of a file they expect to find in their own backup directory.
	// Without this they find nothing.
	//
	// No credential is sent. The builder signs one object key here, for no
	// longer than the job's own claim budget, and the node receives the
	// signature. It then checks what arrives against its own upload ledger and
	// refuses anything it has no record of making.
	if ($action === 'download_file') {
		$cloud_path = trim((string)($input['cloud_path'] ?? ''));
		$filename   = basename(trim((string)($input['filename'] ?? '')) ?: $cloud_path);
		if ($cloud_path === '' || $filename === '') {
			return LogicResult::render(['success' => false, 'message' => 'Missing cloud_path']);
		}

		require_once(PathHelper::getIncludePath('includes/BackupNaming.php'));
		$params = [
			'filename'   => $filename,
			'cloud_path' => $cloud_path,
			'space_id'   => (int)($input['space_id'] ?? 0),
			'profile'    => in_array((string)($input['profile'] ?? ''), ['site', 'manager'], true)
				? (string)$input['profile'] : 'manager',
			// An encrypted archive without its envelope is not a restore point,
			// it is noise — the data key exists nowhere else. So the key file
			// travels back with anything sealed, always, rather than being an
			// option somebody has to know to tick.
			'include_envelope' => BackupNaming::is_encrypted($filename),
		];

		try {
			$built = JobCommandBuilder::build_download_backup($node, $params);
		} catch (Exception $e) {
			return LogicResult::render(['success' => false, 'message' => $e->getMessage()]);
		}

		$job = ManagementJob::createFromBuild($node->key, 'download_backup', $built, $params, $session->get_user_id());
		return LogicResult::render(['success' => true, 'job_id' => $job->key]);
	}

	// ── Put a whole incremental chain back on the node, ready to restore ────
	//
	// Separate from the restore, and deliberately so. Staging destroys nothing,
	// needs no approval, and can be done while the operator is still deciding —
	// so the destructive step stays as small as it can be, and an operator can
	// look at what arrived before authorizing anything.
	if ($action === 'stage_chain') {
		$params = [
			'chain_id' => trim((string)($input['chain_id'] ?? '')),
			'space_id' => (int)($input['space_id'] ?? 0),
			'profile'  => trim((string)($input['profile'] ?? '')),
		];
		if (isset($input['seq']) && $input['seq'] !== '') {
			$params['seq'] = (int)$input['seq'];
		}

		try {
			$built = JobCommandBuilder::build_stage_chain($node, $params);
		} catch (Exception $e) {
			return LogicResult::render(['success' => false, 'message' => $e->getMessage()]);
		}

		$job = ManagementJob::createFromBuild($node->key, 'stage_chain', $built, $params, $session->get_user_id());
		return LogicResult::render(['success' => true, 'job_id' => $job->key]);
	}

	// ── Prove a backup restorable, without restoring it ─────────────────────
	//
	// A run of a chain (chain_id) gets the links a Prepare gets, a standalone
	// backup (filename) its archive's, plus a level: 2 opens and reads every artifact
	// to the end on the node; 3 rehearses a restore into a scratch tree and a
	// throwaway database there. Nothing on the site is touched, so it is a job
	// like staging — no approval — and the node's answer lands on its card.
	if ($action === 'verify_backup') {
		$params = [
			'chain_id' => trim((string)($input['chain_id'] ?? '')),
			'space_id' => (int)($input['space_id'] ?? 0),
			'profile'  => trim((string)($input['profile'] ?? '')),
			'level'    => (int)($input['level'] ?? 0),
		];
		if (trim((string)($input['filename'] ?? '')) !== '') {
			$params['filename'] = trim((string)$input['filename']);
		}
		if (isset($input['seq']) && $input['seq'] !== '') {
			$params['seq'] = (int)$input['seq'];
		}

		try {
			$built = JobCommandBuilder::build_verify_backup($node, $params);
		} catch (Exception $e) {
			return LogicResult::render(['success' => false, 'message' => $e->getMessage()]);
		}
		// What the job record says it read is what retention goes by: one
		// standalone backup, in the space it was found in.
		if (isset($params['filename'])) {
			unset($params['chain_id']);
			$params['space_id'] = (int)$built['space_id'];
		}

		$job = ManagementJob::createFromBuild($node->key, 'verify_backup', $built, $params, $session->get_user_id());
		FleetBackupPolicy::note_verify_sent($node);
		return LogicResult::render(['success' => true, 'job_id' => $job->key]);
	}

	// ── Bring offloaded files back from backup storage ───────────────────────────
	//
	// The node's offloaded files are in its backup storage once each; the file store
	// may have lost some. This starts the loop FleetObjectRestore drives: a
	// survey job asks the node which the file store cannot serve, and a page
	// of signed links per answer follows from each result. Nothing on the
	// node is overwritten and nothing in any bucket is deleted, so it is a job
	// like staging — no approval.
	if ($action === 'restore_objects') {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetObjectRestore.php'));
		$params = [
			'chain_id' => trim((string)($input['chain_id'] ?? '')),
			'space_id' => (int)($input['space_id'] ?? 0),
			'profile'  => trim((string)($input['profile'] ?? '')),
			'mode'     => trim((string)($input['mode'] ?? '')) ?: BackupObjectRestore::MODE_MISSING,
		];
		if (isset($input['seq']) && $input['seq'] !== '') {
			$params['seq'] = (int)$input['seq'];
		}
		try {
			$job = FleetObjectRestore::start($node, $params, $session->get_user_id());
		} catch (Exception $e) {
			return LogicResult::render(['success' => false, 'message' => $e->getMessage()]);
		}
		return LogicResult::render(['success' => true, 'job_id' => $job->key]);
	}

	if ($action === 'list_status') {
		$job_id = isset($input['job_id']) ? (int) $input['job_id'] : 0;

		if ($job_id) {
			try {
				$job = new ManagementJob($job_id, TRUE);
			} catch (Exception $e) {
				return LogicResult::render(['success' => false, 'message' => 'Job not found']);
			}
			$status = $job->get('mjb_status');
			if ($status === 'completed' && !$job->get('mjb_result')) {
				JobResultProcessor::process($job);
				$status = $job->get('mjb_status'); // the answer it read may have failed it
				$node->load(); // refresh cached data
			}
			if ($status !== 'pending' && $status !== 'running') {
				// No list here: making one reads the whole of backup storage, and
				// who waits for a job reads its outcome. Ask without a job for it.
				return LogicResult::render([
					'success'     => true,
					'status'      => 'complete',
					// The job's own terminal status, kept distinct from 'complete'
					// (which only means "no longer running"). A caller waiting on a
					// job that does work — an upload — has to be able to tell a
					// finished job from a successful one.
					'job_status'  => $status,
				]);
			}
			return LogicResult::render(['success' => true, 'status' => $status]);
		}

		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/BackupListHelper.php'));
		$bl = BackupListHelper::get_for_node($node);
		return LogicResult::render([
			'success'     => true,
			'status'      => 'cached',
			'backup_list' => ['files' => $bl['files']],
			'last_scan'   => $bl['last_scan'],
			'cloud_error' => $bl['cloud_error'],
		]);
	}

	return LogicResult::render(['success' => false, 'message' => 'Unknown action']);
}

function backup_actions_logic_descriptor(): array {
	return [
		'description' => 'Backup browser actions (delete_file / upload_file / download_file / stage_chain / verify_backup / restore_objects) for a managed node; reading the listing is backup_list.',
		'mutates'     => true,
		'requires_session'        => true,
		// 8 to act on a node's backups; delete_file and restore_objects need 10 (Q8, in the logic).
		'auth'        => ['min_user_permission' => 8],
		'input'       => [
			'action'     => ['type' => 'string', 'required' => false, 'enum' => ['delete_file', 'upload_file', 'download_file', 'stage_chain', 'verify_backup', 'restore_objects'], 'label' => 'Action'],
			'node_id'    => ['type' => 'int',    'required' => false, 'label' => 'Node ID'],
			'job_id'     => ['type' => 'int',    'required' => false, 'label' => 'Job ID (list_status)'],
			'target'     => ['type' => 'string', 'required' => false, 'label' => 'Delete target'],
			'local_path' => ['type' => 'string', 'required' => false, 'label' => 'Local path'],
			'cloud_path' => ['type' => 'string', 'required' => false, 'label' => 'Cloud path'],
			'chain_id'   => ['type' => 'string', 'required' => false, 'label' => 'Backup set (stage_chain / verify_backup)'],
			'filename'   => ['type' => 'string', 'required' => false, 'label' => 'Standalone backup, by its archive\'s name (verify_backup, in place of chain_id; download_file)'],
			'space_id'   => ['type' => 'int',    'required' => false, 'label' => 'Storage space the backup is in, as the listing names it (default: found, or where new backups go)'],
			'profile'    => ['type' => 'string', 'required' => false, 'label' => 'Whose backup storage: site or manager'],
			'seq'        => ['type' => 'int',    'required' => false, 'label' => 'Run within the set (default newest)'],
			'level'      => ['type' => 'int',    'required' => false, 'label' => 'Verify level: 2 open and read, 3 rehearse (verify_backup)'],
			'mode'       => ['type' => 'string', 'required' => false, 'enum' => ['missing', 'all'], 'label' => 'Which offloaded files to bring back: missing (default) or all (restore_objects)'],
		],
	];
}
?>
