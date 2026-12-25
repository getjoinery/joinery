<?php
/**
 * API action: conversation_thread — one conversation's messages as JSON.
 *
 * POST /api/v1/action/conversation_thread (session key). Params:
 * conversation_id (existing thread) OR to (compose-mode dedup — returns
 * the existing 1:1 conversation with that user if one exists, otherwise
 * an empty compose-mode payload); and which 50 messages, oldest first:
 *   newest              the last 50. has_more: older ones exist
 *   before_message_id   the 50 before that message. has_more: older ones exist
 *   before / after      the 50 before or after an ISO UTC time
 *   none of these       the first 50. has_more: newer ones exist
 * Marks the conversation read up to now (cnp_last_read_time), except when
 * paging back with before_message_id: those are messages the reader already
 * passed. The participant checks are conversation_logic.php's.
 * A protected conversation's messages are the words while the reader's vault is
 * open, and "Protected message" while it is locked, as in the inbox.
 *
 * @version 1.1.1 - composing to a closed or disabled account is answered as an unknown number is
 * @version 1.1.0 - newest and before_message_id: a client opens on the last messages and pages back; a call with neither is answered as ever
 * @version 1.0.2 - a sealed body is opened through the model, and never answered as stored
 * @version 1.0.1
 */

require_once(__DIR__ . '/../includes/PathHelper.php');

function conversation_thread_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/conversations_class.php'));
	require_once(PathHelper::getIncludePath('data/conversation_participants_class.php'));
	require_once(PathHelper::getIncludePath('data/messages_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::error('Sign in required.');
	}

	$settings = Globalvars::get_instance();
	if (!$settings->get_setting('messaging_active', true, true)) {
		return LogicResult::error('This feature is turned off');
	}

	$current_user_id = $session->get_user_id();

	// Compose-mode dedup: given `to` instead of `conversation_id`.
	if (!isset($input['conversation_id']) && isset($input['to'])) {
		$recipient_id = (int)$input['to'];
		if ($recipient_id == $current_user_id) {
			return LogicResult::error('Cannot message yourself.');
		}
		$dbconnector = DbConnector::get_instance();
		$dblink = $dbconnector->get_db_link();
		$sql = "SELECT cnp1.cnp_cnv_conversation_id
				FROM cnp_conversation_participants cnp1
				JOIN cnp_conversation_participants cnp2
				  ON cnp1.cnp_cnv_conversation_id = cnp2.cnp_cnv_conversation_id
				JOIN cnv_conversations cnv
				  ON cnv.cnv_conversation_id = cnp1.cnp_cnv_conversation_id
				WHERE cnp1.cnp_usr_user_id = ?
				  AND cnp2.cnp_usr_user_id = ?
				  AND cnv.cnv_delete_time IS NULL
				  AND NOT EXISTS (
				      SELECT 1 FROM cnp_conversation_participants cnp3
				      WHERE cnp3.cnp_cnv_conversation_id = cnp1.cnp_cnv_conversation_id
				        AND cnp3.cnp_usr_user_id NOT IN (?, ?)
				  )
				LIMIT 1";
		$q = $dblink->prepare($sql);
		$q->execute([$current_user_id, $recipient_id, $current_user_id, $recipient_id]);
		$row = $q->fetch(PDO::FETCH_ASSOC);

		if (!$row) {
			// A number with no account, and one that is closed or disabled, get
			// one answer; asked after the search, so an old conversation with
			// such an account still opens.
			try {
				Conversation::assert_can_be_messaged(array($recipient_id));
			} catch (ConversationException $e) {
				return LogicResult::error($e->getMessage());
			}
			$recipient = new User($recipient_id, TRUE);
			return LogicResult::render(array(
				'is_compose_mode'    => true,
				'conversation_id'    => null,
				'other_display_name' => $recipient->display_name(),
				'other_user_id'      => $recipient_id,
				'messages'           => array(),
				'has_more'           => false,
			));
		}

		$input['conversation_id'] = $row['cnp_cnv_conversation_id'];
	}

	if (!isset($input['conversation_id'])) {
		return LogicResult::error('You must provide a conversation_id or to.');
	}

	$conversation_id = (int)$input['conversation_id'];

	if (!Conversation::check_if_exists($conversation_id)) {
		return LogicResult::error('Conversation not found.');
	}
	$conversation = new Conversation($conversation_id, TRUE);

	if (!$conversation->has_participant($current_user_id)) {
		return LogicResult::error('You do not have permission to view this conversation.');
	}

	$numperpage = 50;
	$where = array('msg_cnv_conversation_id = ?', 'msg_delete_time IS NULL');
	$params = array($conversation_id);
	$order = 'ASC';

	$before_message_id = (int)($input['before_message_id'] ?? 0);

	if ($before_message_id > 0) {
		// By place, not by time: two messages can share a second.
		$where[] = '(msg_sent_time, msg_message_id) < (SELECT msg_sent_time, msg_message_id FROM msg_messages
				WHERE msg_message_id = ? AND msg_cnv_conversation_id = ?)';
		array_push($params, $before_message_id, $conversation_id);
		$order = 'DESC';
	} elseif (!empty($input['before'])) {
		$where[] = 'msg_sent_time < ?';
		$params[] = (string)$input['before'];
		$order = 'DESC'; // fetch the most recent page below the cursor, then reverse to chronological order
	} elseif (!empty($input['after'])) {
		$where[] = 'msg_sent_time > ?';
		$params[] = (string)$input['after'];
		$order = 'ASC';
	} elseif (!empty($input['newest'])) {
		$order = 'DESC';
	}

	$dbconnector = DbConnector::get_instance();
	$dblink = $dbconnector->get_db_link();
	$sql = 'SELECT msg_message_id, msg_usr_user_id_sender, msg_body, msg_sent_time,
				msg_content_sealed, msg_cnv_conversation_id
			FROM msg_messages
			WHERE ' . implode(' AND ', $where) . '
			ORDER BY msg_sent_time ' . $order . ', msg_message_id ' . $order . '
			LIMIT ' . ($numperpage + 1);
	$q = $dblink->prepare($sql);
	$q->execute($params);
	$rows = $q->fetchAll(PDO::FETCH_ASSOC);

	$has_more = count($rows) > $numperpage;
	$rows = array_slice($rows, 0, $numperpage);
	if ($order === 'DESC') {
		$rows = array_reverse($rows);
	}

	$messages_out = array();
	foreach ($rows as $row) {
		try {
			$body = Message::decryptSealedFieldStatic('msg_body', $row['msg_body'], $row);
		} catch (VaultLockedException $e) {
			$body = 'Protected message';
		}
		$messages_out[] = array(
			'message_id' => (int)$row['msg_message_id'],
			'sender_id'  => (int)$row['msg_usr_user_id_sender'],
			'body'       => $body,
			'time'       => $row['msg_sent_time'],
			'is_mine'    => (int)$row['msg_usr_user_id_sender'] === $current_user_id,
		);
	}

	// Mark the conversation read, unless this is an older page of one already open.
	$participants = new MultiConversationParticipant(
		array('conversation_id' => $conversation_id, 'user_id' => $current_user_id)
	);
	$participants->load();
	$is_muted = false;
	if ($participants->count() > 0) {
		$my_participant = $participants->get(0);
		if (!$before_message_id) {
			$my_participant->set('cnp_last_read_time', gmdate('Y-m-d H:i:s'));
			// Observation: that it was read, on the view that read it.
			SystemBase::server_initiated_write(function () use ($my_participant) { $my_participant->save(); });
		}
		$is_muted = (bool)$my_participant->get('cnp_is_muted');
	}
	$_SESSION['message_unread_count'] = null;

	$other_user = $conversation->get_other_participant($current_user_id);

	return LogicResult::render(array(
		'is_compose_mode'    => false,
		'conversation_id'    => $conversation_id,
		'other_display_name' => $other_user ? $other_user->display_name() : 'Unknown',
		'other_user_id'      => $other_user ? (int)$other_user->key : null,
		'is_muted'           => $is_muted,
		'messages'           => $messages_out,
		'has_more'           => $has_more,
	));
}

function conversation_thread_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => true,
		'description' => 'One conversation\'s messages, 50 to a page: the oldest page, the newest one (newest), or the one before a message (before_message_id); marks it read, except when paging back. Given `to` instead of conversation_id, dedups to an existing 1:1 conversation for compose mode.',
		'input' => [
			'conversation_id' => ['type' => 'int', 'required' => false, 'label' => 'Conversation ID'],
			'to' => ['type' => 'int', 'required' => false, 'label' => 'Recipient user ID (compose mode)'],
			'before' => ['type' => 'string', 'required' => false, 'label' => 'Cursor: messages sent before this time'],
			'after' => ['type' => 'string', 'required' => false, 'label' => 'Cursor: messages sent after this time'],
			'newest' => ['type' => 'bool', 'required' => false, 'label' => 'Open on the newest page instead of the oldest'],
			'before_message_id' => ['type' => 'int', 'required' => false, 'label' => 'Page back from this message'],
		],
	];
}

?>
