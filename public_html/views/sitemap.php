<?php
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('data/seo_page_metadata_class.php'));

	header("Content-Type: application/xml; charset=UTF-8");

	$records = SeoPageMetadata::without_redirected(SeoPageMetadata::enumerate_public_paths());

	// Left-join SEO rows so noindex paths can be skipped and lastmod can fall back to spm_update_time
	$dblink = DbConnector::get_instance()->get_db_link();
	$rows_by_path = array();
	$q = $dblink->query("SELECT spm_path, spm_noindex, spm_update_time
	                     FROM spm_seo_page_metadata
	                     WHERE spm_delete_time IS NULL");
	while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
		$rows_by_path[$row['spm_path']] = $row;
	}

	echo "<?xml version='1.0' encoding='UTF-8'?>\n";
	echo "<urlset xmlns='http://www.sitemaps.org/schemas/sitemap/0.9'>\n";

	$print_entry = function ($loc, $lastmod, $priority) {
		echo "    <url>\n";
		echo "        <loc>" . htmlspecialchars($loc, ENT_XML1, 'UTF-8') . "</loc>\n";
		if ($lastmod !== '') {
			echo "        <lastmod>" . htmlspecialchars($lastmod, ENT_XML1, 'UTF-8') . "</lastmod>\n";
		}
		echo "        <changefreq>monthly</changefreq>\n";
		echo "        <priority>" . $priority . "</priority>\n";
		echo "    </url>\n";
	};

	foreach ($records as $rec) {
		$path = $rec['path'];
		$seo  = $rows_by_path[$path] ?? null;
		if ($seo && $seo['spm_noindex']) {
			continue;
		}
		if (SeoPageMetadata::is_homepage_copy($path)) {
			continue;   // listed as '/'
		}

		// The documentation and the license are listed by the site they are
		// published at, the documentation with every document of it. The copy
		// any other site serves names that one.
		if (in_array($path, array(DocsScanner::PUBLIC_PATH, '/license'), true) && !DocsScanner::is_published_here()) {
			continue;
		}
		if ($path === DocsScanner::PUBLIC_PATH) {
			foreach (DocsScanner::scan_all(PathHelper::getIncludePath('docs')) as $docs) {
				foreach ($docs as $doc) {
					$print_entry(DocsScanner::published_address($doc['key']), '', '0.7');
				}
			}
		}

		// A slug may hold characters a URL reserves ('?', '#') or that a
		// sitemap must escape: each segment is percent-encoded, so the
		// address is the page's and not a query string.
		$loc = LibraryFunctions::get_absolute_url(implode('/', array_map('rawurlencode', explode('/', $path))));

		$lastmod = $rec['modify_time'] ?? ($seo['spm_update_time'] ?? null);
		$lastmod_str = $lastmod ? substr($lastmod, 0, 10) : date('Y-m-d');

		$print_entry($loc, $lastmod_str, $path === '/' ? '1.0' : '0.7');
	}

	echo "</urlset>\n";
?>
