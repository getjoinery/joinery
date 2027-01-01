<?php
/**
 * KeptForwards - mail that was to be forwarded and is in the mailbox instead.
 *
 * A mailbox that only forwards, and a domain's catch-all address, keep what
 * they cannot send on: the limit of forwards is reached, the mail service
 * refuses it, the destination has not confirmed, or it is an automatic forward
 * already. InboundEmailRouter stores it and its line in the mail log says
 * `kept` and why. This is the half a person sees: a notice, at most once a day
 * for one address, and the line the address's page shows.
 *
 * @version 1.0
 */

class KeptForwards {

	/** The notice's signal. Its mail says so in Notify::SIGNAL_HEADER. */
	const SIGNAL = 'mailbox.forward_kept';

	/** One notice for one address in this many hours, however much is kept. */
	const TOLD_HOURS = 24;

	/** How far back an address's page looks. */
	const SHOWN_DAYS = 30;

	/** So many different reasons are named in a notice. */
	const REASONS = 3;

	/**
	 * Is this message a notice of kept mail? One can come to an address that
	 * cannot be forwarded either, and may not be the reason for the next one.
	 * Somebody else can write the same header: then nobody is told of that
	 * message of theirs, which is kept like any other.
	 *
	 * @param array $parsed InboundEmailRouter::parseEmail()'s result
	 */
	public static function isNotice(array $parsed): bool {
		$signal = $parsed['headers'][strtolower(Notify::SIGNAL_HEADER)] ?? '';
		return trim((string)(is_array($signal) ? reset($signal) : $signal)) === self::SIGNAL;
	}

	/** The rows of one mailbox, or of a domain's catch-all ($alias_id null). */
	private static function ofAddress(?int $alias_id, int $domain_id): array {
		return $alias_id !== null
			? array("iel_status = 'kept' AND iel_iea_inbound_email_alias_id = ?", array($alias_id))
			: array("iel_status = 'kept' AND iel_iea_inbound_email_alias_id IS NULL AND iel_ied_inbound_email_domain_id = ?", array($domain_id));
	}

	/**
	 * Tell the people of each address that has kept mail nobody was told of.
	 * The lines are marked told before the notice goes out, so two runs cannot
	 * both tell, and a notice that fails is not tried every minute.
	 *
	 * @return int how many addresses were told of
	 */
	public static function announce(): int {
		$db = DbConnector::get_instance()->get_db_link();
		$waiting = $db->query("SELECT l.iel_iea_inbound_email_alias_id AS alias_id, l.iel_ied_inbound_email_domain_id AS domain_id
			FROM iel_inbound_email_logs l
			WHERE l.iel_status = 'kept' AND l.iel_told_time IS NULL
			  AND (l.iel_iea_inbound_email_alias_id IS NOT NULL OR l.iel_ied_inbound_email_domain_id IS NOT NULL)
			  AND NOT EXISTS (SELECT 1 FROM iel_inbound_email_logs t
				WHERE t.iel_status = 'kept' AND t.iel_told_time > now() - INTERVAL '" . self::TOLD_HOURS . " hours'
				  AND t.iel_iea_inbound_email_alias_id IS NOT DISTINCT FROM l.iel_iea_inbound_email_alias_id
				  AND (l.iel_iea_inbound_email_alias_id IS NOT NULL
					OR t.iel_ied_inbound_email_domain_id IS NOT DISTINCT FROM l.iel_ied_inbound_email_domain_id))
			GROUP BY 1, 2 ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC);
		$told = 0;
		foreach ($waiting as $address) {
			$alias_id = $address['alias_id'] !== null ? intval($address['alias_id']) : null;
			list($where, $values) = self::ofAddress($alias_id, intval($address['domain_id']));
			$q = $db->prepare("UPDATE iel_inbound_email_logs SET iel_told_time = now()
				WHERE $where AND iel_told_time IS NULL RETURNING iel_error_message");
			$q->execute($values);
			$why = $q->fetchAll(PDO::FETCH_COLUMN);
			if (!$why) {
				continue;
			}
			try {
				if (self::tell($alias_id, intval($address['domain_id']), $why)) {
					$told++;
				}
			} catch (\Throwable $e) {
				error_log('KeptForwards: could not tell of ' . count($why) . ' kept messages (mailbox '
					. ($alias_id ?? 'none') . ', domain ' . intval($address['domain_id']) . '): ' . $e->getMessage());
			}
		}
		return $told;
	}

	/** @param string[] $why the reason of each message, one per message */
	private static function tell(?int $alias_id, int $domain_id, array $why): bool {
		$domain = new InboundEmailDomain($domain_id, TRUE);
		$people = array();
		if ($alias_id !== null) {
			$alias = new InboundEmailAlias($alias_id, TRUE);
			if (!$alias->key || $alias->get('iea_delete_time')) {
				return false; // the mailbox is gone, and its mail with it
			}
			$to = $alias->get_full_address();
			foreach (InboundEmailMailboxGrant::user_ids_for_alias($alias_id) as $id) {
				$user = User::GetByColumn('usr_user_id', $id);
				if ($user && !$user->get('usr_is_disabled')) {
					$people[] = $id;
				}
			}
			$link = $people ? '/profile/mailbox/mailbox?mailbox=' . $alias_id
				: '/plugins/mailbox/admin/admin_mailbox_alias?iea_inbound_email_alias_id=' . $alias_id;
		} else {
			if (!$domain->key || $domain->get('ied_delete_time')) {
				return false;
			}
			$to = 'addresses nobody created at ' . $domain->get('ied_domain');
			$link = '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . $domain_id;
		}
		if (!$people) {
			// Nobody has the mailbox: whoever runs the site set the address up.
			$people = (array)Notify::audience_ids('superadmins');
		}
		$reasons = array_count_values(array_map('strval', $why));
		arsort($reasons);
		$named = array_map(array(self::class, 'plain'), array_slice(array_keys($reasons), 0, self::REASONS));
		SignalBus::dispatch(self::SIGNAL, array(
			'what'       => (count($why) === 1 ? '1 message to ' . $to . ' was' : count($why) . ' messages to ' . $to . ' were'),
			'why'        => implode('; ', $named) . (count($reasons) > count($named) ? '; and more' : ''),
			'link'       => $link,
			'recipients' => $people,
		));
		return true;
	}

	/**
	 * What an address kept lately, for its page: null when nothing.
	 *
	 * @return array{count:int,last:string,why:string}|null
	 */
	public static function recent(?int $alias_id, int $domain_id): ?array {
		list($where, $values) = self::ofAddress($alias_id, $domain_id);
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT iel_create_time AS last, iel_error_message AS why, COUNT(*) OVER () AS count
			FROM iel_inbound_email_logs WHERE $where AND iel_create_time > now() - INTERVAL '" . self::SHOWN_DAYS . " days'
			ORDER BY iel_create_time DESC, iel_inbound_email_log_id DESC LIMIT 1");
		$q->execute($values);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row ? array('count' => intval($row['count']), 'last' => (string)$row['last'], 'why' => self::plain((string)$row['why'])) : null;
	}

	/** A reason as a person reads it; the log keeps the guard's own name. */
	private static function plain(string $why): string {
		return str_replace('Forward loop guard: ', 'sending it on again could start a loop: ', $why);
	}
}
