<?php
/**
 * IncidentSourceDockerSeries - plane:docker_series: Docker has a newer release
 * series out than the one a site container host runs, as the host's hourly
 * security check reports it (host_report's security_pending.docker_series).
 *
 * A Docker host's automatic updates take Docker's fixes every night, but only
 * within the release series installed (29.10.x): Docker keeps its containers
 * running across its own restart (live-restore) only between versions of one
 * series, and across two it may lose them. Host housekeeping pins the series
 * (preferences.d/joinery-docker-series.pref), so moving to a newer one is a
 * person's step, in a quiet hour, with the sites stopped around it. Docker
 * stops fixing an old series soon after a new one is out, so the step is owed.
 * containerd and runc are not pinned and take every update.
 *
 * Raised as a warning as soon as a report shows a newer series. Clears when a
 * report shows none: the host moved, and housekeeping pinned the new series.
 *
 * @version 1.0
 */
class IncidentSourceDockerSeries implements IncidentSource {

	const NAME = 'plane:docker_series';

	public function name(): string {
		return self::NAME;
	}

	/** The report's docker_series, or null where it shows none. */
	public static function reading(ManagedNode $node): ?array {
		$r = IncidentSourceSecurityFixPending::reading($node);
		return ($r !== null && is_array($r['docker_series'] ?? null)) ? $r['docker_series'] : null;
	}

	/** A Debian version's release series: 5:29.10.1-1~ubuntu -> 29.10. */
	public static function series(string $version): string {
		return preg_match('/^(?:\d+:)?(\d+\.\d+)\./', $version, $m) ? $m[1] : $version;
	}

	public function evaluate(ManagedNode $node): ?array {
		$d = self::reading($node);
		if ($d === null) {
			return null;
		}
		$v = $d['newest'];
		return array(
			'title'    => 'Docker ' . self::series($v) . ' is out; this host runs ' . self::series($d['installed']) . ', which automatic updates will not leave',
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'detail'   => array(
				'Installed' => $d['installed'],
				'Newest'    => $v . ($d['first_seen'] !== '' ? ' (first seen ' . $d['first_seen'] . ')' : ''),
				'Why'       => 'Automatic updates take Docker\'s fixes only within the installed series: Docker keeps the sites running while it restarts only between versions of one series. Docker soon stops fixing the old series, so the host should move.',
				'Move'      => 'In a quiet hour, on the machine as root (every site stops for a minute or two): ids=$(docker ps -q); docker stop $ids; apt-get install docker-ce=' . $v . ' docker-ce-cli=' . $v . ' docker-ce-rootless-extras=' . $v . '; docker start $ids. Host housekeeping then pins the new series.',
				'Look'      => 'on the machine, as root: apt-cache policy docker-ce; cat /etc/apt/preferences.d/joinery-docker-series.pref',
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		return 'The latest host report shows no newer Docker release series than the one installed.';
	}
}
?>
