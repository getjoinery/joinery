<?php
/**
 * Store header-menu cart provider.
 *
 * Contributes the cart link + item-count badge to the public page header. The
 * payload keeps the exact field names themes already consume, so themes that
 * read $menu_data['cart'] need no changes; themes that don't simply omit it.
 *
 * Named in plugin.json under contracts.header_menu_item for the key 'cart'.
 *
 * @version 2.0 - a static method of StoreHeaderMenu, named in plugin.json
 */
class StoreHeaderMenu {

	public static function cart($session) {
		$item_count = 0;
		try {
			$cart = ShoppingCart::current();
			if ($cart) {
				$item_count = $cart->count_items();
			}
		} catch (Exception $e) {
			$item_count = 0;
		}

		return array(
			'enabled'     => true,
			'count'       => $item_count,
			'item_count'  => $item_count,
			'total_items' => $item_count,
			'subtotal'    => null,
			'link'        => StoreAddress::get('cart', 'cart'),
			'has_items'   => ($item_count > 0),
		);
	}
}
