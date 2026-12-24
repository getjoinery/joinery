<?php
/**
 * BackupListHelper — produce a merged local+cloud backup-file list for a node.
 *
 * Local files come from the most recent completed `list_backups` job's result
 * (which parses `ls /backups/` on the node). Cloud files come from a live
 * S3Signer::list() of each storage space that holds the node's backups. The two are merged
 * by filename so that a file present in both locations reports `location: both`.
 *
 * Chain artifacts are deliberately absent: a chain is one restore point made of
 * many files, and BackupChainListHelper lists those as chains.
 *
 * @version 1.7 - a file name found twice in backup storage is listed twice, each with its space; backup_rows(): what the Backups box shows, standalone backups among the runs, and what is left for Other
 *                backup files; file_buttons() draws one file's buttons for both. The cloud listing is whole, not its
 *                first 500 objects, which on a node with offloaded files hid every file after them
 * @version 1.6 - a run's ledger receipt and an offloaded file's stored copy are not listed as backup files
 * @version 1.5 - the cloud listing covers every live storage space of the node; each file names its space_id
 *                (specs/storage_targets.md WP4)
 * @version 1.4 - the cloud listing is S3Signer::list() of the node's named target (switched off included) under the node's own folder, so a node past the
 *                first 500 objects of the whole target is listed
 * @version 1.3 - format_size() is BackupRunner::human(): decimal units, one format for every backup size
 * @version 1.2 - cloud listing resolves backup storage via JobCommandBuilder::get_target(), so a node that
 *                names no target still has its remote backups listed (from the sole enabled backup storage)
 *                instead of showing local files only
 * @version 1.1 - chain artifacts are excluded from the flat list
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/BackupChainListHelper.php'));

class BackupListHelper {

	/**
	 * Return ['files' => [...], 'last_scan' => string|null, 'cloud_error' => ?string].
	 * Each file: filename, size, size_bytes, date, mtime, local_path, cloud_path, location; one in the cloud
	 * also space_id, target_name and profile (whose folder it is in, '' for neither's).
	 *
	 * @param array $listings space id => its whole listing, where the caller has it
	 *                        (BackupChainListHelper::for_node()'s 'listings'), so it is not asked for twice
	 */
	public static function get_for_node($node, array $listings = []) {
		$local_files = [];
		$last_scan = null;

		// Most recent completed list_backups job for this node
		$latest = new MultiManagementJob(
			['node_id' => $node->key, 'job_type' => 'list_backups', 'status' => 'completed', 'deleted' => false],
			['mjb_management_job_id' => 'DESC'],
			1
		);
		$latest->load();
		if ($latest->count() > 0) {
			$job = $latest->get(0);
			$last_scan = $job->get('mjb_completed_time');
			$result = $job->get('mjb_result');
			if (is_string($result)) $result = json_decode($result, true);
			if (is_array($result) && !empty($result['files'])) {
				foreach ($result['files'] as $f) {
					if (!empty($f['filename'])) {
						$local_files[$f['filename']] = $f;
					}
				}
			}
		}

		// Live cloud listing of every space that still holds the node's backups
		// (switched-off targets included). A file names the space it is in, so a download or a
		// delete reaches the right bucket. One name may be there more than once,
		// in two folders or two spaces: each is listed, and a copy on the node is
		// paired with the last one found, which is the newest space's.
		$cloud_files = [];
		$pair = [];   // file name => which of $cloud_files
		$cloud_errors = [];
		foreach (array_reverse(StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$node->key)) as $space) {
			try {
				list($target, $creds, $bucket) = $space->reach();
				$node_prefix = $space->base();
				// Listed under the node's own folder: listing the whole target and filtering
				// afterwards showed nothing for a node past the first 500 objects.
				$listing = $listings[(int)$space->key] ?? S3Signer::list($creds, $bucket, $node_prefix);
				foreach ($listing as $f) {
					if (!$space->holds_key((string)$f['key'])) continue;
					// A chain's artifacts are not standalone backups. Listed
					// flat they invite a restore of one incremental with no
					// full under it, which restores nothing at all — chains
					// are offered as chains, by BackupChainListHelper.
					if (BackupChainListHelper::is_chain_object($f['key'])) continue;
					// Nor is a run's ledger (ledger/{run}.json, the receipt of
					// what the run uploaded) or an offloaded file's stored copy
					// (objects/{epoch}/...): neither is a backup to restore, and
					// deleting a receipt from here would unmake its proof.
					if (preg_match('#/(ledger|' . preg_quote(BackupObjects::DIR, '#') . ')/#', (string)$f['key'])) continue;
					$segment = strtok(substr((string)$f['key'], strlen($node_prefix)), '/');
					$pair[basename($f['key'])] = count($cloud_files);
					$cloud_files[] = self::cloud_file((string)$f['key'], (int)$f['size'], (string)$f['last_modified'],
						(int)$space->key, (string)$target->get('bkt_name'),
						in_array($segment, BackupProfile::names(), true) ? $segment : '');
				}
			} catch (Exception $e) {
				$cloud_errors[] = $space->describe() . ': ' . $e->getMessage();
			}
		}
		$cloud_error = $cloud_errors ? implode('; ', $cloud_errors) : null;

		// Merge by filename
		$merged = [];
		foreach ($local_files as $fn => $entry) {
			if (isset($pair[$fn])) {
				$cloud = $cloud_files[$pair[$fn]];
				unset($cloud_files[$pair[$fn]]);
				foreach (['cloud_path', 'space_id', 'target_name', 'profile'] as $field) { $entry[$field] = $cloud[$field]; }
				$entry['location'] = 'both';
			}
			$merged[] = $entry;
		}
		$merged = array_merge($merged, $cloud_files);

		usort($merged, function($a, $b) {
			$mt = ($b['mtime'] ?? 0) - ($a['mtime'] ?? 0);
			if ($mt !== 0) return $mt;
			return strcmp($b['date'] ?? '', $a['date'] ?? '');
		});

		return [
			'files' => $merged,
			'last_scan' => $last_scan,
			'cloud_error' => $cloud_error,
		];
	}

	/** One file in backup storage, as get_for_node() returns it. */
	private static function cloud_file(string $key, int $bytes, string $last_modified, int $space_id, string $target_name, string $profile): array {
		$mtime = $last_modified !== '' ? (int)strtotime($last_modified) : 0;
		return [
			'filename' => basename($key),
			'size' => self::format_size($bytes),
			'size_bytes' => $bytes,
			'date' => $mtime ? gmdate('Y-m-d', $mtime) : '',
			'mtime' => $mtime,
			'local_path' => null,
			'cloud_path' => $key,
			'space_id' => $space_id,
			'target_name' => $target_name,
			'profile' => $profile,
			'location' => 'cloud',
		];
	}

	/**
	 * What the Backups tab shows where: 'rows', every backup in backup storage,
	 * newest first, whichever kind it is, and 'rest', the files of
	 * get_for_node() that are not part of one, for Other backup files.
	 *
	 * A run of a chain is a row, and so is a standalone archive, a full backup
	 * in one file. An archive without its key file, or with no time in its
	 * name, is no row: it would make "last backup" or "oldest backup" untrue.
	 *
	 * Each row: 'chain' and 'run', as BackupChainListHelper lists them, with
	 * 'archive' and 'file' null; for a standalone backup 'archive' is its entry
	 * in 'archives', 'file' its entry for file_buttons(), and 'chain' and
	 * 'run' hold what a row reads of a full run.
	 *
	 * @return array{rows:array, rest:array}
	 */
	public static function backup_rows(array $chains, array $archives, array $files): array {
		$rows = [];
		foreach ($chains as $c) {
			foreach ($c['runs'] as $r) {
				$rows[] = ['chain' => $c, 'run' => $r, 'archive' => null, 'file' => null];
			}
		}
		// Where a file is: two spaces may hold the same key, each in its own bucket.
		$at = function (int $space_id, string $key): string { return $space_id . '|' . $key; };
		$by_key = [];
		foreach ($files as $f) {
			if (!empty($f['cloud_path'])) { $by_key[$at((int)$f['space_id'], (string)$f['cloud_path'])] = $f; }
		}
		$shown = [];
		foreach ($archives as $a) {
			if (!$a['complete'] || !$a['time']) { continue; }
			foreach (BackupChainListHelper::archive_files($a['name']) as $name) {
				$shown[$at($a['space_id'], substr($a['key'], 0, -strlen($a['name'])) . $name)] = true;
			}
			$rows[] = [
				'chain'   => ['chain_id' => '', 'profile' => $a['profile'], 'space_id' => $a['space_id'],
					'space_state' => $a['space_state'], 'target_name' => $a['target_name']],
				'run'     => ['seq' => 0, 'level' => 0, 'time' => gmdate('Y-m-d\TH:i:s\Z', $a['time']), 'bytes' => $a['bytes'], 'artifacts' => []],
				'archive' => $a,
				'file'    => $by_key[$at($a['space_id'], $a['key'])] ?? self::cloud_file($a['key'], $a['bytes'] - $a['index_bytes'], $a['stored'],
					$a['space_id'], $a['target_name'], $a['profile']),
			];
		}
		usort($rows, function ($x, $y) { return strcmp((string)$y['run']['time'], (string)$x['run']['time']); });
		return ['rows' => $rows, 'rest' => array_values(array_filter($files, function ($f) use ($shown, $at) {
			return empty($f['cloud_path']) || !isset($shown[$at((int)$f['space_id'], (string)$f['cloud_path'])]);
		}))];
	}

	/**
	 * The room a rehearsal of a standalone backup needs on the node: the
	 * archive and its index, then a whole site twice over, or a dump three
	 * times (BackupVerifier::disk_needed(), the same rule for a chain).
	 */
	public static function rehearsal_bytes(array $archive): int {
		return $archive['bytes'] + ($archive['bytes'] - $archive['index_bytes']) * ($archive['type'] === 'database' ? 3 : 2);
	}

	/**
	 * One backup file's buttons: Restore, Bring back to node, Upload to cloud,
	 * Delete, each only where it can work.
	 *
	 * @param array    $f          as get_for_node() returns it
	 * @param bool     $can_upload the node has backup storage to upload to
	 * @param callable $do         fn(string $function, array $args, bool $button_last): string, the
	 *                             attributes that make a button call one of the tab's functions
	 */
	public static function file_buttons(array $f, bool $can_upload, callable $do): string {
		$name = (string)$f['filename'];
		$local_path = (string)($f['local_path'] ?? '');
		$cloud_path = (string)($f['cloud_path'] ?? '');
		$space_id = (int)($f['space_id'] ?? 0);
		$html = '';

		$restore_type = BackupNaming::restore_type($name);
		if ($restore_type) {
			$html .= '<button type="button" class="btn btn-outline-warning btn-sm me-1"'
				. $do('openRestoreModal', array($restore_type, $name, $local_path, $cloud_path), false) . '>Restore</button>';
		}

		// A backup that exists ONLY in the cloud cannot be restored — the
		// node's restore takes a name it resolves in its own backup
		// directory, and every node in this fleet deletes its local copy
		// after upload, so this is the normal state rather than an unusual
		// one. Bringing it back is a separate, non-destructive step: the
		// object is signed here and the node checks what arrives against its
		// own upload ledger before it lands.
		if ($cloud_path !== '' && $local_path === '') {
			$html .= '<button type="button" class="btn btn-outline-primary btn-sm me-1"'
				. $do('downloadBackup', array($name, $cloud_path, $space_id, (string)($f['profile'] ?? '')), true) . '>Bring back to node</button>';
		}

		// A backup that exists only on the node is one disk failure from gone —
		// which is the state an upload interrupted by a transient provider error
		// leaves behind. Offer the push whenever there is somewhere to push to.
		if ($local_path !== '' && $cloud_path === '' && $can_upload) {
			$html .= '<button type="button" class="btn btn-outline-primary btn-sm me-1"'
				. $do('uploadBackup', array($name, $local_path), true) . '>Upload to cloud</button>';
		}

		if ($local_path !== '' || $cloud_path !== '') {
			$target = $cloud_path === '' ? 'local' : ($local_path === '' ? 'cloud' : 'both');
			$html .= '<button type="button" class="btn btn-outline-danger btn-sm"'
				. $do('deleteBackup', array($target, $name, $local_path, $cloud_path, $space_id, $cloud_path !== '' && BackupNaming::is_encrypted($name)), false)
				. '>Delete</button>';
		}
		return $html;
	}

	private static function format_size($bytes) {
		return BackupRunner::human((int)$bytes);
	}
}
?>
