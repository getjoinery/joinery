<?php
/**
 * The plans page (/pricing): every active subscription tier with what is on
 * offer for it, from the plugin that sells tiers (TierOfferRegistry).
 *
 * Not a page while the pricing_page setting is off (the route's gate) or no
 * plugin offers tiers.
 *
 * Input: page = 'year' for yearly prices; anything else is monthly.
 *
 * Page variables:
 *   period  'month' | 'year'
 *   plans   list of offers (TierOfferRegistry), each with 'tier' (the
 *           SubscriptionTier) and 'tier_name' added, in tier order
 *   notice  HTML from the provider to show above the plans, or null
 *
 * @version 1.0.2 - with no live offer the page answers LogicResult::not_found()
 * @version 1.0.1 - the list is TierOfferRegistry::plans()
 * @version 1.0.0
 */
function pricing_logic(array $input): LogicResult {
	if (!TierOfferRegistry::isLive()) {
		return LogicResult::not_found();
	}

	$period = (($input['page'] ?? '') === 'year') ? 'year' : 'month';
	$user_id = SessionControl::get_instance()->get_user_id() ?: null;

	$plans = TierOfferRegistry::plans($period, $user_id ? (int)$user_id : null);

	// A notice is one visitor's (a coupon that just applied): a page showing
	// it is never cached, or every visitor would see it.
	$notice = TierOfferRegistry::notice();
	if ($notice !== null) {
		StaticPageCache::skipThisRequest();
	}

	return LogicResult::render(array(
		'period' => $period,
		'plans'  => $plans,
		'notice' => $notice,
	));
}
