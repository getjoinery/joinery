<?php
/**
 * API action: messenger/messenger_action — the small things a member does to a
 * conversation or a message.
 *
 * POST /api/v1/action/messenger/messenger_action (browser session). Params:
 *   action           one of open | open_remote | reachability | mute | unmute
 *                    | delete | mark_read | react | delete_message | protection
 *   conversation_id  for everything but `open`
 *   to               for `open` — the member to start (or resume) a 1:1 with
 *   message_id       for react / delete_message
 *   emoji            for react
 *   protection_level for protection — the rung to raise to
 *   sealed_exits_only for protection — 1 turns on Nothing leaves unsealed
 *
 * `delete` is the member clearing a conversation out of their own inbox — the
 * conversation itself and everyone else's copy are untouched, and a new message
 * brings it back. Leaving a group is a membership change and lives in
 * messenger_group.
 *
 * @version 1.2.2
 * @changelog 1.2.2 - email_url comes from MessengerFederation::emailUrl()
 * @changelog 1.2.1 - opening a conversation, reacting and delete-for-everyone run under rule_checked_write()
 * @changelog 1.2.0 - protection turns on the Nothing leaves unsealed add-on (sealed_exits_only)
 * @changelog 1.1.0 - Reachability spec: local addresses resolve internally (R1), `fresh` re-checks past the capability cache (rate-limited)
 */


function messenger_action_logic(array $input): LogicResult {

	try {
		$user_id = Messenger::requireMember();
	} catch (MessengerRefusal $e) {
		return LogicResult::error($e->getMessage());
	}

	$action = isset($input['action']) ? (string)$input['action'] : '';

	// `open` is the only action that does not start from an existing
	// conversation — it is how a member begins one.
	if ($action === 'open') {
		$to = isset($input['to']) ? (int)$input['to'] : 0;
		if ($to === $user_id) {
			return LogicResult::error('You cannot message yourself.');
		}
		if (!$to || !User::check_if_exists($to)) {
			return LogicResult::error('That member does not exist.');
		}
		try {
			// requireMember() and the recipient check above admit opening a 1:1;
			// the conversation and the other person's row are not the caller's.
			$conversation = SystemBase::rule_checked_write(function () use ($user_id, $to) {
				return Conversation::get_or_create_conversation($user_id, $to);
			});
		} catch (ConversationException $e) {
			return LogicResult::error($e->getMessage());
		}
		return LogicResult::render(array(
			'action'          => $action,
			'conversation_id' => (int)$conversation->key,
			'conversation'    => Messenger::conversationPayload($conversation, $user_id),
		));
	}

	// Opening a conversation with someone on another Joinery instance, and
	// asking beforehand whether that is even possible. Both live before the
	// conversation lookup because neither starts from one.
	if ($action === 'reachability' || $action === 'open_remote') {
		$address = strtolower(trim((string)($input['address'] ?? '')));
		$email_url = MessengerFederation::emailUrl($address);

		// An address on this site's own mail domains resolves internally and
		// never goes over the wire (spec R1). It either names a member — one
		// live holder of that mailbox — or it is email-only, exactly like a
		// domain that publishes nothing.
		$domain = DirectProtocol::domainOf($address);
		if ($domain !== '' && MessengerFederation::localDomain($domain)) {
			$member = MessengerFederation::resolveLocalMember($address);
			if ($action === 'reachability') {
				return LogicResult::render(array(
					'action'       => 'reachability',
					'address'      => $address,
					'reachable'    => $member !== null,
					'reason'       => $member !== null ? ''
						: 'That address cannot be reached by chat. You can send an email instead.',
					'local_member' => $member,
					'email_url'    => $email_url,
				));
			}
			if ($member === null) {
				return LogicResult::error('That address cannot be reached by chat. You can send an email instead.');
			}
			if ($member['user_id'] === $user_id) {
				return LogicResult::error('You cannot message yourself.');
			}
			try {
				$local_id = (int)$member['user_id'];
				$conversation = SystemBase::rule_checked_write(function () use ($user_id, $local_id) {
					return Conversation::get_or_create_conversation($user_id, $local_id);
				});
			} catch (ConversationException $e) {
				return LogicResult::error($e->getMessage());
			}
			return LogicResult::render(array(
				'action'          => 'open_remote',
				'conversation_id' => (int)$conversation->key,
				'conversation'    => Messenger::conversationPayload($conversation, $user_id),
			));
		}

		// A member-triggered re-check resolves past the capability cache, so a
		// blip's cached "no" cannot answer for the retry. Over the cap it
		// quietly falls back to the cached answer — never an error.
		$fresh = !empty($input['fresh']);
		if ($fresh && !RequestLogger::check_rate_limit('messenger_fresh_check', 10, 300)) {
			$fresh = false;
		}
		if ($fresh) {
			RequestLogger::log('messenger_fresh_check', 'fresh_reachability', true);
		}

		// Our own half of the handshake, checked before the recipient's: the
		// recipient verifies our signature against the key OUR domain
		// publishes in DNS, so an unpublished sender fails every send however
		// reachable the other side is. This is our state, not theirs — the
		// reason says so plainly, email still works meanwhile, and Check
		// again re-resolves this half past the cache too, so an operator who
		// just published is not stuck behind the negative cache.
		$sender_address = MessengerFederation::addressFor($user_id);
		if ($sender_address !== null && !MessengerFederation::senderPublished($sender_address, $fresh)) {
			$our_reason = 'This site\'s Joinery Direct DNS records are not published yet. You can send an email instead.';
			if ($action === 'reachability') {
				return LogicResult::render(array(
					'action'    => 'reachability',
					'address'   => $address,
					'reachable' => false,
					'reason'    => $our_reason,
					'email_url' => $email_url,
				));
			}
			return LogicResult::error($our_reason);
		}

		$reach = MessengerFederation::reachability($address, $fresh);

		if ($action === 'reachability') {
			return LogicResult::render(array(
				'action'    => 'reachability',
				'address'   => $address,
				'reachable' => $reach['reachable'],
				'reason'    => $reach['reason'],
				// The honest alternative, offered rather than silently taken.
				'email_url' => $email_url,
			));
		}

		if (!$reach['reachable']) {
			return LogicResult::error($reach['reason']);
		}
		if (MessengerFederation::addressFor($user_id) === null) {
			return LogicResult::error('You need a Joinery email address on this site before you can chat across sites.');
		}

		$conversation = Conversation::find_remote_conversation($user_id, $address);
		if ($conversation === null) {
			try {
				// Reachability and the member's own address are checked above.
				$conversation = SystemBase::rule_checked_write(function () use ($user_id, $address) {
					return Conversation::create_remote_conversation($user_id, $address);
				});
			} catch (ConversationException $e) {
				return LogicResult::error($e->getMessage());
			}
		}
		return LogicResult::render(array(
			'action'          => 'open_remote',
			'conversation_id' => (int)$conversation->key,
			'conversation'    => Messenger::conversationPayload($conversation, $user_id),
		));
	}

	try {
		$conversation = Messenger::conversationFor($input['conversation_id'] ?? 0, $user_id);
	} catch (MessengerRefusal $e) {
		return LogicResult::error($e->getMessage());
	}

	switch ($action) {
		case 'mute':
		case 'unmute':
			$row = $conversation->participant_row($user_id);
			$row->set('cnp_is_muted', $action === 'mute');
			$row->save();
			break;

		case 'delete':
			$row = $conversation->participant_row($user_id);
			$row->set('cnp_delete_time', gmdate('Y-m-d H:i:s'));
			$row->save();
			$_SESSION['message_unread_count'] = null;
			break;

		case 'mark_read':
			Messenger::markRead($conversation, $user_id);
			break;

		case 'react':
			return messenger_action_react($conversation, $user_id, $input);

		case 'delete_message':
			return messenger_action_delete_message($conversation, $user_id, $input);

		case 'protection':
			return messenger_action_protection($conversation, $user_id, $input);

		default:
			return LogicResult::error('Unknown action.');
	}

	return LogicResult::render(array(
		'action'          => $action,
		'conversation_id' => (int)$conversation->key,
		'unread_total'    => Conversation::get_unread_count($user_id),
	));
}

/** Tap an emoji on a message; tapping the same one again takes it back off. */
function messenger_action_react(Conversation $conversation, int $user_id, array $input): LogicResult {
	$message_id = isset($input['message_id']) ? (int)$input['message_id'] : 0;
	if (!$message_id || !Message::check_if_exists($message_id)) {
		return LogicResult::error('That message is no longer here.');
	}
	$message = new Message($message_id, TRUE);
	if ((int)$message->get('msg_cnv_conversation_id') !== (int)$conversation->key) {
		return LogicResult::error('That message is no longer here.');
	}
	if ($message->get('msg_delete_time')) {
		return LogicResult::error('That message was deleted.');
	}

	try {
		// The caller is in the conversation (conversationFor()) and the message
		// is in it (above); toggling off destroys their own reaction row, which
		// an owner's level does not reach.
		$now_on = SystemBase::rule_checked_write(function () use ($message_id, $user_id, $input) {
			return MessageReaction::toggle($message_id, $user_id, $input['emoji'] ?? '');
		});
	} catch (MessageReactionException $e) {
		return LogicResult::error($e->getMessage());
	}

	messenger_action_federate_control($conversation, $user_id, array(
		'type'     => MessengerFederation::TYPE_REACTION,
		'cnv_guid' => (string)$conversation->get('cnv_guid'),
		'msg_guid' => (string)$message->get('msg_guid'),
		'emoji'    => MessageReaction::normalize_emoji($input['emoji'] ?? ''),
		'on'       => $now_on,
	));

	$reactions = Messenger::reactionsFor(array($message_id), $user_id);

	return LogicResult::render(array(
		'action'     => 'react',
		'message_id' => $message_id,
		'is_on'      => $now_on,
		'reactions'  => $reactions[$message_id] ?? array(),
	));
}

/**
 * Delete-for-everyone.
 *
 * Only the sender, and only their own message. The row is soft-deleted and the
 * thread renders a tombstone rather than closing the gap — the people who
 * already read it know something was there, which is the honest thing to show.
 */
function messenger_action_delete_message(Conversation $conversation, int $user_id, array $input): LogicResult {
	$message_id = isset($input['message_id']) ? (int)$input['message_id'] : 0;
	if (!$message_id || !Message::check_if_exists($message_id)) {
		return LogicResult::error('That message is no longer here.');
	}
	$message = new Message($message_id, TRUE);
	if ((int)$message->get('msg_cnv_conversation_id') !== (int)$conversation->key) {
		return LogicResult::error('That message is no longer here.');
	}
	if ((int)$message->get('msg_usr_user_id_sender') !== $user_id) {
		return LogicResult::error('You can only delete your own messages.');
	}
	if ($message->get('msg_message_type') === Conversation::TYPE_SYSTEM) {
		return LogicResult::error('That is a record of something that happened, not a message.');
	}

	if (!$message->get('msg_delete_time')) {
		$message->set('msg_delete_time', gmdate('Y-m-d H:i:s'));

		// The conversation changed, so its list row has to be recomputed — a
		// preview still quoting a deleted message is the one place a tombstone
		// would fail to hide what it says.
		$conversation->set('cnv_update_time', gmdate('Y-m-d H:i:s'));

		// The sender's own message (checked above) in a conversation they are
		// in (conversationFor()); the conversation row has no owner, and a
		// protected conversation's message takes no generic write.
		SystemBase::rule_checked_write(function () use ($message, $conversation) {
			$message->save();
			$conversation->save();
		});

		messenger_action_federate_control($conversation, $user_id, array(
			'type'     => MessengerFederation::TYPE_DELETE,
			'cnv_guid' => (string)$conversation->get('cnv_guid'),
			'msg_guid' => (string)$message->get('msg_guid'),
		));
	}

	return LogicResult::render(array(
		'action'     => 'delete_message',
		'message_id' => $message_id,
	));
}

/**
 * Tell the other instance about a reaction or a delete.
 *
 * Best-effort by design: these are small corrections to something already
 * delivered, so a failure costs a missing chip on the far side rather than a
 * lost message, and queueing them would build a retry system for the least
 * important payload on the wire.
 */
function messenger_action_federate_control(Conversation $conversation, int $user_id, array $header): void {
	if (!$conversation->is_federated()) {
		return;
	}
	MessengerFederation::sendControl($conversation, $header, $user_id);
}

/**
 * Read or raise a conversation's protection.
 *
 * With neither `protection_level` nor `sealed_exits_only` this reports the
 * current state and what would stand in the way of raising — which is what
 * the picker needs to show before the member commits to something that cannot
 * be undone.
 *
 * With a level, it raises; with `sealed_exits_only` set, it turns on Nothing
 * leaves unsealed (after the raise, when both arrive together). Any participant
 * may do either; nobody may lower the level or turn the add-on off.
 */
function messenger_action_protection(Conversation $conversation, int $user_id, array $input): LogicResult {
	$requested = isset($input['protection_level']) ? (string)$input['protection_level'] : '';
	$addon_on  = !empty($input['sealed_exits_only']);

	if ($requested === '' && !$addon_on) {
		$missing = array_values($conversation->members_without_vault());
		return LogicResult::render(array(
			'action'           => 'protection',
			'conversation_id'  => (int)$conversation->key,
			'protection_level' => $conversation->protection_level(),
			'sealed_exits_only' => $conversation->sealed_exits_only(),
			'levels'           => Conversation::LEVELS,
			// Raising to Private needs everyone to hold a vault. Say who is
			// missing one rather than refusing without a reason.
			'members_without_protection' => $missing,
			'can_seal'         => empty($missing),
		));
	}

	try {
		if ($requested !== '') {
			$conversation->raise($requested, $user_id);
		}
		if ($addon_on) {
			$conversation->turn_on_sealed_exits_only($user_id);
		}
	} catch (ConversationException $e) {
		return LogicResult::error($e->getMessage());
	} catch (VaultLockedException $e) {
		return LogicResult::error('Unlock your vault first, then set the protection level.');
	}

	$conversation->load();

	return LogicResult::render(array(
		'action'           => 'protection',
		'conversation_id'  => (int)$conversation->key,
		'protection_level' => $conversation->protection_level(),
		'sealed_exits_only' => $conversation->sealed_exits_only(),
		'conversation'     => Messenger::conversationPayload($conversation, $user_id),
	));
}

function messenger_action_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'requires_session' => true,
		'requires_setting' => 'messenger_active',
		'description' => 'Open a 1:1, mute/unmute, remove a conversation from your own inbox, mark it read, react to a message, delete your own message for everyone, or raise a conversation\'s protection (level, and the Nothing leaves unsealed add-on).',
		'input' => array(
			'action'          => array('type' => 'string', 'required' => true,  'label' => 'Action'),
			'conversation_id' => array('type' => 'int',    'required' => false, 'label' => 'Conversation'),
			'to'              => array('type' => 'int',    'required' => false, 'label' => 'Member to open a 1:1 with'),
			'message_id'      => array('type' => 'int',    'required' => false, 'label' => 'Message'),
			'emoji'           => array('type' => 'string', 'required' => false, 'label' => 'Reaction emoji'),
			'protection_level' => array('type' => 'string', 'required' => false, 'label' => 'Protection level to raise to'),
			'sealed_exits_only' => array('type' => 'bool',  'required' => false, 'label' => 'Turn on Nothing leaves unsealed (Private only, cannot be turned off)'),
			'address'         => array('type' => 'string', 'required' => false, 'label' => 'Address to reach (reachability / open_remote)'),
			'fresh'           => array('type' => 'int',    'required' => false, 'label' => 'Re-check past the reachability cache (rate-limited)'),
		),
	);
}
?>
