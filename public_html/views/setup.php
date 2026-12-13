<?php
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('setup_logic.php', 'logic'));

	$page_vars = process_logic(setup_logic(array_merge($_GET, $_POST, $params ?? [])));

	$settings = Globalvars::get_instance();
	$steps = $page_vars['steps'];
	$statuses = $page_vars['statuses'];
	$declined = $page_vars['declined'] ?? array();
	$current_key = $page_vars['current_key'];
	$current_index = $page_vars['current_index'];
	$total = $page_vars['total'];
	$viewer = $page_vars['viewer'];
	$permission = $page_vars['permission'];

	$site_name = trim((string)$settings->get_setting('site_name'));
	if ($site_name === '') {
		$site_name = 'Joinery';
	}

	$current_step = null;
	foreach ($steps as $s) {
		if ($s['key'] === $current_key) {
			$current_step = $s;
			break;
		}
	}
	$next_key = ($current_step !== null) ? _setup_next_key($steps, $current_key) : 'done';

	// Live "what is not done" lines for the dismissal dialog. A declined step
	// is green only as a decision — the underlying thing is still not set up,
	// so its line belongs in this list too.
	$outstanding = array();
	foreach ($steps as $s) {
		if ($statuses[$s['key']] !== SetupSteps::STATUS_GREEN || !empty($declined[$s['key']])) {
			$outstanding[] = SetupSteps::dismissLineFor($s, $viewer);
		}
	}

	$page = new PublicPage();
	// The encryption key step makes the codes and the root vault in the
	// browser (specs/one_vault_experience.md § R4, R6).
	if ($current_key === 'encryption_key') {
		$page->needs_vault_client();
	}
	// Connect (the email and backups steps) posts here and is answered with a
	// redirect to the operator's approval page. The form policy governs that
	// hop too, so the operator's address is named or the browser drops the
	// press without a word.
	if (in_array($current_key, array('mail_send', 'backups'), true) && !ServicesClient::connected()) {
		$operator = parse_url(ServicesClient::operatorUrl());
		if (!empty($operator['scheme']) && !empty($operator['host'])) {
			$page->allow_form_action_origin($operator['scheme'] . '://' . $operator['host']
				. (isset($operator['port']) ? ':' . $operator['port'] : ''));
		}
	}
	$page->public_header([
		'is_valid_page' => true,
		'title'         => 'Set up — ' . $site_name,
		'header_only'   => true,
		// The banner covered the steps (and the install report on Welcome);
		// the owner answers it on the site itself.
		'consent_banner' => false,
	]);
?>
<div class="jy-ui">
<style>
.setup-shell { max-width: 720px; margin: 0 auto; padding: 0 16px 48px; }
.setup-topbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 18px 0; }
.setup-site { font-weight: 600; }
/* Progress: one bar per chapter, on a row of its own under the site name. */
.setup-progress { order: 3; flex-basis: 100%; }
.setup-chapters { list-style: none; display: flex; gap: 8px; margin: 6px 0 0; padding: 0; }
.setup-chapters li { flex: 1; min-width: 0; font-size: 13px; color: var(--jy-color-text-subtle, #98a2b3); }
.setup-chapters li.is-past { color: var(--jy-color-text-muted, #667085); }
.setup-chapters li.is-current { color: var(--jy-color-text, #101828); font-weight: 600; }
.setup-chapters progress { display: block; width: 100%; height: 3px; margin-bottom: 8px; border: 0; border-radius: 2px; overflow: hidden;
	appearance: none; -webkit-appearance: none; background: var(--jy-color-border, #e4e7ec); color: var(--jy-color-primary, #2563eb); }
.setup-chapters progress::-webkit-progress-bar { background: var(--jy-color-border, #e4e7ec); }
.setup-chapters progress::-webkit-progress-value { background: var(--jy-color-primary, #2563eb); }
.setup-chapters progress::-moz-progress-bar { background: var(--jy-color-primary, #2563eb); }
/* On a phone the bars stay and only the current chapter is named. */
@media (max-width: 520px) { .setup-chapters li:not(.is-current) { font-size: 0; } }
/* Help with the step sits under the card, out of the way of the step's own controls. */
.setup-help { margin-top: 18px; text-align: center; }
.setup-help .jy-support-help { padding: 4px 8px; border: 0; background: none; font-size: 0.9em; color: var(--jy-color-text-subtle, #667085); }
.setup-help .jy-support-help:hover { background: none; color: var(--jy-color-text, #101828); text-decoration: underline; }
.setup-card { background: var(--jy-card-bg, #fff); border: 1px solid var(--jy-border, #e4e7ec); border-radius: 10px; padding: 28px; }
.setup-card h1 { margin-top: 0; font-size: 1.4em; }
.setup-copy { color: var(--jy-muted, #475467); margin-bottom: 20px; }
/* A button naming an address (Send me a test at ...) wraps on a phone instead of leaving the card. */
.setup-card .btn { white-space: normal; max-width: 100%; overflow-wrap: anywhere; }
.setup-nav { display: flex; justify-content: space-between; align-items: center; margin-top: 24px; }
/* A step whose answer is one-or-the-other puts both answers on one row. */
.setup-choice { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.setup-choice form { margin: 0; }
.setup-field { display: block; }
.setup-field > span { display: block; font-weight: 600; margin-bottom: 4px; }
.setup-field > input { width: 100%; max-width: 360px; }
.setup-nav .setup-skip { color: var(--jy-muted, #667085); }
.setup-done-row { display: flex; align-items: center; gap: 10px; padding: 14px; border: 1px solid var(--jy-border, #e4e7ec); border-radius: 8px; background: #f6fef9; }
.setup-checklist { list-style: none; margin: 0; padding: 0; }
.setup-checklist li { display: flex; align-items: center; gap: 10px; padding: 10px 4px; border-bottom: 1px solid var(--jy-border, #eef1f5); }
.setup-checklist li:last-child { border-bottom: none; }
.setup-dot { width: 10px; height: 10px; border-radius: 50%; flex: none; }
.setup-dot.green { background: #12b76a; }
.setup-dot.amber { background: #f79009; }
.setup-dot.none { background: #d0d5dd; }
.setup-checklist .setup-home { margin-left: auto; font-size: 0.9em; }
#setup-dismiss { border: 1px solid var(--jy-border, #e4e7ec); border-radius: 10px; padding: 24px; max-width: 460px; }
#setup-dismiss::backdrop { background: rgba(16, 24, 40, 0.5); }
#setup-dismiss ul { margin: 12px 0; padding-left: 20px; }
.setup-dialog-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 16px; }
</style>

	<div class="setup-shell">
		<header class="setup-topbar">
			<span class="setup-site"><?php echo htmlspecialchars($site_name); ?></span>
			<button type="button" class="btn btn-secondary" id="setup-finish-later">Finish later</button>
			<nav class="setup-progress" aria-label="Setup progress">
				<ol class="setup-chapters">
<?php foreach (SetupSteps::chapters($steps, (string)$current_key) as $setup_chapter) {
	$setup_chapter_past = !$setup_chapter['current'] && $setup_chapter['reached'] === $setup_chapter['total']; ?>
					<li class="<?php echo $setup_chapter['current'] ? 'is-current' : ($setup_chapter_past ? 'is-past' : ''); ?>"<?php echo $setup_chapter['current'] ? ' aria-current="step"' : ''; ?>>
						<progress max="<?php echo (int)$setup_chapter['total']; ?>" value="<?php echo (int)$setup_chapter['reached']; ?>" aria-label="<?php echo htmlspecialchars($setup_chapter['name']); ?>"></progress>
						<?php echo htmlspecialchars($setup_chapter['name']); ?>
					</li>
<?php } ?>
				</ol>
			</nav>
		</header>

		<main class="setup-card">
<?php echo $page->render_messages(); ?>
<?php if (!empty($page_vars['error'])) { ?>
			<div class="jy-alert jy-alert-error"><?php echo htmlspecialchars($page_vars['error']); ?></div>
<?php } ?>

<?php if ($current_key === 'done') { ?>
<?php
	// "You're set up" is true only when every step is: a wizard skipped
	// through ends by saying what is still to do.
	$setup_unfinished = 0;
	foreach ($steps as $s) {
		if ($statuses[$s['key']] !== SetupSteps::STATUS_GREEN) { $setup_unfinished++; }
	}
?>
			<h1><?php echo $setup_unfinished === 0 ? "You're set up" : 'You can finish the rest later'; ?></h1>
			<p class="setup-copy"><?php if ($setup_unfinished > 0) { echo $setup_unfinished === 1 ? 'One thing is not set up yet. ' : $setup_unfinished . ' things are not set up yet. '; } ?>Here is where everything stands. Each item links to its permanent home — that is where these controls live from now on.</p>
<?php if (!empty($page_vars['heartbeat_warning'])) { ?>
			<div class="jy-alert jy-alert-error"><?php echo htmlspecialchars($page_vars['heartbeat_warning']); ?></div>
<?php } ?>
			<ul class="setup-checklist">
<?php foreach ($steps as $s) { $st = $statuses[$s['key']]; ?>
				<li>
					<span class="setup-dot <?php echo htmlspecialchars($st); ?>"></span>
					<span><?php echo htmlspecialchars($s['title']); ?><?php if (!empty($declined[$s['key']])) { ?> <span class="jy-muted">— not set up, by your choice</span><?php } ?></span>
<?php if (!empty($s['home_url'])) { ?>
					<a class="setup-home" href="<?php echo htmlspecialchars($s['home_url']); ?>"><?php
						// "Manage" belongs to a thing that exists; a declined
						// step's thing does not.
						if (!empty($declined[$s['key']])) { echo 'Set up'; }
						elseif ($st === SetupSteps::STATUS_GREEN) { echo 'Manage'; }
						else { echo 'Finish'; }
					?></a>
<?php } ?>
				</li>
<?php } ?>
			</ul>
			<div class="setup-nav">
				<span></span>
				<form method="POST" action="/setup">
					<input type="hidden" name="action" value="leave">
					<button type="submit" class="btn btn-primary">Go to your site</button>
				</form>
			</div>
<?php } elseif ($current_step !== null) { ?>
			<h1><?php echo htmlspecialchars($current_step['title']); ?></h1>
<?php $setup_step_copy = SetupSteps::copyFor($current_step, $viewer); ?>
<?php if ($setup_step_copy !== '') { ?>
			<p class="setup-copy"><?php echo htmlspecialchars($setup_step_copy); ?></p>
<?php } ?>

<?php
		$was_declined = !empty($declined[$current_key]);
		$is_green = ($statuses[$current_key] === SetupSteps::STATUS_GREEN && !$was_declined);
		if ($is_green) {
?>
			<div class="setup-done-row">
				<span class="setup-dot green"></span>
				<span>Already done — nothing needed here.</span>
			</div>
<?php
		}
		if (!$is_green || !empty($current_step['render_when_done'])) {
			if ($was_declined) {
?>
			<div class="jy-callout jy-callout-info">
				<div class="jy-callout-title">You chose not to set this up</div>
				<p>The wizard will stop asking. You can change your mind here or at <a href="<?php echo htmlspecialchars($current_step['home_url'] ?? '/profile'); ?>">its permanent home</a> whenever you like.</p>
			</div>
<?php
			}
			$render_file = $current_step['render_file'] ?? '';
			$render_path = $render_file !== '' ? PathHelper::getIncludePath($render_file) : '';
			if ($render_path !== '' && file_exists($render_path)) {
				$step = $current_step;
				include($render_path);
				// The step's script, when it has one: assets/js/setup/{step}.js
				// (the partials write no inline script).
				// Keyed by the step file's own place: a core step
				// (includes/setup_steps/x.php) has assets/js/setup/x.js, a
				// plugin's (plugins/p/...) has plugins/p/assets/js/setup/x.js,
				// so a plugin step named like a core one never loads core's.
				$step_base = basename($render_file, '.php') . '.js';
				$step_js = preg_match('#^plugins/([a-z0-9_]+)/#', $render_file, $pm)
					? 'plugins/' . $pm[1] . '/assets/js/setup/' . $step_base
					: 'assets/js/setup/' . $step_base;
				$step_js_path = PathHelper::getIncludePath($step_js);
				if (is_string($step_js_path) && is_file($step_js_path)) {
					echo '<script defer src="/' . htmlspecialchars($step_js) . '?v=' . filemtime($step_js_path) . '"></script>';
				}
			} else {
?>
			<p class="jy-muted">This step's controls are not available.</p>
<?php
			}
		}
?>
			<div class="setup-nav">
<?php if ($current_index > 0) { ?>
				<a class="setup-skip" href="/setup?step=<?php echo urlencode($steps[$current_index - 1]['key']); ?>">&larr; Back</a>
<?php } else { ?>
				<span></span>
<?php } ?>
<?php if ($statuses[$current_key] === SetupSteps::STATUS_GREEN) { ?>
				<a class="btn btn-primary" href="/setup?step=<?php echo urlencode($next_key); ?>">Continue &rarr;</a>
<?php } else { ?>
				<a class="setup-skip" href="/setup?step=<?php echo urlencode($next_key); ?>">Skip for now &rarr;</a>
<?php } ?>
			</div>
<?php } ?>
		</main>
<?php
	// Help with this step, asked with the step as context, under the card.
	if ($current_key !== 'done' && $current_step !== null) {
		$page->render_support_help_slot('div', 'setup-help', 'setup:' . $current_key, 'Ask for help with this step');
	}
?>
	</div>

	<dialog id="setup-dismiss">
		<h3>Finish later?</h3>
<?php if ($outstanding) { ?>
		<p>Here is what is not set up yet:</p>
		<ul>
<?php foreach ($outstanding as $line) { ?>
			<li><?php echo htmlspecialchars($line); ?></li>
<?php } ?>
		</ul>
<?php } else { ?>
		<p>Everything in your list is done — you can leave any time.</p>
<?php } ?>
		<form method="POST" action="/setup">
			<input type="hidden" name="action" value="dismiss">
			<label class="jy-check">
				<input type="checkbox" name="understand" value="1" required>
				I understand — the "Finish setup" reminder goes away, and I can come back any time at /setup.
			</label>
			<div class="setup-dialog-actions">
				<button type="button" class="btn btn-secondary" id="setup-dismiss-cancel">Keep going</button>
				<button type="submit" class="btn btn-primary">Finish later</button>
			</div>
		</form>
	</dialog>

	<script defer src="/assets/js/setup/setup.js?v=<?php echo @filemtime(PathHelper::getIncludePath('assets/js/setup/setup.js')) ?: '1'; ?>"></script>
</div>
<?php
	$page->public_footer(['header_only' => true]);
?>
