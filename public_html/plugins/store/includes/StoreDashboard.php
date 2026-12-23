<?php
/**
 * Store profile-dashboard providers.
 *
 * Contributes the "recent orders" and "subscriptions" sections to the member
 * profile page and the native-app dashboard summary. Declared in
 * plugin.json (contracts.profile_dashboard_section); with the store inactive neither section is contributed
 * (the settings that gate them are store-seeded too).
 *
 * The item `data` payloads reproduce the exact keys the native dashboard has
 * always emitted — recent_orders[{order_id,total,date}],
 * subscriptions[{order_item_id,product_name,price,status}],
 * active_subscription_count — so the app contract is unchanged.
 *
 * @version 2.1 - a running subscription's state is said in the buyer's words, never the payment provider's code
 * @version 2.0 - the providers are static methods of StoreDashboard, named in plugin.json; a subscription whose
 *   product row is gone shows as 'Subscription' and no longer stops the dashboard
 */
class StoreDashboard {

	/** Recent orders (gate: products_active). */
	public static function recentOrders($user) {
		$settings = Globalvars::get_instance();
		if (!$settings->get_setting('products_active')) {
			return null;
		}
		require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
		require_once(PathHelper::getIncludePath('includes/CurrencyHelper.php'));

		$symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));
		$orders = new MultiOrder(array('user_id' => $user->key), array('ord_order_id' => 'DESC'), 3);
		$orders->load();

		$items = array();
		foreach ($orders as $order) {
			$data = array(
				'order_id' => (int)$order->key,
				'total'    => $order->get('ord_total_cost'),
				'date'     => $order->get('ord_timestamp'),
			);
			$items[] = new ProfileDashboardItem(
				$data,
				'Order #' . (int)$order->key,
				LibraryFunctions::convert_time($order->get('ord_timestamp'), 'UTC',
					SessionControl::get_instance()->get_timezone(), 'M j, Y'),
				$symbol . number_format((float)$order->get('ord_total_cost'), 2, '.', ','),
				null,
				StoreAddress::get('account', 'orders')
			);
		}

		return new ProfileDashboardSection('recent_orders', 'Recent Orders', StoreAddress::get('account', 'orders'), null, $items);
	}

	/** Active + recent subscriptions (gate: products_active && subscriptions_active). */
	public static function subscriptions($user) {
		$settings = Globalvars::get_instance();
		if (!$settings->get_setting('products_active') || !$settings->get_setting('subscriptions_active')) {
			return null;
		}
		require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
		require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
		require_once(PathHelper::getIncludePath('includes/CurrencyHelper.php'));

		$symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));

		$subscriptions = new MultiOrderItem(
			array('user_id' => $user->key, 'is_subscription' => true),
			array('order_item_id' => 'DESC'), 5
		);
		$subscriptions->load();

		$items = array();
		foreach ($subscriptions as $sub) {
			$product = new Product($sub->get('odi_pro_product_id'), TRUE);
			// A cancel at the period end leaves it running until then: cancelled
			// time is when it ENDS, so one still to come reads as ending, not ended.
			$ends = $sub->subscription_is_cancelled() ? (string)$sub->get('odi_subscription_cancelled_time') : '';
			$ending = $ends !== '' && strtotime($ends . ' UTC') > time();
			$status = $ends === ''
				? ($sub->get('odi_subscription_status') ?: 'active')
				: ($ending ? 'ending' : 'cancelled');
			// The product row may be gone (an old order item outlives it): no name then.
			$product_name = (string)$product->get('pro_name');
			$data = array(
				'order_item_id' => (int)$sub->key,
				'product_name'  => $product_name,
				'price'         => $sub->get('odi_price'),
				'status'        => $status,
			);
			$items[] = new ProfileDashboardItem(
				$data,
				$product_name !== '' ? $product_name : 'Subscription',
				$status === 'ending' ? 'Active until ' . $sub->get_local('odi_subscription_cancelled_time')
					: ($ends !== '' ? 'Cancelled' : $sub->subscription_state_words()),
				$symbol . number_format((float)$sub->get('odi_price'), 2, '.', ','),
				$status === 'cancelled' ? 'Cancelled' : ($status === 'ending' ? 'Cancelled' : null),
				StoreAddress::get('account', 'subscriptions')
			);
		}

		// Running subscriptions, including one cancelled to end at a period end still to come.
		$active_subs = new MultiOrderItem(array('user_id' => $user->key, 'is_current_subscription' => true));
		$stat = new ProfileDashboardStat('active_subscription_count', 'Active subscriptions',
			$active_subs->count_all(), StoreAddress::get('account', 'subscriptions'));

		return new ProfileDashboardSection('subscriptions', 'Subscriptions', StoreAddress::get('account', 'subscriptions'), $stat, $items);
	}
}
