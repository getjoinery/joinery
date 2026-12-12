<?php
/**
 * IncidentSourceCopyHoldsUpdates — plane:copy_holds_updates: a site has had a
 * copy for days, and is not updated meanwhile.
 *
 * A site with a copy takes no release: a rollout waits for it or passes it
 * over, and an update asked for by hand is refused
 * (StagedRolloutRunner::copy_hold(), copy_skip()). A copy is for a move, which
 * takes hours; one left dormant, stopped, or switched over and never kept
 * leaves its site behind every release from then on, and nothing else says so.
 * Raised on the site's node once its copy is WAIT_DAYS old, whatever state the
 * copy is in. Clears when the switch-over is kept or the copy is discarded.
 *
 * @version 1.0
 */
class IncidentSourceCopyHoldsUpdates implements IncidentSource {

	const NAME = 'plane:copy_holds_updates';

	/** How old a copy may be before its site's held updates need a person. */
	const WAIT_DAYS = 3;

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		$copy = SiteCopy::live_for_source((int)$node->key);
		if (!$copy) {
			return null;
		}
		$started = strtotime((string)$copy->get('scp_create_time') . ' UTC');
		if (!$started || time() - $started < self::WAIT_DAYS * 86400) {
			return null;
		}
		$runs = trim((string)$node->get('mgn_joinery_version'));
		$published = (string)StagedRolloutRunner::published_release();
		$waiting = $runs !== '' && $published !== '' && version_compare($published, $runs, '>');
		return array(
			'title'    => 'This site is not updated: its copy has waited more than ' . self::WAIT_DAYS . ' days',
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'detail'   => array(
				'Copy'         => $copy->status_label(),
				'Copy started' => gmdate('Y-m-d H:i', $started) . ' UTC',
				'Site runs'    => $runs !== '' ? $runs : 'not known',
				'Waiting'      => $waiting ? 'release ' . $published . ' is published and this site does not take it'
					: 'no newer release yet; the next one will pass this site by',
				'Why'          => 'A copy must run its site\'s exact release, so the site takes no release while it has one.',
				'Look'         => 'the site\'s Copy tab: switch over and keep it, or discard the copy; then update the site',
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		if (SiteCopy::live_for_source((int)$node->key)) {
			return 'The site\'s copy is newer than ' . self::WAIT_DAYS . ' days.';
		}
		return 'The site has no copy any more, so it takes releases again.';
	}
}
?>
