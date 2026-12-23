<?php
/**
 * SiteRemoval: a buyer takes a site off their own Your Sites page.
 *
 * Two cases, both on the buyer's own server (a site we host ends by
 * cancelling its subscription, which runs it to the end of the paid period):
 *
 *   stop    a built site on the buyer's own server. We stop managing it: its
 *           agent is forgotten, updates, alerts, backups and uptime checks
 *           stop (InstanceTransferFinish::let_go_node), the email and backups
 *           bundle is cancelled to the end of its paid period, and the site
 *           leaves the page. The server is the buyer's and is not touched.
 *   remove  an order that never built (waiting for a connection, or failed)
 *           and paid for nothing: it leaves the page.
 *
 * An order that never built but was paid for (a licence, a domain, the
 * bundle) is not offered here: money has to go back first, which is a
 * person's step.
 *
 * @version 1.4 - a bundle whose subscription PayPal suspended is cancelled too: PayPal could take it up again
 * @version 1.3 - a bundle whose subscription also pays for something the buyer keeps is not cancelled, and the question
 *                and the message say so (bundle_shares(), bundle_words()); shared with Disconnect on Connected sites
 * @version 1.2 - cancel_bundle() and bundle_cancellable(), shared with a server its owner added (JoinedServers::let_go)
 * @version 1.1 - a bundle bought later for the site's address is cancelled with it (bundle_order_item_id)
 * @version 1.0 - walkthrough Q36
 */
class SiteRemoval {

	const KIND_STOP = 'stop';
	const KIND_REMOVE = 'remove';

	/** What this buyer may do with this site here: KIND_STOP, KIND_REMOVE, or '' for neither. */
	public static function offered(CustomerCloudProvision $provision): string {
		if ($provision->get('cvp_delete_time') || $provision->is_pre_payment() || $provision->is_operator_hosted()) {
			return '';
		}
		$status = (string)$provision->get('cvp_status');
		if (InstanceTransfers::node_of($provision) !== null && $status === 'done') {
			return self::KIND_STOP;
		}
		if (in_array($status, array('pending_connect', 'failed'), true)
				&& trim((string)$provision->get('cvp_instance_id')) === '' && self::paid($provision) <= 0) {
			return self::KIND_REMOVE;
		}
		return '';
	}

	/** What the lines bought for this site cost, less what was refunded. */
	public static function paid(CustomerCloudProvision $provision): float {
		$paid = 0.0;
		foreach (CustomerCloudFulfillment::site_lines($provision) as $line) {
			$paid += max(0.0, (float)$line->get('odi_price') - (float)$line->get('odi_refund_amount'));
		}
		return round($paid, 2);
	}

	/**
	 * Cancel an email and backups bundle to the end of its paid period.
	 * False when there is none, it is already cancelled or ending, or its
	 * subscription also pays for something the buyer keeps. Throws when the
	 * payment provider refuses.
	 *
	 * @param int[]|null $leaving the service rows that end with it (bundle_shares())
	 * @param ?callable $cancel cancels an OrderItem's subscription at its provider, for tests
	 */
	public static function cancel_bundle(int $order_item_id, ?array $leaving = null, ?callable $cancel = null): bool {
		if (!self::bundle_cancellable($order_item_id, $leaving)) {
			return false;
		}
		$line = new OrderItem($order_item_id, TRUE);
		if ($cancel !== null) {
			$cancel($line);
		} else {
			$line->cancel_subscription_by_system('period_end');
		}
		return true;
	}

	/** Is this bundle line a subscription still running, with no end set, that pays for nothing else the buyer keeps. */
	public static function bundle_cancellable(int $order_item_id, ?array $leaving = null): bool {
		return self::bundle_running($order_item_id) !== null && !self::bundle_shares($order_item_id, $leaving);
	}

	/** The bundle's line while its subscription runs with no end set, or PayPal has only suspended it; else null. */
	private static function bundle_running(int $order_item_id): ?OrderItem {
		if ($order_item_id <= 0 || !class_exists('OrderItem')) {
			return null;
		}
		$line = new OrderItem($order_item_id, TRUE);
		return $line->key && $line->get('odi_is_subscription')
			&& (!$line->get('odi_subscription_cancelled_time') || $line->is_suspended())
			&& !$line->get('odi_subscription_cancel_at_period_end') ? $line : null;
	}

	/**
	 * What else the bundle's subscription pays for that the buyer keeps, in
	 * their words. One checkout can put several lines on one subscription, and
	 * a cancel ends all of it at the payment provider: another site's
	 * hosting or bundle must not end with this one.
	 *
	 * @param int[]|null $leaving the ids of the service rows that end with this bundle; null means every row it pays for
	 * @return string[] empty when it pays for this bundle alone
	 */
	public static function bundle_shares(int $order_item_id, ?array $leaving = null): array {
		$line = self::bundle_running($order_item_id);
		if ($line === null) {
			return array();
		}
		$shares = array();
		foreach ($leaving === null ? array() : self::rows_in_use($order_item_id) as $row) {
			if (!in_array((int)$row->key, $leaving, true)) {
				$shares[] = 'email and backups for ' . JoineryServiceRequirement::site_label($row);
			}
		}
		$stripe_id = trim((string)$line->get('odi_stripe_subscription_id'));
		$paypal_id = trim((string)$line->get('odi_paypal_subscription_id'));
		$others = array();
		if ($stripe_id !== '') {
			$others = StripeHelper::subscription_current_lines($stripe_id);
		} elseif ($paypal_id !== '') {
			$others = new MultiOrderItem(array('odi_paypal_subscription_id' => $paypal_id));
		}
		foreach ($others as $other) {
			if ((int)$other->key === (int)$line->key || !$other->get('odi_is_subscription') || $other->subscription_has_ended()) {
				continue;
			}
			$in_use = self::rows_in_use((int)$other->key);
			if (!$in_use && count(new MultiServiceTenant(array('svt_odi_order_item_id' => (int)$other->key, 'deleted' => false))) > 0) {
				continue;   // a bundle whose site was disconnected already
			}
			$product = new Product((int)$other->get('odi_pro_product_id'), TRUE);
			$name = $product->key ? trim((string)$product->get('pro_name')) : '';
			$shares[] = $in_use ? 'email and backups for ' . JoineryServiceRequirement::site_label($in_use[0])
				: ($name !== '' ? $name : 'something else you bought');
		}
		return array_values(array_unique($shares));
	}

	/** The service rows a line pays for that have not been released. @return ServiceTenant[] */
	private static function rows_in_use(int $order_item_id): array {
		$rows = array();
		foreach (new MultiServiceTenant(array('svt_odi_order_item_id' => $order_item_id, 'deleted' => false)) as $row) {
			if ((string)$row->get('svt_state') !== ServiceTenant::STATE_RELEASED) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * What happens to the bundle's subscription, as a sentence for the question
	 * before the act and the message after it; '' when there is none running.
	 * Asked before the cancel: after it there is none.
	 */
	public static function bundle_words(int $order_item_id, ?array $leaving = null): string {
		if (self::bundle_running($order_item_id) === null) {
			return '';
		}
		$shares = self::bundle_shares($order_item_id, $leaving);
		if (!$shares) {
			return 'Its email and backups subscription is cancelled and runs to the end of the period you have paid for.';
		}
		return 'Its email and backups are on one subscription with ' . implode(' and ', $shares)
			. ', so that subscription is not cancelled and you go on being charged for all of it. Write to us to have only this part of it ended.';
	}

	/** The question the button asks, in the buyer's words. */
	public static function question(CustomerCloudProvision $provision): string {
		$domain = (string)$provision->get('cvp_domain');
		if (self::offered($provision) === self::KIND_STOP) {
			return 'Stop our management of ' . $domain . ' and remove it from this page? Your server keeps running and nothing on it '
				. 'is changed. We stop its updates, alerts and backups; backups already stored with us are deleted after '
				. ServiceTenant::RETENTION_DAYS . ' days.'
				. rtrim(' ' . self::bundle_words($provision->bundle_order_item_id()))
				. ' To have it managed again later, add it from this page.';
		}
		return 'Remove ' . $domain . ' from this page? Nothing was built and nothing was charged for it.';
	}

	/**
	 * Do it. Throws RuntimeException when the site is not one this can remove.
	 *
	 * @return array{kind: string, bundle_cancelled: bool, bundle_words: string}
	 */
	public static function remove(CustomerCloudProvision $provision): array {
		$kind = self::offered($provision);
		if ($kind === '') {
			throw new RuntimeException('This site cannot be removed from here.');
		}
		$bundle_cancelled = false;
		$bundle_words = '';
		if ($kind === self::KIND_STOP) {
			// The bundle first: a cancel its payment provider refuses throws,
			// and nothing has been stopped yet.
			$bundle_words = self::bundle_words($provision->bundle_order_item_id());
			$bundle_cancelled = self::cancel_bundle($provision->bundle_order_item_id());
			$node = InstanceTransfers::node_of($provision);
			if ($node !== null && ($node->get('mgn_enabled') || $node->get('mgn_agent_public_key'))) {
				InstanceTransferFinish::let_go_node($node);
			}
		}
		$provision->set('cvp_error', $kind === self::KIND_STOP
			? 'Removed by its buyer: management stopped on ' . gmdate('Y-m-d') . '.'
			: 'Removed by its buyer before anything was built.');
		$provision->save();
		$provision->soft_delete();
		return array('kind' => $kind, 'bundle_cancelled' => $bundle_cancelled, 'bundle_words' => $bundle_words);
	}
}
