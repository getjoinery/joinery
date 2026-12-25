<?php
/**
 * AiHostAction — what the actions a paired computer calls share: the
 * descriptor that admits only `ai_host` app credentials, and the computer the
 * calling credential belongs to.
 *
 * Which computer is asking is decided by the credential the request
 * authenticated with (ApiAuth::currentApiKey()), never by anything in the
 * request body: a job id names a job, and a job is answered only by the
 * computer that took it.
 *
 * A paired computer is sent what people here ask the AI, so choosing one is on
 * a level with changing where the AI's key and address point (keys:write). The
 * credential acts as the admin who paired the computer, and every action asks
 * that they may still do that. An admin who loses it loses their computers
 * with it.
 *
 * @version 1.0.1 - asks for the level that may change keys (keys:write)
 * @version 1.0.0
 */
class AiHostAction {

	/** The descriptor every computer-facing action declares. */
	public static function descriptor(string $description, array $input = array()): array {
		return array(
			'requires_session' => true,
			'requires_setting' => 'joinery_ai_paired_hosts_enabled',
			'app_purpose'      => AiHost::PURPOSE,
			'auth'             => array('min_user_permission' => 'keys:write'),
			'description'      => $description,
			'input'            => $input,
		);
	}

	/** The paired computer the calling credential belongs to, or null. */
	public static function callingHost(): ?AiHost {
		$key = ApiAuth::currentApiKey();
		if (!$key || !$key->key || $key->purpose() !== AiHost::PURPOSE) {
			return null;
		}
		return AiHost::forCredential((int)$key->key);
	}

	/** The answer for a credential with no computer behind it: the app offers to pair again. */
	public static function unpaired(): LogicResult {
		return LogicResult::error('This computer was removed from this site.', array('unpaired' => true));
	}

	/** Note that the computer is there, without a full report (a stream append counts). */
	public static function touch(AiHost $host): void {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE aih_ai_hosts SET aih_last_poll_time = now() WHERE aih_ai_host_id = ?
			   AND (aih_last_poll_time IS NULL OR aih_last_poll_time < now() - INTERVAL '5 seconds')");
		$q->execute(array((int)$host->key));
	}
}
?>
