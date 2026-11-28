<?php
/**
 * Record the domain every passkey enrolled before pkc_rp_id existed was made
 * for. A passkey belongs to the relying party it was created under, which here
 * is always the site's own host (PasskeyService), so a row with none was made
 * for the domain the site has now: this stamps that. Without it a NULL row
 * counts as made here forever, and a later domain move would leave it counted
 * as a working sign-in factor and vault unlocker though it can never work.
 *
 * A site that already moved domain before this ran has passkeys from the old
 * domain among them; nothing records that, so they are stamped with the
 * current domain like the rest and keep counting until removed.
 *
 * Idempotent: only rows with no domain are touched.
 */
function backfill_passkey_rp_id() {
	require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
	$rp_id = Passkey::current_rp_id();
	if ($rp_id === '') {
		echo "The site has no address to stamp passkeys with; left as they are.\n";
		return;
	}
	$db = DbConnector::get_instance()->get_db_link();
	$stmt = $db->prepare('UPDATE pkc_passkey_credentials SET pkc_rp_id = ? WHERE pkc_rp_id IS NULL');
	$stmt->execute(array($rp_id));
	echo 'Passkeys recorded as made for ' . $rp_id . ': ' . $stmt->rowCount() . "\n";
}
