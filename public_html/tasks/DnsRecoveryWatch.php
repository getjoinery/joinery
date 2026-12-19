<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

/**
 * DnsRecoveryWatch - keep asking for the DNS record of every account recovery
 * that is waiting (docs/account_security.md, DNS account recovery). A record
 * taken down or changed stops its wait, as does a day with no check that saw
 * it, the setting turned off, and a wait nobody finished. The work is
 * DnsRecovery::watch()'s.
 *
 * @version 1.0
 */
class DnsRecoveryWatch implements ScheduledTaskInterface {
	public function run(array $config) {
		// Run with the setting off too: waits left from before it was switched
		// off are stopped then.
		$seen = DnsRecovery::watch();
		return array('status' => 'success', 'message' => $seen['checked'] . ' waiting; record seen for '
			. $seen['confirmed'] . ', stopped ' . $seen['cancelled'] . '.');
	}
}
