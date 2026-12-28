<?php
/**
 * Logic for the account's connected sites page (/profile/server_manager/services).
 *
 * (specs/services_phase2_platform.md §4, E6). Every site that holds a key
 * for this account: its host, when it was connected, and each service it
 * holds with the paid-through date, the figure and the state — the page the
 * site's status answer points at as manage_url. It is also where the services
 * are bought, per site (specs/services_phase3_selling_nudge.md §1): a site
 * never paid for, or past its date, shows each product on sale as Buy; one
 * whose date is inside the notice window shows them as Keep going; one paying
 * by a subscription that renews shows nothing to buy.
 *
 * Disconnect is a POST: the subscription paying for the site's services is
 * cancelled to the end of its paid period, the site's key is deactivated and
 * every service it holds is released (mail's subaccount closed; backup storage
 * kept 90 days and then pruned). It is how the account holder cuts off a site they no
 * longer run, or one they were tricked into approving.
 *
 * @version 1.3 - what a purchase includes reads emails/month
 * @version 1.2 - Disconnect cancels the site's subscription and says so; its writes are allowed to the member whose site it is
 * @version 1.1 - each site's card state and the products on sale (JoineryServicesFulfillment)
 * @version 1.0
 */

function profile_services_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	$self_url = '/profile/server_manager/services';
	$self_regex = '~/profile/server_manager/services~';
	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();
	if (!$user_id) {
		return LogicResult::redirect('/login?return=' . urlencode($self_url));
	}

	$is_post = (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST');
	$action = $is_post ? (string)($input['action'] ?? '') : '';

	if ($action === 'disconnect') {
		$host = JoineryServices::cleanHost((string)($input['host'] ?? ''));
		try {
			// disconnect() acts on this member's own rows only; a backup
			// storage space has no owner column for the model check to read.
			$done = SystemBase::rule_checked_write(function () use ($user_id, $host) {
				return ServicesConnect::disconnect($user_id, $host);
			});
			$session->save_message(new DisplayMessage(htmlspecialchars($host) . ' is disconnected: its key no longer works and '
				. $done['released'] . ' service(s) were released. Stored backups are kept ' . ServiceTenant::RETENTION_DAYS
				. ' days and then pruned.' . htmlspecialchars(rtrim(' ' . $done['bundle_words'])), 'Disconnected', $self_regex,
				DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		} catch (\Throwable $e) {
			$session->save_message(new DisplayMessage('Could not disconnect ' . htmlspecialchars($host) . ': '
				. htmlspecialchars($e->getMessage()), 'Error', $self_regex,
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		}
		return LogicResult::redirect($self_url);
	}

	$sites = ServicesConnect::sitesFor($user_id);
	$offers = class_exists('JoineryServicesFulfillment') ? JoineryServicesFulfillment::offers() : array();
	$now = gmdate('Y-m-d H:i:s');
	foreach ($sites as $i => $site) {
		$sites[$i]['card'] = $offers
			? JoineryServicesFulfillment::card_state($site, $now, JoineryServices::noticeDays()) : '';
		// What Disconnect does to the subscription, for its question.
		$sites[$i]['bundle_words'] = $site['active'] ? ServicesConnect::bundleWords($user_id, (string)$site['host']) : '';
	}

	return LogicResult::render(array(
		'session'  => $session,
		'sites'    => $sites,
		'offers'   => $offers,
		// What a purchase includes, from the plane's own allowances.
		'includes' => JoineryServices::formatFigure(ServiceTenant::SERVICE_MAIL, JoineryServices::allowance(ServiceTenant::SERVICE_MAIL))
			. ' emails/month and '
			. JoineryServices::formatFigure(ServiceTenant::SERVICE_SHELF, JoineryServices::allowance(ServiceTenant::SERVICE_SHELF))
			. ' of backup storage',
		'self_url' => $self_url,
	));
}
