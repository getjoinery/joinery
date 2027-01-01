<?php
/**
 * RelayWaiting - one entry of a mail relay that did not simply come in.
 *
 * RelaySpoolConsumer writes the row BEFORE it asks the relay for the entry and
 * takes it away once the relay has let go of it, so what is found here tells
 * the next pull what the last one could not say: an entry still marked open is
 * the one the program died on, an entry marked stored only lacks its
 * confirmation, and every other waits, with the reason and the time of its
 * next try.
 *
 * Why an entry waits (mrw_why):
 *   new    - begun for the first time, nothing known yet
 *   stored - it is here; the relay has not been told yet
 *   site   - this site cannot take it now (hourly limit, disk, no key): asked again, without an end
 *   name   - whom it is for, or who sent it, is not known here now: asked again, with an end
 *   mail   - the message itself fails: an error, or the program died on it
 *
 * An entry set aside (mrw_aside_time) is no longer on the relay: its sealed
 * file lies in storage/relay_set_aside/ (RelaySetAside).
 *
 * @version 1.0
 */

class RelayWaitingException extends SystemBaseException {}

class RelayWaiting extends SystemBase {
	public static $prefix = 'mrw';
	public static $tablename = 'mrw_relay_waiting';
	public static $access_class = 'config';
	public static $pkey_column = 'mrw_relay_waiting_id';

	const WHY_NEW    = 'new';
	const WHY_STORED = 'stored';
	const WHY_SITE   = 'site';
	const WHY_NAME   = 'name';
	const WHY_MAIL   = 'mail';

	protected static $foreign_key_actions = array(
		'mrw_mrl_mailbox_relay_id' => array('action' => 'cascade'),
	);

	public static $field_specifications = array(
		'mrw_relay_waiting_id'     => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'mrw_mrl_mailbox_relay_id' => array('type'=>'int8', 'is_nullable'=>false, 'unique_with'=>array('mrw_spool_id')),
		'mrw_spool_id'             => array('type'=>'varchar(200)', 'is_nullable'=>false),
		// The identity of the machine whose listing it is on: a slot that moved
		// is collected from two (RelaySpoolConsumer's second argument).
		'mrw_shard'                => array('type'=>'varchar(64)'),
		'mrw_kind'                 => array('type'=>'varchar(10)', 'is_nullable'=>false), // seal | direct
		'mrw_why'                  => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'new'),
		'mrw_reason'               => array('type'=>'varchar(500)'),
		// Who is on it now: '' nobody, 'cli' the timed pull, 'web' Check mail.
		'mrw_open'                 => array('type'=>'varchar(3)', 'is_nullable'=>false, 'default'=>''),
		// A page's pull died on it. A page has less memory than the timed pull, so that is
		// no strike against the message; it is left to the timed pull.
		'mrw_cli_only'             => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'mrw_tries'                => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0), // failures of the message itself
		'mrw_deaths'               => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0), // of those, the program died
		'mrw_failed_time'          => array('type'=>'timestamp(6)'), // the first of them
		'mrw_died_time'            => array('type'=>'timestamp(6)'), // the last death
		'mrw_until'                => array('type'=>'timestamp(6)'), // not tried again before
		'mrw_aside_time'           => array('type'=>'timestamp(6)'), // its file is here since
		'mrw_aside_version'        => array('type'=>'varchar(30)'),  // the release that tried it last
		// The first day this site had it in hand, which every end is counted from.
		'mrw_create_time'          => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'mrw_update_time'          => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
	);

	/** A stored time as epoch seconds, or null where there is none. */
	public function at(string $column): ?int {
		$value = trim((string)$this->get($column));
		$stamp = $value === '' ? false : strtotime($value . ' UTC');
		return $stamp === false ? null : $stamp;
	}

	/** Epoch seconds as this table stores them. */
	public static function stamp(int $epoch): string {
		return gmdate('Y-m-d H:i:s', $epoch);
	}

	public function isAside(): bool {
		return trim((string)$this->get('mrw_aside_time')) !== '';
	}

	/** Every row of one relay: spool id => row. */
	public static function ofRelay(int $relay_id): array {
		$rows = array();
		foreach (new MultiRelayWaiting(array('relay_id' => $relay_id), array('mrw_spool_id' => 'ASC')) as $row) {
			$rows[(string)$row->get('mrw_spool_id')] = $row;
		}
		return $rows;
	}

	/** Forget rows by key: their entries are off the relay, and nothing of them is kept here. */
	public static function forget(array $keys): void {
		$keys = array_values(array_filter(array_map('intval', $keys)));
		if (!$keys) {
			return;
		}
		DbConnector::get_instance()->get_db_link()
			->prepare('DELETE FROM mrw_relay_waiting WHERE mrw_relay_waiting_id IN (' . implode(',', array_fill(0, count($keys), '?')) . ')')
			->execute($keys);
	}

	/**
	 * counts() in words, for the Setup tab and a relay update: why each kind
	 * waits and what ends it. '' when nothing waits.
	 */
	public static function sentences(array $counts): string {
		$days = max(1, intval(Globalvars::get_instance()->get_setting('mailbox_relay_orphan_grace_days')) ?: 30);
		$say = array(
			'site' => 'cannot be stored here now: an hourly limit, a full disk, or a protected mailbox with no key. '
				. 'They are asked for again every ten minutes, for as long as it takes',
			'name' => 'are for a domain that is disabled or not configured here, or for a mailbox whose owner is not known. '
				. 'Enable the domain or restore the grant and they are stored; otherwise they end after ' . $days . ' days',
			'mail' => 'failed when this server read them. They are tried again, and after one to three days they are kept sealed on this server instead',
			'direct' => 'came over Joinery Direct and wait: the sender\'s key is not in its DNS, or the address is not known here',
		);
		$out = array();
		foreach ($say as $what => $words) {
			if (($counts[$what] ?? 0) > 0) {
				$out[] = $counts[$what] . ' message(s) on the relay ' . $words . '.';
			}
		}
		if (($counts['aside'] ?? 0) > 0) {
			$out[] = $counts['aside'] . ' message(s) that could not be stored are kept sealed on this server, in ' . RelaySetAside::dir()
				. '. They are tried again every day and after every update, and deleted after ' . RelaySetAside::KEEP_DAYS . ' days.';
		}
		return implode(' ', $out);
	}

	/**
	 * How many entries of one relay wait, by reason: site, name and mail count
	 * ordinary mail, direct every Joinery Direct delivery, aside the ones whose
	 * file is kept here.
	 * @return array{site:int,name:int,mail:int,direct:int,aside:int}
	 */
	public static function counts(int $relay_id): array {
		$out = array('site' => 0, 'name' => 0, 'mail' => 0, 'direct' => 0, 'aside' => 0);
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT CASE WHEN mrw_aside_time IS NOT NULL THEN 'aside' WHEN mrw_kind = 'direct' THEN 'direct' ELSE mrw_why END AS what,
			        COUNT(*) AS n
			   FROM mrw_relay_waiting WHERE mrw_mrl_mailbox_relay_id = ? AND mrw_why IN ('site', 'name', 'mail') GROUP BY 1");
		$q->execute(array($relay_id));
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$out[$row['what']] = (int)$row['n'];
		}
		return $out;
	}
}

class MultiRelayWaiting extends SystemMultiBase {
	protected static $model_class = 'RelayWaiting';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['relay_id'])) {
			$filters['mrw_mrl_mailbox_relay_id'] = array($this->options['relay_id'], PDO::PARAM_INT);
		}

		if (isset($this->options['aside'])) {
			$filters['mrw_aside_time'] = $this->options['aside'] ? 'IS NOT NULL' : 'IS NULL';
		}

		return $this->_get_resultsv2('mrw_relay_waiting', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
