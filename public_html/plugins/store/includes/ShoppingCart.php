<?php

require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/product_groups_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/orders_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_items_class.php'));

class ShoppingCartException extends Exception {}

class ShoppingCart {
	public $items;
	public $billing_user;
	public $last_receipt;
	/** Something was added after last_receipt was given: it is not this cart's. */
	public $filled_since_receipt = false;
	public $coupon_codes = array();
	public $extras = array();
	public $item_id = 0;

	/** Session keys for the marketing-coupon intake (store-owned). */
	const COUPON_PENDING_KEY = 'pending_coupon';
	const COUPON_FLASH_KEY   = 'pending_coupon_flash';

	/**
	 * Session slot for the cart. The value stored there is a PLAIN array
	 * (scalars + product ids), never a ShoppingCart or Product instance — see
	 * current().
	 */
	const SESSION_KEY = 'shopping_cart';

	/**
	 * The DisplayMessage identifier of a gateway payment that was taken but
	 * not made into an order (cart_charge); /cart_confirm shows it in place of
	 * a receipt.
	 */
	const PAYMENT_NOT_COMPLETED = 'payment_not_completed';

	/** In-request cache of the hydrated cart so repeated current() calls share state. */
	private static $active = null;

	public function __construct() {
		$this->items = array();
		$this->extras = array();
		$this->item_id = 0;
	}

	/**
	 * The active cart for this session.
	 *
	 * The session holds only PLAIN data (item product ids, form data, coupons)
	 * — never a serialized ShoppingCart or Product. That matters because the
	 * session is unserialized at session_start(), which runs before the store
	 * plugin's classes are loaded: any store object placed in the session would
	 * come back as __PHP_Incomplete_Class and be silently discarded, emptying
	 * the cart on every request. Storing plain data makes cart state
	 * independent of class-load order. current() rehydrates a live instance
	 * (rebuilding Product/ProductVersion objects from their ids); mutations
	 * write plain data back via persist().
	 */
	public static function current() {
		if (self::$active instanceof ShoppingCart) {
			return self::$active;
		}
		$raw = isset($_SESSION[self::SESSION_KEY]) ? $_SESSION[self::SESSION_KEY] : null;
		self::$active = is_array($raw) ? self::hydrate($raw) : new ShoppingCart();
		return self::$active;
	}

	/**
	 * Write the cart back to the session as plain data. Every mutating method
	 * calls this so cart state survives the next request's session_start()
	 * regardless of when the store's classes load.
	 */
	public function persist() {
		$_SESSION[self::SESSION_KEY] = $this->to_session_data();
	}

	/**
	 * Flatten the cart to plain arrays/scalars for session storage. Each item
	 * keeps its integer key (remove_item/update_item index by it) and stores
	 * the product + version ids rather than the loaded objects.
	 */
	public function to_session_data() {
		$items = array();
		foreach ($this->items as $key => $item) {
			list($quantity, $product, $form_data, $price, $discount, $product_version) = $item;
			$items[$key] = array(
				'quantity'   => $quantity,
				'product_id' => ($product && $product->key) ? $product->key : null,
				'version_id' => ($product_version && $product_version->key) ? $product_version->key : null,
				'form_data'  => $form_data,
				'price'      => $price,
				'discount'   => $discount,
			);
		}
		return array(
			'items'        => $items,
			'coupon_codes' => $this->coupon_codes,
			'billing_user' => $this->billing_user,
			'extras'       => is_array($this->extras) ? $this->extras : array(),
			'item_id'      => (int)$this->item_id,
			'last_receipt' => $this->last_receipt,
			'filled_since_receipt' => $this->filled_since_receipt,
		);
	}

	/**
	 * Rebuild a live cart from the plain session data written by to_session_data().
	 * Products/versions are re-loaded from the database by id; an item whose
	 * product can no longer be loaded is dropped rather than fataling.
	 */
	public static function hydrate(array $data) {
		$cart = new ShoppingCart();
		$cart->coupon_codes = (isset($data['coupon_codes']) && is_array($data['coupon_codes'])) ? $data['coupon_codes'] : array();
		$cart->billing_user = isset($data['billing_user']) ? $data['billing_user'] : null;
		$cart->extras       = (isset($data['extras']) && is_array($data['extras'])) ? $data['extras'] : array();
		$cart->item_id      = isset($data['item_id']) ? (int)$data['item_id'] : 0;
		$cart->last_receipt = isset($data['last_receipt']) ? $data['last_receipt'] : null;
		$cart->filled_since_receipt = !empty($data['filled_since_receipt']);
		$cart->items        = array();

		if (!empty($data['items']) && is_array($data['items'])) {
			foreach ($data['items'] as $key => $sdata) {
				if (empty($sdata['product_id'])) {
					continue;
				}
				try {
					$product = new Product($sdata['product_id'], true);
					if (!$product->key) {
						continue;
					}
					$version = $product->get_product_versions(true, $sdata['version_id']);
					$cart->items[$key] = array(
						$sdata['quantity'],
						$product,
						isset($sdata['form_data']) ? $sdata['form_data'] : array(),
						$sdata['price'],
						$sdata['discount'],
						$version,
					);
				} catch (Exception $e) {
					error_log('ShoppingCart::hydrate dropped item ' . $key . ': ' . $e->getMessage());
				}
			}
		}
		return $cart;
	}

	/**
	 * The ?coupon=CODE word of a page address: named in plugin.json under
	 * contracts.request_word, so core calls it only on a request that carries
	 * the word.
	 */
	public static function capture_coupon_word(string $value): void {
		self::capture_marketing_coupon(SessionControl::get_instance());
	}

	/**
	 * Marketing-coupon intake — reads ?coupon=CODE from the query string,
	 * validates against CouponCode, stashes a pending code for the next cart,
	 * and logs every attempt (valid or invalid) for attribution. Invalid codes
	 * fail silently so stale marketing links don't surface errors. Reached
	 * through capture_coupon_word() when a page address carries ?coupon=.
	 */
	public static function capture_marketing_coupon($session) {
		$code = isset($_GET['coupon']) ? trim(strtolower($_GET['coupon'])) : '';
		if ($code === '' || strlen($code) > 64) {
			return;
		}

		require_once(PathHelper::getIncludePath('plugins/store/data/coupon_codes_class.php'));
		require_once(PathHelper::getIncludePath('data/visitor_events_class.php'));

		$coupon = self::try_code($code);
		if ($coupon === self::TOO_MANY_CODES) {
			return;
		}
		$valid  = $coupon instanceof CouponCode;

		try {
			$session->save_visitor_event(VisitorEvent::TYPE_COUPON_ATTEMPT, FALSE, NULL, NULL, $code);
		} catch (Exception $e) {
			error_log('capture_marketing_coupon log error: ' . $e->getMessage());
		}

		if (!$valid) {
			return;
		}

		$_SESSION[self::COUPON_PENDING_KEY] = $code;
		$_SESSION[self::COUPON_FLASH_KEY]   = 'Coupon <strong>' . htmlspecialchars(strtoupper($code), ENT_QUOTES, 'UTF-8') . '</strong> will be applied at checkout.';

		$cart = self::current();
		if ($cart && $cart->count_items() > 0) {
			self::apply_pending_coupon($cart);
		}
	}

	/**
	 * Apply a previously-captured pending coupon to a cart. Called from
	 * add_item() so newly-added items pick up the discount. Clears the pending
	 * key on success so a manual removal sticks.
	 */
	public static function apply_pending_coupon($cart) {
		if (empty($_SESSION[self::COUPON_PENDING_KEY])) {
			return;
		}
		$result = $cart->add_coupon($_SESSION[self::COUPON_PENDING_KEY]);
		if ($result === 1) {
			unset($_SESSION[self::COUPON_PENDING_KEY]);
		}
	}

	/**
	 * Flash message for pricing/cart views after a ?coupon= URL lands a valid
	 * code. Returns an HTML string or null; clears on read so it shows once.
	 */
	public static function pending_coupon_flash() {
		if (empty($_SESSION[self::COUPON_FLASH_KEY])) {
			return null;
		}
		$msg = $_SESSION[self::COUPON_FLASH_KEY];
		unset($_SESSION[self::COUPON_FLASH_KEY]);
		return $msg;
	}

	private function get_next_item_id() {
		return $this->item_id++;
	}

	public function set_extra_info($data) {
		$this->extras = $data;
		$this->persist();
	}

	public function clear_extra_info() {
		$this->extras = array();
		$this->persist();
	}

	public function get_extra_info() {
		return $this->extras;
	}
	
	public function can_add_to_cart($product_version){
		//PRODUCT MUST HAVE A PRODUCT VERSION
		if(!$product_version->key){
			return false;
		}

		return true;
	}

	/**
	 * Why no payment can be started for this cart now, or null: the checks
	 * the checkout page makes before it offers one, made again where a payment
	 * is started (the hosted page's POST, the PayPal button's record action).
	 */
	public function payment_start_refusal() {
		if ($this->get_total() <= 0) {
			return 'There is nothing to pay for in your cart.';
		}
		$email = (string)($this->billing_user['billing_email'] ?? '');
		if ($email === '') {
			return 'Please enter your billing details first.';
		}
		$billing_account = User::GetByEmail($email);
		if (!$billing_account && ($refusal = self::new_account_email_refusal($email)) !== null) {
			return $refusal;
		}
		if ($billing_account && (int)$billing_account->key !== (int)SessionControl::get_instance()->get_user_id()) {
			return 'An account already uses ' . $email . '. Log in to check out with it.';
		}
		// A line for someone else makes their account on the return too.
		foreach ($this->items as $item) {
			$line_email = trim((string)($item[2]['email'] ?? ''));
			if ($line_email === '') {
				continue;
			}
			$line_account = User::GetByEmail($line_email);
			if ($line_account && $line_account->get('usr_delete_time')) {
				return $line_email . ': ' . User::CLOSED_ACCOUNT_MESSAGE;
			}
			if (!$line_account && ($refusal = self::new_account_email_refusal($line_email)) !== null) {
				return $refusal;
			}
		}
		return $this->supply_refusal() ?? $this->card_checkout_refusal();
	}

	/** How many of a product are in this cart. */
	private function quantity_of(Product $product): int {
		$count = 0;
		foreach ($this->items as $item) {
			if ((int)$item[1]->key === (int)$product->key) {
				$count += (int)$item[0];
			}
		}
		return $count;
	}

	/**
	 * Why something in this cart cannot be supplied, as the buyer-facing
	 * sentence, or null: more of a limited product than are left (others may
	 * have bought it since it was added), a code whose last use is gone, or a
	 * line its fulfillment provider refuses. What another checkout is paying for
	 * at this moment counts as gone (LimitedSupply). Asked wherever a payment
	 * step is about to start, never after money has moved.
	 */
	public function supply_refusal(): ?string {
		$asked = array();
		foreach ($this->items as $item) {
			$product = $item[1];
			if (isset($asked[(int)$product->key])) {
				continue;
			}
			$asked[(int)$product->key] = true;
			if ((int)$product->get('pro_max_purchase_count') <= 0) {
				continue;
			}
			$held = LimitedSupply::held_by_others('product:' . (int)$product->key);   // before the count
			$left = $product->number_left();
			$wanted = $this->quantity_of($product);
			if ($wanted <= $left - $held) {
				continue;
			}
			if ($wanted <= $left) {
				return LimitedSupply::held_sentence($product->get('pro_name'));
			}
			return $left <= 0
				? $product->get('pro_name') . ' is sold out. Remove it from your cart to continue.'
				: 'Only ' . $left . ' of ' . $product->get('pro_name') . ' left. Remove the others from your cart to continue.';
		}
		// One use left is enough for a cart of any size: a code for one use
		// takes its discount off every line it is for. Only its uses are asked
		// here, not its dates: a buyer back from their bank keeps the price they
		// were shown.
		foreach ($this->limited_coupons() as list($coupon)) {
			$held = LimitedSupply::held_by_others('coupon:' . (int)$coupon->key);   // before the count
			$left = $coupon->uses_left();
			if ($left < 1) {
				return 'The code ' . $coupon->get('ccd_code') . ' has been used up. Remove it from your cart to continue.';
			}
			if ($left - $held < 1) {
				return 'Someone else is using the last of the code ' . $coupon->get('ccd_code') . ' right now. Please try again in a minute.';
			}
		}
		return FulfillmentRegistry::cartRefusal($this);
	}

	/**
	 * The codes of this cart that may be used a limited number of times, each
	 * with how many of its lines the code is for: a use is written for each.
	 *
	 * @return array<int, array{0: CouponCode, 1: int}>
	 */
	private function limited_coupons(): array {
		$limited = array();
		foreach ($this->coupon_codes as $code) {
			$coupon = CouponCode::GetByColumn('ccd_code', $code);
			if (!$coupon || $coupon->uses_left() === null) {
				continue;
			}
			$lines = 0;
			foreach ($this->items as $item) {
				$lines += $coupon->is_for($item[1], $item[5]) ? 1 : 0;
			}
			if ($lines > 0) {
				$limited[] = array($coupon, $lines);
			}
		}
		return $limited;
	}

	/**
	 * What this cart takes that can run out, by name, and how many of each: a
	 * product sold in a limited number, the uses of a code that has a limit, and
	 * what its lines' providers name (an event's places). LimitedSupply holds
	 * these while the cart is paid for.
	 *
	 * @return array<string, int>
	 */
	public function limited_supplies(): array {
		$takes = FulfillmentRegistry::cartLimitedSupplies($this);
		foreach ($this->items as $item) {
			if ((int)$item[1]->get('pro_max_purchase_count') > 0) {
				$takes['product:' . (int)$item[1]->key] = $this->quantity_of($item[1]);
			}
		}
		foreach ($this->limited_coupons() as list($coupon, $lines)) {
			$takes['coupon:' . (int)$coupon->key] = $lines;
		}
		return $takes;
	}

	/**
	 * The products of this cart sold past their limit, and the codes that gave
	 * their discount past theirs, asked once its lines are written: a sentence
	 * each, for the operator. A hosted payment is paid after supply_refusal() was
	 * asked, and so is a plan confirmed at the buyer's bank, so one can be.
	 *
	 * @param string[] $codes_recorded the codes a use was written of for this order
	 * @return string[]
	 */
	public function sold_past_limit(array $codes_recorded): array {
		$over = array();
		foreach ($this->items as $item) {
			$limit = (int)$item[1]->get('pro_max_purchase_count');
			if ($limit > 0 && ($sold = (int)$item[1]->get_number_purchased()) > $limit) {
				$over[(int)$item[1]->key] = $item[1]->get('pro_name') . ' is over its limit: ' . $sold . ' sold, limit ' . $limit . '.';
			}
		}
		foreach ($this->limited_coupons() as list($coupon)) {
			// No use is written of a code that has none left.
			if ($coupon->uses_left() === 0 && !in_array((string)$coupon->get('ccd_code'), $codes_recorded, true)) {
				$over['coupon:' . $coupon->key] = 'The code ' . $coupon->get('ccd_code') . ' gave its discount here after its last use was gone (limit '
					. (int)$coupon->get('ccd_max_num_uses') . ').';
			}
		}
		return array_values($over);
	}

	/**
	 * Why no account could be made for this address, or null. A hosted payment
	 * makes the account when the buyer comes back, so an address the account
	 * would refuse has to be refused before the money is taken.
	 */
	private static function new_account_email_refusal(string $email): ?string {
		if (($refusal = User::email_too_long($email)) !== null) {
			return $refusal;
		}
		if (!LibraryFunctions::IsValidEmail($email)) {
			return 'We cannot send mail to ' . $email . '. Check the address for a typing mistake.';
		}
		return null;
	}

	/**
	 * Why the card form (stripe_regular) cannot take this cart, or null. It
	 * takes one subscription per checkout: each is a payment the buyer's bank
	 * may stop to confirm (3-D Secure), and a buyer who left between two would
	 * have paid for one with no order.
	 */
	public function card_checkout_refusal() {
		if (Globalvars::get_instance()->get_setting('checkout_type') === 'stripe_regular' && $this->get_num_recurring() > 1) {
			return 'Please check out one subscription at a time: remove the others from your cart and add them after this order.';
		}
		return null;
	}

	/**
	 * Check if PayPal is available for the current cart contents.
	 * PayPal cannot handle: mixed subscription + non-subscription items, or multiple subscriptions.
	 * This is checked at payment time, not at add-to-cart time, so Stripe users aren't restricted.
	 */
	public function is_paypal_available(){
		$num_recurring = $this->get_num_recurring();
		$num_non_recurring = $this->get_num_non_recurring();

		// PayPal can handle: all non-recurring, or exactly one subscription alone
		if ($num_recurring == 0) return true;
		if ($num_recurring == 1 && $num_non_recurring == 0) return true;
		return false;
	}

	/**
	 * Run $change, which adds, edits or takes out several lines, and keep all
	 * of it or none of it. Each line is refused on its own, so one can be
	 * refused after another went in: the cart is then put back as it was, with
	 * the coupon that was waiting to be used, and what was thrown goes on.
	 */
	public function all_or_nothing(callable $change): void {
		$was = get_object_vars($this);
		$coupon = $_SESSION[self::COUPON_PENDING_KEY] ?? null;
		try {
			$change();
		} catch (Throwable $e) {
			foreach ($was as $name => $value) {
				$this->$name = $value;
			}
			if ($coupon !== null) {
				$_SESSION[self::COUPON_PENDING_KEY] = $coupon;
			}
			$this->persist();
			throw $e;
		}
	}

	public function add_item($product, $form_data) {
		$settings = Globalvars::get_instance();
		$session = SessionControl::get_instance();

		$product_version = $product->get_product_versions(TRUE, $form_data['product_version']);

		// First lets validate we can add this item to the cart!
		// DO NOT ALLOW THE CART TO HOLD RECURRING AND NON RECURRING AT THE SAME time
		if(!$this->can_add_to_cart($product_version)){
			throw new ShoppingCartException(
					'Sorry, the cart may contain only one subscription, and it cannot be mixed with other items.  Remove the other items or the subscription or check out with those first. <a href="' . htmlspecialchars(StoreAddress::get('cart', 'cart'), ENT_QUOTES, 'UTF-8') . '">Return to the cart</a>');
		}

		// Ensure Stripe price ID exists if Stripe is enabled. A free one-time
		// item is never charged (a free order completes without a gateway), so
		// it needs no Stripe price and adds even where Stripe is not set up.
		$checkout_type = $settings->get_setting('checkout_type');
		$is_free_one_time = !$product_version->is_subscription()
			&& (int)round((float)$product->get_price($product_version, $form_data) * 100) === 0;
		if (($checkout_type == 'stripe_regular' || $checkout_type == 'stripe_checkout') && !$is_free_one_time) {
			$stripe_helper = new StripeHelper();
			try {
				$stripe_helper->get_or_create_price($product_version);
			} catch (Exception $e) {
				throw new ShoppingCartException('Unable to process this product: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
			}
		}
		
		
		$max_subscriptions = $settings->get_setting('max_subscriptions_per_user');

		
		//ENFORCE THE RESTRICTION OF MAXIMUM NUMBER OF SUBSCRIPTIONS PER USER
		//DO NOT CHECK IF THERE IS NO USER PASSED IN
		
		if($product_version->is_subscription() && $max_subscriptions){
			$num_subscriptions = 0;
			
			if($session->get_user_id()){
				//IF USER IS LOGGED IN
				$active_subscriptions = new MultiOrderItem(
				array('user_id' => $session->get_user_id(), 'is_active_subscription' => true), //SEARCH CRITERIA
				array('order_item_id' => 'DESC'),  // SORT, SORT DIRECTION
				15, //NUMBER PER PAGE
				NULL //OFFSET
				);
				$num_subscriptions = $active_subscriptions->count_all();	
			}
			else if($form_data['email'] && $user = User::GetByEmail($form_data['email'])){
				//IF USER IS NOT LOGGED IN
				$active_subscriptions = new MultiOrderItem(
				array('user_id' => $user->key, 'is_active_subscription' => true), //SEARCH CRITERIA
				array('order_item_id' => 'DESC'),  // SORT, SORT DIRECTION
				15, //NUMBER PER PAGE
				NULL //OFFSET
				);
				$num_subscriptions = $active_subscriptions->count_all();				
				
			}
			
		
			$num_subscriptions += $this->get_num_recurring();
			
			if($num_subscriptions >= $max_subscriptions){
				throw new ShoppingCartException(
					'Sorry, you can not have more than ' . $max_subscriptions . ' subscriptions.  Go back to the <a href="' . htmlspecialchars(StoreAddress::get('cart', 'cart'), ENT_QUOTES, 'UTF-8') . '">shopping cart</a> and remove a subscription to add another.');				
			}
		}

			
		// A product with a limited number: what is in this cart counts as gone.
		$left = $product->number_left();
		if ($left !== null && $this->quantity_of($product) >= $left) {
			throw new ShoppingCartException($left <= 0
				? 'This item is sold out.'
				: 'Only ' . $left . ' left, already in your cart. <a href="' . htmlspecialchars(StoreAddress::get('cart', 'cart'), ENT_QUOTES, 'UTF-8') . '">View your shopping cart</a>.');
		}

		$current_count = 0;
		if ($product->get('pro_max_cart_count')) {
			// Check to make sure we haven't gone over this item's maximum purchase count
			foreach($this->get_items() as $item) {
				list ($unused_id, $item_quantity, $item_product) = $item;
				if ($item_product->key == $product->key) {
					$current_count += $item_quantity;
				}
			}

			if ($current_count >= $product->get('pro_max_cart_count')) {
				throw new ShoppingCartException(
					'Sorry, you can not add this item to your cart more than ' . $product->get('pro_max_cart_count') 
					. (($product->get('pro_max_cart_count') == 1) ? ' time' : ' times') . '.  <a href="' . htmlspecialchars(StoreAddress::get('cart', 'cart'), ENT_QUOTES, 'UTF-8') . '">
					View your current shopping cart</a> for more details.');
			}
		}

		//OWN-ONCE PRODUCTS: refuse what would double-sell an ownership. Every
		//check is against the account the line is FOR — the recipient on a line
		//that carries an email, the signed-in buyer otherwise — matching who
		//the payment-time recorder credits, so an owner can still buy a gift.
		//Unknown identity passes; the charge-time guard is the authority.
		$ownership_tag = trim((string)$product->get('pro_ownership_tag'));
		//A product every purchase of which is one more is never refused for
		//being owned. One whose owner owns everything is still not sold
		//beside a product it covers.
		$ownership_repeats = Ownership::is_each_tag($ownership_tag);
		$ownership_covers_all = Ownership::covers_all($ownership_tag);
		if ($ownership_tag !== '' && !$product_version->is_subscription() && (!$ownership_repeats || $ownership_covers_all)) {
			$added_for = strtolower(trim((string)($form_data['email'] ?? '')));

			foreach($this->items as $existing_item) {
				$item_product = $existing_item[1];
				$item_data = $existing_item[2];
				$item_tag = trim((string)$item_product->get('pro_ownership_tag'));
				$item_repeats = Ownership::is_each_tag($item_tag);
				$item_covers_all = Ownership::covers_all($item_tag);
				if ($item_tag === '' || ($item_repeats && !$item_covers_all)) {
					continue;
				}
				//Two of a product every purchase of which is one more are
				//two licences, whatever else they cover.
				if ($ownership_repeats && $item_repeats) {
					continue;
				}
				//A line for a different recipient is a different ownership —
				//two gifts of the same thing to two people is a fine order.
				if (strtolower(trim((string)($item_data['email'] ?? ''))) !== $added_for) {
					continue;
				}
				if ($item_tag === $ownership_tag) {
					throw new ShoppingCartException(
						'"' . htmlspecialchars($product->get('pro_name')) . '" can only be owned once, and it is already in your cart. '
						. '<a href="' . htmlspecialchars(StoreAddress::get('cart', 'cart'), ENT_QUOTES, 'UTF-8') . '">View your shopping cart</a>.');
				}
				//A bundle covers every tag: buying one beside a product it
				//covers would sell the same ownership twice in one order.
				if ($item_covers_all || $ownership_covers_all) {
					throw new ShoppingCartException(
						'"' . htmlspecialchars($product->get('pro_name')) . '" and "' . htmlspecialchars($item_product->get('pro_name'))
						. '" cannot be bought together — one is a bundle that already covers the other. '
						. '<a href="' . htmlspecialchars(StoreAddress::get('cart', 'cart'), ENT_QUOTES, 'UTF-8') . '">View your shopping cart</a>.');
				}
			}

			if ($added_for !== '') {
				//A recipient email no account matches owns nothing yet.
				$ownership_user = User::GetByEmail($added_for);
				$ownership_user_id = $ownership_user ? $ownership_user->key : NULL;
			}
			else {
				$ownership_user_id = $session->get_user_id() ?: NULL;
			}

			if (!$ownership_repeats && $ownership_user_id && Ownership::user_owns($ownership_user_id, $ownership_tag)) {
				if ($ownership_user_id == $session->get_user_id()) {
					throw new ShoppingCartException(
						'You already own "' . htmlspecialchars($product->get('pro_name')) . '". '
						. '<a href="/profile#orders">See it in your purchases</a>.');
				}
				throw new ShoppingCartException(
					'"' . htmlspecialchars($product->get('pro_name')) . '" is already owned by '
					. htmlspecialchars($added_for) . ', and it can only be owned once.');
			}
		}

		if ($product->get('pro_prg_product_group_id')) {
			$product_group = new ProductGroup($product->get('pro_prg_product_group_id'), TRUE);
			$current_count = 0;
			if ($product_group->get('prg_max_items')) {
				foreach($this->get_items() as $item) {
					list ($unused_id, $item_quantity, $item_product) = $item;
					if ($item_product->get('pro_prg_product_group_id') == $product->get('pro_prg_product_group_id')) {
						$current_count += $item_quantity;
					}
				}
			}

			if ($product_group->get('prg_max_items') && $current_count >= $product_group->get('prg_max_items')) {
				throw new ShoppingCartException(htmlspecialchars((string)$product_group->get('prg_error'), ENT_QUOTES, 'UTF-8'));
			}
		}

		
		$price = $product->get_price($product_version, $form_data);


		//HANDLE COUPONS
		$discount = $product->total_coupon_discount($price, $product_version, $this->coupon_codes);

		// Include ProductVersion as 6th element for easy access in views
		$this->items[] = array(1,	$product,	$form_data, $price, $discount, $product_version);
		$this->filled_since_receipt = true;

		// Apply any pending marketing-campaign coupon captured via ?coupon= URL.
		// This lands the discount on the cart without the user having to type the code.
		self::apply_pending_coupon($this);

		// Record conversion event: visitor added an item to the shopping cart.
		require_once(PathHelper::getIncludePath('data/visitor_events_class.php'));
		$session->save_visitor_event(VisitorEvent::TYPE_CART_ADD);

		$this->persist();
	}

	/** @return int|string 1 when the code is on the cart, else why it is not */
	public function add_coupon($coupon_code){
		$coupon = self::try_code((string)$coupon_code);
		if (is_string($coupon)) {
			return $coupon;
		}
		// A code that takes nothing off any line here is not taken as
		// applied: the cart would show it beside an unchanged total.
		if (count($this->items) > 0 && !$this->coupon_applies_here((string)$coupon->get('ccd_code'))) {
			return 'That code does not apply to anything in your cart.';
		}
		$this->coupon_codes[] = $coupon->get('ccd_code');
		$this->coupon_codes = array_unique($this->coupon_codes);
		$this->update_items_for_coupon();
		$this->persist();
		return 1;
	}

	/** Wrong codes one network may try, in how many seconds. */
	const WRONG_CODES = array(20, 900);
	const TOO_MANY_CODES = 'Too many coupon codes were tried from here. Please wait a few minutes and try again.';

	/**
	 * A code a visitor brought, typed or in a link. Wrong ones count against
	 * the visitor's network, and once there are too many no code is looked up,
	 * so codes cannot be found by trying them.
	 *
	 * @return CouponCode|string the code, or why it is not taken
	 */
	private static function try_code(string $typed) {
		list($wrong, $seconds) = self::WRONG_CODES;
		if (!RequestLogger::check_attempt_limit('coupon_code', $wrong, $seconds, false)) {
			return self::TOO_MANY_CODES;
		}
		$coupon = CouponCode::GetByColumn('ccd_code', trim(strtolower($typed)));
		if ($coupon && $coupon->is_valid()) {
			return $coupon;
		}
		RequestLogger::log('coupon_code', 'wrong_code', false);
		return $coupon ? 'Coupon code not valid.' : 'Coupon code not found.';
	}

	/** People free orders from one network may reach, in how many seconds. */
	const FREE_ORDER_PEOPLE = array(20, 900);

	/**
	 * Why this cart is not taken as a free order now, or null. Placing one costs
	 * nothing, and it makes an account for, and mails, whatever addresses are
	 * typed into it. So each address counts against the network it comes from,
	 * except $own_email, the signed-in buyer's own once they have proven it: a
	 * member ordering for themselves counts nothing.
	 */
	public function free_order_refusal(string $own_email): ?string {
		$people = array_diff($this->people(), array(strtolower(trim($own_email))));
		if (!$people) {
			return null;
		}
		list($most, $seconds) = self::FREE_ORDER_PEOPLE;
		if (RequestLogger::attempt_limit_state('free_order', $most, $seconds)['count'] + count($people) > $most) {
			return 'Free orders from one network can be for ' . $most . ' people in ' . intdiv($seconds, 60)
				. ' minutes. Order for fewer people, or try again in a few minutes.';
		}
		foreach ($people as $person) {
			RequestLogger::log('free_order', 'person');
		}
		return null;
	}

	/** The addresses this cart is for, each once: who pays, and who each line is for. */
	private function people(): array {
		$people = array(strtolower(trim((string)($this->billing_user['billing_email'] ?? ''))));
		foreach ($this->items as $cart_item) {
			$people[] = strtolower(trim((string)($cart_item[2]['email'] ?? '')));
		}
		return array_diff(array_unique($people), array(''));
	}

	/** Accounts one network's checkouts may make without paying, in how many seconds. */
	const UNPAID_ACCOUNTS = array(50, 3600);

	/**
	 * Why this cart is not taken to a card payment now, or null. The accounts it
	 * needs are made before the card is charged, so a card that is declined
	 * leaves them, and anyone can type anyone's address. Each account counts
	 * against the network until an order it is part of is paid for; a second try
	 * finds the accounts of the first and makes none.
	 */
	public function unpaid_account_refusal(): ?string {
		return self::unpaid_accounts_refusal(count(array_filter($this->people(),
			function (string $email) { return !User::GetByEmail($email); })));
	}

	/**
	 * The same for $new accounts about to be made. Asked for the whole cart
	 * first, and again for each account as it is made, because another checkout
	 * may be making its own meanwhile. One checkout alone is never stopped part
	 * way: its people only move from new to counted.
	 */
	public static function unpaid_accounts_refusal(int $new): ?string {
		list($most, $seconds) = self::UNPAID_ACCOUNTS;
		$counted = $new ? RequestLogger::attempt_limit_state('unpaid_account', $most, $seconds, false)['count'] : 0;
		if ($counted + $new <= $most) {
			return null;
		}
		return $counted >= $most
			? 'Too many orders from your network are waiting to be paid for. Try again later. You have not been charged.'
			: 'Orders from one network can be for ' . $most . ' new people in ' . intdiv($seconds, 60)
				. ' minutes until they are paid for. Order for fewer people, or try again later. You have not been charged.';
	}

	/** A checkout made this account and has not been paid for. */
	public static function count_unpaid_account(User $user): void {
		RequestLogger::log('unpaid_account', 'made', false, array('key' => 'account:' . $user->key));
	}

	/** An order for these people went through: their accounts count no more. Best effort: a paid order never waits on a count. */
	public static function accounts_paid_for(array $users): void {
		try {
			foreach ($users as $user) {
				foreach (new MultiRequestLog(array('feature' => 'unpaid_account', 'was_success' => false, 'rql_key' => 'account:' . $user->key)) as $row) {
					$row->set('rql_was_success', true);
					$row->save();
				}
			}
		}
		catch (Throwable $e) {
			error_log('The accounts of a paid order still count as not paid for: ' . $e->getMessage());
		}
	}

	/** Is this code one any line in the cart accepts (global, or tied to the line's product)? */
	private function coupon_applies_here(string $code): bool {
		foreach ($this->items as $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			foreach ($product->get_valid_coupons($product_version) as $coupon) {
				if ((string)$coupon->get('ccd_code') === $code) {
					return true;
				}
			}
		}
		return false;
	}

	public function remove_coupon($coupon_code){
		$key = array_search(trim((string)$coupon_code), $this->coupon_codes);
		if ($key === false) {
			// Not in the cart, or taken out already (the button pressed twice).
			return;
		}
		unset($this->coupon_codes[$key]);
		$this->update_items_for_coupon();

		//IF THERE ARE NONE LEFT, CLEAR THE BILLING USER
		if(count($this->coupon_codes) == 0){
			$this->billing_user = NULL;
		}
		$this->persist();
	}
	
	public function billing_user_prefill_from_items(){
		// Use the first cart item that carries a full email/name set —
		// previously this returned false on the first item every time.
		foreach($this->items as $key => $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			if(!empty($data['email'])){
				$this->billing_user['billing_first_name'] = isset($data['full_name_first']) ? $data['full_name_first'] : '';
				$this->billing_user['billing_last_name'] = isset($data['full_name_last']) ? $data['full_name_last'] : '';
				$this->billing_user['billing_email'] = strtolower(trim($data['email']));
				$this->persist();
				return true;
			}
		}
		return false;
	}
	
	public function is_billing_user_complete(){
		// Guests and logged-in users share the same gate now: name + email.
		// Password is auto-generated by User::CreateNew when omitted, and
		// terms consent is communicated via implicit-consent copy on the
		// action button rather than a separate checkbox.
		if(is_array($this->billing_user)
			&& !empty($this->billing_user['billing_first_name'])
			&& !empty($this->billing_user['billing_last_name'])
			&& !empty($this->billing_user['billing_email'])){
			return 1;
		}
		return 0;
	}
	
	public function determine_billing_user($data, $clear_first){
		if($clear_first){
			$this->billing_user = NULL;
		}
		
		if(!empty($data['billing_email'])){
				$this->billing_user['billing_first_name'] = $data['billing_first_name'];
				$this->billing_user['billing_last_name'] = $data['billing_last_name'];
				$this->billing_user['billing_email'] = strtolower(trim($data['billing_email']));
		}
		else if(!empty($data['existing_billing_email'])){
			//IF THE USER TYPED IN A NEW BILLING USER
			if($data['existing_billing_email'] == 'A different person'){
				$this->billing_user['billing_first_name'] = $data['billing_first_name'];
				$this->billing_user['billing_last_name'] = $data['billing_last_name'];
				$this->billing_user['billing_email'] = strtolower(trim($data['billing_email']));
			}
		}

		if(!$this->is_billing_user_complete()){
			$this->billing_user_prefill_from_items();
		}

		$this->persist();
	}

	public function update_items_for_coupon(){

		foreach($this->items as $key => $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			$price = $product->get_price($product_version, $data);

			$discount = $product->total_coupon_discount($price, $product_version, $this->coupon_codes);

			$this->items[$key][4] = $discount;
		}
		$this->persist();
	}

	public function count_items() {
		return count($this->items);
	}

	public function get_items() {
		$item_array = array();
		foreach($this->items as $key => $cart_item) {
			$item_array[] = array($key, $cart_item[0], $cart_item[1]);
		}
		return $item_array;
	}
	
	public function get_items_generic() {
		$item_array = array();
		foreach($this->items as $key => $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			$item_array[] = array($key, $quantity, (array)$product, (array)$data);
		}
		return $item_array;
	}	

	/**
	 * The headings the cart's lines put above the cart and checkout pages
	 * (AbstractProductRequirement::purchase_path_heading), one per requirement
	 * class: two lines of one product show its heading once, even when the
	 * heading's markup differs between calls (styles emitted only the first time).
	 */
	public function purchase_path_headings(): array {
		$headings = array();
		foreach ($this->items as $cart_item) {
			list($quantity, $product, $data) = $cart_item;
			foreach ($product->get_product_requirements() as $requirement) {
				$class = get_class($requirement);
				if (isset($headings[$class])) {
					continue;
				}
				$html = $requirement->purchase_path_heading((array)$data, $product);
				if ($html !== '') {
					$headings[$class] = $html;
				}
			}
		}
		return array_values($headings);
	}

	public function get_detailed_items() {
		$detailed_items = array();
		foreach ($this->items as $key => $cart_item) {
			list($quantity, $product, $data, $price, $discount, $product_version) = $cart_item;
			$name = $product->get('pro_name') . ' - ' . $product_version->get('prv_version_name');
			
			$detailed_items[] = array(
				'id' => $key,
				'name' => $name,
				'price' => $price,
				'discount' => $discount,
				'quantity' => $quantity,
				'total' => $quantity * $price,
				'recurring' => $product_version->is_subscription(),
				'trial_period_days' => $product_version->get('prv_trial_period_days'),
				'product_version' => $product_version,
			);
		}
		return $detailed_items;
	}
	

	public function get_total() {
		$total_price = 0;
		foreach($this->get_detailed_items() as $cart_item) {
			$this_item_price = $cart_item['total'] -  $cart_item['discount'];
			$total_price += $this_item_price;
		}
		return $total_price;
	}
	
	public function get_recurring_total() {
		$total_price = 0;
		foreach($this->get_detailed_items() as $cart_item) {
			if($cart_item['recurring']){
				$this_item_price = $cart_item['total'] -  $cart_item['discount'];
				$total_price += $this_item_price;
			}
		}
		return $total_price;
	}
	
	public function get_non_recurring_total() {
		$total_price = 0;
		foreach($this->get_detailed_items() as $cart_item) {
			if(!$cart_item['recurring']){
				$this_item_price = $cart_item['total'] -  $cart_item['discount'];
				$total_price += $this_item_price;
			}
		}
		return $total_price;
	}
	
	public function get_num_recurring() {
		$num_recurring = 0;
		foreach($this->get_detailed_items() as $cart_item) {
			if($cart_item['recurring']){
				$num_recurring++;
			}
		}
		return $num_recurring;
	}
	
	public function get_num_non_recurring() {
		$num_non_recurring = 0;
		foreach($this->get_detailed_items() as $cart_item) {
			if(!$cart_item['recurring']){
				$num_non_recurring++;
			}
		}
		return $num_non_recurring;
	}

	public function remove_item($item_id) {
		foreach($this->items as $key => $cart_item) {
			if ($key === $item_id) {
				unset($this->items[$key]);
				$this->persist();
				return TRUE;
			}
		}
		return FALSE;
	}

	/**
	 * Remove a line and the companion lines it brought with it.
	 *
	 * A product's requirements may add lines of their own to the cart, priced
	 * from the buyer's answers (a registered domain's first year, a licence
	 * bought with a site). They exist only because of the line that brought
	 * them: left behind when it is removed, they are a charge for something
	 * the buyer just took out. They are found the way an edit finds them, by
	 * asking the requirements again what this line's answers contribute
	 * (extra_cart_lines() is deterministic) and matching product and data, so
	 * another line's identical companion is never touched. Removing a
	 * companion line on its own stays an ordinary removal.
	 */
	public function remove_item_with_companions($item_id) {
		if (!isset($this->items[$item_id])) {
			return FALSE;
		}
		$item = $this->items[$item_id];
		$product = $item[1];
		$data = (array)$item[2];
		$companions = array();
		try {
			foreach ($product->get_product_requirements() as $requirement) {
				foreach ($requirement->extra_cart_lines($data, $product) as $line) {
					if ((int)($line['product_id'] ?? 0) > 0) {
						$companions[] = $line;
					}
				}
			}
		} catch (Throwable $e) {
			// The line itself still goes; what it brought is said in the log.
			error_log('ShoppingCart: companion lines of cart item ' . $item_id . ' could not be read: ' . $e->getMessage());
			$companions = array();
		}
		unset($this->items[$item_id]);
		foreach ($companions as $line) {
			foreach ($this->items as $key => $cart_item) {
				if ((int)$cart_item[1]->key !== (int)$line['product_id']) {
					continue;
				}
				$matches = true;
				foreach ((array)($line['form_data'] ?? array()) as $name => $value) {
					if (!array_key_exists($name, (array)$cart_item[2]) || $cart_item[2][$name] != $value) {
						$matches = false;
						break;
					}
				}
				if ($matches) {
					unset($this->items[$key]);
					break;
				}
			}
		}
		$this->persist();
		return TRUE;
	}

	public function update_item($item_index, $form_data) {
		if (!isset($this->items[$item_index])) {
			return FALSE;
		}
		list($quantity, $product, $old_data, $price, $discount, $product_version) = $this->items[$item_index];

		$new_product_version = $product->get_product_versions(TRUE, $form_data['product_version']);
		$price = $product->get_price($new_product_version, $form_data);
		$discount = $product->total_coupon_discount($price, $new_product_version, $this->coupon_codes);

		$this->items[$item_index] = array($quantity, $product, $form_data, $price, $discount, $new_product_version);
		$this->persist();
		return TRUE;
	}

	public function get_item($item_index) {
		if (!isset($this->items[$item_index])) {
			return NULL;
		}
		return $this->items[$item_index];
	}

	public function get_hash() {
		// Return a hash of this shopping cart, so between pages we can compare and make
		// sure the contents of the cart haven't been changed. Made of each line's plain
		// data, never the product objects: those can gather state as a page uses them,
		// and the next request's are fresh. The version's price now is part of it, so a
		// price changed since the page was shown counts as a change.
		$lines = array();
		foreach($this->to_session_data()['items'] as $key => $line) {
			$version = $this->items[$key][5];
			$lines[] = array($line, $version ? (string)$version->get('prv_version_price') : null,
				$version ? (string)$version->get('prv_price_type') : null);
		}
		return md5(serialize($lines));
	}

	/**
	 * Freeze what a gateway payment is being created for, keyed by the
	 * gateway's reference (a Stripe Checkout session id, or the token a PayPal
	 * order or subscription carries as its custom_id), as a GatewayPaymentRecord.
	 *
	 * The gateway's return or webhook comes back later, and the cart may have
	 * changed in between (another tab, another billing email): the completion
	 * makes the order from this record, never from the live cart. It holds the
	 * cart's plain data (items, prices, coupons, billing details) and who was
	 * signed in when the payment was started. It is written by the checkout's
	 * own POST (the hosted page's start, the PayPal button's record action),
	 * never by a page view.
	 */
	public function record_payment(string $ref, string $gateway, array $extra = array()) {
		$record = $this->to_session_data();
		unset($record['last_receipt'], $record['filled_since_receipt']);
		$session_user = SessionControl::get_instance()->get_user_id();
		$record['gateway'] = $gateway;
		$record['payer_user_id'] = $session_user ? (int)$session_user : null;
		$record['recorded_time'] = time();
		$record['total'] = $this->get_total();
		$record = array_merge($record, $extra);

		GatewayPaymentRecord::prune();
		$row = GatewayPaymentRecord::GetByRef($ref) ?: new GatewayPaymentRecord(NULL);
		$row->set('gpr_ref', $ref);
		$row->set('gpr_gateway', $gateway);
		$row->set('gpr_record', json_encode($record));
		$row->set('gpr_session_hash', GatewayPaymentRecord::current_session_hash() ?: null);
		$row->set('gpr_state', GatewayPaymentRecord::STATE_OPEN);
		$row->save();
		return $row;
	}

	/**
	 * What a cart's lines are, from its session data's items: each line's
	 * product, version, quantity and form data, in order. Two carts with the
	 * same lines answer the same, however the product rows have changed since.
	 */
	public static function lines_of(array $session_items): array {
		$lines = array();
		foreach ($session_items as $item) {
			$lines[] = array(
				(int)($item['product_id'] ?? 0),
				(int)($item['version_id'] ?? 0),
				(int)($item['quantity'] ?? 0),
				$item['form_data'] ?? array(),
			);
		}
		return $lines;
	}

	/** Whether this cart still holds exactly the lines a record_payment() record was made for. */
	public function holds_lines_of(array $record): bool {
		$session_data = $this->to_session_data();
		return self::lines_of($session_data['items']) === self::lines_of((array)($record['items'] ?? array()));
	}

	/**
	 * The record_payment() record for this gateway reference, while it can
	 * still be completed, or null. The array carries the row as 'row'.
	 */
	public static function recorded_payment(string $ref) {
		$row = GatewayPaymentRecord::GetByRef($ref);
		if (!$row || !$row->is_open()) {
			return null;
		}
		$record = $row->data();
		$record['row'] = $row;
		return $record;
	}

	/**
	 * A payment's record is spent: completed into $order_id, or refused after
	 * payment. $keep is added to the record for a later visit: a completed
	 * one's 'receipts' (for a browser that comes back after the webhook
	 * completed it), a refused one's 'refused_message'.
	 */
	public static function forget_payment(string $ref, $order_id = null, bool $refused = false, array $keep = array()) {
		$row = GatewayPaymentRecord::GetByRef($ref);
		if (!$row) {
			return;
		}
		if ($keep) {
			$row->set('gpr_record', json_encode(array_merge($row->data(), $keep)));
		}
		$row->set('gpr_state', $refused ? GatewayPaymentRecord::STATE_REFUSED : GatewayPaymentRecord::STATE_COMPLETED);
		if ($order_id) {
			$row->set('gpr_ord_order_id', (int)$order_id);
		}
		$row->save();
	}

	/** The receipt of what this cart just paid for. */
	public function set_receipt(array $receipts): void {
		$this->last_receipt = $receipts;
		$this->filled_since_receipt = false;
	}

	public function clear_cart() {
		$this->items = array();
		$this->item_id = 0;
		$this->coupon_codes = array();
		$this->billing_user = array();
		// Allow a fresh CHECKOUT_START event when the visitor starts a new cart
		unset($_SESSION['checkout_started']);
		$this->persist();
	}

}

?>
