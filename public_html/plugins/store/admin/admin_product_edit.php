<?php
/** @joinery-admin class=money */

require_once(PathHelper::getIncludePath('/includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('/includes/PhotoHelper.php'));
require_once(PathHelper::getIncludePath('plugins/store/admin/logic/admin_product_edit_logic.php'));

$page_vars = process_logic(admin_product_edit_logic(array_merge($_GET, $_POST)));
extract($page_vars);

if ($product->key) {
	$options['title'] = 'Product Edit - '. $product->get('pro_name');
}
else{
	$options['title'] = 'New Product';
}

$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> 'products-list',
	'page_title' => 'Products',
	'readable_title' => 'Products',
	'breadcrumbs' => array(
		'Products'=>'/plugins/store/admin/admin_products',
		$breadcrumb => '',
		'Product Edit'=>'',
	),
	'session' => $session,
)
);

$page->begin_box($options);

// Set default product status for new products
if (!$product->key) {
	$override_values = ['pro_is_active' => 1];
} else {
	$override_values = [];
}

// ownership_mode is a control, not a column: seed it from the stored tag. The
// tag box shows a value only in the shared case — the other modes derive it.
$override_values['ownership_mode'] = $ownership_mode;
if ($ownership_mode != Product::OWNERSHIP_SHARED) {
	$override_values['pro_ownership_tag'] = '';
}

// FormWriter V2 with model and edit_primary_key_value
$formwriter = $page->getFormWriter('form1', [
	'model' => $product,
	'edit_primary_key_value' => $product->key,
	'values' => $override_values
]);

?>
<?php

$formwriter->begin_form();

$formwriter->textinput('pro_name', 'Product Name', [
	'validation' => ['required' => true, 'maxlength' => 255]
]);

$formwriter->dropinput('pro_is_active', 'Active?', [
	'options' => [0 => 'Disabled', 1 => 'Active'],
]);

$formwriter->textinput('pro_short_description', 'Short Description');

$formwriter->textbox('pro_description', 'Description', [
	'rows' => 5,
	'cols' => 80,
	'htmlmode' => 'yes'
]);

// Fulfillment picker: what this product grants on purchase, contributed by the
// registered fulfillment providers. Value encodes "{provider}:{ref}".
require_once(PathHelper::getIncludePath('plugins/store/includes/FulfillmentRegistry.php'));
$fulfillment_options = ['' => '-- None --'];
foreach(FulfillmentRegistry::all() as $fp){
	foreach($fp->options() as $ref => $ref_label){
		$fulfillment_options[$fp->key().':'.$ref] = $fp->label().': '.$ref_label;
	}
}
if(count($fulfillment_options) > 1){
	$current_fulfillment = $product->get('pro_fulfillment_provider') ? $product->get('pro_fulfillment_provider').':'.$product->get('pro_fulfillment_ref') : '';
	$formwriter->dropinput('fulfillment', 'Purchase grants', [
		'options' => $fulfillment_options,
		'value'   => $current_fulfillment
	]);
}

if($numbundles){
	$optionvals = $groups->get_dropdown_array();
	$formwriter->dropinput('pro_grp_group_id', 'Event Bundle', [
		'options' => $optionvals,
		'empty_option' => '-- Select --'
	]);
}

if($has_product_groups){
	$optionvals = $pgs->get_dropdown_array();
	$formwriter->dropinput('pro_prg_product_group_id', 'Product Group', [
		'options' => $optionvals,
		'empty_option' => '-- Select --'
	]);
}

// Build checked values from existing pri instances
$checked_system = [];
$checked_questions = [];
foreach ($instances as $instance) {
	$class_name = $instance->get('pri_class_name');
	if ($class_name === 'QuestionRequirement') {
		$config = json_decode($instance->get('pri_config'), true) ?: [];
		if (!empty($config['question_id'])) {
			$checked_questions[] = $config['question_id'];
		}
	} else {
		$checked_system[] = $class_name;
	}
}

// System requirements (Tier 2)
if (!empty($grouped_requirements['system'])) {
	$formwriter->checkboxList('system_requirements', 'Info to collect before purchase', [
		'options' => $grouped_requirements['system'],
		'checked' => $checked_system,
	]);
}

// Advanced options
$is_new_product = empty($product->key);
$advanced_style = $is_new_product ? 'display: none;' : '';
$toggle_style = $is_new_product ? '' : 'display: none;';

echo '<div id="advanced-toggle" class="mb-3" style="' . $toggle_style . '">
	<a href="#advanced-fields" data-jy-reveal="advanced-fields" data-jy-reveal-hide="advanced-toggle" class="btn btn-outline-secondary btn-sm">
		Show Advanced Options
	</a>
</div>';

echo '<div id="advanced-fields" style="' . $advanced_style . '">';

// Subscription Tier dropdown
$tier_options = ['' => '-- None --'];
foreach ($subscription_tiers as $tier) {
	$display_name = sprintf(
		'%s (Level %d)',
		$tier->get('sbt_display_name'),
		$tier->get('sbt_tier_level')
	);
	$tier_options[$tier->key] = $display_name;
}
$formwriter->dropinput('pro_sbt_subscription_tier_id', 'Activates Subscription', [
	'options' => $tier_options,
	'helptext' => 'Select a tier this product grants when purchased',
	'empty_option' => '-- Select --'
]);

// Tier Gating - restrict who can VIEW/purchase this product
$view_tier_options = ['' => 'Anyone can view'];
foreach ($subscription_tiers as $tier) {
	$view_tier_options[$tier->get('sbt_tier_level')] = htmlspecialchars($tier->get('sbt_display_name')) . ' (Level ' . $tier->get('sbt_tier_level') . ')';
}
$formwriter->dropinput('pro_tier_min_level', 'Minimum Tier to View', [
	'options' => $view_tier_options,
	'helptext' => 'Restrict viewing/purchasing this product to users with this subscription tier or higher'
]);

$formwriter->textinput('pro_max_purchase_count', 'Total Number available for purchase (0 for unlimited)');

$formwriter->textinput('pro_max_cart_count', 'Max Number that can be added to cart per user (0 for unlimited)');

$formwriter->textinput('pro_expires', 'Purchase expires after (days, 0 for never)');

if(!$product->get('pro_link') || Access::permits(10, $session)){
	$formwriter->textinput('pro_link', 'Link (optional): '.$settings->get_setting('webDir').StoreAddress::get('products', 'products').'/', [
		'validation' => ['required' => false, 'maxlength' => 255]
	]);
}

$formwriter->textinput('pro_digital_link', 'Digital item link', [
	'validation' => ['maxlength' => 255]
]);

// OWNERSHIP. Some products can only sensibly be owned once — a course, a
// lifetime unlock, an all-access bundle. The operator picks a meaning here;
// the tag string underneath is derived except in the shared case.
$formwriter->dropinput('ownership_mode', 'Ownership', [
	'options' => [
		Product::OWNERSHIP_NONE   => 'No limit — can be purchased repeatedly',
		Product::OWNERSHIP_ONCE   => 'Own once — a buyer can purchase this product only once',
		Product::OWNERSHIP_SHARED => 'Own once, shared with other products…',
		Product::OWNERSHIP_BUNDLE => 'Bundle — owning this grants every own-once product',
		Product::OWNERSHIP_EACH   => 'Each purchase is one more — recorded per purchase, never refused (a per-site licence)',
		Product::OWNERSHIP_EACH_ALL => 'Each purchase is one more, and its owner owns every own-once product (a per-site licence that includes everything)',
	],
	'helptext' => 'An owner sees "You already own this" instead of a buy button, and checkout will not '
		. 'charge them again. Products sharing a tag count as the same purchase. Applies to one-time '
		. 'purchases only — never to subscriptions.',
	'visibility_rules' => [
		Product::OWNERSHIP_NONE   => ['show' => [], 'hide' => ['pro_ownership_tag']],
		Product::OWNERSHIP_ONCE   => ['show' => [], 'hide' => ['pro_ownership_tag']],
		Product::OWNERSHIP_SHARED => ['show' => ['pro_ownership_tag'], 'hide' => []],
		Product::OWNERSHIP_BUNDLE => ['show' => [], 'hide' => ['pro_ownership_tag']],
		Product::OWNERSHIP_EACH   => ['show' => [], 'hide' => ['pro_ownership_tag']],
		Product::OWNERSHIP_EACH_ALL => ['show' => [], 'hide' => ['pro_ownership_tag']],
	],
]);

$shared_tag_helptext = 'A name for the group of products that count as the same thing. '
	. 'Invent one for the first product in a group; reuse it on the rest.';
if (!empty($ownership_tags_in_use)) {
	$shared_tag_helptext .= ' Already in use here: ' . htmlspecialchars(implode(', ', $ownership_tags_in_use)) . '.';
}
$formwriter->textinput('pro_ownership_tag', 'Shared with (ownership tag)', [
	'validation' => ['maxlength' => 64],
	'helptext' => $shared_tag_helptext,
]);

if ($ownership_owner_count) {
	echo '<p class="muted text-sm"><a href="/plugins/store/admin/admin_ownerships?tag='
		. urlencode($product->get('pro_ownership_tag')) . '">'
		. (int)$ownership_owner_count . ' buyer' . ($ownership_owner_count == 1 ? '' : 's')
		. ' own this tag</a></p>';
}

// Receipt template override (optional). Falls back to purchase_receipt_product_default.
$receipt_template_options = ['' => '-- Use system default --'];
foreach ($receipt_templates as $rt) {
	if ($rt->get('emt_delete_time')) continue;
	$receipt_template_options[$rt->key] = $rt->get('emt_name');
}
$formwriter->dropinput('pro_emt_email_template_id', 'Receipt template (override)', [
	'options' => $receipt_template_options,
	'helptext' => 'Optional. When set, the per-product receipt email uses this template. Leave empty for the system default.',
]);

$formwriter->textbox('pro_after_purchase_message', 'After-purchase message', [
	'rows' => 4,
	'htmlmode' => 'yes',
	'helptext' => 'Shown on the confirmation page; also triggers a separate per-product email after purchase.',
]);

// Question requirements (Tier 1)
if (!empty($grouped_requirements['questions'])) {
	$formwriter->checkboxList('question_requirements', 'Questions to ask before purchase', [
		'options' => $grouped_requirements['questions'],
		'checked' => $checked_questions,
	]);
}

echo '</div>';

// Product Scripts
if(!empty($product_scripts_optionvals)){
	$optionvals = array_combine($product_scripts_optionvals, $product_scripts_optionvals);
	$checkedvals = array_filter(explode(',', (string)$product->get('pro_product_scripts')));

	$formwriter->checkboxList('product_scripts', 'Run these scripts upon purchase', [
		'options' => $optionvals,
		'checked' => $checkedvals
	]);
}

// Additional Product Requirements section removed — now handled via unified checkbox list above

$formwriter->submitbutton('btn_submit', 'Submit');
$formwriter->end_form();

$page->end_box();

// Product Photos card — only for saved products
if ($product->key) {
	$product_photos = $product->get_photos();
	$photo_editable = !$product->get('pro_delete_time') && $product->can_write(SessionControl::get_instance());
	PhotoHelper::render_photo_card('grid', 'product', $product->key, $product_photos, [
		'set_primary_url' => '/plugins/store/admin/admin_product_edit?pro_product_id=' . $product->key,
		'card_title' => 'Product Photos',
		'editable' => $photo_editable,
		'primary_file_id' => $product->get('pro_fil_file_id'),
	]);

	if ($photo_editable) {
		PhotoHelper::render_photo_scripts('grid', 'product', $product->key, [
			'set_primary_url' => '/plugins/store/admin/admin_product_edit?pro_product_id=' . $product->key,
			'confirm_delete_msg' => 'Remove this photo from this product?',
		]);
	}
}

$page->admin_footer();

?>
