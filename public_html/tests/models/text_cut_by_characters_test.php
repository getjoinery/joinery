<?php
/** @joinery-test
 * name: text_cut_by_characters
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/conversations_class.php, public_html/data/messages_class.php, public_html/data/conversation_remote_peers_class.php, public_html/views/profile/conversations.php]
 */
/**
 * A person's text is cut between characters, never inside one: half a
 * character is refused by the database and shows as nothing on a page. A
 * message whose hundredth byte falls inside an accent still notifies. A NUL,
 * which the database ends a text at, is left out and the rest is kept.
 *
 * @version 1.2 - a message with a NUL in it
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$alice = make_user('CutAlice');
$bob = make_user('CutBob');
$conversation = Conversation::create_conversation(array($alice->key, $bob->key), harness_fixture_name('cut'), array('admin_user_id' => $alice->key));
harness_register_model('Conversation', $conversation->key);

section('A message notifies whatever its text');
foreach (array('an accent' => 'é', 'an emoji' => '😀', 'Chinese' => '中') as $what => $char) {
	$body = str_repeat('a', 99) . str_repeat($char, 30);
	$message = $conversation->add_message($alice->key, $body);
	$notices = new MultiNotification(array('user_id' => $bob->key), array('ntf_notification_id' => 'DESC'), 1);
	$notice = $notices->first();
	check($notice !== null && $notice->get('ntf_body') === mb_substr($body, 0, 100), "with $what at the cut, the notice holds a whole text",
		$notice ? json_encode($notice->get('ntf_body'), JSON_INVALID_UTF8_SUBSTITUTE) : 'no notice');
	check(mb_check_encoding($message->display_title(), 'UTF-8') && htmlspecialchars($message->display_title(), ENT_QUOTES, 'UTF-8') !== '', 'and the message has a title');
}

section('A NUL ends no message');
// Saved as the API's create does it: the messenger's own path cleans the text itself.
$message = new Message(NULL);
foreach (array('msg_usr_user_id_sender' => $alice->key, 'msg_cnv_conversation_id' => $conversation->key, 'msg_sent_time' => gmdate('Y-m-d H:i:s'), 'msg_body' => "before\0after") as $column => $value) {
	$message->set($column, $value);
}
$message->save();
$message->load();
harness_register_model('Message', $message->key);
check($message->get('msg_body') === 'beforeafter', 'the words after it are kept', json_encode($message->get('msg_body')));

section('No byte cut where a person\'s text is shown or kept');
$found = array();
foreach (array('data/conversations_class.php', 'data/messages_class.php', 'data/conversation_remote_peers_class.php', 'views/profile/conversations.php',
	'views/video.php', 'adm/admin_conversations.php', 'plugins/joinery_blog/data/comments_class.php', 'plugins/store/views/products.php') as $file) {
	if (preg_match_all('/(?<![A-Za-z0-9_])substr\([^;]*?, *0, *\d{2,}\)/', (string)file_get_contents(PathHelper::getIncludePath($file)), $m)) {
		$found[$file] = $m[0];
	}
}
check($found === array(), 'none in the pages that show one', json_encode($found));

harness_finish();
