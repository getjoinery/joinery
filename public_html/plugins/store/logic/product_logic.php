<?php
/**
 * @version 1.9 - a line is edited only on its own product's page, whose questions its answers are
 * @version 1.8 - a refused product, companion line or donation leaves the cart as it was
 * @version 1.7 - a donation typed while editing a line is added like one typed on a new line, unless the cart holds that
 *                amount already
 * @version 1.6 - buying the donation product itself with an amount typed adds one line, not two; an amount of 0 adds none
 * @version 1.5 - a donation line is added at the donation product's own version
 * @version 1.4 - a product kept for a subscription tier (tier_access) is not added to the cart by someone without it
 * @version 1.3 - a cart refusal shows its own link (form_error_is_html)
 * @version 1.2 - store page addresses come from the store's area words (StoreAddress), never written here
 * @version 1.1 - a refused form (a requirement, the amount, the cart) shows the product page again with the
 *   reason above the form and the buyer's answers kept, not an error page
 */
function product_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/store/includes/ShoppingCart.php'));
	require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/questions_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/products_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/product_versions_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/product_requirements_class.php'));
	require_once(PathHelper::getIncludePath('plugins/store/data/product_requirement_instances_class.php'));

	$session = SessionControl::get_instance();
	$page_vars = [];
	$page_vars['session'] = $session;

	$settings = Globalvars::get_instance();
	$page_vars['settings'] = $settings;
	if(!$settings->get_setting('products_active')){
		return LogicResult::error('This feature is turned off');
	}

	$product = null;
	if (!empty($input['slug'])) {
		$product = Product::get_by_link($input['slug']);
	} elseif (!empty($input['product_id'])) {
		$product_id = LibraryFunctions::fetch_variable_local($input, 'product_id', NULL, TRUE, 'Product ID is required', TRUE, 'int');
		$product = new Product($product_id, TRUE);
	}
	if (!$product || !$product->key) {
		return LogicResult::not_found();
	}

	if(!empty($input['product_version_id'])){
		$product_version_id = LibraryFunctions::fetch_variable_local($input, 'product_version_id', NULL, FALSE, '', TRUE, 'int');
		$product_version = new ProductVersion($product_version_id, TRUE);
		$page_vars['product_version'] = $product_version;
	}
	else {
		// If no specific version requested, get the first active version
		$product_versions = $product->get_product_versions(TRUE);
		if ($product_versions && count($product_versions) > 0) {
			$page_vars['product_version'] = $product_versions->get(0);
		} else {
			$page_vars['product_version'] = null;
		}
	}

	// An active product, or one this person may read anyway (inactive or deleted).
	if (!PublicRows::mayView($product, $session)) {
		return LogicResult::not_found();
	}
	$page_vars['product'] = $product;

	// Kept for a subscription tier: the page shows the tier prompt in place of
	// the description and the form, and a form sent anyway adds nothing.
	$page_vars['tier_access'] = $product->authenticate_tier($session);

	$page_vars['currency_symbol'] = CurrencyHelper::symbol(strtolower($settings->get_setting('site_currency'))) ?? '$';

	$page_vars['display_empty_form'] = TRUE;

	if ($session->get_user_id()) {
		$user = new User($session->get_user_id(), TRUE);
	}
	else{
		$user = NULL;
	}
	$page_vars['user'] = $user;

	// Own-once products: a viewer who already owns this sees "you already own
	// this" where the buy controls would be. Anonymous viewers see the normal
	// buy button — we do not know who they are, and checkout is the authority.
	$ownership_tag = trim((string)$product->get('pro_ownership_tag'));
	$page_vars['already_owned'] = ($ownership_tag !== '' && $user && !Ownership::is_each_tag($ownership_tag)
		&& Ownership::user_owns($user->key, $ownership_tag));

	// The line a request edits, when it is a line of this page's product. What the
	// buyer answers here are this product's questions, so another product's line
	// is never written from them; and a line's number is used again once it is
	// gone, so an old tab can name one honestly.
	$own_line = function ($index) use ($product) {
		$line = $index === null ? null : ShoppingCart::current()->get_item(intval($index));
		return $line !== null && (int)$line[1]->key === (int)$product->key ? $line : null;
	};

	// Handle edit_item mode: pre-fill form with existing cart item data
	$edit_item_index = isset($input['edit_item']) ? intval($input['edit_item']) : null;
	if ($edit_item_index !== null && empty($_POST)) {
		$cart_item = $own_line($edit_item_index);
		if ($cart_item) {
			$page_vars['edit_item_index'] = $edit_item_index;
			$page_vars['prefill_data'] = $cart_item[2]; // form_data is element [2]
		}
	}

	// A refused form comes back to this page with the reason above the form
	// and what the buyer typed still in it, never as an error page that loses
	// the form. The reason is the store's or a requirement's own sentence.
	$refused = function (string $message, bool $is_html = false) use (&$page_vars, $input, $own_line): LogicResult {
		$page_vars['form_error'] = $message;
		$page_vars['form_error_is_html'] = $is_html;
		$page_vars['prefill_data'] = $_POST;
		if ($own_line($input['edit_item_index'] ?? null) !== null) {
			$page_vars['edit_item_index'] = intval($input['edit_item_index']);
		}
		$page_vars['cart'] = ShoppingCart::current();
		return LogicResult::render($page_vars);
	};

	if (!empty($_POST) && $page_vars['tier_access']['allowed']) {

		try {
			list($form_data, $display_data) = $product->validate_form($_POST, $session);
		}
		catch (BasicProductRequirementException | DisplayableErrorMessage | DisplayableErrorMessageNoLog $e) {
			return $refused($e->getMessage());
		}

		// A requirement may contribute companion lines priced from the buyer's
		// own validated answers — a registered domain's one-year fee, say. The
		// store never learns what those lines are for: the requirement returns
		// a product id and the form data that prices it, and both are derived
		// server-side.
		$companion_lines = function ($form_data) use ($product) {
			$lines = array();
			foreach ($product->get_product_requirements() as $requirement) {
				foreach ($requirement->extra_cart_lines($form_data, $product) as $line) {
					$line_product_id = (int)($line['product_id'] ?? 0);
					if ($line_product_id <= 0) {
						continue;
					}
					$line_product = new Product($line_product_id, TRUE);
					if (!$line_product->key) {
						error_log('product_logic: ' . get_class($requirement) . ' asked for cart line '
							. 'product #' . $line_product_id . ', which does not load — line skipped.');
						continue;
					}
					$line_data = (array)($line['form_data'] ?? array());
					if (empty($line_data['product_version'])) {
						// A companion product has one version; the requirement
						// names a product, not a SKU. Resolving it here is also
						// what keeps a parent's version id from leaking onto a
						// line it does not belong to.
						$line_versions = $line_product->get_product_versions(TRUE);
						if (!$line_versions || count($line_versions) === 0) {
							error_log('product_logic: cart line product #' . $line_product_id
								. ' has no active version — line skipped.');
							continue;
						}
						$line_data['product_version'] = $line_versions->get(0)->key;
					}
					$lines[] = array('product' => $line_product, 'form_data' => $line_data);
				}
			}
			return $lines;
		};

		// The donation typed beside a purchase is a line of its own product: at
		// that product's version, never the one picked for the product being
		// bought. An amount typed on the donation product's own page prices that
		// line; it is no second donation.
		$add_donation = function (ShoppingCart $cart, bool $unless_held) use ($product, $settings, $form_data) {
			$amount = (float)Product::buyer_amount($form_data['user_price'] ?? '');
			if ($amount <= 0 || $product->is_optional_donation()) {
				return;
			}
			$donation_id = (int)$settings->get_setting('store_optional_donation_product_id');
			$donation = $donation_id > 0 ? Product::GetByColumn('pro_product_id', $donation_id) : null;
			$donation_version = $donation ? $donation->get_product_versions(TRUE)->first() : null;
			if (!$donation_version) {
				error_log('product_logic: buyer entered a donation amount but '
					. ($donation ? 'donation product #' . $donation_id . ' has no active version'
						: 'store_optional_donation_product_id names no product') . ' — donation skipped.');
				return;
			}
			if ($unless_held) {
				foreach ($cart->items as $cart_item) {
					if ((int)$cart_item[1]->key === (int)$donation->key && abs((float)$cart_item[3] - $amount) < 0.005) {
						return;
					}
				}
			}
			$cart->add_item($donation, array_merge($form_data, array('product_version' => $donation_version->key)));
		};

		try {
			$cart = ShoppingCart::current();

			// The product, its companion lines and the donation go in together:
			// a refusal of any one leaves the cart as the buyer had it.
			$cart->all_or_nothing(function () use ($cart, $product, $form_data, $input, $companion_lines, $add_donation, $own_line) {
				// An edit of a line that is there and is this product's; any other
				// is a new line, with all that adding one asks.
				$edit_index = isset($input['edit_item_index']) ? intval($input['edit_item_index']) : null;
				if ($own_line($edit_index) !== null) {
					// The companion lines this item contributed were priced from the
					// answers being replaced. Editing the parent without them would
					// leave the cart charging for the buyer's previous answer — a
					// different domain, at a different price — so the old ones come
					// out before the new ones go in. They are found by matching the
					// exact form data the requirement produced from the OLD answers,
					// so another item's identical companion line is never touched.
					// That matching is load-bearing on extra_cart_lines() being
					// deterministic for identical form data — a requirement that
					// varied its output for the same answers would strand its own
					// old line here.
					$stale = $companion_lines($cart->get_item($edit_index)[2]);
					$cart->update_item($edit_index, $form_data);
					foreach ($stale as $line) {
						foreach ($cart->items as $key => $cart_item) {
							if ((int)$cart_item[1]->key !== (int)$line['product']->key) {
								continue;
							}
							$matches = true;
							foreach ($line['form_data'] as $name => $value) {
								if (!array_key_exists($name, $cart_item[2]) || $cart_item[2][$name] != $value) {
									$matches = false;
									break;
								}
							}
							if ($matches) {
								$cart->remove_item($key);
								break;
							}
						}
					}
					foreach ($companion_lines($form_data) as $line) {
						$cart->add_item($line['product'], $line['form_data']);
					}
					// The box is empty on an edit, so an amount in it was typed just
					// now; one the cart already holds is that donation typed again.
					$add_donation($cart, true);
				} else {
					// New item — add to cart.
					$add_donation($cart, false);
					$cart->add_item($product, $form_data);
					foreach ($companion_lines($form_data) as $line) {
						$cart->add_item($line['product'], $line['form_data']);
					}
				}
			});
		}
		catch (ShoppingCartException $e) {
			return $refused($e->getMessage(), true); // the cart's own sentences carry their own escaped markup
		}

		$settings = Globalvars::get_instance();
		$dest = $settings->get_setting('cart_intermediate_page') ? StoreAddress::get('cart', 'cart') : StoreAddress::get('cart', 'checkout');
		return LogicResult::redirect($dest);
	}

	$page_vars['cart'] = ShoppingCart::current();

	return LogicResult::render($page_vars);
}
?>