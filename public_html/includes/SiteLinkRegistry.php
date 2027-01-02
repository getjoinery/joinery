<?php
/**
 * SiteLinkRegistry — links plugins offer to core and themes, by role
 * (specs/plugin_page_addresses.md §2.7 W2b, §5).
 *
 * Core and themes never name a plugin's page. Where they show a link to one
 * (the 404 page's suggestions, a theme's newsletter form), they ask this
 * registry for a role, and whatever plugin fills that role supplies the link,
 * built from its own area words. With no plugin offering a role, the caller
 * shows nothing.
 *
 * A plugin offers by declaring, in plugin.json under contracts.site_link, a
 * role, a key and a public static method:
 *
 *     { "role": "suggested_page", "key": "store_products", "class": "StoreSiteLinks", "method": "suggestedProducts" }
 *
 * The method runs when the link is asked for and returns
 * ['label' => string, 'url' => string], a list of them (one offer standing
 * for many pages, such as every published page), or null for "not now" (a
 * setting off, a url() of null).
 *
 * Roles:
 *   - suggested_page:    pages the 404 page suggests (any number).
 *   - newsletter_signup: where a newsletter signup form posts (the first one
 *                        offered); 'url' is the form's action.
 *   - homepage:          pages an admin may choose as the site's homepage
 *                        (any number); the homepage renders the page there.
 *   - menu_link:         pages the menu editor offers to link (any number).
 *   - call:              starting a call from somewhere else, such as a
 *                        conversation (the first one offered). 'url' is the
 *                        member's calls page; 'action' is the plugin's API
 *                        action 'plugin/call_start', which starts a call and
 *                        returns its link as 'url'.
 *                        Offered only while this member may start one.
 *   - sign_in_option:    other ways to sign in, drawn as buttons on the
 *                        sign-in page above the form (any number). 'url' is
 *                        a page on this site that starts that sign-in.
 *
 * Any link may also carry 'action', an API action name, which is passed on.
 *
 * @version 1.5.2 - a call role's action is the plugin's call_start
 * @version 1.5.1 - a sign_in_option is drawn above the sign-in form
 * @version 1.5.0 - the sign_in_option role
 * @version 1.4.0 - a plugin's offers are declared in plugin.json (contracts.site_link); offer() is for core and tests
 * @version 1.3.0 - the call role; a link may carry 'action'
 * @version 1.2.0 - an offer may return a list of links; the menu_link role
 * @version 1.1.0 - the homepage role
 * @version 1.0.0
 */
class SiteLinkRegistry {

	/** role => key => callable */
	private static $offers = array();

	/**
	 * Offer a link for a role. A second offer under the same role and key
	 * replaces the first.
	 *
	 * @param string   $role A role named in this class's header
	 * @param string   $key  The offer's name within the role, for replacing it
	 * @param callable $link Returns ['label' => string, 'url' => string], or null
	 */
	public static function offer(string $role, string $key, callable $link): void {
		self::$offers[$role][$key] = $link;
	}

	/**
	 * Every link offered for a role, in the order offered; offers that return
	 * nothing, or no url, are left out.
	 *
	 * @return array list of ['label' => string, 'url' => string] (and 'action' where offered)
	 */
	public static function links(string $role): array {
		$offers = self::$offers[$role] ?? array();
		// A plugin declares its offers: plugin.json contracts.site_link (a role,
		// a key, a class and a public static method that returns the link).
		try {
			foreach (PluginContracts::entries('site_link') as $entry) {
				if ($entry['role'] === $role && !isset($offers[$entry['key']]) && ($link = PluginContracts::callableOf($entry)) !== null) {
					$offers[$entry['key']] = $link;
				}
			}
		} catch (Throwable $e) {
			// A declaration that cannot be read costs the page its links, never the page.
			error_log('[SiteLinkRegistry] declared links not read: ' . $e->getMessage());
		}
		$out = array();
		foreach ($offers as $key => $link) {
			$got = $link();
			if (!is_array($got)) {
				continue;
			}
			foreach (array_is_list($got) ? $got : array($got) as $one) {
				if (is_array($one) && isset($one['url']) && (string)$one['url'] !== '') {
					$item = array('label' => (string)($one['label'] ?? ''), 'url' => (string)$one['url']);
					if (isset($one['action']) && (string)$one['action'] !== '') {
						$item['action'] = (string)$one['action'];
					}
					$out[] = $item;
				}
			}
		}
		return $out;
	}

	/** The first link offered for a role, or null when none is. */
	public static function link(string $role): ?array {
		$links = self::links($role);
		return $links[0] ?? null;
	}

	/** Forget every offer (tests). */
	public static function forget(): void {
		self::$offers = array();
	}
}
