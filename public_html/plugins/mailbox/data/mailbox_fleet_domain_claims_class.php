<?php
/**
 * MailboxFleetDomainClaim - a tenant's ownership claim on a mail domain.
 *
 * (specs/mailbox_relay_shared_fleet.md § Enrollment step 2). Domain-ownership
 * verification is a SECURITY BOUNDARY, not bookkeeping: without it, tenant A
 * claims tenant B's domain and the fleet delivers B's mail into A's sealed
 * spool. The claim is a DNS TXT challenge (_joinery-fleet-challenge.<domain>
 * = the token). Several slots may claim one domain; the DNS record decides, and
 * one slot at a time has it proved. On success the fleet service
 * writes the domain into the tenant's shard-side allowlist (a set-domains
 * job), which the map merge then enforces on every subsequent sync — the
 * claim is checked continuously, not only at enrollment.
 *
 * @version 1.1 - only a proved claim stands in another slot's way, and the database keeps one proved claim per domain
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class MailboxFleetDomainClaimException extends SystemBaseException {}

class MailboxFleetDomainClaim extends SystemBase {
	public static $prefix = 'mfd';
	public static $tablename = 'mfd_mailbox_fleet_domain_claims';
	public static $access_class = 'config';
	public static $pkey_column = 'mfd_mailbox_fleet_domain_claim_id';

	const STATUS_PENDING  = 'pending';
	const STATUS_VERIFIED = 'verified';
	const STATUS_REVOKED  = 'revoked';

	/** The TXT record's host label, prepended to the claimed domain. */
	const CHALLENGE_LABEL = '_joinery-fleet-challenge';

	protected static $foreign_key_actions = [
		'mfd_mft_mailbox_fleet_slot_id' => ['action' => 'cascade'],
	];

	public static $field_specifications = array(
		'mfd_mailbox_fleet_domain_claim_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'mfd_mft_mailbox_fleet_slot_id'  => array('type'=>'int8', 'is_nullable'=>false),
		'mfd_domain'       => array('type'=>'varchar(255)', 'is_nullable'=>false),
		'mfd_txt_token'    => array('type'=>'varchar(80)'),
		'mfd_status'       => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'pending'),
		'mfd_verify_time'  => array('type'=>'timestamp(6)'),
		'mfd_create_time'  => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'mfd_update_time'  => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'mfd_delete_time'  => array('type'=>'timestamp(6)'),
	);

	/** One proved claim per domain, whichever of two proofs lands first. */
	public static $index_specifications = array(
		array('columns' => array('mfd_domain'), 'unique' => true, 'where' => "mfd_status = 'verified' AND mfd_delete_time IS NULL"),
	);

	// Row scope: no owner column, so the SystemBase default is staff-only —
	// correct for the REST surface. The fleet_* actions mediate customer access
	// (a claim is reachable only through the customer's own slot).


	/** The full TXT record host the tenant must create. */
	public function challengeHost(): string {
		return self::CHALLENGE_LABEL . '.' . strtolower(trim((string)$this->get('mfd_domain')));
	}

	/**
	 * The proved claim any OTHER slot holds on a domain, or null. Creating and
	 * proving a claim both check this: a domain's mail goes into one tenant's
	 * spool. A claim nobody has proved says only that somebody typed the name,
	 * so it stops nobody.
	 */
	public static function provenClaimByOtherSlot(string $domain, int $slot_id): ?MailboxFleetDomainClaim {
		$multi = new MultiMailboxFleetDomainClaim(array('domain' => $domain, 'status' => self::STATUS_VERIFIED, 'deleted' => false));
		$multi->load();
		foreach ($multi as $claim) {
			if (intval($claim->get('mfd_mft_mailbox_fleet_slot_id')) !== $slot_id) {
				return $claim;
			}
		}
		return null;
	}
}

class MultiMailboxFleetDomainClaim extends SystemMultiBase {
	protected static $model_class = 'MailboxFleetDomainClaim';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['slot_id'])) {
			$filters['mfd_mft_mailbox_fleet_slot_id'] = [intval($this->options['slot_id']), PDO::PARAM_INT];
		}

		if (isset($this->options['domain'])) {
			$filters['mfd_domain'] = [strtolower(trim((string)$this->options['domain'])), PDO::PARAM_STR];
		}

		if (isset($this->options['status'])) {
			$filters['mfd_status'] = [(string)$this->options['status'], PDO::PARAM_STR];
		}

		if (!empty($this->options['live'])) {
			$filters['mfd_status'] = "IN ('pending', 'verified')";
		}


		return $this->_get_resultsv2('mfd_mailbox_fleet_domain_claims', $filters, $this->order_by, $only_count, $debug);
	}
}
