<?php
/** @joinery-test
 * name: product_tier_requirement
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/store/includes/TierBilling.php, public_html/plugins/store/admin/logic/admin_product_edit_logic.php]
 */
/**
 * A product that asks its buyers for a subscription tier it gives itself, or
 * for a lower one, sells to someone new only when another product on sale
 * gives them that tier. The product form saves one that finds no new buyer
 * and says so (TierBilling::noNewBuyerWarning()): a shop may give the tier by
 * hand.
 *
 *  - warned of: the tier it gives, or a lower one, with nothing else giving it;
 *  - warned of: when the only others ask for that tier too, or are off or deleted;
 *  - without a word: an upgrade for the holders of a tier that is on sale, a
 *    product that gives a lower tier or none, and one that is not on sale itself.
 *
 * Every row is made inside one transaction and rolled back. No payment
 * provider is asked anything.
 *
 * Run: php plugins/store/tests/product_tier_requirement_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();

if (!PluginHelper::isPluginActive('store')) {
	section('A product that asks for its own tier');
	harness_skip('store active', 'the plugin is off on this deployment');
	harness_finish();
	return;
}

foreach (array('checkout_type' => 'none', 'use_paypal_checkout' => '0', 'products_active' => '1') as $name => $value) {
	harness_set_setting_mem($name, $value);
}
$admin = make_user('PtrAdmin', 10);
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 10;

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$run = bin2hex(random_bytes(3));

// Levels no real tier has, so what this site sells changes nothing here.
$tiers = array();
foreach (array('Silver' => 97001, 'Gold' => 97002) as $name => $level) {
	$t = new SubscriptionTier(NULL);
	$t->set('sbt_tier_level', $level);
	$t->set('sbt_name', "ptr_{$name}_$run");
	$t->set('sbt_display_name', "$name $run");
	$t->set('sbt_is_active', true);
	$t->save();
	$t->load();
	$tiers[$name] = $t;
}
$level = function (?string $tier) use ($tiers) { return $tier ? (string)$tiers[$tier]->get('sbt_tier_level') : ''; };

/** The product form, sent: [the product or null, the warning or null]. */
$save = function (?Product $product, ?string $gives, ?string $needs, bool $active = true) use ($run, $tiers, $level): array {
	static $n = 0;
	$form = array(
		'action' => 'add', 'json_confirm' => '1', 'pro_name' => harness_fixture_name('ptr ' . (++$n)), 'pro_link' => "harnesstest-ptr-$n-$run",
		'pro_description' => 'x', 'pro_short_description' => 'x', 'pro_is_active' => $active ? '1' : '0',
		'pro_max_purchase_count' => '0', 'pro_max_cart_count' => '0', 'pro_expires' => '0', 'pro_grp_group_id' => '', 'pro_prg_product_group_id' => '',
		'pro_sbt_subscription_tier_id' => $gives ? (string)$tiers[$gives]->key : '', 'pro_tier_min_level' => $level($needs),
		'pro_digital_link' => '', 'pro_emt_email_template_id' => '', 'pro_after_purchase_message' => '',
		'ownership_mode' => Product::OWNERSHIP_NONE, 'pro_ownership_tag' => '', 'system_requirements' => array('FullNameRequirement', 'EmailRequirement'),
	);
	if ($product) {
		$form = array('edit_primary_key_value' => $product->key, 'pro_name' => $product->get('pro_name'), 'pro_link' => $product->get('pro_link')) + $form;
	}
	$_SESSION['saved_messages'] = array();
	$r = harness_call_logic('plugins/store/admin/logic/admin_product_edit_logic.php', 'admin_product_edit_logic', $form);
	if (!preg_match('/pro_product_id=(\d+)/', (string)$r->redirect, $m)) {
		return array(null, 'not saved: ' . $r->error);
	}
	$said = SessionControl::get_instance()->get_messages('/plugins/store/admin/admin_product?pro_product_id=' . $m[1], NULL);
	return array(new Product((int)$m[1], TRUE), $said ? implode(' ', array_map(function ($one) { return $one->message; }, $said)) : null);
};
$saved = function (array $got): bool { return $got[0] !== null && $got[1] === null; };
$warned = function (array $got) use ($run): bool { return $got[0] !== null && strpos((string)$got[1], '"Silver ' . $run . '"') !== false; };

section('Nothing else on sale gives the tier');
$got = $save(null, 'Silver', 'Silver');
check($warned($got) && strpos((string)$got[1], '"No tier required"') !== false,
	'one that asks for the tier it gives is saved with a warning, naming the tier and the way out', (string)$got[1]);
if ($got[0]) { $got[0]->soft_delete(); }
$got = $save(null, 'Gold', 'Silver');
check($warned($got), 'one that asks for a lower tier than it gives, too', (string)$got[1]);
if ($got[0]) { $got[0]->soft_delete(); }
$got = $save(null, 'Silver', 'Gold');
check($saved($got), 'one that gives a lower tier than it asks for has no warning', (string)$got[1]);
if ($got[0]) { $got[0]->soft_delete(); }
$got = $save(null, null, 'Silver');
check($saved($got), 'so is one that gives none', (string)$got[1]);
$got = $save(null, 'Silver', 'Silver', false);
check($saved($got), 'and one that is not on sale', (string)$got[1]);
$got = $save($got[0], 'Silver', 'Silver');
check($warned($got), 'until it is put on sale', (string)$got[1]);
if ($got[0]) { $got[0]->soft_delete(); }

section('Another product gives it');
list($silver, $error) = $save(null, 'Silver', null);
check($silver !== null, 'Silver is on sale to everyone', (string)$error);
list($gold, $error) = $save(null, 'Gold', 'Silver');
check($gold !== null && $error === null && (int)$gold->get('pro_tier_min_level') === (int)$level('Silver'), 'an upgrade to Gold for Silver members has no warning', (string)$error);
$got = $save(null, 'Silver', 'Silver');
check($saved($got), 'and a second Silver product for Silver members', (string)$got[1]);
$got = $save(null, 'Gold', 'Gold');
check($saved($got), 'and one for Gold members, who get there in two steps', (string)$got[1]);

$got = $save($silver, 'Silver', 'Silver');
check($warned($got), 'the open Silver product now asks for Silver: the others that lead to it ask for it too', (string)$got[1]);
$silver->soft_delete();
$got = $save($gold, 'Gold', 'Silver');
check($warned($got), 'once the open one is deleted, the upgrade has no new buyer', (string)$got[1]);
$got = $save($gold, 'Gold', null);
check($saved($got), 'without the requirement there is nothing to say', (string)$got[1]);

$db->rollBack();
$_SESSION = array();
harness_finish();
