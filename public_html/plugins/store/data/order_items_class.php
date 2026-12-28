<?php

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('includes/EmailTemplateRenderer.php'));
require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));

require_once(PathHelper::getIncludePath('data/users_addrs_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/order_item_requirements_class.php'));
require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));

class OrderItemException extends SystemBaseException {}

/**
 * OrderItem - one line of an order; a subscription line carries its billing state.
 *
 * @version 1.33 - a buyer's answers are marked for the AI as theirs
 * @version 1.32 - a refund and what it takes back are one write (record_refund()); two refunds sent at once are judged one after the other
 * @version 1.31 - a subscription PayPal suspended is listed with those its buyer can cancel (with_suspended), never as
 *                cancelled (subscription_is_cancelled())
 * @version 1.30 - refund_payment(): the whole current payment of a subscription that is over going back is announced
 *                (subscription.refunded)
 * @version 1.29 - a refund of the whole price ends what the line's fulfilment provider gave (FulfillmentTakesBack), unless
 *                the admin who refunds says not to; a refund made here tells the buyer once (RefundEmail)
 * @version 1.28 - a subscription PayPal suspended is over while that lasts, and gets its plan back when PayPal says it
 *                runs again (is_suspended()); is_past_paid_date: lines that run on past the day they were paid to
 * @version 1.27 - a refund counts what the charge lost to chargebacks as gone back (B598)
 * @version 1.26 - a line settled for a refund its order alone records carries its whole price as its own refund, so a
 *                later refund event does not take back what a person restored (refund_unsettled()); a line that was
 *                never paid does not share in an order's refund
 * @version 1.25 - settle_refund(): what a line bought goes with its whole price, for a refund made here and one made in
 *                Stripe's dashboard alike
 * @version 1.24 - a tier bought once goes with the refund of its whole price (TierBilling::handleRefund())
 * @version 1.23 - subscription.cancelled is sent once for an ending, by whichever save ends the line (save_ended(),
 *                tell_ended()), a cancel made here included; the state a save replaces is read under a row lock
 * @version 1.22 - subscription_price_label() is plain text in the site's currency; a page escapes it once
 * @version 1.21 - save_checked_state(): a check that is first to find a charge failed sends subscription.payment_failed
 *                and the buyer's email; one that is first to find a subscription over sends subscription.cancelled and
 *                the ended email of a line that grants no tier; a plan line a tier change replaced is not cancelled from
 *                here (its subscription pays for the newer plan); a PayPal line is never asked about at Stripe
 * @version 1.20 - save_provider_state(): a line whose failed charge was paid sends subscription.payment_recovered once,
 *                whichever of the provider's events or checks writes it first; save_checked_state(): a check that finds
 *                a plan over settles the member's tier, as a cancel at PayPal does; option is_lapsed_subscription; a
 *                subscription bought for nothing (is_free_subscription()) can be cancelled and is never looked up at Stripe
 * @version 1.19 - a sale drops the kept copies of the product pages (kept_page_roots)
 * @version 1.18 - a test-mode order's subscription is cancelled and resumed at the provider's test account, whatever
 *                side the request is on; what the provider throws at a cancel is said, not a raw error
 * @version 1.17 - get_data() returns what was recorded as text; it no longer escapes, and its callers escape on output
 * @version 1.16 - buyer_notes(): the answers a buyer gave, as text, for the order lists
 * @version 1.15 - odi_receipted_invoice_id and odi_renewal_reminded_for are gone: the receipt and the reminder are
 *                send-once emails on the outbox (specs/email_outbox.md)
 * @version 1.14 - odi_receipted_invoice_id, odi_renewal_reminded_for: what SubscriptionEmails has sent for the line;
 *                a Stripe cancel writes the subscription's new state to every line it pays for, not only the one cancelled
 * @version 1.13 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.12 - a line refunded in full revokes the ownerships it granted (revoke_ownerships(); walkthrough Q35)
 * @version 1.11 - refund_in_full(): all that is left of a line's payment, and its subscription cancelled
 * @version 1.10 - subscription_state_words(), subscription_payment_failed(): a subscription's state in a buyer's words
 * @version 1.9 - the order_date_after filter's value is quoted, never joined into the condition
 * @version 1.8 - cancel_notice() (the provider's words on what a cancel does), can_resume() and
 *                resume_subscription_order_item() (take back a cancel at period end) (hosting_after_purchase S2, S4)
 * @version 1.7 - buyer_label(): the product and the site a line is for, as its buyer names it
 * @version 1.6 - option grants_tier: only lines whose product grants a subscription tier (hosting_paid_launch B10)
 * @version 1.5 - odi_product_info unserializes only Address and stdClass objects, the two the checkout
 *                stores; any other class comes back incomplete (v1_key_retirement C2)
 * @version 1.4 - refund_payment(): a line is refunded from the payment that paid it (a subscription's own
 *                latest invoice, or the order's charge), capped per line, and can cancel a subscription with it
 * @version 1.3 - a cancel notice goes to each address on subscription_notification_emails whether or not it is a
 *                user's: one that was not stopped the cancel page with a 500 after the provider had cancelled
 * @version 1.2 - cancel_subscription_by_system(): the same provider cancel for a scheduled task acting on the
 *                plane's own decision, with no signed-in user to check and no store emails
 * @version 1.1 - cancel_subscription_order_item() cancels with the provider that bills the subscription
 *                (Stripe or PayPal) and refuses an app-store one with where the buyer cancels it
 *                (subscription_cancel_blocker()); it called Stripe for every provider
 */

class OrderItem extends SystemBase {	public static $prefix = 'odi';

	public static $tablename = 'odi_order_items';
	public static $access_class = 'personal';
	public static $pkey_column = 'odi_order_item_id';

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Line items within the user\'s orders.';
	public static $ai_excluded_fields = [];
	public static $ai_untrusted_fields = ['odi_comment', 'odi_product_info'];

	protected static $foreign_key_actions = [
		'odi_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'odi_pro_product_id' => ['action' => 'prevent', 'message' => 'Cannot delete product - order items exist'],
		'odi_evr_event_registrant_id' => ['action' => 'prevent', 'message' => 'Cannot delete event registration - order items exist'],
		'odi_ord_order_id' => ['action' => 'permanent_delete'],
		'odi_prv_product_version_id' => ['action' => 'prevent', 'message' => 'this product version has been ordered - order items reference it']
	];

	public const STATUS_UNPAID = 1;
	public const STATUS_PAID = 2;
	public const STATUS_ERROR = 3;

	/** Set when this object's subscription is cancelled here: whoever cancels tells the buyer, so no ended email goes. It decides nothing else. */
	private bool $cancelled_here = false;

	/** Subscription states that mean it is over; PayPal's suspended only for as long as it lasts (is_suspended()). */
	public const ENDED_STATES = array('canceled', 'cancelled', 'expired', 'incomplete_expired', 'suspended');

	/** Subscription states that are paid up. */
	public const PAID_STATES = array('active', 'trialing');

	/** States a failed charge leaves a subscription in: Stripe's, an app store's grace period, PayPal's suspended. */
	public const UNPAID_STATES = array('past_due', 'unpaid', 'incomplete', 'grace_period', 'suspended');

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
	public static $field_specifications = array(
	    'odi_order_item_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'odi_ord_order_id' => array('type'=>'int4', 'required'=>true),
	    'odi_pro_product_id' => array('type'=>'int4', 'required'=>true),
	    'odi_prv_product_version_id' => array('type'=>'int4'),
	    'odi_product_info' => array('type'=>'text'),
	    'odi_price' => array('type'=>'numeric(10,2)'),
	    'odi_status' => array('type'=>'int2'),
	    'odi_status_change_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'odi_usr_user_id' => array('type'=>'int4'),
	    'odi_evr_event_registrant_id' => array('type'=>'int4'),
	    'odi_comment' => array('type'=>'varchar(255)'),
	    'odi_stripe_subscription_id' => array('type'=>'varchar(255)'),
	    'odi_is_subscription' => array('type'=>'bool'),
	    'odi_subscription_cancelled_time' => array('type'=>'timestamp(6)'),
	    'odi_refund_amount' => array('type'=>'numeric(10,2)'),
	    'odi_refund_note' => array('type'=>'varchar(255)'),
	    'odi_refund_time' => array('type'=>'timestamp(6)'),
	    'odi_stripe_foreign_invoice_id' => array('type'=>'varchar(64)'),
	    'odi_subscription_status' => array('type'=>'varchar(64)'),
	    'odi_subscription_period_end' => array('type'=>'timestamp(6)'),
	    'odi_subscription_cancel_at_period_end' => array('type'=>'bool', 'default'=>false),
	    'odi_paypal_subscription_id' => array('type'=>'varchar(64)'),
	    'odi_payment_source' => array('type'=>'varchar(20)'),
	    'odi_app_store_original_transaction_id' => array('type'=>'varchar(64)'),
	    'odi_play_purchase_token' => array('access_class' => 'restricted', 'type'=>'varchar(255)'),
	    'odi_store_environment' => array('type'=>'varchar(20)'),
	);

	/** A sale has no page of its own: whether a product is sold out stands on the product's. */
	public function kept_page_roots(): array {
		return self::area_roots('store', 'products');
	}

function get_order() {
		$order = new Order($this->get('odi_ord_order_id'), TRUE);
		return $order;
	}

	/**
	 * The billing system this item is paid through: 'stripe', 'paypal',
	 * 'app_store', 'play_store', or 'none'. Reads the stored
	 * odi_payment_source when set; derives from the provider-ID columns for
	 * rows written before the field existed.
	 */
	public function get_payment_source() {
		if ($this->get('odi_payment_source')) {
			return $this->get('odi_payment_source');
		}
		if ($this->get('odi_stripe_subscription_id')) {
			return 'stripe';
		}
		if ($this->get('odi_paypal_subscription_id')) {
			return 'paypal';
		}
		if ($this->get('odi_app_store_original_transaction_id')) {
			return 'app_store';
		}
		if ($this->get('odi_play_purchase_token')) {
			return 'play_store';
		}
		return 'none';
	}
	
	/**
	 * What was recorded about the line when it was bought (its requirement
	 * answers, a comment), as text: a caller escapes what it prints.
	 */
	function get_data() {
		$data = unserialize(base64_decode((string)$this->get('odi_product_info')), ['allowed_classes' => array('Address', 'stdClass')]);
		// An item bought without product info (a subscription renewal, an app
		// store purchase) has none to show.
		return is_array($data) ? $data : array();
	}
	
	//THIS WILL RETURN THE DATA STORED IN THE DATABASE FOR THIS ORDER ITEM
	function get_all_data() {
		
		$order_requirements = new MultiOrderItemRequirement(
			array('order_item_id'=>$this->key),
			NULL,
			NULL,
			NULL);
		$numrecords = $order_requirements->count_all();
		$order_requirements->load();		
		
		return $order_requirements;
	}	
	
	function save_cart_data($data_items){
		
		if(empty($data_items)){
			return true;
		}
		
		foreach ($data_items as $name=>$info){
			
			$order_item_requirement = new OrderItemRequirement(NULL);
			$order_item_requirement->set('oir_odi_order_item_id', $this->key);
			
			if(is_array($info)){
				$order_item_requirement->set('oir_label', $info['question']);
				$order_item_requirement->set('oir_answer', $info['answer']);
				
				if(isset($info['question_id'])){
					$order_item_requirement->set('oir_qst_question_id', $info['question_id']);
				}
		
				if(isset($info['requirement_id'])){
					$order_item_requirement->set('oir_prq_product_requirement_id', $info['requirement_id']);
				}	
			}
			else if(is_object($info)){
				$order_item_requirement->set('oir_label', $name);
				$order_item_requirement->set('oir_answer', $info->get_address_string(' '));
			}		
			else{
				$order_item_requirement->set('oir_label', $name);
				$order_item_requirement->set('oir_answer', $info);
			}

			$order_item_requirement->prepare();
			$order_item_requirement->save();
			
		}
		return true;
	}

	function get_raw_data() {
		return unserialize(base64_decode((string)$this->get('odi_product_info')), ['allowed_classes' => array('Address', 'stdClass')]);
	}

	/**
	 * What the buyer answered at the cart, as "Question: answer" text (not escaped; the caller
	 * escapes). Bookkeeping answers (marked internal) and blank ones are left out.
	 *
	 * @return string[]
	 */
	function buyer_notes(): array {
		$notes = array();
		foreach ((array)$this->get_raw_data() as $value) {
			if (is_array($value) && isset($value['question'], $value['answer']) && empty($value['internal'])
					&& !is_array($value['answer']) && trim((string)$value['answer']) !== '') {
				$notes[] = $value['question'] . ': ' . $value['answer'];
			}
		}
		return $notes;
	}

	/**
	 * What this line is, as its buyer would name it: the product, and the
	 * line's first answer a buyer reads (the site, for a per-site product),
	 * "Managed hosting — example.com". Bookkeeping answers are marked internal,
	 * and a bare number is an id an older line stored unmarked; both are
	 * skipped. '' when the product is gone.
	 */
	function buyer_label(): string {
		$product = new Product((int)$this->get('odi_pro_product_id'), TRUE);
		$name = $product->key ? trim((string)$product->get('pro_name')) : '';
		if ($name === '') {
			return '';
		}
		foreach ((array)$this->get_raw_data() as $answer) {
			if (is_array($answer) && empty($answer['internal'])
					&& trim((string)($answer['answer'] ?? '')) !== ''
					&& !ctype_digit(trim((string)$answer['answer']))) {
				return $name . ' — ' . trim((string)$answer['answer']);
			}
		}
		return $name;
	}

	function get_product_version($product_id){
		
		if($this->get('odi_prv_product_version_id')){
			$product_version = new ProductVersion($this->get('odi_prv_product_version_id'), TRUE);
			if(!$product_version->get('prv_status')){
				return false;
			}
			else{
				return $product_version;
			}
		}
		else{
			return FALSE;
		}
		
	}
	
	/**
	 * A subscription's state in a buyer's words, never the payment
	 * provider's code for it ('past_due').
	 */
	public function subscription_state_words(): string {
		$words = array(
			'active'             => 'Active',
			'trialing'           => 'Trial',
			'past_due'           => 'Payment failed. Update your payment method to keep it.',
			'unpaid'             => 'Payment failed. Update your payment method to keep it.',
			'incomplete'         => 'Payment not completed',
			'incomplete_expired' => 'Payment not completed',
			'canceled'           => 'Cancelled',
			'paused'             => 'Paused',
			'suspended'          => 'Suspended by PayPal after a failed payment. PayPal can start it again and charge you, unless you cancel it.',
		);
		$status = strtolower(trim((string)$this->get('odi_subscription_status')));
		return $status === '' ? 'Active' : ($words[$status] ?? ucfirst(str_replace('_', ' ', $status)));
	}

	/** Is the last charge for this subscription unpaid? */
	public function subscription_payment_failed(): bool {
		return in_array(strtolower(trim((string)$this->get('odi_subscription_status'))), array('past_due', 'unpaid'), true);
	}

	/**
	 * Why this subscription cannot be cancelled from this site, or null when it can.
	 *
	 * A subscription bought in an app store is the buyer's to cancel there: the
	 * merchant has no cancel for Apple's, and none is built for Google Play's.
	 * One bought for nothing just ends here; one that costs something with no
	 * payment provider on record may be billed somewhere we cannot reach.
	 */
	public function subscription_cancel_blocker() {
		if ($this->is_free_subscription()) {
			return null;
		}
		switch ($this->get_payment_source()) {
			case 'stripe':
			case 'paypal':
				return null;
			case 'app_store':
				return 'Bought through the App Store: cancel it in your Apple ID\'s subscription settings.';
			case 'play_store':
				return 'Bought through Google Play: cancel it in the Play Store\'s subscriptions.';
			default:
				return 'This subscription is not linked to a payment provider. Please contact support.';
		}
	}

	/**
	 * Is this a subscription bought for nothing (a coupon took the whole
	 * price)? No payment provider knows it, so it has no renewal and no end
	 * date: it runs until it is cancelled.
	 */
	public function is_free_subscription(): bool {
		return (bool)$this->get('odi_is_subscription') && $this->get_payment_source() === 'none'
			&& $this->get('odi_price') !== null && round((float)$this->get('odi_price'), 2) <= 0;
	}

	/**
	 * Tell each address on subscription_notification_emails that this
	 * subscription was cancelled. An address need not belong to a user here:
	 * the notice goes to the address either way. A notice that fails to send
	 * never undoes or hides the cancel, which the provider has already made.
	 */
	protected function notify_cancelled($provider_id, $order, $order_user) {
		$list = (string)Globalvars::get_instance()->get_setting('subscription_notification_emails');
		$body = 'Subscription '.($provider_id !== '' ? $provider_id.' ' : '').'(Order '. $order->key .') was cancelled for user '.$order_user->display_name().' ('.$order_user->login_label().')';
		foreach (explode(',', $list) as $notify_email) {
			$notify_email = trim($notify_email);
			if ($notify_email === '') {
				continue;
			}
			$notify_user = User::GetByEmail($notify_email);
			try {
				$this->send_notice($notify_email, array(
					'subject' => 'Cancelled Subscription',
					'body' => $body,
					'recipient' => $notify_user ? $notify_user->export_as_array() : array('usr_email' => $notify_email),
				));
			} catch (Exception $e) {
				error_log('OrderItem ' . $this->key . ': the cancel notice to ' . $notify_email . ' was not sent: ' . $e->getMessage());
			}
		}
	}

	/** Sends one cancel notice. A seam, so a test can stand in for it. */
	protected function send_notice($to, array $values) {
		EmailSender::sendTemplate(Globalvars::get_instance()->get_setting('individual_email_inner_template'), $to, $values);
	}

	/** The Stripe client a cancel uses. A seam, so a test can stand in for it. */
	protected function stripe_helper() {
		return new StripeHelper();
	}

	/** The PayPal client a cancel uses. A seam, so a test can stand in for it. */
	protected function paypal_helper() {
		require_once(PathHelper::getIncludePath('plugins/store/includes/PaypalHelper.php'));
		return new PaypalHelper();
	}

	/**
	 * Cancel this subscription with the provider that bills it.
	 *
	 * Stripe cancels at the end of the paid period or at once, as asked.
	 * PayPal's cancel takes no timing and stops billing at once, so the row
	 * records it as cancelled now, as does one bought for nothing, which no
	 * provider bills. An app-store subscription is refused with where the buyer
	 * cancels it (subscription_cancel_blocker()).
	 */
	function cancel_subscription_order_item($send_email, $cancel_type){
		$session = SessionControl::get_instance();

		$order = new Order($this->get('odi_ord_order_id'), TRUE);
		$order_user = new User($this->get('odi_usr_user_id'), TRUE);

		$this->assert_can_write($session);

		$provider_id = $this->cancel_with_provider($cancel_type);

		if($send_email){
			$this->notify_cancelled($provider_id, $order, $order_user);
		}
		return true;
		
	}
	
	/**
	 * What cancelling this line does, beyond ending the billing, when its
	 * product's fulfillment provider says (FulfillmentCancelNotice); ''.
	 */
	public function cancel_notice(): string {
		$product = new Product((int)$this->get('odi_pro_product_id'), TRUE);
		$key = $product->key ? trim((string)$product->get('pro_fulfillment_provider')) : '';
		$provider = $key !== '' ? FulfillmentRegistry::get($key) : null;
		if (!$provider instanceof FulfillmentCancelNotice) {
			return '';
		}
		try {
			return trim($provider->cancelNotice($this));
		} catch (Throwable $e) {
			error_log('OrderItem::cancel_notice: line #' . (int)$this->key . ': ' . $e->getMessage());
			return '';
		}
	}

	/**
	 * Whether this buyer may take back a cancel: a Stripe subscription set to
	 * end at the end of its paid period, which has not ended yet. A PayPal
	 * cancel ends the subscription at once, so there is nothing to take back.
	 */
	public function can_resume(): bool {
		if (!$this->get('odi_is_subscription') || $this->get_payment_source() !== 'stripe') {
			return false;
		}
		$ends = trim((string)$this->get('odi_subscription_cancelled_time'));
		return $this->get('odi_subscription_cancel_at_period_end') && $ends !== '' && strtotime($ends . ' UTC') > time()
			&& (string)$this->get('odi_subscription_status') !== 'canceled';
	}

	/**
	 * The subscription has ended: its end is now, unless an end already passed
	 * is on record. An end still to come (a cancel at the period end) does not
	 * stand, or the line would read as running until that day. Not saved here.
	 */
	public function subscription_ends_by_now(): void {
		$ends = trim((string)$this->get('odi_subscription_cancelled_time'));
		if ($ends === '' || strtotime($ends . ' UTC') > time()) {
			$this->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s'));
		}
	}

	/**
	 * Whether this subscription is over. One set to end on a day still to
	 * come is not: it runs, and can still be cancelled now.
	 */
	public function subscription_has_ended(): bool {
		$ends = trim((string)$this->get('odi_subscription_cancelled_time'));
		return ($ends !== '' && strtotime($ends . ' UTC') <= time()) || $this->recorded_as_ended();
	}

	/**
	 * Whether the stored state is one a subscription only has once it is over
	 * (Stripe's words, PayPal's and the app stores').
	 */
	public function recorded_as_ended(): bool {
		return in_array((string)$this->get('odi_subscription_status'), self::ENDED_STATES, true);
	}

	/**
	 * Whether PayPal suspended this subscription, as it does after failed
	 * charges. It is over as a cancelled one is, with an end time and its tier
	 * settled, but PayPal can take it up again and charge for it: whoever must
	 * be sure that it never charges again cancels it still.
	 */
	public function is_suspended(): bool {
		return (string)$this->get('odi_subscription_status') === 'suspended';
	}

	/**
	 * Whether this subscription was cancelled, or is set to end on a day still
	 * to come. One PayPal suspended was not: its end time says since when it
	 * gives nothing, and its buyer can still cancel it.
	 */
	public function subscription_is_cancelled(): bool {
		return trim((string)$this->get('odi_subscription_cancelled_time')) !== '' && !$this->is_suspended();
	}

	/**
	 * Save this line with the state its payment provider gave for it, and say
	 * so when that takes it from a failed charge to a paid one: whatever began
	 * to wind down on subscription.payment_failed (a hosted site) hears
	 * subscription.payment_recovered. A provider's events come in no fixed
	 * order and the daily check can be first, so every writer of a provider's
	 * state saves through here, and the first to write the good state sends it.
	 * The state it leaves is the stored one, read under a lock: two events
	 * handled at once send one signal.
	 *
	 * @return bool whether this save was the recovery
	 */
	public function save_provider_state(): bool {
		return $this->tell_if_recovered($this->save_replacing_state());
	}

	/**
	 * Save this line with the state a check of its provider gave (the daily
	 * check, a page that looks, a cancel made here reading back what it did).
	 * The webhook that says the same may never arrive, so when the check is the
	 * first to record it, it is told here: a failed charge as
	 * subscription.payment_failed and the buyer's email, an ending as
	 * subscription.cancelled, the member's tier settled and the buyer's email.
	 * An ending is announced once (save_ended()); the webhook of a failed charge
	 * that arrives later signals again, and sends no second email.
	 */
	public function save_checked_state(): void {
		$was = $this->save_replacing_state();
		$this->tell_if_recovered($was);
		$is = (string)$this->get('odi_subscription_status');
		// An app store writes to its own buyers.
		$store_writes = in_array($this->get_payment_source(), array('stripe', 'paypal'), true);

		if ($this->recorded_as_ended() && !in_array($was, self::ENDED_STATES, true)) {
			// Not for a first payment that was never made.
			if ($is !== 'incomplete_expired') {
				$this->tell_ended();
			}
			if ($this->get('odi_usr_user_id')) {
				TierBilling::handleSubscriptionExpired($this->get('odi_usr_user_id'), $this);
			}
			if ($store_writes && !$this->cancelled_here) {
				SubscriptionEmails::ended($this);
			}
		} elseif (in_array($was, self::PAID_STATES, true) && in_array($is, self::UNPAID_STATES, true)) {
			$this->signal('subscription.payment_failed');
			if ($store_writes) {
				SubscriptionEmails::payment_failed(SubscriptionEmails::with_siblings($this));
			}
		}
	}

	/**
	 * Save this line, whose subscription is over (the state set on it is an
	 * ended one), and say whether this save is the one that ended it. An ending
	 * is heard of several times: the cancel made here, the provider's event
	 * about it, the daily check, and any of them can be the only one. Each saves
	 * through here (or save_checked_state()), and the one told true calls
	 * tell_ended(), once what it wrote is committed: one announcement,
	 * whichever comes first.
	 */
	public function save_ended(): bool {
		$was = $this->save_replacing_state();
		return $this->recorded_as_ended() && !in_array($was, self::ENDED_STATES, true);
	}

	/**
	 * Announce that this line's subscription is over (subscription.cancelled),
	 * for the save that ended it. Whatever winds down on it (a hosted site)
	 * hears it only here.
	 */
	public function tell_ended(): void {
		$this->signal('subscription.cancelled');
	}

	/**
	 * Save this line and return the subscription state it was stored with until
	 * now ('' for a new line). The row is locked while it is read and until the
	 * save is committed, in the caller's transaction when there is one: of two
	 * that save the same news at once, one sees the old state and tells it.
	 *
	 * One that PayPal suspended and says runs again has no end any more, and its
	 * member gets the tier back in the same write. A suspension stored without
	 * an end time ended nothing yet, so it is answered as a failed charge.
	 */
	private function save_replacing_state(): string {
		if (!$this->key) {
			$this->save();
			return '';
		}
		return DbConnector::transaction(function ($dblink) {
			$q = $dblink->prepare('SELECT odi_subscription_status, odi_subscription_cancelled_time FROM odi_order_items WHERE odi_order_item_id = ? FOR UPDATE');
			$q->execute(array((int)$this->key));
			list($was, $ended) = $q->fetch(PDO::FETCH_NUM) ?: array('', null);
			$runs_again = $was === 'suspended' && !$this->recorded_as_ended();
			if ($runs_again) {
				$this->set('odi_subscription_cancelled_time', null);
				$this->set('odi_subscription_cancel_at_period_end', false);
			}
			$this->save();
			if ($runs_again) {
				TierBilling::giveBackTier($this);
			}
			return $was === 'suspended' && $ended === null ? 'past_due' : (string)$was;
		});
	}

	/** Send subscription.payment_recovered when this line went from $was, unpaid, to paid. Returns whether it did. */
	private function tell_if_recovered(string $was): bool {
		$recovered = in_array($was, self::UNPAID_STATES, true)
			&& in_array((string)$this->get('odi_subscription_status'), self::PAID_STATES, true);
		if ($recovered) {
			$this->signal('subscription.payment_recovered');
		}
		return $recovered;
	}

	/** Announce $name about this subscription line to whatever listens. */
	private function signal(string $name): void {
		SignalBus::dispatch($name, array(
			'order_item_id'            => $this->key,
			'user_id'                  => $this->get('odi_usr_user_id'),
			'provider'                 => $this->get_payment_source(),
			'provider_subscription_id' => $this->provider_subscription_id(),
		));
	}

	/** The subscription's id at the provider that bills it, or '' when none does. */
	public function provider_subscription_id(): string {
		$columns = array(
			'stripe'     => 'odi_stripe_subscription_id',
			'paypal'     => 'odi_paypal_subscription_id',
			'app_store'  => 'odi_app_store_original_transaction_id',
			'play_store' => 'odi_play_purchase_token',
		);
		$column = $columns[$this->get_payment_source()] ?? null;
		return $column ? (string)$this->get($column) : '';
	}

	/**
	 * How much of this line's price has gone back. A refund made in Stripe's
	 * dashboard is on the order and on no line (Order::refresh_refund_amount()),
	 * so for a one-time line the order's figure, less what its subscription
	 * lines record, counts where it can only mean this line: it is the order's
	 * one paid one-time line, or every one of them went back whole. A line that
	 * was never paid has no part in it.
	 */
	public function amount_given_back(): float {
		$own = (float)$this->get('odi_refund_amount');
		$price = (float)$this->get('odi_price');
		$order = $this->get_order();
		if ($this->get('odi_is_subscription') || !$order->key || $this->never_paid()) {
			return $own;
		}
		$back = (float)$order->get('ord_refund_amount');
		$lines = 0;
		$paid = 0.0;
		foreach (new MultiOrderItem(array('odi_ord_order_id' => $order->key)) as $line) {
			if ($line->get('odi_is_subscription')) {
				$back -= (float)$line->get('odi_refund_amount');
			} elseif ((float)$line->get('odi_price') > 0 && !$line->never_paid()) {
				$lines++;
				$paid += (float)$line->get('odi_price');
			}
		}
		return ($lines === 1 || round($back, 2) >= round($paid, 2)) ? max($own, min($back, $price)) : $own;
	}

	/** Whether this line's payment was never taken: still waiting for one, or refused. A line with no status is an old, paid one. */
	private function never_paid(): bool {
		return in_array((int)$this->get('odi_status'), array(self::STATUS_UNPAID, self::STATUS_ERROR), true);
	}

	/**
	 * Take back a cancel at period end, as its buyer (or an admin acting for
	 * them): billing carries on as before. Throws SystemDisplayablePermanentError
	 * when it cannot.
	 */
	public function resume_subscription_order_item(): void {
		$this->assert_can_write(SessionControl::get_instance());
		if (!$this->can_resume()) {
			throw new SystemDisplayablePermanentError('This subscription has no cancel waiting to be taken back.');
		}
		$this->on_its_side(function () {
			try {
				$stripe_helper = $this->stripe_helper();
				$ok = $stripe_helper->reactivate_subscription((string)$this->get('odi_stripe_subscription_id'));
			} catch (Exception $e) {
				throw new SystemDisplayablePermanentError('The payment provider would not take back the cancel: ' . $e->getMessage());
			}
			if (!$ok) {
				throw new SystemDisplayablePermanentError('The payment provider would not take back the cancel. Please contact support.');
			}
			// Every field the cancel set, as the provider now has it; and by hand
			// if the read back fails, since the provider has taken it back.
			if (!$stripe_helper->update_subscription_in_order_item($this)) {
				$this->set('odi_subscription_cancel_at_period_end', false);
				$this->set('odi_subscription_cancelled_time', null);
				$this->set('odi_subscription_status', 'active');
				$this->save();
			}
		});
	}

	/**
	 * Cancel this subscription on the plane's own decision, from a scheduled
	 * task: there is no signed-in user to check, and the buyer is told by the
	 * caller in its own words, so no store email goes. Used when a hosting
	 * subscription ends because its server moved to the customer's own cloud
	 * account. Throws SystemDisplayablePermanentError as the user path does.
	 */
	function cancel_subscription_by_system($cancel_type) {
		$this->cancel_with_provider($cancel_type);
		return true;
	}

	/**
	 * How much can still be refunded against this line, $found being what
	 * StripeHelper::refundable_charge_for_item() says of it: what is left on the
	 * charge, and no more than the line's price. A one-time line shares the
	 * order's charge with the other one-time lines, so its own earlier refunds
	 * count against it; a subscription line's charge is one invoice of its own.
	 */
	public function refundable_amount(array $found): float {
		$left_on_charge = ((int)$found['charge']->amount - (int)$found['gone_back']) / 100;
		$line_left = (float)$this->get('odi_price');
		if (!$this->get('odi_is_subscription')) {
			$line_left -= (float)$this->get('odi_refund_amount');
		}
		return round(max(0, min($left_on_charge, $line_left)), 2);
	}

	/**
	 * Refund part or all of what this line was paid, from the Stripe charge
	 * that paid it (StripeHelper::refundable_charge_for_item()), and record it
	 * on the line and the order. With $and_cancel, a subscription line is then
	 * cancelled now, through the same cancel as everywhere else, so whatever
	 * listens for a cancelled subscription (a hosted site's wind-down) hears it.
	 * The buyer gets one email with the amount and what ended (RefundEmail).
	 *
	 * When all that was left of a subscription line's latest payment goes back
	 * and the subscription is over, cancelled with this refund or before it,
	 * subscription.refunded is sent: a service paid through the end of that
	 * period is paid no longer. A part refund, and any refund of a
	 * subscription that runs on, send nothing. It is announced and not left to
	 * be read off the line, whose refunded total adds up every period.
	 *
	 * @param bool $end_delivered false leaves what the line's fulfilment provider gave (an event's place) as it is
	 * @param bool $email_buyer   false for a caller that tells the buyer itself
	 * @return array ['refunded' => float, 'what' => string, 'cancelled' => bool,
	 *         'cancel_error' => ?string, why a cancel asked for did not happen,
	 *         'ended' => string[], what the line bought that ended with it (tell_taken_back()),
	 *         'end_error' => ?string, why taking that back failed: the money is back all the same]
	 * @throws SystemDisplayableError when nothing can be refunded, the amount is
	 *         out of range, or Stripe refuses; nothing is recorded then.
	 */
	public function refund_payment($amount, string $note = '', bool $and_cancel = false, bool $end_delivered = true, bool $email_buyer = true): array {
		$stripe_helper = $this->stripe_helper();
		$amount = round((float)$amount, 2);
		$max = 0.0;
		$refund_id = '';
		$buyer_id = $email_buyer ? (int)$this->get_order()->get('ord_usr_user_id') : 0;
		list($result, $tiers) = TierBilling::inRefundOf($buyer_id, function () use ($stripe_helper, $amount, $note, $and_cancel, $end_delivered, &$max, &$refund_id) {
			$by = (int)SessionControl::get_instance()->get_user_id() ?: null;
			$end_error = null;
			$what = '';
			// Stripe's own event about this refund waits until it is recorded
			// (Order::money_went_back()), and then finds nothing left to do. So
			// does a second refund sent at the same time, and is judged by what
			// this one left.
			$ended = Order::with_payment_lock('refund:' . (int)$this->get('odi_ord_order_id'), function () use ($stripe_helper, $amount, $note, $end_delivered, $by, &$max, &$refund_id, &$end_error, &$what) {
				$this->load();
				try {
					$found = $stripe_helper->refundable_charge_for_item($this);
				} catch (StripeHelperException $e) {
					throw new SystemDisplayableError('The payment cannot be read: ' . $e->getMessage());
				}
				if (empty($found['charge'])) {
					throw new SystemDisplayableError($found['reason']);
				}
				$what = (string)$found['what'];
				$max = $this->refundable_amount($found);
				if ($amount <= 0 || $amount > $max) {
					throw new SystemDisplayableError('The refund must be more than 0 and at most ' . number_format($max, 2) . '.');
				}
				try {
					$refund_id = (string)($stripe_helper->refund_charge($found['charge']->id, $amount)->id ?? '');
				} catch (StripeHelperException $e) {
					throw new SystemDisplayableError('The refund was not made: ' . $e->getMessage());
				}
				// Stripe's own figure for the order's charge, this refund included, so an
				// earlier dashboard refund and a chargeback stay counted.
				$order_charge_back = !empty($found['is_order_charge']) ? ($found['gone_back'] / 100) + $amount : null;
				try {
					return $this->record_refund($amount, $note, $order_charge_back, $by, $end_delivered);
				} catch (Throwable $e) {
					$end_error = $e->getMessage();
					error_log('Refund ' . $refund_id . ' of ' . $amount . ' on line #' . (int)$this->key . ' was made, but what it bought was not taken back: ' . $end_error);
					$this->record_refund_alone($amount, $note, $order_charge_back);
					return array();
				}
			});

			// The refund stands whatever the cancel does; a refused cancel is
			// reported beside it rather than in place of it.
			$cancelled = false;
			$cancel_error = null;
			if ($and_cancel && $this->get('odi_is_subscription') && !$this->subscription_has_ended()) {
				try {
					$this->cancel_subscription_order_item(true, 'immediate');
					$cancelled = true;
				} catch (SystemBaseException $e) {
					$cancel_error = $e->getMessage();
				}
			}
			if ($cancelled) {
				// What a subscription gave stays while it runs: it ends now.
				try {
					$ended = array_merge($ended, $this->settle_refund($by, '', $end_delivered));
					$end_error = null;
				} catch (Throwable $e) {
					$end_error = $e->getMessage();
					error_log('Line #' . (int)$this->key . ' was refunded and cancelled, but what it bought was not taken back: ' . $end_error);
				}
			}
			return array('refunded' => $amount, 'what' => $what, 'cancelled' => $cancelled, 'cancel_error' => $cancel_error, 'ended' => $ended, 'end_error' => $end_error);
		});
		if ($amount >= $max && $this->get('odi_is_subscription') && $this->subscription_has_ended()
				&& !StripeHelper::line_was_replaced($this)) {
			$this->signal('subscription.refunded');
		}
		if ($email_buyer) {
			RefundEmail::send($this, $refund_id, $result, $tiers);
		}
		return $result;
	}

	/**
	 * $amount more of what this line was paid went back: record it on the line
	 * and in its order's total, and act on it (take_back()), as one write, then
	 * tell of it (tell_taken_back()). When any of it fails none of it is kept:
	 * a line that said it was refunded would never be taken back from again.
	 *
	 * @param float|null $order_charge_back all that has gone back on the
	 *        order's own charge, when it was that one (Order::refresh_refund_amount())
	 * @param int|null $by the person who made the refund, for the change log
	 * @param bool $end_delivered see take_back()
	 * @return string[] what ended with it (tell_taken_back())
	 */
	public function record_refund(float $amount, string $note, ?float $order_charge_back = null, ?int $by = null, bool $end_delivered = true): array {
		return $this->tell_taken_back(DbConnector::transaction(function () use ($amount, $note, $order_charge_back, $by, $end_delivered) {
			$this->write_refund($amount, $note);
			$this->write_order_refund($order_charge_back);
			return $this->take_back($by, '', $end_delivered);
		}));
	}

	/**
	 * A refund that was made, when record_refund() failed: the money alone. One
	 * of the order's own charge goes on the order, and stays off the line where
	 * that says it is still to be settled (refund_unsettled()): by Stripe's
	 * event about it, or by the order page's button. Where the order cannot say
	 * so, for a part refund or beside another paid line, the line holds it, and
	 * so it does for a subscription's payment.
	 */
	private function record_refund_alone(float $amount, string $note, ?float $order_charge_back): void {
		try {
			$this->load();
			DbConnector::transaction(function () use ($amount, $note, $order_charge_back) {
				if ($order_charge_back !== null) {
					$this->write_order_refund($order_charge_back);
					if ($this->refund_unsettled()) {
						return;
					}
				}
				$this->write_refund($amount, $note);
				$this->write_order_refund($order_charge_back);
			});
		} catch (Throwable $e) {
			error_log('Line #' . (int)$this->key . ': the refund of ' . $amount . ' is recorded nowhere here: ' . $e->getMessage());
		}
	}

	/** $amount more went back, on the line. */
	private function write_refund(float $amount, string $note): void {
		$this->set('odi_refund_amount', round((float)$this->get('odi_refund_amount') + $amount, 2));
		$this->set('odi_refund_note', $note);
		$this->set('odi_refund_time', 'now()');
		$this->save();
	}

	/** Its order's refund total, worked out again. */
	private function write_order_refund(?float $order_charge_back): void {
		$order = $this->get_order();
		$order->refresh_refund_amount($order_charge_back);
		$order->set('ord_refund_time', 'now()');
		$order->save();
	}

	/**
	 * A refund that may cover this line was recorded, on it or on its order.
	 * The whole price back takes back what it bought: the ownerships (a
	 * licence, a one-time product), what its fulfilment provider gave (an
	 * event's place: FulfillmentTakesBack) and, bought once, the tier
	 * (TierBilling::settleRefund()). A part refund leaves them all, and a person
	 * can restore an ownership on the Ownership page.
	 *
	 * A refund only the order records (refund_unsettled()) is written on the
	 * line too, in the same write: that says it is settled, so what a person
	 * gives back afterwards stays (Order::settle_refunds()).
	 *
	 * @param int|null $by   the person who made the refund, for the change log
	 * @param string   $note where a refund only the order records came from
	 * @param bool     $end_delivered see take_back()
	 * @return string[] what ended with it (tell_taken_back())
	 */
	public function settle_refund(?int $by = null, string $note = '', bool $end_delivered = true): array {
		return $this->tell_taken_back($this->take_back($by, $note, $end_delivered));
	}

	/**
	 * settle_refund() without a word to anybody, for a caller whose own
	 * transaction this is part of: it hands what is returned to
	 * tell_taken_back() once that is committed.
	 *
	 * @param bool $end_delivered false leaves what the fulfilment provider gave: the
	 *        line is settled all the same, so a later event about the refund does too
	 * @return array{tier: ?array, ended: array}|null null when the line's whole price has not gone back
	 */
	public function take_back(?int $by = null, string $note = '', bool $end_delivered = true): ?array {
		if (!$this->refunded_in_full()) {
			return null;
		}
		return DbConnector::transaction(function () use ($by, $note, $end_delivered) {
			if ($this->refund_unsettled()) {
				$this->set('odi_refund_amount', $this->get('odi_price'));
				$this->set('odi_refund_time', gmdate('Y-m-d H:i:s'));
				if ($note !== '' && trim((string)$this->get('odi_refund_note')) === '') {
					$this->set('odi_refund_note', $note);
				}
				$this->save();
			}
			$ended = $this->revoke_ownerships() > 0 ? array(array('label' => 'ownership of ' . $this->buyer_label())) : array();
			// A subscription that runs on, one of its payments refunded, keeps what it gives.
			$runs_on = $this->get('odi_is_subscription') && !$this->subscription_has_ended();
			$provider = $end_delivered && !$runs_on ? FulfillmentRegistry::takesBack($this) : null;
			if ($provider) {
				$ended = array_merge($ended, $provider->takeBack($this));
			}
			return array('tier' => TierBilling::settleRefund($this, $by), 'ended' => $ended);
		});
	}

	/**
	 * Tell of what take_back() did, once it is kept: the member whose tier
	 * ended, and whatever listens for what a fulfilment provider ended.
	 *
	 * @return string[] what ended apart from a tier, as its buyer names it
	 */
	public function tell_taken_back(?array $taken): array {
		if ($taken === null) {
			return array();
		}
		TierBilling::tellTierEnded((int)$this->get('odi_usr_user_id'), $taken['tier']);
		foreach ($taken['ended'] as $one) {
			if (isset($one['signal'])) {
				SignalBus::dispatch($one['signal'], $one['payload']);
			}
		}
		return array_column($taken['ended'], 'label');
	}

	/**
	 * Whether all of this line's price went back and only the order says so: a
	 * refund made at the payment provider, not acted on yet. Settling it
	 * (settle_refund()) writes it on the line.
	 */
	public function refund_unsettled(): bool {
		return $this->refunded_in_full()
			&& round((float)$this->get('odi_refund_amount'), 2) < round((float)$this->get('odi_price'), 2);
	}

	/** Whether this line cost something and all of it has gone back. */
	public function refunded_in_full(): bool {
		$price = round((float)$this->get('odi_price'), 2);
		return $price > 0 && round($this->amount_given_back(), 2) >= $price;
	}

	/** Revoke every ownership this line granted that is still held. Returns how many. */
	public function revoke_ownerships(): int {
		$revoked = 0;
		foreach (new MultiOwnership(array('order_item_id' => (int)$this->key)) as $own) {
			if (!$own->get('own_revoked_time')) {
				$own->set('own_revoked_time', gmdate('Y-m-d H:i:s'));
				$own->save();
				$revoked++;
			}
		}
		return $revoked;
	}

	/**
	 * Give back all that is left of what this line was paid and, for a
	 * subscription, cancel it now: an order we will not fulfil. A line with
	 * nothing left to refund (free, or refunded already) is not an error, so
	 * the call can be made again after a part-finished run. The caller tells
	 * the buyer.
	 *
	 * @return float what this call refunded
	 */
	public function refund_in_full(string $note): float {
		$refunded = 0.0;
		if ((float)$this->get('odi_price') > 0) {
			try {
				$found = $this->stripe_helper()->refundable_charge_for_item($this);
			} catch (StripeHelperException $e) {
				throw new SystemDisplayableError('The payment cannot be read: ' . $e->getMessage());
			}
			if (empty($found['charge'])) {
				throw new SystemDisplayableError((string)$found['reason']);
			}
			$left = $this->refundable_amount($found);
			if ($left > 0) {
				$result = $this->refund_payment($left, $note, true, true, false);
				if ($result['cancel_error'] !== null) {
					throw new SystemDisplayableError('Refunded, but the subscription was not cancelled: ' . $result['cancel_error']);
				}
				if ($result['end_error'] !== null) {
					throw new SystemDisplayableError('Refunded, but what it bought was not taken back: ' . $result['end_error']);
				}
				return (float)$result['refunded'];
			}
		}
		if ($this->get('odi_is_subscription') && !$this->subscription_has_ended()) {
			$this->cancel_subscription_order_item(true, 'immediate');
		}
		return $refunded;
	}

	/**
	 * The provider half of a cancel: refuse what this store cannot cancel,
	 * then cancel where the subscription is billed and record it. Returns the
	 * provider's subscription id.
	 */
	private function cancel_with_provider($cancel_type) {
		if (StripeHelper::line_was_replaced($this)) {
			throw new SystemDisplayablePermanentError('This plan was changed: its subscription pays for the newer plan. Cancel that one.');
		}
		$blocker = $this->subscription_cancel_blocker();
		if ($blocker !== null) {
			throw new SystemDisplayablePermanentError($blocker);
		}
		return $this->on_its_side(function () use ($cancel_type) {
			return $this->cancel_at_provider($cancel_type);
		});
	}

	/**
	 * Run $fn on the side of the payment provider this line was bought on. A
	 * test-mode order's subscription lives in the provider's test account, which
	 * live keys cannot reach. $fn makes its own provider client: a client picks
	 * its keys when it is made.
	 */
	private function on_its_side(callable $fn) {
		return $this->get_order()->get('ord_test_mode') ? TestMode::on_test_side($fn) : $fn();
	}

	/**
	 * A cancel made here ended this subscription at once: record it, announce
	 * it when nothing recorded it before (its provider's event can be first, or
	 * never come), and settle the member's tier. Whoever cancelled tells the
	 * buyer, so no ended email goes.
	 */
	public function end_here_now(): void {
		$this->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s'));
		$this->set('odi_subscription_status', 'canceled');
		if ($this->save_ended()) {
			$this->tell_ended();
		}
		TierBilling::settleTier($this->get('odi_usr_user_id'), $this, 'subscription_cancelled',
			(int)SessionControl::get_instance()->get_user_id() ?: null);
	}

	/** cancel_with_provider(), once the cancel is allowed and the provider's side is chosen. */
	private function cancel_at_provider($cancel_type): string {
		$paypal = $this->get_payment_source() === 'paypal';
		$provider_id = $this->provider_subscription_id();
		$free = $this->is_free_subscription();
		$stripe_helper = null;
		try {
			if ($free) {
				$done = true;
			} elseif ($paypal) {
				$done = $this->paypal_helper()->cancel_subscription($provider_id);
			} else {
				$stripe_helper = $this->stripe_helper();
				$done = $stripe_helper->cancel_subscription($provider_id, $cancel_type);
			}
		} catch (Exception $e) {
			throw new SystemDisplayablePermanentError('The payment provider would not cancel the subscription: ' . $e->getMessage());
		}
		if (!$done) {
			throw new SystemDisplayablePermanentError("We were unable to cancel that subscription (" . $provider_id . ") Please contact the webmaster.");
		}
		if ($free || $paypal) {
			$this->end_here_now();
			return $provider_id;
		}
		$this->cancelled_here = true;
		$now = $stripe_helper->update_subscription_in_order_item($this);
		// The cancel is the whole subscription's: every other line it pays
		// for (a site's services, bought with it) takes the same state now,
		// so nothing reads a line as running after its subscription was
		// cancelled here.
		if ($provider_id !== '' && (is_object($now) || is_array($now))) {
			foreach (StripeHelper::subscription_current_lines($provider_id) as $other) {
				if ((int)$other->key !== (int)$this->key) {
					$other->cancelled_here = true;
					$stripe_helper->apply_subscription_to_order_item($other, $now);
				}
			}
		}
		return $provider_id;
	}

	/**
	 * What a subscription costs, as a person reads it (plain text): the site's currency and
	 * the plan's own period ('$29.99/year'). No period when the version is gone
	 * or is not a subscription, rather than a guessed '/month'.
	 */
	function subscription_price_label(): string {
		$label = CurrencyHelper::money_text($this->get('odi_price'), Globalvars::get_instance()->get_setting('site_currency'));
		$version_id = (int)$this->get('odi_prv_product_version_id');
		if ($version_id) {
			$version = new ProductVersion($version_id, TRUE);
			$period = $version->key ? $version->is_subscription() : false;
			if ($period) {
				$label .= '/' . $period;
			}
		}
		return $label;
	}

	function readable_subscription_status(){
		$settings = Globalvars::get_instance(); 
		$session = SessionControl::get_instance();

		if(!$this->get('odi_subscription_status')){
			throw new SystemDisplayablePermanentError("Subscripton ".$this->key." does not have a status.");
			exit;
		}

		if($this->get('odi_subscription_cancelled_time')){
			$status = 'Canceled on '. $this->get_local('odi_subscription_cancelled_time');
			return $status;
		}
		else{

			$status = 'active';
			if($this->get('odi_subscription_status')){
				$status = $this->get('odi_subscription_status');
			}
			$currency_symbol = CurrencyHelper::symbol($settings->get_setting('site_currency'));
			
			if($this->get('odi_prv_product_version_id')){
				$product_version = new ProductVersion($this->get('odi_prv_product_version_id'), TRUE);
				return $currency_symbol . $this->get('odi_price') . '/'. $product_version->is_subscription();
			}
			else{
				return false;
			}

		}
	}

	/**
	 * Check if subscription is still active, sync with Stripe if needed
	 * This implements lazy evaluation for subscription expiration checking
	 * @return bool True if subscription is active, false if expired/cancelled
	 */
	public function check_subscription_status() {
		// Only check subscriptions
		if (!$this->get('odi_is_subscription')) {
			return true; // Non-subscription items are always "active"
		}

		// One bought for nothing has no period and no provider to ask
		if ($this->is_free_subscription()) {
			return !$this->subscription_has_ended();
		}

		// Check if period has ended
		$period_end = strtotime((string)$this->get('odi_subscription_period_end'));

		if ($period_end < time()) {
			// Period has passed - sync with the billing provider
			try {
				$source = $this->get_payment_source();
				if ($source === 'app_store') {
					require_once(PathHelper::getIncludePath('plugins/store/includes/AppStoreHelper.php'));
					AppStoreHelper::update_subscription_in_order_item($this);
				} elseif ($source === 'play_store') {
					require_once(PathHelper::getIncludePath('plugins/store/includes/GooglePlayHelper.php'));
					GooglePlayHelper::update_subscription_in_order_item($this);
				} elseif ($source === 'stripe') {
					require_once(PathHelper::getIncludePath('plugins/store/includes/StripeHelper.php'));
					$stripe_helper = new StripeHelper();

					// This existing method updates all subscription fields
					$stripe_helper->update_subscription_in_order_item($this);
				}

				// The state after it. A PayPal line's is kept by PayPal's
				// events and the nightly check, and is read as stored.
				$status = $this->get('odi_subscription_status');
				return in_array($status, ['active', 'trialing', 'grace_period']);

			} catch (Exception $e) {
				// If Stripe check fails, assume subscription is still valid
				// to avoid removing access due to API issues
				error_log('Failed to check subscription status for OrderItem ' . $this->key . ': ' . $e->getMessage());
				return true; // Fail open - assume valid
			}
		}

		// Period hasn't ended yet - check if cancelled
		if ($this->get('odi_subscription_cancelled_time')) {
			// Check if cancellation time has passed
			$cancelled_time = strtotime($this->get('odi_subscription_cancelled_time'));
			if ($cancelled_time < time()) {
				return false; // Cancelled subscription
			}
		}

		// Check current status
		$status = $this->get('odi_subscription_status');
		if ($status && !in_array($status, ['active', 'trialing', 'grace_period'])) {
			return false; // Not active status
		}

		return true; // Active subscription
	}
}

class MultiOrderItem extends SystemMultiBase {
	protected static $model_class = 'OrderItem';

	public function get_prices() {
		$price_array = array();
		foreach($this as $item) {
			$price_array[] = $item->get('odi_price');
		}
		return $price_array;
	}

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		// Order ID filtering
		// DEPRECATED: Use 'odi_ord_order_id' instead of 'order_id' (kept for backward compatibility only)
		if (isset($this->options['order_id'])) {
			$filters['odi_ord_order_id'] = [$this->options['order_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['odi_ord_order_id'])) {
			$filters['odi_ord_order_id'] = [$this->options['odi_ord_order_id'], PDO::PARAM_INT];
		}

		// User ID filtering
		// DEPRECATED: Use 'odi_usr_user_id' instead of 'user_id' (kept for backward compatibility only)
		if (isset($this->options['user_id'])) {
			$filters['odi_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['odi_usr_user_id'])) {
			$filters['odi_usr_user_id'] = [$this->options['odi_usr_user_id'], PDO::PARAM_INT];
		}

		// Event Registrant ID filtering
		// DEPRECATED: Use 'odi_evr_event_registrant_id' instead of 'registrant_id' (kept for backward compatibility only)
		if (isset($this->options['registrant_id'])) {
			$filters['odi_evr_event_registrant_id'] = [$this->options['registrant_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['odi_evr_event_registrant_id'])) {
			$filters['odi_evr_event_registrant_id'] = [$this->options['odi_evr_event_registrant_id'], PDO::PARAM_INT];
		}

		// Product ID filtering
		// DEPRECATED: Use 'odi_pro_product_id' instead of 'product_id' (kept for backward compatibility only)
		if (isset($this->options['product_id'])) {
			$filters['odi_pro_product_id'] = [$this->options['product_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['odi_pro_product_id'])) {
			$filters['odi_pro_product_id'] = [$this->options['odi_pro_product_id'], PDO::PARAM_INT];
		}

		// Stripe Subscription ID filtering
		// DEPRECATED: Use 'odi_stripe_subscription_id' instead of 'stripe_subscription_id' (kept for backward compatibility only)
		if (isset($this->options['stripe_subscription_id'])) {
			$filters['odi_stripe_subscription_id'] = [$this->options['stripe_subscription_id'], PDO::PARAM_STR];
		}
		if (isset($this->options['odi_stripe_subscription_id'])) {
			$filters['odi_stripe_subscription_id'] = [$this->options['odi_stripe_subscription_id'], PDO::PARAM_STR];
		}

		// PayPal Subscription ID filtering
		if (isset($this->options['odi_paypal_subscription_id'])) {
			$filters['odi_paypal_subscription_id'] = [$this->options['odi_paypal_subscription_id'], PDO::PARAM_STR];
		}

		// App Store original transaction ID filtering
		if (isset($this->options['odi_app_store_original_transaction_id'])) {
			$filters['odi_app_store_original_transaction_id'] = [$this->options['odi_app_store_original_transaction_id'], PDO::PARAM_STR];
		}

		// Google Play purchase token filtering
		if (isset($this->options['odi_play_purchase_token'])) {
			$filters['odi_play_purchase_token'] = [$this->options['odi_play_purchase_token'], PDO::PARAM_STR];
		}

		// Payment source filtering (stripe | paypal | app_store | play_store)
		if (isset($this->options['odi_payment_source'])) {
			$filters['odi_payment_source'] = [$this->options['odi_payment_source'], PDO::PARAM_STR];
		}

		// Status filtering
		// DEPRECATED: Use 'odi_status' instead of 'status' (kept for backward compatibility only)
		if (isset($this->options['status'])) {
			$filters['odi_status'] = [$this->options['status'], PDO::PARAM_INT];
		}
		if (isset($this->options['odi_status'])) {
			$filters['odi_status'] = [$this->options['odi_status'], PDO::PARAM_INT];
		}

		if (isset($this->options['order_date_after'])) {
			$filters['odi_status_change_time'] = SqlCondition::bind('> ?', (string)$this->options['order_date_after']);
		}

		if (isset($this->options['is_subscription'])) {
			$filters['odi_is_subscription'] = "= TRUE";
		}

		// with_suspended, beside is_active_subscription or is_current_subscription:
		// the ones PayPal suspended too, for a page that offers to cancel them.
		if (isset($this->options['is_active_subscription'])) {
			$filters['odi_is_subscription'] = !empty($this->options['with_suspended'])
				? SqlCondition::bind("= TRUE AND odi_status = ? AND (odi_subscription_cancelled_time IS NULL OR odi_subscription_status = 'suspended')", OrderItem::STATUS_PAID)
				: SqlCondition::bind('= TRUE AND odi_subscription_cancelled_time IS NULL AND odi_status = ?', OrderItem::STATUS_PAID);
		}

		// Currently-entitled subscriptions: never cancelled OR scheduled to
		// cancel at a future time (end-of-period cancellations stay current —
		// and reactivatable — until they lapse).
		if (isset($this->options['is_current_subscription'])) {
			$filters['odi_is_subscription'] = !empty($this->options['with_suspended'])
				? SqlCondition::bind("= TRUE AND odi_status = ? AND (odi_subscription_cancelled_time IS NULL OR odi_subscription_cancelled_time > now() OR odi_subscription_status = 'suspended')", OrderItem::STATUS_PAID)
				: SqlCondition::bind(
					'= TRUE AND odi_status = ? AND (odi_subscription_cancelled_time IS NULL OR odi_subscription_cancelled_time > now())',
					OrderItem::STATUS_PAID);
		}

		// A cancel date that passed in the last 30 days while the stored state
		// still says the subscription runs: nothing recorded that it ended.
		if (!empty($this->options['is_lapsed_subscription'])) {
			$filters['odi_is_subscription'] = SqlCondition::bind(
				"= TRUE AND odi_status = ? AND odi_subscription_cancelled_time BETWEEN now() - interval '30 days' AND now()",
				OrderItem::STATUS_PAID);
			$filters['odi_subscription_status'] = SqlCondition::bind('NOT IN (?)', OrderItem::ENDED_STATES);
		}

		// Still recorded as running past the day it was paid to: a renewal or
		// an ending nobody told of, or a charge its provider still tries.
		if (!empty($this->options['is_past_paid_date'])) {
			$filters['odi_is_subscription'] = SqlCondition::bind('= TRUE AND odi_status = ? AND odi_subscription_period_end < now()',
				OrderItem::STATUS_PAID);
			$filters['odi_subscription_status'] = SqlCondition::bind('NOT IN (?)', OrderItem::ENDED_STATES);
		}

		// Lines whose product grants a subscription tier: a tier's own
		// subscription, never a hosting or service subscription the same buyer
		// holds beside it.
		if (!empty($this->options['grants_tier'])) {
			$filters['(odi_pro_product_id'] = "IN (SELECT pro_product_id FROM pro_products WHERE pro_sbt_subscription_tier_id IS NOT NULL))";
		}

		if (isset($this->options['is_cancelled_subscription'])) {
			$filters['odi_is_subscription'] = SqlCondition::bind("= TRUE AND odi_subscription_cancelled_time IS NOT NULL AND odi_subscription_status IS DISTINCT FROM 'suspended' AND odi_status = ?", OrderItem::STATUS_PAID);
		}

		return $this->_get_resultsv2('odi_order_items', $filters, $this->order_by, $only_count, $debug);
	}

}

?>
