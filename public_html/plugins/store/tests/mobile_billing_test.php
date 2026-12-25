<?php
/** @joinery-test
 * name: mobile_billing
 * tier: db
 * env: dev-only
 * needs: []
 */

/**
 * Mobile app billing: JWS/OIDC signature verification, claim flow, tier
 * grant/revoke on purchase/renewal/refund events, and source exclusivity.
 *
 * Crypto sections build their own certificate chains and keys, pointing the
 * verifiers at test roots via the helpers' override seams — no Apple/Google
 * traffic. Billing sections drive MobileBilling with verified-payload arrays,
 * the exact shape the webhooks/claim actions hand it.
 *
 * @version 1.8.0 - two claims of one purchase at the same moment make one order
 * @version 1.7.0 - only a chain of the App Store's own shape is taken; a Google notification is taken from this site's own
 *                service account, and one that says revoked ends nothing Google says is running
 * @version 1.6.1 - the refund of an earlier month leaves the plan paid for since
 * @version 1.6.0 - a receipt kept from before a refund brings nothing back, one signed after it does; an answer from
 *                Google or Apple that names no state known here changes nothing
 * @version 1.5.0 - a purchase Google no longer knows is over once the day it was paid to is past, and only then; a
 *                cheaper plan leaves the member the higher tier they bought once
 * @version 1.4.0 - a refund after an expiry is recorded, and the ending is announced once
 * @version 1.3.0 - a renewal on a cheaper plan moves the tier and the price; a paid renewal after a failed one is announced once
 * @version 1.2.0 - a first claim is checked against the receipt's account token: another
 *   member's receipt and a receipt with no token are refused, the buyer's own claim succeeds
 * @version 1.1.0 - every store product id, transaction id and purchase token is unique per run, so
 *   rows a killed run left behind can never answer for this one; no pro_price (price lives on
 *   the product version)
 * @version 1.0.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(__DIR__ . '/support/app_store_chain.php');
require_once(PathHelper::getIncludePath('plugins/store/includes/AppStoreHelper.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/GooglePlayHelper.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/MobileBilling.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/mobile_store_products_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));

// Every id the stores hand out is unique to this run. A run killed before its
// cleanup leaves its mappings and order items behind, and a fixed id would make
// the next run find them (another run's mapping, a purchase that "belongs to a
// different account").
$mbt_run = getmypid() . '-' . bin2hex(random_bytes(3));

// ---------------------------------------------------------------------------
// Local crypto fixtures
// ---------------------------------------------------------------------------

function mbt_sign_jws(array $payload, $chain) {
	$header = array('alg' => 'ES256', 'x5c' => $chain['x5c']);
	$input = AppStoreHelper::b64url_encode(json_encode($header)) . '.' . AppStoreHelper::b64url_encode(json_encode($payload));
	openssl_sign($input, $der_sig, $chain['leaf_key'], OPENSSL_ALGO_SHA256);
	return $input . '.' . AppStoreHelper::b64url_encode(AppStoreHelper::es256DerToRaw($der_sig));
}

// ---------------------------------------------------------------------------
section('App Store JWS verification');
// ---------------------------------------------------------------------------

$chain = asc_chain();
AppStoreHelper::$root_ca_pem_override = $chain['root_pem'];
harness_defer(function () { AppStoreHelper::$root_ca_pem_override = null; });

$payload = array('notificationType' => 'TEST', 'notificationUUID' => 'mbt-uuid-1');
$jws = mbt_sign_jws($payload, $chain);

$decoded = AppStoreHelper::verifySignedPayload($jws);
check($decoded['notificationUUID'] === 'mbt-uuid-1', 'valid JWS verifies and decodes');

$tampered = explode('.', $jws);
$tampered[1] = AppStoreHelper::b64url_encode(json_encode(array('notificationType' => 'EVIL')));
$threw = false;
try { AppStoreHelper::verifySignedPayload(implode('.', $tampered)); } catch (AppStoreHelperException $e) { $threw = true; }
check($threw, 'tampered payload is rejected');

$other_chain = asc_chain(); // different root — not the pinned one
$foreign_jws = mbt_sign_jws($payload, $other_chain);
$threw = false;
try { AppStoreHelper::verifySignedPayload($foreign_jws); } catch (AppStoreHelperException $e) { $threw = true; }
check($threw, 'JWS anchored at an untrusted root is rejected');

$threw = false;
try { AppStoreHelper::verifySignedPayload('not-a-jws'); } catch (AppStoreHelperException $e) { $threw = true; }
check($threw, 'malformed JWS is rejected');

// Each of these leads up to the same root, link by link: a paid Apple developer is given
// certificates for keys of their own under the root the App Store's receipts lead to.
foreach (array(
	'an Apple Pay certificate, under Apple\'s other intermediate'         => array('leaf' => '1.2.840.113635.100.6.29', 'intermediate' => '1.2.840.113635.100.6.2.14'),
	'a Swift signing certificate, under the App Store\'s own intermediate' => array('leaf' => '1.2.840.113635.100.6.1.35'),
	'a certificate with no marker at all'                                  => array('leaf' => ''),
	'the right marker under another intermediate'                          => array('intermediate' => '1.2.840.113635.100.6.2.14'),
	'an intermediate that may not sign certificates'                       => array('ca' => false),
	'a chain of two'                                                       => array('length' => 2),
	'a certificate signed with an ordinary certificate\'s key'             => array('length' => 4),
) as $what => $shape) {
	$other = asc_chain($shape);
	AppStoreHelper::$root_ca_pem_override = $other['root_pem'];
	$said = '';
	try { AppStoreHelper::verifySignedPayload(mbt_sign_jws($payload, $other)); } catch (AppStoreHelperException $e) { $said = $e->getMessage(); }
	check(strpos($said, 'Certificate chain is not') === 0, "$what signs no receipt", $said);
}
AppStoreHelper::$root_ca_pem_override = $chain['root_pem'];

// ---------------------------------------------------------------------------
section('Play RTDN bearer verification');
// ---------------------------------------------------------------------------

$rsa_key = openssl_pkey_new(array('digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048));
$rsa_details = openssl_pkey_get_details($rsa_key);
GooglePlayHelper::$jwks_override = array('keys' => array(array(
	'kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'mbt-kid',
	'n' => GooglePlayHelper::b64url_encode($rsa_details['rsa']['n']),
	'e' => GooglePlayHelper::b64url_encode($rsa_details['rsa']['e']),
)));
harness_defer(function () { GooglePlayHelper::$jwks_override = null; });

harness_set_setting_mem('store_play_rtdn_audience', 'https://example.test/ajax/play_rtdn_webhook');
harness_set_setting_mem('store_play_service_account_json', json_encode(array('client_email' => 'pubsub@mbt.iam.gserviceaccount.com', 'private_key' => 'none')));

function mbt_sign_oidc(array $claims, $key) {
	$header = array('alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'mbt-kid');
	$input = GooglePlayHelper::b64url_encode(json_encode($header)) . '.' . GooglePlayHelper::b64url_encode(json_encode($claims));
	openssl_sign($input, $sig, $key, OPENSSL_ALGO_SHA256);
	return $input . '.' . GooglePlayHelper::b64url_encode($sig);
}

$good_claims = array(
	'iss' => 'https://accounts.google.com',
	'aud' => 'https://example.test/ajax/play_rtdn_webhook',
	'exp' => time() + 300,
	'email' => 'pubsub@mbt.iam.gserviceaccount.com',
	'email_verified' => true,
);
$verified = GooglePlayHelper::verifyRtdnBearer(mbt_sign_oidc($good_claims, $rsa_key));
check($verified['email'] === 'pubsub@mbt.iam.gserviceaccount.com', 'valid OIDC bearer verifies');

$threw = false;
try { GooglePlayHelper::verifyRtdnBearer(mbt_sign_oidc(array_merge($good_claims, array('aud' => 'https://other/aud')), $rsa_key)); }
catch (GooglePlayHelperException $e) { $threw = true; }
check($threw, 'audience mismatch is rejected');

$threw = false;
try { GooglePlayHelper::verifyRtdnBearer(mbt_sign_oidc(array_merge($good_claims, array('exp' => time() - 10)), $rsa_key)); }
catch (GooglePlayHelperException $e) { $threw = true; }
check($threw, 'expired bearer is rejected');

$forged = mbt_sign_oidc($good_claims, $rsa_key);
$parts = explode('.', $forged);
$parts[1] = GooglePlayHelper::b64url_encode(json_encode(array_merge($good_claims, array('email' => 'evil@evil'))));
$threw = false;
try { GooglePlayHelper::verifyRtdnBearer(implode('.', $parts)); } catch (GooglePlayHelperException $e) { $threw = true; }
check($threw, 'forged bearer payload is rejected');

// Google signs these too: for anybody's service account, with the audience they ask for.
foreach (array(
	'another project\'s service account'  => array('email' => 'pubsub@stranger.iam.gserviceaccount.com'),
	'an address Google has not verified'  => array('email_verified' => false),
	'a token that does not say verified'  => array('email_verified' => null),
	'a token that names no address'       => array('email' => null),
) as $what => $claims) {
	$said = '';
	try { GooglePlayHelper::verifyRtdnBearer(mbt_sign_oidc(array_filter(array_merge($good_claims, $claims), function ($v) { return $v !== null; }), $rsa_key)); }
	catch (GooglePlayHelperException $e) { $said = $e->getMessage(); }
	check(strpos($said, 'service account') !== false, "$what is refused", $said);
}
harness_set_setting_mem('store_play_service_account_json', '');
$said = '';
try { GooglePlayHelper::verifyRtdnBearer(mbt_sign_oidc($good_claims, $rsa_key)); } catch (GooglePlayHelperException $e) { $said = $e->getMessage(); }
check(strpos($said, 'store_play_service_account_json is not configured') !== false, 'and with no service account set, none is taken', $said);

// ---------------------------------------------------------------------------
section('Fixtures');
// ---------------------------------------------------------------------------

$tier = new SubscriptionTier(NULL);
$tier->set('sbt_name', 'mbt_tier_' . time());
$tier->set('sbt_display_name', 'MBT Premium');
$tier->set('sbt_tier_level', 9100);
$tier->set('sbt_is_active', true);
$tier->save();
$tier->load();
harness_register_row('grp_groups', 'grp_group_id', $tier->get('sbt_grp_group_id'));   // goes after the tier that names it
harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', $tier->key);
check($tier->key > 0, 'tier fixture created');

$product = new Product(NULL);
$product->set('pro_name', 'MBT Premium Plan');
$product->set('pro_link', 'mbt-premium-plan-' . time());
$product->set('pro_is_active', true);
$product->set('pro_sbt_subscription_tier_id', $tier->key);
$product->save();
$product->load();
harness_register_row('pro_products', 'pro_product_id', $product->key);
check($product->key > 0, 'product fixture created');

$apple_mapping = new MobileStoreProduct(NULL);
$apple_mapping->set('msp_store', 'app_store');
$apple_mapping->set('msp_store_product_id', 'test.mbt.premium.monthly-' . $mbt_run);
$apple_mapping->set('msp_pro_product_id', $product->key);
$apple_mapping->set('msp_is_active', true);
$apple_mapping->save();
$apple_mapping->load();
harness_register_row('msp_mobile_store_products', 'msp_mobile_store_product_id', $apple_mapping->key);

$play_mapping = new MobileStoreProduct(NULL);
$play_mapping->set('msp_store', 'play_store');
$play_mapping->set('msp_store_product_id', 'mbt_premium_monthly-' . $mbt_run);
$play_mapping->set('msp_pro_product_id', $product->key);
$play_mapping->set('msp_is_active', true);
$play_mapping->save();
$play_mapping->load();
harness_register_row('msp_mobile_store_products', 'msp_mobile_store_product_id', $play_mapping->key);

$found = MobileStoreProduct::GetByStoreProductId('app_store', 'test.mbt.premium.monthly-' . $mbt_run);
check($found !== NULL && (int)$found->key === (int)$apple_mapping->key, 'mapping lookup by store product ID works');

$user1 = make_user('MbtApple');
$user2 = make_user('MbtToken');
$user3 = make_user('MbtPlay');
$user4 = make_user('MbtBuyer');
$user5 = make_user('MbtTaker');
harness_defer(function () use ($user1, $user2, $user3, $user4, $user5) {
	SubscriptionTier::removeUserFromAllTiers($user1->key);
	SubscriptionTier::removeUserFromAllTiers($user2->key);
	SubscriptionTier::removeUserFromAllTiers($user3->key);
	SubscriptionTier::removeUserFromAllTiers($user4->key);
	SubscriptionTier::removeUserFromAllTiers($user5->key);
});

harness_set_setting_mem('store_app_store_bundle_ids', 'com.test.mbt');
harness_set_setting_mem('store_play_package_names', 'com.test.mbt.android');

$mbt_register_order_rows = function ($order_item_id) {
	$item = new OrderItem($order_item_id, TRUE);
	harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);
	harness_register_row('ord_orders', 'ord_order_id', $item->get('odi_ord_order_id'));
	return $item;
};

// ---------------------------------------------------------------------------
section('App Store claim');
// ---------------------------------------------------------------------------

$apple_txn = array(
	'bundleId'              => 'com.test.mbt',
	'productId'             => 'test.mbt.premium.monthly-' . $mbt_run,
	'originalTransactionId' => 'mbt-original-1-' . $mbt_run,
	'transactionId'         => 'mbt-txn-1-' . $mbt_run,
	'environment'           => 'Production',
	'type'                  => 'Auto-Renewable Subscription',
	'expiresDate'           => (time() + 30 * 86400) * 1000,
	'purchaseDate'          => time() * 1000,
	'price'                 => 9990, // milliunits
	'currency'              => 'USD',
	'appAccountToken'       => MobileBilling::appAccountTokenForUser($user1->key),
);

// The store's notice, on a connection of its own, is at work on this purchase.
$notice = (new ReflectionMethod('DbConnector', 'connect'))->invoke(null, '');
$notice->prepare('SELECT pg_advisory_lock(hashtext(?))')->execute(array('payment:app_store:' . $apple_txn['originalTransactionId']));
$own_link = DbConnector::get_instance()->get_db_link();
$own_link->exec("SET lock_timeout = '300ms'");
$waited = '';
try {
	$early = MobileBilling::claimAppStoreTransaction($user1->key, $apple_txn);
	$mbt_register_order_rows($early['order_item_id']);
} catch (PDOException $e) { $waited = $e->getMessage(); }
$own_link->exec('RESET lock_timeout');
$notice = null;
check(strpos($waited, 'lock timeout') !== false, 'the app\'s claim waits for the notice that is recording the same purchase', $waited);

$summary = MobileBilling::claimAppStoreTransaction($user1->key, $apple_txn);
$apple_item = $mbt_register_order_rows($summary['order_item_id']);

check($summary['payment_source'] === 'app_store', 'claim records app_store payment source');
check($summary['tier'] !== null && (int)$summary['tier']['tier_id'] === (int)$tier->key, 'claim reports the mapped tier');
$user1_tier = SubscriptionTier::GetUserTier($user1->key);
check($user1_tier !== null && (int)$user1_tier->key === (int)$tier->key, 'tier granted through TierBilling on claim');
check($apple_item->get('odi_app_store_original_transaction_id') === 'mbt-original-1-' . $mbt_run, 'order item stores the original transaction ID');
check((float)$apple_item->get('odi_price') === 9.99, 'store-reported price recorded (milliunits converted)');

$again = MobileBilling::claimAppStoreTransaction($user1->key, $apple_txn);
check((int)$again['order_item_id'] === (int)$summary['order_item_id'], 're-claim is idempotent (same order item)');

$threw = false;
try { MobileBilling::claimAppStoreTransaction($user3->key, $apple_txn); } catch (MobileBillingException $e) { $threw = true; }
check($threw, 'claiming another user\'s transaction is rejected');

$threw = false;
try {
	MobileBilling::claimAppStoreTransaction($user1->key, array_merge($apple_txn, array('originalTransactionId' => 'mbt-x-' . $mbt_run, 'bundleId' => 'com.evil.app')));
} catch (MobileBillingException $e) { $threw = true; }
check($threw, 'unknown bundle ID is rejected');

$threw = false;
try {
	MobileBilling::claimAppStoreTransaction($user1->key, array_merge($apple_txn, array('originalTransactionId' => 'mbt-y-' . $mbt_run, 'expiresDate' => (time() - 60) * 1000)));
} catch (MobileBillingException $e) { $threw = true; }
check($threw, 'expired transaction cannot be claimed');

harness_set_setting_mem('debug', '0');
$threw = false;
try {
	MobileBilling::claimAppStoreTransaction($user1->key, array_merge($apple_txn, array('environment' => 'Sandbox')));
} catch (MobileBillingException $e) { $threw = true; }
check($threw, 'sandbox purchase rejected when debug is off');
harness_set_setting_mem('debug', '1');

// ---------------------------------------------------------------------------
section('App Store account binding');
// ---------------------------------------------------------------------------

// user4 bought the plan (the receipt carries user4's token); user5 posts it first.
$bound_txn = array_merge($apple_txn, array(
	'originalTransactionId' => 'mbt-original-bound-' . $mbt_run,
	'transactionId'         => 'mbt-txn-bound-' . $mbt_run,
	'appAccountToken'       => MobileBilling::appAccountTokenForUser($user4->key),
));
$threw = false; $bound_message = '';
try { MobileBilling::claimAppStoreTransaction($user5->key, $bound_txn); }
catch (MobileBillingException $e) { $threw = true; $bound_message = $e->getMessage(); }
check($threw && strpos($bound_message, 'different account') !== false, 'a member claiming another member\'s App Store receipt is refused', $bound_message);
check(SubscriptionTier::GetUserTier($user5->key) === null, 'the refused claim granted no tier');
check(count(new MultiOrderItem(array('odi_app_store_original_transaction_id' => 'mbt-original-bound-' . $mbt_run))) === 0, 'the refused claim left no order item behind');

$bound_summary = MobileBilling::claimAppStoreTransaction($user4->key, $bound_txn);
$mbt_register_order_rows($bound_summary['order_item_id']);
$user4_tier = SubscriptionTier::GetUserTier($user4->key);
check($user4_tier !== null && (int)$user4_tier->key === (int)$tier->key, 'the buyer\'s own claim of the same receipt succeeds');

$threw = false; $bound_message = '';
$tokenless_txn = $bound_txn;
unset($tokenless_txn['appAccountToken']);
$tokenless_txn['originalTransactionId'] = 'mbt-original-notoken-' . $mbt_run;
try { MobileBilling::claimAppStoreTransaction($user5->key, $tokenless_txn); }
catch (MobileBillingException $e) { $threw = true; $bound_message = $e->getMessage(); }
check($threw && strpos($bound_message, 'not linked') !== false, 'an App Store receipt with no account token is refused', $bound_message);

// ---------------------------------------------------------------------------
section('Source exclusivity');
// ---------------------------------------------------------------------------

check(TierBilling::getActiveSubscriptionSource($user1->key) === 'app_store', 'active source reads app_store');
check(TierBilling::sourceConflict($user1->key, 'stripe') === 'app_store', 'stripe purchase conflicts with active app_store source');
check(TierBilling::sourceConflict($user1->key, 'app_store') === null, 'same-source purchase does not conflict');

$play_purchase_u1 = array(
	'subscriptionState'    => 'SUBSCRIPTION_STATE_ACTIVE',
	'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED',
	'lineItems'            => array(array('productId' => 'mbt_premium_monthly-' . $mbt_run, 'expiryTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 86400))),
	'externalAccountIdentifiers' => array('obfuscatedExternalAccountId' => MobileBilling::appAccountTokenForUser($user1->key)),
);
$threw = false; $conflict_message = '';
try { MobileBilling::claimPlayPurchase($user1->key, 'com.test.mbt.android', 'mbt-token-conflict-' . $mbt_run, $play_purchase_u1); }
catch (MobileBillingException $e) { $threw = true; $conflict_message = $e->getMessage(); }
check($threw && strpos($conflict_message, 'App Store') !== false, 'cross-store claim is blocked by exclusivity', $conflict_message);

// ---------------------------------------------------------------------------
section('App Store webhook events');
// ---------------------------------------------------------------------------

$renew_txn = array_merge($apple_txn, array('expiresDate' => (time() + 60 * 86400) * 1000));
$result = MobileBilling::applyAppStoreEvent('DID_RENEW', null, $renew_txn, null);
$apple_item->load();
check($result['processed'] && $apple_item->get('odi_subscription_period_end') > gmdate('Y-m-d H:i:s', time() + 55 * 86400), 'DID_RENEW extends the period end');

$result = MobileBilling::applyAppStoreEvent('DID_CHANGE_RENEWAL_STATUS', 'AUTO_RENEW_DISABLED', $apple_txn, null);
$apple_item->load();
check($result['processed'] && $apple_item->get('odi_subscription_cancel_at_period_end'), 'auto-renew off sets cancel-at-period-end');

$result = MobileBilling::applyAppStoreEvent('DID_FAIL_TO_RENEW', 'GRACE_PERIOD', $apple_txn, null);
$apple_item->load();
check($result['processed'] && $apple_item->get('odi_subscription_status') === 'grace_period', 'billing failure enters grace period');
check($apple_item->check_subscription_status(), 'grace period keeps the subscription entitled');

// Paid after the failed renewal, and on to a cheaper plan: Apple's DID_RENEW
// carries the plan the member moved to.
$subscribers = new ReflectionProperty('SignalBus', 'subscribers_cache');
class MbtSignals {
	public static $heard = array();
	public static function handle($signal, $payload) { self::$heard[] = $signal . ' ' . ($payload['provider'] ?? '') . ' ' . ($payload['order_item_id'] ?? ''); }
}
$subscribers->setValue(null, array('mbt' => array('class' => 'MbtSignals', 'method' => 'handle', 'signals' => array('*'))));
harness_defer(function () use ($subscribers) { $subscribers->setValue(null, null); });

$cheap_tier = new SubscriptionTier(NULL);
$cheap_tier->set('sbt_name', 'mbt_cheap_' . time());
$cheap_tier->set('sbt_display_name', 'MBT Basic');
$cheap_tier->set('sbt_tier_level', 9050);
$cheap_tier->set('sbt_is_active', true);
$cheap_tier->save();
$cheap_tier->load();
harness_register_row('grp_groups', 'grp_group_id', $cheap_tier->get('sbt_grp_group_id'));   // goes after the tier that names it
harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', $cheap_tier->key);
$cheap_product = new Product(NULL);
$cheap_product->set('pro_name', 'MBT Basic Plan');
$cheap_product->set('pro_link', 'mbt-basic-plan-' . time());
$cheap_product->set('pro_is_active', true);
$cheap_product->set('pro_sbt_subscription_tier_id', $cheap_tier->key);
$cheap_product->save();
$cheap_product->load();
harness_register_row('pro_products', 'pro_product_id', $cheap_product->key);
$cheap_mapping = new MobileStoreProduct(NULL);
$cheap_mapping->set('msp_store', 'app_store');
$cheap_mapping->set('msp_store_product_id', 'test.mbt.basic.monthly-' . $mbt_run);
$cheap_mapping->set('msp_pro_product_id', $cheap_product->key);
$cheap_mapping->set('msp_is_active', true);
$cheap_mapping->save();
$cheap_mapping->load();
harness_register_row('msp_mobile_store_products', 'msp_mobile_store_product_id', $cheap_mapping->key);

$cheap_txn = array_merge($renew_txn, array('productId' => 'test.mbt.basic.monthly-' . $mbt_run, 'price' => 2990));
MobileBilling::applyAppStoreEvent('DID_RENEW', null, $cheap_txn, null);
MobileBilling::applyAppStoreEvent('DID_RENEW', null, $cheap_txn, null);
$apple_item->load();
$user1_tier = SubscriptionTier::GetUserTier($user1->key);
check($user1_tier !== null && (int)$user1_tier->key === (int)$cheap_tier->key, 'a renewal on a cheaper plan moves the member down to its tier',
	$user1_tier ? $user1_tier->get('sbt_display_name') : 'no tier');
check((int)$apple_item->get('odi_pro_product_id') === (int)$cheap_product->key && (float)$apple_item->get('odi_price') === 2.99,
	'and the line carries that plan at the price Apple charged', $apple_item->get('odi_pro_product_id') . ' at ' . $apple_item->get('odi_price'));
check(MbtSignals::$heard === array('subscription.payment_recovered app_store ' . $apple_item->key),
	'the renewal paid after the failed one is announced once', json_encode(MbtSignals::$heard));

// The same move by a member who bought the higher tier once.
$both_txn = array_merge($apple_txn, array('originalTransactionId' => 'mbt-original-3-' . $mbt_run, 'transactionId' => 'mbt-txn-3-' . $mbt_run,
	'appAccountToken' => MobileBilling::appAccountTokenForUser($user5->key)));
$both = MobileBilling::claimAppStoreTransaction($user5->key, $both_txn);
$both_item = $mbt_register_order_rows($both['order_item_id']);
$once_order = new Order(NULL);
$once_order->set('ord_usr_user_id', $user5->key);
$once_order->set('ord_status', Order::STATUS_PAID);
$once_order->set('ord_total_cost', 99);
$once_order->save();
$once = new OrderItem(NULL);
foreach (array('odi_ord_order_id' => $once_order->key, 'odi_usr_user_id' => $user5->key, 'odi_pro_product_id' => $product->key,
	'odi_price' => 99, 'odi_status' => OrderItem::STATUS_PAID, 'odi_is_subscription' => false) as $field => $value) {
	$once->set($field, $value);
}
$once->save();
$mbt_register_order_rows($once->key);
MobileBilling::applyAppStoreEvent('DID_RENEW', null, array_merge($both_txn, array('productId' => 'test.mbt.basic.monthly-' . $mbt_run, 'price' => 2990)), null);
$both_item->load();
$user5_tier = SubscriptionTier::GetUserTier($user5->key);
check((int)$both_item->get('odi_pro_product_id') === (int)$cheap_product->key && $user5_tier !== null && (int)$user5_tier->key === (int)$tier->key,
	'a cheaper plan leaves a member the higher tier they bought once', $user5_tier ? $user5_tier->get('sbt_display_name') : 'no tier');

MbtSignals::$heard = array();
$result = MobileBilling::applyAppStoreEvent('EXPIRED', 'VOLUNTARY', $apple_txn, null);
$apple_item->load();
check($result['processed'] && $apple_item->get('odi_subscription_cancelled_time') !== null, 'EXPIRED cancels the order item');
check(SubscriptionTier::GetUserTier($user1->key) === null, 'EXPIRED revokes the tier via handleSubscriptionExpired');
MobileBilling::applyAppStoreEvent('REFUND', null, array_merge($apple_txn, array('revocationDate' => time() * 1000)), null);
$apple_item->load();
check($apple_item->get('odi_refund_time') !== null && array_keys(MbtSignals::$heard, 'subscription.cancelled app_store ' . $apple_item->key, true) === array(0),
	'a refund after the expiry is recorded, and the ending is announced once', json_encode(MbtSignals::$heard));

// Token linkage: a notification for a never-claimed transaction reaches the
// user through the appAccountToken and creates the subscription.
check(MobileBilling::userIdFromAppAccountToken(MobileBilling::appAccountTokenForUser($user2->key)) === (int)$user2->key, 'app account token round-trips the user id');

$token_txn = array_merge($apple_txn, array(
	'originalTransactionId' => 'mbt-original-2-' . $mbt_run,
	'appAccountToken'       => MobileBilling::appAccountTokenForUser($user2->key),
	'expiresDate'           => (time() + 30 * 86400) * 1000,
));
$result = MobileBilling::applyAppStoreEvent('SUBSCRIBED', 'INITIAL_BUY', $token_txn, null);
check($result['processed'], 'SUBSCRIBED with no prior claim creates the subscription via token linkage');
$user2_tier = SubscriptionTier::GetUserTier($user2->key);
check($user2_tier !== null && (int)$user2_tier->key === (int)$tier->key, 'token-linked subscription granted the tier');
$user2_items = new MultiOrderItem(array('odi_app_store_original_transaction_id' => 'mbt-original-2-' . $mbt_run));
$user2_items->load();
foreach ($user2_items as $item) { $mbt_register_order_rows($item->key); }

// The refund of a month paid for before: the plan paid for since goes on.
$running = new OrderItem((int)$item->key, TRUE);
$result = MobileBilling::applyAppStoreEvent('REFUND', null, array_merge($token_txn, array('transactionId' => 'mbt-txn-old-' . $mbt_run,
	'expiresDate' => (time() - 86400) * 1000, 'revocationDate' => time() * 1000)), null);
$running->load();
check($result['processed'] && !$running->subscription_has_ended() && $running->get('odi_refund_time') === null && SubscriptionTier::GetUserTier($user2->key) !== null,
	'a refund of an earlier month leaves the plan paid for since', json_encode(array($result, $running->get('odi_subscription_status'), $running->get('odi_refund_time'))));
$restored = '';
try { MobileBilling::claimAppStoreTransaction($user2->key, $token_txn); } catch (MobileBillingException $e) { $restored = $e->getMessage(); }
check($restored === '', 'and the member can restore it', $restored);

// Refund revokes
$result = MobileBilling::applyAppStoreEvent('REFUND', null, array_merge($token_txn, array('revocationDate' => time() * 1000)), null);
check($result['processed'], 'REFUND event processes');
check(SubscriptionTier::GetUserTier($user2->key) === null, 'refund revokes tier benefits (net-new refund-driven revocation)');
$user2_items = new MultiOrderItem(array('odi_app_store_original_transaction_id' => 'mbt-original-2-' . $mbt_run));
$user2_items->load();
foreach ($user2_items as $item) {
	check($item->get('odi_refund_time') !== null, 'refund timestamp recorded on the order item');
}

// ---------------------------------------------------------------------------
section('A refunded App Store purchase is not claimed again');
// ---------------------------------------------------------------------------

$back_item = null;
foreach ($user2_items as $item) { $back_item = $item; }
$refund_time = strtotime($back_item->get('odi_refund_time') . ' UTC');
/** The member posts $receipt: [what they are told, the line's state, whether they have the tier]. */
$posted = function (array $receipt) use ($user2, $back_item): array {
	$told = '';
	try { MobileBilling::claimAppStoreTransaction($user2->key, $receipt); } catch (MobileBillingException $e) { $told = $e->getMessage(); }
	$back_item->load();
	return array($told, (string)$back_item->get('odi_subscription_status'), SubscriptionTier::GetUserTier($user2->key) !== null);
};
$refused = array('This purchase has been refunded. Subscribe again to get the plan back.', 'expired', false);
$day_before = ($refund_time - 86400) * 1000;
$got = $posted(array('signedDate' => $day_before, 'purchaseDate' => $day_before) + $token_txn);
check($got === $refused && $back_item->subscription_has_ended(), 'the receipt kept from before the refund is refused, and the member is told why',
	json_encode($got));
$got = $posted(array('purchaseDate' => $day_before) + $token_txn);
check($got === $refused, 'one that says only when it was bought is judged by that', json_encode($got));
$got = $posted(array('signedDate' => ($refund_time + 60) * 1000, 'purchaseDate' => $day_before, 'revocationDate' => $refund_time * 1000) + $token_txn);
check($got === $refused, 'the refunded one as Apple signs it since is refused in the same words', json_encode($got));
$got = $posted(array('signedDate' => ($refund_time + 60) * 1000, 'purchaseDate' => ($refund_time + 50) * 1000) + $token_txn);
check($got === array('', 'active', true) && !$back_item->subscription_has_ended(), 'a member who buys again gets the line and the tier back', json_encode($got));

// ---------------------------------------------------------------------------
section('An answer from Apple that names no status');
// ---------------------------------------------------------------------------

harness_defer(function () { AppStoreHelper::$api_response_override = null; });
/** The line, past its paid-to day, looked at while Apple's entry holds $says: [still running, its state, whether the member has the tier]. */
$apple_says = function (array $says) use ($user2, $back_item): array {
	AppStoreHelper::$api_response_override = array('data' => array(array('lastTransactions' => array(
		array('originalTransactionId' => $back_item->get('odi_app_store_original_transaction_id')) + $says))));
	$back_item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', time() - 3600));
	$back_item->save();
	$runs = (new OrderItem((int)$back_item->key, TRUE))->check_subscription_status();
	$back_item->load();
	return array($runs, (string)$back_item->get('odi_subscription_status'), SubscriptionTier::GetUserTier($user2->key) !== null);
};
foreach (array('no status' => array(), 'a status of 0' => array('status' => 0), 'a status Apple may add' => array('status' => 6)) as $what => $says) {
	$got = $apple_says($says);
	check($got === array(true, 'active', true) && !$back_item->get('odi_subscription_cancelled_time'),
		"$what: the line runs on and the member keeps the tier", json_encode($got));
}
$got = $apple_says(array('status' => 2));
check($got === array(false, 'expired', false), 'expired, once Apple says so, ends both', json_encode($got));
AppStoreHelper::$api_response_override = null;

// ---------------------------------------------------------------------------
section('Google Play claim and events');
// ---------------------------------------------------------------------------

GooglePlayHelper::$api_response_override = array('ok' => true); // short-circuits acknowledge
harness_defer(function () { GooglePlayHelper::$api_response_override = null; });

$play_purchase = array(
	'subscriptionState'          => 'SUBSCRIPTION_STATE_ACTIVE',
	'acknowledgementState'       => 'ACKNOWLEDGEMENT_STATE_PENDING',
	'lineItems'                  => array(array('productId' => 'mbt_premium_monthly-' . $mbt_run, 'expiryTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 86400))),
	'externalAccountIdentifiers' => array('obfuscatedExternalAccountId' => MobileBilling::appAccountTokenForUser($user3->key)),
);

// user3 bought it; user5 posts the purchase token first.
$threw = false; $bound_message = '';
try { MobileBilling::claimPlayPurchase($user5->key, 'com.test.mbt.android', 'mbt-play-token-1-' . $mbt_run, $play_purchase); }
catch (MobileBillingException $e) { $threw = true; $bound_message = $e->getMessage(); }
check($threw && strpos($bound_message, 'different account') !== false, 'a member claiming another member\'s Play purchase is refused', $bound_message);

$tokenless_purchase = $play_purchase;
unset($tokenless_purchase['externalAccountIdentifiers']);
$threw = false; $bound_message = '';
try { MobileBilling::claimPlayPurchase($user5->key, 'com.test.mbt.android', 'mbt-play-notoken-' . $mbt_run, $tokenless_purchase); }
catch (MobileBillingException $e) { $threw = true; $bound_message = $e->getMessage(); }
check($threw && strpos($bound_message, 'not linked') !== false, 'a Play purchase with no account token is refused', $bound_message);

$summary = MobileBilling::claimPlayPurchase($user3->key, 'com.test.mbt.android', 'mbt-play-token-1-' . $mbt_run, $play_purchase);
$play_item = $mbt_register_order_rows($summary['order_item_id']);

check($summary['payment_source'] === 'play_store', 'Play claim records play_store payment source');
$user3_tier = SubscriptionTier::GetUserTier($user3->key);
check($user3_tier !== null && (int)$user3_tier->key === (int)$tier->key, 'Play claim grants the tier');
check($play_item->get('odi_play_purchase_token') === 'mbt-play-token-1-' . $mbt_run, 'order item stores the purchase token');

$threw = false;
try { MobileBilling::claimPlayPurchase($user3->key, 'com.evil.android', 'mbt-play-x-' . $mbt_run, $play_purchase); }
catch (MobileBillingException $e) { $threw = true; }
check($threw, 'unknown package name is rejected');

harness_set_setting_mem('debug', '0');
$threw = false;
try { MobileBilling::claimPlayPurchase($user3->key, 'com.test.mbt.android', 'mbt-play-y-' . $mbt_run, array_merge($play_purchase, array('testPurchase' => new stdClass()))); }
catch (MobileBillingException $e) { $threw = true; }
check($threw, 'license-tester purchase rejected when debug is off');
harness_set_setting_mem('debug', '1');

// Cancellation (auto-renew off, still entitled)
$cancelled_purchase = array_merge($play_purchase, array('subscriptionState' => 'SUBSCRIPTION_STATE_CANCELED', 'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED'));
$result = MobileBilling::applyPlayEvent(3, 'com.test.mbt.android', 'mbt-play-token-1-' . $mbt_run, $cancelled_purchase);
$play_item->load();
check($result['processed'] && $play_item->get('odi_subscription_cancel_at_period_end'), 'RTDN CANCELED sets cancel-at-period-end, still entitled');
check($play_item->check_subscription_status(), 'cancelled-but-not-expired Play subscription stays entitled');

// A notification only says why: the state is what Google answers when asked.
$result = MobileBilling::applyPlayEvent(12, 'com.test.mbt.android', 'mbt-play-token-1-' . $mbt_run, $play_purchase);
$play_item->load();
check($result['processed'] && !$play_item->get('odi_refund_time') && $play_item->get('odi_subscription_status') === 'active' && !$play_item->get('odi_subscription_cancelled_time')
	&& SubscriptionTier::GetUserTier($user3->key) !== null, 'a notification that says revoked, of a plan Google says is running, ends and refunds nothing', $result['message']);

// Expiry revokes
$expired_purchase = array_merge($play_purchase, array('subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED', 'acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED'));
$result = MobileBilling::applyPlayEvent(13, 'com.test.mbt.android', 'mbt-play-token-1-' . $mbt_run, $expired_purchase);
$play_item->load();
check($result['processed'] && $play_item->get('odi_subscription_cancelled_time') !== null, 'RTDN EXPIRED cancels the order item');
check(SubscriptionTier::GetUserTier($user3->key) === null, 'RTDN EXPIRED revokes the tier');

// ---------------------------------------------------------------------------
section('A Play purchase Google no longer knows');
// ---------------------------------------------------------------------------

$known_purchase = array_merge($play_purchase, array('acknowledgementState' => 'ACKNOWLEDGEMENT_STATE_ACKNOWLEDGED'));
foreach (array('cached_access_token' => 'mbt', 'cached_access_token_expires' => time() + 3600) as $name => $value) {
	(new ReflectionProperty('GooglePlayHelper', $name))->setValue(null, $value);
}
harness_defer(function () {
	GooglePlayHelper::$http_override = null;
	(new ReflectionProperty('GooglePlayHelper', 'cached_access_token'))->setValue(null, null);
});
$google = function (int $code, string $reason) {
	GooglePlayHelper::$http_override = function () use ($code, $reason) {
		return array($code, $reason === '' ? '' : json_encode(array('error' => array('errors' => array(array('reason' => $reason))))));
	};
};
$over_day = gmdate('Y-m-d H:i:s', time() - 3600);
$later_day = gmdate('Y-m-d H:i:s', time() + 5 * 86400);
foreach (array(array(410, 'subscriptionPurchaseNoLongerAvailable'), array(404, 'notFound')) as list($code, $reason)) {
	GooglePlayHelper::$api_response_override = array('ok' => true);
	$summary = MobileBilling::claimPlayPurchase($user3->key, 'com.test.mbt.android', 'mbt-play-gone-' . $code . '-' . $mbt_run, $known_purchase);
	$gone_item = $mbt_register_order_rows($summary['order_item_id']);
	GooglePlayHelper::$api_response_override = null;
	/** The line, paid to $day, looked at while Google answers $answer: [still running, its state, whether the member has the tier]. */
	$looked_at = function (?string $day, array $answer) use ($gone_item, $google, $user3): array {
		$gone_item->load();
		$gone_item->set('odi_subscription_period_end', $day);
		$gone_item->save();
		$google($answer[0], $answer[1]);
		$runs = (new OrderItem((int)$gone_item->key, TRUE))->check_subscription_status();
		$gone_item->load();
		return array($runs, (string)$gone_item->get('odi_subscription_status'), SubscriptionTier::GetUserTier($user3->key) !== null);
	};
	MbtSignals::$heard = array();
	$kept = array(true, 'active', true);
	foreach (array(
		'Google down' => array($over_day, array(503, '')),
		'an app Google does not know' => array($over_day, array(404, 'applicationNotFound')),
		"a $code while the line is paid to a later day" => array($later_day, array($code, $reason)),
		"a $code with no paid-to day on record" => array(null, array($code, $reason)),
	) as $what => list($day, $answer)) {
		$got = $looked_at($day, $answer);
		check($got === $kept, "$what: the line runs on and the member keeps the tier", json_encode($got));
	}
	// The refresh itself, asked of a line paid to a later day.
	$gone_item->set('odi_subscription_period_end', $later_day);
	$gone_item->save();
	$said = '';
	try { GooglePlayHelper::update_subscription_in_order_item(new OrderItem((int)$gone_item->key, TRUE)); }
	catch (GooglePlayPurchaseGoneException $e) { $said = $e->getMessage(); }
	$gone_item->load();
	check(strpos($said, 'HTTP ' . $code) !== false && $gone_item->get('odi_subscription_status') === 'active' && !MbtSignals::$heard,
		"a refresh of a line paid to a later day answers $code as a failure and stores nothing", $said . ' ' . json_encode(MbtSignals::$heard));
	$got = $looked_at($over_day, array($code, $reason));
	check($got === array(false, 'expired', false) && $gone_item->subscription_has_ended(), "a $code once the day it was paid to is past: the line is over and its tier goes",
		json_encode($got));
	$looked_at($over_day, array($code, $reason));
	check(count(array_keys(MbtSignals::$heard, 'subscription.cancelled play_store ' . $gone_item->key, true)) === 1
		&& count(array_filter(MbtSignals::$heard, function ($h) { return strpos($h, 'subscription.expired') === 0; })) === 1,
		'its end is announced once, however often it is looked at', json_encode(MbtSignals::$heard));

	// Google's answer was wrong after all: the member pays, and has it back.
	GooglePlayHelper::$api_response_override = array('ok' => true);
	if ($code === 410) {
		MobileBilling::applyPlayEvent(2, 'com.test.mbt.android', 'mbt-play-gone-' . $code . '-' . $mbt_run, $known_purchase);
	} else {
		MobileBilling::claimPlayPurchase($user3->key, 'com.test.mbt.android', 'mbt-play-gone-' . $code . '-' . $mbt_run, $known_purchase);
	}
	$gone_item->load();
	check($gone_item->get('odi_subscription_status') === 'active' && !$gone_item->subscription_has_ended() && SubscriptionTier::GetUserTier($user3->key) !== null,
		($code === 410 ? 'a renewal Google tells of' : 'the member restoring the purchase') . ' brings the line and the tier back',
		$gone_item->get('odi_subscription_status') . ' ' . $gone_item->get('odi_subscription_cancelled_time'));
	MobileBilling::applyPlayEvent(13, 'com.test.mbt.android', 'mbt-play-gone-' . $code . '-' . $mbt_run,
		array_merge($known_purchase, array('subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED')));
}

// ---------------------------------------------------------------------------
section('An answer from Google that names no state');
// ---------------------------------------------------------------------------

$mute_token = 'mbt-play-mute-' . $mbt_run;
$summary = MobileBilling::claimPlayPurchase($user3->key, 'com.test.mbt.android', $mute_token, $known_purchase);
$mute_item = $mbt_register_order_rows($summary['order_item_id']);
GooglePlayHelper::$api_response_override = null;
$mute_state = function () use ($mute_item, $user3): array {
	$mute_item->load();
	return array((string)$mute_item->get('odi_subscription_status'), (bool)$mute_item->get('odi_subscription_cancelled_time'),
		SubscriptionTier::GetUserTier($user3->key) !== null);
};
$runs_on = array('active', false, true);
MbtSignals::$heard = array();
foreach (array('an empty 200' => '', 'an answer with no state' => '{"kind":"x"}', 'a state left unspecified' => '{"subscriptionState":"SUBSCRIPTION_STATE_UNSPECIFIED"}',
		'a state Google may add' => '{"subscriptionState":"SUBSCRIPTION_STATE_RESTING"}') as $what => $body) {
	$mute_item->load();
	$mute_item->set('odi_subscription_period_end', $over_day);
	$mute_item->save();
	GooglePlayHelper::$http_override = function () use ($body) { return array(200, $body); };
	$runs = (new OrderItem((int)$mute_item->key, TRUE))->check_subscription_status();
	check($runs && $mute_state() === $runs_on, "$what: the line runs on and the member keeps the tier", json_encode($mute_state()));

	// The webhook does both of these: read the purchase, then act on it.
	$failed = '';
	try {
		MobileBilling::applyPlayEvent(4, 'com.test.mbt.android', $mute_token, (array)json_decode($body, true));
	} catch (GooglePlayHelperException $e) { $failed = $e->getMessage(); }
	check($failed !== '' && $mute_state() === $runs_on, "$what with a notification: it fails, so Google sends it again, and nothing is stored", $failed);
}
check(!MbtSignals::$heard, 'and no ending was announced', json_encode(MbtSignals::$heard));
GooglePlayHelper::$http_override = function () { return array(200, ''); };
$failed = '';
try { GooglePlayHelper::getSubscriptionPurchase('com.test.mbt.android', $mute_token); } catch (GooglePlayHelperException $e) { $failed = $e->getMessage(); }
check(strpos($failed, 'no state') !== false, 'a member who claims meets the same: the purchase could not be verified, not that it is over', $failed);
check(GooglePlayHelper::acknowledgeSubscription('com.test.mbt.android', 'x', $mute_token) === true, 'an acknowledge, which Google answers with nothing, is still good');
GooglePlayHelper::$http_override = null;
GooglePlayHelper::$api_response_override = array('ok' => true);

// A refunded Play purchase needs no such check: Google is asked at each claim.
MobileBilling::applyPlayEvent(12, 'com.test.mbt.android', $mute_token, array_merge($known_purchase, array('subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED')));
$told = '';
try { MobileBilling::claimPlayPurchase($user3->key, 'com.test.mbt.android', $mute_token, array_merge($known_purchase, array('subscriptionState' => 'SUBSCRIPTION_STATE_EXPIRED'))); }
catch (MobileBillingException $e) { $told = $e->getMessage(); }
check($told !== '' && $mute_item->load() !== false && $mute_item->get('odi_refund_time') && $mute_state() === array('expired', true, false),
	'a refunded Play purchase claimed again is refused by what Google says now', $told . ' ' . json_encode($mute_state()));
$summary = MobileBilling::claimPlayPurchase($user3->key, 'com.test.mbt.android', $mute_token . '-again', $known_purchase);
$mbt_register_order_rows($summary['order_item_id']);
check(SubscriptionTier::GetUserTier($user3->key) !== null, 'and a member who buys again has a new purchase, which gets in');

// ---------------------------------------------------------------------------
section('Payment source model');
// ---------------------------------------------------------------------------

$derived = new OrderItem(NULL);
$derived->set('odi_stripe_subscription_id', 'sub_123');
check($derived->get_payment_source() === 'stripe', 'legacy rows derive stripe from the provider column');
$derived2 = new OrderItem(NULL);
check($derived2->get_payment_source() === 'none', 'rows with no provider read none');
$apple_item->load();
check($apple_item->get_payment_source() === 'app_store', 'stored payment source wins');

harness_finish();
?>
