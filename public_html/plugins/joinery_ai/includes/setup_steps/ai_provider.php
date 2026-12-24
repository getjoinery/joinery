<?php
/**
 * Setup wizard step: AI assistant (specs/setup_wizard.md § Step 7).
 * Own-machine first. Writes the plugin's declared settings through the wizard's
 * generic step_settings_save handler; the Test button calls
 * joinery_ai/test_connection, which probes whatever endpoint this install would
 * actually reach for.
 * Included by views/setup.php with $page, $settings, $next_key and $is_green in scope.
 *
 * @version 1.15 - the cloud choice is two: Private cloud providers (Trustedrouter with a key of the owner's, recommended,
 *                 Fireworks and Venice) and Other cloud providers (the rest; one whose endpoint is graded cloud says not recommended)
 * @version 1.14 - one choice for a model the owner runs, A computer of mine: its screen asks this site's server what is
 *                 already listening (AiLocalDetect), keeps the address field, and offers Joinery Local AI when nothing answered
 * @version 1.13 - one question a screen: where the assistant runs (rows), then that choice's fields, one main button in
 *                 the wizard's bar; the free credit a site holds is the first choice, Free tokens through Trustedrouter
 *                 (beta tester's mockup, owner 2026-12-13)
 * @version 1.12 - a Mac or a Windows PC (a download button for each)
 * @version 1.11 - the download button for Joinery Local AI
 * @version 1.10
 * @changelog 1.10 - a third choice: a Mac of mine, paired through Joinery Local AI
 * @version 1.9
 * @changelog 1.9 - follows the settings regroup: model, own_machine and cloud boxes
 * @version 1.8
 * @changelog 1.8 - Venice is a cloud provider choice
 * @version 1.7
 * @changelog 1.7 - drawn once the step is done too (render_when_done); the Not now button shows only while it is not
 * @version 1.7
 * @changelog 1.7 - no Model names field: the server is asked what it serves (AiLocalModels) and the step lists
 *                  what it reported; the address is pre-filled only until the step is first saved, so clearing
 *                  it turns local models off (specs/joinery_ai_local_model_autodetect.md)
 * @changelog 1.6 - a site whose hosting includes AI credit is asked its privacy level first, each level with its
 *                  one-sentence guarantee from ai_endpoints.json (specs/implemented/hosted_ai_credit.md)
 * @version 1.5
 * @changelog 1.5 - on a server that cannot run a model (hosted, or under 4 GB) with nothing set up, neither choice is
 *                  pre-selected, and own-machine says it means another machine (walkthrough Q26)
 * @changelog 1.4 - the key fields toggle alone; a stored key is a locked field with Reset, not a field plus a Clear box
 * @changelog 1.3 - the choice radio and provider select are FormWriter fields
 *                  driving visibility_rules, and the declared settings render
 *                  through SettingsFieldRenderer; the hand-rolled markup and
 *                  toggle script are gone
 * @changelog 1.2 - Test button extracted to the shared test_connection_button.php partial (also mounted on Plugin Settings)
 */

$setup_ai_local_url = (string)$settings->get_setting('joinery_ai_local_base_url');
// Own machine is set up when the server at the address has reported models.
$setup_ai_local_ready = AiLocalModels::hasModels();
// The cloud providers a key can be typed for, in two groups. Private: the ones
// that send text only where no copy is kept. Other: every other one in the
// catalog; an endpoint graded cloud (a general cloud service on ordinary
// commercial terms) is marked not recommended.
$setup_ai_private = array(
	'trustedrouter' => 'Trustedrouter (recommended)',
	'fireworks'     => 'Fireworks',
	'venice'        => 'Venice',
);
$setup_ai_other = array();
$setup_ai_key_setting = array();
foreach (AiEndpointRegistry::endpoints() as $setup_ai_key => $setup_ai_endpoint) {
	$setup_ai_name = (string)($setup_ai_endpoint['api_key_setting'] ?? '');
	if ($setup_ai_name === '' || $setup_ai_key === 'hosted') {
		continue; // no key to type: own hardware, or the credit a site's hosting includes
	}
	$setup_ai_key_setting[$setup_ai_key] = $setup_ai_name;
	if (!isset($setup_ai_private[$setup_ai_key])) {
		$setup_ai_other[$setup_ai_key] = (string)$setup_ai_endpoint['label']
			. ((string)$setup_ai_endpoint['trust'] === 'cloud' ? ' (not recommended)' : '');
	}
}
$setup_ai_private = array_intersect_key($setup_ai_private, $setup_ai_key_setting);
$setup_ai_has = array();
foreach ($setup_ai_key_setting as $setup_ai_key => $setup_ai_name) {
	$setup_ai_has[$setup_ai_key] = (string)$settings->get_setting($setup_ai_name) !== '';
}
// Each group's select opens on a provider whose key is already there.
$setup_ai_first_with_key = function (array $group) use ($setup_ai_has): string {
	foreach ($group as $key => $label) {
		if (!empty($setup_ai_has[$key])) return (string)$key;
	}
	return (string)array_key_first($group);
};
$setup_ai_has_private = (bool)array_filter(array_intersect_key($setup_ai_has, $setup_ai_private));
$setup_ai_has_other = (bool)array_filter(array_intersect_key($setup_ai_has, $setup_ai_other));

// There is no "active provider" to remember: every configured endpoint is
// available at once, and what a piece of work runs on is decided from what it
// needs. So the radio is only about which fields to show, and it opens on
// whatever this install has actually set up - own-machine first.
$setup_ai_choice = $setup_ai_local_ready ? 'local' : ($setup_ai_has_private ? 'private' : ($setup_ai_has_other ? 'other' : 'local'));
// Computers already paired through Joinery Local AI.
$setup_ai_paired = class_exists('MultiAiHost') ? count(new MultiAiHost(array('deleted' => false))) : 0;
if ($setup_ai_paired > 0) {
	$setup_ai_choice = 'local';
}

// Where a model cannot run on this server (a site we host, or one with under
// 4 GB of memory) and nothing is set up yet, neither choice is picked: an
// own-machine choice already selected, with this server's own address in it,
// reads as something that is there.
$setup_ai_mem_kb = (preg_match('/^MemTotal:\s+(\d+)/m', (string)@file_get_contents('/proc/meminfo'), $setup_ai_m)) ? (int)$setup_ai_m[1] : 0;
$setup_ai_small = HostedPlanNotice::hostedHere() || ($setup_ai_mem_kb > 0 && $setup_ai_mem_kb < 4 * 1024 * 1024);
$setup_ai_nothing_set = !$setup_ai_local_ready && !$setup_ai_has_private && !$setup_ai_has_other;
if ($setup_ai_small && $setup_ai_nothing_set && $setup_ai_paired === 0) {
	$setup_ai_choice = '';
}
?>

<?php if (!empty($_GET['saved'])) { ?>
	<div class="jy-alert jy-alert-info">Saved. Press "Test it" to prove the assistant answers.</div>
<?php } ?>

<?php
// Free AI credit that came with the site (the hosted key is held): the first
// choice, with nothing to set up. Its one question, how private its requests
// are, is its own form below, so saving it touches no other field. The levels
// are the catalog's; their names and guarantees are the setting's declaration.
$setup_ai_hosted = (string)$settings->get_setting('joinery_ai_hosted_api_key') !== '';
$setup_ai_levels = $setup_ai_hosted ? AiEndpointRegistry::privacyLevels('hosted') : array();
if ($setup_ai_levels && ($setup_ai_nothing_set || $setup_ai_choice === '')) {
	$setup_ai_choice = 'hosted';
}
$setup_ai_panels = array_merge($setup_ai_levels ? array('setup-ai-hosted') : array(), array('setup-ai-local', 'setup-ai-private', 'setup-ai-other'));
$setup_ai_rule = function (string $show) use ($setup_ai_panels): array {
	return array('show' => array($show), 'hide' => array_values(array_diff($setup_ai_panels, array($show))));
};
// One question a screen (assets/js/setup/ai_provider.js draws the screens over
// these forms): where the assistant runs, then that choice's own fields. Opens
// on the fields when this render answers a save.
echo '<div class="setup-flow" data-ai-flow data-start="'
	. ((!empty($_GET['saved']) || ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') ? '2' : '1') . '">';
?>

<?php
$setup_ai_form = $page->getFormWriter('setup-ai', array('action' => '/setup', 'method' => 'POST'));
$setup_ai_form->begin_form();
$setup_ai_form->hiddeninput('action', '', array('value' => 'step_settings_save'));
$setup_ai_form->hiddeninput('step', '', array('value' => 'ai_provider'));
$setup_ai_form->hiddeninput('step_key', '', array('value' => 'ai_provider'));
?>
	<fieldset class="jy-fieldset">
<?php
// The radio and the provider select are page furniture, not settings — they
// only decide which declared fields are visible.
echo $setup_ai_form->radioinput('ai_choice', '', array(
	'options' => ($setup_ai_levels ? array('hosted' => 'Free tokens through Trustedrouter') : array()) + array(
		'local' => 'A computer of mine',
		'private' => 'Private cloud providers',
		'other'   => 'Other cloud providers',
	),
	'descriptions' => array(
		'hosted' => 'Free tokens every month with a privacy first provider. No setup required',
		'local' => 'A model running on this server or on a computer you own. We look for one that is already running; if there is none, Joinery Local AI sets one up.',
		'private' => 'Companies that keep no copy of your text. Bring an API key.',
		'other'   => 'Every other company. Bring an API key.',
	),
	'value' => $setup_ai_choice,
	'visibility_rules' => array(
		'hosted' => $setup_ai_rule('setup-ai-hosted'),
		'local'  => $setup_ai_rule('setup-ai-local'),
		'private' => $setup_ai_rule('setup-ai-private'),
		'other'   => $setup_ai_rule('setup-ai-other'),
	),
));
?>
		<div id="setup-ai-local" style="margin-left:24px;<?php echo $setup_ai_choice === 'local' ? '' : 'display:none'; ?>"><?php // jy-allow-style: initial visibility is server-computed ?>
<?php
// The address a new install starts with is a guess at where a server would be.
// Until the step is first saved it is left out of the field: the look below
// fills in what actually answered, and an empty address saves as no local server.
$setup_ai_local_shown = (!$setup_ai_local_ready && !SetupSteps::hasDecision('ai_provider', NULL)
	&& $setup_ai_local_url === AiLocalDetect::urlFor(11434)) ? '' : $setup_ai_local_url;
?>
			<?php // What is already listening on this site's server: asked when this screen opens (assets/js/setup/ai_provider.js). ?>
			<div data-ai-detect>
				<p class="jy-muted" data-ai-detect-status></p>
				<div data-ai-detect-list></div>
			</div>
<?php
SettingsFieldRenderer::renderGroup($setup_ai_form, 'own_machine', array(
	'source' => 'joinery_ai',
	'only' => array('joinery_ai_local_base_url'),
	'values' => array('joinery_ai_local_base_url' => $setup_ai_local_shown),
));
$setup_ai_found = array_keys(AiLocalModels::models());
if ($setup_ai_found) {
	echo '<p class="jy-muted">Found ' . count($setup_ai_found) . ' model' . (count($setup_ai_found) === 1 ? '' : 's')
		. ' at this address: ' . htmlspecialchars(implode(', ', $setup_ai_found)) . '. '
		. 'Everything it lists is treated as running on your hardware, except names known to run only '
		. 'in a company\'s cloud. New models there appear here within a minute.</p>';
} elseif ($setup_ai_local_shown !== '') {
	echo '<p class="jy-muted">No answer from this address yet. Its models appear here within a minute of it answering; '
		. 'press "Test it" to ask now.</p>';
}
if ($setup_ai_paired > 0) {
	echo '<p>' . $setup_ai_paired . ' computer' . ($setup_ai_paired === 1 ? ' is' : 's are')
		. ' paired with this site through Joinery Local AI: <a href="/admin/joinery_ai/computers">Your Computers</a>.</p>';
}
?>
			<?php // Shown when nothing answered and no model or paired computer is there already: the app that sets one up. ?>
			<div class="d-none jy-mt-3" data-ai-detect-apps<?php echo ($setup_ai_local_ready || $setup_ai_paired > 0) ? ' data-not-needed' : ''; ?>>
				<h4>Set one up with Joinery Local AI</h4>
				<p>Joinery has apps you can download that set up local AI for you. Pick your computer below.</p>
				<?php echo AiHostProfiles::downloadHtml(true); ?>
				<p class="jy-muted">Once it is installed, its window opens. Press <em>Pair with your site</em> and enter
				<strong><?php echo htmlspecialchars((string)($_SERVER['HTTP_HOST'] ?? 'this site\'s address')); ?></strong>. It does the rest.</p>
			</div>
		</div>

<?php
// One panel a group: a provider select that shows that provider's own fields.
// Trustedrouter has a second field, how private its requests are.
$setup_ai_fields_of = function (string $key) use ($setup_ai_key_setting): array {
	$privacy = (string)(AiEndpointRegistry::endpoint($key)['privacy_setting'] ?? '');
	return array_merge(array($setup_ai_key_setting[$key]), $privacy !== '' ? array($privacy) : array());
};
foreach (array('private' => $setup_ai_private, 'other' => $setup_ai_other) as $setup_ai_group => $setup_ai_providers) {
	if (!$setup_ai_providers) { continue; }
	echo '<div id="setup-ai-' . $setup_ai_group . '" style="margin-left:24px;' . ($setup_ai_choice === $setup_ai_group ? '' : 'display:none') . '">'; // jy-allow-style: initial visibility is server-computed
	$setup_ai_group_fields = array();
	foreach ($setup_ai_providers as $setup_ai_key => $setup_ai_label) {
		$setup_ai_group_fields[$setup_ai_key] = $setup_ai_fields_of((string)$setup_ai_key);
	}
	$setup_ai_all_fields = array_merge(...array_values($setup_ai_group_fields));
	$setup_ai_rules = array();
	foreach ($setup_ai_group_fields as $setup_ai_key => $setup_ai_fields) {
		$setup_ai_rules[$setup_ai_key] = array('show' => $setup_ai_fields, 'hide' => array_values(array_diff($setup_ai_all_fields, $setup_ai_fields)));
	}
	echo $setup_ai_form->dropinput('ai_' . $setup_ai_group . '_provider', 'Provider', array(
		'options' => $setup_ai_providers,
		'value' => $setup_ai_first_with_key($setup_ai_providers),
		'visibility_rules' => $setup_ai_rules,
	));
	$setup_ai_privacy_values = array();
	foreach ($setup_ai_providers as $setup_ai_key => $setup_ai_label) {
		$setup_ai_level = AiEndpointRegistry::privacyLevel((string)$setup_ai_key);
		if ($setup_ai_level !== null) {
			$setup_ai_privacy_values[(string)AiEndpointRegistry::endpoint((string)$setup_ai_key)['privacy_setting']] = $setup_ai_level['key'];
		}
	}
	SettingsFieldRenderer::renderGroup($setup_ai_form, 'cloud', array(
		'source' => 'joinery_ai',
		'only' => $setup_ai_all_fields,
		'values' => $setup_ai_privacy_values,
	));
	echo '</div>';
}
?>
	</fieldset>
	<div class="jy-mt-2" data-ai-flow-save>
		<?php echo $setup_ai_form->submitbutton('btn_ai_save', 'Save', array('class' => 'btn btn-primary')); ?>
	</div>
<?php
$setup_ai_form->end_form();

// The free credit's own panel and form (forms never nest, so it sits after
// the main form; the choice above shows and hides it).
if ($setup_ai_levels) {
	$setup_ai_level = AiEndpointRegistry::privacyLevel('hosted');
	$setup_ai_privacy_form = $page->getFormWriter('setup-ai-privacy', array('action' => '/setup', 'method' => 'POST'));
	echo '<div id="setup-ai-hosted"' . ($setup_ai_choice === 'hosted' ? '' : ' style="display:none"') . '>'; // jy-allow-style: initial visibility is server-computed
	$setup_ai_privacy_form->begin_form();
	$setup_ai_privacy_form->hiddeninput('action', '', array('value' => 'step_settings_save'));
	$setup_ai_privacy_form->hiddeninput('step', '', array('value' => 'ai_provider'));
	$setup_ai_privacy_form->hiddeninput('step_key', '', array('value' => 'ai_provider'));
	echo '<p>The assistant is ready to use with nothing to set up. Choose how private its requests are; you can change this later on the Joinery AI settings page.</p>';
	// Drawn by SettingsFieldRenderer from the setting's declaration, which
	// holds each level's name and the sentence on what it guarantees.
	SettingsFieldRenderer::renderGroup($setup_ai_privacy_form, 'model', array(
		'source' => 'joinery_ai',
		'only' => array('joinery_ai_hosted_privacy'),
		'values' => array('joinery_ai_hosted_privacy' => $setup_ai_level !== null ? $setup_ai_level['key'] : ''),
	));
	echo '<div class="jy-mt-2">' . $setup_ai_privacy_form->submitbutton('btn_ai_privacy_save', 'Save', array('class' => 'btn btn-primary')) . '</div>';
	$setup_ai_privacy_form->end_form();
	echo '</div>';
}
?>

	<div class="jy-mt-2" data-ai-flow-test>
<?php require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/test_connection_button.php')); ?>
	</div>

<?php if (empty($is_green)) { // a finished step has nothing to decline ?>
	<form method="POST" action="/setup" class="jy-mt-3" data-ai-flow-decline>
		<input type="hidden" name="action" value="decline_step">
		<input type="hidden" name="step_key" value="ai_provider">
		<button type="submit" class="btn btn-secondary">Not now — everything works without it</button>
	</form>
<?php } ?>
</div>
