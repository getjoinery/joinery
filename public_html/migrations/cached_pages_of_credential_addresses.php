<?php
/**
 * Takes out of the page cache every page whose address carries a credential
 * (PublicPageBase's 'credential_in_address'): the copy, and its entry in the
 * index, which holds the whole address, the token or code included.
 *
 * Only pages a signed-out visitor could open were ever kept. The paths are
 * those that declare it and were cacheable; one that never was has no entry,
 * and naming it costs nothing.
 *
 * An address an admin marked as non-cacheable by hand keeps its mark, as every
 * such mark does: it is theirs, and holds no copy.
 *
 * Idempotent: a second run finds no entry.
 */
function cached_pages_of_credential_addresses() {
	try {
		StaticPageCache::invalidatePaths(array(), array(
			'/s', '/book', '/booking', '/bookings', '/sign', '/call', '/unsubscribe', '/email_lists', '/mailbox',
			'/oauth_callback', '/joinery_sso', '/email_change', '/verify-email', '/recovery-verify', '/app_bridge',
			'/password-reset-2', '/password-reset-dns', '/password-reset-dns-check', '/password-reset-dns-cancel',
		));
	} catch (Exception $e) {
		// A cache this process may not write holds up no upgrade: its pages go
		// the next time an admin clears the cache.
		error_log('[STATIC_CACHE] the kept pages of credential addresses were not removed: ' . $e->getMessage());
	}
	return true;
}
