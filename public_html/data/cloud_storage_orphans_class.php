<?php
/**
 * CloudStorageOrphan - one row per object a cloud file store would not delete.
 *
 * A file that is made public, sealed, opened, moved to another store or deleted
 * leaves its object in the store it came from, and that object is deleted next.
 * A store can refuse: it does not answer, or its key may not delete. Or the
 * process stops before it has asked. No record names the object then, and nobody
 * would look for it again, though it may hold what the file held before it was
 * sealed. So it is written down here before the store is asked, and the note
 * goes when the store has let it go; the offload tick asks again every hour
 * (retry_due()). The cloud storage page says how many were refused.
 *
 * The row the object belonged to is kept beside it: the next offload of that
 * row may put a new copy under the same key, and that one is not an orphan.
 *
 * Written by CloudOffloadEngine::dropObjects(), RawMessageStore::delete() and retry_due(). See
 * docs/cloud_storage.md, An object the store would not delete.
 *
 * @version 1.0
 */
class CloudStorageOrphanException extends SystemBaseException {}

class CloudStorageOrphan extends SystemBase {
	public static $prefix = 'cso';
	public static $tablename = 'cso_cloud_storage_orphans';
	public static $access_class = 'restricted';
	public static $pkey_column = 'cso_cloud_storage_orphan_id';

	/** Objects asked about in one tick, and how long one that was refused waits. */
	const BATCH = 50;
	const RETRY_MINUTES = 60;

	public static $field_specifications = array(
		'cso_cloud_storage_orphan_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'cso_bkt_backup_target_id'    => array('type'=>'int8', 'is_nullable'=>false),
		'cso_remote_key'              => array('type'=>'varchar(1024)', 'is_nullable'=>false, 'unique_with'=>array('cso_bkt_backup_target_id')),
		'cso_table'                   => array('type'=>'varchar(64)', 'is_nullable'=>false),
		'cso_row_id'                  => array('type'=>'int8', 'is_nullable'=>false),
		'cso_try_count'               => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
		'cso_last_error'              => array('type'=>'varchar(255)', 'is_nullable'=>true),
		'cso_last_try_time'           => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'cso_create_time'             => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/** A store removed for good takes its notes along, each through permanent_delete() below. */
	protected static $foreign_key_actions = array('cso_bkt_backup_target_id' => array('action' => 'permanent_delete'));

	/** Nobody asks the store for the object after this, so the log names it. */
	public function permanent_delete($debug = false) {
		self::log_lost((int)$this->get('cso_bkt_backup_target_id'), (string)$this->get('cso_remote_key'));
		return parent::permanent_delete($debug);
	}

	private static function log_lost(int $target_id, string $key): void {
		error_log('CLOUD_STORAGE_ORPHAN: target=' . $target_id . ' key=' . $key . ' (its file store is not known here any more)');
	}

	/** Is the table there? It is not between new code and its first update_database. */
	private static function have_table(): bool {
		return (bool)DbConnector::get_instance()->get_db_link()
			->query("SELECT to_regclass('" . self::$tablename . "') IS NOT NULL")->fetchColumn();
	}

	/** Write down an object of $target_id that belonged to row $row_id of $table; $error is what the store said, when it was asked. */
	private static function write_down(int $target_id, string $key, string $table, int $row_id, ?string $error): void {
		if (!self::have_table()) {
			throw new RuntimeException('no ' . self::$tablename . ' yet');
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'INSERT INTO cso_cloud_storage_orphans
				(cso_bkt_backup_target_id, cso_remote_key, cso_table, cso_row_id, cso_try_count, cso_last_error, cso_last_try_time, cso_create_time)
			 VALUES (?, ?, ?, ?, ?, ?, now(), now())
			 ON CONFLICT (cso_bkt_backup_target_id, cso_remote_key) DO UPDATE SET cso_table = EXCLUDED.cso_table,
				cso_row_id = EXCLUDED.cso_row_id, cso_try_count = cso_cloud_storage_orphans.cso_try_count + EXCLUDED.cso_try_count,
				cso_last_error = COALESCE(EXCLUDED.cso_last_error, cso_cloud_storage_orphans.cso_last_error),
				cso_last_try_time = EXCLUDED.cso_last_try_time');
		$q->execute(array($target_id, $key, $table, $row_id, $error === null ? 0 : 1, $error === null ? null : mb_substr($error, 0, 255)));
	}

	/**
	 * Before the store is asked to delete $keys: a stop from here on leaves the
	 * note. In a caller's transaction one that cannot be written fails that.
	 */
	public static function note(int $target_id, array $keys, string $table, int $row_id): void {
		if (!self::have_table()) {
			return;
		}
		try {
			foreach ($keys as $key) {
				self::write_down($target_id, (string)$key, $table, $row_id, null);
			}
		} catch (\Throwable $e) {
			if (DbConnector::get_instance()->get_db_link()->inTransaction()) {
				throw $e;
			}
			// refused() says so for each object that stays.
		}
	}

	/** The store would not. */
	public static function refused(int $target_id, string $key, string $table, int $row_id, string $error): void {
		try {
			self::write_down($target_id, $key, $table, $row_id, $error);
		} catch (\Throwable $e) {
			error_log('CLOUD_STORAGE_ORPHAN: table=' . $table . ' id=' . $row_id . ' target=' . $target_id . ' key=' . $key
				. ' (' . $error . '; not written down: ' . $e->getMessage() . ')');
		}
	}

	/**
	 * Does a store still have an object of a stored file called $name? A new file
	 * takes another name until it is gone: the retry asks only whether the row it
	 * belonged to names it again.
	 */
	public static function holds_name(string $name): bool {
		if (!self::have_table()) {
			return false;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT 1 FROM cso_cloud_storage_orphans WHERE cso_table = 'fbb_file_blobs' AND (cso_remote_key = ? OR right(cso_remote_key, ?) = ?) LIMIT 1");
		$q->execute(array($name, mb_strlen($name) + 1, '/' . $name));
		return (bool)$q->fetchColumn();
	}

	/** They are gone, or a record names them again. */
	public static function forget(int $target_id, array $keys): void {
		if (!$keys || !self::have_table()) {
			return;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'DELETE FROM cso_cloud_storage_orphans WHERE cso_bkt_backup_target_id = ? AND cso_remote_key = ?');
		foreach ($keys as $key) {
			$q->execute(array($target_id, (string)$key));
		}
	}

	/** How many there are, how many of them a store refused, and the last reason it gave. */
	public static function left(): array {
		if (!self::have_table()) {
			return array('count' => 0, 'refused' => 0, 'error' => '');
		}
		$row = DbConnector::get_instance()->get_db_link()->query(
			'SELECT COUNT(*) AS n, COUNT(*) FILTER (WHERE cso_try_count > 0) AS refused,
				(ARRAY_AGG(cso_last_error ORDER BY cso_last_try_time DESC) FILTER (WHERE cso_last_error IS NOT NULL))[1] AS error
			 FROM cso_cloud_storage_orphans')->fetch(PDO::FETCH_ASSOC);
		return array('count' => (int)$row['n'], 'refused' => (int)$row['refused'], 'error' => (string)$row['error']);
	}

	/**
	 * Ask the stores again for those whose hour is up. Each under the lock of the
	 * row it belonged to, and not while that row names the object: then it is
	 * that row's copy, and only the note about it goes.
	 */
	public static function retry_due(): array {
		$done = array('deleted' => 0, 'refused' => 0);
		if (!self::have_table()) {
			return $done;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT * FROM cso_cloud_storage_orphans WHERE cso_last_try_time < now() - make_interval(mins => ?)
			 ORDER BY cso_last_try_time, cso_cloud_storage_orphan_id LIMIT " . self::BATCH);
		$q->execute(array(self::RETRY_MINUTES));
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $o) {
			CloudOffloadEngine::holdingFreeRow($o['cso_table'], (int)$o['cso_row_id'], function () use ($o, &$done) {
				$target_id = (int)$o['cso_bkt_backup_target_id'];
				$key = (string)$o['cso_remote_key'];
				try {
					if (!CloudOffloadEngine::rowNames($o['cso_table'], (int)$o['cso_row_id'], $target_id, $key)) {
						$driver = CloudStorageDriverFactory::forTarget($target_id);
						if ($driver) {
							$driver->delete($key);
							$done['deleted']++;
						} elseif ((new BackupTarget($target_id, TRUE))->key) {
							throw new RuntimeException('no driver for its file store');
						} else {
							self::log_lost($target_id, $key);
						}
					}
				} catch (\Throwable $e) {
					$done['refused']++;
					self::refused($target_id, $key, $o['cso_table'], (int)$o['cso_row_id'], $e->getMessage());
					return;
				}
				self::forget($target_id, array($key));
			});
		}
		return $done;
	}
}

class MultiCloudStorageOrphan extends SystemMultiBase {
	protected static $model_class = 'CloudStorageOrphan';
}
