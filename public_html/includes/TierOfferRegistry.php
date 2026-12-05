<?php
/**
 * TierOfferRegistry — what a member can buy for each subscription tier, for
 * core's pricing page (/pricing), from the one plugin that sells tiers.
 *
 * Core lists the tiers; the provider says, for each, what is on offer and
 * where to go for it. Core never names the plugin that sells them. The store
 * registers from its bootstrap while subscriptions are on.
 *
 *     TierOfferRegistry::register(
 *         function (SubscriptionTier $tier, string $period, ?int $user_id): array { ... },
 *         function (): ?string { ... }   // optional: a notice above the plans (HTML)
 *     );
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
 * One provider at a time: a second register() replaces the first.
 *
 * @version 1.1.0 - plans(): every active tier's offers, for any page that lists them
 * @version 1.0.0
 */
class TierOfferRegistry {

	/** @var callable|null */
	private static $offers = null;

	/** @var callable|null */
	private static $notice = null;

	public static function register(callable $offers, ?callable $notice = null): void {
		self::$offers = $offers;
		self::$notice = $notice;
	}

	/** Whether a plugin offers tiers (it registers only while it sells them). */
	public static function hasProvider(): bool {
		if (class_exists('PluginBootstraps')) {
			PluginBootstraps::load();
		}
		return self::$offers !== null;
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
		if (!self::hasProvider()) {
			return array();
		}
		$period = $period === 'year' ? 'year' : 'month';
		return array_values((array)call_user_func(self::$offers, $tier, $period, $user_id));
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
		if (!self::hasProvider() || self::$notice === null) {
			return null;
		}
		$notice = call_user_func(self::$notice);
		return is_string($notice) && $notice !== '' ? $notice : null;
	}

	/** Forget the provider (tests). */
	public static function forget(): void {
		self::$offers = null;
		self::$notice = null;
	}
}
