<?php
/**
 * IncidentSourceFixListMalformed - plane:fix_list_malformed: the stored list of
 * security holes to build fixes for held an entry its own task never writes.
 *
 * The Watch Upstream Security Fixes task keeps that list in a setting, and the
 * automatic fix builder reads it (PackageFixAuto). The builder works only on
 * packages we make fixes for and passes every other entry over; one whose
 * package name or CVE number has no shape the task writes was put there by
 * something else, so it is told though nothing came of it.
 *
 * Read from the builder's own record, which only root writes. Raised on this
 * management node's own node, and only where the builder issues the fixes
 * (PackageFixAuto::role() 'issuer'). Clears once a day has passed with no such
 * entry (PackageFixAuto::MALFORMED_KEEP).
 *
 * @version 1.0
 */
class IncidentSourceFixListMalformed implements IncidentSourceWithoutAgent {

	const NAME = 'plane:fix_list_malformed';

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node): ?array {
		if (!ReleaseLogWatch::isSelf($node) || PackageFixAuto::role() !== 'issuer') {
			return null;
		}
		return self::from_state(PackageFixAuto::state());
	}

	/** The incident the builder's record calls for, or null. Pure. */
	public static function from_state(array $runner): ?array {
		$seen = $runner['malformed'] ?? null;
		if (!is_array($seen) || (int)($seen['count'] ?? 0) < 1) {
			return null;
		}
		$n = (int)$seen['count'];
		return array(
			'title'    => 'The list of security holes to build fixes for held ' . ($n === 1 ? 'an entry' : $n . ' entries') . ' our own task never writes',
			'severity' => IncidentRecord::SEVERITY_CRITICAL,
			'detail'   => array(
				'What happened' => 'The automatic fix builder passed ' . ($n === 1 ? 'it' : 'them') . ' over and built nothing for '
					. ($n === 1 ? 'it' : 'them') . '. The other fixes go on as usual.',
				'Last seen'     => gmdate('Y-m-d H:i', (int)($seen['at'] ?? 0)) . ' UTC',
				'What it means' => 'Something other than the Watch Upstream Security Fixes task wrote to this site\'s settings. This is the server every release comes from, '
					. 'so treat it as a sign that someone else may be able to write to its database.',
				'What to do'    => 'Look at who signed in and what changed on this server, and change its database password if anything is not yours.',
				'Clears'        => 'a day after the last such entry',
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		return 'No such entry was seen for a day.';
	}
}
?>
