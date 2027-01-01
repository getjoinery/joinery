<?php
/** @joinery-admin class=config */
/**
 * Joinery AI - Your Computers
 * URL: /admin/joinery_ai/computers
 *
 * Two lists, each with Add a computer in its header: a popup, opened by
 * computers.js or by the link's own address. On screen both are adding; pairing
 * is what the first one does underneath.
 *
 * Computers that run AI do this site's AI work (the Joinery Local AI app on a
 * Mac or a Windows PC). Each row says what the computer is, what it serves, and when
 * it last checked in; Remove revokes its credential. A computer's own model is
 * always offered; any other model it serves is offered only when ticked here.
 * Computers that use AI each have an address (AiUse) a program on them takes,
 * shown once; Remove ends it. An app before 0.2.18 opens the page with ?add for
 * that. The address a newer one shows by itself is in the same list, named after
 * the computer it came from.
 *
 * The app sends the admin here with ?code= to approve it; the popup shows what
 * is asking and adds it (plugins/joinery_ai/assets/js/computers.js,
 * joinery_ai/ai_host_link_approve).
 *
 * The page opens at 8, which is also who may add a computer that uses AI. A
 * computer that runs AI is sent what people here ask it, so changing the first
 * list needs keys:write, as the AI's own address and key do.
 *
 * A computer says when a newer version of its Ollama or of its app is out;
 * Update has it do the first, and the second is done at the computer.
 *
 * Under the second list a line says whether programs can search the web through
 * this site (WebSearch::offered()).
 *
 * @version 1.5.1 - no name is taken from the address; says what an added computer is sent
 * @version 1.5.0 - lists the address each computer's app shows, and says that it is there to copy
 * @version 1.4.0 - says whether programs can search the web, with a link to the setting
 * @version 1.3.0 - what a computer could update, with Update for its Ollama
 * @version 1.2.0 - adding, offering and removing a computer that runs AI need the level that may change keys
 * @version 1.1.1 - both Add a computer buttons in the table headers; a person reads add, never pair
 * @version 1.1.0 - Computers that use AI: Add a computer, its address, Remove
 * @version 1.0.8 - the empty list names the app's own button
 * @version 1.0.7 - the pairing form is a popup behind a Pair a computer button, opened by itself when the app sends a code
 * @version 1.0.6 - after a pairing the page is the list, with the computer in it and a line saying so
 * @version 1.0.5 - a computer's other models, each offered on this site only when ticked; Working for another site
 * @version 1.0.4 - table cells are text or Markup for the escaping row helper
 * @version 1.0.3 - a Windows PC beside a Mac: the requirements for both, the graphics card in its row
 * @version 1.0.3 - a computer whose model cannot do everything says what
 * @version 1.0.2 - the download button (AiHostProfiles::downloadHtml)
 * @version 1.0.1 - a name typed before the confirmation step is kept
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_remove_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_offer_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_update_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_use_remove_logic.php'));

$session = SessionControl::get_instance();
$settings = Globalvars::get_instance();

$may_add = Access::permits('keys:write', $session);
$add_level = Access::level('keys:write');
$add_note = 'Computers that run this site\'s AI are changed by level ' . $add_level . ' (' . Access::levelName($add_level) . ').';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', array('remove', 'offer', 'update'), true)
		&& !Access::decide('keys:write', $session)) {
	$session->save_message(new DisplayMessage($add_note, 'Nothing was changed', NULL, DisplayMessage::MESSAGE_ERROR));
	header('Location: /admin/joinery_ai/computers');
	exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove') {
	$result = ai_host_remove_logic(array('host_id' => (int)($_POST['host_id'] ?? 0)));
	$session->save_message($result->error
		? new DisplayMessage($result->error, 'Not removed', NULL, DisplayMessage::MESSAGE_ERROR)
		: new DisplayMessage('It can no longer reach this site.', 'Computer removed', NULL, DisplayMessage::MESSAGE_ANNOUNCEMENT));
	header('Location: /admin/joinery_ai/computers');
	exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'offer') {
	$result = ai_host_offer_logic(array('host_id' => (int)($_POST['host_id'] ?? 0),
		'models' => is_array($_POST['offer'] ?? null) ? $_POST['offer'] : array()));
	$session->save_message($result->error
		? new DisplayMessage($result->error, 'Not saved', NULL, DisplayMessage::MESSAGE_ERROR)
		: new DisplayMessage('This site offers the models ticked.', 'Models saved', NULL, DisplayMessage::MESSAGE_ANNOUNCEMENT));
	header('Location: /admin/joinery_ai/computers');
	exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
	$result = ai_host_update_logic(array('host_id' => (int)($_POST['host_id'] ?? 0), 'version' => (string)($_POST['version'] ?? '')));
	$session->save_message($result->error
		? new DisplayMessage($result->error, 'Not updated', NULL, DisplayMessage::MESSAGE_ERROR)
		: new DisplayMessage('It starts within a few seconds, and goes on answering while it downloads. If the new version does not work there, it keeps the one it has.',
			'The computer was told to update', NULL, DisplayMessage::MESSAGE_ANNOUNCEMENT));
	header('Location: /admin/joinery_ai/computers');
	exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_user') {
	$result = ai_use_remove_logic(array('credential_id' => (int)($_POST['credential_id'] ?? 0)));
	$session->save_message($result->error
		? new DisplayMessage($result->error, 'Not removed', NULL, DisplayMessage::MESSAGE_ERROR)
		: new DisplayMessage('The address no longer works.', 'Removed', NULL, DisplayMessage::MESSAGE_ANNOUNCEMENT));
	header('Location: /admin/joinery_ai/computers');
	exit;
}

$enabled = (string)$settings->get_setting('joinery_ai_paired_hosts_enabled') === '1';
$code = substr(preg_replace('/[^A-Za-z0-9\-]/', '', is_string($_GET['code'] ?? null) ? $_GET['code'] : ''), 0, 16);
$stale_minutes = (int)$settings->get_setting('joinery_ai_paired_host_stale_minutes') ?: 10;

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'joinery-ai-computers',
	'page_title'     => 'Your Computers',
	'readable_title' => 'Your Computers',
	'breadcrumbs'    => array('Joinery AI' => '/admin/joinery_ai', 'Your Computers' => ''),
	'session'        => $session,
));

echo '<p>A computer of your own can run this site\'s AI. Install <strong>Joinery Local AI</strong> on '
	. 'a Mac or a Windows PC, and it downloads a model sized for that computer, connects to this site and keeps itself running. '
	. 'Requests reach it through this site, and nothing goes to an AI company. '
	. 'Programs on your other computers can use it too, from anywhere: the app shows the address to paste into them.</p>';
echo AiHostProfiles::downloadHtml();

if (!$enabled) {
	echo '<div class="jy-alert jy-alert-info">Computers of your own are switched off on this site. Turn on '
		. '<em>Allow computers running Joinery Local AI</em> in <a href="/admin/admin_settings_plugins?plugin=joinery_ai">Joinery AI settings</a>.</div>';
}

// The address names the row alone: what is said of it comes from the row.
$added = $enabled && $code === '' && is_string($_GET['added'] ?? null) && ctype_digit($_GET['added'])
	? (new MultiAiHost(array('aih_ai_host_id' => (int)$_GET['added'], 'deleted' => false)))->first() : null;
if ($added) {
	echo Markup::format('<div class="jy-alert jy-alert-success" role="status">%s was added. The app picks this up in a few seconds, then downloads its model if it does not have it yet.</div>',
		(string)$added->get('aih_name'));
}

// The code form lives in a popup: Add a computer opens it, and so does arriving
// from the app with ?code=. assets/js/computers.js moves this box into it.
$in_app = Markup::format('In Joinery Local AI on that computer, press <em>Use it from anywhere…</em> and enter <strong>%s</strong>.',
	(string)($_SERVER['HTTP_HOST'] ?? 'the address of this site'));
if ($enabled && $may_add) {
	echo '<div id="aihPairBox" hidden>';
	echo '<h3>Add a computer</h3>';
	if ($code === '') echo '<p class="jy-muted">' . $in_app . ' It then shows a code.</p>';
	echo '<p><strong>Add only a computer of your own, with the app open in front of you.</strong> It is sent what people here ask the AI '
		. 'and what the AI reads for them, email and files included. If an email, a message or a call brought you here, press <em>Not mine, refuse</em>.</p>';
	echo '<div id="aihAlert" class="jy-alert" role="status" hidden></div>';
	echo '<dl id="aihDetails" hidden><dt>Computer</dt><dd id="aihName"></dd><dt>Asked from</dt><dd id="aihIp"></dd></dl>';
	$formwriter = $page->getFormWriter('aih_pair', array('action' => '/admin/joinery_ai/computers'));
	$formwriter->begin_form();
	$formwriter->textinput('code', 'Code the app shows', array('required' => true, 'value' => $code,
		'helptext' => 'Check that it matches the code in the Joinery Local AI window.'));
	$formwriter->textinput('name', 'Name for this computer', array('maxlength' => 64,
		'helptext' => 'Shown in this list. Leave it empty to keep the name the computer gave.'));
	$formwriter->submitbutton('btn_pair', 'Add this computer');
	echo ' <button type="button" id="aihDeny" class="btn btn-secondary">Not mine, refuse</button>';
	$formwriter->end_form();
	echo '</div>';
}

$hosts = new MultiAiHost(array('deleted' => false), array('aih_create_time' => 'ASC'));
$page->tableheader(array('Computer', 'State', 'Model', 'Last checked in', 'Actions'),
	array('title' => 'Computers that run AI (' . count($hosts) . ')',
		'altlinks' => $enabled && $may_add ? array('Add a computer' => '/admin/joinery_ai/computers?code') : array()));
if ($enabled && !$may_add) {
	echo Markup::format('<tr><td colspan="5" class="jy-muted">%s</td></tr>', $add_note);
}

foreach ($hosts as $host) {
	$age = $host->secondsSincePoll();
	$live = $host->credentialLive();
	$fresh = $age !== null && $age <= $stale_minutes * 60;

	$gpu = trim((string)$host->get('aih_gpu'));
	if ($gpu === '' && $host->get('aih_gpu_memory_gb')) $gpu = 'graphics card';
	$hw = array_filter(array((string)$host->get('aih_chip'),
		$host->get('aih_memory_gb') ? (int)$host->get('aih_memory_gb') . ' GB' : '',
		$gpu !== '' ? $gpu . ($host->get('aih_gpu_memory_gb') ? ' (' . (int)$host->get('aih_gpu_memory_gb') . ' GB)' : '') : ''));
	$cell = Markup::format('<strong>%s</strong>', (string)$host->get('aih_name'));
	if ($hw) $cell = Markup::format('%s<br><small class="text-muted">%s</small>', $cell, implode(', ', $hw));
	$row = array($cell);

	if (!$live) {
		$state = 'Removed elsewhere (its credential was revoked)';
	} elseif ($age === null) {
		$state = 'Added, waiting for it to check in';
	} elseif (!$fresh) {
		$state = 'Not checking in (asleep, off or offline)';
	} else {
		$state = array(AiHost::STATE_READY => 'Ready', AiHost::STATE_PREPARING => 'Getting ready',
			AiHost::STATE_PROBLEM => 'Needs attention')[(string)$host->get('aih_state')] ?? 'Getting ready';
	}
	$state = array($state);
	$detail = (string)$host->get('aih_state_detail');
	if ($live && $fresh && $detail !== '') $state[] = Markup::format('<small>%s</small>', $detail);
	if ($live && $fresh && $host->busy() && !AiHostJob::hostBusy((int)$host->key)) {
		$state[] = Markup::of('<small class="text-muted">Working for another site.</small>');
	}
	if ($live && $fresh && $host->get('aih_on_ac') === false) {
		$state[] = Markup::of('<small class="text-muted">On battery: it may sleep.</small>');
	}
	foreach ($live && $fresh ? $host->updates() : array() as $name => $u) {
		$what = AiHost::UPDATE_NAMES[$name] . ' ' . $u['version'];
		$asked = $name === 'ollama' && (string)$host->get('aih_update_asked') === $u['version'];
		$state[] = Markup::format('<small>%s</small>', $asked || $u['state'] === 'updating' ? 'Updating to ' . $what . '.'
			: ($u['state'] === 'undone' ? $what . ' did not work there, so it kept the one it had.'
			: ($u['state'] === 'failed' ? $what . ' could not be installed.' : $what . ' is ready.')
				. ($name === 'app' ? ' Update it on that computer.' : '')));
		if ($name === 'ollama' && !$asked && $host->ollamaOnOffer() !== null) {
			$state[] = Markup::of(AdminPage::action_button('Update', '/admin/joinery_ai/computers', array(
				'hidden'   => array('action' => 'update', 'host_id' => (int)$host->key, 'version' => $u['version']),
				'requires' => 'keys:write',
				'class'    => 'btn btn-secondary btn-sm',
			)));
		}
	}
	$row[] = Markup::join($state, Markup::of('<br>'));

	$own = $host->ownModel();
	$cannot = AiHostProfiles::cannot((string)$host->get('aih_profile'));
	$extras = array_values(array_diff(array_column($host->models(), 'id'), array($own)));
	if ($own === null) {
		$row[] = Markup::of('<em class="text-muted">none yet</em>');
	} elseif (!$extras) {
		$row[] = $own;
	} elseif (!$may_add) {
		$row[] = implode(', ', array_merge(array($own), array_intersect($extras, $host->offeredModels())));
	} else {
		// Its own model is always offered; the others only when ticked.
		ob_start();
		$fw = $page->getFormWriter('aih_offer_' . (int)$host->key, array('action' => '/admin/joinery_ai/computers'));
		$fw->begin_form();
		$fw->hiddeninput('action', array('value' => 'offer'));
		$fw->hiddeninput('host_id', array('value' => (int)$host->key));
		$fw->checkboxList('offer', 'Other models it serves, offered on this site when ticked', array(
			'options' => array_combine($extras, $extras),
			'checked' => array_values(array_intersect($extras, $host->offeredModels())),
		));
		$fw->submitbutton('btn_offer', 'Save');
		$fw->end_form();
		$row[] = Markup::join(array($own, Markup::of(ob_get_clean())), Markup::of('<br>'));
	}
	if ($own !== null && $cannot !== null) {
		$row[] = Markup::format('%s<br><small class="text-muted">Too small to %s.</small>', array_pop($row), $cannot);
	}
	$row[] = $age === null ? 'never' : $host->get_local('aih_last_poll_time', 'M j, Y g:i A');
	$row[] = Markup::of(AdminPage::action_button('Remove', '/admin/joinery_ai/computers', array(
		'hidden'        => array('action' => 'remove', 'host_id' => (int)$host->key),
		'requires'      => 'keys:write',
		'confirm'       => 'Remove ' . $host->get('aih_name') . '? It stops running AI for this site at once; adding it again needs a new code.',
		'confirm_label' => 'Remove',
		'confirm_style' => 'danger',
		'class'         => 'btn btn-soft-danger btn-sm',
	)));
	$page->disprow($row);
}
if (!count($hosts)) {
	echo '<tr><td colspan="5" class="text-center text-muted py-4">None yet. '
		. ($enabled && $may_add ? $in_app : '') . '</td></tr>';
}
$page->endtable();

// ---- Computers that use AI -------------------------------------------------

$users = AiUse::computers();
if ($enabled) {
	echo '<div id="aihAddBox" hidden>';
	echo '<h3>Add a computer</h3>';
	echo '<div id="aihAddAlert" class="jy-alert" role="status" hidden></div>';
	echo '<div id="aihAddForm">';
	echo '<p class="jy-muted">Programs on it can then use this AI from anywhere: a coding tool, an editor, a chat program. Nothing is installed on it. '
		. 'The address Joinery Local AI shows does the same. One made here is for one computer, so you can end it without the others.</p>';
	$formwriter = $page->getFormWriter('aih_add', array('action' => '/admin/joinery_ai/computers'));
	$formwriter->begin_form();
	$formwriter->textinput('user_name', 'Name of the computer', array('required' => true, 'maxlength' => 32,
		'placeholder' => 'Windows PC',
		'helptext' => 'Shown in this list, so you know which one to remove.'));
	$formwriter->submitbutton('btn_add', 'Add this computer');
	$formwriter->end_form();
	echo '</div>';
	echo '<div id="aihAddress" hidden>';
	echo '<p>Paste this address into the program on <strong id="aihAddedName"></strong>, where it lets you add an AI provider of your own. '
		. 'Programs call it <em>base URL</em> or <em>endpoint</em>.</p>';
	echo '<p><input type="text" id="aihAddressText" class="form-control" style="width:100%" readonly aria-label="Address"></p>';
	echo '<p class="jy-muted">If the program wants a key as well, type anything. The address is shown only now. '
		. 'Whoever has it can use this AI: if it gets into other hands, remove the computer here and add it again.</p>';
	echo '</div>';
	echo '</div>';
}

$page->tableheader(array('Computer', 'Added', 'Last used', 'Actions'), array('title' => 'Computers that use AI (' . count($users) . ')',
	'altlinks' => $enabled ? array('Add a computer' => '/admin/joinery_ai/computers?add') : array()));
foreach ($users as $id => $credential) {
	$name = (string)$credential->get('apk_name');
	$from = AiHost::ofProgramAddress($id);
	$page->disprow(array(
		$from ? Markup::format('<strong>Any computer</strong><br><small class="text-muted">With the address Joinery Local AI shows on %s.</small>', (string)$from->get('aih_name'))
			: Markup::format('<strong>%s</strong>', $name),
		$credential->get_local('apk_create_time', 'M j, Y g:i A'),
		$credential->get('apk_last_used_time') ? $credential->get_local('apk_last_used_time', 'M j, Y g:i A') : 'never',
		Markup::of(AdminPage::action_button('Remove', '/admin/joinery_ai/computers', array(
			'hidden'        => array('action' => 'remove_user', 'credential_id' => $id),
			'confirm'       => $from
				? 'End the address Joinery Local AI shows on ' . $from->get('aih_name') . '? Programs that have it lose this AI at once. The app can make a new one.'
				: 'Remove ' . $name . '? Programs on it lose this AI at once; adding it again gives it a new address.',
			'confirm_label' => 'Remove',
			'confirm_style' => 'danger',
			'class'         => 'btn btn-soft-danger btn-sm',
		))),
	));
}
if (!$users) {
	echo '<tr><td colspan="4" class="text-center text-muted py-4">None yet. Copy the address Joinery Local AI shows into a program on any of your computers.</td></tr>';
}
$page->endtable();
if ($enabled) {
	echo '<p class="jy-muted">Programs on these computers ' . (WebSearch::offered() ? 'can' : 'cannot')
		. ' search the web through this site. <a href="/admin/admin_settings_plugins?plugin=joinery_ai">Settings</a></p>';
}
if ($enabled && $users && !AiHost::forPrograms()) {
	echo Markup::format('<p class="jy-muted">They get no answer at the moment. %s</p>', AiUse::nobodyThere());
}

echo PageScript::src('assets/js/passkeys.js'),
	PageScript::json('ai-computers-config', array('code' => $code, 'connect' => isset($_GET['code']), 'add' => isset($_GET['add']), 'purpose' => AiUse::PURPOSE, 'address' => AiUse::address('PASSWORD'))),
	PageScript::src('plugins/joinery_ai/assets/js/computers.js');
$page->admin_footer();
