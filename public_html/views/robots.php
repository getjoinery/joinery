<?php
/**
 * /robots.txt: the site's robots_text setting, and where the sitemap is
 * (SeoPageMetadata::robots_txt()).
 */
header('Content-Type: text/plain');
echo SeoPageMetadata::robots_txt(
	(string)Globalvars::get_instance()->get_setting('robots_text'),
	LibraryFunctions::get_absolute_url('/sitemap.xml')
);
