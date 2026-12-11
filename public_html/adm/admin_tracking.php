<?php
/** @joinery-admin class=personal */
/**
 * Admin: Needs You — everything that waits for a person, from every source
 * that has things to follow (Tracking), newest first.
 *
 * Each row links to the item's own page, offers the trackers' buttons (Make a
 * card), and where the source offers them the choices that settle it without
 * following it (Resolve, Ignore, a snooze). The page holds nothing of its own:
 * every row is read from its source for this viewer, so a source the viewer
 * may not read contributes nothing.
 *
 * See docs/tracking.md.
 *
 * @version 1.0.1
 */
$session = SessionControl::get_instance();
$session->set_return();
$self_url = Tracking::INBOX_URL;
$e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'triage') {
	// The source decides whether this viewer may, and refuses by its own rule.
	$refused = '';
	try {
		Tracking::triage((string)($_POST['source'] ?? ''), (string)($_POST['ref'] ?? ''), (string)($_POST['do'] ?? ''), $session);
	} catch (TrackingException $ex) {
		$refused = $ex->getMessage();
	}
	header('Location: ' . $self_url . ($refused !== '' ? '?refused=' . urlencode(mb_substr($refused, 0, 200)) : ''));
	exit;
}

$tz = $session->get_timezone();
$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'tracking-inbox',
	'page_title'     => 'Needs You',
	'readable_title' => 'Needs You',
	'breadcrumbs'    => array('Needs You' => ''),
	'session'        => $session,
));

if (isset($_GET['refused']) && (string)$_GET['refused'] !== '') {
	echo '<div class="alert alert-warning" role="alert">' . $e(mb_substr((string)$_GET['refused'], 0, 200)) . '</div>';
}

$sources = Tracking::sources();
$trackers = Tracking::trackers();

if (!$sources) {
	echo '<p class="text-muted">Nothing on this site has things to follow yet. A feature that does (problem reports received from other sites, '
		. 'incidents on managed servers) lists what waits for a person here.</p>';
	$page->admin_footer();
	return;
}

echo '<p>Everything that waits for a person, newest first, from: ' . $e(implode(', ', $sources)) . '. '
	. ($trackers
		? 'Follow something to done with its button, or settle it here.'
		: 'Nothing on this site can follow an item to done yet, so each is settled here or on its own page.')
	. '</p>';

$rows = Tracking::inbox($session, 200);
if (!$rows) {
	echo '<p class="text-muted">Nothing needs you.</p>';
	$page->admin_footer();
	return;
}

$page->tableheader(array('What', 'From', 'When', 'Follow it', 'Or settle it'), array('title' => 'Needs you'));
foreach ($rows as $i => $row) {
	$title = $row['title'] !== '' ? $row['title'] : 'Untitled';
	$what = Markup::join(array(
		$row['url'] !== '' ? Markup::format('<a href="%s">%s</a>', $row['url'], $title) : $title,
		$row['urgent'] ? Markup::of(' <span class="badge bg-danger">Urgent</span>') : '',
		$row['detail'] !== '' ? Markup::format('<br><small>%s</small>', mb_substr($row['detail'], 0, 240)) : '',
	));

	$settle = '';
	if ($row['triage_options']) {
		ob_start();
		$fw = new FormWriterV2HTML5('tracking_triage_' . $i, array('action' => $self_url));
		$fw->begin_form();
		$fw->hiddeninput('action', '', array('value' => 'triage'));
		$fw->hiddeninput('source', '', array('value' => $row['source']));
		$fw->hiddeninput('ref', '', array('value' => $row['ref']));
		$fw->dropinput('do', '', array('options' => $row['triage_options']));
		$fw->submitbutton('btn_tracking_triage_' . $i, 'Apply', array('class' => 'btn btn-sm btn-outline-primary'));
		$fw->end_form();
		$settle = Markup::of(ob_get_clean());
	}

	$page->disprow(array(
		$what,
		$row['source_label'],
		$row['when'] !== '' ? LibraryFunctions::convert_time($row['when'], 'UTC', $tz, 'M j, g:i A') : '',
		Markup::of(Tracking::start_links($row['source'], $row['ref'])),
		$settle,
	));
}
$page->endtable();

$page->admin_footer();
