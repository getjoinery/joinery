<?php
/**
 * MailSubaccountAudit - what stands at the mail provider, against what this
 * site has on record.
 *
 * A subaccount cannot be deleted at the provider, only closed, so one that
 * nothing here names any more stays open and listed until a person notices.
 * This lists every subaccount of the account with the record that owns it (a
 * hosted site's provision, or a connected site's mail row), and says which
 * are open with nothing behind them.
 *
 * Close from here is narrow on purpose. One provider account may serve more
 * than one management node, so a subaccount with no record HERE may be a
 * customer's on another node. Only a test's leftover may be closed from this
 * list: its name starts with the test prefix (TEST_NAME_PREFIX, as the
 * provider keeps it), it is open, and no live record here names it. Anything
 * else is closed through the record that owns it.
 *
 * @version 1.0
 */
class MailSubaccountAudit {

	/** A live record here names it. */
	const STANDING_IN_USE = 'in_use';
	/** A record here names it, and that record has ended (removed, or released). */
	const STANDING_ENDED = 'ended';
	/** Nothing here names it. */
	const STANDING_NO_RECORD = 'no_record';

	/**
	 * One entry per subaccount, sorted so what needs a look is first:
	 *   id, name, open (bool), used, limit, standing (a STANDING_*),
	 *   record (words naming the owner, '' when none), record_url ('' when none),
	 *   leftover (open with nothing live behind it), closable (may be closed here).
	 */
	public static function rows(Smtp2GoClient $client): array {
		$out = array();
		foreach ($client->listSubaccounts() as $entry) {
			$id = trim((string)($entry['id'] ?? ''));
			if ($id === '') {
				continue;
			}
			$name = (string)($entry['name'] ?? '');
			$open = strtolower(trim((string)($entry['state'] ?? ''))) !== 'closed';
			$owner = self::owner($id);
			$leftover = $open && $owner['standing'] !== self::STANDING_IN_USE;
			$out[] = $owner + array(
				'id'       => $id,
				'name'     => $name,
				'open'     => $open,
				'used'     => (int)($entry['plan_used'] ?? 0),
				'limit'    => (int)($entry['plan_size'] ?? 0),
				'leftover' => $leftover,
				'closable' => $leftover && self::isTestName($name),
			);
		}
		usort($out, function ($a, $b) {
			return array(!$a['leftover'], !$a['open'], $a['name']) <=> array(!$b['leftover'], !$b['open'], $b['name']);
		});
		return $out;
	}

	/** Does the provider's name carry the test prefix? (test_ arrives there as "test-".) */
	public static function isTestName(string $name): bool {
		$prefix = Smtp2GoClient::subaccountName(CustomerCloudProvision::TEST_NAME_PREFIX . 'x');
		return strpos($name, substr($prefix, 0, -1)) === 0;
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
		foreach (self::rows($client) as $row) {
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
