<?php
/** @joinery-test
 * name: conversation_pages
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/conversations_class.php, public_html/data/messages_class.php, public_html/logic/conversation_logic.php, public_html/logic/conversation_thread_logic.php, public_html/logic/conversation_send_logic.php, public_html/logic/conversation_list_logic.php, public_html/logic/profile_dashboard_logic.php, public_html/views/profile/conversation.php, public_html/views/profile/conversations.php, public_html/views/profile/profile.php, public_html/views/notifications.php, public_html/adm/admin_conversations.php, public_html/adm/admin_conversation.php, public_html/adm/admin_message.php]
 */
/**
 * A conversation between two members, from the box it is typed in to every page
 * that shows it.
 *
 *  - A message is kept as it was typed. "2 < 3" and "<html>" are words; a
 *    message is plain text, and each page that shows one escapes it. An action
 *    answers it as it is, for a client that writes it as text.
 *  - /profile/conversation opens on the newest messages, in the order they were
 *    said; older ones are a page further on. What is marked read is what the
 *    page showed. The thread action, which the phone apps call, gives the newest
 *    messages and the ones before a message when asked, and the oldest when not.
 *  - The inbox and the dashboard mark a conversation unread for what the other
 *    person said, never for the member's own words.
 *
 *  - An admin deletes a message or a conversation with its button, a POST; a
 *    link to the same address deletes nothing.
 *
 * The messenger's own pages and the other instance are in the plugin's suites
 * (messenger_core, messenger_federation, messenger_sealed).
 *
 * Run: php tests/functional/conversation_pages_test.php
 *
 * @version 1.4 - composing to a closed or disabled account ends as an unknown number does
 * @version 1.3 - the thread action's newest page, and paging back from a message
 * @version 1.2 - the admin's delete buttons delete, and a link does not
 * @version 1.1 - the unread marks
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();
harness_set_setting_mem('messaging_active', '1');

$db = DbConnector::get_instance()->get_db_link();
$run = bin2hex(random_bytes(4));

$alice = make_user('PagesAlice' . $run);
$bob   = make_user('PagesBob' . $run);
$admin = make_user('PagesAdmin' . $run, 10);

/** Be this user for what follows. */
$as = function (User $u) {
	$_SESSION['usr_user_id'] = (int)$u->key;
	$_SESSION['permission'] = (int)$u->get('usr_permission');
	$_SESSION['loggedin'] = 1;
	SessionControl::forget_user((int)$u->key);
};
/** A page as its viewer's browser gets it. */
$page = function (User $viewer, string $file, string $url) use ($as): string {
	$as($viewer);
	$get = $_GET; $request = $_REQUEST;
	$server = $_SERVER;
	parse_str((string)parse_url($url, PHP_URL_QUERY), $_GET);
	$_REQUEST = $_GET;
	$_SERVER['REQUEST_URI'] = $url;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	ob_start();
	try {
		(function () use ($file) { $params = array(); require PathHelper::getIncludePath($file); })();
	} finally {
		$html = (string)ob_get_clean();
		$_GET = $get; $_REQUEST = $request; $_SERVER = $server;
	}
	return $html;
};
$room = function (User $a, User $b): Conversation {
	$c = Conversation::create_conversation(array($a->key, $b->key), null, array('admin_user_id' => $a->key));
	harness_register_model('Conversation', $c->key);
	return $c;
};

// =====================================================================
section('A message is kept as it was typed');

$talk = $room($alice, $bob);
$typed = "if 2 < 3 <script>alert('$run')</script> & <html>\nnext line";
$message = $talk->add_message($alice->key, '  ' . $typed . "\0 \n");
$stored = new Message($message->key, TRUE);
check($stored->get('msg_body') === $typed, 'tags, signs and line breaks stay; the space around it goes', json_encode($stored->get('msg_body')));
$only_tag = $talk->add_message($alice->key, '<html>');
check((new Message($only_tag->key, TRUE))->get('msg_body') === '<html>', 'a message that is one tag is not an empty one');
$only_tag->permanent_delete();
$refused = false;
try { $talk->add_message($alice->key, " \0 "); } catch (ConversationException $e) { $refused = true; }
check($refused, 'one of nothing but space still is, and is refused');

// =====================================================================
section('A closed account is answered as a number nobody has');

$compose = function (int $to) use ($as, $alice): array {
	$as($alice);
	$page = harness_call_logic('logic/conversation_logic.php', 'conversation_logic', array('new' => '1', 'to' => (string)$to), 'GET');
	$call = harness_call_logic('logic/conversation_thread_logic.php', 'conversation_thread_logic', array('to' => $to));
	return array('page' => (string)($page->redirect ?? 'the form'), 'action' => (string)($call->error ?? json_encode($call->data)));
};
$nobody = $compose((int)$db->query("SELECT nextval(pg_get_serial_sequence('usr_users', 'usr_user_id'))")->fetchColumn());
check($nobody['page'] === '/profile/conversations' && $nobody['action'] !== '' && $nobody['action'][0] !== '{', 'a number nobody has: back to the inbox, and refused', json_encode($nobody));
$closed = make_user('PagesClosed' . $run);
$old_talk = $room($alice, $closed);
$disabled = make_user('PagesDisabled' . $run);
$open_one = $compose((int)$disabled->key);
check($open_one['page'] === 'the form' && strpos($open_one['action'], 'PagesDisabled') !== false, 'a member who can be written to: the form, with their name', json_encode($open_one));
$disabled->set('usr_is_disabled', true);
$disabled->save();
check($compose((int)$disabled->key) === $nobody, 'a disabled account: the same as nobody, with no name in it', json_encode($compose((int)$disabled->key)));
$gone = make_user('PagesGone' . $run);
$gone->soft_delete();
check($compose((int)$gone->key) === $nobody, 'a deleted account: the same', json_encode($compose((int)$gone->key)));
$closed->set('usr_is_disabled', true);
$closed->save();
$as($alice);
$r = harness_call_logic('logic/conversation_logic.php', 'conversation_logic', array('new' => '1', 'to' => (string)$closed->key), 'GET');
check($r->redirect === '/profile/conversation?id=' . $old_talk->key, 'an old conversation with an account since closed still opens', var_export($r->redirect, true));
$r = harness_call_logic('logic/conversation_thread_logic.php', 'conversation_thread_logic', array('to' => (int)$closed->key));
check($r->error === null && (int)($r->data['conversation_id'] ?? 0) === (int)$old_talk->key, 'from the action too', var_export($r->error, true));

// =====================================================================
section('Every page that shows it writes it as text');

$raw = "<script>alert('$run')";
$escaped = '&lt;script&gt;alert(&#039;' . $run;
$pages = array(
	'the conversation'          => array($bob, 'views/profile/conversation.php', '/profile/conversation?id=' . $talk->key),
	'the inbox'                 => array($bob, 'views/profile/conversations.php', '/profile/conversations'),
	'the member\'s dashboard'   => array($bob, 'views/profile/profile.php', '/profile'),
	'the notifications page'    => array($bob, 'views/notifications.php', '/notifications'),
	'the admin list'            => array($admin, 'adm/admin_conversations.php', '/admin/admin_conversations'),
	'the admin\'s conversation' => array($admin, 'adm/admin_conversation.php', '/admin/admin_conversation?cnv_conversation_id=' . $talk->key),
	'the admin\'s message'      => array($admin, 'adm/admin_message.php', '/admin/admin_message?msg_message_id=' . $message->key),
);
foreach ($pages as $what => $p) {
	$html = $page($p[0], $p[1], $p[2]);
	check(strpos($html, 'if 2 &lt; 3 ' . $escaped) !== false && strpos($html, $raw) === false, $what . ' shows the words and runs nothing',
		strlen($html) . ' bytes; ' . substr((string)strstr($html, 'if 2'), 0, 120));
}

foreach (array('admin_conversations', 'admin_conversation', 'admin_message') as $name) {
	$needs = AdminPageAccess::headerLevel('adm/' . $name . '.php');
	check($needs === Message::access_level('read'), "/admin/$name opens at the level that may read other people's messages", json_encode(array($needs, Message::access_level('read'))));
}

$as($bob);
$r = harness_call_logic('logic/conversation_send_logic.php', 'conversation_send_logic', array('conversation_id' => (int)$talk->key, 'body' => $typed));
check(($r->data['body'] ?? null) === $typed, 'the send action answers what was sent', json_encode($r->data['body'] ?? $r->error));
$r = harness_call_logic('logic/conversation_thread_logic.php', 'conversation_thread_logic', array('conversation_id' => (int)$talk->key));
check(array_column($r->data['messages'] ?? array(), 'body') === array($typed, $typed), 'and the thread action the same', json_encode($r->data['messages'] ?? $r->error));
$r = harness_call_logic('logic/conversation_list_logic.php', 'conversation_list_logic', array());
check(($r->data['conversations'][0]['preview'] ?? null) === $typed, 'and the list action', json_encode($r->data ?? $r->error));

// =====================================================================
section('A conversation opens on its newest messages');

$long = $room($alice, $bob);
$insert = $db->prepare('UPDATE msg_messages SET msg_sent_time = ? WHERE msg_message_id = ?');
$start = strtotime('2030-01-01 00:00:00 UTC');
// 120 messages, two to the second, so the ids decide the order inside one.
for ($i = 1; $i <= 120; $i++) {
	$m = new Message(NULL);
	$m->set('msg_cnv_conversation_id', $long->key);
	$m->set('msg_usr_user_id_sender', $alice->key);
	$m->set('msg_message_type', Conversation::TYPE_TEXT);
	$m->set('msg_body', 'line ' . $i);
	$m->set('msg_sent_time', gmdate('Y-m-d H:i:s', $start + intdiv($i, 2)));
	$m->save();
}
$opened = function (string $query) use ($bob, $long, $as): array {
	$as($bob);
	parse_str($query, $extra);
	$r = harness_call_logic('logic/conversation_logic.php', 'conversation_logic', array('id' => (int)$long->key) + $extra, 'GET');
	$lines = array();
	foreach ($r->data['messages'] as $m) { $lines[] = (int)substr((string)$m->get('msg_body'), 5); }
	return $lines;
};
$read_to = function () use ($bob, $long): string {
	// Read afresh: a conversation keeps its members for as long as it is held.
	return substr((string)(new Conversation($long->key, TRUE))->participant_row((int)$bob->key)->get('cnp_last_read_time'), 0, 19);
};
$at = function (int $line) use ($start): string { return gmdate('Y-m-d H:i:s', $start + intdiv($line, 2)); };
$unread = function () use ($bob, $long): int {
	foreach (new MultiConversation(array('participant_user_id' => (int)$bob->key, 'deleted' => false)) as $c) {
		if ((int)$c->key === (int)$long->key) return (int)$c->unread_count;
	}
	return -1;
};

check($unread() === 120, 'all of it is unread', (string)$unread());
check($opened('offset=50') === range(21, 70), 'a page further on is the fifty before the last fifty, oldest first', json_encode($opened('offset=50')));
check($read_to() === $at(70) && $unread() === 49, 'opening that page marks read as far as it shows, and no further', $read_to() . ' ' . $unread());
check($opened('') === range(71, 120), 'the conversation opens on the last fifty, in the order they were said', json_encode($opened('')));
check($read_to() === $at(120) && $unread() === 0, 'which marks all of it read', $read_to() . ' ' . $unread());
check($opened('offset=100') === range(1, 20), 'the first messages are on the last page', json_encode($opened('offset=100')));
check($read_to() === $at(120), 'and going back over them unreads nothing', $read_to());

$html = $page($bob, 'views/profile/conversation.php', '/profile/conversation?id=' . $long->key);
check(strpos($html, 'Load older messages') !== false && strpos($html, 'offset=50') !== false && strpos($html, 'Load newer messages') === false,
	'the first page links to the older ones, and to none newer');
$html = $page($bob, 'views/profile/conversation.php', '/profile/conversation?id=' . $long->key . '&offset=100');
check(strpos($html, 'Load newer messages') !== false && strpos($html, 'offset=50') !== false && strpos($html, 'Load older messages') === false,
	'the last page links back to the newer ones, and to none older');

// The phone apps' action. An app that asks for no page is answered with the
// oldest one, as every installed one expects.
$thread = function (array $page) use ($bob, $long, $as): array {
	$as($bob);
	$r = harness_call_logic('logic/conversation_thread_logic.php', 'conversation_thread_logic', array('conversation_id' => (int)$long->key) + $page);
	$ids = array_column($r->data['messages'], 'message_id');
	return array(array_map(function ($m) { return (int)substr($m['body'], 5); }, $r->data['messages']), $r->data['has_more'], $ids ? $ids[0] : 0);
};
list($lines, $more) = $thread(array());
check($lines === range(1, 50) && $more === true, 'the thread action, asked for no page, answers the first fifty', json_encode(array($lines, $more)));
list($lines, $more) = $thread(array('after' => $at(119)));
check($lines === array(120) && $more === false, 'and what came after a time', json_encode(array($lines, $more)));
list($lines, $more, $first) = $thread(array('newest' => true));
check($lines === range(71, 120) && $more === true, 'asked for the newest, the last fifty, oldest first, and that there are more', json_encode(array($lines, $more)));
$now = $read_to();
check($now < $at(1) && $now > gmdate('Y-m-d H:i:s', time() - 60), 'which marks it read up to now', $now);
$db->prepare("UPDATE cnp_conversation_participants SET cnp_last_read_time = '2029-01-01 00:00:00' WHERE cnp_cnv_conversation_id = ? AND cnp_usr_user_id = ?")->execute(array((int)$long->key, (int)$bob->key));
list($lines, $more, $first) = $thread(array('before_message_id' => $first));
check($lines === range(21, 70) && $more === true, 'the page before its first message misses none, not even the one of the same second', json_encode(array($lines, $more)));
list($lines, $more, $first) = $thread(array('before_message_id' => $first));
check($lines === range(1, 20) && $more === false, 'and the page before that is the rest', json_encode(array($lines, $more)));
check($read_to() === '2029-01-01 00:00:00', 'paging back marks nothing read', $read_to());
list($lines, $more) = $thread(array('before_message_id' => (int)$message->key));
check($lines === array() && $more === false, 'a message of another conversation names no page here', json_encode(array($lines, $more)));

$quiet = $room($alice, $bob);
$as($bob);
$r = harness_call_logic('logic/conversation_logic.php', 'conversation_logic', array('id' => (int)$quiet->key), 'GET');
check($r->error === null && $r->data['messages'] === array() && $quiet->participant_row((int)$bob->key)->get('cnp_last_read_time') !== null,
	'a conversation with nothing in it opens, and is read');

// =====================================================================
section('An admin deletes with a button, never with a link');

$doomed = $room($alice, $bob);
$line = $doomed->add_message($alice->key, 'to be deleted');
$ask = function (string $how, array $fields) use ($admin, $doomed, $line): array {
	harness_page_in_child('adm/admin_conversation.php', array($how => $fields, 'user' => (int)$admin->key, 'level' => 10));
	return array((new Message($line->key, TRUE))->get('msg_delete_time') !== null, (new Conversation($doomed->key, TRUE))->get('cnv_delete_time') !== null);
};
$delete_line = array('action' => 'delete_message', 'cnv_conversation_id' => (int)$doomed->key, 'msg_message_id' => (int)$line->key);
$delete_all = array('action' => 'delete_conversation', 'cnv_conversation_id' => (int)$doomed->key);
check($ask('get', $delete_line) === array(false, false) && $ask('get', $delete_all) === array(false, false), 'a link with either action deletes neither');
check($ask('post', $delete_line) === array(true, false), 'the message\'s Delete button deletes that message', json_encode($ask('post', $delete_line)));
check($ask('post', $delete_all) === array(true, true), 'and Delete Conversation the conversation');

unset($_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION['loggedin']);
// =====================================================================
section('A member\'s own message is not unread');

$carol = make_user('PagesCarol' . $run);
$dave  = make_user('PagesDave' . $run);
$chat = $room($carol, $dave);
/** Is $viewer's one conversation marked unread? On the four places that say. */
$marked = function (User $viewer) use ($page, $as): array {
	$inbox = $page($viewer, 'views/profile/conversations.php', '/profile/conversations');
	// The dashboard declares its own functions, so each opening has a process of its own.
	list($home) = harness_page_in_child('views/profile/profile.php', array('uri' => '/profile', 'user' => (int)$viewer->key, 'level' => (int)$viewer->get('usr_permission'), 'settings' => array('messaging_active' => '1')));
	$as($viewer);
	$list = harness_call_logic('logic/conversation_list_logic.php', 'conversation_list_logic', array());
	$dash = harness_call_logic('logic/profile_dashboard_logic.php', 'profile_dashboard_logic', array());
	return array(
		'inbox'          => strpos($inbox, 'msg-row-unread') !== false,
		'dashboard'      => strpos($home, 'Are you there?') !== false ? (bool)preg_match('/jy-profile-feedrow[^"]* is-unread/', $home) : 'not shown',
		'list action'    => $list->data['conversations'][0]['unread'] ?? null,
		'summary action' => $dash->data['recent_conversations'][0]['unread'] ?? null,
	);
};
$everywhere = function (bool $yes): array { return array_fill_keys(array('inbox', 'dashboard', 'list action', 'summary action'), $yes); };
$chat->add_message($carol->key, 'Are you there?');
check($marked($carol) === $everywhere(false), 'one she has just written is not, before she has ever opened it', json_encode($marked($carol)));
check($marked($dave) === $everywhere(true), 'it is for the person she wrote to', json_encode($marked($dave)));

harness_finish();
