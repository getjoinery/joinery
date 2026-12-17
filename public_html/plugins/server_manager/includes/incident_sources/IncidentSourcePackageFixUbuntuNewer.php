<?php
/**
 * IncidentSourcePackageFixUbuntuNewer - plane:package_fix_ubuntu_newer:
 * Ubuntu has shipped a newer build of a source package we carry a fix of
 * our own for (specs/package_fixes_ahead_of_ubuntu.md WP5). A warning, raised
 * on this management node's own node, saying which of two things to do:
 *
 *   - retire the recipe: Ubuntu's tracker shows every CVE it carries released
 *     on 26.04 and no machine reports Ubuntu's build lacking one, or machines
 *     handed it back and none holds (they read the build; the tracker trails
 *     a release). Machines
 *     hand it back by themselves, once Ubuntu's changelog names each CVE and
 *     its source carries each patch's code; setting the recipe to state=none
 *     and publishing removes it;
 *   - rebuild the recipe on Ubuntu's newer build: some of its CVEs are not in
 *     it, by the tracker or by a machine that read the build (its changelog
 *     does not name one, or its source does not carry the fix: CVE-2026-129291
 *     in php8.5 8.5.4-0ubuntu1.6, which the tracker shows released), and
 *     machines hold at our build, missing whatever else Ubuntu fixed.
 *
 * Either way it shows what the machines report (handed back, or holding
 * because Ubuntu's build lacks a CVE). Clears when the recipe is retired or
 * rebuilt on the newest Ubuntu build.
 *
 * @version 1.4 - an IncidentSourceWithoutAgent: still asked about a node whose agent moved away
 * @version 1.3 - a build the runner made that is to be retired raises nothing: the runner retires it
 * @version 1.2 - said in plain words (what happened, whether a server is exposed, what to do); not raised on a
 *                site that only passes fixes on; retire when the machines handed back, whatever the tracker says
 * @version 1.1 - a machine reporting Ubuntu's build lacking a CVE makes the recipe one to rebuild, never to retire (owner Q6)
 * @version 1.0
 */
class IncidentSourcePackageFixUbuntuNewer implements IncidentSourceWithoutAgent {

	const NAME = 'plane:package_fix_ubuntu_newer';

	public function name(): string {
		return self::NAME;
	}

	public function evaluate(ManagedNode $node, ?int $now = null): ?array {
		// Only on the box fixes are issued from: any other can neither
		// retire nor rebuild one, and a record it kept from before is not its work.
		if (!ReleaseLogWatch::isSelf($node) || PackageFixAuto::role() !== 'issuer') {
			return null;
		}
		$auto = array();
		foreach ((array)(PackageFixAuto::state()['automatic'] ?? array()) as $source => $line) {
			$auto[(string)$source] = (string)($line['version'] ?? '');
		}
		return self::from_state(UpstreamFixWatch::state(), $now ?? time(), $auto);
	}

	/**
	 * The incident the watch's stored state calls for, or null. Pure.
	 *
	 * @param array $automatic source => version of each build the runner made:
	 *                         one of those to retire is the runner's to retire
	 *                         (PackageFixAuto step 2a), and asks nothing of anyone.
	 */
	public static function from_state(array $state, int $now, array $automatic = array()): ?array {
		if (!$state) {
			return null;
		}
		$c = UpstreamFixWatch::conclusions($state, $now);
		if (!$c['recipes']) {
			return null;
		}
		$count = function (int $n, string $one, string $many): string {
			return $n . ' ' . ($n === 1 ? $one : $many);
		};
		$lines = array();
		$retire = array();
		$rebuild = array();
		foreach ($c['recipes'] as $r) {
			$fixes = count($r['released']) + count($r['missing']) + count($r['tracker_behind'] ?? array());
			if ($r['action'] === 'retire' && ($automatic[$r['source']] ?? null) === (string)$r['version']) {
				continue;
			}
			if ($r['action'] === 'retire') {
				$retire[] = $r['source'];
				$line = $r['source'] . ': Ubuntu\'s own package (' . $r['newest'] . ') now has '
					. ($fixes === 1 ? 'the fix' : 'all ' . $fixes . ' fixes') . ' our build ' . $r['version'] . ' was made for. ';
				if ($r['handed_back'] > 0) {
					$line .= $count($r['handed_back'], 'server has', 'servers have') . ' checked Ubuntu\'s package and switched to it; '
						. ($r['holding'] === 0 ? 'none is still on ours. ' : $r['holding'] . ' still on ours. ');
				}
				if (!empty($r['tracker_behind'])) {
					$line .= 'Ubuntu\'s CVE tracker has not marked ' . $count(count($r['tracker_behind']), 'of them', 'of them')
						. ' fixed yet (' . implode(', ', $r['tracker_behind']) . '); the servers read the package itself, which is the stronger proof. ';
				}
				$lines[] = $line . 'No server is exposed. To do: retire our build, so it stops being offered. Set fixes/'
					. $r['source'] . '/RECIPE to state=none and publish.';
			} else {
				$rebuild[] = $r['source'];
				$lines[] = $r['source'] . ': Ubuntu shipped a newer package (' . $r['newest'] . '), but it does not have '
					. $count(count($r['missing']), 'fix', 'fixes') . ' ours has (' . implode(', ', $r['missing']) . '). '
					. 'Servers therefore stay on our build ' . $r['version'] . ', which keeps those fixes but misses whatever else Ubuntu fixed in its newer one. '
					. ($r['holding'] + $r['handed_back'] > 0
						? $count($r['holding'], 'server is', 'servers are') . ' staying on ours for this reason; ' . $r['handed_back'] . ' switched to Ubuntu\'s. ' : '')
					. 'To do: rebuild our fix on top of ' . $r['newest'] . ' (the recipe\'s ubuntu_source and dsc_sha256, revision 1) and publish.';
			}
		}
		if (!$lines) {
			return null;
		}
		$title = array();
		if ($retire) { $title[] = 'Ubuntu now ships our fixes for ' . implode(', ', $retire) . ': retire our build'; }
		if ($rebuild) { $title[] = 'Ubuntu\'s newer ' . implode(', ', $rebuild) . ' lacks fixes ours has: rebuild ours on it'; }
		return array(
			'title'    => implode('; ', $title),
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'detail'   => array(
				'What happened' => implode("\n", $lines),
				'Background'    => 'When a project fixes a serious hole before Ubuntu does, we build the fixed package ourselves and servers hold on it. '
					. 'A server goes back to Ubuntu\'s package by itself, once Ubuntu\'s changelog names every CVE our build fixed and Ubuntu\'s source carries each patch.',
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		return 'Every package fix of ours is built on Ubuntu\'s newest package, and none is left that Ubuntu has caught up with.';
	}
}
?>
