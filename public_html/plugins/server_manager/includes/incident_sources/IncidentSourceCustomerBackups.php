<?php
/**
 * IncidentSourceCustomerBackups — plane:customer_backups: a customer of backup
 * storage has had no run finish here, or no backup it reported verified, for
 * longer than its schedule allows (specs/storage_targets.md F1, F2); or one who
 * pays for it has had none at all since it could have. Raised on this
 * management node's own node, one incident naming every such customer;
 * cleared when none is left.
 *
 * Read from the runs the broker recorded (svr_shelf_runs): finished runs and
 * the verifies the site reported (shelf_verified_run). The rule is the one a
 * self-hosted site's Backups page applies to itself (BackupSafety::
 * site_warnings), by the backup schedule the site's status call last said; one
 * that has not said it is judged as daily, with the shipped weekly verify
 * interval. A site moved off Managed (a node-linked row) is watched as the node
 * it was.
 *
 * That rule says nothing before a customer's first run. The one who never
 * had a run is JoineryServices::paidWithoutBackup()'s: not one whose site
 * says it has no recovery key, which its owner is reminded of
 * (ServicesNudge), or that its backups are kept elsewhere.
 *
 * @version 1.3 - a customer who pays for backup storage and has had no backup at all since it could have (never_any())
 * @version 1.2 - the limits follow the site's own schedule (BackupSafety::backup_gap_days())
 * @version 1.1 - an IncidentSourceWithoutAgent: still asked about a node whose agent moved away
 * @version 1.0
 */
class IncidentSourceCustomerBackups implements IncidentSourceWithoutAgent {
	const NAME = 'plane:customer_backups';

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		if (!ReleaseLogWatch::isSelf($node)) {
			return null;
		}
		$now = time();
		return self::condition(self::gaps($now) + self::never_any($now));
	}

	public function cleared_text(ManagedNode $node): string {
		return 'Every customer of backup storage whose site can send backups here has a recent one and a recent verified one.';
	}

	/**
	 * Every active customer of backup storage with a gap: label => list of
	 * ['kind' => 'offsite'|'verify', 'since' => ?int].
	 */
	public static function gaps(int $now): array {
		$out = array();
		$rows = new MultiServiceTenant(array('service' => ServiceTenant::SERVICE_SHELF,
			'state' => ServiceTenant::STATE_ACTIVE, 'deleted' => false));
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT min(svr_create_time) AS first_run,
				max(CASE WHEN svr_state = 'finished' THEN svr_finish_time END) AS last_finished,
				max(svr_verified_time) AS last_verified
			FROM svr_shelf_runs WHERE svr_svt_service_tenant_id = ? AND svr_delete_time IS NULL");
		$unix = function ($t) {
			$u = ($t === null || $t === '') ? false : strtotime($t . ' UTC');
			return $u === false ? null : (int)$u;
		};
		foreach ($rows as $row) {
			if ($row->is_node_linked()) {
				continue;
			}
			$q->execute(array((int)$row->key));
			$r = $q->fetch(PDO::FETCH_ASSOC) ?: array();
			$gaps = BackupSafety::site_warnings($unix($r['first_run'] ?? null), $unix($r['last_finished'] ?? null),
				$unix($r['last_verified'] ?? null), $row->verify_every_days(), $now, $row->backup_frequency());
			if ($gaps) {
				$out[self::label($row)] = $gaps;
			}
		}
		return $out;
	}

	/**
	 * Every customer who pays for backup storage and whose site has not even
	 * begun a backup here, three days on: label => one gap, 'none' (switched
	 * on) or 'unused' (paid for, never switched on). One that began a run and
	 * finished none is gaps()'s.
	 */
	public static function never_any(int $now): array {
		$out = array();
		$rows = new MultiServiceTenant(array('service' => ServiceTenant::SERVICE_SHELF,
			'states' => array(ServiceTenant::STATE_ACTIVE, ServiceTenant::STATE_UNPAID), 'deleted' => false));
		foreach ($rows as $row) {
			$none = JoineryServices::paidWithoutBackup($row, $now);
			if ($none === null || (new MultiShelfRun(array('tenant_id' => (int)$row->key, 'deleted' => false)))->count_all() > 0) {
				continue;
			}
			$out[self::label($row)] = array(array('kind' => $none['on'] ? 'none' : 'unused', 'since' => $none['since']));
		}
		return $out;
	}

	private static function label(ServiceTenant $row): string {
		return trim((string)$row->get('svt_host')) ?: (trim((string)$row->get('svt_slug')) ?: ('customer #' . (int)$row->key));
	}

	/** The incident for these gaps, or null when there are none. Public and pure. */
	public static function condition(array $gaps): ?array {
		if (!$gaps) {
			return null;
		}
		$words = function (array $gap) {
			$when = $gap['since'] !== null ? 'since ' . gmdate('Y-m-d', (int)$gap['since']) : 'yet';
			if ($gap['kind'] === 'none') {
				return 'backup storage is on and paid for, and no backup has come ' . $when;
			}
			if ($gap['kind'] === 'unused') {
				return 'backup storage is paid for ' . $when . ' and the site never switched it on';
			}
			return $gap['kind'] === 'offsite'
				? 'no backup has finished here ' . $when
				: 'no backup has passed verification ' . $when;
		};
		$detail = array();
		foreach ($gaps as $label => $list) {
			$detail[$label] = ucfirst(implode('; ', array_map($words, $list))) . '.';
		}
		if (count($gaps) === 1) {
			$label = array_key_first($gaps);
			$title = $label . '\'s backups: ' . implode('; ', array_map($words, $gaps[$label]));
		} else {
			$title = count($gaps) . ' customers\' backups are not landing or not verified';
		}
		return array('title' => $title, 'severity' => IncidentRecord::SEVERITY_WARNING, 'detail' => $detail);
	}
}
?>
