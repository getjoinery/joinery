<?php
/**
 * Which rows of a model a visitor may see: one rule, owned by the model,
 * asked by its page, its listing and the API alike.
 *
 * A model whose content the site shows to visitors (a post, an event, a
 * product) says two things:
 *
 *   public function is_public_row(): bool          the row its page shows a
 *                                                  visitor: published, not
 *                                                  deleted, not private
 *   public static function public_list_options(): array
 *                                                  what its listing passes its
 *                                                  collection (a listing may
 *                                                  show less than a page
 *                                                  opens: an unlisted event)
 *
 * and may add:
 *
 *   public static $public_area_settings = array('blog_active');
 *                                                  the switches its pages
 *                                                  need on; off, the model is
 *                                                  not there for a visitor
 *   public static $tier_gated_fields = array('pst_body');
 *                                                  held while a subscription
 *                                                  tier is not met
 *   public static $held_fields = array('evt_private_info');
 *   public function fields_held_from($session): array
 *                                                  held for another reason:
 *                                                  the fields it may hold, and
 *                                                  which it holds from whom
 *
 * The page asks mayView(); the listing starts from public_list_options(); the
 * REST API (api/apiv1.php) applies both to a caller below the model's read
 * level, so it shows what the site shows and nothing more. Someone at the
 * read level, or whom the model's own read rule admits (its author), sees the
 * row whatever its state, on the page and over the API.
 *
 * $api_public_read on a model that does not say both is not honored: the API
 * treats the model as not public (declared()).
 *
 * @version 1.1 - heldFromVisitor(): what a row holds back where no session of the reader's own is there to ask
 * @version 1.0
 */
final class PublicRows {

	/** Whether a model says which of its rows are public. */
	public static function declared(string $class): bool {
		return method_exists($class, 'is_public_row') && method_exists($class, 'public_list_options');
	}

	/** Whether the switches the model's pages need are all on. */
	public static function areaOn(string $class): bool {
		$names = property_exists($class, 'public_area_settings') ? (array)$class::$public_area_settings : array();
		$settings = Globalvars::get_instance();
		foreach ($names as $name) {
			if (!$settings->get_setting($name)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every field the model may hold back from someone. A list for a caller
	 * the model holds fields from is not filtered or sorted by one: a filter
	 * would answer what the field holds.
	 *
	 * @return string[]
	 */
	public static function holdableFields(string $class): array {
		$tier = property_exists($class, 'tier_gated_fields') ? (array)$class::$tier_gated_fields : array();
		$held = property_exists($class, 'held_fields') ? (array)$class::$held_fields : array();
		return array_values(array_unique(array_merge($tier, $held)));
	}

	/**
	 * What a listing adds when the site hides posts above the visitor's tier
	 * from listings (tier_gate_hide_from_listings): the visitor's tier level,
	 * for the collection's max_visible_tier_level option.
	 */
	public static function tierListingOptions($session = null): array {
		if (!Globalvars::get_instance()->get_setting('tier_gate_hide_from_listings')) {
			return array();
		}
		$session = $session ?? SessionControl::get_instance();
		$level = 0;
		if ($session->get_user_id()) {
			$tier = SubscriptionTier::GetUserTier($session->get_user_id());
			if ($tier) {
				$level = (int)$tier->get('sbt_tier_level');
			}
		}
		return array('max_visible_tier_level' => $level);
	}

	/**
	 * Whether the session may open this row as its page shows it: a public
	 * row, or one the signed-in person may read anyway.
	 */
	public static function mayView($row, $session): bool {
		if (!$row || !$row->key) {
			return false;
		}
		if (self::declared(get_class($row)) && self::areaOn(get_class($row)) && $row->is_public_row()) {
			return true;
		}
		return (bool)$session->get_user_id() && $row->can_read($session);
	}

	/**
	 * What the session is not shown of a row it may open, field => the value
	 * sent in its place:
	 *
	 *   - the model's $tier_gated_fields, emptied, when its subscription tier
	 *     is not met (SystemBase::authenticate_tier()), as the page shows an
	 *     offer in place of the body;
	 *   - whatever the row's own fields_held_from($session) names: what its
	 *     page keeps for some visitors only (an event's notes for registrants).
	 *
	 * @return array ['tier_locked' => bool, 'fields' => array]
	 */
	public static function heldBack($row, $session): array {
		$class = get_class($row);
		$fields = array();
		$tier_locked = false;
		$gated = property_exists($class, 'tier_gated_fields') ? (array)$class::$tier_gated_fields : array();
		if ($gated) {
			$access = $row->authenticate_tier($session);
			if (empty($access['allowed'])) {
				$tier_locked = true;
				$fields = array_fill_keys($gated, null);
			}
		}
		if (method_exists($row, 'fields_held_from')) {
			// Only a field the model lists in $held_fields: the list is what
			// keeps a held field out of filters and sorts.
			$fields = $fields + array_intersect_key((array)$row->fields_held_from($session), array_flip(self::holdableFields($class)));
		}
		return array('tier_locked' => $tier_locked, 'fields' => $fields);
	}

	/**
	 * What a reader is not shown of a public row when there is no session of
	 * their own to ask (a scheduled task reading for a member), field => null:
	 * every field the model may hold back, but the tier-gated ones only on a row
	 * that asks for a tier. A row that asks for none shows them to everybody.
	 */
	public static function heldFromVisitor($row): array {
		$class = get_class($row);
		$held = self::holdableFields($class);
		if (property_exists($class, 'tier_gated_fields') && (int)$row->get($class::$prefix . '_tier_min_level') <= 0) {
			$held = array_diff($held, (array)$class::$tier_gated_fields);
		}
		return array_fill_keys($held, null);
	}
}
