<?php
/**
 * ServiceTenant — one self-hosted site's standing with one service this
 * operator runs (specs/services_phase2_platform.md §6, umbrella contract C2).
 *
 * A site that uses our outbound mail or our backup storage holds one row per
 * service. The row is KEYED BY THE CONNECTED KEY (svt_apk_api_key_id, D2): the
 * Connect flow mints one API key per site, so the key is the site. The host is
 * a label the site reports and may change; a renamed site keeps its row and
 * its backup storage.
 *
 * What decides whether the service works is the date: svt_paid_until, null
 * meaning never entitled. A payment writes it (JoineryServicesFulfillment,
 * the line named in svt_odi_order_item_id), and an operator can write it from
 * the Service Tenants admin page. The reconcile compares it every pass, moves
 * it to a paying subscription's period end, and walks the row down the core
 * ServiceTenantLadder when it has passed.
 *
 * The states:
 *
 *   unpaid        the row exists (the site asked) and no date was ever set.
 *                 Nothing has been minted.
 *   provisioning  entitled, and the provider-side pieces are being built
 *                 (mail only: a subaccount without its sender domain yet).
 *   active        entitled and working.
 *   suspended     the date passed and the grace window ran out: mail's
 *                 subaccount is closed, the backup storage broker refuses the tenant.
 *                 The 90-day retention clock (svt_prune_after_time) runs from
 *                 svt_revoked_time. A new date reactivates in place.
 *   released      the customer left the service (the switch-over) or the
 *                 account holder disconnected the site. Same retention clock.
 *
 * A NODE-LINKED ROW (svt_mgn_managed_node_id set, no key) is a Managed site
 * that moved to its customer's own cloud account
 * (specs/managed_to_self_hosted_transfer.md §5a). It never ran the Connect
 * flow, so the site cannot call enrol, status or release; the plane's
 * reconcile and the operator's grant and release are the only things that
 * reach it. Its backup storage is the fleet path under the node's own slug,
 * not the broker's: the figure is the node's measured backup bytes, and
 * suspending it switches the node's fleet backups off.
 *
 * THE FIGURE IS NOT A METER THE PLANE TRUSTS. For mail it is the provider's
 * month-to-date count (read by the reconcile; the webhook nudges it between
 * reads); the provider enforces the limit. For backup storage it is the sum of
 * the ledger's completed objects, which the broker keeps exact; the broker
 * refuses a run that would cross the allowance.
 *
 * @version 1.9 - svt_nudged also keeps the site's word on its own backups (JoineryServices::noteBackupWord())
 * @version 1.8 - svt_backup_frequency, svt_verify_every_days: the site's own backup schedule as it last reported it
 * @version 1.7 - a backups row that becomes active tells the servers it pays for (JoinedServers::backups_started)
 * @version 1.6 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.5 - svt_mail_probed_time: the hourly provider check of an unverified node-linked mail row
 * @version 1.4 - svt_odi_order_item_id: the store line that pays for the row (a subscription's period end is
 *               followed by the reconcile); svt_nudged: the reminder emails already sent, so each goes once
 * @version 1.3 - permanent_delete() refuses while the row holds anything at a provider (provider_holding()):
 *               an open mail subaccount, or backup copies not yet pruned; so an account is removed only after
 *               its services are released and their retention has run
 * @version 1.2 - an account removed for good removes its tenants through their own permanent_delete(), so
 *               their storage spaces, ledger rows and runs go too: a flat cascade left them naming
 *               a tenant that no longer existed
 * @version 1.1 - svt_mgn_managed_node_id: the node-linked row of a site moved off Managed
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class ServiceTenantException extends SystemBaseException {}

class ServiceTenant extends SystemBase {
	public static $prefix = 'svt';
	public static $tablename = 'svt_service_tenants';
	public static $access_class = 'config';
	public static $pkey_column = 'svt_service_tenant_id';

	const SERVICE_MAIL  = 'mail';
	const SERVICE_SHELF = 'shelf';
	const SERVICES = array(self::SERVICE_MAIL, self::SERVICE_SHELF);

	/** Before any date: the site asked, nothing was minted. */
	const STATE_UNPAID       = 'unpaid';
	const STATE_PROVISIONING = ServiceTenantLadder::STATE_PROVISIONING;
	const STATE_ACTIVE       = ServiceTenantLadder::STATE_ACTIVE;
	const STATE_SUSPENDED    = ServiceTenantLadder::STATE_SUSPENDED;
	const STATE_RELEASED     = ServiceTenantLadder::STATE_RELEASED;
	const STATES = array(
		self::STATE_UNPAID, self::STATE_PROVISIONING, self::STATE_ACTIVE,
		self::STATE_SUSPENDED, self::STATE_RELEASED,
	);

	/** Mail: where the sender domain stands at the provider. */
	const MAIL_DOMAIN_ADDED    = 'domain_added';
	const MAIL_DOMAIN_VERIFIED = 'domain_verified';

	/** Days backup storage is kept after suspension or release: a customer-facing promise. */
	const RETENTION_DAYS = 90;

	protected static $foreign_key_actions = array(
		// A tenant row without its account is a row nobody can act for. Through
		// each tenant's own permanent_delete(): a tenant has storage spaces,
		// ledger rows and runs of its own, which a flat delete would leave naming
		// nothing, and it refuses while it holds anything at a provider, so the
		// account's removal waits for the release and the retention.
		'svt_usr_user_id'     => array('action' => 'permanent_delete'),
		'svt_apk_api_key_id'  => array('action' => 'null'),
		'svt_mgn_managed_node_id' => array('action' => 'null'),
		// The line stops being followed; the date it last wrote stands.
		'svt_odi_order_item_id' => array('action' => 'null'),
	);

	public static $test_fixture = array(
		'values'       => array('svt_service' => 'mail', 'svt_state' => 'unpaid'),
		'update_field' => 'svt_host',
	);

	public static $field_specifications = array(
		'svt_service_tenant_id'  => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		// The getjoinery account the site is linked to, and the connected key
		// that IS the site (D2). The key id moves to a new key on re-connect.
		'svt_usr_user_id'        => array('type'=>'int8', 'is_nullable'=>false),
		'svt_apk_api_key_id'     => array('type'=>'int8'),
		// A Managed site moved to its customer's own cloud account: the node
		// the row acts on, in place of a key the site never had.
		'svt_mgn_managed_node_id' => array('type'=>'int8'),
		// The site's host as it last reported it: a label, refreshed on every
		// status call, never a key.
		'svt_host'               => array('type'=>'varchar(255)'),
		'svt_service'            => array('type'=>'varchar(16)', 'is_nullable'=>false,
			'allowed_values'=>array('mail', 'shelf')),
		// The tenant's name at the provider and in backup storage: t<id>, so a
		// bucket listing or a subaccount label names no customer.
		'svt_slug'               => array('type'=>'varchar(28)'),
		'svt_state'              => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'unpaid',
			'allowed_values'=>array('unpaid', 'provisioning', 'active', 'suspended', 'released')),
		// Entitlement: the date the tenant is paid through (null = never), and
		// the allowance in the service's unit (sends a month; bytes on the
		// shelf), snapshotted from the plan setting on every reconcile.
		'svt_paid_until'         => array('type'=>'timestamp(6)'),
		'svt_allowance'          => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0),
		// The store line that paid for the date (JoineryServicesFulfillment).
		// While it is a subscription that has not been cancelled, the
		// reconcile moves the date to its period end on every pass.
		'svt_odi_order_item_id'  => array('type'=>'int8'),
		// The reminder emails already sent for this row, as a JSON object of
		// event key => UTC time (ServicesNudge), so each is sent once; and the
		// site's word on its own backups, site:WORD => when it first said so.
		'svt_nudged'             => array('type'=>'text'),
		// The figure against the allowance and when it was measured, plus when
		// the plane last looked at this row at all.
		'svt_figure'             => array('type'=>'int8', 'is_nullable'=>false, 'default'=>0),
		'svt_figure_time'        => array('type'=>'timestamp(6)'),
		'svt_checked_time'       => array('type'=>'timestamp(6)'),
		// Shelf: when the ledger was last reconciled against a real listing.
		'svt_reconciled_time'    => array('type'=>'timestamp(6)'),
		// Shelf: the site's own backup schedule, as its status call last said it:
		// 'daily' or 'weekly', and the days between verifications (0 never).
		// Null when it has not said. What is late is judged by it.
		'svt_backup_frequency'   => array('type'=>'varchar(10)'),
		'svt_verify_every_days'  => array('type'=>'int4'),
		// The ladder's clock: when the date was first seen passed. Grace ends
		// svt_lapse_time + server_manager_services_grace_days.
		'svt_lapse_time'         => array('type'=>'timestamp(6)'),
		// When the service actually stopped (suspended past grace, or released),
		// and the day backup storage may be pruned: revoked + RETENTION_DAYS. Stored,
		// because it is a promise made to the customer on that day.
		'svt_revoked_time'       => array('type'=>'timestamp(6)'),
		'svt_prune_after_time'   => array('type'=>'timestamp(6)'),
		'svt_pruned_time'        => array('type'=>'timestamp(6)'),
		// Mail: the provider ids, the sender domain and where it stands, and
		// the DNS records the provider asked for (JSON, DnsRecordPlan shape),
		// kept so the site can ask for them again.
		'svt_provider_subaccount_id' => array('type'=>'varchar(64)'),
		'svt_provider_domain'    => array('type'=>'varchar(255)'),
		'svt_provider_user_id'   => array('type'=>'varchar(128)'),
		'svt_mail_state'         => array('type'=>'varchar(24)'),
		// When the reconcile last went to the provider about the domain: whether a node-linked row's
		// verifies, or to finish a release whose removal did not land. Each hourly.
		'svt_mail_probed_time'   => array('type'=>'timestamp(6)'),
		'svt_mail_records'       => array('type'=>'text'),
		// The sentence the site shows (a refusal's cause, a pause), or null.
		'svt_notice'             => array('type'=>'text'),
		'svt_note'               => array('type'=>'text'),
		'svt_create_time'        => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'svt_update_time'        => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'svt_delete_time'        => array('type'=>'timestamp(6)'),
	);


	function save($debug = false) {
		if (!(int)$this->get('svt_usr_user_id')) {
			throw new ServiceTenantException('A service tenant row belongs to an account.');
		}
		if (!in_array((string)$this->get('svt_service'), self::SERVICES, true)) {
			throw new ServiceTenantException("Unknown service '" . $this->get('svt_service') . "'.");
		}
		$state = $this->get('svt_state') ?: self::STATE_UNPAID;
		if (!in_array($state, self::STATES, true)) {
			throw new ServiceTenantException("Unknown tenant state '{$state}'.");
		}
		$starts = self::pays_for_backups($this->get('svt_service'), $state, $this->get('svt_revoked_time'))
			&& !($this->key && self::pays_for_backups($this->access_stored('svt_service'), $this->access_stored('svt_state'),
				$this->access_stored('svt_revoked_time')));
		$saved = parent::save($debug);
		if ($starts) {
			JoinedServers::backups_started($this);
		}
		return $saved;
	}

	/** Whether a row with these values has its site backed up (JoinedServers::backups_state). */
	private static function pays_for_backups($service, $state, $revoked): bool {
		return (string)$service === self::SERVICE_SHELF && (string)$state === self::STATE_ACTIVE && !$revoked;
	}

	/**
	 * What this row still holds at a provider, as a sentence, or null when it
	 * holds nothing: an open mail subaccount, or backup copies not yet pruned.
	 * Removing the row would leave those running with nothing pointing at
	 * them, so permanent_delete() refuses while this answers.
	 */
	public function provider_holding(): ?string {
		$site = trim((string)$this->get('svt_host')) ?: 'service tenant #' . (int)$this->key;
		if ((string)$this->get('svt_service') === self::SERVICE_MAIL) {
			if (trim((string)$this->get('svt_provider_subaccount_id')) !== '' && $this->get('svt_revoked_time') === null) {
				return "{$site} still has an open mail subaccount at the provider. Release it on Service Tenants first.";
			}
			return null;
		}
		if ($this->get('svt_pruned_time') !== null) {
			return null;
		}
		$holds = $this->is_node_linked()
			? $this->linked_node() !== null
			: (bool)StorageSpace::of_owner(StorageSpace::OWNER_TENANT, (int)$this->key);
		if (!$holds) {
			return null;
		}
		return trim((string)$this->get('svt_prune_after_time')) !== ''
			? "{$site} still has backup copies in backup storage, kept until " . $this->get_local('svt_prune_after_time', 'M j, Y')
				. ' and pruned then.'
			: "{$site} still has backup copies in backup storage. Release it on Service Tenants first; its copies are pruned "
				. self::RETENTION_DAYS . ' days later.';
	}

	/** Refuses while the row holds anything at a provider (provider_holding()). */
	function permanent_delete($debug = false) {
		$holding = $this->provider_holding();
		if ($holding !== null) {
			throw new SystemDisplayableError('Cannot delete: ' . $holding);
		}
		return parent::permanent_delete($debug);
	}

	function permanent_delete_dry_run() {
		$result = parent::permanent_delete_dry_run();
		$holding = $this->provider_holding();
		if ($holding !== null) {
			$result['can_delete'] = false;
			$result['blocking_reasons'][] = $holding;
		}
		return $result;
	}

	/** A Managed site moved to its customer's own account: reached through its node, not a key. */
	public function is_node_linked(): bool {
		return (int)$this->get('svt_mgn_managed_node_id') > 0;
	}

	/** The node a node-linked row acts on, or null (not node-linked, or the node is gone). */
	public function linked_node(): ?ManagedNode {
		$id = (int)$this->get('svt_mgn_managed_node_id');
		if ($id <= 0) {
			return null;
		}
		$node = new ManagedNode($id, TRUE);
		return ($node->key && !$node->get('mgn_delete_time')) ? $node : null;
	}

	/**
	 * Every live row of the same site, this one included, keyed by service:
	 * the rows sharing its connected key, or for a node-linked row its node.
	 */
	public function siteRows(): array {
		$opts = $this->is_node_linked()
			? array('node_id' => (int)$this->get('svt_mgn_managed_node_id'))
			: array('api_key_id' => (int)$this->get('svt_apk_api_key_id'));
		$out = array();
		if (reset($opts) <= 0) {
			return array((string)$this->get('svt_service') => $this);
		}
		$rows = new MultiServiceTenant($opts + array('deleted' => false), array('svt_service_tenant_id' => 'ASC'));
		foreach ($rows as $row) {
			if ((int)$row->get('svt_usr_user_id') === (int)$this->get('svt_usr_user_id')) {
				$out[(string)$row->get('svt_service')] = $row;
			}
		}
		$out[(string)$this->get('svt_service')] = $this;
		return $out;
	}

	/** A node's node-linked row for one service, or null. */
	public static function forNode(int $node_id, string $service): ?ServiceTenant {
		if ($node_id <= 0) {
			return null;
		}
		$rows = new MultiServiceTenant(array(
			'node_id' => $node_id, 'service' => $service, 'deleted' => false,
		), array('svt_service_tenant_id' => 'DESC'), 1);
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}

	/**
	 * Keep the backup schedule a site's status call said (backup_frequency,
	 * verify_every_days), on this row only: the caller saves it. What it does
	 * not say, or says in no form known here, is not known. Returns whether
	 * anything changed.
	 */
	public function take_backup_schedule(array $said): bool {
		$frequency = $said['backup_frequency'] ?? null;
		$days = LibraryFunctions::whole_number($said['verify_every_days'] ?? '', -1);
		$new = array(
			'svt_backup_frequency'  => in_array($frequency, array('daily', 'weekly'), true) ? $frequency : null,
			'svt_verify_every_days' => $days < 0 ? null : min($days, 3650),
		);
		$changed = false;
		foreach ($new as $field => $value) {
			if ((string)$this->get($field) !== (string)$value) {
				$this->set($field, $value);
				$changed = true;
			}
		}
		return $changed;
	}

	/** How often the site backs up ('daily', 'weekly', null when not known). */
	public function backup_frequency(): ?string {
		return $this->get('svt_backup_frequency') ?: null;
	}

	/** Days between the site's verifications, 0 for never; the shipped interval when not known. */
	public function verify_every_days(): int {
		return LibraryFunctions::whole_number($this->get('svt_verify_every_days'), BackupSafety::DEFAULT_VERIFY_EVERY_DAYS);
	}

	/** Is the date set and still ahead of now? The one question entitlement asks. */
	public function entitled(?string $now = null): bool {
		$until = trim((string)$this->get('svt_paid_until'));
		if ($until === '') {
			return false;
		}
		return $until > ($now ?? gmdate('Y-m-d H:i:s'));
	}

	/** The service works right now: active and entitled. */
	public function usable(?string $now = null): bool {
		return (string)$this->get('svt_state') === self::STATE_ACTIVE && $this->entitled($now);
	}

	/** The DNS records the mail provider asked for, as stored. */
	public function mailRecords(): array {
		$raw = $this->get('svt_mail_records');
		if (is_string($raw)) { $raw = json_decode($raw, true); }
		return is_array($raw) ? $raw : array();
	}

	/** The row for one connected key and one service, or null. */
	public static function forKey(int $api_key_id, string $service): ?ServiceTenant {
		if ($api_key_id <= 0) {
			return null;
		}
		$rows = new MultiServiceTenant(array(
			'api_key_id' => $api_key_id, 'service' => $service, 'deleted' => false,
		), array('svt_service_tenant_id' => 'DESC'), 1);
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}

	/** The account's rows for one host label (both services), newest first. */
	public static function forHost(int $user_id, string $host): array {
		$out = array();
		$rows = new MultiServiceTenant(array(
			'user_id' => $user_id, 'host' => strtolower(trim($host)), 'deleted' => false,
		), array('svt_service_tenant_id' => 'DESC'));
		foreach ($rows as $row) {
			$out[] = $row;
		}
		return $out;
	}
}

class MultiServiceTenant extends SystemMultiBase {
	protected static $model_class = 'ServiceTenant';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['user_id'])) {
			$filters['svt_usr_user_id'] = array((int)$this->options['user_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['api_key_id'])) {
			$filters['svt_apk_api_key_id'] = array((int)$this->options['api_key_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['node_id'])) {
			$filters['svt_mgn_managed_node_id'] = array((int)$this->options['node_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['service'])) {
			$filters['svt_service'] = array((string)$this->options['service'], PDO::PARAM_STR);
		}
		if (isset($this->options['host'])) {
			$filters['svt_host'] = array((string)$this->options['host'], PDO::PARAM_STR);
		}
		if (isset($this->options['state'])) {
			$filters['svt_state'] = array((string)$this->options['state'], PDO::PARAM_STR);
		}
		if (isset($this->options['states']) && is_array($this->options['states']) && count($this->options['states'])) {
			$wanted = array_map(function ($s) {
				return preg_replace('/[^a-z_]/', '', (string)$s);
			}, $this->options['states']);
			$filters['svt_state'] = SqlCondition::bind('IN (?)', $wanted);
		}
		if (isset($this->options['provider_user_id'])) {
			$filters['svt_provider_user_id'] = array((string)$this->options['provider_user_id'], PDO::PARAM_STR);
		}
		if (isset($this->options['provider_subaccount_id'])) {
			$filters['svt_provider_subaccount_id'] = array((string)$this->options['provider_subaccount_id'], PDO::PARAM_STR);
		}
		// Rows whose backup storage may be pruned now.
		if (!empty($this->options['prune_due'])) {
			$filters['svt_prune_after_time'] = "<= now() AND svt_pruned_time IS NULL";
		}

		return $this->_get_resultsv2('svt_service_tenants', $filters, $this->order_by, $only_count, $debug);
	}
}
