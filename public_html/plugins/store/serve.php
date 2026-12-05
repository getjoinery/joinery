<?php
/**
 * Store plugin request bootstrap.
 *
 * Core loads this on every request for the active store plugin (inside an
 * output buffer that is discarded — only the static registrations persist).
 * It is where the store wires itself into the platform's extension points and
 * runs its per-request marketing-coupon capture, and it routes the store's
 * pages at their areas' internal addresses (plugin.json "areas"); visitors
 * reach them at the words the site gave the areas (/products, /cart,
 * /profile/billing). /pricing and /profile/change-tier are still core
 * entries (specs/plugin_page_addresses.md §11 step 4).
 *
 * @version 1.2.0 - the store's pages route here, at its areas; it offers the 404 page its products and pricing pages
 * @version 1.1.0 - the SEO entity registers from includes/bootstrap.php
 * @version 1.0.0
 */

// ---- Tier gated-content summary: Products (moved out of core defaults) ----
require_once(PathHelper::getIncludePath('includes/TierGatedContentRegistry.php'));
TierGatedContentRegistry::register('Products', 'pro_products', 'pro_tier_min_level', 'pro_delete_time');

// ---- Entity photos: product (moved out of core EntityPhotoRegistry defaults) ----
require_once(PathHelper::getIncludePath('includes/EntityPhotoRegistry.php'));
EntityPhotoRegistry::register('product', 'Product', 'plugins/store/data/products_class.php');

// ---- Header menu: the cart link + item-count badge ----
require_once(PathHelper::getIncludePath('includes/PublicPageBase.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/ShoppingCart.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/header_menu_cart_provider.php'));
PublicPageBase::register_header_menu_provider('cart', 'store_header_menu_cart_provider');

// ---- Profile dashboard sections: recent orders + active subscriptions ----
// The native-app dashboard summary (profile_dashboard_logic) iterates this
// registry; with the store inactive nothing is contributed.
require_once(PathHelper::getIncludePath('includes/ProfileDashboardRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/profile_dashboard_provider.php'));
ProfileDashboardRegistry::register('recent_orders', 'store_dashboard_recent_orders');
ProfileDashboardRegistry::register('subscriptions', 'store_dashboard_subscriptions');

// ---- Admin-user detail panels: Orders + Subscriptions ----
// The admin user-detail page (adm/admin_user.php) iterates AdminUserPanelRegistry;
// with the store inactive these panels are simply absent.
require_once(PathHelper::getIncludePath('includes/AdminUserPanelRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/admin_user_panels/OrdersPanel.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/admin_user_panels/SubscriptionsPanel.php'));
AdminUserPanelRegistry::register(new OrdersPanel());
AdminUserPanelRegistry::register(new SubscriptionsPanel());

// ---- Suggested pages: what the 404 page offers instead ----
// /pricing is the store's page until it becomes core's
// (specs/plugin_page_addresses.md §6).
SiteLinkRegistry::offer('suggested_page', 'store_products', function () {
	if (!Globalvars::get_instance()->get_setting('products_list_items_active')) {
		return null;
	}
	return array('label' => 'Products', 'url' => PluginHelper::url('store', 'products', 'products'));
});
SiteLinkRegistry::offer('suggested_page', 'store_pricing', function () {
	if (!Globalvars::get_instance()->get_setting('subscriptions_active')) {
		return null;
	}
	return array('label' => 'Pricing', 'url' => '/pricing');
});

// ---- Marketing-coupon capture (?coupon=CODE) ----
// Owned by the store now — moved out of SessionControl / RouteHelper.
if (isset($_GET['coupon'])) {
	ShoppingCart::capture_marketing_coupon(SessionControl::get_instance());
}

// ---- Pages: the products, cart and account areas ----
// Cart pages are one visitor's, so none is cached.
$routes = array(
	'dynamic' => array(
		'/store/products'        => array('view' => 'views/products', 'check_setting' => 'products_list_items_active'),
		'/store/products/{slug}' => array('view' => 'views/product',  'check_setting' => 'products_active'),

		'/store/cart'          => array('view' => 'views/cart',         'check_setting' => 'products_active', 'static_cache' => false),
		'/store/cart/checkout' => array('view' => 'views/checkout',     'check_setting' => 'products_active', 'static_cache' => false),
		// Stripe's success_url and the card form land on charge, which
		// redirects to confirm; clear empties the cart.
		'/store/cart/charge'   => array('view' => 'views/cart_charge',  'check_setting' => 'products_active', 'static_cache' => false),
		'/store/cart/confirm'  => array('view' => 'views/cart_confirm', 'check_setting' => 'products_active', 'static_cache' => false),
		'/store/cart/clear'    => array('view' => 'views/cart_clear',   'check_setting' => 'products_active', 'static_cache' => false),

		'/profile/store/account'                         => array('view' => 'views/profile/billing',                 'check_setting' => 'subscriptions_active'),
		'/profile/store/account/orders'                  => array('view' => 'views/profile/orders',                  'check_setting' => 'products_active'),
		'/profile/store/account/subscriptions'           => array('view' => 'views/profile/subscriptions',           'check_setting' => 'subscriptions_active'),
		'/profile/store/account/orders_recurring_action' => array('view' => 'views/profile/orders_recurring_action', 'check_setting' => 'subscriptions_active'),
	),
);
