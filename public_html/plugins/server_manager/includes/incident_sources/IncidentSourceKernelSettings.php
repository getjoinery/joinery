<?php
/**
 * IncidentSourceKernelSettings — plane:kernel_settings: the running kernel
 * does not hold a setting every machine pins, as the machine's last host
 * report says (hardening; install_tools/_kernel_settings.sh,
 * specs/multi_tenant_host_hardening.md D1).
 *
 * The host converger's minute tick writes back any setting the running kernel
 * does not hold (host housekeeping writes the files, on a change or daily), so
 * one that stays loose is one the kernel refuses, one something else on the
 * machine keeps setting (a later sysctl file or a hand change is undone within
 * the minute), or a machine whose converger is not running: a failing run shows
 * as a failed unit, a stopped or disabled timer nowhere else (reviewer2 R3).
 * Each loosens what an unprivileged process on the machine may reach of the
 * kernel or the network. Clears when a report says every setting is held.
 *
 * A boot starts the settings held on an interface (INTERFACE_SETTINGS) at the
 * kernel's own values, and the converger first runs two minutes later, so a
 * report from the first minutes after a boot is not judged: it is asked for as
 * soon as a restarted machine answers, often before that run.
 *
 * @version 1.2 - a report from the first BOOT_GRACE_SECONDS after a boot is not judged: demona's and
 *                heartloom's reports just after a restart each opened a warning (2026-12)
 * @version 1.1 - The minute tick holds the settings, not host housekeeping (B37).
 */
class IncidentSourceKernelSettings implements IncidentSource {

	const NAME = 'plane:kernel_settings';

	/** After a boot, the converger's first run has this long to put the settings back. */
	const BOOT_GRACE_SECONDS = IncidentSourceConnectionTable::BOOT_GRACE_SECONDS;

	public function name(): string {
		return self::NAME;
	}

	/** The node's last host report, sanitised, or null where it has none. */
	private static function report(ManagedNode $node): ?array {
		$report = $node->get('mgn_last_host_report');
		if (is_string($report)) {
			$report = json_decode($report, true);
		}
		return is_array($report) ? JobResultProcessor::sanitise_host_report($report) : null;
	}

	/** The report's hardening reading, or null where it has none. */
	public static function reading(ManagedNode $node): ?array {
		$h = self::report($node)['hardening'] ?? null;
		return is_array($h) ? $h : null;
	}

	/** Whether the report was taken in the first minutes after a boot. False where it does not say when that was. */
	public static function just_booted(ManagedNode $node): bool {
		$report = self::report($node);
		$booted = $report['last_boot']['booted_at'] ?? null;
		$taken = $report['generated_at'] ?? null;
		return is_int($booted) && is_int($taken) && $taken >= $booted && $taken - $booted < self::BOOT_GRACE_SECONDS;
	}

	public function evaluate(ManagedNode $node): ?array {
		$h = self::reading($node);
		if ($h === null || $h['state'] !== 'drift' || self::just_booted($node)) {
			return null;
		}
		$lines = array();
		foreach ($h['drift'] as $d) {
			$lines[] = $d['key'] . ' is ' . $d['live'] . ', not ' . $d['want'];
		}
		$n = count($lines);
		return array(
			'title'    => $n === 1 ? 'A kernel setting is looser than pinned' : ($n > 1 ? $n . ' kernel settings are looser than pinned' : 'Kernel settings are looser than pinned'),
			'severity' => IncidentRecord::SEVERITY_WARNING,
			'detail'   => array(
				'Settings' => $n ? implode('; ', $lines) : 'the report did not name them',
				'Why'      => 'The host converger puts them back every minute, so a setting that stays loose is one this kernel refuses, one something else on the machine keeps setting, or the converger is not running on the machine.',
				'Look'     => 'on the machine, as root: systemctl status joinery-host-converger.timer; journalctl -u joinery-host-converger; sysctl -w SETTING=VALUE (a refusal says why)',
			),
		);
	}

	public function cleared_text(ManagedNode $node): string {
		$h = self::reading($node);
		if ($h === null) {
			return 'The latest host report does not read the kernel\'s settings.';
		}
		if ($h['state'] === 'drift') {
			return 'The machine has just restarted, which resets these settings; the next host report says whether they are held.';
		}
		return 'The latest host report says the kernel holds every pinned setting.';
	}
}
?>
