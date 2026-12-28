<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class AddressException extends SystemBaseException {}
class DisplayableAddressException extends AddressException implements DisplayableErrorMessage {}
class AddressTravelMismatchException extends DisplayableAddressException {}

class Address extends SystemBase {	public static $prefix = 'usa';

	public static $tablename = 'usa_users_addrs';
	public static $access_class = 'personal';
	public static $pkey_column = 'usa_users_addr_id';

	protected static $foreign_key_actions = array(
		'usa_usr_user_id' => array('action' => 'cascade'),
	);

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_owner_writes = array('create', 'update', 'delete');
	// Derived keys export_as_array() injects that may leave over the API (fail-closed allowlist).
	public static $api_derived_fields = array('display_string', 'city_state_string', 'privacy_checked_display_string');

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Mailing or billing addresses attached to user accounts.';
	public static $ai_excluded_fields = [];
	public static $ai_untrusted_fields = ['usa_address1', 'usa_address2', 'usa_city', 'usa_state', 'usa_timezone'];

	const PRIVACY_SHOW_ALL = 1;
	const PRIVACY_SHOW_CLIENTS = 2;
	const PRIVACY_SHOW_NEVER = 3;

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
	    'usa_users_addr_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'usa_type' => array('type'=>'int2'),
	    'usa_address1' => array('type'=>'varchar(128)'),
	    'usa_address2' => array('type'=>'varchar(64)'),
	    'usa_city' => array('type'=>'varchar(64)'),
	    'usa_state' => array('type'=>'varchar(32)'),
	    'usa_zip_code_id' => array('type'=>'varchar(10)'),
	    'usa_usr_user_id' => array('type'=>'int8', 'is_nullable'=>false),
	    'usa_is_default' => array('type'=>'bool'),
	    'usa_timezone' => array('type'=>'varchar(64)', 'validation'=>array('time_zone'=>true)),
	    'usa_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'usa_cco_country_code_id' => array('type'=>'int2'),
	);

private static function UcAddress($string) {
		$test_string = preg_replace('/[^A-Za-z]/', '', $string);
		if(ctype_lower($test_string) || ctype_upper($test_string) ){
		    $string = ucwords(strtolower($string));
		}
	    return $string;
	}

	public static function GetCountryCodeFromCountryAbbr($abbr){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$sql = "SELECT cco_code FROM cco_country_codes WHERE cco_iso_code_2=?";
		try {
			$q = $dblink->prepare($sql);
			$q->bindValue(1, $abbr, PDO::PARAM_STR);
			$success = $q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		} catch(PDOException $e) {
			$dbhelper->handle_query_error($e);
		}

		$country_code = $q->fetch();
		return $country_code->cco_code;			
	}

	public static function GetCountryAbbrFromCountryCode($code){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$sql = "SELECT cco_iso_code_2 FROM cco_country_codes WHERE cco_code=?";
		try {
			$q = $dblink->prepare($sql);
			$q->bindValue(1, $code, PDO::PARAM_INT);
			$success = $q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		} catch(PDOException $e) {
			$dbhelper->handle_query_error($e);
		}

		$country_code = $q->fetch();
		// An address with no country, or a code the table does not hold, has no ISO code.
		return $country_code ? $country_code->cco_iso_code_2 : null;
	}

	public static function CreateAddressFromForm($form, $user_id, $address = NULL, $and_save=TRUE, $use_transaction=TRUE, $strict_checks=TRUE) {
		
		$new_address = FALSE;
		if(!$address){
			$new_address = TRUE;
			$address = new Address(NULL);
			$address->set('usa_is_default', FALSE);
			$address->set('usa_usr_user_id', $user_id);
			$address->set('usa_is_bad', FALSE);
		}

		foreach(array(
			'usa_cco_country_code_id', 'usa_type', 'usa_address1', 'usa_address2', 'usa_city', 'usa_state',
			'usa_zip_code_id', 'usa_privacy') as $form_field) {
			if (isset($form[$form_field])) {
				$address->set($form_field, $form[$form_field]);
			}
		}

		/*
		if ($strict_checks && !$address->get('usa_address1')) {
			throw new DisplayableAddressException(
				'Your address must have a street address');
		}
		*/

		/*
		if (!$strict_checks && $address->get('usa_privacy') === NULL) {
			$address->set('usa_privacy', 2); // default to a private address
		}
		*/

		// If there is a duplicate address, just return that one seamlessly!
		if($new_address){
			$duplicate = $address->check_for_duplicate();
			if ($duplicate) {
				return $duplicate;
			}
		}

		$address->prepare();

		if ($and_save) {
			$address->save();
			$address->load();
			//$address->update_coordinates();

			// So now the user has entered a new address.  If this address is valid and their
			// default is not, lets swap it and delete the default one
			if ($address->get('usa_usr_user_id') && !$address->get('usa_is_bad')) {
				$user = new User($user_id, TRUE);
				if($default_address_id = $user->get_default_address()){
					$default_address = new Address($default_address_id, TRUE);
				}
				else{
					$default_address = NULL;
				}
				
				if ($default_address === NULL || $default_address->get('usa_is_bad')) {
					// The default address is bad, and the given one is good.
					// Kill the default one!
					$user->set_default_address($address->key, $use_transaction);

				}
			}
		}

		return $address;
	}

	/**
	 * Render address form fields using provided FormWriter instance
	 *
	 * Renders all address fields (country, address lines, city, state, zip) through FormWriter
	 * without direct HTML output. Designed to replace the old PlainForm() method.
	 *
	 * @param FormWriterBase $formwriter The FormWriter instance to use for rendering
	 * @param array $options Configuration options:
	 *   - required: Whether address fields are required (default: true)
	 *   - include_country: Include country dropdown (default: true)
	 *   - include_user_id: Include hidden user_id field (default: false)
	 *   - user_id: User ID value for hidden field (default: null)
	 *   - model: Address object for prepopulation (default: null)
	 * @return void
	 */
	public static function renderFormFields($formwriter, $options = []) {
		$defaults = [
			'required' => true,
			'include_country' => true,
			'include_user_id' => false,
			'user_id' => null,
			'model' => null
		];
		$opts = array_merge($defaults, $options);

		// Hidden user_id field if requested
		if ($opts['include_user_id'] && $opts['user_id']) {
			$formwriter->hiddeninput('usr_user_id', '', [
				'value' => $opts['user_id']
			]);
		}

		// Country dropdown
		if ($opts['include_country']) {
			$country_codes = self::get_country_drop_array();
			$formwriter->dropinput('usa_cco_country_code_id', 'Country', [
				'options' => $country_codes,
				'value' => $opts['model'] ? $opts['model']->get('usa_cco_country_code_id') : null
			]);
		}

		// Street Address
		$formwriter->textinput('usa_address1', 'Street Address', [
			'maxlength' => 255,
			'validation' => $opts['required'] ? ['required' => true] : [],
			'value' => $opts['model'] ? $opts['model']->get('usa_address1') : null
		]);

		// Apt/Suite (optional)
		$formwriter->textinput('usa_address2', 'Apt, Suite, etc. (optional)', [
			'maxlength' => 255,
			'value' => $opts['model'] ? $opts['model']->get('usa_address2') : null
		]);

		// City
		$formwriter->textinput('usa_city', 'City', [
			'maxlength' => 255,
			'validation' => $opts['required'] ? ['required' => true] : [],
			'value' => $opts['model'] ? $opts['model']->get('usa_city') : null
		]);

		// State/Province
		$formwriter->textinput('usa_state', 'State/Province', [
			'maxlength' => 255,
			'validation' => $opts['required'] ? ['required' => true] : [],
			'value' => $opts['model'] ? $opts['model']->get('usa_state') : null
		]);

		// Zip/Postcode
		$formwriter->textinput('usa_zip_code_id', 'Zip/Postcode', [
			'maxlength' => 255,
			'validation' => $opts['required'] ? ['required' => true] : [],
			'value' => $opts['model'] ? $opts['model']->get('usa_zip_code_id') : null
		]);
	}

	public function check_for_duplicate($fields=NULL, $search_deleted=false) {
		//FIELDS WILL BE UNUSED IN THIS FUNCTION, INCLUDED TO MATCH SYSTEMCLASS DECLARATION
		
		// See if there is a duplicate address to this one for this user already!
		$address_count = new MultiAddress(array(
			'address1_lower' => $this->get('usa_address1'),
			'address2_lower' => $this->get('usa_address2'),
			'zip_code_lower' => $this->get('usa_zip_code_id'),
			'user_id' => $this->get('usa_usr_user_id'),
			'state_lower' => $this->get('usa_state'),
			'city_lower' => $this->get('usa_city'),
		));
		return $address_count->first();
	}

	/**
	 * The address a page means by "the user's address": their default, or,
	 * with none marked, the oldest they have. NULL when the user has none.
	 */
	public static function ForUser($user_id): ?Address {
		$default_id = self::GetDefaultAddressForUser($user_id);
		if ($default_id) {
			return new Address($default_id, TRUE);
		}
		return (new MultiAddress(array('user_id' => $user_id),
			array('usa_users_addr_id' => 'ASC')))->first();
	}

	public static function GetDefaultAddressForUser($user_id) {
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		//SET ALL DEFAULT FOR THIS USER TO ZERO
		$sql = "SELECT usa_users_addr_id FROM usa_users_addrs
			WHERE usa_usr_user_id = :usr_user_id AND usa_is_default = TRUE";

		try{
			$q = $dblink->prepare($sql);
			$q->bindValue(':usr_user_id', $user_id, PDO::PARAM_INT);
			$q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		}
		catch(PDOException $e){
			$dbhelper->handle_query_error($e);
		}

		if (!$q->rowCount()) {
			//throw new AddressException('This user doesn\'t have a default address.');
			return FALSE;
		}

		$r = $q->fetch();

		return $r->usa_users_addr_id;
	}

	public static function SetDefaultAddressForUser($user_id, $address_id, $use_transaction=TRUE) {
		// Run this operation in a transaction, since we rely on the SELECT from the first
		// query for the UPDATE in the 2nd one
		$set_default = function () use ($user_id, $address_id) {
			$dbhelper = DbConnector::get_instance();
			$dblink = $dbhelper->get_db_link();

			$address = new Address($address_id, TRUE);
			if ($address->get('usa_usr_user_id') != $user_id) {
				throw new AddressException('Invalid Address or User.');
			}

			//SET ALL DEFAULT FOR THIS USER TO ZERO
			$sql = "UPDATE usa_users_addrs
				SET usa_is_default = (usa_users_addr_id = :address_id)
				WHERE usa_usr_user_id = :usr_user_id";

			try{
				$q = $dblink->prepare($sql);
				$q->bindValue(':address_id', $address_id, PDO::PARAM_INT);
				$q->bindValue(':usr_user_id', $user_id, PDO::PARAM_INT);
				$q->execute();
			}
			catch(PDOException $e){
				$dbhelper->handle_query_error($e);
			}
		};
		$use_transaction ? DbConnector::transaction($set_default) : $set_default();
	}

	function export_as_array() {
		$address_data = array();
		foreach(array_keys(self::$field_specifications) as $field) {
			$address_data[$field] = $this->get($field);
		}

		$address_data['city_state_string'] = $this->get_city_state_string();

		unset($address_data['usa_coordinates_ll']);
		unset($address_data['usa_coordinates_proj_m']);
		unset($address_data['usa_coordinates_ll_private']);

		$address_data['privacy_checked_display_string'] = $this->get_privacy_checked_address_string(', ');
		$address_data['display_string'] = $this->get_address_string(', ');

		return $address_data;
	}

	function prepare() {

		// Get information about the zip code
		/*
		$zip_data = SingleRowFetch(
			'zips.zip_codes', 'zip_code_id', $this->get('usa_zip_code_id'), PDO::PARAM_INT,
			SINGLE_ROW_ALL_COLUMNS);
		if ($zip_data === NULL) {
			// Zip code is invalid
			throw new DisplayableAddressException('Invalid zip code.');
		}

		$this->set('usa_timezone', $zip_data->zip_timezone);

		if (!$this->get('usa_city')) {
			$this->set('usa_city', $zip_data->zip_city);
		}

		if (!$this->get('usa_state')) {
			$this->set('usa_state', $zip_data->zip_state);
		}
		*/

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		// Check to ensure they aren't entering a duplicate address
		if ($this->key === NULL && $this->check_for_duplicate()) {
			throw new DisplayableAddressException(
				'This address (' . $this->get_address_string(', ') . ') has already been entered in your account.  Please select it from the dropdown instead of re-entering it.');
		}

		// Capitalization tidies an address as it is typed: only the parts this
		// save changes, so an unrelated save never rewrites one stored as it is.
		if ($this->column_value_changed('usa_city')) {
			$this->set('usa_city', ucwords((string)$this->get('usa_city')));
		}
		foreach (array('usa_address1', 'usa_address2') as $column) {
			if ($this->column_value_changed($column)) {
				$this->set($column, Address::UcAddress($this->get($column)));
			}
		}

	}

	function is_owner($session) {
		return $this->get('usa_usr_user_id') === $session->get_user_id();
	}

	function get_privacy_checked_address_string($seperator=', ') {
		if ($this->get('usa_privacy') > 1) {
			return $this->get_city_state_string() . ' ' . $this->get('usa_zip_code_id');
		}
		else {
			return $this->get_address_string($seperator);
		}
	}

	function get_address_string($seperator='\n') {
		$address_out = array();
		if ($this->get('usa_address1')) {
			$address_out[] = ucwords(strtolower($this->get('usa_address1')));
		}
		if ($this->get('usa_address2')) {
			$address_out[] = ucwords(strtolower($this->get('usa_address2')));
		}
		$address_out[] = $this->get_city_state_string() . ' ' . ucwords(strtolower((string)$this->get('usa_zip_code_id')));
		return implode($seperator, $address_out);
	}

	function get_city_state_string() {
		if ($this->get('usa_city') && $this->get('usa_state')) {
			return ucwords(strtolower($this->get('usa_city'))) . ', ' . strtoupper($this->get('usa_state'));
		}
		return NULL;
	}

	static function get_country_drop_array(){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$sql = "SELECT cco_country_code_id, cco_country FROM cco_country_codes WHERE TRUE";
		try {
			$q = $dblink->prepare($sql);
			$success = $q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		} catch(PDOException $e) {
			$dbhelper->handle_query_error($e);
		}

		$optionvals = array();
		while ($country = $q->fetch()) {
			$optionvals[$country->cco_country_code_id] = $country->cco_country;
		}
		return $optionvals;
	}

	/**
	 * The time zones a person can choose, as this server's zone data names
	 * them, UTC first. $stored is the one the form is about to show. Saved
	 * under a name its zone no longer has (Europe/Kiev), it stands in its
	 * zone's place: a select whose value is not in its list opens on the first
	 * entry, and the next save would write that.
	 */
	static function get_timezone_drop_array($stored = '') {
		$zones = DateTimeZone::listIdentifiers();
		$stored = (string)$stored;
		$current = in_array($stored, $zones, true) ? '' : LibraryFunctions::time_zone_name($stored);
		$optionvals = array('UTC' => 'UTC');
		foreach ($zones as $zone) {
			$optionvals[$zone === $current ? $stored : $zone] = $zone;
		}
		if ($current !== '' && !isset($optionvals[$stored])) {
			$optionvals = array($stored => $stored) + $optionvals;   // a zone no list offers (Etc/GMT)
		}
		return $optionvals;
	}

}

class MultiAddress extends SystemMultiBase {
	protected static $model_class = 'Address';

	/** The choices as HTML (get_address_dropdown_options() prints them): every text in them is escaped. */
	function get_address_dropdown_array($include_new=TRUE, $message='', $short_address=FALSE) {
		$items = array();
		foreach($this as $address) {
			if ($address->get('usa_address1')) {
				$items[$address->key] =
					htmlspecialchars((string)($short_address ? $address->get('usa_address1') : $address->get_address_string(' ')), ENT_QUOTES, 'UTF-8') .
					($message ? ' ' . htmlspecialchars((string)$message, ENT_QUOTES, 'UTF-8') : '');
			}
		}
		if ($include_new) {
			$items['new'] = 'Enter New Address Below';
		}
		return $items;

	}

	function get_address_dropdown_options($selected_key=NULL, $include_new=TRUE, $disabled=FALSE, $disabled_message='', $short_address=FALSE, $distance_from_addr=NULL) {
		$address_dropdown_builder = array();
		$items = $this->get_address_dropdown_array($include_new, $disabled_message, $short_address, $distance_from_addr);

		foreach($items as $key => $label) {
			$address_dropdown_builder[] =
				'<option value="' . $key . '" ' .
				($key == $selected_key ? 'selected' : '') .
				($disabled ? ' disabled="disabled"' : '' ) . '>' . $label .
				'</option>';
		}
		return $address_dropdown_builder;
	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['user_id'])) {
            $filters['usa_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['bad'])) {
            $filters['usa_is_bad'] = $this->options['bad'] ? "IS TRUE" : "IS NOT TRUE";
        }

        if (isset($this->options['address1'])) {
            $filters['usa_address1'] = [$this->options['address1'], PDO::PARAM_STR];
        }

        if (isset($this->options['address2'])) {
            $filters['usa_address2'] = [$this->options['address2'], PDO::PARAM_STR];
        }

        if (isset($this->options['address1_lower'])) {
            $filters['LOWER(usa_address1)'] = [strtolower($this->options['address1_lower']), PDO::PARAM_STR];
        }

        if (isset($this->options['address2_lower'])) {
            $filters['LOWER(usa_address2)'] = [strtolower($this->options['address2_lower']), PDO::PARAM_STR];
        }

        if (isset($this->options['city_lower'])) {
            $filters['LOWER(usa_city)'] = [strtolower($this->options['city_lower']), PDO::PARAM_STR];
        }

        if (isset($this->options['state_lower'])) {
            $filters['LOWER(usa_state)'] = [strtolower($this->options['state_lower']), PDO::PARAM_STR];
        }

        if (isset($this->options['zip_code_lower'])) {
            $filters['LOWER(usa_zip_code_id)'] = [strtolower($this->options['zip_code_lower']), PDO::PARAM_STR];
        }

        if (isset($this->options['zip_code'])) {
            $filters['usa_zip_code_id'] = [$this->options['zip_code'], PDO::PARAM_STR];
        }

        return $this->_get_resultsv2('usa_users_addrs', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
