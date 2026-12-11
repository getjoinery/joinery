<?php
/** @joinery-admin class=personal */
/**
 * Admin: Content Reports. See adm/logic/admin_content_reports_logic.php.
 *
 * @version 1.0.1
 */
require_once(PathHelper::getIncludePath('adm/logic/admin_content_reports_logic.php'));

$page_vars = process_logic(admin_content_reports_logic(array_merge($_GET, $_POST)));
$session = $page_vars['session'];
$tz = $session->get_timezone();
$filter = $page_vars['filter'];

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'content-reports',
	'page_title'     => 'Content Reports',
	'readable_title' => 'Content Reports',
	'breadcrumbs'    => array('Content Reports' => ''),
	'session'        => $session,
));

echo '<p>Members report other people\'s posts and messages here. Acting on a report, or dismissing it, '
	. 'settles every open report on the same content. Dismissing leaves the content as it is.</p>';

$pager = new Pager(array('numrecords' => $page_vars['numrecords'], 'numperpage' => $page_vars['numperpage']));
$page->tableheader(array('Content', 'Reason', 'Reported', 'Status', 'Actions'), array(
	'title'         => 'Reports',
	'filteroptions' => $page_vars['statuses'],
), $pager);

$back = '/admin/admin_content_reports?filter=' . urlencode($filter);
foreach ($page_vars['rows'] as $row) {
	$report = $row['report'];
	$preview = $row['preview'];
	$id = (int)$report->key;

	if ($preview !== null) {
		// A same-site path only: the handler names where the content lives here.
		$url = (string)($preview['url'] ?? '');
		$title = (string)($preview['title'] ?? '') !== '' ? (string)$preview['title'] : 'Open';
		$content_parts = array(Markup::format('<strong>%s:</strong> %s', $row['label'],
			preg_match('~^/(?![/\\\\])~', $url)
				? Markup::format('<a href="%s" target="_blank" rel="noopener">%s</a>', $url, $title)
				: $title));
		if ((string)$preview['excerpt'] !== '') {
			$content_parts[] = Markup::format('<small>%s</small>', mb_substr((string)$preview['excerpt'], 0, 240));
		}
		if (!empty($preview['author_user_id'])) {
			$author = new User((int)$preview['author_user_id'], TRUE);
			$content_parts[] = Markup::format('<small>By %s</small>', Markup::of(PublicPageBase::admin_user_link($author)));
		}
		$content = Markup::join($content_parts, Markup::of('<br>'));
	} elseif (!$row['active']) {
		$content = Markup::format('<strong>%s #%d</strong>'
			. '<br><small>The feature this belongs to is not active.</small>', $row['label'], (int)$report->get('rpt_entity_id'));
	} else {
		$content = Markup::format('<strong>%s #%d</strong>'
			. '<br><small>No longer there.</small>', $row['label'], (int)$report->get('rpt_entity_id'));
	}

	$reason_parts = array($report->reason_label());
	if ((string)$report->get('rpt_note') !== '') {
		$reason_parts[] = Markup::format('<small style="white-space: pre-wrap">%s</small>', (string)$report->get('rpt_note'));
	}
	$reason = Markup::join($reason_parts, Markup::of('<br>'));

	$reporter = $row['reporter'];
	$reported_parts = array(LibraryFunctions::convert_time($report->get('rpt_create_time'), 'UTC', $tz, 'M j, g:i A'));
	if ($reporter && $reporter->key) {
		$reported_parts[] = Markup::format('<small>by %s</small>', Markup::of(PublicPageBase::admin_user_link($reporter)));
	}
	$reported = Markup::join($reported_parts, Markup::of('<br>'));

	$status = $report->status_label();
	if (!$report->is_open()) {
		$who = $row['handler'];
		$handled = array((string)$report->get('rpt_outcome'));
		if ($who && $who->key) {
			$handled[] = $who->display_name();
		}
		$handled[] = LibraryFunctions::convert_time($report->get('rpt_handled_time'), 'UTC', $tz, 'M j, g:i A');
		$status = Markup::format('%s<br><small>%s</small>', $status, implode(', ', $handled));
	}

	$buttons = array();
	if ($report->is_open()) {
		foreach ($row['actions'] as $action_key => $action_label) {
			$buttons[] = Markup::of(AdminPage::action_button($action_label, $back, array(
				'hidden'  => array('action' => 'act', 'rpt_content_report_id' => $id, 'report_action' => $action_key),
				'confirm' => $action_label . '?',
			)));
		}
		$buttons[] = Markup::of(AdminPage::action_button('Dismiss', $back, array(
			'hidden' => array('action' => 'dismiss', 'rpt_content_report_id' => $id),
		)));
	}

	$page->disprow(array($content, $reason, $reported, $status, Markup::join($buttons, ' ')));
}
$page->endtable($pager);

$page->admin_footer();
?>
