<?php
/**
 * The member's Calls page, /profile/call (the home area of joinery_calls):
 * start a call, and the calls they started that are still open. Starting one
 * moves the browser to the call's link, /call#CODE.
 *
 * @version 1.0
 */
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/joinery_calls/logic/calls_home_logic.php'));

$page_vars = process_logic(calls_home_logic(array_merge($_GET, $params ?? array())));
extract($page_vars);

$page = new PublicPage();
$hoptions = array(
	'title' => 'Calls',
);
$page->public_header($hoptions, NULL);
echo PublicPage::BeginPage('Calls', $hoptions);

$boot = array(
	'page'       => 'home',
	'open_calls' => $open_calls,
);
$asset = function ($path) {
	return $path . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($path, '/'))) ?: '1');
};
?>
<div class="jy-ui jcall" id="jcall">
	<section class="jcall-home" id="jcall-home">
		<?php if ($can_start): ?>
			<p>Start a call and send its link to the people you want to talk to. They open it in their browser: no account, nothing to install. Up to <?php echo (int)$max_people; ?> people.</p>
			<p><button type="button" class="btn btn-primary" id="jcall-start">Start a call</button></p>
		<?php else: ?>
			<p>Your account cannot start calls on this site. You can join a call when someone sends you its link.</p>
		<?php endif; ?>
		<p class="jcall-error" id="jcall-home-error" role="alert" hidden></p>
		<div id="jcall-open-wrap" hidden>
			<h2>Your open calls</h2>
			<ul class="jcall-open" id="jcall-open"></ul>
			<p class="jcall-note">A call's link is shown once, when you start it. A call nobody uses for a day ends on its own.</p>
		</div>
	</section>
</div>

<script id="jcall-boot" type="application/json"><?php
	echo str_replace('<', '\\u003C', json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
?></script>
<script src="<?php echo htmlspecialchars($asset('/plugins/joinery_calls/assets/js/joinery-calls.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php
echo PublicPage::EndPage($hoptions);
$page->public_footer(array('track' => FALSE));
