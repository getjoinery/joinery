<?php
require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

/**
 * RefusedAddressCheck - read which addresses the site's email service will not
 * deliver to. The work is RefusedAddresses::check()'s.
 *
 * A key that may not read the list is not a failed task: sending works, and
 * the email settings page says which permission to add.
 *
 * @version 1.0
 */
class RefusedAddressCheck implements ScheduledTaskInterface {
	public function run(array $config) {
		$result = RefusedAddresses::check();
		return array('status' => $result['ok'] ? 'success' : 'skipped', 'message' => $result['message']);
	}
}
