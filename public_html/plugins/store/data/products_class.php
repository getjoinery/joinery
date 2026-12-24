<?php

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
$settings = Globalvars::get_instance();
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
require_once(PathHelper::getIncludePath('data/questions_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/coupon_codes_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/coupon_code_products_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/product_versions_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/product_requirements_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/product_requirement_instances_class.php'));

class ProductException extends SystemBaseException {}

class BasicProductRequirementException extends SystemBaseException {}

/**
 * Product - a store product.
 *
 * prepare() refuses, on a value being changed, a link not in slug form, a fulfilment provider key
 * this site does not register, and an ownership tag on a product with a subscription version. Every
 * writer that calls it keeps those rules: the admin form, the REST create and update, content packs.
 *
 * @version 1.18.1 - a link is judged among live products only
 * @version 1.18 - get_product_versions() answers the oldest first, always; number_left(): how many of a limited product can
 *                still be sold, never below zero
 * @version 1.17 - the description is held back while the product's subscription tier is not met ($tier_gated_fields)
 * @version 1.16 - validate_form() hands back the buyer's data without the form's token and button
 * @version 1.15 - purchase scripts: only core's hook file and ACTIVE plugins' are loaded, and only a
 *                 _product_script function one of them defines is run (product_script_files(),
 *                 available_product_scripts()); a name that is neither is logged and skipped
 * @version 1.14 - store page addresses come from the store's area words (StoreAddress), never written here
 * @version 1.13 - get_readable_price() shows a user-priced version's range ('$5 to $500'), not the stored
 *                price the buyer never pays; a product with several versions spans their ranges
 * @version 1.12 - a user-priced version's minimum and maximum: validate_form() and get_price() refuse an
 *                amount outside them; the amount box shows the range, is sized to the maximum, and
 *                appears beside the version dropdown when a product has several versions
 * @version 1.11 - OWNERSHIP_EACH_ALL: one more per purchase, and its owner owns every own-once product
 * @version 1.10 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.9 - the name_like filter's value is quoted and product_id_is_not is a whole number, never joined into the condition
 * @version 1.8 - OWNERSHIP_EACH: every purchase records one more ownership and none refuses a repeat (ownership_repeats())
 * @version 1.7 - seo_public_records(): none while the store is switched off
 * @version 1.6 - seo_public_records(): the sitemap lists active products only
 * @version 1.5 - output_javascript() writes a data-jy-validate block and the requirements' script files (no inline script)
 * @version 1.4 - buyer_amount(): an amount a buyer types is a well-formed amount above zero, or refused
 * @version 1.3 - prepare() holds the form's rules for the link's form, the fulfilment provider key and
 *                ownership vs subscription; open to content packs (specs/content_pack_feature.md)
 * @version 1.2 - price_period_suffix(): the period a product's price is shown with ('/month')
 * @version 1.1 - assemble_validation_rules(): the client-side rule assembly is
 *                pure and per-constraint, so a Question requirement keeps its
 *                own rule whatever precedes it (specs/post_release_fleet_defects.md B4.8)
 */
class Product extends SystemBase {
	public static $prefix = 'pro';
	public static $tablename = 'pro_products';
	public static $access_class = 'money';
	public static $pkey_column = 'pro_product_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;
	public static $public_area_settings = array('products_active');

	/** Held back while the product's subscription tier is not met (PublicRows). */
	public static $tier_gated_fields = array('pro_description');

	/** What a purchase delivers and how it is fulfilled: never on the product's page (PublicRows). */
	public static $held_fields = array('pro_digital_link', 'pro_after_purchase_message', 'pro_fulfillment_provider', 'pro_fulfillment_ref', 'pro_product_scripts');

	/** Held from everyone below the model's read level. */
	public function fields_held_from($session): array {
		if ($session->get_user_id() && $this->can_read($session)) {
			return array();
		}
		return array_fill_keys(self::$held_fields, null);
	}

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return (bool)$this->get('pro_is_active') && !$this->get('pro_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('is_active' => TRUE, 'deleted' => FALSE);
	}

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Products available for purchase.';
	public static $ai_excluded_fields = ['pro_stripe_product_id', 'pro_stripe_product_id_test', 'pro_product_scripts'];
	// Content packs (specs/content_pack_feature.md): a pack finds a product by
	// its link and may write these fields. A field joins this list only once
	// every rule the product form holds for it lives in prepare().
	public static $content_pack_keys = [['pro_link']];

	/**
	 * The products the sitemap and SEO inventory list: active and not deleted,
	 * while the store is switched on, the same rule product_logic applies
	 * before showing one to a visitor.
	 */
	public static function seo_public_records(): array {
		return SeoPageMetadata::public_link_records('Product', 'pro_is_active = TRUE', array('products_active'));
	}
	public static $content_pack_fields = ['pro_name', 'pro_short_description', 'pro_description',
		'pro_after_purchase_message', 'pro_fulfillment_provider', 'pro_fulfillment_ref',
		'pro_max_cart_count', 'pro_is_active'];

	// A product answers under the store's products area: /products/{link} at
	// the area's word (specs/plugin_page_addresses.md §2.7).
	public static $url_area = array('store', 'products', '');

	// The meanings own-once can have on the admin product edit page. The
	// stored value is always pro_ownership_tag; these name what a given tag
	// means so the operator never faces a blank string field.
	const OWNERSHIP_NONE   = 1;   // no tag — buy it as often as you like
	const OWNERSHIP_ONCE   = 2;   // tag derived as product-{id}
	const OWNERSHIP_SHARED = 3;   // operator-named tag shared with other products
	const OWNERSHIP_BUNDLE = 4;   // the all-access tag
	const OWNERSHIP_EACH   = 5;   // tag derived as each-product-{id}: one more per purchase, never refused
	const OWNERSHIP_EACH_ALL = 6; // tag derived as each-all-product-{id}: as EACH, and its owner owns every own-once product

	protected static $foreign_key_actions = [
		'pro_prg_product_group_id' => ['action' => 'prevent', 'message' => 'Cannot delete product group - products exist'],
		'pro_fil_file_id' => ['action' => 'null'],
		'pro_emt_email_template_id' => ['action' => 'null'],
		'pro_sbt_subscription_tier_id' => ['action' => 'prevent', 'message' => 'Cannot delete subscription tier - products still grant it'],
		'pro_grp_group_id' => ['action' => 'prevent', 'message' => 'products still use this group for access control'],
	];

	const PRICE_TYPE_ONE = 1;
	const PRICE_TYPE_MULTIPLE = 2;
	const PRICE_TYPE_USER_CHOOSE = 3;

	const PRODUCT_TYPE_SYSTEM = 0;
	const PRODUCT_TYPE_EVENT = 1;
	const PRODUCT_TYPE_ITEM = 2;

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
	public static $test_fixture = array('formats' => array('pro_link' => 'slug'));

	public static $field_specifications = array(
	    'pro_product_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'pro_name' => array('type'=>'varchar(255)', 'required'=>true),
	    'pro_short_description' => array('type'=>'text'),
	    'pro_description' => array('type'=>'text'),
	    'pro_max_cart_count' => array('type'=>'int4'),
	    'pro_max_purchase_count' => array('type'=>'int4'),
	    'pro_prg_product_group_id' => array('type'=>'int4'),
	    'pro_after_purchase_message' => array('type'=>'text'),
	    'pro_fulfillment_provider' => array('type'=>'varchar(32)', 'is_nullable'=>true),
	    'pro_fulfillment_ref' => array('type'=>'int4', 'is_nullable'=>true),
	    'pro_expires' => array('type'=>'int4'),
	    'pro_is_active' => array('type'=>'bool'),
	    'pro_grp_group_id' => array('type'=>'int4'),
	    'pro_type' => array('type'=>'int4'),
	    'pro_digital_link' => array('type'=>'varchar(255)'),
	    'pro_num_remaining_calc' => array('type'=>'int4'),
	    'pro_link' => array('type'=>'varchar(255)', 'required'=>true),
	    'pro_delete_time' => array('type'=>'timestamp(6)'),
	    'pro_product_scripts' => array('type'=>'text'),
	    'pro_ownership_tag' => array('type'=>'varchar(64)'),
	    'pro_stripe_product_id' => array('type'=>'varchar(64)'),
	    'pro_stripe_product_id_test' => array('type'=>'varchar(64)'),
	    'pro_sbt_subscription_tier_id' => array('type'=>'int4'),
	    'pro_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	    'pro_fil_file_id' => array('type'=>'int4'),
	    'pro_emt_email_template_id' => array('type'=>'int4', 'is_nullable'=>true),
	    // Set once, on create, by admin_product_edit_logic. Nullable because
	    // products that predate the column have no creator on record.
	    'pro_created_by' => array('type'=>'int8', 'is_nullable'=>true),
	);

public function get_requirement_info($output='text') {
		$requirements_out = array();
		foreach ($this->get_product_requirements() as $requirement){
			$requirements_out[] = $requirement->get_label();
		}
		return $requirements_out;
	}	
	
	//GET ALL OF THE ADDITIONAL PRODUCT REQUIREMENTS FOR THIS PRODUCT
	/**
	 * Which of the six ownership meanings this product's stored tag carries.
	 * The inverse of what the admin product edit page writes.
	 */
	public function get_ownership_mode() {
		$tag = trim((string)$this->get('pro_ownership_tag'));
		if ($tag === '') {
			return self::OWNERSHIP_NONE;
		}
		if ($tag === Ownership::TAG_ALL) {
			return self::OWNERSHIP_BUNDLE;
		}
		if ($this->key && $tag === Ownership::tag_for_product($this->key)) {
			return self::OWNERSHIP_ONCE;
		}
		if ($this->key && $tag === Ownership::tag_each_for_product($this->key)) {
			return self::OWNERSHIP_EACH;
		}
		if ($this->key && $tag === Ownership::tag_each_all_for_product($this->key)) {
			return self::OWNERSHIP_EACH_ALL;
		}
		return self::OWNERSHIP_SHARED;
	}

	/**
	 * Is every purchase of this product one more of it? Then the store records
	 * an ownership per purchase and never refuses a buyer who already has one.
	 */
	public function ownership_repeats() {
		return Ownership::is_each_tag($this->get('pro_ownership_tag'));
	}

	function get_requirement_instances($deleted=false){
		if (!$this->key) {
			// A product not saved yet has none. An unfiltered collection is
			// every product's instances, which ticked them all on a new
			// product's form; product 0 matches nothing.
			return new MultiProductRequirementInstance(array('product_id' => 0), NULL, NULL, NULL);
		}
		if(!$deleted){
			$pri_lists = new MultiProductRequirementInstance(
			array('product_id'=>$this->key, 'deleted' => false),
			NULL,		//SORT BY => DIRECTION
			NULL,  //NUM PER PAGE
			NULL);  //OFFSET
		}
		else{
			$pri_lists = new MultiProductRequirementInstance(
			array('product_id'=>$this->key),
			NULL,		//SORT BY => DIRECTION
			NULL,  //NUM PER PAGE
			NULL);  //OFFSET
		}

		$pri_lists->load();
		return $pri_lists;
	}
	
	/**
	 * The purchase hook files: core's, then each ACTIVE plugin's. A plugin that
	 * is on disk but switched off contributes nothing: its code does not run.
	 *
	 * @return string[] absolute paths that exist
	 */
	public static function product_script_files(): array {
		$files = array();
		$core = PathHelper::getIncludePath('hooks/product_purchase.php');
		if (file_exists($core)) {
			$files[] = $core;
		}
		foreach (PluginHelper::activePluginNames() as $plugin) {
			$file = PathHelper::getIncludePath('plugins/' . $plugin . '/hooks/product_purchase.php');
			if (file_exists($file)) {
				$files[] = $file;
			}
		}
		return $files;
	}

	/**
	 * The scripts an operator may attach to a product, and the only ones a
	 * purchase runs: functions the hook files define whose name ends in
	 * _product_script. A hook file's plain helpers are not among them.
	 *
	 * @return string[]
	 */
	public static function available_product_scripts(): array {
		$names = array();
		foreach (self::product_script_files() as $file) {
			foreach (LibraryFunctions::getFunctionNamesFromFile($file) as $name) {
				if (substr($name, -15) === '_product_script') {
					$names[$name] = true;
				}
			}
		}
		return array_keys($names);
	}

	function run_product_scripts($user, $order_item, $order = null){
		foreach (self::product_script_files() as $file) {
			require_once($file);
		}

		//RUN THE PRODUCT SCRIPTS
		if($product_scripts_list = $this->get('pro_product_scripts')){
			$available = self::available_product_scripts();
			foreach(array_filter(array_map('trim', explode(',', $product_scripts_list))) as $product_script){
				// The stored name is called as a function, so it is only ever one
				// of the hook functions: a name left by a plugin since switched
				// off, or any other name, is skipped.
				if (!in_array($product_script, $available, true) || !function_exists($product_script)) {
					error_log("run_product_scripts: product {$this->key} names '{$product_script}', which no active hook file defines; skipped");
					continue;
				}
				$product_script($user, $this, $order_item, $order);
			}
		}

		return true;
	}

	/**
	 * Save the set of requirement instances for this product.
	 *
	 * @param array $requirements Array of requirement specs, each containing:
	 *   - 'class_name' => string (e.g., 'FullNameRequirement' or 'QuestionRequirement')
	 *   - 'config' => array (e.g., ['question_id' => 42] for QuestionRequirement)
	 *   A unique key is generated from class_name + config for diff matching.
	 */
	function save_requirement_instances($requirements){
		if(empty($requirements)){
			$requirements = array();
		}

		// Build map of current instances by unique key (class_name + config)
		$current_instances = $this->get_requirement_instances(true);
		$current_map = [];
		foreach($current_instances as $instance){
			$key = $instance->get('pri_class_name') . '|' . ($instance->get('pri_config') ?: '');
			$current_map[$key] = $instance;
		}

		$order = 0;
		$processed_keys = [];

		foreach ($requirements as $req_spec) {
			$class_name = $req_spec['class_name'];
			$config = isset($req_spec['config']) ? $req_spec['config'] : [];
			$config_json = !empty($config) ? json_encode($config) : '';
			$unique_key = $class_name . '|' . $config_json;

			if (isset($current_map[$unique_key])) {
				// Already exists — undelete if needed and update order
				$instance = $current_map[$unique_key];
				$instance->set('pri_delete_time', null);
				$instance->set('pri_order', $order);
				$instance->save();
			} else {
				// New — create it
				$pri = new ProductRequirementInstance(NULL);
				$pri->set('pri_pro_product_id', $this->key);
				$pri->set('pri_class_name', $class_name);
				$pri->set('pri_config', $config_json ?: null);
				$pri->set('pri_order', $order);
				$pri->save();
			}

			$processed_keys[] = $unique_key;
			$order++;
		}

		// Soft-delete any current instances not in the new set
		foreach($current_map as $key => $instance){
			if(!in_array($key, $processed_keys)){
				$instance->set('pri_delete_time', 'now()');
				$instance->save();
			}
		}
	}	
	
	// get_requirement_validation() removed — validation is now unified through AbstractProductRequirement
	
	/**
	 * Whether this product is the store's piggyback donation product — the one
	 * added alongside another purchase when the buyer enters an optional
	 * donation amount. Identified by the store_optional_donation_product_id
	 * setting (blank = the feature is off); never by a hardcoded product ID.
	 */
	public function is_optional_donation(){
		$settings = Globalvars::get_instance();
		$donation_id = (int)$settings->get_setting('store_optional_donation_product_id');
		return $donation_id > 0 && (int)$this->key === $donation_id;
	}

	//THIS FUNCTION GIVES AN ESTIMATE OF PRICE FOR DISPLAY PURPOSES
	public function get_readable_price($product_version_id=NULL){
		$settings = Globalvars::get_instance();
		$currency_symbol = CurrencyHelper::symbol(strtolower($settings->get_setting('site_currency'))) ?? '$';

		if($this->is_optional_donation()){
			//BUYER NAMES THE AMOUNT — THERE IS NO PRICE TO DISPLAY
			return false;
		}
		else{
			$versions = $this->get_product_versions();
			if(!$this->count_product_versions()){
				return false;
			}
			else if($product_version_id){
				//WE WANT ONLY THE PRICE OF A SPECIFIC PRODUCT VERSION
				foreach ($versions as $version) {
					if ($version->key == $product_version_id) {	
						return $version->readable_price($currency_symbol);
					} 
				}				
			}
			else if($this->count_product_versions() == 1){
				$version = $versions->get(0);
				return $version->readable_price($currency_symbol);
			}
			 
			else{
				// A user-priced version spans its minimum to its maximum; with no
				// maximum the top is open, and the range reads 'From' its bottom.
				$low_price = NULL;
				$high_price = NULL;
				$open_top = false;
				foreach ($versions as $version) {
					if ($version->get('prv_status')) {
						if ($version->get('prv_price_type') === 'user') {
							$lo = $version->get('prv_min_price');
							$hi = $version->get('prv_max_price');
							$lo = ($lo === NULL || $lo === '') ? NULL : $lo;
							if ($hi === NULL || $hi === '') { $open_top = true; $hi = NULL; }
						} else {
							$lo = $hi = $version->get('prv_version_price');
						}
						if($lo !== NULL && (!$low_price || $lo < $low_price)){
							$low_price = $lo;
						}
						if($hi !== NULL && (!$high_price || $hi > $high_price)){
							$high_price = $hi;
						}
					} 
				}
				
				if($low_price && $open_top){
					return 'From ' . $currency_symbol . $low_price;
				}
				if($low_price && $high_price){
					return $currency_symbol.$low_price . ' - ' . $currency_symbol.$high_price;
				}
				else{
					return false;
				}
			}

		}	
	
	}
	
	/**
	 * The period every active version of this product bills on, as a price
	 * suffix ('/month'), for a price shown without a chosen version. '' when
	 * the product is one-time or its versions bill on different periods.
	 */
	public function price_period_suffix(): string {
		$suffixes = array();
		foreach ($this->get_product_versions() as $version) {
			if ($version->get('prv_status')) {
				$suffixes[$version->price_period_suffix()] = true;
			}
		}
		return count($suffixes) === 1 ? (string)array_key_first($suffixes) : '';
	}

	/**
	 * An amount a buyer typed (a donation, or the price of a version where the
	 * buyer chooses), as a plain decimal string ('12.50'), or null when it is
	 * not one: digits, then at most one decimal point or comma (a European
	 * comma reads as the point) and at most two decimals. A currency symbol or
	 * spaces around it are allowed; anything else -- '1.2.3', '1,234.56', words
	 * -- is not guessed at.
	 */
	public static function buyer_amount($raw): ?string {
		$s = trim(preg_replace('/[\s\p{Sc}]+/u', '', (string)$raw));
		if (!preg_match('/^(\d+)(?:[.,](\d{1,2}))?$/', $s, $m)) {
			return null;
		}
		return number_format((float)($m[1] . '.' . ($m[2] ?? '0')), 2, '.', '');
	}

	public function get_price($product_version, $data){
		//HANDLE PRICES
		$settings = Globalvars::get_instance(); 
		
		$donation = $this->is_optional_donation() ? self::buyer_amount($data['user_price'] ?? '') : null;
		if($donation !== null && (float)$donation > 0){
			// An optional donation: the amount the buyer chose.
			return $donation;
		}
		else if($product_version->get('prv_price_type') == 'user'){
			// The buyer chooses the price: a well-formed amount above zero,
			// within the version's minimum and maximum.
			$amount = self::buyer_amount($data['user_price_override'] ?? '');
			if ($amount !== null && (float)$amount > 0) {
				if (!$product_version->amount_in_range($amount)) {
					throw new SystemDisplayableError($product_version->price_range_text() . '.');
				}
				return $amount;
			}
			$error = 'This product is missing a valid amount to pay.';
			throw new SystemDisplayableError($error. "  Contact us at ".$settings->get_setting('defaultemail')." if you keep having trouble.");
		}
		else if($product_version){
			//THIS PRODUCT HAS A VERSION THAT WE SHOULD PULL TO GET THE PRICE
			return $product_version->get('prv_version_price');		
		}
		else{
			$error = 'This product has no price.';
			throw new SystemDisplayableError($error. "  Contact us at ".$settings->get_setting('defaultemail')." if you keep having trouble.");
			exit;
		}
		
	}
	
	public function total_coupon_discount($full_price, $product_version, $coupon_codes){
		$discount = 0;
		$valid_coupons = $this->get_valid_coupons($product_version);

		foreach($coupon_codes as $coupon_code){
			foreach($valid_coupons as $coupon){
				if($coupon_code == $coupon->get('ccd_code')){
					//STACKABLE OR NOT 
					if($coupon->get('ccd_is_stackable')){
						$discount += $coupon->get_discount($full_price);
					}
					else{
						$this_discount = $coupon->get_discount($full_price);
						if($this_discount > $discount){
							$discount = $this_discount;
						}
					}
				}
			}
		}
		
		if($discount > $full_price){
			$discount = $full_price;
		}

		return $discount;
		
	}
	
	public function get_valid_coupons($product_version){
		$valid_coupon_codes = array();

		//FIRST GET ANY COUPONS THAT ARE GLOBAL AND VALID 
		$searches = array('deleted' => false, 'active' => true, 'applies_to' => 0);	
		$coupon_codes = new MultiCouponCode($searches);
		$coupon_codes->load();
		foreach($coupon_codes as $coupon_code){	
			if($coupon_code->is_valid()){
				$found=0;
				foreach($valid_coupon_codes as $valid_coupon_code){
					if($valid_coupon_code->get('ccd_code') == $coupon_code->get('ccd_code')){
						$found=1;
					}
				}
				
				if(!$found){	
					$valid_coupon_codes[] = $coupon_code;
				}
			}
		}

		//THEN GET ANY COUPONS THAT MATCH SUBSCRIPTION STATUS AND VALID 
		if($product_version->is_subscription()){
			$searches = array('deleted' => false, 'active' => true, 'applies_to' => 1);	
		}
		else{
			$searches = array('deleted' => false, 'active' => true, 'applies_to' => 2);	
		}
		$coupon_codes = new MultiCouponCode($searches);
		$coupon_codes->load();
		foreach($coupon_codes as $coupon_code){	
			if($coupon_code->is_valid()){
				$found=0;
				foreach($valid_coupon_codes as $valid_coupon_code){
					if($valid_coupon_code->get('ccd_code') == $coupon_code->get('ccd_code')){
						$found=1;
					}
				}
				
				if(!$found){
					$valid_coupon_codes[] = $coupon_code;
				}
			}
		}		
		
		//THEN STORE ANY COUPONS THAT MATCH THE PRODUCT EXACTLY
		$searches = array('product_id' => $this->key);	
		$coupon_code_products = new MultiCouponCodeProduct($searches);
		$coupon_code_products->load();
		
		foreach($coupon_code_products as $coupon_code_product){	
			$coupon_code = new CouponCode($coupon_code_product->get('ccp_ccd_coupon_code_id'), TRUE);
			if($coupon_code->get('ccd_applies_to') == 3){
				if($coupon_code->is_valid()){
					$found=0;
					foreach($valid_coupon_codes as $valid_coupon_code){
						if($valid_coupon_code->get('ccd_code') == $coupon_code->get('ccd_code')){
							$found=1;
						}
					}
					
					if(!$found){
						$valid_coupon_codes[] = $coupon_code;
					}
				}
			}
		}

		return $valid_coupon_codes;
	}

	/**
	 * This product's versions, the oldest first: always the same order, so the
	 * first is always the same one.
	 */
	public function get_product_versions($active=TRUE, $product_version_id=NULL) {
		$product_versions = new MultiProductVersion(
			array('product_id' => $this->key, 'is_active' => $active), 
			array('prv_product_version_id' => 'ASC')
		);
		$product_versions->load();
		
		if($product_version_id){
			foreach($product_versions as $product_version){
				if($product_version->key == $product_version_id){
					return $product_version;
				}
			}
			throw new BasicProductRequirementException(
					'Sorry, one of the products in your cart does not have a correct version.  Please clear your cart and try again.');
		}
		return $product_versions;
	}
	
	/** Whether every version on sale costs nothing: a fixed price of zero, never one the buyer names. */
	public function is_free(): bool {
		$versions = $this->get_product_versions();
		foreach ($versions as $version) {
			if ($version->get('prv_price_type') === 'user' || (float)$version->get('prv_version_price') > 0) {
				return false;
			}
		}
		return count($versions) > 0;
	}

	public function count_product_versions($active=TRUE) {
		$product_versions = new MultiProductVersion(
			array('product_id' => $this->key, 'is_active' => $active), 
			NULL
		);
		return $product_versions->count_all();
	}

	function get_number_purchased($status = OrderItem::STATUS_PAID){
		//COUNT THE NUMBER OF PRODUCTS PURCHASED SO FAR
		$orders = new MultiOrderItem(array('product_id' => $this->key, 'status' => $status));
		return $orders->count_all();		
	}
	
	/** How many can still be sold, or null when the number is not limited. */
	function number_left(): ?int {
		$limit = (int)$this->get('pro_max_purchase_count');
		return $limit > 0 ? max(0, $limit - (int)$this->get_number_purchased()) : null;
	}

	function is_sold_out(){
		return $this->number_left() === 0;
	}

	function get_product_requirements() {
		require_once(PathHelper::getIncludePath('plugins/store/includes/requirements/AbstractProductRequirement.php'));
		$requirements = AbstractProductRequirement::getProductRequirements($this->key);

		// A fulfillment provider may contribute extra requirements to collect at
		// purchase time (e.g. an event's required pre-purchase survey).
		if ($this->get('pro_fulfillment_provider')) {
			require_once(PathHelper::getIncludePath('plugins/store/includes/FulfillmentRegistry.php'));
			$fulfillment_provider = FulfillmentRegistry::get($this->get('pro_fulfillment_provider'));
			if ($fulfillment_provider) {
				foreach ($fulfillment_provider->extraRequirements($this, (int)$this->get('pro_fulfillment_ref')) as $extra) {
					$requirements[] = $extra;
				}
			}
		}

		return $requirements;
	}

	function validate_form($form_data, $session) {
		$form_display_data = array();

		// If the product has active product verisons, one of them must be selected!
		$versions = $this->get_product_versions();

		if (!isset($form_data['product_version']) || !is_numeric($form_data['product_version'])) {
			throw new BasicProductRequirementException(
				'You must select which version of the product you would like to purchase.');
		}

		$product_version = new ProductVersion(intval($form_data['product_version']), TRUE);
		if (!$product_version) {
			throw new BasicProductRequirementException(
				'Sorry, the product you have selected is not valid.  Please try again.');
		}

		$form_display_data['Product'] = $product_version->get('prv_version_name');
		$form_data['product_version'] = $product_version->get('prv_product_version_id');

		//VALIDATE THE USER PRICE OVERRIDE IF THAT EXISTS
		if($product_version->get('prv_price_type') == 'user'){
			$amount = self::buyer_amount($form_data['user_price_override'] ?? '');
			$range = $product_version->price_range_text();
			if($amount === null || (float)$amount <= 0){
				throw new SystemDisplayableErrorNoLog($range !== ''
					? $range . ', like 25 or 25.50.'
					: 'Enter the amount to pay as a number above zero, like 25 or 25.50.');
			}
			if(!$product_version->amount_in_range($amount)){
				throw new SystemDisplayableErrorNoLog($range . '.');
			}
			$form_data['user_price_override'] = $amount;
		}
		else{
			// A fixed-price version picked on a form that also offered an amount box.
			unset($form_data['user_price_override']);
		}

		//IF NO ITEMS REMAINING, SHOW ERROR
		if($this->is_sold_out()){
			throw new SystemDisplayableErrorNoLog(
						'This item is sold out.');
		}

		// Validate all requirements via the AbstractProductRequirement
		foreach ($this->get_product_requirements() as $requirement) {
			// Validate
			$errors = $requirement->validate($form_data, $this);
			if (!empty($errors)) {
				throw new BasicProductRequirementException(implode('<br>', $errors));
			}

			// Process — get data and display arrays
			list($validation_data, $display_data) = $requirement->process($form_data, $this, null, null);

			if ($validation_data !== null) {
				$form_data = array_merge($form_data, $validation_data);
			}
			if ($display_data !== null) {
				$form_display_data = array_merge($form_display_data, $display_data);
			}
		}

		// The form's own plumbing is not the buyer's data: the session's token and the button are
		// never kept with the cart line.
		unset($form_data['_csrf_token'], $form_data['btn_submit']);

		return array($form_data, $form_display_data);
	}

	/**
	 * Fold every requirement's validation info into client-side rules,
	 * messages and error containers. Pure, so the shapes are testable.
	 *
	 * Each requirement's info is field => constraint => one of:
	 *   ['value' => x, 'message' => m]   (Question::output_js_validation)
	 *   [x, m]                            positional; the container is <field>_container
	 *   [x, m, container]                 positional with its own container
	 *   x                                 a bare value
	 * Every constraint stands alone: nothing set by one entry reaches the next
	 * (specs/post_release_fleet_defects.md B4.8 - a Question requirement's rule
	 * used to be overwritten by whatever the previous positional entry left).
	 *
	 * @param array $validation_info one entry per requirement
	 * @return array [rules, messages, error_message_objects]
	 */
	public static function assemble_validation_rules(array $validation_info) {
		$rules = array();
		$messages = array();
		$error_message_objects = array();

		foreach ($validation_info as $info) {
			foreach ($info as $field_name => $field_constraints) {
				foreach ($field_constraints as $constraint => $value_message) {
					if (!is_array($value_message)) {
						// Simple value (e.g., from Question validation)
						$rules[$field_name][$constraint] = $value_message;
						continue;
					}
					if (array_key_exists('value', $value_message)) {
						// Associative ['value' => x] shape (Question::output_js_validation)
						$rules[$field_name][$constraint] = $value_message['value'];
						if (isset($value_message['message'])) {
							$messages[$field_name][$constraint] = $value_message['message'];
						}
						continue;
					}
					if (count($value_message) == 2) {
						list($value, $message) = $value_message;
						$field_container = $field_name . '_container';
					} else {
						list($value, $message, $field_container) = $value_message;
					}
					$rules[$field_name][$constraint] = $value;
					$messages[$field_name][$constraint] = $message;
					$error_message_objects[$field_name] = $field_container;
				}
			}
		}

		return array($rules, $messages, $error_message_objects);
	}

	/**
	 * The product form's browser side: its requirements' script files, and
	 * its validation rules as a data-jy-validate block, which joinery-forms.js
	 * hands to the form's validator (merged with FormWriter's own rules for
	 * the same form). No inline script.
	 */
	function output_javascript($formwriter, $extra_data=array(), $form_id='product_form') {

		$validation_info = array();
		$files = array();
		foreach ($this->get_product_requirements() as $requirement) {
			foreach ($requirement->get_script_files() as $file) {
				$files[$file] = true;
			}
			$info = $requirement->get_validation_info();
			if ($info) {
				$validation_info[] = $info;
			}
		}
		foreach (array_keys($files) as $file) {
			echo PageScript::src($file);
		}

		if ($validation_info) {
			list($rules, $messages, $error_message_objects) = self::assemble_validation_rules($validation_info);

			//ADD IN EXTRA DATA
			if(count($extra_data)){
				foreach($extra_data as $field=>$valuearray){
						$value = $valuearray['required'];
						$rules[$field] = array(key($valuearray)=>$value['value']);
				}
			}

			// 'true' and 'false' arrive as words and mean the booleans.
			foreach ($rules as $field_name => $field_rules) {
				foreach ($field_rules as $rule_name => $rule_value) {
					if ($rule_value === 'true' || $rule_value === 'false') {
						$rules[$field_name][$rule_name] = ($rule_value === 'true');
					}
				}
			}
			$kept_messages = array();
			foreach ($messages as $field_name => $field_messages) {
				foreach ($field_messages as $rule_name => $message) {
					if (!empty($message)) {
						$kept_messages[$field_name][$rule_name] = $message;
					}
				}
			}

			echo '<script type="application/json" data-jy-validate>' . PageScript::encode(array(
				'form'     => $form_id,
				'rules'    => (object)$rules,
				'messages' => (object)$kept_messages,
			)) . '</script>';
			// The validator itself is in every page's footer.
			echo FormWriterV2Base::scriptOnce('joinery-forms.js');
		}
	}

	/**
	 * The amount box's options for the user-priced versions it serves: sized
	 * to the largest maximum (10 characters when any version has none), and
	 * the range as its help text. Versions with different ranges are each
	 * named in the help text.
	 *
	 * @param ProductVersion[] $user_versions
	 */
	public static function amount_box_options(array $user_versions, $prefill_price = ''): array {
		$maxlength = 0;
		$ranges = array();
		foreach ($user_versions as $version) {
			$max = $version->get('prv_max_price');
			if ($max === NULL || $max === '') {
				$maxlength = max($maxlength, 10);
			} else {
				$maxlength = max($maxlength, strlen(number_format((float)$max, 2, '.', '')));
			}
			$ranges[$version->get('prv_version_name')] = $version->price_range_text();
		}
		$options = ['maxlength' => $maxlength ?: 10, 'value' => $prefill_price];

		$distinct = array_unique(array_values($ranges));
		if (count($distinct) === 1) {
			if ($distinct[0] !== '') {
				$options['helptext'] = $distinct[0];
			}
		} else {
			$parts = array();
			foreach ($ranges as $name => $text) {
				$parts[] = $name . ': ' . ($text !== '' ? lcfirst($text) : 'any amount');
			}
			$options['helptext'] = implode('. ', $parts);
		}
		return $options;
	}

	function output_product_form($formwriter, $user, $exclude_requirements=false, $product_version_id=NULL, $prefill_data=NULL) {
		$settings = Globalvars::get_instance();
		$currency_symbol = CurrencyHelper::symbol(strtolower($settings->get_setting('site_currency'))) ?? '$';

		$versions = $this->get_product_versions();
		$prefill_price = ($prefill_data && isset($prefill_data['user_price_override'])) ? $prefill_data['user_price_override'] : '';

		if ($this->count_product_versions() == 1) {
			$version = $versions->get(0);
			$formwriter->hiddeninput('product_version', '', ['value' => $version->get('prv_product_version_id')]);

			if($version->get('prv_price_type') == 'user'){
				$formwriter->textinput('user_price_override', 'Amount to pay ('.$currency_symbol.')',
					self::amount_box_options(array($version), $prefill_price));
			}
		}
		else if ($this->count_product_versions() > 1) {
			$selected = NULL;
			if($product_version_id){
				$selected = $product_version_id;
			}
			if ($prefill_data && isset($prefill_data['product_version'])) {
				$selected = $prefill_data['product_version'];
			}

			$version_dropdown = array();
			$user_versions = array();
			$visibility_rules = array();
			foreach ($versions as $version) {
				if ($version->get('prv_price_type') == 'user') {
					$output_string = $version->get('prv_version_name') . ' - you choose the amount';
					$user_versions[] = $version;
					$visibility_rules[$version->key] = ['show' => ['user_price_override'], 'hide' => []];
				}
				else {
					$output_string = $version->get('prv_version_name') . ' - '.$currency_symbol . $version->get('prv_version_price') . $version->price_period_suffix();
					$visibility_rules[$version->key] = ['show' => [], 'hide' => ['user_price_override']];
				}
				$version_dropdown[$version->key] = $output_string;
			}
			$dropdown_options = [
				'options' => $version_dropdown,
				'value' => $selected,
			];
			if ($user_versions) {
				// The amount box shows only while a user-priced version is picked.
				$dropdown_options['visibility_rules'] = $visibility_rules;
			}
			$formwriter->dropinput('product_version', 'Product', $dropdown_options);

			if ($user_versions) {
				$formwriter->textinput('user_price_override', 'Amount to pay ('.$currency_symbol.')',
					self::amount_box_options($user_versions, $prefill_price));
			}
		}

		if(!$exclude_requirements){
			// Build existing data for pre-filling forms
			$existing_data = [];
			if ($user) {
				$existing_data['user'] = $user;
				$existing_data['usr_first_name'] = $user->get('usr_first_name');
				$existing_data['usr_last_name'] = $user->get('usr_last_name');
				$existing_data['usr_email'] = $user->get('usr_email');
			}
			// Merge in prefill data from cart item when editing
			if ($prefill_data) {
				$existing_data = array_merge($existing_data, $prefill_data);
			}

			// Group requirements by form group for card-based layout
			$groups = array();
			foreach ($this->get_product_requirements() as $requirement) {
				$group = $requirement->getFormGroup();
				if (!isset($groups[$group])) {
					$groups[$group] = array();
				}
				$groups[$group][] = $requirement;
			}

			$group_labels = array(
				'info' => 'Your Information',
				'address' => 'Address',
				'questions' => 'Additional Questions',
			);

			// If only one group, skip card wrappers
			$use_cards = (count($groups) > 1);

			foreach ($groups as $group_key => $requirements) {
				if ($use_cards) {
					$label = isset($group_labels[$group_key]) ? $group_labels[$group_key] : ucfirst($group_key);
					echo '<div style="background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); padding: 1.25rem; margin-bottom: 1rem;">';
					echo '<h5 style="margin: 0 0 1rem; font-size: 1rem; font-weight: 600;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</h5>';
				}
				foreach ($requirements as $requirement) {
					$requirement->render_fields($formwriter, $this, $existing_data);
				}
				if ($use_cards) {
					echo '</div>';
				}
			}
		}

		return TRUE;
	}

	function prepare(){
		// Two live products never share a link; one in the trash keeps its own.
		if(!$this->get('pro_delete_time') && ($product = Product::get_by_link($this->get('pro_link')))){
			if($product->key != $this->key){
				throw new SystemDisplayableError('This product link already exists.');
				exit;
			}
		}

		// The rules below were the product form's alone, so a write from
		// anywhere else (the API, a content pack) could skip them. Each checks
		// a value only when this save changes it, so a stored row that predates
		// a rule still saves untouched.
		$link = (string)$this->get('pro_link');
		if($link !== '' && $this->value_changes('pro_link') && $link !== SystemBase::slug_form($link)){
			throw new SystemDisplayableError('A product link may hold only lower-case letters, digits and single dashes, like "'
				. SystemBase::slug_form($link) . '".');
		}

		$provider = (string)$this->get('pro_fulfillment_provider');
		if($provider !== '' && $this->value_changes('pro_fulfillment_provider')){
			require_once(PathHelper::getIncludePath('plugins/store/includes/FulfillmentRegistry.php'));
			if(!FulfillmentRegistry::get($provider)){
				throw new SystemDisplayableError('There is no fulfilment provider called "' . $provider
					. '" on this site. A product sold with it would take the buyer\'s money and deliver nothing.');
			}
		}

		if(trim((string)$this->get('pro_ownership_tag')) !== '' && $this->value_changes('pro_ownership_tag') && $this->key){
			foreach($this->get_product_versions(TRUE) as $version){
				if($version->is_subscription()){
					throw new SystemDisplayableError('Ownership applies to one-time purchases only. '
						. 'This product has a subscription version, so it cannot be limited to one per person.');
				}
			}
		}
	}


	// ===== Entity Photo Methods =====

	function get_picture_link($size_key='original'){
		if($this->get('pro_fil_file_id')){
			require_once(PathHelper::getIncludePath('data/files_class.php'));
			$file = new File($this->get('pro_fil_file_id'), TRUE);
			return $file->get_url($size_key, 'full');
		}
		return false;
	}

	function set_primary_photo($photo_id) {
		// Only one of this product's own photos (EntityPhoto::fileOfPhotoFor()).
		$this->set('pro_fil_file_id', EntityPhoto::fileOfPhotoFor($photo_id, 'product', $this->key));
		$this->save();
	}

	function clear_primary_photo() {
		$this->set('pro_fil_file_id', NULL);
		$this->save();
	}

	function get_photos() {
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'product', 'entity_id' => $this->key, 'deleted' => false],
			['eph_sort_order' => 'ASC']
		);
		$photos->load();
		return $photos;
	}

	function get_primary_photo() {
		$file_id = $this->get('pro_fil_file_id');
		if (!$file_id) return null;
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'product', 'entity_id' => $this->key, 'file_id' => $file_id, 'deleted' => false],
			[], 1
		);
		$photos->load();
		return $photos->count() > 0 ? $photos->get(0) : null;
	}

	function permanent_delete($debug=false){
		DbConnector::transaction(function () use ($debug) {
			//DELETE ENTITY PHOTOS
			$photos = new MultiEntityPhoto(
				['entity_type' => 'product', 'entity_id' => $this->key]
			);
			foreach($photos as $photo){
				$photo->permanent_delete();
			}

			parent::permanent_delete($debug);
		});

		return true;
	}

}

class MultiProduct extends SystemMultiBase {
	protected static $model_class = 'Product';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $item) {
			$items[$item->key] = $item->get('pro_name');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['product_group'])) {
			$filters['pro_prg_product_group_id'] = [$this->options['product_group'], PDO::PARAM_INT];
		}

		if (isset($this->options['fulfillment_provider'])) {
			$filters['pro_fulfillment_provider'] = [$this->options['fulfillment_provider'], PDO::PARAM_STR];
		}

		if (isset($this->options['fulfillment_ref'])) {
			$filters['pro_fulfillment_ref'] = [$this->options['fulfillment_ref'], PDO::PARAM_INT];
		}

		if (isset($this->options['name_like'])) {
			$filters['pro_name'] = SqlCondition::bind('ILIKE ?', '%' . (string)$this->options['name_like'] . '%');
		}

		if (isset($this->options['is_active'])) {
			$filters['pro_is_active'] = "= TRUE";
		}

		// Own-once products: those that carry any ownership tag at all. Used by
		// the Ownership admin page to show what an all-access row covers.
		if (isset($this->options['has_ownership_tag'])) {
			if ($this->options['has_ownership_tag']) {
				$filters['pro_ownership_tag'] = "IS NOT NULL AND pro_ownership_tag <> ''";
			}
			else {
				// NULL and '' both mean untagged — the two halves must agree.
				$filters['(pro_ownership_tag'] = "IS NULL OR pro_ownership_tag = '')";
			}
		}

		if (isset($this->options['link'])) {
			$filters['pro_link'] = [$this->options['link'], PDO::PARAM_STR];
		}

		if (isset($this->options['product_type'])) {
			$filters['pro_type'] = [$this->options['product_type'], PDO::PARAM_INT];
		}

		if (isset($this->options['in_stock'])) {
			$filters['(pro_max_purchase_count'] = "IS NULL OR pro_max_purchase_count = 0 OR (pro_max_purchase_count > 0 AND (pro_num_remaining_calc IS NULL OR pro_num_remaining_calc > 0)))";
		}

		if (isset($this->options['product_id_is_not'])) {
			$filters['pro_product_id'] = SqlCondition::bind('!= ?', (int)$this->options['product_id_is_not']);
		}

		if (isset($this->options['pro_sbt_subscription_tier_id'])) {
			$filters['pro_sbt_subscription_tier_id'] = [$this->options['pro_sbt_subscription_tier_id'], PDO::PARAM_INT];
		}


		if (isset($this->options['max_visible_tier_level'])) {
			$level = intval($this->options['max_visible_tier_level']);
			$filters['(pro_tier_min_level'] = SqlCondition::bind('<= ? OR pro_tier_min_level IS NULL)', $level);
		}

		return $this->_get_resultsv2('pro_products', $filters, $this->order_by, $only_count, $debug);
	}
}

// Also require all the sub-products
foreach (glob(PathHelper::getBasePath() . '/data/products/*.php') as $sub) {
	require_once($sub);
}

?>
