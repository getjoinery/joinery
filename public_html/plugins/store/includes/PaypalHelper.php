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
	 * at PayPal (product, then plan named for the product and amount), or null
	 * for a cart with no subscription.
	 */
	public function plan_for_cart($cart) {
		$plan_id = null;
		foreach ($cart->items as $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			if (!$product_version->is_subscription()) {
				continue;
			}
			if (!$paypal_product = $this->searchProduct($product->get('pro_name'))) {
				$paypal_product = $this->createProduct($product);
			}
			$amount = $price - $discount;
			if (!$paypal_plan = $this->searchPlans($product->get('pro_name') . '-' . $amount)) {
				$paypal_plan = $this->createPlan($paypal_product['id'], $product_version, $amount);
			}
			$plan_id = $paypal_plan['id'];
		}
		return $plan_id;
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
	

	public function searchProduct($product_title){
		$response=$this->listProduct();
		
		$products=$response['products'];
		foreach ($products as $product){
			
			if($product['name'] == $product_title){
				return $product;
			}
		}
		
		return false;
	}	
	
	
	// get product list:-
	public function listProduct(){
		$access_token = $this->getAccessToken();	
		$curl=curl_init();
		curl_setopt_array($curl, array(
		  CURLOPT_URL => $this->endpoint.'/v1/catalogs/products?page_size=100',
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
		return json_decode($response, true);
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


	public function searchPlans($title){
		$response=$this->listPlans();
		$plans=$response['plans'];
		foreach ($plans as $plan){
			
			if($plan['name'] == $title){
				return $plan;
			}
		}
		
		return false;
	}	
	
	
	// get product list:-
	public function listPlans(){
		$access_token = $this->getAccessToken();	
		$curl=curl_init();
		curl_setopt_array($curl, array(
		  CURLOPT_URL => $this->endpoint.'/v1/billing/plans',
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
		return json_decode($response, true);
	}

	//PAYPAL PLAN CREATION
    public function createPlan($stripe_product_id, $product_version, $amount){
		$product = new Product($product_version->get('prv_pro_product_id'), TRUE);
		$access_token = $this->getAccessToken();
		
		
		$interval_unit = strtoupper($product_version->is_subscription());
		
		$jsonData = array(
			"product_id" => $stripe_product_id,
			"name" => $product->get('pro_name') . '-' . $amount, // you can  change the plan name
			//"description" => "Premium Plan",
			"status" => "ACTIVE",
			"billing_cycles" => array(
				/*array(
					"frequency" => array(
						"interval_unit" => "MONTH",
						"interval_count" => 1
					),
					"tenure_type" => "TRIAL",
					"sequence" => 1,
					"total_cycles" => 2,
					"pricing_scheme" => array(
						"fixed_price" => array(
							"value" => "3", 
							"currency_code" => "USD"
						)
					)
				),
				array(
					"frequency" => array(
						"interval_unit" => "MONTH",
						"interval_count" => 1
					),
					"tenure_type" => "TRIAL",
					"sequence" => 2,
					"total_cycles" => 3,
					"pricing_scheme" => array(
						"fixed_price" => array(
							"value" => "6", 
							"currency_code" => "USD"
						)
					)
				),*/
				array(
					"frequency" => array(
						"interval_unit" => $interval_unit,
						"interval_count" => 1
					),
					"tenure_type" => "REGULAR",
					"sequence" => 1,
					"total_cycles" => 0,
					"pricing_scheme" => array(
						"fixed_price" => array(
							"value" => $amount, 
							"currency_code" => $this->currency
						)
					)
				)
			),
			"payment_preferences" => array(
				"auto_bill_outstanding" => true,
				/*"setup_fee" => array(
					"value" => "10",
					"currency_code" => "USD"
				),
				"setup_fee_failure_action" => "CONTINUE",*/
				"payment_failure_threshold" => 3
			),
			/*"taxes" => array(
				"percentage" => "10",
				"inclusive" => false
			)*/
		);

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
			CURLOPT_POSTFIELDS => json_encode($jsonData),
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
			'start_time' => date('Y-m-d\TH:i:s\Z', strtotime('+1 day')),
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
		list($code, $body, $transport) = $this->get('/v1/billing/subscriptions/'.rawurlencode((string)$sub_id));
		$said = json_decode((string)$body, true);
		$said = is_array($said) ? $said : array();
		if ($code === 404 && ($said['name'] ?? '') === 'RESOURCE_NOT_FOUND') {
			return $said;
		}
		if ($code < 200 || $code >= 300) {
			$why = $code === 0 ? 'no answer' . ($transport !== '' ? ' (' . $transport . ')' : '')
				: 'HTTP ' . $code . (is_string($said['name'] ?? null) ? ' ' . $said['name'] : '');
			throw new PaypalHelperException('PayPal could not be asked about subscription ' . $sub_id . ': ' . $why);
		}
		if (!is_string($said['status'] ?? null) || $said['status'] === '') {
			throw new PaypalHelperException('PayPal answered about subscription ' . $sub_id . ' with no status');
		}
		return $said;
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