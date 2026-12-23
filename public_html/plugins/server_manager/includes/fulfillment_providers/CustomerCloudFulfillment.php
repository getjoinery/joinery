<?php
/**
 * CustomerCloudFulfillment — turns a paid hosting line into a running site,
 * on the cloud account the PRODUCT names.
 *
 * Selecting this in the product-edit Purchase grants picker is the whole
 * product-side setup: it stamps pro_fulfillment_provider = customer_cloud and
 * contributes the one requirement the line needs — the id of the site the
 * buyer configured beforehand on the Server Manager configure page
 * (ManagedSiteRequirement, the umbrella spec's contract C1). Nothing about
 * the site is asked in the cart; adding a question later is a column and a
 * form field on that page, never a change to the store.
 *
 * The buyer configures first, then pays; PAYMENT ACTIVATES. The configure
 * page leaves a draft provision at pending_payment, which holds nothing — no
 * instance, no domain, no slug. Three moments here:
 *
 *   checkAvailability()  before the charge: the line's draft must still be
 *                        pending_payment and the buyer's, or the charge is
 *                        refused with a sentence (the buyer edited the site
 *                        after adding it to the cart; the line is stale).
 *   fulfill()            after the charge: activate the draft — status ready,
 *                        the paid order item stamped, the hosting mode from
 *                        the product's reference, and, when we register the
 *                        name, the registration row from the draft's sealed
 *                        registrant and frozen quote. From here the pipeline
 *                        is the one that exists.
 *   a refusal at fulfill is logged AND alerted with the order item id: the
 *                        order is paid, so it is an operator's task, never
 *                        silent.
 *
 * WHOSE ACCOUNT THE SERVER IS BORN ON IS THE PRODUCT'S DECISION, NOT THE
 * BUYER'S. The picker offers two references and the product stores the one it
 * was set to:
 *
 *   0  the buyer's own cloud account. They connect it, the provider bills
 *      them, and none of the operator's keys are involved.
 *   1  the operator's account: the default cloud account of ours creates the instance,
 *      there is no Connect page and no grant to wait for, and the hosted legs
 *      — mail on our provider, the trial clock, the allowance banners — apply
 *      (specs/hosted_trial_provisioning.md §4.1). This is Managed hosting.
 *   2  a container on one of our shared starter hosts: the hosted legs as for
 *      1, but no instance is created; the host's agent installs the site
 *      (specs/starter_tier.md). This is Starter hosting.
 *
 * A buyer never chooses between them, because they are two products with two
 * prices and two arrangements, not one product with a switch.
 *
 * Registered from server_manager's serve.php when the store plugin is
 * present.
 *
 * @version 1.26 - the alert emails are plain text whatever a name or a provider answer holds (EmailSender::sendText())
 * @version 1.25 - tellsBuyerOfEnding(): a site's buyer is told of its cancel and ending by hosting's own notices, not the store
 * @version 1.24 - Refuse refunds every line bought for the site, cancels its subscriptions, revokes a licence bought
 *                with it and emails the buyer (walkthrough Q33); site_lines()
 * @version 1.23 - the confirmation page says a held order is being checked, and names a licence already owned
 * @version 1.22 - the cancel question publishes the end of the paid period only, as Your Sites does (walkthrough 91)
 * @version 1.21 - the confirmation page says this order's own case (server, domain, licence), never the product's
 *                fixed text for every case (walkthrough 27, 64)
 * @version 1.20 - the confirmation page of a site whose domain we register says to expect the registrar's email (walkthrough Q15)
 * @version 1.19 - the confirmation page of a site waiting for its Linode connection says to connect first (fulfill()'s
 *                after_purchase_message), not that the site is being built
 * @version 1.18 - a business licence chosen with the site must be in the cart, or held and free, before the charge;
 *                a held one is named on the site at activation (BusinessLicense, hosting_after_purchase WP7)
 * @version 1.17 - rerun_activation(): Retry setup for a paid site that never got a server runs its activation again
 *                (hosting_after_purchase B18)
 * @version 1.16 - cancelNotice(): the subscriptions page's cancel question says what happens to the site (hosting_after_purchase S2)
 * @version 1.15 - a paid line whose draft changed after the line was made fails closed holding the order item, never
 *                left as a draft the sweep deletes (hosting_after_purchase B12)
 * @version 1.14 - approving a held site files its domain from the line this site's store sold (hosting_after_purchase B11)
 * @version 1.13 - an own-Linode line no longer needs a Linode grant to be paid for: the buyer connects after paying,
 *                and activation parks the site at pending_connect until they do
 * @version 1.12 - reference 0 is On your own Linode (specs/own_linode_we_install.md W2, W3): the draft's plan must
 *                match the product before and after the charge; it needs a Linode grant with an hour left and
 *                room under the own-Linode limit, and the email and backups it was set up with still in the cart;
 *                activation finds the grant by the same live test
 * @version 1.11 - an open suspension or a disputed payment on the buyer's account or card holds the order too
 *                (HostedSuspensions::buyer_flag, hosting_launch S6)
 * @version 1.10 - the Starter place is reserved under the place lock (ManagedHost::reserve_starter_place, R2-2), and few places left alerts
 * @version 1.9 - a Starter order's host place is reserved at payment (reviewer2 F2-2); the activation alert names
 *                hosting, not Managed alone (F2-9)
 * @version 1.8 - a third reference, 2: Starter, a container on one of our shared hosts (starter_tier.md, Launch
 *                scope step 2). The paid line's draft must be of the product's plan; a starter line is refused
 *                before the charge while no starter host has room
 * @version 1.7 - the per-buyer limit on hosted sites (specs/hosted_abuse_response.md section 1): checkout refuses
 *                one past the account's limit; at payment an order past the account's or the card's limit is
 *                held for a person (status held, nothing built, no domain bought); approve_held() releases it
 * @version 1.6 - fulfill() names its receipt outcome, 'subscription', so the hosting receipt
 *                no longer reads as an event registration
 * @version 1.5 - an activated draft on the operator's account is born with its data root encrypted where
 *                data_root_encryption_offered is on (specs/hosted_data_promise_disk_encryption.md D1a)
 * @version 1.4 - configure first, pay once, payment activates (specs/managed_hosting_phase1_purchase.md):
 *                extraRequirements() contributes ManagedSiteRequirement, checkAvailability() refuses a
 *                stale draft before the charge, fulfill() activates the draft and files the domain row
 * @version 1.3 - a second option: the server is created on the OPERATOR's account (hosted)
 * @version 1.2
 */
require_once(PathHelper::getIncludePath('plugins/store/includes/FulfillmentRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/requirements/ManagedSiteRequirement.php'));

class CustomerCloudFulfillment implements FulfillmentProvider, FulfillmentCancelNotice, FulfillmentTellsBuyer {

	public function key(): string {
		return 'customer_cloud';
	}

	public function label(): string {
		return 'Customer cloud server';
	}

	/** The reference a product stores for each hosting mode. */
	const REF_CUSTOMER = 0;
	const REF_OPERATOR = 1;
	const REF_STARTER  = 2;

	/** What the buyer reads when the line's draft moved after it was added. */
	const STALE_DRAFT_SENTENCE = 'You changed your site setup after adding it to the cart. '
		. 'Remove it from the cart and continue to payment again.';

	/** What the buyer reads at checkout when the account already has the limit. */
	public static function limit_sentence(int $limit): string {
		return 'This account already has ' . $limit . ' hosted site' . ($limit === 1 ? '' : 's')
			. ', the most one account can have. Contact us if you need more.';
	}

	public function options(): array {
		return array(
			self::REF_CUSTOMER => 'Create the server in the buyer\'s own cloud account',
			self::REF_OPERATOR => 'Create the server on the operator\'s account (hosted)',
			self::REF_STARTER  => 'Place the site in a container on a shared starter host (hosted)',
		);
	}

	/** Which hosting mode a stored reference means. */
	public static function mode_for_ref(int $ref): string {
		return ($ref === self::REF_OPERATOR || $ref === self::REF_STARTER) ? 'operator' : 'customer';
	}

	/** Where a stored reference's site lands: a container for Starter, an instance otherwise. */
	public static function landing_for_ref(int $ref): string {
		return ($ref === self::REF_STARTER) ? 'container' : 'instance';
	}

	/** What the buyer reads when the line's site was set up for the other plan. */
	const WRONG_PLAN_SENTENCE = 'This site was set up for a different plan. '
		. 'Remove it from the cart and continue to payment from your site setup again.';

	/** What the buyer reads when the email and backups they chose have left the cart. */
	const BUNDLE_MISSING_SENTENCE = 'The email and backups you chose for this site are no longer in your cart. '
		. 'Continue to payment from your site setup again, or edit it to go without them.';

	/** Does the session's cart carry an email and backups line naming this draft? */
	private static function bundle_in_cart(int $draft_id): bool {
		if (!class_exists('ShoppingCart') || !isset($_SESSION)) {
			return false;
		}
		try {
			foreach (ShoppingCart::current()->items as $item) {
				if (JoineryServiceRequirement::draft_id_from((array)($item[2] ?? array())) === $draft_id) {
					return true;
				}
			}
		} catch (\Throwable $e) {
			return false;
		}
		return false;
	}

	/** The plan a draft must be for, by the paid product's reference. */
	public static function plan_for_ref(int $ref): string {
		if ($ref === self::REF_STARTER) {
			return 'starter';
		}
		return $ref === self::REF_OPERATOR ? 'managed' : 'own_linode';
	}

	/** What the buyer reads at checkout when the account has its own-Linode sites. */
	public static function own_linode_limit_sentence(int $limit): string {
		return 'Your account already has ' . $limit . ' sites on your own Linode, the most one account may have. '
			. 'Contact us if you need more.';
	}

	/** What the buyer reads when the starter hosts are full. */
	const NO_ROOM_SENTENCE = 'Starter hosting is full right now. Choose Managed, or try again later.';

	/**
	 * The one requirement: the id of the draft the buyer configured. It is
	 * the whole coupling between the store and Server Manager.
	 */
	public function extraRequirements(Product $product, int $ref): array {
		return array(new ManagedSiteRequirement());
	}

	/**
	 * Before the charge: is the line's draft still the one the line was built
	 * from? Editing a frozen draft returns it to draft, and freezing it again
	 * gives it a new freeze time; a cart line built from the earlier freeze is
	 * stale either way — its summary, its quote and its domain line may all
	 * describe a site the buyer no longer wants. Refused with a sentence while
	 * declining is free.
	 */
	public function checkAvailability(Product $product, int $ref, int $quantity, array $data = array()): ?string {
		$session = SessionControl::get_instance();
		$user_id = (int)$session->get_user_id();
		$draft = ManagedSiteRequirement::draft_for_line($data, $user_id);
		if ($draft === null) {
			return self::STALE_DRAFT_SENTENCE;
		}
		// The plan, not only the landing: Managed and own-Linode both land on
		// an instance, and a Managed draft must never be built for nothing.
		if ((string)($draft->get('cvp_landing') ?: 'instance') !== self::landing_for_ref($ref)
				|| ManagedSiteDraft::plan_of($draft) !== self::plan_for_ref($ref)) {
			return self::WRONG_PLAN_SENTENCE;
		}
		$licence_refusal = BusinessLicense::refusal($draft);
		if ($licence_refusal !== null) {
			return $licence_refusal;
		}
		if ($ref === self::REF_CUSTOMER) {
			// The email and backups the buyer ticked must still be in the cart:
			// a removed or refused bundle line would build the site without
			// them while the summary said yes (reviewer2 B8).
			if ($draft->get('cvp_services_wanted') && !self::bundle_in_cart((int)$draft->key)) {
				return self::BUNDLE_MISSING_SENTENCE;
			}
			if (!CustomerCloudProvision::hosted_limit_exempt($user_id)) {
				$limit = CustomerCloudProvision::own_linode_site_limit();
				if (CustomerCloudProvision::own_linode_sites_held($user_id, (int)$draft->key) >= $limit) {
					return self::own_linode_limit_sentence($limit);
				}
			}
		}
		if ($ref === self::REF_STARTER) {
			require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_hosts_class.php'));
			if (ManagedHost::pick_for_provisioning('starter') === null) {
				return self::NO_ROOM_SENTENCE;
			}
		}
		// The per-buyer limit, while declining is free. The card is not known
		// here; activation checks it, and the account again (two lines in one
		// cart each pass this alone).
		if (self::mode_for_ref($ref) === 'operator' && !CustomerCloudProvision::hosted_limit_exempt($user_id)) {
			$limit = CustomerCloudProvision::hosted_site_limit();
			if (CustomerCloudProvision::hosted_sites_held($user_id, '', (int)$draft->key)['account'] >= $limit) {
				return self::limit_sentence($limit);
			}
		}
		return null;
	}

	/** The draft id a cart line or an order item's stored answers carry. */
	public static function draft_id_from(array $data): int {
		$answer = $data[ManagedSiteRequirement::FIELD] ?? 0;
		if (is_array($answer)) {
			$answer = $answer['answer'] ?? 0;
		}
		return (int)$answer;
	}

	/** A site this store sold: its notices tell its buyer (HostingBuyerNotices). */
	public function tellsBuyerOfEnding(OrderItem $order_item): bool {
		// A site this store sold: HostingBuyerNotices tells its buyer of a
		// cancel, the grace and the shutdown, and a site refused, discarded or
		// moved to its buyer's own account is told in that flow's own words.
		// A removed site's row counts: its subscription ends after it.
		$rows = new MultiCustomerCloudProvision(array('external_order_item_id' => (int)$order_item->key));
		foreach ($rows as $provision) {
			if ($provision->local_order_item() !== null) {
				return true;
			}
		}
		return false;
	}

	/**
	 * On the subscriptions page's cancel question: what happens to the site
	 * this line pays for. It runs to the end of the paid period, then the
	 * grace, then it is shut down; its backups, where it has any, are kept
	 * from the end of the period (HostedTrialSignals). (hosting_after_purchase S2)
	 */
	public function cancelNotice(OrderItem $order_item): string {
		// A PayPal cancel ends the subscription at once: there is no period
		// left for the site to run to (B29).
		if ($order_item->get_payment_source() === 'paypal') {
			return '';
		}
		$rows = new MultiCustomerCloudProvision(array('external_order_item_id' => (int)$order_item->key, 'deleted' => false));
		foreach ($rows as $provision) {
			if ($provision->local_order_item() === null || !$provision->is_operator_hosted()) {
				return '';
			}
			// Only the end of the paid period is published: the days a site
			// runs past it are ours to give, not a term (walkthrough 91).
			return 'Your site ' . $provision->get('cvp_domain') . ' keeps running to the end of that period, then it is '
				. 'shut down. ' . (NodeBackupShelf::of_site($provision)
					? 'Its backups are kept for ' . HostedTrialSignals::shelf_days()
						. ' days from the end of the period and can be restored with your recovery key.'
					: 'No backup of it is stored yet, and without one it cannot be restored. Download what you want to keep before then.');
		}
		return '';
	}

	public function fulfill(User $user, Product $product, OrderItem $order_item, Order $order, int $ref): array {
		// A failure here must never break the purchase: the order is paid.
		// Anything that stops the activation is written down and alerted with
		// the order item id, so a person can finish it.
		try {
			$provision = $this->activate_draft($user, $order_item, self::mode_for_ref($ref), $order,
				self::landing_for_ref($ref), self::plan_for_ref($ref));
		} catch (\Throwable $e) {
			$this->alert_activation_problem($user, $order_item, $e->getMessage() . self::bundle_line_note($order, $order_item));
			$provision = null;
		}
		if ($provision === null) {
			return array('ref_id' => null, 'label' => 'Server provisioning needs attention', 'labels' => null,
				'outcome' => 'subscription');
		}
		// The receipt reads the line as the subscription it is; without the
		// outcome a ref_id makes it an event registration.
		return array('ref_id' => (int)$provision->key,
			'label' => 'Server for ' . $provision->get('cvp_domain'), 'labels' => null,
			'outcome' => 'subscription',
			'after_purchase_message' => self::after_purchase_message($provision, $user, $product));
	}

	/**
	 * What the buyer is told on the confirmation page about this site, from
	 * what this order is: whose server it is on, whether its domain is one we
	 * register or one of theirs, whether a licence was bought with it, and
	 * whether it waits for a Linode connection before anything is built. The
	 * product's fixed message cannot know any of that, so it is not used.
	 */
	public static function after_purchase_message(CustomerCloudProvision $provision, ?User $buyer = null, ?Product $product = null): string {
		$domain = htmlspecialchars((string)$provision->get('cvp_domain'), ENT_QUOTES, 'UTF-8');
		$sites = '<a href="' . ManagedSiteDraft::SITES_URL . '">your sites page</a>';
		$own_server = ManagedSiteDraft::plan_of($provision) === 'own_linode';
		$password = '<p>Your admin password is shown on your sites page once, when the site is ready. We do not send it '
			. 'by email, and we do not keep a copy after you have seen it.</p>';

		// An order held for a person is not being built, so nothing below (the
		// build time, the records, the password) is said yet.
		$unconfirmed = ($buyer !== null && SmHosting::email_unconfirmed($buyer))
			? '<p><strong>One more thing:</strong> ' . SmHosting::email_unconfirmed_line($buyer) . '</p>' : '';
		if ((string)$provision->get('cvp_status') === 'held') {
			return '<p>Thank you. Before we build ' . ($domain !== '' ? $domain : 'your site') . ', a person here needs to '
				. 'look at this order. This happens now and then, for example when an account already has several sites. '
				. 'We email you within one working day, and ' . $sites . ' shows where it stands. Nothing more is needed '
				. 'from you now.</p>' . $unconfirmed;
		}
		if ((string)$provision->get('cvp_status') === 'pending_connect') {
			$out = '<p><strong>One step is left before ' . $domain . ' is built: connect your Linode account.</strong></p>'
				. '<p><a class="btn btn-primary" href="' . CustomerCloudConsumer::CONNECT_URL . '">Connect your Linode account</a></p>'
				. '<p>We ask Linode for permission to create servers, and nothing else. As soon as you connect, we create the '
				. 'server in your account and build the site on it, which takes ' . SmHosting::BUILD_TIME . '; we email you when it is '
				. 'ready. Linode bills you for the server. Nothing is built until you connect, and you can do it later from '
				. $sites . '.</p>';
		} else {
			$out = '<p>Thank you. ' . ($domain !== '' ? $domain : 'Your site') . ' is being built now'
				. ($own_server ? ', on a server in your own Linode account' : '') . '.</p>'
				. '<p>It takes ' . SmHosting::BUILD_TIME . '; we email you when it is ready, and you can watch the progress on '
				. $sites . '.</p>';
		}

		// The domain: one we register brings the registrar's own email, said
		// here so it is not taken for spam; one of the buyer's needs its DNS.
		if ((string)$provision->get('cvp_domain_source') === 'register') {
			$out .= '<p><strong>About your domain:</strong> ' . SmHosting::registrar_verify_line()
				. ' There are no DNS records for you to add.</p>';
		} elseif ($domain !== '') {
			$out .= '<p><strong>About your domain:</strong> there is one thing for you to do. Once the site is built, your '
				. 'sites page lists the DNS records to add where ' . $domain . ' is registered, all together.</p>';
		}
		$out .= $password;

		// A licence bought with the site is its own line on the order; what it is for is said here.
		$choice = (string)$provision->get('cvp_license_choice');
		if (BusinessLicense::buys($choice)) {
			$out .= '<p><strong>Your licence:</strong> the ' . htmlspecialchars(BusinessLicense::label($choice), ENT_QUOTES, 'UTF-8')
				. ' bought with this site covers it. Its key is on your sites page.</p>';
		} elseif (BusinessLicense::held_id($choice) > 0) {
			$out .= '<p><strong>Your licence:</strong> the business licence you already own covers this site. Its key is on '
				. 'your sites page.</p>';
		}

		// A buyer who has not confirmed their email cannot sign in again once they leave.
		return $out . $unconfirmed;
	}

	/**
	 * pending_payment -> ready, with the paid order item stamped.
	 *
	 * Idempotent on the order item: a second call for the same item returns
	 * the row the first one activated. Anything else that is not exactly a
	 * pending_payment draft owned by this buyer throws, and the caller alerts.
	 */
	private function activate_draft(User $user, OrderItem $order_item, string $hosting_mode, ?Order $order = null,
			string $landing = 'instance', string $plan = ''): ?CustomerCloudProvision {
		if (!$order_item->key || !$user->key) {
			throw new RuntimeException('The order item or the buyer could not be loaded.');
		}
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_accounts_class.php'));

		$existing = new MultiCustomerCloudProvision(array(
			'external_order_item_id' => (int)$order_item->key, 'deleted' => false));
		foreach ($existing as $row) {
			return $row;   // already activated — fulfill() can run more than once
		}

		$draft_id = self::draft_id_from((array)$order_item->get_raw_data());
		if ($draft_id <= 0) {
			throw new RuntimeException('The paid line carries no site draft id.');
		}
		$draft = new CustomerCloudProvision($draft_id, TRUE);
		if (!$draft->key || $draft->get('cvp_delete_time')) {
			throw new RuntimeException('Site draft #' . $draft_id . ' no longer exists.');
		}
		if ((int)$draft->get('cvp_usr_user_id') !== (int)$user->key) {
			throw new RuntimeException('Site draft #' . $draft_id . ' belongs to user #'
				. (int)$draft->get('cvp_usr_user_id') . ', not the buyer (#' . (int)$user->key . ').');
		}
		// The paid line names the freeze it was made from (cvp_freeze_token,
		// set only when the buyer saves the setup). A row reopened, re-saved or
		// swept back to draft since may not be what was paid for, and nothing
		// records what was. It is not built:
		// it fails closed holding the paid order item, so it is on the
		// operator's board and the buyer's page, and the draft sweep (which
		// skips a row with an order item) can never delete a paid site.
		$frozen = ManagedSiteRequirement::frozen_from((array)$order_item->get_raw_data());
		if ((string)$draft->get('cvp_status') !== 'pending_payment' || $frozen === ''
				|| $frozen !== (string)$draft->get('cvp_freeze_token')) {
			if (!$draft->is_pre_payment()) {
				throw new RuntimeException('Site draft #' . $draft_id . " is at '" . $draft->get('cvp_status')
					. "' and was not activated.");
			}
			$draft->set('cvp_external_order_item_id', (int)$order_item->key);
			$draft->fail('Paid for, but the buyer reopened or changed the site setup after it went into the cart, '
				. 'so what was paid for is not certain. Confirm the setup with the buyer, then Retry, or refund.');
			throw new RuntimeException('Site draft #' . $draft_id . ' failed at activation: ' . $draft->get('cvp_error'));
		}
		if ((string)($draft->get('cvp_landing') ?: 'instance') !== $landing
				|| ($plan !== '' && ManagedSiteDraft::plan_of($draft) !== $plan)) {
			throw new RuntimeException('Site draft #' . $draft_id . ' was set up for the '
				. ManagedSiteDraft::PLANS[ManagedSiteDraft::plan_of($draft)]['label']
				. ' plan, but the paid product is for another plan.');
		}

		// A slug or domain a live provision already holds fails the activation
		// closed: the row keeps the paid order item, so it is on the operator's
		// board, and the alert names it. The Continue check makes this rare; it
		// cannot make it impossible.
		$held = CustomerCloudProvision::held_by_live((string)$draft->get('cvp_domain'),
			(string)$draft->get('cvp_slug'), (int)$draft->key);
		if ($held !== null) {
			$draft->set('cvp_external_order_item_id', (int)$order_item->key);
			$draft->fail("Domain '" . $draft->get('cvp_domain') . "' (slug " . $draft->get('cvp_slug')
				. ') is already held by provision #' . $held->key . ' — manual resolution required.');
			throw new RuntimeException('Site draft #' . $draft_id . ' failed at activation: '
				. $draft->get('cvp_error'));
		}

		$draft->set('cvp_external_order_item_id', (int)$order_item->key);
		$draft->set('cvp_hosting_mode', $hosting_mode);
		// A licence the buyer already held is named on the site now. One that
		// went to another site since the charge check is an operator's matter,
		// not a reason to withhold a paid site.
		$licence_problem = BusinessLicense::attach_held($draft);
		if ($licence_problem !== '') {
			$this->alert_activation_problem($user, $order_item, 'the site is activated and goes ahead; only its licence '
				. 'needs a person: ' . $licence_problem . '. Ask the buyer which licence covers it.');
		}
		// Whose account the server is born on is known only now, so the draft
		// carries the encryption decision from here: a hosted birth's data root
		// is encrypted by us, where this management node offers it.
		if ($landing === 'instance' && CustomerCloudProvision::born_encrypted_by_default($hosting_mode)) {
			$draft->set('cvp_data_root_encrypted', true);
		}
		$draft->set('cvp_buyer_name',
			trim((string)$user->get('usr_first_name') . ' ' . (string)$user->get('usr_last_name')));
		if (trim((string)$draft->get('cvp_buyer_email')) === '') {
			$draft->set('cvp_buyer_email', (string)$user->get('usr_email'));
		}
		$over_limit = null;
		if ($hosting_mode === 'operator') {
			// The per-buyer limit, now that the card is known: past it, the paid
			// order waits for a person (hosted_abuse_response section 1).
			$fingerprint = '';
			if ($order !== null) {
				try {
					$fingerprint = (string)(self::card_fingerprint($order, $order_item) ?? '');
				} catch (\Throwable $e) {
					error_log('CustomerCloudFulfillment: card fingerprint for order item #' . $order_item->key . ': ' . $e->getMessage());
				}
			}
			$draft->set('cvp_card_fingerprint', $fingerprint !== '' ? $fingerprint : null);
			$over_limit = self::over_limit_reason((int)$user->key, $fingerprint, (int)$draft->key);
		}
		if ($over_limit !== null) {
			$draft->set('cvp_status', 'held');
			$draft->set('cvp_error', 'Held: ' . $over_limit . '. Approve it on the board, or Refuse it, which refunds and cancels what was bought for it.');
			$draft->save();
			$draft->load();
			$this->alert_activation_problem($user, $order_item, 'held for a person: ' . $over_limit);
			return $draft;
		}
		if ($landing === 'container' && !(int)$draft->get('cvp_mgh_managed_host_id')) {
			// The place is reserved now, at payment: the host counts it as
			// taken from this moment (ManagedHost::pick_for_provisioning). A
			// full fleet leaves it unreserved, and the Starter worker waits
			// for room and says so.
			require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_hosts_class.php'));
			// Recorded under the Starter place lock, so two payments for the
			// last place cannot both be given it (R2-2).
			if (ManagedHost::reserve_starter_place($draft) !== null) {
				require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionStarterSites.php'));
				ProvisionStarterSites::note_free_places();
			}
		}
		if ($hosting_mode === 'operator') {
			// Nothing to connect and nobody to ask: the instance is created in
			// the operator's default cloud account (CustomerCloudProvision stamps it).
			$draft->set('cvp_status', 'ready');
			// The hosted legs are owed from birth. Marking them pending here,
			// rather than when the site comes up, is what makes an operator
			// able to see a hosted provision whose mail never got set up.
			$draft->set('cvp_mail_state', 'pending');
		} else {
			// A buyer who already granted access skips the Connect wait entirely.
			// A grant that can carry the build: cca_status stays active after
			// a Linode grant expires.
			$account = CustomerCloudAccount::live_for_build((int)$user->key, 'linode');
			if ($account !== null) {
				$draft->set('cvp_cca_customer_cloud_account_id', $account->key);
				$draft->set('cvp_status', 'ready');
			} else {
				$draft->set('cvp_status', 'pending_connect');
			}
		}
		$draft->set('cvp_error', null);
		$draft->save();
		$draft->load();

		if ((string)$draft->get('cvp_domain_source') === 'register') {
			$this->file_domain_row($draft, $user, $order_item);
		}
		return $draft;
	}

	/** Tests only: stands in for Stripe when reading the paying card's fingerprint. */
	public static $fingerprint_stand_in = null;

	/** The paying card's fingerprint: the charge path's own helper, so a test's stand-in gateway answers. */
	private static function card_fingerprint(Order $order, OrderItem $order_item): ?string {
		if (is_callable(self::$fingerprint_stand_in)) {
			return (self::$fingerprint_stand_in)($order, $order_item);
		}
		$stripe = function_exists('_cart_charge_gateway') ? _cart_charge_gateway('StripeHelper') : new StripeHelper();
		return method_exists($stripe, 'card_fingerprint_for_order') ? $stripe->card_fingerprint_for_order($order, $order_item) : null;
	}

	/**
	 * Why a paid hosted order is held for a person, or null when it is not:
	 * the account's other hosted sites, then the card's, then a suspension or
	 * a disputed payment on either (HostedSuspensions::buyer_flag).
	 */
	public static function over_limit_reason(int $user_id, string $fingerprint, int $except_id): ?string {
		if (CustomerCloudProvision::hosted_limit_exempt($user_id)) {
			return null;
		}
		$limit = CustomerCloudProvision::hosted_site_limit();
		$held = CustomerCloudProvision::hosted_sites_held($user_id, $fingerprint, $except_id);
		if ($held['account'] >= $limit) {
			return 'the buyer\'s account already has ' . $held['account'] . ' hosted site(s), the limit is ' . $limit;
		}
		if ($fingerprint !== '' && $held['card'] >= $limit) {
			return 'the paying card already paid for ' . $held['card'] . ' hosted site(s) on any account, the limit is ' . $limit;
		}
		return HostedSuspensions::buyer_flag($user_id, $fingerprint);
	}

	/**
	 * A person releases a held order: it goes on exactly as an activation
	 * under the limit would have (ready, mail owed, the domain row filed).
	 */
	/**
	 * Retry setup for a paid site that never got a server: its activation
	 * runs again against its own paid line, after a person confirmed the
	 * setup with the buyer (hosting_after_purchase B18). A row failed closed
	 * at activation (a changed draft, a name another site held) never ran
	 * the rest of activation, so sending it straight to be built would build
	 * it with no hosting mode, no buyer, no mail leg and no domain row; and
	 * activation is safe to run again for one that did. The row is put back
	 * as the frozen draft its line names, so activation accepts it; whatever
	 * failed it before must have been put right, or it fails the same way.
	 * Returns the row as activation left it; throws with the reason.
	 */
	public static function rerun_activation(CustomerCloudProvision $prov): CustomerCloudProvision {
		$item = $prov->local_order_item();
		if ($item === null) {
			throw new RuntimeException('Its paid line is not in this site\'s store, so its activation cannot be run here.');
		}
		$product = new Product((int)$item->get('odi_pro_product_id'), TRUE);
		$user = new User((int)$prov->get('cvp_usr_user_id'), TRUE);
		$order = new Order((int)$item->get('odi_ord_order_id'), TRUE);
		if (!$product->key || !$user->key || !$order->key) {
			throw new RuntimeException('Its product, buyer or order can no longer be read.');
		}
		// The put-back and the activation are one transaction: a process that
		// died between them would leave a paid site looking like an unpaid
		// draft, which the draft sweep would in time delete (B32).
		$prov = DbConnector::transaction(function () use ($prov, $item, $user, $product, $order) {
			$prov->set('cvp_external_order_item_id', null);
			$prov->set('cvp_status', 'pending_payment');
			$prov->set('cvp_freeze_token', ManagedSiteRequirement::frozen_from((array)$item->get_raw_data()));
			$prov->set('cvp_error', null);
			$prov->save();
			$result = (new self())->fulfill($user, $product, $item, $order, (int)$product->get('pro_fulfillment_ref'));
			$prov = new CustomerCloudProvision((int)$prov->key, TRUE);
			if (($result['ref_id'] ?? null) === null && $prov->is_pre_payment()) {
				// Activation said why in its alert. A row it did not fail
				// closed again is put back on the board holding its line.
				$prov->set('cvp_external_order_item_id', (int)$item->key);
				$prov->fail('Retry setup ran its activation again and it did not finish; see the alert for why.');
			}
			return $prov;
		});
		if ((string)$prov->get('cvp_status') === 'failed') {
			throw new RuntimeException(trim((string)$prov->get('cvp_error')) ?: 'Its activation did not finish.');
		}
		return $prov;
	}

	public static function approve_held(CustomerCloudProvision $prov, int $by_user_id): void {
		if ((string)$prov->get('cvp_status') !== 'held') {
			throw new RuntimeException('Only a held provision can be approved.');
		}
		$prov->set('cvp_status', 'ready');
		$prov->set('cvp_mail_state', 'pending');
		$prov->set('cvp_error', null);
		$prov->save();
		$prov->load();
		error_log('CustomerCloudFulfillment: held provision #' . $prov->key . ' approved by user #' . $by_user_id);
		if ((string)$prov->get('cvp_domain_source') === 'register') {
			$user = new User((int)$prov->get('cvp_usr_user_id'), TRUE);
			$order_item = $prov->local_order_item();
			if ($order_item !== null) {
				(new self())->file_domain_row($prov, $user, $order_item);
			}
		}
	}

	/** Tests only: callable(OrderItem $line, string $note): float, in place of the refund at the payment provider. */
	public static $refund_stand_in = null;

	/**
	 * Every line of the order that this site's purchase put there: the
	 * hosting line, and with it the licence, the email and backups bundle and
	 * the domain's first year bought for this site. Another product in the
	 * same order is not this site's and is left alone. Empty for a site
	 * another store sold.
	 *
	 * @return OrderItem[]
	 */
	public static function site_lines(CustomerCloudProvision $prov): array {
		$paying = $prov->local_order_item();
		if ($paying === null) {
			return array();
		}
		$lines = array((int)$paying->key => $paying);
		$draft_id = (int)$prov->key;
		$domain = strtolower(trim((string)$prov->get('cvp_domain')));
		$domain_product_id = ManagedDomainIntake::domainProductId();
		foreach (new MultiOrderItem(array('order_id' => (int)$paying->get('odi_ord_order_id'))) as $item) {
			$data = (array)$item->get_raw_data();
			$named = self::draft_id_from($data) === $draft_id
				|| BusinessLicense::draft_id_from_line($data) === $draft_id
				|| JoineryServiceRequirement::draft_id_from($data) === $draft_id
				|| ($domain !== '' && $domain_product_id > 0 && (int)$item->get('odi_pro_product_id') === $domain_product_id
					&& strtolower(trim((string)($data['managed_domain']['answer'] ?? ''))) === $domain);
			if ($named) {
				$lines[(int)$item->key] = $item;
			}
		}
		return array_values($lines);
	}

	/**
	 * A person refuses a held order: every line bought for the site is
	 * refunded in full and its subscription cancelled, a licence bought with
	 * it is revoked, the buyer is emailed, and the row leaves the board. It
	 * built nothing, so nothing is left running. A refund that cannot be made
	 * stops the refusal with the order still on the board; pressing Refuse
	 * again carries on from the lines already refunded.
	 *
	 * @return array ['refunded' => float, 'emailed' => bool, 'lines' => int]
	 */
	public static function refuse_held(CustomerCloudProvision $prov, int $by_user_id): array {
		if ((string)$prov->get('cvp_status') !== 'held') {
			throw new RuntimeException('Only a held provision can be refused.');
		}
		$note = 'Refused: the order for ' . (string)$prov->get('cvp_domain') . ' was held for a person and not accepted.';
		$lines = self::site_lines($prov);
		$refunded = 0.0;
		foreach ($lines as $line) {
			try {
				$refunded += is_callable(self::$refund_stand_in)
					? (float)(self::$refund_stand_in)($line, $note)
					: $line->refund_in_full($note);
			} catch (\Throwable $e) {
				throw new RuntimeException('Refuse stopped, and the order is still on the board: the refund of '
					. $line->buyer_label() . ' was not made (' . $e->getMessage() . ').'
					. ($refunded > 0 ? ' ' . ManagedSiteDraft::money(number_format($refunded, 2, '.', '')) . ' was refunded before that.' : '')
					. ' Put it right and press Refuse again.');
			}
			// What the line bought is given back with its price (a free line
			// had no refund to do it).
			$line->revoke_ownerships();
		}
		$prov->set('cvp_error', 'Refused by user #' . $by_user_id . ' (held for a person).');
		$prov->save();
		$emailed = HostingBuyerNotices::tell_refused($prov, $refunded);
		$prov->soft_delete();
		error_log('CustomerCloudFulfillment: held provision #' . $prov->key . ' refused by user #' . $by_user_id
			. ', ' . number_format($refunded, 2, '.', '') . ' refunded over ' . count($lines) . ' line(s)');
		return array('refunded' => $refunded, 'emailed' => $emailed, 'lines' => count($lines));
	}

	/**
	 * The registration row the domain pipeline works from, created from the
	 * draft's sealed registrant and frozen quote — exactly the row the
	 * checkout-time intake used to file. Idempotent on the order item.
	 *
	 * A failure here does not undo the activation: the site is still owed.
	 * It is alerted, because the commonest cause is two buyers racing for
	 * the same name — the loser hits the unique constraint after paying.
	 */
	private function file_domain_row(CustomerCloudProvision $draft, User $user, OrderItem $order_item): void {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/registered_domains_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ManagedDomainIntake.php'));
		try {
			$existing = new MultiRegisteredDomain(array(
				'external_order_item_id' => (int)$order_item->key, 'deleted' => false));
			foreach ($existing as $row) {
				return;
			}
			$registrant = $draft->open_registrant();
			if (!is_array($registrant) || trim((string)($registrant['email'] ?? '')) === '') {
				throw new RuntimeException('the sealed registrant block on the draft cannot be read');
			}
			$registrar = ManagedDomainIntake::registrar();
			$row = new RegisteredDomain(NULL);
			$row->set('rdm_registrar', $registrar ? $registrar::getKey() : 'namecheap');
			$row->set('rdm_domain', (string)$draft->get('cvp_domain'));
			$row->set('rdm_usr_user_id', (int)$user->key);
			$row->set('rdm_external_order_item_id', (int)$order_item->key);
			$row->set('rdm_buyer_email', (string)$user->get('usr_email'));
			$row->set('rdm_price_paid', number_format((float)$draft->get('cvp_domain_quote'), 2, '.', ''));
			$row->set('rdm_status', RegisteredDomain::STATUS_PENDING);
			$row->set('rdm_graduation_state', RegisteredDomain::GRAD_OPERATOR);
			$row->seal_registrant($registrant);
			$row->prepare();
			$row->save();
			// One copy of a home address, on the row that registers with it.
			$draft->set('cvp_registrant_sealed', null);
			$draft->save();
		} catch (\Throwable $e) {
			error_log('CustomerCloudFulfillment: could not file the domain row for order item #'
				. $order_item->key . ': ' . $e->getMessage());
			$this->alert_activation_problem($user, $order_item,
				'The site was activated but its domain ' . $draft->get('cvp_domain')
				. ' could not be queued for registration: ' . $e->getMessage()
				. "\nNothing is registered and nothing will retry on its own. If the name was taken by "
				. 'another order in the same moment, the buyer needs a refund or an alternate name.');
		}
	}

	/** A paid order that could not be activated is a person's task, never silent. Protected: the mail edge a test double intercepts. */
	/**
	 * When the site that failed to activate was bought with the email and
	 * backups bundle, the bundle's line in the same order, so the person who
	 * refunds the site cancels that subscription too (own_linode_we_install B5).
	 */
	private static function bundle_line_note(?Order $order, OrderItem $order_item): string {
		$draft_id = self::draft_id_from((array)$order_item->get_raw_data());
		if ($order === null || !$order->key || $draft_id <= 0 || !class_exists('MultiOrderItem')) {
			return '';
		}
		foreach (new MultiOrderItem(array('order_id' => (int)$order->key)) as $item) {
			if (JoineryServiceRequirement::draft_id_from((array)$item->get_raw_data()) === $draft_id) {
				return ' The same order also bought email and backups for this site (order item #' . (int)$item->key
					. ', a subscription): cancel it with the refund.';
			}
		}
		return '';
	}

	protected function alert_activation_problem(User $user, OrderItem $order_item, string $reason): void {
		$line = 'CustomerCloudFulfillment: order item #' . $order_item->key . ' (buyer '
			. $user->get('usr_email') . '): ' . $reason;
		error_log($line);
		try {
			require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
			require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionManagedDomains.php'));
			$to = ProvisionManagedDomains::resolve_alert_recipient();
			if ($to === '') {
				return;
			}
			$body = "A paid hosting order (Managed, Starter or On your own Linode) could not be activated.\n\n"
				. 'Order item: ' . $order_item->key . "\n"
				. 'Buyer: ' . $user->get('usr_email') . "\n"
				. 'Reason: ' . $reason . "\n\n"
				. "The buyer has paid. Look at the provision on /admin/server_manager and resolve it with them.\n";
			EmailSender::sendText($to, '[hosting] Paid but not activated: order item #' . $order_item->key, $body);
		} catch (\Throwable $e) {
			error_log('CustomerCloudFulfillment: activation alert also failed: ' . $e->getMessage());
		}
	}

	public function displayReference(int $ref): string {
		return '';
	}
}
