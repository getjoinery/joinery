<?php
/**
 * RelayCloudConsumer - receives the OAuth2 grant for a relay cloud act
 * (specs/mailbox_relay_cloud_provisioning.md).
 *
 * The one-click branch of the just-in-time credential step: when a Linode
 * OAuth client is configured, the Server tab's grant step offers "Approve at
 * Linode" (grant=oauth -> admin_mailbox_relay_take_grant() ->
 * OAuth2Client::beginConsent(..., 'relay_cloud', ['run_id' => N], ...)) instead
 * of the token-paste floor.
 * The shared /oauth_callback exchanges the code and dispatches here.
 *
 * Grant-per-act custody: no account link is created and no refresh token is
 * kept — the access token is SecretBox-sealed onto the run row, used for this
 * one act, and erased at the run's terminal state. A later act (retry,
 * destroy) starts a fresh consent.
 *
 * Discovered by interface from this plugin's includes/oauth_consumers/.
 *
 * @version 2.0 - the run is a ServerRollout (specs/server_rollouts.md WP2); only a Linode run takes this grant
 * @version 1.2 - returns to the Relay section on the Server tab
 * @version 1.1
 */

require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Consumer.php'));

class RelayCloudConsumer implements OAuth2Consumer {

	const RETURN_URL = '/plugins/mailbox/admin/admin_mailbox_server#relay-section';

	public static function getPurpose(): string {
		return 'relay_cloud';
	}

	public function onTokenGranted(OAuth2Token $token, array $payload): string {
		$run_id = intval($payload['run_id'] ?? 0);
		if ($run_id <= 0) {
			return self::RETURN_URL;
		}
		try {
			$run = new ServerRollout($run_id, TRUE);
		} catch (\Throwable $e) {
			return self::RETURN_URL;
		}
		if (!$run->key || !in_array((string)$run->get('sro_payload'), array('relay', 'relay_shard'), true)
				|| (string)$run->get('sro_provider') !== 'linode' || (string)$run->get('sro_status') !== 'awaiting_grant') {
			return self::RETURN_URL; // stale or foreign callback — never rewind a live run
		}
		$run->sealToken($token->getAccessToken());
		$run->set('sro_error', null);
		$run->save();
		$run->moveStatus('awaiting_grant', 'ready');
		return self::RETURN_URL;
	}
}
?>
