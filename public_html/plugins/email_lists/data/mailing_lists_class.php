<?php

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/email_templates_class.php'));
require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

class MailingListException extends SystemBaseException {}
class DisplayableMailingListException extends MailingListException implements DisplayableErrorMessage {}
class DisplayablePermanentMailingListException extends MailingListException implements DisplayablePermanentErrorMessage {}

/**
 * MailingList — a list people subscribe to, at /lists/{link}.
 *
 * @version 1.4 - a welcome email that cannot be sent no longer fails the sign-up, which has been saved by then
 * @version 1.3 - nor is a disabled account counted, or among the people a campaign goes to
 * @version 1.2 - a closed account is no subscriber (the registrants' consented filter)
 * @version 1.1 - $url_area (the lists area) in place of /list/; RESERVED_SLUGS refused in prepare() when the link is set
 */
class MailingList extends SystemBase {	public static $prefix = 'mlt';
	public static $tablename = 'mlt_mailing_lists';
	public static $access_class = 'content';
	public static $pkey_column = 'mlt_mailing_list_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;
	public static $public_area_settings = array('mailing_lists_active');

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return (bool)$this->get('mlt_is_active') && $this->get('mlt_visibility') != self::VISIBILITY_PRIVATE && !$this->get('mlt_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('active' => TRUE, 'visibility' => self::VISIBILITY_PUBLIC, 'deleted' => FALSE);
	}
	// A list's page is /lists/{link}, at the word the site gave the lists area
	// (SystemBase::get_url(), specs/plugin_page_addresses.md §2.7).
	public static $url_area = array('email_lists', 'lists', '');

	/**
	 * Links a list may not take: the lists area's fixed pages, which sit beside
	 * the lists at /lists/{link} (specs/plugin_page_addresses.md §3).
	 */
	const RESERVED_SLUGS = array('confirm');

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Mailing lists users can subscribe to. Pair with MailingListRegistrant for membership.';
	public static $ai_excluded_fields = ['mlt_provider_list_id'];

	protected static $foreign_key_actions = [
		'mlt_emt_email_template_id' => ['action' => 'prevent', 'message' => 'Cannot delete email template - mailing lists exist'],
		'mlt_fil_file_id' => ['action' => 'null'],
	];
	
	const VISIBILITY_PRIVATE = 0;  //NOT LISTED ANYWHERE FOR SUBSCRIPTION, MUST BE SIGNED UP BY AN ADMIN
	const VISIBILITY_PUBLIC = 1;  //LISTED ON /LISTS
	const VISIBILITY_PUBLIC_UNLISTED = 2;  //NOT LISTED ON /LISTS BUT AVAILABLE TO REGISTER WITH THE LINK

	/**
	 * The mailing lists the sitemap and SEO inventory list: active, public and not deleted, while mailing lists are switched on. list_logic also shows an unlisted list to anyone with its link; an unlisted list is not advertised, so it is not listed.
	 */
	public static function seo_public_records(): array {
		return SeoPageMetadata::public_link_records('MailingList', 'mlt_is_active = TRUE AND mlt_visibility = ' . self::VISIBILITY_PUBLIC, array('mailing_lists_active'));
	}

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
	    'mlt_mailing_list_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'mlt_name' => array('type'=>'varchar(255)', 'required'=>true),
	    'mlt_description' => array('type'=>'varchar(255)'),
	    'mlt_provider_list_id' => array('type'=>'varchar(255)'),
	    'mlt_visibility' => array('type'=>'int2', 'default'=>0),
	    'mlt_is_active' => array('type'=>'bool'),
	    'mlt_link' => array('type'=>'varchar(255)', 'required'=>true),
	    'mlt_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'mlt_delete_time' => array('type'=>'timestamp(6)'),
	    'mlt_emt_email_template_id' => array('type'=>'int4'),
	    'mlt_fil_file_id' => array('type'=>'int4'),
	    'mlt_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	);

	/**
	 * Refuse a link that is one of the lists area's fixed pages, when the
	 * link is set: a row stored before the rule keeps saving until its owner
	 * renames it.
	 */
	function prepare() {
		$link = strtolower(trim((string)$this->get('mlt_link')));
		if ((!$this->key || in_array('mlt_link', $this->changed_columns(), true))
				&& in_array($link, self::RESERVED_SLUGS, true)) {
			throw new DisplayableMailingListException("The link '$link' is taken by a page of its own; choose another.");
		}
	}

	/**
	 * The people a campaign to this list goes to: confirmed subscribers whose
	 * account still has the address that confirmed (spec email_lists_plugin
	 * §10, consent follows the address) and is not disabled.
	 */

	function get_subscribed_users($return='object'){
		$searches = array();
		$searches['deleted'] = false;
		$searches['mailing_list_id'] = $this->key;
		$searches['consented'] = true;
		$searches['account_enabled'] = true;
		$registrants = new MultiMailingListRegistrant($searches);
		$registrants->load();	
		
		if($return == 'object'){
			$users = new MultiUser(NULL);
			foreach($registrants as $registrant) {
				$user = new User($registrant->get('mlr_usr_user_id'), TRUE);
				$users->add($user);
			}
			return $users;
		}
		else{
			//RETURN AN ARRAY
			$users = array();
			foreach($registrants as $registrant) {
				$users[] = $registrant->get('mlr_usr_user_id');
			}
			return $users;
		}
	}
	
	function count_subscribed_users() {
		$count = new MultiMailingListRegistrant(array(
			'mailing_list_id' => $this->key,
			'deleted' => false,
			'consented' => true,
			'account_enabled' => true,
		));
		
		$numrecords = $count->count_all();
		return $numrecords;
	}
	
	function is_user_in_list($user_id, $search_deleted = false){
		$searches = array();
		$searches['user_id'] = $user_id;
		$searches['mailing_list_id'] = $this->key;
		if(!$search_deleted){
			$searches['deleted'] = false;
		}
		$subscriptions = new MultiMailingListRegistrant($searches);
		$count = $subscriptions->count_all();
		if ($count == 0) {
			return false;
		}
		else{
			$subscriptions->load();
			return $subscriptions->get(0);
		}

	}

	/** True while the user is a subscriber whose confirmed address is still their account's, and the account is not closed. */
	function is_consented($user_id): bool {
		return count(new MultiMailingListRegistrant(array(
			'user_id' => (int)$user_id, 'mailing_list_id' => $this->key, 'deleted' => false, 'consented' => true,
		))) > 0;
	}

	/** Live lists, id => name, for a select's options_from (a task's config field). */
	public static function select_options(): array {
		$lists = new MultiMailingList(array('deleted' => false), array('mlt_name' => 'ASC'));
		return $lists->get_dropdown_array();
	}

	/**
	 * Subscribe a user, with the consent behind it (MailingListRegistrant::
	 * record_consent(): source, and ip, by_user_id, email where known). The
	 * plugin decides whether a subscription is confirmed
	 * (EmailListSubscriptions::request()); this records one that is.
	 * Re-subscribing someone who left rewrites the consent.
	 */
	function add_registrant($usr_user_id, array $consent){
		if(!$this->get('mlt_is_active')){
			throw new MailingListException('You cannot subscribe to an inactive list.');
		}
		if (empty($consent['email'])) {
			$consent['email'] = (string)(new User($usr_user_id, TRUE))->get('usr_email');
		}
		
		if($registrant = $this->is_user_in_list($usr_user_id, true)){
			//IF DELETED, UNDELETE
			if($registrant->get('mlr_delete_time')){
				$registrant->set('mlr_change_time', 'now()');
				$registrant->set('mlr_delete_time', NULL);
				$registrant->record_consent($consent);
				$registrant->prepare();
				$registrant->save();
				$registrant->load();

				$status = $this->sync_subscribe($usr_user_id);
			}
			else if (!$this->is_consented($usr_user_id)) {
				// Subscribed, but the account's address changed since it was
				// confirmed: the new address's confirmation renews the consent.
				$registrant->set('mlr_change_time', 'now()');
				$registrant->record_consent($consent);
				$registrant->save();
				$registrant->load();
				$status = $this->sync_subscribe($usr_user_id);
			}
			else{
				//IF USER IS ALREADY REGISTERED
				throw new MailingListException('This user is already subscribed to this list.');
			}
		}
		else{
			//IF USER IS NOT REGISTERED
			$registrant = new MailingListRegistrant(NULL);
			$registrant->set('mlr_usr_user_id', $usr_user_id);
			$registrant->set('mlr_mlt_mailing_list_id', $this->key);
			$registrant->set('mlr_change_time', 'now()');
			$registrant->set('mlr_delete_time', NULL);
			$registrant->record_consent($consent);
			$registrant->prepare();
			$registrant->save();
			$registrant->load();

			$user = new User($usr_user_id, TRUE);
			// Whoever the mail provider reports was on its list already: a first
			// sync must not greet the whole list.
			if($this->get('mlt_emt_email_template_id') && $user->get('usr_email') && ($consent['source'] ?? '') !== MailingListRegistrant::SOURCE_PROVIDER){
				//SEND WELCOME EMAIL
				// The person is on the list by now, and stays on it when this fails.
				try {
					$template = new EmailTemplate($this->get('mlt_emt_email_template_id'), TRUE);
					EmailSender::sendTemplate($template->get('emt_name'),
						$user->get('usr_email'),
						[
							'subject' => $template->get('emt_subject'),
							'mailing_list' => $this,
							'recipient' => $user->export_as_array()
						]
					);
				} catch (\Exception $e) {
					error_log('MailingList: the welcome email of list ' . $this->key . ' could not be sent: ' . $e->getMessage());
				}
			}
			
			$status = $this->sync_subscribe($usr_user_id);
		}

		require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
		SignalBus::dispatch('newsletter.signup', array(
			'mailing_list_id'   => $this->key,
			'mailing_list_name' => $this->get('mlt_name'),
			'user_id'           => $usr_user_id,
			'source_user_id'    => $usr_user_id,
		));

		return $status;
	}

	function remove_registrant($usr_user_id){
	
		if(!$registrant = $this->is_user_in_list($usr_user_id)){
			//IF USER IS ALREADY REGISTERED
			throw new MailingListException('This user is already unsubscribed from this list.');
		}
		else{

			$search_criteria = array('user_id' => $usr_user_id, 'mailing_list_id'=>$this->key );
			$registrants = new MultiMailingListRegistrant(
				$search_criteria);	
			$registrants->load();
			$registrant = $registrants->get(0);

			$registrant->set('mlr_change_time', 'now()');
			$registrant->save();
			$registrant->soft_delete();
			$status = $this->sync_unsubscribe($usr_user_id);

			return $status;
		}
	}
	
	/**
	 * Push a local subscribe to the configured remote provider.
	 * No-op (returns true) if no provider is configured or the list has no
	 * remote ID. Provider exceptions are logged and turned into a bool so
	 * existing callers (add_registrant) keep their contract.
	 */
	function sync_subscribe($usr_user_id) {
		$provider = MailingListService::getProvider();
		if (!$provider || !$this->get('mlt_provider_list_id')) {
			return true;
		}
		$user = new User($usr_user_id, TRUE);
		// A list provider knows people by address; an account with none has nothing to sync.
		if (!$user->get('usr_email')) {
			return true;
		}
		try {
			// The provider's subscriber id is not kept: nothing reads it, and the
			// provider knows the subscriber by address.
			$provider->subscribe(
				$this->get('mlt_provider_list_id'),
				$user->get('usr_email'),
				$user->get('usr_first_name'),
				$user->get('usr_last_name')
			);
			return true;
		} catch (MailingListProviderException $e) {
			error_log('Mailing list subscribe failed (retryable=' .
				($e->isRetryable() ? 'yes' : 'no') . '): ' . $e->getMessage());
			return false;
		} catch (\InvalidArgumentException $e) {
			error_log('Mailing list subscribe rejected bad input: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Push a local unsubscribe to the configured remote provider.
	 * No-op (returns true) if no provider is configured or the list has no
	 * remote ID.
	 */
	function sync_unsubscribe($usr_user_id) {
		$provider = MailingListService::getProvider();
		if (!$provider || !$this->get('mlt_provider_list_id')) {
			return true;
		}
		$user = new User($usr_user_id, TRUE);
		if (!$user->get('usr_email')) {
			return true;
		}
		try {
			$provider->unsubscribe(
				$this->get('mlt_provider_list_id'),
				$user->get('usr_email')
			);
			return true;
		} catch (MailingListProviderException $e) {
			error_log('Mailing list unsubscribe failed (retryable=' .
				($e->isRetryable() ? 'yes' : 'no') . '): ' . $e->getMessage());
			return false;
		} catch (\InvalidArgumentException $e) {
			error_log('Mailing list unsubscribe rejected bad input: ' . $e->getMessage());
			return false;
		}
	}
	

	// ===== Entity Photo Methods =====

	/**
	 * Set a photo as the primary photo for this mailing list
	 *
	 * @param int $photo_id EntityPhoto ID to set as primary
	 */
	function set_primary_photo($photo_id) {
		// Only one of this mailing list's own photos (EntityPhoto::fileOfPhotoFor()).
		$this->set('mlt_fil_file_id', EntityPhoto::fileOfPhotoFor($photo_id, 'mailing_list', $this->key));
		$this->save();
	}

	/**
	 * Clear the primary photo for this mailing list
	 */
	function clear_primary_photo() {
		$this->set('mlt_fil_file_id', NULL);
		$this->save();
	}

	/**
	 * Get all photos for this mailing list
	 *
	 * @return MultiEntityPhoto
	 */
	function get_photos() {
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'mailing_list', 'entity_id' => $this->key, 'deleted' => false],
			['eph_sort_order' => 'ASC']
		);
		$photos->load();
		return $photos;
	}

	/**
	 * Get the primary photo EntityPhoto object
	 *
	 * @return EntityPhoto|null
	 */
	function get_primary_photo() {
		$file_id = $this->get('mlt_fil_file_id');
		if (!$file_id) return null;
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'mailing_list', 'entity_id' => $this->key, 'file_id' => $file_id, 'deleted' => false],
			[], 1
		);
		$photos->load();
		return $photos->count() > 0 ? $photos->get(0) : null;
	}

	/**
	 * Get picture URL for display
	 *
	 * @param string $size_key Image size key (default 'original')
	 * @return string|false URL or false if no picture
	 */
	function get_picture_link($size_key = 'original') {
		$file_id = $this->get('mlt_fil_file_id');
		if (!$file_id) {
			return false;
		}
		$file = new File($file_id, TRUE);
		return $file->get_url($size_key, 'full');
	}

	/** Its photo links go with it. */
	function permanent_delete($debug = false) {
		return EntityPhoto::delete_with('mailing_list', $this->key, function () use ($debug) { return parent::permanent_delete($debug); }, $debug);
	}
}

class MultiMailingList extends SystemMultiBase {
	protected static $model_class = 'MailingList';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $entry) {
			$option_display = $entry->get('mlt_name');
			if($entry->get('mlt_description')){
				$option_display .= ' - ' . $entry->get('mlt_description');
			}
			$items[$entry->key] = $option_display;
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['mailing_list_id'])) {
			$filters['mlt_mailing_list_id'] = [$this->options['mailing_list_id'], PDO::PARAM_INT];
		}


		if (isset($this->options['active'])) {
			$filters['mlt_is_active'] = $this->options['active'] ? "IS TRUE" : "IS NOT TRUE";
		}

		if (isset($this->options['visibility'])) {
			$filters['mlt_visibility'] = [$this->options['visibility'], PDO::PARAM_INT];
		}

		if (isset($this->options['link'])) {
			$filters['mlt_link'] = [$this->options['link'], PDO::PARAM_STR];
		}

		return $this->_get_resultsv2('mlt_mailing_lists', $filters, $this->order_by, $only_count, $debug);
	}

	// CHANGED: Updated load method

	// NEW: Added count_all method

}

?>
