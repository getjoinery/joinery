<?php
/**
 * No management node keeps a root password, and no site offers its owner the
 * choice. The four settings that carried it are no longer declared, so their
 * stored rows are deleted; so is the sealed secrets registry's row for the
 * provisioning root password, which nothing declares and which would
 * otherwise stay listed on the sealed secrets page. Idempotent.
 */
function emergency_root_access_removed() {
	$db = DbConnector::get_instance()->get_db_link();
	$names = array('beta_root_access', 'beta_root_access_offered',
		'server_manager_beta_root_access', 'server_manager_beta_root_access_holder');
	$q = $db->prepare('DELETE FROM stg_settings WHERE stg_name IN (?, ?, ?, ?)');
	$q->execute($names);
	echo '  ' . $q->rowCount() . " setting row(s) deleted\n";

	if (!$db->query("SELECT to_regclass('ssr_sealed_secret_registry')")->fetchColumn()) {
		return true;   // no registry yet: nothing was ever listed
	}
	$row = SealedSecretRegistry::GetByColumn('ssr_locator', 'cvp_customer_cloud_provisions.cvp_root_pass_sealed');
	if ($row && $row->key) {
		$row->permanent_delete();
		echo "  the provisioning root password left the sealed secrets registry\n";
	}
	return true;
}
