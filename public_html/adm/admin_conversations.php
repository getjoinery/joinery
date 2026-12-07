<?php
/** @joinery-admin class=personal */
/**
 * Admin conversation list
 *
 * @version 1.1
 * @changelog 1.1 - a Kind column: group name where there is one, and the
 *   protection level where it is above Standard.
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/Pager.php'));
require_once(PathHelper::getIncludePath('data/conversations_class.php'));
require_once(PathHelper::getIncludePath('data/conversation_participants_class.php'));
require_once(PathHelper::getIncludePath('data/messages_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

$session = SessionControl::get_instance();
$session->set_return();

$numperpage = 25;
$page_offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;

// Search filter
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

$conversations = new MultiConversation(
	array('deleted' => false),
	array('cnv_conversation_id' => 'DESC'),
	$numperpage,
	$page_offset
);
$numrecords = $conversations->count_all();
$conversations->load();

$page = new AdminPage();
$page->admin_header(
	array(
		'menu-id' => 'conversations',
		'page_title' => 'Conversations',
		'readable_title' => 'Conversations',
		'breadcrumbs' => array(
			'Conversations' => '',
		),
		'session' => $session,
	)
);

$headers = array("ID", "Kind", "Participants", "Messages", "Last Message", "Last Activity", "Status", "Actions");
$pager = new Pager(array('numrecords' => $numrecords, 'numperpage' => $numperpage));
$table_options = array(
	'title' => 'Conversations (' . $numrecords . ')',
);
$page->tableheader($headers, $table_options, $pager);

// What every row needs, read once for the whole page and not once per row:
// the participants, their users, the message counts and the newest messages.
$conversation_ids = array();
foreach ($conversations as $cnv) {
	$conversation_ids[] = (int)$cnv->key;
}
$participants_of = array();
$participant_user_ids = array();
if ($conversation_ids) {
	foreach (new MultiConversationParticipant(['cnp_cnv_conversation_id' => $conversation_ids], ['cnp_conversation_participant_id' => 'ASC']) as $p) {
		$participants_of[(int)$p->get('cnp_cnv_conversation_id')][] = $p;
		$participant_user_ids[(int)$p->get('cnp_usr_user_id')] = true;
	}
}
unset($participant_user_ids[0]);
$participant_users = array();
if ($participant_user_ids) {
	foreach (new MultiUser(['usr_user_id' => array_keys($participant_user_ids)]) as $participant_user) {
		$participant_users[(int)$participant_user->key] = $participant_user;
	}
}
$message_counts = Message::counts_by_conversation($conversation_ids);
$latest_message_of = Message::latest_by_conversation($conversation_ids);

foreach ($conversations as $cnv) {
	$participants = $participants_of[(int)$cnv->key] ?? array();

	$participant_names = array();
	foreach ($participants as $p) {
		$participant_user_id = (int)$p->get('cnp_usr_user_id');
		$participant_names[] = isset($participant_users[$participant_user_id])
			? PublicPageBase::admin_user_link($participant_users[$participant_user_id])
			: 'User #' . $participant_user_id;
	}

	$message_count = $message_counts[(int)$cnv->key] ?? 0;

	$latest_preview = '';
	$latest_time = '';
	if (isset($latest_message_of[(int)$cnv->key])) {
		$latest = $latest_message_of[(int)$cnv->key];
		try {
			$latest_preview = htmlspecialchars(substr(strip_tags((string)$latest->get('msg_body')), 0, 50), ENT_QUOTES, 'UTF-8');
		} catch (VaultLockedException $e) {
			// A protected conversation shows a preview to nobody, here included.
			$latest_preview = 'Protected';
		}
		$latest_time = $latest->get_local('msg_sent_time', 'M j, Y g:i A');
	}

	$status = $cnv->get('cnv_delete_time') ? 'Deleted' : 'Active';

	// A named thread, or one with more than two people in it, is a group; the
	// name is what the members see, so it is what an administrator should see.
	$kind = $cnv->get('cnv_subject')
		? 'Group: ' . htmlspecialchars($cnv->get('cnv_subject'), ENT_QUOTES, 'UTF-8')
		: (count($participants) > 2 ? 'Group' : 'Direct');
	$level = $cnv->protection_level();
	if ($level !== ProtectionLevel::STANDARD) {
		// The level as members' chip shows it; hover names the add-ons.
		$addons = $cnv->sealed_exits_only() ? array(ProtectionLevelPicker::ADDON_SEALED_EXITS_ONLY) : array();
		$kind .= ' &middot; <span title="' . htmlspecialchars(ProtectionLevelPicker::summaryTitle($level, $addons), ENT_QUOTES, 'UTF-8') . '">'
			. htmlspecialchars(ProtectionLevelPicker::summary($level, $addons), ENT_QUOTES, 'UTF-8') . '</span>';
	}

	$rowvalues = array();
	$rowvalues[] = $cnv->key;
	$rowvalues[] = $kind;
	$rowvalues[] = implode(', ', $participant_names);
	$rowvalues[] = $message_count;
	$rowvalues[] = $latest_preview ? '"' . $latest_preview . '..."' : '-';
	$rowvalues[] = $latest_time ?: '-';
	$rowvalues[] = $status;
	$rowvalues[] = '<a href="/admin/admin_conversation?cnv_conversation_id=' . (int)$cnv->key . '">View</a>';

	$page->disprow($rowvalues);
}

$page->endtable($pager);
$page->admin_footer();
?>
