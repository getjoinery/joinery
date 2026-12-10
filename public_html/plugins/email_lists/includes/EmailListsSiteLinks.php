<?php
/**
 * The links Email Lists offers by role (SiteLinkRegistry), named in
 * plugin.json under contracts.site_link.
 *
 * @version 1.0
 */
class EmailListsSiteLinks {

	/** Where a theme's newsletter form posts: the lists page. */
	public static function newsletterSignup(): ?array {
		if (!Globalvars::get_instance()->get_setting('mailing_lists_active')) {
			return null;
		}
		return array('label' => 'Newsletter', 'url' => PluginHelper::url('email_lists', 'lists', 'lists'));
	}
}
