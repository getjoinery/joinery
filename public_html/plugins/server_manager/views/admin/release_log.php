<?php
/** @joinery-admin level=10 */
/**
 * Server Manager - Log entries we did not publish
 * URL: /admin/server_manager/release_log
 *
 * The public log holds every statement signed with our release key. The log
 * reader (ReleaseLogTail) raises any the release ledger does not hold as a
 * critical incident. Here a master admin, a second factor just confirmed,
 * records why one of them is ours (release_log_explain_logic); the incident
 * then clears for that entry, and the public releases page lists it with the
 * explanation for good.
 *
 * @version 1.1 - its messages have the look of the theme's alerts
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/release_log_explain_logic.php'));

$session = SessionControl::get_instance();
$here = '/admin/server_manager/release_log';

if (LibraryFunctions::isFormSubmission() && ($_POST['action'] ?? '') === 'explain') {
	// Asked here too, so a browser without the page's script still reaches the confirmation.
	$stepup = $session->require_recent_second_factor($here);
	if ($stepup) {
		process_logic($stepup);
	}
	$result = release_log_explain_logic($_POST);
	$session->save_message($result->error
		? new DisplayMessage($result->error, 'Not recorded', NULL, DisplayMessage::MESSAGE_ERROR)
		: new DisplayMessage('The log reader no longer raises that entry, and the public releases page lists it with your explanation.',
			'Explanation recorded', NULL, DisplayMessage::MESSAGE_ANNOUNCEMENT));
	header('Location: ' . $here);
	exit;
}

$publishes = ReleaseLogWatch::watches();
$explained = ReleaseLogExplanation::all();
$state = $publishes ? ReleaseLogTail::state() : array();
$unaccounted = $publishes ? ReleaseLogTail::unaccounted($state, ReleaseLogTail::ledger(), $explained) : array();
$told = ReleaseLogTail::explainedEntries($state, $explained);

$account = new User($session->get_user_id(), TRUE);
$has_factor = $session->user_has_second_factor($account);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'        => 'server-manager',
	'page_title'     => 'Log entries we did not publish',
	'readable_title' => 'Log entries we did not publish',
	'breadcrumbs'    => array('Server Manager' => '/admin/server_manager', 'Log entries we did not publish' => ''),
	'session'        => $session,
));
$h = function ($s) { return htmlspecialchars((string)$s); };

echo '<p>Every statement signed with our release key is in Sigstore\'s public log, and this site keeps a record of each one it '
	. 'writes. An entry in the log that this site has no record of means one of two things: something here signed it and failed '
	. 'to record it, or someone else holds the key. The log reader raises each one as a critical incident.</p>';
echo '<p><strong>Explain an entry only when you know how it was written.</strong> An explained entry stops raising the incident. '
	. 'It stays in the log, and your explanation is shown on the <a href="/server_manager/releases">public releases page</a> for good. '
	. 'If nobody here wrote it, the key is compromised: stop publishing and replace the key.</p>';

if (!$publishes) {
	echo '<div class="alert alert-info">This site does not publish releases, so it reads no log.</div>';
} elseif (!$unaccounted) {
	echo '<div class="alert alert-success">Nothing is unaccounted for.</div>';
} else {
	if (!$has_factor) {
		echo '<div class="alert alert-warning"><div class="alert-body">Your account has no second factor, and explaining an entry needs one confirmed. '
			. 'Add one on <a href="/profile/security">your security page</a>.</div></div>';
	}
	foreach ($unaccounted as $i => $u) {
		$tile = 'https://' . $u['origin'] . '/api/v2/tile/entries/' . LogTileReader::tilePath(intdiv((int)$u['index'], LogTileReader::ENTRIES_PER_TILE));
		$page->begin_box(array('title' => $u['origin'] . ' entry ' . (int)$u['index']));
		echo '<p>' . $h(ucfirst((string)$u['why'])) . '. Found ' . $h(gmdate('Y-m-d H:i', (int)$u['found_at'])) . ' UTC. '
			. 'The log serves it at <code>' . $h($tile) . '</code>, position ' . ((int)$u['index'] % LogTileReader::ENTRIES_PER_TILE) . '.</p>';
		if ($has_factor) {
			$fw = $page->getFormWriter('rlx_explain_' . $i, array('action' => $here, 'data-stepup' => 'explain:' . $u['origin'] . '#' . (int)$u['index']));
			$fw->begin_form();
			$fw->hiddeninput('action', '', array('value' => 'explain'));
			$fw->hiddeninput('origin', '', array('value' => (string)$u['origin']));
			$fw->hiddeninput('index', '', array('value' => (int)$u['index']));
			$fw->textarea('note', 'How this entry came to be written', array('required' => true, 'rows' => 3, 'maxlength' => 2000,
				'helptext' => 'Shown publicly. Say what signed it, when, and why this site has no record of it.'));
			$fw->submitbutton('btn_explain_' . $i, 'Record this explanation');
			$fw->end_form();
		}
		$page->end_box();
	}
}

$page->tableheader(array('Entry', 'Found', 'Explained', 'By', 'Explanation'), array('title' => 'Explained (' . count($told) . ')'));
foreach ($told as $u) {
	$by = $explained[$u['origin'] . '#' . $u['index']]['user_id'] ?? 0;
	$who = $by ? new User($by, TRUE) : null;
	$page->disprow(array(
		$u['origin'] . ' entry ' . (int)$u['index'],
		gmdate('Y-m-d H:i', (int)$u['found_at']) . ' UTC',
		substr((string)$u['explained_at'], 0, 16) . ' UTC',
		$who ? (string)$who->get('usr_email') : '',
		(string)$u['note'],
	));
}
if (!$told) {
	echo '<tr><td colspan="5" class="text-center text-muted py-4">No entry has been explained.</td></tr>';
}
$page->endtable();

echo PageScript::json('release-log-config', array('stepup' => array(
		'needed'  => $has_factor && !$session->has_recent_second_factor(),
		'passkey' => (new MultiPasskey(array('user_id' => $session->get_user_id())))->count_all() > 0,
	))),
	PageScript::src('plugins/server_manager/assets/js/release-log.js');
$page->admin_footer();
