<?php
/**
 * The buttons single sign-on puts on the sign-in page: one per site on the
 * accept list (SiteLinkRegistry role sign_in_option, named in plugin.json
 * under contracts.site_link). Nothing while the list is empty.
 *
 * @version 1.0
 */
class JoinerySsoSiteLinks {

	public static function signInOptions(): ?array {
		$links = array();
		foreach (JoinerySso::sites(SsoSite::ROLE_ACCEPT) as $site) {
			$links[] = array(
				'label' => 'Sign in with ' . $site->host(),
				'url'   => '/joinery_sso/start?site=' . (int)$site->key,
			);
		}
		return $links ?: null;
	}
}
