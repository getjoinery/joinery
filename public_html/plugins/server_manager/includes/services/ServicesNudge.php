<?php
/**
 * ServicesNudge — the reminder emails to a self-hosted site's owner about the
 * getjoinery services it rents (specs/services_phase3_selling_nudge.md §2.3).
 *
 * Each says what happened in one sentence, names the two ways to keep going in
 * this order — the owner's own account first, then paying getjoinery at what
 * is on sale — and says that the site keeps working. Nothing else. At most,
 * per site:
 *
 *   warn / full   one at 80% and one at 100% of an allowance, per service per
 *                 month. The second door is not named here: there is no bigger
 *                 plan to sell.
 *   due           one when the paid-through date comes inside the notice
 *                 window (server_manager_services_notice_days).
 *   ended         one when the date has passed (grace has started).
 *   stopped       one when the grace ran out and the services stopped.
 *   recovery_key  one 3 and one 14 days after the site first said it has no
 *                 backup recovery key, while it still says so: nothing on it
 *                 is backed up until the key exists.
 *   no_backup     one when backup storage is paid for and no backup has come
 *                 for three days (JoineryServices::paidWithoutBackup()), never
 *                 while the missing key is why.
 *
 * The last two are sent once per site, whatever happens later, and name no
 * way to keep going: they link the page of the site where it is put right.
 *
 * The three date emails are never sent for a date that renews on its own (a
 * subscription not cancelled): it advances before it arrives. A quiet
 * customer whose payments go through gets none.
 *
 * Each event has a key (event, service, and the month or the date it is
 * about), written on every row of the site once sent (svt_nudged), so a pass
 * that runs every minute sends each once. A Managed site moved to its own
 * account (a node-linked row) is told by ServiceTenantWatch's own two emails.
 *
 * @version 1.2 - the recovery key reminders and the email about paid backup storage that no backup reaches
 * @version 1.1 - a site paid for and never switched on is owed the date reminders too (reviewer2 B3)
 * @version 1.0
 */
class ServicesNudge {

	const TEMPLATE = 'services_nudge';

	/** Notes never dropped to make room: the site's own word, and the emails sent once for good. */
	const KEPT_NOTES = array(JoineryServices::BACKUP_WORD_KEY, 'recovery_key:', 'no_backup');

	/** Send every reminder owed across these rows. Returns how many were sent. */
	public static function sendDue($rows, string $now): int {
		$sites = array();
		foreach ($rows as $row) {
			if ($row->is_node_linked() || (int)$row->get('svt_apk_api_key_id') <= 0) {
				continue;
			}
			// Paid but never switched on (unpaid with a date: the owner did not
			// press Save or Store after buying) is still owed the date ones.
			$state = (string)$row->get('svt_state');
			$paid_idle = $state === ServiceTenant::STATE_UNPAID && trim((string)$row->get('svt_paid_until')) !== '';
			if ($state !== ServiceTenant::STATE_ACTIVE && $state !== ServiceTenant::STATE_SUSPENDED && !$paid_idle) {
				continue;
			}
			$sites[(int)$row->get('svt_apk_api_key_id')][] = $row;
		}
		$sent = 0;
		foreach ($sites as $site_rows) {
			foreach (self::owed($site_rows, $now) as $event) {
				if (self::send($site_rows, $event)) {
					$sent++;
				}
			}
		}
		return $sent;
	}

	/**
	 * The events owed for one site's rows and not yet sent, each as
	 * {key, subject, sentence, doors (html), keeps (sentence)}.
	 */
	public static function owed(array $rows, string $now): array {
		$events = array();
		$host = trim((string)$rows[0]->get('svt_host')) ?: 'your site';
		$month = substr($now, 0, 7);

		foreach ($rows as $row) {
			if ((string)$row->get('svt_state') !== ServiceTenant::STATE_ACTIVE) {
				continue;
			}
			$s = JoineryServices::statusOf($row);
			$kind = $s['percent'] >= 100 ? 'full' : ($s['percent'] >= JoineryServices::WARN_PERCENT ? 'warn' : '');
			if ($kind !== '') {
				$events[] = self::allowanceEvent($row, $s, $kind, $host, $month);
			}
		}

		$date = self::dateEvent($rows, $host, $now);
		if ($date !== null) {
			$events[] = $date;
		}
		$backups = self::backupsEvent($rows, $host, $now);
		if ($backups !== null) {
			$events[] = $backups;
		}

		$sent = self::sentKeys($rows);
		return array_values(array_filter($events, function ($e) use ($sent) {
			return !isset($sent[$e['key']]);
		}));
	}

	private static function allowanceEvent(ServiceTenant $row, array $s, string $kind, string $host, string $month): array {
		$service = (string)$row->get('svt_service');
		$usage = $s['used_label'] . ' of ' . $s['allowance_label'];
		if ($service === ServiceTenant::SERVICE_MAIL) {
			$subject = $kind === 'full'
				? 'Email from ' . $host . ' through getjoinery is paused until the 1st'
				: 'Email from ' . $host . ' is at ' . JoineryServices::WARN_PERCENT . '% of this month\'s allowance';
			$sentence = $kind === 'full'
				? $host . ' has sent ' . $usage . ' emails through getjoinery this month, so sending through us is paused until the 1st.'
				: $host . ' has sent ' . $usage . ' emails through getjoinery this month.';
			$keeps = $kind === 'full'
				? 'The site itself keeps working, and mail through getjoinery starts again on the 1st.'
				: 'If it reaches ' . $s['allowance_label'] . ', sending through getjoinery pauses until the 1st; the site keeps working.';
			$own = self::link(JoineryServices::referralUrl($service), 'open your own SMTP2GO account')
				. ' and switch to it in your site\'s Email setup step';
		} else {
			$subject = $kind === 'full'
				? 'Offsite backups for ' . $host . ' have paused: backup storage is full'
				: 'Backups for ' . $host . ' are at ' . JoineryServices::WARN_PERCENT . '% of their storage';
			$sentence = 'Backups for ' . $host . ' use ' . $usage . ' of getjoinery backup storage'
				. ($kind === 'full' ? ', so new offsite backups have paused.' : '.');
			$keeps = 'Nothing already stored is deleted, and the backups on the site itself continue.';
			$own = self::link(JoineryServices::referralUrl($service), 'open a storage account of your own')
				. ' and switch to it in your site\'s Backups setup step';
		}
		return array(
			'key'      => $kind . ':' . $service . ':' . $month,
			'subject'  => $subject,
			'sentence' => $sentence,
			'doors'    => '<p>To keep going: ' . $own . '.</p>',
			'keeps'    => $keeps,
		);
	}

	/**
	 * The one date event owed for the site, or null: the nearest date among
	 * its rows that do not renew on their own.
	 */
	private static function dateEvent(array $rows, string $host, string $now): ?array {
		$until = '';
		$stopped = '';
		$grace_ends = '';
		foreach ($rows as $row) {
			$paid = trim((string)$row->get('svt_paid_until'));
			if ($paid === '' || JoineryServicesFulfillment::row_renews($row)) {
				continue;
			}
			if ($until === '' || $paid < $until) {
				$until = $paid;
				$grace_ends = (string)ServiceTenantLadder::graceEnds($row, 'svt_lapse_time', JoineryServices::graceDays());
			}
			if ((string)$row->get('svt_state') === ServiceTenant::STATE_SUSPENDED && $row->get('svt_revoked_time') !== null) {
				$stopped = substr((string)$row->get('svt_revoked_time'), 0, 10);
			}
		}
		if ($until === '') {
			return null;
		}
		$day = substr($until, 0, 10);
		$on = gmdate('F j', strtotime($until . ' UTC'));
		$doors = self::dateDoors($host);
		if ($stopped !== '') {
			return array(
				'key'      => 'stopped:' . $stopped,
				'subject'  => 'getjoinery email and backups for ' . $host . ' have stopped',
				'sentence' => 'getjoinery\'s email and backup storage for ' . $host . ' stopped today: the paid-through date ('
					. $on . ') passed and the grace period ran out. Backups already stored with us are kept '
					. ServiceTenant::RETENTION_DAYS . ' days and then deleted.',
				'doors'    => $doors,
				'keeps'    => 'The site itself keeps working, and its own local backups continue.',
			);
		}
		if ($until <= $now) {
			$ends = $grace_ends !== '' ? gmdate('F j', strtotime($grace_ends . ' UTC')) : '';
			return array(
				'key'      => 'ended:' . $day,
				'subject'  => 'getjoinery email and backups for ' . $host . ' need paying',
				'sentence' => 'getjoinery\'s email and backup storage for ' . $host . ' were paid through ' . $on
					. ($ends !== '' ? '; they keep working until ' . $ends . ' and then stop.' : ' and will stop soon.'),
				'doors'    => $doors,
				'keeps'    => 'The site itself keeps working whatever you choose.',
			);
		}
		if (strtotime($until . ' UTC') - strtotime($now . ' UTC') <= JoineryServices::noticeDays() * 86400) {
			return array(
				'key'      => 'due:' . $day,
				'subject'  => 'getjoinery email and backups for ' . $host . ' are paid through ' . $on,
				'sentence' => 'getjoinery\'s email and backup storage for ' . $host . ' are paid through ' . $on . '.',
				'doors'    => $doors,
				'keeps'    => 'The site itself keeps working whatever you choose.',
			);
		}
		return null;
	}

	/**
	 * The one email owed about backups that do not run at all, or null: the
	 * site has no recovery key, or it pays for backup storage and no backup
	 * has come. Never both: a site known to lack its key has that one reason.
	 */
	private static function backupsEvent(array $rows, string $host, string $now): ?array {
		foreach ($rows as $row) {
			if ((string)$row->get('svt_service') !== ServiceTenant::SERVICE_SHELF || !$row->entitled($now)
					|| !in_array((string)$row->get('svt_state'), array(ServiceTenant::STATE_ACTIVE, ServiceTenant::STATE_UNPAID), true)) {
				continue;
			}
			$stamp = (int)strtotime($now . ' UTC');
			$said = JoineryServices::backupWord($row);
			if ($said['word'] === JoineryServices::BACKUPS_NO_KEY) {
				$stage = HostingBuyerNotices::key_stage($said['since'], $now);
				return $stage !== null && self::still_no_key($row, $stamp) ? self::keyEvent($host, $stage) : null;
			}
			$none = JoineryServices::paidWithoutBackup($row, $stamp);
			return $none !== null ? self::noBackupEvent($host, $none['on']) : null;
		}
		return null;
	}

	/**
	 * Is the site's word that it has no key still its last one? Read again
	 * from the database, since a pass takes a while, and only from a site
	 * that has been in touch within a day: one gone silent may have its key.
	 */
	private static function still_no_key(ServiceTenant $row, int $now): bool {
		$key = new ApiKey((int)$row->get('svt_apk_api_key_id'), TRUE);
		$heard = $key->key ? trim((string)$key->get('apk_last_used_time')) : '';
		return $heard !== '' && $now - strtotime($heard . ' UTC') <= 86400
			&& JoineryServices::backupWord(new ServiceTenant((int)$row->key, TRUE))['word'] === JoineryServices::BACKUPS_NO_KEY;
	}

	private static function keyEvent(string $host, int $stage): array {
		return array(
			'key'      => 'recovery_key:' . $stage,
			'subject'  => 'Backups of ' . $host . ' are off: it has no recovery key',
			'sentence' => $host . ' has no recovery key yet, so nothing on it is being backed up.',
			'doors'    => '<p>To switch backups on: '
				. self::link('https://' . $host . HostedPlanNotice::RECOVERY_KEY_URL, 'create your recovery key') . ' on your site\'s Backups page.</p>',
			'keeps'    => 'Every backup is locked with that key, so only you can open it and only you can make it. '
				. 'If you have just created it, there is nothing more to do.',
		);
	}

	private static function noBackupEvent(string $host, bool $on): array {
		return array(
			'key'      => 'no_backup',
			'subject'  => 'No backup of ' . $host . ' has reached getjoinery',
			'sentence' => $on
				? 'Backup storage with getjoinery is on for ' . $host . ', but no backup of it has arrived yet.'
				: 'getjoinery backup storage is paid for ' . $host . ', but the site does not use it, so no backup of it is kept with us.',
			'doors'    => $on
				? '<p>To see why: ' . self::link('https://' . $host . HostedPlanNotice::RECOVERY_KEY_URL, 'open your site\'s Backups page') . '.</p>'
				: '<p>To switch it on: ' . self::link('https://' . $host . '/setup', 'open your site\'s setup')
					. ' and choose Joinery in its Backups step.</p>',
			'keeps'    => 'The site itself keeps working. If you keep its backups somewhere else, there is nothing to do.',
		);
	}

	/** The two doors for a date: own accounts through the site's setup, or the offer. */
	private static function dateDoors(string $host): string {
		$own = self::link('https://' . $host . '/setup', 'use your own email and storage accounts')
			. ' (your site\'s Email and Backups setup steps)';
		$offer = JoineryServices::offer();
		$out = '<p>Two ways to keep going: ' . $own;
		if ($offer !== null) {
			$out .= ', or ' . self::link((string)$offer['url'], 'keep going with getjoinery, ' . $offer['price']);
		}
		return $out . '.</p>';
	}

	private static function link(string $url, string $text): string {
		if (strpos($url, 'https://') !== 0) {
			return htmlspecialchars($text);
		}
		return '<a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($text) . '</a>';
	}

	/** What a row's svt_nudged holds: event key => UTC time sent, and the site's word on its backups. */
	public static function notes(ServiceTenant $row): array {
		$raw = json_decode((string)$row->get('svt_nudged'), true);
		return is_array($raw) ? $raw : array();
	}

	/** Event keys already sent for any row of the site. */
	public static function sentKeys(array $rows): array {
		$out = array();
		foreach ($rows as $row) {
			$out += self::notes($row);
		}
		return $out;
	}

	/** $notes with only the last 24 of those that may go; KEPT_NOTES always stay. */
	public static function trimmed(array $notes): array {
		$kept = array_filter($notes, function ($key) {
			foreach (self::KEPT_NOTES as $prefix) {
				if (strpos((string)$key, $prefix) === 0) { return true; }
			}
			return false;
		}, ARRAY_FILTER_USE_KEY);
		$rest = array_diff_key($notes, $kept);
		asort($rest);
		return $kept + array_slice($rest, -24, null, true);
	}

	/** Send one event to the account holder and record it on every row. */
	private static function send(array $rows, array $event): bool {
		$to = '';
		$name = 'there';
		$recipient = array();
		try {
			$user = new User((int)$rows[0]->get('svt_usr_user_id'), TRUE);
			if ($user->key) {
				$to = trim((string)$user->get('usr_email'));
				$name = trim((string)$user->get('usr_first_name')) ?: 'there';
				$recipient = $user->export_as_array();
			}
		} catch (\Throwable $e) {
		}
		if ($to === '') {
			return false;
		}
		try {
			EmailSender::sendTemplate(self::TEMPLATE, $to, array(
				'recipient' => $recipient,
				'name'      => $name,
				'sentence'  => htmlspecialchars($event['sentence']),
				'doors'     => $event['doors'],
				'keeps'     => htmlspecialchars($event['keeps']),
			), $event['subject']);
		} catch (\Throwable $e) {
			// Not recorded, so the next pass tries again.
			error_log('ServicesNudge: ' . $event['key'] . ' to ' . $to . ' was not sent: ' . $e->getMessage());
			return false;
		}
		$stamp = gmdate('Y-m-d H:i:s');
		foreach ($rows as $row) {
			// From the row as it stands: the site may have reported its
			// backups since this pass read it. Only the last few months of
			// monthly and date emails matter; the oldest go.
			$raw = self::notes(new ServiceTenant((int)$row->key, TRUE));
			$raw[$event['key']] = $stamp;
			$row->set('svt_nudged', json_encode(self::trimmed($raw)));
			$row->save();
		}
		return true;
	}
}
