<?php

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('plugins/store/data/coupon_code_uses_class.php'));

class CouponCodeException extends SystemBaseException {}

class CouponCode extends SystemBase {	public static $prefix = 'ccd';
	public static $tablename = 'ccd_coupon_codes';
	public static $access_class = 'money';
	public static $pkey_column = 'ccd_coupon_code_id';

	protected static $foreign_key_actions = [
		'ccd_usr_user_id_affiliate' => ['action' => 'null'],
	];

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Promotional codes available for product purchases.';
	public static $ai_excluded_fields = [];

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
	    'ccd_coupon_code_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'ccd_code' => array('type'=>'varchar(64)', 'required'=>true, 'index'=>true),
	    'ccd_amount_discount' => array('type'=>'numeric(10,2)'),
	    'ccd_percent_discount' => array('type'=>'int4'),
	    'ccd_start_time' => array('type'=>'timestamp(6)'),
	    'ccd_end_time' => array('type'=>'timestamp(6)'),
	    'ccd_is_active' => array('type'=>'bool'),
	    'ccd_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'ccd_delete_time' => array('type'=>'timestamp(6)'),
	    'ccd_max_num_uses' => array('type'=>'int4'),
	    'ccd_is_stackable' => array('type'=>'bool'),
	    'ccd_usr_user_id_affiliate' => array('type'=>'int4'),
	    'ccd_applies_to' => array('type'=>'int4'),
	);

function get_discount($full_price){
		$discount = 0;
		if($this->get('ccd_amount_discount')){
			$discount = $this->get('ccd_amount_discount');
		}
		else if($this->get('ccd_percent_discount')){
			$discount = round(($this->get('ccd_percent_discount') / 100) * $full_price, 2);
		}
		else{
			$discount = 0;
		}

		//NO DISCOUNTS GREATER THAN 100%
		if($discount > $full_price){
			$discount = $full_price;
		}
		
		return $discount;
	}
	
	function get_readable_discount(){
		$settings = Globalvars::get_instance();
		$currency_symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));
		$discount = 0;
		if($this->get('ccd_amount_discount')){
			$discount = $currency_symbol . $this->get('ccd_amount_discount');
		}
		else if($this->get('ccd_percent_discount')){
			$discount = $this->get('ccd_percent_discount') . '%';
		}
		else{
			$discount = 0;
		}
		
		return $discount;		
		
	}
	
	//THIS FUNCTION DETERMINES IF THE COUPON CODE IS VALID, BUT DOES NOT CHECK IF IT'S APPLIES TO A CERTAIN PRODUCT
	function is_valid(){
		//CHECK VALIDITY
		if(!$this->get('ccd_is_active')){
			return false;
		}
		
		$current_time = gmdate('Y-m-d H:i:s');
		// Reject if coupon hasn't started yet (start_time is in the future)
		if($this->get('ccd_start_time') && $this->get('ccd_start_time') > $current_time){
			return false;
		}
		// Reject if coupon has expired (end_time is in the past)
		if($this->get('ccd_end_time') && $this->get('ccd_end_time') < $current_time){
			return false;
		}

		//CHECK NUMBER OF USES 

		return $this->uses_left() !== 0;
	}

	/** How many uses are left (a use is written for each order line it is used on), or null with no limit. */
	function uses_left(): ?int {
		$max = (int)$this->get('ccd_max_num_uses');
		if($max === 0){
			return null;
		}
		return max(0, $max - (int)(new MultiCouponCodeUse(array('coupon_code_id' => $this->key)))->count_all());
	}

	/** Whether this code is one for such a line, whatever its dates and the uses it has left. */
	function is_for(Product $product, $product_version): bool {
		switch((string)$this->get('ccd_applies_to')){
			case '0': return true;
			case '1': return (bool)$product_version->is_subscription();
			case '2': return !$product_version->is_subscription();
			case '3': return (new MultiCouponCodeProduct(array('product_id' => $product->key, 'coupon_code_id' => $this->key)))->count_all() > 0;
		}
		return false;
	}

	function prepare() {
		if(CouponCode::GetByColumn('ccd_code', $this->get('ccd_code'), true) && !$this->key){
			throw new CouponCodeException('That coupon code already exists.');
		}		

		if($this->get('ccd_amount_discount') && $this->get('ccd_percent_discount')){
			throw new CouponCodeException('Coupon cannot have an amount and a percent.');
		}
		
	}	

}

class MultiCouponCode extends SystemMultiBase {
	protected static $model_class = 'CouponCode';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $coupon_code) {
			$items[$coupon_code->key] = '('.$coupon_code->key.') '.$coupon_code->get('ccd_coupon_code');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['user_id'])) {
            $filters['ccd_usr_user_id_affiliate'] = [$this->options['user_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['applies_to'])) {
            $filters['ccd_applies_to'] = [$this->options['applies_to'], PDO::PARAM_INT];
        }

		/*
        if (isset($this->options['link'])) {
            $filters['ccd_link'] = "'".$this->options['link']."'"; // Wrap in quotes for raw SQL
        }
		*/

        if (isset($this->options['active'])) {
            $filters['ccd_is_active'] = $this->options['active'] ? '= TRUE' : '= FALSE'; // Ensure valid SQL
        }


        return $this->_get_resultsv2('ccd_coupon_codes', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
