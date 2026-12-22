<?php
/**
 * Store plugin request bootstrap.
 *
 * Core loads this on every request for the active store plugin (inside an
 * output buffer that is discarded — only the static registrations persist).
 * It routes the store's
 * pages at their areas' internal addresses (plugin.json "areas"); visitors
 * reach them at the words the site gave the areas (/products, /cart,
 * /profile/billing). The plans page, /pricing, is core's; the store
 * supplies its offers (includes/bootstrap.php, TierOfferRegistry).
 *
 * @version 1.4.0 - billing, subscriptions and their cancel answer while the store is on, whether or not it sells tiers
 * @version 1.3.0 - the change-tier page routes in the account area; the 404 page's pricing link is core's
 * @version 1.2.0 - the store's pages route here, at its areas; it offers the 404 page its products and pricing pages
 * @version 1.1.0 - the SEO entity registers from includes/bootstrap.php
 * @version 1.0.0
 */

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

		// Seeing, paying for and cancelling what one already has needs only the
		// store; subscriptions_active is about selling tiers.
		'/profile/store/account'                         => array('view' => 'views/profile/billing',                 'check_setting' => 'products_active'),
		'/profile/store/account/orders'                  => array('view' => 'views/profile/orders',                  'check_setting' => 'products_active'),
		'/profile/store/account/subscriptions'           => array('view' => 'views/profile/subscriptions',           'check_setting' => 'products_active'),
		'/profile/store/account/orders_recurring_action' => array('view' => 'views/profile/orders_recurring_action', 'check_setting' => 'products_active'),
		'/profile/store/account/change-tier'             => array('view' => 'views/profile/change-tier',             'check_setting' => 'subscriptions_active'),
	),
);
