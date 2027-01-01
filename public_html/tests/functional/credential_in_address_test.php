<?php
/** @joinery-test
 * name: credential_in_address
 * tier: db
 * env: any
 * needs: []
 * covers: [public_html/includes/PublicPageBase.php, public_html/views/share.php, public_html/plugins/bookings/views/booking_manage.php, public_html/plugins/mailbox/views/forward_confirm.php, public_html/plugins/email_lists/views/confirm.php, public_html/views/password-reset-2.php, public_html/views/verify-email.php, public_html/views/email_change.php, public_html/views/recovery-verify.php, public_html/views/app_bridge.php, public_html/views/profile/contact_preferences.php, public_html/views/profile/devices_link.php, public_html/plugins/sign/views/d.php, public_html/plugins/joinery_calls/views/call.php, public_html/views/password-reset-dns.php, public_html/views/password-reset-dns-check.php, public_html/views/password-reset-dns-cancel.php, public_html/plugins/bookings/views/book.php, public_html/views/oauth_callback.php, public_html/plugins/joinery_sso/views/callback.php, public_html/plugins/email_lists/views/unsubscribe.php, public_html/views/services_connected.php]
 */
/**
 * A page whose address carries a credential sends that address nowhere.
 *
 * A Drive share link's token, a one-time code from an email, a booking's
 * manage token: each is the whole credential, and it sits in the address bar.
 * A page that says 'credential_in_address' => true leaves out the site's
 * analytics snippet (a script reads the address it runs on), sends
 * Referrer-Policy: no-referrer (no Referer carries it to the next site),
 * records no page-view row, asks not to be indexed, and is never kept in the
 * page cache.
 *
 * Pins: the header does all of that for a page that declares it and none of
 * it for one that does not; every page reached by a link carrying a
 * credential declares it.
 *
 * Run: php tests/run.php db --filter=credential_in_address
 *
 * @version 1.6 - the return from Connect
 * @version 1.5 - the page cache keeps no copy of one, and an update takes out the copies it held
 * @version 1.4 - none of core's can be forwarded (Url::brings_a_secret())
 * @version 1.3 - the booking confirmation, the two sign-in callbacks and the unsubscribe page
 * @version 1.2 - the DNS account recovery pages
 * @version 1.1 - the Sign and Calls pages
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

function cia_render(array $options): string {
	$page = new PublicPage();
	ob_start();
	$page->public_header($options + array('title' => 'x', 'header_only' => true));
	return (string)ob_get_clean();
}

try {
	section('The header');

	harness_set_setting_mem('tracking_code', '<script src="/assets/js/CIA-TEST-TRACKER.js"></script>');
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0';
	StaticPageCache::setCacheDirForTests(harness_scratch_dir('credential_pages'));
	$plain = cia_render(array('is_valid_page' => true));
	check(StaticPageCache::shouldCache('/zz-ordinary', array(), '<html></html>'), 'fixture: the page cache may keep an ordinary page');
	$guarded = cia_render(array('is_valid_page' => true, 'credential_in_address' => true));
	check(strpos($plain, 'CIA-TEST-TRACKER') !== false, 'fixture: an ordinary page carries the site\'s analytics snippet');
	check(strpos($guarded, 'CIA-TEST-TRACKER') === false, 'a page that declares a credential in its address does not');
	check(strpos($plain, 'content="noindex') === false, 'fixture: an ordinary page may be indexed');
	check(strpos($guarded, 'content="noindex') !== false,
		'the declaring page asks not to be indexed (it is no valid page, so no page-view row records it either)');

	check(!StaticPageCache::shouldCache('/zz-ordinary', array(), '<html></html>')
		&& StaticPageCache::createCache('/zz-ordinary', array(), '<html></html>', array('headers' => array(), 'https_redirect' => false)) === false,
		'and the page cache keeps no copy of it, whatever its address');

	section('The copies a site held of such a page go with the update');
	StaticPageCache::setCacheDirForTests($kept = harness_scratch_dir('credential_pages'));
	$transport = array('headers' => array(), 'https_redirect' => false);
	$held = array('/s/ZZTOKEN1', '/book/zz-page', '/bookings/book/zz-page', '/email_change', '/password-reset-dns-cancel', '/oauth_callback', '/zz-ordinary');
	foreach ($held as $path) { StaticPageCache::createCache($path, array(), '<html>' . $path . '</html>', $transport); }
	StaticPageCache::createCache('/s/ZZTOKEN2', array('folder' => '5'), '<html>inside</html>', $transport);
	check(StaticPageCache::countPath('/s/ZZTOKEN1') === 1 && StaticPageCache::countPath('/s/ZZTOKEN2') === 1, 'fixture: the cache holds copies');
	require_once(PathHelper::getIncludePath('migrations/cached_pages_of_credential_addresses.php'));
	check(cached_pages_of_credential_addresses() === true, 'the update runs');
	$index = (string)file_get_contents($kept . '/index.json');
	check(strpos($index, 'ZZTOKEN') === false && strpos($index, 'email_change') === false && strpos($index, 'oauth_callback') === false
		&& strpos($index, '/book/') === false, 'no copy is left, nor the address it was kept under', substr($index, 0, 300));
	check(StaticPageCache::countPath('/zz-ordinary') === 1, 'and an ordinary page keeps its copy');
	StaticPageCache::setCacheDirForTests(null);

	section('Every page reached by a link carrying a credential declares it');

	$pages = array(
		'views/share.php'                           => '/s/{token}',
		'plugins/bookings/views/booking_manage.php' => '/booking/manage?token=',
		'plugins/bookings/views/book.php'           => '/book/{slug}?confirmed=',
		'views/oauth_callback.php'                  => '/oauth_callback?code=',
		'views/services_connected.php'              => '/services_connected?code=',
		'plugins/joinery_sso/views/callback.php'    => '/joinery_sso/callback?code=',
		'plugins/email_lists/views/unsubscribe.php' => 'campaign unsubscribe link',
		'plugins/mailbox/views/forward_confirm.php' => 'mail forward confirm ?t=',
		'plugins/email_lists/views/confirm.php'     => 'list confirm ?t=',
		'views/password-reset-2.php'                => '/password-reset-2?act_code=',
		'views/verify-email.php'                    => '/verify-email?act_code=',
		'views/email_change.php'                    => '/email_change?act_code=',
		'views/recovery-verify.php'                 => '/recovery-verify?act_code=',
		'views/app_bridge.php'                      => '/app_bridge?token=',
		'views/profile/contact_preferences.php'     => '/profile/contact_preferences?hash=',
		'views/profile/devices_link.php'            => '/profile/devices/link?code=',
		'plugins/sign/views/d.php'                  => '/sign/d?t=',
		'plugins/joinery_calls/views/call.php'      => '/call#CODE',
		'views/password-reset-dns.php'              => '/password-reset-dns (shows the private link)',
		'views/password-reset-dns-check.php'        => '/password-reset-dns-check#ADDRESS:SECRET',
		'views/password-reset-dns-cancel.php'       => '/password-reset-dns-cancel?c=',
	);
	foreach ($pages as $rel => $address) {
		$src = (string)@file_get_contents(PathHelper::getIncludePath($rel));
		check(strpos($src, "'credential_in_address' =>") !== false, $address . ' (' . $rel . ') declares it');
		// (A share link is one address of its own: only who holds it could store a forward for it.)
		if (strpos($rel, 'views/') === 0 && $rel !== 'views/share.php') {
			$path = preg_split('/[?# ]/', $address)[0];
			check(Url::brings_a_secret($path), 'and no stored forward stands before ' . $path);
		}
	}
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
