<?php

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
$settings = Globalvars::get_instance();
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));	

class EmailException extends SystemBaseException {}
class EmailNotSentException extends EmailException {};

class Email extends SystemBase {	public static $prefix = 'eml';

	public static $tablename = 'eml_emails';
	public static $access_class = 'personal';
	public static $pkey_column = 'eml_email_id';

	protected static $foreign_key_actions = [
		'eml_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'eml_mlt_mailing_list_id' => ['action' => 'null']
	];

	const FORMAT_HTML = 1;
	const FORMAT_PLAINTEXT = 2;
	
	const EMAIL_DELETED = 0;
	const EMAIL_TEMP_CREATED = 2;
	const EMAIL_CREATED = 3;
	const EMAIL_QUEUED = 5;
	const EMAIL_SENT = 10;
	
	const TYPE_TRANSACTIONAL = 1;   // a service notice (is_service_notice())
	const TYPE_MARKETING = 2;

	public $webdir = '';
	public $cdn = '';

		/**
	 * Field specifications define database column properties and validation rules
	 * 
	 * Database schema properties (used by update_database):
	 *   'type' => 'varchar(255)' | 'int4' | 'int8' | 'text' | 'timestamp' | 'bool' | etc.
	 *   'is_nullable' => true/false - Whether NULL values are allowed
	 *   'serial' => true/false - Auto-incrementing field
	 * 
	 * Validation and behavior properties (used by SystemBase):
	 *   'required' => true/false - Field must have non-empty value on save
	 *   'default' => mixed - Default value for new records (applied on INSERT only)
	 *   'zero_on_create' => true/false - Set to 0 when creating if NULL (INSERT only)
	 * 
	 * Note: Timestamp fields are auto-detected based on type for smart_get() and export_as_array()
	 */
	public static $field_specifications = array(
	    'eml_email_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'eml_description' => array('type'=>'varchar(255)'),
	    'eml_usr_user_id' => array('type'=>'int4'),
	    'eml_from_address' => array('type'=>'varchar(255)'),
	    'eml_from_name' => array('type'=>'varchar(255)'),
	    'eml_subject' => array('type'=>'varchar(255)'),
	    'eml_preview_text' => array('type'=>'varchar(255)'),
	    'eml_reply_to' => array('type'=>'varchar(255)'),
	    'eml_message_html' => array('type'=>'text'),
	    'eml_message_plain' => array('type'=>'text'),
	    'eml_message_template_html' => array('type'=>'text'),
	    'eml_message_template_plain' => array('type'=>'text'),
	    'eml_sent_time' => array('type'=>'timestamp(6)'),
	    'eml_status' => array('type'=>'int2'),
	    'eml_scheduled_time' => array('type'=>'timestamp(6)'),
	    'eml_type' => array('type'=>'int2'),
	    'eml_delete_time' => array('type'=>'timestamp(6)'),
	    'eml_mlt_mailing_list_id' => array('type'=>'int4'),
	    // Why a queued campaign is waiting instead of sending (CampaignRules::HELD), or null.
	    'eml_held_reason' => array('type'=>'varchar(255)'),
	);

	//THIS ADDS AN ENTRY TO THE RECIPIENT GROUPS TABLE NAMING A TARGET PROVIDER + REFERENCE
	//THE OP FIELD TELLS THE MAILER WHETHER TO ADD THESE RECIPIENTS TO THE EMAIL OR SUBTRACT THEM WHEN IT'S TIME TO QUEUE THE EMAIL
	function add_recipient_group($provider, $reference_id, $op='add'){

		//MAKE SURE THERE'S ONLY TWO OPERATIONS
		$op = ($op === 'remove') ? 'remove' : 'add';

		$email_recipient_group = new EmailRecipientGroup(NULL);
		$email_recipient_group->set('erg_eml_email_id', $this->key);
		$email_recipient_group->set('erg_provider', $provider);
		$email_recipient_group->set('erg_reference_id', $reference_id);
		$email_recipient_group->set('erg_operation', $op);

		//DON'T ADD IT AGAIN IF IT'S ALREADY THERE
		if(!$email_recipient_group->check_for_duplicate(array('erg_provider', 'erg_reference_id', 'erg_eml_email_id', 'erg_operation'))){
			$email_recipient_group->prepare();
			$email_recipient_group->save();
		}

		return true;
	}
	
	function get_recipient_groups($op=NULL){

		$searches = array(
			'email_id' => $this->key,
		);
		
		//MAKE SURE THERE'S ONLY TWO OPERATIONS
		if($op == 'remove' || $op == 'add'){
			$searches['operation'] = $op;
		}

		$email_recipient_groups = new MultiEmailRecipientGroup($searches);
		
		$email_recipient_groups->load();
		return $email_recipient_groups;
		
	}	

	/**
	 * Who this email goes to, as user ids: every `add` recipient group resolved
	 * through its provider, minus every `remove` group, de-duplicated. A
	 * mailing-list email's audience is its list's subscribers.
	 *
	 * A group whose audience cannot be found (its plugin is off, or its class
	 * does not load) refuses the whole email: an unknown group to add would
	 * send to fewer people than chosen, and an unknown group to remove would
	 * send to the very people who were to be left out.
	 *
	 * @return int[]
	 * @throws CampaignRefusedException
	 */
	function resolve_recipient_user_ids() {
		if ($this->get('eml_mlt_mailing_list_id')) {
			$mailing_list = new MailingList($this->get('eml_mlt_mailing_list_id'), TRUE);
			$ids = $mailing_list->key ? $mailing_list->get_subscribed_users('array') : array();
			return array_values(array_unique(array_map('intval', $ids)));
		}

		$added = array();
		foreach ($this->get_recipient_groups('add') as $recipient_group) {
			$provider = self::audience_or_refuse((string)$recipient_group->get('erg_provider'));
			foreach ($provider->resolve((int)$recipient_group->get('erg_reference_id')) as $uid) {
				$added[] = (int)$uid;
			}
		}

		$removed = array();
		foreach ($this->get_recipient_groups('remove') as $recipient_group) {
			$provider = self::audience_or_refuse((string)$recipient_group->get('erg_provider'));
			foreach ($provider->resolve((int)$recipient_group->get('erg_reference_id')) as $uid) {
				$removed[] = (int)$uid;
			}
		}

		return array_values(array_diff(array_unique($added), array_unique($removed)));
	}

	/** Whether a campaign may go to this account: it exists, is not closed or disabled, and has an address. */
	public static function may_receive(User $user): bool {
		return $user->key && !$user->get('usr_delete_time') && !$user->get('usr_is_disabled')
			&& trim((string)$user->get('usr_email')) !== '';
	}

	/**
	 * Whether this goes to everyone chosen, even someone who opted out of
	 * announcements, with no unsubscribe button: something they need to know,
	 * such as a changed venue. A campaign to a mailing list never is one; its
	 * subscribers can always leave.
	 */
	public function is_service_notice(): bool {
		return (int)$this->get('eml_type') === self::TYPE_TRANSACTIONAL && !$this->get('eml_mlt_mailing_list_id');
	}

	/** Whether the person said no to this: they opted out of announcements, and it is one (not to a list, not a service notice). */
	public function is_refused_by(User $user): bool {
		return !$this->get('eml_mlt_mailing_list_id') && !$this->is_service_notice() && CampaignOptOut::of((int)$user->key) !== null;
	}

	/**
	 * Of these accounts, how many this goes to, how many it would go to had
	 * they not opted out, and how many more have an address the email service
	 * will not deliver to. Accounts no campaign may go to are in none.
	 *
	 * @param int[] $user_ids
	 * @return array{goes_to:int, opted_out:int, unreachable:int}
	 */
	public function count_audience(array $user_ids): array {
		$count = array('goes_to' => 0, 'opted_out' => 0, 'unreachable' => 0);
		$unreachable = array_flip(RefusedAddress::among($user_ids));
		foreach ($user_ids as $user_id) {
			$user = new User($user_id, TRUE);
			if (self::may_receive($user)) {
				$count[$this->is_refused_by($user) ? 'opted_out' : (isset($unreachable[(int)$user->key]) ? 'unreachable' : 'goes_to')]++;
			}
		}
		return $count;
	}

	/** count_audience() in words: '380 (3 more opted out of announcements, 12 more can't be reached)'. */
	public static function audience_text(array $count): string {
		$more = array();
		if ($count['opted_out']) {
			$more[] = $count['opted_out'] . ' more opted out of announcements';
		}
		if ($count['unreachable']) {
			$more[] = $count['unreachable'] . ' more can\'t be reached';
		}
		return $count['goes_to'] . ($more ? ' (' . implode(', ', $more) . ')' : '');
	}

	/** The audience a recipient group names, or a refusal when it cannot be found. */
	private static function audience_or_refuse(string $key): RecipientGroupProvider {
		$provider = RecipientGroupProviderRegistry::get($key);
		if (!$provider) {
			throw new CampaignRefusedException("This email names an audience that is not available here ('" . $key
				. "'). Switch its plugin back on, or remove that group from the email, then send again.");
		}
		return $provider;
	}

	/**
	 * Expand the audience into erc_email_recipients rows and hand the email to
	 * the scheduled sender.
	 *
	 * One row per resolved user who is not already on the email (matched on
	 * address, as EmailRecipient::CheckIfExists does). Someone a campaign may
	 * not go to (may_receive()), or who refused it (is_refused_by()), is skipped.
	 *
	 * With at least one recipient on the email the row is stamped
	 * eml_scheduled_time = now() and eml_status = EMAIL_QUEUED, and the
	 * SendQueuedEmails task picks it up on its next run. With none, the email
	 * is left exactly as it was. This never marks anything sent: delivery
	 * state is the sender's to record, per recipient, as it sends.
	 *
	 * @return int The number of recipients the email has after expansion.
	 */
	function queue() {
		if (!$this->key) {
			throw new EmailException('Save the email before queueing it.');
		}
		// A campaign needs the site's own email provider (spec email_lists_plugin §5).
		$refusal = CampaignRules::refusal();
		if ($refusal !== null) {
			throw new CampaignRefusedException($refusal);
		}

		$count = 0;
		foreach ($this->resolve_recipient_user_ids() as $user_id) {
			$user = new User($user_id, TRUE);
			if (!self::may_receive($user) || $this->is_refused_by($user)) {
				continue;
			}
			if (!EmailRecipient::CheckIfExists($this->key, $user->get('usr_email'))) {
				$recipient = new EmailRecipient(NULL);
				$recipient->set('erc_email', $user->get('usr_email'));
				$recipient->set('erc_usr_user_id', $user->key);
				$recipient->set('erc_name', $user->display_name());
				$recipient->set('erc_eml_email_id', $this->key);
				$recipient->prepare();
				$recipient->save();
			}
			$count++;
		}

		if ($count > 0) {
			$this->set('eml_scheduled_time', 'now()');
			$this->set('eml_status', self::EMAIL_QUEUED);
			$this->save();
		}

		return $count;
	}

	function get_status_text() {
		if($this->get('eml_status') == Email::EMAIL_DELETED) {
			return 'Deleted';
		} else if($this->get('eml_status') == Email::EMAIL_TEMP_CREATED) {
			return 'Temp Created';
		} else if($this->get('eml_status') == Email::EMAIL_CREATED) {
			return 'Created';
		} else if($this->get('eml_status') == Email::EMAIL_QUEUED) {
			return 'Queued';
		} else if($this->get('eml_status') == Email::EMAIL_SENT) {
			return 'Sent';
		}
	}
	
	function mark_all_recipients_sent(){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$sql = 'UPDATE erc_email_recipients SET erc_status='.EmailRecipient::EMAIL_SENT.' WHERE erc_eml_email_id=:erc_eml_email_id';
		try{
			$q = $dblink->prepare($sql);
			$q->bindParam(':erc_eml_email_id', $this->key, PDO::PARAM_INT);
			$count = $q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		}
		catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}
		
		return true;		
	}		

	function get_user() { 
		if (!array_key_exists('user', $this->cached_references)) { 
			$user = new User($this->get('eml_usr_user_id'), TRUE);
			$this->cached_references['user'] = $user;
		} 
		return $this->cached_references['user'];
	}

	function get_tracking_code() { 
		$medium = 'email';
		$source = 'marketing';
		$content = $this->key;
		$campaign = 'sendtofriend';
		return "utm_campaign=$campaign&utm_medium=$medium&utm_source=$source&utm_content=$content";
	}

	function preview($recipient=NULL, $format=self::FORMAT_HTML) { 
		if (is_numeric($recipient)) { 
			$recipient = new EmailRecipient($recipient, TRUE);
		}
		return $this->merge_recipient($recipient, $format);
	}
	
	static function HtmlToText($temphtml) {
		$tempplain = $temphtml;
		$search = "/<style>.*<\/style>/smU";
		$tempplain = preg_replace($search, "", $tempplain);
		$tempplain = str_replace("<br>", "\n", $tempplain);
		$tempplain = str_replace("<br />", "\n", $tempplain);
		$tempplain = str_replace("</p>", "\n", $tempplain);
		$tempplain = str_replace("<BR>", "\n", $tempplain);
		$tempplain = str_replace("<BR />", "\n", $tempplain);
		$tempplain = str_replace("</P>", "\n", $tempplain);
		$tempplain = str_replace("&nbsp;", " ", $tempplain);
		
		$tempplain = str_replace("<h1>", "\n\n", $tempplain);
		$tempplain = str_replace("<h2>", "\n\n", $tempplain);
		$tempplain = str_replace("<h3>", "\n\n", $tempplain);
		$tempplain = str_replace("<h4>", "\n\n", $tempplain);
		$tempplain = str_replace("<li>", "*", $tempplain);
		$tempplain = str_replace("</li>", "\n", $tempplain);
		$tempplain = str_replace("</ul>", "\n\n", $tempplain);	
		$tempplain = str_replace("\t", "", $tempplain);

		$tempplain = preg_replace("/<a.*?href=\"(.*?)\".*?>(.*?)<\/a>/smi", "$2 ($1)", $tempplain);
		
		$tempplain = strip_tags($tempplain);
	
		return $tempplain;
	}	
	
}

class MultiEmail extends SystemMultiBase {
	protected static $model_class = 'Email';

	const SCHEDULED_PAST = 1;
	const SCHEDULED_FUTURE = 2;

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['user_id'])) {
            $filters['eml_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['status'])) {
            $filters['eml_status'] = [$this->options['status'], PDO::PARAM_INT];
        }
        
        
        // Every email addressed to one audience: ['provider' => 'event',
        // 'reference_id' => 12]. Only `add` rows count — an audience named on
        // the remove side of an email was not sent that email.
        if (isset($this->options['recipient_group'])) {
            $rg = $this->options['recipient_group'];
            $provider = isset($rg['provider']) ? (string)$rg['provider'] : '';
            if (!preg_match('/^[a-z0-9_]{1,32}$/', $provider)) {
                throw new InvalidArgumentException('recipient_group needs a provider key');
            }
            $reference_id = (int)($rg['reference_id'] ?? 0);
            $filters['eml_email_id'] = SqlCondition::bind(
                "IN (SELECT erg_eml_email_id FROM erg_email_recipient_groups WHERE erg_provider = ? AND erg_reference_id = ? AND erg_operation = 'add')",
                $provider, $reference_id);
        }

        if (isset($this->options['scheduleddate']) && $this->options['scheduleddate'] == self::SCHEDULED_PAST) {
            $filters['eml_scheduled_time'] = "< NOW()";
        } elseif (isset($this->options['scheduleddate']) && $this->options['scheduleddate'] == self::SCHEDULED_FUTURE) {
            $filters['eml_scheduled_time'] = "> NOW()";
        }

        return $this->_get_resultsv2('eml_emails', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
