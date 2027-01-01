<?php
/**
 * A computer linked before keys had a reach holds a key that reaches all its
 * person reaches. It needs Drive alone, so it is given that (ApiKey::REACH_DRIVE).
 *
 * Which keys those are: linking a computer makes its key and its device row in
 * one request, within a few thousandths of a second. A phone app signs in
 * first and gets its row later, once a person has approved it, so its key is
 * older than the row by far more than the five seconds allowed here. The
 * platform is no guide: whoever asks for a link names it.
 *
 * Nobody has to link again. Idempotent.
 */
function linked_computer_keys_reach_drive() {
	$db = DbConnector::get_instance()->get_db_link();
	$done = $db->query("UPDATE apk_api_keys SET apk_reach = 'drive'
		FROM sde_sync_devices
		WHERE sde_apk_api_key_id = apk_api_key_id AND apk_type = 'session' AND apk_reach IS NULL
			AND sde_create_time >= apk_create_time AND sde_create_time < apk_create_time + interval '5 seconds'");
	echo 'Linked computers whose key now opens Drive alone: ' . $done->rowCount() . "\n";
	$left = $db->query("SELECT sde_platform, count(*) FROM sde_sync_devices JOIN apk_api_keys ON apk_api_key_id = sde_apk_api_key_id
		WHERE apk_type = 'session' AND apk_reach IS NULL AND apk_delete_time IS NULL GROUP BY sde_platform ORDER BY sde_platform")->fetchAll(PDO::FETCH_KEY_PAIR);
	echo 'Devices whose key was left as it was: ' . ($left ? urldecode(http_build_query($left, '', ', ')) : 'none') . "\n";
}
