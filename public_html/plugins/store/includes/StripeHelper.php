<?php
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
$settings = Globalvars::get_instance();
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));

require_once(PathHelper::getComposerAutoloadPath());

class StripeHelperException extends Exception {}

class StripeHelper {
	private $api_key;
	private $api_secret_key;
	private $stripe;
	private $stripe_test;
	public $test_mode;
	private $stripe_checkout_session;

	/** The events ajax/stripe_webhook acts on; a Stripe endpoint for this site subscribes to them. */
	const WEBHOOK_EVENTS = array(
		'checkout.session.completed',
		'customer.subscription.updated',
		'customer.subscription.deleted',
		'invoice.paid',
		'invoice.payment_succeeded',
		'invoice.payment_failed',
		'charge.refunded',
		'charge.dispute.created',
		'charge.dispute.closed',
	);

	/** Events only one checkout style makes: a site on another style may leave them out. */
	const WEBHOOK_EVENTS_FOR_CHECKOUT_TYPE = array(
		'checkout.session.completed' => 'stripe_checkout',
	);

	/**
	 * The first Stripe API version whose webhook payloads lack fields the
	 * webhook reads (invoice.subscription, invoice.charge,
	 * subscription.current_period_end). An endpoint must be older.
	 */
	const WEBHOOK_API_VERSION_TOO_NEW = '2025-03-31';

	/**
	 * Whether to use Stripe's (and PayPal's) test accounts: the site-wide
	 * TestMode, which the debug setting or a superadmin's session turns on.
	 * @return bool True if test mode should be used
	 */
	public static function isTestMode() {
		return TestMode::active();
	}

	/**
	 * Get the appropriate Stripe setting key name based on test mode
	 * @param string $baseKey The base setting key (e.g., 'stripe_api_key')
	 * @return string The setting key with _test suffix if in test mode
	 */
	public static function getStripeSettingKey($baseKey) {
		return self::isTestMode() ? $baseKey . '_test' : $baseKey;
	}

	public function __construct() {
		
		$settings = Globalvars::get_instance();
		$session = SessionControl::get_instance();

		$this->test_mode = self::isTestMode();
		$this->api_key = $settings->get_setting(self::getStripeSettingKey('stripe_api_key'));
		$this->api_secret_key = $settings->get_setting(self::getStripeSettingKey('stripe_api_pkey'));

		if(!$this->api_key || !$this->api_secret_key){
			return false;
			//throw new SystemDisplayablePermanentError("Stripe api keys are not present.");
			//exit();			
		}
		

		// Retry what Stripe says to retry (a lock on an object another request
		// holds, a conflict, a 5xx, a dropped connection), twice. The library
		// sends each retried POST with one idempotency key, so a retry never
		// charges twice.
		\Stripe\Stripe::setMaxNetworkRetries(2);
		$this->stripe = new \Stripe\StripeClient([
			'api_key' => $this->get_stripe_private_key(),
			'stripe_version' => '2022-11-15'
		]);	
		
	

	}

	public function is_initialized() {
		if($this->api_key && $this->api_secret_key){
			return true;
		}
		else{
			return false;
		}
	}

	/**
	 * The Stripe API client, or a refusal saying why there isn't one.
	 *
	 * The constructor returns early when no API keys are configured, which
	 * leaves this object usable for everything that does not talk to Stripe
	 * (is_initialized(), isTestMode(), key lookups) but with no client. Every
	 * call that needs one goes through here so the failure is an exception
	 * naming the cause, not "call to a member function on null" from whichever
	 * line happened to touch it first.
	 *
	 * That distinction matters to callers: the surrounding code is full of
	 * `catch (Exception $e)` blocks written to mean "Stripe is not set up here,
	 * carry on" — and a null-method fatal is an Error, which those never catch.
	 *
	 * @return \Stripe\StripeClient
	 * @throws StripeHelperException When Stripe is not configured.
	 */
	private function client() {
		if (!$this->stripe) {
			throw new StripeHelperException(
				'Stripe is not configured on this deployment — no API keys are set'
				. ($this->test_mode ? ' for test mode.' : '.'));
		}
		return $this->stripe;
	}

	/**
	 * Make the Stripe ids in use the ones of the account the keys belong to
	 * (StripeAccountIds). Called before an id is made at Stripe and kept, which
	 * must not happen while whose keys they are is unknown.
	 *
	 * @throws Throwable what Stripe said, when it does not answer that
	 */
	public function settle_account(): void {
		StripeAccountIds::settle($this->stripe, (string)$this->api_secret_key, (bool)$this->test_mode);
	}

	/**
	 * The same before a kept id is only read. With no answer from Stripe the
	 * kept id stands: the call it is read for meets Stripe itself.
	 */
	private function settle_account_if_answered(): void {
		try {
			$this->settle_account();
		} catch (\Exception $e) {
			error_log('StripeHelper: whose keys these are could not be settled (' . get_class($e) . '): ' . $e->getMessage());
		}
	}

	/**
	 * The Stripe id in use on a row, from the database: a row loaded before
	 * another request changed the account's ids still holds the old one. An id
	 * set on the row and not saved yet is the caller's own, and kept.
	 */
	private function id_in_use($row, string $column): string {
		$this->settle_account_if_answered();
		if ($row->key && !in_array($column, $row->changed_columns(), true)) {
			$class = get_class($row);
			$row->set_as_stored($column, (new $class($row->key, TRUE))->get($column));
		}
		return (string)$row->get($column);
	}

	/**
	 * Get the validated Stripe client for direct API calls
	 * @return \Stripe\StripeClient Validated Stripe client using secret key
	 * @throws StripeHelperException if not initialized
	 */
	public function get_stripe_client() {
		if (!$this->stripe) {
			throw new StripeHelperException("StripeHelper not initialized - check API keys configuration");
		}
		return $this->stripe;
	}

	/**
	 * PRIVATE: Get validated publishable key for client-side use
	 * @return string Validated publishable key (pk_)
	 * @throws StripeHelperException if key is invalid or wrong type
	 */
	private function get_stripe_public_key() {
		if (empty($this->api_key)) {
			throw new StripeHelperException("Stripe publishable key is not configured");
		}
		
		$prefix = $this->test_mode ? 'test' : 'live';
		
		// Validate it's a publishable key
		if (strpos($this->api_key, "pk_{$prefix}_") !== 0) {
			throw new StripeHelperException(
				"Invalid Stripe publishable key. Expected key starting with pk_{$prefix}_ but got: " . 
				substr($this->api_key, 0, 10) . "..."
			);
		}
		
		// Extra safety: ensure it's not a secret key
		if (strpos($this->api_key, 'sk_') === 0) {
			throw new StripeHelperException(
				"CRITICAL: Secret key detected in publishable key field! Keys are swapped. " .
				"The stripe_api_key field contains an sk_ key but should contain a pk_ key."
			);
		}
		
		return $this->api_key;
	}

	/**
	 * PRIVATE: Get validated secret key for server-side use
	 * @return string Validated secret key (sk_ or restricted rk_)
	 * @throws StripeHelperException if key is invalid or wrong type
	 */
	private function get_stripe_private_key() {
		if (empty($this->api_secret_key)) {
			throw new StripeHelperException("Stripe secret key is not configured");
		}
		
		$prefix = $this->test_mode ? 'test' : 'live';
		
		// An organization key (sk_org_) acts on every account in the Stripe
		// organization and needs each request to name its account; the store
		// uses one account's own key.
		if (strpos($this->api_secret_key, 'sk_org_') === 0) {
			throw new StripeHelperException(
				"The Stripe secret key is an organization key (sk_org_). Use this account's own secret key "
				. "(sk_{$prefix}_) or a restricted key (rk_{$prefix}_) from the account's Developers > API keys page."
			);
		}

		// A secret key, or a restricted one, for this mode
		if (strpos($this->api_secret_key, "sk_{$prefix}_") !== 0 && strpos($this->api_secret_key, "rk_{$prefix}_") !== 0) {
			throw new StripeHelperException(
				"Invalid Stripe secret key. Expected key starting with sk_{$prefix}_ or rk_{$prefix}_ but got: " .
				substr($this->api_secret_key, 0, 7) . "..."
			);
		}
		
		// Extra safety: ensure it's not a publishable key
		if (strpos($this->api_secret_key, 'pk_') === 0) {
			throw new StripeHelperException(
				"CRITICAL: Publishable key detected in secret key field! Keys are swapped. " .
				"The stripe_api_pkey field contains a pk_ key but should contain an sk_ key."
			);
		}
		
		return $this->api_secret_key;
	}

	/**
	 * PRIVATE: the webhook signing secrets this site holds, the live one first.
	 * Stripe signs a test-mode endpoint and a live one with different secrets;
	 * a live site that takes test purchases holds both.
	 * @return string[] whsec_ secrets
	 * @throws StripeHelperException if none is set or one is malformed
	 */
	private function get_webhook_endpoint_secrets() {
		$settings = Globalvars::get_instance();
		$secrets = array();
		foreach (array('stripe_endpoint_secret', 'store_stripe_endpoint_secret_test') as $name) {
			$secret = (string)$settings->get_setting($name);
			if ($secret === '') {
				continue;
			}
			if (strpos($secret, 'whsec_') !== 0) {
				throw new StripeHelperException(
					"Invalid Stripe webhook endpoint secret format in $name. Expected key starting with whsec_ but got: " .
					substr($secret, 0, 6) . "..."
				);
			}
			$secrets[] = $secret;
		}
		if (!$secrets) {
			throw new StripeHelperException("Stripe webhook endpoint secret is not configured");
		}
		return $secrets;
	}

	/**
	 * Ask Stripe, with this helper's key (live or test), for the account's
	 * webhook endpoints and check them against what this site needs.
	 * @return array See assess_webhook_endpoints(); a key that may not read
	 *               endpoints gives one problem saying so.
	 */
	public function webhook_endpoint_report() {
		$url = LibraryFunctions::get_absolute_url('/ajax/stripe_webhook');
		$checkout_type = (string)Globalvars::get_instance()->get_setting('checkout_type');
		try {
			$endpoints = array();
			foreach ($this->get_stripe_client()->webhookEndpoints->all(array('limit' => 100))->autoPagingIterator() as $endpoint) {
				$endpoints[] = array(
					'url'            => (string)$endpoint->url,
					'status'         => (string)$endpoint->status,
					'api_version'    => $endpoint->api_version ? (string)$endpoint->api_version : null,
					'enabled_events' => (array)$endpoint->enabled_events,
				);
			}
		} catch (\Stripe\Exception\PermissionException $e) {
			return array('ok' => false, 'url' => $url, 'problems' => array(
				'This key may not read webhook endpoints (a restricted key needs Webhook Endpoints: Read), so they could not be checked.'
			), 'notes' => array(), 'codes' => array('cannot_read_endpoints'), 'missing_events' => array());
		}
		return self::assess_webhook_endpoints($endpoints, $url, $checkout_type);
	}

	/**
	 * Judge an account's webhook endpoints for one site.
	 * @param array  $endpoints     Each: url, status, api_version (null = account default), enabled_events
	 * @param string $url           This site's webhook URL
	 * @param string $checkout_type The checkout_type setting
	 * @return array ok (bool), url, problems (string[]), notes (string[]),
	 *               codes (one word per problem: no_endpoint, endpoint_disabled,
	 *               missing_events, api_version_too_new), missing_events (string[])
	 */
	public static function assess_webhook_endpoints(array $endpoints, $url, $checkout_type) {
		$want = self::normalize_webhook_url($url);
		$problems = array();
		$notes = array();
		$codes = array();
		$missing = array();

		$mine = null;
		$others = array();
		foreach ($endpoints as $endpoint) {
			if (self::normalize_webhook_url($endpoint['url']) === $want) {
				// An enabled one wins over a disabled duplicate.
				if ($mine === null || ($mine['status'] !== 'enabled' && $endpoint['status'] === 'enabled')) {
					$mine = $endpoint;
				}
			} else {
				$others[] = $endpoint['url'];
			}
		}

		if ($mine === null) {
			$problems[] = 'No endpoint for ' . $url . ' on this account.';
			$codes[] = 'no_endpoint';
			$notes[] = $others
				? 'The account has endpoints for: ' . implode(', ', $others) . '.'
				: 'The account has no webhook endpoints.';
			return array('ok' => false, 'url' => $url, 'problems' => $problems, 'notes' => $notes,
				'codes' => $codes, 'missing_events' => $missing);
		}

		if ($mine['status'] !== 'enabled') {
			$problems[] = 'The endpoint is ' . $mine['status'] . ' in Stripe, so no events are sent to it.';
			$codes[] = 'endpoint_disabled';
		}

		$events = $mine['enabled_events'];
		if (!in_array('*', $events, true)) {
			foreach (self::WEBHOOK_EVENTS as $event) {
				$only_for = self::WEBHOOK_EVENTS_FOR_CHECKOUT_TYPE[$event] ?? null;
				if ($only_for !== null && $only_for !== $checkout_type) {
					continue;
				}
				if (!in_array($event, $events, true)) {
					$missing[] = $event;
				}
			}
			if ($missing) {
				$problems[] = 'The endpoint is missing ' . (count($missing) === 1 ? 'this event' : 'these events') . ': ' . implode(', ', $missing) . '.';
				$codes[] = 'missing_events';
			}
		}

		if ($mine['api_version'] === null) {
			$notes[] = 'The endpoint uses the account\'s default API version; it must be older than ' . self::WEBHOOK_API_VERSION_TOO_NEW . '.';
		} elseif (strcmp(substr($mine['api_version'], 0, 10), self::WEBHOOK_API_VERSION_TOO_NEW) >= 0) {
			$problems[] = 'The endpoint uses API version ' . $mine['api_version'] . ', whose events lack fields the site reads. Make an endpoint on a version older than ' . self::WEBHOOK_API_VERSION_TOO_NEW . ' (2020-08-27 works).';
			$codes[] = 'api_version_too_new';
		} else {
			$notes[] = 'API version ' . $mine['api_version'] . '.';
		}

		$notes[] = 'Stripe never shows a signing secret again, so only a delivered event proves the saved secret is this endpoint\'s.';
		return array('ok' => !$problems, 'url' => $url, 'problems' => $problems, 'notes' => $notes,
			'codes' => $codes, 'missing_events' => $missing);
	}

	/** A webhook URL as compared: lower-case host, no trailing slash. */
	private static function normalize_webhook_url($url) {
		$url = rtrim(trim((string)$url), '/');
		$parts = parse_url($url);
		if (empty($parts['host'])) {
			return strtolower($url);
		}
		return strtolower(($parts['scheme'] ?? 'https') . '://' . $parts['host'])
			. (isset($parts['port']) ? ':' . $parts['port'] : '')
			. ($parts['path'] ?? '');
	}

	/**
	 * Validate a Stripe Checkout session ID and retrieve the paid session.
	 * Whether the session has already been completed into an order is the
	 * caller's question (a replayed return shows that order's receipt).
	 * @param string $session_id The session ID from $_GET or other source
	 * @return \Stripe\Checkout\Session The session, as Stripe reports it, paid
	 * @throws StripeHelperException if validation fails or it is not paid
	 */
	public function validate_session_id($session_id) {
		// Basic validation
		if (empty($session_id)) {
			throw new StripeHelperException("Session ID is required");
		}
		
		$session_id = trim($session_id);
		
		if (strlen($session_id) < 10 || strlen($session_id) > 200) {
			error_log("Invalid Stripe session ID length: " . strlen($session_id));
			throw new StripeHelperException("Invalid session ID length");
		}
		
		// Format validation: Stripe session IDs start with cs_test_ or cs_live_
		if (!preg_match('/^cs_(test|live)_[a-zA-Z0-9]+$/', $session_id)) {
			error_log("Invalid Stripe session ID format: " . substr($session_id, 0, 20) . "...");
			throw new StripeHelperException("Invalid session ID format");
		}
		
		// Environment validation: ensure test/live matches current mode
		$is_test_session = strpos($session_id, 'cs_test_') === 0;
		
		if ($this->test_mode && !$is_test_session) {
			error_log("Live session ID in test mode: " . substr($session_id, 0, 20) . "...");
			throw new StripeHelperException("Live session ID received in test mode");
		}
		
		if (!$this->test_mode && $is_test_session) {
			error_log("Test session ID in live mode: " . substr($session_id, 0, 20) . "...");
			throw new StripeHelperException("Test session ID received in live mode");
		}
		
		try {
			$session = $this->client()->checkout->sessions->retrieve($session_id);
			
			// Verify payment status. A subscription that starts with a free
			// trial completes with nothing to pay ('no_payment_required').
			$completed = ($session->payment_status === 'paid')
				|| ($session->payment_status === 'no_payment_required' && ($session->status ?? '') === 'complete');
			if (!$completed) {
				error_log("Unpaid session attempted: " . substr($session_id, 0, 15) . "... status: " . $session->payment_status);
				throw new StripeHelperException("Session payment not completed");
			}
			
		} catch (\Stripe\Exception\InvalidRequestException $e) {
			error_log("Stripe session retrieval failed: " . substr($session_id, 0, 15) . "... " . $e->getMessage());
			throw new StripeHelperException("Invalid session ID: " . $e->getMessage());
		} catch (\Stripe\Exception\ApiErrorException $e) {
			error_log("Stripe API error during session validation: " . $e->getMessage());
			throw new StripeHelperException("Unable to validate session with Stripe");
		}
		
		// Log successful validation
		error_log("Stripe session validated: " . substr($session_id, 0, 15) . "... (test_mode: " . ($this->test_mode ? 'yes' : 'no') . ", status: paid)");
		
		return $session;
	}

	/**
	 * Handle Stripe exceptions for payment operations with user-friendly error messages
	 * @param callable $stripePaymentCall The Stripe payment API call to execute
	 * @param string $operation Description of the payment operation for logging
	 * @return mixed The result of the Stripe payment API call
	 * @throws SystemDisplayableError with user-friendly message
	 * @throws StripeHelperException for configuration issues
	 */
	public function executePaymentWithErrorHandling($stripePaymentCall, $operation = 'Stripe payment') {
		try {
			return $stripePaymentCall();
			
		} catch (\Stripe\Exception\CardException $e) {
			// Card was declined - most common payment error
			$decline_code = $e->getError()->decline_code ?? 'unknown';
			error_log("Stripe CardException in {$operation}: " . $e->getMessage() . " (decline_code: {$decline_code})");
			
			// Provide specific messages based on decline code
			switch ($decline_code) {
				case 'insufficient_funds':
					throw new SystemDisplayableError("Your card has insufficient funds. Please try a different payment method.");
				case 'expired_card':
					throw new SystemDisplayableError("Your card has expired. Please update your payment information.");
				case 'incorrect_cvc':
					throw new SystemDisplayableError("Your card's security code (CVC) is incorrect. Please check and try again.");
				case 'card_not_supported':
					throw new SystemDisplayableError("This card type is not supported. Please try a different card.");
				case 'processing_error':
					throw new SystemDisplayableError("There was an error processing your payment. Please try again.");
				default:
					throw new SystemDisplayableError("Your card was declined. Please try a different payment method or contact your bank.");
			}
			
		} catch (\Stripe\Exception\RateLimitException $e) {
			// Too many requests - retry after delay
			error_log("Stripe RateLimitException in {$operation}: " . $e->getMessage());
			throw new SystemDisplayableError("Too many payment requests. Please wait a moment and try again.");
			
		} catch (\Stripe\Exception\InvalidRequestException $e) {
			// Invalid parameters - usually a configuration issue
			$param = $e->getError()->param ?? 'unknown';
			error_log("Stripe InvalidRequestException in {$operation}: " . $e->getMessage() . " (param: {$param})");
			
			if (strpos($e->getMessage(), 'api_key') !== false) {
				throw new StripeHelperException("Invalid Stripe API key configuration");
			}
			
			throw new SystemDisplayableError("Payment configuration error. Please contact support if this persists.");
			
		} catch (\Stripe\Exception\AuthenticationException $e) {
			// Authentication failed - API key issues
			error_log("Stripe AuthenticationException in {$operation}: " . $e->getMessage());
			throw new StripeHelperException("Stripe authentication failed - check API key configuration");
			
		} catch (\Stripe\Exception\ApiConnectionException $e) {
			// Network connection failed
			error_log("Stripe ApiConnectionException in {$operation}: " . $e->getMessage());
			throw new SystemDisplayableError("Unable to connect to payment processor. Please check your internet connection and try again.");
			
		} catch (\Stripe\Exception\ApiErrorException $e) {
			// Generic Stripe API error
			$error_type = $e->getError()->type ?? 'api_error';
			error_log("Stripe ApiErrorException in {$operation}: " . $e->getMessage() . " (type: {$error_type})");
			switch ($error_type) {
				case 'idempotency_error':
					throw new SystemDisplayableError("Duplicate payment detected. Please refresh the page and try again.");
				case 'rate_limit_error':
					throw new SystemDisplayableError("Too many requests. Please wait a moment and try again.");
				default:
					throw new SystemDisplayableError("Payment processing error. Please try again or contact support.");
			}
			
		} catch (\Exception $e) {
			// Non-Stripe exception
			error_log("Non-Stripe exception in {$operation}: " . $e->getMessage());
			throw new SystemDisplayableError("An unexpected error occurred. Please try again.");
		}
	}


	
	/** The session key a card checkout waiting on the buyer's bank is kept under (cart_charge_logic). */
	const CARD_PENDING_KEY = 'card_payment_pending';
	/** How long a card checkout waits for the bank's confirmation to come back. */
	const CARD_PENDING_MAX_AGE = 3600;

	/**
	 * The card form (stripe_regular). Stripe.js turns the card into a
	 * PaymentMethod in the browser and the form posts only its id to
	 * /cart_charge; no card data reaches this server.
	 *
	 * When a checkout is waiting on the buyer's bank (3-D Secure,
	 * CARD_PENDING_KEY), the page runs that confirmation as it loads and posts
	 * back to /cart_charge to carry on, whatever the bank answered: the server
	 * reads the outcome from Stripe, not from the page.
	 */
	public function output_stripe_regular_form($formwriter, $button_class='', $label='Pay with Stripe'){
		$pending = $_SESSION[self::CARD_PENDING_KEY] ?? null;
		$client_secret = (is_array($pending) && !empty($pending['client_secret'])
			&& (int)($pending['time'] ?? 0) > time() - self::CARD_PENDING_MAX_AGE) ? (string)$pending['client_secret'] : '';

		// Stripe.js loads from js.stripe.com, the card form's own code from
		// assets/js/stripe-card.js; the public key and any pending bank
		// confirmation ride on the form as data (no inline script).
		$output = '
				<div id="nojavascript" style="border: 3px solid red; padding: 10px; margin: 10px;">Our payment form requires javascript to be turned on.  Please set your browser to allow javascript, turn off ad blockers, or try another browser.</div>
				<script src="https://js.stripe.com/v3/"></script>
				<form action="' . htmlspecialchars(StoreAddress::get('cart', 'charge'), ENT_QUOTES, 'UTF-8') . '" method="post" id="payment-form"'
				. ' data-stripe-key="' . htmlspecialchars((string)$this->get_stripe_public_key(), ENT_QUOTES) . '"'
				. ' data-pending-secret="' . htmlspecialchars($client_secret, ENT_QUOTES) . '">
				  <div>
					<div id="card-element">
					  <!-- A Stripe Element will be inserted here. -->
					</div>

					<!-- Used to display form errors. -->
					<div id="card-errors" role="alert"></div>
				  </div>
				<br />'. '<button type="submit" id="payment-submit" class="btn btn-primary '.$button_class.'" disabled>'.htmlspecialchars($label, ENT_QUOTES, 'UTF-8').'</button></form>
				<form action="' . htmlspecialchars(StoreAddress::get('cart', 'charge'), ENT_QUOTES, 'UTF-8') . '" method="post" id="card-confirm-form">
				  <input type="hidden" name="card_payment_confirm" value="1">
				</form>'
				. PageScript::src('plugins/store/assets/js/stripe-card.js');

		return $output;
	}

	/**
	 * The hosted Stripe Checkout button: a POST to /cart_charge, which makes
	 * the session for the cart as it is then, records it, and sends the buyer
	 * to Stripe's page (cart_charge_logic). Nothing is made at Stripe until it
	 * is pressed. $cart_hash is the cart the page showed: a cart changed since
	 * is shown again rather than paid for. $label is the button's words
	 * (the checkout names the amount).
	 */
	public function output_stripe_checkout_form($cart_hash, $label = 'Pay with Stripe'){
		$formwriter = new FormWriterV2HTML5('form_hosted_checkout', ['action' => StoreAddress::get('cart', 'charge'), 'method' => 'post']);
		ob_start();
		$formwriter->begin_form();
		$formwriter->hiddeninput('start_hosted_checkout', '', ['value' => 1]);
		$formwriter->hiddeninput('cart_cs', '', ['value' => $cart_hash]);
		$formwriter->submitbutton('pay_hosted', $label);
		$formwriter->end_form();
		return ob_get_clean();
	}

	public function build_checkout_item_array($cart, $existing_billing_user){

		$settings = Globalvars::get_instance();
		$currency_code = $settings->get_setting('site_currency');
		$currency_symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));

		$contains_subscription = 0;
		$max_trial_period_days = 0;  // Track the maximum trial period across all items
		$stripe_item_list = array();
		
		foreach($cart->get_detailed_items() as $cart_item) {
			$final_price = $cart_item['price'] - $cart_item['discount'];

			if($cart_item['recurring']){
				

				$product_data = array(
					'name' => $cart_item['name'],
					'description' => $cart_item['name'].' ',
				);

				if($cart_item['recurring'] == 'year'){
					$recurring = array(
						'interval' => 'year',
						'interval_count' => 1,
					);
				}
				else if($cart_item['recurring'] == 'month'){
					$recurring = array(
						'interval' => 'month',
						'interval_count' => 1,
					);
				}		
				else if($cart_item['recurring'] == 'week'){
					$recurring = array(
						'interval' => 'week',
						'interval_count' =>  1,
					);
				}	
				else if($cart_item['recurring'] == 'day'){
					$recurring = array(
						'interval' => 'day',
						'interval_count' =>  1,
					);
				}	
				else {
					throw new SystemDisplayablePermanentError("This product (".$cart_item['name'].") is not a subscription.");
				}	
				
				// Note: trial_period_days cannot be set in price_data[recurring] for Checkout sessions
				// It must be set in subscription_data instead

				$price_data = array(
					'currency' => $currency_code,
					'product_data' => $product_data,
					'unit_amount' => $final_price * 100,
					'recurring' => $recurring,
				);

				// Store trial period for later use in subscription_data
				if($cart_item['recurring'] && $cart_item['trial_period_days']){
					$max_trial_period_days = max($max_trial_period_days, $cart_item['trial_period_days']);
				}
				
				$stripe_current_item = array(
					'price_data' => $price_data,
					'quantity' => $cart_item['quantity'],
				);

				// The session charges the inline price_data above (discount
				// included). Make sure the version has its own canonical price,
				// which a later tier change bills at.
				$this->get_or_create_price($cart_item['product_version']);

				if($cart_item['price'] > 0){
					array_push($stripe_item_list, $stripe_current_item);		
				}	

				$contains_subscription = 1;


			}
			else{
				//ASSEMBLE THE STRIPE PRODUCT ARRAY

				
				$product_data = array(
					'name' => $cart_item['name'],
					'description' => $cart_item['name'].' ',
				);
				
				$price_data = array(
					'currency' => $currency_code,
					'product_data' => $product_data,
					'unit_amount' => $final_price * 100,
				);
				
				$stripe_current_item = array(
					'price_data' => $price_data,
					'quantity' => $cart_item['quantity'],
				);

				if($final_price > 0){
					array_push($stripe_item_list, $stripe_current_item);		
				}	
				
			}
		}
			
		$create_list = array(
			'billing_address_collection' => 'auto',
			'payment_method_types' => ['card'],
			'success_url' => StoreAddress::get('cart', 'charge', array(), true) . '?session_id={CHECKOUT_SESSION_ID}',
			'cancel_url' => LibraryFunctions::get_absolute_url(StoreAddress::get('cart', 'checkout')),
			
		);
		
		if($contains_subscription){
			$create_list['mode'] = 'subscription';

			// Add trial period if any subscription items have it
			if($max_trial_period_days > 0){
				$create_list['subscription_data'] = array(
					'trial_period_days' => $max_trial_period_days
				);
			}
		}
		else{
			$create_list['mode'] = 'payment';
		}
		
		if($stripe_item_list){
			$create_list['line_items'] = $stripe_item_list;
		}
		
		// Note: $stripe_subscription_item is not currently defined anywhere
		// The subscription_data is now set above when contains_subscription is true			

		

		if($existing_billing_user){
			$create_list['client_reference_id'] = $existing_billing_user->key;
		
			$existing_customer_id = $this->read_customer_id($existing_billing_user);
			if($existing_customer_id){
				$create_list['customer'] = $existing_customer_id;
			}
			else if($existing_billing_user->get('usr_email')){
				$create_list['customer_email'] = $existing_billing_user->get('usr_email');		
			}				
		}
		else{
			$create_list['customer_email'] = $cart->billing_user['billing_email'];
		}		
		
		return $create_list;
	}

	/**
	 * This account's Stripe customer: the one on record for it, else one Stripe
	 * holds under its email address (recorded from then on). The address finds
	 * one only when it is confirmed as the account's own: a guest checkout makes
	 * an account from whatever address is typed. A customer another account holds
	 * is never taken by its address: that account had the address before, and its
	 * cards and payments are its own.
	 */
	public function get_customer($user, $return_type='object') {
		$this->settle_account();
		$recorded = $this->read_customer_id($user);
		if ($recorded && $return_type === 'id') {
			return $recorded;
		}
		if ($recorded && $return_type === 'object') {
			$customer = $this->client()->customers->retrieve($recorded);
			return empty($customer['deleted']) ? $customer : null;
		}
		// Stripe's SDK drops a null parameter, so a search with no email would be an
		// unfiltered list and its first customer someone else's: an account with
		// no email is never looked up, only created (get_or_create_stripe_customer).
		$stripe_customer = $user->get('usr_email') && $user->get('usr_email_is_verified')
			? $this->client()->customers->all(["email" => $user->get('usr_email')])
			: array('data' => array());

		$found = null;
		foreach ($stripe_customer['data'] as $candidate) {
			if (!$this->held_by_another($user, $candidate['id'])) {
				$found = $candidate;
				break;
			}
		}

		// No matching customer in Stripe — caller (e.g. get_or_create_stripe_customer)
		// is responsible for creating one. Return-type-appropriate "not found" sentinel.
		if(!$found){
			if($return_type == 'id'){
				return false;
			}
			else if($return_type == 'object'){
				return null;
			}
			else{
				throw new SystemDisplayablePermanentError("Invalid return type.");
			}
		}

		$customer_id = $found['id'];
		$this->write_customer_id($user, $customer_id);

		if($return_type == 'object'){
			return $found;
		}
		else if($return_type == 'id'){
			return $customer_id;
		}
		else{
			throw new SystemDisplayablePermanentError("Invalid return type.");
		}
	}
	
	/** Whether an account other than $user has this Stripe customer on record in the current mode. */
	private function held_by_another($user, $customer_id): bool {
		foreach (new MultiStripeCustomer(array(($this->test_mode ? 'stc_customer_id_test' : 'stc_customer_id') => (string)$customer_id)) as $row) {
			if ((int)$row->get('stc_usr_user_id') !== (int)$user->key) {
				return true;
			}
		}
		return false;
	}

	/** Tests only: stands in for the helper the account.updated handler makes. */
	public static $account_updated_stand_in = null;

	/**
	 * Signal account.updated: an account that changed its email address takes
	 * its Stripe customer along, so the receipts Stripe may send, its invoices
	 * and the billing portal do not go on naming an address that may be someone
	 * else's by now. A failure is logged and nothing else; the change stands.
	 */
	public static function on_account_updated($signal, array $payload): void {
		if (!in_array('email', explode(',', (string)($payload['changed'] ?? '')), true)) {
			return;
		}
		$user = new User((int)($payload['user_id'] ?? 0), TRUE);
		if (!$user->key || !StripeCustomer::GetForUser($user->key)->get(self::isTestMode() ? 'stc_customer_id_test' : 'stc_customer_id')) {
			return;
		}
		try {
			$stripe = self::$account_updated_stand_in ? (self::$account_updated_stand_in)() : new self();
			self::briefly(function () use ($stripe, $user) { $stripe->update_customer_email($user); });
		} catch (\Throwable $e) {
			// Stripe's own words can carry the address.
			error_log('StripeHelper: the changed email address of account ' . (int)$user->key
				. ' did not reach its Stripe customer (' . get_class($e) . ')');
		}
	}

	/**
	 * Run $call with one short try at Stripe, for a call nobody is waiting on
	 * the answer of. The limits are the SDK's own, shared by every call in the
	 * request, so they are put back after.
	 */
	private static function briefly(callable $call): void {
		$http = \Stripe\HttpClient\CurlClient::instance();
		$was = array($http->getTimeout(), $http->getConnectTimeout(), \Stripe\Stripe::getMaxNetworkRetries());
		$http->setTimeout(10);
		$http->setConnectTimeout(5);
		\Stripe\Stripe::setMaxNetworkRetries(0);
		try {
			$call();
		} finally {
			$http->setTimeout($was[0]);
			$http->setConnectTimeout($was[1]);
			\Stripe\Stripe::setMaxNetworkRetries($was[2]);
		}
	}

	/** Give the account's Stripe customer its current email address, or none. One other accounts also have on record is left alone. */
	public function update_customer_email($user): void {
		$customer_id = $this->read_customer_id($user);
		if (!$customer_id || $this->held_by_another($user, $customer_id)) {
			return;
		}
		// An empty text clears the address; the SDK would drop a null.
		$this->client()->customers->update($customer_id, array('email' => (string)$user->get('usr_email')));
	}

	/**
	 * Record the customer a hosted checkout was paid on, so the account and what
	 * it bought are on one customer. A customer already on record stays, and one
	 * another account holds is not taken.
	 *
	 * @param mixed $customer Stripe's id, the customer itself, or null (a one-time payment makes none)
	 */
	public function record_checkout_customer($user, $customer): void {
		$customer_id = is_object($customer) ? (string)$customer->id : (string)$customer;
		if ($customer_id === '' || $this->read_customer_id($user) || $this->held_by_another($user, $customer_id)) {
			return;
		}
		$this->settle_account();
		$this->write_customer_id($user, $customer_id);
	}

	public function get_customers($params){
		$stripe_customers = $this->client()->customers->all($params);
		return $stripe_customers;
	}

	/**
	 * Read the Stripe customer id for a user in the current mode. Identity now
	 * lives in the store-owned stc_stripe_customers table, not the users table.
	 */
	public function read_customer_id($user) {
		$this->settle_account_if_answered();
		require_once(PathHelper::getIncludePath('plugins/store/data/stripe_customers_class.php'));
		$sc = StripeCustomer::GetForUser($user->key);
		return $this->test_mode ? $sc->get('stc_customer_id_test') : $sc->get('stc_customer_id');
	}

	/** Persist the Stripe customer id for a user in the current mode: what Stripe just answered, on a page view too. */
	public function write_customer_id($user, $customer_id) {
		require_once(PathHelper::getIncludePath('plugins/store/data/stripe_customers_class.php'));
		$sc = StripeCustomer::GetForUser($user->key);
		$sc->set($this->test_mode ? 'stc_customer_id_test' : 'stc_customer_id', $customer_id);
		SystemBase::server_initiated_write(function () use ($sc) { $sc->save(); });
	}

	public function get_stripe_customer_id($user) {
		return $this->read_customer_id($user);
	}

	public function create_customer_at_stripe($user, $return_type='object') {
		$this->settle_account();
		$name = trim($user->get('usr_first_name') . ' ' . $user->get('usr_last_name'));
		$params = array(
			'name' => $name,
			'description' => $name . ' (' . $user->login_label() . ')',
		);
		if ($user->get('usr_email')) {
			$params['email'] = $user->get('usr_email');
		}
		$stripe_customer = $this->client()->customers->create($params);
			
		$this->write_customer_id($user, $stripe_customer['id']);

		if($return_type == 'object'){
			return $stripe_customer;
		}
		else if($return_type == 'id'){
			if($stripe_customer['id']){
				return $stripe_customer['id'];
			}
			else{
				return false;
			}
		}
		else{
			throw new SystemDisplayablePermanentError("Invalid return type.");
			exit();			
		}
	}
	
	public function get_or_create_stripe_customer($user){
		if($stripe_customer_id = $this->get_stripe_customer_id($user)){
			return $stripe_customer_id;
		}
		else if($stripe_customer_id = $this->get_customer($user, 'id')){
			return $stripe_customer_id;
		}
		else{
			$stripe_customer_id = $this->create_customer_at_stripe($user, 'id');
			return $stripe_customer_id;
		}
	}
	
	public function get_charge($stripe_charge_id){
		$charge = $this->client()->charges->retrieve($stripe_charge_id);
		return $charge;
	}
	
	/**
	 * All that has gone back on $charge, in the currency's smallest unit:
	 * refunded, and lost to chargebacks. Stripe counts the two apart: a charge's
	 * amount_refunded says nothing of a dispute, only its disputed flag that
	 * there was one. Asks Stripe for the disputes of a charge that had any.
	 */
	public function amount_gone_back($charge): int {
		$back = (int)$charge->amount_refunded;
		if (!empty($charge->disputed)) {
			foreach ($this->get_disputes((string)$charge->id) as $dispute) {
				if ((string)$dispute->status === 'lost') { $back += (int)$dispute->amount; }
			}
		}
		return min((int)$charge->amount, $back);
	}

	/** The disputes there have been on a charge. */
	protected function get_disputes(string $charge_id): iterable {
		return $this->client()->disputes->all(array('charge' => $charge_id, 'limit' => 100))->data;
	}

	public function get_charges($params){
		$charges = $this->client()->charges->all($params);
		return $charges;
	}

	public function get_payment_intent($stripe_payment_intent_id){
		$intent = $this->client()->paymentIntents->retrieve($stripe_payment_intent_id);
		return $intent;
	}	
	
	public function get_charge_from_payment_intent($stripe_payment_intent_id){
		$intent = $this->get_payment_intent($stripe_payment_intent_id);
		if(isset($intent->charges->data[0]->id)){
			$charge = $this->get_charge($intent->charges->data[0]->id);
		}
		else if(isset($intent->latest_charge)){
			$charge = $this->get_charge($intent->latest_charge);
		}
		else{
			return false;
		}
		return $charge;
	}
	
	public function get_charge_from_order($order){
		if($order->get('ord_test_mode')){
			if(!$this->test_mode){
				//DON'T UPDATE TEST MODE ORDERS IF NOT IN TEST MODE
				return false;		
			}
		}
		else{
			if($this->test_mode){
				//DON'T UPDATE LIVE MODE ORDERS IF IN TEST MODE
				return false;			
			}			
		}
		
		if ($order->get('ord_stripe_charge_id')){
			$charge_id = $order->get('ord_stripe_charge_id');
			
			try{
				
				return $this->get_charge($charge_id);

			}
			catch(\Stripe\Exception\ExceptionInterface $e) {
				  return false;
			}	
		}	
		else if ($order->get('ord_stripe_payment_intent_id')) {
			try{

				$charge = $this->get_charge_from_payment_intent($order->get('ord_stripe_payment_intent_id'));
				return $charge;
			}
			catch(\Stripe\Exception\ExceptionInterface $e) {
				  return false;
			}
		}
		// Neither id: a PayPal, free or hand-made order has no Stripe charge.
		return false;
	}
	
	/**
	 * Read the order's charge and keep what went back on it (amount_gone_back())
	 * on the order. Called on a page view, so it records and takes nothing back: that
	 * is the webhook's (Order::money_went_back()), or a person's, on the order
	 * page, where a line this leaves unsettled says so (OrderItem::refund_unsettled()).
	 */
	public function update_order_refund_amount_from_stripe($order){
		if($order->get('ord_test_mode')){
			if(!$this->test_mode){
				//DON'T UPDATE TEST MODE ORDERS IF NOT IN TEST MODE
				return false;		
			}
		}
		else{
			if($this->test_mode){
				//DON'T UPDATE LIVE MODE ORDERS IF IN TEST MODE
				return false;			
			}			
		}
		// A refresh on the order page's view: Stripe out of reach (no keys,
		// a refused call) leaves the stored total as it is.
		try {
			$charge = $this->get_charge_from_order($order);
			$back = $charge ? $this->amount_gone_back($charge) : 0;
		} catch (StripeHelperException | \Stripe\Exception\ExceptionInterface $e) {
			return false;
		}
		if (!$charge) {
			return false;
		}

		if ($back > 0) {
			$order->refresh_refund_amount($back / 100);

			// The total Stripe just reported, folded in on the order page's view.
			SystemBase::server_initiated_write(function () use ($order) { $order->save(); });
	
		}	
		return $charge;		
	}

	/**
	 * The Stripe charge a refund of this order line comes out of.
	 *
	 * A subscription line is paid by its own invoices, so its refund comes out
	 * of the subscription's latest paid invoice. Any other line was paid by the
	 * order's own charge (ord_stripe_charge_id, or the charge of
	 * ord_stripe_payment_intent_id).
	 *
	 * @return array ['charge' => \Stripe\Charge, 'gone_back' => what went back
	 *         on it so far, in cents (amount_gone_back()), 'is_order_charge' =>
	 *         bool, 'what' => what is being refunded, for the page] or
	 *         ['charge' => null, 'reason' => why there is nothing to refund here],
	 *         with 'test_payment_gone' => true when the order is a test-mode one
	 *         and Stripe's test account no longer holds its payment
	 *         (close_gone_test_payment())
	 * @throws StripeHelperException when Stripe cannot be asked.
	 */
	public function refundable_charge_for_item($order_item) {
		$order = $order_item->get_order();
		if ((bool)$order->get('ord_test_mode') !== (bool)$this->test_mode) {
			return array('charge' => null, 'reason' => 'This order was paid in Stripe '
				. ($order->get('ord_test_mode') ? 'test' : 'live') . ' mode; refund it with the site in that mode.');
		}
		if ($order_item->get_payment_source() === 'paypal' || $order->get('ord_paypal_order_id')) {
			return array('charge' => null, 'reason' => 'This was paid through PayPal: refund it in PayPal.');
		}

		try {
			if ($order_item->get('odi_stripe_subscription_id')) {
				$subscription = $this->client()->subscriptions->retrieve(
					$order_item->get('odi_stripe_subscription_id'), ['expand' => ['latest_invoice']]);
				$invoice = $subscription->latest_invoice ?? null;
				$charge_id = is_object($invoice) ? ($invoice->charge ?? null) : null;
				if (!$charge_id) {
					return array('charge' => null, 'reason' => 'The subscription\'s latest invoice has no payment to refund (a trial, or not paid yet).');
				}
				$charge = $this->get_charge($charge_id);
				return array(
					'charge' => $charge,
					'gone_back' => $this->amount_gone_back($charge),
					'is_order_charge' => false,
					'what' => 'the subscription\'s latest payment (invoice ' . ($invoice->number ?: $invoice->id)
						. ', ' . gmdate('Y-m-d', (int)$invoice->created) . ')',
				);
			}

			$charge = null;
			if ($order->get('ord_stripe_charge_id')) {
				$charge = $this->get_charge($order->get('ord_stripe_charge_id'));
			}
			else if ($order->get('ord_stripe_payment_intent_id')) {
				$charge = $this->get_charge_from_payment_intent($order->get('ord_stripe_payment_intent_id'));
			}
			$back = $charge ? $this->amount_gone_back($charge) : 0;
		}
		catch (\Stripe\Exception\ExceptionInterface $e) {
			// Test money only: a test account's data can be cleared, or the test
			// keys moved to another account, and its old payments are gone. A
			// live payment Stripe cannot find is never closed here.
			if ($this->test_mode && $e instanceof \Stripe\Exception\InvalidRequestException
					&& $e->getStripeCode() === 'resource_missing') {
				return array('charge' => null, 'test_payment_gone' => true,
					'reason' => 'Stripe\'s test account no longer holds this test payment: its test data was cleared, or the '
						. 'test keys now open another account. No real money was taken, so it cannot be refunded at Stripe; '
						. 'record it as ' . ($order_item->get('odi_is_subscription') ? 'ended' : 'refunded') . ' here to close the line.');
			}
			throw new StripeHelperException($e->getMessage(), 0, $e);
		}
		if (!$charge) {
			return array('charge' => null, 'reason' => 'This order has no Stripe card payment to refund.');
		}
		return array('charge' => $charge, 'gone_back' => $back, 'is_order_charge' => true, 'what' => 'the order\'s card payment');
	}

	/**
	 * Close a line of a test-mode order whose payment Stripe's test account no
	 * longer holds (refundable_charge_for_item() says test_payment_gone), so
	 * what waits on the line (a hosted site's provision, its dismissal) is free.
	 * Nothing is asked of Stripe and nobody is emailed: no money moved. A
	 * one-time line is recorded refunded in full (OrderItem::record_refund(),
	 * which takes back what it bought); a subscription line is recorded ended
	 * (OrderItem::end_here_now(), which tells whatever listens for a cancel).
	 * Stripe is asked again under the order's refund lock, so a payment the
	 * page saw gone is checked as it stands now.
	 *
	 * @return array ['refunded' => float, 'ended_subscription' => bool, 'ended' => string[]]
	 * @throws SystemDisplayableError when Stripe still holds the payment, or it is not a test one
	 * @throws StripeHelperException when Stripe cannot be asked
	 */
	public function close_gone_test_payment(OrderItem $order_item, string $note = ''): array {
		$by = (int)SessionControl::get_instance()->get_user_id() ?: null;
		return Order::with_payment_lock('refund:' . (int)$order_item->get('odi_ord_order_id'), function () use ($order_item, $note, $by) {
			$order_item->load();
			$found = $this->refundable_charge_for_item($order_item);
			if (empty($found['test_payment_gone'])) {
				throw new SystemDisplayableError('This line is not a test payment Stripe has lost: '
					. ($found['charge'] ? 'Stripe holds it, so refund it.' : $found['reason']));
			}
			if ($order_item->get('odi_is_subscription')) {
				if (!$order_item->subscription_has_ended()) {
					$order_item->end_here_now();
				}
				return array('refunded' => 0.0, 'ended_subscription' => true, 'ended' => array());
			}
			$amount = round((float)$order_item->get('odi_price') - (float)$order_item->get('odi_refund_amount'), 2);
			$ended = $amount > 0 ? $order_item->record_refund($amount, $note, null, $by) : array();
			return array('refunded' => max(0.0, $amount), 'ended_subscription' => false, 'ended' => $ended);
		});
	}

	/**
	 * The Stripe fingerprint of the card that paid for an order, or null when
	 * none can be found (PayPal, a free order, Stripe unreachable). The same
	 * card reads the same fingerprint on every account, which is what makes a
	 * per-card limit possible. Tried in order: the payment intent, the charge,
	 * the line's subscription, then the Checkout session's intent or
	 * subscription. Never throws.
	 */
	public function card_fingerprint_for_order($order, $order_item = null): ?string {
		try {
			$pm = null;
			$pi_id = trim((string)$order->get('ord_stripe_payment_intent_id'));
			if ($pi_id !== '') {
				$pm = $this->client()->paymentIntents->retrieve($pi_id)->payment_method ?? null;
			}
			$charge_id = trim((string)$order->get('ord_stripe_charge_id'));
			if (!$pm && $charge_id !== '') {
				$charge = $this->client()->charges->retrieve($charge_id);
				$fp = $charge->payment_method_details->card->fingerprint ?? null;
				if (is_string($fp) && $fp !== '') { return $fp; }
				$pm = $charge->payment_method ?? null;
			}
			$sub_id = $order_item ? trim((string)$order_item->get('odi_stripe_subscription_id')) : '';
			if (!$pm && $sub_id !== '') {
				$pm = $this->subscription_payment_method($sub_id);
			}
			$session_id = trim((string)$order->get('ord_stripe_session_id'));
			if (!$pm && $session_id !== '') {
				$session = $this->client()->checkout->sessions->retrieve($session_id);
				if (!empty($session->payment_intent)) {
					$pm = $this->client()->paymentIntents->retrieve((string)$session->payment_intent)->payment_method ?? null;
				} elseif (!empty($session->subscription)) {
					$pm = $this->subscription_payment_method((string)$session->subscription);
				}
			}
			if (!$pm) {
				return null;
			}
			$pm_obj = is_string($pm) ? $this->client()->paymentMethods->retrieve($pm) : $pm;
			$fp = $pm_obj->card->fingerprint ?? null;
			return (is_string($fp) && $fp !== '') ? $fp : null;
		} catch (\Throwable $e) {
			error_log('[StripeHelper] card_fingerprint_for_order ' . (int)$order->key . ': ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * The card a subscription was paid with. A subscription paid at our own
	 * checkout carries no default of its own: the card is on its first
	 * invoice's payment, and on the customer as the default for later ones.
	 */
	private function subscription_payment_method(string $subscription_id) {
		$sub = $this->client()->subscriptions->retrieve($subscription_id,
			['expand' => ['latest_invoice.payment_intent', 'customer']]);
		return $sub->default_payment_method
			?? ($sub->latest_invoice->payment_intent->payment_method ?? null)
			?? ($sub->customer->invoice_settings->default_payment_method ?? null);
	}

	/**
	 * What the next invoice of a subscription will charge, as Stripe states
	 * it: ['minor' => the amount in the currency's smallest unit, 'currency'
	 * => its code], or null when Stripe has no next invoice for it (cancelled,
	 * ended).
	 */
	public function upcoming_invoice_amount(string $subscription_id): ?array {
		try {
			$invoice = $this->client()->invoices->upcoming(['subscription' => $subscription_id]);
		} catch (\Stripe\Exception\ExceptionInterface $e) {
			return null;
		}
		return isset($invoice->amount_due)
			? array('minor' => (int)$invoice->amount_due, 'currency' => (string)($invoice->currency ?? ''))
			: null;
	}

	public function get_subscription($stripe_subscription_id){
		$stripe_subscription = $this->client()->subscriptions->retrieve($stripe_subscription_id);
		return $stripe_subscription;
	}
	
	public function get_subscriptions($params){
		$subs = $this->client()->subscriptions->all($params);
		return $subs;
	}
	
	public function refund_charge($stripe_charge_id, $refund_amount){
		try{
			$re = $this->client()->refunds->create([
			'charge' => $stripe_charge_id,
			'amount' => (int)round($refund_amount * 100)
			]);
		}
		catch(\Stripe\Exception\ExceptionInterface $e) {
			// Stripe refused it, so nothing was refunded; the refund page says so.
			throw new StripeHelperException($e->getMessage(), 0, $e);
		}
		return $re;
	}
	
	public function update_all_subscriptions_in_order($order){
		$order_items = $order->get_order_items();
		foreach($order_items as $order_item){
			$this->update_subscription_in_order_item($order_item);
		}	
		return true;
	}
	
	public function update_subscription_in_order_item($order_item){
		if($order_item->get('odi_is_subscription')){
			//CHECK SUBSCRIPTION STATUS
			try{
				$stripe_subscription = $this->get_subscription($order_item->get('odi_stripe_subscription_id'));
				$this->apply_subscription_to_order_item($order_item, $stripe_subscription);
				return $stripe_subscription;
			}
			catch(Exception $e){
				//FAIL SILENTLY
				return false;
			}
		}

	}

	/**
	 * Apply an already-fetched Stripe subscription object to an order item's
	 * local subscription fields and save. Performs NO Stripe API call, so a
	 * subscription fetched in bulk (e.g. via get_subscriptions()) can be applied
	 * without an extra per-item round-trip. The field-write behavior is identical
	 * to update_subscription_in_order_item()'s original inline logic — this only
	 * separates the local write from the fetch.
	 *
	 * A plan line that a tier change replaced takes nothing from the
	 * subscription, which pays for the line that replaced it: it stays ended.
	 *
	 * @param OrderItem $order_item        The order item row to update.
	 * @param mixed     $stripe_subscription  A \Stripe\Subscription (array-accessible).
	 * @return void
	 */
	public function apply_subscription_to_order_item($order_item, $stripe_subscription){
		if (self::line_was_replaced($order_item)) {
			// One that reads as running is ended here, or nothing would ever
			// end it: a provider's events go to the current lines. Its member
			// is told nothing, since their plan carries on.
			if (!$order_item->recorded_as_ended()) {
				$order_item->set('odi_subscription_cancel_at_period_end', false);
				$order_item->subscription_ends_by_now();
				$order_item->set('odi_subscription_status', 'canceled');
				SystemBase::server_initiated_write(function () use ($order_item) { $order_item->save(); });
			}
			return;
		}
		// odi_subscription_cancelled_time is when the subscription ENDS, as the
		// change-tier page writes it: a cancel at period end ends at the end of
		// the paid period (Stripe's cancel_at), not at canceled_at, which is the
		// moment the cancel was asked for. Read as the end, a buyer still billed
		// through the period was shown nothing and could not reactivate.
		// A scheduled end (cancel_at: at the period end, or on a chosen date)
		// wins over canceled_at, which is only when it was asked for. One that
		// has ended says when itself (ended_at), before a date it was set to
		// end on or not.
		$at_period_end = !empty($stripe_subscription['cancel_at_period_end']);
		$order_item->set('odi_subscription_cancel_at_period_end', $at_period_end);
		$ends = (int)($stripe_subscription['cancel_at'] ?? 0);
		if (!$ends && $at_period_end) {
			$ends = (int)($stripe_subscription['current_period_end'] ?? 0);
		}
		$ends = (int)($stripe_subscription['ended_at'] ?? 0) ?: $ends;
		if ($ends) {
			$order_item->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', $ends));
		} elseif (!empty($stripe_subscription['canceled_at'])) {
			$order_item->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s', (int)$stripe_subscription['canceled_at']));
		} elseif (in_array($stripe_subscription['status'], array('active', 'trialing', 'past_due'), true)) {
			// Neither ending nor ended: a cancel taken back.
			$order_item->set('odi_subscription_cancelled_time', null);
		}
		// No period end in the answer (an API version without the top-level
		// field) leaves the stored one, never 1970.
		if (!empty($stripe_subscription['current_period_end'])) {
			$order_item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', (int)$stripe_subscription['current_period_end']));
		}

		//if($stripe_subscription['status'] == 'canceled' || $stripe_subscription['status'] == 'incomplete_expired'){
		$order_item->set('odi_subscription_status', $stripe_subscription['status']);
		// Reconciliation: the row brought into line with what Stripe just said,
		// often while a page that shows the subscription is being viewed.
		SystemBase::server_initiated_write(function () use ($order_item) { $order_item->save_checked_state(); });
	}

	/**
	 * The order lines a Stripe subscription pays for now, newest first. One
	 * checkout can put several lines on one subscription (a tier and a hosted
	 * site), and a tier change puts its new tier line, in an order of its
	 * own, on the same subscription: the tier line it replaced is not
	 * current. Only that is replaced: a line is left out when it grants a
	 * tier and a newer tier line from another order is on the same id. A
	 * hosting line bought beside a tier stays current through any number of
	 * tier changes.
	 *
	 * @return OrderItem[]
	 */
	public static function subscription_current_lines(string $subscription_id): array {
		$current = array();
		$newer_tier_orders = array();
		foreach (new MultiOrderItem(array('odi_stripe_subscription_id' => $subscription_id), array('order_item_id' => 'DESC')) as $line) {
			$order_id = (int)$line->get('odi_ord_order_id');
			$tier = TierBilling::lineGrantsTier($line);
			if ($tier && array_diff($newer_tier_orders, array($order_id))) {
				continue;
			}
			$current[] = $line;
			if ($tier) {
				$newer_tier_orders[] = $order_id;
			}
		}
		return $current;
	}

	/** Whether this line's own subscription no longer pays for it: a tier change put a newer line in its place. */
	public static function line_was_replaced($line): bool {
		$subscription_id = (string)$line->get('odi_stripe_subscription_id');
		if (!$line->key || $subscription_id === '') {
			return false;
		}
		foreach (self::subscription_current_lines($subscription_id) as $current) {
			if ((int)$current->key === (int)$line->key) {
				return false;
			}
		}
		return true;
	}

	/** The line a tier change put in this one's place, which its subscription pays for now; null when none did. */
	public static function replacing_line($line): ?OrderItem {
		if (!self::line_was_replaced($line)) {
			return null;
		}
		foreach (self::subscription_current_lines((string)$line->get('odi_stripe_subscription_id')) as $current) {
			if (TierBilling::lineGrantsTier($current)) {
				return $current;
			}
		}
		return null;
	}

	/**
	 * Does this Stripe subscription item bill for this order line? One
	 * checkout can put several recurring lines on one subscription, one item
	 * each, so an item is told by what it sells: its price's product is the
	 * line's product at Stripe (pro_stripe_product_id, per mode), or its
	 * price is one of the line's product's own versions. The line's stored
	 * price id is not asked: it may be a coupon's.
	 */
	public function item_bills_line($item, $line): bool {
		$this->settle_account_if_answered();
		$product = new Product((int)$line->get('odi_pro_product_id'), TRUE);
		if (!$product->key) {
			return false;
		}
		$want = (string)$product->get($this->test_mode ? 'pro_stripe_product_id_test' : 'pro_stripe_product_id');
		$price = $item->price ?? null;
		$sold = $price ? (is_string($price->product ?? null) ? $price->product : (string)($price->product->id ?? '')) : '';
		if ($want !== '' && $sold === $want) {
			return true;
		}
		$price_id = $price ? (string)($price->id ?? '') : '';
		if ($price_id === '') {
			return false;
		}
		$version = ProductVersion::GetByColumn($this->test_mode ? 'prv_stripe_price_id_test' : 'prv_stripe_price_id', $price_id);
		return $version && (int)$version->get('prv_pro_product_id') === (int)$product->key;
	}

	/**
	 * The item of $subscription that bills $line. A subscription of one item
	 * is that item. Throws when none or more than one matches, so a change
	 * never lands on another line's item: two lines of one product on one
	 * subscription (two Starter sites in one cart) cannot be told apart, and
	 * a cycle change on either asks the buyer to contact support.
	 */
	public function subscription_item_for_line($subscription, $line) {
		$items = $subscription->items->data ?? array();
		if (count($items) === 1) {
			return $items[0];
		}
		$hits = array();
		foreach ($items as $item) {
			if ($this->item_bills_line($item, $line)) {
				$hits[] = $item;
			}
		}
		if (count($hits) !== 1) {
			throw new Exception(count($hits) === 0
				? 'The payment processor\'s subscription has no item for this plan. Please contact support.'
				: 'The payment processor\'s subscription bills this plan more than once. Please contact support.');
		}
		return $hits[0];
	}

	/**
	 * Let go of the schedule attached to a subscription, if one is (a plan
	 * change set for the period end). Stripe refuses a cancel, a second
	 * schedule or another change while one is attached, or undoes it when the
	 * schedule's next phase starts; the member's newest choice is the one that
	 * counts. The subscription itself carries on as it is. Returns it as it was
	 * read here.
	 */
	private function release_schedule($subscription_id) {
		$subscription = $this->get_subscription($subscription_id);
		$schedule = $subscription->schedule ?? null;
		$schedule_id = is_object($schedule) ? (string)$schedule->id : (string)$schedule;
		if ($schedule_id !== '') {
			$this->client()->subscriptionSchedules->release($schedule_id);
		}
		return $subscription;
	}

	/**
	 * Bill one item of a subscription at another price from this moment.
	 *
	 * With $take_back_cancel, a cancel that waits (for the period's end, or for
	 * a day set in Stripe's dashboard) is undone in the same request, so Stripe
	 * takes the new price and the taken-back cancel together or neither. Without
	 * it a waiting cancel stands, and the subscription ends on that day.
	 */
	public function change_subscription($subscription_id, $item_id_to_update, $new_stripe_price, bool $take_back_cancel = false){
		$before = $this->release_schedule($subscription_id);
		$change = [
			'items' => [
				[
					'id' => $item_id_to_update, // Specify the subscription item ID
					'price' => $new_stripe_price, // Specify the new stripe price id
				],
			],
		];
		if ($take_back_cancel) {
			// Stripe refuses the two fields together. A chosen day is on cancel_at alone.
			if (!empty($before->cancel_at) && empty($before->cancel_at_period_end)) {
				$change['cancel_at'] = '';
			} else {
				$change['cancel_at_period_end'] = false;
			}
		}
		return $this->client()->subscriptions->update($subscription_id, $change);
	}
	
	/**
	 * Schedule a price change to take effect when the current period ends,
	 * leaving the subscriber on what they already paid for until then.
	 *
	 * change_subscription() swaps the price immediately (with proration), which
	 * is right for an upgrade but wrong for a downgrade the customer was told
	 * takes effect at period end. Stripe expresses "later" as a subscription
	 * schedule: phase one is the current price running to the existing period
	 * end, phase two is the same items with only the plan's own re-priced: the
	 * other lines on the subscription (hosting bought with a plan) stay billed.
	 *
	 * @param string $subscription_id
	 * @param string $current_stripe_price The price id the plan's item is billed at now
	 * @param string $new_stripe_price The price id to move it to at period end
	 * @return object|false The schedule on success, false if it did not take
	 */
	public function schedule_subscription_change($subscription_id, $current_stripe_price, $new_stripe_price){
		$this->release_schedule($subscription_id);
		$schedule = $this->client()->subscriptionSchedules->create([
			'from_subscription' => $subscription_id,
		]);

		if(empty($schedule->phases)){
			return false;
		}

		// from_subscription seeds a single phase mirroring the live subscription.
		// Preserve it verbatim as the paid-through phase, then append the change.
		$current = $schedule->phases[0];
		$current_items = [];
		$next_items = [];
		$moved = 0;
		foreach($current->items as $item){
			$price_id = is_object($item->price) ? $item->price->id : $item->price;
			$row = [
				'price'    => $price_id,
				'quantity' => isset($item->quantity) ? $item->quantity : 1,
			];
			$current_items[] = $row;
			if($price_id === $current_stripe_price){
				$row['price'] = $new_stripe_price;
				$moved++;
			}
			$next_items[] = $row;
		}
		if($moved !== 1){
			// Not told which item is the plan's: leave the subscription as it was.
			$this->client()->subscriptionSchedules->release($schedule->id);
			return false;
		}

		$updated = $this->client()->subscriptionSchedules->update(
			$schedule->id,
			[
				'phases' => [
					[
						'items'      => $current_items,
						'start_date' => $current->start_date,
						'end_date'   => $current->end_date,
					],
					[
						'items'      => $next_items,
						'iterations' => 1,
					],
				],
			]
		);

		return (count($updated->phases) > 1) ? $updated : false;
	}

	public function cancel_subscription($subscription_id, $cancel_type){
		if($cancel_type == 'period_end'){
			$this->release_schedule($subscription_id);
			$subscription = $this->client()->subscriptions->update(
				$subscription_id,
				[
					'cancel_at_period_end' => true,
				]
			);
			if($subscription->cancel_at_period_end){
				return $subscription;
			}
			else{
				return false;
			}
		}
		else if($cancel_type == 'immediate'){
			$this->release_schedule($subscription_id);
			$stripe_subscription = $this->get_subscription($subscription_id);
			$subscription = $stripe_subscription->cancel();
			if($subscription->canceled_at){
				return $subscription;
			}
			else{
				return false;
			}
		}
		return false;
	}

	/**
	 * Reactivate a subscription that was scheduled for cancellation
	 *
	 * @param string $subscription_id The Stripe subscription ID
	 * @return object|false Returns the subscription object on success, false on failure
	 */
	public function reactivate_subscription($subscription_id){
		$this->release_schedule($subscription_id);
		$subscription = $this->client()->subscriptions->update(
			$subscription_id,
			[
				'cancel_at_period_end' => false,
			]
		);

		if($subscription && !$subscription->cancel_at_period_end){
			return $subscription;
		}
		else{
			return false;
		}
	}


	/**
	 * Turn a card token (Stripe.js createToken, or a test token such as
	 * tok_visa) into a PaymentMethod. The card form posts a PaymentMethod; a
	 * token still arrives from a page loaded before the form changed and from
	 * the live store test.
	 *
	 * @throws SystemDisplayableError when the bank refuses the card.
	 * @throws StripeHelperException when Stripe cannot be asked.
	 */
	public function payment_method_from_token($stripe_token) {
		try {
			$method = $this->client()->paymentMethods->create(['type' => 'card', 'card' => ['token' => $stripe_token]]);
		}
		catch (\Stripe\Exception\CardException $e) {
			throw new SystemDisplayableError("Your card was not accepted. " . $e->getMessage());
		}
		catch (Exception $e) {
			error_log("Making a payment method from a token failed: " . $e->getMessage());
			throw new StripeHelperException($e->getMessage(), 0, $e);
		}
		return $method->id;
	}

	/**
	 * Save the checkout's card on the buyer's Stripe customer and make it the
	 * card their invoices are charged to, so a subscription made next pays
	 * with it.
	 *
	 * @return string the saved PaymentMethod's id, which the checkout pays with:
	 *         Stripe's test shortcuts (pm_card_visa) save as a new id
	 * @throws SystemDisplayableError when the bank refuses the card.
	 * @throws StripeHelperException when Stripe cannot be asked (no card was tried).
	 */
	public function attach_card($payment_method_id, $stripe_customer_id): string {
		try {
			$method = $this->client()->paymentMethods->attach($payment_method_id, ['customer' => $stripe_customer_id]);
			$saved_id = (is_object($method) && !empty($method->id)) ? (string)$method->id : (string)$payment_method_id;
			$this->client()->customers->update($stripe_customer_id, [
				'invoice_settings' => ['default_payment_method' => $saved_id],
			]);
		}
		catch (\Stripe\Exception\CardException $e) {
			// The bank refused the card: the buyer is told why.
			$error = "Your card was not accepted. " . $e->getMessage();
			error_log($error);
			throw new SystemDisplayableError($error);
		}
		catch (Exception $e) {
			// Stripe out of reach, a bad key, a method used twice: no card was
			// tried, so it is not reported as a decline.
			error_log("Saving the card failed before the bank was asked: " . $e->getMessage());
			throw new StripeHelperException($e->getMessage(), 0, $e);
		}
		return $saved_id;
	}

	/**
	 * Authorize a card checkout's one-time lines, to be captured once the
	 * rest of the checkout has gone through (capture_card_payment()). An
	 * authorization that is never captured lapses on its own: a buyer who
	 * leaves while their bank is asking to confirm is never charged.
	 *
	 * With $for_later, the bank's confirmation also covers charging this card
	 * again without the buyer present, so the subscription made next does not
	 * ask a second time.
	 *
	 * Returns the PaymentIntent: 'requires_capture' (authorized),
	 * 'requires_action' (the bank wants the buyer to confirm, client_secret
	 * for Stripe.js), or another status the caller treats as refused.
	 *
	 * @throws SystemDisplayableError when the card is declined.
	 * @throws StripeHelperException on a configuration problem.
	 */
	public function authorize_card_payment($amount, $stripe_customer_id, $payment_method_id, $description, $order, $billing_user, bool $for_later) {
		$params = [
			'amount' => (int)round($amount * 100),
			'currency' => Globalvars::get_instance()->get_setting('site_currency'),
			'customer' => $stripe_customer_id,
			'payment_method' => $payment_method_id,
			'payment_method_types' => ['card'],
			'capture_method' => 'manual',
			'confirm' => true,
			'description' => mb_substr((string)$description, 0, 1000),
			'metadata' => [
				'ord_order_id' => $order->key,
				'customer_name' => $billing_user->display_name(),
				'customer_email' => $billing_user->get('usr_email'),
			],
		];
		if ($for_later) {
			$params['setup_future_usage'] = 'off_session';
		}
		return $this->executePaymentWithErrorHandling(function () use ($params) {
			return $this->client()->paymentIntents->create($params);
		}, 'Card authorization');
	}

	/** Take the money a card checkout authorized. */
	public function capture_card_payment($intent_id) {
		return $this->executePaymentWithErrorHandling(function () use ($intent_id) {
			return $this->client()->paymentIntents->capture($intent_id);
		}, 'Card capture');
	}

	public function get_card_payment($intent_id) {
		return $this->client()->paymentIntents->retrieve($intent_id);
	}

	/**
	 * Take back a card checkout's one-time payment: release an authorization
	 * not yet captured, refund one that was.
	 *
	 * @return int what was refunded, in cents (0 when nothing had been taken)
	 * @throws \Stripe\Exception\ExceptionInterface when Stripe refuses.
	 */
	public function undo_card_payment($intent): int {
		$status = (string)$intent->status;
		if ($status === 'succeeded') {
			$this->client()->refunds->create(['payment_intent' => $intent->id]);
			return (int)$intent->amount_received;
		}
		if ($status !== 'canceled') {
			$this->client()->paymentIntents->cancel($intent->id);
		}
		return 0;
	}

	/** What to tell the buyer when a card payment was not authorized. */
	public static function card_payment_refusal($intent): string {
		if (($intent->status ?? '') === 'requires_action') {
			return 'Your bank did not confirm the payment. Please try again or use another card.';
		}
		return self::buyer_reason($intent->last_payment_error ?? null, 'Your card was not accepted.');
	}

	/**
	 * A payment error in words for the buyer. Stripe's message is shown only
	 * for a card error (the bank's decline, worded for the cardholder); its
	 * other errors are worded for the developer ('The provided PaymentMethod
	 * has failed authentication. You can provide payment_method_data...').
	 */
	public static function buyer_reason($error, string $fallback): string {
		if (!is_object($error)) {
			return $fallback;
		}
		if (($error->code ?? '') === 'payment_intent_authentication_failure') {
			return 'Your bank did not confirm the payment. Please try again or use another card.';
		}
		if (($error->type ?? '') === 'card_error' && !empty($error->message)) {
			return (string)$error->message;
		}
		return $fallback;
	}

	/** A customer's saved cards; none for a user with no Stripe customer here. */
	public function get_payment_methods($stripe_user_id){
		if (!is_string($stripe_user_id) || trim($stripe_user_id) === '') {
			return array();
		}
		$result = $this->client()->customers->allPaymentMethods($stripe_user_id, ['limit' => 20]);
		return $result;
	}

	/** Metadata that marks the portal configuration this platform made. */
	const PORTAL_CONFIG_MARK = 'card_and_invoices_v1';

	/**
	 * Create a Stripe Billing Portal session for payment method management.
	 *
	 * The portal shows what its configuration allows. The account's default
	 * configuration is whatever the Stripe dashboard says, and may let a buyer
	 * cancel or change a subscription there, where nothing tells them what the
	 * cancel does to what they pay for and the store hears it only later. So
	 * the session names a configuration of this platform's own: update the
	 * card, see invoices, nothing else. Cancelling is done on the
	 * subscriptions page. (hosting_after_purchase S5)
	 *
	 * The configuration's id is kept in a setting per mode. One that Stripe no
	 * longer knows is found or made again once; a portal that cannot be given
	 * it opens with the account default, and that is logged as an error the
	 * operator sees on the errors page.
	 */
	public function create_billing_portal_session($stripe_customer_id, $return_url) {
		$params = [
			'customer' => $stripe_customer_id,
			'return_url' => $return_url,
		];
		$configuration = $this->portal_configuration_id(false);
		if ($configuration !== null) {
			try {
				return $this->client()->billingPortal->sessions->create($params + ['configuration' => $configuration]);
			} catch (\Stripe\Exception\InvalidRequestException $e) {
				// The kept id is gone at Stripe: find or make it again, once.
				$configuration = $this->portal_configuration_id(true);
				if ($configuration !== null) {
					return $this->client()->billingPortal->sessions->create($params + ['configuration' => $configuration]);
				}
			}
		}
		return $this->client()->billingPortal->sessions->create($params);
	}

	/**
	 * This platform's portal configuration: the kept id, else one found by its
	 * metadata mark, else one made now (only the features that are on are
	 * named; a feature not named is off). Null when Stripe would not answer.
	 */
	public function portal_configuration_id(bool $refresh = false): ?string {
		$this->settle_account_if_answered();
		$setting = 'store_stripe_portal_configuration_' . ($this->test_mode ? 'test' : 'live');
		$kept = trim((string)Globalvars::get_instance()->get_setting($setting, false, true));
		if ($kept !== '' && !$refresh) {
			return $kept;
		}
		$id = null;
		try {
			$this->settle_account();
			foreach ($this->client()->billingPortal->configurations->all(['active' => true, 'limit' => 100])->data as $config) {
				if ((string)($config->metadata['joinery_portal'] ?? '') === self::PORTAL_CONFIG_MARK) {
					$id = (string)$config->id;
					break;
				}
			}
			if ($id === null) {
				$site_name = trim((string)Globalvars::get_instance()->get_setting('site_name', false, true));
				$config = $this->client()->billingPortal->configurations->create([
					'business_profile' => $site_name !== '' ? ['headline' => mb_substr($site_name, 0, 60)] : ['headline' => 'Billing'],
					'features' => [
						'payment_method_update' => ['enabled' => true],
						'invoice_history'       => ['enabled' => true],
					],
					'metadata' => ['joinery_portal' => self::PORTAL_CONFIG_MARK],
				]);
				$id = (string)$config->id;
			}
		} catch (Exception $e) {
			ErrorReference::log(new RuntimeException('The Stripe billing portal configuration (card and invoices only) could '
				. 'not be found or made, so buyers get the account default portal, which may let them cancel there: '
				. $e->getMessage()));
			return null;
		}
		try {
			Setting::put($setting, $id);
		} catch (Throwable $e) {
			error_log('StripeHelper: could not keep the portal configuration id: ' . $e->getMessage());
		}
		return $id;
	}

	/**
	 * Get recent invoices for a Stripe customer.
	 */
	public function get_customer_invoices($stripe_customer_id, $limit = 10) {
		$invoices = $this->client()->invoices->all([
			'customer' => $stripe_customer_id,
			'limit' => $limit,
			// The invoice of a refunded payment still says 'paid'; its charge holds what went back.
			'expand' => ['data.charge'],
		]);
		return $invoices->data;
	}
	
	/*  WE ARE NO LONGER USING PLANS  
	public function get_subscription_plan($plan_name){
		$result = $this->client()->plans->retrieve($plan_name);
		return $result;
	}	
	
	
	public function create_subscription_plan($params){
		//CREATE NEW PLAN
		if(!isset($params['amount'])){
			throw new SystemDisplayablePermanentError('Missing parameters passed to create_subscription_plan.  Amount:'. $params['amount'] );
		}
		else if(!isset($params['plan_name'])){
			throw new SystemDisplayablePermanentError('Missing parameters passed to create_subscription_plan.  Plan name:'. $params['plan_name'] );
		} 
		else if(!isset($params['interval'])){
			throw new SystemDisplayablePermanentError('Missing parameters passed to create_subscription_plan.  Interval:'. $params['interval'] );
		} 		
		else if(!isset($params['currency_code'])){
			throw new SystemDisplayablePermanentError('Missing parameters passed to create_subscription_plan.  Currency code:'. $params['currency_code'] );
		}

		if($params['trial_period_days']){
			$plan_info = array(
			[
			  "amount" => $params['amount'] * 100,
			  "interval" => $params['interval'],
			  "product" => [
				"name" => $params['plan_name'],
			  ],
			  "currency" => $params['currency_code'],
			  "trial_period_days" => $params['trial_period_days'],
			]		
			);
		}
		else{		
			$plan_info = array(
			[
			  "amount" => $params['amount'] * 100,
			  "interval" => $params['interval'],
			  "product" => [
				"name" => $params['plan_name'],
			  ],
			  "currency" => $params['currency_code'],
			]		
			);
		}

		
		$plan = $this->client()->plans->create($plan_info); 	
		return $plan;
	}
	*/
	
	public function create_subscription($params){
		$subscription = $this->client()->subscriptions->create($params);	
		return $subscription;
	}
	
	public function create_product($params){
		$product = $this->client()->products->create($params);
		return $product;
	}

	/**
	 * The Stripe product id of a product in this helper's mode, minted in
	 * Stripe and set on the product when it has none yet. The caller saves the
	 * product. Each mode holds its own id (pro_stripe_product_id and
	 * pro_stripe_product_id_test), so a product saved in one mode, or written by
	 * anything other than the product form, gets its id in the other mode the
	 * first time a checkout there needs one.
	 *
	 * @throws SystemDisplayablePermanentError when Stripe refuses to create it.
	 */
	public function ensure_stripe_product($product){
		$column = $this->test_mode ? 'pro_stripe_product_id_test' : 'pro_stripe_product_id';
		$stripe_product_id = $this->id_in_use($product, $column);
		if($stripe_product_id !== ''){
			return $stripe_product_id;
		}

		try{
			$this->settle_account();
			$stripe_product = $this->create_product(array('name' => $product->get('pro_name')));
		}
		catch (Exception $e) {
			throw new SystemDisplayablePermanentError("Stripe product creation failed.  Message: ".$e->getMessage());
		}
		if(empty($stripe_product['id'])){
			throw new SystemDisplayablePermanentError("Stripe returned no product id.");
		}
		$product->set($column, $stripe_product['id']);
		return (string)$stripe_product['id'];
	}

	public function create_price($params){
		$price = $this->client()->prices->create($params);	
		return $price;
	}
	


	

	/**
	 * The Stripe price to charge a product version at.
	 *
	 * With no $price, or a $price equal to the version's own (prv_version_price),
	 * this is the version's canonical price: the one a tier change, the billing
	 * page and the webhook read back from prv_stripe_price_id(_test) as the
	 * plan's price. It is found or created at the version's own amount and its id
	 * stored on the version.
	 *
	 * Any other $price (a coupon-discounted checkout) is that one charge's price:
	 * found or created at that amount and returned, never stored on the version,
	 * so a discount never becomes what the plan bills at later.
	 */
	public function get_or_create_price($product_version, $price=NULL){
		$version_price = $product_version->get('prv_version_price');
		if($price === NULL){
			$price = $version_price;
		}
		$amount_cents = (int)round((float)$price * 100);
		$is_canonical = ($amount_cents === (int)round((float)$version_price * 100));

		$price_id_field = $this->test_mode ? 'prv_stripe_price_id_test' : 'prv_stripe_price_id';
		$stored_id = $this->id_in_use($product_version, $price_id_field);
		$product = new Product($product_version->get('prv_pro_product_id'), TRUE);
		
		$settings = Globalvars::get_instance();
		$currency_code = $settings->get_setting('site_currency');
		
		$interval = $product_version->is_subscription();
		$trial_days = (int)$product_version->get('prv_trial_period_days');
		if($interval){
			$stripe_type = 'recurring';
		}
		else{
			$stripe_type = 'one_time';
		}
	
	
		// A product with no Stripe product in this mode gets one here, the same
		// way its prices do below, so a product written by anything but the
		// product form can still be bought.
		$stored_product_id = (string)$product->get($this->test_mode ? 'pro_stripe_product_id_test' : 'pro_stripe_product_id');
		$stripe_product_id = $this->ensure_stripe_product($product);
		if($stripe_product_id !== $stored_product_id){
			SystemBase::server_initiated_write(function () use ($product) { $product->save(); });
		}


		//FIND AN ACTIVE PRICE OF THIS PRODUCT AT THIS AMOUNT, CURRENCY, INTERVAL AND TRIAL
		$stripe_prices = $this->client()->prices->all([
			'product' => $stripe_product_id,
			'active' => 'true',
			'type' => $stripe_type,
			'limit' => 100,
			]);
	
		$found_price = NULL;
		foreach ($stripe_prices->autoPagingIterator() as $stripe_price) {
			if((int)$stripe_price->unit_amount !== $amount_cents
					|| strcasecmp((string)$stripe_price->currency, (string)$currency_code) !== 0){
				continue;
			}
			if($interval){
				$recurring = $stripe_price->recurring;
				if(!$recurring || $recurring->interval !== $interval){
					continue;
				}
				if((int)($recurring->trial_period_days ?? 0) !== $trial_days){
					continue;
				}
			}
			// The id already stored on the version wins over another price at
			// the same amount, so the stored id never flips between twins.
			if($found_price === NULL || $stripe_price->id === $stored_id){
				$found_price = $stripe_price;
			}
		}

		if(!$found_price){
			//IF WE GOT HERE WE NEED TO CREATE ONE
			// The nickname is what labels this price in the Stripe dashboard, where
			// every price of a product otherwise looks alike. Build it from the
			// amount actually being charged. The currency CODE, not the symbol —
			// CurrencyHelper::symbol() is for HTML (it returns '&euro;') and falls
			// back to '$' for any currency it does not know, which would label a
			// GBP price with a dollar sign.
			$nickname = number_format($amount_cents / 100, 2) . ' ' . strtoupper((string)$currency_code);
			if($trial_days){
				$nickname .= '-trial'.$trial_days;
			}
			if(!$is_canonical){
				$nickname .= '-discounted';
			}

			try{
				$stripe_params=array();
				$stripe_params['nickname'] = $nickname;
				$stripe_params['unit_amount'] = $amount_cents;
				$stripe_params['currency'] = $currency_code;
				$stripe_params['product'] = $stripe_product_id;
				if($interval){
					$stripe_params['recurring'] = array('interval' => $interval);
					if($trial_days){
						$stripe_params['recurring']['trial_period_days'] = $trial_days;
					}
				}

				$found_price = $this->create_price($stripe_params);
			}
			catch (Exception $e) {

				throw new SystemDisplayablePermanentError("Stripe price creation failed.  Message: ".$e->getMessage());
			}
		}

		// Only the version's own amount is the version's price. Storing it is
		// the platform's bookkeeping: the amount comes from the product row, not
		// from the request, so it is done whoever reached it (a buyer adding the
		// product to a cart, a member changing tier, an admin editing it).
		if($is_canonical && $found_price->id !== $stored_id){
			$product_version->set($price_id_field, $found_price->id);
			SystemBase::server_initiated_write(function () use ($product_version) { $product_version->save(); });
		}

		return $found_price;
	}




	/**
	 * Start a card checkout's subscription, before anything is written to its
	 * order line. Stripe charges the first invoice as it creates the
	 * subscription, and a declined first invoice is not an error: the
	 * subscription comes back 'incomplete'. The caller keeps it only when it is
	 * 'active' or 'trialing' (regular_subscription_refusal() says why not), and
	 * undoes it (undo_regular_subscription()) if the checkout fails after it.
	 *
	 * @throws SystemDisplayableError when Stripe refuses to create it.
	 */
	public function create_regular_subscription($price, $product_version, $order, $billing_user, $stripe_customer_id, bool $off_session = false){
		$subscription_params = [
			'customer' => $stripe_customer_id,
			'items' => [['price' => $price['id']]],
			'metadata' => [
				'ord_order_id' => $order->key,
				'customer_name' => $billing_user->display_name(),
				'customer_email' => $billing_user->get('usr_email'),
			],
			'expand' => ['latest_invoice.payment_intent'],
		];
		$trial_period_days = intval($product_version->get('prv_trial_period_days'));
		if ($trial_period_days > 0) {
			$subscription_params['trial_period_days'] = $trial_period_days;
		}
		// After the checkout's one-time authorization confirmed the card for
		// later use, the first invoice is charged as a merchant charge, so the
		// bank does not ask the buyer a second time.
		if ($off_session) {
			$subscription_params['off_session'] = true;
		}

		try {
			$subscription = $this->create_subscription($subscription_params);
		}
		catch (\Stripe\Exception\ExceptionInterface $e) {
			error_log('Stripe subscription create failed for order ' . $order->key . ': ' . $e->getMessage());
			throw new SystemDisplayableError("We couldn't start your subscription. " . $e->getMessage());
		}
		if (empty($subscription->id)) {
			throw new SystemDisplayableError("We couldn't start your subscription. Please try again.");
		}
		return $subscription;
	}

	public function get_regular_subscription($subscription_id) {
		return $this->client()->subscriptions->retrieve($subscription_id, ['expand' => ['latest_invoice.payment_intent']]);
	}

	/** The first invoice's PaymentIntent of a subscription made by create_regular_subscription(), or null. */
	public static function regular_subscription_intent($subscription) {
		$intent = $subscription->latest_invoice->payment_intent ?? null;
		return is_object($intent) ? $intent : null;
	}

	/** What to tell the buyer when a new subscription is not live. */
	public static function regular_subscription_refusal($subscription): string {
		$intent = $subscription->latest_invoice->payment_intent ?? null;
		if (is_object($intent) && ($intent->status ?? '') === 'requires_action') {
			return 'Your bank did not confirm the payment. Please try again or use another card.';
		}
		return self::buyer_reason(is_object($intent) ? ($intent->last_payment_error ?? null) : null,
			'Your card was not accepted for the first payment.');
	}

	/**
	 * Take back a subscription a checkout made and then could not complete:
	 * cancel it now, and refund its first invoice if Stripe already took it.
	 *
	 * @return int what was refunded, in cents (0 when nothing had been paid)
	 * @throws \Stripe\Exception\ExceptionInterface when Stripe refuses; the
	 *         caller alerts the operator, since money may still be held.
	 */
	public function undo_regular_subscription($subscription): int {
		$this->client()->subscriptions->cancel($subscription->id);
		$invoice = $subscription->latest_invoice ?? null;
		$intent = is_object($invoice) ? ($invoice->payment_intent ?? null) : null;
		$intent_id = is_object($intent) ? ($intent->id ?? null) : $intent;
		$paid = (int)($invoice->amount_paid ?? 0);
		if ($intent_id && $paid > 0) {
			$this->client()->refunds->create(['payment_intent' => $intent_id]);
			return $paid;
		}
		return 0;
	}

	/** Write a live subscription made by create_regular_subscription() onto its order line. */
	public function record_regular_subscription($order_item, $subscription){
		$invoice = $subscription->latest_invoice ?? null;
		$order_item->set('odi_stripe_subscription_id', $subscription->id);
		$order_item->set('odi_payment_source', 'stripe');
		$order_item->set('odi_stripe_foreign_invoice_id', is_object($invoice) ? $invoice->id : $invoice);
		$order_item->set('odi_is_subscription', true);
		$order_item->set('odi_subscription_status', $subscription->status);
		// Recorded here, not left to the first invoice's webhook: that event
		// is sent as the subscription is made and can arrive before this line
		// exists, and then nothing sets the date until the next renewal.
		if (!empty($subscription->current_period_end)) {
			$order_item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', (int)$subscription->current_period_end));
		}
		$order_item->set('odi_status', OrderItem::STATUS_PAID);
		$order_item->set('odi_status_change_time', 'now()');
		$order_item->save();
	}


	/* BEGIN STRIPE CHECKOUT FUNCTIONS */
	

	public function create_stripe_checkout_session($params){
		$stripe_session = $this->client()->checkout->sessions->create($params);
		$this->stripe_checkout_session = $stripe_session;
		return $stripe_session;
	}
	
	public function get_checkout_session($session_id) {
		try {
			$session = $this->client()->checkout->sessions->retrieve($session_id);
			return $session;
		} catch (\Stripe\Exception\ExceptionInterface $e) {
			return false;
		}
	}
	
	public function verify_checkout_session($order) {
		// Test/prod mode validation (following existing pattern from get_charge_from_order)
		if ($order->get('ord_test_mode')) {
			if (!$this->test_mode) {
				// DON'T VERIFY TEST MODE ORDERS IF NOT IN TEST MODE
				return false;
			}
		} else {
			if ($this->test_mode) {
				// DON'T VERIFY LIVE MODE ORDERS IF IN TEST MODE
				return false;
			}
		}
		
		$session_id = $order->get('ord_stripe_session_id');
		if (!$session_id) {
			return false;
		}
		
		try {
			$session = $this->get_checkout_session($session_id);
			if (!$session) {
				return false;
			}
			
			return [
				'session_id' => $session->id,
				'payment_status' => $session->payment_status, // 'paid', 'unpaid', 'no_payment_required'
				'amount_total' => $session->amount_total / 100,
				'currency' => $session->currency,
				'status' => $session->status, // 'complete', 'expired', 'open'
				'payment_intent' => $session->payment_intent
			];
		} catch (\Stripe\Exception\ExceptionInterface $e) {
			return false;
		}
	}
	
	/**
	 * Process webhook - handles ALL Stripe setup and validation internally
	 * @return object Stripe event object
	 * @throws StripeHelperException for configuration errors
	 * @throws \UnexpectedValueException for invalid payload
	 * @throws \Stripe\Exception\SignatureVerificationException for invalid signature
	 */
	public function process_webhook() {
		// Get payload and signature from HTTP request
		$payload = @file_get_contents('php://input');
		$sig_header = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
		
		if (empty($payload)) {
			throw new \UnexpectedValueException("Empty webhook payload");
		}
		
		if (empty($sig_header)) {
			throw new \Stripe\Exception\SignatureVerificationException("Missing Stripe signature header");
		}
		
		// The event verifies against whichever endpoint's secret signed it.
		$last = null;
		foreach ($this->get_webhook_endpoint_secrets() as $endpoint_secret) {
			try {
				return \Stripe\Webhook::constructEvent($payload, $sig_header, $endpoint_secret);
			} catch (\Stripe\Exception\SignatureVerificationException $e) {
				$last = $e;
			}
		}
		throw $last;
	}

}

?>
