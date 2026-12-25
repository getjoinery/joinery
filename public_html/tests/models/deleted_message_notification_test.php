<?php
/** @joinery-test
 * name: deleted_message_notification
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [data/messages_class.php, data/notifications_class.php, data/conversations_class.php]
 */
/**
 * A message deleted for everyone is not kept by the notifications that quoted
 * it: Message::save() takes the words out of each recipient's row. Another
 * message's notification keeps its text; a message removed for good takes its
 * notifications along.
 *
 * Run: php tests/run.php test-db --filter=deleted_message_notification
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$ann = make_user('DmnAnn');
$ben = make_user('DmnBen');
$cat = make_user('DmnCat');
$room = Conversation::create_conversation(array($ann->key, $ben->key, $cat->key), harness_fixture_name('withdrawn words'),
	array('admin_user_id' => $ann->key));
harness_register_model('Conversation', $room->key);

/** The text of each notification a person has from Ann, oldest first. */
$told = function (User $person) use ($ann): array {
	$texts = array();
	foreach (new MultiNotification(array('user_id' => (int)$person->key, 'source_usr_user_id' => (int)$ann->key),
			array('ntf_notification_id' => 'ASC')) as $n) {
		$texts[] = (string)$n->get('ntf_body');
	}
	return $texts;
};

section('Deleted for everyone');
$secret = $room->add_message($ann->key, 'the code is 4711');
$other = $room->add_message($ann->key, 'see you at noon');
check($told($ben) === array('the code is 4711', 'see you at noon'), 'a notification quotes the message', json_encode($told($ben)));

$secret->set('msg_delete_time', gmdate('Y-m-d H:i:s'));
$secret->save();
$now = array('This message was deleted.', 'see you at noon');
check($told($ben) === $now && $told($cat) === $now, 'its words go from every recipient, and no other message\'s do',
	json_encode(array($told($ben), $told($cat))));

section('Brought back');
$secret->set('msg_delete_time', null);
$secret->save();
check($told($ben) === array('Open Messages to read it.', 'see you at noon'), 'the notification says where to read it', json_encode($told($ben)));

section('An ordinary save');
$other->set('msg_delivery_attempts', 1);
$other->save();
check($told($ben)[1] === 'see you at noon', 'leaves the words alone');

section('Removed for good');
$other->permanent_delete();
check($told($ben) === array('Open Messages to read it.'), 'the notification goes with its message', json_encode($told($ben)));

harness_finish();
