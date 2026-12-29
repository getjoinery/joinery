<?php
/**
 * SignSweep - Scheduled Task
 *
 * Everything Joinery Sign does on a timer, in this order:
 *
 *  1. Finish: make the finished PDF of each request in `finishing` that is
 *     due and has tries left, a few per run. Runs of the task do not overlap,
 *     so a request is never finished twice at once.
 *  2. Announce: send the finished document for any completed request still
 *     owed its mail (a run that died between the two).
 *  3. Expire: every request out for signature past its last day.
 *  4. Remind: each request out for signature with reminders on, whose last
 *     invitation or reminder is that many days old. A signer gets five
 *     reminders at most, never one a day for a year.
 *  5. Clean up: remove for good every `sign_document` file that is in the
 *     trash, or is a day old with no request pointing at it (raw uploads,
 *     uploads never turned into a request, a final file from a run that
 *     died).
 *
 * @version 1.1.0 - a run stops at the first request that cannot be finished for what is missing
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class SignSweep implements ScheduledTaskInterface {

	const DEFAULT_FINISH_PER_RUN = 5;
	const BATCH = 200;

	public function run(array $config) {
		if (!Sign::active()) {
			return array('status' => 'skipped', 'message' => 'Joinery Sign is turned off.');
		}
		$per_run = (int)($config['finish_per_run'] ?? 0);
		if ($per_run <= 0) $per_run = self::DEFAULT_FINISH_PER_RUN;

		$finished = self::finishDue($per_run);
		$announced = self::announceOwed();
		$expired = self::expire();
		$reminded = self::remind();
		$removed = self::cleanFiles();

		return array('status' => 'success', 'message' => $finished['completed'] . ' finished, ' . $finished['failed'] . ' failed, '
			. $finished['unavailable'] . ' waiting on this box, ' . $announced . ' late announcement(s), ' . $expired . ' expired, '
			. $reminded . ' reminder(s), ' . $removed . ' file(s) removed.');
	}

	/** @return int[] the ids a query answers */
	private static function ids(string $sql, array $params = array()): array {
		$q = DbConnector::get_instance()->get_db_link()->prepare($sql);
		$q->execute($params);
		return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	}

	/** @return array{completed:int, failed:int, unavailable:int} */
	public static function finishDue(int $per_run): array {
		$count = array('completed' => 0, 'failed' => 0, 'unavailable' => 0, 'skipped' => 0);
		$ids = self::ids("SELECT snr_sign_request_id FROM snr_sign_requests
			WHERE snr_status = 'finishing' AND snr_delete_time IS NULL AND snr_finish_attempts < ?
			  AND (snr_finish_after_time IS NULL OR snr_finish_after_time <= (now() AT TIME ZONE 'UTC'))
			ORDER BY snr_finish_after_time NULLS FIRST, snr_sign_request_id LIMIT " . (int)$per_run, array(SignFinisher::MAX_ATTEMPTS));
		foreach ($ids as $id) {
			try {
				$result = SignFinisher::finish(new SignRequest($id, true));
				$count[$result]++;
				// What is missing is missing for every request: a timestamp service
				// that is away would hold the task up again for each one.
				if ($result === 'unavailable') break;
			} catch (Throwable $e) {
				error_log('[sign] finishing request ' . $id . ' threw: ' . $e->getMessage());
				$count['failed']++;
			}
		}
		return $count;
	}

	public static function announceOwed(): int {
		$done = 0;
		foreach (self::ids("SELECT snr_sign_request_id FROM snr_sign_requests
			WHERE snr_status = 'completed' AND snr_completed_mail_time IS NULL AND snr_delete_time IS NULL
			ORDER BY snr_sign_request_id LIMIT " . self::BATCH) as $id) {
			try {
				$request = new SignRequest($id, true);
				SignFinisher::announce($request);
				$request->load();
				if ($request->get('snr_completed_mail_time')) $done++;
			} catch (Throwable $e) {
				error_log('[sign] announcing request ' . $id . ' threw: ' . $e->getMessage());
			}
		}
		return $done;
	}

	public static function expire(): int {
		$done = 0;
		foreach (self::ids("SELECT snr_sign_request_id FROM snr_sign_requests
			WHERE snr_status = 'sent' AND snr_delete_time IS NULL
			  AND snr_expires_time IS NOT NULL AND snr_expires_time <= (now() AT TIME ZONE 'UTC')
			ORDER BY snr_sign_request_id LIMIT " . self::BATCH) as $id) {
			try {
				$expired = DbConnector::transaction(function ($db) use ($id) {
					$request = SignRequests::lock($db, $id);
					if ($request->status() !== SignRequest::SENT || strtotime($request->get('snr_expires_time') . ' UTC') > time()) return false;
					$request->set('snr_status', SignRequest::EXPIRED);
					$request->save();
					SignLog::append($id, null, 'expired', array(), false);
					return true;
				});
				if (!$expired) continue;
				$request = new SignRequest($id, true);
				SignMail::expired($request);
				SignalBus::dispatch('sign.expired', SignRequests::signal($request));
				$done++;
			} catch (SignRefusal $e) {
				// In the trash: left as it is.
			} catch (Throwable $e) {
				error_log('[sign] expiring request ' . $id . ' threw: ' . $e->getMessage());
			}
		}
		return $done;
	}

	public static function remind(): int {
		$sent = 0;
		foreach (self::ids("SELECT snr_sign_request_id FROM snr_sign_requests
			WHERE snr_status = 'sent' AND snr_delete_time IS NULL AND snr_remind_days > 0
			  AND snr_last_remind_time IS NOT NULL
			  AND snr_last_remind_time <= (now() AT TIME ZONE 'UTC') - (snr_remind_days || ' days')::interval
			ORDER BY snr_last_remind_time LIMIT " . self::BATCH) as $id) {
			try {
				$n = SignRequests::remind(new SignRequest($id, true), null);
				$sent += $n;
				if ($n === 0) {
					// Nobody left to remind (five each): stop asking every minute.
					$request = new SignRequest($id, true);
					$request->set('snr_last_remind_time', gmdate('Y-m-d H:i:s'));
					$request->save();
				}
			} catch (SignRefusal $e) {
				// No longer out for signature.
			} catch (Throwable $e) {
				error_log('[sign] reminding request ' . $id . ' threw: ' . $e->getMessage());
			}
		}
		return $sent;
	}

	public static function cleanFiles(): int {
		$removed = 0;
		foreach (self::ids("SELECT fil_file_id FROM fil_files f
			WHERE f.fil_source = ?
			  AND NOT EXISTS (SELECT 1 FROM snr_sign_requests r WHERE r.snr_fil_file_id_source = f.fil_file_id OR r.snr_fil_file_id_final = f.fil_file_id)
			  AND (f.fil_delete_time IS NOT NULL OR f.fil_create_time <= now() - interval '1 day')
			ORDER BY f.fil_file_id LIMIT " . self::BATCH, array(Sign::FILE_SOURCE)) as $id) {
			try {
				$file = new File($id, true);
				$file->permanent_delete();
				$removed++;
			} catch (Throwable $e) {
				error_log('[sign] removing file ' . $id . ' threw: ' . $e->getMessage());
			}
		}
		return $removed;
	}
}
