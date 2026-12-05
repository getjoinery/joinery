<?php
/**
 * StoreAddress — the store's own pages, as the store's code links to them.
 *
 * Every store page answers under one of the store's areas (plugin.json
 * "areas": products, cart, account), at the word the site gave the area
 * (specs/plugin_page_addresses.md §2). The store's code never writes an
 * address: it names the area and the page key the manifest lists, and this
 * builds the address from the word the area got. Unlike PluginHelper::url(),
 * which other plugins use and which is null while the store is off, this
 * always returns an address: it is only called by the store's own code.
 *
 * Theme copies of store views read the same addresses from the page
 * variables cart_logic() and checkout_logic() return ('store_urls'), so a
 * theme names no store page.
 *
 * @version 1.0.1 - builds on PluginAreas::pagePath()
 * @version 1.0.0
 */
class StoreAddress {

	/**
	 * The address of a page an area of the store lists in its "pages".
	 *
	 * @param string $area     products, cart or account
	 * @param string $page     A key of the area's "pages"
	 * @param array  $query    Query string values
	 * @param bool   $absolute A full URL with the site's address
	 * @throws InvalidArgumentException for an area or page key the store does not declare
	 */
	public static function get(string $area, string $page, array $query = array(), bool $absolute = false): string {
		return PluginAreas::pagePath('store', $area, $page, $query, $absolute);
	}

	public static function all(): array {
		$out = array();
		foreach (PluginAreas::declared('store') as $area => $declared) {
			foreach (array_keys($declared['pages']) as $page) {
				$out[$page] = self::get($area, (string)$page);
			}
		}
		return $out;
	}
}
