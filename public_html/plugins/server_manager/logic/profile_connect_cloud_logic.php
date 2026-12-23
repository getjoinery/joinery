<?php
/**
 * Logic for the Connect page (/profile/server_manager/connect_cloud).
 *
 * Where a customer-cloud hosting buyer links their cloud provider account so
 * the pipeline can create their server. Requires only a signed-in session —
 * the page shows the signed-in user's own provisions and account link, nothing
 * else. Doubles as the re-connect page when a grant is revoked or refresh
 * fails (the provision parks at pending_connect and a fresh grant resumes it).
 *
 * action=connect starts the platform OAuth2 consent flow (purpose
 * customer_cloud): linodes:read_write, which creates and manages instances,
 * and ips:read_write with firewall:read_only, which a site copy's switch-over
 * by IP swap needs (move the addresses, and check the copy is behind the same
 * firewalls; specs/site_copy.md WP12). No account or billing access is
 * requested. A grant made before the swap existed lacks the two; re-connecting
 * here grants them.
 *
 * action=disconnect forgets the stored grant (CustomerCloudAccount::clear_grant),
 * except while work under way still needs it (CustomerCloudAccount::in_use_by).
 *
 * @version 1.7 - connect is a POST only, as disconnect is: a link starts no consent
 * @version 1.6 - action=disconnect
 * @version 1.5 - a buyer with a paid own-Linode site waiting to connect is asked linodes:read_write only, as from a setup
 * @version 1.4 - from an own-Linode site setup: asks linodes:read_write only and returns to that setup
 * @version 1.3 - asks for ips:read_write and firewall:read_only too, for a site copy's switch by IP swap
 * @version 1.2 - grant_expired/grant_expires: an expired Linode grant is reported as expired, not connected
 * @version 1.1
 */

require_once(__DIR__ . '/../../../includes/PathHelper.php');

function profile_connect_cloud_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_accounts_class.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
	require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Client.php'));
	require_once(PathHelper::getIncludePath('includes/oauth/OAuth2ProviderRegistry.php'));

	$self_url = '/profile/server_manager/connect_cloud';

	$session = SessionControl::get_instance();
	$user_id = $session->get_user_id();
	if (!$user_id) {
		return LogicResult::redirect('/login?return=' . urlencode($self_url));
	}
	$settings = Globalvars::get_instance();

	$provider_class = OAuth2ProviderRegistry::get('linode');
	$provider_configured = $provider_class !== null && $provider_class::isConfigured();

	// Actions are buttons (POST): a link is a GET any other site can make the browser follow.
	$action = LibraryFunctions::isFormSubmission() ? (string)($input['action'] ?? '') : '';

	if ($action === 'connect') {
		if (!$provider_configured) {
			return LogicResult::redirect($self_url . '?error=unconfigured');
		}
		// For an own-Linode build: the build needs to create one server, so
		// only that is asked for (specs/own_linode_we_install.md W3). That is
		// a buyer with a paid own-Linode site waiting for its connection, or
		// one connecting from a site setup, who comes back to the setup. A
		// site copy's IP swap is what the wider scopes are for.
		$draft = ManagedSiteDraft::load_for_user((int)($input['cvp_customer_cloud_provision_id'] ?? 0), (int)$user_id);
		$for_draft = $draft !== null && ManagedSiteDraft::plan_of($draft) === 'own_linode';
		$waiting = new MultiCustomerCloudProvision(array(
			'user_id'  => (int)$user_id,
			'plan'     => 'own_linode',
			'statuses' => array('pending_connect'),
			'deleted'  => false,
		));
		$for_build = $for_draft || count($waiting) > 0;
		$scopes = $for_build ? array('linodes:read_write') : array('linodes:read_write', 'ips:read_write', 'firewall:read_only');
		$payload = array('user_id' => intval($user_id), 'provider' => 'linode');
		if ($for_draft) {
			$payload['draft_id'] = (int)$draft->key;
		}
		try {
			$client = new OAuth2Client();
			$consent_url = $client->beginConsent(
				'linode',
				$scopes,
				'customer_cloud',
				$payload,
				$for_draft ? ManagedSiteDraft::CONFIGURE_URL . '?cvp_customer_cloud_provision_id=' . (int)$draft->key : $self_url
			);
			return LogicResult::redirect($consent_url);
		} catch (Throwable $e) {
			error_log('Connect cloud: beginConsent failed for user ' . intval($user_id)
				. ' (' . get_class($e) . ': ' . $e->getMessage() . ') at '
				. $e->getFile() . ':' . $e->getLine());
			return LogicResult::redirect($self_url . '?error=start_failed');
		}
	}

	$account = CustomerCloudAccount::get_for_user($user_id, 'linode');

	if ($action === 'disconnect') {
		if ($account !== null) {
			$in_use = $account->in_use_by();
			if ($in_use !== null) {
				return LogicResult::redirect($self_url . '?error=' . $in_use);
			}
			$account->clear_grant();
		}
		return LogicResult::redirect($self_url . '?disconnected=1');
	}

	$provisions = new MultiCustomerCloudProvision(
		array('user_id' => $user_id, 'deleted' => false),
		array('cvp_customer_cloud_provision_id' => 'DESC')
	);
	$provisions->load();

	// Any provision mid-pipeline? Drives the connected message and the
	// page's auto-refresh.
	$in_progress = false;
	foreach ($provisions as $provision) {
		if (in_array($provision->get('cvp_status'), array('ready', 'booting', 'installing'), true)) {
			$in_progress = true;
			break;
		}
	}

	$message = '';
	if (!empty($input['connected'])) {
		$message = $in_progress
			? 'Account connected. Your site is built in ' . SmHosting::BUILD_TIME . ', and you will get an email when your site is ready.'
			: 'Your Linode account is connected.';
	} elseif (!empty($input['disconnected'])) {
		$message = 'Your Linode account is disconnected: we have deleted our access to it, and your servers keep running. '
			. 'Linode may still list Joinery under your authorized apps until you remove it there.';
	} elseif (($input['error'] ?? '') === 'building') {
		$message = 'Your site is still being built with this connection. You can disconnect once it is ready.';
	} elseif (($input['error'] ?? '') === 'moving') {
		$message = 'Your site is being moved to another server with this connection. You can disconnect once the move is finished.';
	} elseif (($input['oauth'] ?? '') === 'cancelled') {
		$message = 'The connection was cancelled. Your site cannot be set up until you connect your account.';
	} elseif (($input['error'] ?? '') === 'unconfigured') {
		$message = 'Connections are not available right now. Please contact support.';
	} elseif (($input['error'] ?? '') === 'start_failed') {
		$message = 'Could not start the connection. Please try again or contact support.';
	}

	return LogicResult::render(array(
		'session'             => $session,
		'settings'            => $settings,
		'account'             => $account,
		'account_connected'   => $account !== null && $account->get('cca_status') === 'active',
		// A Linode grant lives two hours and holds no refresh token: an active
		// row past it can create nothing, so the page must not say "connected".
		'grant_expired'       => $account !== null && CustomerCloudAccount::grant_expired($account),
		'grant_expires'       => $account !== null ? trim((string)$account->get('cca_token_expires')) : '',
		'provisions'          => $provisions,
		'provider_configured' => $provider_configured,
		'referral_url'        => trim((string)$settings->get_setting('server_manager_linode_referral_url')),
		'message'             => $message,
		'in_progress'         => $in_progress,
	));
}
?>
