<?php
/**
 * FleetBackupRetention — pruning backup storage this management node owns.
 *
 * This is the one place the manager profile deliberately keeps work OFF the
 * node. A node is handed a write-only credential: it can add its archives and
 * cannot remove any, so a compromised node cannot erase the fleet's backups —
 * which is the first move of any ransomware worth the name, and the exact thing
 * the manager copy exists to survive. Deletion therefore happens here, with a
 * credential that never leaves this machine.
 *
 * It is driven by a LISTING rather than by recorded history, which is the
 * opposite of what BackupRunner does for a site's own backups — deliberately,
 * and for a reason that only holds here. A site listing a shared bucket cannot
 * know which objects are its own; this management node defined the whole
 * {prefix}/{slug}/manager/ path, knows every slug in it, and is the only party
 * that can delete from it. Listing is also strictly safer for this job: it keeps
 * the newest N sets of objects that ACTUALLY EXIST, so a run that failed
 * part-way can never be counted as a restore point.
 *
 * Chains are kept or deleted whole. Deleting the oldest runs of a chain leaves
 * incrementals whose full is gone, which is not a smaller backup — it is no
 * backup, and it looks like a restore point right up until someone needs it.
 *
 * @version 1.22 - prune_objects() takes a time: an offloaded file that landed since stays, for a caller that keeps every
 *                 backup a number of days
 * @version 1.21 - check_shelf() reads each standalone backup's key file: one without it is named, and so are an archive and
 *                 an index that are gone or not the size it records (compare_archive()); shelf_reader() reads key files
 * @version 1.20 - a chain retention leans on is held against its own manifest: one with a file gone releases nothing
 *                 (is_whole()); a manifest that cannot be read lets nothing go in that pass
 * @version 1.19 - a backup is let go only by a verified one that could replace it (its type travels to BackupSafety) and that
 *                 is whole in this pass's listing (is_complete()); the newest pass or fail on a backup is what counts, read
 *                 from every verify job there is, failed ones included; each draining space is released on its own, by
 *                 what it holds
 * @version 1.18 - only a verify of this node's own copies protects or releases them: one of the site's own
 *                 backups, sent from the Backups tab, says nothing about them
 * @version 1.17 - object_store() and index_links() take the node's recovery fingerprint: an epoch's
 *                 current envelope is the one re-sealed to that key when the folder holds it, else
 *                 the newest written
 * @version 1.16 - prune() reads each object's own lock date before a surplus point goes (lock_holds()): a point
 *                 held longer than the target's setting says is kept whole until every object is free
 * @version 1.15 - check_shelf() reads every restore point's index in each held chain, not only the newest, and
 *                 names the restore points that cannot bring back what backup storage lacks (compare_chain_indexes)
 * @version 1.14 - check_shelf() also answers 'missing': every location an index it read marks stored that the
 *                 listing lacks, which the next run is told so it stores those objects again
 * @version 1.13 - object lock (specs/storage_targets.md F8): a surplus point any of whose objects the lock still holds
 *                 is kept whole, for a pass after its date; an object or envelope still held is left, not counted
 * @version 1.12 - a deleted object's ledger row is kept, marked pruned by retention; a chain's newest manifest is
 *                 read whatever its version, and every envelope of an emptied epoch goes with it
 *                 (specs/storage_targets.md WP5)
 * @version 1.11 - prune() deletes only what BackupSafety allows (specs/storage_targets.md F1, F3): the node's newest
 *                 verified chain and everything newer stay, the newest stays, and a point goes only once a pass
 *                 CONFIRM_HOURS earlier found it surplus too (recorded on its space, sps_surplus); the verified
 *                 floor is read from the verify jobs, so a space that cannot be listed never lowers it
 * @version 1.10 - object_store() reads object keys through BackupObjects::location_of(), so offloaded mail is kept and pruned like files
 * @version 1.9 - prune() orders every space's points newest first before the window is applied; a draining space
 *                is released only by a verify sent after the active space was (re)opened
 * @version 1.8 - prune() works across every storage space of the node, each point deleted from its own space's
 *                target; a draining space is kept whole until the active space holds a verified chain, then ages
 *                out and is retired once empty; newest_landed() reads one space (specs/storage_targets.md WP4)
 * @version 1.7 - prune() refuses a node in an install state: a copy's row names its source's storage
 *                (site_copy.md WP5)
 * @version 1.6 - prune() keeps $keep_days days of restore points by BackupRunner::surplus(), the rule a
 *                site's own retention uses, instead of a count; newest_landed() is the backup storage
 *                listing taken after a node reports success
 * @version 1.5 - check_shelf() also reads every standalone full's index and requires its stored
 *                objects in backup storage, as it does a chain's newest run's; the two families are
 *                checked by the same rule (compare_index)
 * @version 1.4.1 - an objects index that cannot be read, newest or older, ends the object prune with
 *                  nothing deleted: a transient read failure never costs a retained run its objects
 * @version 1.4 - the object family (specs/implemented/backup_offloaded_files.md § Retention): group() files
 *                nothing under objects/ as a restore point; prune_objects() deletes an object only
 *                when no retained run's index names its backup storage location and it landed before the
 *                newest retained run, and an emptied epoch's envelope with it (never the newest
 *                epoch's); check_shelf() reads each chain's newest index and requires every object
 *                it marks stored to be in backup storage at its recorded size, with its epoch envelope.
 *                index_links() picks the newest index and every envelope for the run request.
 * @version 1.3 - check_shelf() answers in two parts: what is wrong with the backups it read, and
 *                which manifests it could not read this pass — a transport error is reported by the
 *                pass, never stamped as an incomplete backup; the reader is injectable for the test
 * @version 1.2 - the backup storage check: every artifact a chain's manifest names must be in backup storage at the
 *                recorded size, and the manifest must carry its envelope. compare_manifest is the pure
 *                rule; check_shelf reads each manifest off the listing prune() already takes
 * @version 1.1 - the pass also sizes backup storage, from the listing it already takes: the hosted
 *                tier's storage allowance needs no meter of its own
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/S3Signer.php'));
require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
require_once(PathHelper::getIncludePath('includes/BackupEnvelope.php'));
require_once(PathHelper::getIncludePath('includes/BackupChain.php'));
require_once(PathHelper::getIncludePath('includes/BackupObjects.php'));
require_once(PathHelper::getIncludePath('includes/BackupNaming.php'));

class FleetBackupRetention {

	/**
	 * Prune one node's manager-profile backups to $keep_days days of restore
	 * points, across every storage space that holds them — the rule is
	 * BackupRunner::surplus(), the one a site's own retention uses: every
	 * point started inside the window, plus the newest one started before it.
	 * Each point is deleted from its own space's target.
	 *
	 * What the window finds surplus goes only as BackupSafety allows: the
	 * newest backup a verify passed (verified_chains()) and everything newer
	 * stay, the newest point and the newest whole site stay, and a point is
	 * deleted only once a pass CONFIRM_HOURS earlier found it surplus too. Each
	 * space records what was found surplus in it
	 * (StorageSpace::record_surplus()). Only a point whose files are all there
	 * (is_complete()) counts as a backup in any of this; one that is not takes
	 * no backup's place and ages out like the rest.
	 *
	 * A space the node was moved away from (draining) is kept whole until the
	 * node's active space holds a backup a verify has passed that could replace
	 * everything filed in it, so there is never a night with no restorable copy
	 * anywhere (specs/storage_targets.md §5): a database-only pass lets go of a
	 * space of database-only backups, and of no other. After that its points
	 * age out by the same rule; once none is left, the rest of it (offloaded
	 * files no kept run names) goes too, and an empty draining space is
	 * retired.
	 *
	 * Called immediately BEFORE dispatching that node's next run, which is the
	 * right moment for two reasons: it is once per backup cycle rather than once
	 * per scheduler tick, and everything it counts is already confirmed present
	 * in the bucket.
	 *
	 * The result also carries what the listing of the ACTIVE space SAW —
	 * `listed` and `newest_object_time` — because the listing is the bucket's
	 * own testimony about where this node's backups land, taken with this
	 * management node's credential. The scheduler stamps it on the node, and
	 * the health check compares it against what the node claims: a node that
	 * reports success while nothing new lands in backup storage is the one
	 * failure the node's own reporting can never admit to.
	 *
	 * It also SIZES backup storage, from the same listings: `bytes` is what is
	 * left in every space after the prune, what the customer is keeping, and
	 * what the hosted tier's storage allowance is measured against.
	 *
	 * The active space's listing comes back too (`objects`, less what was
	 * pruned, the `base` it was taken under and the `space`) so the backup
	 * storage check and the run request read from the same testimony without
	 * listing again.
	 *
	 * @return array{kept:int, pruned:int, deleted_objects:int, error:string,
	 *               listed:bool, newest_object_time:string, bytes:int,
	 *               objects:array, base:string, space:?StorageSpace, retired:int}
	 */
	public static function prune($node, $keep_days, $read = null, $now = null) {
		$now = ($now === null) ? time() : (int)$now;
		$result = array('kept' => 0, 'pruned' => 0, 'deleted_objects' => 0, 'error' => '',
			'listed' => false, 'newest_object_time' => '', 'bytes' => 0, 'objects' => array(), 'base' => '',
			'space' => null, 'retired' => 0);

		// A node in an install state is never pruned from here. A dormant
		// copy's backups are its source's, and pruning them would delete the
		// source's restore points under the copy's schedule.
		if (!ManagedNode::is_operational_from($node)) {
			$result['error'] = 'not a working node (' . $node->get('mgn_install_state') . '), so its storage is not pruned';
			return $result;
		}

		$errors = array();
		$listed = array();     // space id => point name => first found surplus, for this pass to record
		$decided = false;
		$segment = BackupProfile::path_segment(BackupProfile::MANAGER) . '/';
		$spaces = array();     // space id => [space, creds, bucket, base, objects, groups, held]
		$active = null;
		foreach (StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$node->key) as $space) {
			try {
				list($target, $creds, $bucket) = $space->reach();
				$base = $space->base() . $segment;
				$objects = S3Signer::list($creds, $bucket, $base);
				if (!is_array($objects)) {
					throw new Exception('backup storage could not be listed');
				}
				$spaces[(int)$space->key] = array('space' => $space, 'target' => $target, 'creds' => $creds, 'bucket' => $bucket,
					'base' => $base, 'objects' => $objects, 'groups' => self::group($objects, $base));
				if ($space->is_active()) { $active = (int)$space->key; }
			} catch (Throwable $e) {
				// A space that cannot be listed is left alone this pass: its
				// points are unknown, so nothing is judged surplus against it.
				$errors[] = $space->describe() . ': ' . $e->getMessage();
			}
		}
		if ($active !== null) {
			$result['listed'] = true;
			$result['space'] = $spaces[$active]['space'];
			$result['base'] = $spaces[$active]['base'];
			$result['newest_object_time'] = self::newest_object_time($spaces[$active]['objects']);
		}
		// Whether a point holds all its files, by its own manifest: asked of the
		// one or two that would let others go.
		$whole_of = array();
		$whole = function (string $item) use ($spaces, $read, &$whole_of): ?bool {
			if (!array_key_exists($item, $whole_of)) {
				list($id, $name) = explode('|', $item, 2);
				$sp = $spaces[(int)$id];
				$present = array();
				foreach ($sp['objects'] as $obj) {
					$key = (string)($obj['key'] ?? $obj['Key'] ?? '');
					$size = $obj['size'] ?? $obj['Size'] ?? null;
					if (dirname($key) . '/' === $sp['base'] . $name . '/') { $present[basename($key)] = is_numeric($size) ? (int)$size : null; }
				}
				$whole_of[$item] = self::is_whole($name, $present, $sp['base'] . $name . '/', (int)$id,
					$read ?? self::shelf_reader($sp['creds'], $sp['bucket']));
			}
			return $whole_of[$item];
		};
		// Each draining space is let go on its own, by what is filed in it.
		$passed = null;
		foreach ($spaces as $id => $sp) {
			$spaces[$id]['held'] = false;
			if (!$sp['space']->is_draining()) { continue; }
			$passed = $passed ?? ($active === null ? '' : self::active_verified($node, $spaces[$active]['space'], $spaces[$active]['groups'],
				function (string $name) use ($whole, $active) { return $whole($active . '|' . $name) === true; }));
			$spaces[$id]['held'] = !BackupSafety::releases($passed, array_map(array(self::class, 'type_of'), array_keys($sp['groups'])));
		}

		try {
			$verified = self::verified_chains($node);
			// One window across every space: a point's age is its name's stamp,
			// wherever it lives.
			$points = array();
			foreach ($spaces as $id => $sp) {
				foreach ($sp['groups'] as $name => $group) {
					$points[] = array('item' => $id . '|' . $name, 'time' => self::start_time_of($name),
						'type' => self::type_of($name), 'complete' => self::is_complete($group),
						'verified' => !empty($verified[$id . '|' . $name]) || !empty($verified['|' . $name]));
				}
			}
			// surplus() reads its points newest first: the first one before the
			// window is the one kept. Across spaces that order is not given.
			usort($points, function ($x, $y) { return $y['time'] <=> $x['time'] ?: strcmp($y['item'], $x['item']); });
			$listed_before = array();
			foreach ($spaces as $id => $sp) {
				foreach ($sp['space']->surplus_listed() as $name => $first) {
					$listed_before[$id . '|' . $name] = $first;
				}
			}
			// Every backup that ever passed, from the verify jobs alone (its start
			// is in its name). Its files may be gone, a later verify may have
			// failed, its space may not have been listed this pass: it can then
			// still hold what is newer than it, and let go of nothing.
			$passes = array();
			foreach (array_keys($verified) as $key) {
				$name = substr($key, strpos($key, '|') + 1);
				if (self::start_time_of($name) > 0) {
					$passes[] = array('item' => $key, 'time' => self::start_time_of($name), 'type' => self::type_of($name),
						'verified' => true, 'complete' => false);
				}
			}
			$decision = BackupSafety::confirm($points, BackupRunner::surplus($points, $keep_days, $now), $listed_before, $now, $passes, $whole);
			if (in_array('unseen', $decision['held'], true)) {
				$errors[] = 'the newest backups could not be read in backup storage, so none was let go';
			}
			$surplus_items = array_flip($decision['delete']);
			$decided = true;
			$result['kept'] = count($points) - count($surplus_items);
			foreach ($decision['listed'] as $item => $first) {
				list($sid, $name) = explode('|', $item, 2);
				$listed[(int)$sid][$name] = $first;
			}

			// Deletes one key; false when object lock still holds it, which a
			// pass after its date deletes (F8).
			$deleter = function (array $sp) {
				return function ($key) use ($sp) {
					$resp = S3Signer::delete($sp['creds'], $sp['bucket'], '/' . ltrim($key, '/'));
					$status = (int)($resp['status'] ?? 0);
					if ($status === S3Signer::LOCKED) {
						return false;
					}
					// 404 is the state we were asking for.
					if (($status < 200 || $status >= 300) && $status !== 404) {
						throw new Exception('HTTP ' . $status . ' deleting ' . $key);
					}
					// The broker's ledger keeps the row, marked with when and why.
					$row = ShelfObject::forKey((int)$sp['space']->key, ltrim((string)$key, '/'));
					if ($row !== null) {
						$row->markPruned(ShelfObject::PRUNED_RETENTION);
					}
				};
			};

			foreach ($spaces as $id => &$sp) {
				$held = $sp['held'];
				$delete = $deleter($sp);
				$sp['pruned_keys'] = array();
				$kept_groups = array();
				$written = self::written_times($sp['objects']);
				foreach ($sp['groups'] as $name => $group) {
					if (!isset($surplus_items[$id . '|' . $name]) || $held) {
						$kept_groups[] = $group;
						continue;
					}
					// A point is deleted whole or not at all: while object lock
					// holds any of it, it stays, surplus, for a pass after that
					// date — and is kept for what the object store keeps (F8).
					$newest = 0;
					foreach ($group['keys'] as $key) {
						$newest = max($newest, $written[$key] ?? 0);
					}
					if ($sp['target']->held_until($newest ?: $now) > $now) {
						$kept_groups[] = $group;
						continue;
					}
					// The target's setting says how long what is written NOW is
					// held. What is stored may be held longer: written by another
					// management node, or before the setting was lowered. The
					// objects' own dates decide.
					if (self::lock_holds($sp, $group['keys'], $written, $now)) {
						$kept_groups[] = $group;
						continue;
					}
					$stopped = false;
					foreach ($group['keys'] as $key) {
						if ($delete($key) === false) {
							// The clocks disagree by more than the margin: the
							// rest of the point waits, still surplus, for a later
							// pass; what was deleted answers 404 then.
							$stopped = true;
							break;
						}
						$result['deleted_objects']++;
						$sp['pruned_keys'][$key] = true;
					}
					if ($stopped) {
						$kept_groups[] = $group;
						continue;
					}
					unset($listed[$id][$name]);
					$result['pruned']++;
				}
				if ($held) {
					continue;
				}
				if ($sp['space']->is_draining() && !$kept_groups) {
					// No run of this space is kept, so nothing left in it is
					// needed: the offloaded files and envelopes go with it.
					foreach ($sp['objects'] as $obj) {
						$key = is_array($obj) ? (string)($obj['key'] ?? $obj['Key'] ?? '') : '';
						if ($key === '' || isset($sp['pruned_keys'][$key]) || strpos($key, $sp['base']) !== 0) { continue; }
						if ($delete($key) === false) { continue; }
						$result['deleted_objects']++;
						$sp['pruned_keys'][$key] = true;
					}
				} else {
					// The third family: offloaded files no retained run names any
					// more. Judged from the runs that are LEFT, so it runs after
					// the groups.
					$reader = $read ?? self::shelf_reader($sp['creds'], $sp['bucket']);
					foreach (self::prune_objects($sp['objects'], $sp['base'], $kept_groups, $reader, $delete) as $key) {
						$result['deleted_objects']++;
						$sp['pruned_keys'][$key] = true;
					}
				}
			}
			unset($sp);
		} catch (Throwable $e) {
			// A shelf that could not be pruned is not a reason to skip the backup
			// that was about to run. Too many restore points is a bill; no backup
			// is an outage.
			$errors[] = $e->getMessage();
			error_log('FleetBackupRetention: pruning failed for node '
				. $node->get('mgn_slug') . ': ' . $e->getMessage());
		}

		// What each listed space found surplus, for the next pass to confirm.
		// A space that could not be listed keeps what it had, and so does every
		// space when the pass failed before it decided anything.
		foreach ($decided ? $spaces : array() as $id => $sp) {
			try {
				$sp['space']->record_surplus($listed[$id] ?? array());
			} catch (Throwable $e) {
				$errors[] = $sp['space']->describe() . ': could not record what is surplus: ' . $e->getMessage();
			}
		}

		// Sized from what is LEFT in every space, so the figure is what this
		// node is keeping rather than what it briefly held. Objects the
		// provider reported no size for count as nothing: an under-count trips
		// an allowance late, and an invented number trips it wrongly.
		foreach ($spaces as $id => $sp) {
			$pruned_keys = $sp['pruned_keys'] ?? array();
			$result['bytes'] += self::total_bytes($sp['objects'], $pruned_keys);
			$left = 0;
			foreach ($sp['objects'] as $obj) {
				$key = is_array($obj) ? (string)($obj['key'] ?? $obj['Key'] ?? '') : '';
				if ($key === '' || isset($pruned_keys[$key])) { continue; }
				$left++;
				if ($id === $active) { $result['objects'][] = $obj; }
			}
			// Retired only once the whole folder is empty: a site's own backups
			// beside ours keep it claimed.
			if ($left === 0 && $sp['space']->is_draining() && !$sp['held'] && $sp['space']->is_empty()) {
				$sp['space']->retire();
				$result['retired']++;
			}
		}
		$result['error'] = implode('; ', $errors);
		return $result;
	}

	/**
	 * Every backup of this node a verify has ever passed: 'space id|name' =>
	 * whether the pass still stands. The name is the one the backup is filed
	 * under: a chain's folder, or a standalone archive's file name. A verify
	 * sent before verifies named their space gives '|name'.
	 *
	 * The newest pass or fail on a backup is what counts, for a chain the
	 * newest on each of its runs, so a chain stands while any of its runs does.
	 * A fail that names no run, or no space, is taken for all of them. A skip
	 * changes nothing, nor does a job that never judged the backup (refused,
	 * timed out).
	 *
	 * Read from all of the node's verify jobs, however old: a node verified
	 * daily has hundreds newer than the one that matters. A bad backup is
	 * reported by a job that failed, a good one only by a job that completed.
	 * The copies this management node took only (a job that names no profile
	 * read one, sign_chain_links()): the site's own backups can be verified
	 * from here too, and those are not what this retention keeps or deletes.
	 *
	 * $since reads only the verifies sent from that time on (UTC).
	 */
	public static function verified_chains($node, ?string $since = null): array {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT mjb_parameters, mjb_result FROM mjb_management_jobs
			WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'verify_backup' AND mjb_delete_time IS NULL
			  AND ((mjb_status = 'completed' AND mjb_result->>'verify_status' = 'pass')
			    OR (mjb_status IN ('completed', 'failed') AND mjb_result->>'verify_status' = 'fail'))
			  AND COALESCE(NULLIF(trim(mjb_parameters->>'profile'), ''), 'manager') = ?"
			. ($since !== null ? ' AND mjb_create_time >= ?' : '') . "
			ORDER BY mjb_management_job_id");
		$q->execute(array_merge(array((int)$node->key, BackupProfile::MANAGER), $since !== null ? array($since) : array()));
		$standing = array();   // name => space id ('' when not named) => run ('' when not named) => true
		$out = array();
		while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
			$params = (array)json_decode((string)$row['mjb_parameters'], true);
			$res = (array)json_decode((string)$row['mjb_result'], true);
			$chain = (string)($params['chain_id'] ?? '');
			$name = $chain !== '' ? $chain : (string)($params['filename'] ?? '');
			if ($name === '') { continue; }
			$space = (int)($params['space_id'] ?? 0) ?: '';
			$run = ($chain !== '' && preg_match('#/(\d+)\z#', (string)($res['run'] ?? ''), $m)) ? $m[1] : '';
			if ($res['verify_status'] === 'pass') {
				$standing[$name][$space][$run] = true;
				$out[$space . '|' . $name] = true;
				continue;
			}
			// A result stored before 'verdict' was: one without a verdict has no level.
			if (!($res['verdict'] ?? (int)($res['level'] ?? 0) > 0)) { continue; }
			foreach (array_keys($standing[$name] ?? array()) as $at) {
				if ($space !== '' && $at !== '' && $at !== $space) { continue; }
				if ($run === '') {
					$standing[$name][$at] = array();
				} else {
					unset($standing[$name][$at][$run], $standing[$name][$at]['']);
				}
				$out[$at . '|' . $name] = (bool)$standing[$name][$at];
			}
		}
		return $out;
	}

	/**
	 * What the node's active space has proven since it became active: 'project'
	 * when it holds a whole-site backup whose verify stands, 'database' when
	 * only a database-only one, '' for none. The verify job names the space it
	 * read (space_id), and a pass sent after the space was (re)opened means the
	 * space holds a restore point of its own, provided its files are all there
	 * still ($groups, the space's listing as group() files it, and $whole,
	 * fn(string $name): bool, by its manifest: is_whole()). A pass from an
	 * earlier time the node backed up there says nothing about now.
	 */
	public static function active_verified($node, ?StorageSpace $active, array $groups, callable $whole): string {
		$passed = '';
		if ($active === null) {
			return $passed;
		}
		foreach (array_keys(array_filter(self::verified_chains($node, (string)$active->get('sps_opened_time')))) as $key) {
			list($space, $name) = explode('|', $key, 2);
			if ((int)$space !== (int)$active->key || !isset($groups[$name]) || !self::is_complete($groups[$name]) || !$whole((string)$name)) {
				continue;
			}
			if (self::type_of($name) === 'project') {
				return 'project';
			}
			$passed = self::type_of($name);
		}
		return $passed;
	}

	/**
	 * What a restore point brings back, by the name it is filed under:
	 * 'project' for a whole site (a chain always is one), 'database' for a
	 * database alone, '' for a name that is no backup's.
	 */
	public static function type_of($name): string {
		return BackupNaming::restore_type($name)
			?: (strpos((string)$name, BackupChain::DIR_PREFIX) === 0 ? 'project' : '');
	}

	/**
	 * Whether a restore point, as group() files it, has every file a restore
	 * starts from: a chain its manifest, an archive the archive itself and,
	 * when it is encrypted, its key file. What an interrupted run or a delete
	 * by hand leaves behind has not, and is no backup.
	 */
	public static function is_complete(array $group): bool {
		$name = (string)$group['name'];
		$files = array_map('basename', $group['keys']);
		if (BackupNaming::is_backup($name)) {
			return in_array($name, $files, true)
				&& (!BackupNaming::is_encrypted($name) || in_array(BackupEnvelope::sidecar_name($name), $files, true));
		}
		return self::type_of($name) !== '' && BackupChain::newest_manifest_name($files) !== '';
	}

	/**
	 * Whether a restore point that is complete by its file names holds what its
	 * own manifest names, at the recorded sizes. Files are listed and deleted by
	 * name, a chain's archives before its manifest: a delete by hand that stops
	 * halfway leaves a folder that looks complete and restores nothing. Asked
	 * before a point lets another one go. A standalone archive names nothing
	 * else and is not read. Null when storage did not answer.
	 *
	 * @param array    $present the folder's files, bare name => bytes, null for a size not known
	 * @param string   $dir_key the folder's key, ending in '/'
	 * @param callable $read    shelf_reader(), or a test's
	 */
	public static function is_whole(string $name, array $present, string $dir_key, int $space_id, callable $read): ?bool {
		if (strpos($name, BackupChain::DIR_PREFIX) !== 0) {
			return true;
		}
		$manifest_name = ShelfObject::preferredManifestName($space_id, $dir_key, array_keys($present));
		if ($manifest_name === '') {
			return false;
		}
		try {
			$manifest = $read($dir_key . $manifest_name);
		} catch (BackupChainException $e) {
			return false;   // it came, and is no manifest
		} catch (Throwable $e) {
			return (int)$e->getCode() === 404 ? false : null;
		}
		return is_array($manifest) && !empty($manifest['runs']) && self::compare_manifest($manifest, $present) === '';
	}

	/**
	 * When something last landed in one space's manager-profile backups,
	 * listed with this management node's credential — UTC 'Y-m-d H:i:s', or
	 * '' for an empty prefix. Throws when the space cannot be listed.
	 *
	 * prune()'s listing runs before a run is dispatched, so it cannot see that
	 * run's upload; this is the same testimony taken after the node reports.
	 */
	public static function newest_landed(StorageSpace $space) {
		list($target, $creds, $bucket) = $space->reach();
		$base = $space->base() . BackupProfile::path_segment(BackupProfile::MANAGER) . '/';
		$objects = S3Signer::list($creds, $bucket, $base);
		if (!is_array($objects)) {
			throw new Exception('backup storage could not be listed');
		}
		return self::newest_object_time($objects);
	}

	/**
	 * Group a listing into restore points, newest first.
	 *
	 * A chain is one group keyed by its directory, whatever it holds — that is
	 * what makes deletion chain-atomic by construction rather than by a rule
	 * someone has to remember. A standalone archive is one group with its
	 * envelope, because an archive without its envelope is unreadable noise and
	 * an envelope without its archive is a restore point that is not there.
	 *
	 * Groups sort by the timestamp in their name — chain directories are
	 * chain-YYYYMMDD_HHMMSS and standalone archives carry the same stamp. The
	 * stamp rather than the whole name, because the two families have different
	 * prefixes ('chain-' vs the slug): a name sort would order a mixed shelf by
	 * family, and after a mode switch every archive of one family would outrank
	 * every archive of the other regardless of age — old fulls hogging the keep
	 * slots forever while newer chains get pruned. And the stamp rather than the
	 * provider's last-modified, which reflects when an object was WRITTEN — a
	 * chain still being extended would keep jumping to the front of a list that
	 * is meant to be ordered by when it started.
	 */
	public static function group(array $objects, $base) {
		$groups = array();

		// Standalone archives first, by stem, so an objects index (which
		// carries the stem and not the archive suffix) can be filed with its
		// archive and its envelope.
		$archives_by_stem = array();
		foreach ($objects as $obj) {
			$key = is_array($obj) ? (string)($obj['key'] ?? $obj['Key'] ?? '') : (string)$obj;
			if ($key === '' || strpos($key, $base) !== 0) { continue; }
			$rel = substr($key, strlen($base));
			if ($rel === '' || strpos($rel, '/') !== false || !BackupNaming::is_backup($rel)) { continue; }
			$ext = BackupNaming::extension_of($rel);
			$archives_by_stem[substr($rel, 0, -strlen($ext))] = $rel;
		}

		foreach ($objects as $obj) {
			$key = is_array($obj) ? (string)($obj['key'] ?? $obj['Key'] ?? '') : (string)$obj;
			if ($key === '' || strpos($key, $base) !== 0) {
				continue;
			}
			$rel = substr($key, strlen($base));
			if ($rel === '') { continue; }

			$slash = strpos($rel, '/');
			if ($slash !== false) {
				// Anything inside a directory belongs to that directory's group.
				$name = substr($rel, 0, $slash);
				// Except the object store: objects/ is not a restore point, and
				// filed as one it would carry no stamp, sort oldest, and be the
				// first thing pruned. Its own rule is prune_objects().
				if ($name === BackupObjects::DIR) { continue; }
			} else {
				// A standalone archive and its envelope share a group. The sidecar
				// suffix is stripped so the two land together.
				$name = $rel;
				if (BackupEnvelope::is_sidecar_name($name)) {
					$name = substr($name, 0, -strlen(BackupEnvelope::SIDECAR_SUFFIX));
				} elseif (BackupNaming::is_index($name)) {
					$stem = BackupNaming::archive_stem_for_index($name);
					$name = $archives_by_stem[$stem] ?? $name;
				}
			}

			if (!isset($groups[$name])) {
				$groups[$name] = array('name' => $name, 'keys' => array());
			}
			$groups[$name]['keys'][] = $key;
		}

		// Newest first. Name as tiebreak, for a deterministic order between two
		// groups sharing a stamp.
		uksort($groups, function ($a, $b) {
			return strcmp(self::stamp_of($b) . $b, self::stamp_of($a) . $a);
		});
		return $groups;
	}

	/**
	 * The YYYYMMDD_HHMMSS stamp in a group name. A name with no stamp sorts as
	 * the oldest thing in backup storage: it is not a restore point this code ever
	 * wrote, so it must not occupy a keep slot that a real one needs.
	 */
	private static function stamp_of($name) {
		return preg_match('/\d{8}_\d{6}/', (string)$name, $m) ? $m[0] : '00000000_000000';
	}

	/** When a group started, as a unix time from its name's stamp; 0 for no stamp. */
	public static function start_time_of($name) {
		if (!preg_match('/(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})/', (string)$name, $m)) { return 0; }
		return (int)gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
	}

	/**
	 * The bytes a listing accounts for, ignoring the keys just deleted.
	 */
	public static function total_bytes(array $objects, array $skip_keys = array()) {
		$total = 0;
		foreach ($objects as $obj) {
			if (!is_array($obj)) { continue; }
			$key = (string)($obj['key'] ?? $obj['Key'] ?? '');
			if ($key !== '' && isset($skip_keys[$key])) { continue; }
			$size = $obj['size'] ?? $obj['Size'] ?? null;
			if (is_numeric($size)) { $total += (int)$size; }
		}
		return $total;
	}

	/**
	 * When something last LANDED in this backup storage, from the provider's
	 * last-modified stamps — UTC 'Y-m-d H:i:s', or '' for an empty listing.
	 *
	 * The write time rather than the name stamp on purpose: a chain directory
	 * keeps its start stamp for its whole life, but every run that extends it
	 * writes new objects — so the newest write is when a backup last actually
	 * arrived, which is the fact the node's own reporting cannot fake.
	 */
	public static function newest_object_time(array $objects) {
		$newest = 0;
		foreach ($objects as $obj) {
			$lm = is_array($obj) ? (string)($obj['last_modified'] ?? '') : '';
			if ($lm === '') { continue; }
			$ts = strtotime($lm);
			if ($ts !== false && $ts > $newest) { $newest = $ts; }
		}
		return $newest > 0 ? gmdate('Y-m-d H:i:s', $newest) : '';
	}

	/**
	 * The backup storage check — level 1 of backup verification, and free: is every
	 * backup in this node's backup storage whole?
	 *
	 * For every chain the listing holds a manifest for, the manifest is read
	 * (one small GET each) and compared to the listing: every artifact it names
	 * must be present at the recorded size, and it must carry its envelope, or
	 * there is no key to recover. This catches a partial upload, an object
	 * deleted out from under retention, and a manifest rewritten after its
	 * artifacts were pruned — three ways a backup can look present on the
	 * dashboard and be nothing when it is needed.
	 *
	 * A standalone backup is held against its key file the same way
	 * (compare_archive()), one small GET each: without the key file nobody can
	 * open the archive.
	 *
	 * Offloaded files are checked the same way for both families: every run's
	 * index of each chain — each one a restore point backup storage still
	 * holds — and the index beside each standalone full, is read, and every
	 * object it marks stored must be in backup storage at its recorded size
	 * under an epoch whose envelope is there. A problem names the restore
	 * points that cannot bring the object back.
	 *
	 * Two answers, kept apart because they mean different things:
	 *
	 *   problem  what is wrong with a backup whose manifest WAS read — one line
	 *            naming it, '' when every backup read is whole. A fact about
	 *            backup storage, stamped on the node's card.
	 *   unread   manifests and key files that could not be fetched this pass (a transport
	 *            error, an HTTP status) — one line naming them, '' when all
	 *            were read. A fact about this pass, not backup storage: reported in
	 *            the pass and never stamped, so a network blip is not shown as
	 *            an incomplete backup.
	 *   missing  every object location (epoch/name) an index that WAS read
	 *            marks stored and the listing does not hold, sorted. Proven
	 *            absent only as far as the listing is complete: the caller
	 *            hands it on only from a listing that completed.
	 *
	 * Nothing here deletes or retries.
	 *
	 * @param array  $objects The listing under $base, as prune() returned it
	 * @param string $base    The manager-profile prefix the listing was taken under
	 * @param callable|null $read fn(string $key): array — the decoded manifest, index or
	 *                      key file, or throws; defaults to a signed GET from the bucket
	 * @return array{problem:string, unread:string, missing:string[]}
	 */
	public static function check_shelf(array $objects, $base, array $creds, $bucket, $read = null, $space_id = 0) {
		$base = rtrim((string)$base, '/') . '/';
		$present = array();      // chain dir => [name => size]
		$manifests = array();    // chain dir => manifest key
		$standalone = array();   // index key => the archive's name, for a standalone full
		$loose = array();        // the files directly in the folder: name => size
		foreach ($objects as $obj) {
			if (!is_array($obj)) { continue; }
			$key = (string)($obj['key'] ?? $obj['Key'] ?? '');
			if ($key === '' || strpos($key, $base) !== 0) { continue; }
			$rel = substr($key, strlen($base));
			$parts = explode('/', $rel);
			$size = $obj['size'] ?? $obj['Size'] ?? null;
			if (count($parts) === 1) {
				$loose[$rel] = is_numeric($size) ? (int)$size : null;
				if (BackupNaming::is_index($rel)) { $standalone[$key] = BackupNaming::archive_stem_for_index($rel); }
				continue;
			}
			if (count($parts) !== 2 || strpos($parts[0], BackupChain::DIR_PREFIX) !== 0) { continue; }
			list($dir, $name) = $parts;
			$present[$dir][$name] = is_numeric($size) ? (int)$size : null;
		}
		// Each chain's newest manifest: a version-3 chain writes one per run.
		foreach ($present as $dir => $names) {
			$newest = ShelfObject::preferredManifestName((int)$space_id, $base . $dir . '/', array_keys($names));
			if ($newest !== '') {
				$manifests[$dir] = $base . $dir . '/' . $newest;
			}
		}
		$store = self::object_store($objects, $base);

		if ($read === null) {
			$read = self::shelf_reader($creds, $bucket);
		}

		$problems = array();
		$unread = array();
		$missing = array();
		ksort($manifests);
		foreach ($manifests as $dir => $key) {
			try {
				$manifest = $read($key);
				if (!is_array($manifest)) {
					throw new Exception('not a manifest');
				}
			} catch (Throwable $e) {
				$unread[] = 'the manifest of the backup set ' . self::set_words($dir, null)
					. ' could not be read (' . $e->getMessage() . ')';
				continue;
			}
			$problem = self::compare_manifest($manifest, $present[$dir] ?? array());
			if ($problem !== '') {
				$problems[] = $problem;
				continue;
			}
			// Every run's objects index: each is a restore point backup storage
			// holds, and every object it marks stored must be there at its
			// recorded size, under an epoch whose envelope is there. One small
			// GET per run; no per-object request, the listing already carries
			// key and size.
			$read_runs = array();
			foreach (($manifest['runs'] ?? array()) as $run) {
				$index_name = (string)($run['artifacts']['objects']['name'] ?? '');
				if ($index_name === '') { continue; }
				try {
					$index = $read($base . $dir . '/' . $index_name);
					if (!is_array($index)) {
						throw new Exception('not an objects index');
					}
				} catch (Throwable $e) {
					$unread[] = 'the offloaded-files index of the backup set ' . self::set_words($dir, $manifest)
						. ' could not be read (' . $e->getMessage() . ')' . str_replace(' in its', ', for its', self::point_words(array((string)($run['time'] ?? ''))));
					continue;
				}
				$read_runs[] = array('time' => (string)($run['time'] ?? ''), 'index' => $index);
			}
			$problem = self::compare_chain_indexes($read_runs, $store['objects'], $store['envelopes'], self::set_words($dir, $manifest), $missing);
			if ($problem !== '') {
				$problems[] = $problem;
			}
		}

		// A standalone backup against its key file.
		ksort($loose);
		foreach (array_keys($loose) as $name) {
			$name = (string)$name;
			if (!BackupNaming::is_encrypted($name)) { continue; }
			$key_file = null;
			if (array_key_exists(BackupEnvelope::sidecar_name($name), $loose)) {
				try {
					$key_file = $read($base . BackupEnvelope::sidecar_name($name));
					if (!is_array($key_file)) {
						throw new Exception('not a key file');
					}
				} catch (BackupEnvelopeException $e) {
					// It came, and is no key file: that is the backup's state, not this pass's.
					$problems[] = self::archive_words($name) . ' has a key file that does not read, so nobody can open it';
					continue;
				} catch (Throwable $e) {
					$unread[] = 'the key file of ' . self::archive_words($name) . ' could not be read (' . $e->getMessage() . ')';
					continue;
				}
			}
			$bad_index = false;
			$problem = self::compare_archive($name, $key_file, $loose, $bad_index);
			if ($problem !== '') {
				$problems[] = $problem;
			}
			if ($bad_index) {
				unset($standalone[$base . BackupNaming::index_for_archive($name)]);   // said already
			}
		}

		// A standalone full's index, beside its archive: the same rule.
		ksort($standalone);
		foreach ($standalone as $key => $stem) {
			try {
				$index = $read($key);
				if (!is_array($index)) {
					throw new Exception('not an objects index');
				}
			} catch (Throwable $e) {
				$unread[] = 'the offloaded-files index of the backup set ' . self::set_words($stem, null)
					. ' could not be read (' . $e->getMessage() . ')';
				continue;
			}
			$problem = self::compare_index($index, $store['objects'], $store['envelopes'], self::set_words($stem, null), $missing);
			if ($problem !== '') {
				$problems[] = $problem;
			}
		}
		$missing = array_keys($missing);
		sort($missing);
		return array('problem' => implode('; ', $problems), 'unread' => implode('; ', $unread), 'missing' => $missing);
	}

	/** The default reader: a signed GET, decoded by name as a gzipped objects index, a key file or a manifest. */
	public static function shelf_reader(array $creds, $bucket) {
		return function ($key) use ($creds, $bucket) {
			$resp = S3Signer::get($creds, $bucket, '/' . ltrim($key, '/'));
			if ((int)($resp['status'] ?? 0) !== 200) {
				throw new Exception('HTTP ' . (int)($resp['status'] ?? 0), (int)($resp['status'] ?? 0));
			}
			$body = (string)($resp['body'] ?? '');
			if (substr($key, -8) === '.json.gz') {
				return BackupObjects::decode_index($body);
			}
			if (BackupEnvelope::is_sidecar_name($key)) {
				return BackupEnvelope::decode($body);
			}
			return BackupChain::decode($body);
		};
	}

	/**
	 * The object store as the listing shows it: objects by shelf location
	 * (epoch/name => ['key', 'size', 'last_modified']); 'envelopes', the key of
	 * each epoch's current envelope; and 'envelope_keys', every envelope key
	 * of each epoch.
	 *
	 * The current envelope is the one re-sealed to $recovery_fpr (the node's
	 * recovery key on record) when the epoch's folder holds it: a key that
	 * comes back after another was used finds its envelope already there, and
	 * that one is not the newest. Otherwise, or with no fingerprint given, the
	 * newest written (the one a re-seal wrote last, else its envelope.json).
	 */
	public static function object_store(array $objects, $base, $recovery_fpr = '') {
		$base = rtrim((string)$base, '/') . '/';
		$out = array('objects' => array(), 'envelopes' => array(), 'envelope_keys' => array());
		$written = array();
		$by_key = '';
		try {
			$by_key = BackupObjects::resealed_envelope_name((string)$recovery_fpr);
		} catch (BackupObjectsException $e) {
			// No fingerprint on record: the newest written is the choice.
		}
		foreach ($objects as $obj) {
			if (!is_array($obj)) { continue; }
			$key = (string)($obj['key'] ?? $obj['Key'] ?? '');
			if ($key === '' || strpos($key, $base . BackupObjects::DIR . '/') !== 0) { continue; }
			$at = BackupObjects::location_of(substr($key, strlen($base . BackupObjects::DIR . '/')));
			if ($at === null) { continue; }
			$epoch = $at['epoch'];
			$size = $obj['size'] ?? $obj['Size'] ?? null;
			if ($at['envelope']) {
				$out['envelope_keys'][$epoch][] = $key;
				// Newest written wins; on a tie a re-sealed name over envelope.json.
				$when = array(($by_key !== '' && $at['file'] === $by_key) ? 1 : 0,
					(string)($obj['last_modified'] ?? $obj['LastModified'] ?? ''), $at['file'] !== BackupObjects::ENVELOPE_NAME ? 1 : 0);
				if (!isset($written[$epoch]) || $when > $written[$epoch]) {
					$written[$epoch] = $when;
					$out['envelopes'][$epoch] = $key;
				}
				continue;
			}
			$name = $at['name'];
			$out['objects'][$epoch . '/' . $name] = array(
				'key'           => $key,
				'size'          => is_numeric($size) ? (int)$size : null,
				'last_modified' => (string)($obj['last_modified'] ?? $obj['LastModified'] ?? ''),
			);
		}
		return $out;
	}

	/**
	 * The object half of the backup storage check for one chain: every restore
	 * point's index against the store the listing shows. A missing object is
	 * named with the restore points that cannot bring it back — every one of
	 * them, not only the newest, since each is a point someone may restore.
	 * Otherwise the newest restore point's other problem (a wrong size, a
	 * missing envelope). '' when every restore point is whole. Pure.
	 *
	 * @param array $runs [['time' => ISO run time, 'index' => decoded index]], oldest first
	 */
	public static function compare_chain_indexes(array $runs, array $store_objects, array $envelopes, $set, &$lost = null) {
		if (!is_array($lost)) { $lost = array(); }
		$names = array();
		$affected = array();
		$other = '';
		foreach ($runs as $run) {
			$here = array();
			$problem = self::compare_index((array)$run['index'], $store_objects, $envelopes, $set, $here);
			if ($here) {
				$lost += $here;
				foreach (array_keys($here) as $loc) {
					$names[substr($loc, strpos($loc, '/') + 1)] = true;
				}
				$affected[] = (string)$run['time'];
			} elseif ($problem !== '') {
				$other = $problem;
			}
		}
		if (!$names) {
			return $other;
		}
		$n = count($names);
		$first = array_key_first($names);
		return 'the backup set ' . $set . ' names ' . $n . ' offloaded file' . ($n === 1 ? '' : 's')
			. ' its backup storage does not hold (' . $first . ($n > 1 ? ', …' : '') . ')'
			. self::point_words($affected, count($runs));
	}

	/**
	 * Restore points, by run time, as a clause: ' in its restore point of
	 * 2026-10-10 04:36 UTC', ' in 2 of its 7 restore points, 2026-10-10 04:36
	 * to 2026-10-11 04:37 UTC', ' in all 7 of its restore points, …'. '' when
	 * no time is known.
	 */
	private static function point_words(array $times, $of = 0) {
		$ts = array();
		foreach ($times as $t) {
			$u = ($t !== '') ? strtotime($t) : false;
			if ($u !== false) { $ts[] = $u; }
		}
		if (!$ts) {
			return '';
		}
		sort($ts);
		$fmt = function ($u) { return gmdate('Y-m-d H:i', $u); };
		$m = count($times);
		if ($m === 1) {
			return ' in its restore point of ' . $fmt($ts[0]) . ' UTC';
		}
		$which = ($of > 0 && $of === $m) ? 'all ' . $m . ' of its restore points' : $m . ($of > 0 ? ' of its ' . (int)$of : '') . ' restore points';
		return ' in ' . $which . ', ' . $fmt($ts[0]) . ' to ' . $fmt(end($ts)) . ' UTC';
	}

	/**
	 * The pure rule behind the object half of the backup storage check: one index
	 * against the store the listing shows. '' when whole. Each location the
	 * index marks stored that the store lacks is added to $lost (location => true).
	 */
	public static function compare_index(array $index, array $store_objects, array $envelopes, $set, &$lost = null) {
		if (!is_array($lost)) { $lost = array(); }
		$missing = 0; $first_missing = ''; $wrong = '';
		foreach (($index['objects'] ?? array()) as $e) {
			if (empty($e['stored'])) { continue; }
			$loc = (string)($e['epoch'] ?? '') . '/' . (string)($e['name'] ?? '');
			if (!isset($store_objects[$loc])) {
				$lost[$loc] = true;
				$missing++;
				if ($first_missing === '') { $first_missing = (string)$e['name']; }
				continue;
			}
			$expected = (int)($e['object_bytes'] ?? 0);
			$actual = $store_objects[$loc]['size'];
			if ($wrong === '' && $expected > 0 && $actual !== null && $actual !== $expected) {
				$wrong = (string)$e['name'] . ' at ' . $actual . ' bytes in backup storage where its index records ' . $expected;
			}
		}
		if ($missing > 0) {
			return 'the backup set ' . $set . ' names ' . $missing . ' offloaded file' . ($missing === 1 ? '' : 's')
				. ' its backup storage does not hold (' . $first_missing . ($missing > 1 ? ', …' : '') . ')';
		}
		if ($wrong !== '') {
			return 'the backup set ' . $set . ' holds the offloaded file ' . $wrong;
		}
		foreach (($index['epochs'] ?? array()) as $epoch) {
			if (!isset($envelopes[(string)$epoch])) {
				return 'the backup set ' . $set . ' names offloaded files in ' . $epoch
					. ' but that epoch\'s envelope is not in backup storage, so no key can be recovered for them';
			}
		}
		return '';
	}

	/**
	 * Whether object lock still holds any of these keys, by the date each
	 * object carries in backup storage (its retain-until date), with the
	 * margin held_until() allows for the clocks. Asked newest-written first,
	 * the one held longest, so a point still held costs one request. A date
	 * that cannot be read counts as held: the point waits for a later pass.
	 */
	private static function lock_holds(array $sp, array $keys, array $written, int $now): bool {
		usort($keys, function ($x, $y) use ($written) { return ($written[$y] ?? 0) <=> ($written[$x] ?? 0); });
		foreach ($keys as $key) {
			try {
				$h = S3Signer::head($sp['creds'], $sp['bucket'], '/' . ltrim((string)$key, '/'));
			} catch (Throwable $e) {
				return true;
			}
			$status = (int)($h['status'] ?? 0);
			if ($status === 404) { continue; }
			if ($status < 200 || $status >= 300) { return true; }
			$until = strtotime((string)($h['headers']['x-amz-object-lock-retain-until-date'] ?? ''));
			if ($until && $until + 900 > $now) { return true; }
		}
		return false;
	}

	/** key => when the provider says it was written (unix time), for the keys a listing dated. */
	private static function written_times(array $objects): array {
		$out = array();
		foreach ($objects as $obj) {
			if (!is_array($obj)) { continue; }
			$key = (string)($obj['key'] ?? $obj['Key'] ?? '');
			$t = strtotime((string)($obj['last_modified'] ?? $obj['LastModified'] ?? ''));
			if ($key !== '' && $t) { $out[$key] = (int)$t; }
		}
		return $out;
	}

	/**
	 * The object family's retention. An object is deleted when no retained
	 * run's index names its backup storage location AND it landed before the newest
	 * retained run started — an object uploaded after the newest run has had
	 * no run to be indexed by. Retained runs are every run of every kept
	 * chain plus every kept standalone full. The newest index of each kept
	 * chain is read first (and every standalone's); only a location absent
	 * from all of those costs a read of the older indexes. Any index that
	 * cannot be read ends the pass with nothing deleted. An epoch left with
	 * no objects loses its envelope, except the newest epoch, which is where
	 * the node's next store goes.
	 *
	 * When no kept run carries an index at all, nothing is judged and nothing
	 * goes: there is no record to judge by.
	 *
	 * @param array    $objects    the listing under $base
	 * @param array    $kept       the kept groups, as group() returns them
	 * @param callable $read       fn(key): decoded index
	 * @param callable $delete     fn(key): void, throws on failure
	 * @param int|null $before     one that landed at or after this time stays too, whatever the indexes say
	 * @return string[] the keys deleted
	 */
	public static function prune_objects(array $objects, $base, array $kept, $read, $delete, ?int $before = null) {
		$base = rtrim((string)$base, '/') . '/';
		$store = self::object_store($objects, $base);
		if (!$store['objects'] && !$store['envelopes']) {
			return array();
		}

		// Index keys of the kept runs: each chain's newest first, every
		// standalone's, then the chains' older runs.
		$first = array(); $rest = array();
		foreach ($kept as $group) {
			$chain = array();
			foreach ($group['keys'] as $key) {
				$name = substr($key, strlen($base . $group['name'] . '/'));
				if (strpos($group['name'], BackupChain::DIR_PREFIX) === 0) {
					if (preg_match('/^objects-\d{4}\.json\.gz$/', (string)$name)) { $chain[] = $key; }
				} elseif (BackupNaming::is_index(basename($key))) {
					$first[] = $key;
				}
			}
			if ($chain) {
				rsort($chain);
				$first[] = array_shift($chain);
				foreach ($chain as $k) { $rest[] = $k; }
			}
		}
		if (!$first) {
			return array();
		}

		$candidates = $store['objects'];
		$newest_run = 0;
		$read_any = false;
		foreach (array_merge($first, $rest) as $i => $key) {
			$is_first = $i < count($first);
			if (!$candidates && !$is_first) { break; }
			try {
				$index = $read($key);
			} catch (Throwable $e) {
				// An index that cannot be read — the newest, or an older run's
				// that alone may name what remains — leaves every object
				// unjudged: nothing goes this pass. A transient read failure
				// must never cost a retained restore point its objects.
				error_log('FleetBackupRetention: could not read the objects index ' . $key . ': ' . $e->getMessage()
					. '; no offloaded file is pruned this pass.');
				return array();
			}
			$read_any = true;
			$created = strtotime((string)($index['created'] ?? ''));
			if ($created !== false && $created > $newest_run) { $newest_run = $created; }
			foreach (array_keys(BackupObjects::index_locations($index)) as $loc) {
				unset($candidates[$loc]);
			}
		}
		if (!$read_any || $newest_run === 0) {
			return array();
		}

		$deleted = array();
		$touched = array();
		foreach ($candidates as $loc => $o) {
			$landed = strtotime((string)$o['last_modified']);
			if ($landed === false || $landed >= $newest_run || ($before !== null && $landed >= $before)) { continue; }
			if ($delete($o['key']) === false) { continue; }   // object lock still holds it
			$deleted[] = $o['key'];
			$touched[substr($loc, 0, strpos($loc, '/'))] = true;
			unset($store['objects'][$loc]);
		}

		// Envelopes of emptied epochs, never the newest epoch's.
		$epochs = array_keys($store['envelopes']);
		sort($epochs);
		$newest_epoch = $epochs ? end($epochs) : '';
		foreach (array_keys($touched) as $epoch) {
			if ($epoch === $newest_epoch || !isset($store['envelopes'][$epoch])) { continue; }
			$left = false;
			foreach ($store['objects'] as $loc => $o) {
				if (strpos($loc, $epoch . '/') === 0) { $left = true; break; }
			}
			if (!$left) {
				foreach (($store['envelope_keys'][$epoch] ?? array($store['envelopes'][$epoch])) as $key) {
					if ($delete($key) !== false) { $deleted[] = $key; }
				}
			}
		}
		return $deleted;
	}

	/**
	 * What the run request carries about the object store, from the listing
	 * the pass already took: the key of the newest index in backup storage (the
	 * newest group's newest run), or '' when none, and every epoch envelope's
	 * key by epoch id. The caller signs them.
	 *
	 * @return array{index:string, envelopes:array<string,string>}
	 */
	public static function index_links(array $objects, $base, $recovery_fpr = '') {
		$base = rtrim((string)$base, '/') . '/';
		$index = '';
		foreach (self::group($objects, $base) as $group) {
			$chain = array();
			foreach ($group['keys'] as $key) {
				$name = basename($key);
				if (strpos($group['name'], BackupChain::DIR_PREFIX) === 0) {
					if (preg_match('/^objects-\d{4}\.json\.gz$/', $name)) { $chain[] = $key; }
				} elseif (BackupNaming::is_index($name)) {
					$index = $key;
				}
			}
			if ($chain) { rsort($chain); $index = $chain[0]; }
			if ($index !== '') { break; }
		}
		$store = self::object_store($objects, $base, $recovery_fpr);
		return array('index' => $index, 'envelopes' => $store['envelopes']);
	}

	/**
	 * The pure rule behind the backup storage check: one manifest against what the
	 * listing holds under its directory, as [name => bytes]. Returns '' when
	 * whole, otherwise one line saying what is wrong, in words a person reads
	 * on the node's card.
	 */
	public static function compare_manifest(array $manifest, array $present) {
		$set = self::set_words((string)($manifest['chain_id'] ?? ''), $manifest);
		if (empty($manifest['envelope']) || !is_array($manifest['envelope'])) {
			return 'the backup set ' . $set . ' has no envelope in its manifest, so no key can be recovered for it';
		}
		foreach (($manifest['runs'] ?? array()) as $run) {
			foreach (($run['artifacts'] ?? array()) as $a) {
				$name = (string)($a['name'] ?? '');
				if ($name === '') { continue; }
				if (!array_key_exists($name, $present)) {
					return 'the backup set ' . $set . ' names ' . $name . ' in its manifest but it is not in backup storage';
				}
				$expected = (int)($a['bytes'] ?? 0);
				$actual = $present[$name];
				if ($expected > 0 && $actual !== null && $actual !== $expected) {
					return 'the backup set ' . $set . ' holds ' . $name . ' at ' . $actual
						. ' bytes in backup storage where its manifest records ' . $expected;
				}
			}
		}
		return '';
	}

	/**
	 * The pure rule behind the check of one standalone backup: its archive and
	 * its offloaded-files index are there at the sizes its key file records. A
	 * key file from before tamper tags records neither, and then only that it
	 * is there counts. Returns '' when whole, else one line saying what is
	 * wrong, in words a person reads on the node's card.
	 *
	 * @param array|null $key_file the decoded key file, null when there is none
	 * @param array      $present  the folder's files, name => bytes, null for a size not known
	 * @param bool       $bad_index set true when what is wrong is the index
	 */
	public static function compare_archive(string $archive, ?array $key_file, array $present, &$bad_index = false): string {
		$bad_index = false;
		$set = self::archive_words($archive);
		if ($key_file === null) {
			return $set . ' has no key file in backup storage, so nobody can open it';
		}
		$recorded = is_array($key_file['archive'] ?? null) ? (int)($key_file['archive']['bytes'] ?? 0) : 0;
		$actual = $present[$archive] ?? null;
		if ($recorded > 0 && $actual !== null && $actual !== $recorded) {
			return $set . ' is ' . $actual . ' bytes in backup storage where its key file records ' . $recorded;
		}
		if (!is_array($key_file['index'] ?? null)) {
			return '';
		}
		$index = BackupNaming::index_for_archive($archive);
		$recorded = (int)($key_file['index']['bytes'] ?? 0);
		$bad_index = true;
		if (!array_key_exists($index, $present)) {
			return $set . ' has an offloaded-files index by its key file but it is not in backup storage';
		}
		if ($recorded > 0 && $present[$index] !== null && $present[$index] !== $recorded) {
			return $set . ' holds its offloaded-files index at ' . $present[$index]
				. ' bytes in backup storage where its key file records ' . $recorded;
		}
		$bad_index = false;
		return '';
	}

	/** One standalone backup for a person: by when it was begun, or by its name when that carries no time. */
	private static function archive_words(string $archive): string {
		return 'the backup ' . (self::start_time_of($archive) ? self::set_words($archive, null) : $archive);
	}

	/** "begun 2026-09-12 04:45 UTC" for a person, from the manifest or the directory's stamp. */
	private static function set_words($dir, $manifest) {
		$created = is_array($manifest) ? (string)($manifest['created'] ?? '') : '';
		$ts = $created !== '' ? strtotime($created) : false;
		if ($ts === false && preg_match('/(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})/', (string)$dir, $m)) {
			$ts = gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
		}
		return $ts ? 'begun ' . gmdate('Y-m-d H:i', $ts) . ' UTC' : 'in backup storage';
	}
}
