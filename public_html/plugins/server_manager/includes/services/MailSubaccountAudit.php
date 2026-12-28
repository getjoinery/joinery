<?php
/**
 * MailSubaccountAudit - what stands at the mail provider, against what this
 * site has on record.
 *
 * A subaccount cannot be deleted at the provider, only closed, so one that
 * nothing here names any more stays open and listed until a person notices.
 * This lists every subaccount of the account with the record that owns it (a
 * hosted site's provision, a connected site's mail row, or this site's own
 * mail), and says which are open with nothing behind them.
 *
 * One with no record here is a leftover only when a test made it. Any other
 * may be in use where this site cannot see it (another management node's
 * customer, or that node's own mail), so it is listed as not known here, with
 * the domains it sends for, and never called unused.
 *
 * Close from here is narrow on purpose. One provider account may serve more
 * than one management node, so a subaccount with no record HERE may be a
 * customer's on another node. Only a test's leftover may be closed from this
 * list: its name starts with the test prefix (TEST_NAME_PREFIX, as the
 * provider keeps it), it is open, and no live record here names it. Anything
 * else is closed through the record that owns it.
 *
 * @version 1.1 - this site's own sending subaccount is named, and one with no record here is a leftover only when
 *   it is a test's
 * @version 1.0
 */
class MailSubaccountAudit {

	/** A live record here names it. */
	const STANDING_IN_USE = 'in_use';
	/** A record here names it, and that record has ended (removed, or released). */
	const STANDING_ENDED = 'ended';
	/** This site sends its own mail through it. */
	const STANDING_OWN_MAIL = 'own_mail';
	/** Nothing here names it. */
	const STANDING_NO_RECORD = 'no_record';

	/**
	 * One entry per subaccount, sorted so what needs a look is first:
	 *   id, name, open (bool), used, limit, standing (a STANDING_*),
	 *   record (words naming the owner, '' when none), record_url ('' when none),
	 *   leftover (open, its record ended or a test's with none), closable (may be
	 *   closed here), unknown (open with no record here, and no test's),
	 *   sends_for (an unknown one's sender domains; null when they were not read).
	 *
	 * $read_domains asks the provider for each unknown one's sender domains, one
	 * call each: that is what tells this site's own mail from a stranger's.
	 */
	public static function rows(Smtp2GoClient $client, bool $read_domains = true): array {
		$out = array();
		foreach ($client->listSubaccounts() as $entry) {
			$id = trim((string)($entry['id'] ?? ''));
			if ($id === '') {
				continue;
			}
			$name = (string)($entry['name'] ?? '');
			$open = strtolower(trim((string)($entry['state'] ?? ''))) !== 'closed';
			$owner = self::owner($id);
			$is_test = self::isTestName($name);
			$unknown = $open && !$is_test && $owner['standing'] === self::STANDING_NO_RECORD;
			$sends_for = null;
			if ($unknown && $read_domains) {
				try {
					$sends_for = $client->listDomains($id);
				} catch (\Throwable $e) {
					error_log('MailSubaccountAudit: sender domains of ' . $id . ' not read: ' . $e->getMessage());
				}
				$own = self::ownMailDomain();
				if ($own !== '' && in_array($own, (array)$sends_for, true)) {
					$unknown = false;
					$owner = array('standing' => self::STANDING_OWN_MAIL,
						'record' => 'This site\'s own mail (' . $own . ')', 'record_url' => '');
				}
			}
			$leftover = $open && ($owner['standing'] === self::STANDING_ENDED
				|| ($is_test && $owner['standing'] === self::STANDING_NO_RECORD));
			$out[] = $owner + array(
				'id'       => $id,
				'name'     => $name,
				'open'     => $open,
				'used'     => (int)($entry['plan_used'] ?? 0),
				'limit'    => (int)($entry['plan_size'] ?? 0),
				'leftover' => $leftover,
				'closable' => $leftover && $is_test,
				'unknown'   => $unknown,
				'sends_for' => $sends_for,
			);
		}
		usort($out, function ($a, $b) {
			return array(!$a['leftover'], !$a['unknown'], !$a['open'], $a['name'])
				<=> array(!$b['leftover'], !$b['unknown'], !$b['open'], $b['name']);
		});
		return $out;
	}

	/** Does the provider's name carry the test prefix? (test_ arrives there as "test-".) */
	public static function isTestName(string $name): bool {
		$prefix = Smtp2GoClient::subaccountName(CustomerCloudProvision::TEST_NAME_PREFIX . 'x');
		return strpos($name, substr($prefix, 0, -1)) === 0;
	}

	/** The domain this site sends its own mail from when SMTP2GO carries that mail, else ''. */
	private static function ownMailDomain(): string {
		$settings = Globalvars::get_instance();
		if (!in_array('smtp2go', array($settings->get_setting('email_service'), $settings->get_setting('email_fallback_service')), true)) {
			return '';
		}
		$from = (string)$settings->get_setting('defaultemail');
		return strtolower(trim((string)substr((string)strrchr($from, '@'), 1)));
	}

	/** The record here that names this subaccount: standing, record, record_url. */
	public static function owner(string $subaccount_id): array {
		$provision = (new MultiCustomerCloudProvision(array('cvp_smtp2go_subaccount_id' => $subaccount_id)))->first();
		if ($provision !== null) {
			$gone = trim((string)$provision->get('cvp_delete_time')) !== '';
			return array(
				'standing'   => $gone ? self::STANDING_ENDED : self::STANDING_IN_USE,
				'record'     => 'Hosted site ' . $provision->get('cvp_domain') . ($gone ? ' (removed)' : ' (' . $provision->get('cvp_status') . ')'),
				'record_url' => '',
			);
		}
		$tenant = (new MultiServiceTenant(array('provider_subaccount_id' => $subaccount_id)))->first();
		if ($tenant !== null) {
			$ended = trim((string)$tenant->get('svt_delete_time')) !== ''
				|| (string)$tenant->get('svt_state') === ServiceTenant::STATE_RELEASED;
			return array(
				'standing'   => $ended ? self::STANDING_ENDED : self::STANDING_IN_USE,
				'record'     => 'Connected site ' . $tenant->get('svt_host') . ' (' . ($ended ? 'released' : $tenant->get('svt_state')) . ')',
				'record_url' => '/admin/server_manager/service_tenants',
			);
		}
		return array('standing' => self::STANDING_NO_RECORD, 'record' => '', 'record_url' => '');
	}

	/**
	 * Close a test's leftover. Read again from the provider first: the page
	 * the click came from may be old, and the rule is checked against what
	 * stands now. Returns the subaccount's name.
	 */
	public static function closeLeftover(Smtp2GoClient $client, string $subaccount_id): string {
		foreach (self::rows($client, false) as $row) {
			if ($row['id'] !== $subaccount_id) {
				continue;
			}
			if (!$row['closable']) {
				throw new RuntimeException($row['name'] . ' is not a test leftover: '
					. (!$row['open'] ? 'it is already closed.'
						: ($row['standing'] === self::STANDING_IN_USE ? 'a record here still uses it.'
							: 'its name does not start with the test prefix, so it may belong to another management node.')));
			}
			$client->closeSubaccount($subaccount_id);
			return $row['name'];
		}
		throw new RuntimeException('The provider no longer lists that subaccount.');
	}
}
