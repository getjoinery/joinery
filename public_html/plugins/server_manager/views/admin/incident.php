<?php
/** @joinery-admin class=config */
/**
 * Server Manager — one incident
 * URL: /admin/server_manager/incident?id=N
 *
 * One condition on one node that needs a person (incident_triage.md,
 * Pages): what it is, whether it is still happening, what is being done about
 * it, everything that happened in order, and what its source attached. A
 * person sets the triage and adds notes here; whether the condition is still
 * there is its source's to say, never this page's.
 *
 * Superadmin only. Every write is a POST carrying the admin CSRF token, and
 * goes through IncidentTriage, or IncidentAnalyst for Analyze (shown only
 * where the Joinery AI plugin is active).
 *
 * @version 1.12 - on a server its owner added the goodbye's answer is Its owner disconnected it
 * @version 1.11 - an unasked agent goodbye carries its own It was me, the one thing a person does to clear it
 * @version 1.10 - Make a card and Unlink: an incident followed elsewhere says where and offers only Unlink
 * @version 1.9 - saved messages are shown once, by the admin header (they were shown twice)
 * @version 1.8 - the reload is data-jy-reload-after (no inline script)
 * @version 1.7 - the title's UTC times show in the viewer's zone (IncidentViews::localize_times)
 * @version 1.6 - a cleared never-do incident says it cleared, not that it clears on the next pass
 * @version 1.5 - the never-do box holds only the alarm; Mark safe remembers each file by its content
 * @version 1.4 - a never-do incident carries its own Mark safe (Security sentinel: suspicious activity), the one thing that clears it
 * @version 1.3 - the triage reads as a fix waiting for its proof when resolved and still happening; help names Reopen
 * @version 1.2 - Resolve asks what fixed it in a modal; the answer is a note on the timeline
 * @version 1.1 - Analyze: a model reads the incident and says what it thinks (IncidentAnalyst; WP4)
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

$session = SessionControl::get_instance();
$session->set_return();

$page_regex = '/\/admin\/server_manager/';
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$self_url = IncidentViews::url($id);

$flash = function ($text, $ok) use ($session, $page_regex) {
	$session->save_message(new DisplayMessage($text, $ok ? 'Incident' : 'Error', $page_regex,
		$ok ? DisplayMessage::MESSAGE_ANNOUNCEMENT : DisplayMessage::MESSAGE_ERROR,
		DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
};

// Each action needs its own level (SmActionLevels), whatever the page's.
SmActionLevels::refuse_post('incident', $session, $self_url);

if ($_POST) {
	if (!SmAdminCsrf::valid()) { header('Location: ' . $self_url); exit; }
	$inc = IncidentTriage::load($id);
	$action = (string)($_POST['action'] ?? '');
	if ($inc === null) {
		$flash('There is no such incident.', false);
		header('Location: ' . IncidentViews::LIST_URL);
		exit;
	}
	try {
		if ($action === 'triage') {
			$note = (string)($_POST['note'] ?? '');
			$r = IncidentTriage::apply(array($id), (string)($_POST['do'] ?? ''), (int)$session->get_user_id(), $note);
			$inc->load();
			$flash(($r['changed'] > 0 ? 'Set to ' . IncidentTriage::label($inc) . '.' : 'It already read that way.')
				. (trim($note) !== '' ? ' Note added.' : ''), true);
		} elseif ($action === 'analyze') {
			IncidentAnalyst::request($inc, (int)$session->get_user_id());
			$flash('Analysis started. It shows here when it is done.', true);
		} elseif ($action === 'unlink') {
			Tracking::unlink(IncidentTracking::SOURCE, (string)$id);
			$flash('No longer followed. It needs you again.', true);
		} elseif ($action === 'note') {
			IncidentTriage::note($inc, (string)($_POST['note'] ?? ''), (int)$session->get_user_id());
			$flash('Note added.', true);
		}
	} catch (IncidentTriageException | IncidentAnalystException $e) {
		$flash($e->getMessage(), false);
	}
	header('Location: ' . $self_url);
	exit;
}

$inc = IncidentTriage::load($id);

$page = new AdminPage();
$page->admin_header([
	'menu-id' => 'server-manager-incidents',
	'page_title' => $inc ? IncidentViews::localize_times($inc->title()) : 'Incident',
	'readable_title' => $inc ? IncidentViews::localize_times($inc->title()) : 'Incident',
	'breadcrumbs' => ['Server Manager' => '/admin/server_manager', 'Incidents' => IncidentViews::LIST_URL, 'Incident #' . $id => ''],
	'session' => $session,
]);


if ($inc === null) {
	$page->begin_box(['title' => 'Incident #' . $id]);
	echo '<p class="mb-0">There is no such incident. <a href="' . IncidentViews::LIST_URL . '">All incidents</a></p>';
	$page->end_box();
	$page->admin_footer();
	return;
}

$e = function ($v) { return IncidentViews::e($v); };
$node_id = (int)$inc->get('inc_mgn_managed_node_id');
$csrf = SmAdminCsrf::token();

// ── What it is, and where it stands ──
$page->begin_box(['title' => 'Incident #' . $id]);
echo '<div class="d-flex flex-wrap gap-2 mb-2">' . IncidentViews::severity_badge($inc) . IncidentViews::condition_badge($inc) . IncidentViews::triage_badge($inc) . '</div>';
$facts = array();
$facts['Node'] = '<a href="/admin/server_manager/node_detail?mgn_managed_node_id=' . $node_id . '">' . $e(IncidentViews::node_label($node_id)) . '</a>';
$facts['From'] = $e(IncidentTitles::kind_label((string)$inc->get('inc_source')))
	. ' <span class="small text-muted">' . $e($inc->get('inc_source'))
	. ((int)$inc->get('inc_node_case_id') > 0 ? ' #' . (int)$inc->get('inc_node_case_id') : '') . '</span>';
$facts['Started'] = $e(IncidentViews::when($inc->get('inc_opened_time') ?: $inc->get('inc_create_time')));
$facts['Now'] = $inc->is_open()
	? 'Still happening. It clears when ' . (strpos((string)$inc->get('inc_source'), 'plane:') === 0
		? 'this management node sees the condition gone.' : 'the node\'s own check passes and the node reports it.')
	: 'Cleared ' . $e(IncidentViews::when($inc->get('inc_closed_time'))) . '.';
$by = IncidentViews::person((int)$inc->get('inc_triage_usr_user_id'));
if ($by !== '') {
	$facts['Triage'] = $e(IncidentTriage::label($inc)) . ', set by ' . $e($by) . ' ' . $e(IncidentViews::when($inc->get('inc_triage_time')));
}
echo '<div class="mb-3">' . IncidentViews::facts($facts) . '</div>';
$where = Tracking::where_html(IncidentTracking::SOURCE, (string)$id, $session);
if ($where !== '') {
	echo '<p class="mb-2">' . $where . '</p>';
}
if ($inc->triage() === IncidentRecord::TRIAGE_TRACKED) {
	// Settled where it is followed: the one choice here is to stop following it.
	echo AdminPage::action_button('Unlink', $self_url, array(
		'hidden'  => array('action' => 'unlink', 'id' => $id, SmAdminCsrf::FIELD => $csrf),
		'confirm' => 'Stop following this incident? It goes back to needing you.',
	));
	echo '<p class="small text-muted mt-2 mb-0">This incident is being followed, so it is settled there: finishing it resolves the incident, '
		. 'and it is resolved here on its own if it clears. Unlink puts it back in Needs you.</p>';
} else {
echo '<div class="mb-2">' . Tracking::start_links(IncidentTracking::SOURCE, (string)$id) . '</div>';
echo IncidentViews::triage_buttons($self_url, $inc, $csrf);
echo IncidentViews::resolve_note_script();
echo '<div class="mt-2">' . IncidentViews::do_form('incident_snooze', $self_url, $csrf, array('id' => $id), true, 'Snooze') . '</div>';
echo '<p class="small text-muted mt-2 mb-0">Resolve when it is dealt with, or when it cleared and needs nothing more. Resolved while it is '
	. 'still happening waits for proof: it comes back as New if it has not cleared 24 hours later. Ignore when it needs nothing '
	. 'from anyone; the next time it happens is news again. A snooze puts it back in Needs you when it ends. Reopen puts it back now.</p>';
}
$page->end_box();

// ── A never-do incident clears only when a person marks its alarm safe ──
// (NeverDoCheck): the same Mark safe as the node page's Security box, here,
// where the incident is read. Resolve alone does not clear it.
if ((string)$inc->get('inc_source') === IncidentSourceNeverDo::NAME && $node_id) {
	$nd_node = new ManagedNode($node_id, TRUE);
	$nd_state = $nd_node->key ? NeverDoCheck::state($nd_node) : null;
	$nd_held = $nd_state['alarm'] ?? array();
	$page->begin_box(['title' => 'Security sentinel: alarm']);
	if (!$inc->is_open()) {
		echo '<p class="mb-0">This incident has cleared: what it held was marked safe, or moved to Changes to review on the node page.'
			. ($nd_held ? ' The alarm holds ' . count($nd_held) . ' item' . (count($nd_held) === 1 ? '' : 's') . ' now, under its own incident.' : '')
			. '</p>';
	} elseif ($nd_held) {
		echo '<p>This incident clears only when someone marks what the alarm holds as safe (' . count($nd_held)
			. ' item' . (count($nd_held) === 1 ? '' : 's') . ', listed under Evidence and on the node page). Resolving it does not.</p>';
		echo '<p>Mark safe only if you made every one of these yourself (a setuid program you built, say). '
			. 'Each stays quiet until its content changes. If you do not recognise them, do not mark them safe: '
			. 'treat the machine as broken into.</p>';
		$nd_ask = 'Mark everything the security sentinel\'s alarm holds on ' . IncidentViews::node_label($node_id) . ' as safe? Only if you made each one yourself.';
		$nd_url = '/admin/server_manager/node_detail?mgn_managed_node_id=' . $node_id;
		echo '<form method="post" action="' . $e($nd_url) . '" id="incident_never_do_accept">'
			. '<input type="hidden" name="action" value="never_do_accept">' . SmAdminCsrf::field()
			. '<button type="button" class="btn btn-sm btn-outline-primary" data-jy-confirm="' . htmlspecialchars($nd_ask, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="incident_never_do_accept">Mark safe</button></form>';
	} else {
		echo '<p class="mb-0">The alarm holds nothing now: it was marked safe, or what it held moved to Changes to review on the node page. The incident clears on the next pass.</p>';
	}
	$page->end_box();
}

// ── An unasked goodbye clears only when a person says it was theirs ──
if ((string)$inc->get('inc_source') === IncidentSourceAgentLeftUnasked::NAME && $node_id) {
	$al_node = new ManagedNode($node_id, TRUE);
	$page->begin_box(['title' => 'The agent\'s goodbye']);
	if (!$inc->is_open()) {
		echo '<p class="mb-0">This incident has cleared: a person answered for the goodbye, or the agent joined again.</p>';
	} elseif ($al_node->key && $al_node->agent_left_unasked()) {
		echo '<p>This incident clears only when someone answers for the goodbye, or the agent joins again. Resolving it does not.</p>';
		// A server its owner added: the owner's own Disconnect is the likely cause, and the answer says so.
		$al_owner = JoinedServers::is_owner_added($al_node);
		if ($al_owner) {
			echo '<p>Its owner added this server from their account, and can disconnect it from the server\'s own Management Node page. '
				. 'Press Its owner disconnected it only if you know they did. If they did not, their server may be broken into: tell them.</p>';
			$al_ask = 'Record that the owner of ' . IncidentViews::node_label($node_id) . ' disconnected it? Your name is kept with it.';
		} else {
			echo '<p>Press It was me only if you ran <code>joinery-agent leave</code> on this machine yourself, or know who did. '
				. 'If nobody did, do not: treat the machine as broken into.</p>';
			$al_ask = 'Record that the agent on ' . IncidentViews::node_label($node_id) . ' disconnected by your doing? Your name is kept with it.';
		}
		$al_url = '/admin/server_manager/node_detail?mgn_managed_node_id=' . $node_id;
		echo '<form method="post" action="' . $e($al_url) . '" id="incident_agent_left_accept">'
			. '<input type="hidden" name="action" value="agent_left_accept">' . SmAdminCsrf::field()
			. '<button type="button" class="btn btn-sm btn-outline-primary" data-jy-confirm="' . htmlspecialchars($al_ask, ENT_QUOTES, 'UTF-8') . '" data-jy-submit="incident_agent_left_accept">'
			. ($al_owner ? 'Its owner disconnected it' : 'It was me') . '</button></form>';
	} else {
		echo '<p class="mb-0">Nobody is waited on now. The incident clears on the next pass.</p>';
	}
	$page->end_box();
}

// ── What a model thinks (needs the Joinery AI plugin) ──
if (IncidentAnalyst::available()) {
	$latest = IncidentAnalyst::latest($id);
	$running = IncidentAnalyst::is_running($latest);
	$page->begin_box(['title' => 'Analysis']);
	echo IncidentViews::analysis($latest, $node_id);
	if (!$running) {
		echo '<form method="post" action="' . $e($self_url) . '" class="mt-3">' . SmAdminCsrf::field()
			. '<input type="hidden" name="action" value="analyze">'
			. '<input type="hidden" name="id" value="' . $id . '">'
			. '<button type="submit" class="btn btn-sm btn-outline-primary">' . ($latest ? 'Analyze again' : 'Analyze') . '</button></form>';
	} else {
		// Reload until the worker has stored its answer.
		echo '<span hidden data-jy-reload-after="10"></span>';
	}
	$page->end_box();
}

// ── What happened ──
$page->begin_box(['title' => 'Timeline']);
echo IncidentViews::timeline(IncidentEvent::for_incident($id));
$fw = $page->getFormWriter('incident_note', ['action' => $self_url]);
echo '<div class="mt-3">';
$fw->begin_form();
$fw->hiddeninput('action', '', ['value' => 'note']);
$fw->hiddeninput('id', '', ['value' => (string)$id]);
$fw->hiddeninput(SmAdminCsrf::FIELD, '', ['value' => $csrf]);
$fw->textarea('note', 'Add a note', ['rows' => 3, 'placeholder' => 'What you saw, what you did, what is next']);
$fw->submitbutton('btn_incident_note', 'Add note', ['class' => 'btn btn-sm btn-outline-primary']);
$fw->end_form();
echo '</div>';
$page->end_box();

// ── What the source attached ──
$page->begin_box(['title' => 'Evidence']);
echo IncidentViews::evidence($inc);
$page->end_box();

$page->admin_footer();
