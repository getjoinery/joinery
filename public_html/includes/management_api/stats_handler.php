<?php
/**
 * GET /api/v1/management/stats
 *
 * Disk, memory, load, uptime, PostgreSQL liveness, Joinery version, DB list.
 * Output shape matches what JobResultProcessor::process_check_status produces
 * from SSH output, so the two transports populate mgn_last_status_data
 * identically.
 *
 * @version 1.12 - a site's own backup schedule is said: its task was looked up by a column that does not exist, so
 *                 every site read as not scheduled
 * @version 1.11 - the recovery key's state, fingerprint and public half are all the key backups seal to (root's
 *                 record where there is one), from one key_report()
 * @version 1.11 - vault_host from a CLI caller is the recorded answer
 * @version 1.10 - vault_host: counts and names of the unmet vault host checks (security_weak_spots_2026_11 WP3)
 * @version 1.9 - backup_recovery_public_key: a proven key's public half, so a copy of this site onto a server in its
 *               owner's own account is born encrypted to it (specs/site_copy_final_test.md E1)
 * @version 1.8 - the uptime line takes whole seconds (% on /proc/uptime's float was a deprecated conversion)
 * @version 1.7 - memory in a container counts the site container engine's too (/run/.containerenv beside
 *                Docker's /.dockerenv, specs/site_container_engine.md WP3)
 * @version 1.6 - plugins: each plugin's name, version, whether it is switched on and its status, as the agent's
 *                check_status carries them
 * @version 1.5 - disk figures on a site with a disk allowance are its use out of the allowance
 *                (DiskAllowance), not the disk it sees (the allowance plus 10%)
 * @version 1.4 - memory inside a container is the site's own cgroup's (in use out of its limit),
 *                not the shared server's /proc/meminfo (specs/multi_tenant_docker_hosts.md S15)
 * @version 1.3 - site_domain: the site's own domain (webDir), the key the agent's check_status reports
 * @version 1.2 - plugin_checks: the recorded result of every plugin check declared fleet_report,
 *                the same record the agent's check_status reads
 * @version 1.1 - each backup profile's summary carries last_verify_time / _level / _outcome /
 *                _message, so a management node learns of a verify the site ran itself
 * @version 1.0
 */

function stats_handler_api() {
	return [
		'method'      => 'GET',
		'description' => 'Disk, memory, load, uptime, PostgreSQL liveness, Joinery version, DB list.',
	];
}

function stats_handler($request) {
	$result = [];

	// Disk usage for the filesystem holding the web root.
	// Prefer the web root since it's more meaningful for site operators than "/".
	$web_root = PathHelper::getIncludePath('');
	$disk_total = @disk_total_space($web_root);
	$disk_free  = @disk_free_space($web_root);
	if ($disk_total && $disk_free !== false) {
		$used = $disk_total - $disk_free;
		// A site on a shared host is measured against its own disk allowance,
		// which is what it may use: the disk it sees is the allowance plus the
		// 10% kept for the database and logs (DiskAllowance).
		$allowance = DiskAllowance::state();
		if ($allowance !== null && $allowance['used'] !== null) {
			$used = $allowance['used'];
			$disk_total = $allowance['allowance'];
			$disk_free = max(0, $disk_total - $used);
		}
		$result['disk_usage_percent'] = intval(round($used * 100 / $disk_total));
		$result['disk_total']         = _mgmt_stats_format_size($disk_total);
		$result['disk_used']          = _mgmt_stats_format_size($used);
		$result['disk_available']     = _mgmt_stats_format_size($disk_free);
	}

	// Memory — parse /proc/meminfo (Linux only)
	if (@is_readable('/proc/meminfo')) {
		$meminfo = @file_get_contents('/proc/meminfo');
		if ($meminfo) {
			$mem_total_kb = 0;
			$mem_avail_kb = 0;
			if (preg_match('/^MemTotal:\s+(\d+)\s*kB/m', $meminfo, $m)) {
				$mem_total_kb = intval($m[1]);
			}
			if (preg_match('/^MemAvailable:\s+(\d+)\s*kB/m', $meminfo, $m)) {
				$mem_avail_kb = intval($m[1]);
			}
			if ($mem_total_kb > 0) {
				$total_mb = intval(round($mem_total_kb / 1024));
				$free_mb  = intval(round($mem_avail_kb / 1024));
				// Inside a container /proc/meminfo is the shared server's. The
				// site's own memory is its cgroup's, read the way the agent's
				// check_status and host_report.sh read it: everything the group
				// holds but the inactive file cache, out of its limit, or out of
				// the whole server where it has none.
				$container = _mgmt_stats_container_memory();
				if ($container !== null) {
					list($used_bytes, $limit_bytes) = $container;
					$total_bytes = $mem_total_kb * 1024;
					if ($limit_bytes > 0 && $limit_bytes < $total_bytes) { $total_bytes = $limit_bytes; }
					$total_mb = intval(round($total_bytes / 1048576));
					$free_mb  = max(0, $total_mb - intval(round($used_bytes / 1048576)));
				}
				$result['memory_total_mb'] = $total_mb;
				$result['memory_used_mb']  = max(0, $total_mb - $free_mb);
				$result['memory_free_mb']  = $free_mb;
			}
		}
	}

	// Load average
	$load = @sys_getloadavg();
	if (is_array($load) && count($load) >= 3) {
		$result['load_1m']  = floatval($load[0]);
		$result['load_5m']  = floatval($load[1]);
		$result['load_15m'] = floatval($load[2]);
	}

	// Uptime
	if (@is_readable('/proc/uptime')) {
		$uptime_raw = @file_get_contents('/proc/uptime');
		if ($uptime_raw) {
			$parts = explode(' ', trim($uptime_raw));
			$secs = floatval($parts[0] ?? 0);
			if ($secs > 0) {
				$result['uptime'] = _mgmt_stats_format_uptime($secs);
			}
		}
	}

	// The site's own domain, so a management node can fill a node record that
	// has no site address. Host only: no scheme, no trailing slash.
	$domain = rtrim(preg_replace('#^https?://#i', '', trim((string)Globalvars::get_instance()->get_setting('webDir'))), '/');
	if ($domain !== '') {
		$result['site_domain'] = $domain;
	}

	// Joinery version
	$version = LibraryFunctions::get_joinery_version();
	if ($version !== '') {
		$result['joinery_version'] = $version;
	}

	// Which backup recovery key this site is holding. A management node needs it
	// to see whether the site can encrypt its own scheduled backups yet, and to
	// tell its own key from one somebody else configured here. A proven key's
	// public half travels too: it is not secret, and a copy of this site onto a
	// server in its owner's own account is born with its data sealed to it.
	try {
		require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
		$recovery = BackupRecoveryKey::key_report();
		$result['backup_recovery_state'] = $recovery['state'];
		if ($recovery['fingerprint'] !== '') {
			$result['backup_recovery_fpr'] = $recovery['fingerprint'];
		}
		if ($recovery['public_key'] !== '') {
			$result['backup_recovery_public_key'] = $recovery['public_key'];
		}
	} catch (Throwable $e) {
		// A site too old to have the class answers the rest of the call normally.
	}

	// What each party's backups of this site are doing.
	//
	// Both are REPORTED. The site profile is this site's own business — a site
	// that takes no copies of its own is exercising a choice, not failing — and
	// reporting it here lets a management node show why a box is busy at 3am
	// without treating it as a problem to chase. The manager profile is reported
	// so whoever runs it can see their own runs landing without reading a bucket.
	try {
		require_once(PathHelper::getIncludePath('includes/BackupProfile.php'));
		require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
		require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));

		$profiles = array();
		foreach (BackupProfile::names() as $profile) {
			$profiles[$profile] = _mgmt_stats_backup_profile($profile);
		}
		$result['backups'] = $profiles;
	} catch (Throwable $e) {
		// A site too old to have profiles answers the rest of the call normally.
	}

	// Sealed-secret health — counts only, never a value or ciphertext. A fleet
	// operator sees "node X has an unreadable credential" without signing in. Read
	// from the reconciler's CACHED verdict (ssr_last_state), the same computation
	// the local setup pill uses — no per-request decrypt walk. Built in its own
	// try/Throwable so a node too old to have the registry answers the rest
	// normally, and an old management node ignores a key it does not know.
	try {
		require_once(PathHelper::getIncludePath('includes/SecretReconciler.php'));
		$sealed = SecretReconciler::attention_verdict();
		$result['sealed_secrets'] = array(
			'dead_operator' => (int)$sealed['operator'],
			'dead_needs_ack' => (int)$sealed['needs_ack'],
			'dead_low' => (int)$sealed['low'],
		);
	} catch (Throwable $e) {
		// No registry on this node yet — omit the key entirely.
	}

	// Whether this host lets an open vault window's key reach the disk: counts
	// and check names only, never a reason, which can name a path or device.
	// Measured only in a web request: three of the checks read the calling process's
	// own settings, and the web workers are the ones that hold windows, so a
	// CLI caller (a problem report built from cron) sends what a web request
	// last recorded.
	// Omitted on a site with no vault, which has no key to leak this way.
	try {
		if (VaultHostHealth::relevant()) {
			$vault_host = VaultHostHealth::fromWebProcess()
				? VaultHostHealth::forStats(VaultHostHealth::summary()) : VaultHostHealth::recorded();
			if ($vault_host !== null) {
				$result['vault_host'] = $vault_host;
			}
		}
	} catch (Throwable $e) {
		// Omit the key; an old management node ignores it anyway.
	}

	// Plugin checks declared fleet_report, as the hourly Plugin health report
	// recorded them. The recorded result rather than a live run: the agent's
	// check_status reads this same record straight from the database, and two
	// transports reporting one answer is the contract of this endpoint.
	try {
		require_once(PathHelper::getIncludePath('includes/PluginProvisioning.php'));
		$report = PluginProvisioning::recordedFleetReport();
		if ($report !== null) {
			$result['plugin_checks'] = $report;
		}
	} catch (Throwable $e) {
		// A node too old to record one answers the rest normally.
	}

	// The site's plugins as its registry records them: name, version from the
	// recorded plugin.json, switched on, and plg_status. The same rows, read
	// the same way, as the agent's check_status carries.
	try {
		$rows = DbConnector::get_instance()->get_db_link()->query(
			"SELECT plg_name, plg_active, plg_status, plg_metadata FROM plg_plugins
			  WHERE plg_status IS DISTINCT FROM 'uninstalled' ORDER BY plg_name LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
		$plugins = array();
		foreach ($rows as $row) {
			$name = substr(preg_replace('/[^A-Za-z0-9._+-]/', '', (string)$row['plg_name']), 0, 64);
			if ($name === '') { continue; }
			$meta = (strlen((string)$row['plg_metadata']) <= 262144) ? json_decode((string)$row['plg_metadata'], true) : null;
			$version = (is_array($meta) && is_string($meta['version'] ?? null)) ? $meta['version'] : '';
			$plugins[] = array(
				'name'    => $name,
				'version' => substr(preg_replace('/[^A-Za-z0-9._+-]/', '', $version), 0, 32),
				'active'  => (int)$row['plg_active'] === 1 && $row['plg_active'] !== null,
				'status'  => substr(preg_replace('/[^A-Za-z0-9._+-]/', '', (string)$row['plg_status']), 0, 20),
			);
		}
		$result['plugins'] = $plugins;
	} catch (Throwable $e) {
		// No registry readable: the key is left out, which reads as not measured.
	}

	// Cron health — last time process_scheduled_tasks.php fired
	$settings = Globalvars::get_instance();
	$cron_last_run = $settings->get_setting('scheduled_tasks_last_cron_run');
	if ($cron_last_run) {
		$result['cron_last_run'] = $cron_last_run;
	}

	// PostgreSQL liveness + current DB name + accessible DB list.
	// Use the already-open PDO connection rather than shelling out to pg_isready.
	try {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->query("SELECT current_database() AS db");
		$row = $q ? $q->fetch(PDO::FETCH_ASSOC) : null;
		if ($row && !empty($row['db'])) {
			$result['postgres_status'] = 'accepting connections';
			$result['current_db']      = $row['db'];
		}

		$q = $dblink->query(
			"SELECT datname FROM pg_database "
			. "WHERE datistemplate = false AND datname NOT IN ('postgres') "
			. "ORDER BY datname"
		);
		if ($q) {
			$dbs = [];
			while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
				$dbs[] = $r['datname'];
			}
			if (!empty($dbs)) {
				$result['db_list'] = $dbs;
			}
		}
	} catch (Exception $e) {
		$result['postgres_status'] = 'not responding';
	}

	return $result;
}

function _mgmt_stats_format_size($bytes) {
	if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . 'G';
	if ($bytes >= 1048576)    return round($bytes / 1048576, 1) . 'M';
	if ($bytes >= 1024)       return round($bytes / 1024, 1) . 'K';
	return $bytes . 'B';
}

/**
 * What one party's backups of this site are doing.
 *
 * Read from this site's own history rows, which is the only place that knows
 * about runs that FAILED — a bucket listing shows successes and says nothing
 * about the month of failures that preceded them.
 *
 * The schedule half only applies to the site's own profile: a management node's
 * backups are scheduled where they are run from, not here.
 */
function _mgmt_stats_backup_profile($profile) {
	$out = array('profile' => $profile);

	if ($profile === BackupProfile::SITE) {
		$out['scheduled'] = false;
		try {
			$tasks = new MultiScheduledTask(array('task_class' => 'BackupRun', 'deleted' => false),
				array('sct_scheduled_task_id' => 'DESC'), 1, 0);
			$tasks->load();
			foreach ($tasks as $task) {
				$out['scheduled'] = (bool)$task->get('sct_is_active');
				$out['frequency'] = (string)$task->get('sct_frequency');
				$out['time']      = (string)$task->get('sct_schedule_time');
			}
		} catch (Throwable $e) {
			// Reported as unscheduled rather than failing the whole call.
		}
	}

	try {
		$rows = new MultiBackupHistory(array('profile' => $profile, 'deleted' => false),
			array('bkh_start_time' => 'DESC'), 1, 0);
		$rows->load();
		foreach ($rows as $row) {
			$out['last_run']      = (string)$row->get('bkh_start_time');
			$out['last_outcome']  = (string)$row->get('bkh_outcome');
			$out['last_offsite']  = (bool)$row->is_offsite();
			$out['recovery_fpr']  = (string)$row->get('bkh_recovery_fpr');
		}

		// The last one that actually reached the bucket. Distinct from the last
		// run on purpose: "when did this last work" is the question, and the
		// newest row answers "when was this last attempted".
		$ok = new MultiBackupHistory(
			array('profile' => $profile, 'outcome' => 'success', 'offsite' => true, 'deleted' => false),
			array('bkh_start_time' => 'DESC'), 1, 0);
		$ok->load();
		foreach ($ok as $row) {
			$out['last_success'] = (string)$row->get('bkh_start_time');
		}

		// When a backup of this profile was last proven restorable, from the
		// stamp the verify left on the run it opened. A management node reads
		// this to learn of a verify the site ran itself, so the two never
		// disagree about whether the site's backups are verified.
		$verified = new MultiBackupHistory(
			array('profile' => $profile, 'verified' => true, 'deleted' => false),
			array('bkh_verify_time' => 'DESC'), 1, 0);
		$verified->load();
		foreach ($verified as $row) {
			$out['last_verify_time']    = (string)$row->get('bkh_verify_time');
			$out['last_verify_level']   = (int)$row->get('bkh_verify_level');
			$out['last_verify_outcome'] = (string)$row->get('bkh_verify_outcome');
			$out['last_verify_message'] = (string)$row->get('bkh_verify_message');
		}
	} catch (Throwable $e) {
		$out['error'] = 'history unreadable';
	}

	return $out;
}

function _mgmt_stats_format_uptime($secs) {
	// /proc/uptime is fractional; % on a float is a deprecated implicit
	// conversion (an error under the test harness). Whole seconds suffice.
	$secs = (int)$secs;
	$days    = intval($secs / 86400);
	$hours   = intval(($secs % 86400) / 3600);
	$minutes = intval(($secs % 3600) / 60);
	if ($days > 0) {
		return "{$days} day" . ($days === 1 ? '' : 's') . ", {$hours}:" . sprintf('%02d', $minutes);
	}
	return "{$hours}:" . sprintf('%02d', $minutes);
}

/**
 * The site's own memory when this runs in a container: [bytes in use, limit in
 * bytes or 0 for none], or null outside a container or where the cgroup files
 * cannot be read.
 */
function _mgmt_stats_container_memory() {
	// Docker marks its containers with /.dockerenv, the site container engine with /run/.containerenv.
	if (!@file_exists('/.dockerenv') && !@file_exists('/run/.containerenv')) { return null; }
	$current = @file_get_contents('/sys/fs/cgroup/memory.current');
	if ($current === false || !ctype_digit(trim($current))) { return null; }
	$inactive = 0;
	$stat = @file_get_contents('/sys/fs/cgroup/memory.stat');
	if ($stat !== false && preg_match('/^inactive_file (\d+)$/m', $stat, $m)) { $inactive = (int)$m[1]; }
	$max = trim((string)@file_get_contents('/sys/fs/cgroup/memory.max'));
	return [max(0, (int)trim($current) - $inactive), ctype_digit($max) ? (int)$max : 0];
}
?>
