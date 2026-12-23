<?php
/**
 * What the store records about a user (plugin.json, contract user_facts;
 * includes/UserFacts.php). Answers staff only.
 *
 * @version 1.1 - an order's total is in the site's currency
 * @version 1.0
 */
class StoreUserFacts {

	/** The user's ten most recent orders, or null when there are none. */
	public static function recentOrders(int $user_id, string $audience, array $context): ?array {
		$status_label = array(
			Order::STATUS_UNPAID => 'Unpaid',
			Order::STATUS_PAID   => 'Paid',
			Order::STATUS_ERROR  => 'Error',
		);
		$rows = array();
		foreach (new MultiOrder(array('user_id' => $user_id), array('ord_timestamp' => 'DESC'), 10) as $order) {
			$rows[] = array(
				'text'   => '#' . intval($order->key) . ' · ' . ($status_label[intval($order->get('ord_status'))] ?? 'Unknown'),
				'detail' => CurrencyHelper::money_text($order->get('ord_total_cost'), Globalvars::get_instance()->get_setting('site_currency')),
			);
		}
		return $rows ? array('title' => 'Recent orders', 'rows' => $rows) : null;
	}
}
