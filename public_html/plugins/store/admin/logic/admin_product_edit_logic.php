<?php

function admin_product_edit_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('/includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/includes/StripeHelper.php'));
	require_once(PathHelper::getIncludePath('/data/email_templates_class.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/data/products_class.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/data/product_groups_class.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/data/product_requirements_class.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/data/product_requirement_instances_class.php'));
	require_once(PathHelper::getIncludePath('/plugins/store/data/order_items_class.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$settings = Globalvars::get_instance();
	$currency_code = $settings->get_setting('site_currency');
	$currency_symbol = CurrencyHelper::symbol($currency_code);

	// Load or create product
	// CRITICAL: Check edit_primary_key_value (form submission first), fallback to GET
	if (isset($input['edit_primary_key_value'])) {
		$product = new Product($input['edit_primary_key_value'], TRUE);
		$product->assert_found();
	} elseif (isset($input['pro_product_id'])) {
		$product = new Product($input['pro_product_id'], TRUE);
		$product->assert_found();
	} elseif (isset($input['p'])) {
		// Backward compatibility: old URL parameter 'p'
		$product = new Product($input['p'], TRUE);
		$product->assert_found();
	} else {
		$product = new Product(NULL);
	}

	// Actions are buttons (POST), handled ahead of the form's save, which would
	// otherwise take one for a form with every field empty. Opening the page is
	// a GET and changes nothing.
	$action = LibraryFunctions::isFormSubmission() ? (string)($input['action'] ?? '') : '';

	// Photo actions (early return — skip full product save).
	if ($product->key && $action === 'set_primary_photo') {
		$product->set_primary_photo((int)$input['photo_id']);
		return LogicResult::redirect('/plugins/store/admin/admin_product_edit?pro_product_id='.$product->key);
	}

	if ($product->key && $action === 'clear_primary_photo') {
		$product->clear_primary_photo();
		return LogicResult::redirect('/plugins/store/admin/admin_product_edit?pro_product_id='.$product->key);
	}

	// A new version for this product.
	if ($action === 'new_version') {
		// Boundary: ownership stays out of subscriptions, from both directions —
		// a tag cannot be saved onto a subscription product, and a subscription
		// version cannot be added to a tagged product.
		if (in_array($input['prv_price_type'] ?? '', array('day', 'week', 'month', 'year'), true)
			&& trim((string)$product->get('pro_ownership_tag')) !== '') {
			return LogicResult::error('This product can only be owned once, and ownership applies to '
				. 'one-time purchases only — a subscription version cannot be added. '
				. 'Set Ownership to "No limit" first.');
		}
		$product_version = new ProductVersion(NULL);
		$product_version->set('prv_pro_product_id', $product->key);
		$product_version->set('prv_version_name', $input['version_name']);
		$product_version->set('prv_version_price', $input['version_price']);
		$product_version->set('prv_price_type', $input['prv_price_type']);
		$product_version->set('prv_trial_period_days', $input['prv_trial_period_days']);
		$product_version->set('prv_status', 1);
		$product_version->prepare(); $product_version->save();
		return LogicResult::redirect('/plugins/store/admin/admin_product?pro_product_id='. $product->key);
	}

	// Process POST actions
	// CRITICAL: Check for POST submission
	if (LibraryFunctions::isFormSubmission()) {
		// Add-only logic
		if (!$product->key) {
			$product->set('pro_created_by', $session->get_user_id());
		}

		// Build requirement instances from the unified checkbox list
		$requirement_specs = [];

		// System requirements (Tier 2 — class_name directly)
		if (!empty($input['system_requirements']) && is_array($input['system_requirements'])) {
			foreach ($input['system_requirements'] as $class_name) {
				$requirement_specs[] = ['class_name' => $class_name, 'config' => []];
			}
		}

		// Question requirements (Tier 1 — QuestionRequirement with question_id config)
		if (!empty($input['question_requirements']) && is_array($input['question_requirements'])) {
			foreach ($input['question_requirements'] as $question_id) {
				$requirement_specs[] = [
					'class_name' => 'QuestionRequirement',
					'config' => ['question_id' => intval($question_id)],
				];
			}
		}

		// Fulfillment picker: value is "" (none) or "{provider}:{ref}".
		$fulfillment = isset($input['fulfillment']) ? $input['fulfillment'] : '';
		if($fulfillment === ''){
			$product->set('pro_fulfillment_provider', NULL);
			$product->set('pro_fulfillment_ref', NULL);
		}
		else{
			list($fp_provider, $fp_ref) = array_pad(explode(':', $fulfillment, 2), 2, NULL);
			$product->set('pro_fulfillment_provider', $fp_provider);
			$product->set('pro_fulfillment_ref', ($fp_ref === NULL || $fp_ref === '') ? NULL : (int)$fp_ref);
		}

		//MUST BE INTEGER
		$product->set('pro_expires', (int)($input['pro_expires'] ?? 0));
		$product->set('pro_prg_product_group_id', (int)($input['pro_prg_product_group_id'] ?? 0));

		//PRICE MUST BE INTEGER
		if(!empty($input['pro_grp_group_id'])){
			$input['pro_grp_group_id'] = (int)$input['pro_grp_group_id'];
		}
		else{
			$input['pro_grp_group_id'] = NULL;
		}

		// Event-bundle products (a group of events) fulfill through the same
		// event_registration provider; mark them so checkout invokes it. This
		// bundle→provider coupling folds into the fulfillment provider's own
		// picker when the bundle picker moves to event_manager.
		if($input['pro_grp_group_id'] && !$product->get('pro_fulfillment_provider')){
			$product->set('pro_fulfillment_provider', 'event_registration');
		}

		// Handle subscription tier ID
		if(!empty($input['pro_sbt_subscription_tier_id'])){
			$input['pro_sbt_subscription_tier_id'] = (int)$input['pro_sbt_subscription_tier_id'];
		}
		else{
			$input['pro_sbt_subscription_tier_id'] = NULL;
		}

		//STORE THE PRODUCT SCRIPTS
		// Only a script the hook files define is kept: the stored name is
		// called as a function at purchase.
		$product->set('pro_product_scripts', NULL);
		if(is_array($input['product_scripts'] ?? null)){
			$chosen_scripts = array_values(array_intersect(Product::available_product_scripts(), array_map('strval', $input['product_scripts'])));
			if($chosen_scripts){
				$product->set('pro_product_scripts', implode(',', $chosen_scripts));
			}
		}

		// OWNERSHIP. The operator picks a meaning, not a string; the tag is
		// derived plumbing except in the shared case, where they name the group.
		$ownership_mode = (int)($input['ownership_mode'] ?? Product::OWNERSHIP_NONE);
		$ownership_tag_input = trim((string)($input['pro_ownership_tag'] ?? ''));
		$derive_ownership_tag = false;
		$ownership_tag_before = $product->key ? trim((string)$product->get('pro_ownership_tag')) : '';

		$derived_tag_of = array(
			Product::OWNERSHIP_ONCE     => 'tag_for_product',
			Product::OWNERSHIP_EACH     => 'tag_each_for_product',
			Product::OWNERSHIP_EACH_ALL => 'tag_each_all_for_product',
		);
		if(isset($derived_tag_of[$ownership_mode])){
			$derive = $derived_tag_of[$ownership_mode];
			if($product->key){
				$product->set('pro_ownership_tag', Ownership::$derive($product->key));
			}
			else{
				// A brand-new product has no id to derive from until the row
				// exists. Stamp it right after the insert.
				$derive_ownership_tag = true;
				$product->set('pro_ownership_tag', NULL);
			}
		}
		else if($ownership_mode == Product::OWNERSHIP_SHARED){
			if($ownership_tag_input === ''){
				return LogicResult::error('Name the ownership tag this product shares with the others, '
					. 'or choose a different Ownership option.');
			}
			if(Ownership::is_each_tag($ownership_tag_input)){
				return LogicResult::error('Tags starting each-product- or each-all-product- are derived. Choose an "Each purchase is one more" option instead.');
			}
			$product->set('pro_ownership_tag', $ownership_tag_input);
		}
		else if($ownership_mode == Product::OWNERSHIP_BUNDLE){
			$product->set('pro_ownership_tag', Ownership::TAG_ALL);
		}
		else{
			$product->set('pro_ownership_tag', NULL);
		}

		// Boundary: ownership stays out of tiers, billing and renewals. Refuse
		// the save rather than dropping the tag silently.
		if($product->key && ($derive_ownership_tag || trim((string)$product->get('pro_ownership_tag')) !== '')){
			foreach($product->get_product_versions(TRUE) as $existing_version){
				if($existing_version->is_subscription()){
					return LogicResult::error('Ownership applies to one-time purchases only. '
						. 'This product has a subscription version, so it cannot be owned once. '
						. 'Set Ownership to "No limit" to save.');
				}
			}
		}

		$editable_fields = array('pro_name', 'pro_description', 'pro_max_purchase_count', 'pro_max_cart_count', 'pro_after_purchase_message','pro_is_active', 'pro_grp_group_id', 'pro_sbt_subscription_tier_id', 'pro_digital_link', 'pro_short_description', 'pro_emt_email_template_id');

		foreach($editable_fields as $field) {
			$product->set($field, $input[$field] ?? null);
		}
		AccessFields::applyTier($product, 'pro', $input);

		if(!$product->get('pro_link') || Access::permits(10, $session)){
			if(!empty($input['pro_link'])){
				$product->set('pro_link', $product->create_url($input['pro_link']));
			}
			else{
				$product->set('pro_link', $product->create_url($product->get('pro_name')));
			}
		}

		$product->prepare();
		// Asked before Stripe is told about the product, so a refused save leaves nothing there.
		$product->assert_can_write($session);

		//IF STRIPE IS ENABLED, CREATE A PRODUCT. Where its keys are not set yet
		//the product still saves: the first purchase makes the Stripe product
		//(get_or_create_price), the same as for any product not written here.
		$stripe_helper = ($settings->get_setting('checkout_type') != 'none') ? new StripeHelper() : null;
		if($stripe_helper && $stripe_helper->is_initialized()){
			try{
				$stripe_helper->ensure_stripe_product($product);
			}
			catch (SystemDisplayablePermanentError $e) {
				return LogicResult::error('Unable to create a stripe product. '.$e->getMessage());
			}
		}

		$product->save();
		$product->load();

		if($derive_ownership_tag && $product->key){
			$derive = $derived_tag_of[$ownership_mode];
			$product->set('pro_ownership_tag', Ownership::$derive($product->key));
			$product->save();
		}

		// A product whose ownership meaning changed keeps its buyers: what they
		// bought is recorded under the tag it has now.
		$ownership_tag_after = trim((string)$product->get('pro_ownership_tag'));
		if($ownership_tag_before !== '' && $ownership_tag_after !== '' && $ownership_tag_before !== $ownership_tag_after){
			Ownership::retag_purchases_of_product($product->key, $ownership_tag_before, $ownership_tag_after);
		}

		$product->save_requirement_instances($requirement_specs);

		// Saved, but asking for the tier it gives: often a slip, and right for a
		// shop that gives that tier by hand. One that is not on sale may be set
		// up in any order.
		$no_new_buyer = $product->get('pro_is_active') ? TierBilling::noNewBuyerWarning($product) : null;
		if($no_new_buyer){
			$session->save_message(new DisplayMessage($no_new_buyer, 'Saved, but no one new can buy it', '~/plugins/store/admin/admin_product~',
				DisplayMessage::MESSAGE_WARNING, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		}

		return LogicResult::redirect('/plugins/store/admin/admin_product?pro_product_id='. $product->key);
	}

	// Load data for display
	if ($product->key) {
		$breadcrumb = 'Product '.$product->get('pro_name');
	}
	else{
		$breadcrumb = 'New Product';
	}

	// Load groups (bundles) for dropdown
	$groups = new MultiGroup(
		array('category'=>'event'),
		NULL,
		NULL,
		NULL,
	);
	$numbundles = $groups->count_all();
	if($numbundles){
		$groups->load();
	}

	// Load subscription tiers
	require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
	$subscription_tiers = MultiSubscriptionTier::GetAllActive();

	// Load email templates for the receipt-template override dropdown
	$receipt_templates = new MultiEmailTemplate(
		array(),
		array('emt_name' => 'ASC'),
		NULL,
		NULL);
	if ($receipt_templates->count_all()) {
		$receipt_templates->load();
	}

	// Load product groups
	$pgs = new MultiProductGroup(
		array(),
		NULL,
		NULL,
		NULL);
	$has_product_groups = $pgs->count_all();
	if($has_product_groups){
		$pgs->load();
	}

	// Load requirement instances for the product
	$instances = $product->get_requirement_instances(false);

	// Load the requirement registry for the unified checkbox list
	require_once(PathHelper::getIncludePath('plugins/store/includes/requirements/AbstractProductRequirement.php'));
	$grouped_requirements = AbstractProductRequirement::getGrouped();

	// The scripts an operator can attach to a purchase: the _product_script
	// functions of core's hook file and each active plugin's.
	$product_scripts_optionvals = Product::available_product_scripts();

	// Ownership control state: which of the meanings the stored tag
	// carries, plus the shared tags already in use for the suggestion list.
	$ownership_mode = $product->get_ownership_mode();
	$ownership_tags_in_use = MultiOwnership::tags_in_use();
	$ownership_owner_count = 0;
	if($product->key && trim((string)$product->get('pro_ownership_tag')) !== ''){
		$ownership_owners = new MultiOwnership(array(
			'tag' => $product->get('pro_ownership_tag'),
			'revoked' => FALSE,
		));
		$ownership_owner_count = $ownership_owners->count_all();
	}

	// Return page variables for rendering
	return LogicResult::render(array(
		'product' => $product,
		'breadcrumb' => $breadcrumb,
		'currency_code' => $currency_code,
		'currency_symbol' => $currency_symbol,
		'groups' => $groups,
		'numbundles' => $numbundles,
		'subscription_tiers' => $subscription_tiers,
		'pgs' => $pgs,
		'has_product_groups' => $has_product_groups,
		'instances' => $instances,
		'grouped_requirements' => $grouped_requirements,
		'product_scripts_optionvals' => $product_scripts_optionvals,
		'ownership_mode' => $ownership_mode,
		'ownership_tags_in_use' => $ownership_tags_in_use,
		'ownership_owner_count' => $ownership_owner_count,
		'receipt_templates' => $receipt_templates,
		'session' => $session,
		'settings' => $settings,
	));
}

?>
