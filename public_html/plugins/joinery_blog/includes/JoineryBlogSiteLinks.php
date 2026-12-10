<?php
/**
 * The links the blog offers by role (SiteLinkRegistry), named in plugin.json
 * under contracts.site_link.
 *
 * @version 1.0
 */
class JoineryBlogSiteLinks {

	/** The blog's listing as a homepage choice. */
	public static function homepage(): ?array {
		return self::listing('Blog homepage');
	}

	/** The blog among the pages the 404 page suggests. */
	public static function suggestedPage(): ?array {
		return self::listing('Blog');
	}

	private static function listing(string $label): ?array {
		if (!Globalvars::get_instance()->get_setting('blog_active')) {
			return null;
		}
		return array('label' => $label, 'url' => PluginHelper::url('joinery_blog', 'blog', 'blog'));
	}
}
