<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('data/content_versions_class.php'));

class EmailTemplateException extends SystemBaseException {}

class EmailTemplate extends SystemBase {	public static $prefix = 'emt';
	public static $tablename = 'emt_email_templates';
	public static $access_class = 'content';
	public static $pkey_column = 'emt_email_template_id';

	const TEMPLATE_TYPE_OUTER = 1;
	const TEMPLATE_TYPE_INNER = 2;
	const TEMPLATE_TYPE_FOOTER = 3;

	/**
	 * The templates a mail that opens an account or a document is made of: the
	 * three that carry a one-time code, the frame and footers every such mail is
	 * put in, and the blank one that finished bodies with a private link of
	 * their own go through (a signing link, a licence key).
	 * Who writes one of them can send that code or link to themselves, so they
	 * are written at the level of a key, not of a page (authenticate_write()).
	 */
	const PRIVATE_LINK_TEMPLATES = array(
		'activation_content', 'forgotpw_content', 'email_change_content',
		'default_outer_template', 'default_footer', 'blank_template', 'blank_footer',
	);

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
	    'emt_email_template_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'emt_name' => array('type'=>'varchar(100)', 'required'=>true),
	    'emt_type' => array('type'=>'int2'),
	    'emt_subject' => array('type'=>'varchar(255)'),
	    'emt_body' => array('type'=>'text'),
	    'emt_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'emt_update_time' => array('type'=>'timestamp(6)', 'default'=>'now()', 'stamp_on_save'=>true),
	    'emt_delete_time' => array('type'=>'timestamp(6)'),
	);

private function _check_for_duplicate_email_template() {
		$count = new MultiEmailTemplate(array(
			'email_template_name' => $this->get('emt_name'),
		));
		
		return $count->first();
	}		

	function prepare() {
		
		//CHECK FOR DUPLICATES
		if(!$this->key){
			if($this->_check_for_duplicate_email_template()){
				throw new EmailTemplateException(
				'There is a template of this name already.');
			}
		}
		// One left open stops every email made of the template, a password reset
		// among them, and only the people waiting for it would notice.
		if ((int)$this->get('emt_type') !== self::TEMPLATE_TYPE_OUTER && ($this->value_changes('emt_body') || $this->value_changes('emt_type'))) {
			$fault = EmailTemplateRenderer::fault_in((string)$this->get('emt_body'));
			if ($fault !== null) {
				throw new EmailTemplateException($fault);
			}
		}

	}

	/** Whether mail that carries a private link is made with the template of this name. */
	public static function carries_private_links(string $name): bool {
		return in_array($name, self::PRIVATE_LINK_TEMPLATES, true)
			// The frame EmailSender::quickSend() puts a finished body in.
			|| ($name !== '' && $name === (string)Globalvars::get_instance()->get_setting('default_email_template', false, true));
	}

	/**
	 * A template that carries private links needs the level of a key, by the
	 * name it has and by the name it is given: renaming another into its place
	 * is writing it. A delete asks this too.
	 */
	function authenticate_write($data) {
		parent::authenticate_write($data);
		foreach (array_unique(array((string)$this->access_stored('emt_name'), (string)$this->get('emt_name'))) as $name) {
			if (self::carries_private_links($name) && !Access::allows('keys:write', (int)($data['current_user_permission'] ?? 0))) {
				throw new SystemAuthenticationError('The template ' . $name . ' is part of the mails that carry password and sign-in links, '
					. 'so changing it needs level ' . Access::level('keys:write') . '.');
			}
		}
	}

	function save($debug=false) {
		if($this->key){
			//SAVE THE OLD VERSION IN THE CONTENT_VERSION TABLE
			// This save's own rule first: the version below is its bookkeeping.
			$this->guard_raw_write('write');
			ContentVersion::NewVersion(ContentVersion::TYPE_EMAIL_TEMPLATE, $this->key, $this->access_stored('emt_body'), $this->access_stored('emt_name'), $this->access_stored('emt_name'),
				(string)$this->access_stored('emt_subject'));
		}
		
		parent::save($debug);
	}

	/** Its saved versions go with it. */
	function permanent_delete($debug = false) {
		return ContentVersion::delete_with(ContentVersion::TYPE_EMAIL_TEMPLATE, $this->key, function () use ($debug) { return parent::permanent_delete($debug); }, $debug);
	}

}

class MultiEmailTemplate extends SystemMultiBase {
	protected static $model_class = 'EmailTemplate';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $entry) {
			$option_display = $entry->get('emt_name');
			$items[$entry->key] = $option_display;
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        
        if (isset($this->options['email_template_id'])) {
            $filters['emt_email_template_id'] = [$this->options['email_template_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['email_template_name'])) {
            $filters['emt_name'] = [$this->options['email_template_name'], PDO::PARAM_STR];
        }
    
        if (isset($this->options['template_type'])) {
            $filters['emt_type'] = [$this->options['template_type'], PDO::PARAM_STR];
        }

        return $this->_get_resultsv2('emt_email_templates', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
