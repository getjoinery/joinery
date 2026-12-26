<?php
/**
 * IncidentSourceForkSecurity - plane:fork_security: a site this node manages
 * runs a local fork, in use, that lacks a security fix its original has
 * (fork_security_notice.md).
 *
 * A local fork takes no updates, so no rollout brings it the fix. The site
 * works out which fixes its forks lack once an hour and records it with its
 * plugin checks (PluginProvisioning::recordFleetReport(), the section
 * fork_security); the status check carries the record here as plugin_checks.
 * This reads it off the node's row and works nothing out about packages.
 *
 * WHO IS HOSTILE: the site. The record is its own words, so every field is
 * held to its shape and bounds (ForkSecurity::normalize()) before it is
 * shown, and what does not fit is left out and counted.
 *
 * Not raised:
 *   - on this management node's own node: its forks are told on the site
 *     itself, by core's Needs You source, and one fix is told once;
 *   - when the site did not say (no plugin_checks, or no fork_security in
 *     it: a site on a Joinery that records none). That is not "none";
 *   - for a fork whose answer is not known: the site records what it knows.
 *
 * Each fix is a part of the condition (IncidentSource): one incident a site
 * can stay open for months, and a fix nobody was told of is news whatever
 * was decided about the incident before.
 *
 * Clears when the site reports none, or stops saying; the words say which.
 *
 * @version 1.0
 */
class IncidentSourceForkSecurity implements IncidentSource {

	const NAME = 'plane:fork_security';

	/** The longest an evidence value may be: IncidentReconciler::apply_verdict() cuts there. */
	const VALUE_MAX = 1000;

	const THEN = "On the site's Plugins or Themes page: make the fix in the copy and list its version in its manifest "
		. '(list it all the same if the copy does not need it), or turn Updates from Joinery on to take the original again.';

	public function name(): string {
		return self::NAME;
	}

	/**
	 * What a node's last status says its site's forks lack: the section,
	 * held to its shape (lacking, more, unreadable), or null when the site
	 * did not say. Pure.
	 */
	public static function lacking_of($status_data): ?array {
		if (is_string($status_data)) {
			$status_data = json_decode($status_data, true);
		}
		if (!is_array($status_data) || !is_array($status_data['plugin_checks'] ?? null)
				|| !array_key_exists('fork_security', $status_data['plugin_checks'])) {
			return null;
		}
		return ForkSecurity::normalize($status_data['plugin_checks']['fork_security']);
	}

	/**
	 * The verdict for a section, or null when it says nothing is lacking.
	 * Pure: evaluate() adds what only the node's row knows.
	 *
	 * @param array $section lacking_of()'s answer
	 */
	public static function verdict_of(array $section): ?array {
		if ($section['lacking'] === array() && $section['more'] === 0 && $section['unreadable'] === 0) {
			return null;
		}
		$detail = array();
		$parts = array();
		$fixes = 0;
		$named = array();
		$unnamed = $section['more'];
		foreach ($section['lacking'] as $i => $fork) {
			$unnamed += $fork['more'];
			if ($fork['fixes'] !== array()) {
				$named[] = $fork;
			}
			$value = ($fork['version'] !== '' ? 'copy at ' . $fork['version'] . '; ' : '') . 'lacks ';
			$pieces = array();
			$full = false;
			foreach ($fork['fixes'] as $fix) {
				$fixes++;
				$parts[] = ForkSecurity::ref($fork['type'], $fork['name'], $fix['version']);
				if ($full) {
					continue;
				}
				// A whole fix or none: a value is never cut in the middle of
				// one. What does not fit is counted with what the site left out.
				$piece = $fix['version'] . ': ' . $fix['line'] . ($fix['since'] !== '' ? ' (since ' . substr($fix['since'], 0, 10) . ')' : '');
				$rest = count($fork['fixes']) - count($pieces) - 1 + $fork['more'];
				if (mb_strlen($value . implode('; ', array_merge($pieces, array($piece))) . ($rest > 0 ? '; and ' . $rest . ' more' : '')) > self::VALUE_MAX) {
					$full = true;
					continue;
				}
				$pieces[] = $piece;
			}
			$rest = count($fork['fixes']) - count($pieces) + $fork['more'];
			// Numbered, so two long names cut to one label's length stay two rows.
			$detail[($i + 1) . '. ' . ucfirst($fork['type']) . ' ' . $fork['name']] = $value . implode('; ', $pieces)
				. ($rest > 0 ? ($pieces ? '; and ' : '') . $rest . ' more' : '');
		}
		// The title counts what is named; a fork with only a count has its row.
		$forks = count($named);
		if ($forks === 0) {
			$title = $unnamed > 0 ? "Local forks lack security fixes the site's report had no room to name"
				: "The site's report on what its local forks lack could not be read";
		} elseif ($forks === 1 && $fixes === 1) {
			$title = 'A local fork lacks a security fix: ' . $named[0]['name'] . ' ' . $named[0]['fixes'][0]['version'];
		} else {
			$title = $forks . ' local fork' . ($forks === 1 ? ' lacks ' : 's lack ') . $fixes . ' security fix' . ($fixes === 1 ? '' : 'es');
		}
		if ($section['more'] > 0) {
			$detail['Not named'] = $section['more'] . ' more local fork' . ($section['more'] === 1 ? '' : 's') . ", left out of the site's report for room";
		}
		if ($section['unreadable'] > 0) {
			$detail['Not readable'] = $section['unreadable'] . ' entr' . ($section['unreadable'] === 1 ? 'y' : 'ies') . ' of the report did not fit and '
				. ($section['unreadable'] === 1 ? 'was' : 'were') . ' left out';
		}
		return array('title' => $title, 'severity' => IncidentRecord::SEVERITY_WARNING, 'detail' => $detail, 'parts' => $parts);
	}

	public function evaluate(ManagedNode $node): ?array {
		if ($node->is_self()) {
			return null;
		}
		$data = $node->get('mgn_last_status_data');
		if (is_string($data)) {
			$data = json_decode($data, true);
		}
		$section = self::lacking_of($data);
		$verdict = $section === null ? null : self::verdict_of($section);
		if ($verdict === null) {
			return null;
		}
		$checked = $data['plugin_checks']['checked'] ?? '';
		if (is_string($checked) && preg_match(ForkSecurity::TIME, $checked)) {
			$verdict['detail']['Reported'] = $checked . ' UTC';
		}
		// The site compares its copy with its own upgrade source, which is
		// not always this management node.
		$source = $node->reported_upgrade_source();
		if ($source !== '') {
			$verdict['detail']['Upgrade source'] = $source === 'ip' ? 'an IP address' : $source;
		}
		$verdict['detail']['Then'] = self::THEN;
		return $verdict;
	}

	public function cleared_text(ManagedNode $node): string {
		return self::lacking_of($node->get('mgn_last_status_data')) === null
			? 'The site no longer says what its local forks lack.'
			: 'The site reports no local fork in use that lacks a security fix.';
	}
}
