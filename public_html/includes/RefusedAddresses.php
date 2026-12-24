<?php
/**
 * RefusedAddresses — asking the site's email service which addresses it will
 * not deliver to, and trying one again.
 *
 * Once a mailbox is gone, or a person reports a message as spam, the email
 * service drops everything sent there later and says nothing. check() reads
 * the service's own list once a day (RefusedAddressSource) and keeps the
 * addresses some account has as RefusedAddress rows. Campaigns skip them, the
 * admin's user page and the person's dashboard say so. Account mail (a
 * password reset, a receipt) is still handed to the service, whose answer is
 * the current one.
 *
 * @version 1.0
 */
class RefusedAddresses {

	/**
	 * JSON: which service was asked, when, why it could not answer, and which
	 * addresses were freed since (by hash: a setting is no place for an address).
	 */
	const STATE = 'refused_addresses_state';

	/** A person may have their own address tried again this long after it was refused. */
	const RETRY_DAYS = 7;

	/** A service that reports only new refusals is asked again for the last hour before the previous read: its events arrive late. */
	const OVERLAP = 3600;

	/** The class of the site's email service when it can say which addresses it refuses, else null. */
	public static function source(): ?string {
		$class = EmailSender::getDiscoveredProviders()[EmailSender::activeServiceKey()] ?? null;
		return $class && is_subclass_of($class, 'RefusedAddressSource') && $class::validateConfiguration()['valid'] ? $class : null;
	}

	/**
	 * Read the service's list and bring the rows in line with it. An answer
	 * that fails or breaks off part way changes no row.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public static function check(): array {
		self::drop_strangers();
		$class = self::source();
		if ($class === null) {
			return array('ok' => true, 'message' => 'Nothing to ask: the site\'s email service is not set up, or keeps no list it can show.');
		}
		$key = $class::getKey();
		$state = self::state();
		$same = ($state['service'] ?? '') === $key;
		$known = $same ? (int)($state['read'] ?? 0) : 0;
		$freed = $same ? (array)($state['freed'] ?? array()) : array();
		$started = time();
		try {
			$refused = array();
			foreach ($class::refusedAddresses($known ? $known - self::OVERLAP : 0) as $entry) {
				$address = RefusedAddress::normal((string)$entry['address']);
				if (strpos($address, '@') !== false && $entry['time'] > ($freed[md5($address)] ?? '')
					&& (!isset($refused[$address]) || self::outweighs($entry, $refused[$address]))) {
					$refused[$address] = $entry;
				}
			}
		} catch (Exception $e) {
			self::remember(array('service' => $key, 'read' => $known, 'error' => $e->getMessage(), 'freed' => $freed));
			return array('ok' => false, 'message' => $e->getMessage());
		}

		if (!$class::refusedListIsWhole()) {
			// Only what is new was read: a report of spam kept from before still stands.
			foreach (new MultiRefusedAddress(array('rfa_provider' => $key, 'rfa_reason' => RefusedAddress::COMPLAINED)) as $row) {
				unset($refused[$row->get('rfa_address')]);
			}
		}
		$new = 0;
		foreach (self::with_account(array_keys($refused)) as $address) {
			$entry = $refused[$address];
			$new += RefusedAddress::note($address, $key, $entry['reason'], $entry['time'], (string)$entry['detail']) ? 1 : 0;
		}
		$gone = 0;
		if ($class::refusedListIsWhole()) {
			foreach (new MultiRefusedAddress(array('rfa_provider' => $key)) as $row) {
				if (!isset($refused[$row->get('rfa_address')])) {
					$row->permanent_delete();
					$gone++;
				}
			}
		}
		// The next read begins an hour before this one, so what was freed since then still counts.
		$next = gmdate('Y-m-d H:i:s', $started - self::OVERLAP);
		self::remember(array('service' => $key, 'read' => $started, 'error' => '',
			'freed' => array_filter($freed, function ($time) use ($next) { return $time >= $next; })));
		return array('ok' => true, 'message' => "$new newly refused, $gone reachable again, " . self::total() . ' in all.');
	}

	/** For the email settings page: what was read when, or what stands in the way. */
	public static function status_line(): string {
		$class = EmailSender::getDiscoveredProviders()[EmailSender::activeServiceKey()] ?? null;
		if (!$class || EmailSender::usesIncludedMail() || !$class::validateConfiguration()['valid']) {
			return '';
		}
		if (!is_subclass_of($class, 'RefusedAddressSource')) {
			return $class::getLabel() . ' can\'t tell this site which addresses bounce.';
		}
		$state = self::state();
		if (($state['service'] ?? '') !== $class::getKey()) {
			return 'Addresses that bounce: read once a day, not yet read.';
		}
		if (($state['error'] ?? '') !== '') {
			return (string)$state['error'];
		}
		$when = LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', (int)$state['read']), 'UTC', SessionControl::get_instance()->get_timezone(), 'M j, g:i A');
		$n = self::total();
		return ($n === 1 ? '1 account has' : $n . ' accounts have') . ' an address that mail can\'t reach. Read ' . $when . '.';
	}

	/**
	 * Whether the person may have their own address tried again: every refusal
	 * is a bounce, none a report of spam, and the newest is not too recent.
	 */
	public static function may_retry_own(string $address): bool {
		$newest = '';
		foreach (new MultiRefusedAddress(array('rfa_address' => RefusedAddress::normal($address))) as $row) {
			if ($row->get('rfa_reason') !== RefusedAddress::BOUNCED) {
				return false;
			}
			$newest = max($newest, (string)$row->get('rfa_refused_time'));
		}
		return $newest !== '' && $newest < gmdate('Y-m-d H:i:s', time() - self::RETRY_DAYS * 86400);
	}

	/**
	 * Let mail go to $address again: off the service's list, and off ours. The
	 * caller has checked who asks. Returns the services that still refuse it (a
	 * key limited to sending, a spam report the service keeps, a mailing list
	 * provider's own list). Our row goes all the same: the next check brings it
	 * back if nothing changed there.
	 *
	 * @return string[] their names, none when the address is free
	 */
	public static function try_again(string $address): array {
		$address = RefusedAddress::normal($address);
		$class = self::source();
		$email_services = EmailSender::getDiscoveredProviders();
		$still = array();
		foreach (new MultiRefusedAddress(array('rfa_address' => $address)) as $row) {
			$service = (string)$row->get('rfa_provider');
			if ($class !== null && $service === $class::getKey()) {
				try {
					$free = $class::allowAddress($address);
				} catch (Exception $e) {
					error_log('[RefusedAddresses] ' . $service . ' would not take an address off its list: ' . $e->getMessage());
					$free = false;
				}
				if (!$free) {
					$still[] = $class::getLabel();
				} elseif (!$class::refusedListIsWhole()) {
					// The next read goes over the last hour again and must not take the old bounce for a new one.
					$state = self::state();
					$state['freed'][md5($address)] = gmdate('Y-m-d H:i:s');
					self::remember($state);
				}
			} elseif (!isset($email_services[$service])) {
				$still[] = ucfirst($service);
			}
			SystemBase::rule_checked_write(function () use ($row) { $row->permanent_delete(); });
		}
		return $still;
	}

	/**
	 * What the person is told on their dashboard when mail to them is refused,
	 * with the way out: another address, or trying this one again. '' when
	 * there is nothing to say.
	 */
	public static function own_notice(User $user): string {
		$address = (string)$user->get('usr_email');
		$row = RefusedAddress::of($address);
		if (!$row) {
			return '';
		}
		$since = $row->get_local('rfa_refused_time', 'M j, Y');
		$what = array(
			RefusedAddress::BOUNCED => 'Mail to ' . $address . ' has bounced since ' . $since,
			RefusedAddress::COMPLAINED => 'You marked our mail to ' . $address . ' as spam on ' . $since,
			RefusedAddress::UNSUBSCRIBED => 'You unsubscribed ' . $address . ' from all our mail on ' . $since,
		)[$row->get('rfa_reason')] ?? 'Our email service has blocked ' . $address . ' since ' . $since;
		return '<div class="alert alert-warning"><div class="alert-body">' . htmlspecialchars($what)
			. ', so password resets and notices may not reach you. <a href="/profile/account_edit">Change your address</a>'
			. (self::may_retry_own($address)
				? ', or if it works again: ' . PublicPageBase::action_button('Try again', '/profile/email_try_again')
				: '.')
			. '</div></div>';
	}

	/**
	 * Of two refusals of one address, whether $a is the one to keep: a report of
	 * spam before anything else (the person may not take that back themselves),
	 * the first of two for one reason, else the newest.
	 */
	private static function outweighs(array $a, array $b): bool {
		if ($a['reason'] === $b['reason']) {
			return $a['time'] < $b['time'];
		}
		return $a['reason'] === RefusedAddress::COMPLAINED
			|| ($b['reason'] !== RefusedAddress::COMPLAINED && $a['time'] > $b['time']);
	}

	/** Of these addresses, the ones an account has. */
	private static function with_account(array $addresses): array {
		$found = array();
		foreach (array_chunk($addresses, 1000) as $chunk) {
			$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT DISTINCT lower(usr_email) FROM usr_users WHERE lower(usr_email) IN ('
				. implode(',', array_fill(0, count($chunk), '?')) . ')');
			$q->execute(array_values(array_map('strval', $chunk)));
			$found = array_merge($found, $q->fetchAll(PDO::FETCH_COLUMN));
		}
		return $found;
	}

	/** Rows whose address no account has any more, of whatever service. */
	private static function drop_strangers(): void {
		$rows = DbConnector::get_instance()->get_db_link()->query('SELECT rfa_refused_address_id FROM rfa_refused_addresses
			WHERE NOT EXISTS (SELECT 1 FROM usr_users WHERE lower(usr_email) = rfa_address)')->fetchAll(PDO::FETCH_COLUMN);
		foreach ($rows as $id) {
			(new RefusedAddress($id, TRUE))->permanent_delete();
		}
	}

	/** How many addresses are refused, by any service. */
	private static function total(): int {
		return (int)DbConnector::get_instance()->get_db_link()->query('SELECT count(DISTINCT rfa_address) FROM rfa_refused_addresses')->fetchColumn();
	}

	private static function state(): array {
		$state = json_decode((string)Globalvars::get_instance()->get_setting(self::STATE, true, true), true);
		return is_array($state) ? $state : array();
	}

	private static function remember(array $state): void {
		Setting::put(self::STATE, json_encode($state));
	}
}
