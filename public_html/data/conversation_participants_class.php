<?php
/**
 * ConversationParticipant and MultiConversationParticipant classes
 *
 * Tracks who is in each conversation, their read status, and mute preferences.
 *
 * @version 1.3
 * @changelog 1.3 - over the CRUD API a member only marks read or mutes their own row; membership and admin are not writable there
 * @changelog 1.2 - cnp_create_time is stamped when the row is made; it was left empty
 * @changelog 1.1 - cnp_is_admin: group membership and the group name are an
 *   admin's to manage (specs/implemented/joinery_messenger.md).
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class ConversationParticipantException extends SystemBaseException {}

class ConversationParticipant extends SystemBase {
	public static $prefix = 'cnp';


	public static $tablename = 'cnp_conversation_participants';
	public static $access_class = 'personal';
	public static $pkey_column = 'cnp_conversation_participant_id';

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;
	// A member's own row is theirs to mark read or mute. Being in a
	// conversation, and being its admin, come only from the conversation's
	// own actions: a row made or moved here would be a way into any room.
	public static $api_owner_writes = array('update');
	public static $api_unwritable_fields = array('cnp_is_admin', 'cnp_create_time', 'cnp_delete_time');
	public static $api_create_only_fields = array('cnp_cnv_conversation_id');

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'The user\'s participation in a conversation (read state, mute setting). Does not include message bodies.';
	public static $ai_excluded_fields = [];

	protected static $foreign_key_actions = [
		'cnp_usr_user_id' => ['action' => 'permanent_delete'],
		// 'cnv' prefix collides with ContentVersion - name the source explicitly
		'cnp_cnv_conversation_id' => ['action' => 'permanent_delete', 'source_class' => 'Conversation']
	];

	public static $field_specifications = array(
		'cnp_conversation_participant_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		// One membership row per (conversation, member); the inbox and the
		// unread count look a member up by their own column alone.
		'cnp_cnv_conversation_id'         => array('type' => 'int8', 'required' => true, 'unique_with' => array('cnp_usr_user_id')),
		'cnp_usr_user_id'                 => array('type' => 'int4', 'required' => true, 'index' => true),
		'cnp_last_read_time'              => array('type' => 'timestamp(6)'),
		'cnp_is_muted'                    => array('type' => 'bool', 'default' => false),
		// Group admins manage membership and the group name. The creator is one;
		// a 1:1 conversation has no meaningful admin and ignores this.
		'cnp_is_admin'                    => array('type' => 'bool', 'default' => false),
		'cnp_create_time'                 => array('type' => 'timestamp(6)', 'default' => 'now()'),
		'cnp_delete_time'                 => array('type' => 'timestamp(6)'),
	);

	function display_title() {
		return 'Participant #' . $this->key;
	}
}

class MultiConversationParticipant extends SystemMultiBase {
	protected static $model_class = 'ConversationParticipant';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['conversation_id'])) {
			$filters['cnp_cnv_conversation_id'] = [$this->options['conversation_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['user_id'])) {
			$filters['cnp_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}


		return $this->_get_resultsv2('cnp_conversation_participants', $filters, $this->order_by, $only_count, $debug);
	}
}
