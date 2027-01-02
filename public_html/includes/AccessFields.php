<?php
/**
 * The four "who can open this" fields a file and a video share: the lowest
 * permission level, a group, an access gate (a product, an event or whatever
 * else a plugin registers with AccessGateRegistry), and a subscription tier.
 * An edit page draws them with draw() and saves them with apply(); the
 * columns are the record's own, named {prefix}_min_permission,
 * {prefix}_grp_group_id, {prefix}_access_provider, {prefix}_access_ref and
 * {prefix}_tier_min_level.
 *
 * The subscription tier alone, which a post, a page, an event and a product
 * have as well, is drawTier() and applyTier(): the level, and for a model
 * with a {prefix}_tier_public_after_hours column the delay after which the
 * record opens to everyone.
 *
 * @version 1.2.0 - levelAllows(): who the stored level lets in, asked by every reader of it
 * @version 1.1.0 - drawTier() and applyTier(): the tier fields of a post, page, event or product
 * @version 1.0.0
 */
class AccessFields {

	/**
	 * Set the four fields on a record from a submitted form. An empty choice
	 * is stored as NULL, which means no restriction of that kind.
	 *
	 * A field the form did not send is left as stored: only a choice someone
	 * made lifts a restriction. A gate is stored only when it is one of the
	 * choices draw() offers for this record; any other value keeps the gate
	 * the record has, so a mistyped one cannot lock everyone out.
	 *
	 * @param SystemBase $record the file or video being saved
	 * @param string $prefix its column prefix, 'fil' or 'vid'
	 * @param array $post the submitted form
	 */
	public static function apply($record, $prefix, array $post) {
		foreach (array('min_permission', 'grp_group_id') as $field) {
			if (array_key_exists($prefix . '_' . $field, $post)) {
				$value = $post[$prefix . '_' . $field];
				$record->set($prefix . '_' . $field, ($value === NULL || $value === '') ? NULL : $value);
			}
		}

		// Access gate: "" (ungated) or "{provider}:{ref}".
		if (array_key_exists('access_gate', $post)) {
			$access_gate = (string)$post['access_gate'];
			if ($access_gate === '') {
				$record->set($prefix . '_access_provider', NULL);
				$record->set($prefix . '_access_ref', NULL);
			} elseif (array_key_exists($access_gate, self::gateOptions(self::currentGate($record, $prefix)))) {
				list($gate_provider, $gate_ref) = array_pad(explode(':', $access_gate, 2), 2, NULL);
				$record->set($prefix . '_access_provider', $gate_provider);
				$record->set($prefix . '_access_ref', ($gate_ref === NULL || $gate_ref === '') ? NULL : (int)$gate_ref);
			}
		}

		self::applyTier($record, $prefix, $post);
	}

	/** Whether a stored level asks nothing of the viewer. Level 0 does: it is for anyone signed in. */
	public static function levelIsOpen($level): bool {
		return $level === NULL || $level === '';
	}

	/** Whether a stored level lets this session in: no level everyone, 0 anyone signed in, above it that level. */
	public static function levelAllows($level, $session): bool {
		return self::levelIsOpen($level) || ($session->get_user_id() && Access::permits((int)$level, $session));
	}

	/**
	 * Set the subscription tier fields on a record from a submitted form. An
	 * empty choice is stored as NULL: no tier required, or a gate that never
	 * lifts by itself. A field the form did not send is left as stored.
	 *
	 * @param SystemBase $record the record being saved
	 * @param string $prefix its column prefix
	 * @param array $post the submitted form
	 */
	public static function applyTier($record, $prefix, array $post) {
		$columns = array($prefix . '_tier_min_level');
		if (self::hasColumn($record, $prefix . '_tier_public_after_hours')) {
			$columns[] = $prefix . '_tier_public_after_hours';
		}
		foreach ($columns as $column) {
			if (array_key_exists($column, $post)) {
				$record->set($column, ($post[$column] === NULL || $post[$column] === '') ? NULL : (int)$post[$column]);
			}
		}
	}

	/** Whether the record's model has this column. */
	protected static function hasColumn($record, $column) {
		return isset($record::$field_specifications[$column]);
	}

	/** The record's gate as "{provider}:{ref}", or '' when it has none. */
	protected static function currentGate($record, $prefix) {
		$provider = $record->get($prefix . '_access_provider');
		return $provider ? $provider . ':' . $record->get($prefix . '_access_ref') : '';
	}

	/**
	 * A dropdown's choices, with the record's stored value added when the
	 * list does not hold it (a tier since switched off, a group since
	 * removed, a level set some other way). A stored value that is not a
	 * choice selects nothing, the browser shows the first choice, which is
	 * the unrestricted one, and the next save would store that.
	 *
	 * @param array $options value => label
	 * @param mixed $stored the record's value; NULL or '' adds nothing
	 * @param string $label what to call it
	 * @return array value => label
	 */
	public static function keepStored(array $options, $stored, $label) {
		if ($stored !== NULL && $stored !== '' && !array_key_exists((string)$stored, $options)) {
			$options[(string)$stored] = $label;
		}
		return $options;
	}

	/**
	 * The choices of the access gate dropdown: "All", then each reference of
	 * each registered gate provider, as "{provider}:{ref}".
	 *
	 * A gate some other code placed, which no provider offers as a choice (the
	 * forum post an attachment belongs to), is listed too. Left out, the
	 * dropdown would show "All" for that record and the next save would lift
	 * its restriction.
	 *
	 * @param string $current the record's gate as "{provider}:{ref}", or ''
	 * @return array value => label
	 */
	public static function gateOptions($current) {
		$options = ['' => 'All'];
		foreach (AccessGateRegistry::all() as $gate) {
			foreach ($gate->options() as $ref => $ref_label) {
				$options[$gate->key() . ':' . $ref] = $gate->label() . ': ' . $ref_label;
			}
		}
		if ($current !== '' && !isset($options[$current])) {
			list($key, $ref) = array_pad(explode(':', $current, 2), 2, '');
			$gate = AccessGateRegistry::get($key);
			$options[$current] = ($gate ? $gate->label() : $key) . ($ref !== '' ? ' #' . $ref : '') . ' (set where it was attached)';
		}
		return $options;
	}

	/**
	 * Draw the four fields on a form bound to the record.
	 *
	 * @param FormWriterV2Base $formwriter the form, already begun
	 * @param SystemBase $record the file or video being edited
	 * @param string $prefix its column prefix, 'fil' or 'vid'
	 * @param string $noun what the record is called in the help line, 'file' or 'video'
	 */
	public static function draw($formwriter, $record, $prefix, $noun) {
		$level = $record->get($prefix . '_min_permission');
		$formwriter->dropinput($prefix . '_min_permission', 'Permission level can access', [
			'options' => self::keepStored(
				array('' => 'Public (anyone)', 0 => 'Any logged in user (0)', 5 => 'Assistant (5)', 8 => 'Admin (8)', 10 => 'Master Admin (10)'),
				$level, 'Level ' . $level),
		]);

		// + keeps the group ids as keys; array_merge would renumber them.
		$groups = new MultiGroup(array('category' => 'user'));
		$group = $record->get($prefix . '_grp_group_id');
		$formwriter->dropinput($prefix . '_grp_group_id', 'Group can access', [
			'options' => self::keepStored(array('' => 'All') + $groups->get_dropdown_array(), $group, 'Group #' . $group . ' (not in the list)'),
		]);

		$current = self::currentGate($record, $prefix);
		$formwriter->dropinput('access_gate', 'Access restricted to', [
			'options' => self::gateOptions($current),
			'value'   => $current,
		]);

		self::drawTier($formwriter, $record, $prefix, $noun);
	}

	/**
	 * Draw the subscription tier fields on a form bound to the record: the
	 * lowest tier, and the delay where the record's model has one.
	 *
	 * @param FormWriterV2Base $formwriter the form, already begun
	 * @param SystemBase $record the record being edited
	 * @param string $prefix its column prefix
	 * @param string $noun what the record is called in the help line, 'post' or 'event'
	 */
	public static function drawTier($formwriter, $record, $prefix, $noun) {
		$tier_options = ['' => 'No tier required'];
		foreach (MultiSubscriptionTier::GetAllActive() as $tier) {
			$tier_options[$tier->get('sbt_tier_level')] = $tier->get('sbt_display_name') . ' (Level ' . $tier->get('sbt_tier_level') . ')';
		}
		$tier_level = $record->get($prefix . '_tier_min_level');
		$tier_field = [
			'options'  => self::keepStored($tier_options, $tier_level, 'Level ' . $tier_level . ' (no active tier)'),
			'helptext' => 'Restrict this ' . $noun . ' to users with this subscription tier or higher',
		];
		$delay = $prefix . '_tier_public_after_hours';
		if (!self::hasColumn($record, $delay)) {
			$formwriter->dropinput($prefix . '_tier_min_level', 'Minimum Tier Required', $tier_field);
			return;
		}

		$tier_field['visibility_rules'] = [
			''        => ['show' => [], 'hide' => [$delay]],
			'default' => ['show' => [$delay], 'hide' => []],
		];
		$formwriter->dropinput($prefix . '_tier_min_level', 'Minimum Tier Required', $tier_field);

		$hours = $record->get($delay);
		$formwriter->dropinput($delay, 'Make public after', [
			'options' => self::keepStored(
				array('' => 'Never (permanent)', 1 => '1 hour', 3 => '3 hours', 12 => '12 hours', 24 => '1 day', 72 => '3 days',
					168 => '7 days', 336 => '14 days', 720 => '30 days', 2160 => '90 days'),
				$hours, $hours . ' hours'),
			'helptext' => 'Automatically remove the tier gate after this delay from '
				. (self::hasColumn($record, $prefix . '_published_time') ? 'publish' : 'creation') . ' time',
		]);
	}
}
