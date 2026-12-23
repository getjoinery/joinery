<?php
	
	require_once(PathHelper::getThemeFilePath('blog_logic.php', 'logic', 'system', null, 'joinery_blog', false));

	$page_vars = process_logic(blog_logic(array_merge($_GET, $_POST, $params ?? [])));
	
	header('Content-type: application/rss+xml; charset=utf-8');
	
	$page_vars['settings'] = Globalvars::get_instance();

	//FORMAT:  https://www.tutorialspoint.com/rss/rss0.91-tag-syntax.htm
	//echo '<!DOCTYPE rss SYSTEM "http://www.silmaril.ie/software/rss2.dtd">'; //FOR RSS 2.0
 	
	// Text as XML carries it: escaped, without the control characters XML has
	// no way to write.
	$xml = function ($text): string {
		$text = htmlspecialchars((string)$text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
		return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
	};

	echo '<?xml version="1.0" encoding="utf-8"?>';
	echo '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">';

	echo '<channel>';
	echo '<atom:link href="'.$xml(PluginAreas::pagePath('joinery_blog', 'blog', 'rss20_feed', array(), true)).'" rel="self" type="application/rss+xml" />';
	echo '<title>'.$xml($page_vars['settings']->get_setting('site_name')).'</title>
	<link>'.$xml(LibraryFunctions::get_absolute_url('')).'</link>
	<description/>';

	foreach ($page_vars['posts'] as $post){

		// Skip tier-gated posts in RSS feeds
		$tier_min = $post->get('pst_tier_min_level');
		if ($tier_min > 0) {
			continue;
		}

		$address = $xml(LibraryFunctions::get_absolute_url($post->get_url()));

		echo '<item><title>'.$xml($post->get('pst_title')).'</title>
		<description>'.$xml($post->get('pst_short_description')).'</description>
		<link>'.$address.'</link>
		<guid>'.$address.'</guid>
		<pubDate>'.LibraryFunctions::convert_time($post->get('pst_published_time'), 'UTC', 'America/New_York', DATE_RSS).'</pubDate>
		</item>';

	}

	echo '</channel>
	</rss>';

?>