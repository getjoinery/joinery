<?php
/**
 * Pages as links (SiteLinkRegistry): the homepage choices (published pages)
 * and the menu editor's (all pages). Named in plugin.json under
 * contracts.site_link.
 *
 * @version 1.0
 */
class JoineryPagesSiteLinks {

	/** Published pages, as homepage choices. */
	public static function homepage(): ?array {
		return self::links(true, 'Page - ');
	}

	/** Every page with an address, for the menu editor. */
	public static function menuLink(): ?array {
		return self::links(false, '');
	}

	private static function links(bool $published_only, string $prefix): ?array {
		if (!Globalvars::get_instance()->get_setting('page_contents_active')) {
			return null;
		}
		$options = array('deleted' => false, 'has_link' => true);
		if ($published_only) {
			$options['published'] = true;
		}
		$links = array();
		foreach (new MultiPage($options, array('pag_title' => 'ASC')) as $page) {
			$url = $page->get_url();
			if ($url) {
				$links[] = array('label' => $prefix . $page->get('pag_title'), 'url' => $url);
			}
		}
		return $links;
	}
}
