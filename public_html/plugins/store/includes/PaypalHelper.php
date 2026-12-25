<?php
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));

/** PayPal could not be read: no answer, a refusal, or an answer that says nothing. Nothing is known, so nothing is to be stored. */
class PaypalHelperException extends Exception {}

class PaypalHelper{

	/** How long one call may take, as a call to the other stores. */
	const TIMEOUT_SECONDS = 15;

	private $api_key;
	private $api_secret_key;
	private $return_url;
	private $cancel_url;
	private $endpoint;
	public $test_mode;
	public $currency = 'USD';

	public function __construct() {
		
		$settings = Globalvars::get_instance();
		$session = SessionControl::get_instance();

		if(StripeHelper::isTestMode()){
			$this->api_key = $settings->get_setting('paypal_api_key_test');
			$this->api_secret_key = $settings->get_setting('paypal_api_secret_test');
			$this->endpoint = 'https://api-m.sandbox.paypal.com';
			$this->test_mode = true;
		}
		else{
			$this->api_key = $settings->get_setting('paypal_api_key');
			$this->api_secret_key = $settings->get_setting('paypal_api_secret');
			$this->endpoint = 'https://api-m.paypal.com';
			$this->test_mode = false;			
		}

		if(!$this->api_key || !$this->api_secret_key){
			throw new SystemDisplayablePermanentError("Paypal api keys are not present.");
			exit();			
		}
		
		// Every amount sent to PayPal is in the site's currency, as Stripe's are.
		$site_currency = strtoupper(trim((string)$settings->get_setting('site_currency')));
		if ($site_currency !== '') {
			$this->currency = $site_currency;
		}

		$this->return_url = LibraryFunctions::get_absolute_url(StoreAddress::get('cart', 'charge'));
		$this->cancel_url = LibraryFunctions::get_absolute_url(StoreAddress::get('cart', 'checkout'));

	}
	
	public function build_item_array($cart_items){
		// Recurring items are handled separately via output_paypal_subscription_checkout_code()
		$line_items = array();
		$order_total = 0;

		foreach ($cart_items as $item) {
			if($item['recurring']){
				continue;
			}

			$unit_price = $item['price'] - $item['discount'];
			$line_total = $unit_price * $item['quantity'];
			$order_total += $line_total;

			$line_items[] = array(
				'name' => $item['name'],
				'quantity' => (string)$item['quantity'],
				'unit_amount' => array(
					'currency_code' => $this->currency,
					'value' => number_format($unit_price, 2, '.', ''),
				),
			);
		}

		if(empty($line_items)){
			return false;
		}

		$purchase_unit = array(
			'amount' => array(
				'currency_code' => $this->currency,
				'value' => number_format($order_total, 2, '.', ''),
				'breakdown' => array(
					'item_total' => array(
						'currency_code' => $this->currency,
						'value' => number_format($order_total, 2, '.', ''),
					),
				),
			),
			'items' => $line_items,
		);

		return [
			"intent" => "CAPTURE",
			"purchase_units" => [$purchase_unit],
		];
	}
	
	/**
	 * The PayPal buttons for a one-time cart. $cart_hash is the cart the page
	 * showed: the record action refuses a cart changed since, before PayPal is
	 * asked for anything.
	 */
	public function output_paypal_checkout_code($data, $cart_hash = ''){
		if(!$data){
			return false;
		}

		$settings = Globalvars::get_instance();
		$venmo_param = '';
		if ($settings->get_setting('use_venmo_checkout') && strtoupper($settings->get_setting('site_currency')) === 'USD') {
			$venmo_param = '&enable-funding=venmo';
		}

		$output = '
		<div class="flex justify-end"><div class="inline-flex justify-end mt-3 mr-3 border border-transparent shadow-sm text-sm font-medium rounded-md text-white focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 ">
			<div id="paypal-button-container"></div>
		  </div></div>

		  <script src="https://www.paypal.com/sdk/js?client-id='.urlencode((string)$this->api_key).'&currency='.urlencode($this->currency).$venmo_param.'&disable-funding=paylater"></script>
		  '
		  // The buttons' code is assets/js/paypal-buttons.js; what it needs is data.
		  . PageScript::json('paypal-checkout-config', array(
			'mode'       => 'order',
			'cart_cs'    => (string)$cart_hash,
			'return_url' => (string)$this->return_url,
			'order'      => $data,
		  ))
		  . PageScript::src('plugins/store/assets/js/paypal-buttons.js', false);
		  return $output;

	}
	
	/**
	 * The subscription's plan and the reference of the checkout's record of
	 * what it is for come from store/checkout_record_paypal as the button is
	 * pressed (ShoppingCart::record_payment()); PayPal returns the reference on
	 * the subscription.
	 */
	public function output_paypal_subscription_checkout_code($cart_hash = ''){ 
	
		$output = '
		<div class="flex justify-end"><div class="inline-flex justify-end mt-3 mr-3 border border-transparent shadow-sm text-sm font-medium rounded-md text-white focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 ">
			<div id="paypal-button-container"></div>
		  </div></div>
 <script src="https://www.paypal.com/sdk/js?client-id='.urlencode((string)$this->api_key).'&currency='.urlencode($this->currency).'&intent=subscription&vault=true&disable-funding=paylater">
   </script>
 '
		  . PageScript::json('paypal-checkout-config', array(
			'mode'       => 'subscription',
			'cart_cs'    => (string)$cart_hash,
			'return_url' => (string)$this->return_url,
		  ))
		  . PageScript::src('plugins/store/assets/js/paypal-buttons.js', false);
		  
		  return $output;
		
	}
	
	/**
	 * The PayPal plan a cart's subscription line is billed on, found or made
	 * at PayPal (product, then plan by its name, plan_name()), or null for a
	 * cart with no subscription.
	 *
	 * @throws PaypalHelperException when PayPal cannot be asked, or makes no plan
	 */
	public function plan_for_cart($cart) {
		$plan_id = null;
		foreach ($cart->items as $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			if (!$product_version->is_subscription()) {
				continue;
			}
			if (!$paypal_product = $this->searchProduct($product->get('pro_name'))) {
				$paypal_product = self::made($this->createProduct($product), 'product');
			}
			$amount = round($price - $discount, 2);
			if (!$paypal_plan = $this->searchPlans($this->plan_name($product, $product_version, $amount), $paypal_product['id'])) {
				$paypal_plan = self::made($this->createPlan($paypal_product['id'], $product_version, $amount), 'plan');
			}
			$plan_id = $paypal_plan['id'];
		}
		return $plan_id;
	}

	/** What PayPal answered to "make this", when it made it: a refusal carries no id. */
	private static function made($answer, string $what): array {
		if (!is_array($answer) || empty($answer['id'])) {
			throw new PaypalHelperException('PayPal made no ' . $what . ': ' . (is_array($answer) ? trim(($answer['name'] ?? '') . ' ' . ($answer['details'][0]['issue'] ?? '') . ' ' . ($answer['message'] ?? '')) : 'no answer'));
		}
		return $answer;
	}

	/**
	 * The name a plan is found by, so it says all that makes one plan another:
	 * the product, the amount with its currency, how often, and the free trial.
	 */
	protected function plan_name($product, $product_version, $amount): string {
		$trial_days = (int)$product_version->get('prv_trial_period_days');
		$terms = '-' . $amount . ' ' . $this->currency . '/' . $product_version->is_subscription() . ($trial_days ? '-trial' . $trial_days : '');
		return mb_substr((string)$product->get('pro_name'), 0, 127 - mb_strlen($terms)) . $terms;
	}

	//UNUSED IN CURRENT IMPLEMENTATION
	public function createPayment($data){
		
		$access_token=$this->getAccessToken();
		$curl = curl_init();
		
		curl_setopt_array($curl, array(
		  CURLOPT_URL => $this->endpoint.'/v2/checkout/orders',
		  CURLOPT_RETURNTRANSFER => true,
		  CURLOPT_ENCODING => '',
		  CURLOPT_MAXREDIRS => 10,
		  CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
		  CURLOPT_FOLLOWLOCATION => true,
		  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
		  CURLOPT_CUSTOMREQUEST => 'POST',
		  CURLOPT_POSTFIELDS =>json_encode($data),
		  CURLOPT_HTTPHEADER => array(
			'Content-Type: application/json',
			"Authorization: Basic $access_token"
		  ),
		));

		$response = curl_exec($curl);

		return json_decode($response,true);

	}
	
	//UNUSED IN CURRENT IMPLEMENTATION
	public function capturePayment($payment_id){
		$curl = curl_init();
		$access_token=$this->getAccessToken();
		curl_setopt_array($curl, array(
		  CURLOPT_URL => $this->endpoint."/v2/checkout/orders/$payment_id/capture",
		  CURLOPT_RETURNTRANSFER => true,
		  CURLOPT_ENCODING => '',
		  CURLOPT_MAXREDIRS => 10,
		  CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
		  CURLOPT_FOLLOWLOCATION => true,
		  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
		  CURLOPT_CUSTOMREQUEST => 'POST',
		  CURLOPT_POSTFIELDS =>'{}',
		  CURLOPT_HTTPHEADER => array(
			'Content-Type: application/json',
			"Authorization: Basic $access_token"
		  ),
		));

		$response = curl_exec($curl);

		return json_decode($response,true);
	}
	
    public function validatePayment($payment_id){
		
		$access_token=$this->getAccessToken();
		$curl = curl_init();

		curl_setopt_array($curl, array(
		  CURLOPT_URL => $this->endpoint.'/v2/checkout/orders/'.rawurlencode((string)$payment_id),
		  CURLOPT_RETURNTRANSFER => true,
		  CURLOPT_ENCODING => '',
		  CURLOPT_MAXREDIRS => 10,
		  CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
		  CURLOPT_FOLLOWLOCATION => true,
		  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
		  CURLOPT_CUSTOMREQUEST => 'GET',
		  CURLOPT_HTTPHEADER => array(
			"Authorization: Basic $access_token"
		   ),
		));

		$response = curl_exec($curl);

		return json_decode($response,true);

	}
	

	/** The oldest product of this name at PayPal, or false. */
	public function searchProduct($product_title){
		foreach ($this->listProduct() as $product) {
			if ($product['name'] === (string)$product_title) {
				return $product;
			}
		}
		return false;
	}

	/** @return array[] every product at PayPal, the oldest first */
	public function listProduct(): array {
		return $this->list_all('/v1/catalogs/products?', 'products');
	}

	/**
	 * Every row of one of PayPal's lists. PayPal lists the oldest first, ten to
	 * a page unless asked and twenty at most, so what this site made last is on
	 * the last page: a list read in part finds nothing new, and what it was
	 * searched for is made again at every sale.
	 *
	 * @throws PaypalHelperException when a page cannot be read
	 */
	private function list_all(string $path, string $rows): array {
		$all = array();
		for ($page = 1; ; $page++) {
			list($code, $body) = $this->get($path . 'page_size=20&page=' . $page);
			$said = json_decode((string)$body, true);
			if ($code < 200 || $code >= 300 || !is_array($said)) {
				throw new PaypalHelperException('PayPal could not list its ' . $rows . ': ' . ($code === 0 ? 'no answer' : 'HTTP ' . $code));
			}
			$found = (array)($said[$rows] ?? array());
			$all = array_merge($all, $found);
			if (!$found || !in_array('next', array_column((array)($said['links'] ?? array()), 'rel'), true)) {
				return $all;
			}
		}
	}
	
	
	//PAYPAL PRODUCT CREATION
	public function createProduct($product){
		$access_token = $this->getAccessToken();
			$settings = Globalvars::get_instance();
			$webDir = $settings->get_setting('webDir');
		
		// Prepare the data as an associative array
	
		// Strip HTML and truncate description to PayPal's 127 char limit
		$description = trim(strip_tags($product->get('pro_description') ?? ''));
		if (mb_strlen($description) > 127) {
			$description = mb_substr($description, 0, 124) . '...';
		}
		if (empty($description)) {
			$description = $product->get('pro_name');
		}

		$postData = array(
			"name" => $product->get('pro_name'),
			"description" => $description,
			"type" => "DIGITAL",  //PHYSICAL, DIGITAL, OR SERVICE
			//"category" => "SOFTWARE",  //Category, see:  https://developer.paypal.com/docs/api/catalog-products/v1/#products_create
			//"image_url" => "https://example.com/streaming.jpg",
			"home_url" => LibraryFunctions::get_absolute_url($product->get_url()),
		);

	 
		$jsonData = json_encode($postData);

		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint.'/v1/catalogs/products',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_ENCODING => '',
			CURLOPT_MAXREDIRS => 10,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
			CURLOPT_CUSTOMREQUEST => 'POST',
			CURLOPT_POSTFIELDS => $jsonData,
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				"Authorization: Basic $access_token"
			),
		));

		$response = curl_exec($curl);

		$response = json_decode($response, true);
		return $response;
	}


	/**
	 * The plan of this name on this product, or false. One switched off at
	 * PayPal is passed over: PayPal takes no subscription on it.
	 */
	public function searchPlans($title, $paypal_product_id){
		foreach ($this->listPlans($paypal_product_id) as $plan) {
			if ($plan['name'] === (string)$title && ($plan['status'] ?? '') === 'ACTIVE') {
				return $plan;
			}
		}
		return false;
	}

	/** @return array[] every plan of this product at PayPal, the oldest first */
	public function listPlans($paypal_product_id): array {
		return $this->list_all('/v1/billing/plans?product_id=' . rawurlencode((string)$paypal_product_id) . '&', 'plans');
	}

	/** What a plan is made of. A trial is a first cycle that costs nothing, then the regular ones, without an end. */
	protected function plan_body($paypal_product_id, $product_version, $amount): array {
		$product = new Product($product_version->get('prv_pro_product_id'), TRUE);
		$cycles = array();
		$trial_days = (int)$product_version->get('prv_trial_period_days');
		if ($trial_days > 0) {
			// PayPal takes a cycle of at most 365 days; a longer trial is one of single days.
			$in_one = $trial_days <= 365;
			$cycles[] = array(
				'frequency' => array('interval_unit' => 'DAY', 'interval_count' => $in_one ? $trial_days : 1),
				'tenure_type' => 'TRIAL',
				'sequence' => 1,
				'total_cycles' => $in_one ? 1 : $trial_days,
			);
		}
		$cycles[] = array(
			'frequency' => array('interval_unit' => strtoupper($product_version->is_subscription()), 'interval_count' => 1),
			'tenure_type' => 'REGULAR',
			'sequence' => count($cycles) + 1,
			'total_cycles' => 0,
			'pricing_scheme' => array('fixed_price' => array('value' => $amount, 'currency_code' => $this->currency)),
		);
		return array(
			'product_id' => $paypal_product_id,
			'name' => $this->plan_name($product, $product_version, $amount),
			'status' => 'ACTIVE',
			'billing_cycles' => $cycles,
			'payment_preferences' => array('auto_bill_outstanding' => true, 'payment_failure_threshold' => 3),
		);
	}

	//PAYPAL PLAN CREATION
	public function createPlan($paypal_product_id, $product_version, $amount){
		$access_token = $this->getAccessToken();
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint.'/v1/billing/plans',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_ENCODING => '',
			CURLOPT_MAXREDIRS => 10,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
			CURLOPT_CUSTOMREQUEST => 'POST',
			CURLOPT_POSTFIELDS => json_encode($this->plan_body($paypal_product_id, $product_version, $amount)),
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				"Authorization: Basic $access_token"
			),
		));

		$response = curl_exec($curl);
		return json_decode($response,true);
    }
	
	// function to create Subscription:-
	public function createSubscription($plan_id) {
		$access_token = $this->getAccessToken();
		$subscription_url = $this->endpoint.'/v1/billing/subscriptions';

		$subscription_data = array(
			'plan_id' => $plan_id,
			'start_time' => gmdate('Y-m-d\TH:i:s\Z', strtotime('+1 day')),
			'quantity' => 1,
			/*'shipping_amount' => array(
				'currency_code' => 'USD',
				'value' => '10.00', 
			),*/
			'application_context' => array( 
				"return_url" => $this->return_url,
				"cancel_url" => $this->cancel_url,
			), 
		);

		$json_data = json_encode($subscription_data);
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $subscription_url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($ch, CURLOPT_TIMEOUT, self::TIMEOUT_SECONDS);
		curl_setopt($ch, CURLOPT_POST, 1);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $json_data);
		curl_setopt($ch, CURLOPT_HTTPHEADER, array(
			'Content-Type: application/json',
			"Authorization: Basic $access_token"
		));

		$result = curl_exec($ch);
		return json_decode($result, true);
	}
	
	/**
	 * The state a subscription line holds here for what PayPal says of it
	 * (subDetails(), or a subscription event's resource). PayPal keeps a
	 * subscription ACTIVE while its payments fail, until its plan's failure
	 * threshold suspends it; failed_payments_count is how many have failed in a
	 * row, 0 again once one is paid. So ACTIVE with failures is past_due here.
	 *
	 * @throws PaypalHelperException $details names no status: that is no state,
	 *         and a line keeps the one it has
	 */
	public static function line_state(array $details): string {
		$status = is_string($details['status'] ?? null) ? strtolower(trim($details['status'])) : '';
		if ($status === '') {
			throw new PaypalHelperException('PayPal gave no status for the subscription');
		}
		$states = array('approved' => 'active', 'cancelled' => 'canceled');
		$state = $states[$status] ?? $status;
		return $state === 'active' && (int)($details['billing_info']['failed_payments_count'] ?? 0) > 0 ? 'past_due' : $state;
	}

	/**
	 * What PayPal says of a subscription: its details, with their status, or
	 * array('name' => 'RESOURCE_NOT_FOUND', ...) for one PayPal does not know.
	 *
	 * @throws PaypalHelperException it could not be read (no answer, refused
	 *         credentials, a rate limit, an error of PayPal's, a body with no
	 *         status), which says nothing of the subscription
	 */
	public function subDetails($sub_id){
		$said = $this->ask('/v1/billing/subscriptions/', (string)$sub_id, 'subscription');
		if (($said['name'] ?? '') === 'RESOURCE_NOT_FOUND') {
			return $said;
		}
		if (!is_string($said['status'] ?? null) || $said['status'] === '') {
			throw new PaypalHelperException('PayPal answered about subscription ' . $sub_id . ' with no status');
		}
		return $said;
	}

	/**
	 * The PayPal order (ord_paypal_order_id) that $capture_id, the payment
	 * taken for it, belongs to; '' for one PayPal does not know or that no
	 * order was made for.
	 *
	 * @throws PaypalHelperException it could not be read
	 */
	public function order_of_capture(string $capture_id): string {
		$said = $this->ask('/v2/payments/captures/', $capture_id, 'payment');
		return (string)($said['supplementary_data']['related_ids']['order_id'] ?? '');
	}

	/**
	 * The subscription that $sale_id, one of its payments, was taken for; ''
	 * for one PayPal does not know or that is no subscription's.
	 *
	 * @throws PaypalHelperException it could not be read
	 */
	public function subscription_of_sale(string $sale_id): string {
		return (string)($this->ask('/v1/payments/sale/', $sale_id, 'payment')['billing_agreement_id'] ?? '');
	}

	/**
	 * The payment (sale) that $refund_id gave money back on; '' for a refund
	 * PayPal does not know or that is no sale's.
	 *
	 * @throws PaypalHelperException it could not be read
	 */
	public function sale_of_refund(string $refund_id): string {
		return (string)($this->ask('/v1/payments/refund/', $refund_id, 'refund')['sale_id'] ?? '');
	}

	/**
	 * What PayPal says of $id, at $path: the answer's body, or
	 * array('name' => 'RESOURCE_NOT_FOUND', ...) for one it does not know.
	 *
	 * @param string $what what $id is, for the message
	 * @throws PaypalHelperException it could not be read
	 */
	private function ask(string $path, string $id, string $what): array {
		list($code, $body, $transport) = $this->get($path . rawurlencode($id));
		$said = json_decode((string)$body, true);
		if ($code === 404 && is_array($said) && ($said['name'] ?? '') === 'RESOURCE_NOT_FOUND') {
			return $said;
		}
		if ($code < 200 || $code >= 300) {
			$why = $code === 0 ? 'no answer' . ($transport !== '' ? ' (' . $transport . ')' : '')
				: 'HTTP ' . $code . (is_string($said['name'] ?? null) ? ' ' . $said['name'] : '');
			throw new PaypalHelperException('PayPal could not be asked about ' . $what . ' ' . $id . ': ' . $why);
		}
		if (!is_array($said)) {
			throw new PaypalHelperException('PayPal answered about ' . $what . ' ' . $id . ' with nothing that can be read');
		}
		return $said;
	}

	/** The second before PayPal is asked the same thing again; a test has none to lose. */
	public function wait_to_ask_again(): void {
		sleep(1);
	}

	/**
	 * GET a path of PayPal's API. A seam, so a test can answer for PayPal.
	 * @return array array(int HTTP status, 0 when PayPal did not answer; string body; string curl's words for no answer)
	 */
	protected function get(string $path): array {
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint . $path,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_ENCODING => '',
			CURLOPT_MAXREDIRS => 10,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
			CURLOPT_HTTPHEADER => array('Authorization: Basic ' . $this->getAccessToken()),
		));
		$body = curl_exec($curl);
		if ($body === false) {
			return array(0, '', (string)curl_error($curl));
		}
		return array((int)curl_getinfo($curl, CURLINFO_HTTP_CODE), $body, '');
	}

	/**
	 * Cancel a PayPal subscription.
	 */
	public function cancel_subscription($subscription_id, $reason = 'Customer requested cancellation') {
		$access_token = $this->getAccessToken();
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint . '/v1/billing/subscriptions/' . $subscription_id . '/cancel',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_CUSTOMREQUEST => 'POST',
			CURLOPT_POSTFIELDS => json_encode(array('reason' => $reason)),
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				"Authorization: Basic $access_token"
			),
		));
		$response = curl_exec($curl);
		$http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
		return $http_code === 204;
	}

	/**
	 * Suspend (pause) a PayPal subscription.
	 */
	public function suspend_subscription($subscription_id, $reason = 'Customer requested pause') {
		$access_token = $this->getAccessToken();
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint . '/v1/billing/subscriptions/' . $subscription_id . '/suspend',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_CUSTOMREQUEST => 'POST',
			CURLOPT_POSTFIELDS => json_encode(array('reason' => $reason)),
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				"Authorization: Basic $access_token"
			),
		));
		$response = curl_exec($curl);
		$http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
		return $http_code === 204;
	}

	/**
	 * Reactivate a suspended PayPal subscription.
	 */
	public function activate_subscription($subscription_id, $reason = 'Customer requested reactivation') {
		$access_token = $this->getAccessToken();
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint . '/v1/billing/subscriptions/' . $subscription_id . '/activate',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_CUSTOMREQUEST => 'POST',
			CURLOPT_POSTFIELDS => json_encode(array('reason' => $reason)),
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				"Authorization: Basic $access_token"
			),
		));
		$response = curl_exec($curl);
		$http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
		return $http_code === 204;
	}

	/**
	 * Get subscription transaction history.
	 */
	public function get_subscription_transactions($subscription_id, $start_time, $end_time) {
		$access_token = $this->getAccessToken();
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint . '/v1/billing/subscriptions/' . $subscription_id
				. '/transactions?start_time=' . urlencode($start_time) . '&end_time=' . urlencode($end_time),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_HTTPHEADER => array("Authorization: Basic $access_token"),
		));
		$response = curl_exec($curl);
		return json_decode($response, true);
	}

	/**
	 * Verify a PayPal webhook signature.
	 */
	public function verify_webhook_signature($headers, $body) {
		$settings = Globalvars::get_instance();
		$webhook_id = StripeHelper::isTestMode()
			? $settings->get_setting('store_paypal_webhook_id_test')
			: $settings->get_setting('store_paypal_webhook_id');

		if (!$webhook_id) {
			error_log("PayPal webhook ID not configured");
			return false;
		}

		$access_token = $this->getAccessToken();
		$verify_data = array(
			'auth_algo' => $headers['PAYPAL-AUTH-ALGO'] ?? '',
			'cert_url' => $headers['PAYPAL-CERT-URL'] ?? '',
			'transmission_id' => $headers['PAYPAL-TRANSMISSION-ID'] ?? '',
			'transmission_sig' => $headers['PAYPAL-TRANSMISSION-SIG'] ?? '',
			'transmission_time' => $headers['PAYPAL-TRANSMISSION-TIME'] ?? '',
			'webhook_id' => $webhook_id,
			'webhook_event' => json_decode($body, true),
		);

		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint . '/v1/notifications/verify-webhook-signature',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
			CURLOPT_CUSTOMREQUEST => 'POST',
			CURLOPT_POSTFIELDS => json_encode($verify_data),
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				"Authorization: Basic $access_token"
			),
		));
		$response = curl_exec($curl);

		$result = json_decode($response, true);
		return isset($result['verification_status']) && $result['verification_status'] === 'SUCCESS';
	}

	/**
	 * Whether PayPal takes this helper's credentials (live or test, as it was
	 * made): asks for an access token and throws it away at once, never
	 * keeping or logging it. For the settings page and SiteValidations.
	 * @return array http_code (int, 0 when PayPal was not reached),
	 *               transport_error (curl's words, '' when it answered),
	 *               error (PayPal's error code, '' when none)
	 */
	public function credentials_check() {
		$curl = curl_init();
		curl_setopt_array($curl, array(
			CURLOPT_URL => $this->endpoint . '/v1/oauth2/token',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 10,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
			CURLOPT_HTTPHEADER => array(
				'Accept: application/json',
				'Content-Type: application/x-www-form-urlencoded',
				'Authorization: Basic ' . $this->getAccessToken(),
			),
		));
		$response = curl_exec($curl);
		$code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$transport = $response === false ? (string)curl_error($curl) : '';
		$error = '';
		if ($code !== 200 && is_string($response)) {
			$said = json_decode($response, true);
			$error = is_array($said) && isset($said['error']) && is_string($said['error']) ? $said['error'] : '';
		}
		unset($response);
		return array('http_code' => $code, 'transport_error' => $transport, 'error' => $error);
	}

	protected function getAccessToken(){
		return $access_token=base64_encode($this->api_key.':'.$this->api_secret_key);
	}


}