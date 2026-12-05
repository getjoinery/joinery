<?php
/**
 * The call page, /call (the call area of joinery_calls).
 *
 * Opened plain by a signed-in member: start a call, and the calls they
 * started that are still open. Opened as /call#CODE by anyone: the call.
 * The code after '#' never reaches the server; assets/js/joinery-calls.js
 * reads it and does all the browser work (specs/calls_plugin.md §5).
 *
 * The page sends no referrer and leaves out the analytics snippet, so the
 * code stays private even if a script on the page ever read the address.
 *
 * @version 1.0
 */
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/joinery_calls/logic/call_page_logic.php'));

$page_vars = process_logic(call_page_logic(array_merge($_GET, $params ?? array())));
extract($page_vars);

header('Referrer-Policy: no-referrer');

$page = new PublicPage();
$hoptions = array(
	'title' => 'Calls',
	'tracking_code' => false,
);
$page->public_header($hoptions, NULL);
echo PublicPage::BeginPage('Calls', $hoptions);

$boot = array(
	'signed_in'  => $user_id > 0,
	'can_start'  => (bool)$can_start,
	'open_calls' => $open_calls,
	'max_people' => (int)$max_people,
	'login_url'  => '/login',
);
$asset = function ($path) {
	return $path . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($path, '/'))) ?: '1');
};
?>
<div class="jy-ui jcall" id="jcall">

	<section class="jcall-home" id="jcall-home" hidden>
		<?php if ($user_id > 0): ?>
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
		<?php else: ?>
			<p>To join a call, open the link the person who started it sent you.</p>
			<p><a href="/login">Sign in</a> to start a call of your own.</p>
		<?php endif; ?>
	</section>

	<section class="jcall-lobby" id="jcall-lobby" hidden>
		<h2>Join the call</h2>
		<div class="jcall-preview"><video id="jcall-preview" autoplay playsinline muted></video></div>
		<p class="jcall-note" id="jcall-media-note" hidden></p>
		<?php if ($user_id === 0): ?>
			<p>
				<label for="jcall-name">Your name</label><br>
				<input type="text" id="jcall-name" maxlength="60" autocomplete="name">
			</p>
		<?php endif; ?>
		<p><button type="button" class="btn btn-primary" id="jcall-join">Join</button></p>
		<p class="jcall-error" id="jcall-lobby-error" role="alert" hidden></p>
		<p class="jcall-note">Your browser connects straight to the others' browsers, so each of you can see the others' internet address.</p>
	</section>

	<section class="jcall-room" id="jcall-room" hidden>
		<div class="jcall-grid" id="jcall-grid"></div>
		<p class="jcall-status" id="jcall-status" role="status"></p>
		<div class="jcall-controls">
			<button type="button" class="btn btn-secondary" id="jcall-mic" aria-pressed="false">Mute</button>
			<button type="button" class="btn btn-secondary" id="jcall-cam" aria-pressed="false">Camera off</button>
			<button type="button" class="btn btn-secondary" id="jcall-screen" aria-pressed="false">Share screen</button>
			<button type="button" class="btn btn-secondary" id="jcall-copy">Copy link</button>
			<button type="button" class="btn btn-secondary" id="jcall-leave">Leave</button>
			<button type="button" class="btn btn-danger" id="jcall-end" hidden>End call for everyone</button>
		</div>
		<details class="jcall-devices">
			<summary>Camera and microphone</summary>
			<p>
				<label for="jcall-cam-pick">Camera</label><br>
				<select id="jcall-cam-pick"></select>
			</p>
			<p>
				<label for="jcall-mic-pick">Microphone</label><br>
				<select id="jcall-mic-pick"></select>
			</p>
		</details>
	</section>

	<section class="jcall-ended" id="jcall-ended" hidden>
		<h2 id="jcall-ended-title">The call has ended</h2>
		<p id="jcall-ended-text"></p>
	</section>
</div>

<script id="jcall-boot" type="application/json"><?php
	echo str_replace('<', '\\u003C', json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
?></script>
<script src="<?php echo htmlspecialchars($asset('/assets/js/joinery-poll.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
<script src="<?php echo htmlspecialchars($asset('/plugins/joinery_calls/assets/js/joinery-calls.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php
echo PublicPage::EndPage($hoptions);
$page->public_footer(array('track' => FALSE));
