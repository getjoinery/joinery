<?php
/**
 * Brings the page cache's index within its bounds (StaticPageCache::tidyIndex()):
 * kept pages and the marks a person set stay, every other line goes, and so do
 * an area's oldest copies past its most.
 *
 * The next page that is saved does the same. Here it runs from the command line,
 * without a web request's memory limit, so an index too big for a page view to
 * read is brought down as well.
 *
 * Idempotent.
 */
function page_cache_index_within_bounds() {
	try {
		StaticPageCache::tidyIndex();
	} catch (Exception $e) {
		// A cache this process may not write holds up no upgrade.
		error_log('[STATIC_CACHE] the index was not brought within its bounds: ' . $e->getMessage());
	}
	return true;
}
