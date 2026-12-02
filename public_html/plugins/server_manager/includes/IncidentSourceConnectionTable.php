<?php
/**
 * IncidentSourceConnectionTable — plane:connection_table: the machine's
 * connection table is nearly full, or the kernel dropped connections because
 * it was full, as the machine's last host report says (conntrack, host_report
 * 1.47; kernel_events_24h.conntrack_full, host_report 1.38).
 *
 * A full table drops every new connection, in and out: visitors, mail, SSH,
 * the machine's own downloads and the agent's next reconnect, while the CPU
 * and memory look normal (demona, 2026-11-29). The host converger grows the
 * table every minute when it is 90% full (_kernel_settings.sh
 * connection_table_hold), so a table that stays full past that is held at its
 * cap, and needs a person.
 *
 * Critical while the table is 95% full or more; a warning from 80%, when the
 * last day held drops, or when the machine does not hold what the converger
 * sets: an idle open connection kept longer than HELD_ESTABLISHED_SECONDS (the
 * kernel refused the write), or loose pickup off, which cuts every live
 * connection idle past that limit. COUNTS ONLY. Clears once a report shows
 * none of these.
 *
 * A boot resets the table to the kernel's defaults, and the converger holds it
 * again at its first tick: a report taken in the first BOOT_GRACE_SECONDS of a
 * boot (conntrack.up_seconds) is not read as a setting the kernel refused.
 *
 * @version 1.1 - a report from the first BOOT_GRACE_SECONDS after a boot is not judged for held settings:
 *                joinerydemo's report a minute after its automatic reboot opened a warning (2026-12-02)
 * @version 1.0
 */
class IncidentSourceConnectionTable implements IncidentSource {

	const NAME = 'plane:connection_table';

	/** From this full, a warning; from CRITICAL_PERCENT, critical. */
	const WARN_PERCENT = 80;
	const CRITICAL_PERCENT = 95;

	/** What _kernel_settings.sh CONNTRACK_ESTABLISHED_SECONDS holds. */
	const HELD_ESTABLISHED_SECONDS = 21600;

	/** After a boot, the converger's first tick (every minute) has this long to hold the table again. */
	const BOOT_GRACE_SECONDS = 600;

	public function name(): string {
		return self::NAME;
	}

	/** The table's fill and the last day's drops from the last host report, or null. */
	public static function reading(ManagedNode $node): ?array {
		$report = $node->get('mgn_last_host_report');
		if (is_string($report)) {
			$report = json_decode($report, true);
		}
		if (!is_array($report)) {
			return null;
		}
		$hr = JobResultProcessor::sanitise_host_report($report);
		$table = is_array($hr['conntrack'] ?? null) ? $hr['conntrack'] : null;
		$drops = is_array($hr['kernel_events_24h']) ? ($hr['kernel_events_24h']['conntrack_full'] ?? null) : null;
		if ($table === null && !is_int($drops)) {
			return null;
		}
		return array('table' => $table, 'drops' => is_int($drops) ? $drops : 0);
	}

	public function evaluate(ManagedNode $node): ?array {
		$r = self::reading($node);
		if ($r === null) {
			return null;
		}
		$percent = $r['table'] !== null ? $r['table']['percent'] : null;
		$not_held = self::not_held($r['table']);
		if (($percent === null || $percent < self::WARN_PERCENT) && $r['drops'] === 0 && !$not_held) {
			return null;
		}
		$detail = array();
		if ($r['table'] !== null) {
			$detail['Connection table'] = number_format($r['table']['count']) . ' of ' . number_format($r['table']['max'])
				. ' entries in use (' . $r['table']['percent'] . '%)';
		}
		if ($r['drops'] > 0) {
			$detail['In the last day'] = number_format($r['drops'])
				. ($r['drops'] === 1 ? ' "table full, dropping packet" line' : ' "table full, dropping packet" lines') . ' from the kernel';
		}
		if ($not_held) {
			$detail['Not held'] = implode('; ', $not_held);
		}
		$detail['Why it matters'] = 'A full table drops every new connection to and from the machine: visitors, mail, SSH, its own downloads and updates, and the agent\'s next reconnect.';
		$detail['Look'] = 'Ask the machine for Network health (net_health): the table\'s limits, and how many of its entries have no open connection behind them.';
		if ($percent !== null && $percent >= self::WARN_PERCENT) {
			$title = 'The connection table is ' . $percent . '% full';
		} elseif ($r['drops'] > 0) {
			$title = 'The kernel dropped connections: its connection table was full';
		} else {
			$title = 'The connection table\'s settings are not held';
		}
		return array(
			'title'    => $title,
			'severity' => $percent !== null && $percent >= self::CRITICAL_PERCENT
				? IncidentRecord::SEVERITY_CRITICAL : IncidentRecord::SEVERITY_WARNING,
			'detail'   => $detail,
		);
	}

	/** What the table's report shows the converger does not hold, in words; [] when all is held or not reported. */
	public static function not_held(?array $table): array {
		$out = array();
		if ($table === null || (isset($table['up_seconds']) && $table['up_seconds'] < self::BOOT_GRACE_SECONDS)) {
			return $out;
		}
		if (isset($table['tcp_established_seconds']) && $table['tcp_established_seconds'] > self::HELD_ESTABLISHED_SECONDS) {
			$out[] = 'an idle open connection is kept ' . round($table['tcp_established_seconds'] / 3600, 1)
				. ' hours, not ' . (self::HELD_ESTABLISHED_SECONDS / 3600) . ' (the kernel refused the setting)';
		}
		if (isset($table['tcp_loose']) && $table['tcp_loose'] === 0) {
			$out[] = 'loose pickup is off (net.netfilter.nf_conntrack_tcp_loose = 0), so a live connection idle '
				. (self::HELD_ESTABLISHED_SECONDS / 3600) . ' hours is cut';
		}
		return $out;
	}

	public function cleared_text(ManagedNode $node): string {
		$r = self::reading($node);
		if ($r === null) {
			return 'The latest host report could not read the connection table.';
		}
		return 'The latest host report finds the connection table below ' . self::WARN_PERCENT . '% full, its settings held, and no drop in the last day.';
	}
}
?>
