<?php
/**
 * RefusedAddress — an address an email service will not deliver to: mail to it
 * bounced, or the person reported ours as spam. One row per address and
 * service, for addresses some account has.
 *
 * It is a copy of the service's own list, refreshed each day by
 * RefusedAddresses::check(); a mailing list provider's word (MailChimp's
 * 'cleaned') is a row of its own. The key is the address, not the account:
 * someone who changes theirs can be reached again with nothing to update.
 * Rows of a service the site no longer uses stay, so the first campaign on the
 * next one skips them too.
 *
 * @version 1.0
 */
class RefusedAddress extends SystemBase {
	public static $prefix = 'rfa';
	public static $tablename = 'rfa_refused_addresses';
	public static $access_class = 'personal';
	public static $pkey_column = 'rfa_refused_address_id';

	const BOUNCED = 'bounced';
	const COMPLAINED = 'complained';      // reported our mail as spam
	const UNSUBSCRIBED = 'unsubscribed';  // through the service's own unsubscribe
	const BLOCKED = 'blocked';            // by hand, or by a rule of the service

	protected static $foreign_key_actions = array();

	public static $field_specifications = array(
		'rfa_refused_address_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'rfa_address' => array('type'=>'varchar(255)', 'required'=>true, 'unique_with'=>array('rfa_provider')),
		'rfa_provider' => array('type'=>'varchar(32)', 'required'=>true),
		'rfa_reason' => array('type'=>'varchar(16)', 'required'=>true),
		// When the service began refusing it, by the service's own account.
		'rfa_refused_time' => array('type'=>'timestamp(6)', 'required'=>true),
		'rfa_detail' => array('type'=>'text'),
		'rfa_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/** The newest refusal of this address by any service, or null when mail to it goes through. */
	public static function of(?string $address): ?RefusedAddress {
		$address = self::normal((string)$address);
		return $address === '' ? null
			: (new MultiRefusedAddress(array('rfa_address' => $address), array('rfa_refused_time' => 'DESC')))->first();
	}

	/**
	 * Record that $provider refuses $address. True when that is news.
	 *
	 * @param string $time UTC 'Y-m-d H:i:s'
	 */
	public static function note(string $address, string $provider, string $reason, string $time, string $detail = ''): bool {
		$address = self::normal($address);
		$row = self::row($address, $provider);
		// Since when, not when last: a service that drops a message for an old
		// bounce reports that too (Mailgun's suppress-bounce), and may give no time.
		if ($row && $row->get('rfa_reason') === $reason) {
			return false;
		}
		if (!$row) {
			$row = new RefusedAddress(NULL);
			$row->set('rfa_address', $address);
			$row->set('rfa_provider', $provider);
		}
		$row->set('rfa_reason', $reason);
		$row->set('rfa_refused_time', $time);
		$row->set('rfa_detail', $detail === '' ? null : mb_substr($detail, 0, 1000));
		$row->save();
		return true;
	}

	/** Forget that $provider refuses $address, when that began before $before (UTC 'Y-m-d H:i:s'). True when it did. */
	public static function forget(string $address, string $provider, string $before = '9999'): bool {
		$row = self::row(self::normal($address), $provider);
		if (!$row || $row->get('rfa_refused_time') >= $before) {
			return false;
		}
		$row->permanent_delete();
		return true;
	}

	/** Of these accounts, the ids whose address is refused. @return int[] */
	public static function among(array $user_ids): array {
		if (!$user_ids) {
			return array();
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT usr_user_id FROM usr_users
			WHERE usr_user_id = ANY(?::int[]) AND EXISTS (SELECT 1 FROM rfa_refused_addresses WHERE rfa_address = lower(usr_email))');
		$q->execute(array('{' . implode(',', array_map('intval', $user_ids)) . '}'));
		return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	}

	/** What happened, for an admin: 'the address bounced'. */
	public function what_happened(): string {
		$words = array(
			self::BOUNCED => 'the address bounced',
			self::COMPLAINED => 'the person reported our mail as spam',
			self::UNSUBSCRIBED => 'the person unsubscribed at the email service',
		);
		return $words[$this->get('rfa_reason')] ?? 'the email service blocks the address';
	}

	/**
	 * A service's own word for a reason as one of ours. Every service names
	 * the first three with the word itself (HardBounce, contactFlaggedAsSpam,
	 * suppress-unsubscribe).
	 */
	public static function reason_from(string $word): string {
		$word = strtolower($word);
		if (strpos($word, 'bounce') !== false) {
			return self::BOUNCED;
		}
		if (strpos($word, 'spam') !== false || strpos($word, 'complain') !== false) {
			return self::COMPLAINED;
		}
		return strpos($word, 'unsub') !== false ? self::UNSUBSCRIBED : self::BLOCKED;
	}

	/** A service's time, seconds or text, as UTC 'Y-m-d H:i:s'; now when it cannot be read. */
	public static function utc($time): string {
		if (is_string($time) && !is_numeric($time)) {
			// Text that names no zone is UTC at every service we read.
			$time = strtotime(preg_match('/:\d\d(\.\d+)?\s*(Z|[+-]\d\d(:?\d\d)?|[A-Z]{3,4})$/', trim($time)) ? $time : $time . ' UTC');
		}
		return gmdate('Y-m-d H:i:s', (int)$time > 0 ? (int)$time : time());
	}

	public static function normal(string $address): string {
		return strtolower(trim($address));
	}

	private static function row(string $address, string $provider): ?RefusedAddress {
		return (new MultiRefusedAddress(array('rfa_address' => $address, 'rfa_provider' => $provider)))->first();
	}
}

class MultiRefusedAddress extends SystemMultiBase {
	protected static $model_class = 'RefusedAddress';
}
