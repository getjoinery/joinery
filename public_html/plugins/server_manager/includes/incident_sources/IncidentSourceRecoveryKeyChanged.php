<?php
/**
 * IncidentSourceRecoveryKeyChanged - plane:recovery_key_changed: a site's
 * backup recovery key is not the one root recorded for it on its machine, or
 * root's record cannot be read.
 *
 * Every restore and copy approval of the site is sealed to root's record, so
 * until the two agree none can be approved, and nothing shows it before
 * somebody needs one. A change made on purpose is confirmed on the site's
 * Backups page with the previous key; one nobody made means somebody else can
 * write the site's settings.
 *
 * Judged on two status checks at least WAIT_SECONDS apart that both say so
 * (JobResultProcessor::RECOVERY_KEY_WRONG_SINCE), so a change being confirmed
 * raises nothing. Clears when a check says the two agree, or that the site has
 * no proven key to compare.
 *
 * @version 1.0
 */
class IncidentSourceRecoveryKeyChanged implements IncidentSource {

	const NAME = 'plane:recovery_key_changed';

	/** How long a person confirming a change is given. Status checks are about hourly, so in practice the second one. */
	const WAIT_SECONDS = 1800;

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		$status = $node->get('mgn_last_status_data');
		if (is_string($status)) {
			$status = json_decode($status, true);
		}
		if (!is_array($status)) {
			return null;
		}
		$rk = JobResultProcessor::status_recovery_key($status['recovery_key'] ?? null);
		$since = $status[JobResultProcessor::RECOVERY_KEY_WRONG_SINCE] ?? null;
		$looked = JobResultProcessor::status_meta($status)['recovery_key']['m'] ?? null;
		if ($rk === null || !is_string($since) || !is_string($looked) || (!$rk['unusable'] && $rk['matches'] !== false)
				|| strtotime($looked . ' UTC') - strtotime($since . ' UTC') < self::WAIT_SECONDS) {
			return null;
		}
		$effect = 'No restore or copy of this site can be approved until this is settled.';
		if ($rk['unusable']) {
			return array(
				'title'    => 'The recorded backup recovery key of this site cannot be read',
				'severity' => IncidentRecord::SEVERITY_CRITICAL,
				'detail'   => array(
					'Since'  => $since . ' UTC',
					'Effect' => $effect,
					'Fix'    => 'as root at the machine: joinery-agent recovery-key says what is wrong with the record, and joinery-agent recovery-key accept records the site\'s own key again',
				),
			);
		}
		$detail = array(
			'Since'           => $since . ' UTC',
			'The site\'s key' => substr((string)$rk['site_fingerprint'], 0, 16),
			'Recorded key'    => substr((string)$rk['fingerprint'], 0, 16) . ($rk['pinned_time'] ? ', recorded ' . $rk['pinned_time'] . ' UTC' : ''),
			'Effect'          => $effect,
			'If you changed it' => 'confirm the new key on the site\'s own Backups page with the previous recovery key. If the previous key is lost, run joinery-agent recovery-key accept as root at the machine',
			'If nobody changed it' => 'somebody who can write this site\'s settings did: find out who before accepting the new key',
		);
		if ($rk['declined_time'] !== null && $rk['declined_fingerprint'] === $rk['site_fingerprint']) {
			$detail['Declined'] = 'the change was declined on the site\'s Backups page at ' . $rk['declined_time'] . ' UTC, so the site still holds a key its owner refused';
		}
		return array(
			'title'    => 'Its backup recovery key is not the one its machine recorded',
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'detail'   => $detail,
		);
	}

	public function cleared_text(ManagedNode $node): string {
		$status = $node->get('mgn_last_status_data');
		if (is_string($status)) {
			$status = json_decode($status, true);
		}
		$rk = is_array($status) ? JobResultProcessor::status_recovery_key($status['recovery_key'] ?? null) : null;
		if ($rk !== null && $rk['matches'] === true) {
			return 'The site\'s recovery key and the one its machine recorded are the same.';
		}
		return 'The latest status check compares no recovery key here.';
	}
}
?>
