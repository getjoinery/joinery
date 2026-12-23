<?php
/**
 * Logic for the configure page (/profile/server_manager/configure).
 *
 * The one page where a buyer describes the Managed site they want: the domain
 * (theirs, or one we register for them), the site's name, where it lives, and
 * the admin email. Nothing about the site is asked in the cart.
 *
 * Two steps, so the cart is entered by the store's own path and nothing is
 * faked:
 *
 *   1. Save and continue — the form's submit. Validates the whole draft
 *      (ManagedSiteDraft::save_and_freeze), freezes it at pending_payment and
 *      renders the summary with step 2.
 *   2. Continue to payment — a single button posting the frozen draft's id at
 *      the Managed product's URL, where product_logic adds the line (and the
 *      domain-year line from the frozen quote) and sends the buyer to the cart.
 *
 * Edit on a frozen draft returns it to draft. The cart line, if still there,
 * is stale from that moment and the charge refuses it — the page says so
 * before the buyer confirms. Delete removes a draft; a paid site is never
 * deletable here.
 *
 * @version 1.9 - the bundle's box stays unticked when a refused save is drawn again
 * @version 1.8 - a setup only partly in the cart is dropped and offered for payment again (ManagedSiteDraft::in_cart_whole)
 * @version 1.7 - who the site is for: the licences on sale and the unused ones the buyer holds, and the summary's licence
 * @version 1.6 - an own-Linode summary offers payment straight away; the Linode connection comes after payment
 * @version 1.5 - the summary gets price_table (lines with totals)
 * @version 1.4 - On your own Linode (specs/own_linode_we_install.md): the summary shows Connect until the buyer's
 *                Linode grant can carry the build, then Continue to checkout; the bundle's price for the form
 * @version 1.3 - the buyer picks a plan (Starter or Managed); the price and the payment button follow the row's plan
 * @version 1.2 - the availability check reveals the registrant's details (md_registrant) on a free name
 * @version 1.1 - a visitor without a session goes to the start page (step 1, the account), and the
 *                page carries the step strip
 * @version 1.0 - specs/managed_hosting_phase1_purchase.md §4.1, §4.2
 */

function profile_configure_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/ManagedSiteDraft.php'));

	$self_url = ManagedSiteDraft::CONFIGURE_URL;
	$self_regex = '/\/profile\/server_manager\/configure/';

	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();
	if (!$user_id) {
		// Step 1 is the account. The start page says so and offers sign-in
		// and sign-up side by side; both land back here.
		return LogicResult::redirect(ManagedSiteDraft::START_URL);
	}
	$user = new User($user_id, TRUE);

	$is_post = (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST');
	$action = $is_post ? (string)($input['action'] ?? '') : '';

	$row = null;
	$wanted = (int)($input['cvp_customer_cloud_provision_id'] ?? 0);
	if ($wanted > 0) {
		$row = ManagedSiteDraft::load_for_user($wanted, $user_id);
		if ($row === null) {
			$session->save_message(new DisplayMessage(
				'That site setup is not one of yours, or it is already paid for.',
				'Error', '/\/profile\/server_manager/', DisplayMessage::MESSAGE_ERROR,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
			return LogicResult::redirect(ManagedSiteDraft::SITES_URL);
		}
	}

	// ---- Actions (POST only; a link never changes a draft) ----------------

	if ($action === 'edit' && $row !== null) {
		ManagedSiteDraft::unfreeze($row);
		return LogicResult::redirect($self_url . '?cvp_customer_cloud_provision_id=' . (int)$row->key);
	}

	if ($action === 'delete' && $row !== null) {
		ManagedSiteDraft::delete($row);
		$session->save_message(new DisplayMessage('The site setup for ' . htmlspecialchars($row->get('cvp_domain'))
			. ' has been removed.', 'Removed', '/\/profile\/server_manager/',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		return LogicResult::redirect(ManagedSiteDraft::SITES_URL);
	}

	$errors = array();
	if ($action === 'save') {
		if ($row !== null && (string)$row->get('cvp_status') === 'pending_payment') {
			// A frozen row is edited through Edit, never by a re-submit that
			// slipped past the summary page.
			return LogicResult::redirect($self_url . '?cvp_customer_cloud_provision_id=' . (int)$row->key);
		}
		$result = ManagedSiteDraft::save_and_freeze($row, $input, $user);
		if (empty($result['errors'])) {
			return LogicResult::redirect($self_url . '?cvp_customer_cloud_provision_id=' . (int)$result['row']->key);
		}
		$errors = $result['errors'];
	}

	// ---- Render ------------------------------------------------------------

	$product = $row !== null ? ManagedSiteDraft::product_for_row($row) : null;
	$plans = ManagedSiteDraft::offered_plans();
	$plan_prices = array();
	foreach ($plans as $plan => $def) {
		$plan_prices[$plan] = ManagedSiteDraft::price_sentence($def['product']);
	}
	$mode = ($row !== null && (string)$row->get('cvp_status') === 'pending_payment') ? 'summary' : 'form';

	// The form shows what was posted when it failed, the row when it exists,
	// and the account's details for a brand-new draft.
	$values = ManagedSiteDraft::form_values($row, $user);
	if ($action === 'save') {
		foreach ($values as $field => $unused) {
			if (array_key_exists($field, $input)) {
				$values[$field] = (string)$input[$field];
			}
		}
		// An unticked box is not posted, so its absence is the answer.
		$values['with_services'] = empty($input['with_services']) ? '' : '1';
		foreach (array_keys(ManagedDomainIntake::CONTACT_FIELDS) as $field) {
			if (array_key_exists($field, $input)) {
				$values[$field] = (string)$input[$field];
			}
		}
	}

	$regions = ManagedSiteDraft::regions();

	// On your own Linode, the buyer pays first and connects their Linode
	// account afterwards, from Your Sites.
	$own_linode = $row !== null && ManagedSiteDraft::plan_of($row) === 'own_linode';
	$bundle = JoineryServicesFulfillment::bundle_offer();

	// Who the site is for: the licences on sale, and those the buyer already
	// holds that no other site uses, as choice => label.
	$licence_held = array();
	foreach (BusinessLicense::unused_by($user_id, $row ? (int)$row->key : 0) as $own) {
		$licence_held[BusinessLicense::HELD_PREFIX . (int)$own->key] = 'Use my '
			. BusinessLicense::label(BusinessLicense::kind_of_tag((string)$own->get('own_tag')))
			. ', bought ' . $own->get_local('own_create_time', 'M j, Y');
	}

	return LogicResult::render(array(
		'session'          => $session,
		'licence_offers'   => BusinessLicense::offers(),
		'licence_held'     => $licence_held,
		'licence_line'     => $row ? BusinessLicense::site_line($row) : '',
		'mode'             => $mode,
		'row'              => $row,
		'errors'           => $errors,
		'values'           => $values,
		'regions'          => $regions,
		'sellable'         => ManagedDomainIntake::sellable(),
		'offered_tlds'     => DomainRegistrarRegistry::offeredTldsPhrase(),
		'product'          => $product,
		'plans'            => $plans,
		'plan_prices'      => $plan_prices,
		'plan_label'       => $row !== null ? ManagedSiteDraft::PLANS[ManagedSiteDraft::plan_of($row)]['label'] : '',
		'plans_sentence'   => ManagedSiteDraft::plans_sentence(),
		'price_sentence'   => ManagedSiteDraft::price_sentence($product),
		'domain_sentence'  => $row ? ManagedSiteDraft::domain_sentence($row) : '',
		'payment_form'     => ($row && $mode === 'summary')
			? ManagedSiteDraft::payment_form($row, $product, $own_linode ? 'Continue to checkout' : 'Continue to payment') : '',
		'own_linode'       => $own_linode,
		'bundle_price'     => $bundle !== null ? (string)$bundle['price'] : '',
		'price_table'      => ($row && $mode === 'summary') ? ManagedSiteDraft::price_table($row, $product, $bundle) : null,
		'in_cart'          => ($row && $mode === 'summary') ? ManagedSiteDraft::in_cart_whole($row) : false,
		'availability_html'  => ManagedDomainIntake::availabilityScript('cvp_domain', 'managed_domain_status',
			'cvp_domain_source', 'register', 'md_registrant'),
		// The form is step 2; the summary, whose one button is Continue to
		// payment, is the start of step 3.
		'steps_html'       => ManagedSiteDraft::steps_html($mode === 'summary' ? 3 : 2),
	));
}
