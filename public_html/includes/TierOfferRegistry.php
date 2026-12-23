<?php
/**
 * TierOfferRegistry — what a member can buy for each subscription tier, for
 * core's pricing page (/pricing), from the one plugin that sells tiers.
 *
 * Core lists the tiers; the provider says, for each, what is on offer and
 * where to go for it. Core never names the plugin that sells them. The plugin
 * declares the provider in its plugin.json:
 *
 *     "contracts": { "tier_offers": [
 *         { "class": "TierBilling", "offers": "tierOffers", "notice": "tierNotice", "live": "sellsTiers", "paid": "paidTier" } ] }
 *
 * Each names a public static method of the class:
 *     offers  (SubscriptionTier $tier, string $period, ?int $user_id): array
 *     notice  (): ?string   optional: a notice above the plans (HTML)
 *     live    (): bool      optional: whether the plugin sells tiers right now;
 *                           without it, it does whenever it is active
 *     paid    (int $user_id): ?SubscriptionTier   optional: the highest tier the member pays for or bought
 *
 * Each offer:
 *     name          string  the plan's name
 *     summary       string  a short line (HTML, the product's short description)
 *     description   string  HTML
 *     price         string  formatted, no period
 *     period_suffix string  e.g. '/month'
 *     url           string  where the button goes
 *     action        string  buy | switch | current
 *
 * $period is 'month' or 'year'. For a visitor, or a member with no
 * subscription, every offer is 'buy'. For a subscriber, the current tier's
 * offer is 'current' and the others are 'switch'.
 *
 * One provider at a time: the first declared one that is live. register() is
 * for a test's stand-in, which is the provider while it is registered.
 *
 * @version 1.3.0 - paidTier(): the tier a member pays for, for the admin page that gives one by hand
 * @version 1.2.0 - the provider is declared in plugin.json (contract tier_offers); no bootstrap is loaded
 * @version 1.1.0 - plans(): every active tier's offers, for any page that lists them
 * @version 1.0.0
 */
class TierOfferRegistry {

	/** @var callable|null */
	private static $offers = null;

	/** @var callable|null */
	private static $notice = null;

	/** @var callable|null */
	private static $paid = null;

	public static function register(callable $offers, ?callable $notice = null, ?callable $paid = null): void {
		self::$offers = $offers;
		self::$notice = $notice;
		self::$paid = $paid;
	}

	/** @var array{0:int,1:?callable,2:?callable,3:?callable}|null the declared provider found, with the reader's generation it was read at */
	private static $declared = null;

	/** Whether a plugin offers tiers right now. */
	public static function hasProvider(): bool {
		return self::provider()[0] !== null;
	}

	/**
	 * The provider: [offers, notice, paid]. The one registered in code, else
	 * the first declared one that says it is live.
	 *
	 * @return array{0:?callable,1:?callable,2:?callable}
	 */
	private static function provider(): array {
		if (self::$offers !== null) {
			return array(self::$offers, self::$notice, self::$paid);
		}
		if (self::$declared !== null && self::$declared[0] === PluginContracts::generation()) {
			return array(self::$declared[1], self::$declared[2], self::$declared[3]);
		}
		$found = array(null, null, null);
		try {
			foreach (PluginContracts::entries('tier_offers') as $entry) {
				$offers = PluginContracts::callableOf($entry, 'offers');
				if ($offers === null) {
					continue;
				}
				if (isset($entry['live'])) {
					$live = PluginContracts::callableOf($entry, 'live');
					if ($live === null || !call_user_func($live)) {
						continue;
					}
				}
				$found = array($offers, isset($entry['notice']) ? PluginContracts::callableOf($entry, 'notice') : null,
					isset($entry['paid']) ? PluginContracts::callableOf($entry, 'paid') : null);
				break;
			}
		} catch (\Throwable $e) {
			// The plans page is not a page, and nothing links to it.
			error_log('[TierOfferRegistry] the declared provider could not be read: ' . $e->getMessage());
			return array(null, null, null);
		}
		self::$declared = array(PluginContracts::generation(), $found[0], $found[1], $found[2]);
		return $found;
	}

	/** Whether /pricing is a page: the pricing_page setting is on and a provider registered. */
	public static function isLive(): bool {
		return (bool)Globalvars::get_instance()->get_setting('pricing_page') && self::hasProvider();
	}

	/** The address of the plans page while it is live, else null. */
	public static function plansUrl(): ?string {
		return self::isLive() ? '/pricing' : null;
	}

	/**
	 * The offers for one tier.
	 *
	 * @return array list of offers (see the class comment); empty with no provider
	 */
	public static function offers(SubscriptionTier $tier, string $period, ?int $user_id): array {
		$offers = self::provider()[0];
		if ($offers === null) {
			return array();
		}
		$period = $period === 'year' ? 'year' : 'month';
		return array_values((array)call_user_func($offers, $tier, $period, $user_id));
	}

	/**
	 * Every active tier's offers, in tier order, each with 'tier' (the
	 * SubscriptionTier) and 'tier_name' added. Empty with no provider. For any
	 * page that lists plans, whether or not /pricing is shown.
	 */
	public static function plans(string $period, ?int $user_id): array {
		if (!self::hasProvider()) {
			return array();
		}
		$plans = array();
		foreach (MultiSubscriptionTier::GetAllActive() as $tier) {
			foreach (self::offers($tier, $period, $user_id) as $offer) {
				$offer['tier'] = $tier;
				$offer['tier_name'] = (string)($tier->get('sbt_display_name') ?: $tier->get('sbt_name'));
				$plans[] = $offer;
			}
		}
		return $plans;
	}

	/** The provider's notice above the plans (HTML), or null. */
	public static function notice(): ?string {
		$provider = self::provider();
		if ($provider[0] === null || $provider[1] === null) {
			return null;
		}
		$notice = call_user_func($provider[1]);
		return is_string($notice) && $notice !== '' ? $notice : null;
	}

	/** The highest tier the member pays for or bought, or null: also with no provider that says. */
	public static function paidTier(int $user_id): ?SubscriptionTier {
		$paid = self::provider()[2];
		return $paid === null ? null : call_user_func($paid, $user_id);
	}

	/** Forget the provider registered in code and the declared one found (tests). */
	public static function forget(): void {
		self::$offers = null;
		self::$notice = null;
		self::$paid = null;
		self::$declared = null;
	}
}
