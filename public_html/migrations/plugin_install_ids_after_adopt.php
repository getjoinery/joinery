<?php
/**
 * A plugin the address-moves step switched on (joinery_blog) took a row the
 * sync had registered, which carries an install time and no install id, and
 * never ran install(): it has no install id and no ledger. The backfill gives
 * every installed plugin without one its id and ledger. Idempotent.
 */
function plugin_install_ids_after_adopt() {
	foreach (PluginInstallIdentity::backfill() as $line) {
		echo '  ' . $line . "\n";
	}
	return true;
}
