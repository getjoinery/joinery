<?php
/**
 * The coupon edit form: what it saves.
 *
 * @version 1.1 - an emptied percent, start or end is cleared; a date with no hour is refused. Each was left as it was
 */

function admin_coupon_code_edit_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/FormWriterV2Base.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/coupon_codes_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/coupon_code_products_class.php'));

	$session = SessionControl::get_instance();

	$settings = Globalvars::get_instance();
	$currency_symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));

	// Check GET for initial load, POST for form submission (uses edit_primary_key_value)
	$coupon_code_id = $input['ccd_coupon_code_id'] ?? NULL;

	if (isset($input['edit_primary_key_value'])) {
		$coupon_code = new CouponCode($input['edit_primary_key_value'], TRUE);
		$coupon_code->assert_found();
	} elseif ($coupon_code_id) {
		$coupon_code = new CouponCode($coupon_code_id, TRUE);
		$coupon_code->assert_found();
	}
	else{
		$coupon_code = new CouponCode(NULL);
	}

	if(LibraryFunctions::isFormSubmission()){
		// An emptied date clears the time; a form that does not carry the field
		// leaves it; a date with no hour is no time at all, so it is refused.
		foreach(array('ccd_start_time' => 'Start time', 'ccd_end_time' => 'End time') as $field => $label){
			$read = FormWriterV2Base::read_datetimeinput($input, $field, $label);
			if($read['error'] !== ''){
				return LogicResult::error($read['error']);
			}
			if($read['sent']){
				$coupon_code->set($field, $read['value']);
			}
		}

		if(empty($input['ccd_amount_discount'])){
			$coupon_code->set('ccd_amount_discount', NULL);
		}
		else{
			$coupon_code->set('ccd_amount_discount', $input['ccd_amount_discount']);
		}

		if(empty($input['ccd_percent_discount'])){
			$coupon_code->set('ccd_percent_discount', NULL);
		}
		else{
			$coupon_code->set('ccd_percent_discount', $input['ccd_percent_discount']);
		}

		$input['ccd_is_active'] = (bool)$input['ccd_is_active'];
		$input['ccd_is_stackable'] = (bool)$input['ccd_is_stackable'];
		$input['ccd_code'] = strtolower($input['ccd_code']);

		if(!$input['ccd_max_num_uses']){
			$input['ccd_max_num_uses'] = 0;
		}

		if(!$input['ccd_applies_to']){
			$input['ccd_applies_to'] = 0;
		}

		if(!$input['ccd_usr_user_id_affiliate']){
			$input['ccd_usr_user_id_affiliate'] = null;
		}

		$editable_fields = array('ccd_code', 'ccd_is_active', 'ccd_usr_user_id_affiliate', 'ccd_is_stackable', 'ccd_max_num_uses', 'ccd_applies_to');

		foreach($editable_fields as $field) {
			$coupon_code->set($field, $input[$field]);
		}

		$coupon_code->prepare();
		$coupon_code->save();
		$coupon_code->load();

		// The coupon's product links are part of the coupon: its save above was
		// the decision, and replacing them is the same edit.
		SystemBase::rule_checked_write(function () use ($coupon_code, $input) {
			//CLEAR ALL ENTRIES
			$searches = array('coupon_code_id' => $coupon_code->key);
			$coupon_code_products = new MultiCouponCodeProduct($searches);
			$coupon_code_products->load();
			foreach($coupon_code_products as $coupon_code_product){
				$coupon_code_product->permanent_delete();
			}

			//LOAD THE NEW ENTRIES
			if($input['ccd_applies_to'] == 3){
				foreach (($input['products_list'] ?? []) as $product_id){
					$coupon_code_product = new CouponCodeProduct(NULL);
					$coupon_code_product->set('ccp_ccd_coupon_code_id', $coupon_code->key);
					$coupon_code_product->set('ccp_pro_product_id', $product_id);
					$coupon_code_product->save();
				}
			}
		});

		return LogicResult::redirect('/plugins/store/admin/admin_coupon_code?ccd_coupon_code_id='.$coupon_code->key);
	}

	$page_vars = array(
		'coupon_code' => $coupon_code,
		'session' => $session,
		'currency_symbol' => $currency_symbol,
	);

	return LogicResult::render($page_vars);
}

?>
