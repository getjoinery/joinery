<?php
/**
 * BackupChainListHelper — the restore points a node actually has.
 *
 * The fleet's scheduled backups are CHAINS: one full plus the incrementals that
 * depend on it, in a directory of their own in backup storage. The flat file listing
 * cannot represent that. It sees `files-0003.tar.gz.enc` as one more archive
 * and offers to restore it, which would apply an incremental with no full under
 * it — not a smaller restore, no restore at all.
 *
 * So chains are listed as chains: one row per chain, with the runs inside it as
 * the restore points, read from the manifest that is the restore contract.
 *
 * Standalone archives come back too, in a list of their own ('archives'): one
 * file is one restore point, with its key file and its offloaded-files index.
 *
 * @version 1.11 - standalone archives are listed ('archives'), all of them; archive_files(), archive_stem() and
 *                 is_archive_name() are the one answer to which files belong to an archive
 * @version 1.10 - staged_runs(): which runs of which chains a Prepare has put on the node, from its stage
 *                  jobs' STAGE_CHAIN / STAGE_SEQ lines; a restore is offered only for those (B39, B40)
 * @version 1.9 - each run names its own manifest and the sha256 the broker recorded for it, and a chain whose
 *                newest manifest in backup storage differs from the recorded one says so (specs/storage_targets.md WP5)
 * @version 1.8 - the object store totals read keys through BackupObjects::location_of(), offloaded mail included
 * @version 1.7 - chains are listed from every live storage space of the node, each naming its space;
 *                chain_path() is a space's (specs/storage_targets.md WP4)
 * @version 1.6 - chains are listed from the target the node names, switched off included; nothing is inferred
 * @version 1.5 - a chain carries its manifest version and each run the level of every artifact that records
 *                one (manifest version 2), so a reader can plan a restore per kind from the listing
 * @version 1.4 - format_size() is BackupRunner::human(): decimal units, one format for every backup size
 * @version 1.3 - the listing is this node's own prefix, every page of it (S3Signer::list), not the first
 *                2000 keys of the whole target: ten thousand offloaded-file objects under one node's
 *                objects/ would otherwise push another node's chain manifests off the end and empty its
 *                list. The pass also totals the object store per profile ('objects': count, bytes,
 *                epochs) for the node tab's "Offloaded files in backup storage" line
 * @version 1.2 - each run also carries its artifacts' sizes by kind (files, db, meta), so a page can
 *                say how much room a rehearsal of that run needs without reading the manifest again
 * @version 1.1 - backup storage is resolved via JobCommandBuilder::get_target(), so a node that names no
 *                target still has its chains listed (from the sole enabled backup storage) instead of appearing
 *                to have no restore points
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
require_once(PathHelper::getIncludePath('includes/S3Signer.php'));

class BackupChainListHelper {

	/**
	 * Is this object key part of a chain directory rather than a standalone
	 * archive? The flat listing uses this to leave chain artifacts out.
	 */
	public static function is_chain_object($key) {
		return (bool)preg_match('#/' . preg_quote(BackupChain::DIR_PREFIX, '#') . '[^/]+/#', (string)$key);
	}

	/**
	 * Whether this is the bare name of a backup archive, as the agent takes one
	 * (backupFileName): no folder in it, and short enough that its key file's
	 * name is taken too.
	 */
	public static function is_archive_name($name): bool {
		$name = (string)$name;
		return BackupNaming::is_backup($name)
			&& strlen(BackupEnvelope::sidecar_name($name)) <= 255
			&& preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\z/', $name) === 1;
	}

	/** An archive's name without its ending: what its index's name begins with. */
	public static function archive_stem($archive): string {
		return substr((string)$archive, 0, -strlen(BackupNaming::extension_of($archive)));
	}

	/**
	 * The files a standalone backup is made of, by bare name: the archive, its
	 * key file, and for a whole site its offloaded-files index. One from a run
	 * with no offloaded files has no index, and one that is not encrypted has
	 * no key file. A database-only backup never has an index: one that would
	 * carry its name is a whole-site backup's.
	 *
	 * @return array{archive:string, key:string, index?:string}
	 */
	public static function archive_files($archive): array {
		$archive = (string)$archive;
		return ['archive' => $archive, 'key' => BackupEnvelope::sidecar_name($archive)]
			+ (BackupNaming::restore_type($archive) === 'project' ? ['index' => BackupNaming::index_for_archive($archive)] : []);
	}

	/**
	 * The bucket path a chain lives at, in the storage space that holds it.
	 *
	 * `{space base}{profile}/{chain_id}`. The profile segment is not
	 * decoration: a site backs itself up and a management node takes its own
	 * copies, and those are two parties' backups under two recovery keys. A
	 * restore that guessed the segment would look for a management node's chain
	 * in the own backup storage.
	 */
	public static function chain_path(StorageSpace $space, $profile, $chain_id) {
		return $space->base() . BackupProfile::path_segment($profile) . '/' . $chain_id;
	}

	/**
	 * Chains in this node's backup storage, newest first, across every space
	 * that still holds its backups: the one new backups go to, and any it was
	 * moved away from (switched-off targets included), each chain naming its
	 * space.
	 *
	 * Each: ['chain_id', 'space_id', 'space_state', 'target_name', 'created', 'updated',
	 * 'runs' => [['seq','level','time','bytes', 'artifacts' => [kind => bytes]]], 'bytes'].
	 * Returns ['chains' => [...], 'archives' => [...], 'objects' => [profile => ['count', 'bytes', 'epochs']],
	 * 'listings' => [space id => the space's whole listing], 'error' => ?string].
	 * 'archives' is every standalone archive, newest first (archives_in()); it
	 * is not cut, since one costs no request of its own. 'objects' is the
	 * object store — the offloaded files each profile keeps once under
	 * objects/ — as the listings show it. 'listings' is for a caller that
	 * wants more from them (BackupListHelper::get_for_node()).
	 * A space that cannot be listed is named in 'error'; the others still list.
	 */
	public static function for_node($node, $max_chains = 20) {
		$chains = [];
		$archives = [];
		$objects = [];
		$listings = [];
		$errors = [];
		foreach (StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$node->key) as $space) {
			$one = self::for_space($space, $max_chains);
			if ($one['error'] !== null) {
				$errors[] = $one['error'];
			}
			foreach ($one['chains'] as $c) { $chains[] = $c; }
			foreach ($one['archives'] as $a) { $archives[] = $a; }
			if (isset($one['listing'])) { $listings[(int)$space->key] = $one['listing']; }
			foreach ($one['objects'] as $profile => $o) {
				$objects[$profile] = $objects[$profile] ?? ['count' => 0, 'bytes' => 0, 'epochs' => 0];
				$objects[$profile]['count']  += $o['count'];
				$objects[$profile]['bytes']  += $o['bytes'];
				$objects[$profile]['epochs'] += $o['epochs'];
			}
		}
		usort($chains, function ($a, $b) { return strcmp($b['chain_id'], $a['chain_id']); });
		usort($archives, [self::class, 'newest_archive_first']);
		return ['chains' => array_slice($chains, 0, $max_chains), 'archives' => $archives, 'objects' => $objects,
			'listings' => $listings, 'error' => $errors ? implode('; ', $errors) : null];
	}

	/** for_node() for one space, whose whole listing is 'listing' (not there when it could not be read). */
	public static function for_space(StorageSpace $space, $max_chains = 20) {
		try {
			list($target, $creds, $bucket) = $space->reach();
		} catch (StorageSpaceException $e) {
			return ['chains' => [], 'archives' => [], 'objects' => [], 'error' => $e->getMessage()];
		}
		$node_prefix = $space->base();
		// This space only, every page of it: backup storage holds one object
		// per offloaded file, and a cap on the whole target would fill with them.
		try {
			$files = S3Signer::list($creds, $bucket, $node_prefix);
		} catch (Exception $e) {
			return ['chains' => [], 'archives' => [], 'objects' => [], 'error' => $space->describe() . ': ' . $e->getMessage()];
		}

		// Gather the manifests, the byte total of each chain's objects, and the
		// object store per profile, in one pass over the listing. Keys read
		// {slug}/{profile}/{chain_id}/{name}, and the profile has to be carried
		// through: it is part of the path a restore reads from, and it names
		// which party's backup this is.
		$manifest_keys = [];
		$manifest_names = [];
		$profiles = [];
		$sizes = [];
		$objects = [];
		foreach ($files as $f) {
			$key = $f['key'];
			if (strpos($key, $node_prefix) !== 0) { continue; }
			$parts = explode('/', substr($key, strlen($node_prefix)));
			if (count($parts) < 3) { continue; }

			list($profile, $dir) = $parts;
			if ($dir === BackupObjects::DIR) {
				// objects/{epoch}/{name}.enc, and one envelope.json per epoch.
				$at = BackupObjects::location_of(implode('/', array_slice($parts, 2)));
				if ($at === null) { continue; }
				$objects[$profile] = $objects[$profile] ?? ['count' => 0, 'bytes' => 0, 'epochs' => []];
				$objects[$profile]['epochs'][$at['epoch']] = true;
				if (!$at['envelope']) {
					$objects[$profile]['count']++;
					$objects[$profile]['bytes'] += (int)$f['size'];
				}
				continue;
			}
			if (strpos($dir, BackupChain::DIR_PREFIX) !== 0) { continue; }

			$sizes[$dir] = ($sizes[$dir] ?? 0) + (int)$f['size'];
			$profiles[$dir] = $profile;
			if (count($parts) === 3 && BackupChain::is_manifest_name(end($parts))) {
				$manifest_names[$dir][end($parts)] = $key;
			}
		}
		// Each chain's newest manifest: a version-3 chain writes one per run.
		foreach ($manifest_names as $dir => $named) {
			$manifest_keys[$dir] = $named[ShelfObject::preferredManifestName((int)$space->key, $node_prefix . $profiles[$dir] . '/' . $dir . '/', array_keys($named))];
		}

		krsort($manifest_keys);            // chain ids sort chronologically by name
		$manifest_keys = array_slice($manifest_keys, 0, $max_chains, true);
		foreach ($objects as &$o) { $o['epochs'] = count($o['epochs']); }
		unset($o);

		$chains = [];
		foreach ($manifest_keys as $chain_id => $key) {
			try {
				$resp = S3Signer::get($creds, $bucket, '/' . ltrim($key, '/'));
			} catch (Exception $e) {
				continue;
			}
			if ((int)($resp['status'] ?? 0) !== 200) { continue; }

			$m = json_decode($resp['body'], true);
			if (!is_array($m) || empty($m['runs'])) { continue; }

			// What the broker recorded for each manifest of the chain: the hash
			// a shell restore checks a manifest against. Absent for a chain
			// written before runs went through the broker.
			$recorded = [];
			foreach (new MultiShelfObject(['space_id' => (int)$space->key, 'chain' => (string)$chain_id, 'completed' => true,
					'pruned' => false, 'deleted' => false]) as $o) {
				$recorded[basename((string)$o->get('svo_key'))] = strtolower((string)$o->get('svo_sha256'));
			}
			$newest_name = basename($key);
			$newest_sha = $recorded[$newest_name] ?? '';

			$runs = [];
			foreach ($m['runs'] as $r) {
				$bytes = 0;
				$by_kind = [];
				$levels = [];
				foreach (($r['artifacts'] ?? []) as $kind => $a) {
					$bytes += (int)($a['bytes'] ?? 0);
					$by_kind[(string)$kind] = (int)($a['bytes'] ?? 0);
					if (isset($a['level'])) { $levels[(string)$kind] = (int)$a['level']; }
				}
				$seq = (int)($r['seq'] ?? count($runs));
				$manifest = ((int)($m['version'] ?? 1) >= BackupChain::PER_RUN_MANIFEST_VERSION)
					? BackupChain::manifest_name($seq) : BackupChain::MANIFEST_NAME;
				$runs[] = [
					'seq'       => $seq,
					'level'     => (int)($r['level'] ?? 1),
					'time'      => (string)($r['time'] ?? ''),
					'bytes'     => $bytes,
					'artifacts' => $by_kind,
					'levels'    => $levels,
					// The run's own manifest and the sha256 recorded when it was
					// written, '' when nothing recorded one.
					'manifest'        => $manifest,
					'manifest_sha256' => isset($manifest_names[$chain_id][$manifest]) ? (string)($recorded[$manifest] ?? '') : '',
				];
			}

			$chains[] = [
				'chain_id' => (string)$chain_id,
				'space_id' => (int)$space->key,
				'space_state' => (string)$space->get('sps_state'),
				'target_name' => (string)$target->get('bkt_name'),
				'version'  => (int)($m['version'] ?? 1),
				'profile'  => (string)($profiles[$chain_id] ?? BackupProfile::MANAGER),
				'created'  => (string)($m['created'] ?? ''),
				'updated'  => (string)($m['updated'] ?? ''),
				'runs'     => $runs,
				'bytes'    => (int)($sizes[$chain_id] ?? 0),
				// The newest manifest in backup storage is not the one recorded
				// when it was written: something other than its run put it there.
				'manifest_mismatch' => $newest_sha !== '' && !hash_equals($newest_sha, hash('sha256', (string)$resp['body'])),
			];
		}

		$archives = self::archives_in($files, $node_prefix, [
			'space_id'    => (int)$space->key,
			'space_state' => (string)$space->get('sps_state'),
			'target_name' => (string)$target->get('bkt_name'),
		]);
		return ['chains' => $chains, 'archives' => $archives, 'objects' => $objects, 'listing' => $files, 'error' => null];
	}

	/**
	 * The standalone archives in one space's listing, newest first.
	 *
	 * Each: ['name', 'key', 'profile', 'time' => unix time from the name, 0 for a name with no
	 * stamp, 'stored' => when the file landed, 'type' => 'project' | 'database', 'encrypted',
	 * 'complete' => whether its key file is there (FleetBackupRetention::is_complete()),
	 * 'bytes' => of the archive and its index, 'index_bytes'], and $space's fields.
	 * Pure: the listing decides everything.
	 */
	public static function archives_in(array $listing, string $node_prefix, array $space): array {
		$loose = [];
		foreach ($listing as $f) {
			$parts = strpos((string)$f['key'], $node_prefix) === 0 ? explode('/', substr((string)$f['key'], strlen($node_prefix))) : [];
			if (count($parts) === 2 && in_array($parts[0], BackupProfile::names(), true)) {
				$loose[$parts[0]][$parts[1]] = $f;
			}
		}
		$out = [];
		foreach ($loose as $profile => $by_name) {
			foreach ($by_name as $name => $f) {
				$name = (string)$name;
				if (!self::is_archive_name($name)) {
					continue;
				}
				$files_of = self::archive_files($name);
				$index_bytes = (int)($by_name[$files_of['index'] ?? '']['size'] ?? 0);
				$out[] = [
					'name'        => $name,
					'key'         => (string)$f['key'],
					'profile'     => (string)$profile,
					'time'        => FleetBackupRetention::start_time_of($name),
					'stored'      => (string)($f['last_modified'] ?? ''),
					'type'        => BackupNaming::restore_type($name),
					'encrypted'   => BackupNaming::is_encrypted($name),
					'complete'    => FleetBackupRetention::is_complete(['name' => $name,
						'keys' => array_filter($files_of, function ($n) use ($by_name) { return isset($by_name[$n]); })]),
					'bytes'       => (int)$f['size'] + $index_bytes,
					'index_bytes' => $index_bytes,
				] + $space;
			}
		}
		usort($out, [self::class, 'newest_archive_first']);
		return $out;
	}

	/** Newest first by the time in the name; the name decides between two of one time. */
	private static function newest_archive_first(array $a, array $b): int {
		return ($b['time'] <=> $a['time']) ?: strcmp($b['name'], $a['name']);
	}

	/** Bytes as a short human string — BackupRunner::human(), the one backup-size format. */
	public static function format_size($bytes) {
		return BackupRunner::human((int)$bytes);
	}

	/**
	 * The runs a Prepare has put on this node, as [chain_id => [seq, ...]]:
	 * each finished stage_chain job says which chain and which run it staged.
	 * Staging is per run (a run needs its own full and incrementals, not the
	 * newest run's), and the node's workspace for a chain keeps what every
	 * Prepare of it fetched, so each staged run stays restorable.
	 */
	public static function staged_runs(ManagedNode $node): array {
		$out = array();
		foreach (new MultiManagementJob(array('node_id' => (int)$node->key, 'job_type' => 'stage_chain', 'status' => 'completed',
				'deleted' => false), array('mjb_management_job_id' => 'DESC'), 100) as $job) {
			$text = JobResultProcessor::script_text((string)$job->get('mjb_output'));
			if (preg_match('/^STAGE_CHAIN=(chain-[0-9_]+)\s*$/m', $text, $c) && preg_match('/^STAGE_SEQ=(\d+)\s*$/m', $text, $q)) {
				$out[$c[1]][(int)$q[1]] = true;
			}
		}
		return array_map(function ($seqs) { return array_keys($seqs); }, $out);
	}
}
