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

		if (array_key_exists($prefix . '_tier_min_level', $post)) {
			$tier_min_level = $post[$prefix . '_tier_min_level'];
			$record->set($prefix . '_tier_min_level', ($tier_min_level === '' || $tier_min_level === NULL) ? NULL : (int)$tier_min_level);
		}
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

		$tier_options = ['' => 'No tier required'];
		foreach (MultiSubscriptionTier::GetAllActive() as $tier) {
			$tier_options[$tier->get('sbt_tier_level')] = htmlspecialchars($tier->get('sbt_display_name')) . ' (Level ' . $tier->get('sbt_tier_level') . ')';
		}
		$tier_level = $record->get($prefix . '_tier_min_level');
		$formwriter->dropinput($prefix . '_tier_min_level', 'Minimum Tier Required', [
			'options'  => self::keepStored($tier_options, $tier_level, 'Level ' . $tier_level . ' (no active tier)'),
			'helptext' => 'Restrict this ' . $noun . ' to users with this subscription tier or higher',
		]);
	}
}
