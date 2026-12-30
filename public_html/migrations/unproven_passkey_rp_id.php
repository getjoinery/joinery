<?php
/**
 * Forget the address of a passkey that was only assumed.
 *
 * backfill_passkey_rp_id() stamped every passkey from before pkc_rp_id existed
 * with the address the site had that day. That is a guess: on a site that had
 * changed address by then, or a copy of another site's database, the passkey
 * was made for the earlier one and can never answer. One used since then
 * proved the guess, because a browser answers only for the address a passkey
 * was made for; and it vouches for every passkey made or used after it was made
 * (Passkey::settle_addresses()). The rest go back to none recorded, which reads
 * as "may not work here" (Passkey::address_known()) until one answers.
 *
 * A passkey stamped with an address the site has left since is left alone: it
 * was not made for the present one either way.
 *
 * Idempotent: a second run comes to the same rows.
 */
function unproven_passkey_rp_id() {
	$rp_id = Passkey::current_rp_id();
	if ($rp_id === '') {
		echo "The site has no address to judge passkeys by; left as they are.\n";
		return;
	}
	$db = DbConnector::get_instance()->get_db_link();
	$stamped = $db->query("SELECT min(mig_create_time) FROM mig_migrations
		WHERE mig_file = 'backfill_passkey_rp_id.php' AND mig_success")->fetchColumn();
	if (!$stamped) {
		echo "Every passkey here recorded its own address.\n";
		return;
	}
	$stmt = $db->prepare('UPDATE pkc_passkey_credentials SET pkc_rp_id = NULL
		WHERE pkc_rp_id = ? AND pkc_create_time < ? AND (pkc_last_used_time IS NULL OR pkc_last_used_time < ?)');
	$stmt->execute(array($rp_id, $stamped, $stamped));
	$assumed = $stmt->rowCount();
	$settled = Passkey::settle_addresses();
	echo "Passkeys whose address was only assumed: $assumed; shown to be right: $settled.\n";
}
