<?php
/**
 * The links the store offers by role (SiteLinkRegistry), named in plugin.json
 * under contracts.site_link.
 *
 * @version 1.0
 */
class StoreSiteLinks {

	/** The products page among the pages the 404 page suggests. */
	public static function suggestedProducts(): ?array {
		if (!Globalvars::get_instance()->get_setting('products_list_items_active')) {
			return null;
		}
		return array('label' => 'Products', 'url' => PluginHelper::url('store', 'products', 'products'));
	}
}
