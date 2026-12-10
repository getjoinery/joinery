<?php
/**
 * Markets - the chart (/profile/joinery_markets).
 *
 * Full-bleed app chrome ('app' => true). The page embeds its starting state as
 * JSON so it paints with no round trip; the markets-*.js files draw everything
 * and talk to the markets_* API actions.
 *
 * @version 1.0.1
 */

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/joinery_markets/logic/markets_page_logic.php'));

$page_vars = process_logic(markets_page_logic(array_merge($_GET, $params ?? [])));
extract($page_vars);

$page = new PublicPage();
$hoptions = array(
	'title' => 'Markets',
	'breadcrumbs' => array('Markets' => ''),
);
$page->public_header($hoptions, NULL);

$hoptions['app'] = true;
echo PublicPage::BeginPage('Markets', $hoptions);

if (!empty($unavailable)) {
	echo '<p>' . htmlspecialchars($unavailable, ENT_QUOTES, 'UTF-8') . '</p>';
	echo PublicPage::EndPage($hoptions);
	$page->public_footer();
	return;
}

$asset = function ($rel) {
	$path = PathHelper::getIncludePath('plugins/joinery_markets/assets/' . $rel);
	return '/plugins/joinery_markets/assets/' . $rel . '?v=' . (is_file($path) ? filemtime($path) : '1');
};
$poll_path = PathHelper::getIncludePath('assets/js/joinery-poll.js');
?>
<div class="jy-ui jy-markets" id="markets-app">
	<noscript><p>The chart needs JavaScript.</p></noscript>
</div>
<script id="markets-boot" type="application/json"><?php
	// Drawing text is member-written. Escaping every '<' as a JSON unicode
	// escape keeps the payload inside its own tag whatever it holds.
	echo str_replace('<', '\\u003C',
		json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
?></script>
<script src="/assets/js/joinery-poll.js?v=<?php echo is_file($poll_path) ? filemtime($poll_path) : '1'; ?>"></script>
<?php foreach (array('markets-math.js', 'markets-indicators.js', 'markets-chart.js', 'markets-tools.js', 'markets-drawings.js', 'markets-sidebar.js', 'markets-app.js') as $script) { ?>
<script src="<?php echo htmlspecialchars($asset('js/' . $script), ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php } ?>
<?php
echo PublicPage::EndPage($hoptions);
$page->public_footer(['track' => TRUE]);
?>
