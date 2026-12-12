<?php
/**
 * The call page, /call (the call area of joinery_calls).
 *
 * Opened as /call#CODE by anyone, signed in or not: the call. The code
 * after '#' never reaches the server; assets/js/joinery-calls.js reads it
 * and does all the browser work (specs/calls_plugin.md §5). Opened with no
 * code, it says to open the link that was sent. A member starts calls on
 * their Calls page, /profile/call (views/profile/calls.php).
 *
 * The page declares the code in its address (credential_in_address): it
 * sends no referrer, leaves out the analytics snippet, records no page view
 * and asks not to be indexed, so the code stays private even if a script on
 * the page ever read the address.
 *
 * @version 1.3 - credential_in_address in place of its own referrer header and tracking switch (it was indexable)
 * @version 1.2 - a guest is asked to sign in while guests may not join; an admin is pointed at the relay settings when a connection fails; Email link
 * @version 1.1 - the call only; starting a call and the open calls moved to /profile/call
 * @version 1.0
 */
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/joinery_calls/logic/call_page_logic.php'));

$page_vars = process_logic(call_page_logic(array_merge($_GET, $params ?? array())));
extract($page_vars);

$page = new PublicPage();
$hoptions = array(
	'title' => 'Calls',
	'credential_in_address' => true,
);
$page->public_header($hoptions, NULL);
echo PublicPage::BeginPage('Calls', $hoptions);

$boot = array(
	'page'               => 'call',
	'relay_settings_url' => $relay_settings_url,
);
$asset = function ($path) {
	return $path . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($path, '/'))) ?: '1');
};
?>
<div class="jy-ui jcall" id="jcall">

	<section class="jcall-nolink" id="jcall-nolink" hidden>
		<p>To join a call, open the link the person who started it sent you.</p>
		<?php if ($home_url !== null): ?>
			<p><?php if ($user_id > 0): ?>To start a call of your own, go to <a href="<?php echo htmlspecialchars($home_url, ENT_QUOTES, 'UTF-8'); ?>">Calls</a>.<?php else: ?><a href="/login">Sign in</a> to start a call of your own.<?php endif; ?></p>
		<?php endif; ?>
	</section>

	<section class="jcall-lobby" id="jcall-lobby" hidden>
		<h2>Join the call</h2>
		<div class="jcall-preview"><video id="jcall-preview" autoplay playsinline muted></video></div>
		<p class="jcall-note" id="jcall-media-note" hidden></p>
		<?php if ($user_id === 0 && !$guests_may_join): ?>
			<p>Calls on this site are for its members.</p>
			<p><a class="btn btn-primary" href="/login?return=<?php echo rawurlencode($call_path); ?>" id="jcall-signin">Sign in to join</a></p>
		<?php else: ?>
			<?php if ($user_id === 0): ?>
				<p>
					<label for="jcall-name">Your name</label><br>
					<input type="text" id="jcall-name" maxlength="60" autocomplete="name">
				</p>
			<?php endif; ?>
			<p><button type="button" class="btn btn-primary" id="jcall-join">Join</button></p>
		<?php endif; ?>
		<p class="jcall-error" id="jcall-lobby-error" role="alert" hidden></p>
		<p class="jcall-note">Your browser connects straight to the others' browsers, so each of you can see the others' internet address.</p>
	</section>

	<section class="jcall-room" id="jcall-room" hidden>
		<div class="jcall-grid" id="jcall-grid"></div>
		<p class="jcall-status" id="jcall-status" role="status"></p>
		<p class="jcall-note" id="jcall-admin-hint" hidden></p>
		<div class="jcall-controls">
			<button type="button" class="btn btn-secondary" id="jcall-mic" aria-pressed="false">Mute</button>
			<button type="button" class="btn btn-secondary" id="jcall-cam" aria-pressed="false">Camera off</button>
			<button type="button" class="btn btn-secondary" id="jcall-screen" aria-pressed="false">Share screen</button>
			<button type="button" class="btn btn-secondary" id="jcall-copy">Copy link</button>
			<a class="btn btn-secondary" id="jcall-email" href="#">Email link</a>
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
