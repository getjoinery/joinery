<?php
/**
 * IncidentSourceAgentUpdateRefused - plane:agent_update_refused: the node's
 * agent refused the update on offer to it (spec release_transparency, O7), or
 * has not managed to take one for a day.
 *
 * Read from mgn_agent_update_state, which the agent reports on every poll
 * (1.65.0 and later). Without it a refusal is seen only on the machine, as an
 * agent version that never moves. Three verdicts open it at once:
 *
 *  - unlogged: the binary carries the release signature but its release is
 *    not shown to be in the public log. That is the shape of a build the
 *    publisher was made to sign that nobody can see. Critical.
 *  - verify_failed: the artifact failed its checksum or signature. Damaged
 *    or tampered in transit or at rest. Critical.
 *  - version_rejected: the new agent did not start here, or did not keep
 *    running and was rolled back; the agent holds at its version until a
 *    newer release ships. Warning: the node works, it just stops taking
 *    agent updates.
 *
 * A machine that is full or too busy to install an update is none of these:
 * its agent reports fetch_failed and tries again by itself, and one waiting
 * for a job to end reports update_pending. Those open it, as a warning, only
 * when the agent has said nothing else for STUCK_AFTER_SECONDS
 * (mgn_agent_update_since to its last check-in): a disk that lets no program
 * run, or a program that hangs when it starts, never ends by itself.
 *
 * A refusal holds until the release on offer changes, so the incident clears
 * when the agent installs or accepts a later release and says so.
 *
 * @version 1.2 - a warning when the agent has not taken an update for a day
 * @version 1.1 - version_rejected covers an agent that never started, which was not rolled back
 * @version 1.0
 */
class IncidentSourceAgentUpdateRefused implements IncidentSource {

	const NAME = 'plane:agent_update_refused';

	const REFUSALS = array(
		'unlogged' => array(
			'severity' => IncidentRecord::SEVERITY_CRITICAL,
			'title'    => 'The agent refused an update that is not in the public log',
			'means'    => 'The new agent binary carries our release signature, but its release is not shown to be in the public log, '
				. 'and this machine installs only releases it can see there. A release signed and not logged is what a publisher '
				. 'forced to sign a build in secret would produce.',
			'next'     => 'Check that the release on offer was published and logged (Server Manager > Publish Upgrade, and the release '
				. 'log). If it was, publish again; if nobody published it, treat the signing key as compromised.',
		),
		'verify_failed' => array(
			'severity' => IncidentRecord::SEVERITY_CRITICAL,
			'title'    => 'The agent refused an update that failed verification',
			'means'    => 'The new agent binary failed its checksum or signature check, so it was damaged or altered after it was '
				. 'built. The agent keeps running its current version and will not retry this release.',
			'next'     => 'Publish a corrected release. If the files on the management node were not changed by a publish, find out what changed them.',
		),
		'version_rejected' => array(
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'title'    => 'The new agent version did not work on this machine',
			'means'    => 'The new agent version did not start, or did not keep running, on this machine, so the agent stays on its '
				. 'previous version until a newer release ships.',
			'next'     => 'Read the agent\'s log on the node for why the new version did not run, fix it and publish a newer release.',
		),
	);

	/** How long an agent may be in ManagedNode::AGENT_UPDATE_WAITING before a person is told. */
	const STUCK_AFTER_SECONDS = 86400;

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		if (trim((string)$node->get('mgn_agent_public_key')) === '') {
			return null;
		}
		$state = (string)$node->get('mgn_agent_update_state');
		$offered = trim((string)$node->get('mgn_agent_update_offered'));
		$running = trim((string)$node->get('mgn_agent_version'));
		if (in_array($state, ManagedNode::AGENT_UPDATE_WAITING, true)) {
			return self::stuck($node, $offered, $running);
		}
		if (!isset(self::REFUSALS[$state])) {
			return null;
		}
		$refusal = self::REFUSALS[$state];
		return array(
			'title'    => $refusal['title'],
			'severity' => $refusal['severity'],
			'detail'   => array(
				'Version refused' => $offered !== '' ? $offered : 'not named (the update manifest could not be read)',
				'Running'         => $running !== '' ? $running : 'not reported',
				'What it means'   => $refusal['means'],
				'What to do'      => $refusal['next'],
			),
		);
	}

	/** The agent has tried, or waited, for a day without taking an update; null before that. */
	private static function stuck(ManagedNode $node, string $offered, string $running): ?array {
		$when = static function (string $column) use ($node) {
			$value = trim((string)$node->get($column));
			return $value !== '' ? strtotime($value . ' UTC') : false;
		};
		$at = $when('mgn_agent_update_since');
		// Counted to its last check-in: a machine that is off is not trying (plane:agent_silent tells of that one).
		$seen = $when('mgn_agent_last_poll');
		if ($at === false || $seen === false || $seen - $at < self::STUCK_AFTER_SECONDS) {
			return null;
		}
		return array(
			'title'    => 'The agent has not managed to update for a day',
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'detail'   => array(
				'On offer'      => $offered !== '' ? $offered : 'not named (the update manifest could not be read)',
				'Running'       => $running !== '' ? $running : 'not reported',
				'Since'         => gmdate('Y-m-d H:i', $at) . ' UTC',
				'What it means' => 'The agent keeps running its current version. It tries again by itself, and each time something '
					. 'on this machine, or on the way to it, stops the update.',
				'What to do'    => 'Read the agent\'s log on the node for the reason it gives. A full disk, a folder that lets no '
					. 'program run, or a management node it cannot download from are the usual ones.',
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		if (trim((string)$node->get('mgn_agent_public_key')) === '') {
			return 'The node is no longer paired, so its agent no longer reports its updates here.';
		}
		$offered = trim((string)$node->get('mgn_agent_update_offered'));
		if ((string)$node->get('mgn_agent_update_state') === 'current') {
			return 'The agent is up to date' . ($offered !== '' ? " (v{$offered})" : '') . '.';
		}
		return $offered !== ''
			? "The agent no longer refuses the update on offer (v{$offered})."
			: 'The agent no longer refuses an update: none is on offer.';
	}
}
?>
